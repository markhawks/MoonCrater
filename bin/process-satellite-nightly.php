#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$check = ($argv[1] ?? '') === '--check';
if (count($argv) > ($check ? 2 : 1)) exit(2);

$config = getenv('MOONCRATER_ENV_FILE') ?: '/etc/mooncrater/apache-env.conf';
if (getenv('DB_USER') === false && is_readable($config)) {
    foreach (file($config, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*SetEnv\s+(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS|APP_TIMEZONE)\s+(.+?)\s*$/', $line, $match)) {
            putenv($match[1] . '=' . trim($match[2], '"'));
        }
    }
}
define('APP_MIGRATING', true);
require __DIR__ . '/../app/config.php';
require_once APP_ROOT . '/app/Domain/satellite_export.php';
require_once APP_ROOT . '/app/Domain/satellite_import.php';

if ($check) {
    try {
        $pdo->query('SELECT setting_key FROM app_settings WHERE FALSE');
        $pdo->query('SELECT source_filename FROM satellite_import_runs WHERE FALSE');
        if (trim(satellite_export_ssh('mooncrater-export-ready', 64)) !== 'ready') {
            throw new RuntimeException('Unexpected readiness response from Satellite.');
        }
        printf("Database and Satellite export access verified. %d finalized CSV(s) visible.\n", count(satellite_export_list()));
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Nightly inventory check failed: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}

$lock = $pdo->query('SELECT CASE WHEN pg_try_advisory_lock(659821, 1) THEN 1 ELSE 0 END')->fetchColumn();
if ((int) $lock !== 1) {
    fwrite(STDOUT, "A nightly Satellite inventory run is already in progress.\n");
    exit(0);
}

$writeStatus = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
    ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value, updated_at = CURRENT_TIMESTAMP");
$status = ['started_at' => gmdate(DATE_ATOM)];
$updateStatus = static function (string $message) use ($writeStatus, &$status): void {
    $status['message'] = $message;
    $writeStatus->execute([SATELLITE_NIGHTLY_STATUS_KEY, json_encode($status, JSON_THROW_ON_ERROR)]);
};
$today = (new DateTimeImmutable())->format('Y-m-d');
$todayExports = static fn (): array => array_filter(satellite_export_list(),
    static fn (DateTimeImmutable $date): bool => $date->format('Y-m-d') === $today);
$stage = 'Checking Satellite';
try {
    $updateStatus($stage);
    $exports = $todayExports();
    if (!$exports) {
        $stage = 'Requesting Satellite inventory export';
        $request = trim(satellite_export_ssh('mooncrater-export-start', 64));
        if (!in_array($request, ['started', 'running', 'already_exported'], true)) {
            throw new RuntimeException('Unexpected export start response from Satellite.');
        }
        $stage = 'Waiting for the finalized Satellite CSV';
        $updateStatus($stage);
        $deadline = hrtime(true) + 30 * 60 * 1000000000;
        do {
            try {
                $exports = $todayExports();
            } catch (RuntimeException $e) {
                fwrite(STDERR, "Satellite list temporarily unavailable; retrying.\n");
            }
            if ($exports) break;
            sleep(15);
        } while (hrtime(true) < $deadline);
        if (!$exports) throw new RuntimeException('Satellite did not publish today’s CSV within 30 minutes.');
    }

    $name = array_key_first($exports);
    $status['file'] = $name;
    $stage = 'Checking the current inventory version';
    $current = $pdo->query('SELECT source_filename, imported_at FROM satellite_import_runs WHERE is_current')->fetch();
    $message = 'Today’s inventory was already imported';
    if (!$current || $current['source_filename'] !== $name) {
        $message = 'Inventory already reflects a newer or equally recent snapshot';
        if (!$current || new DateTimeImmutable($current['imported_at']) < $exports[$name]) {
            $stage = 'Downloading and validating the Satellite CSV';
            $updateStatus($stage);
            $file = satellite_export_stage($name);
            try {
                $path = stream_get_meta_data($file)['uri'];
                $snapshot = satellite_snapshot_read_csv($path, $exports[$name]);
                if ($snapshot['host_count'] === 0) throw new RuntimeException('Satellite CSV contains no valid hosts.');
                $stage = 'Importing the Satellite inventory';
                $updateStatus($stage);
                $imported = satellite_import_operational($pdo, $path, $name, true);
                if ($imported !== null) {
                    $status['imported'] = $imported['imported'];
                    $message = 'Current inventory updated';
                }
            } finally {
                fclose($file);
            }
        }
    }
    $status['finished_at'] = gmdate(DATE_ATOM);
    $updateStatus($message);
    printf("%s: %s (%s).\n", $message, $name, isset($status['imported']) ? $status['imported'] . ' hosts imported' : 'no import needed');
} catch (Throwable $e) {
    $status['finished_at'] = gmdate(DATE_ATOM);
    $updateStatus('Failed: ' . $stage);
    fwrite(STDERR, $stage . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

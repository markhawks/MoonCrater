<?php
declare(strict_types=1);

require_once __DIR__ . '/satellite_history.php';

const SATELLITE_EXPORT_KEY = '/etc/mooncrater/inventory-export-ssh-key';
const SATELLITE_NIGHTLY_STATUS_KEY = 'satellite_nightly_inventory';

function satellite_export_valid_name(string $name): bool
{
    return preg_match('/\Aexport_satellite_completo-[0-9]{8}(?:-[0-9]{4})?\.csv\z/', $name) === 1;
}

function satellite_export_ssh(string $command, int $maxBytes): string
{
    $profilePath = '/etc/mooncrater/onboarding-hammer.json';
    if (!is_readable(SATELLITE_EXPORT_KEY) || !is_readable($profilePath) || !function_exists('proc_open')) {
        throw new RuntimeException('Satellite export access is not configured.');
    }
    $profile = json_decode((string) file_get_contents($profilePath), true);
    $server = $profile['host'] ?? '';
    $account = $profile['user'] ?? '';
    if (!is_string($server) || !preg_match('/\A[a-z0-9][a-z0-9.-]*\z/i', $server)
        || !is_string($account) || !preg_match('/\A[a-z_][a-z0-9_-]*\z/i', $account)) {
        throw new RuntimeException('Invalid Satellite SSH profile.');
    }
    $process = proc_open([
        '/usr/bin/timeout', '15s', '/usr/bin/ssh', '-F', '/dev/null',
        '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes',
        '-o', 'UserKnownHostsFile=/etc/mooncrater/onboarding_known_hosts',
        '-o', 'IdentitiesOnly=yes', '-i', SATELLITE_EXPORT_KEY,
        $account . '@' . $server, $command,
    ], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Satellite SSH could not start.');
    $output = stream_get_contents($pipes[1], $maxBytes + 1);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !is_string($output) || strlen($output) > $maxBytes) {
        throw new RuntimeException('Satellite SSH request failed or exceeded its size limit.');
    }
    return $output;
}

function satellite_export_list(?DateTimeImmutable $now = null): array
{
    $now ??= new DateTimeImmutable();
    $exports = [];
    foreach (explode("\n", satellite_export_ssh('mooncrater-export-list', 1024 * 1024)) as $name) {
        if (!satellite_export_valid_name($name)) continue;
        $date = satellite_snapshot_datetime_from_filename($name);
        if ($date !== null && $date <= $now) $exports[$name] = $date;
    }
    arsort($exports);
    return $exports;
}

function satellite_export_stage(string $name)
{
    if (!satellite_export_valid_name($name)) {
        throw new InvalidArgumentException('Invalid Satellite CSV name.');
    }
    $csv = satellite_export_ssh('mooncrater-export-read ' . $name, 10 * 1024 * 1024);
    $file = tmpfile();
    if ($file === false) throw new RuntimeException('Cannot stage the Satellite CSV.');
    if ($csv === '' || fwrite($file, $csv) !== strlen($csv) || !fflush($file)) {
        fclose($file);
        throw new RuntimeException('Incomplete Satellite CSV.');
    }
    return $file;
}

function satellite_nightly_schedule(): ?array
{
    if (!function_exists('proc_open') || !is_executable('/usr/bin/systemctl')) return null;
    $process = proc_open(['/usr/bin/timeout', '2s', '/usr/bin/systemctl', 'show', '--no-pager',
        '-p', 'LoadState', '-p', 'ActiveState', '-p', 'UnitFileState', '-p', 'TimersCalendar',
        '-p', 'NextElapseUSecRealtime', 'mooncrater-satellite-nightly.timer'],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) return null;
    $output = stream_get_contents($pipes[1], 16385);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || !is_string($output) || strlen($output) > 16384) return null;

    $properties = [];
    foreach (explode("\n", $output) as $line) {
        $pair = explode('=', $line, 2);
        if (count($pair) === 2) $properties[$pair[0]] = $pair[1];
    }
    if (($properties['LoadState'] ?? '') === 'not-found') {
        return ['state' => 'Not installed', 'schedule' => [], 'next' => null];
    }
    if (($properties['LoadState'] ?? '') !== 'loaded') return null;

    preg_match_all('/\bOnCalendar=([^;{}]+);/', $properties['TimersCalendar'] ?? '', $calendar);
    $schedule = array_map(static function (string $expression): string {
        $expression = trim($expression);
        return preg_match('/\A\*-\*-\* (\d{2}:\d{2}):00\z/', $expression, $daily)
            ? 'Daily at ' . $daily[1] . ' (server time)'
            : $expression;
    }, $calendar[1]);
    $active = ($properties['ActiveState'] ?? '') === 'active';
    $unitState = $properties['UnitFileState'] ?? '';
    $next = $properties['NextElapseUSecRealtime'] ?? '';
    return [
        'state' => ($active ? 'Active' : 'Inactive') . ($unitState === '' ? '' : ' · ' . $unitState),
        'schedule' => $schedule,
        'next' => $active && !in_array($next, ['', 'n/a', '0', 'infinity'], true) ? $next : null,
    ];
}

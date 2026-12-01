<?php
declare(strict_types=1);

$isCli = PHP_SAPI === 'cli';
if ($isCli) {
    require __DIR__ . '/../app/config.php';
} else {
    require __DIR__ . '/../app/bootstrap.php';
    require_post();
    require_admin($pdo);
    require_csrf();
}

if ($isCli) {
    $file = $argv[1] ?? (__DIR__ . '/../satellite-import-csv/export_satellite_completo.csv');
    if (!is_file($file) || !is_readable($file)) {
        fwrite(STDERR, "Satellite CSV not found or unreadable.\n");
        exit(1);
    }
} else {
    $upload = $_FILES['satellite_csv'] ?? [];
    if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || ($upload['size'] ?? 0) <= 0
        || ($upload['size'] ?? 0) > 10 * 1024 * 1024
        || !is_uploaded_file($upload['tmp_name'] ?? '')) {
        http_response_code(400);
        exit("Invalid upload.\n");
    }
    $file = $upload['tmp_name'];
}
$sourceFilename = $isCli ? basename($file) : basename((string)($upload['name'] ?? 'satellite.csv'));
require_once __DIR__ . '/../app/Domain/satellite_import.php';

try {
    $result = satellite_import_operational($pdo, $file, $sourceFilename);
    if (!$isCli) {
        audit_event('satellite.import', $result);
        header('Location: satellite_inventory.php?' . http_build_query([
            'import_success' => $result['imported'],
            'import_skipped' => $result['skipped'],
        ]) . '#upload-inventory', true, 303);
        exit;
    }
    echo "Imported {$result['imported']}; skipped {$result['skipped']}; absent/missing {$result['missing']}.\n";
} catch (Throwable $e) {
    error_log('Satellite import failed: ' . $e->getMessage());
    http_response_code(500);
    exit("Satellite import failed. See server log.\n");
}

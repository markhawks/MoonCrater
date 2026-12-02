<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
$currentUser = require_login($pdo);
header('Cache-Control: no-store');
require_once APP_ROOT . '/app/Domain/satellite_export.php';
require_once APP_ROOT . '/app/Domain/satellite_import.php';
require_once APP_ROOT . '/app/Domain/inventory_csv.php';
require_once APP_ROOT . '/app/Domain/satellite_live_diff.php';
$is_admin = ($currentUser['role'] ?? '') === 'admin';
$inventoryFilters = inventory_dashboard_filter_params($_GET);
$filterQuery = $inventoryFilters ? '?' . http_build_query($inventoryFilters) : '';
$managementUrl = 'satellite_inventory.php' . $filterQuery;

$message = $_SESSION['satellite_export_message'] ?? '';
unset($_SESSION['satellite_export_message']);
$exports = $imported = [];
$error = '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$diffAction = $_POST['action'] ?? '';
$isDiffPost = $isPost && in_array($diffAction, ['compare', 'sync'], true);
$isImport = $isPost && !$isDiffPost;
if ($isPost) {
    require_admin($pdo);
    require_csrf();
}

$diffLabels = ['satellite' => 'Only on Satellite', 'mooncrater' => 'Only in MoonCrater', 'both' => 'Present in both'];
$diffView = $_GET['diff_view'] ?? '';
if (!is_string($diffView) || !isset($diffLabels[$diffView])) $diffView = '';
$diffUrl = static function (string $view = '') use ($inventoryFilters): string {
    $query = $inventoryFilters + ($view === '' ? [] : ['diff_view' => $view]);
    return 'satellite_inventory.php' . ($query ? '?' . http_build_query($query) : '') . '#live-satellite-diff';
};
$diffPageUrl = $diffUrl($diffView);
$diffComparison = $_SESSION['satellite_live_diff'] ?? null;
$diffNotice = $_SESSION['satellite_live_diff_notice'] ?? '';
unset($_SESSION['satellite_live_diff_notice']);
$diffError = '';
if ($isDiffPost) {
    try {
        if ($diffAction === 'sync') {
            $names = $_POST['hosts'] ?? [];
            if (!$diffComparison || !is_array($names)) throw new InvalidArgumentException('Run a comparison and choose hosts to sync.');
            $result = satellite_diff_sync($pdo, $names, $diffComparison);
            audit_event('satellite.diff.sync', $result);
            $diffNotice = sprintf('%d host(s) synced to MoonCrater. %d skipped because the live or local inventory changed.', count($result['synced']), count($result['skipped']));
            unset($_SESSION['satellite_live_diff']);
            $diffComparison = null;
        }
        $remote = onboardingHammerList();
        if ($remote === null) throw new RuntimeException('Live Hammer is not configured.');
        $_SESSION['satellite_live_diff'] = satellite_diff_compare($pdo, $remote);
        $_SESSION['satellite_live_diff_notice'] = $diffNotice;
        header('Location: ' . $diffPageUrl, true, 303);
        exit;
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        $diffError = $e->getMessage();
    } catch (RuntimeException | JsonException $e) {
        error_log('Live Satellite diff failed: ' . $e->getMessage());
        http_response_code(502);
        $diffError = 'Unable to refresh the live Satellite comparison. Check the Hammer connection and try again.';
    }
}

$diffGroups = $diffComparison['groups'] ?? [];
$diffVisible = $diffView === ''
    ? ['satellite' => $diffGroups['satellite'] ?? [], 'mooncrater' => $diffGroups['mooncrater'] ?? []]
    : [$diffView => $diffGroups[$diffView] ?? []];
$diffCanSync = array_filter($diffVisible['satellite'] ?? [], 'satellite_diff_can_sync') !== [];
$diffFormatDate = static fn (string $value): string => (new DateTimeImmutable($value))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s T');

if ($is_admin) {
    $nightlySchedule = satellite_nightly_schedule();
    $nightlyValue = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'satellite_nightly_inventory'")->fetchColumn();
    $nightly = is_string($nightlyValue) ? json_decode($nightlyValue, true) : null;
    try {
        $exports = satellite_export_list();
        foreach ($pdo->query('SELECT source_filename, CASE WHEN is_current THEN 1 ELSE 0 END AS current FROM satellite_import_runs') as $run) {
            $imported[$run['source_filename']] = (int) $run['current'] === 1 ? 'Current' : 'Historical';
        }

        if ($isImport) {
            $name = $_POST['inventory'] ?? '';
            if (!is_string($name) || !isset($exports[$name])) throw new InvalidArgumentException('Choose an available inventory CSV.');
            if (isset($imported[$name])) {
                $_SESSION['satellite_export_message'] = 'This inventory has already been imported.';
            } else {
                $file = satellite_export_stage($name);
                try {
                    $path = stream_get_meta_data($file)['uri'];
                    $snapshot = satellite_snapshot_read_csv($path, $exports[$name]);
                    if ($snapshot['host_count'] === 0) throw new RuntimeException('Satellite CSV contains no valid hosts.');
                    $current = $name === array_key_first($exports) ? satellite_import_operational($pdo, $path, $name, true) : null;
                    if ($current !== null) {
                        audit_event('satellite.import', $current);
                        $_SESSION['satellite_export_message'] = sprintf('Current inventory updated. %d hosts imported.', $current['imported']);
                    } else {
                        $stored = satellite_snapshot_store($pdo, $name, $exports[$name], $snapshot, true);
                        if (empty($stored['skipped'])) audit_event('satellite.import.historical', ['run_id' => $stored['run_id']]);
                        $_SESSION['satellite_export_message'] = empty($stored['skipped']) ? 'Historical inventory imported.' : 'This inventory has already been imported.';
                    }
                } finally {
                    fclose($file);
                }
            }
            header('Location: ' . $managementUrl, true, 303);
            exit;
        }
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Satellite inventory exports: ' . $e->getMessage());
        http_response_code(502);
        $error = $isImport ? 'The selected inventory could not be imported.' : 'The inventory list could not be loaded from Satellite.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Satellite Inventory Management</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .live-diff-tabs { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
        .live-diff-tabs [aria-current] { background: rgba(155,89,182,.24); }
        .live-diff-dates { display: flex; gap: 12px 24px; flex-wrap: wrap; }
        .live-diff-table-form { display: grid; grid-template-columns: minmax(0,1fr); gap: 12px; }
    </style>
</head>
<body>
<main class="onboarding-page">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <header style="display:flex;align-items:baseline;justify-content:space-between;gap:16px;flex-wrap:wrap;">
        <h1>Satellite Inventory Management</h1>
        <nav><a href="<?= htmlspecialchars('index.php' . $filterQuery) ?>" class="btn-header">← Back to Dashboard</a></nav>
    </header>
    <?php if ($is_admin): ?>
    <section class="card">
        <h2>Nightly Satellite Inventory</h2>
        <?php if ($nightlySchedule !== null): ?>
            <dl>
                <dt>Timer status</dt>
                <dd><?= htmlspecialchars($nightlySchedule['state']) ?></dd>
                <dt>Schedule</dt>
                <dd><?= htmlspecialchars(implode(', ', $nightlySchedule['schedule']) ?: '—') ?></dd>
                <dt>Next run</dt>
                <dd><?= htmlspecialchars($nightlySchedule['next'] ?? '—') ?></dd>
            </dl>
        <?php else: ?>
            <p>Timer settings are unavailable.</p>
        <?php endif; ?>
        <?php if ($nightly): ?>
            <p>Last attempt <time><?= htmlspecialchars($diffFormatDate($nightly['started_at'])) ?></time>
                <?php if (!empty($nightly['finished_at'])): ?>
                    · Finished <time><?= htmlspecialchars($diffFormatDate($nightly['finished_at'])) ?></time>
                <?php endif; ?>
            </p>
            <p><strong><?= htmlspecialchars($nightly['message']) ?></strong>
                <?php if (!empty($nightly['file'])): ?> · <?= htmlspecialchars($nightly['file']) ?><?php endif; ?>
                <?php if (isset($nightly['imported'])): ?> · <?= (int) $nightly['imported'] ?> hosts imported<?php endif; ?>
            </p>
        <?php else: ?>
            <p>No automatic runs have been recorded.</p>
        <?php endif; ?>
    </section>
    <section class="card">
        <h2>Satellite Inventory CSVs</h2>
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
            <?php if (is_readable(SATELLITE_EXPORT_KEY)): ?>
                <form method="post" action="<?= htmlspecialchars('request_satellite_export.php' . $filterQuery) ?>" onsubmit="return confirm('Start a new Satellite inventory export?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <button class="btn-header" type="submit">Generate Satellite Inventory CSV</button>
                </form>
            <?php endif; ?>
            <a class="btn-header" href="<?= htmlspecialchars($managementUrl) ?>">Refresh List</a>
        </div>
        <p>One export can be generated per day. Importing the latest CSV can update the current inventory. Older CSVs are imported as historical snapshots.</p>
        <?php if ($message !== ''): ?><p role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>
        <?php if ($error !== ''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
        <div class="table-wrapper">
            <table class="table">
                <thead><tr><th scope="col">Inventory CSV</th><th scope="col">Export Date</th><th scope="col">Import Status</th><th scope="col">Action</th></tr></thead>
                <tbody>
                <?php foreach ($exports as $name => $date): ?>
                    <tr>
                        <td><?= htmlspecialchars($name) ?></td>
                        <td><?= htmlspecialchars($date->format('Y-m-d H:i')) ?></td>
                        <td><?= htmlspecialchars($imported[$name] ?? 'Available') ?></td>
                        <td>
                            <?php if (!isset($imported[$name])): ?>
                                <form method="post" onsubmit="return confirm('Import this Satellite inventory into MoonCrater?');">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                                    <button type="submit" class="btn-header" name="inventory" value="<?= htmlspecialchars($name) ?>">Import</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$exports && $error === ''): ?><tr><td colspan="4">No inventory exports available.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php require APP_ROOT . '/app/View/satellite_live_diff.php'; ?>
    <section class="card" id="upload-inventory">
        <h2>Upload Inventory CSV</h2>
        <?php if (isset($_GET['import_success'])): ?>
            <p role="status">Satellite import completed. <?= (int) $_GET['import_success'] ?> imported, <?= (int) ($_GET['import_skipped'] ?? 0) ?> skipped.</p>
        <?php endif; ?>
        <?php if (isset($_GET['external_success'])): ?>
            <p role="status">External import completed. <?= (int) $_GET['external_success'] ?> imported, <?= (int) ($_GET['external_inserted'] ?? 0) ?> inserted, <?= (int) ($_GET['external_updated'] ?? 0) ?> updated, <?= (int) ($_GET['external_skipped'] ?? 0) ?> skipped.</p>
        <?php endif; ?>
        <div style="display:flex;flex-wrap:wrap;gap:16px;">
            <?php foreach (['Satellite' => 'satellite', 'External' => 'external'] as $label => $source): ?>
                <form action="import_<?= $source ?>.php" method="post" enctype="multipart/form-data" style="display:grid;justify-items:start;gap:10px;flex:1 1 280px;min-width:0;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <label for="inventory-<?= $source ?>"><?= $label ?> CSV</label>
                    <input id="inventory-<?= $source ?>" type="file" name="<?= $source ?>_csv" accept=".csv,text/csv" required style="max-width:100%;">
                    <button type="submit" class="btn-header">Import <?= $label ?> CSV</button>
                </form>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
    <section class="card">
        <h2>Export CSV</h2>
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
            <?php if ($externalDashboardVisibility['unified']): ?>
                <a class="btn-header" href="<?= htmlspecialchars('index.php?' . http_build_query($inventoryFilters + ['export_inventory' => 'unified'])) ?>">Export Unified Inventory View</a>
            <?php endif; ?>
            <a class="btn-header" href="<?= htmlspecialchars('index.php?' . http_build_query($inventoryFilters + ['export_inventory' => 'satellite'])) ?>">Export Satellite Inventory View</a>
        </div>
    </section>
</main>
</body>
</html>

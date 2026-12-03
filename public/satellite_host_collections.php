<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once APP_ROOT . '/onboarding/registration.php';
require_once APP_ROOT . '/app/Domain/inventory.php';

$currentUser = require_login($pdo);
$is_admin = ($currentUser['role'] ?? '') === 'admin';
header('Cache-Control: no-store');
$snapshot = onboardingHostCollectionSnapshot($pdo);
$collections = $snapshot['collections'] ?? [];
asort($collections, SORT_NATURAL | SORT_FLAG_CASE);
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_admin($pdo);
    require_csrf();
    if (($_POST['action'] ?? '') === 'add_to_collection') {
        $hostId = filter_var($_POST['host'] ?? null, FILTER_VALIDATE_INT);
        $destinationId = filter_var($_POST['destination'] ?? null, FILTER_VALIDATE_INT);
        $host = $snapshot['hosts'][$hostId] ?? null;
        $destination = $collections[$destinationId] ?? '';
        if ($snapshot && $snapshot['fresh'] && empty($snapshot['sync_failed']) && onboardingRegistrationEnabled()
            && $host && $destination !== '' && onboardingNormalizeHostCollection($destination) === $destination
            && !in_array($destinationId, $host['collections'], true)) {
            $assignmentId = onboardingQueueCollectionAssignment($pdo, (string) $_SESSION['username'], [
                ['hostname' => $host['hostname'], 'host_collection' => $destination],
            ]);
            audit_event('onboarding.collection_assignment_queued', ['job_id' => $assignmentId, 'hosts' => 1]);
            header('Location: onboarding_history.php?job=' . $assignmentId . '#job-details', true, 303);
            exit;
        }
        $error = 'Choose an available destination for the selected Satellite host.';
    } else {
        $ids = $_POST['collections'] ?? [];
        if (!$snapshot || !$snapshot['fresh'] || !is_array($ids)
            || array_filter($ids, static fn ($id) => !is_string($id) || !isset($collections[$id]))) {
            $error = 'Choose collections from the current Satellite catalog.';
        } else {
            $save = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value)
                VALUES ('satellite_monitored_collections', ?) ON CONFLICT (setting_key) DO UPDATE
                SET setting_value = EXCLUDED.setting_value, updated_at = CURRENT_TIMESTAMP");
            $save->execute([json_encode(array_values(array_unique(array_map('intval', $ids))), JSON_THROW_ON_ERROR)]);
            header('Location: satellite_host_collections.php', true, 303);
            exit;
        }
    }
}

$stored = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'satellite_monitored_collections'")->fetchColumn();
$monitoredIds = $stored === false
    ? array_keys(array_filter($collections, static fn (string $name): bool => preg_match('/^(?:DMZ|KAFKA)/i', $name) === 1))
    : (json_decode($stored, true) ?? []);
$monitored = array_intersect_key($collections, array_flip($monitoredIds));
$collectionId = filter_var($_GET['collection'] ?? null, FILTER_VALIDATE_INT);
$selected = $monitored[$collectionId] ?? null;
$counts = array_fill_keys(array_keys($monitored), ['recent' => 0, 'unhealthy' => 0]);
$members = [];
$now = new DateTimeImmutable();
foreach ($snapshot['hosts'] ?? [] as $id => $host) {
    $health = satellite_status_from_checkin($host['last_checkin'], $now) === 'active' ? 'recent' : 'unhealthy';
    foreach ($host['collections'] as $memberOf) {
        if (isset($counts[$memberOf])) {
            $counts[$memberOf][$health]++;
        }
    }
    if ($selected !== null && in_array($collectionId, $host['collections'], true)) {
        $members[$id] = $host + ['health' => $health];
    }
}
if ($members) {
    $names = array_map(static fn ($host) => rtrim(strtolower($host['hostname']), '.'), $members);
    $marks = implode(',', array_fill(0, count($names), '?'));
    $statement = $pdo->prepare("SELECT hostname, ip, os, kernel, location, content_view_environment, role
        FROM inventory_satellite WHERE rtrim(lower(hostname), '.') IN ($marks)");
    $statement->execute(array_values($names));
    $local = [];
    foreach ($statement as $host) {
        $local[rtrim(strtolower($host['hostname']), '.')] = $host;
    }
    foreach ($members as $id => $host) {
        $inventory = $local[$names[$id]] ?? [];
        foreach (['ip', 'os', 'kernel', 'location'] as $field) {
            $members[$id][$field] = $host[$field] ?: ($inventory[$field] ?? null);
        }
        $views = array_filter(array_column($host['views'], 0));
        $lifecycles = array_filter(array_column($host['views'], 1));
        $members[$id]['view'] = implode(', ', array_unique($views)) ?: ($inventory['content_view_environment'] ?? '');
        $members[$id]['lifecycle'] = implode(', ', array_unique($lifecycles));
        $members[$id]['role'] = $inventory['role'] ?? '';
    }
    uasort($members, static fn ($a, $b) => strnatcasecmp($a['hostname'], $b['hostname']));
}

$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$status = $_GET['status'] ?? '';
$status = in_array($status, ['recent', 'unhealthy'], true) ? $status : '';
$hostId = filter_var($_GET['host'] ?? null, FILTER_VALIDATE_INT);
$detail = $members[$hostId] ?? null;
$members = array_filter($members, static function (array $host) use ($search, $status): bool {
    return ($status === '' || $host['health'] === $status)
        && ($search === '' || stripos(implode(' ', array_intersect_key($host, array_flip([
            'hostname', 'ip', 'os', 'kernel', 'location', 'view', 'lifecycle',
        ]))), $search) !== false);
});
$columns = [
    'hostname' => 'Hostname', 'ip' => 'IP', 'os' => 'OS', 'kernel' => 'Kernel',
    'view' => 'Content View', 'lifecycle' => 'Lifecycle Environment', 'location' => 'Location',
    'last_checkin' => 'Last Check-in', 'health' => 'Check-in Status',
];
$healthLabels = ['recent' => 'Recent', 'unhealthy' => 'Missing or stale'];
$filters = ['collection' => $collectionId, 'search' => $search, 'status' => $status];
if ($selected !== null && ($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="satellite_host_collection_' . $collectionId . '.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, $columns, ',', '"', '');
    foreach ($members as $host) {
        $fields = [];
        foreach ($columns as $field => $label) {
            $value = (string) ($field === 'health' ? $healthLabels[$host['health']] : ($host[$field] ?? ''));
            $fields[] = preg_match('/\A[\x00-\x20]*[=+@-]|\A[\t\r\n]/', $value) ? "'" . $value : $value;
        }
        fputcsv($output, $fields, ',', '"', '');
    }
    fclose($output);
    exit;
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Satellite Host Collections</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .collection-actions { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin: 12px 0; }
        .collection-actions label { display: grid; gap: 4px; }
        .collection-options { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 8px; margin: 12px 0; }
        .collection-options label { overflow-wrap: anywhere; }
        .collection-table { table-layout: auto; }
        .collection-table td { white-space: normal; overflow-wrap: anywhere; }
        .collection-table a { color: #85c1e9; }
    </style>
</head>
<body>
<main class="onboarding-page">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <section class="card">
        <h1>Satellite Host Collections</h1>
        <div class="collection-actions">
            <a class="btn-header" href="index.php">Back to Dashboard</a>
            <?php if ($is_admin): ?><a class="btn-header" href="satellite_onboarding.php">Satellite Server Onboarding</a><?php endif; ?>
        </div>
        <?php if ($snapshot === null): ?>
            <p>Satellite collection data is unavailable. The registration worker refreshes it when idle.</p>
        <?php else: ?>
            <p>Last Satellite sync <time><?= $escape($snapshot['updated_at']) ?></time><?= $snapshot['fresh'] ? '' : ' · Update overdue' ?><?= empty($snapshot['sync_failed']) ? '' : ' · Latest refresh failed' ?></p>
        <?php endif; ?>
        <?php if ($error !== ''): ?><p role="alert"><?= $escape($error) ?></p><?php endif; ?>
        <?php if ($is_admin && $snapshot && $snapshot['fresh']): ?>
            <details>
                <summary>Configure monitored collections</summary>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= $escape(csrf_token()) ?>">
                    <div class="collection-options">
                        <?php foreach ($collections as $id => $name): ?>
                            <label><input type="checkbox" name="collections[]" value="<?= $id ?>" <?= isset($monitored[$id]) ? 'checked' : '' ?>> <?= $escape($name) ?></label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit">Save Monitored Collections</button>
                </form>
            </details>
        <?php endif; ?>
        <?php if ($monitored): ?>
            <div class="table-wrapper">
                <table class="table collection-table">
                    <thead><tr><th>Host Collection</th><th>Members</th><th>Recent Check-in</th><th>Missing or Stale Check-in</th></tr></thead>
                    <tbody>
                    <?php foreach ($monitored as $id => $name): ?>
                        <tr>
                            <td><a href="?collection=<?= $id ?>#collection-members" <?= $id === $collectionId ? 'aria-current="true"' : '' ?>><?= $escape($name) ?></a></td>
                            <td><?= array_sum($counts[$id]) ?></td>
                            <td><?= $counts[$id]['recent'] ?></td>
                            <td><?= $counts[$id]['unhealthy'] ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($snapshot): ?>
            <p>No monitored collections selected.</p>
        <?php endif; ?>
    </section>
    <?php if ($selected !== null): ?>
        <section class="card" id="collection-members">
            <h2><?= $escape($selected) ?></h2>
            <form method="get" action="#collection-members" class="collection-actions">
                <input type="hidden" name="collection" value="<?= $collectionId ?>">
                <label>Search hosts <input type="search" name="search" value="<?= $escape($search) ?>"></label>
                <label>Check-in Status
                    <select name="status">
                        <option value="">All</option>
                        <?php foreach ($healthLabels as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $status === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit">Filter</button>
                <a class="btn-header" href="?<?= $escape(http_build_query($filters + ['export' => 'csv'])) ?>">Export CSV</a>
            </form>
            <?php if ($members): ?>
                <div class="table-wrapper">
                    <table class="table collection-table">
                        <thead><tr><?php foreach ($columns as $label): ?><th scope="col"><?= $escape($label) ?></th><?php endforeach; ?></tr></thead>
                        <tbody>
                        <?php foreach ($members as $id => $host): ?>
                            <tr>
                                <td><a href="?<?= $escape(http_build_query($filters + ['host' => $id])) ?>#host-detail"><?= $escape($host['hostname']) ?></a></td>
                                <?php foreach (array_slice(array_keys($columns), 1) as $field): ?>
                                    <td><?= $escape($field === 'health' ? $healthLabels[$host['health']] : ($host[$field] ?: '—')) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?><p><?= array_sum($counts[$collectionId]) ? 'No hosts match the filters.' : 'This collection has no members.' ?></p><?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($detail): ?>
        <section class="card" id="host-detail">
            <h2><?= $escape($detail['hostname']) ?></h2>
            <dl>
                <dt>Host Collections</dt>
                <dd><?= $escape(implode(', ', array_intersect_key($collections, array_flip($detail['collections'])))) ?></dd>
                <dt>Check-in Status</dt><dd><?= $healthLabels[$detail['health']] ?></dd>
                <dt>Valid IP</dt><dd><?= filter_var($detail['ip'], FILTER_VALIDATE_IP) ? 'Yes' : 'No' ?></dd>
                <dt>Valid Kernel</dt><dd><?= is_valid_kernel_version($detail['kernel']) ? 'Yes' : 'No' ?></dd>
                <dt>Content View</dt><dd><?= $escape($detail['view'] ?: 'Missing') ?></dd>
                <?php if ($detail['role'] !== ''): ?><dt>Infrastructure Role</dt><dd><?= $escape($detail['role']) ?></dd><?php endif; ?>
            </dl>
            <?php if ($is_admin && $snapshot['fresh'] && empty($snapshot['sync_failed']) && onboardingRegistrationEnabled()): ?>
                <?php $destinations = array_diff_key($collections, array_flip($detail['collections'])); ?>
                <?php $destinations = array_filter($destinations, static fn ($name) => onboardingNormalizeHostCollection($name) === $name); ?>
                <?php if ($destinations): ?>
                    <form method="post" class="collection-actions" onsubmit="return confirm('Add this host to the selected collection on Satellite?');">
                        <input type="hidden" name="csrf_token" value="<?= $escape(csrf_token()) ?>">
                        <input type="hidden" name="host" value="<?= $hostId ?>">
                        <label>Destination Host Collection
                            <select name="destination" required>
                                <option value="">Select a collection</option>
                                <?php foreach ($destinations as $id => $name): ?>
                                    <option value="<?= $id ?>"><?= $escape($name) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" name="action" value="add_to_collection">Add to Collection</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</body>
</html>

<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_admin($pdo);
require_once APP_ROOT . '/app/Domain/satellite_cleaning.php';
require_once APP_ROOT . '/onboarding/registration.php';
$is_admin = true;

$hosts = [];
$unhealthyHosts = [];
$job = null;
$targets = $outcomes = [];
$removalLog = [];
$moreRemovals = false;
$totalRemovals = 0;
$logError = false;
$requestedLogPage = filter_input(INPUT_GET, 'log_page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) ?: null;
$logPage = $requestedLogPage ?? 1;
$error = '';
$cleaningEnabled = onboardingRegistrationEnabled();
header('Cache-Control: no-store');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($isPost) require_csrf();

try {
    $hosts = satellite_cleaning_candidates($pdo);
    $unhealthyHosts = satellite_cleaning_candidates($pdo, SATELLITE_CLEANING_UNHEALTHY);
    if ($isPost) {
        if (!$cleaningEnabled) throw new InvalidArgumentException('The Satellite worker is disabled.');
        $criterion = $_POST['criterion'] ?? SATELLITE_CLEANING_MISSING;
        $candidateLists = [SATELLITE_CLEANING_MISSING => $hosts, SATELLITE_CLEANING_UNHEALTHY => $unhealthyHosts];
        if (!is_string($criterion) || !isset($candidateLists[$criterion])) throw new InvalidArgumentException('Invalid cleaning list.');
        $allowedHosts = $candidateLists[$criterion];
        $selected = isset($_POST['single_host']) ? [$_POST['single_host']] : ($_POST['hosts'] ?? []);
        if (!is_array($selected) || !$selected || count($selected) > SATELLITE_CLEANING_MAX_HOSTS) {
            throw new InvalidArgumentException('Select between 1 and ' . SATELLITE_CLEANING_MAX_HOSTS . ' hosts.');
        }
        foreach ($selected as $hostname) {
            if (!is_string($hostname) || !isset($allowedHosts[$hostname]) || !satellite_cleaning_selectable($allowedHosts[$hostname])) {
                throw new InvalidArgumentException('An invalid or protected host was selected. Refresh the list and try again.');
            }
        }
        $queued = array_map(static fn (string $hostname): array => ['hostname' => $hostname, 'criterion' => $criterion], array_values(array_unique($selected)));
        $insert = $pdo->prepare("INSERT INTO onboarding_simulations (created_by, targets, mode) VALUES (?, CAST(? AS jsonb), 'cleaning') RETURNING id");
        $insert->execute([(string) $_SESSION['username'], json_encode($queued, JSON_THROW_ON_ERROR)]);
        $jobId = (int) $insert->fetchColumn();
        audit_event('satellite.cleaning.requested', ['job_id' => $jobId, 'targets' => $queued]);
        header('Location: satellite_cleaning.php?job=' . $jobId . '#cleaning-results', true, 303);
        exit;
    }

    $jobId = filter_input(INPUT_GET, 'job', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    if ($jobId !== null) {
        $statement = $pdo->prepare("SELECT id, started_at, completed_at, outcomes, targets FROM onboarding_simulations WHERE mode = 'cleaning' AND id = ?");
        $statement->execute([$jobId]);
        $job = $statement->fetch(PDO::FETCH_ASSOC);
        if ($job) {
            $targets = json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR);
            $outcomes = json_decode($job['outcomes'], true, flags: JSON_THROW_ON_ERROR);
        }
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    $error = $e->getMessage();
} catch (PDOException | JsonException $e) {
    error_log('Satellite cleaning inventory unavailable: ' . $e->getMessage());
    http_response_code(500);
    $error = 'The Satellite inventory is unavailable.';
}
try {
    [$removalLog, $moreRemovals, $totalRemovals] = satellite_cleaning_removal_log($pdo, $logPage);
} catch (PDOException $e) {
    error_log('Satellite removal log unavailable: ' . $e->getMessage());
    $logError = true;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Satellite Server Cleaning</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .cleaning-navigation { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; flex-wrap: wrap; }
        .cleaning-inventory-heading { padding: 4px 2px 10px; border-bottom: 1px solid rgba(255,255,255,.08); }
        .cleaning-location { padding: 2px 6px; background: rgba(255,255,255,.05); border: 1px solid rgba(255,255,255,.1); border-radius: 4px; font-size: .85em; font-weight: bold; }
        .table td.cleaning-missing { background: rgba(231,76,60,.08); color: #e74c3c; font-weight: bold; }
        .cleaning-form { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
        .cleaning-navigation nav, .cleaning-log-pages { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .cleaning-results-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
        .cleaning-results-heading h2 { margin: 0; }
        .onboarding-page > .cleaning-log { display: block; }
        .cleaning-log summary { cursor: pointer; }
        .cleaning-log summary h2 { display: inline; }
        .cleaning-log-count { margin-inline-start: 10px; padding: 2px 8px; border: 1px solid var(--border-color); border-radius: 12px; font-size: 12px; font-weight: 600; }
        .cleaning-log-content { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; padding-top: 16px; }
        .cleaning-log-content > * { margin: 0; }
        .cleaning-remove { color: #ff8276; background: rgba(231,76,60,.08); border-color: rgba(231,76,60,.35); }
        .cleaning-remove:hover, .cleaning-remove:focus-visible { color: #ffaaa1; background: rgba(231,76,60,.18); border-color: rgba(231,76,60,.55); }
    </style>
</head>
<body>
<main class="onboarding-page">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <header class="cleaning-navigation">
        <h1>Satellite Server Cleaning</h1>
        <nav><a href="index.php" class="btn-header">← Back to Dashboard</a><a href="#removal-log" id="show-removal-log" class="btn-header">Removal Log</a></nav>
    </header>
    <?php if ($error !== ''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <?php if ($hosts || $unhealthyHosts || $error === ''): ?>
        <p><?= $cleaningEnabled ? 'Select up to ' . SATELLITE_CLEANING_MAX_HOSTS . ' hosts per job. The worker checks each host on Satellite before removal and verifies the result afterwards.' : 'The Satellite worker must be enabled to remove hosts.' ?></p>
        <?php foreach ([
            SATELLITE_CLEANING_MISSING => ['Satellite Inventory View', $hosts, 'with both Content View and Last Check-in missing'],
            SATELLITE_CLEANING_UNHEALTHY => ['Unhealthy Satellite Hosts', $unhealthyHosts, 'flagged as unhealthy by the dashboard'],
        ] as $criterion => [$title, $candidateHosts, $description]): ?>
        <section class="card" aria-labelledby="cleaning-<?= $criterion ?>-title">
            <h2 class="cleaning-inventory-heading" id="cleaning-<?= $criterion ?>-title"><?= htmlspecialchars($title) ?></h2>
            <p><?= count($candidateHosts) ?> host(s) <?= htmlspecialchars($description) ?>.</p>
            <?php if ($criterion === SATELLITE_CLEANING_UNHEALTHY): ?>
                <p>Satellite must confirm a missing Last Check-in or one older than <?= SATELLITE_CHECKIN_MAX_AGE_DAYS ?> days before removal.</p>
            <?php endif; ?>
            <form method="post" class="cleaning-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="criterion" value="<?= $criterion ?>">
                <?php if ($cleaningEnabled && $candidateHosts): ?>
                    <div><button type="submit" class="btn-header cleaning-remove" name="remove_selected" value="1">Remove Selected from Satellite</button></div>
                <?php endif; ?>
            <div class="table-wrapper">
                <table class="table" aria-labelledby="cleaning-<?= $criterion ?>-title">
                    <thead>
                        <tr>
                            <th scope="col">Select</th>
                            <th scope="col">#</th>
                            <th scope="col">Satellite Hostname</th>
                            <th scope="col">OS</th>
                            <th scope="col">IP</th>
                            <th scope="col">Kernel</th>
                            <th scope="col">Content View</th>
                            <th scope="col">Location</th>
                            <th scope="col">Last Check-in</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach (array_values($candidateHosts) as $index => $host): ?>
                            <?php $selectable = $cleaningEnabled && satellite_cleaning_selectable($host); ?>
                            <tr>
                                <td><input type="checkbox" name="hosts[]" value="<?= htmlspecialchars($host['hostname']) ?>" aria-label="Select <?= htmlspecialchars($host['hostname']) ?>" <?= $selectable ? '' : 'disabled' ?>></td>
                                <td><?= $index + 1 ?></td>
                                <td><?= htmlspecialchars($host['hostname']) ?></td>
                                <td><?= htmlspecialchars($host['os'] ?: 'N/A') ?></td>
                                <td><?= htmlspecialchars($host['ip'] ?: 'N/A') ?></td>
                                <td class="kernel-cell"><?= htmlspecialchars($host['kernel'] ?: 'N/A') ?></td>
                                <td><?= htmlspecialchars($criterion === SATELLITE_CLEANING_MISSING ? 'N/A' : (trim($host['content_view_environment'] ?? '') ?: 'N/A')) ?></td>
                                <td><span class="cleaning-location">📍 <?= htmlspecialchars($host['location'] ?: 'N/A') ?></span></td>
                                <td class="cleaning-missing"><span aria-hidden="true">✕</span> <?= htmlspecialchars($criterion === SATELLITE_CLEANING_MISSING ? 'N/A' : (trim($host['last_checkin'] ?? '') ?: 'N/A')) ?></td>
                                <td>
                                    <?php if ($selectable): ?>
                                        <button type="submit" class="btn-header cleaning-remove" name="single_host" value="<?= htmlspecialchars($host['hostname']) ?>">Remove</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$candidateHosts): ?>
                            <tr><td colspan="10">No matching hosts.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            </form>
        </section>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($job): ?>
        <section class="card" id="cleaning-results">
            <div class="cleaning-results-heading">
                <h2>Satellite Removal Results #<?= (int) $job['id'] ?></h2>
                <a class="btn-header" href="satellite_cleaning.php">Clear Results</a>
            </div>
            <p role="status"><?= $job['completed_at'] ? 'Completed' : ($job['started_at'] ? 'In progress' : 'Queued') ?> · <?= count($outcomes) ?> of <?= count($targets) ?> checked</p>
            <div class="table-wrapper">
                <table class="table">
                    <thead><tr><th scope="col">Satellite Hostname</th><th scope="col">Satellite Result</th><th scope="col">MoonCrater Inventory</th></tr></thead>
                    <tbody>
                        <?php foreach ($targets as $index => $target): ?>
                            <tr>
                                <td><?= htmlspecialchars($target['hostname']) ?></td>
                                <td><?= htmlspecialchars($outcomes[$index]['state'] ?? ($job['started_at'] && $index === count($outcomes) ? 'In progress' : 'Queued')) ?></td>
                                <td><?= isset($outcomes[$index]['local_removed']) ? ($outcomes[$index]['local_removed'] ? 'Stale record removed' : 'No stale record removed') : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
    <details class="card cleaning-log" id="removal-log" <?= $requestedLogPage !== null && !$job ? 'open' : '' ?>>
        <summary>
            <h2 id="removal-log-title">Removal Log</h2>
            <?php if (!$logError): ?><span class="cleaning-log-count"><?= $totalRemovals ?> removed</span><?php endif; ?>
        </summary>
        <div class="cleaning-log-content">
        <?php if ($logError): ?>
            <p role="alert">The removal log is unavailable.</p>
        <?php elseif (!$removalLog): ?>
            <p>No verified removals on this page.</p>
        <?php else: ?>
            <div class="table-wrapper">
                <table class="table" aria-labelledby="removal-log-title">
                    <thead><tr><th scope="col">Satellite Hostname</th><th scope="col">Removal Time</th><th scope="col">Operator</th><th scope="col">Job</th></tr></thead>
                    <tbody>
                        <?php foreach ($removalLog as $removal): ?>
                            <tr>
                                <td><?= htmlspecialchars($removal['hostname'] ?? '') ?></td>
                                <td><?= htmlspecialchars($removal['removed_at'] ? (new DateTimeImmutable($removal['removed_at']))->format('Y-m-d H:i:s T') : 'N/A') ?></td>
                                <td><?= htmlspecialchars($removal['created_by']) ?></td>
                                <td><a class="btn-header" href="?job=<?= (int) $removal['id'] ?>&amp;log_page=<?= $logPage ?>#cleaning-results">#<?= (int) $removal['id'] ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if (!$logError && ($logPage > 1 || $moreRemovals)): ?>
            <nav class="cleaning-log-pages" aria-label="Removal log pages">
                <?php if ($logPage > 1): ?><a class="btn-header" href="?log_page=<?= $logPage - 1 ?>#removal-log">← Previous</a><?php endif; ?>
                <span>Page <?= $logPage ?></span>
                <?php if ($moreRemovals && $logPage < 1000000): ?><a class="btn-header" href="?log_page=<?= $logPage + 1 ?>#removal-log">Next →</a><?php endif; ?>
            </nav>
        <?php endif; ?>
        </div>
    </details>
</main>
<script>
    const removalLog = document.getElementById('removal-log');
    if (window.location.hash === '#removal-log') removalLog.open = true;
    document.getElementById('show-removal-log').addEventListener('click', () => { removalLog.open = true; });
    removalLog.addEventListener('toggle', () => {
        if (!removalLog.open && window.location.hash === '#removal-log') {
            window.history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    });

    document.querySelectorAll('.cleaning-form').forEach(form => form.addEventListener('submit', event => {
        const button = event.submitter;
        if (button?.name === 'single_host') {
            if (!confirm('Remove ' + button.value + ' from Satellite?')) event.preventDefault();
            return;
        }
        const count = event.currentTarget.querySelectorAll('input[name="hosts[]"]:checked').length;
        if (count === 0 || count > <?= SATELLITE_CLEANING_MAX_HOSTS ?>) {
            event.preventDefault();
            alert('Select between 1 and <?= SATELLITE_CLEANING_MAX_HOSTS ?> hosts.');
        } else if (!confirm('Remove ' + count + ' selected host(s) from Satellite?')) {
            event.preventDefault();
        }
    }));
    <?php if (!$isPost && $job && !$job['completed_at']): ?>
    setInterval(() => {
        if (!removalLog.open && !document.getElementById('changelog-modal').open) window.location.reload();
    }, 2500);
    <?php endif; ?>
</script>
</body>
</html>

<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once APP_ROOT . '/onboarding/registration.php';
require_once APP_ROOT . '/app/Domain/inventory.php';
require_admin($pdo);
$is_admin = true;
header('Cache-Control: no-store');

$localTestTimerStatus = 1;
if (function_exists('exec') && is_executable('/usr/bin/systemctl')) {
    exec('/usr/bin/systemctl is-active --quiet mooncrater-onboarding-local.timer 2>/dev/null', $timerOutput, $localTestTimerStatus);
}
$localTestsAvailable = $localTestTimerStatus === 0;

$jobId = filter_input(INPUT_GET, 'job', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$quiet = ($_GET['quiet'] ?? '') === '1';
$jobs = [];
$registrationBatches = [];
$registrationSummary = null;
$collectionRepairs = [];
$lastAssignment = false;
$job = null;
$targets = [];
$completed = 0;
$error = '';
$cleared = $_SESSION['onboarding_history_cleared'] ?? null;
$registrationsCleared = $_SESSION['onboarding_registration_history_cleared'] ?? null;
unset($_SESSION['onboarding_history_cleared'], $_SESSION['onboarding_registration_history_cleared']);
$modeLabels = ['local_test' => 'Local Ansible Test', 'simulation' => 'Simulation', 'registration' => 'Satellite Registration',
    'collection_assignment' => 'Host Collection Assignment'];
try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        require_csrf();
        if (($_POST['action'] ?? '') === 'clear_test_history') {
            $deleted = $pdo->exec("
                DELETE FROM onboarding_simulations
                WHERE (mode = 'local_test' AND (started_at IS NULL OR completed_at IS NOT NULL))
                   OR (mode = 'simulation' AND (completed_at IS NOT NULL
                       OR CURRENT_TIMESTAMP >= created_at + jsonb_array_length(targets) * interval '2 seconds'))
            ");
            audit_event('onboarding_test_history_cleared', ['deleted' => $deleted]);
            $_SESSION['onboarding_history_cleared'] = $deleted;
            header('Location: onboarding_history.php', true, 303);
            exit;
        }
        if (($_POST['action'] ?? '') === 'clear_registration_history') {
            $deleted = $pdo->exec("DELETE FROM onboarding_simulations AS job
                WHERE job.mode = 'registration' AND job.completed_at IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM onboarding_simulations AS pending
                        WHERE pending.registration_group = job.registration_group AND pending.completed_at IS NULL)");
            audit_event('onboarding_registration_history_cleared', ['deleted' => $deleted]);
            $_SESSION['onboarding_registration_history_cleared'] = $deleted;
            header('Location: onboarding_history.php', true, 303);
            exit;
        }
        if (($_POST['action'] ?? '') === 'complete_collection_assignment') {
            $sourceId = filter_var($_POST['source_job'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $pdo->beginTransaction();
            $lookup = $pdo->prepare("SELECT id, targets, outcomes FROM onboarding_simulations
                WHERE id = ? AND mode = 'registration' AND completed_at IS NOT NULL FOR UPDATE");
            $lookup->execute([$sourceId ?: 0]);
            $source = $lookup->fetch();
            $repairs = $source && onboardingRegistrationEnabled() ? onboardingCollectionRepairs($pdo, $source) : [];
            $pending = $pdo->prepare("SELECT id FROM onboarding_simulations WHERE mode = 'collection_assignment'
                AND completed_at IS NULL AND targets -> 0 ->> 'source_job' = ?");
            $pending->execute([(string) $sourceId]);
            $assignmentId = $pending->fetchColumn();
            if ($assignmentId === false && $repairs) {
                $assignmentId = onboardingQueueCollectionAssignment($pdo, (string) $_SESSION['username'], $repairs);
                audit_event('onboarding.collection_assignment_queued', ['job_id' => $assignmentId, 'source_job' => $sourceId, 'hosts' => count($repairs)]);
            }
            $pdo->commit();
            if ($assignmentId !== false) {
                header('Location: onboarding_history.php?job=' . (int) $assignmentId . '#job-details', true, 303);
                exit;
            }
            $error = 'There are no eligible hosts to assign for this job.';
        } elseif ($localTestsAvailable) {
            $statement = $pdo->prepare("INSERT INTO onboarding_simulations (created_by, targets, mode) VALUES (?, CAST(? AS jsonb), 'local_test') RETURNING id");
            $statement->execute([(string) $_SESSION['username'], json_encode([
                ['hostname' => 'localhost-success'],
                ['hostname' => 'localhost-controlled-failure'],
            ], JSON_THROW_ON_ERROR)]);
            header('Location: onboarding_history.php?job=' . (int) $statement->fetchColumn(), true, 303);
            exit;
        }
        if ($error === '') {
            http_response_code(409);
            $error = 'The local Ansible test worker is inactive.';
        }
    }
    $pdo->exec("
        UPDATE onboarding_simulations
        SET completed_at = created_at + jsonb_array_length(targets) * interval '2 seconds'
        WHERE mode = 'simulation' AND completed_at IS NULL
          AND CURRENT_TIMESTAMP >= created_at + jsonb_array_length(targets) * interval '2 seconds'
    ");
    $jobs = $pdo->query("SELECT id, created_by, created_at, started_at, completed_at, mode, batch_number,
        CASE WHEN mode = 'registration' THEN outcomes END AS registration_outcomes,
        jsonb_array_length(targets) AS total FROM onboarding_simulations WHERE mode <> 'cleaning' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
    if ($jobId !== null) {
        $statement = $pdo->prepare("SELECT *, EXTRACT(EPOCH FROM CURRENT_TIMESTAMP - created_at) AS elapsed FROM onboarding_simulations WHERE id = ? AND mode <> 'cleaning'");
        $statement->execute([$jobId]);
        $job = $statement->fetch(PDO::FETCH_ASSOC);
        if ($job) {
            if ($job['registration_group'] !== null) {
                $siblings = $pdo->prepare("SELECT id, batch_number, started_at, completed_at, outcomes, jsonb_array_length(targets) AS total
                    FROM onboarding_simulations WHERE registration_group = ? ORDER BY batch_number");
                $siblings->execute([$job['registration_group']]);
                $registrationBatches = $siblings->fetchAll(PDO::FETCH_ASSOC);
            }
            $targets = json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR);
            $outcomes = json_decode($job['outcomes'], true, flags: JSON_THROW_ON_ERROR);
            $completed = $job['mode'] !== 'simulation' ? count($outcomes) : min(count($targets), max(0, (int) floor((float) $job['elapsed'] / 2)));
            if ($job['mode'] === 'registration') {
                if ($job['completed_at'] !== null && onboardingRegistrationEnabled()) {
                    $collectionRepairs = onboardingCollectionRepairs($pdo, $job);
                    $assignment = $pdo->prepare("SELECT id, completed_at FROM onboarding_simulations WHERE mode = 'collection_assignment'
                        AND targets -> 0 ->> 'source_job' = ? ORDER BY id DESC LIMIT 1");
                    $assignment->execute([(string) $job['id']]);
                    $lastAssignment = $assignment->fetch();
                }
                $completed = count(array_filter($outcomes, static fn ($result) => is_array($result) && empty($result['running'])));
                $group = $registrationBatches ?: [$job + ['total' => count($targets)]];
                if (!array_filter($group, static fn ($batch) => $batch['completed_at'] === null)) {
                    $total = array_sum(array_column($group, 'total'));
                    $successful = 0;
                    foreach ($group as $batch) {
                        foreach (json_decode($batch['outcomes'], true, flags: JSON_THROW_ON_ERROR) as $result) {
                            if (($result['state'] ?? '') === 'Registered and inventory synced') $successful++;
                        }
                    }
                    $registrationSummary = ['successful' => $successful, 'attention' => $total - $successful];
                }
            }
        } else {
            http_response_code(404);
            $error = 'Onboarding job not found.';
        }
    }
} catch (PDOException | JsonException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Onboarding history unavailable: ' . $e->getMessage());
    http_response_code(500);
    $error = 'The onboarding history is unavailable.';
}

$refreshHistory = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $error === '') {
    $visibleJobs = $registrationBatches ?: ($job ? [$job] : $jobs);
    foreach ($visibleJobs as $entry) {
        if ($entry['completed_at'] === null && (($entry['mode'] ?? 'registration') !== 'local_test' || $localTestsAvailable || $entry['started_at'] !== null)) {
            $refreshHistory = true;
            break;
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($refreshHistory): ?><noscript><meta http-equiv="refresh" content="2"></noscript><?php endif; ?>
    <title>Satellite Onboarding History</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .onboarding-history nav { margin-bottom: 20px; }
        .onboarding-history .history-actions { display: flex; flex-wrap: wrap; gap: 10px 12px; }
        .onboarding-history .history-progress { display: grid; gap: 6px; }
        .onboarding-history .history-progress progress { display: block; width: 100%; }
        .onboarding-history .history-host-link { color: #e5e8e8; text-decoration: underline; text-underline-offset: 3px; }
        .onboarding-history .history-host-link:hover { color: #fff; }
        .onboarding-history .recent-jobs summary { display: flex; flex-wrap: wrap; align-items: baseline; gap: 8px; cursor: pointer; }
        .onboarding-history .recent-jobs summary::-webkit-details-marker { display: none; }
        .onboarding-history .recent-jobs summary h2 { display: inline; }
        .onboarding-history .recent-jobs .recent-jobs-toggle { color: #abb2b9; font-size: .85em; }
        .onboarding-history .recent-jobs .when-open,
        .onboarding-history .recent-jobs[open] .when-closed { display: none; }
        .onboarding-history .recent-jobs[open] .when-open { display: inline; }
        .onboarding-history .recent-jobs .history-actions { margin-top: 12px; }
        .onboarding-history .registration-summary { margin: 12px 0 16px; padding: 14px; border: 1px solid #2ecc71; border-radius: 6px; background: rgba(46,204,113,.08); }
        .onboarding-history .registration-summary h3 { margin: 0; color: #7ee2a8; }
        .onboarding-history .registration-summary-warning { border-color: #f1c40f; background: rgba(241,196,15,.08); }
        .onboarding-history .registration-summary-warning h3 { color: #f9db67; }
    </style>
</head>
<body>
<main class="onboarding-page onboarding-history">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <h1>Satellite Onboarding History</h1>
    <nav><a href="satellite_onboarding.php" class="btn-header">← Back to Satellite Server Onboarding</a></nav>
    <?php if ($localTestsAvailable): ?>
        <form method="post" action="onboarding_history.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <button type="submit" class="btn-header">Queue Local Ansible Test</button>
        </form>
        <p>The local test runs two fixed checks on localhost. One succeeds and one intentionally fails.</p>
    <?php endif; ?>
    <?php if ($error !== ''): ?><p role="alert"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <section class="card">
        <?php if ($cleared !== null): ?>
            <p role="status"><?= (int) $cleared ?> test or simulation records deleted.</p>
        <?php endif; ?>
        <?php if ($registrationsCleared !== null): ?>
            <p role="status"><?= (int) $registrationsCleared ?> registration history records deleted.</p>
        <?php endif; ?>
        <details class="recent-jobs" id="recent-onboarding-jobs">
        <summary>
            <span class="when-closed" aria-hidden="true">▸</span>
            <span class="when-open" aria-hidden="true">▾</span>
            <h2>Recent Onboarding Jobs</h2>
            <span class="recent-jobs-toggle when-closed">Show jobs</span>
            <span class="recent-jobs-toggle when-open">Hide jobs</span>
        </summary>
        <div class="history-actions">
            <form method="post" action="onboarding_history.php" onsubmit="return confirm('Permanently delete queued local tests and completed tests and simulations?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <button type="submit" class="btn-header" name="action" value="clear_test_history">Clear Test History</button>
            </form>
            <form method="post" action="onboarding_history.php" onsubmit="return confirm('Permanently delete the history of completed Satellite registration jobs?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <button type="submit" class="btn-header" name="action" value="clear_registration_history">Clear Registration History</button>
            </form>
        </div>
        <?php if ($jobs): ?>
            <div class="table-wrapper">
                <table class="table">
                    <thead><tr><th scope="col">Job</th><th scope="col">Started</th><th scope="col">Operator</th><th scope="col">Hosts</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($jobs as $entry): ?>
                        <?php
                        $successfulHosts = $attentionHosts = 0;
                        if ($entry['mode'] === 'registration') {
                            foreach (json_decode($entry['registration_outcomes'], true) ?? [] as $result) {
                                if (!is_array($result) || !empty($result['running'])) continue;
                                if (($result['state'] ?? '') === 'Registered and inventory synced') {
                                    $successfulHosts++;
                                } else {
                                    $attentionHosts++;
                                }
                            }
                            if ($entry['completed_at'] !== null) {
                                $attentionHosts = (int) $entry['total'] - $successfulHosts;
                            }
                        }
                        ?>
                        <tr>
                            <td><a style="color:#85c1e9;" href="?job=<?= (int) $entry['id'] ?>#job-details">#<?= (int) $entry['id'] ?></a> · <?= htmlspecialchars($modeLabels[$entry['mode']] ?? 'Job') ?><?= $entry['batch_number'] === null ? '' : ' · Batch ' . (int) $entry['batch_number'] ?></td>
                            <td><?= htmlspecialchars($entry['created_at']) ?></td>
                            <td><?= htmlspecialchars($entry['created_by']) ?></td>
                            <td>
                                <?php if ($entry['mode'] === 'registration'): ?>
                                    <?= $successfulHosts ?>/<?= (int) $entry['total'] ?> successful
                                    <?php if ($attentionHosts > 0): ?>
                                        <div style="color:#f9db67;"><?= $attentionHosts ?> need attention</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?= (int) $entry['total'] ?>
                                <?php endif; ?>
                            </td>
                            <td><?= $entry['completed_at'] ? 'Completed' : ($entry['mode'] !== 'simulation' && !$entry['started_at'] ? 'Queued' : 'In progress') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No onboarding jobs yet.</p>
        <?php endif; ?>
        </details>
    </section>
    <?php if ($job && $targets): ?>
        <section class="card" id="job-details">
            <h2><?= htmlspecialchars($modeLabels[$job['mode']] ?? 'Job') ?> #<?= (int) $job['id'] ?></h2>
            <?php if ($registrationSummary !== null): ?>
                <?php $needsAttention = $registrationSummary['attention'] > 0; ?>
                <div class="registration-summary<?= $needsAttention ? ' registration-summary-warning' : '' ?>">
                    <h3 role="status"><span aria-hidden="true"><?= $needsAttention ? '&#9888;' : '&#10003;' ?></span>
                        <?= $needsAttention ? 'Registration finished with issues' : 'Registration completed successfully' ?>
                    </h3>
                    <p><?= (int) $registrationSummary['successful'] ?> host(s) registered and synced<?= $needsAttention ? ' · ' . (int) $registrationSummary['attention'] . ' host(s) need attention' : '' ?>.</p>
                    <p>You can now start a new onboarding job.</p>
                    <form method="post" action="satellite_onboarding.php">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <button type="submit" class="btn-header" name="action" value="reset">New Job</button>
                    </form>
                </div>
            <?php elseif ($job['mode'] === 'registration' && $job['completed_at'] !== null && $registrationBatches): ?>
                <p role="status">This batch has finished. The remaining batches are still in progress or queued.</p>
            <?php endif; ?>
            <?php if ($lastAssignment): ?>
                <p><a class="btn-header" href="?job=<?= (int) $lastAssignment['id'] ?>#job-details">View Host Collection Assignment #<?= (int) $lastAssignment['id'] ?></a></p>
            <?php endif; ?>
            <?php if ($collectionRepairs && (!$lastAssignment || $lastAssignment['completed_at'] !== null)): ?>
                <form method="post" action="onboarding_history.php" onsubmit="return confirm('Add these hosts to their Host Collection on Satellite?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="source_job" value="<?= (int) $job['id'] ?>">
                    <p>These registered hosts need their assignment verified for <strong><?= htmlspecialchars($collectionRepairs[0]['host_collection']) ?></strong>.</p>
                    <ul><?php foreach ($collectionRepairs as $repair): ?><li><?= htmlspecialchars($repair['hostname']) ?></li><?php endforeach; ?></ul>
                    <button class="btn-header" type="submit" name="action" value="complete_collection_assignment">Complete Host Collection Assignment</button>
                </form>
            <?php endif; ?>
            <?php if ($job['mode'] === 'collection_assignment'): ?>
                <p>Host Collection · <?= htmlspecialchars($targets[0]['host_collection']) ?>
                    <?php if (isset($targets[0]['source_job'])): ?>
                        · <a class="history-host-link" href="?job=<?= (int) $targets[0]['source_job'] ?>#job-details">Registration #<?= (int) $targets[0]['source_job'] ?></a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($registrationBatches): ?>
                <h3>Registration batches</h3>
                <p><?= array_sum(array_column($registrationBatches, 'total')) ?> hosts across <?= count($registrationBatches) ?> batches.</p>
                <div class="table-wrapper">
                    <table class="table">
                        <thead><tr><th scope="col">Batch</th><th scope="col">Job</th><th scope="col">Hosts</th><th scope="col">Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($registrationBatches as $batch): ?>
                            <tr>
                                <td><?= (int) $batch['batch_number'] ?></td>
                                <td><a style="color:#85c1e9;" href="?job=<?= (int) $batch['id'] ?><?= $quiet ? '&amp;quiet=1' : '' ?>#job-details" <?= (int) $batch['id'] === $jobId ? 'aria-current="true"' : '' ?>>#<?= (int) $batch['id'] ?></a></td>
                                <td><?= (int) $batch['total'] ?></td>
                                <td><?= $batch['completed_at'] ? 'Completed' : ($batch['started_at'] ? 'In progress' : 'Queued') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <div class="history-progress">
                <label for="progress"><?= $completed ?> of <?= count($targets) ?> completed</label>
                <progress id="progress" value="<?= $completed ?>" max="<?= count($targets) ?>"></progress>
            </div>
            <?php if ($job['mode'] === 'registration'): ?>
                <?php $key = $targets[0]['activation_key'] ?? null; ?>
                <?php if ($key !== null): ?>
                    <p>Activation Key · <?= htmlspecialchars($key['name']) ?></p>
                    <p>Content View / Lifecycle Environment · <?= htmlspecialchars(implode(', ', array_map(
                        static fn ($view) => ($view[0][1] ?? '—') . ' / ' . ($view[1][1] ?? '—'), $key['views']
                    ))) ?></p>
                <?php endif; ?>
                <p>Host Collection · <?= htmlspecialchars($key === null
                    ? ($targets[0]['host_collection'] ?? 'Automatic (shado)')
                    : (implode(', ', array_column($key['collections'], 1)) ?: 'No collections assigned to the key')) ?></p>
                <p><a class="btn-header" href="?job=<?= (int) $job['id'] ?><?= $quiet ? '' : '&amp;quiet=1' ?>#job-details"><?= $quiet ? 'Show Registration Console' : 'Switch to Quiet Mode' ?></a></p>
                <?php if (!$quiet && $job['started_at']): ?>
                    <?php
                    $running = array_filter($outcomes, static fn ($result) => !empty($result['running']));
                    $requestedHost = filter_input(INPUT_GET, 'host', FILTER_VALIDATE_INT);
                    $consoleIndex = $requestedHost !== null && $requestedHost !== false && isset($targets[$requestedHost])
                        ? $requestedHost
                        : (array_key_first($running) ?? min($completed, count($targets) - 1));
                    $consoleHost = $targets[$consoleIndex];
                    $consoleOutcome = $outcomes[$consoleIndex] ?? [];
                    ?>
                    <h3>Registration Console · <?= htmlspecialchars($consoleHost['fqdn'] ?? $consoleHost['hostname']) ?></h3>
                    <pre aria-label="Registration progress" style="background:#111820;color:#e5e8e8;padding:12px;border-radius:5px;max-height:20rem;overflow:auto;white-space:pre-wrap;overflow-wrap:anywhere;"><?php
                        $steps = $consoleOutcome['steps'] ?? [];
                        if (isset($consoleOutcome['state'])) $steps[] = $consoleOutcome['state'];
                        echo htmlspecialchars(implode("\n", $steps ?: ['Waiting for the worker…']));
                    ?></pre>
                <?php endif; ?>
            <?php endif; ?>
            <div class="table-wrapper">
                <table class="table">
                    <thead><tr><th scope="col">Host</th><th scope="col">Outcome</th></tr></thead>
                    <tbody>
                    <?php foreach ($targets as $index => $host): ?>
                        <tr>
                            <td>
                                <?php $hostName = htmlspecialchars($host['fqdn'] ?? $host['matches'][0] ?? $host['hostname']); ?>
                                <?php if ($job['mode'] === 'registration' && !$quiet && $job['started_at']): ?>
                                    <a class="history-host-link" href="?job=<?= (int) $job['id'] ?>&amp;host=<?= $index ?>#job-details"><?= $hostName ?></a>
                                <?php else: ?>
                                    <?= $hostName ?>
                                <?php endif; ?>
                                <?php if (isset($host['ssh_ip'])): ?><div>SSH IP <?= htmlspecialchars($host['ssh_ip']) ?></div><?php endif; ?>
                            </td>
                            <td><?php if ($job['mode'] === 'registration' && isset($outcomes[$index])): ?>
                                    <?= htmlspecialchars($outcomes[$index]['state'] ?? 'In progress') ?>
                                    <?php if (isset($outcomes[$index]['bootstrap_failure'])): ?>
                                        <div><?= htmlspecialchars($outcomes[$index]['bootstrap_failure']) ?></div>
                                    <?php endif; ?>
                                <?php elseif ($job['mode'] === 'collection_assignment'): ?>
                                    <?= htmlspecialchars($outcomes[$index]['state'] ?? ($job['started_at'] && $index === $completed ? 'In progress' : 'Queued')) ?>
                                <?php elseif ($job['mode'] === 'registration'): ?>
                                    Queued
                                <?php elseif ($job['mode'] !== 'simulation'): ?>
                                <?php if (isset($outcomes[$index])): ?>
                                    <?= $outcomes[$index]['exit_code'] === 0 ? 'Passed' : 'Failed' ?> (exit <?= (int) $outcomes[$index]['exit_code'] ?>)
                                <?php else: ?>
                                    <?= $job['started_at'] && $index === $completed ? 'In progress' : 'Queued' ?>
                                <?php endif; ?>
                            <?php else: ?><?= $index < $completed
                                ? ($host['status'] === 'registered' ? 'Re-registration simulated' : 'Registration simulated')
                                : ($index === $completed ? 'In progress' : 'Queued') ?><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</main>
<script>
    const recentJobs = document.getElementById('recent-onboarding-jobs');
    recentJobs.open = history.state?.recentOnboardingJobsOpen === true;
    recentJobs.addEventListener('toggle', () => {
        history.replaceState({...history.state, recentOnboardingJobsOpen: recentJobs.open}, '');
    });
    <?php if ($refreshHistory): ?>
    setInterval(() => {
        if (!document.getElementById('changelog-modal').open) window.location.reload();
    }, 2000);
    <?php endif; ?>
</script>
</body>
</html>

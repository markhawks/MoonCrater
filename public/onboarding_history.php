<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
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
$job = null;
$targets = [];
$completed = 0;
$error = '';
$cleared = $_SESSION['onboarding_history_cleared'] ?? null;
$registrationsCleared = $_SESSION['onboarding_registration_history_cleared'] ?? null;
unset($_SESSION['onboarding_history_cleared'], $_SESSION['onboarding_registration_history_cleared']);
$modeLabels = ['local_test' => 'Local Ansible Test', 'simulation' => 'Simulation', 'registration' => 'Satellite Registration'];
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
        if ($localTestsAvailable) {
            $statement = $pdo->prepare("INSERT INTO onboarding_simulations (created_by, targets, mode) VALUES (?, CAST(? AS jsonb), 'local_test') RETURNING id");
            $statement->execute([(string) $_SESSION['username'], json_encode([
                ['hostname' => 'localhost-success'],
                ['hostname' => 'localhost-controlled-failure'],
            ], JSON_THROW_ON_ERROR)]);
            header('Location: onboarding_history.php?job=' . (int) $statement->fetchColumn(), true, 303);
            exit;
        }
        http_response_code(409);
        $error = 'The local Ansible test worker is inactive.';
    }
    $pdo->exec("
        UPDATE onboarding_simulations
        SET completed_at = created_at + jsonb_array_length(targets) * interval '2 seconds'
        WHERE mode = 'simulation' AND completed_at IS NULL
          AND CURRENT_TIMESTAMP >= created_at + jsonb_array_length(targets) * interval '2 seconds'
    ");
    $jobs = $pdo->query("SELECT id, created_by, created_at, started_at, completed_at, mode, batch_number,
        jsonb_array_length(targets) AS total FROM onboarding_simulations WHERE mode <> 'cleaning' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
    if ($jobId !== null) {
        $statement = $pdo->prepare("SELECT *, EXTRACT(EPOCH FROM CURRENT_TIMESTAMP - created_at) AS elapsed FROM onboarding_simulations WHERE id = ? AND mode <> 'cleaning'");
        $statement->execute([$jobId]);
        $job = $statement->fetch(PDO::FETCH_ASSOC);
        if ($job) {
            if ($job['registration_group'] !== null) {
                $siblings = $pdo->prepare("SELECT id, batch_number, started_at, completed_at, jsonb_array_length(targets) AS total
                    FROM onboarding_simulations WHERE registration_group = ? ORDER BY batch_number");
                $siblings->execute([$job['registration_group']]);
                $registrationBatches = $siblings->fetchAll(PDO::FETCH_ASSOC);
            }
            $targets = json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR);
            $outcomes = json_decode($job['outcomes'], true, flags: JSON_THROW_ON_ERROR);
            $completed = $job['mode'] !== 'simulation' ? count($outcomes) : min(count($targets), max(0, (int) floor((float) $job['elapsed'] / 2)));
            if ($job['mode'] === 'registration' && !empty($outcomes[$completed - 1]['running'])) {
                $completed--;
            }
        } else {
            http_response_code(404);
            $error = 'Onboarding job not found.';
        }
    }
} catch (PDOException | JsonException $e) {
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
        <h2>Recent Onboarding Jobs</h2>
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
        <?php if ($cleared !== null): ?>
            <p role="status"><?= (int) $cleared ?> test or simulation records deleted.</p>
        <?php endif; ?>
        <?php if ($registrationsCleared !== null): ?>
            <p role="status"><?= (int) $registrationsCleared ?> registration history records deleted.</p>
        <?php endif; ?>
        <?php if ($jobs): ?>
            <div class="table-wrapper">
                <table class="table">
                    <thead><tr><th scope="col">Job</th><th scope="col">Started</th><th scope="col">Operator</th><th scope="col">Hosts</th><th scope="col">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($jobs as $entry): ?>
                        <tr>
                            <td><a style="color:#85c1e9;" href="?job=<?= (int) $entry['id'] ?>#job-details">#<?= (int) $entry['id'] ?></a> · <?= htmlspecialchars($modeLabels[$entry['mode']] ?? 'Job') ?><?= $entry['batch_number'] === null ? '' : ' · Batch ' . (int) $entry['batch_number'] ?></td>
                            <td><?= htmlspecialchars($entry['created_at']) ?></td>
                            <td><?= htmlspecialchars($entry['created_by']) ?></td>
                            <td><?= (int) $entry['total'] ?></td>
                            <td><?= $entry['completed_at'] ? 'Completed' : ($entry['mode'] !== 'simulation' && !$entry['started_at'] ? 'Queued' : 'In progress') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p>No onboarding jobs yet.</p>
        <?php endif; ?>
    </section>
    <?php if ($job && $targets): ?>
        <section class="card" id="job-details">
            <h2><?= htmlspecialchars($modeLabels[$job['mode']] ?? 'Job') ?> #<?= (int) $job['id'] ?></h2>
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
                    $consoleIndex = min($completed, count($targets) - 1);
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
                            <td><?= htmlspecialchars($host['fqdn'] ?? $host['matches'][0] ?? $host['hostname']) ?></td>
                            <td><?php if ($job['mode'] === 'registration' && isset($outcomes[$index])): ?>
                                    <?= htmlspecialchars($outcomes[$index]['state'] ?? 'In progress') ?>
                                    <?php if (isset($outcomes[$index]['bootstrap_failure'])): ?>
                                        <div><?= htmlspecialchars($outcomes[$index]['bootstrap_failure']) ?></div>
                                    <?php endif; ?>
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
<?php if ($refreshHistory): ?>
<script>
    setInterval(() => {
        if (!document.getElementById('changelog-modal').open) window.location.reload();
    }, 2000);
</script>
<?php endif; ?>
</body>
</html>

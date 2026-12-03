#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$configFile = getenv('MOONCRATER_ENV_FILE') ?: '/etc/mooncrater/apache-env.conf';
if (getenv('DB_USER') === false && is_readable($configFile)) {
    foreach (file($configFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*SetEnv\s+(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS)\s+(.+?)\s*$/', $line, $match)) {
            putenv($match[1] . '=' . trim($match[2], '"'));
        }
    }
}
define('APP_MIGRATING', true);
require __DIR__ . '/../app/config.php';
require_once APP_ROOT . '/onboarding/registration.php';

$hostWorker = ($argv[1] ?? '') === '--registration-host';
$mode = $hostWorker || ($argv[1] ?? '') === '--registration' ? 'registration' : 'local_test';
if ($mode === 'registration') {
    require_once APP_ROOT . '/app/Domain/inventory.php';
    require_once APP_ROOT . '/onboarding/hammer.php';
    if (!onboardingRegistrationEnabled() || !is_readable(ONBOARDING_REGISTRATION_PROFILE)) exit(1);
}
if (!is_executable('/usr/bin/ansible-playbook')) {
    fwrite(STDERR, "Install ansible-core to process local onboarding tests.\n");
    exit(1);
}

if ($hostWorker) {
    $jobId = filter_var($argv[2] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $index = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($jobId === false || $index === false) exit(2);
    $lookup = $pdo->prepare("SELECT id, targets, mode FROM onboarding_simulations
        WHERE id = ? AND mode = 'registration' AND started_at IS NOT NULL AND completed_at IS NULL");
    $lookup->execute([$jobId]);
    $job = $lookup->fetch();
    if (!$job) exit(2);
    $job['ssh_credentials'] = stream_get_contents(STDIN, 16384);
} else {
    $job = onboardingClaimJob($pdo, $mode);
}
if ($job === false) {
    if ($mode === 'registration') onboardingRefreshSatelliteMetadata($pdo);
    exit(0);
}
$jobId = $job['id'];
$mode = $job['mode'];

$outcomes = [];
$save = $pdo->prepare('UPDATE onboarding_simulations SET outcomes = CAST(? AS jsonb) WHERE id = ?');
if ($mode === 'collection_assignment') {
    foreach (json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR) as $target) {
        $hostname = $target['hostname'] ?? '';
        $collection = onboardingNormalizeHostCollection($target['host_collection'] ?? '');
        $outcomes[] = is_string($hostname) && is_valid_hostname($hostname) && $collection !== null && $collection !== ''
            ? (onboardingReadSatelliteMetadata('--assign-collection', $hostname, $collection)
                ?? ['state' => 'Satellite request failed; verify before retrying'])
            : ['state' => 'Invalid host or collection'];
        $save->execute([json_encode($outcomes, JSON_THROW_ON_ERROR), $jobId]);
    }
    $done = $pdo->prepare('UPDATE onboarding_simulations SET completed_at = CURRENT_TIMESTAMP WHERE id = ?');
    $done->execute([$jobId]);
    onboardingRefreshSatelliteMetadata($pdo);
    exit;
}
if ($mode === 'cleaning') {
    require_once APP_ROOT . '/app/Domain/satellite_cleaning.php';
    foreach (json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR) as $target) {
        $hostname = $target['hostname'] ?? '';
        $criterion = $target['criterion'] ?? SATELLITE_CLEANING_MISSING;
        $candidate = in_array($criterion, [SATELLITE_CLEANING_MISSING, SATELLITE_CLEANING_UNHEALTHY], true)
            ? (satellite_cleaning_candidates($pdo, $criterion)[$hostname] ?? null) : null;
        $state = $candidate && satellite_cleaning_selectable($candidate)
            ? satellite_cleaning_remove($hostname, ONBOARDING_REGISTRATION_PROFILE, $criterion)
            : 'Skipped: host is no longer an eligible cleaning candidate';
        $outcome = ['state' => $state];
        if (in_array($state, [SATELLITE_CLEANING_REMOVED, SATELLITE_CLEANING_ABSENT], true)) {
            $outcome['verified_at'] = date(DATE_ATOM);
            $pdo->beginTransaction();
            try {
                $pdo->exec('LOCK TABLE satellite_import_runs IN SHARE ROW EXCLUSIVE MODE');
                $outcome['local_removed'] = satellite_cleaning_remove_local_candidate($pdo, $hostname, $criterion);
                $outcomes[] = $outcome;
                $save->execute([json_encode($outcomes, JSON_THROW_ON_ERROR), $jobId]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } else {
            $outcomes[] = $outcome;
            $save->execute([json_encode($outcomes, JSON_THROW_ON_ERROR), $jobId]);
        }
    }
    $done = $pdo->prepare('UPDATE onboarding_simulations SET completed_at = CURRENT_TIMESTAMP WHERE id = ?');
    $done->execute([$jobId]);
    exit;
}
if ($mode === 'registration') {
    $targets = json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR);
    $saveHost = $pdo->prepare("UPDATE onboarding_simulations
        SET outcomes = jsonb_set(outcomes, ARRAY[CAST(? AS text)], CAST(? AS jsonb), false) WHERE id = ?");
    if (!$hostWorker) {
        $save->execute([json_encode(array_fill(0, count($targets), null), JSON_THROW_ON_ERROR), $jobId]);
        $next = 0;
        $workers = [];
        while ($next < count($targets) || $workers) {
            while ($next < count($targets) && count($workers) < ONBOARDING_REGISTRATION_PARALLEL_HOSTS) {
                $process = proc_open([PHP_BINARY, __FILE__, '--registration-host', (string) $jobId, (string) $next],
                    [['pipe', 'r'], ['file', '/dev/null', 'w'], STDERR], $pipes);
                if (is_resource($process)) {
                    fwrite($pipes[0], $job['ssh_credentials'] ?? '');
                    fclose($pipes[0]);
                    $workers[$next] = $process;
                } else {
                    $saveHost->execute([$next, json_encode(['state' => 'Could not start the host worker']), $jobId]);
                }
                $next++;
            }
            foreach ($workers as $slot => $process) {
                $workerStatus = proc_get_status($process);
                if ($workerStatus['running']) continue;
                proc_close($process);
                unset($workers[$slot]);
                if ($workerStatus['exitcode'] !== 0) {
                    $saveHost->execute([$slot, json_encode(['state' => 'Host worker interrupted; verify before retrying']), $jobId]);
                }
            }
            if ($workers) usleep(100000);
        }
        $done = $pdo->prepare('UPDATE onboarding_simulations SET completed_at = CURRENT_TIMESTAMP WHERE id = ?');
        $done->execute([$jobId]);
        onboardingRefreshSatelliteMetadata($pdo);
        exit;
    }
    if (!isset($targets[$index])) exit(2);
    try {
        $credentials = onboardingOpenSshCredentials($job['ssh_credentials'] ?? '');
    } catch (RuntimeException | JsonException $e) {
        $credentials = null;
    }
    unset($job['ssh_credentials']);
    $protected = $pdo->prepare("SELECT 1 FROM inventory_satellite WHERE lower(hostname) = ? AND role IN ('satellite', 'capsule')");
    $visibleTasks = array_fill_keys([
        'Gathering Facts',
        'Read site information',
        'Read canonical hostname',
        'Verify the target identity before modifying it',
        'Check whether Subscription Manager is installed',
        'Install missing Subscription Manager with osupdate',
        'Check Subscription Manager configuration',
        'Determine registration profile',
        'Create or find the host collection',
        'Generate the registration command',
        'Find repository files on the approved target',
        'Remove existing repository files before registration',
        'Execute the Satellite registration command',
        'Find the registered host in the expected organization',
        'Find the host collection ID',
        'Add the host without changing existing collection members',
    ], true);
    $bootstrapFailures = [
        'dns' => 'Bootstrap could not resolve Satellite or its proxy',
        'connection' => 'Bootstrap could not connect to Satellite or its proxy',
        'tls' => 'Bootstrap failed during TLS negotiation or certificate validation',
        'http' => 'Satellite or its proxy returned an HTTP error to the bootstrap',
        'shell' => 'Bootstrap returned a shell syntax error',
        'unknown' => 'Bootstrap script exited with an error',
    ];
    $target = $targets[$index];
    $fqdn = $target['fqdn'] ?? '';
    $outcome = ['state' => 'Precheck rejected', 'steps' => []];
    $report = static function (string $step) use ($saveHost, $jobId, $index, &$outcome): void {
        if (in_array($step, $outcome['steps'], true)) return;
        $outcome['steps'][] = $step;
        $saveHost->execute([$index, json_encode(['running' => true, 'steps' => $outcome['steps']], JSON_THROW_ON_ERROR), $jobId]);
    };
    try {
        $report('Verify approved target and live Satellite inventory');
        $hostCollection = onboardingNormalizeHostCollection($target['host_collection'] ?? '');
        if ($hostCollection === null) {
            $outcome['state'] = 'Invalid Host Collection name';
            throw new RuntimeException('Invalid Host Collection name.');
        }
        $activationKey = $target['activation_key'] ?? null;
        if ($activationKey !== null) {
            $outcome['state'] = 'Activation key changed or could not be verified';
            $report('Verify activation key and its Satellite assignments');
            if ($hostCollection !== '' || !is_int($activationKey['id'] ?? null)
                || onboardingReadSatelliteMetadata($activationKey['id']) != $activationKey) {
                throw new RuntimeException('Activation key verification failed.');
            }
        }
        if ($credentials === null) {
            $outcome['state'] = 'Target SSH credentials unavailable';
            throw new RuntimeException('Target SSH credentials unavailable.');
        }
        if (!onboardingRegistrationEnabled()) throw new RuntimeException('Registration disabled.');
        if (!is_string($fqdn) || !str_contains($fqdn, '.') || !is_valid_hostname($fqdn)
            || filter_var($fqdn, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Invalid target identity.');
        }
        $sshIp = $target['ssh_ip'] ?? null;
        if ($sshIp !== null && (!is_string($sshIp) || !filter_var($sshIp, FILTER_VALIDATE_IP))) {
            $outcome['state'] = 'Invalid manual SSH IP';
            throw new RuntimeException('Invalid manual SSH IP.');
        }
        $protected->execute([$fqdn]);
        if ($protected->fetchColumn() !== false) throw new RuntimeException('Infrastructure host is protected.');
        $find = static function () use ($fqdn): array {
            $inventory = onboardingHammerInventory([$fqdn]);
            if ($inventory === null) throw new RuntimeException('Live Hammer is required.');
            return array_values(array_filter($inventory, static fn (array $row): bool => $row['name'] === $fqdn));
        };
        $existing = $find();
        $expectedExisting = $target['status'] === 'registered' && ($target['matches'] ?? []) === [$fqdn];
        if (count($existing) !== ($expectedExisting ? 1 : 0)) throw new RuntimeException('Satellite inventory changed.');
        $outcome['state'] = 'Ansible failed';
        $varsFile = tempnam('/dev/shm', 'mooncrater-vars-');
        if ($varsFile === false || dirname($varsFile) !== '/dev/shm') {
            if (is_string($varsFile)) unlink($varsFile);
            throw new RuntimeException('Unable to allocate a temporary credential file in memory.');
        }
        try {
            $connection = $sshIp === null ? [] : ['ansible_host' => $sshIp];
            $payload = json_encode($credentials + $connection + [
                'mooncrater_host_collection' => $hostCollection,
                'mooncrater_activation_key' => $activationKey['name'] ?? '',
            ], JSON_THROW_ON_ERROR);
            if (!chmod($varsFile, 0600) || file_put_contents($varsFile, $payload) !== strlen($payload)) {
                throw new RuntimeException('Unable to write temporary Ansible variables.');
            }
            unset($payload);
            $process = proc_open(
            ['/usr/bin/timeout', '--kill-after=10s', '600s', '/usr/bin/ansible-playbook',
                '-i', $fqdn . ',', APP_ROOT . '/onboarding/register.yml',
                '--ssh-common-args=-o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -o UserKnownHostsFile=/dev/null -o GlobalKnownHostsFile=/dev/null',
                '-e', '@' . ONBOARDING_REGISTRATION_PROFILE,
                '-e', '@' . $varsFile],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            '/tmp',
            ['PATH' => '/usr/bin:/bin', 'HOME' => '/var/lib/mooncrater-onboarding',
                'NO_PROXY' => getenv('NO_PROXY') ?: '', 'no_proxy' => getenv('no_proxy') ?: '',
                'ANSIBLE_CONFIG' => '/etc/mooncrater/onboarding-ansible.cfg', 'ANSIBLE_HOST_KEY_CHECKING' => 'False',
                'ANSIBLE_NOCOLOR' => '1', 'ANSIBLE_STDOUT_CALLBACK' => 'default']
            );
            $outcome['exit_code'] = 127;
            if (is_resource($process)) {
                try {
                    // Persist approved task headings and fixed bootstrap diagnostics only.
                    while (($line = fgets($pipes[1], 4096)) !== false) {
                        if (preg_match('/\ATASK \[([^\]]+)\] \*+\s*\z/', $line, $match) && isset($visibleTasks[$match[1]])) {
                            $report($match[1]);
                        }
                        if (preg_match('/"msg":\s*"MoonCrater bootstrap ([a-z]+) rc=([0-9]{1,3})"/', $line, $match)
                            && isset($bootstrapFailures[$match[1]])) {
                            $outcome['bootstrap_failure'] = $bootstrapFailures[$match[1]] . ' (exit ' . (int) $match[2] . ')';
                            $report($outcome['bootstrap_failure']);
                        }
                        if (preg_match('/"msg":\s*"MoonCrater preflight: \/etc\/rhsm\/rhsm\.conf is missing or empty"/', $line)) {
                            $outcome['state'] = 'Missing or empty /etc/rhsm/rhsm.conf';
                            $report($outcome['state']);
                        }
                    }
                } finally {
                    fclose($pipes[1]);
                    $outcome['exit_code'] = proc_close($process);
                }
            }
        } finally {
            unlink($varsFile);
        }
        if ($outcome['exit_code'] !== 0) {
            $reachedRegistration = in_array('Execute the Satellite registration command', $outcome['steps'], true);
            if ($outcome['exit_code'] === 4) {
                $outcome['state'] = 'Target unreachable by Ansible over SSH';
            } elseif (isset($outcome['bootstrap_failure'])) {
                $outcome['state'] = 'Satellite bootstrap failed';
            } elseif (in_array('Install missing Subscription Manager with osupdate', $outcome['steps'], true)
                && !in_array('Check Subscription Manager configuration', $outcome['steps'], true)) {
                $outcome['state'] = 'Subscription Manager installation with osupdate failed';
            }
            if ($expectedExisting || !$reachedRegistration) {
                throw new RuntimeException('Ansible failed before registration could be confirmed.');
            }
        }
        $outcome['state'] = match ($outcome['exit_code']) {
            0 => 'Satellite verification failed',
            124 => 'Ansible timed out; host not confirmed on Satellite',
            default => 'Registration command failed; host not confirmed on Satellite',
        };
        $report('Confirm registration with Hammer');
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $matches = $find();
            if ($matches || $attempt === 2) break;
            sleep(3);
        }
        if (count($matches) !== 1) throw new RuntimeException('Registered host not confirmed.');
        $outcome['state'] = 'Inventory sync failed';
        $report('Update MoonCrater inventory');
        onboardingSyncRegisteredHost($pdo, $matches[0]);
        $outcome['state'] = match ($outcome['exit_code']) {
            0 => 'Registered and inventory synced',
            124 => 'Host found and synced; Ansible timed out',
            default => 'Host found and synced; Ansible reported an error',
        };
    } catch (RuntimeException | JsonException $e) {
        // Save only the failed stage. Ansible output can contain registration credentials.
    }
    $saveHost->execute([$index, json_encode($outcome, JSON_THROW_ON_ERROR), $jobId]);
    exit;
}
foreach (['success', 'failure'] as $expected) {
    $process = proc_open(
        ['/usr/bin/timeout', '30s', '/usr/bin/ansible-playbook', '-i', 'localhost,',
            APP_ROOT . '/onboarding/local-test.yml', '-e', 'local_test_outcome=' . $expected],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        '/tmp',
        ['PATH' => '/usr/bin:/bin', 'ANSIBLE_HOME' => sys_get_temp_dir() . '/mooncrater-ansible-' . getmypid(),
            'ANSIBLE_CONFIG' => APP_ROOT . '/onboarding/local-test.cfg', 'ANSIBLE_NOCOLOR' => '1']
    );
    $code = is_resource($process) ? proc_close($process) : 127;
    $outcomes[] = ['expected' => $expected, 'exit_code' => $code];
    $save->execute([json_encode($outcomes, JSON_THROW_ON_ERROR), $jobId]);
}
$finish = $pdo->prepare('UPDATE onboarding_simulations SET completed_at = CURRENT_TIMESTAMP WHERE id = ?');
$finish->execute([$jobId]);

<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_once APP_ROOT . '/onboarding/hammer.php';
require_once APP_ROOT . '/onboarding/registration.php';
require_once APP_ROOT . '/app/Domain/inventory.php';
require_once APP_ROOT . '/app/Domain/onboarding_dns.php';
require_admin($pdo);
$is_admin = true;

function onboardingGetentHosts(string $query, float $deadline): array
{
    if (microtime(true) >= $deadline || !function_exists('proc_open') || !is_valid_hostname($query)) return [];
    $process = proc_open(
        ['/usr/bin/timeout', '1s', '/usr/bin/getent', 'hosts', $query],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) return [];
    $output = stream_get_contents($pipes[1], 8192);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !is_string($output)) return [];
    $records = [];
    foreach (preg_split('/\R/', trim($output)) as $line) {
        $fields = preg_split('/\s+/', trim($line));
        $name = rtrim(strtolower($fields[1] ?? ''), '.');
        if (filter_var($fields[0] ?? '', FILTER_VALIDATE_IP) && $name !== ''
            && !filter_var($name, FILTER_VALIDATE_IP) && is_valid_hostname($name)) {
            $records[] = ['ip' => $fields[0], 'name' => $name];
        }
    }
    return $records;
}

function onboardingResolveFqdn(string $hostname, callable $lookup): array
{
    $forward = $lookup($hostname);
    $forwardNames = array_unique(array_column($forward, 'name'));
    $reverseNames = [];
    $confirmed = [];
    $addresses = [];
    foreach (array_unique(array_column($forward, 'ip')) as $ip) {
        $addresses[$ip] = [];
        foreach ($lookup($ip) as $record) {
            $name = $record['name'];
            $reverseNames[$name] = true;
            $addresses[$ip][$name] = true;
            if (!str_contains($name, '.')) continue;
            foreach ($lookup($name) as $verified) {
                if (inet_pton($verified['ip']) === inet_pton($ip)) $confirmed[$name] = true;
            }
        }
    }
    return [
        'fqdn' => count($confirmed) === 1 ? array_key_first($confirmed) : null,
        'forward' => array_values($forwardNames),
        'reverse' => array_keys($reverseNames),
        'confirmed' => array_keys($confirmed),
        'addresses' => array_map('array_keys', $addresses),
    ];
}

function matchSatelliteInventory(PDO $pdo, array $hostnames): array
{
    if (!$hostnames) return [];

    $live = onboardingHammerInventory($hostnames);
    $memberships = $live === null ? null : onboardingHostCollectionMemberships($pdo);
    if ($live === null) {
    $marks = implode(',', array_fill(0, count($hostnames), '?'));
    $statement = $pdo->prepare("
        WITH inventory AS (
            SELECT rtrim(lower(btrim(hostname)), '.') AS name, last_checkin, status
            FROM inventory_satellite
        )
        SELECT name, last_checkin, status FROM inventory
        WHERE name IN ($marks) OR split_part(name, '.', 1) IN ($marks)
    ");
    $statement->execute(array_merge($hostnames, $hostnames));
    }
    $byName = $byShortName = [];
    foreach ($live ?? $statement->fetchAll(PDO::FETCH_ASSOC) as $record) {
        $name = $record['name'];
        $short = explode('.', $name, 2)[0];
        $byName[$name][$name] = $record;
        $byShortName[$short][$name] = $record;
    }

    $result = [];
    $diagnosticNames = [];
    $seen = [];
    $seenFqdns = [];
    $dnsDeadline = microtime(true) + 15;
    $dnsLookups = [];
    $lookup = static function (string $query) use ($dnsDeadline, &$dnsLookups): array {
        return $dnsLookups[$query] ??= onboardingGetentHosts($query, $dnsDeadline);
    };
    foreach ($hostnames as $hostname) {
        $matches = str_contains($hostname, '.') ? ($byName[$hostname] ?? []) : ($byShortName[$hostname] ?? []);
        $record = count($matches) === 1 ? reset($matches) : null;
        $status = 'not_found';
        if (count($matches) > 1) {
            $status = 'ambiguous';
        } elseif ($record !== null) {
            $status = isset($seen[$record['name']]) ? 'duplicate' :
                (in_array($record['status'], ['active', 'unhealthy'], true) ? 'registered' : 'historical');
            $seen[$record['name']] = true;
        }
        $fqdn = null;
        $dns = null;
        if (count($matches) <= 1) {
            $candidate = $record['name'] ?? $hostname;
            if (str_contains($candidate, '.') && !str_ends_with($candidate, '.local')) {
                $fqdn = $candidate;
                if (!filter_var($candidate, FILTER_VALIDATE_IP)) $diagnosticNames[count($result)] = $candidate;
            } elseif (microtime(true) < $dnsDeadline) {
                $dns = onboardingResolveFqdn($candidate, $lookup);
                $dns['complete'] = microtime(true) < $dnsDeadline;
                $fqdn = $dns['fqdn'];
            }
        }
        if ($fqdn !== null) {
            if (!$matches && isset($byName[$fqdn])) {
                $matches = $byName[$fqdn];
                $record = reset($matches);
                $status = in_array($record['status'], ['active', 'unhealthy'], true) ? 'registered' : 'historical';
            }
            if (isset($seenFqdns[$fqdn])) $status = 'duplicate';
            $seenFqdns[$fqdn] = true;
        }
        $result[] = [
            'hostname' => $hostname,
            'status' => $status,
            'matches' => array_keys($matches),
            'last_checkin' => $record['last_checkin'] ?? '',
            'host_collections' => $memberships !== null && isset($record['id']) ? ($memberships[$record['id']] ?? []) : null,
            'source' => $live === null ? 'local' : 'hammer',
            'fqdn' => $fqdn,
            'dns' => $dns,
        ];
    }
    foreach ($diagnosticNames as $index => $candidate) {
        if (microtime(true) >= $dnsDeadline) break;
        $result[$index]['dns'] = onboardingResolveFqdn($candidate, $lookup) + ['complete' => microtime(true) < $dnsDeadline];
    }
    return $result;
}

function onboardingCheckManualTargets(array $hosts, array $addresses, array $names): array
{
    $overrides = [];
    foreach ($hosts as $hostname => $host) {
        $address = $addresses[$hostname] ?? '';
        $name = $names[$hostname] ?? '';
        if (!is_string($address) || !is_string($name)) throw new InvalidArgumentException('Invalid manual SSH target.');
        $address = trim($address);
        $name = rtrim(strtolower(trim($name)), '.');
        if ($address === '' && $name === '') continue;
        $dns = $host['dns'] ?? null;
        if ($host['source'] !== 'hammer' || ($host['fqdn'] && (empty($dns['complete']) || onboardingDnsReason($dns) === null))
            || !filter_var($address, FILTER_VALIDATE_IP)
            || !str_contains($name, '.') || filter_var($name, FILTER_VALIDATE_IP) || !is_valid_hostname($name)) {
            throw new InvalidArgumentException("Enter a valid SSH IP and canonical FQDN for {$hostname}.");
        }
        if ($host['status'] === 'registered' && $host['matches'] !== [$name]) {
            throw new InvalidArgumentException("The canonical FQDN for {$hostname} must match its Satellite record.");
        }
        $overrides[$hostname] = ['fqdn' => $name, 'ssh_ip' => inet_ntop(inet_pton($address))];
    }
    if (!$overrides) return $hosts;
    $inventory = onboardingHammerInventory(array_column($overrides, 'fqdn'));
    if ($inventory === null) throw new RuntimeException('Live Hammer verification is required for manual SSH targets.');
    $matches = array_count_values(array_column($inventory, 'name'));
    foreach ($overrides as $hostname => $override) {
        $count = $matches[$override['fqdn']] ?? 0;
        if ($count > 1) throw new InvalidArgumentException("Satellite returned multiple matches for {$override['fqdn']}.");
        $hosts[$hostname] = $override + [
            'status' => $count === 1 ? 'registered' : 'not_found',
            'matches' => $count === 1 ? [$override['fqdn']] : [],
        ] + $hosts[$hostname];
    }
    return $hosts;
}

$preview = null;
$failure = '';
$inventoryInput = '';
$targetCredentialsAllowed = is_file('/etc/mooncrater/onboarding-allow-http')
    || (!empty($_SERVER['HTTPS']) && strcasecmp((string) $_SERVER['HTTPS'], 'off') !== 0);
$review = [];
$needsReregistration = false;
$previewToken = '';
$hostCollectionInput = '';
$activationKeyInput = '';
$manualAddresses = [];
$manualNames = [];
$activationKeys = onboardingRegistrationEnabled() && $targetCredentialsAllowed ? onboardingActivationKeyCatalog($pdo) : [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'reset') {
    require_csrf();
    unset($_SESSION['satellite_onboarding_preview']);
    header('Location: satellite_onboarding.php', true, 303);
    exit;
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($_POST['action'] ?? '', ['review', 'confirm'], true)) {
    require_csrf();
    $draft = $_SESSION['satellite_onboarding_preview'] ?? null;
    $token = $_POST['preview_token'] ?? null;
    $selected = $_POST['targets'] ?? [];
    if (!is_array($draft) || !is_string($token) || !hash_equals($draft['token'], $token) || $draft['expires'] < time()) {
        $failure = 'This preview has expired or been replaced. Validate the inventory again.';
    } elseif (!is_array($selected) || !$selected || count($selected) > count($draft['hosts'])) {
        $failure = 'Select at least one eligible host.';
    } else {
        $previewToken = $token;
        $inventoryInput = $draft['input'];
        $preview = $draft['preview'];
        $selectedHosts = [];
        foreach ($selected as $hostname) {
            if (!is_string($hostname) || !isset($draft['hosts'][$hostname]) || isset($selectedHosts[$hostname])) {
                $failure = 'The selection contains an invalid or duplicate target.';
                break;
            }
            $selectedHosts[$hostname] = $draft['hosts'][$hostname];
        }
        if ($failure === '') {
            if ($_POST['action'] === 'review') {
                unset($_SESSION['satellite_onboarding_preview']['reviewed_hosts']);
                $manualAddresses = is_array($_POST['manual_ssh_ip'] ?? null) ? $_POST['manual_ssh_ip'] : [];
                $manualNames = is_array($_POST['manual_fqdn'] ?? null) ? $_POST['manual_fqdn'] : [];
                try {
                    $selectedHosts = onboardingCheckManualTargets($selectedHosts, $manualAddresses, $manualNames);
                    $names = array_filter(array_column($selectedHosts, 'fqdn'));
                    if (count($names) !== count(array_unique($names))) {
                        throw new InvalidArgumentException('Two selected targets have the same canonical FQDN.');
                    }
                    $_SESSION['satellite_onboarding_preview']['reviewed_hosts'] = $selectedHosts;
                } catch (InvalidArgumentException $e) {
                    $failure = $e->getMessage();
                } catch (RuntimeException | JsonException $e) {
                    $failure = 'Unable to verify the manual SSH targets with Satellite. Try the review again.';
                }
            } else {
                $reviewedHosts = $draft['reviewed_hosts'] ?? [];
                if (array_keys($selectedHosts) !== array_keys($reviewedHosts)) {
                    $failure = 'Review the selected targets again before starting the job.';
                } else {
                    $selectedHosts = $reviewedHosts;
                }
            }
        }
        if ($failure === '') {
            // Reuse the server-side preview. The worker rechecks before registration.
            $review = array_values($selectedHosts);
            foreach ($review as $host) {
                $needsReregistration = $needsReregistration || $host['status'] === 'registered';
            }
        }
        if ($review && ($_POST['action'] ?? '') === 'confirm') {
            $realRegistration = ($_POST['mode'] ?? '') === 'registration';
            $submittedKey = $_POST['activation_key'] ?? '';
            $activationKeyInput = is_string($submittedKey) && isset($activationKeys[$submittedKey]) ? $submittedKey : '';
            $activationKey = $activationKeys[$activationKeyInput] ?? null;
            $submittedCollection = $_POST['host_collection'] ?? '';
            if ($realRegistration && is_string($submittedCollection) && strlen($submittedCollection) <= 512) {
                $hostCollectionInput = $submittedCollection;
            }
            $hostCollection = onboardingNormalizeHostCollection($submittedCollection);
            $sealedCredentials = $realRegistration && $targetCredentialsAllowed ? onboardingSealSshCredentials(
                $_POST['target_ssh_user'] ?? null, $_POST['target_ssh_password'] ?? null
            ) : null;
            if ($needsReregistration && ($_POST['confirm_registered'] ?? '') !== 'yes') {
                $failure = 'Confirm that the selection includes already registered hosts.';
            } elseif ($realRegistration && count($review) > ONBOARDING_REGISTRATION_MAX_HOSTS) {
                $failure = 'Select at most ' . ONBOARDING_REGISTRATION_MAX_HOSTS . ' hosts per registration request.';
            } elseif ($realRegistration && (!onboardingRegistrationEnabled() || ($_POST['confirm_registration'] ?? '') !== 'yes')) {
                $failure = 'Real registration requires explicit approval and an enabled registration worker.';
            } elseif ($realRegistration && array_filter($review, static fn ($host) => $host['source'] !== 'hammer')) {
                $failure = 'Live Hammer verification is required. Validate the inventory again when Satellite is available.';
            } elseif ($realRegistration && array_filter($review, static fn ($host) => !$host['fqdn'])) {
                $failure = 'At least one selected host has no confirmed FQDN. Check the FQDN column or select only hosts with a confirmed name.';
            } elseif ($realRegistration && !$targetCredentialsAllowed) {
                $failure = 'Target SSH credentials require HTTPS.';
            } elseif ($realRegistration && $submittedKey !== '' && $activationKey === null) {
                $failure = 'The selected activation key is unavailable or has changed. Select it again.';
            } elseif ($realRegistration && $activationKey !== null && $hostCollection !== '') {
                $failure = 'A selected activation key uses its Satellite Host Collections. Clear the custom Host Collection to continue.';
            } elseif ($realRegistration && $hostCollection === null) {
                $failure = 'Enter a Host Collection name of up to 128 characters using letters, numbers, spaces, dots, underscores or hyphens.';
            } elseif ($realRegistration && $sealedCredentials === null) {
                $failure = 'Enter valid target SSH credentials and check the worker encryption configuration.';
            } else {
                try {
                    $targets = $review;
                    if ($realRegistration && $activationKey !== null) {
                        $targets = array_map(static fn (array $host): array => $host + ['activation_key' => $activationKey], $review);
                    } elseif ($realRegistration && $hostCollection !== '') {
                        $targets = array_map(static fn (array $host): array => $host + ['host_collection' => $hostCollection], $review);
                    }
                    $jobId = onboardingQueueJobs($pdo, (string) $_SESSION['username'], $targets, $sealedCredentials);
                    unset($_SESSION['satellite_onboarding_preview']);
                    $quiet = $realRegistration && ($_POST['quiet_registration'] ?? '') === '1';
                    header('Location: onboarding_history.php?job=' . $jobId . ($quiet ? '&quiet=1' : ''), true, 303);
                    exit;
                } catch (PDOException | JsonException $e) {
                    error_log('Onboarding queue creation failed: ' . $e->getMessage());
                    $failure = 'Unable to queue the onboarding job. Check that database migrations are current.';
                }
            }
        }
    }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    require_csrf();
    unset($_SESSION['satellite_onboarding_preview']);
    $inventory = $_POST['inventory'] ?? null;
    if (is_string($inventory) && strlen($inventory) <= 65536 && preg_match('//u', $inventory)) {
        $safeLines = [];
        $skipSection = false;
        foreach (preg_split('/\R/u', $inventory) as $line) {
            $trimmed = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line));
            if (str_starts_with($trimmed, '[')) {
                $skipSection = preg_match('/^\[[^\]]+:vars\s*\]/i', $trimmed) === 1;
            }
            if (!$skipSection && !str_contains($line, '=')) {
                $safeLines[] = $line;
            }
        }
        $inventoryInput = implode("\n", $safeLines);
    }
    if (!is_string($inventory) || strlen($inventory) > 65536 || !preg_match('//u', $inventory)) {
        $failure = 'Enter a UTF-8 inventory of up to 64 KB.';
    } elseif (!function_exists('proc_open')) {
        $failure = 'The inventory preview is unavailable. Check the server configuration.';
    } else {
        $process = proc_open(
            ['/usr/bin/python3', '-B', APP_ROOT . '/onboarding/preview.py'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        if (is_resource($process)) {
            $written = fwrite($pipes[0], $inventory);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1], 524288);
            fclose($pipes[1]);
            $exitCode = proc_close($process);
            if ($written === strlen($inventory) && $exitCode === 0 && is_string($output)) {
                $preview = json_decode($output, true);
            }
        }
        if (!is_array($preview)) {
            $failure = 'The inventory preview is unavailable. Check the server configuration.';
        } else {
            try {
                $preview['hosts'] = matchSatelliteInventory($pdo, $preview['hosts']);
                try {
                    onboardingRecordDnsChecks($pdo, $preview['hosts']);
                } catch (PDOException $e) {
                    error_log('Unable to record onboarding DNS checks.');
                }
                if (!$preview['errors']) {
                    $eligible = array_filter($preview['hosts'], static fn ($host) =>
                        !in_array($host['status'], ['ambiguous', 'duplicate'], true));
                    $previewToken = bin2hex(random_bytes(32));
                    $_SESSION['satellite_onboarding_preview'] = [
                        'token' => $previewToken,
                        'expires' => time() + 900,
                        'input' => $inventoryInput,
                        'preview' => $preview,
                        'hosts' => array_column($eligible, null, 'hostname'),
                    ];
                }
            } catch (RuntimeException | JsonException $e) {
                error_log('Satellite Onboarding inventory lookup failed: ' . $e->getMessage());
                $preview = null;
                $failure = 'Satellite precheck unavailable. Check the server log and validate again.';
            }
        }
    }
}
$statusLabels = [
    'registered' => 'Host found',
    'not_found' => 'Host absent from inventory',
    'historical' => 'Historical record · registration unverified',
    'ambiguous' => 'Multiple matches · enter a FQDN',
    'duplicate' => 'Duplicate of another target',
];
$statusLabel = static fn (array $host): string => $host['status'] === 'not_found' && $host['source'] === 'hammer'
    ? 'Not yet registered'
    : $statusLabels[$host['status']];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Satellite Server Onboarding</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .onboarding header { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; flex-wrap: wrap; }
        .onboarding a:not(.btn-header) { color: #85c1e9; }
        .onboarding textarea { display: block; width: 100%; box-sizing: border-box; margin: 8px 0 12px; padding: 12px; background: #17202a; color: #fff; border: 1px solid #566573; }
        .onboarding th, .onboarding td { text-align: left; }
        .onboarding .precheck-form { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
        .onboarding .precheck-form > button { justify-self: start; }
        .onboarding .precheck-table { table-layout: auto; }
        .onboarding .precheck-table td { white-space: normal; overflow-wrap: anywhere; }
        .onboarding .precheck-indicator { text-align: center; }
        .onboarding .precheck-found { color: #f4d03f; font-size: 1.1rem; font-weight: 700; }
        .onboarding .precheck-not-found { color: #2ecc71; font-size: 1.1rem; font-weight: 700; }
        .onboarding .error { color: #ffabab; }
    </style>
</head>
<body>
<main class="onboarding-page onboarding">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <header><h1>Satellite Server Onboarding</h1><nav><a href="index.php" class="btn-header">← Back to Dashboard</a> · <a href="onboarding_history.php" class="btn-header">Onboarding History</a></nav></header>
    <section class="card">
        <h2>1. Validate Inventory</h2>
        <p>Enter the hosts you want to onboard and click <strong>Validate Inventory</strong>. The precheck uses Hammer when configured and falls back to the last imported Satellite inventory otherwise.</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
            <label for="inventory">One hostname per line, an INI [targets] group, or site|asset|hostname</label>
            <textarea id="inventory" name="inventory" rows="8" maxlength="65536" required spellcheck="false" autocomplete="off"><?= htmlspecialchars($inventoryInput, ENT_QUOTES, 'UTF-8') ?></textarea>
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
                <button type="submit">Validate Inventory</button>
                <button type="submit" class="btn-header" name="action" value="reset" formnovalidate>Reset Precheck</button>
            </div>
        </form>
    </section>
    <?php if ($failure !== ''): ?>
        <p class="error" role="alert"><?= htmlspecialchars($failure) ?></p>
    <?php endif; ?>
    <?php if (is_array($preview)): ?>
        <section class="card">
            <h2>2. Precheck Results</h2>
            <p>Check each host’s status, select individual hosts or use <strong>Select all</strong>, then click <strong>Review Selected Hosts</strong>.</p>
            <p><strong>Not yet registered</strong> means Hammer found no matching Satellite host. You can proceed with registration when an FQDN is available.</p>
            <?php foreach (['errors', 'warnings'] as $severity): ?>
                <?php if ($preview[$severity]): ?>
                    <ul class="<?= $severity === 'errors' ? 'error' : '' ?>">
                        <?php foreach ($preview[$severity] as $issue): ?>
                            <li><?php if ($issue['line'] !== null): ?>Line <?= (int) $issue['line'] ?>: <?php endif; ?><?= htmlspecialchars($issue['message']) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endforeach; ?>
            <?php if ($preview['errors']): ?>
                <p>Correct the errors and submit the inventory again to enable selection.</p>
            <?php endif; ?>
            <?php if ($preview['hosts']): ?>
                <form class="precheck-form" method="post" action="#review-selection">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <input type="hidden" name="action" value="review">
                <input type="hidden" name="preview_token" value="<?= htmlspecialchars($previewToken) ?>">
                <div style="display:flex;flex-wrap:wrap;gap:8px 20px;">
                    <label><input type="checkbox" id="select-all-targets" disabled> Select all</label>
                    <label><input type="checkbox" id="select-new-targets" disabled> Select only Not Yet Registered</label>
                </div>
                <div class="table-wrapper">
                <table class="table precheck-table">
                    <thead><tr><th scope="col">Select</th><th scope="col">Hostname</th><th scope="col">FQDN</th><th scope="col">Inventory Match</th><th scope="col">Host Collection</th><th scope="col">Last Check-in</th><th scope="col">Status</th><th scope="col" class="precheck-indicator">Indicator</th></tr></thead>
                    <tbody>
                    <?php foreach ($preview['hosts'] as $host): ?>
                        <tr>
                            <td><input type="checkbox" name="targets[]" value="<?= htmlspecialchars($host['hostname']) ?>" class="onboarding-target" aria-label="<?= htmlspecialchars('Select ' . $host['hostname']) ?>"
                                <?= $host['status'] === 'not_found' && $host['source'] === 'hammer' && $host['fqdn'] ? 'data-new-target' : '' ?>
                                <?= in_array($host['hostname'], array_column($review, 'hostname'), true) ? 'checked' : '' ?>
                                <?= $preview['errors'] || in_array($host['status'], ['ambiguous', 'duplicate'], true) ? 'disabled' : '' ?>></td>
                            <td><?= htmlspecialchars($host['hostname']) ?></td>
                            <td>
                                <?= htmlspecialchars($host['fqdn'] ?? '—') ?>
                                <?php if (!$host['fqdn'] && !in_array($host['status'], ['ambiguous', 'duplicate'], true)): ?>
                                    <div class="muted">Confirm a canonical FQDN and SSH IP, or correct DNS and repeat the precheck.</div>
                                <?php endif; ?>
                                <?php if (!empty($host['dns']['forward']) && $host['dns']['forward'] !== $host['dns']['reverse']): ?>
                                    <div class="muted">Forward: <?= htmlspecialchars(implode(', ', $host['dns']['forward'])) ?></div>
                                    <div class="muted">Reverse: <?= htmlspecialchars(implode(', ', $host['dns']['reverse']) ?: '—') ?></div>
                                <?php endif; ?>
                                <?php if (!empty($host['dns']['complete']) && onboardingDnsReason($host['dns']) !== null): ?>
                                    <div><a href="dns_anomalies.php?<?= htmlspecialchars(http_build_query(['host' => $host['hostname']])) ?>">View DNS anomaly</a></div>
                                <?php endif; ?>
                                <?php if (!$preview['errors'] && $host['source'] === 'hammer' && !in_array($host['status'], ['ambiguous', 'duplicate'], true)
                                    && (!$host['fqdn'] || (!empty($host['dns']['complete']) && onboardingDnsReason($host['dns']) !== null))): ?>
                                    <?php
                                    $key = $host['hostname'];
                                    $manualHost = $selectedHosts[$key] ?? [];
                                    $manualIp = $manualHost['ssh_ip'] ?? $manualAddresses[$key] ?? '';
                                    $manualName = isset($manualHost['ssh_ip']) ? $manualHost['fqdn'] : ($manualNames[$key] ?? '');
                                    ?>
                                    <details>
                                        <summary>Set SSH address manually</summary>
                                        <label>SSH IP
                                            <input name="manual_ssh_ip[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars(is_string($manualIp) ? $manualIp : '') ?>" maxlength="45" autocomplete="off">
                                        </label>
                                        <label>Canonical FQDN
                                            <input name="manual_fqdn[<?= htmlspecialchars($key) ?>]" value="<?= htmlspecialchars(is_string($manualName) ? $manualName : '') ?>" maxlength="253" autocomplete="off">
                                        </label>
                                    </details>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars(implode(', ', $host['matches']) ?: '—') ?></td>
                            <td>
                                <?php $collections = $host['host_collections'] ?? null; ?>
                                <?= htmlspecialchars(match (true) {
                                    count($host['matches']) !== 1 => '—',
                                    $collections === null => 'Unavailable',
                                    $collections === [] => 'None',
                                    default => implode(', ', $collections),
                                }) ?>
                            </td>
                            <td><?= htmlspecialchars($host['last_checkin'] ?: '—') ?></td>
                            <td><?= htmlspecialchars($statusLabel($host)) ?> (<?= $host['source'] === 'hammer' ? 'Hammer' : 'local inventory' ?>)</td>
                            <td class="precheck-indicator" aria-hidden="true">
                                <?php if ($host['status'] === 'registered'): ?>
                                    <span class="precheck-found">&#9888;&#65038;</span>
                                <?php elseif ($host['status'] === 'not_found'): ?>
                                    <span class="precheck-not-found">&#10003;</span>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <button type="submit" <?= $preview['errors'] ? 'disabled' : '' ?>>Review Selected Hosts</button>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php if ($review): ?>
        <section class="card" id="review-selection">
            <h2>3. Review Selection</h2>
            <p>Verify the selected hosts. Click <strong>Start Simulation</strong> for a simulated run, or enter the target SSH credentials, confirm the operation, and click <strong>Start Satellite Registration</strong> when available.</p>
            <p><?= count($review) ?> selected host(s).</p>
            <p>Registration accepts up to <?= ONBOARDING_REGISTRATION_MAX_HOSTS ?> hosts and runs them in consecutive batches of up to <?= ONBOARDING_REGISTRATION_BATCH_SIZE ?>, with up to <?= ONBOARDING_REGISTRATION_PARALLEL_HOSTS ?> hosts running at once.</p>
            <?php if (count($review) > ONBOARDING_REGISTRATION_BATCH_SIZE && count($review) <= ONBOARDING_REGISTRATION_MAX_HOSTS): ?>
                <p>This selection will run as <?= (int) ceil(count($review) / ONBOARDING_REGISTRATION_BATCH_SIZE) ?> registration batches.</p>
            <?php endif; ?>
            <ul>
                <?php foreach ($review as $host): ?>
                    <li><?= htmlspecialchars($host['fqdn'] ?? $host['matches'][0] ?? $host['hostname']) ?>
                        <?php if (isset($host['ssh_ip'])): ?> · SSH IP <?= htmlspecialchars($host['ssh_ip']) ?><?php endif; ?>
                        · <?= htmlspecialchars($statusLabel($host)) ?> (<?= $host['source'] === 'hammer' ? 'Hammer' : 'local inventory' ?>)</li>
                <?php endforeach; ?>
            </ul>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="preview_token" value="<?= htmlspecialchars($previewToken) ?>">
                    <?php foreach ($review as $host): ?>
                        <input type="hidden" name="targets[]" value="<?= htmlspecialchars($host['hostname']) ?>">
                    <?php endforeach; ?>
                    <?php if ($needsReregistration): ?>
                        <p><label><input type="checkbox" name="confirm_registered" value="yes" required> I confirm that this selection includes hosts found in Satellite inventory.</label></p>
                    <?php endif; ?>
                    <?php $registrationEnabled = onboardingRegistrationEnabled(); ?>
                    <?php if (!$registrationEnabled): ?>
                        <p id="registration-unavailable">Real Satellite registration is disabled on this server.</p>
                    <?php elseif (!$targetCredentialsAllowed): ?>
                        <p id="registration-unavailable">Open the portal over HTTPS to enter target SSH credentials.</p>
                    <?php endif; ?>
                    <fieldset<?= !$targetCredentialsAllowed ? ' disabled' : '' ?><?= (!$registrationEnabled || !$targetCredentialsAllowed) ? ' aria-describedby="registration-unavailable"' : '' ?>>
                        <legend>Target SSH credentials for this registration</legend>
                        <label>SSH user <input<?= $registrationEnabled ? ' name="target_ssh_user"' : '' ?> maxlength="64" autocomplete="off"></label>
                        <label>SSH password <input type="password"<?= $registrationEnabled ? ' name="target_ssh_password"' : '' ?> maxlength="128" autocomplete="new-password"></label>
                        <p>These credentials apply to all selected hosts.</p>
                    </fieldset>
                    <?php if ($registrationEnabled && $targetCredentialsAllowed): ?>
                        <?php $savedHostCollections = onboardingCustomHostCollections($pdo); ?>
                        <fieldset>
                            <legend>Satellite Activation Key</legend>
                            <?php if ($activationKeys): ?>
                                <label for="activation-key-search">Filter activation keys</label>
                                <input id="activation-key-search" type="search" autocomplete="off">
                            <?php endif; ?>
                            <label for="activation-key">Activation Key</label>
                            <select id="activation-key" name="activation_key" aria-describedby="activation-key-help">
                                <option value="">Automatic (shado)</option>
                                <?php foreach ($activationKeys as $fingerprint => $key): ?>
                                    <?php
                                    $views = array_map(static fn ($view) => ($view[0][1] ?? '—') . ' / ' . ($view[1][1] ?? '—'), $key['views']);
                                    $collections = implode(', ', array_column($key['collections'], 1));
                                    ?>
                                    <option value="<?= htmlspecialchars($fingerprint) ?>" <?= $fingerprint === $activationKeyInput ? 'selected' : '' ?>><?= htmlspecialchars($key['name'] . ' · ' . implode(', ', $views) . ($collections === '' ? '' : ' · ' . $collections)) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p id="activation-key-help"><?= $activationKeys
                                ? 'Each key shows its Content View, Lifecycle Environment and any assigned Host Collections. Selecting a key applies it to every selected host.'
                                : 'The activation key catalog is unavailable. Reload the review after the worker refreshes it.' ?></p>
                        </fieldset>
                        <fieldset>
                            <legend>Satellite Host Collection</legend>
                            <label for="host-collection">Custom Host Collection name (optional)</label>
                            <input id="host-collection" name="host_collection" maxlength="128" autocomplete="off" list="saved-host-collections"
                                value="<?= htmlspecialchars($hostCollectionInput, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" aria-describedby="host-collection-help">
                            <datalist id="saved-host-collections">
                                <?php foreach ($savedHostCollections as $savedCollection): ?>
                                    <option value="<?= htmlspecialchars($savedCollection, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <p id="host-collection-help">With an automatic activation key, choose a saved collection, type a new one, or leave this blank to derive it from shado. With a selected activation key, Satellite uses the collections assigned to that key.</p>
                        </fieldset>
                        <p><label><input type="checkbox" name="confirm_registration" value="yes"> I authorize deleting the existing files in /etc/yum.repos.d/, forcing Satellite registration, and assigning these targets to their Host Collection.</label></p>
                        <p><label><input type="checkbox" name="quiet_registration" value="1" <?= ($_POST['quiet_registration'] ?? '') === '1' ? 'checked' : '' ?>> Quiet mode (hide registration console)</label></p>
                        <button type="submit" name="mode" value="registration">Start Satellite Registration</button>
                    <?php endif; ?>
                    <button type="submit" name="mode" value="simulation">Start Simulation</button>
                </form>
        </section>
    <?php endif; ?>
</main>
<script>
    const activationKey = document.getElementById('activation-key');
    const hostCollection = document.getElementById('host-collection');
    if (activationKey && hostCollection) {
        const syncCollection = () => { hostCollection.disabled = activationKey.value !== ''; };
        activationKey.addEventListener('change', syncCollection);
        syncCollection();
    }
    const activationKeySearch = document.getElementById('activation-key-search');
    if (activationKeySearch && activationKey) {
        const filterActivationKeys = () => {
            const query = activationKeySearch.value.trim().toLowerCase();
            for (const option of activationKey.options) {
                option.hidden = Boolean(option.value) && !option.selected && !option.text.toLowerCase().includes(query);
            }
        };
        activationKeySearch.addEventListener('input', filterActivationKeys);
        activationKey.addEventListener('change', filterActivationKeys);
    }
    const selectAll = document.getElementById('select-all-targets');
    if (selectAll) {
        const selectNew = document.getElementById('select-new-targets');
        const targets = Array.from(document.querySelectorAll('.onboarding-target:not(:disabled)'));
        const newTargets = targets.filter(target => target.hasAttribute('data-new-target'));
        selectAll.disabled = targets.length === 0;
        selectNew.disabled = newTargets.length === 0;
        const syncSelection = () => {
            const checked = targets.filter(target => target.checked).length;
            const checkedNew = newTargets.filter(target => target.checked).length;
            selectAll.checked = checked > 0 && checked === targets.length;
            selectAll.indeterminate = checked > 0 && checked < targets.length;
            selectNew.checked = checkedNew > 0 && checkedNew === newTargets.length && checked === checkedNew;
            selectNew.indeterminate = checkedNew > 0 && !selectNew.checked;
        };
        selectAll.addEventListener('change', () => {
            targets.forEach(target => { target.checked = selectAll.checked; });
            syncSelection();
        });
        selectNew.addEventListener('change', () => {
            targets.forEach(target => { target.checked = selectNew.checked && target.hasAttribute('data-new-target'); });
            syncSelection();
        });
        targets.forEach(target => target.addEventListener('change', syncSelection));
        syncSelection();
    }
</script>
</body>
</html>

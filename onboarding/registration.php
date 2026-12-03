<?php
declare(strict_types=1);

const ONBOARDING_REGISTRATION_FLAG = '/etc/mooncrater/onboarding-registration.enabled';
const ONBOARDING_REGISTRATION_PROFILE = '/etc/mooncrater/onboarding-registration.yml';
const ONBOARDING_REGISTRATION_BATCH_SIZE = 20;
const ONBOARDING_REGISTRATION_PARALLEL_HOSTS = 5;
const ONBOARDING_REGISTRATION_MAX_HOSTS = 100;
const ONBOARDING_SSH_PUBLIC_KEY = '/etc/mooncrater/onboarding-credentials.pub.pem';
const ONBOARDING_SSH_PRIVATE_KEY = '/etc/mooncrater/onboarding-credentials.key.pem';

function onboardingQueueJobs(PDO $pdo, string $user, array $targets, ?string $credentials): int
{
    $registration = $credentials !== null;
    if (!$targets || ($registration && count($targets) > ONBOARDING_REGISTRATION_MAX_HOSTS)) {
        throw new InvalidArgumentException('Invalid onboarding target count.');
    }
    $batches = $registration ? array_chunk($targets, ONBOARDING_REGISTRATION_BATCH_SIZE) : [$targets];
    $group = count($batches) > 1 ? bin2hex(random_bytes(16)) : null;
    $firstId = null;
    $insert = $pdo->prepare('INSERT INTO onboarding_simulations
        (created_by, targets, mode, ssh_credentials, registration_group, batch_number)
        VALUES (?, CAST(? AS jsonb), ?, ?, CAST(? AS uuid), ?) RETURNING id');
    $pdo->beginTransaction();
    try {
        foreach ($batches as $index => $batch) {
            $insert->execute([$user, json_encode($batch, JSON_THROW_ON_ERROR),
                $registration ? 'registration' : 'simulation', $credentials, $group,
                $group === null ? null : $index + 1]);
            $id = (int) $insert->fetchColumn();
            $insert->closeCursor();
            $firstId ??= $id;
        }
        $collection = $registration ? onboardingNormalizeHostCollection($targets[0]['host_collection'] ?? '') : '';
        if ($collection !== null && $collection !== '') {
            $remember = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value)
                VALUES ('onboarding_custom_host_collections', jsonb_build_object(CAST(? AS text), true)::text)
                ON CONFLICT (setting_key) DO UPDATE
                SET setting_value = (app_settings.setting_value::jsonb || EXCLUDED.setting_value::jsonb)::text,
                    updated_at = CURRENT_TIMESTAMP");
            $remember->execute([$collection]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $firstId;
}

function onboardingClaimJob(PDO $pdo, string $mode): array|false
{
    $claim = $pdo->prepare("
        WITH picked AS (
            SELECT queued.id, CASE
                WHEN (queued.batch_number IS NULL OR queued.batch_number = 1)
                    AND queued.created_at >= CURRENT_TIMESTAMP - interval '15 minutes' THEN queued.ssh_credentials
                WHEN preceding.credentials_released AND preceding.completed_at >= CURRENT_TIMESTAMP - interval '15 minutes'
                    THEN queued.ssh_credentials
            END AS authorized_credentials
            FROM onboarding_simulations AS queued
            LEFT JOIN onboarding_simulations AS preceding
                ON preceding.registration_group = queued.registration_group
                AND preceding.batch_number = queued.batch_number - 1
            WHERE queued.mode IN (?, ?, ?) AND queued.started_at IS NULL AND queued.completed_at IS NULL
                AND (queued.batch_number IS NULL OR queued.batch_number = 1 OR preceding.completed_at IS NOT NULL)
            ORDER BY CASE WHEN preceding.credentials_released
                AND preceding.completed_at >= CURRENT_TIMESTAMP - interval '15 minutes' THEN 0 ELSE 1 END,
                queued.id LIMIT 1 FOR UPDATE OF queued SKIP LOCKED
        )
        UPDATE onboarding_simulations AS job
        SET started_at = CURRENT_TIMESTAMP, ssh_credentials = NULL,
            credentials_released = (picked.authorized_credentials IS NOT NULL)
        FROM picked WHERE job.id = picked.id
        RETURNING job.id, job.targets, job.mode, picked.authorized_credentials AS ssh_credentials
    ");
    $claim->execute([$mode, $mode === 'registration' ? 'cleaning' : $mode, $mode === 'registration' ? 'collection_assignment' : $mode]);
    return $claim->fetch(PDO::FETCH_ASSOC);
}

function onboardingCollectionRepairs(PDO $pdo, array $job): array
{
    $snapshot = onboardingHostCollectionSnapshot($pdo);
    $membership = [];
    if ($snapshot && $snapshot['fresh'] && empty($snapshot['sync_failed'])) {
        foreach ($snapshot['hosts'] as $host) {
            $membership[strtolower($host['hostname'])] = $host['collections'];
        }
    }
    $outcomes = json_decode($job['outcomes'], true, flags: JSON_THROW_ON_ERROR);
    $repairs = [];
    foreach (json_decode($job['targets'], true, flags: JSON_THROW_ON_ERROR) as $index => $target) {
        $collection = onboardingNormalizeHostCollection($target['host_collection'] ?? '');
        $hostname = $target['fqdn'] ?? '';
        $state = $outcomes[$index]['state'] ?? '';
        if ($collection === null || $collection === '' || !is_string($hostname) || !is_valid_hostname($hostname)
            || !in_array($state, ['Host found and synced; Ansible reported an error', 'Host found and synced; Ansible timed out'], true)) {
            continue;
        }
        $collectionId = array_search($collection, $snapshot['collections'] ?? [], true);
        if ($collectionId !== false && in_array($collectionId, $membership[strtolower($hostname)] ?? [], true)) continue;
        $repairs[] = ['hostname' => $hostname, 'host_collection' => $collection, 'source_job' => (int) $job['id']];
    }
    return $repairs;
}

function onboardingQueueCollectionAssignment(PDO $pdo, string $user, array $targets): int
{
    $statement = $pdo->prepare("INSERT INTO onboarding_simulations (created_by, targets, mode)
        VALUES (?, CAST(? AS jsonb), 'collection_assignment') RETURNING id");
    $statement->execute([$user, json_encode($targets, JSON_THROW_ON_ERROR)]);
    return (int) $statement->fetchColumn();
}

function onboardingReadSatelliteMetadata(int|string|null $argument = null, string ...$parameters): ?array
{
    $command = ['/usr/bin/timeout', '25s', '/usr/bin/python3', '-B',
        APP_ROOT . '/onboarding/activation_keys.py', ONBOARDING_REGISTRATION_PROFILE];
    if ($argument !== null) {
        $command[] = (string) $argument;
    }
    array_push($command, ...$parameters);
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return proc_close($process) === 0 && is_string($output) ? json_decode($output, true) : null;
}

function onboardingActivationKeyCatalog(PDO $pdo): array
{
    $value = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'onboarding_activation_keys'
        AND updated_at > CURRENT_TIMESTAMP - interval '10 minutes'")->fetchColumn();
    $catalog = [];
    foreach (is_string($value) ? (json_decode($value, true) ?? []) : [] as $key) {
        $catalog[hash('sha256', json_encode($key, JSON_THROW_ON_ERROR))] = $key;
    }
    return $catalog;
}

function onboardingHostCollectionMemberships(PDO $pdo): ?array
{
    $snapshot = onboardingHostCollectionSnapshot($pdo);
    if ($snapshot === null || !$snapshot['fresh']) {
        return null;
    }
    return array_map(static fn (array $host): array => array_map(
        static fn (int $id): string => $snapshot['collections'][$id], $host['collections']
    ), $snapshot['hosts']);
}

function onboardingHostCollectionSnapshot(PDO $pdo): ?array
{
    $row = $pdo->query("SELECT setting_value, updated_at
        FROM app_settings WHERE setting_key = 'onboarding_host_collections'")->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $snapshot = json_decode($row['setting_value'], true);
    if (!isset($snapshot['collections'], $snapshot['hosts'])) {
        return null;
    }
    $syncedAt = new DateTimeImmutable($snapshot['synced_at'] ?? $row['updated_at']);
    return $snapshot + [
        'updated_at' => $syncedAt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s T'),
        'fresh' => $syncedAt > new DateTimeImmutable('-10 minutes'),
    ];
}

function onboardingRefreshSatelliteMetadata(PDO $pdo): void
{
    $recent = $pdo->prepare("SELECT 1 FROM app_settings WHERE setting_key = ?
        AND updated_at > CURRENT_TIMESTAMP - interval '1 minute'");
    $save = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value)
        VALUES (?, ?) ON CONFLICT (setting_key) DO UPDATE
        SET setting_value = EXCLUDED.setting_value, updated_at = CURRENT_TIMESTAMP");
    foreach (['onboarding_activation_keys' => null, 'onboarding_host_collections' => '--host-collections'] as $setting => $argument) {
        $recent->execute([$setting]);
        if ($recent->fetchColumn() === false) {
            $data = onboardingReadSatelliteMetadata($argument);
            if ($argument === '--host-collections') {
                if ($data !== null) {
                    $data['synced_at'] = gmdate('c');
                } else {
                    $previous = onboardingHostCollectionSnapshot($pdo);
                    if ($previous !== null) {
                        $data = array_intersect_key($previous, array_flip(['collections', 'hosts', 'satellite_host_count', 'synced_at']));
                        $data['synced_at'] ??= (new DateTimeImmutable($previous['updated_at']))->format(DATE_ATOM);
                        $data['sync_failed'] = true;
                    }
                }
            }
            $save->execute([$setting, json_encode($data, JSON_THROW_ON_ERROR)]);
        }
    }
}

function onboardingNormalizeHostCollection(mixed $name): ?string
{
    if (!is_string($name)) {
        return null;
    }
    $name = trim($name, ' ');
    // Keep names literal in both Ansible and the Satellite search expression.
    return $name === '' || preg_match('/\A[\p{L}\p{M}\p{N} _.-]{1,128}\z/u', $name) ? $name : null;
}

function onboardingCustomHostCollections(PDO $pdo): array
{
    $value = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'onboarding_custom_host_collections'")->fetchColumn();
    $saved = is_string($value) ? json_decode($value, true) : null;
    $collections = is_array($saved) ? array_map('strval', array_keys($saved)) : [];
    natcasesort($collections);
    return $collections;
}

function onboardingSealSshCredentials(mixed $username, mixed $password): ?string
{
    if (!is_string($username) || !preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,63}\z/', $username)
        || !is_string($password) || $password === '' || strlen($password) > 128
        || !preg_match('//u', $password) || preg_match('/[\x00-\x1f\x7f]/', $password)
        || !function_exists('openssl_public_encrypt') || !is_readable(ONBOARDING_SSH_PUBLIC_KEY)) {
        return null;
    }
    $key = openssl_pkey_get_public('file://' . ONBOARDING_SSH_PUBLIC_KEY);
    // Encode the password before JSON serialization to keep the encrypted payload bounded.
    $payload = json_encode([$username, base64_encode($password)], JSON_THROW_ON_ERROR);
    if ($key === false || !openssl_public_encrypt($payload, $encrypted, $key, OPENSSL_PKCS1_OAEP_PADDING)) {
        return null;
    }
    return base64_encode($encrypted);
}

function onboardingOpenSshCredentials(string $sealed): array
{
    if ($sealed === '' || !function_exists('openssl_private_decrypt') || !is_readable(ONBOARDING_SSH_PRIVATE_KEY)) {
        throw new RuntimeException('SSH credentials unavailable.');
    }
    $ciphertext = base64_decode($sealed, true);
    $key = openssl_pkey_get_private('file://' . ONBOARDING_SSH_PRIVATE_KEY);
    if ($key === false || $ciphertext === false
        || !openssl_private_decrypt($ciphertext, $payload, $key, OPENSSL_PKCS1_OAEP_PADDING)) {
        throw new RuntimeException('SSH credentials unavailable.');
    }
    [$username, $password] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    return ['ansible_user' => $username, 'ansible_password' => base64_decode($password, true)];
}

function onboardingRegistrationEnabled(): bool
{
    return is_file(ONBOARDING_REGISTRATION_FLAG);
}

function onboardingSyncRegisteredHost(PDO $pdo, array $record): void
{
    $optional = static fn ($value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
    $checkin = $optional($record['last_checkin']);
    $statement = $pdo->prepare("
        INSERT INTO inventory_satellite (hostname, os, ip, content_view_environment, location, last_checkin, status)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT (hostname) DO UPDATE SET
            os = COALESCE(EXCLUDED.os, inventory_satellite.os),
            ip = COALESCE(EXCLUDED.ip, inventory_satellite.ip),
            content_view_environment = COALESCE(EXCLUDED.content_view_environment, inventory_satellite.content_view_environment),
            location = COALESCE(EXCLUDED.location, inventory_satellite.location),
            last_checkin = COALESCE(EXCLUDED.last_checkin, inventory_satellite.last_checkin),
            status = CASE
                WHEN inventory_satellite.status = 'excluded' THEN 'excluded'
                WHEN EXCLUDED.last_checkin IS NULL AND inventory_satellite.status IN ('active', 'unhealthy') THEN inventory_satellite.status
                ELSE EXCLUDED.status
            END
        WHERE COALESCE(inventory_satellite.role, '') NOT IN ('satellite', 'capsule')
        RETURNING hostname
    ");
    $statement->execute([
        $record['name'], $optional($record['os']), $optional($record['ip']),
        $optional($record['content_view_environment']), $optional($record['location']),
        $checkin, satellite_status_from_checkin($checkin),
    ]);
    if ($statement->fetchColumn() === false) throw new RuntimeException('Inventory row is protected.');
}

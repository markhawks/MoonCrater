<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';

const SATELLITE_CLEANING_MAX_HOSTS = 20;
const SATELLITE_CLEANING_REMOVED = 'Removed and verified in Satellite';
const SATELLITE_CLEANING_ABSENT = 'Already absent in Satellite';
const SATELLITE_CLEANING_LOG_PAGE_SIZE = 50;
const SATELLITE_CLEANING_MISSING_FIELDS = <<<'SQL'
    upper(btrim(coalesce(content_view_environment, ''), E' \t\n\r')) IN ('', 'N/A', 'N/D', 'NULL')
    AND upper(btrim(coalesce(last_checkin, ''), E' \t\n\r')) IN ('', 'N/A', 'N/D', 'NULL')
    SQL;

function satellite_cleaning_removal_log(PDO $pdo, int $page): array
{
    $from = <<<'SQL'
        FROM onboarding_simulations job
        CROSS JOIN LATERAL jsonb_array_elements(job.outcomes) WITH ORDINALITY AS result(outcome, position)
        WHERE job.mode = 'cleaning' AND result.outcome ->> 'state' = ?
        SQL;
    $query = $pdo->prepare(<<<SQL
        SELECT job.id, job.created_by,
               job.targets -> ((result.position - 1)::int) ->> 'hostname' AS hostname,
               COALESCE((result.outcome ->> 'verified_at')::timestamptz, job.completed_at, job.started_at) AS removed_at,
               count(*) OVER () AS total_removed
        $from
        ORDER BY job.id DESC, result.position DESC
        LIMIT ? OFFSET ?
        SQL);
    $query->bindValue(1, SATELLITE_CLEANING_REMOVED, PDO::PARAM_STR);
    $query->bindValue(2, SATELLITE_CLEANING_LOG_PAGE_SIZE, PDO::PARAM_INT);
    $query->bindValue(3, ($page - 1) * SATELLITE_CLEANING_LOG_PAGE_SIZE, PDO::PARAM_INT);
    $query->execute();
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $total = (int) ($rows[0]['total_removed'] ?? 0);
    if (!$rows && $page > 1) {
        $count = $pdo->prepare('SELECT count(*) ' . $from);
        $count->execute([SATELLITE_CLEANING_REMOVED]);
        $total = (int) $count->fetchColumn();
    }
    return [$rows, $total > $page * SATELLITE_CLEANING_LOG_PAGE_SIZE, $total];
}

function satellite_cleaning_candidates(PDO $pdo): array
{
    $rows = $pdo->query('
        SELECT hostname, os, ip, kernel, location, role
        FROM inventory_satellite
        WHERE role = \'host\' AND ' . SATELLITE_CLEANING_MISSING_FIELDS . '
        ORDER BY lower(hostname), hostname
        ')->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows, null, 'hostname');
}

function satellite_cleaning_remove_local_candidate(PDO $pdo, string $hostname): bool
{
    $delete = $pdo->prepare("DELETE FROM inventory_satellite WHERE hostname = ? AND role = 'host' AND " . SATELLITE_CLEANING_MISSING_FIELDS);
    $delete->execute([$hostname]);
    return $delete->rowCount() === 1;
}

function satellite_cleaning_removed_after(PDO $pdo, DateTimeImmutable $snapshot): array
{
    $query = $pdo->prepare(<<<'SQL'
        SELECT DISTINCT lower(job.targets -> ((result.position - 1)::int) ->> 'hostname') AS hostname
        FROM onboarding_simulations job
        CROSS JOIN LATERAL jsonb_array_elements(job.outcomes) WITH ORDINALITY AS result(outcome, position)
        WHERE job.mode = 'cleaning'
          AND result.outcome ->> 'state' IN (?, ?)
          AND COALESCE((result.outcome ->> 'verified_at')::timestamptz, job.completed_at) >= CAST(? AS timestamptz)
        SQL);
    $query->execute([SATELLITE_CLEANING_REMOVED, SATELLITE_CLEANING_ABSENT, $snapshot->format(DATE_ATOM)]);
    return array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
}

function satellite_cleaning_selectable(array $host): bool
{
    return $host['role'] === 'host'
        && is_valid_hostname($host['hostname'])
        && !filter_var($host['hostname'], FILTER_VALIDATE_IP);
}

function satellite_cleaning_remove(string $hostname, string $profile): string
{
    $process = proc_open([
        '/usr/bin/timeout', '75s', '/usr/bin/python3', '-B',
        APP_ROOT . '/onboarding/clean_host.py', $profile, $hostname,
    ], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($process)) return 'Satellite request could not start';

    $result = trim(stream_get_contents($pipes[1], 256));
    fclose($pipes[1]);
    $code = proc_close($process);
    return $code === 0 && $result !== '' ? $result : 'Satellite request failed or timed out';
}

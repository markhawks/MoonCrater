<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';
require_once APP_ROOT . '/onboarding/hammer.php';
require_once APP_ROOT . '/onboarding/registration.php';

const SATELLITE_DIFF_SYNC_LIMIT = 20;

function satellite_diff_local_hosts(PDO $pdo): array
{
    $local = [];
    foreach ($pdo->query('SELECT hostname, role, status FROM inventory_satellite') as $row) {
        $name = rtrim(strtolower(trim($row['hostname'])), '.');
        $local[$name] = $row;
    }
    return $local;
}

function satellite_diff_compare(PDO $pdo, array $remote): array
{
    $local = satellite_diff_local_hosts($pdo);
    $remoteHosts = [];
    foreach ($remote as $row) {
        if (isset($remoteHosts[$row['name']])) throw new RuntimeException('Duplicate hostname returned by Hammer.');
        $remoteHosts[$row['name']] = true;
    }
    $byShortName = static function (array $hosts): array {
        $index = [];
        foreach (array_keys($hosts) as $name) $index[normalize_hostname((string) $name)][] = (string) $name;
        return $index;
    };
    $remoteAliases = $byShortName($remoteHosts);
    $localAliases = $byShortName($local);
    $groups = ['satellite' => [], 'mooncrater' => [], 'both' => []];
    foreach (array_keys($remoteHosts + $local) as $name) {
        $name = (string) $name;
        $inSatellite = isset($remoteHosts[$name]);
        $inMoonCrater = isset($local[$name]);
        $group = $inSatellite && $inMoonCrater ? 'both' : ($inSatellite ? 'satellite' : 'mooncrater');
        $short = normalize_hostname($name);
        $alias = $group === 'both' ? [] : ($inSatellite ? ($localAliases[$short] ?? []) : ($remoteAliases[$short] ?? []));
        sort($alias, SORT_NATURAL | SORT_FLAG_CASE);
        $groups[$group][$name] = [
            'hostname' => $name,
            'role' => $local[$name]['role'] ?? null,
            'status' => $local[$name]['status'] ?? null,
            'aliases' => $alias,
        ];
    }
    foreach ($groups as &$rows) ksort($rows, SORT_NATURAL | SORT_FLAG_CASE);
    unset($rows);
    $currentImport = $pdo->query('SELECT imported_at, source_filename FROM satellite_import_runs WHERE is_current')->fetch(PDO::FETCH_ASSOC);
    return ['at' => date(DATE_ATOM), 'import' => $currentImport ?: null, 'groups' => $groups];
}

function satellite_diff_can_sync(array $row): bool
{
    return $row['aliases'] === [] && str_contains($row['hostname'], '.')
        && is_valid_hostname($row['hostname']) && !filter_var($row['hostname'], FILTER_VALIDATE_IP);
}

function satellite_diff_sync(PDO $pdo, array $names, array $comparison): array
{
    if (!$names || count($names) > SATELLITE_DIFF_SYNC_LIMIT) {
        throw new InvalidArgumentException('Choose between 1 and ' . SATELLITE_DIFF_SYNC_LIMIT . ' hosts.');
    }
    foreach ($names as $name) {
        $row = is_string($name) ? ($comparison['groups']['satellite'][$name] ?? null) : null;
        if (!$row || !satellite_diff_can_sync($row)) throw new InvalidArgumentException('Select hosts currently listed as Satellite only, without possible aliases.');
    }
    $names = array_values(array_unique($names));
    $records = onboardingHammerInventory($names);
    if ($records === null) throw new RuntimeException('Hammer is not configured.');
    $remote = [];
    foreach ($records as $record) {
        $name = $record['name'];
        if (isset($remote[$name])) throw new RuntimeException('Duplicate hostname returned by Hammer.');
        $remote[$name] = $record;
    }

    $synced = [];
    $pdo->beginTransaction();
    try {
        $pdo->exec('LOCK TABLE inventory_satellite IN EXCLUSIVE MODE');
        $localShortNames = [];
        foreach (array_keys(satellite_diff_local_hosts($pdo)) as $name) {
            $localShortNames[normalize_hostname((string) $name)] = true;
        }
        foreach ($names as $name) {
            $short = normalize_hostname($name);
            if (!isset($remote[$name]) || isset($localShortNames[$short])) continue;
            onboardingSyncRegisteredHost($pdo, $remote[$name]);
            $localShortNames[$short] = true;
            $synced[] = $name;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['synced' => $synced, 'skipped' => array_values(array_diff($names, $synced))];
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';

function save_satellite_infrastructure(PDO $pdo, string $satellite, string $capsules): array
{
    $satellite = strtolower(trim($satellite));
    $capsuleNames = array_values(array_unique(preg_split('/\s+/', strtolower(trim($capsules)), -1, PREG_SPLIT_NO_EMPTY)));
    if ($satellite !== '' && in_array($satellite, $capsuleNames, true)) {
        throw new InvalidArgumentException('Use different hosts for Satellite and Capsules.');
    }
    $roles = array_fill_keys($capsuleNames, 'capsule');
    if ($satellite !== '') $roles[$satellite] = 'satellite';
    foreach (array_keys($roles) as $hostname) {
        if (!is_valid_hostname((string) $hostname)) throw new InvalidArgumentException('Enter valid inventory hostnames.');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('LOCK TABLE inventory_satellite IN EXCLUSIVE MODE');
        $matches = [];
        if ($roles) {
            $params = implode(', ', array_fill(0, count($roles), '?'));
            $find = $pdo->prepare("SELECT hostname FROM inventory_satellite WHERE lower(trim(hostname)) IN ($params)");
            $find->execute(array_keys($roles));
            foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $hostname) {
                $key = strtolower(trim($hostname));
                if (isset($matches[$key])) throw new InvalidArgumentException('An inventory hostname matches more than one record.');
                $matches[$key] = $hostname;
            }
            if (count($matches) !== count($roles)) {
                throw new InvalidArgumentException('Every selected hostname must exist in the Satellite inventory.');
            }
        }

        $pdo->exec("UPDATE inventory_satellite SET role = 'host' WHERE role IN ('satellite', 'capsule')");
        $assign = $pdo->prepare('UPDATE inventory_satellite SET role = ? WHERE hostname = ?');
        foreach ($matches as $key => $hostname) {
            $assign->execute([$roles[$key], $hostname]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return ['satellite' => $satellite, 'capsules' => $capsuleNames];
}

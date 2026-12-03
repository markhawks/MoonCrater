<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_admin($pdo);
$is_admin = true;
header('Cache-Control: no-store');

$hostname = is_string($_GET['host'] ?? null) ? trim($_GET['host']) : '';
$status = $_GET['status'] ?? 'open';
$statusLabels = ['blocked' => 'Blocks onboarding', 'review' => 'Needs review', 'resolved' => 'Resolved'];
$filters = ['open' => 'Open anomalies', 'blocked' => 'Blocks onboarding', 'review' => 'Needs review'];
if (!is_string($status) || !isset($filters[$status])) $status = 'open';

$sql = 'SELECT hostname, status, reason, details, first_checked_at, last_checked_at FROM onboarding_dns_anomalies WHERE TRUE';
$params = [];
if ($hostname !== '') {
    $sql .= ' AND hostname = ?';
    $params[] = $hostname;
}
if ($status === 'open') {
    $sql .= " AND status <> 'resolved'";
} else {
    $sql .= ' AND status = ?';
    $params[] = $status;
}
$statement = $pdo->prepare($sql . ' ORDER BY last_checked_at DESC, hostname');
$statement->execute($params);
$headers = ['Hostname', 'Status', 'Reason', 'Forward names', 'IP address', 'Reverse names (PTR)', 'Confirmed FQDN', 'First detected', 'Last checked'];
$groups = [];
foreach ($statement as $anomaly) {
    $dns = json_decode($anomaly['details'], true, flags: JSON_THROW_ON_ERROR);
    $formatTime = static fn ($value) => (new DateTimeImmutable($value))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s T');
    foreach ($dns['addresses'] ?: ['' => []] as $ip => $ptr) {
        $groups[$anomaly['hostname']][] = [
            $anomaly['hostname'], $statusLabels[$anomaly['status']], $anomaly['reason'],
            implode(', ', $dns['forward']), $ip, implode(', ', $ptr), $dns['fqdn'] ?? '',
            $formatTime($anomaly['first_checked_at']), $formatTime($anomaly['last_checked_at']),
        ];
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mooncrater_dns_anomalies.csv"');
    $output = fopen('php://output', 'wb');
    fputcsv($output, $headers, ',', '"', '');
    foreach ($groups as $rows) {
        foreach ($rows as $row) {
            fputcsv($output, array_map(static fn ($value) => preg_match('/\A[\x00-\x20]*[=+@-]|\A[\t\r\n]/', $value)
                ? "'" . $value : $value, $row), ',', '"', '');
        }
    }
    fclose($output);
    exit;
}
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$export = http_build_query(['host' => $hostname, 'status' => $status, 'export' => 'csv']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>DNS Anomalies</title>
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .dns-filters { display:flex; flex-wrap:wrap; align-items:end; gap:12px; margin:16px 0; }
        .dns-filters label { display:grid; gap:4px; }
        .dns-results { table-layout:auto; }
        .dns-results td { white-space:normal; overflow-wrap:anywhere; }
        .dns-results th[scope="rowgroup"], .dns-results td[rowspan] { vertical-align: top; }
        .dns-results tbody + tbody > tr:first-child > * { border-top: 2px solid rgba(255,255,255,.15); }
    </style>
</head>
<body>
<main class="onboarding-page">
    <?php require APP_ROOT . '/app/View/product_header.php'; ?>
    <section class="card">
        <h1>DNS Anomalies</h1>
        <a class="btn-header" href="index.php">Back to Dashboard</a>
        <a class="btn-header" href="satellite_onboarding.php">Satellite Server Onboarding</a>
        <form method="get" class="dns-filters">
            <label>Hostname <input type="search" name="host" value="<?= $escape($hostname) ?>"></label>
            <label>Status
                <select name="status">
                    <?php foreach ($filters as $value => $label): ?>
                        <option value="<?= $value ?>" <?= $status === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit">Filter</button>
            <a class="btn-header" href="?<?= $escape($export) ?>">Export CSV</a>
        </form>
        <?php if ($groups): ?>
            <div class="table-wrapper">
                <table class="table dns-results">
                    <thead><tr><?php foreach ($headers as $label): ?><th scope="col"><?= $escape($label) ?></th><?php endforeach; ?></tr></thead>
                    <?php foreach ($groups as $rows): ?>
                        <tbody>
                        <?php foreach ($rows as $index => $row): ?>
                            <tr>
                                <?php foreach ($row as $column => $value): ?>
                                    <?php if ($column === 4 || $column === 5): ?>
                                        <td><?= $escape($value === '' ? '—' : $value) ?></td>
                                    <?php elseif ($index === 0 && $column === 0): ?>
                                        <th scope="rowgroup" rowspan="<?= count($rows) ?>"><?= $escape($value) ?></th>
                                    <?php elseif ($index === 0): ?>
                                        <td rowspan="<?= count($rows) ?>"><?= $escape($value === '' ? '—' : $value) ?></td>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php else: ?>
            <p>No DNS anomalies match these filters.</p>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

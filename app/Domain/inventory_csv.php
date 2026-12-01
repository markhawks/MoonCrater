<?php
declare(strict_types=1);

require_once __DIR__ . '/inventory.php';

function inventory_dashboard_filter_params(array $query): array
{
    $keys = ['search', 'os', 'missing', 'location', 'content_view', 'satellite_anomaly'];
    return array_filter(array_intersect_key($query, array_flip($keys)), 'is_string');
}

function export_dashboard_inventory_csv(string $view, callable $satelliteRows, callable $unifiedRows, array $notes): void
{
    $satellite = $view === 'satellite';
    $label = $satellite ? 'satellite' : 'unified';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $label . '_inventory_' . gmdate('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');

    $output = fopen('php://output', 'wb');
    if ($output === false) throw new RuntimeException('Cannot open CSV output.');
    $writeRow = static function (array $row) use ($output): void {
        $safe = array_map(static function ($value): string {
            $value = (string) $value;
            return preg_match('/\A[\x00-\x20]*[=+@-]|\A[\t\r\n]/', $value) ? "'" . $value : $value;
        }, $row);
        fputcsv($output, $safe, ',', '"', '', "\r\n");
    };
    $hostNotes = static function (string $hostname) use ($notes): array {
        $note = $notes[normalize_hostname($hostname)] ?? [];
        return [$note['migration_date'] ?? '', $note['notes'] ?? ''];
    };

    if ($satellite) {
        fwrite($output, "\xEF\xBB\xBF");
        $writeRow(['Satellite Hostname', 'OS', 'IP', 'Kernel', 'Content View', 'Location', 'Last Check-in', 'Migration Date', 'Notes']);
        foreach ($satelliteRows() as [$host, , $checkin]) {
            $writeRow([
                $host['hostname'], $host['os'] ?? '', $host['ip'] ?? '', $host['kernel'] ?? 'N/A',
                $host['content_view_environment'] ?? '', $host['location'] ?? 'N/A', $checkin,
                ...$hostNotes($host['hostname']),
            ]);
        }
    } else {
        $writeRow(['External Hostname', 'External OS', 'External IP', 'Scan Date', 'Sat Hostname', 'Sat OS', 'Sat IP', 'Kernel', 'CV Env', 'Location', 'Last Checkin', 'Migration Date', 'Notes']);
        foreach ($unifiedRows() as [$external, $host]) {
            $checkin = $host['last_checkin'] ?? '';
            if (in_array($checkin, ['', 'N/A', 'N/D'], true)) $checkin = 'N/A';
            $writeRow([
                $external['hostname'], $external['os'] ?? '', $external['ip'] ?? '', trim($external['scan_date'] ?? '') ?: 'N/A',
                $host['hostname'] ?? '', $host['os'] ?? '', $host['ip'] ?? '', $host ? ($host['kernel'] ?? 'N/A') : '',
                $host ? ($host['content_view_environment'] ?? 'N/A') : '', $host ? ($host['location'] ?? 'N/A') : '',
                $host ? $checkin : 'MISSING', ...$hostNotes($external['hostname']),
            ]);
        }
    }
    fclose($output);
}

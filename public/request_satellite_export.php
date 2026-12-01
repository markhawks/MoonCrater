<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require_admin($pdo);

require_once APP_ROOT . '/app/Domain/satellite_export.php';
require_once APP_ROOT . '/app/Domain/inventory_csv.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}
require_csrf();
try {
    $result = trim(satellite_export_ssh('mooncrater-export-start', 64));
} catch (RuntimeException $e) {
    error_log('Satellite export request failed: ' . $e->getMessage());
    $result = '';
}
audit_event('satellite_inventory_export_requested', ['result' => in_array($result, ['started', 'running', 'already_exported'], true) ? $result : 'failed']);
$_SESSION['satellite_export_message'] = match ($result) {
    'started' => 'Satellite started generating the inventory CSV.',
    'running' => 'A Satellite inventory export is already in progress. No new export was started.',
    'already_exported' => 'Today’s Satellite inventory CSV already exists. No new export was started.',
    default => 'The inventory export could not be started on Satellite.',
};
$filters = inventory_dashboard_filter_params($_GET);
header('Location: satellite_inventory.php' . ($filters ? '?' . http_build_query($filters) : ''), true, 303);
exit;

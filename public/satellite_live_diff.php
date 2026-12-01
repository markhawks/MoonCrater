<?php
declare(strict_types=1);

$view = $_GET['view'] ?? '';
$query = in_array($view, ['satellite', 'mooncrater', 'both'], true) ? '?diff_view=' . $view : '';
header('Location: satellite_inventory.php' . $query . '#live-satellite-diff', true, 307);
exit;

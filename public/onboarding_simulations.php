<?php
declare(strict_types=1);

$query = http_build_query(array_intersect_key($_GET, ['job' => true, 'quiet' => true]));
header('Location: onboarding_history.php' . ($query === '' ? '' : '?' . $query), true, 307);
exit;

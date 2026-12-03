<?php
require __DIR__ . '/../app/bootstrap.php';
$current_user = require_login($pdo);
$is_admin = (($current_user["role"] ?? "user") === "admin");
require_once __DIR__ . '/../app/Domain/inventory.php';
require_once APP_ROOT . '/app/Domain/inventory_csv.php';
require_once APP_ROOT . '/onboarding/registration.php';


// Forziamo la timezone corretta
date_default_timezone_set('Europe/Rome');

$satelliteSnapshot = onboardingHostCollectionSnapshot($pdo);
$satelliteHostCount = $satelliteSnapshot['satellite_host_count'] ?? null;
$localHostCount = $pdo->query("SELECT count(*) AS hosts, statement_timestamp() AS counted_at
    FROM inventory_satellite WHERE status IN ('active', 'unhealthy')")->fetch(PDO::FETCH_ASSOC);
$inventoryCounters = [
    ['Satellite Active', $satelliteHostCount, 'Hosts registered in Satellite',
        $satelliteHostCount === null ? null : $satelliteSnapshot['updated_at'],
        $satelliteHostCount !== null && (!$satelliteSnapshot['fresh'] || !empty($satelliteSnapshot['sync_failed']))],
    ['MoonCrater Active', (int) $localHostCount['hosts'], 'Hosts in the MoonCrater inventory',
        (new DateTimeImmutable($localHostCount['counted_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s T'),
        false],
];

$last_external_import = "Never / No Data";

try {
    // Interroghiamo il DB convertendo la stringa scan_date nel formato corretto
    $stmt_external = $pdo->query("SELECT MAX(to_timestamp(scan_date, 'DD/MM/YYYY HH24:MI')) FROM inventory_external");
    $db_date_external = $stmt_external->fetchColumn();

    if ($db_date_external) {
        // Formattiamo la data nel formato internazionale YYYY-MM-DD
        $last_external_import = date("Y-m-d", strtotime($db_date_external));
    }
} catch (Exception $e) {
    // Se la tabella è vuota o la colonna non corrisponde, gestisce l'errore senza rompere la pagina
    $last_external_import = "Error / No Data";
}


// 2. Red Hat Satellite Inventory Logic (Robust against "N/A" values)
$last_satellite_import = "Never / No Data";
try {
    // We explicitly exclude 'N/A' and empty strings to prevent conversion syntax errors
    $stmt_satellite = $pdo->query("
        SELECT MAX(last_checkin::timestamp)
        FROM inventory_satellite
        WHERE last_checkin IS NOT NULL
          AND last_checkin != 'N/A'
          AND last_checkin != ''
    ");
    $db_date_sat = $stmt_satellite->fetchColumn();

    if ($db_date_sat) {
        $last_satellite_import = date("Y-m-d", strtotime($db_date_sat));
    }
} catch (Exception $e) {
    // Falls back smoothly in case of schema mismatches
    $last_satellite_import = "Error / No Data";
}













$filter_missing = $_GET['missing'] ?? 'all';
$hasContentView = static fn (?string $value): bool =>
    !in_array(strtoupper(trim($value ?? '')), ['', 'N/A', 'N/D', 'NULL'], true);
$filter_os = $_GET['os'] ?? 'all';
$filter_search = $_GET['search'] ?? '';

// --- 1. CARICAMENTO DATI ---
$external_rows = $pdo->query("SELECT hostname, os, ip, scan_date, status FROM inventory_external ORDER BY hostname")->fetchAll(PDO::FETCH_ASSOC);
$external_count = count($external_rows);

$sat_stmt = $pdo->query("SELECT hostname, os, ip, kernel, content_view_environment, location, last_checkin, status, role FROM inventory_satellite");
$sat_lookup = [];
$satellite_count = 0;


// --- CARICAMENTO NOTE ---
$notes_stmt = $pdo->query("SELECT hostname, notes, migration_date FROM server_notes");
$notes_lookup = [];
foreach ($notes_stmt->fetchAll(PDO::FETCH_ASSOC) as $note_row) {
    $notes_lookup[normalize_hostname($note_row['hostname'])] = $note_row;
}

// --- CARICAMENTO INFRASTRUCTURE HOSTS da inventory_satellite.role ---
// Satellite e Capsule identificati dalla colonna role — non serve tabella separata
$infra_lookup = [];
try {
    $infra_stmt = $pdo->query("
        SELECT hostname, role, os, ip, kernel, location, last_checkin, content_view_environment
        FROM inventory_satellite
        WHERE role IN ('satellite', 'capsule')
        ORDER BY role, hostname
    ");
    foreach ($infra_stmt->fetchAll(PDO::FETCH_ASSOC) as $infra) {
        $norm_infra = normalize_hostname($infra['hostname']);
        $infra_lookup[$norm_infra] = $infra;
        $infra_lookup[strtolower(trim($infra['hostname']))] = $infra;
    }
} catch (Exception $e) {
    $infra_lookup = [];
}

// --- CARICAMENTO ESCLUSIONI da inventory_external.status ---
// Le esclusioni vivono su inventory_external (sopravvivono ai reimport di Satellite)
$exclusions_lookup = [];
try {
    $excl_stmt = $pdo->query("
        SELECT LOWER(TRIM(hostname)) as hostname
        FROM inventory_external
        WHERE status IN ('excluded', 'decommissioned')
    ");
    foreach ($excl_stmt->fetchAll(PDO::FETCH_COLUMN) as $excl_hostname) {
        $exclusions_lookup[$excl_hostname] = true;
    }
} catch (Exception $e) {
    $exclusions_lookup = [];
}

while ($s = $sat_stmt->fetch(PDO::FETCH_ASSOC)) {
    $satellite_count++;
    $norm = normalize_hostname($s['hostname']);
    $sat_lookup[$norm] = $s;
}

// --- 4. CONTEGGIO KERNEL CON ORDINAMENTO LOGICO VERSIONATO ---
$kernel_stats_query = $pdo->query("
    SELECT os, kernel, COUNT(*) as total
    FROM inventory_satellite
    WHERE status = 'active' AND kernel IS NOT NULL AND kernel <> 'N/A'
    GROUP BY os, kernel
    ORDER BY
        -- 1. Ordina per Major OS (10, 9, 8, 7)
        (string_to_array(regexp_replace(os, '[^0-9.]', '', 'g'), '.')::int[])[1] DESC,
        -- 2. Ordina per Minor OS (gestisce correttamente 10 > 9)
        string_to_array(regexp_replace(os, '[^0-9.]', '', 'g'), '.')::int[] DESC,
        -- 3. Ordina per Kernel (stessa logica)
        string_to_array(regexp_replace(kernel, '[^0-9.]', '', 'g'), '.')::int[] DESC
");
$kernel_stats = $kernel_stats_query->fetchAll(PDO::FETCH_ASSOC);



// --- 2. ELABORAZIONE E MATCHING ---
$merged_rows = [];
$missing_count = 0;
$matched_sat_keys = [];

// Inizializziamo i contatori a zero
$active_external_count = 0;
$anomalyHosts = array_fill_keys(['unhealthy', 'ip', 'content_view', 'kernel', 'fqdn'], []);
$requestedAnomaly = $_GET['satellite_anomaly'] ?? '';
$satelliteAnomaly = is_string($requestedAnomaly) && isset($anomalyHosts[$requestedAnomaly]) ? $requestedAnomaly : '';
$satelliteMigrationCounts = [
    'RHEL7toRHEL8' => 0,
    'RHEL8.10toRHEL9.8' => 0,
    'RHEL9.8toRHEL10.2' => 0,
];
$external_rhel7 = $external_rhel8 = $external_rhel9 = $external_rhel10 = $external_unknown = 0;
$sat_rhel7 = $sat_rhel8 = $sat_rhel9 = $sat_rhel10 = $sat_unknown = 0;

foreach ($external_rows as $row) {
    $norm_external = normalize_hostname($row['hostname']);
    $sat_record = $sat_lookup[$norm_external] ?? null;
    $sat = ($sat_record && ($sat_record['status'] ?? 'active') !== 'missing') ? $sat_record : null;
    $iv_status = $row['status'] ?? 'active';

    // Salta infrastructure hosts (Satellite + Capsule) — gestiti separatamente
    if (isset($infra_lookup[$norm_external]) || isset($infra_lookup[strtolower(trim($row['hostname']))])) {
        // Segniamo il match per evitare che appaiano nella satellite-only
        if ($sat_record) $matched_sat_keys[$norm_external] = true;
        $merged_rows[] = ['external' => $row, 'satellite' => $sat_record, 'is_infra' => true];
        continue;
    }

    // L'esclusione viene da inventory_external.status
    $host_key         = strtolower(trim($row['hostname']));
    $host_key_norm    = explode('.', $host_key)[0];
    $is_excluded_host = isset($exclusions_lookup[$host_key])
                     || isset($exclusions_lookup[$host_key_norm]);

    // Solo gli host non esclusi e attivi entrano nei conteggi
    if ($iv_status === 'active' && !$is_excluded_host) {
        $active_external_count++;

        $iv_major = detect_os_major($row['os'] ?? '');
        if ($iv_major === '7')      $external_rhel7++;
        elseif ($iv_major === '8')  $external_rhel8++;
        elseif ($iv_major === '9')  $external_rhel9++;
        elseif ($iv_major === '10') $external_rhel10++;
        else                        $external_unknown++;
    }

    if ($sat) {
        // Presente nel CSV corrente: active oppure unhealthy.
        $matched_sat_keys[$norm_external] = true;
    } elseif ($iv_status === 'active' && !$is_excluded_host) {
        $missing_count++;
    }

    $merged_rows[] = ['external' => $row, 'satellite' => $sat, 'is_infra' => false];
}

// --- 3. CALCOLO SATELLITE ONLY E TOTALE SATELLITE ATTIVO ---
$satellite_only_count = 0;

foreach ($sat_lookup as $key => $sat_data) {
    $s_status    = $sat_data['status'] ?? 'active';
    $s_host_key  = strtolower(trim($sat_data['hostname'] ?? ''));
    $s_excluded  = isset($exclusions_lookup[$s_host_key]) || isset($exclusions_lookup[$key]);

    // Salta infrastructure hosts
    if (isset($infra_lookup[$key]) || isset($infra_lookup[$s_host_key])) continue;

    // Solo gli host attivi e non esclusi entrano nei conteggi
    if ($s_status === 'active' && !$s_excluded) {
        if (in_array(strtoupper(trim($sat_data['ip'] ?? '')), ['', 'N/A', 'N/D', 'NULL'], true)) {
            $anomalyHosts['ip'][$key] = true;
        }

        if (!isset($matched_sat_keys[$key])) {
            $satellite_only_count++;
        }
    }

    // Count hosts present in Satellite even when their check-in is unhealthy.
    if (!$s_excluded && in_array($s_status, ['active', 'unhealthy'], true)) {
        $contentView = $sat_data['content_view_environment'] ?? '';
        foreach ($satelliteMigrationCounts as $migrationView => $count) {
            $pattern = '/(?<![a-z0-9.])' . preg_quote($migrationView, '/') . '(?![a-z0-9.])/i';
            if (preg_match($pattern, $contentView)) {
                $satelliteMigrationCounts[$migrationView]++;
                break;
            }
        }
        if (!$hasContentView($sat_data['content_view_environment'] ?? null)) {
            $anomalyHosts['content_view'][$key] = true;
        }
        if (!is_valid_kernel_version($sat_data['kernel'] ?? null)) {
            $anomalyHosts['kernel'][$key] = true;
        }
        $hostname = rtrim(trim($sat_data['hostname'] ?? ''), '.');
        if (!str_contains($hostname, '.') || filter_var($hostname, FILTER_VALIDATE_IP) || !is_valid_hostname($hostname)) {
            $anomalyHosts['fqdn'][$key] = true;
        }
        if (satellite_inventory_is_unhealthy($sat_data)) {
            $anomalyHosts['unhealthy'][$key] = true;
        }
        $sat_major = detect_os_major($sat_data['os'] ?? '');
        if ($sat_major === '7')      $sat_rhel7++;
        elseif ($sat_major === '8')  $sat_rhel8++;
        elseif ($sat_major === '9')  $sat_rhel9++;
        elseif ($sat_major === '10') $sat_rhel10++;
        else                         $sat_unknown++;
    }
}



// 1. Recuperiamo il filtro location inviato via GET (se non c'è, impostiamo 'all')
$filter_location = $_GET['location'] ?? 'all';
$requestedContentView = $_GET['content_view'] ?? '';
$filterContentView = is_string($requestedContentView) ? trim($requestedContentView) : '';
$contentViewOptions = [];
foreach ($sat_lookup as $host) {
    $value = trim($host['content_view_environment'] ?? '');
    if ($hasContentView($value)) $contentViewOptions[] = $value;
}
$contentViewOptions = array_values(array_unique($contentViewOptions));
natcasesort($contentViewOptions);

// 2. Query dinamica per estrarre tutte le location uniche presenti nel DB (escludendo N/A e vuoti)
$locations_list = [];
try {
    $stmt_loc = $pdo->query("SELECT DISTINCT location FROM inventory_satellite WHERE location IS NOT NULL AND location != 'N/A' AND location != '' ORDER BY location ASC");
    $locations_list = $stmt_loc->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    // Fallback sicuro se la tabella fosse vuota
    $locations_list = [];
}



// Soglia operativa centralizzata per il last check-in Satellite.
$satellite_checkin_limit = date('Y-m-d H:i:s', strtotime('-' . SATELLITE_CHECKIN_MAX_AGE_DAYS . ' days'));

$outdated_satellite_count = 0;
$total_satellite_count = 0;

try {
    // Contiamo gli host unhealthy: presenti in Satellite con check-in scaduto/mancante
    // Escludiamo i record fantasma (os vuoto) e gli host già esclusi da External
    $stmt_out = $pdo->prepare("
        SELECT COUNT(*)
        FROM inventory_satellite s
        INNER JOIN inventory_external i
            ON LOWER(SPLIT_PART(s.hostname, '.', 1)) = LOWER(SPLIT_PART(i.hostname, '.', 1))
        WHERE i.status = 'active'
          AND (s.os IS NOT NULL AND s.os != '' AND s.os != 'N/A')
          AND (
                s.last_checkin IS NULL
             OR s.last_checkin = 'N/A'
             OR s.last_checkin = ''
             OR (
                  s.last_checkin != 'N/A'
                  AND s.last_checkin != ''
                  AND s.last_checkin::timestamp < :limit_date
                )
          )
    ");
    $stmt_out->execute([':limit_date' => $satellite_checkin_limit]);
    $outdated_satellite_count = $stmt_out->fetchColumn();

    // Totale host censiti su Satellite (esclude fantasmi)
    $total_satellite_count = $pdo->query("
        SELECT COUNT(*) FROM inventory_satellite
        WHERE os IS NOT NULL AND os != '' AND os != 'N/A'
    ")->fetchColumn();

} catch (Exception $e) {
    $outdated_satellite_count = 0;
}


// ... dopo la connessione al DB ($pdo) e gli altri conteggi esistenti ...




// Ricalcolo Coverage sui dati attivi
$coverage = ($active_external_count > 0) ? round((($active_external_count - $missing_count) / $active_external_count) * 100, 1) : 0;

// --- STATISTICHE INFRASTRUCTURE HOSTS (Satellite + Capsule) ---
// Tutti i dati vengono da inventory_satellite (aggiornati ad ogni import CSV)
// Il campo role identifica satellite/capsule senza tabelle separate
$infra_stats = [];
try {
    $infra_stmt = $pdo->query("
        SELECT
            s.hostname, s.role, s.os, s.ip, s.kernel,
            s.location, s.last_checkin, s.content_view_environment,
            i.os        AS iv_os,
            i.ip        AS iv_ip,
            i.scan_date AS iv_scan_date,
            i.role      AS iv_role
        FROM inventory_satellite s
        LEFT JOIN inventory_external i
            ON LOWER(SPLIT_PART(s.hostname, '.', 1)) = LOWER(SPLIT_PART(i.hostname, '.', 1))
        WHERE s.role IN ('satellite', 'capsule')
        ORDER BY CASE s.role WHEN 'satellite' THEN 0 ELSE 1 END, s.hostname
    ");
    foreach ($infra_stmt->fetchAll(PDO::FETCH_ASSOC) as $inf) {
        $infra_stats[] = [
            'hostname'     => $inf['hostname'],
            'role'         => $inf['role'],
            'os'           => $inf['os'] ?: ($inf['iv_os'] ?: 'N/A'),
            'ip'           => $inf['ip'] ?: ($inf['iv_ip'] ?: 'N/A'),
            'kernel'       => $inf['kernel'] ?: 'N/A',
            'location'     => $inf['location'] ?: 'N/A',
            'last_checkin' => $inf['last_checkin'] ?: 'N/A',
            'cv_env'       => $inf['content_view_environment'] ?: 'N/A',
            'iv_scan_date' => $inf['iv_scan_date'] ?: 'N/A',
        ];
    }
} catch (Exception $e) {
    $infra_stats = [];
}
// Calcolati sul loop merged_rows (stessa logica dei filtri PHP)
$satellite_checkin_limit_obj = (new DateTime())->modify('-' . SATELLITE_CHECKIN_MAX_AGE_DAYS . ' days');

$unified_healthy   = 0;
$unified_unhealthy = 0;
$satonly_healthy   = 0;
$satonly_unhealthy = 0;

foreach ($merged_rows as $m) {
    $iv  = $m['external'];
    $sat = $m['satellite'];

    // Skippa infra hosts (Satellite/Capsule) — hanno contatori separati
    if (!empty($m['is_infra'])) continue;

    // Skippa esclusi e non-active
    $h_key      = strtolower(trim($iv['hostname'] ?? ''));
    $is_excl    = isset($exclusions_lookup[$h_key]) || isset($exclusions_lookup[normalize_hostname($iv['hostname'] ?? '')]);
    $iv_status  = $iv['status'] ?? 'active';
    if ($is_excl || $iv_status !== 'active') continue;

    // Solo host con match in Satellite (not missing)
    if (!$sat) continue;

    $lc = $sat['last_checkin'] ?? '';
    if (!empty($lc) && $lc !== 'N/A' && $lc !== 'N/D') {
        $lc_obj = DateTime::createFromFormat('Y-m-d', substr($lc, 0, 10));
        if ($lc_obj && $lc_obj >= $satellite_checkin_limit_obj) {
            $unified_healthy++;
        } else {
            $unified_unhealthy++;
        }
    } else {
        $unified_unhealthy++;
    }
}

// Satellite Only
foreach ($sat_lookup as $norm_name => $sat_data) {
    if (isset($matched_sat_keys[$norm_name])) continue; // già contato in unified

    $s_hkey   = strtolower(trim($sat_data['hostname'] ?? ''));
    $s_excl   = isset($exclusions_lookup[$s_hkey]);
    $s_status = $sat_data['status'] ?? 'active';
    if ($s_excl || !in_array($s_status, ['active', 'unhealthy'], true)) continue;

    // Salta infra hosts
    if (isset($infra_lookup[$norm_name]) || isset($infra_lookup[$s_hkey])) continue;

    // Escludi fantasmi
    if (empty($sat_data['os']) || $sat_data['os'] === 'N/A') continue;

    $lc = $sat_data['last_checkin'] ?? '';
    if (!empty($lc) && $lc !== 'N/A' && $lc !== 'N/D') {
        $lc_obj = DateTime::createFromFormat('Y-m-d', substr($lc, 0, 10));
        if ($lc_obj && $lc_obj >= $satellite_checkin_limit_obj) {
            $satonly_healthy++;
        } else {
            $satonly_unhealthy++;
        }
    } else {
        $satonly_unhealthy++;
    }
}

$total_healthy   = $unified_healthy   + $satonly_healthy;
$total_unhealthy = $unified_unhealthy + $satonly_unhealthy;





$satelliteInventoryRows = static function () use (
    $sat_lookup, $infra_lookup, $satelliteAnomaly, $anomalyHosts, $satellite_checkin_limit_obj,
    $filter_search, $filter_os, $filter_missing, $hasContentView, $filterContentView
): Generator {
    foreach ($sat_lookup as $norm_name => $sat_data) {
        if (isset($infra_lookup[$norm_name])) continue;
        if ($satelliteAnomaly !== '' && !isset($anomalyHosts[$satelliteAnomaly][$norm_name])) continue;

        // --- Calcolo stale checkin per questa riga ---
        $s_stale_checkin = false;
        $s_checkin_display = 'N/A';
        $s_checkin_raw = $sat_data['last_checkin'] ?? '';
        if (!empty($s_checkin_raw) && $s_checkin_raw !== 'N/A' && $s_checkin_raw !== 'N/D') {
            $s_checkin_display = $s_checkin_raw;
            $s_checkin_obj = DateTime::createFromFormat('Y-m-d', substr($s_checkin_raw, 0, 10));
            if ($s_checkin_obj && $s_checkin_obj < $satellite_checkin_limit_obj) {
                $s_stale_checkin = true;
            }
        } else {
            // N/A o vuoto = anomalia
            $s_stale_checkin = true;
            $s_checkin_display = 'N/A';
        }

        // --- Filtri ---
        if (!empty($filter_search) && strpos(strtolower($sat_data['hostname']), strtolower($filter_search)) === false) continue;
        if ($filter_os != 'all' && detect_os_major($sat_data['os'] ?? '') != $filter_os) continue;
        if ($filter_missing == 'unhealthy' && !$s_stale_checkin) continue;
        if ($filter_missing == 'healthy'   &&  $s_stale_checkin) continue;
        if ($filter_missing === 'has_content_view' && !$hasContentView($sat_data['content_view_environment'] ?? null)) continue;
        if ($filter_missing === 'null_content_view' && $hasContentView($sat_data['content_view_environment'] ?? null)) continue;
        if ($filterContentView !== '' && trim($sat_data['content_view_environment'] ?? '') !== $filterContentView) continue;
        yield [$sat_data, $s_stale_checkin, $s_checkin_display];
    }
};

$unifiedInventoryRows = static function () use (
    $merged_rows, $satellite_checkin_limit_obj, $filter_search, $filter_missing, $filter_os,
    $filter_location, $hasContentView, $filterContentView
): Generator {
    foreach ($merged_rows as $merged) {
        $row = $merged['external'];
        $sat = $merged['satellite'];

        // Gli infrastructure host (Satellite/Capsule) non appaiono nella tabella normale
        if (!empty($merged['is_infra'])) continue;

        $is_missing = !$sat;

        // --- PRE-CALCOLO STATO SALUTE SATELLITE (Soglia 30 Giorni) ---
        // Gli host MISSING non entrano nel filtro unhealthy: il loro problema
        // è l'assenza da Satellite, non il check-in. Usare il filtro "Missing" per loro.
        $is_stale_checkin = false;
        if (!$sat) {
            // Missing in Satellite: non è un problema di check-in
            $is_stale_checkin = false;
        } elseif (!empty($sat['last_checkin']) && $sat['last_checkin'] !== 'N/A') {
            $checkin_date_part = substr($sat['last_checkin'], 0, 10);
            $checkin_obj = DateTime::createFromFormat('Y-m-d', $checkin_date_part);
            if ($checkin_obj && $checkin_obj < $satellite_checkin_limit_obj) {
                $is_stale_checkin = true; // Presente in Satellite ma check-in scaduto
            }
        } else {
            // Presente in Satellite ma last_checkin è N/A o vuoto → anomalia reale
            $is_stale_checkin = true;
        }



        // --- Filtri ---
        // 1. Filtro di Ricerca Hostname
        if (!empty($filter_search)) {
            $term = strtolower($filter_search);
            $name_i = strtolower($row['hostname'] ?? '');
            $name_s = ($sat) ? strtolower($sat['hostname'] ?? '') : '';
            if (strpos($name_i, $term) === false && strpos($name_s, $term) === false) continue;
        }

        // Logica del filtro "Missing Status / Telemetry" ad un bivio a 4 opzioni
        if ($filter_missing == 'missing'   && !$is_missing) continue;
        if ($filter_missing == 'matched'   &&  $is_missing) continue;
        // Unhealthy e Healthy: escludono sempre gli host missing (usare filtro "Missing" per quelli)
        if ($filter_missing == 'unhealthy' && ($is_missing || !$is_stale_checkin)) continue;
        if ($filter_missing == 'healthy'   && ($is_missing ||  $is_stale_checkin)) continue;
        if ($filter_missing === 'has_content_view' && ($is_missing || !$hasContentView($sat['content_view_environment'] ?? null))) continue;
        if ($filter_missing === 'null_content_view' && ($is_missing || $hasContentView($sat['content_view_environment'] ?? null))) continue;
        if ($filterContentView !== '' && ($is_missing || trim($sat['content_view_environment'] ?? '') !== $filterContentView)) continue;

        // 3. Filtro Versione Sistema Operativo (OS Major)
        if ($filter_os != 'all' && detect_os_major($row['os'] ?? '') != $filter_os) continue;

        // 4. CORRETTO: Nuovo Filtro per la Location in PHP Memory
        if ($filter_location !== 'all') {
            // Recuperiamo la location di Satellite se esiste, altrimenti impostiamo 'N/A'
            $current_location = ($sat && !empty($sat['location'])) ? $sat['location'] : 'N/A';

            // Se la location del server corrente non è quella cercata, saltiamo la riga
            if ($current_location !== $filter_location) {
                continue;
            }
        }

        yield [$row, $sat];
    }
};

$inventoryFilters = inventory_dashboard_filter_params($_GET);
$inventoryManagementUrl = 'satellite_inventory.php' . ($inventoryFilters ? '?' . http_build_query($inventoryFilters) : '');
$inventoryExport = $_GET['export_inventory'] ?? '';
if (in_array($inventoryExport, ['satellite', 'unified'], true)) {
    if ($inventoryExport === 'unified' && !$externalDashboardVisibility['unified']) {
        http_response_code(404);
        exit;
    }
    export_dashboard_inventory_csv($inventoryExport, $satelliteInventoryRows, $unifiedInventoryRows, $notes_lookup);
    exit;
}

?>

<!DOCTYPE html>
<html>

<head>
    <title>MoonCrater - Infrastructure Control Plane Patching</title>
    <link rel="icon" type="image/png" sizes="any" href="assets/img/favicon-mooncrater-130.png">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        /* Host esclusi dai conteggi: grigio opaco, testo tenue, dati ancora leggibili */
        tr.excluded-row {
            opacity: 0.45;
            filter: grayscale(60%);
        }
        tr.excluded-row td {
            color: #7f8c8d !important;
        }
        tr.excluded-row:hover {
            opacity: 0.65;
        }
    </style>
    <script>window.CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;</script>
<?php if (!$is_admin): ?><style>.btn-exclude, [onclick^="infraEditStart"] { display:none !important; }.note-cell-style input, .note-cell-style textarea { pointer-events:none; opacity:.75; }</style><?php endif; ?>
</head>

<body>


<div class="container">



    <?php require APP_ROOT . '/app/View/product_header.php'; ?>

    <script>
        // Forza sempre il tema dark — il tema light è disabilitato
        document.documentElement.setAttribute('data-theme', 'dark');
        document.body.setAttribute('data-theme', 'dark');
    </script>


<?php
// ... logica esistente ...

// 2. Fetch the last modified time of the import script as an indicator
$last_import_date = "Never";
if (file_exists('import_satellite.php')) {
    date_default_timezone_set('Europe/Rome');
    $last_import_date = date("Y-m-d H:i:s", filemtime('import_satellite.php'));
}
?>




    <div class="inventory-summary" id="satellite-inventory-actions">
    <div class="inventory-summary-counts">

        <?php
        // Coverage: verde se >= 90%, giallo se >= 70%, rosso sotto
        $cov_val = (float)$coverage;
        $cov_color = $cov_val >= 90 ? '#2ecc71' : ($cov_val >= 70 ? '#f39c12' : '#e74c3c');
        ?>

        <?php if ($externalDashboardVisibility['active']): ?>
        <!-- External Active -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-top: 3px solid rgba(52,152,219,0.5); border-radius: 6px; padding: 16px 18px; display: flex; flex-direction: column; gap: 6px;">
            <div style="font-size: 11px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: bold;">External Active</div>
            <div style="font-size: 32px; font-weight: 700; color: #3498db; line-height: 1;"><?= $active_external_count ?></div>
            <div style="font-size: 11px; color: #566573;">Active External servers</div>
        </div>
        <?php endif; ?>

        <!-- Satellite Active -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-top: 3px solid rgba(52,152,219,0.5); border-radius: 6px; padding: 16px 18px; display: flex; flex-direction: column; gap: 6px;">
            <div style="display:flex;align-items:stretch;flex-wrap:wrap;gap:8px 20px;">
            <div class="satellite-count-pair">
                <?php foreach ($inventoryCounters as [$label, $count, $description, $countedAt, $stale]): ?>
                    <div class="satellite-metric-tile">
                        <div style="font-size:11px;color:#7f8c8d;text-transform:uppercase;letter-spacing:.5px;font-weight:bold;"><?= $label ?></div>
                        <div style="font-size:32px;font-weight:700;line-height:1;color:#3498db;"><?= $count ?? '—' ?></div>
                        <div style="font-size:11px;color:#abb2b9;"><?= $description ?></div>
                        <div style="font-size:11px;color:#abb2b9;">
                            <?php if ($countedAt !== null): ?>
                                Last count <time><?= htmlspecialchars($countedAt) ?></time>
                                <?php if ($stale): ?><span style="color:#f39c12;"> · Last available</span><?php endif; ?>
                            <?php else: ?>
                                Satellite count unavailable
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div aria-label="Satellite OS Distribution" title="Includes hosts with an unhealthy check-in"
                 style="display:flex;flex-wrap:wrap;gap:8px;">
                <?php foreach ([
                    ['RHEL 7', $sat_rhel7, '#e74c3c'],
                    ['RHEL 8', $sat_rhel8, '#f39c12'],
                    ['RHEL 9', $sat_rhel9, '#2ecc71'],
                    ['RHEL 10', $sat_rhel10, '#3498db'],
                    ['Unknown', $sat_unknown, '#95a5a6'],
                ] as [$label, $count, $color]): ?>
                    <div class="satellite-metric-tile">
                        <div style="font-size:11px;color:#7f8c8d;text-transform:uppercase;letter-spacing:.5px;font-weight:bold;"><?= $label ?></div>
                        <div style="font-size:32px;font-weight:700;line-height:1;color:<?= $color ?>;"><?= $count ?></div>
                        <div style="font-size:11px;color:#abb2b9;"><?= $label === 'Unknown' ? 'Other or unknown OS' : 'Hosts in Satellite' ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            </div>
        </div>

        <?php if ($externalDashboardVisibility['missing']): ?>
        <!-- Missing in Satellite -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-top: 3px solid rgba(231,76,60,0.6); border-radius: 6px; padding: 16px 18px; display: flex; flex-direction: column; gap: 6px;">
            <div style="font-size: 11px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: bold;">Missing in Sat</div>
            <div style="font-size: 32px; font-weight: 700; color: #e74c3c; line-height: 1;"><?= $missing_count ?></div>
            <div style="font-size: 11px; color: #566573;">External servers missing in Satellite</div>
        </div>
        <?php endif; ?>

        <?php if ($externalDashboardVisibility['coverage']): ?>
        <!-- Coverage -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-top: 3px solid <?= $cov_color ?>88; border-radius: 6px; padding: 16px 18px; display: flex; flex-direction: column; gap: 6px;">
            <div style="font-size: 11px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: bold;">Coverage</div>
            <div style="font-size: 32px; font-weight: 700; color: <?= $cov_color ?>; line-height: 1;"><?= $coverage ?>%</div>
            <div style="font-size: 11px; color: #566573;">External servers covered by Satellite</div>
        </div>
        <?php endif; ?>

        <?php if ($externalDashboardVisibility['satellite_only']): ?>
        <!-- Satellite Only -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-top: 3px solid rgba(243,156,18,0.5); border-radius: 6px; padding: 16px 18px; display: flex; flex-direction: column; gap: 6px;">
            <div style="font-size: 11px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: bold;">Satellite Only</div>
            <div style="font-size: 32px; font-weight: 700; color: #f39c12; line-height: 1;"><?= $satellite_only_count ?></div>
            <div style="font-size: 11px; color: #566573;">Present only in Satellite</div>
        </div>
        <?php endif; ?>

    </div>
    <a class="inventory-onboarding-link inventory-export-link" href="<?= htmlspecialchars($inventoryManagementUrl) ?>">Satellite Inventory Management</a>
    <?php if ($is_admin): ?>
        <a class="inventory-onboarding-link" href="satellite_onboarding.php" target="_blank" rel="noopener">Satellite Server Onboarding</a>
        <a class="inventory-onboarding-link inventory-cleaning-link" href="satellite_cleaning.php" target="_blank" rel="noopener">Satellite Server Cleaning</a>
    <?php endif; ?>
    </div>

    <?php if ($externalDashboardVisibility['os']): ?>
    <div style="margin-bottom:20px;">
        <!-- External OS Distribution -->
        <div style="background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 6px; padding: 14px 18px; display: flex; align-items: center; gap: 20px; flex-wrap: wrap;">
            <div style="font-size: 11px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 0.5px; font-weight: bold; white-space: nowrap;">🖥️ External OS distribution</div>
            <div style="display: flex; gap: 16px; flex-wrap: wrap; align-items: center;">
                <span style="font-size: 13px; color: #566573;">RHEL 7: <strong style="color: <?= $external_rhel7 > 0 ? '#e74c3c' : '#7f8c8d' ?>;"><?= $external_rhel7 ?></strong></span>
                <span style="color: rgba(255,255,255,0.1);">|</span>
                <span style="font-size: 13px; color: #566573;">RHEL 8: <strong style="color: <?= $external_rhel8 > 0 ? '#f39c12' : '#7f8c8d' ?>;"><?= $external_rhel8 ?></strong></span>
                <span style="color: rgba(255,255,255,0.1);">|</span>
                <span style="font-size: 13px; color: #566573;">RHEL 9: <strong style="color: <?= $external_rhel9 > 0 ? '#2ecc71' : '#7f8c8d' ?>;"><?= $external_rhel9 ?></strong></span>
                <span style="color: rgba(255,255,255,0.1);">|</span>
                <span style="font-size: 13px; color: #566573;">RHEL 10: <strong style="color: <?= $external_rhel10 > 0 ? '#3498db' : '#7f8c8d' ?>;"><?= $external_rhel10 ?></strong></span>
                <span style="color: rgba(255,255,255,0.1);">|</span>
                <span style="font-size: 13px; color: #566573;">Unknown: <strong style="color: <?= $external_unknown > 0 ? '#95a5a6' : '#7f8c8d' ?>;"><?= $external_unknown ?></strong></span>
            </div>
        </div>
    </div>
    <?php endif; ?>


    <!-- RIGA 3: Infrastructure (Satellite + Capsule) -->
    <?php if (!empty($infra_stats)): ?>
    <div class="card" style="display:flex;flex-direction:column;margin-bottom:20px;">
        <button type="button" aria-expanded="true" aria-controls="infrastructure-hosts-content" onclick="toggleInventorySection(this, 'infrastructure-hosts-content', 'infrastructure-hosts-arrow')" style="display:flex;align-items:center;justify-content:space-between;width:100%;padding:4px 2px 10px;border:0;border-bottom:1px solid rgba(255,255,255,.08);background:transparent;color:#e5e8e8;cursor:pointer;text-align:left;">
            <span style="font-size:1.5em;font-weight:700;">🛰️ Infrastructure hosts — Satellite &amp; Capsule</span>
            <span id="infrastructure-hosts-arrow" aria-hidden="true" style="font-size:20px;color:#5dade2;">▾</span>
        </button>
        <div id="infrastructure-hosts-content" style="margin-top:16px;">
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
            <?php foreach ($infra_stats as $inf):
                $role_color = $inf['role'] === 'satellite' ? '#9b59b6' : '#3498db';
                $role_label = $inf['role'] === 'satellite' ? 'Satellite' : 'Capsule';
                $safe_id    = str_replace(['.', '-'], '_', $inf['hostname']);
                $hostname_json = htmlspecialchars(json_encode($inf['hostname']), ENT_QUOTES, 'UTF-8');
            ?>
            <div style="background:rgba(0,0,0,.15);border:1px solid rgba(255,255,255,.04);border-radius:6px;padding:12px 14px;min-width:320px;flex:1;">

                <!-- Header: badge ruolo + hostname -->
                <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 12px; padding-bottom: 8px; border-bottom: 1px solid rgba(155,89,182,0.15);">
                    <span style="background: <?= $role_color ?>22; color: <?= $role_color ?>; border: 1px solid <?= $role_color ?>55; border-radius: 3px; padding: 2px 7px; font-size: 10px; font-weight: bold; letter-spacing: 0.5px;"><?= $role_label ?></span>
                    <span id="hostname-view-<?= $safe_id ?>" style="display:inline-flex;align-items:center;gap:7px;">
                        <span style="font-size:13px;color:#e5e8e8;font-weight:bold;"><?= htmlspecialchars($inf['hostname']) ?></span>
                        <?php if ($is_admin): ?><button type="button" onclick="infraEditStart('hostname','<?= $safe_id ?>')" title="Edit <?= $role_label ?> hostname" style="border:0;background:transparent;color:#85929e;cursor:pointer;font-size:13px;">✎</button><?php endif; ?>
                    </span>
                    <?php if ($is_admin): ?><span id="hostname-edit-<?= $safe_id ?>" style="display:none;align-items:center;gap:4px;flex:1;">
                        <input id="hostname-input-<?= $safe_id ?>" value="<?= htmlspecialchars($inf['hostname']) ?>" autocomplete="off" spellcheck="false" style="padding:3px 6px;border-radius:4px;border:1px solid <?= $role_color ?>77;background:rgba(255,255,255,.05);color:#fff;font-size:12px;min-width:210px;flex:1;">
                        <button type="button" onclick="infraSave('hostname','<?= $safe_id ?>',<?= $hostname_json ?>)" title="Save" aria-label="Save" style="display:inline-flex;align-items:center;gap:4px;padding:4px 8px;border-radius:4px;border:1px solid rgba(46,204,113,.3);background:rgba(46,204,113,.1);color:#2ecc71;font-size:11px;font-weight:bold;cursor:pointer;">✓ Save</button>
                        <button type="button" onclick="infraCancel('hostname','<?= $safe_id ?>')" title="Cancel" aria-label="Cancel" style="display:inline-flex;align-items:center;gap:4px;padding:4px 8px;border-radius:4px;border:1px solid rgba(231,76,60,.25);background:rgba(231,76,60,.07);color:#e74c3c;font-size:11px;font-weight:bold;cursor:pointer;">✕ Cancel</button>
                    </span><?php endif; ?>
                </div>

                <div style="display: grid; grid-template-columns: auto 1fr; gap: 6px 14px; font-size: 11px; align-items: center;">
                    <div style="color: #7f8c8d; white-space: nowrap;">OS</div>
                    <div style="color: #abb2b9;"><?= htmlspecialchars($inf['os']) ?></div>

                    <div style="color: #7f8c8d; white-space: nowrap;">IP</div>
                    <div style="color: #abb2b9;"><?= htmlspecialchars($inf['ip']) ?></div>

                    <div style="color: #7f8c8d; white-space: nowrap;">Kernel</div>
                    <div style="color: #abb2b9;"><?= htmlspecialchars($inf['kernel']) ?></div>

                    <div style="color: #7f8c8d; white-space: nowrap;">CV Env</div>
                    <div style="color: #abb2b9;"><?= htmlspecialchars($inf['cv_env']) ?></div>

                    <!-- Location — editabile inline -->
                    <div style="color: #7f8c8d; white-space: nowrap;">Location</div>
                    <div>
                        <span id="loc-view-<?= $safe_id ?>"
                              style="color: #abb2b9; cursor: pointer;"
                              title="Click to edit"
                              onclick="infraEditStart('loc', '<?= $safe_id ?>')">
                            📍 <?= htmlspecialchars($inf['location']) ?>
                        </span>
                        <span id="loc-edit-<?= $safe_id ?>" style="display:none; align-items:center; gap:4px;">
                            <input id="loc-input-<?= $safe_id ?>"
                                   value="<?= htmlspecialchars($inf['location']) ?>"
                                   style="padding:3px 6px; border-radius:4px; border:1px solid rgba(155,89,182,0.4); background:rgba(155,89,182,0.08); color:#fff; font-size:11px; width:130px; outline:none;">
                            <button onclick="infraSave('loc','<?= $safe_id ?>','<?= addslashes($inf['hostname']) ?>')" style="padding:2px 7px; border-radius:3px; border:1px solid rgba(46,204,113,0.35); background:rgba(46,204,113,0.1); color:#2ecc71; font-size:11px; cursor:pointer;">✓</button>
                            <button onclick="infraCancel('loc','<?= $safe_id ?>')" style="padding:2px 7px; border-radius:3px; border:1px solid rgba(255,255,255,0.1); background:rgba(255,255,255,0.04); color:#7f8c8d; font-size:11px; cursor:pointer;">✕</button>
                        </span>
                    </div>

                    <!-- Last check-in — editabile inline -->
                    <div style="color: #7f8c8d; white-space: nowrap;">Last check-in</div>
                    <div>
                        <span id="lc-view-<?= $safe_id ?>"
                              style="color: #abb2b9; cursor: pointer;"
                              title="Click to edit"
                              onclick="infraEditStart('lc', '<?= $safe_id ?>')">
                            🕐 <?= htmlspecialchars($inf['last_checkin'] ?: 'N/A') ?>
                        </span>
                        <span id="lc-edit-<?= $safe_id ?>" style="display:none; align-items:center; gap:4px;">
                            <input id="lc-input-<?= $safe_id ?>"
                                   type="date"
                                   value="<?= htmlspecialchars(substr($inf['last_checkin'] ?? '', 0, 10)) ?>"
                                   style="padding:3px 6px; border-radius:4px; border:1px solid rgba(155,89,182,0.4); background:rgba(155,89,182,0.08); color:#fff; font-size:11px; outline:none;">
                            <button onclick="infraSave('lc','<?= $safe_id ?>','<?= addslashes($inf['hostname']) ?>')" style="padding:2px 7px; border-radius:3px; border:1px solid rgba(46,204,113,0.35); background:rgba(46,204,113,0.1); color:#2ecc71; font-size:11px; cursor:pointer;">✓</button>
                            <button onclick="infraCancel('lc','<?= $safe_id ?>')" style="padding:2px 7px; border-radius:3px; border:1px solid rgba(255,255,255,0.1); background:rgba(255,255,255,0.04); color:#7f8c8d; font-size:11px; cursor:pointer;">✕</button>
                        </span>
                    </div>

                    <div style="color: #7f8c8d; white-space: nowrap;">External scan</div>
                    <div style="color: #abb2b9;"><?= htmlspecialchars($inf['iv_scan_date']) ?></div>
                </div>

            </div>
            <?php endforeach; ?>
        </div>
        </div>
    </div>
    <?php endif; ?>

<div class="dashboard-overview">

    <section class="card agent-health-card">
        <h2 class="dashboard-overview-title">Agent Health &amp; Anomalies</h2>
        <?php
        $healthAnomalies = [
            'unhealthy' => ['Unhealthy hosts', 'Last check-in over ' . SATELLITE_CHECKIN_MAX_AGE_DAYS . ' days ago or missing'],
            'ip' => ['IP anomalies', 'Active hosts without an IP'],
            'content_view' => ['Missing Content View', 'Hosts without a Content View'],
            'kernel' => ['Kernel anomalies', 'Missing or invalid kernel'],
            'fqdn' => ['Non-FQDN hostnames', 'Hosts without a fully qualified name'],
        ];
        ?>
        <div class="agent-health-anomalies">
            <?php foreach ($healthAnomalies as $key => [$label, $description]): ?>
                <a class="agent-health-anomaly<?= $key === 'unhealthy' ? ' agent-health-anomaly-primary' : '' ?>" href="?satellite_anomaly=<?= $key ?>#satellite-only-content">
                    <span class="agent-health-anomaly-label"><?= htmlspecialchars($label) ?></span>
                    <strong><?= count($anomalyHosts[$key]) ?></strong>
                    <span class="agent-health-anomaly-description"><?= htmlspecialchars($description) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
        <table class="agent-health-summary">
            <thead>
                <tr><th scope="col">Inventory</th><th scope="col">Healthy</th><th scope="col">Unhealthy</th></tr>
            </thead>
            <tbody>
                <?php foreach ([
                    ['Total', $total_healthy, $total_unhealthy],
                    ['Satellite Inventory View', $satonly_healthy, $satonly_unhealthy],
                    ['Unified Inventory View', $unified_healthy, $unified_unhealthy],
                ] as [$label, $healthy, $unhealthy]): ?>
                    <tr>
                        <th scope="row"><?= htmlspecialchars($label) ?></th>
                        <td><span class="agent-health-count agent-health-count-ok"><?= $healthy ?></span></td>
                        <td><span class="agent-health-count agent-health-count-warning"><?= $unhealthy ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <!-- CARD 2: Data Ingestion Status -->
    <div class="card" style="display: flex; flex-direction: column; gap: 8px;">
        <p style="font-size: 11px; color: #85929e; text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 4px 0;">📊 Data ingestion status</p>

        <div style="background: rgba(0,0,0,0.15); padding: 9px 11px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.04);">
            <div style="font-size: 10px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 2px;">External — last scan date</div>
            <div style="font-size: 14px; font-weight: 600; color: #2ecc71;"><?= htmlspecialchars($last_external_import) ?></div>
        </div>
        <div style="background: rgba(0,0,0,0.15); padding: 9px 11px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.04);">
            <div style="font-size: 10px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 2px;">Red Hat Satellite — last check-in</div>
            <div style="font-size: 14px; font-weight: 600; color: #3498db;"><?= htmlspecialchars($last_satellite_import) ?></div>
        </div>
        <div style="background: rgba(0,0,0,0.15); padding: 9px 11px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.04);">
            <div style="font-size: 10px; color: #7f8c8d; text-transform: uppercase; margin-bottom: 2px;">Last import action</div>
            <div style="font-size: 12px; color: #d5dbdb;"><?= $last_import_date ?></div>
        </div>
        <div style="font-size: 10px; color: #7f8c8d; border-top: 1px solid rgba(255,255,255,0.06); padding-top: 6px; margin-top: auto;">
            ℹ️ Timestamps from PostgreSQL audit records
        </div>
    </div>

    <!-- CARD 3: Statistics & Views -->
    <div class="card" style="display: flex; flex-direction: column; gap: 6px;">
        <p style="font-size: 11px; color: #85929e; text-transform: uppercase; letter-spacing: 0.5px; margin: 0 0 6px 0;">📈 Statistics &amp; views</p>
        <?php
        $stat_links = [
            ['url' => 'statistics10.php',      'label' => 'RHEL 10 stats', 'color' => '#3498db'],
            ['url' => 'statistics9.php',       'label' => 'RHEL 9 stats',  'color' => '#2ecc71'],
            ['url' => 'statistics8.php',       'label' => 'RHEL 8 stats',  'color' => '#f39c12'],
            ['url' => 'statistics7.php',       'label' => 'RHEL 7 stats',  'color' => '#e74c3c'],
            ...($externalDashboardVisibility['zabbix_stats'] ? [
                ['url' => 'statistics_zabbix.php', 'label' => 'Zabbix Stats', 'icon' => '📡'],
            ] : []),
            ...($externalDashboardVisibility['diff_inventory'] ? [
                ['url' => 'diff_inventory.php', 'label' => 'Diff Inventory View', 'icon' => '&#8646;'],
            ] : []),
            ['url' => 'kernel_stats.php', 'label' => 'Kernel Stats', 'icon' => '⚙️', 'separator' => true],
            ['url' => 'migration_trends.php', 'label' => 'Migration Trends', 'icon' => '&#8644;'],
            ['url' => 'satellite_host_collections.php', 'label' => 'Satellite Host Collections', 'icon' => '&#9776;'],
            ...($is_admin ? [['url' => 'dns_anomalies.php', 'label' => 'DNS Anomalies', 'icon' => '&#9888;']] : []),
        ];
        foreach ($stat_links as $lnk): ?>
            <?php if (!empty($lnk['separator'])): ?>
                <hr style="width:100%;margin:4px 0;border:0;border-top:1px solid rgba(255,255,255,.15);">
            <?php endif; ?>
            <a href="<?= $lnk['url'] ?>" style="display: flex; align-items: center; justify-content: space-between; padding: 8px 10px; border-radius: 6px; border: 1px solid rgba(255,255,255,0.07); background: rgba(255,255,255,0.03); color: #e5e8e8; text-decoration: none; font-size: 12px; transition: background 0.15s; white-space: nowrap;">
                <span style="display: inline-flex; align-items: center; gap: 7px;">
                    <?php if (isset($lnk['color'])): ?>
                        <span aria-hidden="true" style="display:inline-block; width:10px; height:10px; flex:0 0 10px; border-radius:50%; background:<?= htmlspecialchars($lnk['color']) ?>;"></span>
                    <?php else: ?>
                        <span aria-hidden="true"><?= $lnk['icon'] ?></span>
                    <?php endif; ?>
                    <?= htmlspecialchars($lnk['label']) ?>
                </span>
                <span style="color: #7f8c8d; margin-left: 6px;">›</span>
            </a>
        <?php endforeach; ?>
        <hr style="width:100%;margin:4px 0;border:0;border-top:1px solid rgba(255,255,255,.15);">
        <div style="display:flex;flex-direction:column;gap:4px;margin-top:4px;font-size:11px;color:#abb2b9;">
            <span style="color:#85929e;">Migration Content Views</span>
            <?php foreach ($satelliteMigrationCounts as $migrationView => $count): ?>
                <div style="display:flex;justify-content:space-between;gap:8px;">
                    <span><?= htmlspecialchars($migrationView) ?></span>
                    <strong><?= $count ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
    </div>


    <!-- Search & Filters -->
    <section class="card dashboard-filters">
        <h2 class="dashboard-overview-title">Search &amp; Filters</h2>
        <form method="get" class="dashboard-filters-form">

            <div class="dashboard-filters-fields">

                <div class="dashboard-filter-field">
                    <label for="search">Search Hostname:</label>
                    <input type="text" id="search" name="search"
                           value="<?= htmlspecialchars($filter_search) ?>"
                           placeholder="e.g. host01.example.com">
                </div>

                <div class="dashboard-filter-field">
                    <label for="filter-missing">Missing Status:</label>
                    <select id="filter-missing" name="missing" class="dashboard-filter-select">
                        <option value="all"       <?= $filter_missing == 'all'       ? 'selected' : '' ?>>All Systems</option>
                        <option value="missing"   <?= $filter_missing == 'missing'   ? 'selected' : '' ?>>Missing on Satellite</option>
                        <option value="matched"   <?= $filter_missing == 'matched'   ? 'selected' : '' ?>>Present on Satellite</option>
                        <option value="has_content_view" <?= $filter_missing === 'has_content_view' ? 'selected' : '' ?>>Has Content View</option>
                        <option value="null_content_view" <?= $filter_missing === 'null_content_view' ? 'selected' : '' ?>>Content View Null</option>
                        <option value="unhealthy" <?= $filter_missing == 'unhealthy' ? 'selected' : '' ?>>⏳ Unhealthy Check-in (&gt;<?= SATELLITE_CHECKIN_MAX_AGE_DAYS ?>d / N/A)</option>
                        <option value="healthy"   <?= $filter_missing == 'healthy'   ? 'selected' : '' ?>>✅ Healthy Check-in (&lt;=<?= SATELLITE_CHECKIN_MAX_AGE_DAYS ?>d)</option>
                    </select>
                </div>

                <div class="dashboard-filter-field">
                    <label for="filter-content-view">Content View:</label>
                    <select id="filter-content-view" name="content_view" class="dashboard-filter-select">
                        <option value="">All Content Views</option>
                        <?php foreach ($contentViewOptions as $value): ?>
                            <option value="<?= htmlspecialchars($value) ?>" <?= $filterContentView === $value ? 'selected' : '' ?>><?= htmlspecialchars($value) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="dashboard-filter-field">
                    <label for="filter-os">OS Major Version:</label>
                    <select id="filter-os" name="os" class="dashboard-filter-select">
                        <option value="all"     <?= $filter_os == 'all'     ? 'selected' : '' ?>>All Versions</option>
                        <option value="7"       <?= $filter_os == '7'       ? 'selected' : '' ?>>RHEL 7</option>
                        <option value="8"       <?= $filter_os == '8'       ? 'selected' : '' ?>>RHEL 8</option>
                        <option value="9"       <?= $filter_os == '9'       ? 'selected' : '' ?>>RHEL 9</option>
                        <option value="10"      <?= $filter_os == '10'      ? 'selected' : '' ?>>RHEL 10</option>
                        <option value="unknown" <?= $filter_os == 'unknown' ? 'selected' : '' ?>>Unknown</option>
                    </select>
                </div>

                <div class="dashboard-filter-field">
                    <label for="filter-location">Location:</label>
                    <select id="filter-location" name="location" class="dashboard-filter-select">
                        <option value="all" <?= $filter_location == 'all' ? 'selected' : '' ?>>All Locations</option>
                        <?php foreach ($locations_list as $loc): ?>
                            <option value="<?= htmlspecialchars($loc) ?>" <?= $filter_location == $loc ? 'selected' : '' ?>><?= htmlspecialchars($loc) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>

            <div class="dashboard-filters-actions">
                <a href="index.php" class="btn-header">Reset</a>
                <button type="submit" class="btn-header">Apply Filters</button>
            </div>
        </form>
    </section>


</div>




<div class="card" style="margin-bottom: 15px; padding: 15px;">
        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">

            <!-- Bottone show/hide esclusi -->
            <button id="btn-toggle-excluded"
                    onclick="toggleExcludedRows(this)"
                    style="display: flex; align-items: center; gap: 7px; padding: 7px 14px; border-radius: 5px; border: 1px solid rgba(231,76,60,0.35); background: rgba(231,76,60,0.07); color: #e74c3c; font-size: 12px; font-weight: bold; cursor: pointer; white-space: nowrap;">
                <span id="excluded-eye">🚫</span>
                <span id="excluded-label">Excluded hosts hidden</span>
                <span id="excluded-count" style="background: rgba(231,76,60,0.15); border: 1px solid rgba(231,76,60,0.3); border-radius: 3px; padding: 1px 6px; font-size: 11px; margin-left: 2px;">
                    <?php echo count($exclusions_lookup); ?>
                </span>
            </button>
        </div>
    </div>




<div class="card">
    <button type="button" id="toggle-satellite-only" aria-expanded="true" aria-controls="satellite-only-content" aria-label="Toggle Satellite Inventory" onclick="toggleInventorySection(this, 'satellite-only-content', 'satellite-only-arrow')" style="display:flex;align-items:center;justify-content:space-between;width:100%;padding:4px 2px 10px;border:0;border-bottom:1px solid rgba(255,255,255,.08);background:transparent;color:#e5e8e8;cursor:pointer;text-align:left;">
        <span style="font-size:1.5em;font-weight:700;">Satellite Inventory View</span><span id="satellite-only-arrow" aria-hidden="true" style="font-size:20px;color:#5dade2;transition:transform .15s;transform:rotate(90deg)">▸</span>
    </button>
    <div id="satellite-only-content" style="margin-top:16px;">
        <?php if ($satelliteAnomaly !== ''): ?>
            <p>Anomaly filter active · <a href="index.php#satellite-only-content">Clear anomaly filter</a></p>
        <?php endif; ?>
            <fieldset style="display:flex;gap:12px;flex-wrap:wrap;margin:0 0 12px;">
                <legend>Show/Hide Columns</legend>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="2" checked> Satellite Hostname</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="3" checked> OS</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="4" checked> IP</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="5" checked> Kernel</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="6" checked> Content View</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="7" checked> Location</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="satelliteOnlyTable" data-inventory-column="8" checked> Last Check-in</label>
            </fieldset>
    <div class="table-wrapper">
        <table class="table" id="satelliteOnlyTable">
            <thead>
                <tr>
                    <th>#</th>
                    <th class="col-hidden">External Hostname</th>
                    <?php foreach (['Satellite Hostname', 'OS', 'IP', 'Kernel', 'Content View'] as $column): ?>
                        <th scope="col">
                            <button type="button" class="satellite-sort-column"
                                    style="background:none;border:0;color:inherit;font:inherit;cursor:pointer;padding:0;">
                                <?= htmlspecialchars($column) ?> <span aria-hidden="true">↕</span>
                            </button>
                        </th>
                    <?php endforeach; ?>
                    <th>Location</th>
                    <th>Last Checkin</th>
                    <th style="width: 250px; background-color: #fcf8e3; color: #8a6d3b;">Patching Notes & Plan</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>

            <?php
            $s_counter = 1;
            foreach ($satelliteInventoryRows() as [$sat_data, $s_stale_checkin, $s_checkin_display]) {
                    $s_hkey        = strtolower(trim($sat_data['hostname'] ?? ''));
                    $s_is_excluded = isset($exclusions_lookup[$s_hkey]);
                    $s_class       = $s_is_excluded ? 'excluded-row' : '';

                    $current_sat_hostname = $sat_data['hostname'];
                    $note_info    = $notes_lookup[normalize_hostname($current_sat_hostname)] ?? null;
                    $db_note      = trim($note_info['notes'] ?? '');
                    $db_date      = trim($note_info['migration_date'] ?? '');
                    $is_populated_sat = (!empty($db_note) || !empty($db_date));
                    $classes_sat  = 'note-cell-style' . ($is_populated_sat ? ' note-populated' : '');
                    $safe_sat_html_id = 'satellite-' . str_replace('.', '-', $current_sat_hostname);
            ?>

                    <tr class="<?= $s_class ?>">
                        <td><?= $s_counter++ ?></td>
                        <td class="col-hidden">N/A</td>
                        <td><?= htmlspecialchars($sat_data['hostname'] ?? '') ?></td>
                        <td><?= htmlspecialchars($sat_data['os'] ?? '') ?></td>
                        <td><?= htmlspecialchars($sat_data['ip'] ?? '') ?></td>
                        <td style="font-size: 0.85em;"><?= htmlspecialchars($sat_data['kernel'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($sat_data['content_view_environment'] ?? '') ?></td>

                        <td>
                            <span style="padding: 2px 6px; background-color: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); border-radius: 4px; font-size: 0.85em; color: #e5e8e8; font-weight: bold;">
                                📍 <?= htmlspecialchars($sat_data['location'] ?? 'N/A') ?>
                            </span>
                        </td>

                        <!-- Last checkin con evidenziazione anomalia -->
                        <td style="<?= $s_stale_checkin ? 'background: rgba(231,76,60,0.08); color: #e74c3c; font-weight: bold;' : '' ?>">
                            <?php if ($s_stale_checkin): ?>
                                <span style="display: inline-flex; align-items: center; gap: 5px;">
                                    <span style="color: #e74c3c; font-size: 14px;">✕</span>
                                    <span><?= htmlspecialchars($s_checkin_display) ?></span>
                                </span>
                            <?php else: ?>
                                <?= htmlspecialchars($s_checkin_display) ?>
                            <?php endif; ?>
                        </td>

                        <td id="note-td-<?= htmlspecialchars($safe_sat_html_id) ?>" class="<?= $classes_sat ?>">
                            <div style="display: flex; flex-direction: column; gap: 4px;">
                                <input type="date"
                                    onchange="saveNote('<?= addslashes($current_sat_hostname) ?>', this.value, 'date', '<?= addslashes($safe_sat_html_id) ?>')"
                                    value="<?= htmlspecialchars($db_date) ?>"
                                    style="font-size: 0.75em; padding: 2px; border: 1px solid #ccc; border-radius: 3px; width: 100%;">
                                <textarea
                                    onblur="saveNote('<?= addslashes($current_sat_hostname) ?>', this.value, 'text', '<?= addslashes($safe_sat_html_id) ?>')"
                                    placeholder="Patching Notes...."
                                    style="width: 100%; height: 35px; font-size: 0.8em; border: 1px solid #ccc; border-radius: 3px; resize: vertical;"><?= htmlspecialchars($db_note) ?></textarea>
                                <small id="status-<?= htmlspecialchars($safe_sat_html_id) ?>" style="font-size: 0.65em; color: #27ae60; display: none; font-weight: bold;">✅ Saved</small>
                            </div>
                        </td>

                        <td style="text-align: center;">
                            <button class="btn-exclude"
                                    onclick="toggleExclude('<?= htmlspecialchars($sat_data['hostname'] ?? '') ?>', this)"
                                    title="<?= $s_is_excluded ? 'Re-include this host in all counts' : 'Exclude this host from all counts' ?>"
                                    style="padding: 5px 10px; border-radius: 4px; border: 1px solid <?= $s_is_excluded ? 'rgba(46,204,113,0.4)' : 'rgba(231,76,60,0.4)' ?>; background: <?= $s_is_excluded ? 'rgba(46,204,113,0.1)' : 'rgba(231,76,60,0.08)' ?>; color: <?= $s_is_excluded ? '#2ecc71' : '#e74c3c' ?>; font-size: 12px; cursor: pointer; font-weight: bold;">
                                <?= $s_is_excluded ? '↩ Re-include' : '⊘ Exclude' ?>
                            </button>
                        </td>

                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        </div>
    </div>

<?php if ($externalDashboardVisibility['unified']): ?>
<div class="card">
        <button type="button" id="toggle-unified-inventory" aria-expanded="false" aria-controls="unified-inventory-content" aria-label="Toggle Unified Inventory View" onclick="toggleInventorySection(this, 'unified-inventory-content', 'unified-inventory-arrow', 'unified-inventory-pagination')" style="display:flex;align-items:center;justify-content:space-between;width:100%;padding:4px 2px 10px;border:0;border-bottom:1px solid rgba(255,255,255,.08);background:transparent;color:#e5e8e8;cursor:pointer;text-align:left;">
            <span style="font-size:1.5em;font-weight:700;">Unified Inventory View</span><span id="unified-inventory-arrow" aria-hidden="true" style="font-size:20px;color:#5dade2;transition:transform .15s;">▸</span>
        </button>
        <div id="unified-inventory-content" hidden style="margin-top:16px;">
            <fieldset style="display:flex;gap:12px;flex-wrap:wrap;margin:0 0 12px;">
                <legend>Show/Hide Columns</legend>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="1" checked> External Hostname</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="2"> External OS</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="3"> External IP</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="4"> External Scan Date</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="5" checked> Satellite Hostname</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="6" checked> Satellite OS</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="7"> Satellite IP</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="8"> Kernel</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="9" checked> Content View</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="10" checked> Location</label>
                <label class="toggle-checkbox-label"><input type="checkbox" data-inventory-table="mainInventoryTable" data-inventory-column="11" checked> Last Check-in</label>
            </fieldset>
        <div class="table-wrapper">
            <table class="table" id="mainInventoryTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th class="col-iv-hostname">External Hostname</th>
                        <th class="col-iv-os col-hidden">External OS</th>
                        <th class="col-iv-ip col-hidden">External IP</th>
                        <th class="col-iv-scan col-hidden">Scan Date</th>
                        <th>Sat Hostname</th>
                        <th>Sat OS</th>
                        <th class="col-sat-ip col-hidden">Sat IP</th>
                        <th onclick="sortTabellaKernel()" style="cursor: pointer; color: #3498db;" title="Clicca per ordinare" class="col-kernel col-hidden">
                            Kernel <span id="sortIcon">↕</span>
                        </th>
                        <th>CV Env</th>
                        <th>Location</th>
                        <th>Last Check-in</th>
                        <th style="width: 250px; background-color: #fcf8e3; color: #8a6d3b;">Patching Notes &amp; Plan</th>
                        <th style="text-align: center;">Action</th>
                    </tr>
                </thead>
                <tbody>

            <?php
            $counter = 1;
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = 100;
            $filtered_main_count = 0;
            foreach ($unifiedInventoryRows() as [$row, $sat]) {
                $is_missing = !$sat;
                $filtered_main_count++;
                $offset = ($page - 1) * $perPage;
                if ($filtered_main_count <= $offset || $filtered_main_count > $offset + $perPage) continue;

                // --- Logica Date (Soglia critica impostata a 30 giorni) ---
                $scan_date_raw = trim($row['scan_date'] ?? '');
                $date_class = '';
                if (!empty($scan_date_raw) && $scan_date_raw !== 'N/D') {
                    $date_obj = DateTime::createFromFormat('d/m/Y H:i', $scan_date_raw);
                    if (!$date_obj) $date_obj = DateTime::createFromFormat('d/m/Y', substr($scan_date_raw, 0, 10));

                    // Segnalazione se l'ultimo scan External è più vecchio di 30 giorni
                    if ($date_obj && $date_obj < (new DateTime())->modify('-30 days')) {
                        $date_class = 'warn-text';
                    }
                }

                $checkin_class = '';
                $checkin_display = 'N/A';
                if ($sat && !empty($sat['last_checkin']) && $sat['last_checkin'] !== 'N/A' && $sat['last_checkin'] !== 'N/D') {
                    $checkin_display = $sat['last_checkin'];
                    $checkin_date_part = substr($sat['last_checkin'], 0, 10);
                    $checkin_obj = DateTime::createFromFormat('Y-m-d', $checkin_date_part);

                    // Segnalazione se l'ultimo check-in Satellite è più vecchio di 30 giorni
                    if ($checkin_obj && $checkin_obj < $satellite_checkin_limit_obj) {
                        $checkin_class = 'warn-text';
                    }
                } elseif ($sat) {
                    // Host presente in Satellite ma last_checkin assente o N/A → anomalia
                    $checkin_display = 'N/A';
                    $checkin_class = 'warn-text';
                }
                // Se $sat è null (missing) checkin_display rimane 'N/D' e checkin_class rimane ''
                // perché il problema è l'assenza da Satellite, non il check-in

                $status = $row['status'] ?? 'active';

                // Recuperiamo lo stato definitivo: Satellite ha priorità su External
                $status = $sat['status'] ?? $row['status'] ?? 'active';

                // Esclusione da host_exclusions (indipendente dall'import)
                $h_key       = strtolower(trim($row['hostname'] ?? ''));
                $is_excluded = isset($exclusions_lookup[$h_key])
                            || isset($exclusions_lookup[normalize_hostname($row['hostname'] ?? '')]);

                // Classe CSS riga
                $row_class = '';
                if ($is_excluded) {
                    $row_class = 'excluded-row';
                } elseif ($is_missing) {
                    $row_class = 'missing';
                }

                ?>

                <tr class="<?= $row_class ?>">
                    <td><?= $counter++ ?></td>
                    <td class="col-iv-hostname"><?= htmlspecialchars($row['hostname'] ?? '') ?></td>
                    <td class="col-iv-os col-hidden"><?= htmlspecialchars($row['os'] ?? '') ?></td>
                    <td class="col-iv-ip col-hidden"><?= htmlspecialchars($row['ip'] ?? '') ?></td>
                    <td class="col-date col-iv-scan col-hidden <?= $date_class ?>"><?= htmlspecialchars($scan_date_raw ?: 'N/A') ?> <?= $date_class ? '⚠️' : '' ?></td>

                    <?php if ($sat): ?>
                        <td><?= htmlspecialchars($sat['hostname'] ?? '') ?></td>
                        <td><?= htmlspecialchars($sat['os'] ?? '') ?></td>
                        <td class="col-sat-ip col-hidden"><?= htmlspecialchars($sat['ip'] ?? '') ?></td>
                        <td class="kernel-cell col-kernel col-hidden"><?= htmlspecialchars($sat['kernel'] ?? 'N/A') ?></td>
                        <td><?= htmlspecialchars($sat['content_view_environment'] ?? 'N/A') ?></td>
                        <td>
                            <span style="padding: 2px 6px; background-color: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); border-radius: 4px; font-size: 0.85em; color: #e5e8e8; font-weight: bold;">
                                📍 <?= htmlspecialchars($sat['location'] ?? 'N/A') ?>
                            </span>
                        </td>
                        <td style="<?= $checkin_class ? 'background: rgba(231,76,60,0.08); color: #e74c3c; font-weight: bold;' : '' ?>">
                            <?php if ($checkin_class): ?>
                                <span style="display: inline-flex; align-items: center; gap: 5px;">
                                    <span style="color: #e74c3c; font-size: 14px;">✕</span>
                                    <span><?= htmlspecialchars($checkin_display) ?></span>
                                </span>
                            <?php else: ?>
                                <?= htmlspecialchars($checkin_display) ?>
                            <?php endif; ?>
                        </td>
                    <?php else: ?>
                        <td class="crit">MISSING</td>
                        <td class="crit">MISSING</td>
                        <td class="col-sat-ip col-hidden crit">MISSING</td>
                        <td class="col-kernel col-hidden crit">MISSING</td>
                        <td class="crit">MISSING</td>
                        <td class="crit">MISSING</td>
                        <td class="crit">MISSING</td>
                    <?php endif; ?>

                        <?php
                            $current_hostname = $row['hostname'];
                            $note_info = $notes_lookup[normalize_hostname($current_hostname)] ?? null;
                            $db_note = trim($note_info['notes'] ?? '');
                            $db_date = trim($note_info['migration_date'] ?? '');
                            $is_populated = (!empty($db_note) || !empty($db_date));
                            $classes = 'note-cell-style' . ($is_populated ? ' note-populated' : '');
                            $safe_html_id = str_replace('.', '-', $current_hostname);
                        ?>
                        <td id="note-td-<?= htmlspecialchars($safe_html_id) ?>" class="<?= $classes ?>">
                            <div style="display: flex; flex-direction: column; gap: 4px;">
                                <input type="date"
                                    onchange="saveNote('<?= addslashes($current_hostname) ?>', this.value, 'date', '<?= addslashes($safe_html_id) ?>')"
                                    value="<?= htmlspecialchars($db_date) ?>"
                                    style="font-size: 0.75em; padding: 2px; border: 1px solid #ccc; border-radius: 3px; width: 100%;">
                                <textarea
                                    onblur="saveNote('<?= addslashes($current_hostname) ?>', this.value, 'text', '<?= addslashes($safe_html_id) ?>')"
                                    placeholder="Patching Notes..."
                                    style="width: 100%; height: 35px; font-size: 0.8em; border: 1px solid #ccc; border-radius: 3px; resize: vertical; font-family: sans-serif;"><?= htmlspecialchars($db_note) ?></textarea>
                                <small id="status-<?= htmlspecialchars($safe_html_id) ?>" style="font-size: 0.65em; color: #27ae60; display: none; font-weight: bold;">✅ Saved</small>
                            </div>
                        </td>

                        <!-- UNICA COLONNA ACTION -->
                        <td style="white-space: nowrap; text-align: center;">
                            <button class="btn-exclude"
                                    onclick="toggleExclude('<?= htmlspecialchars($row['hostname'] ?? $sat['hostname'] ?? '') ?>', this)"
                                    title="<?= $is_excluded ? 'Re-include this host in all counts' : 'Exclude this host from all counts' ?>"
                                    style="padding: 5px 10px; border-radius: 4px; border: 1px solid <?= $is_excluded ? 'rgba(46,204,113,0.4)' : 'rgba(231,76,60,0.4)' ?>; background: <?= $is_excluded ? 'rgba(46,204,113,0.1)' : 'rgba(231,76,60,0.08)' ?>; color: <?= $is_excluded ? '#2ecc71' : '#e74c3c' ?>; font-size: 12px; cursor: pointer; font-weight: bold;">
                                <?= $is_excluded ? '↩ Re-include' : '⊘ Exclude' ?>
                            </button>
                        </td>
                </tr>
            <?php } ?>
        </tbody>


        </table>
    </div>
    </div>
</div>





<?php $main_pages = max(1, (int)ceil($filtered_main_count / $perPage)); if ($main_pages > 1): ?>
<div class="card" id="unified-inventory-pagination" style="display:none;justify-content:center;gap:12px;padding:10px">
<?php if ($page > 1): ?><a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ["page" => $page - 1]))) ?>">Previous</a><?php endif; ?>
<span>Page <?= $page ?> / <?= $main_pages ?></span>
<?php if ($page < $main_pages): ?><a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ["page" => $page + 1]))) ?>">Next</a><?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>
</div>

<script>
const satelliteInventoryTable = document.getElementById('satelliteOnlyTable');
const satelliteColumnCollator = new Intl.Collator('en', {numeric: true, sensitivity: 'base'});
satelliteInventoryTable?.querySelectorAll('.satellite-sort-column').forEach(button => {
    button.addEventListener('click', () => {
        const header = button.closest('th');
        const column = header.cellIndex;
        const ascending = header.getAttribute('aria-sort') !== 'ascending';
        const body = satelliteInventoryTable.tBodies[0];
        const rows = Array.from(body.rows).filter(row => row.cells.length > column);
        rows.sort((left, right) => {
            const a = left.cells[column].textContent.trim();
            const b = right.cells[column].textContent.trim();
            const missing = value => /^(?:N\/[AD]|MISSING)?$/i.test(value);
            if (missing(a) !== missing(b)) return missing(a) ? 1 : -1;
            return (ascending ? 1 : -1) * satelliteColumnCollator.compare(a, b);
        });
        rows.forEach((row, index) => {
            row.cells[0].textContent = index + 1;
            body.appendChild(row);
        });
        satelliteInventoryTable.querySelectorAll('.satellite-sort-column').forEach(other => {
            other.closest('th').removeAttribute('aria-sort');
            other.querySelector('span').textContent = '↕';
        });
        header.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
        button.querySelector('span').textContent = ascending ? '↑' : '↓';
    });
});

let sortAsc = false;

function sortTabellaKernel() {
    // 1. Puntiamo alla tabella corretta
    const table = document.getElementById("mainInventoryTable");
    if (!table) {
        console.error("Tabella 'mainInventoryTable' non trovata!");
        return;
    }

    const tbody = table.querySelector("tbody");
    const rows = Array.from(tbody.querySelectorAll("tr"));
    const icon = document.getElementById("sortIcon");

    // 2. Trova l'indice della colonna "Kernel" (dinamico)
    const headers = Array.from(table.querySelectorAll("thead th"));
    const kernelColumnIndex = headers.findIndex(th => th.innerText.includes("Kernel"));

    if (kernelColumnIndex === -1) {
        alert("Error: Kernel column not found.");
        return;
    }

    // 3. Logica di ordinamento
    sortAsc = !sortAsc;
    icon.innerHTML = sortAsc ? "↑" : "↓";

    rows.sort((a, b) => {
        const cellA = a.cells[kernelColumnIndex] ? a.cells[kernelColumnIndex].innerText.trim() : "";
        const cellB = b.cells[kernelColumnIndex] ? b.cells[kernelColumnIndex].innerText.trim() : "";

        // Gestione record mancanti
        const isBadA = (cellA === "" || cellA.includes("MISSING") || cellA === "N/A");
        const isBadB = (cellB === "" || cellB.includes("MISSING") || cellB === "N/A");

        if (isBadA && !isBadB) return 1;
        if (!isBadA && isBadB) return -1;
        if (isBadA && isBadB) return 0;

        // Parsing versione numerica
        const parseVersion = (v) => v.replace(/[^0-9.]/g, '.').split('.').filter(x => x).map(Number);

        const vA = parseVersion(cellA);
        const vB = parseVersion(cellB);

        for (let i = 0; i < Math.max(vA.length, vB.length); i++) {
            const numA = vA[i] || 0;
            const numB = vB[i] || 0;
            if (numA !== numB) {
                return sortAsc ? numA - numB : numB - numA;
            }
        }
        return 0;
    });

    // 4. Aggiorna il DOM
    const fragment = document.createDocumentFragment();
    rows.forEach(row => fragment.appendChild(row));
    tbody.appendChild(fragment);
}


function applyInventoryColumnVisibility(checkbox) {
    const table = document.getElementById(checkbox.dataset.inventoryTable);
    if (!table) return;
    const column = Number(checkbox.dataset.inventoryColumn);
    for (const row of table.rows) {
        row.cells[column]?.classList.toggle('col-hidden', !checkbox.checked);
    }
}

// --- GESTIONE HOST ESCLUSI ---
// Di default gli host esclusi sono nascosti al caricamento pagina
let excludedVisible = false;

function toggleExcludedRows(btn) {
    excludedVisible = !excludedVisible;

    const eye    = document.getElementById('excluded-eye');
    const label  = document.getElementById('excluded-label');

    // Nascondi/mostra in entrambe le tabelle
    document.querySelectorAll('tr.excluded-row').forEach(row => {
        row.style.display = excludedVisible ? '' : 'none';
    });

    if (excludedVisible) {
        eye.textContent   = '👁️';
        label.textContent = 'Excluded hosts visible';
        btn.style.borderColor  = 'rgba(46,204,113,0.35)';
        btn.style.background   = 'rgba(46,204,113,0.07)';
        btn.style.color        = '#2ecc71';
        document.getElementById('excluded-count').style.background   = 'rgba(46,204,113,0.15)';
        document.getElementById('excluded-count').style.borderColor  = 'rgba(46,204,113,0.3)';
    } else {
        eye.textContent   = '🚫';
        label.textContent = 'Excluded hosts hidden';
        btn.style.borderColor  = 'rgba(231,76,60,0.35)';
        btn.style.background   = 'rgba(231,76,60,0.07)';
        btn.style.color        = '#e74c3c';
        document.getElementById('excluded-count').style.background   = 'rgba(231,76,60,0.15)';
        document.getElementById('excluded-count').style.borderColor  = 'rgba(231,76,60,0.3)';
    }
}

// Quando un host viene escluso via bottone, aggiorna il badge contatore
function updateExcludedCount(delta) {
    const badge = document.getElementById('excluded-count');
    if (badge) {
        const current = parseInt(badge.textContent.trim()) || 0;
        badge.textContent = Math.max(0, current + delta);
    }
}

function toggleInventorySection(button, contentId, arrowId, paginationId = '') {
    const content = document.getElementById(contentId);
    const pagination = paginationId ? document.getElementById(paginationId) : null;
    const arrow = document.getElementById(arrowId);
    const opening = content.hidden;
    content.hidden = !opening;
    button.setAttribute('aria-expanded', opening ? 'true' : 'false');
    arrow.textContent = opening ? '▾' : '▸';
    if (pagination) pagination.style.display = opening ? 'flex' : 'none';
}

document.addEventListener("DOMContentLoaded", function() {
    // Nascondi subito tutti gli host esclusi
    document.querySelectorAll('tr.excluded-row').forEach(row => {
        row.style.display = 'none';
    });

    document.querySelectorAll('[data-inventory-column]').forEach(checkbox => {
        applyInventoryColumnVisibility(checkbox);
        checkbox.addEventListener('change', () => applyInventoryColumnVisibility(checkbox));
    });
});


</script>


<script>
function saveNote(hostname, value, type, safeId) {
    const statusEl = document.getElementById('status-' + safeId);
    const cellTd = document.getElementById('note-td-' + safeId);

    const formData = new FormData();
    formData.append('hostname', hostname);
    formData.append('value', value);
    formData.append('type', type);

    fetch('save_note.php', {
        method: 'POST',
        headers: { 'X-CSRF-Token': window.CSRF_TOKEN },
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        if(data.success) {
            if (statusEl) {
                statusEl.style.display = 'block';
                setTimeout(() => { statusEl.style.display = 'none'; }, 2000);
            }

            if (cellTd) {
                const dateInput = cellTd.querySelector('input[type="date"]');
                const textArea = cellTd.querySelector('textarea');

                // Controlla se i campi contengono testo reale
                const hasDate = dateInput && dateInput.value.trim() !== "";
                const hasText = textArea && textArea.value.trim() !== "";

                if (hasDate || hasText) {
                    cellTd.classList.add('note-populated');
                } else {
                    cellTd.classList.remove('note-populated');
                }
            }
        }
    })
    .catch(error => console.error('Error saving note:', error));
}
</script>

<script>
// ============================================================
// INFRASTRUCTURE CARD — edit inline Location e Last check-in
// ============================================================
function infraEditStart(field, id) {
    document.getElementById(field + '-view-' + id).style.display = 'none';
    const editSpan = document.getElementById(field + '-edit-' + id);
    editSpan.style.display = 'inline-flex';
    document.getElementById(field + '-input-' + id).focus();
}

function infraCancel(field, id) {
    document.getElementById(field + '-edit-' + id).style.display = 'none';
    document.getElementById(field + '-view-' + id).style.display = '';
}

async function infraSave(field, id, hostname) {
    const input = document.getElementById(field + '-input-' + id);
    const value = input.value.trim();

    try {
        const res  = await fetch('action_infra.php', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN },
            body:    JSON.stringify({ hostname, field, value })
        });
        const data = await res.json();

        if (!data.success) {
            alert('Error: ' + data.error);
            return;
        }

        if (field === 'hostname') {
            window.location.reload();
            return;
        }

        // Aggiorna la view
        const viewSpan = document.getElementById(field + '-view-' + id);
        if (field === 'loc') {
            viewSpan.textContent = '📍 ' + (value || 'N/A');
        } else {
            viewSpan.textContent = '🕐 ' + (value || 'N/A');
        }
        infraCancel(field, id);

    } catch (e) {
        alert('Network error saving infrastructure data');
    }
}

function toggleExclude(hostname, buttonElement) {
    if (!confirm('Change exclusion status for: ' + hostname + '?')) return;

    fetch('toggle_decommission.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN },
        body: JSON.stringify({ hostname: hostname })
    })
    .then(response => {
        if (!response.ok) throw new Error('Network error');
        return response.json();
    })
    .then(data => {
        if (data.success) {
            const row = buttonElement.closest('tr');
            const isNowExcluded = (data.new_status === 'excluded');

            // Aggiorna classe CSS della riga
            if (row) {
                if (isNowExcluded) {
                    row.classList.add('excluded-row');
                    row.classList.remove('missing');
                    // Nascondi subito se la modalità è "nascosti"
                    if (!excludedVisible) row.style.display = 'none';
                    updateExcludedCount(+1);
                } else {
                    row.classList.remove('excluded-row');
                    row.style.display = '';
                    updateExcludedCount(-1);
                }
            }

            // Aggiorna testo e stile del bottone
            if (isNowExcluded) {
                buttonElement.innerHTML = '↩ Re-include';
                buttonElement.style.borderColor = 'rgba(46,204,113,0.4)';
                buttonElement.style.background   = 'rgba(46,204,113,0.1)';
                buttonElement.style.color        = '#2ecc71';
                buttonElement.title = 'Re-include this host in all counts';
            } else {
                buttonElement.innerHTML = '⊘ Exclude';
                buttonElement.style.borderColor = 'rgba(231,76,60,0.4)';
                buttonElement.style.background   = 'rgba(231,76,60,0.08)';
                buttonElement.style.color        = '#e74c3c';
                buttonElement.title = 'Exclude this host from all counts';
            }
        } else {
            alert('Error: ' + (data.error || 'Unknown error'));
        }
    })
    .catch(error => {
        console.error('Error:', error);
        alert('Communication error with toggle_decommission.php');
    });
}

</script>

</body>
</html>

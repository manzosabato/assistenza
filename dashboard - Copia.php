<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';

// --- CSRF ---
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function verifica_csrf($token) {
    return hash_equals($_SESSION['csrf_token'] ?? '', $token ?? '');
}

// --- GESTIONE BACKUP SICURA ---
function get_pdo_backup_sicuro($pdo_base, $param_db) {
    if (empty($param_db)) return $pdo_base;
    // solo file dentro __DIR__/Backup o __DIR__ con estensione .db
    $baseDir = realpath(__DIR__);
    $backupDir = realpath(__DIR__ . '/Backup');
    $requested = __DIR__ . '/' . $param_db;
    $real = realpath($requested);
    if (!$real) return $pdo_base;
    if (!str_ends_with($real, '.db')) return $pdo_base;
    $insideBase = str_starts_with($real, $baseDir);
    $insideBackup = $backupDir && str_starts_with($real, $backupDir);
    if (!($insideBase || $insideBackup)) return $pdo_base;
    try {
        $pdo2 = new PDO("sqlite:" . $real);
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo2->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo2->exec("PRAGMA foreign_keys = ON;");
        $_SESSION['db_in_uso'] = $real;
        return $pdo2;
    } catch (Exception $e) {
        return $pdo_base;
    }
}
$db_param = $_GET['db'] ?? null;
if ($db_param) {
    $pdo = get_pdo_backup_sicuro($pdo, $db_param);
} elseif (!empty($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) {
    $pdo = get_pdo_backup_sicuro($pdo, str_replace(__DIR__ . '/', '', $_SESSION['db_in_uso']));
}
$pdo->exec("PRAGMA foreign_keys = ON;");

$prefill_data    = $_GET['data_nuovo'] ?? date('Y-m-d\TH:i');
$prefill_cliente = $_GET['cliente_id'] ?? '';
$prefill_note    = $_GET['note'] ?? '';

// --- LOGICA POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifica_csrf($_POST['csrf_token'] ?? '')) {
        die("Token CSRF non valido");
    }
    $da_fatturare     = isset($_POST['da_fatturare']) ? 1 : 0;
    $ore_da_fatturare = isset($_POST['ore_da_fatturare']) ? floatval($_POST['ore_da_fatturare']) : 0.0;
    $costo            = isset($_POST['costo']) ? floatval($_POST['costo']) : 0.0; 
    $data_intervento  = $_POST['data_intervento'] ?? date('Y-m-d H:i:s');
    $azione           = $_POST['azione'] ?? '';
    $accettatore      = trim($_POST['accettatore'] ?? '');
    $accettatore = $accettatore !== '' ? $accettatore : null;
    $stato            = intval($_POST['stato'] ?? 0);

    if ($stato === 1) {
        $data_chiusura = !empty($_POST['data_chiusura']) ? $_POST['data_chiusura'] : date('Y-m-d H:i:s');
    } else {
        $data_chiusura = null;
    }

    // Upload sicuro
    $uploadPath = null;
    $dir = __DIR__ . '/uploads/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    // .htaccess per bloccare esecuzione php
    $htaccess = $dir . '.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "php_flag engine off\n<FilesMatch \"\\.php.*$\">\nDeny from all\n</FilesMatch>\n");
    }

    $allowedExt = ['jpg','jpeg','png','gif','pdf','webp'];
    $allowedMime = ['image/jpeg','image/png','image/gif','application/pdf','image/webp'];

    $fileTarget = null;
    if (isset($_FILES['allegato']) && $_FILES['allegato']['error'] === UPLOAD_ERR_OK) {
        $fileTarget = $_FILES['allegato'];
    } elseif (isset($_FILES['scansione']) && $_FILES['scansione']['error'] === UPLOAD_ERR_OK) {
        $fileTarget = $_FILES['scansione'];
    }

    if ($fileTarget) {
        $ext = strtolower(pathinfo($fileTarget['name'], PATHINFO_EXTENSION));
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $fileTarget['tmp_name']);
        finfo_close($finfo);
        if (in_array($ext, $allowedExt) && in_array($mime, $allowedMime)) {
            $uploadPath = 'uploads/doc_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            move_uploaded_file($fileTarget['tmp_name'], __DIR__ . '/' . $uploadPath);
        }
    } elseif (!empty($_POST['scansione_base64'])) {
        $base64_string = $_POST['scansione_base64'];
        $parts = explode(',', $base64_string);
        if (count($parts) == 2 && str_starts_with($parts[0], 'data:image')) {
            $data = base64_decode($parts[1], true);
            if ($data !== false && strlen($data) < 10*1024*1024) { // max 10MB
                $uploadPath = 'uploads/doc_scanpc_' . time() . '_' . bin2hex(random_bytes(6)) . '.jpg';
                file_put_contents(__DIR__ . '/' . $uploadPath, $data);
            }
        }
    }

    $cliente_id = intval($_POST['cliente_id'] ?? 0);
    if ($cliente_id <= 0) {
        // evita inserimenti senza cliente
        header("Location: dashboard.php?err=cliente");
        exit;
    }

    if ($azione === 'modifica') {
        $id = intval($_POST['id_intervento']);
        // Costruisci UPDATE compatibile con DB vecchi e nuovi
        $hasUpdatedAt = false;
        try {
            $cols = $pdo->query("PRAGMA table_info(interventi)")->fetchAll(PDO::FETCH_ASSOC);
            $colNames = array_column($cols, 'name');
            $hasUpdatedAt = in_array('updated_at', $colNames);
        } catch(Exception $e) {}
        if ($hasUpdatedAt) {
            $sql = "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?, updated_at=CURRENT_TIMESTAMP";
        } else {
            $sql = "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?";
        }
        $params = [$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, trim($_POST['note']), $da_fatturare, $ore_da_fatturare, $data_intervento, $costo, $data_chiusura];
        if ($uploadPath) { $sql .= ", allegato_path=?"; $params[] = $uploadPath; }
        $sql .= " WHERE id=?"; $params[] = $id;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        // Senior: gestione asset collegati - variazione/aggiunta/cancellazione
        $asset_ids_mod = $_POST['asset_ids'] ?? [];
        $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id]);
        if (!empty($asset_ids_mod) && is_array($asset_ids_mod)) {
            $stmt_link = $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)");
            foreach ($asset_ids_mod as $aid) {
                $aid = intval($aid);
                if ($aid > 0) $stmt_link->execute([$id, $aid]);
            }
        }
    } elseif ($azione === 'elimina') {
        $id_del = intval($_POST['id_intervento']);
        $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id_del]);
        $pdo->prepare("DELETE FROM interventi WHERE id=?")->execute([$id_del]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore_da_fatturare, data_intervento, data_chiusura, costo, allegato_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, trim($_POST['note']), $da_fatturare, $ore_da_fatturare, $data_intervento, $data_chiusura, $costo, $uploadPath]);
        $new_id = $pdo->lastInsertId();
        $asset_ids = $_POST['asset_ids'] ?? [];
        if (!empty($asset_ids) && is_array($asset_ids)) {
            $stmt_link = $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)");
            foreach ($asset_ids as $aid) {
                $aid = intval($aid);
                if ($aid > 0) $stmt_link->execute([$new_id, $aid]);
            }
        }
    }
    
    // Redirect pulito senza REQUEST_URI (evita duplicazione query)
    $qs = $_GET;
    unset($qs['data_nuovo'], $qs['cliente_id'], $qs['note']);
    $redirect = 'dashboard.php' . (!empty($qs) ? '?' . http_build_query($qs) : '');
    header("Location: " . $redirect);
    exit; 
}

// RECUPERO DATI E FILTRI
$clienti  = $pdo->query("SELECT id, codice, ragione_sociale, email FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();
$tecnici  = $pdo->query("SELECT * FROM tecnici ORDER BY nome ASC")->fetchAll();
$servizi  = $pdo->query("SELECT * FROM servizi ORDER BY nome_servizio ASC")->fetchAll();
$tipi     = $pdo->query("SELECT * FROM tipi_intervento ORDER BY tipo ASC")->fetchAll();
$asset_all = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id ORDER BY c.ragione_sociale ASC, a.descrizione ASC")->fetchAll();
$interventi_asset_raw = [];
try {
    $interventi_asset_raw = $pdo->query("SELECT ia.intervento_id, ia.asset_id, a.descrizione, a.codice FROM interventi_asset ia LEFT JOIN asset a ON ia.asset_id = a.id")->fetchAll();
} catch(Exception $e) {}
$map_intervento_asset = [];
foreach ($interventi_asset_raw as $r) {
    $map_intervento_asset[$r['intervento_id']][] = $r['asset_id'];
}


$filtro_stato    = $_GET['filtro_stato'] ?? 'attivi';
$filtro_tecnico  = $_GET['filtro_tecnico'] ?? 'tutti';
$filtro_fattura  = $_GET['filtro_fattura'] ?? 'tutti';

$param_db = isset($_GET['db']) ? '&db=' . urlencode($_GET['db']) : '';

$where_parts = []; $params = [];

if ($filtro_stato === 'attivi') { $where_parts[] = "(i.risolto = 0 OR i.risolto = 2)"; }
elseif ($filtro_stato === 'aperti') { $where_parts[] = "i.risolto = 0"; }
elseif ($filtro_stato === 'sospesi') { $where_parts[] = "i.risolto = 2"; }
elseif ($filtro_stato === 'risolti') { $where_parts[] = "i.risolto = 1"; }
elseif ($filtro_stato === 'annullati') { $where_parts[] = "i.risolto = 3"; }
elseif ($filtro_stato === 'rimandati') { $where_parts[] = "i.risolto = 4"; }
elseif ($filtro_stato === 'fatturati') { $where_parts[] = "i.risolto = 5"; }

if ($filtro_tecnico !== 'tutti') { $where_parts[] = "i.tecnico_id = ?"; $params[] = intval($filtro_tecnico); }

if ($filtro_fattura === 'si') { $where_parts[] = "i.da_fatturare = 1"; }
elseif ($filtro_fattura === 'no') { $where_parts[] = "i.da_fatturare = 0"; }

$where_clause = !empty($where_parts) ? "WHERE " . implode(" AND ", $where_parts) : "";
// Paginazione configurabile - permette più di 200 righe
$limit_param = $_GET['limit'] ?? '200';
if ($limit_param === 'tutti' || $limit_param === 'all') {
    $limit = 5000; // limite massimo di sicurezza
    $limit_sql = "";
    $limit_label = "tutte";
} else {
    $limit = intval($limit_param);
    if ($limit < 50) $limit = 50;
    if ($limit > 5000) $limit = 5000;
    $limit_sql = " LIMIT $limit";
    $limit_label = $limit;
}
$interventi = $pdo->prepare("SELECT i.*, c.ragione_sociale AS cliente, t.nome AS tecnico, s.nome_servizio AS servizio, ti.tipo,
    (SELECT GROUP_CONCAT(a.descrizione || ' [' || COALESCE(a.codice,'') || ']', ', ') FROM interventi_asset ia JOIN asset a ON ia.asset_id = a.id WHERE ia.intervento_id = i.id) as asset_list,
    (SELECT GROUP_CONCAT(ia.asset_id) FROM interventi_asset ia WHERE ia.intervento_id = i.id) as asset_ids_csv
    FROM interventi i LEFT JOIN clienti c ON i.cliente_id = c.id LEFT JOIN tecnici t ON i.tecnico_id = t.id LEFT JOIN servizi s ON i.servizio_id = s.id LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id $where_clause ORDER BY i.data_intervento DESC$limit_sql");
$interventi->execute($params);
$interventi = $interventi->fetchAll();

function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function esc_attr($s){ return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Assistenza</title>
    <script src="https://cdn.asprise.com/scannerjs/scanner.js"></script>
        <style>
        body { margin: 0; padding: 10px; font-family: Arial, sans-serif; background: #f4f6f9; color: #333; min-height: 100vh; box-sizing: border-box; display: flex; flex-direction: column; gap: 6px; }
        .modal { display: none; position: fixed; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); align-items: center; justify-content: center; padding: 10px; overflow-y: auto; box-sizing: border-box; }
        #finestraModifica { z-index: 10012 !important; }
        #modalAsset { z-index: 10014 !important; }
        #modalScadenze { z-index: 10015 !important; }
        #modalManuale { z-index: 10016 !important; }
        .modal-content { background-color: #fff; padding: 15px; border-radius: 8px; width: 95%; max-width: 550px; max-height: 90vh; box-sizing: border-box; position: relative; margin: auto; display: flex; flex-direction: column; }
        #modalAsset .modal-content, #modalScadenze .modal-content { max-width: 1000px; width: 95%; }
        #form_modal { display: flex; flex-direction: column; flex-grow: 1; overflow: hidden; }
        .modal-scrollable { overflow-y: auto; overflow-x: hidden; padding-bottom: 15px; flex-grow: 1; min-height: 150px; max-height: calc(90vh - 120px); }
        .btn-nuovo-mobile { display: block; background-color: #007bff; color: white; padding: 12px; border: none; border-radius: 4px; font-size: 14px; font-weight: bold; cursor: pointer; text-align: center; width: 100%; box-sizing: border-box; text-transform: uppercase; }
        .btn-nuovo-mobile:hover { background-color: #0056b3; }
        .close-nuovo { float: right; font-size: 28px; font-weight: bold; cursor: pointer; color: #aaa; line-height: 20px; }
        .close-nuovo:hover { color: #000; }

        /* SENIOR FIX MODALE */
        .modal-nuovo-overlay{
            position:fixed; inset:0; z-index:10002;
            background:rgba(15,23,42,0.65); backdrop-filter:blur(6px);
            display:none; overflow-y:auto; padding:20px;
            align-items:flex-start; justify-content:center;
            box-sizing:border-box;
        }
        .modal-nuovo-overlay.show{ display:flex !important; }
        .modal-nuovo-content{
            background:#eaf6ff; width:98%; max-width:1200px;
            border-radius:16px; border:1.5px solid #7dd3fc;
            box-shadow:0 20px 50px rgba(0,0,0,0.3);
            margin:10px auto; max-height:96vh; overflow:hidden;
            display:flex; flex-direction:column;
        }
        .modal-nuovo-inner{
            background:#f8fcff; padding:18px;
            overflow-y:auto; overflow-x:hidden;
            flex:1 1 auto; 
            -webkit-overflow-scrolling:touch;
            overscroll-behavior:contain;
            max-height:calc(96vh - 40px);
        }
        .modal-nuovo-inner h2{ border-bottom:2px solid #bae6fd; padding-bottom:8px; margin:0 0 15px 0; }
        body.modal-open{ overflow:hidden !important; }
        .container-superiore{ display:none; }
        .container-superiore.attivo{
            display:block !important; position:static !important;
            width:100% !important; height:auto !important;
            background:transparent !important; padding:0 !important;
            overflow:visible !important; z-index:auto !important;
        }

        .form-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
        .form-group { display: flex; flex-direction: column; }
        label { font-weight: bold; margin-bottom: 4px; font-size: 13px; }
        input, select, textarea { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 14px; background: #fff; box-sizing: border-box; width: 100%; }
        input[type="checkbox"] { transform: scale(1.2); width: auto; cursor: pointer; }
        input[type="number"] { width: 80px; text-align: center; }
        h2 { margin: 0 0 15px 0; font-size: 18px; color: #0056b3; }
        h3 { margin: 0 0 10px 0; font-size: 15px; }
        button { background-color: #28a745; color: white; padding: 12px 20px; border: none; border-radius: 4px; cursor: pointer; font-size: 14px; font-weight: bold; width: 100%; }
        button:hover { background-color: #218838; }
        .btn-chiudi-mobile { display: block; background-color: #6c757d; }
        .btn-chiudi-desktop { display: none; background-color: #6c757d; }
        .btn-scanner { display: inline-block; background-color: #6f42c1; font-size: 10px; padding: 4px 8px; margin-top: 4px; border-radius: 3px; border: none; color: white; cursor: pointer; font-weight: bold; width:auto; }
        .btn-scanner:hover { background-color: #59339d; }
        .filtri-box { display: none; margin-bottom: 15px; padding: 10px; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 6px; }
        .filtri-box.mostra { display: block; }
        .btn-toggle-filtri { background: #6c757d; color: white; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer; font-size: 13px; width: max-content; }
        .filtri-riga { display: flex; flex-direction: column; gap: 10px; }
        .filtro-gruppo { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 13px; width: 100%; }
        .btn-filtro { padding: 6px 10px; text-decoration: none; color: #495057; background: #fff; border: 1px solid #ced4da; border-radius: 4px; font-size: 11px; font-weight: bold; cursor: pointer; }
        .btn-filtro.active { background: #007bff; color: white; border-color: #007bff; }
        .sezione-storico { display: flex; flex-direction: column; flex-grow: 1; flex: 1 1 auto; min-height: 0; height: auto; overflow: hidden; background: rgba(255, 255, 255, 0.95); padding: 12px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        .tabella-scroll-container { overflow-x: auto; overflow-y: auto; flex-grow: 1; flex: 1 1 auto; min-height: 500px; height: calc(100vh - 210px); border: 1px solid #dee2e6; border-radius: 4px; }
        table { width: 100%; border-collapse: collapse; min-width: 950px; }
        th, td { border: 1px solid #dee2e6; padding: 10px; text-align: left; font-size: 13px; }
        th { background: linear-gradient(to right, #007bff, #4da3ff); color: white; position: sticky; top: 0; z-index: 10; }
        tr:nth-child(even) { background-color: #f8f9fa; }
        .close-modal { position: absolute; top: 10px; right: 15px; font-size: 24px; cursor: pointer; color: #aaa; z-index: 100; }
        .modal-actions { display: flex; gap: 8px; padding-top: 15px; border-top: 1px solid #eee; position: sticky; bottom: 0; background: #fff; flex-wrap: wrap; }
        .modal-actions button { flex: 1 1 auto; min-width: 90px; }
        /* PULSANTI ASSET E SCADENZE - ingranditi di poco */
        .btn-asset { background: #17a2b8; padding: 3px 8px; font-size: 10px; cursor: pointer; color: white; border: none; border-radius: 3px; margin-top: 3px; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; font-weight:700; text-transform:uppercase; }
        .btn-scadenze { background: #ffc107; color: #000; padding: 3px 8px; font-size: 10px; cursor: pointer; border: none; border-radius: 3px; margin-top: 3px; font-weight: 700; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; text-transform:uppercase; }
        .scan-status { font-size: 11px; color: #28a745; display: none; font-weight: bold; margin-top: 5px; }
        .riga-cliccabile { cursor: pointer; }
        .riga-cliccabile:hover { background-color: #d1ecf1 !important; }
        #filtro_rapido { max-width: 250px; padding: 8px; border: 1px solid #ced4da; border-radius: 4px; font-size: 13px; margin-left: 10px; }

        /* DESKTOP - ALLINEA DATA E CLIENTE */
        @media (min-width: 768px) {
            body { padding: 15px; }
            .btn-nuovo-mobile { display: none; }
            .close-nuovo { display: block; }
            .mobile-sec-title { display:none !important; }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: repeat(12, 1fr);
                gap:12px;
                align-items:end;
            }
            /* RIGA 1: Data e Cliente allineati */
            #modalNuovoIntervento .fg-data { grid-column: 1 / 4; }
            #modalNuovoIntervento .fg-cliente { grid-column: 4 / 13; display:flex; flex-direction:column; justify-content:flex-end; }
            #modalNuovoIntervento .fg-cliente label { margin-bottom:4px; }
            #modalNuovoIntervento .fg-data input, #modalNuovoIntervento .fg-cliente input { height:42px; }

            /* RIGA 2: Accettatore a sinistra Tecnico */
            #modalNuovoIntervento .fg-accettatore { grid-column: 1 / 5; }
            #modalNuovoIntervento .fg-tecnico { grid-column: 5 / 9; }
            #modalNuovoIntervento .fg-servizio { grid-column: 9 / 13; }

            /* RIGA 3: Modalita + Stato + Ore + Costo + Fattura */
            #modalNuovoIntervento .fg-dettagli {
                grid-column: 1 / 13;
                background:#ffffff;
                border:1.5px solid #e2e8f0;
                border-radius:10px;
                padding:12px;
                display:flex;
                flex-direction:row;
                gap:12px;
                align-items:flex-end;
                flex-wrap:nowrap;
            }
            #modalNuovoIntervento .fg-dettagli .det-col { flex:1; display:flex; flex-direction:column; gap:4px; min-width:0; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-costo { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-fattura { flex:0 0 90px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px; height:42px; }

            #modalNuovoIntervento .fg-finale { grid-column: 1 / 13; }

            .btn-chiudi-mobile { display: none; }
            .btn-chiudi-desktop { display: block; }
            .modal-content { max-height: 95vh; padding: 20px; }
            .modal-scrollable { max-height: 80vh; }
        }

        /* MOBILE OTTIMIZZATA - scrollabile, compatta, senza descrizioni */
        .mobile-sec-title{ display:none !important; }

        /* Scrollbar custom per modale */
        .modal-nuovo-inner::-webkit-scrollbar{ width:6px; }
        .modal-nuovo-inner::-webkit-scrollbar-thumb{ background:#7dd3fc; border-radius:10px; }
        .modal-nuovo-inner::-webkit-scrollbar-track{ background:#f1f5f9; }

                @media (max-width: 767px){
            .btn-nuovo-mobile{ display:none !important; }
            .header-azioni{ flex-wrap:nowrap !important; padding:8px 10px !important; gap:8px !important; justify-content:space-between !important; overflow:hidden !important; box-sizing:border-box !important; }
            .header-azioni h2{ font-size:14px !important; flex:0 1 auto !important; margin-right:auto !important; }
            .header-azioni-btns{ flex-wrap:nowrap !important; gap:6px !important; flex:0 0 auto !important; margin-left:auto !important; justify-content:flex-end !important; max-width:100% !important; box-sizing:border-box !important; }
            .btn-header-nuovo, .btn-header-manuale{ font-size:11px !important; padding:6px 8px !important; min-width:60px !important; max-width:90px !important; }
            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }
            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }
            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }
            #modalAsset .modal-content, #modalScadenze .modal-content { 
                width:96% !important; 
                max-width:100% !important; 
                border-radius:12px !important;
                max-height:90dvh !important;
                margin:10px auto !important;
                display:flex !important;
                flex-direction:column !important;
                overflow:hidden !important;
            }
            #modalAsset .modal-scrollable, #modalScadenze .modal-scrollable{
                flex:1 1 auto !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                max-height:60dvh !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }
            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }
            #modalNuovoIntervento input, 
            #modalNuovoIntervento select, 
            #modalNuovoIntervento textarea{
                font-size:16px !important;
                min-height:44px !important;
            }
            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }
            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }
            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }
            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }
            #modalAsset .btn-inserisci-blu{ display:inline-flex !important; }
        }
        @media (max-width: 480px){
            .modal-nuovo-overlay{ padding:4px !important; }
            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }
            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }
            #modalNuovoIntervento .form-grid { gap:8px !important; }
        }
            /* FIX MOBILE SCROLL - solo mobile, non tocca desktop */
        @media (max-width: 767px){
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }
            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }
        }
    
                /* TOOLTIP NOTE INTEGRALE SU HOVER - SINISTRA CURSORE + CELESTE CHIARISSIMO SFUMATO DIAGONALE */
        .cell-note{ position:relative; cursor:help; }
        .cell-note:hover{ background:#e0f2fe !important; }
        #noteTooltip{
            position:fixed; display:none; 
            background: linear-gradient(135deg, #e0f7ff 0%, #f0fbff 25%, #e6f7ff 50%, #f8fdff 75%, #e0f7ff 100%);
            color:#0f172a; 
            padding:12px 14px; border-radius:10px; 
            max-width:420px; min-width:200px; max-height:350px; overflow-y:auto;
            white-space:pre-wrap; word-break:break-word; font-size:13px; line-height:1.5;
            z-index:99999; box-shadow:0 10px 30px rgba(14,165,233,0.18), 0 4px 12px rgba(0,0,0,0.08); 
            border:1.5px solid #bae6fd;
            pointer-events:none;
        }
        </style>

    

</head>
<body>

    <?php if (isset($_GET['db']) || (!empty($_SESSION['db_in_uso']) && $_SESSION['db_in_uso'] !== __DIR__ . '/assistenza.db')): ?>
        <div style="background-color: #fff3cd; color: #856404; padding: 10px 15px; border: 1px solid #ffeeba; border-radius: 4px; font-weight: bold; text-align: center; font-size: 13px;">
            ⚠️ MODALITÀ BACKUP ATTIVA: Stai consultando il file <u><?= esc(basename($_GET['db'] ?? $_SESSION['db_in_uso'])) ?></u>
        </div>
    <?php endif; ?>

    <button type="button" class="btn-nuovo-mobile" onclick="apriNuovoIntervento()">+ Nuovo Intervento</button>
    <datalist id="lista_clienti_search">
        <?php foreach ($clienti as $c): ?>
            <option value="<?= esc($c['ragione_sociale']) ?>" data-id="<?= $c['id'] ?>" data-codice="<?= esc($c['codice'] ?? '') ?>" data-email="<?= esc($c['email'] ?? '') ?>"></option>
        <?php endforeach; ?>
    </datalist>

    
    <!-- PULSANTE NUOVO INTERVENTO - MODALE - accorciato affiancato a destra -->
    <div class="header-azioni" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:nowrap; gap:12px; margin-bottom:12px; background:white; padding:10px 14px; border-radius:8px; box-shadow:0 2px 6px rgba(0,0,0,0.08); overflow:hidden; box-sizing:border-box;">
        <h2 style="margin:0; color:#0056b3; font-size:16px; white-space:nowrap; flex:0 0 auto; margin-right:auto;">Gestione Interventi</h2>
        <div class="header-azioni-btns" style="display:flex; gap:6px; align-items:center; flex-wrap:nowrap; margin-left:auto; flex:0 0 auto; max-width:100%; justify-content:flex-end; box-sizing:border-box;">
            <button type="button" onclick="apriNuovoIntervento()" class="btn-header-nuovo" style="background:linear-gradient(to right, #28a745, #20c997); color:white; border:none; padding:7px 10px; border-radius:6px; font-weight:bold; cursor:pointer; font-size:12px; box-shadow:0 2px 4px rgba(0,0,0,0.15); display:inline-flex; align-items:center; justify-content:center; gap:4px; min-width:90px; max-width:130px; white-space:nowrap; flex:0 0 auto;">
                ➕ Nuovo
            </button>
            <button type="button" onclick="apriManuale()" class="btn-header-manuale" style="background:#6f42c1; color:white; border:none; padding:7px 10px; border-radius:6px; font-size:12px; font-weight:bold; cursor:pointer; width:auto; display:inline-flex; align-items:center; justify-content:center; gap:4px; min-width:70px; white-space:nowrap; flex:0 0 auto;">📖 Manuale</button>
        </div>
    </div>

    <!-- MODALE NUOVO INTERVENTO - CONTIENE LA SEZIONE IMMISSIONE ESISTENTE SENZA MODIFICHE DI LAYOUT -->
    <div id="modalNuovoIntervento" class="modal-nuovo-overlay" onclick="if(event.target==this) chiudiNuovoIntervento()">
        <div class="modal-nuovo-content">
            <div class="container-superiore modal-nuovo-inner">

                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:15px;">
            <h2 style="margin:0;">Registra Intervento</h2>
            <div style="display:flex; align-items:center; gap:10px;">
                <span class="close-nuovo" onclick="chiudiNuovoIntervento()" style="margin-left:8px;">&times;</span>
            </div>
        </div>
     <form action="dashboard.php?<?= esc($_SERVER['QUERY_STRING']) ?>" method="POST" enctype="multipart/form-data" id="form_nuovo">
            <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="azione" value="inserimento">
            <input type="hidden" id="scansione_base64_nuovo" name="scansione_base64">
                        <div class="form-grid">
                <!-- RIGA 1: Data e Cliente allineati -->
                <div class="form-group fg-data"><label>Data</label><input type="datetime-local" name="data_intervento" value="<?= esc($prefill_data) ?>" required style="height:42px;"></div>
                <div class="form-group fg-cliente">
                    <label>Cliente</label>
                    <div style="position: relative; width: 100%;">
                        <input type="text" id="main_cliente_search" list="lista_clienti_search" placeholder="Cerca cliente..." autocomplete="off" oninput="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" onchange="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" required style="width: 100%; padding-right: 35px; box-sizing: border-box; height:42px;">
                        <button type="button" onclick="pulisciCliente('main_cliente_search', 'main_cliente')" title="Pulisci campo cliente" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #dc3545; cursor: pointer; font-weight: bold; font-size: 14px; padding: 0; width: auto;">✕</button>
                    </div>
                    <input type="hidden" name="cliente_id" id="main_cliente" value="<?= esc($prefill_cliente) ?>">
                    <div style="display: flex; gap: 4px; flex-wrap: wrap; margin-top: 4px;">
                        <button type="button" class="btn-scadenze" onclick="apriModalScadenze('main_cliente')">Scad</button>
                    </div>
                </div>

                <!-- RIGA 2: Accettatore + Tecnico + Servizio -->
                <div class="form-group fg-accettatore"><label>Accettatore</label><select name="accettatore"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group fg-tecnico"><label>Tecnico</label><select name="tecnico_id" required><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group fg-servizio">
                    <label>Servizio</label>
                    <select name="servizio_id" required>
                        <option value="">-- Seleziona --</option>
                        <?php 
                        $servizio_predefinito = $_GET['id'] ?? 1; 
                        foreach ($servizi as $s): 
                            $selected = ($s['id'] == $servizio_predefinito) ? 'selected' : '';
                        ?>
                            <option value="<?= $s['id'] ?>" <?= $selected ?>>
                                <?= esc($s['nome_servizio']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- RIGA 3: Modalita + Stato + Ore + Costo + Fattura -->
                <div class="form-group fg-dettagli">
                    <div class="det-col">
                        <label>Modalità</label>
                        <select name="tipo_id" required>
                            <option value="">-- Seleziona --</option>
                            <?php 
                            $tipo_predefinito = $_GET['tipo_id'] ?? 1;
                            foreach ($tipi as $tipo): 
                                $selected = ($tipo['id'] == $tipo_predefinito) ? 'selected' : '';
                            ?>
                                <option value="<?= $tipo['id'] ?>" <?= $selected ?>>
                                    <?= esc($tipo['tipo']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="det-col">
                        <label>Stato</label>
                        <select name="stato" required>
                            <option value="0">Aperto</option>
                            <option value="2">Sospeso</option>
                            <option value="1">Risolto</option>
                            <option value="3">Annullato</option>
                            <option value="4">Rimandato</option>
                            <option value="5">Fatturato</option>
                        </select>
                    </div>
                    <div class="det-col det-col-ore">
                        <label style="font-size:12px;">Ore:</label>
                        <div style="display:flex; align-items:center; gap:6px;">
                            <input type="number" id="main_ore" name="ore_da_fatturare" value="0.25" min="0" step="0.25" required oninput="aggiornaDisplayMinuti('main_ore','display_minuti_main')" onchange="aggiornaDisplayMinuti('main_ore','display_minuti_main')" style="width:70px;">
                            <span id="display_minuti_main" style="font-size:10px; color:#0056b3; font-weight:bold; background:#eef4ff; padding:2px 6px; border-radius:10px; white-space:nowrap;">15 min</span>
                        </div>
                    </div>
                    <div class="det-col det-col-costo">
                        <label style="font-size:12px;">Costo €</label>
                        <input type="number" name="costo" value="0.00" min="0" step="0.01" required style="width:80px;">
                    </div>
                    <div class="det-col det-col-fattura">
                        <input type="checkbox" id="da_fatturare" name="da_fatturare" value="1" style="width:auto;">
                        <label for="da_fatturare" style="margin:0; cursor:pointer; font-weight:bold; font-size:12px;">Fattura</label>
                    </div>
               </div>
                <!-- SENIOR: Asset gestione sia in inserimento che modifica - NO creazione nuovo asset da modale modifica -->
                <div class="form-group fg-asset" style="grid-column: 1 / 13; margin-top:6px; border:1.5px solid #06b6d4; border-radius:8px; padding:10px; background:#f8feff;">
                    <label style="font-size:12px; font-weight:bold; color:#0e7490; display:flex; align-items:center; justify-content:space-between;">
                        <span>🔧 Asset Collegati all'Intervento</span>
                        <small style="font-weight:normal; color:#64748b; font-size:10px;">seleziona uno o più</small>
                    </label>
                    <div id="asset_selector_main" style="max-height:160px; overflow-y:auto; display:grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:6px; margin-top:8px; padding:4px; border:1px dashed #bae6fd; border-radius:6px; background:white;">
                        <small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small>
                    </div>
                    <div style="margin-top:6px; font-size:10px; color:#64748b;">
                        <span id="asset_count_main" style="font-weight:bold; color:#0e7490;">0 asset selezionati</span>
                    </div>
                </div>
                <!-- BOX FINALE: Allegato + Scanner + Note + Annulla + Salva -->
                <div class="form-group fg-finale final-box-nuovo" style="grid-column: 1 / -1; display:flex; flex-direction:column; gap:12px; background:#ffffff; border:2px solid #007bff; border-radius:10px; padding:12px;">
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">
                        <div style="flex:1 1 200px; display:flex; flex-direction:column; gap:4px;">
                            <label style="font-size:11px; font-weight:bold; color:#0056b3; margin:0;">Allegato</label>
                            <input type="file" name="allegato" id="file_allegato_main" accept="image/*,.pdf" style="width:100%; font-size:13px; padding:8px; border:1.5px solid #007bff; border-radius:6px; background:white; height:44px;">
                        </div>
                        <div style="flex:0 0 140px; display:flex; flex-direction:column; gap:4px;">
                            <label style="font-size:11px; font-weight:bold; color:#6f42c1; margin:0;">Scanner</label>
                            <button type="button" class="btn-scanner" onclick="avviaScansionePC('scansione_base64_nuovo', 'status_scan_nuovo')" style="width:100%; font-size:12px; padding:10px 12px; background:#6f42c1; height:44px; border-radius:6px; font-weight:bold; color:white; border:none; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:4px;">Scanner</button>
                            <span id="status_scan_nuovo" class="scan-status" style="font-size:10px; color:#28a745; font-weight:bold;">✓</span>
                        </div>
                    </div>
                    <div style="display:flex; flex-direction:column; gap:4px;">
                        <label style="font-size:11px; font-weight:bold; color:#495057; margin:0;">Note</label>
                        <textarea id="main_note" name="note" rows="4" placeholder="Scrivi note intervento..." style="width:100%; height:90px; min-height:90px; resize:none; font-size:14px; padding:10px; line-height:18px; border:1.5px solid #22c55e; border-radius:6px; background:#f0fdf4;"><?= esc($prefill_note) ?></textarea>
                    </div>
                    <div style="display:flex; flex-direction:column; gap:8px; margin-top:4px;">
                        <div style="display:flex; gap:8px; width:100%;">
                            <button type="button" onclick="chiudiNuovoIntervento()" style="flex:1; height:44px; font-size:14px; background:#6c757d; color:white; border:none; border-radius:8px; font-weight:bold; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px;">✕ Annulla</button>
                            <button type="submit" style="flex:1; height:44px; font-size:14px; background:#28a745; color:white; border:none; border-radius:8px; font-weight:bold; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px; box-shadow:0 2px 6px rgba(34,197,94,0.3);">✓ Salva Intervento</button>
                        </div>
                        <div style="display:flex; gap:8px; width:100%;">
                            <button type="button" onclick="alert('Salva prima l\'intervento per stampare')" style="flex:1; height:40px; font-size:13px; background:#17a2b8; color:white; border:none; border-radius:8px; font-weight:bold; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px; opacity:0.75;">🖨️ Stampa</button>
                            <button type="button" onclick="alert('Salva prima l\'intervento per inviare mail')" style="flex:1; height:40px; font-size:13px; background:#28a745; color:white; border:none; border-radius:8px; font-weight:bold; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:6px; opacity:0.75;">✉️ Invia Mail</button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
            </div><!-- /container-superiore modal-nuovo-inner -->
        </div><!-- /modal-nuovo-content -->
    </div><!-- /modalNuovoIntervento -->

    <div id="modalScadenze" class="modal" onclick="if(event.target==this) chiudiModalScadenze()">
        <div class="modal-content">
            <span class="close-modal" onclick="chiudiModalScadenze()">&times;</span>
            <h3>Scadenze Cliente</h3>
            <div id="listaScadenze" class="modal-scrollable"></div>
            <button type="button" class="btn-chiudi-mobile" style="margin-top:10px;" onclick="chiudiModalScadenze()">Chiudi</button>
        </div>
    </div>
         
    <div id="modalManuale" class="modal" style="z-index:10003;" onclick="if(event.target==this) chiudiManuale()">
        <div class="modal-content" style="max-width:1100px; width:96%; height:90vh; display:flex; flex-direction:column; padding:0; overflow:hidden;">
            <div style="display:flex; justify-content:space-between; align-items:center; padding:12px 18px; border-bottom:1px solid #dee2e6; background:#f8f9fa; border-radius:8px 8px 0 0;">
                <h3 style="margin:0; color:#0056b3;">📖 Manuale</h3>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <button type="button" onclick="stampaManualePDF()" style="background:#17a2b8; color:white; border:none; padding:6px 12px; border-radius:4px; font-weight:bold; cursor:pointer; width:auto; font-size:12px;">🖨️ Stampa PDF</button>
                    <button type="button" onclick="chiudiManuale()" style="background:#dc3545; color:white; border:none; padding:6px 12px; border-radius:4px; font-weight:bold; cursor:pointer; width:auto;">✕ Chiudi</button>
                </div>
            </div>
            <div style="flex:1; overflow:hidden; background:white;">
                <iframe id="iframeManuale" src="" style="width:100%; height:100%; border:none;"></iframe>
            </div>
        </div>
    </div>
         
    <div class="sezione-storico">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:8px;">
            <h3 style="margin:0;">Storico (<?= $limit_label === 'tutte' ? 'tutte' : 'ultimi ' . $limit ?>)</h3>
            <div style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                <span style="font-size:12px; color:#6c757d;">Righe:</span>
                <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 200])) ?>" class="btn-filtro <?= $limit == 200 ? 'active' : '' ?>" style="padding:4px 8px; font-size:11px;">200</a>
                <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 500])) ?>" class="btn-filtro <?= $limit == 500 ? 'active' : '' ?>" style="padding:4px 8px; font-size:11px;">500</a>
                <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 1000])) ?>" class="btn-filtro <?= $limit == 1000 ? 'active' : '' ?>" style="padding:4px 8px; font-size:11px;">1000</a>
                <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 'tutti'])) ?>" class="btn-filtro <?= $limit_label === 'tutte' ? 'active' : '' ?>" style="padding:4px 8px; font-size:11px;">Tutte</a>
            </div>
        </div>
        <div style="display: flex; gap: 10px; margin-bottom: 10px; flex-wrap: wrap; align-items: center;">
            <button type="button" class="btn-toggle-filtri" onclick="toggleFiltri()" style="margin-bottom: 0;">⚙️ Filtri</button>
            <a href="calendario.php?m=<?= date('m') ?>&y=<?= date('Y') ?><?= $param_db ?>" class="btn-toggle-filtri" style="background: #17a2b8; text-decoration: none; margin-bottom: 0; display: inline-flex; align-items: center; justify-content: center;">📅 Calendario</a>
            
        </div>
         
        <div id="filtri_box" class="filtri-box">
            <div class="filtri-riga">
                <div class="filtro-gruppo" style="gap: 8px;">
                    <strong>Stato:</strong>
                    <a href="dashboard.php?filtro_stato=attivi&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'attivi' ? 'active' : '' ?>">In Corso</a>
                    <a href="dashboard.php?filtro_stato=aperti&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'aperti' ? 'active' : '' ?>">Aperti</a>
                    <a href="dashboard.php?filtro_stato=sospesi&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'sospesi' ? 'active' : '' ?>">Sospesi</a>
                    <a href="dashboard.php?filtro_stato=risolti&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'risolti' ? 'active' : '' ?>">Risolti</a>
                    <a href="dashboard.php?filtro_stato=annullati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'annullati' ? 'active' : '' ?>">Annullati</a>
                    <a href="dashboard.php?filtro_stato=rimandati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'rimandati' ? 'active' : '' ?>">Rimandati</a>
                    <a href="dashboard.php?filtro_stato=fatturati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'fatturati' ? 'active' : '' ?>">Fatturati</a>
                </div>
            </div>
            
            <div class="filtri-riga" style="margin-top: 10px;">
                <div class="filtro-gruppo" style="gap: 8px;">
                    <strong>Fattura:</strong>
                    <?php $url_base_f = "dashboard.php?filtro_stato=" . urlencode($filtro_stato) . "&filtro_tecnico=" . urlencode($filtro_tecnico) . $param_db; ?>
                    <a href="<?= $url_base_f ?>&filtro_fattura=tutti" class="btn-filtro <?= $filtro_fattura === 'tutti' ? 'active' : '' ?>">Tutti</a>
                    <a href="<?= $url_base_f ?>&filtro_fattura=si" class="btn-filtro <?= $filtro_fattura === 'si' ? 'active' : '' ?>">Sì</a>
                    <a href="<?= $url_base_f ?>&filtro_fattura=no" class="btn-filtro <?= $filtro_fattura === 'no' ? 'active' : '' ?>">No</a>
                    <input type="text" id="filtro_rapido" onkeyup="filtraTabellaStorico()" placeholder="🔍 Cerca Cliente o Tecnico...">
                </div>
            </div>
        </div>
        <div class="tabella-scroll-container" id="tabellaScroll" tabindex="0" title="Usa PagGiù/PagSu per scorrere">
            <table>
                <thead><tr><th>ID</th><th>Data/Ora</th><th>Cliente</th><th>Accettatore</th><th>Tecnico</th><th>Servizio</th><th>Tipo</th><th>Asset</th><th>Costo</th><th>Fattura</th><th>Stato</th><th>Note</th></tr></thead>
                <tbody>
                    <?php foreach ($interventi as $i): ?>
                        <tr class="riga-cliccabile" onclick="apriModifica(this)" 
                            data-id="<?= $i['id'] ?>" 
                            data-cliente="<?= $i['cliente_id'] ?>" 
                            data-cliente-nome="<?= esc_attr($i['cliente'] ?? '') ?>" 
                            data-accettatore="<?= esc_attr($i['accettatore'] ?? '') ?>" 
                            data-tecnico="<?= $i['tecnico_id'] ?>" 
                            data-servizio="<?= $i['servizio_id'] ?>" 
                            data-tipo="<?= $i['tipo_id'] ?>" 
                            data-stato="<?= $i['risolto'] ?>" 
                            data-fatturare="<?= $i['da_fatturare'] ?>" 
                            data-ore="<?= $i['ore_da_fatturare'] ?>" 
                            data-costo="<?= esc_attr($i['costo']) ?>" 
                            data-data="<?= esc_attr(date('Y-m-d\TH:i', strtotime($i['data_intervento']))) ?>" 
                            data-data-chiusura="<?= esc_attr(!empty($i['data_chiusura']) ? date('Y-m-d\TH:i', strtotime($i['data_chiusura'])) : '') ?>" 
                            data-note="<?= esc_attr($i['note'] ?? '') ?>" 
                            data-allegato="<?= esc_attr($i['allegato_path'] ?? '') ?>"
                            data-asset-ids="<?= esc_attr($i['asset_ids_csv'] ?? '') ?>">
                            <td><?= $i['id'] ?></td>
                            <td><?= esc(date('d/m/Y H:i', strtotime($i['data_intervento']))) ?></td>
                            <td><?= esc($i['cliente'] ?? '-') ?></td>
                            <td><?= esc($i['accettatore'] ?? '-') ?></td>
                            <td><?= esc($i['tecnico'] ?? '-') ?></td>
                            <td><?= esc($i['servizio'] ?? '-') ?></td>
                            <td><?= esc($i['tipo'] ?? '-') ?></td>
                            <td style="font-size:11px; max-width:220px; white-space:normal;">
                                <?php if (!empty($i['asset_list'])): ?>
                                    <span style="background:#ecfeff; border:1px solid #06b6d4; border-radius:10px; padding:2px 6px; font-weight:bold; color:#0e7490; display:inline-block; margin:1px; line-height:1.3;">🔧 <?= esc($i['asset_list']) ?></span>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-style:italic;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>€ <?= esc(number_format($i['costo'], 2, ',', '.')) ?></td>
                            <td><?= $i['da_fatturare'] == 1 ? "Sì (" . esc($i['ore_da_fatturare']) . "h)" : "No" ?></td>
                            <td>
                                <?php 
                                    if ($i['risolto'] == 1) echo '<span style="color:green;">Risolto</span>'; 
                                    elseif ($i['risolto'] == 2) echo '<span style="color:orange;">Sospeso</span>'; 
                                    elseif ($i['risolto'] == 3) echo '<span style="color:gray;">Annullato</span>'; 
                                    elseif ($i['risolto'] == 4) echo '<span style="color:purple;">Rimandato</span>'; 
                                    elseif ($i['risolto'] == 5) echo '<span style="color:blue;">Fatturato</span>'; 
                                    else echo '<span style="color:red;">Aperto</span>'; 
                                ?>
                            </td>
                            <td class="cell-note" title="<?= esc_attr($i['note'] ?? '') ?>" data-full-note="<?= esc_attr($i['note'] ?? '') ?>"><?= esc(mb_strimwidth($i['note'] ?? '', 0, 80, '...')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div id="finestraModifica" class="modal" onclick="if(event.target==this) chiudiModale()">
        <div class="modal-content">
            <span class="close-modal" onclick="chiudiModale()">&times;</span>
            <h3>Gestisci Intervento</h3>
          
                 <form id="form_modal" action="dashboard.php?<?= esc($_SERVER['QUERY_STRING']) ?>" method="POST" enctype="multipart/form-data">

                <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
                <input type="hidden" name="azione" value="modifica">
                <input type="hidden" id="modal_id" name="id_intervento">
                <input type="hidden" id="scansione_base64_modifica" name="scansione_base64">
                <div class="modal-scrollable">
                    <div style="display:flex; gap:10px; width:100%;">
                        <div style="flex:1; display:flex; flex-direction:column; gap:4px;"><label>Data</label><input type="datetime-local" id="modal_data" name="data_intervento"></div>
                        <div style="flex:1; display:flex; flex-direction:column; gap:4px;"><label>Data Chiusura</label><input type="datetime-local" id="modal_data_chiusura" name="data_chiusura"></div>
                    </div>
                    <label>Cliente</label>
                    <div style="display:flex; gap:5px; flex-wrap: wrap; align-items: center;">
                        <div style="flex:1; min-width: 180px; position: relative;">
                            <input type="text" id="modal_cliente_search" list="lista_clienti_search" placeholder="Cerca cliente..." autocomplete="off" oninput="sincronizzaIdCliente('modal_cliente_search', 'modal_cliente')" onchange="sincronizzaIdCliente('modal_cliente_search', 'modal_cliente')" style="width: 100%; padding-right: 35px; box-sizing: border-box;">
                            <button type="button" onclick="pulisciCliente('modal_cliente_search', 'modal_cliente')" title="Pulisci campo cliente" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #dc3545; cursor: pointer; font-weight: bold; font-size: 14px; padding: 0; width: auto;">✕</button>
                            <input type="hidden" name="cliente_id" id="modal_cliente">
                        </div>
                        <button type="button" class="btn-scadenze" style="width:auto;" onclick="apriModalScadenze('modal_cliente')">Scadenze</button>
                    </div>
                    <label>Accettatore</label><select id="modal_accettatore" name="accettatore"><option value="">-- Seleziona --</option><?php foreach($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select>
                    <label>Tecnico</label><select id="modal_tecnico" name="tecnico_id"><?php foreach($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select>
                    <label>Servizio</label><select id="modal_servizio" name="servizio_id"><?php foreach($servizi as $s): ?><option value="<?= esc($s['id']) ?>" ><?= esc($s['nome_servizio']) ?></option><?php endforeach; ?></select>
                    <!-- SENIOR: Asset collegati - variazione/aggiunta/cancellazione -->
                    <div style="margin-top:12px; border:1.5px solid #06b6d4; border-radius:8px; padding:10px; background:#f8feff;">
                        <label style="font-size:12px; font-weight:bold; color:#0e7490; display:flex; align-items:center; justify-content:space-between;">
                            <span>🔧 Asset Collegati all'Intervento</span>
                            <small style="font-weight:normal; color:#64748b; font-size:10px;">seleziona per aggiungere/rimuovere</small>
                        </label>
                        <div id="asset_selector_modal" style="max-height:160px; overflow-y:auto; display:grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:6px; margin-top:8px; padding:4px; border:1px dashed #bae6fd; border-radius:6px; background:white;">
                            <small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona un cliente per vedere i suoi asset...</small>
                        </div>
                        <div style="margin-top:6px; font-size:10px; color:#64748b; display:flex; gap:10px;">
                            <span id="asset_count_modal" style="font-weight:bold; color:#0e7490;">0 asset selezionati</span>
                            <a href="#" onclick="document.querySelectorAll('#asset_selector_modal input[type=checkbox]').forEach(cb=>{cb.checked=false; cb.dispatchEvent(new Event('change'));}); return false;" style="color:#dc2626; text-decoration:none;">✕ Deseleziona tutti</a>
                        </div>
                    </div>
                    <div style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap; margin-top:10px; background:#f8f9fa; border:1px solid #dee2e6; border-radius:6px; padding:8px 10px;">
                        <div style="flex:0 0 130px; display:flex; flex-direction:column; gap:4px;">
                            <label style="font-size:12px;">Modalità</label>
                            <select id="modal_tipo" name="tipo_id"><?php foreach($tipi as $tipo): ?><option value="<?= esc($tipo['id']) ?>"><?= esc($tipo['tipo']) ?></option><?php endforeach; ?></select>
                        </div>
                        <div style="flex:0 0 120px; display:flex; flex-direction:column; gap:4px;">
                            <label style="font-size:12px;">Stato</label>
                            <select id="modal_stato" name="stato"><option value="4">Rimandato</option><option value="3">Annullato</option><option value="0">Aperto</option><option value="2">Sospeso</option><option value="1">Risolto</option><option value="5">Fatturato</option></select>
                        </div>
                        <div style="display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap;">
                            <div style="display:flex; flex-direction:column; gap:4px;">
                                <label style="font-size:12px;">Ore <span id="display_minuti_modale" style="font-size:9px; color:#0056b3; font-weight:bold; background:#eef4ff; padding:1px 5px; border-radius:8px; margin-left:4px; white-space:nowrap; display:none;"></span></label>
                                <input type="number" id="modal_ore" name="ore_da_fatturare" step="0.25" oninput="aggiornaDisplayMinuti('modal_ore','display_minuti_modale')" onchange="aggiornaDisplayMinuti('modal_ore','display_minuti_modale')" style="width:70px;">
                            </div>
                            <div style="display:flex; flex-direction:column; gap:4px;">
                                <label style="font-size:12px;">Costo €</label>
                                <input type="number" id="modal_costo" name="costo" step="0.01" style="width:80px;">
                            </div>
                            <div style="display:flex; align-items:center; gap:6px; height:34px; background:white; border:1px solid #ced4da; border-radius:4px; padding:0 10px;">
                                <input type="checkbox" id="modal_fattura" name="da_fatturare" value="1" style="width:auto;">
                                <label for="modal_fattura" style="margin:0; cursor:pointer; font-weight:bold; font-size:13px;">Fattura</label>
                            </div>
                        </div>
                    </div>
                    <label style="margin-top:10px;">Allegato</label>
                    <input type="file" name="scansione" accept="image/*,.pdf">
                    <div style="display: flex; gap: 5px; align-items: center; flex-wrap: wrap;">
                        <button type="button" class="btn-scanner" onclick="avviaScansionePC('scansione_base64_modifica', 'status_scan_modifica')">🖨️ Avvia Scanner PC Diretto</button>
                        
                        <a id="btn_vedi_file" target="_blank" style="display:none; background-color:#007bff; color:white; padding:8px; margin-top:5px; border-radius:4px; border:none; font-size:11px; font-weight:bold; cursor:pointer; text-decoration:none; box-sizing:border-box;">👁 Vedi Foto / Documento</a>
                        
                        <button type="button" id="btn_stampa_allegato" style="display:none; background-color:#6c757d; color:white; padding:8px; margin-top:5px; border-radius:4px; border:none; font-size:11px; font-weight:bold; cursor:pointer;" onclick="stampaFileAllegato()">🖨️ Stampa Allegato</button>
                    </div>
                    <span id="status_scan_modifica" class="scan-status">✓ Documento acquisito!</span>
                    
                    <label style="margin-top:10px;">Note</label>
                    <textarea id="modal_note" name="note" rows="8"></textarea>
                </div>
                <div class="modal-actions" style="display:flex; flex-direction:column; gap:8px;">
                    <div style="display:flex; gap:8px; width:100%;">
                        <button type="button" onclick="chiudiModale()" style="flex:1; background:#6c757d; height:44px;">✕ Annulla</button>
                        <button type="submit" style="flex:1; background:#007bff; height:44px;">✓ Aggiorna</button>
                    </div>
                    <div style="display:flex; gap:8px; width:100%;">
                        <button type="button" onclick="stampaRapporto()" style="flex:1; background:#17a2b8; height:42px;">🖨️ Stampa</button>
                        <button type="button" onclick="inviaRapportoEmail()" style="flex:1; background:#28a745; height:42px;">✉️ Invia Mail</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
    
    <script>
        document.getElementById('modal_stato').addEventListener('change', function() {
            let ch = document.getElementById('modal_data_chiusura');
            if (this.value == '1') {
                if (!ch.value) {
                    const adesso = new Date();
                    adesso.setMinutes(adesso.getMinutes() - adesso.getTimezoneOffset());
                    ch.value = adesso.toISOString().slice(0, 16);
                }
            } else {
                ch.value = '';
            }
        });

        function toggleFiltri() {
            let box = document.getElementById('filtri_box');
            box.classList.toggle('mostra');
            if (box.classList.contains('mostra')) {
                sessionStorage.setItem('filtriAperti', 'true');
            } else {
                sessionStorage.removeItem('filtriAperti');
            }
        }

        function toggleFullscreenStorico() {
            let sezione = document.querySelector('.sezione-storico');
            let btn = document.getElementById('btn_fullscreen');
            sezione.classList.toggle('fullscreen-attivo');
            if (sezione.classList.contains('fullscreen-attivo')) {
                btn.innerHTML = '✖ Chiudi Schermo Intero';
                document.body.style.overflow = 'hidden'; 
                sessionStorage.setItem('storico_fullscreen', 'true');
            } else {
                btn.innerHTML = '⛶ Espandi';
                document.body.style.overflow = '';
                sessionStorage.setItem('storico_fullscreen', 'false');
            }
        }

        function stampaRapporto() {
            let id = document.getElementById('modal_id').value;
            if (!id) return;
            window.open('stampa_intervento.php?id=' + id, '_blank');
        }

                function inviaRapportoEmail() {
            let id = document.getElementById('modal_id').value;
            if (!id) return;
            let isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent) || window.innerWidth <= 768;
            if (isMobile) {
                sessionStorage.setItem('riapri_modale_id', id);
                window.location.href = 'invia_email.php?id=' + id;
            } else {
                fetch('invia_email.php?id=' + id + '&json=1')
                    .then(response => response.json())
                    .then(data => {
                        if (data && data.mailto) {
                            window.location.href = data.mailto;
                        }
                    })
                    .catch(err => console.error("Errore mail:", err));
            }
        }

        function stampaFileAllegato() {
            let url = document.getElementById('btn_vedi_file').getAttribute('data-url');
            if (url) {
                let iframe = document.getElementById('iframe_stampa_allegato');
                if (!iframe) {
                    iframe = document.createElement('iframe');
                    iframe.id = 'iframe_stampa_allegato';
                    iframe.style.position = 'fixed';
                    iframe.style.right = '0';
                    iframe.style.bottom = '0';
                    iframe.style.width = '0';
                    iframe.style.height = '0';
                    iframe.style.border = '0';
                    document.body.appendChild(iframe);
                }
                iframe.src = url;
                iframe.onload = function() {
                    setTimeout(function() {
                        iframe.contentWindow.focus();
                        iframe.contentWindow.print();
                    }, 300);
                };
            }
        }

        function pulisciCliente(inputId, hiddenId) {
            document.getElementById(inputId).value = '';
            document.getElementById(hiddenId).value = '';
        }

        window.addEventListener('DOMContentLoaded', () => {
            // display minuti init
            let mainOreInit = document.getElementById('main_ore');
            if (mainOreInit) aggiornaDisplayMinuti('main_ore','display_minuti_main');

            // listener per ricalcolo automatico ore quando cambi date in modale
            let modalData = document.getElementById('modal_data');
            let modalChiusura = document.getElementById('modal_data_chiusura');
            if (modalData) modalData.addEventListener('change', calcolaOreDaDate);
            if (modalChiusura) modalChiusura.addEventListener('change', calcolaOreDaDate);
            if (modalData) modalData.addEventListener('input', calcolaOreDaDate);
            if (modalChiusura) modalChiusura.addEventListener('input', calcolaOreDaDate);

            sessionStorage.removeItem('riapri_modale_id');
            if (sessionStorage.getItem('storico_fullscreen') === 'true') {
                let sezione = document.querySelector('.sezione-storico');
                let btn = document.getElementById('btn_fullscreen');
                if(sezione && btn) {
                    sezione.classList.add('fullscreen-attivo');
                    btn.innerHTML = '✖ Chiudi Schermo Intero';
                    document.body.style.overflow = 'hidden';
                }
            }
            if (sessionStorage.getItem('filtriAperti') === 'true') {
                document.getElementById('filtri_box').classList.add('mostra');
            }
            let prefillId = document.getElementById('main_cliente').value;
            if(prefillId) { impostaRicercaClienteDaId(prefillId, 'main_cliente_search', 'main_cliente'); }
        });

        setInterval(function() {
            let containerAttivo = document.querySelector('.container-superiore').classList.contains('attivo'); 
            let modificaAperta = document.getElementById('finestraModifica').style.display === 'flex';
            let assetAperto = false; // modalAsset rimosso - senior fix
            let scadenzeAperto = document.getElementById('modalScadenze').style.display === 'flex';
            let isFocused = document.activeElement && ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName);
            if (!containerAttivo && !modificaAperta && !assetAperto && !scadenzeAperto && !isFocused) {
                window.location.reload();
            }
        }, 120000);

        function apriNuovoIntervento() {
            let overlay = document.getElementById('modalNuovoIntervento');
            let inner = document.querySelector('#modalNuovoIntervento .container-superiore');
            if(!inner) inner = document.querySelector('.container-superiore');
            if(overlay){ overlay.classList.add('show'); overlay.style.display='flex'; }
            if(inner){ inner.classList.add('attivo'); inner.style.display='block'; }
            document.body.classList.add('modal-open'); document.body.style.overflow='hidden';
        }
        function chiudiNuovoIntervento() {
            let overlay = document.getElementById('modalNuovoIntervento');
            let inner = document.querySelector('#modalNuovoIntervento .container-superiore');
            if(!inner) inner = document.querySelector('.container-superiore');
            if(overlay){ overlay.classList.remove('show'); overlay.style.display='none'; }
            if(inner){ inner.classList.remove('attivo'); }
            document.body.classList.remove('modal-open'); document.body.style.overflow='';
        }

        


        function formatOreMinuti(ore) {
            ore = parseFloat(ore) || 0;
            let minutiTot = Math.round(ore * 60);
            let h = Math.floor(minutiTot / 60);
            let m = minutiTot % 60;
            if (h === 0 && m === 0) return '0 min';
            if (h === 0) return m + ' min';
            if (m === 0) return h + 'h = ' + minutiTot + ' min';
            return h + 'h ' + m + 'm = ' + minutiTot + ' min';
        }
        function aggiornaDisplayMinuti(inputId, displayId) {
            let val = document.getElementById(inputId)?.value;
            let disp = document.getElementById(displayId);
            if (!disp) return;
            let ore = parseFloat(val) || 0;
            if (ore <= 0) {
                disp.textContent = '';
                disp.style.display = 'none';
            } else {
                disp.textContent = formatOreMinuti(ore);
                disp.style.display = 'inline';
            }
        }
        function calcolaOreDaDate() {
            let apertura = document.getElementById('modal_data').value;
            let chiusura = document.getElementById('modal_data_chiusura').value;
            let campoOre = document.getElementById('modal_ore');
            if (!apertura || !chiusura) {
                aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
                return;
            }
            let d1 = new Date(apertura);
            let d2 = new Date(chiusura);
            if (isNaN(d1) || isNaN(d2)) return;
            let diffMs = d2 - d1;
            if (diffMs <= 0) {
                campoOre.value = 0;
                aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
                return;
            }
            let diffOre = diffMs / (1000 * 60 * 60);
            let arrotondato = Math.ceil(diffOre * 4) / 4;
            if (arrotondato < 0.25) arrotondato = 0.25;
            campoOre.value = arrotondato.toFixed(2).replace(/\.00$/,'');
            campoOre.style.backgroundColor = '#d4edda';
            setTimeout(()=>{ campoOre.style.backgroundColor = ''; }, 600);
            aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
        }

        function apriModifica(riga) {
            document.getElementById('modal_id').value = riga.getAttribute('data-id');
            document.getElementById('modal_data').value = riga.getAttribute('data-data');
            let dataChiusura = riga.getAttribute('data-data-chiusura');
            document.getElementById('modal_data_chiusura').value = dataChiusura ? dataChiusura : '';
            impostaRicercaClienteDaId(riga.getAttribute('data-cliente'), 'modal_cliente_search', 'modal_cliente');
            document.getElementById('modal_accettatore').value = riga.getAttribute('data-accettatore');
            document.getElementById('modal_tecnico').value = riga.getAttribute('data-tecnico');
            document.getElementById('modal_servizio').value = riga.getAttribute('data-servizio');
            document.getElementById('modal_tipo').value = riga.getAttribute('data-tipo');
            document.getElementById('modal_stato').value = riga.getAttribute('data-stato');
            document.getElementById('modal_costo').value = riga.getAttribute('data-costo');
            document.getElementById('modal_fattura').checked = riga.getAttribute('data-fatturare') == '1';
            document.getElementById('modal_ore').value = riga.getAttribute('data-ore');
            aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
            document.getElementById('modal_note').value = riga.getAttribute('data-note');
            
            // Auto-calcolo ore se c'è data chiusura + sempre mostra minuti
            if (document.getElementById('modal_data').value && document.getElementById('modal_data_chiusura').value) {
                calcolaOreDaDate();
            } else {
                aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
            }
            
            let allegato = riga.getAttribute('data-allegato');
            let btnVedi = document.getElementById('btn_vedi_file');
            let btnStampa = document.getElementById('btn_stampa_allegato');
            if(allegato && allegato.trim() !== "") {
                btnVedi.href = allegato;
                btnVedi.setAttribute('data-url', allegato);
                btnVedi.style.display = 'inline-block';
                btnStampa.style.display = 'inline-block';
            } else {
                btnVedi.href = "#";
                btnVedi.removeAttribute('data-url');
                btnVedi.style.display = 'none';
                btnStampa.style.display = 'none';
            }
            document.getElementById('finestraModifica').style.display = 'flex';
        }

        function chiudiModale() { document.getElementById('finestraModifica').style.display = 'none'; }


        function caricaAssetPerClienteMain(clienteId, selectedIds = []) {
            const container = document.getElementById('asset_selector_main');
            const countEl = document.getElementById('asset_count_main');
            if (!container) return;
            if (!clienteId) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small>';
                if(countEl) countEl.textContent = '0 asset selezionati';
                return;
            }
            const assets = ASSET_ALL.filter(a => String(a.cliente_id) === String(clienteId));
            if (assets.length === 0) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Nessun asset disponibile per questo cliente</small>';
                if(countEl) countEl.textContent = '0 asset';
                return;
            }
            const selSet = new Set(selectedIds.map(String));
            let html = '';
            assets.forEach(a => {
                const checked = selSet.has(String(a.id)) ? 'checked' : '';
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const extra = [a.marca, a.modello].filter(Boolean).join(' ');
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:${checked?'#ecfeff':'white'}; border:1px solid ${checked?'#06b6d4':'#e2e8f0'}; border-radius:6px; padding:6px 8px; cursor:pointer;">
                    <input type="checkbox" name="asset_ids[]" value="${a.id}" ${checked} style="width:auto; accent-color:#0e7490;" onchange="aggiornaConteggioAssetMain(); this.closest('label').style.background=this.checked?'#ecfeff':'white'; this.closest('label').style.borderColor=this.checked?'#06b6d4':'#e2e8f0';">
                    <span><b>${(label||'Asset #'+a.id).replace(/</g,'&lt;')}</b><br><small style="color:#64748b;">${extra.replace(/</g,'&lt;')}</small></span>
                </label>`;
            });
            container.innerHTML = html;
            aggiornaConteggioAssetMain();
        }

        function aggiornaConteggioAssetMain() {
            const countEl = document.getElementById('asset_count_main');
            const container = document.getElementById('asset_selector_main');
            if (!container || !countEl) return;
            const checked = container.querySelectorAll('input[type=checkbox]:checked').length;
            countEl.textContent = checked + ' asset selezionat' + (checked===1?'o':'i');
        }

        // === SENIOR: ASSET LINKING LOGIC - MODALE MODIFICA ===
        const ASSET_ALL = <?= json_encode($asset_all) ?>;
        const MAP_INTERVENTO_ASSET = <?= json_encode($map_intervento_asset) ?>;

        function caricaAssetPerClienteModale(clienteId, selectedIds = []) {
            const container = document.getElementById('asset_selector_modal');
            const countEl = document.getElementById('asset_count_modal');
            if (!container) return;
            if (!clienteId) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente</small>';
                if(countEl) countEl.textContent = '0 asset selezionati';
                return;
            }
            const assets = ASSET_ALL.filter(a => String(a.cliente_id) === String(clienteId));
            if (assets.length === 0) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Nessun asset disponibile per questo cliente</small>';
                if(countEl) countEl.textContent = '0 asset';
                return;
            }
            const selSet = new Set(selectedIds.map(String));
            let html = '';
            assets.forEach(a => {
                const checked = selSet.has(String(a.id)) ? 'checked' : '';
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const extra = [a.marca, a.modello, a.matricola ? 'SN:'+a.matricola : ''].filter(Boolean).join(' ');
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:${checked?'#ecfeff':'white'}; border:1px solid ${checked?'#06b6d4':'#e2e8f0'}; border-radius:6px; padding:6px 8px; cursor:pointer; transition:.15s;">
                    <input type="checkbox" name="asset_ids[]" value="${a.id}" ${checked} style="width:auto; accent-color:#0e7490;" onchange="aggiornaConteggioAsset(); this.closest('label').style.background=this.checked?'#ecfeff':'white'; this.closest('label').style.borderColor=this.checked?'#06b6d4':'#e2e8f0';">
                    <span style="flex:1;"><b>${(label||'Asset #'+a.id).replace(/</g,'&lt;')}</b><br><small style="color:#64748b;">${extra.replace(/</g,'&lt;')}</small></span>
                </label>`;
            });
            container.innerHTML = html;
            aggiornaConteggioAsset();
        }

        function aggiornaConteggioAsset() {
            const countEl = document.getElementById('asset_count_modal');
            const container = document.getElementById('asset_selector_modal');
            if (!container || !countEl) return;
            const checked = container.querySelectorAll('input[type=checkbox]:checked').length;
            countEl.textContent = checked + ' asset selezionat' + (checked===1?'o':'i');
            countEl.style.color = checked>0 ? '#0e7490' : '#64748b';
        }

        // Override apriModifica per caricare asset collegati
        const _orig_apriModifica = window.apriModifica;
        window.apriModifica = function(riga) {
            // Chiama originale
            _orig_apriModifica(riga);
            // Carica asset collegati dopo un breve delay per permettere popolamento cliente
            setTimeout(() => {
                const clienteId = riga.getAttribute('data-cliente');
                const assetIdsCsv = riga.getAttribute('data-asset-ids') || '';
                const assetIds = assetIdsCsv ? assetIdsCsv.split(',').map(s=>s.trim()).filter(Boolean) : [];
                caricaAssetPerClienteModale(clienteId, assetIds);
            }, 80);
        };

        // Hook sincronizza per gestione asset sia in inserimento che modifica
                const _orig_apriNuovo = window.apriNuovoIntervento;
        window.apriNuovoIntervento = function() {
            if (_orig_apriNuovo) _orig_apriNuovo();
            const clienteId = document.getElementById('main_cliente')?.value || '';
            setTimeout(() => caricaAssetPerClienteMain(clienteId, []), 100);
        };

        const _orig_sincronizza = window.sincronizzaIdCliente;
        window.sincronizzaIdCliente = function(inputId, hiddenId) {
            if (_orig_sincronizza) _orig_sincronizza(inputId, hiddenId);
            const hidden = document.getElementById(hiddenId);
            const clienteId = hidden ? hidden.value : '';
            if (hiddenId === 'main_cliente') {
                // Nuovo intervento - carica asset disponibili
                setTimeout(() => caricaAssetPerClienteMain(clienteId, []), 50);
            } else if (hiddenId === 'modal_cliente') {
                // Modifica - resetta (verrà sovrascritto da apriModifica con quelli collegati)
                setTimeout(() => caricaAssetPerClienteModale(clienteId, []), 50);
            }
        };

        function filtraTabellaStorico() {
            let filter = document.getElementById('filtro_rapido').value.toLowerCase();
            document.querySelectorAll('.riga-cliccabile').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
            });
        }

        function sincronizzaIdCliente(inputId, hiddenId) {
            let valore = document.getElementById(inputId).value.trim().toLowerCase();
            let trovatoId = '';
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.value.trim().toLowerCase() === valore) { 
                    trovatoId = opt.getAttribute('data-id'); 
                    trovatoCodice = opt.getAttribute('data-codice');
                } 
            });
            document.getElementById(hiddenId).value = trovatoId;
            if (trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el = document.getElementById('listaScadenze');
                        if (el) el.innerHTML = html;
                        if (html.includes('<table')) {
                            document.getElementById('modalScadenze').style.display = 'flex';
                        }
                    })
                    .catch(err => console.error(err));
            }
        }

        function impostaRicercaClienteDaId(idCliente, inputId, hiddenId) {
            let trovatoNome = '';
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.getAttribute('data-id') == idCliente) { 
                    trovatoNome = opt.value; 
                    trovatoCodice = opt.getAttribute('data-codice');
                } 
            });
            document.getElementById(inputId).value = trovatoNome;
            document.getElementById(hiddenId).value = idCliente;
            if (trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el = document.getElementById('listaScadenze');
                        if (el) el.innerHTML = html;
                    })
                    .catch(err => console.error(err));
            }
        }

        
        

        function apriModalScadenze(idClienteField) {
            let idCliente = document.getElementById(idClienteField).value;
            if (!idCliente || idCliente <= 0) { alert("Seleziona prima un cliente."); return; }
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.getAttribute('data-id') == idCliente) { 
                    trovatoCodice = opt.getAttribute('data-codice'); 
                } 
            });
            if (!trovatoCodice) { alert("Codice cliente non trovato."); return; }
            let modalScad = document.getElementById('modalScadenze');
            modalScad.style.zIndex = '10015';
            modalScad.style.display = 'flex';
            modalScad.classList.add('show');
            document.getElementById('listaScadenze').innerHTML = '<div style="padding:20px;text-align:center;color:#64748b">⏳ Caricamento scadenze...</div>';
            fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                .then(r => r.text())
                .then(html => { 
                    document.getElementById('listaScadenze').innerHTML = html; 
                })
                .catch(err => console.error(err));
        }
        function chiudiModalScadenze() { document.getElementById('modalScadenze').style.display = 'none'; }

        

        function avviaScansionePC(inputId, statusId) {
            currentScanInputId = inputId; currentScanStatusId = statusId;
            if (typeof scanner !== 'undefined') { scanner.scan(displayScannedImage, { "output_settings": [ { "type": "return-base64", "format": "jpg" } ] }); }
            else { alert("Scanner non disponibile."); }
        }
        function apriManuale() {
            let iframe = document.getElementById('iframeManuale');
            if (!iframe.getAttribute('src') || iframe.getAttribute('src') === '') { iframe.src = 'manuale.php'; }
            document.getElementById('modalManuale').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
        function chiudiManuale() { document.getElementById('modalManuale').style.display = 'none'; document.body.style.overflow = ''; }
        function stampaManualePDF() { let iframe = document.getElementById('iframeManuale'); if (iframe && iframe.contentWindow) { try { iframe.contentWindow.focus(); iframe.contentWindow.print(); } catch(e) { window.open('manuale.php', '_blank'); } } else { window.open('manuale.php', '_blank'); } }

        // --- Navigazione tabella con PagGiù / PagSu ---
        document.addEventListener('DOMContentLoaded', function() {
            let tabella = document.getElementById('tabellaScroll');
            if (tabella) {
                // focus automatico quando mouse entra
                tabella.addEventListener('mouseenter', function() { tabella.focus({preventScroll:true}); });
                // tasti
                document.addEventListener('keydown', function(e) {
                    if(e.key==='Escape'){ chiudiNuovoIntervento(); }
                    
                    let activeTag = document.activeElement ? document.activeElement.tagName : '';
                    let isTyping = ['INPUT','TEXTAREA','SELECT'].includes(activeTag);
                    // Se sto scrivendo nelle note o altri input, non intercettare
                    if (isTyping && document.activeElement.id !== 'tabellaScroll' && document.activeElement.id !== 'filtro_rapido') return;
                    
                    if (e.key === 'PageDown' || e.key === 'PageUp') {
                        let tbl = document.getElementById('tabellaScroll');
                        if (!tbl) return;
                        // se modale aperta, non scrollare tabella
                        if (document.getElementById('finestraModifica').style.display === 'flex') return;
                        e.preventDefault();
                        let step = tbl.clientHeight * 0.85;
                        if (e.key === 'PageDown') {
                            tbl.scrollBy({top: step, behavior: 'smooth'});
                        } else {
                            tbl.scrollBy({top: -step, behavior: 'smooth'});
                        }
                    }
                    // Freccia giù/su per scorrere riga per riga se tabella ha focus
                    if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && document.activeElement && document.activeElement.id === 'tabellaScroll') {
                        e.preventDefault();
                        let tbl = document.getElementById('tabellaScroll');
                        tbl.scrollBy({top: e.key === 'ArrowDown' ? 80 : -80, behavior: 'smooth'});
                    }
                });
            }
        });

        function displayScannedImage(successful, mesg, response) {
            if (successful) {
                let images = scanner.getScannedImages(response, true, false);
                if (images && images.length > 0) {
                    document.getElementById(currentScanInputId).value = images[0].src;
                    document.getElementById(currentScanStatusId).style.display = 'inline';
                }
            }
        }
    
        // --- TOOLTIP NOTE INTEGRALE SU HOVER ---
        (function(){
            const tooltip = document.getElementById('noteTooltip');
            if(!tooltip) return;
            let hideTimeout;
            
            function showTooltip(text, x, y){
                if(!text || !text.trim()) return;
                tooltip.textContent = text;
                tooltip.classList.add('show');
                tooltip.style.visibility='hidden';
                tooltip.style.display='block';
                const w = tooltip.offsetWidth;
                const h = tooltip.offsetHeight;
                tooltip.style.visibility='';
                // Sempre a sinistra del cursore
                let left = x - w - 20;
                let top = y + 15;
                if(left < 10) left = 10; // se non c'è spazio a sinistra, allinea a sinistra schermo
                if(top + h > window.innerHeight - 10) top = y - h - 15;
                if(top < 10) top = 10;
                
                tooltip.style.left = left + 'px';
                tooltip.style.top = top + 'px';
            }
            function hideTooltip(){
                tooltip.classList.remove('show');
            }
            
            document.addEventListener('mouseover', function(e){
                const cell = e.target.closest('.cell-note');
                if(cell){
                    const full = cell.getAttribute('data-full-note') || cell.getAttribute('title') || '';
                    if(full && full.trim().length > 0){
                        clearTimeout(hideTimeout);
                        showTooltip(full, e.clientX, e.clientY);
                    }
                }
            });
            document.addEventListener('mousemove', function(e){
                if(tooltip.classList.contains('show')){
                    const cell = e.target.closest('.cell-note');
                    if(cell){
                        const w = tooltip.offsetWidth;
                        const h = tooltip.offsetHeight;
                        let left = e.clientX - w - 20;
                        let top = e.clientY + 15;
                        if(left < 10) left = 10;
                        if(top + h > window.innerHeight - 10) top = e.clientY - h - 15;
                        if(top < 10) top = 10;
                        tooltip.style.left = left + 'px';
                        tooltip.style.top = top + 'px';
                    }
                }
            });
            document.addEventListener('mouseout', function(e){
                const cell = e.target.closest('.cell-note');
                if(cell){
                    hideTimeout = setTimeout(hideTooltip, 100);
                }
            });
            document.addEventListener('mouseover', function(e){
                if(e.target.tagName==='TEXTAREA' && (e.target.id.includes('note') || e.target.name==='note')){
                    const val = e.target.value;
                    if(val && val.length > 80){
                        showTooltip(val, e.clientX, e.clientY);
                    }
                }
            });
            document.addEventListener('mouseout', function(e){
                if(e.target.tagName==='TEXTAREA' && (e.target.id.includes('note') || e.target.name==='note')){
                    hideTooltip();
                }
            });
        })();

    </script>
<div id="noteTooltip"></div>
</body>
</html>

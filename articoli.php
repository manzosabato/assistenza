<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';
require __DIR__ . '/presenza.php';

// =========================================================
// SICUREZZA SERVER-SIDE - tutti i tecnici loggati, senza modificare altro
// 1) Devi essere loggato
// 2) Tecnico rivalidato dal DB a ogni richiesta (deve esistere, admin o no)
//    Come per get_scadenze_cliente.php / invia_email.php: la ricerca articoli
//    via AJAX è usata da tutti i tecnici quando creano interventi,
//    quindi non si richiede abilitato=1.
// 3) Nessun accesso anonimo - chiunque aprisse articoli.php direttamente
//    vedrebbe costi e listini e potrebbe inserire/modificare/eliminare.
// Per ?ajax (fetch JSON) si risponde 403 JSON, per la pagina intera si va a login.php.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    if (isset($_GET['ajax'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Accesso negato. Devi essere loggato.']);
        exit;
    }
    header('Location: login.php');
    exit;
}
$tecnicoIdArticoli = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoEsisteArticoli = false;
try {
    if ($tecnicoIdArticoli > 0 && isset($pdo)) {
        $stmtSec = $pdo->prepare("SELECT id FROM tecnici WHERE id = :id");
        $stmtSec->execute([':id' => $tecnicoIdArticoli]);
        if ($stmtSec->fetch(PDO::FETCH_ASSOC)) {
            $tecnicoEsisteArticoli = true;
        }
    }
} catch (Throwable $e) {}
if (!$tecnicoEsisteArticoli) {
    if (isset($_GET['ajax'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Accesso negato. Tecnico non riconosciuto.']);
        exit;
    }
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Tecnico non riconosciuto.</div>';
    exit;
}
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
// Pulsante Fatture PA visibile solo se installazione.json ha fattura=si
$mostraFatturePa = false;
$installazioneFile = __DIR__ . '/installazione.json';
if (file_exists($installazioneFile)) {
    $instRaw = @file_get_contents($installazioneFile);
    if ($instRaw !== false && $instRaw !== '') {
        $inst = json_decode($instRaw, true);
        if (is_array($inst)) {
            $valFattura = $inst['fattura'] ?? $inst['Fattura'] ?? $inst['fatture_pa'] ?? $inst['fatturePa'] ?? '';
            if ($valFattura === true || $valFattura === 1 || $valFattura === '1') {
                $mostraFatturePa = true;
            } else {
                $valFatturaNorm = strtolower(trim((string)$valFattura));
                $valFatturaNorm = str_replace(['ì', 'í'], 'i', $valFatturaNorm);
                if (in_array($valFatturaNorm, ['si', 'yes', 'true', 'y'], true)) { $mostraFatturePa = true; }
            }
        } elseif (preg_match('/fattura\s*=\s*si/i', $instRaw)) {
            $mostraFatturePa = true;
        }
    }
}
function verifica_csrf($t){ return hash_equals($_SESSION['csrf_token'] ?? '', $t ?? ''); }
function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
if (isset($_GET['ajax']) && $_GET['ajax'] === 'search') {
    header('Content-Type: application/json; charset=utf-8');
    $term = trim($_GET['term'] ?? ''); if (strlen($term) < 1) { echo json_encode([]); exit; }
    $like = '%' . $term . '%';
    $stmt = $pdo->prepare("SELECT id, codice, descrizione, costo, listino, um, iva FROM articoli WHERE codice LIKE :t1 OR descrizione LIKE :t2 ORDER BY codice ASC LIMIT 20");
    $stmt->execute([':t1'=>$like, ':t2'=>$like]); $rows = $stmt->fetchAll();
    foreach ($rows as &$r) { $r['costo_fmt'] = number_format((float)$r['costo'], 3, ',', '.'); $r['listino_fmt'] = number_format((float)$r['listino'], 3, ',', '.'); }
    echo json_encode($rows); exit;
}
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get' && isset($_GET['id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $st = $pdo->prepare("SELECT * FROM articoli WHERE id=?"); $st->execute([intval($_GET['id'])]); echo json_encode($st->fetch() ?: null); exit;
}
$msg = ''; $msg_type = ''; $edit_data = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifica_csrf($_POST['csrf_token'] ?? '')) { die("CSRF non valido"); }
    $azione = $_POST['azione'] ?? ''; $id = intval($_POST['id'] ?? 0);
    $codice = strtoupper(trim($_POST['codice'] ?? '')); $descrizione = trim($_POST['descrizione'] ?? '');
    $costo = str_replace(',', '.', trim($_POST['costo'] ?? '0')); $listino = str_replace(',', '.', trim($_POST['listino'] ?? '0'));
    $um = strtoupper(trim($_POST['um'] ?? 'PZ')); $iva = intval($_POST['iva'] ?? 22);
    $errors = [];
    if ($azione !== 'elimina') {
        if ($codice === '' || strlen($codice) > 20) $errors[] = "Codice max 20"; if ($descrizione === '' || strlen($descrizione) > 80) $errors[] = "Descrizione max 80";
        if (!is_numeric($costo) || floatval($costo) < 0) $errors[] = "Costo non valido"; if (!is_numeric($listino) || floatval($listino) < 0) $errors[] = "Listino non valido";
        if ($um === '' || strlen($um) > 3) $errors[] = "UM max 3"; if ($iva < 0 || $iva > 999) $errors[] = "IVA 0-999";
   }
    if (!empty($errors) && $azione !== 'elimina') { $msg = implode("<br>", $errors); $msg_type = 'error'; $edit_data = $_POST; }
    else {
        try {
            if ($azione === 'salva') {
                $costo_f = round(floatval($costo),3); $listino_f = round(floatval($listino),3);
                if ($id > 0) { $pdo->prepare("UPDATE articoli SET codice=?, descrizione=?, costo=?, listino=?, um=?, iva=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$codice, $descrizione, $costo_f, $listino_f, $um, $iva, $id]); $msg = "Articolo <b>".esc($codice)."</b> aggiornato"; $msg_type = 'success'; }
                else { $chk = $pdo->prepare("SELECT id FROM articoli WHERE codice=?"); $chk->execute([$codice]); if ($chk->fetch()) { $msg = "Codice <b>".esc($codice)."</b> già esistente"; $msg_type = 'error'; $edit_data = $_POST; } else { $pdo->prepare("INSERT INTO articoli (codice, descrizione, costo, listino, um, iva) VALUES (?,?,?,?,?,?)")->execute([$codice, $descrizione, $costo_f, $listino_f, $um, $iva]); $msg = "Articolo <b>".esc($codice)."</b> inserito"; $msg_type = 'success'; } }
           
                      } elseif ($azione === 'elimina' && $id > 0) {
                // SENIOR: blocco se codice articolo uguale a asset.codice - solo toast, no alert
                $assetInUso = false;
                try {
                    $stA = $pdo->prepare("SELECT codice FROM articoli WHERE id=?");
                    $stA->execute([$id]);
                    $codArt = $stA->fetchColumn();
                    if ($codArt !== false && $codArt !== null && $codArt !== '') {
                        $st = $pdo->prepare("SELECT 1 FROM asset WHERE codice = ? LIMIT 1");
                        $st->execute([$codArt]);
                        if ($st->fetch()) { $assetInUso = true; }
                    }
                } catch (Exception $eCheck) {
                    $assetInUso = false;
                }
                if ($assetInUso) {
                    $msg = "Impossibile eliminare: articolo in uso nella tabella asset";
                    $msg_type = 'toast_block';
                } else {
                    $pdo->prepare("DELETE FROM articoli WHERE id=?")->execute([$id]);
                    $msg = "Articolo eliminato";
                    $msg_type = 'success';
                }
            }
       } catch (PDOException $e) { $msg = str_contains($e->getMessage(), 'UNIQUE') ? "Codice già esistente" : "Errore DB: ".esc($e->getMessage()); $msg_type = 'error'; $edit_data = $_POST; }
   }
}
$q = trim($_GET['q'] ?? '');
if ($q !== '') { $like = '%'.$q.'%'; $stmt = $pdo->prepare("SELECT * FROM articoli WHERE codice LIKE :t1 OR descrizione LIKE :t2 ORDER BY codice ASC"); $stmt->execute([':t1'=>$like, ':t2'=>$like]); } else { $stmt = $pdo->query("SELECT * FROM articoli ORDER BY codice ASC"); }
$articoli = $stmt->fetchAll(); $totali = count($articoli);
if (isset($_GET['edit'])) { $st = $pdo->prepare("SELECT * FROM articoli WHERE id=?"); $st->execute([intval($_GET['edit'])]); $edit_data = $st->fetch(); }
?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, viewport-fit=cover"><title>Gestione Articoli</title>
<style>
:root{ --primary:#0f172a; --primary-light:#1e293b; --accent:#3b82f6; --bg-gradient:linear-gradient(135deg, #eef6ff 0%, #f0f9ff 25%, #f8fafc 50%, #eef2ff 100%); --card:#ffffff; --border:#d0dbe8; --border-light:#e6eef7; --text:#0f172a; --text-muted:#475569; --shadow:0 4px 12px rgba(15,23,42,0.06); --shadow-lg:0 10px 25px rgba(15,23,42,0.08); }
*{box-sizing:border-box; -webkit-tap-highlight-color:transparent} html{font-size:16px; -webkit-text-size-adjust:100%; height:100%;} body{margin:0; font-family:Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background:var(--bg-gradient); background-attachment:fixed; color:var(--text); line-height:1.5; min-height:100%; min-height:100dvh; display:flex; flex-direction:column; overflow-x:hidden;}
.header{ background:linear-gradient(135deg, var(--primary) 0%, var(--primary-light) 100%); color:white; padding:12px 14px; display:flex; align-items:center; justify-content:space-between; gap:10px; box-shadow:var(--shadow-lg); position:sticky; top:0; z-index:100; flex-wrap:wrap; }
.header-left{display:flex; align-items:center; gap:10px; min-width:0; flex:1;} .header-logo{width:38px; height:38px; background:linear-gradient(135deg, var(--accent), #8b5cf6); border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:16px; font-weight:800; flex-shrink:0;}
.header h1{margin:0; font-size:16px; font-weight:700;} .header-sub{font-size:10px; opacity:.7; display:none;} @media(min-width:480px){ .header-sub{display:block;} .header h1{font-size:18px;} }
.header-right{display:flex; align-items:center; gap:6px; flex-wrap:wrap;} .btn-header{ background:rgba(255,255,255,0.12); border:1px solid rgba(255,255,255,0.2); color:white; padding:10px 12px; border-radius:10px; font-size:12px; font-weight:600; cursor:pointer; min-height:40px; display:inline-flex; align-items:center; gap:5px; } .btn-header.primary{ background:linear-gradient(135deg,#3b82f6,#6366f1); border-color:#3b82f6; } .btn-header.success{ background:linear-gradient(135deg,#22c55e,#16a34a); border-color:#22c55e; }
.container{ width:100%; max-width:100%; margin:0 auto; padding:10px 10px 20px; flex:1; display:flex; flex-direction:column; gap:10px; min-width:0; } @media(min-width:640px){ .container{ padding:14px 16px; } } @media(min-width:1024px){ .container{ max-width:1400px; padding:16px 20px; } }
.toolbar{ display:flex; flex-direction:column; gap:8px; } @media(min-width:640px){ .toolbar{ flex-direction:row; flex-wrap:wrap; align-items:center; justify-content:space-between; } } .toolbar-left{ flex:1; min-width:0; } .search-wrapper{ position:relative; width:100%; } @media(min-width:640px){ .search-wrapper{ max-width:520px; } } .search-box{ background:white; border:1.5px solid var(--border); border-radius:12px; display:flex; align-items:center; box-shadow:var(--shadow); overflow:hidden; } .search-box:focus-within{ border-color:var(--accent); box-shadow:0 0 0 4px rgba(59,130,246,0.12); } .search-box input{ flex:1; border:none; padding:12px 12px 12px 40px; font-size:14px; outline:none; min-width:0; } .search-icon{ position:absolute; left:12px; color:var(--text-muted); } .search-results{ position:absolute; top:100%; left:0; right:0; background:white; border:1px solid var(--border); border-radius:12px; margin-top:6px; box-shadow:var(--shadow-lg); max-height:50dvh; overflow-y:auto; z-index:50; display:none; -webkit-overflow-scrolling:touch; } .search-results.show{ display:block; } .search-item{ padding:10px 12px; border-bottom:1px solid #f1f5f9; cursor:pointer; display:flex; justify-content:space-between; gap:8px; } .toolbar-right{ display:flex; gap:6px; width:100%; } @media(min-width:640px){ .toolbar-right{ width:auto; } } .toolbar-right input{ flex:1; min-width:0; padding:10px 11px; border:1.5px solid var(--border); border-radius:10px; font-size:13px; } .btn{ padding:10px 14px; border:none; border-radius:10px; font-size:13px; font-weight:700; cursor:pointer; min-height:44px; display:inline-flex; align-items:center; justify-content:center; gap:6px; white-space:nowrap; touch-action:manipulation; } .btn-primary{ background:linear-gradient(135deg, var(--accent), #6366f1); color:white; } .btn-secondary{ background:white; border:1.5px solid var(--border); color:var(--text); } .btn-danger{ background:#fef2f2; border:1.5px solid #fecaca; color:#dc2626; } .btn-ghost{ background:transparent; color:var(--text-muted); }
.alert{ padding:12px 14px; border-radius:12px; font-size:13px; display:flex; gap:10px; border:1px solid; } .alert-success{ background:#f0fdf4; border-color:#bbf7d0; color:#166534; } .alert-error{ background:#fef2f2; border-color:#fecaca; color:#991b1b; }
.table-card{ background:white; border:1px solid var(--border); border-radius:14px; box-shadow:var(--shadow-lg); overflow:hidden; display:flex; flex-direction:column; flex:1; min-width:0; } .table-header{ padding:10px 14px; border-bottom:1px solid var(--border-light); display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; background:linear-gradient(135deg, #f0f7ff 0%, #eef6ff 100%); } .table-header h3{ margin:0; font-size:12.5px; font-weight:800; color:var(--primary); } .table-wrapper{ overflow:auto; flex:1; -webkit-overflow-scrolling:touch; overscroll-behavior:contain; } table{ width:100%; border-collapse:collapse; min-width:680px; } @media(max-width:767px){ table{ min-width:600px; } } th{ background:linear-gradient(to bottom, #f1f7ff, #e8f0ff); color:#334155; font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.06em; padding:10px 10px; text-align:left; position:sticky; top:0; z-index:5; border-bottom:1.5px solid #cbd5e1; white-space:nowrap; } td{ padding:10px; font-size:12.5px; border-bottom:1px solid #eef2f7; } tr:hover td{ background:#eff6ff !important; } .badge{ display:inline-flex; padding:3px 8px; border-radius:20px; font-size:10.5px; font-weight:700; white-space:nowrap; } .badge-code{ background:#0f172a; color:white; font-family:ui-monospace, monospace; } .badge-um{ background:#e0e7ff; color:#4338ca; } .badge-iva{ background:#fef3c7; color:#92400e; } .actions-cell{ display:flex; gap:4px; } .btn-icon{ width:34px; height:34px; border-radius:8px; border:1px solid var(--border); background:white; display:flex; align-items:center; justify-content:center; cursor:pointer; flex-shrink:0; }
/* MODAL FIX - SEMPRE CENTRATA, PULSANTI VISIBILI */
.modal{ display:none; position:fixed; inset:0; width:100%; height:100%; background:rgba(15,23,42,0.65); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); z-index:1000; align-items:center; justify-content:center; padding:12px; padding-bottom:max(12px, env(safe-area-inset-bottom, 0px)); overscroll-behavior:contain; }
.modal.show{ display:flex; }
.modal-box{ background:white; width:100%; max-width:760px; max-height:min(90vh, 90dvh); max-height:min(90svh, calc(100dvh - 24px)); height:auto; border-radius:16px; box-shadow:0 20px 60px rgba(0,0,0,.35); display:flex; flex-direction:column; overflow:hidden; animation:modalIn .25s cubic-bezier(.32,.72,0,1); margin:auto; }
@keyframes modalIn{ from{ opacity:0; transform:translateY(12px) scale(.97); } to{ opacity:1; transform:translateY(0) scale(1); } }
.modal-header{ padding:14px 16px; background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%); color:white; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-shrink:0; } .modal-header h2{ margin:0; font-size:14px; font-weight:700; } .modal-close{ background:rgba(255,255,255,.12); border:1px solid rgba(255,255,255,.2); color:white; width:36px; height:36px; border-radius:10px; cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0; }
.modal-body{ padding:14px 16px; overflow-y:auto; overflow-x:hidden; flex:1 1 auto; min-height:0; background:linear-gradient(to bottom,#ffffff,#fbfdff); -webkit-overflow-scrolling:touch; overscroll-behavior:contain; }
.form-grid{ display:grid; grid-template-columns:1fr; gap:12px; } @media(min-width:640px){ .form-grid{ grid-template-columns:1fr 1.6fr; } } .form-row{ display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-top:12px; } @media(min-width:640px){ .form-row{ grid-template-columns:1fr 1fr 80px 80px; } } .form-group{ display:flex; flex-direction:column; gap:5px; background:rgba(248,251,255,.8); border:1px solid #e6eef7; border-radius:10px; padding:8px 10px 10px; } .form-group:focus-within{ background:white; border-color:#93c5fd; box-shadow:0 0 0 3px rgba(59,130,246,.08); } .form-group label{ font-size:10px; font-weight:800; text-transform:uppercase; letter-spacing:.06em; color:#1e293b; } .form-group input{ padding:11px 10px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:16px; font-weight:600; background:white; outline:none; width:100%; min-height:44px; } @media(min-width:640px){ .form-group input{ font-size:14px; min-height:42px; } }
.modal-footer{ padding:12px 16px; padding-bottom:calc(12px + env(safe-area-inset-bottom, 0px)); background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center; gap:10px; flex-shrink:0; flex-grow:0; position:relative; width:100%; z-index:2; } .modal-footer .btn{ min-height:48px; flex:1; } @media(min-width:640px){ .modal-footer .btn{ flex:0 0 auto; min-width:110px; min-height:44px; } } .modal-footer-right{ display:flex; gap:8px; flex:1; } @media(min-width:640px){ .modal-footer-right{ flex:0 0 auto; } }
#articoloForm{ display:flex; flex-direction:column; flex:1 1 auto; min-height:0; overflow:hidden; }
#importModal{ z-index:1100; } #importModal .modal-box{ max-width:1100px; } #spin{ display:inline-block; width:14px; height:14px; border:2px solid #4f46e5; border-top-color:transparent; border-radius:50%; animation:spin .8s linear infinite; } @keyframes spin{ to{transform:rotate(360deg)} }


/* SENIOR FIX DESKTOP - PAGINA NON SCROLLABILE, SOLO TABELLA SCROLLABILE */
@media screen and (min-width: 1024px) {
    html, body {
        height: 100vh !important;
        height: 100dvh !important;
        overflow: hidden !important;
        margin: 0 !important;
        padding: 0 !important;
    }
    body {
        display: flex !important;
        flex-direction: column !important;
    }
    .header {
        flex: 0 0 auto !important;
        position: relative !important;
        top: auto !important;
    }
    .container {
        flex: 1 1 auto !important;
        min-height: 0 !important;
        height: calc(100vh - 60px) !important;
        height: calc(100dvh - 60px) !important;
        max-height: calc(100vh - 60px) !important;
        max-height: calc(100dvh - 60px) !important;
        overflow: hidden !important;
        display: flex !important;
        flex-direction: column !important;
        padding-bottom: 12px !important;
        gap: 10px !important;
    }
    .toolbar {
        flex: 0 0 auto !important;
    }
    .alert {
        flex: 0 0 auto !important;
    }
    .table-card {
        flex: 1 1 auto !important;
        min-height: 0 !important;
        height: auto !important;
        max-height: none !important;
        overflow: hidden !important;
        display: flex !important;
        flex-direction: column !important;
    }
    .table-header {
        flex: 0 0 auto !important;
    }
    .table-wrapper {
        flex: 1 1 auto !important;
        min-height: 0 !important;
        height: auto !important;
        max-height: none !important;
        overflow: auto !important;
        overflow-x: auto !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        overscroll-behavior: contain !important;
    }
    table {
        min-width: 680px !important;
    }
    th {
        position: sticky !important;
        top: 0 !important;
        z-index: 5 !important;
    }
}
@media screen and (min-width: 1280px) {
    .container {
        height: calc(100vh - 62px) !important;
        height: calc(100dvh - 62px) !important;
        max-height: calc(100vh - 62px) !important;
        max-height: calc(100dvh - 62px) !important;
    }
}

/* SENIOR FIX MOBILE RESPONSIVE - PORTRAIT + LANDSCAPE - TABELLA SCROLLABILE VERTICALE E ORIZZONTALE */
@media screen and (max-width: 767px) {
    /* Container e header mobile portrait */
    .container { padding: 8px 10px 16px !important; gap: 8px !important; }
    .header { padding: 10px 12px !important; }
    .header h1 { font-size: 14px !important; }
    .toolbar { gap: 6px !important; }
    .toolbar-right { flex-direction: column !important; }
    .toolbar-right input { width: 100% !important; }
    
    /* Table card portrait - scrollabile verticale e orizzontale */
    .table-card {
        max-height: 70vh !important;
        max-height: 70dvh !important;
        display: flex !important;
        flex-direction: column !important;
        overflow: hidden !important;
    }
    .table-header { padding: 8px 12px !important; }
    .table-header h3 { font-size: 11px !important; }
    .table-wrapper {
        flex: 1 1 auto !important;
        overflow: auto !important;
        overflow-x: auto !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        overscroll-behavior: contain !important;
        max-height: 65vh !important;
        max-height: 65dvh !important;
        display: block !important;
    }
    table {
        min-width: 700px !important;
        font-size: 12px !important;
    }
    th {
        padding: 8px 6px !important;
        font-size: 9px !important;
        position: sticky !important;
        top: 0 !important;
        z-index: 5 !important;
        white-space: nowrap !important;
    }
    td {
        padding: 8px 6px !important;
        font-size: 11px !important;
        white-space: nowrap !important;
    }
    td:nth-child(2) div { max-width: 120px !important; font-size: 11px !important; }
    
    /* Modal portrait - scrollabile */
    .modal { padding: 8px !important; }
    .modal-box { max-width: 98% !important; width: 98% !important; max-height: 94vh !important; max-height: 94dvh !important; }
    .modal-body { overflow-y: auto !important; -webkit-overflow-scrolling: touch !important; }
    .form-grid { grid-template-columns: 1fr !important; }
    .form-row { grid-template-columns: 1fr 1fr !important; gap: 8px !important; }
}

@media screen and (max-width: 926px) and (orientation: landscape) {
    /* Mobile landscape - iPhone/Android girati */
    .container { padding: 6px 8px 12px !important; gap: 6px !important; }
    .header { padding: 8px 10px !important; }
    .header h1 { font-size: 13px !important; }
    .toolbar { flex-direction: row !important; flex-wrap: wrap !important; gap: 6px !important; }
    .toolbar-left { flex: 1 1 60% !important; }
    .toolbar-right { flex: 1 1 35% !important; width: auto !important; flex-direction: row !important; }
    .toolbar-right input { font-size: 12px !important; padding: 8px 10px !important; }
    .btn { min-height: 36px !important; padding: 8px 12px !important; font-size: 12px !important; }
    
    /* Table card landscape - scrollabile verticale e orizzontale, altezza ridotta */
    .table-card {
        max-height: 60vh !important;
        max-height: 60dvh !important;
        max-height: calc(100vh - 140px) !important;
        max-height: calc(100dvh - 140px) !important;
        display: flex !important;
        flex-direction: column !important;
        overflow: hidden !important;
    }
    .table-header { padding: 6px 10px !important; }
    .table-header h3 { font-size: 10px !important; }
    .table-wrapper {
        flex: 1 1 auto !important;
        overflow: auto !important;
        overflow-x: auto !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        overscroll-behavior: contain !important;
        max-height: 55vh !important;
        max-height: 55dvh !important;
        max-height: calc(100vh - 140px) !important;
        max-height: calc(100dvh - 140px) !important;
        display: block !important;
    }
    table {
        min-width: 700px !important;
        font-size: 11px !important;
    }
    th {
        padding: 6px 4px !important;
        font-size: 8px !important;
        position: sticky !important;
        top: 0 !important;
        z-index: 5 !important;
    }
    td {
        padding: 6px 4px !important;
        font-size: 10px !important;
    }
    
    /* Modal landscape */
    .modal { padding: 4px !important; }
    .modal-box { max-width: 92% !important; width: 92% !important; max-height: 96vh !important; max-height: 96dvh !important; }
    .modal-header { padding: 10px 14px !important; }
    .modal-body { padding: 12px !important; overflow-y: auto !important; }
    .modal-footer { padding: 8px 12px !important; }
}

@media screen and (max-height: 500px) and (orientation: landscape) {
    /* Extra compatto per landscape molto basso */
    .container { padding: 4px 6px 8px !important; gap: 4px !important; }
    .header { padding: 6px 8px !important; }
    .table-card {
        max-height: 50vh !important;
        max-height: 50dvh !important;
        max-height: calc(100vh - 100px) !important;
    }
    .table-wrapper {
        max-height: 45vh !important;
        max-height: 45dvh !important;
        max-height: calc(100vh - 100px) !important;
    }
    table { font-size: 10px !important; min-width: 600px !important; }
    th { padding: 4px 3px !important; font-size: 7px !important; }
    td { padding: 4px 3px !important; font-size: 9px !important; }
    .modal-box { max-height: 98vh !important; max-height: 98dvh !important; }
}

@media screen and (min-width: 768px) and (max-width: 1024px) {
    /* Tablet 9" - 10" */
    .container { padding: 12px 14px !important; }
    .table-card {
        max-height: 70vh !important;
        max-height: 70dvh !important;
        max-height: calc(100vh - 200px) !important;
    }
    .table-wrapper {
        overflow: auto !important;
        overflow-x: auto !important;
        overflow-y: auto !important;
        -webkit-overflow-scrolling: touch !important;
        max-height: 65vh !important;
        max-height: 65dvh !important;
        display: block !important;
    }
    table { min-width: 700px !important; }
    th { position: sticky !important; top: 0 !important; z-index: 5 !important; }
}

@media screen and (min-width: 768px) and (max-width: 1366px) and (orientation: landscape) {
    /* Tablet landscape 9" - 13" */
    .table-card {
        max-height: 65vh !important;
        max-height: 65dvh !important;
        max-height: calc(100vh - 180px) !important;
    }
    .table-wrapper {
        max-height: 60vh !important;
        max-height: 60dvh !important;
        max-height: calc(100vh - 180px) !important;
        overflow: auto !important;
        -webkit-overflow-scrolling: touch !important;
    }
}


/* TOAST ASSET BLOCCO - SENIOR ADDON */
#toast-container{position:fixed;top:20px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:10px;pointer-events:none}
.toast{pointer-events:auto;min-width:280px;max-width:420px;padding:14px 16px;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.2);font-size:13px;font-weight:600;display:flex;align-items:center;gap:10px;animation:toastIn .35s cubic-bezier(.32,.72,0,1);border:1px solid}
.toast-error{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.toast-success{background:#f0fdf4;border-color:#bbf7d0;color:#166534}
@keyframes toastIn{from{transform:translateX(100%);opacity:0}to{transform:translateX(0);opacity:1}}
@keyframes toastOut{from{transform:translateX(0);opacity:1}to{transform:translateX(100%);opacity:0}}

</style></head><body>
<div class="header"><div class="header-left"><div class="header-logo">A</div><div style="min-width:0;"><h1>Articoli</h1><div class="header-sub"><?= $totali ?> articoli</div></div></div><div class="header-right"><button class="btn-header primary" onclick="apriNuovoArticoloModal()">➕ Nuovo</button><button class="btn-header success" onclick="apriImportModal()">📥 Import</button><?php if ($mostraFatturePa): ?><button class="btn-header" style="background:linear-gradient(135deg,#7c3aed,#4f46e5);border-color:#7c3aed" onclick="apriFatturePaModal()">🧾 Fatture PA</button><?php endif; ?></div></div>
<div class="container">
<?php if ($msg && $msg_type !== 'toast_block'): ?><div class="alert <?= $msg_type === 'success' ? 'alert-success' : 'alert-error' ?>"><?= $msg_type==='success'?'✓':'⚠' ?> <span><?= $msg ?></span></div><?php endif; ?>
<div class="toolbar"><div class="toolbar-left"><div class="search-wrapper"><div class="search-box"><span class="search-icon">🔍</span><input type="text" id="liveSearch" placeholder="Cerca codice o descrizione..." autocomplete="off" oninput="liveSearch(this.value)"></div><div id="liveResults" class="search-results"></div></div></div><div class="toolbar-right"><form method="GET" style="display:flex; gap:6px; flex:1;"><input type="text" name="q" value="<?= esc($q) ?>" placeholder="Filtra..." style="flex:1;"><button class="btn btn-secondary" type="submit">Filtra</button><?php if ($q): ?><a href="articoli.php" class="btn btn-ghost">✕</a><?php endif; ?></form></div></div>
<div class="table-card"><div class="table-header"><h3>📋 Elenco (<?= $totali ?>)</h3><div style="font-size:10px; color:var(--text-muted);">Tocca per modificare</div></div><div class="table-wrapper"><?php if (empty($articoli)): ?><div style="padding:40px 16px; text-align:center;"><div style="font-size:24px;">📦</div><div style="font-weight:700;">Nessun articolo</div><button class="btn btn-primary" style="margin-top:10px;" onclick="apriNuovoArticoloModal()">➕ Nuovo Articolo</button></div><?php else: ?><table><thead><tr><th>Codice</th><th>Descrizione</th><th style="text-align:right;">Costo</th><th style="text-align:right;">Listino</th><th>UM</th><th>IVA</th><th>Margine</th><th>Azioni</th></tr></thead><tbody><?php foreach ($articoli as $art): $marg = floatval($art['costo'])>0 ? ((floatval($art['listino'])-floatval($art['costo']))/floatval($art['costo'])*100) : (floatval($art['listino'])>0?100:0); $marg_color = $marg>=30 ? '#10b981' : ($marg>=10 ? '#f59e0b' : '#ef4444'); ?><tr data-id="<?= $art['id'] ?>" data-codice="<?= esc($art['codice']) ?>" data-descrizione="<?= esc($art['descrizione']) ?>" data-costo="<?= esc($art['costo']) ?>" data-listino="<?= esc($art['listino']) ?>" data-um="<?= esc($art['um']) ?>" data-iva="<?= esc($art['iva']) ?>" onclick="apriEditModalFromRow(this)"><td><span class="badge badge-code"><?= esc($art['codice']) ?></span></td><td><div style="font-weight:600; font-size:12.5px; max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"><?= esc($art['descrizione']) ?></div></td><td style="text-align:right;">€ <?= number_format(floatval($art['costo']),3,',','.') ?></td><td style="text-align:right; font-weight:700;">€ <?= number_format(floatval($art['listino']),3,',','.') ?></td><td><span class="badge badge-um"><?= esc($art['um']) ?></span></td><td><span class="badge badge-iva"><?= esc($art['iva']) ?></span></td><td><span style="font-weight:700; color:<?= $marg_color ?>; font-size:11px;"><?= number_format($marg,1,',','.') ?></span></td><td><div class="actions-cell"><button class="btn-icon" onclick="event.stopPropagation(); apriEditModalFromRow(this.closest('tr'))">✏️</button><button class="btn-icon" onclick="event.stopPropagation(); deleteArticolo(<?= $art['id'] ?>, '<?= esc($art['codice']) ?>')">🗑️</button></div></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></div></div></div>
<div id="articoloModal" class="modal"><div class="modal-box"><div class="modal-header"><h2 id="modalTitle">📝 Nuovo Articolo</h2><button class="modal-close" onclick="chiudiArticoloModal()">✕</button></div><form method="POST" id="articoloForm" style="display:flex; flex-direction:column; flex:1; min-height:0;"><input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>"><input type="hidden" name="azione" value="salva"><input type="hidden" name="id" id="field_id" value=""><div class="modal-body"><div class="form-grid"><div class="form-group"><label>Codice *</label><input type="text" name="codice" id="field_codice" maxlength="20" required placeholder="ART001" oninput="this.value=this.value.toUpperCase()" style="font-family:ui-monospace,monospace;"></div><div class="form-group"><label>Descrizione *</label><input type="text" name="descrizione" id="field_descrizione" maxlength="80" required placeholder="Descrizione..."></div></div><div class="form-row"><div class="form-group"><label>Costo</label><input type="number" name="costo" id="field_costo" step="0.001" min="0" value="0.000" inputmode="decimal"></div><div class="form-group"><label>Listino</label><input type="number" name="listino" id="field_listino" step="0.001" min="0" value="0.000" inputmode="decimal"></div><div class="form-group"><label>UM</label><input type="text" name="um" id="field_um" maxlength="3" value="PZ" oninput="this.value=this.value.toUpperCase()"></div><div class="form-group"><label>IVA</label><input type="number" name="iva" id="field_iva" min="0" max="999" step="1" value="22" inputmode="numeric"></div></div><div id="modalInfo" style="margin-top:12px; padding:10px 12px; background:#f0f7ff; border:1px solid #bfdbfe; border-radius:10px; font-size:11px; color:#1e40af; display:none;"></div></div><div class="modal-footer"><button type="button" class="btn btn-danger" id="btnEliminaModal" style="display:none;" onclick="confermaEliminaModal()">🗑️ Elimina</button><div class="modal-footer-right"><button type="button" class="btn btn-secondary" onclick="chiudiArticoloModal()">Annulla</button><button type="submit" class="btn btn-primary" id="btnSalvaModal">💾 Salva</button></div></div></form></div></div>

<div id="confirmDeleteModal" class="modal" style="z-index:1200;">
  <div class="modal-box" style="max-width:420px;">
    <div class="modal-header"><h2>Conferma eliminazione</h2><button class="modal-close" onclick="chiudiConfermaDelete()">✕</button></div>
    <div class="modal-body" style="padding:20px 16px;">
      <div id="confirmDeleteText" style="font-size:14px;font-weight:600;">Eliminare articolo?</div>
      <div style="margin-top:8px;font-size:12px;color:#64748b;">Azione irreversibile</div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-secondary" onclick="chiudiConfermaDelete()">Annulla</button>
      <button class="btn btn-danger" onclick="eseguiDeleteConfermato()">🗑️ Elimina</button>
    </div>
  </div>
</div>

<form id="deleteForm" method="POST" style="display:none;"><input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>"><input type="hidden" name="azione" value="elimina"><input type="hidden" name="id" id="delete_id"></form>
<div id="importModal" class="modal" style="z-index:1100;"><div class="modal-box" style="max-width:1100px;"><div class="modal-header" style="background:linear-gradient(135deg,#4f46e5,#7c3aed);"><h2>📥 Importa XLS</h2><button class="modal-close" onclick="chiudiImportModal()">✕</button></div><div id="importStatus" style="padding:10px 16px; background:#f8fafc; border-bottom:1px solid #e2e8f0; font-size:12px; flex-shrink:0;">Pronto</div><div style="flex:1; overflow:auto; background:white; min-height:0;"><iframe id="importFrame" src="about:blank" style="width:100%; height:100%; min-height:50vh; min-height:50dvh; border:none;"></iframe></div><div class="modal-footer"><div style="font-size:11px; color:#64748b;">ARTICOLI.XLS • parser puro</div><div class="modal-footer-right"><button class="btn btn-secondary" onclick="chiudiImportModal()">Chiudi</button><button class="btn btn-primary" onclick="eseguiImport()" id="btnEseguiImport">▶️ Avvia Import</button></div></div></div></div>
<div id="fatturePaModal" class="modal" style="z-index:1150;"><div class="modal-box" style="max-width:1100px;"><div class="modal-header" style="background:linear-gradient(135deg,#7c3aed,#4f46e5);"><h2>🧾 Fatture PA</h2><button class="modal-close" onclick="chiudiFatturePaModal()">✕</button></div><div style="flex:1; overflow:auto; background:white; min-height:0;"><iframe id="fatturePaFrame" src="about:blank" style="width:100%; height:100%; min-height:70vh; min-height:70dvh; border:none;"></iframe></div><div class="modal-footer"><div style="font-size:11px; color:#64748b;">Fattura Elettronica PA • elenco documenti</div><div class="modal-footer-right"><button class="btn btn-secondary" onclick="chiudiFatturePaModal()">Chiudi</button></div></div></div></div>
<script>
let liveTimeout=null;
function liveSearch(term){ const box=document.getElementById('liveResults'); term=term.trim(); if(term.length<1){ box.classList.remove('show'); box.innerHTML=''; return; } clearTimeout(liveTimeout); liveTimeout=setTimeout(()=>{ fetch('articoli.php?ajax=search&term='+encodeURIComponent(term)).then(r=>r.json()).then(data=>{ if(!Array.isArray(data)||!data.length){ box.innerHTML='<div style="padding:16px; text-align:center; color:#64748b; font-size:12px;">Nessun risultato</div>'; box.classList.add('show'); return; } let html=''; data.forEach(row=>{ html+=`<div class="search-item" onclick="apriEditModalById(${row.id})"><div><div style="font-weight:700; font-size:12px;">${escapeHtml(row.codice)}</div><div style="font-size:11px;color:#64748b;">${escapeHtml(row.descrizione)}</div></div><div style="text-align:right;"><div style="font-size:10px; background:#f1f5f9; padding:3px 7px; border-radius:20px;">€ ${row.listino_fmt}</div><div style="font-size:9px;">${escapeHtml(row.um)} • ${row.iva}</div></div></div>`; }); box.innerHTML=html; box.classList.add('show'); }); },200); }
function escapeHtml(s){ return (s+'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
document.addEventListener('click', (e)=>{ const w=document.querySelector('.search-wrapper'); if(w && !w.contains(e.target)) document.getElementById('liveResults')?.classList.remove('show'); });
function apriNuovoArticoloModal(){ document.getElementById('field_id').value=''; document.getElementById('field_codice').value=''; document.getElementById('field_descrizione').value=''; document.getElementById('field_costo').value='0.000'; document.getElementById('field_listino').value='0.000'; document.getElementById('field_um').value='PZ'; document.getElementById('field_iva').value='22'; document.getElementById('modalTitle').textContent='📝 Nuovo Articolo'; document.getElementById('btnSalvaModal').textContent='💾 Salva'; document.getElementById('btnEliminaModal').style.display='none'; document.getElementById('modalInfo').style.display='none'; document.getElementById('articoloModal').classList.add('show'); document.body.style.overflow='hidden'; setTimeout(()=>document.getElementById('field_codice').focus(),150); history.replaceState(null,'','articoli.php'); }
function apriEditModalFromRow(tr){ apriEditModal({id:tr.dataset.id, codice:tr.dataset.codice, descrizione:tr.dataset.descrizione, costo:tr.dataset.costo, listino:tr.dataset.listino, um:tr.dataset.um, iva:tr.dataset.iva}); }
function apriEditModalById(id){ fetch('articoli.php?ajax=get&id='+id).then(r=>r.json()).then(d=>{ if(d) apriEditModal(d); }); }
function apriEditModal(data){ document.getElementById('field_id').value=data.id||''; document.getElementById('field_codice').value=data.codice||''; document.getElementById('field_descrizione').value=data.descrizione||''; document.getElementById('field_costo').value=parseFloat(data.costo||0).toFixed(3); document.getElementById('field_listino').value=parseFloat(data.listino||0).toFixed(3); document.getElementById('field_um').value=data.um||'PZ'; document.getElementById('field_iva').value=data.iva||22; document.getElementById('modalTitle').textContent='✏️ Modifica '+data.codice; document.getElementById('btnSalvaModal').textContent='💾 Aggiorna'; document.getElementById('btnEliminaModal').style.display='inline-flex'; const info=document.getElementById('modalInfo'); info.style.display='block'; info.textContent='📦 '+data.codice+' • ID '+data.id; document.getElementById('articoloModal').classList.add('show'); document.body.style.overflow='hidden'; }
function chiudiArticoloModal(){ document.getElementById('articoloModal').classList.remove('show'); document.body.style.overflow=''; history.replaceState(null,'','articoli.php'); }
function confermaEliminaModal(){ const id=document.getElementById('field_id').value; if(!id) return; mostraConfermaDelete(id, document.getElementById('field_codice').value || 'articolo'); }
function deleteArticolo(id,codice){ mostraConfermaDelete(id, codice); }
function mostraConfermaDelete(id, codice){
  const modal = document.getElementById('confirmDeleteModal');
  const txt = document.getElementById('confirmDeleteText');
  if(txt) txt.textContent = 'Eliminare ' + codice + '?';
  if(modal){
    modal.dataset.deleteId = id;
    modal.classList.add('show');
    document.body.style.overflow='hidden';
  }
}
function chiudiConfermaDelete(){
  const modal = document.getElementById('confirmDeleteModal');
  if(modal){ modal.classList.remove('show'); document.body.style.overflow=''; }
}
function eseguiDeleteConfermato(){
  const modal = document.getElementById('confirmDeleteModal');
  const id = modal ? modal.dataset.deleteId : '';
  if(!id) return;
  document.getElementById('delete_id').value=id;
  chiudiConfermaDelete();
  document.getElementById('deleteForm').submit();
}
document.querySelectorAll('#articoloModal input').forEach(inp=>{ inp.addEventListener('focus', ()=>{ setTimeout(()=>{ const body=document.querySelector('#articoloModal .modal-body'); if(body) body.scrollTop = body.scrollHeight; },300); }); });
document.addEventListener('keydown', e=>{ if(e.key==='Escape'){ document.getElementById('articoloModal').classList.remove('show'); document.getElementById('importModal').classList.remove('show'); var _fp=document.getElementById('fatturePaModal'); if(_fp){ _fp.classList.remove('show'); document.getElementById('fatturePaFrame').src='about:blank'; } document.body.style.overflow=''; } });
document.getElementById('articoloModal').addEventListener('click', e=>{ if(e.target===e.currentTarget) chiudiArticoloModal(); });
<?php if (!empty($edit_data) && !empty($edit_data['id'])): ?>document.addEventListener('DOMContentLoaded', ()=>{ apriEditModal({id:'<?= esc($edit_data['id']) ?>', codice:'<?= esc($edit_data['codice']) ?>', descrizione:`<?= esc($edit_data['descrizione']) ?>`, costo:'<?= esc($edit_data['costo']??0) ?>', listino:'<?= esc($edit_data['listino']??0) ?>', um:'<?= esc($edit_data['um']??'PZ') ?>', iva:'<?= esc($edit_data['iva']??22) ?>'}); });<?php endif; ?>
function apriImportModal(){ document.getElementById('importModal').classList.add('show'); document.body.style.overflow='hidden'; document.getElementById('importStatus').textContent='Pronto per importazione'; document.getElementById('importFrame').src='about:blank'; }
function apriFatturePaModal(){ document.getElementById('fatturePaModal').classList.add('show'); document.body.style.overflow='hidden'; document.getElementById('fatturePaFrame').src='fattura_pa.php'; }
function chiudiFatturePaModal(){ document.getElementById('fatturePaModal').classList.remove('show'); document.body.style.overflow=''; document.getElementById('fatturePaFrame').src='about:blank'; }
function chiudiImportModal(){ document.getElementById('importModal').classList.remove('show'); document.body.style.overflow=''; if(window._importFatto) location.reload(); }
function eseguiImport(){ const frame=document.getElementById('importFrame'), status=document.getElementById('importStatus'), btn=document.getElementById('btnEseguiImport'); status.innerHTML='Importazione... <span id="spin"></span>'; btn.disabled=true; frame.src='import_articoli_pure.php?_t='+Date.now(); frame.onload=()=>{ status.textContent='✅ Completato!'; btn.disabled=false; btn.textContent='🔄 Riesegui'; window._importFatto=true; }; }
document.getElementById('importModal').addEventListener('click', e=>{ if(e.target===e.currentTarget) chiudiImportModal(); });
document.getElementById('fatturePaModal').addEventListener('click', e=>{ if(e.target===e.currentTarget) chiudiFatturePaModal(); });
document.getElementById('confirmDeleteModal')?.addEventListener('click', e=>{ if(e.target===e.currentTarget) chiudiConfermaDelete(); });
let vh = window.innerHeight * 0.01; document.documentElement.style.setProperty('--vh', `${vh}px`); window.addEventListener('resize', ()=>{ document.getElementById('confirmDeleteModal')?.addEventListener('click', e=>{ if(e.target===e.currentTarget) chiudiConfermaDelete(); });
let vh = window.innerHeight * 0.01; document.documentElement.style.setProperty('--vh', `${vh}px`); });
</script>

<div id="toast-container"></div>
<script>
// TOAST SENIOR - non tocca altro
function showToast(msg, type){
  type = type || 'error';
  const c = document.getElementById('toast-container');
  if(!c) return;
  const t = document.createElement('div');
  t.className = 'toast toast-' + type;
  t.innerHTML = (type==='success'?'✓ ':'⛔ ') + '<span>'+msg+'</span>';
  c.appendChild(t);
  setTimeout(()=>{ t.style.animation='toastOut .3s forwards'; setTimeout(()=>t.remove(),300); }, 4500);
}
</script>


<?php if (!empty($msg)): ?>
<script>
document.addEventListener('DOMContentLoaded', function(){
  const msgType = <?= json_encode($msg_type) ?>;
  const msgText = <?= json_encode(strip_tags($msg)) ?>;
  if(msgType === 'toast_block' || msgType === 'error'){
    showToast(msgText, 'error');
  }
});
</script>
<?php endif; ?>

</body></html><?php ob_end_flush(); ?>
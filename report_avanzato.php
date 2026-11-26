<?php
/**
 * REPORT AVANZATO PRO - Visuale e Potente
 * File: report_avanzato.php - mettilo accanto a db.php e dettaglio_intervento.php
 * Drop-in replacement di report_avanzato.php: stessi parametri GET, stessa stampa, stesso backup, stesso modale.
 * Migliorie:
 *  - LEFT JOIN al posto di INNER JOIN: non perdi piu interventi senza cliente/tecnico/servizio
 *  VERSIONE 3.0 - 2026-11-09 - NESSUN onclick inline con dati PHP. Tutti gli handler via addEventListener + data-action. Dati JS via <script type="application/json"> con HEX.
 *  Se in View Source NON vedi 'VERSIONE 3.0', stai caricando un file vecchio / in cache.
 *  FIX 2026-11-09: chip cliente con data-cliente (niente piu JS inline con json_encode) + json_encode con HEX per nomi con apostrofi/virgolette/& 
 *  - KPI live, grafici cliccabili (anche per cliente), preset rapidi, filtri attivi a chip, ricerca live, vista tabella/card, export CSV, condividi vista
 *  - Stampa curata con KPI e intestazione
 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';
require __DIR__ . '/presenza.php';
// =========================================================
// SICUREZZA SERVER-SIDE - TUTTI I TECNICI LOGGATI
// 1) Devi essere loggato
// 2) Tecnico rivalidato dal DB a ogni richiesta, NON fidarsi di $_SESSION['is_admin']
// 3) Nessun fallback countAdmin==0 => tutti admin
// MODIFICA: prima era solo admin (abilitato=1), ora e per tutti i tecnici.
// L'admin resta riconosciuto per il badge, ma non blocca piu gli altri.
// Nascondere il link al report non basterebbe: chiunque potrebbe aprire report_avanzato.php direttamente.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$tecnicoIdReport = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$isAdminReport = false;
$tecnicoEsisteReport = false;
try {
    if ($tecnicoIdReport > 0 && isset($pdo)) {
        $stmtR = $pdo->prepare("SELECT id, nome, abilitato FROM tecnici WHERE id = :id");
        $stmtR->execute([':id' => $tecnicoIdReport]);
        $rowR = $stmtR->fetch(PDO::FETCH_ASSOC);
        if ($rowR) {
            $tecnicoEsisteReport = true;
            $isAdminReport = (int)($rowR['abilitato'] ?? 0) === 1;
        }
        $_SESSION['is_admin'] = $isAdminReport ? 1 : 0;
        $stmtR = null; $rowR = null;
    }
} catch (Throwable $e) {}
if (!$tecnicoEsisteReport) {
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Devi essere un tecnico registrato per vedere il report.</div>';
    exit;
}


// --- Testata: ragione sociale da azienda.json (solo per testata, il piè resta fisso) ---
$ragione_sociale_testata = '';
$azienda_file_testata = __DIR__ . '/azienda.json';
if (file_exists($azienda_file_testata)) {
    $azienda_data_testata = json_decode(file_get_contents($azienda_file_testata), true);
    if (is_array($azienda_data_testata) && !empty($azienda_data_testata['ragione_sociale'])) $ragione_sociale_testata = trim($azienda_data_testata['ragione_sociale']);
}

// --- BACKUP: stessa logica originale, ma con basename per sicurezza ---
if (isset($_GET['db']) && file_exists(__DIR__ . '/' . basename($_GET['db']))) {
    $db_file = __DIR__ . '/' . basename($_GET['db']);
    $pdo = new PDO("sqlite:" . $db_file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} elseif (isset($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) {
    $pdo = new PDO("sqlite:" . $_SESSION['db_in_uso']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
}
$pdo->exec("PRAGMA foreign_keys = ON;");
$interventi = [];

// --- PRESET RAPIDI (aggiuntivi, non rompono i filtri esistenti) ---
$preset = $_GET['preset'] ?? '';
if ($preset === 'oggi') { $_GET['data_da'] = $_GET['data_a'] = date('Y-m-d'); }
if ($preset === 'settimana') { $_GET['data_da'] = date('Y-m-d', strtotime('monday this week')); $_GET['data_a'] = date('Y-m-d', strtotime('sunday this week')); }
if ($preset === 'mese') { $_GET['data_da'] = date('Y-m-01'); $_GET['data_a'] = date('Y-m-t'); }
if ($preset === 'aperti') { $_GET['stato'] = '0'; }
if ($preset === 'fatturare') { $_GET['fatturabile'] = '1'; }
if ($preset === 'risolti') { $_GET['stato'] = '1'; }

// --- FILTRI: stessi nomi di prima ---
$filtro_cliente_txt = $_GET['cliente_search'] ?? '';
$filtro_tecnico     = $_GET['tecnico_id'] ?? '';
$filtro_tipo        = $_GET['tipo_id'] ?? '';
$filtro_servizio    = $_GET['servizio_id'] ?? '';
$filtro_stato       = $_GET['stato'] ?? '';
$filtro_fatturabile = $_GET['fatturabile'] ?? '';
$data_da            = $_GET['data_da'] ?? '';
$data_a             = $_GET['data_a'] ?? '';
$mostra_orario      = isset($_GET['mostra_orario']) ? $_GET['mostra_orario'] : '0';
$vista              = $_GET['vista'] ?? 'tabella';

$clienti_list = $pdo->query("SELECT ragione_sociale FROM clienti ORDER BY ragione_sociale")->fetchAll();
$tecnici      = $pdo->query("SELECT id, nome FROM tecnici ORDER BY nome")->fetchAll();
$tipi         = $pdo->query("SELECT id, tipo FROM tipi_intervento ORDER BY tipo")->fetchAll();
$servizi      = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll();

// Mappa nome -> id per grafici cliccabili
$map_tecnico = []; foreach ($tecnici as $t) $map_tecnico[$t['nome']] = $t['id'];
$map_servizio = []; foreach ($servizi as $s) $map_servizio[$s['nome_servizio']] = $s['id'];
$map_tipo = []; foreach ($tipi as $tp) $map_tipo[$tp['tipo']] = $tp['id'];

// --- QUERY: LEFT JOIN, non perdi righe ---
$sql = "SELECT i.*, c.ragione_sociale, t.nome as tecnico, s.nome_servizio, ti.tipo
        FROM interventi i
        LEFT JOIN clienti c ON i.cliente_id = c.id
        LEFT JOIN tecnici t ON i.tecnico_id = t.id
        LEFT JOIN servizi s ON i.servizio_id = s.id
        LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id
        WHERE 1=1";
$params = [];
if ($filtro_cliente_txt) { $sql .= " AND c.ragione_sociale LIKE ?"; $params[] = "%" . $filtro_cliente_txt . "%"; }
if ($filtro_tecnico)     { $sql .= " AND i.tecnico_id = ?";  $params[] = (int)$filtro_tecnico; }
if ($filtro_tipo)        { $sql .= " AND i.tipo_id = ?";     $params[] = (int)$filtro_tipo; }
if ($filtro_servizio)    { $sql .= " AND i.servizio_id = ?"; $params[] = (int)$filtro_servizio; }
if ($filtro_stato !== '') { $sql .= " AND i.risolto = ?";    $params[] = (int)$filtro_stato; }
if ($filtro_fatturabile !== '') { $sql .= " AND i.da_fatturare = ?"; $params[] = (int)$filtro_fatturabile; }
if ($data_da)            { $sql .= " AND DATE(i.data_intervento) >= ?"; $params[] = $data_da; }
if ($data_a)             { $sql .= " AND DATE(i.data_intervento) <= ?"; $params[] = $data_a; }
$sql .= " ORDER BY i.data_intervento DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$interventi = $stmt->fetchAll();

// --- AGGREGATI per KPI e grafici (dal set gia filtrato) ---
$stati_map = [0=>'Aperto', 1=>'Risolto', 2=>'Sospeso', 3=>'Annullato', 4=>'Rimandato', 5=>'Fatturato'];
$tot_interventi = count($interventi);
$tot_ore = 0.0; $tot_costo = 0.0; $cnt_risolti = 0; $cnt_aperti = 0; $cnt_fatt = 0; $cnt_fatt_si = 0;
$per_tecnico = []; $per_servizio = []; $per_tipo = []; $per_stato = []; $per_mese = []; $per_cliente = [];
foreach ($interventi as $r) {
    $tot_ore += (float)($r['ore_da_fatturare'] ?? 0);
    $tot_costo += (float)($r['costo'] ?? 0);
    $st = (int)($r['risolto'] ?? 0);
    if ($st === 1) $cnt_risolti++;
    if ($st === 0) $cnt_aperti++;
    if (!empty($r['da_fatturare'])) $cnt_fatt_si++;
    $tec = $r['tecnico'] ?: 'Senza tecnico';
    $ser = $r['nome_servizio'] ?: 'Senza servizio';
    $tip = $r['tipo'] ?: 'Senza tipo';
    $sta = $stati_map[$st] ?? 'N/D';
    $mese = $r['data_intervento'] ? substr($r['data_intervento'], 0, 7) : 'Senza data';
    $cli = $r['ragione_sociale'] ?: 'Senza cliente';
    $per_tecnico[$tec] = ($per_tecnico[$tec] ?? 0) + 1;
    $per_servizio[$ser] = ['n'=>($per_servizio[$ser]['n'] ?? 0)+1, 'costo'=>($per_servizio[$ser]['costo'] ?? 0)+(float)($r['costo']??0)];
    $per_tipo[$tip] = ($per_tipo[$tip] ?? 0) + 1;
    $per_stato[$sta] = ($per_stato[$sta] ?? 0) + 1;
    $per_mese[$mese] = ($per_mese[$mese] ?? 0) + 1;
    $per_cliente[$cli] = ['n'=>($per_cliente[$cli]['n'] ?? 0)+1, 'costo'=>($per_cliente[$cli]['costo'] ?? 0)+(float)($r['costo']??0), 'ore'=>($per_cliente[$cli]['ore'] ?? 0)+(float)($r['ore_da_fatturare']??0)];
}
arsort($per_tecnico); arsort($per_tipo); ksort($per_mese); arsort($per_stato);
uasort($per_cliente, fn($a,$b)=>$b['n']<=>$a['n']);
$per_cliente_top = array_slice($per_cliente, 0, 8, true);
$perc_risolti = $tot_interventi ? round($cnt_risolti / $tot_interventi * 100) : 0;
$media_ore = $tot_interventi ? $tot_ore / $tot_interventi : 0;
$media_costo = $tot_interventi ? $tot_costo / $tot_interventi : 0;
// Filtri attivi per chip
$filtri_attivi = [];
if ($data_da || $data_a) $filtri_attivi[] = ['label'=>'Periodo: '.($data_da?:'...').' - '.($data_a?:'...'), 'key'=>'data'];
if ($filtro_cliente_txt) $filtri_attivi[] = ['label'=>'Cliente contiene: '.$filtro_cliente_txt, 'key'=>'cliente_search'];
if ($filtro_tecnico) { $n = ''; foreach($tecnici as $t) if((string)$t['id']===(string)$filtro_tecnico) $n=$t['nome']; $filtri_attivi[]=['label'=>'Tecnico: '.$n,'key'=>'tecnico_id']; }
if ($filtro_servizio) { $n=''; foreach($servizi as $s) if((string)$s['id']===(string)$filtro_servizio) $n=$s['nome_servizio']; $filtri_attivi[]=['label'=>'Servizio: '.$n,'key'=>'servizio_id']; }
if ($filtro_tipo) { $n=''; foreach($tipi as $tp) if((string)$tp['id']===(string)$filtro_tipo) $n=$tp['tipo']; $filtri_attivi[]=['label'=>'Modalita: '.$n,'key'=>'tipo_id']; }
if ($filtro_stato!=='') $filtri_attivi[]=['label'=>'Stato: '.($stati_map[(int)$filtro_stato]??$filtro_stato),'key'=>'stato'];
if ($filtro_fatturabile!=='') $filtri_attivi[]=['label'=>'Fattura: '.($filtro_fatturabile==='1'?'Si':'No'),'key'=>'fatturabile'];
$base_url = 'report_avanzato.php' . (isset($_GET['db']) ? '?db='.urlencode($_GET['db']) : '');
function url_senza($base, $remove_keys) {
    $q = $_GET; foreach($remove_keys as $k) unset($q[$k]); unset($q['preset']);
    $qs = http_build_query($q); return 'report_avanzato.php' . ($qs ? '?'.$qs : '');
}
?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Report Interventi</title>
<!-- REPORT PRO FIX GRAFFA v3.1 - 2026-11-09 - SE VEDI QUESTO COMMENTO IN VIEW SOURCE, STAI CARICANDO IL FILE NUOVO -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<style>
:root{--bg:#f1f4fa;--card:#fff;--ink:#111827;--muted:#6b7280;--line:#e5e7eb;--brand:#0f6fff;--brand2:#7c3aed;--ok:#059669;--warn:#d97706;--danger:#dc2626;--radius:16px}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,Segoe UI,Roboto,Arial,sans-serif;background:var(--bg);color:var(--ink);padding:0}
a{color:var(--brand)}
.topbar{background:linear-gradient(135deg,#0f172a 0%,#0f6fff 60%,#7c3aed 100%);color:#fff;padding:20px 20px 16px;position:sticky;top:0;z-index:30}
.topbar-inner{max-width:1320px;margin:0 auto;display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap}
.topbar h1{margin:0;font-size:26px;letter-spacing:-.5px}.topbar p{margin:6px 0 0;color:#c7d2fe;font-size:13.5px}
.top-actions{margin-left:auto;display:flex;gap:8px;flex-wrap:wrap}
.btn{border:0;border-radius:11px;padding:11px 15px;font-weight:800;cursor:pointer;font-size:13.5px}.btn-w{background:#fff;color:#111827}.btn-p{background:#0f6fff;color:#fff}.btn-g{background:#eef2ff;color:#111827}.btn-ok{background:#059669;color:#fff}.btn-dark{background:#111827;color:#fff}
.wrap{max-width:1320px;margin:0 auto;padding:18px 16px 40px}
.kpis{display:grid;grid-template-columns:repeat(6,1fr);gap:12px}@media(max-width:1100px){.kpis{grid-template-columns:repeat(3,1fr)}}@media(max-width:640px){.kpis{grid-template-columns:1fr 1fr}}
.kpi{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:16px;box-shadow:0 4px 16px rgba(0,0,0,.05);position:relative;overflow:hidden}
.kpi:before{content:"";position:absolute;left:0;top:0;bottom:0;width:5px;background:var(--c,#0f6fff)}
.kpi small{color:var(--muted);font-weight:800;text-transform:uppercase;letter-spacing:.6px;font-size:11px}.kpi b{font-size:30px;display:block;margin:6px 0 2px;letter-spacing:-1px}.kpi span{color:var(--muted);font-size:12.5px}.kpi .bar{height:6px;background:#eef2ff;border-radius:999px;margin-top:10px;overflow:hidden}.kpi .bar i{display:block;height:100%;background:var(--c,#0f6fff)}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--radius);padding:18px;box-shadow:0 4px 16px rgba(0,0,0,.04);margin-bottom:14px}
.card h2{font-size:16px;margin:0 0 4px}.hint{color:var(--muted);font-size:13px;margin:0 0 12px;line-height:1.5}
.charts{display:grid;grid-template-columns:1.2fr .8fr 1fr;gap:14px}@media(max-width:1000px){.charts{grid-template-columns:1fr}}
.charts2{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:800px){.charts2{grid-template-columns:1fr}}
canvas{max-height:240px;width:100%}
.preset{display:flex;gap:8px;flex-wrap:wrap}.preset a,.preset button{border:1px solid var(--line);background:#fff;border-radius:999px;padding:8px 13px;cursor:pointer;font-size:13px;font-weight:700;text-decoration:none;color:var(--ink)}.preset a.on,.preset button.on{background:#0f172a;color:#fff;border-color:#0f172a}
.filtri{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}@media(max-width:900px){.filtri{grid-template-columns:1fr 1fr}}@media(max-width:560px){.filtri{grid-template-columns:1fr}}
select,input[type=text],input[type=date]{width:100%;padding:11px 12px;border:1px solid var(--line);border-radius:10px;font-size:14px;background:#fff}
label{font-size:11px;font-weight:800;color:#374151;text-transform:uppercase;letter-spacing:.5px}
.chip{display:inline-flex;gap:6px;align-items:center;background:#eef2ff;border:1px solid #c7d2fe;border-radius:999px;padding:6px 8px 6px 11px;font-size:12.5px;margin:4px 4px 0 0}.chip a{color:#1e40af;text-decoration:none;font-weight:800}
table{width:100%;border-collapse:collapse;font-size:13.5px}th{text-align:left;background:#0f172a;color:#fff;padding:10px;border-bottom:1px solid var(--line);white-space:nowrap;position:sticky;top:0;cursor:pointer}td{padding:9px 10px;border-bottom:1px solid #f1f5f9;vertical-align:top}
tbody tr{cursor:pointer}tbody tr:hover{background:#eef6ff}
.badge{border-radius:999px;padding:4px 9px;font-size:12px;font-weight:800;white-space:nowrap}.b-aperto{background:#fef3c7;color:#92400e}.b-risolto{background:#dcfce7;color:#166534}.b-sospeso{background:#fef9c3;color:#854d0e}.b-annullato{background:#f3f4f6;color:#374151}.b-rimandato{background:#dbeafe;color:#1e40af}.b-fatturato{background:#ede9fe;color:#5b21b6}
.avatar{width:32px;height:32px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;color:#fff;font-weight:800;font-size:12px;flex-shrink:0}
.cards-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}@media(max-width:900px){.cards-grid{grid-template-columns:1fr 1fr}}@media(max-width:560px){.cards-grid{grid-template-columns:1fr}}
.icard{border:1px solid var(--line);border-radius:14px;padding:14px;background:#fff;cursor:pointer}.icard:hover{border-color:#0f6fff;box-shadow:0 6px 18px rgba(15,111,255,.12)}
.stampa-header{display:none}
.print-cover{display:none}
.print-footer{display:none}
.no-print{}
@page{size:A4 portrait;margin:0}
/* margin:0 = Chrome non stampa piu la sua riga con titolo + URL. Il piè fisso lo gestiamo noi */
@media print{
  .no-print{display:none !important}
  .topbar{display:none !important}
  body{background:#fff;padding:14mm 12mm 18mm 12mm !important;font-size:11px;color:#111}
  .wrap{max-width:none;padding:0}
  .print-cover{display:block !important;margin:0 0 10px 0;padding:0 0 10px 0;border-bottom:2px solid #0f172a}
  .print-cover-top{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #e5e7eb;padding-bottom:8px;margin-bottom:10px}
  .print-cover-brand{display:flex;align-items:center;gap:10px}
  .print-logo{height:38px;width:auto;max-width:190px;object-fit:contain}
  .print-cover-date{font-size:10px;color:#6b7280}
  .print-cover h1{font-size:24px;margin:0 0 4px 0;letter-spacing:-.5px}
  .print-cover p{margin:2px 0;color:#374151;font-size:11px}
  .print-meta{width:100%;border-collapse:collapse;margin-top:10px;font-size:10.5px}
  .print-meta td{border:1px solid #e5e7eb;padding:6px 8px;background:#f8fafc}
  .print-meta td strong{color:#111827}
  .stampa-header{display:none !important}
  .kpis{display:grid !important;grid-template-columns:repeat(3,1fr) !important;gap:8px;margin-bottom:10px}
  .kpi{box-shadow:none !important;border:1px solid #ddd !important;padding:10px}
  .kpi b{font-size:22px}
  .kpi small{font-size:9px}
  .charts{display:grid !important;grid-template-columns:1fr 1fr 1fr !important;gap:8px;margin-bottom:8px}
  .charts2{display:grid !important;grid-template-columns:1fr 1fr !important;gap:8px;margin-bottom:8px}
  .card{box-shadow:none !important;border:1px solid #ddd !important;break-inside:avoid;padding:10px}
  .card h2{font-size:12px}
  canvas{max-height:155px !important;width:100% !important}
  .print-table-card{break-before:page !important;break-inside:auto !important;page-break-before:always !important;page-break-inside:auto !important;border:none !important;padding:0 !important;margin:0 !important}
  .print-table-card h2{break-after:avoid}
  .table-scroll{overflow:visible !important;max-height:none !important;margin-top:8px !important}
  .print-footer{display:flex !important;position:fixed;bottom:0;left:0;right:0;justify-content:center;align-items:center;padding:8px 12mm 10px 12mm;background:#fff;border-top:1px solid #111827;font-size:10px;color:#111827;z-index:999}
  table{font-size:10.5px;width:100%;break-inside:auto !important}
  thead{display:table-header-group}
  tbody{break-inside:auto !important}
  tr{break-inside:avoid;page-break-inside:avoid}
  th{background:#eee !important;color:#000 !important;border:1px solid #ccc !important;padding:6px;font-size:10px}
  td{padding:6px;border-bottom:1px solid #e5e7eb}
  a{color:#111 !important;text-decoration:none !important}
  .toast{display:none !important}
  dialog{display:none !important}
  .wrap{padding-bottom:0 !important;margin-bottom:0 !important}
  html,body{height:auto !important}
  body::after{content:none !important}
}
dialog{border:0;border-radius:16px;max-width:680px;width:92%;padding:0;box-shadow:0 20px 60px rgba(0,0,0,.3)}dialog::backdrop{background:rgba(0,0,0,.5)}
.muted{color:var(--muted);font-size:13px}
.toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%) translateY(20px);background:#111827;color:#fff;padding:14px 18px;border-radius:12px;box-shadow:0 12px 30px rgba(0,0,0,.35);font-size:14px;font-weight:600;opacity:0;pointer-events:none;transition:.25s;z-index:999;max-width:92%;text-align:center}
.toast.show{opacity:1;transform:translateX(-50%) translateY(0)}
.cli-chip{border:1px solid var(--line);background:#fff;border-radius:999px;padding:8px 12px;cursor:pointer;font-size:13px;font-weight:700}.cli-chip:hover{border-color:#0f6fff;color:#0f6fff}.cli-chip.on{background:#0f172a;color:#fff;border-color:#0f172a}.cli-chip small{font-weight:400;color:#6b7280;margin-left:4px}.cli-chip.on small{color:#cbd5e1}
</style></head>
<body>

<!-- COPERTINA STAMPA - prima pagina con grafici. Solo logo, niente ragione sociale qui: la ragione sociale è SOLO nel piè di pagina -->
<div class="print-cover">
  <div class="print-cover-top">
    <div class="print-cover-brand"><img src="logoNuovo.png" alt="" class="print-logo" onerror="this.onerror=null;this.src='logonuovo.png';this.onerror=function(){this.style.display='none'}"></div>
    <div style="text-align:right">
      <div style="font-size:22px;font-weight:800;color:#111827;letter-spacing:-.3px;line-height:1.1"><?= htmlspecialchars($ragione_sociale_testata) ?></div>
      <div class="print-cover-date" style="font-size:11px;margin-top:3px">Data stampa: <?= date('d/m/Y H:i') ?></div>
    </div>
  </div>
  <h1>Report Interventi</h1>
  <p>Riepilogo interventi filtrati &bull; <?= htmlspecialchars($filtro_cliente_txt ? $filtro_cliente_txt : 'Tutti i Clienti') ?> &bull; Periodo: <?= $data_da ? date('d/m/Y', strtotime($data_da)) : '---' ?> &ndash; <?= $data_a ? date('d/m/Y', strtotime($data_a)) : '---' ?></p>
  <table class="print-meta"><tr>
    <td><strong>Interventi</strong><br><?= $tot_interventi ?></td>
    <td><strong>Ore totali</strong><br><?= number_format($tot_ore,2,',','.') ?> h</td>
    <td><strong>Costo totale</strong><br>&euro; <?= number_format($tot_costo,2,',','.') ?></td>
    <td><strong>Risolti</strong><br><?= $cnt_risolti ?> (<?= $perc_risolti ?>%)</td>
    <td><strong>Da fatturare</strong><br><?= $cnt_fatt_si ?></td>
    <td><strong>Filtri</strong><br><?= htmlspecialchars(implode(', ', array_column($filtri_attivi, 'label')) ?: 'Nessun filtro') ?></td>
  </tr></table>
  <p style="margin-top:8px;color:#6b7280">Prima pagina: sintesi e grafici. Dalla pagina 2: elenco dettagliato interventi.</p>
</div>

<?php if (isset($_GET['db']) || (isset($_SESSION['db_in_uso']) && $_SESSION['db_in_uso'] !== __DIR__ . '/assistenza.db')): ?>
<div class="no-print" style="background:#fff3cd;color:#856404;padding:11px 15px;border:1px solid #ffeeba;font-weight:700;text-align:center;font-size:13px">⚠️ MODALITA BACKUP ATTIVA: stai consultando il file <u><?= htmlspecialchars(basename($_GET['db'] ?? $_SESSION['db_in_uso'])) ?></u></div>
<?php endif; ?>

<header class="topbar no-print"><div class="topbar-inner">
<div style="display:flex;gap:12px;align-items:center"><img src="logoNuovo.png" alt="" style="height:42px;width:auto;max-width:180px;object-fit:contain;background:#fff;border-radius:8px;padding:4px" onerror="this.onerror=null;this.src='logonuovo.png';this.onerror=function(){this.style.display='none'}"><div><h1>📊 Report Avanzato PRO</h1><p>Interventi con KPI, grafici e filtri visuali. Clicca un grafico per filtrare, clicca una riga per il dettaglio.</p></div></div>
<div class="top-actions">
<button class="btn btn-w" data-action="condividi">🔗 Condividi vista</button>
<button class="btn btn-w" data-action="export-csv">⬇ Esporta CSV</button>
<button class="btn btn-w" data-action="stampa">🖨️ Stampa</button>
<a class="btn btn-w" href="<?= htmlspecialchars($base_url) ?>" style="text-decoration:none">↺ Azzera</a>
</div>
</div></header>

<div class="wrap">

<!-- KPI -->
<div class="kpis">
  <div class="kpi" style="--c:#0f6fff"><small>Interventi trovati</small><b><?= $tot_interventi ?></b><span>Nel periodo filtrato</span></div>
  <div class="kpi" style="--c:#059669"><small>Risolti</small><b><?= $cnt_risolti ?> <span style="font-size:16px;color:#059669"><?= $perc_risolti ?>%</span></b><span><?= $cnt_aperti ?> ancora aperti</span><div class="bar"><i style="width:<?= $perc_risolti ?>%"></i></div></div>
  <div class="kpi" style="--c:#d97706"><small>Ore totali</small><b><?= number_format($tot_ore,2,',','.') ?>h</b><span>Media <?= number_format($media_ore,2,',','.') ?>h a intervento</span></div>
  <div class="kpi" style="--c:#7c3aed"><small>Costo totale</small><b>€ <?= number_format($tot_costo,2,',','.') ?></b><span>Media € <?= number_format($media_costo,2,',','.') ?></span></div>
  <div class="kpi" style="--c:#dc2626"><small>Da fatturare</small><b><?= $cnt_fatt_si ?></b><span>Interventi con flag fattura = Si</span></div>
  <div class="kpi" style="--c:#0891b2"><small>Clienti coinvolti</small><b><?= count($per_cliente) ?></b><span>Top: <?= htmlspecialchars(array_key_first($per_cliente_top) ?? '-') ?></span></div>
</div>

<!-- GRAFICI -->
<div class="charts">
  <div class="card"><h2>Interventi per tecnico <span style="font-weight:400;color:#6b7280;font-size:12px">clicca una barra per filtrare</span></h2><canvas id="chTecnico"></canvas></div>
  <div class="card"><h2>Stato</h2><canvas id="chStato"></canvas></div>
  <div class="card"><h2>Interventi per mese</h2><canvas id="chMese"></canvas></div>
</div>
<div class="charts2">
  <div class="card"><h2>Interventi per servizio <span style="font-weight:400;color:#6b7280;font-size:12px">clicca per vedere i clienti</span></h2><canvas id="chServizio"></canvas></div>
  <div class="card"><h2>Top clienti <span style="font-weight:400;color:#6b7280;font-size:12px">clicca una barra per filtrare</span></h2><canvas id="chCliente"></canvas><p class="muted" style="margin:8px 0 0">Clicca una barra per vedere solo quel cliente. Il link condiviso conterra quel filtro.</p></div>
</div>

<!-- FILTRO RAPIDO PER CLIENTE -->
<div class="card no-print">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h2 style="margin:0">👥 Filtra per cliente</h2><span class="badge">Top clienti nel periodo filtrato</span><div style="flex:1"></div><button class="btn btn-g" data-action="condividi">🔗 Condividi questa vista</button></div>
  <p class="hint" style="margin-top:8px">Un clic su un cliente filtra tutto il report: KPI, grafici e tabella. Un altro clic su Tutti torna a vedere tutti.</p>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <button class="cli-chip <?= $filtro_cliente_txt===''?'on':'' ?>" data-action="filtra-cliente" data-cliente="">Tutti i clienti</button>
    <?php foreach ($per_cliente_top as $cli_nome => $cli_dati): ?>
      <button class="cli-chip <?= $filtro_cliente_txt===$cli_nome?'on':'' ?>" data-action="filtra-cliente" data-cliente="<?= htmlspecialchars($cli_nome, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($cli_nome, ENT_QUOTES, 'UTF-8') ?><small><?= $cli_dati['n'] ?> int. &bull; € <?= number_format($cli_dati['costo'],0,',','.') ?></small></button>
    <?php endforeach; ?>
  </div>
  <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:end">
    <div style="flex:1;min-width:260px"><label>Cerca qualsiasi altro cliente</label><select id="clienteQuickSelect"><option value="">-- scegli un cliente dalla lista completa --</option><?php foreach ($clienti_list as $c): ?><option value="<?= htmlspecialchars($c['ragione_sociale'], ENT_QUOTES, 'UTF-8') ?>" <?= $filtro_cliente_txt===$c['ragione_sociale']?'selected':'' ?>><?= htmlspecialchars($c['ragione_sociale']) ?></option><?php endforeach; ?></select></div>
    <?php if ($filtro_cliente_txt): ?><button class="btn btn-g" data-action="filtra-cliente" data-cliente="">✕ Togli filtro cliente</button><?php endif; ?>
    <span class="muted">Il filtro cliente usa la ricerca per nome, cosi funziona anche se scrivi solo parte del nome.</span>
  </div>
</div>

<!-- FILTRI -->
<div class="card no-print">
  <h2>🔎 Filtri</h2>
  <div class="preset" style="margin-bottom:12px">
    <a href="<?= htmlspecialchars(url_senza($base_url, ['preset','data_da','data_a'])) ?>">Tutti</a>
    <a href="?preset=oggi<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='oggi'?'on':'' ?>">Oggi</a>
    <a href="?preset=settimana<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='settimana'?'on':'' ?>">Questa settimana</a>
    <a href="?preset=mese<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='mese'?'on':'' ?>">Questo mese</a>
    <a href="?preset=aperti<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='aperti'?'on':'' ?>">🟠 Aperti</a>
    <a href="?preset=fatturare<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='fatturare'?'on':'' ?>">💶 Da fatturare</a>
    <a href="?preset=risolti<?= isset($_GET['db'])?'&db='.urlencode($_GET['db']):'' ?>" class="<?= $preset==='risolti'?'on':'' ?>">✅ Risolti</a>
  </div>
  <form method="GET" id="filtriForm">
    <?php if (isset($_GET['db'])): ?><input type="hidden" name="db" value="<?= htmlspecialchars($_GET['db']) ?>"><?php endif; ?>
    <div class="filtri">
      <div><label>Dal</label><input type="date" name="data_da" value="<?= htmlspecialchars($data_da) ?>"></div>
      <div><label>Al</label><input type="date" name="data_a" value="<?= htmlspecialchars($data_a) ?>"></div>
      <div><label>Cliente</label><input type="text" name="cliente_search" list="clienti_list" placeholder="Cerca cliente..." value="<?= htmlspecialchars($filtro_cliente_txt) ?>"><datalist id="clienti_list"><?php foreach ($clienti_list as $c) echo "<option value='".htmlspecialchars($c['ragione_sociale'])."'>"; ?></datalist></div>
      <div><label>Servizio</label><select name="servizio_id"><option value="">Tutti i servizi</option><?php foreach ($servizi as $s) echo "<option value='{$s['id']}' ".($filtro_servizio==(string)$s['id']?'selected':'').">".htmlspecialchars($s['nome_servizio'])."</option>"; ?></select></div>
      <div><label>Modalita</label><select name="tipo_id"><option value="">Tutte</option><?php foreach ($tipi as $tp) echo "<option value='{$tp['id']}' ".($filtro_tipo==(string)$tp['id']?'selected':'').">".htmlspecialchars($tp['tipo'])."</option>"; ?></select></div>
      <div><label>Tecnico</label><select name="tecnico_id"><option value="">Tutti</option><?php foreach ($tecnici as $t) echo "<option value='{$t['id']}' ".($filtro_tecnico==(string)$t['id']?'selected':'').">".htmlspecialchars($t['nome'])."</option>"; ?></select></div>
      <div><label>Stato</label><select name="stato"><option value="">Tutti gli stati</option><option value="0" <?= $filtro_stato==='0'?'selected':'' ?>>🟠 Aperto</option><option value="1" <?= $filtro_stato==='1'?'selected':'' ?>>✅ Risolto</option><option value="2" <?= $filtro_stato==='2'?'selected':'' ?>>⏸️ Sospeso</option><option value="3" <?= $filtro_stato==='3'?'selected':'' ?>>⛔ Annullato</option><option value="4" <?= $filtro_stato==='4'?'selected':'' ?>>🔁 Rimandato</option><option value="5" <?= $filtro_stato==='5'?'selected':'' ?>>💶 Fatturato</option></select></div>
      <div><label>Fattura?</label><select name="fatturabile"><option value="">Tutti</option><option value="1" <?= $filtro_fatturabile==='1'?'selected':'' ?>>Si</option><option value="0" <?= $filtro_fatturabile==='0'?'selected':'' ?>>No</option></select></div>
      <div><label>Orario</label><select name="mostra_orario"><option value="1" <?= $mostra_orario==='1'?'selected':'' ?>>Mostra orario Si</option><option value="0" <?= $mostra_orario==='0'?'selected':'' ?>>Mostra orario No</option></select></div>
    </div>
    <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">
      <button type="submit" class="btn btn-p">Applica filtri</button>
      <a class="btn btn-g" href="<?= htmlspecialchars($base_url) ?>" style="text-decoration:none">Annulla filtri</a>
      <button type="button" class="btn btn-g" data-action="condividi">🔗 Condividi questa vista</button>
      <span class="muted" style="align-self:center"><?= $tot_interventi ?> risultati &bull; <?= number_format($tot_ore,2,',','.') ?>h &bull; € <?= number_format($tot_costo,2,',','.') ?></span>
    </div>
    <?php if ($filtri_attivi): ?><div style="margin-top:10px"><strong style="font-size:13px">Filtri attivi:</strong> <?php foreach ($filtri_attivi as $fa): ?><span class="chip"><?= htmlspecialchars($fa['label']) ?> <a href="<?= htmlspecialchars(url_senza($base_url, [$fa['key']])) ?>">✕</a></span><?php endforeach; ?> <a href="<?= htmlspecialchars($base_url) ?>" style="font-size:13px">Rimuovi tutti</a></div><?php endif; ?>
  </form>
</div>

<!-- TABELLA / CARD -->
<div class="card print-table-card">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <h2 style="margin:0">Elenco interventi</h2><span class="badge" style="background:#e0e7ff;color:#3730a3"><?= $tot_interventi ?> righe</span>
    <div style="flex:1"></div>
    <input id="searchTable" placeholder="🔍 Cerca in tabella: cliente, tecnico, note..." style="max-width:300px;padding:10px;border:1px solid #e5e7eb;border-radius:10px" >
    <div class="no-print" style="display:flex;gap:6px">
      <button class="btn btn-g <?= $vista==='tabella'?'btn-p':'' ?>" data-action="vista" data-vista="tabella">☰ Tabella</button>
      <button class="btn btn-g <?= $vista==='card'?'btn-p':'' ?>" data-action="vista" data-vista="card">▦ Card</button>
    </div>
  </div>

  <?php $format = ($mostra_orario === '1') ? 'd/m/Y H:i' : 'd/m/Y'; ?>

  <?php if ($vista === 'card'): ?>
  <div class="cards-grid" id="cardsWrap" style="margin-top:14px">
    <?php if (!empty($interventi)): foreach ($interventi as $row):
      $st = (int)($row['risolto']??0); $cls = ['b-aperto','b-risolto','b-sospeso','b-annullato','b-rimandato','b-fatturato'][$st] ?? 'b-annullato';
      $iniz = strtoupper(substr($row['tecnico'] ?? '?',0,1));
      $col = '#'.substr(md5($row['tecnico']??'x'),0,6);
    ?>
    <div class="icard" data-action="dettaglio" data-id="<?= (int)$row['id'] ?>">
      <div style="display:flex;justify-content:space-between;gap:8px"><strong><?= htmlspecialchars($row['ragione_sociale'] ?: 'Senza cliente') ?></strong><span class="badge <?= $cls ?>"><?= $stati_map[$st] ?? 'N/D' ?></span></div>
      <div class="muted" style="margin:6px 0"><?= date($format, strtotime($row['data_intervento'])) ?> &bull; <?= htmlspecialchars($row['nome_servizio'] ?: '-') ?> &bull; <?= htmlspecialchars($row['tipo'] ?: '-') ?></div>
      <div style="display:flex;gap:8px;align-items:center;margin:8px 0"><span class="avatar" style="background:<?= $col ?>"><?= $iniz ?></span><span><?= htmlspecialchars($row['tecnico'] ?: 'Senza tecnico') ?></span><span style="margin-left:auto;font-weight:800">€ <?= number_format((float)$row['costo'],2,',','.') ?></span></div>
      <div style="font-size:13px;color:#374151"><?= htmlspecialchars(mb_substr($row['note'] ?? '',0,110)) ?><?= mb_strlen($row['note']??'')>110?'...':'' ?></div>
      <div style="margin-top:10px;display:flex;gap:12px;font-size:13px"><span>⏱️ <?= number_format((float)$row['ore_da_fatturare'],2,',','.') ?>h</span><span><?= $row['da_fatturare']?'💶 Da fatturare':'—' ?></span><span class="muted">Chiusura: <?= $row['data_chiusura'] ? date($format, strtotime($row['data_chiusura'])) : '-' ?></span></div>
    </div>
    <?php endforeach; else: ?><p class="muted">Nessun intervento trovato.</p><?php endif; ?>
  </div>
  <?php else: ?>
  <div class="table-scroll" style="overflow:auto;max-height:640px;margin-top:12px">
  <table id="mainTable"><thead><tr><th data-action="sort" data-col="0">Data Interv. ↕</th><th data-action="sort" data-col="1">Data Chiusura ↕</th><th data-action="sort" data-col="2">Cliente ↕</th><th data-action="sort" data-col="3">Tecnico ↕</th><th>Servizio</th><th>Note</th><th>Ore</th><th>Costo</th><th>Stato</th><th>Fatt.</th></tr></thead>
  <tbody id="tbodyMain">
    <?php if (!empty($interventi)): foreach ($interventi as $row):
      $st=(int)($row['risolto']??0); $cls=['b-aperto','b-risolto','b-sospeso','b-annullato','b-rimandato','b-fatturato'][$st]??'b-annullato';
      $iniz=strtoupper(substr($row['tecnico']??'?',0,1)); $col='#'.substr(md5($row['tecnico']??'x'),0,6);
    ?>
    <tr data-action="dettaglio" data-id="<?= (int)$row['id'] ?>" data-search="<?= htmlspecialchars(strtolower(($row['ragione_sociale']??'').' '.($row['tecnico']??'').' '.($row['nome_servizio']??'').' '.($row['note']??'')), ENT_QUOTES, 'UTF-8') ?>">
      <td><?= date($format, strtotime($row['data_intervento'])) ?></td>
      <td><?= $row['data_chiusura'] ? date($format, strtotime($row['data_chiusura'])) : '-' ?></td>
      <td><strong><?= htmlspecialchars($row['ragione_sociale'] ?: 'Senza cliente') ?></strong></td>
      <td><span style="display:inline-flex;gap:8px;align-items:center"><span class="avatar" style="background:<?= $col ?>"><?= $iniz ?></span><?= htmlspecialchars($row['tecnico'] ?: 'Senza tecnico') ?></span></td>
      <td><?= htmlspecialchars($row['nome_servizio'] ?: '-') ?><br><span class="muted" style="font-size:12px"><?= htmlspecialchars($row['tipo'] ?: '') ?></span></td>
      <td style="max-width:280px"><?= htmlspecialchars(mb_substr($row['note']??'',0,70)) ?><?= mb_strlen($row['note']??'')>70?'...':'' ?></td>
      <td><?= number_format((float)$row['ore_da_fatturare'],2,',','.') ?></td>
      <td><strong>€ <?= number_format((float)$row['costo'],2,',','.') ?></strong></td>
      <td><span class="badge <?= $cls ?>"><?= $stati_map[$st] ?? 'N/D' ?></span></td>
      <td><?= $row['da_fatturare'] ? '✅' : '❌' ?></td>
    </tr>
    <?php endforeach; else: ?><tr><td colspan="10">Nessun intervento trovato.</td></tr><?php endif; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
  <p class="muted no-print" style="margin-top:10px">Clicca una riga o una card per aprire il dettaglio. Clicca un'intestazione per ordinare. Clicca una barra del grafico per filtrare.</p>
</div>

</div>

<div id="toast" class="toast" role="status"></div>
<dialog id="modalDettaglio"><div style="padding:20px"><div style="display:flex;justify-content:space-between;align-items:center"><h3 style="margin:0">Dettaglio Intervento</h3><button class="btn btn-g" data-action="chiudi-modale">✕ Chiudi</button></div><div id="contenutoModale" style="margin-top:14px">Caricamento in corso...</div></div></dialog>

<script type="application/json" id="report-data-json"><?= json_encode([
  'mapTec' => $map_tecnico,
  'mapSer' => $map_servizio,
  'dbParam' => isset($_GET['db']) ? '&db=' . urlencode($_GET['db']) : '',
  'perTecLabels' => array_keys($per_tecnico),
  'perTecVals' => array_values($per_tecnico),
  'perStatoLabels' => array_keys($per_stato),
  'perStatoVals' => array_values($per_stato),
  'perMeseLabels' => array_keys($per_mese),
  'perMeseVals' => array_values($per_mese),
  'perSerLabels' => array_keys($per_servizio),
  'perSerVals' => array_values(array_map(fn($x)=>$x['n'], $per_servizio)),
  'perCliLabels' => array_keys($per_cliente_top),
  'perCliVals' => array_values(array_map(fn($x)=>$x['n'], $per_cliente_top)),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script>
console.log('REPORT PRO FIX GRAFFA v3.1 caricato - mkChart multilinea, nessuna riga lunga');
// Dati letti dal blocco JSON sicuro sotto (niente PHP dentro JS). Se non vedi VERSIONE 3.0 in View Source, stai usando il file vecchio.
const REPORT_DATA = JSON.parse(document.getElementById('report-data-json').textContent || '{}');
const mapTec = REPORT_DATA.mapTec || {};
const mapSer = REPORT_DATA.mapSer || {};
const DB_PARAM = REPORT_DATA.dbParam || '';
function apriDettaglio(id){
  const modal=document.getElementById('modalDettaglio'); const contenuto=document.getElementById('contenutoModale');
  modal.showModal(); contenuto.innerHTML='Caricamento in corso...';
  let dbParam = DB_PARAM;
  fetch('dettaglio_intervento.php?id='+id+dbParam).then(r=>r.text()).then(d=>contenuto.innerHTML=d).catch(()=>contenuto.innerHTML='Errore nel caricamento del dettaglio.');
}
function setVista(v){
  const u=new URL(window.location.href); u.searchParams.set('vista', v); window.location.href=u.toString();
}
function filtraTabella(){
  const q=(document.getElementById('searchTable').value||'').toLowerCase();
  document.querySelectorAll('#tbodyMain tr').forEach(tr=>{ tr.style.display = (!q || (tr.dataset.search||'').includes(q)) ? '' : 'none'; });
  document.querySelectorAll('.icard').forEach(c=>{ c.style.display = (!q || c.textContent.toLowerCase().includes(q)) ? '' : 'none'; });
}
let sortDir=1;
function sortTable(col){
  const tb=document.getElementById('tbodyMain'); if(!tb) return;
  const rows=[...tb.querySelectorAll('tr')]; sortDir*=-1;
  rows.sort((a,b)=>{ const ta=a.cells[col]?.textContent.trim()||''; const tb2=b.cells[col]?.textContent.trim()||''; return ta.localeCompare(tb2,'it',{numeric:true})*sortDir; });
  rows.forEach(r=>tb.appendChild(r));
}
function exportCSV(){
  const rows=[...document.querySelectorAll('#mainTable tr')];
  if(!rows.length){ // vista card: usa dati da tabella nascosta? Fallback: scarica da pagina via stampa
    alert('Passa alla vista Tabella per esportare il CSV.'); return;
  }
  const esc=v=>{ v=(v||'').toString().replace(/\s+/g,' ').trim(); return /[",\n;]/.test(v)?'"'+v.replace(/"/g,'""')+'"':v; };
  const lines=rows.map(tr=>[...tr.querySelectorAll('th,td')].map(c=>esc(c.textContent)).join(';'));
  const blob=new Blob(['\uFEFF'+lines.join('\n')],{type:'text/csv;charset=utf-8'});
  const a=document.createElement('a'); a.href=URL.createObjectURL(blob); a.download='report_interventi.csv'; a.click();
}
function filtraPer(param, valore){
  const u=new URL(window.location.href); u.searchParams.set(param, valore); u.searchParams.delete('preset'); window.location.href=u.toString();
}
function filtraPerCliente(nome){
  const u=new URL(window.location.href);
  if(!nome){ u.searchParams.delete('cliente_search'); }
  else { u.searchParams.set('cliente_search', nome); }
  u.searchParams.delete('preset'); window.location.href=u.toString();
}
function buildShareUrl(){
  const u=new URL(window.location.href);
  u.searchParams.delete('preset');
  const form=document.getElementById('filtriForm');
  if(form){
    const fd=new FormData(form);
    const keys=['data_da','data_a','cliente_search','servizio_id','tipo_id','tecnico_id','stato','fatturabile','mostra_orario','vista'];
    keys.forEach(k=>u.searchParams.delete(k));
    fd.forEach((v,k)=>{ if(v!=='' && v!=null) u.searchParams.set(k, v); });
    // se vista e tabella (default), non serve sporcare il link
    if(u.searchParams.get('vista')==='tabella') u.searchParams.delete('vista');
  }
  // se la vista e card, tienila nel link; altrimenti toglila per pulizia
  return u.toString();
}
function showToast(msg){
  const el=document.getElementById('toast'); el.textContent=msg; el.classList.add('show');
  clearTimeout(el._t); el._t=setTimeout(()=>el.classList.remove('show'), 4200);
}
async function condividiVista(){
  const url=buildShareUrl();
  const titolo='Report interventi - vista filtrata';
  // Usa share nativo su mobile se disponibile
  if(navigator.share){
    try{ await navigator.share({title:titolo, text:'Guarda questo report filtrato', url}); showToast('Link condiviso'); return; }catch(e){ if(e && e.name==='AbortError') return; }
  }
  try{
    await navigator.clipboard.writeText(url);
    showToast('✅ Link copiato! Mandalo a chi vuoi: aprira la stessa vista filtrata.');
  }catch(e){
    const ta=document.createElement('textarea'); ta.value=url; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
    showToast('✅ Link copiato! Mandalo a chi vuoi: aprira la stessa vista filtrata.');
  }
}
// Grafici
const perTecLabels = REPORT_DATA.perTecLabels || [];
const perTecVals = REPORT_DATA.perTecVals || [];
const perStatoLabels = REPORT_DATA.perStatoLabels || [];
const perStatoVals = REPORT_DATA.perStatoVals || [];
const perMeseLabels = REPORT_DATA.perMeseLabels || [];
const perMeseVals = REPORT_DATA.perMeseVals || [];
const perSerLabels = REPORT_DATA.perSerLabels || [];
const perSerVals = REPORT_DATA.perSerVals || [];
const perCliLabels = REPORT_DATA.perCliLabels || [];
const perCliVals = REPORT_DATA.perCliVals || [];

function mkChart(id, type, labels, data, opts){
  const el = document.getElementById(id);
  if(!el) return null;
  const cfg = {};
  cfg.type = type;
  cfg.data = {};
  cfg.data.labels = labels;
  cfg.data.datasets = [];
  cfg.data.datasets.push({
    label: opts.label || 'Interventi',
    data: data,
    backgroundColor: opts.colors || [
      '#0f6fff',
      '#7c3aed',
      '#059669'
    ],
    borderWidth: 0
  });
  cfg.options = {};
  cfg.options.responsive = true;
  cfg.options.maintainAspectRatio = false;
  cfg.options.plugins = {};
  cfg.options.plugins.legend = {};
  cfg.options.plugins.legend.display = (type === 'doughnut');
  cfg.options.scales = {};
  if(type !== 'doughnut'){
    cfg.options.scales.y = {};
    cfg.options.scales.y.beginAtZero = true;
    cfg.options.scales.y.ticks = {};
    cfg.options.scales.y.ticks.precision = 0;
  }
  if(opts.extra){
    if(opts.extra.onClick) cfg.options.onClick = opts.extra.onClick;
    if(opts.extra.indexAxis) cfg.options.indexAxis = opts.extra.indexAxis;
  }
  return new Chart(el, cfg);
}

// --- VERSIONE 3.0: tutti i clic via delega, nessun onclick inline con dati PHP ---
document.addEventListener('click', function(e){
  const el = e.target.closest('[data-action]');
  if(!el) return;
  const a = el.dataset.action;
  if(a === 'condividi') condividiVista();
  else if(a === 'export-csv') exportCSV();
  else if(a === 'stampa') window.print();
  else if(a === 'filtra-cliente') filtraPerCliente(el.dataset.cliente || '');
  else if(a === 'vista') setVista(el.dataset.vista || 'tabella');
  else if(a === 'dettaglio') apriDettaglio(parseInt(el.dataset.id, 10));
  else if(a === 'chiudi-modale') document.getElementById('modalDettaglio').close();
  else if(a === 'sort') sortTable(parseInt(el.dataset.col, 10));
});
const _search = document.getElementById('searchTable');
if(_search) _search.addEventListener('input', filtraTabella);
const _cliSel = document.getElementById('clienteQuickSelect');
if(_cliSel) _cliSel.addEventListener('change', function(){ if(this.value) filtraPerCliente(this.value); });

mkChart('chTecnico','bar', perTecLabels, perTecVals, {label:'Interventi', extra:{onClick:(e,els,chart)=>{ if(!els.length) return; const lab=chart.data.labels[els[0].index]; const id=mapTec[lab]; if(id) filtraPer('tecnico_id', id); }}});
mkChart('chStato','doughnut', perStatoLabels, perStatoVals, {label:'Stato', colors:['#f59e0b','#059669','#eab308','#6b7280','#3b82f6','#7c3aed']});
mkChart('chMese','line', perMeseLabels, perMeseVals, {label:'Interventi', colors:['#0f6fff']});
mkChart('chServizio','bar', perSerLabels, perSerVals, {label:'Interventi', colors:['#7c3aed','#0f6fff','#059669','#d97706'], extra:{indexAxis:'y', onClick:(e,els,chart)=>{ if(!els.length) return; const lab=chart.data.labels[els[0].index]; const id=mapSer[lab]; if(!id) return; const u=new URL(window.location.href); u.searchParams.set('servizio_id', id); u.searchParams.delete('cliente_search'); u.searchParams.delete('preset'); window.location.href=u.toString(); }}});
mkChart('chCliente','bar', perCliLabels, perCliVals, {label:'Interventi', colors:['#0891b2','#0f6fff','#7c3aed'], extra:{indexAxis:'y', onClick:(e,els,chart)=>{ if(!els.length) return; const lab=chart.data.labels[els[0].index]; if(lab && lab!=='Senza cliente') filtraPerCliente(lab); }}});
</script>
<div class="print-footer"><span>&copy; Softline Cloud srl</span></div>
</body></html>

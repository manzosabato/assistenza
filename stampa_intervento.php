<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';

// =========================================================
// SICUREZZA SERVER-SIDE - stessa di azienda-config.php / report_avanzato.php, senza modificare altro
// 1) Devi essere loggato
// 2) Admin rivalidato dal DB a ogni richiesta, NON fidarsi di $_SESSION['is_admin']
// 3) Nessun fallback countAdmin==0 => tutti admin
// Nascondere il pulsante Stampa in dashboard.php non basterebbe: chiunque potrebbe aprire stampa_intervento.php?id=1 direttamente.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$tecnicoIdStampa = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$isAdminStampa = false;
try {
    if ($tecnicoIdStampa > 0 && isset($pdo)) {
        $stmtS = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
        $stmtS->execute([':id' => $tecnicoIdStampa]);
        $rowS = $stmtS->fetch(PDO::FETCH_ASSOC);
        if ($rowS && (int)$rowS['abilitato'] === 1) {
            $isAdminStampa = true;
        }
        $_SESSION['is_admin'] = $isAdminStampa ? 1 : 0;
    }
} catch (Throwable $e) {}
if (!$isAdminStampa) {
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Solo l\'utente amministratore (tecnico con abilitato=1) puo stampare il rapporto.</div>';
    exit;
}

// --- Testata: ragione sociale da azienda.json (solo per testata) ---
$ragione_sociale_testata = '';
$azienda_file_testata = __DIR__ . '/azienda.json';
if (file_exists($azienda_file_testata)) {
    $azienda_data_testata = json_decode(file_get_contents($azienda_file_testata), true);
    if (is_array($azienda_data_testata) && !empty($azienda_data_testata['ragione_sociale'])) $ragione_sociale_testata = trim($azienda_data_testata['ragione_sociale']);
}

$id = intval($_GET['id'] ?? 0);
if ($id <= 0) { die('ID intervento non valido'); }

$stmt = $pdo->prepare("SELECT i.*, c.ragione_sociale AS cliente, c.codice AS cliente_codice, c.indirizzo, c.citta, c.cap, c.provincia, c.telefono, c.email, c.partita_iva, c.codice_fiscale,
    t.nome AS tecnico,
    s.nome_servizio AS servizio,
    ti.tipo AS tipo_nome
    FROM interventi i
    LEFT JOIN clienti c ON i.cliente_id = c.id
    LEFT JOIN tecnici t ON i.tecnico_id = t.id
    LEFT JOIN servizi s ON i.servizio_id = s.id
    LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id
    WHERE i.id = ?");
$stmt->execute([$id]);
$intervento = $stmt->fetch();
if (!$intervento) { die('Intervento non trovato'); }

$asset_list = [];
$asset_list_all = [];
try {
    $stmt_all = $pdo->prepare("SELECT a.*, c.ragione_sociale AS cliente_nome FROM interventi_asset ia JOIN asset a ON ia.asset_id = a.id LEFT JOIN clienti c ON a.cliente_id = c.id WHERE ia.intervento_id = ? ORDER BY a.descrizione ASC");
    $stmt_all->execute([$id]);
    $asset_list_all = $stmt_all->fetchAll();
    $asset_list = $asset_list_all;
} catch(Exception $e) { 
    $asset_list = [];
    $asset_list_all = [];
}

function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function stato_label($s){
    $map = [0=>'Aperto',1=>'Risolto',2=>'Sospeso',3=>'Annullato',4=>'Rimandato',5=>'Fatturato'];
    return $map[intval($s)] ?? 'Aperto';
}
function stato_color($s){
    $map = [0=>'#ef4444',1=>'#10b981',2=>'#f59e0b',3=>'#6b7280',4=>'#8b5cf6',5=>'#3b82f6'];
    return $map[intval($s)] ?? '#ef4444';
}
function stato_bg($s){
    $map = [0=>'#fef2f2',1=>'#d1fae5',2=>'#fef3c7',3=>'#f3f4f6',4=>'#ede9fe',5=>'#dbeafe'];
    return $map[intval($s)] ?? '#fef2f2';
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<title>Rapporto Intervento #<?= $intervento['id'] ?> - <?= esc($intervento['cliente'] ?? '') ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<style>
@page { 
    size: A4 portrait; 
    margin: 10mm 10mm 12mm 10mm; 
}
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family: 'Inter', 'Segoe UI', system-ui, -apple-system, sans-serif; background:#e5e7eb; color:#1e293b; line-height:1.45; padding:0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.print-wrapper { background:#e5e7eb; padding:16px; min-height:100vh; display:flex; justify-content:center; }
.print-container { width:210mm; min-height:297mm; margin:0 auto; background:white; box-shadow:0 10px 40px rgba(0,0,0,0.12); overflow:hidden; display:flex; flex-direction:column; }
@media print {
    html, body { width:210mm; height:297mm; }
    .print-wrapper { background:white; padding:0; display:block; }
    .print-container { box-shadow:none; width:100%; min-height:auto; border:none; }
    @page { margin: 10mm; }
}

/* HEADER - MODIFICATO: box delimitato da linee spesse, niente nero pieno (richiesta toner-saving parziale) */
.header { 
    background:white;
    color:#000;
    padding:0;
    border-bottom:3px solid #000;
    position:relative;
}
.header-top { padding:18px 20px 14px; display:flex; justify-content:space-between; align-items:flex-start; }
.company { display:flex; align-items:center; gap:12px; }
.company-logo { width:44px; height:44px; border:2.5px solid #000; background:white; color:#000; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:20px; font-weight:900; }
.company-info h1 { font-size:15px; font-weight:900; letter-spacing:-0.3px; margin:0; color:#000; text-transform:uppercase; }
.company-info p { font-size:10px; font-weight:600; margin-top:2px; color:#000; }
.doc-info { text-align:right; }
.doc-badge { background:white; border:2.5px solid #000; border-radius:8px; padding:8px 14px; min-width:150px; text-align:center; }
.doc-badge .label { font-size:8px; font-weight:800; text-transform:uppercase; letter-spacing:1px; display:block; margin-bottom:2px; border-bottom:1.5px solid #000; padding-bottom:3px; color:#000; }
.doc-badge .value { font-size:18px; font-weight:900; display:block; line-height:1; color:#000; }
.doc-badge .sub { font-size:9px; font-weight:600; margin-top:4px; display:block; color:#000; }
.status-bar { background:white; border-top:2px solid #000; border-bottom:2px solid #000; padding:8px 20px; display:flex; justify-content:space-between; align-items:center; font-size:10px; font-weight:700; color:#000; }
.status-left { display:flex; align-items:center; gap:14px; }
.status-dot { width:10px; height:10px; border-radius:50%; border:2px solid #000; background:<?= stato_color($intervento['risolto']) ?>; display:inline-block; }

/* CONTENT - BELLO COME PRIMA */
.content { padding:0; flex:1; }
.page { padding:18px 20px; }
.page + .page { border-top:1px solid #e2e8f0; }
.section { margin-bottom:18px; }
.section:last-child { margin-bottom:0; }
.section-title { 
    font-size:11px; font-weight:800; text-transform:uppercase; letter-spacing:0.8px; 
    color:#475569; border-bottom:2px solid #0f172a; padding-bottom:8px; margin-bottom:12px; 
    display:flex; align-items:center; justify-content:space-between;
}
.section-title .icon { font-size:14px; margin-right:6px; }
.grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.grid-3 { display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px; }
.field { background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; position:relative; }
.field.highlight { background:#f0fdfa; border-color:#06b6d4; border-width:1.5px; }
.field-label { font-size:9px; font-weight:700; text-transform:uppercase; color:#64748b; letter-spacing:0.6px; margin-bottom:3px; display:flex; align-items:center; gap:4px; }
.field-value { font-size:12px; font-weight:600; color:#0f172a; line-height:1.3; }
.field-value.small { font-size:10px; font-weight:400; color:#475569; margin-top:3px; line-height:1.4; }
.field-value.mono { font-family:'JetBrains Mono', monospace; font-size:11px; }

.note-box { background:#fffbeb; border:1.5px solid #f59e0b; border-left:4px solid #f59e0b; border-radius:0 8px 8px 0; padding:12px 14px; }
.note-box pre { white-space:pre-wrap; word-break:break-word; font-family:inherit; font-size:11px; color:#451a03; line-height:1.6; }
.allegato-box { background:#f8fafc; border:1px dashed #94a3b8; border-radius:8px; padding:12px; text-align:center; }
.allegato-box img { max-width:100%; max-height:300px; border-radius:6px; border:1px solid #e2e8f0; margin-top:8px; }

.footer { background:#f8fafc; border-top:1px solid #e2e8f0; padding:12px 20px; display:flex; justify-content:space-between; align-items:center; font-size:10px; color:#64748b; }
.copyright-footer { text-align:center; font-size:8px; font-weight:700; letter-spacing:0.5px; padding:8px 0; border-top:2px solid #000; margin-top:20px; background:white; color:#000; }
.copyright-fixed { display:none; }
@media print {
    .copyright-fixed { display:block; position:fixed; bottom:0; left:0; right:0; text-align:center; font-size:8px; font-weight:700; padding:6px 0; border-top:2px solid #000; background:white; color:#000; }
    .page { padding-bottom:28px; }
}
.signature { margin-top:24px; display:grid; grid-template-columns:1fr 1fr; gap:32px; }
.sig-box { text-align:center; }
.sig-line { border-top:1.5px solid #0f172a; margin-top:50px; padding-top:8px; font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:#334155; }
.sig-sub { font-size:9px; color:#64748b; margin-top:3px; }

/* ASSET PAGE - MODIFICATO: intestazioni con box linee spesse */
.asset-page { page-break-before: always; break-before: page; background:white; }
.asset-page .page-header { 
    background:white;
    color:#000;
    border-top:3px solid #000;
    border-bottom:3px solid #000;
    padding:12px 20px; 
    display:flex; 
    justify-content:space-between; 
    align-items:center;
}
.asset-page .page-header h2 { font-size:13px; font-weight:900; text-transform:uppercase; color:#000; display:flex; align-items:center; gap:8px; border:2.5px solid #000; padding:6px 12px; background:white; }
.asset-stats { display:flex; gap:12px; margin:14px 0; }
.stat-box { flex:1; background:#f8fafc; border:1.5px solid #e2e8f0; border-radius:8px; padding:10px; text-align:center; }
.stat-box.active { background:#f0fdfa; border-color:#06b6d4; border-width:2px; }
.stat-box .num { font-size:18px; font-weight:800; color:#0f172a; display:block; }
.stat-box .lbl { font-size:8px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:#64748b; margin-top:2px; display:block; }

.asset-table { width:100%; border-collapse:collapse; margin-top:12px; font-size:10px; border:2.5px solid #000; }
.asset-table thead th { 
    background:white;
    color:#000;
    border:2.5px solid #000;
    font-size:9px; font-weight:900; text-transform:uppercase; letter-spacing:0.6px; 
    padding:8px 8px; text-align:left; 
}
.asset-table tbody td { padding:7px 8px; border:1px solid #e2e8f0; vertical-align:top; background:white; }
.asset-table tbody tr:nth-child(even) { background:#f8fafc; }
.asset-table tbody tr:hover { background:#f0fdfa; }
.badge-active { background:#d1fae5; color:#065f46; border:1.5px solid #a7f3d0; border-radius:12px; padding:2px 8px; font-size:8px; font-weight:800; text-transform:uppercase; }
.badge-code { background:#f1f5f9; color:#475569; border:1.5px solid #e2e8f0; border-radius:4px; padding:2px 6px; font-family:monospace; font-size:9px; font-weight:600; }

.btn-print { background:#0f172a; color:white; border:none; padding:10px 20px; border-radius:8px; font-weight:700; cursor:pointer; display:inline-flex; align-items:center; gap:8px; font-size:12px; }
.btn-print:hover { background:#1e293b; }
.btn-secondary { background:#f1f5f9; color:#475569; border:1px solid #e2e8f0; padding:10px 20px; border-radius:8px; font-weight:700; cursor:pointer; font-size:12px; }
</style>
</head>
<body>
<div class="print-wrapper">
<div class="print-container">
    <!-- HEADER - BOX CON LINEE SPESSE (non più nero pieno) -->
    <div class="header">
        <div class="header-top">
            <div class="company">
                <div class="company-logo"><img src="logoNuovo.png" alt="" style="width:100%;height:100%;object-fit:contain;border-radius:6px" onerror="this.onerror=null;this.src='logonuovo.png';this.onerror=function(){this.style.display='none'}"></div>
                <div class="company-info">
                    <h1 style="font-size:22px"><?= esc($ragione_sociale_testata) ?></h1>
                    <p>Gestionale Assistenza Tecnica • Report Intervento</p>
                </div>
            </div>
            <div class="doc-info">
                <div class="doc-badge">
                    <span class="label">Rapporto N.</span>
                    <span class="value">#<?= esc($intervento['id']) ?></span>
                    <span class="sub"><?= esc(date('d/m/Y H:i', strtotime($intervento['data_intervento']))) ?></span>
                </div>
            </div>
        </div>
        <div class="status-bar">
            <div class="status-left">
                <span style="display:flex; align-items:center; gap:6px;"><span class="status-dot"></span> <?= esc(stato_label($intervento['risolto'])) ?></span>
                <span style="opacity:0.4;">|</span>
                <span>Cliente: <?= esc($intervento['cliente'] ?? '-') ?></span>
                <span style="opacity:0.4;">|</span>
                <span>Tecnico: <?= esc($intervento['tecnico'] ?? '-') ?></span>
            </div>
            <div>Stampa: <?= date('d/m/Y H:i') ?> • A4</div>
        </div>
    </div>

    <!-- PAGINA 1 -->
    <div class="page">
        <div class="section">
            <div class="section-title"><span>👤 Anagrafica Cliente</span><span style="font-size:9px; font-weight:400; text-transform:none; color:#94a3b8;">Cod. <?= esc($intervento['cliente_codice'] ?? '-') ?></span></div>
            <div class="grid-2">
                <div class="field highlight">
                    <div class="field-label">🏢 Ragione Sociale</div>
                    <div class="field-value"><?= esc($intervento['cliente'] ?? '-') ?></div>
                    <div class="field-value small">
                        P.IVA <?= esc($intervento['partita_iva'] ?? '-') ?> • CF <?= esc($intervento['codice_fiscale'] ?? '-') ?><br>
                        <?= esc($intervento['indirizzo'] ?? '') ?> <?= $intervento['cap'] ? ' - '.esc($intervento['cap']) : '' ?> <?= esc($intervento['citta'] ?? '') ?> <?= $intervento['provincia'] ? '('.esc($intervento['provincia']).')' : '' ?>
                    </div>
                </div>
                <div class="field">
                    <div class="field-label">📞 Contatti</div>
                    <div class="field-value small">
                        <div style="display:flex; flex-direction:column; gap:4px;">
                            <span>📱 <?= esc($intervento['telefono'] ?? '-') ?></span>
                            <span>✉️ <?= esc($intervento['email'] ?? '-') ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="section">
            <div class="section-title"><span>🔧 Dettagli Tecnici Intervento</span></div>
            <div class="grid-3">
                <div class="field">
                    <div class="field-label">👨‍💼 Accettatore</div>
                    <div class="field-value"><?= esc($intervento['accettatore'] ?? '-') ?></div>
                </div>
                <div class="field">
                    <div class="field-label">🛠️ Tecnico Incaricato</div>
                    <div class="field-value"><?= esc($intervento['tecnico'] ?? '-') ?></div>
                </div>
                <div class="field">
                    <div class="field-label">🏷️ Servizio</div>
                    <div class="field-value"><?= esc($intervento['servizio'] ?? '-') ?></div>
                </div>
            </div>
            <div class="grid-3" style="margin-top:12px;">
                <div class="field">
                    <div class="field-label">📍 Modalità</div>
                    <div class="field-value"><?= esc($intervento['tipo_nome'] ?? '-') ?></div>
                </div>
                <div class="field">
                    <div class="field-label">📅 Apertura</div>
                    <div class="field-value mono"><?= esc(date('d/m/Y H:i', strtotime($intervento['data_intervento']))) ?></div>
                </div>
                <div class="field">
                    <div class="field-label">✅ Chiusura</div>
                    <div class="field-value mono"><?= !empty($intervento['data_chiusura']) ? esc(date('d/m/Y H:i', strtotime($intervento['data_chiusura']))) : '<span style="color:#94a3b8;">-</span>' ?></div>
                </div>
            </div>
            <div class="grid-3" style="margin-top:12px;">
                <div class="field">
                    <div class="field-label">⏱️ Ore Fatturabili</div>
                    <div class="field-value" style="font-size:16px;"><?= esc($intervento['ore_da_fatturare']) ?> <span style="font-size:11px; font-weight:400;">h</span></div>
                </div>
                <div class="field">
                    <div class="field-label">💶 Costo Intervento</div>
                    <div class="field-value" style="font-size:16px;">€ <?= esc(number_format($intervento['costo'] ?? 0, 2, ',', '.')) ?></div>
                </div>
                <div class="field" style="background:<?= $intervento['da_fatturare'] ? '#f0fdfa' : '#f8fafc' ?>; border-color:<?= $intervento['da_fatturare'] ? '#06b6d4' : '#e2e8f0' ?>; border-width:1.5px;">
                    <div class="field-label">🧾 Fatturazione</div>
                    <div class="field-value" style="color:<?= $intervento['da_fatturare'] ? '#0e7490' : '#64748b' ?>;"><?= $intervento['da_fatturare'] ? '✓ Da Fatturare' : '— Non fatturabile' ?></div>
                </div>
            </div>
        </div>

        <div class="section">
            <div class="section-title"><span>📝 Descrizione e Note Tecniche</span></div>
            <div class="note-box">
                <?php if (!empty($intervento['note'])): ?>
                    <pre><?= esc($intervento['note']) ?></pre>
                <?php else: ?>
                    <span style="color:#94a3b8; font-style:italic; font-size:11px;">Nessuna nota tecnica inserita per questo intervento.</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($intervento['allegato_path'])): ?>
        <div class="section">
            <div class="section-title"><span>📎 Documentazione Allegata</span></div>
            <div class="allegato-box">
                <div style="font-size:11px;"><strong>File:</strong> <?= esc(basename($intervento['allegato_path'])) ?></div>
                <?php
                $ext = strtolower(pathinfo($intervento['allegato_path'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg','jpeg','png','gif','webp'])):
                ?>
                    <img src="<?= esc($intervento['allegato_path']) ?>" alt="Allegato">
                <?php else: ?>
                    <div style="margin-top:8px;"><a href="<?= esc($intervento['allegato_path']) ?>" target="_blank" style="color:#0e7490; font-weight:700; font-size:11px;">Apri allegato →</a></div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="signature">
            <div class="sig-box">
                <div class="sig-line">Firma Tecnico<br><span style="font-weight:400; text-transform:none; font-size:9px;"><?= esc($intervento['tecnico'] ?? '') ?></span></div>
                <div class="sig-sub">Data e firma per accettazione lavoro eseguito</div>
            </div>
            <div class="sig-box">
                <div class="sig-line">Firma Cliente<br><span style="font-weight:400; text-transform:none; font-size:9px;"><?= esc($intervento['cliente'] ?? '') ?></span></div>
                <div class="sig-sub">Firma per accettazione e presa visione</div>
            </div>
        </div>
        <div class="copyright-footer">© Softline Cloud Srl - Gestionale Assistenza</div>
    </div>

    <?php if (!empty($asset_list)): ?>
    <!-- PAGINA 2 - HEADER E TESTATA CON BOX LINEE (non più nero pieno) -->
    <div class="page asset-page">
        <div class="page-header">
            <h2>🖥️ Asset Collegati (Tutti)</h2>
            <div style="font-size:10px; font-weight:800; border:2.5px solid #000; padding:5px 10px; background:white; border-radius:6px;">
                Interv. #<?= esc($intervento['id']) ?> • Pag. 2 di 2 • <?= count($asset_list) ?> asset
            </div>
        </div>
        
        <div class="page" style="padding-top:14px;">
            <div class="section-title"><span>📦 Elenco Asset Collegati</span>
                <span style="display:flex; gap:6px; align-items:center;">
                    <?php 
                        $attivi = count(array_filter($asset_list, fn($x)=>!isset($x['attivo']) || $x['attivo']==1));
                        $nonAttivi = count($asset_list) - $attivi;
                    ?>
                    <span style="background:white; color:#000; border:2px solid #000; border-radius:12px; padding:3px 10px; font-size:10px; font-weight:800;"><?= count($asset_list) ?> TOTALI</span>
                    <span style="background:#d1fae5; color:#065f46; border:1.5px solid #a7f3d0; border-radius:12px; padding:3px 8px; font-size:9px; font-weight:700;"><?= $attivi ?> attivi</span>
                    <?php if ($nonAttivi>0): ?>
                        <span style="background:#fee2e2; color:#991b1b; border:1.5px solid #fecaca; border-radius:12px; padding:3px 8px; font-size:9px; font-weight:700;"><?= $nonAttivi ?> non attivi</span>
                    <?php endif; ?>
                </span>
            </div>

            <div class="asset-stats">
                <?php 
                    $attiviCnt = count(array_filter($asset_list, fn($x)=>!isset($x['attivo']) || $x['attivo']==1));
                    $nonAttiviCnt = count($asset_list) - $attiviCnt;
                ?>
                <div class="stat-box active">
                    <span class="num"><?= count($asset_list) ?></span>
                    <span class="lbl">Totali in Intervento</span>
                </div>
                <div class="stat-box" style="background:#d1fae5; border-color:#a7f3d0; border-width:2px;">
                    <span class="num" style="color:#065f46;"><?= $attiviCnt ?></span>
                    <span class="lbl">Attivi</span>
                </div>
                <div class="stat-box" style="<?= $nonAttiviCnt>0 ? 'background:#fee2e2; border-color:#fecaca; border-width:2px;' : '' ?>">
                    <span class="num" style="color:<?= $nonAttiviCnt>0 ? '#991b1b' : '#64748b' ?>;"><?= $nonAttiviCnt ?></span>
                    <span class="lbl">Non Attivi</span>
                </div>
            </div>

            <table class="asset-table">
                <thead>
                    <tr>
                        <th style="width:26px;">#</th>
                        <th style="width:28%;">Asset</th>
                        <th style="width:12%;">Codice</th>
                        <th style="width:18%;">Marca / Modello</th>
                        <th style="width:12%;">Matricola</th>
                        <th style="width:10%;">Installazione</th>
                        <th style="width:10%;">Garanzia</th>
                        <th style="width:10%;">Stato</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($asset_list as $idx => $a): ?>
                    <tr>
                        <td style="text-align:center; font-weight:700; color:#64748b;"><?= $idx+1 ?></td>
                        <td>
                            <div style="font-weight:700; color:#0f172a; font-size:11px;"><?= esc($a['descrizione'] ?? 'Asset #'.$a['id']) ?></div>
                            <?php if (!empty($a['cliente_nome']) && $a['cliente_nome'] != $intervento['cliente']): ?>
                                <div style="font-size:9px; color:#94a3b8;"><?= esc($a['cliente_nome']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge-code"><?= esc($a['codice'] ?? '-') ?></span></td>
                        <td style="font-size:11px;"><?= esc(trim(($a['marca'] ?? '').' '.($a['modello'] ?? ''))) ?: '<span style="color:#cbd5e1;">-</span>' ?></td>
                        <td style="font-family:monospace; font-size:10px;"><?= esc($a['matricola'] ?? '-') ?></td>
                        <td style="font-size:10px;"><?= !empty($a['data_installazione']) ? esc(date('d/m/Y', strtotime($a['data_installazione']))) : '<span style="color:#cbd5e1;">-</span>' ?></td>
                        <td style="font-size:10px;"><?= !empty($a['garanzia']) ? esc(date('d/m/Y', strtotime($a['garanzia']))) : '<span style="color:#cbd5e1;">-</span>' ?></td>
                        <td>
                            <?php if (isset($a['attivo']) && $a['attivo']==0): ?>
                                <span style="background:#fee2e2; color:#991b1b; border:1.5px solid #fecaca; border-radius:12px; padding:2px 7px; font-size:8px; font-weight:800;">NON ATTIVO</span>
                            <?php else: ?>
                                <span class="badge-active">✓ ATTIVO</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="signature" style="margin-top:28px;">
                <div class="sig-box">
                    <div class="sig-line">Verifica Asset • Tecnico</div>
                    <div class="sig-sub">Conferma presenza e stato asset</div>
                </div>
                <div class="sig-box">
                    <div class="sig-line">Cliente • Presa Visione Asset</div>
                    <div class="sig-sub">Conferma asset presenti presso sede</div>
                </div>
            </div>
            <div class="copyright-footer">© Softline Cloud Srl - Gestionale Assistenza</div>
        </div>
    </div>
    <?php endif; ?>

    <div class="footer">
        <div style="display:flex; align-items:center; gap:12px;">
            <span>📄 Rapporto #<?= esc($intervento['id']) ?> • <?= esc($intervento['cliente'] ?? '') ?><?= !empty($asset_list) ? ' • '.count($asset_list).' asset' : ' • Nessun asset' ?> • A4</span>
            <span style="opacity:0.5;">|</span>
            <span>Generato: <?= date('d/m/Y H:i:s') ?></span>
        </div>
        <div><?= !empty($asset_list) ? 'Pag. 1-2' : 'Pag. 1' ?> • © Softline Cloud Srl - Gestionale Assistenza</div>
    </div>
    <!-- Copyright fisso a piè di ogni pagina stampata -->
    <div class="copyright-fixed">© Softline Cloud Srl - Gestionale Assistenza</div>

    <div class="no-print" style="padding:14px 20px; background:#f8fafc; border-top:1px solid #e2e8f0; display:flex; justify-content:center; gap:10px;">
        <button onclick="window.print()" class="btn-print">🖨️ Stampa A4</button>
        <button onclick="if(window.parent && window.parent.chiudiStampa) window.parent.chiudiStampa(); else window.close();" class="btn-secondary">✕ Chiudi Modale</button>
    </div>
</div>
</div>
</body>
</html>

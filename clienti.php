<?php
session_start();

// =========================================================
// PROTEZIONE LOGIN - solo utenti loggati
// Stesso blocco di form_asset.php
// =========================================================
// ADATTA QUESTA RIGA AL TUO login.php:
// Il tuo login, dopo aver verificato la password, deve fare:
//   $_SESSION['user_id'] = $utente['id'];  // o l'id che usi tu
// Se il tuo login usa un'altra chiave (es. $_SESSION['utente_id']
// o $_SESSION['logged_in'] = true), aggiungila qui sotto.
// =========================================================
$isLoggedIn = !empty($_SESSION['user_id'])
    || !empty($_SESSION['utente_id'])
    || !empty($_SESSION['logged_in']);

if (!$isLoggedIn) {
    // 1) Chiamate API / AJAX (fetch): niente redirect HTML,
    //    altrimenti il JS riceverebbe la pagina di login al posto del JSON.
    $isApi = isset($_GET['api'])
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Non autorizzato. Effettua il login.']);
        exit;
    }

    // 2) Pagina normale e POST: redirect al login con ritorno qui
    //    Cambia 'login.php' se la tua pagina di login si chiama diversamente.
    $returnUrl = $_SERVER['REQUEST_URI'] ?? 'clienti.php';
    header('Location: login.php?redirect=' . urlencode($returnUrl));
    exit;
}

require 'db.php';
require __DIR__ . '/presenza.php';
// --- Migrazione campi extra clienti: SQLite (assistenza.db) + MySQL ---
// PRIMA usava SHOW COLUMNS (solo MySQL): su SQLite andava in errore e le colonne non venivano mai create.
$colonneClientiDebug = '';
try{
    $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    $colonneEsistenti = [];
    if($driver === 'sqlite'){
        foreach($pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC) as $r){
            $colonneEsistenti[] = strtolower((string)($r['name'] ?? ''));
        }
    } else {
        foreach($pdo->query("SHOW COLUMNS FROM clienti")->fetchAll(PDO::FETCH_COLUMN) as $c){
            $colonneEsistenti[] = strtolower((string)$c);
        }
    }
    // Rinomina colonna regime -> note (conserva i dati gia' presenti)
    if(!in_array('note', $colonneEsistenti, true) && in_array('regime', $colonneEsistenti, true)){
        $pdo->exec("ALTER TABLE clienti RENAME COLUMN regime TO note");
        $colonneEsistenti = array_values(array_diff($colonneEsistenti, ['regime']));
        $colonneEsistenti[] = 'note';
    }
    $colonneDaAggiungere = [
        'sdi' => "VARCHAR(16)",
        'pec' => "VARCHAR(255)",
        'telefono_ref' => "VARCHAR(50)",
        'email_ref' => "VARCHAR(255)",
        'note' => "VARCHAR(100)",
    ];
    foreach($colonneDaAggiungere as $col => $def){
        if(!in_array(strtolower($col), $colonneEsistenti, true)){
            // SQLite: ADD COLUMN "nome" TIPO - MySQL: ADD COLUMN `nome` TIPO
            $q = ($driver === 'sqlite') ? ('"' . $col . '"') : ('`' . $col . '`');
            $pdo->exec("ALTER TABLE clienti ADD COLUMN $q $def");
            $colonneEsistenti[] = strtolower($col);
        }
    }
    $colonneClientiDebug = implode(',', $colonneEsistenti);
}catch(Throwable $e){
    $colonneClientiDebug = 'ERRORE-MIGRAZIONE: ' . $e->getMessage();
    error_log("Migrazione clienti campi extra fallita: " . $e->getMessage());
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $azione = $_POST['azione'] ?? '';
    try {
        $n = function($k){ $v = trim($_POST[$k] ?? ''); return $v === '' ? null : $v; };
        if ($azione === 'inserimento') {
            $ragione = trim($_POST['ragione_sociale'] ?? '');
            if($ragione === '') throw new Exception('Ragione sociale obbligatoria');
            $sql = "INSERT INTO clienti (ragione_sociale, partita_iva, codice_fiscale, codice, indirizzo, telefono, email, citta, cap, provincia, mappa, sdi, pec, telefono_ref, email_ref, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $pdo->prepare($sql)->execute([
                $ragione,
                $n('partita_iva'),
                $n('codice_fiscale'),
                $n('codice'),
                $n('indirizzo'),
                $n('telefono'),
                $n('email'),
                $n('citta'),
                $n('cap'),
                $n('provincia'),
                $n('mappa'),
                $n('sdi'),
                $n('pec'),
                $n('telefono_ref'),
                $n('email_ref'),
                $n('note')
            ]);
            header("Location: clienti.php?status=created");
            exit;
        } elseif ($azione === 'modifica') {
            $id = intval($_POST['id'] ?? 0);
            if($id <= 0) throw new Exception('ID cliente non valido');
            $ragione = trim($_POST['ragione_sociale'] ?? '');
            if($ragione === '') throw new Exception('Ragione sociale obbligatoria');
            $sql = "UPDATE clienti SET ragione_sociale=?, partita_iva=?, codice_fiscale=?, codice=?, indirizzo=?, telefono=?, email=?, citta=?, cap=?, provincia=?, mappa=?, sdi=?, pec=?, telefono_ref=?, email_ref=?, note=? WHERE id=?";
            $pdo->prepare($sql)->execute([
                $ragione,
                $n('partita_iva'),
                $n('codice_fiscale'),
                $n('codice'),
                $n('indirizzo'),
                $n('telefono'),
                $n('email'),
                $n('citta'),
                $n('cap'),
                $n('provincia'),
                $n('mappa'),
                $n('sdi'),
                $n('pec'),
                $n('telefono_ref'),
                $n('email_ref'),
                $n('note'),
                $id
            ]);
            header("Location: clienti.php?status=updated");
            exit;
        } elseif ($azione === 'cancella' || $azione === 'elimina' || $azione === 'delete') {
            $id = intval($_POST['id'] ?? 0);
            if($id <= 0) throw new Exception('ID cliente non valido');
            // SENIOR: verifica interventi collegati
            $cnt = 0;
            try{
                $chk = $pdo->prepare("SELECT COUNT(*) FROM interventi WHERE cliente_id = ?");
                $chk->execute([$id]);
                $cnt = (int)$chk->fetchColumn();
            }catch(Throwable $e){ $cnt = 0; }
            if($cnt > 0){
                header("Location: clienti.php?status=blocked&count=".$cnt);
                exit;
            }
            // nessun intervento collegato -> cancella
            $pdo->prepare("DELETE FROM clienti WHERE id=?")->execute([$id]);
            header("Location: clienti.php?status=deleted");
            exit;
        }
    } catch (Throwable $e) { 
        error_log("Errore cliente (".$azione."): " . $e->getMessage()); 
        header("Location: clienti.php?status=error&msg=".urlencode($e->getMessage()));
        exit;
    }
    header("Location: clienti.php"); exit;
}
$clienti = $pdo->query("SELECT * FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();
$totali = count($clienti);
$status = $_GET['status'] ?? '';
$statusCount = intval($_GET['count'] ?? 0);
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Clienti - Gestione Assistenza</title>
<style>
:root{--blu:#0056b3;--blu2:#0ea5e9;--bg:#f1f5f9;--card:#ffffff;--border:#e2e8f0;--text:#1e293b;--muted:#64748b;--celeste:#e0f2fe;--celeste2:#f0f9ff}
*{box-sizing:border-box}
body{margin:0;font-family:'Inter','Segoe UI',Arial,sans-serif;background:var(--bg);color:var(--text);line-height:1.6}
.header{background:var(--card);border-bottom:1px solid var(--border);padding:14px 22px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;position:sticky;top:0;z-index:100;box-shadow:0 1px 10px rgba(0,0,0,0.04)}
.header-left{display:flex;align-items:center;gap:12px}
.header-left h1{margin:0;font-size:18px;font-weight:800;color:var(--blu)}
.header-left .count{background:var(--celeste);color:var(--blu);padding:4px 10px;border-radius:20px;font-size:12px;font-weight:700;border:1px solid #bae6fd}
.btn{border:none;border-radius:8px;padding:9px 16px;font-weight:700;font-size:13px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;transition:.15s;text-decoration:none}
.btn-primary{background:linear-gradient(135deg,#16a34a,#22c55e);color:white;box-shadow:0 2px 8px rgba(34,197,94,0.3)}
.btn-primary:hover{transform:translateY(-1px)}
.btn-secondary{background:white;border:1px solid var(--border);color:var(--text)}
.btn-secondary:hover{background:#f8fafc}
.btn-blue{background:var(--blu);color:white}
.btn-danger{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}
.btn-danger:hover{background:#fecaca}
.main{max-width:1280px;margin:0 auto;padding:18px}
.toolbar{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:12px 14px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:space-between;margin-bottom:16px;box-shadow:0 1px 3px rgba(0,0,0,0.04)}
.search-wrap{flex:1;min-width:260px;position:relative}
.search-wrap input{width:100%;padding:10px 40px 10px 36px;border:1px solid var(--border);border-radius:10px;font-size:14px;background:#f8fafc;transition:.15s}
.search-wrap input:focus{outline:none;background:white;border-color:var(--blu2);box-shadow:0 0 0 3px #e0f2fe}
.search-wrap .icon{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--muted)}
.search-wrap .clear-icon{position:absolute;right:8px;top:50%;transform:translateY(-50%);width:26px;height:26px;border-radius:50%;border:none;background:#e2e8f0;color:#475569;cursor:pointer;font-size:12px;font-weight:700;display:none;align-items:center;justify-content:center}
.search-wrap .clear-icon.show{display:flex}
.search-wrap .clear-icon:hover{background:#cbd5e1;color:#0f172a}
.table-card{background:var(--card);border:1px solid var(--border);border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,0.04)}
.table-scroll{overflow:auto;max-height:calc(100vh - 180px)}
table{width:100%;border-collapse:collapse;min-width:780px}
thead th{position:sticky;top:0;z-index:2;background:linear-gradient(90deg,#0056b3,#0ea5e9);color:white;padding:12px 14px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;text-align:left;white-space:nowrap}
tbody td{padding:12px 14px;border-top:1px solid #f1f5f9;font-size:13.5px;vertical-align:middle}
tbody tr:hover{background:#f0f9ff}
.client-name{font-weight:700;color:var(--blu);cursor:pointer;display:flex;align-items:center;gap:8px}
.client-name:hover{text-decoration:underline}
.avatar{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#dbeafe,#bfdbfe);color:var(--blu);display:inline-flex;align-items:center;justify-content:center;font-weight:800;font-size:12px;flex-shrink:0}
.link{color:var(--blu);text-decoration:none;font-weight:600}
.link:hover{text-decoration:underline}
.badge{display:inline-flex;padding:3px 8px;border-radius:20px;font-size:11px;font-weight:700}
.badge-tel{background:#dcfce7;color:#166534;border:1px solid #bbf7d0}
.badge-mail{background:#e0f2fe;color:#0c4a6e;border:1px solid #bae6fd}
.btn-asset{background:#0f172a;color:white;padding:6px 10px;border-radius:7px;font-size:11px;font-weight:700;border:none;cursor:pointer}
.btn-doc{background:linear-gradient(180deg,#0ea5e9 0%,#0284c7 100%);color:white;padding:6px 10px;border-radius:7px;font-size:11px;font-weight:700;border:none;cursor:pointer;text-decoration:none;display:inline-block;white-space:nowrap}
.btn-doc:hover{background:#0284c7}
.btn-asset:hover{background:#1e293b}
.btn-icon{width:32px;height:32px;border-radius:7px;border:1px solid var(--border);background:white;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:14px}
.btn-icon:hover{background:#f8fafc}
.btn-icon-del{color:#991b1b;border-color:#fca5a5;background:#fee2e2}
.btn-icon-del:hover{background:#fecaca}
.btn-icon-edit{color:#0c4a6e;border-color:#7dd3fc;background:#e0f2fe}
.modal-overlay{display:none;position:fixed;inset:0;z-index:10005;background:rgba(15,23,42,0.6);backdrop-filter:blur(6px);padding:12px;overflow:auto;align-items:center;justify-content:center}
.modal-overlay.show{display:flex !important}
.modal-box{background:#f0f9ff;border:1.5px solid #7dd3fc;border-radius:14px;width:100%;max-width:500px;max-height:min(85vh, 85dvh);margin:auto;box-shadow:0 16px 40px rgba(0,0,0,0.22);animation:slideDown .20s ease;overflow:hidden;display:flex;flex-direction:column;}
#modalAsset .modal-box, #modalStampaAsset .modal-box{ max-width:820px; }
@keyframes slideDown{from{transform:translateY(-16px);opacity:0}to{transform:translateY(0);opacity:1}}
.modal-header{background:white;padding:10px 14px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:12px}
.modal-header h2{margin:0;font-size:16px;font-weight:800;color:var(--blu)}
.modal-header .close{width:32px;height:32px;border-radius:8px;border:1px solid var(--border);background:white;cursor:pointer;font-size:18px;line-height:1}
.modal-body{padding:12px 14px; max-height:60vh; overflow:auto;background:#f8fcff}
.form-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.form-group{display:flex;flex-direction:column;gap:4px}
.form-group.full{grid-column:1/-1}
.form-group label{font-size:11px;font-weight:700;color:#334155;text-transform:uppercase;letter-spacing:0.3px}
.form-group input{padding:8px 10px;border:1px solid var(--border);border-radius:8px;font-size:13px}
.form-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px;padding-top:12px;border-top:1px solid var(--border)}
.detail-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.detail-item{background:white;border:1px solid var(--border);border-radius:8px;padding:10px}
.detail-item b{display:block;font-size:10px;color:var(--muted);text-transform:uppercase;margin-bottom:4px}
.print-header{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:16px}
.print-header h1{margin:0;font-size:20px;color:var(--blu)}
.print-meta{font-size:12px;color:var(--muted);text-align:right}
.print-section{margin-top:20px}
.print-section h3{margin:0 0 10px;font-size:13px;color:#0056b3;border-left:4px solid #0056b3;padding-left:8px;text-transform:uppercase;letter-spacing:0.5px}
.print-table{width:100%;border-collapse:collapse;font-size:13px}
.print-table th{background:#0f172a;color:white;padding:8px 10px;text-align:left;font-size:11px;text-transform:uppercase}
.print-table td{padding:8px 10px;border-bottom:1px solid #e2e8f0}
@media(max-width:700px){.form-grid{grid-template-columns:1fr}.table-scroll{max-height:none}table{min-width:560px}}
/* SENIOR: modale modifica - scroll solo se serve (prima overflow:hidden tagliava i campi nuovi in fondo) */
#modalModificaCliente .modal-box-modifica{max-width:560px;width:92%;max-height:min(92vh,92dvh) !important;overflow:hidden !important;box-sizing:border-box}
#modalModificaCliente .modal-box-modifica .modal-body{max-height:calc(92vh - 110px) !important;overflow:hidden !important;overflow-x:hidden !important;overflow-y:auto !important}
#modalModificaCliente .form-grid{grid-template-columns:1fr 1fr;gap:10px}
#modalModificaCliente .form-group.full{grid-column:1/-1}
#modalModificaCliente input[readonly]{background:#f1f5f9 !important;color:#64748b !important;cursor:not-allowed !important;border:1px dashed #cbd5e1 !important;pointer-events:none}
@media(max-width:640px){#modalModificaCliente .modal-box-modifica{width:96% !important;max-width:96% !important} #modalModificaCliente .form-grid{grid-template-columns:1fr !important}}
/* EVIDENZIA ETICHETTE - solo modali Dettagli e Modifica cliente (regole aggiuntive) */
#modalDettagli .detail-item b{display:block;background:#e0f2fe;color:#0056b3;border-left:3px solid #0ea5e9;border-radius:6px;padding:4px 8px}
#modalModificaCliente .form-group label{display:inline-block;align-self:flex-start;background:#e0f2fe;color:#0056b3;border-left:3px solid #0ea5e9;border-radius:6px;padding:3px 8px}
/* SENIOR TOAST SYSTEM */
#toastContainer{position:fixed;top:20px;right:20px;z-index:20000;display:flex;flex-direction:column;gap:10px;pointer-events:none}
.toast{pointer-events:auto;min-width:300px;max-width:440px;padding:14px 16px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.18);font-weight:700;display:flex;align-items:center;gap:12px;animation:toastSlideIn .35s ease;position:relative}
.toast-success{background:#dcfce7;border:1.5px solid #86efac;color:#14532d}
.toast-error{background:#fee2e2;border:1.5px solid #fca5a5;color:#991b1b}
.toast-warning{background:#fef3c7;border:1.5px solid #fcd34d;color:#92400e}
.toast-info{background:#e0f2fe;border:1.5px solid #7dd3fc;color:#0c4a6e}
.toast-confirm{background:#fff;border:1.5px solid #0ea5e9;color:#0f172a}
.toast button{border:none;border-radius:6px;padding:6px 12px;font-weight:700;cursor:pointer}
.toast .btn-toast-yes{background:#0ea5e9;color:#fff}
.toast .btn-toast-no{background:#e2e8f0;color:#334155}
.toast .btn-toast-close{background:#fff;border:1px solid #e2e8f0;color:#64748b;padding:2px 8px}
@keyframes toastSlideIn{from{transform:translateX(100%);opacity:0}to{transform:translateX(0);opacity:1}}
@keyframes toastSlideOut{from{transform:translateX(0);opacity:1}to{transform:translateX(100%);opacity:0}}
</style>
</head>
<body>
<!-- CLIENTI-V3-SQLITE: sdi pec telefono_ref email_ref note mappa | COLONNE-DB: <?= htmlspecialchars($colonneClientiDebug) ?> -->
<div id="toastContainer"></div>
<div class="header">
  <div class="header-left">
    <h1>👥 Clienti</h1>
    <span class="count"><?= $totali ?> totali</span>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <button type="button" class="btn" style="background:linear-gradient(135deg,#0ea5e9,#2563eb);color:white;box-shadow:0 2px 8px rgba(14,165,233,0.3);" onclick="apriImportClienti()">📥 Importa Clienti</button>
    <button type="button" class="btn btn-primary" onclick="apriNuovoCliente()">➕ Nuovo Cliente</button>
  </div>
</div>
<div class="main">
  <div class="toolbar">
    <div class="search-wrap">
      <span class="icon">🔍</span>
      <input type="text" id="searchClienti" placeholder="Cerca per ragione sociale, codice, telefono..." onkeyup="filtraClienti()" oninput="toggleClearIcon()" autocomplete="off">
      <button type="button" id="clearSearch" class="clear-icon" onclick="pulisciRicerca()" title="Pulisci ricerca">✕</button>
    </div>
    <div style="font-size:12px;color:#64748b">Trovati: <b id="countVisibili"><?= $totali ?></b> • Clicca sul nome per dettagli</div>
  </div>
  <div class="table-card">
    <div class="table-scroll">
      <table id="tabClienti">
        <thead>
          <tr>
            <th style="min-width:220px">Cliente</th>
            <th>Codice</th>
            <th>Telefono</th>
            <th>Email</th>
            <th style="width:90px">Asset</th>
            <th style="width:110px">Documento</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($clienti as $c): 
            $iniziali = strtoupper(mb_substr($c['ragione_sociale'],0,2));
            $telPulito = preg_replace('/[^0-9+]/', '', $c['telefono'] ?? '');
          ?>
          <tr>
            <td>
              <div class="client-name" onclick="apriDettagli(this)"
                data-id="<?= $c['id'] ?>"
                data-ragione="<?=htmlspecialchars($c['ragione_sociale'])?>" 
                data-codice="<?=htmlspecialchars($c['codice'] ?? '')?>"
                data-piva="<?=htmlspecialchars($c['partita_iva'] ?? '')?>"
                data-cf="<?=htmlspecialchars($c['codice_fiscale'] ?? '')?>"
                data-email="<?=htmlspecialchars($c['email'] ?? '')?>" 
                data-tel="<?=htmlspecialchars($c['telefono'] ?? '')?>" 
                data-indirizzo="<?=htmlspecialchars($c['indirizzo'] ?? '')?>"
                data-indirizzo-full="<?=htmlspecialchars(trim(($c['indirizzo'] ?? '') . ' ' . ($c['citta'] ?? '') . ' ' . ($c['cap'] ?? '') . ' ' . ($c['provincia'] ?? '')))?>"
                data-citta="<?=htmlspecialchars($c['citta'] ?? '')?>"
                data-cap="<?=htmlspecialchars($c['cap'] ?? '')?>"
                data-provincia="<?=htmlspecialchars($c['provincia'] ?? '')?>"
                data-mappa="<?=htmlspecialchars($c['mappa'] ?? '')?>"
                data-sdi="<?=htmlspecialchars($c['sdi'] ?? '')?>"
                data-pec="<?=htmlspecialchars($c['pec'] ?? '')?>"
                data-telefono-ref="<?=htmlspecialchars($c['telefono_ref'] ?? '')?>"
                data-email-ref="<?=htmlspecialchars($c['email_ref'] ?? '')?>"
                data-note="<?=htmlspecialchars($c['note'] ?? '')?>">
                <span class="avatar"><?= $iniziali ?></span>
                <span><?=htmlspecialchars($c['ragione_sociale'])?></span>
              </div>
            </td>
            <td><span class="badge" style="background:#f1f5f9;color:#334155;border:1px solid #e2e8f0"><?=htmlspecialchars($c['codice'] ?? '—')?></span></td>
            <td>
              <?php if(!empty($c['telefono'])): ?>
                <a href="tel:<?= $telPulito ?>" class="link"><span class="badge badge-tel">📞 <?=htmlspecialchars($c['telefono'])?></span></a>
              <?php else: ?><span style="color:#94a3b8">—</span><?php endif; ?>
            </td>
            <td>
              <?php if(!empty($c['email'])): ?>
                <a href="mailto:<?=htmlspecialchars($c['email'])?>" class="link"><span class="badge badge-mail">✉️ <?=htmlspecialchars($c['email'])?></span></a>
              <?php else: ?><span style="color:#94a3b8">—</span><?php endif; ?>
            </td>
            <td><button class="btn-asset" onclick="apriAsset(<?= $c['id'] ?>, '<?= htmlspecialchars($c['ragione_sociale'], ENT_QUOTES) ?>')">📦 Asset</button></td>
            <td><a class="btn-doc" href="materiale.php?cliente=<?= urlencode($c['ragione_sociale']) ?>" title="Mostra tutti i documenti di <?= htmlspecialchars($c['ragione_sociale'], ENT_QUOTES) ?> e inseriscine uno nuovo">🧾 Documento</a></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div id="modalNuovoCliente" class="modal-overlay" onclick="if(event.target===this) chiudiNuovoCliente()">
  <div class="modal-box">
    <div class="modal-header">
      <h2>➕ Nuovo Cliente</h2>
      <button class="close" onclick="chiudiNuovoCliente()">✕</button>
    </div>
    <div class="modal-body">
      <form action="clienti.php" method="POST">
        <input type="hidden" name="azione" value="inserimento">
        <div class="form-grid">
          <div class="form-group full">
            <label>Ragione Sociale *</label>
            <input type="text" name="ragione_sociale" placeholder="Es. Rossi Srl" required>
          </div>
          <div class="form-group">
            <label>Codice Cliente</label>
            <input type="text" name="codice" placeholder="CLI001">
          </div>
          <div class="form-group">
            <label>Partita IVA</label>
            <input type="text" name="partita_iva" placeholder="01234567890">
          </div>
          <div class="form-group">
            <label>Telefono</label>
            <input type="text" name="telefono" placeholder="02 1234567">
          </div>
          <div class="form-group">
            <label>Email</label>
            <input type="email" name="email" placeholder="info@rossi.it">
          </div>
          <div class="form-group full">
            <label>Indirizzo completo</label>
            <input type="text" name="indirizzo" placeholder="Via, città, CAP, provincia">
          </div>
          <div class="form-group">
            <label>Città</label>
            <input type="text" name="citta" placeholder="Milano">
          </div>
          <div class="form-group">
            <label>CAP / Provincia</label>
            <div style="display:flex;gap:8px">
              <input type="text" name="cap" placeholder="20100" style="flex:1">
              <input type="text" name="provincia" placeholder="MI" style="flex:1">
            </div>
          </div>
        </div>
        <div class="form-actions">
          <button type="button" class="btn btn-secondary" onclick="chiudiNuovoCliente()">Annulla</button>
          <button type="submit" class="btn btn-primary">✓ Salva Cliente</button>
        </div>
      </form>
    </div>
  </div>
</div>

<div id="modalModificaCliente" class="modal-overlay" onclick="if(event.target===this) chiudiModificaCliente()">
  <div class="modal-box modal-box-modifica" style="max-width:560px;width:92%;max-height:min(92vh,92dvh);overflow:hidden;display:flex;flex-direction:column">
    <div class="modal-header">
      <h2>✏️ Modifica Cliente</h2>
      <button class="close" onclick="chiudiModificaCliente()">✕</button>
    </div>
    <div class="modal-body" style="max-height:calc(92vh - 110px);overflow-y:auto;overflow-x:hidden;padding:14px 16px">
      <form action="clienti.php" method="POST" id="formModificaCliente">
        <input type="hidden" name="azione" value="modifica">
        <input type="hidden" name="id" id="mod_id">
        <div class="form-grid" style="gap:10px">
          <div class="form-group full">
            <label>Ragione Sociale *</label>
            <input type="text" name="ragione_sociale" id="mod_ragione_sociale" required>
          </div>
          <div class="form-group">
            <label>Codice Cliente 🔒</label>
            <input type="text" name="codice" id="mod_codice" readonly style="background:#f1f5f9;color:#64748b;cursor:not-allowed;border:1px dashed #cbd5e1">
          </div>
          <div class="form-group">
            <label>Partita IVA 🔒</label>
            <input type="text" name="partita_iva" id="mod_partita_iva" readonly style="background:#f1f5f9;color:#64748b;cursor:not-allowed;border:1px dashed #cbd5e1">
          </div>
          <div class="form-group">
            <label>Codice Fiscale</label>
            <input type="text" name="codice_fiscale" id="mod_codice_fiscale">
          </div>
          <div class="form-group">
            <label>Telefono</label>
            <input type="text" name="telefono" id="mod_telefono">
          </div>
          <div class="form-group">
            <label>Email</label>
            <input type="email" name="email" id="mod_email">
          </div>
          <div class="form-group">
            <label>Città</label>
            <input type="text" name="citta" id="mod_citta">
          </div>
          <div class="form-group">
            <label>Indirizzo</label>
            <input type="text" name="indirizzo" id="mod_indirizzo">
          </div>
          <div class="form-group">
            <label>CAP / Provincia</label>
            <div style="display:flex;gap:6px">
              <input type="text" name="cap" id="mod_cap" style="flex:1">
              <input type="text" name="provincia" id="mod_provincia" style="flex:1">
            </div>
          </div>
          <div class="form-group">
            <label>Codice SDI</label>
            <input type="text" name="sdi" id="mod_sdi" placeholder="Es. M5UXCR1">
          </div>
          <div class="form-group">
            <label>PEC</label>
            <input type="email" name="pec" id="mod_pec" placeholder="pec@azienda.it">
          </div>
          <div class="form-group">
            <label>Telefono Referente</label>
            <input type="text" name="telefono_ref" id="mod_telefono_ref" placeholder="Telefono referente">
          </div>
          <div class="form-group">
            <label>Email Referente</label>
            <input type="email" name="email_ref" id="mod_email_ref" placeholder="referente@azienda.it">
          </div>
          <div class="form-group">
            <label>Note</label>
            <input type="text" name="note" id="mod_note" placeholder="Note sul cliente">
          </div>
          <div class="form-group">
            <label>Link Mappa</label>
            <input type="text" name="mappa" id="mod_mappa" placeholder="https://maps...">
          </div>
        </div>
        <div class="form-actions" style="margin-top:12px">
          <button type="button" class="btn btn-secondary" onclick="chiudiModificaCliente()">Annulla</button>
          <button type="submit" class="btn btn-primary">💾 Aggiorna</button>
        </div>
      </form>
    </div>
  </div>
</div>

<div id="modalDettagli" class="modal-overlay" onclick="if(event.target===this) chiudiDettagli()">
  <div class="modal-box" style="max-width:640px">
    <div class="modal-header">
      <h2 id="titoloDettagli">Dettagli Cliente</h2>
      <button class="close" onclick="chiudiDettagli()">✕</button>
    </div>
    <div class="modal-body">
      <div id="contenutoDettagli"></div>
      <div class="form-actions" style="justify-content:space-between">
        <div style="display:flex;gap:8px">
          <button class="btn btn-secondary" onclick="chiudiDettagli()">Chiudi</button>
          <button class="btn btn-danger" id="btnEliminaDettagli" onclick="confermaCancellaDaDettagli()">🗑️ Elimina</button>
        </div>
        <button class="btn" style="background:linear-gradient(135deg,#0ea5e9,#2563eb);color:white" onclick="apriModificaDaDettagli()">✏️ Modifica</button>
      </div>
    </div>
  </div>
</div>

<div id="modalAsset" class="modal-overlay" onclick="if(event.target===this) chiudiAsset()" style="z-index:10010">
  <div class="modal-box" style="max-width:900px">
    <div class="modal-header">
      <div style="display:flex;align-items:center;gap:10px">
        <h2>📦 Asset - <span id="nomeClienteAsset"></span></h2>
        <span id="countAsset" style="background:#e0f2fe;color:#0056b3;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:700;border:1px solid #bae6fd;display:none">0</span>
      </div>
      <div style="display:flex;gap:8px;align-items:center">
        <button class="btn btn-secondary" onclick="apriStampaAsset()" style="padding:6px 12px;font-size:12px">🖨️ Stampa</button>
        <button class="close" onclick="chiudiAsset()">✕</button>
      </div>
    </div>
    <div class="modal-body">
      <div id="listaAsset" style="background:white;border:1px solid #e2e8f0;border-radius:10px;padding:12px;min-height:120px">Caricamento...</div>
      <div class="form-actions">
        <button class="btn btn-secondary" onclick="chiudiAsset()">Chiudi</button>
      </div>
    </div>
  </div>
</div>

<div id="modalStampaAsset" class="modal-overlay" onclick="if(event.target===this) chiudiStampaAsset()" style="z-index:10011">
  <div class="modal-box" style="max-width:900px;background:white;border:1.5px solid #0056b3;overflow:visible">
    <div class="modal-header" style="background:white;border-bottom:2px solid #0056b3">
      <h2 style="color:#0056b3">🖨️ Anteprima di stampa</h2>
      <button class="close" onclick="chiudiStampaAsset()">✕</button>
    </div>
    <div class="modal-body" style="background:white;overflow:visible">
      <div id="stampaContenuto"></div>
    </div>
    <div class="form-actions" style="background:white">
      <button class="btn btn-secondary" onclick="chiudiStampaAsset()">Chiudi</button>
      <button class="btn btn-blue" onclick="eseguiStampa()">🖨️ Stampa</button>
    </div>
  </div>
</div>

<script>
// SENIOR TOAST SYSTEM
function showToast(msg, type='info', duration=4500){
  const cont=document.getElementById('toastContainer');
  if(!cont) return;
  const toast=document.createElement('div');
  toast.className='toast toast-'+type;
  const icon = type==='success'?'✅':type==='error'?'⛔':type==='warning'?'⚠️':'ℹ️';
  toast.innerHTML=`<span style="font-size:18px">${icon}</span><span style="flex:1">${msg}</span><button class="btn-toast-close" onclick="this.parentElement.remove()">✖</button>`;
  cont.appendChild(toast);
  setTimeout(()=>{
    toast.style.animation='toastSlideOut .35s ease forwards';
    setTimeout(()=>toast.remove(),350);
  }, duration);
}
function showConfirmToast(msg, onConfirm){
  const cont=document.getElementById('toastContainer');
  const toast=document.createElement('div');
  toast.className='toast toast-confirm';
  toast.innerHTML=`<span style="font-size:18px">❓</span><span style="flex:1">${msg}</span><div style="display:flex;gap:6px"><button class="btn-toast-yes">Sì</button><button class="btn-toast-no">No</button></div>`;
  cont.appendChild(toast);
  toast.querySelector('.btn-toast-yes').onclick=()=>{ toast.remove(); onConfirm(); };
  toast.querySelector('.btn-toast-no').onclick=()=>{ toast.remove(); };
}

function apriNuovoCliente(){
  const m=document.getElementById('modalNuovoCliente');
  m.classList.add('show'); m.style.display='flex';
  document.body.style.overflow='hidden';
}
function chiudiNuovoCliente(){
  const m=document.getElementById('modalNuovoCliente');
  m.classList.remove('show'); m.style.display='none';
  document.body.style.overflow='';
}
function toggleClearIcon(){
  const input=document.getElementById('searchClienti');
  const btn=document.getElementById('clearSearch');
  if(!btn) return;
  if(input.value.length>0){btn.classList.add('show');} else {btn.classList.remove('show');}
}
function pulisciRicerca(){
  const input=document.getElementById('searchClienti');
  input.value='';
  const btn=document.getElementById('clearSearch');
  if(btn) btn.classList.remove('show');
  filtraClienti();
  input.focus();
}
function filtraClienti(){
  const f=document.getElementById('searchClienti').value.toLowerCase();
  const tr=document.querySelectorAll('#tabClienti tbody tr');
  let vis=0;
  tr.forEach(r=>{
    const t=r.textContent.toLowerCase();
    const s=t.includes(f);
    r.style.display=s?'':'none';
    if(s) vis++;
  });
  document.getElementById('countVisibili').textContent=vis;
  toggleClearIcon();
}
let _currentDettagliData=null;
function apriDettagli(el){
  const d=el.dataset;
  _currentDettagliData=d;
  const maps="https://www.google.com/maps/search/?api=1&query="+encodeURIComponent(d.indirizzoFull||d.indirizzo||'');
  document.getElementById('titoloDettagli').textContent=d.ragione;
  document.getElementById('contenutoDettagli').innerHTML=`
    <div class="detail-grid">
      <div class="detail-item"><b>Ragione Sociale</b>${d.ragione}</div>
      <div class="detail-item"><b>Codice</b>${d.codice||'—'}</div>
      <div class="detail-item"><b>Partita IVA</b>${d.piva||'—'}</div>
      <div class="detail-item"><b>Codice Fiscale</b>${d.cf||'—'}</div>
      <div class="detail-item"><b>Email</b>${d.email?'<a href="mailto:'+d.email+'">'+d.email+'</a>':'—'}</div>
      <div class="detail-item"><b>Telefono</b>${d.tel?'<a href="tel:'+d.tel+'">'+d.tel+'</a>':'—'}</div>
      <div class="detail-item" style="grid-column:1/-1"><b>Indirizzo</b>${(d.indirizzoFull||d.indirizzo)?'<a href="'+maps+'" target="_blank">📍 '+(d.indirizzoFull||d.indirizzo)+' - Apri in Maps</a>':'—'}</div>
      <div class="detail-item"><b>Città</b>${d.citta||'—'}</div>
      <div class="detail-item"><b>CAP</b>${d.cap||'—'}</div>
      <div class="detail-item"><b>Provincia</b>${d.provincia||'—'}</div>
      <div class="detail-item"><b>Codice SDI</b>${d.sdi||'—'}</div>
      <div class="detail-item"><b>PEC</b>${d.pec?'<a href="mailto:'+d.pec+'">'+d.pec+'</a>':'—'}</div>
      <div class="detail-item"><b>Telefono Referente</b>${d.telefonoRef?'<a href="tel:'+d.telefonoRef+'">'+d.telefonoRef+'</a>':'—'}</div>
      <div class="detail-item"><b>Email Referente</b>${d.emailRef?'<a href="mailto:'+d.emailRef+'">'+d.emailRef+'</a>':'—'}</div>
      <div class="detail-item"><b>Note</b>${d.note||'—'}</div>
      <div class="detail-item"><b>Link Mappa</b>${d.mappa?'<a href="'+d.mappa+'" target="_blank">📍 Apri link mappa</a>':'—'}</div>
    </div>`;
  const m=document.getElementById('modalDettagli');
  m.classList.add('show'); m.style.display='flex';
  document.body.style.overflow='hidden';
}
function chiudiDettagli(){
  const m=document.getElementById('modalDettagli');
  m.classList.remove('show'); m.style.display='none';
  document.body.style.overflow='';
}
function apriModificaDaDettagli(){
  if(!_currentDettagliData) return;
  chiudiDettagli();
  setTimeout(()=>{ apriModificaCliente(_currentDettagliData); }, 150);
}
function apriModificaCliente(d){
  document.getElementById('mod_id').value=d.id||'';
  document.getElementById('mod_ragione_sociale').value=d.ragione||'';
  document.getElementById('mod_codice').value=d.codice||'';
  document.getElementById('mod_partita_iva').value=d.piva||'';
  document.getElementById('mod_codice_fiscale').value=d.cf||'';
  document.getElementById('mod_telefono').value=d.tel||'';
  document.getElementById('mod_email').value=d.email||'';
  document.getElementById('mod_indirizzo').value=d.indirizzo||'';
  document.getElementById('mod_citta').value=d.citta||'';
  document.getElementById('mod_cap').value=d.cap||'';
  document.getElementById('mod_provincia').value=d.provincia||'';
  document.getElementById('mod_sdi').value=d.sdi||'';
  document.getElementById('mod_pec').value=d.pec||'';
  document.getElementById('mod_telefono_ref').value=d.telefonoRef||'';
  document.getElementById('mod_email_ref').value=d.emailRef||'';
  document.getElementById('mod_note').value=d.note||'';
  document.getElementById('mod_mappa').value=d.mappa||'';
  const m=document.getElementById('modalModificaCliente');
  m.classList.add('show'); m.style.display='flex';
  document.body.style.overflow='hidden';
}
function chiudiModificaCliente(){
  const m=document.getElementById('modalModificaCliente');
  if(!m) return;
  m.classList.remove('show'); m.style.display='none';
  document.body.style.overflow='';
}
function confermaCancellaCliente(id, nome){
  showConfirmToast(`Cancellare cliente "${nome}"?`, ()=>{
    const f=document.createElement('form');
    f.method='POST'; f.action='clienti.php';
    f.innerHTML=`<input type="hidden" name="azione" value="cancella"><input type="hidden" name="id" value="${id}">`;
    document.body.appendChild(f); f.submit();
  });
}
function confermaCancellaDaDettagli(){
  if(!_currentDettagliData) return;
  const id=_currentDettagliData.id;
  const nome=_currentDettagliData.ragione||'cliente';
  chiudiDettagli();
  setTimeout(()=>{ confermaCancellaCliente(id, nome); }, 200);
}
function apriAsset(id,nome){
  document.getElementById('nomeClienteAsset').textContent=nome;
  document.getElementById('listaAsset').innerHTML='<div style="padding:20px;text-align:center;color:#64748b">⏳ Caricamento asset...</div>';
  const badge=document.getElementById('countAsset');
  if(badge) badge.style.display='none';
  const m=document.getElementById('modalAsset');
  m.classList.add('show'); m.style.display='flex';
  document.body.style.overflow='hidden';
  fetch('get_asset_json.php?cliente_id='+id)
    .then(r=>r.text())
    .then(h=>{
      document.getElementById('listaAsset').innerHTML=h||'<div style="padding:24px;text-align:center;color:#64748b"><div style="font-size:32px">📦</div>Nessun asset trovato.</div>';
      const checks=document.getElementById('listaAsset').querySelectorAll('input[type=checkbox]').length;
      const rows=document.getElementById('listaAsset').querySelectorAll('tr').length;
      const cnt=checks>0?checks:(rows>0?rows-1:0);
      if(badge){badge.textContent=cnt+' asset'; badge.style.display='inline-flex';}
    })
    .catch(e=>{
      document.getElementById('listaAsset').innerHTML='<div style="color:#dc2626;padding:12px">Errore: '+e+'</div>';
    });
}
function chiudiAsset(){
  const m=document.getElementById('modalAsset');
  m.classList.remove('show'); m.style.display='none';
  document.body.style.overflow='';
}
function apriStampaAsset(){
  const nome=document.getElementById('nomeClienteAsset').textContent||'Cliente';
  const lista=document.getElementById('listaAsset').innerHTML;
  if(!lista || lista.includes('Caricamento')){showToast('Attendi il caricamento degli asset.', 'warning'); return;}
  const dataOra=new Date().toLocaleString('it-IT', {day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit'});
  const count=document.getElementById('countAsset')?document.getElementById('countAsset').textContent:'';
  document.getElementById('stampaContenuto').innerHTML=`
    <div class="print-header">
      <div>
        <h1>Report Asset</h1>
        <div class="cliente-big">Cliente: <b>${nome}</b></div>
        <div style="font-size:12px;color:#64748b;margin-top:6px">Inventario apparecchiature censite</div>
      </div>
      <div class="print-meta">
        <div><b>Data di stampa:</b><br>${dataOra}</div>
        <div style="margin-top:8px"><b>Totale:</b><br>${count}</div>
      </div>
    </div>
    <div class="print-section">
      <h3>Elenco apparecchiature - ${nome}</h3>
      <div style="background:white;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;padding:12px;overflow:visible">${lista}</div>
    </div>
    <div style="margin-top:16px;padding:10px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;font-size:12px">
      <b>Nota:</b> Documento intestato a <b>${nome}</b> - Data stampa ${dataOra} - Verificare matricole e garanzie. Uso interno.
    </div>
    <div style="margin-top:20px;padding:12px 0;border-top:1px solid #e2e8f0;font-size:11px;color:#94a3b8;display:flex;justify-content:space-between">
      <span>Intestato a: <b>${nome}</b></span>
      <span>Stampato il ${dataOra}</span>
    </div>
  `;
  const m=document.getElementById('modalStampaAsset');
  m.classList.add('show'); m.style.display='flex';
}
function chiudiStampaAsset(){
  const m=document.getElementById('modalStampaAsset');
  m.classList.remove('show'); m.style.display='none';
}
function eseguiStampa(){window.print();}

function apriImportClienti(){
  // Modale eliminata: esecuzione diretta, senza aprire alcuna modale.
  window.location.href='importa_clienti.php?_t='+Date.now();
}

document.addEventListener('keydown',e=>{
  if(e.key==='Escape'){
    chiudiStampaAsset();
    chiudiAsset();
    chiudiDettagli();
    chiudiNuovoCliente();
    chiudiModificaCliente();
  }
});

// Toast per status da PHP
document.addEventListener('DOMContentLoaded', ()=>{
  const params=new URLSearchParams(window.location.search);
  const st=params.get('status');
  if(st==='blocked'){
    showToast('Interventi collegati, NON cancellabile!', 'error', 6000);
  } else if(st==='deleted'){
    showToast('Cliente cancellato correttamente.', 'success');
  } else if(st==='created'){
    showToast('Cliente creato con successo.', 'success');
  } else if(st==='updated'){
    showToast('Cliente aggiornato con successo.', 'success');
  } else if(st==='error'){
    showToast('Errore: '+(params.get('msg')||'operazione fallita'), 'error');
  }
  if(st){ history.replaceState(null,'',window.location.pathname); }
});
</script>

</body>
</html>

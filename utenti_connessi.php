<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$tecnicoId = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
if ($tecnicoId <= 0) { header('Location: login.php'); exit; }
if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > 3600)) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) { $p = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']); }
    session_destroy(); header('Location: login.php?timeout=1'); exit;
}
$_SESSION['last_activity'] = time();
require __DIR__ . '/db.php';
$dbPrincipale = $dbPathPrincipale ?? $dbPath;
$isAdmin = false;
try {
    $pdoAdmin = new PDO('sqlite:' . $dbPrincipale);
    $pdoAdmin->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $st = $pdoAdmin->prepare('SELECT abilitato FROM tecnici WHERE id = :id');
    $st->execute([':id' => $tecnicoId]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r && (int)$r['abilitato'] === 1) { $isAdmin = true; }
    $pdoAdmin = null;
} catch (Throwable $e) { error_log('utenti_connessi admin: ' . $e->getMessage()); }
if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial;padding:30px;text-align:center}</style></head><body><h2>Accesso negato</h2><p>Solo amministratore puo vedere gli utenti connessi.</p><p><a href="index.php">Torna alla Dashboard</a></p></body></html>';
    exit;
}
// CSRF per Chiudi
if (empty($_SESSION['csrf_utenti'])) $_SESSION['csrf_utenti'] = bin2hex(random_bytes(32));
$csrfUtenti = $_SESSION['csrf_utenti'];
$msgChiudi = '';
$errChiudi = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'chiudi_sessione') {
    $tok = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_utenti'] ?? '', $tok)) {
        $errChiudi = 'Token CSRF non valido. Ricarica la pagina.';
    } else {
        $sidDaChiudere = trim($_POST['session_id'] ?? '');
        $motivoChiudi = trim($_POST['motivo'] ?? 'Chiusa da amministratore');
        if ($sidDaChiudere === '') {
            $errChiudi = 'Sessione non indicata.';
        } elseif ($sidDaChiudere === session_id()) {
            $errChiudi = 'Non puoi chiudere la tua sessione. Apri utenti_connessi da un altro browser se vuoi chiudere questa.';
        } else {
            try {
                $pdoChiudi = new PDO('sqlite:' . $dbPrincipale);
                $pdoChiudi->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdoChiudi->exec("CREATE TABLE IF NOT EXISTS sessioni_bloccate (session_id TEXT PRIMARY KEY, tecnico_id INTEGER, bloccato_da INTEGER, motivo TEXT, bloccato_il TEXT)");
                // Trova tecnico della sessione da chiudere per messaggio
                $stFind = $pdoChiudi->prepare("SELECT tecnico_id, nome FROM presenza_sessioni WHERE session_id = :sid");
                $stFind->execute([':sid' => $sidDaChiudere]);
                $rowFind = $stFind->fetch(PDO::FETCH_ASSOC);
                // 1) Metti in lista bloccate: al prossimo clic il browser verra buttato fuori da presenza.php
                $pdoChiudi->prepare("INSERT OR REPLACE INTO sessioni_bloccate (session_id, tecnico_id, bloccato_da, motivo, bloccato_il) VALUES (:sid, :tid, :da, :motivo, :quando)")
                    ->execute([':sid' => $sidDaChiudere, ':tid' => $rowFind['tecnico_id'] ?? 0, ':da' => $tecnicoId, ':motivo' => $motivoChiudi, ':quando' => date('Y-m-d H:i:s')]);
                // 2) Togli subito dalla lista visibile
                $pdoChiudi->prepare("DELETE FROM presenza_sessioni WHERE session_id = :sid")->execute([':sid' => $sidDaChiudere]);
                // 3) Prova a cancellare il file di sessione fisico, cosi il logout e immediato anche se non clicca
                try {
                    $sessPath = session_save_path();
                    if ($sessPath === '') $sessPath = sys_get_temp_dir();
                    $fileSess = rtrim($sessPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sess_' . $sidDaChiudere;
                    // Sicurezza: solo se il nome e alfanumerico e virgola/trattino
                    if (preg_match('/^[a-zA-Z0-9,\-]+$/', $sidDaChiudere) && is_file($fileSess)) @unlink($fileSess);
                } catch (Throwable $e) {}
                $pdoChiudi = null;
                $msgChiudi = 'Connessione chiusa per ' . ($rowFind['nome'] ?? 'tecnico') . ' (sessione ' . substr($sidDaChiudere, 0, 8) . '...). Al prossimo clic verra portato al login.';
            } catch (Throwable $e) { $errChiudi = 'Errore chiusura: ' . $e->getMessage(); }
        }
    }
}
if (file_exists(__DIR__ . '/presenza.php')) require __DIR__ . '/presenza.php';
$utenti = [];
$oraOra = time();
try {
    $pdoLista = new PDO('sqlite:' . $dbPrincipale);
    $pdoLista->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdoLista->exec("CREATE TABLE IF NOT EXISTS presenza_sessioni (session_id TEXT PRIMARY KEY, tecnico_id INTEGER, nome TEXT, username TEXT, login_time TEXT, last_activity INTEGER, pagina_corrente TEXT, menu TEXT, ip TEXT, user_agent TEXT)");
    $pdoLista->exec("DELETE FROM presenza_sessioni WHERE last_activity < " . ($oraOra - 3600));
    $q = $pdoLista->query("SELECT * FROM presenza_sessioni ORDER BY tecnico_id ASC, last_activity DESC");
    $utenti = $q->fetchAll(PDO::FETCH_ASSOC);
    $pdoLista = null;
} catch (Throwable $e) { error_log('utenti_connessi lista: ' . $e->getMessage()); }
function esc($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function formatDurata($secondi) { if ($secondi < 60) return $secondi . ' sec'; if ($secondi < 3600) return floor($secondi/60) . ' min'; $h = floor($secondi/3600); $m = floor(($secondi % 3600)/60); return $h . 'h ' . $m . 'm'; }
function loginTimeToTs($val, $fallback) {
    if ($val === null || $val === '') return (int)$fallback;
    if (is_numeric($val)) { $n = (int)$val; return $n > 1000000000 ? $n : (int)$fallback; }
    $ts = strtotime((string)$val); return $ts === false ? (int)$fallback : (int)$ts;
}
function browserDaUA($ua) {
    $ua = (string)$ua;
    if (stripos($ua, 'Edg/') !== false || stripos($ua, 'Edge') !== false) return 'Edge';
    if (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) return 'Opera';
    if (stripos($ua, 'Chrome') !== false) return 'Chrome';
    if (stripos($ua, 'Firefox') !== false) return 'Firefox';
    if (stripos($ua, 'Safari') !== false) return 'Safari';
    if (stripos($ua, 'MSIE') !== false || stripos($ua, 'Trident') !== false) return 'IE';
    return 'Altro';
}
$tecniciDistinti = count(array_unique(array_column($utenti, 'tecnico_id')));
$miaSessione = session_id();
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Utenti Connessi - per Sessione</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<meta http-equiv="refresh" content="30">
<style>body{margin:0;padding:14px;background:#f4f6f9;font-family:system-ui,Arial,sans-serif}.card{border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.06);border:1px solid #e2e8f0}.card-header{background:linear-gradient(180deg,#0d3b66 0%, #1d4e89 100%);color:white;font-weight:700;border-radius:12px 12px 0 0 !important}.badge-dot{width:10px;height:10px;border-radius:50%;display:inline-block}</style>
</head>
<body>
<div class="container-fluid">
<div class="d-flex justify-content-between align-items-center mb-3">
<h4 class="m-0" style="color:#0c4a6e"><i class="bi bi-people-fill"></i> Utenti Connessi <span class="badge bg-primary"><?= count($utenti) ?> sessioni</span> <span class="badge bg-secondary"><?= $tecniciDistinti ?> tecnici</span></h4>
<div class="d-flex gap-2"><span class="badge bg-dark">Admin</span><a href="index.php" class="btn btn-outline-secondary btn-sm">Torna alla Dashboard</a><button onclick="location.reload()" class="btn btn-primary btn-sm"><i class="bi bi-arrow-clockwise"></i> Aggiorna</button></div>
</div>
<?php if ($msgChiudi): ?><div class="alert alert-success py-2 small"><?= esc($msgChiudi) ?></div><?php endif; ?>
<?php if ($errChiudi): ?><div class="alert alert-danger py-2 small"><?= esc($errChiudi) ?></div><?php endif; ?>
<div class="alert alert-info py-2 small"><i class="bi bi-info-circle"></i> <b>Una riga = un browser.</b> Stesso tecnico da Chrome + Firefox = 2 righe. Aggiornamento ogni 30 sec. <b>Connesso</b> = attivo negli ultimi 5 min. Dopo 60 min senza attivita la sessione sparisce. Se un tecnico fa logout da un browser, sparisce solo quella riga, l'altro browser resta.</div>
<div class="card"><div class="card-header"><i class="bi bi-list"></i> Sessioni attive - <?= date('d/m/Y H:i:s') ?></div>
<div class="card-body p-0"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
<thead class="table-light"><tr><th>Tecnico</th><th>Browser</th><th>Ora connessione</th><th>Connesso da</th><th>Ultima attivita</th><th>Menu / Pagina</th><th>IP</th><th>Stato</th><th>Azione</th></tr></thead><tbody>
<?php if (empty($utenti)): ?>
<tr><td colspan="9" class="text-center text-muted py-4">Nessuna sessione attiva.<br><span class="small">Ogni pagina deve includere <code>presenza.php</code> dopo <code>db.php</code>.</span></td></tr>
<?php else: ?>
<?php foreach ($utenti as $u):
  $last = (int)($u['last_activity'] ?? 0); $idle = $oraOra - $last;
  $loginTs = loginTimeToTs($u['login_time'] ?? '', $last); $connessoDa = $oraOra - $loginTs;
  $isMe = ($u['session_id'] === $miaSessione);
  if ($idle <= 300) { $stato='Connesso'; $colore='#22c55e'; $badge='bg-success'; }
  elseif ($idle <= 900) { $stato='Inattivo'; $colore='#f59e0b'; $badge='bg-warning text-dark'; }
  else { $stato='Assente'; $colore='#ef4444'; $badge='bg-danger'; }
?>
<tr>
<td><b><?= esc($u['nome'] ?: ('Tecnico ' . $u['tecnico_id'])) ?></b><br><span class="small text-muted"><?= esc($u['username'] ?? '') ?> <?= $isMe ? '<span class="badge bg-primary">Tu - questa sessione</span>' : '' ?></span><br><span class="small text-muted">ID sess: <?= esc(substr((string)$u['session_id'], 0, 8)) ?>...</span></td>
<td><span class="badge bg-light text-dark border"><?= esc(browserDaUA($u['user_agent'] ?? '')) ?></span></td>
<td><?= $loginTs ? esc(date('d/m/Y H:i', $loginTs)) : '-' ?><br><span class="small text-muted"><?= $loginTs ? esc(date('H:i:s', $loginTs)) : '' ?></span></td>
<td><?= formatDurata(max(0, $connessoDa)) ?></td>
<td><?= $last ? date('H:i:s', $last) : '-' ?><br><span class="small text-muted"><?= $idle < 60 ? 'ora' : formatDurata($idle) . ' fa' ?></span></td>
<td><b><?= esc($u['menu'] ?: $u['pagina_corrente']) ?></b><br><span class="small text-muted"><?= esc($u['pagina_corrente'] ?? '') ?></span></td>
<td><span class="small"><?= esc($u['ip'] ?? '') ?></span></td>
<td><span class="badge <?= $badge ?>"><span class="badge-dot" style="background:<?= $colore ?>"></span> <?= $stato ?></span></td>
<td>
<?php if (!$isMe): ?>
<button type="button" class="btn btn-danger btn-sm" onclick="apriModalChiudi('<?= esc($u['session_id']) ?>', '<?= esc($u['nome']) ?>', '<?= esc(browserDaUA($u['user_agent'] ?? '')) ?>')"><i class="bi bi-x-circle"></i> Chiudi</button>
<?php else: ?>
<span class="small text-muted">Tu</span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody></table></div></div></div>
</div>
<!-- MODALE CONFERMA CHIUDI SESSIONE -->
<div id="modalChiudi" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:10000;align-items:center;justify-content:center;padding:20px 12px" onclick="if(event.target===this) this.style.display='none'">
  <div style="background:white;border-radius:12px;max-width:520px;width:100%;box-shadow:0 12px 40px rgba(0,0,0,.25);overflow:hidden">
    <div style="background:#dc3545;color:white;padding:14px 18px;display:flex;justify-content:space-between;align-items:center"><div><b>Chiudere la connessione?</b></div><button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('modalChiudi').style.display='none'">Chiudi</button></div>
    <div style="padding:18px;font-size:14px;line-height:1.55;color:#1e293b">
      <p class="mb-2">Stai per chiudere la connessione di <b id="chiudiNome"></b> (<span id="chiudiBrowser"></span>).</p>
      <p class="mb-2 small text-muted">Al prossimo clic quel browser verra portato alla pagina di login. Se stava modificando qualcosa, il lavoro non salvato andra perso. Il suo lavoro gia salvato resta.</p>
      <form method="POST" id="formChiudi">
        <input type="hidden" name="azione" value="chiudi_sessione">
        <input type="hidden" name="csrf_token" value="<?= esc($csrfUtenti) ?>">
        <input type="hidden" name="session_id" id="chiudiSessionId" value="">
        <label class="form-label small">Motivo (facoltativo)</label>
        <input type="text" name="motivo" class="form-control form-control-sm" placeholder="Es. manutenzione, utente bloccato" value="Chiusa da amministratore">
        <div class="d-flex gap-2 justify-content-end mt-3">
          <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('modalChiudi').style.display='none'">Annulla</button>
          <button type="submit" class="btn btn-danger"><i class="bi bi-x-circle"></i> Si, chiudi connessione</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
function apriModalChiudi(sid, nome, browser) {
  document.getElementById('chiudiSessionId').value = sid;
  document.getElementById('chiudiNome').textContent = nome;
  document.getElementById('chiudiBrowser').textContent = browser;
  document.getElementById('modalChiudi').style.display = 'flex';
}
</script>
</body></html>

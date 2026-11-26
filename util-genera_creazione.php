<?php
declare(strict_types=1);

/**
 * genera_creazione.php - VERSIONE DIRETTA + RISULTATI PROFESSIONALI
 * Da mettere nella STESSA cartella di db.php (es. TEST/)
 *
 * Eseguendo questo file crea DIRETTAMENTE:
 *   assistenza_vuoto.db
 * con la stessa struttura di assistenza.db ma SENZA dati,
 * e mostra una pagina risultati professionale (WEB) o un report formattato (CLI).
 *
 * Uso WEB:  http://tuo-sito/TEST/genera_creazione.php
 *           http://tuo-sito/TEST/genera_creazione.php?out=mio_vuoto.db
 * Uso CLI:  php genera_creazione.php [mio_vuoto.db]
 */

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server');
$inizio = microtime(true);

// 1) Percorso da db.php - PRIMA di qualsiasi echo (session_start in db.php)
require __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
// $pdo, $dbPath, $dbPathPrincipale, $inConsultazione

// Variabili per il report
$successo = false;
$erroreMsg = '';
$inputDb = '';
$outputDb = '';
$oggetti = [];
$creati = [];
$verifica = [];
$dimensione = 0;
$durata = 0;
$conteggi = ['table' => 0, 'index' => 0, 'trigger' => 0, 'view' => 0];

try {
    $inputDb = $dbPathPrincipale ?? ($dbPath ?? null);
    if (!is_string($inputDb) || $inputDb === '') {
        throw new RuntimeException('db.php non ha fornito $dbPathPrincipale. Controlla db.php');
    }

    $outputDb = dirname($inputDb) . DIRECTORY_SEPARATOR . 'assistenza_vuoto.db';

    if ($isCli) {
        if (!empty($argv[1])) {
            $outParam = $argv[1];
            if (strpos($outParam, ':') === false && substr($outParam, 0, 1) !== '/' && substr($outParam, 0, 1) !== '\\' && strpos($outParam, DIRECTORY_SEPARATOR) === false) {
                $outputDb = dirname($inputDb) . DIRECTORY_SEPARATOR . basename($outParam);
            } else {
                $outputDb = $outParam;
            }
        }
    } else {
        if (!empty($_GET['out'])) {
            $outputDb = dirname($inputDb) . DIRECTORY_SEPARATOR . basename($_GET['out']);
        }
    }

    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException("Estensione pdo_sqlite non attiva su questo server.");
    }
    if (!is_file($inputDb)) {
        throw new RuntimeException("File sorgente non trovato: " . $inputDb);
    }

    // SICUREZZA: mai sovrascrivere il DB reale
    $realInput = realpath($inputDb);
    $realOutput = realpath($outputDb);
    if ($realOutput !== false && $realInput !== false && $realOutput === $realInput) {
        throw new RuntimeException("Sicurezza: il file di output coincide con il DB reale. Usa un nome diverso con ?out=altro_nome.db");
    }
    if (basename($outputDb) === basename($inputDb)) {
        throw new RuntimeException("Sicurezza: il nome di output è uguale a quello del DB reale. Usa ad esempio assistenza_vuoto.db");
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        $pdo = new PDO('sqlite:' . $inputDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    $userVersion = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
    $applicationId = (int) $pdo->query('PRAGMA application_id')->fetchColumn();
    $encoding = (string) $pdo->query('PRAGMA encoding')->fetchColumn();
    if ($encoding === '') $encoding = 'UTF-8';

    $stmt = $pdo->query("
        SELECT type, name, sql FROM sqlite_master
        WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%'
        ORDER BY
          CASE type WHEN 'table' THEN 1 WHEN 'index' THEN 2 WHEN 'trigger' THEN 3 WHEN 'view' THEN 4 ELSE 5 END,
          name
    ");
    $oggetti = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // CREAZIONE DIRETTA
    if (file_exists($outputDb)) {
        if (!unlink($outputDb)) {
            throw new RuntimeException("Impossibile eliminare il vecchio file: " . $outputDb . " - Controlla i permessi su IIS");
        }
    }

    $pdoVuoto = new PDO('sqlite:' . $outputDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdoVuoto->exec('PRAGMA encoding = "' . $encoding . '";');
    $pdoVuoto->exec('PRAGMA foreign_keys = OFF;');
    $pdoVuoto->beginTransaction();
    try {
        foreach ($oggetti as $obj) {
            $sql = trim((string) $obj['sql']);
            if (substr($sql, -1) !== ';') $sql .= ';';
            $pdoVuoto->exec($sql);
            $creati[] = ['type' => $obj['type'], 'name' => $obj['name'], 'stato' => 'OK'];
            if (isset($conteggi[$obj['type']])) $conteggi[$obj['type']]++;
        }
        $pdoVuoto->exec('PRAGMA user_version = ' . $userVersion . ';');
        $pdoVuoto->exec('PRAGMA application_id = ' . $applicationId . ';');
        $pdoVuoto->commit();
    } catch (Throwable $e) {
        $pdoVuoto->rollBack();
        $pdoVuoto = null;
        if (file_exists($outputDb)) @unlink($outputDb);
        throw $e;
    }
    $pdoVuoto->exec('PRAGMA foreign_keys = ON;');
    $pdoVuoto = null;

    // VERIFICA: tutte le tabelle devono essere a 0 righe
    $pdoCheck = new PDO('sqlite:' . $outputDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tabelle = $pdoCheck->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tabelle as $t) {
        $righe = (int) $pdoCheck->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $t) . '"')->fetchColumn();
        $verifica[] = ['tabella' => $t, 'righe' => $righe, 'stato' => $righe === 0 ? 'Vuota' : 'NON VUOTA'];
        if ($righe !== 0) throw new RuntimeException("Verifica fallita: tabella $t non è vuota ($righe righe)");
    }
    $pdoCheck = null;

    $dimensione = file_exists($outputDb) ? (int) filesize($outputDb) : 0;
    $durata = microtime(true) - $inizio;
    $successo = true;

} catch (Throwable $e) {
    $erroreMsg = $e->getMessage();
    $durata = microtime(true) - $inizio;
    $successo = false;
}

// ============================================================
// OUTPUT CLI - report formattato
// ============================================================
if ($isCli) {
    $linea = str_repeat('=', 70) . PHP_EOL;
    echo $linea;
    if ($successo) {
        echo "  DATABASE VUOTO CREATO CON SUCCESSO" . PHP_EOL;
    } else {
        echo "  ERRORE NELLA CREAZIONE" . PHP_EOL;
    }
    echo $linea;
    echo "Sorgente   : " . $inputDb . PHP_EOL;
    echo "Destinazione: " . $outputDb . PHP_EOL;
    echo "Data       : " . date('d/m/Y H:i:s') . PHP_EOL;
    echo "Durata     : " . number_format($durata, 2) . " s" . PHP_EOL;
    if ($successo) {
        echo "Dimensione : " . number_format($dimensione, 0, ',', '.') . " byte" . PHP_EOL;
        echo "Tabelle    : " . $conteggi['table'] . " | Indici: " . $conteggi['index'] . " | Trigger: " . $conteggi['trigger'] . " | Viste: " . $conteggi['view'] . PHP_EOL;
        echo str_repeat('-', 70) . PHP_EOL;
        echo "VERIFICA TABELLE (tutte a 0 righe):" . PHP_EOL;
        foreach ($verifica as $v) {
            echo "  [OK] " . str_pad($v['tabella'], 30) . " righe: " . $v['righe'] . PHP_EOL;
        }
    } else {
        echo "Errore     : " . $erroreMsg . PHP_EOL;
    }
    echo $linea;
    exit($successo ? 0 : 1);
}

// ============================================================
// OUTPUT WEB - pagina professionale
// ============================================================
header('Content-Type: text/html; charset=utf-8');
$titolo = $successo ? 'Database vuoto creato' : 'Errore nella creazione';
$coloreBanner = $successo ? '#15803d' : '#b91c1c';
$bgBanner = $successo ? '#dcfce7' : '#fee2e2';
$icona = $successo ? '✓' : '✕';
$totOggetti = count($creati);
$dimensioneFormattata = $dimensione > 0 ? number_format($dimensione, 0, ',', '.') . ' byte' : '-';
if ($dimensione >= 1024) $dimensioneFormattata = number_format($dimensione / 1024, 1, ',', '.') . ' KB';
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($titolo) ?> - Generazione Database</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;font-family:Segoe UI,system-ui,-apple-system,Arial,sans-serif;background:#f1f5f9;color:#0f172a}
  .topbar{background:#0f172a;color:#fff;padding:16px 24px;display:flex;justify-content:space-between;align-items:center}
  .topbar b{font-size:18px;letter-spacing:.2px}
  .topbar span{font-size:13px;color:#94a3b8}
  .wrap{max-width:980px;margin:24px auto;padding:0 16px 32px}
  .banner{background:<?= $bgBanner ?>;border:1px solid <?= $coloreBanner ?>;border-radius:12px;padding:18px 20px;display:flex;gap:14px;align-items:flex-start}
  .banner .icon{width:44px;height:44px;border-radius:50%;background:<?= $coloreBanner ?>;color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;flex-shrink:0}
  .banner h1{margin:0;font-size:22px;color:<?= $coloreBanner ?>}
  .banner p{margin:6px 0 0;color:#334155;font-size:14px;line-height:1.5}
  .cards{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin:16px 0}
  @media(max-width:700px){.cards{grid-template-columns:repeat(2,1fr)}}
  .card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px}
  .card small{display:block;color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:.8px;margin-bottom:6px}
  .card b{font-size:20px}
  .card span{font-size:13px;color:#334155}
  .panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:16px}
  .panel-head{padding:14px 16px;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center}
  .panel-head h2{margin:0;font-size:15px}
  .panel-head span{font-size:12px;color:#64748b}
  .row{display:flex;justify-content:space-between;gap:16px;padding:11px 16px;border-bottom:1px solid #f1f5f9;font-size:14px}
  .row:last-child{border-bottom:0}
  .row dt{color:#64748b}
  .row dd{margin:0;text-align:right;word-break:break-all;font-weight:600}
  table{width:100%;border-collapse:collapse;font-size:14px}
  th{ text-align:left;padding:11px 16px;background:#f8fafc;color:#64748b;font-size:12px;text-transform:uppercase;letter-spacing:.6px}
  td{padding:10px 16px;border-top:1px solid #f1f5f9}
  .badge{display:inline-block;padding:3px 9px;border-radius:999px;font-size:12px;font-weight:700}
  .badge-ok{background:#dcfce7;color:#15803d}
  .badge-tipo{background:#e0e7ff;color:#3730a3;text-transform:uppercase;font-size:11px}
  .actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px}
  .btn{display:inline-block;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:600;font-size:14px}
  .btn-primary{background:#0f172a;color:#fff}
  .btn-secondary{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
  .muted{color:#64748b;font-size:13px;line-height:1.6}
  code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:13px}
</style>
</head>
<body>
<div class="topbar"><b>Generazione Database Vuoto</b><span><?= date('d/m/Y H:i:s') ?> &nbsp;•&nbsp; <?= htmlspecialchars(basename($inputDb ?: 'assistenza.db')) ?> → <?= htmlspecialchars(basename($outputDb ?: '')) ?></span></div>
<div class="wrap">

  <div class="banner">
    <div class="icon"><?= $icona ?></div>
    <div>
      <h1><?= htmlspecialchars($titolo) ?></h1>
      <?php if ($successo): ?>
        <p>Il database <b><?= htmlspecialchars(basename($outputDb)) ?></b> è stato creato con la stessa struttura del database sorgente, ma senza alcun dato. Tutte le tabelle risultano vuote e verificate.</p>
      <?php else: ?>
        <p><b>Non è stato creato alcun database.</b> <?= htmlspecialchars($erroreMsg) ?></p>
        <p class="muted">Controlla che <code>assistenza.db</code> esista nel percorso indicato da <code>db.php</code> e che la cartella di destinazione sia scrivibile da IIS.</p>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($successo): ?>
  <div class="cards">
    <div class="card"><small>Oggetti creati</small><b><?= $totOggetti ?></b><br><span><?= $conteggi['table'] ?> tabelle • <?= $conteggi['index'] ?> indici • <?= $conteggi['trigger'] ?> trigger • <?= $conteggi['view'] ?> viste</span></div>
    <div class="card"><small>Tabelle verificate</small><b><?= count($verifica) ?></b><br><span>Tutte a 0 righe</span></div>
    <div class="card"><small>Dimensione file</small><b><?= htmlspecialchars($dimensioneFormattata) ?></b><br><span>File vuoto, solo struttura</span></div>
    <div class="card"><small>Tempo impiegato</small><b><?= number_format($durata, 2, ',', '.') ?> s</b><br><span>Generazione completata</span></div>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Dettagli operazione</h2><span>Riepilogo percorsi</span></div>
    <dl style="margin:0">
      <div class="row"><dt>Database sorgente</dt><dd><?= htmlspecialchars($inputDb) ?></dd></div>
      <div class="row"><dt>Database vuoto creato</dt><dd><?= htmlspecialchars($outputDb) ?></dd></div>
      <div class="row"><dt>Database in uso (sessione)</dt><dd><?= htmlspecialchars($dbPath ?? '-') ?> <?= !empty($inConsultazione) ? '(in consultazione backup, usato comunque il principale)' : '' ?></dd></div>
      <div class="row"><dt>Stato</dt><dd><span class="badge badge-ok">✓ Verificato - 0 righe in tutte le tabelle</span></dd></div>
    </dl>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Struttura ricreata</h2><span><?= $totOggetti ?> oggetti</span></div>
    <table>
      <tr><th>Tipo</th><th>Nome</th><th style="text-align:right">Stato</th></tr>
      <?php foreach ($creati as $c): ?>
      <tr>
        <td><span class="badge badge-tipo"><?= htmlspecialchars($c['type']) ?></span></td>
        <td><b><?= htmlspecialchars($c['name']) ?></b></td>
        <td style="text-align:right"><span class="badge badge-ok">✓ Creato</span></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <div class="panel">
    <div class="panel-head"><h2>Verifica contenuto</h2><span>Controllo righe per tabella</span></div>
    <table>
      <tr><th>Tabella</th><th style="text-align:right">Righe</th><th style="text-align:right">Esito</th></tr>
      <?php foreach ($verifica as $v): ?>
      <tr>
        <td><?= htmlspecialchars($v['tabella']) ?></td>
        <td style="text-align:right"><?= (int)$v['righe'] ?></td>
        <td style="text-align:right"><span class="badge badge-ok">✓ Vuota</span></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>

  <?php else: ?>
  <div class="panel" style="margin-top:16px">
    <div class="panel-head"><h2>Dettagli errore</h2></div>
    <dl style="margin:0">
      <div class="row"><dt>Database sorgente</dt><dd><?= htmlspecialchars($inputDb ?: '-') ?></dd></div>
      <div class="row"><dt>Destinazione</dt><dd><?= htmlspecialchars($outputDb ?: '-') ?></dd></div>
      <div class="row"><dt>Errore</dt><dd style="color:#b91c1c"><?= htmlspecialchars($erroreMsg) ?></dd></div>
    </dl>
  </div>
  <?php endif; ?>

  <div class="actions">
    <a class="btn btn-primary" href="<?= htmlspecialchars($_SERVER['PHP_SELF'] ?? 'genera_creazione.php') ?>">↻ Esegui di nuovo</a>
    <a class="btn btn-secondary" href="gestione_db.php">Vai a Gestione DB</a>
    <a class="btn btn-secondary" href="dashboard.php">Torna alla Dashboard</a>
  </div>
  <p class="muted" style="margin-top:14px">File generato da <code>genera_creazione.php</code> • Sorgente letta da <code>db.php</code> • Il database originale non è stato modificato.</p>

</div>
</body>
</html>

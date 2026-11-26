<?php
declare(strict_types=1);

/**
 * util-pannello.php - PANNELLO PROCEDURE
 * Da mettere nella STESSA cartella di db.php e dei file util-*.php (es. TEST/)
 *
 * Permette di eseguire da un form:
 *  - util-genera_creazione.php
 *  - util-primo_admin.php
 *  - util-leggi_database.php
 *  - util-leggi_database_completo.php
 *  - util-installazione.php
 *
 * Il form imposta come action il file scelto e passa i parametri in GET.
 * Se JavaScript è disattivato, il pannello fa il redirect da PHP.
 */

// Se arriva una scelta dal form senza JS, reindirizza al file util scelto
$whitelist = [
    'util-genera_creazione.php',
    'util-primo_admin.php',
    'util-leggi_database.php',
    'util-leggi_database_completo.php',
    'util-installazione.php',
];
if (isset($_GET['procedura']) && in_array($_GET['procedura'], $whitelist, true)) {
    $procedura = $_GET['procedura'];
    $params = $_GET;
    unset($params['procedura'], $params['conferma']);
    // La conferma è obbligatoria
    if (empty($_GET['conferma'])) {
        $erroreConferma = true;
    } else {
        // Se il file non esiste, non reindirizzare, mostra errore sotto
        if (!is_file(__DIR__ . DIRECTORY_SEPARATOR . $procedura)) {
            $erroreFileMancante = $procedura;
        } else {
            $query = http_build_query($params);
            $url = $procedura . ($query !== '' ? '?' . $query : '');
            header('Location: ' . $url);
            exit;
        }
    }
}

// Info DB da db.php (se disponibile) - senza bloccare il pannello se manca
$dbPathPrincipale = null;
$dbPath = null;
$inConsultazione = false;
$dbErrore = null;
if (is_file(__DIR__ . DIRECTORY_SEPARATOR . 'db.php')) {
    // Cattura l'output di db.php senza mostrarlo: db.php fa die() se DB non trovato
    // Per questo lo includiamo normalmente: se muore, è giusto che si veda il suo errore
    require __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
} else {
    $dbErrore = 'db.php non trovato in questa cartella.';
}

$procedure = [
    'util-installazione.php' => [
        'titolo' => 'Gestione installazione.json',
        'sottotitolo' => 'Immissione, modifica, cancellazione etichette',
        'descrizione' => 'Gestisce installazione.json: inserisci, modifica o elimina le etichette (es. fattura = si / no). fattura = si mostra il pulsante Fatture PA in Articoli, fattura = no lo nasconde.',
        'icona' => '⚙️',
        'colore' => '#0284c7',
        'rischio' => 'Modifica installazione.json. Le modifiche si applicano subito alle procedure che lo leggono.',
        'campi' => [],
    ],
    'util-genera_creazione.php' => [
        'titolo' => 'Genera Database Vuoto',
        'sottotitolo' => 'Crea assistenza_vuoto.db',
        'descrizione' => 'Crea un nuovo database con la stessa struttura di assistenza.db ma senza dati. Non tocca mai il DB originale.',
        'icona' => '🗄️',
        'colore' => '#0f172a',
        'rischio' => 'Sovrascrive il file di destinazione se esiste già.',
        'campi' => [
            ['name' => 'out', 'label' => 'Nome file vuoto da creare', 'placeholder' => 'assistenza_vuoto.db', 'tipo' => 'text', 'hint' => 'Lascia vuoto per usare assistenza_vuoto.db nella stessa cartella del DB reale.'],
        ],
    ],
    'util-primo_admin.php' => [
        'titolo' => 'Crea Primo Admin',
        'sottotitolo' => 'Primo utente amministratore',
        'descrizione' => 'Crea il primo utente amministratore se la tabella utenti è vuota, oppure sblocca / resetta l’admin esistente.',
        'icona' => '👤',
        'colore' => '#7c3aed',
        'rischio' => 'Crea o modifica un utente. Usalo solo se sai cosa stai facendo.',
        'campi' => [
            ['name' => 'username', 'label' => 'Username admin', 'placeholder' => 'admin', 'tipo' => 'text', 'hint' => ''],
            ['name' => 'password', 'label' => 'Password admin', 'placeholder' => '••••••••', 'tipo' => 'password', 'hint' => 'Se il file util-primo_admin.php genera una password automatica, lascia vuoto.'],
            ['name' => 'email', 'label' => 'Email admin', 'placeholder' => 'admin@esempio.it', 'tipo' => 'text', 'hint' => ''],
            ['name' => 'nome', 'label' => 'Nome visualizzato', 'placeholder' => 'Amministratore', 'tipo' => 'text', 'hint' => ''],
        ],
    ],
    'util-leggi_database.php' => [
        'titolo' => 'Leggi Database',
        'sottotitolo' => 'Riepilogo tabelle e righe',
        'descrizione' => 'Mostra un riepilogo del database: tabelle, numero righe per tabella e struttura essenziale. Solo lettura, non modifica nulla.',
        'icona' => '📖',
        'colore' => '#0369a1',
        'rischio' => 'Solo lettura, nessun rischio.',
        'campi' => [
            ['name' => 'tabella', 'label' => 'Tabella (opzionale)', 'placeholder' => 'Lascia vuoto per tutte le tabelle', 'tipo' => 'text', 'hint' => 'Se indichi una tabella, mostra solo quella.'],
            ['name' => 'limite', 'label' => 'Limite righe anteprima', 'placeholder' => '20', 'tipo' => 'text', 'hint' => 'Quante righe di anteprima mostrare per tabella.'],
        ],
    ],
    'util-leggi_database_completo.php' => [
        'titolo' => 'Leggi Database Completo',
        'sottotitolo' => 'Struttura + dati completi',
        'descrizione' => 'Mostra la struttura completa (CREATE TABLE, indici, trigger, viste) e, se previsto, il contenuto completo. Solo lettura.',
        'icona' => '📚',
        'colore' => '#b45309',
        'rischio' => 'Solo lettura, ma può essere pesante su DB grandi.',
        'campi' => [
            ['name' => 'formato', 'label' => 'Formato', 'placeholder' => '', 'tipo' => 'select', 'opzioni' => ['html' => 'Pagina HTML', 'txt' => 'Testo semplice', 'sql' => 'Dump SQL'], 'hint' => ''],
            ['name' => 'tabella', 'label' => 'Tabella (opzionale)', 'placeholder' => 'Lascia vuoto per tutto il DB', 'tipo' => 'text', 'hint' => ''],
        ],
    ],
];
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pannello Procedure - Utilità Database</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;font-family:Segoe UI,system-ui,-apple-system,Arial,sans-serif;background:#f1f5f9;color:#0f172a}
  .topbar{background:#0f172a;color:#fff;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px}
  .topbar b{font-size:18px}
  .topbar span{font-size:13px;color:#94a3b8}
  .wrap{max-width:1020px;margin:24px auto;padding:0 16px 32px}
  .alert{border-radius:12px;padding:14px 16px;font-size:14px;line-height:1.5;margin-bottom:16px}
  .alert-warn{background:#fef3c7;border:1px solid #f59e0b;color:#92400e}
  .alert-err{background:#fee2e2;border:1px solid #dc2626;color:#991b1b}
  .alert-ok{background:#dcfce7;border:1px solid #15803d;color:#166534}
  .panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:16px}
  .panel-head{padding:14px 16px;border-bottom:1px solid #e2e8f0}
  .panel-head h2{margin:0;font-size:15px}
  .panel-head p{margin:4px 0 0;color:#64748b;font-size:13px}
  .row{display:flex;justify-content:space-between;gap:16px;padding:11px 16px;border-bottom:1px solid #f1f5f9;font-size:14px}
  .row:last-child{border-bottom:0}
  .row dt{color:#64748b}
  .row dd{margin:0;text-align:right;word-break:break-all;font-weight:600}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  @media(max-width:760px){.grid{grid-template-columns:1fr}}
  .card{border:2px solid #e2e8f0;border-radius:12px;padding:14px;cursor:pointer;background:#fff;transition:.15s}
  .card:hover{border-color:#94a3b8}
  .card.selected{border-color:#0f172a;background:#f8fafc;box-shadow:0 4px 14px rgba(15,23,42,.08)}
  .card-head{display:flex;gap:12px;align-items:flex-start}
  .card-head .ico{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:22px;background:#f1f5f9;flex-shrink:0}
  .card-head h3{margin:0;font-size:16px}
  .card-head small{color:#64748b;font-size:12px}
  .card p{font-size:13.5px;color:#334155;line-height:1.55;margin:10px 0}
  .badge{display:inline-block;padding:3px 9px;border-radius:999px;font-size:12px;font-weight:700}
  .badge-ok{background:#dcfce7;color:#15803d}
  .badge-no{background:#fee2e2;color:#b91c1c}
  .badge-info{background:#e0e7ff;color:#3730a3}
  .campi{display:none;margin-top:12px;border-top:1px dashed #cbd5e1;padding-top:12px}
  .card.selected .campi{display:block}
  label.f{ display:block;margin-bottom:10px}
  label.f span{display:block;font-size:13px;font-weight:600;margin-bottom:5px;color:#334155}
  label.f small{display:block;color:#64748b;font-size:12px;margin-top:4px}
  input[type=text],input[type=password],select{width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;font-family:inherit}
  input:focus,select:focus{outline:2px solid #0f172a;border-color:#0f172a}
  .conferma{margin-top:16px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;font-size:14px}
  .conferma label{display:flex;gap:10px;align-items:flex-start;cursor:pointer}
  .conferma input{margin-top:3px;width:18px;height:18px}
  .actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px}
  .btn{display:inline-block;padding:11px 18px;border-radius:8px;text-decoration:none;font-weight:700;font-size:14px;border:0;cursor:pointer}
  .btn-primary{background:#0f172a;color:#fff}
  .btn-primary:disabled{opacity:.5;cursor:not-allowed}
  .btn-secondary{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
  .muted{color:#64748b;font-size:13px;line-height:1.6}
  code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:13px}
</style>
</head>
<body>
<div class="topbar"><b>🛠️ Pannello Procedure</b><span>TEST &nbsp;•&nbsp; <?= htmlspecialchars(basename($dbPathPrincipale ?? 'assistenza.db')) ?> &nbsp;•&nbsp; <?= count($procedure) ?> procedure &nbsp;•&nbsp; <?= date('d/m/Y H:i:s') ?></span></div>
<div class="wrap">

  <?php if (isset($procedure['util-installazione.php'])): ?>
    <div class="alert alert-ok"><b>✓ Card presente:</b> <code>Gestione installazione.json</code> è la prima card in alto a sinistra. Se non la vedi, stai aprendo il vecchio <code>util-pannello.php</code>.</div>
  <?php endif; ?>
  <?php if (!empty($erroreConferma)): ?>
    <div class="alert alert-err"><b>Conferma mancante.</b> Spunta la casella di conferma per eseguire la procedura.</div>
  <?php endif; ?>
  <?php if (!empty($erroreFileMancante)): ?>
    <div class="alert alert-err"><b>File non trovato:</b> <code><?= htmlspecialchars($erroreFileMancante) ?></code> non esiste in questa cartella.</div>
  <?php endif; ?>

  <div class="alert alert-warn"><b>Attenzione:</b> questo pannello è per uso in <b>TEST</b>. In produzione va protetto con login admin o rimosso. Le procedure di scrittura (<code>genera_creazione</code>, <code>primo_admin</code> e <code>util-installazione</code>) modificano file o utenti.</div>

  <div class="panel">
    <div class="panel-head"><h2>Database in uso</h2><p>Letto da <code>db.php</code></p></div>
    <?php if ($dbErrore): ?>
      <div class="row"><dt>Stato</dt><dd style="color:#b91c1c"><?= htmlspecialchars($dbErrore) ?></dd></div>
    <?php else: ?>
      <div class="row"><dt>Database principale</dt><dd><?= htmlspecialchars($dbPathPrincipale ?? '-') ?></dd></div>
      <div class="row"><dt>Database in uso (sessione)</dt><dd><?= htmlspecialchars($dbPath ?? '-') ?> <?= !empty($inConsultazione) ? '(in consultazione backup)' : '' ?></dd></div>
    <?php endif; ?>
  </div>

  <form id="formProcedure" method="get" action="util-genera_creazione.php">
    <div class="grid">
      <?php foreach ($procedure as $file => $info): $esiste = is_file(__DIR__ . DIRECTORY_SEPARATOR . $file); $isDefault = ($file === 'util-genera_creazione.php'); ?>
      <label class="card <?= $isDefault ? 'selected' : '' ?>" data-file="<?= htmlspecialchars($file) ?>">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
          <div style="display:flex;gap:10px;align-items:center">
            <input type="radio" name="procedura" value="<?= htmlspecialchars($file) ?>" <?= $isDefault ? 'checked' : '' ?> style="width:18px;height:18px">
            <span style="font-size:13px;color:#64748b"><?= htmlspecialchars($file) ?></span>
          </div>
          <?php if ($esiste): ?><span class="badge badge-ok">✓ Presente</span><?php else: ?><span class="badge badge-no">✕ Mancante</span><?php endif; ?>
        </div>
        <div class="card-head" style="margin-top:12px">
          <div class="ico"><?= $info['icona'] ?></div>
          <div><h3><?= htmlspecialchars($info['titolo']) ?></h3><small><?= htmlspecialchars($info['sottotitolo']) ?></small></div>
        </div>
        <p><?= htmlspecialchars($info['descrizione']) ?></p>
        <p class="muted" style="margin:0">⚠️ <?= htmlspecialchars($info['rischio']) ?></p>
        <div class="campi">
          <?php foreach ($info['campi'] as $c): ?>
            <label class="f">
              <span><?= htmlspecialchars($c['label']) ?></span>
              <?php if ($c['tipo'] === 'select'): ?>
                <select name="<?= htmlspecialchars($c['name']) ?>">
                  <?php foreach ($c['opzioni'] as $val => $lab): ?>
                    <option value="<?= htmlspecialchars($val) ?>"><?= htmlspecialchars($lab) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php else: ?>
                <input type="<?= htmlspecialchars($c['tipo']) ?>" name="<?= htmlspecialchars($c['name']) ?>" placeholder="<?= htmlspecialchars($c['placeholder']) ?>">
              <?php endif; ?>
              <?php if (!empty($c['hint'])): ?><small><?= htmlspecialchars($c['hint']) ?></small><?php endif; ?>
            </label>
          <?php endforeach; ?>
          <p class="muted" style="margin:0">I campi vuoti usano i valori predefiniti del file util.</p>
        </div>
      </label>
      <?php endforeach; ?>
    </div>

    <div class="conferma">
      <label>
        <input type="checkbox" name="conferma" id="conferma" value="1">
        <span><b>Ho capito cosa fa la procedura selezionata.</b><br><span class="muted">Per <code>genera_creazione</code> verrà sovrascritto il file di destinazione. Per <code>primo_admin</code> verrà creato/modificato un utente. Per <code>util-installazione</code> verrà modificato <code>installazione.json</code>. Le procedure di lettura non modificano nulla.</span></span>
      </label>
    </div>

    <div class="actions">
      <button type="submit" class="btn btn-primary" id="btnEsegui" disabled>▶ Esegui procedura selezionata</button>
      <a class="btn btn-secondary" href="dashboard.php">Torna alla Dashboard</a>
      <a class="btn btn-secondary" href="gestione_db.php">Vai a Gestione DB</a>
    </div>
    <p class="muted">Il form apre il file <code>util-*.php</code> scelto con i parametri inseriti. Ogni file util mostra poi la sua pagina risultati professionale con il pulsante per tornare qui.</p>
  </form>

  <div class="panel" style="margin-top:16px">
    <div class="panel-head"><h2>Stato file util</h2><p>Controllo in questa cartella: <code><?= htmlspecialchars(__DIR__) ?></code></p></div>
    <?php foreach ($procedure as $file => $info): $esiste = is_file(__DIR__ . DIRECTORY_SEPARATOR . $file); ?>
      <div class="row"><dt><code><?= htmlspecialchars($file) ?></code><br><span class="muted"><?= htmlspecialchars($info['titolo']) ?></span></dt><dd><?= $esiste ? '<span class="badge badge-ok">✓ Presente</span>' : '<span class="badge badge-no">✕ Mancante - caricalo in TEST/</span>' ?></dd></div>
    <?php endforeach; ?>
  </div>

</div>

<script>
(function(){
  var form = document.getElementById('formProcedure');
  var radios = form.querySelectorAll('input[name="procedura"]');
  var cards = document.querySelectorAll('.card');
  var conferma = document.getElementById('conferma');
  var btn = document.getElementById('btnEsegui');

  function aggiorna(){
    var selezionato = form.querySelector('input[name="procedura"]:checked');
    if(!selezionato) return;
    form.action = selezionato.value;
    cards.forEach(function(c){
      c.classList.toggle('selected', c.dataset.file === selezionato.value);
      // Disabilita i campi delle card non selezionate così non vanno in GET
      var inputs = c.querySelectorAll('.campi input, .campi select');
      inputs.forEach(function(inp){ inp.disabled = (c.dataset.file !== selezionato.value); });
    });
    btn.disabled = !conferma.checked;
    btn.textContent = '▶ Esegui ' + selezionato.value;
  }
  radios.forEach(function(r){ r.addEventListener('change', aggiorna); });
  conferma.addEventListener('change', aggiorna);
  // Campi disabilitati all'avvio per le card non selezionate
  aggiorna();
})();
</script>
</body>
</html>

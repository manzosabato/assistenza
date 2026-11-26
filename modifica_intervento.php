<?php
session_start();

// Protezione login - stessa logica di clienti.php
$isLoggedIn = !empty($_SESSION['user_id'])
    || !empty($_SESSION['utente_id'])
    || !empty($_SESSION['logged_in']);
if (!$isLoggedIn) {
    $returnUrl = $_SERVER['REQUEST_URI'] ?? 'modifica_intervento.php';
    header('Location: login.php?redirect=' . urlencode($returnUrl));
    exit;
}

require 'db.php';

// Crea la tabella se non esiste (definizione fornita)
$pdo->exec("CREATE TABLE IF NOT EXISTS interventi (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER,
    tecnico_id INTEGER,
    servizio_id INTEGER,
    accettatore TEXT, -- nome dell'accettatore (non l'id)
    tipo_id INTEGER,
    allegato_path TEXT,
    data_intervento DATETIME DEFAULT CURRENT_TIMESTAMP,
    risolto INTEGER DEFAULT 0,
    da_fatturare INTEGER DEFAULT 0,
    ore_da_fatturare REAL DEFAULT 0.0,
    costo REAL DEFAULT 0.0,
    note TEXT,
    data_chiusura DATETIME,
    FOREIGN KEY (cliente_id) REFERENCES clienti(id),
    FOREIGN KEY (tecnico_id) REFERENCES tecnici(id),
    FOREIGN KEY (servizio_id) REFERENCES servizi(id),
    FOREIGN KEY (tipo_id) REFERENCES tipi_intervento(id)
)");
// Tabelle collegate (definizioni fornite):
// - tipo_id     -> tipi_intervento(id) | etichetta: tipo
// - tecnico_id   -> tecnici(id)         | etichetta: nome
// - accettatore  -> tecnici(nome)       | salva il NOME, non l'id
$pdo->exec("CREATE TABLE IF NOT EXISTS tipi_intervento (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE IF NOT EXISTS tecnici (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    email TEXT, telefono VARCHAR(15), avvio VARCHAR(30), password TEXT, libero VARCHAR(30), abilitato INTEGER DEFAULT 0
)");
$pdo->exec("CREATE INDEX IF NOT EXISTS idx_interventi_data ON interventi(data_intervento DESC)");
$pdo->exec("CREATE INDEX IF NOT EXISTS idx_interventi_risolto ON interventi(risolto)");

// Opzioni per le tendine: legge la colonna testuale disponibile in ogni tabella collegata.
// Se la tabella non esiste o non ha una colonna testuale, restituisce lista vuota
// e il campo resta un input numerico.
function opzioni($pdo, $tabella) {
    try {
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info($tabella)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cols[] = strtolower((string)($r['name'] ?? ''));
        }
        if (!in_array('id', $cols, true)) return [];
        if ($tabella === 'tecnici' && in_array('nome', $cols, true) && in_array('cognome', $cols, true)) {
            $sql = "SELECT id, (nome || ' ' || cognome) AS etichetta FROM tecnici ORDER BY cognome, nome";
        } else {
            $label = null;
            foreach (['ragione_sociale', 'tipo', 'nome', 'nominativo', 'descrizione', 'titolo', 'nome_servizio'] as $c) {
                if (in_array($c, $cols, true)) { $label = $c; break; }
            }
            if ($label === null) return [];
            $sql = "SELECT id, \"$label\" AS etichetta FROM $tabella ORDER BY etichetta";
        }
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

$id = intval($_GET['id'] ?? $_POST['id'] ?? 0);

// Passo 1: senza numero, la procedura chiede il numero dell'intervento
$erroreRichiesta = '';
$mostraRichiesta = ($id <= 0);
if ($mostraRichiesta && isset($_GET['cerca'])) {
    $erroreRichiesta = 'Inserisci il numero dell\'intervento da modificare.';
}

$errore = '';
$salvato = isset($_GET['saved']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $id > 0) {
    $intero = function ($k) { $v = trim($_POST[$k] ?? ''); return $v === '' ? null : intval($v); };
    $reale  = function ($k) { $v = trim($_POST[$k] ?? ''); return $v === '' ? null : floatval(str_replace(',', '.', $v)); };
    $testo  = function ($k) { $v = trim($_POST[$k] ?? ''); return $v === '' ? null : $v; };
    $data   = function ($k) { $v = trim($_POST[$k] ?? ''); return $v === '' ? null : str_replace('T', ' ', $v) . ':00'; };
    try {
        $sql = "UPDATE interventi SET cliente_id=?, tecnico_id=?, servizio_id=?, accettatore=?, tipo_id=?, allegato_path=?, data_intervento=?, risolto=?, da_fatturare=?, ore_da_fatturare=?, costo=?, note=?, data_chiusura=? WHERE id=?";
        $pdo->prepare($sql)->execute([
            $intero('cliente_id'),
            $intero('tecnico_id'),
            $intero('servizio_id'),
            $testo('accettatore'), // nome, non id
            $intero('tipo_id'),
            $testo('allegato_path'),
            $data('data_intervento'),
            isset($_POST['risolto']) ? 1 : 0,
            isset($_POST['da_fatturare']) ? 1 : 0,
            $reale('ore_da_fatturare'),
            $reale('costo'),
            $testo('note'),
            $data('data_chiusura'),
            $id
        ]);
        header('Location: gestione_db.php?intervento_salvato=' . $id);
        exit;
    } catch (Throwable $e) {
        $errore = 'Impossibile salvare: ' . $e->getMessage();
    }
}

$intervento = false;
if ($id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM interventi WHERE id = ?");
    $stmt->execute([$id]);
    $intervento = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$intervento) {
        $erroreRichiesta = 'Intervento #' . $id . ' non trovato. Verifica il numero e riprova.';
        $mostraRichiesta = true;
    }
}
if (!$mostraRichiesta && $_SERVER['REQUEST_METHOD'] === 'POST' && $errore !== '') {
    foreach (['cliente_id','tecnico_id','servizio_id','accettatore','tipo_id','allegato_path','data_intervento','note','data_chiusura'] as $k) {
        $intervento[$k] = $_POST[$k] ?? $intervento[$k];
    }
    $intervento['risolto'] = isset($_POST['risolto']) ? 1 : 0;
    $intervento['da_fatturare'] = isset($_POST['da_fatturare']) ? 1 : 0;
    $intervento['ore_da_fatturare'] = $_POST['ore_da_fatturare'] ?? $intervento['ore_da_fatturare'];
    $intervento['costo'] = $_POST['costo'] ?? $intervento['costo'];
}

$clienti = opzioni($pdo, 'clienti');
$tecnici = opzioni($pdo, 'tecnici');
$servizi = opzioni($pdo, 'servizi');
$tipi    = opzioni($pdo, 'tipi_intervento');

$e = function ($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); };
// Tendina che salva il NOME (etichetta) invece dell'id.
// Se nel DB c'e' ancora un vecchio id numerico, preseleziona comunque il tecnico con quell'id.
$selectNome = function ($nome, $valore, $opzioni) use ($e) {
    if (empty($opzioni)) {
        return '<input type="text" name="' . $nome . '" value="' . $e($valore) . '" placeholder="Nome accettatore">';
    }
    $h = '<select name="' . $nome . '"><option value="">-- Seleziona --</option>';
    foreach ($opzioni as $o) {
        $sel = ((string)$o['etichetta'] === (string)$valore || (string)$o['id'] === (string)$valore) ? ' selected' : '';
        $h .= '<option value="' . $e($o['etichetta']) . '"' . $sel . '>' . $e($o['etichetta']) . '</option>';
    }
    return $h . '</select>';
};
$dt = function ($v) { // DB "YYYY-MM-DD HH:MM:SS" -> input datetime-local "YYYY-MM-DDTHH:MM"
    $v = trim((string)($v ?? ''));
    if ($v === '') return '';
    return substr(str_replace(' ', 'T', $v), 0, 16);
};
$select = function ($nome, $valore, $opzioni) use ($e) {
    // Se non ci sono opzioni (tabella collegata assente), campo numerico libero
    if (empty($opzioni)) {
        return '<input type="number" name="' . $nome . '" value="' . $e($valore) . '" placeholder="ID">';
    }
    $h = '<select name="' . $nome . '"><option value="">-- Seleziona --</option>';
    foreach ($opzioni as $o) {
        $sel = ((string)$o['id'] === (string)$valore) ? ' selected' : '';
        $h .= '<option value="' . $e($o['id']) . '"' . $sel . '>' . $e($o['etichetta']) . ' (#' . $e($o['id']) . ')</option>';
    }
    return $h . '</select>';
};

// --- PASSO 1: richiesta del numero dell'intervento ---
if ($mostraRichiesta) {
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Modifica Intervento</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f1f5f9;color:#0f172a}
  .topbar{background:#fff;border-bottom:1px solid #e2e8f0;padding:14px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px}
  .topbar h1{margin:0;font-size:19px}
  .topbar p{margin:2px 0 0;color:#64748b;font-size:13px}
  .back{color:#2563eb;text-decoration:none;font-weight:600;font-size:14px}
  .back:hover{text-decoration:underline}
  .wrap{max-width:560px;margin:48px auto;padding:0 16px 32px}
  .card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 4px 18px rgba(15,23,42,.06);overflow:hidden}
  .card-head{padding:18px 22px;border-bottom:1px solid #e2e8f0}
  .card-head h2{margin:0;font-size:17px}
  .card-head p{margin:6px 0 0;color:#64748b;font-size:13px}
  .msg-err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:12px 14px;border-radius:10px;margin:18px 22px 0;font-size:14px}
  form{padding:22px}
  label{display:block;font-size:13px;font-weight:600;margin-bottom:6px;color:#334155}
  input{width:100%;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font-size:16px;font-family:inherit}
  input:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.15)}
  .hint{font-size:12px;color:#94a3b8;margin-top:6px}
  .actions{display:flex;justify-content:flex-end;gap:10px;padding-top:18px}
  .btn{border:0;border-radius:9px;padding:11px 18px;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
  .btn-secondary{background:#f1f5f9;color:#334155;border:1px solid #e2e8f0}
  .btn-primary{background:linear-gradient(135deg,#0ea5e9,#2563eb);color:#fff;box-shadow:0 2px 8px rgba(14,165,233,.3)}
  @media(max-width:640px){.actions{flex-direction:column-reverse}.btn{justify-content:center}}
</style>
</head>
<body>
<div class="topbar">
  <div><h1>Modifica Intervento</h1><p>Quale intervento vuoi modificare?</p></div>
  <a class="back" href="gestione_db.php" onclick="if(window.history.length>1){window.history.back();return false;}">&times; Chiudi</a>
</div>
<div class="wrap">
  <div class="card">
    <div class="card-head">
      <h2>Numero intervento</h2>
      <p>Inserisci il numero dell'intervento e prosegui con la modifica.</p>
    </div>
    <?php if ($erroreRichiesta !== ''): ?><div class="msg-err"><?= $e($erroreRichiesta) ?></div><?php endif; ?>
    <form method="GET" action="modifica_intervento.php">
      <input type="hidden" name="cerca" value="1">
      <label for="id">Numero intervento</label>
      <input type="number" id="id" name="id" min="1" step="1" placeholder="Es. 12" value="<?= $id > 0 ? (int)$id : '' ?>" required autofocus>
      <div class="hint">Il numero e la colonna <b>id</b> della tabella <b>interventi</b>.</div>
      <div class="actions">
        <a class="btn btn-secondary" href="gestione_db.php">Annulla</a>
        <button type="submit" class="btn btn-primary">Continua &rarr;</button>
      </div>
    </form>
  </div>
</div>
</body>
</html>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Modifica Intervento #<?= (int)$intervento['id'] ?></title>
<style>
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f1f5f9;color:#0f172a}
  .topbar{background:#fff;border-bottom:1px solid #e2e8f0;padding:14px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px}
  .topbar h1{margin:0;font-size:19px}
  .topbar p{margin:2px 0 0;color:#64748b;font-size:13px}
  .back{color:#2563eb;text-decoration:none;font-weight:600;font-size:14px}
  .back:hover{text-decoration:underline}
  .wrap{max-width:860px;margin:24px auto;padding:0 16px 32px}
  .card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 4px 18px rgba(15,23,42,.06);overflow:hidden}
  .card-head{padding:18px 22px;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;gap:12px}
  .card-head h2{margin:0;font-size:17px}
  .badge{background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700}
  .badge-ok{background:#dcfce7;color:#166534;border-color:#bbf7d0}
  .msg{padding:12px 14px;border-radius:10px;margin:18px 22px 0;font-size:14px}
  .msg-ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
  .msg-err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
  form{padding:22px}
  fieldset{border:0;border-top:1px solid #e2e8f0;padding:16px 0 0;margin:0 0 18px}
  fieldset:first-of-type{border-top:0;padding-top:0}
  legend{font-size:13px;font-weight:800;letter-spacing:.04em;text-transform:uppercase;color:#2563eb;padding:0 8px 0 0}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:12px}
  .full{grid-column:1/-1}
  label{display:block;font-size:13px;font-weight:600;margin-bottom:6px;color:#334155}
  input,select,textarea{width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:9px;font-size:14px;font-family:inherit;background:#fff;color:#0f172a}
  input:focus,select:focus,textarea:focus{outline:none;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.15)}
  textarea{resize:vertical;min-height:90px}
  .hint{font-size:12px;color:#94a3b8;margin-top:4px}
  .check{display:flex;align-items:center;gap:10px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:9px;padding:11px 12px;font-size:14px;font-weight:600;cursor:pointer}
  .check input{width:auto;margin:0;accent-color:#2563eb}
  .actions{display:flex;justify-content:flex-end;gap:10px;padding-top:18px;border-top:1px solid #e2e8f0;margin-top:4px}
  .btn{border:0;border-radius:9px;padding:11px 18px;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
  .btn-secondary{background:#f1f5f9;color:#334155;border:1px solid #e2e8f0}
  .btn-primary{background:linear-gradient(135deg,#0ea5e9,#2563eb);color:#fff;box-shadow:0 2px 8px rgba(14,165,233,.3)}
  @media(max-width:640px){.grid{grid-template-columns:1fr}.topbar{align-items:flex-start}.actions{flex-direction:column-reverse}.btn{justify-content:center}}
</style>
</head>
<body>

<div class="topbar">
  <div>
    <h1>Modifica Intervento</h1>
    <p>Intervento #<?= (int)$intervento['id'] ?> &bull; <?= $e($dt($intervento['data_intervento'])) ?></p>
  </div>
  <a class="back" href="gestione_db.php" onclick="if(window.history.length>1){window.history.back();return false;}">&times; Chiudi</a>
</div>

<div class="wrap">
  <div class="card">
    <div class="card-head">
      <h2>Dati intervento</h2>
      <span class="badge <?= !empty($intervento['risolto']) ? 'badge-ok' : '' ?>">
        <?= !empty($intervento['risolto']) ? 'Risolto' : 'Aperto' ?>
      </span>
    </div>

    <?php if ($salvato): ?><div class="msg msg-ok">Modifiche salvate correttamente.</div><?php endif; ?>
    <?php if ($errore !== ''): ?><div class="msg msg-err"><?= $e($errore) ?></div><?php endif; ?>

    <form method="POST" action="modifica_intervento.php">
      <input type="hidden" name="id" value="<?= (int)$intervento['id'] ?>">

      <fieldset>
        <legend>Dati intervento</legend>
        <div class="grid">
          <div>
            <label for="cliente_id">Cliente</label>
            <?= $select('cliente_id', $intervento['cliente_id'], $clienti) ?>
          </div>
          <div>
            <label for="tipo_id">Tipo intervento</label>
            <?= $select('tipo_id', $intervento['tipo_id'], $tipi) ?>
          </div>
          <div>
            <label for="servizio_id">Servizio</label>
            <?= $select('servizio_id', $intervento['servizio_id'], $servizi) ?>
          </div>
          <div>
            <label for="data_intervento">Data intervento</label>
            <input type="datetime-local" id="data_intervento" name="data_intervento" value="<?= $e($dt($intervento['data_intervento'])) ?>">
          </div>
          <div>
            <label for="data_chiusura">Data chiusura</label>
            <input type="datetime-local" id="data_chiusura" name="data_chiusura" value="<?= $e($dt($intervento['data_chiusura'])) ?>">
          </div>
          <div>
            <label for="allegato_path">Allegato</label>
            <input type="text" id="allegato_path" name="allegato_path" value="<?= $e($intervento['allegato_path']) ?>" placeholder="Percorso file allegato">
            <?php if (!empty($intervento['allegato_path'])): ?>
              <div class="hint"><a href="<?= $e($intervento['allegato_path']) ?>" target="_blank">Apri allegato attuale</a></div>
            <?php endif; ?>
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>Assegnazione</legend>
        <div class="grid">
          <div>
            <label for="tecnico_id">Tecnico</label>
            <?= $select('tecnico_id', $intervento['tecnico_id'], $tecnici) ?>
          </div>
          <div>
            <label for="accettatore">Accettatore</label>
            <?= $selectNome('accettatore', $intervento['accettatore'], $tecnici) ?>
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>Stato e fatturazione</legend>
        <div class="grid">
          <div>
            <label class="check"><input type="checkbox" name="risolto" <?= !empty($intervento['risolto']) ? 'checked' : '' ?>> Risolto</label>
          </div>
          <div>
            <label class="check"><input type="checkbox" name="da_fatturare" <?= !empty($intervento['da_fatturare']) ? 'checked' : '' ?>> Da fatturare</label>
          </div>
          <div>
            <label for="ore_da_fatturare">Ore da fatturare</label>
            <input type="number" step="0.01" min="0" id="ore_da_fatturare" name="ore_da_fatturare" value="<?= $e($intervento['ore_da_fatturare']) ?>">
          </div>
          <div>
            <label for="costo">Costo (&euro;)</label>
            <input type="number" step="0.01" min="0" id="costo" name="costo" value="<?= $e($intervento['costo']) ?>">
          </div>
        </div>
      </fieldset>

      <fieldset>
        <legend>Note</legend>
        <div class="grid">
          <div class="full">
            <label for="note">Note</label>
            <textarea id="note" name="note" placeholder="Note sull'intervento"><?= $e($intervento['note']) ?></textarea>
          </div>
        </div>
      </fieldset>

      <div class="actions">
        <a class="btn btn-secondary" href="gestione_db.php">Annulla</a>
        <button type="submit" class="btn btn-primary">Salva modifiche</button>
      </div>
    </form>
  </div>
</div>

</body>
</html>

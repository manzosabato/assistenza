<?php
declare(strict_types=1);

/**
 * util-crea_tabella_materiale.php
 * Crea la tabella materiale in assistenza.db (percorso da db.php)
 * Se la tabella esiste gia, non la ricrea e mostra la struttura attuale.
 *
 * Campi:
 *  id             INTEGER PK AUTOINCREMENT
 *  documento      VARCHAR(30)  -> numero documento (DOC-AAAAMMGG-001), raggruppa le righe
 *  intervento     VARCHAR(20)  -> numero intervento collegato (da dashboard.php), es. 123
 *  cliente        VARCHAR(30)  -> FK a clienti(ragione_sociale) se possibile
 *  articolo       VARCHAR(20)  -> FK a articoli(codice) se possibile
 *  descrizione    VARCHAR(80)
 *  unita_misura   VARCHAR(3)
 *  iva            INTEGER 0-99 (2 cifre)
 *  prezzo         REAL (2 decimali, arrotondato in PHP)
 *  qta            REAL (2 decimali, arrotondato in PHP)
 *  totale_noiva   GENERATED AS ROUND(qta*prezzo,2) STORED
 *  totale_coniva  GENERATED AS ROUND(qta*prezzo*(1+iva/100),2) STORED
 *  created_at     DATETIME DEFAULT CURRENT_TIMESTAMP
 *
 * Nota su FK: SQLite richiede che la colonna referenziata sia PK o UNIQUE.
 * Se clienti.ragione_sociale o articoli.codice non sono UNIQUE, la FK
 * farebbe fallire il CREATE. In quel caso la tabella viene creata
 * senza FK ma con indici, e il controllo di esistenza avviene nel form.
 *
 * Uso WEB: TEST/util-crea_tabella_materiale.php
 * Uso CLI: php util-crea_tabella_materiale.php
 */

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server');
$inizio = microtime(true);

// db.php PRIMA di qualsiasi output (session_start)
require __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
// $pdo, $dbPath, $dbPathPrincipale, $inConsultazione

$successo = false;
$erroreMsg = '';
$inputDb = $dbPathPrincipale ?? ($dbPath ?? '');
$esisteGia = false;
$conFkCliente = false;
$conFkArticolo = false;
$motivoNoFk = [];
$colonne = [];
$sqlEseguito = '';
$durata = 0;

function colonna_esiste(PDO $pdo, string $tabella, string $colonna): bool {
    try {
        $cols = $pdo->query("PRAGMA table_info(" . $tabella . ")")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            if (strtolower($c['name']) === strtolower($colonna)) return true;
        }
    } catch (Throwable $e) {}
    return false;
}
function colonna_e_unica(PDO $pdo, string $tabella, string $colonna): bool {
    // PK ?
    try {
        $cols = $pdo->query("PRAGMA table_info(" . $tabella . ")")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            if (strtolower($c['name']) === strtolower($colonna) && (int)$c['pk'] > 0) return true;
        }
        // Indici UNIQUE ?
        $idxs = $pdo->query("PRAGMA index_list(" . $tabella . ")")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($idxs as $ix) {
            if ((int)$ix['unique'] !== 1) continue;
            $info = $pdo->query("PRAGMA index_info(" . $ix['name'] . ")")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($info as $ii) {
                if (strtolower($ii['name']) === strtolower($colonna)) return true;
            }
        }
    } catch (Throwable $e) {}
    return false;
}
function tabella_esiste(PDO $pdo, string $tabella): bool {
    $r = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($tabella))->fetchColumn();
    return $r !== false;
}

try {
    if (!extension_loaded('pdo_sqlite')) throw new RuntimeException("Estensione pdo_sqlite non attiva.");
    if (!is_file($inputDb)) throw new RuntimeException("File sorgente non trovato: " . $inputDb);
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        $pdo = new PDO('sqlite:' . $inputDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $pdo->exec("PRAGMA foreign_keys = ON;");

    // Verifica tabelle genitore
    $clientiOk = tabella_esiste($pdo, 'clienti');
    $articoliOk = tabella_esiste($pdo, 'articoli');
    if ($clientiOk && colonna_esiste($pdo, 'clienti', 'ragione_sociale') && colonna_e_unica($pdo, 'clienti', 'ragione_sociale')) {
        $conFkCliente = true;
    } elseif (!$clientiOk) {
        $motivoNoFk[] = "Tabella clienti non trovata: FK cliente creata senza vincolo, controllo nel form.";
    } elseif (!colonna_esiste($pdo, 'clienti', 'ragione_sociale')) {
        $motivoNoFk[] = "Colonna clienti.ragione_sociale non trovata: FK cliente senza vincolo.";
    } else {
        $motivoNoFk[] = "clienti.ragione_sociale non e PK/UNIQUE: SQLite non permette FK su di essa. Controllo nel form.";
    }

    if ($articoliOk && colonna_esiste($pdo, 'articoli', 'codice') && colonna_e_unica($pdo, 'articoli', 'codice')) {
        $conFkArticolo = true;
    } elseif (!$articoliOk) {
        $motivoNoFk[] = "Tabella articoli non trovata: FK articolo creata senza vincolo, controllo nel form.";
    } elseif (!colonna_esiste($pdo, 'articoli', 'codice')) {
        $motivoNoFk[] = "Colonna articoli.codice non trovata: FK articolo senza vincolo.";
    } else {
        $motivoNoFk[] = "articoli.codice non e PK/UNIQUE: SQLite non permette FK su di esso. Controllo nel form.";
    }

    // Esiste gia?
    if (tabella_esiste($pdo, 'materiale')) {
        $esisteGia = true;
        // Elimina nota1..nota5 se presenti, senza perdere le altre righe
        $colsEs = [];
        try {
            $tmpCols = $pdo->query("PRAGMA table_info(materiale)")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($tmpCols as $cc) {
                $colsEs[strtolower($cc['name'])] = true;
            }
        } catch (Throwable $e) {
            // ignora, si prosegue
        }
        foreach (['nota1','nota2','nota3','nota4','nota5'] as $nc) {
            if (isset($colsEs[$nc])) {
                try {
                    $pdo->exec("ALTER TABLE materiale DROP COLUMN " . $nc . ";");
                } catch (Throwable $e) {
                    // ignora, colonna gia assente o versione SQLite vecchia
                }
            }
        }
        // Documento: se manca, aggiungilo senza perdere le righe
        if (!isset($colsEs['documento'])) {
            try { $pdo->exec("ALTER TABLE materiale ADD COLUMN documento VARCHAR(30) NOT NULL DEFAULT '';"); } catch (Throwable $e) {}
            try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_documento ON materiale(documento);"); } catch (Throwable $e) {}
        }
        // Intervento: numero intervento collegato (da dashboard.php)
        if (!isset($colsEs['intervento'])) {
            try { $pdo->exec("ALTER TABLE materiale ADD COLUMN intervento VARCHAR(20) NOT NULL DEFAULT '';"); } catch (Throwable $e) {}
            try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_intervento ON materiale(intervento);"); } catch (Throwable $e) {}
        }
        $colonne = $pdo->query("PRAGMA table_info(materiale)")->fetchAll(PDO::FETCH_ASSOC);
        $successo = true;
        $durata = microtime(true) - $inizio;
    } else {
        $fkClienteSql = $conFkCliente ? ",\n    FOREIGN KEY (cliente) REFERENCES clienti(ragione_sociale) ON UPDATE CASCADE ON DELETE RESTRICT" : "";
        $fkArticoloSql = $conFkArticolo ? ",\n    FOREIGN KEY (articolo) REFERENCES articoli(codice) ON UPDATE CASCADE ON DELETE RESTRICT" : "";

        $sqlEseguito = "CREATE TABLE materiale (\n"
            . "    id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "    documento VARCHAR(30) NOT NULL DEFAULT '',\n"
            . "    intervento VARCHAR(20) NOT NULL DEFAULT '',\n"
            . "    cliente VARCHAR(30) NOT NULL CHECK (LENGTH(cliente) <= 30),\n"
            . "    articolo VARCHAR(20) NOT NULL CHECK (LENGTH(articolo) <= 20),\n"
            . "    descrizione VARCHAR(80) NOT NULL DEFAULT '' CHECK (LENGTH(descrizione) <= 80),\n"
            . "    unita_misura VARCHAR(3) NOT NULL DEFAULT 'PZ' CHECK (LENGTH(unita_misura) <= 3),\n"
            . "    iva INTEGER NOT NULL DEFAULT 22 CHECK (iva BETWEEN 0 AND 99),\n"
            . "    prezzo REAL NOT NULL DEFAULT 0 CHECK (prezzo >= 0),\n"
            . "    qta REAL NOT NULL DEFAULT 1 CHECK (qta >= 0),\n"
            . "    totale_noiva REAL GENERATED ALWAYS AS (ROUND(qta * prezzo, 2)) STORED,\n"
            . "    totale_coniva REAL GENERATED ALWAYS AS (ROUND(qta * prezzo * (1 + iva / 100.0), 2)) STORED,\n"
            . "    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP"
            . $fkClienteSql . $fkArticoloSql . "\n"
            . ");";

        $pdo->exec($sqlEseguito);
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_cliente ON materiale(cliente);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_articolo ON materiale(articolo);");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_documento ON materiale(documento);");
        $colonne = $pdo->query("PRAGMA table_info(materiale)")->fetchAll(PDO::FETCH_ASSOC);
        $successo = true;
        $durata = microtime(true) - $inizio;
    }
} catch (Throwable $e) {
    $erroreMsg = $e->getMessage();
    $durata = microtime(true) - $inizio;
    $successo = false;
}

if ($isCli) {
    echo str_repeat('=', 70) . PHP_EOL;
    echo $successo ? "  TABELLA MATERIALE OK" . PHP_EOL : "  ERRORE" . PHP_EOL;
    echo str_repeat('=', 70) . PHP_EOL;
    echo "DB: $inputDb" . PHP_EOL;
    echo $esisteGia ? "Tabella gia esistente, non ricreata." . PHP_EOL : "Tabella creata." . PHP_EOL;
    echo "FK cliente: " . ($conFkCliente ? "SI -> clienti(ragione_sociale)" : "NO") . PHP_EOL;
    echo "FK articolo: " . ($conFkArticolo ? "SI -> articoli(codice)" : "NO") . PHP_EOL;
    foreach ($motivoNoFk as $m) echo " - $m" . PHP_EOL;
    if (!$successo) echo "Errore: $erroreMsg" . PHP_EOL;
    echo "Durata: " . number_format($durata, 2) . " s" . PHP_EOL;
    exit($successo ? 0 : 1);
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Tabella materiale - <?= $successo ? 'OK' : 'Errore' ?></title>
<style>*{box-sizing:border-box}body{margin:0;font-family:Segoe UI,system-ui,Arial,sans-serif;background:#f1f5f9;color:#0f172a}.topbar{background:#0f172a;color:#fff;padding:16px 24px;display:flex;justify-content:space-between}.wrap{max-width:980px;margin:24px auto;padding:0 16px 32px}.banner{border-radius:12px;padding:18px 20px;display:flex;gap:14px;background:<?= $successo ? '#dcfce7' : '#fee2e2' ?>;border:1px solid <?= $successo ? '#15803d' : '#b91c1c' ?>}.icon{width:44px;height:44px;border-radius:50%;background:<?= $successo ? '#15803d' : '#b91c1c' ?>;color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700}.panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:16px}.panel-head{padding:14px 16px;border-bottom:1px solid #e2e8f0}.row{display:flex;justify-content:space-between;gap:16px;padding:11px 16px;border-bottom:1px solid #f1f5f9;font-size:14px}.row dt{color:#64748b}.row dd{margin:0;text-align:right;word-break:break-all;font-weight:600}table{width:100%;border-collapse:collapse;font-size:14px}th{text-align:left;padding:11px 16px;background:#f8fafc;color:#64748b;font-size:12px;text-transform:uppercase}td{padding:10px 16px;border-top:1px solid #f1f5f9}.badge{display:inline-block;padding:3px 9px;border-radius:999px;font-size:12px;font-weight:700}.badge-ok{background:#dcfce7;color:#15803d}.badge-no{background:#fee2e2;color:#b91c1c}.btn{display:inline-block;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:600;font-size:14px}.btn-p{background:#0f172a;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}code{background:#f1f5f9;padding:2px 6px;border-radius:4px}pre{background:#0f172a;color:#e2e8f0;padding:14px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.5}</style>
</head><body>
<div class="topbar"><b>Tabella materiale</b><span><?= date('d/m/Y H:i:s') ?></span></div>
<div class="wrap">
  <div class="banner"><div class="icon"><?= $successo ? '✓' : '✕' ?></div><div><h1 style="margin:0;color:<?= $successo ? '#15803d' : '#b91c1c' ?>"><?= $successo ? ($esisteGia ? 'Tabella materiale gia esistente' : 'Tabella materiale creata') : 'Errore' ?></h1>
  <p style="margin:6px 0 0;color:#334155"><?= $successo ? 'La tabella <b>materiale</b> e pronta. I totali sono colonne generate: non si inseriscono a mano.' : htmlspecialchars($erroreMsg) ?></p></div></div>

  <div class="panel" style="margin-top:16px"><div class="panel-head"><h2 style="margin:0">Dettagli</h2></div>
    <div class="row"><dt>Database</dt><dd><?= htmlspecialchars($inputDb) ?></dd></div>
    <div class="row"><dt>FK cliente → clienti(ragione_sociale)</dt><dd><?= $conFkCliente ? '<span class="badge badge-ok">✓ Attiva</span>' : '<span class="badge badge-no">No - controllo nel form</span>' ?></dd></div>
    <div class="row"><dt>FK articolo → articoli(codice)</dt><dd><?= $conFkArticolo ? '<span class="badge badge-ok">✓ Attiva</span>' : '<span class="badge badge-no">No - controllo nel form</span>' ?></dd></div>
    <div class="row"><dt>Tempo</dt><dd><?= number_format($durata, 2, ',', '.') ?> s</dd></div>
  </div>

  <?php if (!empty($motivoNoFk)): ?>
  <div class="panel"><div class="panel-head"><h2 style="margin:0">Note su FK</h2></div>
    <?php foreach ($motivoNoFk as $m): ?><div class="row"><dt style="text-align:left">⚠️ <?= htmlspecialchars($m) ?></dt><dd></dd></div><?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div class="panel"><div class="panel-head"><h2 style="margin:0">Struttura materiale (<?= count($colonne) ?> colonne)</h2></div>
    <table><tr><th>Colonna</th><th>Tipo</th><th>Obbligatoria</th><th>Default</th><th>PK</th></tr>
    <?php foreach ($colonne as $c): ?><tr><td><b><?= htmlspecialchars($c['name']) ?></b></td><td><?= htmlspecialchars($c['type']) ?></td><td><?= $c['notnull'] ? 'SI' : 'NO' ?></td><td><?= htmlspecialchars((string)($c['dflt_value'] ?? '')) ?></td><td><?= $c['pk'] ? '✓' : '' ?></td></tr><?php endforeach; ?>
    </table>
    <div style="padding:14px 16px;color:#334155;font-size:14px;line-height:1.6">
      <b>Formule:</b><br>totale_noiva = ROUND(qta × prezzo, 2)<br>totale_coniva = ROUND(qta × prezzo × (1 + iva/100), 2)<br>
      <span style="color:#64748b">Esempio: qta 2, prezzo 10, iva 22 → noiva 20,00 €, coniva 24,40 €</span>
    </div>
  </div>

  <?php if ($sqlEseguito): ?><div class="panel"><div class="panel-head"><h2 style="margin:0">SQL eseguito</h2></div><pre><?= htmlspecialchars($sqlEseguito) ?></pre></div><?php endif; ?>

  <div style="display:flex;gap:10px;flex-wrap:wrap">
    <a class="btn btn-p" href="materiale.php">→ Vai al form materiale</a>
    <a class="btn btn-s" href="util-pannello.php">← Torna al Pannello</a>
    <a class="btn btn-s" href="dashboard.php">Dashboard</a>
  </div>
  <p style="color:#64748b;font-size:13px">Nota: <b>cliente</b> contiene gia la ragione_sociale, quindi non c e una colonna ragione_sociale duplicata. Se ti serve un campo separato, dimmelo e lo aggiungo.</p>
</div></body></html>

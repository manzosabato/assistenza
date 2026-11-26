<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
// $pdo, $dbPath, $dbPathPrincipale

if (!function_exists('esc')) {
    function esc($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
function verifica_csrf($t) { return hash_equals($_SESSION['csrf_token'] ?? '', $t ?? ''); }
function euro($v) { return number_format((float)$v, 2, ',', '.') . ' €'; }
function materiale_carica_azienda(): array {
    // Solo stessa directory di materiale.php, come richiesto: azienda.json sta qui.
    $pa = __DIR__ . '/azienda.json';
    if (is_file($pa)) { $tmp = json_decode((string)file_get_contents($pa), true); if (is_array($tmp)) return $tmp; }
    return [];
}
function materiale_email_cliente(PDO $pdo, string $cliente): string {
    // mail cliente = solo campo email di tabella clienti - ricerca tollerante a spazi/maiuscole, senza cambiare la logica
    try {
        // 1) Prova diretta: SQLite è case-insensitive sui nomi colonna, trova email anche se si chiama Email/EMAIL
        try {
            $st = $pdo->prepare('SELECT email FROM clienti WHERE TRIM(ragione_sociale) = TRIM(?) LIMIT 1');
            $st->execute([$cliente]); $v = $st->fetchColumn();
            if ($v !== false && trim((string)$v) !== '') return trim((string)$v);
            // 2) Prova case-insensitive su ragione_sociale
            $st2 = $pdo->prepare('SELECT email FROM clienti WHERE LOWER(TRIM(ragione_sociale)) = LOWER(TRIM(?)) LIMIT 1');
            $st2->execute([$cliente]); $v2 = $st2->fetchColumn();
            if ($v2 !== false && trim((string)$v2) !== '') return trim((string)$v2);
        } catch (Throwable $e) {}
        // 3) Fallback PRAGMA (stesso comportamento di prima, ma con trim sui nomi colonna)
        $cols = $pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC);
        $nomi = []; foreach ($cols as $cc) { $nomi[strtolower(trim((string)$cc['name']))] = $cc['name']; }
        $colRS = $nomi['ragione_sociale'] ?? null; if (!$colRS) return '';
        $colMail = $nomi['email'] ?? null; // mail cliente = solo campo email di tabella clienti
        if (!$colMail) return '';
        $st = $pdo->prepare('SELECT "' . $colMail . '" FROM clienti WHERE TRIM("' . $colRS . '") = TRIM(?) LIMIT 1');
        $st->execute([$cliente]); $v = $st->fetchColumn();
        return $v ? trim((string)$v) : '';
    } catch (Throwable $e) { return ''; }
}
// SMTP: NON duplicato qui. Come in login.php si usa il file condiviso mail_smtp.php
// con inviaMailSmtp($cfg, $to, $oggetto, $testo, $html) che ritorna ['ok'=>bool,'errore'=>string].
// E' lo stesso codice che funziona per il recupero password, cosi' l'invio del documento
// passa per lo stesso relay/autenticazione e Gmail non lo blocca per SPF/DKIM.

$pdo->exec("PRAGMA foreign_keys = ON;");

// --- Assicura tabella materiale + colonna documento ---
function materiale_ensure_table(PDO $pdo): void {
    $esiste = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='materiale'")->fetchColumn();
    if ($esiste) {
        $colsEs = [];
        try {
            foreach ($pdo->query("PRAGMA table_info(materiale)")->fetchAll(PDO::FETCH_ASSOC) as $cc) { $colsEs[strtolower($cc['name'])] = true; }
        } catch (Throwable $e) {}
        foreach (['nota1','nota2','nota3','nota4','nota5'] as $nc) {
            if (isset($colsEs[$nc])) {
                try { $pdo->exec("ALTER TABLE materiale DROP COLUMN " . $nc . ";"); } catch (Throwable $e) {}
            }
        }
        // Documento: raggruppa le righe dello stesso documento di consegna
        if (!isset($colsEs['documento'])) {
            try { $pdo->exec("ALTER TABLE materiale ADD COLUMN documento VARCHAR(30) NOT NULL DEFAULT '';"); } catch (Throwable $e) {}
            try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_documento ON materiale(documento);"); } catch (Throwable $e) {}
        }
        // Intervento: numero intervento collegato (da dashboard.php) - es. 123
        if (!isset($colsEs['intervento'])) {
            try { $pdo->exec("ALTER TABLE materiale ADD COLUMN intervento VARCHAR(20) NOT NULL DEFAULT '';"); } catch (Throwable $e) {}
            try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_intervento ON materiale(intervento);"); } catch (Throwable $e) {}
        }
        return;
    }
    $fkC = false; $fkA = false;
    try {
        $colsC = $pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC);
        $hasRS = false; $uniqRS = false;
        foreach ($colsC as $c) { if (strtolower($c['name'])==='ragione_sociale') { $hasRS=true; if ((int)$c['pk']>0) $uniqRS=true; } }
        if ($hasRS && !$uniqRS) {
            foreach ($pdo->query("PRAGMA index_list(clienti)")->fetchAll(PDO::FETCH_ASSOC) as $ix) {
                if ((int)$ix['unique']===1) { foreach ($pdo->query("PRAGMA index_info(".$ix['name'].")")->fetchAll(PDO::FETCH_ASSOC) as $ii) { if (strtolower($ii['name'])==='ragione_sociale') $uniqRS=true; } }
            }
        }
        $fkC = $hasRS && $uniqRS;
    } catch (Throwable $e) {}
    try {
        $colsA = $pdo->query("PRAGMA table_info(articoli)")->fetchAll(PDO::FETCH_ASSOC);
        $hasCod = false; $uniqCod = false;
        foreach ($colsA as $c) { if (strtolower($c['name'])==='codice') { $hasCod=true; if ((int)$c['pk']>0) $uniqCod=true; } }
        if ($hasCod && !$uniqCod) {
            foreach ($pdo->query("PRAGMA index_list(articoli)")->fetchAll(PDO::FETCH_ASSOC) as $ix) {
                if ((int)$ix['unique']===1) { foreach ($pdo->query("PRAGMA index_info(".$ix['name'].")")->fetchAll(PDO::FETCH_ASSOC) as $ii) { if (strtolower($ii['name'])==='codice') $uniqCod=true; } }
            }
        }
        $fkA = $hasCod && $uniqCod;
    } catch (Throwable $e) {}
    $fkCsql = $fkC ? ",\n    FOREIGN KEY (cliente) REFERENCES clienti(ragione_sociale) ON UPDATE CASCADE ON DELETE RESTRICT" : "";
    $fkAsql = $fkA ? ",\n    FOREIGN KEY (articolo) REFERENCES articoli(codice) ON UPDATE CASCADE ON DELETE RESTRICT" : "";
    $sql = "CREATE TABLE IF NOT EXISTS materiale (\n"
        . "    id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
        . "    documento VARCHAR(30) NOT NULL DEFAULT '' ,\n"
        . "    intervento VARCHAR(20) NOT NULL DEFAULT '' ,\n"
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
        . $fkCsql . $fkAsql . "\n);";
    $pdo->exec($sql);
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_cliente ON materiale(cliente);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_articolo ON materiale(articolo);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_materiale_documento ON materiale(documento);");
}
try { materiale_ensure_table($pdo); } catch (Throwable $e) { $erroreTabella = $e->getMessage(); }

// --- Clienti ---
$clienti = [];
try { $clienti = $pdo->query("SELECT ragione_sociale FROM clienti ORDER BY ragione_sociale ASC")->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $clienti = []; }
// Mappa cliente -> email (per anteprima mail in modale) + dati azienda per anteprima
$clientiEmailMap = [];
try {
    // Legge tutta la riga e cerca le chiavi 'ragione_sociale' e 'email' in modo tollerante (trim + minuscolo).
    // Così la mappa non resta vuota se PRAGMA restituisce il nome colonna con maiuscole/spazi diversi.
    $righeCliMap = $pdo->query("SELECT * FROM clienti")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($righeCliMap as $rMap) {
        $rs = ''; $em = '';
        foreach ($rMap as $k => $v) {
            $kn = strtolower(trim((string)$k));
            if ($kn === 'ragione_sociale') $rs = trim((string)($v ?? ''));
            if ($kn === 'email') $em = trim((string)($v ?? '')); // mail cliente = solo campo email di tabella clienti
        }
        if ($rs !== '') $clientiEmailMap[$rs] = $em;
    }
} catch (Throwable $e) { $clientiEmailMap = []; }
$aziendaPerEmail = materiale_carica_azienda();

// --- Articoli ---
function articoli_colonne(PDO $pdo): array {
    $cols = [];
    try { $cols = $pdo->query("PRAGMA table_info(articoli)")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
    $nomi = [];
    foreach ($cols as $c) { $nomi[strtolower($c['name'])] = $c['name']; }
    $trova = function(array $candidati) use ($nomi) {
        foreach ($candidati as $cand) { if (isset($nomi[strtolower($cand)])) return $nomi[strtolower($cand)]; }
        return null;
    };
    return [
        'codice' => $trova(['codice','cod_articolo','codice_articolo','cod']),
        'descrizione' => $trova(['descrizione','descrizione_articolo','desc','nome','denominazione','articolo']),
        'unita_misura' => $trova(['unita_misura','unita','um','unita_di_misura','misura','u_m']),
        'iva' => $trova(['iva','aliquota_iva','percentuale_iva','iva_perc','aliquota','perc_iva']),
        'prezzo' => $trova(['prezzo','prezzo_vendita','prezzo_listino','prezzo_unitario','prezzo_acquisto','costo','importo','prezzo_ivato']),
    ];
}
function carica_articoli(PDO $pdo): array {
    $map = articoli_colonne($pdo);
    if (empty($map) || empty($map['codice'])) return [];
    $selDesc = $map['descrizione'] ? '"'.$map['descrizione'].'" AS descrizione' : "'' AS descrizione";
    $selUm = $map['unita_misura'] ? '"'.$map['unita_misura'].'" AS unita_misura' : "'' AS unita_misura";
    $selIva = $map['iva'] ? '"'.$map['iva'].'" AS iva' : "NULL AS iva";
    $selPrezzo = $map['prezzo'] ? '"'.$map['prezzo'].'" AS prezzo' : "NULL AS prezzo";
    $sql = 'SELECT "'.$map['codice'].'" AS codice, '.$selDesc.', '.$selUm.', '.$selIva.', '.$selPrezzo.' FROM articoli ORDER BY "'.$map['codice'].'" ASC';
    try { return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { return []; }
}
function trova_articolo(PDO $pdo, string $codice): ?array {
    $map = articoli_colonne($pdo);
    if (empty($map) || empty($map['codice'])) return null;
    $selDesc = $map['descrizione'] ? '"'.$map['descrizione'].'" AS descrizione' : "'' AS descrizione";
    $selUm = $map['unita_misura'] ? '"'.$map['unita_misura'].'" AS unita_misura' : "'' AS unita_misura";
    $selIva = $map['iva'] ? '"'.$map['iva'].'" AS iva' : "NULL AS iva";
    $selPrezzo = $map['prezzo'] ? '"'.$map['prezzo'].'" AS prezzo' : "NULL AS prezzo";
    $sql = 'SELECT "'.$map['codice'].'" AS codice, '.$selDesc.', '.$selUm.', '.$selIva.', '.$selPrezzo.' FROM articoli WHERE "'.$map['codice'].'" = ? LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute([$codice]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
$articoli = carica_articoli($pdo);
$articoliByCodice = [];
foreach ($articoli as $a) { $articoliByCodice[(string)$a['codice']] = $a; }

// --- Filtri lista documenti ---
$filtroCliente = trim($_GET['f_cliente'] ?? '');
$filtroArticolo = trim($_GET['f_articolo'] ?? '');
$docAppenaSalvato = trim($_GET['doc'] ?? '');

// --- Stato form ---
$errore = '';
$messaggio = '';
if (isset($erroreTabella)) $errore = "Tabella materiale non creata: " . $erroreTabella;
$clienteSel = '';
$dataDoc = date('Y-m-d');
$interventoSel = '';
$inIframe = (isset($_GET['iframe']) && (string)$_GET['iframe'] === '1') || (isset($_GET['from']) && (string)$_GET['from'] === 'dashboard') || (isset($_POST['iframe']) && (string)$_POST['iframe'] === '1');
$modificaDocumento = ''; // se valorizzato, il form sta modificando quel documento
// Dopo il salvataggio restiamo sullo stesso cliente: il redirect passa ?cliente=...&data=...
// Qui lo rileggiamo, con campi puliti (1 riga vuota) ma cliente selezionato
// Da dashboard.php arriva anche ?intervento=123 (o ?id_intervento=123)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !isset($_GET['modifica_doc'])) {
    if (isset($_GET['cliente']) && trim((string)$_GET['cliente']) !== '') {
        $cGet = trim((string)$_GET['cliente']);
        if (empty($clienti) || in_array($cGet, $clienti, true)) $clienteSel = $cGet;
    }
    if (isset($_GET['data']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['data'])) $dataDoc = (string)$_GET['data'];
    $intGet = trim((string)($_GET['intervento'] ?? $_GET['id_intervento'] ?? ''));
    if ($intGet !== '' && mb_strlen($intGet) <= 20) $interventoSel = $intGet;
}
// Righe del form: 1 riga vuota di default
$righeForm = [
    ['articolo'=>'','descrizione'=>'','unita_misura'=>'','iva'=>'','prezzo'=>'','qta'=>'1']
];

// --- Genera numero documento: DOC-AAAAMMGG-001 ---
function genera_numero_documento(PDO $pdo, string $dataDoc): string {
    $pref = 'DOC-' . date('Ymd', strtotime($dataDoc)) . '-';
    try {
        $st = $pdo->prepare("SELECT documento FROM materiale WHERE documento LIKE ? ORDER BY documento DESC LIMIT 1");
        $st->execute([$pref . '%']);
        $ultimo = $st->fetchColumn();
        if ($ultimo) {
            $num = (int)substr((string)$ultimo, -3) + 1;
        } else {
            $num = 1;
        }
    } catch (Throwable $e) { $num = 1; }
    return $pref . str_pad((string)$num, 3, '0', STR_PAD_LEFT);
}
$numeroDocAnteprima = genera_numero_documento($pdo, $dataDoc);

// --- POST: salva documento (piu righe, stesso cliente) ---
$azionePost = $_POST['azione'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($azionePost === 'salva_documento' || $azionePost === 'salva_e_stampa' || $azionePost === 'salva_e_invia_email')) {
    if (!verifica_csrf($_POST['csrf_token'] ?? '')) {
        $errore = "Token CSRF non valido. Ricarica la pagina.";
    } else {
        $clienteSel = trim($_POST['cliente'] ?? '');
        $interventoSel = trim((string)($_POST['intervento'] ?? $_POST['id_intervento'] ?? ''));
        if (isset($_POST['iframe']) && (string)$_POST['iframe'] === '1') $inIframe = true;
        if (mb_strlen($interventoSel) > 20) $interventoSel = mb_substr($interventoSel, 0, 20);
        $modificaDocumento = trim($_POST['documento_modifica'] ?? '');
        $dataDoc = trim($_POST['data_documento'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataDoc)) $dataDoc = date('Y-m-d');
        $artArr = $_POST['articolo'] ?? [];
        $descArr = $_POST['descrizione'] ?? [];
        $umArr = $_POST['unita_misura'] ?? [];
        $ivaArr = $_POST['iva'] ?? [];
        $prezzoArr = $_POST['prezzo'] ?? [];
        $qtaArr = $_POST['qta'] ?? [];
        $righeForm = [];
        $righeValide = [];
        if ($clienteSel === '') $errore = "Seleziona un cliente.";
        elseif (mb_strlen($clienteSel) > 30) $errore = "Cliente: massimo 30 caratteri.";
        elseif (!empty($clienti) && !in_array($clienteSel, $clienti, true)) $errore = "Cliente non trovato in tabella clienti.";
        $n = max(count($artArr), count($descArr), count($umArr), count($ivaArr), count($prezzoArr), count($qtaArr));
        for ($i = 0; $i < $n; $i++) {
            $r = [
                'articolo' => trim($artArr[$i] ?? ''),
                'descrizione' => trim($descArr[$i] ?? ''),
                'unita_misura' => strtoupper(trim($umArr[$i] ?? '')),
                'iva' => trim($ivaArr[$i] ?? ''),
                'prezzo' => trim(str_replace(',', '.', $prezzoArr[$i] ?? '')),
                'qta' => trim(str_replace(',', '.', $qtaArr[$i] ?? '')),
            ];
            // Riga completamente vuota = ignorata
            if ($r['articolo'] === '' && $r['descrizione'] === '' && $r['prezzo'] === '' && $r['qta'] === '') continue;
            $righeForm[] = $r;
            // Validazione riga, con fallback da articoli solo per campi vuoti
            if ($errore !== '') continue;
            if ($r['articolo'] === '') { $errore = "Riga " . ($i+1) . ": seleziona un articolo."; continue; }
            if (mb_strlen($r['articolo']) > 20) { $errore = "Riga " . ($i+1) . ": articolo massimo 20 caratteri."; continue; }
            $rigaArt = $articoliByCodice[$r['articolo']] ?? trova_articolo($pdo, $r['articolo']);
            if (!empty($articoli) && !$rigaArt) { $errore = "Riga " . ($i+1) . ": articolo non trovato in tabella articoli."; continue; }
            if ($rigaArt) {
                if ($r['descrizione'] === '' && !empty($rigaArt['descrizione'])) $r['descrizione'] = trim((string)$rigaArt['descrizione']);
                if ($r['unita_misura'] === '' && !empty($rigaArt['unita_misura'])) $r['unita_misura'] = strtoupper(trim((string)$rigaArt['unita_misura']));
                if ($r['iva'] === '' && $rigaArt['iva'] !== null && $rigaArt['iva'] !== '') $r['iva'] = (string)(int)$rigaArt['iva'];
                if ($r['prezzo'] === '' && $rigaArt['prezzo'] !== null && $rigaArt['prezzo'] !== '') $r['prezzo'] = (string)round((float)$rigaArt['prezzo'], 2);
                // aggiorna la riga nel form con i valori completati
                $righeForm[count($righeForm)-1] = $r;
            }
            if (mb_strlen($r['descrizione']) > 80) { $errore = "Riga " . ($i+1) . ": descrizione massimo 80 caratteri."; continue; }
            if ($r['unita_misura'] === '' || mb_strlen($r['unita_misura']) > 3) { $errore = "Riga " . ($i+1) . ": unita di misura massimo 3 caratteri (es. PZ, KG, MT)."; continue; }
            if ($r['iva'] === '' || !ctype_digit($r['iva']) || (int)$r['iva'] < 0 || (int)$r['iva'] > 99) { $errore = "Riga " . ($i+1) . ": IVA numero intero tra 0 e 99."; continue; }
            if ($r['prezzo'] === '' || !is_numeric($r['prezzo']) || (float)$r['prezzo'] < 0) { $errore = "Riga " . ($i+1) . ": prezzo non valido."; continue; }
            if ($r['qta'] === '' || !is_numeric($r['qta']) || (float)$r['qta'] < 0) { $errore = "Riga " . ($i+1) . ": quantita non valida."; continue; }
            $righeValide[] = $r;
        }
        if ($errore === '' && empty($righeValide)) $errore = "Aggiungi almeno una riga con articolo, prezzo e quantita.";
        if ($errore === '') {
            $isModifica = $modificaDocumento !== '';
            $numeroDoc = $isModifica ? $modificaDocumento : genera_numero_documento($pdo, $dataDoc);
            $createdAt = $dataDoc . ' ' . date('H:i:s');
            try {
                $pdo->beginTransaction();
                if ($isModifica) {
                    // Modifica: cancella le vecchie righe dello stesso documento, poi reinserisce le nuove
                    $pdo->prepare("DELETE FROM materiale WHERE documento=?")->execute([$numeroDoc]);
                }
                $stmt = $pdo->prepare("INSERT INTO materiale (documento, intervento, cliente, articolo, descrizione, unita_misura, iva, prezzo, qta, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($righeValide as $rv) {
                    $stmt->execute([$numeroDoc, $interventoSel, $clienteSel, $rv['articolo'], $rv['descrizione'], $rv['unita_misura'], (int)$rv['iva'], round((float)$rv['prezzo'], 2), round((float)$rv['qta'], 2), $createdAt]);
                }
                $pdo->commit();
                if ($azionePost === 'salva_e_stampa') {
                    header("Location: materiale.php?" . ($isModifica ? "mod=1" : "ok=1") . "&doc=" . urlencode($numeroDoc) . "&stampa_modal=" . urlencode($numeroDoc) . "&cliente=" . urlencode($clienteSel) . "&data=" . urlencode($dataDoc) . ($interventoSel !== "" ? "&intervento=" . urlencode($interventoSel) : "") . ($inIframe ? "&iframe=1&from=dashboard" : ""));
                } elseif ($azionePost === 'salva_e_invia_email') {
                    $emailEsito = 'err'; $emailTo = ''; $emailErr = '';
                    $emailTo = materiale_email_cliente($pdo, $clienteSel);
                    if ($emailTo === '' || !filter_var($emailTo, FILTER_VALIDATE_EMAIL)) {
                        $emailEsito = 'noemail';
                    } else {
                        $cfgAz = materiale_carica_azienda();
                        $azRagMail = $cfgAz['ragione_sociale'] ?? 'Azienda';
                        $totNoMail = 0; $totConMail = 0; $righeHtml = ''; $righeTxt = '';
                        foreach ($righeValide as $rv) {
                            $no = round((float)$rv['qta'] * (float)$rv['prezzo'], 2); $con = round($no * (1 + (int)$rv['iva'] / 100.0), 2);
                            $totNoMail += $no; $totConMail += $con;
                            $righeHtml .= '<tr><td>' . esc($rv['articolo']) . '</td><td>' . esc($rv['descrizione']) . '</td><td>' . esc($rv['unita_misura']) . '</td><td>' . (int)$rv['iva'] . '%</td><td style="text-align:right">' . euro($rv['prezzo']) . '</td><td style="text-align:right">' . number_format((float)$rv['qta'], 2, ',', '.') . '</td><td style="text-align:right"><b>' . euro($no) . '</b></td><td style="text-align:right"><b>' . euro($con) . '</b></td></tr>';
                            $righeTxt .= $rv['articolo'] . ' - ' . $rv['descrizione'] . ' (' . $rv['unita_misura'] . ') IVA ' . $rv['iva'] . '% - ' . $rv['prezzo'] . ' x ' . $rv['qta'] . ' = ' . euro($con) . "\n";
                        }
                        $totIvaMail = $totConMail - $totNoMail;
                        $oggMail = 'Buono di consegna ' . $numeroDoc . ' del ' . date('d/m/Y', strtotime($dataDoc)) . ' - ' . $azRagMail;
                        $htmlMail = '<div style="font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:14px"><h2 style="margin:0 0 6px">Buono di consegna ' . esc($numeroDoc) . '</h2><p style="margin:0 0 12px">Data: ' . esc(date('d/m/Y', strtotime($dataDoc))) . ' &nbsp;·&nbsp; Cliente: <b>' . esc($clienteSel) . '</b>' . ($interventoSel !== '' ? ' &nbsp;·&nbsp; Intervento #' . esc($interventoSel) : '') . '</p><p>Gentile cliente,<br>di seguito trova il dettaglio del buono di consegna N. ' . esc($numeroDoc) . '.</p><table style="width:100%;border-collapse:collapse;font-size:13px"><tr><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Articolo</th><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Descrizione</th><th style="padding:8px;background:#0f172a;color:#fff">U.M.</th><th style="padding:8px;background:#0f172a;color:#fff">IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Prezzo</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Qta</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. senza IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. con IVA</th></tr>' . $righeHtml . '</table><p style="text-align:right">Totale senza IVA: <b>' . euro($totNoMail) . '</b><br>IVA totale: <b>' . euro($totIvaMail) . '</b><br><span style="font-size:16px">Totale documento con IVA: <b>' . euro($totConMail) . '</b></span></p><p style="color:#64748b;font-size:12px">' . esc($azRagMail) . ($cfgAz['email'] ?? '' ? ' - ' . esc($cfgAz['email']) : '') . '</p></div>';
                        $txtMail = "Buono di consegna " . $numeroDoc . " del " . date('d/m/Y', strtotime($dataDoc)) . "\nCliente: " . $clienteSel . ($interventoSel !== '' ? " - Intervento #" . $interventoSel : "") . "\n\nGentile cliente,\ndi seguito trova il dettaglio del buono di consegna N. " . $numeroDoc . ".\n\n" . $righeTxt . "\nTotale senza IVA: " . euro($totNoMail) . "\nIVA totale: " . euro($totIvaMail) . "\nTotale documento con IVA: " . euro($totConMail) . "\n\n" . $azRagMail;
                        // Come in login.php: solo se smtp_enabled='1' e mail_smtp.php esiste nella stessa cartella
                        if (($cfgAz['smtp_enabled'] ?? '0') === '1' && file_exists(__DIR__ . '/mail_smtp.php')) {
                            require_once __DIR__ . '/mail_smtp.php';
                            // Attenzione all'ordine come in login.php: testo poi html
                            $resMail = inviaMailSmtp($cfgAz, $emailTo, $oggMail, $txtMail, $htmlMail);
                            $emailEsito = !empty($resMail['ok']) ? 'ok' : 'err';
                            $emailErr = (string)($resMail['errore'] ?? 'errore SMTP');
                            if ($emailEsito !== 'ok') error_log('Materiale mail fallita doc ' . $numeroDoc . ': ' . $emailErr);
                        } else {
                            $emailEsito = 'err';
                            $emailErr = 'SMTP non abilitato o mail_smtp.php mancante';
                            error_log('Materiale: SMTP non abilitato o mail_smtp.php mancante');
                        }
                    }
                    $qMail = '&email=' . $emailEsito . '&email_to=' . urlencode($emailTo) . ($emailEsito === 'err' ? '&email_err=' . urlencode($emailErr) : '');
                    header("Location: materiale.php?" . ($isModifica ? "mod=1" : "ok=1") . "&doc=" . urlencode($numeroDoc) . "&cliente=" . urlencode($clienteSel) . "&data=" . urlencode($dataDoc) . ($interventoSel !== "" ? "&intervento=" . urlencode($interventoSel) : "") . ($inIframe ? "&iframe=1&from=dashboard" : "") . ($filtroCliente ? "&f_cliente=" . urlencode($filtroCliente) : "") . $qMail);
                } else {
                    header("Location: materiale.php?" . ($isModifica ? "mod=1" : "ok=1") . "&doc=" . urlencode($numeroDoc) . "&cliente=" . urlencode($clienteSel) . "&data=" . urlencode($dataDoc) . ($interventoSel !== "" ? "&intervento=" . urlencode($interventoSel) : "") . ($inIframe ? "&iframe=1&from=dashboard" : "") . ($filtroCliente ? "&f_cliente=" . urlencode($filtroCliente) : ""));
                }
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errore = "Errore salvataggio documento: " . $e->getMessage();
            }
        }
        if (empty($righeForm)) $righeForm = [['articolo'=>'','descrizione'=>'','unita_misura'=>'','iva'=>'','prezzo'=>'','qta'=>'1']];
        $numeroDocAnteprima = $modificaDocumento !== '' ? $modificaDocumento : genera_numero_documento($pdo, $dataDoc);
    }
}

// --- Modifica documento: carica le sue righe nel form ---
if (isset($_GET['modifica_doc']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $docMod = trim($_GET['modifica_doc']);
    if ($docMod !== '' && $docMod !== 'Riga singola') {
        try {
            $stMod = $pdo->prepare("SELECT * FROM materiale WHERE documento=? ORDER BY id ASC");
            $stMod->execute([$docMod]);
            $righeMod = $stMod->fetchAll(PDO::FETCH_ASSOC);
            if ($righeMod) {
                $modificaDocumento = $docMod;
                $numeroDocAnteprima = $docMod;
                $clienteSel = $righeMod[0]['cliente'];
                $interventoSel = (string)($righeMod[0]['intervento'] ?? '');
                $dataDoc = substr((string)$righeMod[0]['created_at'], 0, 10);
                $righeForm = [];
                foreach ($righeMod as $rm) {
                    $righeForm[] = ['articolo'=>$rm['articolo'],'descrizione'=>$rm['descrizione'],'unita_misura'=>$rm['unita_misura'],'iva'=>(string)$rm['iva'],'prezzo'=>(string)$rm['prezzo'],'qta'=>(string)$rm['qta']];
                }
            } else {
                $errore = "Documento " . $docMod . " non trovato.";
            }
        } catch (Throwable $e) { $errore = $e->getMessage(); }
    }
}

// --- Eliminazione documento intero o singola riga ---
if (isset($_GET['elimina_doc']) && isset($_GET['csrf'])) {
    if (!verifica_csrf($_GET['csrf'])) { $errore = "Token CSRF non valido per eliminazione."; }
    else {
        $docDel = trim($_GET['elimina_doc']);
        try { $pdo->prepare("DELETE FROM materiale WHERE documento=?")->execute([$docDel]); header("Location: materiale.php?del_doc=1"); exit; } catch (Throwable $e) { $errore = $e->getMessage(); }
    }
}
if (isset($_GET['elimina_riga']) && isset($_GET['csrf'])) {
    if (!verifica_csrf($_GET['csrf'])) { $errore = "Token CSRF non valido per eliminazione."; }
    else {
        $idDel = (int)$_GET['elimina_riga'];
        try { $pdo->prepare("DELETE FROM materiale WHERE id=?")->execute([$idDel]); header("Location: materiale.php?del=1"); exit; } catch (Throwable $e) { $errore = $e->getMessage(); }
    }
}

// --- Lista documenti raggruppati per documento ---
$where = []; $params = [];
if ($filtroCliente !== '') { $where[] = "cliente LIKE ?"; $params[] = "%".$filtroCliente."%"; }
if ($filtroArticolo !== '') { $where[] = "articolo LIKE ?"; $params[] = "%".$filtroArticolo."%"; }
$whereSql = $where ? "WHERE " . implode(" AND ", $where) : "";
$documenti = [];
$totDocGeneraleNo = 0; $totDocGeneraleCon = 0; $conteggioDoc = 0;
try {
    $stmt = $pdo->prepare("SELECT * FROM materiale $whereSql ORDER BY created_at DESC, documento DESC, id ASC LIMIT 500");
    $stmt->execute($params);
    $tutte = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $gruppi = [];
    foreach ($tutte as $r) {
        $doc = trim($r['documento'] ?? '');
        $chiave = $doc !== '' ? $doc : 'SINGOLA-' . $r['id'];
        if (!isset($gruppi[$chiave])) {
            $gruppi[$chiave] = ['documento'=>$doc !== '' ? $doc : 'Riga singola', 'intervento'=>(string)($r['intervento'] ?? ''), 'cliente'=>$r['cliente'], 'data'=>$r['created_at'], 'righe'=>[], 'tot_no'=>0, 'tot_con'=>0];
        }
        $gruppi[$chiave]['righe'][] = $r;
        $gruppi[$chiave]['tot_no'] += (float)($r['totale_noiva'] ?? 0);
        $gruppi[$chiave]['tot_con'] += (float)($r['totale_coniva'] ?? 0);
    }
    $documenti = array_values($gruppi);
    $conteggioDoc = count($documenti);
    foreach ($documenti as $d) { $totDocGeneraleNo += $d['tot_no']; $totDocGeneraleCon += $d['tot_con']; }
} catch (Throwable $e) { $errore = $errore ?: $e->getMessage(); }

// --- Raggruppamento per cliente per la modale archivio ---
$documentiPerCliente = [];
foreach ($documenti as $d) {
    $cl = $d['cliente'] !== '' ? $d['cliente'] : '(senza cliente)';
    if (!isset($documentiPerCliente[$cl])) $documentiPerCliente[$cl] = ['cliente'=>$cl, 'docs'=>[], 'tot_no'=>0, 'tot_con'=>0, 'n'=>0];
    $documentiPerCliente[$cl]['docs'][] = $d;
    $documentiPerCliente[$cl]['tot_no'] += $d['tot_no'];
    $documentiPerCliente[$cl]['tot_con'] += $d['tot_con'];
    $documentiPerCliente[$cl]['n']++;
}
ksort($documentiPerCliente);

// Totali del form corrente (per anteprima, calcolati in JS ma ricalcolati qui se ci sono righe)
$totFormNo = 0; $totFormCon = 0;
foreach ($righeForm as $rf) {
    if ($rf['prezzo'] !== '' && $rf['qta'] !== '' && is_numeric($rf['prezzo']) && is_numeric($rf['qta'])) {
        $no = round((float)$rf['qta'] * (float)$rf['prezzo'], 2);
        $ivaP = ($rf['iva'] !== '' && ctype_digit($rf['iva'])) ? (int)$rf['iva'] : 0;
        $con = round($no * (1 + $ivaP/100), 2);
        $totFormNo += $no; $totFormCon += $con;
    }
}

// --- STAMPA DOCUMENTO (layout professionale) ---
if (isset($_GET['stampa']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $docStampa = trim($_GET['stampa']);
    $righeStampa = [];
    $clienteStampa = '';
    $dataStampa = '';
    try {
        $stS = $pdo->prepare("SELECT * FROM materiale WHERE documento=? ORDER BY id ASC");
        $stS->execute([$docStampa]);
        $righeStampa = $stS->fetchAll(PDO::FETCH_ASSOC);
        $interventoStampa = '';
        if ($righeStampa) { $clienteStampa = $righeStampa[0]['cliente']; $interventoStampa = (string)($righeStampa[0]['intervento'] ?? ''); $dataStampa = substr((string)$righeStampa[0]['created_at'], 0, 10); }
    } catch (Throwable $e) { $righeStampa = []; }
    // Dati azienda da azienda.json (solo campi utili per intestazione, mai password SMTP)
    $azienda = [];
    $percorsiAzienda = [__DIR__ . '/azienda.json']; // solo stessa directory
    foreach ($percorsiAzienda as $pa) { if (is_file($pa)) { $tmp = json_decode((string)file_get_contents($pa), true); if (is_array($tmp)) { $azienda = $tmp; break; } } }
    $azRag = $azienda['ragione_sociale'] ?? 'Azienda';
    $azVia = $azienda['via'] ?? '';
    $azCitta = $azienda['citta'] ?? '';
    $azProv = $azienda['prov'] ?? '';
    $azPiva = $azienda['piva'] ?? '';
    $azEmail = $azienda['email'] ?? '';
    $azTel = $azienda['tel'] ?? '';
    $azCell = $azienda['cell'] ?? '';
    $azSdi = $azienda['sdi'] ?? '';
    $azLogo = $azienda['logo'] ?? '';
    // Dati cliente da tabella clienti (lettura dinamica colonne, cosi funziona con qualsiasi struttura)
    $clienteDati = [];
    try {
        $colsCli = $pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC);
        $nomiCli = [];
        foreach ($colsCli as $cc) { $nomiCli[strtolower($cc['name'])] = $cc['name']; }
        if ($nomiCli) {
            $colRS = $nomiCli['ragione_sociale'] ?? null;
            if ($colRS) {
                $stC = $pdo->prepare('SELECT * FROM clienti WHERE "' . $colRS . '" = ? LIMIT 1');
                $stC->execute([$clienteStampa]);
                $clienteDati = $stC->fetch(PDO::FETCH_ASSOC) ?: [];
            }
        }
    } catch (Throwable $e) { $clienteDati = []; }
    $getCli = function(array $candidati) use ($clienteDati) {
        foreach ($candidati as $cand) {
            foreach ($clienteDati as $k => $v) {
                if (strtolower($k) === strtolower($cand) && trim((string)$v) !== '') return trim((string)$v);
            }
        }
        return '';
    };
    $cliRag = $getCli(['ragione_sociale','cliente','denominazione','nome']) ?: $clienteStampa;
    $cliVia = $getCli(['via','indirizzo','indirizzo_sede','sede','indirizzo_legale','via_sede']);
    $cliCitta = $getCli(['citta','città','comune','localita']);
    $cliProv = $getCli(['prov','provincia','pr']);
    $cliCap = $getCli(['cap','codice_postale']);
    $cliPiva = $getCli(['piva','partita_iva','p_iva','partitaiva']);
    $cliCf = $getCli(['codice_fiscale','cf','cod_fiscale']);
    $cliTel = $getCli(['tel','telefono','telefono1','tel1']);
    $cliCell = $getCli(['cell','cellulare','mobile']);
    $cliEmail = $getCli(['email']); // mail cliente = solo campo email di tabella clienti
    $cliSdi = $getCli(['sdi','codice_sdi','cod_sdi','codice_destinatario']);
    $totStampaNo = 0; $totStampaCon = 0;
    foreach ($righeStampa as $rs) { $totStampaNo += (float)($rs['totale_noiva'] ?? 0); $totStampaCon += (float)($rs['totale_coniva'] ?? 0); }
    $totStampaIva = $totStampaCon - $totStampaNo;
    // Pulisci buffer e stampa solo il layout di stampa
    if (ob_get_length()) ob_clean();
    ?>
<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>Stampa <?= esc($docStampa) ?></title>
<style>
@page{size:A4 portrait;margin:14mm} *{box-sizing:border-box}body{margin:0;font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:13px}
.foglio{max-width:820px;margin:0 auto;padding:28px 30px}
.testata{display:flex;justify-content:space-between;gap:20px;border-bottom:3px solid #0f172a;padding-bottom:14px}
.logo{max-height:64px;max-width:200px}
.az-rag{font-size:22px;font-weight:800;color:#0f172a;margin:0}
.az-riga{color:#334155;font-size:12.5px;line-height:1.5;margin:2px 0}
.doc-titolo{margin:18px 0 12px;display:flex;justify-content:space-between;align-items:flex-end;gap:16px}
.doc-titolo h1{margin:0;font-size:24px;color:#0f172a}
.doc-titolo .num{font-size:14px;color:#475569}
.destinatario{border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;background:#f8fafc;margin-bottom:16px}
.destinatario small{color:#64748b;text-transform:uppercase;letter-spacing:.8px;font-size:11px}
.destinatario b{font-size:16px}
.destinatario div{line-height:1.5}
table{width:100%;border-collapse:collapse;font-size:13px}
th{text-align:left;padding:9px 8px;background:#0f172a;color:#fff;font-size:11px;text-transform:uppercase}
td{padding:9px 8px;border-bottom:1px solid #e2e8f0;vertical-align:top}
td.num, th.num{text-align:right}
.totali{margin-top:14px;display:flex;justify-content:flex-end}
.totali table{width:320px}
.totali td{border:0;padding:6px 8px}
.totali .grand td{border-top:2px solid #0f172a;font-size:16px;font-weight:800}
.firme{display:flex;justify-content:space-between;margin-top:36px;color:#475569;font-size:12px}
.firme div{border-top:1px solid #94a3b8;padding-top:6px;width:260px;text-align:center}
.no-print{margin:16px auto;max-width:820px;display:flex;gap:10px;flex-wrap:wrap}
.btn{padding:10px 16px;border-radius:8px;font-weight:700;font-size:14px;border:0;cursor:pointer;text-decoration:none;display:inline-block}
.btn-p{background:#0f172a;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
@media print{ .no-print{display:none!important} body{margin:0} .foglio{max-width:none;padding:0} }
@media(max-width:640px){ .foglio{padding:14px 10px} .testata{flex-direction:column;gap:10px} .doc-titolo{flex-direction:column;align-items:flex-start;gap:4px} .doc-titolo h1{font-size:20px} .totali table{width:100%} .firme{flex-direction:column;gap:14px} .firme div{width:100%} table{font-size:12px} th,td{padding:6px 5px} }
@media(max-width:900px) and (orientation:landscape){ .foglio{padding:16px} }
</style></head><body>
<div class="no-print">
  <button class="btn btn-p" onclick="window.print()">🖨 Stampa</button>
  <span style="align-self:center;color:#64748b;font-size:13px">Documento salvato. Questa &egrave; l'anteprima di stampa.</span>
</div>
<div class="foglio">
  <div class="testata">
    <div>
      <?php if ($azLogo && is_file(__DIR__ . '/' . $azLogo)): ?><img class="logo" src="<?= esc($azLogo) ?>" alt="Logo"><?php endif; ?>
      <p class="az-rag"><?= esc($azRag) ?></p>
      <p class="az-riga"><?= esc(trim($azVia . ' - ' . $azCitta . ($azProv ? ' (' . $azProv . ')' : ''), ' -')) ?></p>
      <?php if ($azPiva): ?><p class="az-riga">P.IVA <?= esc($azPiva) ?><?= $azSdi ? ' &nbsp;·&nbsp; Cod. SDI ' . esc($azSdi) : '' ?></p><?php endif; ?>
      <p class="az-riga"><?= esc($azEmail) ?><?= $azTel ? ' &nbsp;·&nbsp; Tel ' . esc($azTel) : '' ?><?= $azCell ? ' &nbsp;·&nbsp; Cell ' . esc($azCell) : '' ?></p>
    </div>
    <div style="text-align:right">
      <div style="font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.8px">Buono di consegna</div>
      <div style="font-size:20px;font-weight:800"><?= esc($docStampa) ?></div>
      <div style="color:#475569">Data: <?= esc($dataStampa ? date('d/m/Y', strtotime($dataStampa)) : date('d/m/Y')) ?></div>
    </div>
  </div>
  <div class="doc-titolo"><h1>Buono di consegna</h1><span class="num">N. <?= esc($docStampa) ?> del <?= esc($dataStampa ? date('d/m/Y', strtotime($dataStampa)) : '') ?><?php if (!empty($interventoStampa)): ?><br><span style="font-size:12px;color:#0ea5e9;font-weight:700">Intervento #<?= esc($interventoStampa) ?></span><?php endif; ?></span></div>
  <div class="destinatario">
    <small>Spett.le - Intestatario</small><br>
    <b><?= esc($cliRag) ?></b>
    <div><?= esc(trim($cliVia . ' ' . $cliCap . ' ' . $cliCitta . ($cliProv ? ' (' . $cliProv . ')' : ''))) ?></div>
    <?php if ($cliPiva): ?><div>P.IVA <?= esc($cliPiva) ?></div><?php endif; ?>
    <?php if ($cliCf): ?><div>Cod. Fiscale <?= esc($cliCf) ?></div><?php endif; ?>
    <?php if ($cliSdi): ?><div>Cod. SDI <?= esc($cliSdi) ?></div><?php endif; ?>
    <?php if ($cliTel || $cliCell || $cliEmail): ?><div><?= esc($cliTel) ?><?= $cliCell ? ' · Cell ' . esc($cliCell) : '' ?><?= $cliEmail ? ' · ' . esc($cliEmail) : '' ?></div><?php endif; ?>
  </div>
  <?php if (!$righeStampa): ?><p>Documento non trovato.</p><?php else: ?>
  <table><tr><th style="width:28px">#</th><th>Articolo</th><th>Descrizione</th><th>U.M.</th><th>IVA</th><th class="num">Prezzo</th><th class="num">Qt&agrave;</th><th class="num">Tot. senza IVA</th><th class="num">Tot. con IVA</th></tr>
  <?php foreach ($righeStampa as $i => $rs): ?><tr><td><?= $i+1 ?></td><td><b><?= esc($rs['articolo']) ?></b></td><td><?= esc($rs['descrizione']) ?></td><td><?= esc($rs['unita_misura']) ?></td><td><?= esc($rs['iva']) ?>%</td><td class="num"><?= euro($rs['prezzo']) ?></td><td class="num"><?= number_format((float)$rs['qta'], 2, ',', '.') ?></td><td class="num"><b><?= euro($rs['totale_noiva']) ?></b></td><td class="num"><b><?= euro($rs['totale_coniva']) ?></b></td></tr><?php endforeach; ?>
  </table>
  <div class="totali"><table>
    <tr><td>Totale senza IVA</td><td class="num"><?= euro($totStampaNo) ?></td></tr>
    <tr><td>IVA totale</td><td class="num"><?= euro($totStampaIva) ?></td></tr>
    <tr class="grand"><td>Totale documento con IVA</td><td class="num"><?= euro($totStampaCon) ?></td></tr>
  </table></div>
  <div class="firme"><div>Il fornitore<br><br><br>_________________________</div><div>Il cliente<br><br><br>_________________________</div></div>
  <?php endif; ?>
</div>
<script>if(window.location.search.indexOf('modal=1')===-1){ window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); }); }</script>
</body></html>
    <?php
    exit;
}
// --- STAMPA TUTTI I DOCUMENTI DEL CLIENTE SELEZIONATO (ridotta / estesa) ---
// NON tocca la stampa singola: nuovo parametro stampa_tutti + forma. Stesso layout A4 portrait,
// stessa testata azienda, stessa modale stampa con iframe. Ridotta = una riga per documento.
// Estesa = per ogni documento, elenco degli articoli contenuti.
if (isset($_GET['stampa_tutti']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $clienteTutti = trim((string)($_GET['stampa_tutti'] ?? ''));
    $formaTutti = (trim((string)($_GET['forma'] ?? 'ridotta')) === 'estesa') ? 'estesa' : 'ridotta';
    $docsTutti = [];
    $totTuttiNo = 0; $totTuttiCon = 0;
    try {
        $stT = $pdo->prepare("SELECT * FROM materiale WHERE LOWER(TRIM(cliente)) = LOWER(TRIM(?)) AND TRIM(COALESCE(documento,'')) != '' ORDER BY documento DESC, id ASC");
        $stT->execute([$clienteTutti]);
        $righeTutti = $stT->fetchAll(PDO::FETCH_ASSOC);
        $gruppiT = [];
        foreach ($righeTutti as $rt) {
            $dk = trim((string)($rt['documento'] ?? ''));
            if ($dk === '') continue;
            if (!isset($gruppiT[$dk])) $gruppiT[$dk] = ['documento' => $dk, 'intervento' => (string)($rt['intervento'] ?? ''), 'cliente' => $rt['cliente'], 'data' => substr((string)$rt['created_at'], 0, 10), 'righe' => [], 'tot_no' => 0, 'tot_con' => 0];
            $gruppiT[$dk]['righe'][] = $rt;
            $gruppiT[$dk]['tot_no'] += (float)($rt['totale_noiva'] ?? 0);
            $gruppiT[$dk]['tot_con'] += (float)($rt['totale_coniva'] ?? 0);
        }
        // Ordine decrescente per numero documento (DOC-AAAAMMGG-###): il piu' recente prima
        krsort($gruppiT);
        $docsTutti = array_values($gruppiT);
        foreach ($docsTutti as $dt) { $totTuttiNo += $dt['tot_no']; $totTuttiCon += $dt['tot_con']; }
    } catch (Throwable $e) { $docsTutti = []; }
    $totTuttiIva = $totTuttiCon - $totTuttiNo;
    // Dati azienda da azienda.json (solo stessa directory, solo campi utili per intestazione, mai password SMTP)
    $aziendaT = [];
    $paT = __DIR__ . '/azienda.json';
    if (is_file($paT)) { $tmpT = json_decode((string)file_get_contents($paT), true); if (is_array($tmpT)) $aziendaT = $tmpT; }
    $azRagT = $aziendaT['ragione_sociale'] ?? 'Azienda';
    $azViaT = $aziendaT['via'] ?? '';
    $azCittaT = $aziendaT['citta'] ?? '';
    $azProvT = $aziendaT['prov'] ?? '';
    $azPivaT = $aziendaT['piva'] ?? '';
    $azEmailT = $aziendaT['email'] ?? '';
    $azTelT = $aziendaT['tel'] ?? '';
    $azCellT = $aziendaT['cell'] ?? '';
    $azSdiT = $aziendaT['sdi'] ?? '';
    $azLogoT = $aziendaT['logo'] ?? '';
    // Dati cliente da tabella clienti (lettura dinamica colonne, come stampa singola)
    $clienteDatiT = [];
    try {
        $colsCliT = $pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC);
        $nomiCliT = [];
        foreach ($colsCliT as $cc) { $nomiCliT[strtolower($cc['name'])] = $cc['name']; }
        if ($nomiCliT) {
            $colRST = $nomiCliT['ragione_sociale'] ?? null;
            if ($colRST) {
                $stCT = $pdo->prepare('SELECT * FROM clienti WHERE LOWER(TRIM("' . $colRST . '")) = LOWER(TRIM(?)) LIMIT 1');
                $stCT->execute([$clienteTutti]);
                $clienteDatiT = $stCT->fetch(PDO::FETCH_ASSOC) ?: [];
            }
        }
    } catch (Throwable $e) { $clienteDatiT = []; }
    $getCliT = function(array $candidati) use ($clienteDatiT) {
        foreach ($candidati as $cand) {
            foreach ($clienteDatiT as $k => $v) {
                if (strtolower($k) === strtolower($cand) && trim((string)$v) !== '') return trim((string)$v);
            }
        }
        return '';
    };
    $cliRagT = $getCliT(['ragione_sociale','cliente','denominazione','nome']) ?: $clienteTutti;
    $cliViaT = $getCliT(['via','indirizzo','indirizzo_sede','sede','indirizzo_legale','via_sede']);
    $cliCittaT = $getCliT(['citta','città','comune','localita']);
    $cliProvT = $getCliT(['prov','provincia','pr']);
    $cliCapT = $getCliT(['cap','codice_postale']);
    $cliPivaT = $getCliT(['piva','partita_iva','p_iva','partitaiva']);
    $cliCfT = $getCliT(['codice_fiscale','cf','cod_fiscale']);
    $cliTelT = $getCliT(['tel','telefono','telefono1','tel1']);
    $cliCellT = $getCliT(['cell','cellulare','mobile']);
    $cliEmailT = $getCliT(['email']);
    $cliSdiT = $getCliT(['sdi','codice_sdi','cod_sdi','codice_destinatario']);
    if (ob_get_length()) ob_clean();
    ?>
<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>Stampa tutti i documenti - <?= esc($clienteTutti) ?></title>
<style>
@page{size:A4 portrait;margin:14mm} *{box-sizing:border-box}body{margin:0;font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:13px}
.foglio{max-width:820px;margin:0 auto;padding:28px 30px}
.testata{display:flex;justify-content:space-between;gap:20px;border-bottom:3px solid #0f172a;padding-bottom:14px}
.logo{max-height:64px;max-width:200px}
.az-rag{font-size:22px;font-weight:800;color:#0f172a;margin:0}
.az-riga{color:#334155;font-size:12.5px;line-height:1.5;margin:2px 0}
.doc-titolo{margin:18px 0 12px;display:flex;justify-content:space-between;align-items:flex-end;gap:16px}
.doc-titolo h1{margin:0;font-size:24px;color:#0f172a}
.doc-titolo .num{font-size:14px;color:#475569}
.destinatario{border:1px solid #cbd5e1;border-radius:10px;padding:12px 14px;background:#f8fafc;margin-bottom:16px}
.destinatario small{color:#64748b;text-transform:uppercase;letter-spacing:.8px;font-size:11px}
.destinatario b{font-size:16px}
.destinatario div{line-height:1.5}
table{width:100%;border-collapse:collapse;font-size:13px}
th{text-align:left;padding:9px 8px;background:#0f172a;color:#fff;font-size:11px;text-transform:uppercase}
td{padding:9px 8px;border-bottom:1px solid #e2e8f0;vertical-align:top}
td.num, th.num{text-align:right}
.totali{margin-top:14px;display:flex;justify-content:flex-end}
.totali table{width:320px}
.totali td{border:0;padding:6px 8px}
.totali .grand td{border-top:2px solid #0f172a;font-size:16px;font-weight:800}
.doc-blocco{page-break-inside:avoid;margin-bottom:22px}
.doc-sub{margin:18px 0 8px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center}
.doc-sub b{font-size:15px}
.firme{display:flex;justify-content:space-between;margin-top:36px;color:#475569;font-size:12px}
.firme div{border-top:1px solid #94a3b8;padding-top:6px;width:260px;text-align:center}
.no-print{margin:16px auto;max-width:820px;display:flex;gap:10px;flex-wrap:wrap}
.btn{padding:10px 16px;border-radius:8px;font-weight:700;font-size:14px;border:0;cursor:pointer;text-decoration:none;display:inline-block}
.btn-p{background:#0f172a;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
@media print{ .no-print{display:none!important} body{margin:0} .foglio{max-width:none;padding:0} .doc-blocco{page-break-inside:avoid} }
@media(max-width:640px){ .foglio{padding:14px 10px} .testata{flex-direction:column;gap:10px} .doc-titolo{flex-direction:column;align-items:flex-start;gap:4px} .doc-titolo h1{font-size:20px} .totali table{width:100%} .firme{flex-direction:column;gap:18px} .firme div{width:100%} }
</style></head><body>
<div class="no-print">
  <button class="btn btn-p" onclick="window.print()">🖨 Stampa</button>
  <span style="align-self:center;color:#64748b;font-size:13px">Riepilogo di tutti i documenti del cliente. Forma: <?= $formaTutti === 'estesa' ? 'Estesa (con articoli)' : 'Ridotta (una riga per documento)' ?>.</span>
</div>
<div class="foglio">
  <div class="testata">
    <div>
      <?php if ($azLogoT && is_file(__DIR__ . '/' . $azLogoT)): ?><img class="logo" src="<?= esc($azLogoT) ?>" alt="Logo"><?php endif; ?>
      <p class="az-rag"><?= esc($azRagT) ?></p>
      <p class="az-riga"><?= esc(trim($azViaT . ' - ' . $azCittaT . ($azProvT ? ' (' . $azProvT . ')' : ''), ' -')) ?></p>
      <?php if ($azPivaT): ?><p class="az-riga">P.IVA <?= esc($azPivaT) ?><?= $azSdiT ? ' &nbsp;·&nbsp; Cod. SDI ' . esc($azSdiT) : '' ?></p><?php endif; ?>
      <p class="az-riga"><?= esc($azEmailT) ?><?= $azTelT ? ' &nbsp;·&nbsp; Tel ' . esc($azTelT) : '' ?><?= $azCellT ? ' &nbsp;·&nbsp; Cell ' . esc($azCellT) : '' ?></p>
    </div>
    <div style="text-align:right">
      <div style="font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.8px">Riepilogo documenti</div>
      <div style="font-size:20px;font-weight:800"><?= $formaTutti === 'estesa' ? 'Forma estesa' : 'Forma ridotta' ?></div>
      <div style="color:#475569">Data: <?= esc(date('d/m/Y')) ?></div>
    </div>
  </div>
  <div class="doc-titolo"><h1>Tutti i documenti</h1><span class="num"><?= count($docsTutti) ?> documenti</span></div>
  <div class="destinatario">
    <small>Spett.le - Intestatario</small><br>
    <b><?= esc($cliRagT) ?></b>
    <div><?= esc(trim($cliViaT . ' ' . $cliCapT . ' ' . $cliCittaT . ($cliProvT ? ' (' . $cliProvT . ')' : ''))) ?></div>
    <?php if ($cliPivaT): ?><div>P.IVA <?= esc($cliPivaT) ?></div><?php endif; ?>
    <?php if ($cliCfT): ?><div>Cod. Fiscale <?= esc($cliCfT) ?></div><?php endif; ?>
    <?php if ($cliSdiT): ?><div>Cod. SDI <?= esc($cliSdiT) ?></div><?php endif; ?>
    <?php if ($cliTelT || $cliCellT || $cliEmailT): ?><div><?= esc($cliTelT) ?><?= $cliCellT ? ' · Cell ' . esc($cliCellT) : '' ?><?= $cliEmailT ? ' · ' . esc($cliEmailT) : '' ?></div><?php endif; ?>
  </div>
  <?php if (!$docsTutti): ?><p>Nessun documento per questo cliente.</p><?php elseif ($formaTutti === 'ridotta'): ?>
  <table><tr><th style="width:28px">#</th><th>Documento</th><th>Data</th><th>Intervento</th><th class="num">N. righe</th><th class="num">Tot. senza IVA</th><th class="num">Tot. con IVA</th></tr>
  <?php foreach ($docsTutti as $i => $dt): ?><tr><td><?= $i+1 ?></td><td><b><?= esc($dt['documento']) ?></b></td><td><?= esc($dt['data'] ? date('d/m/Y', strtotime($dt['data'])) : '') ?></td><td><?= $dt['intervento'] !== '' ? 'Intervento #' . esc($dt['intervento']) : '-' ?></td><td class="num"><?= count($dt['righe']) ?></td><td class="num"><?= euro($dt['tot_no']) ?></td><td class="num"><?= euro($dt['tot_con']) ?></td></tr><?php endforeach; ?>
  </table>
  <?php else: ?>
  <?php foreach ($docsTutti as $dt): ?>
  <div class="doc-blocco">
    <div class="doc-sub"><div><b><?= esc($dt['documento']) ?></b> &nbsp; <span style="color:#475569"><?= esc($dt['data'] ? date('d/m/Y', strtotime($dt['data'])) : '') ?><?= $dt['intervento'] !== '' ? ' &nbsp;·&nbsp; Intervento #' . esc($dt['intervento']) : '' ?></span></div><div style="font-size:13px">Totale con IVA: <b><?= euro($dt['tot_con']) ?></b></div></div>
    <table><tr><th style="width:28px">#</th><th>Articolo</th><th>Descrizione</th><th>U.M.</th><th>IVA</th><th class="num">Prezzo</th><th class="num">Qt&agrave;</th><th class="num">Tot. senza IVA</th><th class="num">Tot. con IVA</th></tr>
    <?php foreach ($dt['righe'] as $j => $rr): ?><tr><td><?= $j+1 ?></td><td><b><?= esc($rr['articolo']) ?></b></td><td><?= esc($rr['descrizione']) ?></td><td><?= esc($rr['unita_misura']) ?></td><td><?= esc($rr['iva']) ?>%</td><td class="num"><?= euro($rr['prezzo']) ?></td><td class="num"><?= esc(number_format((float)$rr['qta'], 2, ',', '.')) ?></td><td class="num"><?= euro($rr['totale_noiva'] ?? 0) ?></td><td class="num"><?= euro($rr['totale_coniva'] ?? 0) ?></td></tr><?php endforeach; ?>
    </table>
    <div style="display:flex;justify-content:flex-end;margin-top:8px;font-size:13px"><span>Totale documento senza IVA: <b><?= euro($dt['tot_no']) ?></b> &nbsp;·&nbsp; con IVA: <b><?= euro($dt['tot_con']) ?></b></span></div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
  <div class="totali"><table>
    <tr><td>Totale senza IVA (tutti i documenti)</td><td class="num"><?= euro($totTuttiNo) ?></td></tr>
    <tr><td>IVA totale</td><td class="num"><?= euro($totTuttiIva) ?></td></tr>
    <tr class="grand"><td>Totale generale con IVA</td><td class="num"><?= euro($totTuttiCon) ?></td></tr>
  </table></div>
</div>
<script>if(window.location.search.indexOf('modal=1')===-1){ window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 300); }); }</script>
</body></html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Documento di consegna - Materiale</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:Segoe UI,system-ui,Arial,sans-serif;background:linear-gradient(180deg,#fffdf5 0%,#f8fafc 30%,#f0fdfa 70%,#fefce8 100%);background-attachment:fixed;color:#0f172a}
.topbar{background:#0f172a;color:#fff;padding:16px 24px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px}
.topbar b{font-size:18px}.topbar span{font-size:13px;color:#94a3b8}
.wrap{max-width:1180px;margin:24px auto;padding:0 16px 32px}
.alert{border-radius:12px;padding:14px 16px;font-size:14px;margin-bottom:16px}
.alert-ok{background:#dcfce7;border:1px solid #15803d;color:#166534}
.toast-wrap{position:fixed;right:20px;bottom:20px;z-index:2000;display:flex;flex-direction:column;gap:10px;max-width:380px;width:calc(100% - 40px);pointer-events:none}
.toast{pointer-events:auto;position:relative;background:#fff;border:1px solid #bbf7d0;border-left:5px solid #15803d;border-radius:12px;padding:14px 40px 14px 16px;box-shadow:0 16px 40px rgba(15,23,42,.22);font-size:14px;line-height:1.5;color:#0f172a;animation:toastIn .3s ease}
.toast b{color:#166534}
.toast-chiudi{position:absolute;top:8px;right:8px;background:#f1f5f9;border:0;width:28px;height:28px;border-radius:50%;cursor:pointer;font-size:14px;font-weight:700;color:#64748b;line-height:1}
.toast-chiudi:hover{background:#e2e8f0;color:#0f172a}
.toast.uscita{opacity:0;transform:translateY(10px);transition:opacity .3s,transform .3s}
@keyframes toastIn{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:translateY(0)}}
@media(max-width:640px){.toast-wrap{left:12px;right:12px;bottom:12px;max-width:none;width:auto}}
.alert-err{background:#fee2e2;border:1px solid #dc2626;color:#991b1b}
.alert-warn{background:#fef3c7;border:1px solid #f59e0b;color:#92400e}
.cards{display:grid;grid-template-columns:repeat(2,1fr);gap:12px;margin-bottom:16px}
@media(max-width:800px){.cards{grid-template-columns:1fr 1fr}}
.card{background:linear-gradient(135deg,#ffffff 0%,#eef2ff 55%,#fdf4ff 100%);border:1px solid #e0e7ff;border-radius:12px;padding:14px;box-shadow:0 1px 6px rgba(99,102,241,.08)}
.card small{color:#64748b;font-size:11px;text-transform:uppercase;letter-spacing:.8px}
.card b{font-size:20px}
.panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;margin-bottom:16px}
.panel-inserimento{background:linear-gradient(180deg,#fffdf5 0%,#fefce8 22%,#f0fdfa 58%,#f8fafc 100%);border:1px solid #e7e5d6;border-radius:12px;overflow:hidden;margin-bottom:16px;box-shadow:0 2px 10px rgba(0,0,0,.03)}
.barra-azioni{position:sticky;top:0;z-index:20}
.panel-head{padding:14px 16px;border-bottom:1px solid #ece9d8;background:linear-gradient(90deg,#fffdf5,#fefce8,#f0fdfa);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap}
.doc-head{display:grid;grid-template-columns:1.2fr .6fr .6fr;gap:12px;padding:16px}
@media(max-width:800px){.doc-head{grid-template-columns:1fr}}
label.f{display:block}label.f span{display:block;font-size:13px;font-weight:600;margin-bottom:5px;color:#334155}
label.f small{color:#64748b;font-size:12px;font-weight:400}
input,select{width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px;font-family:inherit;background:#fff}
input:focus,select:focus{outline:2px solid #0f172a}
input[readonly]{background:#f8fafc}
.btn{display:inline-block;padding:11px 18px;border-radius:8px;text-decoration:none;font-weight:700;font-size:14px;border:0;cursor:pointer}
.btn-p{background:#0f172a;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
.btn-add{background:#dcfce7;color:#166534;border:1px solid #bbf7d0}
.btn-del{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;padding:6px 10px;font-size:12px}
.btn-doc-del{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;padding:7px 12px;font-size:12px;border-radius:8px;text-decoration:none;font-weight:700}
.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:13.5px;min-width:920px}
th{text-align:left;padding:10px 8px;background:#f8fafc;color:#64748b;font-size:11px;text-transform:uppercase;white-space:nowrap}
td{padding:8px;vertical-align:top;border-top:1px solid #f1f5f9}
td input,td select{padding:8px 9px;font-size:13.5px}
td .tot{font-weight:700;white-space:nowrap;padding-top:11px}
.tot-bar{display:flex;justify-content:flex-end;gap:22px;padding:14px 16px;background:#f8fafc;border-top:1px solid #e2e8f0;flex-wrap:wrap}
.tot-bar div{text-align:right}.tot-bar small{display:block;color:#64748b;font-size:11px;text-transform:uppercase}.tot-bar b{font-size:18px}
.tot-bar .grand b{font-size:22px;color:#0f172a}
.doc-card{margin-bottom:16px}
.doc-card-head{padding:12px 16px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:center}
.doc-card-head b{font-size:15px}
.badge{display:inline-block;padding:5px 12px;border-radius:999px;font-size:12px;font-weight:700;background:linear-gradient(90deg,#c7d2fe,#fbcfe8,#a5f3fc);color:#312e81;border:1px solid #c7d2fe}
.muted{color:#64748b;font-size:13px}
.filters{display:flex;gap:8px;flex-wrap:wrap}
.filters input{width:210px}
.btn-archivio{background:#0f172a;color:#fff;border:0}
.modal-overlay{position:fixed;inset:0;background:rgba(15,23,42,.62);z-index:1000;display:none;align-items:flex-start;justify-content:center;padding:24px 12px;overflow-y:auto}
#modaleDettaglio{z-index:1100} #modaleStampa{z-index:1200} #modaleEmail{z-index:1300}
.modal-stampa-box{background:#fff;border-radius:14px;width:100%;max-width:900px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.3);margin:auto}
.modal-stampa-head{padding:14px 18px;background:linear-gradient(90deg,#eef2ff,#fdf4ff,#ecfeff);border-bottom:1px solid #e0e7ff;display:flex;justify-content:space-between;gap:12px;align-items:center}
#iframeStampa{width:100%;height:72vh;border:0;background:#fff}
@media print{ @page{size:A4 portrait;margin:14mm} }
.modal-overlay.aperta{display:flex}
.modal-box{background:#fff;border-radius:14px;width:100%;max-width:1080px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.3);margin:auto}
.modal-head{padding:16px 18px;background:#0f172a;color:#fff;display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap}
.modal-head h2{margin:0;font-size:18px}.modal-head p{margin:4px 0 0;color:#94a3b8;font-size:13px}
.modal-x{background:rgba(255,255,255,.15);color:#fff;border:0;border-radius:8px;padding:8px 12px;cursor:pointer;font-size:16px;font-weight:700}
.modal-toolbar{display:flex;gap:8px;padding:12px 16px;background:#f8fafc;border-bottom:1px solid #e2e8f0;flex-wrap:wrap;align-items:center}
.modal-toolbar input{flex:1;min-width:200px}
.modal-body{max-height:62vh;overflow-y:auto;padding:12px 16px 16px}
.cliente-gruppo{border:1px solid #e2e8f0;border-radius:12px;margin-bottom:12px;overflow:hidden}
.cliente-head{width:100%;text-align:left;background:#eef2ff;border:0;padding:12px 14px;display:flex;gap:10px;align-items:center;cursor:pointer;font-size:14px}
.cliente-head:hover{background:#e0e7ff}
.cliente-head .chev{transition:transform .2s;display:inline-block}
.cliente-gruppo.chiuso .cliente-head .chev{transform:rotate(-90deg)}
.cliente-gruppo.chiuso .cliente-docs{display:none}
.cliente-docs{padding:10px}
.modal-doc{border:1px solid #e2e8f0;border-radius:10px;margin-bottom:8px;overflow:hidden}
.modal-doc.selezionato{border-color:#0f172a;box-shadow:0 0 0 2px #0f172a}
.modal-doc-head{display:flex;justify-content:space-between;gap:10px;padding:10px 12px;cursor:pointer;align-items:center;flex-wrap:wrap;background:#fff}
.modal-doc-head:hover{background:#f8fafc}
.modal-doc-detail{display:none;border-top:1px solid #e2e8f0;padding:10px 12px;background:#fcfdff}
.modal-doc.aperto .modal-doc-detail{display:block}
.modal-doc-detail table{min-width:0;font-size:13px}
.btn-mini{padding:7px 12px;border-radius:8px;font-size:12px;font-weight:700;border:1px solid #cbd5e1;background:#fff;color:#0f172a;cursor:pointer;text-decoration:none;display:inline-block}
.btn-mini-p{background:#0f172a;color:#fff;border-color:#0f172a}
.btn-mini-del{background:#fee2e2;color:#b91c1c;border-color:#fecaca}
.modal-foot{padding:12px 16px;border-top:1px solid #e2e8f0;display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;background:#f8fafc}

/* ===== RESPONSIVE - cellulari e tablet, portrait e landscape ===== */
html{-webkit-text-size-adjust:100%}
img{max-width:100%;height:auto}
.table-wrap{-webkit-overflow-scrolling:touch}
input,select,textarea{font-size:16px}
@media(max-width:1024px){
  .wrap{max-width:100%;margin:16px auto;padding:0 12px 24px}
  .topbar{padding:14px 16px}
  .cards{grid-template-columns:1fr 1fr}
  .doc-head{grid-template-columns:1fr 1fr}
  .modal-box{max-width:96vw}
  .modal-stampa-box{max-width:96vw}
  table{min-width:760px}
  .tot-bar{gap:16px}
}
@media(max-width:820px){
  .topbar{flex-direction:column;align-items:flex-start;padding:12px 14px}
  .topbar b{font-size:16px}
  .topbar span{font-size:12px}
  .wrap{margin:12px auto;padding:0 10px 20px}
  .cards{grid-template-columns:1fr 1fr;gap:10px}
  .card{padding:12px}
  .card b{font-size:18px}
  .doc-head{grid-template-columns:1fr;gap:10px;padding:12px}
  .panel-head{padding:12px}
  .barra-azioni{position:static;top:auto}
  .tot-bar{justify-content:flex-start;gap:14px;padding:12px}
  .tot-bar div{text-align:left}
  .tot-bar .grand{width:100%}
  .modal-overlay{padding:12px 8px}
  .modal-body{max-height:64vh;padding:10px 12px 12px}
  .modal-toolbar{flex-direction:column;align-items:stretch}
  .modal-toolbar input{width:100%;min-width:0}
  .modal-doc-head{flex-direction:column;align-items:flex-start}
  .filters input{width:100%}
  #iframeStampa{height:64vh}
}
@media(max-width:640px){
  body{font-size:15px}
  .wrap{padding:0 8px 16px}
  .cards{grid-template-columns:1fr}
  .card b{font-size:19px}
  .panel,.panel-inserimento{border-radius:10px}
  .panel-head h2{font-size:15px}
  .badge{font-size:11px;padding:4px 10px}
  .barra-azioni{flex-direction:column;align-items:stretch;padding:10px;gap:8px}
  .barra-azioni .btn,.barra-azioni a.btn{width:100%;text-align:center;padding:12px 14px}
  .barra-azioni .muted{display:none}
  .btn{padding:11px 14px;font-size:15px}
  .btn-mini{padding:9px 12px;font-size:13px}
  /* Tabella righe -> card */
  .table-wrap{overflow-x:visible}
  #tabellaRighe{min-width:0;width:100%;display:block}
  #tabellaRighe thead{display:none}
  #tabellaRighe tbody{display:block}
  #tabellaRighe tr.riga{display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:12px;border:1px solid #e7e5d6;border-radius:10px;margin-bottom:10px;background:#fff}
  #tabellaRighe tr.riga td{display:block;padding:0;border:0}
  #tabellaRighe tr.riga td::before{content:attr(data-label);display:block;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px}
  #tabellaRighe tr.riga td:first-child{display:none}
  #tabellaRighe tr.riga td:nth-child(2){grid-column:1 / -1}
  #tabellaRighe tr.riga td:nth-child(3){grid-column:1 / -1}
  #tabellaRighe tr.riga td.tot{padding:8px 10px;background:#f8fafc;border-radius:8px;text-align:left}
  #tabellaRighe tr.riga td:last-child{grid-column:1 / -1;text-align:right}
  #tabellaRighe tr.riga td input,#tabellaRighe tr.riga td select{font-size:16px;padding:10px}
  .tot-bar{flex-direction:column;gap:8px;padding:12px}
  .tot-bar div{text-align:left;display:flex;justify-content:space-between;align-items:center;gap:10px}
  .tot-bar small{font-size:12px}
  .tot-bar b{font-size:17px}
  .tot-bar .grand b{font-size:20px}
  #boxDocCliente{padding:12px 10px}
  #listaDocCliente>div{flex-direction:column;align-items:flex-start!important}
  #listaDocCliente>div>div{width:100%;flex-wrap:wrap}
  .modal-overlay{padding:0}
  .modal-box,.modal-stampa-box{border-radius:0;max-width:100vw;min-height:100dvh}
  .modal-head{padding:12px}
  .modal-head h2{font-size:16px}
  .modal-body{max-height:none;padding:12px}
  .modal-foot{flex-direction:column;align-items:stretch}
  .modal-foot .btn,.modal-foot a.btn{width:100%;text-align:center}
  .modal-doc-head{padding:10px}
  .cliente-head{flex-wrap:wrap;font-size:13px}
  #iframeStampa{height:62vh}
  .doc-titolo{flex-direction:column;align-items:flex-start;gap:6px}
  .foglio{padding:16px 12px}
  .testata{flex-direction:column;gap:12px}
  .totali table{width:100%}
  .firme{flex-direction:column;gap:16px}
  .firme div{width:100%}
}
/* Landscape: telefoni e tablet in orizzontale */
@media(max-width:900px) and (orientation:landscape){
  .wrap{padding:0 12px 16px}
  .cards{grid-template-columns:1fr 1fr}
  .doc-head{grid-template-columns:1fr 1fr}
  .barra-azioni{flex-direction:row;flex-wrap:wrap;position:static}
  .barra-azioni .btn,.barra-azioni a.btn{width:auto;flex:1 1 30%}
  .modal-overlay{padding:8px}
  .modal-box,.modal-stampa-box{min-height:auto;max-height:94vh;border-radius:12px}
  .modal-body{max-height:58vh}
  #iframeStampa{height:58vh}
  .topbar{flex-direction:row;padding:10px 14px}
  #tabellaRighe{min-width:680px;display:table}
  #tabellaRighe thead{display:table-header-group}
  #tabellaRighe tbody{display:table-row-group}
  #tabellaRighe tr.riga{display:table-row;padding:0;border:0;margin:0;background:transparent}
  #tabellaRighe tr.riga td{display:table-cell;padding:8px;border-top:1px solid #f1f5f9}
  #tabellaRighe tr.riga td::before{display:none}
  #tabellaRighe tr.riga td:first-child{display:table-cell}
  .tot-bar{flex-direction:row;flex-wrap:wrap}
  .tot-bar div{display:block;text-align:right}
}
@media(max-width:640px) and (orientation:landscape){
  .cards{grid-template-columns:1fr 1fr}
  .modal-body{max-height:52vh}
  #iframeStampa{height:52vh}
  .barra-azioni{flex-direction:row}
}
/* Tablet portrait */
@media(min-width:641px) and (max-width:1024px) and (orientation:portrait){
  .cards{grid-template-columns:1fr 1fr}
  .doc-head{grid-template-columns:1fr 1fr}
  .modal-body{max-height:66vh}
}

</style>
</head><body>
<div class="topbar"><b>Documento di consegna - Materiale</b></div>
<div class="wrap">

<?php if (isset($_GET['ok'])): ?><div class="alert alert-ok">Documento <b><?= esc($docAppenaSalvato) ?></b> salvato. Campi puliti, resti sullo stesso cliente <b><?= esc($clienteSel) ?></b> - puoi inserire subito il prossimo documento.</div><?php endif; ?>
<?php if (isset($_GET['del_doc'])): ?><div class="alert alert-ok">Documento eliminato.</div><?php endif; ?>
<?php if (isset($_GET['del'])): ?><div class="alert alert-ok">Riga eliminata.</div><?php endif; ?>
<?php if (isset($_GET['mod']) || (isset($_GET['email']) && $_GET['email'] === 'ok')): ?><div class="toast-wrap" id="toastWrap"><?php if (isset($_GET['mod'])): ?><div class="toast" role="status">Documento <b><?= esc($docAppenaSalvato) ?></b> modificato.<button type="button" class="toast-chiudi" onclick="chiudiToast(this)" title="Chiudi">✕</button></div><?php endif; ?><?php if (isset($_GET['email']) && $_GET['email'] === 'ok'): ?><div class="toast" role="status">✉️ Email inviata a <b><?= esc($_GET['email_to'] ?? '') ?></b> per il documento <b><?= esc($docAppenaSalvato) ?></b>.<button type="button" class="toast-chiudi" onclick="chiudiToast(this)" title="Chiudi">✕</button></div><?php endif; ?></div><?php endif; ?>
<?php if (isset($_GET['email']) && $_GET['email'] === 'noemail'): ?><div class="alert alert-warn">⚠️ Documento salvato, ma il cliente <b><?= esc($clienteSel) ?></b> non ha un indirizzo email valido in tabella clienti: email non inviata.</div><?php endif; ?>
<?php if (isset($_GET['email']) && $_GET['email'] === 'err'): ?><div class="alert alert-err">⚠️ Documento salvato, ma email non inviata a <b><?= esc($_GET['email_to'] ?? '') ?></b>: <?= esc($_GET['email_err'] ?? 'errore SMTP') ?></div><?php endif; ?>
<?php if ($modificaDocumento !== ''): ?><div class="alert alert-warn">Stai modificando il documento <b><?= esc($modificaDocumento) ?></b>. Modifica cliente, data o righe e premi <b>Salva modifiche</b>. Il numero documento resta lo stesso.</div><?php endif; ?>

<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px">
  <button type="button" class="btn btn-archivio" onclick="apriModale()">📂 Tutti i documenti &nbsp;·&nbsp; <?= $conteggioDoc ?> documenti</button>
  <span class="muted" style="align-self:center">Si apre l'archivio: raggruppato per cliente, espandi / collassa per cliente, seleziona un documento per modificarlo o cancellarlo.</span>
</div>
<?php if ($errore): ?><div class="alert alert-err"><?= esc($errore) ?></div><?php endif; ?>
<?php if (empty($clienti)): ?><div class="alert alert-warn">Tabella <b>clienti</b> vuota o non trovata: il controllo cliente &egrave; disattivato finch&eacute; non ci sono clienti.</div><?php endif; ?>
<?php if (empty($articoli)): ?><div class="alert alert-warn">Tabella <b>articoli</b> vuota o non trovata: descrizione / unita / IVA / prezzo vanno inseriti a mano.</div><?php endif; ?>

<div class="cards">
  <div class="card"><small>Totale documento (anteprima)</small><br><b id="card_tot_con"><?= euro($totFormCon) ?></b><div class="muted" id="card_tot_no">Senza IVA: <?= euro($totFormNo) ?> &bull; IVA: <?= euro($totFormCon - $totFormNo) ?></div></div>
  <div class="card"><small>Righe nel documento</small><br><b id="card_righe"><?= count($righeForm) ?></b><div class="muted">Aggiungi righe con + Aggiungi riga</div></div>

</div>

<form method="post" action="materiale.php" id="formDoc">
<input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
<input type="hidden" name="azione" id="azioneInput" value="salva_documento">
<input type="hidden" name="documento_modifica" value="<?= esc($modificaDocumento) ?>">
<input type="hidden" name="intervento" id="intervento" value="<?= esc($interventoSel) ?>">
<input type="hidden" name="iframe" value="<?= $inIframe ? '1' : '' ?>">
<?php if ($interventoSel !== ''): ?>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:10px 14px;margin:0 0 12px;background:linear-gradient(90deg,#ecfeff,#e0f7ff);border:1px solid #7dd3fc;border-radius:10px;font-size:13px">
    <span style="font-weight:800;color:#0c4a6e">🔧 Collegato a intervento #<?= esc($interventoSel) ?></span>
    <a href="materiale.php?cliente=<?= urlencode($clienteSel) ?>&data=<?= urlencode($dataDoc) ?><?= $inIframe ? "&iframe=1&from=dashboard" : "" ?>" style="margin-left:auto;background:#fff;color:#0c4a6e;border:1px solid #7dd3fc;text-decoration:none;padding:7px 12px;border-radius:8px;font-weight:700;font-size:12px" title="Scollega da questo intervento, resta sullo stesso cliente">✕ Scollega intervento</a>
  </div>
<?php endif; ?>
  <!-- 1. Blocco Nuovo documento -->
<div class="panel panel-inserimento">
  <div class="panel-head"><h2 style="margin:0;font-size:16px"><?= $modificaDocumento !== '' ? 'Modifica documento' : 'Nuovo documento' ?></h2><span class="badge" id="badge_doc"><?= esc($numeroDocAnteprima) ?></span></div>
  <div class="doc-head">
    <label class="f"><span>Cliente * <small>- scelto una volta sola, vale per tutte le righe</small></span>
      <select name="cliente" id="cliente" required>
        <option value="">-- Seleziona cliente --</option>
        <?php foreach ($clienti as $c): ?><option value="<?= esc($c) ?>" <?= $c === $clienteSel ? 'selected' : '' ?>><?= esc($c) ?></option><?php endforeach; ?>
      </select>
      <?php if (empty($clienti)): ?><input type="text" name="cliente_testo" placeholder="Scrivi cliente (tabella clienti vuota)" style="margin-top:8px" value="<?= esc($clienteSel) ?>"><?php endif; ?>
    </label>
    <label class="f"><span>Data documento</span><input type="date" name="data_documento" id="data_documento" value="<?= esc($dataDoc) ?>"></label>
    <label class="f"><span>Numero documento</span><input type="text" value="<?= esc($numeroDocAnteprima) ?>" readonly><small style="color:#64748b">Assegnato al salvataggio, in sequenza per data</small></label>
  </div>



  <div class="table-wrap">
  <table id="tabellaRighe">
    <thead><tr><th style="width:36px">#</th><th style="width:180px">Articolo *</th><th>Descrizione</th><th style="width:80px">U.M.</th><th style="width:70px">IVA %</th><th style="width:110px">Prezzo &euro;</th><th style="width:90px">Qt&agrave;</th><th style="width:110px;text-align:right">Tot. senza IVA</th><th style="width:110px;text-align:right">Tot. con IVA</th><th style="width:44px"></th></tr></thead>
    <tbody id="corpoRighe">
    <?php foreach ($righeForm as $idx => $rf): ?>
    <tr class="riga">
      <td class="num"><?= $idx+1 ?></td>
      <td><select name="articolo[]" class="articolo" required>
        <option value="">-- Articolo --</option>
        <?php foreach ($articoli as $a): ?><option value="<?= esc($a['codice']) ?>" <?= (string)$a['codice'] === (string)$rf['articolo'] ? 'selected' : '' ?>><?= esc($a['codice']) ?> - <?= esc($a['descrizione']) ?></option><?php endforeach; ?>
      </select></td>
      <td><input type="text" name="descrizione[]" class="descrizione" maxlength="80" value="<?= esc($rf['descrizione']) ?>" placeholder="Descrizione (da articoli, modificabile)"></td>
      <td><input type="text" name="unita_misura[]" class="unita" maxlength="3" value="<?= esc($rf['unita_misura']) ?>" placeholder="PZ"></td>
      <td><input type="number" name="iva[]" class="iva" min="0" max="99" step="1" value="<?= esc($rf['iva']) ?>" placeholder="22"></td>
      <td><input type="text" name="prezzo[]" class="prezzo" inputmode="decimal" value="<?= esc($rf['prezzo']) ?>" placeholder="0,00"></td>
      <td><input type="text" name="qta[]" class="qta" inputmode="decimal" value="<?= esc($rf['qta']) ?>" placeholder="1"></td>
      <td class="tot tot_no">0,00 &euro;</td>
      <td class="tot tot_con">0,00 &euro;</td>
      <td><button type="button" class="btn-del" onclick="rimuoviRiga(this)" title="Elimina riga">✕</button></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <div style="display:flex;gap:10px;padding:14px 16px;flex-wrap:wrap">
    <button type="button" class="btn btn-add" onclick="aggiungiRiga()">+ Aggiungi riga</button>
    <button type="button" class="btn btn-s" onclick="svuotaRighe()">Svuota righe</button>
  </div>

  <div class="tot-bar" style="background:linear-gradient(90deg,#fffdf5,#fefce8,#f0fdfa);border-top:1px solid #e7e5d6">
    <div><small>Righe</small><b id="tot_righe"><?= count($righeForm) ?></b></div>
    <div><small>Totale senza IVA</small><b id="tot_no"><?= euro($totFormNo) ?></b></div>
    <div><small>IVA totale</small><b id="tot_iva"><?= euro($totFormCon - $totFormNo) ?></b></div>
    <div class="grand"><small>Totale documento con IVA</small><b id="tot_con"><?= euro($totFormCon) ?></b></div>
  </div>

</div>

  <!-- Pulsanti salva - dopo il blocco Nuovo documento -->
  <div class="barra-azioni" style="display:flex;gap:10px;padding:14px 16px;flex-wrap:wrap;align-items:center;background:linear-gradient(90deg,#ffffff,#fefce8,#f0fdfa);border:1px solid #e2e8f0;border-radius:12px;margin-bottom:12px;box-shadow:0 1px 6px rgba(0,0,0,.04)">
    <button type="submit" class="btn btn-p" onclick="document.getElementById('azioneInput').value='salva_documento'"><?= $modificaDocumento !== '' ? '💾 Salva modifiche' : '💾 Salva documento' ?></button>
    <button type="submit" class="btn btn-p" style="background:#166534" onclick="document.getElementById('azioneInput').value='salva_e_stampa'">🖨 Salva&amp;Stampa</button>
    <button type="button" class="btn btn-p" style="background:#0ea5e9" onclick="apriModaleEmail()">✉️ Salva &amp; Invia email</button>
    <a class="btn btn-s" id="btnAnnulla" href="materiale.php?cliente=<?= urlencode($clienteSel) ?>&data=<?= urlencode($dataDoc) ?><?= $interventoSel !== "" ? "&intervento=" . urlencode($interventoSel) : "" ?><?= $inIframe ? "&iframe=1&from=dashboard" : "" ?>" onclick="return annullaMantieniCliente(event)">Annulla / Nuovo</a>
    <span class="muted" style="margin-left:6px">Salva il documento qui sopra, oppure salva e stampa subito.</span>
  </div>

  <!-- Blocco documenti del cliente selezionato - dopo i pulsanti (renderizzato anche da PHP, così si vede subito) -->
  <?php $gruppoBox = ($clienteSel !== '' && isset($documentiPerCliente[$clienteSel])) ? $documentiPerCliente[$clienteSel] : null; ?>
  <div id="boxDocCliente" style="display:<?= $clienteSel !== '' ? 'block' : 'none' ?>;padding:14px 16px;background:linear-gradient(135deg,#fffdf5 0%,#fefce8 40%,#f0fdfa 100%);border:1px solid #e7e5d6;border-radius:12px;margin-bottom:12px;box-shadow:0 1px 6px rgba(0,0,0,.03)">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap">
      <b style="font-size:14px;color:#312e81">📄 Documenti emessi per <span id="nomeClienteBox"><?= esc($clienteSel) ?></span></b>
      <span class="muted" id="contaDocCliente"><?php if ($gruppoBox): ?><?= count($gruppoBox['docs']) ?> documenti - Totale con IVA: <?= euro($gruppoBox['tot_con']) ?><?php elseif ($clienteSel !== ''): ?>Nessun documento ancora per questo cliente<?php endif; ?></span>
    </div>
    <div id="listaDocCliente" style="margin-top:10px;display:grid;gap:8px"><?php if ($clienteSel !== '' && !$gruppoBox): ?><div class="muted">Nessun documento emesso per questo cliente. Compila le righe qui sopra e salva il primo documento.</div><?php elseif ($gruppoBox): ?><?php foreach ($gruppoBox['docs'] as $docBox): ?><div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;background:#fff;cursor:pointer" onclick="apriDettaglioDoc('<?= esc($docBox['documento']) ?>')"><div><b><?= esc($docBox['documento']) ?></b> &nbsp; <span class="muted"><?= esc(date('d/m/Y', strtotime($docBox['data']))) ?> - <?= count($docBox['righe']) ?> righe</span><?php if (!empty($docBox['intervento'])): ?> &nbsp; <span style="background:#ecfeff;border:1px solid #7dd3fc;color:#0c4a6e;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700">🔧 Intervento #<?= esc($docBox['intervento']) ?></span><?php endif; ?></div><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap" onclick="event.stopPropagation()"><span class="muted">Senza IVA <b style="color:#0f172a"><?= euro($docBox['tot_no']) ?></b> &nbsp; Con IVA <b style="color:#0f172a"><?= euro($docBox['tot_con']) ?></b></span><a class="btn-mini btn-mini-p" href="materiale.php?modifica_doc=<?= urlencode($docBox['documento']) ?><?= $inIframe ? '&iframe=1&from=dashboard' : '' ?>#formDoc">✏️ Modifica</a><button type="button" class="btn-mini" onclick="apriModaleStampa('<?= esc($docBox['documento']) ?>')">🖨 Stampa</button><a class="btn-mini btn-mini-del" href="materiale.php?elimina_doc=<?= urlencode($docBox['documento']) ?>&csrf=<?= esc($_SESSION['csrf_token']) ?>" onclick="return confirm('Eliminare tutto il documento <?= esc($docBox['documento']) ?>?')">🗑 Elimina</a></div></div><?php endforeach; ?><?php endif; ?></div>
    <div id="boxStampaTutti" style="display:<?= ($gruppoBox && count($gruppoBox['docs']) > 0) ? 'flex' : 'none' ?>;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center">
      <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="apriModaleStampaTutti('ridotta')">🖨 Stampa tutti - Ridotta</button>
      <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="apriModaleStampaTutti('estesa')">🖨 Stampa tutti - Estesa</button>
      <span class="muted" style="align-self:center">Ridotta: una riga per documento. Estesa: per ogni documento, elenco articoli.</span>
    </div>
    <div class="muted" style="margin-top:8px">Clicca sulla riga del documento per vedere il suo contenuto in modale. Da lì puoi modificarlo, stamparlo o eliminarlo.</div>
  </div>
</form>

</div>

<!-- MODALE ARCHIVIO DOCUMENTI -->
<div id="modaleDoc" class="modal-overlay" onclick="if(event.target===this) chiudiModale()">
  <div class="modal-box">
    <div class="modal-head">
      <div><h2>📂 Tutti i documenti</h2><p>Raggruppati per cliente. Espandi il cliente, clicca sulla riga di un documento per vederne il contenuto in modale.</p></div>
      <button type="button" class="modal-x" onclick="chiudiModale()">✕</button>
    </div>
    <div class="modal-toolbar">
      <input type="text" id="cercaModale" placeholder="Cerca cliente, numero documento o articolo..." oninput="filtraModale()">
      <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="espandiTutto()">Espandi tutto</button>
      <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="comprimiTutto()">Comprimi tutto</button>
      <span class="muted" id="contaModale"><?= $conteggioDoc ?> documenti</span>
    </div>
    <div class="modal-body">
      <?php if (!$documentiPerCliente): ?><p class="muted">Nessun documento.</p><?php endif; ?>
      <?php foreach ($documentiPerCliente as $cl => $g): ?>
      <div class="cliente-gruppo" data-cliente="<?= esc(mb_strtolower($cl)) ?>">
        <button type="button" class="cliente-head" onclick="toggleCliente(this)">
          <span class="chev">▼</span>
          <b style="flex:1"><?= esc($cl) ?></b>
          <span class="muted"><?= $g['n'] ?> documenti &nbsp;·&nbsp; Senza IVA: <?= euro($g['tot_no']) ?> &nbsp;·&nbsp; Con IVA: <b style="color:#0f172a"><?= euro($g['tot_con']) ?></b></span>
        </button>
        <div class="cliente-docs">
          <?php foreach ($g['docs'] as $doc): ?>
          <div class="modal-doc" data-testo="<?= esc(mb_strtolower($doc['documento'] . ' ' . $doc['cliente'] . ' ' . implode(' ', array_column($doc['righe'], 'articolo')))) ?>">
            <div class="modal-doc-head" onclick="apriDettaglioDoc('<?= esc($doc['documento']) ?>')">
              <div><b><?= esc($doc['documento']) ?></b> &nbsp; <span class="muted"><?= esc(date('d/m/Y', strtotime($doc['data']))) ?> &bull; <?= count($doc['righe']) ?> righe</span><?php if (!empty($doc['intervento'])): ?> &nbsp; <span style="background:#ecfeff;border:1px solid #7dd3fc;color:#0c4a6e;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700">🔧 Intervento #<?= esc($doc['intervento']) ?></span><?php endif; ?></div>
              <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <span class="muted">Senza IVA <b style="color:#0f172a"><?= euro($doc['tot_no']) ?></b> &nbsp; Con IVA <b style="color:#0f172a"><?= euro($doc['tot_con']) ?></b></span>
                <?php if ($doc['documento'] !== 'Riga singola'): ?>
                <a class="btn-mini btn-mini-p" href="materiale.php?modifica_doc=<?= urlencode($doc['documento']) ?><?= $inIframe ? "&iframe=1&from=dashboard" : "" ?>#formDoc" onclick="event.stopPropagation()">✏️ Modifica</a>
                <button type="button" class="btn-mini" onclick="event.stopPropagation();apriModaleStampa('<?= esc($doc['documento']) ?>')">🖨 Stampa</button>
                <a class="btn-mini btn-mini-del" href="materiale.php?elimina_doc=<?= urlencode($doc['documento']) ?>&csrf=<?= esc($_SESSION['csrf_token']) ?>" onclick="event.stopPropagation();return confirm('Eliminare tutto il documento <?= esc($doc['documento']) ?>?')">🗑 Elimina</a>
                <?php endif; ?>
              </div>
            </div>
            <div class="modal-doc-detail">
              <table><tr><th>Articolo</th><th>Descrizione</th><th>U.M.</th><th>IVA</th><th style="text-align:right">Prezzo</th><th style="text-align:right">Qt&agrave;</th><th style="text-align:right">Tot. senza IVA</th><th style="text-align:right">Tot. con IVA</th></tr>
              <?php foreach ($doc['righe'] as $r): ?>
              <tr><td><b><?= esc($r['articolo']) ?></b></td><td><?= esc($r['descrizione']) ?></td><td><?= esc($r['unita_misura']) ?></td><td><?= esc($r['iva']) ?>%</td><td style="text-align:right"><?= euro($r['prezzo']) ?></td><td style="text-align:right"><?= number_format((float)$r['qta'], 2, ',', '.') ?></td><td style="text-align:right"><b><?= euro($r['totale_noiva']) ?></b></td><td style="text-align:right"><b><?= euro($r['totale_coniva']) ?></b></td></tr>
              <?php endforeach; ?>
              </table>
              <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap;align-items:center">
                <?php if ($doc['documento'] !== 'Riga singola'): ?>
                <a class="btn btn-p" style="padding:9px 14px" href="materiale.php?modifica_doc=<?= urlencode($doc['documento']) ?><?= $inIframe ? "&iframe=1&from=dashboard" : "" ?>#formDoc">✏️ Modifica questo documento</a>
                <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="apriModaleStampa('<?= esc($doc['documento']) ?>')">🖨 Stampa questo documento</button>
                <a class="btn btn-s" style="padding:9px 14px;color:#b91c1c;border-color:#fecaca" href="materiale.php?elimina_doc=<?= urlencode($doc['documento']) ?>&csrf=<?= esc($_SESSION['csrf_token']) ?>" onclick="return confirm('Eliminare tutto il documento <?= esc($doc['documento']) ?>?')">🗑 Elimina questo documento</a>
                <?php else: ?>
                <span class="muted">Riga singola vecchia (senza numero documento): eliminabile solo dalla lista sotto con ✕.</span>
                <?php endif; ?>
                <span class="muted">Totale documento: <b style="color:#0f172a"><?= euro($doc['tot_con']) ?></b> con IVA</span>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="modal-foot">
      <span class="muted" id="selezionatoInfo">Nessun documento selezionato. Clicca sulla riga di un documento per vedere il suo contenuto in modale.</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a id="btnModificaSelezionato" class="btn btn-p" style="padding:9px 14px;display:none" href="#">✏️ Modifica selezionato</a>
        <a id="btnEliminaSelezionato" class="btn btn-s" style="padding:9px 14px;color:#b91c1c;border-color:#fecaca;display:none" href="#">🗑 Elimina selezionato</a>
      </div>
    </div>
  </div>
</div>

<!-- MODALE STAMPA - portrait, senza cambiare pagina -->
<div id="modaleStampa" class="modal-overlay" onclick="if(event.target===this) chiudiModaleStampa()">
  <div class="modal-stampa-box">
    <div class="modal-stampa-head">
      <div><b style="font-size:16px">🖨 Anteprima di stampa</b><div class="muted" id="titoloStampa">Documento</div></div>
      <button type="button" class="modal-x" style="background:#0f172a;color:#fff;border:0;border-radius:8px;padding:8px 12px;cursor:pointer" onclick="chiudiModaleStampa()">✕</button>
    </div>
    <iframe id="iframeStampa" src=""></iframe>
    <div class="modal-foot" style="display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;padding:12px 16px;background:linear-gradient(90deg,#eef2ff,#fdf4ff,#ecfeff);border-top:1px solid #e0e7ff">
      <span class="muted">Formato A4 verticale (portrait). Usa Stampa per aprire la finestra di stampa.</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn btn-p" style="padding:9px 14px" onclick="stampaDaModale()">🖨 Stampa</button>
      </div>
    </div>
  </div>
</div>

<!-- MODALE DETTAGLIO DOCUMENTO - si apre cliccando sulla riga -->
<div id="modaleDettaglio" class="modal-overlay" onclick="if(event.target===this) chiudiDettaglioDoc()">
  <div class="modal-box" style="max-width:880px">
    <div class="modal-head" style="background:linear-gradient(90deg,#fffdf5,#fefce8,#f0fdfa)">
      <div><h2 style="margin:0">📄 <span id="titoloDettaglio">Documento</span></h2><p class="muted" style="margin:4px 0 0" id="sottoTitoloDettaglio"></p></div>
      <button type="button" class="modal-x" onclick="chiudiDettaglioDoc()">✕</button>
    </div>
    <div class="modal-body" id="contenutoDettaglio" style="background:linear-gradient(180deg,#fffdf5 0%,#f8fafc 60%,#f0fdfa 100%)"></div>
    <div class="modal-foot" style="background:linear-gradient(90deg,#fffdf5,#fefce8,#f0fdfa)">
      <span class="muted" id="totaleDettaglio"></span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="chiudiDettaglioDoc()">Chiudi</button>
      </div>
    </div>
  </div>
</div>

<!-- MODALE ANTEPRIMA EMAIL - mostra la mail da inviare e chiede conferma -->
<div id="modaleEmail" class="modal-overlay" onclick="if(event.target===this) chiudiModaleEmail()">
  <div class="modal-box" style="max-width:880px">
    <div class="modal-head" style="background:#0f172a">
      <div><h2 style="color:#fff">✉️ Anteprima email</h2><p style="color:#94a3b8">Controlla la mail prima di salvare e inviare. Il documento non &egrave; ancora stato salvato.</p></div>
      <button type="button" class="modal-x" onclick="chiudiModaleEmail()">✕</button>
    </div>
    <div class="modal-body" style="background:#fff">
      <div style="display:grid;gap:8px;font-size:14px">
        <div><b>Da:</b> <span id="emailAnteprimaDa"></span></div>
        <div><b>A:</b> <span id="emailAnteprimaA"></span></div>
        <div><b>Oggetto:</b> <span id="emailAnteprimaOggetto" style="font-weight:700"></span></div>
        <div id="emailAnteprimaAvviso" style="display:none;background:#fef3c7;border:1px solid #fde68a;color:#92400e;padding:10px 12px;border-radius:10px;font-size:13px"></div>
      </div>
      <div style="margin-top:14px;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden">
        <div style="background:#f8fafc;padding:10px 14px;border-bottom:1px solid #e2e8f0;font-size:12px;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.5px">Corpo della mail</div>
        <div id="emailAnteprimaCorpo" style="padding:14px"></div>
      </div>
    </div>
    <div class="modal-foot">
      <span class="muted">Premi Conferma per salvare il documento e inviare la mail.</span>
      <div style="display:flex;gap:8px;flex-wrap:wrap">
        <button type="button" class="btn btn-s" style="padding:9px 14px" onclick="chiudiModaleEmail()">Annulla</button>
        <button type="button" class="btn btn-p" style="padding:9px 16px;background:#0ea5e9" onclick="confermaInvioEmail()">✅ Conferma e invia</button>
      </div>
    </div>
  </div>
</div>

<script>
var ARTICOLI = <?= json_encode($articoliByCodice, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
var CLIENTI_EMAIL = <?= json_encode($clientiEmailMap, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0)) ?: '{}' ?>;
var AZIENDA_MAIL = <?= json_encode(['ragione_sociale' => ($aziendaPerEmail['ragione_sociale'] ?? 'Azienda'), 'email' => ($aziendaPerEmail['email'] ?? ''), 'from' => ($aziendaPerEmail['smtp_from'] ?? $aziendaPerEmail['email'] ?? ''), 'from_name' => ($aziendaPerEmail['smtp_from_name'] ?? $aziendaPerEmail['ragione_sociale'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '{"ragione_sociale":"Azienda"}' ?>;
var emailConfermata = false;
var DOC_PER_CLIENTE = <?= json_encode($documentiPerCliente, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
var CSRF_TOKEN = <?= json_encode($_SESSION['csrf_token'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '""' ?>;
function fmt(v){ return v.toLocaleString('it-IT',{minimumFractionDigits:2,maximumFractionDigits:2}) + ' €'; }
function parseNum(v){ if(v==null) return 0; v = String(v).replace(',','.').trim(); var n = parseFloat(v); return isNaN(n) ? 0 : n; }
function ricalcolaRiga(tr){
  var prezzo = parseNum(tr.querySelector('.prezzo').value);
  var qta = parseNum(tr.querySelector('.qta').value);
  var iva = parseInt(tr.querySelector('.iva').value || '0', 10); if(isNaN(iva)) iva = 0;
  var no = Math.round(qta * prezzo * 100) / 100;
  var con = Math.round(no * (1 + iva/100) * 100) / 100;
  tr.querySelector('.tot_no').textContent = fmt(no);
  tr.querySelector('.tot_con').textContent = fmt(con);
  return {no:no, con:con};
}
function ricalcolaDocumento(){
  var righe = document.querySelectorAll('#corpoRighe tr.riga');
  var totNo = 0, totCon = 0;
  righe.forEach(function(tr){ var t = ricalcolaRiga(tr); totNo += t.no; totCon += t.con; });
  totNo = Math.round(totNo*100)/100; totCon = Math.round(totCon*100)/100;
  var ivaTot = Math.round((totCon - totNo)*100)/100;
  document.getElementById('tot_no').textContent = fmt(totNo);
  document.getElementById('tot_con').textContent = fmt(totCon);
  document.getElementById('tot_iva').textContent = fmt(ivaTot);
  document.getElementById('tot_righe').textContent = righe.length;
  document.getElementById('card_tot_con').textContent = fmt(totCon);
  document.getElementById('card_tot_no').textContent = 'Senza IVA: ' + fmt(totNo) + ' • IVA: ' + fmt(ivaTot);
  document.getElementById('card_righe').textContent = righe.length;
  // rinumera
  righe.forEach(function(tr,i){ tr.querySelector('.num').textContent = (i+1); });
}
function onArticoloChange(sel){
  var tr = sel.closest('tr');
  var cod = sel.value;
  var art = ARTICOLI[cod];
  if(!art) { ricalcolaDocumento(); return; }
  var desc = tr.querySelector('.descrizione');
  var um = tr.querySelector('.unita');
  var iva = tr.querySelector('.iva');
  var prezzo = tr.querySelector('.prezzo');
  if(desc.value.trim() === '' && art.descrizione) desc.value = art.descrizione;
  if(um.value.trim() === '' && art.unita_misura) um.value = art.unita_misura;
  if(iva.value.trim() === '' && art.iva !== null && art.iva !== '') iva.value = parseInt(art.iva,10);
  if(prezzo.value.trim() === '' && art.prezzo !== null && art.prezzo !== '') prezzo.value = String(Math.round(parseFloat(art.prezzo)*100)/100).replace('.',',');
  ricalcolaDocumento();
}
function aggiungiRiga(){
  var tbody = document.getElementById('corpoRighe');
  var prima = tbody.querySelector('tr.riga');
  var nuova = prima.cloneNode(true);
  nuova.querySelectorAll('input').forEach(function(inp){ inp.value = ''; });
  nuova.querySelector('.qta').value = '1';
  nuova.querySelector('.articolo').value = '';
  nuova.querySelector('.tot_no').textContent = fmt(0);
  nuova.querySelector('.tot_con').textContent = fmt(0);
  tbody.appendChild(nuova);
  ricalcolaDocumento();
  nuova.querySelector('.articolo').focus();
}
function rimuoviRiga(btn){
  var righe = document.querySelectorAll('#corpoRighe tr.riga');
  if(righe.length <= 1){ alert('Deve restare almeno una riga.'); return; }
  btn.closest('tr').remove();
  ricalcolaDocumento();
}
function svuotaRighe(){
  if(!confirm('Svuotare tutte le righe?')) return;
  var tbody = document.getElementById('corpoRighe');
  while(tbody.querySelectorAll('tr.riga').length > 1){ tbody.querySelector('tr.riga:last-child').remove(); }
  var unica = tbody.querySelector('tr.riga');
  unica.querySelectorAll('input').forEach(function(i){ i.value=''; });
  unica.querySelector('.qta').value='1';
  unica.querySelector('.articolo').value='';
  ricalcolaDocumento();
}
// Invio disattivato sulle righe: Invio in un campo riga non deve inviare il form
document.addEventListener('keydown', function(e){
  if(e.key === 'Enter' && e.target && e.target.closest && e.target.closest('#corpoRighe')){ e.preventDefault(); }
});
document.addEventListener('input', function(e){
  if(e.target.closest('#corpoRighe')) ricalcolaDocumento();
});
document.addEventListener('change', function(e){
  if(e.target.classList && e.target.classList.contains('articolo')) onArticoloChange(e.target);
  if(e.target.closest && e.target.closest('#corpoRighe')) ricalcolaDocumento();
});
document.addEventListener('DOMContentLoaded', ricalcolaDocumento);
// --- Lista documenti del cliente selezionato ---
function fmtEuro(v){ return v.toLocaleString('it-IT',{minimumFractionDigits:2,maximumFractionDigits:2}) + ' €'; }
function aggiornaListaDocCliente(){
  var sel = document.getElementById('cliente');
  var box = document.getElementById('boxDocCliente');
  var lista = document.getElementById('listaDocCliente');
  if(!sel || !box || !lista) return;
  var cliente = sel.value;
  if(!cliente){ box.style.display='none'; return; }
  if(typeof DOC_PER_CLIENTE === 'undefined' || !DOC_PER_CLIENTE){ return; }
  var gruppo = DOC_PER_CLIENTE[cliente];
  document.getElementById('nomeClienteBox').textContent = cliente;
  if(!gruppo || !gruppo.docs || gruppo.docs.length===0){
    box.style.display='block';
    document.getElementById('contaDocCliente').textContent = 'Nessun documento ancora per questo cliente';
    var _bs0 = document.getElementById('boxStampaTutti'); if(_bs0) _bs0.style.display='none';
    lista.innerHTML = '<div class="muted">Nessun documento emesso per questo cliente. Compila le righe qui sopra e salva il primo documento.</div>';
    return;
  }
  box.style.display='block';
  var _bs1 = document.getElementById('boxStampaTutti'); if(_bs1) _bs1.style.display='flex';
  document.getElementById('contaDocCliente').textContent = gruppo.docs.length + ' documenti - Totale con IVA: ' + fmtEuro(gruppo.tot_con);
  var html = '';
  gruppo.docs.forEach(function(doc){
    var dataFmt = doc.data ? doc.data.substring(0,10).split('-').reverse().join('/') : '';
    html += '<div style="border:1px solid #e2e8f0;border-radius:10px;padding:10px 12px;display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;background:#fff;cursor:pointer" onclick="apriDettaglioDoc(\'' + doc.documento + '\')">';
    var intTxt = (doc.intervento ? ' &nbsp; <span style="background:#ecfeff;border:1px solid #7dd3fc;color:#0c4a6e;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700">🔧 Intervento #' + doc.intervento + '</span>' : '');
    html += '<div><b>' + doc.documento + '</b> &nbsp; <span class="muted">' + dataFmt + ' - ' + doc.righe.length + ' righe</span>' + intTxt + '</div>';
    html += '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap" onclick="event.stopPropagation()">';
    html += '<span class="muted">Senza IVA <b style="color:#0f172a">' + fmtEuro(doc.tot_no) + '</b> &nbsp; Con IVA <b style="color:#0f172a">' + fmtEuro(doc.tot_con) + '</b></span>';
    var iframeSuffix = (new URLSearchParams(window.location.search).get('iframe') === '1') ? '&iframe=1&from=dashboard' : '';
    html += '<a class="btn-mini btn-mini-p" href="materiale.php?modifica_doc=' + encodeURIComponent(doc.documento) + iframeSuffix + '#formDoc">✏️ Modifica</a>';
    html += '<button type="button" class="btn-mini" onclick="apriModaleStampa(\'' + doc.documento + '\')">🖨 Stampa</button>';
    html += '<a class="btn-mini btn-mini-del" href="materiale.php?elimina_doc=' + encodeURIComponent(doc.documento) + '&csrf=' + CSRF_TOKEN + '" onclick="return confirm(\'Eliminare tutto il documento ' + doc.documento + '?\')">🗑 Elimina</a>';
    html += '</div></div>';
  });
  lista.innerHTML = html;
}
document.addEventListener('change', function(e){
  if(e.target && e.target.id==='cliente') aggiornaListaDocCliente();
});
document.addEventListener('DOMContentLoaded', function(){ aggiornaListaDocCliente(); applicaLabelRighe(); });
function tornaAIntervento(){
  // Se siamo dentro l'iframe di dashboard, chiedi al genitore di chiuderlo e tornare all'intervento
  try{
    if(window.parent && window.parent !== window){
      window.parent.postMessage({type:'tornaIntervento'}, '*');
      window.parent.postMessage('tornaIntervento', '*');
      return false;
    }
  }catch(e){}
  window.location.href = 'dashboard.php';
  return false;
}
function annullaMantieniCliente(e){
  var sel = document.getElementById('cliente');
  var cliente = sel ? sel.value.trim() : '';
  if(!cliente){
    var inp = document.querySelector('input[name="cliente_testo"]');
    if(inp) cliente = inp.value.trim();
  }
  var dataEl = document.getElementById('data_documento');
  var data = dataEl ? dataEl.value : '';
  var intEl = document.getElementById('intervento');
  var intervento = intEl ? intEl.value.trim() : '';
  var inIframe = new URLSearchParams(window.location.search).get('iframe') === '1';
  var url = 'materiale.php';
  var p = [];
  if(cliente) p.push('cliente=' + encodeURIComponent(cliente));
  if(data) p.push('data=' + encodeURIComponent(data));
  if(intervento) p.push('intervento=' + encodeURIComponent(intervento));
  if(inIframe) p.push('iframe=1&from=dashboard');
  if(p.length) url += '?' + p.join('&');
  // Se Annulla e in modifica: esce dalla modifica, campi puliti, stesso cliente (stesso comportamento del Salva)
  window.location.href = url;
  if(e) e.preventDefault();
  return false;
}
function applicaLabelRighe(){
  var ths = document.querySelectorAll('#tabellaRighe thead th');
  if(!ths.length) return;
  var labels = [];
  ths.forEach(function(th){ labels.push(th.textContent.trim()); });
  document.querySelectorAll('#tabellaRighe tbody tr.riga').forEach(function(tr){
    tr.querySelectorAll('td').forEach(function(td, i){ if(labels[i]) td.setAttribute('data-label', labels[i]); });
  });
  var obs = new MutationObserver(function(){ 
    document.querySelectorAll('#tabellaRighe tbody tr.riga').forEach(function(tr){
      tr.querySelectorAll('td').forEach(function(td, i){ if(labels[i] && !td.getAttribute('data-label')) td.setAttribute('data-label', labels[i]); });
    });
  });
  var tbody = document.getElementById('corpoRighe');
  if(tbody) obs.observe(tbody, {childList:true});
}

// --- Modale archivio ---
var docSelezionato = '';
function apriModale(){ document.getElementById('modaleDoc').classList.add('aperta'); document.body.style.overflow='hidden'; }
function chiudiModale(){ document.getElementById('modaleDoc').classList.remove('aperta'); document.body.style.overflow=''; }
// --- Modale stampa - portrait, senza cambiare pagina ---
function apriModaleStampa(doc){
  if(!doc) return;
  var mod = document.getElementById('modaleStampa');
  var frame = document.getElementById('iframeStampa');
  document.getElementById('titoloStampa').textContent = 'Documento ' + doc;
  frame.src = 'materiale.php?stampa=' + encodeURIComponent(doc) + '&modal=1';
  mod.classList.add('aperta');
  document.body.style.overflow='hidden';
}
function apriModaleStampaTutti(forma){
  var sel = document.getElementById('cliente');
  var cliente = sel ? sel.value.trim() : '';
  if(!cliente){ alert('Seleziona un cliente.'); return; }
  forma = (forma === 'estesa') ? 'estesa' : 'ridotta';
  var mod = document.getElementById('modaleStampa');
  var frame = document.getElementById('iframeStampa');
  document.getElementById('titoloStampa').textContent = 'Tutti i documenti - ' + cliente + ' (' + (forma === 'estesa' ? 'Estesa' : 'Ridotta') + ')';
  frame.src = 'materiale.php?stampa_tutti=' + encodeURIComponent(cliente) + '&forma=' + forma + '&modal=1';
  mod.classList.add('aperta');
  document.body.style.overflow='hidden';
}
function chiudiModaleStampa(){
  var mod = document.getElementById('modaleStampa');
  mod.classList.remove('aperta');
  document.getElementById('iframeStampa').src='';
  document.body.style.overflow='';
}
// --- Modale anteprima email: mostra la mail e chiede conferma prima di salvare/inviare ---
function apriModaleEmail(){
  var _selCli = document.getElementById('cliente');
  if(!_selCli){ alert('Seleziona un cliente.'); return; }
  var cliente = (_selCli.value || '').trim();
  if(!cliente){ alert('Seleziona un cliente.'); return; }
  var _dataEl = document.getElementById('data_documento');
  var dataInput = _dataEl ? (_dataEl.value || '') : '';
  var dataFmt = dataInput;
  try { if(dataInput) { var p = dataInput.split('-'); dataFmt = p[2] + '/' + p[1] + '/' + p[0]; } } catch(e){}
  var numero = (document.getElementById('badge_doc') ? document.getElementById('badge_doc').textContent.trim() : '');
  var intervento = (document.getElementById('intervento') ? document.getElementById('intervento').value.trim() : '');
  var righe = document.querySelectorAll('#corpoRighe tr.riga');
  var valide = [];
  righe.forEach(function(tr){
    var art = tr.querySelector('.articolo').value.trim();
    var desc = tr.querySelector('.descrizione').value.trim();
    var um = tr.querySelector('.unita').value.trim();
    var iva = tr.querySelector('.iva').value.trim();
    var prezzo = tr.querySelector('.prezzo').value.trim();
    var qta = tr.querySelector('.qta').value.trim();
    if(art === '' && desc === '' && prezzo === '' && qta === '') return;
    valide.push({art:art, desc:desc, um:um, iva:iva, prezzo:prezzo, qta:qta});
  });
  if(!valide.length){ alert('Aggiungi almeno una riga con articolo, prezzo e quantita.'); return; }
  var _cliMail = (typeof CLIENTI_EMAIL !== 'undefined' && CLIENTI_EMAIL) ? CLIENTI_EMAIL : {};
  var _azMail = (typeof AZIENDA_MAIL !== 'undefined' && AZIENDA_MAIL) ? AZIENDA_MAIL : {};
  var emailTo = (_cliMail[cliente]) ? _cliMail[cliente] : '';
  if(!emailTo){ try{ var _ck = cliente.toLowerCase().trim(); for(var _k in _cliMail){ if(_k && _k.toLowerCase().trim() === _ck){ emailTo = _cliMail[_k] || ''; break; } } }catch(e){} }
  emailTo = (emailTo || '').trim();
  var da = (_azMail.from_name || _azMail.ragione_sociale || 'Azienda') + (_azMail.from ? ' <' + _azMail.from + '>' : '');
  var oggetto = 'Buono di consegna ' + numero + ' del ' + dataFmt + ' - ' + (_azMail.ragione_sociale || 'Azienda');
  var totNo = 0, totCon = 0, righeHtml = '';
  valide.forEach(function(r){
    var prezzo = parseNum(r.prezzo); var qta = parseNum(r.qta); var iva = parseInt(r.iva || '0', 10); if(isNaN(iva)) iva = 0;
    var no = Math.round(qta * prezzo * 100) / 100; var con = Math.round(no * (1 + iva/100) * 100) / 100;
    totNo += no; totCon += con;
    righeHtml += '<tr><td>' + escHtml(r.art) + '</td><td>' + escHtml(r.desc) + '</td><td>' + escHtml(r.um) + '</td><td>' + iva + '%</td><td style="text-align:right">' + fmt(prezzo) + '</td><td style="text-align:right">' + qta.toLocaleString('it-IT',{minimumFractionDigits:2,maximumFractionDigits:2}) + '</td><td style="text-align:right"><b>' + fmt(no) + '</b></td><td style="text-align:right"><b>' + fmt(con) + '</b></td></tr>';
  });
  totNo = Math.round(totNo*100)/100; totCon = Math.round(totCon*100)/100; var totIva = Math.round((totCon - totNo)*100)/100;
  document.getElementById('emailAnteprimaDa').textContent = da;
  document.getElementById('emailAnteprimaA').textContent = emailTo || '(nessuna email per questo cliente)';
  document.getElementById('emailAnteprimaOggetto').textContent = oggetto;
  var avviso = document.getElementById('emailAnteprimaAvviso');
  if(!emailTo || emailTo.indexOf('@') < 0){
    avviso.style.display = 'block';
    avviso.textContent = 'Attenzione: il cliente non ha un indirizzo email valido in tabella clienti. Confermando, il documento verra salvato ma la mail non potra essere inviata.';
  } else { avviso.style.display = 'none'; avviso.textContent = ''; }
  document.getElementById('emailAnteprimaCorpo').innerHTML = '<div style="font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:14px"><h2 style="margin:0 0 6px">Buono di consegna ' + escHtml(numero) + '</h2><p style="margin:0 0 12px">Data: ' + escHtml(dataFmt) + ' &nbsp;·&nbsp; Cliente: <b>' + escHtml(cliente) + '</b>' + (intervento ? ' &nbsp;·&nbsp; Intervento #' + escHtml(intervento) : '') + '</p><p>Gentile cliente,<br>di seguito trova il dettaglio del buono di consegna N. ' + escHtml(numero) + '.</p><table style="width:100%;border-collapse:collapse;font-size:13px"><tr><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Articolo</th><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Descrizione</th><th style="padding:8px;background:#0f172a;color:#fff">U.M.</th><th style="padding:8px;background:#0f172a;color:#fff">IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Prezzo</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Qta</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. senza IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. con IVA</th></tr>' + righeHtml + '</table><p style="text-align:right">Totale senza IVA: <b>' + fmt(totNo) + '</b><br>IVA totale: <b>' + fmt(totIva) + '</b><br><span style="font-size:16px">Totale documento con IVA: <b>' + fmt(totCon) + '</b></span></p><p style="color:#64748b;font-size:12px">' + escHtml(_azMail.ragione_sociale || '') + (_azMail.email ? ' - ' + escHtml(_azMail.email) : '') + '</p></div>';
  emailConfermata = false;
  document.getElementById('modaleEmail').classList.add('aperta');
  document.body.style.overflow = 'hidden';
}
function chiudiModaleEmail(){
  document.getElementById('modaleEmail').classList.remove('aperta');
  document.body.style.overflow = '';
  emailConfermata = false;
}
function confermaInvioEmail(){
  emailConfermata = true;
  document.getElementById('azioneInput').value = 'salva_e_invia_email';
  document.getElementById('modaleEmail').classList.remove('aperta');
  document.body.style.overflow = '';
  document.getElementById('formDoc').submit();
}
// Se il form prova a inviare con salva_e_invia_email senza conferma, mostra prima la modale
try{
  (function(){
    var formDocEl = document.getElementById('formDoc');
    if(!formDocEl) return;
    formDocEl.addEventListener('submit', function(e){
      try{
        var az = document.getElementById('azioneInput');
        if(az && az.value === 'salva_e_invia_email' && !emailConfermata){
          e.preventDefault();
          apriModaleEmail();
        }
      }catch(err){}
    });
  })();
}catch(err){}

// --- Modale dettaglio documento - clic sulla riga ---
function escHtml(s){ return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
function trovaDoc(numero){
  for(var cli in DOC_PER_CLIENTE){
    var docs = DOC_PER_CLIENTE[cli] ? DOC_PER_CLIENTE[cli].docs : [];
    for(var i=0;i<docs.length;i++){ if(docs[i].documento===numero) return docs[i]; }
  }
  return null;
}
function apriDettaglioDoc(numero){
  if(!numero) return;
  var doc = trovaDoc(numero);
  if(!doc){ alert('Documento non trovato: ' + numero); return; }
  var dataFmt = doc.data ? doc.data.substring(0,10).split('-').reverse().join('/') : '';
  document.getElementById('titoloDettaglio').textContent = doc.documento;
  document.getElementById('sottoTitoloDettaglio').textContent = doc.cliente + ' - ' + dataFmt + ' - ' + doc.righe.length + ' righe';
  var html = '<table style="width:100%;border-collapse:collapse;font-size:13px"><tr><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Articolo</th><th style="text-align:left;padding:8px;background:#0f172a;color:#fff">Descrizione</th><th style="padding:8px;background:#0f172a;color:#fff">U.M.</th><th style="padding:8px;background:#0f172a;color:#fff">IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Prezzo</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Qta</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. senza IVA</th><th style="text-align:right;padding:8px;background:#0f172a;color:#fff">Tot. con IVA</th></tr>';
  doc.righe.forEach(function(r){
    html += '<tr><td style="padding:8px;border-bottom:1px solid #e2e8f0"><b>' + escHtml(r.articolo) + '</b></td><td style="padding:8px;border-bottom:1px solid #e2e8f0">' + escHtml(r.descrizione) + '</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:center">' + escHtml(r.unita_misura) + '</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:center">' + escHtml(r.iva) + '%</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:right">' + fmtEuro(parseFloat(r.prezzo)||0) + '</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:right">' + (parseFloat(r.qta)||0).toLocaleString('it-IT',{minimumFractionDigits:2}) + '</td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:right"><b>' + fmtEuro(parseFloat(r.totale_noiva)||0) + '</b></td><td style="padding:8px;border-bottom:1px solid #e2e8f0;text-align:right"><b>' + fmtEuro(parseFloat(r.totale_coniva)||0) + '</b></td></tr>';
  });
  html += '</table>';
  document.getElementById('contenutoDettaglio').innerHTML = html;
  document.getElementById('totaleDettaglio').innerHTML = 'Totale documento: <b style="color:#0f172a">' + fmtEuro(doc.tot_con) + '</b> con IVA (senza IVA ' + fmtEuro(doc.tot_no) + ')';
  var btnMod = document.getElementById('btnDettaglioModifica');
  if(btnMod) btnMod.href = 'materiale.php?modifica_doc=' + encodeURIComponent(numero) + '#formDoc';
  var btnDel = document.getElementById('btnDettaglioElimina');
  if(btnDel){ btnDel.href = 'materiale.php?elimina_doc=' + encodeURIComponent(numero) + '&csrf=' + CSRF_TOKEN; btnDel.onclick = function(){ return confirm('Eliminare tutto il documento ' + numero + '?'); }; }
  var btnStampa = document.getElementById('btnDettaglioStampa');
  if(btnStampa) btnStampa.onclick = function(){ chiudiDettaglioDoc(); apriModaleStampa(numero); };
  document.getElementById('modaleDettaglio').classList.add('aperta');
  document.body.style.overflow='hidden';
}
function chiudiDettaglioDoc(){
  var mod = document.getElementById('modaleDettaglio');
  if(mod) mod.classList.remove('aperta');
  var archivioAperto = document.getElementById('modaleDoc') && document.getElementById('modaleDoc').classList.contains('aperta');
  var stampaAperta = document.getElementById('modaleStampa') && document.getElementById('modaleStampa').classList.contains('aperta');
  if(!archivioAperto && !stampaAperta) document.body.style.overflow='';
}
function stampaDaModale(){
  var frame = document.getElementById('iframeStampa');
  try{ frame.contentWindow.focus(); frame.contentWindow.print(); }catch(e){ window.print(); }
}
document.addEventListener('DOMContentLoaded', function(){
  try{
    var p = new URLSearchParams(window.location.search);
    var sm = p.get('stampa_modal');
    if(sm){
      apriModaleStampa(sm);
      p.delete('stampa_modal');
      var nu = window.location.pathname + (p.toString() ? '?' + p.toString() : '');
      window.history.replaceState({}, '', nu);
    }
  }catch(e){}
});
function toggleCliente(btn){
  var gruppo = btn.closest('.cliente-gruppo');
  gruppo.classList.toggle('chiuso');
}
function espandiTutto(){ document.querySelectorAll('.cliente-gruppo').forEach(function(g){ g.classList.remove('chiuso'); }); }
function comprimiTutto(){ document.querySelectorAll('.cliente-gruppo').forEach(function(g){ g.classList.add('chiuso'); }); }
function selezionaDoc(head){
  var docEl = head.closest('.modal-doc');
  document.querySelectorAll('.modal-doc').forEach(function(d){ d.classList.remove('selezionato'); });
  document.querySelectorAll('.modal-doc').forEach(function(d){ if(d!==docEl) d.classList.remove('aperto'); });
  var eraAperto = docEl.classList.contains('aperto');
  docEl.classList.add('selezionato');
  docEl.classList.toggle('aperto');
  var nomeDoc = docEl.querySelector('.modal-doc-head b') ? docEl.querySelector('.modal-doc-head b').textContent.trim() : '';
  docSelezionato = nomeDoc;
  var info = document.getElementById('selezionatoInfo');
  var btnMod = document.getElementById('btnModificaSelezionato');
  var btnDel = document.getElementById('btnEliminaSelezionato');
  if(nomeDoc && nomeDoc !== 'Riga singola'){
    info.innerHTML = 'Selezionato: <b>' + nomeDoc + '</b>';
    btnMod.style.display='inline-block';
    btnMod.href = 'materiale.php?modifica_doc=' + encodeURIComponent(nomeDoc) + '#formDoc';
    btnDel.style.display='inline-block';
    btnDel.href = 'materiale.php?elimina_doc=' + encodeURIComponent(nomeDoc) + '&csrf=<?= esc($_SESSION['csrf_token']) ?>';
    btnDel.onclick = function(){ return confirm('Eliminare tutto il documento ' + nomeDoc + '?'); };
  } else {
    info.textContent = 'Selezionato: ' + nomeDoc + ' (riga singola, modifica dalla lista sotto)';
    btnMod.style.display='none';
    btnDel.style.display='none';
  }
  if(eraAperto){
    // se era gia aperto e lo richiudo, resta selezionato ma senza dettaglio
  }
}
function filtraModale(){
  var q = document.getElementById('cercaModale').value.toLowerCase().trim();
  var visibili = 0;
  document.querySelectorAll('.cliente-gruppo').forEach(function(gruppo){
    var cliente = gruppo.getAttribute('data-cliente') || '';
    var mostraGruppo = false;
    gruppo.querySelectorAll('.modal-doc').forEach(function(docEl){
      var testo = docEl.getAttribute('data-testo') || '';
      var mostra = !q || testo.indexOf(q) !== -1 || cliente.indexOf(q) !== -1;
      docEl.style.display = mostra ? '' : 'none';
      if(mostra){ mostraGruppo = true; visibili++; }
    });
    gruppo.style.display = mostraGruppo ? '' : 'none';
    if(mostraGruppo && q) gruppo.classList.remove('chiuso');
  });
  document.getElementById('contaModale').textContent = visibili + ' documenti';
}
document.addEventListener('keydown', function(e){ if(e.key==='Escape') chiudiModale(); });
function chiudiToast(btn){ var t = btn.closest('.toast'); if(!t) return; t.classList.add('uscita'); setTimeout(function(){ t.remove(); var w = document.getElementById('toastWrap'); if(w && !w.querySelector('.toast')) w.remove(); }, 300); }
document.addEventListener('DOMContentLoaded', function(){ var toasts = document.querySelectorAll('#toastWrap .toast'); toasts.forEach(function(t, i){ setTimeout(function(){ if(t.isConnected){ t.classList.add('uscita'); setTimeout(function(){ t.remove(); var w = document.getElementById('toastWrap'); if(w && !w.querySelector('.toast')) w.remove(); }, 300); } }, 4000 + i * 600); }); });
</script>
</body></html>

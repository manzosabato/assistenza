<?php
// fattura_pa.php — Genera Fattura Elettronica PA (FatturaPA v1.2 / Formato FPR12) da un documento di materiale.php
// NON modifica materiale.php. File indipendente: va messo nella STESSA cartella di materiale.php, db.php e azienda.json.
// Uso:
//   fattura_pa.php                                  -> elenco documenti, con tasto XML per ognuno
//   fattura_pa.php?doc=DOC-20261118-001              -> anteprima + tasto "Scarica XML FatturaPA"
//   fattura_pa.php?doc=DOC-20261118-001&download=1   -> scarica subito il file XML
// Il tasto è dentro questa pagina. Se vuoi lo stesso tasto anche dentro la stampa di materiale.php,
// copia questa riga nella pagina di stampa (senza cambiare altro):
//   <a href="fattura_pa.php?doc=DOC-...&download=1">Scarica XML FatturaPA</a>  (usa urlencode del numero doc)

ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require __DIR__ . DIRECTORY_SEPARATOR . 'db.php'; // $pdo

if (!function_exists('pa_esc')) {
    function pa_esc($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}
function pa_xml($v) { return htmlspecialchars((string)($v ?? ''), ENT_XML1 | ENT_COMPAT, 'UTF-8'); }
function pa_pulisci_piva($v) {
    $v = strtoupper(trim((string)$v));
    $v = preg_replace('/[^A-Z0-9]/', '', $v);
    if (strpos($v, 'IT') === 0 && strlen($v) > 11) $v = substr($v, 2);
    return $v;
}
function pa_pulisci_cf($v) {
    $v = strtoupper(trim((string)$v));
    $v = preg_replace('/\s+/', '', $v);
    return $v;
}
function pa_pulisci_cap($v) {
    $v = preg_replace('/[^0-9]/', '', (string)$v);
    return (strlen($v) === 5) ? $v : '';
}
function pa_num($v, $dec = 2) { return number_format((float)$v, $dec, '.', ''); }
function pa_carica_azienda(): array {
    $pa = __DIR__ . '/azienda.json';
    $out = [];
    if (is_file($pa)) { $tmp = json_decode((string)file_get_contents($pa), true); if (is_array($tmp)) $out = $tmp; }
    // IBAN + Regime: si leggono da azienda-config.json (fonte ufficiale).
    // Se in azienda-config.json ci sono, COMANDANO su azienda.json.
    // Se mancano lì, resta il valore di azienda.json come fallback.
    $cfg = __DIR__ . '/azienda-config.json';
    if (is_file($cfg)) { $tmp2 = json_decode((string)file_get_contents($cfg), true); if (is_array($tmp2)) {
        $ibanCfg = trim((string)($tmp2['iban'] ?? $tmp2['IBAN'] ?? ''));
        if ($ibanCfg !== '') $out['iban'] = $ibanCfg;
        $rgCfg = trim((string)($tmp2['regime'] ?? $tmp2['regime_fiscale'] ?? ''));
        if ($rgCfg !== '') $out['regime'] = $rgCfg;
    } }
    return $out;
}
function pa_pulisci_iban($v): string {
    $v = strtoupper(str_replace([' ', '-'], '', trim((string)$v)));
    if ($v === '') return '';
    // Formato IBAN: 2 lettere + 2 cifre + 11-26 alfanumerici (come in azienda-config.php)
    if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,26}$/', $v)) return '';
    return $v;
}
function pa_carica_pagamenti(): array {
    // Cerca pagamenti.json (minuscolo) e Pagamenti.json (maiuscolo, come allegato)
    foreach (['pagamenti.json', 'Pagamenti.json'] as $nome) {
        $f = __DIR__ . '/' . $nome;
        if (is_file($f)) { $tmp = json_decode((string)file_get_contents($f), true); if (is_array($tmp) && $tmp) {
            $out = [];
            foreach ($tmp as $r) { if (!empty($r['codice'])) $out[] = ['codice' => strtoupper(trim((string)$r['codice'])), 'descrizione' => trim((string)($r['descrizione'] ?? $r['codice']))]; }
            if ($out) return $out;
        } }
    }
    // Fallback: stessi codici SdI di Pagamenti.json, se il file manca
    return [['codice'=>'MP01','descrizione'=>'Contanti'],['codice'=>'MP02','descrizione'=>'Assegno'],['codice'=>'MP03','descrizione'=>'Assegno circolare'],['codice'=>'MP04','descrizione'=>'Contanti presso Tesoreria'],['codice'=>'MP05','descrizione'=>'Bonifico'],['codice'=>'MP06','descrizione'=>'Vaglia cambiario'],['codice'=>'MP07','descrizione'=>'Bollettino bancario'],['codice'=>'MP08','descrizione'=>'Carta di pagamento'],['codice'=>'MP09','descrizione'=>'RID - Addebito diretto'],['codice'=>'MP10','descrizione'=>'RID - Utenze'],['codice'=>'MP11','descrizione'=>'RID - Veloce'],['codice'=>'MP12','descrizione'=>'RIBA - Ricevuta bancaria'],['codice'=>'MP13','descrizione'=>'MAV - Pagamento mediante avviso'],['codice'=>'MP14','descrizione'=>'Quietanza erario'],['codice'=>'MP15','descrizione'=>'Giroconto su conti di contabilità speciale'],['codice'=>'MP16','descrizione'=>'Domiciliazione bancaria'],['codice'=>'MP17','descrizione'=>'Domiciliazione postale'],['codice'=>'MP18','descrizione'=>'Bollettino di conto corrente postale'],['codice'=>'MP19','descrizione'=>'SEPA Direct Debit'],['codice'=>'MP20','descrizione'=>'SEPA Direct Debit CORE'],['codice'=>'MP21','descrizione'=>'SEPA Direct Debit B2B'],['codice'=>'MP22','descrizione'=>'Trattenuta su somme già riscosse'],['codice'=>'MP23','descrizione'=>'PagoPA']];
}
function pa_get(array $riga, array $candidati): string {
    foreach ($candidati as $cand) {
        foreach ($riga as $k => $v) {
            if (strtolower(trim((string)$k)) === strtolower($cand) && trim((string)$v) !== '') return trim((string)$v);
        }
    }
    return '';
}
function pa_numero_da_doc(string $doc): int {
    if (preg_match('/(\d+)\s*$/', $doc, $m)) { $n = (int)$m[1]; return $n > 0 ? $n : 1; }
    return 1;
}

// ---------- NUMERAZIONE FATTURE (separata dai DOC) ----------
// Regola fiscale: numero progressivo per anno solare, senza buchi, in ordine di data.
// Un DOC non puo' dare il numero fattura: DOC-20261118-001 e DOC-20261119-001 darebbero entrambi "1".
// Qui il numero si assegna UNA sola volta, al primo download, e resta bloccato su quel DOC.
// Tabella fatture_pa: doc -> numero / anno / progressivo. Se riscarichi lo stesso DOC, riusa lo stesso numero.
function pa_ensure_fatture_table(PDO $pdo): void {
    try { $pdo->exec("CREATE TABLE IF NOT EXISTS fatture_pa (doc TEXT PRIMARY KEY, numero INTEGER NOT NULL, anno INTEGER NOT NULL, data_fattura TEXT NOT NULL, progressivo TEXT NOT NULL, tipo TEXT NOT NULL DEFAULT 'TD01', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(anno, numero))"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fatture_pa_progressivo ON fatture_pa(progressivo)"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE fatture_pa ADD COLUMN scadenza TEXT NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
}
function pa_get_assegnata(PDO $pdo, string $doc): ?array {
    try { $st = $pdo->prepare("SELECT * FROM fatture_pa WHERE doc=? LIMIT 1"); $st->execute([$doc]); $r = $st->fetch(PDO::FETCH_ASSOC); return $r ?: null; } catch (Throwable $e) { return null; }
}
function pa_prossimo_numero(PDO $pdo, int $anno, ?int $partenza): int {
    try { $st = $pdo->prepare("SELECT MAX(numero) AS m FROM fatture_pa WHERE anno=?"); $st->execute([$anno]); $m = $st->fetchColumn(); if ($m !== false && $m !== null && (int)$m > 0) return (int)$m + 1; } catch (Throwable $e) {}
    if ($partenza !== null && $partenza >= 0) return $partenza + 1;
    return 1;
}
function pa_prossimo_progressivo(PDO $pdo): string {
    try { $m = $pdo->query("SELECT MAX(CAST(progressivo AS INTEGER)) FROM fatture_pa")->fetchColumn(); $n = $m ? (int)$m + 1 : 1; } catch (Throwable $e) { $n = 1; }
    if ($n < 1) $n = 1; if ($n > 99999) $n = $n % 100000; if ($n === 0) $n = 1;
    return str_pad((string)$n, 5, '0', STR_PAD_LEFT);
}
function pa_assegna_numero(PDO $pdo, string $doc, int $anno, string $dataFattura, string $tipo, ?int $numeroRichiesto, ?int $partenza): array {
    $es = pa_get_assegnata($pdo, $doc);
    if ($es) return ['numero' => (int)$es['numero'], 'progressivo' => (string)$es['progressivo'], 'gia' => true, 'errore' => '', 'anno' => (int)$es['anno']];
    $numero = $numeroRichiesto;
    if ($numero === null || $numero < 1) $numero = pa_prossimo_numero($pdo, $anno, $partenza);
    try { $st = $pdo->prepare("SELECT doc FROM fatture_pa WHERE anno=? AND numero=? LIMIT 1"); $st->execute([$anno, $numero]); if ($st->fetchColumn()) return ['numero' => $numero, 'progressivo' => '', 'gia' => false, 'errore' => "Numero $numero/$anno gia usato da un altro documento. Lascia vuoto per usare il prossimo libero (" . pa_prossimo_numero($pdo, $anno, $partenza) . ").", 'anno' => $anno]; } catch (Throwable $e) {}
    $prog = pa_prossimo_progressivo($pdo);
    try { $st = $pdo->prepare("INSERT INTO fatture_pa (doc, numero, anno, data_fattura, progressivo, tipo) VALUES (?,?,?,?,?,?)"); $st->execute([$doc, $numero, $anno, $dataFattura, $prog, $tipo]); return ['numero' => $numero, 'progressivo' => $prog, 'gia' => false, 'errore' => '', 'anno' => $anno]; } catch (Throwable $e) {
        $es2 = pa_get_assegnata($pdo, $doc); if ($es2) return ['numero' => (int)$es2['numero'], 'progressivo' => (string)$es2['progressivo'], 'gia' => true, 'errore' => '', 'anno' => (int)$es2['anno']];
        return ['numero' => $numero, 'progressivo' => $prog, 'gia' => false, 'errore' => 'Errore assegnazione numero: ' . $e->getMessage(), 'anno' => $anno];
    }
}

// ---------- Carica documento ----------
$doc = trim((string)($_GET['doc'] ?? ''));
$download = isset($_GET['download']) && (string)$_GET['download'] === '1';
$azienda = pa_carica_azienda();
try { pa_ensure_fatture_table($pdo); } catch (Throwable $e) {}

// Campi azienda (con varianti di nome, come fa materiale.php per i clienti)
$azRag  = pa_get($azienda, ['ragione_sociale', 'denominazione', 'nome']);
$azVia  = pa_get($azienda, ['via', 'indirizzo', 'indirizzo_sede', 'sede', 'indirizzo_legale']);
$azCap  = pa_pulisci_cap(pa_get($azienda, ['cap', 'codice_postale', 'cap_sede']));
$azCitta = pa_get($azienda, ['citta', 'città', 'comune', 'localita']);
$azProv = strtoupper(substr(pa_get($azienda, ['prov', 'provincia', 'pr']), 0, 2));
$azPiva = pa_pulisci_piva(pa_get($azienda, ['piva', 'partita_iva', 'p_iva', 'partitaiva']));
$azCf   = pa_pulisci_cf(pa_get($azienda, ['codice_fiscale', 'cf', 'cod_fiscale', 'codicefiscale']));
if ($azCf === '') $azCf = $azPiva;
$azSdi  = pa_get($azienda, ['sdi', 'codice_sdi', 'cod_sdi', 'codice_destinatario']);
$azEmail = pa_get($azienda, ['email', 'mail']);
$azPec   = pa_get($azienda, ['pec', 'posta_certificata']);
$azTel   = pa_get($azienda, ['tel', 'telefono', 'telefono1', 'tel1']);
$azIban  = pa_pulisci_iban(pa_get($azienda, ['iban', 'IBAN']));
$azNazione = strtoupper(pa_get($azienda, ['nazione', 'paese', 'stato'])) ?: 'IT';
$azRegime = strtoupper(pa_get($azienda, ['regime_fiscale', 'regime', 'regimefiscale'])) ?: 'RF01';
$regimiValidi = ['RF01','RF02','RF04','RF05','RF06','RF07','RF08','RF09','RF10','RF11','RF12','RF13','RF14','RF15','RF16','RF17','RF18','RF19'];
if (!in_array($azRegime, $regimiValidi, true)) $azRegime = 'RF01';

$avvisi = [];
if ($azRag === '') $avvisi[] = 'Azienda: manca ragione_sociale in azienda.json.';
if ($azPiva === '') $avvisi[] = 'Azienda: manca piva in azienda.json. Senza P.IVA il file non passa il controllo SdI.';
if ($azVia === '') $avvisi[] = 'Azienda: manca via in azienda.json.';
if ($azCap === '') $avvisi[] = 'Azienda: manca cap (5 cifre) in azienda.json. Nel file uso 00000: correggilo in azienda.json prima di inviare allo SdI.';
if ($azCitta === '') $avvisi[] = 'Azienda: manca citta in azienda.json.';
if ($azProv === '') $avvisi[] = 'Azienda: manca prov (2 lettere, es. NA) in azienda.json.';

// ---------- Elenco documenti (se non è stato scelto un doc) ----------
if ($doc === '') {
    $docs = [];
    try {
        $st = $pdo->query("SELECT m.documento, m.cliente, MIN(m.created_at) AS data_doc, COUNT(*) AS n_righe, SUM(m.totale_noiva) AS tot_no, SUM(m.totale_coniva) AS tot_con, f.numero AS num_fatt, f.anno AS anno_fatt, f.data_fattura AS data_fatt, f.scadenza AS scadenza_fatt FROM materiale m LEFT JOIN fatture_pa f ON f.doc = m.documento WHERE TRIM(COALESCE(m.documento,'')) != '' GROUP BY m.documento ORDER BY m.documento DESC LIMIT 200");
        $docs = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $docs = []; }
    if (ob_get_length()) ob_clean();
    ?>
    <!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>FatturaPA - Scegli documento</title>
    <style>*{box-sizing:border-box}body{margin:0;font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:14px;background:#f8fafc}.wrap{max-width:900px;margin:0 auto;padding:24px}h1{margin:0 0 6px}.muted{color:#64748b}table{width:100%;border-collapse:collapse;background:#fff;border-radius:12px;overflow:hidden}th{text-align:left;padding:10px;background:#0f172a;color:#fff;font-size:12px;text-transform:uppercase}td{padding:10px;border-bottom:1px solid #e2e8f0}.btn{display:inline-block;padding:9px 14px;border-radius:8px;font-weight:700;text-decoration:none;font-size:13px}.btn-p{background:#0f172a;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.warn{background:#fef9c3;border:1px solid #fde68a;padding:12px 14px;border-radius:10px;margin:14px 0}</style></head><body>
    <div class="wrap"><h1>🧾 Fattura Elettronica PA</h1><p class="muted">Scegli un documento di materiale.php. Il file XML è in formato ministeriale FatturaPA v1.2 (FPR12) per lo SdI.</p>
    <?php if ($avvisi): ?><div class="warn"><b>Dati azienda da sistemare in azienda.json:</b><ul style="margin:6px 0 0;padding-left:18px"><?php foreach ($avvisi as $a): ?><li><?= pa_esc($a) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if (!$docs): ?><p>Nessun documento trovato in tabella materiale.</p><?php else: ?>
    <div style="display:flex;gap:18px;flex-wrap:wrap;align-items:center;margin:10px 0;padding:8px 10px;background:#fff;border:1px solid #e2e8f0;border-radius:8px;font-size:13px"><b>Legenda:</b><span><span style="display:inline-block;width:14px;height:14px;background:#dcfce7;border:1px solid #166534;vertical-align:middle;margin-right:6px"></span><span style="color:#166534;font-weight:700">Verde = fattura numerata</span></span><span><span style="display:inline-block;width:14px;height:14px;background:#fee2e2;border:1px solid #dc2626;vertical-align:middle;margin-right:6px"></span><span style="color:#dc2626;font-weight:700">Rosso = fattura senza numero</span></span></div>
    <table><tr><th>Documento</th><th>Cliente</th><th>Data</th><th>Fattura</th><th style="text-align:right">Tot. con IVA</th><th></th></tr>
    <?php foreach ($docs as $d): ?>
    <tr style="background:<?= !empty($d['num_fatt']) ? '#dcfce7' : '#fee2e2' ?>"><td><b style="color:<?= !empty($d['num_fatt']) ? '#166534' : '#dc2626' ?>"><?= pa_esc($d['documento']) ?></b></td><td><?= pa_esc($d['cliente']) ?></td><td><?= pa_esc($d['data_doc'] ? date('d/m/Y', strtotime($d['data_doc'])) : '') ?></td><td><?= !empty($d['num_fatt']) ? '<b style="color:#166534">N. '.pa_esc($d['num_fatt']).'/'.pa_esc($d['anno_fatt']).'</b>' . (!empty($d['data_fatt']) ? '<br><span style="color:#166534">'.pa_esc(date('d/m/Y', strtotime($d['data_fatt']))).'</span>' : '') . (!empty($d['scadenza_fatt']) ? '<br><span style="color:#166534">Scad. '.pa_esc(date('d/m/Y', strtotime($d['scadenza_fatt']))).'</span>' : '') : '<b style="color:#dc2626">non numerata</b>' ?></td><td style="text-align:right"><?= pa_esc(number_format((float)($d['tot_con'] ?? 0), 2, ',', '.')) ?> €</td>
    <td style="text-align:right"><a class="btn btn-s" href="fattura_pa.php?doc=<?= urlencode($d['documento']) ?>">Anteprima</a> <a class="btn btn-p" href="fattura_pa.php?doc=<?= urlencode($d['documento']) ?>&download=1">⬇ XML PA</a></td></tr>
    <?php endforeach; ?></table><?php endif; ?>
</div></body></html>
    <?php exit;
}

// ---------- Carica righe + cliente del documento scelto ----------
$righe = [];
$clienteNome = ''; $dataDoc = ''; $intervento = '';
try {
    $st = $pdo->prepare("SELECT * FROM materiale WHERE documento=? ORDER BY id ASC");
    $st->execute([$doc]);
    $righe = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($righe) { $clienteNome = (string)$righe[0]['cliente']; $intervento = (string)($righe[0]['intervento'] ?? ''); $dataDoc = substr((string)$righe[0]['created_at'], 0, 10); }
} catch (Throwable $e) { $righe = []; }

$clienteDati = [];
try {
    $cols = $pdo->query("PRAGMA table_info(clienti)")->fetchAll(PDO::FETCH_ASSOC);
    $nomi = []; foreach ($cols as $cc) { $nomi[strtolower($cc['name'])] = $cc['name']; }
    if (isset($nomi['ragione_sociale'])) {
        $stC = $pdo->prepare('SELECT * FROM clienti WHERE "' . $nomi['ragione_sociale'] . '" = ? LIMIT 1');
        $stC->execute([$clienteNome]);
        $clienteDati = $stC->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!$clienteDati) {
            $stC2 = $pdo->prepare('SELECT * FROM clienti WHERE LOWER(TRIM("' . $nomi['ragione_sociale'] . '")) = LOWER(TRIM(?)) LIMIT 1');
            $stC2->execute([$clienteNome]);
            $clienteDati = $stC2->fetch(PDO::FETCH_ASSOC) ?: [];
        }
    }
} catch (Throwable $e) { $clienteDati = []; }

$cliRag = pa_get($clienteDati, ['ragione_sociale', 'cliente', 'denominazione', 'nome']) ?: $clienteNome;
$cliVia = pa_get($clienteDati, ['via', 'indirizzo', 'indirizzo_sede', 'sede', 'indirizzo_legale']);
$cliCap = pa_pulisci_cap(pa_get($clienteDati, ['cap', 'codice_postale']));
$cliCitta = pa_get($clienteDati, ['citta', 'città', 'comune', 'localita']);
$cliProv = strtoupper(substr(pa_get($clienteDati, ['prov', 'provincia', 'pr']), 0, 2));
$cliPiva = pa_pulisci_piva(pa_get($clienteDati, ['piva', 'partita_iva', 'p_iva', 'partitaiva']));
$cliCf = pa_pulisci_cf(pa_get($clienteDati, ['codice_fiscale', 'cf', 'cod_fiscale']));
$cliSdi = pa_get($clienteDati, ['sdi', 'codice_sdi', 'cod_sdi', 'codice_destinatario']);
$cliEmail = pa_get($clienteDati, ['email']);
$cliPec = pa_get($clienteDati, ['pec', 'posta_certificata', 'email_pec']);
$cliTel = pa_get($clienteDati, ['tel', 'telefono', 'telefono1', 'tel1']);
$cliNazione = strtoupper(pa_get($clienteDati, ['nazione', 'paese', 'stato'])) ?: 'IT';

// Parametri modificabili dal tasto / form + NUMERAZIONE FATTURE (bloccata al download)
$dataFattura = trim((string)($_GET['data'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dataFattura)) $dataFattura = date('Y-m-d'); // anteprima: default = data odierna
$tipoDoc = strtoupper(trim((string)($_GET['tipo'] ?? 'TD01')));
if (!preg_match('/^TD(0[1-9]|1[0-9]|2[0-9])$/', $tipoDoc)) $tipoDoc = 'TD01';
$partenza = null;
if (isset($_GET['partenza']) && trim((string)$_GET['partenza']) !== '') $partenza = max(0, (int)$_GET['partenza']);
$numeroRichiesto = null;
if (isset($_GET['numero']) && trim((string)$_GET['numero']) !== '') { $tmpN = (int)preg_replace('/[^0-9]/', '', (string)$_GET['numero']); if ($tmpN > 0) $numeroRichiesto = $tmpN; }
$annoScelto = (int)substr($dataFattura, 0, 4);
$scadenza = trim((string)($_GET['scadenza'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scadenza)) $scadenza = '';
$assegnata = pa_get_assegnata($pdo, $doc);
$numeroBloccato = false; $erroreNumero = ''; $prossimoNumero = null; $annoEffettivo = $annoScelto;
if ($assegnata) {
    // Gia numerata: riusa sempre lo stesso numero/anno/progressivo, anche se riscarichi
    $numeroFattura = (string)(int)$assegnata['numero'];
    $progressivo = (string)$assegnata['progressivo'];
    $annoEffettivo = (int)$assegnata['anno'];
    $numeroBloccato = true;
    // Anteprima documento già numerato: se non hai passato una scadenza in GET, mostra quella salvata.
    if ($scadenza === '' && !empty($assegnata['scadenza']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$assegnata['scadenza']))) $scadenza = trim((string)$assegnata['scadenza']);
    // La data resta quella scelta, ma anno/numero non cambiano piu
} else {
    $prossimoNumero = pa_prossimo_numero($pdo, $annoScelto, $partenza);
    if ($download) {
        // Solo al download si blocca il numero. L'anteprima non consuma numeri.
        $asseg = pa_assegna_numero($pdo, $doc, $annoScelto, $dataFattura, $tipoDoc, $numeroRichiesto, $partenza);
        if ($asseg['errore'] !== '') { $erroreNumero = $asseg['errore']; $numeroFattura = (string)($numeroRichiesto ?? $prossimoNumero); $progressivo = pa_prossimo_progressivo($pdo); }
        else { $numeroFattura = (string)$asseg['numero']; $progressivo = $asseg['progressivo']; $annoEffettivo = $asseg['anno']; $numeroBloccato = true; }
    } else {
        $numeroFattura = (string)($numeroRichiesto ?? $prossimoNumero);
        $progressivo = pa_prossimo_progressivo($pdo); // anteprima, non ancora bloccato
    }
}
// Regime: solo da azienda-config.json / azienda.json (etichetta regime). Non più dal form.
$regimeScelto = $azRegime;
if (!in_array($regimeScelto, $regimiValidi, true)) $regimeScelto = 'RF01';
$codDest = strtoupper(trim((string)($_GET['codice_destinatario'] ?? '')));
if ($codDest === '') {
    if (strlen($cliSdi) === 7) $codDest = $cliSdi;
    else $codDest = '0000000';
}
if (!preg_match('/^[A-Z0-9]{7}$/', $codDest)) $codDest = '0000000';
// Scadenza + Pagamento: arrivano dal form anteprima (GET). Se mancano, default invariati: nessuna scadenza, MP05 Bonifico.
$pagamenti = pa_carica_pagamenti();
$codiciPagamento = array_column($pagamenti, 'codice');
$pagamentoScelto = strtoupper(trim((string)($_GET['pagamento'] ?? 'MP05')));
if (!in_array($pagamentoScelto, $codiciPagamento, true)) $pagamentoScelto = 'MP05';
// Scadenza già letta sopra (prima dell'assegnazione). Al download la salvo in fatture_pa così resta in elenco.
if ($download && $scadenza !== '' && $numeroBloccato) { try { $stU = $pdo->prepare("UPDATE fatture_pa SET scadenza=? WHERE doc=?"); $stU->execute([$scadenza, $doc]); } catch (Throwable $e) {} }

if ($cliRag === '') $avvisi[] = 'Cliente non trovato in tabella clienti.';
if ($cliVia === '') $avvisi[] = 'Cliente: manca via / indirizzo in tabella clienti.';
if ($cliCap === '') $avvisi[] = 'Cliente: manca cap (5 cifre) in tabella clienti. Nel file uso 00000: correggilo prima di inviare allo SdI.';
if ($cliCitta === '') $avvisi[] = 'Cliente: manca citta in tabella clienti.';
if ($cliProv === '') $avvisi[] = 'Cliente: manca prov (2 lettere) in tabella clienti.';
if ($cliPiva === '' && $cliCf === '') $avvisi[] = 'Cliente: mancano sia P.IVA sia codice fiscale. Senza uno dei due lo SdI rifiuta il file.';
if ($codDest === '0000000' && $cliPec === '' && $cliPiva !== '') $avvisi[] = 'Cliente: Codice Destinatario 0000000 senza PEC. Per aziende con SDI devi inserire il codice SDI (7 caratteri) in tabella clienti, altrimenti la fattura resta in area riservata SdI.';
if ($azIban === '') $avvisi[] = 'IBAN mancante: compilalo in azienda-config.json (chiave iban) — altrimenti l\'XML esce senza <IBAN>.';
if (!$righe) $avvisi[] = 'Documento ' . $doc . ' non trovato o senza righe.';
if ($numeroBloccato && (int)substr($dataFattura,0,4) !== $annoEffettivo) $avvisi[] = 'Attenzione: questa fattura è già N. ' . $numeroFattura . '/' . $annoEffettivo . ' ma stai usando una data del ' . substr($dataFattura,0,4) . '. Il numero resta quello assegnato, non cambiare anno dopo aver scaricato.';

// Totali + riepilogo per aliquota
$totNo = 0; $totCon = 0; $riepilogo = [];
foreach ($righe as $r) {
    $no = round((float)$r['qta'] * (float)$r['prezzo'], 2);
    $con = round($no * (1 + (int)$r['iva'] / 100.0), 2);
    $totNo += $no; $totCon += $con;
    $al = (int)$r['iva'];
    if (!isset($riepilogo[$al])) $riepilogo[$al] = ['imponibile' => 0, 'imposta' => 0];
    $riepilogo[$al]['imponibile'] += $no;
    $riepilogo[$al]['imposta'] += round($no * $al / 100.0, 2);
}
$totNo = round($totNo, 2); $totCon = round($totCon, 2);
// $progressivo gia calcolato sopra (assegnato o in anteprima) - non ricalcolarlo dal numero, altrimenti duplica ProgressivoInvio tra anni diversi.

// ---------- Genera XML (quando premi il tasto) ----------
if ($download) {
    if (!$righe) { http_response_code(404); echo 'Documento non trovato.'; exit; }
    if ($erroreNumero !== '') { http_response_code(409); echo pa_esc($erroreNumero) . ' Torna all\'anteprima.'; exit; }
    if ($azPiva === '' || ($cliPiva === '' && $cliCf === '')) {
        http_response_code(422);
        echo "Dati mancanti per FatturaPA: serve P.IVA cedente e P.IVA o C.F. cessionario. Torna all'anteprima e sistemali in azienda.json / tabella clienti.";
        exit;
    }
    $capAz = $azCap ?: '00000';
    $capCli = $cliCap ?: '00000';
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<p:FatturaElettronica versione="FPR12" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:schemaLocation="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2 http://www.fatturapa.gov.it/export/fatturazione/sdi/fatturapa/v1.2/Schema_del_file_xml_FatturaPA_versione_1.2.xsd">' . "\n";
    $xml .= '  <FatturaElettronicaHeader>' . "\n";
    $xml .= '    <DatiTrasmissione>' . "\n";
    $xml .= '      <IdTrasmittente><IdPaese>IT</IdPaese><IdCodice>' . pa_xml($azPiva) . '</IdCodice></IdTrasmittente>' . "\n";
    $xml .= '      <ProgressivoInvio>' . pa_xml($progressivo) . '</ProgressivoInvio>' . "\n";
    $xml .= '      <FormatoTrasmissione>FPR12</FormatoTrasmissione>' . "\n";
    $xml .= '      <CodiceDestinatario>' . pa_xml($codDest) . '</CodiceDestinatario>' . "\n";
    if ($codDest === '0000000' && $cliPec !== '') $xml .= '      <PECDestinatario>' . pa_xml($cliPec) . '</PECDestinatario>' . "\n";
    $xml .= '    </DatiTrasmissione>' . "\n";
    // Cedente
    $xml .= '    <CedentePrestatore>' . "\n";
    $xml .= '      <DatiAnagrafici>' . "\n";
    $xml .= '        <IdFiscaleIVA><IdPaese>IT</IdPaese><IdCodice>' . pa_xml($azPiva) . '</IdCodice></IdFiscaleIVA>' . "\n";
    $xml .= '        <CodiceFiscale>' . pa_xml($azCf) . '</CodiceFiscale>' . "\n";
    $xml .= '        <Anagrafica><Denominazione>' . pa_xml($azRag) . '</Denominazione></Anagrafica>' . "\n";
    $xml .= '        <RegimeFiscale>' . pa_xml($regimeScelto) . '</RegimeFiscale>' . "\n";
    $xml .= '      </DatiAnagrafici>' . "\n";
    $xml .= '      <Sede><Indirizzo>' . pa_xml($azVia) . '</Indirizzo><CAP>' . pa_xml($capAz) . '</CAP><Comune>' . pa_xml($azCitta) . '</Comune>' . ($azProv ? '<Provincia>' . pa_xml($azProv) . '</Provincia>' : '') . '<Nazione>' . pa_xml($azNazione) . '</Nazione></Sede>' . "\n";
    if ($azTel !== '' || $azEmail !== '') {
        $xml .= '      <Contatti>' . ($azTel !== '' ? '<Telefono>' . pa_xml($azTel) . '</Telefono>' : '') . ($azEmail !== '' ? '<Email>' . pa_xml($azEmail) . '</Email>' : '') . '</Contatti>' . "\n";
    }
    $xml .= '    </CedentePrestatore>' . "\n";
    // Cessionario
    $xml .= '    <CessionarioCommittente>' . "\n";
    $xml .= '      <DatiAnagrafici>' . "\n";
    if ($cliPiva !== '') $xml .= '        <IdFiscaleIVA><IdPaese>' . pa_xml($cliNazione) . '</IdPaese><IdCodice>' . pa_xml($cliPiva) . '</IdCodice></IdFiscaleIVA>' . "\n";
    if ($cliCf !== '') $xml .= '        <CodiceFiscale>' . pa_xml($cliCf) . '</CodiceFiscale>' . "\n";
    $xml .= '        <Anagrafica><Denominazione>' . pa_xml($cliRag) . '</Denominazione></Anagrafica>' . "\n";
    $xml .= '      </DatiAnagrafici>' . "\n";
    $xml .= '      <Sede><Indirizzo>' . pa_xml($cliVia) . '</Indirizzo><CAP>' . pa_xml($capCli) . '</CAP><Comune>' . pa_xml($cliCitta) . '</Comune>' . ($cliProv ? '<Provincia>' . pa_xml($cliProv) . '</Provincia>' : '') . '<Nazione>' . pa_xml($cliNazione) . '</Nazione></Sede>' . "\n";
    if ($cliTel !== '' || $cliEmail !== '') {
        $xml .= '      <Contatti>' . ($cliTel !== '' ? '<Telefono>' . pa_xml($cliTel) . '</Telefono>' : '') . ($cliEmail !== '' ? '<Email>' . pa_xml($cliEmail) . '</Email>' : '') . '</Contatti>' . "\n";
    }
    $xml .= '    </CessionarioCommittente>' . "\n";
    $xml .= '  </FatturaElettronicaHeader>' . "\n";
    // Body
    $xml .= '  <FatturaElettronicaBody>' . "\n";
    $xml .= '    <DatiGenerali><DatiGeneraliDocumento>' . "\n";
    $xml .= '      <TipoDocumento>' . pa_xml($tipoDoc) . '</TipoDocumento><Divisa>EUR</Divisa><Data>' . pa_xml($dataFattura) . '</Data><Numero>' . pa_xml($numeroFattura) . '</Numero>' . "\n";
    $xml .= '      <ImportoTotaleDocumento>' . pa_num($totCon) . '</ImportoTotaleDocumento>' . "\n";
    $causale = $doc . ($intervento !== '' ? ' - Intervento #' . $intervento : '');
    $xml .= '      <Causale>' . pa_xml($causale) . '</Causale>' . "\n";
    $xml .= '    </DatiGeneraliDocumento></DatiGenerali>' . "\n";
    $xml .= '    <DatiBeniServizi>' . "\n";
    foreach ($righe as $i => $r) {
        $qta = (float)$r['qta']; $prezzo = (float)$r['prezzo']; $al = (int)$r['iva'];
        $totRiga = round($qta * $prezzo, 2);
        $desc = trim((string)$r['descrizione']) !== '' ? (string)$r['descrizione'] : (string)$r['articolo'];
        $xml .= '      <DettaglioLinee>' . "\n";
        $xml .= '        <NumeroLinea>' . ($i + 1) . '</NumeroLinea>' . "\n";
        $xml .= '        <Descrizione>' . pa_xml($desc) . '</Descrizione>' . "\n";
        $xml .= '        <Quantita>' . pa_num($qta) . '</Quantita>' . "\n";
        $xml .= '        <UnitaMisura>' . pa_xml($r['unita_misura'] ?: 'PZ') . '</UnitaMisura>' . "\n";
        $xml .= '        <PrezzoUnitario>' . pa_num($prezzo) . '</PrezzoUnitario>' . "\n";
        $xml .= '        <PrezzoTotale>' . pa_num($totRiga) . '</PrezzoTotale>' . "\n";
        $xml .= '        <AliquotaIVA>' . pa_num($al) . '</AliquotaIVA>' . "\n";
        if ($al === 0) $xml .= '        <Natura>N2.2</Natura><RiferimentoNormativo>Operazione non soggetta</RiferimentoNormativo>' . "\n";
        $xml .= '      </DettaglioLinee>' . "\n";
    }
    foreach ($riepilogo as $al => $v) {
        $xml .= '      <DatiRiepilogo><AliquotaIVA>' . pa_num($al) . '</AliquotaIVA>';
        if ((int)$al === 0) $xml .= '<Natura>N2.2</Natura>';
        $xml .= '<ImponibileImporto>' . pa_num($v['imponibile']) . '</ImponibileImporto><Imposta>' . pa_num($v['imposta']) . '</Imposta><EsigibilitaIVA>I</EsigibilitaIVA></DatiRiepilogo>' . "\n";
    }
    $xml .= '    </DatiBeniServizi>' . "\n";
    $xml .= '    <DatiPagamento><CondizioniPagamento>TP02</CondizioniPagamento><DettaglioPagamento><ModalitaPagamento>' . pa_xml($pagamentoScelto) . '</ModalitaPagamento>' . ($scadenza !== '' ? '<DataScadenzaPagamento>' . pa_xml($scadenza) . '</DataScadenzaPagamento>' : '') . '<ImportoPagamento>' . pa_num($totCon) . '</ImportoPagamento>' . ($azIban !== '' ? '<IBAN>' . pa_xml($azIban) . '</IBAN>' : '') . '</DettaglioPagamento></DatiPagamento>' . "\n";
    $xml .= '  </FatturaElettronicaBody>' . "\n";
    $xml .= '</p:FatturaElettronica>' . "\n";
    if (ob_get_length()) ob_clean();
    $nomeFile = 'IT' . $azPiva . '_' . $progressivo . '.xml';
    header('Content-Type: application/xml; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nomeFile . '"');
    header('Content-Length: ' . strlen($xml));
    echo $xml;
    exit;
}

// ---------- Anteprima + TASTO ----------
if (ob_get_length()) ob_clean();
?>
<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>FatturaPA - <?= pa_esc($doc) ?></title>
<style>*{box-sizing:border-box}body{margin:0;font-family:Segoe UI,Arial,sans-serif;color:#111;font-size:14px;background:#f8fafc}.wrap{max-width:900px;margin:0 auto;padding:24px}.card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px;margin:14px 0}h1{margin:0 0 6px}.muted{color:#64748b}table{width:100%;border-collapse:collapse;font-size:13px}th{text-align:left;padding:9px 8px;background:#0f172a;color:#fff;font-size:11px;text-transform:uppercase}td{padding:9px 8px;border-bottom:1px solid #e2e8f0}.num{text-align:right}.btn{display:inline-block;padding:12px 18px;border-radius:10px;font-weight:800;text-decoration:none;font-size:15px;border:0;cursor:pointer}.btn-p{background:#166534;color:#fff}.btn-s{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.warn{background:#fef9c3;border:1px solid #fde68a;padding:12px 14px;border-radius:10px}.field{display:flex;flex-direction:column;gap:4px}.field input,.field select{padding:9px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:14px}.grid{display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px}@media(max-width:640px){.grid{grid-template-columns:1fr}}</style></head><body>
<div class="wrap">
  <a href="fattura_pa.php" style="color:#0f172a">← Tutti i documenti</a>
  <h1 style="margin-top:10px">🧾 Fattura Elettronica PA</h1>
  <p class="muted">Documento <b><?= pa_esc($doc) ?></b> del <?= pa_esc($dataDoc ? date('d/m/Y', strtotime($dataDoc)) : '') ?> <?= $intervento !== '' ? '· Intervento #' . pa_esc($intervento) : '' ?> — Formato ministeriale FatturaPA v1.2 (FPR12) per SdI. Questo file non modifica materiale.php.</p>
  <?php if ($avvisi): ?><div class="warn"><b>Controlla prima di inviare allo SdI:</b><ul style="margin:6px 0 0;padding-left:18px"><?php foreach ($avvisi as $a): ?><li><?= pa_esc($a) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <?php if (!$righe): ?><div class="card"><p>Documento non trovato.</p></div><?php else: ?>
  <div class="card"><b>Cedente:</b> <?= pa_esc($azRag) ?> — P.IVA <?= pa_esc($azPiva) ?> · <?= pa_esc($azVia . ' ' . $azCap . ' ' . $azCitta . ($azProv ? ' (' . $azProv . ')' : '')) ?><br><b>IBAN:</b> <?= $azIban !== '' ? pa_esc($azIban) : '<span style="color:#b91c1c">— mancante in azienda-config.json —</span>' ?><br><b>Cessionario:</b> <?= pa_esc($cliRag) ?> — P.IVA <?= pa_esc($cliPiva) ?> · C.F. <?= pa_esc($cliCf) ?> · SDI <?= pa_esc($codDest) ?><br><?= pa_esc($cliVia . ' ' . $cliCap . ' ' . $cliCitta . ($cliProv ? ' (' . $cliProv . ')' : '')) ?></div>
  <div class="card"><table><tr><th>#</th><th>Articolo</th><th>Descrizione</th><th>U.M.</th><th>IVA</th><th class="num">Prezzo</th><th class="num">Qtà</th><th class="num">Tot. senza IVA</th></tr>
  <?php foreach ($righe as $i => $r): ?><tr><td><?= $i+1 ?></td><td><b><?= pa_esc($r['articolo']) ?></b></td><td><?= pa_esc($r['descrizione']) ?></td><td><?= pa_esc($r['unita_misura']) ?></td><td><?= pa_esc($r['iva']) ?>%</td><td class="num"><?= pa_esc(number_format((float)$r['prezzo'], 2, ',', '.')) ?> €</td><td class="num"><?= pa_esc(number_format((float)$r['qta'], 2, ',', '.')) ?></td><td class="num"><b><?= pa_esc(number_format(round((float)$r['qta']*(float)$r['prezzo'],2), 2, ',', '.')) ?> €</b></td></tr><?php endforeach; ?></table>
  <p style="text-align:right">Totale senza IVA <b><?= pa_esc(number_format($totNo, 2, ',', '.')) ?> €</b> · IVA <b><?= pa_esc(number_format($totCon-$totNo, 2, ',', '.')) ?> €</b> · <span style="font-size:16px">Totale <b><?= pa_esc(number_format($totCon, 2, ',', '.')) ?> €</b></span></p></div>
  <div class="card" style="background:#f0fdf4;border-color:#bbf7d0"><b>🔢 Numerazione fatture — come funziona</b><br><span class="muted">Numero progressivo per <b>anno solare</b>, senza buchi, in ordine di data. Non è il numero DOC (DOC-...-001 si ripete ogni giorno). Qui: <b><?= $numeroBloccato ? 'questa fattura è già N. '.pa_esc($numeroFattura).'/'.pa_esc($annoEffettivo).' — bloccata' : 'prossimo numero per '.pa_esc($annoScelto).' è N. '.pa_esc($prossimoNumero) ?></b>. L'anteprima non consuma numeri: il numero si blocca solo quando premi <b>Scarica XML</b>. Se riscarichi lo stesso DOC, riusa lo stesso numero.</span></div>
  <form method="get" action="fattura_pa.php" class="card">
    <input type="hidden" name="doc" value="<?= pa_esc($doc) ?>">
    <input type="hidden" name="download" value="1">
    <div class="grid">
      <label class="field">Numero fattura <?= $numeroBloccato ? '<span style="background:#dcfce7;border:1px solid #86efac;padding:2px 8px;border-radius:999px;font-size:11px">🔒 BLOCCATO</span>' : '' ?><input name="numero" value="<?= pa_esc($numeroFattura) ?>" required <?= $numeroBloccato ? 'readonly style="background:#f1f5f9"' : '' ?>><small class="muted"><?= $numeroBloccato ? 'Già assegnato a questo DOC: riscaricando riusa sempre N. '.pa_esc($numeroFattura).'/'.pa_esc($annoEffettivo).'. Per correggere devi fare nota di credito, non cambiare numero.' : 'Prossimo libero per '.pa_esc($annoScelto).': '.pa_esc($prossimoNumero).'. Si blocca solo quando premi Scarica.' ?></small></label>
      <?php if (!$numeroBloccato): ?><label class="field">Parti da (solo prima fattura)<input type="number" name="partenza" min="0" placeholder="Es. ultima già emessa: 14"><small class="muted">Lascia vuoto se parti da 1. Se hai già fatture fuori dal sistema, metti l'ultima emessa.</small></label><?php endif; ?>
      <label class="field">Data fattura <input type="date" name="data" value="<?= pa_esc($dataFattura) ?>" required></label>
      <label class="field">Codice Destinatario <input name="codice_destinatario" value="<?= pa_esc($codDest) ?>" maxlength="7" required><small class="muted">7 caratteri SdI cliente, o 0000000</small></label>
      <label class="field">Tipo documento <select name="tipo"><option value="TD01" <?= $tipoDoc==='TD01'?'selected':'' ?>>TD01 Fattura</option><option value="TD02" <?= $tipoDoc==='TD02'?'selected':'' ?>>TD02 Acconto</option><option value="TD03" <?= $tipoDoc==='TD03'?'selected':'' ?>>TD03 Parcella</option><option value="TD04" <?= $tipoDoc==='TD04'?'selected':'' ?>>TD04 Nota di credito</option></select></label>
    </div>
    <!-- SCADENZA + PAGAMENTO: riga dedicata, sempre visibile -->
    <div style="margin-top:14px;padding:12px;border:2px solid #0ea5e9;border-radius:10px;background:#f0f9ff">
      <div style="font-weight:800;margin-bottom:8px">💳 Pagamento e scadenza</div>
      <div class="grid" style="grid-template-columns:1fr 1fr">
        <label class="field">Scadenza <input type="date" name="scadenza" value="<?= pa_esc($scadenza) ?>"><small class="muted">Data scadenza pagamento — va in XML come DataScadenzaPagamento</small></label>
        <label class="field">Pagamento <select name="pagamento"><?php if ($pagamenti): foreach ($pagamenti as $pm): ?><option value="<?= pa_esc($pm['codice']) ?>" <?= $pagamentoScelto===$pm['codice']?'selected':'' ?>><?= pa_esc($pm['codice'] . ' - ' . $pm['descrizione']) ?></option><?php endforeach; else: ?><option value="MP05" selected>MP05 - Bonifico</option><option value="MP01">MP01 - Contanti</option><?php endif; ?></select><small class="muted">Da pagamenti.json — va in XML come ModalitaPagamento</small></label>
      </div>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;align-items:center">
      <button type="submit" class="btn btn-p">⬇ Scarica XML FatturaPA</button>
      <a class="btn btn-s" href="fattura_pa.php?doc=<?= urlencode($doc) ?>">Aggiorna anteprima</a>
      <span class="muted">Il file si chiama IT_<?= pa_esc($azPiva) ?>_<?= pa_esc($progressivo) ?>.xml — nome richiesto dallo SdI.</span>
    </div>
  </form>
  <?php endif; ?>
</div></body></html>

<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// --- CONTROLLO LOGIN ---
// Come index.php: serve tecnico_id o user_id in sessione. Fail-closed.
function dashboard_nega_accesso(): void {
    $dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
    while (ob_get_level() > 0) { ob_end_clean(); }
    if ($dest === 'iframe') {
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html><body><script>window.top.location.href="login.php";</script>'
           . '<noscript><a href="login.php" target="_top">Accedi</a></noscript></body></html>';
    } elseif ($dest === 'document' || $dest === '') {
        if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest') {
            http_response_code(401);
            echo 'Sessione scaduta';
        } else {
            header('Location: login.php');
        }
    } else {
        http_response_code(401);
        echo 'Sessione scaduta';
    }
    exit;
}
$__tecnicoLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
if ($__tecnicoLoggato <= 0) { dashboard_nega_accesso(); }

require 'db.php';
require __DIR__ . '/presenza.php';

// L'utente deve esistere ancora nel DB (account eliminato = sessione non valida)
try {
    $__chk = $pdo->prepare("SELECT 1 FROM tecnici WHERE id = :id");
    $__chk->execute([':id' => $__tecnicoLoggato]);
    if (!$__chk->fetchColumn()) {
        $_SESSION = [];
        dashboard_nega_accesso();
    }
} catch (Throwable $e) {
    error_log('Dashboard login check: ' . $e->getMessage());
    dashboard_nega_accesso();
}
require_once __DIR__ . '/lock_intervento.php';
lock_ensure_table($pdo);

// --- CSRF ---
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function verifica_csrf($token) {
    return hash_equals($_SESSION['csrf_token'] ?? '', $token ?? '');
}

// --- GESTIONE BACKUP SICURA ---
function get_pdo_backup_sicuro($pdo_base, $param_db) {
    if (empty($param_db)) return $pdo_base;
    // solo file dentro __DIR__/Backup o __DIR__ con estensione .db
    $baseDir = realpath(__DIR__);
    $backupDir = realpath(__DIR__ . '/Backup');
    $requested = __DIR__ . '/' . $param_db;
    $real = realpath($requested);
    if (!$real) return $pdo_base;
    if (!str_ends_with($real, '.db')) return $pdo_base;
    $insideBase = str_starts_with($real, $baseDir);
    $insideBackup = $backupDir && str_starts_with($real, $backupDir);
    if (!($insideBase || $insideBackup)) return $pdo_base;
    try {
        $pdo2 = new PDO("sqlite:" . $real);
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo2->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo2->exec("PRAGMA foreign_keys = ON;");
        $_SESSION['db_in_uso'] = $real;
        return $pdo2;
    } catch (Exception $e) {
        return $pdo_base;
    }
}
$db_param = $_GET['db'] ?? null;
if ($db_param) {
    $pdo = get_pdo_backup_sicuro($pdo, $db_param);
} elseif (!empty($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) {
    $pdo = get_pdo_backup_sicuro($pdo, str_replace(__DIR__ . '/', '', $_SESSION['db_in_uso']));
}
$pdo->exec("PRAGMA foreign_keys = ON;");

$prefill_data    = $_GET['data_nuovo'] ?? date('Y-m-d\TH:i');
$prefill_cliente = $_GET['cliente_id'] ?? '';
$prefill_note    = $_GET['note'] ?? '';

// --- LOGICA POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifica_csrf($_POST['csrf_token'] ?? '')) {
        die("Token CSRF non valido");
    }
    $da_fatturare     = isset($_POST['da_fatturare']) ? 1 : 0;
    $ore_da_fatturare = isset($_POST['ore_da_fatturare']) ? floatval($_POST['ore_da_fatturare']) : 0.0;
    $costo            = isset($_POST['costo']) ? floatval($_POST['costo']) : 0.0; 
    $data_intervento  = $_POST['data_intervento'] ?? date('Y-m-d H:i:s');
    $azione           = $_POST['azione'] ?? '';
    $accettatore      = trim($_POST['accettatore'] ?? '');
    $accettatore = $accettatore !== '' ? $accettatore : null;
    $stato            = intval($_POST['stato'] ?? 0);

    if ($stato === 1 || $stato === 5) {
        $data_chiusura = !empty($_POST['data_chiusura']) ? $_POST['data_chiusura'] : date('Y-m-d H:i:s');
    } else {
        $data_chiusura = null;
    }

    // Upload sicuro
    $uploadPath = null;
    $dir = __DIR__ . '/uploads/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    // .htaccess per bloccare esecuzione php
    $htaccess = $dir . '.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "php_flag engine off\n<FilesMatch \"\\.php.*$\">\nDeny from all\n</FilesMatch>\n");
    }

    $allowedExt = ['jpg','jpeg','png','gif','pdf','webp'];
    $allowedMime = ['image/jpeg','image/png','image/gif','application/pdf','image/webp'];

    $fileTarget = null;
    if (isset($_FILES['allegato']) && $_FILES['allegato']['error'] === UPLOAD_ERR_OK) {
        $fileTarget = $_FILES['allegato'];
    } elseif (isset($_FILES['scansione']) && $_FILES['scansione']['error'] === UPLOAD_ERR_OK) {
        $fileTarget = $_FILES['scansione'];
    }

    if ($fileTarget) {
        $ext = strtolower(pathinfo($fileTarget['name'], PATHINFO_EXTENSION));
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $fileTarget['tmp_name']);
        finfo_close($finfo);
        if (in_array($ext, $allowedExt) && in_array($mime, $allowedMime)) {
            $uploadPath = 'uploads/doc_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            move_uploaded_file($fileTarget['tmp_name'], __DIR__ . '/' . $uploadPath);
        }
    } elseif (!empty($_POST['scansione_base64'])) {
        $base64_string = $_POST['scansione_base64'];
        $parts = explode(',', $base64_string);
        if (count($parts) == 2 && str_starts_with($parts[0], 'data:image')) {
            $data = base64_decode($parts[1], true);
            if ($data !== false && strlen($data) < 10*1024*1024) { // max 10MB
                $uploadPath = 'uploads/doc_scanpc_' . time() . '_' . bin2hex(random_bytes(6)) . '.jpg';
                file_put_contents(__DIR__ . '/' . $uploadPath, $data);
            }
        }
    }

    $cliente_id = intval($_POST['cliente_id'] ?? 0);
    if ($cliente_id <= 0) {
        // evita inserimenti senza cliente
        header("Location: dashboard.php?err=cliente");
        exit;
    }

    if ($azione === 'modifica') {
        $id = intval($_POST['id_intervento']);
        // --- LOCK CHECK MODIFICA DASHBOARD ---
        $lock_token_mod = $_POST['lock_token'] ?? '';
        if (!lock_verifica_per_scrittura($pdo, $id, $lock_token_mod)) {
            $lockInfoMod = lock_get($pdo, $id);
            $msgLock = 'Intervento #' . $id . ' BLOCCATO da ' . ($lockInfoMod['pagina'] ?? 'altro utente') . ' (IP ' . ($lockInfoMod['ip'] ?? '') . ') - Modifica negata.';
            die('<div style="background:#fef2f2;border:2px solid #dc2626;border-radius:12px;padding:20px;margin:20px;font-family:sans-serif"><h2 style="color:#dc2626">⛔ '.$msgLock.'</h2><p><a href="javascript:history.back()" style="display:inline-block;background:#dc2626;color:white;padding:10px 18px;border-radius:8px;text-decoration:none;margin-top:10px">Indietro</a></p></div>');
        }

        // SENIOR: blocco revisione asset - recupera nota esistente + limitazioni note/asset
        $existing = null;
        $isRevisioneEsistente = false;
        $oldNote = '';
        try {
            $stmtOld = $pdo->prepare("SELECT note FROM interventi WHERE id = ?");
            $stmtOld->execute([$id]);
            $existing = $stmtOld->fetch(PDO::FETCH_ASSOC);
            $oldNote = $existing['note'] ?? '';
            $isRevisioneEsistente = stripos($oldNote, 'revisione asset') !== false;
        } catch(Exception $e) {}
        // Se è revisione asset, le note esistenti non sono modificabili: solo append
        $newNoteInput = trim($_POST['note'] ?? '');
        if ($isRevisioneEsistente) {
            if ($newNoteInput === '' || $newNoteInput === $oldNote) {
                $newNoteInput = $oldNote;
            } else {
                if (strpos($newNoteInput, $oldNote) !== 0) {
                    if (strlen($newNoteInput) < strlen($oldNote)) {
                        $newNoteInput = $oldNote;
                    } else {
                        $newNoteInput = $oldNote . "\n" . $newNoteInput;
                    }
                }
            }
        }
        // Costruisci UPDATE compatibile con DB vecchi e nuovi
        $hasUpdatedAt = false;
        try {
            $cols = $pdo->query("PRAGMA table_info(interventi)")->fetchAll(PDO::FETCH_ASSOC);
            $colNames = array_column($cols, 'name');
            $hasUpdatedAt = in_array('updated_at', $colNames);
        } catch(Exception $e) {}
        if ($hasUpdatedAt) {
            $sql = "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?, updated_at=CURRENT_TIMESTAMP";
        } else {
            $sql = "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?";
        }
        $params = [$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, $newNoteInput, $da_fatturare, $ore_da_fatturare, $data_intervento, $costo, $data_chiusura];
        if ($uploadPath) { $sql .= ", allegato_path=?"; $params[] = $uploadPath; }
        $sql .= " WHERE id=?"; $params[] = $id;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        // Senior: gestione asset collegati - BLOCCATA se revisione asset (mantieni esistenti)
        if (!$isRevisioneEsistente) {
            $asset_ids_mod = $_POST['asset_ids'] ?? [];
            $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id]);
            if (!empty($asset_ids_mod) && is_array($asset_ids_mod)) {
                $stmt_link = $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)");
                foreach ($asset_ids_mod as $aid) {
                    $aid = intval($aid);
                    if ($aid > 0) $stmt_link->execute([$id, $aid]);
                }
            }
        }
        // SENIOR: se nota contiene 'revisione asset', aggiorna appuntamento + revisione asset
        try {
            $notaPerAppuntamento = $newNoteInput;
            if (stripos($notaPerAppuntamento, 'revisione asset') !== false) {
                // --- MAPPA APPUNTAMENTO (tutti gli stati) ---
                $mappaAppuntamento = [
                    3 => 0, // Annullato -> 0
                    1 => 0, // Risolto -> 0
                    5 => 0, // Fatturato -> 0
                    4 => 0, // Rimandato -> 0
                    2 => 1, // Sospeso -> 1
                    0 => 1  // Aperto -> 1
                ];
                if (array_key_exists($stato, $mappaAppuntamento)) {
                    $nuovoAppuntamento = $mappaAppuntamento[$stato];
                    $stmtAssets = $pdo->prepare("SELECT asset_id FROM interventi_asset WHERE intervento_id = ?");
                    $stmtAssets->execute([$id]);
                    $linkedAssetIds = $stmtAssets->fetchAll(PDO::FETCH_COLUMN);
                    if (!empty($linkedAssetIds)) {
                        $hasAppuntamento = false;
                        try {
                            $colsAsset = $pdo->query("PRAGMA table_info(asset)")->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($colsAsset as $c) { if (strtolower($c['name']) === 'appuntamento') { $hasAppuntamento = true; break; } }
                        } catch(Exception $e) {}
                        if ($hasAppuntamento) {
                            $stmtUpd = $pdo->prepare("UPDATE asset SET appuntamento = ? WHERE id = ?");
                            foreach ($linkedAssetIds as $aidUpd) {
                                $aidUpd = intval($aidUpd);
                                if ($aidUpd > 0) { $stmtUpd->execute([$nuovoAppuntamento, $aidUpd]); }
                            }
                        }
                    }
                }
                // --- NUOVA LOGICA: REVISIONE DATA quando stato = Risolto(1) o Fatturato(5) ---
                if (in_array($stato, [1,5], true)) {
                    $stmtAssets2 = $pdo->prepare("SELECT asset_id FROM interventi_asset WHERE intervento_id = ?");
                    $stmtAssets2->execute([$id]);
                    $linkedAssetIds2 = $stmtAssets2->fetchAll(PDO::FETCH_COLUMN);
                    if (!empty($linkedAssetIds2)) {
                        // detect colonne asset per revisione
                        $colNamesAsset = [];
                        $colMap = [];
                        try {
                            $colsAsset = $pdo->query("PRAGMA table_info(asset)")->fetchAll(PDO::FETCH_ASSOC);
                            foreach ($colsAsset as $c) { $colNamesAsset[strtolower($c['name'])] = $c['name']; }
                        } catch(Exception $e) {}
                        // possibili nomi campo data revisione
                        $candidatesRevisione = ['data_revisione','revisione','data_prossima_revisione','prossima_revisione','ultima_revisione','data_ultima_revisione'];
                        $candidatesPeriodicita = ['periodicita','periodicita_mesi','mesi_periodicita','periodo'];
                        $colRevisione = null;
                        foreach ($candidatesRevisione as $cand) { if (isset($colNamesAsset[$cand])) { $colRevisione = $colNamesAsset[$cand]; break; } }
                        $colPeriodicita = null;
                        foreach ($candidatesPeriodicita as $cand) { if (isset($colNamesAsset[$cand])) { $colPeriodicita = $colNamesAsset[$cand]; break; } }
                        if ($colRevisione && $colPeriodicita) {
                            foreach ($linkedAssetIds2 as $aidRev) {
                                $aidRev = intval($aidRev);
                                if ($aidRev <= 0) continue;
                                try {
                                    $stmtOne = $pdo->prepare("SELECT * FROM asset WHERE id = ?");
                                    $stmtOne->execute([$aidRev]);
                                    $assetRow = $stmtOne->fetch(PDO::FETCH_ASSOC);
                                    if (!$assetRow) continue;
                                    $oldRevDateStr = $assetRow[$colRevisione] ?? null;
                                    $periodicitaVal = intval($assetRow[$colPeriodicita] ?? 0);
                                    if ($periodicitaVal <= 0) continue;
                                    $baseDate = null;
                                    if (!empty($oldRevDateStr)) {
                                        try { $baseDate = new DateTime($oldRevDateStr); } catch(Exception $e) { $baseDate = null; }
                                    }
                                    if (!$baseDate) {
                                        // fallback a data intervento o oggi
                                        try { $baseDate = new DateTime($data_intervento); } catch(Exception $e) { $baseDate = new DateTime(); }
                                    }
                                    $baseDate->modify("+{$periodicitaVal} months");
                                    $newRevDate = $baseDate->format('Y-m-d H:i:s');
                                    // se colonna è DATE solo, format Y-m-d
                                    if (strlen($oldRevDateStr ?? '') === 10) { $newRevDate = $baseDate->format('Y-m-d'); }
                                    $stmtUpdRev = $pdo->prepare("UPDATE asset SET {$colRevisione} = ? WHERE id = ?");
                                    $stmtUpdRev->execute([$newRevDate, $aidRev]);
                                } catch(Exception $e) {
                                    error_log("Errore update revisione asset {$aidRev}: ".$e->getMessage());
                                }
                            }
                        }
                    }
                }
            }
        } catch(Exception $e) {
            error_log("Errore aggiornamento appuntamento/revisione asset: " . $e->getMessage());
        }

        // --- LOCK RELEASE DOPO MODIFICA DASHBOARD ---
        try { lock_release($pdo, $id, $lock_token_mod); } catch(Exception $e) {}
    } elseif ($azione === 'elimina') {
        $id_del = intval($_POST['id_intervento']);
        // --- LOCK CHECK ELIMINA DASHBOARD ---
        $lock_token_del = $_POST['lock_token'] ?? '';
        if (!lock_verifica_per_scrittura($pdo, $id_del, $lock_token_del)) {
            $lockInfoDel = lock_get($pdo, $id_del);
            $msgLock = 'Intervento #' . $id_del . ' BLOCCATO da ' . ($lockInfoDel['pagina'] ?? 'altro utente') . ' (IP ' . ($lockInfoDel['ip'] ?? '') . ') - Eliminazione negata.';
            die('<div style="background:#fef2f2;border:2px solid #dc2626;border-radius:12px;padding:20px;margin:20px;font-family:sans-serif"><h2 style="color:#dc2626">⛔ '.$msgLock.'</h2><p><a href="javascript:history.back()" style="display:inline-block;background:#dc2626;color:white;padding:10px 18px;border-radius:8px;text-decoration:none;margin-top:10px">Indietro</a></p></div>');
        }
        $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id_del]);
        $pdo->prepare("DELETE FROM interventi WHERE id=?")->execute([$id_del]);
        // --- LOCK RELEASE DOPO ELIMINA ---
        try { lock_release($pdo, $id_del, $lock_token_del); } catch(Exception $e) {}
    } else {
        $stmt = $pdo->prepare("INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore_da_fatturare, data_intervento, data_chiusura, costo, allegato_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, trim($_POST['note']), $da_fatturare, $ore_da_fatturare, $data_intervento, $data_chiusura, $costo, $uploadPath]);
        $new_id = $pdo->lastInsertId();
        $asset_ids = $_POST['asset_ids'] ?? [];
        if (!empty($asset_ids) && is_array($asset_ids)) {
            $stmt_link = $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)");
            foreach ($asset_ids as $aid) {
                $aid = intval($aid);
                if ($aid > 0) $stmt_link->execute([$new_id, $aid]);
            }
        }
    }
    
    // Redirect pulito senza REQUEST_URI (evita duplicazione query)
    $qs = $_GET;
    unset($qs['data_nuovo'], $qs['cliente_id'], $qs['note']);
    $redirect = 'dashboard.php' . (!empty($qs) ? '?' . http_build_query($qs) : '');
    header("Location: " . $redirect);
    exit; 
}

// RECUPERO DATI E FILTRI
$clienti  = $pdo->query("SELECT id, codice, ragione_sociale, email FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();
$tecnici  = $pdo->query("SELECT * FROM tecnici ORDER BY nome ASC")->fetchAll();
$servizi  = $pdo->query("SELECT * FROM servizi ORDER BY nome_servizio ASC")->fetchAll();
$tipi     = $pdo->query("SELECT * FROM tipi_intervento ORDER BY tipo ASC")->fetchAll();
$asset_all = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id WHERE COALESCE(a.attivo,1) = 1 ORDER BY c.ragione_sociale ASC, a.descrizione ASC")->fetchAll();
$asset_all_tutti = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id ORDER BY c.ragione_sociale ASC, a.descrizione ASC")->fetchAll();
$interventi_asset_raw = [];
try {
    $interventi_asset_raw = $pdo->query("SELECT ia.intervento_id, ia.asset_id, a.descrizione, a.codice FROM interventi_asset ia LEFT JOIN asset a ON ia.asset_id = a.id")->fetchAll();
} catch(Exception $e) {}
$map_intervento_asset = [];
foreach ($interventi_asset_raw as $r) {
    $map_intervento_asset[$r['intervento_id']][] = $r['asset_id'];
}


$filtro_stato    = $_GET['filtro_stato'] ?? 'attivi';
$filtro_tecnico  = $_GET['filtro_tecnico'] ?? 'tutti';
$filtro_fattura  = $_GET['filtro_fattura'] ?? 'tutti';

$param_db = isset($_GET['db']) ? '&db=' . urlencode($_GET['db']) : '';

$where_parts = []; $params = [];

if ($filtro_stato === 'attivi') { $where_parts[] = "(i.risolto = 0 OR i.risolto = 2)"; }
elseif ($filtro_stato === 'aperti') { $where_parts[] = "i.risolto = 0"; }
elseif ($filtro_stato === 'sospesi') { $where_parts[] = "i.risolto = 2"; }
elseif ($filtro_stato === 'risolti') { $where_parts[] = "i.risolto = 1"; }
elseif ($filtro_stato === 'annullati') { $where_parts[] = "i.risolto = 3"; }
elseif ($filtro_stato === 'rimandati') { $where_parts[] = "i.risolto = 4"; }
elseif ($filtro_stato === 'fatturati') { $where_parts[] = "i.risolto = 5"; }

if ($filtro_tecnico !== 'tutti') { $where_parts[] = "i.tecnico_id = ?"; $params[] = intval($filtro_tecnico); }

if ($filtro_fattura === 'si') { $where_parts[] = "i.da_fatturare = 1"; }
elseif ($filtro_fattura === 'no') { $where_parts[] = "i.da_fatturare = 0"; }

$where_clause = !empty($where_parts) ? "WHERE " . implode(" AND ", $where_parts) : "";
// Paginazione configurabile - permette più di 200 righe
$limit_param = $_GET['limit'] ?? '200';
if ($limit_param === 'tutti' || $limit_param === 'all') {
    $limit = 5000; // limite massimo di sicurezza
    $limit_sql = "";
    $limit_label = "tutte";
} else {
    $limit = intval($limit_param);
    if ($limit < 50) $limit = 50;
    if ($limit > 5000) $limit = 5000;
    $limit_sql = " LIMIT $limit";
    $limit_label = $limit;
}
$interventi = $pdo->prepare("SELECT i.*, c.ragione_sociale AS cliente, t.nome AS tecnico, s.nome_servizio AS servizio, ti.tipo,
    (SELECT GROUP_CONCAT(a.descrizione || ' [' || COALESCE(a.codice,'') || ']', ', ') FROM interventi_asset ia JOIN asset a ON ia.asset_id = a.id WHERE ia.intervento_id = i.id) as asset_list,
    (SELECT GROUP_CONCAT(ia.asset_id) FROM interventi_asset ia WHERE ia.intervento_id = i.id) as asset_ids_csv
    FROM interventi i LEFT JOIN clienti c ON i.cliente_id = c.id LEFT JOIN tecnici t ON i.tecnico_id = t.id LEFT JOIN servizi s ON i.servizio_id = s.id LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id $where_clause ORDER BY i.data_intervento DESC$limit_sql");
$interventi->execute($params);
$interventi = $interventi->fetchAll();

// --- CHAT TECNICI: conteggio messaggi per intervento (surgicale, non tocca logiche esistenti) ---
$chat_counts = [];
try {
    // ensure tabella chat esista anche su vecchi DB che non hanno ancora eseguito migrazione db.php
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS interventi_chat (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            intervento_id INTEGER NOT NULL,
            data_messaggio DATETIME DEFAULT CURRENT_TIMESTAMP,
            tecnico_id INTEGER,
            messaggio TEXT NOT NULL,
            tipo TEXT DEFAULT 'nota',
            priorita TEXT DEFAULT 'normale',
            allegato_path TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE SET NULL
        );
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_intervento ON interventi_chat(intervento_id, data_messaggio DESC);");
    $stmtChatCnt = $pdo->query("SELECT intervento_id, COUNT(*) as cnt FROM interventi_chat GROUP BY intervento_id");
    foreach ($stmtChatCnt->fetchAll() as $rc) { $chat_counts[(int)$rc['intervento_id']] = (int)$rc['cnt']; }
} catch (Exception $e) { error_log("chat counts: ".$e->getMessage()); $chat_counts = []; }

function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function esc_attr($s){ return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Assistenza</title>
    <script src="https://cdn.asprise.com/scannerjs/scanner.js"></script>
        <script>window.addEventListener('unhandledrejection', function(e){ var m=''; try{ m=(e.reason && (e.reason.message||e.reason.toString()))||''; }catch(_){} if(m.indexOf('A listener indicated')!==-1||m.indexOf('message channel closed')!==-1){ e.preventDefault(); } });</script>
<style>
        body { margin: 0; padding: 10px; font-family: Arial, sans-serif; background: #f4f6f9; color: #333; height: 100vh; height: 100dvh; box-sizing: border-box; display: flex; flex-direction: column; gap: 6px; overflow: hidden; }
        .modal { display: none; position: fixed; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); align-items: center; justify-content: center; padding: 10px; overflow-y: auto; box-sizing: border-box; }
        #finestraModifica { z-index: 10012 !important; }
        #modalAsset { z-index: 10014 !important; }
        #modalScadenze { z-index: 10015 !important; }
        #modalManuale { z-index: 10016 !important; }
        .modal-content { background-color: #fff; padding: 15px; border-radius: 8px; width: 95%; max-width: 550px; max-height: 90vh; box-sizing: border-box; position: relative; margin: auto; display: flex; flex-direction: column; }
        #modalAsset .modal-content, #modalScadenze .modal-content { max-width: 1000px; width: 95%; }
        #form_modal { display: flex; flex-direction: column; flex-grow: 1; overflow: hidden; }
        .modal-scrollable { overflow-y: auto; overflow-x: hidden; padding-bottom: 15px; flex-grow: 1; min-height: 150px; max-height: calc(90vh - 120px); }
        .btn-nuovo-mobile { display: block; background-color: #007bff; color: white; padding: 12px; border: none; border-radius: 4px; font-size: 14px; font-weight: bold; cursor: pointer; text-align: center; width: 100%; box-sizing: border-box; text-transform: uppercase; }
        .btn-nuovo-mobile:hover { background-color: #0056b3; }
        .close-nuovo { float: right; font-size: 28px; font-weight: bold; cursor: pointer; color: #aaa; line-height: 20px; }
        .close-nuovo:hover { color: #000; }

                /* SENIOR FIX MODALE - SCROLLABILE GARANTITO SU MONITOR PICCOLI - FINAL V3 */
        .modal-nuovo-overlay{
            position:fixed; inset:0; z-index:10002;
            background:rgba(15,23,42,0.65); backdrop-filter:blur(6px);
            display:none; 
            overflow-y:auto !important; 
            overflow-x:hidden;
            padding:12px;
            align-items:flex-start; 
            justify-content:center;
            box-sizing:border-box;
            height:100vh;
            height:100dvh;
            -webkit-overflow-scrolling:touch;
        }
        .modal-nuovo-overlay.show{ 
            display:block !important; 
            overflow-y:auto !important;
        }
        .modal-nuovo-content{
            background:#eaf6ff; 
            width:98%; 
            max-width:1200px;
            border-radius:16px; 
            border:1.5px solid #7dd3fc;
            box-shadow:0 20px 50px rgba(0,0,0,0.3);
            margin:10px auto; 
            max-height:none;
            height:auto;
            overflow:visible;
            display:block;
        }
        .modal-nuovo-inner{
            background:#f8fcff; 
            padding:18px;
            overflow:visible;
            overflow-x:hidden;
            display:block;
            -webkit-overflow-scrolling:touch;
            max-height:none;
            min-height:0;
        }
        @media (min-width: 768px) {
            .modal-nuovo-overlay.show { display:flex !important; align-items:flex-start !important; justify-content:center !important; }
            .modal-nuovo-content {
                display:flex !important;
                flex-direction:column !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overflow:hidden !important;
                margin:12px auto !important;
            }
            .modal-nuovo-inner {
                flex:1 1 auto !important;
                overflow-y:auto !important;
                overflow-x:hidden !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overscroll-behavior:contain !important;
            }
        }
        @media (max-height: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { margin:8px auto !important; max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow-y:auto !important; }
        }
        @media (max-height: 768px) {
            .modal-nuovo-overlay { padding:6px !important; }
            .modal-nuovo-content { margin:6px auto !important; border-radius:12px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { padding:14px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow-y:auto !important; }
        }
        @media (max-height: 600px) {
            .modal-nuovo-overlay { padding:4px !important; }
            .modal-nuovo-content { margin:4px auto !important; border-radius:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; }
            .modal-nuovo-inner { padding:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; overflow-y:auto !important; }
        }
        @media (max-height: 500px) {
            .modal-nuovo-content { width:100% !important; border-radius:0 !important; margin:0 auto !important; max-height:100vh !important; max-height:100dvh !important; }
            .modal-nuovo-inner { padding:8px !important; }
        }
        @media (max-width: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { width:98% !important; max-width:100% !important; }
        }
        /* SENIOR: Modale modifica scrollabile su tablet 10" e monitor piccoli */
        #finestraModifica.modal { 
            overflow-y:auto !important; 
            -webkit-overflow-scrolling:touch !important; 
            padding:10px !important; 
            align-items:flex-start !important;
            justify-content:center !important;
        }
        #finestraModifica .modal-content { 
            max-height:calc(100vh - 20px) !important; 
            max-height:calc(100dvh - 20px) !important; 
            overflow:hidden !important; 
            display:flex !important; 
            flex-direction:column !important; 
            margin:10px auto !important;
        }
        #finestraModifica .modal-scrollable { 
            flex:1 1 auto !important; 
            overflow-y:auto !important; 
            overflow-x:hidden !important; 
            max-height:calc(100vh - 120px) !important; 
            max-height:calc(100dvh - 120px) !important; 
            -webkit-overflow-scrolling:touch !important;
            overscroll-behavior:contain !important;
        }
        @media (max-width: 1024px) {
            .modal-nuovo-overlay { 
                padding:8px !important; 
                align-items:flex-start !important; 
                overflow-y:auto !important;
                height:100vh !important;
                height:100dvh !important;
            }
            .modal-nuovo-overlay.show { 
                display:block !important; 
                overflow-y:auto !important; 
            }
            .modal-nuovo-content { 
                max-height:none !important; 
                height:auto !important; 
                overflow:visible !important; 
                display:block !important;
                margin:8px auto !important;
            }
            .modal-nuovo-inner { 
                max-height:none !important; 
                overflow:visible !important; 
                display:block !important;
            }
        }
        @media (min-width: 768px) and (max-width: 1024px) {
            .modal-nuovo-overlay.show { display:flex !important; }
            .modal-nuovo-content { 
                display:flex !important; 
                flex-direction:column !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important; 
                overflow:hidden !important;
            }
            .modal-nuovo-inner { 
                flex:1 1 auto !important; 
                overflow-y:auto !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important;
            }
            #finestraModifica .modal-content { max-height:calc(100vh - 16px) !important; }
            #finestraModifica .modal-scrollable { max-height:calc(100vh - 100px) !important; }
        }
        /* Mobile - modale variazione pulsanti più piccoli */
        @media (max-width: 767px) {
            #finestraModifica .modal-actions { gap:6px !important; padding:8px !important; }
            #finestraModifica .modal-actions button { 
                min-height:36px !important; 
                height:36px !important; 
                font-size:12px !important; 
                padding:6px 10px !important;
                border-radius:6px !important;
            }
            #finestraModifica .modal-actions div { gap:6px !important; }
            #finestraModifica .modal-actions div button { 
                min-height:34px !important; 
                height:34px !important; 
                font-size:11px !important; 
            }
        }
        
        /* SENIOR: Mobile nuovo intervento pulsanti più piccoli - Annulla, Salva, Stampa, Invia Mail */
        @media (max-width: 767px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
                line-height: 1.2 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 8px !important;
                gap: 6px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 60px !important;
                max-height: 100px !important;
            }
        }
        @media (max-width: 480px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            #modalNuovoIntervento .fg-finale div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }
        /* Modale modifica mobile - pulsanti ancora più piccoli come richiesto */
        @media (max-width: 767px) {
            #finestraModifica .modal-actions button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 5px 8px !important;
                border-radius: 5px !important;
            }
            #finestraModifica .modal-actions div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 4px 6px !important;
            }
            #finestraModifica .modal-actions {
                gap: 4px !important;
                padding: 6px !important;
            }
        }
        @media (max-width: 480px) {
            #finestraModifica .modal-actions button {
                min-height: 28px !important;
                height: 28px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }

        @media (max-width: 480px) {
            #finestraModifica .modal-actions button { 
                min-height:32px !important; 
                height:32px !important; 
                font-size:11px !important; 
                padding:4px 8px !important;
            }
        }
        /* Pulsanti righe più piccoli - desktop e mobile */
        .btn-righe { padding:2px 6px !important; font-size:9px !important; line-height:1.2 !important; min-height:22px !important; border-radius:4px !important; font-weight:700 !important; }
        @media (max-width: 767px) { .btn-righe { padding:2px 5px !important; font-size:8px !important; min-height:20px !important; } }

        /* SENIOR FIX TABLET 9" IN POI - SCROLLABILE GARANTITO - 2026 */
        @media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }
        @media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }
        @media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }
        /* Fix specifico iPad 9", 10", Air, Mini - 810px, 820px width */
        @media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }

        .modal-nuovo-inner h2{ border-bottom:2px solid #bae6fd; padding-bottom:8px; margin:0 0 15px 0; }
        body.modal-open{ overflow:hidden !important; }
        .container-superiore{ display:none; }
        .container-superiore.attivo{
            display:block !important; position:static !important;
            width:100% !important; height:auto !important;
            background:transparent !important; padding:0 !important;
            overflow:visible !important; z-index:auto !important;
        }

        .form-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
        .form-group { display: flex; flex-direction: column; }
        label { font-weight: bold; margin-bottom: 4px; font-size: 13px; }
        input, select, textarea { padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 14px; background: #fff; box-sizing: border-box; width: 100%; }
        input[type="checkbox"] { transform: scale(1.2); width: auto; cursor: pointer; }
        input[type="number"] { width: 80px; text-align: center; }
        h2 { margin: 0 0 15px 0; font-size: 18px; color: #0056b3; }
        h3 { margin: 0 0 10px 0; font-size: 15px; }
        button { background-color: #28a745; color: white; padding: 12px 20px; border: none; border-radius: 4px; cursor: pointer; font-size: 14px; font-weight: bold; width: 100%; }
        button:hover { background-color: #218838; }
        .btn-chiudi-mobile { display: block; background-color: #6c757d; }
        .btn-chiudi-desktop { display: none; background-color: #6c757d; }
        .btn-scanner { display: inline-block; background-color: #6f42c1; font-size: 10px; padding: 4px 8px; margin-top: 4px; border-radius: 3px; border: none; color: white; cursor: pointer; font-weight: bold; width:auto; }
        .btn-scanner:hover { background-color: #59339d; }
        .filtri-box { display: none; margin-bottom: 15px; padding: 10px; background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 6px; }
        .filtri-box.mostra { display: block; }
        .btn-toggle-filtri { background: #6c757d; color: white; border: none; padding: 8px 12px; border-radius: 4px; cursor: pointer; font-size: 13px; width: max-content; }
        /* SENIOR: badge filtri attivi accanto a Storico - visibili solo a filtri chiusi */
        #filtri-attivi-inline{ display:none; align-items:center; gap:6px; flex-wrap:wrap; margin-left:10px; vertical-align:middle; }
        .badge-filtro-attivo{ display:inline-flex; align-items:center; background:linear-gradient(90deg,#0d3b66,#1d4e89); color:#fff; font-size:10px; font-weight:700; padding:4px 9px; border-radius:12px; letter-spacing:.2px; box-shadow:0 1px 3px rgba(0,0,0,.15); white-space:nowrap; pointer-events:none; }
        .badge-filtro-attivo.stato{ background:linear-gradient(90deg,#007bff,#4da3ff); }
        .badge-filtro-attivo.fatt-si{ background:linear-gradient(90deg,#28a745,#34ce57); }
        .badge-filtro-attivo.fatt-no{ background:linear-gradient(90deg,#6c757d,#8a95a2); }
        .badge-filtro-attivo.search{ background:linear-gradient(90deg,#6f42c1,#8a63d2); }
        .filtri-riga { display: flex; flex-direction: column; gap: 10px; }
        .filtro-gruppo { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; font-size: 13px; width: 100%; }
        .btn-filtro { padding: 6px 10px; text-decoration: none; color: #495057; background: #fff; border: 1px solid #ced4da; border-radius: 4px; font-size: 11px; font-weight: bold; cursor: pointer; }
        .btn-filtro.active { background: #007bff; color: white; border-color: #007bff; }
        .sezione-storico { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; overflow: hidden; background: rgba(255, 255, 255, 0.95); padding: 12px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        .tabella-scroll-container { overflow-x: auto; overflow-y: auto; flex: 1 1 auto; min-height: 0; border: 1px solid #dee2e6; border-radius: 4px; }
        table { width: 100%; border-collapse: collapse; min-width: 950px; }
        th, td { border: 1px solid #dee2e6; padding: 10px; text-align: left; font-size: 13px; }
        th { background: linear-gradient(to right, #007bff, #4da3ff); color: white; position: sticky; top: 0; z-index: 10; }
        tr:nth-child(even) { background-color: #f8f9fa; }
        .close-modal { position: absolute; top: 10px; right: 15px; font-size: 24px; cursor: pointer; color: #aaa; z-index: 100; }
        .modal-actions { display: flex; gap: 8px; padding-top: 15px; border-top: 1px solid #eee; position: sticky; bottom: 0; background: #fff; flex-wrap: wrap; }
        .modal-actions button { flex: 1 1 auto; min-width: 90px; }
        /* PULSANTI ASSET E SCADENZE - ingranditi di poco */
        .btn-asset { background: #17a2b8; padding: 3px 8px; font-size: 10px; cursor: pointer; color: white; border: none; border-radius: 3px; margin-top: 3px; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; font-weight:700; text-transform:uppercase; }
        .btn-scadenze { background: #ffc107; color: #000; padding: 3px 8px; font-size: 10px; cursor: pointer; border: none; border-radius: 3px; margin-top: 3px; font-weight: 700; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; text-transform:uppercase; }
        .scan-status { font-size: 11px; color: #28a745; display: none; font-weight: bold; margin-top: 5px; }
        .riga-cliccabile { cursor: pointer; }
        .riga-cliccabile:hover { background-color: #d1ecf1 !important; }
        /* SENIOR: evidenzia righe con 'revisione asset' in note - fucsia */
        .riga-revisione-asset, .riga-revisione-asset td { 
            background: linear-gradient(180deg, #c026d3 0%, #d946ef 15%, #e879f9 30%, #f0abfc 55%, #fae8ff 80%, #ffffff 100%) !important; 
            background-color: #f5d0fe !important;
            color: #4a044a !important; 
            font-weight: 600 !important;
            border-bottom: 1px solid #f0abfc !important;
        }
        .riga-revisione-asset:hover, .riga-revisione-asset:hover td { 
            background: linear-gradient(180deg, #a21caf 0%, #c026d3 20%, #d946ef 40%, #e879f9 65%, #f5d0fe 85%, #fdf4ff 100%) !important; 
            color: #4a044a !important; 
        }
        .riga-revisione-asset .cell-note, .riga-revisione-asset .btn-asset, .riga-revisione-asset .btn-scadenze { color: #fff !important; }
        #filtro_rapido { max-width: 250px; padding: 8px; border: 1px solid #ced4da; border-radius: 4px; font-size: 13px; margin-left: 10px; }

        /* DESKTOP - ALLINEA DATA E CLIENTE */
        @media (min-width: 768px) {
            body { padding: 15px; }
            .btn-nuovo-mobile { display: none; }
            .close-nuovo { display: block; }
            .mobile-sec-title { display:none !important; }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: repeat(12, 1fr);
                gap:12px;
                align-items:end;
            }
            /* RIGA 1: Data e Cliente allineati */
            #modalNuovoIntervento .fg-data { grid-column: 1 / 4; }
            #modalNuovoIntervento .fg-cliente { grid-column: 4 / 13; display:flex; flex-direction:column; justify-content:flex-end; }
            #modalNuovoIntervento .fg-cliente label { margin-bottom:4px; }
            #modalNuovoIntervento .fg-data input, #modalNuovoIntervento .fg-cliente input { height:42px; }

            /* RIGA 2: Accettatore a sinistra Tecnico */
            #modalNuovoIntervento .fg-accettatore { grid-column: 1 / 5; }
            #modalNuovoIntervento .fg-tecnico { grid-column: 5 / 9; }
            #modalNuovoIntervento .fg-servizio { grid-column: 9 / 13; }

            /* RIGA 3: Modalita + Stato + Ore + Costo + Fattura */
            #modalNuovoIntervento .fg-dettagli {
                grid-column: 1 / 13;
                background:#ffffff;
                border:1.5px solid #e2e8f0;
                border-radius:10px;
                padding:12px;
                display:flex;
                flex-direction:row;
                gap:12px;
                align-items:flex-end;
                flex-wrap:nowrap;
            }
            #modalNuovoIntervento .fg-dettagli .det-col { flex:1; display:flex; flex-direction:column; gap:4px; min-width:0; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-costo { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-fattura { flex:0 0 90px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px; height:42px; }

            #modalNuovoIntervento .fg-finale { grid-column: 1 / 13; }

            .btn-chiudi-mobile { display: none; }
            .btn-chiudi-desktop { display: block; }
            .modal-content { max-height: 95vh; padding: 20px; }
            .modal-scrollable { max-height: 80vh; }
        }

        /* MOBILE OTTIMIZZATA - scrollabile, compatta, senza descrizioni */
        .mobile-sec-title{ display:none !important; }

        /* Scrollbar custom per modale */
        .modal-nuovo-inner::-webkit-scrollbar{ width:6px; }
        .modal-nuovo-inner::-webkit-scrollbar-thumb{ background:#7dd3fc; border-radius:10px; }
        .modal-nuovo-inner::-webkit-scrollbar-track{ background:#f1f5f9; }

                @media (max-width: 767px){
            .btn-nuovo-mobile{ display:none !important; }
            .header-azioni{ flex-wrap:nowrap !important; padding:8px 10px !important; gap:8px !important; justify-content:space-between !important; overflow:hidden !important; box-sizing:border-box !important; }
            .header-azioni h2{ font-size:14px !important; flex:0 1 auto !important; margin-right:auto !important; }
            .header-azioni-btns{ flex-wrap:nowrap !important; gap:6px !important; flex:0 0 auto !important; margin-left:auto !important; justify-content:flex-end !important; max-width:100% !important; box-sizing:border-box !important; }
            .btn-header-nuovo, .btn-header-manuale{ font-size:11px !important; padding:6px 8px !important; min-width:60px !important; max-width:90px !important; }
            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }
            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }
            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }
            #modalAsset .modal-content, #modalScadenze .modal-content { 
                width:96% !important; 
                max-width:100% !important; 
                border-radius:12px !important;
                max-height:90dvh !important;
                margin:10px auto !important;
                display:flex !important;
                flex-direction:column !important;
                overflow:hidden !important;
            }
            #modalAsset .modal-scrollable, #modalScadenze .modal-scrollable{
                flex:1 1 auto !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                max-height:60dvh !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }
            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }
            #modalNuovoIntervento input, 
            #modalNuovoIntervento select, 
            #modalNuovoIntervento textarea{
                font-size:16px !important;
                min-height:44px !important;
            }
            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }
            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }
            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }
            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }
            #modalAsset .btn-inserisci-blu{ display:inline-flex !important; }
        }
        @media (max-width: 480px){
            .modal-nuovo-overlay{ padding:4px !important; }
            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }
            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }
            #modalNuovoIntervento .form-grid { gap:8px !important; }
        }
            /* FIX MOBILE SCROLL - solo mobile, non tocca desktop */
        @media (max-width: 767px){
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }
            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }
        }
    
        
        /* SENIOR FIX MOBILE - PORTRAIT + LANDSCAPE - GESTIONE COMPLETA */
        @media screen and (max-width: 767px) {
            /* Portrait mobile */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 6px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.75) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 10px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                overflow-x: hidden !important;
                flex: none !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }
            /* Pulsanti nuovo intervento mobile portrait - più piccoli */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
            }
            #modalNuovoIntervento .fg-finale div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            /* Pulsanti modifica mobile portrait - più piccoli */
            #finestraModifica .modal-actions button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 5px 8px !important;
                border-radius: 5px !important;
            }
            #finestraModifica .modal-actions div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 4px 6px !important;
            }
        }
        @media screen and (max-width: 926px) and (orientation: landscape) {
            /* Landscape mobile - iPhone, Android landscape */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 4px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.8) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                border-radius: 10px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 8px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }
            #modalNuovoIntervento .fg-data,
            #modalNuovoIntervento .fg-cliente {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-accettatore,
            #modalNuovoIntervento .fg-tecnico,
            #modalNuovoIntervento .fg-servizio {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-dettagli,
            #modalNuovoIntervento .fg-finale,
            #modalNuovoIntervento .fg-asset {
                grid-column: 1 / -1 !important;
            }
            /* Pulsanti landscape - ridotti come richiesto senior */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 26px !important;
                height: 26px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
                border-radius: 5px !important;
                line-height: 1.1 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 24px !important;
                height: 24px !important;
                font-size: 9px !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 4px !important;
                gap: 4px !important;
            }
            #finestraModifica .modal-content {
                max-height: 96vh !important;
                max-height: 96dvh !important;
                margin: 2px auto !important;
                padding: 10px !important;
            }
            #finestraModifica .modal-scrollable {
                max-height: calc(96vh - 80px) !important;
                max-height: calc(96dvh - 80px) !important;
                overflow-y: auto !important;
            }
            #finestraModifica .modal-actions button {
                min-height: 28px !important;
                height: 28px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }
        @media screen and (max-height: 500px) and (orientation: landscape) {
            /* Extra small height landscape - massima compattezza */
            .modal-nuovo-overlay { padding: 2px !important; }
            .modal-nuovo-content { margin: 2px auto !important; border-radius: 8px !important; }
            .modal-nuovo-inner { padding: 6px !important; }
            #modalNuovoIntervento input,
            #modalNuovoIntervento select,
            #modalNuovoIntervento textarea {
                min-height: 36px !important;
                font-size: 14px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 50px !important;
                max-height: 80px !important;
            }
        }
        /* SENIOR FIX TABLET 9" IN POI - SCROLLABILE GARANTITO - 2026 */
        @media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }
        @media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }
        @media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }
        @media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }


        /* SENIOR FIX LANDSCAPE - MODALE NUOVA IMMISSIONE SCROLLABILE - FIX DEFINITIVO */
        @media screen and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                overflow-x: hidden !important;
                -webkit-overflow-scrolling: touch !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
            }
        }
        @media screen and (max-width: 926px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 4px !important;
                overflow-y: scroll !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                overflow: visible !important;
                display: block !important;
                border-radius: 10px !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                padding: 8px !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo,
            .container-superiore,
            .container-superiore.attivo {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }
        @media screen and (max-height: 500px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 2px !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-overlay.show {
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                margin: 2px auto !important;
                border-radius: 8px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
            .modal-nuovo-inner {
                padding: 6px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
            }
        }
        /* Landscape tablet 9" - 13" - scrollabile */
        @media screen and (min-width: 768px) and (max-width: 1366px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                padding: 6px !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                margin: 6px auto !important;
                width: 96% !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }


        /* SENIOR: Toast system - sostituisce alert */
        #toastContainer {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 99999;
            display: flex;
            flex-direction: column;
            gap: 8px;
            pointer-events: none;
            max-width: 90vw;
        }
        .toast {
            background: #1e293b;
            color: white;
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 500;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15), 0 2px 6px rgba(0,0,0,0.1);
            pointer-events: auto;
            animation: toastSlideIn 0.3s ease-out;
            max-width: 350px;
            word-wrap: break-word;
            display: flex;
            align-items: center;
            gap: 8px;
            border-left: 4px solid #3b82f6;
        }
        .toast.toast-success { border-left-color: #22c55e; background: #14532d; }
        .toast.toast-error { border-left-color: #ef4444; background: #7f1d1d; }
        .toast.toast-warning { border-left-color: #f59e0b; background: #78350f; }
        .toast.toast-info { border-left-color: #06b6d4; background: #0e7490; }
        .toast.toast-hide {
            animation: toastSlideOut 0.3s ease-in forwards;
        }
        @keyframes toastSlideIn {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        @keyframes toastSlideOut {
            from { transform: translateX(0); opacity: 1; }
            to { transform: translateX(100%); opacity: 0; }
        }
        @media (max-width: 767px) {
            #toastContainer {
                top: 10px;
                right: 10px;
                left: 10px;
                max-width: none;
            }
            .toast {
                max-width: 100%;
                font-size: 12px;
                padding: 10px 12px;
            }
        }

        /* TOOLTIP NOTE INTEGRALE SU HOVER - SINISTRA CURSORE + CELESTE CHIARISSIMO SFUMATO DIAGONALE */
        .cell-note{ position:relative; cursor:help; }
        .cell-note:hover{ background:#e0f2fe !important; }
        #noteTooltip{
            position:fixed; display:none; 
            background: linear-gradient(135deg, #e0f7ff 0%, #f0fbff 25%, #e6f7ff 50%, #f8fdff 75%, #e0f7ff 100%);
            color:#0f172a; 
            padding:12px 14px; border-radius:10px; 
            max-width:420px; min-width:200px; max-height:350px; overflow-y:auto;
            white-space:pre-wrap; word-break:break-word; font-size:13px; line-height:1.5;
            z-index:99999; box-shadow:0 10px 30px rgba(14,165,233,0.18), 0 4px 12px rgba(0,0,0,0.08); 
            border:1.5px solid #bae6fd;
            pointer-events:none;
        }
        
        /* SENIOR MOBILE OPTIMIZATION - Portrait & Landscape - fix riga click */
        /* Base: righe più tappabili */
        .riga-cliccabile {
            touch-action: manipulation;
            -webkit-tap-highlight-color: rgba(14,165,233,0.15);
            user-select: none;
            -webkit-user-select: none;
        }
        /* Portrait - mobile */
        @media screen and (max-width: 767px) and (orientation: portrait) {
            body { padding: 8px !important; }
            .tabella-scroll-container {
                overflow-x: auto !important;
                -webkit-overflow-scrolling: touch !important;
                touch-action: pan-x pan-y !important;
            }
            .tabella-scroll-container table {
                min-width: 900px !important;
                border-collapse: collapse !important;
            }
            .riga-cliccabile {
                min-height: 48px !important;
                height: 48px !important;
            }
            .riga-cliccabile td {
                padding: 10px 8px !important;
                font-size: 12px !important;
                vertical-align: middle !important;
                white-space: nowrap !important;
            }
            .riga-cliccabile:active {
                background-color: #bae6fd !important;
                transform: scale(0.98);
                transition: all 0.1s;
            }
            #finestraModifica {
                padding: 4px !important;
                align-items: flex-start !important;
            }
            #finestraModifica .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: 98vh !important;
                max-height: 98dvh !important;
                overflow-y: auto !important;
            }
        }
        /* Landscape - mobile */
        @media screen and (max-width: 926px) and (orientation: landscape) {
            body { padding: 6px !important; }
            .tabella-scroll-container {
                overflow-x: auto !important;
                overflow-y: auto !important;
                -webkit-overflow-scrolling: touch !important;
                max-height: 65vh !important;
            }
            .tabella-scroll-container table {
                min-width: 800px !important;
            }
            .riga-cliccabile {
                min-height: 42px !important;
                height: 42px !important;
            }
            .riga-cliccabile td {
                padding: 8px 6px !important;
                font-size: 11px !important;
            }
            .riga-cliccabile:active {
                background-color: #bae6fd !important;
            }
            #finestraModifica {
                padding: 2px !important;
                align-items: flex-start !important;
                overflow-y: auto !important;
            }
            #finestraModifica .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 2px auto !important;
                max-height: 98vh !important;
                max-height: 98dvh !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-inner {
                padding: 10px !important;
            }
        }
        /* Extra small - iPhone SE, etc */
        @media screen and (max-width: 375px) and (orientation: portrait) {
            .riga-cliccabile td {
                padding: 8px 4px !important;
                font-size: 11px !important;
            }
        }
        /* Fix per evitare che lo scroll orizzontale blocchi il tap */
        @media screen and (max-width: 767px) {
            .riga-cliccabile {
                position: relative;
            }
            .riga-cliccabile::after {
                content: '';
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                z-index: 1;
                pointer-events: none;
            }
        }
        
        
        /* ✅ DOPPIO TAP FUNZIONALE - RIGA SELEZIONATA */
        tr.riga-cliccabile, tr.riga-revisione-asset{ cursor:pointer; user-select:none; -webkit-user-select:none; touch-action:manipulation; -webkit-tap-highlight-color:transparent; }
        tr.riga-selezionata{ background:#dbeafe !important; outline:2px solid #3b82f6 !important; outline-offset:-2px; box-shadow:inset 0 0 0 1px #93c5fd, 0 2px 8px rgba(59,130,246,0.15) !important; position:relative; }
        tr.riga-selezionata td{ background:transparent !important; }
        tr.riga-selezionata::after{ content:'👁️'; position:absolute; right:8px; top:50%; transform:translateY(-50%); font-size:12px; opacity:0.6; pointer-events:none; }
        @media (max-width: 900px){
            tr.riga-selezionata{ background:#dbeafe !important; }
            tr.riga-selezionata::after{ content:'👆👆'; right:6px; font-size:10px; background:#3b82f6; color:white; padding:2px 6px; border-radius:10px; }
        }
        tr.riga-cliccabile:active, tr.riga-revisione-asset:active{ background:#eff6ff !important; transform:scale(0.998); }


/* ========== SENIOR - CHAT MODAL - LANDSCAPE DUE COLONNE SEMPRE + HEADER SINGLE LINE + CELESTE + ALTEZZA AUMENTATA + MOBILE SCROLL DESTRA ========== */
/* Header single line tutte le modalità */
.modal-chat-header { 
    display:flex !important; flex-direction:row !important; align-items:center !important; justify-content:space-between !important;
    flex-wrap:nowrap !important; white-space:nowrap !important; overflow:hidden !important; gap:10px !important;
}
.modal-chat-header h3 { 
    display:flex !important; flex-direction:row !important; align-items:center !important; gap:8px !important; 
    flex:1 1 auto !important; min-width:0 !important; white-space:nowrap !important; overflow:hidden !important; text-overflow:ellipsis !important;
}
#chatInterventoCliente { display:inline !important; white-space:nowrap !important; overflow:hidden !important; text-overflow:ellipsis !important; padding-left:0 !important; max-width:220px !important; }

/* Base landscape */
@media (orientation: landscape) {
    .modal-chat-overlay { padding:4px; align-items:center; justify-content:center; }
}

/* Desktop >1025px - due colonne sempre + header full + altezza aumentata */
@media (min-width: 1025px) and (orientation: landscape) {
    .modal-chat-content { 
        width:90%; max-width:1120px; 
        height:96vh; max-height:96vh; height:96dvh; max-height:96dvh;
        display:grid !important; grid-template-columns:58% 42% !important; grid-template-rows:72px 1fr !important;
        column-gap:20px !important; overflow:hidden; background:#f8fafc !important;
        position:fixed !important; left:50% !important; top:50% !important; transform:translate(-50%,-50%) !important; z-index:10030 !important;
        border-radius:14px; box-shadow:0 20px 60px rgba(0,0,0,.25);
    }
    .modal-chat-header { grid-column:1 / span 2 !important; height:72px !important; min-height:72px !important; padding:16px 20px !important; border-bottom:1.5px solid #7dd3fc; background:linear-gradient(180deg,#e0f7ff 0%,#bae6fd 30%,#f0f9ff 100%) !important; border-radius:14px 14px 0 0; }
    .modal-chat-body { display:contents !important; }
    .chat-messages { grid-column:1; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; padding:12px; overflow-y:auto !important; background:white; border-radius:0 0 0 14px; }
    .chat-form { grid-column:2; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; overflow-y:auto !important; padding:14px 24px 14px 14px; gap:12px; background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 25%,#f8fcff 60%,#ffffff 100%) !important; border-radius:0 0 14px 0; padding-right:24px !important; }
    .chat-form-row { display:flex !important; flex-direction:column !important; gap:10px !important; align-items:flex-start !important; }
    .chat-form-row > div { width:100% !important; max-width:100% !important; text-align:left !important; }
    .chat-form-row > div:first-child { max-width:180px !important; width:180px !important; }
    .chat-form-row label { font-size:10px !important; font-weight:800 !important; color:#0c4a6e !important; text-transform:uppercase !important; text-align:left !important; }
    .chat-form textarea { min-height:70px !important; max-height:110px !important; width:92% !important; max-width:240px !important; }
    .chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; }
    .btn-chat-invia { order:1 !important; min-width:120px !important; width:120px !important; height:36px !important; font-weight:800 !important; }
    .btn-chat-chiudi { order:2 !important; min-width:60px !important; width:60px !important; }
}

/* Tablet 768-1024 landscape */
@media (min-width: 768px) and (max-width: 1024px) and (orientation: landscape) {
    .modal-chat-content { 
        width:96%; max-width:940px; height:96vh; max-height:96vh; height:96dvh; max-height:96dvh;
        display:grid !important; grid-template-columns:56% 44% !important; grid-template-rows:68px 1fr !important;
        column-gap:18px !important; overflow:hidden; background:#f8fafc !important;
        position:fixed !important; left:50% !important; top:50% !important; transform:translate(-50%,-50%) !important; z-index:10030 !important;
        border-radius:14px;
    }
    .modal-chat-header { grid-column:1 / span 2 !important; height:68px !important; min-height:68px !important; padding:14px 16px !important; background:linear-gradient(180deg,#e0f7ff 0%,#bae6fd 30%,#f0f9ff 100%) !important; border-radius:14px 14px 0 0; border-bottom:1.5px solid #7dd3fc; }
    .modal-chat-body { display:contents !important; }
    .chat-messages { grid-column:1; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; padding:12px; overflow-y:auto !important; background:white; border-radius:0 0 0 14px; }
    .chat-form { grid-column:2; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; overflow-y:auto !important; padding:12px 22px 12px 12px; gap:10px; background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 25%,#f8fcff 60%,#ffffff 100%) !important; border-radius:0 0 14px 0; }
    .chat-form-row { display:flex !important; flex-direction:column !important; gap:8px !important; align-items:flex-start !important; }
    .chat-form-row > div:first-child { max-width:160px !important; width:160px !important; }
    .chat-form textarea { min-height:70px !important; max-height:110px !important; width:88% !important; max-width:200px !important; }
    .chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; }
    .btn-chat-invia { order:1 !important; min-width:110px !important; width:110px !important; }
    .btn-chat-chiudi { order:2 !important; min-width:56px !important; }
}

/* Mobile landscape <900px - altezza aumentata + input ridotti + tasti scroll con campi + destra scrollabile */
@media (max-width: 900px) and (orientation: landscape) {
    .modal-chat-content { 
        width:99%; height:98vh; max-height:98vh; height:98dvh; max-height:98dvh;
        display:grid !important; grid-template-columns:52% 48% !important; grid-template-rows:62px 1fr !important;
        column-gap:12px !important; overflow:hidden; background:#f8fafc !important;
        position:fixed !important; left:50% !important; top:50% !important; transform:translate(-50%,-50%) !important; z-index:10030 !important;
        border-radius:10px;
    }
    .modal-chat-header { grid-column:1 / span 2 !important; height:62px !important; min-height:62px !important; padding:10px 12px !important; background:linear-gradient(180deg,#e0f7ff 0%,#bae6fd 30%,#f0f9ff 100%) !important; border-radius:10px 10px 0 0; border-bottom:1.5px solid #7dd3fc; }
    .modal-chat-body { display:contents !important; }
    .chat-messages { grid-column:1; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; padding:8px 10px; overflow-y:auto !important; background:white; border-radius:0 0 0 10px; }
    .chat-form { 
        grid-column:2; grid-row:2; width:100% !important; height:100% !important; max-height:100% !important; 
        overflow-y:auto !important; -webkit-overflow-scrolling:touch !important;
        padding:8px 14px 8px 10px; gap:6px; 
        background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 25%,#f8fcff 60%,#ffffff 100%) !important; 
        border-radius:0 0 10px 0; 
    }
    .chat-form-row > div:first-child { max-width:120px !important; width:120px !important; }
    .chat-form textarea { min-height:45px !important; max-height:70px !important; width:80% !important; max-width:130px !important; font-size:10px; }
    .chat-form select, .chat-form input[type="datetime-local"] { max-width:120px !important; }
    #chat_allegato { max-width:110px !important; font-size:8px; }
    .chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; }
    .btn-chat-invia { order:1 !important; min-width:80px !important; width:80px !important; }
    .btn-chat-chiudi { order:2 !important; min-width:44px !important; width:44px !important; }
}

/* Mobile portrait - destra scrollabile + input ridotti */
@media (max-width: 900px) and (orientation: portrait) {
    .modal-chat-content { width:96%; max-width:720px; max-height:92vh; }
    .chat-messages { flex:1 1 auto; max-height:60vh; min-height:200px; padding:10px; }
    .chat-form { 
        padding:8px 10px; gap:6px; 
        overflow-y:auto !important; -webkit-overflow-scrolling:touch !important;
        max-height:40vh; 
        background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 20%,#ffffff 100%) !important;
    }
    .chat-form-row { grid-template-columns:1fr 1fr; gap:6px; }
    .chat-form-row > div:first-child { max-width:140px !important; }
    .chat-form textarea { width:85% !important; max-width:200px !important; }
}
@media (max-width: 640px) and (orientation: portrait) {
    .modal-chat-overlay { padding:0; align-items:flex-end; }
    .modal-chat-content { width:100%; height:100dvh; max-height:100dvh; border-radius:16px 16px 0 0; }
    .modal-chat-body { flex:1; display:flex; flex-direction:column; min-height:0; overflow:hidden; }
    .chat-messages { flex:1; min-height:0; max-height:64vh; padding:8px; }
    .chat-form { 
        flex-shrink:0; max-height:36vh; overflow-y:auto !important; -webkit-overflow-scrolling:touch !important;
        padding:6px 8px; 
        background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 20%,#ffffff 100%) !important;
    }
    .chat-form-row > div:first-child { max-width:120px !important; }
    .chat-form textarea { width:80% !important; max-width:160px !important; }
    .chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; }
}

/* Mobile e cellulare - header tasti su header */
@media (max-width: 900px) {
    .chat-header-actions-mobile { display:flex !important; }
    .btn-close-desktop { display:none !important; }
    #chatInterventoCliente { max-width:140px !important; }
}
@media (max-width: 900px) and (orientation: landscape) {
    .chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; } /* tasti su header in mobile landscape */
}

/* Estremo <400px */
@media (max-height: 400px) and (orientation: landscape) {
    .modal-chat-content { width:100%; height:100vh; max-height:100vh; height:100dvh; max-height:100dvh; grid-template-columns:52% 48% !important; grid-template-rows:56px 1fr !important; column-gap:8px !important; position:fixed !important; left:0 !important; top:0 !important; transform:none !important; border-radius:0; }
    .modal-chat-header { grid-column:1 / span 2 !important; height:56px !important; min-height:56px !important; padding:8px !important; border-radius:0; }
    .chat-messages { grid-column:1; grid-row:2; padding:6px; }
    .chat-form { grid-column:2; grid-row:2; padding:6px 10px 6px 8px; overflow-y:auto !important; background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 25%,#f8fcff 60%,#ffffff 100%) !important; }
    .chat-form textarea { width:78% !important; max-width:110px !important; }
}

</style>

    
<style>
/* SENIOR 2026-10-29 FIX CHIRURGICO: riduce altezza note per rendere visibili i tasti sotto - solo CSS, no logica */
#modalNuovoIntervento #main_note,
#modalNuovoIntervento .fg-finale #main_note,
#modalNuovoIntervento .fg-finale textarea#main_note,
#main_note {
    min-height: 90px !important;
    height: 110px !important;
    max-height: 26vh !important;
    resize: vertical !important;
}
#finestraModifica #modal_note,
#finestraModifica textarea#modal_note,
#modal_note {
    min-height: 80px !important;
    height: 100px !important;
    max-height: 26vh !important;
    resize: vertical !important;
}
@media (min-width: 1024px) {
    #modalNuovoIntervento #main_note,
    #modalNuovoIntervento .fg-finale #main_note,
    #main_note {
        min-height: 90px !important;
        height: 110px !important;
        max-height: 28vh !important;
    }
    #finestraModifica #modal_note,
    #modal_note {
        min-height: 90px !important;
        height: 120px !important;
        max-height: 28vh !important;
    }
}
</style>

<style>
/* SENIOR 2026-10-30 FIX DEFINITIVO: Aumenta altezza casella Messaggio / Note * - chat_messaggio */
#chatForm #chat_messaggio,
#modalChatIntervento #chat_messaggio,
#chat_messaggio {
    min-height: 220px !important;
    height: 220px !important;
    max-height: none !important;
    resize: vertical !important;
}
@media (min-width: 1024px) {
    #chatForm #chat_messaggio,
    #modalChatIntervento #chat_messaggio,
    #chat_messaggio {
        min-height: 320px !important;
        height: 320px !important;
    }
}
</style>

</head>
<body>

    <?php if (isset($_GET['db']) || (!empty($_SESSION['db_in_uso']) && $_SESSION['db_in_uso'] !== __DIR__ . '/assistenza.db')): ?>
        <div style="background-color: #fff3cd; color: #856404; padding: 10px 15px; border: 1px solid #ffeeba; border-radius: 4px; font-weight: bold; text-align: center; font-size: 13px;">
            ⚠️ MODALITÀ BACKUP ATTIVA: Stai consultando il file <u><?= esc(basename($_GET['db'] ?? $_SESSION['db_in_uso'])) ?></u>
        </div>
    <?php endif; ?>

    <button type="button" class="btn-nuovo-mobile" onclick="apriNuovoIntervento()">+ Nuovo Intervento</button>
    <datalist id="lista_clienti_search">
        <?php foreach ($clienti as $c): ?>
            <option value="<?= esc($c['ragione_sociale']) ?>" data-id="<?= $c['id'] ?>" data-codice="<?= esc($c['codice'] ?? '') ?>" data-email="<?= esc($c['email'] ?? '') ?>"></option>
        <?php endforeach; ?>
    </datalist>

    
    <!-- PULSANTE NUOVO INTERVENTO - MODALE - accorciato affiancato a destra -->
    <div class="header-azioni" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:nowrap; gap:12px; margin-bottom:12px; background:white; padding:10px 14px; border-radius:8px; box-shadow:0 2px 6px rgba(0,0,0,0.08); overflow:hidden; box-sizing:border-box;">
        <h2 style="margin:0; color:#0056b3; font-size:16px; white-space:nowrap; flex:0 0 auto; margin-right:auto;">Gestione Interventi</h2>
        <div class="header-azioni-btns" style="display:flex; gap:6px; align-items:center; flex-wrap:nowrap; margin-left:auto; flex:0 0 auto; max-width:100%; justify-content:flex-end; box-sizing:border-box;">
            <button type="button" onclick="apriNuovoIntervento()" class="btn-header-nuovo" style="background:linear-gradient(to right, #28a745, #20c997); color:white; border:none; padding:7px 10px; border-radius:6px; font-weight:bold; cursor:pointer; font-size:12px; box-shadow:0 2px 4px rgba(0,0,0,0.15); display:inline-flex; align-items:center; justify-content:center; gap:4px; min-width:90px; max-width:130px; white-space:nowrap; flex:0 0 auto;">
                ➕ Nuovo
            </button>
            <button type="button" onclick="apriManuale()" class="btn-header-manuale" style="background:#6f42c1; color:white; border:none; padding:7px 10px; border-radius:6px; font-size:12px; font-weight:bold; cursor:pointer; width:auto; display:inline-flex; align-items:center; justify-content:center; gap:4px; min-width:70px; white-space:nowrap; flex:0 0 auto;">📖 Manuale</button>
        </div>
    </div>

    <!-- MODALE NUOVO INTERVENTO - CONTIENE LA SEZIONE IMMISSIONE ESISTENTE SENZA MODIFICHE DI LAYOUT -->
    <div id="modalNuovoIntervento" class="modal-nuovo-overlay" onclick="if(event.target==this) chiudiNuovoIntervento()">
        <div class="modal-nuovo-content" style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 35%, #f8fcff 70%, #ffffff 100%);width:98%;max-width:1120px;border-radius:16px;border:1.5px solid #bae6fd;box-shadow:0 20px 50px rgba(14,165,233,0.15), 0 8px 20px rgba(0,0,0,0.08);margin:10px auto;max-height:none;height:auto;overflow:visible;display:block">
            <div class="container-superiore modal-nuovo-inner" style="background:linear-gradient(180deg, rgba(224,247,255,0.9) 0%, rgba(240,249,255,0.8) 40%, rgba(248,252,255,0.6) 100%);padding:18px;overflow:visible;overflow-x:hidden;display:block;border-radius:12px">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);padding:12px 14px;border-radius:10px;border:1.5px solid #7dd3fc">
                    <h2 style="margin:0;color:#0c4a6e;font-size:16px;font-weight:800;display:flex;align-items:center;gap:8px"><span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px">🔧</span> Nuovo Intervento <span id="modalRevisioneBadge" style="display:none;font-size:11px;background:#fef9c3;border:1px solid #facc15;color:#854d0e;padding:2px 8px;border-radius:999px;font-weight:800">REVISIONE</span></h2>
                    <span class="close-nuovo" onclick="chiudiNuovoIntervento()" style="margin-left:8px;font-size:28px;cursor:pointer;line-height:1">&times;</span>
                </div>
                <form action="dashboard.php?<?= esc($_SERVER['QUERY_STRING']) ?>" method="POST" enctype="multipart/form-data" id="form_nuovo">
                    <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="azione" id="main_azione" value="inserimento">
                    <input type="hidden" name="id_intervento" id="main_id_intervento" value="">
                    <input type="hidden" id="scansione_base64_nuovo" name="scansione_base64">
                    <input type="hidden" name="cliente_id" id="main_cliente_hidden_copy" value="">
                    <!-- RIGA 1: Data accattivante + Cliente -->
                    <div style="display:grid;grid-template-columns:260px 1fr;gap:14px;margin-bottom:14px;background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);padding:14px;border-radius:12px;border:1.5px solid #bae6fd">
                        <div style="background:white;border:2px solid #0ea5e9;border-radius:12px;padding:10px 12px;box-shadow:0 4px 12px rgba(14,165,233,.15);position:relative;overflow:hidden">
                            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg, #0ea5e9, #06b6d4, #22d3ee)"></div>
                            <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#0c4a6e;text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px"><span style="background:linear-gradient(135deg, #0ea5e9, #06b6d4);color:white;width:20px;height:20px;border-radius:6px;display:grid;place-items:center;font-size:12px">📅</span> Data intervento</label>
                            <input type="datetime-local" name="data_intervento" id="main_data_intervento" value="<?= esc($prefill_data) ?>" required style="width:100%;height:44px;background:linear-gradient(180deg, #f8fcff 0%, #ffffff 100%);border:1.5px solid #7dd3fc;border-radius:8px;padding:0 12px;font-weight:700;color:#0c4a6e;font-size:14px;box-shadow:inset 0 1px 3px rgba(0,0,0,.06);transition:all .2s" onfocus="this.style.borderColor='#0ea5e9';this.style.boxShadow='0 0 0 3px rgba(14,165,233,.15), inset 0 1px 3px rgba(0,0,0,.06)'" onblur="this.style.borderColor='#7dd3fc';this.style.boxShadow='inset 0 1px 3px rgba(0,0,0,.06)'">
                        </div>
                        <div>
                            <label>Cliente / Asset revisione</label>
                            <div style="position: relative; width: 100%;">
                                <input type="text" id="main_cliente_search" list="lista_clienti_search" placeholder="Cerca cliente..." autocomplete="off" oninput="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" onchange="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" required style="width: 100%; padding-right: 35px; box-sizing: border-box; height:44px;background:white;border:1.5px solid #bae6fd;border-radius:8px;font-weight:600">
                                
                            </div>
                            <input type="hidden" name="cliente_id" id="main_cliente" value="<?= esc($prefill_cliente) ?>">
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center">
                                <button type="button" class="btn-scadenze" onclick="apriModalScadenze('main_cliente')" style="width:auto;background:#c026d3;border:1.5px solid #a21caf;color:#ffffff;padding:2px 8px;border-radius:6px;font-size:10px;font-weight:800">Scadenze</button>
                                <button type="button" onclick="apriMaterialeDaIntervento('nuovo')" title="Apri materiale con il cliente di questo intervento e collega il documento al numero intervento" style="width:auto;background:#0ea5e9;border:1.5px solid #0284c7;color:#ffffff;padding:2px 8px;border-radius:6px;font-size:10px;font-weight:800;cursor:pointer">🧾 Materiale</button>
                                <span id="main_asset_badge" style="font-size:11px;background:#fef9c3;border:1.5px solid #facc15;padding:4px 10px;border-radius:999px;font-weight:800;color:#854d0e;display:none"></span>
                            </div>
                        </div>
                    </div>
                    <!-- RIGA 2: Accettatore, Tecnico, Servizio, Modalità, Stato -->
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr 1fr;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ffffff 0%, #f0f9ff 100%);padding:14px;border-radius:12px;border:1.5px solid #7dd3fc;box-shadow:0 2px 8px rgba(14,165,233,.08)">
                        <div><label>Accettatore</label><select name="accettatore" style="height:42px;background:white;border:1.5px solid #bae6fd;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Tecnico *</label><select name="tecnico_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Servizio *</label><select name="servizio_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php $servizio_predefinito = $_GET['id'] ?? 1; foreach ($servizi as $s): $selected = ($s['id'] == $servizio_predefinito) ? 'selected' : ''; ?><option value="<?= $s['id'] ?>" <?= $selected ?>><?= esc($s['nome_servizio']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Modalità *</label><select name="tipo_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="">-- Seleziona --</option><?php $tipo_predefinito = $_GET['tipo_id'] ?? 1; foreach ($tipi as $tipo): $selected = ($tipo['id'] == $tipo_predefinito) ? 'selected' : ''; ?><option value="<?= $tipo['id'] ?>" <?= $selected ?>><?= esc($tipo['tipo']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Stato *</label><select name="stato" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="0">Aperto</option><option value="2">Sospeso</option><option value="1">Risolto</option><option value="3">Annullato</option><option value="4">Rimandato</option><option value="5">Fatturato</option></select></div>
                    </div>
                    <!-- RIGA 3: Box Ore, Costo, Fattura -->
                    <div style="display:grid;grid-template-columns:160px 160px 160px;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ecfeff 0%, #e0f7ff 100%);padding:12px 14px;border-radius:12px;border:1.5px dashed #06b6d4;align-items:end">
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Ore</label><div style="display:flex;align-items:center;gap:8px"><input type="number" id="main_ore" name="ore_da_fatturare" value="0.25" min="0" step="0.25" required oninput="aggiornaDisplayMinuti('main_ore','display_minuti_main')" onchange="aggiornaDisplayMinuti('main_ore','display_minuti_main')" style="width:70px;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:center"><span id="display_minuti_main" style="font-size:11px;color:#0056b3;font-weight:800;background:white;border:1px solid #7dd3fc;padding:4px 8px;border-radius:999px">15 min</span></div></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Costo €</label><input type="number" name="costo" value="0.00" min="0" step="0.01" required style="width:100%;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:right"></div>
                        <div style="display:flex;align-items:center;gap:8px;background:white;border:1.5px solid #bae6fd;border-radius:8px;height:42px;padding:0 10px"><input type="checkbox" id="da_fatturare" name="da_fatturare" value="1" style="width:20px;height:20px;accent-color:#0ea5e9"><label for="da_fatturare" style="margin:0;cursor:pointer;font-weight:800;font-size:12px;text-transform:uppercase;color:#0c4a6e">Fattura</label></div>
                    </div>
                    <!-- RIGA 4: Asset + Note -->
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
                        <div style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px">
                            <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;justify-content:space-between;margin-bottom:8px"><span>🔧 Asset Collegati all'Intervento</span><small id="asset_count_main" style="font-weight:800;color:#0e7490;background:white;padding:2px 8px;border-radius:999px;border:1px solid #bae6fd">0 asset selezionati</small></label>
                            <div id="asset_selector_main" style="max-height:150px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:4px;background:rgba(255,255,255,0.7);border-radius:8px;border:1px dashed #7dd3fc"><small style="color:#6c757d;padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small></div>
                            <div style="margin-top:8px;font-size:10px;color:#0369a1;background:#fff;border:1px solid #bae6fd;border-radius:6px;padding:6px 8px">🔒 Se revisione, asset bloccato e impostato a <b>SI</b>.</div>
                        </div>
                        <div style="background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px;display:flex;flex-direction:column;gap:10px">
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <textarea id="main_note_readonly" rows="4" readonly style="width:100%;min-height:90px;resize:none;font-size:12px;padding:10px;line-height:1.4;border-radius:8px;font-family:JetBrains Mono,monospace;background:linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);border:1.5px solid #cbd5e1;color:#334155;display:none"></textarea>
                            </div>
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <label style="font-size:12px;font-weight:800;color:#065f46;display:flex;align-items:center;gap:6px"><span>✏️</span> Note intervento</label>
                                <textarea id="main_note" name="note" rows="5" placeholder="Scrivi note intervento... Per revisione, le note extra verranno accodate a quelle readonly..." style="width:100%;min-height:110px;resize:vertical;font-size:13px;padding:10px;line-height:1.5;border-radius:8px;border:1.5px solid #22c55e;background:#f0fdf4;font-family:Inter, sans-serif;color:#14532d;box-shadow:0 1px 3px rgba(34,197,94,.1)"><?= esc($prefill_note) ?></textarea>
                                <div id="main_note_extra_hint" style="font-size:9px;color:#15803d;background:#dcfce7;border:1px solid #86efac;border-radius:4px;padding:4px 6px;display:none">✏️ Queste note verranno aggiunte in coda a quelle readonly al salvataggio</div>
                            </div>
                            <textarea id="main_note_hidden_final" style="display:none"></textarea>
                        </div>
                    </div>
                    <!-- RIGA 5: Allegato + Scanner + Azioni -->
                    <div style="display:flex;gap:10px;margin-bottom:14px;background:white;border:1.5px solid #bae6fd;border-radius:10px;padding:12px;align-items:end;flex-wrap:wrap">
                        <div style="flex:1 1 200px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#0056b3">📎 Allegato (opzionale)</label><input type="file" name="allegato" id="file_allegato_main" accept="image/*,.pdf" style="width:100%;font-size:13px;padding:8px;border:1.5px solid #7dd3fc;border-radius:8px;background:#f8fcff;height:40px"></div>
                        <div style="flex:0 0 140px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#6f42c1">Scanner</label><button type="button" class="btn-scanner" onclick="avviaScansionePC('scansione_base64_nuovo', 'status_scan_nuovo')" style="width:100%;font-size:12px;padding:10px 12px;background:#6f42c1;height:44px;border-radius:6px;font-weight:bold;color:white;border:none;cursor:pointer">Scanner</button><span id="status_scan_nuovo" class="scan-status" style="font-size:10px;color:#28a745;font-weight:bold">✓</span></div>
                        <div style="flex:1 1 100%;display:flex;gap:10px;margin-top:8px">
                            <button type="button" onclick="chiudiNuovoIntervento()" style="flex:0 0 140px;height:44px;font-size:13px;background:#f1f5f9;color:#334155;border:1.5px solid #cbd5e1;border-radius:10px;font-weight:700;cursor:pointer">✕ Annulla</button>
                            <button type="submit" style="flex:1;height:44px;font-size:14px;background:linear-gradient(180deg, #22c55e 0%, #16a34a 100%);color:white;border:none;border-radius:10px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px rgba(34,197,94,0.3)">✓ Salva Intervento</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    

    <div id="modalScadenze" class="modal" onclick="if(event.target==this) chiudiModalScadenze()">
        <div class="modal-content">
            <span class="close-modal" onclick="chiudiModalScadenze()">&times;</span>
            <h3>Scadenze Cliente</h3>
            <div id="listaScadenze" class="modal-scrollable"></div>
            <button type="button" class="btn-chiudi-mobile" style="margin-top:10px;" onclick="chiudiModalScadenze()">Chiudi</button>
        </div>
    </div>

    <!-- MODALE MATERIALE in IFRAME - si apre da Intervento, resta dentro dashboard -->
    <div id="modalMateriale" class="modal" style="z-index:10040;display:none;" onclick="if(event.target===this) chiudiMaterialeIframe()">
        <div class="modal-content" style="max-width:1160px; width:97%; height:92vh; display:flex; flex-direction:column; padding:0; overflow:hidden;">
            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; padding:10px 14px; background:#0f172a; color:white; flex-wrap:wrap;">
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <span id="titoloMaterialeIframe" style="font-weight:800; font-size:14px;">🧾 Materiale - Documento</span>
                </div>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <button type="button" onclick="tornaAInterventoDaMateriale()" style="background:#0ea5e9; color:white; border:none; padding:7px 14px; border-radius:8px; font-weight:800; cursor:pointer; font-size:13px;">↩ Torna all'intervento</button>
                </div>
            </div>
            <div style="flex:1; overflow:hidden; background:white;">
                <iframe id="iframeMateriale" src="" style="width:100%; height:100%; border:none; background:#fff;"></iframe>
            </div>
        </div>
    </div>
         
    <div id="modalManuale" class="modal" style="z-index:10003;" onclick="if(event.target==this) chiudiManuale()">
        <div class="modal-content" style="max-width:1100px; width:96%; height:90vh; display:flex; flex-direction:column; padding:0; overflow:hidden;">
            <div style="display:flex; justify-content:space-between; align-items:center; padding:12px 18px; border-bottom:1px solid #dee2e6; background:#f8f9fa; border-radius:8px 8px 0 0;">
                <h3 style="margin:0; color:#0056b3;">📖 Manuale</h3>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <button type="button" onclick="stampaManualePDF()" style="background:#17a2b8; color:white; border:none; padding:6px 12px; border-radius:4px; font-weight:bold; cursor:pointer; width:auto; font-size:12px;">🖨️ Stampa PDF</button>
                    <button type="button" onclick="chiudiManuale()" style="background:#dc3545; color:white; border:none; padding:6px 12px; border-radius:4px; font-weight:bold; cursor:pointer; width:auto;">✕ Chiudi</button>
                </div>
            </div>
            <div style="flex:1; overflow:hidden; background:white;">
                <iframe id="iframeManuale" src="" style="width:100%; height:100%; border:none;"></iframe>
            </div>
        </div>
    </div>

    <div id="modalStampa" class="modal" style="z-index:10020;" onclick="if(event.target==this) chiudiStampa()">
        <div class="modal-content" style="max-width:1000px; width:96%; height:92vh; display:flex; flex-direction:column; padding:0; overflow:hidden;">
            <div style="display:flex; justify-content:space-between; align-items:center; padding:12px 18px; border-bottom:1px solid #dee2e6; background:#0f172a; border-radius:8px 8px 0 0; color:white;">
                <h3 style="margin:0; color:white;">🖨️ Stampa Intervento</h3>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <button type="button" onclick="stampaDaModale()" style="background:#06b6d4; color:white; border:none; padding:6px 14px; border-radius:6px; font-weight:bold; cursor:pointer; width:auto; font-size:12px;">🖨️ Stampa</button>
                    <button type="button" onclick="chiudiStampa()" style="background:#dc3545; color:white; border:none; padding:6px 14px; border-radius:6px; font-weight:bold; cursor:pointer; width:auto;">✕ Chiudi</button>
                </div>
            </div>
            <div style="flex:1; overflow:hidden; background:white;">
                <iframe id="iframeStampa" src="" style="width:100%; height:100%; border:none;"></iframe>
            </div>
        </div>
    </div>

         
        <div class="sezione-storico">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:8px;">
            <h3 style="margin:0; flex:0 0 auto; display:flex; align-items:center; flex-wrap:wrap; gap:4px;">Storico (<?= $limit_label === 'tutte' ? 'tutte' : 'ultimi ' . $limit ?>)<span id="filtri-attivi-inline"></span></h3>
            <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; flex:1; justify-content:flex-end;">
                <div style="display:flex; gap:4px; align-items:center; flex-wrap:nowrap; background:#f8f9fa; border:1px solid #dee2e6; border-radius:20px; padding:3px 8px;">
                    <span style="font-size:10px; color:#6c757d; font-weight:600;">Righe:</span>
                    <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 200])) ?>" class="btn-filtro btn-righe <?= $limit == 200 ? 'active' : '' ?>" style="padding:2px 6px; font-size:9px;">200</a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 500])) ?>" class="btn-filtro btn-righe <?= $limit == 500 ? 'active' : '' ?>" style="padding:2px 6px; font-size:9px;">500</a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 1000])) ?>" class="btn-filtro btn-righe <?= $limit == 1000 ? 'active' : '' ?>" style="padding:2px 6px; font-size:9px;">1000</a>
                    <a href="?<?= http_build_query(array_merge($_GET, ['limit' => 'tutti'])) ?>" class="btn-filtro btn-righe <?= $limit_label === 'tutte' ? 'active' : '' ?>" style="padding:2px 6px; font-size:9px;">Tutte</a>
                </div>
                <button type="button" class="btn-toggle-filtri" onclick="toggleFiltri()" style="margin-bottom:0; padding:4px 10px; font-size:11px; min-height:28px;">⚙️ Filtri</button>
                <a href="calendario.php?m=<?= date('m') ?>&y=<?= date('Y') ?><?= $param_db ?>" class="btn-toggle-filtri" style="background:#17a2b8; text-decoration:none; margin-bottom:0; display:inline-flex; align-items:center; justify-content:center; padding:4px 10px; font-size:11px; min-height:28px;">📅 Calendario</a>
            </div>
        </div>
         
        <div id="filtri_box" class="filtri-box">
            <div class="filtri-riga">
                <div class="filtro-gruppo" style="gap: 8px;">
                    <strong>Stato:</strong>
                    <a href="dashboard.php?filtro_stato=attivi&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'attivi' ? 'active' : '' ?>">In Corso</a>
                    <a href="dashboard.php?filtro_stato=aperti&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'aperti' ? 'active' : '' ?>">Aperti</a>
                    <a href="dashboard.php?filtro_stato=sospesi&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'sospesi' ? 'active' : '' ?>">Sospesi</a>
                    <a href="dashboard.php?filtro_stato=risolti&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'risolti' ? 'active' : '' ?>">Risolti</a>
                    <a href="dashboard.php?filtro_stato=annullati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'annullati' ? 'active' : '' ?>">Annullati</a>
                    <a href="dashboard.php?filtro_stato=rimandati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'rimandati' ? 'active' : '' ?>">Rimandati</a>
                    <a href="dashboard.php?filtro_stato=fatturati&filtro_tecnico=<?=urlencode($filtro_tecnico)?>&filtro_fattura=<?=urlencode($filtro_fattura)?><?= $param_db ?>" class="btn-filtro <?= $filtro_stato === 'fatturati' ? 'active' : '' ?>">Fatturati</a>
                </div>
            </div>
            
            <div class="filtri-riga" style="margin-top: 10px;">
                <div class="filtro-gruppo" style="gap: 8px;">
                    <strong>Fattura:</strong>
                    <?php $url_base_f = "dashboard.php?filtro_stato=" . urlencode($filtro_stato) . "&filtro_tecnico=" . urlencode($filtro_tecnico) . $param_db; ?>
                    <a href="<?= $url_base_f ?>&filtro_fattura=tutti" class="btn-filtro <?= $filtro_fattura === 'tutti' ? 'active' : '' ?>">Tutti</a>
                    <a href="<?= $url_base_f ?>&filtro_fattura=si" class="btn-filtro <?= $filtro_fattura === 'si' ? 'active' : '' ?>">Sì</a>
                    <a href="<?= $url_base_f ?>&filtro_fattura=no" class="btn-filtro <?= $filtro_fattura === 'no' ? 'active' : '' ?>">No</a>
                    <input type="text" id="filtro_rapido" onkeyup="filtraTabellaStorico()" placeholder="🔍 Cerca Cliente o Tecnico...">
                </div>
            </div>
        </div>
        <div class="tabella-scroll-container" id="tabellaScroll" tabindex="0" title="Usa PagGiù/PagSu per scorrere">
            <table>
                <thead><tr><th>ID</th><th>Data/Ora</th><th>Cliente</th><th>Accettatore</th><th>Tecnico</th><th>Servizio</th><th>Tipo</th><th>Asset</th><th>Costo</th><th>Fattura</th><th>Stato</th><th>Note</th></tr></thead>
                <tbody>
                    <?php foreach ($interventi as $i): 
                        $isRevisioneAsset = isset($i['note']) && stripos($i['note'], 'revisione asset') !== false;
                        $rowClass = $isRevisioneAsset ? 'riga-cliccabile riga-revisione-asset' : 'riga-cliccabile';
                    ?>
                        <tr class="<?= $rowClass ?>" onclick="apriModifica(this)" 
                            data-id="<?= $i['id'] ?>" 
                            data-cliente="<?= $i['cliente_id'] ?>" 
                            data-cliente-nome="<?= esc_attr($i['cliente'] ?? '') ?>" 
                            data-accettatore="<?= esc_attr($i['accettatore'] ?? '') ?>" 
                            data-tecnico="<?= $i['tecnico_id'] ?>" 
                            data-servizio="<?= $i['servizio_id'] ?>" 
                            data-tipo="<?= $i['tipo_id'] ?>" 
                            data-stato="<?= $i['risolto'] ?>" 
                            data-fatturare="<?= $i['da_fatturare'] ?>" 
                            data-ore="<?= $i['ore_da_fatturare'] ?>" 
                            data-costo="<?= esc_attr($i['costo']) ?>" 
                            data-data="<?= esc_attr(date('Y-m-d\TH:i', strtotime($i['data_intervento']))) ?>" 
                            data-data-chiusura="<?= esc_attr(!empty($i['data_chiusura']) ? date('Y-m-d\TH:i', strtotime($i['data_chiusura'])) : '') ?>" 
                            data-note="<?= esc_attr($i['note'] ?? '') ?>" 
                            data-allegato="<?= esc_attr($i['allegato_path'] ?? '') ?>"
                            data-asset-ids="<?= esc_attr($i['asset_ids_csv'] ?? '') ?>">
                            <td style="white-space:nowrap;">
                                <a href="#" class="chat-id-link" data-intervento-id="<?= $i['id'] ?>" onclick="event.stopPropagation(); apriChatIntervento(event, <?= $i['id'] ?>); return false;" title="💬 Chat tecnici - Intervento #<?= $i['id'] ?><?php if(!empty($chat_counts[$i['id']])) echo ' - '. $chat_counts[$i['id']] .' messaggi'; ?>">
                                    #<?= $i['id'] ?>
                                    <?php if (!empty($chat_counts[$i['id']])): ?>
                                        <span class="chat-badge" title="<?= $chat_counts[$i['id']] ?> messaggi"><?= $chat_counts[$i['id']] ?></span>
                                    <?php else: ?>
                                        <span class="chat-badge-empty" title="Nessun messaggio, clicca per aprire chat">💬</span>
                                    <?php endif; ?>
                                </a>
                            </td>
                            <td><?= esc(date('d/m/Y H:i', strtotime($i['data_intervento']))) ?></td>
                            <td><?= esc($i['cliente'] ?? '-') ?></td>
                            <td><?= esc($i['accettatore'] ?? '-') ?></td>
                            <td><?= esc($i['tecnico'] ?? '-') ?></td>
                            <td><?= esc($i['servizio'] ?? '-') ?></td>
                            <td><?= esc($i['tipo'] ?? '-') ?></td>
                                                        <td style="text-align:center; width:50px;">
                                <?php if (!empty($i['asset_list'])): ?>
                                    <span title="<?= esc_attr($i['asset_list']) ?>" style="display:inline-flex; align-items:center; justify-content:center; width:28px; height:28px; background:#ecfeff; border:1.5px solid #06b6d4; border-radius:50%; font-size:16px; cursor:help;" >🔧</span>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-style:italic;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>€ <?= esc(number_format($i['costo'], 2, ',', '.')) ?></td>
                            <td><?= $i['da_fatturare'] == 1 ? "Sì (" . esc($i['ore_da_fatturare']) . "h)" : "No" ?></td>
                            <td>
                                <?php 
                                    if ($i['risolto'] == 1) echo '<span style="color:green;">Risolto</span>'; 
                                    elseif ($i['risolto'] == 2) echo '<span style="color:orange;">Sospeso</span>'; 
                                    elseif ($i['risolto'] == 3) echo '<span style="color:gray;">Annullato</span>'; 
                                    elseif ($i['risolto'] == 4) echo '<span style="color:purple;">Rimandato</span>'; 
                                    elseif ($i['risolto'] == 5) echo '<span style="color:blue;">Fatturato</span>'; 
                                    else echo '<span style="color:red;">Aperto</span>'; 
                                ?>
                            </td>
                            <td class="cell-note" title="<?= esc_attr($i['note'] ?? '') ?>" data-full-note="<?= esc_attr($i['note'] ?? '') ?>"><?= esc(mb_strimwidth($i['note'] ?? '', 0, 80, '...')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div id="finestraModifica" class="modal-nuovo-overlay" onclick="if(event.target==this) chiudiModale()">
        <div class="modal-nuovo-content" style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 35%, #f8fcff 70%, #ffffff 100%);width:98%;max-width:1120px;border-radius:16px;border:1.5px solid #bae6fd;box-shadow:0 20px 50px rgba(14,165,233,0.15), 0 8px 20px rgba(0,0,0,0.08);margin:10px auto;max-height:none;height:auto;overflow:visible;display:block">
            <div class="container-superiore modal-nuovo-inner" style="background:linear-gradient(180deg, rgba(224,247,255,0.9) 0%, rgba(240,249,255,0.8) 40%, rgba(248,252,255,0.6) 100%);padding:18px;overflow:visible;overflow-x:hidden;display:block;border-radius:12px">

                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);padding:12px 14px;border-radius:10px;border:1.5px solid #7dd3fc">
                    <h3 style="margin:0;color:#0c4a6e;font-size:16px;font-weight:800;display:flex;align-items:center;gap:8px"><span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px">✏️</span> Gestisci Intervento <span id="modalModificaBadge" style="display:none;font-size:11px;background:#fef9c3;border:1px solid #facc15;color:#854d0e;padding:2px 8px;border-radius:999px;font-weight:800">REVISIONE</span></h3>
                    <span class="close-modal" onclick="chiudiModale()" style="margin-left:8px;font-size:28px;cursor:pointer;line-height:1">&times;</span>
                </div>

                <form id="form_modal" action="dashboard.php?<?= esc($_SERVER['QUERY_STRING']) ?>" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="azione" value="modifica">
                    <input type="hidden" id="modal_id" name="id_intervento">
                    <input type="hidden" id="scansione_base64_modifica" name="scansione_base64">

                    <!-- RIGA 1: Data accattivante + Data Chiusura + Cliente -->
                    <div style="display:grid;grid-template-columns:260px 260px 1fr;gap:14px;margin-bottom:14px;background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);padding:14px;border-radius:12px;border:1.5px solid #bae6fd">
                        <div style="background:white;border:2px solid #0ea5e9;border-radius:12px;padding:10px 12px;box-shadow:0 4px 12px rgba(14,165,233,.15);position:relative;overflow:hidden">
                            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg, #0ea5e9, #06b6d4, #22d3ee)"></div>
                            <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#0c4a6e;text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px"><span style="background:linear-gradient(135deg, #0ea5e9, #06b6d4);color:white;width:20px;height:20px;border-radius:6px;display:grid;place-items:center;font-size:12px">📅</span> Data intervento</label>
                            <input type="datetime-local" id="modal_data" name="data_intervento" style="width:100%;height:44px;background:linear-gradient(180deg, #f8fcff 0%, #ffffff 100%);border:1.5px solid #7dd3fc;border-radius:8px;padding:0 12px;font-weight:700;color:#0c4a6e;font-size:14px;box-shadow:inset 0 1px 3px rgba(0,0,0,.06)">
                        </div>
                        <div style="background:white;border:2px solid #7dd3fc;border-radius:12px;padding:10px 12px;box-shadow:0 4px 12px rgba(14,165,233,.10);position:relative;overflow:hidden">
                            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg, #7dd3fc, #bae6fd)"></div>
                            <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#0c4a6e;text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px"><span style="background:#e0f2fe;color:#0c4a6e;width:20px;height:20px;border-radius:6px;display:grid;place-items:center;font-size:12px">⏰</span> Data chiusura</label>
                            <input type="datetime-local" id="modal_data_chiusura" name="data_chiusura" style="width:100%;height:44px;background:linear-gradient(180deg, #f8fcff 0%, #ffffff 100%);border:1.5px solid #bae6fd;border-radius:8px;padding:0 12px;font-weight:700;color:#0c4a6e;font-size:14px">
                        </div>
                        <div>
                            <label style="font-size:12px;font-weight:800;color:#0c4a6e">Cliente</label>
                            <div style="position: relative; width: 100%;">
                                <input type="text" id="modal_cliente_search" list="lista_clienti_search" placeholder="Cerca cliente..." autocomplete="off" oninput="sincronizzaIdCliente('modal_cliente_search', 'modal_cliente')" onchange="sincronizzaIdCliente('modal_cliente_search', 'modal_cliente')" style="width: 100%; padding-right: 35px; box-sizing: border-box; height:44px;background:white;border:1.5px solid #bae6fd;border-radius:8px;font-weight:600">
                                
                            </div>
                            <input type="hidden" name="cliente_id" id="modal_cliente">
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center">
                                <button type="button" class="btn-scadenze" style="background:#c026d3;border:1.5px solid #a21caf;color:#ffffff;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:800;width:auto;" onclick="apriModalScadenze('modal_cliente')">Scadenze</button>
                                <button type="button" onclick="apriMaterialeDaIntervento('modifica')" title="Apri materiale con il cliente di questo intervento e collega il documento al numero intervento" style="background:#0ea5e9;border:1.5px solid #0284c7;color:#ffffff;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:800;width:auto;cursor:pointer">🧾 Materiale</button>
                            </div>
                        </div>
                    </div>

                    <!-- RIGA 2: Accettatore, Tecnico, Servizio, Modalità, Stato -->
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr 1fr;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ffffff 0%, #f0f9ff 100%);padding:14px;border-radius:12px;border:1.5px solid #7dd3fc;box-shadow:0 2px 8px rgba(14,165,233,.08)">
                        <div><label style="font-size:11px;font-weight:800;color:#0c4a6e">Accettatore</label><select id="modal_accettatore" name="accettatore" style="height:42px;background:white;border:1.5px solid #bae6fd;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0c4a6e">Tecnico</label><select id="modal_tecnico" name="tecnico_id" style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0c4a6e">Servizio</label><select id="modal_servizio" name="servizio_id" style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach($servizi as $s): ?><option value="<?= esc($s['id']) ?>"><?= esc($s['nome_servizio']) ?></option><?php endforeach; ?></select></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0c4a6e">Modalità</label><select id="modal_tipo" name="tipo_id" style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach($tipi as $tipo): ?><option value="<?= esc($tipo['id']) ?>"><?= esc($tipo['tipo']) ?></option><?php endforeach; ?></select></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0c4a6e">Stato</label><select id="modal_stato" name="stato" style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="4">Rimandato</option><option value="3">Annullato</option><option value="0">Aperto</option><option value="2">Sospeso</option><option value="1">Risolto</option><option value="5">Fatturato</option></select></div>
                    </div>

                    <!-- RIGA 3: Box Ore, Costo, Fattura -->
                    <div style="display:grid;grid-template-columns:160px 160px 160px;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ecfeff 0%, #e0f7ff 100%);padding:12px 14px;border-radius:12px;border:1.5px dashed #06b6d4;align-items:end">
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Ore <span id="display_minuti_modale" style="font-size:9px; color:#0056b3; font-weight:bold; background:#eef4ff; padding:1px 5px; border-radius:8px; margin-left:4px; white-space:nowrap; display:none;"></span></label><div style="display:flex;align-items:center;gap:8px"><input type="number" id="modal_ore" name="ore_da_fatturare" step="0.25" oninput="aggiornaDisplayMinuti('modal_ore','display_minuti_modale')" onchange="aggiornaDisplayMinuti('modal_ore','display_minuti_modale')" style="width:70px;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:center"></div></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Costo €</label><input type="number" id="modal_costo" name="costo" step="0.01" style="width:100%;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:right"></div>
                        <div style="display:flex;align-items:center;gap:8px;background:white;border:1.5px solid #bae6fd;border-radius:8px;height:42px;padding:0 10px"><input type="checkbox" id="modal_fattura" name="da_fatturare" value="1" style="width:20px;height:20px;accent-color:#0ea5e9"><label for="modal_fattura" style="margin:0;cursor:pointer;font-weight:800;font-size:12px;text-transform:uppercase;color:#0c4a6e">Fattura</label></div>
                    </div>

                    <!-- RIGA 4: Asset + Note -->
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
                        <div style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px">
                            <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;justify-content:space-between;margin-bottom:8px"><span>🔧 Asset Collegati all'Intervento</span><small style="font-weight:normal; color:#64748b; font-size:10px;">seleziona per aggiungere/rimuovere</small></label>
                            <div id="asset_selector_modal" style="max-height:150px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:4px;background:rgba(255,255,255,0.7);border-radius:8px;border:1px dashed #7dd3fc"><small style="color:#6c757d; padding:8px;">Seleziona un cliente per vedere i suoi asset...</small></div>
                            <div style="margin-top:8px; font-size:10px; color:#64748b; display:flex; gap:10px;"><span id="asset_count_modal" style="font-weight:bold; color:#0e7490;">0 asset selezionati</span><a href="#" onclick="document.querySelectorAll('#asset_selector_modal input[type=checkbox]').forEach(cb=>{cb.checked=false; cb.dispatchEvent(new Event('change'));}); return false;" style="color:#dc2626; text-decoration:none;">✕ Deseleziona tutti</a></div>
                        </div>
                        <div style="background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px;display:flex;flex-direction:column;gap:10px">
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;gap:6px">📝 Note intervento</label>
                                <textarea id="modal_note" name="note" rows="8" style="width:100%;min-height:150px;resize:vertical;font-size:13px;padding:10px;line-height:1.5;border-radius:8px;border:1.5px solid #22c55e;background:#f0fdf4;font-family:Inter, sans-serif;color:#14532d;box-shadow:0 1px 3px rgba(34,197,94,.1)"></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- RIGA 5: Allegato + Scanner + Azioni -->
                    <div style="display:flex;gap:10px;margin-bottom:14px;background:white;border:1.5px solid #bae6fd;border-radius:10px;padding:12px;align-items:end;flex-wrap:wrap">
                        <div style="flex:1 1 200px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#0056b3">📎 Allegato</label><input type="file" name="scansione" accept="image/*,.pdf" style="width:100%;font-size:13px;padding:8px;border:1.5px solid #7dd3fc;border-radius:8px;background:#f8fcff;height:40px"></div>
                        <div style="flex:0 0 200px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#6f42c1">Scanner</label><button type="button" class="btn-scanner" onclick="avviaScansionePC('scansione_base64_modifica', 'status_scan_modifica')" style="width:100%;font-size:12px;padding:10px 12px;background:#6f42c1;height:44px;border-radius:6px;font-weight:bold;color:white;border:none;cursor:pointer">🖨️ Avvia Scanner PC Diretto</button><span id="status_scan_modifica" class="scan-status" style="font-size:10px;color:#28a745;font-weight:bold">✓ Documento acquisito!</span></div>
                        <div style="display:flex;gap:6px;align-items:center"><a id="btn_vedi_file" target="_blank" style="display:none; background-color:#007bff; color:white; padding:8px 12px; border-radius:6px; font-size:11px; font-weight:bold; text-decoration:none;">👁 Vedi Foto / Documento</a><button type="button" id="btn_stampa_allegato" style="display:none; background-color:#6c757d; color:white; padding:8px 12px; border-radius:6px; font-size:11px; font-weight:bold; border:none;" onclick="stampaFileAllegato()">🖨️ Stampa Allegato</button></div>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:8px;">
                        <div style="display:flex; gap:8px; width:100%;">
                            <button type="button" onclick="chiudiModale()" style="flex:1; background:#f1f5f9;color:#334155;border:1.5px solid #cbd5e1;height:44px;border-radius:10px;font-weight:700;cursor:pointer">✕ Annulla</button>
                            <button type="submit" id="btnAggiornaIntervento" style="flex:1; background:linear-gradient(180deg, #22c55e 0%, #16a34a 100%);color:white;height:44px;border-radius:10px;font-weight:800;border:none;box-shadow:0 4px 12px rgba(34,197,94,0.3);cursor:pointer">✓ Aggiorna</button>
                        </div>
                        <div style="display:flex; gap:8px; width:100%;">
                            <button type="button" onclick="stampaRapporto()" style="flex:1; background:#17a2b8; height:42px;border-radius:8px;font-weight:700;color:white;border:none;cursor:pointer">🖨️ Stampa</button>
                            <button type="button" onclick="inviaRapportoEmail()" style="flex:1; background:#28a745; height:42px;border-radius:8px;font-weight:700;color:white;border:none;cursor:pointer">✉️ Invia Mail</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <script>
                try {
            const statoEl = document.getElementById('modal_stato');
            if(statoEl) statoEl.addEventListener('change', function() {
                let ch = document.getElementById('modal_data_chiusura');
                if (!ch) return;
                if (this.value == '1' || this.value == '5') {
                    if (!ch.value) {
                        const adesso = new Date();
                        adesso.setMinutes(adesso.getMinutes() - adesso.getTimezoneOffset());
                        ch.value = adesso.toISOString().slice(0, 16);
                    }
                    setTimeout(function(){ try{ aggiornaOreLavorative(); }catch(e){} }, 100);
                } else {
                    ch.value = '';
                }
            });
        } catch(e){ console.error('stato listener', e); }
        function aggiornaRiepilogoFiltri(){
            try{
                const box=document.getElementById('filtri_box');
                const inline=document.getElementById('filtri-attivi-inline');
                if(!box||!inline) return;
                if(box.classList.contains('mostra')){ inline.style.display='none'; inline.innerHTML=''; return; }
                const badges=[];
                document.querySelectorAll('#filtri_box .btn-filtro.active').forEach(function(el){
                    const t=(el.textContent||'').trim();
                    if(!t) return;
                    const low=t.toLowerCase();
                    if(low==='tutti') return;
                    let cls='badge-filtro-attivo ';
                    if(low==='sì'||low==='si') cls+='fatt-si';
                    else if(low==='no') cls+='fatt-no';
                    else cls+='stato';
                    const esc=t.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
                    badges.push('<span class="'+cls+'">'+esc+'</span>');
                });
                const fr=document.getElementById('filtro_rapido');
                if(fr && fr.value.trim()!==''){
                    const v=fr.value.trim().replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
                    badges.push('<span class="badge-filtro-attivo search">🔍 '+v+'</span>');
                }
                if(badges.length===0){ inline.style.display='none'; inline.innerHTML=''; return; }
                inline.innerHTML=badges.join('');
                inline.style.display='flex';
            }catch(e){ console.warn('riepilogo filtri', e); }
        }

        function toggleFiltri() {
            let box = document.getElementById('filtri_box');
            box.classList.toggle('mostra');
            if (box.classList.contains('mostra')) {
                sessionStorage.setItem('filtriAperti', 'true');
            } else {
                sessionStorage.removeItem('filtriAperti');
            }
            setTimeout(aggiornaRiepilogoFiltri, 20);
        }

        function toggleFullscreenStorico() {
            let sezione = document.querySelector('.sezione-storico');
            let btn = document.getElementById('btn_fullscreen');
            sezione.classList.toggle('fullscreen-attivo');
            if (sezione.classList.contains('fullscreen-attivo')) {
                btn.innerHTML = '✖ Chiudi Schermo Intero';
                document.body.style.overflow = 'hidden'; 
                sessionStorage.setItem('storico_fullscreen', 'true');
            } else {
                btn.innerHTML = '⛶ Espandi';
                document.body.style.overflow = '';
                sessionStorage.setItem('storico_fullscreen', 'false');
            }
        }

        function stampaRapporto() {
            let id = document.getElementById('modal_id').value;
            if (!id) return;
            let iframe = document.getElementById('iframeStampa');
            iframe.src = 'stampa_intervento.php?id=' + id;
            document.getElementById('modalStampa').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
        function chiudiStampa() {
            document.getElementById('modalStampa').style.display = 'none';
            document.getElementById('iframeStampa').src = '';
            document.body.style.overflow = '';
        }
        function stampaDaModale() {
            let iframe = document.getElementById('iframeStampa');
            if (iframe && iframe.contentWindow) {
                try { iframe.contentWindow.focus(); iframe.contentWindow.print(); }
                catch(e) { iframe.contentWindow.print(); }
            }
        }

                function inviaRapportoEmail() {
            let id = document.getElementById('modal_id').value;
            if (!id) return;
            let isMobile = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent) || window.innerWidth <= 768;
            if (isMobile) {
                sessionStorage.setItem('riapri_modale_id', id);
                window.location.href = 'invia_email.php?id=' + id;
            } else {
                fetch('invia_email.php?id=' + id + '&json=1')
                    .then(response => response.json())
                    .then(data => {
                        if (data && data.mailto) {
                            window.location.href = data.mailto;
                        }
                    })
                    .catch(err => console.error("Errore mail:", err));
            }
        }

        function stampaFileAllegato() {
            let url = document.getElementById('btn_vedi_file').getAttribute('data-url');
            if (url) {
                let iframe = document.getElementById('iframe_stampa_allegato');
                if (!iframe) {
                    iframe = document.createElement('iframe');
                    iframe.id = 'iframe_stampa_allegato';
                    iframe.style.position = 'fixed';
                    iframe.style.right = '0';
                    iframe.style.bottom = '0';
                    iframe.style.width = '0';
                    iframe.style.height = '0';
                    iframe.style.border = '0';
                    document.body.appendChild(iframe);
                }
                iframe.src = url;
                iframe.onload = function() {
                    setTimeout(function() {
                        iframe.contentWindow.focus();
                        iframe.contentWindow.print();
                    }, 300);
                };
            }
        }

        function pulisciCliente(inputId, hiddenId) {
            document.getElementById(inputId).value = '';
            document.getElementById(hiddenId).value = '';
        }

        window.addEventListener('DOMContentLoaded', () => {
            // display minuti init
            let mainOreInit = document.getElementById('main_ore');
            if (mainOreInit) aggiornaDisplayMinuti('main_ore','display_minuti_main');

            // listener per ricalcolo automatico ore quando cambi date in modale
            let modalData = document.getElementById('modal_data');
            let modalChiusura = document.getElementById('modal_data_chiusura');
            try { if (modalData) modalData.addEventListener('change', function(){ try{ if(['1','5'].includes(document.getElementById('modal_stato').value)) aggiornaOreLavorative(); }catch(e){} }); } catch(e){}
            try { if (modalChiusura) modalChiusura.addEventListener('change', function(){ try{ aggiornaOreLavorative(); }catch(e){} }); } catch(e){}
            try { if (modalData) modalData.addEventListener('input', function(){ try{ if(['1','5'].includes(document.getElementById('modal_stato').value)) aggiornaOreLavorative(); }catch(e){} }); } catch(e){}
            try { if (modalChiusura) modalChiusura.addEventListener('input', function(){ try{ aggiornaOreLavorative(); }catch(e){} }); } catch(e){}

            sessionStorage.removeItem('riapri_modale_id');
            if (sessionStorage.getItem('storico_fullscreen') === 'true') {
                let sezione = document.querySelector('.sezione-storico');
                let btn = document.getElementById('btn_fullscreen');
                if(sezione && btn) {
                    sezione.classList.add('fullscreen-attivo');
                    btn.innerHTML = '✖ Chiudi Schermo Intero';
                    document.body.style.overflow = 'hidden';
                }
            }
            if (sessionStorage.getItem('filtriAperti') === 'true') {
                document.getElementById('filtri_box').classList.add('mostra');
            }
            // SENIOR: badge filtri attivi quando filtri chiusi
            setTimeout(function(){ try{ aggiornaRiepilogoFiltri(); }catch(e){} }, 120);
            try{
                const fr=document.getElementById('filtro_rapido');
                if(fr){ fr.addEventListener('input', function(){ const b=document.getElementById('filtri_box'); if(b && !b.classList.contains('mostra')){ try{ aggiornaRiepilogoFiltri(); }catch(e){} } }); }
            }catch(e){}
            let prefillId = document.getElementById('main_cliente').value;
            if(prefillId) { impostaRicercaClienteDaId(prefillId, 'main_cliente_search', 'main_cliente'); }
        });

        setInterval(function() {
            let containerAttivo = document.querySelector('.container-superiore').classList.contains('attivo'); 
            let modificaAperta = document.getElementById('finestraModifica').style.display === 'flex';
            let assetAperto = false; // modalAsset rimosso - senior fix
            let scadenzeAperto = document.getElementById('modalScadenze').style.display === 'flex';
            let chatAperta = false;
            try{
                let mc = document.getElementById('modalChatIntervento');
                chatAperta = mc && (mc.classList.contains('show') || mc.style.display === 'flex' || mc.style.display === 'block');
            }catch(e){}
            let isFocused = document.activeElement && ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement.tagName);
            if (!containerAttivo && !modificaAperta && !assetAperto && !scadenzeAperto && !chatAperta && !isFocused) {
                window.location.reload();
            }
        }, 120000);

        function apriNuovoIntervento() {
            // SENIOR 2026-12: reset per nuovo intervento - stato sbloccato
            try{
                let statoEl = document.getElementById('modal_stato');
                if(statoEl){ statoEl.removeAttribute('data-original-stato'); statoEl.disabled=false; statoEl.style.background=''; statoEl.style.cursor=''; statoEl.style.opacity=''; }
                let b=document.getElementById('btnAggiornaIntervento'); if(b){ b.disabled=false; b.style.opacity=''; b.style.cursor=''; b.style.background=''; b.style.pointerEvents=''; b.title=''; }
                // reset anche modal nuovo
                let btnNew = document.querySelector('#modalNuovoIntervento button[type="submit"]');
                if(btnNew){ btnNew.disabled=false; btnNew.style.opacity=''; btnNew.style.cursor=''; btnNew.style.background=''; btnNew.style.pointerEvents=''; }
            }catch(e){}
            let overlay = document.getElementById('modalNuovoIntervento');
            let inner = document.querySelector('#modalNuovoIntervento .container-superiore');
            if(!inner) inner = document.querySelector('.container-superiore');
            if(overlay){ overlay.classList.add('show'); overlay.style.display='flex'; }
            if(inner){ inner.classList.add('attivo'); inner.style.display='block'; }
            document.body.classList.add('modal-open'); document.body.style.overflow='hidden';
            // SENIOR 2026-12: reset Salva per nuovo intervento (sempre abilitato) - ADDITIVO
            try{
                let formNew = document.querySelector('#modalNuovoIntervento form');
                let btnNew = formNew ? formNew.querySelector('button[type="submit"]') : document.querySelector('#modalNuovoIntervento button[type="submit"]');
                if(btnNew){ btnNew.disabled=false; btnNew.style.opacity=''; btnNew.style.cursor=''; btnNew.style.background=''; btnNew.title=''; }
            }catch(e){}
        }
        function apriMaterialeDaIntervento(tipo){
  var cliente = '', idInt = '', dataInt = '';
  if(tipo === 'nuovo'){
    var c1 = document.getElementById('main_cliente_search');
    var id1 = document.getElementById('main_id_intervento');
    var d1 = document.getElementById('main_data_intervento');
    cliente = c1 ? c1.value.trim() : '';
    idInt = id1 ? id1.value.trim() : '';
    dataInt = d1 ? d1.value : '';
  } else {
    var c2 = document.getElementById('modal_cliente_search');
    var id2 = document.getElementById('modal_id');
    var d2 = document.getElementById('modal_data');
    cliente = c2 ? c2.value.trim() : '';
    idInt = id2 ? id2.value.trim() : '';
    dataInt = d2 ? d2.value : '';
  }
  if(!cliente){ alert('Seleziona prima un cliente.'); return false; }
  if(!idInt){
    alert('Salva prima l\'intervento: il numero intervento viene assegnato al salvataggio.\nDopo aver salvato, riapri l\'intervento (clicca sulla sua riga) e potrai collegare il documento materiale al suo numero.');
    return false;
  }
  var data = '';
  if(dataInt && dataInt.length >= 10) data = dataInt.substring(0,10);
  var url = 'materiale.php?cliente=' + encodeURIComponent(cliente) + '&intervento=' + encodeURIComponent(idInt) + '&iframe=1&from=dashboard';
  if(data) url += '&data=' + encodeURIComponent(data);
  var overlay = document.getElementById('modalMateriale');
  var iframe = document.getElementById('iframeMateriale');
  var titolo = document.getElementById('titoloMaterialeIframe');
  if(titolo) titolo.textContent = '🧾 Materiale - Intervento #' + idInt + ' - ' + cliente;
  if(iframe) iframe.src = url;
  if(overlay){ overlay.style.display = 'flex'; }
  document.body.classList.add('modal-open');
  return false;
}
function chiudiMaterialeIframe(){
  var overlay = document.getElementById('modalMateriale');
  var iframe = document.getElementById('iframeMateriale');
  if(overlay) overlay.style.display = 'none';
  if(iframe) iframe.src = 'about:blank';
  // Non chiudiamo la modale intervento sotto: restiamo sull'intervento che ha chiamato materiale
  // Se non c'e' nessuna modale intervento aperta, togliamo il blocco scroll
  var nuovoAperto = document.getElementById('modalNuovoIntervento');
  var modAperta = document.getElementById('finestraModifica');
  var interventoAperto = (nuovoAperto && nuovoAperto.style.display !== 'none' && nuovoAperto.classList.contains('show')) || (modAperta && modAperta.style.display !== 'none' && getComputedStyle(modAperta).display !== 'none');
  if(!interventoAperto){ document.body.classList.remove('modal-open'); document.body.style.overflow=''; }
  return false;
}
function tornaAInterventoDaMateriale(){ return chiudiMaterialeIframe(); }
// Se materiale.php dentro l'iframe chiede di tornare all'intervento, chiudi l'iframe
window.addEventListener('message', function(e){
  try{
    var d = e.data;
    if(d === 'chiudiMateriale' || d === 'tornaIntervento' || (d && (d.type === 'chiudiMateriale' || d.type === 'tornaIntervento'))){ chiudiMaterialeIframe(); }
  }catch(err){}
});
function chiudiNuovoIntervento() {
            let overlay = document.getElementById('modalNuovoIntervento');
            let inner = document.querySelector('#modalNuovoIntervento .container-superiore');
            if(!inner) inner = document.querySelector('.container-superiore');
            if(overlay){ overlay.classList.remove('show'); overlay.style.display='none'; }
            if(inner){ inner.classList.remove('attivo'); }
            document.body.classList.remove('modal-open'); document.body.style.overflow='';
        }

        


        function formatOreMinuti(ore) {
            ore = parseFloat(ore) || 0;
            let minutiTot = Math.round(ore * 60);
            let h = Math.floor(minutiTot / 60);
            let m = minutiTot % 60;
            if (h === 0 && m === 0) return '0 min';
            if (h === 0) return m + ' min';
            if (m === 0) return h + 'h = ' + minutiTot + ' min';
            return h + 'h ' + m + 'm = ' + minutiTot + ' min';
        }
        function aggiornaDisplayMinuti(inputId, displayId) {
            let val = document.getElementById(inputId)?.value;
            let disp = document.getElementById(displayId);
            if (!disp) return;
            let ore = parseFloat(val) || 0;
            if (ore <= 0) {
                disp.textContent = '';
                disp.style.display = 'none';
            } else {
                disp.textContent = formatOreMinuti(ore);
                disp.style.display = 'inline';
            }
        }
                // SENIOR: Calcolo ore lavorative Lun-Ven 9-13 e 15-19 - FIX DEFINITIVO
        function calcolaOreLavorative(startValue, endValue) {
            if (!startValue || !endValue) return 0;
            const start = new Date(startValue);
            const end = new Date(endValue);
            if (isNaN(start.getTime()) || isNaN(end.getTime()) || start >= end) return 0;
            let totalMinutes = 0;
            let current = new Date(start);
            current.setHours(0,0,0,0);
            const endDay = new Date(end);
            endDay.setHours(0,0,0,0);
            const startDayOnly = new Date(start);
            startDayOnly.setHours(0,0,0,0);
            while (current <= endDay) {
                const dayOfWeek = current.getDay();
                if (dayOfWeek >= 1 && dayOfWeek <= 5) {
                    const intervals = [[9,13],[15,19]];
                    for (let [hStart, hEnd] of intervals) {
                        let intervalStart = new Date(current); intervalStart.setHours(hStart,0,0,0);
                        let intervalEnd = new Date(current); intervalEnd.setHours(hEnd,0,0,0);
                        let effectiveStart = intervalStart;
                        let effectiveEnd = intervalEnd;
                        if (current.getTime() === startDayOnly.getTime() && start > intervalStart) effectiveStart = new Date(start);
                        if (current.getTime() === endDay.getTime() && end < intervalEnd) effectiveEnd = new Date(end);
                        if (effectiveEnd > effectiveStart) totalMinutes += (effectiveEnd - effectiveStart) / 60000;
                    }
                }
                current.setDate(current.getDate()+1);
            }
            let hours = totalMinutes / 60;
            hours = Math.ceil(hours * 4) / 4;
            if (hours > 0 && hours < 0.25) hours = 0.25;
            return Math.round(hours * 100) / 100;
        }
        function aggiornaOreLavorative() {
            const dataInizioEl = document.getElementById('modal_data');
            const dataChiusuraEl = document.getElementById('modal_data_chiusura');
            const oreInput = document.getElementById('modal_ore');
            if (!dataInizioEl || !dataChiusuraEl || !oreInput) return;
            const dataInizio = dataInizioEl.value;
            const dataChiusura = dataChiusuraEl.value;
            if (!dataInizio || !dataChiusura) return;
            const statoEl = document.getElementById('modal_stato');
            const stato = statoEl ? statoEl.value : '0';
            if (stato !== '1' && stato !== '5') return;
            const oreCalcolate = calcolaOreLavorative(dataInizio, dataChiusura);
            if (oreCalcolate > 0) {
                oreInput.value = oreCalcolate;
                if (typeof aggiornaDisplayMinuti === 'function') aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
            }
        }
        function calcolaOreDaDate() { try{ aggiornaOreLavorative(); }catch(e){} }
        
function _origApriModificaDashboard(riga) {

            try {
                if(!riga) return;
                let idEl = document.getElementById('modal_id');
                if(idEl) idEl.value = riga.getAttribute('data-id') || '';
                let dataEl = document.getElementById('modal_data');
                if(dataEl) dataEl.value = riga.getAttribute('data-data') || '';
                let dataChiusura = riga.getAttribute('data-data-chiusura') || '';
                let dataChiusuraEl = document.getElementById('modal_data_chiusura');
                if(dataChiusuraEl) dataChiusuraEl.value = dataChiusura;
                try{ 
                    if(typeof impostaRicercaClienteDaId==='function'){
                        impostaRicercaClienteDaId(riga.getAttribute('data-cliente'), 'modal_cliente_search', 'modal_cliente');
                    }
                }catch(e){ console.warn('cliente', e); }
                try{ document.getElementById('modal_accettatore').value = riga.getAttribute('data-accettatore') || ''; }catch(e){}
                try{ document.getElementById('modal_tecnico').value = riga.getAttribute('data-tecnico') || ''; }catch(e){}
                try{ document.getElementById('modal_servizio').value = riga.getAttribute('data-servizio') || ''; }catch(e){}
                try{ document.getElementById('modal_tipo').value = riga.getAttribute('data-tipo') || ''; }catch(e){}
                try{ document.getElementById('modal_stato').value = riga.getAttribute('data-stato') || '0'; }catch(e){}
                // SENIOR 2026-10: blocco stato + disabilita Salva se Risolto/Annullato/Rimandato/Fatturato - FIX SEMPLICE DEFINITIVO
                try{
                    let statoElMod = document.getElementById('modal_stato');
                    let statoVal = String(riga.getAttribute('data-stato') || '0');
                    // Salva originale per global script
                    statoElMod.setAttribute('data-original-stato', statoVal);
                    if(['0','2'].includes(statoVal)){
                        // APERTO o SOSPESO: permetti cambio stato e attiva Salva
                        statoElMod.disabled = false;
                        statoElMod.style.background = '';
                        statoElMod.style.cursor = '';
                        statoElMod.style.opacity = '';
                        statoElMod.title = '';
                        let btnSalva = document.getElementById('btnAggiornaIntervento');
                        if(btnSalva){
                            btnSalva.disabled = false;
                            btnSalva.style.opacity = '';
                            btnSalva.style.cursor = '';
                            btnSalva.style.background = '';
                            btnSalva.style.pointerEvents = '';
                            btnSalva.title = '';
                        }
                        if(typeof showToast === 'function') showToast('Stato '+ (statoElMod.options[statoElMod.selectedIndex]?.text || statoVal) +' - modifica consentita','success',2000);
                    } else {
                        // RISOLTO, ANNULLATO, RIMANDATO, FATTURATO: blocca cambio e Salva
                        statoElMod.disabled = true;
                        statoElMod.style.background = '#f1f5f9';
                        statoElMod.style.cursor = 'not-allowed';
                        statoElMod.style.opacity = '0.7';
                        statoElMod.title = 'Stato '+statoVal+' bloccato - variazione non consentita';
                        let btnSalva = document.getElementById('btnAggiornaIntervento');
                        if(btnSalva){
                            btnSalva.disabled = true;
                            btnSalva.style.opacity = '0.4';
                            btnSalva.style.cursor = 'not-allowed';
                            btnSalva.style.background = '#94a3b8';
                            btnSalva.style.pointerEvents = 'none';
                            btnSalva.title = 'Salvataggio disabilitato: intervento '+ (statoElMod.options[statoElMod.selectedIndex]?.text || statoVal);
                        }
                        if(typeof showToast === 'function') showToast('Stato bloccato: '+ (statoElMod.options[statoElMod.selectedIndex]?.text || statoVal) +' - modifica non consentita','warning',3500);
                    }
                }catch(e){ console.warn('blocco stato+salva', e); }
                try{ if(typeof window.aggiornaBloccoSalvaDashboard==='function'){ setTimeout(window.aggiornaBloccoSalvaDashboard, 50); setTimeout(window.aggiornaBloccoSalvaDashboard, 200); } }catch(e){}
                try{ document.getElementById('modal_costo').value = riga.getAttribute('data-costo') || ''; }catch(e){}
                try{ document.getElementById('modal_fattura').checked = riga.getAttribute('data-fatturare') == '1'; }catch(e){}
                try{ document.getElementById('modal_ore').value = riga.getAttribute('data-ore') || ''; }catch(e){}
                try{ if(typeof aggiornaDisplayMinuti==='function') aggiornaDisplayMinuti('modal_ore','display_minuti_modale'); }catch(e){}
                let notaOrig = riga.getAttribute('data-note') || '';
                try{
                    let modalNoteEl = document.getElementById('modal_note');
                    if(modalNoteEl){
                        modalNoteEl.value = notaOrig;
                        let isRevisione = notaOrig.toLowerCase().includes('revisione asset');
                        modalNoteEl.setAttribute('data-original', notaOrig);
                        modalNoteEl.setAttribute('data-is-revisione', isRevisione ? '1' : '0');
                        modalNoteEl.readOnly = false;
                        modalNoteEl.style.background = '';
                        modalNoteEl.style.borderColor = '';
                    }
                }catch(e){}
                setTimeout(function(){
                    try{
                        let assetContainer = document.getElementById('asset_selector_modal');
                        let modalNoteEl = document.getElementById('modal_note');
                        let isRevisione = (modalNoteEl && modalNoteEl.getAttribute('data-is-revisione')==='1') || notaOrig.toLowerCase().includes('revisione asset');
                        if(assetContainer){
                            let cbs = assetContainer.querySelectorAll('input[type=checkbox]');
                            cbs.forEach(function(cb){
                                if(isRevisione){
                                    cb.disabled = true;
                                    cb.style.pointerEvents = 'none';
                                    let lbl = cb.closest('label');
                                    if(lbl){ lbl.style.opacity='0.6'; lbl.style.pointerEvents='none'; lbl.style.cursor='not-allowed'; lbl.title='Asset bloccati per revisione asset'; }
                                } else {
                                    cb.disabled = false;
                                    cb.style.pointerEvents = '';
                                    let lbl = cb.closest('label');
                                    if(lbl){ lbl.style.opacity=''; lbl.style.pointerEvents=''; lbl.style.cursor=''; lbl.title=''; }
                                }
                            });
                            let allLinks = document.querySelectorAll('#asset_selector_modal ~ a, .fg-asset a');
                            allLinks.forEach(function(a){
                                if(a.textContent.toLowerCase().includes('deseleziona')){
                                    a.style.display = isRevisione ? 'none' : '';
                                    a.style.pointerEvents = isRevisione ? 'none' : '';
                                }
                            });
                        }
                        if(isRevisione){
                            let existingBanner = document.getElementById('banner_revisione_asset');
                            if(!existingBanner && modalNoteEl){
                                let banner = document.createElement('div');
                                banner.id = 'banner_revisione_asset';
                                banner.style.cssText = 'background:linear-gradient(90deg,#ff00ff,#ff66ff); color:#fff; padding:8px 12px; border-radius:6px; font-weight:bold; font-size:12px; margin-bottom:8px; text-align:center;';
                                banner.innerHTML = '🔒 Revisione Asset: asset bloccati, note esistenti non modificabili - puoi solo aggiungere nuovo testo in coda';
                                let noteGroup = modalNoteEl.closest('.form-group') || modalNoteEl.parentElement;
                                if(noteGroup) noteGroup.insertBefore(banner, modalNoteEl);
                            }
                            if(modalNoteEl){
                                modalNoteEl.placeholder = 'Note esistenti bloccate - aggiungi solo nuovo testo in coda...';
                                modalNoteEl.style.background = '#fff0ff';
                                modalNoteEl.style.borderColor = '#ff00ff';
                            }
                        } else {
                            let b = document.getElementById('banner_revisione_asset');
                            if(b) b.remove();
                            if(modalNoteEl) modalNoteEl.placeholder = '';
                        }
                    }catch(e){ console.warn('asset revisione', e); }
                }, 150);
                try{
                    if (document.getElementById('modal_data').value && document.getElementById('modal_data_chiusura').value) {
                        if(typeof calcolaOreDaDate==='function') calcolaOreDaDate();
                    } else {
                        if(typeof aggiornaDisplayMinuti==='function') aggiornaDisplayMinuti('modal_ore','display_minuti_modale');
                    }
                }catch(e){}
                try{
                    let allegato = riga.getAttribute('data-allegato');
                    let btnVedi = document.getElementById('btn_vedi_file');
                    let btnStampa = document.getElementById('btn_stampa_allegato');
                    if(allegato && allegato.trim() !== ""){
                        if(btnVedi){ btnVedi.href = allegato; btnVedi.setAttribute('data-url', allegato); btnVedi.style.display = 'inline-block'; }
                        if(btnStampa) btnStampa.style.display = 'inline-block';
                    } else {
                        if(btnVedi){ btnVedi.href = "#"; btnVedi.removeAttribute('data-url'); btnVedi.style.display = 'none'; }
                        if(btnStampa) btnStampa.style.display = 'none';
                    }
                }catch(e){}
            }catch(e){
                console.error('apriModifica critical error', e);
            } finally {
                try{
                    let mod = document.getElementById('finestraModifica');
                    if(mod){
                        mod.style.display = 'flex';
                        mod.classList.add('show');
                        mod.style.zIndex = '10010';
                        document.body.style.overflow = 'hidden';
                        // Scroll top per mobile
                        mod.scrollTop = 0;
                    }
                }catch(e){ console.error('show modal error', e); }
            }
        
}

        


        
        // ✅ DOPPIO TAP MOLTO FUNZIONALE - SENIOR 2026 - SELEZIONE + APERTURA MODALE
        (function(){
            if(!window._origApriModificaDashboard2){ window._origApriModificaDashboard2 = window.apriModifica; }
            if(!window._origApriModificaDashboard){ window._origApriModificaDashboard = window._origApriModificaDashboard2; }
            let lastTap = {id:null, time:0, x:0, y:0};
            let tapTimeout = null;
            let touchStartPos = {x:0, y:0};
            let isTouchMoving = false;
            let selectedRow = null;
            function getId(row){ try{ return row.getAttribute('data-id') || ''; }catch(e){return '';} }
            function selectRow(row){
                try{
                    document.querySelectorAll('tr.riga-selezionata').forEach(r=>r.classList.remove('riga-selezionata'));
                    if(row){ row.classList.add('riga-selezionata'); selectedRow = row; }
                }catch(e){}
            }
            function openModal(row){
                try{
                    selectRow(row);
                    try{ if(navigator.vibrate) navigator.vibrate(30); }catch(e){}
                    const orig = window._origApriModificaDashboard2 || window._origApriModificaDashboard;
                    if(typeof orig === 'function') orig(row);
                }catch(e){}
            }
            function isDoubleTap(row, x, y){
                const id = getId(row);
                const now = Date.now();
                const dt = now - lastTap.time;
                const dist = Math.hypot(x - lastTap.x, y - lastTap.y);
                return id && lastTap.id === id && dt < 400 && dist < 35;
            }
            window.apriModifica = function(row){
                try{
                    if(!row) return;
                    const rect = row.getBoundingClientRect();
                    const cx = rect.left + rect.width/2;
                    const cy = rect.top + rect.height/2;
                    if(isDoubleTap(row, cx, cy)){
                        lastTap = {id:null, time:0, x:0, y:0};
                        clearTimeout(tapTimeout);
                        openModal(row);
                    }else{
                        selectRow(row);
                        lastTap = {id:getId(row), time:Date.now(), x:cx, y:cy};
                        if(!sessionStorage.getItem('dtHintShown')){
                            try{ if(typeof showToast==='function') showToast('Tocca di nuovo per aprire','info',1800); }catch(e){}
                            try{ sessionStorage.setItem('dtHintShown','1'); }catch(e){}
                        }
                        clearTimeout(tapTimeout);
                        tapTimeout = setTimeout(()=>{ lastTap = {id:null, time:0, x:0, y:0}; }, 500);
                    }
                }catch(e){ try{ if(window._origApriModificaDashboard2) window._origApriModificaDashboard2(row); }catch(ee){} }
            };
            document.addEventListener('dblclick', function(e){
                if(e.target.closest('.chat-id-link, .btn-chat-open')) return;
                const row = e.target.closest('tr.riga-cliccabile, tr.riga-revisione-asset');
                if(row){ e.preventDefault(); e.stopPropagation(); openModal(row); }
            }, true);
            const container = document.getElementById('tabellaScroll');
            if(container){
                container.addEventListener('touchstart', function(e){
                    if(e.touches.length!==1) return;
                    const t = e.touches[0];
                    touchStartPos = {x:t.clientX, y:t.clientY};
                    isTouchMoving = false;
                }, {passive:true});
                container.addEventListener('touchmove', function(e){
                    if(!touchStartPos) return;
                    const t = e.touches[0];
                    if(Math.abs(t.clientX - touchStartPos.x)>12 || Math.abs(t.clientY - touchStartPos.y)>12) isTouchMoving = true;
                }, {passive:true});
                container.addEventListener('touchend', function(e){
                    if(e.target.closest('.chat-id-link, .btn-chat-open')) return;
                    const row = e.target.closest('tr.riga-cliccabile, tr.riga-revisione-asset');
                    if(!row) return;
                    if(isTouchMoving){ isTouchMoving=false; return; }
                    if(e.cancelable) e.preventDefault();
                    const t = e.changedTouches[0];
                    const x = t.clientX, y = t.clientY;
                    if(isDoubleTap(row, x, y)){
                        lastTap = {id:null, time:0, x:0, y:0};
                        clearTimeout(tapTimeout);
                        openModal(row);
                    }else{
                        selectRow(row);
                        lastTap = {id:getId(row), time:Date.now(), x:x, y:y};
                        if(!sessionStorage.getItem('dtHintShown')){
                            try{ if(typeof showToast==='function') showToast('Doppio tocco per aprire','info',1800); }catch(e){}
                            try{ sessionStorage.setItem('dtHintShown','1'); }catch(e){}
                        }
                        clearTimeout(tapTimeout);
                        tapTimeout = setTimeout(()=>{ lastTap = {id:null, time:0, x:0, y:0}; }, 500);
                    }
                }, {passive:false});
            }
            document.addEventListener('click', function(e){
                // SENIOR FIX: non intercettare click su chat - lascia passare a apriChatIntervento
                if(e.target.closest('.chat-id-link, .btn-chat-open')) return;
                const row = e.target.closest('tr.riga-cliccabile, tr.riga-revisione-asset');
                if(!row){
                    if(!e.target.closest('#finestraModifica') && !e.target.closest('.modal') && !e.target.closest('.modal-nuovo-overlay')){
                        document.querySelectorAll('tr.riga-selezionata').forEach(r=>r.classList.remove('riga-selezionata'));
                        selectedRow = null;
                    }
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                if(e.stopImmediatePropagation) e.stopImmediatePropagation();
                const x = e.clientX, y = e.clientY;
                if(isDoubleTap(row, x, y)){
                    lastTap = {id:null, time:0, x:0, y:0};
                    clearTimeout(tapTimeout);
                    openModal(row);
                }else{
                    selectRow(row);
                    lastTap = {id:getId(row), time:Date.now(), x:x, y:y};
                    clearTimeout(tapTimeout);
                    tapTimeout = setTimeout(()=>{ lastTap = {id:null, time:0, x:0, y:0}; }, 500);
                }
            }, true);
            document.addEventListener('keydown', function(e){
                if(e.key === 'Enter' && selectedRow && !(document.activeElement && document.activeElement.matches('input, textarea, select'))){
                    e.preventDefault();
                    openModal(selectedRow);
                }
                if(e.key === 'Escape'){
                    document.querySelectorAll('tr.riga-selezionata').forEach(r=>r.classList.remove('riga-selezionata'));
                    selectedRow = null;
                    lastTap = {id:null, time:0, x:0, y:0};
                }
            });
            console.log('Doppio tap molto funzionale inizializzato');
        })();

        function chiudiModale() { 
            try{
                let mod = document.getElementById('finestraModifica');
                if(mod){
                    mod.style.display = 'none'; 
                    mod.classList.remove('show');
                }
                document.body.style.overflow = '';
                document.body.style.overflowY = '';
                document.documentElement.style.overflow = '';
            }catch(e){ console.warn('chiudiModale', e); }
            try{
                let b = document.getElementById('banner_revisione_asset');
                if(b) b.remove();
            }catch(e){}
        }
        // Alias per compatibilità mobile/desktop
        window.chiudiModale = chiudiModale;

        
        

        
        // SENIOR: enforcement note append-only per revisione asset
        (function(){
            let modalNote = document.getElementById('modal_note');
            if(!modalNote) return;
            modalNote.addEventListener('keydown', function(e){
                try{
                    let isRev = this.getAttribute('data-is-revisione') === '1';
                    if(!isRev) return;
                    let orig = this.getAttribute('data-original') || '';
                    let start = this.selectionStart;
                    let end = this.selectionEnd;
                    if(start < orig.length || end < orig.length){
                        if(e.key === 'Backspace' || e.key === 'Delete' || (e.key.length === 1 && !e.ctrlKey && !e.metaKey)){
                            if(start < orig.length){
                                e.preventDefault();
                                if(e.key.length === 1){
                                    this.setSelectionRange(this.value.length, this.value.length);
                                }
                                return false;
                            }
                        }
                    }
                }catch(err){}
            });
            modalNote.addEventListener('input', function(){
                try{
                    let isRev = this.getAttribute('data-is-revisione') === '1';
                    if(!isRev) return;
                    let orig = this.getAttribute('data-original') || '';
                    if(orig === '') return;
                    if(!this.value.startsWith(orig)){
                        let extra = '';
                        if(this.value.length > orig.length){
                            extra = this.value;
                            if(extra.includes(orig)){
                                extra = extra.replace(orig, '');
                            }
                        }
                        let newVal = orig;
                        if(extra.trim() !== ''){
                            let cleanExtra = extra;
                            if(cleanExtra.trim().length > 0){
                                newVal = orig + (orig.endsWith('\n') ? '' : '\n') + cleanExtra.replace(/^\n+/, '');
                            }
                        }
                        this.value = newVal;
                        this.setSelectionRange(this.value.length, this.value.length);
                    }
                }catch(err){}
            });
            modalNote.addEventListener('paste', function(e){
                try{
                    let isRev = this.getAttribute('data-is-revisione') === '1';
                    if(!isRev) return;
                    let orig = this.getAttribute('data-original') || '';
                    let start = this.selectionStart;
                    if(start < orig.length){
                        e.preventDefault();
                        let paste = (e.clipboardData || window.clipboardData).getData('text');
                        this.value = this.value + (this.value.endsWith('\n') ? '' : '\n') + paste;
                        this.setSelectionRange(this.value.length, this.value.length);
                        this.dispatchEvent(new Event('input'));
                    }
                }catch(err){}
            });
        })();


        function caricaAssetPerClienteMain(clienteId, selectedIds = []) {
            const container = document.getElementById('asset_selector_main');
            const countEl = document.getElementById('asset_count_main');
            if (!container) return;
            if (!clienteId) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small>';
                if(countEl) countEl.textContent = '0 asset selezionati';
                return;
            }
            const assets = ASSET_ALL.filter(a => String(a.cliente_id) === String(clienteId));
            if (assets.length === 0) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Nessun asset disponibile per questo cliente</small>';
                if(countEl) countEl.textContent = '0 asset';
                return;
            }
            const selSet = new Set(selectedIds.map(String));
            let html = '';
            assets.forEach(a => {
                const checked = selSet.has(String(a.id)) ? 'checked' : '';
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const marcaModello = [a.marca, a.modello].filter(Boolean).join(' ');
                const matrLine = a.matricola ? `Matr: ${a.matricola}` : '';
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:${checked?'#ecfeff':'white'}; border:1px solid ${checked?'#06b6d4':'#e2e8f0'}; border-radius:6px; padding:6px 8px; cursor:pointer;">
                    <input type="checkbox" name="asset_ids[]" value="${a.id}" ${checked} style="width:auto; accent-color:#0e7490;" onchange="aggiornaConteggioAssetMain(); this.closest('label').style.background=this.checked?'#ecfeff':'white'; this.closest('label').style.borderColor=this.checked?'#06b6d4':'#e2e8f0';">
                    <span><b>${(label||'Asset #'+a.id).replace(/</g,'&lt;')}</b><br><small style="color:#64748b;">${marcaModello.replace(/</g,'&lt;')}</small>${matrLine ? `<br><small style="color:#0e7490; font-weight:600;">${matrLine.replace(/</g,'&lt;')}</small>` : ''}</span>
                </label>`;
            });
            container.innerHTML = html;
            aggiornaConteggioAssetMain();
        }

        function aggiornaConteggioAssetMain() {
            const countEl = document.getElementById('asset_count_main');
            const container = document.getElementById('asset_selector_main');
            if (!container || !countEl) return;
            const checked = container.querySelectorAll('input[type=checkbox]:checked').length;
            countEl.textContent = checked + ' asset selezionat' + (checked===1?'o':'i');
        }

        // === SENIOR: ASSET LINKING LOGIC - MODALE MODIFICA ===
        const ASSET_ALL = <?= json_encode($asset_all) ?>;
        const ASSET_ALL_TUTTI = <?= json_encode($asset_all_tutti ?? $asset_all) ?>;
        const MAP_INTERVENTO_ASSET = <?= json_encode($map_intervento_asset) ?>;

        function caricaAssetPerClienteModale(clienteId, selectedIds = []) {
            const container = document.getElementById('asset_selector_modal');
            const countEl = document.getElementById('asset_count_modal');
            if (!container) return;
            if (!clienteId) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente</small>';
                if(countEl) countEl.textContent = '0 asset selezionati';
                return;
            }
            const selSet = new Set(selectedIds.map(String));
            const assetsAttivi = ASSET_ALL.filter(a => String(a.cliente_id) === String(clienteId));
            const assetsInattiviCollegati = [];
            selSet.forEach(id => {
                const isInAttivi = assetsAttivi.some(a => String(a.id) === String(id));
                if (!isInAttivi) {
                    const found = (typeof ASSET_ALL_TUTTI !== 'undefined' ? ASSET_ALL_TUTTI : ASSET_ALL).find(a => String(a.id) === String(id));
                    if (found) assetsInattiviCollegati.push(found);
                }
            });
            
            if (assetsAttivi.length === 0 && assetsInattiviCollegati.length === 0) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Nessun asset disponibile per questo cliente</small>';
                if(countEl) countEl.textContent = '0 asset';
                return;
            }
            let html = '';
            assetsAttivi.forEach(a => {
                const checked = selSet.has(String(a.id)) ? 'checked' : '';
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const marcaModello = [a.marca, a.modello].filter(Boolean).join(' ');
                const matrLine = a.matricola ? `Matr: ${a.matricola}` : '';
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:${checked?'#ecfeff':'white'}; border:1px solid ${checked?'#06b6d4':'#e2e8f0'}; border-radius:6px; padding:6px 8px; cursor:pointer; transition:.15s;">
                    <input type="checkbox" name="asset_ids[]" value="${a.id}" ${checked} style="width:auto; accent-color:#0e7490;" onchange="aggiornaConteggioAsset(); this.closest('label').style.background=this.checked?'#ecfeff':'white'; this.closest('label').style.borderColor=this.checked?'#06b6d4':'#e2e8f0';">
                    <span style="flex:1;"><b>${(label||'Asset #'+a.id).replace(/</g,'&lt;')}</b><br><small style="color:#64748b;">${marcaModello.replace(/</g,'&lt;')}</small>${matrLine ? `<br><small style="color:#0e7490; font-weight:600;">${matrLine.replace(/</g,'&lt;')}</small>` : ''}</span>
                </label>`;
            });
            assetsInattiviCollegati.forEach(a => {
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const marcaModello = [a.marca, a.modello].filter(Boolean).join(' ');
                const matrLine = a.matricola ? `Matr: ${a.matricola}` : '';
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:#f3f4f6; border:1px solid #9ca3af; border-radius:6px; padding:6px 8px; opacity:0.85; cursor:not-allowed;" title="Asset non attivo - non modificabile">
                    <input type="checkbox" checked disabled style="width:auto;">
                    <input type="hidden" name="asset_ids[]" value="${a.id}">
                    <span style="flex:1;"><b>${(label||'Asset #'+a.id).replace(/</g,'&lt;')} <span style="background:#6b7280; color:white; font-size:8px; padding:2px 5px; border-radius:8px; margin-left:4px;">NON ATTIVO</span></b><br><small style="color:#64748b;">${marcaModello.replace(/</g,'&lt;')}</small>${matrLine ? `<br><small style="color:#6b7280; font-weight:600;">${matrLine.replace(/</g,'&lt;')} • Non modificabile</small>` : '<br><small style="color:#6b7280;">Non modificabile</small>'}</span>
                </label>`;
            });
            container.innerHTML = html;
            aggiornaConteggioAsset();
        }

        function aggiornaConteggioAsset() {
            const countEl = document.getElementById('asset_count_modal');
            const container = document.getElementById('asset_selector_modal');
            if (!container || !countEl) return;
            const checked = container.querySelectorAll('input[type=checkbox]:checked').length;
            countEl.textContent = checked + ' asset selezionat' + (checked===1?'o':'i');
            countEl.style.color = checked>0 ? '#0e7490' : '#64748b';
        }

        // Override apriModifica per caricare asset collegati
        const _orig_apriModifica = window.apriModifica;
        window.apriModifica = function(riga) {
            // Chiama originale
            _orig_apriModifica(riga);
            // Carica asset collegati dopo un breve delay per permettere popolamento cliente
            setTimeout(() => {
                const clienteId = riga.getAttribute('data-cliente');
                const assetIdsCsv = riga.getAttribute('data-asset-ids') || '';
                const assetIds = assetIdsCsv ? assetIdsCsv.split(',').map(s=>s.trim()).filter(Boolean) : [];
                caricaAssetPerClienteModale(clienteId, assetIds);
            }, 80);
        };

        // Hook sincronizza per gestione asset sia in inserimento che modifica
                const _orig_apriNuovo = window.apriNuovoIntervento;
        window.apriNuovoIntervento = function() {
            if (_orig_apriNuovo) _orig_apriNuovo();
            const clienteId = document.getElementById('main_cliente')?.value || '';
            setTimeout(() => caricaAssetPerClienteMain(clienteId, []), 100);
        };

        const _orig_sincronizza = window.sincronizzaIdCliente;
        window.sincronizzaIdCliente = function(inputId, hiddenId) {
            if (_orig_sincronizza) _orig_sincronizza(inputId, hiddenId);
            const hidden = document.getElementById(hiddenId);
            const clienteId = hidden ? hidden.value : '';
            if (hiddenId === 'main_cliente') {
                // Nuovo intervento - carica asset disponibili
                setTimeout(() => caricaAssetPerClienteMain(clienteId, []), 50);
            } else if (hiddenId === 'modal_cliente') {
                // Modifica - resetta (verrà sovrascritto da apriModifica con quelli collegati)
                setTimeout(() => caricaAssetPerClienteModale(clienteId, []), 50);
            }
        };

        function filtraTabellaStorico() {
            let filter = document.getElementById('filtro_rapido').value.toLowerCase();
            document.querySelectorAll('.riga-cliccabile').forEach(row => {
                row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
            });
        }

        function sincronizzaIdCliente(inputId, hiddenId) {
            let valore = document.getElementById(inputId).value.trim().toLowerCase();
            let trovatoId = '';
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.value.trim().toLowerCase() === valore) { 
                    trovatoId = opt.getAttribute('data-id'); 
                    trovatoCodice = opt.getAttribute('data-codice');
                } 
            });
            document.getElementById(hiddenId).value = trovatoId;
            if (trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el = document.getElementById('listaScadenze');
                        if (el) el.innerHTML = html;
                        if (html.includes('<table')) {
                            document.getElementById('modalScadenze').style.display = 'flex';
                        }
                    })
                    .catch(err => console.error(err));
            }
        }

        function impostaRicercaClienteDaId(idCliente, inputId, hiddenId) {
            let trovatoNome = '';
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.getAttribute('data-id') == idCliente) { 
                    trovatoNome = opt.value; 
                    trovatoCodice = opt.getAttribute('data-codice');
                } 
            });
            document.getElementById(inputId).value = trovatoNome;
            document.getElementById(hiddenId).value = idCliente;
            if (trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el = document.getElementById('listaScadenze');
                        if (el) el.innerHTML = html;
                    })
                    .catch(err => console.error(err));
            }
        }

        
        

        function apriModalScadenze(idClienteField) {
            let idCliente = document.getElementById(idClienteField).value;
            if (!idCliente || idCliente <= 0) { showToast("Seleziona prima un cliente", "warning", 3000); return; }
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { 
                if (opt.getAttribute('data-id') == idCliente) { 
                    trovatoCodice = opt.getAttribute('data-codice'); 
                } 
            });
            if (!trovatoCodice) { showToast("Codice cliente non trovato", "error", 3000); return; }
            let modalScad = document.getElementById('modalScadenze');
            modalScad.style.zIndex = '10015';
            modalScad.style.display = 'flex';
            modalScad.classList.add('show');
            document.getElementById('listaScadenze').innerHTML = '<div style="padding:20px;text-align:center;color:#64748b">⏳ Caricamento scadenze...</div>';
            fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                .then(r => r.text())
                .then(html => { 
                    document.getElementById('listaScadenze').innerHTML = html; 
                })
                .catch(err => console.error(err));
        }
        function chiudiModalScadenze() { document.getElementById('modalScadenze').style.display = 'none'; }

        

        function avviaScansionePC(inputId, statusId) {
            currentScanInputId = inputId; currentScanStatusId = statusId;
            if (typeof scanner !== 'undefined') { scanner.scan(displayScannedImage, { "output_settings": [ { "type": "return-base64", "format": "jpg" } ] }); }
            else { showToast("Scanner non disponibile", "error", 3000); }
        }
        function apriManuale() {
            let iframe = document.getElementById('iframeManuale');
            if (!iframe.getAttribute('src') || iframe.getAttribute('src') === '') { iframe.src = 'manuale.php'; }
            document.getElementById('modalManuale').style.display = 'flex';
            document.body.style.overflow = 'hidden';
        }
        function chiudiManuale() { document.getElementById('modalManuale').style.display = 'none'; document.body.style.overflow = ''; }
        function stampaManualePDF() { let iframe = document.getElementById('iframeManuale'); if (iframe && iframe.contentWindow) { try { iframe.contentWindow.focus(); iframe.contentWindow.print(); } catch(e) { window.open('manuale.php', '_blank'); } } else { window.open('manuale.php', '_blank'); } }

        // --- Navigazione tabella con PagGiù / PagSu ---
        document.addEventListener('DOMContentLoaded', function() {
            let tabella = document.getElementById('tabellaScroll');
            if (tabella) {
                // focus automatico quando mouse entra
                tabella.addEventListener('mouseenter', function() { tabella.focus({preventScroll:true}); });
                // tasti
                document.addEventListener('keydown', function(e) {
                    if(e.key==='Escape'){ chiudiNuovoIntervento(); chiudiStampa(); chiudiManuale(); }
                    
                    let activeTag = document.activeElement ? document.activeElement.tagName : '';
                    let isTyping = ['INPUT','TEXTAREA','SELECT'].includes(activeTag);
                    // Se sto scrivendo nelle note o altri input, non intercettare
                    if (isTyping && document.activeElement.id !== 'tabellaScroll' && document.activeElement.id !== 'filtro_rapido') return;
                    
                    if (e.key === 'PageDown' || e.key === 'PageUp') {
                        let tbl = document.getElementById('tabellaScroll');
                        if (!tbl) return;
                        // se modale aperta, non scrollare tabella
                        if (document.getElementById('finestraModifica').style.display === 'flex') return;
                        e.preventDefault();
                        let step = tbl.clientHeight * 0.85;
                        if (e.key === 'PageDown') {
                            tbl.scrollBy({top: step, behavior: 'smooth'});
                        } else {
                            tbl.scrollBy({top: -step, behavior: 'smooth'});
                        }
                    }
                    // Freccia giù/su per scorrere riga per riga se tabella ha focus
                    if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && document.activeElement && document.activeElement.id === 'tabellaScroll') {
                        e.preventDefault();
                        let tbl = document.getElementById('tabellaScroll');
                        tbl.scrollBy({top: e.key === 'ArrowDown' ? 80 : -80, behavior: 'smooth'});
                    }
                });
            }
        });

        function displayScannedImage(successful, mesg, response) {
            if (successful) {
                let images = scanner.getScannedImages(response, true, false);
                if (images && images.length > 0) {
                    document.getElementById(currentScanInputId).value = images[0].src;
                    document.getElementById(currentScanStatusId).style.display = 'inline';
                }
            }
        }
    

        // SENIOR: Toast system - sostituisce alert() - FIX: mostrato una sola volta ECCETTO LOCK
        if (!window._toastShownOnce) window._toastShownOnce = new Set();
        function showToast(message, type = 'info', duration = 3000) {
            try {
                // SENIOR FIX: mostra ogni messaggio una sola volta per sessione, MA SEMPRE per toast di lock
                let msgStr = String(message || '');
                let isLockToast = /bloccato|lock|gi\u00e0 in modifica|solo visualizzazione|in modifica da|BLOCCATO|Gi\u00e0 in modifica/i.test(msgStr);
                if (!isLockToast) {
                    let key = String(type) + '|' + msgStr.trim();
                    if (window._toastShownOnce.has(key)) return;
                    window._toastShownOnce.add(key);
                    // Salva anche in sessionStorage per persistenza tra ricariche leggere (opzionale, non bloccante)
                    try {
                        let ssKey = 'toast_once_' + btoa(unescape(encodeURIComponent(key))).slice(0, 80);
                        if (sessionStorage.getItem(ssKey)) return;
                        sessionStorage.setItem(ssKey, '1');
                    } catch(e){}
                }
            } catch(e){}
            const container = document.getElementById('toastContainer');
            if (!container) return;
            
            const toast = document.createElement('div');
            toast.className = 'toast toast-' + type;
            
            // Icona in base al tipo
            let icon = '💬';
            if (type === 'success') icon = '✅';
            else if (type === 'error') icon = '❌';
            else if (type === 'warning') icon = '⚠️';
            else if (type === 'info') icon = 'ℹ️';
            
            toast.innerHTML = '<span>' + icon + '</span><span>' + message + '</span>';
            
            container.appendChild(toast);
            
            // Rimuovi dopo duration
            setTimeout(() => {
                toast.classList.add('toast-hide');
                setTimeout(() => {
                    if (toast.parentNode) toast.parentNode.removeChild(toast);
                }, 300);
            }, duration);
            
            // Click per chiudere
            toast.addEventListener('click', () => {
                toast.classList.add('toast-hide');
                setTimeout(() => {
                    if (toast.parentNode) toast.parentNode.removeChild(toast);
                }, 300);
            });
        }
        // Override alert con toast per compatibilità
        const originalAlert = window.alert;
        
        // SENIOR FIX: Ripristina toast per intervento lockato - sempre visibile, non una tantum
        (function(){
            const origApriMod = window.apriModifica;
            if (!origApriMod || window._toastLockPatched) return;
            window._toastLockPatched = true;
            window.apriModifica = function(riga){
                try{
                    if (riga) {
                        // Controlla se riga ha attributi di lock
                        let isLocked = riga.getAttribute('data-locked') === '1' || riga.getAttribute('data-bloccato') === '1' || riga.classList.contains('riga-bloccata') || riga.querySelector('.badge-lock');
                        // Controlla anche se il backend ha marcato come locked via data attribute generico
                        let lockInfo = riga.getAttribute('data-lock-info') || '';
                        if (isLocked || lockInfo) {
                            if (typeof showToast === 'function') {
                                // Forza toast rimuovendo temporaneamente il blocco once
                                try{
                                    let key = 'warning|' + (lockInfo || 'Intervento BLOCCATO');
                                    if (window._toastShownOnce) window._toastShownOnce.delete(key);
                                    try{ let ssKey = 'toast_once_' + btoa(unescape(encodeURIComponent(key))).slice(0,80); sessionStorage.removeItem(ssKey); }catch(e){}
                                }catch(e){}
                                showToast(lockInfo || '⛔ Intervento BLOCCATO - Già in modifica da altro utente', 'error', 5000);
                            }
                        }
                    }
                }catch(e){}
                // Chiama originale
                try{ return origApriMod(riga); }catch(e){ console.error(e); }
            };
        })();

        window.alert = function(msg) {
            showToast(msg, 'warning', 4000);
        };


        // --- TOOLTIP NOTE INTEGRALE SU HOVER ---
        (function(){
            const tooltip = document.getElementById('noteTooltip');
            if(!tooltip) return;
            let hideTimeout;
            
            function showTooltip(text, x, y){
                if(!text || !text.trim()) return;
                tooltip.textContent = text;
                tooltip.classList.add('show');
                tooltip.style.visibility='hidden';
                tooltip.style.display='block';
                const w = tooltip.offsetWidth;
                const h = tooltip.offsetHeight;
                tooltip.style.visibility='';
                // Sempre a sinistra del cursore
                let left = x - w - 20;
                let top = y + 15;
                if(left < 10) left = 10; // se non c'è spazio a sinistra, allinea a sinistra schermo
                if(top + h > window.innerHeight - 10) top = y - h - 15;
                if(top < 10) top = 10;
                
                tooltip.style.left = left + 'px';
                tooltip.style.top = top + 'px';
            }
            function hideTooltip(){
                tooltip.classList.remove('show');
            }
            
            document.addEventListener('mouseover', function(e){
                const cell = e.target.closest('.cell-note');
                if(cell){
                    const full = cell.getAttribute('data-full-note') || cell.getAttribute('title') || '';
                    if(full && full.trim().length > 0){
                        clearTimeout(hideTimeout);
                        showTooltip(full, e.clientX, e.clientY);
                    }
                }
            });
            document.addEventListener('mousemove', function(e){
                if(tooltip.classList.contains('show')){
                    const cell = e.target.closest('.cell-note');
                    if(cell){
                        const w = tooltip.offsetWidth;
                        const h = tooltip.offsetHeight;
                        let left = e.clientX - w - 20;
                        let top = e.clientY + 15;
                        if(left < 10) left = 10;
                        if(top + h > window.innerHeight - 10) top = e.clientY - h - 15;
                        if(top < 10) top = 10;
                        tooltip.style.left = left + 'px';
                        tooltip.style.top = top + 'px';
                    }
                }
            });
            document.addEventListener('mouseout', function(e){
                const cell = e.target.closest('.cell-note');
                if(cell){
                    hideTimeout = setTimeout(hideTooltip, 100);
                }
            });
            document.addEventListener('mouseover', function(e){
                if(e.target.tagName==='TEXTAREA' && (e.target.id.includes('note') || e.target.name==='note')){
                    const val = e.target.value;
                    if(val && val.length > 80){
                        showTooltip(val, e.clientX, e.clientY);
                    }
                }
            });
            document.addEventListener('mouseout', function(e){
                if(e.target.tagName==='TEXTAREA' && (e.target.id.includes('note') || e.target.name==='note')){
                    hideTooltip();
                }
            });
        })();

    </script>
<div id="toastContainer"></div>
<div id="noteTooltip"></div>

<script>
// SENIOR 2026-12 GLOBAL BLOCCO SALVA - FIX SEMPLICE DEFINITIVO DASHBOARD
(function(){
    function aggiornaBloccoSalvaDashboard(){
        try{
            let statoEl = document.getElementById('modal_stato');
            let btn = document.getElementById('btnAggiornaIntervento');
            if(!statoEl || !btn) return;
            // SENIOR 2026-12 FIX: se stato originale è Aperto/Sospeso, permetti cambio e salva sempre attivo
            let originale = statoEl.getAttribute('data-original-stato') || '';
            if(originale){
                let bloccaOrig = !['0','2'].includes(String(originale));
                // Se originale è bloccato (1,3,4,5), salva sempre disabilitato
                if(bloccaOrig){
                    btn.disabled = true;
                    btn.style.opacity = '0.4';
                    btn.style.cursor = 'not-allowed';
                    btn.style.background = '#94a3b8';
                    btn.style.pointerEvents = 'none';
                    btn.title = 'Salvataggio disabilitato: intervento già '+ (statoEl.options[statoEl.selectedIndex]?.text || originale);
                    return;
                } else {
                    // Originale è 0/2 -> salva sempre attivo, permetti cambio stato
                    btn.disabled = false;
                    btn.style.opacity = '';
                    btn.style.cursor = '';
                    btn.style.background = '';
                    btn.style.pointerEvents = '';
                    btn.title = '';
                    statoEl.disabled = false;
                    statoEl.style.background = '';
                    statoEl.style.cursor = '';
                    statoEl.style.opacity = '';
                    return;
                }
            }
            // Fallback se data-original non presente: logica classica
            let v = String(statoEl.value || '0');
            let blocca = ['1','3','4','5'].includes(v);
            btn.disabled = blocca;
            if(blocca){
                btn.style.opacity = '0.4';
                btn.style.cursor = 'not-allowed';
                btn.style.background = '#94a3b8';
                btn.style.pointerEvents = 'none';
                btn.title = 'Salva disabilitato: stato '+ (statoEl.options[statoEl.selectedIndex]?.text || v);
            } else {
                btn.style.opacity = '';
                btn.style.cursor = '';
                btn.style.background = '';
                btn.style.pointerEvents = '';
                btn.title = '';
            }
        }catch(e){}
    }
    document.addEventListener('DOMContentLoaded', function(){
        let statoEl = document.getElementById('modal_stato');
        if(statoEl){
            statoEl.addEventListener('change', aggiornaBloccoSalvaDashboard);
            statoEl.addEventListener('input', aggiornaBloccoSalvaDashboard);
        }
    });
    window.aggiornaBloccoSalvaDashboard = aggiornaBloccoSalvaDashboard;
    setInterval(function(){
        let mod = document.getElementById('finestraModifica');
        if(mod && mod.style.display !== 'none' && mod.offsetParent !== null){
            aggiornaBloccoSalvaDashboard();
        }
    }, 500);
})();
</script>


<!-- CHAT INTERVENTO - SENIOR IMPLEMENTATION - NON TOCCA LOGICHE DASHBOARD -->
<style>
/* Link ID -> Chat */
.chat-id-link {
    display:inline-flex; align-items:center; gap:6px;
    background:linear-gradient(180deg,#f0f9ff 0%,#e0f2fe 100%);
    border:1.5px solid #7dd3fc; border-radius:999px;
    padding:4px 10px; font-weight:800; font-size:12px; color:#0369a1;
    text-decoration:none; cursor:pointer; transition:all .2s;
    white-space:nowrap;
}
.chat-id-link:hover { background:#0ea5e9; color:white; border-color:#0ea5e9; transform:translateY(-1px); box-shadow:0 4px 12px rgba(14,165,233,.3); }
.chat-badge {
    background:#ef4444; color:white; font-size:11px; font-weight:900;
    min-width:22px; height:22px; border-radius:999px;
    display:inline-grid; place-items:center; padding:0 6px;
    box-shadow:0 2px 8px rgba(239,68,68,.5);
    border:2px solid white;
}
.chat-badge-empty { font-size:11px; opacity:.7; }
.chat-id-link:hover .chat-badge { background:white; color:#0ea5e9; }

/* Modal Chat Overlay */
.modal-chat-overlay {
    display:none; position:fixed; inset:0; z-index:10030;
    background:rgba(15,23,42,.65); backdrop-filter:blur(6px);
    padding:12px; overflow-y:auto; box-sizing:border-box;
    align-items:flex-start; justify-content:center;
}
.modal-chat-overlay.show { display:flex; }
.modal-chat-content {
    background:linear-gradient(180deg,#f8fafc 0%,#ffffff 100%);
    width:98%; max-width:760px; border-radius:16px;
    border:1.5px solid #bae6fd; box-shadow:0 20px 50px rgba(14,165,233,.15),0 8px 20px rgba(0,0,0,.08);
    margin:10px auto; overflow:hidden; display:flex; flex-direction:column;
    max-height:90vh; max-height:90dvh;
    animation: chatSlideIn .25s ease;
}
@keyframes chatSlideIn { from{opacity:0; transform:translateY(12px) scale(.98);} to{opacity:1; transform:translateY(0) scale(1);} }
.modal-chat-header {
    background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%);
    padding:14px 16px; border-bottom:1.5px solid #7dd3fc;
    display:flex; justify-content:space-between; align-items:center; gap:10px;
}
.modal-chat-header h3 { margin:0; color:#0c4a6e; font-size:15px; font-weight:800; display:flex; align-items:center; gap:8px; }
.modal-chat-header .badge-intervento { background:#0ea5e9; color:white; padding:2px 8px; border-radius:999px; font-size:12px; }
.modal-chat-body { padding:0; display:flex; flex-direction:column; flex:1; min-height:300px; overflow:hidden; }
.chat-messages {
    flex:1; overflow-y:auto; padding:14px; display:flex; flex-direction:column; gap:10px;
    background:linear-gradient(180deg,rgba(248,250,252,.8) 0%, rgba(255,255,255,.9) 100%);
    max-height:52vh;
}
.chat-msg {
    background:white; border:1.5px solid #e2e8f0; border-radius:12px; padding:10px 12px;
    box-shadow:0 1px 3px rgba(0,0,0,.05); position:relative;
}
.chat-msg-header { display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap; }
.chat-msg-tecnico { font-weight:800; font-size:12px; color:#0c4a6e; background:#e0f2fe; border:1px solid #7dd3fc; padding:2px 8px; border-radius:999px; display:inline-flex; align-items:center; gap:4px; }
.chat-msg-meta { font-size:10px; color:#64748b; display:flex; gap:6px; align-items:center; flex-wrap:wrap; }
.chat-msg-tipo { font-size:10px; font-weight:700; padding:2px 6px; border-radius:999px; text-transform:uppercase; letter-spacing:.04em; }
.tipo-nota { background:radial-gradient(circle at center, #e5e7eb 0%, #e5e7eb 12%, #f3f4f6 28%, #f9fafb 52%, #ffffff 78%, #ffffff 100%); color:#374151; border:1px solid #d1d5db; }
.tipo-problema { background:radial-gradient(circle at center, #f87171 0%, #fca5a5 18%, #fecaca 38%, #fee2e2 62%, #fff5f5 85%, #ffffff 100%); color:#7f1d1d; border:1px solid #fca5a5; }
.tipo-soluzione { background:radial-gradient(circle at center, #4ade80 0%, #86efac 18%, #bbf7d0 38%, #dcfce7 62%, #f0fdf4 85%, #ffffff 100%); color:#14532d; border:1px solid #86efac; }
.tipo-richiesta { background:radial-gradient(circle at center, #d8b4fe 0%, #e9d5ff 18%, #f5d0fe 38%, #fae8ff 62%, #fdf4ff 85%, #ffffff 100%); color:#581c87; border:1px solid #e9d5ff; }
.tipo-aggiornamento { background:radial-gradient(circle at center, #38bdf8 0%, #7dd3fc 18%, #bae6fd 38%, #e0f2fe 62%, #f0f9ff 85%, #ffffff 100%); color:#0c4a6e; border:1px solid #7dd3fc; }
.tipo-info { background:radial-gradient(circle at center, #93c5fd 0%, #bfdbfe 18%, #dbeafe 38%, #eff6ff 62%, #f8fbff 85%, #ffffff 100%); color:#1e3a8a; border:1px solid #93c5fd; }
.priorita-bassa { color:#64748b; }
.priorita-normale { color:#0ea5e9; }
.priorita-alta { color:#ea580c; font-weight:800; }
.priorita-urgente { color:#dc2626; font-weight:900; animation:pulse 1.5s infinite; }
@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.7} }
.chat-msg-text { font-size:13px; line-height:1.5; color:#1e293b; white-space:pre-wrap; word-break:break-word; }
.chat-msg-actions { margin-top:6px; display:flex; gap:6px; justify-content:flex-end; }
.chat-msg-allegato { margin-top:8px; font-size:11px; }
.chat-msg-allegato a { color:#0ea5e9; text-decoration:none; font-weight:700; }
.chat-empty { text-align:center; color:#94a3b8; padding:40px 20px; font-size:13px; }
.chat-form {
    background:white; border-top:1.5px solid #bae6fd; padding:12px 14px;
    display:flex; flex-direction:column; gap:10px;
}
.chat-form-row { display:grid; grid-template-columns:1fr 140px 120px 120px; gap:8px; align-items:end; }
@media (max-width:720px){ .chat-form-row{ grid-template-columns:1fr 1fr; } }
.chat-form textarea {
    width:100%; min-height:72px; resize:vertical; font-size:13px; padding:10px; line-height:1.5;
    border-radius:10px; border:1.5px solid #7dd3fc; background:#f8fcff; font-family:Inter, sans-serif;
}
.chat-form select, .chat-form input[type="datetime-local"] {
    height:40px; border:1.5px solid #bae6fd; border-radius:8px; padding:0 8px; font-size:12px; background:white; font-weight:600;
}
.chat-form-actions { display:flex; gap:8px; justify-content:flex-start !important; align-items:center; flex-wrap:wrap; }
.btn-chat-invia {
    background:linear-gradient(180deg,#0ea5e9 0%,#0284c7 100%); color:white; border:none;
    padding:10px 18px; border-radius:10px; font-weight:800; font-size:12px; cursor:pointer;
    box-shadow:0 4px 12px rgba(14,165,233,.3); transition:all .2s;
}
.btn-chat-invia:hover { transform:translateY(-1px); box-shadow:0 6px 16px rgba(14,165,233,.4); }
.btn-chat-invia:disabled { opacity:.5; cursor:not-allowed; transform:none; }
.btn-chat-chiudi { background:#f1f5f9; color:#334155; border:1.5px solid #cbd5e1; padding:10px 14px; border-radius:10px; font-weight:700; font-size:12px; cursor:pointer; }
.chat-loading { text-align:center; padding:20px; color:#64748b; }

/* SENIOR FIX - Invia/Annulla allineati a sinistra + tablet portrait fix input nascosti */
.chat-form-actions { justify-content:flex-start !important; text-align:left !important; }
.btn-chat-invia { order:1 !important; }
.btn-chat-chiudi { order:2 !important; }

/* TABLET PORTRAIT - input non nascosti dalla chat */
@media (min-width: 768px) and (max-width: 1024px) and (orientation: portrait) {
    .modal-chat-overlay { padding:8px; align-items:flex-start; }
    .modal-chat-content { 
        width:94%; max-width:860px; 
        height:92vh; max-height:92vh; height:92dvh; max-height:92dvh;
        display:flex !important; flex-direction:column !important;
        overflow:hidden !important;
    }
    .modal-chat-header { flex-shrink:0 !important; height:64px !important; min-height:64px !important; }
    .modal-chat-body { 
        flex:1 !important; display:flex !important; flex-direction:column !important; 
        min-height:0 !important; overflow:hidden !important; 
    }
    .chat-messages { 
        flex:1 1 55% !important; 
        min-height:0 !important; 
        max-height:55% !important; 
        overflow-y:auto !important; 
        padding:10px !important;
    }
    .chat-form { 
        flex:0 0 45% !important; 
        flex-shrink:0 !important;
        min-height:220px !important; 
        max-height:45% !important; 
        height:45% !important;
        overflow-y:auto !important; -webkit-overflow-scrolling:touch !important;
        padding:10px 14px 10px 10px !important;
        background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 25%,#f8fcff 60%,#ffffff 100%) !important;
        border-top:1.5px solid #7dd3fc !important;
        display:flex !important; flex-direction:column !important; gap:8px !important;
    }
    .chat-form-row { display:grid !important; grid-template-columns:1fr 1fr !important; gap:8px !important; }
    .chat-form-row > div:first-child { max-width:160px !important; }
    .chat-form textarea { min-height:60px !important; width:90% !important; max-width:220px !important; }
    .chat-form-actions { 
        flex-shrink:0 !important;
        position:static !important; 
        background:transparent !important; 
        justify-content:flex-start !important; 
        align-items:flex-start !important;
        text-align:left !important;
        padding-top:8px !important; 
        border-top:1px solid #bae6fd !important;
    }
}
@media (max-width: 900px) and (orientation: portrait) {
    .chat-form-actions { justify-content:flex-start !important; text-align:left !important; }
    .chat-form { 
        flex-shrink:0 !important; 
        min-height:180px !important; 
        display:flex !important; 
        visibility:visible !important; 
        opacity:1 !important;
    }
    .chat-messages { max-height:58% !important; }
}
@media (max-width: 640px) and (orientation: portrait) {
    .modal-chat-body { display:flex !important; flex-direction:column !important; }
    .chat-messages { flex:1 1 60% !important; max-height:60% !important; }
    .chat-form { 
        flex:0 0 40% !important; 
        max-height:40% !important; 
        min-height:180px !important;
        display:flex !important; visibility:visible !important;
    }
    .chat-form-actions { justify-content:flex-start !important; }
}


/* SENIOR FIX - INVIA/ANNULLA SEMPRE A SINISTRA - DESKTOP LANDSCAPE CELLULARE */
.chat-form-actions { 
    justify-content:flex-start !important; 
    text-align:left !important; 
    align-items:center !important;
    margin-left:0 !important;
    margin-right:auto !important;
    width:100% !important;
}
.chat-form-actions .btn-chat-invia { order:1 !important; margin-left:0 !important; }
.chat-form-actions .btn-chat-chiudi { order:2 !important; margin-left:0 !important; }
@media (min-width: 1025px), (min-width: 1025px) and (orientation: landscape), (orientation: landscape), (max-width: 900px), (max-width: 640px) {
    .chat-form-actions { justify-content:flex-start !important; text-align:left !important; }
}


/* SENIOR FIX - DESKTOP INVIA/ANNULLA A SINISTRA - SOLO MODALE CHAT */
@media (min-width: 1025px) {
    .modal-chat-content .chat-form-actions,
    .modal-chat-body .chat-form-actions,
    #modalChatIntervento .chat-form-actions {
        justify-content:flex-start !important;
        text-align:left !important;
        margin-left:0 !important;
        margin-right:auto !important;
        padding-left:0 !important;
    }
}
.modal-chat-content .chat-form-actions { justify-content:flex-start !important; }
#chatForm .chat-form-actions { justify-content:flex-start !important; text-align:left !important; }


/* SENIOR FIX - PULSANTI SPOSTATI IN HEADER - NASCONDI VECCHI PULSANTI FORM */
#modalChatIntervento .chat-form-actions,
.modal-chat-content .chat-form-actions,
#chatForm .chat-form-actions {
    display:none !important;
    visibility:hidden !important;
    height:0 !important;
    overflow:hidden !important;
    padding:0 !important;
    margin:0 !important;
}
/* HEADER - PULSANTI SEMPRE VISIBILI A SINISTRA IN DESKTOP */
.chat-header-actions-desktop { 
    display:flex !important; 
    gap:8px !important; 
    align-items:center !important; 
    justify-content:flex-start !important;
}
.modal-chat-header { 
    justify-content:flex-start !important; 
    gap:12px !important;
}
.modal-chat-header h3 { flex:0 1 auto !important; }


/* SENIOR FIX - PULSANTI PIU A DESTRA + SENZA X */
.chat-header-actions-desktop { margin-left:auto !important; margin-right:0 !important; }
.modal-chat-header { justify-content:flex-start !important; }
.modal-chat-header h3 { margin-right:auto !important; }
.btn-close-desktop { display:none !important; }


/* SENIOR - SOLO CELLULARE: SPUNTA VERDE PER INVIA, X ROSSA PER ANNULLA + MODALE ALLEGATO */
@media (max-width: 640px) {
    .chat-header-actions-desktop .btn-text-label,
    .chat-form-actions .btn-text-label { display:none !important; }
    .chat-header-actions-desktop .btn-icon-mobile,
    .chat-form-actions .btn-icon-mobile { display:inline-flex !important; align-items:center; justify-content:center; }
    .chat-header-actions-desktop .btn-chat-invia-header,
    .chat-form-actions .btn-chat-invia {
        background:#f0fdf4 !important; border:2px solid #16a34a !important; color:#16a34a !important;
        min-width:40px !important; width:40px !important; height:40px !important;
        padding:0 !important; border-radius:50% !important;
        box-shadow:0 2px 8px rgba(22,163,74,.25) !important;
    }
    .chat-header-actions-desktop .btn-chat-invia-header .btn-icon-mobile,
    .chat-form-actions .btn-chat-invia .btn-icon-mobile { color:#16a34a !important; font-size:20px !important; }
    .chat-header-actions-desktop .btn-chat-chiudi-header,
    .chat-form-actions .btn-chat-chiudi {
        background:#fef2f2 !important; border:2px solid #dc2626 !important; color:#dc2626 !important;
        min-width:40px !important; width:40px !important; height:40px !important;
        padding:0 !important; border-radius:50% !important;
        box-shadow:0 2px 8px rgba(220,38,38,.25) !important;
    }
    .chat-header-actions-desktop .btn-chat-chiudi-header .btn-icon-mobile,
    .chat-form-actions .btn-chat-chiudi .btn-icon-mobile { color:#dc2626 !important; font-size:20px !important; }
}
@media (max-width: 900px) and (orientation: portrait) {
    .chat-header-actions-desktop .btn-text-label,
    .chat-form-actions .btn-text-label { display:none !important; }
    .chat-header-actions-desktop .btn-icon-mobile,
    .chat-form-actions .btn-icon-mobile { display:inline-flex !important; }
    .chat-header-actions-desktop .btn-chat-invia-header,
    .chat-form-actions .btn-chat-invia {
        background:#f0fdf4 !important; border:2px solid #16a34a !important;
        min-width:40px !important; width:40px !important; height:40px !important; border-radius:50% !important; padding:0 !important;
    }
    .chat-header-actions-desktop .btn-chat-chiudi-header,
    .chat-form-actions .btn-chat-chiudi {
        background:#fef2f2 !important; border:2px solid #dc2626 !important;
        min-width:40px !important; width:40px !important; height:40px !important; border-radius:50% !important; padding:0 !important;
    }
}



/* SENIOR - MOBILE: ELIMINA ETICHETTA Messaggio / Note * - PORTRAIT + LANDSCAPE - FIX ROBUSTO */
@media (max-width: 900px) {
    .chat-form > div:nth-child(4) > label,
    .chat-form > div:nth-of-type(2) > label,
    .chat-form div:has(> #chat_messaggio) > label,
    #chatForm > div:nth-child(4) > label,
    label:has(+ #chat_messaggio) {
        display:none !important;
        visibility:hidden !important;
        height:0 !important;
        margin:0 !important;
        padding:0 !important;
    }
}
@media (max-width: 900px) and (orientation: portrait) {
    .chat-form > div:nth-child(4) > label,
    .chat-form div:has(> #chat_messaggio) > label { display:none !important; }
}
@media (max-width: 900px) and (orientation: landscape) {
    .chat-form > div:nth-child(4) > label,
    .chat-form div:has(> #chat_messaggio) > label { display:none !important; }
}
@media (max-width: 640px) {
    .chat-form > div:nth-child(4) > label,
    .chat-form div:has(> #chat_messaggio) > label { display:none !important; }
}


/* SENIOR - DESKTOP: ACCORCIA LARGHEZZA CAMPI INPUT + SPAZIO BORDO MODALE */
@media (min-width: 901px) {
    .chat-form {
        padding-left:20px !important;
        padding-right:20px !important;
        box-sizing:border-box !important;
    }
    .chat-form-row {
        gap:12px !important;
        padding-right:8px !important;
        box-sizing:border-box !important;
    }
    .chat-form-row > div select,
    .chat-form-row > div input {
        max-width:92% !important;
        width:92% !important;
        box-sizing:border-box !important;
    }
    #chat_messaggio {
        max-width:92% !important;
        width:92% !important;
        box-sizing:border-box !important;
    }
    .chat-form > div:nth-child(4),
    .chat-form > div:nth-of-type(2) {
        padding-right:8px !important;
        box-sizing:border-box !important;
    }
}

/* SENIOR - TABLET LANDSCAPE: ELIMINA ETICHETTA Messaggio / Note * */
@media (min-width: 768px) and (max-width: 1180px) and (orientation: landscape) {
    .chat-form > div:nth-child(4) > label,
    .chat-form div:has(> #chat_messaggio) > label,
    label:has(+ #chat_messaggio) {
        display:none !important;
    }
}
@media (min-width: 1181px) and (max-width: 1366px) and (orientation: landscape) {
    .chat-form > div:nth-child(4) > label,
    .chat-form div:has(> #chat_messaggio) > label {
        display:none !important;
    }
}


/* SENIOR - SOLO PORTRAIT CELLULARE+TABLET: AUMENTA LARGHEZZA CAMPO NOTE */
@media (max-width: 640px) and (orientation: portrait) {
    #chat_messaggio { width:98% !important; max-width:98% !important; min-width:98% !important; }
}
@media (min-width: 641px) and (max-width: 900px) and (orientation: portrait) {
    #chat_messaggio { width:98% !important; max-width:98% !important; min-width:98% !important; }
}
@media (min-width: 901px) and (max-width: 1024px) and (orientation: portrait) {
    #chat_messaggio { width:96% !important; max-width:96% !important; min-width:96% !important; }
}
@media (max-width: 1024px) and (orientation: portrait) {
    .chat-form > div:has(> #chat_messaggio) { width:100% !important; }
}

/* SENIOR - SOLO DESKTOP: RIDUCI LARGHEZZA CAMPO ALLEGATO */
@media (min-width: 901px) {
    #chat_allegato { max-width:65% !important; width:65% !important; }
    .chat-form > div:has(> #chat_allegato),
    .chat-form > div:nth-child(5) { max-width:75% !important; }
}

</style>

<div id="modalChatIntervento" class="modal-chat-overlay" onclick="if(event.target===this) chiudiChatIntervento()">
    <div class="modal-chat-content">
        <div class="modal-chat-header">
            <h3 style="display:flex; flex-direction:row; align-items:center; gap:8px; flex:1; min-width:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; line-height:1.2;">
                <span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px; flex-shrink:0;">💬</span> 
                <span style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">Chat Tecnici <span class="badge-intervento" id="chatInterventoIdBadge">#-</span> <span id="chatInterventoCliente" style="font-weight:600; color:#334155; font-size:11px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"></span></span>
            </h3>
            <div class="chat-header-actions-desktop" style="display:flex; gap:8px; align-items:center; flex-shrink:0; margin-left:auto;">
                <button type="button" class="btn-chat-invia-header" id="btnInviaChatHeader" onclick="document.getElementById('btnInviaChat').click()" style="background:linear-gradient(180deg,#0ea5e9 0%,#0284c7 100%); color:white; border:none; padding:8px 16px; border-radius:8px; font-weight:800; font-size:12px; cursor:pointer; min-width:72px; box-shadow:0 2px 6px rgba(14,165,233,.3);">
                    <span class="btn-text-label">Invia</span><span class="btn-icon-mobile" style="display:none; font-size:18px; font-weight:900;">✓</span>
                </button>
                <button type="button" class="btn-chat-chiudi-header" onclick="chiudiChatIntervento()" style="background:#f1f5f9; color:#334155; border:1.5px solid #cbd5e1; padding:8px 14px; border-radius:8px; font-weight:700; font-size:12px; cursor:pointer; min-width:64px;">
                    <span class="btn-text-label">Annulla</span><span class="btn-icon-mobile" style="display:none; font-size:18px; font-weight:900;">✕</span>
                </button>
            </div>
        </div>
        <div class="modal-chat-body">
            <div id="chatMessagesContainer" class="chat-messages">
                <div class="chat-loading">⏳ Caricamento messaggi...</div>
            </div>
            <form id="chatForm" class="chat-form" onsubmit="return inviaChatIntervento(event)">
                <input type="hidden" id="chat_intervento_id" name="intervento_id" value="">
                <input type="hidden" id="chat_csrf" name="csrf_token" value="<?= esc_attr($_SESSION['csrf_token'] ?? '') ?>">
                <div class="chat-form-row">
                    <div>
                        <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">Tecnico *</label>
                        <input type="hidden" id="chat_tecnico_id" name="tecnico_id" value="<?= esc_attr($__tecnicoLoggato) ?>">
                        <input type="hidden" id="chat_risposta_a" name="risposta_a" value="">
                        <input type="hidden" id="chat_reply_to" name="reply_to" value="">
                        <div id="chat_tecnico_display" style="width:100%; height:42px; background:#f8fafc; border:1.5px solid #7dd3fc; border-radius:8px; font-weight:700; color:#0c4a6e; display:flex; align-items:center; padding:0 12px; box-sizing:border-box; font-size:13px;">
                            <?php
                            $nomeTecLoggato = '';
                            if (!empty($tecnici)) {
                                foreach ($tecnici as $tt) {
                                    if ((int)($tt['id'] ?? 0) === (int)$__tecnicoLoggato) { $nomeTecLoggato = $tt['nome'] ?? ''; break; }
                                }
                            }
                            if ($nomeTecLoggato === '') { $nomeTecLoggato = $_SESSION['tecnico_nome'] ?? 'Tecnico loggato'; }
                            echo esc($nomeTecLoggato);
                            ?>
                        </div>
                    </div>
                    <div>
                        <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">Tipo</label>
                        <select id="chat_tipo" name="tipo" style="width:100%;">
                            <option value="nota">📝 Nota</option>
                            <option value="problema">⚠️ Problema</option>
                            <option value="soluzione">✅ Soluzione</option>
                            <option value="richiesta">❓ Richiesta</option>
                            <option value="aggiornamento">🔄 Aggiornamento</option>
                            <option value="info">ℹ️ Info</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">Priorità</label>
                        <select id="chat_priorita" name="priorita" style="width:100%;">
                            <option value="bassa">Bassa</option>
                            <option value="normale" selected>Normale</option>
                            <option value="alta">Alta</option>
                            <option value="urgente">🚨 Urgente</option>
                        </select>
                    </div>
                    <div>
                        <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">Data/Ora</label>
                        <input type="datetime-local" id="chat_data" name="data_messaggio" style="width:100%;" value="">
                    </div>
                </div>
                <div>
                    <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">Messaggio / Note *</label>
                    <textarea id="chat_messaggio" name="messaggio" required placeholder="Scrivi nota, problema riscontrato, soluzione adottata..."></textarea>
                </div>
                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <label style="font-size:10px;font-weight:800;color:#0c4a6e;text-transform:uppercase;">📎 Allegato opzionale</label>
                    <input type="file" id="chat_allegato" name="allegato" accept=".jpg,.jpeg,.png,.gif,.pdf,.webp,.txt,.log" style="font-size:11px;">
                </div>
                <div class="chat-form-actions">
                    <span id="chatFormStatus" style="font-size:11px; color:#64748b; flex:1;"></span>
                    <button type="button" class="btn-chat-chiudi" onclick="chiudiChatIntervento()"><span class="btn-text-label">Annulla</span><span class="btn-icon-mobile" style="display:none; font-size:18px; font-weight:900;">✕</span></button>
                    <button type="submit" id="btnInviaChat" class="btn-chat-invia"><span class="btn-text-label">Invia</span><span class="btn-icon-mobile" style="display:none; font-size:18px; font-weight:900;">✓</span></button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODALE ALLEGATO CHAT - SENIOR - SOLO MODALE -->
<div id="modalAllegatoChat" class="modal-allegato-overlay" style="display:none; position:fixed; inset:0; z-index:10060; background:rgba(15,23,42,.75); backdrop-filter:blur(8px); align-items:center; justify-content:center; padding:16px;" onclick="if(event.target===this) chiudiAllegatoChat()">
    <div class="modal-allegato-content" style="background:white; width:96%; max-width:900px; max-height:92vh; border-radius:14px; border:1.5px solid #bae6fd; box-shadow:0 20px 50px rgba(0,0,0,.3); overflow:hidden; display:flex; flex-direction:column;">
        <div style="background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%); padding:12px 14px; border-bottom:1.5px solid #7dd3fc; display:flex; justify-content:space-between; align-items:center;">
            <span style="font-weight:800; color:#0c4a6e; font-size:13px;">📎 Allegato</span>
            <div style="display:flex; gap:8px; align-items:center;">
                <a id="allegatoDownloadLink" href="#" target="_blank" style="background:#0ea5e9; color:white; border:none; padding:6px 12px; border-radius:6px; font-weight:700; font-size:11px; text-decoration:none;">⬇️ Scarica</a>
                <button onclick="chiudiAllegatoChat()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; width:32px; height:32px; border-radius:8px; cursor:pointer; font-weight:800; color:#475569;">✕</button>
            </div>
        </div>
        <div id="allegatoContainer" style="flex:1; overflow:auto; background:#f8fafc; display:grid; place-items:center; min-height:300px; padding:12px;">
            <div style="color:#64748b;">Caricamento...</div>
        </div>
    </div>
</div>


<script>

// CHAT INTERVENTO - SENIOR JS - FIX APERTURA + PERSISTENZA LETTURA
let chatInterventoCorrente = null;
let chatPollInterval = null;
let chatCacheMessages = [];
let chatChiusaCorrente = false;
let chatStatoLabelCorrente = '';

function apriChatIntervento(e, interventoId){
    // FIX POPUP PERSI: quando apro chat, rimuovi dalla coda persistente le notifiche per questo intervento
    try{
        let idNum = interventoId;
        if(typeof e === 'number' && typeof interventoId === 'undefined'){ idNum = e; }
        idNum = parseInt(idNum,10);
        if(idNum){
            ['softline_notifiche_coda_global_v2','softline_notifiche_coda_global','softline_notifiche_coda_dash_v2','softline_notifiche_coda_dash','chat_popup_mostrate_global_v2','chat_popup_mostrate_global'].forEach(key=>{
                try{
                    const raw = localStorage.getItem(key);
                    if(!raw) return;
                    const arr = JSON.parse(raw);
                    if(!Array.isArray(arr)) return;
                    const filtered = arr.filter(item=>{
                        if(typeof item === 'object' && item !== null && 'intervento_id' in item){
                            return parseInt(item.intervento_id,10) !== idNum;
                        }
                        return true;
                    });
                    if(filtered.length !== arr.length) localStorage.setItem(key, JSON.stringify(filtered));
                }catch(e){}
            });
            try{
                if(typeof codaNotifiche !== 'undefined' && Array.isArray(codaNotifiche)){
                    codaNotifiche = codaNotifiche.filter(n=> parseInt(n.intervento_id,10) !== idNum);
                    if(typeof salvaCodaDash === 'function') salvaCodaDash();
                }
            }catch(e){}
        }
    }catch(e){}

    // Gestisce sia apriChatIntervento(123) che apriChatIntervento(event,123)
    if(typeof e === 'number' && typeof interventoId === 'undefined'){
        interventoId = e;
        e = null;
    }
    if(e && e.target){
        try{
            window._lastChatTarget = e.target;
            if(e.preventDefault) e.preventDefault();
            if(e.stopPropagation) e.stopPropagation();
            if(e.stopImmediatePropagation){ try{ e.stopImmediatePropagation(); }catch(_){} }
        }catch(_){}
    }
    if(!interventoId) return false;
    interventoId = parseInt(interventoId,10);
    if(!interventoId) return false;

    chatInterventoCorrente = interventoId;
    window.chatJustOpenedAt = Date.now();

    const modal = document.getElementById('modalChatIntervento');
    const badge = document.getElementById('chatInterventoIdBadge');
    const clienteEl = document.getElementById('chatInterventoCliente');
    const inputId = document.getElementById('chat_intervento_id');
    const dataInput = document.getElementById('chat_data');
    const csrfInput = document.getElementById('chat_csrf');

    if(badge) badge.textContent = '#'+interventoId;
    if(inputId) inputId.value = interventoId;
    if(dataInput){
        const now = new Date();
        now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
        dataInput.value = now.toISOString().slice(0,16);
    }
    try{
        const tecEl = document.getElementById('chat_tecnico_id');
        const tecnicoLoggatoId = <?= (int)$__tecnicoLoggato ?>;
        if(tecEl && tecnicoLoggatoId){
            tecEl.value = String(tecnicoLoggatoId);
            try{ localStorage.setItem('chat_mio_tecnico_id', String(tecnicoLoggatoId)); }catch(_){}
            try{ localStorage.setItem('chat_mio_tecnico_id_'+interventoId, String(tecnicoLoggatoId)); }catch(_){}
        }
    }catch(_){}
    try{
        const riga = document.querySelector('tr[data-id="'+interventoId+'"]');
        if(riga && clienteEl){
            const nomeCliente = riga.getAttribute('data-cliente-nome') || '';
            clienteEl.textContent = nomeCliente ? ' - '+nomeCliente : '';
        }
    }catch(_){}

    if(!modal){
        console.error('modalChatIntervento non trovato');
        return false;
    }
    modal.classList.add('show');
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';

    caricaChatIntervento(interventoId);

    if(chatPollInterval) clearInterval(chatPollInterval);
    chatPollInterval = setInterval(()=>{ if(chatInterventoCorrente) caricaChatIntervento(chatInterventoCorrente, true); }, 15000);
    return false;
}


function apriAllegatoChat(path){
    if(!path) return;
    const modal=document.getElementById('modalAllegatoChat');
    const cont=document.getElementById('allegatoContainer');
    const dl=document.getElementById('allegatoDownloadLink');
    if(!modal||!cont) return;
    if(dl) dl.href=path;
    const cleanPath = path.replace(/"/g,'');
    const ext=cleanPath.split('.').pop().toLowerCase().split('?')[0];
    const isImg=['jpg','jpeg','png','gif','webp','bmp','svg'].includes(ext);
    const isPdf=ext==='pdf';
    if(isImg){
        cont.innerHTML=`<img src="${cleanPath}" style="max-width:100%; max-height:80vh; border-radius:8px; box-shadow:0 4px 12px rgba(0,0,0,.15);" alt="Allegato">`;
    } else if(isPdf){
        cont.innerHTML=`<iframe src="${cleanPath}" style="width:100%; height:75vh; border:none; border-radius:8px;" title="Allegato PDF"></iframe>`;
    } else {
        const nome = cleanPath.split('/').pop();
        cont.innerHTML=`<div style="text-align:center; padding:20px;"><div style="font-size:48px; margin-bottom:12px;">📄</div><div style="font-weight:700; color:#0c4a6e; margin-bottom:8px;">${nome}</div><div style="font-size:12px; color:#64748b; margin-bottom:12px;">Anteprima non disponibile</div><a href="${cleanPath}" target="_blank" style="background:#0ea5e9; color:white; padding:8px 16px; border-radius:8px; text-decoration:none; font-weight:700;">Apri in nuova scheda</a></div>`;
    }
    modal.style.display='flex';
    document.body.style.overflow='hidden';
}
function chiudiAllegatoChat(){
    const modal=document.getElementById('modalAllegatoChat');
    const cont=document.getElementById('allegatoContainer');
    if(modal) modal.style.display='none';
    if(cont) cont.innerHTML='';
    document.body.style.overflow='';
}


function chiudiChatIntervento(){
    try{
        const c = document.getElementById('chatMessagesContainer');
        let ultimo = 0;
        if(c){
            const dl = c.getAttribute('data-last');
            if(dl) ultimo = parseInt(dl,10) || 0;
        }
        if(!ultimo && chatCacheMessages && chatCacheMessages.length>0){
            ultimo = chatCacheMessages[chatCacheMessages.length-1]?.id || chatCacheMessages[0]?.id || 0;
        }
        const id = chatInterventoCorrente;
        if(id && ultimo){
            try{
                if(window.chatNotifiche && window.chatNotifiche.setVisto) window.chatNotifiche.setVisto(id, ultimo);
                else localStorage.setItem('chat_visto_'+id, String(ultimo));
            }catch(_){}
            try{ localStorage.setItem('chat_visto_'+id, String(ultimo)); }catch(_){}
            try{ localStorage.setItem('chat_last_notified_'+id, String(ultimo)); }catch(_){}
            try{ localStorage.setItem('chat_broadcast_visto_v24_'+id, String(ultimo)+'|'+Date.now()); }catch(_){}
            try{ localStorage.setItem('chat_broadcast_visto_v29_'+id, String(ultimo)+'|'+Date.now()); }catch(_){}
            try{ localStorage.setItem('chat_broadcast_trigger', JSON.stringify({id:Date.now(), info:{intervento_id:id, ultimo_id:ultimo, tipo:'visto'}})); }catch(_){}
            try{
                document.querySelectorAll('.btn-chat-open[data-intervento-id="'+id+'"], .chat-id-link[data-intervento-id="'+id+'"]').forEach(function(btn){
                    btn.classList.remove('chat-notifica-blu','chat-nuovo-v24','chat-nuovo','intervento-nuovo');
                    btn.style.animation='';
                    btn.style.boxShadow='';
                });
                const row = document.querySelector('tr[data-intervento-id="'+id+'"], tr[data-id="'+id+'"]');
                if(row){ row.classList.remove('chat-notifica-blu','chat-notifica','riga-nuova'); row.style.animation=''; }
            }catch(_){}
            try{
                if(window.parent && window.parent!==window){
                    window.parent.postMessage({type:'CHAT_VISTO', intervento_id:id, ultimo_id:ultimo}, window.location.origin);
                }
                if('serviceWorker' in navigator && navigator.serviceWorker.controller){
                    navigator.serviceWorker.controller.postMessage({type:'CHAT_VISTO', intervento_id:id});
                }
            }catch(_){}
            try{
                if(window.titleFlashTimer){ clearInterval(window.titleFlashTimer); window.titleFlashTimer=null; }
                if(typeof originalTitle !== 'undefined' && originalTitle) document.title = originalTitle;
                if(typeof unreadCount !== 'undefined') unreadCount = 0;
                if(window.stopFlashTitleGlobal) window.stopFlashTitleGlobal();
            }catch(_){}
            try{
                const toastC = document.getElementById('chatToastContainer');
                if(toastC) toastC.innerHTML='';
            }catch(_){}
            console.log('✅ Chiudi reset letto #'+id+' ultimo='+ultimo);
        }
    }catch(e){ console.log('chiudi reset error', e); }

    const modal = document.getElementById('modalChatIntervento');
    if(modal){ modal.classList.remove('show'); modal.style.display='none'; }
    document.body.style.overflow='';
    chatInterventoCorrente=null;
    chatChiusaCorrente=false;
    chatStatoLabelCorrente='';
    if(chatPollInterval){ clearInterval(chatPollInterval); chatPollInterval=null; }
    const form = document.getElementById('chatForm');
    if(form){ form.reset(); const idEl=document.getElementById('chat_intervento_id'); if(idEl) idEl.value=''; const st=document.getElementById('chatFormStatus'); if(st) st.textContent=''; }
}

function formattaDataChat(dataStr){
    if(!dataStr) return '';
    try{
        const d = new Date(dataStr.replace(' ', 'T'));
        if(isNaN(d)) return dataStr;
        return d.toLocaleString('it-IT', {day:'2-digit', month:'2-digit', year:'numeric', hour:'2-digit', minute:'2-digit'});
    }catch(e){ return dataStr; }
}

function getInitials(nome){
    if(!nome) return '?';
    const parts = nome.trim().split(/\s+/);
    if(parts.length>=2) return (parts[0][0]+parts[parts.length-1][0]).toUpperCase();
    return nome.substring(0,2).toUpperCase();
}

function renderMessaggiChat(messages, silent, isChiusa){
    if(typeof isChiusa === 'undefined') isChiusa = chatChiusaCorrente;
    chatCacheMessages = messages || [];
    const c=document.getElementById('chatMessagesContainer'); if(!c) return;
    if(!messages||messages.length===0){
        let extra = '';
        if(isChiusa){
            extra = '<div style="margin-top:12px; padding:10px; background:#fef3c7; border:1px solid #fcd34d; border-radius:8px; font-size:12px; color:#92400e;">🔒 Chat chiusa - Intervento '+(chatStatoLabelCorrente||'chiuso')+' - non puoi aggiungere messaggi</div>';
        }
        c.innerHTML='<div class="chat-empty"><span class="chat-empty-icon">💬</span><strong>'+(isChiusa ? 'Chat chiusa' : 'Nessun messaggio ancora')+'</strong><br><span style="font-size:13px; color:#94a3b8;">'+(isChiusa ? 'Questa chat è in sola lettura perché l\'intervento è '+ (chatStatoLabelCorrente||'chiuso') +'.' : 'Avvia la conversazione tra tecnici per questo intervento.<br>Le note, problemi e soluzioni resteranno tracciate qui.')+'</span>'+extra+'</div>';
        c.setAttribute('data-count','0');
        c.setAttribute('data-last','0');
        return;
    }
    if(silent && c.getAttribute('data-count')==String(messages.length)){
        const lastAttr = c.getAttribute('data-last');
        const lastId = messages[messages.length-1]?.id;
        if(lastAttr && String(lastId)===String(lastAttr)) return;
    }
    // ORDINA ASC per ultimo messaggio in fondo
    try{ messages=[...messages].sort((a,b)=>{ const da=new Date((a.data_messaggio||'').replace(' ','T')); const db=new Date((b.data_messaggio||'').replace(' ','T')); if(!isNaN(da)&&!isNaN(db)&&da.getTime()!==db.getTime()) return da-db; return parseInt(a.id||0)-parseInt(b.id||0); }); }catch(e){}

    let h=''; 
    if(isChiusa){
        h+='<div style="background:linear-gradient(90deg,#fef3c7 0%,#fde68a 100%); border:1px solid #f59e0b; border-radius:10px; padding:10px 14px; font-size:12px; font-weight:700; color:#92400e; display:flex; align-items:center; gap:8px; margin-bottom:12px;"><span>🔒</span> Chat chiusa - Intervento '+(chatStatoLabelCorrente||'chiuso')+' - solo lettura. Non puoi aggiungere o modificare messaggi.</div>';
    }
    messages.forEach(msg=>{
        const tec=(msg.tecnico_nome||'Tecnico #'+(msg.tecnico_id||'?'));
        const tecSafe=tec.replace(/</g,'&lt;');
        const initials=getInitials(tec);
        const tipo=msg.tipo||'nota'; const prio=msg.priorita||'normale';
        const tipoLabel={nota:'Nota',problema:'Problema',soluzione:'Soluzione',richiesta:'Richiesta',aggiornamento:'Aggiornamento',info:'Info'}[tipo]||tipo;
        const tipoIcon={nota:'📝',problema:'⚠️',soluzione:'✅',richiesta:'❓',aggiornamento:'🔄',info:'ℹ️'}[tipo]||'💬';
        const prioLabel={bassa:'Bassa',normale:'Normale',alta:'Alta',urgente:'Urgente'}[prio]||prio;
        const prioIcon={bassa:'',normale:'',alta:'🔥',urgente:'🚨'}[prio]||'';
        const dataFmt=formattaDataChat(msg.data_messaggio);
        const testo=(msg.messaggio||'').replace(/\r/g,'').replace(/\n\s*\n+/g,'\n').replace(/</g,'&lt;').replace(/\n/g,'<br>').replace(/(<br>\s*){2,}/g,'<br>');
        const alleg=msg.allegato_path?`<div class="chat-msg-allegato">📎 <a href="javascript:void(0)" onclick="apriAllegatoChat(\'${msg.allegato_path.replace(/'/g,"\\'").replace(/"/g,'')}\')" style="color:#0ea5e9; font-weight:700; text-decoration:none; cursor:pointer;">Apri allegato</a> <span style="color:#64748b; font-size:11px; margin-left:6px;">${msg.allegato_path.split('/').pop()}</span></div>`:'';
        const azioni = isChiusa ? `<div class="chat-msg-actions"><span style="margin-left:auto; font-size:10px; color:#9ca3af; font-weight:700;">🔒 Solo lettura</span></div>` : `<div class="chat-msg-actions">
                <div style="display:flex; gap:6px; margin-left:auto; align-items:center;">
                    <label style="display:flex; align-items:center; gap:4px; font-size:11px; font-weight:700; color:#0c4a6e; cursor:pointer; background:#f0f9ff; border:1.5px solid #7dd3fc; padding:4px 10px; border-radius:999px; user-select:none;">
                        <input type="checkbox" class="chat-rispondi-check" data-msg-id="${msg.id}" onchange="toggleRispondiChat(${msg.id}, this)" style="width:13px; height:13px; cursor:pointer;"> Rispondi
                    </label>
                    <button type="button" class="btn-msg-action btn-modifica" onclick="modificaMessaggioChat(${msg.id})" title="Modifica" style="background:#f0f9ff; border:1px solid #bae6fd; color:#0369a1; font-size:10px; font-weight:700; padding:4px 8px; border-radius:999px; cursor:pointer;">✏️</button>
                    <button type="button" class="btn-msg-action btn-elimina" onclick="eliminaMessaggioChat(${msg.id})" title="Elimina messaggio" style="background:#fff1f2; border:1px solid #fecdd3; color:#be123c; font-size:10px; font-weight:700; padding:4px 8px; border-radius:999px; cursor:pointer; line-height:1; min-width:auto;">🗑️</button>
                </div>
            </div>`;
        h+=`<div class="chat-msg tipo-${tipo} ${isChiusa ? 'chat-chiusa-msg' : ''}" style="${isChiusa ? 'opacity:0.9;' : ''}">
            <div class="chat-msg-header">
                <div class="chat-msg-tecnico-wrap">
                    <div class="chat-avatar" style="${isChiusa ? 'filter:grayscale(0.5);' : ''}">${initials}</div>
                    <div class="chat-tecnico-info">
                        <div class="chat-msg-tecnico">${tecSafe}</div>
                        <div class="chat-msg-sub">👤 Tecnico • 🕒 ${dataFmt}</div>
                    </div>
                </div>
                <div class="chat-msg-meta">
                    <span class="chat-msg-tipo tipo-${tipo}">${tipoIcon} ${tipoLabel}</span>
                    <span class="chat-priorita priorita-${prio}">${prioIcon} ${prioLabel}</span>
                </div>
            </div>
            <div class="chat-msg-text">${testo}</div>
            ${alleg}
            ${azioni}
        </div>`;
    });
    c.innerHTML=h;
    c.setAttribute('data-count', String(messages.length));
    c.setAttribute('data-last', String(messages[messages.length-1]?.id||messages[0]?.id||''));
    const scrollToLast = () => { try{ c.scrollTop=c.scrollHeight; const lastEl=c.lastElementChild; if(lastEl) lastEl.scrollIntoView({behavior:'auto', block:'end'}); }catch(e){} };
    if(!silent){ requestAnimationFrame(()=>requestAnimationFrame(scrollToLast)); setTimeout(scrollToLast,60); setTimeout(scrollToLast,250); } else { const isNearBottom=(c.scrollHeight - c.scrollTop - c.clientHeight)<180; if(isNearBottom) scrollToLast(); }
}

function caricaChatIntervento(id, silent){
    const c=document.getElementById('chatMessagesContainer');
    if(!silent && c) c.innerHTML='<div class="chat-loading">⏳ Caricamento chat #'+id+'...</div>';
    fetch('chat_intervento.php?action=list&intervento_id='+encodeURIComponent(id), {headers:{'X-Requested-With':'XMLHttpRequest'}})
    .then(r=>r.json()).then(j=>{
        if(j.success){
            if(typeof j.chat_chiusa !== 'undefined'){
                chatChiusaCorrente = !!j.chat_chiusa;
                chatStatoLabelCorrente = j.stato_label || '';
            }
            renderMessaggiChat(j.data||[], !!silent, chatChiusaCorrente);
            // Aggiorna badge conteggio
            try{
                const cnt = (j.data||[]).length;
                document.querySelectorAll('.btn-chat-open[data-intervento-id="'+id+'"], .chat-id-link[data-intervento-id="'+id+'"]').forEach(function(link){
                    let b=link.querySelector('.chat-badge');
                    if(cnt>0){
                        if(!b){ b=document.createElement('span'); b.className='chat-badge'; b.style.cssText='margin-left:4px;background:#ef4444;color:white;font-size:10px;font-weight:900;min-width:18px;height:18px;border-radius:999px;display:inline-grid;place-items:center;padding:0 5px;'; link.appendChild(b); }
                        b.textContent=cnt;
                    } else { if(b) b.remove(); }
                });
            }catch(_){}
            // Segna come letto quando apro (non silent)
            try{
                if(!silent && j.data && j.data.length>0){
                    const ultimo = j.data[j.data.length-1]?.id || j.data[0]?.id || 0;
                    if(ultimo){
                        try{ if(window.chatNotifiche && window.chatNotifiche.setVisto) window.chatNotifiche.setVisto(id, ultimo); }catch(_){}
                        try{ localStorage.setItem('chat_visto_'+id, String(ultimo)); }catch(_){}
                        try{ localStorage.setItem('chat_last_notified_'+id, String(ultimo)); }catch(_){}
                        try{ localStorage.setItem('chat_broadcast_visto_v24_'+id, String(ultimo)+'|'+Date.now()); }catch(_){}
                        try{ localStorage.setItem('chat_broadcast_visto_v29_'+id, String(ultimo)+'|'+Date.now()); }catch(_){}
                        try{ localStorage.setItem('chat_broadcast_trigger', JSON.stringify({id:Date.now(), info:{intervento_id:id, ultimo_id:ultimo, tipo:'visto'}})); }catch(_){}
                        document.querySelectorAll('.btn-chat-open[data-intervento-id="'+id+'"], .chat-id-link[data-intervento-id="'+id+'"]').forEach(function(btn){
                            btn.classList.remove('chat-notifica-blu','chat-nuovo-v24','chat-nuovo','intervento-nuovo');
                            btn.style.animation='';
                            btn.style.boxShadow='';
                        });
                        const row = document.querySelector('tr[data-intervento-id="'+id+'"], tr[data-id="'+id+'"]');
                        if(row){ row.classList.remove('chat-notifica-blu'); row.style.animation=''; }
                        try{
                            if(window.parent && window.parent!==window){
                                window.parent.postMessage({type:'CHAT_VISTO', intervento_id:id, ultimo_id:ultimo}, window.location.origin);
                            }
                        }catch(_){}
                        try{
                            if(window.titleFlashTimer){ clearInterval(window.titleFlashTimer); window.titleFlashTimer=null; }
                            if(typeof originalTitle !== 'undefined' && originalTitle) document.title = originalTitle;
                        }catch(_){}
                        console.log('✅ Letto #'+id+' ultimo='+ultimo);
                    }
                }
            }catch(e3){ console.log('letto error', e3); }
        } else {
            if(!silent && c) c.innerHTML='<div class="chat-empty">❌ '+(j.error||'Errore')+'</div>';
        }
    }).catch(err=>{
        if(!silent && c) c.innerHTML='<div class="chat-empty">❌ '+err+'</div>';
    });
}

function inviaChatIntervento(e){
    if(e) e.preventDefault();
    const form=document.getElementById('chatForm');
    const btn=document.getElementById('btnInviaChat');
    const st=document.getElementById('chatFormStatus');
    const idEl=document.getElementById('chat_intervento_id');
    const tecEl=document.getElementById('chat_tecnico_id');
    const msgEl=document.getElementById('chat_messaggio');
    if(!idEl || !tecEl || !msgEl) return false;
    const id=idEl.value;
    const tec=tecEl.value;
    const msg=msgEl.value.trim();
    if(chatChiusaCorrente){
        if(st){ st.textContent='🔒 Chat chiusa - non puoi scrivere'; st.style.color='#dc2626'; }
        return false;
    }
    if(!id||!tec||msg.length<2){
        if(st){ st.textContent='⚠️ Seleziona tecnico e scrivi almeno 2 caratteri'; st.style.color='#dc2626'; }
        return false;
    }
    if(btn){ btn.disabled=true; btn.textContent='⏳ Invio...'; }
    if(st){ st.textContent='⏳ Invio in corso...'; st.style.color='#64748b'; }
    const fd=new FormData(form);
    fd.set('action','add');
    try{ if(typeof chatRispostaId !== 'undefined' && chatRispostaId){ fd.set('risposta_a', String(chatRispostaId)); fd.set('reply_to', String(chatRispostaId)); } }catch(_){}
    fetch('chat_intervento.php',{method:'POST', body:fd, headers:{'X-Requested-With':'XMLHttpRequest'}, credentials:'same-origin'})
    .then(r=>r.json()).then(j=>{
        if(j.success){
            if(st){ st.textContent='✅ Messaggio inviato!'; st.style.color='#16a34a'; }
            msgEl.value=''; try{ if(typeof clearRispostaChat==='function') clearRispostaChat(); }catch(_){}
            const a=document.getElementById('chat_allegato'); if(a) a.value='';
            try{
                if(tec){
                    localStorage.setItem('chat_mio_tecnico_id', String(tec));
                    localStorage.setItem('chat_mio_tecnico_id_'+id, String(tec));
                    if(j.data && j.data.id){
                        localStorage.setItem('chat_visto_'+id, String(j.data.id));
                        localStorage.setItem('chat_last_notified_'+id, String(j.data.id));
                    }
                }
            }catch(_){}
            caricaChatIntervento(id);
            setTimeout(()=>{ if(st) st.textContent=''; },2500);
        } else {
            if(st){ st.textContent='❌ '+(j.error||'Errore'); st.style.color='#dc2626'; }
        }
    }).catch(err=>{
        if(st){ st.textContent='❌ '+err; st.style.color='#dc2626'; }
    }).finally(()=>{
        if(btn){ btn.disabled=false; try{btn.textContent='Invia';}catch(e){} }
        const btnHeader2 = document.getElementById('btnInviaChatHeader');
        if(btnHeader2){ btnHeader2.disabled=false; try{btnHeader2.textContent='Invia';}catch(e){} }
    });
    return false;
}


function modificaMessaggioChat(chatId){
    if(!chatId||!chatInterventoCorrente) return;
    let msgData=null; try{ if(chatCacheMessages) msgData=chatCacheMessages.find(m=>parseInt(m.id)===parseInt(chatId)); }catch(e){}
    const testo=msgData?msgData.messaggio:''; const tipo=msgData?msgData.tipo:'nota'; const prio=msgData?msgData.priorita:'normale';
    const overlay=document.createElement('div'); overlay.id='editOverlay_'+chatId;
    overlay.style.cssText='position:fixed; inset:0; z-index:10050; background:rgba(15,23,42,.55); backdrop-filter:blur(4px); display:flex; align-items:center; justify-content:center; padding:16px;';
    overlay.innerHTML=`<div style="background:white; width:100%; max-width:520px; border-radius:14px; border:1.5px solid #bae6fd; box-shadow:0 20px 40px rgba(0,0,0,.2); overflow:hidden;"><div style="background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%); padding:12px 14px; border-bottom:1.5px solid #7dd3fc; display:flex; justify-content:space-between; align-items:center;"><span style="font-weight:800; color:#0c4a6e; font-size:13px;">✏️ Modifica #${chatId}</span></div><div style="padding:14px; display:flex; flex-direction:column; gap:10px;"><div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;"><div><label style="font-size:10px; font-weight:800; color:#0c4a6e;">Tipo</label><select id="edit_tipo_${chatId}" style="width:100%; height:36px; border:1.5px solid #bae6fd; border-radius:8px; padding:0 8px; font-size:12px;"><option value="nota" ${tipo==='nota'?'selected':''}>📝 Nota</option><option value="problema" ${tipo==='problema'?'selected':''}>⚠️ Problema</option><option value="soluzione" ${tipo==='soluzione'?'selected':''}>✅ Soluzione</option><option value="richiesta" ${tipo==='richiesta'?'selected':''}>❓ Richiesta</option><option value="aggiornamento" ${tipo==='aggiornamento'?'selected':''}>🔄 Aggiornamento</option><option value="info" ${tipo==='info'?'selected':''}>ℹ️ Info</option></select></div><div><label style="font-size:10px; font-weight:800; color:#0c4a6e;">Priorità</label><select id="edit_prio_${chatId}" style="width:100%; height:36px; border:1.5px solid #bae6fd; border-radius:8px; padding:0 8px; font-size:12px;"><option value="bassa" ${prio==='bassa'?'selected':''}>Bassa</option><option value="normale" ${prio==='normale'?'selected':''}>Normale</option><option value="alta" ${prio==='alta'?'selected':''}>Alta</option><option value="urgente" ${prio==='urgente'?'selected':''}>🚨 Urgente</option></select></div></div><div><label style="font-size:10px; font-weight:800; color:#0c4a6e;">Messaggio *</label><textarea id="edit_testo_${chatId}" style="width:100%; min-height:100px; border:1.5px solid #7dd3fc; border-radius:8px; padding:10px; font-size:13px; font-family:inherit; resize:vertical;">${testo.replace(/</g,'&lt;')}</textarea></div><div style="display:flex; gap:8px; justify-content:flex-end;"><button type="button" onclick="document.getElementById('editOverlay_${chatId}').remove()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; padding:8px 14px; border-radius:8px; font-weight:700; font-size:12px; cursor:pointer; color:#334155; min-width:70px; display:inline-flex; align-items:center; justify-content:center;">Annulla</button><button type="button" onclick="salvaModificaChat(${chatId})" style="background:#0ea5e9; color:white; border:none; padding:8px 16px; border-radius:8px; font-weight:800; font-size:12px; cursor:pointer;">💾 Salva</button></div></div></div>`;
    overlay.addEventListener('click', function(e){ if(e.target===overlay) overlay.remove(); });
    document.body.appendChild(overlay);
}

let chatRispostaId = null;
function toggleRispondiChat(msgId, checkbox){
    try{
        const isChecked = checkbox && checkbox.checked;
        document.querySelectorAll('.chat-rispondi-check').forEach(cb=>{ if(cb !== checkbox) cb.checked = false; });
        const msgTextarea = document.getElementById('chat_messaggio');
        const hiddenResp = document.getElementById('chat_risposta_a');
        const hiddenReply = document.getElementById('chat_reply_to');
        if(!isChecked){
            chatRispostaId = null;
            if(hiddenResp) hiddenResp.value = '';
            if(hiddenReply) hiddenReply.value = '';
            return;
        }
        chatRispostaId = msgId;
        if(hiddenResp) hiddenResp.value = String(msgId);
        if(hiddenReply) hiddenReply.value = String(msgId);
        let msgOrig = null;
        try{ if(typeof chatCacheMessages !== 'undefined' && Array.isArray(chatCacheMessages)){ msgOrig = chatCacheMessages.find(m=> parseInt(m.id) === parseInt(msgId)); } }catch(e){}
        if(msgOrig && msgTextarea){
            const tecNome = (msgOrig.tecnico_nome || 'Tecnico').replace(/"/g,'');
            const testoOrig = (msgOrig.messaggio || '').substring(0,120).replace(/\n/g,' ').trim();
            const prefix = `Risposta a #${msgId} (${tecNome}): "${testoOrig}"\n\n`;
            if(!msgTextarea.value.trim()){ msgTextarea.value = prefix; }
            else if(msgTextarea.value.indexOf('Risposta a #') === -1){ msgTextarea.value = prefix + msgTextarea.value; }
            else { msgTextarea.value = msgTextarea.value.replace(/Risposta a #\d+.*\n\n/, prefix); }
            msgTextarea.focus();
            try{ msgTextarea.scrollIntoView({behavior:'smooth', block:'center'}); }catch(e){}
        }
    }catch(e){ console.log('toggleRispondiChat error', e); }
}
function clearRispostaChat(){
    chatRispostaId = null;
    document.querySelectorAll('.chat-rispondi-check').forEach(cb=> cb.checked = false);
    const hr = document.getElementById('chat_risposta_a'); if(hr) hr.value='';
    const hr2 = document.getElementById('chat_reply_to'); if(hr2) hr2.value='';
}



function salvaModificaChat(chatId){
    const testoEl=document.getElementById('edit_testo_'+chatId); const tipoEl=document.getElementById('edit_tipo_'+chatId); const prioEl=document.getElementById('edit_prio_'+chatId);
    if(!testoEl) return; const nuovo=testoEl.value.trim(); if(nuovo.length<2){ alert('Min 2 caratteri'); return; }
    const fd=new FormData(); fd.set('action','edit'); fd.set('intervento_id', chatInterventoCorrente); fd.set('chat_id', chatId); fd.set('messaggio', nuovo); fd.set('tipo', tipoEl?tipoEl.value:'nota'); fd.set('priorita', prioEl?prioEl.value:'normale');
    const csrf=document.getElementById('chat_csrf'); if(csrf) fd.set('csrf_token', csrf.value);
    fetch('chat_intervento.php',{method:'POST', body:fd}).then(r=>r.json()).then(j=>{ if(j.success){ const ov=document.getElementById('editOverlay_'+chatId); if(ov) ov.remove(); caricaChatIntervento(chatInterventoCorrente); } else alert(j.error||'Errore'); }).catch(err=>alert('Errore: '+err));
}


function eliminaMessaggioChat(chatId){
    if(!chatId||!chatInterventoCorrente) return;
    if(!confirm('Eliminare questo messaggio?')) return;
    const fd=new FormData();
    fd.set('action','delete');
    fd.set('intervento_id', chatInterventoCorrente);
    fd.set('chat_id', chatId);
    const csrf=document.getElementById('chat_csrf');
    if(csrf) fd.set('csrf_token', csrf.value);
    fetch('chat_intervento.php',{method:'POST', body:fd}).then(r=>r.json()).then(j=>{
        if(j.success) caricaChatIntervento(chatInterventoCorrente);
        else alert(j.error||'Errore');
    });
}

// Fallback delegato - riattiva apertura se inline onclick fallisce
(function(){
    function handleChatClick(e){
        const link = e.target.closest('.chat-id-link, .btn-chat-open');
        if(!link) return;
        const id = link.getAttribute('data-intervento-id');
        if(!id) return;
        // Se siamo su pulsante chat, apri
        try{
            if(e.cancelable) e.preventDefault();
            e.stopPropagation();
            if(e.stopImmediatePropagation){ try{ e.stopImmediatePropagation(); }catch(_){} }
        }catch(_){}
        apriChatIntervento(e, parseInt(id,10));
        return false;
    }
    document.addEventListener('click', handleChatClick, true);
    document.addEventListener('touchend', function(e){
        const link = e.target.closest('.chat-id-link, .btn-chat-open');
        if(!link) return;
        const id = link.getAttribute('data-intervento-id');
        if(!id) return;
        try{ if(e.cancelable) e.preventDefault(); e.stopPropagation(); }catch(_){}
        apriChatIntervento(e, parseInt(id,10));
    }, {passive:false, capture:true});
})();

// Esponi globali
window.apriChatIntervento = apriChatIntervento;
window.chiudiChatIntervento = chiudiChatIntervento;
window.caricaChatIntervento = caricaChatIntervento;
window.inviaChatIntervento = inviaChatIntervento;
window.eliminaMessaggioChat = eliminaMessaggioChat;

</script>

<!-- LOCK INTERVENTO SYSTEM - SENIOR 2026 -->
<input type="hidden" id="lock_token_input_global" name="lock_token" value="">
<script>

// NOTIFICHE ELIMINATE - BADGE MANTENUTO - FIX SENIOR
(function(){
    console.log('🔕 Notifiche eliminate - badge mantenuto');
    window.pollChat=function(){}; window.pollNuoviInterventi=function(){};
    window.evidenziaRiga=function(){}; window.mostraToast=function(){}; window.mostraNotificaSistema=function(){};
    window.flashTitle=function(){}; window.pulisciLampeggiGiaLetti=function(){};
    window.getVisto=()=>0; window.setVisto=()=>{}; window.getLastNotified=()=>0; window.setLastNotified=()=>{};
    window.chatNotifiche={pollChat:function(){}, getVisto:()=>0, setVisto:()=>{}, mostraToast:()=>{}, evidenziaRiga:()=>{}};
    try{
        document.querySelectorAll('.chat-notifica-blu, .chat-nuovo-v24, .chat-nuovo, .intervento-nuovo, .riga-nuova').forEach(el=>{ el.classList.remove('chat-notifica-blu','chat-nuovo-v24'); el.style.animation=''; });
        const tc=document.getElementById('chatToastContainer'); if(tc) tc.remove();
    }catch(e){}
})();
</script>

<script src="lock_intervento.js?v=9"></script>
<script>
document.addEventListener('DOMContentLoaded', function(){
    try {
        let forms = document.querySelectorAll('form');
        forms.forEach(function(f){
            let azione = f.querySelector('input[name="azione"]');
            if (azione && azione.value === 'modifica') {
                if (!f.querySelector('input[name="lock_token"]')) {
                    let inp = document.createElement('input');
                    inp.type='hidden'; inp.name='lock_token'; inp.value=window.LOCK_TOKEN||'';
                    f.appendChild(inp);
                }
            }
        });
    } catch(e){}
});
</script>

<!-- SENIOR FIX 2026: POPUP NOTIFICA CHAT PER TECNICO ASSEGNATO - NON MODIFICA LAYOUT ESISTENTE -->
<div id="chatNotificaPopupOverlay" style="display:none; position:fixed; inset:0; z-index:10060; background:rgba(15,23,42,.55); backdrop-filter:blur(4px); align-items:center; justify-content:center; padding:16px;">
  <div style="background:white; width:100%; max-width:460px; border-radius:16px; border:1.5px solid #bae6fd; box-shadow:0 20px 40px rgba(0,0,0,.25); overflow:hidden; animation: chatPopupIn .22s ease-out;">
    <div style="background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%); padding:14px 16px; border-bottom:1.5px solid #7dd3fc; display:flex; justify-content:space-between; align-items:center;">
      <span style="font-weight:900; color:#0c4a6e; font-size:14px; display:flex; align-items:center; gap:8px;"><span style="background:#0ea5e9;color:white;width:26px;height:26px;border-radius:8px;display:grid;place-items:center;font-size:13px;">💬</span> Nuovo messaggio chat</span>
      <button type="button" onclick="chiudiNotificaChatPopup()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; width:28px; height:28px; border-radius:8px; cursor:pointer; font-weight:800;">✕</button>
    </div>
    <div style="padding:16px; display:flex; flex-direction:column; gap:12px;">
      <div id="chatNotificaPopupContenuto" style="font-size:13px; color:#334155; line-height:1.6; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px;"></div>
      <div id="chatNotificaPopupMeta" style="font-size:11px; color:#64748b;"></div>
      <div style="display:flex; gap:8px; justify-content:flex-end; margin-top:4px;">
        <button type="button" onclick="chiudiNotificaChatPopup()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; padding:8px 14px; border-radius:8px; font-weight:700; cursor:pointer; font-size:12px;">Chiudi</button>
        <button type="button" id="btnApriChatDaNotifica" style="background:linear-gradient(180deg,#0ea5e9 0%,#0284c7 100%); color:white; border:none; padding:8px 18px; border-radius:8px; font-weight:800; cursor:pointer; font-size:12px; box-shadow:0 2px 8px rgba(14,165,233,.35);">💬 Apri chat</button>
      </div>
    </div>
  </div>
</div>
<style>
@keyframes chatPopupIn { from { opacity:0; transform:translateY(10px) scale(.98); } to { opacity:1; transform:translateY(0) scale(1); } }
#chatNotificaPopupOverlay.show { display:flex !important; }
</style>

<script>
// --- SENIOR PHP: POPUP NOTIFICA CHAT PER TECNICO ASSEGNATO ---
(function(){
    const OVERLAY_ID = 'chatNotificaPopupOverlay';
    const CONT_ID = 'chatNotificaPopupContenuto';
    const META_ID = 'chatNotificaPopupMeta';
    const BTN_APRI_ID = 'btnApriChatDaNotifica';
    
    let codaNotifiche = [];
    let notificaCorrente = null;
    let pollingAttivo = true;
    let ultimoCheck = 0;
    let notificheGiaMostrate = new Set();
    
    try {
        const salvate = JSON.parse(localStorage.getItem('chat_popup_mostrate') || '[]');
        salvate.forEach(id => notificheGiaMostrate.add(id));
    } catch(e) {}
    
    function salvaMostrate() {
        try {
            localStorage.setItem('chat_popup_mostrate', JSON.stringify(Array.from(notificheGiaMostrate).slice(-100)));
            localStorage.setItem(KEY_MOSTRATE_DASH, JSON.stringify(Array.from(notificheGiaMostrate).slice(-200)));
        } catch(e) {}
    }
    function salvaCodaDash(){ try{ localStorage.setItem(KEY_CODA_DASH, JSON.stringify(codaNotifiche.slice(0,50))); }catch(e){} }
    
    function escHtml(s) {
        if (!s) return '';
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }
    
    window.chiudiNotificaChatPopup = function() {
        const ov = document.getElementById(OVERLAY_ID);
        if (ov) ov.classList.remove('show');
        notificaCorrente = null;
        // Se ci sono altre in coda, mostra la prossima dopo 800ms
        if (codaNotifiche.length > 0) {
            setTimeout(() => { mostraProssimaNotifica(); }, 800);
        }
    };
    
    function mostraProssimaNotifica() {
        if (notificaCorrente) return; // già aperta
        if (codaNotifiche.length === 0) return;
        
        const notif = codaNotifiche.shift();
        notificaCorrente = notif;
        
        const cont = document.getElementById(CONT_ID);
        const meta = document.getElementById(META_ID);
        const btnApri = document.getElementById(BTN_APRI_ID);
        const ov = document.getElementById(OVERLAY_ID);
        
        if (!cont || !ov) return;
        
        const cliente = escHtml(notif.cliente_nome || 'Cliente');
        const mittente = escHtml(notif.mittente_nome || 'Un tecnico');
        const messaggio = escHtml(notif.messaggio || '').substring(0, 300);
        const interventoId = notif.intervento_id;
        
        cont.innerHTML = `
            <div style="font-weight:800; color:#0c4a6e; margin-bottom:6px;">Intervento #${interventoId} - ${cliente}</div>
            <div style="margin-bottom:8px;"><strong>${mittente}</strong> ha scritto:</div>
            <div style="background:white; border:1px solid #bae6fd; border-radius:8px; padding:8px 10px; font-style:italic; color:#0c4a6e;">"${messaggio}${notif.messaggio && notif.messaggio.length > 300 ? '...' : ''}"</div>
        `;
        
        if (meta) {
            const data = notif.created_at ? new Date(notif.created_at).toLocaleString('it-IT') : '';
            meta.textContent = `📅 ${data} • Intervento #${interventoId} assegnato a te`;
        }
        
        if (btnApri) {
            btnApri.onclick = function() {
                // Chiudi popup e apri chat
                const idDaAprire = notif.intervento_id;
                const notifId = notif.id;
                chiudiNotificaChatPopup();
                
                // Marca come letta
                fetch('chat_intervento.php', {
                    method: 'POST',
                    headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
                    body: 'action=notifiche_read&notifica_id='+encodeURIComponent(notifId)+'&csrf_token='+encodeURIComponent(document.getElementById('chat_csrf')?.value || document.querySelector('input[name="csrf_token"]')?.value || '')
                }).catch(()=>{});
                
                // Apri chat intervento
                try {
                    if (typeof apriChatIntervento === 'function') {
                        apriChatIntervento(parseInt(idDaAprire,10));
                    }
                } catch(e) { console.error('Errore apertura chat da notifica', e); }
            };
        }
        
        ov.classList.add('show');
        
        // Suono opzionale (se browser lo permette) - vibrazione leggera
        try {
            if (navigator.vibrate) navigator.vibrate(200);
        } catch(e) {}
        
        // NON segnare qui, solo salva coda
        salvaCodaDash();
    }
    
    function pollNotificheChat() {
        if (!pollingAttivo) return;
        // Non pollare se la pagina è nascosta per risparmiare risorse (ma riprendi quando torna visibile)
        if (document.hidden) {
            setTimeout(pollNotificheChat, 15000);
            return;
        }
        
        fetch('chat_intervento.php?action=notifiche_list', {
            headers: {'X-Requested-With':'XMLHttpRequest'},
            cache: 'no-store',
            credentials: 'same-origin'
        })
        .then(r => r.json())
        .then(j => {
            if (j && j.success && Array.isArray(j.data) && j.data.length > 0) {
                // Filtra notifiche già mostrate in questa sessione e già aperte
                const nuove = j.data.filter(n => !notificheGiaMostrate.has(n.id));
                
                // Se sono in chat aperta per stesso intervento, non mostrare popup (verrà segnata come letta dal server su list)
                const chatApertaId = (typeof chatInterventoCorrente !== 'undefined' ? chatInterventoCorrente : null) || window.chatInterventoCorrente || null;
                
                nuove.forEach(notif => {
                    // FIX: NON skippare popup se è risposta al mio messaggio, anche se sono dentro la chat
                    // Prima skippava sempre quando chat aperta, ora mostra popup lo stesso per le risposte
                    if (chatApertaId && parseInt(chatApertaId,10) === parseInt(notif.intervento_id,10)) {
                        // Se sono già in chat, non mostrare popup solo se NON è una risposta diretta a me?
                        // Per ora, se chat aperta, marca come letta SOLO se non è risposta (per evitare spam), ma per le risposte mostra comunque popup
                        // Controlliamo se la notifica è per risposta: se mittente diverso e coda contiene messaggio con risposta_a, mostriamo
                        // Semplice: se chat aperta, NON marcare subito come letta, lascia che caricaChat mostri messaggio, MA mostra popup se è risposta
                        // Per fix richiesto: quando rispondi, invia popup anche se destinatario ha chat aperta
                        // Quindi NON fare return qui, lascia che vada in coda
                        // Marca come letta solo se vuoi evitare popup duplicato, ma per debug lasciamo popup
                        // fetch('chat_intervento.php', {
                        //     method: 'POST',
                        //     headers: {'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
                        //     body: 'action=notifiche_read&notifica_id='+encodeURIComponent(notif.id)+'&csrf_token='+encodeURIComponent(document.getElementById('chat_csrf')?.value || '')
                        // }).catch(()=>{});
                        // notificheGiaMostrate.add(notif.id);
                        // return;
                    }
                    
                    // Aggiungi in coda se non già presente
                    if (!codaNotifiche.find(x => x.id === notif.id)) {
                        codaNotifiche.push(notif);
                    }
                });
                
                if (codaNotifiche.length > 0 && !notificaCorrente) {
                    mostraProssimaNotifica();
                }
                
                salvaMostrate();
            }
        })
        .catch(err => {
            var m = err && err.message ? err.message : '';
            if (m.indexOf('A listener indicated') === -1 && m.indexOf('message channel closed') === -1) console.log('Poll notifiche chat errore (silenzioso):', err);
        })
        .finally(() => {
            // Prossimo poll tra 12 secondi
            setTimeout(pollNotificheChat, 12000);
        });
    }
    
    // FIX POPUP PERSI: se siamo dentro index.php con polling globale, disattiva polling locale per evitare doppi popup e perdite
    const hasGlobalPolling = (() => {
        try {
            return window.top && window.top !== window.self && window.top.chatPopupNotifiche && typeof window.top.chatPopupNotifiche.poll === 'function';
        } catch(e){ return false; }
    })();
    if (hasGlobalPolling) {
        console.log('🔔 Polling globale attivo in index.php - disattivo polling locale dashboard per evitare popup persi');
        pollingAttivo = false;
        return;
    }
    // Avvia polling dopo 5 secondi dal caricamento
    setTimeout(() => {
        console.log('🔔 Avvio polling notifiche chat per tecnico assegnato');
        pollNotificheChat();
    }, 5000);
    
    // Riprendi polling quando la pagina torna visibile
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            setTimeout(pollNotificheChat, 1000);
        }
    });
    
    // Espone per debug
    window.chatPopupNotifiche = {
        poll: pollNotificheChat,
        coda: () => codaNotifiche,
        corrente: () => notificaCorrente,
        chiudi: () => chiudiNotificaChatPopup()
    };
    
})();
</script>

</body>
</html>

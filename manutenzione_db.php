<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';

// =========================================================
// SICUREZZA - SOLO AMMINISTRATORE (abilitato=1)
// File: manutenzione_db.php - VACUUM, ANALYZE, REINDEX, backup
// =========================================================
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

// Timeout: 60 min di inattivita
if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > 3600)) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: login.php?timeout=1');
    exit;
}
$_SESSION['last_activity'] = time();

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$tecnicoIdLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$sessionIsAdmin = (int)($_SESSION['is_admin'] ?? 0) === 1;

// SICUREZZA: solo admin (abilitato=1), rivalidato dal DB a ogni richiesta.
// Mai da sessione (sessione si puo manipolare), mai fallback "se non c'e admin allora tutti admin".
$isAdmin = false;
try {
    if ($tecnicoIdLoggato > 0) {
        $stmt = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
        $stmt->execute([':id' => $tecnicoIdLoggato]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && (int)$row['abilitato'] === 1) {
            $isAdmin = true;
            $_SESSION['is_admin'] = 1;
        } else {
            $_SESSION['is_admin'] = 0;
        }
    }
} catch (Exception $e) { error_log("manutenzione_db admin: ".$e->getMessage()); }

if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial;padding:30px;text-align:center}</style></head><body><h2>Accesso negato</h2><p>Solo amministratore puo accedere alla manutenzione DB.</p></body></html>';
    exit;
}

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

// FIX: usa $dbPath da db.php (che punta a /data/assistenza.db), non __DIR__ diretto.
// Prima puntava a TEST/assistenza.db, il file vuoto da 0 B creato per sbaglio,
// mentre $pdo di db.php puntava gia al DB vero in /data/. Per questo gli altri
// valori erano giusti e solo la riga File: mostrava 0 B.
$db_file = $dbPath ?? (__DIR__ . '/assistenza.db');
$backupDir = dirname($db_file) . '/Backup'; // /data/Backup, protetto da web.config
if (!is_dir($backupDir)) @mkdir($backupDir, 0755, true);

$msg = null;
$err = null;
$resultDetails = null;

// Helper: esegue un PRAGMA / SQL con retry se locked/busy.
// SQLite: checkpoint e VACUUM falliscono subito se c'e un'altra connessione
// (iframe calendario, chat polling, FastCGI IIS che tiene aperto il file).
// Con busy_timeout 30s + 5 tentativi aspetta che il lock si liberi.
function eseguiConRetry(callable $fn, int $tentativi = 10): mixed {
    $ultimo = null;
    for ($i = 0; $i < $tentativi; $i++) {
        try { return $fn(); }
        catch (Throwable $e) {
            $ultimo = $e->getMessage();
            if (str_contains($ultimo, 'locked') || str_contains($ultimo, 'busy') || str_contains($ultimo, 'in progress')) {
                sleep(3);
                continue;
            }
            throw $e;
        }
    }
    throw new Exception("Ancora locked dopo $tentativi tentativi (30 sec): $ultimo. LOCK INCASTRATO: chiudi TUTTE le schede, aspetta 60 sec, ricicla il pool IIS da Plesk (Restart App Pool), poi riprova con una sola scheda. Se resta, non cancellare -wal a mano con IIS acceso.");
}

function formatBytes(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1024*1024) return round($bytes/1024,1) . ' KB';
    if ($bytes < 1024*1024*1024) return round($bytes/1024/1024,2) . ' MB';
    return round($bytes/1024/1024/1024,2) . ' GB';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        $err = "Token CSRF non valido.";
    } else {
        $action = trim($_POST['action'] ?? '');
        try {
            switch ($action) {
                case 'integrity_check':
                    $res = $pdo->query("PRAGMA integrity_check")->fetchAll(PDO::FETCH_COLUMN);
                    $resultDetails = implode("\n", $res);
                    $msg = (trim($resultDetails) === 'ok') ? "✅ Integrity Check OK — DB integro." : "⚠️ Integrity Check: " . $resultDetails;
                    break;
                case 'quick_check':
                    $res = $pdo->query("PRAGMA quick_check")->fetchAll(PDO::FETCH_COLUMN);
                    $resultDetails = implode("\n", $res);
                    $msg = (trim($resultDetails) === 'ok') ? "✅ Quick Check OK." : "⚠️ Quick Check: " . $resultDetails;
                    break;
                case 'wal_checkpoint':
                    // FIX LOCKED: checkpoint con connessione dedicata + retry, non sulla $pdo con statement aperti
                    $stmt = null; $row = null;
                    if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $e2) {} }
                    $pdo = null;
                    $pdoCp = new PDO('sqlite:' . $db_file);
                    $pdoCp->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    $pdoCp->exec("PRAGMA busy_timeout = 60000");
                    // Prima PASSIVE (non blocca, libera quello che puo), poi TRUNCATE (completo)
                    try { $pdoCp->query("PRAGMA wal_checkpoint(PASSIVE)")->fetch(); } catch (Throwable $ePass) {}
                    $res = eseguiConRetry(fn() => $pdoCp->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(PDO::FETCH_ASSOC));
                    $pdoCp = null;
                    require __DIR__ . '/db.php';
                    $resultDetails = json_encode($res, JSON_PRETTY_PRINT);
                    // busy=1 vuol dire che un'altra connessione teneva ancora il lock: checkpoint parziale
                    if (($res['busy'] ?? 0) == 1) {
                        $msg = "⚠️ Checkpoint parziale: un'altra connessione teneva ancora il lock (busy=1). Chiudi le altre schede e riprova.";
                    } else {
                        $msg = "✅ Checkpoint WAL eseguito. WAL e SHM troncati.";
                    }
                    break;
                case 'analyze':
                    eseguiConRetry(fn() => $pdo->exec("ANALYZE"));
                    $msg = "✅ ANALYZE eseguito — statistiche aggiornate.";
                    break;
                case 'reindex':
                    eseguiConRetry(fn() => $pdo->exec("REINDEX"));
                    $msg = "✅ REINDEX eseguito — indici ricostruiti.";
                    break;
                case 'vacuum':
                    // FIX VACUUM: "cannot VACUUM - SQL statements in progress"
                    // SQLite rifiuta VACUUM se sulla stessa connessione c'e ancora
                    // uno statement aperto (es. $stmt del controllo admin, o un query
                    // precedente). Chiudi tutto, apri connessione dedicata SOLO per VACUUM.
                    $stmt = null;
                    $row = null;
                    if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $e2) {} }
                    $pdo = null;
                    $pdoVacuum = new PDO('sqlite:' . $db_file);
                    $pdoVacuum->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    // FIX LOCKED: il VACUUM prima aveva busy_timeout 0, falliva subito.
                    // Ora aspetta 30s e riprova 5 volte: il lock spesso e di un'altra
                    // richiesta dello stesso browser (iframe calendario, chat, polling).
                    $pdoVacuum->exec("PRAGMA busy_timeout = 60000");
                    $pdoVacuum->exec("PRAGMA wal_checkpoint(TRUNCATE)");
                    $tentativi = 0;
                    $fatto = false;
                    $ultimoErr = null;
                    while ($tentativi < 5 && !$fatto) {
                        try {
                            $pdoVacuum->exec("VACUUM");
                            $fatto = true;
                        } catch (Throwable $eVac) {
                            $ultimoErr = $eVac->getMessage();
                            // 6 = locked / 5 = busy: aspetta e riprova
                            if (str_contains($ultimoErr, 'locked') || str_contains($ultimoErr, 'busy')) {
                                $tentativi++;
                                sleep(3);
                            } else {
                                throw $eVac;
                            }
                        }
                    }
                    $pdoVacuum = null;
                    if (!$fatto) {
                        throw new Exception("VACUUM fallito dopo 5 tentativi, DB ancora locked: " . $ultimoErr . ". Chiudi tutte le altre schede del programma e riprova.");
                    }
                    // Riapri connessione principale per stats e resto pagina
                    require __DIR__ . '/db.php';
                    $msg = "✅ VACUUM eseguito — file compattato, spazio liberato.";
                    break;
                case 'vacuum_into':
                    $sqliteVer = $pdo->query("SELECT sqlite_version()")->fetchColumn();
                    $backupFile = $backupDir . '/MAN_assistenza_' . date('Y-m-d_H-i-s') . '.db';
                    if (version_compare($sqliteVer, '3.27.0', '>=')) {
                        // FIX: stesso problema di VACUUM - connessione dedicata
                        $stmt = null;
                        if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable $e2) {} }
                        $pdo = null;
                        $pdoVacuum = new PDO('sqlite:' . $db_file);
                        $pdoVacuum->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                        $pdoVacuum->exec("PRAGMA busy_timeout = 60000");
                        $pdoVacuum->exec("VACUUM INTO '" . str_replace("'", "''", $backupFile) . "'");
                        $pdoVacuum = null;
                        require __DIR__ . '/db.php';
                        $msg = "✅ Backup creato con VACUUM INTO: " . basename($backupFile) . " (SQLite $sqliteVer)";
                    } else {
                        $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch();
                        if (copy($db_file, $backupFile)) {
                            $msg = "✅ Backup creato con copy (SQLite $sqliteVer < 3.27): " . basename($backupFile);
                        } else {
                            $err = "❌ Backup fallito — permessi IIS? Dai scrittura a IUSR su /Backup";
                        }
                    }
                    // --- ROTAZIONE: tiene 7 backup, cancella vecchi ---
                    if (empty($err)) {
                        $allBackups = glob($backupDir . '/MAN_assistenza_*.db');
                        if ($allBackups) {
                            usort($allBackups, fn($a,$b)=> filemtime($b) <=> filemtime($a));
                            $toDelete = array_slice($allBackups, 7);
                            $deletedCount = 0;
                            foreach ($toDelete as $old) {
                                if (@unlink($old)) $deletedCount++;
                            }
                            if ($deletedCount > 0) $msg .= " — Rotazione: $deletedCount vecchi backup eliminati (tenuti 7).";
                            else $msg .= " — Rotazione: tenuti ultimi 7 backup.";
                        }
                    }
                    break;
                case 'cleanup_backup_vecchi':
                    $allBackups = glob($backupDir . '/MAN_assistenza_*.db');
                    if (!$allBackups) { $msg = "Nessun backup da pulire."; break; }
                    usort($allBackups, fn($a,$b)=> filemtime($b) <=> filemtime($a));
                    $toDelete = array_slice($allBackups, 7);
                    $deletedCount = 0;
                    $deletedNames = [];
                    foreach ($toDelete as $old) {
                        if (@unlink($old)) { $deletedCount++; $deletedNames[] = basename($old); }
                    }
                    if ($deletedCount > 0) {
                        $msg = "✅ Pulizia backup: $deletedCount eliminati: " . implode(", ", $deletedNames) . ". Tenuti 7 più recenti.";
                        $resultDetails = "Rimasti:\n" . implode("\n", array_map(fn($f)=> basename($f) . " — " . date('d/m/Y H:i', filemtime($f)) . " — " . formatBytes(filesize($f)), array_slice($allBackups,0,7)));
                    } else {
                        $msg = "✅ Nessun backup vecchio da eliminare — hai già <=7 backup.";
                    }
                    break;
                case 'cleanup_notifiche_7gg':
                    $stmt = $pdo->prepare("DELETE FROM notifiche_chat WHERE created_at < datetime('now','-7 days')");
                    $stmt->execute();
                    $cnt = $stmt->rowCount();
                    $msg = "✅ Pulizia notifiche >7gg: $cnt righe eliminate.";
                    $pdo->exec("PRAGMA wal_checkpoint(TRUNCATE)");
                    break;
                case 'cleanup_notifiche_all':
                    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM notifiche_chat")->fetchColumn();
                    $pdo->exec("DELETE FROM notifiche_chat");
                    $msg = "✅ Tutte le notifiche eliminate: $cnt righe.";
                    break;
                case 'optimize':
                    $res = eseguiConRetry(fn() => $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(PDO::FETCH_ASSOC));
                    eseguiConRetry(fn() => $pdo->exec("ANALYZE"));
                    eseguiConRetry(fn() => $pdo->exec("REINDEX"));
                    $msg = "✅ Ottimizzazione completata: CHECKPOINT + ANALYZE + REINDEX.";
                    break;
                default:
                    $err = "Azione non riconosciuta.";
            }
        } catch (Throwable $e) {
            $err = "Errore: " . $e->getMessage();
        }
    }
}

// Stats
$stats = [];
try {
    $stats['db_exists'] = file_exists($db_file);
    $stats['db_size'] = $stats['db_exists'] ? filesize($db_file) : 0;
    $stats['wal_size'] = file_exists($db_file.'-wal') ? filesize($db_file.'-wal') : 0;
    $stats['shm_size'] = file_exists($db_file.'-shm') ? filesize($db_file.'-shm') : 0;
    $stats['wal_exists'] = file_exists($db_file.'-wal');
    $stats['shm_exists'] = file_exists($db_file.'-shm');
    // Se WAL esiste da molto e checkpoint fallisce sempre, il lock e incastrato da un processo morto
    $stats['sqlite_version'] = $pdo->query("SELECT sqlite_version()")->fetchColumn();
    $stats['page_count'] = (int)$pdo->query("PRAGMA page_count")->fetchColumn();
    $stats['page_size'] = (int)$pdo->query("PRAGMA page_size")->fetchColumn();
    $stats['freelist_count'] = (int)$pdo->query("PRAGMA freelist_count")->fetchColumn();
    $stats['journal_mode'] = $pdo->query("PRAGMA journal_mode")->fetchColumn();
    $stats['counts'] = [];
    foreach (['tecnici','clienti','asset','interventi','interventi_chat','notifiche_chat','articoli','menu_permessi'] as $tbl) {
        try { $stats['counts'][$tbl] = (int)$pdo->query("SELECT COUNT(*) FROM $tbl")->fetchColumn(); } catch(Throwable $e){ $stats['counts'][$tbl]=0; }
    }
    $stats['backup_files'] = [];
    if (is_dir($backupDir)) {
        $files = glob($backupDir.'/*.db');
        usort($files, fn($a,$b)=> filemtime($b) <=> filemtime($a));
        foreach (array_slice($files,0,10) as $f) {
            $stats['backup_files'][] = ['name'=>basename($f), 'size'=>filesize($f), 'mtime'=>filemtime($f)];
        }
    }
} catch(Throwable $e){ $err = $e->getMessage(); }

function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manutenzione DB - Softline Cloud</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{margin:0;padding:14px;background:#f4f6f9;font-family:system-ui,Arial,sans-serif}
.card{border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.06);border:1px solid #e2e8f0}
.card-header{background:linear-gradient(180deg,#0d3b66 0%, #1d4e89 100%);color:white;font-weight:700;border-radius:12px 12px 0 0 !important}
.badge-size{background:#e0f2fe;color:#0c4a6e;font-weight:700}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}
.stat-box{background:white;border:1px solid #e2e8f0;border-radius:10px;padding:12px;text-align:center}
.stat-box b{display:block;font-size:22px;color:#0c4a6e}
.btn-maint{border-radius:8px;font-weight:600;font-size:13px;padding:8px 12px}
.alert-pre{white-space:pre-wrap;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px;font-size:12px}
/* HELP MODALE */
.btn-help-q{width:26px;height:26px;border-radius:50% !important;padding:0 !important;line-height:24px;font-weight:800;font-size:15px;text-align:center}
#modalHelpManutenzione{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:flex-start;justify-content:center;overflow-y:auto;padding:20px 12px}
#modalVacuum{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:10000;align-items:center;justify-content:center;padding:20px 12px}
#modalVacuum .modal-vacuum-box{background:white;border-radius:12px;max-width:520px;width:100%;box-shadow:0 12px 40px rgba(0,0,0,.25);overflow:hidden}
#modalHelpManutenzione .modal-help-box{background:white;border-radius:12px;max-width:820px;width:100%;box-shadow:0 12px 40px rgba(0,0,0,.25);overflow:hidden}
#modalHelpManutenzione .modal-help-head{background:#0c4a6e;color:white;padding:14px 18px;display:flex;justify-content:space-between;align-items:center}
#modalHelpManutenzione .modal-help-body{padding:18px;max-height:75vh;overflow-y:auto;font-size:13.5px;line-height:1.55;color:#1e293b}
#modalHelpManutenzione .modal-help-body h5{color:#0c4a6e;margin:18px 0 8px;border-bottom:1px solid #e2e8f0;padding-bottom:5px}
#modalHelpManutenzione .modal-help-body table{width:100%;border-collapse:collapse;margin:8px 0;font-size:13px}
#modalHelpManutenzione .modal-help-body th,#modalHelpManutenzione .modal-help-body td{border:1px solid #e2e8f0;padding:7px 8px;text-align:left;vertical-align:top}
#modalHelpManutenzione .modal-help-body th{background:#f1f5f9;color:#0c4a6e}
</style>
</head>
<body>
<div class="container-fluid">
<div class="d-flex justify-content-between align-items-center mb-3">
<h4 class="m-0" style="color:#0c4a6e"><i class="bi bi-database-gear"></i> Manutenzione Database <button type="button" class="btn btn-outline-primary btn-sm btn-help-q" title="Aiuto - spiega tutte le funzioni" onclick="document.getElementById('modalHelpManutenzione').style.display='flex'">?</button></h4>
<div class="d-flex gap-2 align-items-center"><a href="gestione_db.php" class="btn btn-outline-secondary btn-sm">← Torna a Gestione DB</a><span class="badge bg-dark">Admin</span></div>
</div>

<?php if($msg): ?><div class="alert alert-success py-2 small"><?= esc($msg) ?></div><?php endif; ?>
<?php if($err): ?><div class="alert alert-danger py-2 small"><?= esc($err) ?></div><?php endif; ?>
<?php if($resultDetails): ?><div class="alert-pre mb-3"><?= esc($resultDetails) ?></div><?php endif; ?>

<div class="row g-3 mb-3">
<div class="col-lg-5">
<div class="card h-100">
<div class="card-header"><i class="bi bi-hdd"></i> Info File & SQLite</div>
<div class="card-body small">
<div class="mb-2"><b>File:</b> <?= esc($db_file) ?> <span class="badge badge-size"><?= formatBytes($stats['db_size'] ?? 0) ?></span></div>
<div class="mb-2"><b>WAL:</b> <?= formatBytes($stats['wal_size'] ?? 0) ?> | <b>SHM:</b> <?= formatBytes($stats['shm_size'] ?? 0) ?> — se WAL >50MB fai Checkpoint</div>
<div class="mb-2"><b>SQLite:</b> <?= esc($stats['sqlite_version'] ?? '-') ?> | <b>Journal:</b> <?= esc($stats['journal_mode'] ?? '-') ?> | Page <?= $stats['page_count'] ?> x <?= $stats['page_size'] ?>b</div>
<div class="mb-2"><b>Freelist (spazio libero interno):</b> <?= $stats['freelist_count'] ?? 0 ?> pagine (<?= formatBytes(($stats['freelist_count']??0)*($stats['page_size']??4096)) ?>) — se alto, serve VACUUM</div>
<hr>
<div class="stat-grid">
<?php foreach(($stats['counts'] ?? []) as $tbl=>$cnt): ?>
<div class="stat-box"><b><?= $cnt ?></b><span class="small text-muted"><?= esc($tbl) ?></span></div>
<?php endforeach; ?>
</div>
</div>
</div>
</div>

<div class="col-lg-7">
<div class="card h-100">
<div class="card-header"><i class="bi bi-tools"></i> Azioni Rapide (solo Admin)</div>
<div class="card-body">
<div class="alert alert-warning py-2 small"><i class="bi bi-exclamation-triangle"></i> <b>VACUUM</b> blocca il DB 2-5 sec su IIS. Fallo di notte o avvisa i tecnici. Fai sempre <b>Backup</b> prima.</div>

<form method="POST" class="d-inline">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<div class="d-flex flex-wrap gap-2 mb-3">
<button name="action" value="integrity_check" class="btn btn-outline-primary btn-maint"><i class="bi bi-shield-check"></i> Integrity Check</button>
<button name="action" value="quick_check" class="btn btn-outline-secondary btn-maint">Quick Check</button>
<button name="action" value="wal_checkpoint" class="btn btn-outline-info btn-maint"><i class="bi bi-arrow-repeat"></i> Checkpoint WAL</button>
<button name="action" value="analyze" class="btn btn-outline-dark btn-maint">ANALYZE</button>
<button name="action" value="reindex" class="btn btn-outline-dark btn-maint">REINDEX</button>
<button name="action" value="optimize" class="btn btn-success btn-maint"><i class="bi bi-lightning"></i> Ottimizza (checkpoint+analyze+reindex)</button>
</div>
</form>

<hr>
<h6 class="fw-bold" style="color:#0c4a6e">Backup — dove li mette e rotazione</h6>
<div class="small text-muted mb-2">Cartella: <code><?= esc($backupDir) ?></code> (sotto /test/Backup/) — formato: <code>MAN_assistenza_YYYY-MM-DD_HH-mm-ss.db</code> — tiene <b>7 più recenti</b>, cancella automaticamente i vecchi ad ogni backup.</div>
<form method="POST" class="d-flex flex-wrap gap-2 mb-3">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="action" value="vacuum_into" class="btn btn-primary btn-maint"><i class="bi bi-cloud-arrow-down"></i> Crea Backup ora (VACUUM INTO + tiene 7)</button>
<button name="action" value="cleanup_backup_vecchi" class="btn btn-outline-secondary btn-maint"><i class="bi bi-trash"></i> Pulisci vecchi backup (tieni 7)</button>
<span class="small text-muted align-self-center">Salva in /Backup/MAN_assistenza_YYYY-MM-DD_HH-mm-ss.db</span>
</form>
<?php if(!empty($stats['backup_files'])): ?>
<div class="small">
<b>Ultimi backup (max 10):</b>
<ul class="mb-0">
<?php foreach($stats['backup_files'] as $bf): ?>
<li><?= esc($bf['name']) ?> — <?= formatBytes($bf['size']) ?> — <?= date('d/m/Y H:i', $bf['mtime']) ?></li>
<?php endforeach; ?>
</ul>
<?php if(count($stats['backup_files']) > 7): ?>
<div class="alert alert-warning py-1 mt-2 small">Hai <?= count($stats['backup_files']) ?> backup, più di 7 — clicca "Pulisci vecchi backup" o fai un nuovo backup per far scattare la rotazione automatica.</div>
<?php endif; ?>
</div>
<?php else: ?>
<div class="small text-muted">Nessun backup presente in <?= esc($backupDir) ?> — clicca Crea Backup.</div>
<?php endif; ?>

<hr>
<h6 class="fw-bold text-danger">Pulizia notifiche (popup) - non tocca le chat</h6>
<form method="POST" class="d-flex flex-wrap gap-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="action" value="cleanup_notifiche_7gg" class="btn btn-warning btn-maint" onclick="return confirm('Eliminare notifiche popup >7gg? Le chat restano intatte.')"><i class="bi bi-bell-slash"></i> Pulisci notifiche >7gg</button>
<button name="action" value="cleanup_notifiche_all" class="btn btn-warning btn-maint" onclick="return confirm('Eliminare TUTTE le notifiche popup? Resetta solo i popup, le chat restano.')"><i class="bi bi-bell-slash-fill"></i> Svuota tutte le notifiche</button>
</form>

<hr>
<form method="POST" id="formVacuum">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="hidden" name="action" value="vacuum">
<button type="button" class="btn btn-danger btn-maint w-100" onclick="document.getElementById('modalVacuum').style.display='flex'"><i class="bi bi-exclamation-octagon"></i> VACUUM — Compatta file (libera spazio)</button>
</form>

</div>
</div>
</div>
</div>

<div class="card">
<div class="card-header"><i class="bi bi-journal-code"></i> Guida Manutenzione Consigliata</div>
<div class="card-body small">
<div class="row">
<div class="col-md-4"><b>Giornaliera (auto)</b><br>- notifiche_chat si pulisce aprendo chat<br>- WAL auto-checkpoint su IIS<br>- Se WAL >50MB → Checkpoint</div>
<div class="col-md-4"><b>Settimanale</b><br>- Integrity Check<br>- Optimize (checkpoint+analyze+reindex)<br>- Backup notturno con Task Scheduler:<br><code>sqlite3.exe assistenza.db ".backup Backup/MAN_assistenza_%date%.db"</code></div>
<div class="col-md-4"><b>Mensile</b><br>- Controlla dimensione: se >200MB fai VACUUM<br>- <b>NON</b> pulire chat (storico conservato)<br>- Cancella Backup vecchi >30gg</div>
</div>
</div>
</div>

</div>

<!-- MODALE CONFERMA VACUUM - sostituisce confirm() -->
<div id="modalVacuum" onclick="if(event.target===this) this.style.display='none'">
  <div class="modal-vacuum-box">
    <div style="background:#dc3545;color:white;padding:14px 18px;display:flex;justify-content:space-between;align-items:center">
      <div><b><i class="bi bi-exclamation-octagon"></i> Confermi VACUUM?</b></div>
      <button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('modalVacuum').style.display='none'">Chiudi</button>
    </div>
    <div style="padding:18px;font-size:14px;line-height:1.55;color:#1e293b">
      <p class="mb-2"><b>VACUUM blocca il DB per qualche secondo e riscrive assistenza.db.</b></p>
      <p class="mb-2">Sei sicuro? Fai backup prima!</p>
      <ul class="mb-3" style="font-size:13px;color:#475569">
        <li>Il gestionale si blocca per 2-5 secondi, avvisa gli altri tecnici</li>
        <li>Fai prima un backup con <b>Crea Backup ora (VACUUM INTO)</b> se non lo hai gia fatto</li>
        <li>Non chiudere la pagina mentre VACUUM e in corso</li>
      </ul>
      <div class="d-flex gap-2 justify-content-end">
        <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('modalVacuum').style.display='none'">Annulla</button>
        <button type="button" class="btn btn-danger" onclick="document.getElementById('modalVacuum').style.display='none';document.getElementById('formVacuum').submit();"><i class="bi bi-exclamation-octagon"></i> Si, esegui VACUUM</button>
      </div>
    </div>
  </div>
</div>

<!-- MODALE HELP -->
<div id="modalHelpManutenzione" onclick="if(event.target===this) this.style.display='none'">
  <div class="modal-help-box">
    <div class="modal-help-head">
      <div><b>Aiuto - Manutenzione Database</b><div style="font-size:12px;opacity:.85">Cosa fa ogni pulsante e cosa significano gli acronimi</div></div>
      <button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('modalHelpManutenzione').style.display='none'">Chiudi</button>
    </div>
    <div class="modal-help-body">
      <p><b>A cosa serve questa pagina.</b> Controlla la salute del file <code>assistenza.db</code> (database SQLite), crea backup sicuri, compatta il file e pulisce solo le notifiche popup. <b>Non cancella mai le chat</b> (<code>interventi_chat</code>) ne gli interventi. Solo amministratore (<code>abilitato = 1</code> in <code>tecnici</code>) puo usarla.</p>
      <h5>1. Info File &amp; SQLite</h5>
      <table>
        <tr><th>Voce</th><th>Cosa significa</th></tr>
        <tr><td><b>File / Dimensione</b></td><td>Percorso di <code>assistenza.db</code> e quanto pesa. Se &gt; 200 MB, fai VACUUM.</td></tr>
        <tr><td><b>WAL</b></td><td>Write-Ahead Log: file <code>assistenza.db-wal</code> dove SQLite scrive prima i cambiamenti, poi li riversa nel file principale. Se &gt; 50 MB, fai Checkpoint WAL.</td></tr>
        <tr><td><b>SHM</b></td><td>Shared Memory: file <code>assistenza.db-shm</code> che coordina chi legge/scrive in WAL. Si svuota con Checkpoint.</td></tr>
        <tr><td><b>SQLite / Versione</b></td><td>Motore database, file unico senza server. La versione serve per sapere se puoi usare <code>VACUUM INTO</code> (serve 3.27 o superiore).</td></tr>
        <tr><td><b>Journal</b></td><td>Modalita diario. Qui e <code>WAL</code> = letture e scritture contemporanee senza blocchi.</td></tr>
        <tr><td><b>Page / Page Size</b></td><td>Il DB e diviso in pagine (es. 4096 byte). page_count x page_size = dimensione.</td></tr>
        <tr><td><b>Freelist</b></td><td>Pagine libere dentro il file ma non usate: spazio sprecato dopo DELETE. Se &gt; 5%, fai VACUUM.</td></tr>
        <tr><td><b>Conteggi</b></td><td>Righe per tabella: tecnici, clienti, asset, interventi, interventi_chat (messaggi chat), notifiche_chat (popup da mostrare), articoli.</td></tr>
      </table>
      <h5>2. Azioni Rapide</h5>
      <table>
        <tr><th>Pulsante</th><th>Cosa fa</th><th>Quando</th></tr>
        <tr><td><b>Integrity Check</b></td><td><code>PRAGMA integrity_check</code>: controlla che il file non sia corrotto. Atteso <code>ok</code>.</td><td>Ogni settimana, dopo crash / blackout.</td></tr>
        <tr><td><b>Quick Check</b></td><td><code>PRAGMA quick_check</code>: come Integrity ma piu veloce.</td><td>Controllo rapido quotidiano.</td></tr>
        <tr><td><b>Checkpoint WAL</b></td><td><code>PRAGMA wal_checkpoint(TRUNCATE)</code>: sposta tutto da WAL a assistenza.db e azzera WAL e SHM.</td><td>Se WAL &gt; 50 MB.</td></tr>
        <tr><td><b>ANALYZE</b></td><td><code>ANALYZE</code>: aggiorna statistiche per scegliere indice piu veloce.</td><td>Dopo tanti inserimenti.</td></tr>
        <tr><td><b>REINDEX</b></td><td><code>REINDEX</code>: ricostruisce tutti gli indici (tecnico_id, intervento_id).</td><td>Se ricerche lente.</td></tr>
        <tr><td><b>Ottimizza</b></td><td>Checkpoint + ANALYZE + REINDEX in sequenza.</td><td>Ogni settimana.</td></tr>
      </table>
      <h5>3. Backup</h5>
      <p>Cartella: <code>/test/Backup/</code> - Nome: <code>MAN_assistenza_YYYY-MM-DD_HH-mm-ss.db</code></p>
      <table>
        <tr><th>Pulsante</th><th>Cosa fa</th></tr>
        <tr><td><b>Crea Backup ora (VACUUM INTO + tiene 7)</b></td><td>Copia perfetta con <code>VACUUM INTO</code> anche se altri lavorano. Tiene i 7 piu recenti, cancella i vecchi.</td></tr>
        <tr><td><b>Pulisci vecchi backup (tieni 7)</b></td><td>Cancella i piu vecchi, lascia solo i 7 piu recenti. Non crea nuovo backup.</td></tr>
      </table>
      <p><b>Prefissi backup da gestione_db.php:</b> <code>BAK_</code> = manuale utente, <code>STO_</code> = prima di storicizzazione, <code>PRE_RESTORE_</code> = prima di ripristino, <code>MAN_</code> = prima di manutenzione. <code>assistenza_</code> = backup da questa pagina.</p>
      <h5>4. Pulizia notifiche - non tocca le chat</h5>
      <table>
        <tr><th>Pulsante</th><th>Cosa cancella</th></tr>
        <tr><td><b>Pulisci notifiche &gt; 7gg</b></td><td>Solo <code>notifiche_chat</code> vecchie di 7 giorni. Messaggi in <code>interventi_chat</code> restano.</td></tr>
        <tr><td><b>Svuota tutte le notifiche</b></td><td>Tutte le <code>notifiche_chat</code>. Messaggi chat restano.</td></tr>
      </table>
      <p><b>Differenza:</b> <code>notifiche_chat</code> = coda popup usa e getta. <code>interventi_chat</code> = storico messaggi, mai cancellato qui.</p>
      <h5>5. VACUUM</h5>
      <p><code>VACUUM</code>: riscrive assistenza.db, recupera spazio Freelist. Blocca DB 2-5 sec su IIS - fallo di notte, fai backup prima.</p>
      <h5>6. Tutti gli acronimi</h5>
      <table>
        <tr><th>Acronimo</th><th>Significato</th></tr>
        <tr><td><b>DB</b></td><td>Database - archivio dati.</td></tr>
        <tr><td><b>SQLite</b></td><td>Motore database leggero, file unico .db, senza server.</td></tr>
        <tr><td><b>WAL</b></td><td>Write-Ahead Log - diario dove SQLite scrive prima.</td></tr>
        <tr><td><b>SHM</b></td><td>Shared Memory - memoria condivisa per WAL.</td></tr>
        <tr><td><b>VACUUM</b></td><td>Compatta il file DB.</td></tr>
        <tr><td><b>VACUUM INTO</b></td><td>Copia compattata in nuovo file (backup).</td></tr>
        <tr><td><b>ANALYZE</b></td><td>Aggiorna statistiche query.</td></tr>
        <tr><td><b>REINDEX</b></td><td>Ricostruisce indici.</td></tr>
        <tr><td><b>PRAGMA</b></td><td>Comando controllo/configurazione SQLite.</td></tr>
        <tr><td><b>IIS</b></td><td>Internet Information Services - server web Windows.</td></tr>
        <tr><td><b>IUSR</b></td><td>Utente IIS - deve avere scrittura su /Backup.</td></tr>
        <tr><td><b>CSRF</b></td><td>Cross-Site Request Forgery - token segreto in ogni form contro invii falsi.</td></tr>
        <tr><td><b>PDO</b></td><td>PHP Data Objects - libreria PHP per DB sicuro.</td></tr>
        <tr><td><b>Admin</b></td><td>Tecnico con abilitato = 1 in tecnici.</td></tr>
        <tr><td><b>Freelist</b></td><td>Pagine libere, spazio sprecato.</td></tr>
        <tr><td><b>Checkpoint</b></td><td>Svuota WAL nel DB e azzera WAL/SHM.</td></tr>
        <tr><td><b>Rotazione (7)</b></td><td>Tieni solo ultimi 7 backup.</td></tr>
        <tr><td><b>BAK / STO / PRE / MAN</b></td><td>Prefissi backup: manuale, storicizzazione, ripristino, manutenzione.</td></tr>
      </table>
    </div>
  </div>
</div>
</body>
</html>

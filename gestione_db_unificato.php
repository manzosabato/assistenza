<?php
declare(strict_types=1);
session_start();

// Config
$db_originale = 'assistenza.db';
$backup_dir = __DIR__ . '/Backup';
$storico_path = __DIR__ . '/storico.db';
$db_file_attivo = (isset($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) ? $_SESSION['db_in_uso'] : __DIR__ . '/' . $db_originale;
if (!is_dir($backup_dir)) @mkdir($backup_dir, 0755, true);

require 'db.php'; // $pdo già su assistenza.db originale, lo riapriremo su $db_file_attivo dopo

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php'); exit;
}
$tecnicoIdLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$sessionIsAdmin = (int)($_SESSION['is_admin'] ?? 0) === 1;

$isAdmin = false;
try {
    if ($sessionIsAdmin) $isAdmin = true;
    else if ($tecnicoIdLoggato > 0) {
        $stmt = $pdo->prepare("SELECT abilitato, nome FROM tecnici WHERE id = :id");
        $stmt->execute([':id'=>$tecnicoIdLoggato]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($r && (int)($r['abilitato']===1 || stripos($r['nome'],'admin')!==false)) { $isAdmin=true; $_SESSION['is_admin']=1; }
    }
    if (!$isAdmin) {
        $countAdmin = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato=1")->fetchColumn();
        if ($countAdmin===0) $isAdmin=true;
    }
} catch(Throwable $e){ error_log("unificato admin: ".$e->getMessage()); }

if (!$isAdmin) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial;padding:30px;text-align:center}</style></head><body><h2>🔒 Accesso negato — Solo admin</h2><a href="dashboard.php">Dashboard</a></body></html>';
    exit;
}

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];

$messaggio = '';
$messaggio_tipo = ''; // success / error / info
$resultDetails = '';

function formatBytes(int $b): string {
    if ($b<1024) return $b.' B';
    if ($b<1024*1024) return round($b/1024,1).' KB';
    if ($b<1024*1024*1024) return round($b/1024/1024,2).' MB';
    return round($b/1024/1024/1024,2).' GB';
}
function rotateBackups(string $dir, int $keep=7): int {
    $files = glob($dir . '/*.db');
    if (!$files) return 0;
    usort($files, fn($a,$b)=> filemtime($b) <=> filemtime($a));
    $toDel = array_slice($files, $keep);
    $c=0;
    foreach($toDel as $f){ if(@unlink($f)) $c++; }
    return $c;
}
function backupConsistente(PDO $pdo, string $origFile, string $destFile): bool {
    $ver = $pdo->query("SELECT sqlite_version()")->fetchColumn();
    if (version_compare($ver,'3.27.0','>=')) {
        try { $pdo->exec("VACUUM INTO '".str_replace("'","''",$destFile)."'"); return true; } catch(Throwable $e){ error_log("VACUUM INTO fail: ".$e->getMessage()); }
    }
    try { $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(); } catch(Throwable $e){}
    return copy($origFile, $destFile);
}

// Riapri PDO sul file attivo (per consultazione)
try {
    $pdo = new PDO("sqlite:" . $db_file_attivo);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL;');
    $pdo->exec('PRAGMA busy_timeout=5000;');
    $pdo->exec('PRAGMA foreign_keys=ON;');
    $lista_ids = $pdo->query("SELECT id FROM interventi ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
} catch(Throwable $e){ die("Errore DB attivo: ".$e->getMessage()); }

$mappa_stati = [0=>'Aperto',1=>'Risolto',2=>'Sospeso',3=>'Annullato',4=>'Rimandato'];

// --- AZIONI ---
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        $messaggio="Token CSRF non valido."; $messaggio_tipo='error';
    } else {
        try {
            // Switch DB
            if (isset($_POST['ripristina_originale'])) {
                unset($_SESSION['db_in_uso']); $db_file_attivo = __DIR__ . '/' . $db_originale;
                $pdo = new PDO("sqlite:" . $db_file_attivo); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $messaggio="Tornato al database principale: $db_originale"; $messaggio_tipo='success';
            }
            elseif (isset($_POST['ripristina_backup'])) {
                if (isset($_SESSION['db_in_uso'])) throw new Exception("Impossibile ripristinare in modalità consultazione. Torna al DB principale.");
                $pwd = $_POST['password_ripristino'] ?? '';
                if ($pwd !== 'harleydavidson') throw new Exception("Password ripristino errata.");
                $file = basename($_POST['file_selezionato'] ?? '');
                $path = $backup_dir . '/' . $file;
                if (!file_exists($path)) throw new Exception("Backup non trovato.");
                // backup sicurezza PRE_RESTORE
                $pre = $backup_dir . '/PRE_RESTORE_' . date('d-m-Y_H-i-s') . '.db';
                backupConsistente($pdo, __DIR__ . '/' . $db_originale, $pre);
                $pdo=null;
                if (copy($path, __DIR__ . '/' . $db_originale)) {
                    $messaggio="Backup <b>$file</b> ripristinato. Creato sicurezza <code>".basename($pre)."</code>."; $messaggio_tipo='success';
                } else throw new Exception("Copy fallita — permessi IIS?");
                $pdo = new PDO("sqlite:" . __DIR__ . '/' . $db_originale); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }
            elseif (isset($_POST['consulta_backup']) && !empty($_POST['file_selezionato'])) {
                $file = basename($_POST['file_selezionato']); $path = $backup_dir . '/' . $file;
                if (file_exists($path)) { $_SESSION['db_in_uso']=$path; $messaggio="Modalità consultazione: $file"; $messaggio_tipo='info'; }
            }
            elseif (isset($_POST['elimina_backup']) && !empty($_POST['file_selezionato'])) {
                $file = basename($_POST['file_selezionato']); $path = $backup_dir . '/' . $file;
                if (isset($_SESSION['db_in_uso']) && basename($_SESSION['db_in_uso'])===$file) unset($_SESSION['db_in_uso']);
                if (file_exists($path)) { unlink($path); $messaggio="Backup $file eliminato."; $messaggio_tipo='success'; }
            }
            elseif (isset($_POST['crea_backup'])) {
                $date = date('Y-m-d_H-i-s');
                $dest = $backup_dir . '/BAK_assistenza_' . $date . '.db';
                if (backupConsistente($pdo, __DIR__ . '/' . $db_originale, $dest)) {
                    $del = rotateBackups($backup_dir, 7);
                    $messaggio="Backup BAK creato: ".basename($dest)." — Rotazione: $del vecchi eliminati (tenuti 7)."; $messaggio_tipo='success';
                } else { $messaggio="Backup fallito."; $messaggio_tipo='error'; }
            }
            elseif (isset($_POST['consulta_storico'])) {
                if (file_exists($storico_path)) { $_SESSION['db_in_uso']=$storico_path; $messaggio="Consultazione storico.db"; $messaggio_tipo='info'; }
            }
            elseif (isset($_POST['elimina_interventi'])) {
                $tipo = $_POST['tipo_azione'] ?? 'id';
                $id = ($tipo==='id' && !empty($_POST['id_intervento'])) ? (int)$_POST['id_intervento'] : null;
                $stato = ($tipo==='stato') ? (int)$_POST['stato_intervento'] : null;
                $d1=null;$d2=null;
                if ($tipo==='date') {
                    $dt1=DateTime::createFromFormat('d/m/Y', trim($_POST['data_inizio']??''));
                    $dt2=DateTime::createFromFormat('d/m/Y', trim($_POST['data_fine']??''));
                    if (!$dt1||!$dt2) throw new Exception("Data non valida d/m/Y");
                    $d1=$dt1->format('Y-m-d'); $d2=$dt2->format('Y-m-d');
                }
                if ($tipo==='id') $pdo->prepare("DELETE FROM interventi WHERE id=:id")->execute([':id'=>$id]);
                elseif ($tipo==='stato') $pdo->prepare("DELETE FROM interventi WHERE risolto=:s")->execute([':s'=>$stato]);
                elseif ($tipo==='date') $pdo->prepare("DELETE FROM interventi WHERE DATE(data_intervento) BETWEEN :d1 AND :d2")->execute([':d1'=>$d1,':d2'=>$d2]);
                $messaggio="Interventi eliminati per $tipo."; $messaggio_tipo='success';
            }
            elseif (isset($_POST['storicizza_interventi'])) {
                if (isset($_SESSION['db_in_uso'])) throw new Exception("Non in modalità consultazione.");
                $raw = trim($_POST['data_storicizzazione']??''); $dt=DateTime::createFromFormat('d/m/Y',$raw);
                if (!$dt) throw new Exception("Data storicizzazione non valida d/m/Y");
                $lim = $dt->format('Y-m-d');
                $bfile = $backup_dir . '/STO_assistenza_' . date('d-m-Y_H-i-s') . '.db';
                backupConsistente($pdo, __DIR__ . '/' . $db_originale, $bfile);
                $newStorico = !file_exists($storico_path);
                if ($newStorico) copy($db_file_attivo, $storico_path);
                $pdoStor = new PDO("sqlite:" . $storico_path); $pdoStor->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                if ($newStorico) {
                    $pdoStor->prepare("DELETE FROM interventi WHERE DATE(data_intervento) > :d")->execute([':d'=>$lim]);
                } else {
                    $rows = $pdo->prepare("SELECT * FROM interventi WHERE DATE(data_intervento) <= :d"); $rows->execute([':d'=>$lim]); $rows=$rows->fetchAll(PDO::FETCH_ASSOC);
                    if ($rows) {
                        $cols = $pdo->query("PRAGMA table_info(interventi)")->fetchAll(PDO::FETCH_ASSOC);
                        $colNames = array_filter(array_column($cols,'name'), fn($n)=> $n!=='id');
                        $ph = implode(',', array_fill(0,count($colNames),'?')); $cn = implode(',', $colNames);
                        $pdoStor->beginTransaction(); $stmt=$pdoStor->prepare("INSERT INTO interventi ($cn) VALUES ($ph)");
                        foreach($rows as $r){ $vals=[]; foreach($colNames as $c) $vals[]=$r[$c]??null; $stmt->execute($vals); } $pdoStor->commit();
                    }
                }
                $pdo->prepare("DELETE FROM interventi WHERE DATE(data_intervento) <= :d")->execute([':d'=>$lim]);
                $messaggio="Storicizzazione fino a $lim eseguita. Backup STO creato."; $messaggio_tipo='success';
            }
            elseif (isset($_POST['esegui_manutenzione'])) {
                if (isset($_SESSION['db_in_uso'])) throw new Exception("Non in consultazione.");
                $pwd = $_POST['password_manutenzione'] ?? '';
                if ($pwd!=='streetglide') throw new Exception("Password manutenzione errata.");
                $bfile = $backup_dir . '/MAN_assistenza_' . date('d-m-Y_H-i-s') . '.db';
                backupConsistente($pdo, __DIR__ . '/' . $db_originale, $bfile);
                $pdo->exec("ANALYZE;"); $pdo->exec("VACUUM;"); $pdo->exec("PRAGMA optimize;");
                $messaggio="Manutenzione OK — backup MAN creato."; $messaggio_tipo='success';
            }
            // Azioni nuova manutenzione_db
            else {
                $action = trim($_POST['action'] ?? '');
                switch($action){
                    case 'integrity_check':
                        $res = $pdo->query("PRAGMA integrity_check")->fetchAll(PDO::FETCH_COLUMN);
                        $resultDetails = implode("\n",$res);
                        $messaggio = (trim($resultDetails)==='ok') ? "✅ Integrity OK" : "⚠️ ".$resultDetails; $messaggio_tipo='success';
                        break;
                    case 'quick_check':
                        $res = $pdo->query("PRAGMA quick_check")->fetchAll(PDO::FETCH_COLUMN);
                        $resultDetails = implode("\n",$res);
                        $messaggio = (trim($resultDetails)==='ok') ? "✅ Quick Check OK" : $resultDetails; $messaggio_tipo='success';
                        break;
                    case 'wal_checkpoint':
                        $res = $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(PDO::FETCH_ASSOC);
                        $resultDetails = json_encode($res, JSON_PRETTY_PRINT);
                        $messaggio="✅ Checkpoint WAL TRUNCATE"; $messaggio_tipo='success'; break;
                    case 'analyze': $pdo->exec("ANALYZE"); $messaggio="✅ ANALYZE"; $messaggio_tipo='success'; break;
                    case 'reindex': $pdo->exec("REINDEX"); $messaggio="✅ REINDEX"; $messaggio_tipo='success'; break;
                    case 'vacuum': $pdo->exec("VACUUM"); $messaggio="✅ VACUUM compattato"; $messaggio_tipo='success'; break;
                    case 'vacuum_into':
                        $dest = $backup_dir . '/assistenza_' . date('Y-m-d_H-i-s') . '.db';
                        if (backupConsistente($pdo, __DIR__ . '/' . $db_originale, $dest)) {
                            $del=rotateBackups($backup_dir,7);
                            $messaggio="✅ Backup ".basename($dest)." — Rotazione $del eliminati (tenuti 7)"; $messaggio_tipo='success';
                        } else { $messaggio="Backup fallito"; $messaggio_tipo='error'; }
                        break;
                    case 'cleanup_backup_vecchi':
                        $del=rotateBackups($backup_dir,7); $messaggio="Pulizia backup: $del vecchi eliminati, tenuti 7."; $messaggio_tipo='success'; break;
                    case 'cleanup_notifiche_7gg':
                        $pdo->prepare("DELETE FROM notifiche_chat WHERE created_at < datetime('now','-7 days')")->execute();
                        $messaggio="Notifiche >7gg pulite (chat intatte)"; $messaggio_tipo='success'; break;
                    case 'cleanup_notifiche_all':
                        $pdo->exec("DELETE FROM notifiche_chat"); $messaggio="Tutte le notifiche popup eliminate (chat intatte)"; $messaggio_tipo='success'; break;
                    case 'optimize':
                        $pdo->query("PRAGMA wal_checkpoint(TRUNCATE)")->fetch(); $pdo->exec("ANALYZE"); $pdo->exec("REINDEX");
                        $messaggio="Ottimizzato: checkpoint+analyze+reindex"; $messaggio_tipo='success'; break;
                }
            }
            // refresh stats after action
            $db_file_attivo = (isset($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) ? $_SESSION['db_in_uso'] : __DIR__ . '/' . $db_originale;
            $pdo = new PDO("sqlite:" . $db_file_attivo); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA journal_mode=WAL;'); $pdo->exec('PRAGMA busy_timeout=5000;');
            $lista_ids = $pdo->query("SELECT id FROM interventi ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        } catch(Throwable $e){ $messaggio="Errore: ".$e->getMessage(); $messaggio_tipo='error'; }
    }
}

// stats
$stats=[];
try{
    $stats['db_size']=file_exists($db_file_attivo)?filesize($db_file_attivo):0;
    $stats['wal']=file_exists($db_file_attivo.'-wal')?filesize($db_file_attivo.'-wal'):0;
    $stats['shm']=file_exists($db_file_attivo.'-shm')?filesize($db_file_attivo.'-shm'):0;
    $stats['ver']=$pdo->query("SELECT sqlite_version()")->fetchColumn();
    $stats['page_count']=(int)$pdo->query("PRAGMA page_count")->fetchColumn();
    $stats['page_size']=(int)$pdo->query("PRAGMA page_size")->fetchColumn();
    $stats['freelist']=(int)$pdo->query("PRAGMA freelist_count")->fetchColumn();
    $stats['jm']=$pdo->query("PRAGMA journal_mode")->fetchColumn();
    $stats['counts']=[];
    foreach(['tecnici','clienti','asset','interventi','interventi_chat','notifiche_chat','articoli'] as $t){ try{ $stats['counts'][$t]=(int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn(); }catch(Throwable $e){ $stats['counts'][$t]=0; } }
    $backups=[]; $files=glob($backup_dir.'/*.db'); if($files){ rsort($files); foreach(array_slice($files,0,20) as $f){ $backups[]=['name'=>basename($f),'size'=>filesize($f),'mtime'=>filemtime($f),'full'=>$f]; } }
    $stats['backups']=$backups;
}catch(Throwable $e){}

function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<title>Gestione DB Unificato - Softline</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{font-family:system-ui,Arial;background:#f4f6f9;padding:12px}
.card{border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.06);border:1px solid #e2e8f0;margin-bottom:14px}
.card-header{background:linear-gradient(180deg,#0d3b66 0%, #1d4e89 100%);color:white;font-weight:700;border-radius:12px 12px 0 0 !important}
.nav-tabs .nav-link{font-weight:600;font-size:13px}
.nav-tabs .nav-link.active{background:#0d3b66;color:white}
.badge-size{background:#e0f2fe;color:#0c4a6e}
.btn-sm{border-radius:7px;font-weight:600}
.alert-pre{white-space:pre-wrap;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px;font-size:12px}
.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px}
.stat-box{background:white;border:1px solid #e2e8f0;border-radius:8px;padding:10px;text-align:center}
.stat-box b{display:block;font-size:18px;color:#0c4a6e}
</style>
</head>
<body>
<div class="container-fluid">
<div class="d-flex justify-content-between align-items-center mb-2">
<h5 class="m-0" style="color:#0c4a6e"><i class="bi bi-database-gear"></i> Gestione DB Unificato — Softline Cloud</h5>
<div>
<span class="badge bg-dark me-1"><?= esc(basename($db_file_attivo)) ?></span>
<?php if(isset($_SESSION['db_in_uso'])): ?><span class="badge bg-warning text-dark">CONSULTAZIONE</span><?php else: ?><span class="badge bg-success">PRINCIPALE</span><?php endif; ?>
</div>
</div>

<?php if($messaggio): ?><div class="alert alert-<?= $messaggio_tipo==='error'?'danger':($messaggio_tipo==='info'?'info':'success') ?> py-2 small"><?= $messaggio ?></div><?php endif; ?>
<?php if($resultDetails): ?><div class="alert-pre mb-2"><?= esc($resultDetails) ?></div><?php endif; ?>

<div class="stat-grid mb-3">
<div class="stat-box"><b><?= formatBytes($stats['db_size']??0) ?></b><small class="text-muted d-block">DB attivo</small><small><?= esc($stats['ver']??'') ?> | <?= esc($stats['jm']??'') ?></small></div>
<div class="stat-box"><b><?= formatBytes($stats['wal']??0) ?></b><small class="text-muted d-block">WAL — se >50MB fai checkpoint</small></div>
<div class="stat-box"><b><?= $stats['freelist']??0 ?></b><small class="text-muted d-block">pagine libere — se >5% fai VACUUM</small></div>
<?php foreach(($stats['counts']??[]) as $k=>$v): ?><div class="stat-box"><b><?= $v ?></b><small class="text-muted d-block"><?= esc($k) ?></small></div><?php endforeach; ?>
</div>

<ul class="nav nav-tabs mb-3" role="tablist">
<li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-backup">Backup / Ripristino</button></li>
<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-manut">Manutenzione Motore</button></li>
<li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-storico">Storico & Interventi</button></li>
</ul>

<div class="tab-content">

<!-- TAB BACKUP -->
<div class="tab-pane fade show active" id="tab-backup">
<div class="row g-3">
<div class="col-lg-5">
<div class="card">
<div class="card-header"><i class="bi bi-cloud-arrow-down"></i> Crea / Consulta Backup</div>
<div class="card-body small">
<form method="POST" class="mb-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="crea_backup" class="btn btn-primary btn-sm w-100 mb-2"><i class="bi bi-plus-circle"></i> Crea BAK (copy) + rotazione 7</button>
</form>
<form method="POST" class="d-flex gap-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="hidden" name="action" value="vacuum_into">
<button class="btn btn-success btn-sm flex-fill"><i class="bi bi-shield-check"></i> Backup sicuro VACUUM INTO (tiene 7)</button>
</form>
<hr>
<form method="POST" class="small">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<label class="fw-bold">Seleziona backup:</label>
<select name="file_selezionato" class="form-select form-select-sm my-1" required>
<?php foreach(($stats['backups']??[]) as $b): ?><option value="<?= esc($b['name']) ?>"><?= esc($b['name']) ?> — <?= formatBytes($b['size']) ?> — <?= date('d/m/Y H:i', $b['mtime']) ?></option><?php endforeach; ?>
</select>
<div class="d-flex flex-wrap gap-1">
<button name="consulta_backup" class="btn btn-warning btn-sm"><i class="bi bi-eye"></i> Consulta</button>
<button name="ripristina_originale" class="btn btn-secondary btn-sm"><i class="bi bi-house"></i> Torna a principale</button>
<button name="elimina_backup" class="btn btn-outline-danger btn-sm" onclick="return confirm('Eliminare backup?')"><i class="bi bi-trash"></i> Elimina</button>
</div>
<div class="mt-2">
<label class="small">Password ripristino:</label>
<div class="input-group input-group-sm">
<input type="password" name="password_ripristino" class="form-control" placeholder="harleydavidson">
<button name="ripristina_backup" class="btn btn-danger btn-sm" onclick="return confirm('Ripristinare? Verrà creato PRE_RESTORE_ backup.')"><i class="bi bi-arrow-counterclockwise"></i> Ripristina su principale</button>
</div>
</div>
</form>
</div>
</div>
</div>
<div class="col-lg-7">
<div class="card">
<div class="card-header"><i class="bi bi-folder2-open"></i> Lista Backup — tiene 7, cancella vecchi</div>
<div class="card-body small" style="max-height:420px;overflow:auto">
<?php if(!empty($stats['backups'])): ?>
<table class="table table-sm small">
<tr><th>Nome</th><th>Size</th><th>Data</th></tr>
<?php foreach($stats['backups'] as $i=>$b): ?>
<tr class="<?= $i>=7?'table-warning':'' ?>"><td><?= esc($b['name']) ?><?= $i>=7?' <span class="badge bg-warning text-dark">da eliminare</span>':'' ?></td><td><?= formatBytes($b['size']) ?></td><td><?= date('d/m/Y H:i:s', $b['mtime']) ?></td></tr>
<?php endforeach; ?>
</table>
<form method="POST">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="hidden" name="action" value="cleanup_backup_vecchi">
<button class="btn btn-outline-secondary btn-sm"><i class="bi bi-trash3"></i> Pulisci vecchi (tieni 7 più recenti)</button>
</form>
<?php else: ?><div class="text-muted">Nessun backup in <?= esc($backup_dir) ?></div><?php endif; ?>
<div class="mt-2 text-muted">Cartella: <code><?= esc($backup_dir) ?></code> — rotazione automatica ad ogni backup.</div>
</div>
</div>
</div>
</div>
</div>

<!-- TAB MANUTENZIONE -->
<div class="tab-pane fade" id="tab-manut">
<div class="card">
<div class="card-header"><i class="bi bi-tools"></i> Manutenzione Motore SQLite (non tocca interventi)</div>
<div class="card-body small">
<form method="POST" class="d-flex flex-wrap gap-2 mb-3">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="action" value="integrity_check" class="btn btn-outline-primary btn-sm"><i class="bi bi-shield-check"></i> Integrity Check</button>
<button name="action" value="quick_check" class="btn btn-outline-secondary btn-sm">Quick Check</button>
<button name="action" value="wal_checkpoint" class="btn btn-outline-info btn-sm"><i class="bi bi-arrow-repeat"></i> Checkpoint WAL</button>
<button name="action" value="analyze" class="btn btn-outline-dark btn-sm">ANALYZE</button>
<button name="action" value="reindex" class="btn btn-outline-dark btn-sm">REINDEX</button>
<button name="action" value="optimize" class="btn btn-success btn-sm"><i class="bi bi-lightning"></i> Ottimizza</button>
</form>
<hr>
<div class="row g-2">
<div class="col-md-6">
<h6 class="fw-bold">Backup sicuro</h6>
<form method="POST" class="d-flex gap-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="hidden" name="action" value="vacuum_into">
<button class="btn btn-primary btn-sm flex-fill">VACUUM INTO (consistente)</button>
</form>
</div>
<div class="col-md-6">
<h6 class="fw-bold text-danger">Pulizia notifiche popup (chat intatte)</h6>
<form method="POST" class="d-flex gap-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="action" value="cleanup_notifiche_7gg" class="btn btn-warning btn-sm" onclick="return confirm('Pulire notifiche >7gg?')">>7gg</button>
<button name="action" value="cleanup_notifiche_all" class="btn btn-warning btn-sm" onclick="return confirm('Svuotare tutte le notifiche?')">Tutte</button>
</form>
</div>
</div>
<hr>
<form method="POST">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="hidden" name="action" value="vacuum">
<button class="btn btn-danger btn-sm w-100" onclick="return confirm('VACUUM blocca DB 2-5 sec. Backup prima!')"><i class="bi bi-exclamation-octagon"></i> VACUUM — Compatta file</button>
</form>
<hr>
<h6>Manutenzione vecchia (con password streetglide + backup MAN_)</h6>
<form method="POST" class="d-flex gap-2">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<input type="password" name="password_manutenzione" placeholder="streetglide" class="form-control form-control-sm" style="max-width:150px">
<button name="esegui_manutenzione" class="btn btn-success btn-sm">ANALYZE+VACUUM+optimize (old)</button>
</form>
</div>
</div>
</div>

<!-- TAB STORICO -->
<div class="tab-pane fade" id="tab-storico">
<div class="row g-3">
<div class="col-md-6">
<div class="card">
<div class="card-header bg-danger"><i class="bi bi-trash"></i> Elimina Interventi</div>
<div class="card-body small">
<form method="POST">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<div class="mb-2">
<label>Tipo:</label>
<select name="tipo_azione" class="form-select form-select-sm" onchange="document.getElementById('box-id').style.display=this.value==='id'?'block':'none';document.getElementById('box-stato').style.display=this.value==='stato'?'block':'none';document.getElementById('box-date').style.display=this.value==='date'?'block':'none';">
<option value="id">Per ID</option><option value="stato">Per Stato</option><option value="date">Per Range Date</option>
</select>
</div>
<div id="box-id"><label>ID:</label><input list="lista_ids" name="id_intervento" class="form-control form-control-sm"><datalist id="lista_ids"><?php foreach($lista_ids as $id): ?><option value="<?= $id ?>"><?php endforeach; ?></datalist></div>
<div id="box-stato" style="display:none"><label>Stato:</label><select name="stato_intervento" class="form-select form-select-sm"><?php foreach($mappa_stati as $k=>$v): ?><option value="<?= $k ?>"><?= esc($v) ?></option><?php endforeach; ?></select></div>
<div id="box-date" style="display:none"><div class="row g-1"><div class="col"><input type="text" name="data_inizio" placeholder="gg/mm/aaaa" class="form-control form-control-sm"></div><div class="col"><input type="text" name="data_fine" placeholder="gg/mm/aaaa" class="form-control form-control-sm"></div></div></div>
<button name="elimina_interventi" class="btn btn-danger btn-sm mt-2 w-100" onclick="return confirm('Eliminare interventi? Irreversibile!')">Elimina</button>
</form>
</div>
</div>
</div>
<div class="col-md-6">
<div class="card">
<div class="card-header" style="background:#6f42c1"><i class="bi bi-archive"></i> Storicizza Interventi in storico.db</div>
<div class="card-body small">
<form method="POST">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<label>Data limite (gg/mm/aaaa) — sposta <= data in storico.db:</label>
<input type="text" name="data_storicizzazione" placeholder="31/12/2023" class="form-control form-control-sm my-1" required>
<button name="storicizza_interventi" class="btn btn-sm btn-purple w-100" style="background:#6f42c1;color:white" onclick="return confirm('Storicizzare? Crea backup STO_ e sposta in storico.db')">Storicizza</button>
</form>
<div class="mt-2">
<form method="POST" class="d-flex gap-1">
<input type="hidden" name="csrf_token" value="<?= esc($csrfToken) ?>">
<button name="consulta_storico" class="btn btn-warning btn-sm flex-fill">Consulta storico.db</button>
</form>
</div>
</div>
</div>
</div>
</div>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function(){
 var dbCorrente = "<?= esc(basename($db_file_attivo)) ?>";
 if(window.parent && typeof window.parent.aggiornaStatoMenu==='function'){ window.parent.aggiornaStatoMenu(dbCorrente); }
})();
</script>
</body>
</html>

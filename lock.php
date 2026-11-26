<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';

function get_pdo_backup_sicuro($pdo_base, $param_db) {
    if (empty($param_db)) return $pdo_base;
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
    } catch (Exception $e) { return $pdo_base; }
}
$db_param = $_GET['db'] ?? $_POST['db'] ?? null;
if ($db_param) { $pdo = get_pdo_backup_sicuro($pdo, $db_param); }
elseif (!empty($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) {
    $pdo = get_pdo_backup_sicuro($pdo, str_replace(__DIR__ . '/', '', $_SESSION['db_in_uso']));
}
$pdo->exec("PRAGMA foreign_keys = ON;");

function ensure_locks_table($pdo){
    $pdo->exec("CREATE TABLE IF NOT EXISTS interventi_locks (
        intervento_id INTEGER PRIMARY KEY,
        session_id TEXT NOT NULL,
        lock_token TEXT,
        locked_at INTEGER NOT NULL,
        locked_until INTEGER NOT NULL
    )");
    try {
        $cols = $pdo->query("PRAGMA table_info(interventi_locks)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($cols,'name');
        if(!in_array('lock_token',$names)){
            $pdo->exec("ALTER TABLE interventi_locks ADD COLUMN lock_token TEXT");
        }
    } catch(Exception $e){}
    try { $pdo->exec("DELETE FROM interventi_locks WHERE locked_until < ".(time()-3600)); } catch(Exception $e){}
}
ensure_locks_table($pdo);

$action = $_GET['action'] ?? $_POST['action'] ?? 'check';
$id = intval($_GET['id'] ?? $_POST['id'] ?? 0);
$sessionId = session_id() ?: 'sess_'.bin2hex(random_bytes(4));
$tabToken = $_GET['token'] ?? $_POST['token'] ?? $_POST['lock_token'] ?? '';
$now = time();
$TIMEOUT = 300;

header('Content-Type: application/json');

if ($id <= 0 && $action !== 'cleanup') {
    echo json_encode(['ok'=>false,'msg'=>'ID mancante']);
    exit;
}

try {
    if ($action === 'acquire') {
        $stmt = $pdo->prepare("SELECT * FROM interventi_locks WHERE intervento_id = ?");
        $stmt->execute([$id]);
        $lock = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($lock && intval($lock['locked_until']) > $now) {
            $sameSession = ($lock['session_id'] === $sessionId);
            $sameToken = ($tabToken !== '' && ($lock['lock_token'] ?? '') === $tabToken);
            if ($sameSession && $sameToken) {
            } elseif ($sameSession && ($lock['lock_token'] ?? '') === '' && $tabToken === '') {
            } else {
                $elapsed = $now - intval($lock['locked_at']);
                $mins = max(1, ceil(($lock['locked_until'] - $now)/60));
                echo json_encode([
                    'ok'=>false,
                    'msg'=>"⛔ Intervento #$id già in modifica (da ".gmdate('H:i:s',$elapsed)." - scade tra {$mins} min)",
                    'locked'=>true
                ]);
                exit;
            }
        }
        $pdo->prepare("INSERT OR REPLACE INTO interventi_locks (intervento_id, session_id, lock_token, locked_at, locked_until) VALUES (?,?,?,?,?)")
            ->execute([$id, $sessionId, $tabToken, $now, $now+$TIMEOUT]);
        echo json_encode(['ok'=>true,'msg'=>"Lock ok #$id"]);
        exit;
    }
    if ($action === 'release') {
        if ($tabToken !== '') {
            $pdo->prepare("DELETE FROM interventi_locks WHERE intervento_id = ? AND (lock_token = ? OR session_id = ?)")
                ->execute([$id, $tabToken, $sessionId]);
        } else {
            $pdo->prepare("DELETE FROM interventi_locks WHERE intervento_id = ? AND session_id = ?")
                ->execute([$id, $sessionId]);
        }
        $pdo->prepare("DELETE FROM interventi_locks WHERE intervento_id = ? AND locked_until < ?")
            ->execute([$id, $now]);
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($action === 'heartbeat') {
        $stmt = $pdo->prepare("SELECT * FROM interventi_locks WHERE intervento_id = ?");
        $stmt->execute([$id]);
        $lock = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$lock) { echo json_encode(['ok'=>false,'need_reacquire'=>true]); exit; }
        $same = ($lock['session_id'] === $sessionId && ($lock['lock_token'] ?? '') === $tabToken);
        if (!$same && intval($lock['locked_until']) > $now) {
            if (!($lock['session_id'] === $sessionId && ($lock['lock_token'] ?? '') === '')) {
                echo json_encode(['ok'=>false,'msg'=>'Perso lock']); exit;
            }
        }
        $pdo->prepare("UPDATE interventi_locks SET locked_until = ? WHERE intervento_id = ?")
            ->execute([$now+$TIMEOUT, $id]);
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($action === 'check') {
        $stmt = $pdo->prepare("SELECT * FROM interventi_locks WHERE intervento_id = ? AND locked_until > ?");
        $stmt->execute([$id, $now]);
        $lock = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($lock) {
            $same = ($lock['session_id'] === $sessionId && ($lock['lock_token'] ?? '') === $tabToken);
            if (!$same) {
                echo json_encode(['ok'=>false,'locked'=>true,'msg'=>"Bloccato"]); exit;
            }
        }
        echo json_encode(['ok'=>true,'locked'=>false]);
        exit;
    }
} catch(Exception $e){
    echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]);
}

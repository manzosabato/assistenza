<?php
/**
 * lock_intervento.php - Sistema di lock mutuamente esclusivo per interventi
 * SENIOR 2026 - Semplice, efficace, SQLite/MySQL compatibile
 * 
 * Funzioni:
 * - lock_ensure_table($pdo)
 * - lock_acquire($pdo,$id,$token,$pagina)
 * - lock_release($pdo,$id,$token)
 * - lock_heartbeat($pdo,$id,$token)
 * - lock_get($pdo,$id)
 * - lock_verifica_per_scrittura($pdo,$id,$token)
 * - lock_cleanup_expired($pdo)
 * 
 * API endpoint (chiamato come file standalone):
 *  ?lock_action=acquire|release|heartbeat|check&id_intervento=123&lock_token=xxx&pagina=calendario|dashboard
 * Ritorna JSON
 */

if (session_status() === PHP_SESSION_NONE) { session_start(); }

function lock_ensure_table($pdo) {
    try {
        // SQLite e MySQL compatibile
        $pdo->exec("CREATE TABLE IF NOT EXISTS interventi_locks (
            id_intervento INTEGER PRIMARY KEY,
            lock_token TEXT NOT NULL,
            session_id TEXT NOT NULL,
            pagina TEXT NOT NULL,
            ip TEXT,
            user_agent TEXT,
            locked_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            heartbeat_at TEXT NOT NULL
        )");
        // Indice per cleanup - ignora errori se già esiste
        try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_locks_expires ON interventi_locks(expires_at)"); } catch(Exception $e) {}
        try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_locks_session ON interventi_locks(session_id)"); } catch(Exception $e) {}
    } catch(Exception $e) {
        error_log("lock_ensure_table: ".$e->getMessage());
    }
}

function lock_now_str() {
    return date('Y-m-d H:i:s');
}
function lock_expires_str($ttl = 300) {
    return date('Y-m-d H:i:s', time() + $ttl);
}

function lock_cleanup_expired($pdo) {
    try {
        // SQLite: datetime('now','localtime') ma usiamo confronto stringa PHP per compatibilità
        $pdo->exec("DELETE FROM interventi_locks WHERE expires_at < '".date('Y-m-d H:i:s')."'");
    } catch(Exception $e) {
        // silent
    }
}

function lock_get($pdo, $id_intervento) {
    lock_cleanup_expired($pdo);
    try {
        $stmt = $pdo->prepare("SELECT * FROM interventi_locks WHERE id_intervento = ?");
        $stmt->execute([intval($id_intervento)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            // Controllo scadenza residuo
            if (strtotime($row['expires_at']) < time()) {
                try { $pdo->prepare("DELETE FROM interventi_locks WHERE id_intervento = ?")->execute([$id_intervento]); } catch(Exception $e) {}
                return null;
            }
        }
        return $row ?: null;
    } catch(Exception $e) {
        return null;
    }
}

function lock_acquire($pdo, $id_intervento, $token, $pagina = 'unknown', $ttl = 300) {
    $id_intervento = intval($id_intervento);
    if ($id_intervento <= 0) return ['ok'=>false,'msg'=>'ID non valido'];
    if (empty($token)) return ['ok'=>false,'msg'=>'Token mancante'];
    
    lock_cleanup_expired($pdo);
    $now = lock_now_str();
    $expires = lock_expires_str($ttl);
    $session_id = session_id();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200);
    $pagina = substr($pagina, 0, 50);

    $existing = lock_get($pdo, $id_intervento);
    
    if ($existing) {
        if ($existing['lock_token'] === $token) {
            // Stesso tab: refresh scadenza
            try {
                $stmt = $pdo->prepare("UPDATE interventi_locks SET expires_at = ?, heartbeat_at = ?, pagina = ?, session_id = ? WHERE id_intervento = ?");
                $stmt->execute([$expires, $now, $pagina, $session_id, $id_intervento]);
            } catch(Exception $e) {}
            return ['ok'=>true,'acquired'=>true,'refresh'=>true,'msg'=>'Lock aggiornato'];
        } else {
            // Bloccato da altro tab/pc
            $remaining = max(0, strtotime($existing['expires_at']) - time());
            return [
                'ok'=>false,
                'locked'=>true,
                'msg'=>'Intervento #'.$id_intervento.' bloccato da '.($existing['pagina'] ?: 'altro utente').' (scade tra '.$remaining.'s)',
                'info'=>$existing,
                'remaining'=>$remaining
            ];
        }
    } else {
        // Acquisisci
        try {
            // Per SQLite usiamo INSERT OR REPLACE, per MySQL INSERT ... ON DUPLICATE KEY UPDATE ma OR REPLACE va bene su SQLite, su MySQL faremo DELETE+INSERT
            // Tentativo generico: DELETE poi INSERT per compatibilità
            try { $pdo->prepare("DELETE FROM interventi_locks WHERE id_intervento = ?")->execute([$id_intervento]); } catch(Exception $e) {}
            $stmt = $pdo->prepare("INSERT INTO interventi_locks (id_intervento, lock_token, session_id, pagina, ip, user_agent, locked_at, expires_at, heartbeat_at) VALUES (?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$id_intervento, $token, $session_id, $pagina, $ip, $ua, $now, $expires, $now]);
            return ['ok'=>true,'acquired'=>true,'msg'=>'Lock acquisito'];
        } catch(Exception $e) {
            return ['ok'=>false,'msg'=>'Errore acquisizione: '.$e->getMessage()];
        }
    }
}

function lock_release($pdo, $id_intervento, $token) {
    $id_intervento = intval($id_intervento);
    if ($id_intervento <= 0) return false;
    try {
        $existing = lock_get($pdo, $id_intervento);
        if (!$existing) return true; // già libero
        // Permetti release se token coincide O sessione coincide (cleanup chiusura browser)
        if ($existing['lock_token'] === $token || $existing['session_id'] === session_id()) {
            $pdo->prepare("DELETE FROM interventi_locks WHERE id_intervento = ?")->execute([$id_intervento]);
            return true;
        }
        return false; // non sei il proprietario
    } catch(Exception $e) {
        return false;
    }
}

function lock_heartbeat($pdo, $id_intervento, $token, $ttl = 300) {
    $id_intervento = intval($id_intervento);
    $now = lock_now_str();
    $expires = lock_expires_str($ttl);
    try {
        $stmt = $pdo->prepare("UPDATE interventi_locks SET expires_at = ?, heartbeat_at = ? WHERE id_intervento = ? AND lock_token = ?");
        $stmt->execute([$expires, $now, $id_intervento, $token]);
        return $stmt->rowCount() > 0;
    } catch(Exception $e) {
        return false;
    }
}

function lock_verifica_per_scrittura($pdo, $id_intervento, $token) {
    $id_intervento = intval($id_intervento);
    if ($id_intervento <= 0) return true; // id non valido, lascia passare (verrà gestito altrove)
    $lock = lock_get($pdo, $id_intervento);
    if (!$lock) return true; // nessun lock, libero
    if ($lock['lock_token'] === $token) return true; // sei tu il proprietario
    // Se lock scaduto (dovrebbe essere già pulito) consenti
    if (strtotime($lock['expires_at']) < time()) {
        lock_cleanup_expired($pdo);
        return true;
    }
    return false; // bloccato da altro
}

function lock_formatta_messaggio_blocco($lock) {
    if (!$lock) return '';
    $pagina = $lock['pagina'] ?? 'altra pagina';
    $quando = $lock['locked_at'] ?? '';
    $scade = $lock['expires_at'] ?? '';
    $ip = $lock['ip'] ?? '';
    return "Bloccato da {$pagina} il {$quando} (IP {$ip}) fino a {$scade}";
}

// --- API ENDPOINT se chiamato direttamente ---
if (isset($_GET['lock_action']) || isset($_POST['lock_action'])) {
    // Evita output precedente
    if (ob_get_length()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $action = $_REQUEST['lock_action'] ?? '';
    $id = intval($_REQUEST['id_intervento'] ?? $_REQUEST['id'] ?? 0);
    $token = trim($_REQUEST['lock_token'] ?? '');
    $pagina = trim($_REQUEST['pagina'] ?? $_REQUEST['page'] ?? 'api');
    $ttl = intval($_REQUEST['ttl'] ?? 300);
    if ($ttl < 30) $ttl = 30;
    if ($ttl > 1800) $ttl = 1800;

    // Inizializza PDO: riusa db.php se presente
    $pdo_api = null;
    try {
        if (file_exists(__DIR__.'/db.php')) {
            require __DIR__.'/db.php'; // $pdo definito
            if (isset($pdo) && $pdo instanceof PDO) {
                $pdo_api = $pdo;
                $pdo_api->exec("PRAGMA foreign_keys = ON;");
            }
        }
        if (!$pdo_api) {
            // Fallback: prova a cercare db sqlite standard
            $candidates = [__DIR__.'/database.db', __DIR__.'/db.sqlite', __DIR__.'/interventi.db'];
            foreach ($candidates as $cand) {
                if (file_exists($cand)) {
                    $pdo_api = new PDO("sqlite:".$cand);
                    $pdo_api->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    break;
                }
            }
        }
    } catch(Exception $e) {
        echo json_encode(['ok'=>false,'msg'=>'DB error: '.$e->getMessage()]);
        exit;
    }

    if (!$pdo_api) {
        echo json_encode(['ok'=>false,'msg'=>'PDO non disponibile']);
        exit;
    }

    // Gestione backup db param come nei file principali
    if (!function_exists('get_pdo_backup_sicuro_api')) {
        function get_pdo_backup_sicuro_api($pdo_base, $param_db) {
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
    }
    $db_param_api = $_GET['db'] ?? $_POST['db'] ?? null;
    if ($db_param_api) {
        $pdo_api = get_pdo_backup_sicuro_api($pdo_api, $db_param_api);
    } elseif (!empty($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) {
        $pdo_api = get_pdo_backup_sicuro_api($pdo_api, str_replace(__DIR__ . '/', '', $_SESSION['db_in_uso']));
    }

    lock_ensure_table($pdo_api);

    $result = null;
    switch ($action) {
        case 'acquire':
            $result = lock_acquire($pdo_api, $id, $token, $pagina, $ttl);
            break;
        case 'release':
            $ok = lock_release($pdo_api, $id, $token);
            $result = ['ok'=>$ok, 'released'=>$ok, 'msg'=> $ok ? 'Lock rilasciato' : 'Non sei proprietario o lock inesistente'];
            break;
        case 'heartbeat':
            $ok = lock_heartbeat($pdo_api, $id, $token, $ttl);
            $result = ['ok'=>$ok, 'heartbeat'=>$ok, 'msg'=> $ok ? 'Heartbeat ok' : 'Heartbeat fallito - lock perso o scaduto'];
            if (!$ok) {
                $existing = lock_get($pdo_api, $id);
                if ($existing) {
                    $result['locked']=true;
                    $result['info']=$existing;
                }
            }
            break;
        case 'check':
            $existing = lock_get($pdo_api, $id);
            if ($existing) {
                if ($existing['lock_token'] === $token) {
                    $result = ['ok'=>true,'locked'=>false,'own'=>true,'msg'=>'Lock tuo'];
                } else {
                    $remaining = max(0, strtotime($existing['expires_at']) - time());
                    $result = ['ok'=>false,'locked'=>true,'own'=>false,'info'=>$existing,'remaining'=>$remaining,'msg'=>'Bloccato'];
                }
            } else {
                $result = ['ok'=>true,'locked'=>false,'msg'=>'Libero'];
            }
            break;
        default:
            $result = ['ok'=>false,'msg'=>'Azione non valida: '.$action];
    }

    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    exit;
}
?>

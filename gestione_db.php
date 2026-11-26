<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// =========================================================
// SICUREZZA SERVER-SIDE - SOLO AMMINISTRATORE (abilitato=1)
// File: gestione_db.php - backup, ripristino, elimina, storicizza
// 1) Devi essere loggato
// 2) Devi essere admin: abilitato=1 in tecnici, rivalidato dal DB PRINCIPALE
//    a ogni richiesta (mai dal DB in consultazione, mai da sessione)
// 3) CSRF su tutte le POST
// 4) Timeout sessione: 60 min di inattivita
// 5) Niente password hardcoded - il ripristino e protetto da login admin + CSRF + doppia conferma
// =========================================================
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$tecnicoIdGestione = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
if ($tecnicoIdGestione <= 0) { header('Location: login.php'); exit; }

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

// Admin rivalidato dal DB PRINCIPALE (mai da backup in consultazione)
// db.php centrale: definisce $dbPath (es. /data/assistenza.db) e $pdo
require __DIR__ . '/db.php';
$db_originale = $dbPathPrincipale ?? $dbPath ?? (__DIR__ . '/assistenza.db'); // SEMPRE il principale, mai il backup in consultazione
// SPOSTAMENTO IN /data: Backup e storico vanno accanto al DB principale, in /data/, protetti da web.config
// Prima erano in TEST/Backup/ e TEST/storico.db, scaricabili da browser.
// Ora: /data/Backup/ e /data/storico.db - stessa cartella di assistenza.db, non raggiungibili da browser.
$dataDirGestione = dirname($db_originale);
$backup_dir = $dataDirGestione . '/Backup';
$storico_path = $dataDirGestione . '/storico.db';
// Cartella Backup in /data: se non esiste, la crea
if (!is_dir($backup_dir)) { @mkdir($backup_dir, 0755, true); }

$isAdminGestione = false;
try {
    // Admin SEMPRE dal DB PRINCIPALE, mai dal backup in consultazione
    // $pdo ora puo puntare al backup (db.php rispetta la sessione), quindi usiamo un PDO separato
    $pdoAdminPrincipale = new PDO('sqlite:' . $db_originale);
    $pdoAdminPrincipale->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmtAdmin = $pdoAdminPrincipale->prepare('SELECT abilitato FROM tecnici WHERE id = :id');
    $stmtAdmin->execute([':id' => $tecnicoIdGestione]);
    $rowAdmin = $stmtAdmin->fetch(PDO::FETCH_ASSOC);
    if ($rowAdmin && (int)$rowAdmin['abilitato'] === 1) { $isAdminGestione = true; $_SESSION['is_admin'] = 1; }
    else { $_SESSION['is_admin'] = 0; }
    $stmtAdmin = null; $rowAdmin = null; $pdoAdminPrincipale = null;
} catch (Throwable $e) { error_log('gestione_db admin check: ' . $e->getMessage()); }
if (!$isAdminGestione) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:Arial,sans-serif;padding:30px;text-align:center;color:#842029;background:#f8d7da}div{max-width:520px;margin:40px auto;background:#fff;padding:24px;border-radius:8px;border:1px solid #f5c2c7}</style></head><body><div><h2>🔒 Accesso negato</h2><p>Solo l\'amministratore (tecnico con abilitato=1) puo aprire Gestione Database.</p><p><a href="dashboard.php">Torna alla Dashboard</a></p></div></body></html>';
    exit;
}

// CSRF
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
$csrfTokenGestione = $_SESSION['csrf_token'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenPost = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $tokenPost)) {
        http_response_code(403);
        echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Token CSRF non valido. Ricarica la pagina.</div>';
        exit;
    }
}

// Helper: percorso backup sicuro - basename + estensione .db + realpath dentro /data/Backup/
function backup_path_sicuro(string $fileSelezionato, string $backupDir): ?string {
    $nome = basename($fileSelezionato);
    if ($nome === '' || $nome === '.' || $nome === '..') return null;
    if (strtolower(pathinfo($nome, PATHINFO_EXTENSION)) !== 'db') return null;
    $path = $backupDir . '/' . $nome;
    if (!file_exists($path) || !is_file($path)) return null;
    $realBackupDir = realpath($backupDir);
    $realPath = realpath($path);
    if ($realBackupDir === false || $realPath === false) return null;
    if (!str_starts_with($realPath, $realBackupDir . DIRECTORY_SEPARATOR)) return null;
    return $realPath;
}

// Configurazione file e cartelle - gia definita sopra da db.php + /data
// $db_originale, $backup_dir (/data/Backup) e $storico_path (/data/storico.db) sono gia impostati sopra

$messaggio = '';
// Ritorno da modifica_intervento.php dopo un salvataggio: mostra la conferma
if (isset($_GET['intervento_salvato'])) {
    $messaggio = "<div class='success'>Intervento <strong>#" . (int)$_GET['intervento_salvato'] . "</strong> modificato correttamente.</div>";
}

// Mappa degli stati (Numerico => Testuale)
$mappa_stati = [
    0 => 'Aperto',
    1 => 'Risolto',
    2 => 'Sospeso',
    3 => 'Annullato',
    4 => 'Rimandato'
];

// --- GESTIONE SWITCH DATABASE TRAMITE SESSIONE ED ELIMINAZIONE BACKUP ---
if (isset($_POST['ripristina_originale'])) {
    // Torna ad utilizzare il database principale
    unset($_SESSION['db_in_uso']);
} elseif (isset($_POST['ripristina_backup'])) {
    // Logica di ripristino del backup sul database attuale
    try {
        if (isset($_SESSION['db_in_uso'])) {
            throw new Exception("Impossibile eseguire il ripristino mentre si è in modalità consultazione. Torna prima al database principale.");
        }
        
        // SICUREZZA: niente password hardcoded. Ripristino protetto da login admin + CSRF + doppia conferma JS.
        
        $file_selezionato = $_POST['file_selezionato'] ?? '';
        if (empty($file_selezionato)) {
            throw new Exception("Nessun file di backup selezionato.");
        }
        
        $file_nome = basename($file_selezionato);
        $path_backup = backup_path_sicuro($file_selezionato, $backup_dir);
        if ($path_backup === null) {
            throw new Exception("Il file di backup selezionato non esiste o non e valido.");
        }
        
        // Backup di sicurezza preventivo prima di sovrascrivere
        if (!file_exists($backup_dir)) {
            mkdir($backup_dir, 0755, true);
        }
        $date_sicurezza = date('d-m-Y_H-i-s');
        $backup_sicurezza = $backup_dir . '/PRE_RESTORE_' . $date_sicurezza . '.db';
        copy($db_originale, $backup_sicurezza);
        
        // Rilascia la connessione PDO corrente prima di copiare
        $pdo = null;
        
        if (copy($path_backup, $db_originale)) {
            $messaggio = "<div class='success'>Backup <strong>" . htmlspecialchars($file_nome) . "</strong> ripristinato con successo sul database principale. Creato backup di sicurezza preventivo (<code>PRE_RESTORE</code>).</div>";
        } else {
            throw new Exception("Errore durante la sovrascrizione del database principale.");
        }
    } catch (Exception $e) {
        $messaggio = "<div class='error'>Errore ripristino: " . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</div>";
    }
} elseif (isset($_POST['consulta_backup']) && !empty($_POST['file_selezionato'])) {
    // Imposta il database in uso sul backup selezionato
    $path_backup = backup_path_sicuro($_POST['file_selezionato'], $backup_dir);
    if ($path_backup !== null) {
        $_SESSION['db_in_uso'] = $path_backup;
    }
} elseif (isset($_POST['scarica_backup']) && !empty($_POST['file_selezionato'])) {
    // Logica per scaricare il backup selezionato in locale nella directory scelta
    $file_nome = basename($_POST['file_selezionato']);
    $path_backup = backup_path_sicuro($_POST['file_selezionato'], $backup_dir);
    if ($path_backup !== null) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $file_nome . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($path_backup));
        readfile($path_backup);
        exit;
    }
} elseif (isset($_POST['scarica_storico'])) {
    // Logica per scaricare lo storico in locale nella directory scelta
    if (file_exists($storico_path) && is_file($storico_path)) {
        $file_nome = basename($storico_path);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $file_nome . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($storico_path));
        readfile($storico_path);
        exit;
    }
} elseif (isset($_POST['consulta_storico'])) {
    // Imposta il database in uso sul file storico.db
    if (file_exists($storico_path)) {
        $_SESSION['db_in_uso'] = $storico_path;
    }
} elseif (isset($_POST['elimina_backup']) && !empty($_POST['file_selezionato'])) {
    // Logica di eliminazione del backup selezionato
    $file_nome = basename($_POST['file_selezionato']);
    $path_backup = backup_path_sicuro($_POST['file_selezionato'], $backup_dir);
    if ($path_backup === null) { $path_backup = ''; }
    
    // Se il backup da eliminare è attualmente in consultazione, azzera la sessione e torna al DB principale
    if (isset($_SESSION['db_in_uso']) && basename($_SESSION['db_in_uso']) === $file_nome) {
        unset($_SESSION['db_in_uso']);
    }
    
    if (file_exists($path_backup) && is_file($path_backup)) {
        unlink($path_backup);
    }
}

// Determina il percorso del database attivo: gia fatto in db.php
// $dbPath = effettivo (principale o backup in consultazione), $dbPathPrincipale = sempre principale
$db_file = $dbPath;
try {
    // FIX FATAL: se abbiamo fatto ripristina_backup, sopra abbiamo fatto $pdo = null
    // per rilasciare il file prima di copy(). Qui $pdo e ancora null e va ricreato,
    // altrimenti $pdo->exec() da "Call to a member function exec() on null" a riga 215.
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . $db_file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $pdo->exec("PRAGMA foreign_keys = ON");
    }
    $pdo->exec('PRAGMA journal_mode=WAL;'); // Attiva la modalità WAL per evitare blocchi
    $pdo->exec('PRAGMA busy_timeout = 5000;'); // Timeout di attesa in millisecondi
    
    // Recupero ID esistenti per il datalist
    $stmt_ids = $pdo->query("SELECT id FROM interventi ORDER BY id ASC");
    $lista_ids = $stmt_ids->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log("gestione_db PDO: " . $e->getMessage());
    die("Errore database. Contatta l\'amministratore.");
}

// --- 1. LOGICA DI CREAZIONE BACKUP (Prefisso BAK_) ---
if (isset($_POST['crea_backup'])) {
    if (!file_exists($backup_dir)) {
        mkdir($backup_dir, 0755, true);
    }

    $date = date('d-m-Y_H-i-s');
    $backup_file = $backup_dir . '/BAK_assistenza_' . $date . '.db';

    copy($db_originale, $backup_file);
}

// --- GESTIONE ELIMINAZIONE INTERVENTI ---
if (isset($_POST['elimina_interventi'])) {
    try {
        $tipo_azione = $_POST['tipo_azione'] ?? 'id';
        $id = ($tipo_azione === 'id' && !empty($_POST['id_intervento'])) ? (int)$_POST['id_intervento'] : null;
        $stato = ($tipo_azione === 'stato') ? (int)$_POST['stato_intervento'] : null;
        $data_inizio = null;
        $data_fine = null;

        if ($tipo_azione === 'date') {
            $d_inizio_raw = trim($_POST['data_inizio'] ?? '');
            $d_fine_raw = trim($_POST['data_fine'] ?? '');
            
            $dt_i = DateTime::createFromFormat('d/m/Y', $d_inizio_raw);
            $dt_f = DateTime::createFromFormat('d/m/Y', $d_fine_raw);
            
            if (!$dt_i || !$dt_f) {
                throw new Exception("Formato data non valido.");
            }
            
            if ($dt_f < $dt_i) {
                throw new Exception("La seconda data deve essere superiore o uguale alla prima.");
            }
            
            $data_inizio = $dt_i->format('Y-m-d');
            $data_fine = $dt_f->format('Y-m-d');
        }
        
        eliminaIntervento($pdo, $tipo_azione, $id, $stato, $data_inizio, $data_fine);
    } catch (Exception $e) { 
        // Nessun messaggio globale visualizzato per altre azioni
    }
}

// --- GESTIONE STORICIZZAZIONE INTERVENTI (Backup automatico con prefisso STO_) ---
if (isset($_POST['storicizza_interventi'])) {
    try {
        if (isset($_SESSION['db_in_uso'])) {
            throw new Exception("Impossibile eseguire la storicizzazione in modalità consultazione.");
        }

        $data_limite_raw = trim($_POST['data_storicizzazione'] ?? '');
        $dt = DateTime::createFromFormat('d/m/Y', $data_limite_raw);
        
        if (!$dt) {
            throw new Exception("Formato data non valido.");
        }
        
        $data_limite_iso = $dt->format('Y-m-d');
        
        if (!file_exists($backup_dir)) {
            mkdir($backup_dir, 0755, true);
        }
        $date_backup = date('d-m-Y_H-i-s');
        $backup_file = $backup_dir . '/STO_assistenza_' . $date_backup . '.db';
        copy($db_originale, $backup_file);

        $nuovo_storico = !file_exists($storico_path);
        
        if ($nuovo_storico) {
            copy($db_file, $storico_path);
        }
        
        $pdo_storico = new PDO("sqlite:" . $storico_path);
        $pdo_storico->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo_storico->exec('PRAGMA journal_mode=WAL;');
        $pdo_storico->exec('PRAGMA busy_timeout = 5000;');
        
        if ($nuovo_storico) {
            $stmt_del_futuri = $pdo_storico->prepare("DELETE FROM interventi WHERE DATE(data_intervento) > :data_limite");
            $stmt_del_futuri->execute([':data_limite' => $data_limite_iso]);
        } else {
            $stmt_sel = $pdo->prepare("SELECT * FROM interventi WHERE DATE(data_intervento) <= :data_limite");
            $stmt_sel->execute([':data_limite' => $data_limite_iso]);
            $righe_da_archiviare = $stmt_sel->fetchAll(PDO::FETCH_ASSOC);
            
            if (!empty($righe_da_archiviare)) {
                $cols_stmt = $pdo->query("PRAGMA table_info(interventi)");
                $columns = [];
                while ($col = $cols_stmt->fetch(PDO::FETCH_ASSOC)) {
                    if ($col['name'] !== 'id') {
                        $columns[] = $col['name'];
                    }
                }
                
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $col_names = implode(', ', $columns);
                $sql_ins = "INSERT INTO interventi ($col_names) VALUES ($placeholders)";
                
                $pdo_storico->beginTransaction();
                $stmt_ins = $pdo_storico->prepare($sql_ins);
                
                foreach ($righe_da_archiviare as $riga) {
                    $valori = [];
                    foreach ($columns as $c) {
                        $valori[] = $riga[$c];
                    }
                    $stmt_ins->execute($valori);
                }
                $pdo_storico->commit();
            }
        }
        
        $pdo->beginTransaction();
        $stmt_del_main = $pdo->prepare("DELETE FROM interventi WHERE DATE(data_intervento) <= :data_limite");
        $stmt_del_main->execute([':data_limite' => $data_limite_iso]);
        $pdo->commit();
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (isset($pdo_storico) && $pdo_storico->inTransaction()) {
            $pdo_storico->rollBack();
        }
    }
}

// --- GESTIONE MANUTENZIONE DATABASE ---
// MODIFICA RICHIESTA: il pulsante "Esegui Manutenzione" ora lancia manutenzione_db.php
// Handler POST rimosso - nessuna password, nessun ANALYZE/VACUUM qui.
// La logica di manutenzione vive in manutenzione_db.php (admin + CSRF).
// Mantenuto solo per compatibilità: se arriva un POST vecchio, si ignora.

// Suggerimenti operativi rimossi su richiesta - ora in manutenzione_db.php
$consigli_manutenzione = [];

function eliminaIntervento($pdo, $tipo_azione, $id = null, $risolto = null, $data_inizio = null, $data_fine = null) {
    if ($tipo_azione === 'id') {
        $sql = "DELETE FROM interventi WHERE id = :id";
        $params = [':id' => $id];
    } elseif ($tipo_azione === 'stato') {
        $sql = "DELETE FROM interventi WHERE risolto = :risolto";
        $params = [':risolto' => $risolto];
    } elseif ($tipo_azione === 'date') {
        $sql = "DELETE FROM interventi WHERE DATE(data_intervento) BETWEEN :data_inizio AND :data_fine";
        $params = [':data_inizio' => $data_inizio, ':data_fine' => $data_fine];
    } else {
        throw new Exception("Azione non valida.");
    }
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

// Ottieni la lista dei backup disponibili dalla directory
$backups = [];
$backups_utente = [];
if (file_exists($backup_dir)) {
    $files = scandir($backup_dir);
    foreach ($files as $file) {
        if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'db') {
            $backups[] = $file;
            if (strpos($file, 'BAK_') === 0) {
                $backups_utente[] = $file;
            }
        }
    }
    rsort($backups);
    rsort($backups_utente);
}
?>

<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Gestione Database - Assistenza.db</title>
    <style>
        body { font-family: Arial, sans-serif; padding: 15px; background-color: #f4f4f9; margin: 0; }
        .container { max-width: 1250px; margin: auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        h2 { margin-top: 0; text-align: center; color: #333; margin-bottom: 15px; display: flex; align-items: center; justify-content: center; gap: 8px; }
        
        .success { padding: 10px; background-color: #d4edda; color: #155724; border-radius: 4px; margin-bottom: 15px; border: 1px solid #c3e6cb; }
        .error { padding: 10px; background-color: #f8d7da; color: #721c24; border-radius: 4px; margin-bottom: 15px; border: 1px solid #f5c6cb; }
        .info { padding: 10px; background-color: #d1ecf1; color: #0c5460; border-radius: 4px; margin-bottom: 20px; border: 1px solid #bee5eb; text-align: center; }
        
        /* Layout a griglia per affiancare le sezioni */
        .grid-dashboard {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(270px, 1fr));
            gap: 20px;
        }

        .section {
            padding: 15px;
            border-radius: 8px;
            box-shadow: 0 1px 4px rgba(0,0,0,0.05);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        /* Colori di sfondo differenziati per ogni riquadro */
        .sec-backup { background-color: #f0f8ff; border-top: 4px solid #007bff; }
        .sec-storico-backup { background-color: #fffaf0; border-top: 4px solid #ffc107; }
        .sec-elimina { background-color: #fff5f5; border-top: 4px solid #dc3545; }
        .sec-storicizza { background-color: #f8f0fc; border-top: 4px solid #6f42c1; }
        .sec-manutenzione { background-color: #f0fff4; border-top: 4px solid #28a745; }
        .sec-modifica { background-color: #eef2ff; border-top: 4px solid #2563eb; }

        .section h3 { margin-top: 0; font-size: 1.1em; color: #333; border-bottom: 1px solid rgba(0,0,0,0.1); padding-bottom: 8px; display: flex; align-items: center; justify-content: space-between; }
        .section p { font-size: 0.9em; color: #555; margin-bottom: 12px; }

        button { padding: 8px 12px; background-color: #007bff; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 0.9em; }
        button:hover { background-color: #0056b3; }
        button.btn-warning { background-color: #ffc107; color: black; }
        button.btn-warning:hover { background-color: #e0a800; }
        button.btn-success { background-color: #28a745; color: white; }
        button.btn-success:hover { background-color: #218838; }
        button.btn-danger { background-color: #dc3545; color: white; }
        button.btn-danger:hover { background-color: #bd2130; }
        button.btn-purple { background-color: #6f42c1; color: white; }
        button.btn-purple:hover { background-color: #5a32a3; }
        button.btn-cyan { background-color: #17a2b8; color: white; }
        button.btn-cyan:hover { background-color: #138496; }

        select, input[type="number"], input[type="text"], input[type="password"] { padding: 7px; width: 100%; margin-bottom: 12px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 0.9em; }
        .action-buttons { display: flex; gap: 8px; flex-wrap: wrap; }
        .radio-group { display: flex; gap: 12px; margin-top: 2px; margin-bottom: 10px; flex-wrap: wrap; font-size: 0.9em; }
        label { display: block; margin: 6px 0 3px; font-weight: 600; color: #333; font-size: 0.9em; }

        /* Stili Tooltip Info Dinamici al Centro della Pagina */
        .tooltip-container {
            position: relative;
            display: inline-block;
            cursor: pointer;
        }
        .tooltip-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            background-color: #6f42c1;
            color: white;
            border-radius: 50%;
            font-size: 11px;
            font-style: italic;
            font-weight: bold;
        }
        .tooltip-text {
            visibility: hidden;
            width: 500px;
            max-height: 420px;
            overflow-y: auto;
            background-color: #ffe6e6;
            color: #000;
            font-weight: normal;
            text-align: left;
            border-radius: 8px;
            padding: 15px;
            position: fixed;
            z-index: 9999;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            opacity: 0;
            transition: opacity 0.3s ease;
            font-size: 0.85em;
            line-height: 1.4;
            box-shadow: 0px 4px 20px rgba(0,0,0,0.25);
            border: 1px solid #f5c6cb;
        }

        .manutenzione-box {
            font-size: 0.85em;
            background: #e6f4ea;
            border: 1px solid #c3e6cb;
            padding: 8px;
            border-radius: 4px;
            margin-bottom: 12px;
            color: #155724;
        }
        .manutenzione-box ul {
            margin: 4px 0 0 15px;
            padding: 0;
        }
    </style>
</head>
<body>

<div class="container">
    <h2>
        Pannello Gestione Database
        <span class="tooltip-container">
            <span class="tooltip-icon">i</span>
            <span class="tooltip-text">
                Il Pannello Gestione Database è un'interfaccia web progettata per consentire la gestione, il backup, la manutenzione e la pulizia dei dati relativi agli interventi di assistenza.<br><br>
                <strong>1. Visualizzazione dello Stato Attuale</strong><br>
                L'interfaccia mostra chiaramente se il sistema sta operando sul database principale (<code>assistenza.db</code>) o se si trova in Modalità Consultazione Storico su un file di backup o storico.<br>
                Quando si è in modalità consultazione, è possibile tornare al database principale in qualsiasi momento cliccando sul pulsante dedicato.<br><br>
                <strong>2. Funzionalità del Pannello</strong><br>
                • <strong>1. Crea Backup:</strong><br>
                Permette di salvare una copia istantanea del database principale con un solo clic e mostra l'elenco dei backup effettuati dall'utente.<br>
                I file vengono salvati automaticamente all'interno della cartella di backup.<br><br>
                • <strong>2. Gestione Backup:</strong><br>
                Consente di selezionare un file di backup esistente tramite un apposito menu a tendina.<br>
                - <em>Consulta:</em> Permette di visualizzare temporaneamente i dati contenuti nel backup selezionato.<br>
                - <em>Ripristina:</em> Sovrascrive il database principale con il backup selezionato. Solo amministratore, con doppia conferma. Prima del ripristino viene creato un backup di sicurezza PRE_RESTORE.<br>
                - <em>Scarica:</em> Consente di scaricare in locale il file di backup selezionato salvandolo nella cartella scelta sul proprio dispositivo.<br>
                - <em>Elimina:</em> Consente di cancellare definitivamente un file di backup dalla cartella.<br>
                <em>Significato dei prefissi dei file di backup:</em><br>
                &nbsp;&nbsp;- <strong>BAK:</strong> Backup manuale eseguito dall'utente.<br>
                &nbsp;&nbsp;- <strong>STO:</strong> Backup automatico generato prima di una storicizzazione.<br>
                &nbsp;&nbsp;- <strong>PRE:</strong> Backup di sicurezza preventivo creato prima di un ripristino.<br>
                &nbsp;&nbsp;- <strong>MAN:</strong> Backup di sicurezza preventivo creato prima di una manutenzione.<br><br>
                • <strong>3. Elimina Interventi:</strong><br>
                Offre la possibilità di rimuovere record dal database attivo in base a tre criteri selezionabili tramite pulsanti radio.<br>
                - <em>ID:</em> Elimina un intervento specifico inserendo il codice identificativo (supporta suggerimenti tramite datalist).<br>
                - <em>Stato:</em> Elimina tutti gli interventi associati a uno stato specifico (Aperto, Risolto, Sospeso, Annullato, Rimandato).<br>
                - <em>Date:</em> Elimina gli interventi compresi in un intervallo di date nel formato giorno/mese/anno (<code>GG/MM/AAAA</code>).<br><br>
                • <strong>4. Storicizzazione:</strong><br>
                Consente di archiviare gli interventi antecedenti o uguali a una certa data (<code>GG/MM/AAAA</code>) spostandoli nel file <code>storico.db</code>.<br>
                Vengono eseguiti automaticamente un backup preventivo e la rimozione dei record archiviati dal database principale.<br>
                È possibile consultare o scaricare il file di storico direttamente tramite gli appositi pulsanti quando disponibile.<br><br>
                • <strong>5. Manutenzione DB:</strong><br>
                Analizza lo stato del database e fornisce suggerimenti operativi in tempo reale (ad esempio indicando se è consigliata l'ottimizzazione dello spazio).<br>
                L'esecuzione della manutenzione e solo per amministratore e genera preventivamente un backup di sicurezza.
            </span>
        </span>
    </h2>

    <?php if (isset($_SESSION['db_in_uso'])): ?>
        <div class="info">
            <strong>Modalità Consultazione Storico Attiva:</strong> Stai consultando: <code><?php echo htmlspecialchars(basename($_SESSION['db_in_uso'])); ?></code>.
            <form method="POST" style="display:inline; margin-left: 10px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenGestione, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" name="ripristina_originale" class="btn-success" style="padding: 4px 10px;">Torna al DB Principale</button>
            </form>
        </div>
    <?php else: ?>
        <div class="info">
            <strong>Stato attuale:</strong> Operativo sul database principale <code>assistenza.db</code>.
        </div>
    <?php endif; ?>

    <?php 
    // Visualizza i messaggi di esito operazione
    if (!empty($messaggio)) {
        echo $messaggio; 
    }
    ?>

    <!-- Griglia delle funzionalità affiancate -->
    <div class="grid-dashboard">
        
        <!-- Riquadro 1: Backup -->
        <div class="section sec-backup">
            <div>
                <h3>1. Crea Backup</h3>
                <p>Salva una copia istantanea del database principale.</p>
                <?php if (!empty($backups_utente)): ?>
                    <div style="font-size: 0.85em; background: #e2f0d9; border: 1px solid #c8e6c9; padding: 8px; border-radius: 4px; margin-bottom: 12px; color: #2e7d32; max-height: 110px; overflow-y: auto;">
                        <strong>Backup utente effettuati:</strong>
                        <ul style="margin: 4px 0 0 15px; padding: 0;">
                            <?php foreach ($backups_utente as $bu): ?>
                                <li><?php echo htmlspecialchars($bu); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php else: ?>
                    <p style="font-size: 0.85em; color: #666;"><em>Nessun backup utente trovato.</em></p>
                <?php endif; ?>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenGestione, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" name="crea_backup" style="width: 100%;">Esegui Backup Ora</button>
            </form>
        </div>

        <!-- Riquadro 2: Gestione Storico/Backup -->
        <div class="section sec-storico-backup">
           <div>
                <h3> 
					<span> 2. Gestione Backup</span>
					<span class="tooltip-container">
                        <span class="tooltip-icon">i</span>
						<span class="tooltip-text">In consultazione, la dashboard riporta sempre la situazione aggiornata!<br>Nel nome degli archivi i prefissi indicano la tipologia di Backup:<br><strong>STO:</strong> Backup automatico prima di storicizzare.<br><strong>PRE:</strong> Prima di effettuare un restore.<br><strong>MAN:</strong> Prima di effettuare la manutenzione.<br><strong>BAK:</strong> backup utente</span>
					</span>
				</h3>
				<p>Consulta, ripristina, scarica o elimina i backup salvati nella cartella.</p>
            </div>
            <?php if (empty($backups)): ?>
                <p><em>Nessun backup trovato.</em></p>
                <div></div>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenGestione, ENT_QUOTES, 'UTF-8') ?>">
                    <select name="file_selezionato" required>
                        <option value="">-- Seleziona backup --</option>
                        <?php foreach ($backups as $backup): ?>
                            <option value="<?php echo htmlspecialchars($backup); ?>" <?php echo (isset($_SESSION['db_in_uso']) && basename($_SESSION['db_in_uso']) === $backup) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($backup); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    
                    <!-- Ripristino protetto da login admin + CSRF + doppia conferma, niente password hardcoded -->

                    <div class="action-buttons">
                        <button type="submit" name="consulta_backup" class="btn-warning" style="flex:1;" formnovalidate>Consulta</button>
                        <button type="submit" name="ripristina_backup" class="btn-cyan" style="flex:1;" onclick="return confermaRipristino();">Ripristina</button>
                        <button type="submit" name="scarica_backup" class="btn-success" style="flex:1;" formnovalidate onclick="scaricaBackupCartella(event);">Scarica</button>
                        <button type="submit" name="elimina_backup" class="btn-danger" onclick="return confirm('Eliminare definitivamente il backup?');" style="flex:1;" formnovalidate>Elimina</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <!-- Riquadro 3: Elimina Interventi -->
        <div class="section sec-elimina">
            <div>
                <h3>3. Elimina Interventi</h3>
                <p>Rimuovi record dal DB attivo per ID, stato o date.</p>
            </div>
            <form method="POST" action="" onsubmit="return validaEliminazioneDate(this);">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenGestione, ENT_QUOTES, 'UTF-8') ?>">
                <div class="radio-group">
                    <label style="font-weight:normal;"><input type="radio" name="tipo_azione" value="id" checked onchange="toggleCampi()"> ID</label>
                    <label style="font-weight:normal;"><input type="radio" name="tipo_azione" value="stato" onchange="toggleCampi()"> Stato</label>
                    <label style="font-weight:normal;"><input type="radio" name="tipo_azione" value="date" onchange="toggleCampi()"> Date</label>
                </div>

                <div id="div_id">
                    <input type="number" name="id_intervento" list="lista_id_suggeriti" placeholder="Inserisci ID...">
                    <datalist id="lista_id_suggeriti">
                        <?php foreach ($lista_ids as $id): ?>
                            <option value="<?php echo $id; ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>

                <div id="div_stato" style="display:none;">
                    <select name="stato_intervento">
                        <?php foreach ($mappa_stati as $valore => $nome): ?>
                            <option value="<?php echo $valore; ?>"><?php echo $nome; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="div_date" style="display:none;">
                    <input type="text" name="data_inizio" placeholder="Da: GG/MM/AAAA">
                    <input type="text" name="data_fine" placeholder="A: GG/MM/AAAA">
                </div>

                <button type="submit" name="elimina_interventi" class="btn-danger" style="width: 100%;">Elimina Record</button>
            </form>
        </div>

        <!-- Riquadro 4: Storicizzazione -->
        <div class="section sec-storicizza">
            <div>
                <h3>
                    <span>4. Storicizzazione</span>
                    <span class="tooltip-container">
                        <span class="tooltip-icon">i</span>
                        <span class="tooltip-text">Eseguendo la Storicizzazione, verrà eseguito un backup del database, copiati gli interventi nello storico ed eliminati dal database corrente.</span>
                    </span>
                </h3>
                <p>Archivia gli interventi fino a una data in <code>storico.db</code>.</p>
            </div>
            <form method="POST" action="" onsubmit="return validaStoricizzazione(this);">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfTokenGestione, ENT_QUOTES, 'UTF-8') ?>">
                <label>Fino a Data (GG/MM/AAAA):</label>
                <input type="text" name="data_storicizzazione" placeholder="GG/MM/AAAA">
                
                <div class="action-buttons">
                    <button type="submit" name="storicizza_interventi" class="btn-purple" style="flex:1;">Storicizza</button>
                    <?php if (file_exists($storico_path)): ?>
                        <button type="submit" name="consulta_storico" class="btn-warning" formnovalidate style="flex:1;">Consulta</button>
                        <button type="submit" name="scarica_storico" class="btn-success" formnovalidate style="flex:1;" onclick="scaricaStoricoCartella(event);">Scarica</button>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Riquadro 5: Manutenzione DB -->
        <div class="section sec-manutenzione">
            <div>
                <h3>5. Manutenzione DB</h3>
                <p>Analisi e ottimizzazione per velocizzare le query.</p>
            </div>
            <form action="manutenzione_db.php" method="GET" style="margin:0;"><button type="submit" class="btn-success" style="width: 100%;">Manutenzione Database</button></form>
        </div>

        <!-- Riquadro 6: Modifica Intervento -->
        <div class="section sec-modifica">
            <div>
                <h3>6. Modifica Intervento</h3>
                <p>Modifica un intervento esistente inserendo il suo numero.</p>
            </div>
            <form action="modifica_intervento.php" method="GET">
                <label>Numero intervento:</label>
                <input type="number" name="id" list="lista_id_modifica" placeholder="Inserisci ID..." min="1" step="1" required>
                <datalist id="lista_id_modifica">
                    <?php foreach ($lista_ids as $id): ?>
                        <option value="<?php echo $id; ?>">
                    <?php endforeach; ?>
                </datalist>
                <button type="submit" style="width: 100%;">Modifica Intervento</button>
            </form>
        </div>

    </div>
</div>

<script>
    const CSRF_TOKEN_GESTIONE = <?= json_encode($csrfTokenGestione) ?>;
    function toggleCampi() {
        const tipo = document.querySelector('input[name="tipo_azione"]:checked').value;
        document.getElementById('div_id').style.display = (tipo === 'id') ? 'block' : 'none';
        document.getElementById('div_stato').style.display = (tipo === 'stato') ? 'block' : 'none';
        document.getElementById('div_date').style.display = (tipo === 'date') ? 'block' : 'none';
    }

    // Funzione di validazione sintattica e logica della data
    function isValidDate(dateString) {
        var regEx = /^\d{2}\/\d{2}\/\d{4}$/;
        if (!dateString.match(regEx)) return false;
        var parts = dateString.split('/');
        var day = parseInt(parts[0], 10);
        var month = parseInt(parts[1], 10);
        var year = parseInt(parts[2], 10);
        if (year < 1000 || year > 3000 || month == 0 || month > 12) return false;
        var monthLength = [ 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 ];
        if (year % 400 == 0 || (year % 100 != 0 && year % 4 == 0))
            monthLength[1] = 29;
        return day > 0 && day <= monthLength[month - 1];
    }

    // Controllo e correzione automatica del formato data (es. 12072026 -> 12/07/2026)
    document.querySelectorAll('input[name="data_inizio"], input[name="data_fine"], input[name="data_storicizzazione"]').forEach(function(input) {
        input.addEventListener('input', function(e) {
            let val = this.value.replace(/\D/g, '');
            if (val.length === 8) {
                this.value = val.substring(0, 2) + '/' + val.substring(2, 4) + '/' + val.substring(4, 8);
            }
        });
        
        input.addEventListener('blur', function(e) {
            let val = this.value.replace(/\D/g, '');
            if (val.length === 8) {
                this.value = val.substring(0, 2) + '/' + val.substring(2, 4) + '/' + val.substring(4, 8);
            }
        });
    });

    // Validazione date per eliminazione interventi
    function validaEliminazioneDate(form) {
        const tipo = form.querySelector('input[name="tipo_azione"]:checked').value;
        if (tipo === 'date') {
            const dInizio = form.querySelector('input[name="data_inizio"]').value;
            const dFine = form.querySelector('input[name="data_fine"]').value;
            if (!isValidDate(dInizio) || !isValidDate(dFine)) {
                alert("Data non corretta. Inserire la data nel formato gg/mm/aaaa.");
                return false;
            }
            
            const partsI = dInizio.split('/');
            const dateI = new Date(partsI[2], partsI[1] - 1, partsI[0]);
            
            const partsF = dFine.split('/');
            const dateF = new Date(partsF[2], partsF[1] - 1, partsF[0]);
            
            if (dateF < dateI) {
                alert("La seconda data deve essere superiore o uguale alla prima.");
                return false;
            }
        }
        return confirm("L'operazione è irreversibile. Procedere?");
    }

    // Validazione data per storicizzazione (salta se viene premuto il pulsante di consultazione o di scaricamento)
    function validaStoricizzazione(form) {
        if (document.activeElement && (document.activeElement.name === 'consulta_storico' || document.activeElement.name === 'scarica_storico')) {
            return true;
        }
        const dStorico = form.querySelector('input[name="data_storicizzazione"]').value;
        if (!isValidDate(dStorico)) {
            alert("Data non corretta. Inserire la data nel formato gg/mm/aaaa.");
            return false;
        }
        return confirm("Confermi la storicizzazione e rimozione dal DB attivo?");
    }

    // Funzione per il ripristino del backup con due avvisi gravi e controllo password
    function confermaRipristino() {
        // Primo avviso grave
        var avviso1 = confirm("ATTENZIONE GRAVE: Stai per sovrascrivere completamente il database attuale con il file di backup selezionato. Tutti i dati inseriti dopo quel backup andranno persi in modo permanente!");
        if (!avviso1) return false;
        
        // Secondo avviso grave
        var avviso2 = confirm("SECONDO AVVISO CRITICO: Questa operazione è distruttiva e irreversibile per lo stato corrente del sistema. Sei assolutamente sicuro di voler procedere?");
        if (!avviso2) return false;
        
        // SICUREZZA: niente password hardcoded in JS. Ripristino protetto da login admin + CSRF + doppia conferma.
        return true;
    }

    // confermaManutenzione rimossa - il pulsante ora apre manutenzione_db.php (nessuna password)

    // Funzione per la selezione della directory di salvataggio locale dei backup
    function scaricaBackupCartella(event) {
        event.preventDefault();
        const select = document.querySelector('select[name="file_selezionato"]');
        const nomeFile = select ? select.value : '';
        if (!nomeFile) {
            alert("Seleziona prima un file di backup dalla lista.");
            return;
        }

        if (typeof window.showDirectoryPicker !== 'function') {
            const form = event.target.closest('form');
            const hiddenInput = document.createElement('input');
            hiddenInput.type = 'hidden';
            hiddenInput.name = 'scarica_backup';
            hiddenInput.value = '1';
            form.appendChild(hiddenInput);
            const csrfHidden = document.createElement('input');
            csrfHidden.type = 'hidden';
            csrfHidden.name = 'csrf_token';
            csrfHidden.value = CSRF_TOKEN_GESTIONE;
            form.appendChild(csrfHidden);
            form.submit();
            hiddenInput.remove();
            return;
        }

        window.showDirectoryPicker().then(async (dirHandle) => {
            try {
                const fileHandle = await dirHandle.getFileHandle(nomeFile, { create: true });
                const writable = await fileHandle.createWritable();
                
                const formData = new FormData();
                formData.append('csrf_token', CSRF_TOKEN_GESTIONE);
                formData.append('scarica_backup', '1');
                formData.append('file_selezionato', nomeFile);
                
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    body: formData
                });
                
                if (!response.ok) throw new Error('Errore nel download del file');
                
                const blob = await response.blob();
                await writable.write(blob);
                await writable.close();
                alert("Backup scaricato con successo nella cartella scelta!");
            } catch (err) {
                console.error(err);
                alert("Errore durante il salvataggio del file: " + err.message);
            }
        }).catch((err) => {
            if (err.name !== 'AbortError') {
                console.error(err);
            }
        });
    }

    // Funzione per la selezione della directory di salvataggio locale dello storico
    function scaricaStoricoCartella(event) {
        event.preventDefault();
        const nomeFile = 'storico.db';

        if (typeof window.showDirectoryPicker !== 'function') {
            const form = event.target.closest('form');
            const hiddenInput = document.createElement('input');
            hiddenInput.type = 'hidden';
            hiddenInput.name = 'scarica_storico';
            hiddenInput.value = '1';
            form.appendChild(hiddenInput);
            const csrfHidden2 = document.createElement('input');
            csrfHidden2.type = 'hidden';
            csrfHidden2.name = 'csrf_token';
            csrfHidden2.value = CSRF_TOKEN_GESTIONE;
            form.appendChild(csrfHidden2);
            form.submit();
            hiddenInput.remove();
            return;
        }

        window.showDirectoryPicker().then(async (dirHandle) => {
            try {
                const fileHandle = await dirHandle.getFileHandle(nomeFile, { create: true });
                const writable = await fileHandle.createWritable();
                
                const formData = new FormData();
                formData.append('csrf_token', CSRF_TOKEN_GESTIONE);
                formData.append('scarica_storico', '1');
                
                const response = await fetch(window.location.href, {
                    method: 'POST',
                    body: formData
                });
                
                if (!response.ok) throw new Error('Errore nel download dello storico');
                
                const blob = await response.blob();
                await writable.write(blob);
                await writable.close();
                alert("Storico scaricato con successo nella cartella scelta!");
            } catch (err) {
                console.error(err);
                alert("Errore durante il salvataggio dello storico: " + err.message);
            }
        }).catch((err) => {
            if (err.name !== 'AbortError') {
                console.error(err);
            }
        });
    }

    // Gestione tooltip al centro della pagina con transizione fluida e interattività per lo scroll
    document.querySelectorAll('.tooltip-container').forEach(container => {
        const text = container.querySelector('.tooltip-text');
        if (!text) return;

        let timeout;

        container.addEventListener('mouseenter', () => {
            clearTimeout(timeout);
            text.style.visibility = 'visible';
            text.style.opacity = '1';
        });

        container.addEventListener('mouseleave', () => {
            timeout = setTimeout(() => {
                text.style.opacity = '0';
                text.style.visibility = 'hidden';
            }, 200);
        });

        text.addEventListener('mouseenter', () => {
            clearTimeout(timeout);
        });

        text.addEventListener('mouseleave', () => {
            timeout = setTimeout(() => {
                text.style.opacity = '0';
                text.style.visibility = 'hidden';
            }, 200);
        });
    });

    // Comunicazione stato database ad index.html
    (function() {
        var dbCorrente = "<?php echo isset($_SESSION['db_in_uso']) ? htmlspecialchars(basename($_SESSION['db_in_uso']), ENT_QUOTES) : 'assistenza.db'; ?>";
        if (window.parent && typeof window.parent.aggiornaStatoMenu === 'function') {
            window.parent.aggiornaStatoMenu(dbCorrente);
        }
    })();
</script>

</body>
</html>
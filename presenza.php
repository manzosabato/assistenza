<?php
// =========================================================
// presenza.php - VERSIONE PER SESSIONE / BROWSER
// Una riga per ogni browser, non una per tecnico.
// Stesso tecnico da Chrome + Firefox = 2 righe.
// Chiave: session_id(), non tecnico_id.
// Tabella: presenza_sessioni (nuova, lascia stare la vecchia presenza_tecnici)
// =========================================================
// Includere DOPO require db.php e DOPO controllo login:
//   require __DIR__ . '/db.php';
//   if (file_exists(__DIR__ . '/presenza.php')) require __DIR__ . '/presenza.php';
// =========================================================
if (session_status() === PHP_SESSION_NONE) { @session_start(); }

$tecnicoIdPresenza = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$sessionIdPresenza = session_id();

// BLOCCO: se la mia sessione e stata chiusa dall'admin, buttami fuori subito
// La tabella sessioni_bloccate viene riempita da utenti_connessi.php quando admin clicca Chiudi
if ($sessionIdPresenza !== '' && isset($pdo)) {
    try {
        $dbBloccoPath = $dbPathPrincipale ?? $dbPath ?? null;
        if ($dbBloccoPath) {
            $pdoBlocco = new PDO('sqlite:' . $dbBloccoPath);
            $pdoBlocco->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoBlocco->exec("CREATE TABLE IF NOT EXISTS sessioni_bloccate (session_id TEXT PRIMARY KEY, tecnico_id INTEGER, bloccato_da INTEGER, motivo TEXT, bloccato_il TEXT)");
            $chkBlocco = $pdoBlocco->prepare("SELECT session_id FROM sessioni_bloccate WHERE session_id = :sid");
            $chkBlocco->execute([':sid' => $sessionIdPresenza]);
            if ($chkBlocco->fetch(PDO::FETCH_ASSOC)) {
                // Sessione chiusa dall'admin: pulisci presenza e sessione, vai al login
                try { $pdoBlocco->prepare("DELETE FROM presenza_sessioni WHERE session_id = :sid")->execute([':sid' => $sessionIdPresenza]); } catch (Throwable $e) {}
                $pdoBlocco = null;
                $_SESSION = [];
                if (ini_get("session.use_cookies")) {
                    $p = session_get_cookie_params();
                    setcookie(session_name(), '', time() - 42000, $p["path"], $p["domain"], $p["secure"], $p["httponly"]);
                }
                @session_destroy();
                header('Location: login.php?kicked=1');
                exit;
            }
            $pdoBlocco = null;
        }
    } catch (Throwable $e) { /* se controllo fallisce, non bloccare la pagina */ }
}
if ($tecnicoIdPresenza > 0 && $sessionIdPresenza !== '' && isset($pdo)) {
    try {
        $dbPresenzaPath = $dbPathPrincipale ?? $dbPath ?? null;
        if ($dbPresenzaPath) {
            $pdoPresenza = new PDO('sqlite:' . $dbPresenzaPath);
            $pdoPresenza->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdoPresenza->exec("PRAGMA busy_timeout = 5000");

            // Nuova tabella per sessione
            $pdoPresenza->exec("CREATE TABLE IF NOT EXISTS presenza_sessioni (
                session_id TEXT PRIMARY KEY,
                tecnico_id INTEGER,
                nome TEXT,
                username TEXT,
                login_time TEXT,
                last_activity INTEGER,
                pagina_corrente TEXT,
                menu TEXT,
                ip TEXT,
                user_agent TEXT
            )");

            $nomePresenza = $_SESSION['tecnico_nome'] ?? $_SESSION['nome'] ?? '';
            $userPresenza = $_SESSION['tecnico_username'] ?? $_SESSION['username'] ?? '';
            if ($nomePresenza === '' || $userPresenza === '') {
                try {
                    $st = $pdoPresenza->prepare("SELECT nome, username FROM tecnici WHERE id = :id");
                    $st->execute([':id' => $tecnicoIdPresenza]);
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if ($r) {
                        $nomePresenza = $r['nome'] ?? $nomePresenza;
                        $userPresenza = $r['username'] ?? $userPresenza;
                    }
                } catch (Throwable $e) {}
            }
            if ($nomePresenza === '') $nomePresenza = 'Tecnico ' . $tecnicoIdPresenza;

            $paginaPresenza = basename($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');
            if ($paginaPresenza === '') $paginaPresenza = 'index.php';
            $mappaMenu = [
                'index.php' => 'Dashboard / Home',
                'dashboard.php' => 'Dashboard',
                'calendario.php' => 'Calendario',
                'clienti.php' => 'Clienti',
                'form_asset.php' => 'Asset',
                'configurazione.php' => 'Configurazione',
                'gestione_db.php' => 'Gestione Database',
                'manutenzione_db.php' => 'Manutenzione Database',
                'utenti_connessi.php' => 'Utenti Connessi',
                'report_dashboard.php' => 'Report Dashboard',
                'Report_Grafici.php' => 'Report Grafici',
                'report_avanzato.php' => 'Report Avanzato',
                'report_asset_interventi.php' => 'Report Asset Interventi',
                'PrevisioneClienteService.php' => 'Previsione Cliente',
                'chatbox.php' => 'Chat',
                'ARTICOLI.php' => 'Articoli',
                'azienda-config.php' => 'Configura Azienda',
            ];
            $menuPresenza = $mappaMenu[$paginaPresenza] ?? $paginaPresenza;
            $ora = time();
            $ipPresenza = $_SERVER['REMOTE_ADDR'] ?? '';
            $uaPresenza = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250);

            // login_time: ogni sessione (ogni browser) ha il suo, in $_SESSION
            // Se non c'e, usa ora. Se e in formato time() numerico, convertilo in data.
            $loginRaw = $_SESSION['login_time'] ?? '';
            if (is_numeric($loginRaw) && (int)$loginRaw > 1000000000) {
                $loginTimePresenza = date('Y-m-d H:i:s', (int)$loginRaw);
            } elseif (is_string($loginRaw) && $loginRaw !== '' && strtotime($loginRaw) !== false) {
                $loginTimePresenza = $loginRaw;
            } else {
                $loginTimePresenza = date('Y-m-d H:i:s', $ora);
                // Salvalo in sessione cosi la prossima volta non cambia
                $_SESSION['login_time'] = $loginTimePresenza;
            }

            $chk = $pdoPresenza->prepare("SELECT session_id FROM presenza_sessioni WHERE session_id = :sid");
            $chk->execute([':sid' => $sessionIdPresenza]);
            $esiste = $chk->fetch(PDO::FETCH_ASSOC);

            if ($esiste) {
                $upd = $pdoPresenza->prepare("UPDATE presenza_sessioni SET tecnico_id = :tid, nome = :nome, username = :user, last_activity = :last, pagina_corrente = :pag, menu = :menu, ip = :ip, user_agent = :ua WHERE session_id = :sid");
                $upd->execute([':tid' => $tecnicoIdPresenza, ':nome' => $nomePresenza, ':user' => $userPresenza, ':last' => $ora, ':pag' => $paginaPresenza, ':menu' => $menuPresenza, ':ip' => $ipPresenza, ':ua' => $uaPresenza, ':sid' => $sessionIdPresenza]);
            } else {
                $ins = $pdoPresenza->prepare("INSERT INTO presenza_sessioni (session_id, tecnico_id, nome, username, login_time, last_activity, pagina_corrente, menu, ip, user_agent) VALUES (:sid, :tid, :nome, :user, :login, :last, :pag, :menu, :ip, :ua)");
                $ins->execute([':sid' => $sessionIdPresenza, ':tid' => $tecnicoIdPresenza, ':nome' => $nomePresenza, ':user' => $userPresenza, ':login' => $loginTimePresenza, ':last' => $ora, ':pag' => $paginaPresenza, ':menu' => $menuPresenza, ':ip' => $ipPresenza, ':ua' => $uaPresenza]);
            }
            $pdoPresenza = null;
        }
    } catch (Throwable $e) {
        error_log('presenza sessione: ' . $e->getMessage());
    }
}

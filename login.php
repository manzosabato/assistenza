<?php
declare(strict_types=1);
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
require __DIR__ . '/db.php';

if (!empty($_SESSION['tecnico_id'])) {
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['csrf_login'])) {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_login'];

$errore = '';
$msgRecupero = '';
$errRecupero = '';
$mostraRecupero = isset($_GET['recupero']) && $_GET['recupero'] === '1';
if (isset($_GET['reset']) && $_GET['reset'] === 'ok') $msgRecupero = 'Password reimpostata. Ora puoi accedere con la nuova password.';
if (isset($_GET['kicked']) && $_GET['kicked'] === '1') $errore = "La tua sessione e stata chiusa dall'amministratore.";

$lista_login = [];
try {
    $q = $pdo->query("SELECT email, nome FROM tecnici ORDER BY nome ASC");
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $lista_login = $rows;
} catch (Exception $e) {
    $lista_login = [];
}

// FIX CSRF: se token sbagliato, rigenera subito cosi il form dopo l'errore ha gia il token nuovo e non devi ricaricare a mano
function csrf_rigenera() {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_login'];
}
function recupero_crea_tabella($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, tecnico_id INTEGER NOT NULL, token_hash TEXT NOT NULL, scadenza INTEGER NOT NULL, usato INTEGER DEFAULT 0, creato_il INTEGER NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_reset_token ON password_reset_tokens(token_hash)");
}

// --- RECUPERO PASSWORD ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'richiedi_recupero') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrf, $token)) {
        $errRecupero = 'Token CSRF non valido. Token aggiornato, riprova ora senza ricaricare.';
        $csrf = csrf_rigenera();
        $mostraRecupero = true;
    } else {
        $recInput = trim($_POST['recupero_login'] ?? '');
        $mostraRecupero = true;
        if ($recInput === '') {
            $errRecupero = 'Inserisci email o nome tecnico.';
        } else {
            $msgRecupero = 'Se esiste un account con quella email/nome, ti abbiamo inviato le istruzioni per reimpostare la password. Controlla la casella (anche spam). Il link scade tra 1 ora.';
            try {
                recupero_crea_tabella($pdo);
                $tecRec = null;
                if (filter_var($recInput, FILTER_VALIDATE_EMAIL)) {
                    $st = $pdo->prepare("SELECT id, nome, email FROM tecnici WHERE LOWER(email) = :v LIMIT 1");
                    $st->execute([':v' => strtolower($recInput)]);
                    $tecRec = $st->fetch(PDO::FETCH_ASSOC);
                }
                if (!$tecRec) {
                    $st = $pdo->prepare("SELECT id, nome, email FROM tecnici WHERE nome = :v OR LOWER(nome) = :v2 LIMIT 1");
                    $st->execute([':v' => $recInput, ':v2' => strtolower($recInput)]);
                    $tecRec = $st->fetch(PDO::FETCH_ASSOC);
                }
                if (!$tecRec) {
                    $st = $pdo->prepare("SELECT id, nome, email FROM tecnici WHERE email = :v LIMIT 1");
                    $st->execute([':v' => $recInput]);
                    $tecRec = $st->fetch(PDO::FETCH_ASSOC);
                }
                if ($tecRec && !empty($tecRec['email']) && filter_var($tecRec['email'], FILTER_VALIDATE_EMAIL)) {
                    $tokenRaw = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $tokenRaw);
                    $pdo->prepare("UPDATE password_reset_tokens SET usato = 1 WHERE tecnico_id = :tid AND usato = 0")->execute([':tid' => $tecRec['id']]);
                    $pdo->prepare("INSERT INTO password_reset_tokens (tecnico_id, token_hash, scadenza, usato, creato_il) VALUES (:tid, :hash, :scad, 0, :ora)")
                        ->execute([':tid' => $tecRec['id'], ':hash' => $tokenHash, ':scad' => time() + 3600, ':ora' => time()]);
                    $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
                    $link = $baseUrl . '/reset_password.php?token=' . $tokenRaw . '&id=' . (int)$tecRec['id'];
                    $cfgAzienda = [];
                    if (file_exists(__DIR__ . '/azienda.json')) $cfgAzienda = json_decode(@file_get_contents(__DIR__ . '/azienda.json'), true) ?: [];
                    if (($cfgAzienda['smtp_enabled'] ?? '0') === '1' && file_exists(__DIR__ . '/mail_smtp.php')) {
                        require_once __DIR__ . '/mail_smtp.php';
                        $testo = "Ciao " . $tecRec['nome'] . ",\n\nHai richiesto il recupero password.\nClicca qui (scade tra 1 ora):\n" . $link . "\n\nSe non hai richiesto tu, ignora questa mail.\n\n--\n" . ($cfgAzienda['ragione_sociale'] ?? 'Gestionale');
                        $html = '<p>Ciao ' . htmlspecialchars($tecRec['nome']) . ',</p><p><a href="' . htmlspecialchars($link) . '" style="background:#0d3b66;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;display:inline-block">Reimposta password</a></p><p>Il link scade tra 1 ora.</p>';
                        $resMail = inviaMailSmtp($cfgAzienda, $tecRec['email'], 'Recupero password - Gestionale Assistenza', $testo, $html);
                        if (!$resMail['ok']) error_log('Recupero mail fallita tecnico ' . $tecRec['id'] . ': ' . $resMail['errore']);
                    } else {
                        error_log('Recupero: SMTP non abilitato o mail_smtp.php mancante');
                    }
                }
            } catch (Throwable $e) { error_log('Recupero errore: ' . $e->getMessage()); }
            sleep(1);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') !== 'richiedi_recupero') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrf, $token)) {
        $errore = 'Token CSRF non valido. Token aggiornato, riprova ora senza ricaricare la pagina.';
        $csrf = csrf_rigenera();
    } else {
        $login_input = trim($_POST['login'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($login_input === '' || $password === '') {
            $errore = 'Inserisci email/nome e password.';
        } else {
            try {
                $tec = null;
                if (filter_var($login_input, FILTER_VALIDATE_EMAIL)) {
                    $stmt = $pdo->prepare("SELECT * FROM tecnici WHERE LOWER(email) = :login LIMIT 1");
                    $stmt->execute([':login' => strtolower($login_input)]);
                    $tec = $stmt->fetch(PDO::FETCH_ASSOC);
                }
                if (!$tec) {
                    $stmt = $pdo->prepare("SELECT * FROM tecnici WHERE nome = :login OR LOWER(nome) = :login2 LIMIT 1");
                    $stmt->execute([':login' => $login_input, ':login2' => strtolower($login_input)]);
                    $tec = $stmt->fetch(PDO::FETCH_ASSOC);
                }
                if (!$tec) {
                    $stmt = $pdo->prepare("SELECT * FROM tecnici WHERE email = :login LIMIT 1");
                    $stmt->execute([':login' => $login_input]);
                    $tec = $stmt->fetch(PDO::FETCH_ASSOC);
                }

                if (!$tec) {
                    $errore = 'Tecnico non trovato. Verifica email o nome.';
                } else {
                    $stored = $tec['password'] ?? '';
                    $ok = false;
                    $needsRehash = false;

                    if ($stored === null || $stored === '') {
                        $ok = true;
                        $needsRehash = true;
                    } elseif (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) {
                        $ok = password_verify($password, $stored);
                        if ($ok && password_needs_rehash($stored, PASSWORD_DEFAULT)) {
                            $needsRehash = true;
                        }
                    } else {
                        if (hash_equals($stored, $password)) {
                            $ok = true;
                            $needsRehash = true;
                        }
                    }

                    if (!$ok) {
                        $errore = 'Password errata.';
                    } else {
                        if ($needsRehash) {
                            try {
                                $newHash = password_hash($password, PASSWORD_DEFAULT);
                                $upd = $pdo->prepare("UPDATE tecnici SET password = :pwd WHERE id = :id");
                                $upd->execute([':pwd' => $newHash, ':id' => $tec['id']]);
                            } catch (Exception $e) {
                                error_log("Update pwd tecnico {$tec['id']}: " . $e->getMessage());
                            }
                        }

                        session_regenerate_id(true);
                        $_SESSION['tecnico_id'] = (int)$tec['id'];
                        $_SESSION['tecnico_nome'] = $tec['nome'];
                        $_SESSION['tecnico_email'] = $tec['email'] ?? '';
                        $_SESSION['tecnico_avvio'] = $tec['avvio'] ?? '';
                        $_SESSION['user_id'] = (int)$tec['id'];
                        $_SESSION['login_time'] = time();
                        $_SESSION['is_admin'] = (int)($tec['abilitato'] ?? 0);
                        $_SESSION['force_avvio'] = true; // forza avvio specificato nei permessi ad ogni login

                        unset($_SESSION['csrf_login']);

                        header('Location: index.php');
                        exit;
                    }
                }
            } catch (Exception $e) {
                error_log("Login error: " . $e->getMessage());
                $errore = 'Errore interno. Riprova.';
            }
        }
    }
}

$logoSrc = file_exists(__DIR__.'/logoNuovo.png') ? 'logoNuovo.png' : (file_exists(__DIR__.'/logoNuovo.bmp') ? 'logoNuovo.bmp' : '');

function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login - Gestionale Assistenza</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{min-height:100vh;background:linear-gradient(135deg,#0d3b66 0%, #1d4e89 100%);display:flex;align-items:center;justify-content:center;padding:16px;font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif}
.login-card{width:100%;max-width:440px;background:rgba(255,255,255,0.98);border-radius:16px;box-shadow:0 20px 40px rgba(0,0,0,.25);overflow:hidden;border:1.5px solid #b0d4f1}
.login-header{background:linear-gradient(180deg,#e3f2fd 0%, #f7faff 100%);padding:18px 20px;border-bottom:1px solid #b0d4f1;text-align:center}
.login-header img{height:42px;width:auto;object-fit:contain;margin-bottom:8px}
.login-body{padding:22px}
.form-control{height:46px;border:1.5px solid #b0d4f1;border-radius:10px}
.form-control:focus{border-color:#0d3b66;box-shadow:0 0 0 3px rgba(13,59,102,.15)}
.btn-login{height:46px;background:linear-gradient(90deg,#0d3b66,#1d4e89);border:none;border-radius:10px;font-weight:800;letter-spacing:.3px}
.btn-login:hover{filter:brightness(1.1)}
.alert-err{background:#fef2f2;border:1.5px solid #fecaca;color:#7f1d1d;border-radius:10px;padding:10px 12px;font-size:13px}
small.hint{color:#64748b}
.input-group .form-control{height:46px}
.btn-toggle-pwd{height:46px;border:1.5px solid #b0d4f1;border-left:none;border-radius:0 10px 10px 0;background:#fff;color:#0d3b66;display:flex;align-items:center;justify-content:center;min-width:46px}
.btn-toggle-pwd:hover{background:#e3f2fd;color:#0d3b66;border-color:#0d3b66}
.btn-toggle-pwd:focus{box-shadow:none}
.input-group .form-control:focus + .btn-toggle-pwd{border-color:#0d3b66}
.input-group:focus-within .form-control{border-color:#0d3b66}
.input-group:focus-within .btn-toggle-pwd{border-color:#0d3b66}
</style>
</head>
<body>
<div class="login-card">
    <div class="login-header">
        <?php if ($logoSrc): ?><img src="<?= esc($logoSrc) ?>" alt="Logo"><?php endif; ?>
        <h1 style="font-size:18px;font-weight:800;color:#0d3b66;margin:6px 0 0 0"><i class="bi bi-shield-lock"></i> Accesso Tecnici</h1>
        <div style="font-size:12px;color:#475569;margin-top:4px">Gestionale Assistenza</div>
    </div>
    <div class="login-body">
        <?php if ($errore): ?>
            <div class="alert-err mb-3"><i class="bi bi-exclamation-triangle"></i> <?= esc($errore) ?></div>
        <?php endif; ?>
        <form method="POST" autocomplete="off" id="loginForm">
            <input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
            <div class="mb-3">
                <label class="form-label" style="font-weight:700;font-size:13px;color:#0d3b66">Email o Nome tecnico *</label>
                <input type="text" name="login" list="lista_login" class="form-control" placeholder="Email o nome" value="" required autofocus autocomplete="off" spellcheck="false">
                <datalist id="lista_login">
                    <?php foreach ($lista_login as $r): ?>
                        <?php if (!empty($r['email'])): ?><option value="<?= esc($r['email']) ?>"><?= esc($r['nome']) ?> - <?= esc($r['email']) ?></option><?php endif; ?>
                        <option value="<?= esc($r['nome']) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="mb-3">
                <label class="form-label" style="font-weight:700;font-size:13px;color:#0d3b66">Password *</label>
                <div class="input-group">
                    <input type="password" name="password" id="passwordInput" class="form-control" placeholder="Password" value="" required autocomplete="new-password">
                    <button type="button" class="btn btn-toggle-pwd" id="togglePassword" tabindex="-1" title="Mostra/nascondi password" aria-label="Mostra password">
                        <i class="bi bi-eye" id="toggleIcon"></i>
                    </button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-login w-100"><i class="bi bi-box-arrow-in-right me-2"></i>Entra</button>
        </form>
        <div class="text-center mt-3"><a href="#" id="linkRecupero" style="font-size:13px;color:#0d3b66;font-weight:600">Hai dimenticato la password?</a></div>
        <?php if ($msgRecupero): ?><div class="alert alert-success mt-3" style="font-size:13px"><?= $msgRecupero ?></div><?php endif; ?>
        <?php if ($errRecupero): ?><div class="alert alert-danger mt-3" style="font-size:13px"><?= esc($errRecupero) ?></div><?php endif; ?>
        <div id="boxRecupero" style="display:<?= $mostraRecupero ? 'block' : 'none' ?>;margin-top:16px;border-top:1px solid #e2e8f0;padding-top:16px">
            <h6 style="font-weight:800;color:#0d3b66;font-size:14px"><i class="bi bi-envelope"></i> Recupera password</h6>
            <p class="small text-muted mb-2">Inserisci email o nome tecnico. Ti inviamo un link alla mail salvata in <b>tecnici</b>.</p>
            <form method="POST" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="azione" value="richiedi_recupero">
                <div class="mb-2"><input type="text" name="recupero_login" class="form-control" placeholder="Email o nome tecnico" required autocomplete="off"></div>
                <button type="submit" class="btn btn-outline-primary w-100" style="height:42px;font-weight:700"><i class="bi bi-send"></i> Invia link di recupero</button>
            </form>
            <div class="text-center mt-2"><a href="#" id="linkTornaLogin" style="font-size:12px;color:#64748b">Torna al login</a></div>
        </div>
    </div>
</div>
<script>
// Pulisci campi SEMPRE quando apri login e torni a login - anti-autofill aggressivo
document.addEventListener('DOMContentLoaded', function(){
    const form = document.getElementById('loginForm');
    // FIX CSRF: NON fare form.reset() qui. reset() riporta il campo hidden csrf_token al valore iniziale
    // e se la pagina arriva da bfcache / back button, quel valore e vecchio e non combacia piu con la sessione.
    // Puliamo solo login e password, mai il token.
    
    const loginInput = document.querySelector('input[name="login"]');
    const pwdInput = document.getElementById('passwordInput') || document.querySelector('input[name="password"]');
    const toggleBtn = document.getElementById('togglePassword');
    const toggleIcon = document.getElementById('toggleIcon');
    
    function clearFields(){
        if (loginInput) {
            loginInput.value = '';
            loginInput.setAttribute('autocomplete','off');
        }
        if (pwdInput) {
            pwdInput.value = '';
            pwdInput.setAttribute('autocomplete','new-password');
            pwdInput.type = 'password';
            if(toggleIcon){
                toggleIcon.className = 'bi bi-eye';
            }
            if(toggleBtn){
                toggleBtn.setAttribute('aria-label','Mostra password');
                toggleBtn.title = 'Mostra password in chiaro';
            }
        }
    }
    
    clearFields();
    setTimeout(clearFields, 100);
    setTimeout(clearFields, 300);
    setTimeout(clearFields, 800);
    
    const params = new URLSearchParams(window.location.search);
    if (params.has('logout')) {
        history.replaceState(null, '', window.location.pathname);
    }

    // Mostra/nascondi box recupero
    var linkRec = document.getElementById('linkRecupero');
    var boxRec = document.getElementById('boxRecupero');
    var linkTorna = document.getElementById('linkTornaLogin');
    if (linkRec && boxRec) linkRec.addEventListener('click', function(e){ e.preventDefault(); boxRec.style.display = boxRec.style.display === 'none' ? 'block' : 'none'; });
    if (linkTorna && boxRec) linkTorna.addEventListener('click', function(e){ e.preventDefault(); boxRec.style.display = 'none'; });

    // Toggle mostra/nascondi password in chiaro
    if(toggleBtn && pwdInput){
        toggleBtn.addEventListener('click', function(e){
            e.preventDefault();
            const isPassword = pwdInput.type === 'password';
            pwdInput.type = isPassword ? 'text' : 'password';
            if(toggleIcon){
                toggleIcon.className = isPassword ? 'bi bi-eye-slash' : 'bi bi-eye';
            }
            this.setAttribute('aria-label', isPassword ? 'Nascondi password' : 'Mostra password');
            this.title = isPassword ? 'Nascondi password' : 'Mostra password in chiaro';
            pwdInput.focus();
            // Sposta cursore alla fine
            const len = pwdInput.value.length;
            pwdInput.setSelectionRange(len, len);
        });
    }
});

// Disabilita bfcache autofill
window.addEventListener('pageshow', function(e){
    if (e.persisted) {
        const loginInput = document.querySelector('input[name="login"]');
        const pwdInput = document.getElementById('passwordInput') || document.querySelector('input[name="password"]');
        if (loginInput) loginInput.value = '';
        if (pwdInput) {
            pwdInput.value = '';
            pwdInput.type = 'password';
            const icon = document.getElementById('toggleIcon');
            if(icon) icon.className = 'bi bi-eye';
        }
    }
});
</script>
</body>
</html>

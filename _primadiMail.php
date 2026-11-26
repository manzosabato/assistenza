<?php
declare(strict_types=1);
session_start();

require 'db.php';

if (!empty($_SESSION['tecnico_id'])) {
	$_SESSION['login_time'] = date('Y-m-d H:i:s');
    header('Location: index.php');
    exit;
}

if (empty($_SESSION['csrf_login'])) {
    $_SESSION['csrf_login'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_login'];

$errore = '';

// =========================================================
// SICUREZZA SERVER-SIDE - rate limiting + redirect sicuro
// =========================================================
// Rate limiting su file in temp (fuori dalla web root), chiave = IP.
// Dopo 5 tentativi falliti in 15 minuti, IP bloccato per 15 minuti.
// Nessuna decisione di sicurezza e' delegata a JS.
function login_attempts_file(): string {
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'gestionale_login_attempts_' . md5(__DIR__) . '.json';
}
function login_attempts_load(): array {
    $f = login_attempts_file();
    if (!is_file($f)) return [];
    $raw = @file_get_contents($f);
    if ($raw === false) return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}
function login_attempts_save(array $data): void {
    @file_put_contents(login_attempts_file(), json_encode($data), LOCK_EX);
}
function login_client_ip(): string {
    // Dietro proxy/reverse-proxy prendi X-Forwarded-For solo se presente e valido, altrimenti REMOTE_ADDR
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $cand = trim($parts[0]);
        if (filter_var($cand, FILTER_VALIDATE_IP)) $ip = $cand;
    }
    return $ip;
}
function login_is_blocked(string $ip): int {
    // Ritorna secondi residui di blocco, 0 se non bloccato
    $d = login_attempts_load();
    if (!isset($d[$ip])) return 0;
    $rec = $d[$ip];
    $blockedUntil = (int)($rec['blocked_until'] ?? 0);
    if ($blockedUntil > time()) return $blockedUntil - time();
    // Blocco scaduto: se l'ultimo tentativo e' vecchio di oltre 15 min, azzera
    if (time() - (int)($rec['last'] ?? 0) > 900) {
        unset($d[$ip]);
        login_attempts_save($d);
    }
    return 0;
}
function login_register_failed(string $ip): void {
    $d = login_attempts_load();
    $now = time();
    $rec = $d[$ip] ?? ['count' => 0, 'first' => $now, 'last' => 0, 'blocked_until' => 0];
    // Finestra scorrevole di 15 minuti: se il primo tentativo e' vecchio, riparti
    if ($now - (int)$rec['first'] > 900) { $rec = ['count' => 0, 'first' => $now, 'last' => 0, 'blocked_until' => 0]; }
    $rec['count'] = (int)$rec['count'] + 1;
    $rec['last'] = $now;
    if ($rec['count'] >= 5) $rec['blocked_until'] = $now + 900; // 15 minuti
    $d[$ip] = $rec;
    login_attempts_save($d);
}
function login_clear_failed(string $ip): void {
    $d = login_attempts_load();
    if (isset($d[$ip])) { unset($d[$ip]); login_attempts_save($d); }
}
function login_redirect_sicuro(string $raw): string {
    // Accetta solo redirect interni: file .php nella stessa cartella o path /... senza protocollo
    $raw = trim($raw);
    if ($raw === '') return 'index.php';
    // Blocca URL assoluti, //, backslash, ..
    if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://') || str_starts_with($raw, '//') || str_contains($raw, '\\') || str_contains($raw, '..')) return 'index.php';
    // Accetta solo stessa directory: niente / assoluto che esce, niente query pericolose escluse - consentiamo query semplici
    if (str_starts_with($raw, '/')) {
        // /calendario.php ok, /../ no (gia bloccato sopra)
        $raw = ltrim($raw, '/');
    }
    // Deve essere un file .php con eventuali ?query
    $path = parse_url($raw, PHP_URL_PATH) ?? '';
    if ($path === '' || !str_ends_with($path, '.php')) return 'index.php';
    if (str_contains($path, '/')) return 'index.php'; // niente sottocartelle
    return $raw;
}
$login_ip = login_client_ip();
$redirect_dopo_login = login_redirect_sicuro($_GET['redirect'] ?? $_POST['redirect'] ?? 'index.php');


// SICUREZZA: rimosso elenco tecnici (ex datalist).
// Non esporre mai email/nomi a chi non e' loggato: permetteva enumerazione utenti.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($csrf, $token)) {
        $errore = 'Token CSRF non valido. Ricarica la pagina.';
    } elseif (login_is_blocked($login_ip) > 0) {
        // Blocco brute-force: messaggio volutamente senza dettagli su utente esistente o no
        $minuti = (int)ceil(login_is_blocked($login_ip) / 60);
        $errore = 'Troppi tentativi falliti. Riprova tra circa ' . $minuti . ' minuti.';
    } else {
        $login_input = trim($_POST['login'] ?? '');
        $password = $_POST['password'] ?? '';
        // Redirect sicuro preso dal POST (hidden field) se presente
        $redirect_dopo_login = login_redirect_sicuro($_POST['redirect'] ?? $redirect_dopo_login);

        if ($login_input === '' || $password === '') {
            // Messaggio generico: non dire se manca utente o password
            $errore = 'Credenziali non valide.';
            login_register_failed($login_ip);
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

                $ok = false;
                $needsRehash = false;

                if (!$tec) {
                    // Utente inesistente: fai comunque un verify fittizio per non dare timing diversi
                    // e dai lo stesso messaggio generico. Non registrare differenze.
                    password_verify($password, password_hash('dummy-non-esiste', PASSWORD_DEFAULT));
                    $ok = false;
                } else {
                    $stored = $tec['password'] ?? '';
                    // SICUREZZA: password vuota o assente = accesso NEGATO.
                    // Prima entrava con qualsiasi password. Ora deve farsela reimpostare da un admin in configurazione.php.
                    if ($stored === null || $stored === '') {
                        $ok = false;
                    } elseif (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) {
                        $ok = password_verify($password, $stored);
                        if ($ok && password_needs_rehash($stored, PASSWORD_DEFAULT)) {
                            $needsRehash = true;
                        }
                    } else {
                        // SICUREZZA: hash in chiaro / legacy NON piu' accettato.
                        // Prima confrontava la password in chiaro. Ora negato: l'admin deve reimpostarla.
                        $ok = false;
                    }
                }

                if (!$ok) {
                    sleep(1); // rallenta brute-force
                    login_register_failed($login_ip);
                    $errore = 'Credenziali non valide.';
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

                    login_clear_failed($login_ip);
                    session_regenerate_id(true);
                    $_SESSION['tecnico_id'] = (int)$tec['id'];
                    $_SESSION['tecnico_nome'] = $tec['nome'];
                    $_SESSION['tecnico_email'] = $tec['email'] ?? '';
                    $_SESSION['tecnico_avvio'] = $tec['avvio'] ?? '';
                    $_SESSION['user_id'] = (int)$tec['id'];
                    $_SESSION['login_time'] = time();
                    $_SESSION['is_admin'] = (int)($tec['abilitato'] ?? 0);
                    $_SESSION['force_avvio'] = true;

                    unset($_SESSION['csrf_login']);

                    header('Location: ' . $redirect_dopo_login);
                    exit;
                }
            } catch (Exception $e) {
                error_log("Login error: " . $e->getMessage());
                $errore = 'Credenziali non valide.';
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
            <input type="hidden" name="redirect" value="<?= esc($redirect_dopo_login) ?>">
            <div class="mb-3">
                <label class="form-label" style="font-weight:700;font-size:13px;color:#0d3b66">Email o Nome tecnico *</label>
                <input type="text" name="login" class="form-control" placeholder="Email o nome" value="" required autofocus autocomplete="off" spellcheck="false">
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
    </div>
</div>
<script>
// Pulisci campi SEMPRE quando apri login e torni a login - anti-autofill aggressivo
document.addEventListener('DOMContentLoaded', function(){
    const form = document.getElementById('loginForm');
    if (form) form.reset();
    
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

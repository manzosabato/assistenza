<?php
declare(strict_types=1);
session_start();

// =========================================================
// primo_admin.php - usa SOLO db.php per sapere dove sta il DB
// Non contiene nessun percorso assoluto.
// Nessun candidato, nessun percorso scritto qui.
// Il percorso lo decide SOLO db.php (variabile $dbPath)
// e la connessione la crea SOLO db.php (variabile $pdo).
// Se domani sposti il DB cambiando solo db.php,
// primo_admin.php continua a funzionare senza toccarlo.
// =========================================================

require __DIR__ . '/db.php'; // deve definire $pdo e $dbPath

// Sicurezza: se db.php non ha definito $pdo, fermati
if (!isset($pdo) || !($pdo instanceof PDO)) {
    die('db.php non ha creato $pdo');
}
// $dbPath arriva da db.php, non lo ricalcolo qui
$dbUsato = $dbPath ?? '(percorso definito in db.php)';

if (empty($_SESSION['csrf_primo_admin'])) $_SESSION['csrf_primo_admin'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_primo_admin'];

$errore = ''; $success = '';

// Crea la tabella tecnici se manca, usando $pdo di db.php
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tecnici (id INTEGER PRIMARY KEY AUTOINCREMENT, nome TEXT NOT NULL, email TEXT, telefono TEXT, avvio TEXT, password TEXT, libero TEXT, abilitato INTEGER DEFAULT 0)");
    $nAdmin = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato = 1")->fetchColumn();
} catch (Throwable $e) {
    die('Errore DB: ' . htmlspecialchars($e->getMessage()));
}

if ($nAdmin > 0) {
    echo '<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><style>body{font-family:system-ui,Arial;padding:40px;text-align:center}</style></head><body><h2>Esiste gia un amministratore</h2><p>Non serve creare il primo admin. Vai al login.</p><p><a href="login.php">Vai al login</a></p><p style="color:#c00"><b>Ora cancella a mano primo_admin.php dal server</b> - non si cancella da solo.</p></body></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) $errore = 'Token CSRF non valido. Ricarica la pagina.';
    else {
        $nome = trim($_POST['nome'] ?? ''); $email = trim($_POST['email'] ?? ''); $telefono = trim($_POST['telefono'] ?? '');
        $pwd = $_POST['password'] ?? ''; $pwd2 = $_POST['password2'] ?? '';
        if ($nome === '') $errore = 'Nome obbligatorio.';
        elseif ($pwd === '') $errore = 'Password obbligatoria.';
        elseif (strlen($pwd) < 8) $errore = 'Password minimo 8 caratteri.';
        elseif ($pwd !== $pwd2) $errore = 'Le password non coincidono.';
        else {
            $n2 = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato = 1")->fetchColumn();
            if ($n2 > 0) $errore = 'Nel frattempo e stato creato un admin. Vai al login.';
            else {
                $hash = password_hash($pwd, PASSWORD_DEFAULT);
                $st = $pdo->prepare("INSERT INTO tecnici (nome, email, telefono, avvio, password, libero, abilitato) VALUES (:nome, :email, :tel, :avvio, :pwd, '', 1)");
                $st->execute([':nome' => $nome, ':email' => $email !== '' ? $email : null, ':tel' => $telefono !== '' ? $telefono : null, ':avvio' => 'calendario.php', ':pwd' => $hash]);
                $success = 'Primo admin creato: ' . $nome . '. Ora puoi fare login.';
                $_SESSION['csrf_primo_admin'] = bin2hex(random_bytes(32));
            }
        }
    }
}
function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Primo amministratore</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<style>body{min-height:100vh;background:linear-gradient(135deg,#0d3b66,#1d4e89);display:flex;align-items:center;justify-content:center;padding:16px;font-family:system-ui,Arial}.box{background:#fff;border-radius:16px;padding:26px;width:100%;max-width:460px;box-shadow:0 20px 40px rgba(0,0,0,.25)}.form-control{height:46px}</style>
</head><body><div class="box"><h3 style="color:#0d3b66;font-weight:800">Primo amministratore</h3>
<p class="small text-muted">Nel database non c'e ancora nessun admin. Crea il primo, senza dover fare login.</p>
<?php if ($errore): ?><div class="alert alert-danger"><?= esc($errore) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= esc($success) ?></div><p class="text-center"><a href="login.php" class="btn btn-primary">Vai al login</a></p><p class="small text-danger text-center mt-2"><b>Cancella a mano primo_admin.php</b> dal server.</p>
<?php else: ?><form method="POST" autocomplete="off"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
<div class="mb-2"><label class="form-label fw-bold">Nome *</label><input type="text" name="nome" class="form-control" placeholder="Es. Mario Rossi" required autofocus></div>
<div class="mb-2"><label class="form-label fw-bold">Email</label><input type="email" name="email" class="form-control" placeholder="mario@azienda.it"></div>
<div class="mb-2"><label class="form-label fw-bold">Telefono</label><input type="text" name="telefono" class="form-control" placeholder="Telefono"></div>
<div class="mb-2"><label class="form-label fw-bold">Password * (min 8)</label><input type="password" name="password" class="form-control" required autocomplete="new-password"></div>
<div class="mb-3"><label class="form-label fw-bold">Conferma password *</label><input type="password" name="password2" class="form-control" required autocomplete="new-password"></div>
<button type="submit" class="btn btn-primary w-100" style="height:46px;font-weight:800">Crea primo admin</button></form><?php endif; ?>
</div></body></html>

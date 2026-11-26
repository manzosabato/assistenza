<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';
if (empty($_SESSION['csrf_reset'])) $_SESSION['csrf_reset'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_reset'];
function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$tokenRaw = $_GET['token'] ?? $_POST['token'] ?? '';
$tecnicoId = (int)($_GET['id'] ?? $_POST['tecnico_id'] ?? 0);
$errore = '';
$ok = false;
$tokenValido = false;
$tecnico = null;

// Verifica token
if ($tokenRaw !== '' && $tecnicoId > 0) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, tecnico_id INTEGER NOT NULL, token_hash TEXT NOT NULL, scadenza INTEGER NOT NULL, usato INTEGER DEFAULT 0, creato_il INTEGER NOT NULL)");
        $hash = hash('sha256', $tokenRaw);
        $st = $pdo->prepare("SELECT * FROM password_reset_tokens WHERE tecnico_id = :tid AND token_hash = :hash AND usato = 0 LIMIT 1");
        $st->execute([':tid' => $tecnicoId, ':hash' => $hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && (int)$row['scadenza'] > time()) {
            $tokenValido = true;
            $st2 = $pdo->prepare("SELECT id, nome, email FROM tecnici WHERE id = :id LIMIT 1");
            $st2->execute([':id' => $tecnicoId]);
            $tecnico = $st2->fetch(PDO::FETCH_ASSOC);
            if (!$tecnico) $tokenValido = false;
        }
    } catch (Throwable $e) { error_log('Reset verifica: ' . $e->getMessage()); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tokenValido) {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errore = 'Token CSRF non valido. Ricarica la pagina.';
    } else {
        $p1 = $_POST['nuova_password'] ?? '';
        $p2 = $_POST['conferma_password'] ?? '';
        if (strlen($p1) < 8) $errore = 'La nuova password deve avere almeno 8 caratteri.';
        elseif ($p1 !== $p2) $errore = 'Le password non coincidono.';
        else {
            try {
                $nuovoHash = password_hash($p1, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE tecnici SET password = :pwd WHERE id = :id")->execute([':pwd' => $nuovoHash, ':id' => $tecnicoId]);
                $pdo->prepare("UPDATE password_reset_tokens SET usato = 1 WHERE tecnico_id = :tid AND usato = 0")->execute([':tid' => $tecnicoId]);
                // Invalida sessioni attive di quel tecnico: al prossimo clic dovranno rifare login
                // (opzionale: cancella presenza)
                try { $pdo->prepare("DELETE FROM presenza_sessioni WHERE tecnico_id = :tid")->execute([':tid' => $tecnicoId]); } catch (Throwable $e) {}
                unset($_SESSION['csrf_reset']);
                header('Location: login.php?reset=ok');
                exit;
            } catch (Throwable $e) {
                error_log('Reset salvataggio: ' . $e->getMessage());
                $errore = 'Errore nel salvataggio. Riprova.';
            }
        }
    }
}
$logoSrc = file_exists(__DIR__.'/logoNuovo.png') ? 'logoNuovo.png' : (file_exists(__DIR__.'/logoNuovo.bmp') ? 'logoNuovo.bmp' : '');
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reimposta password - Gestionale</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>body{min-height:100vh;background:linear-gradient(135deg,#0d3b66 0%, #1d4e89 100%);display:flex;align-items:center;justify-content:center;padding:16px;font-family:system-ui,Arial,sans-serif}.login-card{width:100%;max-width:440px;background:#fff;border-radius:16px;box-shadow:0 20px 40px rgba(0,0,0,.25);overflow:hidden}.login-header{background:linear-gradient(180deg,#e3f2fd,#f7faff);padding:18px 20px;text-align:center}.form-control{height:46px;border-radius:10px}.btn-login{height:46px;background:linear-gradient(90deg,#0d3b66,#1d4e89);border:none;border-radius:10px;font-weight:800}</style>
</head>
<body>
<div class="login-card">
<div class="login-header"><?php if ($logoSrc): ?><img src="<?= esc($logoSrc) ?>" style="height:42px" alt="Logo"><?php endif; ?><h1 style="font-size:18px;font-weight:800;color:#0d3b66;margin:6px 0 0">Reimposta password</h1></div>
<div style="padding:22px">
<?php if (!$tokenValido): ?>
<div class="alert alert-danger">Link non valido o scaduto.<br><span class="small">Il link scade dopo 1 ora e si puo usare una sola volta. Torna al login e richiedi un nuovo link.</span></div>
<p class="text-center"><a href="login.php" class="btn btn-primary">Torna al login</a></p>
<?php else: ?>
<p class="small text-muted">Ciao <b><?= esc($tecnico['nome'] ?? '') ?></b> (<?= esc($tecnico['email'] ?? '') ?>), inserisci la nuova password.</p>
<?php if ($errore): ?><div class="alert alert-danger" style="font-size:13px"><?= esc($errore) ?></div><?php endif; ?>
<form method="POST" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
<input type="hidden" name="token" value="<?= esc($tokenRaw) ?>">
<input type="hidden" name="tecnico_id" value="<?= (int)$tecnicoId ?>">
<div class="mb-3"><label class="form-label" style="font-weight:700;font-size:13px;color:#0d3b66">Nuova password *</label><input type="password" name="nuova_password" class="form-control" placeholder="Almeno 8 caratteri" required autocomplete="new-password"></div>
<div class="mb-3"><label class="form-label" style="font-weight:700;font-size:13px;color:#0d3b66">Conferma nuova password *</label><input type="password" name="conferma_password" class="form-control" placeholder="Ripeti password" required autocomplete="new-password"></div>
<button type="submit" class="btn btn-primary btn-login w-100"><i class="bi bi-check-circle"></i> Salva nuova password</button>
</form>
<?php endif; ?>
</div></div>
</body></html>

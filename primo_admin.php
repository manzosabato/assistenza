<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';   // deve definire $pdo

/**
 * Pagina monouso: promuove ad amministratore l'utente attualmente loggato,
 * ma SOLO se nel database non esiste ancora nessun admin.
 * Dopo l'uso (o se esiste già un admin) si cancella da sola.
 */

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$id = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$nome = $_SESSION['tecnico_nome'] ?? $_SESSION['nome'] ?? '';
$esito = '';
$fatto = false;

$admin = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato = 1")->fetchColumn();

if ($admin > 0) {
    $esito = 'Esiste già un amministratore: questa pagina non serve più e viene eliminata.';
    @unlink(__FILE__);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $id > 0) {
    $upd = $pdo->prepare("UPDATE tecnici SET abilitato = 1 WHERE id = :id");
    $upd->execute([':id' => $id]);
    $_SESSION['is_admin'] = 1;
    $fatto = true;
    $esito = 'Fatto: ora sei amministratore. Questa pagina è stata eliminata.';
    @unlink(__FILE__);
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Primo amministratore</title>
<style>
body{font-family:system-ui,Arial,sans-serif;background:#f4f6f9;display:flex;justify-content:center;padding:40px}
.box{background:#fff;border-radius:14px;padding:28px;max-width:460px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
button{background:#0d3b66;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-size:15px;cursor:pointer}
</style>
</head>
<body>
<div class="box">
    <h3>Imposta primo amministratore</h3>
    <?php if ($esito): ?>
        <p><?= htmlspecialchars($esito, ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($fatto): ?><p><a href="gestione_menu.php">Vai a Gestione Permessi</a></p><?php endif; ?>
    <?php else: ?>
        <p>Nel database non c'è nessun amministratore.<br>
        Vuoi rendere admin l'utente <strong><?= htmlspecialchars((string)$nome, ENT_QUOTES, 'UTF-8') ?></strong> (ID <?= $id ?>)?</p>
        <form method="post"><button type="submit">Sì, rendimi amministratore</button></form>
    <?php endif; ?>
</div>
</body>
</html>

<?php
declare(strict_types=1);
session_start();
$sessionIdLogout = session_id();
$tecnicoIdLogout = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
require __DIR__ . '/db.php';
if ($sessionIdLogout !== '') {
    try {
        $pdoOut = new PDO('sqlite:' . ($dbPathPrincipale ?? $dbPath));
        $pdoOut->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Cancella SOLO questa sessione / questo browser, non tutti i browser dello stesso tecnico
        $pdoOut->prepare("DELETE FROM presenza_sessioni WHERE session_id = :sid")->execute([':sid' => $sessionIdLogout]);
        $pdoOut = null;
    } catch (Throwable $e) { error_log('logout presenza sessione: ' . $e->getMessage()); }
}
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
}
session_destroy();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Location: login.php?logout=1');
exit;

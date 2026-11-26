<?php
declare(strict_types=1);
session_start();
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
$pdoOut = new PDO('sqlite:' . $dbPathPrincipale);
$pdoOut->prepare("DELETE FROM presenza_tecnici WHERE tecnico_id = :id")
  ->execute([':id' => $_SESSION['tecnico_id']]);
session_destroy();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Location: login.php?logout=1');
exit;

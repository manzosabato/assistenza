<?php
$db = new PDO('sqlite:assistenza.db');
if (isset($_GET['id'])) {
    $db->prepare("UPDATE asset SET appuntamento = 1 WHERE id = ?")->execute([$_GET['id']]);
}
header("Location: form_asset.php?cal=1");
?>
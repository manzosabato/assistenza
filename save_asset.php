<?php require 'db.php';
$fields = [$_POST['codice'], $_POST['descrizione'], $_POST['matricola'], $_POST['data_installazione'], $_POST['data_revisione'], $_POST['marca'], $_POST['modello']];
if (!empty($_POST['id'])) {
    $fields[] = $_POST['id'];
    $pdo->prepare("UPDATE asset SET codice=?, descrizione=?, matricola=?, data_installazione=?, data_revisione=?, marca=?, modello=? WHERE id=?")->execute($fields);
} else {
    array_unshift($fields, $_POST['cliente_id']);
    $pdo->prepare("INSERT INTO asset (cliente_id, codice, descrizione, matricola, data_installazione, data_revisione, marca, modello) VALUES (?,?,?,?,?,?,?,?)")->execute($fields);
}
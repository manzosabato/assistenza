<?php
// Connessione al database
$dbFile = 'assistenza.db';

try {
    $pdo = new PDO("sqlite:" . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Esegui il comando per eliminare tutti i record
    $pdo->exec("DELETE FROM clienti");

    // Facoltativo: resetta l'autoincremento (se la tabella è gestita da SQLite)
    // $pdo->exec("DELETE FROM sqlite_sequence WHERE name='clienti'");

    echo "Tutti i clienti sono stati eliminati correttamente dal database.";

} catch (Exception $e) {
    echo "Errore durante l'eliminazione: " . $e->getMessage();
}
?>
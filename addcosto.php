<?php
require 'db.php'; // Il tuo file di connessione al database

try {
    // Esecuzione dell'ALTER TABLE per aggiungere la colonna costo
    $pdo->exec("ALTER TABLE interventi ADD COLUMN costo REAL DEFAULT 0.0;");
    echo "✅ Colonna 'costo' aggiunta con successo alla tabella 'interventi'.";
} catch (PDOException $e) {
    echo "❌ Errore durante l'aggiunta della colonna: " . $e->getMessage();
}
?>
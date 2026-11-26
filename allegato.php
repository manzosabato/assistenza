<?php
require 'db.php'; // Assicurati che il file db.php contenga la connessione $pdo

try {
    // Esecuzione dell'ALTER TABLE
    // TEXT è un tipo di dato flessibile adatto a contenere il percorso del file
    $sql = "ALTER TABLE interventi ADD COLUMN allegato_path TEXT";
    
    $pdo->exec($sql);
    
    echo "Il campo 'allegato_path' è stato aggiunto correttamente alla tabella 'interventi'.";
    
} catch (PDOException $e) {
    // Verifica se l'errore è dovuto al fatto che la colonna esiste già
    if (strpos($e->getMessage(), 'duplicate column name') !== false) {
        echo "Attenzione: La colonna 'allegato_path' esiste già nella tabella.";
    } else {
        echo "Errore durante l'esecuzione: " . $e->getMessage();
    }
}
?>
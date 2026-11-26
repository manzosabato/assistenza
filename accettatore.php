<?php
// Assicurati di aver incluso il file di connessione al database
require 'db.php'; 

try {
    // Il comando per aggiungere la colonna
    // Aggiungiamo 'accettatore' come colonna di tipo TEXT che può contenere NULL
    $sql = "ALTER TABLE interventi ADD COLUMN accettatore TEXT";
    
    // Esecuzione della query
    $pdo->exec($sql);
    
    echo "Tabella 'interventi' aggiornata con successo: campo 'accettatore' aggiunto.";
    
} catch (PDOException $e) {
    // Se la colonna esiste già, SQLite restituirà un errore. 
    // Questo blocco gestisce l'errore in modo silenzioso o informativo.
    if (strpos($e->getMessage(), 'duplicate column name') !== false) {
        echo "La colonna 'accettatore' esiste già nella tabella.";
    } else {
        echo "Errore durante l'aggiornamento della tabella: " . $e->getMessage();
    }
}
?>
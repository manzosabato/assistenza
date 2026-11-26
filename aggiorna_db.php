<?php
header('Content-Type: text/html; charset=utf-8');
require 'db.php'; // Usa la tua connessione esistente

try {
    // Esegue la query per aggiungere la colonna
    $sql = "ALTER TABLE clienti ADD COLUMN conto VARCHAR(100) DEFAULT NULL";
    $pdo->exec($sql);
    
    echo "<h2 style='color:green;'>Completato! La colonna 'conto' è stata aggiunta con successo.</h2>";
    echo "<p>Adesso puoi eliminare questo file dal server per sicurezza.</p>";
} catch (PDOException $e) {
    echo "<h2 style='color:red;'>Errore durante l'aggiornamento:</h2>";
    echo "<p>" . $e->getMessage() . "</p>";
}
?>
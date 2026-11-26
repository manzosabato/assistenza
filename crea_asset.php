<?php
// Nome del file database
$db_file = 'assistenza.db';

try {
    // Connessione al database SQLite
    $pdo = new PDO("sqlite:" . $db_file);
    
    // Imposta l'errore in modalità eccezione per gestire i problemi
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // 1. Cancellazione della tabella se esiste già
    $pdo->exec("DROP TABLE IF EXISTS asset");
    echo "Tabella 'asset' eliminata (se esistente).<br>";

    // 2. Query per creare la tabella asset
    $sql = "CREATE TABLE asset (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cliente_id INTEGER,
                codice TEXT,
                descrizione TEXT,
                matricola TEXT,
                data_installazione DATE,
                data_revisione DATE,
                marca TEXT,
                modello TEXT,
                FOREIGN KEY (cliente_id) REFERENCES clienti(id)
            )";

    // Esecuzione della query
    $pdo->exec($sql);

    echo "Tabella 'asset' creata con successo.";

} catch (PDOException $e) {
    // Gestione errori
    echo "Errore durante l'operazione sul database: " . $e->getMessage();
}
?>
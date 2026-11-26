<?php
// Assicurati che il file db.php contenga la connessione $pdo
require 'db.php'; 

try {
    $pdo->beginTransaction();

    // 1. Rinomina la tabella esistente per creare un backup temporaneo
    $pdo->exec("ALTER TABLE asset RENAME TO asset_old");

    // 2. Crea la nuova tabella con la struttura aggiornata e il campo 'garanzia'
    $pdo->exec("CREATE TABLE asset (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cliente_id INTEGER,
        codice TEXT,
        descrizione TEXT,
        matricola TEXT,
        data_installazione DATE,
        data_revisione DATE,
        garanzia DATE,
        FOREIGN KEY (cliente_id) REFERENCES clienti(id)
    )");

    // 3. Trasferisci i dati dalla vecchia tabella alla nuova
    // (escludendo il nuovo campo che sarà inizialmente vuoto)
    $pdo->exec("INSERT INTO asset (id, cliente_id, codice, descrizione, matricola, data_installazione, data_revisione)
                SELECT id, cliente_id, codice, descrizione, matricola, data_installazione, data_revisione FROM asset_old");

    // 4. Elimina la tabella temporanea
    $pdo->exec("DROP TABLE asset_old");

    $pdo->commit();
    echo "Tabella 'asset' aggiornata correttamente con il campo 'garanzia'.";
} catch (Exception $e) {
    $pdo->rollBack();
    echo "Errore durante la migrazione: " . $e->getMessage();
}
?>
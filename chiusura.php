<?php
// Nome del file del database
$db_file = 'assistenza.db';

try {
    // Connessione al database SQLite
    $pdo = new PDO("sqlite:" . $db_file);
    
    // Imposta la modalità di errore di PDO per lanciare eccezioni
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Disabilita temporaneamente i vincoli di chiave esterna per la ristrutturazione
    $pdo->exec("PRAGMA foreign_keys = OFF;");

    // Avvia una transazione per garantire l'integrità dei dati
    $pdo->beginTransaction();

    // 1. Rinomina la tabella esistente in una temporanea
    $pdo->exec("ALTER TABLE interventi RENAME TO interventi_old");

    // 2. Crea la nuova tabella interventi includendo correttamente il DEFAULT CURRENT_TIMESTAMP
    $pdo->exec("CREATE TABLE interventi (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cliente_id INTEGER,
        tecnico_id INTEGER,
        servizio_id INTEGER,
        tipo_id INTEGER,
        data_intervento DATETIME DEFAULT CURRENT_TIMESTAMP,
        risolto INTEGER DEFAULT 0,
        da_fatturare INTEGER DEFAULT 0,
        ore_da_fatturare REAL DEFAULT 0.0,
        costo REAL DEFAULT 0.0,
        note TEXT,
        accettatore TEXT,
        allegato_path TEXT,
        FOREIGN KEY (cliente_id) REFERENCES clienti(id),
        FOREIGN KEY (tecnico_id) REFERENCES tecnici(id),
        FOREIGN KEY (servizio_id) REFERENCES servizi(id),
        FOREIGN KEY (tipo_id) REFERENCES tipi_intervento(id)
    )");

    // 3. Copia tutti i dati preesistenti dalla vecchia tabella alla nuova
    $pdo->exec("INSERT INTO interventi (id, cliente_id, tecnico_id, servizio_id, tipo_id, risolto, da_fatturare, ore_da_fatturare, costo, note, accettatore, allegato_path)
                SELECT id, cliente_id, tecnico_id, servizio_id, tipo_id, risolto, da_fatturare, ore_da_fatturare, costo, note, accettatore, allegato_path 
                FROM interventi_old");

    // 4. Rimuovi la vecchia tabella temporanea
    $pdo->exec("DROP TABLE interventi_old");

    // Conferma tutte le operazioni
    $pdo->commit();

    // Ripristina i vincoli di chiave esterna
    $pdo->exec("PRAGMA foreign_keys = ON;");
    
    echo "Modifica applicata con successo: la colonna 'data_intervento' è stata inserita tramite migrazione sicura.\n";

} catch (PDOException $e) {
    // In caso di errore, annulla la transazione se attiva
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Assicura il ripristino delle chiavi esterne anche in caso di fallimento
    if (isset($pdo)) {
        $pdo->exec("PRAGMA foreign_keys = ON;");
    }
    
    echo "Errore durante l'operazione sul database: " . $e->getMessage() . "\n";
}
?>
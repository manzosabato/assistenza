<?php
// Configurazione del percorso del file di database SQLite
$db_file = __DIR__ . '/assistenza.db';
$nuovo_db = !file_exists($db_file);

try {
    // Connessione al database SQLite via PDO
    $pdo = new PDO("sqlite:" . $db_file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // ABILITAZIONE DELLE FOREIGN KEY
    $pdo->exec("PRAGMA foreign_keys = ON;");

    if ($nuovo_db) {
        // Creazione struttura completa per nuovo database
        $pdo->exec("
            CREATE TABLE clienti (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ragione_sociale TEXT NOT NULL,
                partita_iva TEXT,
                codice_fiscale TEXT,
                conto TEXT,
                indirizzo TEXT,
                citta TEXT,
                provincia TEXT,
                cap TEXT,
                mappa TEXT,
                telefono TEXT,
                email TEXT
            );
            
            CREATE TABLE tecnici (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL
            );

            CREATE TABLE servizi (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome_servizio TEXT NOT NULL
            );

            CREATE TABLE tipi_intervento (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL
            );

            CREATE TABLE interventi (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cliente_id INTEGER,
                tecnico_id INTEGER,
                servizio_id INTEGER,
                tipo_id INTEGER,
                data_intervento DATETIME DEFAULT CURRENT_TIMESTAMP,
                risolto INTEGER DEFAULT 0,
                da_fatturare INTEGER DEFAULT 0,
                ore_da_fatturare REAL DEFAULT 0.0,
                note TEXT,
                FOREIGN KEY (cliente_id) REFERENCES clienti(id),
                FOREIGN KEY (tecnico_id) REFERENCES tecnici(id),
                FOREIGN KEY (servizio_id) REFERENCES servizi(id),
                FOREIGN KEY (tipo_id) REFERENCES tipi_intervento(id)
            );
        ");

        $pdo->exec("
            INSERT INTO tecnici (nome) VALUES ('Tecnico Interno 1'), ('Tecnico Interno 2');
            INSERT INTO servizi (nome_servizio) VALUES ('Assistenza Software'), ('Manutenzione Hardware'), ('Configurazione Rete');
            INSERT INTO tipi_intervento (tipo) VALUES ('Presso Cliente'), ('Da Remoto'), ('In Laboratorio');
        ");
    } else {
        // AGGIORNAMENTI DI SCHEMA SICURI
        // Recuperiamo le colonne esistenti nella tabella clienti
        $colonne_clienti = array_column($pdo->query("PRAGMA table_info(clienti)")->fetchAll(), 'name');
        
        // Array con le nuove colonne da aggiungere
        $nuove_colonne = ['citta', 'provincia', 'cap', 'mappa'];
        
        foreach ($nuove_colonne as $colonna) {
            if (!in_array($colonna, $colonne_clienti)) {
                $pdo->exec("ALTER TABLE clienti ADD COLUMN $colonna TEXT;");
            }
        }

        // Manteniamo anche gli aggiornamenti precedenti per sicurezza
        $colonne_interventi = array_column($pdo->query("PRAGMA table_info(interventi)")->fetchAll(), 'name');
        if (!in_array('da_fatturare', $colonne_interventi)) $pdo->exec("ALTER TABLE interventi ADD COLUMN da_fatturare INTEGER DEFAULT 0;");
        if (!in_array('ore_da_fatturare', $colonne_interventi)) $pdo->exec("ALTER TABLE interventi ADD COLUMN ore_da_fatturare REAL DEFAULT 0.0;");
    }

} catch (PDOException $e) {
    die("Errore critico di database: " . $e->getMessage());
}
?>
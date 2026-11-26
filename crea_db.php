<?php
// crea_db.php generato da crea_assistenza_vuoto.php il 06/10/2026 13:48:53
$db_file = __DIR__ . '/assistenza_vuoto.db';
if(file_exists($db_file)) unlink($db_file);
$pdo = new PDO("sqlite:".$db_file);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE articoli (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            codice VARCHAR(20) NOT NULL UNIQUE CHECK(length(codice) <= 20),
            descrizione VARCHAR(80) NOT NULL CHECK(length(descrizione) <= 80),
            costo REAL NOT NULL DEFAULT 0.000 CHECK(costo >= 0),
            listino REAL NOT NULL DEFAULT 0.000 CHECK(listino >= 0),
            um VARCHAR(3) NOT NULL DEFAULT \'PZ\' CHECK(length(um) <= 3),
            iva INTEGER NOT NULL DEFAULT 22 CHECK(iva >= 0 AND iva <= 999),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
$pdo->exec("CREATE TABLE asset (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cliente_id INTEGER,
            codice TEXT,
            descrizione TEXT,
            matricola TEXT,
            data_installazione DATE,
            data_revisione DATE,
            marca TEXT,
            modello TEXT,
            appuntamento INTEGER DEFAULT 0,
            note TEXT,
            Link TEXT,
            garanzia DATE, attivo INTEGER DEFAULT 1,
            FOREIGN KEY (cliente_id) REFERENCES clienti(id)
        )");
$pdo->exec("CREATE TABLE clienti (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ragione_sociale TEXT NOT NULL,
            partita_iva TEXT UNIQUE,
            codice_fiscale TEXT,
            codice TEXT,
            indirizzo TEXT,
            telefono TEXT,
            email TEXT,
            citta TEXT,
            cap TEXT,
            mappa TEXT,
            provincia TEXT 
        )");
$pdo->exec("CREATE TABLE interventi (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cliente_id INTEGER,
            tecnico_id INTEGER,
            servizio_id INTEGER,
			accettatore INTEGER,
            tipo_id INTEGER,
			allegato_path TEXT,
            data_intervento DATETIME DEFAULT CURRENT_TIMESTAMP,
            risolto INTEGER DEFAULT 0,
            da_fatturare INTEGER DEFAULT 0,
            ore_da_fatturare REAL DEFAULT 0.0,
            costo REAL DEFAULT 0.0,
            note TEXT, data_chiusura DATETIME,
            FOREIGN KEY (cliente_id) REFERENCES clienti(id),
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id),
            FOREIGN KEY (servizio_id) REFERENCES servizi(id),
            FOREIGN KEY (tipo_id) REFERENCES tipi_intervento(id)
        )");
$pdo->exec("CREATE TABLE servizi (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome_servizio TEXT NOT NULL
        )");
$pdo->exec("CREATE TABLE tecnici (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL
        )");
$pdo->exec("CREATE TABLE tipi_intervento (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tipo TEXT NOT NULL
        )");
$pdo->exec("CREATE INDEX idx_articoli_codice ON articoli(codice)");
$pdo->exec("CREATE UNIQUE INDEX idx_articoli_codice_unique ON articoli(codice)");
$pdo->exec("CREATE INDEX idx_articoli_descrizione ON articoli(descrizione)");
$pdo->exec("CREATE INDEX idx_clienti_codice ON clienti(codice)");
$pdo->exec("CREATE INDEX idx_interventi_data ON interventi(data_intervento DESC)");
$pdo->exec("CREATE INDEX idx_interventi_risolto ON interventi(risolto)");
$pdo->exec("CREATE UNIQUE INDEX idx_piva ON clienti(partita_iva)");

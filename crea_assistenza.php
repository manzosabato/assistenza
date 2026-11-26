<?php
declare(strict_types=1);

// File generato automaticamente da genera_creazione.php il 16/11/2026 12:44:00
// Crea assistenza.db VUOTO con la stessa struttura di D:\inetpub\webs\softlinesrlcloud/App_Data/test/assistenza.db (senza dati)
// Origine schema: D:\inetpub\webs\softlinesrlcloud/App_Data/test/assistenza.db

function creaDatabaseVuoto(string $percorsoDb): void {
    if (file_exists($percorsoDb)) {
        unlink($percorsoDb);
    }

    $pdo = new PDO('sqlite:' . $percorsoDb, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $pdo->exec('PRAGMA encoding = "UTF-8";');
    $pdo->exec('PRAGMA foreign_keys = OFF;');
    $pdo->beginTransaction();
    try {
        // table: articoli
        $pdo->exec('CREATE TABLE articoli (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            codice VARCHAR(20) NOT NULL UNIQUE CHECK(length(codice) <= 20),
            descrizione VARCHAR(80) NOT NULL CHECK(length(descrizione) <= 80),
            costo REAL NOT NULL DEFAULT 0.000 CHECK(costo >= 0),
            listino REAL NOT NULL DEFAULT 0.000 CHECK(listino >= 0),
            um VARCHAR(3) NOT NULL DEFAULT \'PZ\' CHECK(length(um) <= 3),
            iva INTEGER NOT NULL DEFAULT 22 CHECK(iva >= 0 AND iva <= 999),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );');
        // table: asset
        $pdo->exec('CREATE TABLE asset (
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
            garanzia DATE, attivo INTEGER DEFAULT 1, periodicita VARCHAR(2) CHECK (periodicita IS NULL OR periodicita = \'\' OR (length(periodicita) <= 2 AND periodicita GLOB \'[0-9]*\')),
            FOREIGN KEY (cliente_id) REFERENCES clienti(id)
        );');
        // table: clienti
        $pdo->exec('CREATE TABLE clienti (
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
        );');
        // table: interventi
        $pdo->exec('CREATE TABLE interventi (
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
        );');
        // table: interventi_asset
        $pdo->exec('CREATE TABLE interventi_asset (
            intervento_id INTEGER NOT NULL,
            asset_id INTEGER NOT NULL,
            PRIMARY KEY (intervento_id, asset_id),
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (asset_id) REFERENCES asset(id) ON DELETE CASCADE
        );');
        // table: interventi_chat
        $pdo->exec('CREATE TABLE interventi_chat (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            intervento_id INTEGER NOT NULL,
            data_messaggio DATETIME DEFAULT CURRENT_TIMESTAMP,
            tecnico_id INTEGER,
            messaggio TEXT NOT NULL,
            tipo TEXT DEFAULT \'nota\' CHECK(tipo IN (\'nota\',\'problema\',\'soluzione\',\'richiesta\',\'aggiornamento\',\'info\')),
            priorita TEXT DEFAULT \'normale\' CHECK(priorita IN (\'bassa\',\'normale\',\'alta\',\'urgente\')),
            allegato_path TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE SET NULL
        );');
        // table: interventi_edit_lock
        $pdo->exec('CREATE TABLE interventi_edit_lock (
        id_intervento INTEGER PRIMARY KEY,
        session_id TEXT NOT NULL,
        ip TEXT,
        user_label TEXT,
        locked_at DATETIME NOT NULL DEFAULT (datetime(\'now\',\'localtime\'))
    );');
        // table: interventi_locks
        $pdo->exec('CREATE TABLE interventi_locks (
            id_intervento INTEGER PRIMARY KEY,
            lock_token TEXT NOT NULL,
            session_id TEXT NOT NULL,
            pagina TEXT NOT NULL,
            ip TEXT,
            user_agent TEXT,
            locked_at TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            heartbeat_at TEXT NOT NULL
        );');
        // table: menu_permessi
        $pdo->exec('CREATE TABLE menu_permessi (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tecnico_id INTEGER NOT NULL,
            voce TEXT NOT NULL,
            abilitato_mobile INTEGER DEFAULT 1 CHECK(abilitato_mobile IN (0,1)),
            abilitato_desktop INTEGER DEFAULT 1 CHECK(abilitato_desktop IN (0,1)),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE CASCADE,
            UNIQUE(tecnico_id, voce)
        );');
        // table: notifiche_chat
        $pdo->exec('CREATE TABLE notifiche_chat (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tecnico_id INTEGER NOT NULL,
            intervento_id INTEGER NOT NULL,
            chat_id INTEGER,
            mittente_id INTEGER,
            messaggio TEXT,
            letto INTEGER DEFAULT 0 CHECK(letto IN (0,1)),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE CASCADE,
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (chat_id) REFERENCES interventi_chat(id) ON DELETE CASCADE,
            FOREIGN KEY (mittente_id) REFERENCES tecnici(id) ON DELETE SET NULL
        );');
        // table: password_reset_tokens
        $pdo->exec('CREATE TABLE password_reset_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, tecnico_id INTEGER NOT NULL, token_hash TEXT NOT NULL, scadenza INTEGER NOT NULL, usato INTEGER DEFAULT 0, creato_il INTEGER NOT NULL);');
        // table: presenza_sessioni
        $pdo->exec('CREATE TABLE presenza_sessioni (
                session_id TEXT PRIMARY KEY,
                tecnico_id INTEGER,
                nome TEXT,
                username TEXT,
                login_time TEXT,
                last_activity INTEGER,
                pagina_corrente TEXT,
                menu TEXT,
                ip TEXT,
                user_agent TEXT
            );');
        // table: presenza_tecnici
        $pdo->exec('CREATE TABLE presenza_tecnici (
                tecnico_id INTEGER PRIMARY KEY,
                nome TEXT,
                username TEXT,
                login_time TEXT,
                last_activity INTEGER,
                pagina_corrente TEXT,
                menu TEXT,
                ip TEXT,
                user_agent TEXT
            );');
        // table: servizi
        $pdo->exec('CREATE TABLE servizi (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome_servizio TEXT NOT NULL
        );');
        // table: sessioni_bloccate
        $pdo->exec('CREATE TABLE sessioni_bloccate (session_id TEXT PRIMARY KEY, tecnico_id INTEGER, bloccato_da INTEGER, motivo TEXT, bloccato_il TEXT);');
        // table: tecnici
        $pdo->exec('CREATE TABLE tecnici (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL
        , email TEXT, telefono VARCHAR(15), avvio VARCHAR(30), password TEXT, libero VARCHAR(30), abilitato INTEGER DEFAULT 0);');
        // table: tipi_intervento
        $pdo->exec('CREATE TABLE tipi_intervento (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tipo TEXT NOT NULL
        );');
        // index: idx_articoli_codice
        $pdo->exec('CREATE INDEX idx_articoli_codice ON articoli(codice);');
        // index: idx_articoli_codice_unique
        $pdo->exec('CREATE UNIQUE INDEX idx_articoli_codice_unique ON articoli(codice);');
        // index: idx_articoli_descrizione
        $pdo->exec('CREATE INDEX idx_articoli_descrizione ON articoli(descrizione);');
        // index: idx_chat_intervento
        $pdo->exec('CREATE INDEX idx_chat_intervento ON interventi_chat(intervento_id, data_messaggio DESC);');
        // index: idx_chat_tecnico
        $pdo->exec('CREATE INDEX idx_chat_tecnico ON interventi_chat(tecnico_id);');
        // index: idx_clienti_codice
        $pdo->exec('CREATE INDEX idx_clienti_codice ON clienti(codice);');
        // index: idx_edit_lock_session
        $pdo->exec('CREATE INDEX idx_edit_lock_session ON interventi_edit_lock(session_id);');
        // index: idx_interventi_asset_asset
        $pdo->exec('CREATE INDEX idx_interventi_asset_asset ON interventi_asset(asset_id);');
        // index: idx_interventi_asset_intervento
        $pdo->exec('CREATE INDEX idx_interventi_asset_intervento ON interventi_asset(intervento_id);');
        // index: idx_interventi_data
        $pdo->exec('CREATE INDEX idx_interventi_data ON interventi(data_intervento DESC);');
        // index: idx_interventi_risolto
        $pdo->exec('CREATE INDEX idx_interventi_risolto ON interventi(risolto);');
        // index: idx_locks_expires
        $pdo->exec('CREATE INDEX idx_locks_expires ON interventi_locks(expires_at);');
        // index: idx_locks_session
        $pdo->exec('CREATE INDEX idx_locks_session ON interventi_locks(session_id);');
        // index: idx_menu_permessi_tecnico
        $pdo->exec('CREATE INDEX idx_menu_permessi_tecnico ON menu_permessi(tecnico_id);');
        // index: idx_menu_permessi_voce
        $pdo->exec('CREATE INDEX idx_menu_permessi_voce ON menu_permessi(voce);');
        // index: idx_notifiche_intervento
        $pdo->exec('CREATE INDEX idx_notifiche_intervento ON notifiche_chat(intervento_id);');
        // index: idx_notifiche_tecnico_letto
        $pdo->exec('CREATE INDEX idx_notifiche_tecnico_letto ON notifiche_chat(tecnico_id, letto, created_at DESC);');
        // index: idx_piva
        $pdo->exec('CREATE UNIQUE INDEX idx_piva ON clienti(partita_iva);');
        // index: idx_reset_token
        $pdo->exec('CREATE INDEX idx_reset_token ON password_reset_tokens(token_hash);');
        $pdo->exec('PRAGMA user_version = 0;');
        $pdo->exec('PRAGMA application_id = 0;');
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $pdo->exec('PRAGMA foreign_keys = ON;');
    echo "Database vuoto creato: " . $percorsoDb . PHP_EOL;
}

// Esecuzione automatica se aperto direttamente (CLI o WEB)
$esegui = false;
$destinazione = 'D:\\inetpub\\webs\\softlinesrlcloud/App_Data/test\\assistenza_vuoto.db';
if (PHP_SAPI === 'cli') {
    $esegui = (basename(__FILE__) === basename($_SERVER['argv'][0] ?? ''));
    if (!empty($_SERVER['argv'][1])) { $destinazione = $_SERVER['argv'][1]; }
} else {
    $esegui = (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (!empty($_GET['out'])) { $destinazione = dirname(__FILE__) . DIRECTORY_SEPARATOR . basename($_GET['out']); }
}
if ($esegui) {
    try {
        creaDatabaseVuoto($destinazione);
    } catch (Throwable $e) {
        echo "Errore: " . $e->getMessage() . PHP_EOL;
    }
}

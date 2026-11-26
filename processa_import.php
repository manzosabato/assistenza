<?php
declare(strict_types=1);
// =========================================================
// processa_import.php
// Prima faceva: $pdo = new PDO("sqlite:" . 'assistenza.db');
// Cioe' apriva un file assistenza.db nella cartella corrente,
// diverso da quello che usa db.php.
// Se quel file non esisteva, SQLite lo creava vuoto, senza tabelle,
// e poi falliva con: no such table: main.clienti
// Ora: prende $pdo e $dbPath SOLO da db.php, come leggi_database.php.
//
// LOGICA IMPORT (chiave = partita_iva):
// - se la partita_iva esiste gia -> UPDATE di TUTTI gli altri campi
// - se la partita_iva non esiste -> INSERT di tutta la riga
// =========================================================
require __DIR__ . '/db.php'; // deve definire $pdo e $dbPath

// Mostra da dove sta leggendo, come in leggi_database.php
$percorsoDB = $dbPath ?? $dbPathPrincipale ?? null;
$dirDB = $percorsoDB ? dirname($percorsoDB) : '(non definito)';
$fileDB = $percorsoDB ? basename($percorsoDB) : '';
echo "Database letto da: <b>" . htmlspecialchars($dirDB) . "</b><br>File: <b>" . htmlspecialchars($fileDB) . "</b><br><br>";

$fileCsv = __DIR__ . '/clienti.csv';

try {
    // Crea la tabella se manca, altrimenti l'INSERT fallisce con no such table
    $pdo->exec("CREATE TABLE IF NOT EXISTS clienti (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        codice TEXT,
        ragione_sociale TEXT,
        partita_iva TEXT,
        codice_fiscale TEXT,
        cap TEXT,
        citta TEXT,
        provincia TEXT,
        indirizzo TEXT,
        email TEXT,
        telefono TEXT,
        mappa TEXT
    )");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_piva ON clienti(partita_iva)");

    if (!is_file($fileCsv)) {
        die("❌ File non trovato: " . htmlspecialchars($fileCsv) . " - metti clienti.csv nella stessa cartella di processa_import.php");
    }

    if (($handle = fopen($fileCsv, "r")) !== FALSE) {
        // Se la partita_iva esiste -> aggiorna TUTTI gli altri campi.
        // La partita_iva stessa non si aggiorna: e' la chiave, quindi e' gia' uguale.
        $sql = "INSERT INTO clienti (codice, ragione_sociale, partita_iva, codice_fiscale, cap, citta, provincia, indirizzo, email, telefono, mappa)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(partita_iva) DO UPDATE SET
                    codice=excluded.codice,
                    ragione_sociale=excluded.ragione_sociale,
                    codice_fiscale=excluded.codice_fiscale,
                    cap=excluded.cap,
                    citta=excluded.citta,
                    provincia=excluded.provincia,
                    indirizzo=excluded.indirizzo,
                    email=excluded.email,
                    telefono=excluded.telefono,
                    mappa=excluded.mappa";
        $stmt = $pdo->prepare($sql);
        // Serve solo per contare inseriti vs aggiornati nel messaggio finale
        $stmtEsiste = $pdo->prepare("SELECT 1 FROM clienti WHERE partita_iva = ? LIMIT 1");

        $inseriti = 0;
        $aggiornati = 0;
        $saltati = 0;
        $righeSaltate = []; // righe saltate mostrate a video alla fine
        $rigaCsv = 0; // numero riga fisica nel file CSV (1 = prima riga)

        $pdo->beginTransaction();
        while (($data = fgetcsv($handle, 4000, ";")) !== FALSE) {
            $rigaCsv++;
            // Righe con meno di 11 colonne: completa con stringhe vuote,
            // altrimenti execute() fallirebbe per numero di parametri.
            $data = array_pad($data, 11, '');
            $data = array_map(static fn($v) => trim((string)$v), $data);
            // Togli eventuale BOM (Excel) dalla prima cella
            $data[0] = ltrim($data[0], "\xEF\xBB\xBF");

            // Salta la riga di intestazione, se il CSV ce l'ha:
            // codice;ragione_sociale;partita_iva;...
            if (strtolower($data[0]) === 'codice' && strtolower($data[2]) === 'partita_iva') {
                continue;
            }

            // Senza partita_iva non si puo' decidere se aggiornare o inserire:
            // la riga si salta, per non unire piu' clienti diversi in uno solo.
            // Stesso discorso se manca la ragione sociale.
            if ($data[2] === '' || $data[1] === '') {
                $saltati++;
                // Mostra la riga saltata a video: numero riga CSV, motivo e contenuto
                if ($data[2] === '' && $data[1] === '') {
                    $motivo = 'Manca partita_iva e ragione_sociale';
                } elseif ($data[2] === '') {
                    $motivo = 'Manca partita_iva';
                } else {
                    $motivo = 'Manca ragione_sociale';
                }
                $righeSaltate[] = ['riga' => $rigaCsv, 'motivo' => $motivo, 'dati' => $data];
                continue;
            }

            $stmtEsiste->execute([$data[2]]);
            $esiste = $stmtEsiste->fetchColumn() !== false;
            $stmtEsiste->closeCursor();

            $stmt->execute($data);
            if ($esiste) {
                $aggiornati++;
            } else {
                $inseriti++;
            }
        }
        $pdo->commit();
        fclose($handle);
        echo "✅ Completato! $inseriti nuovi inseriti, $aggiornati aggiornati, $saltati saltati (senza partita IVA o ragione sociale) nel DB di: " . htmlspecialchars($dirDB);
        if (!empty($righeSaltate)) {
            echo "<br><br><div style=\"background:#fef3c7;border:1px solid #f59e0b;border-radius:10px;padding:14px 16px;max-width:100%;overflow-x:auto\">";
            echo "<b style=\"font-size:16px\">⚠️ Righe saltate mostrate a video: " . count($righeSaltate) . "</b><br>";
            echo "<span style=\"color:#92400e\">Queste righe NON sono state salvate. Controlla il motivo, correggi il CSV e reimporta.</span>";
            echo "<table style=\"border-collapse:collapse;width:100%;margin-top:12px;font-size:13px;background:#fff\">";
            echo "<tr style=\"background:#f59e0b;color:#fff\"><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Riga CSV</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Motivo</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Codice</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Ragione sociale</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Partita IVA</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Codice fiscale</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">CAP</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Citta</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Provincia</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Indirizzo</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Email</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Telefono</th><th style=\"border:1px solid #d1d5db;padding:6px;text-align:left\">Mappa</th></tr>";
            foreach ($righeSaltate as $rs) {
                $d = array_pad($rs['dati'], 11, '');
                echo "<tr style=\"background:#fef3c7\">";
                echo "<td style=\"border:1px solid #d1d5db;padding:6px;text-align:center;font-weight:700\">" . (int)$rs['riga'] . "</td>";
                echo "<td style=\"border:1px solid #d1d5db;padding:6px;color:#92400e;font-weight:700;white-space:nowrap\">" . htmlspecialchars($rs['motivo']) . "</td>";
                for ($c = 0; $c < 11; $c++) {
                    echo "<td style=\"border:1px solid #d1d5db;padding:6px\">" . htmlspecialchars((string)($d[$c] ?? '')) . "</td>";
                }
                echo "</tr>";
            }
            echo "</table></div>";
        }
    }
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "❌ Errore: " . $e->getMessage();
}

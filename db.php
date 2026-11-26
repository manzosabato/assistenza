<?php
declare(strict_types=1);

// =========================================================
// db.php - SISTEMATO SICURO + CONSULTAZIONE BACKUP
// Unico punto dove si decide dove sta assistenza.db.
// Tutti gli altri file fanno require db.php e usano $pdo,
// quindi basta cambiare QUI, non in ogni file.
// FIX CONSULTAZIONE: prima db.php ignorava $_SESSION['db_in_uso'],
// quindi gestione_db.php mostrava il banner MODALITA BACKUP ATTIVA
// ma dashboard, clienti, report ecc. leggevano sempre il DB originale.
// Ora db.php rispetta la sessione se valida, altrimenti usa il principale.
// =========================================================

// 1) Se apri db.php diretto da browser, non mostrare niente
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'db.php' && basename($_SERVER['PHP_SELF'] ?? '') === 'db.php') {
    header('Location: login.php');
    exit;
}

// 2) Dove sta il DB PRINCIPALE - prova in ordine, dal piu sicuro al meno sicuro
$candidati = [
    dirname(__DIR__) . '/App_Data/test/assistenza.db',
    __DIR__ . '/data/assistenza.db',
    __DIR__ . '/assistenza.db',
];

$dbPathPrincipale = null;
foreach ($candidati as $c) {
    if (is_file($c)) {
        $dbPathPrincipale = $c;
        break;
    }
}

// Se non trovi nessun DB, non mostrare il percorso completo
if ($dbPathPrincipale === null) {
    http_response_code(500);
    die('Database non trovato. Spostare assistenza.db in /data/ e controllare db.php');
}

// 3) CONSULTAZIONE: se c'e $_SESSION['db_in_uso'] valido, usa quello, altrimenti il principale
// Valido = file .db esistente, dentro /data/ o /data/Backup/ o dentro TEST/Backup/ (vecchi backup non ancora spostati)
// o uguale a /data/storico.db. Qualsiasi altro percorso viene scartato e la sessione pulita.
$dbPath = $dbPathPrincipale;
$inConsultazione = false;
if (session_status() === PHP_SESSION_NONE) { @session_start(); }
$dbInUsoRaw = $_SESSION['db_in_uso'] ?? null;
if (is_string($dbInUsoRaw) && $dbInUsoRaw !== '') {
    $nomeInUso = basename($dbInUsoRaw);
    if (strtolower(pathinfo($nomeInUso, PATHINFO_EXTENSION)) === 'db' && is_file($dbInUsoRaw)) {
        $realInUso = realpath($dbInUsoRaw);
        $realDataDir = realpath(dirname($dbPathPrincipale));
        $realBackupData = $realDataDir ? realpath($realDataDir . '/Backup') : false;
        $realBackupTest = realpath(__DIR__ . '/Backup');
        $realStoricoTest = realpath(__DIR__ . '/storico.db');
        $ok = false;
        if ($realInUso && $realDataDir && str_starts_with($realInUso, $realDataDir . DIRECTORY_SEPARATOR)) $ok = true;
        if ($realInUso && $realBackupData && str_starts_with($realInUso, $realBackupData . DIRECTORY_SEPARATOR)) $ok = true;
        if ($realInUso && $realBackupTest && str_starts_with($realInUso, $realBackupTest . DIRECTORY_SEPARATOR)) $ok = true;
        if ($realInUso && $realStoricoTest && $realInUso === $realStoricoTest) $ok = true;
        if ($realInUso && realpath($dbPathPrincipale) && $realInUso === realpath($dbPathPrincipale)) $ok = true;
        if ($ok) {
            $dbPath = $realInUso;
            $inConsultazione = (realpath($dbPath) !== realpath($dbPathPrincipale));
        } else {
            // Sessione avvelenata o percorso fuori da /data: pulisci e torna al principale
            unset($_SESSION['db_in_uso']);
            $dbPath = $dbPathPrincipale;
            $inConsultazione = false;
        }
    } else {
        // File non esiste piu (cancellato): pulisci sessione
        unset($_SESSION['db_in_uso']);
        $dbPath = $dbPathPrincipale;
    }
}

// 4) Connessione PDO - senza mostrare dettagli in caso di errore
try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec("PRAGMA foreign_keys = ON");
    $pdo->exec("PRAGMA busy_timeout = 5000");
    $pdo->exec("PRAGMA encoding = 'UTF-8'");
} catch (Throwable $e) {
    error_log('Errore DB: ' . $e->getMessage());
    http_response_code(500);
    die('Errore connessione database');
}

// Da qui in poi gli altri file usano:
// $pdo -> DB effettivo (principale o backup in consultazione)
// $dbPath -> percorso effettivo
// $dbPathPrincipale -> sempre /data/assistenza.db, per login e controlli admin
// $inConsultazione -> true se stai consultando un backup/storico

<?php
declare(strict_types=1);

// =========================================================
// db.php - SISTEMATO SICURO
// Unico punto dove si decide dove sta assistenza.db.
// Tutti gli altri file fanno require db.php e usano $pdo,
// quindi basta cambiare QUI, non in ogni file.
// =========================================================

// 1) Se apri db.php diretto da browser, non mostrare niente
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'db.php' && basename($_SERVER['PHP_SELF'] ?? '') === 'db.php') {
    header('Location: login.php');
    exit;
}

// 2) Dove sta il DB - prova in ordine, dal piu sicuro al meno sicuro
//    A) Fuori da web root:  /data/assistenza.db  (ideale, non raggiungibile da browser)
//       __DIR__ = cartella del programma (es. /softlinesrl.cloud/  o  /softlinesrl.cloud/TEST/)
//       dirname(__DIR__) = cartella sopra
//    B) Cartella data dentro il programma ma protetta da web.config:  __DIR__/data/assistenza.db
//       Va creata la cartella data/ con dentro web.config che nega .db
//    C) Vecchio percorso in stessa cartella: __DIR__/assistenza.db (solo transizione, da spostare)

$candidati = [
    dirname(__DIR__) . '/App_Data/test/assistenza.db',
    __DIR__ . '/data/assistenza.db',
    __DIR__ . '/assistenza.db',
];

$dbPath = null;
foreach ($candidati as $c) {
    if (is_file($c)) {
        $dbPath = $c;
        break;
    }
}

// Se non trovi nessun DB, non mostrare il percorso completo
if ($dbPath === null) {
    http_response_code(500);
    die('Database non trovato. Spostare assistenza.db in /data/ e controllare db.php');
}

// 3) Connessione PDO - senza mostrare dettagli in caso di errore
try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec("PRAGMA foreign_keys = ON");
    $pdo->exec("PRAGMA busy_timeout = 5000");
    $pdo->exec("PRAGMA encoding = 'UTF-8'");
} catch (Throwable $e) {
    // Non fare echo del messaggio con percorso, logga solo sul server
    error_log('Errore DB: ' . $e->getMessage());
    http_response_code(500);
    die('Errore connessione database');
}

// Da qui in poi gli altri file usano $pdo e non devono sapere dove sta il file

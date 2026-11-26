<?php
try {
    $pdo = new PDO('sqlite:assistenza.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Contiamo quanti clienti ci sono
    $stmt = $pdo->query("SELECT COUNT(*) FROM clienti");
    $totale = $stmt->fetchColumn();
    
    echo "Clienti trovati nel database: " . $totale . "<br>";
    
    // Vediamo i primi 3 per conferma
    $clienti = $pdo->query("SELECT id, ragione_sociale FROM clienti LIMIT 3000")->fetchAll();
    foreach($clienti as $c) {
        echo "ID: " . $c['id'] . " - Nome: " . $c['ragione_sociale'] . "<br>";
    }
} catch (Exception $e) {
    echo "Errore: " . $e->getMessage();
}
?>
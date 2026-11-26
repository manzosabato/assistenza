<?php
header('Content-Type: application/json');
require 'db.php';

// Ricevi l'ID cliente
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;

if ($cliente_id <= 0) {
    echo json_encode(['error' => 'ID non valido']);
    exit;
}

try {
    // Mappatura delle colonne: 
    // - 'garanzia' dal DB viene estratta come 'data_garanzia_fine' per il frontend
    // - 'Link' dal DB viene estratta come 'limk' per il frontend
    $sql = "SELECT 
                id, 
                codice, 
                marca, 
                modello, 
                matricola, 
                descrizione, 
                data_installazione, 
                data_revisione, 
                garanzia AS data_garanzia_fine, 
                note, 
                Link AS limk 
            FROM asset 
            WHERE cliente_id = :cliente_id 
            ORDER BY codice ASC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['cliente_id' => $cliente_id]);
    $risultati = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($risultati);

} catch (PDOException $e) {
    echo json_encode(['error' => 'Errore query: ' . $e->getMessage()]);
}
?>
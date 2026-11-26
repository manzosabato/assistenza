<?php
require 'db.php'; // Assicurati che questo file contenga la connessione $pdo

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    die("ID non valido.");
}

// Esecuzione query per recuperare tutti i dati dell'intervento selezionato
$stmt = $pdo->prepare("
    SELECT i.*, c.ragione_sociale, t.nome as tecnico, s.nome_servizio, ti.tipo 
    FROM interventi i
    JOIN clienti c ON i.cliente_id = c.id
    JOIN tecnici t ON i.tecnico_id = t.id
    JOIN servizi s ON i.servizio_id = s.id
    JOIN tipi_intervento ti ON i.tipo_id = ti.id
    WHERE i.id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

if ($row) {
    echo "<div style='line-height: 1.6;'>";
    echo "<p><strong>Cliente:</strong> " . htmlspecialchars($row['ragione_sociale']) . "</p>";
    echo "<p><strong>Tecnico:</strong> " . htmlspecialchars($row['tecnico']) . "</p>";
    echo "<p><strong>Servizio:</strong> " . htmlspecialchars($row['nome_servizio']) . "</p>";
    echo "<p><strong>Modalità:</strong> " . htmlspecialchars($row['tipo']) . "</p>";
    echo "<p><strong>Data:</strong> " . date('d/m/Y', strtotime($row['data_intervento'])) . "</p>";
    echo "<p><strong>Ore fatturabili:</strong> " . number_format($row['ore_da_fatturare'], 1) . "h</p>";
    echo "<p><strong>Stato:</strong> " . ($row['risolto'] == 1 ? '✅ Risolto' : '⏳ Aperto') . "</p>";
    echo "<hr>";
    echo "<p><strong>Descrizione intervento:</strong><br>" . nl2br(htmlspecialchars($row['note'] ?? 'Nessuna descrizione disponibile.')) . "</p>";
    echo "</div>";
} else {
    echo "Intervento non trovato.";
}
?>
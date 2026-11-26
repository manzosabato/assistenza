<?php
// Connessione al database
require 'db.php';

// Recupera l'ID cliente passato tramite JavaScript
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;

if ($cliente_id <= 0) {
    echo "<p style='padding:10px; color:red;'>Errore: ID cliente non valido.</p>";
    exit;
}

try {
    // Query dinamica al database
    $stmt = $pdo->prepare("SELECT * FROM asset WHERE cliente_id = ? ORDER BY codice ASC");
    $stmt->execute([$cliente_id]);
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($assets)) {
        echo "<p style='padding:10px;'>Nessun asset trovato per questo cliente.</p>";
        exit;
    }
} catch (PDOException $e) {
    echo "<p style='padding:10px; color:red;'>Errore di database.</p>";
    error_log($e->getMessage());
    exit;
}
?>

<table style="width:100%; border-collapse: collapse; font-size: 12px; margin-top: 10px;">
    <thead style="background: #01579b; color: white;">
        <tr>
            <th style="padding: 8px; border: 1px solid #fff;">Codice</th>
            <th style="padding: 8px; border: 1px solid #fff;">Descrizione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Revisione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Garanzia</th>
            <th style="padding: 8px; border: 1px solid #fff;">Note</th>
            <th style="padding: 8px; border: 1px solid #fff;">Azioni</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($assets as $a): ?>
        <tr style="border-bottom: 1px solid #ddd; background: #f9f9f9;">
            <td style="padding: 8px; border: 1px solid #ddd;">
                <strong><?= htmlspecialchars($a['codice']) ?></strong>
                <?php if(!empty($a['Link'])): ?>
                    <br><a href="<?= htmlspecialchars($a['Link']) ?>" target="_blank" style="color:red; text-decoration:none; font-size: 10px;">🔗 Link</a>
                <?php endif; ?>
            </td>
            <td style="padding: 8px; border: 1px solid #ddd;">
                <?= htmlspecialchars($a['descrizione']) ?> 
                <small style="display:block; color:#666;"><?= htmlspecialchars(($a['marca'] ?? '') . ' ' . ($a['modello'] ?? '')) ?></small>
            </td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['data_revisione'] ?? 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['garanzia'] ?? 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['note'] ?? '') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;">
                <button onclick="eliminaAsset(<?= $a['id'] ?>)" style="background:red; color:white; border:none; cursor:pointer; padding:5px;">Elimina</button>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
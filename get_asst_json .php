<?php
// Connessione al database
require 'db.php';

// Recupera l'ID cliente passato tramite JavaScript
$cliente_id = isset($_GET['cliente_id']) ? intval($_GET['cliente_id']) : 0;

if ($cliente_id <= 0) {
    echo "<p style='padding:10px; color:red; font-size: 12px;'>Errore: ID cliente non valido.</p>";
    exit;
}

try {
    // Query al database sulla tabella asset ordinata per codice
    $stmt = $pdo->prepare("SELECT * FROM asset WHERE cliente_id = ? ORDER BY codice ASC");
    $stmt->execute([$cliente_id]);
    $assets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($assets)) {
        echo "<p style='padding:10px; font-size: 12px; color: #666;'>Nessun asset trovato per questo cliente.</p>";
        exit;
    }
} catch (PDOException $e) {
    echo "<p style='padding:10px; color:red; font-size: 12px;'>Errore di database.</p>";
    error_log($e->getMessage());
    exit;
}
?>

<table style="width:100%; border-collapse: collapse; font-size: 12px; margin-top: 10px;">
    <thead style="background: #01579b; color: white;">
        <tr>
            <th style="padding: 8px; border: 1px solid #fff; width: 40px; text-align: center;">Sel.</th>
            <th style="padding: 8px; border: 1px solid #fff;">Codice</th>
            <th style="padding: 8px; border: 1px solid #fff;">Descrizione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Revisione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Garanzia</th>
            <th style="padding: 8px; border: 1px solid #fff;">Note</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($assets as $a): 
            // Costruiamo la stringa descrittiva formattata integrando installazione, revisione e garanzia
            $d_installazione = (!empty($a['data_installazione']) && $a['data_installazione'] != '0000-00-00') ? $a['data_installazione'] : 'N/A';
            $d_revisione = (!empty($a['data_revisione']) && $a['data_revisione'] != '0000-00-00') ? $a['data_revisione'] : 'N/A';
            $d_garanzia = (!empty($a['data_garanzia_fine']) && $a['data_garanzia_fine'] != '0000-00-00') ? $a['data_garanzia_fine'] : 'N/A';

            $testo_da_copiare = sprintf(
                "Asset: [%s] %s %s - Inst: %s | Rev: %s | Garanzia: %s",
                $a['codice'] ?? '',
                $a['descrizione'] ?? '',
                !empty($a['matricola']) ? "(S/N: " . $a['matricola'] . ")" : "",
                $d_installazione,
                $d_revisione,
                $d_garanzia
            );
            $testo_da_copiare = trim(preg_replace('/\s+/', ' ', $testo_da_copiare));
        ?>
        <tr style="border-bottom: 1px solid #ddd; background: #f9f9f9;">
            <td style="padding: 8px; border: 1px solid #ddd; text-align: center;">
                <input type="checkbox" 
                       class="chk-asset-selezionato"
                       value="<?= htmlspecialchars($testo_da_copiare) ?>" 
                       style="transform: scale(1.15); cursor: pointer;">
            </td>
            
            <td style="padding: 8px; border: 1px solid #ddd;">
                <strong><?= htmlspecialchars($a['codice'] ?? '') ?></strong>
                <?php 
                $link_url = $a['Link'] ?? $a['limk'] ?? '';
                if(!empty($link_url)): ?>
                    <br><a href="<?= htmlspecialchars($link_url) ?>" target="_blank" style="color:red; text-decoration:none; font-size: 10px;">🔗 Link</a>
                <?php endif; ?>
            </td>
            
            <td style="padding: 8px; border: 1px solid #ddd;">
                <?= htmlspecialchars($a['descrizione'] ?? '') ?> 
                <small style="display:block; color:#666;"><?= htmlspecialchars(($a['marca'] ?? '') . ' ' . ($a['modello'] ?? '')) ?></small>
            </td>
            
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['data_revisione'] ?? 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['data_garanzia_fine'] ?? 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['note'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
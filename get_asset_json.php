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

// Funzione helper per formattare la data in GG/MM/AAAA
function formatta_data_euro($data_db) {
    if (empty($data_db) || $data_db == '0000-00-00') return '';
    $timestamp = strtotime($data_db);
    return $timestamp ? date('d/m/Y', $timestamp) : $data_db;
}
?>

<table style="width:100%; border-collapse: collapse; font-size: 12px; margin-top: 10px;">
    <thead style="background: #01579b; color: white;">
        <tr>
            <th style="padding: 8px; border: 1px solid #fff; width: 40px; text-align: center;">Sel.</th>
            <th style="padding: 8px; border: 1px solid #fff;">Codice</th>
            <th style="padding: 8px; border: 1px solid #fff;">Matricola</th>
            <th style="padding: 8px; border: 1px solid #fff;">Descrizione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Installazione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Revisione</th>
            <th style="padding: 8px; border: 1px solid #fff;">Garanzia</th>
            <th style="padding: 8px; border: 1px solid #fff;">Note</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($assets as $a): 
            
            // Formattiamo le date per usarle sia nelle note che nella tabella
            $data_inst_eu = formatta_data_euro($a['data_installazione'] ?? '');
            $data_rev_eu = formatta_data_euro($a['data_revisione'] ?? '');
            $data_gar_eu = formatta_data_euro($a['garanzia'] ?? '');
            
            // 1. Prepariamo la PRIMA RIGA (Asset, matricola, descrizione) inserendo i valori direttamente
            $riga_1 = sprintf(
                "Asset: [%s], Matricola: %s, %s", 
                $a['codice'] ?? '', 
                !empty($a['matricola']) ? $a['matricola'] : 'N/D', 
                trim(($a['descrizione'] ?? '') . ' ' . ($a['marca'] ?? '') . ' ' . ($a['modello'] ?? ''))
            );

            // 2. Prepariamo la SECONDA RIGA (Date e Note)
            $dettagli_aggiuntivi = [];
            if (!empty($data_inst_eu)) $dettagli_aggiuntivi[] = "Installazione: " . $data_inst_eu;
            if (!empty($data_rev_eu)) $dettagli_aggiuntivi[] = "Revisione: " . $data_rev_eu;
            if (!empty($data_gar_eu)) $dettagli_aggiuntivi[] = "Garanzia: " . $data_gar_eu;
            if (!empty($a['note'])) $dettagli_aggiuntivi[] = "Note: " . $a['note'];

            $riga_2 = implode(" - ", $dettagli_aggiuntivi);
            $rigadivisoria="======================================================================================";

            // 3. Uniamo le due righe con un ritorno a capo (\n) e aggiungiamo la divisoria
            $testo_da_copiare = $riga_1;
            if (!empty($riga_2)) {
                $testo_da_copiare .= "\n" . $riga_2;
            }
            // Aggiungiamo sempre la riga divisoria alla fine dell'asset
            $testo_da_copiare .= "\n" . $rigadivisoria;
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
                // Supporta sia 'Link' che 'limk' presenti nel database
                $link_url = $a['Link'] ?? $a['limk'] ?? '';
                if(!empty($link_url)): ?>
                    <br><a href="<?= htmlspecialchars($link_url) ?>" target="_blank" style="color:red; text-decoration:none; font-size: 10px;">🔗 Link</a>
                <?php endif; ?>
            </td>
            
            <td style="padding: 8px; border: 1px solid #ddd;">
                <?= htmlspecialchars($a['matricola'] ?? 'N/A') ?>
            </td>

            <td style="padding: 8px; border: 1px solid #ddd;">
                <?= htmlspecialchars($a['descrizione'] ?? '') ?> 
                <small style="display:block; color:#666;"><?= htmlspecialchars(($a['marca'] ?? '') . ' ' . ($a['modello'] ?? '')) ?></small>
            </td>
            
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars(!empty($data_inst_eu) ? $data_inst_eu : 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars(!empty($data_rev_eu) ? $data_rev_eu : 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars(!empty($data_gar_eu) ? $data_gar_eu : 'N/A') ?></td>
            <td style="padding: 8px; border: 1px solid #ddd;"><?= htmlspecialchars($a['note'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
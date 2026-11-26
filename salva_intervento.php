<?php
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();

        // 1. Recupero dati comuni
        $cliente_id       = $_POST['cliente_id'];
        $tecnico_id       = $_POST['tecnico_id'];
        $servizio_id      = $_POST['servizio_id'];
        $tipo_id          = $_POST['tipo_id'];
        $stato            = $_POST['stato'];
        $note             = $_POST['note'];
        $da_fatturare     = isset($_POST['da_fatturare']) ? 1 : 0;
        $ore              = floatval($_POST['ore_da_fatturare']);
        $costo            = floatval($_POST['costo']);
        $data_intervento  = $_POST['data_intervento'];
        $accettatore      = $_POST['accettatore'] ?? null;

        // 2. Inserimento intervento
        $sql = "INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore_da_fatturare, data_intervento, costo) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$cliente_id, $accettatore, $tecnico_id, $servizio_id, $tipo_id, $stato, $note, $da_fatturare, $ore, $data_intervento, $costo]);
        
        $intervento_id = $pdo->lastInsertId();

        // 3. Gestione Allegato/Scansione
        if (isset($_FILES['allegato']) && $_FILES['allegato']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            $fileExtension = pathinfo($_FILES['allegato']['name'], PATHINFO_EXTENSION);
            $fileName = 'doc_' . $intervento_id . '_' . time() . '.' . $fileExtension;
            $uploadPath = $uploadDir . $fileName;

            if (move_uploaded_file($_FILES['allegato']['tmp_name'], $uploadPath)) {
                // Aggiorniamo l'intervento con il percorso del file
                $stmtUpdate = $pdo->prepare("UPDATE interventi SET allegato_path = ? WHERE id = ?");
                $stmtUpdate->execute([$uploadPath, $intervento_id]);
            }
        }

        $pdo->commit();
        header("Location: dashboard.php?success=1");
        exit;

    } catch (Exception $e) {
        $pdo->rollBack();
        die("Errore durante il salvataggio: " . $e->getMessage());
    }
} else {
    header("Location: dashboard.php");
    exit;
}
?>
<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require 'db.php';

// =========================================================
// SICUREZZA SERVER-SIDE - tutti i tecnici loggati, senza modificare altro
// 1) Devi essere loggato
// 2) Tecnico rivalidato dal DB a ogni richiesta (deve esistere, admin o no)
//    Come per get_scadenze_cliente.php: l'invio email è un'azione operativa,
//    la vedono tutti i tecnici, non solo admin.
// 3) Nessun accesso anonimo - chiunque aprisse invia_email.php?id=1 direttamente
//    vedrebbe email cliente, costo e note. Ora viene bloccato.
// Per ?json (AJAX) si risponde 403 JSON, per la pagina intera si va a login.php.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    if (isset($_GET['json'])) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Accesso negato. Devi essere loggato.']);
        exit;
    }
    header('Location: login.php');
    exit;
}
$tecnicoIdInvia = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoEsisteInvia = false;
try {
    if ($tecnicoIdInvia > 0 && isset($pdo)) {
        $stmtSec = $pdo->prepare("SELECT id FROM tecnici WHERE id = :id");
        $stmtSec->execute([':id' => $tecnicoIdInvia]);
        if ($stmtSec->fetch(PDO::FETCH_ASSOC)) {
            $tecnicoEsisteInvia = true;
        }
    }
} catch (Throwable $e) {}
if (!$tecnicoEsisteInvia) {
    if (isset($_GET['json'])) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Accesso negato. Tecnico non riconosciuto.']);
        exit;
    }
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Tecnico non riconosciuto.</div>';
    exit;
}

$id = intval($_GET['id'] ?? 0);
$ritorno = !empty($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'dashboard.php';

// Recupero dati intervento
$stmt = $pdo->prepare("
    SELECT i.*, 
           c.ragione_sociale AS cliente, 
           c.email AS email_cliente, 
           t.nome AS tecnico, 
           s.nome_servizio AS servizio, 
           ti.tipo AS tipo_intervento 
    FROM interventi i 
    LEFT JOIN clienti c ON i.cliente_id = c.id 
    LEFT JOIN tecnici t ON i.tecnico_id = t.id 
    LEFT JOIN servizi s ON i.servizio_id = s.id 
    LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id 
    WHERE i.id = ?
");
$stmt->execute([$id]);
$i = $stmt->fetch();

if (!$i) {
    if (isset($_GET['json'])) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Intervento non trovato']);
        exit;
    }
    echo "<script>window.location.href = " . json_encode($ritorno) . ";</script>";
    exit;
}

// Preparazione corpo mail
$testo_mail = "Gentile Cliente " . ($i['cliente'] ?? '') . ",\n\n" .
              "La presente per informarLa che l'intervento tecnico richiesto è stato processato.\n" .
              "Di seguito trova il riepilogo delle specifiche operative e dei dettagli economici:\n\n" .
              "=== DETTAGLI INTERVENTO ===\n" .
              "ID Intervento: " . $i['id'] . "\n" .
              "Data e Ora: " . date('d/m/Y H:i', strtotime($i['data_intervento'])) . "\n" .
              "Tecnico: " . ($i['tecnico'] ?? 'N/A') . "\n\n" .
              "=== SPECIFICHE TECNICHE ===\n" .
              "Servizio: " . ($i['servizio'] ?? 'N/A') . "\n" .
              "Tipologia: " . ($i['tipo_intervento'] ?? 'N/A') . "\n\n" .
              "=== RIEPILOGO ECONOMICO ===\n" .
              "Ore lavorate: " . number_format($i['ore_da_fatturare'], 2) . " h\n" .
              "Costo complessivo: € " . number_format($i['costo'], 2, ',', '.') . "\n" .
              "Soggetto a fattura: " . ($i['da_fatturare'] ? 'Sì' : 'No') . "\n\n" .
              "=== NOTE TECNICHE ===\n" .
              ($i['note'] ?? 'Nessuna nota aggiuntiva.') . "\n\n" .
              "Restiamo a Sua completa disposizione per ulteriori chiarimenti.\n" .
              "Cordiali saluti,\n" .
              "Il Team di Assistenza";

// Oggetto con prefisso richiesto
$oggetto = ">>Softline Cloud srl - Riepilogo Intervento ID " . $i['id']. " del " .date('d/m/Y', strtotime($i['data_intervento']));

// Link mailto
$mailto_link = "mailto:" . ($i['email_cliente'] ?? '') . 
               "?subject=" . rawurlencode($oggetto) . 
               "&body=" . rawurlencode($testo_mail);

// Se richiesto via Desktop (AJAX), restituisce solo il link JSON senza ricaricare la pagina
if (isset($_GET['json'])) {
    header('Content-Type: application/json');
    echo json_encode(['mailto' => $mailto_link]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invio in corso...</title>
    <style>
        body { font-family: Arial, sans-serif; text-align: center; padding: 40px 20px; background-color: #f8f9fa; color: #333; }
        .fallback-btn { display: inline-block; margin-top: 20px; padding: 12px 24px; background-color: #007bff; color: white; text-decoration: none; border-radius: 6px; font-weight: bold; }
    </style>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            let mailtoLink = "<?php echo $mailto_link; ?>";
            let ritornoUrl = <?php echo json_encode($ritorno); ?>;

            window.location.href = mailtoLink;

            setTimeout(function(){
                window.location.href = ritornoUrl;
            }, 2500);
        });
    </script>
</head>
<body>
    <div class="mobile-only">
        <h3>Apertura programma di posta in corso...</h3>
        <p>Se non si apre nulla in automatico, tocca il pulsante qui sotto:</p>
        <a href="<?php echo $mailto_link; ?>" class="fallback-btn">Apri Email</a>
    </div>
</body>
</html>
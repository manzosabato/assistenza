<?php
require 'db.php';

// Recupera la data dal calendario (se cliccata)
$data_selezionata = isset($_GET['data']) ? $_GET['data'] : date('Y-m-d');

// Recupera dati per i menu a tendina
$clienti = $pdo->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale")->fetchAll();
$tecnici = $pdo->query("SELECT id, nome FROM tecnici ORDER BY nome")->fetchAll();
$servizi = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll();
$tipi    = $pdo->query("SELECT id, tipo FROM tipi_intervento ORDER BY tipo")->fetchAll();
?>

<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Inserisci Nuovo Intervento</title>
    <style>
        body { font-family: sans-serif; background: #f4f4f4; padding: 20px; }
        .form-container { max-width: 500px; margin: 0 auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        input, select, textarea { width: 100%; padding: 10px; margin: 10px 0; border: 1px solid #ddd; border-radius: 4px; box-sizing: border-box; }
        
        /* Contenitore per allineare i pulsanti uno accanto all'altro */
        .btn-group { display: flex; gap: 10px; margin-top: 15px; }
        
        button.btn-save { background: #007bff; color: white; padding: 12px; border: none; border-radius: 4px; cursor: pointer; flex: 1; font-size: 16px; }
        button.btn-save:hover { background: #0056b3; }
        
        /* Stile per il tasto Annulla */
        .btn-cancel { background: #6c757d; color: white; padding: 12px; border: none; border-radius: 4px; cursor: pointer; flex: 1; font-size: 16px; text-align: center; text-decoration: none; }
        .btn-cancel:hover { background: #5a6268; }
    </style>
</head>
<body>

<div class="form-container">
    <h2>Nuovo Intervento</h2>
    <form action="salva_intervento.php" method="POST">
        
        <label>Data:</label>
        <input type="date" name="data_intervento" value="<?php echo $data_selezionata; ?>" required>

        <label>Cliente:</label>
        <select name="cliente_id" required>
            <?php foreach($clienti as $c) echo "<option value='{$c['id']}'>{$c['ragione_sociale']}</option>"; ?>
        </select>

        <label>Tecnico:</label>
        <select name="tecnico_id" required>
            <?php foreach($tecnici as $t) echo "<option value='{$t['id']}'>{$t['nome']}</option>"; ?>
        </select>

        <label>Servizio:</label>
        <select name="servizio_id" required>
            <?php foreach($servizi as $s) echo "<option value='{$s['id']}'>{$s['nome_servizio']}</option>"; ?>
        </select>

        <label>Tipo Intervento:</label>
        <select name="tipo_id" required>
            <?php foreach($tipi as $t) echo "<option value='{$t['id']}'>{$t['tipo']}</option>"; ?>
        </select>

        <label>Costo:</label>
        <input type="number" step="0.01" name="costo" placeholder="0,00">

        <label>Note:</label>
        <textarea name="note" rows="3"></textarea>

        <div class="btn-group">
            <a href="calendario.php" class="btn-cancel">Annulla</a>
            <button type="submit" class="btn-save">Salva Intervento</button>
        </div>
    </form>
</div>

</body>
</html>
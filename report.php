<?php
require 'db.php';

// 1. Recupera la lista di tutti i clienti per il menu di selezione
$clienti = $pdo->query("SELECT id, ragione_sociale, conto FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();

// 2. Gestione del filtro cliente
$filtro_cliente = $_GET['cliente_id'] ?? 'tutti';

$where_parts = [];
$params = [];

if ($filtro_cliente !== 'tutti') {
    $where_parts[] = "i.cliente_id = ?";
    $params[] = intval($filtro_cliente);
}

$where_clause = !empty($where_parts) ? "WHERE " . implode(" AND ", $where_parts) : "";

// 3. Query globale per estrarre gli interventi
$query = "SELECT i.*, 
                  c.ragione_sociale AS cliente, 
                  c.conto AS cliente_conto,
                  t.nome AS tecnico, 
                  s.nome_servizio AS servizio, 
                  ti.tipo 
          FROM interventi i 
          LEFT JOIN clienti c ON i.cliente_id = c.id 
          LEFT JOIN tecnici t ON i.tecnico_id = t.id 
          LEFT JOIN servizi s ON i.servizio_id = s.id 
          LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id 
          $where_clause 
          ORDER BY c.ragione_sociale ASC, i.data_intervento DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$interventi = $stmt->fetchAll();

// 4. Calcolo dei totali generali per i KPI in alto
$totale_interventi = count($interventi);
$totale_ore = 0.0;
$interventi_da_fatturare = 0;

foreach ($interventi as $i) {
    if ($i['da_fatturare'] == 1) {
        $totale_ore += floatval($i['ore_da_fatturare']);
        $interventi_da_fatturare++;
    }
}

// 5. Strutturazione dei dati per il report raggruppato (se viene scelto 'tutti')
$interventi_per_cliente = [];
if ($filtro_cliente === 'tutti') {
    foreach ($interventi as $i) {
        $nome_cliente = $i['cliente'] ?? 'Eliminato';
        $id_cliente = $i['cliente_id'] ?? 0;
        $chiave = $id_cliente . '_' . $nome_cliente;
        
        if (!isset($interventi_per_cliente[$chiave])) {
            $interventi_per_cliente[$chiave] = [
                'ragione_sociale' => $nome_cliente,
                'conto' => $i['cliente_conto'] ?? '-',
                'interventi' => [],
                'ore_totali' => 0.0,
                'conteggio_da_fatturare' => 0
            ];
        }
        
        $interventi_per_cliente[$chiave]['interventi'][] = $i;
        if ($i['da_fatturare'] == 1) {
            $interventi_per_cliente[$chiave]['ore_totali'] += floatval($i['ore_da_fatturare']);
            $interventi_per_cliente[$chiave]['conteggio_da_fatturare']++;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report Interventi</title>
    <style>
        /* Reset universale */
        * { box-sizing: border-box; margin: 0; padding: 0; }

        body { font-family: Arial, sans-serif; padding: 20px; background-color: #f4f6f9; color: #333; line-height: 1.4; }
        
        /* Barra superiore bloccata in alto (Sticky) durante lo scroll */
        .no-print { 
            background: #fff; 
            padding: 15px; 
            border-radius: 8px; 
            box-shadow: 0 4px 6px rgba(0,0,0,0.08); 
            margin-bottom: 20px; 
            display: flex; 
            align-items: center; 
            gap: 12px; 
            flex-wrap: wrap;
            position: sticky;
            top: 0;
            z-index: 1000;
            border: 1px solid #e2e8f0;
        }
        
        .no-print form { display: flex; align-items: center; gap: 12px; }
        .no-print select { padding: 8px; font-size: 14px; border: 1px solid #ccc; border-radius: 4px; min-width: 220px; max-width: 100%; }
        .no-print button { background: #007bff; color: white; border: none; padding: 8px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; font-size: 13px; white-space: nowrap; }
        .no-print button:hover { background: #0056b3; }
        
        .btn-azione { background: #6f42c1 !important; }
        .btn-azione:hover { background: #5930a3 !important; }
        .btn-stampa { background: #28a745 !important; }
        .btn-stampa:hover { background: #218838 !important; }
        
        .scheda-report { background: #fff; padding: 25px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-bottom: 25px; }
        .sezione-cliente { margin-top: 30px; border-top: 2px dashed #ced4da; padding-top: 20px; }
        .sezione-cliente:first-of-type { border-top: none; margin-top: 10px; padding-top: 0; }
        
        h1 { margin-top: 0; color: #0056b3; font-size: 24px; border-bottom: 2px solid #0056b3; padding-bottom: 10px; display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 10px; }
        h1 span { font-size: 14px; color: #6c757d; font-weight: normal; }
        
        h2.titolo-collassabile { color: #2c3e50; font-size: 18px; margin-bottom: 10px; display: flex; justify-content: space-between; align-items: center; background: #eef2f7; padding: 8px 12px; border-radius: 4px; cursor: pointer; user-select: none; transition: background 0.2s; gap: 10px; }
        h2.titolo-collassabile:hover { background: #e2e8f0; }
        .freccia-stato { display: inline-block; width: 15px; font-size: 14px; color: #0056b3; margin-right: 5px; }

        .corpo-collassabile { display: none; width: 100%; }

        .widget-riepilogo { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 15px; margin-bottom: 25px; width: 100%; }
        .card { background: #f8f9fa; padding: 15px; border-left: 4px solid #007bff; border-radius: 4px; overflow: hidden; }
        .card.success { border-left-color: #28a745; }
        .card h3 { margin: 0 0 5px 0; font-size: 13px; text-transform: uppercase; color: #6c757d; white-space: normal; word-break: break-word; }
        .card p { margin: 0; font-size: 20px; font-weight: bold; }

        table { width: 100%; border-collapse: collapse; margin-top: 10px; margin-bottom: 15px; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #dee2e6; font-size: 13px; }
        th { background-color: #f1f3f5; color: #495057; font-weight: bold; }
        tr:hover { background-color: #f8f9fa; }
        
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: bold; display: inline-block; white-space: nowrap; }
        .badge-attivo { background: #ffc107; color: #000; }
        .badge-sospeso { background: #fd7e14; color: #fff; }
        .badge-risolto { background: #28a745; color: #fff; }
        .badge-fattura { background: #e2f0d9; color: #385723; border: 1px solid #385723; }
        .info-conto { font-size: 13px; font-weight: normal; color: #7f8c8d; text-align: right; }

        /* Ottimizzazione Mobile */
        @media (max-width: 768px) {
            body { padding: 10px; font-size: 13px; }
            .scheda-report { padding: 15px 10px; border-radius: 6px; }
            
            .no-print { flex-direction: column; align-items: stretch; gap: 10px; padding: 12px; margin-bottom: 15px; }
            .no-print form { flex-direction: column; align-items: stretch; gap: 6px; width: 100%; }
            .no-print label { font-size: 13px; }
            .no-print select { min-width: 100%; width: 100%; font-size: 14px; padding: 10px; }
            .no-print button, .no-print a, .no-print a button { width: 100%; padding: 11px; font-size: 14px; text-align: center; margin-left: 0 !important; }

            h1 { font-size: 20px; flex-direction: column; align-items: flex-start; gap: 4px; }
            h1 span { font-size: 12px; width: 100%; }

            h2.titolo-collassabile { flex-direction: column; align-items: flex-start; gap: 6px; font-size: 14px; padding: 10px; }
            h2.titolo-collassabile > span:first-child { width: 100%; word-break: break-word; }
            .info-conto { width: 100%; text-align: left; font-size: 11px; border-top: 1px solid rgba(0,0,0,0.06); padding-top: 6px; display: block; }

            .widget-riepilogo { gap: 6px; margin-bottom: 15px; }
            .card { padding: 10px 4px; border-left-width: 3px; text-align: center; }
            .card h3 { font-size: clamp(9px, 2.3vw, 11px); letter-spacing: -0.3px; line-height: 1.2; margin-bottom: 2px; }
            .card p { font-size: clamp(14px, 4.5vw, 18px); }

            table { display: block; width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
            th, td { white-space: nowrap; padding: 10px 8px; font-size: 12px; }
        }

        /* Regole di Stampa e PDF */
        @media print {
            .no-print { display: none; }
            body { background: #fff; margin: 0; padding: 0; }
            .scheda-report { box-shadow: none; padding: 0; }
            
            .sezione-cliente { display: none; }
            .sezione-cliente.aperto { display: block; page-break-inside: avoid; }
            .sezione-cliente.aperto .corpo-collassabile { display: block !important; }
            
            .freccia-stato { display: none !important; }
        }
    </style>
</head>
<body>

    <div class="no-print">
        <form method="GET" action="report.php">
            <label style="font-weight:bold;">Seleziona Vista Report:</label>
            <select name="cliente_id" onchange="this.form.submit()">
                <option value="tutti" <?= $filtro_cliente === 'tutti' ? 'selected' : '' ?>>Tutti i Clienti</option>
                <?php foreach ($clienti as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $filtro_cliente == $c['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['ragione_sociale']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>

        <?php if ($filtro_cliente === 'tutti'): ?>
            <button type="button" class="btn-azione" onclick="espandiTutti()">↔ Espandi Tutti</button>
            <button type="button" class="btn-azione" style="background:#dc3545 !important;" onclick="collassaTutti()">🔒 Collassa Tutti</button>
        <?php endif; ?>

        <button class="btn-stampa" onclick="window.print()">Stampa Report / Salva PDF</button>
        <a href="dashboard.php" style="text-decoration:none; margin-left:auto;"><button type="button" style="background:#6c757d;">Torna alla Dashboard</button></a>
    </div>

    <div class="scheda-report">
        <h1>
            Report Registro Assistenze 
            <span>
                Data esportazione: <?= date('d/m/Y') ?>
            </span>
        </h1>

        <div class="widget-riepilogo">
            <div class="card">
                <h3>Interventi Totali</h3>
                <p><?= $totale_interventi ?></p>
            </div>
            <div class="card">
                <h3>Da Fatturare</h3>
                <p><?= $interventi_da_fatturare ?></p>
            </div>
            <div class="card success">
                <h3>Ore Accumulate</h3>
                <p><?= number_format($totale_ore, 2, ',', '.') ?>h</p>
            </div>
        </div>

        <?php if ($filtro_cliente === 'tutti'): ?>
            <?php if (empty($interventi_per_cliente)): ?>
                <p style="text-align:center; color:#888; padding:20px;">Nessun intervento presente nel database.</p>
            <?php else: ?>
                <?php foreach ($interventi_per_cliente as $chiave => $dati): ?>
                    <div class="sezione-cliente">
                        <h2 class="titolo-collassabile" onclick="toggleSezione(this)">
                            <span><span class="freccia-stato">▶</span>📂 <?= htmlspecialchars($dati['ragione_sociale']) ?></span>
                            <span class="info-conto">
                                Conto: <code><?= htmlspecialchars($dati['conto']) ?></code> | 
                                Totale Interventi: <strong><?= count($dati['interventi']) ?></strong> (<?= $dati['conteggio_da_fatturare'] ?> da fatturare)
                            </span>
                        </h2>
                        
                        <div class="corpo-collassabile">
                            <table>
                                <thead>
                                    <tr>
                                        <th style="width: 110px;">Data / Ora</th>
                                        <th style="width: 120px;">Tecnico</th>
                                        <th style="width: 140px;">Servizio</th>
                                        <th style="width: 110px;">Modalità</th>
                                        <th style="width: 120px;">Fatturazione</th>
                                        <th style="width: 90px;">Stato</th>
                                        <th>Note Attività</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($dati['interventi'] as $i): ?>
                                        <tr>
                                            <td><?= date('d/m/Y H:i', strtotime($i['data_intervento'])) ?></td>
                                            <td><?= htmlspecialchars($i['tecnico'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($i['servizio'] ?? '-') ?></td>
                                            <td><?= htmlspecialchars($i['tipo'] ?? '-') ?></td>
                                            <td>
                                                <?php if ($i['da_fatturare'] == 1): ?>
                                                    <span class="badge badge-fattura">💰 Sì (<?= $i['ore_da_fatturare'] ?>h)</span>
                                                <?php else: ?>
                                                    <span style="color:#aaa;">⚪ No</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php 
                                                if ($i['risolto'] == 1) echo '<span class="badge badge-risolto">Risolto</span>';
                                                elseif ($i['risolto'] == 2) echo '<span class="badge badge-sospeso">Sospeso</span>';
                                                else echo '<span class="badge badge-attivo">Aperto</span>';
                                                ?>
                                            </td>
                                            <td><?= nl2br(htmlspecialchars($i['note'] ?? '')) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

        <?php else: ?>
            <div style="width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch;">
                <table>
                    <thead>
                        <tr>
                            <th style="width: 110px;">Data / Ora</th>
                            <th>Cliente</th>
                            <th>Conto</th>
                            <th>Tecnico</th>
                            <th>Servizio</th>
                            <th>Modalità</th>
                            <th style="width: 120px;">Fatturazione</th>
                            <th style="width: 90px;">Stato</th>
                            <th>Note dell'intervento</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($interventi)): ?>
                            <tr>
                                <td colspan="9" style="text-align:center; color:#888; padding:20px;">Nessun intervento registrato per il cliente selezionato.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($interventi as $i): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($i['data_intervento'])) ?></td>
                                    <td><strong><?= htmlspecialchars($i['cliente'] ?? 'Eliminato') ?></strong></td>
                                    <td><code style="font-size:12px; color:#bd4147;"><?= htmlspecialchars($i['cliente_conto'] ?? '-') ?></code></td>
                                    <td><?= htmlspecialchars($i['tecnico'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($i['servizio'] ?? '-') ?></td>
                                    <td><?= htmlspecialchars($i['tipo'] ?? '-') ?></td>
                                    <td>
                                        <?php if ($i['da_fatturare'] == 1): ?>
                                            <span class="badge badge-fattura">💰 Sì (<?= $i['ore_da_fatturare'] ?>h)</span>
                                        <?php else: ?>
                                            <span style="color:#aaa;">⚪ No</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php 
                                        if ($i['risolto'] == 1) echo '<span class="badge badge-risolto">Risolto</span>';
                                        elseif ($i['risolto'] == 2) echo '<span class="badge badge-sospeso">Sospeso</span>';
                                        else echo '<span class="badge badge-attivo">Aperto</span>';
                                        ?>
                                    </td>
                                    <td><?= nl2br(htmlspecialchars($i['note'] ?? '')) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <script>
    function toggleSezione(elemento) {
        var sezione = elemento.parentElement;
        var corpo = elemento.nextElementSibling;
        var freccia = elemento.querySelector('.freccia-stato');
        
        if (corpo.style.display === "block") {
            corpo.style.display = "none";
            freccia.textContent = "▶";
            section.classList.remove('aperto');
        } else {
            corpo.style.display = "block";
            freccia.textContent = "▼";
            sezione.classList.add('aperto');
        }
    }

    function espandiTutti() {
        var sezioni = document.querySelectorAll('.sezione-cliente');
        sezioni.forEach(function(sezione) {
            var corpo = sezione.querySelector('.corpo-collassabile');
            var freccia = sezione.querySelector('.freccia-stato');
            if (corpo && freccia) {
                corpo.style.display = "block";
                freccia.textContent = "▼";
                sezione.classList.add('aperto');
            }
        });
    }

    function collassaTutti() {
        var sezioni = document.querySelectorAll('.sezione-cliente');
        sezioni.forEach(function(sezione) {
            var corpo = sezione.querySelector('.corpo-collassabile');
            var freccia = sezione.querySelector('.freccia-stato');
            if (corpo && freccia) {
                corpo.style.display = "none";
                freccia.textContent = "▶";
                sezione.classList.remove('aperto');
            }
        });
    }
    </script>
</body>
</html>
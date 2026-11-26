<?php
require 'db.php';

// Estrazione interventi dal DB (Sfondo bianco, testo nero in grassetto sul calendario)
$stmt = $pdo->query("SELECT i.*, c.ragione_sociale AS cliente, t.nome AS tecnico, s.nome_servizio AS servicio, ti.tipo, i.risolto 
                     FROM interventi i 
                     LEFT JOIN clienti c ON i.cliente_id = c.id 
                     LEFT JOIN tecnici t ON i.tecnico_id = t.id 
                     LEFT JOIN servizi s ON i.servizio_id = s.id 
                     LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id
                     WHERE i.risolto IN (0, 2)");
$interventi = $stmt->fetchAll(PDO::FETCH_ASSOC);

$eventi = [];
foreach ($interventi as $i) {
    $data_obj = new DateTime($i['data_intervento']);
    $orario = $data_obj->format('H:i');
    $colore = ($i['risolto'] == 0) ? 'red' : 'orange';
    $stato_testo = ($i['risolto'] == 0) ? 'Non Risolto' : 'In Corso';
    
    $eventi[] = [
        'title' => $orario . ' ' . $i['cliente'],
        'start' => $i['data_intervento'],
        'backgroundColor' => '#ffffff',
        'borderColor' => '#94a3b8',
        'textColor' => '#0f172a',
        'extendedProps' => [
            'cliente' => $i['cliente'], 'tecnico' => $i['tecnico'], 'servizio' => $i['servicio'],
            'tipo' => $i['tipo'], 'costo' => $i['costo'], 'ore' => $i['ore_da_fatturare'], 'note' => $i['note'],
            'stato_colore' => $colore,
            'stato_testo' => $stato_testo,
            'isIntervento' => true,
            'isPlaceholder' => false
        ]
    ];
}

// Estrazione scadenze revisione Asset (Colore sfondo calendario: Giallo)
$stmt_asset = $pdo->query("SELECT a.*, c.ragione_sociale AS cliente 
                           FROM asset a 
                           LEFT JOIN clienti c ON a.cliente_id = c.id 
                           WHERE a.data_revisione IS NOT NULL 
                             AND a.data_revisione != '' 
                             AND a.data_revisione != '0000-00-00'");
$asset_revisioni = $stmt_asset->fetchAll(PDO::FETCH_ASSOC);

foreach ($asset_revisioni as $a) {
    $eventi[] = [
        'title' => 'REV: ' . $a['codice'] . ' - ' . $a['cliente'],
        'start' => $a['data_revisione'],
        'backgroundColor' => '#fef08a',
        'borderColor' => '#eab308',
        'textColor' => '#713f12',
        'extendedProps' => [
            'cliente' => ($a['cliente'] ? $a['cliente'] : 'N/A') . ' (' . $a['codice'] . ')',
            'tecnico' => 'N/A',
            'servizio' => 'Revisione Asset (' . trim($a['marca'] . ' ' . $a['modello']) . ')',
            'tipo' => 'Revisione Asset',
            'costo' => '0.00',
            'ore' => '0.0',
            'note' => 'Scadenza revisione asset: ' . $a['codice'] . ($a['descrizione'] ? ' - ' . $a['descrizione'] : '') . ($a['note'] ? "\nNote Asset: " . $a['note'] : ''),
            'stato_colore' => '#eab308',
            'stato_testo' => 'Scadenza Revisione',
            'isIntervento' => false,
            'isPlaceholder' => false
        ]
    ];
}

// Lettura avanzata di scacli.xls (Supporto nativo XML / XLSX ZIP e CSV)
$scacli_file = __DIR__ . '/scacli.xls';
$righe_scadenza = [];

if (file_exists($scacli_file)) {
    $zip = new ZipArchive();
    if ($zip->open($scacli_file) === TRUE) {
        $sharedStrings = [];
        
        // 1. Carica stringhe condivise se presenti
        if (($indexStr = $zip->locateName('xl/sharedStrings.xml')) !== false) {
            $xmlStrContent = $zip->getFromIndex($indexStr);
            $xmlStrContent = preg_replace('/xmlns="[^"]+"/', '', $xmlStrContent);
            $xmlStrObj = @simplexml_load_string($xmlStrContent);
            if ($xmlStrObj && isset($xmlStrObj->si)) {
                foreach ($xmlStrObj->si as $si) {
                    $sharedStrings[] = (string)($si->t ?? '');
                }
            }
        }

        // 2. Parsa il foglio principale di lavoro (sheet1.xml)
        if (($indexSheet = $zip->locateName('xl/worksheets/sheet1.xml')) !== false) {
            $sheetContent = $zip->getFromIndex($indexSheet);
            $sheetContent = preg_replace('/xmlns="[^"]+"/', '', $sheetContent);
            $sheetXml = @simplexml_load_string($sheetContent);
            
            if ($sheetXml && isset($sheetXml->sheetData->row)) {
                foreach ($sheetXml->sheetData->row as $rIndex => $row) {
                    if ($rIndex === 0) continue; // Salta riga intestazione
                    
                    $colData = [];
                    if (isset($row->c)) {
                        foreach ($row->c as $c) {
                            $rRef = (string)$c['r'];
                            $colLetter = preg_replace('/[0-9]/', '', $rRef);
                            $tType = (string)$c['t'];

                            $val = '';
                            if (isset($c->is->t)) {
                                $val = (string)$c->is->t;
                            } elseif (isset($c->v)) {
                                $val = (string)$c->v;
                                if ($tType === 's' && is_numeric($val) && isset($sharedStrings[(int)$val])) {
                                    $val = $sharedStrings[(int)$val];
                                }
                            }
                            $colData[$colLetter] = trim($val);
                        }
                    }

                    if (!empty($colData['B']) && !empty($colData['E'])) {
                        $righe_scadenza[] = [
                            'cliente' => $colData['B'] ?? '',
                            'datadoc' => $colData['D'] ?? '',
                            'datasca' => $colData['E'] ?? '',
                            'totale'  => $colData['F'] ?? '',
                            'mail'    => $colData['H'] ?? ''
                        ];
                    }
                }
            }
        }
        $zip->close();
    } else {
        // Fallback: Lettura come testo/CSV per file non-ZIP
        $contenuto = file_get_contents($scacli_file);
        $contenuto = str_replace("\0", "", $contenuto);
        $contenuto = str_replace(["\r\n", "\r"], "\n", $contenuto);
        $righe = explode("\n", $contenuto);
        
        foreach ($righe as $idx => $linea) {
            if ($idx === 0) continue;
            $linea = trim($linea);
            if (empty($linea)) continue;
            
            $delimitatori = ["\t", ';', ',', '|'];
            $r = [];
            foreach ($delimitatori as $deliv) {
                if (strpos($linea, $deliv) !== false) {
                    $campi = explode($deliv, $linea);
                    if (count($campi) >= 5) {
                        $r = $campi;
                        break;
                    }
                }
            }
            if (empty($r)) continue;

            $r = array_map(function($val) {
                return trim(trim($val, '"'), "'");
            }, $r);
            
            if (!empty($r[1]) && !empty($r[4])) {
                $righe_scadenza[] = [
                    'cliente' => $r[1] ?? '',
                    'datadoc' => $r[3] ?? '',
                    'datasca' => $r[4] ?? '',
                    'totale'  => $r[5] ?? '',
                    'mail'    => $r[7] ?? ''
                ];
            }
        }
    }

    // Mappatura ed elaborazione delle date per il calendario
    $oggi_obj = new DateTime();
    $oggi_obj->setTime(0, 0, 0);
    $oggi_ita = $oggi_obj->format('d/m/Y');

    foreach ($righe_scadenza as $scad) {
        $datasca_raw = trim($scad['datasca']);
        $cliente = trim($scad['cliente']);

        if (!empty($datasca_raw) && !empty($cliente)) {
            $datasca_raw = str_replace(['-', '.', ' '], '/', $datasca_raw);
            
            $dt = DateTime::createFromFormat('d/m/Y', $datasca_raw);
            if (!$dt) {
                $dt = DateTime::createFromFormat('d/m/y', $datasca_raw);
            }
            if (!$dt) {
                $dt = DateTime::createFromFormat('Y/m/d', $datasca_raw);
            }
            
            if ($dt) {
                $dt->setTime(0, 0, 0);
                $datasca_ita = $dt->format('d/m/Y');
                $fecha_iso = $dt->format('Y-m-d');
                
                // Colore sfondo sul calendario: ROSSO se <= oggi, VERDE se > oggi
                $colore_scadenza = ($dt <= $oggi_obj) ? '#ef4444' : '#22c55e';
                $bg_scadenza = ($dt <= $oggi_obj) ? '#fee2e2' : '#dcfce7';
                $text_scadenza = ($dt <= $oggi_obj) ? '#991b1b' : '#166534';
                
                $eventi[] = [
                    'title' => 'SCA: ' . $cliente . ' (€ ' . $scad['totale'] . ')',
                    'start' => $fecha_iso,
                    'backgroundColor' => $bg_scadenza,
                    'borderColor' => $colore_scadenza,
                    'textColor' => $text_scadenza,
                    'extendedProps' => [
                        'cliente' => $cliente,
                        'tecnico' => 'N/A',
                        'servizio' => 'Scadenza Pagamento',
                        'tipo' => 'Scadenza Cliente',
                        'costo' => $scad['totale'],
                        'ore' => '0.0',
                        'note' => "Scadenza Cliente: " . $cliente . "\nData Scadenza: " . $datasca_ita . " (Oggi: " . $oggi_ita . ")\nData Doc: " . $scad['datadoc'] . "\nImporto: € " . $scad['totale'] . ($scad['mail'] ? "\nEmail: " . $scad['mail'] : ''),
                        'stato_colore' => $colore_scadenza,
                        'stato_testo' => 'Scadenza Cliente',
                        'isIntervento' => false,
                        'isPlaceholder' => false
                    ]
                ];
            }
        }
    }
}

$clienti = $pdo->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale")->fetchAll();
$tecnici = $pdo->query("SELECT id, nome FROM tecnici ORDER BY nome")->fetchAll();
$servizi = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll();
$tipi    = $pdo->query("SELECT id, tipo FROM tipi_intervento ORDER BY tipo")->fetchAll();
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Calendario Interventi e Scadenze</title>
    <script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js'></script>
    <style>
        :root {
            --primary-color: #2563eb;
            --primary-hover: #1d4ed8;
            --bg-color: #f8fafc;
            --card-bg: #ffffff;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --border-color: #e2e8f0;
            --fc-border-color: #94a3b8; /* Griglia giorni più calcata */
        }

        body { 
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; 
            padding: 16px; 
            background-color: var(--bg-color) !important; 
            color: var(--text-main);
            min-height: 100vh; 
            margin: 0; 
            box-sizing: border-box; 
        }

        #calendar { 
            max-width: 1400px; 
            margin: 0 auto; 
            background: var(--card-bg); 
            padding: 20px; 
            border-radius: 12px; 
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05); 
            border: 1px solid var(--border-color);
        }

        /* Stili per i pulsanti di filtro nella toolbar */
        .toolbar-filter-btn {
            background-color: #ffffff;
            color: var(--text-main);
            border: 1px solid var(--border-color);
            padding: 5px 10px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            transition: all 0.2s;
        }
        .toolbar-filter-btn:hover {
            background-color: #f1f5f9;
            border-color: var(--primary-color);
        }
        .toolbar-filter-btn.active {
            background-color: var(--primary-color);
            color: #ffffff;
            border-color: var(--primary-color);
        }
        
        /* Sfondo celeste chiaro sfumato dall'alto in basso per i giorni del calendario e griglia più calcata */
        .fc .fc-daygrid-day { 
            min-height: 120px !important; 
            background: linear-gradient(to bottom, #e0f7fa, #b3e5fc) !important;
        }

        /* Evidenziazione specifica per il giorno corrente (Oggi) verde chiaro sfumato dal basso verso l'alto */
        .fc .fc-daygrid-day.fc-day-today {
            background: linear-gradient(to top, #dcfce7, #f0fdf4) !important;
        }
        .fc .fc-daygrid-day.fc-day-today .fc-daygrid-day-number {
            color: #166534 !important;
        }

        /* Rafforzamento dei bordi della griglia FullCalendar */
        .fc-theme-standard, .fc-theme-standard td, .fc-theme-standard th, .fc-theme-standard .fc-scrollgrid {
            border-color: #94a3b8 !important;
        }

        .fc-event-main { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; padding: 2px 4px; border-radius: 4px; cursor: pointer; }
        .fc-daygrid-event { white-space: nowrap; overflow: hidden; border-radius: 4px; }
        .fc-list-event-graphic { display: none !important; }

        /* FullCalendar Customization for Professional Look */
        .fc .fc-button-primary {
            background-color: var(--primary-color) !important;
            border-color: var(--primary-color) !important;
            font-weight: 500;
            border-radius: 6px !important;
            padding: 6px 12px !important;
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            transition: background-color 0.2s;
        }
        .fc .fc-button-primary:hover {
            background-color: var(--primary-hover) !important;
            border-color: var(--primary-hover) !important;
        }
        .fc .fc-button-primary:not(:disabled).fc-button-active, 
        .fc .fc-button-primary:not(:disabled):active {
            background-color: var(--primary-hover) !important;
        }
        .fc-toolbar-title {
            font-size: 1.15rem !important;
            font-weight: 600;
            color: var(--text-main);
            margin-left: 8px;
            margin-right: 8px;
            text-transform: capitalize; /* Inizializza con lettera maiuscola */
            white-space: nowrap !important;
        }

        /* Forzatura elementi toolbar su unica riga */
        .fc .fc-toolbar {
            display: flex !important;
            flex-wrap: nowrap !important;
            align-items: center !important;
            justify-content: space-between !important;
        }

        .fc .fc-toolbar-chunk {
            display: flex !important;
            align-items: center !important;
            flex-wrap: nowrap !important;
            white-space: nowrap !important;
        }

        @media (min-width: 769px) {
            body { height: 100vh; overflow: hidden; }
            #calendar { height: 85vh !important; }
            .fc .fc-daygrid-day { min-height: unset !important; }
        }

        @media (max-width: 768px) and (orientation: portrait) {
            body { padding: 8px; }
            #calendar { min-height: 700px; padding-top: 130px !important; padding-left: 10px; padding-right: 10px; }
            
            .fc .fc-toolbar, #calendar .fc-toolbar { 
                display: flex !important; 
                flex-wrap: nowrap !important;
                justify-content: space-between !important; 
                align-items: center !important; 
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                right: 0 !important;
                width: 100% !important;
                background: #ffffff !important;
                z-index: 999 !important;
                padding: 12px 10px !important;
                margin: 0 !important;
                border-bottom: 1px solid var(--border-color);
                box-sizing: border-box !important;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            }
            
            .fc .fc-toolbar-chunk { 
                display: flex !important; 
                flex-wrap: nowrap !important; 
                align-items: center !important; 
                white-space: nowrap !important;
                gap: 4px !important;
            }
            .fc .fc-toolbar-chunk:nth-child(1) { justify-content: flex-start !important; overflow-x: auto; }
            .fc .fc-toolbar-chunk:nth-child(2) { justify-content: center !important; overflow-x: auto; }
            .fc .fc-toolbar-chunk:nth-child(3) { justify-content: flex-end !important; }
            .fc-event { font-size: 0.85em; }
        }

        @media (max-width: 950px) and (orientation: landscape) {
            #calendar { padding-top: 75px !important; }
            
            .fc .fc-toolbar, #calendar .fc-toolbar { 
                display: flex !important; 
                flex-direction: row !important; 
                flex-wrap: nowrap !important;
                justify-content: space-between !important; 
                align-items: center !important; 
                position: fixed !important;
                top: 0 !important;
                left: 0 !important;
                right: 0 !important;
                width: 100% !important;
                background: #ffffff !important;
                z-index: 999 !important;
                padding: 8px 15px !important;
                margin: 0 !important;
                border-bottom: 1px solid var(--border-color);
                box-sizing: border-box !important;
                box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
            }
            
            .fc .fc-toolbar-chunk { 
                display: flex !important; 
                flex-wrap: nowrap !important; 
                align-items: center !important; 
                white-space: nowrap !important;
                gap: 4px !important; 
            }
            .fc .fc-toolbar-chunk:nth-child(1) { justify-content: flex-start !important; flex-grow: 1; overflow-x: auto; }
            .fc .fc-toolbar-chunk:nth-child(2) { justify-content: center !important; overflow-x: auto; }
            .fc .fc-toolbar-chunk:nth-child(3) { justify-content: flex-end !important; }
            .fc-event { font-size: 0.8em; }
        }

        /* Modern Professional Modals & Tooltips */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(15, 23, 42, 0.5); backdrop-filter: blur(2px); }
        .modal-content { 
            background: #ffffff; 
            margin: 4% auto; 
            padding: 24px; 
            border-radius: 12px; 
            width: 90%; 
            max-width: 520px; 
            max-height: 85vh; 
            overflow-y: auto; 
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04); 
            border: 1px solid var(--border-color);
        }
        .modal-content h3 {
            margin-top: 0;
            font-size: 1.25rem;
            font-weight: 600;
            color: var(--text-main);
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 12px;
        }
        .close { float: right; cursor: pointer; font-size: 24px; color: var(--text-muted); font-weight: 300; line-height: 1; transition: color 0.2s; }
        .close:hover { color: var(--text-main); }
        
        /* Custom Hover Tooltip */
        #custom-tooltip {
            display: none;
            position: absolute;
            z-index: 1100;
            background: #ffffff;
            border: 1px solid var(--border-color);
            padding: 14px 18px;
            border-radius: 10px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            width: 320px;
            pointer-events: none;
            font-size: 13px;
            color: var(--text-main);
            font-weight: bold;
        }
        #custom-tooltip h4 {
            margin: 0 0 10px 0;
            font-size: 14px;
            font-weight: bold;
            color: var(--primary-color);
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 6px;
        }
        #custom-tooltip p {
            margin: 6px 0;
            display: flex;
            justify-content: space-between;
        }
        #custom-tooltip p strong {
            font-weight: bold;
            margin-right: 10px;
        }
        #custom-tooltip .tooltip-note {
            display: block;
            margin-top: 8px;
            background: #f8fafc;
            padding: 6px 8px;
            border-radius: 6px;
            border: 1px solid var(--border-color);
            white-space: pre-wrap;
            max-height: 80px;
            overflow-y: auto;
            font-weight: bold;
        }

        label { display: block; margin-top: 12px; font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: 0.025em; color: var(--text-muted); }
        input, select, textarea { 
            width: 100%; 
            padding: 10px 12px; 
            margin-top: 4px; 
            border: 1px solid var(--border-color); 
            border-radius: 6px; 
            box-sizing: border-box; 
            font-size: 14px;
            color: var(--text-main);
            background-color: #fff;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        input:focus, select:focus, textarea:focus {
            outline: none;
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }
        
        .detail-field { 
            padding: 10px 12px; 
            background: #f8fafc; 
            border: 1px solid var(--border-color); 
            border-radius: 6px; 
            margin-top: 4px; 
            font-size: 14px; 
            color: var(--text-main);
        }
        
        .asset-item { display: flex; flex-direction: column; margin-bottom: 8px; border-bottom: 1px solid var(--border-color); padding: 10px 0; }
        .asset-row { display: flex; align-items: center; gap: 10px; }
        .asset-row input[type="checkbox"] { width: 18px; height: 18px; cursor: pointer; flex-shrink: 0; accent-color: var(--primary-color); }
        .asset-info { font-size: 0.85em; color: var(--text-muted); margin-left: 28px; }
        
        .indicatore-stato { height: 8px; width: 8px; border-radius: 50%; display: inline-block; margin-right: 6px; flex-shrink: 0; }
        
        /* Form Buttons */
        button[type="submit"], .modal-content button[type="button"] {
            padding: 10px 16px;
            font-size: 14px;
            font-weight: 500;
            border-radius: 6px;
            cursor: pointer;
            border: 1px solid transparent;
            transition: background-color 0.2s, opacity 0.2s;
        }
        .modal-content button[type="submit"], .modal-content button.btn-primary {
            background-color: var(--primary-color);
            color: #ffffff;
        }
        .modal-content button[type="submit"]:hover, .modal-content button.btn-primary:hover {
            background-color: var(--primary-hover);
        }
        .modal-content button.btn-secondary {
            background-color: #f1f5f9;
            color: var(--text-main);
            border-color: var(--border-color);
        }
        .modal-content button.btn-secondary:hover {
            background-color: #e2e8f0;
        }
        .modal-content button.btn-danger {
            background-color: #fee2e2;
            color: #991b1b;
            border-color: #fecaca;
        }
        .modal-content button.btn-danger:hover {
            background-color: #fecaca;
        }
    </style>
</head>
<body>

    <div id='calendar'></div>

    <!-- Tooltip fluttuante al passaggio del mouse -->
    <div id="custom-tooltip">
        <h4 id="tip_titolo">Dettagli</h4>
        <p><strong>Data:</strong> <span id="tip_data"></span></p>
        <p><strong>Cliente:</strong> <span id="tip_cliente"></span></p>
        <p><strong>Tecnico:</strong> <span id="tip_tecnico"></span></p>
        <p><strong>Servizio:</strong> <span id="tip_servizio"></span></p>
        <p><strong>Tipo:</strong> <span id="tip_tipo"></span></p>
        <p><strong>Stato:</strong> <span id="tip_stato"></span></p>
        <p><strong>Costo:</strong> € <span id="tip_costo"></span></p>
        <p><strong>Ore:</strong> <span id="tip_ore"></span></p>
        <div id="tip_note_container">
            <strong style="font-size: 11px; text-transform: uppercase;">Note:</strong>
            <span id="tip_note" class="tooltip-note"></span>
        </div>
    </div>

    <!-- Modale Nuovo Intervento -->
    <div id="nuovoInterventoModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="chiudiModale('nuovoInterventoModal')">&times;</span>
            <h3>Nuovo Intervento</h3>
            <form id="formNuovoIntervento" action="salva_intervento.php" method="POST" autocomplete="off">
                <input type="hidden" name="data_intervento" id="ins_data">
                <label>Cliente:</label>
                <select name="cliente_id" id="ins_cliente" required>
                    <option value="">Seleziona...</option>
                    <?php foreach($clienti as $c) echo "<option value='{$c['id']}'>{$c['ragione_sociale']}</option>"; ?>
                </select>
                <button type="button" class="btn-secondary" onclick="apriFinestraAsset()" style="margin: 12px 0; width: 100%;">Gestisci Asset</button>
                <label>Tecnico:</label>
                <select name="tecnico_id" id="ins_tecnico" required><option value="">Seleziona...</option><?php foreach($tecnici as $t) echo "<option value='{$t['id']}'>{$t['nome']}</option>"; ?></select>
                <label>Servizio:</label>
                <select name="servizio_id" id="ins_servizio" required><option value="">Seleziona...</option><?php foreach($servizi as $s) echo "<option value='{$s['id']}'>{$s['nome_servizio']}</option>"; ?></select>
                <label>Tipo Intervento:</label>
                <select name="tipo_id" id="ins_tipo" required><option value="">Seleziona...</option><?php foreach($tipi as $t) echo "<option value='{$t['id']}'>{$t['tipo']}</option>"; ?></select>
                <label>Stato:</label>
                <select name="risolto" id="ins_risolto" required>
                    <option value="0">Non Risolto (Rosso)</option>
                    <option value="2">In Corso (Arancione)</option>
                </select>
                <label>Costo (€):</label>
                <input type="number" step="0.01" name="costo" id="ins_costo" value="0.00">
                <label>Ore da fatturare:</label>
                <input type="number" step="0.5" name="ore_da_fatturare" id="ins_ore" value="0.0" required>
                <label>Note:</label>
                <textarea name="note" id="ins_note" rows="3"></textarea>
                <div style="display: flex; gap: 10px; margin-top: 20px;">
                    <button type="submit" class="btn-primary" style="flex: 2;">Salva Intervento</button>
                    <button type="button" class="btn-danger" style="flex: 1;" onclick="chiudiModale('nuovoInterventoModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modale Dettaglio Evento -->
    <div id="dettaglioInterventoModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="chiudiModale('dettaglioInterventoModal')">&times;</span>
            <h3>Dettaglio Evento</h3>
            
            <label>Data:</label>
            <div id="det_data" class="detail-field"></div>
            
            <label>Cliente:</label>
            <div id="det_cliente" class="detail-field"></div>
            
            <label>Tecnico:</label>
            <div id="det_tecnico" class="detail-field"></div>
            
            <label>Servizio:</label>
            <div id="det_servizio" class="detail-field"></div>
            
            <label>Tipo:</label>
            <div id="det_tipo" class="detail-field"></div>
            
            <label>Stato:</label>
            <div id="det_stato" class="detail-field"></div>
            
            <label>Costo (€):</label>
            <div id="det_costo" class="detail-field"></div>
            
            <label>Ore da fatturare:</label>
            <div id="det_ore" class="detail-field"></div>
            
            <label>Note:</label>
            <div id="det_note" class="detail-field" style="white-space: pre-wrap; max-height: 150px; overflow-y: auto;"></div>
            
            <div style="margin-top: 20px;">
                <button type="button" class="btn-secondary" onclick="chiudiModale('dettaglioInterventoModal')" style="width: 100%;">Chiudi</button>
            </div>
        </div>
    </div>

    <!-- Modale Seleziona Asset -->
    <div id="selezionaAssetModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="chiudiModale('selezionaAssetModal')">&times;</span>
            <h3>Seleziona Asset</h3>
            <div id="lista_assets_container"></div>
            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button type="button" class="btn-primary" onclick="importaAssetInNote()" style="flex: 2;">Importa Selezionati</button>
                <button type="button" class="btn-danger" onclick="chiudiModale('selezionaAssetModal')" style="flex: 1;">Annulla</button>
            </div>
        </div>
    </div>

    <script>
      var calendar;
      var currentFilter = 'tutto';

      function chiudiModale(id) { document.getElementById(id).style.display = 'none'; }

      function filtraEventi(tipo, btn) {
          currentFilter = tipo;
          document.querySelectorAll('.toolbar-filter-btn').forEach(b => b.classList.remove('active'));
          if (btn) {
              btn.classList.add('active');
          } else {
              let targetBtn = document.querySelector(`.toolbar-filter-btn[onclick*="'${tipo}'"]`);
              if (targetBtn) targetBtn.classList.add('active');
          }
          if (calendar) {
              calendar.refetchEvents();
          }
      }

      function injectFilterButtons() {
          let chunks = document.querySelectorAll('.fc-toolbar-chunk');
          if (chunks.length >= 2 && !document.getElementById('toolbar-filters-wrapper')) {
              let centerChunk = chunks[1];
              let wrapper = document.createElement('div');
              wrapper.id = 'toolbar-filters-wrapper';
              wrapper.style.display = 'inline-flex';
              wrapper.style.alignItems = 'center';
              wrapper.style.gap = '6px';
              
              wrapper.innerHTML = `
                  <button type="button" class="toolbar-filter-btn ${currentFilter === 'tutto' ? 'active' : ''}" onclick="filtraEventi('tutto', this)">Tutto</button>
                  <button type="button" class="toolbar-filter-btn ${currentFilter === 'scadenza' ? 'active' : ''}" onclick="filtraEventi('scadenza', this)">Scadenza</button>
                  <button type="button" class="toolbar-filter-btn ${currentFilter === 'asset' ? 'active' : ''}" onclick="filtraEventi('asset', this)">Asset</button>
                  <button type="button" class="toolbar-filter-btn ${currentFilter === 'interventi' ? 'active' : ''}" onclick="filtraEventi('interventi', this)">Interventi</button>
              `;
              
              centerChunk.appendChild(wrapper);
          }
      }

      function formattaDataEur(dateStr) {
          if (!dateStr) return 'N/A';
          let parts = dateStr.split('T');
          let datePart = parts[0];
          let timePart = parts[1] ? parts[1].substring(0, 5) : '';
          let dateSplits = datePart.split('-');
          if (dateSplits.length === 3) {
              let formattedDate = `${dateSplits[2]}/${dateSplits[1]}/${dateSplits[0]}`;
              return timePart ? `${formattedDate} ${timePart}` : formattedDate;
          }
          return dateStr;
      }

      function apriFinestraAsset() {
          var clienteId = document.getElementById('ins_cliente').value;
          if(!clienteId) { alert("Seleziona prima un cliente"); return; }
          fetch('get_assets.php?cliente_id=' + clienteId)
              .then(r => r.json())
              .then(data => {
                  var container = document.getElementById('lista_assets_container');
                  container.innerHTML = '';
                  let oggi = new Date().toISOString().split('T')[0];
                  data.forEach(a => {
                      let statoGaranzia = (a.data_garanzia_fine >= oggi) ? 'Attivo' : 'Non Attivo';
                      container.innerHTML += `
                        <div class="asset-item">
                            <div class="asset-row">
                                <input type="checkbox" class="chk-asset" value="${a.id}" data-codice="${a.codice}" data-rev="${formattaDataEur(a.data_revisione)}" data-gar="${formattaDataEur(a.data_garanzia_fine)}" data-stato="${statoGaranzia}">
                                <span><strong>${a.codice}</strong> - ${a.marca} ${a.modello}</span>
                            </div>
                            <div class="asset-info">
                                Rev: ${formattaDataEur(a.data_revisione) || 'N/A'} | Gar: ${formattaDataEur(a.data_garanzia_fine) || 'N/A'} | Stato: <strong>${statoGaranzia}</strong>
                            </div>
                        </div>`;
                  });
                  document.getElementById('selezionaAssetModal').style.display = 'block';
              });
      }

      function importaAssetInNote() {
          var chks = document.querySelectorAll('.chk-asset:checked');
          var note = document.getElementById('ins_note');
          chks.forEach(c => { note.value += `\n[Asset: ${c.dataset.codice} | Rev: ${c.dataset.rev} | Gar: ${c.dataset.gar} | Stato: ${c.dataset.stato}]`; });
          chiudiModale('selezionaAssetModal');
      }

      function fnPortaAIOggi() {
          if (window.innerWidth <= 768) {
              let oggi = new Date();
              let y = oggi.getFullYear();
              let m = String(oggi.getMonth() + 1).padStart(2, '0');
              let d = String(oggi.getDate()).padStart(2, '0');
              let oggiStr = `${y}-${m}-${d}`;
              
              let elementoOggi = document.querySelector(`[data-date="${oggiStr}"]`);
              if (elementoOggi) {
                  let headerOffset = 140;
                  let elementPosition = elementoOggi.getBoundingClientRect().top;
                  let offsetPosition = elementPosition + window.pageYOffset - headerOffset;
                  
                  window.scrollTo({
                      top: offsetPosition,
                      behavior: 'smooth'
                  });
              }
          }
      }

      document.addEventListener('DOMContentLoaded', function() {
        function getVistaPreferita() {
            return window.innerWidth <= 768 ? 'listMonth' : 'dayGridMonth';
        }

        calendar = new FullCalendar.Calendar(document.getElementById('calendar'), {
          initialView: getVistaPreferita(), 
          locale: 'it',
          headerToolbar: {
              left: 'prev,next title today',
              center: '',
              right: 'dayGridMonth,listMonth'
          },
          buttonText: {
              today: 'Oggi',
              month: 'Mese',
              list: 'Lista'
          },
          datesSet: function(info) {
              setTimeout(() => {
                  injectFilterButtons();
                  fnPortaAIOggi();
              }, 150);
          },
          events: function(fetchInfo, successCallback, failureCallback) {
              let baseEvents = <?php echo json_encode($eventi); ?>;
              
              // Filtraggio degli eventi in base al pulsante attivo
              let filteredBaseEvents = baseEvents.filter(e => {
                  if (currentFilter === 'tutto') return true;
                  if (currentFilter === 'interventi') return e.extendedProps && e.extendedProps.isIntervento === true;
                  if (currentFilter === 'asset') return e.extendedProps && e.extendedProps.tipo === 'Revisione Asset';
                  if (currentFilter === 'scadenza') return e.extendedProps && e.extendedProps.tipo === 'Scadenza Cliente';
                  return true;
              });

              let extendedEvents = [...filteredBaseEvents];
              let viewType = this.view ? this.view.type : getVistaPreferita();
              
              if (viewType === 'listMonth' && (currentFilter === 'tutto' || currentFilter === 'interventi')) {
                  let current = new Date(fetchInfo.start);
                  let end = new Date(fetchInfo.end);
                  
                  while (current < end) {
                      let y = current.getFullYear();
                      let m = String(current.getMonth() + 1).padStart(2, '0');
                      let d = String(current.getDate()).padStart(2, '0');
                      let dateStr = `${y}-${m}-${d}`;
                      
                      extendedEvents.push({
                          title: '+ Nuovo Intervento',
                          start: dateStr,
                          allDay: true,
                          extendedProps: { isPlaceholder: true }
                      });
                      current.setDate(current.getDate() + 1);
                  }
              }
              successCallback(extendedEvents);
          },
          eventContent: function(arg) {
            let container = document.createElement('div');
            container.className = 'fc-event-main';
            
            if (arg.event.extendedProps.isPlaceholder) {
                container.innerHTML = `<span style="color: var(--primary-color); font-weight: 600; cursor: pointer;">${arg.event.title}</span>`;
                return { domNodes: [container] };
            }
            
            let testoDaMostrare = arg.event.title;
            let textColor = arg.event.textColor || 'inherit';
            
            if (arg.view.type === 'listMonth') {
                textColor = '#1e293b';
            }

            container.style.color = textColor;

            let fontStyle = arg.event.extendedProps.isIntervento ? 'font-weight: 600;' : '';

            container.innerHTML = `<span class="indicatore-stato" style="background-color: ${arg.event.extendedProps.stato_colore};"></span><span style="overflow:hidden; text-overflow:ellipsis; ${fontStyle}">${testoDaMostrare}</span>`;
            return { domNodes: [container] };
          },
          eventMouseEnter: function(info) {
              if (info.event.extendedProps.isPlaceholder) return;
              
              let props = info.event.extendedProps;
              let tooltip = document.getElementById('custom-tooltip');
              
              let eventBgColor = info.event.backgroundColor || '#ffffff';
              tooltip.style.backgroundColor = eventBgColor;
              if (info.event.textColor) {
                  tooltip.style.color = info.event.textColor;
              }
              
              document.getElementById('tip_titolo').innerText = props.servizio || 'Dettaglio Evento';
              document.getElementById('tip_data').innerText = formattaDataEur(info.event.startStr);
              document.getElementById('tip_cliente').innerText = props.cliente || 'N/A';
              document.getElementById('tip_tecnico').innerText = props.tecnico || 'N/A';
              document.getElementById('tip_servizio').innerText = props.servizio || 'N/A';
              document.getElementById('tip_tipo').innerText = props.tipo || 'N/A';
              document.getElementById('tip_stato').innerText = props.stato_testo || 'N/A';
              document.getElementById('tip_costo').innerText = props.costo || '0.00';
              document.getElementById('tip_ore').innerText = props.ore || '0.0';
              
              let noteEl = document.getElementById('tip_note');
              let noteContainer = document.getElementById('tip_note_container');
              if (props.note && props.note.trim() !== '') {
                  noteEl.innerText = props.note;
                  noteContainer.style.display = 'block';
              } else {
                  noteContainer.style.display = 'none';
              }
              
              tooltip.style.display = 'block';
              
              let tooltipWidth = tooltip.offsetWidth || 320;
              let tooltipHeight = tooltip.offsetHeight || 250;
              
              let mouseMoveHandler = function(e) {
                  let x = e.pageX + 15;
                  let y = e.pageY + 15;
                  
                  let inViewport = (y + tooltipHeight <= window.innerHeight) && 
                                   (x + tooltipWidth <= window.innerWidth) && 
                                   (e.pageY - tooltipHeight - 15 >= 0) && 
                                   (e.pageX >= 0);

                  if (!inViewport) {
                      tooltip.style.position = 'fixed';
                      tooltip.style.left = '50%';
                      tooltip.style.top = '50%';
                      tooltip.style.transform = 'translate(-50%, -50%)';
                  } else {
                      tooltip.style.position = 'absolute';
                      tooltip.style.transform = 'none';
                      if (x + tooltipWidth > window.innerWidth) {
                          x = e.pageX - tooltipWidth - 15;
                      }
                      tooltip.style.left = x + 'px';
                      tooltip.style.top = y + 'px';
                  }
              };
              
              document.addEventListener('mousemove', mouseMoveHandler);
              info.event.setExtendedProp('_mouseMoveHandler', mouseMoveHandler);
          },
          eventMouseLeave: function(info) {
              let tooltip = document.getElementById('custom-tooltip');
              tooltip.style.display = 'none';
              tooltip.style.position = 'absolute';
              tooltip.style.transform = 'none';
              tooltip.style.backgroundColor = '';
              tooltip.style.color = '';
              
              let handler = info.event.extendedProps._mouseMoveHandler;
              if (handler) {
                  document.removeEventListener('mousemove', handler);
              }
          },
          dateClick: function(info) {
              document.getElementById('formNuovoIntervento').reset();
              document.getElementById('ins_data').value = info.dateStr;
              document.getElementById('nuovoInterventoModal').style.display = 'block';
          },
          eventClick: function(info) {
              if (info.event.extendedProps.isPlaceholder) {
                  document.getElementById('formNuovoIntervento').reset();
                  document.getElementById('ins_data').value = info.event.startStr;
                  document.getElementById('nuovoInterventoModal').style.display = 'block';
                  info.jsEvent.preventDefault();
              } else {
                  let props = info.event.extendedProps;
                  
                  document.getElementById('det_data').innerText = formattaDataEur(info.event.startStr);
                  document.getElementById('det_cliente').innerText = props.cliente || 'N/A';
                  document.getElementById('det_tecnico').innerText = props.tecnico || 'N/A';
                  document.getElementById('det_servizio').innerText = props.servizio || 'N/A';
                  document.getElementById('det_tipo').innerText = props.tipo || 'N/A';
                  document.getElementById('det_stato').innerText = props.stato_testo || 'N/A';
                  document.getElementById('det_costo').innerText = props.costo || '0.00';
                  document.getElementById('det_ore').innerText = props.ore || '0.0';
                  document.getElementById('det_note').innerText = props.note || '';
                  
                  document.getElementById('dettaglioInterventoModal').style.display = 'block';
                  info.jsEvent.preventDefault();
              }
          }
        });
        calendar.render();
      });
    </script>
</body>
</html>
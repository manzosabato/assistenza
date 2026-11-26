<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// =========================================================
// SICUREZZA SERVER-SIDE - tutti i tecnici loggati, senza modificare altro
// 1) Devi essere loggato
// 2) Tecnico rivalidato dal DB a ogni richiesta (deve esistere, admin o no)
// 3) Nessun accesso anonimo - le scadenze le vedono tutti i tecnici, non solo admin
// Per questo endpoint AJAX non si fa redirect a login.php (la fetch lo seguirebbe e inserirebbe la pagina login nel modale):
// si risponde 403 con lo stesso stile HTML del modale scadenze.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    http_response_code(403);
    echo "<div style='display: flex; justify-content: space-between; align-items: center; padding: 10px;'>";
    echo "<p style='color:red; margin:0;'>🔒 Accesso negato. Devi essere loggato.</p>";
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo "</div>";
    exit;
}
// Tutti i tecnici loggati possono vedere le scadenze (admin o no).
// Si rivalida solo che il tecnico esista nel DB, NON si richiede abilitato=1.
$tecnicoIdScad = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoEsiste = false;
try {
    if ($tecnicoIdScad > 0 && file_exists(__DIR__ . '/db.php')) {
        require __DIR__ . '/db.php';
        $stmtS = $pdo->prepare("SELECT id FROM tecnici WHERE id = :id");
        $stmtS->execute([':id' => $tecnicoIdScad]);
        $rowS = $stmtS->fetch(PDO::FETCH_ASSOC);
        if ($rowS) {
            $tecnicoEsiste = true;
        }
    }
} catch (Throwable $e) {}
if (!$tecnicoEsiste) {
    http_response_code(403);
    echo "<div style='display: flex; justify-content: space-between; align-items: center; padding: 10px;'>";
    echo "<p style='color:red; margin:0;'>🔒 Accesso negato. Tecnico non riconosciuto.</p>";
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo "</div>";
    exit;
}

$codiceRichiesto = trim($_GET['codice'] ?? '');
if (empty($codiceRichiesto)) {
    echo "<div style='display: flex; justify-content: space-between; align-items: center; padding: 10px;'>";
    echo "<p style='color:red; margin:0;'>Nessun codice cliente specificato.</p>";
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo "</div>";
    exit;
}

$fileScadenze = 'scacli.xls';
if (!file_exists($fileScadenze)) {
    echo "<div style='display: flex; justify-content: space-between; align-items: center; padding: 10px;'>";
    echo "<p style='color:red; margin:0;'>File delle scadenze (scacli.xls) non trovato.</p>";
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo "</div>";
    exit;
}

$righeTrovate = [];

// Il file .xls è in realtà un file .xlsx (formato ZIP / OpenXML)
$zip = new ZipArchive();
if ($zip->open($fileScadenze) === TRUE) {
    // 1. Leggi le stringhe condivise (sharedStrings.xml)
    $sharedStrings = [];
    if (($index = $zip->locateName('xl/sharedStrings.xml')) !== false) {
        $xmlStrings = $zip->getFromIndex($index);
        $dom = new DOMDocument();
        @$dom->loadXML($xmlStrings);
        foreach ($dom->getElementsByTagName('t') as $node) {
            $sharedStrings[] = $node->textContent;
        }
    }

    // 2. Leggi il primo foglio di lavoro (sheet1.xml)
    $sheetName = 'xl/worksheets/sheet1.xml';
    if (($index = $zip->locateName($sheetName)) !== false) {
        $xmlSheet = $zip->getFromIndex($index);
        $domSheet = new DOMDocument();
        @$domSheet->loadXML($xmlSheet);
        
        $rows = $domSheet->getElementsByTagName('row');
        foreach ($rows as $row) {
            $rigaData = [];
            $cells = $row->getElementsByTagName('c');
            foreach ($cells as $cell) {
                $valore = '';
                $t = $cell->getAttribute('t');
                $vNodes = $cell->getElementsByTagName('v');
                if ($vNodes->length > 0) {
                    $v = $vNodes->item(0)->textContent;
                    if ($t === 's') {
                        // Valore mappato nelle stringhe condivise
                        $valore = $sharedStrings[intval($v)] ?? '';
                    } else {
                        $valore = $v;
                    }
                } else {
                    $isNodes = $cell->getElementsByTagName('t');
                    if ($isNodes->length > 0) {
                        $valore = $isNodes->item(0)->textContent;
                    }
                }
                $rigaData[] = trim($valore);
            }
            if (!empty(array_filter($rigaData))) {
                $righeTrovate[] = $rigaData;
            }
        }
    }
    $zip->close();
} else {
    // Fallback se il file non fosse un archivio ZIP valido
    $content = file_get_contents($fileScadenze);
    $lines = preg_split('/\r\n|\r|\n/', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) continue;
        $data = null;
        foreach (["\t", ";", ",", "|"] as $sep) {
            $testData = explode($sep, $line);
            if (count($testData) > 1) {
                $data = $testData;
                break;
            }
        }
        $righeTrovate[] = $data ? array_map('trim', $data) : [$line];
    }
}

// Cerca il codice nella prima colonna confrontandolo con il database
$risultatiCliente = [];
$ragioneSocialeCliente = '';

foreach ($righeTrovate as $riga) {
    if (!isset($riga[0])) continue;
    $codiceRiga = trim($riga[0]);
    
    // Confronto flessibile (testuale o numerico) sulla prima colonna
    if (
        strcasecmp($codiceRiga, $codiceRichiesto) === 0 || 
        (is_numeric($codiceRiga) && is_numeric($codiceRichiesto) && intval($codiceRiga) === intval($codiceRichiesto))
    ) {
        $risultatiCliente[] = $riga;
        if (empty($ragioneSocialeCliente) && isset($riga[1])) {
            $ragioneSocialeCliente = $riga[1];
        }
    }
}

// Stampa i risultati
if (!empty($risultatiCliente)) {
    // Mostra il cliente su una riga prima della tabella e il tasto chiudi a destra
    echo '<div style="margin-bottom: 12px; font-size: 13px; display: flex; justify-content: space-between; align-items: center;">';
    echo '<div>Cliente: <strong>' . htmlspecialchars($ragioneSocialeCliente ?: $codiceRichiesto) . '</strong> (Codice: ' . htmlspecialchars($codiceRichiesto) . ')</div>';
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo '</div>';

    // Mappatura delle colonne desiderate con l'aggiunta di Partita (indice 2)
    $colonneDaMostrare = [
        2 => 'Partita',
        3 => 'Data Emissione',
        4 => 'Scadenza',
        5 => 'Importo'
    ];

    echo '<div style="overflow-x:auto; width:100%;"><table style="width: auto; border-collapse: collapse; font-size: 12px; table-layout: fixed;">';
    echo '<colgroup>';
    echo '<col style="width: 85px;">';  // Partita
    echo '<col style="width: 95px;">';  // Data Emissione
    echo '<col style="width: 95px;">';  // Scadenza
    echo '<col style="width: 105px;">'; // Importo (dimensionato per valori fino a 999.999,99)
    echo '</colgroup>';
    
    echo '<thead><tr style="background:#f1f1f1;">';
    foreach ($colonneDaMostrare as $index => $titolo) {
        $align = ($titolo === 'Importo') ? 'text-align:right;' : 'text-align:left;';
        echo '<th style="border:1px solid #ddd; padding:6px; ' . $align . ' overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">' . htmlspecialchars($titolo) . '</th>';
    }
    echo '</tr></thead><tbody>';
    
    $oggi = new DateTime();
    $oggi->setTime(0, 0, 0);

    foreach ($risultatiCliente as $riga) {
        $scadenzaPassata = false;
        $valoreScadenza = $riga[4] ?? '';
        
        // Verifica se la data di scadenza è anteriore a quella odierna
        if (!empty($valoreScadenza)) {
            $dataScadenza = null;
            if (is_numeric($valoreScadenza) && intval($valoreScadenza) > 30000) {
                $unixTimestamp = (intval($valoreScadenza) - 25569) * 86400;
                $dataScadenza = new DateTime("@$unixTimestamp");
                $dataScadenza->setTime(0, 0, 0);
            } else {
                if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $valoreScadenza, $m)) {
                    $giorno = intval($m[1]);
                    $mese = intval($m[2]);
                    $anno = intval($m[3]);
                    $dataScadenza = DateTime::createFromFormat('Y-m-d', sprintf('%04d-%02d-%02d', $anno, $mese, $giorno));
                    if ($dataScadenza) {
                        $dataScadenza->setTime(0, 0, 0);
                    }
                }
            }

            if ($dataScadenza && $dataScadenza < $oggi) {
                $scadenzaPassata = true;
            }
        }

        echo '<tr>';
        foreach ($colonneDaMostrare as $index => $titolo) {
            $valore = $riga[$index] ?? '';
            
            // Formattazione numerica pulita per l'importo se è numerico
            if ($titolo === 'Importo' && is_numeric($valore)) {
                $valore = number_format(floatval($valore), 2, ',', '.');
            }

            $align = ($titolo === 'Importo') ? 'text-align:right;' : 'text-align:left;';
            $styleTd = 'border:1px solid #ddd; padding:6px; ' . $align . ' overflow:hidden; text-overflow:ellipsis; white-space:nowrap;';
            
            // Applica il rosso grassetto sia alla colonna "Scadenza" che alla colonna "Importo" se la scadenza è passata
            if ($scadenzaPassata && ($titolo === 'Scadenza' || $titolo === 'Importo')) {
                $styleTd .= ' color: red; font-weight: bold;';
            }

            echo '<td style="' . $styleTd . '">' . htmlspecialchars($valore) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
} else {
    echo '<div style="display: flex; justify-content: space-between; align-items: center; padding: 10px; color: #666; font-size: 13px;">';
    echo '<p style="margin:0;">Nessuna scadenza trovata per il codice cliente: <strong>' . htmlspecialchars($codiceRichiesto) . '</strong></p>';
    echo '<button type="button" onclick="chiudiModalScadenze()" style="background: #fff; color: #000; font-weight: bold; border: 1px solid #ccc; padding: 3px 10px; cursor: pointer; font-size: 12px; border-radius: 4px;">Chiudi</button>';
    echo '</div>';
}
?>
<?php
require 'db.php';
$percorsoDB = $dbPath ?? $dbPathPrincipale ?? null;
$dirDB = $percorsoDB ? dirname($percorsoDB) : '(non definito)';
$fileDB = $percorsoDB ? basename($percorsoDB) : '';
$pdo->exec("PRAGMA foreign_keys = ON");

function getTableLinks($pdo, $table, $allTableNames) {
    $links = ['references' => [], 'referenced_by' => []];
    try {
        $fks = $pdo->query("PRAGMA foreign_key_list(\"$table\")")->fetchAll(PDO::FETCH_ASSOC);
        foreach($fks as $fk){
            $links['references'][] = $fk['table'] . " ({$fk['from']} → {$fk['table']}.{$fk['to']})";
        }
    } catch(Exception $e) {}
    foreach($allTableNames as $other){
        if($other === $table) continue;
        try {
            $fks2 = $pdo->query("PRAGMA foreign_key_list(\"$other\")")->fetchAll(PDO::FETCH_ASSOC);
            foreach($fks2 as $fk){
                if($fk['table'] === $table){
                    $links['referenced_by'][] = "$other ({$other}.{$fk['from']} → {$table}.{$fk['to']})";
                }
            }
        } catch(Exception $e) {}
    }
    return $links;
}

$messaggio = "";

// --- AZIONE 1: GENERA DATABASE VUOTO ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_empty') {
    try {
        $customName = trim($_POST['empty_name'] ?? 'assistenza_vuoto.db');
        // sicurezza: solo nome file, niente path traversal
        $customName = basename($customName);
        if(empty($customName)) $customName = 'assistenza_vuoto.db';
        // forza estensione .db se non c'è
        if(!str_ends_with(strtolower($customName), '.db')) $customName .= '.db';

        // correzione typo comune richiesto: assisteza -> assistenza
        if($customName === 'assisteza_vuoto.db') $customName = 'assistenza_vuoto.db';

        $emptyPath = __DIR__ . DIRECTORY_SEPARATOR . $customName;

        // se esiste già, lo sovrascrivo
        if(file_exists($emptyPath)) unlink($emptyPath);

        $pdoEmpty = new PDO('sqlite:' . $emptyPath);
        $pdoEmpty->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoEmpty->exec("PRAGMA foreign_keys = OFF;");

        // prendo struttura tabelle sorgente
        $tables_sql = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $indexes_sql = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type='index' AND sql NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

        $createCount = 0;
        foreach($tables_sql as $t){
            if(empty($t['sql'])) continue;
            $pdoEmpty->exec($t['sql']);
            $createCount++;
        }
        foreach($indexes_sql as $idx){
            try { $pdoEmpty->exec($idx['sql']); } catch(Exception $e) { /* ignora indici duplicati */ }
        }

        $pdoEmpty->exec("PRAGMA foreign_keys = ON;");
        
        $size = file_exists($emptyPath) ? round(filesize($emptyPath)/1024, 2) . " KB" : "0 KB";
        $messaggio .= "<div style='background:#dbeafe;border:1px solid #93c5fd;padding:12px;border-radius:8px;margin:15px 0;color:#1e40af'>✅ Database vuoto generato: <b>$customName</b> ($createCount tabelle, $size)<br><small>Percorso: ".htmlspecialchars($emptyPath)."</small></div>";

    } catch(Exception $e){
        $messaggio .= "<div style='background:#fee2e2;border:1px solid #fca5a5;padding:12px;border-radius:8px;margin:15px 0'>❌ Errore generazione DB vuoto: ".htmlspecialchars($e->getMessage())."</div>";
    }
}

// --- AZIONE 2: CANCELLAZIONE TABELLE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    try {
        $valid = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $da_cancellare = isset($_POST['tables']) ? array_intersect($_POST['tables'], $valid) : [];

        $cancellate = []; $bloccate = [];
        foreach($da_cancellare as $name){
            $links = getTableLinks($pdo, $name, $valid);
            $isLinked = !empty($links['references']) || !empty($links['referenced_by']);
            if($isLinked){
                $motivo = [];
                if(!empty($links['references'])) $motivo[] = "dipende da: ".implode(", ", $links['references']);
                if(!empty($links['referenced_by'])) $motivo[] = "usata da: ".implode(", ", $links['referenced_by']);
                $bloccate[] = "<b>$name</b> (".implode(" | ", $motivo).")";
            } else {
                $pdo->exec("DROP TABLE IF EXISTS \"$name\"");
                $cancellate[] = $name;
            }
        }
        if(!empty($cancellate)) $messaggio .= "<div style='background:#dcfce7;border:1px solid #86efac;padding:12px;border-radius:8px;margin:15px 0;color:#166534'>✅ Cancellate: <b>".htmlspecialchars(implode(", ", $cancellate))."</b></div>";
        if(!empty($bloccate)) $messaggio .= "<div style='background:#fee2e2;border:1px solid #fca5a5;padding:12px;border-radius:8px;margin:15px 0;color:#991b1b'>⛔ Bloccate perché collegate:<br>".implode("<br>", $bloccate)."</div>";
    } catch(Exception $e){
        $messaggio .= "<div style='background:#fee2e2;border:1px solid #fca5a5;padding:12px;border-radius:8px;margin:15px 0'>❌ Errore cancellazione: ".htmlspecialchars($e->getMessage())."</div>";
    }
}

echo "<h1>📦 Database assistenza.db - Gestione Completa</h1><style>body{font-family:Arial;padding:20px;max-width:1150px;margin:auto} table{border-collapse:collapse;width:100%;margin:10px 0} th,td{border:1px solid #ccc;padding:6px;font-size:12px} th{background:#f1f5f9} .btn{padding:10px 16px;border:none;border-radius:6px;cursor:pointer;font-weight:bold} .btn-danger{background:#ef4444;color:white} .btn-danger:hover{background:#dc2626} .btn-primary{background:#3b82f6;color:white} .btn-primary:hover{background:#2563eb} .toolbar{background:#f8fafc;border:1px solid #e2e8f0;padding:12px;border-radius:8px;margin:15px 0;display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap} .badge{font-size:11px;padding:2px 6px;border-radius:10px} .ok{background:#dcfce7;color:#166534} .ko{background:#fee2e2;color:#991b1b} input[type=text]{padding:8px;border:1px solid #cbd5e1;border-radius:6px}</style>";
echo "<div style='background:#e0f2fe;border:2px solid #0284c7;border-radius:10px;padding:14px;margin:12px 0;font-size:15px'>📂 <b>Database letto da:</b><br><span style='font-size:18px;font-weight:800'>" . htmlspecialchars($dirDB, ENT_QUOTES, 'UTF-8') . "</span><br>File: <b>" . htmlspecialchars($fileDB, ENT_QUOTES, 'UTF-8') . "</b><br><span style='font-size:12px;color:#475569'>Percorso completo: " . htmlspecialchars((string)$percorsoDB, ENT_QUOTES, 'UTF-8') . "</span></div>";
echo $messaggio;

try{
    $tables_raw = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $tables_all_names = array_map(fn($t)=>$t['name'], array_filter($tables_raw, fn($t)=>!str_starts_with($t['name'], 'sqlite_')));
    $tables_filtered = array_filter($tables_raw, fn($t)=>!str_starts_with($t['name'], 'sqlite_'));

    // --- BOX GENERAZIONE DB VUOTO ---
    echo "<div style='background:#f0f9ff;border:2px dashed #3b82f6;padding:16px;border-radius:10px;margin:20px 0'>";
    echo "<h3 style='margin-top:0'>📁 Genera database vuoto</h3>";
    echo "<p style='font-size:13px'>Crea una copia con la STESSA struttura ma SENZA dati. Utile per template / reset.</p>";
    echo "<form method='POST' style='display:flex;gap:10px;align-items:center;flex-wrap:wrap'>";
    echo "<input type='hidden' name='action' value='generate_empty'>";
    echo "<label>Nome file: <input type='text' name='empty_name' value='assistenza_vuoto.db' style='width:220px'></label>";
    echo "<button type='submit' class='btn btn-primary' onclick='return confirm(\"Generare un DB vuoto con nome assistenza_vuoto.db? Se esiste verrà sovrascritto.\")'>⚙️ Genera DB vuoto</button>";
    echo "</form>";
    echo "</div>";

    echo "<h2>Tabelle trovate: ".count($tables_filtered)."</h2>";

    if(count($tables_filtered) > 0){
        echo "<form method='POST' id='deleteForm' onsubmit='return confirm(\"Sei SICURO? Eliminerai DEFINITIVAMENTE solo le tabelle isolate. Continuare?\")'>";
        echo "<input type='hidden' name='action' value='delete'>";
        echo "<div class='toolbar'><div><label><input type='checkbox' id='checkAll'> <b>Seleziona tutte le cancellabili</b></label></div><button type='submit' class='btn btn-danger'>🗑️ Elimina selezionate (solo se isolate)</button></div>";
        echo "<ul style='list-style:none;padding:0'>";
        foreach($tables_filtered as $t){
            $name = $t['name'];
            $links = getTableLinks($pdo, $name, $tables_all_names);
            $isLinked = !empty($links['references']) || !empty($links['referenced_by']);
            if($isLinked){
                $detail = [];
                if(!empty($links['referenced_by'])) $detail[] = "➡️ usata da: ".implode(", ", $links['referenced_by']);
                if(!empty($links['references'])) $detail[] = "⬅️ dipende da: ".implode(", ", $links['references']);
                echo "<li style='padding:8px 0;border-bottom:1px solid #eee;opacity:0.6'><label><input type='checkbox' disabled> <b>".htmlspecialchars($name)."</b> <span class='badge ko'>🔗 COLLEGATA - bloccata</span><br><small style='margin-left:22px;color:#991b1b'>".htmlspecialchars(implode(" | ", $detail))."</small></label></li>";
            } else {
                echo "<li style='padding:8px 0;border-bottom:1px solid #eee'><label style='cursor:pointer'><input type='checkbox' name='tables[]' value='".htmlspecialchars($name)."' class='chk'> <b>".htmlspecialchars($name)."</b> <span class='badge ok'>✅ isolata</span></label></li>";
            }
        }
        echo "</ul></form>";
        echo "<script>document.getElementById('checkAll')?.addEventListener('change', function(){ document.querySelectorAll('.chk').forEach(c=>c.checked=this.checked); });</script>";
    }

} catch(Exception $e){
    echo "<pre>Errore: ".$e->getMessage()."</pre>";
}
?>

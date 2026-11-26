<?php
require 'db.php';
// La directory NON e' scritta qui in modo assoluto.
// La prendiamo da db.php: $dbPath (o $dbPathPrincipale se db.php usa quel nome).
// Se domani sposti il DB cambiando solo db.php, questa pagina mostra la nuova directory da sola.
$percorsoDB = $dbPath ?? $dbPathPrincipale ?? null;
$dirDB = $percorsoDB ? dirname($percorsoDB) : '(non definito)';
$fileDB = $percorsoDB ? basename($percorsoDB) : '';
echo "<h1>📦 Database assistenza.db</h1><style>body{font-family:Arial;padding:20px} table{border-collapse:collapse;width:100%;margin:10px 0} th,td{border:1px solid #ccc;padding:6px;font-size:12px} th{background:#f1f5f9} .box-db{background:#e0f2fe;border:1.5px solid #7dd3fc;border-radius:10px;padding:12px 14px;margin:10px 0;font-size:14px}</style>";
echo "<div class='box-db'>Database letto da:<br><b>" . htmlspecialchars($dirDB, ENT_QUOTES, 'UTF-8') . "</b><br>File: <b>" . htmlspecialchars($fileDB, ENT_QUOTES, 'UTF-8') . "</b><br><span style='font-size:12px;color:#475569'>Percorso completo: " . htmlspecialchars((string)$percorsoDB, ENT_QUOTES, 'UTF-8') . "</span></div>";

try{
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll();
    echo "<h2>Tabelle trovate: ".count($tables)."</h2><ul>";
    foreach($tables as $t){ echo "<li><b>{$t['name']}</b></li>"; }
    echo "</ul>";

    foreach($tables as $t){
        $name = $t['name'];
        if(str_starts_with($name,'sqlite_')) continue;
        echo "<hr><h3>🔹 Tabella: $name</h3>";
        $count = $pdo->query("SELECT COUNT(*) FROM \"$name\"")->fetchColumn();
        echo "<p>Righe: <b>$count</b></p>";
        // schema
        $cols = $pdo->query("PRAGMA table_info(\"$name\")")->fetchAll();
        echo "<table><tr><th>Colonna</th><th>Tipo</th><th>PK</th></tr>";
        foreach($cols as $c){ echo "<tr><td>{$c['name']}</td><td>{$c['type']}</td><td>{$c['pk']}</td></tr>"; }
        echo "</table>";
        // prime 20 righe
        if($count>0){
            $rows = $pdo->query("SELECT * FROM \"$name\" LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            if($rows){
                echo "<p>Prime 20 righe:</p><div style='overflow:auto; max-height:400px;'><table><tr>";
                foreach(array_keys($rows[0]) as $k) echo "<th>".htmlspecialchars($k)."</th>";
                echo "</tr>";
                foreach($rows as $r){
                    echo "<tr>";
                    foreach($r as $v) echo "<td>".htmlspecialchars(substr((string)$v,0,100))."</td>";
                    echo "</tr>";
                }
                echo "</table></div>";
            }
        }
    }

} catch(Exception $e){
    echo "<pre>Errore: ".$e->getMessage()."</pre>";
}
?>

<?php
$source_file = __DIR__ . '/assistenza_cloud.db'; 
$dest_file   = __DIR__ . '/assistenza.db';

if (!file_exists($source_file)) die("❌ ERRORE: File '$source_file' non trovato.");

try {
    $pdo_dst = new PDO("sqlite:" . $dest_file);
    $pdo_dst->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Attacchiamo il vecchio database
    $pdo_dst->exec("ATTACH DATABASE '$source_file' AS cloud");
    $pdo_dst->exec("PRAGMA foreign_keys = OFF");

    // 1. Recuperiamo l'elenco delle tabelle
    $tables = $pdo_dst->query("SELECT name FROM cloud.sqlite_master WHERE type='table' AND name != 'sqlite_sequence'")->fetchAll(PDO::FETCH_COLUMN);

    echo "🔍 Migrazione in corso...<br>";

    foreach ($tables as $table) {
        echo "🔄 Elaborazione tabella: <b>$table</b>... ";

        // GESTIONE SPECIALE: Assicuriamoci che data_chiusura esista nella destinazione
        if ($table === 'interventi') {
            $cols_dst = $pdo_dst->query("PRAGMA table_info(interventi)")->fetchAll(PDO::FETCH_ASSOC);
            $has_chiusura = false;
            foreach ($cols_dst as $c) if ($c['name'] === 'data_chiusura') $has_chiusura = true;
            if (!$has_chiusura) {
                $pdo_dst->exec("ALTER TABLE interventi ADD COLUMN data_chiusura DATETIME");
            }
        }

        // 2. Analisi colonne comuni (schema-aware)
        $src_cols_raw = $pdo_dst->query("PRAGMA cloud.table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
        $dst_cols_raw = $pdo_dst->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);

        $src_cols = array_column($src_cols_raw, 'name');
        $dst_cols = array_column($dst_cols_raw, 'name');

        // Trova le colonne che esistono in ENTRAMBI
        $common_cols = array_intersect($src_cols, $dst_cols);
        $col_list = implode(", ", $common_cols);

        // 3. Eseguiamo la copia solo delle colonne comuni
        $pdo_dst->exec("DELETE FROM $table");
        
        try {
            $sql = "INSERT INTO $table ($col_list) SELECT $col_list FROM cloud.$table";
            $pdo_dst->exec($sql);
            echo "✅ OK<br>";
        } catch (Exception $e) {
            echo "⚠️ Errore su $table: " . $e->getMessage() . "<br>";
        }
    }

    echo "<br><b>🚀 Migrazione completata con successo!</b>";

} catch (PDOException $e) {
    die("<br>❌ Errore critico: " . $e->getMessage());
}
?>
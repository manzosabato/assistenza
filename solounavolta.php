<?php
$dbFile = 'assistenza.db';
$pdo = new PDO("sqlite:" . $dbFile);

// 1. Rinominiamo la tabella vecchia (se esiste)
try {
    $pdo->exec("ALTER TABLE clienti RENAME TO clienti_backup");
    echo "Tabella rinominata in 'clienti_backup'.<br>";
} catch (Exception $e) {
    echo "Tabella 'clienti' non trovata o già rinominata.<br>";
}

// 2. Ora esegui nuovamente il tuo script di importazione: 
// Lui creerà la tabella 'clienti' con la struttura corretta (inclusa la colonna 'codice')
echo "Ora puoi eseguire nuovamente lo script di importazione.";
?>
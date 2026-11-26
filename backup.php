<?php

$db_file = 'assistenza.db';
$backup_dir = __DIR__ . '/Backup';

if (!file_exists($backup_dir)) {
    mkdir($backup_dir, 0777, true);
}

$date = date('Y-m-d_H-i-s');
$backup_file = $backup_dir . '/assistenza_' . $date . '.db';

if (copy($db_file, $backup_file)) {
    echo "Backup creato con successo in: " . $backup_file;
} else {
    echo "Errore durante la creazione del backup.";
}

?>
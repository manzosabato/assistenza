<?php
// applica_lock_patch.php - patch automatica per calendario.php e dashboard.php
// Esegui una volta: php applica_lock_patch.php

$files = ['calendario.php', 'dashboard.php'];

foreach ($files as $file) {
    if (!file_exists($file)) {
        echo "SKIP $file non trovato\n";
        continue;
    }
    $content = file_get_contents($file);
    $orig = $content;

    // 1. require lock
    if (strpos($content, 'lock_intervento.php') === false) {
        $content = str_replace("require 'db.php';", "require 'db.php';\nrequire_once __DIR__ . '/lock_intervento.php';\nlock_ensure_table(\$pdo);", $content);
        echo "Patched require in $file\n";
    }

    // 2. JS include before </body>
    if (strpos($content, 'lock_intervento.js') === false) {
        $js = "\n<!-- LOCK SYSTEM -->\n<script src=\"lock_intervento.js?v=".time()."\"></script>\n</body>";
        $content = str_replace("</body>", $js, $content);
        echo "Patched JS in $file\n";
    }

    // 3. dragdrop lock check (solo calendario)
    if ($file === 'calendario.php' && strpos($content, 'LOCK CHECK DRAGDROP') === false) {
        $content = str_replace(
            "\$id_drag = intval(\$_POST['id_intervento'] ?? 0);",
            "\$id_drag = intval(\$_POST['id_intervento'] ?? 0);\n        \$lock_token_drag = \$_POST['lock_token'] ?? '';\n        if (!lock_verifica_per_scrittura(\$pdo, \$id_drag, \$lock_token_drag)) { if (ob_get_length()) ob_end_clean(); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'msg'=>'Bloccato','locked'=>true]); exit; }",
            $content
        );
        echo "Patched dragdrop in $file\n";
    }

    // 4. modifica lock check
    if (strpos($content, 'LOCK CHECK MODIFICA') === false) {
        $content = preg_replace(
            "/(if\s*\(\$azione\s*===\s*'modifica'\)\s*\{\s*\n\s*\$id\s*=\s*intval\(\$_POST\['id_intervento'\]\);)/",
            "$1\n        // --- LOCK CHECK MODIFICA ---\n        \$lock_token_mod = \$_POST['lock_token'] ?? '';\n        if (!lock_verifica_per_scrittura(\$pdo, \$id, \$lock_token_mod)) { die('Bloccato da altro utente'); }",
            $content,
            1
        );
        echo "Patched modifica check in $file\n";
    }

    if ($content !== $orig) {
        // backup
        copy($file, $file . '.bak_' . date('Ymd_His'));
        file_put_contents($file, $content);
        echo "Salvato $file\n";
    } else {
        echo "Nessuna modifica necessaria per $file\n";
    }
}
echo "Fatto.\n";
?>

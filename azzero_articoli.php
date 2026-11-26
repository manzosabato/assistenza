<?php
// SENIOR - Procedura azzeramento tabella articoli - SQLite assistenza.db
// Sicura: backup automatico, conferma, transazione, reset autoincrement, log

$dbFile = __DIR__ . '/assistenza.db';
$backupDir = __DIR__ . '/backups';
if(!is_dir($backupDir)) @mkdir($backupDir, 0775, true);

$message = '';
$countBefore = 0;
$countAfter = 0;
$backupFile = '';

try {
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA foreign_keys = ON;");

    // Conta righe prima
    $countBefore = (int)$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn();

    // Se richiesta di azzeramento con conferma
    if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['conferma_azzero']) && $_POST['conferma_azzero']==='SI_CONFERMO'){

        // 1. BACKUP AUTOMATICO prima di cancellare (JSON + CSV)
        $articoli = $pdo->query("SELECT * FROM articoli ORDER BY codice ASC")->fetchAll(PDO::FETCH_ASSOC);
        if(!empty($articoli)){
            $timestamp = date('Ymd_His');
            $backupFile = $backupDir . "/articoli_backup_{$timestamp}.json";
            file_put_contents($backupFile, json_encode($articoli, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
            // anche CSV
            $csvFile = $backupDir . "/articoli_backup_{$timestamp}.csv";
            $fp = fopen($csvFile, 'w');
            if($fp){
                fputcsv($fp, array_keys($articoli[0]));
                foreach($articoli as $row){ fputcsv($fp, $row); }
                fclose($fp);
            }
        }

        // 2. TRANSAZIONE sicura
        $pdo->beginTransaction();

        // Disabilita temporaneamente FK per sicurezza (articoli non ha FK in entrata, ma per coerenza)
        $pdo->exec("PRAGMA foreign_keys = OFF;");

        // DELETE (SQLite non ha TRUNCATE)
        $pdo->exec("DELETE FROM articoli;");

        // Reset autoincrement (sqlite_sequence)
        $pdo->exec("DELETE FROM sqlite_sequence WHERE name='articoli';");

        // VACUUM per recuperare spazio e deframmentare
        // VACUUM non può essere in transazione in alcune versioni, quindi commit prima
        $pdo->commit();

        try{ $pdo->exec("VACUUM;"); }catch(Exception $e){ /* VACUUM può fallire se WAL attivo, non critico */ }

        $pdo->exec("PRAGMA foreign_keys = ON;");

        $countAfter = (int)$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn();

        // Log
        error_log("[AZZERO ARTICOLI] Azzerati $countBefore articoli - Backup: $backupFile - Data: ".date('Y-m-d H:i:s'));

        $message = "SUCCESS: Tabella articoli azzerata. $countBefore righe eliminate. Backup salvato in ".htmlspecialchars(basename($backupFile));
    }

} catch(Exception $e){
    if(isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $message = "ERRORE: ".htmlspecialchars($e->getMessage());
    error_log("[AZZERO ARTICOLI ERRORE] ".$e->getMessage());
}

// Riconteggio dopo
try{ $countAfter = (int)$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn(); }catch(Exception $e){}
?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Azzeramento Articoli</title>
<style>
*{box-sizing:border-box} body{font-family:Inter,Segoe UI,sans-serif;background:#fef2f2;color:#0f172a;margin:0;padding:0}
.container{max-width:720px;margin:32px auto;padding:20px}
.card{background:#fff;border:2px solid #fca5a5;border-radius:16px;padding:24px;box-shadow:0 8px 24px rgba(0,0,0,.1)}
h1{color:#991b1b;margin:0 0 12px 0;font-size:1.4em}
.alert{padding:14px 16px;border-radius:10px;margin:12px 0;font-weight:600}
.alert-danger{background:#fee2e2;border:1.5px solid #fca5a5;color:#991b1b}
.alert-success{background:#dcfce7;border:1.5px solid #86efac;color:#14532d}
.alert-info{background:#e0f2fe;border:1.5px solid #7dd3fc;color:#0c4a6e}
.stat{display:flex;gap:16px;margin:16px 0}
.stat-box{flex:1;background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:12px;padding:16px;text-align:center}
.stat-box strong{font-size:2em;display:block}
.btn{padding:12px 18px;border:none;border-radius:10px;cursor:pointer;font-weight:800;font-size:.95em;display:inline-flex;gap:8px;align-items:center}
.btn-danger{background:#dc2626;color:#fff}.btn-danger:hover{background:#b91c1c}
.btn-secondary{background:#e2e8f0;color:#334155}.btn-primary{background:#0ea5e9;color:#fff}
input[type=text]{width:100%;padding:10px 12px;border:2px solid #e2e8f0;border-radius:9px;font-size:1em;margin:8px 0}
code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:.9em}
</style></head><body>
<div class="container">
<div class="card">
<h1>⚠️ Azzera Tabella Articoli</h1>

<div class="alert alert-danger">
<strong>ATTENZIONE:</strong> Questa procedura cancella DEFINITIVAMENTE tutti gli articoli. L'operazione è irreversibile ma verrà creato un backup automatico in <code>/backups/</code>.
</div>

<div class="stat">
<div class="stat-box"><strong><?= $countBefore ?></strong><span>Righe attuali</span></div>
<div class="stat-box"><strong><?= $countAfter ?></strong><span>Dopo azzeramento</span></div>
</div>

<?php if($message): ?>
<div class="alert <?= strpos($message,'SUCCESS')===0 ? 'alert-success' : 'alert-info' ?>"><?= $message ?></div>
<?php if($backupFile): ?>
<div class="alert alert-info">Backup salvato: <code><?= htmlspecialchars($backupFile) ?></code></div>
<?php endif; ?>
<?php endif; ?>

<div class="alert alert-info">
<strong>Cosa fa la procedura:</strong><br>
1. Backup automatico in JSON + CSV in <code>/backups/articoli_backup_YYYYMMDD_HHMMSS.*</code><br>
2. <code>BEGIN TRANSACTION</code><br>
3. <code>DELETE FROM articoli;</code> (SQLite non ha TRUNCATE)<br>
4. <code>DELETE FROM sqlite_sequence WHERE name='articoli';</code> → resetta ID autoincrement a 1<br>
5. <code>VACUUM;</code> → recupera spazio<br>
6. Log in error_log
</div>

<?php if($countBefore>0): ?>
<form method="POST" onsubmit="return confirm('Sei SICURISSIMO di voler cancellare <?= $countBefore ?> articoli? Questa azione è irreversibile!');">
<div style="margin:16px 0">
<label style="font-weight:700">Per confermare, scrivi esattamente: <code>SI_CONFERMO</code></label>
<input type="text" name="conferma_azzero" placeholder="Scrivi SI_CONFERMO per confermare" required pattern="SI_CONFERMO">
</div>
<div style="display:flex;gap:10px;margin-top:16px">
<button type="submit" class="btn btn-danger">🗑️ AZZERA DEFINITIVAMENTE <?= $countBefore ?> ARTICOLI</button>
<a href="form_asset.php" class="btn btn-secondary">← Torna ad Asset</a>
</div>
</form>
<?php else: ?>
<div class="alert alert-success">Tabella articoli già vuota. Nessuna azione necessaria.</div>
<a href="form_asset.php" class="btn btn-primary">← Torna ad Asset</a>
<?php endif; ?>

<hr style="margin:24px 0;border:none;border-top:1px solid #f1f5f9">
<h3>Alternativa SQL diretta (senza backup)</h3>
<code style="display:block;padding:12px;background:#0f172a;color:#e2e8f0;border-radius:8px;margin:8px 0">
-- SQLite<br>
BEGIN TRANSACTION;<br>
DELETE FROM articoli;<br>
DELETE FROM sqlite_sequence WHERE name='articoli';<br>
COMMIT;<br>
VACUUM;
</code>

<h3>Procedura PHP rapida (da includere)</h3>
<code style="display:block;padding:12px;background:#0f172a;color:#e2e8f0;border-radius:8px;white-space:pre-wrap">
function azzeraArticoli(PDO $pdo, bool $conBackup = true): int {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn();
    if($conBackup && $count>0){
        $rows = $pdo->query("SELECT * FROM articoli")->fetchAll(PDO::FETCH_ASSOC);
        file_put_contents(__DIR__."/backups/articoli_".date('Ymd_His').".json", json_encode($rows));
    }
    $pdo->exec("DELETE FROM articoli");
    $pdo->exec("DELETE FROM sqlite_sequence WHERE name='articoli'");
    try{ $pdo->exec("VACUUM"); }catch(Exception $e){}
    return $count;
}
</code>

</div>
</div>
</body></html>

<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// =========================================================
// PROTEZIONE LOGIN - solo utenti loggati
// Stesso blocco di form_asset.php e clienti.php
// =========================================================
// ADATTA QUESTA RIGA AL TUO login.php:
// Il tuo login, dopo aver verificato la password, deve fare:
//   $_SESSION['user_id'] = $utente['id'];  // o l'id che usi tu
// Se il tuo login usa un'altra chiave (es. $_SESSION['utente_id']
// o $_SESSION['logged_in'] = true), aggiungila qui sotto.
// =========================================================
$isLoggedIn = !empty($_SESSION['user_id'])
    || !empty($_SESSION['utente_id'])
    || !empty($_SESSION['logged_in']);

if (!$isLoggedIn) {
    // 1) Chiamate API / AJAX (fetch): niente redirect HTML,
    //    altrimenti il JS riceverebbe la pagina di login al posto del JSON.
    //    In calendario.php il caso AJAX e' il dragdrop + il flag ajax.
    $isApi = isset($_GET['api'])
        || (($_POST['azione'] ?? '') === 'dragdrop')
        || isset($_POST['ajax'])
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

    if ($isApi) {
        if (ob_get_length()) ob_end_clean();
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        // 'ok' + 'msg' per compatibilita' con il dragdrop, 'error' per compatibilita' con le altre API
        echo json_encode(['ok' => false, 'msg' => 'Non autorizzato. Effettua il login.', 'error' => 'Non autorizzato. Effettua il login.']);
        exit;
    }

    // 2) Pagina normale e POST: redirect al login con ritorno qui
    //    Cambia 'login.php' se la tua pagina di login si chiama diversamente.
    if (ob_get_length()) ob_end_clean();
    $returnUrl = $_SERVER['REQUEST_URI'] ?? 'calendario.php';
    header('Location: login.php?redirect=' . urlencode($returnUrl));
    exit;
}

require 'db.php';
require __DIR__ . '/presenza.php';
require_once __DIR__ . '/lock_intervento.php';
lock_ensure_table($pdo);
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
function verifica_csrf($token) { return hash_equals($_SESSION['csrf_token'] ?? '', $token ?? ''); }
function get_pdo_backup_sicuro($pdo_base, $param_db) {
    if (empty($param_db)) return $pdo_base;
    $baseDir = realpath(__DIR__); $backupDir = realpath(__DIR__ . '/Backup');
    $requested = __DIR__ . '/' . $param_db; $real = realpath($requested);
    if (!$real) return $pdo_base; if (!str_ends_with($real, '.db')) return $pdo_base;
    $insideBase = str_starts_with($real, $baseDir); $insideBackup = $backupDir && str_starts_with($real, $backupDir);
    if (!($insideBase || $insideBackup)) return $pdo_base;
    try { $pdo2 = new PDO("sqlite:" . $real); $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo2->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $pdo2->exec("PRAGMA foreign_keys = ON;"); $_SESSION['db_in_uso'] = $real; return $pdo2; } catch (Exception $e) { return $pdo_base; }
}
$db_param = $_GET['db'] ?? null;
if ($db_param) { $pdo = get_pdo_backup_sicuro($pdo, $db_param); } elseif (!empty($_SESSION['db_in_uso']) && file_exists($_SESSION['db_in_uso'])) { $pdo = get_pdo_backup_sicuro($pdo, str_replace(__DIR__ . '/', '', $_SESSION['db_in_uso'])); }
$pdo->exec("PRAGMA foreign_keys = ON;");
$prefill_data = $_GET['data_nuovo'] ?? date('Y-m-d\TH:i');
$prefill_cliente = $_GET['cliente_id'] ?? '';
$prefill_note = $_GET['note'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifica_csrf($_POST['csrf_token'] ?? '')) {
        if (($_POST['azione'] ?? '') === 'dragdrop') {
            if (ob_get_length()) ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['ok'=>false,'msg'=>'CSRF non valido']);
            exit;
        }
        die("Token CSRF non valido");
    }
    if (($_POST['azione'] ?? '') === 'dragdrop') {
        if (ob_get_length()) ob_end_clean();
        $id_drag = intval($_POST['id_intervento'] ?? 0);
        $nuova_data_raw = trim($_POST['nuova_data'] ?? '');
        // --- LOCK CHECK DRAGDROP ---
        $lock_token_drag = $_POST['lock_token'] ?? $_GET['lock_token'] ?? '';
        if (!lock_verifica_per_scrittura($pdo, $id_drag, $lock_token_drag)) {
            if (ob_get_length()) ob_end_clean();
            header('Content-Type: application/json');
            $lockInfo = lock_get($pdo, $id_drag);
            echo json_encode(['ok'=>false,'msg'=>'Intervento bloccato da '.($lockInfo['pagina'] ?? 'altro utente').' - Impossibile spostare','locked'=>true,'info'=>$lockInfo]);
            exit;
        }

        if ($id_drag > 0 && $nuova_data_raw !== '') {
            try {
                $dt_drag = new DateTime($nuova_data_raw);
                $nuova_data_sql = $dt_drag->format('Y-m-d H:i:s');
                $pdo->prepare("UPDATE interventi SET data_intervento=? WHERE id=?")->execute([$nuova_data_sql, $id_drag]);
                header('Content-Type: application/json');
                echo json_encode(['ok'=>true,'id'=>$id_drag,'nuova_data'=>$nuova_data_sql]);
                exit;
            } catch(Exception $e) {
                header('Content-Type: application/json');
                echo json_encode(['ok'=>false,'msg'=>$e->getMessage()]);
                exit;
            }
        } else {
            header('Content-Type: application/json');
            echo json_encode(['ok'=>false,'msg'=>'Dati mancanti']);
            exit;
        }
    }
    $da_fatturare = isset($_POST['da_fatturare']) ? 1 : 0; $ore_da_fatturare = isset($_POST['ore_da_fatturare']) ? floatval($_POST['ore_da_fatturare']) : 0.0; $costo = isset($_POST['costo']) ? floatval($_POST['costo']) : 0.0;
    $data_intervento = $_POST['data_intervento'] ?? date('Y-m-d H:i:s'); $azione = $_POST['azione'] ?? ''; $accettatore = trim($_POST['accettatore'] ?? ''); $accettatore = $accettatore !== '' ? $accettatore : null; $stato = intval($_POST['stato'] ?? 0);
    $data_chiusura = ($stato === 1) ? (!empty($_POST['data_chiusura']) ? $_POST['data_chiusura'] : date('Y-m-d H:i:s')) : null;
    $uploadPath = null; $dir = __DIR__ . '/uploads/'; if (!is_dir($dir)) mkdir($dir, 0755, true);
    $htaccess = $dir . '.htaccess'; if (!file_exists($htaccess)) file_put_contents($htaccess, "php_flag engine off\n<FilesMatch \"\.php.*$\">\nDeny from all\n</FilesMatch>\n");
    $allowedExt = ['jpg','jpeg','png','gif','pdf','webp']; $allowedMime = ['image/jpeg','image/png','image/gif','application/pdf','image/webp'];
    $fileTarget = null; if (isset($_FILES['allegato']) && $_FILES['allegato']['error'] === UPLOAD_ERR_OK) $fileTarget = $_FILES['allegato']; elseif (isset($_FILES['scansione']) && $_FILES['scansione']['error'] === UPLOAD_ERR_OK) $fileTarget = $_FILES['scansione'];
    if ($fileTarget) { $ext = strtolower(pathinfo($fileTarget['name'], PATHINFO_EXTENSION)); $finfo = finfo_open(FILEINFO_MIME_TYPE); $mime = finfo_file($finfo, $fileTarget['tmp_name']); finfo_close($finfo); if (in_array($ext, $allowedExt) && in_array($mime, $allowedMime)) { $uploadPath = 'uploads/doc_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext; move_uploaded_file($fileTarget['tmp_name'], __DIR__ . '/' . $uploadPath); } }
    elseif (!empty($_POST['scansione_base64'])) { $parts = explode(',', $_POST['scansione_base64']); if (count($parts) == 2 && str_starts_with($parts[0], 'data:image')) { $data = base64_decode($parts[1], true); if ($data !== false && strlen($data) < 10*1024*1024) { $uploadPath = 'uploads/doc_scanpc_' . time() . '_' . bin2hex(random_bytes(6)) . '.jpg'; file_put_contents(__DIR__ . '/' . $uploadPath, $data); } } }
    $cliente_id = intval($_POST['cliente_id'] ?? 0); if ($cliente_id <= 0) { header("Location: calendario.php?err=cliente"); exit; }
    if ($azione === 'modifica') { 
        $id = intval($_POST['id_intervento']);
        // --- LOCK CHECK MODIFICA ---
        $lock_token_mod = $_POST['lock_token'] ?? '';
        if (!lock_verifica_per_scrittura($pdo, $id, $lock_token_mod)) {
            $lockInfoMod = lock_get($pdo, $id);
            $msgLock = 'Intervento #' . $id . ' BLOCCATO da ' . ($lockInfoMod['pagina'] ?? 'altro utente') . ' (IP ' . ($lockInfoMod['ip'] ?? '') . ') - Modifica negata. Riprova più tardi.';
            if (ob_get_length()) ob_end_clean();
            // Se richiesta AJAX (calendario usa form normale ma gestiamo)
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || isset($_POST['ajax'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok'=>false,'msg'=>$msgLock,'locked'=>true,'info'=>$lockInfoMod]);
                exit;
            }
            die('<div style="background:#fef2f2;border:2px solid #dc2626;border-radius:12px;padding:20px;margin:20px;font-family:sans-serif"><h2 style="color:#dc2626">⛔ '.$msgLock.'</h2><p>Torna indietro e riprova.</p><a href="javascript:history.back()" style="display:inline-block;background:#dc2626;color:white;padding:10px 18px;border-radius:8px;text-decoration:none;margin-top:10px">Indietro</a></div>');
        }
 
        $hasUpdatedAt = false; 
        try { $cols = $pdo->query("PRAGMA table_info(interventi)")->fetchAll(PDO::FETCH_ASSOC); $hasUpdatedAt = in_array('updated_at', array_column($cols,'name')); } catch(Exception $e) {} 
        // SENIOR 2026 SCHEMA FINALE: Revisione asset - appuntamento per stato - solo su salvataggio - no layout
        // 3 Annullato->0, 1 Risolto->0, 5 Fatturato->0, 4 Rimandato->0, 2 Sospeso->1, 0 Aperto->1
        $nota_corrente = trim($_POST['note'] ?? '');
        $isRevisioneAsset = false;
        $old_stato_check = null;
        $old_note_check = '';
        if(stripos($nota_corrente, 'Revisione asset') !== false){
            $isRevisioneAsset = true;
        }
        try{
            $stmt_old_check = $pdo->prepare("SELECT risolto, note FROM interventi WHERE id = ?");
            $stmt_old_check->execute([$id]);
            $row_old_check = $stmt_old_check->fetch(PDO::FETCH_ASSOC);
            if($row_old_check){
                $old_stato_check = intval($row_old_check['risolto']);
                $old_note_check = $row_old_check['note'] ?? '';
                if(stripos($old_note_check, 'Revisione asset') !== false){
                    $isRevisioneAsset = true;
                }
            }
        }catch(Exception $e){
            error_log('Check old stato Revisione asset: '.$e->getMessage());
        }
        // SENIOR 2026: blocco modifica note esistenti per Revisione asset - solo aggiunta consentita - no layout
        $isOldRevisioneNote = (stripos($old_note_check, 'revisione asset') !== false);
        if($isOldRevisioneNote){
            $old_trim = trim($old_note_check);
            $new_trim = trim($nota_corrente);
            if($new_trim !== $old_trim){
                // Se nuova nota non contiene vecchia, blocca modifica e mantiene vecchia + aggiunta
                if(stripos($new_trim, $old_trim) === false){
                    if(strlen($new_trim) < strlen($old_trim)){
                        // Tentativo di cancellazione/modifica -> blocca, mantiene vecchia
                        $nota_corrente = $old_note_check;
                        error_log("SENIOR Blocco modifica note Revisione asset intervento #$id - modifica esistente bloccata, mantenuta vecchia nota");
                    } else {
                        // Aggiunta senza mantenere vecchia come prefisso -> forza vecchia + nuova
                        $nota_corrente = $old_note_check . "\n" . $nota_corrente;
                        error_log("SENIOR Blocco modifica note Revisione asset intervento #$id - vecchia mantenuta + aggiunta nuova");
                    }
                } else {
                    // Contiene vecchia ma non all'inizio -> forza vecchia all'inizio
                    if(stripos($new_trim, $old_trim) !== 0){
                        $addition = trim(str_ireplace($old_trim, '', $new_trim));
                        $nota_corrente = $old_note_check . ($addition ? "\n" . $addition : "");
                        error_log("SENIOR Note Revisione asset intervento #$id - riordinata: vecchia all'inizio + aggiunta");
                    } else {
                        // Inizia con vecchia -> è aggiunta consentita
                        $nota_corrente = $new_trim;
                    }
                }
            }
        }
        $sql = $hasUpdatedAt ? "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?, updated_at=CURRENT_TIMESTAMP" : "UPDATE interventi SET cliente_id=?, accettatore=?, tecnico_id=?, servizio_id=?, tipo_id=?, risolto=?, note=?, da_fatturare=?, ore_da_fatturare=?, data_intervento=?, costo=?, data_chiusura=?"; 
        $params = [$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, $nota_corrente, $da_fatturare, $ore_da_fatturare, $data_intervento, $costo, $data_chiusura]; 
        if ($uploadPath) { $sql .= ", allegato_path=?"; $params[] = $uploadPath; } 
        $sql .= " WHERE id=?"; $params[] = $id; 
        $pdo->prepare($sql)->execute($params); 
        $prev_asset_ids = [];
        try {
            $stmt_prev = $pdo->prepare("SELECT asset_id FROM interventi_asset WHERE intervento_id = ?");
            $stmt_prev->execute([$id]);
            $prev_asset_ids = $stmt_prev->fetchAll(PDO::FETCH_COLUMN);
        } catch(Exception $e) {}
        // SENIOR 2026: Revisione asset - blocca modifica asset collegati
        if($isOldRevisioneNote){
            // Non permettere modifica asset collegati per interventi con note revisione asset
            // Mantiene asset precedenti, ignora POST asset_ids
            $current_asset_ids = $prev_asset_ids;
            error_log("SENIOR Blocco modifica asset collegati intervento #$id - Revisione asset: mantenuti asset precedenti [" . implode(',', $prev_asset_ids) . "]");
            // Non cancella e non reinserisce, mantiene esistenti
        } else {
            $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id]); 
            $current_asset_ids = [];
            foreach (($_POST['asset_ids'] ?? []) as $aid) { 
                $aid=intval($aid); 
                if($aid>0){ 
                    $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)")->execute([$id,$aid]); 
                    $current_asset_ids[] = $aid;
                } 
            }
        }
        // SCHEMA RICHIESTO: 3 Annullato->0, 1 Risolto->0, 5 Fatturato->0, 4 Rimandato->0, 2 Sospeso->1, 0 Aperto->1 - solo su salvataggio, solo Revisione asset
        $all_asset_ids = array_unique(array_merge($prev_asset_ids, $current_asset_ids));
        if(!empty($all_asset_ids) && $isRevisioneAsset){
            if(in_array($stato, [1,3,4,5], true)){
                foreach($all_asset_ids as $aid){
                    $aid = intval($aid);
                    if($aid>0){
                        try{
                            $pdo->prepare("UPDATE asset SET appuntamento=0 WHERE id=?")->execute([$aid]);
                            error_log("SENIOR Appuntamento asset $aid intervento #$id - Revisione asset stato $stato -> 0");
                        }catch(Exception $e){ error_log('Appuntamento 0 asset '.$aid.': '.$e->getMessage()); }
                    }
                }
            } elseif(in_array($stato, [0,2], true)){
                foreach($all_asset_ids as $aid){
                    $aid = intval($aid);
                    if($aid>0){
                        try{
                            $pdo->prepare("UPDATE asset SET appuntamento=1 WHERE id=?")->execute([$aid]);
                            error_log("SENIOR Appuntamento asset $aid intervento #$id - Revisione asset stato $stato -> 1");
                        }catch(Exception $e){ error_log('Appuntamento 1 asset '.$aid.': '.$e->getMessage()); }
                    }
                }
            }
            // SENIOR 2026: quando pongo a risolto(1) o fatturato(5) per Revisione asset, aggiorna data_revisione = data_revisione + periodicità mesi
            if(in_array($stato, [1,5], true)){
                foreach($all_asset_ids as $aid){
                    $aid = intval($aid);
                    if($aid>0){
                        try{
                            $stmt_rev = $pdo->prepare("SELECT data_revisione, periodicita FROM asset WHERE id = ?");
                            $stmt_rev->execute([$aid]);
                            $row_rev = $stmt_rev->fetch(PDO::FETCH_ASSOC);
                            if($row_rev && !empty($row_rev['data_revisione']) && !empty($row_rev['periodicita'])){
                                $periodicita = intval($row_rev['periodicita']);
                                if($periodicita > 0){
                                    try{
                                        $dt = new DateTime($row_rev['data_revisione']);
                                        $dt->modify("+{$periodicita} months");
                                        $new_data_rev = $dt->format('Y-m-d');
                                        $pdo->prepare("UPDATE asset SET data_revisione = ? WHERE id = ?")->execute([$new_data_rev, $aid]);
                                        error_log("SENIOR Data revisione asset $aid aggiornata: {$row_rev['data_revisione']} + {$periodicita}m = $new_data_rev (stato $stato Risolto/Fatturato Revisione asset)");
                                    }catch(Exception $e){
                                        error_log('Errore calcolo nuova data_revisione asset '.$aid.': '.$e->getMessage());
                                    }
                                }
                            }
                        }catch(Exception $e){
                            error_log('Errore update data_revisione asset '.$aid.': '.$e->getMessage());
                        }
                    }
                }
            }
        }
    }
    elseif ($azione === 'elimina') { 
        $id_del = intval($_POST['id_intervento']); 
        // Recupera asset collegati prima di cancellare per reset appuntamento
        $del_asset_ids = [];
        try{
            $stmt_del = $pdo->prepare("SELECT asset_id FROM interventi_asset WHERE intervento_id = ?");
            $stmt_del->execute([$id_del]);
            $del_asset_ids = $stmt_del->fetchAll(PDO::FETCH_COLUMN);
        }catch(Exception $e){}
        // Recupera nota intervento per verificare se è da revisione
        $isRevisioneDel = false;
        try{
            $stmt_note = $pdo->prepare("SELECT note FROM interventi WHERE id = ?");
            $stmt_note->execute([$id_del]);
            $notaDel = $stmt_note->fetchColumn();
            if($notaDel && str_contains(strtolower($notaDel), 'intervento generato da garanzia/revisione')){
                $isRevisioneDel = true;
            }
        }catch(Exception $e){}
        $pdo->prepare("DELETE FROM interventi_asset WHERE intervento_id = ?")->execute([$id_del]); 
        $pdo->prepare("DELETE FROM interventi WHERE id=?")->execute([$id_del]);
        // SENIOR 2026: quando annulli o elimini un intervento riferito a revisione, poni a falso appuntamento asset
        if($isRevisioneDel || !empty($del_asset_ids)){
            foreach($del_asset_ids as $aid){
                $aid = intval($aid);
                if($aid>0){
                    try{
                        $pdo->prepare("UPDATE asset SET appuntamento=0 WHERE id=?")->execute([$aid]);
                    }catch(Exception $e){}
                }
            }
        }
    }
    else { 
        $stmt = $pdo->prepare("INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore_da_fatturare, data_intervento, data_chiusura, costo, allegato_path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"); 
        $stmt->execute([$cliente_id, $accettatore, intval($_POST['tecnico_id']), intval($_POST['servizio_id']), intval($_POST['tipo_id']), $stato, trim($_POST['note']), $da_fatturare, $ore_da_fatturare, $data_intervento, $data_chiusura, $costo, $uploadPath]); 
        $new_id = $pdo->lastInsertId();
        // SENIOR FIX 2026-10: solo se intervento generato da revisione asset deve porre appuntamento=SI
        $nota_new = strtolower(trim($_POST['note'] ?? ''));
        $isRevisioneNew = (strpos($nota_new, 'revisione asset') !== false || strpos($nota_new, 'intervento generato da garanzia/revisione') !== false || strpos($nota_new, 'appuntamento verrà impostato a si') !== false);
        foreach (($_POST['asset_ids'] ?? []) as $aid) { 
            $aid=intval($aid); 
            if($aid>0){
                $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?, ?)")->execute([$new_id,$aid]);
                if($isRevisioneNew){
                    // SENIOR 2026: quando inserisci intervento da garanzia/revisione, poni appuntamento=SI sull'asset
                    try{
                        $pdo->prepare("UPDATE asset SET appuntamento=1 WHERE id=?")->execute([$aid]);
                        error_log("SENIOR Appuntamento asset $aid intervento #$new_id - Revisione asset inserimento -> 1");
                    }catch(Exception $e){ error_log('Set appuntamento asset '.$aid.': '.$e->getMessage()); }
                } else {
                    error_log("SENIOR Appuntamento asset $aid intervento #$new_id - NON revisione -> NON imposto a SI");
                }
            }
        } 
    }
    // --- LOCK RELEASE FINALE ---
        try {
            if (isset($id) && isset($lock_token_mod)) { lock_release($pdo, $id, $lock_token_mod); }
            if (isset($id_del) && isset($_POST['lock_token'])) { lock_release($pdo, $id_del, $_POST['lock_token']); }
            if (isset($id_drag) && isset($lock_token_drag)) { lock_release($pdo, $id_drag, $lock_token_drag); }
        } catch(Exception $e) {}
        $qs = $_GET; unset($qs['data_nuovo'],$qs['cliente_id'],$qs['note']);
        // SENIOR 2026 FIX CHIRURGICO MESE: mantieni data di lavoro in vista mese, non tornare a oggi
        // Preserva mese lavoro da GET se presente, altrimenti lascia che JS usi ultimoGiornoLavorato (mese lavoro salvato)
        header("Location: calendario.php" . (!empty($qs) ? '?' . http_build_query($qs) : '')); exit;
}
function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
$stmt = $pdo->query("SELECT i.*, c.ragione_sociale AS cliente, t.nome AS tecnico, s.nome_servizio AS servicio, ti.tipo, i.risolto FROM interventi i LEFT JOIN clienti c ON i.cliente_id = c.id LEFT JOIN tecnici t ON i.tecnico_id = t.id LEFT JOIN servizi s ON i.servizio_id = s.id LEFT JOIN tipi_intervento ti ON i.tipo_id = ti.id WHERE i.risolto IN (0, 2)");
$interventi = $stmt->fetchAll(PDO::FETCH_ASSOC);
// SENIOR: mappa asset per intervento (con id asset) + asset nomi per tooltip + modifica
$asset_map = [];
$asset_ids_map = [];
try {
    $stmt_am = $pdo->query("SELECT ia.intervento_id, a.id as asset_id, a.descrizione, a.codice, a.marca, a.modello, a.data_revisione, a.garanzia FROM interventi_asset ia JOIN asset a ON a.id = ia.asset_id");
    foreach ($stmt_am as $am) {
        $iid = intval($am['intervento_id']);
        if(!isset($asset_map[$iid])) $asset_map[$iid]=[];
        if(!isset($asset_ids_map[$iid])) $asset_ids_map[$iid]=[];
        $asset_map[$iid][] = $am;
        $asset_ids_map[$iid][] = intval($am['asset_id']);
    }
} catch(Exception $e) { $asset_map = []; $asset_ids_map = []; }

$eventi = []; foreach ($interventi as $i) {
    $data_obj = new DateTime($i['data_intervento']);
    $orario = $data_obj->format('H:i');
    $colore = ($i['risolto'] == 0) ? 'red' : 'orange';
    $stato_testo = ($i['risolto'] == 0) ? 'Non Risolto' : 'In Corso';
    // SENIOR 2026: sospesi ocra + Revisione asset fucsia
    $noteLower = strtolower($i['note'] ?? '');
    $isGaranziaIntervento = str_contains($noteLower, 'intervento generato da garanzia/revisione');
    $isRevisioneAssetNote = str_contains($noteLower, 'revisione asset');
    $isSospeso = (intval($i['risolto']) === 2);
    if($isSospeso){
        $colore = '#cc8c2a'; // ocra per sospesi
        $stato_testo = 'Sospeso - Ocra';
    }
    if($isRevisioneAssetNote){
        $colore = '#c026d3'; // fucsia per Revisione asset
        $stato_testo = 'Revisione Asset - Fucsia';
        if($isSospeso){
            $colore = '#cc8c2a'; // sospeso ha priorità ocra anche per Revisione asset
            $stato_testo = 'Revisione Asset Sospeso - Ocra';
        }
    } elseif($isGaranziaIntervento){
        $colore = '#eab308';
        $stato_testo = 'Da Garanzia/Revisione - SI';
    }
    $iid = intval($i['id']);
    $assets_intervento = $asset_map[$iid] ?? [];
    $assets_ids = $asset_ids_map[$iid] ?? [];
    $assets_nomi = [];
    $assets_dettagli = [];
    $isInterventoRevisione = false;
    $noteLowerTmp = strtolower($i['note'] ?? '');
    if(str_contains($noteLowerTmp, 'revisione') || str_contains($noteLowerTmp, 'garanzia') || str_contains($noteLowerTmp, 'revisione asset')){ $isInterventoRevisione = true; }
    foreach ($assets_intervento as $aTmp) {
        if(!empty($aTmp['data_revisione']) || !empty($aTmp['garanzia'])){ $isInterventoRevisione = true; break; }
    }
    foreach ($assets_intervento as $a) {
        $label = trim(($a['codice'] ? $a['codice'].' - ' : '').($a['descrizione'] ?? ''));
        if($label==='') $label = trim(($a['marca'] ?? '').' '.($a['modello'] ?? ''));
        if($label!=='') $assets_nomi[] = $label;
        $assets_dettagli[] = [
            'codice' => $a['codice'] ?? '',
            'descrizione' => $a['descrizione'] ?? '',
            'marca' => $a['marca'] ?? '',
            'modello' => $a['modello'] ?? '',
            'data_revisione' => $a['data_revisione'] ?? '',
            'garanzia' => $a['garanzia'] ?? ''
        ];
    }
    // Colori intervento: ocra per sospesi, fucsia per Revisione asset, giallo chiaro per garanzia - caratteri neri
    if($isSospeso){
        $bgIntervento = '#d9a441'; // ocra per sospesi
        $borderIntervento = '#b7791f';
        $textIntervento = '#000000'; // caratteri neri
        $classIntervento = 'intervento-sospeso-ocra';
    }
    if($isRevisioneAssetNote){
        $bgIntervento = '#c026d3'; // fucsia per Revisione asset
        $borderIntervento = '#a21caf';
        $textIntervento = '#ffffff'; // caratteri bianchi su fucsia
        $classIntervento = 'intervento-revisione-asset';
        if($isSospeso){
            $bgIntervento = '#d9a441'; // sospeso ocra ha priorità anche per Revisione asset
            $borderIntervento = '#b7791f';
            $textIntervento = '#000000';
            $classIntervento = 'intervento-revisione-sospeso-ocra';
        }
    } elseif($isGaranziaIntervento){
        $bgIntervento = '#fef9c3';
        $borderIntervento = '#facc15';
        $textIntervento = '#854d0e';
        $classIntervento = 'intervento-garanzia';
    }elseif(!$isSospeso){
        $bgIntervento = null;
        $borderIntervento = null;
        $textIntervento = null;
        $classIntervento = '';
    }
    $eventi[] = [
        'id' => (string)$iid,
        'title' => $orario . ' ' . $i['cliente'],
        'start' => $i['data_intervento'],
        'backgroundColor' => $bgIntervento,
        'borderColor' => $borderIntervento,
        'textColor' => $textIntervento,
        'classNames' => $classIntervento ? [$classIntervento] : [],
        'extendedProps' => [
            'id' => $iid,
            'cliente' => $i['cliente'],
            'cliente_id' => intval($i['cliente_id']),
            'tecnico' => $i['tecnico'],
            'tecnico_id' => intval($i['tecnico_id']),
            'servizio' => $i['servicio'],
            'servizio_id' => intval($i['servizio_id']),
            'tipo' => $i['tipo'],
            'tipo_id' => intval($i['tipo_id']),
            'accettatore' => $i['accettatore'] ?? '',
            'costo' => $i['costo'],
            'ore' => $i['ore_da_fatturare'],
            'note' => $i['note'],
            'risolto' => intval($i['risolto']),
            'da_fatturare' => intval($i['da_fatturare'] ?? 0),
            'data_intervento' => $i['data_intervento'],
            'stato_colore' => $colore,
            'stato_testo' => $stato_testo,
            'assets' => $assets_nomi,
            'asset_ids' => $assets_ids,
            'asset_dettagli' => $assets_dettagli,
            'isInterventoRevisione' => $isInterventoRevisione,
            'isPlaceholder' => false
        ]
    ];
}

// ===== SENIOR 2026: Asset per scadenza revisione - eventi gialli sul calendario =====
try {
    $stmt_rev = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id WHERE a.data_revisione IS NOT NULL AND TRIM(a.data_revisione) != '' AND COALESCE(a.attivo,1)=1 ORDER BY a.data_revisione ASC");
    $asset_revisioni = $stmt_rev->fetchAll(PDO::FETCH_ASSOC);
    foreach ($asset_revisioni as $ar) {
        $data_rev_raw = $ar['data_revisione'];
        try {
            $dt_rev = new DateTime($data_rev_raw);
            if (strlen($data_rev_raw) <= 10) { $dt_rev->setTime(9,0,0); }
            $start_rev = $dt_rev->format('Y-m-d H:i:s');
            $label_rev = trim(($ar['codice'] ? $ar['codice'].' - ' : '').($ar['descrizione'] ?? ''));
            if ($label_rev === '') { $label_rev = trim(($ar['marca'] ?? '').' '.($ar['modello'] ?? '')); }
            if ($label_rev === '') { $label_rev = 'Asset #'.$ar['id']; }
            $cliente_rev = $ar['cliente_nome'] ?? 'Cliente N/D';
            // SENIOR 2026: gestione appuntamento SI/NO + date EU + giallo chiaro/scuro
            $isAppuntamento = intval($ar['appuntamento'] ?? 0) === 1;
            $data_rev_eu = '';
            $garanzia_eu = '';
            try{
                if(!empty($ar['data_revisione'])){
                    $d = new DateTime($ar['data_revisione']);
                    $data_rev_eu = $d->format('d/m/Y');
                }
                if(!empty($ar['garanzia'])){
                    $dg = new DateTime($ar['garanzia']);
                    $garanzia_eu = $dg->format('d/m/Y');
                }
            }catch(Exception $e){}
            if($isAppuntamento){
                $bgColor = '#fef9c3'; // giallo chiaro SI - asset
                $borderColor = '#facc15';
                $textColor = '#854d0e';
                $statoColore = '#eab308';
                $classExtra = 'revisione-appuntamento';
                $statoTesto = 'Appuntamento SI - Giallo Chiaro';
            }else{
                $bgColor = '#fef08a'; // giallo chiaro NO - asset (leggermente più scuro per distinzione ma sempre giallo chiaro)
                $borderColor = '#facc15';
                $textColor = '#854d0e';
                $statoColore = '#ca8a04';
                $classExtra = 'revisione-giallo-chiaro';
                $statoTesto = 'Scadenza Revisione - Giallo Chiaro';
            }
            $eventi[] = [
                'id' => 'rev-'.$ar['id'],
                'title' => ' Rev: '.$label_rev.( !empty($ar['periodicita']) ? ' ('.$ar['periodicita'].'m)' : '' ),
                'start' => $start_rev,
                'allDay' => false,
                'backgroundColor' => $bgColor,
                'borderColor' => $borderColor,
                'textColor' => $textColor,
                'classNames' => ['asset-revisione',$classExtra],
                'extendedProps' => [
                    'id' => 'rev-'.$ar['id'],
                    'isRevisione' => true,
                    'isPlaceholder' => false,
                    'cliente' => $cliente_rev,
                    'cliente_id' => intval($ar['cliente_id']),
                    'tecnico' => '',
                    'tecnico_id' => 0,
                    'servizio' => 'Revisione programmata',
                    'servizio_id' => 0,
                    'tipo' => 'Scadenza Revisione',
                    'tipo_id' => 0,
                    'accettatore' => '',
                    'costo' => 0,
                    'ore' => 0,
                    'note' => $ar['note'] ?? ('Revisione asset: '.$label_rev),
                    'risolto' => 0,
                    'stato_colore' => $statoColore,
                    'stato_testo' => $statoTesto,
                    'asset_id' => intval($ar['id']),
                    'asset_codice' => $ar['codice'] ?? '',
                    'asset_descrizione' => $ar['descrizione'] ?? '',
                    'asset_marca' => $ar['marca'] ?? '',
                    'asset_modello' => $ar['modello'] ?? '',
                    'periodicita' => $ar['periodicita'] ?? '',
                    'garanzia' => $ar['garanzia'] ?? '',
                    'garanzia_eu' => $garanzia_eu,
                    'data_revisione_eu' => $data_rev_eu,
                    'appuntamento' => $isAppuntamento ? 1 : 0,
                    'link' => $ar['link'] ?? '',
                    'asset_note' => $ar['note'] ?? '',
                    'data_revisione' => $data_rev_raw,
                    'data_intervento' => $start_rev,
                ]
            ];
        } catch(Exception $e) { continue; }
    }
} catch(Exception $e) {
    error_log('Asset revisione calendario: '.$e->getMessage());
}

// ===== SENIOR 2026: Scadenze da scacli.xls - XLSX parser senza dipendenze =====
if (!function_exists('senior_leggi_scacli_xlsx')) {
function senior_leggi_scacli_xlsx($filePath) {
    $out = [];
    if (!file_exists($filePath)) return $out;
    if (!class_exists('ZipArchive')) {
        error_log('ZipArchive mancante per scacli.xls');
        return $out;
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        error_log('Impossibile aprire scacli.xls come zip: '.$filePath);
        return $out;
    }
    $sharedStrings = [];
    $ssIdx = $zip->locateName('xl/sharedStrings.xml');
    if ($ssIdx !== false) {
        $ssXml = $zip->getFromIndex($ssIdx);
        if ($ssXml !== false) {
            $dom = new DOMDocument();
            libxml_use_internal_errors(true);
            @$dom->loadXML($ssXml);
            libxml_clear_errors();
            $sis = $dom->getElementsByTagName('si');
            foreach ($sis as $si) {
                $tNodes = $si->getElementsByTagName('t');
                $txt = '';
                foreach ($tNodes as $tn) {
                    $txt .= $tn->nodeValue;
                }
                $sharedStrings[] = $txt;
            }
        }
    }
    $sheetIdx = $zip->locateName('xl/worksheets/sheet1.xml');
    if ($sheetIdx === false) {
        // prova sheet2 o primo disponibile
        for ($i=0; $i<$zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, 'xl/worksheets/sheet') !== false) { $sheetIdx = $i; break; }
        }
    }
    if ($sheetIdx === false) {
        $zip->close();
        return $out;
    }
    $sheetXml = $zip->getFromIndex($sheetIdx);
    $zip->close();
    if ($sheetXml === false) return $out;
    $domSheet = new DOMDocument();
    libxml_use_internal_errors(true);
    @$domSheet->loadXML($sheetXml);
    libxml_clear_errors();
    $rows = $domSheet->getElementsByTagName('row');
    $headerMap = [];
    $first = true;
    foreach ($rows as $row) {
        $cells = $row->getElementsByTagName('c');
        $rowData = [];
        $colIdx = 0;
        // Per gestire celle vuote con riferimento r (A1, B1...), usiamo r se disponibile per posizionare correttamente
        // Mappa semplice: col lettera -> index
        $tempRow = [];
        foreach ($cells as $c) {
            $rAttr = $c->getAttribute('r'); // es A1
            $computedIdx = $colIdx;
            if ($rAttr) {
                // estrai lettere
                preg_match('/^([A-Z]+)/', $rAttr, $m);
                if (!empty($m[1])) {
                    $letters = $m[1];
                    $num = 0;
                    for ($li=0; $li<strlen($letters); $li++) {
                        $num = $num*26 + (ord($letters[$li]) - 64);
                    }
                    $computedIdx = $num - 1; // 0-based
                }
            }
            $type = $c->getAttribute('t');
            $value = '';
            $vNode = $c->getElementsByTagName('v')->item(0);
            if ($vNode) {
                $v = $vNode->nodeValue;
                if ($type === 's') {
                    $si = intval($v);
                    $value = $sharedStrings[$si] ?? '';
                } else {
                    $value = $v;
                }
            } else {
                $isNodes = $c->getElementsByTagName('is');
                if ($isNodes->length > 0) {
                    $tNodes = $isNodes->item(0)->getElementsByTagName('t');
                    $txt = '';
                    foreach ($tNodes as $tn) $txt .= $tn->nodeValue;
                    $value = $txt;
                }
            }
            $tempRow[$computedIdx] = trim($value);
            $colIdx++;
        }
        // normalizza rowData in ordine 0..max
        if (empty($tempRow)) continue;
        $maxIdx = max(array_keys($tempRow));
        $rowData = [];
        for ($i=0; $i<=$maxIdx; $i++) {
            $rowData[$i] = $tempRow[$i] ?? '';
        }
        if ($first) {
            // header
            foreach ($rowData as $idx => $h) {
                $hUpper = strtoupper(trim($h));
                $hUpper = preg_replace('/\s+/', '', $hUpper); // rimuovi spazi per sicurezza ma mantieni nome base
                // mappatura flessibile: CODICE, CLIENTE, PARTITA, DATADOC, DATASCA, TOTALE, TIPOSCA, MAIL
                // conserva originale upper senza spazi per match
                $orig = strtoupper(trim($h));
                $headerMap[$idx] = $orig;
            }
            $first = false;
            continue;
        }
        $assoc = [];
        foreach ($headerMap as $idx => $hName) {
            $key = $hName;
            // normalizza chiavi comuni
            $keyNorm = str_replace(' ', '', $key);
            $assoc[$keyNorm] = $rowData[$idx] ?? '';
            // conserva anche con spazi originali per sicurezza
            $assoc[$key] = $rowData[$idx] ?? '';
        }
        // Se riga vuota salta
        $hasData = false;
        foreach ($assoc as $v) { if (trim($v) !== '') { $hasData = true; break; } }
        if (!$hasData) continue;
        $out[] = $assoc;
    }
    return $out;
}
}

try {
    $scacliPath = __DIR__ . '/scacli.xls';
    if (!file_exists($scacliPath)) {
        // fallback per compatibilità
        $altPaths = [__DIR__ . '/scacli.xlsx', __DIR__ . '/SCACLI.xls', __DIR__ . '/SCACLI.XLS'];
        foreach ($altPaths as $ap) { if (file_exists($ap)) { $scacliPath = $ap; break; } }
    }
    $scadenzeRaw = senior_leggi_scacli_xlsx($scacliPath);
    $todayScad = new DateTime('today');
    foreach ($scadenzeRaw as $sIdx => $sca) {
        // Recupera campi con fallback case-insensitive
        $getField = function($names) use ($sca) {
            foreach ($names as $n) {
                if (isset($sca[$n]) && trim($sca[$n]) !== '') return trim($sca[$n]);
                $nNoSpace = str_replace(' ', '', $n);
                if (isset($sca[$nNoSpace]) && trim($sca[$nNoSpace]) !== '') return trim($sca[$nNoSpace]);
                // cerca case-insensitive
                foreach ($sca as $k=>$v) {
                    if (strtoupper($k) === strtoupper($n) && trim($v) !== '') return trim($v);
                    if (strtoupper(str_replace(' ','',$k)) === strtoupper(str_replace(' ','',$n)) && trim($v) !== '') return trim($v);
                }
            }
            return '';
        };
        $datascaRaw = $getField(['DATASCA', 'DATA SCADENZA', 'DATASCADENZA', 'SCADENZA']);
        if ($datascaRaw === '') continue;
        $dt = null;
        $formats = ['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'm/d/Y', 'Y/m/d'];
        foreach ($formats as $fmt) {
            $d = DateTime::createFromFormat($fmt, $datascaRaw);
            if ($d && $d->format($fmt) === $datascaRaw) { $dt = $d; break; }
            // prova con trim
            $d = DateTime::createFromFormat($fmt, trim($datascaRaw));
            if ($d) { $dt = $d; break; }
        }
        if (!$dt) {
            try { $dt = new DateTime($datascaRaw); } catch(Exception $e) { continue; }
        }
        $dt->setTime(9,0,0);
        $dtDateOnly = new DateTime($dt->format('Y-m-d'));
        $isPast = $dtDateOnly < $todayScad;
        $bgColor = $isPast ? '#dc2626' : '#16a34a';
        $borderColor = $isPast ? '#991b1b' : '#15803d';
        $textColor = '#ffffff';
        $statoColore = $bgColor;
        $statoTesto = $isPast ? 'Scaduta - Rosso' : 'Futura - Verde';
        $classExtra = $isPast ? 'scadenza-rossa' : 'scadenza-verde';

        $codice = $getField(['CODICE']);
        $cliente = $getField(['CLIENTE']);
        $partita = $getField(['PARTITA']);
        $datadoc = $getField(['DATADOC', 'DATA DOC']);
        $totale = $getField(['TOTALE']);
        $tiposca = $getField(['TIPOSCA', 'TIPO SCADENZA']);
        $mail = $getField(['MAIL', 'EMAIL']);

        $title = '💰 '.($cliente ?: 'Scadenza').' - €'.($totale ?: '0');
        $start = $dt->format('Y-m-d H:i:s');

        $eventi[] = [
            'id' => 'scacli-'.$sIdx.'-'.md5($codice.$cliente.$datascaRaw),
            'title' => $title,
            'start' => $start,
            'allDay' => false,
            'backgroundColor' => $bgColor,
            'borderColor' => $borderColor,
            'textColor' => $textColor,
            'classNames' => ['scadenza-scacli', $classExtra],
            'extendedProps' => [
                'id' => 'scacli-'.$sIdx,
                'isScadenza' => true,
                'isRevisione' => false,
                'isPlaceholder' => false,
                'isPast' => $isPast,
                'cliente' => $cliente,
                'cliente_nome' => $cliente,
                'codice' => $codice,
                'partita' => $partita,
                'datadoc' => $datadoc,
                'datasca' => $datascaRaw,
                'datasca_eu' => $dt->format('d/m/Y'),
                'datasca_iso' => $dt->format('Y-m-d'),
                'totale' => $totale,
                'tiposca' => $tiposca,
                'mail' => $mail,
                'stato_colore' => $statoColore,
                'stato_testo' => $statoTesto,
                'data_intervento' => $start,
                // compatibilità tooltip generico
                'tecnico' => $tiposca ?: 'Scadenza',
                'servizio' => 'Scadenza Cliente',
                'tipo' => 'Scadenza',
            ]
        ];
    }
} catch(Exception $e) {
    error_log('Scadenze scacli.xls: '.$e->getMessage());
}

$clienti = $pdo->query("SELECT id, codice, ragione_sociale, email FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();
$tecnici = $pdo->query("SELECT * FROM tecnici ORDER BY nome ASC")->fetchAll();
$servizi = $pdo->query("SELECT * FROM servizi ORDER BY nome_servizio ASC")->fetchAll();
$tipi = $pdo->query("SELECT * FROM tipi_intervento ORDER BY tipo ASC")->fetchAll();
$asset_all = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id WHERE COALESCE(a.attivo,1) = 1 ORDER BY c.ragione_sociale ASC, a.descrizione ASC")->fetchAll();
$asset_all_tutti = $pdo->query("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON a.cliente_id = c.id ORDER BY c.ragione_sociale ASC, a.descrizione ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Calendario Interventi</title>
    <script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js'></script>
    <script src="https://cdn.asprise.com/scannerjs/scanner.js"></script>
    <style>

        body { font-family: sans-serif; padding: 10px; background-color: #ffffff !important; min-height: 100vh; margin: 0; box-sizing: border-box; }
        #calendar { max-width: 100%; margin: 0 auto; background: white; padding: 10px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        
        /* Celle allargate per mobile in vista griglia e sfondo celeste chiaro sfumato verso il basso */
        .fc .fc-daygrid-day { 
            min-height: 120px !important; 
            background: linear-gradient(to bottom, #e0f7fa, #b3e5fc) !important;
        }

        /* Sfondo del giorno attuale: blu scuro sfumato verso l'alto */
        .fc .fc-daygrid-day.fc-day-today {
            background: linear-gradient(to top, #1e3a8a, #1e40af) !important;
        }
		
		     .fc .fc-daygrid-day.fc-day-today .fc-daygrid-day-number {
            color: #ffffff !important;
        }



.fc .fc-daygrid-day.fc-day-today {
    background: linear-gradient(to top, #dcfce7, #f0fdf4) !important;
}
.fc .fc-daygrid-day.fc-day-today .fc-daygrid-day-number {
    color: #166534 !important;
}


        
        /* Carattere grassetto per gli interventi */
        .fc-event, .fc-event-main, .fc-daygrid-event { 
            font-weight: bold !important; 
            white-space: nowrap; 
            overflow: hidden; 
            text-overflow: ellipsis; 
            display: flex; 
            align-items: center; 
        }

        /* Nasconde il pallino nativo della vista lista per evitare duplicati col nostro indicatore */
        .fc-list-event-graphic { display: none !important; }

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
            gap: 4px !important;
        }

        .fc-toolbar-title {
            font-size: 1.15rem !important;
            font-weight: 600;
            margin: 0 8px !important;
            white-space: nowrap !important;
            text-transform: capitalize !important; /* Inizia con lettera maiuscola */
        }

        /* Bottoni in testata colore celeste */
        .fc .fc-button-primary {
            background-color: #4fc3f7 !important;
            border-color: #29b6f6 !important;
            color: #003366 !important;
            font-weight: 600 !important;
        }
        .fc .fc-button-primary:hover {
            background-color: #29b6f6 !important;
            border-color: #03a9f4 !important;
        }
        .fc .fc-button-primary:not(:disabled).fc-button-active, 
        .fc .fc-button-primary:not(:disabled):active {
            background-color: #03a9f4 !important;
            border-color: #0288d1 !important;
        }
/* SENIOR FIX: tasto Manuale viola a sinistra di Mese */
.fc .fc-manualeCalendario-button {
  background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%) !important;
  border: none !important;
  color: #ffffff !important;
  box-shadow: 0 3px 8px rgba(124,58,237,0.35) !important;
  margin-right: 18px !important;
  margin-left: -8px !important;
}
.fc .fc-manualeCalendario-button:hover {
  background: linear-gradient(135deg, #6d28d9 0%, #5b21b6 100%) !important;
  transform: translateY(-1px);
}
/* DUP */ .fc .fc-manualeCalendario-button-OLD {
  background: linear-gradient(135deg, #7c3aed 0%, #6d28d9 100%) !important;
  border: none !important;
  color: #ffffff !important;
  box-shadow: 0 3px 8px rgba(124,58,237,0.35) !important;
}
.fc .fc-manualeCalendario-button:hover {
  background: linear-gradient(135deg, #6d28d9 0%, #5b21b6 100%) !important;
  transform: translateY(-1px);
}


        /* Tooltip centrato a schermo con angoli arrotondati */
        #custom-tooltip {
            display: none;
            position: fixed;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            z-index: 10000;
            background: #e0f7fa;
            border: 1px solid #80deea;
            border-radius: 12px;
            padding: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.25);
            font-size: 14px;
            color: #006064;
            width: max-content;
            max-width: 90vw;
            white-space: pre-line;
            pointer-events: none;
            line-height: 1.4;
            font-weight: bold;
        }

        /* SPECIFICO DESKTOP: Fa entrare il calendario nel monitor senza scroll di pagina */
        @media (min-width: 769px) {
            body { height: 100vh; overflow: hidden; }
            #calendar { height: 88vh !important; }
            .fc .fc-daygrid-day { min-height: unset !important; }
        }

        /* 1. MOBILE IN POSIZIONE VERTICALE (PORTRAIT) - Unica riga per i controlli */
        @media (max-width: 768px) and (orientation: portrait) {
            #calendar { min-height: 700px; padding-top: 80px !important; }
            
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
                padding: 10px !important;
                margin: 0 !important;
                border-bottom: 2px solid #e0e0e0;
                box-sizing: border-box !important;
                box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            }
            
            .fc .fc-toolbar-chunk { 
                display: flex !important; 
                flex-wrap: nowrap !important; 
                align-items: center !important; 
                white-space: nowrap !important;
                gap: 2px !important;
                width: auto !important;
                order: unset !important;
                margin-bottom: 0 !important;
            }

            .fc-toolbar-title {
                font-size: 0.95rem !important;
                margin: 0 4px !important;
            }
            
            .fc-event { font-size: 0.85em; }
        }

        /* 2. MOBILE IN POSIZIONE ORIZZONTALE (LANDSCAPE) */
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
                border-bottom: 2px solid #e0e0e0;
                box-sizing: border-box !important;
                box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            }
            
            .fc .fc-toolbar-chunk {
                order: unset !important;
                width: auto !important;
                display: flex !important;
                flex-wrap: nowrap !important;
                gap: 4px !important;
            }
            .fc .fc-toolbar-chunk:nth-child(1) { justify-content: flex-start !important; }
            .fc .fc-toolbar-chunk:nth-child(2) { text-align: center !important; font-size: 1.1em !important; }
            .fc .fc-toolbar-chunk:nth-child(3) { justify-content: flex-end !important; }
            
            .fc-event { font-size: 0.8em; }
        }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); }
        .modal-content { 
            background: linear-gradient(to bottom, #e0f7fa, #b3e5fc); 
            margin: 5% auto; padding: 20px; border-radius: 5px; width: 90%; max-width: 500px; max-height: 80vh; overflow-y: auto; box-shadow: 0 5px 15px rgba(0,0,0,0.3); 
        }
        .close { float: right; cursor: pointer; font-size: 28px; }
        label { display: block; margin-top: 8px; font-weight: bold; font-size: 13px; }
        input, select, textarea { width: 100%; padding: 8px; margin-top: 2px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; }
        
        /* Box di visualizzazione dati modale dettaglio */
        .detail-field { padding: 8px; background: rgba(255, 255, 255, 0.6); border: 1px solid #b2ebf2; border-radius: 4px; margin-top: 2px; font-size: 14px; }

        .asset-item { display: flex; flex-direction: column; margin-bottom: 8px; border-bottom: 1px solid #b2ebf2; padding: 8px 0; }
        .asset-row { display: flex; align-items: center; gap: 10px; }
        .asset-row input[type="checkbox"] { width: 20px; height: 20px; cursor: pointer; flex-shrink: 0; }
        .asset-info { font-size: 0.8em; color: #006064; margin-left: 30px; }
        .indicatore-stato { height: 8px; width: 8px; border-radius: 50%; display: inline-block; margin-right: 5px; flex-shrink: 0; }
    
    
        /* ===== SENIOR UPGRADE 2026: Toast Professionali - slide da destra a sinistra ===== */
        #toastContainer {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 10005;
            display: flex;
            flex-direction: column;
            gap: 12px;
            pointer-events: none;
            max-width: 420px;
            width: calc(100vw - 32px);
        }
        .toast-prof {
            pointer-events: auto;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 14px 16px;
            border-radius: 12px;
            font-family: Inter, system-ui, -apple-system, sans-serif;
            font-size: 13.5px;
            font-weight: 500;
            line-height: 1.45;
            box-shadow: 0 10px 25px rgba(0,0,0,0.12), 0 4px 12px rgba(0,0,0,0.08);
            border: 1px solid rgba(0,0,0,0.06);
            border-left-width: 4px;
            border-left-style: solid;
            backdrop-filter: blur(8px);
            transform: translateX(120%);
            opacity: 0;
            animation: toastSlideInRight 0.48s cubic-bezier(0.16,1,0.3,1) forwards;
            position: relative;
            overflow: hidden;
            word-wrap: break-word;
            cursor: default;
        }
        .toast-prof.toast-hide {
            animation: toastSlideOutRight 0.38s cubic-bezier(0.7,0,0.84,0) forwards;
        }
        .toast-prof .toast-icon {
            flex-shrink: 0;
            width: 30px; height: 30px;
            border-radius: 8px;
            display:flex; align-items:center; justify-content:center;
            font-size: 16px; font-weight: 700;
            line-height: 1;
        }
        .toast-prof .toast-content { flex:1; min-width:0; }
        .toast-prof .toast-title { font-weight: 700; font-size: 13px; margin-bottom: 2px; letter-spacing: 0.02em; text-transform: uppercase; }
        .toast-prof .toast-msg { opacity: 0.92; font-weight: 500; }
        .toast-prof .toast-close {
            background: none; border: none; cursor: pointer;
            opacity: 0.45; padding: 4px 6px; font-size: 14px; line-height:1;
            border-radius: 6px; flex-shrink:0; transition: all 0.2s;
        }
        .toast-prof .toast-close:hover { opacity: 0.9; background: rgba(0,0,0,0.08); }
        .toast-prof .toast-progress {
            position: absolute; bottom: 0; left: 0;
            height: 3px; width: 100%;
            transform-origin: left;
            animation: toastProgress linear forwards;
            opacity: 0.85;
        }

        /* Colori adeguati - professionale */
        .toast-prof.toast-success {
            background: #f0fdf4; color: #14532d;
            border-left-color: #22c55e; border-color: #bbf7d0;
        }
        .toast-prof.toast-success .toast-icon { background:#dcfce7; color:#16a34a; }
        .toast-prof.toast-success .toast-progress { background:#22c55e; }

        .toast-prof.toast-error {
            background: #fef2f2; color: #7f1d1d;
            border-left-color: #ef4444; border-color: #fecaca;
        }
        .toast-prof.toast-error .toast-icon { background:#fee2e2; color:#dc2626; }
        .toast-prof.toast-error .toast-progress { background:#ef4444; }

        .toast-prof.toast-warning {
            background: #fffbeb; color: #78350f;
            border-left-color: #f59e0b; border-color: #f0abfc;
        }
        .toast-prof.toast-warning .toast-icon { background:#fce7f3; color:#d97706; }
        .toast-prof.toast-warning .toast-progress { background:#f59e0b; }

        .toast-prof.toast-info {
            background: #eff6ff; color: #1e3a8a;
            border-left-color: #3b82f6; border-color: #bfdbfe;
        }
        .toast-prof.toast-info .toast-icon { background:#dbeafe; color:#2563eb; }
        .toast-prof.toast-info .toast-progress { background:#3b82f6; }

        /* Animazioni destra -> sinistra */
        @keyframes toastSlideInRight {
            0% { transform: translateX(120%); opacity: 0; }
            60% { transform: translateX(-8px); opacity: 1; }
            100% { transform: translateX(0); opacity: 1; }
        }
        @keyframes toastSlideOutRight {
            0% { transform: translateX(0); opacity: 1; }
            100% { transform: translateX(120%); opacity: 0; }
        }
        @keyframes toastProgress {
            from { transform: scaleX(1); }
            to { transform: scaleX(0); }
        }

        /* Compatibilità vecchio .toast se usato inline */
        .toast { /* legacy alias */
            pointer-events:auto; border-radius:12px; box-shadow:0 10px 25px rgba(0,0,0,0.12);
            animation: toastSlideInRight 0.48s cubic-bezier(0.16,1,0.3,1) forwards;
        }

        @media (max-width: 767px) {
            #toastContainer {
                top: 12px; right: 12px; left: 12px;
                max-width: none; width: auto;
            }
            .toast-prof { max-width: 100%; font-size: 13px; padding: 12px 14px; }
        }

        /* ===== Asset Revisione - giallo calendario ===== */
        .fc-event.asset-revisione {
            background-color: #fae8ff !important;
            border-color: #eab308 !important;
            color: #854d0e !important;
        }
        .fc-event.asset-revisione .fc-event-main {
            color: #854d0e !important;
        }
        .indicatore-stato.revisione { 
            background-color: #facc15 !important; 
            box-shadow: 0 0 0 2px rgba(250,204,21,0.3);
        }

    
        .fc-event.intervento-revisione-asset {
            background: #c026d3 !important;
            border-color: #a21caf !important;
            color: #ffffff !important;
            font-weight: 700 !important;
        }
        .fc-event.intervento-revisione-asset .indicatore-stato {
            background-color: #ffffff !important;
        }

        /* ===== SENIOR 2026: Scadenze scacli.xls - rosso/verde ===== */
        .fc-event.scadenza-scacli {
            font-weight: 700 !important;
            border-width: 2px !important;
            box-shadow: 0 2px 6px rgba(0,0,0,0.15) !important;
        }
        .fc-event.scadenza-rossa {
            background-color: #dc2626 !important;
            border-color: #991b1b !important;
            color: #ffffff !important;
        }
        .fc-event.scadenza-rossa .fc-event-main {
            color: #ffffff !important;
        }
        .fc-event.scadenza-verde {
            background-color: #16a34a !important;
            border-color: #15803d !important;
            color: #ffffff !important;
        }
        .fc-event.scadenza-verde .fc-event-main {
            color: #ffffff !important;
        }
        .fc-event.scadenza-scacli .indicatore-stato {
            background-color: #ffffff !important;
            box-shadow: 0 0 0 2px rgba(255,255,255,0.5) !important;
        }
        /* Tooltip scadenza - stili interni */
        .tooltip-scadenza-rossa { border-left: 5px solid #dc2626 !important; }
        .tooltip-scadenza-verde { border-left: 5px solid #16a34a !important; }

@keyframes pulse{0%{opacity:1}50%{opacity:.5}100%{opacity:1}}
.readonly-field{background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%) !important;border:1.5px solid #bae6fd !important;color:#0c4a6e !important}

/* SENIOR 2026: Giorno attuale cerchiato in evidenza */
.fc-day-today .fc-daygrid-day-number{
    background: #0ea5e9 !important;
    color: #ffffff !important;
    border-radius: 50% !important;
    width: 30px !important;
    height: 30px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    font-weight: 800 !important;
    font-size: 13px !important;
    border: 2px solid #0284c7 !important;
    box-shadow: 0 0 0 3px rgba(14,165,233,0.25), 0 2px 6px rgba(14,165,233,0.3) !important;
    line-height: 1 !important;
    margin: 2px !important;
}
.fc-day-today{
    background: rgba(14,165,233,0.06) !important;
}
.fc-day-today .fc-daygrid-day-top{
    justify-content: center !important;
}

#custom-tooltip{ pointer-events:auto !important; z-index:10000 !important; border-radius:12px !important; }
#custom-tooltip a, #custom-tooltip button{ pointer-events:auto !important; }
.mail-scadenza-link{ display:inline-flex; align-items:center; gap:4px; background:#dbeafe; color:#1e40af; border:1px solid #93c5fd; padding:4px 8px; border-radius:8px; font-weight:700; font-size:12px; text-decoration:none; cursor:pointer; }
.fc-day-today .fc-daygrid-day-number{ background:#0ea5e9 !important; color:#fff !important; border-radius:50% !important; width:30px !important; height:30px !important; display:inline-flex !important; align-items:center !important; justify-content:center !important; font-weight:800 !important; border:2px solid #0284c7 !important; box-shadow:0 0 0 3px rgba(14,165,233,0.25) !important; }
.fc-event[data-is-revisione="1"], .fc-event.isRevisione, .revisione-asset, [data-revisione-asset="1"] { border-radius:10px !important; overflow:hidden !important; }
.fc-event[data-is-scadenza="1"], .scadenza-event { border-radius:10px !important; overflow:hidden !important; }
.fc-event { border-radius:8px !important; }
/* SENIOR REGOLA PERMANENTE 1: nella stampa NON mostrare le griglie del calendario - FIX PAGINA BIANCA + EXTRA PAGINA */
@media print {
  @page { size: A4; margin:12mm 12mm 15mm 12mm; }
  html, body { height:auto !important; margin:0 !important; padding:0 !important; overflow:visible !important; background:white !important; }
  body > * { display:none !important; }
  #stampaA4Container { display:block !important; position:static !important; width:100% !important; height:auto !important; margin:0 !important; padding:0 !important; background:white !important; overflow:visible !important; }
  #stampaA4Container table{ border-collapse:collapse !important; page-break-inside:auto; }
  #stampaA4Container tr{ page-break-inside:avoid; }
}


/* SENIOR 2026: Sidebar verticale destra collassata + ⚙ affianco Lista + pulsanti piccoli con tooltip + stampa auto-chiusura */
.fc-filtroTecnico-button{display:none !important;}
.fc-sidebarToggle-button{background:#f1f5f9 !important; color:#334155 !important; border:1.5px solid #cbd5e1 !important; font-weight:800 !important; border-radius:7px !important; padding:5px 11px !important; font-size:14px !important; margin-left:6px !important; transition:all 0.2s ease !important;}
.fc-sidebarToggle-button:hover{background:#e2e8f0 !important; transform:translateY(-1px); box-shadow:0 2px 8px rgba(0,0,0,0.12) !important; border-color:#94a3b8 !important;}
.fc-header-toolbar .fc-toolbar-chunk:last-child{display:flex; align-items:center; gap:4px;}
.fc-header-toolbar .fc-toolbar-chunk .fc-button-group{margin-right:2px;}

#layoutCalendarioConFiltri{display:flex; gap:12px; align-items:flex-start; width:100%;}
#layoutCalendarioConFiltri > div:first-child{flex:1; min-width:0;}
#sidebarFiltriDestra{width:44px !important; background:#f8fafc; border:1.5px solid #e2e8f0; border-radius:12px; padding:6px; position:sticky; top:10px; box-shadow:0 2px 8px rgba(0,0,0,0.06); transition:width 0.32s cubic-bezier(0.4,0,0.2,1), background 0.2s ease; overflow:hidden; z-index:5;}
#sidebarFiltriDestra.sidebar-aperta{width:175px !important; padding:10px !important; background:#ffffff !important; box-shadow:0 6px 20px rgba(0,0,0,0.12) !important;}
#sidebarFiltriDestra #sidebarContent{display:none;}
#sidebarFiltriDestra.sidebar-aperta #sidebarContent{display:flex !important; flex-direction:column; gap:6px; animation: fadeIn 0.28s ease;}
#sidebarFiltriDestra #sidebarTitolo, #sidebarFiltriDestra #sidebarFreccia{display:none;}
#sidebarFiltriDestra.sidebar-aperta #sidebarTitolo, #sidebarFiltriDestra.sidebar-aperta #sidebarFreccia{display:inline !important;}
#sidebarFiltriDestra #sidebarHeader:hover{background:#e2e8f0; border-radius:6px;}
@keyframes fadeIn{from{opacity:0; transform:translateY(-4px);} to{opacity:1; transform:translateY(0);}}
#sidebarFiltriDestra button{transition:all 0.15s ease; position:relative; white-space:nowrap;}
#sidebarFiltriDestra button:hover{transform:translateY(-1px); box-shadow:0 3px 8px rgba(0,0,0,0.12);}
#sidebarFiltriDestra button[title]:hover::after{content:attr(title); position:absolute; right:100%; top:50%; transform:translateY(-50%); background:#1e293b; color:white; padding:7px 9px; border-radius:7px; font-size:10px; width:200px; z-index:1000; margin-right:10px; pointer-events:none; line-height:1.35; box-shadow:0 4px 12px rgba(0,0,0,0.25);}
#contenitoreFiltriCollassabile{display:none; flex-direction:column; gap:8px;}
#contenitoreFiltriCollassabile.aperta{display:flex !important; animation: slideDown 0.25s ease;}
@keyframes slideDown{from{opacity:0; transform:translateY(-6px);} to{opacity:1; transform:translateY(0);}}
@media (max-width: 900px){
  #layoutCalendarioConFiltri{flex-direction:column;}
  #sidebarFiltriDestra{width:100% !important; position:relative; top:0;}
  #sidebarFiltriDestra button[title]:hover::after{display:none;}
}


/* SENIOR 2026 FINAL: Sidebar collassata = calendario 100% allargato - Hover su ⚙ espande - Stampa senza nuova pagina */
.fc-filtroTecnico-button{display:none !important;}
.fc-sidebarToggle-button{background:#f1f5f9 !important; color:#334155 !important; border:1.5px solid #cbd5e1 !important; font-weight:800 !important; border-radius:7px !important; padding:5px 12px !important; font-size:15px !important; margin-left:8px !important; transition:all 0.2s ease !important; cursor:pointer !important;}
.fc-sidebarToggle-button:hover{background:#e0f2fe !important; border-color:#0ea5e9 !important; transform:translateY(-1px); box-shadow:0 3px 10px rgba(14,165,233,0.2) !important;}
.fc-header-toolbar .fc-toolbar-chunk:last-child{display:flex; align-items:center;}

#layoutCalendarioConFiltri{display:flex; gap:0; width:100%; position:relative;}
#calendarWrapper{flex:1; min-width:0; width:100%; transition:all 0.32s ease;}
#sidebarFiltriDestra{position:absolute; right:0; top:0; width:0; background:#ffffff; border:1.5px solid #e2e8f0; border-radius:12px; padding:0; box-shadow:0 8px 24px rgba(0,0,0,0.15); transition:width 0.32s cubic-bezier(0.4,0,0.2,1), opacity 0.25s ease, padding 0.2s ease; z-index:20; overflow:hidden; opacity:0; pointer-events:none;}
#sidebarFiltriDestra.sidebar-collassata{width:0 !important; padding:0 !important; opacity:0 !important; pointer-events:none !important; border-width:0 !important;}
#sidebarFiltriDestra.sidebar-aperta{width:185px !important; padding:10px !important; opacity:1 !important; pointer-events:auto !important; border-width:1.5px !important;}
#sidebarFiltriDestra #sidebarContent{display:none;}
#sidebarFiltriDestra.sidebar-aperta #sidebarContent{display:flex !important; flex-direction:column; gap:6px; animation: fadeIn 0.3s ease;}
#sidebarFiltriDestra #sidebarTitolo, #sidebarFiltriDestra #sidebarFreccia{display:none;}
#sidebarFiltriDestra.sidebar-aperta #sidebarTitolo, #sidebarFiltriDestra.sidebar-aperta #sidebarFreccia{display:inline !important;}
@keyframes fadeIn{from{opacity:0; transform:translateY(-6px);} to{opacity:1; transform:translateY(0);}}
#sidebarFiltriDestra button{transition:all 0.15s ease;}
#sidebarFiltriDestra button:hover{transform:translateY(-1px); box-shadow:0 3px 8px rgba(0,0,0,0.12);}
#contenitoreFiltriCollassabile{display:none; flex-direction:column; gap:8px;}
#contenitoreFiltriCollassabile.aperta{display:flex !important; animation: slideDown 0.25s ease;}
@keyframes slideDown{from{opacity:0; transform:translateY(-6px);} to{opacity:1; transform:translateY(0);}}
/* Stampa senza nuova pagina */
@media print{
  body *{visibility:hidden !important;}
  #stampaA4Container, #stampaA4Container *{visibility:visible !important;}
  #stampaA4Container{display:block !important; position:absolute !important; left:0 !important; top:0 !important; width:100% !important; background:white !important; padding:15px !important;}
  #layoutCalendarioConFiltri, #calendarWrapper, #sidebarFiltriDestra, .fc-header-toolbar{display:none !important;}
}
#stampaA4Container.print-mode{display:block !important;}
@media (max-width: 900px){
  #layoutCalendarioConFiltri{flex-direction:column;}
  #sidebarFiltriDestra{position:relative; width:100% !important; opacity:1 !important; pointer-events:auto !important;}
  #sidebarFiltriDestra.sidebar-collassata{width:100% !important; display:none !important;}
  #sidebarFiltriDestra.sidebar-aperta{position:relative; width:100% !important;}
}


/* SENIOR 2026: Modale stampa con fase di stampa inclusa - stampa filtrati ripristinata */
#modalStampa .modal-content{max-width:1000px;}
#modalStampa table{font-size:11px;}
@media print{
  body *{visibility:hidden !important;}
  #modalStampa, #modalStampa *{visibility:visible !important;}
  #modalStampa{position:absolute !important; left:0 !important; top:0 !important; width:100% !important; display:block !important; background:white !important; z-index:99999 !important;}
  #modalStampa .modal-content{box-shadow:none !important; border:none !important; max-width:100% !important; width:100% !important; margin:0 !important;}
  #modalStampa button, #modalStampa .close{display:none !important;}
}

</style>
    <style>
/* SOLO MODALE DASHBOARD - NON TOCCA LAYOUT CALENDARIO */

        .modal-content { background-color: #fff; padding: 15px; border-radius: 8px; width: 95%; max-width: 550px; max-height: 90vh; box-sizing: border-box; position: relative; margin: auto; display: flex; flex-direction: column; }

        #modalAsset .modal-content, #modalScadenze .modal-content { max-width: 1000px; width: 95%; }

        .modal-scrollable { overflow-y: auto; overflow-x: hidden; padding-bottom: 15px; flex-grow: 1; min-height: 150px; max-height: calc(90vh - 120px); }

        .btn-nuovo-mobile { display: block; background-color: #007bff; color: white; padding: 12px; border: none; border-radius: 4px; font-size: 14px; font-weight: bold; cursor: pointer; text-align: center; width: 100%; box-sizing: border-box; text-transform: uppercase; }

        .btn-nuovo-mobile:hover { background-color: #0056b3; }

        .close-nuovo { float: right; font-size: 28px; font-weight: bold; cursor: pointer; color: #aaa; line-height: 20px; }

        .close-nuovo:hover { color: #000; }


                /* SENIOR FIX MODALE - SCROLLABILE GARANTITO SU MONITOR PICCOLI - FINAL V3 */
        .modal-nuovo-overlay{
            position:fixed; inset:0; z-index:10002;
            background:rgba(15,23,42,0.65); backdrop-filter:blur(6px);
            display:none; 
            overflow-y:auto !important; 
            overflow-x:hidden;
            padding:12px;
            align-items:flex-start; 
            justify-content:center;
            box-sizing:border-box;
            height:100vh;
            height:100dvh;
            -webkit-overflow-scrolling:touch;
        }

        .modal-nuovo-overlay.show{ 
            display:block !important; 
            overflow-y:auto !important;
        }

        .modal-nuovo-content{
            background:#eaf6ff; 
            width:98%; 
            max-width:1200px;
            border-radius:16px; 
            border:1.5px solid #7dd3fc;
            box-shadow:0 20px 50px rgba(0,0,0,0.3);
            margin:10px auto; 
            max-height:none;
            height:auto;
            overflow:visible;
            display:block;
        }

        .modal-nuovo-inner{
            background:#f8fcff; 
            padding:18px;
            overflow:visible;
            overflow-x:hidden;
            display:block;
            -webkit-overflow-scrolling:touch;
            max-height:none;
            min-height:0;
        }

        @media (min-width: 768px) {
            .modal-nuovo-overlay.show { display:flex !important; align-items:flex-start !important; justify-content:center !important; }

            .modal-nuovo-content {
                display:flex !important;
                flex-direction:column !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overflow:hidden !important;
                margin:12px auto !important;
            }

            .modal-nuovo-inner {
                flex:1 1 auto !important;
                overflow-y:auto !important;
                overflow-x:hidden !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overscroll-behavior:contain !important;
            }

        }
        @media (max-height: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }

            .modal-nuovo-content { margin:8px auto !important; max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }

            .modal-nuovo-inner { max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow-y:auto !important; }

        }
        @media (max-height: 768px) {
            .modal-nuovo-overlay { padding:6px !important; }

            .modal-nuovo-content { margin:6px auto !important; border-radius:12px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }

            .modal-nuovo-inner { padding:14px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow-y:auto !important; }

        }
        @media (max-height: 600px) {
            .modal-nuovo-overlay { padding:4px !important; }

            .modal-nuovo-content { margin:4px auto !important; border-radius:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; }

            .modal-nuovo-inner { padding:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; overflow-y:auto !important; }

        }
        @media (max-height: 500px) {
            .modal-nuovo-content { width:100% !important; border-radius:0 !important; margin:0 auto !important; max-height:100vh !important; max-height:100dvh !important; }

            .modal-nuovo-inner { padding:8px !important; }

        }
        @media (max-width: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }

            .modal-nuovo-content { width:98% !important; max-width:100% !important; }

        #finestraModifica .modal-content { 
            max-height:calc(100vh - 20px) !important; 
            max-height:calc(100dvh - 20px) !important; 
            overflow:hidden !important; 
            display:flex !important; 
            flex-direction:column !important; 
            margin:10px auto !important;
        }

        #finestraModifica .modal-scrollable { 
            flex:1 1 auto !important; 
            overflow-y:auto !important; 
            overflow-x:hidden !important; 
            max-height:calc(100vh - 120px) !important; 
            max-height:calc(100dvh - 120px) !important; 
            -webkit-overflow-scrolling:touch !important;
            overscroll-behavior:contain !important;
        }

        @media (max-width: 1024px) {
            .modal-nuovo-overlay { 
                padding:8px !important; 
                align-items:flex-start !important; 
                overflow-y:auto !important;
                height:100vh !important;
                height:100dvh !important;
            }

            .modal-nuovo-overlay.show { 
                display:block !important; 
                overflow-y:auto !important; 
            }

            .modal-nuovo-content { 
                max-height:none !important; 
                height:auto !important; 
                overflow:visible !important; 
                display:block !important;
                margin:8px auto !important;
            }

            .modal-nuovo-inner { 
                max-height:none !important; 
                overflow:visible !important; 
                display:block !important;
            }

        }
        @media (min-width: 768px) and (max-width: 1024px) {
            .modal-nuovo-overlay.show { display:flex !important; }

            .modal-nuovo-content { 
                display:flex !important; 
                flex-direction:column !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important; 
                overflow:hidden !important;
            }

            .modal-nuovo-inner { 
                flex:1 1 auto !important; 
                overflow-y:auto !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important;
            }

            #finestraModifica .modal-content { max-height:calc(100vh - 16px) !important; }

            #finestraModifica .modal-scrollable { max-height:calc(100vh - 100px) !important; }

        }
        
        /* SENIOR: Mobile nuovo intervento pulsanti più piccoli - Annulla, Salva, Stampa, Invia Mail */
        @media (max-width: 767px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
                line-height: 1.2 !important;
            }

            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

            #modalNuovoIntervento .fg-finale {
                padding: 8px !important;
                gap: 6px !important;
            }

            #modalNuovoIntervento .fg-finale textarea {
                min-height: 60px !important;
                max-height: 100px !important;
            }

        }
        @media (max-width: 480px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

            #modalNuovoIntervento .fg-finale div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
 }

        /* SENIOR FIX TABLET 9" IN POI - SCROLLABILE GARANTITO - 2026 */
        @media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }

            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }

        }
        @media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }

            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

        }
        @media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }

            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }

        }
        /* Fix specifico iPad 9", 10", Air, Mini - 810px, 820px width */
        @media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }

            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }

            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }

        }

        .modal-nuovo-inner h2{ border-bottom:2px solid #bae6fd; padding-bottom:8px; margin:0 0 15px 0; }

        .container-superiore{ display:none; }

        .container-superiore.attivo{
            display:block !important; position:static !important;
            width:100% !important; height:auto !important;
            background:transparent !important; padding:0 !important;
            overflow:visible !important; z-index:auto !important;
        }


        .form-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }

        .form-group { display: flex; flex-direction: column; }

        .btn-scanner { display: inline-block; background-color: #6f42c1; font-size: 10px; padding: 4px 8px; margin-top: 4px; border-radius: 3px; border: none; color: white; cursor: pointer; font-weight: bold; width:auto; }

        .btn-scanner:hover { background-color: #59339d; }

        .btn-scadenze { background: #ffc107; color: #000; padding: 3px 8px; font-size: 10px; cursor: pointer; border: none; border-radius: 3px; margin-top: 3px; font-weight: 700; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; text-transform:uppercase; }

        .scan-status { font-size: 11px; color: #28a745; display: none; font-weight: bold; margin-top: 5px; }

            .btn-nuovo-mobile { display: none; }

            .close-nuovo { display: block; }


            #modalNuovoIntervento .form-grid {
                grid-template-columns: repeat(12, 1fr);
                gap:12px;
                align-items:end;
            }

            /* RIGA 1: Data e Cliente allineati */
            #modalNuovoIntervento .fg-data { grid-column: 1 / 4; }

            #modalNuovoIntervento .fg-cliente { grid-column: 4 / 13; display:flex; flex-direction:column; justify-content:flex-end; }

            #modalNuovoIntervento .fg-cliente label { margin-bottom:4px; }

            #modalNuovoIntervento .fg-data input, #modalNuovoIntervento .fg-cliente input { height:42px; }


            /* RIGA 2: Accettatore a sinistra Tecnico */
            #modalNuovoIntervento .fg-accettatore { grid-column: 1 / 5; }

            #modalNuovoIntervento .fg-tecnico { grid-column: 5 / 9; }

            #modalNuovoIntervento .fg-servizio { grid-column: 9 / 13; }


            /* RIGA 3: Modalita + Stato + Ore + Costo + Fattura */
            #modalNuovoIntervento .fg-dettagli {
                grid-column: 1 / 13;
                background:#ffffff;
                border:1.5px solid #e2e8f0;
                border-radius:10px;
                padding:12px;
                display:flex;
                flex-direction:row;
                gap:12px;
                align-items:flex-end;
                flex-wrap:nowrap;
            }

            #modalNuovoIntervento .fg-dettagli .det-col { flex:1; display:flex; flex-direction:column; gap:4px; min-width:0; }

            #modalNuovoIntervento .fg-dettagli .det-col-ore { flex:0 0 110px; }

            #modalNuovoIntervento .fg-dettagli .det-col-costo { flex:0 0 110px; }

            #modalNuovoIntervento .fg-dettagli .det-col-fattura { flex:0 0 90px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px; height:42px; }


            #modalNuovoIntervento .fg-finale { grid-column: 1 / 13; }

            .modal-content { max-height: 95vh; padding: 20px; }

            .modal-scrollable { max-height: 80vh; }


        /* Scrollbar custom per modale */
        .modal-nuovo-inner::-webkit-scrollbar{ width:6px; }

        .modal-nuovo-inner::-webkit-scrollbar-thumb{ background:#7dd3fc; border-radius:10px; }

        .modal-nuovo-inner::-webkit-scrollbar-track{ background:#f1f5f9; }


                @media (max-width: 767px){
            .btn-nuovo-mobile{ display:none !important; }

            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }

            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }

            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }

            #modalAsset .modal-content, #modalScadenze .modal-content { 
                width:96% !important; 
                max-width:100% !important; 
                border-radius:12px !important;
                max-height:90dvh !important;
                margin:10px auto !important;
                display:flex !important;
                flex-direction:column !important;
                overflow:hidden !important;
            }

            #modalAsset .modal-scrollable, #modalScadenze .modal-scrollable{
                flex:1 1 auto !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                max-height:60dvh !important;
            }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }

            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }

            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }

            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }

            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }

            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }

            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }

            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }

            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }

        }
        @media (max-width: 480px){
            .modal-nuovo-overlay{ padding:4px !important; }

            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }

            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }

            #modalNuovoIntervento .form-grid { gap:8px !important; }

        }
            /* FIX MOBILE SCROLL - solo mobile, non tocca desktop */
        @media (max-width: 767px){
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }

            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }

        }
    
        
        /* SENIOR FIX MOBILE - PORTRAIT + LANDSCAPE - GESTIONE COMPLETA */
        @media screen and (max-width: 767px) {
            /* Portrait mobile */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 6px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.75) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 10px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                overflow-x: hidden !important;
                flex: none !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }

            /* Pulsanti nuovo intervento mobile portrait - più piccoli */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
            }

            #modalNuovoIntervento .fg-finale div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

        }
        @media screen and (max-width: 926px) and (orientation: landscape) {
            /* Landscape mobile - iPhone, Android landscape */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 4px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.8) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                border-radius: 10px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 8px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
            }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }

            #modalNuovoIntervento .fg-data,
            #modalNuovoIntervento .fg-cliente {
                grid-column: span 1 !important;
            }

            #modalNuovoIntervento .fg-accettatore,
            #modalNuovoIntervento .fg-tecnico,
            #modalNuovoIntervento .fg-servizio {
                grid-column: span 1 !important;
            }

            #modalNuovoIntervento .fg-dettagli,
            #modalNuovoIntervento .fg-finale,
            #modalNuovoIntervento .fg-asset {
                grid-column: 1 / -1 !important;
            }

            /* Pulsanti landscape - ridotti come richiesto senior */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 26px !important;
                height: 26px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
                border-radius: 5px !important;
                line-height: 1.1 !important;
            }

            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 24px !important;
                height: 24px !important;
                font-size: 9px !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
            }

            #modalNuovoIntervento .fg-finale {
                padding: 4px !important;
                gap: 4px !important;
            }

            #finestraModifica .modal-content {
                max-height: 96vh !important;
                max-height: 96dvh !important;
                margin: 2px auto !important;
                padding: 10px !important;
            }

            #finestraModifica .modal-scrollable {
                max-height: calc(96vh - 80px) !important;
                max-height: calc(96dvh - 80px) !important;
                overflow-y: auto !important;
            }

        }
        @media screen and (max-height: 500px) and (orientation: landscape) {
            /* Extra small height landscape - massima compattezza */
            .modal-nuovo-overlay { padding: 2px !important; }

            .modal-nuovo-content { margin: 2px auto !important; border-radius: 8px !important; }

            .modal-nuovo-inner { padding: 6px !important; }

            #modalNuovoIntervento .fg-finale textarea {
                min-height: 50px !important;
                max-height: 80px !important;
            }

        }
        /* SENIOR FIX TABLET 9" IN POI - SCROLLABILE GARANTITO - 2026 */
        @media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }

            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }

        }
        @media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }

            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

        }
        @media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }

            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }

        }
        @media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }

            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }

            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }

        }


        /* SENIOR FIX LANDSCAPE - MODALE NUOVA IMMISSIONE SCROLLABILE - FIX DEFINITIVO */
        @media screen and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                overflow-x: hidden !important;
                -webkit-overflow-scrolling: touch !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
            }

        }
        @media screen and (max-width: 926px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 4px !important;
                overflow-y: scroll !important;
                -webkit-overflow-scrolling: touch !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: scroll !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                overflow: visible !important;
                display: block !important;
                border-radius: 10px !important;
            }

            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                padding: 8px !important;
                -webkit-overflow-scrolling: touch !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo,
            .container-superiore,
            .container-superiore.attivo {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }

        }
        @media screen and (max-height: 500px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 2px !important;
                overflow-y: scroll !important;
            }

            .modal-nuovo-overlay.show {
                overflow-y: scroll !important;
            }

            .modal-nuovo-content {
                margin: 2px auto !important;
                border-radius: 8px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }

            .modal-nuovo-inner {
                padding: 6px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
            }

        }
        /* Landscape tablet 9" - 13" - scrollabile */
        @media screen and (min-width: 768px) and (max-width: 1366px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                padding: 6px !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                margin: 6px auto !important;
                width: 96% !important;
            }

            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }

        }


        /* SENIOR: Toast system - sostituisce alert */
        

        

        

        

        

        

        

        
        
        @media (max-width: 767px) {
            

            
@media (min-width: 768px) {
            .modal-nuovo-overlay.show { display:flex !important; align-items:flex-start !important; justify-content:center !important; }
            .modal-nuovo-content {
                display:flex !important;
                flex-direction:column !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overflow:hidden !important;
                margin:12px auto !important;
            }
            .modal-nuovo-inner {
                flex:1 1 auto !important;
                overflow-y:auto !important;
                overflow-x:hidden !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overscroll-behavior:contain !important;
            }
        }
@media (max-height: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { margin:8px auto !important; max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow-y:auto !important; }
        }
@media (max-height: 768px) {
            .modal-nuovo-overlay { padding:6px !important; }
            .modal-nuovo-content { margin:6px auto !important; border-radius:12px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { padding:14px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow-y:auto !important; }
        }
@media (max-height: 600px) {
            .modal-nuovo-overlay { padding:4px !important; }
            .modal-nuovo-content { margin:4px auto !important; border-radius:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; }
            .modal-nuovo-inner { padding:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; overflow-y:auto !important; }
        }
@media (max-height: 500px) {
            .modal-nuovo-content { width:100% !important; border-radius:0 !important; margin:0 auto !important; max-height:100vh !important; max-height:100dvh !important; }
            .modal-nuovo-inner { padding:8px !important; }
        }
@media (max-width: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { width:98% !important; max-width:100% !important; }
        }
@media (max-width: 1024px) {
            .modal-nuovo-overlay { 
                padding:8px !important; 
                align-items:flex-start !important; 
                overflow-y:auto !important;
                height:100vh !important;
                height:100dvh !important;
            }
            .modal-nuovo-overlay.show { 
                display:block !important; 
                overflow-y:auto !important; 
            }
            .modal-nuovo-content { 
                max-height:none !important; 
                height:auto !important; 
                overflow:visible !important; 
                display:block !important;
                margin:8px auto !important;
            }
            .modal-nuovo-inner { 
                max-height:none !important; 
                overflow:visible !important; 
                display:block !important;
            }
        }
@media (min-width: 768px) and (max-width: 1024px) {
            .modal-nuovo-overlay.show { display:flex !important; }
            .modal-nuovo-content { 
                display:flex !important; 
                flex-direction:column !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important; 
                overflow:hidden !important;
            }
            .modal-nuovo-inner { 
                flex:1 1 auto !important; 
                overflow-y:auto !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important;
            }
            #finestraModifica .modal-content { max-height:calc(100vh - 16px) !important; }
            #finestraModifica .modal-scrollable { max-height:calc(100vh - 100px) !important; }
        }
@media (max-width: 767px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
                line-height: 1.2 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 8px !important;
                gap: 6px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 60px !important;
                max-height: 100px !important;
            }
        }
@media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }
@media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }
@media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }
@media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }
@media (max-width: 767px){
            .btn-nuovo-mobile{ display:none !important; }
            .header-azioni{ flex-wrap:nowrap !important; padding:8px 10px !important; gap:8px !important; justify-content:space-between !important; overflow:hidden !important; box-sizing:border-box !important; }
            .header-azioni h2{ font-size:14px !important; flex:0 1 auto !important; margin-right:auto !important; }
            .header-azioni-btns{ flex-wrap:nowrap !important; gap:6px !important; flex:0 0 auto !important; margin-left:auto !important; justify-content:flex-end !important; max-width:100% !important; box-sizing:border-box !important; }
            .btn-header-nuovo, .btn-header-manuale{ font-size:11px !important; padding:6px 8px !important; min-width:60px !important; max-width:90px !important; }
            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }
            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }
            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }
            #modalAsset .modal-content, #modalScadenze .modal-content { 
                width:96% !important; 
                max-width:100% !important; 
                border-radius:12px !important;
                max-height:90dvh !important;
                margin:10px auto !important;
                display:flex !important;
                flex-direction:column !important;
                overflow:hidden !important;
            }
            #modalAsset .modal-scrollable, #modalScadenze .modal-scrollable{
                flex:1 1 auto !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                max-height:60dvh !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }
            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }
            #modalNuovoIntervento input, 
            #modalNuovoIntervento select, 
            #modalNuovoIntervento textarea{
                font-size:16px !important;
                min-height:44px !important;
            }
            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }
            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }
            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }
            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }
            #modalAsset .btn-inserisci-blu{ display:inline-flex !important; }
        }
@media (max-width: 480px){
            .modal-nuovo-overlay{ padding:4px !important; }
            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }
            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }
            #modalNuovoIntervento .form-grid { gap:8px !important; }
        }
@media (max-width: 767px){
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }
            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }
        }
@media screen and (max-width: 767px) {
            /* Portrait mobile */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 6px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.75) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 10px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                overflow-x: hidden !important;
                flex: none !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }
            /* Pulsanti nuovo intervento mobile portrait - più piccoli */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
            }
            #modalNuovoIntervento .fg-finale div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            /* Pulsanti modifica mobile portrait - più piccoli */
            #finestraModifica .modal-actions button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 5px 8px !important;
                border-radius: 5px !important;
            }
            #finestraModifica .modal-actions div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 4px 6px !important;
            }
        }
@media screen and (max-width: 926px) and (orientation: landscape) {
            /* Landscape mobile - iPhone, Android landscape */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 4px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.8) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                border-radius: 10px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 8px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }
            #modalNuovoIntervento .fg-data,
            #modalNuovoIntervento .fg-cliente {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-accettatore,
            #modalNuovoIntervento .fg-tecnico,
            #modalNuovoIntervento .fg-servizio {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-dettagli,
            #modalNuovoIntervento .fg-finale,
            #modalNuovoIntervento .fg-asset {
                grid-column: 1 / -1 !important;
            }
            /* Pulsanti landscape - ridotti come richiesto senior */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 26px !important;
                height: 26px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
                border-radius: 5px !important;
                line-height: 1.1 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 24px !important;
                height: 24px !important;
                font-size: 9px !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 4px !important;
                gap: 4px !important;
            }
            #finestraModifica .modal-content {
                max-height: 96vh !important;
                max-height: 96dvh !important;
                margin: 2px auto !important;
                padding: 10px !important;
            }
            #finestraModifica .modal-scrollable {
                max-height: calc(96vh - 80px) !important;
                max-height: calc(96dvh - 80px) !important;
                overflow-y: auto !important;
            }
            #finestraModifica .modal-actions button {
                min-height: 28px !important;
                height: 28px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }
@media screen and (max-height: 500px) and (orientation: landscape) {
            /* Extra small height landscape - massima compattezza */
            .modal-nuovo-overlay { padding: 2px !important; }
            .modal-nuovo-content { margin: 2px auto !important; border-radius: 8px !important; }
            .modal-nuovo-inner { padding: 6px !important; }
            #modalNuovoIntervento input,
            #modalNuovoIntervento select,
            #modalNuovoIntervento textarea {
                min-height: 36px !important;
                font-size: 14px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 50px !important;
                max-height: 80px !important;
            }
        }
@media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }
@media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }
@media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }
@media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }
@media screen and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                overflow-x: hidden !important;
                -webkit-overflow-scrolling: touch !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
            }
        }
@media screen and (max-width: 926px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 4px !important;
                overflow-y: scroll !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                overflow: visible !important;
                display: block !important;
                border-radius: 10px !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                padding: 8px !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo,
            .container-superiore,
            .container-superiore.attivo {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }
@media screen and (max-height: 500px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 2px !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-overlay.show {
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                margin: 2px auto !important;
                border-radius: 8px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
            .modal-nuovo-inner {
                padding: 6px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
            }
        }
@media screen and (min-width: 768px) and (max-width: 1366px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                padding: 6px !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                margin: 6px auto !important;
                width: 96% !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }
    </style>

<style>
/* === MODALE DASHBOARD IDENTICA - SOLO MODALE - SENIOR === */


                /* SENIOR FIX MODALE - SCROLLABILE GARANTITO SU MONITOR PICCOLI - FINAL V3 */
        .modal-nuovo-overlay{
            position:fixed; inset:0; z-index:10002;
            background:rgba(15,23,42,0.65); backdrop-filter:blur(6px);
            display:none; 
            overflow-y:auto !important; 
            overflow-x:hidden;
            padding:12px;
            align-items:flex-start; 
            justify-content:center;
            box-sizing:border-box;
            height:100vh;
            height:100dvh;
            -webkit-overflow-scrolling:touch;
        }

        .modal-nuovo-overlay.show{ 
            display:block !important; 
            overflow-y:auto !important;
        }

        .modal-nuovo-content{
            background:#eaf6ff; 
            width:98%; 
            max-width:1200px;
            border-radius:16px; 
            border:1.5px solid #7dd3fc;
            box-shadow:0 20px 50px rgba(0,0,0,0.3);
            margin:10px auto; 
            max-height:none;
            height:auto;
            overflow:visible;
            display:block;
        }

        .modal-nuovo-inner{
            background:#f8fcff; 
            padding:18px;
            overflow:visible;
            overflow-x:hidden;
            display:block;
            -webkit-overflow-scrolling:touch;
            max-height:none;
            min-height:0;
        }

            .modal-nuovo-overlay.show { display:flex !important; align-items:flex-start !important; justify-content:center !important; }

            .modal-nuovo-content {
                display:flex !important;
                flex-direction:column !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overflow:hidden !important;
                margin:12px auto !important;
            }

            .modal-nuovo-inner {
                flex:1 1 auto !important;
                overflow-y:auto !important;
                overflow-x:hidden !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overscroll-behavior:contain !important;
            }

            .modal-nuovo-overlay { padding:8px !important; }

            .modal-nuovo-content { margin:8px auto !important; max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }

            .modal-nuovo-inner { max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow-y:auto !important; }

            .modal-nuovo-overlay { padding:6px !important; }

            .modal-nuovo-content { margin:6px auto !important; border-radius:12px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }

            .modal-nuovo-inner { padding:14px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow-y:auto !important; }

            .modal-nuovo-overlay { padding:4px !important; }

            .modal-nuovo-content { margin:4px auto !important; border-radius:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; }

            .modal-nuovo-inner { padding:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; overflow-y:auto !important; }

            .modal-nuovo-content { width:100% !important; border-radius:0 !important; margin:0 auto !important; max-height:100vh !important; max-height:100dvh !important; }

            .modal-nuovo-inner { padding:8px !important; }

            .modal-nuovo-overlay { padding:8px !important; }

            .modal-nuovo-content { width:98% !important; max-width:100% !important; }

            .modal-nuovo-overlay { 
                padding:8px !important; 
                align-items:flex-start !important; 
                overflow-y:auto !important;
                height:100vh !important;
                height:100dvh !important;
            }

            .modal-nuovo-overlay.show { 
                display:block !important; 
                overflow-y:auto !important; 
            }

            .modal-nuovo-content { 
                max-height:none !important; 
                height:auto !important; 
                overflow:visible !important; 
                display:block !important;
                margin:8px auto !important;
            }

            .modal-nuovo-inner { 
                max-height:none !important; 
                overflow:visible !important; 
                display:block !important;
            }

            .modal-nuovo-overlay.show { display:flex !important; }

            .modal-nuovo-content { 
                display:flex !important; 
                flex-direction:column !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important; 
                overflow:hidden !important;
            }

            .modal-nuovo-inner { 
                flex:1 1 auto !important; 
                overflow-y:auto !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important;
            }

            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
                line-height: 1.2 !important;
            }

            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

            #modalNuovoIntervento .fg-finale {
                padding: 8px !important;
                gap: 6px !important;
            }

            #modalNuovoIntervento .fg-finale textarea {
                min-height: 60px !important;
                max-height: 100px !important;
            }

            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

            #modalNuovoIntervento .fg-finale div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }

            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }

            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }

            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }

            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-overlay.show { display: flex !important; }

            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }

            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }


        .modal-nuovo-inner h2{ border-bottom:2px solid #bae6fd; padding-bottom:8px; margin:0 0 15px 0; }

        .container-superiore{ display:none; }

        .container-superiore.attivo{
            display:block !important; position:static !important;
            width:100% !important; height:auto !important;
            background:transparent !important; padding:0 !important;
            overflow:visible !important; z-index:auto !important;
        }


        .form-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }

        .btn-scanner { display: inline-block; background-color: #6f42c1; font-size: 10px; padding: 4px 8px; margin-top: 4px; border-radius: 3px; border: none; color: white; cursor: pointer; font-weight: bold; width:auto; }

        .btn-scanner:hover { background-color: #59339d; }

        .btn-scadenze { background: #ffc107; color: #000; padding: 3px 8px; font-size: 10px; cursor: pointer; border: none; border-radius: 3px; margin-top: 3px; font-weight: 700; line-height:1; height:20px; min-width:auto; letter-spacing:0.2px; display:inline-flex; align-items:center; justify-content:center; gap:3px; text-transform:uppercase; }

        .scan-status { font-size: 11px; color: #28a745; display: none; font-weight: bold; margin-top: 5px; }


            #modalNuovoIntervento .form-grid {
                grid-template-columns: repeat(12, 1fr);
                gap:12px;
                align-items:end;
            }

            /* RIGA 1: Data e Cliente allineati */
            #modalNuovoIntervento .fg-data { grid-column: 1 / 4; }

            #modalNuovoIntervento .fg-cliente { grid-column: 4 / 13; display:flex; flex-direction:column; justify-content:flex-end; }

            #modalNuovoIntervento .fg-cliente label { margin-bottom:4px; }

            #modalNuovoIntervento .fg-data input, #modalNuovoIntervento .fg-cliente input { height:42px; }


            /* RIGA 2: Accettatore a sinistra Tecnico */
            #modalNuovoIntervento .fg-accettatore { grid-column: 1 / 5; }

            #modalNuovoIntervento .fg-tecnico { grid-column: 5 / 9; }

            #modalNuovoIntervento .fg-servizio { grid-column: 9 / 13; }


            /* RIGA 3: Modalita + Stato + Ore + Costo + Fattura */
            #modalNuovoIntervento .fg-dettagli {
                grid-column: 1 / 13;
                background:#ffffff;
                border:1.5px solid #e2e8f0;
                border-radius:10px;
                padding:12px;
                display:flex;
                flex-direction:row;
                gap:12px;
                align-items:flex-end;
                flex-wrap:nowrap;
            }

            #modalNuovoIntervento .fg-dettagli .det-col { flex:1; display:flex; flex-direction:column; gap:4px; min-width:0; }

            #modalNuovoIntervento .fg-dettagli .det-col-ore { flex:0 0 110px; }

            #modalNuovoIntervento .fg-dettagli .det-col-costo { flex:0 0 110px; }

            #modalNuovoIntervento .fg-dettagli .det-col-fattura { flex:0 0 90px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px; height:42px; }


            #modalNuovoIntervento .fg-finale { grid-column: 1 / 13; }


        /* Scrollbar custom per modale */
        .modal-nuovo-inner::-webkit-scrollbar{ width:6px; }

        .modal-nuovo-inner::-webkit-scrollbar-thumb{ background:#7dd3fc; border-radius:10px; }

        .modal-nuovo-inner::-webkit-scrollbar-track{ background:#f1f5f9; }

            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }

            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }

            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }

            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }

            #modalNuovoIntervento input, 
            #modalNuovoIntervento select, 
            #modalNuovoIntervento textarea{
                font-size:16px !important;
                min-height:44px !important;
            }

            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }

            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }

            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }

            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }

            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }

            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }

            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }

            .modal-nuovo-overlay{ padding:4px !important; }

            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }

            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }

            #modalNuovoIntervento .form-grid { gap:8px !important; }

            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }

            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }

            /* Portrait mobile */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 6px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.75) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 10px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                overflow-x: hidden !important;
                flex: none !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }

            /* Pulsanti nuovo intervento mobile portrait - più piccoli */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
            }

            #modalNuovoIntervento .fg-finale div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }

            /* Landscape mobile - iPhone, Android landscape */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 4px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.8) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                border-radius: 10px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }

            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 8px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
            }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }

            #modalNuovoIntervento .fg-data,
            #modalNuovoIntervento .fg-cliente {
                grid-column: span 1 !important;
            }

            #modalNuovoIntervento .fg-accettatore,
            #modalNuovoIntervento .fg-tecnico,
            #modalNuovoIntervento .fg-servizio {
                grid-column: span 1 !important;
            }

            #modalNuovoIntervento .fg-dettagli,
            #modalNuovoIntervento .fg-finale,
            #modalNuovoIntervento .fg-asset {
                grid-column: 1 / -1 !important;
            }

            /* Pulsanti landscape - ridotti come richiesto senior */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 26px !important;
                height: 26px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
                border-radius: 5px !important;
                line-height: 1.1 !important;
            }

            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 24px !important;
                height: 24px !important;
                font-size: 9px !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
            }

            #modalNuovoIntervento .fg-finale {
                padding: 4px !important;
                gap: 4px !important;
            }

            /* Extra small height landscape - massima compattezza */
            .modal-nuovo-overlay { padding: 2px !important; }

            .modal-nuovo-content { margin: 2px auto !important; border-radius: 8px !important; }

            .modal-nuovo-inner { padding: 6px !important; }

            #modalNuovoIntervento input,
            #modalNuovoIntervento select,
            #modalNuovoIntervento textarea {
                min-height: 36px !important;
                font-size: 14px !important;
            }

            #modalNuovoIntervento .fg-finale textarea {
                min-height: 50px !important;
                max-height: 80px !important;
            }

            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }

            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }

            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }

            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }

            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }

            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-overlay.show { display: flex !important; }

            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }

            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }

            .modal-nuovo-overlay {
                overflow-y: auto !important;
                overflow-x: hidden !important;
                -webkit-overflow-scrolling: touch !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
            }

            .modal-nuovo-overlay {
                padding: 4px !important;
                overflow-y: scroll !important;
                -webkit-overflow-scrolling: touch !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: scroll !important;
            }

            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                overflow: visible !important;
                display: block !important;
                border-radius: 10px !important;
            }

            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                padding: 8px !important;
                -webkit-overflow-scrolling: touch !important;
            }

            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo,
            .container-superiore,
            .container-superiore.attivo {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }

            .modal-nuovo-overlay {
                padding: 2px !important;
                overflow-y: scroll !important;
            }

            .modal-nuovo-overlay.show {
                overflow-y: scroll !important;
            }

            .modal-nuovo-content {
                margin: 2px auto !important;
                border-radius: 8px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }

            .modal-nuovo-inner {
                padding: 6px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
            }

            .modal-nuovo-overlay {
                overflow-y: auto !important;
                padding: 6px !important;
            }

            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
            }

            .modal-nuovo-content {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                margin: 6px auto !important;
                width: 96% !important;
            }

            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
@media (min-width: 768px) {
            .modal-nuovo-overlay.show { display:flex !important; align-items:flex-start !important; justify-content:center !important; }
            .modal-nuovo-content {
                display:flex !important;
                flex-direction:column !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overflow:hidden !important;
                margin:12px auto !important;
            }
            .modal-nuovo-inner {
                flex:1 1 auto !important;
                overflow-y:auto !important;
                overflow-x:hidden !important;
                max-height:calc(100vh - 24px) !important;
                max-height:calc(100dvh - 24px) !important;
                overscroll-behavior:contain !important;
            }
        }

@media (max-height: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { margin:8px auto !important; max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { max-height:calc(100vh - 16px) !important; max-height:calc(100dvh - 16px) !important; overflow-y:auto !important; }
        }

@media (max-height: 768px) {
            .modal-nuovo-overlay { padding:6px !important; }
            .modal-nuovo-content { margin:6px auto !important; border-radius:12px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow:hidden !important; display:flex !important; flex-direction:column !important; }
            .modal-nuovo-inner { padding:14px !important; max-height:calc(100vh - 12px) !important; max-height:calc(100dvh - 12px) !important; overflow-y:auto !important; }
        }

@media (max-height: 600px) {
            .modal-nuovo-overlay { padding:4px !important; }
            .modal-nuovo-content { margin:4px auto !important; border-radius:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; }
            .modal-nuovo-inner { padding:10px !important; max-height:calc(100vh - 8px) !important; max-height:calc(100dvh - 8px) !important; overflow-y:auto !important; }
        }

@media (max-height: 500px) {
            .modal-nuovo-content { width:100% !important; border-radius:0 !important; margin:0 auto !important; max-height:100vh !important; max-height:100dvh !important; }
            .modal-nuovo-inner { padding:8px !important; }
        }

@media (max-width: 900px) {
            .modal-nuovo-overlay { padding:8px !important; }
            .modal-nuovo-content { width:98% !important; max-width:100% !important; }
        }

@media (max-width: 1024px) {
            .modal-nuovo-overlay { 
                padding:8px !important; 
                align-items:flex-start !important; 
                overflow-y:auto !important;
                height:100vh !important;
                height:100dvh !important;
            }
            .modal-nuovo-overlay.show { 
                display:block !important; 
                overflow-y:auto !important; 
            }
            .modal-nuovo-content { 
                max-height:none !important; 
                height:auto !important; 
                overflow:visible !important; 
                display:block !important;
                margin:8px auto !important;
            }
            .modal-nuovo-inner { 
                max-height:none !important; 
                overflow:visible !important; 
                display:block !important;
            }
        }

@media (min-width: 768px) and (max-width: 1024px) {
            .modal-nuovo-overlay.show { display:flex !important; }
            .modal-nuovo-content { 
                display:flex !important; 
                flex-direction:column !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important; 
                overflow:hidden !important;
            }
            .modal-nuovo-inner { 
                flex:1 1 auto !important; 
                overflow-y:auto !important; 
                max-height:calc(100vh - 16px) !important; 
                max-height:calc(100dvh - 16px) !important;
            }
            #finestraModifica .modal-content { max-height:calc(100vh - 16px) !important; }
            #finestraModifica .modal-scrollable { max-height:calc(100vh - 100px) !important; }
        }

@media (max-width: 767px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
                line-height: 1.2 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 8px !important;
                gap: 6px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 60px !important;
                max-height: 100px !important;
            }
        }

@media (max-width: 480px) {
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            #modalNuovoIntervento .fg-finale div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }

@media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }

@media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }

@media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }

@media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }

@media (min-width: 768px) {
            body { padding: 15px; }
            .btn-nuovo-mobile { display: none; }
            .close-nuovo { display: block; }
            .mobile-sec-title { display:none !important; }

            #modalNuovoIntervento .form-grid {
                grid-template-columns: repeat(12, 1fr);
                gap:12px;
                align-items:end;
            }
            /* RIGA 1: Data e Cliente allineati */
            #modalNuovoIntervento .fg-data { grid-column: 1 / 4; }
            #modalNuovoIntervento .fg-cliente { grid-column: 4 / 13; display:flex; flex-direction:column; justify-content:flex-end; }
            #modalNuovoIntervento .fg-cliente label { margin-bottom:4px; }
            #modalNuovoIntervento .fg-data input, #modalNuovoIntervento .fg-cliente input { height:42px; }

            /* RIGA 2: Accettatore a sinistra Tecnico */
            #modalNuovoIntervento .fg-accettatore { grid-column: 1 / 5; }
            #modalNuovoIntervento .fg-tecnico { grid-column: 5 / 9; }
            #modalNuovoIntervento .fg-servizio { grid-column: 9 / 13; }

            /* RIGA 3: Modalita + Stato + Ore + Costo + Fattura */
            #modalNuovoIntervento .fg-dettagli {
                grid-column: 1 / 13;
                background:#ffffff;
                border:1.5px solid #e2e8f0;
                border-radius:10px;
                padding:12px;
                display:flex;
                flex-direction:row;
                gap:12px;
                align-items:flex-end;
                flex-wrap:nowrap;
            }
            #modalNuovoIntervento .fg-dettagli .det-col { flex:1; display:flex; flex-direction:column; gap:4px; min-width:0; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-costo { flex:0 0 110px; }
            #modalNuovoIntervento .fg-dettagli .det-col-fattura { flex:0 0 90px; display:flex; align-items:center; justify-content:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; padding:8px; height:42px; }

            #modalNuovoIntervento .fg-finale { grid-column: 1 / 13; }

            .btn-chiudi-mobile { display: none; }
            .btn-chiudi-desktop { display: block; }
            .modal-content { max-height: 95vh; padding: 20px; }
            .modal-scrollable { max-height: 80vh; }
        }

@media (max-width: 767px){
            .btn-nuovo-mobile{ display:none !important; }
            .header-azioni{ flex-wrap:nowrap !important; padding:8px 10px !important; gap:8px !important; justify-content:space-between !important; overflow:hidden !important; box-sizing:border-box !important; }
            .header-azioni h2{ font-size:14px !important; flex:0 1 auto !important; margin-right:auto !important; }
            .header-azioni-btns{ flex-wrap:nowrap !important; gap:6px !important; flex:0 0 auto !important; margin-left:auto !important; justify-content:flex-end !important; max-width:100% !important; box-sizing:border-box !important; }
            .btn-header-nuovo, .btn-header-manuale{ font-size:11px !important; padding:6px 8px !important; min-width:60px !important; max-width:90px !important; }
            .modal-nuovo-overlay{ 
                padding:8px !important; 
                align-items:flex-start !important; 
                justify-content:flex-start !important;
                background:rgba(15,23,42,0.75) !important;
                backdrop-filter:blur(8px) !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                height:100dvh !important;
                max-height:100dvh !important;
            }
            .modal-nuovo-overlay.show{
                display:flex !important;
                overflow-y:auto !important;
            }
            .modal-nuovo-content{ 
                width:100% !important; 
                margin:0 auto !important; 
                border-radius:12px !important; 
                max-height:none !important; 
                height:auto !important; 
                min-height:auto !important;
                max-width:100% !important;
                background:#ffffff !important;
                border:none !important;
                box-shadow:0 10px 30px rgba(0,0,0,0.3) !important;
                display:block !important;
                overflow:visible !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                background:#f8fafc !important;
                padding:12px !important;
                overflow:visible !important;
                overflow-y:visible !important;
                overflow-x:hidden !important;
                flex:none !important;
                display:block !important;
                max-height:none !important;
                height:auto !important;
                -webkit-overflow-scrolling:touch !important;
            }
            #modalAsset .modal-content, #modalScadenze .modal-content { 
                width:96% !important; 
                max-width:100% !important; 
                border-radius:12px !important;
                max-height:90dvh !important;
                margin:10px auto !important;
                display:flex !important;
                flex-direction:column !important;
                overflow:hidden !important;
            }
            #modalAsset .modal-scrollable, #modalScadenze .modal-scrollable{
                flex:1 1 auto !important;
                overflow-y:auto !important;
                -webkit-overflow-scrolling:touch !important;
                max-height:60dvh !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr !important;
                gap:10px !important;
                align-items:stretch !important;
                padding-bottom:20px !important;
            }
            #modalNuovoIntervento .fg-data, 
            #modalNuovoIntervento .fg-cliente, 
            #modalNuovoIntervento .fg-accettatore, 
            #modalNuovoIntervento .fg-tecnico, 
            #modalNuovoIntervento .fg-servizio, 
            #modalNuovoIntervento .fg-dettagli, 
            #modalNuovoIntervento .fg-finale { 
                grid-column: 1 / -1 !important; 
            }
            #modalNuovoIntervento input, 
            #modalNuovoIntervento select, 
            #modalNuovoIntervento textarea{
                font-size:16px !important;
                min-height:44px !important;
            }
            #modalNuovoIntervento .fg-data input, 
            #modalNuovoIntervento .fg-cliente input{ height:44px !important; }
            #modalNuovoIntervento .fg-dettagli { 
                flex-direction:row !important; 
                flex-wrap:wrap !important;
                gap:8px !important;
                background:#ffffff !important;
                border:1px solid #e2e8f0 !important;
                border-radius:8px !important;
                padding:10px !important;
                align-items:flex-end !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col{ flex:1 1 100% !important; min-width:100% !important; }
            #modalNuovoIntervento .fg-dettagli .det-col-ore, 
            #modalNuovoIntervento .fg-dettagli .det-col-costo, 
            #modalNuovoIntervento .fg-dettagli .det-col-fattura{ 
                flex:1 1 31% !important; 
                min-width:0 !important;
                max-width:32% !important;
            }
            #modalNuovoIntervento .fg-dettagli .det-col-ore input,
            #modalNuovoIntervento .fg-dettagli .det-col-costo input{
                width:100% !important;
            }
            #modalNuovoIntervento .fg-finale{
                padding:10px !important;
                gap:8px !important;
                position:relative !important;
                background:#ffffff !important;
                border:1.5px solid #007bff !important;
                border-radius:10px !important;
            }
            #modalNuovoIntervento .fg-finale textarea{
                min-height:80px !important;
                max-height:150px !important;
            }
            #modalAsset .btn-inserisci-blu{ display:inline-flex !important; }
        }

@media (max-width: 480px){
            .modal-nuovo-overlay{ padding:4px !important; }
            .modal-nuovo-content{ width:100% !important; margin:0 auto !important; border-radius:10px !important; max-height:98dvh !important; }
            .modal-nuovo-inner{ padding:10px !important; max-height:calc(98dvh - 10px) !important; }
            #modalNuovoIntervento .form-grid { gap:8px !important; }
        }

@media (max-width: 767px){
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show{
                overflow-y:auto !important;
                height:100dvh !important;
                max-height:100dvh !important;
                align-items:flex-start !important;
                justify-content:flex-start !important;
            }
            .modal-nuovo-content{
                max-height:none !important;
                height:auto !important;
                overflow:visible !important;
                display:block !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo{
                max-height:none !important;
                overflow:visible !important;
                display:block !important;
            }
        }

@media screen and (max-width: 767px) {
            /* Portrait mobile */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 6px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.75) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 4px auto !important;
                border-radius: 12px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 10px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                overflow-x: hidden !important;
                flex: none !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
                -webkit-overflow-scrolling: touch !important;
            }
            /* Pulsanti nuovo intervento mobile portrait - più piccoli */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button {
                min-height: 36px !important;
                height: 36px !important;
                font-size: 12px !important;
                padding: 6px 10px !important;
                border-radius: 6px !important;
            }
            #modalNuovoIntervento .fg-finale div button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 4px 8px !important;
            }
            /* Pulsanti modifica mobile portrait - più piccoli */
            #finestraModifica .modal-actions button {
                min-height: 32px !important;
                height: 32px !important;
                font-size: 11px !important;
                padding: 5px 8px !important;
                border-radius: 5px !important;
            }
            #finestraModifica .modal-actions div button {
                min-height: 30px !important;
                height: 30px !important;
                font-size: 10px !important;
                padding: 4px 6px !important;
            }
        }

@media screen and (max-width: 926px) and (orientation: landscape) {
            /* Landscape mobile - iPhone, Android landscape */
            .modal-nuovo-overlay,
            .modal-nuovo-overlay.show {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 4px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                background: rgba(15,23,42,0.8) !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                display: block !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                border-radius: 10px !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                display: block !important;
                overflow: visible !important;
                background: #ffffff !important;
            }
            .modal-nuovo-inner,
            .container-superiore,
            .container-superiore.attivo {
                background: #f8fafc !important;
                padding: 8px !important;
                overflow: visible !important;
                overflow-y: visible !important;
                display: block !important;
                max-height: none !important;
                height: auto !important;
            }
            #modalNuovoIntervento .form-grid {
                grid-template-columns: 1fr 1fr !important;
                gap: 8px !important;
            }
            #modalNuovoIntervento .fg-data,
            #modalNuovoIntervento .fg-cliente {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-accettatore,
            #modalNuovoIntervento .fg-tecnico,
            #modalNuovoIntervento .fg-servizio {
                grid-column: span 1 !important;
            }
            #modalNuovoIntervento .fg-dettagli,
            #modalNuovoIntervento .fg-finale,
            #modalNuovoIntervento .fg-asset {
                grid-column: 1 / -1 !important;
            }
            /* Pulsanti landscape - ridotti come richiesto senior */
            #modalNuovoIntervento .fg-finale button,
            #modalNuovoIntervento .final-box-nuovo button,
            #modalNuovoIntervento .form-group.fg-finale button,
            .modal-nuovo-inner .fg-finale button {
                min-height: 26px !important;
                height: 26px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
                border-radius: 5px !important;
                line-height: 1.1 !important;
            }
            #modalNuovoIntervento .fg-finale div button,
            #modalNuovoIntervento .final-box-nuovo div button {
                min-height: 24px !important;
                height: 24px !important;
                font-size: 9px !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
            }
            #modalNuovoIntervento .fg-finale {
                padding: 4px !important;
                gap: 4px !important;
            }
            #finestraModifica .modal-content {
                max-height: 96vh !important;
                max-height: 96dvh !important;
                margin: 2px auto !important;
                padding: 10px !important;
            }
            #finestraModifica .modal-scrollable {
                max-height: calc(96vh - 80px) !important;
                max-height: calc(96dvh - 80px) !important;
                overflow-y: auto !important;
            }
            #finestraModifica .modal-actions button {
                min-height: 28px !important;
                height: 28px !important;
                font-size: 10px !important;
                padding: 3px 6px !important;
            }
        }

@media screen and (max-height: 500px) and (orientation: landscape) {
            /* Extra small height landscape - massima compattezza */
            .modal-nuovo-overlay { padding: 2px !important; }
            .modal-nuovo-content { margin: 2px auto !important; border-radius: 8px !important; }
            .modal-nuovo-inner { padding: 6px !important; }
            #modalNuovoIntervento input,
            #modalNuovoIntervento select,
            #modalNuovoIntervento textarea {
                min-height: 36px !important;
                font-size: 14px !important;
            }
            #modalNuovoIntervento .fg-finale textarea {
                min-height: 50px !important;
                max-height: 80px !important;
            }
        }

@media screen and (min-width: 768px) and (max-width: 1366px) {
            .modal-nuovo-overlay {
                position: fixed !important;
                inset: 0 !important;
                display: none !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                padding: 8px !important;
                align-items: flex-start !important;
                justify-content: center !important;
                height: 100vh !important;
                height: 100dvh !important;
                -webkit-overflow-scrolling: touch !important;
                z-index: 10002 !important;
            }
            .modal-nuovo-overlay.show {
                display: flex !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 1200px !important;
                margin: 8px auto !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                height: auto !important;
                overflow: hidden !important;
                display: flex !important;
                flex-direction: column !important;
                border-radius: 16px !important;
            }
            .modal-nuovo-inner {
                flex: 1 1 auto !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
                max-height: calc(100vh - 16px) !important;
                max-height: calc(100dvh - 16px) !important;
                -webkit-overflow-scrolling: touch !important;
                overscroll-behavior: contain !important;
                padding: 16px !important;
                display: block !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo {
                display: block !important;
                height: auto !important;
                max-height: none !important;
                overflow: visible !important;
                position: static !important;
            }
        }

@media screen and (max-width: 1024px) and (orientation: portrait) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
                padding: 6px !important;
            }
            .modal-nuovo-content {
                margin: 6px auto !important;
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
            }
        }

@media screen and (max-width: 1366px) and (max-height: 1024px) and (orientation: landscape) {
            .modal-nuovo-overlay.show {
                display: flex !important;
                align-items: flex-start !important;
            }
            .modal-nuovo-content {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                margin: 6px auto !important;
            }
            .modal-nuovo-inner {
                max-height: calc(100vh - 12px) !important;
                max-height: calc(100dvh - 12px) !important;
                overflow-y: auto !important;
            }
        }

@media screen and (min-width: 810px) and (max-width: 834px) {
            .modal-nuovo-overlay.show { display: flex !important; }
            .modal-nuovo-content { max-height: 92vh !important; max-height: 92dvh !important; }
            .modal-nuovo-inner { max-height: 92vh !important; max-height: 92dvh !important; overflow-y: auto !important; }
        }

@media screen and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                overflow-x: hidden !important;
                -webkit-overflow-scrolling: touch !important;
                height: 100vh !important;
                height: 100dvh !important;
                max-height: 100vh !important;
                max-height: 100dvh !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
                overflow-x: hidden !important;
            }
        }

@media screen and (max-width: 926px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 4px !important;
                overflow-y: scroll !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                width: 98% !important;
                max-width: 98% !important;
                margin: 4px auto !important;
                max-height: none !important;
                height: auto !important;
                min-height: auto !important;
                overflow: visible !important;
                display: block !important;
                border-radius: 10px !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                padding: 8px !important;
                -webkit-overflow-scrolling: touch !important;
            }
            .modal-nuovo-inner .container-superiore,
            .modal-nuovo-inner .container-superiore.attivo,
            .container-superiore,
            .container-superiore.attivo {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }

@media screen and (max-height: 500px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                padding: 2px !important;
                overflow-y: scroll !important;
            }
            .modal-nuovo-overlay.show {
                overflow-y: scroll !important;
            }
            .modal-nuovo-content {
                margin: 2px auto !important;
                border-radius: 8px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
            .modal-nuovo-inner {
                padding: 6px !important;
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
            }
        }

@media screen and (min-width: 768px) and (max-width: 1366px) and (orientation: landscape) {
            .modal-nuovo-overlay {
                overflow-y: auto !important;
                padding: 6px !important;
            }
            .modal-nuovo-overlay.show {
                display: block !important;
                overflow-y: auto !important;
            }
            .modal-nuovo-content {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
                margin: 6px auto !important;
                width: 96% !important;
            }
            .modal-nuovo-inner {
                max-height: none !important;
                height: auto !important;
                overflow: visible !important;
                display: block !important;
            }
        }


</style>
<style>
/* === SENIOR COMPACT MODALE - SOLO MODALE - RIMPICCIOLISCI CAMPI + SPAZIO BORDI === */
#modalNuovoIntervento .modal-nuovo-content{
  max-width: 920px !important;
  border-radius: 18px !important;
}
#modalNuovoIntervento .modal-nuovo-inner,
#modalNuovoIntervento .container-superiore.modal-nuovo-inner,
#modalNuovoIntervento .container-superiore.attivo{
  padding: 28px 32px !important; /* più spazio tra bordi e campi */
  gap: 12px !important;
}
#modalNuovoIntervento .form-grid{
  gap: 10px !important;
}
#modalNuovoIntervento .form-group{
  gap: 4px !important;
}
#modalNuovoIntervento label{
  font-size: 10px !important;
  font-weight: 700 !important;
  margin-bottom: 2px !important;
  letter-spacing: 0.3px !important;
  text-transform: uppercase !important;
  color: #475569 !important;
}
#modalNuovoIntervento input,
#modalNuovoIntervento select{
  height: 34px !important;
  min-height: 34px !important;
  padding: 5px 8px !important;
  font-size: 12px !important;
  border-radius: 6px !important;
  border-width: 1px !important;
}
#modalNuovoIntervento input[type="datetime-local"]{
  height: 34px !important;
  font-size: 12px !important;
}
#modalNuovoIntervento textarea{
  min-height: 68px !important;
  max-height: 110px !important;
  padding: 7px 9px !important;
  font-size: 12px !important;
  line-height: 15px !important;
  border-radius: 6px !important;
}
#modalNuovoIntervento .fg-dettagli{
  padding: 10px 12px !important;
  gap: 8px !important;
  border-radius: 8px !important;
}
#modalNuovoIntervento .fg-dettagli .det-col{
  gap: 3px !important;
}
#modalNuovoIntervento .fg-dettagli .det-col-ore,
#modalNuovoIntervento .fg-dettagli .det-col-costo{
  flex: 0 0 92px !important;
}
#modalNuovoIntervento .fg-dettagli .det-col-fattura{
  flex: 0 0 74px !important;
  height: 34px !important;
  padding: 4px 6px !important;
}
#modalNuovoIntervento .fg-asset{
  padding: 8px 10px !important;
  border-radius: 8px !important;
}
#modalNuovoIntervento #asset_selector_main{
  max-height: 110px !important;
  gap: 4px !important;
  padding: 3px !important;
}
#modalNuovoIntervento #asset_selector_main label{
  padding: 4px 6px !important;
  font-size: 10px !important;
  text-transform: none !important;
  letter-spacing: normal !important;
}
#modalNuovoIntervento .fg-finale,
#modalNuovoIntervento .final-box-nuovo{
  padding: 10px 12px !important;
  gap: 8px !important;
  border-radius: 10px !important;
}
#modalNuovoIntervento .fg-finale input[type="file"]{
  height: 36px !important;
  font-size: 11px !important;
  padding: 6px !important;
}
#modalNuovoIntervento .btn-scanner,
#modalNuovoIntervento .fg-finale button,
#modalNuovoIntervento .final-box-nuovo button{
  height: 34px !important;
  min-height: 34px !important;
  font-size: 11px !important;
  padding: 5px 10px !important;
  border-radius: 6px !important;
}
#modalNuovoIntervento .close-nuovo{
  font-size: 22px !important;
}
#modalNuovoIntervento h2{
  font-size: 15px !important;
  margin-bottom: 10px !important;
}
#modalNuovoIntervento .btn-scadenze{
  font-size: 8px !important;
  padding: 2px 5px !important;
  height: 16px !important;
}
#modalNuovoIntervento .scan-status{
  font-size: 9px !important;
}
/* Mobile - ancora più compatto ma con spazio bordi */
@media (max-width: 767px){
  #modalNuovoIntervento .modal-nuovo-inner{
    padding: 18px 16px !important;
  }
  #modalNuovoIntervento input,
  #modalNuovoIntervento select{
    height: 38px !important;
    font-size: 13px !important;
  }
  #modalNuovoIntervento textarea{
    min-height: 60px !important;
  }
}
</style>
<style>
/* === SENIOR SHRINK CAMPI MODALE - SOLO MODALE - DATA, ACCETTATORE, TECNICO, MODALITA, STATO === */
#modalNuovoIntervento .modal-nuovo-inner{
  padding: 32px 36px !important; /* più spazio tra bordi e campi */
  box-sizing: border-box !important;
}
#modalNuovoIntervento .form-grid{
  max-width: 100% !important;
  box-sizing: border-box !important;
  gap: 10px 12px !important;
}
#modalNuovoIntervento .form-group{
  max-width: 100% !important;
  box-sizing: border-box !important;
}

/* Accorcia larghezza campi principali - desktop */
@media (min-width: 768px){
  #modalNuovoIntervento .fg-data{
    grid-column: 1 / 3 !important; /* era 1/4 -> più stretto */
  }
  #modalNuovoIntervento .fg-data input{
    max-width: 150px !important;
    width: 100% !important;
  }
  #modalNuovoIntervento .fg-cliente{
    grid-column: 3 / 13 !important; /* più spazio cliente */
  }
  #modalNuovoIntervento .fg-accettatore{
    grid-column: 1 / 4 !important; /* era 1/5 -> accorciato */
  }
  #modalNuovoIntervento .fg-accettatore input{
    max-width: 170px !important;
  }
  #modalNuovoIntervento .fg-tecnico{
    grid-column: 4 / 7 !important; /* era 5/9 -> accorciato */
  }
  #modalNuovoIntervento .fg-tecnico select{
    max-width: 170px !important;
  }
  #modalNuovoIntervento .fg-servizio{
    grid-column: 7 / 10 !important; /* era 9/13 -> accorciato, lascia spazio */
  }
  #modalNuovoIntervento .fg-servizio select{
    max-width: 170px !important;
  }
  /* Box dettagli: modalità, stato più stretti */
  #modalNuovoIntervento .fg-dettagli{
    grid-column: 1 / 13 !important;
    max-width: 100% !important;
    box-sizing: border-box !important;
    padding: 10px 14px !important;
    gap: 10px !important;
    justify-content: flex-start !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col{
    flex: 0 0 120px !important;
    max-width: 130px !important;
    min-width: 0 !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col label{
    font-size: 9px !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col select{
    max-width: 120px !important;
    font-size: 11px !important;
  }
  /* Modalità e Stato specifici */
  #modalNuovoIntervento .fg-dettagli .det-col:nth-child(1),
  #modalNuovoIntervento .fg-dettagli .det-col:nth-child(2){
    flex: 0 0 110px !important;
    max-width: 115px !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col-ore,
  #modalNuovoIntervento .fg-dettagli .det-col-costo{
    flex: 0 0 84px !important;
    max-width: 88px !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col-fattura{
    flex: 0 0 68px !important;
    max-width: 70px !important;
  }
  #modalNuovoIntervento .fg-asset,
  #modalNuovoIntervento .fg-finale,
  #modalNuovoIntervento .final-box-nuovo{
    grid-column: 1 / 13 !important;
    max-width: 100% !important;
    box-sizing: border-box !important;
    margin-left: 0 !important;
    margin-right: 0 !important;
  }
}

/* Tablet e mobile: campi stretti con max-width */
@media (max-width: 767px){
  #modalNuovoIntervento .fg-data input{
    max-width: 100% !important;
  }
  #modalNuovoIntervento .fg-accettatore input,
  #modalNuovoIntervento .fg-tecnico select,
  #modalNuovoIntervento .fg-servizio select{
    max-width: 100% !important;
  }
  #modalNuovoIntervento .fg-dettagli .det-col{
    flex: 1 1 45% !important;
    max-width: 48% !important;
  }
}
</style>
<style>
/* === FIX ACCETTATORE = TECNICO - ACCORCIATA UGUALE === */
@media (min-width: 768px){
  #modalNuovoIntervento .fg-accettatore{
    grid-column: 1 / 4 !important;
  }
  #modalNuovoIntervento .fg-tecnico{
    grid-column: 4 / 7 !important;
  }
  #modalNuovoIntervento .fg-accettatore select,
  #modalNuovoIntervento .fg-accettatore input{
    max-width: 150px !important;
    width: 100% !important;
  }
  #modalNuovoIntervento .fg-tecnico select{
    max-width: 150px !important;
    width: 100% !important;
  }
}
</style>

<style>
/* SENIOR FIX DEFINITIVO - NO OUTPUT TESTO SOTTO CALENDARIO */


 }
@media (min-width:768px){
  #modalNuovoIntervento .form-grid{ grid-template-columns:repeat(12,1fr) !important; }
  #modalNuovoIntervento .fg-accettatore{ grid-column:1 / 5 !important; }
  #modalNuovoIntervento .fg-tecnico{ grid-column:5 / 9 !important; }
  #modalNuovoIntervento .fg-servizio{ grid-column:9 / 13 !important; }
}
#modalScadenze .modal-content{ max-width:540px !important; width:85% !important; }
#custom-tooltip{ max-width:380px !important; min-width:240px !important; z-index:10020 !important; }
#filtroTecnicoBar{ display:flex; gap:10px; align-items:center; padding:6px 10px; background:#f1f5f9; border:1px solid #cbd5e1; border-radius:8px; flex-wrap:wrap; }
#filtroTipoSelect{ padding:5px 8px; border-radius:6px; border:1px solid #94a3b8; font-size:12px; min-width:180px; background:white; font-weight:600; }
#filtroTipoBar{ display:flex; gap:6px; align-items:center; }
#filtroTecnicoBar label{ font-weight:bold; font-size:12px; color:#334155; white-space:nowrap; }
#filtroTecnicoSelect{ padding:5px 8px; border-radius:6px; border:1px solid #94a3b8; font-size:12px; min-width:150px; background:white; }
#filtroTecnicoBar select{ padding:5px 8px; border-radius:6px; border:1px solid #94a3b8; font-size:12px; min-width:150px; background:white; }
.fc-header-toolbar .fc-toolbar-chunk:last-child{ display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
</style>


<style>
        /* SENIOR 2026 FIX DEFINITIVO: Calendario entra senza barre pagina - NON rompe FullCalendar */
        html {
            overflow-x: hidden !important;
            width: 100% !important;
            max-width: 100vw !important;
        }
        body {
            overflow-x: hidden !important;
            overflow-y: hidden !important;
            height: 100vh !important;
            max-height: 100vh !important;
            width: 100% !important;
            max-width: 100vw !important;
            margin: 0 !important;
            padding: 0 !important;
            box-sizing: border-box !important;
            background: #ffffff !important;
        }
        #calendar {
            height: calc(100vh - 58px) !important;
            max-height: calc(100vh - 58px) !important;
            min-height: 0 !important;
            width: 100% !important;
            max-width: 100vw !important;
            overflow: hidden !important;
            margin: 0 !important;
            padding: 0 8px 8px 8px !important;
            padding-top: 58px !important;
            box-sizing: border-box !important;
            background: white !important;
        }
        #calendar .fc {
            height: 100% !important;
        }
        #calendar .fc-view-harness {
            height: 100% !important;
        }
        #calendar .fc-toolbar {
            height: 52px !important;
            min-height: 52px !important;
        }
        @media (max-width: 768px) {
            #calendar {
                height: calc(100vh - 54px) !important;
                max-height: calc(100vh - 54px) !important;
                padding-top: 54px !important;
            }
        }
        #custom-tooltip {
            position: fixed !important;
            max-width: 380px !important;
            min-width: 260px !important;
            z-index: 10025 !important;
            pointer-events: none;
        }
        .fc-event.asset-revisione.revisione-appuntamento {
            background: linear-gradient(135deg, #fef9c3 0%, #fef08a 100%) !important;
            border-color: #facc15 !important;
            color: #854d0e !important;
        }
        .fc-event.intervento-garanzia {
            background: linear-gradient(135deg, #fef9c3 0%, #fef08a 100%) !important;
            border-color: #facc15 !important;
            color: #854d0e !important;
            font-weight: 700 !important;
        }
</style>

    


    <!-- SENIOR FIX 2026 - RESPONSIVE CALENDARIO E MODALI - SOLO MOBILE PORTRAIT + LANDSCAPE - NON TOCCA DESKTOP -->
    <style>
    /* ===== MOBILE PORTRAIT - CALENDARIO RESPONSIVO ===== */
    @media screen and (max-width: 767px) and (orientation: portrait) {
        html, body { overflow-x: hidden !important; width: 100% !important; max-width: 100vw !important; }
        #calendar { 
            width: 100% !important; max-width: 100vw !important; 
            padding: 0 4px 4px 4px !important; 
            padding-top: 72px !important; 
            min-height: 100vh !important; 
            height: auto !important; 
            overflow-x: hidden !important; 
        }
        .fc .fc-toolbar, #calendar .fc-toolbar {
            position: fixed !important; top: 0 !important; left: 0 !important; right: 0 !important;
            width: 100% !important; height: auto !important; min-height: 68px !important;
            display: flex !important; flex-wrap: wrap !important; 
            justify-content: space-between !important; align-items: center !important;
            gap: 4px !important; padding: 8px 6px !important; 
            background: #ffffff !important; z-index: 1000 !important;
            border-bottom: 2px solid #e2e8f0 !important; box-shadow: 0 2px 8px rgba(0,0,0,0.1) !important;
            box-sizing: border-box !important;
        }
        .fc .fc-toolbar-chunk { display: flex !important; align-items: center !important; gap: 3px !important; flex-wrap: nowrap !important; }
        .fc .fc-toolbar-chunk:nth-child(2) { order: -1 !important; width: 100% !important; justify-content: center !important; margin-bottom: 4px !important; }
        .fc .fc-toolbar-chunk:nth-child(1), .fc .fc-toolbar-chunk:nth-child(3) { flex: 1 1 auto !important; justify-content: space-between !important; }
        .fc-toolbar-title { font-size: 14px !important; font-weight: 800 !important; margin: 0 !important; }
        .fc .fc-button { font-size: 11px !important; padding: 4px 8px !important; height: 32px !important; min-width: 32px !important; }
        .fc .fc-daygrid-day { min-height: 62px !important; }
        .fc .fc-daygrid-day-number { font-size: 12px !important; padding: 2px 4px !important; }
        .fc .fc-col-header-cell-cushion { font-size: 10px !important; padding: 4px 2px !important; }
        .fc-event { font-size: 9px !important; line-height: 1.2 !important; padding: 1px 2px !important; border-radius: 4px !important; }
        .fc-event .fc-event-title, .fc-event .fc-event-time { font-size: 9px !important; }
        .fc-daygrid-event-dot { display: none !important; }
        #filtroTecnicoBar { width: 100% !important; margin-top: 4px !important; }
        #filtroTecnicoBar select { width: 100% !important; font-size: 12px !important; height: 36px !important; }
        .modal { padding: 0 !important; align-items: flex-start !important; }
        .modal-content { width: 96% !important; max-width: 96% !important; margin: 8px auto !important; max-height: 92vh !important; max-height: 92dvh !important; padding: 12px !important; border-radius: 12px !important; overflow-y: auto !important; }
        .modal-nuovo-overlay, .modal-nuovo-overlay.show {
            padding: 4px !important; align-items: flex-start !important; justify-content: center !important;
            overflow-y: auto !important; -webkit-overflow-scrolling: touch !important;
            height: 100vh !important; height: 100dvh !important; max-height: 100dvh !important;
        }
        .modal-nuovo-content {
            width: 100% !important; max-width: 100% !important; margin: 0 auto !important;
            border-radius: 12px !important; max-height: none !important; height: auto !important;
            display: block !important; overflow: visible !important; background: #ffffff !important;
        }
        .modal-nuovo-inner, .container-superiore, .container-superiore.attivo {
            padding: 10px !important; max-height: none !important; height: auto !important;
            overflow: visible !important; display: block !important; background: #f8fafc !important;
        }
        .modal-nuovo-inner h2 { font-size: 16px !important; margin-bottom: 10px !important; }
        .form-grid { grid-template-columns: 1fr !important; gap: 10px !important; padding: 12px !important; }
        .form-group { grid-column: 1 / -1 !important; width: 100% !important; }
        .fg-data, .fg-cliente, .fg-accettatore, .fg-tecnico, .fg-servizio, .fg-dettagli, .fg-asset, .fg-finale { grid-column: 1 / -1 !important; }
        .fg-gruppo-acc-tec-serv { flex-direction: column !important; gap: 10px !important; padding: 10px !important; }
        .fg-gruppo-acc-tec-serv .fg-accettatore, .fg-gruppo-acc-tec-serv .fg-tecnico, .fg-gruppo-acc-tec-serv .fg-servizio { width: 100% !important; flex: none !important; }
        .fg-dettagli { display: grid !important; grid-template-columns: 1fr 1fr !important; gap: 8px !important; padding: 10px !important; }
        .fg-dettagli .det-col:nth-child(1), .fg-dettagli .det-col:nth-child(2) { grid-column: 1 / -1 !important; }
        .fg-dettagli .det-col-ore { grid-column: 1 / 2 !important; }
        .fg-dettagli .det-col-costo { grid-column: 2 / 3 !important; }
        .fg-dettagli .det-col-fattura { grid-column: 1 / -1 !important; height: 44px !important; }
        .form-grid input, .form-grid select, .form-grid textarea { font-size: 16px !important; height: 44px !important; }
        .form-grid textarea { height: 80px !important; min-height: 80px !important; }
        #asset_selector_main { max-height: 140px !important; grid-template-columns: 1fr !important; }
        .fg-finale button { height: 48px !important; font-size: 15px !important; min-height: 48px !important; }
        .close-nuovo { font-size: 24px !important; width: 32px !important; height: 32px !important; }
        #toastContainer { top: 72px !important; left: 6px !important; right: 6px !important; width: auto !important; }
        .toast-prof { font-size: 13px !important; padding: 10px 12px !important; max-width: 100% !important; }
        #custom-tooltip { max-width: 90vw !important; min-width: 200px !important; font-size: 12px !important; left: 5vw !important; right: 5vw !important; }
    }
    @media screen and (max-width: 926px) and (orientation: landscape) {
        html, body { overflow-x: hidden !important; width: 100% !important; }
        #calendar {
            width: 100% !important; max-width: 100vw !important;
            padding: 0 4px 4px 4px !important; padding-top: 56px !important;
            min-height: 100vh !important; height: auto !important;
        }
        .fc .fc-toolbar, #calendar .fc-toolbar {
            position: fixed !important; top: 0 !important; left: 0 !important; right: 0 !important;
            width: 100% !important; height: 52px !important; min-height: 52px !important;
            display: flex !important; flex-direction: row !important; flex-wrap: nowrap !important;
            justify-content: space-between !important; align-items: center !important;
            padding: 6px 10px !important; gap: 6px !important;
            background: #ffffff !important; z-index: 1000 !important;
            border-bottom: 2px solid #e2e8f0 !important; box-shadow: 0 2px 6px rgba(0,0,0,0.08) !important;
            box-sizing: border-box !important;
        }
        .fc .fc-toolbar-chunk { display: flex !important; align-items: center !important; gap: 4px !important; flex-wrap: nowrap !important; }
        .fc .fc-toolbar-chunk:nth-child(2) { flex: 1 1 auto !important; justify-content: center !important; }
        .fc-toolbar-title { font-size: 13px !important; font-weight: 800 !important; }
        .fc .fc-button { font-size: 10px !important; padding: 3px 6px !important; height: 28px !important; }
        .fc .fc-daygrid-day { min-height: 48px !important; }
        .fc .fc-col-header-cell-cushion { font-size: 9px !important; }
        .fc-event { font-size: 8px !important; padding: 1px 2px !important; }
        #filtroTecnicoBar { flex: 0 0 auto !important; }
        #filtroTecnicoBar select { font-size: 11px !important; height: 28px !important; }
        .modal-nuovo-overlay, .modal-nuovo-overlay.show {
            padding: 4px !important; align-items: flex-start !important; justify-content: center !important;
            overflow-y: auto !important; height: 100vh !important; height: 100dvh !important;
            -webkit-overflow-scrolling: touch !important;
        }
        .modal-nuovo-content {
            width: 96% !important; max-width: 96% !important; margin: 4px auto !important;
            max-height: none !important; height: auto !important; display: block !important;
            overflow: visible !important; border-radius: 12px !important;
        }
        .modal-nuovo-inner, .container-superiore, .container-superiore.attivo {
            max-height: none !important; height: auto !important; overflow: visible !important;
            display: block !important; padding: 12px !important;
        }
        .form-grid { grid-template-columns: repeat(12, 1fr) !important; gap: 10px !important; padding: 12px !important; }
        .fg-data { grid-column: 1 / 4 !important; }
        .fg-cliente { grid-column: 4 / 13 !important; }
        .fg-gruppo-acc-tec-serv { grid-column: 1 / 13 !important; display: flex !important; flex-direction: row !important; gap: 8px !important; padding: 8px 10px !important; }
        .fg-gruppo-acc-tec-serv .fg-accettatore, .fg-gruppo-acc-tec-serv .fg-tecnico, .fg-gruppo-acc-tec-serv .fg-servizio { flex: 1 1 0 !important; }
        .fg-dettagli { grid-column: 1 / 13 !important; display: grid !important; grid-template-columns: repeat(12, 1fr) !important; gap: 8px !important; }
        .fg-dettagli .det-col:nth-child(1) { grid-column: 1 / 4 !important; }
        .fg-dettagli .det-col:nth-child(2) { grid-column: 4 / 7 !important; }
        .fg-dettagli .det-col-ore { grid-column: 7 / 9 !important; }
        .fg-dettagli .det-col-costo { grid-column: 9 / 11 !important; }
        .fg-dettagli .det-col-fattura { grid-column: 11 / 13 !important; height: 38px !important; }
        .fg-asset { grid-column: 1 / 13 !important; }
        .fg-finale { grid-column: 1 / 13 !important; }
        .form-grid input, .form-grid select { height: 38px !important; font-size: 14px !important; }
        .form-grid textarea { height: 60px !important; min-height: 60px !important; font-size: 14px !important; }
        #asset_selector_main { max-height: 110px !important; grid-template-columns: repeat(2, 1fr) !important; }
        .modal-content { width: 90% !important; max-width: 90% !important; max-height: 88vh !important; max-height: 88dvh !important; margin: 4px auto !important; }
        #toastContainer { top: 58px !important; }
    }
    @media screen and (max-width: 375px) and (orientation: portrait) {
        #calendar { padding-top: 76px !important; }
        .fc .fc-toolbar { min-height: 72px !important; }
        .fc-toolbar-title { font-size: 12px !important; }
        .fc .fc-button { font-size: 10px !important; padding: 3px 6px !important; }
        .modal-nuovo-content { border-radius: 10px !important; }
        .form-grid { padding: 8px !important; gap: 8px !important; }
    }
    @media (pointer: coarse) and (max-width: 926px) {
        .fc-event { min-height: 18px !important; }
        .fc-daygrid-day-number, .fc-col-header-cell { min-height: 32px !important; display: flex !important; align-items: center !important; justify-content: center !important; }
        .form-grid select, .form-grid input[type="datetime-local"], .form-grid input[type="text"] { min-height: 44px !important; }
        button, .btn-scanner, .btn-scadenze { min-height: 44px !important; touch-action: manipulation !important; }
    }
    </style>


<style>
/* === SENIOR 2026 - VISTA SETTIMANA 08:00-22:00 - ADDITIVO NON ROMPE LAYOUT === */
.fc-timeGridWeek-view {
  background: #ffffff !important;
}
.fc .fc-timegrid-slot {
  height: 32px !important;
  border-bottom: 1px solid #e2e8f0 !important;
}
.fc .fc-timegrid-slot-minor {
  border-top-style: dotted !important;
  border-color: #f1f5f9 !important;
}
.fc .fc-timegrid-slot-label {
  font-size: 11px !important;
  font-weight: 700 !important;
  color: #475569 !important;
  background: #f8fafc !important;
  border-right: 1.5px solid #cbd5e1 !important;
  padding-right: 6px !important;
  text-align: right !important;
  vertical-align: middle !important;
}
.fc .fc-timegrid-axis {
  background: #f1f5f9 !important;
  border-right: 1.5px solid #cbd5e1 !important;
}
.fc .fc-timegrid-col {
  background: linear-gradient(to bottom, #f8fafc 0%, #ffffff 100%) !important;
}
.fc .fc-timegrid-col.fc-day-today {
  background: rgba(14,165,233,0.05) !important;
}
.fc .fc-timegrid-col-header .fc-col-header-cell-cushion {
  font-weight: 800 !important;
  font-size: 12px !important;
  color: #1e293b !important;
  padding: 8px 4px !important;
}
.fc .fc-timegrid-now-indicator-line {
  border-color: #ef4444 !important;
  border-width: 2px !important;
}
.fc .fc-timegrid-now-indicator-arrow {
  border-color: #ef4444 !important;
  color: #ef4444 !important;
}
/* Eventi in vista settimana - più leggibili */
.fc-timegrid-event {
  border-radius: 6px !important;
  padding: 2px 4px !important;
  font-size: 11px !important;
  line-height: 1.2 !important;
  box-shadow: 0 1px 3px rgba(0,0,0,0.12) !important;
  border-width: 1.5px !important;
  overflow: hidden !important;
}
.fc-timegrid-event .fc-event-main {
  padding: 1px 2px !important;
}
.fc-timegrid-event .fc-event-time {
  font-weight: 800 !important;
  font-size: 10px !important;
}
.fc-timegrid-event .fc-event-title {
  font-weight: 600 !important;
  font-size: 11px !important;
  white-space: nowrap !important;
  overflow: hidden !important;
  text-overflow: ellipsis !important;
}
/* Pulsante settimana evidenziato quando attivo */
.fc .fc-timeGridWeek-button.fc-button-active {
  background: #0ea5e9 !important;
  border-color: #0284c7 !important;
  color: white !important;
  font-weight: 800 !important;
  box-shadow: 0 2px 6px rgba(14,165,233,0.3) !important;
}
.fc .fc-timeGridWeek-button {
  font-weight: 700 !important;
}
/* Header settimana - giorni */
.fc-timeGridWeek-view .fc-col-header {
  background: #f8fafc !important;
  border-bottom: 2px solid #e2e8f0 !important;
}
.fc-timeGridWeek-view .fc-day-today .fc-col-header-cell-cushion {
  background: #0ea5e9 !important;
  color: white !important;
  border-radius: 6px !important;
  padding: 4px 8px !important;
}
/* Scroll time grid - scrollbar custom */
.fc-timegrid-body {
  overflow-y: auto !important;
}
.fc-timegrid-body::-webkit-scrollbar {
  width: 6px !important;
}
.fc-timegrid-body::-webkit-scrollbar-thumb {
  background: #cbd5e1 !important;
  border-radius: 10px !important;
}
.fc-timegrid-body::-webkit-scrollbar-track {
  background: #f1f5f9 !important;
}
/* AllDay slot in week view se abilitato */
.fc-timegrid .fc-daygrid-body {
  background: #f8fafc !important;
  border-bottom: 1.5px solid #e2e8f0 !important;
}

/* SENIOR 2026 - WEEKEND SABATO DOMENICA VERDE CHIARISSIMO SFUMATO DALL'ALTO IN BASSO */
.fc .fc-day-sat,
.fc .fc-day-sun,
.fc .fc-timegrid-col.fc-day-sat,
.fc .fc-timegrid-col.fc-day-sun,
.fc .fc-daygrid-day.fc-day-sat,
.fc .fc-daygrid-day.fc-day-sun {
  background: linear-gradient(180deg, #f0fdf4 0%, #e8f9ec 45%, #dcfce7 100%) !important;
}
.fc .fc-col-header-cell.fc-day-sat,
.fc .fc-col-header-cell.fc-day-sun {
  background: linear-gradient(180deg, #f0fdf4 0%, #dcfce7 100%) !important;
}
.fc .fc-col-header-cell.fc-day-sat .fc-col-header-cell-cushion,
.fc .fc-col-header-cell.fc-day-sun .fc-col-header-cell-cushion {
  color: #166534 !important;
  font-weight: 800 !important;
}

/* SENIOR 2026 FIX CHIRURGICO - WEEKEND ULTRA STRETTE BASE 6% / 17.6% - MESE + SETTIMANA */
.fc .fc-col-header-cell.fc-day-sat,
.fc .fc-col-header-cell.fc-day-sun,
.fc .fc-daygrid-day.fc-day-sat,
.fc .fc-daygrid-day.fc-day-sun,
.fc .fc-timegrid-col.fc-day-sat,
.fc .fc-timegrid-col.fc-day-sun {
  width: 6% !important;
  max-width: 6% !important;
  min-width: 0 !important;
}
.fc .fc-col-header-cell.fc-day-mon,
.fc .fc-col-header-cell.fc-day-tue,
.fc .fc-col-header-cell.fc-day-wed,
.fc .fc-col-header-cell.fc-day-thu,
.fc .fc-col-header-cell.fc-day-fri,
.fc .fc-daygrid-day.fc-day-mon,
.fc .fc-daygrid-day.fc-day-tue,
.fc .fc-daygrid-day.fc-day-wed,
.fc .fc-daygrid-day.fc-day-thu,
.fc .fc-daygrid-day.fc-day-fri,
.fc .fc-timegrid-col.fc-day-mon,
.fc .fc-timegrid-col.fc-day-tue,
.fc .fc-timegrid-col.fc-day-wed,
.fc .fc-timegrid-col.fc-day-thu,
.fc .fc-timegrid-col.fc-day-fri {
  width: 17.6% !important;
  max-width: 17.6% !important;
}

/* SENIOR 2026 FIX CHIRURGICO - PORTRAIT FIX ALLINEAMENTO + TASTI RIDOTTI - RISOLVE COPERTURA */
@media (max-width: 768px) and (orientation: portrait) {
  /* Toolbar più compatta - riduci dimensione tasti per non coprire giorni */
  .fc .fc-toolbar,
  #calendar .fc-toolbar {
    padding: 6px 4px !important;
    min-height: 52px !important;
    gap: 2px !important;
  }
  .fc .fc-toolbar-chunk {
    gap: 2px !important;
  }
  .fc .fc-button {
    font-size: 10px !important;
    padding: 3px 6px !important;
    height: 28px !important;
    min-height: 28px !important;
    min-width: 28px !important;
    line-height: 1.1 !important;
  }
  .fc .fc-button-group .fc-button {
    padding: 3px 5px !important;
    font-size: 9px !important;
  }
  .fc-toolbar-title {
    font-size: 13px !important;
    font-weight: 800 !important;
  }
  /* Calendario con padding-top ridotto grazie a toolbar più piccola */
  #calendar {
    padding-top: 58px !important;
    width: 100% !important;
    max-width: 100vw !important;
    overflow-x: hidden !important;
  }
  .fc .fc-view-harness,
  .fc .fc-view-harness-active {
    width: 100% !important;
    max-width: 100% !important;
    overflow-x: hidden !important;
  }
  /* Header giorni - forza allineamento con colonne calendario */
  .fc .fc-col-header {
    display: table !important;
    width: 100% !important;
    max-width: 100% !important;
    table-layout: fixed !important;
    position: static !important;
    overflow: visible !important;
    background: #ffffff !important;
    border-bottom: 1px solid #e2e8f0 !important;
  }
  .fc .fc-col-header table {
    width: 100% !important;
    table-layout: fixed !important;
  }
  .fc .fc-col-header tr {
    display: table-row !important;
    width: 100% !important;
  }
  .fc .fc-col-header-cell {
    display: table-cell !important;
    vertical-align: middle !important;
    text-align: center !important;
    overflow: visible !important;
    padding: 3px 1px !important;
    height: 36px !important;
    min-height: 36px !important;
    box-sizing: border-box !important;
    float: none !important;
  }
  .fc .fc-col-header-cell-cushion {
    display: block !important;
    font-size: 9px !important;
    font-weight: 700 !important;
    line-height: 1.1 !important;
    padding: 2px 1px !important;
    white-space: normal !important;
    word-break: break-word !important;
    text-align: center !important;
    overflow: visible !important;
    min-width: 0 !important;
    max-width: 100% !important;
  }
  /* TimeGrid - allinea header con colonne */
  .fc .fc-timegrid {
    display: flex !important;
    flex-direction: row !important;
    width: 100% !important;
    table-layout: fixed !important;
    overflow-x: hidden !important;
  }
  .fc .fc-timegrid-axis {
    width: 38px !important;
    min-width: 38px !important;
    max-width: 38px !important;
    flex: 0 0 38px !important;
  }
  .fc .fc-timegrid-cols {
    flex: 1 1 auto !important;
    display: flex !important;
    width: calc(100% - 38px) !important;
    table-layout: fixed !important;
  }
  .fc .fc-timegrid-col {
    flex: 1 1 0 !important;
    min-width: 0 !important;
    max-width: none !important;
    overflow: hidden !important;
  }
  .fc .fc-daygrid-body {
    width: 100% !important;
    table-layout: fixed !important;
  }
  .fc .fc-daygrid-day {
    min-height: 62px !important;
    overflow: hidden !important;
  }
  /* Weekend in portrait più larghi per allineamento - 12% / 15.2% */
  .fc .fc-col-header-cell.fc-day-sat,
  .fc .fc-col-header-cell.fc-day-sun,
  .fc .fc-daygrid-day.fc-day-sat,
  .fc .fc-daygrid-day.fc-day-sun,
  .fc .fc-timegrid-col.fc-day-sat,
  .fc .fc-timegrid-col.fc-day-sun {
    width: 12% !important;
    max-width: 12% !important;
    min-width: 0 !important;
    flex: 0 0 12% !important;
  }
  .fc .fc-col-header-cell.fc-day-mon,
  .fc .fc-col-header-cell.fc-day-tue,
  .fc .fc-col-header-cell.fc-day-wed,
  .fc .fc-col-header-cell.fc-day-thu,
  .fc .fc-col-header-cell.fc-day-fri,
  .fc .fc-daygrid-day.fc-day-mon,
  .fc .fc-daygrid-day.fc-day-tue,
  .fc .fc-daygrid-day.fc-day-wed,
  .fc .fc-daygrid-day.fc-day-thu,
  .fc .fc-daygrid-day.fc-day-fri,
  .fc .fc-timegrid-col.fc-day-mon,
  .fc .fc-timegrid-col.fc-day-tue,
  .fc .fc-timegrid-col.fc-day-wed,
  .fc .fc-timegrid-col.fc-day-thu,
  .fc .fc-timegrid-col.fc-day-fri {
    width: 15.2% !important;
    max-width: 15.2% !important;
    flex: 0 0 15.2% !important;
  }
}

/* SENIOR 2026 FIX CHIRURGICO - PORTRAIT SOLO SETTIMANA - LARGHEZZA GIORNI UGUALE A CALENDARIO */
@media (max-width: 768px) and (orientation: portrait) {
  /* Week view: header giorni larghezza uguale a calendario (allineato con timegrid-cols) */
  .fc .fc-timeGridWeek-view .fc-col-header {
    margin-left: 38px !important;
    width: calc(100% - 38px) !important;
    max-width: calc(100% - 38px) !important;
    box-sizing: border-box !important;
  }
  .fc .fc-timeGridWeek-view .fc-col-header table {
    width: 100% !important;
    table-layout: fixed !important;
  }
  .fc .fc-timeGridWeek-view .fc-col-header-cell {
    width: auto !important;
    box-sizing: border-box !important;
  }
  .fc .fc-timeGridWeek-view .fc-timegrid-axis {
    width: 38px !important;
    min-width: 38px !important;
    max-width: 38px !important;
    flex: 0 0 38px !important;
  }
  .fc .fc-timeGridWeek-view .fc-timegrid-cols {
    width: calc(100% - 38px) !important;
    max-width: calc(100% - 38px) !important;
    flex: 1 1 calc(100% - 38px) !important;
  }
  /* Weekend e feriali stessa larghezza header e calendario - PORTRAIT SETTIMANA */
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-sat,
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-sun {
    width: 12% !important;
    max-width: 12% !important;
  }
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-mon,
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-tue,
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-wed,
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-thu,
  .fc .fc-timeGridWeek-view .fc-col-header-cell.fc-day-fri {
    width: 15.2% !important;
    max-width: 15.2% !important;
  }
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-sat,
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-sun {
    width: 12% !important;
    max-width: 12% !important;
    flex: 0 0 12% !important;
  }
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-mon,
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-tue,
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-wed,
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-thu,
  .fc .fc-timeGridWeek-view .fc-timegrid-col.fc-day-fri {
    width: 15.2% !important;
    max-width: 15.2% !important;
    flex: 0 0 15.2% !important;
  }
}

/* SENIOR 2026 FIX CHIRURGICO - PORTRAIT GIORNI BEN VISIBILI + WEEKEND ULTRA STRETTE */
@media (max-width: 768px) and (orientation: portrait) {
  .fc .fc-col-header-cell {
    padding: 1px 0 !important;
    overflow: visible !important;
    min-height: 26px !important;
    height: auto !important;
  }
  .fc .fc-col-header-cell-cushion {
    font-size: 7.5px !important;
    font-weight: 700 !important;
    line-height: 0.95 !important;
    padding: 1px 0 !important;
    white-space: normal !important;
    word-break: break-word !important;
    overflow-wrap: break-word !important;
    text-align: center !important;
    overflow: visible !important;
    display: flex !important;
    flex-direction: column !important;
    justify-content: center !important;
    align-items: center !important;
    min-width: 0 !important;
    max-width: 100% !important;
    letter-spacing: -0.3px !important;
  }
  .fc .fc-daygrid-day-top {
    justify-content: center !important;
  }
  .fc .fc-daygrid-day-number {
    font-size: 9px !important;
    padding: 1px 2px !important;
    line-height: 1.1 !important;
  }
  .fc .fc-col-header-cell.fc-day-sat .fc-col-header-cell-cushion,
  .fc .fc-col-header-cell.fc-day-sun .fc-col-header-cell-cushion {
    font-size: 7px !important;
  }
}

/* SENIOR 2026 FIX CHIRURGICO - LANDSCAPE GIORNI VISIBILI + WEEKEND ULTRA STRETTE + MODALE MANUALE ALTA */
@media (max-width: 950px) and (orientation: landscape) {
  .fc .fc-col-header-cell {
    overflow: visible !important;
    padding: 1px 0 !important;
  }
  .fc .fc-col-header-cell-cushion {
    font-size: 9px !important;
    line-height: 1.0 !important;
    padding: 1px 1px !important;
    white-space: nowrap !important;
    overflow: visible !important;
    text-overflow: clip !important;
    display: block !important;
    text-align: center !important;
    visibility: visible !important;
    opacity: 1 !important;
    letter-spacing: -0.2px !important;
  }
  .fc .fc-daygrid-day-number {
    font-size: 10px !important;
    visibility: visible !important;
  }
  #modalManualeCalendario .modal-content {
    max-height: 93vh !important;
    height: 93vh !important;
  }
  #modalManualeCalendario #contenutoManualeCalendario {
    max-height: calc(93vh - 70px) !important;
    overflow-y: auto !important;
  }
  .fc .fc-col-header-cell.fc-day-sat,
  .fc .fc-col-header-cell.fc-day-sun,
  .fc .fc-daygrid-day.fc-day-sat,
  .fc .fc-daygrid-day.fc-day-sun,
  .fc .fc-timegrid-col.fc-day-sat,
  .fc .fc-timegrid-col.fc-day-sun {
    width: 8% !important;
    max-width: 8% !important;
  }
  .fc .fc-col-header-cell.fc-day-mon,
  .fc .fc-col-header-cell.fc-day-tue,
  .fc .fc-col-header-cell.fc-day-wed,
  .fc .fc-col-header-cell.fc-day-thu,
  .fc .fc-col-header-cell.fc-day-fri,
  .fc .fc-daygrid-day.fc-day-mon,
  .fc .fc-daygrid-day.fc-day-tue,
  .fc .fc-daygrid-day.fc-day-wed,
  .fc .fc-daygrid-day.fc-day-thu,
  .fc .fc-daygrid-day.fc-day-fri,
  .fc .fc-timegrid-col.fc-day-mon,
  .fc .fc-timegrid-col.fc-day-tue,
  .fc .fc-timegrid-col.fc-day-wed,
  .fc .fc-timegrid-col.fc-day-thu,
  .fc .fc-timegrid-col.fc-day-fri {
    width: 16.8% !important;
    max-width: 16.8% !important;
  }
}

/* SENIOR 2026 - PULSANTI PIU' ACCATTIVANTI */
.fc .fc-button {
  background: linear-gradient(135deg, #0ea5e9 0%, #0284c7 100%) !important;
  border: none !important;
  border-radius: 10px !important;
  padding: 7px 14px !important;
  font-weight: 700 !important;
  font-size: 13px !important;
  letter-spacing: 0.02em !important;
  box-shadow: 0 3px 8px rgba(14,165,233,0.28), 0 1px 3px rgba(0,0,0,0.08) !important;
  transition: all 0.22s cubic-bezier(0.16,1,0.3,1) !important;
  text-transform: none !important;
}
.fc .fc-button:hover {
  background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%) !important;
  box-shadow: 0 6px 16px rgba(14,165,233,0.35), 0 2px 6px rgba(0,0,0,0.12) !important;
  transform: translateY(-1px) !important;
}
.fc .fc-button:active {
  transform: translateY(0px) scale(0.98) !important;
  box-shadow: 0 2px 6px rgba(14,165,233,0.25) !important;
}
.fc .fc-button-primary:not(:disabled).fc-button-active,
.fc .fc-button-primary:not(:disabled):active {
  background: linear-gradient(135deg, #0369a1 0%, #0c4a6e 100%) !important;
  box-shadow: inset 0 2px 4px rgba(0,0,0,0.15) !important;
}
.fc .fc-today-button {
  background: linear-gradient(135deg, #10b981 0%, #059669 100%) !important;
}
.fc .fc-today-button:hover {
  background: linear-gradient(135deg, #059669 0%, #047857 100%) !important;
}
#btnNuovoIntervento, #btnStampaMese, #btnStampa, #btnMail, #btnApriManuale {
  background: linear-gradient(135deg, #0ea5e9 0%, #0284c7 100%);
  border: none;
  border-radius: 10px;
  padding: 8px 16px;
  color: white;
  font-weight: 700;
  font-size: 13px;
  box-shadow: 0 3px 8px rgba(14,165,233,0.28);
  transition: all 0.22s cubic-bezier(0.16,1,0.3,1);
  cursor: pointer;
}
#btnNuovoIntervento:hover, #btnStampaMese:hover, #btnStampa:hover, #btnMail:hover, #btnApriManuale:hover {
  transform: translateY(-1px);
  box-shadow: 0 6px 16px rgba(14,165,233,0.35);
}
#filtroTipoSelect, #filtroTecnicoSelect {
  background: linear-gradient(180deg, #ffffff 0%, #f8fafc 100%) !important;
  border: 1.5px solid #cbd5e1 !important;
  border-radius: 10px !important;
  padding: 7px 12px !important;
  font-weight: 600 !important;
  font-size: 13px !important;
  box-shadow: 0 2px 6px rgba(0,0,0,0.06) !important;
  transition: all 0.2s !important;
}
#filtroTipoSelect:hover, #filtroTecnicoSelect:hover {
  border-color: #0ea5e9 !important;
  box-shadow: 0 3px 10px rgba(14,165,233,0.15) !important;
}
#filtroTipoSelect:focus, #filtroTecnicoSelect:focus {
  outline: none !important;
  border-color: #0ea5e9 !important;
  box-shadow: 0 0 0 3px rgba(14,165,233,0.15) !important;
}


/* SENIOR 2026 - PULSANTI PIU' LEGGIBILI E ATTIVO BIANCO INTENSO GRASSETTO */
.fc .fc-button {
  font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
  font-weight: 700 !important;
  font-size: 13.5px !important;
  letter-spacing: 0.025em !important;
  line-height: 1.2 !important;
  color: #ffffff !important;
  text-rendering: optimizeLegibility !important;
  -webkit-font-smoothing: antialiased !important;
}
.fc .fc-button-primary:not(:disabled).fc-button-active,
.fc .fc-button-primary:not(:disabled):active,
.fc .fc-button.fc-button-active {
  color: #ffffff !important;
  font-weight: 900 !important;
  font-size: 14px !important;
  text-shadow: 0 1px 2px rgba(0,0,0,0.25), 0 0 1px rgba(255,255,255,0.5) !important;
  background: linear-gradient(135deg, #0369a1 0%, #0c4a6e 100%) !important;
  box-shadow: inset 0 2px 4px rgba(0,0,0,0.2), 0 0 0 2px rgba(255,255,255,0.3) !important;
  border: 1.5px solid rgba(255,255,255,0.4) !important;
  transform: scale(1.02) !important;
}
.fc .fc-button-active:focus {
  color: #ffffff !important;
  font-weight: 900 !important;
}

/* Orari a sinistra più leggibili con intervalli 30 min */
.fc .fc-timegrid-slot-label-cushion {
  font-weight: 600 !important;
  font-size: 12px !important;
  color: #334155 !important;
  font-family: 'Inter', monospace !important;
}
.fc .fc-timegrid-slot-label[data-time*=":00"] .fc-timegrid-slot-label-cushion {
  font-weight: 800 !important;
  font-size: 13px !important;
  color: #0f172a !important;
}
.fc .fc-timegrid-slot-label[data-time*=":30"] .fc-timegrid-slot-label-cushion {
  font-weight: 500 !important;
  font-size: 11px !important;
  color: #64748b !important;
}

/* Responsive settimana su mobile */
@media (max-width: 767px) {
  .fc-timeGridWeek-view .fc-col-header-cell-cushion {
    font-size: 10px !important;
    padding: 4px 2px !important;
  }
  .fc .fc-timegrid-slot-label {
    font-size: 9px !important;
  }
  .fc-timegrid-event {
    font-size: 9px !important;
    padding: 1px 2px !important;
  }
}
</style>
</head>

<body>
        <div id="layoutCalendarioConFiltri" style="display:flex; gap:0; align-items:flex-start; width:100%; position:relative;">
        <div id="calendarWrapper" style="flex:1; min-width:0; width:100%; transition:all 0.32s ease;">
            <div id="stampaA4Container" style="display:none;"></div>
            <div id='calendar'></div>
        </div>
        <!-- SENIOR 2026: Sidebar collassata = calendario allargato 100% - Hover su ⚙ espande - Stampa senza nuova pagina -->
        <div id="sidebarFiltriDestra" class="sidebar-collassata" style="width:0; flex-shrink:0; display:flex; flex-direction:column; gap:6px; background:#ffffff; border:1.5px solid #e2e8f0; border-radius:12px; padding:0; position:absolute; right:0; top:0; box-shadow:0 8px 24px rgba(0,0,0,0.15); transition:width 0.32s cubic-bezier(0.4,0,0.2,1), opacity 0.2s ease, padding 0.2s ease; z-index:20; overflow:hidden; opacity:0; pointer-events:none;">
            <div id="sidebarHeader" onclick="toggleSidebarFiltri()" style="display:flex; align-items:center; justify-content:center; padding:8px 4px; border-bottom:1.5px solid #e2e8f0; cursor:pointer;" title="Clicca per chiudere">
                <span id="sidebarIcona" style="font-size:16px;">⚙️</span>
                <span id="sidebarTitolo" style="display:none; font-weight:800; font-size:11px; color:#1e293b; margin-left:6px; white-space:nowrap;">FILTRI</span>
                <span id="sidebarFreccia" style="display:none; margin-left:auto; font-size:10px; color:#64748b;">✕</span>
            </div>
            <div id="sidebarContent" style="display:none; flex-direction:column; gap:6px; padding:8px;">

                <button type="button" onclick="toggleFiltriCollassabili(); event.stopPropagation();" title="Mostra o nascondi i filtri" style="padding:7px 8px; background:#ffffff; color:#334155; border:1px solid #cbd5e1; border-radius:7px; font-size:11px; font-weight:700; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:5px; width:100%;">
                    <span>🔍</span><span class="btn-text">FILTRI</span><span id="iconaToggleFiltri" style="font-size:9px;">▼</span>
                </button>
                <button type="button" onclick="stampaMeseA4(); event.stopPropagation();" title="Stampa filtrati senza aprire nuova pagina" style="padding:7px 8px; background:#0ea5e9; color:white; border:none; border-radius:7px; font-size:11px; font-weight:700; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:5px; width:100%;">
                    <span>🖨️</span><span class="btn-text">STAMPA FILTRATI</span>
                </button>
                <div style="height:1px; background:#e2e8f0; margin:4px 0;"></div>
                <div id="contenitoreFiltriCollassabile" style="display:none; flex-direction:column; gap:8px;">
                    <div id="filtroTipoBar" style="display:flex; flex-direction:column; gap:4px;">
                        <label style="font-weight:700; font-size:10px; color:#475569; text-transform:uppercase;">🔍 Tipo</label>
                        <select id="filtroTipoSelect" title="Seleziona tipo" style="padding:6px; border-radius:6px; border:1px solid #cbd5e1; font-size:11px; background:white; width:100%;">
                            <option value="">Tutto</option>
                            <option value="scadenze">Scadenze</option>
                            <option value="intervento" selected>Intervento</option>
                            <option value="asset">Asset + Revisione</option>
                        </select>
                    </div>
                    <div id="filtroTecnicoWrap" style="display:flex; flex-direction:column; gap:4px;">
                        <label for="filtroTecnicoSelect" style="font-weight:700; font-size:10px; color:#475569; text-transform:uppercase;">Tecnico</label>
                        <select id="filtroTecnicoSelect" title="Seleziona tecnico" style="padding:6px; border-radius:6px; border:1px solid #cbd5e1; font-size:11px; background:white; width:100%;">
                            <option value="">Tutti</option>
                            <?php foreach ($tecnici as $t): ?>
                                <option value="<?= $t['id'] ?>"><?= esc($t['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="button" onclick="resetFiltroTecnico(); event.stopPropagation();" style="padding:6px 8px; background:#64748b; color:white; border:none; border-radius:6px; font-size:10px; font-weight:600; cursor:pointer; width:100%;">✕ Reset filtri</button>
                    <span id="filtroTecnicoCount" style="font-size:10px; color:#64748b; text-align:center; background:#f8fafc; padding:4px; border-radius:4px; border:1px solid #e2e8f0;"></span>
                </div>
            </div>
        </div>
    </div>

        </div>
    </div>

    <div id="custom-tooltip"></div>
    <!-- SENIOR 2026 ADD: Modale Manuale Calendario - ADDITIVO, non modifica logica esistente -->
    <div id="modalManualeCalendario" class="modal" style="display:none; z-index:10015;" onclick="if(event.target===this) chiudiManualeCalendario()">
        <div class="modal-content" style="max-width:900px; width:95%; max-height:85vh; overflow-y:auto; background:#ffffff; border-radius:12px; border:1.5px solid #cbd5e1; box-shadow:0 20px 50px rgba(0,0,0,0.15);">
            <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #6366f1; padding-bottom:8px; margin-bottom:12px;">
                <h3 id="titoloManualeCalendario" style="margin:0; color:#4338ca; font-size:16px; font-weight:800;">📘 MANUALE CALENDARIO</h3>
                <span class="close" onclick="chiudiManualeCalendario()" style="float:none; font-size:28px; cursor:pointer; color:#64748b; line-height:1;">&times;</span>
            </div>
            <div id="contenutoManualeCalendario" style="font-size:13px; line-height:1.6; color:#334155;">Caricamento manuale...</div>
            <div style="margin-top:16px; padding-top:12px; border-top:1px solid #e2e8f0; text-align:right;">
                <button type="button" onclick="chiudiManualeCalendario()" style="padding:8px 18px; background:#64748b; color:white; border:none; border-radius:6px; font-weight:700; cursor:pointer;">Chiudi</button>
            </div>
        </div>
    </div>

    <!-- SENIOR 2026: Modale Stampa Filtrati con fase di stampa inclusa -->
    <div id="modalStampa" class="modal" style="display:none; z-index:10020;" onclick="if(event.target===this) chiudiModalStampa()">
        <div class="modal-content" style="max-width:1000px; width:95%; max-height:90vh; overflow-y:auto; background:#ffffff; border-radius:12px; border:1.5px solid #0ea5e9; box-shadow:0 20px 50px rgba(0,0,0,0.2);">
            <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #0ea5e9; padding-bottom:10px; margin-bottom:14px; position:sticky; top:0; background:white; z-index:2; gap:12px;">
                <h3 style="margin:0; color:#0c4a6e; font-size:16px; font-weight:800; white-space:nowrap;">🖨️ STAMPA DATI FILTRATI</h3>
                <div style="display:flex; gap:8px; align-items:center; margin-left:auto;">
                    <span id="stampaInfoCount" style="font-size:11px; color:#64748b; white-space:nowrap; margin-right:4px;"></span>
                    <button type="button" onclick="chiudiModalStampa()" style="padding:7px 14px; background:#64748b; color:white; border:none; border-radius:6px; font-weight:700; cursor:pointer; font-size:12px;">Chiudi</button>
                    <button type="button" onclick="eseguiStampaDaModale()" style="padding:7px 16px; background:#0ea5e9; color:white; border:none; border-radius:6px; font-weight:800; cursor:pointer; font-size:12px;">🖨️ Stampa Ora</button>
                    <span class="close" onclick="chiudiModalStampa()" style="font-size:26px; cursor:pointer; color:#64748b; line-height:1; margin-left:4px;">&times;</span>
                </div>
            </div>
            <div id="contenutoStampaModale" style="font-size:12px; line-height:1.5; color:#334155; min-height:200px;">
                Caricamento stampa...
            </div>
        </div>
    </div>

    <datalist id="lista_clienti_search">
        <?php foreach ($clienti as $c): ?>
            <option value="<?= esc($c['ragione_sociale']) ?>" data-id="<?= $c['id'] ?>" data-codice="<?= esc($c['codice'] ?? '') ?>" data-email="<?= esc($c['email'] ?? '') ?>"></option>
        <?php endforeach; ?>
    </datalist>

    <!-- MODALE NUOVO INTERVENTO - CONTIENE LA SEZIONE IMMISSIONE ESISTENTE SENZA MODIFICHE DI LAYOUT -->
    
    <div id="modalNuovoIntervento" class="modal-nuovo-overlay" onclick="if(event.target==this) chiudiNuovoIntervento()">
        <div class="modal-nuovo-content" style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 35%, #f8fcff 70%, #ffffff 100%);width:98%;max-width:1120px;border-radius:16px;border:1.5px solid #bae6fd;box-shadow:0 20px 50px rgba(14,165,233,0.15), 0 8px 20px rgba(0,0,0,0.08);margin:10px auto;max-height:none;height:auto;overflow:visible;display:block">
            <div class="container-superiore modal-nuovo-inner" style="background:linear-gradient(180deg, rgba(224,247,255,0.9) 0%, rgba(240,249,255,0.8) 40%, rgba(248,252,255,0.6) 100%);padding:18px;overflow:visible;overflow-x:hidden;display:block;border-radius:12px">

                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);padding:12px 14px;border-radius:10px;border:1.5px solid #7dd3fc">
                    <h2 style="margin:0;color:#0c4a6e;font-size:16px;font-weight:800;display:flex;align-items:center;gap:8px"><span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px"></span> Registra Intervento - Revisione Asset <span id="modalRevisioneBadge" style="display:none;font-size:11px;background:#fef9c3;border:1px solid #facc15;color:#854d0e;padding:2px 8px;border-radius:999px;font-weight:800">REVISIONE</span></h2>
                    <span class="close-nuovo" onclick="chiudiNuovoIntervento()" style="margin-left:8px;font-size:28px;cursor:pointer;line-height:1">&times;</span>
                </div>

                <form action="calendario.php?<?= esc($_SERVER['QUERY_STRING']) ?>" method="POST" enctype="multipart/form-data" id="form_nuovo">
                    <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
                    <input type="hidden" name="azione" id="main_azione" value="inserimento">
                    <input type="hidden" name="id_intervento" id="main_id_intervento" value="">
                    <input type="hidden" id="scansione_base64_nuovo" name="scansione_base64">
                    <input type="hidden" name="cliente_id" id="main_cliente_hidden_copy" value="">

                    <!-- RIGA 1: Data accattivante + Cliente -->
                    <div style="display:grid;grid-template-columns:260px 1fr;gap:14px;margin-bottom:14px;background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);padding:14px;border-radius:12px;border:1.5px solid #bae6fd">
                        <div style="background:white;border:2px solid #0ea5e9;border-radius:12px;padding:10px 12px;box-shadow:0 4px 12px rgba(14,165,233,.15);position:relative;overflow:hidden">
                            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg, #0ea5e9, #06b6d4, #22d3ee)"></div>
                            <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#0c4a6e;text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px"><span style="background:linear-gradient(135deg, #0ea5e9, #06b6d4);color:white;width:20px;height:20px;border-radius:6px;display:grid;place-items:center;font-size:12px">📅</span> Data intervento</label>
                            <input type="datetime-local" name="data_intervento" id="main_data_intervento" value="<?= esc($prefill_data) ?>" required style="width:100%;height:44px;background:linear-gradient(180deg, #f8fcff 0%, #ffffff 100%);border:1.5px solid #7dd3fc;border-radius:8px;padding:0 12px;font-weight:700;color:#0c4a6e;font-size:14px;box-shadow:inset 0 1px 3px rgba(0,0,0,.06);transition:all .2s" onfocus="this.style.borderColor='#0ea5e9';this.style.boxShadow='0 0 0 3px rgba(14,165,233,.15), inset 0 1px 3px rgba(0,0,0,.06)'" onblur="this.style.borderColor='#7dd3fc';this.style.boxShadow='inset 0 1px 3px rgba(0,0,0,.06)'">
                            <div style="margin-top:6px;font-size:10px;color:#0369a1;font-weight:600;display:flex;align-items:center;gap:4px"><span style="width:6px;height:6px;background:#22c55e;border-radius:50%;display:inline-block"></span> Data da calendario/revisione</div>
                        </div>
                        <div>
                            <label>Cliente / Asset revisione</label>
                            <div style="position: relative; width: 100%;">
                                <input type="text" id="main_cliente_search" list="lista_clienti_search" placeholder="Cerca cliente..." autocomplete="off" oninput="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" onchange="sincronizzaIdCliente('main_cliente_search', 'main_cliente')" required style="width: 100%; padding-right: 35px; box-sizing: border-box; height:44px;background:white;border:1.5px solid #bae6fd;border-radius:8px;font-weight:600">
                                <button type="button" onclick="pulisciCliente('main_cliente_search', 'main_cliente')" title="Pulisci" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #dc3545; cursor: pointer; font-weight: bold; font-size: 14px; padding: 0; width: auto;">✕</button>
                            </div>
                            <input type="hidden" name="cliente_id" id="main_cliente" value="<?= esc($prefill_cliente) ?>">
                            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center">
                                <button type="button" class="btn-scadenze" onclick="apriModalScadenze('main_cliente')" style="background:#e0f7ff;border:1px solid #7dd3fc;color:#0c4a6e;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:700">Scad</button>
                                <span id="main_asset_badge" style="font-size:11px;background:#fef9c3;border:1.5px solid #facc15;padding:4px 10px;border-radius:999px;font-weight:800;color:#854d0e;display:none"></span>
                            </div>
                        </div>
                    </div>

                    <!-- RIGA 2: Accettatore, Tecnico, Servizio, Modalità, Stato -->
                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr 1fr;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ffffff 0%, #f0f9ff 100%);padding:14px;border-radius:12px;border:1.5px solid #7dd3fc;box-shadow:0 2px 8px rgba(14,165,233,.08)">
                        <div><label>Accettatore</label><select name="accettatore" style="height:42px;background:white;border:1.5px solid #bae6fd;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Tecnico *</label><select name="tecnico_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Servizio *</label><select name="servizio_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php $servizio_predefinito = $_GET['id'] ?? 1; foreach ($servizi as $s): $selected = ($s['id'] == $servizio_predefinito) ? 'selected' : ''; ?><option value="<?= $s['id'] ?>" <?= $selected ?>><?= esc($s['nome_servizio']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Modalità *</label><select name="tipo_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="">-- Seleziona --</option><?php $tipo_predefinito = $_GET['tipo_id'] ?? 1; foreach ($tipi as $tipo): $selected = ($tipo['id'] == $tipo_predefinito) ? 'selected' : ''; ?><option value="<?= $tipo['id'] ?>" <?= $selected ?>><?= esc($tipo['tipo']) ?></option><?php endforeach; ?></select></div>
                        <div><label>Stato *</label><select name="stato" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="0">Aperto</option><option value="2">Sospeso</option><option value="1">Risolto</option><option value="3">Annullato</option><option value="4">Rimandato</option><option value="5">Fatturato</option></select></div>
                    </div>

                    <!-- RIGA 3: Box Ore, Costo, Fattura -->
                    <div style="display:grid;grid-template-columns:160px 160px 160px;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ecfeff 0%, #e0f7ff 100%);padding:12px 14px;border-radius:12px;border:1.5px dashed #06b6d4;align-items:end">
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Ore</label><div style="display:flex;align-items:center;gap:8px"><input type="number" id="main_ore" name="ore_da_fatturare" value="0.25" min="0" step="0.25" required oninput="aggiornaDisplayMinuti('main_ore','display_minuti_main')" onchange="aggiornaDisplayMinuti('main_ore','display_minuti_main')" style="width:70px;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:center"><span id="display_minuti_main" style="font-size:11px;color:#0056b3;font-weight:800;background:white;border:1px solid #7dd3fc;padding:4px 8px;border-radius:999px">15 min</span></div></div>
                        <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Costo €</label><input type="number" name="costo" value="0.00" min="0" step="0.01" required style="width:100%;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:right"></div>
                        <div style="display:flex;align-items:center;gap:8px;background:white;border:1.5px solid #bae6fd;border-radius:8px;height:42px;padding:0 10px"><input type="checkbox" id="da_fatturare" name="da_fatturare" value="1" style="width:20px;height:20px;accent-color:#0ea5e9"><label for="da_fatturare" style="margin:0;cursor:pointer;font-weight:800;font-size:12px;text-transform:uppercase;color:#0c4a6e">Fattura</label></div>
                    </div>

                    <!-- RIGA 4: Asset + Note -->
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
                        <div style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px">
                            <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;justify-content:space-between;margin-bottom:8px"><span> Asset Collegati all'Intervento</span><small id="asset_count_main" style="font-weight:800;color:#0e7490;background:white;padding:2px 8px;border-radius:999px;border:1px solid #bae6fd">0 asset selezionati</small></label>
                            <div id="asset_selector_main" style="max-height:150px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:4px;background:rgba(255,255,255,0.7);border-radius:8px;border:1px dashed #7dd3fc"><small style="color:#6c757d;padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small></div>
                            <div style="margin-top:8px;font-size:10px;color:#0369a1;background:#fff;border:1px solid #bae6fd;border-radius:6px;padding:6px 8px">🔒 Se revisione, asset bloccato e impostato a <b>SI</b>.</div>
                        </div>
                        <div style="background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px;display:flex;flex-direction:column;gap:10px">
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;gap:6px"><span>📝</span> Note da revisione (sola lettura)</label>
                                <textarea id="main_note_readonly" rows="4" readonly style="width:100%;min-height:90px;resize:none;font-size:12px;padding:10px;line-height:1.4;border-radius:8px;font-family:JetBrains Mono,monospace;background:linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);border:1.5px solid #cbd5e1;color:#334155;display:none"></textarea>
                            </div>
                            <div style="display:flex;flex-direction:column;gap:6px">
                                <label style="font-size:12px;font-weight:800;color:#065f46;display:flex;align-items:center;gap:6px"><span>✏️</span> Note intervento / aggiuntive (in coda)</label>
                                <textarea id="main_note" name="note" rows="5" placeholder="Scrivi note intervento... Per revisione, le note extra verranno accodate a quelle readonly..." style="width:100%;min-height:110px;resize:vertical;font-size:13px;padding:10px;line-height:1.5;border-radius:8px;border:1.5px solid #22c55e;background:#f0fdf4;font-family:Inter, sans-serif;color:#14532d;box-shadow:0 1px 3px rgba(34,197,94,.1)"><?= esc($prefill_note) ?></textarea>
                                <div id="main_note_extra_hint" style="font-size:9px;color:#15803d;background:#dcfce7;border:1px solid #86efac;border-radius:4px;padding:4px 6px;display:none">✏️ Queste note verranno aggiunte in coda a quelle readonly al salvataggio</div>
                            </div>
                            <textarea id="main_note_hidden_final" style="display:none"></textarea>
                        </div>
                    </div>

                    <!-- RIGA 5: Allegato + Scanner + Azioni -->
                    <div style="display:flex;gap:10px;margin-bottom:14px;background:white;border:1.5px solid #bae6fd;border-radius:10px;padding:12px;align-items:end;flex-wrap:wrap">
                        <div style="flex:1 1 200px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#0056b3">📎 Allegato (opzionale)</label><input type="file" name="allegato" id="file_allegato_main" accept="image/*,.pdf" style="width:100%;font-size:13px;padding:8px;border:1.5px solid #7dd3fc;border-radius:8px;background:#f8fcff;height:40px"></div>
                        <div style="flex:0 0 140px;display:flex;flex-direction:column;gap:4px"><label style="font-size:11px;font-weight:800;color:#6f42c1">Scanner</label><button type="button" class="btn-scanner" onclick="avviaScansionePC('scansione_base64_nuovo', 'status_scan_nuovo')" style="width:100%;font-size:12px;padding:10px 12px;background:#6f42c1;height:44px;border-radius:6px;font-weight:bold;color:white;border:none;cursor:pointer">Scanner</button><span id="status_scan_nuovo" class="scan-status" style="font-size:10px;color:#28a745;font-weight:bold">✓</span></div>
                        <div style="flex:1 1 100%;display:flex;gap:10px;margin-top:8px">
                            <button type="button" onclick="chiudiNuovoIntervento()" style="flex:0 0 140px;height:44px;font-size:13px;background:#f1f5f9;color:#334155;border:1.5px solid #cbd5e1;border-radius:10px;font-weight:700;cursor:pointer">✕ Annulla</button>
                            <button type="submit" style="flex:1;height:44px;font-size:14px;background:linear-gradient(180deg, #22c55e 0%, #16a34a 100%);color:white;border:none;border-radius:10px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px rgba(34,197,94,0.3)">✓ Salva Intervento</button>
                        </div>
                    </div>

                </form>
            </div>
        </div>
    </div>


    <div id="dettaglioInterventoModal" class="modal">
        <div class="modal-content">
            <span class="close" onclick="chiudiModale('dettaglioInterventoModal')">&times;</span>
            <h3>Dettaglio Intervento</h3>
            
            <label>Data Intervento:</label>
            <div id="det_data" class="detail-field"></div>
            
            <label>Cliente:</label>
            <div id="det_cliente" class="detail-field"></div>
            
            <label>Tecnico:</label>
            <div id="det_tecnico" class="detail-field"></div>
            
            <label>Servizio:</label>
            <div id="det_servizio" class="detail-field"></div>
            
            <label>Tipo Intervento:</label>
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
                <button type="button" onclick="chiudiModale('dettaglioInterventoModal')" style="width: 100%; padding: 10px; cursor: pointer; background: #b2ebf2; border: 1px solid #006064; border-radius: 4px; font-weight: bold;">Chiudi</button>
            </div>
        </div>
    </div>

    <div id="modalScadenze" class="modal" onclick="if(event.target==this) chiudiModalScadenze()">
        <div class="modal-content" style="max-width:900px; width:90%;">
            <span class="close" onclick="chiudiModalScadenze()">&times;</span>
            <h3>Scadenze Cliente</h3>
            <div id="listaScadenze" class="modal-scrollable"></div>
        </div>
    </div>
    <div id="toastContainer"></div>
    <div id="noteTooltip"></div>

    <script>
    const ASSET_ALL = <?= json_encode($asset_all, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
    const ASSET_ALL_TUTTI = <?= json_encode($asset_all_tutti, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;
    let currentScanInputId = null; let currentScanStatusId = null;

    // FUNZIONI MINIMALI DASHBOARD - SENZA ERRORI
    function pulisciCliente(inputId, hiddenId) {
        let el1=document.getElementById(inputId); if(el1) el1.value='';
        let el2=document.getElementById(hiddenId); if(el2) el2.value='';
    }
    function sincronizzaIdCliente(inputId, hiddenId) {
        try {
            let input=document.getElementById(inputId); if(!input) return;
            let valore=input.value.trim().toLowerCase();
            let trovatoId=''; let trovatoCodice='';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { if (opt.value.trim().toLowerCase() === valore) { trovatoId = opt.getAttribute('data-id'); trovatoCodice = opt.getAttribute('data-codice'); } });
            let hidden=document.getElementById(hiddenId); if(hidden) hidden.value=trovatoId;
            if(trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el=document.getElementById('listaScadenze'); if(el) el.innerHTML=html;
                        // SENIOR: se ci sono scadenze (contiene <table>), mostrale subito appena selezionato cliente
                        if(html && html.includes('<table')){
                            let modalScad=document.getElementById('modalScadenze');
                            if(modalScad){ modalScad.style.zIndex='10015'; modalScad.style.display='flex'; modalScad.classList.add('show'); }
                            if(typeof showToast==='function'){ showToast('⚠️ Cliente con scadenze attive','warning',4000); }
                        }
                    })
                    .catch(err => console.error(err));
            }
            if(hiddenId==='main_cliente') {
                setTimeout(() => { try{ let cid=(document.getElementById('main_cliente') && document.getElementById('main_cliente').value)||''; if(typeof caricaAssetPerClienteMain==='function') caricaAssetPerClienteMain(cid, []); }catch(e){} },50);
            }
        } catch(e){ console.error(e); }
    }
    function impostaRicercaClienteDaId(idCliente, inputId, hiddenId) {
        try {
            let trovatoNome=''; let trovatoCodice='';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { if (opt.getAttribute('data-id') == idCliente) { trovatoNome=opt.value; trovatoCodice=opt.getAttribute('data-codice'); } });
            let inp=document.getElementById(inputId); if(inp) inp.value=trovatoNome;
            let hid=document.getElementById(hiddenId); if(hid) hid.value=idCliente;
            if(trovatoCodice) {
                fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                    .then(r => r.text())
                    .then(html => {
                        let el=document.getElementById('listaScadenze'); if(el) el.innerHTML=html;
                        if(html && html.includes('<table')){
                            let modalScad=document.getElementById('modalScadenze');
                            if(modalScad){ modalScad.style.zIndex='10015'; modalScad.style.display='flex'; modalScad.classList.add('show'); }
                        }
                    })
                    .catch(err => console.error(err));
            }
        } catch(e){ console.error(e); }
    }
    function caricaAssetPerClienteMain(clienteId, selectedIds = []) {
        try {
            const container = document.getElementById('asset_selector_main');
            const countEl = document.getElementById('asset_count_main');
            if (!container) return;
            if (!clienteId) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Seleziona prima un cliente per vedere i suoi asset</small>';
                if(countEl) countEl.textContent = '0 asset selezionati';
                return;
            }
            const assets = ASSET_ALL.filter(a => String(a.cliente_id) === String(clienteId));
            if (assets.length === 0) {
                container.innerHTML = '<small style="color:#6c757d; grid-column:1/-1; padding:8px;">Nessun asset disponibile per questo cliente</small>';
                if(countEl) countEl.textContent = '0 asset';
                return;
            }
            const selSet = new Set((selectedIds||[]).map(String));
            let html = '';
            assets.forEach(a => {
                const checked = selSet.has(String(a.id)) ? 'checked' : '';
                const label = (a.descrizione||'').trim() + (a.codice ? ' ['+a.codice+']' : '');
                const marcaModello = [a.marca, a.modello].filter(Boolean).join(' ');
                const matrLine = a.matricola ? `Matr: ${a.matricola}` : '';
                html += `<label style="display:flex; align-items:center; gap:6px; font-size:11px; background:${checked?'#ecfeff':'white'}; border:1px solid ${checked?'#06b6d4':'#e2e8f0'}; border-radius:6px; padding:6px 8px; cursor:pointer;">
                    <input type="checkbox" name="asset_ids[]" value="${a.id}" ${checked} style="width:auto; accent-color:#0e7490;" onchange="aggiornaConteggioAssetMain();">
                    <span><b>${(label||'Asset #'+a.id)}</b><br><small style="color:#64748b;">${marcaModello}</small>${matrLine ? `<br><small style="color:#0e7490; font-weight:600;">${matrLine}</small>` : ''}</span>
                </label>`;
            });
            container.innerHTML = html;
            aggiornaConteggioAssetMain();
        } catch(e){ console.error(e); }
    }
    function aggiornaConteggioAssetMain() {
        try {
            const countEl = document.getElementById('asset_count_main');
            const container = document.getElementById('asset_selector_main');
            if (!container || !countEl) return;
            const checked = container.querySelectorAll('input[type=checkbox]:checked').length;
            countEl.textContent = checked + ' asset selezionat' + (checked===1?'o':'i');
        } catch(e){}
    }
    function formatOreMinuti(ore) {
        ore = parseFloat(ore) || 0; let minutiTot = Math.round(ore * 60); let h = Math.floor(minutiTot / 60); let m = minutiTot % 60;
        if (h === 0 && m === 0) return '0 min'; if (h === 0) return m + ' min'; if (m === 0) return h + 'h = ' + minutiTot + ' min'; return h + 'h ' + m + 'm = ' + minutiTot + ' min';
    }
    function aggiornaDisplayMinuti(inputId, displayId) {
        try { let val = (document.getElementById(inputId) && document.getElementById(inputId).value); let disp = document.getElementById(displayId); if (!disp) return; let ore = parseFloat(val) || 0; if (ore <= 0) { disp.textContent = ''; disp.style.display = 'none'; } else { disp.textContent = formatOreMinuti(ore); disp.style.display = 'inline'; } } catch(e){}
    }
    function apriNuovoIntervento() {
        let overlay = document.getElementById('modalNuovoIntervento');
        if (!overlay) { console.error('modalNuovoIntervento non trovata'); return; }
        overlay.classList.add('show'); overlay.style.display='flex'; overlay.style.alignItems='flex-start'; overlay.style.justifyContent='center'; overlay.style.zIndex='10002'; overlay.style.position='fixed'; overlay.style.inset='0'; overlay.style.overflowY='auto';
        let inner = overlay.querySelector('.container-superiore'); if(inner){ inner.classList.add('attivo'); inner.style.display='block'; }
        document.body.classList.add('modal-open');
    }
    function chiudiNuovoIntervento() {
        let overlay = document.getElementById('modalNuovoIntervento');
        if (!overlay) return;
        overlay.classList.remove('show'); overlay.style.display='none';
        let inner = overlay.querySelector('.container-superiore'); if(inner) inner.classList.remove('attivo');
        document.body.classList.remove('modal-open');
    }
    function apriModalScadenze(idClienteField) {
        try {
            let idCliente = (document.getElementById(idClienteField) && document.getElementById(idClienteField).value);
            if (!idCliente || idCliente <= 0) { alert("Seleziona prima un cliente"); return; }
            let trovatoCodice = '';
            document.querySelectorAll('#lista_clienti_search option').forEach(opt => { if (opt.getAttribute('data-id') == idCliente) { trovatoCodice = opt.getAttribute('data-codice'); } });
            if (!trovatoCodice) { alert("Codice cliente non trovato"); return; }
            let modalScad = document.getElementById('modalScadenze');
            if(modalScad){ modalScad.style.zIndex = '10015'; modalScad.style.display = 'flex'; modalScad.classList.add('show'); }
            let lista=document.getElementById('listaScadenze'); if(lista) lista.innerHTML = '<div style="padding:20px;text-align:center;color:#64748b">Caricamento...</div>';
            fetch('get_scadenze_cliente.php?codice=' + encodeURIComponent(trovatoCodice))
                .then(r => r.text())
                .then(html => { let el=document.getElementById('listaScadenze'); if(el) el.innerHTML = html; })
                .catch(err => console.error(err));
        } catch(e){ console.error(e); }
    }
    function chiudiModalScadenze() { let el=document.getElementById('modalScadenze'); if(el) el.style.display='none'; }
    
    // ===== SENIOR FIX 2026: Toast posizione fissa sempre stessa =====
    function showToast(msg, type='info', duration=3500) {
        try {
            var validTypes = ['success','error','warning','info'];
            if (validTypes.indexOf(type) === -1) type = 'info';
            var container = document.getElementById('toastContainer');
            if (!container) {
                container = document.createElement('div');
                container.id = 'toastContainer';
                container.style.position = 'fixed';
                container.style.top = '20px';
                container.style.right = '20px';
                container.style.zIndex = '10005';
                container.style.display = 'flex';
                container.style.flexDirection = 'column';
                container.style.gap = '12px';
                container.style.pointerEvents = 'none';
                container.style.maxWidth = '420px';
                container.style.width = 'calc(100% - 40px)';
                document.body.appendChild(container);
            } else {
                container.style.position = 'fixed';
                container.style.top = '20px';
                container.style.right = '20px';
                container.style.left = 'auto';
                container.style.bottom = 'auto';
                container.style.zIndex = '10005';
            }
            // SENIOR FIX CHIRURGICO: mostra una sola volta i messaggi toast - rimuovi precedenti
            var toasts = container.querySelectorAll('.toast-prof');
            for (var i=0;i<toasts.length;i++){ 
                try{ toasts[i].remove(); }catch(e){}
            }
            var icons = {success:'✓',error:'✕',warning:'⚠',info:''};
            var titles = {success:'Successo',error:'Errore',warning:'Attenzione',info:'Info'};
            var toast = document.createElement('div');
            toast.className = 'toast-prof toast-' + type;
            toast.setAttribute('role','alert');
            toast.setAttribute('data-msg', String(msg));
            toast.style.pointerEvents = 'auto';
            var safeMsg = String(msg).replace(/</g,'&lt;').replace(/>/g,'&gt;');
            toast.innerHTML = '<div class="toast-icon">' + icons[type] + '</div><div class="toast-content"><div class="toast-title">' + titles[type] + '</div><div class="toast-msg">' + safeMsg + '</div></div><button class="toast-close" aria-label="Chiudi">✕</button><div class="toast-progress" style="animation-duration:' + duration + 'ms"></div>';
            var hideTimeout;
            function dismiss() {
                if (toast.classList.contains('toast-hide')) return;
                toast.classList.add('toast-hide');
                clearTimeout(hideTimeout);
                setTimeout(function(){ if(toast.parentNode) toast.remove(); }, 400);
            }
            toast.querySelector('.toast-close').addEventListener('click', dismiss);
            toast.addEventListener('mouseenter', function(){
                var prog = toast.querySelector('.toast-progress');
                if (prog) prog.style.animationPlayState = 'paused';
                clearTimeout(hideTimeout);
            });
            toast.addEventListener('mouseleave', function(){
                var prog = toast.querySelector('.toast-progress');
                if (prog) prog.style.animationPlayState = 'running';
                hideTimeout = setTimeout(dismiss, 1200);
            });
            container.appendChild(toast);
            requestAnimationFrame(function(){ toast.classList.add('toast-show'); });
            hideTimeout = setTimeout(dismiss, duration);
        } catch(e) {
            console.error('Toast error:', e);
        }
    }



    function avviaScansionePC(inputId, statusId) { try { currentScanInputId=inputId; currentScanStatusId=statusId; if(typeof scanner!=='undefined'){ scanner.scan(displayScannedImage, {"output_settings": [{"type": "return-base64", "format": "jpg"}]}); } else { alert("Scanner non disponibile"); } } catch(e){ console.error(e); } }
    function displayScannedImage(successful, mesg, response) { try { if(successful){ let images = scanner.getScannedImages(response, true, false); if(images && images.length>0){ let el=document.getElementById(currentScanInputId); if(el) el.value=images[0].src; let st=document.getElementById(currentScanStatusId); if(st) st.style.display='inline'; } } } catch(e){} }
    function chiudiModale(id){ let el=document.getElementById(id); if(el) el.style.display='none'; }

    // --- FIX: implementazione mancante apriModaleModificaIntervento ---
    function apriModaleModificaIntervento(props, startStr) {
        try{ let ds = (props && props.data_intervento) ? String(props.data_intervento).substring(0,10) : (startStr ? String(startStr).substring(0,10) : null); if(ds && /^\d{4}-\d{2}-\d{2}$/.test(ds)){ localStorage.setItem('ultimoGiornoLavorato', ds); } }catch(e){}
        console.log('APRI MODIFICA', props, startStr);
        try {
            if (!props) return;
            let azioneEl = document.getElementById('main_azione');
            if (azioneEl) azioneEl.value = 'modifica';
            let idEl = document.getElementById('main_id_intervento');
            if (idEl) idEl.value = props.id || '';

            let h2 = document.querySelector('#modalNuovoIntervento h2');
            if (h2) h2.textContent = 'Modifica Intervento #' + (props.id || '');

            let target = document.querySelector('#modalNuovoIntervento input[name="data_intervento"]');
            if (target) {
                let valRaw = props.data_intervento || startStr || '';
                let val = valRaw;
                if (val.includes(' ')) val = val.replace(' ', 'T');
                if (val.length > 16) val = val.substring(0,16);
                if (val.length === 10) val += 'T09:00';
                target.value = val;
            }

            if (props.cliente_id) {
                let hid = document.getElementById('main_cliente');
                if (hid) hid.value = String(props.cliente_id);
                if (typeof impostaRicercaClienteDaId === 'function') {
                    impostaRicercaClienteDaId(props.cliente_id, 'main_cliente_search', 'main_cliente');
                } else {
                    let search = document.getElementById('main_cliente_search');
                    if (search && props.cliente) search.value = props.cliente;
                }
            }

            let accSel = document.querySelector('#modalNuovoIntervento select[name="accettatore"]');
            if (accSel && props.accettatore) {
                let found = false;
                for (let opt of accSel.options) {
                    if (opt.value.trim().toLowerCase() === String(props.accettatore).trim().toLowerCase()) {
                        accSel.value = opt.value; found = true; break;
                    }
                }
                if (!found) accSel.value = props.accettatore;
            }

            let tecSel = document.querySelector('#modalNuovoIntervento select[name="tecnico_id"]');
            if (tecSel && props.tecnico_id) tecSel.value = String(props.tecnico_id);

            let servSel = document.querySelector('#modalNuovoIntervento select[name="servizio_id"]');
            if (servSel && props.servizio_id) servSel.value = String(props.servizio_id);

            let tipoSel = document.querySelector('#modalNuovoIntervento select[name="tipo_id"]');
            if (tipoSel && props.tipo_id) tipoSel.value = String(props.tipo_id);

            let statoSel = document.querySelector('#modalNuovoIntervento select[name="stato"]');
            if (statoSel && typeof props.risolto !== 'undefined' && props.risolto !== null) statoSel.value = String(props.risolto);

            let oreInput = document.querySelector('#modalNuovoIntervento input[name="ore_da_fatturare"]');
            if (oreInput && typeof props.ore !== 'undefined') {
                oreInput.value = props.ore;
                if (typeof aggiornaDisplayMinuti === 'function') aggiornaDisplayMinuti('main_ore','display_minuti_main');
                else if (typeof formatOreMinuti === 'function') {
                    let disp = document.getElementById('display_minuti_main');
                    if (disp) disp.textContent = formatOreMinuti(props.ore);
                }
            }

            let costoInput = document.querySelector('#modalNuovoIntervento input[name="costo"]');
            if (costoInput && typeof props.costo !== 'undefined') costoInput.value = props.costo;

            let fattCheck = document.getElementById('da_fatturare');
            if (fattCheck) fattCheck.checked = (parseInt(props.da_fatturare) === 1);

                                    let noteArea = document.querySelector('#modalNuovoIntervento textarea[name="note"]');
            if (noteArea) {
                noteArea.value = props.note || '';
                // SENIOR FIX 2026: blocco modifica note esistenti Revisione asset - readonly + campo aggiunta separato - no layout
                try{
                    let oldNote = props.note || '';
                    let lockInfo = document.getElementById('note-lock-info');
                    let newNoteArea = document.getElementById('nuova_nota_aggiunta');
                    let newNoteLabel = document.getElementById('nuova_nota_label');
                    if(lockInfo) lockInfo.style.display = 'none';
                    if(newNoteArea) newNoteArea.style.display = 'none';
                    if(newNoteLabel) newNoteLabel.style.display = 'none';
                    if(oldNote.toLowerCase().includes('revisione asset')){
                        // Blocca modifica esistente: readonly
                        noteArea.dataset.oldNote = oldNote;
                        noteArea.dataset.locked = '1';
                        noteArea.readOnly = true;
                        noteArea.style.background = '#fae8ff';
                        noteArea.style.borderColor = '#c026d3';
                        noteArea.style.borderWidth = '2px';
                        noteArea.style.cursor = 'not-allowed';
                        noteArea.title = 'Note esistenti bloccate per Revisione asset: usa il campo sotto per aggiungere';
                        // Crea info + campo nuova nota
                        if(!document.getElementById('note-lock-info')){
                            let info = document.createElement('div');
                            info.id = 'note-lock-info';
                            info.style.cssText = 'font-size:11px; color:#701a75; background:#fce7f3; border:1px solid #c026d3; padding:8px 10px; border-radius:6px; margin-top:6px; font-weight:600; line-height:1.4;';
                            info.innerHTML = '<strong>Revisione asset:</strong> note esistenti bloccate in sola lettura.<br>Usa il campo verde sotto per aggiungere nuova nota (verra accodata).';
                            noteArea.parentNode.insertBefore(info, noteArea.nextSibling);
                        } else {
                            document.getElementById('note-lock-info').style.display = 'block';
                            document.getElementById('note-lock-info').innerHTML = '<strong>Revisione asset:</strong> note esistenti bloccate in sola lettura.<br>Usa il campo verde sotto per aggiungere nuova nota (verra accodata).';
                        }
                        // Campo nuova nota separato
                        if(!document.getElementById('nuova_nota_aggiunta')){
                            let label = document.createElement('label');
                            label.id = 'nuova_nota_label';
                            label.style.cssText = 'font-size:12px; font-weight:700; color:#065f46; margin-top:10px; display:block;';
                            label.innerHTML = '+ Aggiungi nuova nota (in coda):';
                            let newTa = document.createElement('textarea');
                            newTa.id = 'nuova_nota_aggiunta';
                            newTa.placeholder = 'Scrivi qui la nuova nota da aggiungere... Es: Verificato filtro aria OK - 12/05/2026';
                            newTa.rows = 3;
                            newTa.style.cssText = 'width:100%; min-height:70px; resize:vertical; font-size:13px; padding:10px; line-height:16px; border:2px solid #10b981; border-radius:6px; background:#ecfdf5; margin-top:4px;';
                            // Inserisci dopo info
                            let infoEl = document.getElementById('note-lock-info');
                            infoEl.parentNode.insertBefore(label, infoEl.nextSibling);
                            label.parentNode.insertBefore(newTa, label.nextSibling);
                        } else {
                            document.getElementById('nuova_nota_label').style.display = 'block';
                            document.getElementById('nuova_nota_aggiunta').style.display = 'block';
                            document.getElementById('nuova_nota_aggiunta').value = '';
                        }
                        // Focus sul nuovo campo
                        setTimeout(() => {
                            let nta = document.getElementById('nuova_nota_aggiunta');
                            if(nta) nta.focus();
                        }, 200);
                    } else {
                        // Non è Revisione asset: sblocca
                        delete noteArea.dataset.oldNote;
                        delete noteArea.dataset.locked;
                        noteArea.readOnly = false;
                        noteArea.style.background = '';
                        noteArea.style.borderColor = '';
                        noteArea.style.borderWidth = '';
                        noteArea.style.cursor = '';
                        noteArea.title = '';
                        if(lockInfo) lockInfo.style.display = 'none';
                        if(newNoteArea) {
                            newNoteArea.style.display = 'none';
                            newNoteArea.value = '';
                        }
                        if(newNoteLabel) newNoteLabel.style.display = 'none';
                    }
                }catch(err){ console.warn('blocco note revisione fix', err); }
            }
            // Gestione submit: accoda nuova nota se presente
            try{
                let formNuovo = document.getElementById('form_nuovo');
                if(formNuovo && !formNuovo.dataset.noteHook){
                    formNuovo.dataset.noteHook = '1';
                    formNuovo.addEventListener('submit', function(e){
                        let mainNote = document.querySelector('#modalNuovoIntervento textarea[name="note"]');
                        let newNote = document.getElementById('nuova_nota_aggiunta');
                        if(mainNote && newNote && newNote.value.trim() !== '' && mainNote.dataset.locked === '1'){
                            let old = mainNote.dataset.oldNote || mainNote.value || '';
                            let addition = newNote.value.trim();
                            // Accoda
                            mainNote.readOnly = false;
                            mainNote.value = old + "\n" + addition;
                        }
                    });
                }
            }catch(e){ console.warn('hook submit note', e); }
            
            // SENIOR 2026 FIX BUG: Revisione asset + annullato/risolto deve variare - rimosso blocco, solo info reset - no layout
            try {
                let statoSelCheck = document.querySelector('#modalNuovoIntervento select[name="stato"]');
                let notaVal = (props.note || '').toLowerCase();
                let isRevisioneNote = notaVal.includes('revisione asset');
                if(isRevisioneNote){
                    if(statoSelCheck){
                        // Permette sempre variazione verso 1,3,4,5 per Revisione asset (fix bug segnalato)
                        statoSelCheck.addEventListener('change', function(e){
                            let newVal = this.value;
                            if(['1','3','4','5'].includes(newVal)){
                                if(typeof showToast === 'function') showToast('Revisione asset: stato '+newVal+' -> appuntamento asset azzerato','info',2500);
                            }
                            if(['0','2'].includes(newVal)){
                                if(typeof showToast === 'function') showToast('Revisione asset: stato '+newVal+' -> appuntamento asset SI','info',2500);
                            }
                        });
                        // Feedback visivo leggero senza bloccare
                        statoSelCheck.title = 'Revisione asset: Annullato/Risolto/Rimandato/Fatturato azzera appuntamento, Aperto/Sospeso imposta SI';
                    }
                }
                // Pulizia stili blocco precedenti
                let statoSelNorm = document.querySelector('#modalNuovoIntervento select[name="stato"]');
                if(statoSelNorm && !isRevisioneNote){
                    delete statoSelNorm.dataset.bloccoRevisione;
                    statoSelNorm.style.background = '';
                    statoSelNorm.style.borderColor = '';
                    statoSelNorm.style.color = '';
                    statoSelNorm.title = '';
                }
            } catch(e){ console.warn('fix stato revisione', e); }

            try {
                let cid = props.cliente_id || (document.getElementById('main_cliente') && document.getElementById('main_cliente').value) || '';
                let aids = props.asset_ids || [];
                if (typeof caricaAssetPerClienteMain === 'function') {
                    // piccolo delay per assicurare che il datalist cliente sia sincronizzato
                    setTimeout(() => caricaAssetPerClienteMain(cid, aids), 50);
                }
                // SENIOR 2026: Revisione asset - blocca modifica asset collegati - no layout
                let isRevAssetNote = (props.note || '').toLowerCase().includes('revisione asset');
                if(isRevAssetNote){
                    setTimeout(() => {
                        try{
                            let assetContainer = document.getElementById('asset_selector_main');
                            let assetCount = document.getElementById('asset_count_main');
                            if(assetContainer){
                                let checks = assetContainer.querySelectorAll('input[type=checkbox]');
                                checks.forEach(cb => {
                                    cb.disabled = true;
                                    cb.style.cursor = 'not-allowed';
                                    let label = cb.closest('label');
                                    if(label){
                                        label.style.opacity = '0.6';
                                        label.style.cursor = 'not-allowed';
                                        label.title = 'Asset collegati bloccati per Revisione asset - non modificabili';
                                    }
                                });
                                // Crea info blocco asset se non esiste
                                if(!document.getElementById('asset-lock-info')){
                                    let info = document.createElement('div');
                                    info.id = 'asset-lock-info';
                                    info.style.cssText = 'font-size:11px; color:#701a75; background:#fce7f3; border:1px solid #c026d3; padding:8px 10px; border-radius:6px; margin-top:6px; font-weight:600; line-height:1.4;';
                                    info.innerHTML = '<strong>Revisione asset:</strong> asset collegati bloccati.<br>Non e possibile aggiungere/rimuovere asset per interventi con note Revisione asset.';
                                    assetContainer.parentNode.insertBefore(info, assetContainer.nextSibling);
                                } else {
                                    document.getElementById('asset-lock-info').style.display = 'block';
                                }
                                if(assetCount){
                                    assetCount.innerHTML = (aids.length || 0) + ' asset bloccati (Revisione asset)';
                                    assetCount.style.color = '#701a75';
                                    assetCount.style.fontWeight = '700';
                                }
                            }
                            // Blocca anche ricerca asset se presente
                            let assetSearch = document.querySelector('#modalNuovoIntervento input[placeholder*="asset" i]') || document.getElementById('asset_search_main');
                            if(assetSearch){
                                assetSearch.disabled = true;
                                assetSearch.style.cursor = 'not-allowed';
                                assetSearch.title = 'Ricerca asset bloccata per Revisione asset';
                                assetSearch.style.opacity = '0.6';
                            }
                            if(typeof showToast === 'function'){
                                showToast('Asset collegati bloccati per Revisione asset - non modificabili', 'info', 3000);
                            }
                        }catch(e){ console.warn('blocco asset revisione', e); }
                    }, 150);
                } else {
                    // Sblocca se non è revisione asset
                    setTimeout(() => {
                        try{
                            let assetContainer = document.getElementById('asset_selector_main');
                            if(assetContainer){
                                let checks = assetContainer.querySelectorAll('input[type=checkbox]');
                                checks.forEach(cb => {
                                    cb.disabled = false;
                                    cb.style.cursor = '';
                                    let label = cb.closest('label');
                                    if(label){
                                        label.style.opacity = '';
                                        label.style.cursor = '';
                                        label.title = '';
                                    }
                                });
                                let lockInfo = document.getElementById('asset-lock-info');
                                if(lockInfo) lockInfo.style.display = 'none';
                            }
                            let assetSearch = document.getElementById('asset_search_main');
                            if(assetSearch){
                                assetSearch.disabled = false;
                                assetSearch.style.cursor = '';
                                assetSearch.title = '';
                                assetSearch.style.opacity = '';
                            }
                            let assetCount = document.getElementById('asset_count_main');
                            if(assetCount){
                                assetCount.style.color = '';
                                assetCount.style.fontWeight = '';
                            }
                        }catch(e){}
                    }, 100);
                }
            } catch(e){ console.warn('asset load', e); }
            // SENIOR FIX 2026: abilita stampa/mail se id presente - non modifica layout
            try{
                let currentId = props.id || (document.getElementById('main_id_intervento') && document.getElementById('main_id_intervento').value) || '';
                if(typeof aggiornaStatoPulsantiStampaMail === 'function'){
                    aggiornaStatoPulsantiStampaMail(currentId);
                }
            }catch(e){}

            let overlay = document.getElementById('modalNuovoIntervento');
            if (overlay) {
                overlay.classList.add('show');
                overlay.style.display='flex';
                overlay.style.alignItems='flex-start';
                overlay.style.justifyContent='center';
                overlay.style.position='fixed';
                overlay.style.inset='0';
                overlay.style.zIndex='10002';
                overlay.style.overflowY='auto';
                let inner = overlay.querySelector('.container-superiore');
                if (inner) { inner.classList.add('attivo'); inner.style.display='block'; }
                document.body.classList.add('modal-open');
            }
        } catch(e) {
            console.error('Errore apriModaleModificaIntervento', e);
            alert('Errore apertura modifica: ' + e.message);
        }
    }

    window.apriModaleModificaIntervento = apriModaleModificaIntervento;

    // SENIOR FIX 2026 - STAMPA - abilita stampa se intervento già salvato, non modifica layout/funzionalità
    function getCurrentInterventoId(){
        try{
            let el = document.getElementById('main_id_intervento');
            let v = el ? (el.value||'').trim() : '';
            let n = parseInt(v,10);
            return isNaN(n) ? 0 : n;
        }catch(e){ return 0; }
    }
    function aggiornaStatoPulsantiStampaMail(id){
        try{
            let idNum = parseInt(id,10);
            let hasId = !isNaN(idNum) && idNum > 0;
            let btnStampa = document.getElementById('btnStampaMain');
            let btnMail = document.getElementById('btnMailMain');
            if(btnStampa){
                btnStampa.style.opacity = hasId ? '1' : '0.75';
                btnStampa.style.cursor = hasId ? 'pointer' : 'not-allowed';
                btnStampa.disabled = false;
                btnStampa.title = hasId ? 'Stampa intervento #'+idNum : 'Salva prima l\'intervento per stampare';
            }
            if(btnMail){
                btnMail.style.opacity = hasId ? '1' : '0.75';
                btnMail.style.cursor = hasId ? 'pointer' : 'not-allowed';
                btnMail.disabled = false;
                btnMail.title = hasId ? 'Invia mail intervento #'+idNum : 'Salva prima l\'intervento per inviare mail';
            }
        }catch(e){ console.warn('aggiornaStatoPulsanti', e); }
    }
    function stampaIntervento(id){
        try{
            if(!id || parseInt(id,10) <= 0){
                if(typeof showToast === 'function') showToast('ID intervento mancante per stampa', 'error', 3000);
                return;
            }
            let idNum = parseInt(id,10);
            let usp = new URLSearchParams(window.location.search);
            let dbp = usp.get('db');
            let baseUrl = 'stampa_intervento.php?id=' + encodeURIComponent(idNum);
            if(dbp) baseUrl += '&db=' + encodeURIComponent(dbp);
            let win = window.open(baseUrl, '_blank');
            if(!win){
                stampaContenutoModale();
            }
        }catch(e){
            console.error('stampaIntervento', e);
            stampaContenutoModale();
        }
    }
    function stampaContenutoModale(){
        try{
            let modal = document.getElementById('modalNuovoIntervento');
            if(!modal) { window.print(); return; }
            let contenuto = modal.querySelector('.container-superiore') || modal;
            let html = contenuto.innerHTML;
            let w = window.open('', '_blank', 'width=900,height=700');
            if(!w) { window.print(); return; }
            w.document.write('<html><head><title>Stampa Intervento</title><style>body{font-family:Arial,sans-serif;padding:20px} .fg-finale button{display:none !important} input,select,textarea{border:1px solid #ccc !important} <\/style><\/head><body>' + html + '<script>setTimeout(function(){window.print();},500);<\/script><\/body><\/html>');
            w.document.close();
        }catch(e){
            console.error('stampaContenutoModale', e);
            window.print();
        }
    }
    function handleStampaClick(){
        let id = getCurrentInterventoId();
        if(id > 0){
            stampaIntervento(id);
        } else {
            if(typeof showToast === 'function') showToast('Salva prima l\'intervento per stampare', 'warning', 3000);
        }
    }
    function handleMailClick(){
        let id = getCurrentInterventoId();
        if(id > 0){
            try{
                let usp = new URLSearchParams(window.location.search);
                let dbp = usp.get('db');
                let mailUrl = 'invia_mail_intervento.php?id=' + encodeURIComponent(id);
                if(dbp) mailUrl += '&db=' + encodeURIComponent(dbp);
                let win = window.open(mailUrl, '_blank');
                if(!win){
                    if(typeof showToast === 'function') showToast('Popup bloccato - abilita popup per invio mail', 'warning', 3000);
                }
            }catch(e){
                if(typeof showToast === 'function') showToast('Errore invio mail: '+e.message, 'error', 3000);
            }
        } else {
            if(typeof showToast === 'function') showToast('Salva prima l\'intervento per inviare mail', 'warning', 3000);
        }
    }
    window.getCurrentInterventoId = getCurrentInterventoId;
    window.aggiornaStatoPulsantiStampaMail = aggiornaStatoPulsantiStampaMail;
    window.stampaIntervento = stampaIntervento;
    window.stampaContenutoModale = stampaContenutoModale;
    window.handleStampaClick = handleStampaClick;
    window.handleMailClick = handleMailClick;

    // --- FIX DEFINITIVO: NO RICORSIONE - CLICK GIORNO APRE MODALE DIRETTA ---

function apriNuovoInterventoDaCalendario(dataISO, clienteId = '') {
    console.log('CLICK GIORNO - SENIOR MODALE', dataISO);
    try {
        let azioneEl = document.getElementById('main_azione');
        if(azioneEl) azioneEl.value='inserimento';
        let idEl = document.getElementById('main_id_intervento');
        if(idEl) idEl.value='';
        let h2 = document.querySelector('#modalNuovoIntervento h2');
        if(h2) h2.innerHTML='<span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px"></span> Registra Intervento <span id="modalRevisioneBadge" style="display:none;font-size:11px;background:#fef9c3;border:1px solid #facc15;color:#854d0e;padding:2px 8px;border-radius:999px;font-weight:800">REVISIONE</span>';
        let assetBadge = document.getElementById('main_asset_badge');
        if(assetBadge){ assetBadge.style.display='none'; assetBadge.textContent=''; }
        let badgeRev = document.getElementById('modalRevisioneBadge');
        if(badgeRev) badgeRev.style.display='none';
        let readonlyEl = document.getElementById('main_note_readonly');
        if(readonlyEl){ readonlyEl.style.display='none'; readonlyEl.value=''; }
        let hintExtra = document.getElementById('main_note_extra_hint');
        if(hintExtra) hintExtra.style.display='none';
        let target = document.getElementById('main_data_intervento') || document.querySelector('#modalNuovoIntervento input[name="data_intervento"]');
        if(target){
            let val = dataISO || '';
            if(val.length===10) val+='T09:00';
            else if(val.length>16) val=val.substring(0,16);
            else if(val && !val.includes('T')) val+='T09:00';
            target.value=val;
        }
        if(clienteId){
            let hid=document.getElementById('main_cliente');
            if(hid) hid.value=clienteId;
            if(typeof impostaRicercaClienteDaId==='function') impostaRicercaClienteDaId(clienteId, 'main_cliente_search', 'main_cliente');
        } else {
            let search = document.getElementById('main_cliente_search');
            let hid = document.getElementById('main_cliente');
            if(search) search.value='';
            if(hid) hid.value='';
        }
        let form=document.getElementById('form_nuovo');
        if(form){
            let note=form.querySelector('textarea[name="note"]');
            if(note){ note.value=''; note.placeholder='Scrivi note intervento...'; }
            let ore=form.querySelector('input[name="ore_da_fatturare"]');
            if(ore) ore.value='0.25';
            let costo=form.querySelector('input[name="costo"]');
            if(costo) costo.value='0.00';
            let chk=form.querySelector('input[name="da_fatturare"]');
            if(chk) chk.checked=false;
        }
    } catch(e){ console.warn(e); }
    try{
        if(typeof aggiornaStatoPulsantiStampaMail === 'function'){
            aggiornaStatoPulsantiStampaMail('');
        }
    }catch(e){}
    let overlay=document.getElementById('modalNuovoIntervento');
    if(overlay){
        overlay.classList.add('show');
        overlay.style.display='flex';
        overlay.style.alignItems='flex-start';
        overlay.style.justifyContent='center';
        overlay.style.position='fixed';
        overlay.style.inset='0';
        overlay.style.zIndex='10002';
        overlay.style.overflowY='auto';
        let inner=overlay.querySelector('.container-superiore');
        if(inner){ inner.classList.add('attivo'); inner.style.display='block'; }
        document.body.classList.add('modal-open');
        try{ let cid=(document.getElementById('main_cliente') && document.getElementById('main_cliente').value)||''; if(typeof caricaAssetPerClienteMain==='function') caricaAssetPerClienteMain(cid, []); }catch(e){}
    }
}
window.apriNuovoInterventoDaCalendario = apriNuovoInterventoDaCalendario;
function apriNuovoIntervento(){
    let today = new Date().toISOString().split('T')[0];
    apriNuovoInterventoDaCalendario(today);
}
window.apriNuovoIntervento = apriNuovoIntervento;


      
    // SENIOR 2026: Helper date europea + gestione revisione -> intervento
    function formatDataEU(dateStr){
        if(!dateStr) return '';
        try{
            if(/^\d{2}\/\d{2}\/\d{4}/.test(dateStr)) return dateStr;
            let d = new Date(dateStr);
            if(isNaN(d)) return dateStr;
            return String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();
        }catch(e){ return dateStr; }
    }

    function showConfirmRevisioneIntervento(props, startStr){
        try{
            if(props.appuntamento == 1 || props.appuntamento === true || props.appuntamento === '1'){
                let container = document.getElementById('toastContainer');
                if(!container){ container = document.createElement('div'); container.id='toastContainer'; document.body.appendChild(container); }
                const toast = document.createElement('div');
                toast.className = 'toast-prof toast-info';
                toast.innerHTML = `
                    <div class="toast-icon" style="background:#fef9c3;color:#854d0e;">📅</div>
                    <div class="toast-content">
                        <div class="toast-title" style="color:#854d0e;">Appuntamento SI - già fissato</div>
                        <div class="toast-msg" style="line-height:1.4;">
                            <strong>${String(props.asset_codice||'').replace(/</g,'&lt;')}</strong> ${String((props.asset_descrizione||'').substring(0,60)).replace(/</g,'&lt;')}<br>
                            <span style="font-size:11px;">Cliente: ${String(props.cliente||'N/D').replace(/</g,'&lt;')} • Rev: ${formatDataEU(props.data_revisione_eu||props.data_revisione||startStr)} • <span style="background:#fef9c3;color:#854d0e;border:1px solid #facc15;padding:2px 6px;border-radius:6px;font-weight:800;">GIALLO CHIARO - SI</span></span><br>
                            <span style="font-size:11px;color:#854d0e;font-weight:600;margin-top:4px;display:inline-block;">Non è possibile generare nuovo appuntamento - intervento già creato (SI)</span>
                        </div>
                    </div>
                    <button class="toast-close">✕</button>
                    <div class="toast-progress" style="animation-duration:6000ms;background:#facc15;"></div>
                `;
                let hideTimeout;
                function dismiss(){ if(toast.classList.contains('toast-hide')) return; toast.classList.add('toast-hide'); clearTimeout(hideTimeout); setTimeout(()=>{ if(toast.parentNode) toast.remove(); }, 400); }
                toast.querySelector('.toast-close').addEventListener('click', dismiss);
                container.appendChild(toast);
                hideTimeout = setTimeout(dismiss, 6000);
                return;
            }
            let container = document.getElementById('toastContainer');
            if(!container){ container = document.createElement('div'); container.id='toastContainer'; document.body.appendChild(container); }
            const toast = document.createElement('div');
            toast.className = 'toast-prof toast-warning';
            toast.setAttribute('role','alert');
            const codice = props.asset_codice || '';
            const descr = props.asset_descrizione || props.cliente || '';
            const cliente = props.cliente || 'N/D';
            const dataRevEU = formatDataEU(props.data_revisione_eu||props.data_revisione||startStr);
            const garanziaEU = formatDataEU(props.garanzia_eu||props.garanzia||'');
            const periodicita = props.periodicita ? props.periodicita+' mesi' : '';
            toast.innerHTML = `
                <div class="toast-icon" style="background:#fce7f3;color:#701a75;"></div>
                <div class="toast-content">
                    <div class="toast-title">Inserire come intervento?</div>
                    <div class="toast-msg" style="line-height:1.4;">
                        <strong>${String(codice).replace(/</g,'&lt;')}</strong> ${String(descr).replace(/</g,'&lt;').substring(0,60)}<br>
                        <span style="font-size:11px;opacity:0.85;">Cliente: ${String(cliente).replace(/</g,'&lt;')} • Rev: ${String(dataRevEU).replace(/</g,'&lt;')} ${garanziaEU ? '• Gar: '+String(garanziaEU).replace(/</g,'&lt;') : ''} ${periodicita ? '• Per: '+periodicita : ''}</span><br>
                        <span style="font-size:11px;color:#701a75;font-weight:600;margin-top:4px;display:inline-block;">Vuoi creare intervento? Appuntamento verrà impostato a SI (giallo chiaro)</span>
                    </div>
                    <div style="margin-top:12px;display:flex;gap:8px;">
                        <button class="btn-toast-si" style="background:#d97706;color:#fff;border:none;padding:7px 16px;border-radius:8px;font-weight:700;cursor:pointer;">✓ SI</button>
                        <button class="btn-toast-no" style="background:#fff;border:1.5px solid #e2e8f0;color:#334155;padding:7px 14px;border-radius:8px;font-weight:600;cursor:pointer;">✕ NO</button>
                    </div>
                </div>
                <button class="toast-close" aria-label="Chiudi">✕</button>
                <div class="toast-progress" style="animation-duration:15000ms;background:#d97706;"></div>
            `;
            let hideTimeout;
            function dismiss(){ if(toast.classList.contains('toast-hide')) return; toast.classList.add('toast-hide'); clearTimeout(hideTimeout); setTimeout(()=>{ if(toast.parentNode) toast.remove(); }, 400); }
            toast.querySelector('.toast-close').addEventListener('click', dismiss);
            toast.querySelector('.btn-toast-no').addEventListener('click', ()=>{ dismiss(); showToast('Operazione annullata', 'info', 2000); });
            toast.querySelector('.btn-toast-si').addEventListener('click', ()=>{ dismiss(); apriNuovoInterventoDaRevisione(props, startStr); });
            toast.addEventListener('mouseenter', ()=>{ const prog = toast.querySelector('.toast-progress'); if(prog) prog.style.animationPlayState='paused'; clearTimeout(hideTimeout); });
            toast.addEventListener('mouseleave', ()=>{ const prog = toast.querySelector('.toast-progress'); if(prog) prog.style.animationPlayState='running'; hideTimeout = setTimeout(dismiss, 2000); });
            container.appendChild(toast);
            hideTimeout = setTimeout(dismiss, 15000);
        }catch(e){
            console.error('Confirm toast error', e);
            if(confirm('Vuoi inserire questa revisione come intervento?')){
                apriNuovoInterventoDaRevisione(props, startStr);
            }
        }
    }

    function apriNuovoInterventoDaRevisione(props, startStr){
        try{
            console.log('APRI DA REVISIONE - SENIOR MODALE UGUALE A asset.php', props);
            if(props.appuntamento == 1 || props.appuntamento === true || props.appuntamento === '1'){
                showToast(' Appuntamento già SI per '+ (props.asset_codice||'asset') +' - giallo chiaro', 'error', 4000);
                return;
            }
            let dataISO = props.data_revisione || props.data_intervento || startStr || '';
            let clienteId = props.cliente_id ? String(props.cliente_id) : '';
            let noteLines = [];
            noteLines.push('Intervento generato da garanzia/revisione asset');
            noteLines.push('Revisione asset: ' + (props.asset_codice||'') + ' - ' + (props.asset_descrizione||props.descrizione||''));
            noteLines.push('Cliente: ' + (props.cliente||''));
            noteLines.push('Data revisione: ' + formatDataEU(props.data_revisione_eu||props.data_revisione||startStr) + (props.garanzia ? ' - Garanzia: '+formatDataEU(props.garanzia_eu||props.garanzia) : ''));
            noteLines.push('Periodicità: ' + (props.periodicita ? props.periodicita+' mesi' : 'N/D'));
            if(props.asset_marca || props.asset_modello){
                let mm = ((props.asset_marca||'') + ' ' + (props.asset_modello||'')).trim();
                if(mm) noteLines.push('Marca/Modello: ' + mm);
            }
            if(props.link) noteLines.push('Link: ' + props.link);
            if(props.asset_id) noteLines.push('Asset ID: #' + props.asset_id);
            noteLines.push('Appuntamento verrà impostato a SI (giallo chiaro)');
            let noteText = noteLines.join('\n');

            apriNuovoInterventoDaCalendario(dataISO, clienteId);

            setTimeout(()=>{
                try{
                    let badgeRev = document.getElementById('modalRevisioneBadge');
                    if(badgeRev){ badgeRev.style.display='inline-flex'; badgeRev.textContent='REVISIONE '+ (props.asset_codice||''); }
                    let assetBadge = document.getElementById('main_asset_badge');
                    if(assetBadge){
                        assetBadge.style.display='inline-flex';
                        assetBadge.textContent = (props.asset_codice||'') + ' - ' + ((props.asset_descrizione||'').substring(0,40));
                    }
                    let dataInput = document.getElementById('main_data_intervento');
                    if(dataInput){
                        let val = dataISO || '';
                        if(val.length===10) val+='T09:00';
                        else if(val.length>16) val=val.substring(0,16);
                        else if(val && !val.includes('T')) val+='T09:00';
                        dataInput.value=val;
                    }
                    let readonlyEl = document.getElementById('main_note_readonly');
                    let extraEl = document.getElementById('main_note');
                    let hintExtra = document.getElementById('main_note_extra_hint');
                    if(readonlyEl){
                        readonlyEl.style.display='block';
                        readonlyEl.value = noteText;
                    }
                    if(extraEl){
                        extraEl.value = '';
                        extraEl.placeholder = 'Aggiungi note extra che verranno accodate a quelle di revisione...';
                        if(!extraEl.dataset.listenerAttached){
                            extraEl.addEventListener('input', function(){
                                let hiddenFinal = document.getElementById('main_note_hidden_final');
                                if(hiddenFinal){
                                    let base = readonlyEl ? readonlyEl.value : '';
                                    let extra = extraEl.value.trim();
                                    let finale = base;
                                    if(extra!==''){
                                        finale = base + '\n\n--- Note aggiuntive ---\n' + extra;
                                    }
                                    hiddenFinal.value = finale;
                                }
                            });
                            extraEl.dataset.listenerAttached='1';
                        }
                    }
                    if(hintExtra) hintExtra.style.display='block';
                    if(props.asset_id && clienteId){
                        if(typeof caricaAssetPerClienteMain === 'function'){
                            caricaAssetPerClienteMain(clienteId, [parseInt(props.asset_id)]);
                            setTimeout(()=>{
                                let container = document.getElementById('asset_selector_main');
                                if(container){
                                    container.querySelectorAll('label').forEach(lbl=>{
                                        let cb = lbl.querySelector('input[type=checkbox]');
                                        if(!cb) return;
                                        let isThis = String(cb.value) === String(props.asset_id);
                                        if(isThis){
                                            lbl.style.background='linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%)';
                                            lbl.style.borderColor='#7dd3fc';
                                            lbl.style.opacity='1';
                                            lbl.style.pointerEvents='none';
                                            if(!lbl.querySelector('.badge-selezionato')){
                                                let badge = document.createElement('span');
                                                badge.className='badge-selezionato';
                                                badge.textContent='SELEZIONATO';
                                                badge.style.cssText='background:#0ea5e9;color:white;padding:1px 6px;border-radius:999px;font-size:9px;font-weight:800;margin-left:4px;';
                                                (lbl.querySelector('span') && lbl.querySelector('span').appendChild(badge));
                                            }
                                        } else {
                                            lbl.style.opacity='0.55';
                                            lbl.style.pointerEvents='none';
                                            if(cb) cb.disabled=true;
                                        }
                                    });
                                }
                            }, 200);
                        }
                    }
                    let oreInput = document.getElementById('main_ore');
                    if(oreInput){ oreInput.value='1'; aggiornaDisplayMinuti('main_ore','display_minuti_main'); }
                    showToast('Intervento revisione pre-compilato: '+ (props.asset_codice||'') +' - Modale uguale a asset.php', 'success', 5000);
                    let form = document.getElementById('form_nuovo');
                    if(form && !form.dataset.revisioneHook){
                        form.addEventListener('submit', function(e){
                            let readonlyEl = document.getElementById('main_note_readonly');
                            let extraEl = document.getElementById('main_note');
                            if(readonlyEl && readonlyEl.style.display!=='none' && readonlyEl.value){
                                let base = readonlyEl.value;
                                let extra = extraEl ? extraEl.value.trim() : '';
                                let finale = base;
                                if(extra!==''){
                                    finale = base + '\n\n--- Note aggiuntive ---\n' + extra;
                                }
                                if(extraEl) extraEl.value = finale;
                            }
                        });
                        form.dataset.revisioneHook='1';
                    }
                }catch(e){ console.warn('popola note revisione senior', e); }
            }, 350);
        }catch(e){
            console.error('apriNuovoInterventoDaRevisione error', e);
            showToast('Errore apertura intervento da revisione: '+e.message, 'error', 4000);
        }
    }




document.addEventListener('DOMContentLoaded', function() {
        function getVistaPreferita() {
            try{
                var saved = localStorage.getItem('vistaCalendarioPref');
                if(saved && (saved==='timeGridWeek' || saved==='dayGridMonth' || saved==='listMonth')) return saved;
            }catch(e){}
            return window.innerWidth <= 768 ? 'listMonth' : 'dayGridMonth';
        }
        function getDataIniziale() {
            try{
                var usp = new URLSearchParams(window.location.search);
                var data = usp.get('data');
                if(data && /^\d{4}-\d{2}-\d{2}$/.test(data)){
                    return data;
                }
                var lastDate = localStorage.getItem('ultimoGiornoLavorato');
                if(lastDate && /^\d{4}-\d{2}-\d{2}$/.test(lastDate)){
                    return lastDate;
                }
            }catch(e){}
            return null;
        }
        function fnPortaAIOggi() {
          if (window.innerWidth <= 768) {
              let targetStr = null;
              try{
                  let usp = new URLSearchParams(window.location.search);
                  targetStr = usp.get('data');
                  if(!targetStr){
                      targetStr = localStorage.getItem('ultimoGiornoLavorato');
                  }
              }catch(e){}
              if(!targetStr){
                  let oggi = new Date();
                  let y = oggi.getFullYear(); let m = String(oggi.getMonth() + 1).padStart(2, '0'); let d = String(oggi.getDate()).padStart(2, '0');
                  targetStr = `${y}-${m}-${d}`;
              }
              let elementoTarget = document.querySelector(`[data-date="${targetStr}"]`);
              if (elementoTarget) {
                  let headerOffset = 80;
                  let elementPosition = elementoTarget.getBoundingClientRect().top;
                  let offsetPosition = elementPosition + window.pageYOffset - headerOffset;
                  window.scrollTo({ top: offsetPosition, behavior: 'smooth' });
              }
          }
        }
        function getDataIniziale() {
            try{
                var usp = new URLSearchParams(window.location.search);
                var data = usp.get('data');
                if(data && /^\d{4}-\d{2}-\d{2}$/.test(data)){
                    return data;
                }
                var lastDate = localStorage.getItem('ultimoGiornoLavorato');
                if(lastDate && /^\d{4}-\d{2}-\d{2}$/.test(lastDate)){
                    return lastDate;
                }
            }catch(e){}
            return null;
        }
        var calendarEl = document.getElementById('calendar');
        if(!calendarEl){ console.error('calendar non trovato'); return; }
        var calendar = new FullCalendar.Calendar(calendarEl, {
          initialView: getVistaPreferita(), 
          initialDate: getDataIniziale() || undefined,
          locale: 'it',
          headerToolbar: { left: 'prev,next today', center: 'title', right: 'manualeCalendario,dayGridMonth,timeGridWeek,listMonth sidebarToggle' },
          customButtons: { 
            manualeCalendario: { text: 'Manuale', hint: 'Manuale calendario', click: function(){ if(window.apriManualeCalendario) window.apriManualeCalendario(); } },
            sidebarToggle: { text: '⚙️', hint: 'Apri/chiudi filtri', click: function(){ if(window.toggleSidebarFiltri) window.toggleSidebarFiltri(); } } },
                    buttonText: { today: 'Oggi', month: 'Mese', week: 'Settimana', list: 'Lista' },
          views: {
            timeGridWeek: {
              buttonText: 'Settimana',
              slotMinTime: '08:00:00',
              slotMaxTime: '22:00:00',
              slotDuration: '00:30:00',
              snapDuration: '00:30:00',
              slotLabelInterval: '00:30:00',
              slotLabelFormat: { hour: '2-digit', minute: '2-digit', hour12: false },
              allDaySlot: false,
              nowIndicator: true,
              scrollTime: '08:00:00',
              dayHeaderFormat: { weekday: 'short', day: 'numeric', month: 'short' }
            },
            dayGridMonth: { buttonText: 'Mese' },
            listMonth: { buttonText: 'Lista' }
          },
          snapDuration: '00:30:00',
          editable: true,
          droppable: true,
          eventStartEditable: true,
          eventDurationEditable: false,
          dragRevertDuration: 250,
          datesSet: function(info){ try{ localStorage.setItem('vistaCalendarioPref', info.view.type); }catch(e){} try{ var curDate = null; try{ curDate = info.view.calendar ? info.view.calendar.getDate() : null; }catch(e){} if(!curDate) curDate = info.view.currentStart || info.start; if(curDate){ var d = new Date(curDate); var ds = d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); localStorage.setItem('ultimoGiornoLavorato', ds); } }catch(e){} setTimeout(fnPortaAIOggi,150); setTimeout(posizionaFiltroTecnico,100); },
          events: function(fetchInfo, successCallback, failureCallback) {
              let baseEvents = <?php echo json_encode($eventi, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
              let filtroTecnico = (document.getElementById('filtroTecnicoSelect') && document.getElementById('filtroTecnicoSelect').value) || '';
              let filtroTipo = (document.getElementById('filtroTipoSelect') && document.getElementById('filtroTipoSelect').value) || '';
              // SENIOR 2026: Filtri Tutto / Scadenze / Intervento / Asset
              if(filtroTipo || filtroTecnico){
                  baseEvents = baseEvents.filter(ev => {
                      let p = ev.extendedProps || {};
                      // --- FILTRO TIPO ---
                      if(filtroTipo === 'scadenze'){
                          // solo scadenze scacli.xls
                          if(!p.isScadenza) return false;
                      } else if(filtroTipo === 'intervento'){
                          // intervento: tutti gli interventi (esclude scadenze e scadenze asset)
                          if(p.isScadenza) return false;
                          if(p.isRevisione) return false;
                      } else if(filtroTipo === 'asset'){
                          // SENIOR REGOLA PERMANENTE 2: SOLO asset + SOLO interventi con note contiene revisione asset - DA RICORDARE PER FUTURE MODIFICHE
                          let isAsset = !!p.isRevisione;
                          let note = (p.note || '').toString().toLowerCase();
                          let isInterventoRevisioneAsset = note.includes('revisione asset');
                          if(isAsset) return true;
                          if(isInterventoRevisioneAsset) return true;
                          return false;
                      }
                      // --- FILTRO TECNICO affiancato a etichetta Tecnico ---
                      if(filtroTecnico){
                          // Per filtri scadenze/asset, tecnico non filtra scadenze
                          if(filtroTipo === 'scadenze' || filtroTipo === 'asset'){
                              if(p.isScadenza || p.isRevisione) return true;
                          } else {
                              if(p.isRevisione) return true;
                              if(p.isScadenza) return true;
                          }
                          return String(p.tecnico_id) === String(filtroTecnico);
                      }
                      return true;
                  });
              }
              let extendedEvents = [...baseEvents];
              let viewType = this.view ? this.view.type : getVistaPreferita();
              if (viewType === 'listMonth') {
                  let current = new Date(fetchInfo.start); let end = new Date(fetchInfo.end);
                  while (current < end) {
                      let y = current.getFullYear(); let m = String(current.getMonth() + 1).padStart(2, '0'); let d = String(current.getDate()).padStart(2, '0');
                      let dateStr = `${y}-${m}-${d}`;
                      extendedEvents.push({ title: '+ Nuovo Intervento', start: dateStr, allDay: true, extendedProps: { isPlaceholder: true }, editable: false });
                      current.setDate(current.getDate() + 1);
                  }
              }
              successCallback(extendedEvents);
              setTimeout(()=>{ let cnt=document.getElementById('filtroTecnicoCount'); if(cnt) cnt.textContent = filtroTecnico ? `${extendedEvents.filter(e=>!(e.extendedProps && e.extendedProps.isPlaceholder)).length} filtrati` : `${baseEvents.length} tot`; },100);
          },
          eventDidMount: function(arg){
              let p = arg.event.extendedProps || {};
              let note = (p.note || '').toString().toLowerCase();
              let isRevisioneAsset = note.includes('revisione asset');
              if(p.isScadenza){
                  arg.el.style.borderRadius = '10px';
                  arg.el.style.overflow = 'hidden';
                  arg.el.setAttribute('data-is-scadenza','1');
                  arg.el.classList.add('scadenza-event');
              }
              if(p.isRevisione || isRevisioneAsset){
                  arg.el.style.borderRadius = '10px';
                  arg.el.style.overflow = 'hidden';
                  arg.el.classList.add('revisione-asset');
                  arg.el.setAttribute('data-revisione-asset','1');
              }
          },
          eventMouseEnter: function(arg) {
              if (arg.event.extendedProps.isPlaceholder) return;
              // SENIOR 2026: non aprire tooltip mai sul giorno dell'evento cliccato
              try{
                  const clickedDay = window.lastClickedEventDay || '';
                  const thisDay = (arg.event.startStr || '').split('T')[0];
                  if(clickedDay && thisDay && clickedDay === thisDay){
                      // Se è lo stesso giorno del click, non mostrare tooltip o posiziona lontano
                      if(window.tooltipBlockedUntil && Date.now() < window.tooltipBlockedUntil){
                          return;
                      }
                  }
              }catch(e){}
              let props = arg.event.extendedProps;
              let tooltip = document.getElementById('custom-tooltip');
              if (!tooltip) { tooltip = document.createElement('div'); tooltip.id = 'custom-tooltip'; document.body.appendChild(tooltip); }
              // Posizionamento smart per non coprire giorno cliccato
              function posizionaTooltipSmart(el){
                  try{
                      const rect = el.getBoundingClientRect();
                      const tooltipW = 380;
                      const tooltipH = tooltip.offsetHeight || 200;
                      let left, top;
                      // Se elemento è a sinistra, metti tooltip a destra, altrimenti a sinistra
                      if(rect.left < window.innerWidth/2){
                          left = rect.right + 12;
                          top = rect.top - 10;
                          tooltip.classList.remove('tooltip-left');
                          tooltip.classList.add('tooltip-right');
                      }else{
                          left = rect.left - tooltipW - 12;
                          top = rect.top - 10;
                          tooltip.classList.remove('tooltip-right');
                          tooltip.classList.add('tooltip-left');
                      }
                      // Evita overflow verticale
                      if(top + tooltipH > window.innerHeight - 20){
                          top = window.innerHeight - tooltipH - 20;
                      }
                      if(top < 70) top = 80;
                      // Evita che tooltip cada sul giorno cliccato: se left è dentro la cella giorno, spostalo fuori
                      const clickedDayEl = window.lastClickedDayElement;
                      if(clickedDayEl){
                          const dayRect = clickedDayEl.getBoundingClientRect();
                          if(left > dayRect.left && left < dayRect.right && top > dayRect.top && top < dayRect.bottom){
                              left = dayRect.right + 15;
                          }
                      }
                      tooltip.style.left = left + 'px';
                      tooltip.style.top = top + 'px';
                      tooltip.style.right = 'auto';
                      tooltip.style.transform = 'none';
                  }catch(e){
                      tooltip.style.left = '20px';
                      tooltip.style.top = '80px';
                      tooltip.style.right = 'auto';
                      tooltip.style.transform = 'none';
                  }
              }
              // SENIOR 2026: Scadenze - tooltip cliccabile
              if (props.isScadenza) {
                  const isPast = props.isPast == true || props.isPast == 1;
                  const bgHeader = isPast ? 'linear-gradient(135deg,#dc2626 0%,#991b1b 100%)' : 'linear-gradient(135deg,#16a34a 0%,#15803d 100%)';
                  const statusBadge = isPast ? '<span style="background:#dc2626;color:white;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">🔴 SCADUTA</span>' : '<span style="background:#16a34a;color:white;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">🟢 FUTURA</span>';
                  const totaleEuro = props.totale_formattato || (props.totale ? '€ ' + props.totale : '€ 0,00');
                  window._lastScadenzaProps = props;
                  let mailHtml = '<span style="color:#991b1b;font-style:italic;">N/D</span>';
                  if(props.mail && props.mail.trim()){
                      const mails = props.mail.split(';').map(function(m){return m.trim();}).filter(function(m){return m.includes('@');});
                      if(mails.length>0){
                          mailHtml = mails.map(function(m){ return '<a href="javascript:void(0)" class="mail-scadenza-link" data-mail="'+m.replace(/"/g,'&quot;')+'" onclick="event.preventDefault(); event.stopPropagation(); if(window.apriMailSoloIndirizzo) window.apriMailSoloIndirizzo(this.dataset.mail); return false;">📧 '+m+'</a>'; }).join(' ');
                      }
                  }
                  tooltip.classList.add('scadenza-tooltip');
                  tooltip.style.pointerEvents = 'auto';
                  tooltip.style.borderRadius = '12px';
                  tooltip.innerHTML = '<div style="font-weight:bold;margin-bottom:6px;border-bottom:2px solid '+(isPast ? '#dc2626' : '#16a34a')+';padding-bottom:6px;font-size:14px;color:white;background:'+bgHeader+';border-radius:12px 12px 0 0;padding:10px;margin:-16px -16px 10px -16px;">💰 Scadenza '+(isPast?'Scaduta':'Futura')+' - '+(props.datasca_eu||'')+'</div><div><strong>Stato:</strong> '+statusBadge+'</div><div><strong>CODICE:</strong> '+(props.codice||'N/D')+'</div><div><strong>CLIENTE:</strong> '+(props.cliente||'N/D')+'</div><div><strong>DATASCA:</strong> '+(props.datasca_eu||'N/D')+'</div><div><strong>TOTALE:</strong> '+totaleEuro+'</div><div style="margin-top:8px;"><strong>MAIL:</strong><br><span style="display:inline-flex;flex-wrap:wrap;gap:6px;margin-top:4px;">'+mailHtml+'</span></div><div style="margin-top:12px;display:flex;gap:8px;"><button type="button" onclick="event.preventDefault(); event.stopPropagation(); if(window.inviaMailScadenzaCliente) window.inviaMailScadenzaCliente(window._lastScadenzaProps); return false;" style="flex:1;background:#2563eb;color:white;border:none;border-radius:8px;padding:10px 12px;font-weight:800;cursor:pointer;">📧 Invia Mail</button><button type="button" onclick="let tt=document.getElementById(\'custom-tooltip\'); if(tt) tt.style.display=\'none\'; return false;" style="background:#f1f5f9;border:1.5px solid #cbd5e1;border-radius:8px;padding:10px 12px;font-weight:700;cursor:pointer;">✕</button></div>';
                  tooltip.style.display='block';
                  tooltip.style.background=isPast?'#fef2f2':'#f0fdf4';
                  tooltip.style.borderColor=isPast?'#dc2626':'#16a34a';
                  tooltip.onmouseenter=function(){ clearTimeout(window._tooltipHideTimer); };
                  tooltip.onmouseleave=function(){ this.style.display='none'; };
                  posizionaTooltipSmart(arg.el);
                  return;
              }
              // SENIOR 2026: Tooltip revisione con SI/NO + EU + giallo chiaro/scuro
              if (props.isRevisione) {
                  const isAppSI = props.appuntamento == 1 || props.appuntamento === true || props.appuntamento === '1';
                  const revEU = props.data_revisione_eu || (typeof formatDataEU === 'function' ? formatDataEU(props.data_revisione) : props.data_revisione) || '';
                  const garEU = props.garanzia_eu || (typeof formatDataEU === 'function' ? formatDataEU(props.garanzia) : props.garanzia) || 'N/D';
                  if(isAppSI){
                      tooltip.innerHTML = `<div style="font-weight:bold;margin-bottom:6px;border-bottom:2px solid #facc15;padding-bottom:6px;font-size:14px;color:#854d0e;background:linear-gradient(135deg,#fef9c3 0%,#fef08a 100%);border-radius:8px 8px 0 0;padding:10px;margin:-16px -16px 10px -16px;box-shadow:0 2px 6px rgba(250,204,21,0.3);">📅 Appuntamento SI - Giallo Chiaro</div>
                      <div><strong>Asset:</strong> ${props.asset_codice ? props.asset_codice+' - ' : ''}${props.asset_descrizione || 'N/D'}</div>
                      <div><strong>Cliente:</strong> ${props.cliente||'N/D'}</div>
                      <div><strong>Marca/Modello:</strong> ${(props.asset_marca||'')+' '+(props.asset_modello||'')||'N/D'}</div>
                      <div><strong>Codice:</strong> ${props.asset_codice||'N/D'}</div>
                      <div><strong>Descrizione:</strong> ${props.asset_descrizione||'N/D'}</div>
                      <div><strong>Data Revisione:</strong> ${revEU} (EU)</div>
                      <div><strong>Periodicità:</strong> ${props.periodicita ? props.periodicita+' mesi' : 'N/D'}</div>
                      <div><strong>Garanzia:</strong> ${garEU} (EU)</div>
                      <div><strong>Note asset:</strong> ${props.asset_note||props.note||'Nessuna'}</div>
                      <div><strong>Appuntamento:</strong> <span style="background:#fef9c3;color:#854d0e;border:1.5px solid #facc15;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">✓ SI</span></div>
                      <div style="margin-top:10px; padding:8px 10px; background:#fef9c3; border:1.5px solid #facc15; border-radius:8px; font-size:11px; color:#854d0e; font-weight:600;"> Appuntamento SI - non è possibile generare un nuovo appuntamento (giallo chiaro)</div>`;
                      tooltip.style.display = 'block';
                      tooltip.style.background = '#fffbeb';
                      tooltip.style.borderColor = '#facc15';
                      tooltip.style.boxShadow = '0 8px 24px rgba(250,204,21,0.25)';
                      posizionaTooltipSmart(arg.el);
                      return;
                  }
                  tooltip.innerHTML = `<div style="font-weight:bold;margin-bottom:6px;border-bottom:2px solid #facc15;padding-bottom:6px;font-size:14px;color:#854d0e;background:linear-gradient(135deg,#fef9c3 0%,#fef08a 100%);border-radius:8px 8px 0 0;padding:10px;margin:-16px -16px 10px -16px;box-shadow:0 2px 6px rgba(250,204,21,0.3);"> Scadenza Revisione - Giallo Chiaro - NO</div>
                  <div><strong>Asset:</strong> ${props.asset_codice ? props.asset_codice+' - ' : ''}${props.asset_descrizione || 'N/D'}</div>
                  <div><strong>Cliente:</strong> ${props.cliente||'N/D'}</div>
                  <div><strong>Marca/Modello:</strong> ${(props.asset_marca||'')+' '+(props.asset_modello||'')||'N/D'}</div>
                  <div><strong>Codice:</strong> ${props.asset_codice||'N/D'}</div>
                  <div><strong>Descrizione:</strong> ${props.asset_descrizione||'N/D'}</div>
                  <div><strong>Data Revisione:</strong> ${revEU} (EU: gg/mm/aaaa)</div>
                  <div><strong>Periodicità:</strong> ${props.periodicita ? props.periodicita+' mesi' : 'N/D'}</div>
                  <div><strong>Garanzia:</strong> ${garEU} (EU)</div>
                  <div><strong>Note asset:</strong> ${props.asset_note||props.note||'Nessuna'}</div>
                  <div><strong>Appuntamento:</strong> <span style="background:#fef9c3;color:#854d0e;border:1.5px solid #facc15;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">○ NO - Giallo Chiaro</span></div>
                  <div style="margin-top:10px; padding:8px 10px; background:#fef9c3; border:1.5px solid #facc15; border-radius:8px; font-size:11px; color:#854d0e; font-weight:600;">👆 Click per inserire come intervento - cliente: ${props.cliente||'N/D'}, data: ${revEU} - diventerà giallo chiaro SI</div>`;
                  tooltip.style.display = 'block';
                  tooltip.style.background = '#fffbeb';
                  tooltip.style.borderColor = '#d97706';
                  tooltip.style.boxShadow = '0 8px 24px rgba(217,119,6,0.25)';
                  posizionaTooltipSmart(arg.el);
                  return;
              }
              let assetsHtml = '';
              if(props.assets && props.assets.length > 0){
                  let lista = props.assets.map(a => `• ${a}`).join('<br>');
                  assetsHtml = `<div style="margin-top:6px; padding-top:6px; border-top:1px dashed #90caf9;"><strong> Asset:</strong><br><span style="font-size:11px; color:#01579b;">${lista}</span></div>`;
              }
              // SENIOR 2026: Intervento Per Revisione - fucsia con data revisione in header + evidenziata - no layout
              if(props.note && (props.note.toLowerCase().includes('intervento generato da garanzia/revisione') || props.note.toLowerCase().includes('revisione asset') || props.isInterventoRevisione)){
                  const dataEU = typeof formatDataEU === 'function' ? formatDataEU(props.data_intervento) : props.data_intervento;
                  let revGarHtml = '';
                  let headerRevData = '';
                  let firstRevEU = 'N/D';
                  if(props.asset_dettagli && props.asset_dettagli.length > 0){
                      // Prima revisione per header
                      let firstAsset = props.asset_dettagli[0];
                      if(firstAsset && firstAsset.data_revisione){
                          firstRevEU = typeof formatDataEU === 'function' ? formatDataEU(firstAsset.data_revisione) : firstAsset.data_revisione;
                      }
                      let listaDett = props.asset_dettagli.map(a => {
                          let rev = a.data_revisione ? (typeof formatDataEU === 'function' ? formatDataEU(a.data_revisione) : a.data_revisione) : 'N/D';
                          let gar = a.garanzia ? (typeof formatDataEU === 'function' ? formatDataEU(a.garanzia) : a.garanzia) : 'N/D';
                          let label = a.codice ? a.codice+' - '+(a.descrizione||'') : (a.descrizione||'Asset');
                          // Data revisione evidenziata
                          return `<div style="margin-bottom:6px;"><strong>• ${label}</strong><br><span style="font-size:11px; margin-left:10px; background:#c026d3; color:#ffffff; padding:3px 8px; border-radius:6px; border:2px solid #a21caf; font-weight:800; box-shadow:0 1px 3px rgba(0,0,0,0.2);">📅 Rev: ${rev}</span> <span style="font-size:10px; color:#854d0e; background:#fef9c3; padding:2px 6px; border-radius:4px; border:1px solid #facc15;">Gar: ${gar}</span></div>`;
                      }).join('');
                      revGarHtml = `<div style="margin-top:6px; padding-top:8px; border-top:2px dashed #c026d3;"><strong> Date Revisione e Garanzia:</strong><br><span style="font-size:11px;">${listaDett}</span></div>`;
                      if(firstRevEU !== 'N/D'){
                          headerRevData = ` - Rev: ${firstRevEU}`;
                      }
                  } else if(props.assets && props.assets.length > 0){
                      let lista = props.assets.map(a => `• ${a}`).join('<br>');
                      revGarHtml = `<div style="margin-top:6px; padding-top:6px; border-top:1px dashed #c026d3;"><strong> Asset:</strong><br><span style="font-size:11px; color:#000;">${lista}</span></div>`;
                  }
                  // Header oltre a quello già in essere, anche data revisione
                  let isRevisioneAssetNote = props.note && props.note.toLowerCase().includes('revisione asset');
                  let headerBg = isRevisioneAssetNote ? 'linear-gradient(135deg,#c026d3 0%,#a21caf 100%)' : 'linear-gradient(135deg,#fef9c3 0%,#fef08a 100%)';
                  let headerColor = isRevisioneAssetNote ? '#ffffff' : '#854d0e';
                  let headerBorder = isRevisioneAssetNote ? '#a21caf' : '#facc15';
                  tooltip.innerHTML = `<div style="font-weight:bold;margin-bottom:6px;border-bottom:2px solid ${headerBorder};padding-bottom:6px;font-size:14px;color:${headerColor};background:${headerBg};border-radius:8px 8px 0 0;padding:10px;margin:-16px -16px 10px -16px;box-shadow:0 2px 6px rgba(0,0,0,0.15);"> Intervento Per Revisione${headerRevData ? `<span style="background:#ffffff;color:#c026d3;padding:2px 8px;border-radius:12px;font-size:11px;margin-left:8px;border:1.5px solid #ffffff;font-weight:800;">${firstRevEU}</span>` : ''}</div>
                  <div><strong>Cliente:</strong> ${props.cliente||'N/D'}</div>
                  <div><strong>Data:</strong> ${dataEU} (EU)</div>
                  <div><strong>Tecnico:</strong> ${props.tecnico||'N/A'}</div>
                  <div><strong>Servizio:</strong> ${props.servizio||'N/A'}</div>
                  <div><strong>Tipo:</strong> ${props.tipo||'N/A'}</div>
                  <div><strong>Stato:</strong> ${props.stato_testo||'N/A'}</div>
                  <div><strong>Note:</strong> ${props.note||'Nessuna'}</div>
                  <div><strong>Appuntamento Asset:</strong> <span style="background:#c026d3;color:#ffffff;border:1.5px solid #a21caf;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">✓ Revisione Asset FUCSIA</span></div>
                  ${assetsHtml}
                  ${revGarHtml}
                  <div style="margin-top:8px; padding:8px 10px; background:linear-gradient(135deg,#c026d3 0%,#a21caf 100%); border:2px solid #a21caf; border-radius:8px; font-size:12px; color:#ffffff; font-weight:800; box-shadow:0 2px 4px rgba(0,0,0,0.2);">📅 Data Revisione evidenziata: <span style="background:#ffffff;color:#c026d3;padding:2px 8px;border-radius:6px;border:1px solid #ffffff;font-weight:800;">${firstRevEU}</span></div>`;
                  tooltip.style.display = 'block';
                  tooltip.style.background = isRevisioneAssetNote ? '#fce7f3' : '#fffbeb';
                  tooltip.style.borderColor = isRevisioneAssetNote ? '#c026d3' : '#facc15';
                  tooltip.style.boxShadow = isRevisioneAssetNote ? '0 8px 24px rgba(202,138,4,0.35)' : '0 8px 24px rgba(0,0,0,0.1)';
                  posizionaTooltipSmart(arg.el);
                  return;
              }
              tooltip.innerHTML = `<div style="font-weight:bold;margin-bottom:6px;border-bottom:1px solid #80deea;padding-bottom:4px;font-size:14px;color:#003366;">${props.cliente||'Intervento'}</div><div><strong>Data/Ora:</strong> ${(typeof formatDataEU === 'function' ? formatDataEU(arg.event.startStr) : arg.event.startStr).replace('T',' ')}</div><div><strong>Tecnico:</strong> ${props.tecnico||'N/A'}</div><div><strong>Servizio:</strong> ${props.servizio||'N/A'}</div><div><strong>Tipo:</strong> ${props.tipo||'N/A'}</div><div><strong>Stato:</strong> ${props.stato_testo||'N/A'}</div><div><strong>Costo:</strong> €${props.costo||'0.00'}</div><div><strong>Ore:</strong> ${props.ore||'0.0'}</div><div><strong>Note:</strong> ${props.note||'Nessuna'}</div>${assetsHtml}<div style="margin-top:8px; font-size:10px; color:#666; font-style:italic;">Click per modificare</div>`;
              tooltip.style.display = 'block';
              tooltip.style.background = '#e0f7fa';
              tooltip.style.borderColor = '#80deea';
              posizionaTooltipSmart(arg.el);
          },
          eventMouseLeave: function(arg) { clearTimeout(window._tooltipHideTimer); window._tooltipHideTimer = setTimeout(()=>{ let tooltip=document.getElementById('custom-tooltip'); if(tooltip && !tooltip.matches(':hover')) tooltip.style.display='none'; },300); },
          eventContent: function(arg) {
            let container = document.createElement('div'); container.className = 'fc-event-main';
            if (arg.event.extendedProps.isPlaceholder) {
                container.innerHTML = `<span style="color:#007bff;font-weight:bold;cursor:pointer;">${arg.event.title}</span>`;
                return { domNodes: [container] };
            }
            let props = arg.event.extendedProps;
            // SENIOR 2026: Scadenze scacli.xls - rosso/verde
            if (props.isScadenza) {
                let isList = (arg.view.type === 'listMonth');
                const isPast = props.isPast == true || props.isPast == 1 || props.isPast === '1';
                const icon = isPast ? '🔴' : '🟢';
                const bg = props.stato_colore || (isPast ? '#dc2626' : '#16a34a');
                const clienteShort = (props.cliente||'').substring(0,22);
                const totaleShort = props.totale ? '€'+props.totale : '';
                let layoutScad = isList
                    ? `<span class="indicatore-stato" style="background-color:${bg};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px; color:#fff; font-weight:700;"><span style="background:${isPast ? '#991b1b' : '#15803d'}; color:#fff; padding:2px 6px; border-radius:6px; font-size:10px; font-weight:800;">${icon} ${isPast ? 'SCADUTA' : 'FUTURA'} ${props.tiposca||''}</span><strong>${clienteShort}</strong><span style="background:rgba(255,255,255,0.9);color:${isPast ? '#991b1b' : '#14532d'};padding:1px 5px;border-radius:8px;font-size:9px;font-weight:800;">${props.datasca_eu||props.datasca||''} ${totaleShort}</span></span>`
                    : `<span class="indicatore-stato" style="background-color:#ffffff;"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;"><span style="font-weight:800; font-size:11px; color:#fff;">${icon} ${clienteShort}</span><span style="font-size:9px; color:#fff; font-weight:bold; background:${isPast ? 'rgba(0,0,0,0.25)' : 'rgba(255,255,255,0.25)'}; padding:2px 6px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content; border:1px solid rgba(255,255,255,0.4);">${props.datasca_eu||''} • ${totaleShort} • ${isPast ? 'ROSSO' : 'VERDE'}</span></span>`;
                container.innerHTML = layoutScad;
                container.style.backgroundColor = bg;
                container.style.borderColor = isPast ? '#991b1b' : '#15803d';
                container.style.color = '#ffffff';
                return { domNodes: [container] };
            }
            // SENIOR 2026: Rendering fucsia / giallo chiaro + SI/NO + EU dates
            if (props.isRevisione) {
                let isList = (arg.view.type === 'listMonth');
                const isAppuntamentoSI = props.appuntamento == 1 || props.appuntamento === true || props.appuntamento === '1';
                const revEU = props.data_revisione_eu || (typeof formatDataEU === 'function' ? formatDataEU(props.data_revisione) : props.data_revisione);
                const garEU = props.garanzia_eu || (typeof formatDataEU === 'function' ? formatDataEU(props.garanzia) : '');
                if(isAppuntamentoSI){
                    let layoutChiaro = isList
                        ? `<span class="indicatore-stato revisione appuntamento-chiaro" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px; color:#854d0e; font-weight:700;"><span style="background:#fef9c3; border:1.5px solid #facc15; color:#854d0e; padding:2px 6px; border-radius:6px; font-size:10px; font-weight:800;">📅 APP SI ${props.periodicita ? props.periodicita+'m' : ''}</span><strong>${props.asset_codice ? props.asset_codice+' - ' : ''}${props.asset_descrizione || props.cliente}</strong><span style="background:#fffbeb;border:1px solid #facc15;color:#854d0e;padding:1px 5px;border-radius:10px;font-size:8px;font-weight:700;">${revEU} • SI</span></span>`
                        : `<span class="indicatore-stato revisione appuntamento-chiaro" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;"><span style="font-weight:700; font-size:11px; color:#854d0e;">${arg.event.title} 📅 SI</span><span style="font-size:9px; color:#854d0e; font-weight:bold; background:#fef9c3; padding:2px 6px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content; border:1.5px solid #facc15;">${props.cliente||''} • ${revEU} ${garEU ? '• Gar:'+garEU : ''} • GIALLO CHIARO • SI</span></span>`;
                    container.innerHTML = layoutChiaro;
                    return { domNodes: [container] };
                }
                let layoutRev = isList
                    ? `<span class="indicatore-stato revisione" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px; color:#854d0e; font-weight:700;"><span style="background:#fef9c3; border:1.5px solid #facc15; color:#854d0e; padding:2px 6px; border-radius:6px; font-size:10px; font-weight:800;"> REV ${props.periodicita ? props.periodicita+'m' : ''}</span><strong>${props.asset_codice ? props.asset_codice+' - ' : ''}${props.asset_descrizione || props.cliente}</strong><span style="background:#fffbeb;border:1px solid #facc15;color:#854d0e;padding:1px 4px;border-radius:8px;font-size:8px;">${revEU} • NO</span></span>`
                    : `<span class="indicatore-stato revisione" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;"><span style="font-weight:700; font-size:11px; color:#854d0e;">${arg.event.title}</span><span style="font-size:9px; color:#854d0e; font-weight:bold; background:#fef9c3; padding:2px 6px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content; border:1px solid #facc15;">${props.cliente||''} • ${revEU} ${garEU ? '• Gar:'+garEU : ''} ${props.periodicita ? '• '+props.periodicita+'m' : ''} • GIALLO CHIARO NO</span></span>`;
                container.innerHTML = layoutRev;
                return { domNodes: [container] };
            }
            // SENIOR 2026: Interventi con Revisione asset -> FUCSIA - FIX ORARIO VARIA
            if(props.note && props.note.toLowerCase().includes('revisione asset')){
                let isListRevAsset = (arg.view.type === 'listMonth');
                const dataRevEU = typeof formatDataEU === 'function' ? formatDataEU(props.data_intervento) : props.data_intervento;
                let timeText = arg.timeText || '';
                let timeBadgeFucsia = timeText ? `<span style="font-size:8px; color:#ffffff; font-weight:800; background:#701a75; padding:1px 4px; border-radius:4px; margin-left:4px; border:1px solid #ffffff;">${timeText}</span>` : '';
                let timeBadgeFucsiaWeek = timeText ? `<span style="font-size:9px; color:#ffffff; font-weight:800; background:#701a75; padding:1px 5px; border-radius:6px; margin-bottom:2px; display:inline-block; max-width:fit-content; border:1px solid #ffffff;">${timeText}</span>` : '';
                let layoutFucsia = isListRevAsset
                    ? `<span class="indicatore-stato" style="background-color:#c026d3;"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px; color:#ffffff; font-weight:700;"><span style="background:#c026d3; border:1.5px solid #a21caf; color:#ffffff; padding:2px 6px; border-radius:6px; font-size:10px; font-weight:800;"> REV ASSET</span><strong>${props.cliente||''}</strong><span style="background:#fce7f3;border:1px solid #a21caf;color:#701a75;padding:1px 5px;border-radius:10px;font-size:8px;">${dataRevEU} • FUCSIA</span>${timeBadgeFucsia}</span>`
                    : `<span class="indicatore-stato" style="background-color:#c026d3;"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;">${timeBadgeFucsiaWeek}<span style="font-weight:700; font-size:11px; color:#ffffff; background:#c026d3; padding:2px 6px; border-radius:6px; border:1px solid #a21caf;">${arg.event.title}  FUCSIA</span><span style="font-size:9px; color:#ffffff; font-weight:bold; background:#a21caf; padding:2px 6px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content; border:1px solid #701a75;">REV ASSET • ${dataRevEU} • FUCSIA</span></span>`;
                container.innerHTML = layoutFucsia;
                container.style.background = '#c026d3';
                container.style.borderColor = '#a21caf';
                container.style.color = '#ffffff';
                return { domNodes: [container] };
            }
            // Intervento generato da garanzia/revisione -> giallo chiaro SI
            if(props.note && props.note.toLowerCase().includes('intervento generato da garanzia/revisione')){
                let isListInt = (arg.view.type === 'listMonth');
                const dataIntEU = typeof formatDataEU === 'function' ? formatDataEU(props.data_intervento) : props.data_intervento;
                let layoutGar = isListInt
                    ? `<span class="indicatore-stato" style="background-color:#eab308;"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px; color:#854d0e; font-weight:700;"><span style="background:#fae8ff; border:1.5px solid #eab308; color:#854d0e; padding:2px 6px; border-radius:6px; font-size:10px; font-weight:800;"> GARANZIA SI</span><strong>${props.cliente||''}</strong><span style="background:#fffbeb;border:1px solid #facc15;color:#854d0e;padding:1px 5px;border-radius:10px;font-size:8px;">${dataIntEU} • SI</span></span>`
                    : `<span class="indicatore-stato" style="background-color:#eab308;"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;"><span style="font-weight:700; font-size:11px; color:#854d0e;">${arg.event.title}  SI</span><span style="font-size:9px; color:#854d0e; font-weight:bold; background:#fae8ff; padding:2px 6px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content; border:1.5px solid #facc15;">GARANZIA • ${dataIntEU} • GIALLO CHIARO • SI</span></span>`;
                container.innerHTML = layoutGar;
                return { domNodes: [container] };
            }
            let cliente = props.cliente || 'N/A';
            let tecnico = props.tecnico || '';
            let tecnicoBadge = tecnico ? `<span style="background:#0d47a1; color:#fff; font-size:9px; padding:2px 6px; border-radius:10px; margin-left:6px; font-weight:bold; white-space:nowrap;">${tecnico}</span>` : '';
            let isList = (arg.view.type === 'listMonth');
            let timeText = arg.timeText || '';
            // SENIOR FIX CHIRURGICO: mostra orario in settimana così varia quando sposti
            let timeBadge = timeText ? `<span style="font-size:9px; color:#0d47a1; font-weight:800; background:#e3f2fd; padding:1px 5px; border-radius:6px; margin-bottom:2px; display:inline-block; max-width:fit-content; border:1px solid #90caf9;">${timeText}</span>` : '';
            let layout = isList
                ? `<span class="indicatore-stato" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; align-items:center; flex-wrap:wrap; gap:4px;"><strong>${cliente}</strong>${tecnicoBadge}<span style="font-size:8px; color:#666; margin-left:4px;">${timeText}</span></span>`
                : `<span class="indicatore-stato" style="background-color:${props.stato_colore};"></span><span style="overflow:hidden;text-overflow:ellipsis; display:flex; flex-direction:column; line-height:1.15;">${timeBadge}<span style="font-weight:600; font-size:11px;">${arg.event.title}</span><span style="font-size:9px; color:#0d47a1; font-weight:bold; background:#e3f2fd; padding:1px 5px; border-radius:6px; margin-top:2px; display:inline-block; max-width:fit-content;">${tecnico}</span></span>`;
            container.innerHTML = layout;
            return { domNodes: [container] };
          },
          dateClick: function(info){ 
              if(window._handleMobileDoubleTap){
                  window._handleMobileDoubleTap(info.dateStr, function(){
                      apriNuovoInterventoDaCalendario(info.dateStr);
                  });
              } else {
                  apriNuovoInterventoDaCalendario(info.dateStr);
              }
          },
          eventClick: function(info){
              if(window._isMobile && window._isMobile()){
                  let id = info.event.id || info.event.startStr;
                  let now = Date.now();
                  if(!(window._lastTap && window._lastTap.dateStr === id && (now - window._lastTap.time) < 600)){
                      window._lastTap = {dateStr:id, time:now};
                      if(window.showToast) window.showToast('Doppio tocco per aprire', 'info', 1200);
                      info.jsEvent.preventDefault();
                      return;
                  } else {
                      window._lastTap = {dateStr:null, time:0};
                  }
              }

              // SENIOR 2026: salva giorno cliccato per non mostrare tooltip su quel giorno
              try{
                  window.lastClickedEventDay = (info.event.startStr || '').split('T')[0];
                  window.lastClickedDayElement = info.el ? info.el.closest('.fc-daygrid-day') : null;
                  window.tooltipBlockedUntil = Date.now() + 1200;
                  let tt = document.getElementById('custom-tooltip');
                  if(tt) tt.style.display = 'none';
              }catch(e){}
              if (info.event.extendedProps.isPlaceholder) { apriNuovoInterventoDaCalendario(info.event.startStr); }
              else if (info.event.extendedProps.isScadenza) {
                  if(window.apriTooltipScadenza){
                      window.apriTooltipScadenza(info.event.extendedProps, info.el);
                  }
                  info.jsEvent.preventDefault();
                  return;
              }
              else if (info.event.extendedProps.isRevisione) {
                  let p = info.event.extendedProps;
                  // Se appuntamento SI (giallo chiaro) blocca
                  if(p.appuntamento == 1 || p.appuntamento === true || p.appuntamento === '1'){
                      showToast(' Appuntamento già SI per '+(p.asset_codice||'asset')+' - giallo chiaro - non è possibile generare nuovo', 'error', 4000);
                      info.jsEvent.preventDefault();
                      return;
                  }
                  showConfirmRevisioneIntervento(p, info.event.startStr);
                  info.jsEvent.preventDefault();
                  return;
              }
              else { apriModaleModificaIntervento(info.event.extendedProps, info.event.startStr); }
              info.jsEvent.preventDefault();
          },
          eventDragStart: function(info){ let tt=document.getElementById('custom-tooltip'); if(tt) tt.style.display='none'; },
          eventDrop: function(info){
              if(info.event.extendedProps.isPlaceholder){ info.revert(); return; }
              // SENIOR: Blocca drag&drop per revisioni gialle e scadenze scacli
              if(info.event.extendedProps.isRevisione || String(info.event.id).startsWith('rev-')){
                  info.revert();
                  showToast('⚠️ Le scadenze revisione non sono spostabili - modifica la data revisione in anagrafica asset', 'warning', 4000);
                  return;
              }
              if(info.event.extendedProps.isScadenza || String(info.event.id).startsWith('scacli-')){
                  info.revert();
                  showToast('⚠️ Le scadenze clienti da scacli.xls non sono spostabili', 'warning', 4000);
                  return;
              }
              let props = info.event.extendedProps;
              let idIntervento = props.id || info.event.id;
              let nuovaData = info.event.startStr;
              // SENIOR 2026: Arrotonda a 30 min e aggiorna a video in settimanale
              try{
                  let droppedDate = info.event.start ? new Date(info.event.start) : null;
                  if(droppedDate){
                      let mins = droppedDate.getMinutes();
                      let roundedMins = Math.round(mins / 30) * 30;
                      if(roundedMins === 60){
                          droppedDate.setHours(droppedDate.getHours() + 1);
                          roundedMins = 0;
                      }
                      droppedDate.setMinutes(roundedMins, 0, 0);
                      try{ info.event.setStart(droppedDate); }catch(e){}
                      let y = droppedDate.getFullYear();
                      let mo = String(droppedDate.getMonth()+1).padStart(2,'0');
                      let d = String(droppedDate.getDate()).padStart(2,'0');
                      let h = String(droppedDate.getHours()).padStart(2,'0');
                      let mi = String(roundedMins).padStart(2,'0');
                      nuovaData = y + '-' + mo + '-' + d + 'T' + h + ':' + mi + ':00';
                      // SENIOR FIX CHIRURGICO: aggiorna orario a video su evento evidenziato in settimana - robusto con setTimeout
                      try{
                          let doUpdateTime = function(){
                              let elsToUpdate = [];
                              if(info.el) elsToUpdate.push(info.el);
                              if(info.draggedEl) elsToUpdate.push(info.draggedEl);
                              document.querySelectorAll('.fc-event-mirror, .fc-event-dragging, .fc-event-selected').forEach(function(m){ elsToUpdate.push(m); });
                              // Aggiorna anche tutti gli elementi con stesso id se presenti
                              try{
                                  document.querySelectorAll('.fc-event').forEach(function(evEl){
                                      try{
                                          // Controlla se è lo stesso evento tramite id nell'attributo o nel DOM
                                          let fcId = evEl.getAttribute('data-event-id') || evEl.dataset.eventId || '';
                                          if(fcId && String(fcId) === String(idIntervento)){
                                              elsToUpdate.push(evEl);
                                          }
                                      }catch(e){}
                                  });
                              }catch(e){}
                              elsToUpdate.forEach(function(el){
                                  try{
                                      el.querySelectorAll('.fc-event-time').forEach(function(te){
                                          te.textContent = h + ':' + mi;
                                      });
                                      // Forza anche update del main
                                      let timeMain = el.querySelector('.fc-event-time');
                                      if(timeMain){ timeMain.textContent = h + ':' + mi; }
                                  }catch(e){}
                              });
                          };
                          doUpdateTime();
                          setTimeout(doUpdateTime, 50);
                          setTimeout(doUpdateTime, 200);
                          setTimeout(doUpdateTime, 500);
                      }catch(e){ console.warn('update time display', e); }
                  } else {
                      if(props.data_intervento){
                          let oraOrig = new Date(props.data_intervento).toTimeString().substring(0,5);
                          if(nuovaData.length <= 10){
                              nuovaData = nuovaData + 'T' + (oraOrig || '09:00') + ':00';
                          }
                      }
                  }
              }catch(e){
                  console.warn('arrotondamento 30min fallito', e);
                  try { if(props.data_intervento){ let oraOrig = new Date(props.data_intervento).toTimeString().substring(0,5); if(nuovaData.length <= 10){ nuovaData = nuovaData + 'T' + (oraOrig || '09:00') + ':00'; } } } catch(e2){}
              }
              showToast(`Sposto #${idIntervento}`, 'info', 2000);
              let fd = new FormData();
              fd.append('csrf_token', (document.querySelector('input[name="csrf_token"]') && document.querySelector('input[name="csrf_token"]').value) || '');
              fd.append('azione', 'dragdrop');
              fd.append('lock_token', window.LOCK_TOKEN || '');
              fd.append('pagina', 'calendario');
              fd.append('id_intervento', idIntervento);
              fd.append('nuova_data', nuovaData);
              let url = 'calendario.php';
              let usp = new URLSearchParams(window.location.search);
              let dbp = usp.get('db');
              if(dbp) url += '?db=' + encodeURIComponent(dbp);
              fetch(url, { method: 'POST', body: fd })
              .then(async r => { let txt = await r.text(); try { return JSON.parse(txt); } catch(e){ throw new Error('Risposta non valida: ' + txt.substring(0,200)); } })
              .then(data => { if(data.ok){ showToast(`Spostato al ${new Date(data.nuova_data).toLocaleString('it-IT')}`, 'success', 3000); info.event.setExtendedProp('data_intervento', data.nuova_data); } else { info.revert(); showToast('Errore: ' + (data.msg||'sconosciuto'), 'error', 4000); } })
              .catch(err => { info.revert(); showToast('Errore spostamento: ' + err.message, 'error', 4000); });
          },
          windowResize: function(arg){ try{ var cur = calendar.view.type; if(cur === 'timeGridWeek'){ return; } var saved = null; try{ saved = localStorage.getItem('vistaCalendarioPref'); }catch(e){} if(saved === 'timeGridWeek'){ return; } let vistaCorretta = getVistaPreferita(); if(vistaCorretta === 'timeGridWeek'){ return; } if (calendar.view.type !== vistaCorretta) calendar.changeView(vistaCorretta); }catch(e){} }
        });

        window.calendarioFC = calendar;

        window.apriMailOutlookODefault = function(to, subject, body){
            try{
                const cleanTo=(to||'').trim(); if(!cleanTo) return;
                window.location.href=`mailto:${encodeURIComponent(cleanTo)}?subject=${encodeURIComponent(subject||'')}&body=${encodeURIComponent((body||'').replace(/\n/g,'\r\n'))}`;
            }catch(e){}
        };
        window.apriMailSoloIndirizzo = function(to){
            try{ const cleanTo=(to||'').trim(); if(!cleanTo) return; window.location.href=`mailto:${encodeURIComponent(cleanTo)}`; }catch(e){}
        };
        window.inviaMailScadenzaCliente = function(p){
            try{
                let props=p||window._lastScadenzaProps||{};
                let mail=(props.mail||'').split(';')[0].trim(); if(!mail) return;
                                let totale=props.totale_formattato||(props.totale?'€ '+props.totale:'€ 0,00');
                let subj=`Sollecito di pagamento - Scadenza del ${props.datasca_eu||props.datasca||''} - ${props.cliente||'Cliente'} - ${totale}`;
                let body=[`Gentile Cliente ${props.cliente||''},`,``,`Con la presente desideriamo ricordarLe che risulta ancora aperta la seguente scadenza:`,``,`• Codice cliente: ${props.codice||'N/D'}`,`• Ragione sociale: ${props.cliente||'N/D'}`,`• Tipo: ${props.tiposca||'Scadenza'}`,`• Data documento: ${props.datadoc||'N/D'}`,`• Data scadenza: ${props.datasca_eu||props.datasca||'N/D'}`,`• Importo dovuto: ${totale}`,`• Partita: ${props.partita||'N/D'}`,``,`La invitiamo cortesemente a voler provvedere al pagamento.`,`Qualora avesse già provveduto, La preghiamo di considerare la presente come non avvenuta.`,``,`Per qualsiasi chiarimento o per l'invio della distinta di pagamento, rimaniamo a completa disposizione.`,``,`La ringraziamo sin d'ora per la cortese collaborazione.`,``,`Cordiali saluti,`].join('\n');
                window.apriMailOutlookODefault(mail,subj,body);
            }catch(e){}
        };
        // FIX PAGINA BIANCA: stampa senza nuova pagina, senza pagina extra, senza fixed footer
        window.stampaMeseA4 = function(){
            try{
                let cal=window.calendarioFC; if(!cal){ alert('Calendario non pronto'); return; }
                let start=cal.view.currentStart, end=cal.view.currentEnd;
                let monthName=cal.getDate().toLocaleDateString('it-IT',{month:'long',year:'numeric'});
                // SENIOR FIX: Recupero eventi filtrati robusto
                let allEvents = [];
                try{ allEvents = cal.getEvents(); }catch(e){ allEvents = []; }
                console.log('Stampa - allEvents totali:', allEvents.length, 'view:', start, end);
                
                let filtroTipoEl=document.getElementById('filtroTipoSelect');
                let filtroTecEl=document.getElementById('filtroTecnicoSelect');
                let filtroTipoVal = filtroTipoEl ? filtroTipoEl.value : '';
                let filtroTecVal = filtroTecEl ? filtroTecEl.value : '';
                let filtroTipoTxt=filtroTipoEl ? ((filtroTipoEl.options[filtroTipoEl.selectedIndex] && filtroTipoEl.options[filtroTipoEl.selectedIndex].text)||'Tutto') : 'Tutto';
                let filtroTecTxt=filtroTecEl ? ((filtroTecEl.options[filtroTecEl.selectedIndex] && filtroTecEl.options[filtroTecEl.selectedIndex].text)||'Tutti') : 'Tutti';
                if(!filtroTipoEl || !filtroTipoEl.value) filtroTipoTxt='Tutto';
                if(!filtroTecEl || !filtroTecEl.value) filtroTecTxt='Tutti';
                
                // Filtra per mese corrente - include eventi che iniziano nel mese o che sono visibili
                let events = allEvents.filter(ev=>{
                    if((ev.extendedProps && ev.extendedProps.isPlaceholder)) return false;
                    if(!ev.start) return false;
                    // Se siamo in listMonth o month, mostra tutti gli eventi del mese visibile
                    // Non filtrare troppo stretto, usa overlap mese
                    let evStart = ev.start;
                    // Include se evStart è nel range view o se è nello stesso mese di monthName
                    if(evStart >= start && evStart < end) return true;
                    // Fallback: include se stesso mese/anno della vista
                    let viewDate = cal.getDate();
                    if(evStart.getMonth() === viewDate.getMonth() && evStart.getFullYear() === viewDate.getFullYear()) return true;
                    return false;
                }).sort((a,b)=>a.start-b.start);
                
                console.log('Stampa - eventi filtrati mese:', events.length);
                
                function escHtml(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/`/g,'&#96;'); }
                
                if(events.length === 0){
                    // Se nessun evento filtrato per data, mostra tutti gli eventi filtrati correnti (fallback)
                    events = allEvents.filter(ev=>!(ev.extendedProps && ev.extendedProps.isPlaceholder)).sort((a,b)=>a.start-b.start);
                    console.log('Stampa - fallback tutti filtrati:', events.length);
                }
                
                let html='<div style="font-family:Arial,sans-serif;padding:0;margin:0;">';
                html+='<h2 style="font-size:18px;text-align:center;margin:0 0 6px 0; color:#0c4a6e;">Calendario Interventi - '+escHtml(monthName)+'</h2>';
                html+='<p style="text-align:center;font-size:11px;color:#555;margin:0 0 8px 0;">Stampa del '+escHtml(new Date().toLocaleDateString('it-IT')+' '+new Date().toLocaleTimeString('it-IT'))+' - Totale filtrati: <b>'+events.length+'</b></p>';
                html+='<div style="margin:8px 0;padding:8px 12px;background:#eff6ff;border:1.5px solid #3b82f6;border-radius:8px;font-size:11px;font-weight:700;color:#1e3a8a;text-align:center;">Filtri applicati: Tipo=<span style="background:white;padding:3px 8px;border-radius:4px;border:1px solid #bfdbfe;">'+escHtml(filtroTipoTxt)+'</span> | Tecnico=<span style="background:white;padding:3px 8px;border-radius:4px;border:1px solid #bfdbfe;">'+escHtml(filtroTecTxt)+'</span></div>';
                
                if(events.length === 0){
                    html+='<div style="text-align:center; padding:30px; background:#fef3c7; border:1px solid #fcd34d; border-radius:8px; color:#92400e;"><b>Nessun evento filtrato per questo mese</b><br><span style="font-size:10px;">Prova a cambiare filtro o mese</span></div>';
                } else {
                    html+='<table style="width:100%;border-collapse:collapse;font-size:11px; margin-top:10px;"><thead><tr style="background:#f1f5f9;"><th style="border:1px solid #cbd5e1;padding:6px;text-align:left; width:110px;">Data</th><th style="border:1px solid #cbd5e1;padding:6px;text-align:left; width:140px;">Cliente</th><th style="border:1px solid #cbd5e1;padding:6px;text-align:left;">Intervento / Note</th><th style="border:1px solid #cbd5e1;padding:6px;text-align:left; width:90px;">Tecnico</th><th style="border:1px solid #cbd5e1;padding:6px;text-align:center; width:60px;">Stato</th></tr></thead><tbody>';
                    events.forEach(ev=>{
                        let p=ev.extendedProps||{};
                        let data=ev.start ? ev.start.toLocaleDateString('it-IT')+'<br><span style="font-size:9px;color:#64748b;">'+(ev.start.toLocaleTimeString('it-IT',{hour:'2-digit',minute:'2-digit'}))+'</span>' : '';
                        let cliente=escHtml(p.cliente_nome||p.cliente||p.cliente_codice||'');
                        let note=escHtml((p.note||p.title||'').substring(0,120));
                        let tecnico=escHtml(p.tecnico_nome||p.tecnico||'');
                        let stato = (p.stato==1 || p.risolto==1) ? '<span style="background:#dcfce7;color:#166534;padding:2px 6px;border-radius:4px;font-size:9px;">Chiuso</span>' : '<span style="background:#fef9c3;color:#854d0e;padding:2px 6px;border-radius:4px;font-size:9px;">Aperto</span>';
                        if(p.isScadenza) stato='<span style="background:#fee2e2;color:#991b1b;padding:2px 6px;border-radius:4px;font-size:9px;">Scadenza</span>';
                        if(p.isRevisione) stato='<span style="background:#e0e7ff;color:#3730a3;padding:2px 6px;border-radius:4px;font-size:9px;">Revisione</span>';
                        html+='<tr><td style="border:1px solid #e2e8f0;padding:5px;">'+data+'</td><td style="border:1px solid #e2e8f0;padding:5px; font-weight:600;">'+cliente+'</td><td style="border:1px solid #e2e8f0;padding:5px;">'+note+'</td><td style="border:1px solid #e2e8f0;padding:5px;">'+tecnico+'</td><td style="border:1px solid #e2e8f0;padding:5px;text-align:center;">'+stato+'</td></tr>';
                    });
                    html+='</tbody></table>';
                }
                html+='</div>';
                
                // Salva html per stampa
                window._htmlStampaCorrente = html;
                window._monthNameStampa = monthName;
                
                // Mostra in modale
                let modal = document.getElementById('modalStampa');
                let contenuto = document.getElementById('contenutoStampaModale');
                let infoCount = document.getElementById('stampaInfoCount');
                if(contenuto) contenuto.innerHTML = html;
                if(infoCount) infoCount.textContent = 'Eventi filtrati: '+events.length+' | Filtri: '+filtroTipoTxt+' / '+filtroTecTxt;
                if(modal){
                    modal.style.display = 'block';
                    modal.classList.add('show');
                    document.body.classList.add('modal-open');
                }
                
                // Aggiorna anche container nascosto per stampa diretta se serve
                let container=document.getElementById('stampaA4Container');
                if(container) container.innerHTML = html;
                
            }catch(e){ console.error('stampaMeseA4', e); alert('Errore stampa: '+e.message); }
        };
        window.chiudiModalStampa = function(){
            try{
                let modal = document.getElementById('modalStampa');
                if(modal){ modal.style.display='none'; modal.classList.remove('show'); }
                document.body.classList.remove('modal-open');
            }catch(e){}
        };
        window.eseguiStampaDaModale = function(){
            try{
                let html = window._htmlStampaCorrente || (document.getElementById('contenutoStampaModale') && document.getElementById('contenutoStampaModale').innerHTML) || '';
                let monthName = window._monthNameStampa || '';
                // Crea iframe nascosto per stampa senza aprire nuova pagina visibile
                let iframe = document.getElementById('iframeStampa');
                if(!iframe){
                    iframe = document.createElement('iframe');
                    iframe.id = 'iframeStampa';
                    iframe.style.position = 'absolute';
                    iframe.style.width = '0';
                    iframe.style.height = '0';
                    iframe.style.border = '0';
                    iframe.style.left = '-9999px';
                    document.body.appendChild(iframe);
                }
                let doc = iframe.contentWindow || iframe.contentDocument;
                if(doc.document) doc = doc.document;
                doc.open();
                doc.write('<html><head><title>Stampa Filtrati - '+monthName+'</title><style>body{font-family:Arial,sans-serif; margin:15px;} table{width:100%; border-collapse:collapse;} @media print{ @page{margin:10mm;} } </style></head><body>'+html+'</body></html>');
                doc.close();
                setTimeout(function(){
                    try{
                        iframe.contentWindow.focus();
                        iframe.contentWindow.print();
                    }catch(e){ console.error(e); window.print(); }
                }, 300);
                // Chiudi modale dopo stampa
                setTimeout(function(){ chiudiModalStampa(); }, 500);
            }catch(e){
                console.error('eseguiStampaDaModale', e);
                // Fallback stampa diretta modale
                window.print();
            }
        };



        window.apriTooltipScadenza = function(props, el){
            try{
                let tooltip=document.getElementById('custom-tooltip');
                if(!tooltip){ tooltip=document.createElement('div'); tooltip.id='custom-tooltip'; document.body.appendChild(tooltip); }
                const isPast = props.isPast == true || props.isPast == 1;
                const bgHeader = isPast ? 'linear-gradient(135deg,#dc2626 0%,#991b1b 100%)' : 'linear-gradient(135deg,#16a34a 0%,#15803d 100%)';
                const statusBadge = isPast ? '<span style="background:#dc2626;color:white;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">🔴 SCADUTA</span>' : '<span style="background:#16a34a;color:white;padding:3px 10px;border-radius:12px;font-weight:800;font-size:11px;">🟢 FUTURA</span>';
                const totaleEuro = props.totale_formattato || (props.totale ? '€ ' + props.totale : '€ 0,00');
                window._lastScadenzaProps = props;
                let mailHtml = '<span style="color:#991b1b;font-style:italic;">N/D</span>';
                if(props.mail && props.mail.trim()){
                    const mails = props.mail.split(';').map(function(m){return m.trim();}).filter(function(m){return m.includes('@');});
                    if(mails.length>0){
                        mailHtml = mails.map(function(m){ return '<a href="javascript:void(0)" class="mail-scadenza-link" data-mail="'+m.replace(/"/g,'&quot;')+'" onclick="event.preventDefault(); event.stopPropagation(); if(window.apriMailSoloIndirizzo) window.apriMailSoloIndirizzo(this.dataset.mail); return false;">📧 '+m+'</a>'; }).join(' ');
                    }
                }
                tooltip.classList.add('scadenza-tooltip');
                tooltip.style.pointerEvents = 'auto';
                tooltip.style.borderRadius = '12px';
                tooltip.innerHTML = '<div style="font-weight:bold;margin-bottom:6px;border-bottom:2px solid '+(isPast ? '#dc2626' : '#16a34a')+';padding-bottom:6px;font-size:14px;color:white;background:'+bgHeader+';border-radius:12px 12px 0 0;padding:10px;margin:-16px -16px 10px -16px;">💰 Scadenza '+(isPast?'Scaduta':'Futura')+' - '+(props.datasca_eu||'')+'</div><div><strong>Stato:</strong> '+statusBadge+'</div><div><strong>CODICE:</strong> '+(props.codice||'N/D')+'</div><div><strong>CLIENTE:</strong> '+(props.cliente||'N/D')+'</div><div><strong>DATASCA:</strong> '+(props.datasca_eu||'N/D')+'</div><div><strong>TOTALE:</strong> '+totaleEuro+'</div><div style="margin-top:8px;"><strong>MAIL:</strong><br><span style="display:inline-flex;flex-wrap:wrap;gap:6px;margin-top:4px;">'+mailHtml+'</span></div><div style="margin-top:12px;display:flex;gap:8px;"><button type="button" onclick="event.preventDefault(); event.stopPropagation(); if(window.inviaMailScadenzaCliente) window.inviaMailScadenzaCliente(window._lastScadenzaProps); return false;" style="flex:1;background:#2563eb;color:white;border:none;border-radius:8px;padding:10px 12px;font-weight:800;cursor:pointer;">📧 Invia Mail</button><button type="button" onclick="let tt=document.getElementById(\'custom-tooltip\'); if(tt) tt.style.display=\'none\'; return false;" style="background:#f1f5f9;border:1.5px solid #cbd5e1;border-radius:8px;padding:10px 12px;font-weight:700;cursor:pointer;">✕</button></div>';
                tooltip.style.display='block';
                tooltip.style.background=isPast?'#fef2f2':'#f0fdf4';
                tooltip.style.borderColor=isPast?'#dc2626':'#16a34a';
                tooltip.onmouseenter=function(){ clearTimeout(window._tooltipHideTimer); };
                tooltip.onmouseleave=function(){ this.style.display='none'; };
                if(el){
                    try{
                        const rect=el.getBoundingClientRect();
                        let left=rect.right+12, top=rect.top-10;
                        if(rect.left < window.innerWidth/2){ left=rect.right+12; } else { left=rect.left-380-12; }
                        tooltip.style.left=left+'px';
                        tooltip.style.top=top+'px';
                    }catch(e){}
                }
            }catch(e){}
        };
                // SENIOR 2026: Sidebar collassata 44px + pulsante ⚙ affianco Lista + stampa auto-chiusura
                // SENIOR 2026 FINAL: Sidebar collassata = calendario allargato 100% - Hover su pulsante ⚙ espande - Stampa senza nuova pagina
                // SENIOR 2026: Sidebar collassata = calendario 100% - Hover su ⚙ espande - Mouseleave collassa - Stampa filtrati ripristinata
        window.posizionaFiltroTecnico = function(){
            document.querySelectorAll('.fc-filtroTecnico-button').forEach(b=>b.remove());
            let sidebar = document.getElementById('sidebarFiltriDestra');
            let contenitore = document.getElementById('contenitoreFiltriCollassabile');
            let calendarWrapper = document.getElementById('calendarWrapper');
            
            if(sidebar){
                sidebar.classList.add('sidebar-collassata');
                sidebar.classList.remove('sidebar-aperta');
                sidebar.style.width = '0';
                sidebar.style.opacity = '0';
                sidebar.style.pointerEvents = 'none';
                sidebar.style.padding = '0';
                let content = document.getElementById('sidebarContent');
                if(content) content.style.display = 'none';
                
                // SENIOR FIX: quando esco con mouse dal sidebar, il sidebar collassa
                if(!sidebar.dataset.leaveInit){
                    sidebar.dataset.leaveInit = '1';
                    sidebar.addEventListener('mouseleave', function(){
                        if(window.innerWidth > 900){
                            if(this.classList.contains('sidebar-aperta')){
                                // Piccolo delay per evitare flicker
                                setTimeout(function(){
                                    if(window.toggleSidebarFiltri){
                                        let sb = document.getElementById('sidebarFiltriDestra');
                                        if(sb && sb.classList.contains('sidebar-aperta')){
                                            // Verifica che mouse non sia su pulsante ⚙
                                            let btnHeader = document.querySelector('.fc-sidebarToggle-button');
                                            if(btnHeader && btnHeader.matches(':hover')) return;
                                            window.toggleSidebarFiltri();
                                        }
                                    }
                                }, 150);
                            }
                        }
                    });
                }
            }
            if(calendarWrapper){
                calendarWrapper.style.width = '100%';
                calendarWrapper.style.flex = '1';
            }
            if(contenitore){
                contenitore.style.display = 'none';
                contenitore.classList.remove('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▼';
            }
            // Hover su pulsante ⚙ in testata espande sidebar
            let btnHeader = document.querySelector('.fc-sidebarToggle-button');
            if(btnHeader && !btnHeader.dataset.hoverInit){
                btnHeader.dataset.hoverInit = '1';
                btnHeader.addEventListener('mouseenter', function(){
                    if(window.innerWidth > 900){
                        if(window.toggleSidebarFiltri){
                            let sb = document.getElementById('sidebarFiltriDestra');
                            if(sb && sb.classList.contains('sidebar-collassata')){
                                window.toggleSidebarFiltri();
                            }
                        }
                    }
                });
                btnHeader.title = 'Passa con mouse per espandere - Esce mouse dal sidebar per chiudere';
            }
        };
        window.toggleSidebarFiltri = function(){
            let sidebar = document.getElementById('sidebarFiltriDestra');
            let calendarWrapper = document.getElementById('calendarWrapper');
            if(!sidebar) return;
            let isCollassata = sidebar.classList.contains('sidebar-collassata');
            let content = document.getElementById('sidebarContent');
            let titolo = document.getElementById('sidebarTitolo');
            let freccia = document.getElementById('sidebarFreccia');
            let icona = document.getElementById('sidebarIcona');
            let btnHeader = document.querySelector('.fc-sidebarToggle-button');
            
            if(isCollassata){
                sidebar.classList.remove('sidebar-collassata');
                sidebar.classList.add('sidebar-aperta');
                sidebar.style.width = '185px';
                sidebar.style.opacity = '1';
                sidebar.style.pointerEvents = 'auto';
                sidebar.style.padding = '10px';
                if(content){ content.style.display = 'flex'; content.style.flexDirection = 'column'; }
                if(titolo) titolo.style.display = 'inline';
                if(freccia){ freccia.style.display = 'inline'; freccia.textContent='✕'; }
                if(icona) icona.style.fontSize = '14px';
                if(btnHeader){ btnHeader.style.background = '#e0f2fe'; btnHeader.style.borderColor = '#0ea5e9'; }
            } else {
                sidebar.classList.add('sidebar-collassata');
                sidebar.classList.remove('sidebar-aperta');
                sidebar.style.width = '0';
                sidebar.style.opacity = '0';
                sidebar.style.pointerEvents = 'none';
                sidebar.style.padding = '0';
                if(content) content.style.display = 'none';
                if(titolo) titolo.style.display = 'none';
                if(freccia) freccia.style.display = 'none';
                if(icona) icona.style.fontSize = '18px';
                if(btnHeader){ btnHeader.style.background = '#f1f5f9'; btnHeader.style.borderColor = '#cbd5e1'; }
            }
            if(calendarWrapper){
                calendarWrapper.style.width = '100%';
                calendarWrapper.style.flex = '1';
                setTimeout(function(){ if(window.calendarioFC) window.calendarioFC.updateSize(); }, 350);
            }
        };
        window.toggleFiltriCollassabili = function(){
            let contenitore = document.getElementById('contenitoreFiltriCollassabile');
            if(!contenitore) return;
            let isHidden = contenitore.style.display === 'none' || contenitore.style.display === '' || window.getComputedStyle(contenitore).display === 'none';
            if(isHidden){
                contenitore.style.display = 'flex';
                contenitore.classList.add('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▲';
            } else {
                contenitore.style.display = 'none';
                contenitore.classList.remove('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▼';
            }
        };
        window._lastTap = {dateStr:null, time:0};
        window._isMobile = function(){ return window.innerWidth <= 900 || /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent); };
        window._handleMobileDoubleTap = function(dateStr, callback){
            if(!window._isMobile()){ callback(); return true; }
            let now = Date.now();
            if(window._lastTap.dateStr === dateStr && (now - window._lastTap.time) < 600){
                window._lastTap = {dateStr:null, time:0};
                callback();
                return true;
            } else {
                window._lastTap = {dateStr:dateStr, time:now};
                if(window.showToast) window.showToast('Doppio tocco per selezionare', 'info', 1500);
                return false;
            }
        };

        window.toggleSidebarFiltri = function(){
            let sidebar = document.getElementById('sidebarFiltriDestra');
            let calendarWrapper = document.getElementById('calendarWrapper');
            if(!sidebar) return;
            let isCollassata = sidebar.classList.contains('sidebar-collassata');
            let content = document.getElementById('sidebarContent');
            let titolo = document.getElementById('sidebarTitolo');
            let freccia = document.getElementById('sidebarFreccia');
            let icona = document.getElementById('sidebarIcona');
            let btnHeader = document.querySelector('.fc-sidebarToggle-button');
            
            if(isCollassata){
                sidebar.classList.remove('sidebar-collassata');
                sidebar.classList.add('sidebar-aperta');
                sidebar.style.width = '185px';
                sidebar.style.opacity = '1';
                sidebar.style.pointerEvents = 'auto';
                sidebar.style.padding = '10px';
                if(content){ content.style.display = 'flex'; content.style.flexDirection = 'column'; }
                if(titolo) titolo.style.display = 'inline';
                if(freccia){ freccia.style.display = 'inline'; freccia.textContent='✕'; }
                if(icona) icona.style.fontSize = '14px';
                if(btnHeader){ btnHeader.style.background = '#e0f2fe'; btnHeader.style.borderColor = '#0ea5e9'; }
            } else {
                sidebar.classList.add('sidebar-collassata');
                sidebar.classList.remove('sidebar-aperta');
                sidebar.style.width = '0';
                sidebar.style.opacity = '0';
                sidebar.style.pointerEvents = 'none';
                sidebar.style.padding = '0';
                if(content) content.style.display = 'none';
                if(titolo) titolo.style.display = 'none';
                if(freccia) freccia.style.display = 'none';
                if(icona) icona.style.fontSize = '18px';
                if(btnHeader){ btnHeader.style.background = '#f1f5f9'; btnHeader.style.borderColor = '#cbd5e1'; }
            }
            // Quando collassato, allarga calendario al 100%
            if(calendarWrapper){
                if(isCollassata){
                    // Sidebar aperta, calendario resta 100% ma sidebar overlay
                    calendarWrapper.style.width = '100%';
                } else {
                    // Sidebar collassata, calendario 100% allargato
                    calendarWrapper.style.width = '100%';
                    calendarWrapper.style.flex = '1';
                }
                // Ricalcola FullCalendar per allargare
                setTimeout(function(){ if(window.calendarioFC) window.calendarioFC.updateSize(); }, 350);
            }
        };
        window.toggleFiltriCollassabili = function(){
            let contenitore = document.getElementById('contenitoreFiltriCollassabile');
            if(!contenitore) return;
            let isHidden = contenitore.style.display === 'none' || contenitore.style.display === '' || window.getComputedStyle(contenitore).display === 'none';
            if(isHidden){
                contenitore.style.display = 'flex';
                contenitore.classList.add('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▲';
            } else {
                contenitore.style.display = 'none';
                contenitore.classList.remove('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▼';
            }
        };
        window._lastTap = {dateStr:null, time:0};
        window._isMobile = function(){ return window.innerWidth <= 900 || /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent); };
        window._handleMobileDoubleTap = function(dateStr, callback){
            if(!window._isMobile()){ callback(); return true; }
            let now = Date.now();
            if(window._lastTap.dateStr === dateStr && (now - window._lastTap.time) < 600){
                window._lastTap = {dateStr:null, time:0};
                callback();
                return true;
            } else {
                window._lastTap = {dateStr:dateStr, time:now};
                if(window.showToast) window.showToast('Doppio tocco per selezionare', 'info', 1500);
                return false;
            }
        };

        window.toggleSidebarFiltri = function(){
            let sidebar = document.getElementById('sidebarFiltriDestra');
            if(!sidebar) return;
            let isCollassata = sidebar.classList.contains('sidebar-collassata');
            let content = document.getElementById('sidebarContent');
            let titolo = document.getElementById('sidebarTitolo');
            let freccia = document.getElementById('sidebarFreccia');
            let icona = document.getElementById('sidebarIcona');
            let btnHeader = document.querySelector('.fc-sidebarToggle-button');
            if(isCollassata){
                sidebar.classList.remove('sidebar-collassata');
                sidebar.classList.add('sidebar-aperta');
                sidebar.style.width = '175px';
                if(content){ content.style.display = 'flex'; content.style.flexDirection = 'column'; }
                if(titolo) titolo.style.display = 'inline';
                if(freccia){ freccia.style.display = 'inline'; freccia.textContent='◀'; }
                if(icona) icona.style.fontSize = '14px';
                if(btnHeader){ btnHeader.style.background = '#e0f2fe'; btnHeader.style.borderColor = '#0ea5e9'; }
            } else {
                sidebar.classList.add('sidebar-collassata');
                sidebar.classList.remove('sidebar-aperta');
                sidebar.style.width = '44px';
                if(content) content.style.display = 'none';
                if(titolo) titolo.style.display = 'none';
                if(freccia) freccia.style.display = 'none';
                if(icona) icona.style.fontSize = '18px';
                if(btnHeader){ btnHeader.style.background = '#f1f5f9'; btnHeader.style.borderColor = '#cbd5e1'; }
            }
        };
        window.toggleFiltriCollassabili = function(){
            let contenitore = document.getElementById('contenitoreFiltriCollassabile');
            if(!contenitore) return;
            let isHidden = contenitore.style.display === 'none' || contenitore.style.display === '' || window.getComputedStyle(contenitore).display === 'none';
            if(isHidden){
                contenitore.style.display = 'flex';
                contenitore.classList.add('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▲';
            } else {
                contenitore.style.display = 'none';
                contenitore.classList.remove('aperta');
                let icona = document.getElementById('iconaToggleFiltri');
                if(icona) icona.textContent='▼';
            }
        };
        window._lastTap = {dateStr:null, time:0};
        window._isMobile = function(){ return window.innerWidth <= 900 || /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent); };
        window._handleMobileDoubleTap = function(dateStr, callback){
            if(!window._isMobile()){ callback(); return true; }
            let now = Date.now();
            if(window._lastTap.dateStr === dateStr && (now - window._lastTap.time) < 600){
                window._lastTap = {dateStr:null, time:0};
                callback();
                return true;
            } else {
                window._lastTap = {dateStr:dateStr, time:now};
                if(window.showToast) window.showToast('Doppio tocco per selezionare', 'info', 1500);
                return false;
            }
        };


        calendar.render();
        setTimeout(posizionaFiltroTecnico,200);

        let filtroSel = document.getElementById('filtroTecnicoSelect');
        if(filtroSel){
            filtroSel.addEventListener('change', function(){
                calendar.refetchEvents();
                let txt = (this.options[this.selectedIndex] && this.options[this.selectedIndex].text) || '';
                if(this.value) showToast(`Filtro tecnico: ${txt}`, 'info', 2000);
                else showToast('Filtro tecnico rimosso','success',1500);
            });
        }
        let filtroTipoSel = document.getElementById('filtroTipoSelect');
        if(filtroTipoSel){
            filtroTipoSel.addEventListener('change', function(){
                calendar.refetchEvents();
                let txt = (this.options[this.selectedIndex] && this.options[this.selectedIndex].text) || '';
                if(this.value) showToast(`Filtro: ${txt}`, 'info', 2000);
                else showToast('Filtro tutto','success',1500);
            });
        }
      });

      // SENIOR 2026 ADD: Pulsante MANUALE - modale con contenuto manuale_calendario.php - ADDITIVO - FIX CHIRURGICO
      // SENIOR 2026: MANUALE - X e pulsante Chiudi hanno identico funzionamento + elimina tasto stampa + manuale generale in stessa modale
      function apriManualeCalendario(){
          try{
              const modal = document.getElementById('modalManualeCalendario');
              const contenuto = document.getElementById('contenutoManualeCalendario');
              const titolo = document.getElementById('titoloManualeCalendario');
              if(!modal || !contenuto) return;
              if(titolo) titolo.textContent = '📘 MANUALE CALENDARIO';
              modal.style.display = 'block';
              modal.classList.add('show');
              document.body.classList.add('modal-open');
              contenuto.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">⏳ Caricamento manuale calendario...</div>';
              fetch('manuale_calendario.php', {cache:'no-store'})
                  .then(function(r){
                      if(!r.ok) throw new Error('HTTP '+r.status);
                      return r.text();
                  })
                  .then(function(html){
                      contenuto.innerHTML = html;
                      // SENIOR FIX CHIRURGICO: elimina tasto stampa + tasto A + tasto Manuale generale quando apri modale manuale
                      try{
                          contenuto.querySelectorAll('button').forEach(function(btn){
                              let txt = (btn.textContent || btn.innerText || '').toLowerCase().trim();
                              let txtRaw = (btn.textContent || '').trim();
                              if(txt.includes('stampa') || txt.includes('print') || txtRaw === 'A' || txtRaw === 'a' || txt === 'a' || txt.includes('manuale generale')){
                                  btn.remove();
                              }
                          });
                          // Rimuove specificamente tasto Manuale generale ovunque
                          contenuto.querySelectorAll('button, a').forEach(function(el){
                              let txt = (el.textContent || '').toLowerCase();
                              if(txt.includes('manuale generale')){
                                  el.remove();
                              }
                          });
                      }catch(e){}
                  })
                  .catch(function(err){
                      contenuto.innerHTML = '<div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:12px; color:#991b1b;">⚠️ Errore caricamento manuale: '+ (err.message||err) +'</div>';
                  });
          }catch(e){ console.error('apriManualeCalendario', e); }
      }
      function apriManualeGenerale(){
          try{
              const modal = document.getElementById('modalManualeCalendario');
              const contenuto = document.getElementById('contenutoManualeCalendario');
              const titolo = document.getElementById('titoloManualeCalendario');
              if(!modal || !contenuto) return;
              if(titolo) titolo.textContent = '📖 MANUALE GENERALE';
              modal.style.display = 'block';
              modal.classList.add('show');
              document.body.classList.add('modal-open');
              contenuto.innerHTML = '<div style="text-align:center; padding:20px; color:#64748b;">⏳ Caricamento manuale generale...</div>';
              fetch('manuale.php', {cache:'no-store'})
                  .then(function(r){
                      if(!r.ok) throw new Error('HTTP '+r.status);
                      return r.text();
                  })
                  .then(function(html){
                      contenuto.innerHTML = html;
                  })
                  .catch(function(err){
                      contenuto.innerHTML = '<div style="background:#fef2f2; border:1px solid #fecaca; border-radius:8px; padding:12px; color:#991b1b;">⚠️ Errore caricamento manuale generale: '+ (err.message||err) +'</div>';
                  });
          }catch(e){ console.error('apriManualeGenerale', e); }
      }
      function chiudiManualeCalendario(){
          try{
              const modal = document.getElementById('modalManualeCalendario');
              if(!modal) return;
              modal.classList.remove('show');
              modal.style.display = 'none';
              document.body.classList.remove('modal-open');
          }catch(e){ console.error(e); }
      }
      window.apriManualeCalendario = apriManualeCalendario;
      window.chiudiManualeCalendario = chiudiManualeCalendario;
      // Chiusura con ESC per modale manuale
      document.addEventListener('keydown', function(ev){
          if(ev.key === 'Escape'){
              const m = document.getElementById('modalManualeCalendario');
              if(m && m.style.display === 'block'){ chiudiManualeCalendario(); }
          }
      });

      function resetFiltroTecnico(){
          let sel=document.getElementById('filtroTecnicoSelect');
          let selTipo=document.getElementById('filtroTipoSelect');
          if(sel) sel.value='';
          if(selTipo) selTipo.value='';
          if(window.calendarioFC) window.calendarioFC.refetchEvents();
          showToast('Filtri rimossi','success',1500);
      }
      window.resetFiltroTecnico = resetFiltroTecnico;
    </script>

<div id="toastContainer"></div>
<div id="noteTooltip"></div>

<!-- LOCK INTERVENTO SYSTEM - SENIOR 2026 - FIXED v9 -->
<input type="hidden" id="lock_token_input_global" name="lock_token" value="">
<script src="lock_intervento.js?v=9"></script>
<script>
document.addEventListener('DOMContentLoaded', function(){
    try {
        document.querySelectorAll('form').forEach(function(f){
            var azione = f.querySelector('input[name="azione"]');
            if (azione && azione.value === 'modifica') {
                if (!f.querySelector('input[name="lock_token"]')) {
                    var inp = document.createElement('input');
                    inp.type='hidden'; inp.name='lock_token'; inp.value=window.LOCK_TOKEN||'';
                    f.appendChild(inp);
                }
            }
        });
    } catch(e){}
});
</script>
</body>
</html>

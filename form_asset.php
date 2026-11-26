<?php
/**
 * asset.php - Gestionale Asset v9 Senior
 * - Colonna revisione giallo chiaro solo colonna
 * - ID solo in modale
 * - Pulsante per ogni riga -> modale intervento revisione identica a calendario.php evento revisione
 */
session_start();

// =========================================================
// PROTEZIONE LOGIN - solo utenti loggati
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
    $isApi = isset($_GET['api'])
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Non autorizzato. Effettua il login.']);
        exit;
    }

    // 2) Pagina normale e POST: redirect al login con ritorno qui
    //    Cambia 'login.php' se la tua pagina di login si chiama diversamente.
    $returnUrl = $_SERVER['REQUEST_URI'] ?? 'form_asset.php';
    header('Location: login.php?redirect=' . urlencode($returnUrl));
    exit;
}

require_once __DIR__ . '/db.php';
require __DIR__ . '/presenza.php';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
function esc($s){ return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }

// API get_asset
if (isset($_GET['api']) && $_GET['api'] === 'get_asset' && isset($_GET['id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $id = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id WHERE a.id=:id LIMIT 1");
    $stmt->execute([':id'=>$id]);
    $row=$stmt->fetch();
    if(!$row){ http_response_code(404); echo json_encode(['error'=>'Asset non trovato']); exit; }
    echo json_encode($row); exit;
}
if (isset($_GET['api']) && $_GET['api'] === 'search_articoli') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    try {
        if ($q === '') {
            $stmt = $pdo->prepare("SELECT codice, descrizione, listino, um FROM articoli ORDER BY codice ASC LIMIT 50");
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare("SELECT codice, descrizione, listino, um FROM articoli WHERE codice LIKE :q OR descrizione LIKE :q ORDER BY codice ASC LIMIT 50");
            $stmt->execute([':q'=>'%'.$q.'%']);
        }
        echo json_encode($stmt->fetchAll());
    } catch(Exception $e){ echo json_encode([]); }
    exit;
}
if (isset($_GET['api']) && $_GET['api'] === 'search_clienti') {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    try {
        if ($q === '') {
            $stmt = $pdo->prepare("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale ASC LIMIT 50");
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare("SELECT id, ragione_sociale FROM clienti WHERE ragione_sociale LIKE :q OR codice LIKE :q ORDER BY ragione_sociale ASC LIMIT 50");
            $stmt->execute([':q'=>'%'.$q.'%']);
        }
        echo json_encode($stmt->fetchAll());
    } catch(Exception $e){ echo json_encode([]); }
    exit;
}
// API asset per cliente (per modale intervento)
if (isset($_GET['api']) && $_GET['api'] === 'assets_by_cliente') {
    header('Content-Type: application/json; charset=utf-8');
    $cid = (int)($_GET['cliente_id'] ?? 0);
    if($cid<=0){ echo json_encode([]); exit; }
    $stmt=$pdo->prepare("SELECT id, codice, descrizione, marca, modello, data_revisione, garanzia, appuntamento FROM asset WHERE cliente_id=:cid AND attivo=1 ORDER BY codice ASC");
    $stmt->execute([':cid'=>$cid]);
    echo json_encode($stmt->fetchAll());
    exit;
}

$feedback=null; $feedback_type=null;

// SALVATAGGIO INTERVENTO REVISIONE (da modale asset)
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['action']) && $_POST['action']==='save_intervento_revisione') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
        $feedback="Token non valido."; $feedback_type="error";
    } else {
        $cliente_id = intval($_POST['cliente_id'] ?? 0);
        if($cliente_id<=0){ $feedback="Cliente obbligatorio per intervento."; $feedback_type="error"; }
        else {
            $data_intervento = $_POST['data_intervento'] ?? date('Y-m-d\TH:i');
            // converte datetime-local in Y-m-d H:i:s
            try{
                $dt = new DateTime($data_intervento);
                $data_sql = $dt->format('Y-m-d H:i:s');
            }catch(Exception $e){ $data_sql = date('Y-m-d H:i:s'); }
            $accettatore = trim($_POST['accettatore'] ?? '');
            $accettatore = $accettatore!=='' ? $accettatore : null;
            $tecnico_id = intval($_POST['tecnico_id'] ?? 0);
            $servizio_id = intval($_POST['servizio_id'] ?? 0);
            $tipo_id = intval($_POST['tipo_id'] ?? 0);
            $stato = intval($_POST['stato'] ?? 0);
            $ore = floatval($_POST['ore_da_fatturare'] ?? 0.25);
            $costo = floatval($_POST['costo'] ?? 0.0);
            $note = trim($_POST['note'] ?? '');
            $note_extra = trim($_POST['note_extra'] ?? '');
            if($note_extra!=='' && strpos($note, $note_extra)===false){
                $note = $note . "\n\n--- Note aggiuntive ---\n" . $note_extra;
            }
            $da_fatturare = isset($_POST['da_fatturare']) ? 1 : 0;
            $asset_ids = $_POST['asset_ids'] ?? [];
            $data_chiusura = ($stato===1) ? date('Y-m-d H:i:s') : null;
            $uploadPath=null;
            $dir = __DIR__ . '/uploads/'; if(!is_dir($dir)) mkdir($dir,0755, true);
            $htaccess=$dir.'.htaccess'; if(!file_exists($htaccess)) file_put_contents($htaccess,"php_flag engine off\n<FilesMatch \"\.php.*$\">\nDeny from all\n</FilesMatch>\n");
            if(isset($_FILES['allegato']) && $_FILES['allegato']['error']===UPLOAD_ERR_OK){
                $allowedExt=['jpg','jpeg','png','gif','pdf','webp']; $allowedMime=['image/jpeg','image/png','image/gif','application/pdf','image/webp'];
                $ext=strtolower(pathinfo($_FILES['allegato']['name'], PATHINFO_EXTENSION));
                $finfo=finfo_open(FILEINFO_MIME_TYPE); $mime=finfo_file($finfo, $_FILES['allegato']['tmp_name']); finfo_close($finfo);
                if(in_array($ext,$allowedExt) && in_array($mime,$allowedMime)){
                    $uploadPath='uploads/doc_'.time().'_'.bin2hex(random_bytes(6)).'.'.$ext;
                    move_uploaded_file($_FILES['allegato']['tmp_name'], __DIR__.'/'.$uploadPath);
                }
            }
            try{
                $stmt=$pdo->prepare("INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore_da_fatturare, data_intervento, data_chiusura, costo, allegato_path) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$cliente_id, $accettatore, $tecnico_id?:null, $servizio_id?:null, $tipo_id?:null, $stato, $note, $da_fatturare, $ore, $data_sql, $data_chiusura, $costo, $uploadPath]);
                $new_id=$pdo->lastInsertId();
                foreach($asset_ids as $aid){
                    $aid=intval($aid); if($aid<=0) continue;
                    $pdo->prepare("INSERT OR IGNORE INTO interventi_asset (intervento_id, asset_id) VALUES (?,?)")->execute([$new_id,$aid]);
                    try{ $pdo->prepare("UPDATE asset SET appuntamento=1 WHERE id=?")->execute([$aid]); }catch(Exception $e){}
                }
                $feedback="Intervento #{$new_id} creato per revisione - asset impostato a SI (giallo chiaro)"; $feedback_type="success";
            }catch(Exception $e){ $feedback="Errore creazione intervento: ".esc($e->getMessage()); $feedback_type="error"; }
        }
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['action']) && $_POST['action']==='save_asset') {
    if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) { $feedback="Token non valido."; $feedback_type="error"; }
    else {
        $id = isset($_POST['id']) && $_POST['id']!=='' ? (int)$_POST['id'] : null;
        $cliente_id = !empty($_POST['cliente_id']) ? (int)$_POST['cliente_id'] : null;
        $codice = trim($_POST['codice'] ?? '');
        $descrizione = trim($_POST['descrizione'] ?? '');
        $matricola = trim($_POST['matricola'] ?? '');
        $data_installazione = !empty($_POST['data_installazione']) ? $_POST['data_installazione'] : null;
        $data_revisione = !empty($_POST['data_revisione']) ? $_POST['data_revisione'] : null;
        $periodicita_raw = trim($_POST['periodicita'] ?? '');
        $periodicita='';
        if($periodicita_raw!==''){ if(!preg_match('/^\d{1,2}$/',$periodicita_raw)){ $feedback="Periodicità non valida."; $feedback_type="error"; } else $periodicita=$periodicita_raw; }
        $marca=trim($_POST['marca'] ?? ''); $modello=trim($_POST['modello'] ?? '');
        $appuntamento=isset($_POST['appuntamento']) && $_POST['appuntamento']=='1'?1:0;
        $note=trim($_POST['note'] ?? ''); $link=trim($_POST['link'] ?? '');
        $garanzia=!empty($_POST['garanzia'])?$_POST['garanzia']:null;
        $attivo=isset($_POST['attivo']) && $_POST['attivo']=='1'?1:0;
        if(!$feedback){
            if(empty($cliente_id) && $codice===''){ $feedback="Attenzione: i campi Cliente e Codice asset sono obbligatori."; $feedback_type="error"; }
            elseif(empty($cliente_id)){ $feedback="Il campo Cliente è obbligatorio."; $feedback_type="error"; }
            elseif($codice===''){ $feedback="Il campo Codice asset è obbligatorio."; $feedback_type="error"; }
        }
        if(!$feedback){
            foreach(['data_installazione'=>$data_installazione,'data_revisione'=>$data_revisione,'garanzia'=>$garanzia] as $k=>$v){
                if($v!==null && $v!==''){ $d=DateTime::createFromFormat('Y-m-d',$v); if(!$d || $d->format('Y-m-d')!==$v){ $feedback="Data non valida per $k"; $feedback_type="error"; break; } }
            }
        }
        if(!$feedback && $codice!==''){
            try{
                $sqlDup="SELECT id FROM asset WHERE codice=:codice AND COALESCE(matricola,'')=COALESCE(:matricola,'') ";
                $paramsDup=[':codice'=>$codice,':matricola'=>$matricola];
                if($id){ $sqlDup.=" AND id!=:id"; $paramsDup[':id']=$id; }
                $stmtDup=$pdo->prepare($sqlDup); $stmtDup->execute($paramsDup);
                if($dup=$stmtDup->fetch()){ $feedback="Esiste già un altro asset (#{$dup['id']}) con stesso Codice e Matricola."; $feedback_type="error"; }
            }catch(Exception $e){}
        }
        if(!$feedback){
            try{
                if($id){
                    $stmt=$pdo->prepare("UPDATE asset SET cliente_id=:cliente_id,codice=:codice,descrizione=:descrizione,matricola=:matricola,data_installazione=:data_installazione,data_revisione=:data_revisione,periodicita=:periodicita,marca=:marca,modello=:modello,appuntamento=:appuntamento,note=:note,link=:link,garanzia=:garanzia,attivo=:attivo WHERE id=:id");
                    $stmt->execute([':cliente_id'=>$cliente_id,':codice'=>$codice?:null,':descrizione'=>$descrizione?:null,':matricola'=>$matricola?:null,':data_installazione'=>$data_installazione,':data_revisione'=>$data_revisione,':periodicita'=>$periodicita==='' ? null : $periodicita,':marca'=>$marca?:null,':modello'=>$modello?:null,':appuntamento'=>$appuntamento,':note'=>$note?:null,':link'=>$link?:null,':garanzia'=>$garanzia,':attivo'=>$attivo,':id'=>$id]);
                    $feedback="Asset #{$id} aggiornato."; $feedback_type="success";
                }else{
                    $stmt=$pdo->prepare("INSERT INTO asset (cliente_id,codice,descrizione,matricola,data_installazione,data_revisione,periodicita,marca,modello,appuntamento,note,link,garanzia,attivo) VALUES (:cliente_id,:codice,:descrizione,:matricola,:data_installazione,:data_revisione,:periodicita,:marca,:modello,:appuntamento,:note,:link,:garanzia,:attivo)");
                    $stmt->execute([':cliente_id'=>$cliente_id,':codice'=>$codice?:null,':descrizione'=>$descrizione?:null,':matricola'=>$matricola?:null,':data_installazione'=>$data_installazione,':data_revisione'=>$data_revisione,':periodicita'=>$periodicita==='' ? null : $periodicita,':marca'=>$marca?:null,':modello'=>$modello?:null,':appuntamento'=>$appuntamento,':note'=>$note?:null,':link'=>$link?:null,':garanzia'=>$garanzia,':attivo'=>$attivo]);
                    $newId=$pdo->lastInsertId(); $feedback="Nuovo asset #{$newId} creato."; $feedback_type="success";
                }
            }catch(PDOException $e){ $feedback="Errore: ".htmlspecialchars($e->getMessage()); $feedback_type="error"; }
        }
    }
}

$clienti=$pdo->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();
$clientiMap=[]; foreach($clienti as $cc) $clientiMap[$cc['id']]=$cc['ragione_sociale'];
$tecnici=$pdo->query("SELECT id, nome FROM tecnici ORDER BY nome ASC")->fetchAll();
$servizi=$pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio ASC")->fetchAll();
$tipi=$pdo->query("SELECT id, tipo FROM tipi_intervento ORDER BY tipo ASC")->fetchAll();
$asset_all_tutti=$pdo->query("SELECT id, cliente_id, codice, descrizione, marca, modello, data_revisione, garanzia, appuntamento FROM asset WHERE attivo=1 ORDER BY codice ASC")->fetchAll();

$filters=[
    'cliente_id'=>$_GET['cliente_id'] ?? '',
    'codice'=>trim($_GET['codice'] ?? ''),
    'descrizione'=>trim($_GET['descrizione'] ?? ''),
    'matricola'=>trim($_GET['matricola'] ?? ''),
    'marca'=>trim($_GET['marca'] ?? ''),
    'modello'=>trim($_GET['modello'] ?? ''),
    'periodicita'=>trim($_GET['periodicita'] ?? ''),
    'appuntamento'=>$_GET['appuntamento'] ?? '',
    'attivo'=>$_GET['attivo'] ?? '',
    'data_installazione_da'=>$_GET['data_installazione_da'] ?? '',
    'data_installazione_a'=>$_GET['data_installazione_a'] ?? '',
    'data_revisione_da'=>$_GET['data_revisione_da'] ?? '',
    'data_revisione_a'=>$_GET['data_revisione_a'] ?? '',
    'garanzia_da'=>$_GET['garanzia_da'] ?? '',
    'garanzia_a'=>$_GET['garanzia_a'] ?? '',
    'search'=>trim($_GET['search'] ?? ''),
];
$where=[]; $params=[];
if($filters['cliente_id']!=='' && ctype_digit($filters['cliente_id'])){ $where[]="a.cliente_id=:cliente_id"; $params[':cliente_id']=(int)$filters['cliente_id']; }
if($filters['codice']!==''){ $where[]="a.codice LIKE :codice"; $params[':codice']='%'.$filters['codice'].'%'; }
if($filters['descrizione']!==''){ $where[]="a.descrizione LIKE :descrizione"; $params[':descrizione']='%'.$filters['descrizione'].'%'; }
if($filters['matricola']!==''){ $where[]="a.matricola LIKE :matricola"; $params[':matricola']='%'.$filters['matricola'].'%'; }
if($filters['marca']!==''){ $where[]="a.marca LIKE :marca"; $params[':marca']='%'.$filters['marca'].'%'; }
if($filters['modello']!==''){ $where[]="a.modello LIKE :modello"; $params[':modello']='%'.$filters['modello'].'%'; }
if($filters['periodicita']!==''){ $where[]="a.periodicita=:periodicita"; $params[':periodicita']=$filters['periodicita']; }
if($filters['appuntamento']!=='' && in_array($filters['appuntamento'],['0','1'],true)){ $where[]="a.appuntamento=:appuntamento"; $params[':appuntamento']=(int)$filters['appuntamento']; }
if($filters['attivo']!=='' && in_array($filters['attivo'],['0','1'],true)){ $where[]="a.attivo=:attivo"; $params[':attivo']=(int)$filters['attivo']; }
if($filters['data_installazione_da']!==''){ $where[]="a.data_installazione>=:di_da"; $params[':di_da']=$filters['data_installazione_da']; }
if($filters['data_installazione_a']!==''){ $where[]="a.data_installazione<=:di_a"; $params[':di_a']=$filters['data_installazione_a']; }
if($filters['data_revisione_da']!==''){ $where[]="a.data_revisione>=:dr_da"; $params[':dr_da']=$filters['data_revisione_da']; }
if($filters['data_revisione_a']!==''){ $where[]="a.data_revisione<=:dr_a"; $params[':dr_a']=$filters['data_revisione_a']; }
if($filters['garanzia_da']!==''){ $where[]="a.garanzia>=:gar_da"; $params[':gar_da']=$filters['garanzia_da']; }
if($filters['garanzia_a']!==''){ $where[]="a.garanzia<=:gar_a"; $params[':gar_a']=$filters['garanzia_a']; }
if($filters['search']!==''){ $where[]="(a.note LIKE :search OR a.link LIKE :search OR a.descrizione LIKE :search OR a.codice LIKE :search)"; $params[':search']='%'.$filters['search'].'%'; }
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$allowedSort=['cliente'=>'c.ragione_sociale','installazione'=>'a.data_installazione','revisione'=>'a.data_revisione','garanzia'=>'a.garanzia','id'=>'a.id'];
$sortField=$_GET['sort'] ?? 'id';
$sortDir=strtoupper($_GET['dir'] ?? 'DESC')==='ASC' ? 'ASC' : 'DESC';
$orderBy=$allowedSort[$sortField] ?? 'a.id DESC';
if(isset($allowedSort[$sortField])) $orderBy=$allowedSort[$sortField]." $sortDir"; else $orderBy="a.id DESC";
$sql="SELECT a.*, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id $whereSql ORDER BY $orderBy LIMIT 1000";
$stmt=$pdo->prepare($sql); $stmt->execute($params); $assets=$stmt->fetchAll(); $totalCount=count($assets);
$activeFilters=[];
if($filters['cliente_id']!=='' && isset($clientiMap[(int)$filters['cliente_id']])) $activeFilters[]=['label'=>'Cliente','value'=>$clientiMap[(int)$filters['cliente_id']]];
if($filters['codice']!=='') $activeFilters[]=['label'=>'Codice','value'=>$filters['codice']];
if($filters['descrizione']!=='') $activeFilters[]=['label'=>'Descrizione','value'=>$filters['descrizione']];
if($filters['matricola']!=='') $activeFilters[]=['label'=>'Matricola','value'=>$filters['matricola']];
if($filters['marca']!=='') $activeFilters[]=['label'=>'Marca','value'=>$filters['marca']];
if($filters['modello']!=='') $activeFilters[]=['label'=>'Modello','value'=>$filters['modello']];
if($filters['periodicita']!=='') $activeFilters[]=['label'=>'Periodicità','value'=>$filters['periodicita'].' mesi'];
if($filters['appuntamento']!=='') $activeFilters[]=['label'=>'Appuntamento','value'=>$filters['appuntamento']=='1'?'Sì':'No'];
if($filters['attivo']!=='') $activeFilters[]=['label'=>'Attivo','value'=>$filters['attivo']=='1'?'Attivo':'Non attivo'];
if($filters['data_installazione_da']!=='' || $filters['data_installazione_a']!=='') $activeFilters[]=['label'=>'Installazione','value'=>trim($filters['data_installazione_da'].' → '.$filters['data_installazione_a'],' →')];
if($filters['data_revisione_da']!=='' || $filters['data_revisione_a']!=='') $activeFilters[]=['label'=>'Revisione','value'=>trim($filters['data_revisione_da'].' → '.$filters['data_revisione_a'],' →')];
if($filters['garanzia_da']!=='' || $filters['garanzia_a']!=='') $activeFilters[]=['label'=>'Garanzia','value'=>trim($filters['garanzia_da'].' → '.$filters['garanzia_a'],' →')];
if($filters['search']!=='') $activeFilters[]=['label'=>'Ricerca','value'=>$filters['search']];
function sortIcon($field,$currentSort,$currentDir){
    if($currentSort!==$field) return '<span style="opacity:.3">↕</span>';
    return $currentDir==='ASC' ? '▲' : '▼';
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestione Asset</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<style>
:root{--bg:#f6f7f9;--card:#fff;--border:#e5e7eb;--text:#111827;--text-muted:#6b7280;--primary:#111827;--accent:#0ea5e9;--shadow:0 1px 3px rgba(0,0,0,.07);--radius:12px;--radius-sm:8px}
*{box-sizing:border-box}
body{margin:0;font-family:'Inter',system-ui,sans-serif;background:var(--bg);color:var(--text);line-height:1.5}
.mono{font-family:'JetBrains Mono',monospace}
.header{background:var(--card);border-bottom:1px solid var(--border);position:sticky;top:0;z-index:40}
.header-inner{max-width:1400px;margin:0 auto;padding:16px 24px;display:flex;align-items:center;justify-content:space-between;gap:16px}
.brand{display:flex;align-items:center;gap:12px}
.brand-icon{width:40px;height:40px;border-radius:10px;background:var(--primary);color:#fff;display:grid;place-items:center;font-weight:800}
.brand h1{margin:0;font-size:18px;font-weight:800}
.brand p{margin:0;font-size:13px;color:var(--text-muted)}
.header-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.btn{appearance:none;border:1px solid var(--border);background:var(--card);padding:9px 16px;border-radius:var(--radius-sm);font:600 14px 'Inter';cursor:pointer;display:inline-flex;align-items:center;gap:8px;transition:.15s}
.btn:hover{border-color:#d1d5db;transform:translateY(-1px)}
.btn-primary{background:var(--primary);color:#fff;border-color:var(--primary)}
.btn-accent{background:#0ea5e9;color:#fff;border-color:#0ea5e9}
.btn-ghost{border-color:transparent;background:transparent}
.btn-rev{background:#fef9c3;color:#854d0e;border:1.5px solid #facc15;padding:5px 10px;font-size:12px;font-weight:700;border-radius:8px}
.btn-rev:hover{background:#fef08a;transform:translateY(-1px)}
.btn-rev-mini{padding:3px 7px !important;font-size:10px !important;font-weight:800 !important;letter-spacing:.02em;border-radius:6px !important;line-height:1.1 !important;min-height:22px !important;height:auto !important;display:inline-flex !important;align-items:center !important;gap:3px !important;box-shadow:0 1px 2px rgba(0,0,0,.06)}
.btn-rev-mini:disabled{opacity:.45;cursor:not-allowed;pointer-events:none}
.btn-rev-mini.busy{pointer-events:none;opacity:.6}

.badge{display:inline-flex;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700}
.badge-success{background:#ecfdf5;color:#059669;border:1px solid #a7f3d0}
.badge-muted{background:#f3f4f6;color:var(--text-muted);border:1px solid var(--border)}
.badge-warn{background:#fef3c7;color:#92400e;border:1px solid #fde68a}
.container{max-width:1400px;margin:0 auto;padding:24px}
.card{background:var(--card);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow)}
.alert{padding:12px 16px;border-radius:var(--radius-sm);font-size:14px;margin-bottom:16px;display:flex;gap:10px;align-items:center;border:1px solid}
.alert-success{background:#ecfdf5;border-color:#a7f3d0;color:#065f46}
.alert-error{background:#fef2f2;border-color:#fecaca;color:#991b1b;font-weight:600}
label{font-size:11px;font-weight:800 !important;color:#0f172a !important;text-transform:uppercase;letter-spacing:.05em;display:block;margin-bottom:4px}
.filters-card{overflow:hidden;margin-bottom:16px}
.filters-header{padding:16px 20px;display:flex;justify-content:space-between;align-items:center;cursor:pointer;user-select:none;background:linear-gradient(180deg,#f0f9ff 0%,#e0f2fe 100%)}
.filters-header h2{margin:0;font-size:14px;font-weight:800}
.filters-toggle{transition:transform .2s}
.filters-header.open .filters-toggle{transform:rotate(180deg)}
.filters-body{display:none;padding:20px;background:#fcfdff}
.filters-body.open{display:block}
.filters-grid{display:grid;gap:14px;grid-template-columns:repeat(12,1fr)}
.field{grid-column:span 3;display:flex;flex-direction:column;gap:6px}
.field.span-2{grid-column:span 2}.field.span-3{grid-column:span 3}.field.span-4{grid-column:span 4}.field.span-6{grid-column:span 6}.field.span-12{grid-column:span 12}.field.span-1{grid-column:span 1}
@media(max-width:1100px){.field{grid-column:span 4}}
@media(max-width:780px){.field{grid-column:span 6}.filters-grid{grid-template-columns:repeat(6,1fr)}}
.input,.select,.textarea{width:100%;padding:10px 12px;border:1px solid var(--border);border-radius:var(--radius-sm);font:500 14px 'Inter';background:#fff;transition:.15s;color:var(--text)}
.input:focus,.select:focus,.textarea:focus{outline:none;border-color:#0ea5e9;box-shadow:0 0 0 3px rgba(14,165,233,.15)}
.textarea{resize:vertical;min-height:80px}
.filter-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:18px;padding-top:16px;border-top:1px solid var(--border)}
.active-filters-bar{margin-bottom:16px;padding:12px 16px;background:linear-gradient(180deg,#f0f9ff 0%,#e0f2fe 100%);border:1px solid #bae6fd;border-radius:var(--radius-sm);display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.filter-chip{display:inline-flex;align-items:center;gap:6px;padding:5px 10px;background:#fff;border:1px solid #bae6fd;border-radius:999px;font-size:12px;font-weight:600;color:#0c4a6e}
.filter-chip strong{font-weight:800}
.table-wrap{overflow:auto;border-radius:var(--radius);border:1px solid var(--border);background:#e0f2fe}
.table-meta{padding:14px 20px;display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid var(--border);background:#fff;font-size:13px;color:var(--text-muted);flex-wrap:wrap;gap:10px}
table{width:100%;border-collapse:collapse;font-size:14px;min-width:1300px;background:#f0f9ff}
thead th{text-align:left;font-size:11px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#0c4a6e;background:linear-gradient(180deg,#e0f7ff 0%,#bae6fd 50%,#7dd3fc 100%);padding:13px 14px;border-bottom:2px solid #7dd3fc;position:sticky;top:0;z-index:2;white-space:nowrap;cursor:pointer;user-select:none}
thead th.sortable:hover{background:linear-gradient(180deg,#bae6fd 0%,#7dd3fc 100%)}
thead th.no-sort{cursor:default}
tbody td{padding:11px 14px;border-bottom:1px solid #cbd5e1;vertical-align:top}
tbody tr{background:#fff;cursor:pointer;transition:background .15s}
tbody tr:nth-child(even){background:#f0f9ff}
tbody tr:hover{background:#e0f2fe !important}
.cell-code{font-family:'JetBrains Mono',monospace;font-weight:600;font-size:13px}
.cell-desc{max-width:260px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.revisione-col-highlight{background:#fef9c3 !important;font-weight:700;border:1px solid #fde68a !important;border-radius:6px}
.autocomplete-wrapper{position:relative}
.autocomplete-list{position:absolute;top:100%;left:0;right:0;z-index:60;background:#fff;border:1px solid #bae6fd;border-radius:10px;box-shadow:0 10px 20px rgba(0,0,0,.12);max-height:320px;overflow:auto;display:none;margin-top:4px}
.autocomplete-list.open{display:block}
.autocomplete-item{padding:10px 12px;cursor:pointer;display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid #f1f5f9;transition:.12s}
.autocomplete-item:last-child{border-bottom:none}
.autocomplete-item:hover,.autocomplete-item.active{background:linear-gradient(180deg,#f0f9ff 0%,#e0f2fe 100%)}
.autocomplete-item .code{font-family:'JetBrains Mono',monospace;font-weight:800;color:#0c4a6e;font-size:13px}
.autocomplete-item .desc{font-size:12px;color:#334155;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:280px}
.autocomplete-item .meta{font-size:11px;color:#64748b}
.autocomplete-empty{padding:12px;text-align:center;color:#64748b;font-size:12px}
.clear-btn{position:absolute;right:8px;top:50%;transform:translateY(-50%);width:22px;height:22px;border-radius:50%;border:1px solid #e5e7eb;background:#f9fafb;color:#6b7280;font-size:12px;font-weight:700;display:none;align-items:center;justify-content:center;cursor:pointer;transition:.15s;z-index:5}
.clear-btn:hover{background:#fee2e2;border-color:#fecaca;color:#dc2626}
.clear-btn.visible{display:flex}
.input-with-clear{padding-right:36px !important}
.modal-backdrop{position:fixed;inset:0;background:rgba(14,65,100,.45);backdrop-filter:blur(4px);display:none;align-items:center;justify-content:center;z-index:100;padding:20px}
.modal-backdrop.open{display:flex}
.modal{background:linear-gradient(180deg,#f0f9ff 0%,#e0f2fe 60%,#bae6fd 100%);border:1px solid #7dd3fc;border-radius:16px;box-shadow:0 10px 15px -3px rgba(0,0,0,.1);width:100%;max-width:860px;max-height:90vh;overflow:hidden;display:flex;flex-direction:column;animation:slideUp .22s ease}
@keyframes slideUp{from{opacity:0;transform:translateY(12px)} to{opacity:1;transform:translateY(0)}}
.modal-head{padding:18px 22px;border-bottom:1px solid #bae6fd;display:flex;justify-content:space-between;align-items:center;background:linear-gradient(180deg,#e0f7ff 0%,#bae6fd 100%)}
.modal-head h3{margin:0;font-size:16px;font-weight:800;color:#0c4a6e}
.modal-body{padding:20px 22px;overflow:auto;background:rgba(255,255,255,.78)}
.modal-foot{padding:16px 22px;border-top:1px solid #bae6fd;display:flex;justify-content:flex-end;gap:10px;background:linear-gradient(0deg,#e0f2fe 0%,#f0f9ff 100%)}
.modal-grid{display:grid;grid-template-columns:repeat(12,1fr);gap:14px}
.checkbox-row{display:flex;gap:20px;align-items:center;padding:8px 0}
.check{display:flex;align-items:center;gap:8px;font-size:14px;font-weight:700;cursor:pointer}
.check input{width:18px;height:18px;accent-color:#0ea5e9}
.live-indicator{display:inline-flex;align-items:center;gap:6px;font-size:11px;color:#0ea5e9;font-weight:800;opacity:0;transition:.2s}
.live-indicator.active{opacity:1}
.live-dot{width:6px;height:6px;background:#0ea5e9;border-radius:50%;animation:pulse 1s infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.4}}
.required{color:#dc2626;font-weight:800}
/* MODALE INTERVENTO REVISIONE - identica a calendario.php */
.modal-nuovo-overlay{position:fixed;inset:0;z-index:10002;background:rgba(15,23,42,0.65);backdrop-filter:blur(6px);display:none;overflow-y:auto;overflow-x:hidden;padding:12px;align-items:flex-start;justify-content:center;box-sizing:border-box;height:100vh;height:100dvh;-webkit-overflow-scrolling:touch}
.modal-nuovo-overlay.show{display:flex !important}
.modal-nuovo-content{background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 35%, #f8fcff 70%, #ffffff 100%);width:98%;max-width:1120px;border-radius:16px;border:1.5px solid #bae6fd;box-shadow:0 20px 50px rgba(14,165,233,0.15), 0 8px 20px rgba(0,0,0,0.08);margin:10px auto;max-height:none;height:auto;overflow:visible;display:block}
.modal-nuovo-inner{background:linear-gradient(180deg, rgba(224,247,255,0.9) 0%, rgba(240,249,255,0.8) 40%, rgba(248,252,255,0.6) 100%);padding:18px;overflow:visible;overflow-x:hidden;display:block;-webkit-overflow-scrolling:touch;max-height:none;min-height:0;border-radius:12px}
.form-grid{display:grid;grid-template-columns:repeat(12,1fr);gap:12px}
.form-group{grid-column:span 3;display:flex;flex-direction:column;gap:4px}
.fg-data{grid-column:span 3} .fg-cliente{grid-column:span 4} .fg-accettatore{grid-column:span 2} .fg-tecnico{grid-column:span 2} .fg-servizio{grid-column:span 3}
.fg-dettagli{grid-column:span 5;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;background:#fff;border:1.5px solid #06b6d4;border-radius:8px;padding:10px}
.fg-asset{grid-column:1 / -1;margin-top:6px;border:1.5px solid #06b6d4;border-radius:8px;padding:10px;background:#f8feff}
.fg-finale{grid-column:1 / -1;display:flex;flex-direction:column;gap:12px;background:#ffffff;border:2px solid #007bff;border-radius:10px;padding:12px}
.det-col{display:flex;flex-direction:column;gap:4px;flex:1}
.det-col-ore,.det-col-costo,.det-col-fattura{flex:0 0 auto}
.close-nuovo{float:right;font-size:28px;font-weight:bold;cursor:pointer;color:#aaa;line-height:20px}
.close-nuovo:hover{color:#000}
.btn-scanner{display:inline-block;background:#6f42c1;font-size:10px;padding:4px 8px;border-radius:3px;border:none;color:#fff;cursor:pointer;font-weight:bold;width:auto}
.toast-prof{pointer-events:auto;display:flex;align-items:flex-start;gap:12px;padding:14px 16px;border-radius:12px;font-family:Inter,system-ui,sans-serif;font-size:13.5px;font-weight:500;line-height:1.45;box-shadow:0 10px 25px rgba(0,0,0,0.12),0 4px 12px rgba(0,0,0,0.08);border:1px solid rgba(0,0,0,0.06);border-left-width:4px;backdrop-filter:blur(8px);animation:toastSlideInRight 0.48s cubic-bezier(0.16,1,0.3,1) forwards;position:relative;overflow:hidden;word-wrap:break-word}
#toastContainer{position:fixed;top:20px;right:20px;z-index:10005;display:flex;flex-direction:column;gap:12px;pointer-events:none;max-width:420px;width:calc(100vw - 32px)}
@keyframes toastSlideInRight{from{transform:translateX(120%);opacity:0}to{transform:translateX(0);opacity:1}}
@keyframes toastSlideOutRight{from{transform:translateX(0);opacity:1}to{transform:translateX(120%);opacity:0}}
.toast-prof.toast-warning{background:#fffbeb;color:#78350f;border-left-color:#f59e0b;border-color:#fde68a}
.toast-prof.toast-info{background:#eff6ff;color:#1e3a8a;border-left-color:#3b82f6;border-color:#bfdbfe}
@media(max-width:900px){.form-group{grid-column:span 6} .fg-dettagli{grid-column:1 / -1}}

/* SENIOR - readonly note e asset - celeste chiarissimo */
.readonly-field{background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%) !important;border:1.5px solid #bae6fd !important;color:#0c4a6e !important;cursor:not-allowed !important;opacity:.95}
.readonly-field:focus{outline:none !important;box-shadow:0 0 0 3px rgba(14,165,233,.1) !important}
.asset-readonly{pointer-events:none !important;opacity:.85}
.asset-readonly input[type=checkbox]{pointer-events:none}
.asset-selected-card{background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%) !important;border:1.5px solid #7dd3fc !important;box-shadow:0 2px 6px rgba(14,165,233,.12) !important}



/* ==========================================================
   SENIOR MOBILE OPTIMIZATION - SOLO FORM ASSET v9 FIXED
   Portrait + Landscape - NON TOCCA #modalInterventoRevisione
   ========================================================== */

/* --- BASE: anti-zoom iOS + touch target --- */
@media screen and (max-width: 768px){
  input, select, textarea{ font-size: 16px !important; }
  .btn{ min-height: 42px !important; }
  .check{ min-height: 44px !important; }
}

/* --- PORTRAIT ≤767px --- */


/* =========================================================
   SENIOR MOBILE OPTIMIZATION - SOLO FORM ASSET - DEFINITIVO
   Portrait + Landscape - NON TOCCA #articoliModal, #calendarModal, #manualeModal
   ========================================================= */

/* --- BASE anti-zoom iOS --- */
@media screen and (max-width: 768px){
  input, select, textarea{ font-size: 16px !important; }
}

/* --- PORTRAIT ≤767px --- */
@media screen and (max-width: 767px) and (orientation: portrait){
  .container{ padding: 8px 10px !important; }
  h2{ font-size: 1em !important; flex-direction: column !important; align-items: flex-start !important; gap: 8px !important; }
  h2 span{ width: 100%; display: flex; gap: 6px; flex-wrap: wrap; }
  .btn{ padding: 8px 12px !important; font-size: 0.8em !important; min-height: 44px !important; }

  .grid{ grid-template-columns: 1fr !important; gap: 10px !important; }
  .grid div[style*="grid-column:span 2"]{ grid-column: span 1 !important; }

  .filters-area{ margin-bottom: 8px !important; border-radius: 10px !important; }
  .filters-header{ padding: 10px 12px !important; font-size: 0.85em !important; }
  .filter-row{ padding: 10px 12px !important; gap: 8px !important; flex-direction: column !important; }
  .filter-field{ width: 100% !important; flex: 1 1 100% !important; }
  .filter-input, .filter-date{ width: 100% !important; font-size: 16px !important; min-height: 44px !important; }

  .table-wrapper{
    width: 100% !important;
    overflow: auto !important;
    -webkit-overflow-scrolling: touch !important;
    max-height: 62vh !important;
    max-height: 62dvh !important;
    border-radius: 10px !important;
    display: block !important;
  }
  #assetTable{ min-width: 860px !important; font-size: 0.85em !important; }
  #assetTable th{ padding: 8px 6px !important; font-size: 0.7em !important; position: sticky !important; top: 0 !important; z-index: 2 !important; }
  #assetTable td{ padding: 8px 6px !important; font-size: 0.85em !important; }

  /* MODALE ASSET PORTRAIT - DEFINITIVO SCROLLABILE + FOOTER STICKY */
  #assetFormWrapper.form-wrapper{
    padding: 0 !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: center !important;
    background: rgba(15,23,42,0.65) !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
  }
  #assetFormWrapper .form-inner{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: 100vh !important;
    max-height: 100dvh !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: hidden !important;
  }
  #assetFormWrapper .form-inner-header{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 30 !important;
    padding: 14px 16px !important;
    padding-top: max(14px, env(safe-area-inset-top)) !important;
  }
  #assetFormWrapper .form-inner-body{
    flex: 1 1 auto !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    padding: 16px !important;
  }
  #assetFormWrapper .form-inner-body form{
    display: flex !important;
    flex-direction: column !important;
    flex: 1 1 auto !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"]{
    position: sticky !important;
    bottom: 0 !important;
    background: linear-gradient(0deg, #e0f2fe 0%, #ffffff 100%) !important;
    padding: 12px 0 !important;
    padding-bottom: max(12px, env(safe-area-inset-bottom)) !important;
    margin-top: auto !important;
    border-top: 2.5px solid #0ea5e9 !important;
    box-shadow: 0 -6px 20px rgba(0,0,0,0.12) !important;
    z-index: 50 !important;
    display: flex !important;
    gap: 10px !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn{
    flex: 1 1 50% !important;
    min-height: 48px !important;
    justify-content: center !important;
    font-size: 15px !important;
    font-weight: 800 !important;
    border-radius: 12px !important;
  }
}

/* --- LANDSCAPE ≤926px - FIX DEFINITIVO BOTTONI SEMPRE VISIBILI --- */
@media screen and (max-width: 926px) and (orientation: landscape){
  .container{ padding: 6px 8px !important; }
  h2{ font-size: 0.9em !important; padding-bottom: 6px !important; margin-bottom: 6px !important; }
  .btn{ padding: 6px 10px !important; font-size: 0.75em !important; min-height: 36px !important; }
  .grid{ grid-template-columns: repeat(2, 1fr) !important; gap: 10px !important; }
  .grid div[style*="grid-column:span 2"]{ grid-column: span 2 !important; }
  .filters-area{ margin-bottom: 6px !important; }
  .filters-header{ padding: 6px 10px !important; font-size: 0.8em !important; }
  .filter-row{ padding: 8px 10px !important; gap: 6px !important; }
  .filter-field{ flex: 1 1 30% !important; min-width: 30% !important; }
  .table-wrapper{
    max-height: 50vh !important;
    max-height: calc(100vh - 160px) !important;
    max-height: calc(100dvh - 160px) !important;
    overflow: auto !important;
    -webkit-overflow-scrolling: touch !important;
  }

  /* MODALE ASSET LANDSCAPE - SCROLLABILE + FOOTER FISSO SEMPRE VISIBILE */
  #assetFormWrapper.form-wrapper{
    padding: 0 !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: center !important;
    position: fixed !important;
    inset: 0 !important;
    background: rgba(15,23,42,0.75) !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
    z-index: 9999 !important;
  }
  #assetFormWrapper .form-inner{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: none !important;
    height: auto !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: visible !important;
    background: #f0faff !important;
  }
  #assetFormWrapper .form-inner-header{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 40 !important;
    padding: 10px 14px !important;
    background: linear-gradient(180deg, #e0f7ff 0%, #bae6fd 100%) !important;
    border-bottom: 2px solid #7dd3fc !important;
  }
  #assetFormWrapper .form-inner-body{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    padding: 12px 14px !important;
  }
  #assetFormWrapper .form-inner-body form{
    display: flex !important;
    flex-direction: column !important;
    flex: 1 1 auto !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"]{
    position: sticky !important;
    position: -webkit-sticky !important;
    bottom: 0 !important;
    left: 0 !important;
    right: 0 !important;
    background: #ffffff !important;
    background: linear-gradient(0deg, #ffffff 0%, #e0f2fe 100%) !important;
    padding: 10px 14px !important;
    padding-bottom: max(10px, env(safe-area-inset-bottom)) !important;
    margin: 16px -14px -12px -14px !important;
    border-top: 3px solid #0ea5e9 !important;
    box-shadow: 0 -8px 24px rgba(0,0,0,0.18) !important;
    z-index: 100 !important;
    display: flex !important;
    flex-direction: row !important;
    gap: 10px !important;
    visibility: visible !important;
    opacity: 1 !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn,
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] a.btn{
    flex: 1 1 50% !important;
    min-height: 44px !important;
    height: 44px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    font-size: 14px !important;
    font-weight: 800 !important;
    border-radius: 10px !important;
  }
}

/* LANDSCAPE BASSO ≤500px */
@media screen and (max-height: 500px) and (orientation: landscape){
  #assetFormWrapper .form-inner-header{ padding: 8px 12px !important; }
  #assetFormWrapper .form-inner-body{ padding: 10px 12px !important; }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn{ min-height: 40px !important; height: 40px !important; font-size: 13px !important; }
}

/* --- STAMPA PROFESSIONALE COMPATTA A4 LANDSCAPE - OCCUPA MENO SPAZIO --- */
@media print{
  @page{ size: A4 landscape; margin: 8mm 8mm 10mm 8mm; }
  *{ -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
  body{ background: white !important; margin: 0 !important; padding: 0 !important; font-size: 7px !important; line-height: 1.25 !important; }
  .container{ max-width: 100% !important; padding: 0 !important; margin: 0 !important; }
  h2, .filters-area, #filtriAttiviBar, .btn, #toastContainer, .form-wrapper, #articoliModal, #calendarModal, #manualeModal, #custom-tooltip{ display: none !important; }
  #printHeader{ display: block !important; position: fixed !important; top: 0 !important; left: 0 !important; right: 0 !important; width: 100% !important; background: white !important; padding: 6px 10px !important; border-bottom: 2px solid #0c4a6e !important; z-index: 9999 !important; }
  #printHeader *{ visibility: visible !important; }
  #printFooter{ display: block !important; position: fixed !important; bottom: 0 !important; left: 0 !important; right: 0 !important; width: 100% !important; background: white !important; padding: 4px 0 !important; text-align: center !important; font-size: 6.5px !important; color: #000 !important; border-top: 1px solid #000 !important; z-index: 9999 !important; }
  #printFooter *{ visibility: visible !important; }
  .table-wrapper{ position: absolute !important; left: 0 !important; top: 70px !important; width: 100% !important; border: none !important; box-shadow: none !important; margin: 0 !important; border-radius: 0 !important; overflow: visible !important; max-height: none !important; background: white !important; }
  .table-wrapper, .table-wrapper *{ visibility: visible !important; }
  #assetTable{ width: 100% !important; min-width: 0 !important; font-size: 6.8px !important; border-collapse: collapse !important; border: 1px solid #000 !important; }
  #assetTable th{ background: #0c4a6e !important; color: white !important; font-size: 6px !important; padding: 3px 4px !important; border: 0.5px solid #000 !important; white-space: nowrap !important; font-weight: 800 !important; text-transform: uppercase !important; }
  #assetTable td{ font-size: 6.5px !important; padding: 2.5px 4px !important; border: 0.5px solid #9ca3af !important; vertical-align: top !important; color: #000 !important; }
  #assetTable tbody tr:nth-child(even) td{ background: #f3f4f6 !important; }
  #assetTable th:nth-child(12), #assetTable td:nth-child(12),
  #assetTable th:nth-child(13), #assetTable td:nth-child(13),
  #assetTable th:nth-child(14), #assetTable td:nth-child(14){ display: none !important; }
  .badge{ font-size: 5.5px !important; padding: 1px 3px !important; border-width: 1px !important; }
}



/* =========================================================
   RISCRITTURA SENIOR - SOLO MOBILE LANDSCAPE - MODALI SCROLLABILI
   Tutte le modali: #assetFormWrapper, #articoliModal, #calendarModal, #manualeModal
   ========================================================= */

@media screen and (max-width: 926px) and (orientation: landscape){
  #assetFormWrapper.form-wrapper,
  #articoliModal,
  #calendarModal,
  #manualeModal{
    position: fixed !important;
    inset: 0 !important;
    display: none;
    align-items: flex-start !important;
    justify-content: center !important;
    padding: 0 !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
    overscroll-behavior: contain !important;
  }
  #assetFormWrapper.form-wrapper.form-modal-show,
  #articoliModal.show,
  #calendarModal.show,
  #manualeModal.show{
    display: flex !important;
  }
  #assetFormWrapper.form-wrapper{ z-index: 9999 !important; background: rgba(15,23,42,0.75) !important; }
  #articoliModal{ z-index: 2000 !important; background: rgba(15,23,42,0.55) !important; }
  #calendarModal{ z-index: 1500 !important; background: rgba(15,23,42,0.55) !important; }
  #manualeModal{ z-index: 3000 !important; background: rgba(15,23,42,0.60) !important; }

  #assetFormWrapper .form-inner{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: none !important;
    height: auto !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: visible !important;
    background: #f0faff !important;
  }
  #assetFormWrapper .form-inner-header{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 50 !important;
    background: linear-gradient(180deg, #e0f7ff 0%, #bae6fd 100%) !important;
    padding: 10px 14px !important;
    border-bottom: 2px solid #7dd3fc !important;
  }
  #assetFormWrapper .form-inner-body{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    overflow-x: hidden !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    padding: 12px 14px !important;
    -webkit-overflow-scrolling: touch !important;
  }
  #assetFormWrapper .form-inner-body form{
    display: flex !important;
    flex-direction: column !important;
    flex: 1 1 auto !important;
  }
  #assetFormWrapper .form-inner-body .grid{
    grid-template-columns: repeat(2, 1fr) !important;
    gap: 10px !important;
    flex: 0 0 auto !important;
  }
  #assetFormWrapper .form-inner-body .grid div[style*="grid-column:span 2"]{
    grid-column: span 2 !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"]{
    position: sticky !important;
    position: -webkit-sticky !important;
    bottom: 0 !important;
    left: 0 !important;
    right: 0 !important;
    background: #ffffff !important;
    background: linear-gradient(0deg, #ffffff 0%, #e0f2fe 100%) !important;
    padding: 10px 14px !important;
    padding-bottom: max(10px, env(safe-area-inset-bottom)) !important;
    margin: 16px -14px -12px -14px !important;
    border-top: 3px solid #0ea5e9 !important;
    box-shadow: 0 -8px 24px rgba(0,0,0,0.18) !important;
    z-index: 100 !important;
    display: flex !important;
    flex-direction: row !important;
    gap: 10px !important;
    visibility: visible !important;
    opacity: 1 !important;
  }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn,
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] a.btn{
    flex: 1 1 50% !important;
    min-height: 44px !important;
    height: 44px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    font-size: 14px !important;
    font-weight: 800 !important;
    border-radius: 10px !important;
  }

  #articoliModal .articoli-box{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: none !important;
    height: auto !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: visible !important;
    background: #f8fcff !important;
  }
  #articoliModal .articoli-box > div:first-child{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 10 !important;
    background: #f8fcff !important;
    padding: 10px 14px !important;
    border-bottom: 1.5px solid #7dd3fc !important;
  }
  #articoliModal .articoli-search{
    flex: 0 0 auto !important;
    margin: 10px 14px !important;
    position: sticky !important;
    top: 52px !important;
    z-index: 9 !important;
    background: white !important;
  }
  #articoliModal .articoli-list{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    border: none !important;
    border-top: 1px solid #e2e8f0 !important;
    border-radius: 0 !important;
    max-height: none !important;
  }

  #calendarModal .calendar-box{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: none !important;
    height: auto !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: visible !important;
  }
  #calendarModal .calendar-header{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 10 !important;
  }
  #calendarModal .calendar-body{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    padding: 12px !important;
  }

  #manualeModal .manuale-box{
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100vh !important;
    min-height: 100dvh !important;
    max-height: none !important;
    height: auto !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    overflow: visible !important;
  }
  #manualeModal .manuale-header{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 0 !important;
    z-index: 10 !important;
  }
  #manualeModal .manuale-toc{
    flex: 0 0 auto !important;
    position: sticky !important;
    top: 54px !important;
    z-index: 9 !important;
  }
  #manualeModal .manuale-body{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
  }
}

@media screen and (max-height: 500px) and (orientation: landscape){
  #assetFormWrapper .form-inner-header{ padding: 8px 12px !important; font-size: 0.9em !important; }
  #assetFormWrapper .form-inner-body{ padding: 10px 12px !important; }
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn{ min-height: 40px !important; height: 40px !important; font-size: 13px !important; }
}

/* =========================================================
   FIX FINALE MOBILE - MODALI SCROLLABILI - UNIFICATO
   Portrait + Landscape + Tablet - Tutte le modali
   Sovrascrive tutti i fix precedenti frammentati
   ========================================================= */
@media screen and (max-width: 926px){
  html, body{
    -webkit-text-size-adjust: 100%;
  }
  body.modal-open{
    overflow: hidden !important;
    overscroll-behavior: none !important;
  }

  /* Overlay comuni - backdrop scrollabile a schermo intero */
  .modal-backdrop,
  .modal-nuovo-overlay,
  #assetFormWrapper.form-wrapper,
  #articoliModal,
  #calendarModal,
  #manualeModal{
    position: fixed !important;
    inset: 0 !important;
    width: 100% !important;
    height: 100% !important;
    height: 100dvh !important;
    max-height: 100dvh !important;
    min-height: 100dvh !important;
    padding: 0 !important;
    margin: 0 !important;
    display: none !important;
    align-items: flex-start !important;
    justify-content: center !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    -webkit-overflow-scrolling: touch !important;
    overscroll-behavior: contain !important;
    z-index: 9999 !important;
  }
  .modal-backdrop.open,
  .modal-nuovo-overlay.show,
  #assetFormWrapper.form-wrapper.form-modal-show,
  #articoliModal.show,
  #calendarModal.show,
  #manualeModal.show{
    display: flex !important;
  }
  .modal-backdrop{ background: rgba(15,23,42,.65) !important; backdrop-filter: blur(6px) !important; }
  #modalInterventoRevisione.modal-nuovo-overlay{ background: rgba(15,23,42,.70) !important; z-index: 10002 !important; }

  /* Modal asset - struttura flex column full screen */
  .modal-backdrop .modal,
  #assetFormWrapper .form-inner{
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100dvh !important;
    height: auto !important;
    max-height: none !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    display: flex !important;
    flex-direction: column !important;
    overflow: visible !important;
    background: #f0faff !important;
    box-shadow: none !important;
    animation: none !important;
  }

  .modal-backdrop .modal-head,
  #assetFormWrapper .form-inner-header{
    position: sticky !important;
    top: 0 !important;
    z-index: 30 !important;
    flex: 0 0 auto !important;
    padding: 12px 14px !important;
    padding-top: max(12px, env(safe-area-inset-top)) !important;
    background: linear-gradient(180deg, #e0f7ff 0%, #bae6fd 100%) !important;
    border-bottom: 2px solid #7dd3fc !important;
  }

  .modal-backdrop .modal-body,
  #assetFormWrapper .form-inner-body{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    overflow-x: hidden !important;
    -webkit-overflow-scrolling: touch !important;
    padding: 14px !important;
    padding-bottom: 20px !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
  }

  .modal-backdrop .modal-body form,
  #assetFormWrapper .form-inner-body form{
    display: flex !important;
    flex-direction: column !important;
    flex: 1 1 auto !important;
  }

  .modal-backdrop .modal-grid,
  #assetFormWrapper .form-inner-body .grid{
    grid-template-columns: 1fr !important;
    gap: 12px !important;
  }

  .modal-backdrop .modal-grid .field,
  #assetFormWrapper .form-inner-body .grid .field,
  #assetFormWrapper .form-inner-body .grid div[style*="grid-column:span 2"]{
    grid-column: span 12 !important;
    grid-column: 1 / -1 !important;
  }

  .modal-backdrop .modal-foot,
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"]{
    position: sticky !important;
    bottom: 0 !important;
    left: 0 !important;
    right: 0 !important;
    z-index: 40 !important;
    flex: 0 0 auto !important;
    margin: 16px -14px -14px -14px !important;
    padding: 12px 14px !important;
    padding-bottom: max(12px, env(safe-area-inset-bottom)) !important;
    background: linear-gradient(0deg, #ffffff 0%, #e0f2fe 100%) !important;
    border-top: 3px solid #0ea5e9 !important;
    box-shadow: 0 -8px 24px rgba(0,0,0,.18) !important;
    display: flex !important;
    flex-direction: row !important;
    gap: 10px !important;
  }

  .modal-backdrop .modal-foot .btn,
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] .btn,
  #assetFormWrapper .form-inner-body form > div[style*="margin-top:14px"] a.btn{
    flex: 1 1 50% !important;
    min-height: 48px !important;
    height: auto !important;
    justify-content: center !important;
    font-size: 15px !important;
    font-weight: 800 !important;
    border-radius: 12px !important;
  }

  /* Modal intervento revisione - scrollabile */
  #modalInterventoRevisione .modal-nuovo-content{
    width: 100% !important;
    max-width: 100% !important;
    min-height: 100dvh !important;
    height: auto !important;
    max-height: none !important;
    margin: 0 !important;
    border-radius: 0 !important;
    border: none !important;
    display: flex !important;
    flex-direction: column !important;
    overflow: visible !important;
    box-shadow: none !important;
  }

  #modalInterventoRevisione .modal-nuovo-inner{
    flex: 1 1 auto !important;
    overflow-y: visible !important;
    overflow-x: hidden !important;
    -webkit-overflow-scrolling: touch !important;
    padding: 12px 14px !important;
    padding-bottom: max(16px, env(safe-area-inset-bottom)) !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    gap: 12px !important;
    border-radius: 0 !important;
  }

  /* Griglie interne revisione: stack su mobile */
  #modalInterventoRevisione .modal-nuovo-inner > div[style*="grid-template-columns"],
  #modalInterventoRevisione .modal-nuovo-inner div[style*="grid-template-columns:260px 1fr"],
  #modalInterventoRevisione .modal-nuovo-inner div[style*="grid-template-columns:1fr 1fr 1fr 1fr 1fr"]{
    grid-template-columns: 1fr !important;
    gap: 12px !important;
  }

  /* Azioni finali revisione sticky */
  #modalInterventoRevisione .modal-nuovo-inner form > div:last-child,
  #modalInterventoRevisione form > div[style*="display:flex;gap:10px"]:last-of-type{
    position: sticky !important;
    bottom: 0 !important;
    left: 0 !important;
    right: 0 !important;
    margin: 12px -14px -14px -14px !important;
    padding: 12px 14px !important;
    padding-bottom: max(12px, env(safe-area-inset-bottom)) !important;
    background: linear-gradient(0deg, #ffffff 0%, #f0f9ff 100%) !important;
    border-top: 2.5px solid #0ea5e9 !important;
    box-shadow: 0 -8px 24px rgba(0,0,0,.18) !important;
    z-index: 50 !important;
  }

  #modalInterventoRevisione .modal-nuovo-inner form > div:last-child button{
    min-height: 48px !important;
    font-size: 14px !important;
    font-weight: 800 !important;
    border-radius: 12px !important;
  }

  /* Autocomplete dentro modali */
  .modal-body .autocomplete-list,
  .modal-nuovo-inner .autocomplete-list,
  #assetFormWrapper .autocomplete-list{
    max-height: 40vh !important;
    max-height: 40dvh !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
    z-index: 100 !important;
  }

  #asset_selector_rev{
    max-height: none !important;
    overflow-y: visible !important;
  }
}

/* Desktop - scroll interno mantenuto */
@media screen and (min-width: 927px){
  .modal-backdrop{
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch;
  }
  .modal-backdrop .modal{
    max-height: 90vh !important;
    max-height: 90dvh !important;
  }
  .modal-backdrop .modal-body{
    max-height: calc(90vh - 130px) !important;
    max-height: calc(90dvh - 130px) !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
  }
  #modalInterventoRevisione.modal-nuovo-overlay{
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
  }
  #modalInterventoRevisione .modal-nuovo-content{
    max-height: 92vh !important;
    max-height: 92dvh !important;
    overflow: hidden !important;
    display: flex !important;
    flex-direction: column !important;
  }
  #modalInterventoRevisione .modal-nuovo-inner{
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
    max-height: calc(92vh - 20px) !important;
    max-height: calc(92dvh - 20px) !important;
  }
}

</style>


</head>
<body>

<div class="header">
  <div class="header-inner">
    <div class="brand"><div class="brand-icon">A</div><div><h1>Gestione Asset</h1><p><span id="totalCountDisplay"><?= esc((string)$totalCount) ?></span> risultati <span class="live-indicator" id="liveIndicator"><span class="live-dot"></span> LIVE</span></p></div></div>
    <div class="header-actions"><button class="btn btn-ghost" onclick="printFilteredList()">🖨️ Stampa lista</button><button class="btn" onclick="resetFilters()">↺ Reset</button><button class="btn btn-accent" onclick="openNewModal()">+ Nuovo asset</button></div>
  </div>
</div>

<div class="container">
  <?php if ($feedback): ?><div class="alert <?= $feedback_type === 'success' ? 'alert-success' : 'alert-error' ?>"><span><?= $feedback_type === 'success' ? '✓' : '⚠' ?></span><span><?= esc($feedback) ?></span></div><?php endif; ?>

  <div class="card filters-card" id="filtersCard">
    <div class="filters-header" id="filtersHeader" onclick="toggleFilters()"><h2>🔍 Filtri avanzati</h2><span class="filters-toggle">▼</span></div>
    <div class="filters-body" id="filtersBody">
      <form method="GET" id="filterForm">
        <input type="hidden" name="sort" id="filter_sort" value="<?= esc($_GET['sort'] ?? '') ?>">
        <input type="hidden" name="dir" id="filter_dir" value="<?= esc($_GET['dir'] ?? '') ?>">
        <div class="filters-grid">
          <div class="field span-3">
            <label class="bold">Cliente</label>
            <div class="autocomplete-wrapper">
              <input type="hidden" name="cliente_id" id="filter_cliente_id" value="<?= esc($filters['cliente_id']) ?>">
              <input class="input live-filter input-with-clear" id="filter_cliente_search" placeholder="Cerca cliente..." autocomplete="off" value="<?= isset($clientiMap[(int)$filters['cliente_id']]) ? esc($clientiMap[(int)$filters['cliente_id']]) : '' ?>">
              <button type="button" class="clear-btn" id="clear_filter_cliente" onclick="clearClienteFilter()">✕</button>
              <div class="autocomplete-list" id="filterClientiAutocomplete"></div>
            </div>
          </div>
          <div class="field span-2">
            <label class="bold">Codice asset</label>
            <div class="autocomplete-wrapper">
              <input class="input mono live-filter input-with-clear" name="codice" id="filter_codice_search" value="<?= esc($filters['codice']) ?>" placeholder="Cerca codice..." autocomplete="off">
              <button type="button" class="clear-btn" id="clear_filter_codice" onclick="clearCodiceFilter()">✕</button>
              <div class="autocomplete-list" id="filterArticoliAutocomplete"></div>
            </div>
          </div>
          <div class="field span-3"><label class="bold">Descrizione</label><input class="input live-filter" name="descrizione" value="<?= esc($filters['descrizione']) ?>" placeholder="Contiene..."></div>
          <div class="field span-2"><label class="bold">Matricola</label><input class="input mono live-filter" name="matricola" value="<?= esc($filters['matricola']) ?>" placeholder="SN..."></div>
          <div class="field span-2"><label class="bold">Ricerca globale</label><input class="input live-filter" name="search" value="<?= esc($filters['search']) ?>" placeholder="Note, link..."></div>
          <div class="field span-2"><label class="bold">Marca</label><input class="input live-filter" name="marca" value="<?= esc($filters['marca']) ?>" placeholder="HP, Dell"></div>
          <div class="field span-2"><label class="bold">Modello</label><input class="input live-filter" name="modello" value="<?= esc($filters['modello']) ?>"></div>
          <div class="field span-1"><label class="bold">Periodicità</label><input class="input mono live-filter" name="periodicita" maxlength="2" value="<?= esc($filters['periodicita']) ?>" placeholder="12"></div>
          <div class="field span-2"><label class="bold">Appuntamento</label><select class="select live-filter" name="appuntamento"><option value="">Tutti</option><option value="1" <?= $filters['appuntamento']==='1'?'selected':'' ?>>Sì</option><option value="0" <?= $filters['appuntamento']==='0'?'selected':'' ?>>No</option></select></div>
          <div class="field span-2"><label class="bold">Stato Attivo</label><select class="select live-filter" name="attivo"><option value="">Tutti</option><option value="1" <?= $filters['attivo']==='1'?'selected':'' ?>>Attivo</option><option value="0" <?= $filters['attivo']==='0'?'selected':'' ?>>Non attivo</option></select></div>
          <div class="field span-3"><label class="bold">Data installazione</label><div style="display:flex;gap:6px"><input class="input live-filter" type="date" name="data_installazione_da" value="<?= esc($filters['data_installazione_da']) ?>"><input class="input live-filter" type="date" name="data_installazione_a" value="<?= esc($filters['data_installazione_a']) ?>"></div></div>
          <div class="field span-3"><label class="bold">Data revisione</label><div style="display:flex;gap:6px"><input class="input live-filter" type="date" name="data_revisione_da" value="<?= esc($filters['data_revisione_da']) ?>"><input class="input live-filter" type="date" name="data_revisione_a" value="<?= esc($filters['data_revisione_a']) ?>"></div></div>
          <div class="field span-3"><label class="bold">Garanzia fino a</label><div style="display:flex;gap:6px"><input class="input live-filter" type="date" name="garanzia_da" value="<?= esc($filters['garanzia_da']) ?>"><input class="input live-filter" type="date" name="garanzia_a" value="<?= esc($filters['garanzia_a']) ?>"></div></div>
        </div>
        <div class="filter-actions"><button type="button" class="btn btn-ghost" onclick="resetFilters()">Reset</button><button type="submit" class="btn btn-primary">Applica filtri</button></div>
      </form>
    </div>
  </div>

  <div id="activeFiltersBar" class="active-filters-bar" style="<?= empty($activeFilters) ? 'display:none' : 'display:flex' ?>">
    <span style="font-size:12px;font-weight:800;color:#0c4a6e;margin-right:4px">Filtri attivi:</span>
    <?php foreach ($activeFilters as $af): ?><span class="filter-chip"><span class="dot"></span> <strong><?= esc($af['label']) ?>:</strong> <?= esc($af['value']) ?></span><?php endforeach; ?>
    <?php if (!empty($activeFilters)): ?><button class="btn btn-ghost" style="padding:4px 8px;font-size:11px;margin-left:auto" onclick="resetFilters()">✕ Rimuovi tutti</button><?php endif; ?>
  </div>

  <div class="table-wrap">
    <div class="table-meta"><div><strong class="mono" id="tableCount"><?= $totalCount ?></strong> asset visualizzati</div><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><div id="inlineActiveFilters" style="display:flex;gap:6px;flex-wrap:wrap"><?php if (!empty($activeFilters) && count($activeFilters) <= 3): ?><?php foreach (array_slice($activeFilters,0,3) as $af): ?><span class="filter-chip" style="font-size:11px"><span class="dot"></span> <?= esc($af['label']) ?>: <?= esc($af['value']) ?></span><?php endforeach; ?><?php if (count($activeFilters)>3): ?><span class="filter-chip" style="font-size:11px">+<?= count($activeFilters)-3 ?> altri</span><?php endif; ?><?php endif; ?></div><button class="btn" style="padding:6px 12px;font-size:12px" onclick="printFilteredList()">🖨️ Stampa lista</button></div></div>
    <table id="assetTable">
      <thead>
        <tr>
          <th class="no-sort">Attivo</th>
          <th class="no-sort">App.</th>
          <th class="sortable" data-sort="cliente" onclick="sortBy('cliente')"><?= 'Cliente ' . sortIcon('cliente', $_GET['sort'] ?? '', $_GET['dir'] ?? '') ?></th>
          <th class="no-sort">Codice</th>
          <th class="no-sort">Descrizione</th>
          <th class="no-sort">Matricola</th>
          <th class="no-sort">Marca / Modello</th>
          <th class="sortable" data-sort="installazione" onclick="sortBy('installazione')"><?= 'Installazione ' . sortIcon('installazione', $_GET['sort'] ?? '', $_GET['dir'] ?? '') ?></th>
          <th class="sortable" data-sort="revisione" onclick="sortBy('revisione')"><?= 'Revisione ' . sortIcon('revisione', $_GET['sort'] ?? '', $_GET['dir'] ?? '') ?></th>
          <th class="no-sort">Per.</th>
          <th class="sortable" data-sort="garanzia" onclick="sortBy('garanzia')"><?= 'Garanzia ' . sortIcon('garanzia', $_GET['sort'] ?? '', $_GET['dir'] ?? '') ?></th>
          <th class="no-sort" style="width:70px">Rev.</th>
        </tr>
      </thead>
      <tbody id="assetTbody">
        <?php if (!$assets): ?><tr><td colspan="12" style="text-align:center;padding:32px;color:var(--text-muted)">Nessun asset trovato.</td></tr>
        <?php else: foreach ($assets as $a): 
          $hasRevisione = !empty($a['data_revisione']);
        ?>
            <tr data-id="<?= $a['id'] ?>">
              <td onclick="openEditModal(<?= $a['id'] ?>)"><?php if ($a['attivo']): ?><span class="badge badge-success">Attivo</span><?php else: ?><span class="badge badge-muted">Off</span><?php endif; ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" style="text-align:center"><?php if ($a['appuntamento']): ?><span class="badge badge-warn">Sì</span><?php else: ?><span style="color:#ccc">No</span><?php endif; ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)"><div style="font-weight:700;font-size:13px"><?= esc($a['cliente_nome'] ?? '—') ?></div></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" class="cell-code"><?= esc($a['codice'] ?? '') ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" class="cell-desc" title="<?= esc($a['descrizione'] ?? '') ?>"><?= esc($a['descrizione'] ?? '') ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" class="mono" style="font-size:12px"><?= esc($a['matricola'] ?? '') ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)"><div style="font-size:13px"><?= esc(trim(($a['marca'] ?? '').' '.($a['modello'] ?? '')) ?: '—') ?></div></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" style="font-size:13px"><?= $a['data_installazione'] ? esc(date('d/m/Y', strtotime($a['data_installazione']))) : '<span style="color:#ccc">—</span>' ?></td>
              <td class="<?= $hasRevisione ? 'revisione-col-highlight' : '' ?>" style="font-size:13px" onclick="openEditModal(<?= $a['id'] ?>)"><?= $a['data_revisione'] ? esc(date('d/m/Y', strtotime($a['data_revisione']))) : '<span style="color:#ccc">—</span>' ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" class="mono" style="text-align:center"><?= esc($a['periodicita'] ?? '') ? esc($a['periodicita']).'m' : '—' ?></td>
              <td onclick="openEditModal(<?= $a['id'] ?>)" style="font-size:12px"><?= $a['garanzia'] ? esc(date('d/m/Y', strtotime($a['garanzia']))) : '—' ?></td>
              <td style="text-align:center" onclick="event.stopPropagation()">
                <?php if ($hasRevisione): ?>
                  <button class="btn btn-rev btn-rev-mini" data-rev-btn="<?= $a['id'] ?>" onclick="apriInterventoRevisione(this, <?= $a['id'] ?>, <?= $a['cliente_id'] ? (int)$a['cliente_id'] : 0 ?>, '<?= esc($a['codice'] ?? '') ?>', '<?= esc($a['descrizione'] ?? '') ?>', '<?= esc($a['cliente_nome'] ?? '') ?>', '<?= $a['data_revisione'] ?? '' ?>', '<?= $a['garanzia'] ?? '' ?>', '<?= esc($a['periodicita'] ?? '') ?>', <?= (int)$a['appuntamento'] ?>)" title="Crea intervento revisione per <?= esc($a['codice'] ?? '') ?>">
                    <span style="font-size:11px">🔧</span> REV
                  </button>
                <?php else: ?>
                  <span style="color:#cbd5e1;font-size:10px">—</span>
                <?php endif; ?>
              </td>
            </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- MODALE ASSET -->
<div class="modal-backdrop" id="modalBackdrop" onclick="if(event.target===this) closeModal()">
  <div class="modal" role="dialog" aria-modal="true">
    <div class="modal-head"><div style="display:flex;align-items:center;gap:10px"><h3 id="modalTitle">Modifica asset</h3><span id="modalIdBadge" style="display:none;font-family:JetBrains Mono,monospace;font-size:12px;font-weight:700;padding:3px 8px;background:#0c4a6e;color:#fff;border-radius:999px"></span></div><button class="btn btn-ghost" style="padding:6px 10px" onclick="closeModal()">✕</button></div>
    <form method="POST" id="assetForm">
      <div class="modal-body">
        <input type="hidden" name="action" value="save_asset">
        <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="id" id="f_id">
        <div class="modal-grid">
          <div class="field span-6">
            <label class="bold">Cliente <span class="required">*</span></label>
            <div class="autocomplete-wrapper">
              <input type="hidden" name="cliente_id" id="f_cliente_id">
              <input class="input input-with-clear" id="f_cliente_search" placeholder="Clicca per vedere tutti i clienti..." autocomplete="off">
              <button type="button" class="clear-btn" id="clear_modal_cliente" onclick="clearModalCliente()">✕</button>
              <div class="autocomplete-list" id="clientiAutocompleteModal"></div>
            </div>
          </div>
          <div class="field span-3">
            <label class="bold">Codice asset <span class="required">*</span> <span style="font-weight:400;text-transform:none;font-size:10px;color:#0ea5e9">↳ da articoli</span></label>
            <div class="autocomplete-wrapper">
              <input class="input mono input-with-clear" name="codice" id="f_codice" placeholder="Clicca per vedere tutti i codici..." autocomplete="off">
              <button type="button" class="clear-btn" id="clear_modal_codice" onclick="clearModalCodice()">✕</button>
              <div class="autocomplete-list" id="articoliAutocomplete"></div>
            </div>
          </div>
          <div class="field span-3"><label class="bold">Matricola / Seriale</label><input class="input mono" name="matricola" id="f_matricola"></div>
          <div class="field span-12"><label class="bold">Descrizione</label><input class="input" name="descrizione" id="f_descrizione" placeholder="Verrà compilata da articolo se selezioni codice"></div>
          <div class="field span-3"><label class="bold">Marca</label><input class="input" name="marca" id="f_marca" list="marcaList" placeholder="HP, Cisco..."><datalist id="marcaList"><option value="HP"><option value="Dell"><option value="Lenovo"><option value="Cisco"><option value="Ubiquiti"><option value="APC"></datalist></div>
          <div class="field span-3"><label class="bold">Modello</label><input class="input" name="modello" id="f_modello"></div>
          <div class="field span-2"><label class="bold">Periodicità (mesi)</label><input class="input mono" name="periodicita" id="f_periodicita" maxlength="2" placeholder="12"></div>
          <div class="field span-2"><label class="bold">Installazione</label><input class="input" type="date" name="data_installazione" id="f_data_installazione"></div>
          <div class="field span-2"><label class="bold">Revisione</label><input class="input" type="date" name="data_revisione" id="f_data_revisione"></div>
          <div class="field span-4"><label class="bold">Garanzia fino al</label><input class="input" type="date" name="garanzia" id="f_garanzia"></div>
          <div class="field span-4"><label class="bold">Link / URL / Doc</label><input class="input" name="link" id="f_link" placeholder="https://..."></div>
          <div class="field span-4"><label class="bold">Opzioni</label><div class="checkbox-row"><label class="check"><input type="checkbox" name="appuntamento" value="1" id="f_appuntamento"> Appuntamento</label><label class="check"><input type="checkbox" name="attivo" value="1" id="f_attivo" checked> Attivo</label></div></div>
          <div class="field span-12"><label class="bold">Note tecniche</label><textarea class="textarea" name="note" id="f_note" placeholder="Note..."></textarea></div>
        </div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" onclick="closeModal()">Annulla</button><button type="submit" class="btn btn-accent">💾 Salva asset</button></div>
    </form>
  </div>
</div>

<!-- MODALE INTERVENTO REVISIONE - IDENTICA A calendario.php evento revisione -->
<div id="modalInterventoRevisione" class="modal-nuovo-overlay" onclick="if(event.target===this) chiudiInterventoRevisione()">
  <div class="modal-nuovo-content">
    <div class="modal-nuovo-inner">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:16px;background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);padding:12px 14px;border-radius:10px;border:1.5px solid #7dd3fc">
        <h2 style="margin:0;color:#0c4a6e;font-size:16px;font-weight:800;display:flex;align-items:center;gap:8px"><span style="background:#0ea5e9;color:white;width:28px;height:28px;border-radius:8px;display:grid;place-items:center;font-size:14px">🔧</span> Registra Intervento - Revisione Asset <span style="font-size:11px;background:#fef9c3;border:1px solid #facc15;color:#854d0e;padding:2px 8px;border-radius:999px;font-weight:800">READONLY</span></h2>
        <span class="close-nuovo" onclick="chiudiInterventoRevisione()" style="margin-left:8px;">&times;</span>
      </div>
      <form action="" method="POST" enctype="multipart/form-data" id="form_intervento_rev">
        <input type="hidden" name="csrf_token" value="<?= esc($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="action" value="save_intervento_revisione">
        <input type="hidden" name="cliente_id" id="rev_cliente_id" value="">
        <input type="hidden" id="rev_asset_id_hidden" value="">
        <!-- RIGA 1: Data accattivante + Cliente -->
        <div style="display:grid;grid-template-columns:260px 1fr;gap:14px;margin-bottom:14px;background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);padding:14px;border-radius:12px;border:1.5px solid #bae6fd">
          <div style="background:white;border:2px solid #0ea5e9;border-radius:12px;padding:10px 12px;box-shadow:0 4px 12px rgba(14,165,233,.15);position:relative;overflow:hidden">
            <div style="position:absolute;top:0;left:0;right:0;height:3px;background:linear-gradient(90deg, #0ea5e9, #06b6d4, #22d3ee)"></div>
            <label style="display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#0c4a6e;text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px"><span style="background:linear-gradient(135deg, #0ea5e9, #06b6d4);color:white;width:20px;height:20px;border-radius:6px;display:grid;place-items:center;font-size:12px">📅</span> Data intervento</label>
            <input type="datetime-local" name="data_intervento" id="rev_data_intervento" required style="width:100%;height:44px;background:linear-gradient(180deg, #f8fcff 0%, #ffffff 100%);border:1.5px solid #7dd3fc;border-radius:8px;padding:0 12px;font-weight:700;color:#0c4a6e;font-size:14px;box-shadow:inset 0 1px 3px rgba(0,0,0,.06);transition:all .2s" onfocus="this.style.borderColor='#0ea5e9';this.style.boxShadow='0 0 0 3px rgba(14,165,233,.15), inset 0 1px 3px rgba(0,0,0,.06)'" onblur="this.style.borderColor='#7dd3fc';this.style.boxShadow='inset 0 1px 3px rgba(0,0,0,.06)'">
            <div style="margin-top:6px;font-size:10px;color:#0369a1;font-weight:600;display:flex;align-items:center;gap:4px"><span style="width:6px;height:6px;background:#22c55e;border-radius:50%;display:inline-block;animation:pulse 2s infinite"></span> Data da revisione asset</div>
          </div>
          <div><label>Cliente / Asset revisione</label><input type="text" id="rev_cliente_nome" readonly class="readonly-field" style="height:44px;font-weight:700;font-size:14px"><div style="margin-top:8px"><span id="rev_asset_badge" style="font-size:11px;background:#fef9c3;border:1.5px solid #facc15;padding:4px 10px;border-radius:999px;font-weight:800;color:#854d0e;display:inline-flex;align-items:center;gap:4px"></span></div></div>
        </div>
        <!-- SENIOR: Sequenza richiesta -> Accettatore, Tecnico, Servizio, Modalità, Stato -->
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr 1fr;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ffffff 0%, #f0f9ff 100%);padding:14px;border-radius:12px;border:1.5px solid #7dd3fc;box-shadow:0 2px 8px rgba(14,165,233,.08)">
          <div><label>Accettatore</label><select name="accettatore" style="height:42px;background:white;border:1.5px solid #bae6fd;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['nome']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
          <div><label>Tecnico *</label><select name="tecnico_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach ($tecnici as $t): ?><option value="<?= esc($t['id']) ?>"><?= esc($t['nome']) ?></option><?php endforeach; ?></select></div>
          <div><label>Servizio *</label><select name="servizio_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px;font-weight:600"><option value="">-- Seleziona --</option><?php foreach ($servizi as $s): ?><option value="<?= esc($s['id']) ?>"><?= esc($s['nome_servizio']) ?></option><?php endforeach; ?></select></div>
          <div><label>Modalità *</label><select name="tipo_id" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="">-- Seleziona --</option><?php foreach ($tipi as $tipo): ?><option value="<?= esc($tipo['id']) ?>"><?= esc($tipo['tipo']) ?></option><?php endforeach; ?></select></div>
          <div><label>Stato *</label><select name="stato" required style="height:42px;background:white;border:1.5px solid #7dd3fc;border-radius:8px"><option value="0">Aperto</option><option value="2">Sospeso</option><option value="1">Risolto</option><option value="3">Annullato</option><option value="4">Rimandato</option><option value="5">Fatturato</option></select></div>
        </div>
        <!-- SENIOR: Box a parte - Ore, Costo, Fattura -->
        <div style="display:grid;grid-template-columns:160px 160px 160px;gap:12px;margin-bottom:14px;background:linear-gradient(180deg, #ecfeff 0%, #e0f7ff 100%);padding:12px 14px;border-radius:12px;border:1.5px dashed #06b6d4;align-items:end">
          <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Ore</label><div style="display:flex;align-items:center;gap:8px"><input type="number" id="rev_ore" name="ore_da_fatturare" value="1" min="0" step="0.25" required style="width:70px;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:center"><span id="display_minuti_rev" style="font-size:11px;color:#0056b3;font-weight:800;background:white;border:1px solid #7dd3fc;padding:4px 8px;border-radius:999px">60 min</span></div></div>
          <div><label style="font-size:11px;font-weight:800;color:#0e7490;text-transform:uppercase;letter-spacing:.05em">Costo €</label><input type="number" name="costo" value="0.00" min="0" step="0.01" required style="width:100%;height:42px;background:white;border:1.5px solid #06b6d4;border-radius:8px;font-weight:700;text-align:right"></div>
          <div style="display:flex;align-items:center;gap:8px;padding-bottom:4px;background:white;border:1.5px solid #bae6fd;border-radius:8px;height:42px;padding:0 10px"><input type="checkbox" id="rev_da_fatturare" name="da_fatturare" value="1" style="width:20px;height:20px;accent-color:#0ea5e9"><label for="rev_da_fatturare" style="margin:0;cursor:pointer;font-weight:800;font-size:12px;text-transform:uppercase;color:#0c4a6e">Fattura</label></div>
          
        </div>
        <!-- RIGA 4: Asset readonly + Note readonly con sfondo celeste -->
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
          <div style="background:linear-gradient(180deg, #e0f7ff 0%, #f0f9ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px">
            <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;justify-content:space-between;margin-bottom:8px"><span>🔧 Asset Collegati (readonly)</span><small id="asset_count_rev" style="font-weight:800;color:#0e7490;background:white;padding:2px 8px;border-radius:999px;border:1px solid #bae6fd">0 selezionati</small></label>
            <div id="asset_selector_rev" style="max-height:150px;overflow-y:auto;display:flex;flex-direction:column;gap:6px;padding:4px;background:rgba(255,255,255,0.7);border-radius:8px;border:1px dashed #7dd3fc"></div>
            <div style="margin-top:8px;font-size:10px;color:#0369a1;background:#fff;border:1px solid #bae6fd;border-radius:6px;padding:6px 8px">🔒 Asset bloccato: non modificabile per intervento da revisione. Verrà impostato a <b>SI</b>.</div>
          </div>
          <div style="background:linear-gradient(180deg, #f0f9ff 0%, #e0f7ff 100%);border:1.5px solid #7dd3fc;border-radius:10px;padding:12px;display:flex;flex-direction:column;gap:10px">
            <div style="display:flex;flex-direction:column;gap:6px">
              <label style="font-size:12px;font-weight:800;color:#0e7490;display:flex;align-items:center;gap:6px"><span>📝</span> Note da revisione (sola lettura)</label>
              <textarea id="rev_note_readonly" rows="4" readonly class="readonly-field" style="width:100%;min-height:90px;resize:none;font-size:12px;padding:10px;line-height:1.4;border-radius:8px;font-family:JetBrains Mono,monospace;background:linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);border:1.5px solid #cbd5e1;color:#334155"></textarea>
              <div style="font-size:9px;color:#64748b;background:#f8fafc;border:1px dashed #cbd5e1;border-radius:4px;padding:4px 6px">🔒 Generata automaticamente da revisione asset</div>
            </div>
            <div style="display:flex;flex-direction:column;gap:6px">
              <label style="font-size:12px;font-weight:800;color:#065f46;display:flex;align-items:center;gap:6px"><span>✏️</span> Note aggiuntive (in coda)</label>
              <textarea id="rev_note_extra" rows="3" placeholder="Aggiungi note extra che verranno accodate a quelle di revisione..." style="width:100%;min-height:70px;resize:vertical;font-size:13px;padding:10px;line-height:1.5;border-radius:8px;border:1.5px solid #22c55e;background:#f0fdf4;font-family:Inter, sans-serif;color:#14532d;box-shadow:0 1px 3px rgba(34,197,94,.1)"></textarea>
              <div style="font-size:9px;color:#15803d;background:#dcfce7;border:1px solid #86efac;border-radius:4px;padding:4px 6px">✏️ Queste note verranno aggiunte in coda a quelle readonly al salvataggio</div>
            </div>
            <!-- Campo hidden che conterrà la concatenazione -->
            <textarea id="rev_note" name="note" style="display:none"></textarea>
          </div>
        </div>
        <!-- RIGA 5: Allegato -->
        <div style="display:flex;gap:10px;margin-bottom:14px;background:white;border:1.5px solid #bae6fd;border-radius:10px;padding:12px;align-items:end">
          <div style="flex:1"><label style="font-size:11px;font-weight:800;color:#0056b3">📎 Allegato (opzionale)</label><input type="file" name="allegato" accept="image/*,.pdf" style="width:100%;font-size:13px;padding:8px;border:1.5px solid #7dd3fc;border-radius:8px;background:#f8fcff;height:40px"></div>
          <div style="font-size:10px;color:#64748b;max-width:180px;line-height:1.3">Formati: JPG, PNG, PDF, WEBP - max 10MB. Allegato verrà salvato con intervento.</div>
        </div>
        <!-- Azioni -->
        <div style="display:flex;gap:10px">
          <button type="button" onclick="chiudiInterventoRevisione()" style="flex:0 0 140px;height:44px;font-size:13px;background:#f1f5f9;color:#334155;border:1.5px solid #cbd5e1;border-radius:10px;font-weight:700;cursor:pointer">✕ Annulla</button>
          <button type="submit" id="btnSalvaRev" style="flex:1;height:44px;font-size:14px;background:linear-gradient(180deg, #22c55e 0%, #16a34a 100%);color:white;border:none;border-radius:10px;font-weight:800;cursor:pointer;box-shadow:0 4px 12px rgba(34,197,94,0.3)">✓ Salva Intervento Revisione → Imposta SI</button>
        </div>
      </form>
    </div>
  </div>
</div>

<div id="toastContainer"></div>

<script>
const activeFiltersData = <?= json_encode($activeFilters, JSON_UNESCAPED_UNICODE) ?>;
let assetsData = <?= json_encode($assets, JSON_UNESCAPED_UNICODE) ?>;
const ASSET_ALL = <?= json_encode($asset_all_tutti, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP) ?>;

function toggleFilters(){
  const h=document.getElementById('filtersHeader');
  const b=document.getElementById('filtersBody');
  const bar=document.getElementById('activeFiltersBar');
  const isOpen=b.classList.contains('open');
  if(isOpen){ b.classList.remove('open'); h.classList.remove('open'); if(activeFiltersData.length>0) bar.style.display='flex'; }
  else { b.classList.add('open'); h.classList.add('open'); bar.style.display='none'; }
}
function resetFilters(){ window.location = window.location.pathname; }
function sortBy(field){
  const currentSort = new URLSearchParams(window.location.search).get('sort');
  const currentDir = new URLSearchParams(window.location.search).get('dir') || 'DESC';
  let newDir = 'ASC';
  if(currentSort===field && currentDir==='ASC') newDir='DESC';
  const params = new URLSearchParams(window.location.search);
  params.set('sort', field);
  params.set('dir', newDir);
  window.location.search = params.toString();
}
let liveTimeout=null; let isLiveFetching=false;
function initLiveFilters(){
  document.querySelectorAll('.live-filter').forEach(el=>{
    el.addEventListener('input', ()=>debouncedLiveSearch());
    el.addEventListener('change', ()=>debouncedLiveSearch());
  });
}
function debouncedLiveSearch(){
  clearTimeout(liveTimeout);
  document.getElementById('liveIndicator').classList.add('active');
  liveTimeout=setTimeout(()=>{ doLiveSearch(); }, 400);
}
async function doLiveSearch(){
  if(isLiveFetching) return;
  isLiveFetching=true;
  const form=document.getElementById('filterForm');
  const fd=new FormData(form);
  const params=new URLSearchParams(fd);
  for(let [k,v] of [...params.entries()]){ if(v==='') params.delete(k); }
  const url=window.location.pathname + (params.toString() ? '?'+params.toString() : '');
  history.replaceState(null,'',url);
  try{
    const resp=await fetch(url);
    const html=await resp.text();
    const parser=new DOMParser();
    const doc=parser.parseFromString(html,'text/html');
    const newTbody=doc.getElementById('assetTbody');
    const newCount=doc.getElementById('tableCount');
    const newTotal=doc.getElementById('totalCountDisplay');
    const newActiveBar=doc.getElementById('activeFiltersBar');
    const newInline=doc.getElementById('inlineActiveFilters');
    if(newTbody) document.getElementById('assetTbody').innerHTML=newTbody.innerHTML;
    if(newCount) document.getElementById('tableCount').textContent=newCount.textContent;
    if(newTotal) document.getElementById('totalCountDisplay').textContent=newTotal.textContent;
    if(newActiveBar){
      document.getElementById('activeFiltersBar').innerHTML=newActiveBar.innerHTML;
      document.getElementById('activeFiltersBar').style.display=newActiveBar.style.display;
      const m=html.match(/const activeFiltersData = (\[.*?\]);/s);
      if(m){ try{ const parsed=JSON.parse(m[1]); activeFiltersData.length=0; parsed.forEach(x=>activeFiltersData.push(x)); }catch(e){} }
      const m2=html.match(/let assetsData = (\[.*?\]);/s);
      if(m2){ try{ assetsData=JSON.parse(m2[1]); }catch(e){} }
    }
    if(newInline) document.getElementById('inlineActiveFilters').innerHTML=newInline.innerHTML;
  }catch(e){ console.error(e); }
  finally{ isLiveFetching=false; setTimeout(()=>document.getElementById('liveIndicator').classList.remove('active'),600); }
}
initLiveFilters();
function updateClearButtons(){
  const fields=[
    {input:'filter_cliente_search', btn:'clear_filter_cliente'},
    {input:'filter_codice_search', btn:'clear_filter_codice'},
    {input:'f_cliente_search', btn:'clear_modal_cliente'},
    {input:'f_codice', btn:'clear_modal_codice'}
  ];
  fields.forEach(f=>{
    const inp=document.getElementById(f.input);
    const btn=document.getElementById(f.btn);
    if(inp && btn){ btn.classList.toggle('visible', inp.value.trim().length>0); }
  });
}
setInterval(updateClearButtons, 300);
function clearClienteFilter(){
  document.getElementById('filter_cliente_search').value='';
  document.getElementById('filter_cliente_id').value='';
  document.getElementById('filterClientiAutocomplete').classList.remove('open');
  debouncedLiveSearch();
}
function clearCodiceFilter(){
  document.getElementById('filter_codice_search').value='';
  document.getElementById('filterArticoliAutocomplete').classList.remove('open');
  debouncedLiveSearch();
}
function clearModalCliente(){
  document.getElementById('f_cliente_search').value='';
  document.getElementById('f_cliente_id').value='';
  document.getElementById('clientiAutocompleteModal').classList.remove('open');
}
function clearModalCodice(){
  document.getElementById('f_codice').value='';
  document.getElementById('articoliAutocomplete').classList.remove('open');
  document.getElementById('f_descrizione').value='';
}
let filterClientiTimeout=null;
const filterClienteSearch=document.getElementById('filter_cliente_search');
const filterClienteId=document.getElementById('filter_cliente_id');
const filterClientiList=document.getElementById('filterClientiAutocomplete');
filterClienteSearch.addEventListener('input', function(){
  clearTimeout(filterClientiTimeout);
  const q=this.value.trim();
  filterClientiTimeout=setTimeout(()=>searchClienti(q, filterClientiList, filterClienteSearch, filterClienteId, true), 200);
});
filterClienteSearch.addEventListener('focus', function(){ searchClienti(this.value.trim(), filterClientiList, this, filterClienteId, true); });
async function searchClienti(q, listEl, inputEl, hiddenEl, isFilter){
  try{
    const res=await fetch('?api=search_clienti&q='+encodeURIComponent(q));
    const data=await res.json();
    renderClientiAutocomplete(data, listEl, inputEl, hiddenEl, isFilter);
  }catch(e){}
}
function renderClientiAutocomplete(items, listEl, inputEl, hiddenEl, isFilter){
  if(!items || items.length===0){
    listEl.innerHTML='<div class="autocomplete-empty">Nessun cliente trovato</div>';
    listEl.classList.add('open');
    return;
  }
  listEl.innerHTML=items.map(it=>`<div class="autocomplete-item" data-id="${it.id}" data-nome="${escapeHtml(it.ragione_sociale)}"><div><div class="code">${escapeHtml(it.ragione_sociale)}</div></div></div>`).join('');
  listEl.classList.add('open');
  listEl.querySelectorAll('.autocomplete-item').forEach(el=>{
    el.addEventListener('click', function(){
      hiddenEl.value=this.dataset.id;
      inputEl.value=this.dataset.nome;
      listEl.classList.remove('open');
      if(isFilter) debouncedLiveSearch();
      updateClearButtons();
    });
  });
}
let modalClientiTimeout=null;
const modalClienteSearch=document.getElementById('f_cliente_search');
const modalClienteId=document.getElementById('f_cliente_id');
const modalClientiList=document.getElementById('clientiAutocompleteModal');
modalClienteSearch.addEventListener('input', function(){
  clearTimeout(modalClientiTimeout);
  const q=this.value.trim();
  modalClienteId.value='';
  modalClientiTimeout=setTimeout(()=>searchClienti(q, modalClientiList, modalClienteSearch, modalClienteId, false), 200);
});
modalClienteSearch.addEventListener('focus', function(){ searchClienti(this.value.trim(), modalClientiList, this, modalClienteId, false); });
let filterArticoliTimeout=null;
const filterCodiceSearch=document.getElementById('filter_codice_search');
const filterArticoliList=document.getElementById('filterArticoliAutocomplete');
filterCodiceSearch.addEventListener('input', function(){
  clearTimeout(filterArticoliTimeout);
  const q=this.value.trim();
  filterArticoliTimeout=setTimeout(()=>searchArticoliFilter(q), 200);
});
filterCodiceSearch.addEventListener('focus', function(){ searchArticoliFilter(this.value.trim()); });
async function searchArticoliFilter(q){
  try{
    const res=await fetch('?api=search_articoli&q='+encodeURIComponent(q));
    const data=await res.json();
    renderFilterArticoliAutocomplete(data,q);
  }catch(e){}
}
function renderFilterArticoliAutocomplete(items,q){
  if(!items || items.length===0){
    filterArticoliList.innerHTML='<div class="autocomplete-empty">Nessun codice trovato</div>';
    filterArticoliList.classList.add('open');
    return;
  }
  filterArticoliList.innerHTML=items.map(it=>`<div class="autocomplete-item" data-codice="${escapeHtml(it.codice)}"><div><div class="code">${escapeHtml(it.codice)}</div><div class="desc">${escapeHtml(it.descrizione)}</div></div></div>`).join('');
  filterArticoliList.classList.add('open');
  filterArticoliList.querySelectorAll('.autocomplete-item').forEach(el=>{
    el.addEventListener('click', function(){
      filterCodiceSearch.value=this.dataset.codice;
      filterArticoliList.classList.remove('open');
      debouncedLiveSearch();
      updateClearButtons();
    });
  });
}
document.addEventListener('click', function(e){
  if(!e.target.closest('#filterClientiAutocomplete') && !e.target.closest('#filter_cliente_search') && !e.target.closest('#clear_filter_cliente')){ if(filterClientiList) filterClientiList.classList.remove('open'); }
  if(!e.target.closest('#clientiAutocompleteModal') && !e.target.closest('#f_cliente_search') && !e.target.closest('#clear_modal_cliente')){ if(modalClientiList) modalClientiList.classList.remove('open'); }
  if(!e.target.closest('#filterArticoliAutocomplete') && !e.target.closest('#filter_codice_search') && !e.target.closest('#clear_filter_codice')){ const fl=document.getElementById('filterArticoliAutocomplete'); if(fl) fl.classList.remove('open'); }
  if(!e.target.closest('#articoliAutocomplete') && !e.target.closest('#f_codice') && !e.target.closest('#clear_modal_codice')){ const al=document.getElementById('articoliAutocomplete'); if(al) al.classList.remove('open'); }
});
function openNewModal(){
  document.getElementById('modalTitle').textContent='Nuovo asset';
  document.getElementById('modalIdBadge').style.display='none';
  document.getElementById('modalIdBadge').textContent='';
  document.getElementById('assetForm').reset();
  document.getElementById('f_id').value='';
  document.getElementById('f_cliente_id').value='';
  document.getElementById('f_cliente_search').value='';
  document.getElementById('f_attivo').checked=true;
  document.getElementById('modalBackdrop').classList.add('open');
  setTimeout(()=>{ document.getElementById('f_cliente_search').focus(); },100);
  updateClearButtons();
}
async function openEditModal(id){
  document.getElementById('modalTitle').textContent='Modifica asset';
  document.getElementById('modalIdBadge').textContent='#'+id;
  document.getElementById('modalIdBadge').style.display='inline-flex';
  document.getElementById('modalBackdrop').classList.add('open');
  document.getElementById('f_descrizione').placeholder='Caricamento...';
  try{
    const res=await fetch('?api=get_asset&id='+encodeURIComponent(id));
    if(!res.ok) throw new Error('Errore rete');
    const data=await res.json();
    if(data.error) throw new Error(data.error);
    document.getElementById('f_id').value=data.id||'';
    document.getElementById('f_cliente_id').value=data.cliente_id||'';
    document.getElementById('f_cliente_search').value=data.cliente_nome||'';
    document.getElementById('f_codice').value=data.codice||'';
    document.getElementById('f_matricola').value=data.matricola||'';
    document.getElementById('f_descrizione').value=data.descrizione||'';
    document.getElementById('f_marca').value=data.marca||'';
    document.getElementById('f_modello').value=data.modello||'';
    document.getElementById('f_periodicita').value=data.periodicita||'';
    document.getElementById('f_data_installazione').value=data.data_installazione||'';
    document.getElementById('f_data_revisione').value=data.data_revisione||'';
    document.getElementById('f_garanzia').value=data.garanzia||'';
    document.getElementById('f_link').value=data.link||'';
    document.getElementById('f_note').value=data.note||'';
    document.getElementById('f_appuntamento').checked=data.appuntamento==1;
    document.getElementById('f_attivo').checked=data.attivo==1 || data.attivo===null;
    document.getElementById('f_descrizione').placeholder='Descrizione estesa';
    updateClearButtons();
  }catch(e){ alert('Errore caricamento asset: '+e.message); closeModal(); }
}
function closeModal(){ document.getElementById('modalBackdrop').classList.remove('open'); document.getElementById('articoliAutocomplete').classList.remove('open'); document.getElementById('clientiAutocompleteModal').classList.remove('open'); }
document.addEventListener('keydown', (e)=>{ if(e.key==='Escape'){ closeModal(); chiudiInterventoRevisione(); } });
document.getElementById('f_periodicita').addEventListener('input', function(){ this.value=this.value.replace(/\D/g,'').slice(0,2); });
document.getElementById('assetForm').addEventListener('submit', function(e){
  const clienteId=document.getElementById('f_cliente_id').value.trim();
  const codice=document.getElementById('f_codice').value.trim();
  if(!clienteId && !codice){ e.preventDefault(); alert('Attenzione: Cliente e Codice obbligatori.'); return false; }
  if(!clienteId){ e.preventDefault(); alert('Cliente obbligatorio.'); document.getElementById('f_cliente_search').focus(); return false; }
  if(!codice){ e.preventDefault(); alert('Codice obbligatorio.'); document.getElementById('f_codice').focus(); return false; }
});
let articoliTimeout=null; let articoliActiveIndex=-1;
const codiceInput=document.getElementById('f_codice');
const descrInput=document.getElementById('f_descrizione');
const acList=document.getElementById('articoliAutocomplete');
codiceInput.addEventListener('input', function(){
  clearTimeout(articoliTimeout);
  const q=this.value.trim();
  articoliTimeout=setTimeout(()=>{ searchArticoli(q); }, 200);
});
codiceInput.addEventListener('focus', function(){ searchArticoli(this.value.trim()); });
codiceInput.addEventListener('keydown', function(e){
  const items=acList.querySelectorAll('.autocomplete-item');
  if(!acList.classList.contains('open') || items.length===0) return;
  if(e.key==='ArrowDown'){ e.preventDefault(); articoliActiveIndex=Math.min(articoliActiveIndex+1, items.length-1); updateActiveItem(); }
  else if(e.key==='ArrowUp'){ e.preventDefault(); articoliActiveIndex=Math.max(articoliActiveIndex-1, 0); updateActiveItem(); }
  else if(e.key==='Enter'){ e.preventDefault(); if(articoliActiveIndex>=0) items[articoliActiveIndex].click(); }
  else if(e.key==='Escape'){ acList.classList.remove('open'); }
});
function updateActiveItem(){
  const items=acList.querySelectorAll('.autocomplete-item');
  items.forEach((it,i)=>{ it.classList.toggle('active', i===articoliActiveIndex); if(i===articoliActiveIndex) it.scrollIntoView({block:'nearest'}); });
}
async function searchArticoli(q){
  try{
    const res=await fetch('?api=search_articoli&q='+encodeURIComponent(q));
    const data=await res.json();
    renderArticoliAutocompleteModal(data,q);
  }catch(e){}
}
function renderArticoliAutocompleteModal(items, q){
  articoliActiveIndex=-1;
  if(!items || items.length===0){
    acList.innerHTML='<div class="autocomplete-empty">Nessun articolo trovato</div>';
    acList.classList.add('open');
    return;
  }
  acList.innerHTML=items.map(it=>`<div class="autocomplete-item" data-codice="${escapeHtml(it.codice)}" data-descrizione="${escapeHtml(it.descrizione)}"><div><div class="code">${escapeHtml(it.codice)}</div><div class="desc">${escapeHtml(it.descrizione)}</div></div><div class="meta">${it.um||''} ${it.listino ? '€'+parseFloat(it.listino).toFixed(2) : ''}</div></div>`).join('');
  acList.classList.add('open');
  acList.querySelectorAll('.autocomplete-item').forEach(el=>{
    el.addEventListener('click', function(){
      codiceInput.value=this.dataset.codice;
      descrInput.value=this.dataset.descrizione;
      acList.classList.remove('open');
      descrInput.focus(); descrInput.select();
      updateClearButtons();
    });
  });
}
function printFilteredList(){
  const win=window.open('', '_blank');
  const now=new Date().toLocaleString('it-IT');
  // Filtri attivi compatti
  let filtersHtml='';
  if(activeFiltersData.length===0){ filtersHtml='<span style="color:#64748b;font-style:italic">Nessun filtro applicato - tutti gli asset</span>'; }
  else {
    filtersHtml=activeFiltersData.map(f=>`<span style="display:inline-block;margin:2px 4px 2px 0;padding:2px 6px;background:#f1f5f9;border:1px solid #cbd5e1;border-radius:4px;font-size:8px"><strong style="color:#0c4a6e">${escapeHtml(f.label)}:</strong> ${escapeHtml(f.value)}</span>`).join('');
  }
  // Tabella compatta professionale A4
  let tableHead = `
    <tr>
      <th style="width:22px">#ID</th>
      <th>Cliente</th>
      <th>Codice</th>
      <th>Descrizione</th>
      <th>Matr.</th>
      <th>Marca/Modello</th>
      <th>Inst.</th>
      <th>Rev.</th>
      <th>Per.</th>
      <th>Garanzia</th>
      <th>Attivo</th>
      <th>App.</th>
    </tr>`;

  let tableRows = '';
  if(assetsData.length===0){
    tableRows = `<tr><td colspan="12" style="text-align:center;padding:12px;color:#64748b">Nessun asset trovato con i filtri applicati</td></tr>`;
  } else {
    tableRows = assetsData.map(a=>{
      const cliente = escapeHtml((a.cliente_nome||'').substring(0,28));
      const codice = escapeHtml(a.codice||'');
      const descr = escapeHtml((a.descrizione||'').substring(0,55));
      const matr = escapeHtml((a.matricola||'').substring(0,14));
      const marcaMod = escapeHtml(((a.marca||'')+' '+(a.modello||'')).trim().substring(0,22) || '—');
      const inst = a.data_installazione ? formatDataEU(a.data_installazione) : '—';
      const rev = a.data_revisione ? formatDataEU(a.data_revisione) : '—';
      const per = a.periodicita ? a.periodicita+'m' : '—';
      const gar = a.garanzia ? formatDataEU(a.garanzia) : '—';
      const attivo = a.attivo==1 ? 'Sì' : 'No';
      const app = a.appuntamento==1 ? 'Sì' : 'No';
      const revClass = a.data_revisione ? ' style="background:#fef9c3;font-weight:700"' : '';
      return `<tr>
        <td style="font-family:JetBrains Mono,monospace;font-weight:700;text-align:center">#${a.id}</td>
        <td style="font-weight:600;max-width:110px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${cliente}</td>
        <td style="font-family:JetBrains Mono,monospace;font-weight:600">${codice}</td>
        <td style="max-width:160px;white-space:normal;word-break:break-word">${descr}</td>
        <td style="font-family:JetBrains Mono,monospace;font-size:7px">${matr}</td>
        <td>${marcaMod}</td>
        <td${a.data_installazione?'':''}>${inst}</td>
        <td${revClass}>${rev}</td>
        <td style="text-align:center">${per}</td>
        <td>${gar}</td>
        <td style="text-align:center">${attivo}</td>
        <td style="text-align:center">${app}</td>
      </tr>`;
    }).join('');
  }

  const htmlContent = `<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<title>Stampa Asset Filtrati - ${now}</title>
<style>
  @page{ size: A4 landscape; margin: 8mm 8mm 10mm 8mm; }
  *{ box-sizing:border-box; -webkit-print-color-adjust:exact !important; print-color-adjust:exact !important; }
  body{ font-family: Inter, system-ui, -apple-system, sans-serif; margin:0; padding:12px; color:#0f172a; font-size:8px; line-height:1.3; background:white; }
  .print-header{ display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2.5px solid #0c4a6e; padding-bottom:8px; margin-bottom:8px; }
  .print-header h1{ margin:0; font-size:14px; font-weight:800; color:#0c4a6e; letter-spacing:-0.02em; }
  .print-header .meta{ text-align:right; font-size:7.5px; color:#475569; line-height:1.4; }
  .print-header .meta strong{ color:#0f172a; }
  .filters-box{ background:#f8fafc; border:1px solid #e2e8f0; border-left:3px solid #0ea5e9; border-radius:6px; padding:6px 8px; margin-bottom:10px; }
  .filters-box h3{ margin:0 0 4px 0; font-size:8.5px; font-weight:800; color:#0c4a6e; text-transform:uppercase; letter-spacing:0.05em; }
  .table-wrap-print{ border:1px solid #cbd5e1; border-radius:6px; overflow:hidden; }
  table{ width:100%; border-collapse:collapse; font-size:7.2px; }
  thead th{ background:#0c4a6e; color:white; font-weight:800; text-transform:uppercase; font-size:6.5px; letter-spacing:0.04em; padding:5px 4px; border:0.5px solid #0c4a6e; white-space:nowrap; text-align:left; }
  tbody td{ padding:3.5px 4px; border-bottom:0.5px solid #e2e8f0; border-right:0.5px solid #f1f5f9; vertical-align:top; }
  tbody tr:nth-child(even){ background:#f8fafc; }
  tbody tr:hover{ background:#f1f5f9; }
  .footer{ margin-top:10px; padding-top:6px; border-top:1px solid #e2e8f0; display:flex; justify-content:space-between; font-size:6.5px; color:#64748b; }
  .badge{ display:inline-block; padding:1px 4px; border-radius:3px; font-size:6px; font-weight:700; }
  .badge-si{ background:#dcfce7; color:#166534; border:1px solid #86efac; }
  .badge-no{ background:#f1f5f9; color:#64748b; border:1px solid #e2e8f0; }
  @media print{ body{ padding:0; } .no-print{ display:none !important; } }
</style>
</head>
<body>
  <div class="print-header">
    <div>
      <h1>📦 Gestione Asset - Lista Filtrata</h1>
      <div style="font-size:8px;color:#334155;margin-top:2px">Stampa professionale compatta A4 landscape - occupazione spazio ottimizzata</div>
    </div>
    <div class="meta">
      <div><strong>Data stampa:</strong> ${now}</div>
      <div><strong>Record totali:</strong> ${assetsData.length} / ${typeof totalCount !== 'undefined' ? totalCount : assetsData.length}</div>
      <div><strong>Filtri attivi:</strong> ${activeFiltersData.length}</div>
    </div>
  </div>
  <div class="filters-box">
    <h3>🔍 Filtri applicati (${activeFiltersData.length})</h3>
    <div>${filtersHtml}</div>
  </div>
  <div class="table-wrap-print">
    <table>
      <thead>${tableHead}</thead>
      <tbody>${tableRows}</tbody>
    </table>
  </div>
  <div class="footer">
    <div>© Softline Cloud Srl - Gestionale Asset v9 - Stampa filtrata professionale</div>
    <div>Pagina 1 di 1 - ${now} - ${assetsData.length} asset</div>
  </div>
  <script>window.onload=function(){ setTimeout(function(){ window.print(); }, 300); }<\/script>
</body>
</html>`;

  win.document.open();
  win.document.write(htmlContent);
  win.document.close();
}
function escapeHtml(s){ if(!s) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

// --- LOGICA INTERVENTO REVISIONE (identica a calendario.php showConfirmRevisioneIntervento) ---
function formatDataEU(dateStr){
  if(!dateStr) return '';
  try{
    if(dateStr.includes('/')) return dateStr;
    let d=new Date(dateStr);
    if(isNaN(d)) return dateStr;
    return String(d.getDate()).padStart(2,'0')+'/'+String(d.getMonth()+1).padStart(2,'0')+'/'+d.getFullYear();
  }catch(e){ return dateStr; }
}
function showToast(msg, type='info', duration=3500){
  let container=document.getElementById('toastContainer');
  if(!container){ container=document.createElement('div'); container.id='toastContainer'; document.body.appendChild(container); }
  const toast=document.createElement('div');
  toast.className='toast-prof toast-'+type;
  toast.innerHTML=`<div class="toast-content"><div class="toast-msg">${msg}</div></div><button class="toast-close" onclick="this.parentElement.remove()">✕</button>`;
  container.appendChild(toast);
  setTimeout(()=>{ toast.style.animation='toastSlideOutRight 0.38s forwards'; setTimeout(()=>toast.remove(),400); }, duration);
}
let revisioneLock=false;
function apriInterventoRevisione(btnEl, assetId, clienteId, codice, descrizione, clienteNome, dataRevisione, garanzia, periodicita, appuntamento){
  // SINGLE CLICK GUARD - senior anti-double
  if(revisioneLock) return;
  if(btnEl){ btnEl.classList.add('busy'); btnEl.disabled=true; }
  revisioneLock=true;
  setTimeout(()=>{ revisioneLock=false; if(btnEl){ btnEl.classList.remove('busy'); btnEl.disabled=false; } }, 2500);

  // Supporta chiamata con btnEl come primo arg - estrai params se btnEl è elemento
  if(btnEl && typeof btnEl === 'object' && btnEl.tagName==='BUTTON'){
    // params già corretti, procedi
  } else if(typeof btnEl === 'number'){
    // fallback vecchia signature senza btn (retrocompatibilità)
    periodicita=appuntamento; garanzia=periodicita; dataRevisione=garanzia; clienteNome=dataRevisione; descrizione=clienteNome; codice=descrizione; clienteId=codice; assetId=btnEl; btnEl=null;
    // recupera altri da arguments
    let args=Array.from(arguments);
    if(args.length>=9){ appuntamento=args[8]; periodicita=args[7]; garanzia=args[6]; dataRevisione=args[5]; clienteNome=args[4]; descrizione=args[3]; codice=args[2]; clienteId=args[1]; assetId=args[0]; }
  }
  // Blocca se già appuntamento SI (giallo chiaro)
  if(appuntamento==1){

    showToast('⚠️ Appuntamento già SI per '+escapeHtml(codice)+' - giallo chiaro - non è possibile generare nuovo intervento', 'info', 5000);
    return;
  }
  // Mostra conferma come in calendario.php showConfirmRevisioneIntervento
  let container=document.getElementById('toastContainer');
  if(!container){ container=document.createElement('div'); container.id='toastContainer'; document.body.appendChild(container); }
  const toast=document.createElement('div');
  toast.className='toast-prof toast-warning';
  toast.style.pointerEvents='auto';
  const dataRevEU=formatDataEU(dataRevisione);
  const garEU=formatDataEU(garanzia);
  toast.innerHTML=`
    <div class="toast-icon" style="background:#fce7f3;color:#701a75;">🔧</div>
    <div class="toast-content">
      <div style="font-weight:800;font-size:13px;margin-bottom:4px;text-transform:uppercase;color:#701a75">Inserire come intervento?</div>
      <div style="line-height:1.4;">
        <strong>${escapeHtml(codice)}</strong> ${escapeHtml(descrizione).substring(0,60)}<br>
        <span style="font-size:11px;opacity:0.85;">Cliente: ${escapeHtml(clienteNome)} • Rev: ${escapeHtml(dataRevEU)} ${garEU ? '• Gar: '+escapeHtml(garEU) : ''} ${periodicita ? '• Per: '+escapeHtml(periodicita)+' mesi' : ''}</span><br>
        <span style="font-size:11px;color:#701a75;font-weight:600;margin-top:4px;display:inline-block;">Vuoi creare intervento? Appuntamento verrà impostato a SI (giallo chiaro)</span>
      </div>
      <div style="margin-top:12px;display:flex;gap:8px;">
        <button class="btn-toast-si" style="background:#d97706;color:#fff;border:none;padding:7px 16px;border-radius:8px;font-weight:700;cursor:pointer;">✓ SI</button>
        <button class="btn-toast-no" style="background:#fff;border:1.5px solid #e2e8f0;color:#334155;padding:7px 14px;border-radius:8px;font-weight:600;cursor:pointer;">✕ NO</button>
      </div>
    </div>
    <button class="toast-close">✕</button>
    <div class="toast-progress" style="position:absolute;bottom:0;left:0;height:3px;width:100%;background:#d97706;animation:toastProgress linear forwards;animation-duration:15000ms"></div>
  `;
  function dismiss(){ toast.style.animation='toastSlideOutRight 0.38s forwards'; setTimeout(()=>{ if(toast.parentNode) toast.remove(); },400); }
  toast.querySelector('.toast-close').addEventListener('click', dismiss);
  toast.querySelector('.btn-toast-no').addEventListener('click', dismiss);
  toast.querySelector('.btn-toast-si').addEventListener('click', ()=>{
    dismiss();
    // Apri modale vera e propria con prefill identico a calendario
    apriModaleInterventoRevisione(assetId, clienteId, codice, descrizione, clienteNome, dataRevisione, garanzia, periodicita);
  });
  container.appendChild(toast);
  setTimeout(dismiss, 15000);
}
function apriModaleInterventoRevisione(assetId, clienteId, codice, descrizione, clienteNome, dataRevisione, garanzia, periodicita){
  const now = new Date();
  let dataISO = dataRevisione ? dataRevisione : now.toISOString().split('T')[0];
  if(dataISO.length===10) dataISO+='T09:00';
  else if(dataISO.length>16) dataISO=dataISO.substring(0,16);
  document.getElementById('rev_cliente_id').value=clienteId;
  document.getElementById('rev_cliente_nome').value=clienteNome;
  document.getElementById('rev_asset_id_hidden').value=assetId;
  document.getElementById('rev_data_intervento').value=dataISO;
  document.getElementById('rev_asset_badge').textContent=codice+' - '+(descrizione||'').substring(0,40);
  // Nota precompilata identica a calendario.php
  let notaPrefill = `Intervento generato da garanzia/revisione asset
Revisione asset: ${codice} - ${descrizione}
Cliente: ${clienteNome}
Data revisione: ${formatDataEU(dataRevisione)} ${garanzia ? ' - Garanzia: '+formatDataEU(garanzia) : ''}
Periodicità: ${periodicita ? periodicita+' mesi' : 'N/D'}
Appuntamento verrà impostato a SI (giallo chiaro)`;
  document.getElementById('rev_note_readonly').value=notaPrefill;
  document.getElementById('rev_note_extra').value='';
  aggiornaNoteConcatenate();
  // Carica asset selector per cliente
  caricaAssetPerClienteRev(clienteId, [assetId]);
  // Apri modale
  let overlay=document.getElementById('modalInterventoRevisione');
  overlay.classList.add('show');
  overlay.style.display='flex';
  document.body.classList.add('modal-open');
  document.getElementById('rev_ore').value='1';
  document.getElementById('display_minuti_rev').textContent='60 min';
}
function chiudiInterventoRevisione(){
  let overlay=document.getElementById('modalInterventoRevisione');
  overlay.classList.remove('show');
  overlay.style.display='none';
  document.body.classList.remove('modal-open');
  revisioneLock=false;
  document.querySelectorAll('.btn-rev-mini.busy').forEach(b=>{ b.classList.remove('busy'); b.disabled=false; });
  document.querySelectorAll('.rev-asset-hidden').forEach(e=>e.remove());
}
function aggiornaDisplayMinuti(inputId, displayId){
  let el=document.getElementById(inputId);
  let disp=document.getElementById(displayId);
  if(!el || !disp) return;
  let ore=parseFloat(el.value)||0;
  let min=Math.round(ore*60);
  disp.textContent=min+' min';
}
document.getElementById('rev_ore').addEventListener('input', ()=>aggiornaDisplayMinuti('rev_ore','display_minuti_rev'));
  let extraNoteEl=document.getElementById('rev_note_extra'); if(extraNoteEl){ extraNoteEl.addEventListener('input', aggiornaNoteConcatenate); }
  let formRev=document.getElementById('form_intervento_rev'); if(formRev){ formRev.addEventListener('submit', function(e){ aggiornaNoteConcatenate(); }); }
function caricaAssetPerClienteRev(clienteId, preselected){
  let container=document.getElementById('asset_selector_rev');
  let countEl=document.getElementById('asset_count_rev');
  if(!clienteId){ container.innerHTML='<small style="color:#6c757d;grid-column:1/-1;padding:8px;">Seleziona prima un cliente</small>'; return; }
  let assetsCliente = ASSET_ALL.filter(a=> parseInt(a.cliente_id)==parseInt(clienteId));
  if(assetsCliente.length===0){
    container.innerHTML='<small style="color:#6c757d;grid-column:1/-1;padding:8px;">Nessun asset attivo per questo cliente</small>';
    countEl.textContent='0 asset selezionati';
    return;
  }
  container.innerHTML=assetsCliente.map(a=>{
    let isChecked = preselected && preselected.includes(parseInt(a.id)) ? 'checked' : '';
    let isSelected = isChecked ? true : false;
    let isApp = parseInt(a.appuntamento)==1;
    let badgeApp = isApp ? '<span style="background:#fef9c3;border:1px solid #facc15;padding:1px 5px;border-radius:6px;font-size:9px;font-weight:800;color:#854d0e;margin-left:6px;">SI</span>' : '';
    // READONLY: solo l'asset cliccato è selezionato e non modificabile, altri disabilitati visivamente ma deselezionati
    let isThisAsset = preselected && preselected.includes(parseInt(a.id));
    let readonlyAttr = 'disabled'; // tutto readonly per senior requirement
    let cardClass = isThisAsset ? 'asset-selected-card' : '';
    let opacity = isThisAsset ? '1' : '0.55';
    // solo l'asset corrente rimane checked e readonly
    let checkedFinal = isThisAsset ? 'checked' : '';
    return `<label class="${cardClass}" style="display:flex;flex-direction:column;border:1px solid ${isThisAsset ? '#7dd3fc' : '#e2e8f0'};border-radius:8px;padding:8px 10px;background:${isThisAsset ? 'linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%)' : '#f8fafc'};cursor:${isThisAsset ? 'default' : 'not-allowed'};font-size:12px;opacity:${opacity};pointer-events:${isThisAsset ? 'none' : 'none'}">
      <span style="display:flex;align-items:center;gap:6px;"><input type="checkbox" name="asset_ids[]" value="${a.id}" ${checkedFinal} ${readonlyAttr} style="width:16px;height:16px;accent-color:#0ea5e9"> <span style="font-family:JetBrains Mono,monospace;font-weight:800;color:#0c4a6e">${escapeHtml(a.codice||'')}</span> ${badgeApp} ${isThisAsset ? '<span style="background:#0ea5e9;color:white;padding:1px 6px;border-radius:999px;font-size:9px;font-weight:800;margin-left:4px;">SELEZIONATO</span>' : ''}</span>
      <span style="font-size:11px;color:#334155;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;margin-top:3px;font-weight:600">${escapeHtml(a.descrizione||a.marca||'')}</span>
      <span style="font-size:10px;color:#0369a1;font-weight:600">Rev: ${a.data_revisione ? formatDataEU(a.data_revisione) : '—'} ${a.garanzia ? ' Gar: '+formatDataEU(a.garanzia) : ''}</span>
    </label>`;
  }).join('');
  // Forza solo asset selezionato nel count e assicurati che il form invii comunque l'id anche se disabled (aggiungi hidden)
  // Rimuovi eventuali hidden precedenti
  document.querySelectorAll('.rev-asset-hidden').forEach(e=>e.remove());
  if(preselected && preselected.length>0){
    preselected.forEach(pid=>{
      let hid=document.createElement('input');
      hid.type='hidden'; hid.name='asset_ids[]'; hid.value=pid; hid.className='rev-asset-hidden';
      document.getElementById('form_intervento_rev').appendChild(hid);
    });
  }
  aggiornaCountAssetRev();
}
function aggiornaCountAssetRev(){
  let checks=document.querySelectorAll('#asset_selector_rev input[type=checkbox]:checked');
  document.getElementById('asset_count_rev').textContent=checks.length+' asset selezionati';
}
function aggiornaNoteConcatenate(){
  let base=document.getElementById('rev_note_readonly') ? document.getElementById('rev_note_readonly').value : '';
  let extra=document.getElementById('rev_note_extra') ? document.getElementById('rev_note_extra').value.trim() : '';
  let finale=base;
  if(extra!==''){
    finale = base + "\n\n--- Note aggiuntive ---\n" + extra;
  }
  let hidden=document.getElementById('rev_note');
  if(hidden) hidden.value=finale;
}

// =========================================================
// FIX MOBILE SCROLLABLE - JS OVERRIDE SENIOR
// Gestione body scroll lock + reset scrollTop modali
// =========================================================
(function(){
  function lockBody(){
    document.body.classList.add('modal-open');
    document.documentElement.style.overflow='hidden';
  }
  function unlockBodyIfNoModal(){
    const rev=document.getElementById('modalInterventoRevisione');
    const isRevOpen=rev && rev.classList.contains('show') && rev.style.display!=='none';
    const asset=document.getElementById('modalBackdrop');
    const isAssetOpen=asset && asset.classList.contains('open');
    if(!isRevOpen && !isAssetOpen){
      document.body.classList.remove('modal-open');
      document.documentElement.style.overflow='';
    }
  }
  // Patch openNewModal
  const _openNew = window.openNewModal;
  window.openNewModal = function(){
    if(typeof _openNew === 'function'){
      // chiama originale ma senza sovrascrivere lock
      document.getElementById('modalTitle').textContent='Nuovo asset';
      const badge=document.getElementById('modalIdBadge');
      if(badge){ badge.style.display='none'; badge.textContent=''; }
      const form=document.getElementById('assetForm');
      if(form) form.reset();
      const fid=document.getElementById('f_id');
      if(fid) fid.value='';
      const fcid=document.getElementById('f_cliente_id');
      if(fcid) fcid.value='';
      const fcs=document.getElementById('f_cliente_search');
      if(fcs) fcs.value='';
      const fa=document.getElementById('f_attivo');
      if(fa) fa.checked=true;
      document.getElementById('modalBackdrop').classList.add('open');
      setTimeout(()=>{ const el=document.getElementById('f_cliente_search'); if(el) el.focus(); },100);
      if(typeof updateClearButtons==='function') updateClearButtons();
    }
    lockBody();
    const bd=document.getElementById('modalBackdrop');
    if(bd){ bd.scrollTop=0; const mb=bd.querySelector('.modal-body'); if(mb) mb.scrollTop=0; }
  };
  // Patch openEditModal
  const _openEdit = window.openEditModal;
  window.openEditModal = async function(id){
    lockBody();
    if(typeof _openEdit === 'function'){
      await _openEdit(id);
    }
    const bd=document.getElementById('modalBackdrop');
    if(bd){ bd.scrollTop=0; const mb=bd.querySelector('.modal-body'); if(mb) mb.scrollTop=0; }
    lockBody();
  };
  // Patch closeModal
  const _closeModal = window.closeModal;
  window.closeModal = function(){
    if(typeof _closeModal === 'function'){
      _closeModal();
    } else {
      const bd=document.getElementById('modalBackdrop');
      if(bd) bd.classList.remove('open');
      const ac1=document.getElementById('articoliAutocomplete');
      if(ac1) ac1.classList.remove('open');
      const ac2=document.getElementById('clientiAutocompleteModal');
      if(ac2) ac2.classList.remove('open');
    }
    setTimeout(unlockBodyIfNoModal,50);
  };
  // Patch apriInterventoRevisione - mantiene originale
  const _apriRev = window.apriInterventoRevisione;
  window.apriInterventoRevisione = function(...args){
    if(typeof _apriRev === 'function'){
      _apriRev(...args);
    }
    lockBody();
    const ov=document.getElementById('modalInterventoRevisione');
    if(ov){ ov.scrollTop=0; const inner=ov.querySelector('.modal-nuovo-inner'); if(inner) inner.scrollTop=0; }
  };
  // Patch chiudiInterventoRevisione
  const _chiudiRev = window.chiudiInterventoRevisione;
  window.chiudiInterventoRevisione = function(){
    if(typeof _chiudiRev === 'function'){
      _chiudiRev();
    } else {
      const ov=document.getElementById('modalInterventoRevisione');
      if(ov){ ov.classList.remove('show'); ov.style.display='none'; }
    }
    setTimeout(unlockBodyIfNoModal,50);
  };
})();

</script>
</body>
</html>

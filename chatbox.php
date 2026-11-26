<?php
error_reporting(0);
ini_set('display_errors', 0);
ini_set('html_errors', 0);
ini_set('display_startup_errors', 0);
ob_start();
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/db.php';
require __DIR__ . '/presenza.php';

// =========================================================
// SICUREZZA SERVER-SIDE - tutti i tecnici loggati, senza modificare altro
// 1) Devi essere loggato
// 2) Tecnico rivalidato dal DB a ogni richiesta (deve esistere, admin o no)
//    Come per get_scadenze_cliente.php / invia_email.php / articoli.php: la chat
//    interroga tutto il DB (interventi, clienti, costi, asset), quindi nessun accesso anonimo,
//    ma la usano tutti i tecnici, non solo admin.
// 3) Nessun accesso anonimo - chiunque aprisse chatbox.php direttamente
//    potrebbe chiedere "mostra tutti gli interventi" e vedere tutto.
// Per POST domanda (fetch JSON) si risponde 403 JSON, per la pagina intera si va a login.php.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['domanda'])) {
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['tipo' => 'testo', 'risposta' => '🔒 Accesso negato. Devi essere loggato.', 'dati' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    while (ob_get_level() > 0) ob_end_clean();
    header('Location: login.php');
    exit;
}
$tecnicoIdChatbox = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoEsisteChatbox = false;
try {
    if ($tecnicoIdChatbox > 0 && isset($pdo)) {
        $stmtSec = $pdo->prepare("SELECT id FROM tecnici WHERE id = :id");
        $stmtSec->execute([':id' => $tecnicoIdChatbox]);
        if ($stmtSec->fetch(PDO::FETCH_ASSOC)) {
            $tecnicoEsisteChatbox = true;
        }
    }
} catch (Throwable $e) {}
if (!$tecnicoEsisteChatbox) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['domanda'])) {
        while (ob_get_level() > 0) ob_end_clean();
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['tipo' => 'testo', 'risposta' => '🔒 Accesso negato. Tecnico non riconosciuto.', 'dati' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Tecnico non riconosciuto.</div>';
    exit;
}

function formatData($iso){ if(empty($iso)) return 'N/D'; try{ $dt=new DateTime($iso); return $dt->format('d/m/Y H:i'); }catch(Exception $e){ return $iso; } }
function formatDataSolo($iso){ if(empty($iso)) return 'N/D'; try{ $dt=new DateTime($iso); return $dt->format('d/m/Y'); }catch(Exception $e){ return $iso; } }
function calcola_secondi_lavorativi($a,$b){
    if(empty($a)||empty($b)) return 0;
    try{ $s=new DateTime($a); $e=new DateTime($b);}catch(Exception $ex){return 0;}
    if($e<=$s) return 0;
    $tot=0; $g=clone $s; $g->setTime(0,0,0); $fg=clone $e; $fg->setTime(0,0,0);
    $fasce=[[9,0,13,0],[15,0,19,0]];
    while($g<=$fg){ $dow=(int)$g->format('N'); if($dow>=1&&$dow<=5){ foreach($fasce as $f){ $iF=clone $g; $iF->setTime($f[0],$f[1],0); $fF=clone $g; $fF->setTime($f[2],$f[3],0); $oI=$s>$iF?$s:$iF; $oF=$e<$fF?$e:$fF; if($oF>$oI) $tot+=$oF->getTimestamp()-$oI->getTimestamp(); } } $g->modify('+1 day'); }
    return $tot;
}
function format_ore($sec){ $h=$sec/3600; if($h<0.01) return 'meno di 1 min'; $tm=(int)round($h*60); $g=intdiv($tm,480); $r=$tm%480; $hh=intdiv($r,60); $m=$r%60; $p=[]; if($g>0)$p[]=$g.'g'; if($hh>0)$p[]=$hh.'h'; if($m>0&&$g==0)$p[]=$m.'m'; return implode(' ',$p).' lav.'; }
function formatRowsTabella($rows){
    foreach($rows as &$r){
        if(isset($r['data_intervento'])) $r['data_intervento']=formatData($r['data_intervento']);
        if(isset($r['data_chiusura'])) $r['data_chiusura']=formatData($r['data_chiusura']);
        if(isset($r['data_installazione'])) $r['data_installazione']=formatDataSolo($r['data_installazione']);
        if(isset($r['data_revisione'])) $r['data_revisione']=formatDataSolo($r['data_revisione']);
        if(isset($r['garanzia'])) $r['garanzia']=formatDataSolo($r['garanzia']);
        if(isset($r['created_at'])) $r['created_at']=formatData($r['created_at']);
        if(isset($r['updated_at'])) $r['updated_at']=formatData($r['updated_at']);
        if(isset($r['descrizione']) && mb_strlen($r['descrizione'])>80) $r['descrizione']=mb_substr($r['descrizione'],0,80).'...';
        if(isset($r['note']) && mb_strlen($r['note'])>100) $r['note']=mb_substr($r['note'],0,100).'...';
        if(isset($r['indirizzo']) && mb_strlen($r['indirizzo'])>50) $r['indirizzo']=mb_substr($r['indirizzo'],0,50).'...';
    }
    return $rows;
}
function parsePeriodo($testo){
    $testo = mb_strtolower($testo,'UTF-8'); $oggi = new DateTime(); $data_da = null; $data_a = null; $label = null;
    $mesi = ['gennaio'=>1,'febbraio'=>2,'marzo'=>3,'aprile'=>4,'maggio'=>5,'giugno'=>6,'luglio'=>7,'agosto'=>8,'settembre'=>9,'ottobre'=>10,'novembre'=>11,'dicembre'=>12];
    if(strpos($testo,'oggi')!==false){ $data_da=$oggi->format('Y-m-d'); $data_a=$oggi->format('Y-m-d'); $label='oggi '. $oggi->format('d/m/Y'); }
    elseif(strpos($testo,'ieri')!==false){ $ieri=clone $oggi; $ieri->modify('-1 day'); $data_da=$ieri->format('Y-m-d'); $data_a=$ieri->format('Y-m-d'); $label='ieri '.$ieri->format('d/m/Y'); }
    elseif(strpos($testo,'questa settimana')!==false){ $lun=clone $oggi; $lun->modify('monday this week'); $dom=clone $lun; $dom->modify('+6 days'); $data_da=$lun->format('Y-m-d'); $data_a=$dom->format('Y-m-d'); $label='questa settimana'; }
    elseif(strpos($testo,'scorsa settimana')!==false || strpos($testo,'ultima settimana')!==false){ $lun=clone $oggi; $lun->modify('monday last week'); $dom=clone $lun; $dom->modify('+6 days'); $data_da=$lun->format('Y-m-d'); $data_a=$dom->format('Y-m-d'); $label='scorsa settimana'; }
    elseif(strpos($testo,'questo mese')!==false){ $data_da=$oggi->format('Y-m-01'); $data_a=$oggi->format('Y-m-t'); $label='questo mese '. $oggi->format('m/Y'); }
    elseif(strpos($testo,'scorso mese')!==false || strpos($testo,'ultimo mese')!==false){ $prev=clone $oggi; $prev->modify('first day of last month'); $data_da=$prev->format('Y-m-01'); $data_a=$prev->format('Y-m-t'); $label='scorso mese '.$prev->format('m/Y'); }
    elseif(strpos($testo,'quest\'anno')!==false || strpos($testo,'questo anno')!==false){ $data_da=$oggi->format('Y-01-01'); $data_a=$oggi->format('Y-12-31'); $label='quest\'anno '.$oggi->format('Y'); }
    elseif(strpos($testo,'anno scorso')!==false || strpos($testo,'scorso anno')!==false){ $y=(int)$oggi->format('Y')-1; $data_da="$y-01-01"; $data_a="$y-12-31"; $label="anno scorso $y"; }
    else {
        foreach($mesi as $nome=>$num){ if(preg_match('/\b'.$nome.'\s+(\d{4})\b/', $testo, $m)){ $y=(int)$m[1]; $data_da=sprintf('%04d-%02d-01',$y,$num); $data_a=date('Y-m-t',strtotime($data_da)); $label="$nome $y"; break; } }
        if(!$data_da){ foreach($mesi as $nome=>$num){ if(preg_match('/\b'.$nome.'\b/', $testo)){ $y=(int)$oggi->format('Y'); if(preg_match('/\b(\d{4})\b/', $testo, $my)) $y=(int)$my[1]; $data_da=sprintf('%04d-%02d-01',$y,$num); $data_a=date('Y-m-t',strtotime($data_da)); $label="$nome $y"; break; } } }
        if(!$data_da && preg_match('/\b(20\d{2})\b/', $testo, $m)){ $y=(int)$m[1]; $data_da="$y-01-01"; $data_a="$y-12-31"; $label="anno $y"; }
        if(preg_match('/dal\s+(\d{1,2}\/\d{1,2}\/\d{4})\s+al\s+(\d{1,2}\/\d{1,2}\/\d{4})/', $testo, $m)){ $da = DateTime::createFromFormat('d/m/Y', $m[1]); $a = DateTime::createFromFormat('d/m/Y', $m[2]); if($da && $a){ $data_da=$da->format('Y-m-d'); $data_a=$a->format('Y-m-d'); $label='dal '.$da->format('d/m/Y').' al '.$a->format('d/m/Y'); } }
        if(preg_match('/(\d{1,2}\/\d{1,2}\/\d{4})/', $testo, $m) && !$data_da){ $da = DateTime::createFromFormat('d/m/Y', $m[1]); if($da){ $data_da=$da->format('Y-m-d'); $data_a=$da->format('Y-m-d'); $label=$da->format('d/m/Y'); } }
        if(preg_match('/ultimi\s+(\d+)\s+giorni/', $testo, $m)){ $gg=(int)$m[1]; $da=clone $oggi; $da->modify("-$gg days"); $data_da=$da->format('Y-m-d'); $data_a=$oggi->format('Y-m-d'); $label="ultimi $gg giorni"; }
        if(preg_match('/ultimi\s+(\d+)\s+mesi/', $testo, $m)){ $mm=(int)$m[1]; $da=clone $oggi; $da->modify("-$mm months"); $data_da=$da->format('Y-m-d'); $data_a=$oggi->format('Y-m-d'); $label="ultimi $mm mesi"; }
    }
    return ['da'=>$data_da,'a'=>$data_a,'label'=>$label];
}

function parseFiltriEstesi($domanda_orig, $pdo){
    $d = mb_strtolower($domanda_orig,'UTF-8');
    $filtri = [
        'cliente_id'=>null,'cliente_nome'=>null,
        'cliente_codice'=>null,'cliente_piva'=>null,'cliente_cf'=>null,'cliente_email'=>null,'cliente_tel'=>null,'cliente_indirizzo'=>null,'cliente_cap'=>null,
        'tecnico_id'=>null,'tecnico_nome'=>null,
        'servizio_id'=>null,'servizio_nome'=>null,
        'tipo_id'=>null,'tipo_nome'=>null,
        'risolto'=>null,'da_fatturare'=>null,
        'data_da'=>null,'data_a'=>null,'periodo_label'=>null,
        'data_chiusura_da'=>null,'data_chiusura_a'=>null,
        'costo_min'=>null,'costo_max'=>null,'ore_min'=>null,'ore_max'=>null,
        'accettatore'=>null,'allegato'=>null,'note_contains'=>null,
        'citta'=>null,'provincia'=>null,'cap'=>null,
        'marca'=>null,'modello'=>null,'asset_codice'=>null,'asset_matricola'=>null,'asset_descrizione'=>null,'asset_note'=>null,'asset_link'=>null,
        'garanzia_da'=>null,'garanzia_a'=>null,'garanzia_stato'=>null,
        'install_da'=>null,'install_a'=>null,
        'revisione_da'=>null,'revisione_a'=>null,'revisione_stato'=>null,
        'appuntamento'=>null,
        'articolo_codice'=>null,'articolo_descr'=>null,'articolo_costo_min'=>null,'articolo_costo_max'=>null,'articolo_listino_min'=>null,'articolo_listino_max'=>null,'articolo_iva'=>null,'articolo_iva_min'=>null,'articolo_iva_max'=>null,'articolo_um'=>null,
        'materiale_attivo'=>false,'materiale_articolo'=>null,'materiale_descrizione'=>null,'materiale_um'=>null,'materiale_iva'=>null,'materiale_iva_min'=>null,'materiale_iva_max'=>null,'materiale_prezzo_min'=>null,'materiale_prezzo_max'=>null,'materiale_qta_min'=>null,'materiale_qta_max'=>null,'materiale_totale_min'=>null,'materiale_totale_max'=>null,'materiale_testo'=>null,'materiale_data_da'=>null,'materiale_data_a'=>null,
        'senza_cliente'=>false,'senza_tecnico'=>false,'senza_allegato'=>false,'con_link'=>null,
        'order_by'=>null,'order_dir'=>'DESC','limit'=>15,
        'fulltext'=>null,
        'cliente_cercato'=>null
    ];

    // Dizionari
    $clienti_all = $pdo->query("SELECT id, ragione_sociale, citta, provincia FROM clienti WHERE ragione_sociale IS NOT NULL")->fetchAll();
    $tecnici_all = $pdo->query("SELECT id, nome FROM tecnici")->fetchAll();
    $servizi_all = $pdo->query("SELECT id, nome_servizio FROM servizi")->fetchAll();
    $tipi_all = $pdo->query("SELECT id, tipo FROM tipi_intervento")->fetchAll();
    $marche_all = $pdo->query("SELECT DISTINCT marca FROM asset WHERE marca IS NOT NULL AND marca!=''")->fetchAll(PDO::FETCH_COLUMN);
    $modelli_all = $pdo->query("SELECT DISTINCT modello FROM asset WHERE modello IS NOT NULL AND modello!='' LIMIT 100")->fetchAll(PDO::FETCH_COLUMN);
    $citta_all = $pdo->query("SELECT DISTINCT citta FROM clienti WHERE citta IS NOT NULL AND citta!=''")->fetchAll(PDO::FETCH_COLUMN);
    $prov_all = $pdo->query("SELECT DISTINCT provincia FROM clienti WHERE provincia IS NOT NULL AND provincia!=''")->fetchAll(PDO::FETCH_COLUMN);
    $um_all = $pdo->query("SELECT DISTINCT um FROM articoli WHERE um IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);

    // Cliente - pattern esplicito
    $filtri['cliente_cercato'] = null;
    if(preg_match('/cliente\s+([a-z0-9\s\.\-\'&]+)/i', $domanda_orig, $m)){
        $nome = trim($m[1]); $nome = preg_replace('/\s+(con|per|di|fatti|tecnico|servizio|tipo|aperti|chiusi|dal|al|costo|ore|marca|modello|garanzia|revisione|città|citta|provincia|cap|email|telefono|piva|iva|indirizzo|senza|con).*$/i','',$nome);
        if(mb_strlen($nome)>=2){
            $stmt=$pdo->prepare("SELECT id, ragione_sociale FROM clienti WHERE ragione_sociale LIKE :n LIMIT 1");
            $stmt->execute([':n'=>"%$nome%"]);
            $c=$stmt->fetch(); 
            if($c){ 
                $filtri['cliente_id']=$c['id']; 
                $filtri['cliente_nome']=$c['ragione_sociale']; 
            } else {
                $filtri['cliente_cercato'] = $nome; // cliente cercato ma non trovato
            }
        }
    }
    if(!$filtri['cliente_id']){
        foreach($clienti_all as $c){
            $nome = mb_strtolower($c['ragione_sociale'],'UTF-8');
            if(mb_strlen($nome)>=4 && strpos($d,$nome)!==false){ $filtri['cliente_id']=$c['id']; $filtri['cliente_nome']=$c['ragione_sociale']; break; }
            $parole = preg_split('/\s+/', $nome);
            foreach($parole as $p){ if(mb_strlen($p)>=4 && strpos($d,$p)!==false){ $filtri['cliente_id']=$c['id']; $filtri['cliente_nome']=$c['ragione_sociale']; break 2; } }
        }
    }
    // Codici cliente
    if(preg_match('/codice cliente\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $filtri['cliente_codice']=trim($m[1]); }
    if(preg_match('/partita\s*iva\s*([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['cliente_piva']=trim($m[1]); }
    if(preg_match('/piva\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['cliente_piva']=trim($m[1]); }
    if(preg_match('/codice fiscale\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['cliente_cf']=trim($m[1]); }
    if(preg_match('/email\s+([a-z0-9@\.\-_]+)/i', $domanda_orig, $m)){ $filtri['cliente_email']=trim($m[1]); }
    if(preg_match('/telefono\s+([0-9\s\+\-]+)/i', $domanda_orig, $m)){ $filtri['cliente_tel']=trim($m[1]); }
    if(preg_match('/indirizzo\s+([a-z0-9\s\.]+)/i', $domanda_orig, $m)){ $filtri['cliente_indirizzo']=trim($m[1]); }

    // Tecnico
    if(preg_match('/tecnico\s+([a-z0-9\s\.\-]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $nome=preg_replace('/\s+(su|per|di|cliente|con|ha|fatti|servizio|tipo|aperti|chiusi).*$/i','',$nome);
        $stmt=$pdo->prepare("SELECT id, nome FROM tecnici WHERE nome LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $t=$stmt->fetch(); if($t){ $filtri['tecnico_id']=$t['id']; $filtri['tecnico_nome']=$t['nome']; }
    }
    if(!$filtri['tecnico_id']){
        foreach($tecnici_all as $t){ if(strpos($d, mb_strtolower($t['nome'],'UTF-8'))!==false){ $filtri['tecnico_id']=$t['id']; $filtri['tecnico_nome']=$t['nome']; break; } }
    }

    // Servizio
    if(preg_match('/servizio\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $stmt=$pdo->prepare("SELECT id, nome_servizio FROM servizi WHERE nome_servizio LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $s=$stmt->fetch(); if($s){ $filtri['servizio_id']=$s['id']; $filtri['servizio_nome']=$s['nome_servizio']; }
    }
    if(!$filtri['servizio_id']){
        foreach($servizi_all as $s){ if(strpos($d, mb_strtolower($s['nome_servizio'],'UTF-8'))!==false){ $filtri['servizio_id']=$s['id']; $filtri['servizio_nome']=$s['nome_servizio']; break; } }
    }

    // Tipo
    if(preg_match('/tipo\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $stmt=$pdo->prepare("SELECT id, tipo FROM tipi_intervento WHERE tipo LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $tp=$stmt->fetch(); if($tp){ $filtri['tipo_id']=$tp['id']; $filtri['tipo_nome']=$tp['tipo']; }
    }
    if(!$filtri['tipo_id']){
        foreach($tipi_all as $tp){ if(strpos($d, mb_strtolower($tp['tipo'],'UTF-8'))!==false){ $filtri['tipo_id']=$tp['id']; $filtri['tipo_nome']=$tp['tipo']; break; } }
    }

    // Città / Provincia / CAP
    if(preg_match('/citt[àa]\s+([a-z\s]+)/i', $domanda_orig, $m)){ $filtri['citta']=trim($m[1]); }
    else { foreach($citta_all as $citta){ if($citta && strpos($d, mb_strtolower($citta,'UTF-8'))!==false){ $filtri['citta']=$citta; break; } } }
    if(preg_match('/provincia\s+([a-z]{2})/i', $domanda_orig, $m)){ $filtri['provincia']=strtoupper(trim($m[1])); }
    else { foreach($prov_all as $prov){ if($prov && strpos($d, mb_strtolower($prov,'UTF-8'))!==false){ $filtri['provincia']=$prov; break; } } }
    if(preg_match('/cap\s+([0-9]{4,5})/i', $domanda_orig, $m)){ $filtri['cap']=trim($m[1]); }

    // Asset
    if(preg_match('/marca\s+([a-z0-9\s\-]+)/i', $domanda_orig, $m)){ $filtri['marca']=trim($m[1]); }
    else { foreach($marche_all as $marca){ if($marca && strpos($d, mb_strtolower($marca,'UTF-8'))!==false){ $filtri['marca']=$marca; break; } } }
    if(preg_match('/modello\s+([a-z0-9\s\-]+)/i', $domanda_orig, $m)){ $filtri['modello']=trim($m[1]); }
    else { foreach($modelli_all as $mod){ if($mod && strpos($d, mb_strtolower($mod,'UTF-8'))!==false){ $filtri['modello']=$mod; break; } } }
    if(preg_match('/matricola\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $filtri['asset_matricola']=trim($m[1]); }
    if(preg_match('/codice\s+asset\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $filtri['asset_codice']=trim($m[1]); }
    if(preg_match('/descrizione\s+asset\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){ $filtri['asset_descrizione']=trim($m[1]); }
    if(strpos($d,'garanzia scaduta')!==false){ $filtri['garanzia_stato']='scaduta'; $filtri['garanzia_a']=date('Y-m-d'); }
    elseif(strpos($d,'garanzia in scadenza')!==false){ $filtri['garanzia_stato']='in_scadenza'; $filtri['garanzia_da']=date('Y-m-d'); $filtri['garanzia_a']=date('Y-m-d',strtotime('+30 days')); }
    elseif(preg_match('/garanzia\s+entro\s+(\d+)\s+giorni/i', $domanda_orig, $m)){ $filtri['garanzia_stato']='entro_'.$m[1]; $filtri['garanzia_da']=date('Y-m-d'); $filtri['garanzia_a']=date('Y-m-d',strtotime('+'.$m[1].' days')); }
    elseif(preg_match('/garanzia\s+dal\s+(\d{1,2}\/\d{1,2}\/\d{4})\s+al\s+(\d{1,2}\/\d{1,2}\/\d{4})/i', $domanda_orig, $m)){ $da=DateTime::createFromFormat('d/m/Y',$m[1]); $a=DateTime::createFromFormat('d/m/Y',$m[2]); if($da&&$a){ $filtri['garanzia_da']=$da->format('Y-m-d'); $filtri['garanzia_a']=$a->format('Y-m-d'); $filtri['garanzia_stato']='range'; } }
    if(strpos($d,'revisione scaduta')!==false){ $filtri['revisione_stato']='scaduta'; }
    elseif(strpos($d,'revisione in scadenza')!==false){ $filtri['revisione_stato']='in_scadenza'; }
    if(strpos($d,'con appuntamento')!==false){ $filtri['appuntamento']=1; }
    elseif(strpos($d,'senza appuntamento')!==false){ $filtri['appuntamento']=0; }
    if(strpos($d,'con link')!==false){ $filtri['con_link']=1; }
    elseif(strpos($d,'senza link')!==false){ $filtri['con_link']=0; }

    // Interventi stato
    if(strpos($d,'apert')!==false && strpos($d,'chius')===false){ $filtri['risolto']=0; }
    elseif(strpos($d,'chius')!==false && strpos($d,'apert')===false){ $filtri['risolto']=1; }
    if(strpos($d,'da fatturare')!==false){ $filtri['da_fatturare']=1; }
    if(strpos($d,'senza cliente')!==false){ $filtri['senza_cliente']=true; }
    if(strpos($d,'senza tecnico')!==false){ $filtri['senza_tecnico']=true; }

    // Costo e ore
    if(preg_match('/costo\s*(>|>=|<|<=|=)\s*(\d+(\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['costo_min']=$val+0.01; } elseif($op=='>='){ $filtri['costo_min']=$val; } elseif($op=='<'){ $filtri['costo_max']=$val-0.01; } elseif($op=='<='){ $filtri['costo_max']=$val; } elseif($op=='='){ $filtri['costo_min']=$val; $filtri['costo_max']=$val; } }
    if(preg_match('/costo\s+tra\s+(\d+)\s+e\s+(\d+)/i', $domanda_orig, $m)){ $filtri['costo_min']=(float)$m[1]; $filtri['costo_max']=(float)$m[2]; }
    if(preg_match('/costo\s+maggiore\s+di\s+(\d+)/i', $domanda_orig, $m)){ $filtri['costo_min']=(float)$m[1]+0.01; }
    if(preg_match('/ore(?:_da_fatturare)?\s*(>|>=|<|<=|=)\s*(\d+(\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['ore_min']=$val+0.01; } elseif($op=='>='){ $filtri['ore_min']=$val; } elseif($op=='<'){ $filtri['ore_max']=$val-0.01; } elseif($op=='<='){ $filtri['ore_max']=$val; } elseif($op=='='){ $filtri['ore_min']=$val; $filtri['ore_max']=$val; } }
    if(preg_match('/ore\s+tra\s+(\d+)\s+e\s+(\d+)/i', $domanda_orig, $m)){ $filtri['ore_min']=(float)$m[1]; $filtri['ore_max']=(float)$m[2]; }

    // Accettatore e allegato
    if(preg_match('/accettatore\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){ $filtri['accettatore']=trim($m[1]); }
    if(preg_match('/accettati?\s+da\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){ $filtri['accettatore']=trim($m[1]); }
    if(strpos($d,'con allegato')!==false || strpos($d,'ha allegato')!==false){ $filtri['allegato']=1; }
    elseif(strpos($d,'senza allegato')!==false){ $filtri['allegato']=0; $filtri['senza_allegato']=true; }

    // Note
    if(preg_match('/note\s+(?:contiene|con)\s+[\'"]?([a-z0-9\s]+)[\'"]?/i', $domanda_orig, $m)){ $filtri['note_contains']=trim($m[1]); }
    elseif(preg_match('/contiene\s+parola\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['note_contains']=trim($m[1]); }
    elseif(preg_match('/cerca\s+([a-z0-9]+)\s+nelle note/i', $domanda_orig, $m)){ $filtri['note_contains']=trim($m[1]); }
    elseif(preg_match('/descrizione\s+contiene\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){ $filtri['asset_descrizione']=trim($m[1]); }

    // Articoli
    if(preg_match('/articolo\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $filtri['articolo_codice']=trim($m[1]); }
    if(preg_match('/codice\s+articolo\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $filtri['articolo_codice']=trim($m[1]); }
    if(preg_match('/iva\s*(>|>=|<|<=|=)\s*(\d+)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(int)$m[2]; if($op=='>'){ $filtri['articolo_iva_min']=$val+1; } elseif($op=='='){ $filtri['articolo_iva']=$val; } elseif($op=='<'){ $filtri['articolo_iva_max']=$val-1; } }
    elseif(preg_match('/iva\s+(\d+)/i', $domanda_orig, $m)){ $filtri['articolo_iva']=(int)$m[1]; }
    if(preg_match('/um\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['articolo_um']=strtoupper(trim($m[1])); }
    if(preg_match('/listino\s*(>|>=|<|<=|=)\s*(\d+)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['articolo_listino_min']=$val+0.01; } elseif($op=='<'){ $filtri['articolo_listino_max']=$val-0.01; } elseif($op=='='){ $filtri['articolo_listino_min']=$val; $filtri['articolo_listino_max']=$val; } }
    if(preg_match('/costo\s+articolo\s*(>|<)\s*(\d+)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['articolo_costo_min']=$val+0.01; } else { $filtri['articolo_costo_max']=$val-0.01; } }

    // --- MATERIALE / ARCHIVIO DOCUMENTI (materiale.php) - Ricerca incrociata ---
    // Non tocca i filtri esistenti: aggiunge solo chiavi materiale_* e riusa cliente / periodo / articolo già parsati.
    // Intent: parole che indicano l'archivio materiale/documenti. Se presenti, la domanda va al ramo MATERIALE.
    $isMateriale = (strpos($d,'materiale')!==false || strpos($d,'documento')!==false || strpos($d,'documenti')!==false || strpos($d,'buono')!==false || strpos($d,'consegna')!==false || strpos($d,'distinta')!==false);
    $filtri['materiale_attivo'] = $isMateriale;
    if($isMateriale){
        // Articolo materiale: pattern esplicito, altrimenti riusa articolo_codice già parsato (es. "materiale articolo GAS")
        if(preg_match('/materiale\s+articolo\s+([a-z0-9\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_articolo']=trim($m[1]); }
        elseif(preg_match('/documento\s+articolo\s+([a-z0-9\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_articolo']=trim($m[1]); }
        elseif(preg_match('/articolo\s+materiale\s+([a-z0-9\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_articolo']=trim($m[1]); }
        elseif($filtri['articolo_codice']){ $filtri['materiale_articolo']=$filtri['articolo_codice']; }
        // Descrizione materiale: "materiale descrizione X" / "descrizione materiale X" / "materiale con descrizione X"
        if(preg_match('/materiale\s+descrizione\s+([a-z0-9\s\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_descrizione']=trim($m[1]); }
        elseif(preg_match('/descrizione\s+materiale\s+([a-z0-9\s\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_descrizione']=trim($m[1]); }
        elseif(preg_match('/materiale[^\.]*?descrizione\s+contiene\s+([a-z0-9\s\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_descrizione']=trim($m[1]); }
        elseif(preg_match('/materiale[^\.]*?contiene\s+([a-z0-9\s\-\_]+)/i', $domanda_orig, $m)){ $filtri['materiale_testo']=trim($m[1]); }
        // Unita materiale: "materiale um PZ" / "unita materiale KG" / "materiale PZ"
        if(preg_match('/materiale\s+um\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['materiale_um']=strtoupper(trim($m[1])); }
        elseif(preg_match('/unita(?:\'|à)?\s+materiale\s+([a-z0-9]+)/i', $domanda_orig, $m)){ $filtri['materiale_um']=strtoupper(trim($m[1])); }
        elseif($filtri['articolo_um']){ $filtri['materiale_um']=$filtri['articolo_um']; }
        // IVA materiale: "materiale iva 22" / "iva materiale 22" / riusa articolo_iva se intent materiale
        if(preg_match('/materiale[^\.]*?iva\s*(>|>=|<|<=|=)?\s*(\d+)/i', $domanda_orig, $m)){ $op=$m[1]??''; $val=(int)$m[2]; if($op=='>'){ $filtri['materiale_iva_min']=$val+1; } elseif($op=='<'){ $filtri['materiale_iva_max']=$val-1; } elseif($op=='>='){ $filtri['materiale_iva_min']=$val; } elseif($op=='<='){ $filtri['materiale_iva_max']=$val; } else { $filtri['materiale_iva']=$val; } }
        elseif(preg_match('/iva\s+materiale\s+(\d+)/i', $domanda_orig, $m)){ $filtri['materiale_iva']=(int)$m[1]; }
        elseif($filtri['articolo_iva']!==null){ $filtri['materiale_iva']=$filtri['articolo_iva']; }
        elseif($filtri['articolo_iva_min']!==null){ $filtri['materiale_iva_min']=$filtri['articolo_iva_min']; }
        elseif($filtri['articolo_iva_max']!==null){ $filtri['materiale_iva_max']=$filtri['articolo_iva_max']; }
        // Prezzo materiale: "prezzo materiale >10" / "materiale prezzo tra 10 e 50" / "materiale costo >10"
        if(preg_match('/materiale[^\.]*?prezzo\s+tra\s+(\d+(?:\.\d+)?)\s+e\s+(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $filtri['materiale_prezzo_min']=(float)$m[1]; $filtri['materiale_prezzo_max']=(float)$m[2]; }
        elseif(preg_match('/materiale[^\.]*?prezzo\s*(>|>=|<|<=|=)\s*(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['materiale_prezzo_min']=$val+0.01; } elseif($op=='>='){ $filtri['materiale_prezzo_min']=$val; } elseif($op=='<'){ $filtri['materiale_prezzo_max']=$val-0.01; } elseif($op=='<='){ $filtri['materiale_prezzo_max']=$val; } else { $filtri['materiale_prezzo_min']=$val; $filtri['materiale_prezzo_max']=$val; } }
        elseif(preg_match('/prezzo\s+materiale\s*(>|>=|<|<=|=)\s*(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['materiale_prezzo_min']=$val+0.01; } elseif($op=='>='){ $filtri['materiale_prezzo_min']=$val; } elseif($op=='<'){ $filtri['materiale_prezzo_max']=$val-0.01; } elseif($op=='<='){ $filtri['materiale_prezzo_max']=$val; } else { $filtri['materiale_prezzo_min']=$val; $filtri['materiale_prezzo_max']=$val; } }
        // Quantita materiale: "qta materiale >2" / "quantita materiale tra 1 e 5"
        if(preg_match('/materiale[^\.]*?(?:qta|quantita|quantità)\s+tra\s+(\d+(?:\.\d+)?)\s+e\s+(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $filtri['materiale_qta_min']=(float)$m[1]; $filtri['materiale_qta_max']=(float)$m[2]; }
        elseif(preg_match('/materiale[^\.]*?(?:qta|quantita|quantità)\s*(>|>=|<|<=|=)\s*(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['materiale_qta_min']=$val+0.01; } elseif($op=='>='){ $filtri['materiale_qta_min']=$val; } elseif($op=='<'){ $filtri['materiale_qta_max']=$val-0.01; } elseif($op=='<='){ $filtri['materiale_qta_max']=$val; } else { $filtri['materiale_qta_min']=$val; $filtri['materiale_qta_max']=$val; } }
        // Totale materiale: "totale materiale >100" (su totale_noiva)
        if(preg_match('/materiale[^\.]*?totale\s*(>|>=|<|<=|=)\s*(\d+(?:\.\d+)?)/i', $domanda_orig, $m)){ $op=$m[1]; $val=(float)$m[2]; if($op=='>'){ $filtri['materiale_totale_min']=$val+0.01; } elseif($op=='>='){ $filtri['materiale_totale_min']=$val; } elseif($op=='<'){ $filtri['materiale_totale_max']=$val-0.01; } elseif($op=='<='){ $filtri['materiale_totale_max']=$val; } else { $filtri['materiale_totale_min']=$val; $filtri['materiale_totale_max']=$val; } }
        // Ricerca libera in materiale: "cerca X in materiale" / "materiale cerca X"
        if(preg_match('/cerca\s+([a-z0-9\s\-\_]{3,})\s+in\s+materiale/i', $domanda_orig, $m)){ $filtri['materiale_testo']=trim($m[1]); }
        elseif(preg_match('/materiale\s+cerca\s+([a-z0-9\s\-\_]{3,})/i', $domanda_orig, $m)){ $filtri['materiale_testo']=trim($m[1]); }
        // Pulizia descrizione: togli parole di filtro che possono essere finite dentro la descrizione
        if($filtri['materiale_descrizione']){ $filtri['materiale_descrizione']=preg_replace('/\s+(con|per|di|dal|al|iva|um|prezzo|qta|quantita|cliente|articolo).*$/i','',$filtri['materiale_descrizione']); $filtri['materiale_descrizione']=trim($filtri['materiale_descrizione']); if(mb_strlen($filtri['materiale_descrizione'])<2) $filtri['materiale_descrizione']=null; }
        if($filtri['materiale_testo']){ $filtri['materiale_testo']=preg_replace('/\s+(con|per|di|dal|al|iva|um|prezzo|qta|quantita|cliente|articolo).*$/i','',$filtri['materiale_testo']); $filtri['materiale_testo']=trim($filtri['materiale_testo']); if(mb_strlen($filtri['materiale_testo'])<2) $filtri['materiale_testo']=null; }
    }

    // Periodo
    if($periodo['da']){ $filtri['data_da']=$periodo['da']; $filtri['data_a']=$periodo['a']; $filtri['periodo_label']=$periodo['label']; }

    // Data chiusura
    if(preg_match('/chiusura\s+dal\s+(\d{1,2}\/\d{1,2}\/\d{4})\s+al\s+(\d{1,2}\/\d{1,2}\/\d{4})/i', $domanda_orig, $m)){ $da=DateTime::createFromFormat('d/m/Y',$m[1]); $a=DateTime::createFromFormat('d/m/Y',$m[2]); if($da&&$a){ $filtri['data_chiusura_da']=$da->format('Y-m-d'); $filtri['data_chiusura_a']=$a->format('Y-m-d'); } }

    // Periodo materiale: riusa data_da/data_a (oggi, ieri, questo mese, dal .. al ..) per created_at di materiale
    if($filtri['materiale_attivo'] && $filtri['data_da']){ $filtri['materiale_data_da']=$filtri['data_da']; $filtri['materiale_data_a']=$filtri['data_a']; }
    // Data esplicita materiale: "materiale dal 01/11/2025 al 30/11/2025" (se diversa dal periodo generico)
    if(preg_match('/materiale[^\.]*?dal\s+(\d{1,2}\/\d{1,2}\/\d{4})\s+al\s+(\d{1,2}\/\d{1,2}\/\d{4})/i', $domanda_orig, $m)){ $da=DateTime::createFromFormat('d/m/Y',$m[1]); $a=DateTime::createFromFormat('d/m/Y',$m[2]); if($da&&$a){ $filtri['materiale_data_da']=$da->format('Y-m-d'); $filtri['materiale_data_a']=$a->format('Y-m-d'); } }

    // Limite
    if(preg_match('/ultimi\s+(\d+)/i', $domanda_orig, $m)){ $filtri['limit']=min((int)$m[1],100); }
    if(preg_match('/primi\s+(\d+)/i', $domanda_orig, $m)){ $filtri['limit']=min((int)$m[1],100); }
    if(preg_match('/top\s+(\d+)/i', $domanda_orig, $m)){ $filtri['limit']=min((int)$m[1],50); }

    // Order by
    if(strpos($d,'più costosi')!==false || strpos($d,'piu costosi')!==false){ $filtri['order_by']='costo'; $filtri['order_dir']='DESC'; }
    elseif(strpos($d,'meno costosi')!==false){ $filtri['order_by']='costo'; $filtri['order_dir']='ASC'; }
    elseif(strpos($d,'più recenti')!==false || strpos($d,'piu recenti')!==false){ $filtri['order_by']='data_intervento'; $filtri['order_dir']='DESC'; }
    elseif(strpos($d,'più vecchi')!==false || strpos($d,'piu vecchi')!==false){ $filtri['order_by']='data_intervento'; $filtri['order_dir']='ASC'; }
    elseif(strpos($d,'più ore')!==false){ $filtri['order_by']='ore_da_fatturare'; $filtri['order_dir']='DESC'; }

    // Fulltext generico
    if(preg_match('/cerca\s+["\'"]?([a-z0-9\s]{3,})["\'"]?\s+in tutto/i', $domanda_orig, $m)){ $filtri['fulltext']=trim($m[1]); }
    elseif(preg_match('/cerca\s+([a-z0-9]{3,})\s+ovunque/i', $domanda_orig, $m)){ $filtri['fulltext']=trim($m[1]); }
    elseif(preg_match('/cerca\s+([a-z0-9]{3,})/i', $domanda_orig, $m) && strpos($d,'articolo')===false && strpos($d,'cliente')===false && strpos($d,'asset')===false){ $filtri['fulltext']=trim($m[1]); }

    return $filtri;
}

function rispondi($domanda, $pdo){
    $domanda_orig = trim($domanda); $d = mb_strtolower($domanda_orig,'UTF-8');
    if(strpos($d,'help')!==false || $d==='?' || strpos($d,'aiuto')!==false){ return ['tipo'=>'help','risposta'=>'Help','dati'=>[]]; }
    $filtri = parseFiltriEstesi($domanda_orig, $pdo);

    $filtriDesc=[];
    if($filtri['cliente_nome']) $filtriDesc[]="Cliente: **{$filtri['cliente_nome']}**";
    if($filtri['citta']) $filtriDesc[]="Città: **{$filtri['citta']}**";
    if($filtri['provincia']) $filtriDesc[]="Prov: **{$filtri['provincia']}**";
    if($filtri['tecnico_nome']) $filtriDesc[]="Tecnico: **{$filtri['tecnico_nome']}**";
    if($filtri['servizio_nome']) $filtriDesc[]="Servizio: **{$filtri['servizio_nome']}**";
    if($filtri['tipo_nome']) $filtriDesc[]="Tipo: **{$filtri['tipo_nome']}**";
    if($filtri['marca']) $filtriDesc[]="Marca: **{$filtri['marca']}**";
    if($filtri['modello']) $filtriDesc[]="Modello: **{$filtri['modello']}**";
    if($filtri['risolto']===0) $filtriDesc[]="**Aperti**"; if($filtri['risolto']===1) $filtriDesc[]="**Chiusi**";
    if($filtri['da_fatturare']) $filtriDesc[]="**Da fatturare**";
    if($filtri['note_contains']) $filtriDesc[]="Note: **{$filtri['note_contains']}**";
    if($filtri['garanzia_stato']) $filtriDesc[]="Garanzia: **{$filtri['garanzia_stato']}**";
    if($filtri['periodo_label']) $filtriDesc[]="Periodo: **{$filtri['periodo_label']}**";
    if($filtri['costo_min']!==null) $filtriDesc[]="Costo >= €{$filtri['costo_min']}";
    if($filtri['costo_max']!==null) $filtriDesc[]="Costo <= €{$filtri['costo_max']}";
    if($filtri['materiale_attivo'] && $filtri['materiale_articolo']) $filtriDesc[]="Materiale articolo: **{$filtri['materiale_articolo']}**";
    if($filtri['materiale_attivo'] && $filtri['materiale_descrizione']) $filtriDesc[]="Materiale descrizione: **{$filtri['materiale_descrizione']}**";
    if($filtri['materiale_attivo'] && $filtri['materiale_um']) $filtriDesc[]="Materiale UM: **{$filtri['materiale_um']}**";
    if($filtri['materiale_attivo'] && $filtri['materiale_iva']!==null) $filtriDesc[]="Materiale IVA: **{$filtri['materiale_iva']}%**";
    if($filtri['materiale_attivo'] && $filtri['materiale_testo']) $filtriDesc[]="Materiale ricerca: **{$filtri['materiale_testo']}**";
    if($filtri['materiale_attivo'] && $filtri['materiale_data_da']) $filtriDesc[]="Materiale dal: **{$filtri['materiale_data_da']}**";
    if($filtri['materiale_attivo'] && $filtri['materiale_data_a']) $filtriDesc[]="Materiale al: **{$filtri['materiale_data_a']}**";
    if($filtri['ore_min']!==null) $filtriDesc[]="Ore >= {$filtri['ore_min']}";
    if($filtri['fulltext']) $filtriDesc[]="Ricerca: **{$filtri['fulltext']}**";
    $filtriTxt = !empty($filtriDesc) ? "

Filtri: ".implode(", ", $filtriDesc) : "";

    // Saluti
    if(preg_match('/\b(ciao|salve|buongiorno)\b/', $d) && mb_strlen($d)<25){
        return ['tipo'=>'testo','risposta'=>"Ciao! 👋 **ULTIMATE ESTESA** - ora interrogo **tutto il database** con **tutti i campi**.

Nuovi filtri: codice cliente, P.IVA, CF, email, telefono, indirizzo, CAP, marca, modello, matricola, garanzia range, revisione range, installazione, appuntamento, link, ore, costo, accettatore, allegato, note, articolo codice, descrizione, IVA, UM, listino, margine, data chiusura, created_at, ordinamento, limite, ricerca globale + MATERIALE / archivio documenti: cliente + articolo + descrizione + UM + IVA + prezzo + qta + totale + data + testo libero (incrociati).

Scrivi **help** o guarda gli esempi sotto!".$filtriTxt,'dati'=>[]];
    }

    // Statistiche estese
    if(strpos($d,'statistiche')!==false || $d==='stats'){
        $cC=$pdo->query("SELECT COUNT(*) FROM clienti")->fetchColumn();
        $cI=$pdo->query("SELECT COUNT(*) FROM interventi")->fetchColumn();
        $cAperti=$pdo->query("SELECT COUNT(*) FROM interventi WHERE risolto=0")->fetchColumn();
        $cChiusi=$pdo->query("SELECT COUNT(*) FROM interventi WHERE risolto=1")->fetchColumn();
        $cFatt=$pdo->query("SELECT COUNT(*) FROM interventi WHERE da_fatturare=1")->fetchColumn();
        $cAsset=$pdo->query("SELECT COUNT(*) FROM asset")->fetchColumn();
        $cArt=$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn();
        $cMat=0; $sommaMatNo=0; $sommaMatCon=0; try{ $cMat=(int)$pdo->query("SELECT COUNT(*) FROM materiale")->fetchColumn(); $sommaMatNo=(float)($pdo->query("SELECT COALESCE(SUM(totale_noiva),0) FROM materiale")->fetchColumn() ?: 0); $sommaMatCon=(float)($pdo->query("SELECT COALESCE(SUM(totale_coniva),0) FROM materiale")->fetchColumn() ?: 0); }catch(Throwable $e){}
        $cTec=$pdo->query("SELECT COUNT(*) FROM tecnici")->fetchColumn();
        $cServ=$pdo->query("SELECT COUNT(*) FROM servizi")->fetchColumn();
        $sommaCosto=$pdo->query("SELECT SUM(costo) FROM interventi")->fetchColumn();
        $sommaOre=$pdo->query("SELECT SUM(ore_da_fatturare) FROM interventi")->fetchColumn();
        $txt="**Statistiche ESTESE**:

• Clienti: $cC
• Interventi: $cI (Aperti: $cAperti, Chiusi: $cChiusi, Da fatturare: $cFatt)
• Asset: $cAsset
• Articoli: $cArt
• Materiale (archivio documenti): $cMat righe - Totale no IVA: €".round($sommaMatNo,2)." - Totale con IVA: €".round($sommaMatCon,2)."
• Tecnici: $cTec - Servizi: $cServ
• Fatturato totale: €".round($sommaCosto??0,2)." - Ore totali: ".round($sommaOre??0,1)."h

".$filtriTxt;
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    if(strpos($d,'struttura')!==false && strpos($d,'database')!==false){
        $txt="**Struttura DB**:
• clienti(id, ragione_sociale, partita_iva, codice_fiscale, codice, indirizzo, telefono, email, citta, cap, provincia)
• asset(id, cliente_id, codice, descrizione, matricola, data_installazione, data_revisione, marca, modello, appuntamento, note, link, garanzia)
• tecnici(id, nome)
• servizi(id, nome_servizio)
• tipi_intervento(id, tipo)
• interventi(id, cliente_id, tecnico_id, servizio_id, tipo_id, accettatore, allegato_path, data_intervento, data_chiusura, risolto, da_fatturare, ore_da_fatturare, costo, note, created_at, updated_at)
• articoli(id, codice, descrizione, costo, listino, um, iva)
• materiale(id, cliente [ragione_sociale], articolo [codice], descrizione, unita_misura, iva, prezzo, qta, totale_noiva [generato], totale_coniva [generato], created_at) - Archivio documenti / righe materiale
".$filtriTxt;
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // Ricerca globale
    if($filtri['fulltext']){
        $kw="%{$filtri['fulltext']}%";
        $res=[];
        $q=$pdo->prepare("SELECT COUNT(*) FROM clienti WHERE ragione_sociale LIKE :kw OR citta LIKE :kw OR email LIKE :kw OR codice LIKE :kw"); $q->execute([':kw'=>$kw]); $res['clienti']=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COUNT(*) FROM asset WHERE codice LIKE :kw OR descrizione LIKE :kw OR marca LIKE :kw OR modello LIKE :kw OR matricola LIKE :kw"); $q->execute([':kw'=>$kw]); $res['asset']=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COUNT(*) FROM interventi WHERE note LIKE :kw OR accettatore LIKE :kw"); $q->execute([':kw'=>$kw]); $res['interventi']=(int)$q->fetchColumn();
        $q=$pdo->prepare("SELECT COUNT(*) FROM articoli WHERE codice LIKE :kw OR descrizione LIKE :kw"); $q->execute([':kw'=>$kw]); $res['articoli']=(int)$q->fetchColumn();
        $res['materiale']=0; try{ $q=$pdo->prepare("SELECT COUNT(*) FROM materiale WHERE cliente LIKE :kw OR articolo LIKE :kw OR descrizione LIKE :kw"); $q->execute([':kw'=>$kw]); $res['materiale']=(int)$q->fetchColumn(); }catch(Throwable $e){}
        $txt="**Ricerca globale per \"{$filtri['fulltext']}\"**".$filtriTxt."

• Clienti: {$res['clienti']}
• Asset: {$res['asset']}
• Interventi: {$res['interventi']}
• Articoli: {$res['articoli']}
• Materiale: {$res['materiale']}

Prova filtri più specifici: \"cliente Rossi\" o \"asset marca HP\" o \"note contiene {$filtri['fulltext']}\"";
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // CLIENTI esteso
    if((strpos($d,'client')!==false && (strpos($d,'quanti')!==false || strpos($d,'elenca')!==false || strpos($d,'lista')!==false || $filtri['citta'] || $filtri['provincia'] || $filtri['cliente_codice'] || $filtri['cliente_piva'])) || (strpos($d,'clienti')!==false && empty($filtri['marca']) && empty($filtri['servizio_id']))){
        $where=[]; $params=[];
        if($filtri['cliente_id']){ $where[]="c.id=:id"; $params[':id']=$filtri['cliente_id']; }
        if($filtri['cliente_codice']){ $where[]="c.codice LIKE :ccod"; $params[':ccod']="%{$filtri['cliente_codice']}%"; }
        if($filtri['cliente_piva']){ $where[]="c.partita_iva LIKE :piva"; $params[':piva']="%{$filtri['cliente_piva']}%"; }
        if($filtri['cliente_cf']){ $where[]="c.codice_fiscale LIKE :cf"; $params[':cf']="%{$filtri['cliente_cf']}%"; }
        if($filtri['cliente_email']){ $where[]="c.email LIKE :email"; $params[':email']="%{$filtri['cliente_email']}%"; }
        if($filtri['cliente_tel']){ $where[]="c.telefono LIKE :tel"; $params[':tel']="%{$filtri['cliente_tel']}%"; }
        if($filtri['cliente_indirizzo']){ $where[]="c.indirizzo LIKE :ind"; $params[':ind']="%{$filtri['cliente_indirizzo']}%"; }
        if($filtri['citta']){ $where[]="c.citta LIKE :citta"; $params[':citta']="%{$filtri['citta']}%"; }
        if($filtri['provincia']){ $where[]="c.provincia LIKE :prov"; $params[':prov']="%{$filtri['provincia']}%"; }
        if($filtri['cap']){ $where[]="c.cap LIKE :cap"; $params[':cap']="%{$filtri['cap']}%"; }
        // Filtri incrociati: clienti con asset, con interventi
        $having="";
        if(strpos($d,'con più asset')!==false || strpos($d,'più asset')!==false){ $having=" HAVING COUNT(a.id) > 0"; }
        // FIX: se cliente cercato ma non trovato, ritorna messaggio chiaro invece di query vuota
        if($filtri['cliente_cercato'] && !$filtri['cliente_id'] && empty($where)){
            return ['tipo'=>'testo','risposta'=>"⚠️ **Cliente '{$filtri['cliente_cercato']}' non trovato** nel database.

Verifica il nome o prova a cercare con parte del nome, es: 'cliente Rossi' o 'cerca {$filtri['cliente_cercato']} in tutto'.

Clienti disponibili: usa 'lista clienti' o 'quanti clienti'.",'dati'=>[]];
        }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        $order = $filtri['order_by'] ? "ORDER BY ".$filtri['order_by']." ".$filtri['order_dir'] : "ORDER BY c.ragione_sociale";
        $sql="SELECT c.id, c.ragione_sociale, c.citta, c.provincia, c.telefono, c.email, c.partita_iva, c.codice, c.cap, COUNT(DISTINCT i.id) as tot_interventi, COUNT(DISTINCT a.id) as tot_asset FROM clienti c LEFT JOIN interventi i ON i.cliente_id=c.id LEFT JOIN asset a ON a.cliente_id=c.id $whereSql GROUP BY c.id $having $order LIMIT {$filtri['limit']}";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $rows=formatRowsTabella($stmt->fetchAll());
        $sqlCount="SELECT COUNT(DISTINCT c.id) FROM clienti c LEFT JOIN asset a ON a.cliente_id=c.id $whereSql"; $stmt=$pdo->prepare($sqlCount); $stmt->execute($params); $tot=(int)$stmt->fetchColumn();
        $txt="**Clienti trovati: $tot**".$filtriTxt."

";
        if($tot==0) $txt.="Nessun cliente.";
        else foreach($rows as $r) $txt.="• **{$r['ragione_sociale']}** (ID {$r['id']}) - {$r['citta']} ({$r['provincia']}) - Tel: {$r['telefono']} - {$r['tot_interventi']} int, {$r['tot_asset']} asset
";
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // ASSET esteso
    if(strpos($d,'asset')!==false || $filtri['marca'] || $filtri['asset_matricola'] || $filtri['garanzia_stato'] || $filtri['revisione_stato'] || $filtri['appuntamento']!==null || $filtri['asset_codice'] || $filtri['asset_descrizione']){
        $where=[]; $params=[];
        if($filtri['cliente_id']){ $where[]="a.cliente_id=:cid"; $params[':cid']=$filtri['cliente_id']; }
        if($filtri['marca']){ $where[]="a.marca LIKE :marca"; $params[':marca']="%{$filtri['marca']}%"; }
        if($filtri['modello']){ $where[]="a.modello LIKE :modello"; $params[':modello']="%{$filtri['modello']}%"; }
        if($filtri['asset_matricola']){ $where[]="a.matricola LIKE :mat"; $params[':mat']="%{$filtri['asset_matricola']}%"; }
        if($filtri['asset_codice']){ $where[]="a.codice LIKE :cod"; $params[':cod']="%{$filtri['asset_codice']}%"; }
        if($filtri['asset_descrizione']){ $where[]="a.descrizione LIKE :adesc"; $params[':adesc']="%{$filtri['asset_descrizione']}%"; }
        if($filtri['asset_note']){ $where[]="a.note LIKE :anote"; $params[':anote']="%{$filtri['asset_note']}%"; }
        if($filtri['garanzia_stato']=='scaduta'){ $where[]="date(a.garanzia) < date('now')"; }
        elseif($filtri['garanzia_stato']=='in_scadenza'){ $where[]="date(a.garanzia) BETWEEN date('now') AND date('now','+30 days')"; }
        if($filtri['garanzia_da'] && $filtri['garanzia_a'] && $filtri['garanzia_stato']!='scaduta' && $filtri['garanzia_stato']!='in_scadenza'){ $where[]="date(a.garanzia) BETWEEN date(:gda) AND date(:ga)"; $params[':gda']=$filtri['garanzia_da']; $params[':ga']=$filtri['garanzia_a']; }
        if($filtri['revisione_stato']=='scaduta'){ $where[]="date(a.data_revisione) < date('now')"; }
        if($filtri['appuntamento']===1){ $where[]="a.appuntamento=1"; }
        if($filtri['appuntamento']===0){ $where[]="a.appuntamento=0"; }
        if($filtri['con_link']===1){ $where[]="a.link IS NOT NULL AND a.link!=''"; }
        if($filtri['con_link']===0){ $where[]="(a.link IS NULL OR a.link='')"; }
        if($filtri['citta']){ $where[]="c.citta LIKE :citta"; $params[':citta']="%{$filtri['citta']}%"; }
        if($filtri['provincia']){ $where[]="c.provincia LIKE :prov"; $params[':prov']="%{$filtri['provincia']}%"; }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        $order = $filtri['order_by'] ? "ORDER BY a.".$filtri['order_by']." ".$filtri['order_dir'] : "ORDER BY a.codice";
        $sql="SELECT a.id, a.codice, a.descrizione, a.matricola, a.marca, a.modello, a.data_installazione, a.data_revisione, a.garanzia, a.appuntamento, a.link, c.ragione_sociale as cliente, c.citta FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id $whereSql $order LIMIT {$filtri['limit']}";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $rows=formatRowsTabella($stmt->fetchAll());
        $sqlCount="SELECT COUNT(*) FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id $whereSql"; $stmt=$pdo->prepare($sqlCount); $stmt->execute($params); $tot=(int)$stmt->fetchColumn();
        $txt="**Asset trovati: $tot**".$filtriTxt."

";
        if($tot==0) $txt.="Nessun asset.";
        else foreach($rows as $r){ $app=$r['appuntamento']? "📅":""; $link=$r['link']? "🔗":""; $txt.="• **{$r['codice']}** - {$r['descrizione']} - {$r['marca']} {$r['modello']} - Matr: {$r['matricola']} - Gar: {$r['garanzia']} - {$r['cliente']} {$r['citta']} $app $link
"; }
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // MATERIALE / ARCHIVIO DOCUMENTI - Ricerca incrociata (materiale.php)
    // Solo aggiunta: non tocca i rami esistenti. Se la domanda parla di materiale/documento, gestisce qui.
    // Filtri incrociati con AND: cliente + articolo + descrizione + unita + iva + prezzo + qta + totale + data + testo libero.
    // Es. "materiale cliente Rossi articolo GAS descrizione filtro iva 22 dal 01/11/2025 al 30/11/2025" = solo righe che soddisfano TUTTI i filtri.
    if($filtri['materiale_attivo'] || $filtri['materiale_articolo'] || $filtri['materiale_descrizione'] || $filtri['materiale_um'] || $filtri['materiale_iva']!==null || $filtri['materiale_testo']){
        // Se cliente cercato ma non trovato, avvisa come per gli altri rami
        if($filtri['cliente_cercato'] && !$filtri['cliente_id']){
            return ['tipo'=>'testo','risposta'=>"⚠️ **Cliente '{$filtri['cliente_cercato']}' non trovato** nel database.\n\nVerifica il nome o prova con parte del nome.".$filtriTxt,'dati'=>[]];
        }
        // Verifica tabella materiale esista
        try{ $colMat = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='materiale'")->fetchColumn(); }catch(Throwable $e){ $colMat=false; }
        if(!$colMat){
            return ['tipo'=>'testo','risposta'=>"⚠️ Tabella **materiale** non trovata. Verifica con util-crea_tabella_materiale.php.".$filtriTxt,'dati'=>[]];
        }
        $where=[]; $params=[];
        // Cliente: in materiale.cliente è ragione_sociale (stringa), non id. Usiamo cliente_nome se c'è.
        if($filtri['cliente_nome']){ $where[]="m.cliente LIKE :mcliente"; $params[':mcliente']="%{$filtri['cliente_nome']}%"; }
        elseif($filtri['cliente_cercato']){ $where[]="m.cliente LIKE :mcliente"; $params[':mcliente']="%{$filtri['cliente_cercato']}%"; }
        if($filtri['materiale_articolo']){ $where[]="m.articolo LIKE :mart"; $params[':mart']="%{$filtri['materiale_articolo']}%"; }
        if($filtri['materiale_descrizione']){ $where[]="m.descrizione LIKE :mdesc"; $params[':mdesc']="%{$filtri['materiale_descrizione']}%"; }
        if($filtri['materiale_um']){ $where[]="m.unita_misura LIKE :mum"; $params[':mum']="%{$filtri['materiale_um']}%"; }
        if($filtri['materiale_iva']!==null){ $where[]="m.iva = :miva"; $params[':miva']=$filtri['materiale_iva']; }
        if($filtri['materiale_iva_min']!==null){ $where[]="m.iva >= :mivamin"; $params[':mivamin']=$filtri['materiale_iva_min']; }
        if($filtri['materiale_iva_max']!==null){ $where[]="m.iva <= :mivamax"; $params[':mivamax']=$filtri['materiale_iva_max']; }
        if($filtri['materiale_prezzo_min']!==null){ $where[]="m.prezzo >= :mprezzomin"; $params[':mprezzomin']=$filtri['materiale_prezzo_min']; }
        if($filtri['materiale_prezzo_max']!==null){ $where[]="m.prezzo <= :mprezzomax"; $params[':mprezzomax']=$filtri['materiale_prezzo_max']; }
        if($filtri['materiale_qta_min']!==null){ $where[]="m.qta >= :mqtaMin"; $params[':mqtaMin']=$filtri['materiale_qta_min']; }
        if($filtri['materiale_qta_max']!==null){ $where[]="m.qta <= :mqtaMax"; $params[':mqtaMax']=$filtri['materiale_qta_max']; }
        if($filtri['materiale_totale_min']!==null){ $where[]="m.totale_noiva >= :mtotMin"; $params[':mtotMin']=$filtri['materiale_totale_min']; }
        if($filtri['materiale_totale_max']!==null){ $where[]="m.totale_noiva <= :mtotMax"; $params[':mtotMax']=$filtri['materiale_totale_max']; }
        // Data: periodo generico (oggi, questo mese, dal..al) copiato in materiale_data_*, o data esplicita materiale
        $matDa = $filtri['materiale_data_da'] ?: $filtri['data_da'];
        $matA = $filtri['materiale_data_a'] ?: $filtri['data_a'];
        if($matDa){ $where[]="DATE(m.created_at) >= DATE(:mda)"; $params[':mda']=$matDa; }
        if($matA){ $where[]="DATE(m.created_at) <= DATE(:ma)"; $params[':ma']=$matA; }
        // Citta / provincia incrociate con clienti (join su ragione_sociale)
        if($filtri['citta']){ $where[]="c.citta LIKE :mcitta"; $params[':mcitta']="%{$filtri['citta']}%"; }
        if($filtri['provincia']){ $where[]="c.provincia LIKE :mprov"; $params[':mprov']="%{$filtri['provincia']}%"; }
        // Testo libero incrociato: cerca in cliente, articolo, descrizione
        if($filtri['materiale_testo']){ $where[]="(m.cliente LIKE :mtesto OR m.articolo LIKE :mtesto2 OR m.descrizione LIKE :mtesto3)"; $params[':mtesto']="%{$filtri['materiale_testo']}%"; $params[':mtesto2']="%{$filtri['materiale_testo']}%"; $params[':mtesto3']="%{$filtri['materiale_testo']}%"; }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        // Ordinamento: riusa order_by se compatibile con materiale, altrimenti data
        $orderMat = "ORDER BY m.created_at DESC, m.id DESC";
        if($filtri['order_by']==='costo' || $filtri['order_by']==='prezzo'){ $orderMat="ORDER BY m.prezzo ".$filtri['order_dir']; }
        elseif($filtri['order_by']==='data_intervento' || $filtri['order_by']==='created_at'){ $orderMat="ORDER BY m.created_at ".$filtri['order_dir']; }
        $lim = $filtri['limit'];
        $sql="SELECT m.id, m.cliente, m.articolo, m.descrizione, m.unita_misura, m.iva, m.prezzo, m.qta, m.totale_noiva, m.totale_coniva, m.created_at FROM materiale m LEFT JOIN clienti c ON c.ragione_sociale = m.cliente $whereSql $orderMat LIMIT $lim";
        try{ $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=formatRowsTabella($stmt->fetchAll()); }catch(Throwable $e){ return ['tipo'=>'testo','risposta'=>"Errore ricerca materiale: ".$e->getMessage().$filtriTxt,'dati'=>[]]; }
        $sqlCount="SELECT COUNT(*) FROM materiale m LEFT JOIN clienti c ON c.ragione_sociale = m.cliente $whereSql";
        $stmt=$pdo->prepare($sqlCount); $stmt->execute($params); $tot=(int)$stmt->fetchColumn();
        $sqlTot="SELECT COALESCE(SUM(m.totale_noiva),0) AS s_no, COALESCE(SUM(m.totale_coniva),0) AS s_con FROM materiale m LEFT JOIN clienti c ON c.ragione_sociale = m.cliente $whereSql";
        $stmt=$pdo->prepare($sqlTot); $stmt->execute($params); $agg=$stmt->fetch(PDO::FETCH_ASSOC);
        $totNo=(float)($agg['s_no']??0); $totCon=(float)($agg['s_con']??0);
        $txt="**Materiale / Archivio documenti trovati: $tot**".$filtriTxt."\n\n";
        $txt.="Totali filtrati: no IVA €".number_format($totNo,2,',','.')." - con IVA €".number_format($totCon,2,',','.')."\n";
        if($tot==0) $txt.="Nessuna riga materiale con questi filtri. Prova a togliere un filtro (es. data o IVA) o usa 'Mostra materiale' senza filtri.\n";
        else{
            $txt.="Mostro ".count($rows)." righe (ultime per data):\n\n";
            foreach($rows as $r){ $txt.="• **#{$r['id']}** - {$r['cliente']} - **{$r['articolo']}** - {$r['descrizione']} - {$r['unita_misura']} - IVA {$r['iva']}% - Prezzo €{$r['prezzo']} - Q.tà {$r['qta']} - Tot no IVA €{$r['totale_noiva']} - Tot con IVA €{$r['totale_coniva']} - {$r['created_at']}\n"; }
            if($tot>$lim) $txt.="\n... e altri ".($tot-$lim)." righe. Chiedi \"materiale ultimi 50\" per vedere di più.\n";
            $txt.="\nFiltri incrociati: cliente + articolo + descrizione + UM + IVA + prezzo + q.tà + totale + data + testo libero si sommano (AND). Stessi filtri di materiale.php.";
        }
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // ARTICOLI esteso
    if(strpos($d,'articolo')!==false || $filtri['articolo_codice'] || $filtri['articolo_iva']!==null || $filtri['articolo_um'] || $filtri['articolo_listino_min']!==null){
        $where=[]; $params=[];
        if($filtri['articolo_codice']){ $where[]="(a.codice LIKE :c OR a.descrizione LIKE :c)"; $params[':c']="%{$filtri['articolo_codice']}%"; }
        if($filtri['articolo_descr']){ $where[]="a.descrizione LIKE :descr"; $params[':descr']="%{$filtri['articolo_descr']}%"; }
        if($filtri['articolo_iva']!==null){ $where[]="a.iva=:iva"; $params[':iva']=$filtri['articolo_iva']; }
        if($filtri['articolo_iva_min']!==null){ $where[]="a.iva >= :ivamin"; $params[':ivamin']=$filtri['articolo_iva_min']; }
        if($filtri['articolo_iva_max']!==null){ $where[]="a.iva <= :ivamax"; $params[':ivamax']=$filtri['articolo_iva_max']; }
        if($filtri['articolo_um']){ $where[]="a.um LIKE :um"; $params[':um']="%{$filtri['articolo_um']}%"; }
        if($filtri['articolo_costo_min']!==null){ $where[]="a.costo >= :cmin"; $params[':cmin']=$filtri['articolo_costo_min']; }
        if($filtri['articolo_costo_max']!==null){ $where[]="a.costo <= :cmax"; $params[':cmax']=$filtri['articolo_costo_max']; }
        if($filtri['articolo_listino_min']!==null){ $where[]="a.listino >= :lmin"; $params[':lmin']=$filtri['articolo_listino_min']; }
        if($filtri['articolo_listino_max']!==null){ $where[]="a.listino <= :lmax"; $params[':lmax']=$filtri['articolo_listino_max']; }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        $order = $filtri['order_by'] ? "ORDER BY a.".$filtri['order_by']." ".$filtri['order_dir'] : "ORDER BY a.codice";
        if(strpos($d,'margine')!==false){ $order="ORDER BY (a.listino - a.costo) DESC"; }
        $sql="SELECT a.codice, a.descrizione, a.costo, a.listino, (a.listino - a.costo) as margine, a.um, a.iva FROM articoli a $whereSql $order LIMIT {$filtri['limit']}";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $rows=formatRowsTabella($stmt->fetchAll());
        $sqlCount="SELECT COUNT(*) FROM articoli a $whereSql"; $stmt=$pdo->prepare($sqlCount); $stmt->execute($params); $tot=(int)$stmt->fetchColumn();
        $txt="**Articoli trovati: $tot**".$filtriTxt."

";
        foreach($rows as $r){ $txt.="• **{$r['codice']}** - {$r['descrizione']} - Costo €{$r['costo']} - Listino €{$r['listino']} - Margine €".round($r['margine']??0,2)." - {$r['um']} - IVA {$r['iva']}%
"; }
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // Classifica / Top
    if(strpos($d,'classifica')!==false || strpos($d,'top')!==false || strpos($d,'più interventi')!==false || strpos($d,'con più')!==false){
        $where=[]; $params=[];
        if($filtri['servizio_id']){ $where[]="i.servizio_id=:sid"; $params[':sid']=$filtri['servizio_id']; }
        if($filtri['risolto']!==null){ $where[]="i.risolto=:ris"; $params[':ris']=$filtri['risolto']; }
        if($filtri['data_da']){ $where[]="date(i.data_intervento) >= date(:da)"; $params[':da']=$filtri['data_da']; }
        if($filtri['data_a']){ $where[]="date(i.data_intervento) <= date(:a)"; $params[':a']=$filtri['data_a']; }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        if(strpos($d,'client')!==false){
            $sql="SELECT c.ragione_sociale as cliente, c.citta, COUNT(i.id) as tot, SUM(CASE WHEN i.risolto=0 THEN 1 ELSE 0 END) as aperti, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi, SUM(i.costo) as costo, SUM(i.ore_da_fatturare) as ore FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql GROUP BY c.ragione_sociale ORDER BY tot DESC LIMIT {$filtri['limit']}";
            $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=formatRowsTabella($stmt->fetchAll());
            $txt="**Top clienti**".$filtriTxt."

"; foreach($rows as $i=>$r) $txt.="**".($i+1).". {$r['cliente']}** ({$r['citta']}): {$r['tot']} int, {$r['aperti']} aperti, €".round($r['costo']??0,2).", {$r['ore']}h
";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
        if(strpos($d,'tecnic')!==false){
            $sql="SELECT t.nome as tecnico, COUNT(i.id) as tot, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi, SUM(i.costo) as costo FROM interventi i LEFT JOIN tecnici t ON t.id=i.tecnico_id $whereSql GROUP BY t.nome ORDER BY tot DESC LIMIT {$filtri['limit']}";
            $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=formatRowsTabella($stmt->fetchAll());
            $txt="**Top tecnici**".$filtriTxt."

"; foreach($rows as $i=>$r) $txt.="**".($i+1).". {$r['tecnico']}**: {$r['tot']} int, {$r['chiusi']} chiusi, €".round($r['costo']??0,2)."
";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
        if(strpos($d,'servizi')!==false || strpos($d,'servizio')!==false){
            $sql="SELECT s.nome_servizio as servizio, COUNT(i.id) as tot FROM interventi i LEFT JOIN servizi s ON s.id=i.servizio_id $whereSql GROUP BY s.nome_servizio ORDER BY tot DESC LIMIT {$filtri['limit']}";
            $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=formatRowsTabella($stmt->fetchAll());
            $txt="**Top servizi**".$filtriTxt."

"; foreach($rows as $r) $txt.="• **{$r['servizio']}**: {$r['tot']}
";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
    }

    // Tempo medio esteso
    if(strpos($d,'tempo medio')!==false || strpos($d,'media ore')!==false){
        $where=["i.risolto=1","i.data_intervento IS NOT NULL","i.data_chiusura IS NOT NULL","datetime(i.data_chiusura)>=datetime(i.data_intervento)"]; $params=[];
        if($filtri['cliente_id']){ $where[]="i.cliente_id=:cid"; $params[':cid']=$filtri['cliente_id']; }
        if($filtri['tecnico_id']){ $where[]="i.tecnico_id=:tid"; $params[':tid']=$filtri['tecnico_id']; }
        if($filtri['servizio_id']){ $where[]="i.servizio_id=:sid"; $params[':sid']=$filtri['servizio_id']; }
        if($filtri['tipo_id']){ $where[]="i.tipo_id=:tipid"; $params[':tipid']=$filtri['tipo_id']; }
        if($filtri['data_da']){ $where[]="date(i.data_intervento) >= date(:da)"; $params[':da']=$filtri['data_da']; }
        if($filtri['data_a']){ $where[]="date(i.data_intervento) <= date(:a)"; $params[':a']=$filtri['data_a']; }
        $whereSql="WHERE ".implode(" AND ", $where);
        $sql="SELECT i.data_intervento, i.data_chiusura, c.ragione_sociale as cliente, t.nome as tecnico, s.nome_servizio as servizio FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id $whereSql";
        $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=$stmt->fetchAll();
        $totSec=0; $cnt=0; $min=null; $max=null; $minRow=null; $maxRow=null;
        foreach($rows as $r){ $sec=calcola_secondi_lavorativi($r['data_intervento'],$r['data_chiusura']); if($sec>0){ $totSec+=$sec; $cnt++; if($min===null||$sec<$min){ $min=$sec; $minRow=$r; } if($max===null||$sec>$max){ $max=$sec; $maxRow=$r; } } }
        if($cnt==0) return ['tipo'=>'testo','risposta'=>"Nessun intervento chiuso con date valide".$filtriTxt,'dati'=>[]];
        $avg=$totSec/$cnt;
        $txt="**Tempo medio lavorativo** (Lun-Ven 09-13/15-19)".$filtriTxt."

• Media: **".format_ore($avg)."** (".round($avg/3600,2)."h)
• Campione: $cnt
• Totale: ".round($totSec/3600,1)."h
• Min: ".format_ore($min)." - {$minRow['cliente']} - {$minRow['tecnico']}
• Max: ".format_ore($max)." - {$maxRow['cliente']} - {$maxRow['tecnico']}
";
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // Fatturazione estesa - FIX cliente non trovato
    if(strpos($d,'fattur')!==false || strpos($d,'fatturato')!==false || strpos($d,'somma costi')!==false || strpos($d,'totale costi')!==false){
        // Se cerchi fattura cliente inesistente, avvisa subito
        if($filtri['cliente_cercato'] && !$filtri['cliente_id']){
            return ['tipo'=>'testo','risposta'=>"⚠️ **Cliente '{$filtri['cliente_cercato']}' non trovato** - impossibile calcolare fatturazione.

Prova con:
• 'fatturato cliente Rossi' (nome parziale)
• 'lista clienti' per vedere tutti
• 'cerca {$filtri['cliente_cercato']} in tutto' per ricerca globale",'dati'=>[]];
        }
        $where=[]; $params=[];
        if($filtri['cliente_id']){ $where[]="i.cliente_id=:cid"; $params[':cid']=$filtri['cliente_id']; }
        if($filtri['tecnico_id']){ $where[]="i.tecnico_id=:tid"; $params[':tid']=$filtri['tecnico_id']; }
        if($filtri['servizio_id']){ $where[]="i.servizio_id=:sid"; $params[':sid']=$filtri['servizio_id']; }
        if($filtri['tipo_id']){ $where[]="i.tipo_id=:tipid"; $params[':tipid']=$filtri['tipo_id']; }
        if($filtri['risolto']!==null){ $where[]="i.risolto=:ris"; $params[':ris']=$filtri['risolto']; }
        if($filtri['da_fatturare']){ $where[]="i.da_fatturare=1"; }
        if($filtri['data_da']){ $where[]="date(i.data_intervento) >= date(:da)"; $params[':da']=$filtri['data_da']; }
        if($filtri['data_a']){ $where[]="date(i.data_intervento) <= date(:a)"; $params[':a']=$filtri['data_a']; }
        if($filtri['costo_min']!==null){ $where[]="i.costo >= :cmin"; $params[':cmin']=$filtri['costo_min']; }
        $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
        $sql="SELECT COUNT(*) as tot, SUM(CASE WHEN da_fatturare=1 THEN 1 ELSE 0 END) as da_fatt, SUM(costo) as tot_costo, SUM(ore_da_fatturare) as tot_ore, AVG(costo) as media_costo, MAX(costo) as max_costo, MIN(costo) as min_costo FROM interventi i $whereSql";
        $stmt=$pdo->prepare($sql); $stmt->execute($params); $stats=$stmt->fetch();
        $txt="**Fatturazione ESTESA**".$filtriTxt."

• Totali: {$stats['tot']}
• Da fatturare: {$stats['da_fatt']}
• Ore totali: ".round($stats['tot_ore']??0,2)."h
• Costo totale: €".round($stats['tot_costo']??0,2)."
• Costo medio: €".round($stats['media_costo']??0,2)."
• Max: €".round($stats['max_costo']??0,2)." - Min: €".round($stats['min_costo']??0,2)."
";
        if(!$filtri['cliente_id']){
            $sql2="SELECT c.ragione_sociale as cliente, COUNT(i.id) as tot, SUM(i.costo) as costo, SUM(i.ore_da_fatturare) as ore FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql GROUP BY c.ragione_sociale ORDER BY costo DESC LIMIT 10";
            $stmt=$pdo->prepare($sql2); $stmt->execute($params); $rows=$stmt->fetchAll();
            if($rows){ $txt.="
Top 10 per fatturato:
"; foreach($rows as $r) $txt.="• {$r['cliente']}: €".round($r['costo']??0,2)." - {$r['ore']}h - {$r['tot']} int
"; }
        }
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // INTERVENTI - query principale ESTESA
    $where=[]; $params=[];
    if($filtri['cliente_id']){ $where[]="i.cliente_id=:cid"; $params[':cid']=$filtri['cliente_id']; }
    if($filtri['tecnico_id']){ $where[]="i.tecnico_id=:tid"; $params[':tid']=$filtri['tecnico_id']; }
    if($filtri['servizio_id']){ $where[]="i.servizio_id=:sid"; $params[':sid']=$filtri['servizio_id']; }
    if($filtri['tipo_id']){ $where[]="i.tipo_id=:tipid"; $params[':tipid']=$filtri['tipo_id']; }
    if($filtri['risolto']!==null){ $where[]="i.risolto=:ris"; $params[':ris']=$filtri['risolto']; }
    if($filtri['da_fatturare']){ $where[]="i.da_fatturare=1"; }
    if($filtri['senza_cliente']){ $where[]="i.cliente_id IS NULL"; }
    if($filtri['senza_tecnico']){ $where[]="i.tecnico_id IS NULL"; }
    if($filtri['allegato']===1){ $where[]="i.allegato_path IS NOT NULL AND i.allegato_path!=''"; }
    if($filtri['allegato']===0){ $where[]="(i.allegato_path IS NULL OR i.allegato_path='')"; }
    if($filtri['accettatore']){ $where[]="i.accettatore LIKE :acc"; $params[':acc']="%{$filtri['accettatore']}%"; }
    if($filtri['note_contains']){ $where[]="i.note LIKE :note"; $params[':note']="%{$filtri['note_contains']}%"; }
    if($filtri['costo_min']!==null){ $where[]="i.costo >= :cmin"; $params[':cmin']=$filtri['costo_min']; }
    if($filtri['costo_max']!==null){ $where[]="i.costo <= :cmax"; $params[':cmax']=$filtri['costo_max']; }
    if($filtri['ore_min']!==null){ $where[]="i.ore_da_fatturare >= :omin"; $params[':omin']=$filtri['ore_min']; }
    if($filtri['ore_max']!==null){ $where[]="i.ore_da_fatturare <= :omax"; $params[':omax']=$filtri['ore_max']; }
    if($filtri['data_da']){ $where[]="date(i.data_intervento) >= date(:da)"; $params[':da']=$filtri['data_da']; }
    if($filtri['data_a']){ $where[]="date(i.data_intervento) <= date(:a)"; $params[':a']=$filtri['data_a']; }
    if($filtri['data_chiusura_da']){ $where[]="date(i.data_chiusura) >= date(:cda)"; $params[':cda']=$filtri['data_chiusura_da']; }
    if($filtri['data_chiusura_a']){ $where[]="date(i.data_chiusura) <= date(:ca)"; $params[':ca']=$filtri['data_chiusura_a']; }
    if($filtri['citta']){ $where[]="c.citta LIKE :citta"; $params[':citta']="%{$filtri['citta']}%"; }
    if($filtri['provincia']){ $where[]="c.provincia LIKE :prov"; $params[':prov']="%{$filtri['provincia']}%"; }
    if($filtri['cap']){ $where[]="c.cap LIKE :cap"; $params[':cap']="%{$filtri['cap']}%"; }
    $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
    $orderBy = "i.data_intervento DESC";
    if($filtri['order_by']){
        $allowed=['costo','ore_da_fatturare','data_intervento','data_chiusura','id'];
        if(in_array($filtri['order_by'],$allowed)){ $orderBy="i.{$filtri['order_by']} {$filtri['order_dir']}"; }
    }
    $lim=$filtri['limit'];
    $sql="SELECT i.id, c.ragione_sociale as cliente, c.citta, c.provincia, t.nome as tecnico, s.nome_servizio as servizio, tp.tipo as tipo, i.data_intervento, i.data_chiusura, i.risolto, i.da_fatturare, i.costo, i.ore_da_fatturare, i.accettatore, i.note, i.allegato_path FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id LEFT JOIN tipi_intervento tp ON tp.id=i.tipo_id $whereSql ORDER BY $orderBy LIMIT $lim";
    $stmt=$pdo->prepare($sql); $stmt->execute($params);
    $rows=formatRowsTabella($stmt->fetchAll());
    $sqlCount="SELECT COUNT(*) FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql";
    $stmt=$pdo->prepare($sqlCount); $stmt->execute($params); $tot=(int)$stmt->fetchColumn();
    if($tot>0 || !empty($where)){
        $txt="**Trovati $tot interventi**".$filtriTxt." - Mostro ".count($rows)." (ordinati per $orderBy):

";
        foreach($rows as $r){ $stato=$r['risolto']=='1' || strpos($r['risolto'],'Chiuso')!==false ? '✅' : '🟡'; $fatt=strpos($r['da_fatturare'],'Sì')!==false ? '💰' : ''; $alleg=$r['allegato_path']? '📎' : ''; $txt.="• **ID {$r['id']}** - {$r['cliente']} ".($r['citta']!='N/D'?"({$r['citta']})":'')." - {$r['tecnico']} - {$r['servizio']} - {$r['tipo']} - {$r['data_intervento']} - $stato $fatt $alleg - €{$r['costo']} - {$r['ore_da_fatturare']}h - Acc: {$r['accettatore']}
"; }
        if($tot>$lim) $txt.="
... e altri ".($tot-$lim)." interventi. Chiedi \"ultimi 50\" o \"più costosi\" per vedere di più.";
        if($filtri['cliente_id']){
            $qAsset=$pdo->prepare("SELECT COUNT(*) FROM asset WHERE cliente_id=:id"); $qAsset->execute([':id'=>$filtri['cliente_id']]); $totAsset=(int)$qAsset->fetchColumn();
            $qFatt=$pdo->prepare("SELECT SUM(costo) as costo, SUM(ore_da_fatturare) as ore FROM interventi WHERE cliente_id=:id"); $qFatt->execute([':id'=>$filtri['cliente_id']]); $f=$qFatt->fetch();
            $txt.="

**Info incrociate cliente {$filtri['cliente_nome']}:**
• Asset: $totAsset
• Costo totale: €".round($f['costo']??0,2)." - Ore: ".round($f['ore']??0,1)."h
";
        }
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }
    return ['tipo'=>'testo','risposta'=>"Non ho capito. Prova una di queste **esempi** sotto o clicca **📖 Help** per 80+ esempi!".$filtriTxt,'dati'=>[]];
}

if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['domanda'])){
    // Pulisci qualsiasi output precedente per garantire JSON pulito - FIX Unexpected end of JSON
    while(ob_get_level()>0) ob_end_clean();
    header('Content-Type: application/json; charset=UTF-8');
    try {
        $domanda = trim($_POST['domanda']);
        if($domanda===''){ echo json_encode(['tipo'=>'testo','risposta'=>'Scrivi una domanda!','dati'=>[]], JSON_UNESCAPED_UNICODE); exit; }
        if(!isset($pdo) || !$pdo){
            echo json_encode(['tipo'=>'testo','risposta'=>'Errore DB: connessione non disponibile. Controlla db.php e assistenza.db','dati'=>[]], JSON_UNESCAPED_UNICODE); exit;
        }
        $res = rispondi($domanda, $pdo);
        // Garantisci che risposta sia sempre valida
        if(!is_array($res) || !isset($res['risposta'])){
            $res = ['tipo'=>'testo','risposta'=>'Risposta non valida dal server','dati'=>[]];
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); 
        exit;
    } catch(Throwable $e){
        // Logga errore ma restituisci JSON valido
        error_log("Chatbox error: ".$e->getMessage());
        echo json_encode(['tipo'=>'testo','risposta'=>'Errore interno: '.$e->getMessage(),'dati'=>[]], JSON_UNESCAPED_UNICODE);
        exit;
    } catch(Exception $e){
        error_log("Chatbox error: ".$e->getMessage());
        echo json_encode(['tipo'=>'testo','risposta'=>'Errore interno: '.$e->getMessage(),'dati'=>[]], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// Dati per esempi dinamici
$es_clienti = $pdo->query("SELECT ragione_sociale FROM clienti ORDER BY RANDOM() LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
$es_tecnici = $pdo->query("SELECT nome FROM tecnici ORDER BY RANDOM() LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$es_servizi = $pdo->query("SELECT nome_servizio FROM servizi ORDER BY RANDOM() LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$es_marche = $pdo->query("SELECT DISTINCT marca FROM asset WHERE marca IS NOT NULL AND marca!='' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$es_citta = $pdo->query("SELECT DISTINCT citta FROM clienti WHERE citta IS NOT NULL AND citta!='' LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Chatbox ULTIMATE ESTESA</title>
<script src="https://cdn.tailwindcss.com"></script>
<style>
.chat-bubble{ max-width:85%; word-wrap:break-word; white-space:pre-wrap; }
.help-scroll{ max-height:80vh; overflow-y:auto; }
.example-pill{ transition: all 0.15s; }
.example-pill:hover{ transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,0.2); }
</style>
</head>
<body class="bg-slate-900 min-h-screen flex flex-col">
<div class="bg-slate-800 border-b border-slate-700 p-4 sticky top-0 z-10">
<div class="max-w-7xl mx-auto flex justify-between items-center">
<div class="flex items-center gap-3">
<div class="w-10 h-10 bg-gradient-to-br from-violet-500 to-indigo-600 rounded-full flex items-center justify-center text-xl">💬</div>
<div>
<h1 class="text-white font-bold text-lg">Chatbox ULTIMATE ESTESA</h1>
<p class="text-xs text-slate-400">Tutto il DB - Tutti i campi - Filtri incrociati illimitati - No Dashboard</p>
</div>
</div>
<div class="flex gap-2">
<button onclick="openHelpModal()" class="bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-500 hover:to-indigo-500 text-white font-bold text-xs px-5 py-2.5 rounded-full shadow-lg border border-violet-400">📖 Help 80+ esempi</button>
<button onclick="clearChat()" class="bg-slate-700 hover:bg-slate-600 text-white text-xs px-3 py-2 rounded-full">🗑️ Pulisci</button>
</div>
</div>
</div>

<div class="flex-1 max-w-7xl w-full mx-auto p-4 flex flex-col">
<!-- ESEMPI VISIBILI ALL'APERTURA - RICHIESTA UTENTE -->
<div id="examplesOnOpen" class="mb-6 bg-gradient-to-br from-slate-800 to-slate-900 border-2 border-violet-500/30 rounded-[20px] p-5 shadow-xl">
<div class="flex justify-between items-center mb-4">
<h2 class="text-white font-black text-sm flex items-center gap-2">💡 Esempi di interrogazioni possibili - clicca per provare</h2>
<button onclick="document.getElementById('examplesOnOpen').classList.add('hidden')" class="text-slate-400 hover:text-white text-xs">Nascondi ✕</button>
</div>

<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 text-xs">

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-cyan-400 mb-2">🔧 INTERVENTI - Base</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Mostra ultimi 10 interventi')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Ultimi 10 interventi</button>
<button onclick="ask('Interventi aperti')" class="example-pill bg-amber-900/30 hover:bg-amber-700 border border-amber-700/50 text-amber-200 px-2.5 py-1 rounded-full">🟡 Aperti</button>
<button onclick="ask('Interventi chiusi')" class="example-pill bg-emerald-900/30 hover:bg-emerald-700 border border-emerald-700/50 text-emerald-200 px-2.5 py-1 rounded-full">✅ Chiusi</button>
<button onclick="ask('Interventi da fatturare')" class="example-pill bg-blue-900/30 hover:bg-blue-700 border border-blue-700/50 text-blue-200 px-2.5 py-1 rounded-full">💰 Da fatturare</button>
<button onclick="ask('Interventi con allegato')" class="example-pill bg-slate-800 hover:bg-violet-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">📎 Con allegato</button>
<button onclick="ask('Interventi senza allegato')" class="example-pill bg-slate-800 hover:bg-slate-700 border border-slate-600 text-slate-300 px-2.5 py-1 rounded-full">Senza allegato</button>
<button onclick="ask('Interventi più costosi')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">💸 Più costosi</button>
<button onclick="ask('Interventi più recenti')" class="example-pill bg-slate-800 hover:bg-indigo-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">🕐 Più recenti</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-blue-400 mb-2">👤 CLIENTE + Filtri incrociati</div>
<div class="flex flex-wrap gap-1.5">
<?php if(!empty($es_clienti[0])): ?><button onclick="ask('Interventi cliente <?= htmlspecialchars($es_clienti[0]) ?>')" class="example-pill bg-blue-900/30 hover:bg-blue-700 border border-blue-700/50 text-blue-200 px-2.5 py-1 rounded-full"><?= htmlspecialchars($es_clienti[0]) ?></button><?php endif; ?>
<button onclick="ask('Clienti di Milano')" class="example-pill bg-slate-800 hover:bg-blue-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">🏙️ Milano</button>
<button onclick="ask('Clienti provincia MI')" class="example-pill bg-slate-800 hover:bg-blue-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Provincia MI</button>
<button onclick="ask('Clienti con più interventi aperti')" class="example-pill bg-slate-800 hover:bg-amber-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Top aperti</button>
<button onclick="ask('Clienti con più asset')" class="example-pill bg-slate-800 hover:bg-emerald-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Più asset</button>
<button onclick="ask('Interventi cliente Rossi fatti da Mario a gennaio 2024')" class="example-pill bg-violet-900/30 hover:bg-violet-700 border border-violet-700/50 text-violet-200 px-2.5 py-1 rounded-full">Rossi + Mario + Gen 2024</button>
<button onclick="ask('Interventi cliente Rossi con costo >100 e ore >5')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Rossi >100€ >5h</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-violet-400 mb-2">👨‍🔧 TECNICO / SERVIZIO / TIPO</div>
<div class="flex flex-wrap gap-1.5">
<?php if(!empty($es_tecnici[0])): ?><button onclick="ask('Interventi tecnico <?= htmlspecialchars($es_tecnici[0]) ?>')" class="example-pill bg-violet-900/30 hover:bg-violet-700 border border-violet-700/50 text-violet-200 px-2.5 py-1 rounded-full"><?= htmlspecialchars($es_tecnici[0]) ?></button><?php endif; ?>
<?php if(!empty($es_servizi[0])): ?><button onclick="ask('Interventi servizio <?= htmlspecialchars($es_servizi[0]) ?>')" class="example-pill bg-cyan-900/30 hover:bg-cyan-700 border border-cyan-700/50 text-cyan-200 px-2.5 py-1 rounded-full"><?= htmlspecialchars($es_servizi[0]) ?></button><?php endif; ?>
<button onclick="ask('Interventi tipo Remoto')" class="example-pill bg-slate-800 hover:bg-indigo-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Remoto</button>
<button onclick="ask('Tecnici con più interventi chiusi')" class="example-pill bg-slate-800 hover:bg-emerald-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">🏆 Top tecnici</button>
<button onclick="ask('Servizi più usati')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Top servizi</button>
<button onclick="ask('Tempo medio di Mario su cliente Rossi')" class="example-pill bg-slate-800 hover:bg-violet-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">⏱️ Tempo medio</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-emerald-400 mb-2">💻 ASSET - Esteso</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Asset marca HP')" class="example-pill bg-emerald-900/30 hover:bg-emerald-700 border border-emerald-700/50 text-emerald-200 px-2.5 py-1 rounded-full">HP</button>
<button onclick="ask('Asset con garanzia scaduta')" class="example-pill bg-red-900/30 hover:bg-red-700 border border-red-700/50 text-red-200 px-2.5 py-1 rounded-full">⚠️ Garanzia scaduta</button>
<button onclick="ask('Asset con garanzia in scadenza')" class="example-pill bg-amber-900/30 hover:bg-amber-700 border border-amber-700/50 text-amber-200 px-2.5 py-1 rounded-full">⏳ In scadenza</button>
<button onclick="ask('Asset con appuntamento')" class="example-pill bg-violet-900/30 hover:bg-violet-700 border border-violet-700/50 text-violet-200 px-2.5 py-1 rounded-full">📅 Con appuntamento</button>
<button onclick="ask('Asset con link')" class="example-pill bg-slate-800 hover:bg-blue-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">🔗 Con link</button>
<button onclick="ask('Asset di Rossi con interventi aperti')" class="example-pill bg-slate-800 hover:bg-amber-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Rossi + aperti</button>
<button onclick="ask('Asset marca HP cliente di Milano')" class="example-pill bg-slate-800 hover:bg-emerald-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">HP + Milano</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-pink-400 mb-2">📦 ARTICOLI - Esteso</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Articoli IVA 22')" class="example-pill bg-pink-900/30 hover:bg-pink-700 border border-pink-700/50 text-pink-200 px-2.5 py-1 rounded-full">IVA 22</button>
<button onclick="ask('Articoli con IVA >20')" class="example-pill bg-slate-800 hover:bg-pink-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">IVA >20</button>
<button onclick="ask('Articoli più costosi')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Più costosi</button>
<button onclick="ask('Articoli con margine maggiore')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Margine top</button>
<button onclick="ask('Articoli UM PZ')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">UM PZ</button>
<button onclick="ask('Articoli listino >100')" class="example-pill bg-slate-800 hover:bg-blue-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Listino >100</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-orange-400 mb-2">📦 MATERIALE / ARCHIVIO DOCUMENTI - Ricerca incrociata</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Mostra materiale')" class="example-pill bg-orange-900/30 hover:bg-orange-700 border border-orange-700/50 text-orange-200 px-2.5 py-1 rounded-full">Tutte le righe</button>
<button onclick="ask('Materiale cliente Rossi')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Cliente Rossi</button>
<button onclick="ask('Materiale articolo GAS-R32')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Articolo GAS</button>
<button onclick="ask('Materiale cliente Rossi articolo GAS iva 22')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Rossi + GAS + IVA 22</button>
<button onclick="ask('Materiale descrizione filtro')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Descrizione filtro</button>
<button onclick="ask('Materiale dal 01/11/2025 al 30/11/2025')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Nov 2025</button>
<button onclick="ask('Materiale ultimi 20')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Ultimi 20</button>
<button onclick="ask('Materiale prezzo >50')" class="example-pill bg-slate-800 hover:bg-orange-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Prezzo &gt;50</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3">
<div class="font-bold text-amber-400 mb-2">💰 FATTURAZIONE / TEMPI / COSTI</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Fatturato totale')" class="example-pill bg-green-900/30 hover:bg-green-700 border border-green-700/50 text-green-200 px-2.5 py-1 rounded-full">💰 Fatturato totale</button>
<button onclick="ask('Fatturato cliente Rossi')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Fatturato Rossi</button>
<button onclick="ask('Interventi costo >100')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Costo >100€</button>
<button onclick="ask('Interventi costo tra 100 e 500')" class="example-pill bg-slate-800 hover:bg-green-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Costo 100-500€</button>
<button onclick="ask('Interventi ore >5')" class="example-pill bg-slate-800 hover:bg-indigo-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Ore >5h</button>
<button onclick="ask('Tempo medio per chiudere intervento')" class="example-pill bg-slate-800 hover:bg-violet-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">⏱️ Tempo medio</button>
<button onclick="ask('Interventi accettati da Mario')" class="example-pill bg-slate-800 hover:bg-blue-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Accettati da Mario</button>
</div>
</div>

<div class="bg-slate-900/50 border border-slate-700 rounded-xl p-3 md:col-span-2 lg:col-span-3">
<div class="font-bold text-slate-300 mb-2">🔍 RICERCHE AVANZATE / NOTE / PERIODO / RICERCA GLOBALE</div>
<div class="flex flex-wrap gap-1.5">
<button onclick="ask('Interventi note contiene router')" class="example-pill bg-slate-800 hover:bg-amber-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Note: router</button>
<button onclick="ask('Interventi con note contiene server e con allegato')" class="example-pill bg-violet-900/30 hover:bg-violet-700 border border-violet-700/50 text-violet-200 px-2.5 py-1 rounded-full">Note server + 📎</button>
<button onclick="ask('Interventi oggi')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">📅 Oggi</button>
<button onclick="ask('Interventi gennaio 2024')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Gennaio 2024</button>
<button onclick="ask('Interventi dal 01/01/2024 al 31/01/2024')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Dal 01/01 al 31/01</button>
<button onclick="ask('Interventi ultimi 7 giorni')" class="example-pill bg-slate-800 hover:bg-cyan-700 border border-slate-600 text-slate-200 px-2.5 py-1 rounded-full">Ultimi 7 giorni</button>
<button onclick="ask('Cerca HP in tutto il database')" class="example-pill bg-slate-800 hover:bg-white hover:text-slate-900 border border-slate-500 text-slate-200 px-2.5 py-1 rounded-full">🔎 Cerca ovunque</button>
<button onclick="ask('Statistiche database')" class="example-pill bg-slate-700 hover:bg-slate-600 border border-slate-500 text-white px-2.5 py-1 rounded-full">📊 Statistiche</button>
<button onclick="ask('Struttura database')" class="example-pill bg-slate-700 hover:bg-slate-600 border border-slate-500 text-white px-2.5 py-1 rounded-full">🗄️ Struttura</button>
<button onclick="ask('Rossi Mario Helpdesk gennaio 2024 costo >100 note server con allegato')" class="example-pill bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-500 hover:to-indigo-500 text-white border border-violet-400 px-3 py-1.5 rounded-full font-bold">🚀 ULTRA: 7 filtri insieme!</button>
</div>
</div>

</div>
</div>

<div id="chat" class="flex-1 space-y-4 overflow-auto pb-4" style="min-height:40vh;">
<div class="flex gap-3">
<div class="w-8 h-8 bg-violet-600 rounded-full flex items-center justify-center flex-shrink-0">🤖</div>
<div class="bg-slate-800 border border-slate-700 rounded-2xl rounded-tl-sm p-5 text-sm text-slate-200 chat-bubble">
<b>Chatbox ULTIMATE ESTESA - Tutto il DB! 🚀</b><br><br>
<b>7 tabelle, TUTTI i campi interrogabili, filtri illimitati:</b><br>
• <b><?= $pdo->query("SELECT COUNT(*) FROM clienti")->fetchColumn() ?> clienti</b> (ragione_sociale, codice, P.IVA, CF, email, telefono, indirizzo, citta, cap, provincia...)<br>
• <b><?= $pdo->query("SELECT COUNT(*) FROM interventi")->fetchColumn() ?> interventi</b> (cliente, tecnico, servizio, tipo, accettatore, allegato, data_intervento, data_chiusura, risolto, da_fatturare, ore, costo, note, created_at...)<br>
• <b><?= $pdo->query("SELECT COUNT(*) FROM asset")->fetchColumn() ?> asset</b> (codice, descrizione, matricola, marca, modello, note, link, data_installazione, data_revisione, garanzia, appuntamento, cliente...)<br>
• <b><?= $pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn() ?> articoli</b> (codice, descrizione, costo, listino, margine, um, iva...)<br><br>
Guarda gli <b>esempi qui sopra</b> - clicca per provare subito!<br>
Clicca <b>📖 Help</b> per guida completa con 80+ esempi dettagliati.
</div>
</div>
</div>

<div class="bg-slate-800 border border-slate-700 rounded-2xl p-2 flex gap-2 sticky bottom-0">
<input id="input" type="text" placeholder="Richiesta ESTESA... es. Rossi Mario Helpdesk gennaio costo >100 note server con allegato" class="flex-1 bg-transparent text-white text-sm px-4 py-3 outline-none placeholder-slate-500" onkeypress="if(event.key==='Enter') send()">
<button onclick="send()" class="bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-500 hover:to-indigo-500 text-white font-bold px-6 py-3 rounded-xl text-sm">Invia</button>
</div>
<p class="text-[10px] text-slate-500 text-center mt-2">ULTIMATE ESTESA - 7 tabelle - Tutti i campi - Filtri illimitati - Ricerca globale - Ordinamento - No Dashboard</p>
</div>

<div id="helpModal" class="fixed inset-0 z-[9998] hidden bg-slate-950/90 backdrop-blur-md overflow-auto">
<div class="min-h-screen p-3 flex justify-center items-start">
<div class="w-full max-w-6xl bg-white rounded-[24px] shadow-2xl overflow-hidden max-h-[98vh] flex flex-col">
<div class="bg-gradient-to-r from-violet-700 via-indigo-700 to-blue-700 text-white p-6 flex justify-between items-center">
<div class="flex items-center gap-3">
<div class="w-12 h-12 bg-white/20 rounded-2xl flex items-center justify-center text-2xl">📖</div>
<div><h1 class="text-xl font-black">Help - Guida ULTIMATE ESTESA - 80+ esempi</h1><p class="text-xs text-violet-100">Tutti i campi, tutti i filtri, tutto il DB</p></div>
</div>
<button onclick="closeHelpModal()" class="bg-white/20 w-10 h-10 rounded-full text-xl">✕</button>
</div>
<div class="help-scroll p-6 bg-slate-50 space-y-5 text-slate-900 text-sm">

<div class="bg-white border-2 border-violet-200 rounded-2xl p-5 text-center">
<h2 class="font-black text-violet-800 text-lg">In 30 secondi - Come funziona</h2>
<p class="text-sm mt-2">Scrivi come parli. La chatbox capisce <b>cliente + tecnico + servizio + tipo + stato + data + costo + ore + accettatore + allegato + note + marca + modello + matricola + garanzia + revisione + città + provincia + codice + P.IVA + email + articolo + IVA + UM + listino + margine + materiale (cliente + articolo + descrizione + UM + IVA + prezzo + qta + totale + data + testo libero)</b> insieme, con ordinamento e limite.</p>
<div class="grid grid-cols-2 md:grid-cols-4 gap-2 mt-4 text-[11px]">
<div class="bg-slate-50 border rounded-xl p-2"><b>📅 Periodo</b><br>oggi, ieri, questa settimana, questo mese, gennaio 2024, 2024, dal 01/01/2024 al 31/01/2024, ultimi 7 giorni, ultimi 3 mesi</div>
<div class="bg-blue-50 border rounded-xl p-2"><b>👤 Cliente</b><br>cliente Rossi, codice C001, P.IVA 123, email @, telefono 333, città Milano, provincia MI, CAP 20100, indirizzo Via</div>
<div class="bg-violet-50 border rounded-xl p-2"><b>🔧 Tecnico/Servizio/Tipo</b><br>tecnico Mario, servizio Helpdesk, tipo Remoto, aperti, chiusi, da fatturare, con allegato, senza allegato, accettatore Luca</div>
<div class="bg-emerald-50 border rounded-xl p-2"><b>💰 Costo/Ore/Ordinamento</b><br>costo >100, costo tra 100 e 200, ore >5, più costosi, meno costosi, più recenti, più vecchi, ultimi 20, top 10</div>
</div>
</div>

<div class="bg-white border rounded-2xl p-5">
<h2 class="font-black text-center">🗄️ 8 Tabelle - TUTTI i campi interrogabili</h2>
<div class="mt-3 grid md:grid-cols-2 gap-2 text-xs">
<div class="border rounded-xl p-3 bg-blue-50"><b>clienti</b><br>id, ragione_sociale, codice, partita_iva, codice_fiscale, indirizzo, telefono, email, citta, cap, mappa, provincia, tot_interventi, tot_asset</div>
<div class="border rounded-xl p-3 bg-emerald-50"><b>asset</b><br>id, cliente_id, codice, descrizione, matricola, data_installazione, data_revisione, marca, modello, appuntamento (0/1), note, link, garanzia, cliente, citta</div>
<div class="border rounded-xl p-3 bg-violet-50"><b>tecnici</b><br>id, nome, tot_interventi, chiusi</div>
<div class="border rounded-xl p-3 bg-cyan-50"><b>servizi</b><br>id, nome_servizio</div>
<div class="border rounded-xl p-3 bg-amber-50"><b>tipi_intervento</b><br>id, tipo</div>
<div class="border rounded-xl p-3 bg-blue-50"><b>interventi (centrale)</b><br>id, cliente_id, tecnico_id, servizio_id, tipo_id, accettatore, allegato_path, data_intervento, data_chiusura, risolto, da_fatturare, ore_da_fatturare, costo, note, created_at, updated_at, citta, provincia</div>
<div class="border rounded-xl p-3 bg-pink-50 md:col-span-2"><b>articoli</b><br>id, codice, descrizione, costo, listino, margine (listino-costo), um, iva</div>
<div class="border rounded-xl p-3 bg-orange-50 md:col-span-2"><b>materiale — Archivio documenti</b><br>id, cliente (ragione_sociale), articolo (codice), descrizione, unita_misura, iva, prezzo, qta, totale_noiva (generato), totale_coniva (generato), created_at — Ricerca incrociata: cliente + articolo + descrizione + UM + IVA + prezzo + qta + totale + data + testo libero (AND)</div>
</div>
</div>

<div class="bg-white border rounded-2xl p-5">
<h2 class="font-black text-center">🔍 Filtri ESTESI - Tutti combinabili</h2>
<div class="mt-3 grid md:grid-cols-3 gap-2 text-xs">
<div class="border rounded-xl p-2"><b>Cliente</b><br>cliente Rossi / Rossi / codice C001 / P.IVA 123 / CF / email @gmail / telefono 333 / indirizzo Via Roma / città Milano / provincia MI / CAP 20100</div>
<div class="border rounded-xl p-2"><b>Interventi base</b><br>tecnico Mario / fatti da Mario / servizio Helpdesk / tipo Remoto / aperti / chiusi / da fatturare / con allegato / senza allegato / accettatore Mario / senza cliente / senza tecnico</div>
<div class="border rounded-xl p-2"><b>Periodo / Data chiusura</b><br>oggi / ieri / questa settimana / scorsa settimana / questo mese / scorso mese / gennaio 2024 / 2024 / dal 01/01/2024 al 31/01/2024 / ultimi 7 giorni / ultimi 3 mesi / chiusura dal 01/01 al 31/01</div>
<div class="border rounded-xl p-2"><b>Costo / Ore / Ordinamento</b><br>costo >100 / costo <50 / costo tra 100 e 200 / costo maggiore di 100 / ore >5 / ore tra 2 e 8 / più costosi / meno costosi / più recenti / più vecchi / più ore / ultimi 20 / primi 10 / top 5</div>
<div class="border rounded-xl p-2"><b>Note / Ricerca</b><br>note contiene router / contiene parola server / cerca router nelle note / descrizione contiene HP / cerca HP in tutto il database / cerca HP ovunque</div>
<div class="border rounded-xl p-2"><b>Asset</b><br>marca HP / modello ProLiant / matricola 123 / codice asset A001 / descrizione contiene server / garanzia scaduta / garanzia in scadenza / garanzia entro 30 giorni / garanzia dal 01/01/2024 al 31/12/2024 / revisione scaduta / con appuntamento / senza appuntamento / con link / senza link / asset di Milano</div>
<div class="border rounded-xl p-2"><b>Articoli</b><br>articolo A001 / codice A001 / descrizione contiene cavo / IVA 22 / IVA >20 / UM PZ / listino >100 / costo articolo >50 / più costosi / margine maggiore / listino tra 50 e 200</div>
<div class="border rounded-xl p-2"><b>Materiale / Documenti</b><br>materiale / documento / mostra materiale / materiale cliente Rossi / materiale articolo GAS / materiale descrizione filtro / materiale UM KG / materiale IVA 22 / materiale prezzo >50 / materiale qta >2 / materiale totale >100 / materiale dal 01/11/2025 al 30/11/2025 / materiale ultimi 20 / cerca filtro in materiale</div>
<div class="border rounded-xl p-2"><b>Statistiche / Struttura</b><br>statistiche database / struttura database / fatturato totale / fatturato cliente Rossi / somma costi / tempo medio / classifica clienti / top tecnici / servizi più usati / clienti con più asset / clienti senza interventi</div>
<div class="border rounded-xl p-2"><b>Ultra incrociato</b><br>Rossi Mario Helpdesk Remoto aperti gennaio 2024 costo >100 ore >5 note server con allegato accettati da Luca di Milano provincia MI marca HP garanzia scaduta con appuntamento</div>
</div>
</div>

<div class="bg-gradient-to-br from-violet-50 to-indigo-50 border-2 border-violet-200 rounded-2xl p-5">
<h2 class="font-black text-center text-violet-800">🚀 80+ Esempi ULTIMATE ESTESA - Clicca per copiare</h2>
<div class="mt-3 grid md:grid-cols-2 gap-2 text-xs">
<div class="bg-white border rounded-lg p-2">Mostra ultimi 10 interventi</div>
<div class="bg-white border rounded-lg p-2">Interventi aperti / chiusi / da fatturare</div>
<div class="bg-white border rounded-lg p-2">Interventi con allegato / senza allegato</div>
<div class="bg-white border rounded-lg p-2">Interventi cliente Rossi</div>
<div class="bg-white border rounded-lg p-2">Interventi cliente Rossi fatti da Mario</div>
<div class="bg-white border rounded-lg p-2">Interventi Rossi Helpdesk gennaio 2024</div>
<div class="bg-white border rounded-lg p-2">Interventi Rossi costo >100 ore >5</div>
<div class="bg-white border rounded-lg p-2">Interventi più costosi / più recenti / più vecchi</div>
<div class="bg-white border rounded-lg p-2">Interventi note contiene router</div>
<div class="bg-white border rounded-lg p-2">Interventi con note contiene server e con allegato</div>
<div class="bg-white border rounded-lg p-2">Interventi accettati da Mario</div>
<div class="bg-white border rounded-lg p-2">Interventi oggi / ieri / questa settimana / gennaio 2024</div>
<div class="bg-white border rounded-lg p-2">Interventi dal 01/01/2024 al 31/01/2024</div>
<div class="bg-white border rounded-lg p-2">Interventi ultimi 7 giorni / ultimi 30 giorni</div>
<div class="bg-white border rounded-lg p-2">Clienti di Milano / provincia MI / CAP 20100</div>
<div class="bg-white border rounded-lg p-2">Clienti con più interventi aperti / con più asset</div>
<div class="bg-white border rounded-lg p-2">Asset marca HP</div>
<div class="bg-white border rounded-lg p-2">Asset con garanzia scaduta / in scadenza / entro 30 giorni</div>
<div class="bg-white border rounded-lg p-2">Asset con appuntamento / senza appuntamento / con link</div>
<div class="bg-white border rounded-lg p-2">Asset di Rossi con interventi aperti</div>
<div class="bg-white border rounded-lg p-2">Asset marca HP cliente di Milano</div>
<div class="bg-white border rounded-lg p-2">Articoli IVA 22 / IVA >20 / UM PZ</div>
<div class="bg-white border rounded-lg p-2">Materiale cliente Rossi / articolo GAS / descrizione filtro / IVA 22</div>
<div class="bg-white border rounded-lg p-2">Materiale cliente Rossi articolo GAS iva 22 dal 01/11/2025 al 30/11/2025 — incrociato</div>
<div class="bg-white border rounded-lg p-2">Materiale prezzo >50 / qta >2 / totale >100 / ultimi 20</div>
<div class="bg-white border rounded-lg p-2">Articoli più costosi / margine maggiore / listino >100</div>
<div class="bg-white border rounded-lg p-2">Tempo medio di Mario su cliente Rossi</div>
<div class="bg-white border rounded-lg p-2">Fatturato cliente Rossi / fatturato totale / somma costi</div>
<div class="bg-white border rounded-lg p-2">Classifica clienti con più interventi / top tecnici</div>
<div class="bg-white border rounded-lg p-2">Cerca HP in tutto il database</div>
<div class="bg-white border rounded-lg p-2">Rossi Mario Helpdesk gennaio 2024 costo >100 note server con allegato - ULTRA 7 filtri!</div>
<div class="bg-white border rounded-lg p-2">Statistiche database / Struttura database</div>
</div>
</div>

<div class="text-center">
<button onclick="closeHelpModal()" class="bg-gradient-to-r from-violet-600 to-indigo-600 text-white font-black py-3 px-8 rounded-full shadow-lg">Chiudi Help - Torna alla chat</button>
<p class="text-[11px] text-slate-500 mt-3">ULTIMATE ESTESA - Tutti i campi - Filtri illimitati - Ordinamento - Limite - Ricerca globale</p>
</div>

</div>
</div>
</div>
</div>

<script>
const chat = document.getElementById('chat');
const input = document.getElementById('input');
function ask(txt){ input.value = txt; send(); document.getElementById('examplesOnOpen')?.classList.add('hidden'); }
function mostraRisposta(el){
    // Solo scroll: #chat ha overflow-auto ma senza altezza fissa, quindi chat.scrollTop da solo non sposta la pagina.
    // Si scorre la finestra fino all'inizio del messaggio, con margine per l'header sticky. Nessun cambio di logica/layout.
    try{ chat.scrollTop = chat.scrollHeight; }catch(e){}
    try{
        if(!el) return;
        const y = el.getBoundingClientRect().top + window.scrollY - 84;
        window.scrollTo({top: y, behavior: 'smooth'});
    }catch(e){}
}
function addMessage(text, isUser){
    const div = document.createElement('div');
    div.className = 'flex gap-3 ' + (isUser ? 'justify-end' : '');
    if(isUser){
        div.innerHTML = `<div class="bg-gradient-to-r from-violet-600 to-indigo-600 text-white rounded-2xl rounded-tr-sm p-4 text-sm chat-bubble">${escapeHtml(text)}</div><div class="w-8 h-8 bg-slate-600 rounded-full flex items-center justify-center flex-shrink-0">🧑</div>`;
    } else {
        let html = escapeHtml(text).replace(/\*\*(.*?)\*\*/g, '<b>$1</b>').replace(/\n/g,'<br>');
        div.innerHTML = `<div class="w-8 h-8 bg-violet-600 rounded-full flex items-center justify-center flex-shrink-0">🤖</div><div class="bg-slate-800 border border-slate-700 rounded-2xl rounded-tl-sm p-4 text-sm text-slate-200 chat-bubble">${html}</div>`;
    }
    chat.appendChild(div); mostraRisposta(div); return div;
}
function escapeHtml(t){ const d=document.createElement('div'); d.textContent=t; return d.innerHTML; }
function clearChat(){ chat.innerHTML = ''; addMessage('Chat pulita! Guarda gli esempi sopra per ricominciare.', false); document.getElementById('examplesOnOpen')?.classList.remove('hidden'); try{ window.scrollTo({top: 0, behavior: 'smooth'}); }catch(e){} }
function openHelpModal(){ document.getElementById('helpModal').classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeHelpModal(){ document.getElementById('helpModal').classList.add('hidden'); document.body.style.overflow=''; }
function renderClearTable(dati){
    if(!dati || dati.length===0) return '<div class="p-4 text-center text-slate-500">Nessun dato</div>';
    const labelMap = {'id':'ID','cliente':'Cliente','ragione_sociale':'Cliente','tecnico':'Tecnico','nome':'Tecnico','servizio':'Servizio','nome_servizio':'Servizio','tipo':'Tipo','data_intervento':'Data Intervento','data_chiusura':'Data Chiusura','risolto':'Stato','da_fatturare':'Fatturazione','costo':'Costo €','ore_da_fatturare':'Ore','codice':'Codice','descrizione':'Descrizione','matricola':'Matricola','marca':'Marca','modello':'Modello','citta':'Città','telefono':'Telefono','email':'Email','partita_iva':'P.IVA','provincia':'Prov','cap':'CAP','indirizzo':'Indirizzo','listino':'Listino €','um':'UM','iva':'IVA %','margine':'Margine €','tot_interventi':'N° Int','tot_asset':'N° Asset','tot':'Tot','aperti':'Aperti','chiusi':'Chiusi','costo':'Costo','ore':'Ore','garanzia':'Garanzia','data_installazione':'Install','data_revisione':'Revisione','appuntamento':'Appunt','link':'Link'};
    let keys = Object.keys(dati[0]).filter(k=>k!=='cliente_id');
    const ordinePref = ['id','cliente','citta','provincia','tecnico','servizio','tipo','data_intervento','data_chiusura','risolto','da_fatturare','costo','ore_da_fatturare','codice','descrizione','matricola','marca','modello','garanzia','telefono','email','partita_iva','listino','margine','tot_interventi','tot_asset'];
    keys.sort((a,b)=>{ let ia = ordinePref.indexOf(a); let ib = ordinePref.indexOf(b); if(ia===-1) ia=999; if(ib===-1) ib=999; return ia-ib; });
    function formatVal(k,v){
        if(v===null || v===undefined) return '<span class="text-slate-400">-</span>';
        v = String(v);
        if(k==='risolto'){ return v==='1' || v.toLowerCase().includes('chiuso') ? '<span class="inline-flex bg-emerald-100 text-emerald-800 border border-emerald-200 text-xs font-bold px-2.5 py-1 rounded-full">✅ Chiuso</span>' : '<span class="inline-flex bg-amber-100 text-amber-800 border border-amber-200 text-xs font-bold px-2.5 py-1 rounded-full">🟡 Aperto</span>'; }
        if(k==='da_fatturare'){ return v==='1' || v.toLowerCase().includes('sì') || v.toLowerCase().includes('si') ? '<span class="inline-flex bg-blue-100 text-blue-800 border border-blue-200 text-xs font-bold px-2 py-1 rounded-full">💰 Sì</span>' : '<span class="text-slate-400 text-xs">No</span>'; }
        if(k==='appuntamento'){ return v==='1' ? '<span class="inline-flex bg-violet-100 text-violet-800 border border-violet-200 text-xs font-bold px-2 py-1 rounded-full">📅 Sì</span>' : '<span class="text-slate-400 text-xs">No</span>'; }
        if(k.includes('data_') || k==='garanzia' || k==='created_at' || k==='updated_at'){ return `<span class="font-mono text-xs font-semibold text-slate-700">${escapeHtml(v)}</span>`; }
        if(k==='costo' || k==='listino' || k==='margine'){ const num = parseFloat(v); if(!isNaN(num)) return `<span class="font-bold text-slate-900">€${num.toFixed(2)}</span>`; }
        if(k==='id'){ return `<span class="inline-flex bg-slate-900 text-white text-xs font-black px-2 py-1 rounded">#${escapeHtml(v)}</span>`; }
        if(k==='cliente' || k==='ragione_sociale'){ return `<span class="font-bold text-blue-800">${escapeHtml(v)}</span>`; }
        if(k==='tecnico'){ return `<span class="font-semibold text-violet-800">${escapeHtml(v)}</span>`; }
        if(k==='servizio'){ return `<span class="inline-flex bg-cyan-50 text-cyan-800 border border-cyan-200 text-xs font-bold px-2 py-1 rounded-full">${escapeHtml(v)}</span>`; }
        return escapeHtml(v);
    }
    let html = `<div class="bg-gradient-to-r from-slate-900 to-slate-800 text-white px-5 py-3 flex justify-between items-center"><div class="font-bold text-sm">📋 Risultati: ${dati.length} ${dati.length===1?'riga':'righe'}</div><div class="text-[11px] text-slate-300">Tabelle chiare - bianco / nero</div></div>`;
    html += '<div class="overflow-auto"><table class="w-full text-sm text-left border-collapse"><thead><tr class="bg-slate-100 border-b-2 border-slate-900">';
    keys.forEach(k=>{ const label = labelMap[k] || k.replace(/_/g,' ').replace(/\b\w/g,l=>l.toUpperCase()); html += `<th class="px-4 py-3 text-xs font-black uppercase tracking-wider text-slate-900 border-r border-slate-200 last:border-0" style="color:#0f172a !important;">${label}</th>`; });
    html += '</tr></thead><tbody>';
    dati.forEach((row, idx)=>{ const bg = idx%2===0 ? 'bg-white' : 'bg-slate-50'; html += `<tr class="${bg} border-b border-slate-200 hover:bg-blue-50 transition-colors">`; keys.forEach(k=>{ html += `<td class="px-4 py-3 text-sm text-slate-800 border-r border-slate-100 last:border-0" style="color:#1e293b !important;">${formatVal(k, row[k])}</td>`; }); html += '</tr>'; });
    html += '</tbody></table></div>';
    html += '<div class="bg-slate-50 border-t border-slate-200 px-4 py-2 text-[11px] text-slate-600 text-center">✅ Legenda: <span class="inline-flex bg-emerald-100 text-emerald-800 px-2 py-0.5 rounded-full text-[10px]">Chiuso</span> <span class="inline-flex bg-amber-100 text-amber-800 px-2 py-0.5 rounded-full text-[10px]">Aperto</span> <span class="inline-flex bg-blue-100 text-blue-800 px-2 py-0.5 rounded-full text-[10px]">Da fatturare</span> <span class="inline-flex bg-violet-100 text-violet-800 px-2 py-0.5 rounded-full text-[10px]">Appuntamento</span></div>';
    return html;
}
async function send(){
    const domanda = input.value.trim(); if(!domanda) return;
    addMessage(domanda, true); input.value='';
    const typing = addMessage('Analizzo TUTTO il DB con filtri estesi...', false);
    typing.querySelector('.chat-bubble').classList.add('typing');
    try{
        const form = new FormData(); form.append('domanda', domanda);
        const res = await fetch('chatbox.php', { method:'POST', body:form });
        // FIX: gestisci risposta vuota o non-JSON (cliente inesistente)
        const text = await res.text();
        if(!text || text.trim()===''){
            throw new Error('Risposta vuota dal server');
        }
        let data;
        try{
            data = JSON.parse(text);
        } catch(jsonErr){
            console.error('JSON parse error, raw:', text);
            throw new Error('Errore formato risposta: ' + text.substring(0,200));
        }
        typing.remove();
        if(data.tipo==='help'){ openHelpModal(); addMessage('Guida Help aperta con 80+ esempi!', false); return; }
        // Nascondi esempi PRIMA di scorrere: altrimenti il layout si sposta dopo lo scroll e la risposta resta fuori vista.
        document.getElementById('examplesOnOpen')?.classList.add('hidden');
        const rispostaEl = addMessage(data.risposta, false);
        if(data.dati && data.dati.length>0){
            const html = renderClearTable(data.dati);
            const div = document.createElement('div'); div.className='flex gap-3';
            div.innerHTML = `<div class="w-8 h-8 flex-shrink-0"></div><div class="bg-white border-2 border-slate-200 rounded-2xl shadow-xl p-0 overflow-hidden" style="max-width:96%; width:100%">${html}</div>`;
            chat.appendChild(div);
            // Mostra l'INIZIO della risposta, non la fine della tabella: così non serve scrollare in alto.
            requestAnimationFrame(()=>{ mostraRisposta(rispostaEl); });
        }
    } catch(e){ typing.remove(); addMessage('Errore: '+e.message, false); }
}
document.addEventListener('keydown', e=>{ if(e.key==='Escape') closeHelpModal(); });
document.getElementById('helpModal')?.addEventListener('click', e=>{ if(e.target.id==='helpModal') closeHelpModal(); });
</script>
</body>
</html>

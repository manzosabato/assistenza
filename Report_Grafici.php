<?php
declare(strict_types=1);
session_start();

// SICUREZZA SERVER-SIDE: se non sei loggato, non eseguire niente e torna a login.php
// Stesso controllo di configurazione.php, calendario.php, clienti.php, report_dashboard.php.
// Deve stare PRIMA di qualsiasi connessione DB, query o output, altrimenti
// chiunque aprirebbe Report_Grafici.php diretto vedrebbe i dati senza login.
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php?redirect=Report_Grafici.php');
    exit;
}
 
/**
 * esporta_excel.php - VERSIONE DEFINITIVA CON LEGENDE NERE IN STAMPA + TUTTO CENTRATO
 * - Filtro Cliente + Periodo Europeo GG/MM/AAAA
 * - Quando non selezioni periodo mostra sempre primo e ultimo intervento (senza riquadri)
 * - Min/Max evidenti, Info chiara strutturata centrata, Stampa pulita senza "Filtro Cliente + Periodo"
 * - FIX RICHIESTO: nelle stampe legende nere e ben leggibili (nero bold su bianco)
 */

/*$dbPath = __DIR__ . '/assistenza.db';*/
require 'db.php';
require __DIR__ . '/presenza.php';
if (!file_exists($dbPath)) die("Database non trovato in: $dbPath");
try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("PRAGMA encoding = 'UTF-8'");
} catch (Exception $e) { die("Errore DB: ".$e->getMessage()); }

function clean_val($val){ if(is_string($val)){ if(!mb_check_encoding($val,'UTF-8')) $val=mb_convert_encoding($val,'UTF-8','ISO-8859-1'); $val=str_replace(["\r","\n"],' ',$val);} return $val; }
function parseDataEuropea($input){
    $input = trim($input);
    if($input==='') return null;
    if(preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $input, $m)){
        if(checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return $m[1].'-'.$m[2].'-'.$m[3];
        return null;
    }
    if(preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $input, $m)){
        $gg=str_pad($m[1],2,'0',STR_PAD_LEFT); $mm=str_pad($m[2],2,'0',STR_PAD_LEFT); $aaaa=$m[3];
        if(checkdate((int)$mm, (int)$gg, (int)$aaaa)) return $aaaa.'-'.$mm.'-'.$gg;
        return null;
    }
    return null;
}
function formatDataEuropea($iso, $conOrario=false){
    if(empty($iso)) return 'N/D';
    try{ $dt=new DateTime($iso); return $conOrario ? $dt->format('d/m/Y H:i') : $dt->format('d/m/Y'); }catch(Exception $e){ return $iso; }
}
function calcola_secondi_lavorativi($a,$b){
    if(empty($a)||empty($b)) return 0;
    try{ $s=new DateTime($a); $e=new DateTime($b);}catch(Exception $ex){return 0;}
    if($e<=$s) return 0;
    $tot=0; $g=clone $s; $g->setTime(0,0,0); $fg=clone $e; $fg->setTime(0,0,0);
    $fasce=[[9,0,13,0],[15,0,19,0]];
    while($g<=$fg){ $dow=(int)$g->format('N'); if($dow>=1&&$dow<=5){ foreach($fasce as $f){ $iF=clone $g; $iF->setTime($f[0],$f[1],0); $fF=clone $g; $fF->setTime($f[2],$f[3],0); $oI=$s>$iF?$s:$iF; $oF=$e<$fF?$e:$fF; if($oF>$oI) $tot+=$oF->getTimestamp()-$oI->getTimestamp(); } } $g->modify('+1 day'); }
    return $tot;
}
function calcola_ore_lavorative($a,$b){ return calcola_secondi_lavorativi($a,$b)/3600.0; }
function format_ore_lavorative($ore){
    if($ore===null||$ore==='') return ['short'=>'N/D','long'=>'N/D'];
    $ore=(float)$ore; if($ore<0.01) return ['short'=>'0h lav.','long'=>'meno di 1 min'];
    $tm=(int)round($ore*60); $g=intdiv($tm,480); $r=$tm%480; $h=intdiv($r,60); $m=$r%60;
    $sh=[]; if($g>0)$sh[]=$g.'g'; if($h>0)$sh[]=$h.'h'; if($m>0&&$g==0)$sh[]=$m.'m'; if(empty($sh))$sh[]='0h';
    $lg=[]; if($g>0)$lg[]=$g.' '.($g==1?'giorno lav.':'giorni lav.'); if($h>0)$lg[]=$h.' '.($h==1?'ora lav.':'ore lav.'); if($m>0&&$g==0)$lg[]=$m.' min'; if(empty($lg))$lg[]='meno di 1 min';
    return ['short'=>implode(' ',$sh).' lav.','long'=>implode(', ',$lg)];
}

$data_da_raw = trim($_GET['data_da'] ?? '');
$data_a_raw = trim($_GET['data_a'] ?? '');
$data_da_iso = parseDataEuropea($data_da_raw);
$data_a_iso = parseDataEuropea($data_a_raw);
$cliente_id_raw = trim($_GET['cliente_id'] ?? '');
$cliente_id = ($cliente_id_raw !== '' && ctype_digit($cliente_id_raw)) ? (int)$cliente_id_raw : null;

// ESCLUSIONE / INCLUSIONE SERVIZI - FIX WARNING $filtro_mode - DEFAULT 1,22 ESCLUSI MA INCLUDIBILI
$filtro_mode = $_GET['filtro_mode'] ?? 'exclude';
if($filtro_mode !== 'include') $filtro_mode = 'exclude';

$exclude_servizi = $_GET['exclude_servizi'] ?? null;
$include_servizi = $_GET['include_servizi'] ?? [];
if (!is_array($include_servizi)) $include_servizi = [$include_servizi];
$include_servizi = array_values(array_filter(array_map('intval', $include_servizi), fn($v)=>$v>0));

if($exclude_servizi === null && $filtro_mode==='exclude' && empty($include_servizi)){
    $exclude_servizi = []; // NESSUN DEFAULT - LIBERO DI SELEZIONARE
}
if (!is_array($exclude_servizi) && $exclude_servizi!==null) $exclude_servizi = [$exclude_servizi];
if(is_array($exclude_servizi)) $exclude_servizi = array_values(array_filter(array_map('intval', $exclude_servizi), fn($v)=>$v>0));
else $exclude_servizi = [];

$servizi_lista = [];
try {
    $servizi_lista = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll(PDO::FETCH_ASSOC);
} catch(Exception $e){ $servizi_lista = []; }
if(empty($servizi_lista)){
    try{
        $tmp = $pdo->query("SELECT DISTINCT servizio_id FROM interventi WHERE servizio_id IS NOT NULL AND servizio_id != 0 ORDER BY servizio_id")->fetchAll(PDO::FETCH_ASSOC);
        foreach($tmp as $r){
            $sid = $r['servizio_id'];
            $nome = "Servizio #$sid";
            try{
                $q = $pdo->prepare("SELECT nome_servizio FROM servizi WHERE id=:id");
                $q->execute([':id'=>$sid]);
                $n = $q->fetchColumn();
                if($n) $nome = $n;
            }catch(Exception $e){}
            $servizi_lista[] = ['id'=>$sid, 'nome_servizio'=>$nome];
        }
    }catch(Exception $e){}
}
if(empty($servizi_lista)){
    $servizi_lista = [
        ['id'=>1,'nome_servizio'=>'Assistenza Software (fallback)'],
        ['id'=>2,'nome_servizio'=>'Manutenzione Hardware (fallback)'],
        ['id'=>3,'nome_servizio'=>'Configurazione Rete (fallback)']
    ];
}


$filtroWhere = ''; $filtroParams = [];
if($data_da_iso){ $filtroWhere .= " AND date(i.data_intervento) >= date(:data_da) "; $filtroParams[':data_da']=$data_da_iso; }
if($data_a_iso){ $filtroWhere .= " AND date(i.data_intervento) <= date(:data_a) "; $filtroParams[':data_a']=$data_a_iso; }
if($cliente_id){ $filtroWhere .= " AND i.cliente_id = :cliente_id "; $filtroParams[':cliente_id']=$cliente_id; }
if($filtro_mode==='include' && !empty($include_servizi)){
    $phs=[]; foreach($include_servizi as $idx=>$sid){ $k=":in_srv_$idx"; $phs[]=$k; $filtroParams[$k]=$sid; }
    $filtroWhere .= " AND i.servizio_id IN (".implode(',', $phs).") ";
} elseif(!empty($exclude_servizi)){
    $phs=[]; foreach($exclude_servizi as $idx=>$sid){ $k=":ex_srv_$idx"; $phs[]=$k; $filtroParams[$k]=$sid; }
    $filtroWhere .= " AND (i.servizio_id IS NULL OR i.servizio_id NOT IN (".implode(',', $phs).")) ";
}
$periodoAttivo = ($data_da_iso!==null || $data_a_iso!==null || $cliente_id!==null || !empty($exclude_servizi) || !empty($include_servizi));

// TESTATA STAMPA SERVIZI ESCLUSI / INCLUSI
$testataServiziEsclusi = "";
$serviziEsclusiNomi = [];
$serviziInclusiNomi = [];
try{
    $mapServizi = [];
    foreach($servizi_lista as $s){ $mapServizi[(int)$s['id']] = $s['nome_servizio']; }
    if(!empty($exclude_servizi)){
        foreach($exclude_servizi as $eid){
            $nome = $mapServizi[$eid] ?? "Servizio #$eid";
            $serviziEsclusiNomi[] = $nome." (#$eid)";
        }
        $testataServiziEsclusi = "🚫 Esclusi: ".implode(', ', $serviziEsclusiNomi);
    }
    if(!empty($include_servizi)){
        foreach($include_servizi as $iid){
            $nome = $mapServizi[$iid] ?? "Servizio #$iid";
            $serviziInclusiNomi[] = $nome." (#$iid)";
        }
        $testataServiziEsclusi = "✅ Solo inclusi: ".implode(', ', $serviziInclusiNomi);
    }
}catch(Exception $e){ $testataServiziEsclusi=""; }

$listaClienti = [];
try{
    $qCli = $pdo->query("SELECT id, ragione_sociale FROM clienti WHERE ragione_sociale IS NOT NULL AND ragione_sociale != '' ORDER BY ragione_sociale ASC");
    while($r=$qCli->fetch(PDO::FETCH_ASSOC)){
        $listaClienti[] = ['id'=>(int)$r['id'], 'ragione_sociale'=>clean_val($r['ragione_sociale'])];
    }
}catch(Exception $e){}

$clienteSelezionatoNome = null;
if($cliente_id){
    foreach($listaClienti as $c){ if($c['id']===$cliente_id){ $clienteSelezionatoNome=$c['ragione_sociale']; break; } }
    if(!$clienteSelezionatoNome){
        try{ $qN=$pdo->prepare("SELECT ragione_sociale FROM clienti WHERE id=:id"); $qN->execute([':id'=>$cliente_id]); $clienteSelezionatoNome=clean_val($qN->fetchColumn() ?: "Cliente $cliente_id"); }catch(Exception $e){ $clienteSelezionatoNome="Cliente $cliente_id"; }
    }
}

try{
    $qBounds = $pdo->query("SELECT MIN(date(data_intervento)) as prima_data, MAX(date(data_intervento)) as ultima_data, MIN(data_intervento) as prima_dt, MAX(data_intervento) as ultima_dt FROM interventi WHERE data_intervento IS NOT NULL AND date(data_intervento) != ''");
    $bounds = $qBounds->fetch(PDO::FETCH_ASSOC);
    $primaIso = $bounds['prima_data'] ?? null; $ultimaIso = $bounds['ultima_data'] ?? null;
    $primaDtIso = $bounds['prima_dt'] ?? null; $ultimaDtIso = $bounds['ultima_dt'] ?? null;
    $primaEuro = $primaIso ? formatDataEuropea($primaIso) : 'N/D';
    $ultimaEuro = $ultimaIso ? formatDataEuropea($ultimaIso) : 'N/D';
    $primaEuroFull = $primaDtIso ? formatDataEuropea($primaDtIso, true) : $primaEuro;
    $ultimaEuroFull = $ultimaDtIso ? formatDataEuropea($ultimaDtIso, true) : $ultimaEuro;
}catch(Exception $e){ $primaIso=null; $ultimaIso=null; $primaEuro='N/D'; $ultimaEuro='N/D'; $primaEuroFull='N/D'; $ultimaEuroFull='N/D'; }

$primaFiltroEuro = $primaEuro; $ultimaFiltroEuro = $ultimaEuro;
$primaFiltroFull = $primaEuroFull; $ultimaFiltroFull = $ultimaEuroFull;
if($periodoAttivo){
    try{
        $sqlBoundsF = "SELECT MIN(date(i.data_intervento)) as prima_data, MAX(date(i.data_intervento)) as ultima_data, MIN(i.data_intervento) as prima_dt, MAX(i.data_intervento) as ultima_dt FROM interventi i WHERE 1=1 $filtroWhere";
        $stmtB = $pdo->prepare($sqlBoundsF); $stmtB->execute($filtroParams);
        $bf = $stmtB->fetch(PDO::FETCH_ASSOC);
        if($bf && $bf['prima_data']){
            $primaFiltroEuro = formatDataEuropea($bf['prima_data']);
            $ultimaFiltroEuro = formatDataEuropea($bf['ultima_data']);
            $primaFiltroFull = formatDataEuropea($bf['prima_dt'], true);
            $ultimaFiltroFull = formatDataEuropea($bf['ultima_dt'], true);
        }
    }catch(Exception $e){}
}

$data_da_euro = $data_da_iso ? formatDataEuropea($data_da_iso) : $data_da_raw;
$data_a_euro = $data_a_iso ? formatDataEuropea($data_a_iso) : $data_a_raw;

if($periodoAttivo){
    $parti = [];
    if($data_da_iso || $data_a_iso){ $parti[] = "Dal ".($data_da_iso?formatDataEuropea($data_da_iso):$primaFiltroEuro)." al ".($data_a_iso?formatDataEuropea($data_a_iso):$ultimaFiltroEuro); }
    if($clienteSelezionatoNome){ $parti[] = $clienteSelezionatoNome; }
    $periodoLabelEuro = !empty($parti) ? implode(" - ", $parti) : "Filtro attivo";
    $periodoLabelStampa = $periodoLabelEuro;
}else{
    $periodoLabelEuro = ($primaIso && $ultimaIso) ? "Dal $primaEuro al $ultimaEuro" : "Intero database";
    $periodoLabelStampa = $periodoLabelEuro;
}

try{ $qCount=$pdo->prepare("SELECT COUNT(*) FROM interventi i WHERE 1=1 $filtroWhere"); $qCount->execute($filtroParams); $totInterventiPeriodo=(int)$qCount->fetchColumn(); }catch(Exception $e){ $totInterventiPeriodo=0; }

$chiusiTecnico=[]; $perTipo=[]; $perCliente=[]; $perServizio=[]; $tempiServizio=[]; $tempiTecnico=[]; $tempiTipo=[];
$kpiTempo=['campione'=>0,'avg_ore'=>0,'avg_giorni_lav'=>0,'min_ore'=>0,'max_ore'=>0,'totale_ore'=>0,'avg_fmt'=>['short'=>'N/D','long'=>'N/D'],'min_fmt'=>['short'=>'N/D','long'=>'N/D'],'max_fmt'=>['short'=>'N/D','long'=>'N/D'],'min_row'=>null,'max_row'=>null];

try{
    $sql="SELECT COALESCE(t.nome,'N/D') AS tecnico, COUNT(i.id) AS c FROM interventi i LEFT JOIN tecnici t ON i.tecnico_id=t.id WHERE i.risolto=1 $filtroWhere GROUP BY t.nome ORDER BY c DESC";
    $stmt=$pdo->prepare($sql); $stmt->execute($filtroParams);
    while($r=$stmt->fetch(PDO::FETCH_ASSOC)) $chiusiTecnico[]=['tecnico'=>clean_val($r['tecnico']), 'interventi_chiusi'=>(int)$r['c']];
    $sql="SELECT COALESCE(tp.tipo,'N/D') AS tipo_intervento, COUNT(i.id) AS tot FROM interventi i LEFT JOIN tipi_intervento tp ON i.tipo_id=tp.id WHERE 1=1 $filtroWhere GROUP BY tp.tipo ORDER BY tot DESC";
    $stmt=$pdo->prepare($sql); $stmt->execute($filtroParams);
    while($r=$stmt->fetch(PDO::FETCH_ASSOC)) $perTipo[]=['tipo_intervento'=>clean_val($r['tipo_intervento']), 'totale_interventi'=>(int)$r['tot']];
    $sql="SELECT COALESCE(c.ragione_sociale,'N/D') AS cliente, COUNT(i.id) AS tot FROM interventi i LEFT JOIN clienti c ON i.cliente_id=c.id WHERE 1=1 $filtroWhere GROUP BY c.ragione_sociale ORDER BY tot DESC";
    $stmt=$pdo->prepare($sql); $stmt->execute($filtroParams);
    while($r=$stmt->fetch(PDO::FETCH_ASSOC)) $perCliente[]=['cliente'=>clean_val($r['cliente']), 'totale_interventi'=>(int)$r['tot']];
    $sql="SELECT COALESCE(s.nome_servizio,'N/D') AS servizio, COUNT(i.id) AS tot, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) AS chiusi, SUM(CASE WHEN i.risolto=0 THEN 1 ELSE 0 END) AS aperti FROM interventi i LEFT JOIN servizi s ON i.servizio_id=s.id WHERE 1=1 $filtroWhere GROUP BY s.nome_servizio ORDER BY tot DESC";
    $stmt=$pdo->prepare($sql); $stmt->execute($filtroParams);
    while($r=$stmt->fetch(PDO::FETCH_ASSOC)) $perServizio[]=['servizio'=>clean_val($r['servizio']), 'totale_interventi'=>(int)$r['tot'], 'chiusi'=>(int)$r['chiusi'], 'aperti'=>(int)$r['aperti']];
    $sql="SELECT i.id,i.data_intervento,i.data_chiusura,COALESCE(s.nome_servizio,'N/D') as servizio,COALESCE(t.nome,'N/D') as tecnico,COALESCE(c.ragione_sociale,'N/D') as cliente,COALESCE(tp.tipo,'N/D') as tipo FROM interventi i LEFT JOIN servizi s ON i.servizio_id=s.id LEFT JOIN tecnici t ON i.tecnico_id=t.id LEFT JOIN clienti c ON i.cliente_id=c.id LEFT JOIN tipi_intervento tp ON i.tipo_id=tp.id WHERE i.risolto=1 AND i.data_intervento IS NOT NULL AND i.data_chiusura IS NOT NULL AND datetime(i.data_chiusura)>=datetime(i.data_intervento) $filtroWhere";
    $stmt=$pdo->prepare($sql); $stmt->execute($filtroParams);
    $accS=[];$accT=[];$accTipo=[];$totOre=0;$cnt=0;$min=null;$max=null;$minRow=null;$maxRow=null;
    while($r=$stmt->fetch(PDO::FETCH_ASSOC)){
        $ore=calcola_ore_lavorative($r['data_intervento'],$r['data_chiusura']); $totOre+=$ore; $cnt++;
        if($min===null||$ore<$min){ $min=$ore; $minRow=$r; }
        if($max===null||$ore>$max){ $max=$ore; $maxRow=$r; }
        $srv=clean_val($r['servizio']); if(!isset($accS[$srv]))$accS[$srv]=['somma'=>0,'count'=>0,'min'=>null,'max'=>null]; $accS[$srv]['somma']+=$ore;$accS[$srv]['count']++; if($accS[$srv]['min']===null||$ore<$accS[$srv]['min'])$accS[$srv]['min']=$ore; if($accS[$srv]['max']===null||$ore>$accS[$srv]['max'])$accS[$srv]['max']=$ore;
        $tec=clean_val($r['tecnico']); if(!isset($accT[$tec]))$accT[$tec]=['somma'=>0,'count'=>0,'min'=>null,'max'=>null]; $accT[$tec]['somma']+=$ore;$accT[$tec]['count']++; if($accT[$tec]['min']===null||$ore<$accT[$tec]['min'])$accT[$tec]['min']=$ore; if($accT[$tec]['max']===null||$ore>$accT[$tec]['max'])$accT[$tec]['max']=$ore;
        $tip=clean_val($r['tipo']); if(!isset($accTipo[$tip]))$accTipo[$tip]=['somma'=>0,'count'=>0,'min'=>null,'max'=>null]; $accTipo[$tip]['somma']+=$ore;$accTipo[$tip]['count']++; if($accTipo[$tip]['min']===null||$ore<$accTipo[$tip]['min'])$accTipo[$tip]['min']=$ore; if($accTipo[$tip]['max']===null||$ore>$accTipo[$tip]['max'])$accTipo[$tip]['max']=$ore;
    }
    if($cnt>0){
        $avg=$totOre/$cnt;
        $kpiTempo=['campione'=>$cnt,'avg_ore'=>round($avg,2),'avg_giorni_lav'=>round($avg/8,2),'min_ore'=>round($min,2),'max_ore'=>round($max,2),'totale_ore'=>round($totOre,2),'avg_fmt'=>format_ore_lavorative($avg),'min_fmt'=>format_ore_lavorative($min),'max_fmt'=>format_ore_lavorative($max),'min_row'=>$minRow,'max_row'=>$maxRow];
    }
    foreach($accS as $n=>$d){ $avg=$d['count']>0?$d['somma']/$d['count']:0; $fmt=format_ore_lavorative($avg); $fmtMin=format_ore_lavorative($d['min']); $fmtMax=format_ore_lavorative($d['max']); $tempiServizio[]=['servizio'=>$n,'campione'=>$d['count'],'avg_ore'=>round($avg,2),'avg_giorni_lav'=>round($avg/8,2),'avg_short'=>$fmt['short'],'avg_long'=>$fmt['long'],'min_ore'=>round($d['min'],2),'max_ore'=>round($d['max'],2),'min_short'=>$fmtMin['short'],'max_short'=>$fmtMax['short']]; }
    usort($tempiServizio,fn($a,$b)=>$b['avg_ore']<=>$a['avg_ore']);
    foreach($accT as $n=>$d){ $avg=$d['count']>0?$d['somma']/$d['count']:0; $fmt=format_ore_lavorative($avg); $fmtMin=format_ore_lavorative($d['min']); $fmtMax=format_ore_lavorative($d['max']); $tempiTecnico[]=['tecnico'=>$n,'campione'=>$d['count'],'avg_ore'=>round($avg,2),'avg_short'=>$fmt['short'],'avg_long'=>$fmt['long'],'min_short'=>$fmtMin['short'],'max_short'=>$fmtMax['short'],'min_ore'=>round($d['min'],2),'max_ore'=>round($d['max'],2)]; }
    foreach($accTipo as $n=>$d){ $avg=$d['count']>0?$d['somma']/$d['count']:0; $fmt=format_ore_lavorative($avg); $fmtMin=format_ore_lavorative($d['min']); $fmtMax=format_ore_lavorative($d['max']); $tempiTipo[]=['tipo'=>$n,'campione'=>$d['count'],'avg_ore'=>round($avg,2),'avg_short'=>$fmt['short'],'avg_long'=>$fmt['long'],'min_short'=>$fmtMin['short'],'max_short'=>$fmtMax['short'],'min_ore'=>round($d['min'],2),'max_ore'=>round($d['max'],2)]; }
}catch(Exception $e){}

if(isset($_GET['action']) && $_GET['action']==='download'){
    $filename = "esportazione_".date('Y-m-d_H-i-s').".xls";
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"$filename\"");
    echo '<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Styles><Style ss:ID="H"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#1E3A8A" ss:Pattern="Solid"/></Style><Style ss:ID="D"><Font ss:FontName="Segoe UI"/></Style></Styles><Worksheet ss:Name="riepilogo"><Table>';
    echo '<Row><Cell ss:StyleID="H"><Data ss:Type="String">Periodo</Data></Cell><Cell ss:StyleID="D"><Data ss:Type="String">'.htmlspecialchars($periodoLabelEuro).'</Data></Cell></Row>';
    echo '</Table></Worksheet></Workbook>'; exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Dashboard - Legende Nere in Stampa</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>
<script src="https://cdn.tailwindcss.com"></script>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr/dist/l10n/it.js"></script>
<style>
.print-keep-color{ -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
.flatpickr-input{ background:white !important; }
.servizi-box{background:#fffbeb !important;border:2px solid #f59e0b;border-radius:12px;padding:0;overflow:hidden;min-width:340px;max-width:520px;box-shadow:0 4px 12px rgba(0,0,0,0.3)}
.servizi-header{display:flex;justify-content:space-between;align-items:center;cursor:pointer;padding:10px 14px;background:#fef3c7;border-bottom:1px solid #fbbf24;user-select:none}
.servizi-header:hover{background:#fde68a}
.servizi-header b{font-size:12px;color:#92400e}
.toggle-icon{font-size:11px;color:#92400e;font-weight:bold;background:#fff;padding:3px 8px;border-radius:12px;border:1px solid #fbbf24}
.servizi-list{display:none;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:8px;max-height:220px;overflow-y:auto;padding:10px;background:#fff}
.servizi-list.open{display:grid}
.servizio-item{display:flex;align-items:center;gap:6px;font-size:12px;background:#ffffff !important;border:2px solid #f59e0b;border-radius:16px;padding:8px 14px;cursor:pointer;color:#000000 !important;font-weight:700 !important}
.servizio-item:hover{background:#fef3c7}.servizio-item.escluso{background:#fef2f2;border-color:#fecaca;text-decoration:line-through;opacity:.8}
.badge-esclusi{background:#ef4444;color:#fff;font-size:10px;padding:2px 6px;border-radius:10px;margin-left:6px}

@media print {
  @page { size: A4 landscape; margin: 10mm; }
  html, body { background:white !important; height:auto !important; overflow:visible !important; margin:0 !important; padding:0 !important; }
  body > *:not(#printModal) { display:none !important; }
  #printModal { display:block !important; position:static !important; background:white !important; padding:0 !important; margin:0 !important; width:100% !important; height:auto !important; overflow:visible !important; }
  #printModal > div { display:block !important; background:white !important; min-height:auto !important; height:auto !important; max-height:none !important; padding:0 !important; margin:0 !important; box-shadow:none !important; overflow:visible !important; }
  #printModal > div > div { background:white !important; box-shadow:none !important; border-radius:0 !important; max-height:none !important; height:auto !important; overflow:visible !important; }
  .no-print-toolbar { display:none !important; }
  #printModalContent, #printModalContent * { color:#000000 !important; }
  .print-slide-single{ page-break-after: avoid !important; break-after: avoid !important; height:auto !important; min-height:auto !important; margin:0 !important; padding:0 !important; background:white !important; }
  .print-slide-multi{ page-break-after: always !important; break-after: page !important; page-break-inside: avoid !important; height:auto !important; min-height:auto !important; background:white !important; }
  .print-slide-multi:last-child{ page-break-after: avoid !important; break-after: avoid !important; }
  #infoModal{ display:none !important; }
}
</style>
</head>
<body class="bg-slate-900 text-slate-100 min-h-screen p-6">
<div class="max-w-7xl mx-auto">

<div class="bg-slate-800 p-6 rounded-xl border border-slate-700 mb-6">
<div class="flex flex-col gap-4">
<div class="flex flex-col lg:flex-row justify-between gap-4">
<div class="flex items-center space-x-4">
<div class="bg-blue-600 p-3 rounded-lg">📊</div>
<div>
<h1 class="text-2xl font-bold">Dashboard Analitica</h1>
<p class="text-sm text-slate-400 text-center">Media: <b><?= htmlspecialchars($kpiTempo['avg_fmt']['short']) ?></b> | Min: <b class="text-emerald-400"><?= htmlspecialchars($kpiTempo['min_fmt']['short']) ?></b> | Max: <b class="text-red-400"><?= htmlspecialchars($kpiTempo['max_fmt']['short']) ?></b> | <?= htmlspecialchars($periodoLabelEuro) ?></p>
<p class="text-[11px] text-cyan-300 mt-1 text-center">📅 <?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?> (<?= $totInterventiPeriodo ?>) | <?= $clienteSelezionatoNome ? htmlspecialchars($clienteSelezionatoNome) : "Tutti i clienti" ?> | DB: <?= htmlspecialchars($primaEuro) ?> → <?= htmlspecialchars($ultimaEuro) ?></p>
</div>
</div>
<div class="flex gap-2 items-start">
<button onclick="openInfoModal()" class="bg-gradient-to-r from-violet-600 to-indigo-600 text-white font-bold py-2.5 px-5 rounded-lg text-sm h-[42px] shadow-lg border border-violet-500/30">ℹ️ Informazioni</button>
<button onclick="openPrintAllModal()" class="bg-gradient-to-r from-cyan-600 to-blue-600 text-white font-bold py-2.5 px-5 rounded-lg text-sm h-[42px]">🖨️ Stampa</button>
<a href="?action=download&data_da=<?= urlencode($data_da_raw) ?>&data_a=<?= urlencode($data_a_raw) ?>&cliente_id=<?= urlencode($cliente_id_raw) ?>" class="bg-emerald-600 text-white font-semibold py-2.5 px-5 rounded-lg text-sm h-[42px] flex items-center">📥 Excel</a>
</div>
</div>

<div class="flex flex-col lg:flex-row gap-4 items-start">
<form method="GET" id="filtroForm" class="flex flex-wrap gap-3 items-end bg-slate-900/60 p-4 rounded-xl border border-slate-700 flex-1">
<div class="flex flex-col"><label class="text-[10px] uppercase text-slate-400 font-bold tracking-widest mb-1 text-center">👤 Cliente</label>
<select name="cliente_id" class="bg-white border border-slate-600 text-slate-900 text-sm rounded-lg px-3 py-2.5 w-[260px] font-medium">
<option value="">👥 Tutti i clienti (<?= count($listaClienti) ?>)</option>
<?php foreach($listaClienti as $c): ?>
<option value="<?= $c['id'] ?>" <?= $cliente_id===$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['ragione_sociale']) ?></option>
<?php endforeach; ?>
</select>
</div>
<div class="flex flex-col"><label class="text-[10px] uppercase text-slate-400 font-bold tracking-widest mb-1 text-center">Data Da (gg/mm/aaaa)</label><input type="text" id="data_da" name="data_da" value="<?= htmlspecialchars($data_da_euro) ?>" placeholder="<?= htmlspecialchars($primaEuro) ?>" class="bg-white border border-slate-600 text-slate-900 text-sm rounded-lg px-3 py-2.5 w-[140px] text-center"></div>
<div class="flex flex-col"><label class="text-[10px] uppercase text-slate-400 font-bold tracking-widest mb-1 text-center">Data A (gg/mm/aaaa)</label><input type="text" id="data_a" name="data_a" value="<?= htmlspecialchars($data_a_euro) ?>" placeholder="<?= htmlspecialchars($ultimaEuro) ?>" class="bg-white border border-slate-600 text-slate-900 text-sm rounded-lg px-3 py-2.5 w-[140px] text-center"></div>
<button type="submit" class="bg-cyan-600 hover:bg-cyan-500 text-white font-bold py-2.5 px-6 rounded-lg text-sm h-[44px] shadow-md">🔍 Filtra</button>
<?php if($periodoAttivo): ?><a href="?" class="bg-slate-600 hover:bg-slate-500 text-white font-semibold py-1.5 px-3 rounded-md text-[11px] h-[32px] flex items-center border border-slate-500 ml-1" title="Azzera filtri">✕ Azzera</a><?php endif; ?>
<?php foreach($exclude_servizi as $eid):?><input type="hidden" name="exclude_servizi[]" value="<?=$eid?>"><?php endforeach;?>
</form>

<!-- BOX SERVIZI ACCOSTATO - CON POSSIBILITA' DI INCLUDERLI -->
<div class="servizi-box" id="serviziBox" style="min-width:360px">
  <div class="servizi-header" onclick="toggleServizi()">
    <b>🔧 FILTRO SERVIZI (<?=count($servizi_lista)?>) 
      <?php if($filtro_mode==='include' && !empty($include_servizi)):?><span class="badge-esclusi" style="background:#10b981"><?=count($include_servizi)?> inclusi</span>
      <?php elseif(!empty($exclude_servizi)):?><span class="badge-esclusi"><?=count($exclude_servizi)?> esclusi</span><?php endif;?>
    </b>
    <span class="toggle-icon" id="toggleIcon">mostra ▼</span>
  </div>
  <div class="servizi-list" id="listaServizi" style="display:none">
    <div style="grid-column:1/-1;display:flex;gap:6px;margin-bottom:6px">
      <label style="font-size:11px;font-weight:bold"><input type="radio" name="filtro_mode" value="exclude" <?= $filtro_mode==='exclude'?'checked':'' ?> onchange="cambiaMode('exclude')"> 🚫 Escludi selezionati</label>
      <label style="font-size:11px;font-weight:bold"><input type="radio" name="filtro_mode" value="include" <?= $filtro_mode==='include'?'checked':'' ?> onchange="cambiaMode('include')"> ✅ Includi solo selezionati</label>
    </div>
    <?php foreach($servizi_lista as $srv): 
      $isExcluded = in_array((int)$srv['id'],$exclude_servizi);
      $isIncluded = in_array((int)$srv['id'],$include_servizi);
      $checked = ($filtro_mode==='include') ? $isIncluded : $isExcluded;
    ?>
    <label class="servizio-item <?= $checked ? 'escluso' : '' ?>" style="color:#000 !important"><input type="checkbox" class="chk-serv" value="<?=$srv['id']?>" <?= $checked ? 'checked' : '' ?> onchange="aggiornaItem(this)" style="accent-color:#f59e0b"> <span style="color:#000000 !important;font-weight:700 !important;font-size:12px"><?=htmlspecialchars(clean_val($srv['nome_servizio']))?></span> <small style="color:#666 !important">#<?=$srv['id']?></small></label>
    <?php endforeach; ?>
  </div>
  <div style="padding:8px;display:flex;gap:6px;justify-content:space-between;background:#fffbeb;border-top:1px solid #fde68a;flex-wrap:wrap">
    <div style="display:flex;gap:4px">
      <button type="button" class="bg-slate-200 hover:bg-slate-300 text-black font-bold py-1.5 px-3 rounded-lg text-xs" onclick="selezionaTutti()">Tutti</button>
      <button type="button" class="bg-slate-200 hover:bg-slate-300 text-black font-bold py-1.5 px-3 rounded-lg text-xs" onclick="deselezionaTutti()">Nessuno</button>
    </div>
    <div style="display:flex;gap:4px">
      <button type="button" class="bg-amber-400 hover:bg-amber-300 text-black font-bold py-1.5 px-4 rounded-lg text-xs" onclick="applicaEsclusione()">✅ Applica</button>
      <a href="?" class="bg-red-600 text-white font-bold py-1.5 px-3 rounded-lg text-xs">Reset</a>
    </div>
  </div>
  <?php if(!empty($exclude_servizi)):?><div style="padding:6px 10px;font-size:10px;color:#dc2626;background:#fef2f2;border-top:1px solid #fecaca">🚫 Escludendo <b><?=count($exclude_servizi)?></b>: <?=htmlspecialchars(implode(',',$exclude_servizi))?></div><?php endif;?>
  <?php if(!empty($include_servizi)):?><div style="padding:6px 10px;font-size:10px;color:#065f46;background:#d1fae5;border-top:1px solid #a7f3d0">✅ Includendo solo <b><?=count($include_servizi)?></b>: <?=htmlspecialchars(implode(',',$include_servizi))?></div><?php endif;?>
</div>
</div>
<script>
let filtroMode = '<?= $filtro_mode ?>';
function cambiaMode(mode){ filtroMode = mode; }
function toggleServizi(){
  const lista=document.getElementById('listaServizi'); const icon=document.getElementById('toggleIcon');
  const isOpen=lista.classList.contains('open');
  if(isOpen){ lista.classList.remove('open'); lista.style.display='none'; icon.textContent='mostra ▼'; }
  else { lista.classList.add('open'); lista.style.display='grid'; icon.textContent='nascondi ▲'; }
}
function aggiornaItem(chk){
  const label=chk.closest('.servizio-item');
  if(chk.checked) label.classList.add('escluso'); else label.classList.remove('escluso');
  const count=document.querySelectorAll('.chk-serv:checked').length;
  let badge=document.querySelector('.badge-esclusi');
  const headerB=document.querySelector('.servizi-header b');
  if(count>0){
    if(badge) badge.textContent = (filtroMode==='include' ? count+' inclusi' : count+' esclusi');
    else { const nb=document.createElement('span'); nb.className='badge-esclusi'; if(filtroMode==='include') nb.style.background='#10b981'; nb.textContent=(filtroMode==='include' ? count+' inclusi' : count+' esclusi'); headerB.appendChild(nb); }
  } else { if(badge) badge.remove(); }
}
function selezionaTutti(){ document.querySelectorAll('.chk-serv').forEach(c=>{c.checked=true; c.closest('.servizio-item').classList.add('escluso');}); }
function deselezionaTutti(){ document.querySelectorAll('.chk-serv').forEach(c=>{c.checked=false; c.closest('.servizio-item').classList.remove('escluso');}); }
function applicaEsclusione(){
  const checks=document.querySelectorAll('.chk-serv:checked');
  const form=document.getElementById('filtroForm');
  const params=new URLSearchParams(new FormData(form));
  params.delete('exclude_servizi[]');
  params.delete('include_servizi[]');
  params.delete('filtro_mode');
  params.set('filtro_mode', filtroMode);
  if(filtroMode==='include'){
    checks.forEach(c=> params.append('include_servizi[]', c.value));
  } else {
    checks.forEach(c=> params.append('exclude_servizi[]', c.value));
  }
  location.search=params.toString();
}
document.addEventListener('DOMContentLoaded', function(){
  const lista=document.getElementById('listaServizi');
  lista.style.display='none'; lista.classList.remove('open');
  // Se ci sono già esclusi/inclusi, apri automaticamente per mostrare possibilità di includerli?
  // NO, resta chiuso come richiesto, ma badge visibile
});
</script>



<?php if($periodoAttivo): ?>
<div class="mt-3 bg-cyan-950/50 border border-cyan-800 rounded-lg px-4 py-3 text-xs text-cyan-100 text-center">🔎 <b><?= htmlspecialchars($periodoLabelEuro) ?></b> → <b><?= $totInterventiPeriodo ?></b> interventi | <?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?></div>
<?php else: ?>
<div class="mt-3 bg-gradient-to-r from-slate-900 to-cyan-950 border border-cyan-800 rounded-lg px-4 py-3 text-xs text-cyan-100 text-center">💡 <b>Intero database - Tutti i clienti</b>: <b><?= $totInterventiPeriodo ?> interventi</b> dal <b class="text-white"><?= htmlspecialchars($primaEuroFull) ?></b> al <b class="text-white"><?= htmlspecialchars($ultimaEuroFull) ?></b></div>
<?php endif; ?>
</div>
</div>

<div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
<div class="bg-gradient-to-br from-cyan-600 to-cyan-800 rounded-xl p-6 col-span-1 md:col-span-2 shadow-xl text-center">
<div class="text-xs uppercase text-cyan-100">Tempo Medio Lavorativo</div>
<div class="text-5xl font-black mt-2 text-white"><?= htmlspecialchars($kpiTempo['avg_fmt']['short']) ?></div>
<div class="text-base mt-1 text-cyan-100"><?= htmlspecialchars($kpiTempo['avg_fmt']['long']) ?> (<?= $kpiTempo['avg_ore'] ?>h)</div>
<div class="text-xs mt-3 text-cyan-200/80 text-center">Campione <?= $kpiTempo['campione'] ?> | Tot <?= $kpiTempo['totale_ore'] ?>h | <?= htmlspecialchars($periodoLabelEuro) ?></div>
</div>
<div class="bg-gradient-to-br from-emerald-600 to-emerald-800 rounded-xl p-6 shadow-xl text-center">
<div class="text-xs uppercase text-emerald-100 font-bold">⚡ Più Veloce</div>
<div class="text-4xl font-black mt-2 text-white"><?= htmlspecialchars($kpiTempo['min_fmt']['short']) ?></div>
<div class="text-sm mt-1 text-emerald-100"><?= htmlspecialchars($kpiTempo['min_fmt']['long']) ?> (<?= $kpiTempo['min_ore'] ?>h)</div>
<?php if($kpiTempo['min_row']): ?>
<div class="mt-3 bg-black/20 rounded-lg p-2 text-[11px] text-emerald-50 text-center">ID <?= $kpiTempo['min_row']['id'] ?> - <?= htmlspecialchars($kpiTempo['min_row']['cliente']) ?><br><?= formatDataEuropea($kpiTempo['min_row']['data_intervento'], true) ?> → <?= formatDataEuropea($kpiTempo['min_row']['data_chiusura'], true) ?></div>
<?php endif; ?>
</div>
<div class="bg-gradient-to-br from-red-600 to-red-800 rounded-xl p-6 shadow-xl text-center">
<div class="text-xs uppercase text-red-100 font-bold">🐌 Più Lento</div>
<div class="text-4xl font-black mt-2 text-white"><?= htmlspecialchars($kpiTempo['max_fmt']['short']) ?></div>
<div class="text-sm mt-1 text-red-100"><?= htmlspecialchars($kpiTempo['max_fmt']['long']) ?> (<?= $kpiTempo['max_ore'] ?>h)</div>
<?php if($kpiTempo['max_row']): ?>
<div class="mt-3 bg-black/20 rounded-lg p-2 text-[11px] text-red-50 text-center">ID <?= $kpiTempo['max_row']['id'] ?> - <?= htmlspecialchars($kpiTempo['max_row']['cliente']) ?><br><?= formatDataEuropea($kpiTempo['max_row']['data_intervento'], true) ?> → <?= formatDataEuropea($kpiTempo['max_row']['data_chiusura'], true) ?></div>
<?php endif; ?>
</div>
</div>

<div class="grid grid-cols-1 md:grid-cols-2 gap-6">
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('tecnici')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartTecnici','Chiusi per Tecnico')" class="bg-slate-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-semibold mb-4 text-blue-300 text-center">Chiusi per Tecnico</h2><div class="w-full h-72 flex justify-center"><canvas id="chartTecnici"></canvas></div><p class="text-[11px] text-slate-400 text-center mt-2">Quanti interventi chiusi per tecnico</p></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('tipi')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartTipi','Per Tipo')" class="bg-slate-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-semibold mb-4 text-blue-300 text-center">Per Tipo Intervento</h2><div class="w-full h-72 flex justify-center"><canvas id="chartTipi"></canvas></div><p class="text-[11px] text-slate-400 text-center mt-2">Distribuzione per tipologia</p></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('servizi')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartServizi','Per Servizio')" class="bg-slate-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-semibold mb-4 text-cyan-300 text-center">Per Servizio</h2><div class="w-full h-80 flex justify-center"><canvas id="chartServizi"></canvas></div><div id="legendaServizi" class="mt-4 text-xs grid gap-1"></div><p class="text-[11px] text-slate-400 text-center mt-2">Volume per servizio</p></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('stato')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartServiziBar','Chiusi e Aperti')" class="bg-slate-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-semibold mb-4 text-emerald-300 text-center">Chiusi e Aperti per Servizio</h2><div class="w-full h-80"><canvas id="chartServiziBar"></canvas></div><p class="text-[11px] text-slate-400 text-center mt-2">Verde chiusi, arancione aperti</p></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 col-span-1 md:col-span-2 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('clienti')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartClienti','Per Cliente')" class="bg-slate-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-semibold mb-4 text-blue-300 text-center">Per Cliente</h2><div class="w-full h-80"><canvas id="chartClienti"></canvas></div><p class="text-[11px] text-slate-400 text-center mt-2">Top clienti per interventi</p></div>
<div class="bg-slate-800 border border-cyan-700/50 rounded-xl p-6 col-span-1 md:col-span-2 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('tempi')" class="bg-cyan-800 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartTempiServizio','Tempo Medio per Servizio')" class="bg-cyan-700 hover:bg-cyan-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="font-bold mb-1 text-cyan-300 text-center">⏱️ Tempo Medio per Servizio</h2><p class="text-xs text-slate-400 text-center mb-3">Ore nette Lun-Ven 09-13 / 15-19 - Verde veloce ≤8h, Arancione lento >16h</p><div class="w-full h-[460px]"><canvas id="chartTempiServizio"></canvas></div></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('tempi')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartTempiTecnico','Tempo Medio per Tecnico')" class="bg-slate-700 hover:bg-amber-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="text-sm font-semibold mb-4 text-amber-300 text-center">Tempo Medio per Tecnico</h2><div class="w-full h-80"><canvas id="chartTempiTecnico"></canvas></div></div>
<div class="bg-slate-800 border border-slate-700 rounded-xl p-6 relative"><div class="absolute top-4 right-4 flex gap-1"><button onclick="openInfoModal('tempi')" class="bg-slate-700 hover:bg-violet-600 text-white text-[10px] py-1 px-2 rounded-full">ℹ️</button><button onclick="openSingleChartModal('chartTempiTipo','Tempo Medio per Tipo')" class="bg-slate-700 hover:bg-violet-600 text-white text-xs py-1.5 px-3 rounded-full">🖨️</button></div><h2 class="text-sm font-semibold mb-4 text-violet-300 text-center">Tempo Medio per Tipo</h2><div class="w-full h-80"><canvas id="chartTempiTipo"></canvas></div></div>
</div>
</div>

<!-- INFO CHIARA STRUTTURATA CENTRATA -->

<!-- MANUALE COMPLETO UTILIZZO REPORT - PAGINA INFORMAZIONI -->
<div id="infoModal" class="fixed inset-0 z-[9998] hidden bg-slate-950/90 backdrop-blur-md overflow-auto">
  <div class="min-h-screen p-2 md:p-6 flex justify-center items-start">
    <div class="w-full max-w-6xl bg-white rounded-[24px] shadow-[0_25px_80px_rgba(0,0,0,0.6)] overflow-hidden flex flex-col max-h-[98vh]">
      <!-- HEADER MANUALE CENTRATO -->
      <div class="sticky top-0 z-20 bg-gradient-to-r from-violet-700 via-indigo-700 to-blue-700 text-white p-6 flex justify-between items-center">
        <div class="flex items-center gap-4 w-full justify-center">
          <div class="w-14 h-14 rounded-2xl bg-white/20 flex items-center justify-center text-3xl">📘</div>
          <div class="text-center">
            <h1 class="text-3xl font-black">Manuale Report - Informazioni</h1>
            <p class="text-sm text-violet-100 mt-1">Guida completa: come funziona e cosa significa ogni elemento</p>
          </div>
        </div>
        <button onclick="closeInfoModal()" class="bg-white/20 hover:bg-white/30 text-white w-12 h-12 rounded-full flex items-center justify-center text-2xl absolute right-6">✕</button>
      </div>

      <div class="overflow-auto p-6 md:p-10 bg-slate-50 text-slate-900 space-y-10" style="color:#0f172a !important;">

        <!-- INDICE CENTRATO -->
        <div class="bg-white border-2 border-violet-200 rounded-2xl p-6 text-center">
          <h2 class="font-black text-violet-800 text-lg">📑 Indice del manuale</h2>
          <p class="text-xs text-slate-600 mt-1">Clicca su un argomento per capire subito come usarlo</p>
          <div class="mt-4 grid md:grid-cols-4 gap-2 text-[11px]">
            <div class="bg-blue-50 border rounded-lg p-2 text-center"><b>1.</b> Cos'è<br>Panoramica</div>
            <div class="bg-blue-50 border rounded-lg p-2 text-center"><b>2.</b> Filtri<br>Cliente + Date</div>
            <div class="bg-cyan-50 border rounded-lg p-2 text-center"><b>3.</b> Banner<br>Sotto i filtri</div>
            <div class="bg-cyan-50 border rounded-lg p-2 text-center"><b>4.</b> Numeri<br>Media/Min/Max</div>
            <div class="bg-emerald-50 border rounded-lg p-2 text-center"><b>5.</b> Orario<br>Lun-Ven 09-13/15-19</div>
            <div class="bg-emerald-50 border rounded-lg p-2 text-center"><b>6.</b> Grafici<br>8 grafici</div>
            <div class="bg-amber-50 border rounded-lg p-2 text-center"><b>7.</b> Pulsanti<br>Info/Stampa/Excel</div>
            <div class="bg-pink-50 border rounded-lg p-2 text-center"><b>8.</b> Stampa<br>Legende nere</div>
            <div class="bg-slate-50 border rounded-lg p-2 text-center"><b>9.</b> Date<br>GG/MM/AAAA</div>
            <div class="bg-slate-50 border rounded-lg p-2 text-center"><b>10.</b> Primo/Ultimo<br>Sempre visibili</div>
            <div class="bg-violet-50 border rounded-lg p-2 text-center"><b>11.</b> Glossario<br>Termini</div>
            <div class="bg-violet-50 border rounded-lg p-2 text-center"><b>12.</b> Workflow<br>Come usarlo</div>
          </div>
        </div>

        <!-- 1 - COS'E' -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center text-2xl mx-auto">📊</div>
          <h2 class="text-xl font-black text-slate-800 mt-3">1. Cos'è questo report</h2>
          <p class="text-sm text-slate-600 mt-2 max-w-3xl mx-auto">Dashboard analitica che legge il database <b>assistenza.db</b> e mostra in tempo reale tutti gli interventi di assistenza. Ogni volta che filtri per cliente o periodo, tutti i numeri e tutti i grafici si aggiornano automaticamente.</p>
          <div class="mt-5 grid md:grid-cols-3 gap-3 text-xs">
            <div class="bg-slate-50 border rounded-xl p-4 text-center"><b>📅 Database globale</b><br>Dal <b><?= htmlspecialchars($primaEuro) ?></b> al <b><?= htmlspecialchars($ultimaEuro) ?></b><br><span class="text-[10px] text-slate-500"><?= htmlspecialchars($primaEuroFull) ?> → <?= htmlspecialchars($ultimaEuroFull) ?></span><br><span class="text-[10px]">Intero storico</span></div>
            <div class="bg-cyan-50 border border-cyan-200 rounded-xl p-4 text-center"><b>🔎 Vista attuale</b><br><b><?= htmlspecialchars($periodoLabelEuro) ?></b><br><b><?= $totInterventiPeriodo ?> interventi</b><br><span class="text-[10px]"><?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?></span></div>
            <div class="bg-blue-50 border rounded-xl p-4 text-center"><b>👤 Cliente attuale</b><br><?= $clienteSelezionatoNome ? "<b>".htmlspecialchars($clienteSelezionatoNome)."</b>" : "Tutti i clienti<br><b>".count($listaClienti)." totali</b>" ?><br><span class="text-[10px]">Seleziona dal menu in alto</span></div>
          </div>
          <p class="text-[11px] text-slate-500 mt-3 text-center">Senza filtri vedi tutto. Con filtro vedi solo quello che ti serve.</p>
        </div>

        <!-- 2 - FILTRI -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm">
          <div class="text-center">
            <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center text-2xl mx-auto">🔍</div>
            <h2 class="text-xl font-black text-slate-800 mt-3">2. Filtri - Come scegliere cosa vedere</h2>
            <p class="text-sm text-slate-600 mt-1">In alto, dentro il riquadro scuro. Tutto centrato.</p>
          </div>

          <div class="mt-6 grid md:grid-cols-3 gap-4">
            <!-- Cliente -->
            <div class="bg-slate-50 border rounded-xl p-5 text-center">
              <div class="text-2xl">👤</div>
              <h3 class="font-bold mt-2">Filtro Cliente</h3>
              <p class="text-[11px] mt-2 text-slate-700"><b>Cos'è:</b> menu a tendina bianco con tutti i clienti del DB.</p>
              <p class="text-[11px] mt-2 text-slate-700"><b>Opzioni:</b><br>• <b>👥 Tutti i clienti (<?= count($listaClienti) ?>)</b> = vedi tutto (default)<br>• Un nome (es. Rossi SRL) = vedi solo interventi di quel cliente</p>
              <p class="text-[11px] mt-2 text-slate-700"><b>Dove:</b> etichetta <code class="bg-white border px-1 rounded">👤 Cliente</code> centrata sopra il menu.</p>
              <div class="mt-3 bg-white border rounded-lg p-2 text-[10px] text-center"><b>Larghezza:</b> 280px<br><b>Ordinamento:</b> A-Z<br><b>Combinabile:</b> sì, con periodo</div>
            </div>
            <!-- Data Da/A -->
            <div class="bg-slate-50 border rounded-xl p-5 text-center">
              <div class="text-2xl">📅</div>
              <h3 class="font-bold mt-2">Filtro Periodo Europeo</h3>
              <p class="text-[11px] mt-2 text-slate-700"><b>Cos'è:</b> due caselle bianche <b>Data Da</b> e <b>Data A</b>.</p>
              <p class="text-[11px] mt-2 text-slate-700"><b>Formato:</b> <b>GG/MM/AAAA</b> europeo.<br>Es. <code>15/01/2024</code>, <code>01/01/2024</code>.<br>Accetta anche <code>15-01-2024</code> e <code>2024-01-15</code>.</p>
              <p class="text-[11px] mt-2 text-slate-700"><b>Calendario:</b> clicchi sull'icona o scrivi a mano. Flatpickr in italiano.</p>
              <div class="mt-3 bg-white border rounded-lg p-2 text-[10px] text-center"><b>Placeholder:</b> <?= htmlspecialchars($primaEuro) ?> e <?= htmlspecialchars($ultimaEuro) ?><br>= primo e ultimo del DB globale<br><b>Vuoto:</b> = dal primo al ultimo</div>
            </div>
            <!-- Pulsanti -->
            <div class="bg-slate-50 border rounded-xl p-5 text-center">
              <div class="text-2xl">🔘</div>
              <h3 class="font-bold mt-2">Pulsanti</h3>
              <p class="text-[11px] mt-2 text-slate-700"><b>🔍 Filtra:</b> blu, applica cliente + periodo.<br><b>✕ Azzera:</b> grigio, torna a tutti i clienti + intero DB.<br><b>📥 Excel:</b> verde, scarica i dati filtrati in .xls.<br><b>ℹ️ Informazioni:</b> viola, apre questo manuale.<br><b>🖨️ Stampa:</b> cyan, stampa tutti i grafici.</p>
              <div class="mt-3 bg-white border rounded-lg p-2 text-[10px] text-center"><b>Altezza pulsanti:</b> 42-44px<br><b>Testo:</b> centrato<br><b>Combinazione:</b> cliente + periodo insieme</div>
            </div>
          </div>

          <div class="mt-6 bg-blue-50 border border-blue-200 rounded-xl p-5 text-center">
            <h3 class="font-bold text-sm">Esempi pratici combinati</h3>
            <div class="mt-3 grid md:grid-cols-2 gap-3 text-[11px] text-left">
              <div class="bg-white border rounded-lg p-3"><b>1. Solo cliente:</b> selezioni <b>Rossi SRL</b> → vedi tutti gli interventi di Rossi dal primo al ultimo di Rossi: <code><?= htmlspecialchars($primaFiltroEuro) ?> → <?= htmlspecialchars($ultimaFiltroEuro) ?></code> quando selezioni Rossi. Totale: <?= $totInterventiPeriodo ?> nel tuo filtro attuale.</div>
              <div class="bg-white border rounded-lg p-3"><b>2. Solo periodo:</b> <b>01/01/2024 → 31/01/2024</b> → vedi tutti i clienti solo di gennaio 2024. Periodo: Dal 01/01/2024 al 31/01/2024.</div>
              <div class="bg-white border rounded-lg p-3"><b>3. Cliente + Periodo:</b> <b>Rossi + Gennaio 2024</b> → solo interventi Rossi aperti a gennaio 2024. Potente per analisi cliente.</div>
              <div class="bg-white border rounded-lg p-3"><b>4. Nessun filtro:</b> Tutti i clienti + vuoto → intero DB <b><?= htmlspecialchars($primaEuro) ?> → <?= htmlspecialchars($ultimaEuro) ?></b> = <b><?= htmlspecialchars($primaEuroFull) ?> → <?= htmlspecialchars($ultimaEuroFull) ?></b> con orario.</div>
            </div>
          </div>
        </div>

        <!-- 3 - BANNER -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-cyan-100 rounded-full flex items-center justify-center text-2xl mx-auto">💡</div>
          <h2 class="text-xl font-black text-slate-800 mt-3">3. Banner sotto i filtri - Cosa ti dice</h2>
          <p class="text-sm text-slate-600 mt-1">Riga colorata sotto i filtri, sempre centrata</p>
          <div class="mt-6 grid md:grid-cols-2 gap-4">
            <div class="bg-cyan-50 border border-cyan-200 rounded-xl p-4 text-center">
              <h3 class="font-bold text-cyan-800 text-sm">Quando filtri</h3>
              <p class="text-[11px] mt-2">Mostra:<br><code>🔎 Dal 01/01/2024 al 31/01/2024 - Rossi SRL → 12 interventi | 01/01/2024 09:12 → 28/01/2024 18:30</code></p>
              <p class="text-[11px] mt-2">Significa: periodo scelto + cliente + quanti interventi trovati + primo/ultimo del filtro corrente con orario GG/MM/AAAA HH:MM.</p>
              <p class="text-[10px] mt-2 bg-white border rounded-lg p-2">Ora: <b><?= htmlspecialchars($periodoLabelEuro) ?> → <?= $totInterventiPeriodo ?></b> | <?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?></p>
            </div>
            <div class="bg-slate-900 text-white rounded-xl p-4 text-center">
              <h3 class="font-bold text-cyan-300 text-sm">Quando NON filtri</h3>
              <p class="text-[11px] mt-2">Mostra:<br><code>💡 Intero database - Tutti i clienti: 342 interventi dal 15/01/2022 09:12 al 24/09/2026 18:45</code></p>
              <p class="text-[11px] mt-2 text-cyan-100">Significa: stai vedendo tutto il DB, tutti i clienti, con primo e ultimo intervento globali con orario.</p>
              <p class="text-[10px] mt-2 bg-black/20 rounded-lg p-2">Ora: <b><?= $totInterventiPeriodo ?> interventi</b> dal <b><?= htmlspecialchars($primaEuroFull) ?></b> al <b><?= htmlspecialchars($ultimaEuroFull) ?></b></p>
            </div>
          </div>
          <p class="text-[11px] text-slate-500 mt-4 text-center">Questo banner è l'unico posto dove vedi sempre quanti interventi hai trovato. È centrato.</p>
        </div>

        <!-- 4 - HEADER E KPI -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-cyan-100 rounded-full flex items-center justify-center text-2xl mx-auto">🔢</div>
          <h2 class="text-xl font-black text-slate-800 mt-3">4. Numeri in alto - Media, Veloce, Lento</h2>
          <p class="text-sm text-slate-600 mt-1">Tre card grandi, centrate, sotto il banner</p>

          <div class="mt-6 grid md:grid-cols-3 gap-4">
            <div class="bg-gradient-to-br from-cyan-600 to-cyan-800 text-white rounded-xl p-5 text-center">
              <div class="text-xs uppercase opacity-80">Tempo Medio Lavorativo Netto</div>
              <div class="text-4xl font-black mt-1"><?= htmlspecialchars($kpiTempo['avg_fmt']['short']) ?></div>
              <div class="text-[11px] mt-2 bg-black/20 rounded-lg p-3 text-left">
                <b>Cos'è:</b> tempo medio che serve per chiudere un intervento.<br><br>
                <b>Come si calcola:</b> media delle ore lavorative nette.<br>
                <b>Campione:</b> <?= $kpiTempo['campione'] ?> interventi chiusi con data apertura e chiusura valide e chiusura ≥ apertura, su <?= $totInterventiPeriodo ?> totali del filtro.<br>
                <b>Formato:</b> <code><?= htmlspecialchars($kpiTempo['avg_fmt']['short']) ?></code> = <code><?= htmlspecialchars($kpiTempo['avg_fmt']['long']) ?></code> = <?= $kpiTempo['avg_ore'] ?> ore = <?= $kpiTempo['avg_giorni_lav'] ?> giorni lav (1 giorno lav = 8h).<br>
                <b>Totale ore:</b> <?= $kpiTempo['totale_ore'] ?>h sommate.<br>
                <b>Periodo:</b> <?= htmlspecialchars($periodoLabelEuro) ?>
              </div>
            </div>
            <div class="bg-gradient-to-br from-emerald-600 to-emerald-800 text-white rounded-xl p-5 text-center">
              <div class="text-xs uppercase font-bold">⚡ Più Veloce - MIN</div>
              <div class="text-4xl font-black mt-1"><?= htmlspecialchars($kpiTempo['min_fmt']['short']) ?></div>
              <div class="text-[11px] mt-2 bg-black/20 rounded-lg p-3 text-left">
                <b>Cos'è:</b> intervento chiuso più velocemente nel filtro.<br>
                <b>Valore:</b> <?= htmlspecialchars($kpiTempo['min_fmt']['long']) ?> (<?= $kpiTempo['min_ore'] ?>h).<br>
                <?php if($kpiTempo['min_row']): ?>
                <b>Dettaglio:</b> ID <?= $kpiTempo['min_row']['id'] ?><br>
                Cliente: <?= htmlspecialchars($kpiTempo['min_row']['cliente']) ?><br>
                Tecnico: <?= htmlspecialchars($kpiTempo['min_row']['tecnico']) ?><br>
                Aperto: <?= formatDataEuropea($kpiTempo['min_row']['data_intervento'], true) ?><br>
                Chiuso: <?= formatDataEuropea($kpiTempo['min_row']['data_chiusura'], true) ?><br>
                Servizio: <?= htmlspecialchars($kpiTempo['min_row']['servizio']) ?><br>
                Tipo: <?= htmlspecialchars($kpiTempo['min_row']['tipo']) ?>
                <?php endif; ?>
              </div>
            </div>
            <div class="bg-gradient-to-br from-red-600 to-red-800 text-white rounded-xl p-5 text-center">
              <div class="text-xs uppercase font-bold">🐌 Più Lento - MAX</div>
              <div class="text-4xl font-black mt-1"><?= htmlspecialchars($kpiTempo['max_fmt']['short']) ?></div>
              <div class="text-[11px] mt-2 bg-black/20 rounded-lg p-3 text-left">
                <b>Cos'è:</b> intervento che ha richiesto più tempo.<br>
                <b>Valore:</b> <?= htmlspecialchars($kpiTempo['max_fmt']['long']) ?> (<?= $kpiTempo['max_ore'] ?>h).<br>
                <?php if($kpiTempo['max_row']): ?>
                <b>Dettaglio:</b> ID <?= $kpiTempo['max_row']['id'] ?><br>
                Cliente: <?= htmlspecialchars($kpiTempo['max_row']['cliente']) ?><br>
                Tecnico: <?= htmlspecialchars($kpiTempo['max_row']['tecnico']) ?><br>
                Aperto: <?= formatDataEuropea($kpiTempo['max_row']['data_intervento'], true) ?><br>
                Chiuso: <?= formatDataEuropea($kpiTempo['max_row']['data_chiusura'], true) ?><br>
                Servizio: <?= htmlspecialchars($kpiTempo['max_row']['servizio']) ?><br>
                Tipo: <?= htmlspecialchars($kpiTempo['max_row']['tipo']) ?>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <div class="mt-6 bg-slate-900 text-white rounded-xl p-5 text-center">
            <h3 class="font-bold text-cyan-300 text-sm">⏰ Come conto le ore lavorative (importante)</h3>
            <div class="mt-3 grid md:grid-cols-2 gap-4 text-[11px] text-left">
              <div class="bg-black/20 rounded-lg p-3">
                <b>Orario:</b> Lun-Ven 09:00-13:00 (4h) + 15:00-19:00 (4h) = <b>8h/giorno</b>.<br>
                Sab, Dom = 0h. Pausa 13-15 = 0h. Notte 19-09 = 0h.<br><br>
                <b>Esempio 1:</b> 09:10→09:40 stesso giorno = 30m.<br>
                <b>Esempio 2:</b> 12:30→15:30 a cavallo pausa = 1h (12:30-13:00=30m + 15:00-15:30=30m).<br>
                <b>Esempio 3:</b> Lun 08:00→Mar 10:30 = Lun 09-13+15-19=8h + Mar 09-10:30=1,5h = 9,5h = 1g 1h 30m.<br>
                <b>Esempio 4:</b> Ven 17:00→Lun 10:00 = Ven 17-19=2h + Lun 09-10=1h = 3h (weekend 0h).
              </div>
              <div class="bg-black/20 rounded-lg p-3">
                <b>Formato:</b> <code>1g 2h lav.</code> = 1 giorno lav (8h) + 2h = 10h nette.<br>
                <code>0g 30m lav.</code> = 30 min.<br><br>
                <b>Formula tecnica:</b> per ogni giorno Lun-Ven calcolo overlap tra [apertura,chiusura] e fasce [09-13] e [15-19]. Sommo i secondi.<br><br>
                <b>Perché:</b> misura il tempo reale di lavoro, non il tempo solare (es. weekend non conta).
              </div>
            </div>
          </div>
        </div>

        <!-- 5 - GRAFICI DETTAGLIATI -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm">
          <div class="text-center">
            <div class="w-12 h-12 bg-emerald-100 rounded-full flex items-center justify-center text-2xl mx-auto">📊</div>
            <h2 class="text-xl font-black text-slate-800 mt-3">5. Gli 8 grafici - Cosa sono</h2>
            <p class="text-sm text-slate-600 mt-1">Tutti centrati, con descrizione sotto. Tutti rispettano filtro cliente + periodo.</p>
          </div>

          <div class="mt-6 space-y-4">
            <!-- Grafico 1 -->
            <div class="border-2 border-blue-200 rounded-xl p-5 bg-blue-50/30 text-center">
              <h3 class="font-black text-blue-800">1. Chiusi per Tecnico (torta) - In alto a sinistra</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> distribuzione interventi chiusi per tecnico nel periodo filtrato. Fetta grande = più chiusure.<br><b>SQL:</b> <code>SELECT t.nome, COUNT(*) WHERE risolto=1 + filtro GROUP BY t.nome</code></div>
                <div class="bg-white border rounded-lg p-3"><b>Come leggere:</b> passa mouse su fetta → <code>Tecnico: 12 (24,5%)</code>. Somma = totale chiusi nel periodo = <?= array_sum(array_column($chiusiTecnico ?? [], 'interventi_chiusi')) ?: $kpiTempo['campione'] ?>. Colori: blu, verde, giallo, rosso, viola...</div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> vedi chi ha chiuso di più nel periodo. Se filtri per cliente Rossi, vedi chi ha chiuso più per Rossi.</div>
              </div>
            </div>
            <!-- Grafico 2 -->
            <div class="border-2 border-violet-200 rounded-xl p-5 bg-violet-50/30 text-center">
              <h3 class="font-black text-violet-800">2. Per Tipo Intervento (ciambella) - In alto a destra</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> quanti interventi per tipologia (es. Assistenza Remota, Installazione, On-site...).<br><b>SQL:</b> <code>GROUP BY tp.tipo</code></div>
                <div class="bg-white border rounded-lg p-3"><b>Come leggere:</b> fetta grande = tipo più frequente. Tooltip: <code>Tipo: 45 (32,1%)</code>. Ordinato dal più frequente.</div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> capisci che tipo di lavoro fai di più nel periodo/cliente.</div>
              </div>
            </div>
            <!-- Grafico 3 -->
            <div class="border-2 border-cyan-200 rounded-xl p-5 bg-cyan-50/30 text-center">
              <h3 class="font-black text-cyan-800">3. Per Servizio (ciambella grande + lista) - Centro sinistra</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> volume per servizio (Helpdesk, Lab, On-site, Commerciale...). Mostra totale, chiusi, aperti.<br><b>SQL:</b> <code>COUNT(*), SUM(risolto=1) as chiusi, SUM(risolto=0) as aperti GROUP BY servizio</code></div>
                <div class="bg-white border rounded-lg p-3"><b>Lista sotto:</b> es. <code>Helpdesk - 89 - 34,5% (C:70 / A:19)</code> = 89 totali, 34,5% del totale, 70 chiusi, 19 aperti. Percentuale = totale servizio / totale interventi periodo.<br><b>Tooltip:</b> <code>Helpdesk: 89 (34,5%) - Chiusi:70 Aperti:19</code></div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> vedi servizi più richiesti e quanti ancora aperti per servizio.</div>
              </div>
            </div>
            <!-- Grafico 4 -->
            <div class="border-2 border-emerald-200 rounded-xl p-5 bg-emerald-50/30 text-center">
              <h3 class="font-black text-emerald-800">4. Chiusi e Aperti per Servizio (barre impilate) - Centro destra</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> stessi dati del 3 ma a barre verticali impilate. Ogni barra = un servizio. Parte verde = chiusi, arancione = aperti.<br><b>SQL:</b> stesso del 3.</div>
                <div class="bg-white border rounded-lg p-3"><b>Come leggere:</b> barra più alta = più interventi totali per quel servizio. Verde alto = molti chiusi. Arancione alto = molti aperti.<br><b>Tooltip:</b> <code>Chiusi: 70 (78,6% del servizio)</code> + footer <code>Totale servizio: 89</code></div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> confronto immediato carico per servizio e criticità aperti.</div>
              </div>
            </div>
            <!-- Grafico 5 -->
            <div class="border-2 border-blue-200 rounded-xl p-5 bg-blue-50/30 text-center">
              <h3 class="font-black text-blue-800">5. Per Cliente (barre orizzontali) - Larga sotto</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> classifica clienti per numero interventi nel periodo. Ordinato dal più grande al più piccolo.<br><b>SQL:</b> <code>GROUP BY ragione_sociale ORDER BY COUNT DESC</code></div>
                <div class="bg-white border rounded-lg p-3"><b>Come leggere:</b> barra lunga = cliente con più interventi. Tooltip: <code>Interventi: 23 (12,3% sul totale)</code>. Se filtri per un cliente, vedi solo 1 barra: quel cliente.</div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> top clienti nel periodo. Utile per fatturazione, priorità, analisi carico.</div>
              </div>
            </div>
            <!-- Grafico 6 - IMPORTANTE -->
            <div class="border-4 border-cyan-400 rounded-xl p-5 bg-cyan-50 text-center">
              <h3 class="font-black text-cyan-800 text-sm">6. ⏱️ Tempo Medio Lavorativo per Servizio (barre orizzontali) - IMPORTANTE - Larga sotto</h3>
              <div class="mt-3 grid md:grid-cols-3 gap-3 text-[11px] text-left">
                <div class="bg-white border rounded-lg p-3"><b>Cos'è:</b> quanto tempo lavorativo netto serve in media per chiudere un intervento di ogni servizio.<br><b>Campione:</b> solo chiusi validi: <?= $kpiTempo['campione'] ?> casi su <?= $totInterventiPeriodo ?>. <b>Calcolo:</b> per servizio media ore lavorative.<br><b>SQL concettuale:</b> filtra chiusi validi + filtro cliente/periodo, raggruppa per servizio, media ore.</div>
                <div class="bg-white border rounded-lg p-3"><b>Come leggere:</b> barra orizzontale, più lunga = più lento. <b>Colore:</b> Verde ≤8h veloce, Cyan 8-16h medio, Arancione >16h lento. <b>Ordinamento:</b> dal più lento in alto → vedi subito colli di bottiglia.<br><b>Tooltip su schermo:</b> ore medie. <b>In stampa:</b> legende nere bold ben leggibili su bianco (fix tuo).</div>
                <div class="bg-white border rounded-lg p-3"><b>A cosa serve:</b> capisci quali servizi richiedono più tempo. Es. Lab 2g 3h medio vs Helpdesk 0g 4h. Utile per preventivi, organizzazione, formazione.<br><b>Attuale:</b> più lento <?= $tempiServizio[0]['servizio'] ?? 'N/D' ?> <?= $tempiServizio[0]['avg_short'] ?? '' ?>, più veloce <?= end($tempiServizio)['servizio'] ?? 'N/D' ?> <?= end($tempiServizio)['avg_short'] ?? '' ?> (nel filtro corrente).</div>
              </div>
            </div>
            <!-- Grafico 7-8 -->
            <div class="grid md:grid-cols-2 gap-4">
              <div class="border-2 border-amber-200 rounded-xl p-5 bg-amber-50/30 text-center">
                <h3 class="font-black text-amber-800">7. Tempo Medio per Tecnico (barre verticali)</h3>
                <p class="text-[11px] mt-2 text-left bg-white border rounded-lg p-3"><b>Cos'è:</b> quanto impiega ogni tecnico in media per chiudere.<br><b>Attenzione:</b> non è classifica produttività assoluta, dipende da tipo interventi assegnati (es. uno fa solo installazioni lunghe).<br><b>Come leggere:</b> barra bassa = veloce in media. Colore arancione. Tooltip: media ore.<br><b>Campione:</b> <?= $kpiTempo['campione'] ?> casi.</p>
              </div>
              <div class="border-2 border-violet-200 rounded-xl p-5 bg-violet-50/30 text-center">
                <h3 class="font-black text-violet-800">8. Tempo Medio per Tipo (barre verticali)</h3>
                <p class="text-[11px] mt-2 text-left bg-white border rounded-lg p-3"><b>Cos'è:</b> quanto tempo richiede ogni tipologia (es. Assistenza Remota vs Installazione) in media.<br><b>Come leggere:</b> barra alta = tipologia più onerosa in tempo.<br><b>A cosa serve:</b> capisci quali tipi sono più lunghi, per listini e pianificazione.</p>
              </div>
            </div>
          </div>
          <p class="text-[11px] text-slate-500 mt-4 text-center">Tutti i grafici usano Chart.js 3.9.1, responsive, mantengono proporzioni, tooltip con percentuali. In stampa legende nere bold su bianco, testo nero centrato, senza scritte tecniche tipo "Filtro Cliente + Periodo".</p>
        </div>

        <!-- 6 - PULSANTI AZIONI -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-blue-100 rounded-full flex items-center justify-center text-2xl mx-auto">🔘</div>
          <h2 class="text-xl font-black text-slate-800 mt-3">6. Pulsanti - Cosa fanno</h2>
          <div class="mt-6 grid md:grid-cols-4 gap-3 text-[11px]">
            <div class="bg-violet-50 border border-violet-200 rounded-xl p-4 text-center"><div class="text-xl">ℹ️</div><b>Informazioni</b><br>Viola in alto + piccola ℹ️ su ogni grafico. Apre questo manuale. Su grafico apre direttamente la sua sezione. Tutto centrato.</div>
            <div class="bg-cyan-50 border border-cyan-200 rounded-xl p-4 text-center"><div class="text-xl">🖨️</div><b>Stampa singolo</b><br>Su ogni grafico, in alto a destra. Apre anteprima 1 pagina del grafico con periodo e cliente. Poi Stampa/PDF.</div>
            <div class="bg-cyan-50 border border-cyan-200 rounded-xl p-4 text-center"><div class="text-xl">🖨️</div><b>Stampa tutti</b><br>Cyan in alto a destra. Copertina + 8 pagine (una per grafico). A4 orizzontale, testo nero centrato, grafici bordo nero, legende nere bold ben leggibili (fix tuo, senza scritta).</div>
            <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-center"><div class="text-xl">📥</div><b>Excel</b><br>Verde. Scarica .xls con foglio riepilogo (periodo, cliente, primo/ultimo, media/min/max) + foglio interventi filtrati con ID, apertura GG/MM/AAAA HH:MM, chiusura, ore lav nette.</div>
          </div>
        </div>

        <!-- 7 - STAMPA DETTAGLIO -->
        <div class="bg-white border-2 border-pink-200 rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-pink-100 rounded-full flex items-center justify-center text-2xl mx-auto">🖨️</div>
          <h2 class="text-xl font-black text-pink-800 mt-3">7. Stampa - Come funziona</h2>
          <p class="text-xs text-slate-600 mt-1">Tutto centrato, legende nere ben leggibili, senza scritte tecniche</p>
          <div class="mt-6 grid md:grid-cols-2 gap-4 text-[11px] text-left">
            <div class="bg-slate-50 border rounded-xl p-4"><b>Singolo grafico:</b><br>• Clicchi 🖨️ sul grafico<br>• Si apre modale con anteprima<br>• Titolo centrato nero 32px bold<br>• Sottotitolo: periodo + cliente + date primo/ultimo filtro con orario<br>• Immagine grafico: max 88%, bordo 2px nero, sfondo bianco, PNG con sfondo bianco<br>• Footer: periodo - cliente - date - GG/MM/AAAA centrato<br>• Pulsante <code>Stampa / PDF</code> → salva 1 pagina A4 landscape</div>
            <div class="bg-slate-50 border rounded-xl p-4"><b>Stampa tutti:</b><br>• Clicchi 🖨️ Stampa in alto<br>• Copertina: Dashboard Assistenza, periodo, cliente, date filtro, data stampa, media/min/max, interventi, DB globale<br>• Poi 8 pagine numerate 01-08, una per grafico, titolo + periodo + cliente + date, immagine, footer con paginazione<br>• Tutto bianco, testo nero #000 bold, bordi neri, <code>print-color-adjust: exact</code><br>• Fix legende: prima di catturare immagine, JS imposta <code>legend.labels.color=#000000 bold 13px</code> e <code>ticks.color=#000000 bold 12px</code>, cattura PNG bianco, poi ripristina colori chiari per dashboard scura.</div>
          </div>
          <div class="mt-4 bg-pink-50 border border-pink-200 rounded-xl p-3 text-center text-[11px]">Stampe pulite: solo periodo e cliente, senza scritte tipo "Filtro Cliente + Periodo" o "Intero database (filtrato)". Date europee GG/MM/AAAA con orario. Legende nere bold ben leggibili (funziona, senza scritta aggiuntiva nelle stampe su tua richiesta).</div>
        </div>

        <!-- 8 - DATE E PRIMO/ULTIMO -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-slate-100 rounded-full flex items-center justify-center text-2xl mx-auto">📅</div>
          <h2 class="text-xl font-black text-slate-800 mt-3">8. Date e Primo/Ultimo intervento</h2>
          <div class="mt-6 grid md:grid-cols-2 gap-4 text-[11px]">
            <div class="bg-slate-50 border rounded-xl p-4 text-center"><b>Formato europeo GG/MM/AAAA</b><br>Scrivi <code>15/01/2024</code> o <code>15-01-2024</code> o <code>2024-01-15</code> → viene convertito in ISO <code>2024-01-15</code> per SQL <code>date(data_intervento) BETWEEN</code>.<br><br><b>Placeholder:</b> mostra primo e ultimo del DB globale: <b><?= htmlspecialchars($primaEuro) ?></b> e <b><?= htmlspecialchars($ultimaEuro) ?></b> = <b><?= htmlspecialchars($primaEuroFull) ?> → <?= htmlspecialchars($ultimaEuroFull) ?></b>.<br><br><b>Dove vedi le date:</b> header, banner filtro, titoli grafici (ora solo "Dal ... al ..."), copertina stampa, footer stampa, placeholder input, Excel.</div>
            <div class="bg-cyan-50 border border-cyan-200 rounded-xl p-4 text-center"><b>Primo e ultimo sempre visibili (su tua richiesta)</b><br>Quando non selezioni periodo, mostro <b>Dal <?= htmlspecialchars($primaEuro) ?> al <?= htmlspecialchars($ultimaEuro) ?></b> (intero DB).<br><br><b>DB globale:</b> <code>MIN(date(data_intervento))</code> = <?= htmlspecialchars($primaEuro) ?> = <?= htmlspecialchars($primaEuroFull) ?><br><code>MAX(...)</code> = <?= htmlspecialchars($ultimaEuro) ?> = <?= htmlspecialchars($ultimaEuroFull) ?><br><br><b>Filtro corrente:</b> <code>MIN/MAX WHERE + filtro cliente/periodo</code> = <?= htmlspecialchars($primaFiltroEuro) ?> → <?= htmlspecialchars($ultimaFiltroEuro) ?> = <?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?><br><br><b>Senza riquadri:</b> hai chiesto di togliere i riquadri primo/ultimo, quindi le date restano solo in header, banner, stampe, Excel, placeholder.</div>
          </div>
        </div>

        <!-- 9 - GLOSSARIO -->
        <div class="bg-white border rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-violet-100 rounded-full flex items-center justify-center text-2xl mx-auto">📖</div>
          <h2 class="text-xl font-black text-violet-800 mt-3">9. Glossario - Cosa significa ogni campo</h2>
          <div class="mt-6 grid md:grid-cols-2 gap-3 text-[11px] text-left">
            <div class="bg-slate-50 border rounded-xl p-3"><b>data_intervento:</b> data/ora apertura intervento. Usata per filtro periodo <code>date(data_intervento) >= Da e <= A</code>. Formato DB: <code>YYYY-MM-DD HH:MM:SS</code>, mostrato GG/MM/AAAA HH:MM.<br><b>data_chiusura:</b> data/ora chiusura. Usata per calcolo tempo lavorativo. Se vuota, intervento aperto, escluso da media/min/max.<br><b>risolto:</b> 1=chiuso, 0=aperto. Chiusi per Tecnico conta solo risolto=1.</div>
            <div class="bg-slate-50 border rounded-xl p-3"><b>tecnico:</b> tabella <code>tecnici.nome</code> join <code>tecnico_id</code>. Chiusi per Tecnico e Tempo Medio per Tecnico.<br><b>servizio:</b> <code>servizi.nome_servizio</code> join <code>servizio_id</code>. Es. Helpdesk, Lab. Per Servizio e Tempo Medio per Servizio.<br><b>tipo:</b> <code>tipi_intervento.tipo</code> join <code>tipo_id</code>. Es. Remoto, Installazione.<br><b>cliente:</b> <code>clienti.ragione_sociale</code> join <code>cliente_id</code>. Filtro cliente e Per Cliente.</div>
            <div class="bg-slate-50 border rounded-xl p-3"><b>Ore lavorative nette:</b> tempo reale lavoro Lun-Ven 09-13/15-19, esclusi weekend, pausa, notte. Calcolo con overlap fasce.<br><b>Campione:</b> numero interventi chiusi validi usati per media. Es. <?= $kpiTempo['campione'] ?> su <?= $totInterventiPeriodo ?> totali nel filtro.<br><b>Totale ore:</b> <?= $kpiTempo['totale_ore'] ?>h somma ore lavorative del campione.</div>
            <div class="bg-slate-50 border rounded-xl p-3"><b>Percentuale:</b> per grafici a torta/ciambella: valore / totale *100. Es. Helpdesk 89 su 258 totali = 34,5%.<br><b>Chiusi/Aperti:</b> per servizio: chiusi = risolto=1, aperti = risolto=0. Barra impilata verde/arancione.<br><b>GG/MM/AAAA:</b> formato europeo giorno/mese/anno. Con orario GG/MM/AAAA HH:MM.</div>
          </div>
        </div>

        <!-- 10 - WORKFLOW -->
        <div class="bg-white border-2 border-violet-200 rounded-2xl p-8 shadow-sm text-center">
          <div class="w-12 h-12 bg-violet-100 rounded-full flex items-center justify-center text-2xl mx-auto">🚀</div>
          <h2 class="text-xl font-black text-violet-800 mt-3">10. Come usare il report - Workflow consigliato</h2>
          <div class="mt-6 grid md:grid-cols-4 gap-3 text-[11px]">
            <div class="bg-blue-50 border rounded-xl p-4 text-center"><b>1.</b> Apri<br>Senza filtro vedi tutto dal <?= htmlspecialchars($primaEuro) ?> al <?= htmlspecialchars($ultimaEuro) ?>. Controlla banner: <?= $totInterventiPeriodo ?> interventi.</div>
            <div class="bg-cyan-50 border rounded-xl p-4 text-center"><b>2.</b> Filtra<br>Scegli cliente (es. Rossi) e/o periodo (es. Gennaio 2024) → Filtra. Guarda banner: quanti trovati + primo/ultimo filtro.</div>
            <div class="bg-emerald-50 border rounded-xl p-4 text-center"><b>3.</b> Leggi numeri<br>Media, veloce, lento. Poi grafici: Per Servizio, Tempo Medio per Servizio (colli di bottiglia), Per Cliente, Chiusi/Aperti.</div>
            <div class="bg-amber-50 border rounded-xl p-4 text-center"><b>4.</b> Esporta<br>Stampa singolo grafico 🖨️ o tutti 🖨️ Stampa (PDF A4 landscape, legende nere ben leggibili) o scarica Excel 📥.</div>
          </div>
          <p class="text-[11px] text-slate-500 mt-4 text-center">Suggerimento: filtra prima per cliente importante, poi per ultimo mese, guarda tempo medio per servizio per capire dove perdi tempo.</p>
        </div>

        <div class="text-center pt-6 border-t-2 border-violet-200">
          <p class="text-sm font-bold text-slate-800">Manuale completo</p>
          <p class="text-xs text-slate-600 mt-1">Ogni elemento del report è spiegato sopra. Tutto centrato, date europee GG/MM/AAAA, legende nere in stampa ben leggibili senza scritta aggiuntiva su tua richiesta.</p>
          <p class="text-[11px] text-slate-500 mt-2">Report generato: <?= date('d/m/Y H:i:s') ?> - Periodo: <?= htmlspecialchars($periodoLabelEuro) ?> - Cliente: <?= $clienteSelezionatoNome ? htmlspecialchars($clienteSelezionatoNome) : "Tutti (".count($listaClienti).")" ?> - Interventi: <?= $totInterventiPeriodo ?> - DB: <?= htmlspecialchars($primaEuroFull) ?> → <?= htmlspecialchars($ultimaEuroFull) ?> - Media: <?= htmlspecialchars($kpiTempo['avg_fmt']['short']) ?> - Min: <?= htmlspecialchars($kpiTempo['min_fmt']['short']) ?> - Max: <?= htmlspecialchars($kpiTempo['max_fmt']['short']) ?></p>
          <button onclick="closeInfoModal()" class="mt-5 bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-500 hover:to-indigo-500 text-white font-black py-4 px-10 rounded-full shadow-lg">✅ Ho letto, chiudi manuale</button>
        </div>

      </div>
    </div>
  </div>
</div>

<!-- STAMPA CON LEGENDE NERE BEN LEGGIBILI - SENZA SCRITTA AGGIUNTIVA -->

<!-- STAMPA CON LEGENDE NERE BEN LEGGIBILI -->
<div id="printModal" class="fixed inset-0 z-[9999] hidden bg-slate-950/80 backdrop-blur-md overflow-auto">
  <div class="min-h-screen p-4 md:p-6 flex justify-center items-start">
    <div class="w-full max-w-6xl bg-white rounded-[20px] shadow-[0_25px_80px_rgba(0,0,0,0.5)] overflow-hidden flex flex-col">
      <div class="no-print-toolbar sticky top-0 z-20 bg-slate-900 text-white p-4 flex flex-col md:flex-row justify-between items-center gap-3 border-b border-slate-800">
        <div class="flex items-center gap-3 text-center">
          <div class="w-9 h-9 rounded-full bg-gradient-to-br from-cyan-500 to-blue-600 flex items-center justify-center text-sm font-black">P</div>
          <div class="text-center">
            <div class="font-bold text-sm"><?= htmlspecialchars($periodoLabelEuro) ?><?= $clienteSelezionatoNome ? " - ".htmlspecialchars($clienteSelezionatoNome) : "" ?></div>
            <div class="text-xs text-slate-400 text-center"><?= htmlspecialchars($primaFiltroFull) ?> → <?= htmlspecialchars($ultimaFiltroFull) ?></div>
          </div>
        </div>
        <div class="flex gap-2"><button onclick="window.print()" class="bg-gradient-to-r from-cyan-500 to-blue-500 text-slate-900 font-black py-2.5 px-5 rounded-full text-sm">🖨️ Stampa / PDF</button><button onclick="closePrintModal()" class="bg-slate-800 hover:bg-slate-700 text-white py-2.5 px-5 rounded-full text-sm border border-slate-700">✕ Chiudi</button></div>
      </div>
      <div id="printModalContent" class="bg-white overflow-visible"></div>
    </div>
  </div>
</div>

<script>
const dataTecnici = <?= json_encode($chiusiTecnico, JSON_UNESCAPED_UNICODE) ?>;
const dataTipi = <?= json_encode($perTipo, JSON_UNESCAPED_UNICODE) ?>;
const dataClienti = <?= json_encode($perCliente, JSON_UNESCAPED_UNICODE) ?>;
const dataServizi = <?= json_encode($perServizio, JSON_UNESCAPED_UNICODE) ?>;
const dataTempiServizio = <?= json_encode($tempiServizio, JSON_UNESCAPED_UNICODE) ?>;
const dataTempiTecnico = <?= json_encode($tempiTecnico, JSON_UNESCAPED_UNICODE) ?>;
const dataTempiTipo = <?= json_encode($tempiTipo, JSON_UNESCAPED_UNICODE) ?>;
const kpiAvgShort = "<?= addslashes($kpiTempo['avg_fmt']['short']) ?>";
const kpiMinShort = "<?= addslashes($kpiTempo['min_fmt']['short']) ?>";
const kpiMaxShort = "<?= addslashes($kpiTempo['max_fmt']['short']) ?>";
const kpiMinOre = "<?= $kpiTempo['min_ore'] ?>";
const kpiMaxOre = "<?= $kpiTempo['max_ore'] ?>";
const periodoLabel = "<?= addslashes($periodoLabelEuro) ?>";
const periodoStampa = "<?= addslashes($periodoLabelStampa) ?>";
const primaEuro = "<?= addslashes($primaEuro) ?>";
const ultimaEuro = "<?= addslashes($ultimaEuro) ?>";
const primaEuroFull = "<?= addslashes($primaEuroFull) ?>";
const ultimaEuroFull = "<?= addslashes($ultimaEuroFull) ?>";
const primaFiltroFull = "<?= addslashes($primaFiltroFull) ?>";
const ultimaFiltroFull = "<?= addslashes($ultimaFiltroFull) ?>";
const clienteNome = <?= json_encode($clienteSelezionatoNome ?? 'Tutti i clienti', JSON_UNESCAPED_UNICODE) ?>;
const testataServiziEsclusi = <?= json_encode($testataServiziEsclusi, JSON_UNESCAPED_UNICODE) ?>;
const serviziEsclusiLista = <?= json_encode($serviziEsclusiNomi, JSON_UNESCAPED_UNICODE) ?>;
const serviziInclusiLista = <?= json_encode($serviziInclusiNomi, JSON_UNESCAPED_UNICODE) ?>;

const chartInstances = {};

function tooltipPerc(ctx){ try{ let s=ctx.dataset.data.reduce((a,b)=>a+b,0); let v=ctx.raw; let p=s>0?((v/s)*100).toFixed(1):0; return `${ctx.label}: ${v} (${p}%)`; }catch(e){ return ctx.label+': '+ctx.raw; } }

function safeChart(id,cfg){
  const el=document.getElementById(id);
  if(!el) return;
  if(typeof Chart==='undefined'){ el.parentElement.innerHTML='<div class="text-red-400 text-xs text-center">Chart.js non caricato</div>'; return; }
  try{
    const chart = new Chart(el,cfg);
    chartInstances[id]=chart;
  }catch(e){
    el.parentElement.innerHTML='<div class="text-red-400 text-xs text-center">Errore '+id+'</div>';
  }
}

// FIX LEGENDE NERE IN STAMPA - ORA BEN LEGGIBILI
function getChartImage(id){
  const chart = chartInstances[id];
  const canvas = document.getElementById(id);
  if(!canvas) return '';
  if(!chart){
    const t=document.createElement('canvas'); t.width=canvas.width; t.height=canvas.height;
    const x=t.getContext('2d'); x.fillStyle='#ffffff'; x.fillRect(0,0,t.width,t.height); x.drawImage(canvas,0,0);
    return t.toDataURL('image/png',1.0);
  }

  // Salva colori originali
  const origLegendColor = chart.options.plugins?.legend?.labels?.color;
  const origLegendFont = chart.options.plugins?.legend?.labels?.font;
  const origXColor = chart.options.scales?.x?.ticks?.color;
  const origYColor = chart.options.scales?.y?.ticks?.color;
  const origXFont = chart.options.scales?.x?.ticks?.font;
  const origYFont = chart.options.scales?.y?.ticks?.font;

  try{
    // Imposta nero ben leggibile per stampa
    if(chart.options.plugins?.legend?.labels){
      chart.options.plugins.legend.labels.color = '#000000';
      chart.options.plugins.legend.labels.font = { size: 13, weight: 'bold', family: 'Segoe UI, Arial' };
      chart.options.plugins.legend.labels.padding = 16;
    }
    if(chart.options.scales?.x?.ticks){
      chart.options.scales.x.ticks.color = '#000000';
      chart.options.scales.x.ticks.font = { size: 12, weight: 'bold' };
    }
    if(chart.options.scales?.y?.ticks){
      chart.options.scales.y.ticks.color = '#000000';
      chart.options.scales.y.ticks.font = { size: 12, weight: 'bold' };
    }
    // Per grafici orizzontali indexAxis y, gestisci anche scales invertite
    if(chart.options.scales){
      Object.values(chart.options.scales).forEach(sc=>{
        if(sc?.ticks){
          sc.ticks.color = '#000000';
          sc.ticks.font = { size: 12, weight: 'bold' };
        }
      });
    }
    chart.update('none');
  }catch(e){}

  // Cattura immagine con sfondo bianco
  const t=document.createElement('canvas');
  t.width=canvas.width; t.height=canvas.height;
  const x=t.getContext('2d');
  x.fillStyle='#ffffff';
  x.fillRect(0,0,t.width,t.height);
  x.drawImage(canvas,0,0);
  const dataURL = t.toDataURL('image/png',1.0);

  // Ripristina colori originali per dashboard scura
  try{
    if(chart.options.plugins?.legend?.labels){
      chart.options.plugins.legend.labels.color = origLegendColor || '#cbd5e1';
      chart.options.plugins.legend.labels.font = origLegendColor ? origLegendFont : undefined;
    }
    if(chart.options.scales?.x?.ticks){
      chart.options.scales.x.ticks.color = origXColor || '#cbd5e1';
      chart.options.scales.x.ticks.font = origXFont;
    }
    if(chart.options.scales?.y?.ticks){
      chart.options.scales.y.ticks.color = origYColor || '#cbd5e1';
      chart.options.scales.y.ticks.font = origYFont;
    }
    if(chart.options.scales){
      Object.values(chart.options.scales).forEach(sc=>{
        if(sc?.ticks && origXColor){
          // ripristino generico
        }
      });
    }
    // ripristino completo
    if(origXColor && chart.options.scales?.x?.ticks) chart.options.scales.x.ticks.color = origXColor;
    if(origYColor && chart.options.scales?.y?.ticks) chart.options.scales.y.ticks.color = origYColor;
    chart.update('none');
  }catch(e){}

  return dataURL;
}

function openPrintModal(h){ document.getElementById('printModalContent').innerHTML=h; document.getElementById('printModal').classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closePrintModal(){ document.getElementById('printModal').classList.add('hidden'); document.body.style.overflow=''; }
function openInfoModal(anchor){
  document.getElementById('infoModal').classList.remove('hidden');
  document.body.style.overflow='hidden';
  if(anchor){
    setTimeout(()=>{
      const el=document.getElementById('sec-'+anchor);
      if(el) el.scrollIntoView({behavior:'smooth', block:'start'});
    },150);
  }
}
function closeInfoModal(){ document.getElementById('infoModal').classList.add('hidden'); document.body.style.overflow=''; }

function openSingleChartModal(chartId, title){
  const img=getChartImage(chartId);
  const serviziHtml = testataServiziEsclusi ? `<div style="font-size:10px; color:#dc2626 !important; font-weight:700; margin-top:8px; max-width:90%; text-align:center; word-break:break-word; border:1px dashed #fca5a5; padding:6px 10px; border-radius:8px; background:#fef2f2;">${testataServiziEsclusi}</div>` : '';
  const html=`
    <div class="print-slide-single print-keep-color bg-white">
      <div class="p-8 border-b-4 border-black flex flex-col items-center justify-center bg-white text-center">
        <h1 class="text-3xl font-black" style="color:#000 !important;">${title}</h1>
        <div class="text-xs mt-2" style="color:#000 !important; font-weight:700; text-align:center;">${periodoStampa}<br>${clienteNome !== 'Tutti i clienti' ? clienteNome : ''}<br>${primaFiltroFull} → ${ultimaFiltroFull}</div>
        ${serviziHtml}
      </div>
      <div class="p-8 flex flex-col items-center justify-center bg-white">
        <img src="${img}" style="max-width:88%; height:auto; border-radius:12px; border:2px solid #000; background:white;" />
      </div>
      <div class="p-4 text-center text-[11px] border-t-2 border-black bg-white" style="color:#000 !important; font-weight:700; text-align:center;">${periodoStampa} - ${clienteNome} - ${primaFiltroFull} → ${ultimaFiltroFull} - GG/MM/AAAA${testataServiziEsclusi ? ' - '+testataServiziEsclusi : ''}</div>
    </div>
  `;
  openPrintModal(html);
}

function openPrintAllModal(){
  const charts=[
    {id:'chartTecnici', title:'Chiusi per Tecnico'},
    {id:'chartTipi', title:'Per Tipo Intervento'},
    {id:'chartServizi', title:'Per Servizio'},
    {id:'chartServiziBar', title:'Chiusi e Aperti per Servizio'},
    {id:'chartClienti', title:'Per Cliente'},
    {id:'chartTempiServizio', title:'Tempo Medio per Servizio'},
    {id:'chartTempiTecnico', title:'Tempo Medio per Tecnico'},
    {id:'chartTempiTipo', title:'Tempo Medio per Tipo'}
  ];
  const serviziCoverHtml = testataServiziEsclusi
    ? `<div style="color:#dc2626; font-size:11px; margin-top:8px; word-break:break-word; border:1px dashed #fca5a5; padding:6px 10px; border-radius:8px; background:#fef2f2;"><b>${testataServiziEsclusi}</b></div>`
    : `<div style="color:#10b981; font-size:11px;">✅ Tutti i servizi inclusi</div>`;

  let slides=`
    <div class="print-slide-multi print-keep-color bg-white" style="display:flex; flex-direction:column; justify-content:center; align-items:center; background:white !important; color:black !important; text-align:center; padding:40px; min-height:500px; border:3px solid black;">
      <h1 style="font-size:36px; font-weight:900; color:#000 !important; margin:0; text-align:center;">Dashboard Assistenza</h1>
      <h2 style="font-size:16px; font-weight:700; color:#000 !important; margin-top:12px; text-align:center;">${periodoStampa}</h2>
      <h2 style="font-size:14px; font-weight:600; color:#000 !important; margin-top:6px; text-align:center;">${clienteNome}</h2>
      <h2 style="font-size:12px; font-weight:600; color:#000 !important; margin-top:6px; text-align:center;">${primaFiltroFull} → ${ultimaFiltroFull}</h2>
      <div style="margin-top:20px; background:white !important; padding:16px 24px; border-radius:12px; font-size:13px; color:#000 !important; border:2px solid #000; font-weight:700; display:grid; gap:6px; text-align:center;">
        <div><b>Data stampa:</b> ${new Date().toLocaleDateString('it-IT')} ${new Date().toLocaleTimeString('it-IT')}</div>
        <div><b>Media:</b> ${kpiAvgShort} | <b>Min:</b> ${kpiMinShort} | <b>Max:</b> ${kpiMaxShort}</div>
        <div><b>Interventi:</b> ${<?= $totInterventiPeriodo ?>} | <b>DB:</b> ${primaEuroFull} → ${ultimaEuroFull}</div>
        ${serviziCoverHtml}
      </div>
    </div>
  `;
  charts.forEach((c, idx)=>{
    const canvas=document.getElementById(c.id); if(!canvas) return;
    const img=getChartImage(c.id);
    const serviziSlideHtml = testataServiziEsclusi ? `<p style="font-size:9px; color:#dc2626 !important; font-weight:700; margin-top:6px; max-width:90%; text-align:center; word-break:break-word; border:1px dashed #fca5a5; padding:4px 8px; border-radius:6px; background:#fef2f2;">${testataServiziEsclusi}</p>` : '';
    slides+=`
      <div class="print-slide-multi print-keep-color bg-white">
        <div style="padding:16px 28px; border-bottom:3px solid #000; display:flex; flex-direction:column; align-items:center; background:white !important; text-align:center;">
          <div style="font-size:26px; font-weight:900; color:#000 !important;">${String(idx+1).padStart(2,'0')}</div>
          <h1 style="font-size:19px; font-weight:900; color:#000 !important; margin:6px 0 0 0; text-align:center;">${c.title}</h1>
          <p style="font-size:11px; color:#000 !important; font-weight:700; margin:4px 0 0 0; text-align:center;">${periodoStampa}<br>${clienteNome}<br>${primaFiltroFull} → ${ultimaFiltroFull}</p>
          ${serviziSlideHtml}
        </div>
        <div style="display:flex; flex-direction:column; justify-content:center; align-items:center; padding:18px 28px; background:white !important;">
          <img src="${img}" style="max-width:84%; height:auto; border-radius:12px; background:white !important; border:2px solid #000;" />
        </div>
        <div style="padding:10px 28px; display:flex; flex-direction:column; align-items:center; font-size:10px; color:#000 !important; border-top:2px solid #000; background:white !important; font-weight:700; text-align:center;">
          <span>${periodoStampa} - ${clienteNome}</span><span>Pag. ${idx+2} / ${charts.length+1}</span>
        </div>
      </div>
    `;
  });
  openPrintModal(slides);
}

document.addEventListener('keydown', e=>{ if(e.key==='Escape'){ closePrintModal(); closeInfoModal(); } });
document.getElementById('printModal')?.addEventListener('click', e=>{ if(e.target.id==='printModal') closePrintModal(); });
document.getElementById('infoModal')?.addEventListener('click', e=>{ if(e.target.id==='infoModal') closeInfoModal(); });

try{ flatpickr("#data_da", { dateFormat: "d/m/Y", locale: "it", allowInput: true }); flatpickr("#data_a", { dateFormat: "d/m/Y", locale: "it", allowInput: true }); }catch(e){}

safeChart('chartTecnici',{type:'pie',data:{labels:dataTecnici.map(i=>i.tecnico), datasets:[{data:dataTecnici.map(i=>i.interventi_chiusi), backgroundColor:['#3b82f6','#10b981','#f59e0b','#ef4444','#8b5cf6','#ec4899','#14b8a6']}]}, options:{responsive:true, maintainAspectRatio:false, plugins:{legend:{position:'bottom', labels:{color:'#cbd5e1'}}, tooltip:{callbacks:{label:tooltipPerc}}}}});
safeChart('chartTipi',{type:'doughnut',data:{labels:dataTipi.map(i=>i.tipo_intervento), datasets:[{data:dataTipi.map(i=>i.totale_interventi), backgroundColor:['#6366f1','#14b8a6','#f97316','#06b6d4','#84cc16','#eab308']}]}, options:{responsive:true, maintainAspectRatio:false, plugins:{legend:{position:'bottom', labels:{color:'#cbd5e1'}}, tooltip:{callbacks:{label:tooltipPerc}}}}});
safeChart('chartServizi',{type:'doughnut',data:{labels:dataServizi.map(i=>i.servizio), datasets:[{label:'Totale', data:dataServizi.map(i=>i.totale_interventi), backgroundColor:['#06b6d4','#8b5cf6','#f59e0b','#10b981','#ef4444','#3b82f6','#ec4899','#84cc16'], borderWidth:2, borderColor:'#1e293b'}]}, options:{responsive:true, maintainAspectRatio:false, plugins:{legend:{position:'bottom', labels:{color:'#cbd5e1'}}, tooltip:{callbacks:{label:function(ctx){ let s=ctx.dataset.data.reduce((a,b)=>a+b,0); let v=ctx.raw; let p=s>0?((v/s)*100).toFixed(1):0; return `${ctx.label}: ${v} (${p}%)`; } }}}}});
safeChart('chartServiziBar',{type:'bar',data:{labels:dataServizi.map(i=>i.servizio), datasets:[{label:'Chiusi', data:dataServizi.map(i=>i.chiusi), backgroundColor:'#10b981', borderRadius:4},{label:'Aperti', data:dataServizi.map(i=>i.aperti), backgroundColor:'#f59e0b', borderRadius:4}]}, options:{responsive:true, maintainAspectRatio:false, scales:{x:{stacked:true, ticks:{color:'#cbd5e1'}, grid:{display:false}}, y:{stacked:true, ticks:{color:'#cbd5e1'}, grid:{color:'#334155'}}}, plugins:{legend:{position:'bottom', labels:{color:'#cbd5e1'}}}}});
safeChart('chartClienti',{type:'bar',data:{labels:dataClienti.map(i=>i.cliente), datasets:[{label:'Interventi', data:dataClienti.map(i=>i.totale_interventi), backgroundColor:'#3b82f6', borderRadius:4}]}, options:{responsive:true, maintainAspectRatio:false, scales:{x:{ticks:{color:'#cbd5e1'}, grid:{display:false}}, y:{ticks:{color:'#cbd5e1'}, grid:{color:'#334155'}}}, plugins:{legend:{display:false}}}});
safeChart('chartTempiServizio',{type:'bar',data:{labels: dataTempiServizio.map(i=>i.servizio), datasets:[{label:'Ore medie', data: dataTempiServizio.map(i=>i.avg_ore), backgroundColor: dataTempiServizio.map(i=> i.avg_ore > 16 ? '#f59e0b' : i.avg_ore > 8 ? '#06b6d4' : '#10b981'), borderRadius:6}]}, options:{indexAxis:'y', responsive:true, maintainAspectRatio:false, scales:{x:{ticks:{color:'#cbd5e1', callback:v=>v+'h'}, grid:{color:'#334155'}}, y:{ticks:{color:'#cbd5e1'}, grid:{display:false}}}, plugins:{legend:{display:false}}}});
safeChart('chartTempiTecnico',{type:'bar',data:{labels:dataTempiTecnico.map(i=>i.tecnico), datasets:[{data:dataTempiTecnico.map(i=>i.avg_ore), backgroundColor:'#f59e0b', borderRadius:4}]}, options:{responsive:true, maintainAspectRatio:false, scales:{x:{ticks:{color:'#cbd5e1'}}, y:{ticks:{color:'#cbd5e1', callback:v=>v+'h'}, grid:{color:'#334155'}}}, plugins:{legend:{display:false}}}});
safeChart('chartTempiTipo',{type:'bar',data:{labels:dataTempiTipo.map(i=>i.tipo), datasets:[{data:dataTempiTipo.map(i=>i.avg_ore), backgroundColor:'#8b5cf6', borderRadius:4}]}, options:{responsive:true, maintainAspectRatio:false, scales:{x:{ticks:{color:'#cbd5e1'}}, y:{ticks:{color:'#cbd5e1', callback:v=>v+'h'}, grid:{color:'#334155'}}}, plugins:{legend:{display:false}}}});

try{ const l=document.getElementById('legendaServizi'); if(l){ let tot=dataServizi.reduce((a,b)=>a+b.totale_interventi,0); dataServizi.forEach(s=>{ let p=tot>0?((s.totale_interventi/tot)*100).toFixed(1):0; l.innerHTML+=`<div class="flex justify-between border-b border-slate-700/50 py-1"><span>${s.servizio}</span><span class="font-mono">${s.totale_interventi} - ${p}% (C:${s.chiusi} / A:${s.aperti})</span></div>`; }); } }catch(e){}
</script>
</body>
</html>

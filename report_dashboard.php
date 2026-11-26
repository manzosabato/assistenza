<?php
declare(strict_types=1);
session_start();

// SICUREZZA SERVER-SIDE: se non sei loggato, non eseguire niente e torna a login.php
// Stesso controllo di configurazione.php, calendario.php, clienti.php, form_asset.php.
// Deve stare PRIMA di require db.php e di qualsiasi query / output, altrimenti
// chiunque aprirebbe report_dashboard.php diretto vedrebbe i dati senza login.
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php?redirect=report_dashboard.php');
    exit;
}

require 'db.php';
require __DIR__ . '/presenza.php';

// FILTRI
$ordina_by = $_GET['ordina_by'] ?? 'interventi'; // DEFAULT ordina per numero interventi
$data_da   = $_GET['data_da'] ?? '';
$data_a    = $_GET['data_a'] ?? '';
$data_da_2 = $_GET['data_da_2'] ?? '';
$data_a_2  = $_GET['data_a_2'] ?? '';

// ESCLUSIONE SERVIZI
$exclude_servizi = $_GET['exclude_servizi'] ?? [];
if (!is_array($exclude_servizi)) $exclude_servizi = [$exclude_servizi];
$exclude_servizi = array_values(array_filter(array_map('intval', $exclude_servizi), fn($v)=>$v>0));

try {
    $servizi_lista = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll(PDO::FETCH_ASSOC);
} catch(Exception $e){ $servizi_lista = []; }

$order_sql = "ORDER BY ticket_totali DESC, ore_accumulate DESC"; // DEFAULT interventi
if ($ordina_by === 'ore') $order_sql = "ORDER BY ore_accumulate DESC, ticket_totali DESC";

function build_where($da, $a, $alias = ''){
    $where="1=1"; $prefix=$alias ? $alias."." : ""; $params=[];
    if(!empty($da) && !empty($a)){ $where.=" AND DATE({$prefix}data_intervento) BETWEEN :da AND :a"; $params=[':da'=>$da,':a'=>$a]; }
    elseif(!empty($da)){ $where.=" AND DATE({$prefix}data_intervento) >= :da"; $params=[':da'=>$da]; }
    elseif(!empty($a)){ $where.=" AND DATE({$prefix}data_intervento) <= :a"; $params=[':a'=>$a]; }
    return [$where,$params];
}
function build_exclude($ids,$alias=''){
    if(empty($ids)) return ["",[]];
    $col=$alias ? $alias.".servizio_id" : "servizio_id";
    $ph=[]; $pr=[];
    foreach($ids as $i=>$id){ $k=":ex_{$alias}_{$i}"; $ph[]=$k; $pr[$k]=$id; }
    $sql=" AND ({$col} IS NULL OR {$col} NOT IN (".implode(',',$ph)."))";
    return [$sql,$pr];
}

list($where_kpi,$params)=build_where($data_da,$data_a);
list($where_i,$params_i)=build_where($data_da,$data_a,'i');
list($wx_k,$px_k)=build_exclude($exclude_servizi,'');
list($wx_i,$px_i)=build_exclude($exclude_servizi,'i');
$where_kpi.=$wx_k; $params=array_merge($params,$px_k);
$where_i.=$wx_i; $params_i=array_merge($params_i,$px_i);

$kpi_2=null;
if(!empty($data_da_2)||!empty($data_a_2)){
    list($where_kpi_2,$params_2)=build_where($data_da_2,$data_a_2);
    list($wx2,$px2)=build_exclude($exclude_servizi,'');
    $where_kpi_2.=$wx2; $params_2=array_merge($params_2,$px2);
    $stmt2=$pdo->prepare("SELECT COUNT(*) as tot, SUM(CASE WHEN risolto=1 THEN 1 ELSE 0 END) as risolti, SUM(COALESCE(ore_da_fatturare,0)) as ore FROM interventi WHERE $where_kpi_2");
    $stmt2->execute($params_2); $kpi_2=$stmt2->fetch(PDO::FETCH_ASSOC);
}

$stmt=$pdo->prepare("SELECT COUNT(*) FROM interventi WHERE $where_kpi"); $stmt->execute($params); $totale_interventi=$stmt->fetchColumn();
$stmt=$pdo->prepare("SELECT COUNT(*) FROM interventi WHERE risolto=0 AND $where_kpi"); $stmt->execute($params); $aperti=$stmt->fetchColumn();
$stmt=$pdo->prepare("SELECT COUNT(*) FROM interventi WHERE risolto=2 AND $where_kpi"); $stmt->execute($params); $sospesi=$stmt->fetchColumn();
$stmt=$pdo->prepare("SELECT COUNT(*) FROM interventi WHERE risolto=1 AND $where_kpi"); $stmt->execute($params); $risolti=$stmt->fetchColumn();
$stmt=$pdo->prepare("SELECT SUM(COALESCE(ore_da_fatturare,0)) FROM interventi WHERE $where_kpi"); $stmt->execute($params); $ore_totali=$stmt->fetchColumn()??0.0;

$sql_tecnici="SELECT t.nome, COUNT(i.id) as totali, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi, SUM(CASE WHEN i.risolto=0 OR i.risolto=2 THEN 1 ELSE 0 END) as attivi, SUM(COALESCE(i.ore_da_fatturare,0)) as ore FROM tecnici t LEFT JOIN interventi i ON t.id=i.tecnico_id AND $where_i GROUP BY t.id,t.nome ORDER BY totali DESC";
$stmt=$pdo->prepare($sql_tecnici); $stmt->execute($params_i); $report_tecnici=$stmt->fetchAll();
$sql_classifica="SELECT c.id,c.ragione_sociale,c.email,c.telefono, COUNT(i.id) as ticket_totali, SUM(COALESCE(i.ore_da_fatturare,0)) as ore_accumulate, SUM(CASE WHEN i.risolto=0 THEN 1 ELSE 0 END) as ancora_aperti FROM clienti c INNER JOIN interventi i ON c.id=i.cliente_id WHERE $where_i GROUP BY c.id,c.ragione_sociale,c.email,c.telefono $order_sql";
$stmt=$pdo->prepare($sql_classifica); $stmt->execute($params_i); $classifica_clienti=$stmt->fetchAll();
$max_ore=0.001; $max_interventi=1;
foreach($classifica_clienti as $cc){ if($cc['ore_accumulate']>$max_ore) $max_ore=$cc['ore_accumulate']; if($cc['ticket_totali']>$max_interventi) $max_interventi=$cc['ticket_totali']; }

// TESTATA FILTRI PER STAMPA PROFESSIONALE
$testataFiltri = [];
if(!empty($data_da) || !empty($data_a)){
    $testataFiltri[] = "Periodo A: ".($data_da ? date('d/m/Y',strtotime($data_da)) : 'inizio')." → ".($data_a ? date('d/m/Y',strtotime($data_a)) : 'oggi');
}
if(!empty($data_da_2) || !empty($data_a_2)){
    $testataFiltri[] = "Periodo B: ".($data_da_2 ? date('d/m/Y',strtotime($data_da_2)) : 'inizio')." → ".($data_a_2 ? date('d/m/Y',strtotime($data_a_2)) : 'oggi');
}
$testataFiltri[] = "Ordinamento: ".($ordina_by==='interventi' ? 'N. Interventi' : 'Monte Ore');

$serviziEsclusiNomi = [];
$testataServiziEsclusi = "";
try{
    $mapServizi = [];
    foreach($servizi_lista as $s){ $mapServizi[(int)$s['id']] = $s['nome_servizio']; }
    if(!empty($exclude_servizi)){
        foreach($exclude_servizi as $eid){
            $nome = $mapServizi[$eid] ?? "Servizio #$eid";
            $serviziEsclusiNomi[] = $nome." (#$eid)";
        }
        $testataServiziEsclusi = "🚫 Servizi esclusi (".count($exclude_servizi)."): ".implode(', ', $serviziEsclusiNomi);
    } else {
        $testataServiziEsclusi = "✅ Tutti i servizi inclusi";
    }
}catch(Exception $e){ $testataServiziEsclusi = ""; }

$testataFiltriStr = implode(' | ', $testataFiltri);
$testataCompleta = $testataFiltriStr.($testataServiziEsclusi ? " | ".$testataServiziEsclusi : "");

?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>Report Dashboard</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}body{padding:15px;font-family:Arial,sans-serif;background:#f4f6f9;color:#333;line-height:1.4}
.container-header{background:#fff;padding:20px;border-radius:8px;box-shadow:0 4px 6px rgba(0,0,0,0.08);margin-bottom:20px;position:sticky;top:0;z-index:1000;border:1px solid #e2e8f0}
.header-top{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap}
.header-left{flex:1;min-width:300px}
.header-right{flex:1;min-width:320px;max-width:480px}
h2{margin:0 0 12px 0;color:#0056b3;font-size:20px}
.form-ordinamento{display:flex;flex-direction:column;gap:10px}
.form-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.form-ordinamento label{font-size:13px;font-weight:bold;color:#495057}
.form-ordinamento input[type=date],.form-ordinamento select{padding:6px;font-size:13px;border:1px solid #ced4da;border-radius:4px}
.btn-filtra{background:#007bff;color:#fff;border:none;padding:7px 15px;border-radius:4px;cursor:pointer;font-weight:bold}
.btn-nav{background:#6c757d;color:#fff;padding:8px 15px;border-radius:4px;text-decoration:none;font-size:13px;font-weight:bold}
.grid-kpi{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:15px;margin-top:18px}
.card-kpi{background:#f8f9fa;padding:12px;border-radius:6px;border:1px solid #dee2e6;text-align:center}
.card-kpi .valore{font-size:18px;font-weight:bold;color:#0056b3}.valore.verde{color:#28a745}.valore.arancio{color:#fd7e14}.valore.rosso{color:#dc3545}
.card-kpi label{font-size:10px;color:#666;font-weight:bold;text-transform:uppercase;display:block}
.comparison-bar{margin-top:15px;padding:10px;background:#e9ecef;border-radius:6px;font-size:12px;display:flex;justify-content:center;gap:20px;border:1px dashed #adb5bd}
.grid-report{display:grid;grid-template-columns:1fr;gap:20px}
.blocco-report{background:#fff;padding:20px;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1)}
.blocco-report h3{margin:0 0 15px 0;font-size:16px;border-bottom:2px solid #007bff;padding-bottom:8px;color:#0056b3}
.table-responsive{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse}th,td{border:1px solid #dee2e6;padding:12px;text-align:left;font-size:13px}th{background:#f8f9fa}
.bar-container{background:#e9ecef;border-radius:4px;width:100%;height:6px;margin-top:5px}.bar-fill{height:100%;border-radius:4px}
/* BOX SERVIZI ACCOSTATO - CHIUSO ALL'AVVIO */
.servizi-box{background:#fffbeb;border:2px solid #f59e0b;border-radius:10px;padding:0;overflow:hidden}
.servizi-header{display:flex;justify-content:space-between;align-items:center;cursor:pointer;padding:12px 14px;background:#fef3c7;border-bottom:1px solid #fbbf24;user-select:none}
.servizi-header:hover{background:#fde68a}
.servizi-header b{font-size:13px;color:#92400e}
.servizi-header .toggle-icon{font-size:12px;color:#92400e;font-weight:bold;background:#fff;padding:3px 8px;border-radius:12px;border:1px solid #fbbf24}
.servizi-list{display:none;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px;max-height:260px;overflow-y:auto;padding:12px;background:#fff}
.servizi-list.open{display:grid}
.servizio-item{display:flex;align-items:center;gap:8px;font-size:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:20px;padding:7px 12px;cursor:pointer;transition:.15s}
.servizio-item:hover{background:#fef3c7;border-color:#fbbf24}
.servizio-item.escluso{background:#fef2f2;border-color:#fecaca;text-decoration:line-through;opacity:.8}
.badge-esclusi{background:#ef4444;color:#fff;font-size:10px;padding:3px 8px;border-radius:12px;margin-left:8px}
.servizi-footer{padding:8px 12px;background:#fffbeb;border-top:1px solid #fde68a;font-size:11px;color:#dc2626}
<style>
@media print {
  thead{ display: table-row-group !important; } /* NON ripetere header tabella su ogni pagina */
  table{ page-break-inside:auto; }
  tr{ page-break-inside:avoid; page-break-after:auto; }

  @page { size: A4 landscape; margin: 12mm; }
  html, body { background:white !important; height:auto !important; overflow:visible !important; margin:0 !important; padding:0 !important; }
  body > *:not(#printModal) { display:none !important; }
  #printModal { display:block !important; position:static !important; background:white !important; padding:0 !important; margin:0 !important; width:100% !important; height:auto !important; overflow:visible !important; }
  #printModal > div { display:block !important; background:white !important; min-height:auto !important; height:auto !important; max-height:none !important; padding:0 !important; margin:0 !important; box-shadow:none !important; overflow:visible !important; }
  #printModalContent, #printModalContent * { color:#000 !important; -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
  .print-cover{ page-break-after: always; break-after: page; }
  .print-section{ page-break-inside:auto; }
  .print-section:last-child{ page-break-after: avoid; }
  .print-toolbar{ display:none !important; }
  .no-print{ display:none !important; }
}
#printModal{ position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.85); backdrop-filter:blur(6px); overflow:auto; display:none; }
#printModal.open{ display:block; }
.print-toolbar{ position:sticky; top:0; z-index:10; background:#0f172a; color:#fff; padding:12px 20px; display:flex; justify-content:space-between; align-items:center; border-bottom:2px solid #1e293b; }
</style>
</head><body>
<!-- MODALE STAMPA PROFESSIONALE -->
<div id="printModal">
  <div style="min-height:100vh; padding:20px; display:flex; justify-content:center; align-items:flex-start;">
    <div style="width:100%; max-width:1100px; background:#fff; border-radius:16px; overflow:hidden; box-shadow:0 25px 80px rgba(0,0,0,0.5); display:flex; flex-direction:column; max-height:96vh;">
      <div class="print-toolbar">
        <div><b style="font-size:14px;">🖨️ Anteprima Stampa Professionale</b><div style="font-size:11px; color:#94a3b8; margin-top:2px;">A4 landscape - Filtri in testata inclusi</div></div>
        <div style="display:flex; gap:8px;"><button onclick="printClean()" style="background:#06b6d4; color:#000; font-weight:900; padding:8px 18px; border-radius:999px; border:none; cursor:pointer;">🖨️ Stampa / PDF</button><button onclick="closePrintModal()" style="background:#1e293b; color:#fff; padding:8px 18px; border-radius:999px; border:1px solid #334155; cursor:pointer;">✕ Chiudi</button></div>
      </div>
      <div id="printModalContent" style="overflow:auto; background:#fff; padding:0;"></div>
    </div>
  </div>
</div>

<div class="container-header">
<div class="header-top">
  <!-- SINISTRA: PERIODI -->
  <div class="header-left">
    <h2>Report Dashboard Analitica</h2>
    <form method="GET" action="" class="form-ordinamento" id="formPeriodi">
      <div class="form-row"><label>Periodo A:</label><input type="date" name="data_da" value="<?=htmlspecialchars($data_da)?>"><input type="date" name="data_a" value="<?=htmlspecialchars($data_a)?>"><select name="ordina_by"><option value="ore" <?=$ordina_by==='ore'?'selected':''?>>📊 Monte Ore</option><option value="interventi" <?=$ordina_by==='interventi'?'selected':''?>>📋 N. Interventi</option></select></div>
      <div class="form-row"><label>Periodo B:</label><input type="date" name="data_da_2" value="<?=htmlspecialchars($data_da_2)?>"><input type="date" name="data_a_2" value="<?=htmlspecialchars($data_a_2)?>"><button type="submit" class="btn-filtra">Filtra/Confronta</button><button type="button" class="btn-nav" style="background:#0ea5e9" onclick="openPrintModal()">🖨️ Stampa</button><?php if(!empty($exclude_servizi)):?><a href="?" class="btn-nav" style="background:#ef4444">Reset</a><?php endif;?></div>
      <!-- hidden per mantenere exclude_servizi quando filtri periodi -->
      <?php foreach($exclude_servizi as $eid):?><input type="hidden" name="exclude_servizi[]" value="<?=$eid?>"><?php endforeach;?>
    </form>
  </div>
  <!-- DESTRA: BOX SERVIZI ACCOSTATO, CHIUSO ALL'AVVIO -->
  <div class="header-right">
    <div class="servizi-box" id="serviziBox">
      <div class="servizi-header" onclick="toggleServizi()">
        <b>🚫 ESCLUDI SERVIZI <?php if(!empty($exclude_servizi)):?><span class="badge-esclusi"><?=count($exclude_servizi)?> esclusi</span><?php endif;?></b>
        <span class="toggle-icon" id="toggleIcon">mostra ▼</span>
      </div>
      <div class="servizi-list" id="listaServizi">
        <?php if(!empty($servizi_lista)): foreach($servizi_lista as $srv): $checked=in_array((int)$srv['id'],$exclude_servizi);?>
        <label class="servizio-item <?= $checked ? 'escluso' : '' ?>" id="item-<?=$srv['id']?>"><input type="checkbox" class="chk-serv" value="<?=$srv['id']?>" <?= $checked ? 'checked' : '' ?> onchange="aggiornaItem(this)"> <?=htmlspecialchars($srv['nome_servizio'])?> <small style="color:#999">#<?=$srv['id']?></small></label>
        <?php endforeach; else: ?>
        <div style="grid-column:1/-1;color:#92400e">⚠️ Nessun servizio in tabella <code>servizi</code></div>
        <?php endif;?>
      </div>
      <div style="padding:10px;display:flex;gap:8px;justify-content:flex-end;background:#fff;border-top:1px solid #fde68a">
        <button type="button" class="btn-filtra" style="background:#f59e0b;color:#000" onclick="applicaEsclusione()">✅ Applica esclusione</button>
        <?php if(!empty($exclude_servizi)):?><a href="?" class="btn-nav" style="background:#ef4444;padding:6px 12px">Reset</a><?php endif;?>
      </div>
      <?php if(!empty($exclude_servizi)):?><div class="servizi-footer">⚠️ Escludendo <b><?=count($exclude_servizi)?></b> servizi (ID: <?=htmlspecialchars(implode(',',$exclude_servizi))?>) - KPI ricalcolati</div><?php endif;?>
    </div>
  </div>
</div>

<div class="grid-kpi">
<div class="card-kpi"><label>Totale</label><div class="valore"><?=$totale_interventi?></div></div>
<div class="card-kpi"><label>Chiusi</label><div class="valore verde"><?=$risolti?></div></div>
<div class="card-kpi"><label>In Corso</label><div class="valore rosso"><?=$aperti?></div></div>
<div class="card-kpi"><label>Sospesi</label><div class="valore arancio"><?=$sospesi?></div></div>
<div class="card-kpi"><label>Ore Totali</label><div class="valore verde"><?=number_format($ore_totali,2,',','.');?>h</div></div>
</div>
<?php if($kpi_2):?><div class="comparison-bar"><span><strong>Confronto B:</strong></span><span>Totale: <strong><?=$kpi_2['tot']?></strong></span><span>Chiusi: <strong><?=$kpi_2['risolti']?></strong></span><span>Ore: <strong><?=number_format($kpi_2['ore'],2,',','.');?>h</strong></span></div><?php endif;?>
</div>

<div class="grid-report">
<div class="blocco-report"><h3>🏆 Classifica Clienti <?=!empty($exclude_servizi)?'<span style="font-size:11px;background:#fef2f2;color:#dc2626;padding:3px 8px;border-radius:10px;border:1px solid #fecaca">filtrata</span>':''?></h3><div class="table-responsive"><table><thead><tr><th>Ragione Sociale</th><th>Interventi Totali</th><th>Pendenti</th><th>Monte Ore Effettivo</th><th>Minuti</th></tr></thead><tbody><?php foreach($classifica_clienti as $index=>$cc): $pct_interventi=($cc['ticket_totali']>0)?($cc['ticket_totali']/$max_interventi)*100:0; $pct_ore=($cc['ore_accumulate']>0)?($cc['ore_accumulate']/$max_ore)*100:0; $minuti_totali=round($cc['ore_accumulate']*60);?><tr><td><strong>#<?=($index+1)?> <?=htmlspecialchars($cc['ragione_sociale'])?></strong></td><td><strong><?=$cc['ticket_totali']?></strong><div class="bar-container"><div class="bar-fill" style="width:<?=$pct_interventi?>%;background:#007bff"></div></div></td><td><span style="color:<?=$cc['ancora_aperti']>0?'#dc3545':'#28a745'?>;font-weight:bold"><?=$cc['ancora_aperti']?></span></td><td><strong><?=number_format($cc['ore_accumulate'],2,',','.');?> h</strong><div class="bar-container"><div class="bar-fill" style="width:<?=$pct_ore?>%;background:#dc3545"></div></div></td><td><strong><?=$minuti_totali?> min</strong></td></tr><?php endforeach;?></tbody></table></div></div>
<div class="blocco-report"><h3>🛠 Produttività Tecnici <?=!empty($exclude_servizi)?'<span style="font-size:11px;background:#fef2f2;color:#dc2626;padding:3px 8px;border-radius:10px">filtrata</span>':''?></h3><div class="table-responsive"><table><thead><tr><th>Tecnico</th><th>Assegnati</th><th>Chiusi</th><th>Ore Erogate</th></tr></thead><tbody><?php foreach($report_tecnici as $t):?><tr><td><strong><?=htmlspecialchars($t['nome'])?></strong></td><td><?=$t['totali']?></td><td style="color:green;font-weight:bold"><?=$t['chiusi']?></td><td><?=number_format($t['ore']??0,2,',','.');?> h</td></tr><?php endforeach;?></tbody></table></div></div>
</div>

<script>
// BOX CHIUSO ALL'AVVIO, ACCOSTATO AI PERIODI - NON CHIUDE QUANDO SELEZIONI
function toggleServizi(){
  const lista = document.getElementById('listaServizi');
  const icon = document.getElementById('toggleIcon');
  const isOpen = lista.classList.contains('open');
  if(isOpen){
    lista.classList.remove('open');
    lista.style.display = 'none';
    icon.textContent = 'mostra ▼';
  } else {
    lista.classList.add('open');
    lista.style.display = 'grid';
    icon.textContent = 'nascondi ▲';
  }
}
function aggiornaItem(chk){
  // NON CHIUDE IL BOX, solo aggiorna stile
  const label = chk.closest('.servizio-item');
  if(chk.checked) label.classList.add('escluso');
  else label.classList.remove('escluso');
  // aggiorna badge conteggio live
  const count = document.querySelectorAll('.chk-serv:checked').length;
  const badge = document.querySelector('.badge-esclusi');
  const headerB = document.querySelector('.servizi-header b');
  // se badge esiste aggiorna, altrimenti crea
  if(count>0){
    if(badge){ badge.textContent = count+' esclusi'; }
    else {
      const nb = document.createElement('span');
      nb.className='badge-esclusi';
      nb.textContent=count+' esclusi';
      headerB.appendChild(nb);
    }
  } else {
    if(badge) badge.remove();
  }
}
function applicaEsclusione(){
  const checks = document.querySelectorAll('.chk-serv:checked');
  const params = new URLSearchParams(new FormData(document.getElementById('formPeriodi')));
  params.delete('exclude_servizi[]');
  checks.forEach(c=> params.append('exclude_servizi[]', c.value));
  location.search = params.toString();
}
// All'avvio: chiuso
document.addEventListener('DOMContentLoaded', function(){
  const lista = document.getElementById('listaServizi');
  lista.style.display = 'none';
  lista.classList.remove('open');
  document.getElementById('toggleIcon').textContent = 'mostra ▼';
});
</script>



<script>
function openPrintModal(){
  const filtriTesto = <?= json_encode($testataFiltriStr, JSON_UNESCAPED_UNICODE) ?>;
  const serviziTesto = <?= json_encode($testataServiziEsclusi, JSON_UNESCAPED_UNICODE) ?>;
  const ordinaBy = <?= json_encode($ordina_by, JSON_UNESCAPED_UNICODE) ?>;
  const kpiData = {
    totale: <?= $totale_interventi ?>,
    chiusi: <?= $risolti ?>,
    aperti: <?= $aperti ?>,
    sospesi: <?= $sospesi ?>,
    ore: <?= json_encode(number_format($ore_totali,2,",","."), JSON_UNESCAPED_UNICODE) ?>
  };

  const clientiTable = document.querySelectorAll('.blocco-report')[0]?.querySelector('table')?.outerHTML || '<p>Nessun dato clienti</p>';
  const tecniciTable = document.querySelectorAll('.blocco-report')[1]?.querySelector('table')?.outerHTML || '<p>Nessun dato tecnici</p>';

  const previewHtml = `
    <div class="print-cover" style="padding:40px; text-align:center; background:#fff; border-bottom:4px solid #000;">
      <h1 style="font-size:32px; font-weight:900; margin:0; color:#000;">Report Dashboard Analitica</h1>
      <div style="font-size:13px; font-weight:700; margin-top:12px; color:#000;">${filtriTesto} | Ordinamento: ${ordinaBy === 'interventi' ? 'N. Interventi' : 'Monte Ore'}</div>
      <div style="font-size:11px; font-weight:700; margin-top:10px; padding:8px 14px; border-radius:10px; display:inline-block; max-width:90%; word-break:break-word; ${serviziTesto.includes('Esclusi') ? 'color:#dc2626; border:1px dashed #fca5a5; background:#fef2f2;' : 'color:#065f46; border:1px solid #a7f3d0; background:#d1fae5;'}">${serviziTesto}</div>
      <div style="margin-top:20px; display:grid; grid-template-columns:repeat(5,1fr); gap:12px; max-width:900px; margin-left:auto; margin-right:auto;">
        <div style="border:2px solid #000; border-radius:10px; padding:12px; text-align:center; background:#f8fafc;"><div style="font-size:10px; font-weight:700; color:#64748b;">TOTALE</div><div style="font-size:22px; font-weight:900; color:#000;">${kpiData.totale}</div></div>
        <div style="border:2px solid #10b981; border-radius:10px; padding:12px; text-align:center; background:#d1fae5;"><div style="font-size:10px; font-weight:700; color:#065f46;">CHIUSI</div><div style="font-size:22px; font-weight:900; color:#065f46;">${kpiData.chiusi}</div></div>
        <div style="border:2px solid #ef4444; border-radius:10px; padding:12px; text-align:center; background:#fef2f2;"><div style="font-size:10px; font-weight:700; color:#dc2626;">IN CORSO</div><div style="font-size:22px; font-weight:900; color:#dc2626;">${kpiData.aperti}</div></div>
        <div style="border:2px solid #f59e0b; border-radius:10px; padding:12px; text-align:center; background:#fef3c7;"><div style="font-size:10px; font-weight:700; color:#92400e;">SOSPESI</div><div style="font-size:22px; font-weight:900; color:#92400e;">${kpiData.sospesi}</div></div>
        <div style="border:2px solid #3b82f6; border-radius:10px; padding:12px; text-align:center; background:#dbeafe;"><div style="font-size:10px; font-weight:700; color:#1e40af;">ORE TOTALI</div><div style="font-size:18px; font-weight:900; color:#1e40af;">${kpiData.ore}h</div></div>
      </div>
      <div style="margin-top:16px; font-size:11px; font-weight:600; color:#000;">Data stampa: ${new Date().toLocaleDateString("it-IT")} ${new Date().toLocaleTimeString("it-IT")}</div>
      <div style="margin-top:12px; height:4px; background:#000;"></div>
    </div>
    <div class="print-section" style="padding:24px; background:#fff;">
      <h2 style="font-size:18px; font-weight:900; border-bottom:3px solid #000; padding-bottom:8px; margin-bottom:16px; color:#000;">🏆 Classifica Clienti - Ordinata per ${ordinaBy === 'interventi' ? 'N. Interventi' : 'Monte Ore'}</h2>
      ${clientiTable}
    </div>
    <div class="print-section" style="padding:24px; background:#fff;">
      <h2 style="font-size:18px; font-weight:900; border-bottom:3px solid #000; padding-bottom:8px; margin-bottom:16px; color:#000;">🛠 Produttività Tecnici</h2>
      ${tecniciTable}
    </div>
  `;

  document.getElementById('printModalContent').innerHTML = previewHtml;
  document.getElementById('printModal').classList.add('open');
  document.body.style.overflow='hidden';
}

function printClean(){
  const filtriTesto = <?= json_encode($testataFiltriStr, JSON_UNESCAPED_UNICODE) ?>;
  const serviziTesto = <?= json_encode($testataServiziEsclusi, JSON_UNESCAPED_UNICODE) ?>;
  const ordinaBy = <?= json_encode($ordina_by, JSON_UNESCAPED_UNICODE) ?>;
  const kpiData = {
    totale: <?= $totale_interventi ?>,
    chiusi: <?= $risolti ?>,
    aperti: <?= $aperti ?>,
    sospesi: <?= $sospesi ?>,
    ore: <?= json_encode(number_format($ore_totali,2,",","."), JSON_UNESCAPED_UNICODE) ?>
  };
  const clientiTable = document.querySelectorAll('.blocco-report')[0]?.querySelector('table')?.outerHTML || '';
  const tecniciTable = document.querySelectorAll('.blocco-report')[1]?.querySelector('table')?.outerHTML || '';

  const fullHtml = `<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Stampa Report</title>
  <style>
    @page{ size:A4 landscape; margin:12mm; }
    body{ font-family:Arial,sans-serif; color:#000; margin:0; padding:0; background:#fff; }
    .cover{ padding:40px; text-align:center; page-break-after:always; }
    .cover h1{ font-size:32px; font-weight:900; }
    .filtri{ font-size:13px; font-weight:700; margin-top:12px; }
    .servizi{ font-size:11px; font-weight:700; margin-top:10px; padding:8px 14px; border-radius:10px; display:inline-block; }
    .servizi.esclusi{ color:#dc2626; border:1px dashed #fca5a5; background:#fef2f2; }
    .servizi.tutti{ color:#065f46; border:1px solid #a7f3d0; background:#d1fae5; }
    .kpi-grid{ display:grid; grid-template-columns:repeat(5,1fr); gap:12px; max-width:900px; margin:20px auto 0; }
    .kpi-box{ border:2px solid #000; border-radius:10px; padding:12px; text-align:center; }
    table{ width:100%; border-collapse:collapse; font-size:11px; }
    th,td{ border:1px solid #ccc; padding:6px; text-align:left; }
    th{ background:#f1f5f9; }
    thead{ display: table-row-group; } /* IMPORTANTE: non ripetere header */
    tr{ page-break-inside:avoid; }
    .section{ padding:20px; }
    .section h2{ font-size:16px; font-weight:900; border-bottom:2px solid #000; padding-bottom:6px; margin-bottom:12px; }
  </style></head><body>
    <div class="cover">
      <h1>Report Dashboard Analitica</h1>
      <div class="filtri">${filtriTesto} | Ordinamento: ${ordinaBy === 'interventi' ? 'N. Interventi' : 'Monte Ore'}</div>
      <div class="servizi ${serviziTesto.includes('Esclusi') ? 'esclusi' : 'tutti'}">${serviziTesto}</div>
      <div class="kpi-grid">
        <div class="kpi-box"><div style="font-size:10px;">TOTALE</div><div style="font-size:22px; font-weight:900;">${kpiData.totale}</div></div>
        <div class="kpi-box" style="border-color:#10b981; background:#d1fae5;"><div style="font-size:10px;">CHIUSI</div><div style="font-size:22px; font-weight:900; color:#065f46;">${kpiData.chiusi}</div></div>
        <div class="kpi-box" style="border-color:#ef4444; background:#fef2f2;"><div style="font-size:10px;">IN CORSO</div><div style="font-size:22px; font-weight:900; color:#dc2626;">${kpiData.aperti}</div></div>
        <div class="kpi-box" style="border-color:#f59e0b; background:#fef3c7;"><div style="font-size:10px;">SOSPESI</div><div style="font-size:22px; font-weight:900; color:#92400e;">${kpiData.sospesi}</div></div>
        <div class="kpi-box" style="border-color:#3b82f6; background:#dbeafe;"><div style="font-size:10px;">ORE TOTALI</div><div style="font-size:18px; font-weight:900; color:#1e40af;">${kpiData.ore}h</div></div>
      </div>
      <div style="margin-top:16px; font-size:11px;">Data stampa: ${new Date().toLocaleDateString("it-IT")} ${new Date().toLocaleTimeString("it-IT")}</div>
    </div>
    <div class="section">
      <h2>🏆 Classifica Clienti</h2>
      ${clientiTable}
    </div>
    <div class="section">
      <h2>🛠 Produttività Tecnici</h2>
      ${tecniciTable}
    </div>
  </body></html>`;

  // Stampa via iframe nascosto - NON apre nuova finestra
  let iframe = document.getElementById('printFrame');
  if(!iframe){
    iframe = document.createElement('iframe');
    iframe.id = 'printFrame';
    iframe.style.position = 'absolute';
    iframe.style.width = '0';
    iframe.style.height = '0';
    iframe.style.border = '0';
    iframe.style.left = '-9999px';
    document.body.appendChild(iframe);
  }
  const doc = iframe.contentWindow || iframe.contentDocument;
  const win = iframe.contentWindow;
  const idoc = win.document;
  idoc.open();
  idoc.write(fullHtml);
  idoc.close();
  win.focus();
  setTimeout(()=>{ win.print(); }, 600);
}

function closePrintModal(){ document.getElementById('printModal').classList.remove('open'); document.body.style.overflow=''; }
document.addEventListener('keydown', e=>{ if(e.key==='Escape') closePrintModal(); });
document.getElementById('printModal')?.addEventListener('click', e=>{ if(e.target.id==='printModal') closePrintModal(); });
</script>
</body></html>

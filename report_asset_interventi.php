<?php
declare(strict_types=1);
session_start();

// SICUREZZA SERVER-SIDE: se non sei loggato, non eseguire niente e torna a login.php
// Stesso controllo di configurazione.php, calendario.php, clienti.php, report_dashboard.php, Report_Grafici.php.
// Deve stare PRIMA di require db.php e di qualsiasi query / output, altrimenti
// chiunque aprirebbe report_asset_interventi.php diretto vedrebbe i dati senza login.
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php?redirect=report_asset_interventi.php');
    exit;
}

require __DIR__ . '/db.php';
require __DIR__ . '/presenza.php';

/**
 * Report Asset / Interventi - v3.1
 * - v3.0 + Stampa filtrati
 * - Collassabile per cliente/asset, tutto chiuso all'avvio
 * - Matricola, note collassabili, solo data chiusura, modale, date EU
 * - Stampa: espande tutto, layout pulito, nasconde filtri/bottoni
 */

final class ReportFilters {
    public function __construct(public readonly ?int $cliente_id=null, public readonly ?int $asset_id=null, public readonly ?string $codice_asset=null, public readonly ?string $data_da=null, public readonly ?string $data_a=null, public readonly ?int $risolto=null, public readonly string $vista='cliente') {}
    public static function fromArray(array $get): self {
        $rawVista = trim((string)($get['vista'] ?? 'cliente'));
        $vista = in_array($rawVista, ['cliente','asset'], true) ? $rawVista : 'cliente';
        $cliente = isset($get['cliente_id']) && $get['cliente_id']!=='' && $get['cliente_id']!=='tutti' ? (int)$get['cliente_id'] : null;
        $asset = isset($get['asset_id']) && $get['asset_id']!=='' && $get['asset_id']!=='tutti' ? (int)$get['asset_id'] : null;
        $rawCodice = trim((string)($get['codice_asset'] ?? ''));
        $codice = $rawCodice!=='' ? $rawCodice : null;
        $da = !empty($get['data_da']) ? $get['data_da'] : null;
        $a = !empty($get['data_a']) ? $get['data_a'] : null;
        $risolto = isset($get['risolto']) && $get['risolto']!=='' && $get['risolto']!=='tutti' ? (int)$get['risolto'] : null;
        return new self($cliente,$asset,$codice,$da,$a,$risolto,$vista);
    }
    public function descrizioneFiltri(array $clienti, array $assets): string {
        $parts=[];
        if($this->cliente_id){ $c = array_filter($clienti, fn($x)=>(int)$x['id']===$this->cliente_id); $parts[] = 'Cliente: '.(reset($c)['ragione_sociale'] ?? $this->cliente_id); }
        if($this->asset_id){ $a = array_filter($assets, fn($x)=>(int)$x['id']===$this->asset_id); $parts[] = 'Asset: '.(reset($a)['descrizione'] ?? $this->asset_id); }
        if($this->codice_asset) $parts[] = 'Codice: '.$this->codice_asset;
        if($this->data_da) $parts[] = 'Da: '.date('d/m/Y', strtotime($this->data_da));
        if($this->data_a) $parts[] = 'A: '.date('d/m/Y', strtotime($this->data_a));
        if($this->risolto!==null) $parts[] = $this->risolto===1?'Stato: Risolti':'Stato: Aperti';
        $parts[] = 'Vista: '.($this->vista==='cliente'?'Per Cliente':'Per Asset');
        return implode(' • ', $parts) ?: 'Nessun filtro - tutti i record';
    }
}

final class ReportService {
    public function __construct(private PDO $pdo) {}
    public function getKpi(ReportFilters $f): array {
        [$where,$params]=$this->buildWhere($f,'i');
        $stmt=$this->pdo->prepare("SELECT COUNT(DISTINCT a.id) as tot_asset, COUNT(DISTINCT c.id) as tot_clienti, COALESCE(SUM(i.costo),0) as totale_costo FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id LEFT JOIN interventi_asset ia ON ia.asset_id=a.id LEFT JOIN interventi i ON i.id=ia.intervento_id $where");
        $stmt->execute($params); return ['filtrati'=>$stmt->fetch()];
    }
    public function getClienti(): array { return $this->pdo->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale")->fetchAll(); }
    public function getAssets(?int $clienteId=null, ?string $codice=null): array {
        $w=[]; $p=[];
        if($clienteId){ $w[]="a.cliente_id=:cid"; $p[':cid']=$clienteId; }
        if($codice){ $w[]="a.codice LIKE :cod COLLATE NOCASE"; $p[':cod']="%$codice%"; }
        $where=$w ? "WHERE ".implode(" AND ",$w) : "";
        $stmt=$this->pdo->prepare("SELECT a.*, c.ragione_sociale FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id $where ORDER BY c.ragione_sociale, a.descrizione");
        $stmt->execute($p); return $stmt->fetchAll();
    }
    public function getAssetColumns(): array {
        try { $cols = $this->pdo->query("PRAGMA table_info(asset)")->fetchAll(); return array_column($cols, 'name'); }
        catch(Throwable $e){ return ['id','codice','descrizione','matricola']; }
    }
    public function perCliente(ReportFilters $f): array {
        [$whereAsset,$paramsAsset]=$this->buildWhereAssetOnly($f);
        $dateCond=$this->buildInterventoJoinCondition($f);
        $assetCols = $this->getAssetColumns();
        $matricolaSel = in_array('matricola', $assetCols) ? ", a.matricola as asset_matricola" : ", '' as asset_matricola";
        $sql="SELECT c.id as owner_cliente_id, c.ragione_sociale as cliente_nome, a.id as asset_id, a.codice as asset_codice, a.descrizione as asset_desc $matricolaSel, i.*, t.nome as tecnico_nome, s.nome_servizio as servizio_nome, ti.tipo as tipo_nome, i.id as intervento_id, i.data_intervento as intervento_data, i.data_chiusura as intervento_chiusura, i.note as intervento_note, i.costo as intervento_costo, i.risolto as intervento_risolto, i.cliente_id as intervento_cliente_id, c2.ragione_sociale as intervento_cliente_nome FROM asset a INNER JOIN clienti c ON c.id=a.cliente_id LEFT JOIN interventi_asset ia ON ia.asset_id=a.id LEFT JOIN interventi i ON i.id=ia.intervento_id $dateCond LEFT JOIN clienti c2 ON c2.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id LEFT JOIN tipi_intervento ti ON ti.id=i.tipo_id $whereAsset ORDER BY c.ragione_sociale, a.codice, i.data_intervento DESC";
        $stmt=$this->pdo->prepare($sql); $stmt->execute(array_merge($paramsAsset,$this->extractInterventoParams($f))); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        $grouped=[];
        foreach($rows as $r){
            // Per Cliente: OGNI cliente ha i SUOI asset = gruppo per proprietario asset (a.cliente_id). Non toccato.
            $cid=(int)($r['owner_cliente_id'] ?? 0);
            $cname=$r['cliente_nome'];
            $aid=$r['asset_id'];
            if(!isset($grouped[$cid])) $grouped[$cid]=['cliente_id'=>$cid,'cliente_nome'=>$cname,'assets'=>[],'tot_interventi'=>0,'tot_costo'=>0];
            if(!isset($grouped[$cid]['assets'][$aid])) $grouped[$cid]['assets'][$aid]=['asset_id'=>$aid,'codice'=>$r['asset_codice'],'descrizione'=>$r['asset_desc'],'matricola'=>$r['asset_matricola'] ?? '','interventi'=>[]];
            if(!empty($r['intervento_id'])){
                if($f->risolto!==null && (int)$r['intervento_risolto']!==$f->risolto) continue;
                $grouped[$cid]['assets'][$aid]['interventi'][]=$r;
                $grouped[$cid]['tot_interventi']++; $grouped[$cid]['tot_costo']+=(float)($r['intervento_costo'] ?? 0);
            }
        }
        return array_values($grouped);
    }
    public function perAsset(ReportFilters $f): array {
        [$whereAsset,$paramsAsset]=$this->buildWhereAssetOnly($f);
        $dateCond=$this->buildInterventoJoinCondition($f);
        $assetCols = $this->getAssetColumns();
        $matricolaSel = in_array('matricola', $assetCols) ? ", a.matricola as asset_matricola" : ", '' as asset_matricola";
        $sql="SELECT a.id as asset_id, a.codice as asset_codice, a.descrizione as asset_desc, a.cliente_id as asset_cliente_id, c.ragione_sociale as cliente_nome $matricolaSel, i.*, t.nome as tecnico_nome, s.nome_servizio as servizio_nome, ti.tipo as tipo_nome, i.id as intervento_id, i.data_intervento as intervento_data, i.data_chiusura as intervento_chiusura, i.note as intervento_note, i.costo as intervento_costo, i.risolto as intervento_risolto, i.cliente_id as intervento_cliente_id, c2.ragione_sociale as intervento_cliente_nome FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id LEFT JOIN interventi_asset ia ON ia.asset_id=a.id LEFT JOIN interventi i ON i.id=ia.intervento_id $dateCond LEFT JOIN clienti c2 ON c2.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id LEFT JOIN tipi_intervento ti ON ti.id=i.tipo_id $whereAsset ORDER BY c.ragione_sociale, a.codice, i.data_intervento DESC";
        $stmt=$this->pdo->prepare($sql); $stmt->execute(array_merge($paramsAsset,$this->extractInterventoParams($f))); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        $grouped=[];
        foreach($rows as $r){
            // Per Asset: raggruppa SOLO per codice asset. Es. BRETELLE su cliente1 e cliente2 = 1 gruppo BRETELLE con sotto cliente1 e cliente2.
            $codiceAsset = trim((string)($r['asset_codice'] ?? ''));
            $chiaveAsset = $codiceAsset !== '' ? $codiceAsset : 'senza-codice:' . trim((string)($r['asset_desc'] ?? ''));
            if(!isset($grouped[$chiaveAsset])) $grouped[$chiaveAsset]=['asset_id'=>$r['asset_id'],'codice'=>$r['asset_codice'],'descrizione'=>$r['asset_desc'],'matricola'=>$r['asset_matricola']??'','cliente_nome'=>$r['cliente_nome'],'clienti_collegati'=>[],'clienti'=>[],'interventi'=>[],'tot_costo'=>0];
            $g = &$grouped[$chiaveAsset];
            if(!empty($r['asset_cliente_id']) && !empty($r['cliente_nome'])) {
                $cidOwn = (int)$r['asset_cliente_id'];
                $g['clienti_collegati'][$cidOwn] = $r['cliente_nome'];
                if(!isset($g['clienti'][$cidOwn])) $g['clienti'][$cidOwn] = ['cliente_id'=>$cidOwn,'cliente_nome'=>$r['cliente_nome'],'matricole'=>[],'interventi'=>[],'tot_costo'=>0];
                if(!empty($r['asset_matricola']) && !in_array($r['asset_matricola'], $g['clienti'][$cidOwn]['matricole'], true)) $g['clienti'][$cidOwn]['matricole'][] = $r['asset_matricola'];
            }
            if(!empty($r['intervento_cliente_id']) && !empty($r['intervento_cliente_nome'])) {
                $cidInt = (int)$r['intervento_cliente_id'];
                $g['clienti_collegati'][$cidInt] = $r['intervento_cliente_nome'];
                if(!isset($g['clienti'][$cidInt])) $g['clienti'][$cidInt] = ['cliente_id'=>$cidInt,'cliente_nome'=>$r['intervento_cliente_nome'],'matricole'=>[],'interventi'=>[],'tot_costo'=>0];
            }
            if(!empty($r['intervento_id'])){
                $g['interventi'][]=$r; $g['tot_costo']+=(float)($r['intervento_costo'] ?? 0);
                $cidIv = !empty($r['intervento_cliente_id']) ? (int)$r['intervento_cliente_id'] : (!empty($r['asset_cliente_id']) ? (int)$r['asset_cliente_id'] : 0);
                if($cidIv && isset($g['clienti'][$cidIv])) { $g['clienti'][$cidIv]['interventi'][]=$r; $g['clienti'][$cidIv]['tot_costo']+=(float)($r['intervento_costo'] ?? 0); }
                elseif($cidIv) { $g['clienti'][$cidIv]=['cliente_id'=>$cidIv,'cliente_nome'=>($r['intervento_cliente_nome'] ?? $r['cliente_nome'] ?? ''),'matricole'=>[],'interventi'=>[$r],'tot_costo'=>(float)($r['intervento_costo'] ?? 0)]; }
            }
            unset($g);
        }
        foreach($grouped as &$gg){ if(!empty($gg['clienti'])) { uasort($gg['clienti'], function($a,$b){ return strcmp((string)$a['cliente_nome'], (string)$b['cliente_nome']); }); } }
        unset($gg);
        return array_values($grouped);
    }
    private function buildWhereAssetOnly(ReportFilters $f): array {
        $w=[]; $p=[];
        if($f->cliente_id){ $w[]="a.cliente_id=:f_cli"; $p[':f_cli']=$f->cliente_id; }
        if($f->asset_id){ $w[]="a.id=:f_asset"; $p[':f_asset']=$f->asset_id; }
        if($f->codice_asset){ $w[]="a.codice LIKE :codice COLLATE NOCASE"; $p[':codice']='%'.$f->codice_asset.'%'; }
        return [$w ? "WHERE ".implode(" AND ",$w) : "", $p];
    }
    private function buildWhere(ReportFilters $f, string $alias='i'): array {
        $w=[]; $p=[];
        if($f->cliente_id){ $w[]="a.cliente_id=:f_cli"; $p[':f_cli']=$f->cliente_id; }
        if($f->asset_id){ $w[]="a.id=:f_asset"; $p[':f_asset']=$f->asset_id; }
        if($f->codice_asset){ $w[]="a.codice LIKE :codice COLLATE NOCASE"; $p[':codice']='%'.$f->codice_asset.'%'; }
        if($f->data_da){ $w[]="$alias.data_intervento>=:da"; $p[':da']=$f->data_da.' 00:00:00'; }
        if($f->data_a){ $w[]="$alias.data_intervento<=:a"; $p[':a']=$f->data_a.' 23:59:59'; }
        if($f->risolto!==null){ $w[]="$alias.risolto=:ris"; $p[':ris']=$f->risolto; }
        return [$w ? "WHERE ".implode(" AND ",$w) : "", $p];
    }
    private function buildInterventoJoinCondition(ReportFilters $f): string {
        $c=[]; if($f->data_da) $c[]="i.data_intervento>=:j_da"; if($f->data_a) $c[]="i.data_intervento<=:j_a"; if($f->risolto!==null) $c[]="i.risolto=:j_ris";
        return $c ? " AND ".implode(" AND ",$c) : "";
    }
    private function extractInterventoParams(ReportFilters $f): array {
        $p=[]; if($f->data_da) $p[':j_da']=$f->data_da.' 00:00:00'; if($f->data_a) $p[':j_a']=$f->data_a.' 23:59:59'; if($f->risolto!==null) $p[':j_ris']=$f->risolto; return $p;
    }
}
function esc(?string $s=null): string { return htmlspecialchars((string)($s??''),ENT_QUOTES,'UTF-8'); }
function dataEu(?string $dt, bool $conOra=true): string {
    if(!$dt || $dt==='-' || $dt==='0000-00-00' || $dt==='0000-00-00 00:00:00') return '-';
    try { $d = new DateTime($dt); return $conOra ? $d->format('d/m/Y H:i') : $d->format('d/m/Y'); }
    catch(Throwable $e){
        if(preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $dt, $m)){
            $out = $m[3].'/'.$m[2].'/'.$m[1];
            if($conOra && strlen($dt)>10) $out .= ' '.substr($dt,11,5);
            return $out;
        }
        return $dt;
    }
}
function dataEuShort(?string $dt): string { return dataEu($dt, true); }

if(isset($_GET['action']) && $_GET['action']==='search_codice'){
    header('Content-Type: application/json; charset=utf-8');
    $q=trim((string)($_GET['q'] ?? '')); $cid=isset($_GET['cliente_id']) && $_GET['cliente_id']!=='' && $_GET['cliente_id']!=='tutti' ? (int)$_GET['cliente_id'] : null;
    if(strlen($q)<1){ echo json_encode([]); exit; }
    $sql="SELECT a.id, a.codice, a.descrizione, a.matricola, c.ragione_sociale as cliente_nome FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id WHERE a.codice LIKE :q COLLATE NOCASE";
    $params=[':q'=>'%'.$q.'%']; if($cid){ $sql.=" AND a.cliente_id=:cid"; $params[':cid']=$cid; }
    $sql.=" ORDER BY a.codice ASC LIMIT 20";
    $stmt=$pdo->prepare($sql); $stmt->execute($params); echo json_encode($stmt->fetchAll(),JSON_UNESCAPED_UNICODE); exit;
}

$filtri=ReportFilters::fromArray($_GET);
$service=new ReportService($pdo);
$clienti=$service->getClienti();
$assetsFiltrati=$service->getAssets($filtri->cliente_id,$filtri->codice_asset);
$kpi=$service->getKpi($filtri);
$dati=$filtri->vista==='cliente' ? $service->perCliente($filtri) : $service->perAsset($filtri);
$descrizioneFiltri = $filtri->descrizioneFiltri($clienti, $assetsFiltrati);

$jsMap = [];
foreach($dati as $cliOrAsset){
    $assets = $cliOrAsset['assets'] ?? [$cliOrAsset];
    foreach($assets as $asset){
        foreach($asset['interventi'] ?? [] as $iv){
            $id = (int)($iv['intervento_id'] ?? $iv['id']);
            $iv['data_intervento_eu'] = dataEuShort($iv['intervento_data'] ?? $iv['data_intervento'] ?? null);
            $iv['data_chiusura_eu'] = dataEuShort($iv['intervento_chiusura'] ?? $iv['data_chiusura'] ?? null);
            $jsMap[$id] = $iv;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Report Asset - Stampa Filtrati</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{background:#f8fafc;font-family:Inter,system-ui,sans-serif}
.card-pro{border:1px solid #e2e8f0;border-radius:14px;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.05)}
.hero{background:linear-gradient(100deg,#0f172a 0%,#1e3a5f 100%);color:#fff;border-bottom:4px solid #06b6d4}
.table-interventi th{font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:700;background:#f8fafc !important;white-space:nowrap}
.table-interventi td{font-size:.85rem;vertical-align:middle}
.intervento-row{cursor:pointer;transition:all .15s}
.intervento-row:hover{background:#f1f5f9 !important}
.note-box{background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:8px 10px;white-space:pre-wrap;word-break:break-word;font-size:.85rem;line-height:1.4}
.badge-risolto-si{background:#dcfce7;color:#166534;border:1px solid #bbf7d0}
.badge-risolto-no{background:#fee2e2;color:#991b1b;border:1px solid #fecaca}
.badge-matricola{background:#e0f2fe;color:#0c4a6e;border:1px solid #bae6fd;font-family:monospace;font-size:.75rem}
.btn-note{font-size:.7rem;padding:2px 6px}
.note-preview{max-width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;display:inline-block;vertical-align:middle;color:#92400e}
.modal-field-label{font-size:.7rem;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:700;margin-bottom:2px}
.modal-field-value{font-size:.9rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px;white-space:pre-wrap;word-break:break-word}
.modal-section-title{font-size:.8rem;font-weight:700;color:#0f172a;background:#f1f5f9;padding:6px 10px;border-radius:8px;margin-top:12px;margin-bottom:8px}
.cliente-header, .asset-header{cursor:pointer;user-select:none;transition:background .15s}
.cliente-header:hover, .asset-header:hover{background:#f1f5f9 !important}
.collapse-icon{transition:transform .2s;display:inline-block}
.collapsed .collapse-icon{transform:rotate(-90deg)}
.btn-toggle-all{font-size:.75rem}
#print-header{display:none}

/* === STAMPA FILTRATI === */
@media print {
  @page { margin: 12mm 10mm; size: A4 landscape; }
  body{background:#fff !important; -webkit-print-color-adjust:exact; print-color-adjust:exact;}
  .hero{border-bottom:2px solid #000 !important; background:#fff !important; color:#000 !important; -webkit-print-color-adjust:exact;}
  .hero .badge, .hero .btn{display:none !important}
  .hero .badge.print-only{display:inline-block !important; background:#eee !important; color:#000 !important; border:1px solid #000 !important}
  form.card-pro, #codice_suggestions, .btn-note, .collapse-icon, .modal, .btn-toggle-all, .no-print{display:none !important}
  #print-header{display:block !important; border:1px solid #000; padding:10px; margin-bottom:12px; border-radius:8px}
  #print-header h2{font-size:14px; margin:0 0 4px 0}
  #print-header .filtri{font-size:11px}
  #print-header .meta{font-size:10px; color:#333}
  .card-pro{box-shadow:none !important; border:1px solid #bbb !important; break-inside:avoid; page-break-inside:avoid; margin-bottom:10px !important}
  .cliente-header, .asset-header{background:#eee !important; border-bottom:1px solid #bbb !important; color:#000 !important}
  .cliente-collapse, .asset-collapse, .note-collapse{display:block !important; height:auto !important; visibility:visible !important; opacity:1 !important}
  .collapse:not(.show){display:block !important}
  .note-box{background:#fff !important; border:1px solid #999 !important}
  .badge{border:1px solid #000 !important; color:#000 !important; background:#fff !important}
  .badge-matricola{border:1px dashed #000 !important}
  .badge-risolto-si{background:#cfc !important}
  .badge-risolto-no{background:#fcc !important}
  .table-interventi th{background:#eee !important; color:#000 !important}
  .intervento-row{break-inside:avoid}
  a{color:#000 !important; text-decoration:none !important}
}
.print-only{display:none}
</style>
</head>
<body>
<div class="hero"><div class="container-fluid p-3">
<h1 class="h5 fw-bold mb-1">Report Asset / Interventi <span class="text-info">Stampa Filtrati • Collassabile • Date EU</span></h1>
<div class="d-flex gap-2 flex-wrap mt-2 align-items-center">
<span class="badge bg-white text-dark border"><?= count($dati) ?> <?= $filtri->vista==='cliente'?'clienti':'asset' ?></span>
<span class="badge bg-dark"><?= $filtri->vista==='cliente'?'Per Cliente':'Per Asset' ?></span>
<span class="badge bg-warning text-dark">€ <?= number_format((float)($kpi['filtrati']['totale_costo'] ?? 0),2,',','.') ?> totale</span>
<span class="badge bg-light text-dark border print-only" style="font-size:.7rem"><?= esc($descrizioneFiltri) ?></span>

<?php if($filtri->vista==='cliente'): ?>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllClienti(true)"><i class="bi bi-chevron-double-down me-1"></i>Espandi clienti</button>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllClienti(false)"><i class="bi bi-chevron-double-up me-1"></i>Comprimi clienti</button>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllAssets(true)"><i class="bi bi-hdd-stack me-1"></i>Espandi asset</button>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllAssets(false)"><i class="bi bi-hdd me-1"></i>Comprimi asset</button>
<?php else: ?>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllAssets(true)"><i class="bi bi-chevron-double-down me-1"></i>Espandi asset</button>
<button class="btn btn-sm btn-light border btn-toggle-all no-print" onclick="toggleAllAssets(false)"><i class="bi bi-chevron-double-up me-1"></i>Comprimi asset</button>
<?php endif; ?>
<button class="btn btn-sm btn-warning border btn-toggle-all no-print" onclick="stampaFiltrati()"><i class="bi bi-printer-fill me-1"></i>Stampa filtrati</button>
</div></div></div>

<div class="container-fluid p-3" style="max-width:1750px">
<!-- HEADER SOLO PER STAMPA -->
<div id="print-header">
  <h2><i class="bi bi-printer"></i> Report Asset / Interventi - Stampa filtrati del <?= date('d/m/Y H:i') ?></h2>
  <div class="filtri"><strong>Filtri attivi:</strong> <?= esc($descrizioneFiltri) ?></div>
  <div class="meta">Totale: <?= count($dati) ?> <?= $filtri->vista==='cliente'?'clienti':'asset' ?> • <?= $kpi['filtrati']['tot_asset'] ?? 0 ?> asset coinvolti • Costo totale € <?= number_format((float)($kpi['filtrati']['totale_costo'] ?? 0),2,',','.') ?> • Stampato il <?= date('d/m/Y H:i:s') ?></div>
</div>

<form method="GET" class="card-pro p-3 mb-4 no-print">
<div class="row g-2 align-items-end">
<div class="col-6 col-lg-2"><label class="form-label small fw-bold">Vista</label><select name="vista" class="form-select form-select-sm" onchange="this.form.submit()"><option value="cliente" <?= $filtri->vista==='cliente'?'selected':'' ?>>Per Cliente</option><option value="asset" <?= $filtri->vista==='asset'?'selected':'' ?>>Per Asset</option></select></div>
<div class="col-6 col-lg-2"><label class="form-label small fw-bold">Cliente</label><select name="cliente_id" class="form-select form-select-sm" onchange="this.form.submit()"><option value="tutti">Tutti</option><?php foreach($clienti as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $filtri->cliente_id===(int)$c['id']?'selected':'' ?>><?= esc($c['ragione_sociale']) ?></option><?php endforeach; ?></select></div>
<div class="col-6 col-lg-2"><label class="form-label small fw-bold">Asset</label><select name="asset_id" class="form-select form-select-sm"><option value="tutti">Tutti</option><?php foreach($assetsFiltrati as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $filtri->asset_id===(int)$a['id']?'selected':'' ?>><?= esc($a['descrizione']) ?> [<?= esc($a['codice']) ?>] <?= esc($a['matricola']??'') ?></option><?php endforeach; ?></select></div>
<div class="col-6 col-lg-2"><label class="form-label small fw-bold">Codice</label><div class="position-relative"><input type="text" id="codice_asset_input" name="codice_asset" value="<?= esc($filtri->codice_asset ?? '') ?>" class="form-control form-control-sm" placeholder="Cerca codice"><div id="codice_suggestions" class="list-group position-absolute w-100 shadow-lg" style="z-index:1050; max-height:260px; overflow:auto; display:none; top:100%; left:0; border-radius:10px; border:1px solid #e2e8f0;"></div></div></div>
<div class="col-3 col-lg-1"><label class="form-label small fw-bold">Da</label><input type="date" name="data_da" value="<?= esc($filtri->data_da ?? '') ?>" class="form-control form-control-sm"></div>
<div class="col-3 col-lg-1"><label class="form-label small fw-bold">A</label><input type="date" name="data_a" value="<?= esc($filtri->data_a ?? '') ?>" class="form-control form-control-sm"></div>
<div class="col-3 col-lg-1"><label class="form-label small fw-bold">Stato</label><select name="risolto" class="form-select form-select-sm"><option value="">Tutti</option><option value="1" <?= $filtri->risolto===1?'selected':'' ?>>Risolti</option><option value="0" <?= $filtri->risolto===0?'selected':'' ?>>Aperti</option></select></div>
<div class="col-9 col-lg-1 d-flex gap-1"><button type="submit" class="btn btn-primary btn-sm flex-grow-1">Filtra</button><a href="?vista=<?= esc($filtri->vista) ?>" class="btn btn-light border btn-sm"><i class="bi bi-x"></i></a></div>
</div>
</form>

<?php if($filtri->vista==='cliente'): ?>
<?php foreach($dati as $cli): 
    $clienteCollapseId = 'cliente-'.$cli['cliente_id'];
?>
<div class="card-pro mb-3 overflow-hidden">
<div class="p-3 d-flex justify-content-between align-items-center cliente-header collapsed" data-bs-toggle="collapse" data-bs-target="#<?= $clienteCollapseId ?>" aria-expanded="false" style="background:#f8fafc;border-bottom:1px solid #e2e8f0">
<div>
<div class="fw-bold"><i class="bi bi-building me-1"></i><?= esc($cli['cliente_nome']) ?> <i class="bi bi-chevron-down collapse-icon ms-2"></i></div>
<div class="small text-muted"><?= count($cli['assets']) ?> asset • <?= $cli['tot_interventi'] ?> interventi • € <?= number_format((float)$cli['tot_costo'],2,',','.') ?></div>
</div>
<div class="d-flex gap-2 align-items-center">
<span class="badge bg-primary rounded-pill"><?= count($cli['assets']) ?> asset</span>
<span class="badge bg-light border text-dark no-print"><i class="bi bi-arrows-expand"></i> Espandi</span>
</div>
</div>
<div class="collapse cliente-collapse" id="<?= $clienteCollapseId ?>">
<div>
<?php foreach($cli['assets'] as $asset): 
    $assetCollapseId = 'asset-'.$cli['cliente_id'].'-'.$asset['asset_id'];
?>
<div class="p-3 border-bottom">
<div class="d-flex justify-content-between align-items-center asset-header collapsed" data-bs-toggle="collapse" data-bs-target="#<?= $assetCollapseId ?>" aria-expanded="false">
<div class="fw-bold small"><i class="bi bi-hdd-stack me-1 text-primary"></i><?= esc($asset['descrizione']) ?> <span class="text-muted">[<?= esc($asset['codice']) ?>]</span> <?php if(!empty($asset['matricola'])): ?><span class="badge badge-matricola ms-2"><i class="bi bi-upc"></i> <?= esc($asset['matricola']) ?></span><?php endif; ?> <i class="bi bi-chevron-down collapse-icon ms-2"></i></div>
<span class="badge bg-light text-dark border"><?= count($asset['interventi']) ?> interventi</span>
</div>

<div class="collapse asset-collapse mt-3" id="<?= $assetCollapseId ?>">
<?php if($asset['interventi']): ?>
<div class="table-responsive">
<table class="table table-interventi table-sm mb-0">
<thead><tr>
<th style="width:55px">ID</th>
<th style="width:120px">Data Int.</th>
<th style="width:110px">Tecnico</th>
<th style="width:130px">Data Chiusura</th>
<th style="width:85px">Stato</th>
<th style="width:85px">Costo</th>
<th style="min-width:220px">Note</th>
</tr></thead>
<tbody>
<?php foreach($asset['interventi'] as $iv): 
    $iid = (int)($iv['intervento_id'] ?? $iv['id']);
    $noteId = 'note-'.$asset['asset_id'].'-'.$iid.'-'.uniqid();
    $nota = $iv['intervento_note'] ?? $iv['note'] ?? '';
    $hasNota = trim($nota)!=='';
    $preview = $hasNota ? mb_strimwidth(str_replace(["\r","\n"],' ', $nota),0,40,'...') : '';
?>
<tr class="intervento-row" onclick="openInterventoModal(<?= $iid ?>)">
<td><span class="badge bg-dark">#<?= $iid ?></span></td>
<td class="small"><?= esc(dataEuShort($iv['intervento_data'] ?? $iv['data_intervento'] ?? null)) ?></td>
<td class="small"><?= esc($iv['tecnico_nome'] ?? '-') ?></td>
<td class="small"><?php $ch=$iv['intervento_chiusura'] ?? $iv['data_chiusura'] ?? ''; echo $ch ? '<span class="badge bg-light border text-dark"><i class="bi bi-calendar-check me-1"></i>'.esc(dataEuShort($ch)).'</span>' : '<span class="small text-muted fst-italic">-</span>'; ?></td>
<td><?php $ris=(int)($iv['intervento_risolto']??$iv['risolto']??0); echo $ris===1?'<span class="badge badge-risolto-si"><i class="bi bi-check-circle"></i> Risolto</span>':'<span class="badge badge-risolto-no"><i class="bi bi-exclamation-circle"></i> Aperto</span>'; ?></td>
<td class="fw-bold">€ <?= number_format((float)($iv['intervento_costo']??$iv['costo']??0),2,',','.') ?></td>
<td onclick="event.stopPropagation()">
<?php if($hasNota): ?>
<button class="btn btn-outline-warning btn-note no-print" type="button" data-bs-toggle="collapse" data-bs-target="#<?= $noteId ?>" aria-expanded="false" onclick="event.stopPropagation()">
<i class="bi bi-chevron-down"></i> <span class="note-preview"><?= esc($preview) ?></span>
</button>
<div class="collapse note-collapse mt-2" id="<?= $noteId ?>">
<div class="note-box"><?= esc($nota) ?></div>
</div>
<div class="d-none d-print-block"><div class="note-box"><?= esc($nota) ?></div></div>
<?php else: ?>
<span class="small text-muted fst-italic">Nessuna nota</span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php else: ?><div class="small text-muted fst-italic mt-2">Nessun intervento.</div><?php endif; ?>
</div>
</div>
<?php endforeach; ?>
</div>
</div>
</div>
<?php endforeach; ?>
<?php if(!count($dati)): ?><div class="card-pro p-5 text-center text-muted">Nessun risultato</div><?php endif; ?>

<?php else: /* Vista asset */ ?>
<?php foreach($dati as $a): 
    $assetCollapseId = 'asset-view-'.md5((string)($a['codice'] ?? ''));
?>
<div class="card-pro mb-3 overflow-hidden">
<div class="p-3 d-flex justify-content-between align-items-center asset-header collapsed" data-bs-toggle="collapse" data-bs-target="#<?= $assetCollapseId ?>" aria-expanded="false" style="background:#f8fafc;border-bottom:1px solid #e2e8f0;cursor:pointer">
<div class="fw-bold small"><i class="bi bi-hdd-stack me-1"></i><?= esc($a['descrizione']) ?> [<?= esc($a['codice']) ?>] - <?= count($a['clienti'] ?? $a['clienti_collegati'] ?? []) ?> clienti <span class="text-muted fw-normal">(<?= esc(!empty($a['clienti_collegati']) ? implode(', ', array_values($a['clienti_collegati'])) : ($a['cliente_nome'] ?? '')) ?>)</span> <i class="bi bi-chevron-down collapse-icon ms-2"></i></div>
<div class="d-flex gap-2"><span class="badge bg-primary"><?= count($a['interventi']) ?> int - € <?= number_format((float)$a['tot_costo'],2,',','.') ?></span><span class="badge bg-light border text-dark no-print"><i class="bi bi-arrows-expand"></i></span></div>
</div>
<div class="collapse asset-collapse" id="<?= $assetCollapseId ?>">
<?php foreach(($a['clienti'] ?? []) as $cliU): ?>
<div class="p-2 px-3" style="background:#f8fafc;border-bottom:1px solid #e2e8f0">
<div class="fw-bold small"><i class="bi bi-building me-1"></i><?= esc($cliU['cliente_nome']) ?><?php if(!empty($cliU['matricole'])): ?> <span class="badge badge-matricola ms-1"><?= esc(implode(', ', $cliU['matricole'])) ?></span><?php endif; ?> <span class="badge bg-light border text-dark ms-1"><?= count($cliU['interventi']) ?> interventi</span></div>
</div>
<?php if(!empty($cliU['interventi'])): ?>
<div class="table-responsive">
<table class="table table-interventi table-sm mb-0">
<thead><tr><th>ID</th><th>Data Int.</th><th>Tecnico</th><th>Data Chiusura</th><th>Stato</th><th>Costo</th><th>Note</th></tr></thead>
<tbody>
<?php foreach($cliU['interventi'] as $iv):
    $iid = (int)($iv['intervento_id'] ?? $iv['id']);
    $noteId = 'note-a-'.md5((string)($a['codice'] ?? '')).'-'.$cliU['cliente_id'].'-'.$iid.'-'.uniqid();
    $nota = $iv['intervento_note'] ?? $iv['note'] ?? '';
    $hasNota = trim($nota)!=='';
    $preview = $hasNota ? mb_strimwidth(str_replace(["\r","\n"],' ', $nota),0,35,'...') : '';
?>
<tr class="intervento-row" onclick="openInterventoModal(<?= $iid ?>)">
<td>#<?= $iid ?></td>
<td><?= esc(dataEuShort($iv['intervento_data'] ?? $iv['data_intervento'] ?? null)) ?></td>
<td><?= esc($iv['tecnico_nome'] ?? '-') ?></td>
<td><?= esc(dataEuShort($iv['intervento_chiusura'] ?? $iv['data_chiusura'] ?? null)) ?></td>
<td><?= ((int)($iv['intervento_risolto']??$iv['risolto']??0)===1)?'<span class="badge badge-risolto-si">Risolto</span>':'<span class="badge badge-risolto-no">Aperto</span>' ?></td>
<td>€ <?= number_format((float)($iv['intervento_costo']??$iv['costo']??0),2,',','.') ?></td>
<td onclick="event.stopPropagation()">
<?php if($hasNota): ?>
<button class="btn btn-outline-warning btn-note no-print" data-bs-toggle="collapse" data-bs-target="#<?= $noteId ?>" onclick="event.stopPropagation()"><?= esc($preview) ?></button>
<div class="collapse note-collapse mt-1" id="<?= $noteId ?>"><div class="note-box"><?= esc($nota) ?></div></div>
<div class="d-none d-print-block"><div class="note-box"><?= esc($nota) ?></div></div>
<?php else: ?><span class="small text-muted">-</span><?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php else: ?><div class="small text-muted fst-italic px-3 py-2">Nessun intervento.</div><?php endif; ?>
<?php endforeach; ?>
<?php if(empty($a['clienti'])): ?><div class="small text-muted fst-italic px-3 py-2">Nessun cliente lo usa ancora.</div><?php endif; ?>
</div>
</div>
<?php endforeach; ?>
<?php endif; ?>
</div>

<!-- MODALE -->
<div class="modal fade" id="interventoModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header" style="background:#0f172a;color:#fff">
        <h5 class="modal-title"><i class="bi bi-tools me-2"></i>Dettaglio Intervento <span id="modalInterventoId" class="badge bg-info text-dark ms-2"></span></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body" id="modalBody"></div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Chiudi</button>
        <button type="button" class="btn btn-warning btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Stampa dettaglio</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
const interventiData = <?= json_encode($jsMap, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP|JSON_UNESCAPED_UNICODE) ?>;

function openInterventoModal(id){
  const iv = interventiData[id];
  if(!iv){ alert('Intervento non trovato'); return; }
  document.getElementById('modalInterventoId').textContent = '#'+id;
  const body = document.getElementById('modalBody');
  let html = '';
  html += '<div class="modal-section-title"><i class="bi bi-calendar3 me-1"></i> Date (formato europeo)</div>';
  html += fieldRow('Data Intervento', iv.data_intervento_eu || '-');
  html += fieldRow('Data Chiusura', iv.data_chiusura_eu && iv.data_chiusura_eu !== '-' ? iv.data_chiusura_eu : '<span class="text-muted fst-italic">Non chiuso</span>', true);
  html += '<div class="modal-section-title"><i class="bi bi-person-gear me-1"></i> Tecnico & Cliente</div>';
  html += fieldRow('Tecnico', iv.tecnico_nome || '-');
  html += fieldRow('Cliente ID', iv.cliente_id || '-');
  html += fieldRow('Accettatore', iv.accettatore || '-');
  html += '<div class="modal-section-title"><i class="bi bi-tag me-1"></i> Classificazione</div>';
  html += fieldRow('Servizio', iv.servizio_nome || '-');
  html += fieldRow('Tipo Intervento', iv.tipo_nome || '-');
  html += fieldRow('Stato', (parseInt(iv.intervento_risolto ?? iv.risolto ?? 0)===1 ? '✅ Risolto' : '⚠️ Aperto'));
  html += '<div class="modal-section-title"><i class="bi bi-currency-euro me-1"></i> Fatturazione</div>';
  html += fieldRow('Costo', '€ ' + (parseFloat(iv.intervento_costo ?? iv.costo ?? 0).toFixed(2)));
  html += fieldRow('Da Fatturare', iv.da_fatturare ? 'Sì' : 'No');
  html += fieldRow('Ore da Fatturare', iv.ore_da_fatturare || '0');
  html += '<div class="modal-section-title"><i class="bi bi-sticky me-1"></i> Note & Allegati</div>';
  html += fieldRow('Note', iv.intervento_note || iv.note || '<span class="text-muted">Nessuna nota</span>', true);
  html += fieldRow('Allegato', iv.allegato_path ? '<a href="'+escapeHtml(iv.allegato_path)+'" target="_blank">'+escapeHtml(iv.allegato_path)+'</a>' : '<span class="text-muted">-</span>', true);
  body.innerHTML = html;
  const modal = new bootstrap.Modal(document.getElementById('interventoModal'));
  modal.show();
}
function fieldRow(label, value, isHtml=false){
  const val = isHtml ? value : escapeHtml(String(value));
  return '<div class="row g-2 mb-2"><div class="col-4"><div class="modal-field-label">'+escapeHtml(label)+'</div></div><div class="col-8"><div class="modal-field-value">'+val+'</div></div></div>';
}
function escapeHtml(s){ return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

(() => {
  const input=document.getElementById('codice_asset_input');
  const box=document.getElementById('codice_suggestions');
  const clienteSelect=document.querySelector('select[name="cliente_id"]');
  let timer=null,last=[];
  function hide(){ box.style.display='none'; box.innerHTML=''; }
  function show(items){
    if(!items.length){ hide(); return; }
    box.innerHTML=items.map((it,i)=>`<button type="button" class="list-group-item list-group-item-action py-2" data-idx="${i}"><div class="fw-bold">${it.codice} ${it.matricola?'<span class="badge badge-matricola ms-1">'+escapeHtml(it.matricola)+'</span>':''} <span class="badge bg-light text-dark border ms-1">${it.cliente_nome||''}</span></div><div class="small text-muted">${escapeHtml(it.descrizione||'')}</div></button>`).join('');
    box.style.display='block';
  }
  async function search(q){
    const cid=clienteSelect ? clienteSelect.value : '';
    const res=await fetch(`?action=search_codice&q=${encodeURIComponent(q)}&cliente_id=${encodeURIComponent(cid)}`);
    const data=await res.json(); last=Array.isArray(data)?data:[]; show(last);
  }
  input?.addEventListener('input', e=>{ const q=e.target.value.trim(); clearTimeout(timer); if(q.length<1){ hide(); return; } timer=setTimeout(()=>search(q),250); });
  input?.addEventListener('focus', ()=>{ const q=input.value.trim(); if(q.length>=1) search(q); });
  box?.addEventListener('click', e=>{ const btn=e.target.closest('button[data-idx]'); if(!btn) return; const it=last[parseInt(btn.dataset.idx,10)]; if(it){ input.value=it.codice; hide(); } });
  document.addEventListener('click', e=>{ if(!box.contains(e.target) && e.target!==input) hide(); });
})();

function toggleAllClienti(expand){
  document.querySelectorAll('.cliente-collapse').forEach(el=>{
    const bs = bootstrap.Collapse.getOrCreateInstance(el, {toggle:false});
    if(expand) bs.show(); else bs.hide();
  });
}
function toggleAllAssets(expand){
  document.querySelectorAll('.asset-collapse').forEach(el=>{
    const bs = bootstrap.Collapse.getOrCreateInstance(el, {toggle:false});
    if(expand) bs.show(); else bs.hide();
  });
}
function toggleAllNotes(expand){
  document.querySelectorAll('.note-collapse').forEach(el=>{
    const bs = bootstrap.Collapse.getOrCreateInstance(el, {toggle:false});
    if(expand) bs.show(); else bs.hide();
  });
}

function stampaFiltrati(){
  // Espandi tutto per la stampa
  document.querySelectorAll('.cliente-collapse, .asset-collapse, .note-collapse').forEach(el=>{
    el.classList.add('show');
    const bs = bootstrap.Collapse.getOrCreateInstance(el, {toggle:false});
    bs.show();
  });
  // Attendi animazione poi stampa
  setTimeout(()=>{ window.print(); }, 500);
}

// Dopo la stampa, ripristina tutto collassato (opzionale)
window.addEventListener('afterprint', ()=>{
  // Non richiudiamo automaticamente per non confondere, ma puoi decommentare:
  // document.querySelectorAll('.cliente-collapse, .asset-collapse').forEach(el=>{
  //   const bs = bootstrap.Collapse.getOrCreateInstance(el, {toggle:false});
  //   bs.hide();
  // });
});
</script>
</body>
</html>

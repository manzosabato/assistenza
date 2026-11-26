<?php
declare(strict_types=1);
session_start();

// SICUREZZA SERVER-SIDE: se non sei loggato, non eseguire niente e torna a login.php
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php?redirect=PrevisioneClienteService.php');
    exit;
}

// V17 PHP 8.x FINAL SENIOR - DEFINITIVO - CLICK 100% + TUTTE LE RICHIESTE
// PHP 8.0+ - Fix: literal SQL + AllowDynamicProperties + form GET + JS blindato
ini_set('display_errors', '0');
error_reporting(E_ALL);
if(!file_exists(__DIR__.'/db.php')){ die('ERRORE: db.php non trovato in '.__DIR__); }
require __DIR__.'/db.php';
require __DIR__ . '/presenza.php';

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function dataEU(string $d, bool $withTime=false): string{ try{ $dt=new DateTimeImmutable($d); return $dt->format($withTime?'d/m/Y H:i':'d/m/Y'); }catch(Throwable $e){ return $d; } }
function legendaProb(int $p): array {
    if($p<=20) return ['label'=>'Molto bassa','icon'=>'🟢','bg'=>'#e8f5e9','color'=>'#2e7d32','border'=>'#a5d6a7','desc'=>'Chiamato da poco','azione'=>'Nessuna'];
    if($p<=50) return ['label'=>'Bassa','icon'=>'🟢','bg'=>'#d1e7dd','color'=>'#0f5132','border'=>'#a3cfbb','desc'=>'Entro media','azione'=>'Monitor'];
    if($p<=70) return ['label'=>'Media','icon'=>'🟡','bg'=>'#fff8e1','color'=>'#f57f17','border'=>'#ffe082','desc'=>'Inizio finestra','azione'=>'Contatto 15gg'];
    if($p<=85) return ['label'=>'Alta','icon'=>'🟠','bg'=>'#fce4ec','color'=>'#c2185b','border'=>'#f48fb1','desc'=>'Superata media','azione'=>'Chiamare'];
    return ['label'=>'Molto alta','icon'=>'🔴','bg'=>'#ffebee','color'=>'#b71c1c','border'=>'#ef9a9a','desc'=>'Ritardo','azione'=>'URGENTE'];
}
function legendaAff(float $a): array {
    if($a<30) return ['label'=>'Insufficiente','bg'=>'#ffebee','color'=>'#b71c1c','border'=>'#ef9a9a','desc'=>'<3 int.'];
    if($a<60) return ['label'=>'Media','bg'=>'#fff8e1','color'=>'#f57f17','border'=>'#ffe082','desc'=>'4-6 int.'];
    if($a<85) return ['label'=>'Buona','bg'=>'#e8f5e9','color'=>'#2e7d32','border'=>'#a5d6a7','desc'=>'7-10 regolari'];
    return ['label'=>'Ottima','bg'=>'#e0f2f1','color'=>'#00695c','border'=>'#80cbc4','desc'=>'10+ regolari'];
}
function legendaRisk(string $r): array {
    $m=['basso'=>['label'=>'BASSO','icon'=>'🟢','bg'=>'#e8f5e9','color'=>'#2e7d32','border'=>'#a5d6a7','desc'=>'Stabile','azione'=>'Nessun allarme'],'medio'=>['label'=>'MEDIO','icon'=>'🟡','bg'=>'#fff8e1','color'=>'#f57f17','border'=>'#ffe082','desc'=>'Aumentata','azione'=>'Monitorare'],'alto'=>['label'=>'ALTO','icon'=>'🟠','bg'=>'#fce4ec','color'=>'#c2185b','border'=>'#f48fb1','desc'=>'Accorciati','azione'=>'7gg'],'critico'=>['label'=>'CRITICO','icon'=>'🔴','bg'=>'#ffebee','color'=>'#b71c1c','border'=>'#ef9a9a','desc'=>'Peggioramento','azione'=>'Prioritario']];
    return $m[$r] ?? ['label'=>$r,'icon'=>'⚪','bg'=>'#f5f5f5','color'=>'#000','border'=>'#e0e0e0','desc'=>'','azione'=>''];
}

#[AllowDynamicProperties]
class PrevisioneClienteDTO{
    public int $cliente_id=0; public string $ragione_sociale=''; public int $totale_interventi=0;
    public string $primo_intervento=''; public string $ultimo_intervento='';
    public float $intervallo_medio_gg=0; public float $intervallo_mediano_gg=0; public float $intervallo_wma_gg=0; public float $intervallo_ema_gg=0;
    public float $dev_std_intervallo=0; public float $cv_intervallo=0; public float $trend_intervalli_slope=0;
    public float $iqr_intervallo=0; public float $mad_intervallo=0; public float $r2_intervalli=0; public float $r2_costo=0;
    public float $ltv_stimato=0; public float $arpm=0; public float $health_score=0; public float $seasonality_index=0;
    public float $giorni_da_ultimo=0; public float $costo_medio=0; public float $costo_mediano=0; public float $ore_medie=0; public float $costo_totale_storico=0; public float $costo_medio_mensile=0;
    public float $trend_costo_mensile=0; public string $trend_direzione=''; 
    public string $prossimo_intervento_previsto=''; public string $prossimo_intervento_min=''; public string $prossimo_intervento_max='';
    public int $probabilita_30gg=0; public int $probabilita_60gg=0; public int $probabilita_90gg=0;
    public array $previsione_fatturato=[]; public array $previsione_fatturato_conf=[];
    public array $breakdown_tipo=[]; public array $breakdown_servizio=[]; public array $storico_mensile=[]; public array $seasonal_pattern=[];
    public string $risk_level=''; public int $affidabilita=0; public int $stability_score=0; public int $churn_score=0;
    public function __construct(array $d){ foreach($d as $k=>$v) $this->$k=$v; }
}

class PrevisioneClienteService{
    private PDO $pdo;
    public function __construct(PDO $pdo){ $this->pdo=$pdo; }
    public function diag(): array {
        try{
            return [
                'clienti'=>(int)$this->pdo->query("SELECT COUNT(*) FROM clienti")->fetchColumn(),
                'interventi'=>(int)$this->pdo->query("SELECT COUNT(*) FROM interventi")->fetchColumn(),
                'interventi_12m'=>(int)$this->pdo->query("SELECT COUNT(*) FROM interventi WHERE data_intervento >= datetime('now','-12 months')")->fetchColumn(),
            ];
        }catch(Throwable $e){ return ['error'=>$e->getMessage()]; }
    }
    // FIX SENIOR: literal int - non placeholder
    public function listaClientiConInterventi(int $mesi=12, int $minInterventi=1): array {
        $mesi = max(1, min(120, $mesi)); $minInterventi = max(1, min(50, $minInterventi));
        $sql = "SELECT c.id, c.ragione_sociale, COUNT(i.id) as cnt FROM clienti c INNER JOIN interventi i ON i.cliente_id=c.id AND i.data_intervento >= datetime('now', '-{$mesi} months') GROUP BY c.id HAVING cnt >= {$minInterventi} ORDER BY c.ragione_sociale ASC";
        try{ return $this->pdo->query($sql)->fetchAll(); }catch(Throwable $e){ return []; }
    }
    public function listaTutti(): array {
        try{ return $this->pdo->query("SELECT c.id, c.ragione_sociale, COUNT(i.id) as cnt FROM clienti c INNER JOIN interventi i ON i.cliente_id=c.id GROUP BY c.id ORDER BY c.ragione_sociale ASC")->fetchAll(); }catch(Throwable $e){ return []; }
    }
    public function perCliente(int $cid, int $mesi=12, int $minInterventi=1): ?PrevisioneClienteDTO{
        $c=$this->getCliente($cid); if(!$c) throw new InvalidArgumentException("Cliente $cid non trovato");
        $interv=$this->getInterv($cid,$mesi); if(count($interv)<1) return null; if(count($interv)<$minInterventi) return null;
        $date=array_map(fn($r)=>new DateTimeImmutable($r['data_intervento']),$interv); usort($date, fn($a,$b)=> $a <=> $b);
        $intervalli=[]; for($i=1;$i<count($date);$i++) $intervalli[]=(float)$date[$i]->diff($date[$i-1])->days;
        if(empty($intervalli)){ $media=30; $mediana=30; $dev=0; $wma=30; $ema=30; $slopeInt=0; $iqr=0; $mad=0; $r2=0; }
        else{ $media=$this->media($intervalli); $mediana=$this->mediana($intervalli); $dev=$this->devStd($intervalli,$media); $wma=$this->wma($intervalli); $ema=$this->ema($intervalli,0.35); $slopeInt=$this->slope(range(1,count($intervalli)), $intervalli); $iqr=$this->iqr($intervalli); $mad=$this->mad($intervalli); $r2=$this->rSquared(range(1,count($intervalli)), $intervalli); }
        $cv=$media>0?$dev/$media:0;
        $costi=array_map(fn($v)=>(float)$v, array_column($interv,'costo')); $ore=array_map(fn($v)=>(float)$v, array_column($interv,'ore_da_fatturare'));
        $cMed=$this->media($costi); $cMediana=$this->mediana($costi); $oreM=$this->media($ore); $tot=array_sum($costi);
        $storico=$this->getStorico($cid,$mesi); $costiMens=array_map('floatval', array_column($storico,'totale_costo'));
        $mesiArr=range(1,max(1,count($costiMens))); $slopeCosto=count($costiMens)>=3?$this->slope($mesiArr,$costiMens):0.0; $r2Costo=count($costiMens)>=3?$this->rSquared($mesiArr,$costiMens):0.0;
        $cMens=$this->media($costiMens) ?: ($tot/max(1,$mesi)); $trend=$slopeCosto>($cMens*0.05)?'crescente':($slopeCosto<(-$cMens*0.05)?'decrescente':'stabile');
        $ultima=end($date); $daUlt=(float)(new DateTimeImmutable())->diff($ultima)->days;
        $base=(0.40*$wma+0.35*$ema+0.25*$media); if($base<3) $base=$media; $gg=max(7,$base+$slopeInt*1.5);
        $pross=$ultima->modify('+'.round($gg).' days'); $devSafe=max($dev,$media*0.2,5);
        $prossMin=$ultima->modify('+'.round(max(3,$gg-$devSafe)).' days'); $prossMax=$ultima->modify('+'.round($gg+$devSafe).' days');
        $p30=$this->probNormCDF($daUlt,$media,$devSafe,30); $p60=$this->probNormCDF($daUlt,$media,$devSafe,60); $p90=$this->probNormCDF($daUlt,$media,$devSafe,90);
        $fatt=$this->fattEvoluto($cMens,$slopeCosto,$gg,$cMed,$devSafe); $seasonal=$this->seasonalPattern($storico);
        $aff=$this->affidabilitaEvoluta(count($interv),$cv); $stab=$this->stability($cv,$slopeInt); $churn=$this->churn($daUlt,$media);
        $ltv=$cMens*12*($aff/100)*($stab/100)*1.2; $health=round($aff*0.4+$stab*0.4+(100-$churn)*0.2);
        return new PrevisioneClienteDTO([
            'cliente_id'=>$cid,'ragione_sociale'=>$c['ragione_sociale'],'totale_interventi'=>count($interv),
            'primo_intervento'=>$date[0]->format('Y-m-d'),'ultimo_intervento'=>$ultima->format('Y-m-d H:i:s'),
            'intervallo_medio_gg'=>round($media,1),'intervallo_mediano_gg'=>round($mediana,1),'intervallo_wma_gg'=>round($wma,1),'intervallo_ema_gg'=>round($ema,1),
            'dev_std_intervallo'=>round($dev,1),'cv_intervallo'=>round($cv,3),'trend_intervalli_slope'=>round($slopeInt,3),
            'iqr_intervallo'=>round($iqr,1),'mad_intervallo'=>round($mad,1),'r2_intervalli'=>round($r2,3),'r2_costo'=>round($r2Costo,3),
            'ltv_stimato'=>round($ltv,2),'arpm'=>round($cMens,2),'health_score'=>$health,'seasonality_index'=>round($this->seasonalityIndex($seasonal),2),
            'giorni_da_ultimo'=>round($daUlt,0),'costo_medio'=>round($cMed,2),'costo_mediano'=>round($cMediana,2),'ore_medie'=>round($oreM,2),
            'costo_totale_storico'=>round($tot,2),'costo_medio_mensile'=>round($cMens,2),'trend_costo_mensile'=>round($slopeCosto,2),'trend_direzione'=>$trend,
            'prossimo_intervento_previsto'=>$pross->format('Y-m-d'),'prossimo_intervento_min'=>$prossMin->format('Y-m-d'),'prossimo_intervento_max'=>$prossMax->format('Y-m-d'),
            'probabilita_30gg'=>$p30,'probabilita_60gg'=>$p60,'probabilita_90gg'=>$p90,
            'previsione_fatturato'=>$fatt['centrale'],'previsione_fatturato_conf'=>$fatt['confidenza'],
            'breakdown_tipo'=>$this->getBreak($cid,'tipo_id','tipi_intervento','tipo',$mesi),'breakdown_servizio'=>$this->getBreak($cid,'servizio_id','servizi','nome_servizio',$mesi),
            'storico_mensile'=>$storico,'seasonal_pattern'=>$seasonal,
            'risk_level'=>$this->riskEvoluto($intervalli,$trend,$daUlt,$media,$slopeInt,$cv),'affidabilita'=>$aff,'stability_score'=>$stab,'churn_score'=>$churn
        ]);
    }
    public function perTutti(int $mesi=12, int $minInterventi=2, ?int $clienteId=null): array{
        $mesi=max(1,min(120,$mesi)); $minInterventi=max(1,min(50,$minInterventi));
        if($clienteId){ try{ $dto=$this->perCliente($clienteId,$mesi,$minInterventi); return $dto?[$dto]:[]; }catch(Throwable $e){ return []; } }
        $sql="SELECT c.id FROM clienti c INNER JOIN interventi i ON i.cliente_id=c.id AND i.data_intervento >= datetime('now', '-{$mesi} months') GROUP BY c.id HAVING COUNT(i.id)>={$minInterventi} ORDER BY c.ragione_sociale";
        try{ $ids=$this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN); }catch(Throwable $e){ $ids=[]; }
        if(empty($ids)){
            $sql2="SELECT c.id FROM clienti c INNER JOIN interventi i ON i.cliente_id=c.id GROUP BY c.id HAVING COUNT(i.id)>={$minInterventi} ORDER BY c.ragione_sociale";
            try{ $ids=$this->pdo->query($sql2)->fetchAll(PDO::FETCH_COLUMN); }catch(Throwable $e){ $ids=[]; }
        }
        $out=[]; foreach($ids as $id){ try{ $dto=$this->perCliente((int)$id,$mesi,$minInterventi); if($dto) $out[]=$dto; }catch(Throwable $e){} }
        if(empty($out) && $minInterventi>1){
            $sql3="SELECT c.id FROM clienti c INNER JOIN interventi i ON i.cliente_id=c.id AND i.data_intervento >= datetime('now', '-{$mesi} months') GROUP BY c.id HAVING COUNT(i.id)>=1 ORDER BY c.ragione_sociale";
            try{ $ids3=$this->pdo->query($sql3)->fetchAll(PDO::FETCH_COLUMN); foreach($ids3 as $id){ try{ $dto=$this->perCliente((int)$id,$mesi,1); if($dto) $out[]=$dto; }catch(Throwable $e){} } }catch(Throwable $e){}
        }
        return $out;
    }
    private function getCliente(int $id){ $s=$this->pdo->prepare("SELECT * FROM clienti WHERE id=:id"); $s->execute([':id'=>$id]); return $s->fetch()?:null; }
    private function getInterv(int $cid,int $mesi){ $mesi=max(1,min(120,$mesi)); $s=$this->pdo->prepare("SELECT * FROM interventi WHERE cliente_id=:cid AND data_intervento >= datetime('now', '-{$mesi} months') ORDER BY data_intervento ASC"); $s->execute([':cid'=>$cid]); return $s->fetchAll(); }
    private function getStorico(int $cid,int $mesi){ $mesi=max(1,min(120,$mesi)); $s=$this->pdo->prepare("SELECT strftime('%Y-%m',data_intervento) as mese, COUNT(*) as num, SUM(costo) as totale_costo FROM interventi WHERE cliente_id=:cid AND data_intervento >= datetime('now', '-{$mesi} months') GROUP BY strftime('%Y-%m',data_intervento) ORDER BY mese ASC"); $s->execute([':cid'=>$cid]); return $s->fetchAll(); }
    private function getBreak(int $cid,string $fk,string $join,string $label,int $mesi){ $mesi=max(1,min(120,$mesi)); $s=$this->pdo->prepare("SELECT j.{$label} as label, COUNT(*) as cnt FROM interventi i LEFT JOIN {$join} j ON j.id=i.{$fk} WHERE i.cliente_id=:cid AND i.data_intervento >= datetime('now', '-{$mesi} months') GROUP BY i.{$fk} ORDER BY cnt DESC"); $s->execute([':cid'=>$cid]); return $s->fetchAll(); }
    private function media(array $v): float{ return count($v)?array_sum($v)/count($v):0.0; }
    private function mediana(array $v): float{ if(!count($v)) return 0.0; sort($v); $c=count($v); $m=intdiv($c,2); return $c%2?(float)$v[$m]:($v[$m-1]+$v[$m])/2; }
    private function devStd(array $v,float $m): float{ if(count($v)<2) return 0.0; $s=0.0; foreach($v as $x) $s+=pow($x-$m,2); return sqrt($s/(count($v)-1)); }
    private function wma(array $v): float{ $n=count($v); if($n==0) return 0; $sum=0;$wSum=0; foreach($v as $i=>$val){ $w=$i+1; $sum+=$val*$w; $wSum+=$w; } return $wSum? $sum/$wSum : $this->media($v); }
    private function ema(array $v,float $alpha): float{ if(empty($v)) return 0; $ema=$v[0]; for($i=1;$i<count($v);$i++) $ema=$alpha*$v[$i]+(1-$alpha)*$ema; return $ema; }
    private function slope(array $x,array $y): float{ $n=count($x); if($n<2) return 0.0; $mx=$this->media($x); $my=$this->media($y); $num=0;$den=0; for($i=0;$i<$n;$i++){ $num+=($x[$i]-$mx)*($y[$i]-$my); $den+=pow($x[$i]-$mx,2);} return $den==0?0:$num/$den; }
    private function percentile(array $v,float $p): float{ if(empty($v)) return 0; sort($v); $n=count($v); $idx=($p/100)*($n-1); $lo=(int)floor($idx); $hi=(int)ceil($idx); if($lo==$hi) return $v[$lo]; return $v[$lo]+($v[$hi]-$v[$lo])*($idx-$lo); }
    private function iqr(array $v): float{ if(count($v)<4) return 0; return $this->percentile($v,75)-$this->percentile($v,25); }
    private function mad(array $v): float{ if(empty($v)) return 0; $med=$this->mediana($v); $devs=array_map(fn($x)=>abs($x-$med),$v); return $this->mediana($devs); }
    private function rSquared(array $x,array $y): float{ $n=count($x); if($n<3) return 0; $mx=$this->media($x); $my=$this->media($y); $slope=$this->slope($x,$y); $intercept=$my-$slope*$mx; $ssTot=0;$ssRes=0; for($i=0;$i<$n;$i++){ $ssTot+=pow($y[$i]-$my,2); $yPred=$slope*$x[$i]+$intercept; $ssRes+=pow($y[$i]-$yPred,2); } if($ssTot==0) return 0; return max(0,min(1,1-$ssRes/$ssTot)); }
    private function seasonalityIndex(array $pattern): float{ $vals=array_values($pattern); if(empty($vals)) return 0; $avg=$this->media($vals); if($avg==0) return 0; return max($vals)/$avg; }
    private function erfApprox(float $x): float{ $a1=0.254829592;$a2=-0.284496736;$a3=1.421413741;$a4=-1.453152027;$a5=1.061405429;$p=0.3275911;$sign=$x<0?-1:1;$x=abs($x);$t=1/(1+$p*$x);$y=1-((((($a5*$t+$a4)*$t)+$a3)*$t+$a2)*$t+$a1)*$t*exp(-$x*$x);return $sign*$y; }
    private function normCDF(float $x,float $mean,float $sd): float{ if($sd<=0) return $x>=$mean?1.0:0.0; $z=($x-$mean)/($sd*sqrt(2)); return 0.5*(1+$this->erfApprox($z)); }
    private function probNormCDF(float $daUlt,float $mean,float $dev,int $oriz): int{ if($mean<=0) return 50; $p=$this->normCDF($daUlt+$oriz,$mean,max(5,$dev)); if($daUlt>$mean) $p=max($p,0.6+min(0.35,($daUlt-$mean)/($mean*1.5))*0.5); return (int)round(max(3,min(97,$p*100))); }
    private function fattEvoluto(float $mm,float $sl,float $int,float $cm,float $dev): array{ $c=[];$conf=[]; foreach([3,6,12] as $m){ $st=0; for($i=1;$i<=$m;$i++) $st+=max(0,$mm+$sl*$i); $num=$int>0?($m*30/max(5,$int)):0; $base=$st*0.65+($num*$cm)*0.35; $c["{$m}m"]=round($base,2); $conf["{$m}m"]=['low'=>round($base*0.75,2),'high'=>round($base*1.25+$dev*2,2)]; } return ['centrale'=>$c,'confidenza'=>$conf]; }
    private function seasonalPattern(array $storico): array{ $by=['01'=>0,'02'=>0,'03'=>0,'04'=>0,'05'=>0,'06'=>0,'07'=>0,'08'=>0,'09'=>0,'10'=>0,'11'=>0,'12'=>0]; foreach($storico as $r){ $m=substr($r['mese'],5,2); if(isset($by[$m])) $by[$m]+=(int)$r['num']; } return $by; }
    private function riskEvoluto(array $intervalli,string $trend,float $daUlt,float $media,float $slopeInt,float $cv): string{ $s=0; if($daUlt>$media*1.3) $s+=2; if($daUlt>$media*1.8) $s+=2; if($trend==='crescente') $s+=1; if($slopeInt<-2) $s+=2; if($slopeInt<-0.5) $s+=1; if($cv>0.8) $s+=1; if($s>=6) return 'critico'; if($s>=4) return 'alto'; if($s>=2) return 'medio'; return 'basso'; }
    private function affidabilitaEvoluta(int $n,float $cv): int{ $cs=min(50,$n*5); $cvS=max(0,(1-min(1.2,$cv))*50); $s=$cs+$cvS; if($n==1) $s=20; if($n==2) $s=min($s,35); return (int)round(max(5,min(98,$s))); }
    private function stability(float $cv,float $slope): int{ $s=100-min(80,$cv*100)-min(20,abs($slope)*3); return (int)max(5,min(95,round($s))); }
    private function churn(float $daUlt,float $media): int{ if($media<=0) return 50; $r=$daUlt/$media; if($r<0.8) return 10; if($r<1.2) return 30; if($r<1.8) return 65; return 85; }
}

$mesi = max(3,min(120,(int)($_GET['mesi'] ?? 12)));
$minInt = max(1,min(50,(int)($_GET['min_int'] ?? 2)));
$clienteFiltro = isset($_GET['cliente_id']) && $_GET['cliente_id']!=='' ? (int)$_GET['cliente_id'] : null;
$service = new PrevisioneClienteService($pdo);
$diag = $service->diag();
$listaClienti = $service->listaClientiConInterventi($mesi,$minInt);
if(empty($listaClienti)) $listaClienti = $service->listaTutti();
$tutti = $service->perTutti($mesi,$minInt,$clienteFiltro);
$clienteFiltroNome = '';
if($clienteFiltro){ foreach($listaClienti as $lc){ if((int)$lc['id']===$clienteFiltro){ $clienteFiltroNome=$lc['ragione_sociale']; break; } } }

if(isset($_GET['export']) && $_GET['export']==='csv'){
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=previsionale.csv'); echo "\xEF\xBB\xBF";
    $out=fopen('php://output','w'); fputcsv($out,['Cliente','ID','TotInt','Prossimo','Media','WMA','EMA','IQR','MAD','R2','P30','Aff','Health','Rischio','LTV'],';');
    foreach($tutti as $r){ fputcsv($out,[$r->ragione_sociale,$r->cliente_id,$r->totale_interventi,$r->prossimo_intervento_previsto,$r->intervallo_medio_gg,$r->intervallo_wma_gg,$r->intervallo_ema_gg,$r->iqr_intervallo,$r->mad_intervallo,$r->r2_intervalli,$r->probabilita_30gg,$r->affidabilita,$r->health_score,$r->risk_level,$r->ltv_stimato],';'); } fclose($out); exit;
}
if(isset($_GET['json_id'])){
    header('Content-Type: application/json; charset=utf-8');
    try{
        $id = (int)$_GET['json_id'];
        $dto=$service->perCliente($id,$mesi,$minInt);
        if($dto===null) $dto=$service->perCliente($id,$mesi,1);
        if($dto===null) $dto=$service->perCliente($id,120,1);
        if($dto===null) throw new RuntimeException('Cliente ID '.$id.' - nessun intervento trovato nel periodo '.$mesi.' mesi (prova con Tutti 10 anni e min 1)');
        $out=(array)$dto; $out['primo_eu']=dataEU($dto->primo_intervento); $out['ultimo_eu']=dataEU($dto->ultimo_intervento,true);
        $out['prossimo_eu']=dataEU($dto->prossimo_intervento_previsto); $out['prossimo_min_eu']=dataEU($dto->prossimo_intervento_min); $out['prossimo_max_eu']=dataEU($dto->prossimo_intervento_max);
        $out['legenda_prob_30']=legendaProb($dto->probabilita_30gg); $out['legenda_prob_60']=legendaProb($dto->probabilita_60gg); $out['legenda_prob_90']=legendaProb($dto->probabilita_90gg); $out['legenda_aff']=legendaAff($dto->affidabilita); $out['legenda_risk']=legendaRisk($dto->risk_level);
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
    }catch(Throwable $e){ http_response_code(400); echo json_encode(['error'=>$e->getMessage()]); }
    exit;
}
?>
<!DOCTYPE html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Previsionale V34 FIX openLegenda</title>
<script>
// FIX SENIOR - funzioni globali definite prima di tutto, non possono fallire
function openLegenda(){ var m=document.getElementById('modalLegenda'); if(m){ m.style.setProperty('display','flex','important'); m.className='modal-bg open'; } }
function closeLegenda(){ var m=document.getElementById('modalLegenda'); if(m){ m.style.setProperty('display','none','important'); m.className='modal-bg'; } if(location.hash==='#modalLegenda'){ history.replaceState(null,'',location.pathname+location.search); } }
window.openLegenda=openLegenda; window.closeLegenda=closeLegenda;
</script>
<style>
body{font-family:Arial,sans-serif;background:#f6f7fb;margin:0;padding:22px;color:#111827}
.card{background:#fff;border-radius:20px;padding:18px;box-shadow:0 10px 30px rgba(0,0,0,.06);margin-bottom:18px;border:1px solid rgba(0,0,0,.05)}
.btn{padding:11px 18px;border-radius:12px;border:0;background:#4f46e5;color:#fff;font-weight:800;cursor:pointer;pointer-events:auto;position:relative;z-index:2}
.btn-ghost{background:#fff;color:#111827;border:1.5px solid #e5e7eb;pointer-events:auto;position:relative;z-index:2;cursor:pointer}
.badge{padding:6px 12px;border-radius:999px;font-size:11px;font-weight:900;text-transform:uppercase;border:1.8px solid;display:inline-flex}
.table-wrap{overflow-y:auto;overflow-x:hidden;border-radius:16px;border:1px solid #e5e7eb;max-height:calc(100vh - 220px)}
  th{position:sticky;top:0;z-index:20;background:#f9fafb;box-shadow:0 1px 0 #e5e7eb}
    /* Scroll solo per lista, solo verticale */
  .table-wrap::-webkit-scrollbar:horizontal{display:none;height:0}
  .table-wrap::-webkit-scrollbar:vertical{width:8px}
  .table-wrap::-webkit-scrollbar-thumb{background:#d1d5db;border-radius:8px}

  tbody tr:nth-child(even){background:#f8fafc}
  tbody tr:nth-child(odd){background:#ffffff}
  tbody tr:hover{background:#eef2ff !important;box-shadow:inset 0 0 0 1px #c7d2fe;transform:scale(1.001);transition:all 0.15s ease}
  tbody tr{transition:all 0.15s ease}

table{width:100%;border-collapse:separate;border-spacing:0;font-size:14px;background:#fff}
th{background:#f9fafb;font-size:11px;text-transform:uppercase;color:#6b7280;padding:12px 10px;border-bottom:1px solid #e5e7eb;text-align:left;cursor:pointer}
td{padding:12px 10px;border-bottom:1px solid #f1f5f9}
.small{font-size:12px;color:#6b7280}
.modal-bg{display:none;position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:9999;align-items:flex-start;justify-content:center;padding:18px;overflow:auto;pointer-events:none}
.modal-bg.open{pointer-events:auto;display:flex}

.modal{max-width:1100px;width:100%;background:#fff;border-radius:24px;padding:22px;margin:auto;pointer-events:auto;position:relative;z-index:2}
.close{float:right;background:#f3f4f6;padding:7px 14px;border-radius:12px;cursor:pointer;font-weight:800;border:1px solid #e5e7eb;pointer-events:auto;position:relative;z-index:10}
.chip{display:inline-flex;background:#f3f4f6;border:1px solid #e5e7eb;border-radius:999px;padding:6px 10px;font-size:12px;font-weight:700}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:14px}
.legend-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px}
.legend-card{background:#fff;border-radius:16px;padding:14px;border:1px solid #e5e7eb}
.autocomplete-wrap{position:relative}
.autocomplete-dropdown{position:absolute;top:100%;left:0;right:0;z-index:200;background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;box-shadow:0 12px 30px rgba(0,0,0,.12);max-height:280px;overflow:auto;display:none;margin-top:6px}
.autocomplete-dropdown.open{display:block}
.ac-item{padding:10px 14px;cursor:pointer;display:flex;justify-content:space-between;border-bottom:1px solid #f3f4f6}
.ac-item:hover{background:#eef2ff}
.filters{display:flex;gap:10px;flex-wrap:wrap;align-items:end}
.filters .f{display:flex;flex-direction:column;gap:6px;min-width:170px}
.filters label{font-size:11px;font-weight:800;text-transform:uppercase;color:#6b7280}
input,select{padding:11px 14px;border:1.5px solid #e5e7eb;border-radius:12px;font-size:14px;background:#fff}
  /* Nasconde barra orizzontale */
  .table-wrap::-webkit-scrollbar:horizontal{display:none;height:0}
  *{scrollbar-width:thin}
</style>
</head>
<body>

<h1>Previsionale Clienti </h1>
<div class="small" style="margin-bottom:18px"><?= count($tutti) ?> risultati - DB clienti <?= $diag['clienti']??'?' ?> int <?= $diag['interventi']??'?' ?> - Mesi <?= h((string)$mesi) ?> Min <?= h((string)$minInt) ?> - PHP 8.x - Fix literal SQL + form GET</div>

<form method="GET" id="filterForm" class="card">
  <div class="filters">
    <div class="f autocomplete-wrap" style="min-width:360px;flex:1">
      <label for="clienteSearch">Cerca cliente (dropdown chiude)</label>
      <input id="clienteSearch" type="text" autocomplete="off" placeholder="Scrivi..." value="<?= h($clienteFiltroNome) ?>">
      <input type="hidden" name="cliente_id" id="clienteSel" value="<?= $clienteFiltro ? h((string)$clienteFiltro) : '' ?>">
      <div id="clienteDropdown" class="autocomplete-dropdown"></div>
      <span class="small" id="selectedLabel"><?= $clienteFiltroNome ? 'Selezionato: '.h($clienteFiltroNome) : 'Tutti i clienti' ?></span>
    </div>
    <div class="f"><label for="mesiSel">Periodo</label><select name="mesi" id="mesiSel"><?php foreach([6,12,24,36,48,120] as $m): ?><option value="<?= $m ?>" <?= $mesi==$m?'selected':'' ?>><?= $m>=120?'Tutti (10 anni)':'Ultimi '.$m.' mesi' ?></option><?php endforeach; ?></select></div>
    <div class="f"><label for="minIntSel">Min interventi</label><input name="min_int" id="minIntSel" type="number" min="1" max="50" value="<?= h((string)$minInt) ?>"></div>
    <div class="f"><label>&nbsp;</label><button type="submit" class="btn" id="btnApplica">Applica filtri</button></div>
    <div class="f"><label>&nbsp;</label><button type="button" class="btn btn-ghost" id="btnLegenda" onclick="openLegenda(); return false;" style="pointer-events:auto;position:relative;z-index:9999">Legenda</button> <button type="button" class="btn btn-ghost" id="btnExport">Excel</button></div>
  </div>
</form>

<?php if(empty($tutti)): ?>
<div class="card" style="border:2px dashed #f59e0b;background:#fffbeb"><b>Nessun risultato</b><br><span class="small">Prova Tutti 10 anni min 1</span><br><br><a href="?mesi=120&min_int=1" class="btn btn-ghost">Mostra tutto</a></div>
<?php endif; ?>

<div class="card" style="padding:0">
  <div style="padding:16px 18px"><b>Previsioni (<?= count($tutti) ?>)</b> - Click su Apri per dettaglio con IQR/MAD/R2/LTV/Health</div>
  <div class="table-wrap">
  <table id="tabella"><thead><tr><th data-tooltip="Cliente: nome cliente. Passa il mouse qui per spiegazione. Clicca per ordinare.">Cliente</th><th data-tooltip="Ultimo: data ultimo intervento. Giorni da ultimo = quanto tempo è passato. Serve per P30/P60/P90.">Ultimo</th><th data-tooltip="Prossimo: data prevista prossimo intervento = 40% WMA + 35% EMA + 25% Media + correzione trend. Range = forchetta di confidenza +/- Deviazione.">Prossimo</th><th data-tooltip="WMA 8.7 = Media Pesata: dà più peso agli ultimi. Se WMA 8.7 è più bassa della Media, ritmo in accelerazione.\nEMA 9.6 = Media Esponenziale α=0.35: ancora più reattiva.\nIQR 7 = 50% centrale degli intervalli largo 7gg → abbastanza regolare.\nMAD 4 = scarto mediano 4gg → molto stabile.\nR2 0.126 = trend debole, comportamento casuale.">WMA/EMA + IQR/MAD</th><th data-tooltip="P30/P60/P90 = probabilità che richiami entro 30/60/90 giorni. Calcolata con curva normale. 0-20% Molto bassa (non chiamare), 51-70% Media (contatta in 15gg), 86-100% Molto alta (URGENTE, in ritardo).">P30 / P60 / P90</th><th data-tooltip="Affidabilità % = quanto puoi fidarti della previsione. 1 intervento=20% poco, 10+ regolari=95% ottima. Health = salute complessiva = Aff*0.4 + Stabilità*0.4 + (100-Churn)*0.2. >80 sano e fedele.">Aff + Health</th><th id="thRischio" data-tooltip="Rischio = punteggio ritardo + trend peggioramento + irregolarità. BASSO stabile, MEDIO monitorare, ALTO contatta entro 7gg, CRITICO prioritario. Clicca per ordinare.">Rischio</th><th data-tooltip="LTV = quanto ti farà fatturare nei prossimi 12 mesi = ARPM*12 * Aff * Stabilità. ARPM = media € al mese che ti porta. LTV>2000 = alto valore.">LTV</th><th data-tooltip="Dettaglio apre storia completa per servizio e consigli pratici.">Dettaglio</th></tr></thead>
  <tbody>
  <?php foreach($tutti as $r): $lp=legendaProb($r->probabilita_30gg); $la=legendaAff($r->affidabilita); $lr=legendaRisk($r->risk_level); ?>
  <tr data-risk="<?= ['basso'=>1,'medio'=>2,'alto'=>3,'critico'=>4][$r->risk_level]??0 ?>" data-p30="<?= $r->probabilita_30gg ?>">
    <td><b data-tooltip="Nome cliente"><?= h($r->ragione_sociale) ?></b><br><span class="small" title="ID <?= $r->cliente_id ?> | Totale <?= $r->totale_interventi ?> interventi in <?= $mesi ?> mesi\n\n- CV (<?= $r->cv_intervallo ?>) = Dev/Media: misura regolarità. <0.3 cliente orologio (chiama sempre ogni tot giorni uguali), 0.3-0.6 normale, >0.8 disordinato/imprevedibile.\n- IQR (<?= $r->iqr_intervallo ?>) = differenza tra 75° e 25° percentile: versione robusta della Deviazione, ignora valori anomali.\n- MAD (<?= $r->mad_intervallo ?>) = ancora più robusta, se piccola = regolarissimo.">ID <?= $r->cliente_id ?> | <?= $r->totale_interventi ?> int | CV <?= $r->cv_intervallo ?> IQR <?= $r->iqr_intervallo ?></span></td>
    <td><span data-tooltip="Data ultimo intervento che ha fatto"><?= h(dataEU($r->ultimo_intervento,true)) ?></span><br><span class="small" data-tooltip="Quanti giorni sono passati dall ultimo intervento ad oggi. Serve per calcolare P30/P60/P90 e Churn."><?= $r->giorni_da_ultimo ?> gg fa</span></td>
    <td><b data-tooltip="Data prevista prossimo intervento = 40% WMA + 35% EMA + 25% Media + correzione trend. Minimo 7 giorni."><?= h(dataEU($r->prossimo_intervento_previsto)) ?></b><br><span class="small" data-tooltip="Forchetta di confidenza: Prossimo +/- Deviazione Standard. Es. 12/05 con range 08/05-16/05 = probabilmente chiamera tra 08 e 16 maggio."><?= h(dataEU($r->prossimo_intervento_min)) ?> -> <?= h(dataEU($r->prossimo_intervento_max)) ?></span></td>
    <td><span class="chip" title="WMA (Media Pesata) = <?= $r->intervallo_wma_gg ?> giorni\n\nCos'è: è la media dei giorni tra le chiamate, ma dà più peso alle ultime. Se ultimamente il cliente ti chiama più spesso (es. da 60gg a 30gg), WMA si abbassa subito.\n\nCome leggerla: WMA 30gg = in media, dando più importanza agli ultimi, ti chiama ogni 30 giorni. Se WMA è molto più bassa della Media, il ritmo si sta accelerando.">WMA <?= $r->intervallo_wma_gg ?></span> <span class="chip" title="EMA (Media Esponenziale, alpha 0.35) = <?= $r->intervallo_ema_gg ?> giorni\n\nCos'è: simile a WMA, ma ancora più reattiva. Se il cliente cambia ritmo all'improvviso, EMA lo capisce prima.\n\nFormula: 40% WMA + 35% EMA + 25% Media + correzione trend = data prevista prossimo intervento.">EMA <?= $r->intervallo_ema_gg ?></span><br><span class="small">IQR <?= $r->iqr_intervallo ?> MAD <?= $r->mad_intervallo ?> R2 <?= $r->r2_intervalli ?></span></td>
    <td><span class="badge" style="background:<?= h($lp['bg']) ?>;color:<?= h($lp['color']) ?>;border-color:<?= h($lp['border']) ?>" title="P30 = <?= $r->probabilita_30gg ?>%\n\nCos'è: probabilità che questo cliente ti richiami entro 30 giorni da oggi. Calcolata con la campana di Gauss confrontando giorni passati dall'ultimo vs media storica.\n\nCome leggerla:\n- 0-20% Molto bassa (verde): chiamato da poco, non chiamare\n- 21-50% Bassa (verde chiaro): nei tempi, monitor\n- 51-70% Media (giallo): sta entrando nella finestra, contatta in 15gg\n- 71-85% Alta (arancione): ha superato la media, chiamalo questa settimana\n- 86-100% Molto alta (rosso): in ritardo di <?= $r->giorni_da_ultimo ?> giorni vs media <?= $r->intervallo_medio_gg ?>gg, URGENTE">P30 <?= $r->probabilita_30gg ?>%</span><br><span class="small" data-tooltip="P60 = probabilita che richiami entro 60 giorni. P90 = entro 90 giorni. Calcolati con curva normale.">P60 <?= $r->probabilita_60gg ?>% | P90 <?= $r->probabilita_90gg ?>%</span></td>
    <td><span class="badge" style="background:<?= h($la['bg']) ?>;color:<?= h($la['color']) ?>;border-color:<?= h($la['border']) ?>" data-tooltip="Affidabilita = quanto puoi fidarti della previsione. Dipende da quanti interventi ha e da quanto e regolare (CV). 1 intervento=20% poco affidabile, 10+ regolari=95% ottima."><?= $r->affidabilita ?>% <?= h($la['label']) ?></span><br><span class="small">Health <?= $r->health_score ?>%</span></td>
    <td><span class="badge" style="background:<?= h($lr['bg']) ?>;color:<?= h($lr['color']) ?>;border-color:<?= h($lr['border']) ?>" data-tooltip="Rischio = punteggio che somma ritardo + trend in peggioramento + irregolarita. BASSO = stabile, MEDIO = da monitorare, ALTO = contattare entro 7gg, CRITICO = prioritario. Clicca su Rischio per ordinare."><?= h($lr['label']) ?></span></td>
    <td><span class="small" data-tooltip="LTV = Lifetime Value 12 mesi = quanto ti fara fatturare nei prossimi 12 mesi = ARPM*12 * Affidabilita * Stabilita * 1.2. ARPM = media euro al mese che ti porta questo cliente.">LTV <?= $r->ltv_stimato ?> ARPM <?= $r->arpm ?></span></td>
    <td><button type="button" class="btn btn-detail" data-id="<?= $r->cliente_id ?>">Apri</button></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
</div>




<div id="modalDettaglio" class="modal-bg" onclick="if(event.target===this){ this.className='modal-bg'; this.style.display='none'; }"><div class="modal"><a href="?mesi=<?= $mesi ?>&min_int=<?= $minInt ?><?= $clienteFiltro ? "&cliente_id=".$clienteFiltro : "" ?>&v=25" class="close" id="closeDettaglio" style="text-decoration:none;pointer-events:auto;position:relative;z-index:9999" onclick="document.getElementById('modalDettaglio').className='modal-bg';document.getElementById('modalDettaglio').style.display='none';return false;">X Chiudi</a><div id="modalBody"></div></div></div>
<div id="modalLegenda" class="modal-bg" onclick="if(event.target===this){ closeLegenda(); }" style="display:none;pointer-events:auto;align-items:flex-start;justify-content:center;position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:9999;padding:18px;overflow:auto">
<div class="modal" style="max-width:1120px">
<a href="#" class="close" id="btnCloseLegenda" style="text-decoration:none;pointer-events:auto;position:relative;z-index:999999;cursor:pointer;float:right;background:#f3f4f6;padding:8px 16px;border-radius:12px;font-weight:800;border:1px solid #e5e7eb;display:inline-block" onclick="closeLegenda(); return false;">X Chiudi</a>
<h2 style="margin:0 0 6px 0">Legenda completa - spiegata semplice</h2>
<p class="small">Tutti i clienti con 0 interventi sono esclusi. I numeri ti dicono quando richiamare e quanto vale il cliente, senza formule complicate.</p>
<div class="legend-grid" style="margin-top:14px">
  <div class="legend-card">
    <b>Filtri - cosa stai guardando</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Cliente</b>: scegli 1 solo cliente con storico. Se vuoto, vedi tutti.</li>
      <li><b>Min interventi</b>: es. 3 nasconde chi ti ha chiamato solo 1-2 volte (poco affidabile).</li>
      <li><b>Periodo</b>: 6/12/24/36/48/120 mesi. Tutti i calcoli usano solo questo periodo.</li>
    </ul>
  </div>
  <div class="legend-card">
    <b>Quando tornera? - Prossimo intervento (con esempio reale)</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Media gg</b>: ogni quanti giorni ti chiama in media. Es. 45gg = circa 1 volta al mese e mezzo.</li>
      <li><b>Mediana gg</b>: come la media, ma non si fa ingannare da un valore anomalo.</li>
      <li><b>WMA 8.7 (Media Pesata)</b>: WMA = 8.7 giorni significa che, dando più peso alle ultime chiamate, il cliente chiama in media ogni 8.7 giorni. Calcolo: gli ultimi intervalli contano di più (peso 1,2,3...n). Se WMA è più bassa della Media, il ritmo si sta accelerando.<br><span style="background:#eef2ff;padding:2px 6px;border-radius:6px">Esempio tuo: WMA 8.7 = recentemente ti chiama circa ogni 8-9 giorni.</span></li>
      <li><b>EMA 9.6 (Media Esponenziale α=0.35)</b>: EMA = 9.6 giorni. Simile a WMA ma ancora più reattiva: se il cliente cambia ritmo all'improvviso, EMA lo capisce prima. Formula: EMA = 0.35*ultimo + 0.65*precedente.<br><span style="background:#eef2ff;padding:2px 6px;border-radius:6px">Esempio tuo: EMA 9.6 vs WMA 8.7 = WMA più bassa di EMA → le ultime chiamate sono più ravvicinate, trend in accelerazione.</span></li>
      <li><b>Dev (Deviazione Standard)</b>: quanto sono altalenanti le chiamate. Bassa = regolare come orologio, Alta = imprevedibile.</li>
      <li><b>CV (Dev/Media)</b>: Dev in percentuale. CV <0.3 = cliente orologio, 0.3-0.6 = normale, >0.8 = disordinato.</li>
      <li><b>Slope / Trend</b>: pendenza. Negativo = si guasta sempre più spesso (intervalli si accorciano). Positivo = si allungano.</li>
      <li><b>Range min-max</b>: forchetta dove probabilmente cadrà la prossima chiamata. Es. 08/05-16/05.</li>
      <li><b>IQR 7 (Intervallo Interquartile)</b>: IQR = 7 giorni = differenza tra 75° e 25° percentile. È una Deviazione robusta che ignora valori strani (outlier). Significa che il 50% centrale degli intervalli sta in 7 giorni. Se IQR è piccolo, il cliente è molto regolare.<br><span style="background:#fef3c7;padding:2px 6px;border-radius:6px">Esempio tuo: IQR 7 = metà delle volte ti chiama con intervalli che differiscono di soli 7 giorni → abbastanza regolare.</span></li>
      <li><b>MAD 4 (Deviazione Mediana)</b>: MAD = 4 giorni = mediana degli scarti dalla mediana. Ancora più robusta della Dev e dell'IQR. Se MAD è piccola, cliente regolarissimo.<br><span style="background:#fef3c7;padding:2px 6px;border-radius:6px">Esempio tuo: MAD 4 = in genere gli intervalli si discostano di solo 4 giorni dalla mediana → molto stabile.</span></li>
      <li><b>R2 0.126 (R-Quadro)</b>: R2 = 0.126 va da 0 a 1 e dice quanto è forte il trend. 0 = nessun trend, 1 = trend perfetto. 0.126 è basso = trend debole, i punti sono sparsi, non c'è una direzione chiara e prevedibile.<br><span style="background:#fee2e2;padding:2px 6px;border-radius:6px">Esempio tuo: R2 0.126 = trend quasi inesistente, gli intervalli non stanno né accorciandosi né allungandosi in modo netto → comportamento casuale.</span></li>
      <li><b>Formula finale prossimo</b>: max(7, 0.40*WMA + 0.35*EMA + 0.25*Media + Slope*1.5). Nel tuo esempio: 0.4*8.7 + 0.35*9.6 + 0.25*Media = circa 9 giorni → prossimo tra 9 giorni.</li>
    </ul>
  </div>
  <div class="legend-card">
    <b>P30 / P60 / P90 - Probabilita che torni</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Cosa sono</b>: probabilita che richiami entro 30, 60, 90 giorni da oggi. Calcolata con curva normale.</li>
      <li><b>Come leggerle</b>: P30 15% = molto bassa, e stato da poco. P30 85% = molto alta, e in ritardo.</li>
      <li><b>Colori</b>: 0-20% Molto bassa (niente da fare) | 21-50% Bassa (entro media) | 51-70% Media (contatta in 15gg) | 71-85% Alta (chiama) | 86-100% Molto alta (URGENTE).</li>
    </ul>
  </div>
  <div class="legend-card">
    <b>Affidabilita / Stabilita / Churn / Health / R2</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Affidabilita %</b>: quanto puoi fidarti della previsione. Dipende da quanti interventi ha e da quanto e regolare. 1 intervento=20%, 10+ regolari=95% ottima.</li>
      <li><b>Stabilita %</b>: 100% = chiama sempre ogni tot giorni uguali. Bassa = ritmo ballerino.</li>
      <li><b>Churn % (rischio abbandono)</b>: 10% = ha chiamato da poco, 30% = nei tempi, 65% = in ritardo, 85% = molto in ritardo, potrebbe aver cambiato fornitore.</li>
      <li><b>Health Score 0-100</b>: salute complessiva = Affidabilita*0.4 + Stabilita*0.4 + (100-Churn)*0.2. Maggiore di 80 = cliente sano e fedele, minore di 50 = da attenzionare.</li>
      <li><b>R2 (0-1)</b>: quanto e forte il trend. 0 = nessun trend, 0.9 = trend molto forte e prevedibile.</li>
    </ul>
  </div>
  <div class="legend-card">
    <b>Rischio - chi chiamare prima</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Cos e</b>: punteggio che somma ritardo + trend in peggioramento + irregolarita. Serve per ordinare chi e piu urgente.</li>
      <li><b>BASSO</b>: tutto stabile. <b>MEDIO</b>: da monitorare. <b>ALTO</b>: contattare entro 7gg. <b>CRITICO</b>: prioritario.</li>
      <li><b>Clicca su Rischio</b> in tabella per ordinare dal piu critico.</li>
    </ul>
  </div>
  <div class="legend-card">
    <b>Soldi - LTV, ARPM, fatturato</b>
    <ul class="small" style="line-height:1.7;margin:8px 0 0 18px">
      <li><b>Costo medio/mediano/€/mese/Totale storico</b>: quanto ti ha fatto fatturare nel periodo scelto.</li>
      <li><b>ARPM (media euro al mese)</b>: media euro al mese che ti porta quel cliente.</li>
      <li><b>LTV (Lifetime Value 12 mesi)</b>: quanto ti fara fatturare nei prossimi 12 mesi = ARPM*12 * Affidabilita * Stabilita * 1.2. Piu e fedele, piu LTV e alto.</li>
      <li><b>Fatturato previsto 3m/6m/12m</b>: stima euro prossimi mesi (65% da trend costi + 35% da frequenza). Low/High = forchetta.</li>
      <li><b>SIdx (indice stagionalita)</b>: 1 = lavora uguale tutto l anno, 3 = molto stagionale.</li>
    </ul>
  </div>
</div>
</div></div>

<script>
// V17 PHP 8 - CLICK 100% - FORM GET + VANILLA JS
(function(){
  console.log("V20 CLICK OK - JS CARICATO - CLIENTI"); var CLIENTI = <?= json_encode($listaClienti, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
  var filtered = CLIENTI.slice();
  var active = -1;
  function closeDrop(){ var dd=document.getElementById('clienteDropdown'); if(dd) dd.className='autocomplete-dropdown'; active=-1; }
  function openDrop(){ var dd=document.getElementById('clienteDropdown'); if(dd) dd.className='autocomplete-dropdown open'; }
  function sel(id,nome){
    var s=document.getElementById('clienteSel'); var i=document.getElementById('clienteSearch'); var l=document.getElementById('selectedLabel');
    if(s) s.value=id; if(i) i.value=id?nome:''; if(l) l.textContent=id?'Selezionato: '+nome+' (ID '+id+')':'Tutti i clienti';
    closeDrop();
  }
  function renderDrop(){
    var dd=document.getElementById('clienteDropdown'); if(!dd) return; dd.innerHTML='';
    var frag=document.createDocumentFragment();
    var all=document.createElement('div'); all.className='ac-item'; all.textContent='-- Tutti i clienti -- ('+CLIENTI.length+')';
    all.onclick=function(){ sel('',''); };
    frag.appendChild(all);
    for(var idx=0; idx<Math.min(filtered.length,60); idx++){
      var c=filtered[idx];
      var d=document.createElement('div'); d.className='ac-item'+(idx===active?' active':'');
      if(idx===active) d.style.background='#eef2ff';
      d.textContent=c.ragione_sociale+' ('+c.cnt+' int.)';
      (function(cid,cnome){ d.onclick=function(){ sel(String(cid), cnome); }; })(c.id, c.ragione_sociale);
      frag.appendChild(d);
    }
    if(filtered.length===0){ var e=document.createElement('div'); e.className='ac-item'; e.textContent='Nessun cliente'; frag.appendChild(e); }
    dd.appendChild(frag);
  }
  function openDetail(id){
    var bg=document.getElementById('modalDettaglio'); var body=document.getElementById('modalBody');
    if(!bg||!body) return; bg.style.display='flex'; bg.className='modal-bg open'; body.textContent='Caricamento '+id+'...';
    var mesi=document.getElementById('mesiSel') ? document.getElementById('mesiSel').value : '12';
    var minInt=document.getElementById('minIntSel') ? document.getElementById('minIntSel').value : '2';
    var xhr=new XMLHttpRequest(); xhr.open('GET','?json_id='+encodeURIComponent(id)+'&mesi='+encodeURIComponent(mesi)+'&min_int='+encodeURIComponent(minInt),true);
    xhr.onreadystatechange=function(){
      if(xhr.readyState===4){
        if(xhr.status===200){
          var txt=xhr.responseText; var d; try{ d=JSON.parse(txt); }catch(e){ body.innerHTML='<div style="color:red">JSON err: '+txt.substring(0,200)+'</div>'; return; }
          if(d.error){ body.innerHTML='<div style="color:red">'+d.error+'</div>'; return; }
          if(!d.legenda_prob_60 || !d.legenda_prob_60.bg) d.legenda_prob_60=d.legenda_prob_30;
          if(!d.legenda_prob_90 || !d.legenda_prob_90.bg) d.legenda_prob_90=d.legenda_prob_30;
          if(!d.legenda_prob_90) d.legenda_prob_90=d.legenda_prob_30;
          body.innerHTML='';
          var h2=document.createElement('h2'); h2.textContent=d.ragione_sociale+' - Prossimo '+d.prossimo_eu;
          var p=document.createElement('p'); p.className='small'; p.textContent='ID '+d.cliente_id+' | '+d.totale_interventi+' int | CV '+d.cv_intervallo+' | IQR '+d.iqr_intervallo+' | MAD '+d.mad_intervallo+' | R2 '+d.r2_intervalli+' | Health '+d.health_score+'% | LTV '+d.ltv_stimato;
          body.appendChild(h2); body.appendChild(p);
          var grid=document.createElement('div'); grid.className='grid2';
          var c1=document.createElement('div'); c1.className='card'; c1.innerHTML='<b>Prossimo intervento previsto</b> - quando tornera secondo il modello<br><span style="color:#6b7280;font-weight:400;font-size:12px">40% media pesata ultimi + 35% media esponenziale + 25% media semplice. Range = forchetta confidenza.</span><br><span class="small">Media '+d.intervallo_medio_gg+' WMA '+d.intervallo_wma_gg+' EMA '+d.intervallo_ema_gg+' Dev '+d.dev_std_intervallo+'<br>IQR '+d.iqr_intervallo+' MAD '+d.mad_intervallo+' R2 '+d.r2_intervalli+'</span>';
          var c2=document.createElement('div'); c2.className='card'; c2.innerHTML='<b>Probabilita di ritorno</b> - probabilita entro 30/60/90 giorni<br><span style="color:#6b7280;font-weight:400;font-size:12px">Verde bassa = chiamato da poco. Rosso alta = in ritardo, contatta subito.</span><br><span class="small">P30 '+d.probabilita_30gg+'% P60 '+d.probabilita_60gg+'% P90 '+d.probabilita_90gg+'%</span>';
          var c3=document.createElement('div'); c3.className='card'; c3.innerHTML='<b>Affidabilita e salute</b> - quanto fidarti della previsione<br><span style="color:#6b7280;font-weight:400;font-size:12px">Affidabilita alta = molti interventi regolari. Health >80 = cliente sano e fedele.</span><br><span class="small">Aff '+d.affidabilita+'% Stab '+d.stability_score+'% Churn '+d.churn_score+'%<br>Health '+d.health_score+'%</span>';
          var c4=document.createElement('div'); c4.className='card'; c4.innerHTML='<b>Valore economico</b> - quanto vale nei prossimi mesi<br><span style="color:#6b7280;font-weight:400;font-size:12px">ARPM = media euro al mese. LTV = stima 12 mesi = ARPM*12 corretto per fedelta.</span><br><span class="small">LTV '+d.ltv_stimato+' ARPM '+d.arpm+' SIdx '+d.seasonality_index+' R2 costo '+d.r2_costo+'</span>';
          grid.appendChild(c1); grid.appendChild(c2); grid.appendChild(c3); grid.appendChild(c4);
          body.appendChild(grid);

          // --- STORIA COMPATTA PER UTENTE FINALE ---
          var storiaCard = document.createElement('div');
          storiaCard.className = 'card';
          storiaCard.style.margin = '14px 0 0 0';
          var totale = d.totale_interventi || 0;
          var servizi = d.breakdown_servizio || [];
          var tipi = d.breakdown_tipo || [];
          var storico = d.storico_mensile || [];
          var htmlStoria = '<b>📚 Storia cliente - chiamata per servizio (compatta e leggibile)</b><br>';
          htmlStoria += '<div class="small" style="margin-top:6px">Totale interventi nel periodo: <b>'+totale+'</b> dal '+d.primo_eu+' al '+d.ultimo_eu+'</div>';
          if(servizi.length){
            htmlStoria += '<div style="margin-top:10px;display:flex;flex-wrap:wrap;gap:8px">';
            servizi.forEach(function(s){
              var perc = totale ? Math.round((s.cnt/totale)*100) : 0;
              htmlStoria += '<span class="chip" title="Servizio: '+s.label+' - '+s.cnt+' interventi su '+totale+' totali ('+perc+'%). Se una voce domina, quel servizio è il suo problema ricorrente.">'+s.label+': '+s.cnt+' ('+perc+'%)</span>';
            });
            htmlStoria += '</div>';
            // Top servizio
            var topServ = servizi[0];
            if(topServ){
              htmlStoria += '<div class="small" style="margin-top:8px;background:#f8fafc;padding:8px 10px;border-radius:10px;border:1px solid #e5e7eb">👉 <b>'+topServ.label+'</b> è il motivo principale ('+topServ.cnt+' volte). Se vuoi ridurre le chiamate, parti da qui.</div>';
            }
          } else {
            htmlStoria += '<div class="small" style="margin-top:8px">Nessun dettaglio servizio disponibile.</div>';
          }
          if(tipi.length){
            htmlStoria += '<div style="margin-top:12px"><b class="small">Per tipo intervento:</b><br><div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px">';
            tipi.forEach(function(t){
              var perc = totale ? Math.round((t.cnt/totale)*100) : 0;
              htmlStoria += '<span class="chip" style="background:#fff" data-tooltip="Tipo: '+t.label+' - '+t.cnt+' interventi">'+t.label+': '+t.cnt+' ('+perc+'%)</span>';
            });
            htmlStoria += '</div></div>';
          }
          // Storico mensile compatto ultimi 6 mesi
          if(storico.length){
            var ultimi = storico.slice(-6);
            htmlStoria += '<div style="margin-top:12px"><b class="small">Ultimi mesi:</b><br><span class="small">'+ultimi.map(function(r){ return r.mese+': '+r.num+' int. €'+r.totale_costo; }).join(' | ')+'</span></div>';
          }
          storiaCard.innerHTML = htmlStoria;
          body.appendChild(storiaCard);

          // --- COSA SIGNIFICA PER TE - CONSIGLIO UTENTE FINALE ---
          var consiglioCard = document.createElement('div');
          consiglioCard.className = 'card';
          consiglioCard.style.margin = '14px 0 0 0';
          consiglioCard.style.background = 'linear-gradient(180deg,#fff,#f8fafc)';
          consiglioCard.style.border = '2px solid #e0e7ff';
          var p30 = d.probabilita_30gg;
          var rischio = d.risk_level;
          var aff = d.affidabilita;
          var health = d.health_score;
          var churn = d.churn_score;
          var ltv = d.ltv_stimato;
          var arpm = d.arpm;
          var htmlConsiglio = '<b>💡 Cosa significa per te (senza statistica)</b><br>';
          htmlConsiglio += '<ul class="small" style="line-height:1.8;margin:8px 0 0 18px">';
          // P30 interpretation
          if(p30 < 21) htmlConsiglio += '<li><b>Quando richiamare:</b> Ha chiamato da poco ('+d.giorni_da_ultimo+' gg fa). Probabilità entro 30gg molto bassa ('+p30+'%). <b>Non chiamare ora</b>, solo monitor.</li>';
          else if(p30 < 51) htmlConsiglio += '<li><b>Quando richiamare:</b> È nei tempi normali. P30 '+p30+'%. <b>Monitor</b>, niente urgenza.</li>';
          else if(p30 < 71) htmlConsiglio += '<li><b>Quando richiamare:</b> Sta entrando nella finestra in cui di solito chiama. P30 '+p30+'%. <b>Contattalo entro 15 giorni</b> per proporgli controllo.</li>';
          else if(p30 < 86) htmlConsiglio += '<li><b>Quando richiamare:</b> Ha superato la media ('+d.intervallo_medio_gg+' gg). P30 '+p30+'%. <b>Chiamalo questa settimana</b>, probabile che abbia bisogno.</li>';
          else htmlConsiglio += '<li><b>Quando richiamare:</b> È in ritardo ('+d.giorni_da_ultimo+' gg dall ultimo vs media '+d.intervallo_medio_gg+'gg). P30 '+p30+'%. <b>URGENTE: chiamalo oggi</b>, potrebbe aver già chiamato altri.</li>';
          // Rischio
          if(rischio === 'basso') htmlConsiglio += '<li><b>Rischio:</b> BASSO = cliente stabile, nessun allarme.</li>';
          else if(rischio === 'medio') htmlConsiglio += '<li><b>Rischio:</b> MEDIO = ritmo un po cambiato, tienilo d occhio.</li>';
          else if(rischio === 'alto') htmlConsiglio += '<li><b>Rischio:</b> ALTO = intervalli si stanno accorciando o è in ritardo. Contatta entro 7 giorni.</li>';
          else htmlConsiglio += '<li><b>Rischio:</b> CRITICO = peggioramento + ritardo. Prioritario, chiama subito.</li>';
          // Affidabilità
          htmlConsiglio += '<li><b>Affidabilità previsione '+aff+'%:</b> '+(aff<30?'Bassa - ha pochi interventi, la data è indicativa':aff<60?'Media - 4-6 interventi, abbastanza attendibile':'Buona/Ottima - molti interventi regolari, data molto attendibile')+'.</li>';
          // Health e Churn
          htmlConsiglio += '<li><b>Salute cliente '+health+'% e rischio abbandono '+churn+'%:</b> '+(health>80?'Cliente sano e fedele, vale la pena fidelizzarlo':health>50?'Cliente nella media, da curare':'Cliente da attenzionare, rischio di perderlo')+'. Churn '+(churn<30?'basso, ha chiamato da poco':churn>65?'alto, è in forte ritardo, potrebbe aver cambiato fornitore':'nella norma')+'.</li>';
          // Economico
          htmlConsiglio += '<li><b>Quanto vale:</b> Ti porta in media €'+arpm+' al mese (ARPM). Nei prossimi 12 mesi stimati €'+ltv+' (LTV). '+(ltv>2000?'Cliente di alto valore, priorità alta.':'Valore medio, mantieni rapporto.')+'</li>';
          // Azione pratica
          var azione = d.legenda_prob_30 ? d.legenda_prob_30.azione : '';
          if(azione) htmlConsiglio += '<li><b>Azione consigliata:</b> '+azione+'.</li>';
          htmlConsiglio += '</ul>';
          consiglioCard.innerHTML = htmlConsiglio;
          body.appendChild(consiglioCard);

        }else{ body.innerHTML='<div style="color:red">Errore HTTP '+xhr.status+'</div>'; }
      }
    }; xhr.send();
  }
  function init(){
    var search=document.getElementById('clienteSearch');
    var btnExport=document.getElementById('btnExport');
    var btnLegenda=document.getElementById('btnLegenda');
    var thRischio=document.getElementById('thRischio');
    function doFilter(){
      var q=(search && search.value ? search.value.toLowerCase().trim() : '');
      if(q){ filtered=CLIENTI.filter(function(c){ return c.ragione_sociale.toLowerCase().indexOf(q)!==-1; }); }
      else{ filtered=CLIENTI.slice(); }
      active=-1; renderDrop(); console.log("V20 INIT OK - pulsanti dovrebbero cliccare"); var btns=document.querySelectorAll(".btn"); for(var i=0;i<btns.length;i++){ btns[i].style.pointerEvents="auto"; btns[i].style.position="relative"; btns[i].style.zIndex="5"; } openDrop();
    }
    if(search){
      search.oninput=doFilter;
      search.onfocus=doFilter;
      search.onkeydown=function(e){
        var dd=document.getElementById('clienteDropdown');
        if(!dd || dd.className.indexOf('open')===-1) return;
        if(e.keyCode===40){ e.preventDefault(); active=Math.min(active+1, filtered.length-1); renderDrop(); console.log("V20 INIT OK - pulsanti dovrebbero cliccare"); var btns=document.querySelectorAll(".btn"); for(var i=0;i<btns.length;i++){ btns[i].style.pointerEvents="auto"; btns[i].style.position="relative"; btns[i].style.zIndex="5"; } }
        else if(e.keyCode===38){ e.preventDefault(); active=Math.max(active-1,0); renderDrop(); console.log("V20 INIT OK - pulsanti dovrebbero cliccare"); var btns=document.querySelectorAll(".btn"); for(var i=0;i<btns.length;i++){ btns[i].style.pointerEvents="auto"; btns[i].style.position="relative"; btns[i].style.zIndex="5"; } }
        else if(e.keyCode===13){ e.preventDefault(); if(active>=0 && filtered[active]) sel(String(filtered[active].id), filtered[active].ragione_sociale); }
        else if(e.keyCode===27){ closeDrop(); }
      };
    }
    document.onclick=function(e){
      var wrap=document.querySelector('.autocomplete-wrap');
      if(wrap && !wrap.contains(e.target)) closeDrop();
    };
    if(btnExport){
      btnExport.onclick=function(){
        var mesi=document.getElementById('mesiSel')?document.getElementById('mesiSel').value:'12';
        var min=document.getElementById('minIntSel')?document.getElementById('minIntSel').value:'2';
        var cli=document.getElementById('clienteSel')?document.getElementById('clienteSel').value:'';
        var url='?export=csv&mesi='+encodeURIComponent(mesi)+'&min_int='+encodeURIComponent(min);
        if(cli) url+='&cliente_id='+encodeURIComponent(cli);
        window.open(url,'_blank');
      };
    }
    if(btnLegenda){ btnLegenda.onclick=function(){ openLegenda(); }; }
    function chiudiDettaglio(){ var m=document.getElementById('modalDettaglio'); if(m){ m.className='modal-bg'; } }
window.chiudiDettaglio=chiudiDettaglio;
var closeDet=document.getElementById('closeDettaglio');
    var closeLeg=document.getElementById('closeLegenda');
    var modalDet=document.getElementById('modalDettaglio');
    var modalLeg=document.getElementById('modalLegenda');
    if(closeDet) closeDet.onclick=function(){ var m=document.getElementById('modalDettaglio'); if(m){ m.style.display='none'; m.className='modal-bg'; } };
    if(closeLeg) closeLeg.onclick=function(){ closeLegenda(); };
    if(modalDet) modalDet.onclick=function(e){ if(e.target===modalDet){ var m=document.getElementById('modalDettaglio'); if(m){ m.style.display='none'; m.className='modal-bg'; } } };
    if(modalLeg) modalLeg.onclick=function(e){ if(e.target===modalLeg) closeLegenda(); };
    if(thRischio){
      var asc=false;
      thRischio.onclick=function(){
        asc=!asc;
        var tbody=document.querySelector('#tabella tbody'); if(!tbody) return;
        var rows=[]; for(var i=0;i<tbody.children.length;i++) rows.push(tbody.children[i]);
        rows.sort(function(a,b){
          var ra=parseInt(a.getAttribute('data-risk')||'0'); var rb=parseInt(b.getAttribute('data-risk')||'0');
          if(ra!==rb) return asc?ra-rb:rb-ra;
          var pa=parseInt(a.getAttribute('data-p30')||'0'); var pb=parseInt(b.getAttribute('data-p30')||'0');
          return asc?pa-pb:pb-pa;
        });
        for(var j=0;j<rows.length;j++) tbody.appendChild(rows[j]);
        thRischio.textContent='Rischio '+(asc?'▲':'▼');
      };
    }
    var detailBtns=document.querySelectorAll('.btn-detail');
    for(var i=0;i<detailBtns.length;i++){
      (function(btn){
        btn.onclick=function(){
          var id=btn.getAttribute('data-id');
          if(id) openDetail(id);
        };
      })(detailBtns[i]);
    }
    document.onkeydown=function(e){ if(e.keyCode===27){ var md=document.getElementById('modalDettaglio'); var ml=document.getElementById('modalLegenda'); if(md) md.className='modal-bg'; if(ml) ml.className='modal-bg'; closeDrop(); } };
    // Ordina tabella per rischio alto->basso all'avvio (critico 4, alto 3, medio 2, basso 1)
    (function(){
      var tbody=document.querySelector('#tabella tbody'); if(!tbody) return;
      var rows=[]; for(var i=0;i<tbody.children.length;i++) rows.push(tbody.children[i]);
      rows.sort(function(a,b){
        var ra=parseInt(a.getAttribute('data-risk')||'0'); var rb=parseInt(b.getAttribute('data-risk')||'0');
        if(ra!==rb) return rb-ra; // alto prima
        var pa=parseInt(a.getAttribute('data-p30')||'0'); var pb=parseInt(b.getAttribute('data-p30')||'0');
        return pb-pa;
      });
      for(var j=0;j<rows.length;j++) tbody.appendChild(rows[j]);
      var th=document.getElementById('thRischio'); if(th) th.textContent='Rischio ▼';
    })();
    renderDrop(); console.log("V20 INIT OK - pulsanti dovrebbero cliccare"); var btns=document.querySelectorAll(".btn"); for(var i=0;i<btns.length;i++){ btns[i].style.pointerEvents="auto"; btns[i].style.position="relative"; btns[i].style.zIndex="5"; }
  }
  if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>

<div id="centerTooltip" style="display:none;position:fixed;top:50%;left:50%;transform:translate(-50%,-50%);background:#111827;color:#fff;padding:22px 24px;border-radius:20px;max-width:480px;min-width:320px;z-index:100000;box-shadow:0 30px 90px rgba(0,0,0,.7);border:1px solid rgba(255,255,255,.12)">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px"><b style="font-size:14px;display:flex;align-items:center;gap:8px">💡 Cosa significa?</b><span style="cursor:pointer;background:rgba(255,255,255,.15);padding:5px 11px;border-radius:12px;font-size:13px;font-weight:800" onclick="document.getElementById('centerTooltip').style.display='none'">✕</span></div>
  <div id="centerTooltipText" style="font-size:13px;line-height:1.8;color:#e5e7eb;white-space:pre-wrap"></div>
  <div class="small" style="margin-top:12px;color:#9ca3af;font-size:11px">Passa il mouse fuori o premi ESC per chiudere</div>
</div>


<script>
// Tooltip centrato - si apre al centro al passaggio mouse
(function(){
  var tooltip = document.getElementById('centerTooltip');
  var tooltipText = document.getElementById('centerTooltipText');
  var hideTimer = null;
  function showCenterTooltip(text){
    if(!tooltip || !tooltipText) return;
    tooltipText.textContent = text;
    tooltip.style.display = 'block';
  }
  function hideCenterTooltip(){
    if(!tooltip) return;
    tooltip.style.display = 'none';
  }
  // Tooltip solo su intestazione (TH)
  document.addEventListener('mouseover', function(e){
    var el = e.target.closest('th[data-tooltip]');
    if(el && el.getAttribute('data-tooltip')){
      clearTimeout(hideTimer);
      showCenterTooltip(el.getAttribute('data-tooltip'));
    }
  });
  document.addEventListener('mouseout', function(e){
    var el = e.target.closest('th[data-tooltip]');
    if(el){
      hideTimer = setTimeout(hideCenterTooltip, 400);
    }
  });
  // Click outside tooltip closes
  if(tooltip){
    tooltip.addEventListener('mouseenter', function(){ clearTimeout(hideTimer); });
    tooltip.addEventListener('mouseleave', function(){ hideCenterTooltip(); });
  }
  // Close on ESC
  document.addEventListener('keydown', function(e){ if(e.key==='Escape' && tooltip){ hideCenterTooltip(); } });
})();
</script>

<script>document.addEventListener('keydown', function(e){ if(e.key==='Escape'){ var m1=document.getElementById('modalLegenda'); if(m1){ m1.style.display='none'; m1.className='modal-bg'; } var m2=document.getElementById('modalDettaglio'); if(m2){ m2.style.display='none'; m2.className='modal-bg'; } var tt=document.getElementById('centerTooltip'); if(tt) tt.style.display='none'; } });</script>
</body></html>

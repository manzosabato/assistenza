<?php
/**
 * import_articoli_pure.php - v5 BEAUTY - 100% PHP puro
 * - Parser XLS puro con supporto NUMBER/RK/MULRK (fix 850)
 * - UPDATE garantito anche senza UNIQUE
 * - Output abbellito: CLI a colori + HTML responsive
 */
require_once __DIR__ . '/db.php';

class PureXLSReader {
    private $data; private $fat=[];
    public function __construct($fp){ $this->data=file_get_contents($fp); if(substr($this->data,0,8)!=="\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")throw new Exception("Non XLS - firma OLE mancante"); }
    private function U32($p){return unpack('V',substr($this->data,$p,4))[1];}
    private function block($i){return substr($this->data,($i+1)*512,512);}
    private function decodeRK($rk){
        $isInt = $rk & 1; $is100 = $rk & 2;
        if($isInt){ $val = $rk >> 2; if($rk & 0x80000000){ if($val & 0x20000000) $val -= 0x40000000; } }
        else { $high = $rk & 0xFFFFFFFC; $bytes = pack('V', 0) . pack('V', $high); $val = unpack('d', $bytes)[1]; }
        if($is100) $val/=100; return $val;
    }
    public function parse(){
        $numFat=$this->U32(0x2C); $dirStart=$this->U32(0x30); $difat=$this->U32(0x44);
        $fbIdx=[]; for($i=0;$i<109;$i++){ $v=$this->U32(0x4C+$i*4); if($v==0xFFFFFFFF)break; $fbIdx[]=$v; }
        $n=$difat; while($n!=0xFFFFFFFE&&$n!=0xFFFFFFFF&&count($fbIdx)<$numFat){ $b=$this->block($n); for($i=0;$i<127;$i++){ $v=unpack('V',substr($b,$i*4,4))[1]; if($v==0xFFFFFFFF)break 2; $fbIdx[]=$v; } $n=unpack('V',substr($b,508,4))[1]; }
        foreach($fbIdx as $fb){ $blk=$this->block($fb); for($i=0;$i<128;$i++){ $v=unpack('V',substr($blk,$i*4,4))[1]; if($v==0xFFFFFFFE)$v=-2; elseif($v==0xFFFFFFFF)$v=-1; elseif($v==0xFFFFFFFD)$v=-3; $this->fat[]=$v; } }
        $chain=function($s){$c=[];$b=$s;$k=0;while($b>=0&&$k++<5000){$c[]=$b;$nb=$this->fat[$b]??-2;if($nb<0)break;$b=$nb;}return $c;};
        $dc=$chain($dirStart); $ds=''; foreach($dc as $b)$ds.=$this->block($b);
        $wbS=null;$wbZ=null; for($i=0;$i<strlen($ds);$i+=128){ $e=substr($ds,$i,128); if(strlen($e)<128)break; $nl=unpack('v',substr($e,0x40,2))[1]; if($nl==0)continue; $raw=substr($e,0,$nl-2); $nm=''; for($j=0;$j<strlen($raw);$j+=2)if($raw[$j]!="\0")$nm.=$raw[$j]; if(strtolower($nm)=='workbook'||strtolower($nm)=='book'){ $wbS=unpack('V',substr($e,0x74,4))[1]; $wbZ=unpack('V',substr($e,0x78,4))[1]; break; } }
        if($wbS===null)throw new Exception("Workbook non trovato");
        $wc=$chain($wbS); $wb=''; foreach($wc as $b)$wb.=$this->block($b); $wb=substr($wb,0,$wbZ);
        return $this->biff($wb);
    }
    private function biff($wb){
        $len=strlen($wb); $pos=0; $sstData=''; $uniq=0;
        while($pos+4<=$len){ $cd=unpack('v',substr($wb,$pos,2))[1]; $sz=unpack('v',substr($wb,$pos+2,2))[1]; $rec=substr($wb,$pos+4,$sz); if($cd==0x00FC){ $uniq=unpack('V',substr($rec,4,4))[1]; $sstData=substr($rec,8); $np=$pos+4+$sz; while($np+4<=$len){ $c2=unpack('v',substr($wb,$np,2))[1]; $s2=unpack('v',substr($wb,$np+2,2))[1]; if($c2!=0x003C)break; $sstData.=substr($wb,$np+4,$s2); $np+=4+$s2; } break; } $pos+=4+$sz; }
        $sst=[]; $p=0; $cnt=0; while($p<strlen($sstData)&&$cnt<$uniq){ if($p+3>strlen($sstData))break; $cc=unpack('v',substr($sstData,$p,2))[1]; $fl=ord($sstData[$p+2]); $p+=3; $rt=0;$ex=0; if($fl&0x08){$rt=unpack('v',substr($sstData,$p,2))[1];$p+=2;} if($fl&0x04){$ex=unpack('V',substr($sstData,$p,4))[1];$p+=4;} $isU=$fl&0x01; if($isU){ $s=substr($sstData,$p,$cc*2); $s=function_exists('mb_convert_encoding')?mb_convert_encoding($s,'UTF-8','UTF-16LE'):$s; if(!function_exists('mb_convert_encoding')){ $t='';for($k=0;$k<strlen($s);$k+=2)$t.=$s[$k];$s=$t; } $p+=$cc*2; }else{ $s=substr($sstData,$p,$cc); $p+=$cc; } if($rt)$p+=$rt*4; if($ex)$p+=$ex; $sst[]=$s; $cnt++; }
        $pos=0; $cells=[];
        while($pos+4<=$len){ $cd=unpack('v',substr($wb,$pos,2))[1]; $sz=unpack('v',substr($wb,$pos+2,2))[1]; $rec=substr($wb,$pos+4,$sz);
            if($sz>=6){ $r=unpack('v',substr($rec,0,2))[1]; $c=unpack('v',substr($rec,2,2))[1];
                if($cd==0x00FD && $sz>=10){ $idx=unpack('V',substr($rec,6,4))[1]; $cells[$r][$c]=$sst[$idx]??''; }
                elseif($cd==0x0203 && $sz>=14){ $val=unpack('d', substr($rec,6,8))[1]; $cells[$r][$c]=(string)$val; }
                elseif($cd==0x027E && $sz>=10){ $rk=unpack('V', substr($rec,6,4))[1]; $cells[$r][$c]=(string)$this->decodeRK($rk); }
                elseif($cd==0x00BD){ if($sz>=6){ $colFirst=unpack('v',substr($rec,2,2))[1]; $colLast=unpack('v',substr($rec,4,2))[1]; $off=6; for($ccol=$colFirst;$ccol<=$colLast;$ccol++){ if($off+6>$sz)break; $rk=unpack('V',substr($rec,$off+2,4))[1]; $cells[$r][$ccol]=(string)$this->decodeRK($rk); $off+=6; } } }
                elseif($cd==0x0201){ $cells[$r][$c]=''; }
            } $pos+=4+$sz;
        } ksort($cells); return $cells;
    }
}

// --- LOGICA IMPORT ---
$fileExcel = __DIR__.'/ARTICOLI.XLS';
$isCli = php_sapi_name() === 'cli';
$startTime = microtime(true);
$logDetails = [];
$errore = null;

try {
    if(!file_exists($fileExcel)) throw new Exception("File non trovato: $fileExcel");
    $reader = new PureXLSReader($fileExcel);
    $rows = $reader->parse();
    if(empty($rows)) throw new Exception("File XLS vuoto o illeggibile");

    $header = $rows[0] ?? [];
    $map=[]; foreach($header as $ci=>$v) $map[strtoupper(trim($v))]=$ci;
    foreach(['CODICE'=>0,'DESCRIZ'=>1,'COSTO'=>2,'LISTINO'=>3,'UM'=>4,'IVA'=>5] as $k=>$d) if(!isset($map[$k])) $map[$k]=$d;

    $stmtUpdate = $pdo->prepare("UPDATE articoli SET descrizione=:descrizione, costo=:costo, listino=:listino, um=:um, iva=:iva, updated_at=CURRENT_TIMESTAMP WHERE codice=:codice");
    $stmtInsert = $pdo->prepare("INSERT INTO articoli (codice, descrizione, costo, listino, um, iva, updated_at) VALUES (:codice,:descrizione,:costo,:listino,:um,:iva,CURRENT_TIMESTAMP)");
    $stmtCheck  = $pdo->prepare("SELECT costo, listino FROM articoli WHERE codice=:c");

    $pdo->beginTransaction();
    $ins=0;$upd=0;$skip=0;$totArticoli=count($rows)-1;

    foreach($rows as $ri=>$row){
        if($ri==0) continue;
        $cod=trim((string)($row[$map['CODICE']]??''));
        if($cod===''){ $skip++; continue; }
        $cod=substr($cod,0,20);
        $des=substr(trim((string)($row[$map['DESCRIZ']]??'')),0,80)?:$cod;
        $costo=floatval(str_replace(',','.',(string)($row[$map['COSTO']]??0)));
        $list=floatval(str_replace(',','.',(string)($row[$map['LISTINO']]??0)));
        $um=substr(strtoupper(trim((string)($row[$map['UM']]??'PZ'))),0,3)?:'PZ';
        $iva=intval(trim((string)($row[$map['IVA']]??22)));
        if($costo<0)$costo=0; if($list<0)$list=0;

        $stmtCheck->execute([':c'=>$cod]);
        $old = $stmtCheck->fetch();
        $isUpdate = $old ? true : false;

        $stmtUpdate->execute([':codice'=>$cod,':descrizione'=>$des,':costo'=>$costo,':listino'=>$list,':um'=>$um,':iva'=>$iva]);
        if($stmtUpdate->rowCount()>0){
            $upd++;
            $logDetails[] = ['tipo'=>'upd','codice'=>$cod,'descrizione'=>$des,'costo'=>$costo,'listino'=>$list,'um'=>$um,'iva'=>$iva,'old'=>$old];
        } else {
            try {
                $stmtInsert->execute([':codice'=>$cod,':descrizione'=>$des,':costo'=>$costo,':listino'=>$list,':um'=>$um,':iva'=>$iva]);
                $ins++;
                $logDetails[] = ['tipo'=>'ins','codice'=>$cod,'descrizione'=>$des,'costo'=>$costo,'listino'=>$list,'um'=>$um,'iva'=>$iva];
            } catch(PDOException $e){
                if(strpos($e->getMessage(),'UNIQUE')!==false || $e->getCode()==23000){
                    $stmtUpdate->execute([':codice'=>$cod,':descrizione'=>$des,':costo'=>$costo,':listino'=>$list,':um'=>$um,':iva'=>$iva]);
                    $upd++;
                    $logDetails[] = ['tipo'=>'upd','codice'=>$cod,'descrizione'=>$des,'costo'=>$costo,'listino'=>$list,'um'=>$um,'iva'=>$iva,'old'=>$old];
                } else throw $e;
            }
        }
    }
    $pdo->commit();
    $elapsed = round((microtime(true)-$startTime)*1000);

} catch(Throwable $e){
    if(isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
    $errore = $e->getMessage()."\n".$e->getTraceAsString();
    $elapsed = round((microtime(true)-$startTime)*1000);
    $ins=$upd=$skip=$totArticoli=0;
}

// --- OUTPUT ABBELLITO ---
if($isCli){
    // CLI con colori ANSI
    $g="\033[32m"; $y="\033[33m"; $b="\033[34m"; $c="\033[36m"; $r="\033[31m"; $w="\033[0m"; $bold="\033[1m";
    if($errore){
        echo "{$r}✖ ERRORE IMPORT{$w}\n{$errore}\n"; exit(1);
    }
    echo "\n{$b}╔════════════════════════════════════════════╗{$w}\n";
    echo "{$b}║{$w} {$bold}  IMPORT ARTICOLI - REPORT  {$w}              {$b}║{$w}\n";
    echo "{$b}╚════════════════════════════════════════════╝{$w}\n";
    echo "{$c}File:{$w} ".basename($fileExcel)."  {$c}Righe:{$w} ".count($rows)."  {$c}Tempo:{$w} {$elapsed}ms\n";
    echo "──────────────────────────────────────────────\n";
    echo "{$g}✔ Inseriti:{$w}  {$bold}$ins{$w}    {$y}↻ Aggiornati:{$w} {$bold}$upd{$w}    {$b}○ Saltati:{$w} $skip    {$c}Tot:{$w} $totArticoli\n";
    echo "──────────────────────────────────────────────\n";
    printf(" %-12s │ %-25s │ %8s │ %8s │ %-3s\n","CODICE","DESCRIZIONE","COSTO","LISTINO","IVA");
    echo "──────────────┼───────────────────────────┼──────────┼──────────┼─────\n";
    foreach($logDetails as $d){
        $icon = $d['tipo']=='ins' ? "{$g}+{$w}" : "{$y}↻{$w}";
        printf(" %s %-10s │ %-25s │ %8.2f │ %8.2f │ %3d\n",$icon,substr($d['codice'],0,10),substr($d['descrizione'],0,25),$d['costo'],$d['listino'],$d['iva']);
    }
    echo "──────────────────────────────────────────────\n";
    echo "{$g}✓ Import completato con successo!{$w}\n\n";
} else {
    // HTML BEAUTY
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Import Articoli - Report</title>
<style>
@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap');
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Inter',system-ui,sans-serif;background:#f6f7fb;color:#1e293b;padding:24px}
.container{max-width:1100px;margin:0 auto}
.header{background:linear-gradient(135deg,#4f46e5 0%,#7c3aed 100%);color:white;border-radius:20px;padding:28px 32px;display:flex;justify-content:space-between;align-items:center;box-shadow:0 10px 30px -10px #4f46e5aa}
.header h1{font-size:24px;font-weight:700;display:flex;gap:12px;align-items:center}
.header .meta{opacity:.9;font-size:14px;margin-top:6px}
.badge{background:rgba(255,255,255,.2);padding:6px 14px;border-radius:999px;font-size:13px;backdrop-filter:blur(6px)}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin:20px 0}
.card{background:white;border-radius:16px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,.05);border:1px solid #e2e8f0;transition:.2s}
.card:hover{transform:translateY(-2px);box-shadow:0 8px 24px rgba(0,0,0,.06)}
.card .label{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:#64748b;font-weight:600}
.card .value{font-size:28px;font-weight:700;margin-top:6px}
.card.ins .value{color:#16a34a} .card.upd .value{color:#d97706} .card.skip .value{color:#64748b} .card.tot .value{color:#4f46e5}
.progress{height:8px;background:#e2e8f0;border-radius:999px;overflow:hidden;display:flex;margin:12px 0 24px}
.progress div{height:100%}
.p-ins{background:#22c55e} .p-upd{background:#f59e0b} .p-skip{background:#cbd5e1}
.table-wrap{background:white;border-radius:16px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.05);border:1px solid #e2e8f0}
table{width:100%;border-collapse:collapse}
thead{background:#f8fafc}
th{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#64748b;padding:14px 18px;text-align:left;font-weight:600}
td{padding:12px 18px;font-size:14px;border-top:1px solid #f1f5f9}
tr:hover td{background:#f8fafc}
.tag{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600}
.tag-ins{background:#dcfce7;color:#166534} .tag-upd{background:#fef3c7;color:#92400e}
.price{font-weight:600;font-variant-numeric:tabular-nums}
.iva{background:#f1f5f9;padding:2px 8px;border-radius:6px;font-size:12px}
.footer{margin-top:18px;color:#94a3b8;font-size:12px;text-align:center}
.error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:20px;border-radius:16px}
@media(max-width:700px){.stats{grid-template-columns:repeat(2,1fr)} .header{flex-direction:column;align-items:flex-start;gap:12px}}
</style>
</head>
<body>
<div class="container">
    <?php if($errore): ?>
        <div class="error"><strong>✖ Errore Import</strong><pre style="margin-top:12px;white-space:pre-wrap"><?=htmlspecialchars($errore)?></pre></div>
    <?php else: ?>
        <div class="header">
            <div>
                <h1>📦 Import Articoli</h1>
                <div class="meta"><?=htmlspecialchars(basename($fileExcel))?> • <?=count($rows)?> righe lette • <?=$elapsed?> ms • <?=date('d/m/Y H:i')?></div>
            </div>
            <div class="badge">✔ Completato</div>
        </div>

        <div class="stats">
            <div class="card tot"><div class="label">Totale File</div><div class="value"><?=$totArticoli?></div><div style="font-size:12px;color:#64748b">articoli nel XLS</div></div>
            <div class="card ins"><div class="label">Inseriti</div><div class="value"><?=$ins?></div><div style="font-size:12px;color:#64748b">nuovi codici</div></div>
            <div class="card upd"><div class="label">Aggiornati</div><div class="value"><?=$upd?></div><div style="font-size:12px;color:#64748b">codici esistenti</div></div>
            <div class="card skip"><div class="label">Saltati</div><div class="value"><?=$skip?></div><div style="font-size:12px;color:#64748b">righe vuote</div></div>
        </div>

        <div class="progress">
            <?php if($totArticoli>0): ?>
                <div class="p-ins" style="width:<?=($ins/$totArticoli*100)?>%"></div>
                <div class="p-upd" style="width:<?=($upd/$totArticoli*100)?>%"></div>
                <div class="p-skip" style="width:<?=($skip/$totArticoli*100)?>%"></div>
            <?php endif; ?>
        </div>

        <div class="table-wrap">
            <table>
                <thead><tr><th>Stato</th><th>Codice</th><th>Descrizione</th><th style="text-align:right">Costo</th><th style="text-align:right">Listino</th><th>UM</th><th>IVA</th></tr></thead>
                <tbody>
                <?php foreach($logDetails as $d): ?>
                    <tr>
                        <td><?php if($d['tipo']=='ins'): ?><span class="tag tag-ins">+ Nuovo</span><?php else: ?><span class="tag tag-upd">↻ Aggiornato</span><?php endif; ?></td>
                        <td><strong style="font-family:ui-monospace"><?=htmlspecialchars($d['codice'])?></strong></td>
                        <td><?=htmlspecialchars($d['descrizione'])?></td>
                        <td style="text-align:right" class="price">€ <?=number_format($d['costo'],2,',','.')?></td>
                        <td style="text-align:right" class="price"><strong>€ <?=number_format($d['listino'],2,',','.')?></strong></td>
                        <td><span class="iva"><?=htmlspecialchars($d['um'])?></span></td>
                        <td><?=htmlspecialchars($d['iva'])?>%</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="footer">PureXLSReader v5 • Supporto RK/NUMBER • Aggiornamento garantito anche senza UNIQUE • <?=count($logDetails)?> operazioni</div>
    <?php endif; ?>
</div>
</body>
</html>
    <?php
}

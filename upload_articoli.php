<?php
// upload_articoli.php - Pagina web per caricare ARTICOLI.XLS e aggiornare articoli
// 100% PHP puro, nessuna libreria esterna

require_once __DIR__ . '/db.php';

class PureXLSReader {
    private $data; private $fat=[];
    public function __construct($fp){ $this->data=file_get_contents($fp); if(substr($this->data,0,8)!=="\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")throw new Exception("Il file caricato non è un XLS valido (Excel 97-2003). Se hai un XLSX, salvalo come XLS 97-2003."); }
    private function U32($p){return unpack('V',substr($this->data,$p,4))[1];}
    private function block($i){return substr($this->data,($i+1)*512,512);}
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
        $pos=0;$cells=[]; while($pos+4<=$len){ $cd=unpack('v',substr($wb,$pos,2))[1]; $sz=unpack('v',substr($wb,$pos+2,2))[1]; $rec=substr($wb,$pos+4,$sz); if($cd==0x00FD&&$sz>=10){ $r=unpack('v',substr($rec,0,2))[1]; $c=unpack('v',substr($rec,2,2))[1]; $idx=unpack('V',substr($rec,6,4))[1]; $cells[$r][$c]=$sst[$idx]??''; } $pos+=4+$sz; }
        ksort($cells); return $cells;
    }
}

$risultato = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file_xls'])) {
    $file = $_FILES['file_xls'];
    if ($file['error'] !== 0) {
        $error = "Errore upload: " . $file['error'];
    } elseif (!is_uploaded_file($file['tmp_name'])) {
        $error = "File non valido";
    } else {
        // salva temporaneamente come ARTICOLI.XLS se vuoi, oppure usa tmp
        $tmpPath = $file['tmp_name'];
        try {
            $reader = new PureXLSReader($tmpPath);
            $rows = $reader->parse();
            if (empty($rows)) throw new Exception("Nessuna riga trovata nel file");

            $header = $rows[0];
            $map = [];
            foreach ($header as $c => $v) $map[strtoupper(trim($v))] = $c;
            $map['CODICE']  = $map['CODICE']  ?? 0;
            $map['DESCRIZ'] = $map['DESCRIZ'] ?? 1;
            $map['COSTO']   = $map['COSTO']   ?? 2;
            $map['LISTINO'] = $map['LISTINO'] ?? 3;
            $map['UM']      = $map['UM']      ?? 4;
            $map['IVA']     = $map['IVA']     ?? 5;

            $stmtSelect = $pdo->prepare("SELECT id FROM articoli WHERE codice = :codice");
            $stmtUpdate = $pdo->prepare("UPDATE articoli SET descrizione=:descrizione, costo=:costo, listino=:listino, um=:um, iva=:iva, updated_at=CURRENT_TIMESTAMP WHERE codice=:codice");
            $stmtInsert = $pdo->prepare("INSERT INTO articoli (codice, descrizione, costo, listino, um, iva) VALUES (:codice, :descrizione, :costo, :listino, :um, :iva)");

            $pdo->beginTransaction();
            $ins=0; $upd=0; $skip=0; $dettagli=[];

            foreach ($rows as $ri => $row) {
                if ($ri==0) continue;
                $cod = trim((string)($row[$map['CODICE']] ?? ''));
                if ($cod==='') { $skip++; continue; }
                $cod = substr($cod,0,20);
                $des = substr(trim((string)($row[$map['DESCRIZ']] ?? '')),0,80) ?: $cod;
                $costo = floatval(str_replace(',','.',(string)($row[$map['COSTO']] ?? 0)));
                $list = floatval(str_replace(',','.',(string)($row[$map['LISTINO']] ?? 0)));
                $um = substr(strtoupper(trim((string)($row[$map['UM']] ?? 'PZ'))),0,3) ?: 'PZ';
                $iva = intval(trim((string)($row[$map['IVA']] ?? 22)));

                $stmtSelect->execute([':codice'=>$cod]);
                $exists = $stmtSelect->fetch();

                if ($exists) {
                    $stmtUpdate->execute([':codice'=>$cod, ':descrizione'=>$des, ':costo'=>$costo, ':listino'=>$list, ':um'=>$um, ':iva'=>$iva]);
                    $upd++;
                    $dettagli[] = ['tipo'=>'AGGIORNATO','codice'=>$cod,'descrizione'=>$des,'costo'=>$costo,'listino'=>$list,'um'=>$um,'iva'=>$iva];
                } else {
                    $stmtInsert->execute([':codice'=>$cod, ':descrizione'=>$des, ':costo'=>$costo, ':listino'=>$list, ':um'=>$um, ':iva'=>$iva]);
                    $ins++;
                    $dettagli[] = ['tipo'=>'INSERITO','codice'=>$cod,'descrizione'=>$des,'costo'=>$costo,'listino'=>$list,'um'=>$um,'iva'=>$iva];
                }
            }
            $pdo->commit();
            $risultato = ['tot'=>count($rows)-1, 'ins'=>$ins, 'upd'=>$upd, 'skip'=>$skip, 'dettagli'=>$dettagli];

        } catch (Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage() . "<br><small>" . nl2br($e->getTraceAsString()) . "</small>";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Import Articoli XLS</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f6f7f9;margin:0;padding:30px;color:#222}
.card{max-width:900px;margin:0 auto;background:#fff;border-radius:16px;box-shadow:0 8px 30px rgba(0,0,0,.08);padding:28px}
h1{margin:0 0 8px;font-size:24px}
.sub{color:#666;margin-bottom:22px}
.drop{border:2px dashed #cbd5e1;border-radius:12px;padding:26px;text-align:center;background:#f8fafc;transition:.2s}
.drop:hover{border-color:#3b82f6;background:#eff6ff}
input[type=file]{margin:16px 0}
.btn{background:#2563eb;color:#fff;border:0;border-radius:10px;padding:12px 20px;font-weight:600;cursor:pointer}
.btn:hover{background:#1d4ed8}
.alert{padding:14px 16px;border-radius:10px;margin:16px 0}
.alert-ok{background:#dcfce7;color:#166534;border:1px solid #bbf7d0}
.alert-err{background:#fee2e2;color:#991b1b;border:1px solid #fecaca}
table{width:100%;border-collapse:collapse;margin-top:18px;font-size:14px}
th,td{padding:10px 8px;border-bottom:1px solid #e5e7eb;text-align:left}
th{background:#f8fafc;font-weight:700}
.badge{padding:3px 8px;border-radius:999px;font-size:11px;font-weight:700}
.badge-ins{background:#dbeafe;color:#1e40af}
.badge-upd{background:#fef3c7;color:#92400e}
code{background:#f1f5f9;padding:2px 6px;border-radius:6px}
</style>
</head>
<body>
<div class="card">
    <h1>📦 Import Articoli da XLS</h1>
    <div class="sub">Carica il file <code>ARTICOLI.XLS</code> (Excel 97-2003). Se il <b>codice</b> esiste già, aggiorna descrizione, costo, listino, um, iva. Altrimenti inserisce. 100% PHP puro, nessuna libreria.</div>

    <form method="post" enctype="multipart/form-data">
        <div class="drop">
            <div>Trascina qui il file o clicca per selezionare</div>
            <input type="file" name="file_xls" accept=".xls" required>
            <div><small>Formato richiesto: .XLS (non .xlsx). Colonne: CODICE, DESCRIZ, COSTO, LISTINO, UM, IVA</small></div>
        </div>
        <div style="margin-top:16px">
            <button class="btn" type="submit">Avvia Importazione</button>
            <a href="?" style="margin-left:12px;color:#64748b;text-decoration:none">Reset</a>
        </div>
    </form>

    <?php if ($error): ?>
        <div class="alert alert-err"><b>Errore:</b><br><?= $error ?></div>
    <?php endif; ?>

    <?php if ($risultato): ?>
        <div class="alert alert-ok">
            <b>Import completato!</b><br>
            Righe lette: <?= $risultato['tot'] ?> — Inseriti: <b><?= $risultato['ins'] ?></b> — Aggiornati: <b><?= $risultato['upd'] ?></b> — Saltati: <?= $risultato['skip'] ?>
        </div>
        <table>
            <tr><th>Stato</th><th>Codice</th><th>Descrizione</th><th>Costo</th><th>Listino</th><th>UM</th><th>IVA</th></tr>
            <?php foreach ($risultato['dettagli'] as $d): ?>
            <tr>
                <td><span class="badge <?= $d['tipo']=='INSERITO'?'badge-ins':'badge-upd' ?>"><?= $d['tipo'] ?></span></td>
                <td><code><?= htmlspecialchars($d['codice']) ?></code></td>
                <td><?= htmlspecialchars($d['descrizione']) ?></td>
                <td><?= $d['costo'] ?></td>
                <td><?= $d['listino'] ?></td>
                <td><?= htmlspecialchars($d['um']) ?></td>
                <td><?= $d['iva'] ?>%</td>
            </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>

    <div style="margin-top:22px;color:#94a3b8;font-size:12px">
        Tabella: <code>articoli</code> | DB: <?= htmlspecialchars($db_file ?? 'assistenza.db') ?> | Chiave: <code>codice</code> UNIQUE
    </div>
</div>
</body>
</html>

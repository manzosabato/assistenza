<?php
/**
 * chatbox.php - Chatbox potenziata con richieste incrociate
 * Supporta: cliente + tecnico + servizio + tipo + stato + periodo + asset + articoli + fatturazione
 * 100% PHP offline
 */
require_once __DIR__ . '/db.php';

function clean($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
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

function formatRowsTabella($rows){
    foreach($rows as &$r){
        if(isset($r['data_intervento'])) $r['data_intervento']=formatData($r['data_intervento']);
        if(isset($r['data_chiusura'])) $r['data_chiusura']=formatData($r['data_chiusura']);
        if(isset($r['data_installazione'])) $r['data_installazione']=formatDataSolo($r['data_installazione']);
        if(isset($r['descrizione']) && mb_strlen($r['descrizione'])>60) $r['descrizione']=mb_substr($r['descrizione'],0,60).'...';
        if(isset($r['note']) && mb_strlen($r['note'])>80) $r['note']=mb_substr($r['note'],0,80).'...';
    }
    return $rows;
}

function format_ore($sec){
    $h=$sec/3600; if($h<0.01) return 'meno di 1 min';
    $tm=(int)round($h*60); $g=intdiv($tm,480); $r=$tm%480; $hh=intdiv($r,60); $m=$r%60;
    $p=[]; if($g>0)$p[]=$g.'g'; if($hh>0)$p[]=$hh.'h'; if($m>0&&$g==0)$p[]=$m.'m'; return implode(' ',$p).' lav.';
}

function parsePeriodo($testo){
    $testo = mb_strtolower($testo,'UTF-8');
    $oggi = new DateTime();
    $data_da = null; $data_a = null; $label = null;

    $mesi = ['gennaio'=>1,'febbraio'=>2,'marzo'=>3,'aprile'=>4,'maggio'=>5,'giugno'=>6,'luglio'=>7,'agosto'=>8,'settembre'=>9,'ottobre'=>10,'novembre'=>11,'dicembre'=>12];

    // oggi, ieri
    if(strpos($testo,'oggi')!==false){ $data_da=$oggi->format('Y-m-d'); $data_a=$oggi->format('Y-m-d'); $label='oggi '. $oggi->format('d/m/Y'); }
    elseif(strpos($testo,'ieri')!==false){ $ieri=clone $oggi; $ieri->modify('-1 day'); $data_da=$ieri->format('Y-m-d'); $data_a=$ieri->format('Y-m-d'); $label='ieri '.$ieri->format('d/m/Y'); }
    // questa settimana
    elseif(strpos($testo,'questa settimana')!==false){
        $lun=clone $oggi; $lun->modify('monday this week'); $dom=clone $lun; $dom->modify('+6 days');
        $data_da=$lun->format('Y-m-d'); $data_a=$dom->format('Y-m-d'); $label='questa settimana '.$lun->format('d/m/Y').' - '.$dom->format('d/m/Y');
    }
    elseif(strpos($testo,'ultima settimana')!==false || strpos($testo,'scorsa settimana')!==false){
        $lun=clone $oggi; $lun->modify('monday last week'); $dom=clone $lun; $dom->modify('+6 days');
        $data_da=$lun->format('Y-m-d'); $data_a=$dom->format('Y-m-d'); $label='scorsa settimana '.$lun->format('d/m/Y').' - '.$dom->format('d/m/Y');
    }
    elseif(strpos($testo,'questo mese')!==false){
        $data_da=$oggi->format('Y-m-01'); $data_a=$oggi->format('Y-m-t'); $label='questo mese '. $oggi->format('m/Y');
    }
    elseif(strpos($testo,'ultimo mese')!==false || strpos($testo,'scorso mese')!==false){
        $prev=clone $oggi; $prev->modify('first day of last month'); $data_da=$prev->format('Y-m-01'); $data_a=$prev->format('Y-m-t'); $label='scorso mese '.$prev->format('m/Y');
    }
    elseif(strpos($testo,'quest\'anno')!==false || strpos($testo,'questo anno')!==false || strpos($testo,'anno corrente')!==false){
        $data_da=$oggi->format('Y-01-01'); $data_a=$oggi->format('Y-12-31'); $label='quest\'anno '.$oggi->format('Y');
    }
    elseif(strpos($testo,'anno scorso')!==false || strpos($testo,'scorso anno')!==false){
        $y=(int)$oggi->format('Y')-1; $data_da="$y-01-01"; $data_a="$y-12-31"; $label="anno scorso $y";
    }
    else {
        // cerca mese + anno es. gennaio 2024
        foreach($mesi as $nome=>$num){
            if(preg_match('/\b'.$nome.'\s+(\d{4})\b/', $testo, $m)){
                $y=(int)$m[1]; $data_da=sprintf('%04d-%02d-01',$y,$num); $data_a=date('Y-m-t',strtotime($data_da)); $label="$nome $y"; break;
            }
        }
        // solo mese es. a gennaio / di gennaio / gennaio
        if(!$data_da){
            foreach($mesi as $nome=>$num){
                if(preg_match('/\b'.$nome.'\b/', $testo)){
                    $y=(int)$oggi->format('Y'); // anno corrente di default
                    // se c'è anche anno vicino
                    if(preg_match('/\b(\d{4})\b/', $testo, $my)) $y=(int)$my[1];
                    $data_da=sprintf('%04d-%02d-01',$y,$num); $data_a=date('Y-m-t',strtotime($data_da)); $label="$nome $y"; break;
                }
            }
        }
        // anno solo es. nel 2024
        if(!$data_da && preg_match('/\b(20\d{2})\b/', $testo, $m)){
            $y=(int)$m[1]; $data_da="$y-01-01"; $data_a="$y-12-31"; $label="anno $y";
        }
        // dal gg/mm/aaaa al gg/mm/aaaa
        if(preg_match('/dal\s+(\d{1,2}\/\d{1,2}\/\d{4})\s+al\s+(\d{1,2}\/\d{1,2}\/\d{4})/', $testo, $m)){
            $da = DateTime::createFromFormat('d/m/Y', $m[1]); $a = DateTime::createFromFormat('d/m/Y', $m[2]);
            if($da && $a){ $data_da=$da->format('Y-m-d'); $data_a=$a->format('Y-m-d'); $label='dal '.$da->format('d/m/Y').' al '.$a->format('d/m/Y'); }
        }
        // ultimi X giorni
        if(preg_match('/ultimi\s+(\d+)\s+giorni/', $testo, $m)){
            $gg=(int)$m[1]; $da=clone $oggi; $da->modify("-$gg days"); $data_da=$da->format('Y-m-d'); $data_a=$oggi->format('Y-m-d'); $label="ultimi $gg giorni";
        }
    }

    return ['da'=>$data_da,'a'=>$data_a,'label'=>$label];
}

function rispondi($domanda, $pdo){
    $domanda_orig = trim($domanda);
    $d = mb_strtolower($domanda_orig, 'UTF-8');

    // Carica dizionari per matching intelligente
    $clienti_all = $pdo->query("SELECT id, ragione_sociale FROM clienti WHERE ragione_sociale IS NOT NULL ORDER BY ragione_sociale")->fetchAll();
    $tecnici_all = $pdo->query("SELECT id, nome FROM tecnici ORDER BY nome")->fetchAll();
    $servizi_all = $pdo->query("SELECT id, nome_servizio FROM servizi ORDER BY nome_servizio")->fetchAll();
    $tipi_all = $pdo->query("SELECT id, tipo FROM tipi_intervento ORDER BY tipo")->fetchAll();

    // Helper trova per substring (più potente)
    $trovaClienteNelTesto = function($testo) use ($clienti_all){
        $testo = mb_strtolower($testo,'UTF-8');
        $trovati=[];
        foreach($clienti_all as $c){
            $nome = mb_strtolower($c['ragione_sociale'],'UTF-8');
            // match se il nome cliente è contenuto nel testo o viceversa, con almeno 3 caratteri
            if(mb_strlen($nome)>=3 && (strpos($testo,$nome)!==false || strpos($nome,$testo)!==false)){
                $trovati[]=$c;
            } else {
                // match per parole singole del nome cliente (es. Rossi in "Rossi SRL")
                $parole = preg_split('/\s+/', $nome);
                foreach($parole as $p){
                    if(mb_strlen($p)>=4 && strpos($testo,$p)!==false){
                        $trovati[]=$c; break;
                    }
                }
            }
        }
        // rimuovi duplicati
        $trovati = array_unique($trovati, SORT_REGULAR);
        return $trovati;
    };

    $trovaTecnicoNelTesto = function($testo) use ($tecnici_all){
        $testo = mb_strtolower($testo,'UTF-8');
        foreach($tecnici_all as $t){
            if(strpos($testo, mb_strtolower($t['nome'],'UTF-8'))!==false) return $t;
        }
        // cerca anche solo nome (es. Mario da Mario Rossi)
        foreach($tecnici_all as $t){
            $parti = explode(' ', mb_strtolower($t['nome'],'UTF-8'));
            foreach($parti as $p){
                if(mb_strlen($p)>=3 && strpos($testo,$p)!==false) return $t;
            }
        }
        return null;
    };

    $trovaServizioNelTesto = function($testo) use ($servizi_all){
        $testo = mb_strtolower($testo,'UTF-8');
        foreach($servizi_all as $s){
            if(strpos($testo, mb_strtolower($s['nome_servizio'],'UTF-8'))!==false) return $s;
        }
        return null;
    };

    $trovaTipoNelTesto = function($testo) use ($tipi_all){
        $testo = mb_strtolower($testo,'UTF-8');
        foreach($tipi_all as $tp){
            if(strpos($testo, mb_strtolower($tp['tipo'],'UTF-8'))!==false) return $tp;
        }
        return null;
    };

    // Estrai filtri con pattern espliciti + matching intelligente
    $filtri = [
        'cliente_id'=>null, 'cliente_nome'=>null, 'cliente_obj'=>null,
        'tecnico_id'=>null, 'tecnico_nome'=>null, 'tecnico_obj'=>null,
        'servizio_id'=>null, 'servizio_nome'=>null, 'servizio_obj'=>null,
        'tipo_id'=>null, 'tipo_nome'=>null, 'tipo_obj'=>null,
        'risolto'=>null, 'da_fatturare'=>null,
        'data_da'=>null, 'data_a'=>null, 'periodo_label'=>null
    ];

    // Pattern espliciti cliente
    if(preg_match('/cliente\s+([a-z0-9\s\.\-\'&]+)/i', $domanda_orig, $m)){
        $nome = trim($m[1]);
        // pulisci da parole tipo "con", "per", "di" finali
        $nome = preg_replace('/\s+(con|per|di|fatti|effettuati|aperti|chiusi).*$/i','',$nome);
        if(mb_strlen($nome)>=2){
            $stmt=$pdo->prepare("SELECT id, ragione_sociale FROM clienti WHERE ragione_sociale LIKE :n ORDER BY ragione_sociale LIMIT 1");
            $stmt->execute([':n'=>"%$nome%"]);
            $c=$stmt->fetch();
            if($c){ $filtri['cliente_id']=$c['id']; $filtri['cliente_nome']=$c['ragione_sociale']; $filtri['cliente_obj']=$c; }
        }
    }
    // se non trovato con pattern, prova matching intelligente su tutta la domanda
    if(!$filtri['cliente_id']){
        $trovati = $trovaClienteNelTesto($domanda_orig);
        if(count($trovati)==1){ $filtri['cliente_id']=$trovati[0]['id']; $filtri['cliente_nome']=$trovati[0]['ragione_sociale']; $filtri['cliente_obj']=$trovati[0]; }
        elseif(count($trovati)>1){
            // se più clienti trovati, prendiamo il primo ma segnaliamo ambiguità
            $filtri['cliente_id']=$trovati[0]['id']; $filtri['cliente_nome']=$trovati[0]['ragione_sociale']; $filtri['cliente_obj']=$trovati[0];
            $filtri['clienti_ambigui']=$trovati;
        }
    }

    // Tecnico esplicito
    if(preg_match('/tecnico\s+([a-z0-9\s\.\-]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $nome=preg_replace('/\s+(su|per|di|cliente|con|ha|fatti).*$/i','',$nome);
        $stmt=$pdo->prepare("SELECT id, nome FROM tecnici WHERE nome LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $t=$stmt->fetch();
        if($t){ $filtri['tecnico_id']=$t['id']; $filtri['tecnico_nome']=$t['nome']; $filtri['tecnico_obj']=$t; }
    }
    if(!$filtri['tecnico_id']){
        $t = $trovaTecnicoNelTesto($domanda_orig);
        if($t){ $filtri['tecnico_id']=$t['id']; $filtri['tecnico_nome']=$t['nome']; $filtri['tecnico_obj']=$t; }
        // pattern "fatti da Mario", "di Mario", "da Mario"
        if(!$filtri['tecnico_id'] && preg_match('/(?:fatti da|fatto da|di|da)\s+([A-Z][a-z]+(?:\s+[A-Z][a-z]+)?)/', $domanda_orig, $m)){
            $nome=trim($m[1]);
            $stmt=$pdo->prepare("SELECT id, nome FROM tecnici WHERE nome LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $t=$stmt->fetch();
            if($t){ $filtri['tecnico_id']=$t['id']; $filtri['tecnico_nome']=$t['nome']; }
        }
    }

    // Servizio
    if(preg_match('/servizio\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $stmt=$pdo->prepare("SELECT id, nome_servizio FROM servizi WHERE nome_servizio LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $s=$stmt->fetch();
        if($s){ $filtri['servizio_id']=$s['id']; $filtri['servizio_nome']=$s['nome_servizio']; }
    }
    if(!$filtri['servizio_id']){
        $s=$trovaServizioNelTesto($domanda_orig);
        if($s){ $filtri['servizio_id']=$s['id']; $filtri['servizio_nome']=$s['nome_servizio']; $filtri['servizio_obj']=$s; }
    }

    // Tipo intervento
    if(preg_match('/tipo\s+([a-z0-9\s]+)/i', $domanda_orig, $m)){
        $nome=trim($m[1]); $stmt=$pdo->prepare("SELECT id, tipo FROM tipi_intervento WHERE tipo LIKE :n LIMIT 1"); $stmt->execute([':n'=>"%$nome%"]); $tp=$stmt->fetch();
        if($tp){ $filtri['tipo_id']=$tp['id']; $filtri['tipo_nome']=$tp['tipo']; }
    }
    if(!$filtri['tipo_id']){
        $tp=$trovaTipoNelTesto($domanda_orig);
        if($tp){ $filtri['tipo_id']=$tp['id']; $filtri['tipo_nome']=$tp['tipo']; }
    }

    // Stato
    if(strpos($d,'apert')!==false && strpos($d,'chius')===false){ $filtri['risolto']=0; }
    elseif(strpos($d,'chius')!==false && strpos($d,'apert')===false){ $filtri['risolto']=1; }
    elseif(strpos($d,'aperti e chiusi')!==false){ $filtri['risolto']=null; }
    if(strpos($d,'da fatturare')!==false || strpos($d,'fatturazione')!==false){ $filtri['da_fatturare']=1; }

    // Periodo
    $periodo = parsePeriodo($domanda_orig);
    if($periodo['da']){ $filtri['data_da']=$periodo['da']; $filtri['data_a']=$periodo['a']; $filtri['periodo_label']=$periodo['label']; }

    // Costruisci WHERE per interventi
    $where=[]; $params=[];
    if($filtri['cliente_id']){ $where[]="i.cliente_id=:cliente_id"; $params[':cliente_id']=$filtri['cliente_id']; }
    if($filtri['tecnico_id']){ $where[]="i.tecnico_id=:tecnico_id"; $params[':tecnico_id']=$filtri['tecnico_id']; }
    if($filtri['servizio_id']){ $where[]="i.servizio_id=:servizio_id"; $params[':servizio_id']=$filtri['servizio_id']; }
    if($filtri['tipo_id']){ $where[]="i.tipo_id=:tipo_id"; $params[':tipo_id']=$filtri['tipo_id']; }
    if($filtri['risolto']!==null){ $where[]="i.risolto=:risolto"; $params[':risolto']=$filtri['risolto']; }
    if($filtri['da_fatturare']){ $where[]="i.da_fatturare=1"; }
    if($filtri['data_da']){ $where[]="date(i.data_intervento) >= date(:data_da)"; $params[':data_da']=$filtri['data_da']; }
    if($filtri['data_a']){ $where[]="date(i.data_intervento) <= date(:data_a)"; $params[':data_a']=$filtri['data_a']; }

    $whereSql = !empty($where) ? "WHERE ".implode(" AND ", $where) : "";
    $filtriDesc = [];
    if($filtri['cliente_nome']) $filtriDesc[]="Cliente: **{$filtri['cliente_nome']}**";
    if($filtri['tecnico_nome']) $filtriDesc[]="Tecnico: **{$filtri['tecnico_nome']}**";
    if($filtri['servizio_nome']) $filtriDesc[]="Servizio: **{$filtri['servizio_nome']}**";
    if($filtri['tipo_nome']) $filtriDesc[]="Tipo: **{$filtri['tipo_nome']}**";
    if($filtri['risolto']===0) $filtriDesc[]="Stato: **Aperti**";
    if($filtri['risolto']===1) $filtriDesc[]="Stato: **Chiusi**";
    if($filtri['da_fatturare']) $filtriDesc[]="Da fatturare";
    if($filtri['periodo_label']) $filtriDesc[]="Periodo: **{$filtri['periodo_label']}**";
    $filtriTxt = !empty($filtriDesc) ? "\n\nFiltri rilevati: ".implode(", ", $filtriDesc) : "";

    // === INTENT DETECTION POTENZIATO ===

    // 1. Saluti
    if(preg_match('/\b(ciao|salve|buongiorno|buonasera|hey)\b/', $d) && mb_strlen($d)<20){
        return [
            'tipo'=>'testo',
            'risposta'=>"Ciao! 👋 Sono la chatbox potenziata.\n\nOra capisco **richieste incrociate**:\n• \"Interventi cliente Rossi fatti da Mario a gennaio\"\n• \"Tempo medio di Mario su Rossi per Helpdesk\"\n• \"Asset di Rossi con interventi aperti\"\n• \"Clienti con più interventi aperti\"\n• \"Fatturato per cliente Rossi\"\n• \"Interventi da fatturare cliente Verdi\"\n• \"Tecnici con più chiusure su servizio Helpdesk\"\n\nProva una domanda complessa!",
            'dati'=>[]
        ];
    }

    // 2. Asset con incrocio cliente e interventi
    if(strpos($d,'asset')!==false || strpos($d,'apparato')!==false || strpos($d,'matricola')!==false){
        $sqlAsset="SELECT a.id, a.codice, a.descrizione, a.matricola, a.marca, a.modello, a.data_installazione, c.ragione_sociale as cliente, c.id as cliente_id FROM asset a LEFT JOIN clienti c ON c.id=a.cliente_id";
        $whereAsset=[]; $paramsAsset=[];
        if($filtri['cliente_id']){ $whereAsset[]="a.cliente_id=:cliente_id"; $paramsAsset[':cliente_id']=$filtri['cliente_id']; }
        if(preg_match('/matricola\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $whereAsset[]="a.matricola LIKE :mat"; $paramsAsset[':mat']="%".trim($m[1])."%"; }
        if(preg_match('/codice\s+([a-z0-9\-]+)/i', $domanda_orig, $m) && strpos($d,'articolo')===false){ $whereAsset[]="(a.codice LIKE :cod OR a.descrizione LIKE :cod)"; $paramsAsset[':cod']="%".trim($m[1])."%"; }
        $whereAssetSql = !empty($whereAsset) ? "WHERE ".implode(" AND ", $whereAsset) : "";
        $stmt=$pdo->prepare($sqlAsset." $whereAssetSql ORDER BY a.codice LIMIT 20");
        $stmt->execute($paramsAsset);
        $rows=formatRowsTabella($stmt->fetchAll());
        $count=count($rows);
        $totAsset=$pdo->query("SELECT COUNT(*) FROM asset")->fetchColumn();

        $txt="**Asset trovati: $count** (su $totAsset totali)".$filtriTxt."\n\n";
        if($filtri['cliente_id']){
            // incrocio: quanti interventi ha quel cliente
            $qInt=$pdo->prepare("SELECT COUNT(*) as tot, SUM(CASE WHEN risolto=0 THEN 1 ELSE 0 END) as aperti, SUM(CASE WHEN risolto=1 THEN 1 ELSE 0 END) as chiusi FROM interventi WHERE cliente_id=:id");
            $qInt->execute([':id'=>$filtri['cliente_id']]);
            $stats=$qInt->fetch();
            $txt.="Cliente **{$filtri['cliente_nome']}** ha **{$stats['tot']} interventi** ({$stats['aperti']} aperti, {$stats['chiusi']} chiusi) e **$count asset**.\n\n";
        }
        foreach($rows as $r){
            $txt.="• **{$r['codice']}** - {$r['descrizione']} - Matr. {$r['matricola']} - {$r['marca']} {$r['modello']} - Cliente: {$r['cliente']} - Install: ".formatDataSolo($r['data_installazione'])."\n";
        }
        if($count==0) $txt.="Nessun asset trovato con questi filtri. Prova con un cliente diverso o senza filtri.";
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // 3. Articoli
    if(strpos($d,'articolo')!==false){
        $whereArt=[]; $paramsArt=[];
        if(preg_match('/codice\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $whereArt[]="(codice LIKE :c OR descrizione LIKE :c)"; $paramsArt[':c']="%".trim($m[1])."%"; }
        elseif(preg_match('/articolo\s+([a-z0-9\-]+)/i', $domanda_orig, $m)){ $whereArt[]="(codice LIKE :c OR descrizione LIKE :c)"; $paramsArt[':c']="%".trim($m[1])."%"; }
        $whereArtSql = !empty($whereArt) ? "WHERE ".implode(" AND ", $whereArt) : "";
        $stmt=$pdo->prepare("SELECT codice, descrizione, listino, costo, um, iva FROM articoli $whereArtSql ORDER BY codice LIMIT 15");
        $stmt->execute($paramsArt);
        $rows=$stmt->fetchAll();
        $tot=$pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn();
        $txt="**Articoli trovati: ".count($rows)."** (su $tot totali)".$filtriTxt."\n\n";
        foreach($rows as $r) $txt.="• **{$r['codice']}** - {$r['descrizione']} - Listino €{$r['listino']} - Costo €{$r['costo']} - {$r['um']} - IVA {$r['iva']}%\n";
        if(empty($rows)) $txt.="Nessun articolo trovato. Prova con codice diverso.";
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // 4. Classifica clienti / tecnici / servizi (richieste incrociate)
    if(strpos($d,'classifica')!==false || strpos($d,'top')!==false || strpos($d,'più interventi')!==false || strpos($d,'con più')!==false){
        if(strpos($d,'client')!==false){
            $sql="SELECT c.ragione_sociale as cliente, COUNT(i.id) as tot, SUM(CASE WHEN i.risolto=0 THEN 1 ELSE 0 END) as aperti, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql GROUP BY c.ragione_sociale ORDER BY tot DESC LIMIT 10";
            // rimuovi filtro cliente_id per classifica clienti, altrimenti non ha senso
            $where2=array_filter($where, fn($w)=>strpos($w,'cliente_id')===false);
            $whereSql2 = !empty($where2) ? "WHERE ".implode(" AND ", $where2) : "";
            $params2=array_filter($params, fn($k)=>$k!==':cliente_id', ARRAY_FILTER_USE_KEY);
            $sql="SELECT c.ragione_sociale as cliente, COUNT(i.id) as tot, SUM(CASE WHEN i.risolto=0 THEN 1 ELSE 0 END) as aperti, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql2 GROUP BY c.ragione_sociale ORDER BY tot DESC LIMIT 10";
            $stmt=$pdo->prepare($sql); $stmt->execute($params2); $rows=$stmt->fetchAll();
            $txt="**Top 10 clienti per numero interventi**".$filtriTxt."\n\n";
            foreach($rows as $idx=>$r) $txt.="**".($idx+1).". {$r['cliente']}**: {$r['tot']} tot ({$r['aperti']} aperti, {$r['chiusi']} chiusi)\n";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
        if(strpos($d,'tecnic')!==false){
            $where2=array_filter($where, fn($w)=>strpos($w,'tecnico_id')===false);
            $whereSql2 = !empty($where2) ? "WHERE ".implode(" AND ", $where2) : "";
            $params2=array_filter($params, fn($k)=>$k!==':tecnico_id', ARRAY_FILTER_USE_KEY);
            $sql="SELECT t.nome as tecnico, COUNT(i.id) as tot, SUM(CASE WHEN i.risolto=1 THEN 1 ELSE 0 END) as chiusi FROM interventi i LEFT JOIN tecnici t ON t.id=i.tecnico_id $whereSql2 GROUP BY t.nome ORDER BY tot DESC LIMIT 10";
            $stmt=$pdo->prepare($sql); $stmt->execute($params2); $rows=$stmt->fetchAll();
            $txt="**Top 10 tecnici**".$filtriTxt."\n\n";
            foreach($rows as $idx=>$r) $txt.="**".($idx+1).". {$r['tecnico']}**: {$r['tot']} interventi, {$r['chiusi']} chiusi\n";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
        if(strpos($d,'servizi')!==false){
            $sql="SELECT s.nome_servizio as servizio, COUNT(i.id) as tot FROM interventi i LEFT JOIN servizi s ON s.id=i.servizio_id $whereSql GROUP BY s.nome_servizio ORDER BY tot DESC LIMIT 10";
            $stmt=$pdo->prepare($sql); $stmt->execute($params); $rows=$stmt->fetchAll();
            $txt="**Top servizi**".$filtriTxt."\n\n";
            foreach($rows as $r) $txt.="• **{$r['servizio']}**: {$r['tot']} interventi\n";
            return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
        }
    }

    // 5. Tempo medio con filtri incrociati
    if(strpos($d,'tempo medio')!==false || strpos($d,'quanto tempo')!==false || strpos($d,'media ore')!==false){
        $where[]="i.risolto=1"; $where[]="i.data_intervento IS NOT NULL"; $where[]="i.data_chiusura IS NOT NULL"; $where[]="datetime(i.data_chiusura)>=datetime(i.data_intervento)";
        $whereSql = "WHERE ".implode(" AND ", $where);
        $sql="SELECT i.data_intervento, i.data_chiusura, c.ragione_sociale as cliente, t.nome as tecnico, s.nome_servizio as servizio FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id $whereSql";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $rows=formatRowsTabella($stmt->fetchAll());
        $totSec=0; $cnt=0; $min=null; $max=null; $minRow=null; $maxRow=null;
        foreach($rows as $r){
            $sec=calcola_secondi_lavorativi($r['data_intervento'],$r['data_chiusura']);
            if($sec>0){ $totSec+=$sec; $cnt++; if($min===null||$sec<$min){ $min=$sec; $minRow=$r; } if($max===null||$sec>$max){ $max=$sec; $maxRow=$r; } }
        }
        if($cnt==0) return ['tipo'=>'testo','risposta'=>"Nessun intervento chiuso con date valide per i filtri selezionati".$filtriTxt,'dati'=>[]];
        $avg=$totSec/$cnt;
        $txt="**Tempo medio lavorativo** (Lun-Ven 09-13/15-19)".$filtriTxt."\n\n";
        $txt.="• **Media:** ".format_ore($avg)." (".round($avg/3600,2)."h)\n";
        $txt.="• **Campione:** $cnt interventi chiusi\n";
        $txt.="• **Totale ore:** ".round($totSec/3600,1)."h\n";
        $txt.="• **Min:** ".format_ore($min)." - Cliente {$minRow['cliente']} - Tecnico {$minRow['tecnico']} - ".formatData($minRow['data_intervento'])."\n";
        $txt.="• **Max:** ".format_ore($max)." - Cliente {$maxRow['cliente']} - Tecnico {$maxRow['tecnico']} - ".formatData($maxRow['data_intervento'])."\n\n";

        // dettaglio incrociato: se filtro cliente+tecnico, mostra dettaglio per servizio
        if($cnt>0){
            $acc=[];
            foreach($rows as $r){
                $sec=calcola_secondi_lavorativi($r['data_intervento'],$r['data_chiusura']);
                $key = $r['servizio'] ?: 'N/D';
                if(!isset($acc[$key])) $acc[$key]=['tot'=>0,'cnt'=>0];
                $acc[$key]['tot']+=$sec; $acc[$key]['cnt']++;
            }
            if(count($acc)>1){
                $txt.="Dettaglio per servizio (con questi filtri):\n";
                foreach($acc as $srv=>$v){
                    $txt.="• $srv: ".format_ore($v['tot']/$v['cnt'])." (su {$v['cnt']} casi)\n";
                }
            }
        }
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // 6. Fatturazione / Costo / Ore da fatturare - incrociato
    if(strpos($d,'fattur')!==false || strpos($d,'costo')!==false || strpos($d,'ore da fatturare')!==false || strpos($d,'fatturato')!==false){
        $sql="SELECT COUNT(*) as tot, SUM(CASE WHEN da_fatturare=1 THEN 1 ELSE 0 END) as da_fatt, SUM(costo) as tot_costo, SUM(ore_da_fatturare) as tot_ore FROM interventi i $whereSql";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $stats=$stmt->fetch();
        $txt="**Fatturazione**".$filtriTxt."\n\n";
        $txt.="• Interventi totali: {$stats['tot']}\n";
        $txt.="• Da fatturare: {$stats['da_fatt']}\n";
        $txt.="• Ore da fatturare totali: ".round($stats['tot_ore']??0,2)."h\n";
        $txt.="• Costo totale: €".round($stats['tot_costo']??0,2)."\n\n";

        // dettaglio per cliente se non filtrato per cliente
        if(!$filtri['cliente_id']){
            $sql2="SELECT c.ragione_sociale as cliente, COUNT(i.id) as tot, SUM(i.ore_da_fatturare) as ore, SUM(i.costo) as costo FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id $whereSql GROUP BY c.ragione_sociale ORDER BY costo DESC LIMIT 10";
            $stmt=$pdo->prepare($sql2); $stmt->execute($params);
            $rows=$stmt->fetchAll();
            if(!empty($rows)){
                $txt.="Top clienti per costo:\n";
                foreach($rows as $r) $txt.="• {$r['cliente']}: €".round($r['costo']??0,2)." - {$r['ore']}h - {$r['tot']} int.\n";
            }
        }
        return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
    }

    // 7. Interventi - query principale con tutti i filtri incrociati
    // Se ci sono filtri, mostra interventi filtrati
    if(!empty($where) || strpos($d,'intervent')!==false || strpos($d,'mostra')!==false || strpos($d,'elenca')!==false || strpos($d,'cerca')!==false){
        $lim=10;
        if(preg_match('/ultimi\s+(\d+)/', $d, $m)) $lim=min((int)$m[1],30);
        if(preg_match('/primi\s+(\d+)/', $d, $m)) $lim=min((int)$m[1],30);

        $sql="SELECT i.id, c.ragione_sociale as cliente, t.nome as tecnico, s.nome_servizio as servizio, tp.tipo as tipo, i.data_intervento, i.data_chiusura, i.risolto, i.da_fatturare, i.costo, i.ore_da_fatturare, i.note FROM interventi i LEFT JOIN clienti c ON c.id=i.cliente_id LEFT JOIN tecnici t ON t.id=i.tecnico_id LEFT JOIN servizi s ON s.id=i.servizio_id LEFT JOIN tipi_intervento tp ON tp.id=i.tipo_id $whereSql ORDER BY i.data_intervento DESC LIMIT $lim";
        $stmt=$pdo->prepare($sql); $stmt->execute($params);
        $rows=formatRowsTabella($stmt->fetchAll());

        // count totale con stessi filtri
        $sqlCount="SELECT COUNT(*) FROM interventi i $whereSql";
        $stmt=$pdo->prepare($sqlCount); $stmt->execute($params);
        $tot=(int)$stmt->fetchColumn();

        if($tot==0){
            $txt="**Nessun intervento trovato** con i filtri:". $filtriTxt ."\n\nProva a togliere qualche filtro o verifica i nomi (es. cliente, tecnico).";
            return ['tipo'=>'testo','risposta'=>$txt,'dati'=>[]];
        }

        $txt="**Trovati $tot interventi**". $filtriTxt ." - Mostro ultimi $lim:\n\n";
        foreach($rows as $r){
            $stato=$r['risolto']?'✅ Chiuso':'🟡 Aperto';
            $fatt=$r['da_fatturare']?'💰 Da fatturare':'';
            $txt.="• **ID {$r['id']}** - {$r['cliente']} - {$r['tecnico']} - {$r['servizio']} - {$r['tipo']} - ".formatData($r['data_intervento'])." - $stato $fatt\n";
            if(!empty($r['note']) && mb_strlen($r['note'])<100) $txt.="  Note: ".mb_substr($r['note'],0,80)."\n";
        }
        if($tot>$lim) $txt.="\n... e altri ".($tot-$lim)." interventi. Chiedi \"mostra ultimi 20\" per vederne di più.";

        // Se filtro cliente, aggiungi info asset e fatturazione incrociata
        if($filtri['cliente_id']){
            $qAsset=$pdo->prepare("SELECT COUNT(*) FROM asset WHERE cliente_id=:id"); $qAsset->execute([':id'=>$filtri['cliente_id']]); $totAsset=(int)$qAsset->fetchColumn();
            $qFatt=$pdo->prepare("SELECT SUM(costo) as costo, SUM(ore_da_fatturare) as ore, SUM(CASE WHEN da_fatturare=1 THEN 1 ELSE 0 END) as da_fatt FROM interventi WHERE cliente_id=:id"); $qFatt->execute([':id'=>$filtri['cliente_id']]); $f=$qFatt->fetch();
            $txt.="\n\n**Info incrociate cliente {$filtri['cliente_nome']}:**\n";
            $txt.="• Asset: $totAsset\n";
            $txt.="• Totale interventi: $tot (di cui ".($tot-$rows[0]['risolto']??0).")\n";
            $txt.="• Da fatturare: ".($f['da_fatt']??0)." - Ore: ".round($f['ore']??0,1)."h - Costo: €".round($f['costo']??0,2)."\n";
        }

        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // 8. Clienti generico
    if(strpos($d,'client')!==false){
        $q=$pdo->query("SELECT COUNT(*) FROM clienti"); $tot=(int)$q->fetchColumn();
        $q=$pdo->query("SELECT ragione_sociale, citta, telefono FROM clienti ORDER BY ragione_sociale LIMIT 10");
        $rows=$q->fetchAll();
        $txt="Ci sono **$tot clienti** in anagrafica. Ecco i primi 10:\n";
        foreach($rows as $r) $txt.="• {$r['ragione_sociale']} - {$r['citta']} - {$r['telefono']}\n";
        $txt.="\nChiedi \"interventi cliente Rossi\" per incrociare con interventi e asset.";
        return ['tipo'=>'tabella','risposta'=>$txt,'dati'=>$rows];
    }

    // Fallback intelligente
    return [
        'tipo'=>'testo',
        'risposta'=>"Non ho capito bene, ma posso fare **richieste incrociate**. Prova con:\n\n• **\"Interventi cliente Rossi fatti da Mario\"**\n• **\"Interventi cliente Rossi servizio Helpdesk a gennaio 2024\"**\n• **\"Tempo medio di Mario per cliente Rossi\"**\n• **\"Asset di Rossi con interventi aperti\"**\n• **\"Clienti con più interventi aperti\"**\n• **\"Tecnici con più chiusure su Helpdesk\"**\n• **\"Fatturato cliente Rossi\"**\n• **\"Interventi da fatturare cliente Verdi\"**\n• **\"Ultimi 10 interventi chiusi di Mario su Rossi\"**\n\nDimmi cliente + tecnico + servizio + periodo insieme!",
        'dati'=>[]
    ];
}

// API
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['domanda'])){
    header('Content-Type: application/json; charset=UTF-8');
    $domanda = trim($_POST['domanda']);
    if($domanda===''){ echo json_encode(['risposta'=>'Scrivi una domanda!']); exit; }
    $res = rispondi($domanda, $pdo);
    echo json_encode($res, JSON_UNESCAPED_UNICODE); exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Chatbox Potenziata - Richieste Incrociate</title>
<script src="https://cdn.tailwindcss.com"></script>
<style>
.chat-bubble{ max-width:85%; word-wrap:break-word; white-space:pre-wrap; }
.typing:after{ content:'...'; animation: dots 1s infinite; }
@keyframes dots{ 0%{ content:'.'; } 33%{ content:'..'; } 66%{ content:'...'; } }
</style>
</head>
<body class="bg-slate-900 min-h-screen flex flex-col">
<div class="bg-slate-800 border-b border-slate-700 p-4">
<div class="max-w-5xl mx-auto flex justify-between items-center">
<div class="flex items-center gap-3">
<div class="w-10 h-10 bg-gradient-to-br from-cyan-500 to-blue-600 rounded-full flex items-center justify-center text-xl">💬</div>
<div>
<h1 class="text-white font-bold text-lg">Chatbox Potenziata - Richieste Incrociate</h1>
<p class="text-xs text-slate-400">Cliente + Tecnico + Servizio + Tipo + Periodo + Asset + Fatturazione</p>
</div>
</div>
<div class="flex gap-2">
<a href="esporta_excel.php" class="bg-slate-700 hover:bg-slate-600 text-white text-xs px-3 py-2 rounded-full">📊 Dashboard</a>
<button onclick="clearChat()" class="bg-slate-700 hover:bg-slate-600 text-white text-xs px-3 py-2 rounded-full">🗑️ Pulisci</button>
</div>
</div>
</div>

<div class="flex-1 max-w-5xl w-full mx-auto p-4 flex flex-col">
<div id="chat" class="flex-1 space-y-4 overflow-auto pb-4" style="min-height:60vh;">
<div class="flex gap-3">
<div class="w-8 h-8 bg-cyan-600 rounded-full flex items-center justify-center flex-shrink-0">🤖</div>
<div class="bg-slate-800 border border-slate-700 rounded-2xl rounded-tl-sm p-4 text-sm text-slate-200 chat-bubble">
<b>Chatbox potenziata con richieste incrociate! 🚀</b><br><br>
Ora capisco combinazioni complesse:<br>
• <b>Cliente:</b> <?= $pdo->query("SELECT COUNT(*) FROM clienti")->fetchColumn() ?> clienti<br>
• <b>Interventi:</b> <?= $pdo->query("SELECT COUNT(*) FROM interventi")->fetchColumn() ?> totali<br>
• <b>Tecnici:</b> <?= $pdo->query("SELECT COUNT(*) FROM tecnici")->fetchColumn() ?> - <?= implode(', ', array_column($pdo->query("SELECT nome FROM tecnici LIMIT 5")->fetchAll(), 'nome')) ?><br>
• <b>Servizi:</b> <?= implode(', ', array_column($pdo->query("SELECT nome_servizio FROM servizi")->fetchAll(), 'nome_servizio')) ?><br>
• <b>Tipi:</b> <?= implode(', ', array_column($pdo->query("SELECT tipo FROM tipi_intervento")->fetchAll(), 'tipo')) ?><br>
• <b>Asset:</b> <?= $pdo->query("SELECT COUNT(*) FROM asset")->fetchColumn() ?> - <b>Articoli:</b> <?= $pdo->query("SELECT COUNT(*) FROM articoli")->fetchColumn() ?><br><br>
<b>Prova domande incrociate:</b><br>
<i>"Interventi cliente Rossi fatti da Mario a gennaio"</i><br>
<i>"Tempo medio di Mario su cliente Rossi per Helpdesk"</i><br>
<i>"Asset di Rossi con quanti interventi aperti"</i><br>
<i>"Fatturato per cliente Rossi"</i>
</div>
</div>
</div>

<div class="mb-3">
<div class="text-center text-[11px] text-slate-500 mb-2">Esempi di richieste incrociate - clicca per provare</div>
<div class="flex flex-wrap gap-2 justify-center">
<button onclick="ask('Interventi cliente Rossi fatti da Mario')" class="bg-slate-800 hover:bg-violet-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">👤 Rossi + 👨‍🔧 Mario</button>
<button onclick="ask('Interventi cliente Rossi servizio Helpdesk a gennaio 2024')" class="bg-slate-800 hover:bg-violet-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">👤 Rossi + 🛠️ Helpdesk + 📅 Gen 2024</button>
<button onclick="ask('Tempo medio di Mario per cliente Rossi')" class="bg-slate-800 hover:bg-cyan-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">⏱️ Mario su Rossi</button>
<button onclick="ask('Asset di Rossi con interventi aperti')" class="bg-slate-800 hover:bg-emerald-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">💻 Asset Rossi + 🟡 Aperti</button>
<button onclick="ask('Clienti con più interventi aperti')" class="bg-slate-800 hover:bg-amber-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">📊 Top clienti aperti</button>
<button onclick="ask('Tecnici con più chiusure su servizio Helpdesk')" class="bg-slate-800 hover:bg-blue-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">🏆 Top tecnici Helpdesk</button>
<button onclick="ask('Fatturato per cliente Rossi')" class="bg-slate-800 hover:bg-green-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">💰 Fatturato Rossi</button>
<button onclick="ask('Interventi da fatturare cliente Verdi aperti')" class="bg-slate-800 hover:bg-green-700 border border-slate-700 text-xs text-slate-300 px-3 py-1.5 rounded-full">💸 Da fatturare Verdi</button>
</div>
</div>

<div class="bg-slate-800 border border-slate-700 rounded-2xl p-2 flex gap-2">
<input id="input" type="text" placeholder="Scrivi richiesta incrociata... es. Interventi Rossi fatti da Mario a gennaio per Helpdesk" class="flex-1 bg-transparent text-white text-sm px-4 py-3 outline-none placeholder-slate-500" onkeypress="if(event.key==='Enter') send()">
<button onclick="send()" class="bg-gradient-to-r from-violet-600 to-indigo-600 hover:from-violet-500 hover:to-indigo-500 text-white font-bold px-6 py-3 rounded-xl text-sm">Invia</button>
</div>
<p class="text-[10px] text-slate-500 text-center mt-2">Chatbox potenziata offline - Cliente + Tecnico + Servizio + Tipo + Periodo + Asset + Fatturazione - Nessun dato esterno</p>
</div>

<script>
const chat = document.getElementById('chat');
const input = document.getElementById('input');
function ask(txt){ input.value = txt; send(); }
function addMessage(text, isUser){
    const div = document.createElement('div');
    div.className = 'flex gap-3 ' + (isUser ? 'justify-end' : '');
    if(isUser){
        div.innerHTML = `<div class="bg-gradient-to-r from-violet-600 to-indigo-600 text-white rounded-2xl rounded-tr-sm p-4 text-sm chat-bubble">${escapeHtml(text)}</div><div class="w-8 h-8 bg-slate-600 rounded-full flex items-center justify-center flex-shrink-0">🧑</div>`;
    } else {
        let html = escapeHtml(text).replace(/\*\*(.*?)\*\*/g, '<b>$1</b>').replace(/\n/g,'<br>');
        div.innerHTML = `<div class="w-8 h-8 bg-violet-600 rounded-full flex items-center justify-center flex-shrink-0">🤖</div><div class="bg-slate-800 border border-slate-700 rounded-2xl rounded-tl-sm p-4 text-sm text-slate-200 chat-bubble">${html}</div>`;
    }
    chat.appendChild(div);
    chat.scrollTop = chat.scrollHeight;
    return div;
}
function escapeHtml(t){ const d=document.createElement('div'); d.textContent=t; return d.innerHTML; }
function clearChat(){ chat.innerHTML = ''; addMessage('Chat pulita! Prova una richiesta incrociata.', false); }

function renderClearTable(dati, tipo){
    if(!dati || dati.length===0) return '<div class="p-4 text-center text-slate-500">Nessun dato</div>';

    const labelMap = {
        'id': 'ID',
        'cliente': 'Cliente',
        'ragione_sociale': 'Cliente',
        'tecnico': 'Tecnico',
        'nome': 'Tecnico',
        'servizio': 'Servizio',
        'nome_servizio': 'Servizio',
        'tipo': 'Tipo',
        'data_intervento': 'Data Intervento',
        'data_chiusura': 'Data Chiusura',
        'risolto': 'Stato',
        'da_fatturare': 'Fatturazione',
        'costo': 'Costo €',
        'ore_da_fatturare': 'Ore',
        'codice': 'Codice',
        'descrizione': 'Descrizione',
        'matricola': 'Matricola',
        'marca': 'Marca',
        'modello': 'Modello',
        'citta': 'Città',
        'telefono': 'Telefono',
        'listino': 'Listino €',
        'um': 'UM',
        'iva': 'IVA %',
        'tot': 'Totale',
        'aperti': 'Aperti',
        'chiusi': 'Chiusi',
        'cliente_id': 'ID Cliente',
        'data_installazione': 'Installazione'
    };

    // Scegli colonne più utili in base ai dati - evita ID tecnici inutili
    let keys = Object.keys(dati[0]);
    // Nascondi colonne poco utili
    const hide = ['cliente_id'];
    keys = keys.filter(k=>!hide.includes(k));

    // Ordine preferito per interventi
    const ordinePref = ['id','cliente','tecnico','servizio','tipo','data_intervento','data_chiusura','risolto','da_fatturare','costo','ore_da_fatturare','codice','descrizione','matricola','marca','modello','citta','telefono','listino'];
    keys.sort((a,b)=>{
        let ia = ordinePref.indexOf(a); let ib = ordinePref.indexOf(b);
        if(ia===-1) ia=999; if(ib===-1) ib=999;
        return ia-ib;
    });

    function formatVal(k,v){
        if(v===null || v===undefined) return '<span class="text-slate-400">-</span>';
        v = String(v);
        if(k==='risolto'){
            const isChiuso = v==='1' || v==='true' || v.toLowerCase()==='chiuso';
            return isChiuso 
                ? '<span class="inline-flex items-center gap-1 bg-emerald-100 text-emerald-800 border border-emerald-200 text-xs font-bold px-2.5 py-1 rounded-full">✅ Chiuso</span>'
                : '<span class="inline-flex items-center gap-1 bg-amber-100 text-amber-800 border border-amber-200 text-xs font-bold px-2.5 py-1 rounded-full">🟡 Aperto</span>';
        }
        if(k==='da_fatturare'){
            const si = v==='1' || v.toLowerCase()==='sì' || v.toLowerCase()==='si' || v==='true';
            return si 
                ? '<span class="inline-flex bg-blue-100 text-blue-800 border border-blue-200 text-xs font-bold px-2 py-1 rounded-full">💰 Sì</span>'
                : '<span class="text-slate-400 text-xs">No</span>';
        }
        if(k.includes('data_') && v!=='N/D'){
            // prova a formattare data
            return `<span class="font-mono text-xs font-semibold text-slate-700">${escapeHtml(v)}</span>`;
        }
        if(k==='costo' || k==='listino'){
            const num = parseFloat(v);
            if(!isNaN(num)) return `<span class="font-bold text-slate-900">€${num.toFixed(2)}</span>`;
        }
        if(k==='id'){
            return `<span class="inline-flex bg-slate-900 text-white text-xs font-black px-2 py-1 rounded">#${escapeHtml(v)}</span>`;
        }
        if(k==='cliente' || k==='ragione_sociale'){
            return `<span class="font-bold text-blue-800">${escapeHtml(v)}</span>`;
        }
        if(k==='tecnico' || k==='nome'){
            return `<span class="font-semibold text-violet-800">${escapeHtml(v)}</span>`;
        }
        if(k==='servizio' || k==='nome_servizio'){
            return `<span class="inline-flex bg-cyan-50 text-cyan-800 border border-cyan-200 text-xs font-bold px-2 py-1 rounded-full">${escapeHtml(v)}</span>`;
        }
        return escapeHtml(v);
    }

    let html = '';
    // Header tabella con contatore
    html += `<div class="bg-gradient-to-r from-slate-900 to-slate-800 text-white px-5 py-3 flex justify-between items-center">
                <div class="font-bold text-sm">📋 Risultati: ${dati.length} ${dati.length===1?'riga':'righe'}</div>
                <div class="text-[11px] text-slate-300">Tabella chiara e leggibile - sfondo bianco</div>
             </div>`;

    html += '<div class="overflow-auto"><table class="w-full text-sm text-left border-collapse">';
    // THEAD - nero ben leggibile
    html += '<thead><tr class="bg-slate-100 border-b-2 border-slate-900">';
    keys.forEach(k=>{
        const label = labelMap[k] || k.replace(/_/g,' ').replace(/\b\w/g,l=>l.toUpperCase());
        html += `<th class="px-4 py-3 text-xs font-black uppercase tracking-wider text-slate-900 border-r border-slate-200 last:border-0" style="color:#0f172a !important;">${label}</th>`;
    });
    html += '</tr></thead><tbody>';

    dati.forEach((row, idx)=>{
        const bg = idx%2===0 ? 'bg-white' : 'bg-slate-50';
        html += `<tr class="${bg} border-b border-slate-200 hover:bg-blue-50 transition-colors">`;
        keys.forEach(k=>{
            html += `<td class="px-4 py-3 text-sm text-slate-800 border-r border-slate-100 last:border-0" style="color:#1e293b !important;">${formatVal(k, row[k])}</td>`;
        });
        html += '</tr>';
    });

    html += '</tbody></table></div>';
    html += '<div class="bg-slate-50 border-t border-slate-200 px-4 py-2 text-[11px] text-slate-600 text-center">✅ Legenda: <span class="inline-flex bg-emerald-100 text-emerald-800 px-2 py-0.5 rounded-full text-[10px]">Chiuso</span> <span class="inline-flex bg-amber-100 text-amber-800 px-2 py-0.5 rounded-full text-[10px]">Aperto</span> <span class="inline-flex bg-blue-100 text-blue-800 px-2 py-0.5 rounded-full text-[10px]">Da fatturare</span> - Testo nero su bianco ben leggibile</div>';

    return html;
}

async function send(){

    const domanda = input.value.trim();
    if(!domanda) return;
    addMessage(domanda, true);
    input.value = '';
    const typing = addMessage('Analizzo filtri incrociati...', false);
    typing.querySelector('.chat-bubble').classList.add('typing');
    try{
        const form = new FormData();
        form.append('domanda', domanda);
        const res = await fetch('chatbox.php', { method:'POST', body:form });
        const data = await res.json();
        typing.remove();
        addMessage(data.risposta, false);
        if(data.dati && data.dati.length>0){
            const html = renderClearTable(data.dati, data.tipo_risposta || data.tipo);
            const div = document.createElement('div');
            div.className = 'flex gap-3';
            div.innerHTML = `<div class="w-8 h-8 flex-shrink-0"></div><div class="bg-white border-2 border-slate-200 rounded-2xl shadow-xl p-0 overflow-hidden" style="max-width:92%; width:100%">${html}</div>`;
            chat.appendChild(div);
            chat.scrollTop = chat.scrollHeight;
        }
    } catch(e){
        typing.remove();
        addMessage('Errore: '+e.message, false);
    }
}
</script>
</body>
</html>

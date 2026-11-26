<?php // form_asset_man_tec.php - Manuale tecnico particolareggiato per tecnici - form_asset.php ?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manuale Tecnico - form_asset.php - per Tecnici</title>
<style>
:root{--blu:#0f172a;--blu2:#1e40af;--accent:#2563eb;--bg:#f8fafc;--card:#fff;--border:#e2e8f0;--code:#0f172a;--ok:#16a34a;--warn:#f59e0b;--red:#dc2626}
*{box-sizing:border-box}
body{margin:0;font-family:'JetBrains Mono',Consolas,monospace,'Segoe UI',sans-serif;background:var(--bg);color:#1e293b;line-height:1.7;font-size:13.5px}
header{background:linear-gradient(135deg,var(--blu),var(--blu2));color:white;padding:28px 24px;position:sticky;top:0;z-index:100}
header h1{margin:0;font-size:22px}
header p{margin:8px 0 0;opacity:0.85;font-size:13px}
.container{max-width:1300px;margin:0 auto;padding:20px;display:grid;grid-template-columns:280px 1fr;gap:20px}
nav{position:sticky;top:100px;align-self:start;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:14px;max-height:calc(100vh - 120px);overflow:auto}
nav h3{font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#64748b;margin:0 0 8px}
nav a{display:block;padding:6px 10px;border-radius:6px;text-decoration:none;color:#334155;font-size:12.5px}
nav a:hover{background:#eef2ff;color:var(--blu2)}
nav a.active{background:var(--blu);color:white}
main{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:28px}
section{margin-bottom:48px;scroll-margin-top:110px}
section h2{color:var(--blu);border-bottom:2px solid #e2e8f0;padding-bottom:6px;font-size:17px;margin-top:0}
section h3{font-size:14px;color:var(--blu2);margin:20px 0 8px;border-left:3px solid var(--accent);padding-left:10px}
section h4{font-size:12px;color:#475569;margin:14px 0 6px;text-transform:uppercase;letter-spacing:0.5px}
code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:12px;color:#0f172a}
pre{background:var(--code);color:#e2e8f0;padding:14px;border-radius:8px;overflow:auto;font-size:12px;line-height:1.5;margin:10px 0}
.table{width:100%;border-collapse:collapse;margin:10px 0;font-size:12.5px}
.table th,.table td{border:1px solid var(--border);padding:7px 9px;text-align:left}
.table th{background:#f8fafc;font-weight:700}
.badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:bold;color:white}
.b-red{background:var(--red)}.b-green{background:var(--ok)}.b-blue{background:var(--accent)}.b-orange{background:var(--warn)}
.callout{border-left:4px solid var(--accent);background:#eff6ff;padding:10px 12px;border-radius:0 8px 8px 0;margin:12px 0;font-size:12.5px}
.callout.warn{border-color:var(--warn);background:#fffbeb}
.callout.danger{border-color:var(--red);background:#fef2f2}
.callout.ok{border-color:var(--ok);background:#f0fdf4}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
@media(max-width:1000px){.container{grid-template-columns:1fr}nav{position:static}}
</style>
</head>
<body>
<header>
<h1>📘 Manuale Tecnico - form_asset.php - Gestione Asset</h1>
<p>Rivolto a tecnici / sviluppatori manutentori - Architettura, DB, API, calendario FullCalendar, modali, filtri, workflow appuntamento</p>
<p>File: <code>form_asset.php</code> | <code>form_asset_man_tec.php</code> (questo manuale) | DB: <code>assistenza.db</code> | Generato: <?= date('d/m/Y H:i:s') ?></p>
</header>
<div class="container">
<nav>
<h3>Indice Tecnico</h3>
<a href="#overview">1. Overview & Scopo</a>
<a href="#arch">2. Architettura file</a>
<a href="#bootstrap">3. Bootstrap & Auto-migrazione</a>
<a href="#db">4. Schema DB asset/articoli</a>
<a href="#api">5. API AJAX articoli</a>
<a href="#app">6. Workflow appuntamento</a>
<a href="#crud">7. CRUD POST save/update/delete</a>
<a href="#params">8. Parametri GET m/y/cal/sort</a>
<a href="#queries">9. Query principali</a>
<a href="#calendar">10. Calendario FullCalendar</a>
<a href="#frontend">11. Frontend CSS/HTML</a>
<a href="#modal">12. Modali Form & Articoli</a>
<a href="#js">13. JavaScript - mappa articoli</a>
<a href="#table">14. Tabella & filtri colonna</a>
<a href="#security">15. Sicurezza & limiti</a>
<a href="#deploy">16. Deploy, debug, TODO</a>
</nav>
<main>

<section id="overview">
<h2>1. Overview & Scopo</h2>
<p><b>form_asset.php</b> è il modulo dedicato alla gestione parco macchine / asset dei clienti. Permette a un tecnico di censire apparecchiature con matricola, marca/modello, date installazione/revisione/garanzia, note, link, flag appuntamento e attivo. Integra calendario revisioni con FullCalendar e selettore articoli da tabella <code>articoli</code>.</p>
<div class="callout ok"><b>Flusso tipico tecnico:</b> Cliente chiama → verifica asset in dashboard → clicca Asset → apre form_asset.php → inserisce nuova macchina (codice articolo da tabella articoli) → imposta data revisione → evento appare su calendario → quando scade, da calendario genera appuntamento in dashboard.php via <code>?app_id</code>.</div>
</section>

<section id="arch">
<h2>2. Architettura file</h2>
<pre>
assistenza.db
├── asset(id PK, cliente_id FK, codice, descrizione, matricola, data_installazione, data_revisione, marca, modello, appuntamento INT 0/1, note TEXT, Link TEXT, garanzia DATE, attivo INT 0/1)
├── clienti(id, ragione_sociale, ...)
├── articoli(codice PK, descrizione)
└── ...

form_asset.php
├── Blocco 0: Auto-migrazione colonne (ALTER TABLE ADD COLUMN se non esiste)
├── Blocco 1: API ?ajax=articoli&q= -> JSON 50/100 risultati
├── Blocco 2: GET ?app_id & d & cid & note -> UPDATE asset.appuntamento=1 + redirect dashboard.php?data_nuovo=...&cliente_id=...&note=...
├── Blocco 3: POST save/update/delete -> INSERT/UPDATE/DELETE asset + redirect ?status=
├── Blocco 4: GET params m/y/cal/sort_col/sort_dir/edit
├── Blocco 5: Query clienti, asset_in_modifica, assets, articoli, eventi calendario
└── Blocco 6: HTML + CSS + FullCalendar + modali + tabella filtri

get_asset_json.php (usato da dashboard.php e clienti.php)
└── SELECT asset WHERE cliente_id=? -> HTML checkbox list

dashboard.php link:
calendario.php -> dashboard.php?data_nuovo=...&cliente_id=...&note=
form_asset.php?app_id=ID&d=Y-m-d&cid=cliente_id&note=... -> dashboard.php?data_nuovo=...
</pre>
</section>

<section id="bootstrap">
<h2>3. Bootstrap & Auto-migrazione</h2>
<pre>
try{
  $db = new PDO('sqlite:assistenza.db');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $colonne_da_controllare = [
    "appuntamento"=>"INTEGER DEFAULT 0",
    "note"=>"TEXT",
    "Link"=>"TEXT",
    "garanzia"=>"DATE",
    "attivo"=>"INTEGER DEFAULT 1"
  ];
  foreach($colonne as $col=>$def){
    try{ $db->exec("ALTER TABLE asset ADD COLUMN $col $def"); }
    catch(PDOException $e){
      if(strpos($e->getMessage(),'duplicate column name')===false && strpos(...'already exists')===false) throw $e;
    }
  }
}catch(PDOException $e){ die("Errore di connessione: ".$e->getMessage()); }
</pre>
<div class="callout warn"><b>Nota:</b> Migrazione "best effort" - se colonna esiste ignora errore. Non usa IF NOT EXISTS perché SQLite vecchio non supporta. Tutte colonne aggiunte nullable con default. Da verificare in produzione se asset esiste già, altrimenti CREATE TABLE mancante (dovrebbe essere in db.php).</div>
</section>

<section id="db">
<h2>4. Schema DB asset / articoli</h2>
<table class="table">
<tr><th>Tabella</th><th>Campo</th><th>Tipo</th><th>Note tecniche</th></tr>
<tr><td>asset</td><td>id</td><td>INTEGER PK AUTOINCREMENT</td><td>Chiave primaria</td></tr>
<tr><td>asset</td><td>cliente_id</td><td>INTEGER FK</td><td>clienti.id, LEFT JOIN in query</td></tr>
<tr><td>asset</td><td>codice</td><td>TEXT</td><td>Codice articolo, da tabella articoli.codice, autocomplete</td></tr>
<tr><td>asset</td><td>descrizione</td><td>TEXT</td><td>Descrizione articolo, auto-compilata da articoli.descrizione via JS mapByCodice</td></tr>
<tr><td>asset</td><td>matricola</td><td>TEXT</td><td>Matricola fisica macchina</td></tr>
<tr><td>asset</td><td>data_installazione</td><td>DATE/TEXT</td><td>YYYY-MM-DD</td></tr>
<tr><td>asset</td><td>data_revisione</td><td>DATE/TEXT</td><td>Data usata per calendario FullCalendar start, sorting default DESC</td></tr>
<tr><td>asset</td><td>marca</td><td>TEXT</td><td></td></tr>
<tr><td>asset</td><td>modello</td><td>TEXT</td><td></td></tr>
<tr><td>asset</td><td>appuntamento</td><td>INTEGER 0/1 DEFAULT 0</td><td>Flag se già generato appuntamento in dashboard. Se 1 verde SI, se 0 rosso NO. Settato a 1 da ?app_id</td></tr>
<tr><td>asset</td><td>note</td><td>TEXT</td><td>Note libere, colonna aggiunta via migrazione, case-insensitive $_POST['note'] o $_POST['Note']</td></tr>
<tr><td>asset</td><td>Link</td><td>TEXT</td><td>URL manuale/scheda, case sensitive L maiuscola, render <a href Link target _blank></td></tr>
<tr><td>asset</td><td>garanzia</td><td>DATE</td><td>Data scadenza garanzia, DATE</td></tr>
<tr><td>asset</td><td>attivo</td><td>INTEGER 0/1 DEFAULT 1</td><td>Flag attivo, verde SI rosso NO, filtro manuale</td></tr>
<tr><td>articoli</td><td>codice</td><td>TEXT PK</td><td>Codice articolo, usato per LIKE search</td></tr>
<tr><td>articoli</td><td>descrizione</td><td>TEXT</td><td></td></tr>
</table>
<div class="callout danger"><b>SQL Injection in edit:</b> <code>$db->query("SELECT * FROM asset WHERE id = " . (int)$_GET['edit'])</code> usa cast (int) quindi sicuro, ma meglio prepared statement. In sort_col/sort_dir c'è interpolazione diretta <code>ORDER BY a.$sort_col $sort_dir</code> - vulnerabile se sort_col non whitelistato. Da mettere whitelist: <code>in_array($sort_col, ['ragione_sociale','codice','data_revisione',...])</code> altrimenti injection.</div>
</section>

<section id="api">
<h2>5. API AJAX articoli</h2>
<pre>
GET form_asset.php?ajax=articoli&q=ricerca

if(isset($_GET['ajax']) && $_GET['ajax']==='articoli'){
  header('Content-Type: application/json');
  $q=$_GET['q']??'';
  if($q!==''){
    $stmt=$db->prepare("SELECT codice, descrizione FROM articoli WHERE codice LIKE ? OR descrizione LIKE ? ORDER BY codice ASC LIMIT 50");
    $like="%$q%";
    $stmt->execute([$like,$like]);
  } else {
    $stmt=$db->query("SELECT codice, descrizione FROM articoli ORDER BY codice ASC LIMIT 100");
  }
  echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
  exit;
}
</pre>
<p>Usata da JS filtro live modal articoli quando q.length>=2, ma attualmente non aggiorna DOM (placeholder). Potenziale miglioramento: sostituire lista con risultati AJAX.</p>
</section>

<section id="app">
<h2>6. Workflow appuntamento</h2>
<pre>
GET form_asset.php?app_id=ID&d=Y-m-d&cid=cliente_id&note=...

$db->prepare("UPDATE asset SET appuntamento=1 WHERE id=?")->execute([$_GET['app_id']]);
header("Location: dashboard.php?data_nuovo=".$_GET['d']."T09:00&cliente_id=".$_GET['cid']."&note=".urlencode($_GET['note']));
exit;

In dashboard.php:
$prefill_data = $_GET['data_nuovo'] ?? date('Y-m-d\TH:i');
$prefill_cliente = $_GET['cliente_id'] ?? '';
$prefill_note = $_GET['note'] ?? '';
Se data_nuovo o cliente_id presenti, JS apriNuovoIntervento() automatico.

Flusso:
Calendario FullCalendar mostra evento data_revisione
Tecnico clicca su evento -> modal mostra dettagli + bottone "Crea appuntamento" (non visibile in questo file ma in calendario.php o in eventClick)
Quel bottone linka a form_asset.php?app_id=...&d=data_revisione&cid=cliente_id&note=Revisione codice descrizione
form_asset.php marca appuntamento=1 e redirect a dashboard con form precompilato.
</pre>
</section>

<section id="crud">
<h2>7. CRUD POST save/update/delete</h2>
<pre>
if($_SERVER['REQUEST_METHOD']==='POST'){
  $app = isset($_POST['appuntamento'])?1:0;
  $attivo = isset($_POST['attivo'])?1:0;
  $note = $_POST['note'] ?? $_POST['Note'] ?? '';
  $link = $_POST['Link'] ?? '';
  $garanzia = $_POST['garanzia'] ?? '';

  if(isset($_POST['save'])){
    INSERT INTO asset (cliente_id, codice, descrizione, matricola, data_installazione, data_revisione, marca, modello, appuntamento, note, Link, garanzia, attivo) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
    ->execute([$_POST['cliente_id'], $_POST['codice'], $_POST['descrizione'], $_POST['matricola'], $_POST['data_installazione'], $_POST['data_revisione'], $_POST['marca'], $_POST['modello'], $app, $note, $link, $garanzia, $attivo]);
    header("Location: form_asset.php?status=success");

  } elseif(isset($_POST['update'])){
    UPDATE asset SET cliente_id=?, codice=?, descrizione=?, matricola=?, data_installazione=?, data_revisione=?, marca=?, modello=?, appuntamento=?, note=?, Link=?, garanzia=?, attivo=? WHERE id=?
    header("Location: form_asset.php?status=updated");

  } elseif(isset($_POST['delete'])){
    DELETE FROM asset WHERE id=?
    header("Location: form_asset.php?status=deleted");
  }
}
</pre>
<div class="callout"><b>Checkbox handling:</b> appuntamento e attivo sono checkbox, quindi se non spuntati non arrivano in POST -> isset =0. Corretto.</div>
<div class="callout warn"><b>Note case:</b> Supporta sia <code>note</code> che <code>Note</code> per retrocompatibilità con vecchi form che avevano Name maiuscola.</div>
</section>

<section id="params">
<h2>8. Parametri GET m/y/cal/sort</h2>
<pre>
$mese = $_GET['m'] ?? date('m');
$anno = $_GET['y'] ?? date('Y');
$show_cal = isset($_GET['cal']) ? 'block' : 'none';

$prev_m = $mese=='01' ? '12' : str_pad((int)$mese-1,2,'0',STR_PAD_LEFT);
$prev_y = $mese=='01' ? (int)$anno-1 : $anno;
$next_m = $mese=='12' ? '01' : str_pad((int)$mese+1,2,'0',STR_PAD_LEFT);
$next_y = $mese=='12' ? (int)$anno+1 : $anno;

$sort_col = $_GET['sort_col'] ?? 'data_revisione';
$sort_dir = $_GET['sort_dir'] ?? 'DESC';
$new_dir = ($sort_dir=='DESC') ? 'ASC' : 'DESC';

Status: ?status=success|updated|deleted -> mostra banner verde/rosso (non nel codice tagliato ma presumibilmente)
Edit: ?edit=ID -> carica asset_in_modifica per form
Calendario: ?cal=1 -> mostra div calendario (display block)
</pre>
</section>

<section id="queries">
<h2>9. Query principali</h2>
<pre>
$clienti = $db->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale ASC")->fetchAll();

$asset_in_modifica = isset($_GET['edit']) ? $db->query("SELECT * FROM asset WHERE id = ".(int)$_GET['edit'])->fetch() : null;

$assets = $db->query("SELECT a.*, c.ragione_sociale FROM asset a LEFT JOIN clienti c ON a.cliente_id=c.id ORDER BY a.$sort_col $sort_dir")->fetchAll();
// ATTENZIONE: $sort_col interpolato, necessita whitelist

try{
  $articoli = $db->query("SELECT codice, descrizione FROM articoli ORDER BY codice ASC")->fetchAll();
}catch(Exception $e){ $articoli=[]; } // se tabella articoli non esiste

$eventi = [];
foreach($assets as $a){
  if(!empty($a['data_revisione'])){
    $eventi[] = [
      'title'=> $a['ragione_sociale'].' | '.$a['codice'].' | '.$a['descrizione'],
      'start'=> $a['data_revisione'],
      'extendedProps'=>[
        'cliente'=>..., 'codice'=>..., 'descrizione'=>..., 'matricola'=>..., 'marca'=>..., 'modello'=>..., 'data_installazione'=>..., 'data_revisione'=>..., 'garanzia'=>..., 'note'=>..., 'link'=>..., 'appuntamento'=>..., 'stato_colore'=>'#ffc107', 'stato_testo'=>'Asset', 'id'=>..., 'cliente_id'=>...
      ]
    ];
  }
}
</pre>
</section>

<section id="calendar">
<h2>10. Calendario FullCalendar</h2>
<pre>
&lt;script src='https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js'&gt;&lt;/script&gt;

FullCalendar inizializzato con:
- initialView: dayGridMonth
- events: $eventi json_encode (title, start, extendedProps)
- eventClick: mostra modal con dettagli asset, bottone per creare appuntamento via ?app_id
- Header: prev/next month con $prev_m/$prev_y e $next_m/$next_y

Colori: $colore = '#ffc107' (giallo) per asset, $stato_testo='Asset'

CSS calendario:
#calendar { max-width:100%; }
.fc-event { background #ffc107, border none, cursor pointer }

Gestione mese/anno via GET m/y, toggle visibilità via ?cal
</pre>
</section>

<section id="frontend">
<h2>11. Frontend CSS/HTML</h2>
<pre>
body { font-family 'Segoe UI', background #f4f7f6, padding 10px }
.container { max-width 1100px, margin auto, background #fff, padding 15px, border-radius 8px, box-shadow }
h2 { font-size 1.2em, color #007bff, border-bottom 2px solid #eee }
.grid { display grid 4 colonne, gap 10px } // form asset
input, select { padding 8px, border 1px solid #ddd, border-radius 4px }
btn: .btn-save verde, .btn-edit blu, .btn-del rosso, .btn-clear grigio

Responsive:
@media (max-width:600px) { .grid { grid-template-columns 1fr 1fr } } // mobile 2 colonne
</pre>
<h4>Form struttura</h4>
<p>Form superiore: cliente_id select, codice con datalist articoli + bottone "Scegli da lista", descrizione auto-compilata, matricola, marca, modello, data_installazione, data_revisione, garanzia, appuntamento checkbox, attivo checkbox, note textarea, Link input. Bottoni Salva / Aggiorna / Annulla.</p>
</section>

<section id="modal">
<h2>12. Modali Form & Articoli</h2>
<pre>
#assetFormWrapper.form-modal-show // modale form nuovo asset
  position fixed inset 0, z-index 10005, background rgba(15,23,42,0.6), backdrop-filter blur

#articoliModal.show
  position fixed, z-index 10010, width 90% max 600px, max-height 70vh, overflow auto
  Header con input #searchArticoli filtro live
  Lista .articoli-item: flex, data-codice, data-descrizione, hover #f0f9ff, cursor pointer
  Click su item -> selezionaArticolo(codice, descrizione) -> imposta #codice e #descrizione e chiude modale

Funzioni:
openFormModal() / closeFormModal()
openArticoliModal() / closeArticoliModal()
selezionaArticolo(codice, descrizione)
</pre>
</section>

<section id="js">
<h2>13. JavaScript - mappa articoli</h2>
<pre>
// Mappa articoli per lookup rapido JS
const articoliMap = &lt;?= json_encode($articoli) ?&gt;;
const mapByCodice = {};
articoliMap.forEach(a => { mapByCodice[a.codice] = a.descrizione; });

// Click su item lista articoli
document.addEventListener('click', function(e){
  const item = e.target.closest('.articoli-item');
  if(item){ selezionaArticolo(item.dataset.codice, item.dataset.descrizione); }
});

// Filtro live modal articoli
document.getElementById('searchArticoli')?.addEventListener('input', function(){
  const q = this.value.toLowerCase();
  document.querySelectorAll('.articoli-item').forEach(el=>{
    const txt = (el.dataset.codice + ' ' + el.dataset.descrizione).toLowerCase();
    el.style.display = txt.includes(q) ? 'flex' : 'none';
  });
  if(q.length >=2){
    fetch('form_asset.php?ajax=articoli&q='+encodeURIComponent(q))
      .then(r=>r.json())
      .then(data=>{ /* opzionale aggiorna lista */ });
  }
});

// Auto-compila descrizione quando si sceglie codice esistente
document.getElementById('codice')?.addEventListener('change', function(){
  const val = this.value.trim();
  if(mapByCodice[val]) document.getElementById('descrizione').value = mapByCodice[val];
});
document.getElementById('codice')?.addEventListener('input', function(){
  const val = this.value.trim();
  if(mapByCodice[val]) document.getElementById('descrizione').value = mapByCodice[val];
});
</pre>
<div class="callout ok"><b>Vantaggio:</b> Lookup O(1) via mapByCodice, nessuna chiamata AJAX per codici già caricati (100 articoli). AJAX usato solo per ricerca live >2 char, ma non sovrascrive ancora DOM - migliorabile.</div>
</section>

<section id="table">
<h2>14. Tabella & filtri colonna</h2>
<pre>
&lt;table id="assetTable" border 1 cellpadding 4 cellspacing 0 style="width:100%; border-collapse:collapse; font-size:0.8em;"&gt;
  &lt;tr style="background:#007bff; color:white;"&gt;
    &lt;th&gt;&lt;a href="?sort_col=ragione_sociale&sort_dir=&lt;?=$new_dir?&gt;" style="color:white;"&gt;Cliente&lt;/a&gt;&lt;/th&gt;
    &lt;th&gt;Codice&lt;/th&gt; ... &lt;th&gt;Azioni&lt;/th&gt;
  &lt;/tr&gt;

Filtri colonna:
for($i=0;$i&lt;8;$i++) &lt;input class="filter-input" onkeyup="filterTable(i)" placeholder="Filtra..." style="width:120px;"&gt;
&lt;button class="btn-clear" onclick="clearFilters()"&gt;Pulisci&lt;/button&gt;

function filterTable(col){
  var tr=document.getElementById("assetTable").getElementsByTagName("tr");
  var filter=document.getElementsByClassName("filter-input")[col].value.toUpperCase();
  for(var i=1;i&lt;tr.length;i++){
    var td=tr[i].getElementsByTagName("td")[col];
    if(td) tr[i].style.display=td.innerText.toUpperCase().indexOf(filter)>-1?"":"none";
  }
}
function clearFilters(){
  var inputs=document.getElementsByClassName("filter-input");
  var tr=document.getElementById("assetTable").getElementsByTagName("tr");
  for(var i=0;i&lt;inputs.length;i++) inputs[i].value="";
  for(var i=1;i&lt;tr.length;i++) tr[i].style.display="";
}
</pre>
<p>Sorting server-side via GET sort_col/sort_dir, filtri client-side via JS su 8 colonne (Cliente, Codice, Descrizione, Matricola, Marca, Modello, App, Attivo). Colori App/Attivo: verde SI, rosso NO, font-weight bold.</p>
</section>

<section id="security">
<h2>15. Sicurezza & limiti</h2>
<table class="table">
<tr><th>Area</th><th>Stato attuale</th><th>Raccomandazione</th></tr>
<tr><td>SQL injection sort</td><td><span class="badge b-red">Vulnerabile</span> ORDER BY interpolato</td><td>Whitelist colonne: <code>$allowed=['ragione_sociale','codice','descrizione','data_revisione','data_installazione','marca']; if(!in_array($sort_col,$allowed)) $sort_col='data_revisione';</code> e <code>$sort_dir=strtoupper($sort_dir)==='ASC'?'ASC':'DESC'</code></td></tr>
<tr><td>Edit ID</td><td><span class="badge b-green">OK</span> cast (int)</td><td>Meglio prepared statement comunque</td></tr>
<tr><td>CSRF</td><td><span class="badge b-red">Mancante</span> No token</td><td>Aggiungere $_SESSION['csrf_token'] come in dashboard.php, verifica su POST</td></tr>
<tr><td>XSS</td><td><span class="badge b-green">OK</span> htmlspecialchars su output</td><td>OK su tabella, ma in JSON AJAX no encoding necessario</td></tr>
<tr><td>Upload</td><td>N/A</td><td>Non presente</td></tr>
<tr><td>Validazione date</td><td><span class="badge b-orange">Debole</span> Nessun check formato</td><td>Validare YYYY-MM-DD con DateTime::createFromFormat</td></tr>
<tr><td>Transazioni</td><td>Mancanti</td><td>Usare $db->beginTransaction per multi-insert</td></tr>
</table>
</section>

<section id="deploy">
<h2>16. Deploy, debug, TODO</h2>
<h4>Deploy</h4>
<pre>
1. Copiare form_asset.php in root con assistenza.db
2. Verificare che tabella articoli esista, altrimenti $articoli=[] e modale mostra "Nessun articolo"
3. FullCalendar CDN richiede internet: https://cdn.jsdelivr.net/npm/fullcalendar@6.1.8/index.global.min.js
4. Se offline, scaricare fullcalendar e includere locale
5. Permessi scrittura su assistenza.db (775)
</pre>
<h4>Debug</h4>
<ul>
<li>Se calendario non appare: controllare console, verificare che $eventi JSON non vuoto, che FullCalendar caricato, che div #calendar esista, che ?cal presente per show block</li>
<li>Se articoli non si auto-compilano: controllare che mapByCodice popolata, che #codice e #descrizione esistano, che articoliMap JSON valido (JSON_HEX)</li>
<li>Se filtro live non funziona: controllare #searchArticoli esiste, .articoli-item dataset codice/descrizione</li>
<li>Se appuntamento non crea: controllare che $_GET['app_id'] esista, che redirect dashboard.php?data_nuovo funzioni, che dashboard.php prefill gestisca data_nuovo</li>
</ul>
<h4>TODO / Migliorie suggerite</h4>
<ul>
<li>Whitelist sort_col/sort_dir + prepared statement per edit</li>
<li>Aggiungere CSRF token come dashboard.php</li>
<li>Unificare modali con z-index 10005/10010/10011 come dashboard v3</li>
<li>Modale form asset in overlay celeste #f0f9ff come nuovo intervento dashboard</li>
<li>Paginazione server-side LIMIT/OFFSET per asset >500 righe</li>
<li>Export Excel asset filtrati</li>
<li>Ricerca AJAX che aggiorna DOM lista articoli, non solo log</li>
<li>Validazione date e campi obbligatori lato JS + PHP</li>
<li>Gestione foto asset con upload come dashboard</li>
<li>Log appuntamenti generati in tabella separata per audit</li>
<li>Stampa asset professionale come in clienti.php (modale stampa senza scrollbar, intestata cliente + data)</li>
</ul>
<div class="callout">
<strong>Nota finale per tecnici:</strong> Questo modulo è il cuore della manutenzione programmata. Ogni asset con data_revisione genera evento calendario. Il flag appuntamento evita duplicati. Il flusso app_id -> dashboard.php è il ponte tra asset e interventi. Mantenerlo allineato a dashboard.php v3 (modale nuovo intervento + z-index).
</div>
</section>

</main>
</div>
<script>
document.querySelectorAll('nav a').forEach(a=>{
  a.addEventListener('click',e=>{
    document.querySelectorAll('nav a').forEach(x=>x.classList.remove('active'));
    e.target.classList.add('active');
  });
});
let obs=new IntersectionObserver(es=>{
  es.forEach(en=>{
    if(en.isIntersecting){
      document.querySelectorAll('nav a').forEach(a=>a.classList.remove('active'));
      let l=document.querySelector(`nav a[href="#${en.target.id}"]`);
      if(l) l.classList.add('active');
    }
  });
},{rootMargin:'-110px 0px -70% 0px'});
document.querySelectorAll('section').forEach(s=>obs.observe(s));
</script>
</body>
</html>

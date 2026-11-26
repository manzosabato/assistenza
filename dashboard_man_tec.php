<?php // dashboard_man_tec.php - Manuale tecnico dettagliato dashboard.php v3.0 ?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manuale Tecnico - dashboard.php v3.0</title>
<style>
:root{--blu:#0f172a;--blu2:#1e3a8a;--accent:#3b82f6;--bg:#f8fafc;--card:#fff;--border:#e2e8f0;--code:#1e293b}
*{box-sizing:border-box}
body{margin:0;font-family:'JetBrains Mono',Consolas,monospace,'Segoe UI',sans-serif;background:var(--bg);color:#1e293b;line-height:1.7;font-size:14px}
header{background:linear-gradient(135deg,var(--blu),var(--blu2));color:white;padding:30px 24px;position:sticky;top:0;z-index:100}
header h1{margin:0;font-size:24px}
header code{background:rgba(255,255,255,0.15);padding:3px 8px;border-radius:6px}
.container{max-width:1250px;margin:0 auto;padding:20px;display:grid;grid-template-columns:280px 1fr;gap:20px}
nav{position:sticky;top:100px;align-self:start;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:16px;max-height:calc(100vh - 120px);overflow:auto}
nav h3{font-size:11px;text-transform:uppercase;letter-spacing:1px;color:#64748b;margin:0 0 10px}
nav a{display:block;padding:6px 10px;border-radius:6px;text-decoration:none;color:#334155;font-size:13px}
nav a:hover{background:#eef2ff;color:var(--blu2)}
main{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:30px}
section{margin-bottom:50px;scroll-margin-top:110px}
section h2{color:var(--blu);border-bottom:2px solid #e2e8f0;padding-bottom:8px;font-size:18px;margin-top:0}
section h3{font-size:15px;color:var(--blu2);margin:22px 0 8px;border-left:3px solid var(--accent);padding-left:10px}
section h4{font-size:13px;color:#475569;margin:16px 0 6px;text-transform:uppercase;letter-spacing:0.5px}
code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:12.5px;color:#0f172a}
pre{background:var(--code);color:#e2e8f0;padding:16px;border-radius:8px;overflow:auto;font-size:12.5px;line-height:1.5;margin:12px 0}
.table{width:100%;border-collapse:collapse;margin:12px 0;font-size:13px}
.table th,.table td{border:1px solid var(--border);padding:8px 10px;text-align:left}
.table th{background:#f8fafc;font-weight:700}
.badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:10px;font-weight:bold;color:white}
.b-red{background:#ef4444}.b-green{background:#22c55e}.b-blue{background:#3b82f6}.b-orange{background:#f97316}.b-gray{background:#64748b}
.callout{border-left:4px solid var(--accent);background:#eff6ff;padding:12px 14px;border-radius:0 8px 8px 0;margin:14px 0;font-size:13px}
.callout.warn{border-color:#f59e0b;background:#fffbeb}
.callout.danger{border-color:#ef4444;background:#fef2f2}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
@media(max-width:1000px){.container{grid-template-columns:1fr}nav{position:static}}
</style>
</head>
<body>
<header>
<h1>📘 Manuale Tecnico - <code>dashboard.php</code> v3.0 Modale</h1>
<p>Documentazione particolareggiata per sviluppatore / manutentore - include architettura, sicurezza, DB, JS, CSS, modali a livelli, fix z-index, pulsante Annulla</p>
<p style="margin-top:10px"><code>File generato: <?= date('d/m/Y H:i:s') ?></code> | <code>PHP >=7.4 / 8.x, SQLite3, PDO</code> | <code>dashboard_man_tec.php</code></p>
</header>
<div class="container">
<nav>
<h3>Indice tecnico</h3>
<a href="#overview">1. Overview & Changelog</a>
<a href="#arch">2. Architettura file</a>
<a href="#bootstrap">3. Bootstrap & Session</a>
<a href="#security">4. Sicurezza</a>
<a href="#db">5. Database Schema</a>
<a href="#backup">6. Backup sicuro</a>
<a href="#post">7. Gestione POST</a>
<a href="#upload">8. Upload & Scanner</a>
<a href="#frontend">9. Frontend HTML/CSS</a>
<a href="#modal-nouvo">10. Modale Nuovo Intervento (v3)</a>
<a href="#asset-scad">11. Modali Asset/Scadenze sopra</a>
<a href="#js">12. JavaScript - Funzioni</a>
<a href="#filtri">13. Storico, filtri, fullscreen</a>
<a href="#modifica">14. Modifica intervento & calcolo ore</a>
<a href="#zindex">15. Z-index layering</a>
<a href="#api">16. Endpoint esterni</a>
<a href="#deploy">17. Deploy & Manutenzione</a>
<a href="#todo">18. TODO / Migliorie</a>
</nav>
<main>

<section id="overview">
<h2>1. Overview & Changelog v3.0</h2>
<p><b>dashboard.php</b> è pagina unica che gestisce inserimento, visualizzazione, modifica, filtro, stampa, email di interventi assistenza. SQLite come DB, niente login, CSRF token, datalist cliente, modali.</p>
<h4>Changelog v3.0 (modale)</h4>
<table class="table">
<tr><th>Data</th><th>Modifica</th><th>Dettaglio tecnico</th></tr>
<tr><td>v3.0 - Modale</td><td>Sezione immissione racchiusa in modale</td><td>Wrapper <code>#modalNuovoIntervento.modal-nuovo-overlay</code> + <code>.modal-nuovo-content</code> + <code>.container-superiore.modal-nuovo-inner</code>. Pulsante header <code>#btnApriNuovoIntervento</code> chiama <code>apriNuovoIntervento()</code>. Prima il form era <code>div.container-superiore</code> con <code>display:none fixed</code> su mobile e <code>display:block !important static</code> su desktop. Ora sempre nascosto, overlay flex.</td></tr>
<tr><td>v3.0 - Annulla</td><td>Pulsante Annulla 100x88px</td><td>Accanto a Salva, <code>type=button onclick=chiudiNuovoIntervento()</code>, classe <code>btn-annulla-modale</code> grigio #6c757d, flex column icona ✕ + testo. Stesso layout box finale: Allegato 200px, Scanner 120px, Note flex 1, Azione 100px, Chiudi 100px.</td></tr>
<tr><td>v3.0 - Z-index fix</td><td>Asset e Scadenze sopra nuovo</td><td>Prima: tutte modali z-index 1000-1001, asset dietro nuovo. Ora: nuovo 10005, asset 10010, scadenze 10011, manuale 10012, modifica 10013. Funzioni <code>apriModalAsset</code> e <code>apriModalScadenze</code> settano <code>style.zIndex</code> esplicito e <code>display:flex</code> + loader.</td></tr>
<tr><td>v3.0 - Scadenze fix</td><td>Scadenze non apriva</td><td>Bug: cercava <code>data-codice</code> solo in <code>#lista_clienti_search</code>, se non trovato alert. Fix: fallback cerca in tutti <code>datalist option</code>, log console, loader, gestione HTTP error, alert più chiaro.</td></tr>
</table>
</section>

<section id="arch">
<h2>2. Architettura file</h2>
<pre>/
├── db.php                       # PDO sqlite, PRAGMA foreign_keys ON, creazione tabelle se non esistono, WAL mode, seed tecnici/servizi/tipi
├── dashboard.php                # Questo file: POST handler + HTML + CSS + JS
├── dashboard_man_tec.php        # Questo manuale tecnico
├── manuale.php                  # Manuale utente finale (no tecnicismi)
├── get_asset_json.php           # ?cliente_id= -> HTML lista checkbox asset
├── get_scadenze_cliente.php     # ?codice= -> HTML tabella scadenze
├── stampa_intervento.php        # ?id= -> rapporto stampabile
├── invia_email.php              # ?id= -> mailto con body
├── calendario.php               # ?m=&y= -> calendario con link a dashboard.php?data_nuovo=&cliente_id=&note=
├── assistenza.db                # SQLite principale
├── Backup/*.db                  # Backup consultabili via ?db=
└── uploads/                     # Allegati doc_TIMESTAMP_RANDOM.ext + .htaccess php_flag engine off
</pre>
<h4>Dipendenze esterne</h4>
<ul>
<li>Asprise Scanner.js (opzionale, per <code>scanner.scan()</code>)</li>
<li>Nessun framework JS, vanilla</li>
<li>PHP ext: pdo_sqlite, fileinfo, random_bytes</li>
</ul>
</section>

<section id="bootstrap">
<h2>3. Bootstrap & Session</h2>
<pre>ob_start();
session_start();
require 'db.php'; // $pdo globale

if(empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));

$prefill_data = $_GET['data_nuovo'] ?? date('Y-m-d\TH:i');
$prefill_cliente = $_GET['cliente_id'] ?? '';
$prefill_note = $_GET['note'] ?? '';
</pre>
<p>Prefill usato da calendario.php per passare data/ora, cliente_id e note via query string. In v3.0 se presente <code>data_nuovo</code> o <code>cliente_id</code>, JS <code>DOMContentLoaded</code> chiama <code>apriNuovoIntervento()</code> automaticamente.</p>
</section>

<section id="security">
<h2>4. Sicurezza</h2>
<table class="table">
<tr><th>Misura</th><th>Implementazione</th><th>Codice</th></tr>
<tr><td>CSRF</td><td>Token in sessione, hidden in ogni form, verifica hash_equals</td><td><code>verifica_csrf($token)</code> + <code>$_POST['csrf_token']</code></td></tr>
<tr><td>XSS</td><td>esc() htmlspecialchars ENT_QUOTES, esc_attr() per data-*</td><td><code>function esc($s){return htmlspecialchars($s??'',ENT_QUOTES,'UTF-8');}</code></td></tr>
<tr><td>Upload</td><td>Whitelist ext + MIME finfo, nome random bin2hex, .htaccess php_flag off</td><td><code>$allowedExt/$allowedMime, move_uploaded_file, file_put_contents .htaccess</code></td></tr>
<tr><td>Backup path traversal</td><td>realpath check, estensione .db, inside __DIR__ o __DIR__/Backup</td><td><code>get_pdo_backup_sicuro()</code></td></tr>
<tr><td>SQL Injection</td><td>PDO prepared statements ovunque</td><td><code>$pdo->prepare()->execute([$params])</code></td></tr>
<tr><td>Base64 scan</td><td>Verifica prefix data:image, base64_decode strict, <10MB</td><td><code>explode(',', $base64), base64_decode($parts[1], true)</code></td></tr>
<tr><td>Cliente obbligatorio</td><td>Se cliente_id <=0 redirect ?err=cliente</td><td><code>header Location dashboard.php?err=cliente</code></td></tr>
</table>
</section>

<section id="db">
<h2>5. Database Schema (da db.php)</h2>
<pre>
-- tabelle principali (verificare db.php per CREATE esatti)
clienti(id PK, ragione_sociale, codice UNIQUE, email, ...)
tecnici(id PK, nome)
servizi(id PK, nome_servizio)
tipi_intervento / tipi(id PK, tipo)
interventi(
  id PK AUTOINCREMENT,
  cliente_id FK -> clienti.id,
  accettatore TEXT nullable (nome tecnico),
  tecnico_id FK,
  servizio_id FK,
  tipo_id FK,
  risolto INT 0=Aperto 1=Risolto 2=Sospeso 3=Annullato 4=Rimandato 5=Fatturato,
  note TEXT,
  da_fatturare INT 0/1,
  ore_da_fatturare REAL,
  data_intervento DATETIME,
  data_chiusura DATETIME NULL,
  costo REAL,
  allegato_path TEXT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL (se esiste)
)
asset(id, cliente_id FK, matricola, modello, ...)
scadenze(codice_cliente FK -> clienti.codice, descrizione, data_scadenza, ...)
</pre>
<h4>Indici</h4>
<p>Indice su interventi(data_intervento DESC), cliente_id, tecnico_id, risolto. PRAGMA foreign_keys=ON, journal_mode=WAL per concorrenza.</p>
</section>

<section id="backup">
<h2>6. Gestione Backup Sicura</h2>
<pre>function get_pdo_backup_sicuro($pdo_base, $param_db){
  if(empty($param_db)) return $pdo_base;
  $baseDir=realpath(__DIR__);
  $backupDir=realpath(__DIR__.'/Backup');
  $requested=__DIR__.'/'.$param_db;
  $real=realpath($requested);
  if(!$real) return $pdo_base;
  if(!str_ends_with($real,'.db')) return $pdo_base;
  $insideBase=str_starts_with($real,$baseDir);
  $insideBackup=$backupDir && str_starts_with($real,$backupDir);
  if(!($insideBase||$insideBackup)) return $pdo_base;
  try{
    $pdo2=new PDO("sqlite:".$real); // ...
    $_SESSION['db_in_uso']=$real;
    return $pdo2;
  }catch(Exception $e){return $pdo_base;}
}
$db_param=$_GET['db'] ?? null;
if($db_param) $pdo=get_pdo_backup_sicuro($pdo,$db_param);
elseif(!empty($_SESSION['db_in_uso']) && file_exists(...)) $pdo=get_pdo_backup_sicuro($pdo, str_replace(__DIR__.'/', '', $_SESSION['db_in_uso']));
</pre>
<p>Uso: <code>dashboard.php?db=Backup/assistenza_2024.db</code> salva in sessione e tutte le pagine successive usano quel DB fino a ritorno al principale.</p>
</section>

<section id="post">
<h2>7. Gestione POST</h2>
<pre>$_POST['azione'] = 'inserimento' | 'modifica' | 'elimina'

da_fatturare = isset($_POST['da_fatturare'])?1:0
ore_da_fatturare = floatval(...)
costo = floatval(...)
data_intervento = $_POST['data_intervento'] ?? now
accettatore = trim(...) ?: null
stato = intval($_POST['stato']) 0-5
data_chiusura = se stato==1 (Risolto) ? $_POST['data_chiusura'] ?? now() : null
cliente_id = intval(...) <=0 => redirect ?err=cliente

if azione==modifica:
  check PRAGMA table_info(interventi) per hasUpdatedAt
  UPDATE ... updated_at=CURRENT_TIMESTAMP se colonna esiste
  allegato_path opzionale
elseif elimina:
  DELETE FROM interventi WHERE id=?
else: // inserimento
  INSERT INTO interventi (cliente_id, accettatore, tecnico_id, servizio_id, tipo_id, risolto, note, da_fatturare, ore..., data_intervento, costo, data_chiusura, allegato_path)
</pre>
</section>

<section id="upload">
<h2>8. Upload & Scanner</h2>
<pre>$allowedExt = ['jpg','jpeg','png','gif','pdf','webp'];
$allowedMime = ['image/jpeg','image/png','image/gif','application/pdf','image/webp'];
$fileTarget = $_FILES['allegato'] ?? $_FILES['scansione']

finfo_open(FILEINFO_MIME_TYPE) per MIME reale
move_uploaded_file in uploads/doc_TIME_RANDOM.ext

elseif base64:
  explode(',', $base64_string) => [data:image/jpeg;base64, ...]
  base64_decode strict, <10MB
  file_put_contents uploads/doc_scanpc_TIME_RANDOM.jpg

.htaccess creato se non esiste:
php_flag engine off
&lt;FilesMatch "\.php.*$"&gt; Deny from all &lt;/FilesMatch&gt;
</pre>
<h4>Scanner.js</h4>
<pre>var scanner; // globale da libreria Asprise
function avviaScansionePC(inputId, statusId){
  currentScanInputId=inputId; currentScanStatusId=statusId;
  scanner.scan(displayScannedImage, {"output_settings":[{"type":"return-base64","format":"jpg"}]});
}
function displayScannedImage(successful, mesg, response){
  images=scanner.getScannedImages(response,true,false);
  document.getElementById(currentScanInputId).value=images[0].src;
  document.getElementById(currentScanStatusId).style.display='inline';
}
</pre>
</section>

<section id="frontend">
<h2>9. Frontend HTML/CSS</h2>
<h4>Layout base</h4>
<pre>body { display:flex; flex-direction:column; gap; background:#f4f6f9; }
@media (min-width:768px) { body { height:100vh; overflow:hidden; } .container-superiore { display:block !important static } }
@media (max-width:480px) { form-grid 1fr 1fr, card bianche, mobile-sec-title visibile }

.form-grid { grid-template-columns:1fr; gap:12px; } // desktop 4fr
.form-group { display:flex; flex-direction:column; }
</pre>
<h4>Storico</h4>
<pre>.sezione-storico { flex-grow:1; background rgba(255,255,255,0.95); padding:12px; border-radius:8px; }
.tabella-scroll-container { overflow auto, flex-grow, min-height 500px, height calc(100vh - 210px), border }
table { min-width 950px; border-collapse }
th { background linear-gradient(to right,#007bff,#4da3ff); sticky top 0; z-index10 }
tr:nth-child(even){background #f8f9fa}
.riga-cliccabile:hover {background #d1ecf1 !important}
</pre>
</section>

<section id="modal-nouvo">
<h2>10. Modale Nuovo Intervento (v3.0) - Dettaglio</h2>
<h4>HTML struttura</h4>
<pre>&lt;!-- HEADER ESTERNO CON PULSANTE --&gt;
&lt;div style="display:flex; justify-content:space-between; ..."&gt;
  &lt;h2&gt;Gestione Interventi&lt;/h2&gt;
  &lt;button id="btnApriNuovoIntervento" onclick="apriNuovoIntervento(); return false;"&gt;➕ Nuovo Intervento&lt;/button&gt;
  &lt;button onclick="apriManuale()"&gt;Manuale&lt;/button&gt;
&lt;/div&gt;

&lt;!-- MODALE WRAPPER --&gt;
&lt;div id="modalNuovoIntervento" class="modal-nuovo-overlay" 
     onclick="if(event.target==this) chiudiNuovoIntervento()" style="display:none;"&gt;
  &lt;div class="modal-nuovo-content"&gt;
    &lt;div class="container-superiore modal-nuovo-inner"&gt;
      &lt;div&gt;&lt;h2&gt;Registra Intervento&lt;/h2&gt;&lt;span class="close-nuovo" onclick="chiudiNuovoIntervento()"&gt;×&lt;/span&gt;&lt;/div&gt;
      &lt;form id="form_nuovo" method="POST" enctype="multipart/form-data"&gt;
        &lt;input hidden csrf_token, azione=inserimento, scansione_base64_nuovo&gt;
        &lt;div class="form-grid"&gt; ... tutti i campi identici ... 
          &lt;div&gt;Allegato&lt;/div&gt;
          &lt;div&gt;Scanner&lt;/div&gt;
          &lt;div&gt;Note 4 righe 88px&lt;/div&gt;
          &lt;div&gt;Salva 100x88px verde&lt;/div&gt;
          &lt;div&gt;Annulla 100x88px grigio - NUOVO v3&lt;/div&gt;
        &lt;/div&gt;
      &lt;/form&gt;
    &lt;/div&gt;
  &lt;/div&gt;
&lt;/div&gt;
</pre>
<h4>CSS v3</h4>
<pre>#modalNuovoIntervento{
  display:none !important;
  position:fixed !important; inset:0 !important;
  z-index:10005 !important;
  background:rgba(15,23,42,0.65) !important;
  backdrop-filter:blur(5px);
  overflow-y:auto !important; padding:20px !important;
}
#modalNuovoIntervento.show{
  display:flex !important; align-items:flex-start !important; justify-content:center !important;
}
#modalNuovoIntervento .modal-nuovo-content{
  background:#eaf6ff; width:98%; max-width:1200px;
  border-radius:16px; border:2px solid #7dd3fc;
  box-shadow:0 20px 60px rgba(0,0,0,0.35);
  animation: slideDownNuovo 0.25s ease;
}
#modalNuovoIntervento .container-superiore{
  display:block !important; position:static !important; width:100% !important;
  background:#f8fcff !important; padding:20px !important; margin:0 !important;
}
.btn-annulla-modale{
  background:#6c757d !important; color:white !important;
  width:100px !important; height:88px !important;
  display:flex !important; flex-direction:column !important;
}
</pre>
<h4>JS</h4>
<pre>function apriNuovoIntervento(){
  const modal=document.getElementById('modalNuovoIntervento');
  if(!modal){alert('Modale non trovata'); return;}
  modal.style.display='flex';
  modal.classList.add('show');
  document.body.style.overflow='hidden';
}
function chiudiNuovoIntervento(){
  const modal=document.getElementById('modalNuovoIntervento');
  if(!modal) return;
  modal.style.display='none';
  modal.classList.remove('show');
  document.body.style.overflow='';
}
// Auto-open da calendario
document.addEventListener('DOMContentLoaded', ()=>{
  const urlParams=new URLSearchParams(location.search);
  if(urlParams.has('data_nuovo')||urlParams.has('cliente_id')) apriNuovoIntervento();
});
</pre>
</section>

<section id="asset-scad">
<h2>11. Modali Asset/Scadenze SOPRA Nuovo Intervento</h2>
<h4>Problema pre-fix</h4>
<p>Tutte modali avevano z-index 1000-1001, nuovo intervento 1001 fixed, quindi asset (1000) rimaneva dietro. Scadenze cercava codice solo in #lista_clienti_search e falliva.</p>
<h4>Fix v3</h4>
<pre>/* Z-index layering */
#modalNuovoIntervento{ z-index:10005 !important; }
#modalAsset{ z-index:10010 !important; } /* sopra nuovo */
#modalScadenze{ z-index:10011 !important; } /* sopra asset */
#modalManuale{ z-index:10012 !important; }
#finestraModifica{ z-index:10013 !important; }

function apriModalAsset(idClienteField, targetNoteField){
  let idCliente=document.getElementById(idClienteField).value;
  if(!idCliente) {alert("Seleziona prima un cliente."); return;}
  document.getElementById('target_note_field').value=targetNoteField;
  document.getElementById('listaAsset').innerHTML='<div>Caricamento asset...</div>';
  const modal=document.getElementById('modalAsset');
  modal.style.display='flex'; modal.style.zIndex='10010';
  fetch('get_asset_json.php?cliente_id='+idCliente)
    .then(r=>r.text()).then(html=>{listaAsset.innerHTML=html;});
}

function apriModalScadenze(idClienteField){
  let idCliente=...;
  let trovatoCodice='';
  document.querySelectorAll('#lista_clienti_search option').forEach(opt=>{
    if(opt.dataset.id==idCliente) trovatoCodice=opt.dataset.codice;
  });
  // Fallback cerca in tutti i datalist
  if(!trovatoCodice){
    document.querySelectorAll('datalist option').forEach(opt=>{
      if(opt.dataset.id==idCliente && opt.dataset.codice) trovatoCodice=opt.dataset.codice;
    });
  }
  if(!trovatoCodice){alert("Codice cliente non trovato per ID "+idCliente); return;}
  document.getElementById('listaScadenze').innerHTML='Caricamento scadenze...';
  const modal=document.getElementById('modalScadenze');
  modal.style.display='flex'; modal.style.zIndex='10011';
  fetch('get_scadenze_cliente.php?codice='+encodeURIComponent(trovatoCodice))
    .then(r=>{if(!r.ok) throw new Error('HTTP '+r.status); return r.text();})
    .then(html=>{listaScadenze.innerHTML=html;})
    .catch(err=>{listaScadenze.innerHTML='Errore: '+err.message;});
}
</pre>
<p>Flusso asset: checkbox .chk-asset-selezionato, funzione inserisciAssetNelleNote() legge value/data-value/text, aggiunge a textarea target se non già presente con \n separator, poi chiude solo modalAsset.</p>
</section>

<section id="js">
<h2>12. JavaScript - Funzioni complete</h2>
<table class="table">
<tr><th>Funzione</th><th>Scope</th><th>Descrizione tecnica</th></tr>
<tr><td><code>verifica_csrf</code></td><td>PHP</td><td>hash_equals su $_SESSION['csrf_token']</td></tr>
<tr><td><code>get_pdo_backup_sicuro</code></td><td>PHP</td><td>realpath, estensione .db, inside base/backup, try PDO, set session db_in_uso</td></tr>
<tr><td><code>toggleFiltri</code></td><td>JS</td><td>classList.toggle('mostra') su #filtri_box</td></tr>
<tr><td><code>toggleFullscreenStorico</code></td><td>JS</td><td>Aggiunge/rimuove .fullscreen-attivo su .sezione-storico, cambia testo bottone, height calc(100vh-80px)</td></tr>
<tr><td><code>sincronizzaIdCliente(searchId, hiddenId)</code></td><td>JS</td><td>Legge input search value, cerca in datalist option value === input, se match imposta hidden data-id, altrimenti 0. Usata su oninput/onchange.</td></tr>
<tr><td><code>pulisciCliente</code></td><td>JS</td><td>Azzera search + hidden</td></tr>
<tr><td><code>formatOreMinuti(ore)</code></td><td>JS</td><td>ore float -> "Xh Ym" o "Ym"</td></tr>
<tr><td><code>aggiornaDisplayMinuti(inputId, displayId)</code></td><td>JS</td><td>Legge ore, format, mostra in badge #display_minuti_main</td></tr>
<tr><td><code>calcolaOreDaDate()</code></td><td>JS</td><td>Se data e data_chiusura presenti e chiusura>apertura, diff ms /3600000, ceil(diff*4)/4, minimo 0.25, imposta input ore, lampeggio verde 600ms</td></tr>
<tr><td><code>apriNuovoIntervento / chiudiNuovoIntervento</code></td><td>JS v3</td><td>Display flex/none su #modalNuovoIntervento, class show, body overflow hidden/''</td></tr>
<tr><td><code>apriModifica(tr)</code></td><td>JS</td><td>Legge dataset id, cliente, cliente-nome, accettatore, tecnico, servizio, tipo, stato, fatturare, ore, costo, data, data-chiusura, note, allegato. Popola form modifica, imposta datalist search via impostaRicercaClienteDaId, chiama calcolaOreDaDate, display flex su #finestraModifica</td></tr>
<tr><td><code>filtraTabellaStorico</code></td><td>JS</td><td>Input #filtro_rapido, toLowerCase, forEach tr, se textContent includes filtro mostra altrimenti hide</td></tr>
<tr><td><code>apriModalAsset / chiudiModalAsset</code></td><td>JS v3</td><td>Vedi sopra, z-index 10010</td></tr>
<tr><td><code>apriModalScadenze / chiudiModalScadenze</code></td><td>JS v3</td><td>Vedi sopra, z-index 10011, fallback datalist</td></tr>
<tr><td><code>avviaScansionePC</code></td><td>JS</td><td>Chiama scanner.scan</td></tr>
<tr><td><code>apriManuale / chiudiManuale / stampaManualePDF</code></td><td>JS</td><td>iframe #iframeManuale src=manuale.php se vuoto, display flex, body overflow hidden, print via contentWindow.print()</td></tr>
</table>
</section>

<section id="filtri">
<h2>13. Storico, filtri, fullscreen</h2>
<pre>
// PHP filtri GET
$filtro_stato = $_GET['filtro_stato'] ?? 'attivi'; // attivi = aperti+sospesi (0,2)
$filtro_tecnico, $filtro_fattura, $limit = 200|500|1000|tutti
$limit_label per header
$param_db = $_GET['db'] ? "&db=..." : "" per mantenere backup in link

// Query interventi con WHERE dinamico
SELECT i.*, c.ragione_sociale as cliente, t.nome as tecnico, s.nome_servizio as servizio, ti.tipo as tipo
FROM interventi i
LEFT JOIN clienti c ON i.cliente_id=c.id
LEFT JOIN tecnici t ON i.tecnico_id=t.id
...
WHERE risolto IN (...) AND da_fatturare... AND tecnico_id...
ORDER BY data_intervento DESC LIMIT $limit

// JS filtri
toggleFiltri() -> #filtri_box .mostra {display:block}
Filtri box: .filtri-riga flex column -> row su desktop
.btn-filtro.active {background #007bff color white}

// Fullscreen
.sezione-storico.fullscreen-attivo {position:fixed top0 left0 100vw 100vh z-index9999 margin0 border-radius0}
.tabella-scroll-container {height calc(100vh - 80px) !important}
btn_fullscreen textContent toggle ⛶ Espandi / ⛶ Comprimi

// Scroll con tastiera
DOMContentLoaded: #tabellaScroll mouseenter focus({preventScroll:true})
keydown: if PagDown/PagUp and finestraModifica not flex and not typing in INPUT/TEXTAREA/SELECT (tranne tabellaScroll e filtro_rapido)
  tbl.scrollBy({top: clientHeight*0.85, behavior:smooth})
ArrowDown/Up if activeElement id==tabellaScroll => scroll 80px
</pre>
</section>

<section id="modifica">
<h2>14. Modifica intervento & calcolo ore</h2>
<pre>
&lt;tr class="riga-cliccabile" onclick="apriModifica(this)"
  data-id, data-cliente, data-cliente-nome, data-accettatore, data-tecnico, data-servizio, data-tipo,
  data-stato, data-fatturare, data-ore, data-costo, data-data (Y-m-d\TH:i), data-data-chiusura, data-note, data-allegato&gt;

function apriModifica(tr){
  id=tr.dataset.id;
  cliente=tr.dataset.cliente;
  clienteNome=tr.dataset.clienteNome;
  // popola form modifica
  document.getElementById('edit_cliente').value=cliente;
  impostaRicercaClienteDaId('edit_cliente_search', cliente, clienteNome);
  // stato, ore, costo, note...
  // se data e data-chiusura presenti
  calcolaOreDaDate();
  document.getElementById('finestraModifica').style.display='flex';
}

function calcolaOreDaDate(){
  apertura=new Date(data_intervento.value);
  chiusura=new Date(data_chiusura.value);
  if(isNaN(apertura)||isNaN(chiusura)||chiusura<=apertura) return;
  diffMs=chiusura-apertura;
  diffOre=diffMs/3600000;
  arrotondato=Math.ceil(diffOre*4)/4;
  if(arrotondato<0.25) arrotondato=0.25;
  oreInput.value=arrotondato;
  aggiornaDisplayMinuti();
  oreInput.style.background='#d4edda'; setTimeout(()=>oreInput.style.background='',600);
}

// Listener change/input su data e data_chiusura in modale modifica
document.getElementById('edit_data').addEventListener('change', calcolaOreDaDate);
document.getElementById('edit_data_chiusura').addEventListener('change', calcolaOreDaDate);
</pre>
</section>

<section id="zindex">
<h2>15. Z-index layering (critico v3)</h2>
<table class="table">
<tr><th>Elemento</th><th>Z-index</th><th>Note</th></tr>
<tr><td>Header sticky</td><td>100</td><td>position:sticky top0</td></tr>
<tr><td>.container-superiore (vecchio) mobile</td><td>1001</td><td>Prima: fixed, display:none, .attivo display:block. Ora override da modal</td></tr>
<tr><td>#modalNuovoIntervento</td><td>10005 !important</td><td>Overlay scuro, backdrop-filter blur 5px, display none -> flex.show</td></tr>
<tr><td>#modalAsset</td><td>10010 !important</td><td>Sopra nuovo, loader, fetch asset</td></tr>
<tr><td>#modalScadenze</td><td>10011 !important</td><td>Sopra asset, fallback datalist</td></tr>
<tr><td>#modalManuale</td><td>10012 !important</td><td>iframe manuale.php, 90vh</td></tr>
<tr><td>#finestraModifica</td><td>10013 !important</td><td>Modifica intervento, più alta di tutte</td></tr>
<tr><td>.sezione-storico.fullscreen-attivo</td><td>9999</td><td>Fixed 100vw/vh, ma sotto modali (10005+), quindi modali sopra fullscreen</td></tr>
</table>
<p>Ordine apertura: Nuovo (10005) → Asset (10010) → Scadenze (10011) → Manuale (10012) → Modifica (10013). ESC chiude solo nuovo intervento attualmente (da migliorare: chiudere in ordine LIFO).</p>
</section>

<section id="api">
<h2>16. Endpoint esterni</h2>
<h4>get_asset_json.php?cliente_id=INT</h4>
<pre>Input: cliente_id
Output: HTML (non JSON nonostante nome) con lista checkbox:
&lt;div&gt;&lt;label&gt;&lt;input type="checkbox" class="chk-asset-selezionato" value="Matricola: X - Modello: Y - ..." &gt; ... &lt;/label&gt;&lt;/div&gt;
Logica: SELECT * FROM asset WHERE cliente_id=?
Se nessun asset: messaggio "Nessun asset trovato"
</pre>
<h4>get_scadenze_cliente.php?codice=STRING</h4>
<pre>Input: codice cliente (clienti.codice, non id)
Output: HTML tabella scadenze o messaggio
Logica: SELECT * FROM scadenze WHERE codice_cliente=? ORDER BY data_scadenza ASC
Se contiene &lt;table&gt;, JS apre automaticamente modale (vecchia logica) + ora sempre aperta con loader
</pre>
<h4>calendario.php?m=&y=&db=</h4>
<p>Mostra calendario mensile con giorni che hanno interventi. Link su giorno con interventi: dashboard.php?data_nuovo=Y-m-dT09:00&cliente_id=&note=Appuntamento del...</p>
<h4>stampa_intervento.php?id=</h4>
<p>Genera HTML stampabile con dati intervento + logo + note + allegato link.</p>
<h4>invia_email.php?id=</h4>
<p>Cerca email cliente, crea mailto: con subject e body precompilati, redirect.</p>
</section>

<section id="deploy">
<h2>17. Deploy & Manutenzione</h2>
<h4>Requisiti</h4>
<ul>
<li>PHP 7.4+ con ext pdo_sqlite, fileinfo</li>
<li>Cartella scrivibile per assistenza.db e uploads/</li>
<li>Apache/Nginx con AllowOverride per .htaccess in uploads/</li>
</ul>
<h4>Installazione</h4>
<pre>1. Copia tutti i file in /var/www/html/assistenza/
2. Chmod 775 su . e uploads/
3. Apri dashboard.php -> db.php crea tabelle se non esistono
4. Importa clienti da CSV o inserisci manualmente in tabella clienti
5. Verifica CSRF token funziona (se 403, session non scrivibile)
</pre>
<h4>Backup</h4>
<p>Il DB è un singolo file assistenza.db. Backup giornaliero con cron: <code>cp assistenza.db Backup/assistenza_$(date +%Y%m%d).db</code>. Consultazione via <code>?db=Backup/...</code> senza sovrascrivere principale.</p>
<h4>Log & Debug</h4>
<ul>
<li>JS console.log per apriNuovoIntervento, asset, scadenze, modal pronta</li>
<li>PHP error_log per PDO exceptions</li>
<li>Se modale non si apre: controllare duplicati funzione apriNuovoIntervento (bug v3 iniziale), z-index, display !important, id esistenza</li>
</ul>
<h4>Compatibilità</h4>
<p>Desktop Chrome/Firefox/Edge, mobile Safari/Chrome. Scanner.js solo desktop Windows con driver TWAIN.</p>
</section>

<section id="todo">
<h2>18. TODO / Migliorie future</h2>
<ul>
<li>ESC che chiude modali in ordine LIFO (asset/scadenze prima di nuovo)</li>
<li>Paginazione server-side con LIMIT/OFFSET e ricerca LIKE su cliente/tecnico/note</li>
<li>Export Excel/PDF storico filtrato</li>
<li>Validazione cliente_id lato JS con fetch esistenza</li>
<li>Unificare apriModalAsset e apriModalScadenze con loader generico e gestione errori</li>
<li>Aggiungere updated_at in tabella interventi se manca, già gestito con hasUpdatedAt check</li>
<li>Sostituire datalist con autocomplete custom con ricerca fuzzy e evidenziazione</li>
<li>Aggiungere campo data_chiusura anche in nuovo intervento (ora solo in modifica)</li>
<li>Gestione allegati multipli</li>
<li>Notifiche toast invece di alert</li>
</ul>
<div class="callout">
<strong>Note finali:</strong> Questo manuale tecnico è stato generato analizzando dashboard.php v3.0 con modale nuovo intervento, pulsante Annulla 100x88px, asset/scadenze sopra, fix scadenze fallback. Mantiene stesso layout interno form, non modifica funzionalità POST/DB.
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

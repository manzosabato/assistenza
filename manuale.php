<?php // Manuale utente finale - aggiornato 2026 - senza tecnicismi - con chat ?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manuale Utente - Gestione Interventi</title>
<style>
:root{--blu:#0056b3;--blu2:#4da3ff;--bg:#f4f6f9;--card:#fff;--verde:#16a34a;--giallo:#eab308;--grigio:#64748b;--rosso:#dc2626;--viola:#7c3aed;--arancio:#ea580c}
*{box-sizing:border-box}
body{margin:0;font-family:'Segoe UI',Inter,Arial,sans-serif;background:var(--bg);color:#1e293b;line-height:1.7}
header{background:linear-gradient(135deg,var(--blu),var(--blu2));color:white;padding:36px 20px;text-align:center;position:sticky;top:0;z-index:100;box-shadow:0 4px 20px rgba(0,0,0,0.15)}
header h1{margin:0;font-size:30px;letter-spacing:-0.5px}
header p{margin:12px 0 0;opacity:0.92;font-size:16px;max-width:760px;margin-left:auto;margin-right:auto}
.container{max-width:1240px;margin:0 auto;padding:20px;display:grid;grid-template-columns:280px 1fr;gap:22px}
nav{position:sticky;top:112px;align-self:start;background:var(--card);border-radius:14px;padding:18px;box-shadow:0 2px 14px rgba(0,0,0,0.06);max-height:calc(100vh - 130px);overflow-y:auto}
nav h3{margin:0 0 12px;font-size:11px;text-transform:uppercase;color:var(--blu);letter-spacing:1.2px}
nav a{display:flex;align-items:center;gap:8px;padding:9px 11px;border-radius:8px;text-decoration:none;color:#334155;font-size:13.5px;transition:0.15s}
nav a:hover{background:#eef4ff;color:var(--blu)}
nav a.active{background:var(--blu);color:white}
main{background:var(--card);border-radius:14px;padding:36px 32px;box-shadow:0 2px 14px rgba(0,0,0,0.06)}
section{margin-bottom:56px;scroll-margin-top:130px}
section h2{color:var(--blu);border-bottom:2px solid #eef4ff;padding-bottom:10px;margin-top:0;font-size:22px;display:flex;align-items:center;gap:10px}
section h3{margin:28px 0 12px;font-size:16.5px;border-left:4px solid var(--blu);padding-left:12px;color:#0f172a}
.badge{display:inline-flex;align-items:center;padding:4px 11px;border-radius:20px;font-size:11px;font-weight:800;letter-spacing:0.3px;color:white}
.b-open{background:#3b82f6}.b-sosp{background:var(--arancio)}.b-ok{background:var(--verde)}.b-ann{background:var(--grigio)}.b-rim{background:var(--viola)}.b-fatt{background:#06b6d4}
.callout{padding:16px 18px;border-radius:10px;margin:18px 0;font-size:14px;line-height:1.6;border-left:4px solid var(--blu);background:#eef6ff}
.callout.warn{background:#fffbeb;border-color:var(--giallo)}
.callout.ok{background:#f0fdf4;border-color:var(--verde)}
.callout.rosso{background:#fef2f2;border-color:var(--rosso)}
.callout.viola{background:#f5f3ff;border-color:var(--viola)}
.step{background:#f8fbff;border:1px solid #dbeafe;border-radius:12px;padding:16px 18px;margin:14px 0}
.step b{color:var(--blu)}
.table{width:100%;border-collapse:collapse;margin:14px 0;border-radius:10px;overflow:hidden}
.table th,.table td{border:1px solid #e2e8f0;padding:11px 13px;text-align:left;font-size:13.5px}
.table th{background:#f8fafc;font-weight:700;color:#334155}
.kbd{background:#f1f5f9;border:1px solid #cbd5e1;border-bottom-width:2px;border-radius:6px;padding:2px 8px;font-size:12px;font-family:monospace}
.caso{background:white;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin:16px 0;box-shadow:0 1px 4px rgba(0,0,0,0.04)}
.caso h4{margin:0 0 8px;font-size:14.5px;color:#0f172a;display:flex;align-items:center;gap:8px}
.caso p{margin:6px 0;font-size:13.8px}
.colori{display:flex;flex-wrap:wrap;gap:10px;margin:12px 0}
.colore{display:flex;align-items:center;gap:8px;font-size:13px;background:#f8fafc;border:1px solid #e2e8f0;padding:6px 12px;border-radius:20px}
.punto{width:12px;height:12px;border-radius:50%;display:inline-block}
@media(max-width:980px){.container{grid-template-columns:1fr}nav{position:static;max-height:none}header{position:static}main{padding:22px}}
@media print{header,nav{display:none}main{box-shadow:none;padding:0}.container{display:block}}
</style>
</head>
<body>
<header>
<h1>📘 Manuale Utente - Gestione Interventi</h1>
<p>La guida pratica per usare ogni giorno il programma, dal telefono o dal computer. Ora anche con la chat tra tecnici legata ad ogni lavoro.</p>
</header>

<div class="container">
<nav>
<h3>Indice</h3>
<a href="#intro">1. A cosa serve</a>
<a href="#due-viste">2. Due modi di lavorare</a>
<a href="#nuovo">3. Creare un intervento</a>
<a href="#cliente">4. Scegliere il cliente</a>
<a href="#dettagli">5. Tecnico, servizio e tipo</a>
<a href="#stati">6. Gli stati e cosa fanno da soli</a>
<a href="#ore">7. Ore, costi e fatturazione</a>
<a href="#note">8. Note, foto e documenti</a>
<a href="#chat">9. Chat tra tecnici per lo stesso lavoro</a>
<a href="#asset">10. Apparecchiature del cliente</a>
<a href="#scadenze">11. Scadenze e manutenzioni</a>
<a href="#calendario">12. Il calendario</a>
<a href="#blocco">13. Lavorare in due sullo stesso intervento</a>
<a href="#storico">14. Storico, filtri e ricerca</a>
<a href="#stampa">15. Stampa e invio al cliente</a>
<a href="#casi">16. Casi d'uso reali</a>
<a href="#quotidiano">17. La giornata tipo</a>
<a href="#consigli">18. Trucchi veloci</a>
<a href="#faq">19. Problemi comuni</a>
</nav>

<main>

<section id="intro">
<h2>1. 🎯 A cosa serve davvero</h2>
<p>Registri ogni chiamata: chi ha chiamato, cosa non funziona, chi ci va, quanto tempo ci metti, cosa hai usato e se va fatturato. Tutto resta legato al cliente e alle sue apparecchiature, così quando richiama sai già tutto. In più ora ogni intervento ha la sua chat, così i tecnici si parlano senza perdersi messaggi su WhatsApp.</p>
<div class="callout ok"><strong>Obiettivo:</strong> meno telefonate, meno fogli volanti, zero informazioni perse. Apri, scrivi, salvi. Anche dal cellulare sotto un quadro elettrico. E se serve chiarire un dettaglio, lo scrivi nella chat del lavoro.</div>
</section>

<section id="due-viste">
<h2>2. 🖥️ Due modi di lavorare</h2>
<p>Hai due schermate principali che mostrano le stesse informazioni in modo diverso:</p>
<div class="step">
<b>📋 Elenco:</b> è la lista di tutti gli interventi, come un foglio Excel ma intelligente. Perfetto per cercare, filtrare, fatturare. Nella prima colonna trovi il pulsante azzurro <b>💬 Chat</b> con il numero dei messaggi. Se c'è un cerchietto rosso con un numero, vuol dire che ci sono già note tra tecnici.<br><br>
<b>📅 Calendario:</b> vedi gli interventi sul mese, sulla settimana o in lista giornaliera. Perfetto per organizzare i giri dei tecnici.
</div>
<div class="callout">Puoi passare dall'una all'altra in qualsiasi momento con i pulsanti in alto. Quello che fai in una vista si vede subito nell'altra.</div>
</section>

<section id="nuovo">
<h2>3. ➕ Creare un nuovo intervento - 3 modi</h2>
<h3>Modo 1 - Dal pulsante verde</h3>
<div class="step">Clicca <b>➕ Nuovo Intervento</b> in alto a destra. Si apre la finestra al centro.</div>

<h3>Modo 2 - Dal calendario (il più veloce)</h3>
<div class="step">Clicca su un giorno del calendario → si apre la creazione con data già impostata. Oppure clicca su una scadenza gialla: si apre già con cliente e nota "Revisione..." scritta.</div>

<h3>Modo 3 - Trascinando</h3>
<div class="step">In calendario puoi trascinare un intervento da un giorno all'altro per spostarlo. Il programma chiede conferma e sposta tutto.</div>
</section>

<section id="cliente">
<h2>4. 👤 Scegliere il cliente</h2>
<p>Scrivi le prime lettere del nome e clicca il cliente che appare. Non scrivere a mano: usa sempre la lista. Così il programma sa quali apparecchiature ha e quali manutenzioni sono in scadenza.</p>
<div class="callout warn"><b>Importante:</b> senza cliente non puoi aprire apparecchiature, scadenze e neanche la chat. Prima il cliente, poi tutto il resto.</div>
</section>

<section id="dettagli">
<h2>5. 🛠️ Tecnico, servizio e tipo</h2>
<p><b>Tecnico:</b> chi va sul posto.<br><b>Servizio:</b> cosa fa (riparazione, installazione, manutenzione...).<br><b>Tipo:</b> dove lo fa (in sede, da remoto, cantiere...).<br>Sono menu a tendina: scegli, non scrivere.</p>
</section>

<section id="stati">
<h2>6. 🚦 Gli stati e cosa fanno da soli</h2>
<div class="colori">
<span class="colore"><span class="punto" style="background:#3b82f6"></span> Aperto</span>
<span class="colore"><span class="punto" style="background:#ea580c"></span> Sospeso</span>
<span class="colore"><span class="punto" style="background:#16a34a"></span> Risolto</span>
<span class="colore"><span class="punto" style="background:#64748b"></span> Annullato</span>
<span class="colore"><span class="punto" style="background:#7c3aed"></span> Rimandato</span>
<span class="colore"><span class="punto" style="background:#06b6d4"></span> Fatturato</span>
</div>
<p><b>Aperto:</b> appena creato.<br><b>Sospeso:</b> manca pezzo, aspetti cliente, lo vedi arancione.<br><b>Risolto:</b> hai finito, si sbloccano apparecchiature e si spostano le scadenze.<br><b>Fatturato:</b> dopo Risolto, quando hai emesso fattura.<br><b>Annullato / Rimandato:</b> chiusi senza fare.</p>
<div class="callout ok">Quando metti Risolto, se l'intervento era una revisione, la prossima scadenza si sposta da sola in avanti (es. 12 mesi dopo).</div>
</section>

<section id="ore">
<h2>7. ⏱️ Ore, costi e fatturazione</h2>
<p><b>Ore da fatturare:</b> quanto tempo hai messo. <b>Costo:</b> eventuale materiale. <b>Da fatturare:</b> spunta se va in fattura. Quando fatturi davvero, passa lo stato a Fatturato così non lo fatturi due volte.</p>
</section>

<section id="note">
<h2>8. 📝 Note, foto e documenti</h2>
<p>Nelle note scrivi cosa hai trovato. Puoi allegare foto o documenti. Da telefono usa "Scatta foto", da PC puoi usare scanner o trascinare file. Tutto resta legato all'intervento e si vede in stampa.</p>
</section>

<section id="chat">
<h2>9. 💬 Chat tra tecnici per lo stesso lavoro - la novità</h2>
<p>Ogni intervento ha ora una piccola chat interna, come una conversazione di messaggi, che resta salvata insieme al lavoro. Serve per non perdere pezzi di informazioni che prima finivano su WhatsApp o a voce.</p>

<h3>Dove si trova</h3>
<div class="step">
Nella lista degli interventi, prima del numero, c'è un pulsante azzurro <b>💬 Chat</b>. Se sopra c'è un cerchietto rosso con un numero, vuol dire che ci sono già messaggi. Puoi cliccarlo con il mouse o toccarlo con il dito sul telefono: funziona in entrambi i casi. Non apre la scheda dell'intervento, apre solo la chat.
</div>

<h3>Cosa vedi quando la apri</h3>
<div class="step">
Si apre una finestra al centro. In alto vedi il numero dell'intervento e il nome del cliente, e due pulsanti: <b>🖨️ Stampa</b> per stampare solo la chat in modo ordinato, e <b>✕ Chiudi</b> per chiuderla. Puoi chiudere anche con il tasto ESC.<br><br>
Al centro c'è l'elenco dei messaggi, dal <b>più nuovo in alto</b> al più vecchio in basso, così vedi subito l'ultimo aggiornamento senza scorrere. Ogni messaggio ha:
<ul>
<li>Un quadratino colorato con le iniziali di chi ha scritto</li>
<li>Il nome di chi ha scritto e quando</li>
<li>Un'etichetta che dice che tipo di messaggio è: <b>Nota, Problema, Soluzione, Richiesta, Aggiornamento, Info</b>. Ogni tipo ha un colore diverso sul bordo a sinistra: grigio per nota, rosso per problema, verde per soluzione, giallo per richiesta, blu per aggiornamento, viola per info</li>
<li>La priorità: Bassa, Normale, Alta, Urgente (se è urgente lampeggia leggermente)</li>
<li>Il testo vero e proprio, scritto grande e leggibile</li>
<li>Se c'è un file allegato, un riquadro azzurro con "Apri allegato"</li>
<li>In basso, due tasti piccoli: <b>✏️ Modifica</b> e <b>🗑️</b> per cancellare</li>
</ul>
</div>

<h3>Come scrivere un nuovo messaggio</h3>
<div class="step">
In basso nella finestra c'è il modulo per scrivere:
<ol>
<li><b>Tecnico:</b> scegli chi sta scrivendo (obbligatorio)</li>
<li><b>Tipo:</b> scegli se è una nota normale, un problema trovato, una soluzione adottata, una richiesta di aiuto, un aggiornamento o un'informazione. Questo aiuta a capire al volo di cosa si tratta.</li>
<li><b>Priorità:</b> Normale di solito, Alta se è importante, Urgente se va letto subito</li>
<li><b>Data e ora:</b> è già impostata su adesso, ma puoi cambiarla se stai riportando qualcosa avvenuto prima</li>
<li><b>Messaggio:</b> scrivi cosa vuoi dire. Puoi andare a capo quando vuoi</li>
<li><b>Allegato opzionale:</b> se vuoi, aggiungi una foto, un documento o un file di log</li>
<li>Clicca <b>💬 Invia</b>. Il messaggio appare subito in alto. Se c'è stato un errore, sotto al pulsante compare un avviso in rosso.</li>
</ol>
Il numero rosso sul pulsante della lista si aggiorna da solo.
</div>

<h3>Come correggere un messaggio già scritto</h3>
<div class="step">
Su ogni messaggio c'è <b>✏️ Modifica</b>. Se lo tocchi, il messaggio torna nel modulo in basso già compilato. Puoi cambiare testo, tipo, priorità, data. Il pulsante Invia diventa <b>💾 Aggiorna</b> arancione e compare <b>↩️ Annulla</b>. Cambia quello che serve e premi Aggiorna. Se ci ripensi, premi Annulla e torni come prima.
</div>

<h3>Come cancellare</h3>
<div class="step">
Tocca il cestino <b>🗑️</b> sul messaggio. Il programma chiede conferma e poi lo elimina. Non si può recuperare, quindi cancella solo se sei sicuro.
</div>

<h3>Stampare la chat</h3>
<div class="step">
In alto nella finestra c'è <b>🖨️ Stampa</b>. Premilo e si apre l'anteprima di stampa con solo la chat, ordinata, con intestazione, cliente, numero intervento, data di stampa e tabella con numero, data, tecnico, tipo, priorità e messaggio. È pensata per dare al cliente o tenere agli atti.
</div>

<h3>Sul telefono e sul tablet</h3>
<div class="callout ok">
<b>Telefono in verticale:</b> il pulsante Chat è più grande (quasi 44 punti, come vuole il telefono) così lo prendi bene con il dito. La finestra della chat occupa quasi tutto lo schermo. I campi in basso sono compatti: tecnico occupa tutta la larghezza, tipo e priorità e data sono su due colonne affiancate, il riquadro dove scrivi è più basso (44 punti) e l'allegato è senza etichetta per risparmiare spazio. I messaggi occupano il 66% dello schermo, così ne vedi di più.<br><br>
<b>Telefono in orizzontale:</b> ancora più compatto: intestazione più bassa, messaggi al 48% dello schermo, tutti i campi di scelta su una riga sola, le etichette nascoste per lasciare spazio, il campo allegato nascosto (lo riapri se serve). Così anche girando il telefono in orizzontale hai spazio per leggere.<br><br>
<b>Tablet:</b> simile al telefono ma con un po' più di respiro. La finestra è al 94% dello schermo, i messaggi al 64%.
</div>

<div class="callout">
<strong>Quando usare la chat:</strong> quando un tecnico trova un problema e vuole avvisare l'altro, quando serve un pezzo, quando si risolve e si vuole lasciare scritto cosa si è fatto, quando il cliente dice qualcosa al telefono. Tutto resta legato al lavoro, così tra 6 mesi quando richiama, ritrovi non solo le note finali ma anche tutti i passaggi.
</div>

<div class="caso">
<h4>💬 Esempio pratico</h4>
<p><b>Situazione:</b> Mario va dal cliente Rossi per caldaia che non parte. Trova scheda bruciata.</p>
<p><b>Cosa fa:</b> Apre l'intervento 123 → tocca 💬 Chat → Tecnico: Mario → Tipo: Problema → Priorità: Alta → Messaggio: "Trovata scheda bruciata, serve ricambio cod. XYZ, ordinato, arrivo previsto domani" → Invia.</p>
<p><b>Dopo:</b> In ufficio, Anna vede il pallino rosso con 1 sul pulsante Chat dell'intervento 123, apre la chat, legge subito il messaggio in alto, sa cosa ordinare. Quando arriva il pezzo, scrive "Pezzo arrivato" come Aggiornamento. Mario torna, legge, chiude il lavoro e scrive Soluzione.</p>
<p><b>Risultato:</b> niente telefonate perse, tutto scritto, stampabile.</p>
</div>

</section>

<section id="asset">
<h2>10. 🔧 Apparecchiature del cliente</h2>
<p>Dopo aver scelto il cliente, clicca su Apparecchiature: vedi cosa ha, matricola, data installazione, stato. Puoi collegarne una all'intervento. Se l'intervento è una revisione e lo chiudi come Risolto, la scadenza si sposta da sola.</p>
</section>

<section id="scadenze">
<h2>11. ⏰ Scadenze e manutenzioni</h2>
<p>Sono le revisioni future. In calendario le vedi gialle. Quando crei un intervento da una scadenza gialla, il programma ti pre-compila tutto. Quando chiudi come Risolto, la scadenza gialla si sposta in avanti.</p>
</section>

<section id="calendario">
<h2>12. 📅 Il calendario</h2>
<p>Tre viste: Mese, Settimana, Lista giornaliera. Puoi filtrare per tecnico. Puoi trascinare gli interventi per spostarli. I colori ti aiutano: giallo per revisioni programmate, arancio per sospesi, ecc. Dal telefono usa vista Lista, è più leggibile.</p>
</section>

<section id="blocco">
<h2>13. 🔒 Lavorare in due sullo stesso intervento</h2>
<p>Se tu e un collega aprite lo stesso lavoro, il secondo vede un banner rosso "Già in modifica da..." e non può salvare finché il primo non chiude. Così non vi sovrascrivete. Dopo 15 minuti il blocco si libera da solo se uno si dimentica aperto.</p>
</section>

<section id="storico">
<h2>14. 🔍 Storico, filtri e ricerca</h2>
<p>In Elenco puoi filtrare per stato, tecnico, cliente, data, se è da fatturare, ecc. Puoi cercare una parola nelle note. Puoi scegliere quante righe vedere. Il pulsante 💬 Chat con il cerchietto rosso ti dice al volo quali lavori hanno già conversazioni tra tecnici.</p>
</section>

<section id="stampa">
<h2>15. 🖨️ Stampa e invio al cliente</h2>
<p>Puoi stampare la lista filtrata, la scheda singola dell'intervento, la lista del giorno dal calendario, e ora anche la chat da sola con il pulsante Stampa dentro la finestra della chat. La stampa è già impaginata con intestazione, logo cliente, tabella e piè di pagina.</p>
</section>

<section id="casi">
<h2>16. 📚 Casi d'uso reali</h2>

<div class="caso">
<h4>🔵 Caso 1 - Chiamata urgente e assegnazione</h4>
<p><b>Situazione:</b> Cliente chiama, caldaia in blocco.</p>
<p><b>Cosa fai:</b> Nuovo intervento → scegli cliente → scegli tecnico → Stato Aperto → Note "Blocco, cliente a casa fino alle 12" → Salvi. In calendario lo vedi subito. Nella chat scrivi "Urgente, cliente aspetta fino alle 12".</p>
<p><b>Dopo:</b> Il tecnico apre da telefono, vede la chat in alto, mette Risolto, aggiunge "Sostituito rullo" nella chat come Soluzione.</p>
</div>

<div class="caso">
<h4>💬 Caso 2 - Passaggio di informazioni tra tecnici</h4>
<p><b>Situazione:</b> Primo tecnico trova guasto strano, deve passare la palla al secondo turno.</p>
<p><b>Cosa fai:</b> Primo tecnico apre chat → Tipo Problema → "Trovata perdita sotto pompa, foto allegata, serve chiave speciale". Allega foto. Secondo tecnico arriva, apre chat, vede subito foto e descrizione, non deve richiamare il collega.</p>
</div>

<div class="caso">
<h4>🟡 Caso 3 - Manutenzione programmata ogni 12 mesi</h4>
<p><b>Situazione:</b> Nel calendario vedi giallo "Rev: Caldaia Baxi - 12m - Cliente Rossi" per domani.</p>
<p><b>Cosa fai:</b> Clicchi sul giallo → si apre creazione con cliente e nota già scritta → confermi → scegli tecnico → Salvi. Nella chat scrivi "Appuntamento confermato con cliente per domani ore 9". Dopo la revisione metti Risolto → la prossima scadenza si sposta da sola di 12 mesi.</p>
</div>

<div class="caso">
<h4>🟠 Caso 4 - In attesa di pezzo</h4>
<p><b>Situazione:</b> Sei dal cliente ma manca un pezzo.</p>
<p><b>Cosa fai:</b> Apri intervento → Stato Sospeso → Note "Ordinato scheda madre, arrivo previsto 3gg" → Salvi. Nella chat metti Richiesta → "Ordinata scheda cod. 123, avvisare cliente quando arriva". In calendario diventa ocra.</p>
</div>

<div class="caso">
<h4>🔴 Caso 5 - Due persone aprono lo stesso lavoro</h4>
<p><b>Situazione:</b> Tu e un collega cliccate lo stesso intervento da due PC.</p>
<p><b>Cosa vedi:</b> Il secondo vede banner rosso "Già in modifica da..." e non può salvare. La chat invece si può aprire sempre, anche se il lavoro è bloccato, così potete comunque scrivervi.</p>
</div>

<div class="caso">
<h4>🟣 Caso 6 - Intervento da remoto veloce</h4>
<p><b>Situazione:</b> Cliente con problema software, lo risolvi in 10 minuti da casa.</p>
<p><b>Cosa fai:</b> Nuovo intervento → Tipo "Da remoto" → Risolto subito → Ore 0,5 → Note brevi. Nella chat scrivi come Info "Resettata stampante da remoto, tutto ok". Resta tracciato.</p>
</div>

<div class="caso">
<h4>🟢 Caso 7 - Fatturazione fine mese</h4>
<p><b>Situazione:</b> Fine mese devi fatturare.</p>
<p><b>Cosa fai:</b> In Elenco filtri Stato=Risolto + Fattura=Sì. Hai la lista. Se vuoi vedere se ci sono stati intoppi, apri la chat di ogni lavoro: vedi al volo se c'è stato un Problema o una Richiesta di pezzo.</p>
</div>

<div class="caso">
<h4>⚫ Caso 8 - Foto del guasto e allegato in chat</h4>
<p><b>Situazione:</b> Sei in cantiere, quadro con fili bruciati.</p>
<p><b>Cosa fai:</b> Apri intervento da telefono → Allega foto nella scheda principale per il cliente, e poi vai in chat → scrivi Problema → alleghi la stessa foto anche lì così il collega in ufficio la vede subito senza aprire la scheda.</p>
</div>

</section>

<section id="quotidiano">
<h2>17. ☀️ La giornata tipo consigliata</h2>
<div class="step">
<b>Mattina 8:30:</b> Apri Calendario → filtra per il tuo tecnico → vedi i giri del giorno. Guarda quali lavori hanno il pallino rosso della chat: sono quelli con aggiornamenti recenti.<br>
<b>Durante il giorno:</b> Ogni intervento lo apri da telefono, aggiungi foto, metti Risolto appena finisci. Se trovi un intoppo, scrivilo subito in chat così l'ufficio lo vede.<br>
<b>Pomeriggio:</b> Segreteria controlla in Elenco filtro "Aperti" e "Sospesi" per solleciti, e apre le chat con priorità Alta/Urgente.<br>
<b>Fine giornata:</b> Controllo rapido "In Corso" e stampa delle chat più importanti se serve.
</div>
</section>

<section id="consigli">
<h2>18. 💡 Trucchi veloci</h2>
<ul>
<li><b>ESC</b> chiude sempre tutto: prima le finestrelle piccole, poi la grande, poi la chat.</li>
<li>Usa sempre la lista clienti, mai scrivere a mano.</li>
<li>Appena finisci, metti Risolto: aggiorna scadenze e sblocca apparecchiature.</li>
<li>Collega sempre l'apparecchiatura: tra 6 mesi ti ringrazierai.</li>
<li>Da telefono usa vista Lista del calendario, è più leggibile. La chat ha i campi compatti apposta per lasciare spazio ai messaggi.</li>
<li>Quando vedi <b>💬 Chat</b> con cerchietto rosso, aprila: c'è qualcosa di nuovo, il più nuovo è in alto.</li>
<li>Usa i tipi nella chat: Problema per guasti, Soluzione per cosa hai fatto, Richiesta se ti serve qualcosa. Così chi legge capisce al volo.</li>
<li>Se il pulsante Salva è grigio e non cliccabile, guarda lo stato: se è Risolto/Fatturato/Annullato/Rimandato è bloccato apposta. Rimetti Aperto o Sospeso se devi davvero correggere.</li>
<li>Se vedi banner rosso di blocco, non insistere: aspetta che il collega chiuda. La chat puoi aprirla lo stesso.</li>
<li>Per correggere un messaggio, usa ✏️ Modifica: non serve cancellare e riscrivere.</li>
</ul>
</section>

<section id="faq">
<h2>19. ❓ Problemi comuni</h2>
<h3>Non riesco a salvare, dice cliente mancante</h3>
<p>Non hai scelto il cliente dalla lista. Inizia a scrivere e clicca il nome che appare.</p>

<h3>Pulsante Salva grigio non cliccabile</h3>
<p>Se lo stato è Risolto, Fatturato, Annullato o Rimandato, il salvataggio è bloccato per sicurezza. Cambia stato in Aperto o Sospeso se devi correggere.</p>

<h3>La chat non si apre sul telefono</h3>
<p>Ora è sistemata: tocca bene al centro del pulsante azzurro 💬 Chat. Il pulsante è più grande apposta per il dito. Se tocchi di striscio la riga, si seleziona la riga invece della chat: mira al centro del pulsante. Se sei in orizzontale, i campi sono compatti per lasciare spazio ai messaggi.</p>

<h3>Ho scritto un messaggio nella chat e non lo vedo</h3>
<p>La chat mostra i messaggi dal più nuovo in alto. Appena invii, il tuo messaggio va in cima. Se non lo vedi, scorri in alto. Controlla anche che il pallino rosso sul pulsante sia aumentato: vuol dire che è stato salvato.</p>

<h3>Ho sbagliato a scrivere in chat</h3>
<p>Non cancellare: usa ✏️ Modifica sul messaggio, correggi e premi Aggiorna. Se proprio devi cancellare, usa 🗑️ e conferma.</p>

<h3>Apparecchiature o Scadenze non si aprono</h3>
<p>Devi prima scegliere un cliente. Senza cliente il programma non sa cosa mostrarti.</p>

<h3>Ho aperto un intervento ma è tutto grigio con scritto "solo visualizzazione"</h3>
<p>Un collega lo sta modificando in questo momento. Aspetta che finisca o aspetta 15 minuti. La chat però puoi aprirla lo stesso.</p>

<h3>Ho trascinato un intervento nel calendario e non si sposta</h3>
<p>Probabilmente è bloccato da un altro utente, oppure hai filtrato per tecnico e stai spostando fuori vista. Ricarica la pagina.</p>

<h3>Lo scanner non va</h3>
<p>Lo scanner funziona solo da PC con scanner collegato. Da telefono usa "Scatta foto" nella scheda principale o allega foto direttamente nella chat.</p>

<h3>Come cerco un lavoro di 2 anni fa?</h3>
<p>In Elenco metti Righe = Tutte, poi usa Cerca con nome cliente o parola nelle note o anche parola contenuta nella chat (il programma cerca anche lì se filtri).</p>

<h3>Ho sbagliato cliente su un intervento già salvato</h3>
<p>Apri l'intervento, cambia cliente dalla lista, salva. Le apparecchiature collegate verranno rimosse perché appartengono al vecchio cliente: dovrai riselezionarle. La chat resta, non si cancella.</p>

<h3>La prossima manutenzione non si è spostata</h3>
<p>Succede solo se l'intervento è di tipo "Revisione apparecchiatura" e lo chiudi come Risolto o Fatturato. Se lo chiudi come Aperto o Sospeso, non sposta nulla.</p>

<h3>Stampa della chat viene vuota</h3>
<p>Apri prima la chat, aspetta che i messaggi si carichino (vedi i riquadri con le iniziali), poi premi Stampa in alto. Se premi Stampa prima che carichi, la stampa è vuota.</p>

</section>

<div class="callout ok" style="margin-top:32px;font-size:15px">
<strong>✅ Fatto!</strong> Ora conosci anche la chat: dove si trova, come si apre su telefono e computer, come si scrive, si corregge, si cancella e si stampa. I messaggi sono ordinati dal più nuovo in alto, così vedi subito l'ultimo aggiornamento. Usala ogni volta che un lavoro passa di mano tra tecnici: è la memoria del lavoro.
</div>

</main>
</div>

<script>
document.querySelectorAll('nav a').forEach(a=>{
 a.addEventListener('click', e=>{
   document.querySelectorAll('nav a').forEach(x=>x.classList.remove('active'));
   e.target.classList.add('active');
 })
});
let obs=new IntersectionObserver(es=>{
 es.forEach(en=>{
   if(en.isIntersecting){
     document.querySelectorAll('nav a').forEach(a=>a.classList.remove('active'));
     let l=document.querySelector(`nav a[href="#${en.target.id}"]`);
     if(l) l.classList.add('active');
   }
 });
},{rootMargin:'-130px 0px -65% 0px'});
document.querySelectorAll('section').forEach(s=>obs.observe(s));
</script>
</body>
</html>

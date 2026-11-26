<?php // Manuale utente finale - Calendario - senza tecnicismi ?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Manuale Calendario - Gestione Interventi</title>
<style>
:root{--blu:#0056b3;--blu2:#4da3ff;--bg:#f4f6f9;--card:#fff;--verde:#16a34a;--giallo:#eab308;--grigio:#64748b;--rosso:#dc2626;--viola:#7c3aed;--arancio:#ea580c}
*{box-sizing:border-box}
body{margin:0;font-family:'Segoe UI',Inter,Arial,sans-serif;background:var(--bg);color:#1e293b;line-height:1.75}
header{background:linear-gradient(135deg,#0c4a6e,#0ea5e9);color:white;padding:16px 20px;text-align:center;position:sticky;top:0;z-index:100;box-shadow:0 4px 20px rgba(0,0,0,0.15)}
header h1{margin:0;font-size:22px}
header p{margin:8px auto 0;opacity:0.92;font-size:14px;max-width:760px}
.container{max-width:1240px;margin:0 auto;padding:20px;display:grid;grid-template-columns:280px 1fr;gap:22px}
nav{position:sticky;top:112px;align-self:start;background:var(--card);border-radius:14px;padding:18px;box-shadow:0 2px 14px rgba(0,0,0,0.06);max-height:calc(100vh - 130px);overflow-y:auto}
nav h3{margin:0 0 12px;font-size:11px;text-transform:uppercase;color:var(--blu);letter-spacing:1.2px}
nav a{display:flex;align-items:center;gap:8px;padding:9px 11px;border-radius:8px;text-decoration:none;color:#334155;font-size:13.5px;transition:0.15s}
nav a:hover{background:#e0f2fe;color:var(--blu)}
nav a.active{background:#0ea5e9;color:white}
main{background:var(--card);border-radius:14px;padding:36px 32px;box-shadow:0 2px 14px rgba(0,0,0,0.06)}
section{margin-bottom:56px;scroll-margin-top:130px}
section h2{color:#0c4a6e;border-bottom:2px solid #e0f2fe;padding-bottom:10px;margin-top:0;font-size:22px;display:flex;align-items:center;gap:10px}
section h3{margin:28px 0 12px;font-size:16.5px;border-left:4px solid #0ea5e9;padding-left:12px;color:#0f172a}
.badge{display:inline-flex;align-items:center;padding:4px 11px;border-radius:20px;font-size:11px;font-weight:800;color:white}
.callout{padding:16px 18px;border-radius:10px;margin:18px 0;font-size:14px;line-height:1.6;border-left:4px solid #0ea5e9;background:#e0f2fe}
.callout.warn{background:#fffbeb;border-color:var(--giallo)}
.callout.ok{background:#f0fdf4;border-color:var(--verde)}
.callout.rosso{background:#fef2f2;border-color:var(--rosso)}
.callout.viola{background:#f5f3ff;border-color:var(--viola)}
.step{background:#f8fbff;border:1px solid #bae6fd;border-radius:12px;padding:16px 18px;margin:14px 0}
.table{width:100%;border-collapse:collapse;margin:14px 0;border-radius:10px;overflow:hidden}
.table th,.table td{border:1px solid #e2e8f0;padding:11px 13px;text-align:left;font-size:13.5px}
.table th{background:#f0f9ff;font-weight:700}
.caso{background:white;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin:16px 0;box-shadow:0 1px 4px rgba(0,0,0,0.04)}
.caso h4{margin:0 0 8px;font-size:14.5px;display:flex;align-items:center;gap:8px}
.colori{display:flex;flex-wrap:wrap;gap:10px;margin:12px 0}
.colore{display:flex;align-items:center;gap:8px;font-size:13px;background:#f8fafc;border:1px solid #e2e8f0;padding:6px 12px;border-radius:20px}
.punto{width:12px;height:12px;border-radius:50%;display:inline-block}
.kbd{background:#f1f5f9;border:1px solid #cbd5e1;border-bottom-width:2px;border-radius:6px;padding:2px 8px;font-size:12px;font-family:monospace}
@media(max-width:980px){.container{grid-template-columns:1fr}nav{position:static;max-height:none}header{position:static}main{padding:22px}}
</style>
</head>
<body>
<header>
<h1>📅 Manuale Calendario - Gestione Interventi</h1>
<p>Guida pratica al calendario: colori, filtri, spostamenti, manutenzioni e lavoro da telefono. Senza termini tecnici.</p>
<div style="margin-top:10px;display:flex;gap:8px;justify-content:center;flex-wrap:wrap">
<button onclick="window.print()" style="background:white;color:#0c4a6e;border:none;padding:10px 20px;border-radius:8px;font-weight:800;cursor:pointer">🖨️ Stampa</button>
<a href="calendario.php" style="background:#06b6d4;color:white;padding:10px 20px;border-radius:8px;font-weight:700;text-decoration:none">← Torna al calendario</a>
<a href="manuale.php" style="background:rgba(255,255,255,0.2);color:white;padding:10px 20px;border-radius:8px;font-weight:700;text-decoration:none;border:1px solid rgba(255,255,255,0.3)">📘 Manuale generale</a>
</div>
</header>

<div class="container">
<nav>
<h3>Indice calendario</h3>
<a href="#intro">1. A cosa serve</a>
<a href="#schermata">2. Com'è fatta la schermata</a>
<a href="#viste">3. Mese, settimana, giorno, lista</a>
<a href="#colori">4. Leggere i colori</a>
<a href="#creare">5. Creare un intervento</a>
<a href="#spostare">6. Spostare e cambiare orario</a>
<a href="#aprire">7. Aprire e modificare</a>
<a href="#filtri">8. Filtri a destra</a>
<a href="#revisioni">9. Manutenzioni gialle</a>
<a href="#scadenze">10. Scadenze cliente rosse/verdi</a>
<a href="#blocco">11. Lavorare in due</a>
<a href="#tooltip">12. Il fumetto informativo</a>
<a href="#stampa">13. Stampare il giro</a>
<a href="#telefono">14. Uso da telefono</a>
<a href="#casi">15. Casi d'uso reali</a>
<a href="#consigli">16. Trucchi e FAQ</a>
</nav>

<main>

<section id="intro">
<h2>1. 🎯 A cosa serve il calendario</h2>
<p>Il calendario è dove organizzi le uscite. Vedi in un colpo solo chi deve andare dove, cosa è urgente, cosa è già prenotato e cosa è in scadenza. Quello che sposti qui si aggiorna subito anche nell'elenco principale.</p>
<div class="callout ok"><strong>Differenza con l'elenco:</strong> l'elenco serve per cercare e fatturare, il calendario serve per organizzare la giornata e i giri dei tecnici.</div>
</section>

<section id="schermata">
<h2>2. 🖥️ Com'è fatta la schermata</h2>
<ul>
<li><b>In alto, barra bianca:</b> a sinistra frecce per andare avanti/indietro di mese e pulsante Oggi. Al centro il nome del mese. A destra i pulsanti Mese, Settimana, Giorno, Lista e l'ingranaggio ⚙️ per aprire i filtri.</li>
<li><b>Al centro, griglia:</b> i giorni del mese, ognuno con i suoi interventi dentro.</li>
<li><b>A destra, pannello filtri:</b> è chiuso di base per lasciare tutto lo spazio al calendario. Passaci sopra con il mouse o clicca ⚙️ per aprirlo. Su telefono è sotto al calendario.</li>
<li><b>In basso, barra filtri veloci:</b> scelta rapida del tecnico e del tipo di cosa vuoi vedere.</li>
</ul>
<div class="step">Quando passi il mouse su ⚙️, il pannello si apre da solo. Quando togli il mouse, si richiude da solo. Così non perdi spazio.</div>
</section>

<section id="viste">
<h2>3. 📆 Mese, settimana, giorno, lista</h2>
<table class="table">
<tr><th>Vista</th><th>Quando usarla</th></tr>
<tr><td><b>Mese</b></td><td>Panoramica generale del mese, per vedere i giorni pieni e vuoti</td></tr>
<tr><td><b>Settimana</b></td><td>Per organizzare la settimana di un tecnico, vedi le ore e i buchi liberi</td></tr>
<tr><td><b>Giorno</b></td><td>Per il dettaglio di oggi, ora per ora</td></tr>
<tr><td><b>Lista</b></td><td>La più comoda da telefono: lista in ordine di tempo, senza griglia</td></tr>
</table>
<div class="callout">Su telefono piccolo il calendario parte già in vista Lista, perché è più leggibile. Su computer, il sistema ricorda l'ultima vista che hai usato.</div>

<h3>La vista Settimana - come è fatta</h3>
<p>La vista <b>Settimana</b> è la via di mezzo perfetta tra la panoramica del mese e il dettaglio del giorno singolo. È quella che userai di più per organizzare i giri.</p>
<div class="step">
<b>Come si presenta:</b><br>
<b>• 7 colonne</b> in orizzontale: da lunedì a domenica. Sopra ogni colonna vedi il giorno e la data breve (es. <i>lun 20 ott</i>).<br>
<b>• Orario in verticale a sinistra:</b> dalle <b>08:00 alle 22:00</b>, diviso a blocchi di <b>30 minuti</b> (08:00, 08:30, 09:00...). La giornata inizia alle 8 così non devi scorrere inutilmente.<br>
<b>• Blocchi colorati:</b> ogni intervento è un riquadro colorato posizionato nella sua fascia oraria. Più è lungo, più vedi che occupa tempo.<br>
<b>• Linea rossa "Adesso":</b> una riga sottile ti dice dove sei in questo momento. Così capisci al volo cosa è già passato e cosa viene dopo.<br>
<b>• Sabato e domenica</b> hanno uno sfondo leggermente più chiaro e sfumato, per riconoscerli subito.
</div>

<h3>Quando usare la vista Settimana</h3>
<ul>
<li><b>Per organizzare la settimana di un tecnico:</b> filtra per tecnico (es. Mario) e metti Settimana. Vedi subito lunedì-venerdì con tutti gli orari, i buchi liberi tra un intervento e l'altro e se hai caricato troppo un giorno.</li>
<li><b>Per trovare un buco libero:</b> in vista Mese non vedi le ore. In Settimana vedi che martedì alle 14:30 hai 2 ore libere e puoi incastrarci un'urgenza.</li>
<li><b>Per bilanciare i giorni:</b> se lunedì è pieno e mercoledì è vuoto, in Settimana te ne accorgi subito perché vedi le colonne una accanto all'altra.</li>
</ul>

<h3>Come ti muovi in vista Settimana</h3>
<div class="step">
<b>• Frecce in alto a sinistra:</b> vai avanti o indietro di una settimana intera.<br>
<b>• Pulsante Oggi:</b> torni subito alla settimana di oggi.<br>
<b>• Titolo al centro:</b> ti dice che settimana stai guardando.<br>
<b>• Filtro tecnico + Settimana:</b> la combinazione più usata. Scegli il tecnico dal filtro a destra, poi clicca Settimana. Hai la sua agenda settimanale pronta da stampare o da organizzare.
</div>
<div class="callout ok"><strong>Consiglio:</strong> prima filtra per tecnico, poi passa a vista Settimana. Così vedi solo i suoi interventi, senza confusione. Poi se vuoi stampare il suo giro settimanale, usa il pulsante <b>STAMPA FILTRATI</b>.</div>
</section>

<section id="colori">
<h2>4. 🎨 Leggere i colori - legenda rapida</h2>
<p>Ogni intervento ha un colore che ti dice subito che tipo è:</p>
<div class="colori">
<div class="colore"><span class="punto" style="background:#3b82f6"></span> Blu = intervento normale</div>
<div class="colore"><span class="punto" style="background:#d9a441"></span> Ocra / arancione = sospeso (aspetti pezzo o risposta)</div>
<div class="colore"><span class="punto" style="background:#c026d3"></span> Fucsia = da revisione programmata (nota speciale)</div>
<div class="colore"><span class="punto" style="background:#fef9c3;border:1px solid #facc15"></span> Giallo chiaro con SI = manutenzione già prenotata</div>
<div class="colore"><span class="punto" style="background:#fef08a;border:1px solid #facc15"></span> Giallo chiaro con NO = manutenzione da prenotare</div>
<div class="colore"><span class="punto" style="background:#fee2e2;border:1px solid #dc2626"></span> Rosso = scadenza cliente scaduta</div>
<div class="colore"><span class="punto" style="background:#dcfce7;border:1px solid #16a34a"></span> Verde = scadenza cliente futura</div>
</div>
<div class="callout warn"><strong>Regola:</strong> se è ocra, è in sospeso e devi ricordarti di richiamare. Se è fucsia, è una revisione importante e ha regole speciali (non puoi cancellare le note vecchie).</div>
</section>

<section id="creare">
<h2>5. ➕ Creare un nuovo intervento dal calendario</h2>
<h3>Metodo 1 - Click sul giorno (computer)</h3>
<div class="step">Clicca su un giorno vuoto → si apre la finestra con data e ora già compilate. Scegli cliente, tecnico, salva.</div>

<h3>Metodo 2 - Doppio tocco (telefono)</h3>
<div class="step">Tocca una volta un giorno → appare "Doppio tocco per selezionare". Tocca di nuovo subito lo stesso giorno → si apre la finestra. È fatto così per evitare aperture per sbaglio mentre scorri.</div>

<h3>Metodo 3 - Da una manutenzione gialla</h3>
<div class="step">Clicchi su un riquadro giallo (manutenzione in scadenza) → ti chiede "Vuoi creare l'intervento?" → dici Sì → si apre già compilato con cliente, apparecchiatura, note di revisione. Devi solo scegliere tecnico e orario. Quando salvi, quel giallo passa automaticamente a "SI - già prenotato".</div>
<div class="callout rosso"><strong>Blocco intelligente:</strong> se quel giallo è già SI (già prenotato), non ti fa creare un secondo intervento uguale. Ti dice "Appuntamento già SI - non è possibile generare nuovo".</div>
</section>

<section id="spostare">
<h2>6. 🖱️ Spostare un intervento trascinando e cambiare orario</h2>
<p>Puoi cambiare data e orario a un intervento senza aprire la finestra. Basta trascinarlo. È il modo più veloce per organizzare.</p>

<h3>Cosa succede quando trascini</h3>
<div class="step">
Il calendario fa due cose diverse a seconda della vista dove sei:<br><br>
<b>In vista Mese:</b> quando trascini un intervento da un giorno a un altro, <b>cambi solo il giorno, l'orario resta uguale</b>. Esempio: intervento del 20 alle 10:00 spostato sul 22 → diventa 22 alle 10:00.<br><br>
<b>In vista Settimana:</b> quando trascini, <b>cambi sia il giorno che l'orario</b>. Puoi spostarlo in alto o in basso nella stessa colonna per cambiare l'ora, o trascinarlo in un'altra colonna per cambiare giorno.
</div>

<h3>Come cambiare l'orario in vista Settimana - passo passo</h3>
<div class="step">
<b>1.</b> Metti il calendario in vista <b>Settimana</b> (pulsante in alto a destra).<br>
<b>2.</b> Trova l'intervento che vuoi spostare. Vedi che è un blocco colorato posizionato nella sua fascia oraria.<br>
<b>3.</b> Porta il mouse sopra, tieni premuto il tasto sinistro.<br>
<b>4.</b> Trascina <b>su o giù</b> per cambiare l'ora. Il blocco si muove a scatti di <b>mezz'ora in mezz'ora</b> (09:00 → 09:30 → 10:00). Così non rischi orari strani tipo 09:07.<br>
<b>5.</b> Trascina <b>a destra o a sinistra</b> per cambiare giorno. L'orario che hai scelto resta quello.<br>
<b>6.</b> Lascia il tasto del mouse → appare subito un messaggio di conferma in basso ("Intervento spostato"). La nuova data e ora sono già salvate. Non devi fare altro.
</div>

<div class="callout ok"><strong>Esempio pratico:</strong> Hai un intervento lunedì alle 09:00 e il cliente ti chiama e ti dice "posso solo alle 14:30". Vai in vista Settimana, prendi il blocco del lunedì 09:00 e lo trascini giù fino alla riga 14:30 dello stesso giorno. Fatto. Se invece ti dice "facciamo mercoledì stesso orario", lo trascini nella colonna di mercoledì, stessa altezza.</div>

<h3>Altri esempi utili</h3>
<div class="caso">
<h4>🕘 Spostare solo l'orario nello stesso giorno</h4>
<p>Vista Settimana → prendi l'intervento delle 08:30 → trascina verso il basso fino alle 11:00 → lascia. Il giorno resta lo stesso, cambia solo l'ora.</p>
</div>
<div class="caso">
<h4>📅 Spostare giorno e orario insieme</h4>
<p>Vista Settimana → hai un intervento martedì alle 10:00 → vuoi spostarlo a giovedì alle 15:30. Trascinalo nella colonna di giovedì e contemporaneamente portalo all'altezza delle 15:30. Un solo movimento.</p>
</div>
<div class="caso">
<h4>🔄 Spostare un intervento della mattina al pomeriggio</h4>
<p>Il tecnico ha finito prima. In vista Settimana vedi un buco alle 14:00. Prendi un intervento delle 17:00 e portalo alle 14:00. Vedi subito se si sovrappone ad altro.</p>
</div>

<h3>Cosa non si può spostare trascinando</h3>
<div class="callout warn"><strong>Quando non si può spostare:</strong> le manutenzioni gialle (quelle con SI/NO) e le scadenze rosse/verdi con la € non sono spostabili trascinando. Devi cambiare la data direttamente dalla scheda dell'apparecchiatura o dalla scadenza cliente. Se provi a trascinarle, appare il messaggio "Non è spostabile". Anche gli interventi bloccati da un collega (banner rosso "In modifica") non si possono trascinare finché il collega non ha finito.</div>

<div class="callout"><strong>Nota importante:</strong> trascinando cambi solo l'inizio (giorno e ora). La durata non cambia. Se vuoi cambiare quanto dura o aggiungere ore, devi aprire l'intervento con un click e cambiare i campi data/ora dentro la finestra.</div>

<div class="callout ok"><strong>Su telefono:</strong> per evitare spostamenti per sbaglio, il trascinamento è disattivato su telefono. In vista Settimana da telefono apri l'intervento toccandolo e cambi la data e l'orario dai campi dentro la finestra. È più sicuro.</div>
</section>

<section id="aprire">
<h2>7. ✏️ Aprire e modificare un intervento</h2>
<ul>
<li><b>Click singolo</b> su un intervento → si apre il fumetto con tutti i dettagli (cliente, orario, tecnico, stato, apparecchiature, note).</li>
<li><b>Secondo click</b> o pulsante Modifica dentro al fumetto → si apre la finestra completa dove puoi cambiare stato, ore, note, allegati.</li>
</ul>
<h3>La finestra di modifica nel calendario è identica a quella dell'elenco</h3>
<p>Trovi: cliente, tecnico, servizio, tipo, chi ha preso la chiamata, data, stato, ore, costo, da fatturare, note, allegati, apparecchiature collegate. Se è un intervento da revisione, vedrai le note vecchie bloccate in sola lettura e un campo verde sotto dove puoi solo aggiungere, non cancellare.</p>
<div class="callout">Quando metti <b>Risolto</b> o <b>Fatturato</b> su una revisione, la prossima data di manutenzione si sposta da sola avanti (es. +12 mesi) e l'apparecchiatura si sblocca.</div>
</section>

<section id="filtri">
<h2>8. 🔍 Filtri a destra - vedere solo quello che ti serve</h2>
<p>Apri il pannello con ⚙️. Dentro trovi:</p>
<div class="step">
<b>Tecnico:</b> scegli un tecnico → vedi solo i suoi interventi. Perfetto per stampare il giro del giorno di Mario.<br><br>
<b>Tipo di evento:</b> <br>
- <i>Tutto</i> = vedi tutto<br>
- <i>Scadenze</i> = solo scadenze cliente rosse/verdi<br>
- <i>Intervento</i> = solo interventi normali (nasconde scadenze e manutenzioni)<br>
- <i>Apparecchiature + Revisione</i> = solo gialli e fucsia<br><br>
<b>Reset filtri:</b> azzera tutto e torni a vedere tutto.<br>
<b>Contatore:</b> ti dice quanti eventi stai vedendo filtrati.
</div>
<div class="callout ok"><strong>Trucco:</strong> filtra per tecnico + vista Giorno → hai la giornata di quel tecnico ora per ora. Poi stampa.</div>
</section>

<section id="revisioni">
<h2>9. 🔧 Manutenzioni gialle - cosa sono SI e NO</h2>
<p>Sono le manutenzioni programmate delle apparecchiature. Nascono dalla data di revisione che hai messo nella scheda apparecchiatura.</p>
<table class="table">
<tr><th>Colore e scritta</th><th>Significato</th><th>Cosa puoi fare</th></tr>
<tr><td>Giallo chiaro <b>NO</b></td><td>Manutenzione da fissare, non è ancora prenotata</td><td>Clicca → crea intervento → diventa SI</td></tr>
<tr><td>Giallo chiaro <b>SI</b></td><td>Hai già creato l'intervento, è prenotata</td><td>Non puoi crearne un'altra uguale. Chiudi l'intervento come Risolto per farla tornare NO e spostarla avanti</td></tr>
<tr><td>Fucsia</td><td>Intervento nato da revisione, ha regole speciali</td><td>Note vecchie non cancellabili, apparecchiature bloccate</td></tr>
</table>
<div class="step">Nel fumetto della manutenzione gialla vedi: cliente, codice apparecchiatura, marca/modello, data revisione in formato gg/mm/aaaa, garanzia, e se è SI o NO.</div>
</section>

<section id="scadenze">
<h2>10. 💰 Scadenze cliente - rosse e verdi - logica completa</h2>
<p>Sono scadenze economiche o di contratto che arrivano da un elenco esterno caricato nel sistema. Le vedi nel calendario come riquadri con €, sempre alle 9:00 del giorno di scadenza, così le noti subito la mattina.</p>

<h3>Come nascono e dove compaiono</h3>
<div class="step">
<b>1.</b> Ogni scadenza ha una data, un cliente, un importo, un tipo (es. rata, canone, fattura) e una o più email.<br>
<b>2.</b> Se la data è nel calendario che stai guardando, appare quel giorno.<br>
<b>3.</b> Se filtri per <b>Tipo = Scadenze</b> vedi solo queste, senza interventi e senza manutenzioni gialle.
</div>

<h3>Logica dei colori</h3>
<div class="colori">
<div class="colore"><span class="punto" style="background:#fee2e2;border:1px solid #dc2626"></span> Rosso = scaduta, data già passata (oggi è dopo la data)</div>
<div class="colore"><span class="punto" style="background:#dcfce7;border:1px solid #16a34a"></span> Verde = futura, deve ancora scadere</div>
</div>
<div class="callout rosso"><strong>Esempio:</strong> se oggi è 20/10 e la scadenza è 18/10, la vedi rossa. Se è 25/10, la vedi verde. Il colore cambia da solo ogni giorno senza che tu faccia nulla.</div>

<h3>Cosa succede quando ci clicchi - il fumetto scadenza</h3>
<div class="step">
<b>Nel fumetto vedi:</b><br>
• In alto: <b>💰 Scadenza Cliente - Nome cliente</b> con barra rossa o verde<br>
• <b>Cliente:</b> ragione sociale<br>
• <b>Importo:</b> totale in € ben evidenziato<br>
• <b>Tipo scadenza:</b> es. Fattura, Canone, Rata<br>
• <b>Data scadenza:</b> in formato italiano gg/mm/aaaa<br>
• <b>Stato:</b> etichetta Scaduta o Futura<br>
• <b>Email:</b> una o più email del cliente, come bottoni azzurri cliccabili<br>
• <b>Nota:</b> se c'è una nota aggiuntiva
</div>

<h3>Inviare la mail di sollecito direttamente dal fumetto</h3>
<div class="step" style="border-left:4px solid #3b82f6;background:#eff6ff">
<b>Questa è la parte più utile:</b><br><br>
<b>1.</b> Nel fumetto, sotto le email, vedi uno o più bottoni azzurri tipo <span style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;padding:3px 8px;border-radius:6px;font-weight:700;font-size:12px">📧 mario@cliente.it</span><br>
<b>2.</b> Clicchi sul bottone → si apre subito la tua email (Outlook, Gmail, Mail del telefono) con:<br>
&nbsp;&nbsp;• <b>Destinatario</b> già compilato<br>
&nbsp;&nbsp;• <b>Oggetto</b> già pronto: "Scadenza NomeCliente - 18/10/2026 - € 1.200,00"<br>
&nbsp;&nbsp;• <b>Testo</b> vuoto, così puoi scrivere il sollecito come vuoi<br>
<b>3.</b> Se il cliente ha 2 o 3 email, vedi 2 o 3 bottoni diversi: scegli quella giusta (es. amministrazione vs. titolare).<br>
<b>4.</b> Il fumetto resta aperto mentre ci passi sopra con il mouse, così hai tempo di cliccare. Se togli il mouse, si chiude dopo poco.
</div>
<div class="callout ok"><strong>Trucco da ufficio:</strong> lascia il mouse sul fumetto scadenza per 1 secondo, il fumetto resta fisso e cliccabile. Se lo chiudi per sbaglio, riclicca sulla scadenza rossa/verde.</div>

<h3>Regole delle scadenze</h3>
<ul>
<li><b>Non si possono trascinare:</b> se provi a trascinare una scadenza, ti appare "Le scadenze non sono spostabili - modifica la data nell'elenco di origine"</li>
<li><b>Non si possono creare come interventi:</b> sono solo informative. Se vuoi creare un intervento per una scadenza, devi farlo a mano con Nuovo Intervento.</li>
<li><b>Non scompaiono da sole:</b> anche se scadute restano visibili in rosso, così puoi sollecitare.</li>
<li><b>Filtrabili:</b> con Tipo = Scadenze vedi solo queste, utile per fare i solleciti del giorno.</li>
</ul>
<div class="callout">Anche le scadenze non si possono trascinare. Sono solo informative, ma con invio mail diretto.</div>
</section>

<section id="blocco">
<h2>11. 👥 Se un collega sta già modificando lo stesso intervento</h2>
<div class="callout rosso"><b>Banner rosso in alto:</b> ⛔ Intervento #123 già in modifica da Mario - solo visualizzazione. Tutti i campi diventano grigi, non puoi salvare né eliminare. Puoi solo leggere, stampare, inviare mail.</div>
<p><b>Quanto dura:</b> finché chi ha aperto chiude o salva. Se chiude il browser di colpo, si sblocca da solo dopo 15 minuti.</p>
<p><b>Cosa fare:</b> aspetta o chiedi al collega di chiudere. Il trascinamento è bloccato allo stesso modo: se provi a spostare un intervento bloccato, ti dice chi lo sta modificando.</p>
</section>

<section id="tooltip">
<h2>12. 💬 Il fumetto informativo - come funziona e come inviare mail</h2>
<p>Quando passi il mouse su un intervento o su una scadenza, appare un fumetto con tutti i dettagli senza aprire la finestra. È intelligente: si sposta da solo a destra o sinistra per non coprire il giorno cliccato, e se il giorno è sul bordo, si mette dall'altra parte.</p>

<h3>Tipi di fumetto diversi</h3>
<table class="table">
<tr><th>Tipo evento</th><th>Colore barra in alto</th><th>Cosa vedi dentro</th></tr>
<tr><td>Intervento normale blu / ocra</td><td>Azzurro chiaro</td><td>Cliente, data/ora, tecnico, stato, apparecchiature collegate, note</td></tr>
<tr><td>Manutenzione gialla NO/SI</td><td>Giallo</td><td>Cliente, codice apparecchiatura, marca/modello, data revisione gg/mm/aaaa, garanzia, SI/NO, nota che diventerà SI</td></tr>
<tr><td>Revisione fucsia</td><td>Fucsia</td><td>Come sopra + avviso Revisione Asset, data evidenziata, apparecchiature bloccate</td></tr>
<tr><td>Scadenza rossa/verde</td><td>Rosso o Verde</td><td>Cliente, importo €, tipo scadenza, data gg/mm/aaaa, stato Scaduta/Futura, <b>bottoni email cliccabili</b></td></tr>
</table>

<h3>Come funziona l'invio mail dalle scadenze</h3>
<div class="step" style="border-left:4px solid #16a34a">
<b>1.</b> Apri il fumetto di una scadenza rossa o verde<br>
<b>2.</b> In basso vedi i bottoni email: <span style="background:#dbeafe;color:#1e40af;border:1px solid #93c5fd;padding:4px 8px;border-radius:8px;font-weight:700;font-size:12px">📧 amministrazione@cliente.it</span><br>
<b>3.</b> Clicchi → si apre Outlook/Gmail con destinatario e oggetto già pronti: <i>Scadenza Cliente Rossi - 18/10/2026 - € 1.200,00</i><br>
<b>4.</b> Se ci sono 2 email (es. info@ e amministrazione@), vedi 2 bottoni: scegli tu quale usare.<br>
<b>5.</b> Puoi anche cliccare con tasto destro → Copia indirizzo, se vuoi incollarlo altrove.
</div>

<h3>Comportamento intelligente del fumetto</h3>
<ul>
<li><b>Su computer:</b> basta passare sopra l'evento, appare subito</li>
<li><b>Su telefono:</b> tocca l'evento una volta</li>
<li><b>Resta aperto se ci entri dentro:</b> se sposti il mouse dentro al fumetto, non si chiude più, così hai tempo di cliccare la mail. Si chiude solo quando esci fuori e aspetti 0,3 secondi.</li>
<li><b>Non copre il giorno cliccato:</b> se clicchi su un giorno per creare un intervento, il fumetto è bloccato per 1,2 secondi per non darti fastidio.</li>
<li><b>Si sposta da solo:</b> se l'evento è a sinistra dello schermo, il fumetto va a destra, e viceversa. Così non esce fuori dallo schermo.</li>
</ul>

<div class="callout ok"><strong>Trucco:</strong> se il fumetto con le email ti si chiude subito, muovi il mouse lentamente dal riquadro della scadenza verso il fumetto. Il sistema aspetta e te lo lascia cliccare.</div>
<div class="callout">Dopo aver cliccato su un giorno per creare un intervento, il fumetto è bloccato per 1 secondo per non darti fastidio.</div>
</section>

<section id="stampa">
<h2>13. 🖨️ Stampare il giro del giorno</h2>
<div class="step">
<b>1.</b> Filtra per tecnico e mettiti in vista Giorno o Lista<br>
<b>2.</b> Clicca in alto a destra su <b>🖨️ STAMPA FILTRATI</b> nel pannello di destra<br>
<b>3.</b> Si apre una finestra con l'anteprima di tutti gli interventi filtrati, con data e ora di stampa<br>
<b>4.</b> Clicca <b>Stampa Ora</b> → si apre la stampa senza aprire un'altra pagina, senza pagine bianche extra
</div>
<div class="callout ok">La stampa prende solo quello che vedi filtrato. Se filtri per "Mario + Oggi", stampi solo il giro di Mario di oggi.</div>
</section>

<section id="telefono">
<h2>14. 📱 Uso da telefono - cosa cambia</h2>
<ul>
<li>Barra in alto più compatta, con pulsanti più piccoli</li>
<li>Calendario con celle più alte per toccare meglio</li>
<li>Doppio tocco per creare (per non aprire per sbaglio mentre scorri)</li>
<li>Vista Lista consigliata: più leggibile</li>
<li>Pannello filtri sotto al calendario, non di lato</li>
<li>Finestra nuovo intervento a tutto schermo, scorrevole</li>
<li>Trascinamento disattivato su telefono per evitare spostamenti involontari: apri e cambia la data e l'orario dal campo data. Vale anche per la vista Settimana: tocca l'evento per aprire la finestra e cambiare l'orario da lì</li>
</ul>
</section>

<section id="casi">
<h2>15. 📚 Casi d'uso reali del calendario</h2>

<div class="caso">
<h4>🔵 Caso 1 - Organizzare i giri di domani</h4>
<p><b>Mattina:</b> Vai in calendario → vista Giorno → domani → filtro Tecnico Mario → vedi 8 interventi dalle 8 alle 18 → Stampa filtrati → dai foglio a Mario.</p>
</div>

<div class="caso">
<h4>🟡 Caso 2 - Cliente chiama e vuole spostare</h4>
<p><b>Telefonata:</b> Cliente Rossi deve spostare da martedì a giovedì. Cerchi Rossi in calendario (vista Mese), trascini l'intervento da martedì a giovedì → fatto, senza aprire.</p>
</div>

<div class="caso">
<h4>🟢 Caso 3 - Vedi giallo di manutenzione</h4>
<p><b>Ogni lunedì:</b> Apri calendario mese → vedi 5 gialli NO → clicchi uno per uno → crei intervento → diventano SI giallo chiaro. Hai fissato tutte le manutenzioni della settimana.</p>
</div>

<div class="caso">
<h4>🔴 Caso 4 - Emergenza in giornata</h4>
<p><b>Guasto urgente:</b> Doppio click su oggi alle 11:00 → scegli cliente urgente → tecnico più vicino → Salva. Il tecnico lo vede subito perché il calendario si aggiorna.</p>
</div>

<div class="caso">
<h4>🟣 Caso 5 - Tecnico in ferie</h4>
<p><b>Ferie Mario:</b> Filtro Tecnico Mario → vista Settimana → vedi tutti i suoi interventi → trascini uno per uno su altro tecnico o altro giorno.</p>
</div>

<div class="caso">
<h4>🟠 Caso 6 - Scadenza rossa</h4>
<p><b>Scadenza scaduta:</b> Vedi riquadro rosso € → clicchi → vedi importo e email cliente → clicchi email → scrivi sollecito. Non devi cercare in altro programma.</p>
</div>

</section>

<section id="consigli">
<h2>16. 💡 Trucchi e problemi comuni</h2>
<h3>Trucchi</h3>
<ul>
<li><b>Oggi:</b> pulsante Oggi in alto ti riporta sempre a oggi</li>
<li><b>ESC:</b> chiude fumetto e finestre</li>
<li><b>Passa mouse su ⚙️:</b> apre filtri senza cliccare</li>
<li><b>Filtra prima di stampare:</b> così stampi solo quello che serve</li>
<li><b>Giallo NO → SI:</b> crea intervento da giallo, non a mano, così diventa SI da solo</li>
</ul>

<h3>Problemi comuni</h3>
<h3>Non riesco a trascinare</h3>
<p>È una scadenza gialla/rossa/verde (non spostabile) o è bloccato da un collega. Controlla il colore o il banner rosso.</p>

<h3>Doppio tocco non funziona su telefono</h3>
<p>Tocca, aspetta il messaggio "Doppio tocco per selezionare", poi tocca di nuovo velocemente lo stesso giorno.</p>

<h3>Vedo banner rosso solo visualizzazione</h3>
<p>Un collega sta modificando lo stesso intervento. Aspetta che finisca o 15 minuti.</p>

<h3>Ho creato intervento da giallo ma è rimasto NO</h3>
<p>Hai creato a mano senza passare dal giallo. Cancella e ricrea cliccando proprio sul giallo NO.</p>

<h3>Filtri non funzionano</h3>
<p>Clicca Reset filtri e riprova. Su telefono assicurati di aver scelto il tecnico dalla lista.</p>

<h3>Stampa con pagina bianca extra</h3>
<p>Usa il pulsante STAMPA FILTRATI dal pannello di destra, non la stampa del browser. Quella è già sistemata per non creare pagine vuote.</p>

<div class="callout ok" style="margin-top:32px;font-size:15px">
<strong>✅ Finito!</strong> Ora sai usare il calendario come un'agenda vera: colori al colpo d'occhio, trascinamento, filtri per tecnico, manutenzioni gialle SI/NO, scadenze rosse/verdi e stampa del giro. Tienilo aperto su un monitor in officina.
</div>
</section>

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

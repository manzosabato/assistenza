<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guida all'Assistente AI</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light p-4">

<div class="container max-w-4xl mx-auto">
    
    <div class="text-center mb-5">
        <h1 class="display-5 fw-bold text-primary">Guida all'Assistente AI</h1>
        <p class="lead text-muted">Esempi pratici di tutte le domande che puoi rivolgere al sistema per interrogare il database in linguaggio naturale.</p>
    </div>

    <div class="row g-4">
        
        <div class="col-md-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-primary text-white">
                    <h5 class="card-title mb-0">🛠️ Interventi e Ticket</h5>
                </div>
                <div class="card-body">
                    <p class="card-text text-muted small">Cerca lo storico dei lavori, filtra per stato, parole chiave o per tecnico assegnato.</p>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item"><strong>Ricerca generica:</strong><br> <code>"Mostrami tutti gli interventi"</code></li>
                        <li class="list-group-item"><strong>Filtro per stato:</strong><br> <code>"Interventi aperti"</code><br><code>"Voglio vedere i ticket chiusi"</code></li>
                        <li class="list-group-item"><strong>Filtro per tecnico:</strong><br> <code>"Interventi tecnico Oreste"</code><br><code>"Lavori fatti da Mario"</code></li>
                        <li class="list-group-item"><strong>Ricerca testuale (cliente/note):</strong><br> <code>"Assistenza per il cliente Rossi SRL"</code><br><code>"Note con problema stampante"</code></li>
                        <li class="list-group-item"><strong>Filtri combinati:</strong><br> <code>"Interventi aperti del tecnico Oreste"</code></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-success text-white">
                    <h5 class="card-title mb-0">📊 Conteggi e Statistiche</h5>
                </div>
                <div class="card-body">
                    <p class="card-text text-muted small">Ottieni il numero totale di interventi raggruppati per cliente.</p>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item"><strong>Conteggio totale:</strong><br> <code>"Quanti interventi ci sono?"</code><br><code>"Totale dei ticket"</code></li>
                        <li class="list-group-item"><strong>Conteggio per stato:</strong><br> <code>"Quanti interventi sono aperti?"</code><br><code>"Numero di lavori risolti"</code></li>
                        <li class="list-group-item"><strong>Conteggio per cliente specifico:</strong><br> <code>"Quanti interventi per Rossi SRL?"</code></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-warning text-dark">
                    <h5 class="card-title mb-0">⚙️ Asset e Macchinari</h5>
                </div>
                <div class="card-body">
                    <p class="card-text text-muted small">Ricerca l'hardware, i dispositivi o i macchinari registrati a sistema.</p>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item"><strong>Ricerca generica:</strong><br> <code>"Elenco asset"</code><br><code>"Mostrami i macchinari"</code></li>
                        <li class="list-group-item"><strong>Ricerca per codice:</strong><br> <code>"Cerca il dispositivo SN-12345"</code></li>
                        <li class="list-group-item"><strong>Ricerca per cliente:</strong><br> <code>"Strumenti del cliente Bianchi"</code></li>
                        <li class="list-group-item"><strong>Ricerca per tipologia:</strong><br> <code>"Macchinari di tipo server"</code></li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card h-100 shadow-sm border-0">
                <div class="card-header bg-info text-white">
                    <h5 class="card-title mb-0">🏢 Anagrafica Clienti</h5>
                </div>
                <div class="card-body">
                    <p class="card-text text-muted small">Trova rapidamente i contatti e le informazioni aziendali dei tuoi clienti.</p>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item"><strong>Ricerca generica:</strong><br> <code>"Elenco clienti"</code><br><code>"Mostrami l'anagrafica"</code></li>
                        <li class="list-group-item"><strong>Ricerca per nome:</strong><br> <code>"Trova il cliente Rossi SRL"</code></li>
                        <li class="list-group-item"><strong>Ricerca per città:</strong><br> <code>"Clienti di Milano"</code><br><code>"Indirizzo clienti Roma"</code></li>
                        <li class="list-group-item"><strong>Ricerca per contatto:</strong><br> <code>"Telefono di Bianchi"</code></li>
                    </ul>
                </div>
            </div>
        </div>

    </div>

    <div class="mt-5 alert alert-secondary border-0 shadow-sm">
        <h5 class="alert-heading">💡 Come formulare le domande al meglio</h5>
        <hr>
        <p class="mb-0">
            Il sistema ignora automaticamente le "parole di cortesia" (es. <em>per favore, vorrei, mostrami, cerca</em>) e le preposizioni (<em>il, lo, la, di, a, da</em>). <br><br>
            <strong>Il segreto per risultati perfetti:</strong> Sii diretto e usa le parole chiave giuste. Invece di scrivere <em>"Potresti dirmi per favore se ci sono dei lavori non ancora finiti che deve fare il signor Oreste per l'azienda Rossi?"</em>, scrivi semplicemente: <br>
            👉 <strong>"Interventi aperti tecnico Oreste Rossi"</strong>.
        </p>
    </div>

</div>

</body>
</html>
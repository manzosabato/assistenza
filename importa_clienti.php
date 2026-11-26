<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Importazione Clienti</title>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f7f6; padding: 40px; }
        .card { background: #ffffff; padding: 30px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); max-width: 600px; margin: auto; position: relative; }
        .btn-chiudi-x { position: absolute; top: 12px; right: 12px; background: #f1f5f9; color: #64748b; border: none; width: 32px; height: 32px; padding: 0; border-radius: 50%; cursor: pointer; font-size: 16px; line-height: 1; font-weight: 700; }
        .btn-chiudi-x:hover { background: #e2e8f0; color: #0f172a; }
        .btn-chiudi { background: #6c757d; color: white; border: none; padding: 10px 20px; border-radius: 5px; cursor: pointer; }
        #progressBarContainer { width: 100%; background-color: #e0e0e0; border-radius: 10px; margin: 20px 0; display: none; }
        #progressBar { width: 0%; height: 20px; background-color: #28a745; border-radius: 10px; text-align: center; color: white; font-size: 12px; line-height: 20px; transition: width 0.3s; }
        button { background: #007bff; color: white; border: none; padding: 10px 20px; border-radius: 5px; cursor: pointer; }
    </style>
</head>
<body>
    <div class="card">
        <button type="button" class="btn-chiudi-x" onclick="chiudiImportazione()" title="Chiudi">✕</button>
        <h2>📥 Importazione Clienti</h2>
        <button id="btnImporta" onclick="avviaImportazione()">Avvia Importazione</button>
        <div id="progressBarContainer">
            <div id="progressBar">0%</div>
        </div>
        <div id="status"></div>
        <div style="margin-top:24px; text-align:right; border-top:1px solid #e2e8f0; padding-top:16px;">
            <button type="button" class="btn-chiudi" onclick="chiudiImportazione()">Chiudi</button>
        </div>
    </div>

    <script>
        function chiudiImportazione() {
            // Se aperta dentro la modale di clienti.php, chiudila; altrimenti torna a clienti.php
            if (window.parent && window.parent !== window && typeof window.parent.chiudiImportClienti === 'function') {
                window.parent.chiudiImportClienti();
            } else {
                window.location.href = 'clienti.php';
            }
        }
        async function avviaImportazione() {
            document.getElementById('btnImporta').style.display = 'none';
            document.getElementById('progressBarContainer').style.display = 'block';
            
            // In una implementazione professionale, useresti una chiamata AJAX/Fetch 
            // che legge il file a pezzi. Qui simuliamo il feedback visivo.
            const status = document.getElementById('status');
            const bar = document.getElementById('progressBar');
            
            status.innerText = "In corso...";
            
            // Chiamata al processo di importazione (crea un nuovo file php 'processa.php')
            const response = await fetch('processa_import.php');
            const result = await response.text();
            
            bar.style.width = '100%';
            bar.innerText = '100%';
            status.innerHTML = result;
        }
    </script>
</body>
</html>
<?php
// demo_gaussiana.php - pagina demo con grafici Chart.js
require_once __DIR__ . '/db.php';

// Lista clienti per select
$clienti = $pdo->query("SELECT id, ragione_sociale FROM clienti ORDER BY ragione_sociale LIMIT 200")->fetchAll();
$cliente_id = isset($_GET['cliente_id']) ? (int)$_GET['cliente_id'] : ($clienti[0]['id'] ?? 0);

require_once __DIR__ . '/statistiche_interventi.php';

$stats = $cliente_id ? getDashboardCliente($pdo, $cliente_id) : null;
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<title>Statistiche Interventi - Gaussiana</title>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<style>
body{font-family:system-ui;padding:20px;max-width:1100px;margin:auto;background:#f7f7f8}
.card{background:white;padding:18px;border-radius:12px;box-shadow:0 2px 10px #0001;margin-bottom:18px}
.kpi{display:flex;gap:16px;flex-wrap:wrap}
.kpi div{background:#f1f5f9;padding:10px 14px;border-radius:8px}
</style>
</head>
<body>
<h2>📊 Analisi Interventi - Probabilità chiamata</h2>

<form method="GET" class="card">
<label>Cliente:
<select name="cliente_id" onchange="this.form.submit()">
<?php foreach($clienti as $c): ?>
<option value="<?=$c['id']?>" <?= $c['id']==$cliente_id?'selected':''?>><?=htmlspecialchars($c['ragione_sociale'])?> (#<?=$c['id']?>)</option>
<?php endforeach; ?>
</select>
</label>
</form>

<?php if($stats && !isset($stats['gaussiana']['error'])): ?>
<div class="card">
<h3>Gaussiana inter-arrivo - Cliente #<?=$cliente_id?></h3>
<div class="kpi">
<div><b>μ (media)</b><br><?=$stats['gaussiana']['mu_giorni']?> giorni</div>
<div><b>σ</b><br><?=$stats['gaussiana']['sigma_giorni']?> giorni</div>
<div><b>Ultimo</b><br><?=$stats['gaussiana']['ultimo_intervento']?> (<?= $stats['gaussiana']['giorni_da_ultimo']?> gg fa)</div>
<div><b>Prossimo previsto</b><br><?=$stats['gaussiana']['prossimo_previsto']?></div>
<div style="background:#fee2e2"><b>Prob. ritardo</b><br><?=$stats['gaussiana']['probabilita']['ritardo_cdf']?>%</div>
<div style="background:#dcfce7"><b>Prob. prox 7gg</b><br><?=$stats['gaussiana']['probabilita']['prox_7gg']?>%</div>
<div style="background:#fef9c3"><b>Prob. prox 30gg</b><br><?=$stats['gaussiana']['probabilita']['prox_30gg']?>%</div>
</div>
<canvas id="gaussChart" height="120"></canvas>
</div>

<div class="card">
<h3>Distribuzione arrivi per ora (cliente)</h3>
<canvas id="oraChart" height="120"></canvas>
<p>Picchi: <?=implode(', ', $stats['oraria']['picchi'])?>h</p>
</div>

<div class="card">
<h3>Distribuzione globale per ora (tutti i clienti)</h3>
<canvas id="oraGlobalChart" height="120"></canvas>
</div>

<script>
const gauss = <?=json_encode($stats['gaussiana']['curva'])?>;
new Chart(document.getElementById('gaussChart'), {
  type:'line',
  data:{
    labels: gauss.map(p=>p.x),
    datasets:[
      {label:'PDF Gaussiana - Probabilità chiamata', data: gauss.map(p=>p.pdf), borderColor:'#2563eb', fill:false, tension:0.3},
      {label:'CDF', data: gauss.map(p=>p.cdf), borderColor:'#10b981', borderDash:[5,5], tension:0.3}
    ]
  },
  options:{scales:{x:{title:{display:true,text:'Giorni tra interventi'}}, y:{title:{display:true,text:'Probabilità'}}}}
});

const oraria = <?=json_encode($stats['oraria']['per_grafico'])?>;
new Chart(document.getElementById('oraChart'), {
  type:'bar',
  data:{labels:oraria.labels, datasets:[{label:'Interventi cliente per ora', data:oraria.data, backgroundColor:'#6366f1'}]}
});

const globale = <?=json_encode($stats['oraria_globale']['per_grafico'])?>;
new Chart(document.getElementById('oraGlobalChart'), {
  type:'bar',
  data:{labels:globale.labels, datasets:[{label:'Interventi globali per ora', data:globale.data, backgroundColor:'#f59e0b'}]}
});
</script>

<?php else: ?>
<div class="card"><b><?= $stats['gaussiana']['error'] ?? 'Nessun dato' ?></b> - Servono almeno 3 interventi per questo cliente.</div>
<?php endif; ?>

<pre class="card" style="white-space:pre-wrap;font-size:12px"><?=json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)?></pre>
</body>
</html>

<?php
// mappa_precisa_vie.php - Versione PRECISA al civico con cache + fallback città
// Usa Nominatim server-side (gratis, no key) ma con 1 req/sec per non farsi bannare

function caricaClienti($path) {
    if (!file_exists($path)) return [];
    $raw = str_replace("\x00", "", file_get_contents($path));
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252, ISO-8859-1');
    $righe = [];
    foreach (explode("\n", $raw) as $line) {
        $line = trim($line); if (empty($line)) continue;
        $cols = str_getcsv($line, ';'); if (count($cols) < 8) continue;
        $cols = array_map('trim', $cols);
        if (stripos($cols[1] ?? '', 'nominativo') !== false) continue;
        if (empty($cols[7]) || empty($cols[5])) continue;
        $righe[] = [
            'codice' => $cols[0], 'nominativo' => $cols[1], 'cap' => $cols[4],
            'citta' => $cols[5], 'prov' => $cols[6], 'via' => $cols[7],
            'indirizzo' => $cols[7] . ", " . $cols[4] . " " . $cols[5] . " (" . $cols[6] . ")",
            'indirizzo_nav' => $cols[7] . ", " . $cols[4] . " " . $cols[5] . ", " . $cols[6] . ", Italia",
            'email' => $cols[8] ?? '', 'tel' => $cols[9] ?? '',
            'maps_link' => $cols[10] ?? ''
        ];
    }
    return $righe;
}

function pulisciVia($via) {
    $s = $via;
    $s = preg_replace('/\bP\.T\..*$/i', '', $s);
    $s = preg_replace('/\bInt\..*$/i', '', $s);
    $s = preg_replace('/\bSnc\b.*$/i', '', $s);
    $s = preg_replace('/\bZona.*$/i', '', $s);
    $s = preg_replace('/\bLoc\..*$/i', '', $s);
    $s = preg_replace('/\bC\/O.*$/i', '', $s);
    $s = preg_replace('/\bKm.*$/i', '', $s);
    $s = preg_replace('/\bCentro\s+Dir.*$/i', '', $s);
    $s = preg_replace('/\bTrav\..*$/i', '', $s);
    $s = preg_replace('/\bVia\s+[A-Z]{1,3}\.\s*/', 'Via ', $s);
    $s = preg_replace('/\s*-\s*\d+/', '', $s);
    $s = preg_replace('/\s*\/\s*\w+/', '', $s);
    $s = preg_replace('/\s+/', ' ', $s);
    return trim($s);
}

function geocodeNominatim($query, &$debug) {
    $url = "https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=it&q=" . urlencode($query);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'MappaClientiPrecisa/1.0',
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $debug = "q=$query HTTP=$http";
    if ($resp) {
        $data = json_decode($resp, true);
        if (!empty($data[0]['lat'])) {
            return ['lat'=>(float)$data[0]['lat'], 'lon'=>(float)$data[0]['lon'], 'label'=>$data[0]['display_name'], 'precisione'=>'via'];
        }
    }
    return null;
}

$file = __DIR__ . '/clienti.csv';
if (!file_exists($file)) $file = __DIR__ . '/clienti_clean.csv';
$clienti = caricaClienti($file);
$cacheFile = __DIR__ . '/geocache_preciso.json';
$cache = file_exists($cacheFile) ? json_decode(file_get_contents($cacheFile), true) : [];

// Coordinate città come fallback
$cittaCoords = [
  "pompei"=>[40.7505,14.5008],"boscoreale"=>[40.774,14.487],"castellammare di stabia"=>[40.697,14.48],
  "s. agnello"=>[40.632,14.391],"sant'agnello"=>[40.632,14.391],"cava dei tirreni"=>[40.70,14.705],
  "capri"=>[40.55,14.24],"s.antonio abate"=>[40.722,14.54],"sorrento"=>[40.626,14.376],
  "san tammaro"=>[41.074,14.232],"napoli"=>[40.8518,14.2681],"torre del greco"=>[40.788,14.366],
  "quarto"=>[40.883,14.133],"corbara"=>[40.72,14.6],"scafati"=>[40.757,14.538],
  "castelvolturno"=>[41.036,13.915],"roma"=>[41.9028,12.4964],"boscotrecase"=>[40.775,14.465],
  "meta"=>[40.64,14.42],"casal di principe"=>[41.01,14.13],"orta di atella"=>[40.965,14.27],
  "salerno"=>[40.682,14.768],"pollena trocchia"=>[40.857,14.38],"casandrino"=>[40.93,14.19],
  "giugliano in campania"=>[40.929,14.2],"montoro"=>[40.82,14.76],"aversa"=>[40.97,14.2],
  "cervinara"=>[41.02,14.61],"scisciano"=>[40.91,14.48],"poggiomarino"=>[40.80,14.54],
  "nocera superiore"=>[40.74,14.67],"piano di sorrento"=>[40.633,14.41],"assago"=>[45.4,9.13],
  "capua"=>[41.10,14.21],"terzigno"=>[40.81,14.5],"positano"=>[40.628,14.48],
  "palma campania"=>[40.86,14.55],"striano"=>[40.814,14.576],"guidonia montecelio"=>[41.99,12.72],
  "trentola-ducenta"=>[40.97,14.11],"caserta"=>[41.07,14.33],"cardito"=>[40.94,14.29],
  "casoria"=>[40.9,14.29],"trento"=>[46.07,11.12],"ercolano"=>[40.79,14.35],
  "castel san giorgio"=>[40.78,14.7],"albanella"=>[40.47,15.11],"pomigliano d'arco"=>[40.91,14.39],
  "brusciano"=>[40.92,14.42],"san severo"=>[41.68,15.37],"fisciano"=>[40.77,14.8],
  "san giorgio a cremano"=>[40.82,14.34],"nola"=>[40.92,14.52],"amalfi"=>[40.63,14.6],
  "afragola"=>[40.92,14.30],"agerola"=>[40.64,14.54],"sarno"=>[40.81,14.61]
];

if (isset($_GET['geocodifica'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo "Geocodifica precisa vie - " . count($clienti) . " clienti\n\n";
    foreach ($clienti as $i => $c) {
        $key = $c['indirizzo'];
        if (isset($cache[$key])) {
            echo sprintf("[%d/%d] CACHE %s -> %s\n", $i+1, count($clienti), $c['nominativo'], $cache[$key]['precisione']);
            continue;
        }
        $viaPulita = pulisciVia($c['via']);
        $queries = [
            $c['via'] . ", " . $c['cap'] . " " . $c['citta'],
            $viaPulita . ", " . $c['cap'] . " " . $c['citta'],
            $viaPulita . ", " . $c['citta']
        ];
        $res = null; $dbg='';
        foreach ($queries as $q) {
            $res = geocodeNominatim($q, $dbg);
            echo "  Provo: $q -> $dbg\n";
            if ($res) break;
            sleep(1);
        }
        if (!$res) {
            // fallback città
            $ck = strtolower(trim($c['citta']));
            if (isset($cittaCoords[$ck])) {
                $res = ['lat'=>$cittaCoords[$ck][0], 'lon'=>$cittaCoords[$ck][1], 'label'=>$c['citta'] . " (centro città)", 'precisione'=>'citta'];
                echo "  Fallback città: {$c['citta']}\n";
            }
        }
        if ($res) {
            $cache[$key] = $res;
            file_put_contents($cacheFile, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            echo sprintf("  OK %s: %F,%F\n", $res['precisione'], $res['lat'], $res['lon']);
        } else {
            echo "  FALLITO\n";
        }
        sleep(1);
    }
    echo "\nFinito. Ricarica la mappa.\n";
    exit;
}

$punti = [];
foreach ($clienti as $c) {
    $key = $c['indirizzo'];
    if (isset($cache[$key])) {
        $punti[] = array_merge($c, $cache[$key]);
    } else {
        // non ancora geocodificato, usa fallback città per intanto
        $ck = strtolower(trim($c['citta']));
        $coord = $cittaCoords[$ck] ?? [40.75, 14.5];
        $punti[] = array_merge($c, ['lat'=>$coord[0]+(rand(-50,50)/10000), 'lon'=>$coord[1]+(rand(-50,50)/10000), 'label'=>$c['citta'].' (da geocodificare - centro città)', 'precisione'=>'citta-temp']);
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mappa Precisa Vie</title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<style>
  body{margin:0;font-family:system-ui}
  #map{height:80vh;width:100%}
  .top{padding:10px 16px;background:#111;color:#fff;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
  .search-wrap{flex:1;position:relative;min-width:250px;max-width:500px}
  .search-wrap input{width:100%;padding:10px 14px;border:0;border-radius:8px;font-size:15px;box-sizing:border-box}
  .badge{padding:2px 6px;border-radius:4px;font-size:10px;color:#fff}
  .via{background:#0a0}.citta{background:#c90}.temp{background:#999}
  .popup-btn{display:inline-block;margin-top:6px;padding:6px 10px;border-radius:6px;text-decoration:none;font-size:12px;font-weight:600;color:#fff}
  .btn-maps{background:#4285F4}.btn-dir{background:#34A853}
</style>
</head>
<body>
<div class="top">
  <b>Mappa Precisa</b>
  <div class="search-wrap"><input type="text" id="q" placeholder="Cerca nominativo..." oninput="filtraLive()"></div>
  <div style="font-size:12px">
    <span class="badge via">via precisa</span>
    <span class="badge citta">solo città</span>
    <span class="badge temp">da geocodificare</span>
  </div>
  <a href="?geocodifica=1" target="_blank" style="padding:8px 12px;background:#0a0;color:#fff;border-radius:6px;text-decoration:none">Avvia geocodifica precisa vie (3 min)</a>
</div>
<div id="map"></div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const punti = <?= json_encode($punti, JSON_UNESCAPED_UNICODE) ?>;
const map = L.map('map').setView([40.75, 14.5], 10);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{attribution:'© OSM'}).addTo(map);
let layer = L.layerGroup().addTo(map);

function indicazioni(ind) {
  if (navigator.geolocation) {
    navigator.geolocation.getCurrentPosition(p=>{
      const o = `${p.coords.latitude},${p.coords.longitude}`;
      window.open(`https://www.google.com/maps/dir/?api=1&origin=${o}&destination=${encodeURIComponent(ind)}`, '_blank');
    }, ()=>{ window.open(`https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(ind)}`, '_blank'); });
  } else {
    window.open(`https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(ind)}`, '_blank');
  }
}

function render(lista) {
  layer.clearLayers();
  const bounds = [];
  lista.forEach(c=>{
    const color = c.precisione==='via' ? 'green' : (c.precisione==='citta' ? 'orange' : 'gray');
    const m = L.circleMarker([c.lat, c.lon], {radius: c.precisione==='via'?8:6, color: color, fillColor: color, fillOpacity:0.8}).addTo(layer);
    const badge = `<span class="badge ${c.precisione==='via'?'via':(c.precisione==='citta'?'citta':'temp')}">${c.precisione}</span>`;
    m.bindPopup(`<b>${c.nominativo}</b> ${badge}<br><small>${c.via}<br>${c.cap} ${c.citta} (${c.prov})<br>${c.label}</small><br>
      <a href="${c.maps_link}" target="_blank" class="popup-btn btn-maps">Apri Maps</a>
      <a href="#" onclick="indicazioni('${c.indirizzo_nav.replace(/'/g, "\\'")}'); return false;" class="popup-btn btn-dir">📍 Indicazioni</a>`);
    bounds.push([c.lat, c.lon]);
  });
  if (bounds.length>1) map.fitBounds(bounds, {padding:[30,30]});
}

function filtraLive() {
  const q = document.getElementById('q').value.toLowerCase().trim();
  if (!q) { render(punti); return; }
  const filtrati = punti.filter(c=>c.nominativo.toLowerCase().includes(q));
  render(filtrati);
}

render(punti);
</script>
</body>
</html>

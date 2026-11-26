<?php
/**
 * statistiche_interventi.php
 * Modulo per analisi statistica interventi
 * Richiede: $pdo da db.php (SQLite)
 * 
 * Funzioni:
 * 1. getGaussianaCliente($pdo, $cliente_id) -> gaussiana inter-arrivo chiamate cliente
 * 2. getDistribuzioneOraria($pdo, $cliente_id = null) -> distribuzione arrivi per ora 0-23
 * 3. getProbabilitaChiamata($pdo, $cliente_id, $giorni_dal_ultimo) -> prob densità
 */

require_once __DIR__ . '/db.php';

/**
 * Calcola media
 */
function media(array $arr): float {
    if (count($arr) === 0) return 0;
    return array_sum($arr) / count($arr);
}

/**
 * Calcola deviazione standard (campionaria)
 */
function devStd(array $arr, ?float $mean = null): float {
    $n = count($arr);
    if ($n < 2) return 0;
    if ($mean === null) $mean = media($arr);
    $sum = 0;
    foreach ($arr as $v) {
        $sum += pow($v - $mean, 2);
    }
    return sqrt($sum / ($n - 1)); // campionaria; usa /$n se vuoi popolazione
}

/**
 * PDF gaussiana
 */
function gaussPdf(float $x, float $mu, float $sigma): float {
    if ($sigma <= 0) return 0;
    return (1 / ($sigma * sqrt(2 * M_PI))) * exp(-0.5 * pow(($x - $mu) / $sigma, 2));
}

/**
 * CDF gaussiana - approssimazione erf (Abramowitz & Stegun)
 */
function gaussCdf(float $x, float $mu, float $sigma): float {
    if ($sigma <= 0) return $x < $mu ? 0 : 1;
    $z = ($x - $mu) / $sigma;
    // erf approx
    $t = 1 / (1 + 0.3275911 * abs($z) / sqrt(2));
    $a1 = 0.254829592; $a2 = -0.284496736; $a3 = 1.421413741; $a4 = -1.453152027; $a5 = 1.061405429;
    $erf = 1 - ((((($a5 * $t + $a4) * $t) + $a3) * $t + $a2) * $t + $a1) * $t * exp(-pow($z,2)/2);
    if ($z < 0) $erf = -$erf;
    return 0.5 * (1 + $erf);
}

/**
 * 1) GAUSSIANA PROBABILITA' CHIAMATA PER CLIENTE
 * 
 * Logica:
 * - prende tutti i data_intervento per cliente_id ordinati
 * - calcola gli intervalli in GIORNI tra interventi consecutivi
 * - fitta una normale su quegli intervalli: mu = media intervalli, sigma = dev.std
 * - restituisce anche previsione prossimo intervento
 * 
 * @return array|null
 */
function getGaussianaCliente(PDO $pdo, int $cliente_id): ?array {
    $stmt = $pdo->prepare("
        SELECT data_intervento 
        FROM interventi 
        WHERE cliente_id = :cid AND data_intervento IS NOT NULL
        ORDER BY datetime(data_intervento) ASC
    ");
    $stmt->execute([':cid' => $cliente_id]);
    $dates = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (count($dates) < 3) {
        return [
            'error' => 'Servono almeno 3 interventi per stimare una gaussiana',
            'count' => count($dates)
        ];
    }

    $timestamps = array_map(fn($d) => strtotime($d), $dates);
    $intervalli_giorni = [];
    for ($i = 1; $i < count($timestamps); $i++) {
        $diffSec = $timestamps[$i] - $timestamps[$i-1];
        if ($diffSec > 0) {
            $intervalli_giorni[] = $diffSec / 86400.0;
        }
    }

    if (count($intervalli_giorni) < 2) {
        return ['error' => 'Intervalli non calcolabili', 'count' => count($dates)];
    }

    $mu = media($intervalli_giorni);
    $sigma = devStd($intervalli_giorni, $mu);
    if ($sigma < 0.5) $sigma = 0.5; // evita sigma zero per clienti super regolari

    // Costruisci curva gaussiana per grafico (x da 0 a mu+3sigma)
    $maxX = $mu + 3 * $sigma;
    $points = [];
    $steps = 100;
    for ($i = 0; $i <= $steps; $i++) {
        $x = ($maxX / $steps) * $i;
        $points[] = [
            'x' => round($x, 2), // giorni tra chiamate
            'pdf' => gaussPdf($x, $mu, $sigma),
            'cdf' => gaussCdf($x, $mu, $sigma)
        ];
    }

    $ultimo = end($timestamps);
    $giorniDaUltimo = (time() - $ultimo) / 86400.0;
    
    // Probabilità che abbia già dovuto chiamare = CDF(giorniDaUltimo)
    $probRitardo = gaussCdf($giorniDaUltimo, $mu, $sigma);
    // Probabilità che chiami nei prossimi 7 giorni
    $probProx7 = gaussCdf($giorniDaUltimo + 7, $mu, $sigma) - gaussCdf($giorniDaUltimo, $mu, $sigma);
    $probProx30 = gaussCdf($giorniDaUltimo + 30, $mu, $sigma) - gaussCdf($giorniDaUltimo, $mu, $sigma);

    return [
        'cliente_id' => $cliente_id,
        'tot_interventi' => count($dates),
        'mu_giorni' => round($mu, 2),
        'sigma_giorni' => round($sigma, 2),
        'mediana_giorni' => round($intervalli_giorni[floor(count($intervalli_giorni)/2)],2),
        'min_giorni' => round(min($intervalli_giorni),2),
        'max_giorni' => round(max($intervalli_giorni),2),
        'ultimo_intervento' => date('Y-m-d H:i:s', $ultimo),
        'giorni_da_ultimo' => round($giorniDaUltimo,1),
        'prossimo_previsto' => date('Y-m-d', $ultimo + $mu*86400),
        'probabilita' => [
            'ritardo_cdf' => round($probRitardo*100,2), // % di essere in ritardo
            'prox_7gg' => round($probProx7*100,2),
            'prox_30gg' => round($probProx30*100,2),
        ],
        'curva' => $points, // per Chart.js
        'intervalli_raw' => $intervalli_giorni
    ];
}

/**
 * 2) DISTRIBUZIONE ARRIVI PER ORA
 * 
 * Restituisce conteggio per fascia 0-23. Se passi cliente_id filtra, altrimenti globale.
 */
function getDistribuzioneOraria(PDO $pdo, ?int $cliente_id = null): array {
    $where = "WHERE data_intervento IS NOT NULL";
    $params = [];
    if ($cliente_id !== null) {
        $where .= " AND cliente_id = :cid";
        $params[':cid'] = $cliente_id;
    }

    // Query SQLite: strftime('%H', ...) estrae ora
    $sql = "
        SELECT CAST(strftime('%H', data_intervento) AS INTEGER) as ora, COUNT(*) as tot
        FROM interventi
        $where
        GROUP BY ora
        ORDER BY ora ASC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Riempi 0-23
    $distr = array_fill(0, 24, 0);
    $max = 0;
    foreach ($rows as $r) {
        $ora = (int)$r['ora'];
        $distr[$ora] = (int)$r['tot'];
        if ($distr[$ora] > $max) $max = $distr[$ora];
    }

    $totale = array_sum($distr);
    $distr_percent = [];
    foreach ($distr as $h => $cnt) {
        $distr_percent[$h] = $totale > 0 ? round($cnt / $totale * 100, 2) : 0;
    }

    // Trova fasce picco
    arsort($distr);
    $picchi = array_slice(array_keys($distr), 0, 3);

    // Riordina per ora per grafico
    ksort($distr);

    return [
        'cliente_id' => $cliente_id,
        'totale_interventi' => $totale,
        'per_ora' => $distr, // 0=>count
        'per_ora_percent' => $distr_percent,
        'picchi' => $picchi,
        'per_grafico' => [
            'labels' => array_map(fn($h) => sprintf("%02d:00", $h), array_keys($distr)),
            'data' => array_values($distr),
            'data_percent' => array_values($distr_percent)
        ]
    ];
}

/**
 * 3) Funzione combinata: dashboard cliente
 */
function getDashboardCliente(PDO $pdo, int $cliente_id): array {
    return [
        'gaussiana' => getGaussianaCliente($pdo, $cliente_id),
        'oraria' => getDistribuzioneOraria($pdo, $cliente_id),
        'oraria_globale' => getDistribuzioneOraria($pdo, null) // confronto
    ];
}

// --- ESEMPIO USO API ---
// Se chiamato via GET ?cliente_id=5
if (php_sapi_name() !== 'cli' && isset($_GET['cliente_id'])) {
    header('Content-Type: application/json');
    $cid = (int)$_GET['cliente_id'];
    $tipo = $_GET['tipo'] ?? 'all'; // gaussiana | oraria | all
    try {
        if ($tipo === 'gaussiana') {
            echo json_encode(getGaussianaCliente($pdo, $cid), JSON_PRETTY_PRINT);
        } elseif ($tipo === 'oraria') {
            echo json_encode(getDistribuzioneOraria($pdo, $cid), JSON_PRETTY_PRINT);
        } else {
            echo json_encode(getDashboardCliente($pdo, $cid), JSON_PRETTY_PRINT);
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

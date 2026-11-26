<?php
/**
 * Gestione installazione.json - procedura di servizio
 * Immissione, modifica e cancellazione delle etichette in installazione.json
 * Es. "fattura": "si" -> mostra il pulsante Fatture PA in articoli.php
 *     "fattura": "no" -> nasconde il pulsante Fatture PA in articoli.php
 * Senza controllo login: viene sempre eseguita (uso in TEST, come util-pannello.php)
 */
declare(strict_types=1);
session_start();

// =========================================================
// NESSUN CONTROLLO LOGIN: la procedura viene sempre eseguita
// (uso in TEST, come util-pannello.php).
// Resta solo il token CSRF di sessione per i form.
// =========================================================
if (empty($_SESSION['csrf_installazione'])) {
    $_SESSION['csrf_installazione'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_installazione'];

define('INST_JSON_FILE', __DIR__ . '/installazione.json');

function inst_load(): array {
    if (!file_exists(INST_JSON_FILE)) return [];
    $raw = @file_get_contents(INST_JSON_FILE);
    if ($raw === false || trim($raw) === '') return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function inst_save(array $data): bool {
    $tmp = INST_JSON_FILE . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) return false;
    return rename($tmp, INST_JSON_FILE);
}

function inst_normalizza_valore(string $chiave, string $valore): string {
    $valore = trim($valore);
    // Etichetta fattura: solo si / no, minuscolo
    if (strtolower($chiave) === 'fattura') {
        $v = strtolower($valore);
        $v = str_replace(['ì', 'í'], 'i', $v);
        if (in_array($v, ['si', 'yes', 'true', '1', 'y'], true)) return 'si';
        return 'no';
    }
    return $valore;
}

$message = '';
$errors = [];
$data = inst_load();
$fileEsiste = file_exists(INST_JSON_FILE);

// ---------- POST: salva (modifica + immissione) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'salva') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errors['_global'] = 'Token CSRF non valido. Ricarica la pagina.';
    } else {
        $nuovo = [];
        $chiaviPost = $_POST['chiave'] ?? [];
        $valoriPost = $_POST['valore'] ?? [];
        if (is_array($chiaviPost)) {
            foreach ($chiaviPost as $i => $chiaveRaw) {
                $chiave = trim((string)$chiaveRaw);
                if ($chiave === '') continue;
                if (!preg_match('/^[a-zA-Z0-9_\\-\\.]+$/', $chiave)) {
                    $errors[$chiave] = 'Etichetta "' . $chiave . '" non valida: solo lettere, numeri, _ - .';
                    continue;
                }
                if (strlen($chiave) > 50) {
                    $errors[$chiave] = 'Etichetta "' . $chiave . '" max 50 caratteri.';
                    continue;
                }
                if (array_key_exists($chiave, $nuovo)) {
                    $errors[$chiave] = 'Etichetta "' . $chiave . '" duplicata.';
                    continue;
                }
                $valore = (string)($valoriPost[$i] ?? '');
                if (strlen($valore) > 200) {
                    $errors[$chiave] = 'Valore di "' . $chiave . '" max 200 caratteri.';
                    continue;
                }
                $nuovo[$chiave] = inst_normalizza_valore($chiave, $valore);
            }
        }
        // Immissione nuova etichetta
        $nuovaChiave = trim($_POST['nuova_chiave'] ?? '');
        $nuovoValore = trim($_POST['nuovo_valore'] ?? '');
        if ($nuovaChiave !== '' || $nuovoValore !== '') {
            if ($nuovaChiave === '') {
                $errors['nuova'] = 'Per inserire una nuova etichetta scrivi anche l\'etichetta, non solo il valore.';
            } elseif (!preg_match('/^[a-zA-Z0-9_\\-\\.]+$/', $nuovaChiave)) {
                $errors['nuova'] = 'Nuova etichetta non valida: solo lettere, numeri, _ - .';
            } elseif (strlen($nuovaChiave) > 50) {
                $errors['nuova'] = 'Nuova etichetta max 50 caratteri.';
            } elseif (array_key_exists($nuovaChiave, $nuovo)) {
                $errors['nuova'] = 'Etichetta "' . $nuovaChiave . '" già presente. Modifica la riga esistente.';
            } elseif (strlen($nuovoValore) > 200) {
                $errors['nuova'] = 'Nuovo valore max 200 caratteri.';
            } else {
                $nuovo[$nuovaChiave] = inst_normalizza_valore($nuovaChiave, $nuovoValore);
            }
        }
        if (empty($errors)) {
            if (inst_save($nuovo)) {
                $message = 'installazione.json salvato! (' . count($nuovo) . ' etichette)';
                $data = $nuovo;
                $fileEsiste = true;
            } else {
                $errors['_global'] = 'Errore salvataggio installazione.json. Verifica i permessi della cartella.';
            }
        } else {
            // Resta sui valori appena inviati così non perdi quello che hai scritto
            $data = $nuovo;
            if ($nuovaChiave !== '' && !isset($errors['nuova'])) {
                $data[$nuovaChiave] = inst_normalizza_valore($nuovaChiave, $nuovoValore);
            }
        }
    }
}

// ---------- POST: cancellazione singola etichetta ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'elimina') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errors['_global'] = 'Token CSRF non valido. Ricarica la pagina.';
    } else {
        $daEliminare = trim($_POST['elimina_chiave'] ?? '');
        if ($daEliminare === '') {
            $errors['_global'] = 'Nessuna etichetta da eliminare.';
        } elseif (!array_key_exists($daEliminare, $data)) {
            $errors['_global'] = 'Etichetta "' . $daEliminare . '" non trovata.';
        } else {
            unset($data[$daEliminare]);
            if (inst_save($data)) {
                $message = 'Etichetta "' . $daEliminare . '" eliminata.';
                $fileEsiste = true;
            } else {
                $errors['_global'] = 'Errore eliminazione. Verifica i permessi della cartella.';
            }
        }
    }
}

// Se manca fattura, mostro comunque la riga con default "no" così puoi attivarla senza digitare la chiave
$mostraFatturaDefault = !array_key_exists('fattura', $data);
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestione installazione.json</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
    body { min-height:100vh; background:#dbeafe; background-attachment:fixed; font-family:'Inter',system-ui,sans-serif; }
    .card-config { border:none; border-radius:20px; box-shadow:0 20px 60px rgba(2,132,199,0.15), 0 10px 25px rgba(0,0,0,0.07); overflow:hidden; background:linear-gradient(to right,#e0f7ff 0%,#bae6fd 35%,#7dd3fc 70%,#e0f2fe 100%); backdrop-filter:blur(4px); }
    .header-config { background:linear-gradient(135deg,#0c4a6e 0%,#0284c7 100%); color:white; padding:28px 32px; }
    .header-config h1 { font-size:1.6rem; font-weight:800; margin:0; letter-spacing:-0.02em; }
    .header-config p { opacity:.85; margin:6px 0 0; font-size:.9rem; }
    .form-label { font-weight:600; font-size:.82rem; text-transform:uppercase; letter-spacing:.05em; color:#0369a1; }
    .form-control, .form-select { border-radius:12px; padding:11px 15px; border:1.5px solid #e0f2fe; background:#f8fdff; }
    .form-control:focus, .form-select:focus { box-shadow:0 0 0 4px rgba(2,132,199,0.12); border-color:#0ea5e9; background:white; }
    .json-preview { background:#0c4a6e; color:#e0f2fe; border-radius:14px; font-family:'JetBrains Mono',monospace; font-size:.82rem; }
    .chiave-badge { font-family:ui-monospace,monospace; font-weight:700; background:#f1f5f9; border:1px solid #e2e8f0; border-radius:8px; padding:8px 10px; display:block; }
</style>
</head>
<body>
<div class="container py-5">
<div class="row justify-content-center">
<div class="col-lg-9">
<div class="card card-config">
    <div class="header-config d-flex justify-content-between align-items-center">
        <div>
            <h1><i class="bi bi-gear me-2"></i> Gestione installazione.json</h1>
            <p>Immissione, modifica e cancellazione delle etichette di installazione.</p>
        </div>
        <div class="text-end">
            <span class="badge bg-white text-dark rounded-pill px-3 py-2 shadow-sm">
                <i class="bi bi-circle-fill text-success me-1" style="font-size:.6rem"></i>
                <?= $fileEsiste ? 'File presente' : 'File non ancora creato' ?>
            </span>
        </div>
    </div>
    <div class="card-body p-4 p-md-5">
        <?php if ($message): ?>
            <div class="alert alert-success border-0 shadow-sm d-flex align-items-center" style="background:#f0fdf4;color:#166534"><i class="bi bi-check-circle-fill me-2 fs-5"></i><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if (isset($errors['_global'])): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($errors['_global']) ?></div>
        <?php endif; ?>

        <div class="alert alert-info border-0 shadow-sm">
            <b>Come funziona:</b> ogni riga è un'etichetta.<br>
            <b>fattura = si</b> → in Articoli compare il pulsante 🧾 <b>Fatture PA</b>.<br>
            <b>fattura = no</b> → il pulsante Fatture PA è nascosto.<br>
            Modifica i valori e premi <b>💾 Salva</b>. Per eliminare una riga premi <b>🗑️</b> sulla riga.
        </div>

        <form method="POST" id="formInstallazione">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="azione" value="salva">
            <div class="table-responsive">
            <table class="table align-middle bg-white" style="border-radius:14px;overflow:hidden">
                <thead>
                    <tr>
                        <th style="width:38%">Etichetta</th>
                        <th>Valore</th>
                        <th style="width:90px"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($mostraFatturaDefault): ?>
                    <tr>
                        <td>
                            <input type="hidden" name="chiave[]" value="fattura">
                            <span class="chiave-badge">fattura</span>
                            <small class="text-muted">Non ancora presente — verrà creata al salvataggio.</small>
                        </td>
                        <td>
                            <select name="valore[]" class="form-select">
                                <option value="no" selected>no</option>
                                <option value="si">si</option>
                            </select>
                        </td>
                        <td></td>
                    </tr>
                    <?php endif; ?>
                    <?php foreach ($data as $chiave => $valore): ?>
                    <tr>
                        <td>
                            <input type="hidden" name="chiave[]" value="<?= htmlspecialchars((string)$chiave, ENT_QUOTES) ?>">
                            <span class="chiave-badge"><?= htmlspecialchars((string)$chiave) ?></span>
                            <?php if (isset($errors[$chiave])): ?><div class="text-danger small"><?= htmlspecialchars($errors[$chiave]) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <?php if (strtolower((string)$chiave) === 'fattura'): ?>
                                <select name="valore[]" class="form-select">
                                    <option value="si" <?= strtolower((string)$valore) === 'si' ? 'selected' : '' ?>>si</option>
                                    <option value="no" <?= strtolower((string)$valore) !== 'si' ? 'selected' : '' ?>>no</option>
                                </select>
                            <?php else: ?>
                                <input type="text" name="valore[]" maxlength="200" class="form-control" value="<?= htmlspecialchars((string)$valore, ENT_QUOTES) ?>">
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <button type="submit" class="btn btn-outline-danger btn-sm" form="formElimina_<?= htmlspecialchars((string)$chiave, ENT_QUOTES) ?>" onclick="return confirm('Eliminare davvero l\'etichetta \'<?= htmlspecialchars(addslashes((string)$chiave), ENT_QUOTES) ?>\'?')">🗑️</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($data) && !$mostraFatturaDefault): ?>
                    <tr><td colspan="3" class="text-center text-muted">Nessuna etichetta. Aggiungine una qui sotto.</td></tr>
                    <?php endif; ?>
                    <!-- Immissione nuova etichetta -->
                    <tr style="background:#f0f9ff">
                        <td>
                            <input type="text" name="nuova_chiave" maxlength="50" class="form-control" placeholder="Nuova etichetta (es. fattura)" autocomplete="off">
                            <small class="text-muted">Solo lettere, numeri, _ - .</small>
                            <?php if (isset($errors['nuova'])): ?><div class="text-danger small"><?= htmlspecialchars($errors['nuova']) ?></div><?php endif; ?>
                        </td>
                        <td>
                            <input type="text" name="nuovo_valore" maxlength="200" class="form-control" placeholder="Nuovo valore (es. si)" autocomplete="off">
                            <small class="text-muted">Se etichetta = fattura, scrivi si oppure no.</small>
                        </td>
                        <td class="text-end"><span class="badge bg-primary">➕ Nuova</span></td>
                    </tr>
                </tbody>
            </table>
            </div>
            <div class="d-flex gap-2 flex-wrap mt-3">
                <button type="submit" class="btn btn-primary px-4">💾 Salva</button>
            </div>
        </form>

        <!-- Form nascosti per cancellazione singola riga (uno per etichetta) -->
        <?php foreach ($data as $chiave => $valore): ?>
        <form method="POST" id="formElimina_<?= htmlspecialchars((string)$chiave, ENT_QUOTES) ?>" style="display:none">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="azione" value="elimina">
            <input type="hidden" name="elimina_chiave" value="<?= htmlspecialchars((string)$chiave, ENT_QUOTES) ?>">
        </form>
        <?php endforeach; ?>

        <div class="mt-4">
            <h5 style="color:#0c4a6e;font-weight:800">Anteprima file installazione.json</h5>
            <pre class="json-preview p-3"><?= htmlspecialchars($fileEsiste ? (string)@file_get_contents(INST_JSON_FILE) : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
        </div>
    </div>
</div>
</div>
</div>
</div>
</body>
</html>

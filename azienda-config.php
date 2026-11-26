<?php
/**
 * Configurazione Azienda - v2 con upload logo PNG
 * Sfondo sfumato celeste chiaro + upload logoNuovo.png
 */
declare(strict_types=1);
session_start();

// =========================================================
// SICUREZZA SERVER-SIDE - solo admin
// 1) Devi essere loggato
// 2) Admin rivalidato dal DB a ogni richiesta, NON fidarsi di $_SESSION['is_admin']
//    (se un altro admin ti toglie l'abilitato, la sessione vecchia non deve restare admin)
// 3) Rimosso fallback countAdmin==0 => tutti admin (pericoloso, come in configurazione.php)
// 4) CSRF verificato su ogni POST
// Nascondere il pulsante in configurazione.php da solo non basterebbe:
// chiunque potrebbe aprire azienda-config.php direttamente.
// =========================================================
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (empty($_SESSION['csrf_azienda'])) {
    $_SESSION['csrf_azienda'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_azienda'];
$tecnicoIdAzienda = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$isAdminAzienda = false;
try {
    if ($tecnicoIdAzienda > 0 && file_exists(__DIR__ . '/db.php')) {
        require __DIR__ . '/db.php';
        $stmtA = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
        $stmtA->execute([':id' => $tecnicoIdAzienda]);
        $rowA = $stmtA->fetch(PDO::FETCH_ASSOC);
        if ($rowA && (int)$rowA['abilitato'] === 1) {
            $isAdminAzienda = true;
        }
        $_SESSION['is_admin'] = $isAdminAzienda ? 1 : 0;
    }
} catch (Throwable $e) {}
if (!$isAdminAzienda) {
    http_response_code(403);
    echo '<div style="font-family:Arial,sans-serif;padding:24px;text-align:center;color:#842029;background:#f8d7da;border:1px solid #f5c2c7;border-radius:6px;max-width:520px;margin:40px auto;">🔒 Accesso negato<br><br>Solo l\'utente amministratore (tecnico con abilitato=1) puo configurare l\'azienda.</div>';
    exit;
}

define('JSON_FILE', __DIR__ . '/azienda.json');
define('LOGO_FILE', __DIR__ . '/logoNuovo.png');
define('LOGO_JSON_NAME', 'logoNuovo.png');

class AziendaConfig {
    public array $fields = [
        'ragione_sociale' => ['label' => 'Ragione Sociale', 'max' => 20, 'required' => true],
        'via'              => ['label' => 'Via', 'max' => 20, 'required' => true],
        'citta'            => ['label' => 'Città', 'max' => 20, 'required' => true],
        'cap'              => ['label' => 'CAP', 'max' => 5, 'pattern' => '^[0-9]{5}$', 'required' => false],
        'prov'             => ['label' => 'Prov.', 'max' => 3, 'required' => true],
        'piva'             => ['label' => 'P.IVA', 'max' => 13, 'required' => true],
        'email'            => ['label' => 'Email', 'type' => 'email', 'max' => 100, 'required' => true],
        'pec'              => ['label' => 'PEC', 'type' => 'email', 'max' => 100, 'required' => false],
        'sdi'              => ['label' => 'SDI', 'max' => 7, 'pattern' => '^[A-Z0-9]{7}$', 'required' => true],
        'regime'           => ['label' => 'Regime fiscale FatturaPA', 'max' => 4, 'pattern' => '^[A-Z0-9]{4}$', 'required' => false],
        'iban'             => ['label' => 'IBAN', 'max' => 30, 'pattern' => '^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,26}$', 'required' => false],
        'tel'              => ['label' => 'Tel', 'max' => 15, 'required' => false],
        'cell'             => ['label' => 'Cell', 'max' => 15, 'required' => false],
        'logo'             => ['label' => 'Logo', 'max' => 20, 'required' => false],
        // --- SMTP: invio mail ---
        'smtp_enabled'     => ['label' => 'SMTP Abilitato', 'type' => 'checkbox', 'required' => false],
        'smtp_host'        => ['label' => 'SMTP Host', 'max' => 100, 'required' => false, 'placeholder' => 'smtp.aruba.it / smtp.gmail.com'],
        'smtp_port'        => ['label' => 'SMTP Porta', 'max' => 5, 'required' => false, 'placeholder' => '587'],
        'smtp_secure'      => ['label' => 'SMTP Sicurezza', 'max' => 10, 'required' => false],
        'smtp_auth'        => ['label' => 'SMTP Autenticazione', 'type' => 'checkbox', 'required' => false],
        'smtp_user'        => ['label' => 'SMTP Utente', 'max' => 100, 'required' => false],
        'smtp_pass'        => ['label' => 'SMTP Password', 'max' => 200, 'required' => false, 'type' => 'password'],
        'smtp_from'        => ['label' => 'Email mittente SMTP', 'type' => 'email', 'max' => 100, 'required' => false],
        'smtp_from_name'   => ['label' => 'Nome mittente SMTP', 'max' => 100, 'required' => false],
    ];

    public function load(): array {
        if (!file_exists(JSON_FILE)) return [];
        $json = file_get_contents(JSON_FILE);
        $data = json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    public function save(array $data, array $files): array {
        $clean = [];
        $esistente = $this->load();
        foreach ($this->fields as $key => $meta) {
            // Checkbox: se non spuntata non arriva in POST -> 0
            if (($meta['type'] ?? '') === 'checkbox') {
                $clean[$key] = isset($data[$key]) && $data[$key] === '1' ? '1' : '0';
                continue;
            }
            // Password SMTP: se vuota mantieni quella vecchia, non sovrascrivere con vuoto
            if ($key === 'smtp_pass') {
                $val = trim($data[$key] ?? '');
                if ($val === '') {
                    $clean[$key] = $esistente['smtp_pass'] ?? '';
                } else {
                    $clean[$key] = mb_substr($val, 0, $meta['max']);
                }
                continue;
            }
            $val = trim($data[$key] ?? '');
            if ($key === 'sdi') $val = strtoupper($val);
            if ($key === 'regime') $val = strtoupper($val);
            if ($key === 'prov') $val = strtoupper($val);
            if ($key === 'cap') $val = preg_replace('/[^0-9]/', '', $val);
            if ($key === 'iban') $val = strtoupper(str_replace([' ', '-'], '', $val));
            if ($key === 'pec') $val = strtolower($val);
            if ($key === 'smtp_secure') $val = strtolower($val);
            if ($key !== 'logo') {
                $clean[$key] = mb_substr($val, 0, $meta['max']);
            }
        }
        // Default porta in base a sicurezza se vuota
        if (empty($clean['smtp_port'])) {
            $clean['smtp_port'] = $clean['smtp_secure'] === 'ssl' ? '465' : ($clean['smtp_secure'] === 'tls' ? '587' : '25');
        }
        // Se SMTP abilitato ma from vuoto, usa email azienda
        if (($clean['smtp_enabled'] ?? '0') === '1' && empty($clean['smtp_from'])) {
            $clean['smtp_from'] = $clean['email'] ?? '';
        }
        if (empty($clean['smtp_from_name'])) {
            $clean['smtp_from_name'] = $clean['ragione_sociale'] ?? '';
        }
        // Regime FatturaPA: se vuoto, default RF01 (regime ordinario)
        if (empty($clean['regime'])) {
            $clean['regime'] = 'RF01';
        }

        // Gestione upload logo PNG -> logoNuovo.png
        $uploadResult = $this->handleLogoUpload($files);
        if (isset($uploadResult['error'])) {
            return $uploadResult; // ritorna errore
        }
        // Se è stato caricato un nuovo logo, usa quello, altrimenti mantieni vecchio valore
        if ($uploadResult['uploaded']) {
            $clean['logo'] = LOGO_JSON_NAME;
        } else {
            // mantieni valore esistente dal JSON o dal campo hidden
            $existing = $this->load();
            $clean['logo'] = $existing['logo'] ?? ($data['logo_esistente'] ?? '');
        }

        $clean['updated_at'] = date('c');
        
        $tmp = JSON_FILE . '.tmp';
        $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            return ['error' => 'Errore scrittura file temporaneo'];
        }
        if (!rename($tmp, JSON_FILE)) {
            return ['error' => 'Errore rename JSON'];
        }
        return ['success' => true, 'data' => $clean];
    }

    private function handleLogoUpload(array $files): array {
        if (!isset($files['logo_file']) || $files['logo_file']['error'] === UPLOAD_ERR_NO_FILE) {
            return ['uploaded' => false];
        }

        $file = $files['logo_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['error' => 'Errore upload file: ' . $file['error'], 'uploaded' => false];
        }

        // Validazione estensione e MIME
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'png') {
            return ['error' => 'Il logo deve essere in formato PNG', 'uploaded' => false];
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        
        // Alcuni browser danno image/png, image/x-png
        if (!in_array($mime, ['image/png', 'image/x-png'])) {
            return ['error' => 'File non valido. Solo PNG ammessi (rilevato: '.$mime.')', 'uploaded' => false];
        }

        // Validazione dimensione max 2MB
        if ($file['size'] > 2 * 1024 * 1024) {
            return ['error' => 'File troppo grande. Max 2MB', 'uploaded' => false];
        }

        // Sposta con nome fisso logoNuovo.png nella stessa directory
        if (!move_uploaded_file($file['tmp_name'], LOGO_FILE)) {
            return ['error' => 'Impossibile salvare logoNuovo.png - verifica permessi cartella', 'uploaded' => false];
        }

        // Sicurezza: rendi leggibile
        chmod(LOGO_FILE, 0644);

        return ['uploaded' => true];
    }

    public function validate(array $data, array $files): array {
        $errors = [];
        foreach ($this->fields as $key => $meta) {
            if ($key === 'logo') continue; // gestito a parte
            $val = trim($data[$key] ?? '');
            if (($meta['required'] ?? false) && $val === '') {
                $errors[$key] = $meta['label'] . ' è obbligatorio';
                continue;
            }
            if ($val !== '' && isset($meta['max']) && mb_strlen($val) > $meta['max']) {
                $errors[$key] = $meta['label'] . " max {$meta['max']} caratteri";
            }
            if ($key === 'email' && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                $errors[$key] = 'Email non valida';
            }
            if ($key === 'sdi' && $val !== '' && !preg_match('/^[A-Z0-9]{7}$/', strtoupper($val))) {
                $errors[$key] = 'SDI 7 caratteri maiuscoli alfanumerici';
            }
            if ($key === 'regime' && $val !== '' && !preg_match('/^[A-Z0-9]{4}$/', strtoupper($val))) {
                $errors[$key] = 'Regime 4 caratteri maiuscoli alfanumerici (es. RF01)';
            }
            if ($key === 'piva' && $val !== '' && !preg_match('/^[0-9]{11,13}$/', $val)) {
                $errors[$key] = 'P.IVA non valida (11-13 cifre)';
            }
            if ($key === 'cap' && $val !== '' && !preg_match('/^[0-9]{5}$/', $val)) {
                $errors[$key] = 'CAP 5 cifre (es. 80045)';
            }
            if ($key === 'pec' && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                $errors[$key] = 'PEC non valida';
            }
            if ($key === 'iban' && $val !== '') {
                $ibanClean = strtoupper(str_replace([' ', '-'], '', $val));
                if (!preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,26}$/', $ibanClean) || mb_strlen($ibanClean) > 30) {
                    $errors[$key] = 'IBAN non valido (es. IT60X0542811101000000123456, max 30 caratteri, senza spazi)';
                }
            }
            if ($key === 'smtp_from' && $val !== '' && !filter_var($val, FILTER_VALIDATE_EMAIL)) {
                $errors[$key] = 'Email mittente SMTP non valida';
            }
            if ($key === 'smtp_port' && $val !== '' && (!ctype_digit($val) || (int)$val < 1 || (int)$val > 65535)) {
                $errors[$key] = 'Porta SMTP non valida (1-65535)';
            }
            if ($key === 'smtp_secure' && $val !== '' && !in_array(strtolower($val), ['none', 'tls', 'ssl'], true)) {
                $errors[$key] = 'Sicurezza SMTP: none, tls o ssl';
            }
        }
        // Se SMTP abilitato, host obbligatorio
        $smtpOn = isset($data['smtp_enabled']) && $data['smtp_enabled'] === '1';
        if ($smtpOn) {
            if (trim($data['smtp_host'] ?? '') === '') $errors['smtp_host'] = 'SMTP Host obbligatorio se SMTP abilitato';
            if (trim($data['smtp_from'] ?? '') === '' && trim($data['email'] ?? '') === '') $errors['smtp_from'] = 'Email mittente obbligatoria se SMTP abilitato';
            $authOn = isset($data['smtp_auth']) && $data['smtp_auth'] === '1';
            if ($authOn && trim($data['smtp_user'] ?? '') === '') $errors['smtp_user'] = 'SMTP Utente obbligatorio se autenticazione attiva';
        }
        // Validazione file se presente
        if (isset($files['logo_file']) && $files['logo_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $ext = strtolower(pathinfo($files['logo_file']['name'], PATHINFO_EXTENSION));
            if ($ext !== 'png') {
                $errors['logo'] = 'Solo file PNG ammessi';
            }
        }
        return $errors;
    }
}

$config = new AziendaConfig();
$message = '';
$errors = [];
$data = $config->load();
$logoExists = file_exists(LOGO_FILE);

// Messaggio test SMTP
$msgTestSmtp = '';
$errTestSmtp = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') === 'test_smtp') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errTestSmtp = 'Token CSRF non valido.';
    } else {
        // Usa i valori appena inviati, non quelli salvati, cosi testi prima di salvare
        // Se password vuota, usa quella salvata
        $cfgTest = $config->load();
        $smtpCfgTest = [
            'smtp_enabled' => $_POST['smtp_enabled'] ?? '0',
            'smtp_host' => trim($_POST['smtp_host'] ?? ''),
            'smtp_port' => trim($_POST['smtp_port'] ?? '587'),
            'smtp_secure' => strtolower(trim($_POST['smtp_secure'] ?? 'tls')),
            'smtp_auth' => $_POST['smtp_auth'] ?? '0',
            'smtp_user' => trim($_POST['smtp_user'] ?? ''),
            'smtp_pass' => trim($_POST['smtp_pass'] ?? '') !== '' ? trim($_POST['smtp_pass'] ?? '') : ($cfgTest['smtp_pass'] ?? ''),
            'smtp_from' => trim($_POST['smtp_from'] ?? '') !== '' ? trim($_POST['smtp_from'] ?? '') : trim($_POST['email'] ?? ''),
            'smtp_from_name' => trim($_POST['smtp_from_name'] ?? '') !== '' ? trim($_POST['smtp_from_name'] ?? '') : trim($_POST['ragione_sociale'] ?? ''),
        ];
        $destTest = trim($_POST['smtp_test_to'] ?? '');
        if ($destTest === '') $destTest = $smtpCfgTest['smtp_from'];
        if (!filter_var($destTest, FILTER_VALIDATE_EMAIL)) {
            $errTestSmtp = 'Email di test non valida.';
        } elseif ($smtpCfgTest['smtp_host'] === '') {
            $errTestSmtp = 'Inserisci SMTP Host prima di testare.';
        } else {
            require_once __DIR__ . '/mail_smtp.php';
            $res = inviaMailSmtp($smtpCfgTest, $destTest, 'Test SMTP - Softline', 'Questa e una mail di test SMTP da Gestionale Softline. Se la leggi, la configurazione funziona.');
            if ($res['ok']) $msgTestSmtp = 'Mail di test inviata a ' . htmlspecialchars($destTest) . ' - Controlla la casella (anche spam).';
            else $errTestSmtp = 'Test fallito: ' . $res['errore'];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['azione'] ?? '') !== 'test_smtp') {
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errors['_global'] = 'Token CSRF non valido. Ricarica la pagina.';
    } else {
        $errors = $config->validate($_POST, $_FILES);
    if (empty($errors)) {
        $result = $config->save($_POST, $_FILES);
        if (isset($result['error'])) {
            $errors['_global'] = $result['error'];
        } else {
            $message = 'Configurazione salvata! JSON aggiornato' . ($result['data']['logo'] === LOGO_JSON_NAME ? ' e logoNuovo.png caricato' : '');
            $data = $result['data'];
            $logoExists = file_exists(LOGO_FILE);
        }
    }
    } // chiude else CSRF
}

function old(string $k, array $data, array $post): string {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        return htmlspecialchars($post[$k] ?? '', ENT_QUOTES);
    }
    return htmlspecialchars($data[$k] ?? '', ENT_QUOTES);
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Configurazione Azienda</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
    body { 
        min-height: 100vh;
        background: #dbeafe; /* BLU CHIARO pagina */
        background-attachment: fixed;
        font-family: 'Inter', system-ui, sans-serif; 
    }
    .card-config { 
        border: none; 
        border-radius: 20px; 
        box-shadow: 0 20px 60px rgba(2,132,199,0.15), 0 10px 25px rgba(0,0,0,0.07); 
        overflow: hidden; 
        background: linear-gradient(to right, #e0f7ff 0%, #bae6fd 35%, #7dd3fc 70%, #e0f2fe 100%); /* CELESTE CHIARO sfumato sinistra -> destra */
        backdrop-filter: blur(4px); 
    }
    .header-config { background: linear-gradient(135deg, #0c4a6e 0%, #0284c7 100%); color: white; padding: 28px 32px; }
    .header-config h1 { font-size: 1.6rem; font-weight: 800; margin: 0; letter-spacing: -0.02em; }
    .header-config p { opacity: .85; margin: 6px 0 0; font-size: .9rem; }
    .form-label { font-weight: 600; font-size: .82rem; text-transform: uppercase; letter-spacing: .05em; color: #0369a1; }
    .form-control { border-radius: 12px; padding: 11px 15px; border: 1.5px solid #e0f2fe; background: #f8fdff; }
    .form-control:focus { box-shadow: 0 0 0 4px rgba(2,132,199,0.12); border-color: #0ea5e9; background: white; }
    .logo-drop { border: 2px dashed #7dd3fc; border-radius: 14px; background: #f0f9ff; padding: 20px; text-align: center; transition: all .2s; cursor: pointer; }
    .logo-drop:hover { border-color: #0284c7; background: #e0f2fe; }
    .logo-drop.dragover { background: #bae6fd; border-color: #0284c7; }
    .json-preview { background: #0c4a6e; color: #e0f2fe; border-radius: 14px; font-family: 'JetBrains Mono', monospace; font-size: .82rem; }
    .logo-preview { max-height: 80px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
</style>
</head>
<body>
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="card card-config">
                <div class="header-config d-flex justify-content-between align-items-center">
                    <div>
                        <h1><i class="bi bi-building-gear me-2"></i> Configurazione Azienda</h1>
                                            </div>
                    <div class="text-end">
                        <span class="badge bg-white text-dark rounded-pill px-3 py-2 shadow-sm">
                            <i class="bi bi-circle-fill text-success me-1" style="font-size:.6rem"></i>
                            <?= file_exists(JSON_FILE) ? 'JSON presente' : 'Nuova configurazione' ?>
                        </span>
                        <?php if ($logoExists): ?>
                            <div class="mt-2"><img src="logoNuovo.png?<?= filemtime(LOGO_FILE) ?>" class="logo-preview bg-white p-1" alt="logo"></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card-body p-4 p-md-5">
                    <?php if ($message): ?>
                        <div class="alert alert-success border-0 shadow-sm d-flex align-items-center" style="background:#f0fdf4; color:#166534"><i class="bi bi-check-circle-fill me-2 fs-5"></i><?= htmlspecialchars($message) ?></div>
                    <?php endif; ?>
                    <?php if (isset($errors['_global'])): ?>
                        <div class="alert alert-danger"><?= htmlspecialchars($errors['_global']) ?></div>
                    <?php endif; ?>
                    <?php if ($msgTestSmtp): ?><div class="alert alert-success border-0 shadow-sm"><?= $msgTestSmtp ?></div><?php endif; ?>
                    <?php if ($errTestSmtp): ?><div class="alert alert-danger"><?= htmlspecialchars($errTestSmtp) ?></div><?php endif; ?>

                    <form method="POST" enctype="multipart/form-data" novalidate id="aziendaForm">
                        <input type="hidden" name="logo_esistente" value="<?= htmlspecialchars($data['logo'] ?? '') ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="row g-4">
                            <div class="col-md-12">
                                <label class="form-label">Ragione Sociale *</label>
                                <input type="text" name="ragione_sociale" maxlength="20" class="form-control <?= isset($errors['ragione_sociale']) ? 'is-invalid' : '' ?>" value="<?= old('ragione_sociale', $data, $_POST) ?>" required>
                                <div class="invalid-feedback"><?= $errors['ragione_sociale'] ?? '' ?></div>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label">Via *</label>
                                <input type="text" name="via" maxlength="20" class="form-control <?= isset($errors['via']) ? 'is-invalid' : '' ?>" value="<?= old('via', $data, $_POST) ?>" required>
                                <div class="invalid-feedback"><?= $errors['via'] ?? '' ?></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Città *</label>
                                <input type="text" name="citta" maxlength="20" class="form-control <?= isset($errors['citta']) ? 'is-invalid' : '' ?>" value="<?= old('citta', $data, $_POST) ?>" required>
                                <div class="invalid-feedback"><?= $errors['citta'] ?? '' ?></div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">CAP</label>
                                <input type="text" name="cap" maxlength="5" pattern="[0-9]{5}" inputmode="numeric" class="form-control <?= isset($errors['cap']) ? 'is-invalid' : '' ?>" value="<?= old('cap', $data, $_POST) ?>" placeholder="80045">
                                <div class="invalid-feedback"><?= $errors['cap'] ?? '' ?></div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Prov. *</label>
                                <input type="text" name="prov" maxlength="3" class="form-control text-uppercase <?= isset($errors['prov']) ? 'is-invalid' : '' ?>" value="<?= old('prov', $data, $_POST) ?>" placeholder="MI" required>
                                <div class="invalid-feedback"><?= $errors['prov'] ?? '' ?></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">P.IVA *</label>
                                <input type="text" name="piva" maxlength="13" class="form-control <?= isset($errors['piva']) ? 'is-invalid' : '' ?>" value="<?= old('piva', $data, $_POST) ?>" required>
                                <div class="invalid-feedback"><?= $errors['piva'] ?? '' ?></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">SDI *</label>
                                <input type="text" name="sdi" maxlength="7" pattern="[A-Z0-9]{7}" class="form-control text-uppercase <?= isset($errors['sdi']) ? 'is-invalid' : '' ?>" value="<?= old('sdi', $data, $_POST) ?>" placeholder="KRRH6B9" required style="letter-spacing:.1em">
                                <div class="invalid-feedback"><?= $errors['sdi'] ?? '' ?></div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label text-nowrap" style="white-space:nowrap;letter-spacing:0">Regime fiscale FatturaPA</label>
                                <input type="text" name="regime" maxlength="4" pattern="[A-Z0-9]{4}" class="form-control text-uppercase <?= isset($errors['regime']) ? 'is-invalid' : '' ?>" value="<?= old('regime', $data, $_POST) ?>" placeholder="RF01" style="letter-spacing:.1em">
                                <div class="invalid-feedback"><?= $errors['regime'] ?? '' ?></div>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label">IBAN</label>
                                <input type="text" name="iban" maxlength="30" class="form-control text-uppercase <?= isset($errors['iban']) ? 'is-invalid' : '' ?>" value="<?= old('iban', $data, $_POST) ?>" placeholder="IT60X0542811101000000123456" style="letter-spacing:.05em">
                                <div class="invalid-feedback"><?= $errors['iban'] ?? '' ?></div>
                                <small class="text-muted">Max 30 caratteri, senza spazi. Verrà salvato maiuscolo e senza spazi.</small>
                            </div>
                            <div class="col-md-12">
                                <label class="form-label">Email *</label>
                                <input type="email" name="email" class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>" value="<?= old('email', $data, $_POST) ?>" required>
                                <div class="invalid-feedback"><?= $errors['email'] ?? '' ?></div>
                            </div>
                            <div class="col-md-12">
                                <label class="form-label">PEC</label>
                                <input type="email" name="pec" maxlength="100" class="form-control <?= isset($errors['pec']) ? 'is-invalid' : '' ?>" value="<?= old('pec', $data, $_POST) ?>" placeholder="azienda@pec.it">
                                <div class="invalid-feedback"><?= $errors['pec'] ?? '' ?></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Tel</label>
                                <input type="tel" name="tel" maxlength="15" class="form-control" value="<?= old('tel', $data, $_POST) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Cell</label>
                                <input type="tel" name="cell" maxlength="15" class="form-control" value="<?= old('cell', $data, $_POST) ?>">
                            </div>

                            <!-- ============ SMTP - INVIO MAIL ============ -->
                            <div class="col-12 mt-3">
                                <div style="background:#f0f9ff;border:1.5px solid #bae6fd;border-radius:14px;padding:18px">
                                    <h5 style="color:#0c4a6e;font-weight:800;margin:0 0 4px"><i class="bi bi-envelope-at"></i> Invio Mail via SMTP</h5>
                                    <p class="small text-muted mb-3">Configura il server per inviare mail dal gestionale (es. preventivi, promemoria). Se disabilitato, il gestionale non invia mail.</p>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input type="checkbox" name="smtp_enabled" value="1" id="smtp_enabled" class="form-check-input" <?= (($_POST['smtp_enabled'] ?? $data['smtp_enabled'] ?? '0') === '1') ? 'checked' : '' ?>>
                                                <label class="form-check-label" for="smtp_enabled"><b>Abilita invio mail SMTP</b></label>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="form-check form-switch">
                                                <input type="checkbox" name="smtp_auth" value="1" id="smtp_auth" class="form-check-input" <?= (($_POST['smtp_auth'] ?? $data['smtp_auth'] ?? '1') === '1') ? 'checked' : '' ?>>
                                                <label class="form-check-label" for="smtp_auth"><b>Richiedi autenticazione</b></label>
                                            </div>
                                        </div>
                                        <div class="col-md-8 smtp-field">
                                            <label class="form-label">SMTP Host *</label>
                                            <input type="text" name="smtp_host" maxlength="100" class="form-control <?= isset($errors['smtp_host']) ? 'is-invalid' : '' ?>" value="<?= old('smtp_host', $data, $_POST) ?>" placeholder="smtp.aruba.it">
                                            <div class="invalid-feedback"><?= $errors['smtp_host'] ?? '' ?></div>
                                            <small class="text-muted">Es. Aruba: smtp.aruba.it - Gmail: smtp.gmail.com - Outlook: smtp.office365.com</small>
                                        </div>
                                        <div class="col-md-4 smtp-field">
                                            <label class="form-label">Porta</label>
                                            <input type="number" name="smtp_port" id="smtp_port" min="1" max="65535" class="form-control <?= isset($errors['smtp_port']) ? 'is-invalid' : '' ?>" value="<?= old('smtp_port', $data, $_POST) ?: '587' ?>" placeholder="587">
                                            <div class="invalid-feedback"><?= $errors['smtp_port'] ?? '' ?></div>
                                        </div>
                                        <div class="col-md-4 smtp-field">
                                            <label class="form-label">Sicurezza</label>
                                            <select name="smtp_secure" id="smtp_secure" class="form-select">
                                                <?php $secSel = $_POST['smtp_secure'] ?? $data['smtp_secure'] ?? 'tls'; ?>
                                                <option value="tls" <?= $secSel==='tls' ? 'selected' : '' ?>>TLS (STARTTLS - 587)</option>
                                                <option value="ssl" <?= $secSel==='ssl' ? 'selected' : '' ?>>SSL (465)</option>
                                                <option value="none" <?= $secSel==='none' ? 'selected' : '' ?>>Nessuna (25)</option>
                                            </select>
                                        </div>
                                        <div class="col-md-4 smtp-field">
                                            <label class="form-label">SMTP Utente</label>
                                            <input type="text" name="smtp_user" maxlength="100" autocomplete="off" class="form-control <?= isset($errors['smtp_user']) ? 'is-invalid' : '' ?>" value="<?= old('smtp_user', $data, $_POST) ?>" placeholder="nome@azienda.it">
                                            <div class="invalid-feedback"><?= $errors['smtp_user'] ?? '' ?></div>
                                        </div>
                                        <div class="col-md-4 smtp-field">
                                            <label class="form-label">SMTP Password <?= !empty($data['smtp_pass']) ? '<small class="text-success">(già salvata - lascia vuota per mantenerla)</small>' : '' ?></label>
                                            <div class="input-group">
                                                <input type="password" name="smtp_pass" id="smtp_pass" maxlength="200" autocomplete="new-password" class="form-control" value="" placeholder="<?= !empty($data['smtp_pass']) ? '••••••••' : 'Password SMTP' ?>">
                                                <button type="button" class="btn btn-outline-secondary" onclick="var i=document.getElementById('smtp_pass'); i.type = i.type==='password' ? 'text' : 'password'; this.textContent = i.type==='text' ? 'Nascondi' : 'Mostra'">Mostra</button>
                                            </div>
                                        </div>
                                        <div class="col-md-6 smtp-field">
                                            <label class="form-label">Email mittente</label>
                                            <input type="email" name="smtp_from" maxlength="100" class="form-control <?= isset($errors['smtp_from']) ? 'is-invalid' : '' ?>" value="<?= old('smtp_from', $data, $_POST) ?>" placeholder="noreply@azienda.it">
                                            <div class="invalid-feedback"><?= $errors['smtp_from'] ?? '' ?></div>
                                            <small class="text-muted">Se vuota usa Email azienda.</small>
                                        </div>
                                        <div class="col-md-6 smtp-field">
                                            <label class="form-label">Nome mittente</label>
                                            <input type="text" name="smtp_from_name" maxlength="100" class="form-control" value="<?= old('smtp_from_name', $data, $_POST) ?>" placeholder="Softline Srl">
                                            <small class="text-muted">Se vuoto usa Ragione Sociale.</small>
                                        </div>
                                        <div class="col-12">
                                            <div class="d-flex gap-2 flex-wrap align-items-end">
                                                <div style="flex:1;min-width:240px">
                                                    <label class="form-label">Email di test</label>
                                                    <input type="email" name="smtp_test_to" class="form-control" value="<?= htmlspecialchars($_POST['smtp_test_to'] ?? $data['smtp_from'] ?? $data['email'] ?? '') ?>" placeholder="tua@email.it">
                                                </div>
                                                <button type="submit" name="azione" value="test_smtp" class="btn btn-outline-primary"><i class="bi bi-send"></i> Invia mail di test</button>
                                            </div>
                                            <small class="text-muted">Il test usa i valori appena scritti, senza dover prima salvare. Se la password è vuota, usa quella già salvata.</small>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12">
                                <label class="form-label">Logo Aziendale (PNG)</label>
                                <div class="logo-drop" id="dropZone">
                                    <i class="bi bi-cloud-arrow-up fs-2 text-primary"></i>
                                    <p class="mb-2 mt-2 fw-semibold">Trascina qui il logo PNG o clicca per sceglierlo</p>
                                    <small class="text-muted d-block mb-3">Verrà salvato come <code>logoNuovo.png</code> nella stessa cartella (max 2MB)</small>
                                    <input type="file" name="logo_file" id="logo_file" accept=".png,image/png" class="d-none">
                                    <button type="button" class="btn btn-outline-primary rounded-pill px-4" onclick="document.getElementById('logo_file').click()"><i class="bi bi-folder2-open me-2"></i>Scegli PNG dal disco</button>
                                    <div id="fileName" class="mt-3 small fw-bold text-primary"></div>
                                    <?php if ($logoExists): ?>
                                        <div class="mt-3 p-2 bg-white rounded-3 d-inline-block">
                                            <small class="text-muted">Attuale:</small><br>
                                            <img src="logoNuovo.png?<?= filemtime(LOGO_FILE) ?>" style="max-height:60px" class="mt-1">
                                            <div><small class="text-success"><i class="bi bi-check-circle"></i> logoNuovo.png presente</small></div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <?php if (isset($errors['logo'])): ?><div class="text-danger small mt-2"><?= $errors['logo'] ?></div><?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-5">
                            <button type="submit" class="btn btn-primary px-4 py-2 rounded-pill shadow-sm" style="background:#0284c7; border-color:#0284c7"><i class="bi bi-floppy me-2"></i>Salva configurazione</button>
                            <a href="?reset=1" class="btn btn-outline-secondary px-4 py-2 rounded-pill">Pulisci</a>
                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>
</div>
<script>
const dropZone = document.getElementById('dropZone');
const fileInput = document.getElementById('logo_file');
const fileName = document.getElementById('fileName');

fileInput.addEventListener('change', e => {
    if (e.target.files[0]) {
        const f = e.target.files[0];
        if (f.type !== 'image/png') { alert('Solo PNG ammessi'); e.target.value=''; return; }
        fileName.textContent = '✓ Selezionato: ' + f.name + ' (' + (f.size/1024).toFixed(1) + ' KB)';
    }
});

['dragenter','dragover'].forEach(ev=>{
    dropZone.addEventListener(ev, e=>{ e.preventDefault(); dropZone.classList.add('dragover'); });
});
['dragleave','drop'].forEach(ev=>{
    dropZone.addEventListener(ev, e=>{ e.preventDefault(); dropZone.classList.remove('dragover'); });
});
dropZone.addEventListener('drop', e=>{
    const files = e.dataTransfer.files;
    if (files[0] && files[0].type === 'image/png') {
        fileInput.files = files;
        fileName.textContent = '✓ Selezionato: ' + files[0].name;
    } else {
        alert('Solo file PNG');
    }
});

// SMTP: mostra/nascondi campi e auto porta
(function(){
  var chk = document.getElementById('smtp_enabled');
  var sec = document.getElementById('smtp_secure');
  var port = document.getElementById('smtp_port');
  function aggiorna(){
    var on = chk && chk.checked;
    document.querySelectorAll('.smtp-field').forEach(function(el){ el.style.opacity = on ? '1' : '.45'; el.style.pointerEvents = on ? 'auto' : 'none'; });
  }
  if (chk) chk.addEventListener('change', aggiorna);
  if (sec && port) sec.addEventListener('change', function(){
    if (sec.value === 'ssl') port.value = '465';
    else if (sec.value === 'tls') port.value = '587';
    else port.value = '25';
  });
  aggiorna();
})();
document.querySelectorAll('input[maxlength]').forEach(inp=>{
    inp.addEventListener('input',()=>{
        if(['sdi','prov','iban'].includes(inp.name)) inp.value = inp.value.toUpperCase();
        if(inp.name==='pec') inp.value = inp.value.toLowerCase();
        if(inp.name==='cap') inp.value = inp.value.replace(/[^0-9]/g,'').slice(0,5);
    });
});
</script>
</body>
</html>

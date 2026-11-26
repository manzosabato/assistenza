<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/db.php';

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$isAdmin = (int)($_SESSION['is_admin'] ?? 0) === 1;
$tecnicoIdLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoNomeLoggato = $_SESSION['tecnico_nome'] ?? 'N/A';

if (!$isAdmin) {
    try {
        $stmt = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
        $stmt->execute([':id' => $tecnicoIdLoggato]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && (int)$row['abilitato'] === 1) {
            $isAdmin = true;
            $_SESSION['is_admin'] = 1;
        }
    } catch (Exception $e) {}
}

if (!$isAdmin) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Accesso negato - Solo Admin</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet"></head>
    <body class="bg-light d-flex align-items-center justify-content-center" style="min-height:100vh">
        <div class="card p-5 text-center shadow" style="max-width:480px;">
            <div class="display-4 text-danger mb-3">⛔</div>
            <h4 class="text-danger fw-bold">Accesso negato - Solo Amministratore</h4>
            <p class="mt-3">La gestione dei <strong>permessi per ogni utente</strong> è riservata solo all'<strong>amministratore</strong>.</p>
            <p class="small text-muted">Utente loggato: <?= htmlspecialchars($tecnicoNomeLoggato) ?> (ID: <?= $tecnicoIdLoggato ?>)</p>
            <div class="alert alert-warning small mt-3">Per diventare amministratore, imposta <code>abilitato=1</code> nella tabella <code>tecnici</code>.</div>
            <a href="calendario.php" class="btn btn-primary mt-3">Torna alla Dashboard</a>
        </div>
    </body></html>
    <?php
    exit;
}

function getVociComplete(): array {
    return [
        'calendario.php' => ['Dashboard / Calendario', 'bi-calendar-event', 'Dashboard principale', 'Principale'],
        'dashboard.php' => ['Interventi', 'bi-card-list', 'Lista interventi', 'Principale'],
        'clienti.php' => ['Clienti', 'bi-people', 'Anagrafica clienti', 'Principale'],
        'form_asset.php' => ['Asset', 'bi-hdd-stack', 'Gestione asset', 'Principale'],
        'ARTICOLI.php' => ['Gestione Articoli', 'bi-box-seam', 'Magazzino articoli', 'Principale'],
        'chatbox.php' => ['AI Assistente', 'bi-lightbulb', 'Assistente AI', 'Principale'],
        'Report_Dashboard.php' => ['📈 Dashboard Analitica', 'bi-bar-chart-line', 'Report analitico', 'Report'],
        'Report_Grafici.php' => ['📊 Dashboard Grafica', 'bi-graph-up', 'Grafici', 'Report'],
        'esporta_excel.php' => ['📊 Dashboard Grafica (alias)', 'bi-graph-up', 'Alias per export', 'Report'],
        'Report_Avanzato.php' => ['🔎 Filtro Avanzato', 'bi-search', 'Report filtro avanzato', 'Report'],
        'Report_asset_interventi.php' => ['🔎 Report Asset', 'bi-search', 'Report asset interventi', 'Report'],
        'PrevisioneClienteService.php' => ['🔮 Previsionale', 'bi-graph-up-arrow', 'Previsione clienti', 'Report'],
        'configurazione.php' => ['⚙️ Configura Tabelle', 'bi-tools', 'Tabelle di base', 'Utility'],
        'gestione_db.php' => ['💾 Gestione Database', 'bi-database', 'Backup e gestione DB', 'Utility'],
        'gestione_menu_mobile.php' => ['📱 Gestione Menu Mobile', 'bi-phone', 'Gestione mobile per utente (admin)', 'Utility'],
        'gestione_menu_desktop.php' => ['🖥️ Gestione Menu Desktop', 'bi-laptop', 'Gestione desktop per utente (admin)', 'Utility'],
        'gestione_menu.php' => ['👥 Gestione Permessi Utenti', 'bi-people-gear', 'Questa pagina - SOLO ADMIN', 'Utility'],
        'manuale.html' => ['📖 Manuale Operativo', 'bi-book', 'Guida utente', 'Utility'],
    ];
}

function getDefaultMobileConfig(): array {
    $file = __DIR__ . '/menu_mobile_config.json';
    if (!file_exists($file)) {
        return [
            'calendario.php' => true, 'dashboard.php' => true, 'clienti.php' => true,
            'form_asset.php' => false, 'ARTICOLI.php' => false, 'chatbox.php' => true,
            'Report_Dashboard.php' => false, 'esporta_excel.php' => false, 'Report_Grafici.php' => false,
            'Report_Avanzato.php' => false, 'Report_asset_interventi.php' => false,
            'configurazione.php' => false, 'gestione_db.php' => true,
            'gestione_menu_mobile.php' => false, 'gestione_menu.php' => false,
            'PrevisioneClienteService.php' => true, 'manuale.html' => true,
        ];
    }
    $json = @file_get_contents($file);
    $data = @json_decode($json, true);
    if (!is_array($data)) return [];
    return $data;
}

function getDefaultDesktopConfig(): array {
    return [
        'calendario.php' => true, 'dashboard.php' => true, 'clienti.php' => true,
        'form_asset.php' => true, 'ARTICOLI.php' => true, 'chatbox.php' => true,
        'Report_Dashboard.php' => true, 'esporta_excel.php' => true, 'Report_Grafici.php' => true,
        'Report_Avanzato.php' => true, 'Report_asset_interventi.php' => true,
        'configurazione.php' => true, 'gestione_db.php' => true,
        'gestione_menu_mobile.php' => true, 'gestione_menu.php' => true,
        'gestione_menu_desktop.php' => true, 'PrevisioneClienteService.php' => true,
        'manuale.html' => true,
    ];
}

function caricaPermessiUtente(PDO $pdo, int $tecnicoId): array {
    try {
        $stmt = $pdo->prepare("SELECT voce, abilitato_mobile, abilitato_desktop FROM menu_permessi WHERE tecnico_id = :tid");
        $stmt->execute([':tid' => $tecnicoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = [];
        foreach ($rows as $r) {
            $result[$r['voce']] = [
                'mobile' => (int)$r['abilitato_mobile'] === 1,
                'desktop' => (int)$r['abilitato_desktop'] === 1,
            ];
        }
        return $result;
    } catch (Exception $e) {
        return [];
    }
}

function salvaPermessiUtente(PDO $pdo, int $tecnicoId, array $permessi): bool {
    try {
        $pdo->beginTransaction();
        $del = $pdo->prepare("DELETE FROM menu_permessi WHERE tecnico_id = :tid");
        $del->execute([':tid' => $tecnicoId]);
        $ins = $pdo->prepare("INSERT INTO menu_permessi (tecnico_id, voce, abilitato_mobile, abilitato_desktop) VALUES (:tid, :voce, :mob, :desk)");
        foreach ($permessi as $voce => $vals) {
            $ins->execute([
                ':tid' => $tecnicoId,
                ':voce' => $voce,
                ':mob' => $vals['mobile'] ? 1 : 0,
                ':desk' => $vals['desktop'] ? 1 : 0,
            ]);
        }
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        try { $pdo->rollBack(); } catch (Exception $ex) {}
        error_log("Salva permessi utente $tecnicoId: " . $e->getMessage());
        return false;
    }
}

$tecnici = [];
try {
    $q = $pdo->query("SELECT id, nome, email, avvio, abilitato FROM tecnici ORDER BY nome ASC");
    $tecnici = $q->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $tecnici = [];
}

$tecnicoSelezionatoId = 0;
if (isset($_GET['tecnico_id'])) $tecnicoSelezionatoId = (int)$_GET['tecnico_id'];
elseif (isset($_POST['tecnico_id'])) $tecnicoSelezionatoId = (int)$_POST['tecnico_id'];
else $tecnicoSelezionatoId = !empty($tecnici) ? (int)$tecnici[0]['id'] : 0;

$tecnicoSelezionato = null;
foreach ($tecnici as $t) {
    if ((int)$t['id'] === $tecnicoSelezionatoId) { $tecnicoSelezionato = $t; break; }
}

$msg = '';
$msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['salva_permessi'])) {
    $tid = (int)($_POST['tecnico_id'] ?? 0);
    if ($tid > 0) {
        $voci = getVociComplete();
        $nuoviPermessi = [];
        foreach ($voci as $file => $info) {
            $mob = isset($_POST['mobile'][$file]) && $_POST['mobile'][$file] === '1';
            $desk = isset($_POST['desktop'][$file]) && $_POST['desktop'][$file] === '1';
            $nuoviPermessi[$file] = ['mobile' => $mob, 'desktop' => $desk];
        }
        if (salvaPermessiUtente($pdo, $tid, $nuoviPermessi)) {
            $msg = "✅ Permessi salvati per utente: " . ($tecnicoSelezionato['nome'] ?? $tid) . ". L'utente vedrà le modifiche al prossimo login/refresh.";
            $msgType = 'success';
            if (isset($_POST['avvio']) && $tecnicoSelezionato) {
                $avvioNew = trim($_POST['avvio'] ?? '');
                if (preg_match('/^[a-zA-Z0-9_-]+\.(php|html)$/', $avvioNew) || $avvioNew === '') {
                    try {
                        $upd = $pdo->prepare("UPDATE tecnici SET avvio = :avvio WHERE id = :id");
                        $upd->execute([':avvio' => $avvioNew, ':id' => $tid]);
                        if ($tid === $tecnicoIdLoggato) {
                            $_SESSION['tecnico_avvio'] = $avvioNew;
                        }
                    } catch (Exception $e) {}
                }
            }
        } else {
            $msg = "❌ Errore durante il salvataggio permessi.";
            $msgType = 'danger';
        }
    }
}

$permessiUtente = [];
$permessiGlobaliMobile = getDefaultMobileConfig();
$defaultDesktop = getDefaultDesktopConfig();
$hasPermessiSalvati = false;

if ($tecnicoSelezionatoId > 0) {
    $permessiUtente = caricaPermessiUtente($pdo, $tecnicoSelezionatoId);
    $hasPermessiSalvati = !empty($permessiUtente);
}

function getPermessoMobile(string $voce, array $permessiUtente, array $globalMobile): bool {
    if (isset($permessiUtente[$voce])) return $permessiUtente[$voce]['mobile'];
    if (isset($globalMobile[$voce])) return (bool)$globalMobile[$voce];
    $def = getDefaultMobileConfig();
    return $def[$voce] ?? true;
}
function getPermessoDesktop(string $voce, array $permessiUtente, array $defaultDesktop): bool {
    if (isset($permessiUtente[$voce])) return $permessiUtente[$voce]['desktop'];
    return $defaultDesktop[$voce] ?? true;
}

$vociComplete = getVociComplete();
$perCategoria = [];
foreach ($vociComplete as $file => $info) {
    $cat = $info[3] ?? 'Altro';
    $perCategoria[$cat][$file] = $info;
}

function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestione Permessi per Utente - SOLO ADMIN</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{background:#f4f6f9; font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif}
.card-soft{border:none; border-radius:16px; box-shadow:0 4px 20px rgba(13,59,102,.06)}
.header-soft{background:linear-gradient(90deg,#0d3b66,#1d4e89); color:#fff; border-radius:16px 16px 0 0}
.voce-row{transition:all .15s ease; border:1px solid #e9eef5; border-radius:12px; padding:12px 14px; background:#fff; margin-bottom:10px}
.voce-row:hover{border-color:#b0d4f1; background:#f7faff; transform:translateY(-1px); box-shadow:0 4px 12px rgba(13,59,102,.06)}
.tecnico-card{cursor:pointer; transition:all .15s; border:2px solid #e9eef5}
.tecnico-card:hover{border-color:#0d3b66; transform:translateY(-1px)}
.tecnico-card.active{border-color:#0d3b66; background:#e3f2fd}
</style>
</head>
<body>
<div class="container-fluid p-3 p-lg-4" style="max-width:1200px; margin:0 auto;">

    <div class="card card-soft mb-4">
        <div class="card-body header-soft p-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                <div>
                    <h4 class="fw-bold mb-1"><i class="bi bi-people-gear me-2"></i>Gestione Permessi per Ogni Utente <span class="badge bg-warning text-dark ms-2">SOLO ADMIN</span></h4>
                    <p class="mb-0 opacity-75 small">Configura quali voci di menu ogni tecnico può vedere su <strong>📱 Mobile</strong> e <strong>🖥️ Desktop</strong>. Solo l'amministratore può gestire i permessi.</p>
                    <div class="mt-2 small opacity-75">Admin loggato: <strong><?= esc($tecnicoNomeLoggato) ?></strong> (ID: <?= $tecnicoIdLoggato ?>)</div>
                </div>
                <span class="badge bg-white text-primary rounded-pill px-3 py-2">© Softline Cloud srl</span>
            </div>
        </div>
    </div>

    <?php if ($msg): ?>
    <div class="alert alert-<?= $msgType ?> alert-dismissible fade show rounded-3" role="alert">
        <?= esc($msg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3"><div class="card card-soft h-100"><div class="card-body text-center p-3"><div class="display-6 text-primary fw-bold"><?= count($tecnici) ?></div><div class="small text-muted">Tecnici totali</div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card card-soft h-100"><div class="card-body text-center p-3"><div class="display-6 text-dark fw-bold"><?= count($vociComplete) ?></div><div class="small text-muted">Voci menu</div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card card-soft h-100"><div class="card-body text-center p-3"><div class="display-6 <?= $hasPermessiSalvati ? 'text-success' : 'text-warning' ?> fw-bold"><i class="bi bi-<?= $hasPermessiSalvati ? 'check-circle' : 'exclamation-circle' ?>"></i></div><div class="small text-muted"><?= $hasPermessiSalvati ? 'Permessi personalizzati' : 'Usa default globale' ?></div><div class="small" style="font-size:10px;"><?= esc($tecnicoSelezionato['nome'] ?? '') ?></div></div></div></div>
        <div class="col-6 col-lg-3"><div class="card card-soft h-100"><div class="card-body text-center p-3"><div class="small fw-bold text-dark">Avvio attuale</div><div class="mt-1"><span class="badge bg-primary"><?= esc($tecnicoSelezionato['avvio'] ?? 'calendario.php') ?></span></div><div class="small text-muted mt-1" style="font-size:10px;">Campo avvio DB</div></div></div></div>
    </div>

    <div class="card card-soft mb-4">
        <div class="card-header bg-white border-0 py-3"><h6 class="mb-0 fw-bold"><i class="bi bi-person-lines-fill me-2 text-primary"></i>Seleziona Tecnico da Configurare (solo admin può modificare)</h6></div>
        <div class="card-body p-3">
            <div class="row g-2">
                <?php foreach ($tecnici as $t): 
                    $isSelected = (int)$t['id'] === $tecnicoSelezionatoId;
                    $permCount = count(caricaPermessiUtente($pdo, (int)$t['id']));
                ?>
                <div class="col-12 col-sm-6 col-lg-4 col-xl-3">
                    <a href="?tecnico_id=<?= (int)$t['id'] ?>" class="text-decoration-none">
                        <div class="card tecnico-card p-3 h-100 <?= $isSelected ? 'active' : '' ?>">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <div class="fw-bold" style="font-size:14px;"><?= esc($t['nome']) ?></div>
                                    <div class="small text-muted" style="font-size:11px;"><?= esc($t['email'] ?? '') ?></div>
                                    <div class="mt-1"><span class="badge bg-light text-dark" style="font-size:10px;">Avvio: <?= esc($t['avvio'] ?? 'calendario.php') ?></span></div>
                                </div>
                                <div class="text-end">
                                    <?php if ((int)$t['abilitato'] === 1): ?><span class="badge bg-warning text-dark" style="font-size:9px;">Admin</span><br><?php endif; ?>
                                    <span class="badge <?= $permCount>0 ? 'bg-success' : 'bg-secondary' ?>" style="font-size:9px;"><?= $permCount>0 ? $permCount.' voci' : 'default' ?></span>
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <?php if ($tecnicoSelezionato): ?>
    <form method="POST" id="form-menu">
        <input type="hidden" name="tecnico_id" value="<?= (int)$tecnicoSelezionato['id'] ?>">
        <div class="card card-soft mb-4">
            <div class="card-header bg-white border-0 py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h6 class="mb-0 fw-bold"><i class="bi bi-gear me-2 text-primary"></i>Permessi per: <span class="text-primary"><?= esc($tecnicoSelezionato['nome']) ?></span> <span class="badge bg-warning text-dark ms-2">SOLO ADMIN</span></h6>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-outline-success btn-sm rounded-3" onclick="selezionaTutto(true,true)">Tutto abilitato</button>
                    <button type="button" class="btn btn-outline-warning btn-sm rounded-3" onclick="selezionaEssenziali()">Solo essenziali</button>
                    <button type="button" class="btn btn-outline-danger btn-sm rounded-3" onclick="selezionaTutto(false,false)">Disabilita tutto</button>
                </div>
            </div>
            <div class="card-body p-3">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label fw-bold small">Pagina di avvio (campo avvio DB)</label>
                        <select name="avvio" class="form-select form-select-sm">
                            <?php foreach ($vociComplete as $file => $info): ?>
                            <option value="<?= esc($file) ?>" <?= ($tecnicoSelezionato['avvio'] ?? 'calendario.php') === $file ? 'selected' : '' ?>><?= esc($info[0]) ?> (<?= esc($file) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <div class="small text-muted mt-1" style="font-size:11px;">All'accesso il tecnico partirà da questa pagina</div>
                    </div>
                    <div class="col-md-6">
                        <div class="alert alert-info py-2 small rounded-3 mb-0">
                            <i class="bi bi-info-circle me-1"></i> <strong>Legenda permessi (solo admin gestisce):</strong><br>
                            <span class="badge bg-success" style="font-size:10px;">📱 Mobile</span> = visibile su smartphone<br>
                            <span class="badge bg-primary" style="font-size:10px;">🖥️ Desktop</span> = visibile su PC<br>
                            Se disabiliti entrambi, la voce è nascosta per quell'utente.
                        </div>
                    </div>
                </div>

                <?php foreach ($perCategoria as $categoria => $vociCat): ?>
                <div class="mt-4">
                    <h6 class="fw-bold text-uppercase small" style="color:#0d3b66; letter-spacing:.5px;"><i class="bi bi-folder me-1"></i><?= esc($categoria) ?> <span class="badge bg-light text-dark ms-2"><?= count($vociCat) ?> voci</span></h6>
                    <div class="mt-2">
                    <?php foreach ($vociCat as $file => $info): 
                        $label = $info[0]; $icon = $info[1]; $desc = $info[2];
                        $mobAbilitato = getPermessoMobile($file, $permessiUtente, $permessiGlobaliMobile);
                        $deskAbilitato = getPermessoDesktop($file, $permessiUtente, $defaultDesktop);
                    ?>
                    <div class="voce-row d-flex align-items-center justify-content-between" data-file="<?= esc($file) ?>">
                        <div class="d-flex align-items-center gap-3 flex-grow-1">
                            <div class="bg-light rounded-3 p-2 d-flex align-items-center justify-content-center" style="width:42px;height:42px;">
                                <i class="bi <?= esc($icon) ?> fs-5 text-primary"></i>
                            </div>
                            <div>
                                <div class="fw-semibold" style="font-size:14px;"><?= esc($label) ?></div>
                                <div class="small text-muted" style="font-size:11px;"><?= esc($file) ?> • <?= esc($desc) ?></div>
                                <div class="mt-1 d-flex gap-1">
                                    <span class="badge" style="font-size:10px; background:<?= $mobAbilitato ? '#198754' : '#6c757d' ?>; color:#fff;" id="badge-mob-<?= md5($file) ?>"><?= $mobAbilitato ? '📱 Mobile OK' : '📱 No Mobile' ?></span>
                                    <span class="badge" style="font-size:10px; background:<?= $deskAbilitato ? '#0d6efd' : '#6c757d' ?>; color:#fff;" id="badge-desk-<?= md5($file) ?>"><?= $deskAbilitato ? '🖥️ Desktop OK' : '🖥️ No Desktop' ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex gap-3 align-items-center">
                            <div class="text-center"><div class="small fw-bold" style="font-size:10px;">Mobile</div><div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="mobile[<?= esc($file) ?>]" value="1" id="mob-<?= md5($file) ?>" <?= $mobAbilitato ? 'checked' : '' ?> onchange="aggiornaRiga('<?= md5($file) ?>')"></div></div>
                            <div class="text-center"><div class="small fw-bold" style="font-size:10px;">Desktop</div><div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="desktop[<?= esc($file) ?>]" value="1" id="desk-<?= md5($file) ?>" <?= $deskAbilitato ? 'checked' : '' ?> onchange="aggiornaRiga('<?= md5($file) ?>')"></div></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="card-footer bg-white border-0 p-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-light border rounded-3" onclick="location.reload()"><i class="bi bi-arrow-clockwise me-1"></i>Annulla</button>
                    <button type="submit" name="salva_permessi" value="1" class="btn btn-primary rounded-3 px-4" style="background:linear-gradient(90deg,#0d3b66,#1d4e89); border:none;"><i class="bi bi-save me-2"></i>Salva permessi per <?= esc($tecnicoSelezionato['nome']) ?></button>
                </div>
                <div class="small text-muted">ID tecnico: <?= (int)$tecnicoSelezionato['id'] ?> • Solo admin può salvare</div>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <div class="mt-4 p-3 small text-muted text-center">© Softline Cloud srl • Gestione Permessi per Utente - SOLO ADMIN</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function aggiornaRiga(hash){
    const mob = document.getElementById('mob-'+hash);
    const desk = document.getElementById('desk-'+hash);
    const badgeMob = document.getElementById('badge-mob-'+hash);
    const badgeDesk = document.getElementById('badge-desk-'+hash);
    if(badgeMob){
        badgeMob.textContent = mob.checked ? '📱 Mobile OK' : '📱 No Mobile';
        badgeMob.style.background = mob.checked ? '#198754' : '#6c757d';
    }
    if(badgeDesk){
        badgeDesk.textContent = desk.checked ? '🖥️ Desktop OK' : '🖥️ No Desktop';
        badgeDesk.style.background = desk.checked ? '#0d6efd' : '#6c757d';
    }
}
function selezionaTutto(mobile, desktop){
    document.querySelectorAll('input[type=checkbox]').forEach(chk=>{
        if(chk.name.startsWith('mobile[')) chk.checked = mobile;
        if(chk.name.startsWith('desktop[')) chk.checked = desktop;
        const hash = chk.id.split('-')[1];
        if(hash) aggiornaRiga(hash);
    });
}
function selezionaEssenziali(){
    const essenziali = ['calendario.php','dashboard.php','clienti.php','manuale.html','gestione_db.php','PrevisioneClienteService.php'];
    document.querySelectorAll('.voce-row').forEach(row=>{
        const file = row.dataset.file;
        const isEssenziale = essenziali.includes(file);
        const mobChk = row.querySelector('input[name^="mobile"]');
        const deskChk = row.querySelector('input[name^="desktop"]');
        if(mobChk){ mobChk.checked = isEssenziale; aggiornaRiga(mobChk.id.replace('mob-','')); }
        if(deskChk){
            deskChk.checked = true;
            if(!isEssenziale && ['configurazione.php','gestione_menu_mobile.php','gestione_menu.php','gestione_menu_desktop.php'].includes(file)){
                deskChk.checked = false;
            }
            aggiornaRiga(deskChk.id.replace('desk-',''));
        }
    });
}
</script>
</body>
</html>

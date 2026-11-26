<?php
declare(strict_types=1);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
const DB_ORIGINALE = 'assistenza.db';
const DB_DIR = __DIR__;
function isDbNameValido(string $nome): bool {
    if (!preg_match('/^[a-zA-Z0-9_\-]+\.(db|sqlite|sqlite3)$/', $nome)) return false;
    $path = realpath(DB_DIR . DIRECTORY_SEPARATOR . $nome);
    if ($path === false) return false;
    return str_starts_with($path, realpath(DB_DIR));
}
if (!isset($_SESSION['db_attivo']) || !isDbNameValido($_SESSION['db_attivo'])) $_SESSION['db_attivo'] = DB_ORIGINALE;
$_SESSION['db_attivo'] = DB_ORIGINALE;
$dbAttivo = $_SESSION['db_attivo'];
if (!isDbNameValido($dbAttivo)) { $dbAttivo = DB_ORIGINALE; $_SESSION['db_attivo'] = DB_ORIGINALE; }
$isBackup = strtolower($dbAttivo) !== strtolower(DB_ORIGINALE);
if (empty($_SESSION['csrf_ai'])) $_SESSION['csrf_ai'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_ai'];
if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$tecnicoIdCorrente = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
$tecnicoAvvioCorrente = $_SESSION['tecnico_avvio'] ?? 'calendario.php';
$tecnicoNomeCorrente = $_SESSION['tecnico_nome'] ?? '';
$forceAvvioCorrente = $_SESSION['force_avvio'] ?? false;
if ($forceAvvioCorrente) $_SESSION['force_avvio'] = false;
$logoSrc = file_exists(__DIR__.'/logoNuovo.png') ? 'logoNuovo.png' : 'logoNuovo.bmp';
const MENU_MOBILE_CONFIG_FILE = __DIR__ . '/menu_mobile_config.json';
function getDefaultMobileConfig(): array {
    return [
        'calendario.php' => true, 'dashboard.php' => true, 'clienti.php' => true,
        'form_asset.php' => false, 'ARTICOLI.php' => false, 'chatbox.php' => true,
        'Report_Dashboard.php' => false, 'esporta_excel.php' => false, 'Report_Grafici.php' => false,
        'Report_Avanzato.php' => false, 'Report_asset_interventi.php' => false,
        'configurazione.php' => false, 'gestione_db.php' => true, 'gestione_menu.php' => true,
        'azienda-config.php' => false, 'PrevisioneClienteService.php' => true, 'manuale.html' => true,
    ];
}
function getDefaultDesktopConfig(): array {
    return [
        'calendario.php' => true, 'dashboard.php' => true, 'clienti.php' => true,
        'form_asset.php' => true, 'ARTICOLI.php' => true, 'chatbox.php' => true,
        'Report_Dashboard.php' => true, 'esporta_excel.php' => true, 'Report_Grafici.php' => true,
        'Report_Avanzato.php' => true, 'Report_asset_interventi.php' => true,
        'configurazione.php' => true, 'gestione_db.php' => true, 'gestione_menu.php' => true,
        'azienda-config.php' => true, 'PrevisioneClienteService.php' => true, 'manuale.html' => true,
    ];
}
function caricaConfigMobile(): array {
    $default = getDefaultMobileConfig();
    $file = MENU_MOBILE_CONFIG_FILE;
    if (!file_exists($file)) return $default;
    $json = @file_get_contents($file);
    if (!$json) return $default;
    $data = @json_decode($json, true);
    if (!is_array($data)) return $default;
    return array_merge($default, $data);
}
require_once __DIR__ . '/db.php';
require __DIR__ . '/presenza.php';
$menuPermessiUtente = [];
$menuMobilePerUtente = [];
$menuDesktopPerUtente = [];
try {
    if ($tecnicoIdCorrente > 0) {
        $stmt = $pdo->prepare("SELECT voce, abilitato_mobile, abilitato_desktop FROM menu_permessi WHERE tecnico_id = :tid");
        $stmt->execute([':tid' => $tecnicoIdCorrente]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = strtolower(trim($r['voce']));
            $mob = (int)$r['abilitato_mobile'] === 1;
            $desk = (int)$r['abilitato_desktop'] === 1;
            $menuPermessiUtente[$key] = ['mobile' => $mob, 'desktop' => $desk];
            $menuMobilePerUtente[$key] = $mob;
            $menuDesktopPerUtente[$key] = $desk;
        }
    }
} catch (Exception $e) { error_log("Carica permessi: " . $e->getMessage()); }
$menuMobileGlobale = caricaConfigMobile();
$menuDesktopGlobale = getDefaultDesktopConfig();
$menuMobileAbilitato = !empty($menuMobilePerUtente) ? array_merge($menuMobileGlobale, $menuMobilePerUtente) : $menuMobileGlobale;
$menuDesktopAbilitato = !empty($menuDesktopPerUtente) ? array_merge($menuDesktopGlobale, $menuDesktopPerUtente) : $menuDesktopGlobale;
function isVoceAbilitataMobile(string $href, array $config, array $permessiUtente = []): bool {
    $file = strtolower(basename(trim($href))); $file = explode('?', $file)[0];
    if (isset($permessiUtente[$file])) {
        $v = $permessiUtente[$file];
        if (is_array($v) && array_key_exists('mobile', $v)) return (bool)$v['mobile'];
        if (is_bool($v)) return $v;
    }
    foreach ($permessiUtente as $k => $v) { if (strtolower($k) === $file) { if (is_array($v) && array_key_exists('mobile', $v)) return (bool)$v['mobile']; return (bool)$v; } }
    foreach ($config as $k => $v) { if (strtolower($k) === $file) return (bool)$v; }
    return true;
}
function isVoceAbilitataDesktop(string $href, array $config, array $permessiUtente = []): bool {
    $file = strtolower(basename(trim($href))); $file = explode('?', $file)[0];
    if (isset($permessiUtente[$file])) { $v = $permessiUtente[$file]; if (is_array($v) && array_key_exists('desktop', $v)) return (bool)$v['desktop']; }
    foreach ($permessiUtente as $k => $v) { if (strtolower($k) === $file) { if (is_array($v) && array_key_exists('desktop', $v)) return (bool)$v['desktop']; } }
    foreach ($config as $k => $v) { if (strtolower($k) === $file) return (bool)$v; }
    return true;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#0d3b66">
<title>Gestionale Assistenza - Softline Cloud</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
<style>
:root{--sidebar-w:270px;--sidebar-collapsed-w:72px;--sidebar-bg:linear-gradient(180deg,#e3f2fd 0%, #f7faff 100%);--sidebar-border:#b0d4f1;--main-bg:linear-gradient(135deg,#0d3b66 0%, #1d4e89 100%);--topbar-h:60px;--transition:0.28s cubic-bezier(.4,0,.2,1)}
html,body{margin:0;padding:0;min-height:100%;min-height:100dvh;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:#fff;overflow-x:hidden}
.app-wrapper{display:flex;min-height:100dvh;width:100%}
.mobile-topbar{position:fixed;top:0;left:0;right:0;height:var(--topbar-h);background:linear-gradient(to right,#fff,#e3f2fd);border-bottom:1px solid var(--sidebar-border);display:flex;align-items:center;justify-content:space-between;padding:0 12px;z-index:1040;box-shadow:0 2px 10px rgba(0,0,0,.06)}
.mobile-topbar .btn-hamburger{width:44px;height:44px;border:none;background:#0d3b66;color:#fff;border-radius:10px;display:inline-flex;align-items:center;justify-content:center}
.mobile-topbar .brand{display:flex;align-items:center;gap:10px;font-weight:800;color:#0d3b66}
.mobile-topbar .brand img{height:34px;width:auto;object-fit:contain}
.sidebar{width:var(--sidebar-w);min-width:var(--sidebar-w);background:var(--sidebar-bg);border-right:1px solid var(--sidebar-border);display:flex;flex-direction:column;position:sticky;top:0;height:100dvh;overflow:hidden;transition:width var(--transition), min-width var(--transition);z-index:1030}
.sidebar-header{padding:14px 12px 12px;display:flex;align-items:center;justify-content:space-between;gap:8px;border-bottom:1px solid #cce5ff;background:rgba(255,255,255,.9)}
.logo-container{background:#fff;border:1px solid #dbeafe;border-radius:12px;padding:8px 10px;max-width:100%;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 8px rgba(13,59,102,.06);transition:all var(--transition)}
.logo-aziendale{max-height:44px;max-width:100%;object-fit:contain}
.btn-header-actions{display:flex;gap:6px;align-items:center}
.btn-collapse-desktop,.btn-lock-desktop{width:32px;height:32px;border:1px solid var(--sidebar-border);background:#fff;color:#0d3b66;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:all .15s}
.btn-collapse-desktop:hover,.btn-lock-desktop:hover{background:#e0f2fe;border-color:#7dd3fc}
.btn-close-sidebar{width:36px;height:36px;border:none;background:#0d3b66;color:#fff;border-radius:8px;display:inline-flex;align-items:center;justify-content:center}
.sidebar-content{flex:1;overflow-y:auto;overflow-x:hidden;padding:10px 10px 12px;scrollbar-width:thin}
.sidebar-menu{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:4px}
.menu-link{width:100%;display:flex;align-items:center;gap:10px;padding:10px 12px;border:none;background:transparent;color:#0d3b66;font-size:13.5px;font-weight:600;text-align:left;border-radius:10px;transition:all .15s;cursor:pointer;white-space:nowrap;overflow:hidden}
.menu-link:hover{background:#d6e9ff;color:#0d3b66;transform:translateX(1px)}
.menu-link.active{background:#0d3b66;color:#fff;box-shadow:0 4px 12px rgba(13,59,102,.18)}
.menu-link i{font-size:18px;min-width:20px;text-align:center}
.menu-link-text{flex:1;overflow:hidden;text-overflow:ellipsis}
.has-submenu .submenu{list-style:none;margin:4px 0 2px 12px;padding:4px 0 4px 8px;border-left:2px solid #d6e9ff;display:none}
.has-submenu.open .submenu{display:block}
.submenu .menu-link{font-size:12.5px;padding:8px 12px}
.chevron{margin-left:auto;font-size:12px;transition:transform .2s;flex-shrink:0}
.has-submenu.open .chevron{transform:rotate(180deg)}
.mobile-toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%) translateY(100px);background:#0d3b66;color:#fff;padding:12px 18px;border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.2);z-index:9999;opacity:0;transition:all .3s;font-size:13px;font-weight:600}
.mobile-toast.show{transform:translateX(-50%) translateY(0);opacity:1}
.menu-disabled{opacity:.5;pointer-events:none}
.mobile-disabled{opacity:.6;position:relative}
.badge-mobile-only{font-size:9px;background:#ff6b6b;color:#fff;border-radius:4px;padding:2px 6px;margin-left:auto;flex-shrink:0}
.main-content{flex:1;display:flex;flex-direction:column;min-width:0;background:#f4f6f9;transition:margin-left var(--transition)}
.iframe-content{flex:1;width:100%;border:none;background:#fff;min-height:100dvh}
.sidebar-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:1029;display:none}
.sidebar-backdrop.show{display:block}
#chatNotificaPopupOverlay.show { display:flex !important; }
.sidebar-footer{padding:10px 10px 12px;border-top:1px solid #cce5ff;background:rgba(255,255,255,.6);display:flex;flex-direction:column;gap:8px}
.footer-user{font-size:11px;color:#2c5270;display:flex;align-items:center;gap:6px;white-space:nowrap;overflow:hidden}
.footer-user i{font-size:14px;min-width:16px}
.footer-copy{font-size:10px;color:#6c8aa5;white-space:nowrap;overflow:hidden}
@media (min-width: 992px){
  .sidebar.collapsed{width:var(--sidebar-collapsed-w);min-width:var(--sidebar-collapsed-w)}
  .sidebar.collapsed .menu-link-text,
  .sidebar.collapsed .chevron,
  .sidebar.collapsed .badge-mobile-only,
  .sidebar.collapsed .submenu,
  .sidebar.collapsed .footer-copy,
  .sidebar.collapsed .footer-user-text,
  .sidebar.collapsed #device-info{display:none !important}
  .sidebar.collapsed .menu-link{justify-content:center;padding:12px 8px;gap:0}
  .sidebar.collapsed .sidebar-header{justify-content:center;padding:12px 8px}
  .sidebar.collapsed .logo-container{padding:6px;width:52px;height:52px;border-radius:12px}
  .sidebar.collapsed .logo-aziendale{max-height:32px}
  .sidebar.collapsed .sidebar-footer{padding:10px 8px;align-items:center}
  .sidebar.collapsed .btn-header-actions{flex-direction:column}
  .sidebar.collapsed:not(.locked).hovered{width:var(--sidebar-w);min-width:var(--sidebar-w);box-shadow:8px 0 24px rgba(13,59,102,.15)}
  .sidebar.collapsed:not(.locked).hovered .menu-link-text,
  .sidebar.collapsed:not(.locked).hovered .chevron,
  .sidebar.collapsed:not(.locked).hovered .badge-mobile-only,
  .sidebar.collapsed:not(.locked).hovered .footer-copy,
  .sidebar.collapsed:not(.locked).hovered .footer-user-text,
  .sidebar.collapsed:not(.locked).hovered #device-info{display:inline !important}
  .sidebar.collapsed:not(.locked).hovered .submenu{display:block !important}
  .sidebar.collapsed:not(.locked).hovered .menu-link{justify-content:flex-start;padding:10px 12px;gap:10px}
  .sidebar.collapsed:not(.locked).hovered .sidebar-header{justify-content:space-between;padding:14px 12px}
  .sidebar.collapsed:not(.locked).hovered .logo-container{width:auto;height:auto;padding:8px 10px}
  .sidebar.collapsed:not(.locked).hovered .sidebar-footer{align-items:stretch;padding:10px}
  .sidebar.collapsed:not(.locked).hovered .btn-header-actions{flex-direction:row}
}
@media (max-width:991.98px){
  .sidebar{position:fixed;left:0;top:0;transform:translateX(-100%);transition:transform var(--transition);height:100dvh;width:var(--sidebar-w);min-width:var(--sidebar-w)}
  .sidebar.open{transform:translateX(0)}
  .main-content{margin-left:0;padding-top:var(--topbar-h)}
  .btn-collapse-desktop,.btn-lock-desktop{display:none !important}
}
</style>
<script>
(function(){
    window.addEventListener('unhandledrejection', function(event){
        var msg=''; try{ msg=(event.reason && (event.reason.message||event.reason.toString()))||''; }catch(e){}
        if(msg.indexOf('A listener indicated')!==-1 || msg.indexOf('message channel closed')!==-1){ event.preventDefault(); }
    });
})();
</script>
</head>
<body>
<header class="mobile-topbar d-lg-none">
<div class="brand">
<button class="btn-hamburger" id="btn-open-sidebar"><i class="bi bi-list fs-4"></i></button>
<img id="logo-softline-mobile" src="<?= htmlspecialchars($logoSrc, ENT_QUOTES) ?>" alt="Softline Cloud srl" height="28">
</div>
<?php if ($isBackup): ?><span id="backup-badge-mobile" class="badge bg-warning text-dark" style="font-size:10px;">BACKUP</span>
<?php else: ?><span id="backup-badge-mobile" class="badge bg-warning text-dark d-none" style="font-size:10px;">BACKUP</span><?php endif; ?>
</header>
<div class="app-wrapper">
<aside class="sidebar" id="sidebar">
<div class="sidebar-header">
<div class="logo-container" id="logo-softline-desktop" title="Vai a www.softlinecloud.it">
<img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES) ?>" alt="Softline" class="logo-aziendale">
</div>
<div class="btn-header-actions">
<button class="btn-lock-desktop" id="btn-lock-desktop" title="Blocca/sblocca menu"><i class="bi bi-unlock"></i></button>
<button class="btn-collapse-desktop" id="btn-collapse-desktop" title="Comprimi/espandi menu"><i class="bi bi-chevron-left"></i></button>
<button class="btn-close-sidebar d-lg-none" id="btn-close-sidebar"><i class="bi bi-x-lg"></i></button>
</div>
</div>
<div class="sidebar-content">
<?php
function menuAttrs(string $file, array $mobileConfig, array $desktopConfig, array $permessiUtente): string {
    $mob = isVoceAbilitataMobile($file, $mobileConfig, $permessiUtente) ? '1' : '0';
    $desk = isVoceAbilitataDesktop($file, $desktopConfig, $permessiUtente) ? '1' : '0';
    return 'data-allow-mobile="'.$mob.'" data-allow-desktop="'.$desk.'"';
}
function isVoceTotalmenteDisabilitata(string $file, array $mobileConfig, array $desktopConfig, array $permessiUtente): bool {
    return !isVoceAbilitataMobile($file, $mobileConfig, $permessiUtente) && !isVoceAbilitataDesktop($file, $desktopConfig, $permessiUtente);
}
?>
<ul class="sidebar-menu" id="sidebar-menu">
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('calendario.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="calendario.php" <?= menuAttrs('calendario.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link active" data-link><i class="bi bi-calendar-event"></i><span class="menu-link-text">Pianifica</span></button></li>
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('dashboard.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="dashboard.php" <?= menuAttrs('dashboard.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><i class="bi bi-card-list"></i><span class="menu-link-text">Interventi</span></button></li>
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('clienti.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="clienti.php" <?= menuAttrs('clienti.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><i class="bi bi-people"></i><span class="menu-link-text">Clienti</span></button></li>
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('form_asset.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="form_asset.php?v=9" <?= menuAttrs('form_asset.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><i class="bi bi-hdd-stack"></i><span class="menu-link-text">Asset</span></button></li>
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('ARTICOLI.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="ARTICOLI.php" <?= menuAttrs('ARTICOLI.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><i class="bi bi-box-seam"></i><span class="menu-link-text">Articoli & Fatture El. </span></button></li>
<?php $hiddenStyle = isVoceTotalmenteDisabilitata('chatbox.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hiddenStyle ?>><button type="button" data-href="chatbox.php" <?= menuAttrs('chatbox.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><i class="bi bi-lightbulb"></i><span class="menu-link-text">AI</span></button></li>
<li class="has-submenu" data-submenu>
<button type="button" class="menu-link" data-submenu-toggle><i class="bi bi-bar-chart-line"></i><span class="menu-link-text">Report</span><i class="bi bi-chevron-down chevron"></i></button>
<ul class="submenu">
<?php $hs = isVoceTotalmenteDisabilitata('Report_Dashboard.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="Report_Dashboard.php" <?= menuAttrs('Report_Dashboard.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Dashboard Analitica</span></button></li>
<?php $hs = isVoceTotalmenteDisabilitata('Report_Grafici.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="Report_Grafici.php" <?= menuAttrs('Report_Grafici.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Dashboard Grafica</span></button></li>
<?php $hs = isVoceTotalmenteDisabilitata('Report_Avanzato.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="Report_Avanzato.php" <?= menuAttrs('Report_Avanzato.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Filtro Avanzato</span></button></li>
<?php $hs = isVoceTotalmenteDisabilitata('Report_asset_interventi.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="Report_asset_interventi.php" <?= menuAttrs('Report_asset_interventi.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Report Asset</span></button></li>
<?php $hs = isVoceTotalmenteDisabilitata('PrevisioneClienteService.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="PrevisioneClienteService.php" <?= menuAttrs('PrevisioneClienteService.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Previsionale</span></button></li>
</ul>
</li>
<li class="has-submenu" data-submenu>
<button type="button" class="menu-link" data-submenu-toggle><i class="bi bi-tools"></i><span class="menu-link-text">Utility</span><i class="bi bi-chevron-down chevron"></i></button>
<ul class="submenu">
<?php $hs = isVoceTotalmenteDisabilitata('configurazione.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="configurazione.php" <?= menuAttrs('configurazione.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Configura Tabelle Basi</span></button></li>
<?php $hs = isVoceTotalmenteDisabilitata('gestione_db.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="gestione_db.php" <?= menuAttrs('gestione_db.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Gestione Database</span></button></li>
<!-- RIMOSSO: voce Configurazione Azienda da Utility. Accesso solo via modale admin in configurazione.php. Sicurezza server-side in azienda-config.php invariata. -->
<?php $hs = isVoceTotalmenteDisabilitata('gestione_menu.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<li <?= $hs ?>><button type="button" data-href="gestione_menu.php" <?= menuAttrs('gestione_menu.php', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link><span class="menu-link-text">Gestione Menu</span></button></li>
</ul>
</li>
<li class="pt-2 mt-2" style="border-top:1px solid #cce5ff !important;">
<?php $hs = isVoceTotalmenteDisabilitata('manuale.html', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ? 'style="display:none"' : ''; ?>
<button type="button" data-href="manuale.html" <?= menuAttrs('manuale.html', $menuMobileAbilitato, $menuDesktopAbilitato, $menuPermessiUtente) ?> class="menu-link" data-link <?= $hs ? 'style="display:none"' : '' ?>><i class="bi bi-book"></i><span class="menu-link-text">Manuale Operativo</span></button>
</li>
<li class="pt-3 mt-3" style="border-top:1px solid #cce5ff !important;">
<button type="button" class="menu-link" data-action="chiudi-programma" style="color:#c0392b !important; font-weight:700;"><i class="bi bi-box-arrow-right" style="color:#c0392b;"></i><span class="menu-link-text">Chiudi programma</span></button>
</li>
</ul>
</div>
<div class="sidebar-footer" id="sidebar-footer">
<div class="footer-user"><i class="bi bi-person-circle"></i><span class="footer-user-text"><?= htmlspecialchars($tecnicoNomeCorrente ?: 'Utente', ENT_QUOTES) ?></span></div>
<div class="footer-copy"><span id="device-info" class="d-block"></span><span style="font-size:9px;">© Softline Cloud srl</span></div>
</div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop"></div>
<div class="main-content">
<iframe name="contenuto_quadro" src="<?= htmlspecialchars($tecnicoAvvioCorrente ?: 'calendario.php', ENT_QUOTES) ?>" class="iframe-content" id="iframe-contenuto"></iframe>
</div>
</div>

<div id="chatNotificaPopupOverlay" style="display:none; position:fixed; inset:0; z-index:10060; background:rgba(15,23,42,.55); backdrop-filter:blur(4px); align-items:center; justify-content:center; padding:16px;">
<div style="background:white; width:100%; max-width:460px; border-radius:16px; border:1.5px solid #bae6fd; box-shadow:0 20px 40px rgba(0,0,0,.25); overflow:hidden;">
<div style="background:linear-gradient(180deg,#e0f7ff 0%,#f0f9ff 100%); padding:14px 16px; border-bottom:1.5px solid #7dd3fc; display:flex; justify-content:space-between; align-items:center;">
<span style="font-weight:900; color:#0c4a6e; font-size:14px;">💬 Nuovo messaggio chat</span>
<button type="button" onclick="chiudiNotificaChatPopup()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; width:28px; height:28px; border-radius:8px; cursor:pointer; font-weight:800;">✕</button>
</div>
<div style="padding:16px; display:flex; flex-direction:column; gap:12px;">
<div id="chatNotificaPopupContenuto" style="font-size:13px; color:#334155; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px;"></div>
<div id="chatNotificaPopupMeta" style="font-size:11px; color:#64748b;"></div>
<div style="display:flex; gap:8px; justify-content:flex-end;">
<button type="button" onclick="chiudiNotificaChatPopup()" style="background:#f1f5f9; border:1.5px solid #cbd5e1; padding:8px 14px; border-radius:8px; font-weight:700; cursor:pointer; font-size:12px;">Chiudi</button>
<button type="button" id="btnApriChatDaNotifica" style="background:linear-gradient(180deg,#0ea5e9 0%,#0284c7 100%); color:white; border:none; padding:8px 18px; border-radius:8px; font-weight:800; cursor:pointer; font-size:12px;">Apri chat</button>
</div>
</div>
</div>
</div>

<div id="mobile-block-toast" class="mobile-toast"><i class="bi bi-phone me-1"></i> <span id="mobile-block-msg">Voce non disponibile</span></div>

<div class="modal fade" id="modalChiudiProgramma" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow-lg" style="border-radius:16px;">
<div class="modal-header border-0 pb-0" style="background:linear-gradient(135deg,#0d3b66 0%, #1d4e89 100%); color:#fff; border-radius:16px 16px 0 0;">
<h5 class="modal-title fw-bold"><i class="bi bi-box-arrow-right me-2"></i>Chiudi programma</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body p-4 text-center">
<div class="mb-3" style="width:64px;height:64px;background:#fdecea;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto;"><i class="bi bi-exclamation-triangle-fill fs-3 text-danger"></i></div>
<h6 class="fw-bold">Sei sicuro di voler chiudere il programma?</h6>
<p class="text-muted small mb-0">Verrai riportato alla pagina di login.</p>
</div>
<div class="modal-footer border-0 d-flex justify-content-center gap-2 pb-4">
<button type="button" class="btn btn-light border rounded-3 px-4" data-bs-dismiss="modal">Annulla</button>
<button type="button" class="btn btn-danger rounded-3 px-4" id="btn-conferma-chiudi"><i class="bi bi-box-arrow-right me-1"></i>Chiudi programma</button>
</div>
</div></div></div>

<div class="modal fade" id="modalSoftline" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow-lg" style="border-radius:16px;">
<div class="modal-header border-0" style="background:linear-gradient(135deg,#0d3b66 0%, #1d4e89 100%); color:#fff; border-radius:16px 16px 0 0;">
<h5 class="modal-title fw-bold">Softline Cloud srl</h5>
<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
</div>
<div class="modal-body p-4 text-center">
<img src="<?= htmlspecialchars($logoSrc, ENT_QUOTES) ?>" alt="Softline" style="max-height:60px; margin-bottom:16px;">
<p class="small text-muted">Vuoi aprire il sito ufficiale Softline Cloud?</p>
<div class="d-flex justify-content-center gap-2 mt-3">
<button type="button" class="btn btn-light border rounded-3 px-4" data-bs-dismiss="modal">Annulla</button>
<a href="https://www.softlinecloud.it" target="_blank" class="btn btn-primary rounded-3 px-4">Vai al sito</a>
</div>
</div>
</div></div></div>

<script src="https://code.jquery.com/jquery-3.6.4.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const APP_CONFIG = {
    dbAttivo: <?= json_encode($dbAttivo) ?>,
    csrf: <?= json_encode($csrfToken) ?>,
    tecnicoNome: <?= json_encode($tecnicoNomeCorrente) ?>,
    tecnicoId: <?= (int)$tecnicoIdCorrente ?>,
    avvio: <?= json_encode($tecnicoAvvioCorrente) ?>,
    forceAvvio: <?= $forceAvvioCorrente ? 'true' : 'false' ?>
};
(() => {
    'use strict';
    const sidebar=document.getElementById('sidebar');
    const backdrop=document.getElementById('sidebar-backdrop');
    const btnOpen=document.getElementById('btn-open-sidebar');
    const btnClose=document.getElementById('btn-close-sidebar');
    const btnCollapse=document.getElementById('btn-collapse-desktop');
    const btnLock=document.getElementById('btn-lock-desktop');
    const iframe=document.getElementById('iframe-contenuto');
    function isMobileDevice(){ return window.innerWidth < 992 || /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent); }
    function isVoceAbilitataSuMobile(el){ return el.dataset.allowMobile !== '0'; }
    function isVoceAbilitataSuDesktop(el){ return el.dataset.allowDesktop !== '0'; }
    function mostraToast(nome, suDesktop){ var t=document.getElementById('mobile-block-toast'); var m=document.getElementById('mobile-block-msg'); if(m) m.textContent = suDesktop ? `"${nome}" solo desktop` : `"${nome}" solo mobile`; if(t){ t.classList.add('show'); setTimeout(()=>t.classList.remove('show'),3000); } }
    function puoEseguireVoceMenu(el){ if(!el || el.classList.contains('menu-disabled')) return false; var mobile=isMobileDevice(); if(mobile && !isVoceAbilitataSuMobile(el)){ mostraToast(el.textContent.trim(), false); return false; } if(!mobile && !isVoceAbilitataSuDesktop(el)){ mostraToast(el.textContent.trim(), true); return false; } return true; }
    function aggiornaStatoMenuMobile(){
        var mobile=isMobileDevice();
        document.querySelectorAll('.sidebar-menu [data-href]').forEach(link=>{
            var mob=isVoceAbilitataSuMobile(link); var desk=isVoceAbilitataSuDesktop(link);
            if(!mob && !desk){ link.closest('li').style.display='none'; return; } else link.closest('li').style.display='';
            if(mobile && !mob){ link.classList.add('mobile-disabled'); } else if(!mobile && !desk){ link.classList.add('mobile-disabled'); } else { link.classList.remove('mobile-disabled'); var b=link.querySelector('.badge-mobile-only'); if(b) b.remove(); }
        });
        var info=document.getElementById('device-info'); if(info){ info.textContent=(mobile?'mobile':'desktop')+(APP_CONFIG.tecnicoNome?' - '+APP_CONFIG.tecnicoNome:''); }
    }
    window.puoEseguireVoceMenu=puoEseguireVoceMenu; window.aggiornaStatoMenuMobile=aggiornaStatoMenuMobile;
    const keyCollapsed = 'softline_sidebar_collapsed_'+APP_CONFIG.tecnicoId;
    const keyLocked = 'softline_sidebar_locked_'+APP_CONFIG.tecnicoId;
    let isCollapsed = false;
    let isLocked = localStorage.getItem(keyLocked) === '1';
    try{ isCollapsed = localStorage.getItem(keyCollapsed) === '1'; }catch(e){}
    function applyCollapsedState(){
        if(!sidebar) return;
        if(isMobileDevice()){ sidebar.classList.remove('collapsed','hovered','locked'); if(btnCollapse) btnCollapse.innerHTML='<i class="bi bi-chevron-left"></i>'; return; }
        if(isCollapsed){ sidebar.classList.add('collapsed'); } else { sidebar.classList.remove('collapsed','hovered'); }
        if(isLocked){ sidebar.classList.add('locked'); if(btnLock) btnLock.innerHTML='<i class="bi bi-lock-fill"></i>'; }
        else { sidebar.classList.remove('locked'); if(btnLock) btnLock.innerHTML='<i class="bi bi-unlock"></i>'; }
        if(btnCollapse){ btnCollapse.innerHTML = isCollapsed ? '<i class="bi bi-chevron-right"></i>' : '<i class="bi bi-chevron-left"></i>'; }
        try{ localStorage.setItem(keyCollapsed, isCollapsed ? '1' : '0'); localStorage.setItem(keyLocked, isLocked ? '1' : '0'); }catch(e){}
    }
    function initSidebar(){ if(isLocked && isCollapsed){ applyCollapsedState(); } else { isCollapsed = false; applyCollapsedState(); } }
    btnCollapse?.addEventListener('click',()=>{ if(isMobileDevice()) return; isCollapsed = !isCollapsed; applyCollapsedState(); });
    btnLock?.addEventListener('click',()=>{ if(isMobileDevice()) return; isLocked = !isLocked; applyCollapsedState(); });
    sidebar?.addEventListener('mouseenter',()=>{ if(isMobileDevice()) return; if(isCollapsed && !isLocked){ sidebar.classList.add('hovered'); } });
    sidebar?.addEventListener('mouseleave',()=>{ if(isMobileDevice()) return; sidebar.classList.remove('hovered'); });
    var openSidebar=()=>{ sidebar.classList.add('open'); backdrop.classList.add('show'); document.body.style.overflow='hidden'; };
    var closeSidebar=()=>{ sidebar.classList.remove('open'); backdrop.classList.remove('show'); document.body.style.overflow=''; };
    btnOpen?.addEventListener('click',openSidebar); btnClose?.addEventListener('click',closeSidebar); backdrop?.addEventListener('click',closeSidebar);
    document.querySelectorAll('[data-submenu-toggle]').forEach(btn=>{ btn.addEventListener('click',()=>{ btn.closest('[data-submenu]')?.classList.toggle('open'); }); });
    document.querySelectorAll('[data-link]').forEach(el=>{ el.addEventListener('click',()=>{ if(!puoEseguireVoceMenu(el)) return; var href=el.dataset.href; if(!href) return; document.querySelectorAll('.menu-link').forEach(l=>l.classList.remove('active')); el.classList.add('active'); if(iframe) iframe.src=href; try{ localStorage.setItem('softline_last_href_'+APP_CONFIG.tecnicoId, href); localStorage.setItem('softline_last_tecnico_id', String(APP_CONFIG.tecnicoId)); }catch(e){} closeSidebar(); }); });
    document.querySelector('[data-action="chiudi-programma"]')?.addEventListener('click',()=>{ var m=document.getElementById('modalChiudiProgramma'); if(m){ bootstrap.Modal.getOrCreateInstance(m).show(); } });
    document.getElementById('btn-conferma-chiudi')?.addEventListener('click',()=>{ fetch('logout.php').then(()=>location.href='login.php?logout=1').catch(()=>location.href='login.php?logout=1'); });
    document.getElementById('logo-softline-desktop')?.addEventListener('click',()=>{ var m=document.getElementById('modalSoftline'); if(m) bootstrap.Modal.getOrCreateInstance(m).show(); });
    document.getElementById('logo-softline-mobile')?.addEventListener('click',()=>{ var m=document.getElementById('modalSoftline'); if(m) bootstrap.Modal.getOrCreateInstance(m).show(); });
    function aggiornaStatoMenu(nomeDb){ var banner=document.getElementById('backup-banner'); var badge=document.getElementById('backup-badge-mobile'); var fn=document.getElementById('backup-filename'); var isBackupDb=nomeDb.toLowerCase()!=='assistenza.db'; if(banner) banner.style.display='none'; if(badge) badge.classList.toggle('d-none',!isBackupDb); if(fn) fn.textContent=nomeDb; document.querySelectorAll('.sidebar-menu [data-href]').forEach(link=>{ var href=link.dataset.href||''; var file=href.split('?')[0].split('/').pop().toLowerCase(); if(isBackupDb && !['dashboard.php','calendario.php','Report_Avanzato.php','gestione_db.php'].includes(file) && file!==''){ link.classList.add('menu-disabled'); } else link.classList.remove('menu-disabled'); }); }
    window.aggiornaStatoMenu=aggiornaStatoMenu;
    window.addEventListener('resize',()=>{ aggiornaStatoMenuMobile(); applyCollapsedState(); });
    document.addEventListener('DOMContentLoaded',()=>{
        aggiornaStatoMenu(APP_CONFIG.dbAttivo); aggiornaStatoMenuMobile(); initSidebar();
        try{
            var tid=APP_CONFIG.tecnicoId||0; var avvio=APP_CONFIG.avvio||'calendario.php'; var force=APP_CONFIG.forceAvvio||false;
            var key='softline_last_href_'+tid; var keyUltimo='softline_last_tecnico_id';
            if(force){ localStorage.setItem(keyUltimo, String(tid)); localStorage.setItem(key, avvio); if(iframe){ var el=document.querySelector(`[data-href="${avvio}"]`); if(el && puoEseguireVoceMenu(el)){ document.querySelectorAll('.menu-link').forEach(l=>l.classList.remove('active')); el.classList.add('active'); iframe.src=avvio; } } }
            else {
                var ultimo=localStorage.getItem(keyUltimo);
                if(ultimo && parseInt(ultimo)!==tid){ localStorage.setItem(keyUltimo, String(tid)); localStorage.setItem(key, avvio); if(iframe){ var el=document.querySelector(`[data-href="${avvio}"]`); if(el && puoEseguireVoceMenu(el)){ document.querySelectorAll('.menu-link').forEach(l=>l.classList.remove('active')); el.classList.add('active'); iframe.src=avvio; } } }
                else { var last=localStorage.getItem(key); if(last && last!==avvio){ var el=document.querySelector(`[data-href="${last}"]`); if(el && puoEseguireVoceMenu(el)){ document.querySelectorAll('.menu-link').forEach(l=>l.classList.remove('active')); el.classList.add('active'); if(iframe) iframe.src=last; } } }
            }
        }catch(e){}
    });
})();
</script>
<script>
(function(){
    var OVERLAY_ID='chatNotificaPopupOverlay';
    var CONT_ID='chatNotificaPopupContenuto';
    var META_ID='chatNotificaPopupMeta';
    var BTN_APRI_ID='btnApriChatDaNotifica';
    var KEY_MOSTRATE='chat_popup_mostrate_global_v2';
    var KEY_CODA='softline_notifiche_coda_global_v2';
    var coda = [];
    var corrente = null;
    var mostrate = new Set();
    try{ var s=JSON.parse(localStorage.getItem(KEY_MOSTRATE)||'[]'); s.forEach(function(id){ mostrate.add(id); }); }catch(e){}
    try{ var c=JSON.parse(localStorage.getItem(KEY_CODA)||'[]'); if(Array.isArray(c)) coda=c; }catch(e){}
    function salvaMostrate(){ try{ localStorage.setItem(KEY_MOSTRATE, JSON.stringify(Array.from(mostrate).slice(-200))); }catch(e){} }
    function salvaCoda(){ try{ localStorage.setItem(KEY_CODA, JSON.stringify(coda.slice(0,50))); }catch(e){} }
    function esc(s){ if(!s) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
    window.chiudiNotificaChatPopup=function(){
        var ov=document.getElementById(OVERLAY_ID);
        if(ov) ov.classList.remove('show');
        if(corrente){
            mostrate.add(corrente.id);
            salvaMostrate();
        }
        corrente=null;
        salvaCoda();
        if(coda.length>0) setTimeout(function(){ mostra(); }, 800);
    };
    function mostra(){
        if(corrente) return;
        if(coda.length===0) return;
        var notif = coda.shift();
        salvaCoda();
        if(mostrate.has(notif.id)){ if(coda.length>0) setTimeout(function(){ mostra(); }, 400); else salvaCoda(); return; }
        corrente = notif;
        var cont=document.getElementById(CONT_ID);
        var meta=document.getElementById(META_ID);
        var btn=document.getElementById(BTN_APRI_ID);
        var ov=document.getElementById(OVERLAY_ID);
        if(!cont||!ov){ corrente=null; return; }
        var cliente=esc(notif.cliente_nome||'Cliente');
        var mitt=esc(notif.mittente_nome||'Tecnico');
        var msg=esc(notif.messaggio||'').substring(0,300);
        cont.innerHTML='<div style="font-weight:800;color:#0c4a6e;margin-bottom:6px;">Intervento #'+notif.intervento_id+' - '+cliente+'</div><div style="margin-bottom:8px;"><strong>'+mitt+'</strong> ha scritto:</div><div style="background:white;border:1px solid #bae6fd;border-radius:8px;padding:8px 10px;font-style:italic;color:#0c4a6e;">"'+msg+'"</div><div style="margin-top:8px;font-size:11px;color:#64748b;">Coda: '+coda.length+' in attesa</div>';
        if(meta){
            var d=notif.created_at?new Date(notif.created_at).toLocaleString('it-IT'):'';
            meta.textContent='📅 '+d+' • Intervento #'+notif.intervento_id;
        }
        if(btn){
            btn.onclick=function(){
                var id=notif.intervento_id;
                var nid=notif.id;
                mostrate.add(nid); salvaMostrate();
                var ov2=document.getElementById(OVERLAY_ID); if(ov2) ov2.classList.remove('show');
                corrente=null;
                salvaCoda();
                fetch('chat_intervento.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},credentials:'same-origin',body:'action=notifiche_read&notifica_id='+encodeURIComponent(nid)+'&csrf_token='+encodeURIComponent(APP_CONFIG.csrf||'')}).catch(function(){});
                try{
                    localStorage.setItem('softline_pending_chat_intervento', String(id));
                    var iframe=document.getElementById('iframe-contenuto');
                    var link=document.querySelector('[data-href="dashboard.php"]');
                    if(link){ document.querySelectorAll('.menu-link').forEach(function(l){ l.classList.remove('active'); }); link.classList.add('active'); }
                    if(iframe){
                        iframe.src='dashboard.php';
                        setTimeout(function(){ try{ var w=iframe.contentWindow; if(w && w.apriChatIntervento) w.apriChatIntervento(parseInt(id,10)); }catch(e){} }, 1200);
                    }
                }catch(e){}
                if(coda.length>0) setTimeout(function(){ mostra(); }, 800);
            };
        }
        ov.classList.add('show');
        try{ if(navigator.vibrate) navigator.vibrate([200,100,200]); }catch(e){}
    }
    function poll(){
        if(document.hidden){
            setTimeout(poll, 8000);
            return;
        }
        fetch('chat_intervento.php?action=notifiche_list',{headers:{'X-Requested-With':'XMLHttpRequest'},cache:'no-store',credentials:'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(j){
            if(j && j.success && Array.isArray(j.data) && j.data.length>0){
                var nuove = j.data.filter(function(n){ return !mostrate.has(n.id) && !coda.find(function(x){ return x.id===n.id; }) && !(corrente && corrente.id===n.id); });
                if(nuove.length>0){
                    nuove.forEach(function(n){ coda.push(n); });
                    salvaCoda();
                    console.log('🔔 '+nuove.length+' nuove notifiche chat, coda totale '+coda.length);
                    if(!corrente) mostra();
                }
            }
            if(coda.length>0 && !corrente){
                mostra();
            }
        })
        .catch(function(err){
            var m=err&&err.message?err.message:'';
            if(m.indexOf('A listener indicated')===-1 && m.indexOf('message channel closed')===-1) console.log('Poll errore', err);
        })
        .finally(function(){ setTimeout(poll, 8000); });
    }
    setTimeout(function(){
        console.log('🔔 Avvio polling notifiche chat PERSISTENTE - coda salvata '+coda.length);
        if(coda.length>0 && !corrente) mostra();
        poll();
    }, 4000);
    document.addEventListener('visibilitychange', function(){ if(!document.hidden) setTimeout(poll, 1000); });
    window.chatPopupNotifiche = {
        poll: poll,
        coda: function(){ return coda; },
        corrente: function(){ return corrente; },
        chiudi: function(){ chiudiNotificaChatPopup(); },
        clear: function(){ coda=[]; corrente=null; mostrate.clear(); salvaCoda(); salvaMostrate(); localStorage.removeItem(KEY_CODA); localStorage.removeItem(KEY_MOSTRATE); console.log('Coda pulita'); }
    };
})();
</script>
</body>
</html>

<?php
declare(strict_types=1);
session_start();
require 'db.php';

if (empty($_SESSION['tecnico_id']) && empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$tecnicoIdLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);

// CSRF token - generato in sessione, verificato su ogni POST (server-side)
if (empty($_SESSION['csrf_config'])) {
    $_SESSION['csrf_config'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf_config'];

// SICUREZZA: rivalidazione admin da DB a ogni richiesta.
// Non fidarsi di $_SESSION['is_admin']: potrebbe essere stale se un altro admin ha revocato l'abilitato.
$isAdmin = false;
try {
    if ($tecnicoIdLoggato > 0) {
        $stmt = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
        $stmt->execute([':id' => $tecnicoIdLoggato]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && (int)$row['abilitato'] === 1) {
            $isAdmin = true;
        }
        $_SESSION['is_admin'] = $isAdmin ? 1 : 0;
    }
    // RIMOSSO fallback countAdmin==0 => tutti admin. Pericoloso: se l'ultimo admin veniva
    // cancellato/demoto, chiunque diventava admin. Se perdi tutti gli admin, reimposta abilitato=1 da DB.
} catch (Exception $e) {}

$errore = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sezione = trim($_POST['sezione'] ?? '');
    $azione  = trim($_POST['azione'] ?? '');
    $id      = (int)($_POST['id'] ?? 0);

    // CSRF: verifica server-side prima di qualsiasi modifica
    if (!hash_equals($csrf, $_POST['csrf_token'] ?? '')) {
        $errore = "Token CSRF non valido. Ricarica la pagina.";
    } elseif ($sezione === 'tecnico' && !$isAdmin) {
        $errore = "Solo l'utente amministratore puo modificare la tabella tecnici.";
    } else {
        try {
            if ($sezione === 'tecnico') {
                $nome = trim($_POST['nome_tecnico'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $telefono = trim($_POST['telefono'] ?? '');
                $avvio = trim($_POST['avvio'] ?? '');
                $libero = trim($_POST['libero'] ?? '');
                $abilitato = isset($_POST['abilitato']) ? 1 : 0;
                $password_raw = $_POST['password'] ?? '';

                if ($azione === 'inserisci' && $nome !== '') {
                    if ($password_raw === '') {
                        $errore = "Password obbligatoria per il nuovo tecnico.";
                    } else {
                        $pwdHash = password_hash($password_raw, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("INSERT INTO tecnici (nome, email, telefono, avvio, password, libero, abilitato) VALUES (:nome, :email, :telefono, :avvio, :pwd, :libero, :abilitato)");
                        $stmt->execute([
                            ':nome' => $nome,
                            ':email' => $email !== '' ? $email : null,
                            ':telefono' => $telefono !== '' ? $telefono : null,
                            ':avvio' => $avvio !== '' ? $avvio : null,
                            ':pwd' => $pwdHash,
                            ':libero' => $libero !== '' ? $libero : null,
                            ':abilitato' => $abilitato
                        ]);
                        $success = "Tecnico aggiunto con tutti i campi.";
                    }
                } elseif ($azione === 'modifica' && $id > 0 && $nome !== '') {
                    // Protezione ultimo admin: non demuovere l'unico admin rimasto
                    $bloccoUltimoAdmin = false;
                    if ($abilitato === 0) {
                        try {
                            $cur = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
                            $cur->execute([':id' => $id]);
                            $curRow = $cur->fetch(PDO::FETCH_ASSOC);
                            if ($curRow && (int)$curRow['abilitato'] === 1) {
                                $cntA = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato = 1")->fetchColumn();
                                if ($cntA <= 1) $bloccoUltimoAdmin = true;
                            }
                        } catch (Exception $e) {}
                    }
                    if ($bloccoUltimoAdmin) {
                        $errore = "Non puoi togliere l'admin all'ultimo amministratore.";
                    } elseif ($password_raw !== '') {
                        $pwdHash = password_hash($password_raw, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("UPDATE tecnici SET nome=:nome, email=:email, telefono=:telefono, avvio=:avvio, password=:pwd, libero=:libero, abilitato=:abilitato WHERE id=:id");
                        $stmt->execute([
                            ':nome' => $nome,
                            ':email' => $email !== '' ? $email : null,
                            ':telefono' => $telefono !== '' ? $telefono : null,
                            ':avvio' => $avvio !== '' ? $avvio : null,
                            ':pwd' => $pwdHash,
                            ':libero' => $libero !== '' ? $libero : null,
                            ':abilitato' => $abilitato,
                            ':id' => $id
                        ]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE tecnici SET nome=:nome, email=:email, telefono=:telefono, avvio=:avvio, libero=:libero, abilitato=:abilitato WHERE id=:id");
                        $stmt->execute([
                            ':nome' => $nome,
                            ':email' => $email !== '' ? $email : null,
                            ':telefono' => $telefono !== '' ? $telefono : null,
                            ':avvio' => $avvio !== '' ? $avvio : null,
                            ':libero' => $libero !== '' ? $libero : null,
                            ':abilitato' => $abilitato,
                            ':id' => $id
                        ]);
                    }
                    if (!$bloccoUltimoAdmin) $success = "Tecnico aggiornato con tutti i campi.";
                } elseif ($azione === 'elimina' && $id > 0) {
                    if ($id === $tecnicoIdLoggato) {
                        $errore = "Non puoi eliminare il tuo stesso utente.";
                    } else {
                        // Protezione ultimo admin: non eliminare l'unico admin rimasto
                        $isUltimoAdmin = false;
                        try {
                            $curDel = $pdo->prepare("SELECT abilitato FROM tecnici WHERE id = :id");
                            $curDel->execute([':id' => $id]);
                            $curDelRow = $curDel->fetch(PDO::FETCH_ASSOC);
                            if ($curDelRow && (int)$curDelRow['abilitato'] === 1) {
                                $cntDel = (int)$pdo->query("SELECT COUNT(*) FROM tecnici WHERE abilitato = 1")->fetchColumn();
                                if ($cntDel <= 1) $isUltimoAdmin = true;
                            }
                        } catch (Exception $e) {}
                        if ($isUltimoAdmin) {
                            $errore = "Non puoi eliminare l'ultimo amministratore.";
                        } else {
                            // Blocco interventi: non cancellare se il tecnico e' in un intervento
                            // come tecnico (tecnico_id = id, numero) OPPURE come accettatore (accettatore = nome, testo).
                            // In interventi.accettatore e' salvato il NOME (vedi calendario.php / form_asset.php),
                            // mentre tecnico_id e' salvato l'ID: servono entrambi i controlli.
                            // Uso OR in un'unica COUNT per non contare 2 volte lo stesso intervento
                            // quando il tecnico e' sia accettatore che tecnico.
                            $cntInterventi = 0;
                            try {
                                $stmtNome = $pdo->prepare("SELECT nome FROM tecnici WHERE id = :id");
                                $stmtNome->execute([':id' => $id]);
                                $rowNome = $stmtNome->fetch(PDO::FETCH_ASSOC);
                                $nomeTec = $rowNome['nome'] ?? null;
                                if ($nomeTec !== null && trim((string)$nomeTec) !== '') {
                                    $stmtInt = $pdo->prepare("SELECT COUNT(*) FROM interventi WHERE tecnico_id = :id OR LOWER(accettatore) = LOWER(:nome)");
                                    $stmtInt->execute([':id' => $id, ':nome' => $nomeTec]);
                                    $cntInterventi = (int)$stmtInt->fetchColumn();
                                } else {
                                    $stmtInt = $pdo->prepare("SELECT COUNT(*) FROM interventi WHERE tecnico_id = :id");
                                    $stmtInt->execute([':id' => $id]);
                                    $cntInterventi = (int)$stmtInt->fetchColumn();
                                }
                            } catch (Throwable $e) { $cntInterventi = 0; }
                            if ($cntInterventi > 0) {
                                $errore = "Non puoi eliminare il tecnico: e' presente in " . $cntInterventi . " intervento/i come tecnico o accettatore.";
                            } else {
                                $pdo->prepare("DELETE FROM tecnici WHERE id = :id")->execute([':id' => $id]);
                                $success = "Tecnico eliminato.";
                            }
                        }
                    }
                }
            } elseif ($sezione === 'servizio') {
                $nome = trim($_POST['nome_servizio'] ?? '');
                if ($azione === 'inserisci' && $nome !== '') {
                    $pdo->prepare("INSERT INTO servizi (nome_servizio) VALUES (:nome)")->execute([':nome' => $nome]);
                    $success = "Servizio aggiunto.";
                } elseif ($azione === 'modifica' && $id > 0 && $nome !== '') {
                    $pdo->prepare("UPDATE servizi SET nome_servizio = :nome WHERE id = :id")->execute([':nome' => $nome, ':id' => $id]);
                    $success = "Servizio aggiornato.";
                } elseif ($azione === 'elimina' && $id > 0) {
                    // Blocco interventi: non cancellare un servizio usato in un intervento (servizio_id = id)
                    $cntIntServ = 0;
                    try {
                        $stmtIntS = $pdo->prepare("SELECT COUNT(*) FROM interventi WHERE servizio_id = :id");
                        $stmtIntS->execute([':id' => $id]);
                        $cntIntServ = (int)$stmtIntS->fetchColumn();
                    } catch (Throwable $e) { $cntIntServ = 0; }
                    if ($cntIntServ > 0) {
                        $errore = "Non puoi eliminare il servizio: e' presente in " . $cntIntServ . " intervento/i.";
                    } else {
                        $pdo->prepare("DELETE FROM servizi WHERE id = :id")->execute([':id' => $id]);
                        $success = "Servizio eliminato.";
                    }
                }
            } elseif ($sezione === 'tipo') {
                $tipo = trim($_POST['tipo_intervento'] ?? '');
                if ($azione === 'inserisci' && $tipo !== '') {
                    $pdo->prepare("INSERT INTO tipi_intervento (tipo) VALUES (:tipo)")->execute([':tipo' => $tipo]);
                    $success = "Modalita aggiunta.";
                } elseif ($azione === 'modifica' && $id > 0 && $tipo !== '') {
                    $pdo->prepare("UPDATE tipi_intervento SET tipo = :tipo WHERE id = :id")->execute([':tipo' => $tipo, ':id' => $id]);
                    $success = "Modalita aggiornata.";
                } elseif ($azione === 'elimina' && $id > 0) {
                    // Blocco interventi: non cancellare una modalita usata in un intervento (tipo_id = id)
                    $cntIntTipo = 0;
                    try {
                        $stmtIntT = $pdo->prepare("SELECT COUNT(*) FROM interventi WHERE tipo_id = :id");
                        $stmtIntT->execute([':id' => $id]);
                        $cntIntTipo = (int)$stmtIntT->fetchColumn();
                    } catch (Throwable $e) { $cntIntTipo = 0; }
                    if ($cntIntTipo > 0) {
                        $errore = "Non puoi eliminare la modalita: e' presente in " . $cntIntTipo . " intervento/i.";
                    } else {
                        $pdo->prepare("DELETE FROM tipi_intervento WHERE id = :id")->execute([':id' => $id]);
                        $success = "Modalita eliminata.";
                    }
                }
            }

            if ($errore === null && $success !== null) {
                $_SESSION['flash_success'] = $success;
                header("Location: configurazione.php");
                exit;
            }

        } catch (PDOException $e) {
            error_log("Errore configurazione.php: " . $e->getMessage());
            if ($e->getCode() === '23000') {
                $errore = "Valore duplicato: esiste gia una voce con questo nome.";
            } else {
                $errore = "Errore database. Riprova.";
            }
        }
    }
}

if (isset($_SESSION['flash_success'])) {
    $success = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}

if ($isAdmin) {
    $tecnici = $pdo->query("SELECT * FROM tecnici ORDER BY id ASC")->fetchAll();
} else {
    $tecnici = [];
}
$servizi = $pdo->query("SELECT * FROM servizi ORDER BY id ASC")->fetchAll();
$tipi    = $pdo->query("SELECT * FROM tipi_intervento ORDER BY id ASC")->fetchAll();

function esc($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <style>
        body { margin: 0; padding: 10px; font-family: Arial, sans-serif; background: transparent; color: #333; min-height: 100vh; box-sizing: border-box; display: flex; flex-direction: column; gap: 15px; }
        .alert { padding: 10px 14px; border-radius: 6px; font-size: 13px; }
        .alert-error { background: #f8d7da; color: #842029; border: 1px solid #f5c2c7; }
        .alert-success { background: #d1e7dd; color: #0f5132; border: 1px solid #badbcc; }
        .container-superiore { background: rgba(255, 255, 255, 0.95); padding: 15px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); }
        h2 { margin: 0 0 5px 0; font-size: 18px; color: #0056b3; }
        p.descrizione { color: #666; font-size: 13px; margin: 0; }
        .grid-configurazioni { display: grid; grid-template-columns: 1fr; gap: 15px; }
        .scheda-config { background: rgba(255, 255, 255, 0.95); padding: 15px; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1); display: flex; flex-direction: column; min-height: 200px; }
        .scheda-config h3 { margin: 0 0 12px 0; font-size: 15px; border-bottom: 2px solid #007bff; padding-bottom: 5px; color: #0056b3; }
        .form-tecnico-full { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; margin-bottom: 12px; background:#f8f9fa; padding:10px; border-radius:6px; border:1px solid #dee2e6; }
        .form-tecnico-full input { padding: 6px 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; }
        .form-tecnico-full .full-width { grid-column: 1 / -1; }
        .form-tecnico-full label { font-size:11px; font-weight:bold; color:#495057; margin-bottom:2px; display:block; }
        .form-tecnico-full .check-row { display:flex; align-items:center; gap:0; font-size:13px; font-weight:bold; color:#0d3b66; }
        .form-tecnico-full .check-row input[type=checkbox] { width:18px; height:18px; margin:0 0 0 3px; cursor:pointer; }
        .pwd-wrapper { position:relative; display:flex; align-items:center; }
        .pwd-wrapper input { flex:1; padding-right:32px; }
        .pwd-toggle { position:absolute; right:6px; background:none; border:none; cursor:pointer; font-size:14px; color:#6c757d; padding:2px 4px; }
        .pwd-toggle:hover { color:#0d3b66; }
        .form-inline { display: flex; gap: 8px; margin-bottom: 15px; }
        input { padding: 8px 12px; border: 1px solid #ccc; border-radius: 4px; font-size: 13px; flex-grow: 1; }
        button { background-color: #28a745; color: white; padding: 8px 14px; border: none; border-radius: 4px; cursor: pointer; font-size: 13px; font-weight: bold; }
        .lista-scroll-container { border: 1px solid #dee2e6; border-radius: 4px; background: #fff; max-height: 360px; overflow-y: auto; }
        .item-riga { display: flex; flex-direction:column; padding: 10px 12px; border-bottom: 1px solid #eee; font-size: 12px; gap:5px; background:#fff; }
        .item-riga:hover { background:#f7faff; }
        .item-riga-header { display:flex; justify-content:space-between; align-items:center; width:100%; }
        .item-riga-details { display:flex; flex-wrap:wrap; gap:6px; font-size:11px; color:#495057; margin-top:4px; }
        .item-riga-details span { background:#e9ecef; padding:3px 8px; border-radius:10px; border:1px solid #dee2e6; }
        .badge-avvio { background:#d1e7dd; color:#0f5132; }
        .testo-riga { display: flex; align-items: center; gap: 8px; flex:1; }
        .badge-id { background: #0d3b66; color: #fff; border: 1px solid #0d3b66; padding: 3px 8px; border-radius: 10px; font-size: 11px; font-weight: bold; min-width: 26px; text-align: center; }
        .nome-tecnico { font-size:16px; font-weight:800; color:#0d3b66; letter-spacing:0.2px; line-height:1.2; }
        .nome-tecnico.admin { color:#664d03; background:#fff3cd; padding:3px 10px; border-radius:6px; border:1px solid #ffecb5; }
        .btn-cancella-voce { background: none; border: none; color: #dc3545; cursor: pointer; font-size: 18px; font-weight: bold; }
        .btn-modifica-voce { background: none; border: none; color: #007bff; cursor: pointer; font-size: 15px; margin-right: 6px; }
        .form-modifica { display: grid; grid-template-columns: 1fr 1fr; gap:6px; width: 100%; background:#f8f9fa; padding:10px; border-radius:6px; border:1px solid #b0d4f1; }
        .form-modifica input { padding:6px 8px; font-size:12px; }
        .form-modifica .full-width { grid-column:1 / -1; }
        .form-modifica label { font-size:11px; font-weight:bold; color:#495057; }
        .form-modifica .check-row-mod { display:flex; align-items:center; gap:0; font-size:13px; font-weight:bold; color:#0d3b66; }
        .form-modifica .check-row-mod input[type=checkbox] { width:18px; height:18px; margin:0 0 0 3px; cursor:pointer; }
        /* Allineamento a destra per servizi e modalita */
        .item-riga-servizio, .item-riga-tipo { display:flex; flex-direction:row; justify-content:space-between; align-items:center; padding:8px 12px; border-bottom:1px solid #eee; font-size:13px; background:#fff; }
        .item-riga-servizio:hover, .item-riga-tipo:hover { background:#f7faff; }
        .item-riga-servizio .azioni, .item-riga-tipo .azioni { display:flex; align-items:center; margin-left:auto; }
        @media (min-width: 768px) {
            body { padding: 15px; height: 100vh; overflow: hidden; }
            .grid-configurazioni { grid-template-columns: 1.6fr 1fr 1fr; flex-grow: 1; overflow: hidden; }
            .lista-scroll-container { max-height: none; flex-grow: 1; }
        }
        /* ADDITIVO: Modale Configura Azienda - non tocca il layout esistente */
        .modal-azienda-overlay { position:fixed; inset:0; background:rgba(0,0,0,.55); z-index:9999; display:none; align-items:center; justify-content:center; padding:15px; }
        .modal-azienda-overlay.aperta { display:flex; }
        .modal-azienda-box { background:#fff; border-radius:8px; width:100%; max-width:980px; height:92vh; max-height:92vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 10px 30px rgba(0,0,0,.25); }
        .modal-azienda-header { display:flex; justify-content:space-between; align-items:center; padding:10px 14px; border-bottom:1px solid #dee2e6; background:#f8f9fa; }
        .modal-azienda-header h3 { margin:0; font-size:15px; color:#0056b3; border:none; padding:0; }
        .modal-azienda-header .btn-chiudi-azienda { background:#6c757d; color:#fff; padding:6px 12px; border:none; border-radius:4px; cursor:pointer; font-size:13px; font-weight:bold; }
        .modal-azienda-iframe { flex:1; width:100%; border:none; background:#fff; }
        .modal-azienda-negato { padding:24px; text-align:center; font-size:13px; color:#842029; background:#f8d7da; border:1px solid #f5c2c7; border-radius:6px; margin:16px; }
    </style>
</head>
<body>
    <div class="container-superiore">
        <h2>Pannello Configurazioni Strutturali</h2>
        <p class="descrizione" style="margin-top:8px; font-weight:600; color:#000;">Il servizio #1 e la modalita di intervento #1, saranno i default quando si inserisce un nuovo intervento.</p>
        <?php if ($isAdmin): ?>
        <div style="margin-top:10px; display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" onclick="apriModaleAzienda()">🏢 Configura Azienda</button>
            <button type="button" onclick="apriModaleUtentiConnessi()" style="background:#0284c7;">👥 Utenti Connessi</button>
        </div>
        <?php endif; ?>
        <?php if ($errore): ?><div class="alert alert-error"><?= esc($errore) ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert alert-success"><?= esc($success) ?></div><?php endif; ?>
    </div>

    <div class="grid-configurazioni">
        <?php if ($isAdmin): ?>
        <div class="scheda-config">
            <h3>Staff Tecnici - Tutti i campi</h3>
            <form action="configurazione.php" method="POST" class="form-tecnico-full"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="tecnico"><input type="hidden" name="azione" value="inserisci">
                <div><label>Nome *</label><input type="text" name="nome_tecnico" placeholder="Nome tecnico" required></div>
                <div><label>Email</label><input type="email" name="email" placeholder="email@esempio.it"></div>
                <div><label>Telefono</label><input type="text" name="telefono" placeholder="Telefono" maxlength="15"></div>
                <div><label>Avvio (pagina)</label><input type="text" name="avvio" placeholder="calendario.php" maxlength="30" value="calendario.php"></div>
                <div>
                    <label>Password</label>
                    <div class="pwd-wrapper">
                        <input type="password" name="password" id="pwd_new" placeholder="Nuova password">
                        <button type="button" class="pwd-toggle" onclick="togglePwd('pwd_new', this)" title="Mostra/nascondi password">👁️</button>
                    </div>
                </div>
                <div><label>Libero</label><input type="text" name="libero" placeholder="Campo libero" maxlength="30"></div>
                <div class="check-row full-width">
                    <label style="margin:0; display:inline;">Abilitato Admin:</label><input type="checkbox" name="abilitato" value="1" id="abilitato_new">
                    <button type="submit" style="margin-left:auto;">+ Aggiungi</button>
                </div>
            </form>
            <div class="lista-scroll-container">
                <?php foreach ($tecnici as $t): ?>
                    <div class="item-riga" id="riga_tecnico_<?= $t['id'] ?>">
                        <div class="item-riga-header">
                            <span class="testo-riga">
                                <span class="badge-id">#<?= $t['id'] ?></span>
                                <span class="nome-tecnico <?= (int)$t['abilitato']===1 ? 'admin' : '' ?>"><?= esc($t['nome']) ?></span>
                                <?= (int)$t['abilitato']===1 ? '<span style="background:#ffc107;padding:3px 6px;border-radius:8px;font-size:10px;font-weight:bold;color:#664d03;">ADMIN</span>' : '' ?>
                            </span>
                            <div style="display:flex; margin-left:auto;">
                                <button type="button" class="btn-modifica-voce" onclick="abilitaModificaTecnico(<?= $t['id'] ?>, <?= esc(json_encode($t['nome']), ENT_QUOTES) ?>, <?= esc(json_encode($t['email'] ?? ''), ENT_QUOTES) ?>, <?= esc(json_encode($t['telefono'] ?? ''), ENT_QUOTES) ?>, <?= esc(json_encode($t['avvio'] ?? ''), ENT_QUOTES) ?>, <?= esc(json_encode($t['libero'] ?? ''), ENT_QUOTES) ?>, <?= (int)($t['abilitato'] ?? 0) ?>)">✎</button>
                                <form action="configurazione.php" method="POST" style="margin:0;" onsubmit="return confirm('Eliminare tecnico #<?= $t['id'] ?>?');"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                                    <input type="hidden" name="sezione" value="tecnico"><input type="hidden" name="azione" value="elimina"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button type="submit" class="btn-cancella-voce">&times;</button>
                                </form>
                            </div>
                        </div>
                        <div class="item-riga-details">
                            <span>📧 <?= esc($t['email'] ?? '-') ?></span>
                            <span>📞 <?= esc($t['telefono'] ?? '-') ?></span>
                            <span class="badge-avvio">🚀 <?= esc($t['avvio'] ?? 'calendario.php') ?></span>
                            <span>📝 <?= esc($t['libero'] ?? '-') ?></span>
                            <span><?= (int)$t['abilitato']===1 ? '✅ Admin' : '👤 Tecnico' ?></span>
                            <span>🔑 <?= !empty($t['password']) ? 'impostata' : 'nessuna' ?></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php else: ?>
        <div class="scheda-config" style="opacity:0.6; border:1.5px dashed #dc3545;">
            <h3>Staff Tecnici 🔒</h3>
            <div class="alert alert-error" style="font-size:13px; text-align:center; padding:20px;">
                🔒 Accesso negato<br><br>
                Solo l'utente amministratore puo visualizzare<br>
                le informazioni della tabella tecnici.<br><br>
                <span style="font-size:11px; color:#6c757d;">Sei loggato come: <?= esc($_SESSION['tecnico_nome'] ?? 'tecnico') ?></span>
            </div>
        </div>
        <?php endif; ?>

        <div class="scheda-config">
            <h3>Catalogo Servizi</h3>
            <form action="configurazione.php" method="POST" class="form-inline"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="servizio"><input type="hidden" name="azione" value="inserisci">
                <input type="text" name="nome_servizio" placeholder="Nuovo Servizio..." required><button type="submit">+</button>
            </form>
            <div class="lista-scroll-container">
                <?php foreach ($servizi as $s): ?>
                    <div class="item-riga-servizio" id="riga_servizio_<?= $s['id'] ?>">
                        <span class="testo-riga"><span class="badge-id" style="background:#e9ecef;color:#495057;border-color:#dee2e6;">#<?= $s['id'] ?></span><?= esc($s['nome_servizio']) ?></span>
                        <div class="azioni">
                            <button type="button" class="btn-modifica-voce" onclick="abilitaModifica('servizio', <?= $s['id'] ?>, <?= esc(json_encode($s['nome_servizio']), ENT_QUOTES) ?>)">✎</button>
                            <form action="configurazione.php" method="POST" style="margin:0;" onsubmit="return confirm('Rimuovere?');"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                                <input type="hidden" name="sezione" value="servizio"><input type="hidden" name="azione" value="elimina"><input type="hidden" name="id" value="<?= $s['id'] ?>"><button type="submit" class="btn-cancella-voce">&times;</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="scheda-config">
            <h3>Modalita d'Intervento</h3>
            <form action="configurazione.php" method="POST" class="form-inline"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="tipo"><input type="hidden" name="azione" value="inserisci">
                <input type="text" name="tipo_intervento" placeholder="Nuova Modalita..." required><button type="submit">+</button>
            </form>
            <div class="lista-scroll-container">
                <?php foreach ($tipi as $tipo): ?>
                    <div class="item-riga-tipo" id="riga_tipo_<?= $tipo['id'] ?>">
                        <span class="testo-riga"><span class="badge-id" style="background:#e9ecef;color:#495057;border-color:#dee2e6;">#<?= $tipo['id'] ?></span><?= esc($tipo['tipo']) ?></span>
                        <div class="azioni">
                            <button type="button" class="btn-modifica-voce" onclick="abilitaModifica('tipo', <?= $tipo['id'] ?>, <?= esc(json_encode($tipo['tipo']), ENT_QUOTES) ?>)">✎</button>
                            <form action="configurazione.php" method="POST" style="margin:0;" onsubmit="return confirm('Rimuovere?');"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                                <input type="hidden" name="sezione" value="tipo"><input type="hidden" name="azione" value="elimina"><input type="hidden" name="id" value="<?= $tipo['id'] ?>"><button type="submit" class="btn-cancella-voce">&times;</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <script>
    function togglePwd(inputId, btn) {
        const input = document.getElementById(inputId);
        if (!input) return;
        if (input.type === 'password') {
            input.type = 'text';
            btn.textContent = '🙈';
        } else {
            input.type = 'password';
            btn.textContent = '👁️';
        }
    }
    function abilitaModificaTecnico(id, nome, email, telefono, avvio, libero, abilitato) {
        let riga = document.getElementById('riga_tecnico_' + id);
        riga.innerHTML = `
            <form action="configurazione.php" method="POST" class="form-modifica"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="tecnico">
                <input type="hidden" name="azione" value="modifica">
                <input type="hidden" name="id" value="${id}">
                <div class="full-width" style="font-weight:bold; font-size:12px; margin-bottom:4px; color:#0d3b66;">Modifica tecnico #${id} - tutti i campi</div>
                <div><label>Nome *</label><input type="text" name="nome_tecnico" value="${String(nome).replace(/"/g, '&quot;')}" required></div>
                <div><label>Email</label><input type="email" name="email" value="${String(email).replace(/"/g, '&quot;')}"></div>
                <div><label>Telefono</label><input type="text" name="telefono" value="${String(telefono).replace(/"/g, '&quot;')}" maxlength="15"></div>
                <div><label>Avvio</label><input type="text" name="avvio" value="${String(avvio).replace(/"/g, '&quot;')}" maxlength="30"></div>
                <div>
                    <label>Password (vuota=mantieni)</label>
                    <div class="pwd-wrapper">
                        <input type="password" name="password" id="pwd_${id}" placeholder="Nuova password">
                        <button type="button" class="pwd-toggle" onclick="togglePwd('pwd_${id}', this)" title="Mostra/nascondi">👁️</button>
                    </div>
                </div>
                <div><label>Libero</label><input type="text" name="libero" value="${String(libero).replace(/"/g, '&quot;')}" maxlength="30"></div>
                <div class="full-width check-row-mod">
                    <label style="margin:0; display:inline;">Abilitato Admin:</label><input type="checkbox" name="abilitato" value="1" id="abilitato_${id}" ${abilitato==1 ? 'checked' : ''}>
                    <div style="margin-left:auto; display:flex; gap:6px;">
                        <button type="submit">OK Salva</button>
                        <button type="button" onclick="location.reload()" style="background:#6c757d">X Annulla</button>
                    </div>
                </div>
            </form>
        `;
    }
    function abilitaModifica(sezione, id, valoreAttuale) {
        let riga = document.getElementById('riga_' + sezione + '_' + id);
        const fieldName = sezione === 'servizio' ? 'nome_servizio' : 'tipo_intervento';
        // Per servizi e modalita mantieni allineamento a destra anche in modifica
        if (sezione === 'servizio') {
            riga.outerHTML = `
            <form action="configurazione.php" method="POST" class="item-riga-servizio" style="background:#fff3cd;"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="${sezione}">
                <input type="hidden" name="azione" value="modifica">
                <input type="hidden" name="id" value="${id}">
                <span class="testo-riga" style="flex:1;"><input type="text" name="${fieldName}" value="${String(valoreAttuale).replace(/"/g, '&quot;')}" required style="flex:1;"></span>
                <div class="azioni" style="margin-left:auto; display:flex; gap:6px;">
                    <button type="submit">OK</button>
                    <button type="button" onclick="location.reload()" style="background:#6c757d">X</button>
                </div>
            </form>`;
        } else {
            riga.outerHTML = `
            <form action="configurazione.php" method="POST" class="item-riga-tipo" style="background:#fff3cd;"><input type="hidden" name="csrf_token" value="<?= esc($csrf) ?>">
                <input type="hidden" name="sezione" value="${sezione}">
                <input type="hidden" name="azione" value="modifica">
                <input type="hidden" name="id" value="${id}">
                <span class="testo-riga" style="flex:1;"><input type="text" name="${fieldName}" value="${String(valoreAttuale).replace(/"/g, '&quot;')}" required style="flex:1;"></span>
                <div class="azioni" style="margin-left:auto; display:flex; gap:6px;">
                    <button type="submit">OK</button>
                    <button type="button" onclick="location.reload()" style="background:#6c757d">X</button>
                </div>
            </form>`;
        }
    }
    </script>
    <!-- ADDITIVO: Modale Utenti Connessi - lancia utenti_connessi.php solo se admin -->
    <div id="modalUtentiConnessi" class="modal-azienda-overlay" onclick="if(event.target===this) chiudiModaleUtentiConnessi()">
        <div class="modal-azienda-box">
            <div class="modal-azienda-header">
                <h3>👥 Utenti Connessi</h3>
                <button type="button" class="btn-chiudi-azienda" onclick="chiudiModaleUtentiConnessi()">✕ Chiudi</button>
            </div>
            <?php if ($isAdmin): ?>
            <iframe id="iframeUtentiConnessi" class="modal-azienda-iframe" src="" title="Utenti Connessi"></iframe>
            <?php else: ?>
            <div class="modal-azienda-negato">🔒 Accesso negato<br><br>Solo l'utente amministratore (tecnico con abilitato=1) puo vedere gli utenti connessi.</div>
            <?php endif; ?>
        </div>
    </div>
    <!-- ADDITIVO: Modale Configura Azienda - lancia azienda-config.php solo se admin -->
    <div id="modalAzienda" class="modal-azienda-overlay" onclick="if(event.target===this) chiudiModaleAzienda()">
        <div class="modal-azienda-box">
            <div class="modal-azienda-header">
                <h3>🏢 Configura Azienda</h3>
                <button type="button" class="btn-chiudi-azienda" onclick="chiudiModaleAzienda()">✕ Chiudi</button>
            </div>
            <?php if ($isAdmin): ?>
            <iframe id="iframeAzienda" class="modal-azienda-iframe" src="" title="Configura Azienda"></iframe>
            <?php else: ?>
            <div class="modal-azienda-negato">🔒 Accesso negato<br><br>Solo l'utente amministratore (tecnico con abilitato=1) puo configurare l'azienda.</div>
            <?php endif; ?>
        </div>
    </div>
    <script>
    var isAdminAzienda = <?= $isAdmin ? 'true' : 'false' ?>;
    function apriModaleAzienda() {
        if (!isAdminAzienda) { alert("Solo l'utente amministratore puo configurare l'azienda."); return; }
        var m = document.getElementById('modalAzienda');
        var f = document.getElementById('iframeAzienda');
        if (f && !f.getAttribute('src')) f.setAttribute('src', 'azienda-config.php');
        if (m) { m.classList.add('aperta'); m.style.display = 'flex'; }
        document.body.style.overflow = 'hidden';
    }
    function apriModaleUtentiConnessi() {
        if (!isAdminAzienda) { alert("Solo l'utente amministratore puo vedere gli utenti connessi."); return; }
        var m = document.getElementById('modalUtentiConnessi');
        var f = document.getElementById('iframeUtentiConnessi');
        if (f) f.setAttribute('src', 'utenti_connessi.php');
        if (m) { m.classList.add('aperta'); m.style.display = 'flex'; }
        document.body.style.overflow = 'hidden';
    }
    function chiudiModaleUtentiConnessi() {
        var m = document.getElementById('modalUtentiConnessi');
        if (m) { m.classList.remove('aperta'); m.style.display = 'none'; }
        document.body.style.overflow = '';
    }
    function chiudiModaleAzienda() {
        var m = document.getElementById('modalAzienda');
        if (m) { m.classList.remove('aperta'); m.style.display = 'none'; }
        document.body.style.overflow = '';
    }
    document.addEventListener('keydown', function(e){ if(e.key==='Escape'){ chiudiModaleAzienda(); chiudiModaleUtentiConnessi(); } });
    </script>
</body>
</html>

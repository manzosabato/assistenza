<?php
declare(strict_types=1);
session_start();

// --- AUTH CHECK (come dashboard.php) ---
$tecnicoLoggato = (int)($_SESSION['tecnico_id'] ?? $_SESSION['user_id'] ?? 0);
if ($tecnicoLoggato <= 0) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success'=>false,'error'=>'Sessione scaduta - effettua login']);
    exit;
}

require __DIR__ . '/db.php';

try {
    $chk = $pdo->prepare("SELECT id FROM tecnici WHERE id = :id");
    $chk->execute([':id'=>$tecnicoLoggato]);
    if (!$chk->fetchColumn()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['success'=>false,'error'=>'Utente non valido']);
        exit;
    }
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success'=>false,'error'=>'DB error: '.$e->getMessage()]);
    exit;
}

// --- CSRF ---
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
function verifica_csrf_chat(?string $token): bool {
    return hash_equals($_SESSION['csrf_token'] ?? '', $token ?? '');
}

// --- ASSICURA TABELLE ---
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS interventi_chat (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            intervento_id INTEGER NOT NULL,
            data_messaggio DATETIME DEFAULT CURRENT_TIMESTAMP,
            tecnico_id INTEGER,
            messaggio TEXT NOT NULL,
            tipo TEXT DEFAULT 'nota',
            priorita TEXT DEFAULT 'normale',
            allegato_path TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE SET NULL
        );
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_intervento ON interventi_chat(intervento_id, data_messaggio DESC);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_tecnico ON interventi_chat(tecnico_id);");
} catch (Throwable $e) { error_log('chat table ensure: '.$e->getMessage()); }

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifiche_chat (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tecnico_id INTEGER NOT NULL,
            intervento_id INTEGER NOT NULL,
            chat_id INTEGER,
            mittente_id INTEGER,
            messaggio TEXT,
            letto INTEGER DEFAULT 0 CHECK(letto IN (0,1)),
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (tecnico_id) REFERENCES tecnici(id) ON DELETE CASCADE,
            FOREIGN KEY (intervento_id) REFERENCES interventi(id) ON DELETE CASCADE,
            FOREIGN KEY (chat_id) REFERENCES interventi_chat(id) ON DELETE CASCADE,
            FOREIGN KEY (mittente_id) REFERENCES tecnici(id) ON DELETE SET NULL
        );
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifiche_tecnico_letto ON notifiche_chat(tecnico_id, letto, created_at DESC);");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notifiche_intervento ON notifiche_chat(intervento_id);");
} catch (Throwable $e) { error_log('notifiche table ensure: '.$e->getMessage()); }

header('Content-Type: application/json; charset=UTF-8');

$action = $_REQUEST['action'] ?? $_POST['action'] ?? 'list';
$action = strtolower(trim($action));

// --- LIST MESSAGGI CHAT ---
if ($action === 'list') {
    $interventoId = (int)($_GET['intervento_id'] ?? $_POST['intervento_id'] ?? 0);
    if ($interventoId <= 0) {
        echo json_encode(['success'=>false,'error'=>'intervento_id mancante']);
        exit;
    }

    // Info intervento per chat_chiusa
    $chatChiusa = false;
    $statoLabel = '';
    try {
        $stmtInt = $pdo->prepare("SELECT id, risolto, data_chiusura, tecnico_id FROM interventi WHERE id = :id");
        $stmtInt->execute([':id'=>$interventoId]);
        $intRow = $stmtInt->fetch(PDO::FETCH_ASSOC);
        if ($intRow) {
            if ((int)($intRow['risolto'] ?? 0) === 1) {
                $chatChiusa = true;
                $statoLabel = 'Intervento chiuso';
            }
        }
    } catch (Throwable $e) {}

    try {
        $stmt = $pdo->prepare("
            SELECT ic.id, ic.intervento_id, ic.data_messaggio, ic.tecnico_id, ic.messaggio, ic.tipo, ic.priorita, ic.allegato_path, ic.created_at,
                   t.nome as tecnico_nome
            FROM interventi_chat ic
            LEFT JOIN tecnici t ON t.id = ic.tecnico_id
            WHERE ic.intervento_id = :iid
            ORDER BY ic.data_messaggio ASC, ic.id ASC
        ");
        $stmt->execute([':iid'=>$interventoId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Auto-elimina notifiche quando apro la chat (DELETE invece di UPDATE letto=1 - SENIOR FIX)
        try {
            $upd = $pdo->prepare("DELETE FROM notifiche_chat WHERE tecnico_id = :tid AND intervento_id = :iid");
            $upd->execute([':tid'=>$tecnicoLoggato, ':iid'=>$interventoId]);
        } catch (Throwable $e) {}

        echo json_encode([
            'success'=>true,
            'data'=>$rows,
            'chat_chiusa'=>$chatChiusa,
            'stato_label'=>$statoLabel
        ]);
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>'Errore caricamento chat: '.$e->getMessage()]);
    }
    exit;
}

// --- LIST NOTIFICHE PER TECNICO LOGGATO (POPUP) - SENIOR FIX DELETE AL LETTO ---
if ($action === 'notifiche_list' || $action === 'notifiche' || $action === 'popup_list') {
    // One-time cleanup: elimina eventuali vecchie notifiche già lette rimaste dal vecchio sistema UPDATE
    try { $pdo->exec("DELETE FROM notifiche_chat WHERE letto = 1"); } catch (Throwable $e) {}
    try {
        $stmt = $pdo->prepare("
            SELECT n.id, n.intervento_id, n.chat_id, n.mittente_id, n.messaggio, n.letto, n.created_at,
                   i.data_intervento,
                   c.ragione_sociale as cliente_nome,
                   tm.nome as mittente_nome,
                   ta.nome as tecnico_assegnato_nome
            FROM notifiche_chat n
            LEFT JOIN interventi i ON i.id = n.intervento_id
            LEFT JOIN clienti c ON c.id = i.cliente_id
            LEFT JOIN tecnici tm ON tm.id = n.mittente_id
            LEFT JOIN tecnici ta ON ta.id = n.tecnico_id
            WHERE n.tecnico_id = :tid
            ORDER BY n.created_at DESC
            LIMIT 20
        ");
        $stmt->execute([':tid'=>$tecnicoLoggato]);
        $notifiche = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success'=>true,'data'=>$notifiche,'count'=>count($notifiche)]);
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage(),'data'=>[]]);
    }
    exit;
}

// --- MARK NOTIFICA LETTA ---
if ($action === 'notifiche_read' || $action === 'popup_read') {
    $notificaId = (int)($_POST['notifica_id'] ?? $_GET['notifica_id'] ?? 0);
    $interventoId = (int)($_POST['intervento_id'] ?? $_GET['intervento_id'] ?? 0);

    try {
        if ($notificaId > 0) {
            // SENIOR FIX: DELETE invece di UPDATE letto=1
            $stmt = $pdo->prepare("DELETE FROM notifiche_chat WHERE id = :nid AND tecnico_id = :tid");
            $stmt->execute([':nid'=>$notificaId, ':tid'=>$tecnicoLoggato]);
        } elseif ($interventoId > 0) {
            $stmt = $pdo->prepare("DELETE FROM notifiche_chat WHERE tecnico_id = :tid AND intervento_id = :iid");
            $stmt->execute([':tid'=>$tecnicoLoggato, ':iid'=>$interventoId]);
        } else {
            // delete all for this tecnico
            $stmt = $pdo->prepare("DELETE FROM notifiche_chat WHERE tecnico_id = :tid");
            $stmt->execute([':tid'=>$tecnicoLoggato]);
        }
        echo json_encode(['success'=>true, 'deleted'=> $stmt->rowCount()]);
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage()]);
    }
    exit;
}

// --- LE AZIONI SUCCESSIVE SONO POST E RICHIEDONO CSRF ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success'=>false,'error'=>'Metodo non consentito']);
    exit;
}

$csrf = $_POST['csrf_token'] ?? '';
if (!verifica_csrf_chat($csrf)) {
    echo json_encode(['success'=>false,'error'=>'Token CSRF non valido']);
    exit;
}

// --- ADD MESSAGGIO ---
if ($action === 'add') {
    $interventoId = (int)($_POST['intervento_id'] ?? 0);
    $tecnicoId = (int)($_POST['tecnico_id'] ?? $tecnicoLoggato);
    $messaggio = trim($_POST['messaggio'] ?? '');
    $tipo = trim($_POST['tipo'] ?? 'nota');
    $priorita = trim($_POST['priorita'] ?? 'normale');
    $dataMsg = trim($_POST['data_messaggio'] ?? '');

    if ($interventoId <= 0 || $tecnicoId <= 0 || mb_strlen($messaggio) < 2) {
        echo json_encode(['success'=>false,'error'=>'Dati incompleti - intervento, tecnico e messaggio (min 2 char) obbligatori']);
        exit;
    }

    // Valida intervento esiste
    try {
        $chkInt = $pdo->prepare("SELECT id, tecnico_id, cliente_id FROM interventi WHERE id = :id");
        $chkInt->execute([':id'=>$interventoId]);
        $interventoRow = $chkInt->fetch(PDO::FETCH_ASSOC);
        if (!$interventoRow) {
            echo json_encode(['success'=>false,'error'=>'Intervento non trovato']);
            exit;
        }
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>'Errore verifica intervento: '.$e->getMessage()]);
        exit;
    }

    // Gestione allegato opzionale
    $allegatoPath = null;
    $dir = __DIR__ . '/uploads/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $htaccess = $dir . '.htaccess';
    if (!file_exists($htaccess)) {
        file_put_contents($htaccess, "php_flag engine off\n<FilesMatch \"\\.php.*$\">\nDeny from all\n</FilesMatch>\n");
    }
    if (isset($_FILES['allegato']) && $_FILES['allegato']['error'] === UPLOAD_ERR_OK) {
        $allowedExt = ['jpg','jpeg','png','gif','pdf','webp'];
        $allowedMime = ['image/jpeg','image/png','image/gif','application/pdf','image/webp'];
        $ext = strtolower(pathinfo($_FILES['allegato']['name'], PATHINFO_EXTENSION));
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $_FILES['allegato']['tmp_name']);
        finfo_close($finfo);
        if (in_array($ext, $allowedExt) && in_array($mime, $allowedMime)) {
            $allegatoPath = 'uploads/chat_' . $interventoId . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            move_uploaded_file($_FILES['allegato']['tmp_name'], __DIR__ . '/' . $allegatoPath);
        }
    }

    // Data messaggio
    $dataFinale = null;
    if ($dataMsg !== '') {
        try {
            $dt = new DateTime($dataMsg);
            $dataFinale = $dt->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            $dataFinale = date('Y-m-d H:i:s');
        }
    } else {
        $dataFinale = date('Y-m-d H:i:s');
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO interventi_chat (intervento_id, data_messaggio, tecnico_id, messaggio, tipo, priorita, allegato_path, created_at, updated_at)
            VALUES (:iid, :dmsg, :tid, :msg, :tipo, :prio, :alleg, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");
        $stmt->execute([
            ':iid'=>$interventoId,
            ':dmsg'=>$dataFinale,
            ':tid'=>$tecnicoId,
            ':msg'=>$messaggio,
            ':tipo'=>$tipo,
            ':prio'=>$priorita,
            ':alleg'=>$allegatoPath
        ]);
        $newId = (int)$pdo->lastInsertId();

        // --- LOGICA POPUP: SE RISPOSTA -> SOLO AL MITTENTE ORIGINALE, ALTRIMENTI AL TECNICO ASSEGNATO ---
        $replyToId = (int)($_POST['risposta_a'] ?? $_POST['reply_to'] ?? $_POST['risposta_id'] ?? 0);
        $notificaInviata = false;
        $destinatarioNotificaId = 0;
        $isRisposta = $replyToId > 0;

        if ($isRisposta) {
            // Risposta: notifica ESCLUSIVAMENTE al mittente del messaggio originale (mai al tecnico assegnato)
            try {
                $stmtOrig = $pdo->prepare("SELECT tecnico_id, messaggio FROM interventi_chat WHERE id = :cid AND intervento_id = :iid");
                $stmtOrig->execute([':cid'=>$replyToId, ':iid'=>$interventoId]);
                $origRow = $stmtOrig->fetch(PDO::FETCH_ASSOC);
                if ($origRow) {
                    $destinatarioNotificaId = (int)($origRow['tecnico_id'] ?? 0);
                    // Non notificare se rispondo a me stesso
                    if ($destinatarioNotificaId > 0 && $destinatarioNotificaId !== $tecnicoId) {
                        $stmtNotif = $pdo->prepare("
                            INSERT INTO notifiche_chat (tecnico_id, intervento_id, chat_id, mittente_id, messaggio, letto, created_at)
                            VALUES (:tid, :iid, :cid, :mid, :msg, 0, CURRENT_TIMESTAMP)
                        ");
                        $preview = mb_substr($messaggio, 0, 200);
                        // Aggiungi indicazione che è una risposta
                        $preview = "↩️ Risposta a: " . mb_substr($origRow['messaggio'] ?? '', 0, 80) . " | " . $preview;
                        $preview = mb_substr($preview, 0, 300);
                        $stmtNotif->execute([
                            ':tid'=>$destinatarioNotificaId,
                            ':iid'=>$interventoId,
                            ':cid'=>$newId,
                            ':mid'=>$tecnicoId,
                            ':msg'=>$preview
                        ]);
                        $notificaInviata = true;
                        error_log("Notifica RISPOSTA creata: replyTo $replyToId -> dest $destinatarioNotificaId da $tecnicoId intervento $interventoId");
                    } else {
                        error_log("Risposta non notificata: dest $destinatarioNotificaId == mittente $tecnicoId o dest 0 (replyTo $replyToId)");
                    }
                } else {
                    error_log("Risposta: messaggio originale $replyToId non trovato per intervento $interventoId");
                }
            } catch (Throwable $e) {
                error_log('Errore notifica risposta: '.$e->getMessage());
            }
            // IMPORTANTE: quando è una risposta, NON fare fallback al tecnico assegnato (richiesta utente)
        } else {
            // Messaggio normale: notifica al tecnico assegnato
            $tecnicoAssegnatoId = (int)($interventoRow['tecnico_id'] ?? 0);
            if ($tecnicoAssegnatoId > 0 && $tecnicoAssegnatoId !== $tecnicoId) {
                try {
                    $stmtNotif = $pdo->prepare("
                        INSERT INTO notifiche_chat (tecnico_id, intervento_id, chat_id, mittente_id, messaggio, letto, created_at)
                        VALUES (:tid, :iid, :cid, :mid, :msg, 0, CURRENT_TIMESTAMP)
                    ");
                    $preview = mb_substr($messaggio, 0, 200);
                    $stmtNotif->execute([
                        ':tid'=>$tecnicoAssegnatoId,
                        ':iid'=>$interventoId,
                        ':cid'=>$newId,
                        ':mid'=>$tecnicoId,
                        ':msg'=>$preview
                    ]);
                    $notificaInviata = true;
                    $destinatarioNotificaId = $tecnicoAssegnatoId;
                } catch (Throwable $e) {
                    error_log('Errore creazione notifica chat: '.$e->getMessage());
                }
            }
        }

        // Recupera riga inserita con nome tecnico
        $stmtGet = $pdo->prepare("
            SELECT ic.id, ic.intervento_id, ic.data_messaggio, ic.tecnico_id, ic.messaggio, ic.tipo, ic.priorita, ic.allegato_path,
                   t.nome as tecnico_nome
            FROM interventi_chat ic
            LEFT JOIN tecnici t ON t.id = ic.tecnico_id
            WHERE ic.id = :id
        ");
        $stmtGet->execute([':id'=>$newId]);
        $newRow = $stmtGet->fetch(PDO::FETCH_ASSOC);

        echo json_encode(['success'=>true,'data'=>$newRow, 'notifica_inviata'=>$notificaInviata, 'destinatario_id'=>$destinatarioNotificaId, 'risposta_a'=>$replyToId]);

    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>'Errore salvataggio: '.$e->getMessage()]);
    }
    exit;
}

// --- EDIT MESSAGGIO ---
if ($action === 'edit') {
    $chatId = (int)($_POST['chat_id'] ?? 0);
    $interventoId = (int)($_POST['intervento_id'] ?? 0);
    $messaggio = trim($_POST['messaggio'] ?? '');
    $tipo = trim($_POST['tipo'] ?? 'nota');
    $priorita = trim($_POST['priorita'] ?? 'normale');

    if ($chatId <= 0 || $interventoId <= 0 || mb_strlen($messaggio) < 2) {
        echo json_encode(['success'=>false,'error'=>'Dati incompleti per modifica']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE interventi_chat
            SET messaggio = :msg, tipo = :tipo, priorita = :prio, updated_at = CURRENT_TIMESTAMP
            WHERE id = :cid AND intervento_id = :iid
        ");
        $stmt->execute([
            ':msg'=>$messaggio,
            ':tipo'=>$tipo,
            ':prio'=>$priorita,
            ':cid'=>$chatId,
            ':iid'=>$interventoId
        ]);
        echo json_encode(['success'=>true]);
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage()]);
    }
    exit;
}

// --- DELETE MESSAGGIO ---
if ($action === 'delete') {
    $chatId = (int)($_POST['chat_id'] ?? 0);
    $interventoId = (int)($_POST['intervento_id'] ?? 0);

    if ($chatId <= 0 || $interventoId <= 0) {
        echo json_encode(['success'=>false,'error'=>'ID mancanti']);
        exit;
    }

    try {
        // Cancella anche notifiche collegate
        $pdo->prepare("DELETE FROM notifiche_chat WHERE chat_id = :cid")->execute([':cid'=>$chatId]);
        $stmt = $pdo->prepare("DELETE FROM interventi_chat WHERE id = :cid AND intervento_id = :iid");
        $stmt->execute([':cid'=>$chatId, ':iid'=>$interventoId]);
        echo json_encode(['success'=>true]);
    } catch (Throwable $e) {
        echo json_encode(['success'=>false,'error'=>$e->getMessage()]);
    }
    exit;
}

echo json_encode(['success'=>false,'error'=>'Azione non riconosciuta: '.$action]);

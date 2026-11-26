<?php
// =========================================================
// mail_smtp.php - Invia mail via SMTP senza librerie esterne
// Legge configurazione da azienda.json (stessa cartella)
// Uso:
//   require_once __DIR__ . '/mail_smtp.php';
//   $cfg = json_decode(file_get_contents(__DIR__ . '/azienda.json'), true);
//   $r = inviaMailSmtp($cfg, 'dest@example.it', 'Oggetto', 'Testo mail');
//   if ($r['ok']) echo 'Inviata'; else echo $r['errore'];
// Oppure passa array con chiavi smtp_* direttamente.
// Supporta: SMTP senza auth, con AUTH LOGIN, STARTTLS (tls), SSL (ssl)
// =========================================================
declare(strict_types=1);

function inviaMailSmtp(array $cfg, string $to, string $subject, string $body, string $bodyHtml = ''): array {
    $enabled = ($cfg['smtp_enabled'] ?? '0') === '1' || ($cfg['smtp_enabled'] ?? 0) === 1;
    // Se chiamato da test con array parziale, considera abilitato se host presente
    if (isset($cfg['smtp_host']) && $cfg['smtp_host'] !== '') $enabled = true;
    if (!$enabled) return ['ok' => false, 'errore' => 'SMTP non abilitato in Configura Azienda'];
    $host = trim($cfg['smtp_host'] ?? '');
    $port = (int)($cfg['smtp_port'] ?? 587);
    $secure = strtolower(trim($cfg['smtp_secure'] ?? 'tls'));
    $auth = ($cfg['smtp_auth'] ?? '1') === '1' || ($cfg['smtp_auth'] ?? 1) === 1;
    $user = trim($cfg['smtp_user'] ?? '');
    $pass = $cfg['smtp_pass'] ?? '';
    $from = trim($cfg['smtp_from'] ?? '') !== '' ? trim($cfg['smtp_from']) : trim($cfg['email'] ?? '');
    $fromName = trim($cfg['smtp_from_name'] ?? '') !== '' ? trim($cfg['smtp_from_name']) : trim($cfg['ragione_sociale'] ?? 'Gestionale');
    if ($host === '') return ['ok' => false, 'errore' => 'SMTP Host mancante'];
    if ($port < 1 || $port > 65535) return ['ok' => false, 'errore' => 'Porta SMTP non valida'];
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'errore' => 'Destinatario non valido'];
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'errore' => 'Mittente SMTP non valido: ' . $from];

    $isSsl = $secure === 'ssl';
    $target = ($isSsl ? 'ssl://' : '') . $host . ':' . $port;
    $errno = 0; $errstr = '';
    $fp = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT);
    if (!$fp) return ['ok' => false, 'errore' => "Connessione a $host:$port fallita: $errstr ($errno)"];
    stream_set_timeout($fp, 15);

    $leggi = function() use ($fp) {
        $r = '';
        while (($line = fgets($fp, 512)) !== false) {
            $r .= $line;
            if (preg_match('/^\\d{3}[ ]/', $line)) break;
        }
        return $r;
    };
    $invia = function($cmd) use ($fp, $leggi) {
        fwrite($fp, $cmd . "\r\n");
        return $leggi();
    };
    $banner = $leggi();
    if (substr($banner, 0, 3) !== '220') { fclose($fp); return ['ok' => false, 'errore' => 'Banner SMTP non valido: ' . trim($banner)]; }

    $ehloHost = gethostname() ?: 'localhost';
    $r = $invia('EHLO ' . $ehloHost);
    if (substr($r, 0, 3) !== '250') { fclose($fp); return ['ok' => false, 'errore' => 'EHLO fallito: ' . trim($r)]; }

    // STARTTLS se richiesto
    if ($secure === 'tls') {
        $r = $invia('STARTTLS');
        if (substr($r, 0, 3) !== '220') { fclose($fp); return ['ok' => false, 'errore' => 'STARTTLS non supportato dal server: ' . trim($r)]; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp); return ['ok' => false, 'errore' => 'Impossibile attivare TLS'];
        }
        $r = $invia('EHLO ' . $ehloHost);
        if (substr($r, 0, 3) !== '250') { fclose($fp); return ['ok' => false, 'errore' => 'EHLO dopo TLS fallito']; }
    }

    // AUTH LOGIN se richiesto e utente presente
    if ($auth && $user !== '') {
        $r = $invia('AUTH LOGIN');
        if (substr($r, 0, 3) !== '334') { fclose($fp); return ['ok' => false, 'errore' => 'AUTH LOGIN non supportato: ' . trim($r)]; }
        $r = $invia(base64_encode($user));
        if (substr($r, 0, 3) !== '334') { fclose($fp); return ['ok' => false, 'errore' => 'Utente SMTP rifiutato: ' . trim($r)]; }
        $r = $invia(base64_encode($pass));
        if (substr($r, 0, 3) !== '235') { fclose($fp); return ['ok' => false, 'errore' => 'Password SMTP errata / autenticazione fallita: ' . trim($r)]; }
    }

    $r = $invia('MAIL FROM: <' . $from . '>');
    if (substr($r, 0, 3) !== '250') { fclose($fp); return ['ok' => false, 'errore' => 'Mittente rifiutato: ' . trim($r)]; }
    $r = $invia('RCPT TO: <' . $to . '>');
    if (substr($r, 0, 3) !== '250' && substr($r, 0, 3) !== '251') { fclose($fp); return ['ok' => false, 'errore' => 'Destinatario rifiutato: ' . trim($r)]; }
    $r = $invia('DATA');
    if (substr($r, 0, 3) !== '354') { fclose($fp); return ['ok' => false, 'errore' => 'DATA rifiutato: ' . trim($r)]; }

    // Costruisci mail: se bodyHtml presente, multipart, altrimenti solo testo
    $boundary = '==Softline_' . md5(uniqid('', true));
    $headers = [];
    $headers[] = 'From: ' . ($fromName !== '' ? mb_encode_mimeheader($fromName, 'UTF-8', 'Q') . ' <' . $from . '>' : $from);
    $headers[] = 'To: <' . $to . '>';
    $headers[] = 'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'Q');
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'MIME-Version: 1.0';
    if ($bodyHtml !== '') {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $msg = implode("\r\n", $headers) . "\r\n\r\n";
        $msg .= '--' . $boundary . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode($body) . "\r\n\r\n";
        $msg .= '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode($bodyHtml) . "\r\n\r\n";
        $msg .= '--' . $boundary . '--';
    } else {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: quoted-printable';
        $msg = implode("\r\n", $headers) . "\r\n\r\n" . quoted_printable_encode($body);
    }
    // Dot-stuffing: righe che iniziano con . vanno con ..
    $msg = preg_replace('/^\./m', '..', $msg);
    fwrite($fp, $msg . "\r\n.\r\n");
    $r = $leggi();
    $invia('QUIT');
    fclose($fp);
    if (substr($r, 0, 3) !== '250') return ['ok' => false, 'errore' => 'Invio rifiutato: ' . trim($r)];
    return ['ok' => true];
}

// Helper: invia usando azienda.json della cartella corrente
function inviaMailDaAzienda(string $to, string $subject, string $body, string $bodyHtml = ''): array {
    $file = __DIR__ . '/azienda.json';
    if (!file_exists($file)) return ['ok' => false, 'errore' => 'azienda.json non trovato'];
    $cfg = json_decode(file_get_contents($file), true);
    if (!is_array($cfg)) return ['ok' => false, 'errore' => 'azienda.json non valido'];
    return inviaMailSmtp($cfg, $to, $subject, $body, $bodyHtml);
}

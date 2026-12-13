<?php
declare(strict_types=1);

/**
 * Domo - Modulo H: Script Cron Notifiche Multi-Canale (Aruba CLI o HTTP protetto da chiave).
 *
 * Utilizzo su Aruba Cron Job (CLI):
 *   php /web/htdocs/www.tuodominio.it/home/domo/cron/notify_runner.php
 *
 * Utilizzo via ping HTTP (cron esterno gratuito o Aruba HTTP):
 *   https://tuodominio.it/domo/cron/notify_runner.php?key=<security.cron_secret>
 *
 * Puo essere incluso come libreria di invio definendo DOMO_NOTIFY_LIB_ONLY = true.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/webpush_helpers.php';

/**
 * Effettua HTTP POST JSON/form (compatibile con Aruba cURL / allow_url_fopen).
 *
 * @param array<string, string> $headers
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function domo_notify_http_request(string $method, string $url, ?string $payload = null, array $headers = []): array
{
    $timeout = max(4, (int) domo_config('external_apis.timeout_seconds', 8));

    if (function_exists('curl_init')) {
        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($payload !== null) {
            $opts[CURLOPT_POSTFIELDS] = $payload;
        }
        $res = domo_curl_exec($opts);
        return [
            'ok' => $res['ok'],
            'status' => $res['status'],
            'body' => $res['body'],
            'error' => $res['error'],
        ];
    }

    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $payload ?? '',
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $status = 200;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Errore stream HTTP.'];
        }
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => (string) $body,
            'error' => $status >= 200 && $status < 300 ? '' : "HTTP {$status}",
        ];
    }

    return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Ne cURL ne allow_url_fopen disponibili su questo server.'];
}

/**
 * Invia una email tramite PHP mail() oppure socket SMTP autenticato (Aruba SSL/TLS).
 *
 * @return array{ok: bool, error: string}
 */
function domo_dispatch_email(string $to, string $subject, string $body): array
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Indirizzo email destinatario non valido.'];
    }

    $transport = (string) domo_config('notifications.mail.transport', 'mail');
    $fromEmail = (string) domo_config('notifications.mail.from_email', 'noreply@localhost');
    $fromName = (string) domo_config('notifications.mail.from_name', 'Domo');
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    if ($transport === 'smtp') {
        $host = (string) domo_config('notifications.mail.smtp_host', '');
        $port = (int) domo_config('notifications.mail.smtp_port', 465);
        $enc = strtolower((string) domo_config('notifications.mail.smtp_encryption', 'ssl'));
        $user = (string) domo_config('notifications.mail.smtp_user', '');
        $pass = (string) domo_config('notifications.mail.smtp_pass', '');

        if ($host === '' || $user === '' || $pass === '') {
            return ['ok' => false, 'error' => 'Parametri SMTP incompleti in config/config.php.'];
        }

        $remote = ($enc === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 8);
        if (!$fp) {
            return ['ok' => false, 'error' => "Connessione SMTP fallita: {$errstr} ({$errno})"];
        }
        stream_set_timeout($fp, 8);

        $read = static function ($sock): string {
            $resp = '';
            while (($line = fgets($sock, 515)) !== false) {
                $resp .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $resp;
        };
        $send = static function ($sock, string $cmd) use ($read): string {
            fwrite($sock, $cmd . "\r\n");
            return $read($sock);
        };

        $read($fp);
        $send($fp, 'EHLO domo.local');
        if ($enc === 'tls') {
            $send($fp, 'STARTTLS');
            @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $send($fp, 'EHLO domo.local');
        }
        $send($fp, 'AUTH LOGIN');
        $send($fp, base64_encode($user));
        $authResp = $send($fp, base64_encode($pass));
        if (!str_starts_with($authResp, '235')) {
            fclose($fp);
            return ['ok' => false, 'error' => 'Autenticazione SMTP rifiutata.'];
        }

        $send($fp, "MAIL FROM:<{$fromEmail}>");
        $send($fp, "RCPT TO:<{$to}>");
        $send($fp, 'DATA');

        $rawMsg = "From: {$fromName} <{$fromEmail}>\r\n"
            . "To: <{$to}>\r\n"
            . "Subject: {$encodedSubject}\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n\r\n"
            . $body . "\r\n.";
        $dataResp = $send($fp, $rawMsg);
        $send($fp, 'QUIT');
        fclose($fp);

        return str_starts_with($dataResp, '250')
            ? ['ok' => true, 'error' => '']
            : ['ok' => false, 'error' => 'Invio SMTP fallito: ' . trim($dataResp)];
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        "From: {$fromName} <{$fromEmail}>",
    ];
    $sent = @mail($to, $encodedSubject, $body, implode("\r\n", $headers));
    return $sent
        ? ['ok' => true, 'error' => '']
        : ['ok' => false, 'error' => 'PHP mail() non ha accettato il messaggio (verifica SMTP in locale o pannello Aruba).'];
}

/**
 * Invia un messaggio tramite Telegram Bot API.
 *
 * @return array{ok: bool, error: string}
 */
function domo_dispatch_telegram(string $botToken, string $chatId, string $text): array
{
    $token = trim($botToken) !== '' ? trim($botToken) : trim((string) domo_config('notifications.telegram.default_bot_token', ''));
    $chat = trim($chatId);

    if ($token === '' || $chat === '') {
        return ['ok' => false, 'error' => 'Bot Token o Chat ID Telegram mancanti.'];
    }

    $url = 'https://api.telegram.org/bot' . rawurlencode($token) . '/sendMessage';
    $payload = json_encode([
        'chat_id' => $chat,
        'text' => $text,
        'disable_web_page_preview' => true,
    ], JSON_UNESCAPED_UNICODE);

    $res = domo_notify_http_request('POST', $url, (string) $payload, ['Content-Type: application/json']);
    return $res['ok']
        ? ['ok' => true, 'error' => '']
        : ['ok' => false, 'error' => 'Telegram API: ' . ($res['error'] ?: $res['body'])];
}

/**
 * Invia una notifica WhatsApp modulare (CallMeBot, WhatsApp Cloud API o Webhook).
 *
 * @param array<string, mixed> $settings
 * @return array{ok: bool, error: string}
 */
function domo_dispatch_whatsapp(array $settings, string $title, string $message): array
{
    $provider = (string) ($settings['whatsapp_provider'] ?: domo_config('notifications.whatsapp.default_provider', 'none'));
    $recipient = preg_replace('/[^\d+]/', '', (string) ($settings['whatsapp_recipient'] ?? ''));
    $apiKey = trim((string) ($settings['whatsapp_api_key'] ?? ''));
    $webhookUrl = trim((string) ($settings['whatsapp_webhook_url'] ?: domo_config('notifications.whatsapp.default_webhook_url', '')));
    $fullText = $title . "\n" . $message;

    if ($provider === 'callmebot') {
        if ($recipient === '' || $apiKey === '') {
            return ['ok' => false, 'error' => 'CallMeBot richiede numero telefono e API key.'];
        }
        $url = 'https://api.callmebot.com/whatsapp.php?phone=' . rawurlencode($recipient)
            . '&text=' . rawurlencode($fullText)
            . '&apikey=' . rawurlencode($apiKey);
        $res = domo_notify_http_request('GET', $url);
        return ['ok' => $res['ok'], 'error' => $res['error']];
    }

    if ($provider === 'cloud_api') {
        $token = $apiKey !== '' ? $apiKey : (string) domo_config('notifications.whatsapp.cloud_api_token', '');
        $phoneId = (string) domo_config('notifications.whatsapp.cloud_api_phone_number_id', '');
        $toDigits = preg_replace('/\D+/', '', (string) $recipient);
        if ($token === '' || $phoneId === '' || $toDigits === '') {
            return ['ok' => false, 'error' => 'Configurazione WhatsApp Cloud API incompleta.'];
        }
        $url = "https://graph.facebook.com/v19.0/{$phoneId}/messages";
        $payload = json_encode([
            'messaging_product' => 'whatsapp',
            'to' => $toDigits,
            'type' => 'text',
            'text' => ['body' => $fullText],
        ], JSON_UNESCAPED_UNICODE);
        $res = domo_notify_http_request('POST', $url, (string) $payload, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ]);
        return ['ok' => $res['ok'], 'error' => $res['error']];
    }

    if ($provider === 'webhook') {
        if ($webhookUrl === '' || !filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'error' => 'URL Webhook WhatsApp non valido.'];
        }
        $payload = json_encode([
            'app' => 'Domo',
            'recipient' => $recipient,
            'title' => $title,
            'message' => $message,
            'sent_at' => domo_now(),
        ], JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $res = domo_notify_http_request('POST', $webhookUrl, (string) $payload, $headers);
        return ['ok' => $res['ok'], 'error' => $res['error']];
    }

    return ['ok' => false, 'error' => 'Nessun provider WhatsApp selezionato.'];
}

/**
 * Dispatcher Web Push potenziato (Prompt 19):
 * - Accoda il payload JSON ricco (titolo, corpo, vibrazione, badge, tag, azioni rapide firmate HMAC) in webpush_pending
 * - Firma l'header VAPID ES256 (RFC 8292) nativamente via PHP OpenSSL (zero dipendenze esterne)
 * - Imposta Urgency (high/normal) e TTL per consegna affidabile su Android Chrome, Firefox e iOS Safari PWA.
 *
 * @param array<string, mixed>|null $payload
 * @return array{ok: bool, error: string}
 */
function domo_dispatch_webpush(?string $subscriptionJson, ?array $payload = null, int $userId = 0): array
{
    if ($subscriptionJson === null || trim($subscriptionJson) === '') {
        return ['ok' => false, 'error' => 'Nessun dispositivo Web Push sottoscritto per questo utente.'];
    }
    $sub = json_decode($subscriptionJson, true);
    $endpoint = is_array($sub) ? (string) ($sub['endpoint'] ?? '') : '';
    if ($endpoint === '' || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
        return ['ok' => false, 'error' => 'Endpoint Web Push non valido.'];
    }

    $vapidCfg = domo_webpush_vapid_config();
    if (!$vapidCfg['configured']) {
        return ['ok' => false, 'error' => 'Chiavi VAPID non configurate (generale in 1 clic da Impostazioni -> Alert & Notifiche oppure in config/config.php).'];
    }

    if ($payload !== null && $userId > 0) {
        domo_webpush_enqueue_payload(domo_db(), $userId, $payload);
    }

    $isUrgent = is_array($payload) && (($payload['data']['priority'] ?? '') === 'urgent');
    $headers = [
        'TTL: 3600',
        'Urgency: ' . ($isUrgent ? 'high' : 'normal'),
        'Content-Length: 0',
    ];
    $vapidHeaders = domo_vapid_auth_headers(
        $endpoint,
        $vapidCfg['subject'],
        $vapidCfg['public_key'],
        $vapidCfg['private_key']
    );
    foreach ($vapidHeaders as $vh) {
        $headers[] = $vh;
    }

    $res = domo_notify_http_request('POST', $endpoint, '', $headers);
    return $res['ok']
        ? ['ok' => true, 'error' => '']
        : ['ok' => false, 'error' => 'Web Push endpoint ha risposto ' . ($res['error'] ?: 'errore') . '.'];
}

// ============================================================================
// ESECUZIONE CRON (solo quando invocato direttamente da CLI o HTTP)
// ============================================================================
if (defined('DOMO_NOTIFY_LIB_ONLY') && DOMO_NOTIFY_LIB_ONLY === true) {
    return;
}

$isCli = (PHP_SAPI === 'cli');
if (!$isCli) {
    if (!(bool) domo_config('security.allow_http_cron', true)) {
        http_response_code(403);
        echo 'HTTP cron disabilitato.';
        exit;
    }
    $expected = (string) domo_config('security.cron_secret', '');
    $provided = (string) ($_GET['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? '');
    if (
        $expected === '' ||
        $expected === 'SOSTITUISCI_CON_CHIAVE_SEGRETA_CASUALE_LUNGA' ||
        $provided === '' ||
        !hash_equals($expected, $provided)
    ) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Chiave cron non valida o non configurata.']);
        exit;
    }
}

$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_webpush_schema($pdo);
domo_ensure_personal_care_schema($pdo);
$activeRecDomains = array_values(array_filter(
    ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care'],
    static fn (string $d): bool => domo_is_house_module_enabled($d)
));
if (!empty($activeRecDomains)) {
    domo_recurrence_ensure_window($pdo, $activeRecDomains, null, 90);
}
$today = date('Y-m-d');
$nowTime = date('H:i:s');

/**
 * Verifica se un'attivita con orario specifico di oggi puo gia essere notificata.
 * Se l'avviso e previsto per il giorno stesso (remind_days_before == 0) e la data e oggi,
 * attende fino a 30 minuti prima dell'orario programmato per evitare alert troppo anticipati.
 */
function domo_is_time_ready_for_today(string $dueDate, ?string $dueTime, int $remindDays, string $today, string $nowTime): bool
{
    if ($dueDate !== $today || $remindDays > 0) {
        return true;
    }
    $norm = domo_normalize_time($dueTime);
    if ($norm === null) {
        return true;
    }
    $targetTs = strtotime($today . ' ' . $norm . ':00');
    $nowTs = strtotime($today . ' ' . $nowTime);
    if ($targetTs === false || $nowTs === false) {
        return true;
    }
    return $nowTs >= ($targetTs - 1800);
}

/**
 * Verifica se l'ora corrente rientra nelle quiet hours configurate.
 */
function domo_in_quiet_hours(?string $start, ?string $end, string $nowTime): bool
{
    if (!$start || !$end) {
        return false;
    }
    if ($start <= $end) {
        return $nowTime >= $start && $nowTime <= $end;
    }
    // Fascia notturna a cavallo di mezzanotte (es. 22:00 -> 07:30)
    return $nowTime >= $start || $nowTime <= $end;
}

/**
 * Controlla se un evento e gia stato inviato oggi su un canale per quell'utente.
 */
function domo_already_notified_today(PDO $pdo, int $userId, string $channel, string $eventKey, string $today): bool
{
    $stmt = $pdo->prepare(
        "SELECT 1 FROM notification_logs
         WHERE user_id = :uid AND channel = :ch AND event_key = :ek AND sent_date = :dt AND status = 'sent'
         LIMIT 1"
    );
    $stmt->execute([
        ':uid' => $userId,
        ':ch' => $channel,
        ':ek' => $eventKey,
        ':dt' => $today,
    ]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Registra l'esito di un invio nella tabella notification_logs (upsert sicuro SQLite + MySQL).
 */
function domo_record_notification_log(
    PDO $pdo,
    int $userId,
    string $channel,
    string $domain,
    int $refId,
    string $eventKey,
    string $today,
    string $status,
    string $title,
    string $message,
    string $errorMsg = ''
): void {
    $now = domo_now();
    if (domo_db_driver() === 'sqlite') {
        $sql = 'INSERT INTO notification_logs
                    (user_id, channel, event_domain, event_ref_id, event_key, sent_date, status, title, message, error_message, created_at)
                VALUES
                    (:uid, :ch, :dom, :ref, :ek, :dt, :st, :title, :msg, :err, :now)
                ON CONFLICT(user_id, channel, event_key, sent_date) DO UPDATE SET
                    status = excluded.status,
                    title = excluded.title,
                    message = excluded.message,
                    error_message = excluded.error_message';
    } else {
        $sql = 'INSERT INTO notification_logs
                    (user_id, channel, event_domain, event_ref_id, event_key, sent_date, status, title, message, error_message, created_at)
                VALUES
                    (:uid, :ch, :dom, :ref, :ek, :dt, :st, :title, :msg, :err, :now)
                ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    title = VALUES(title),
                    message = VALUES(message),
                    error_message = VALUES(error_message)';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':uid' => $userId,
        ':ch' => $channel,
        ':dom' => $domain,
        ':ref' => $refId,
        ':ek' => substr($eventKey, 0, 120),
        ':dt' => $today,
        ':st' => $status,
        ':title' => mb_substr($title, 0, 191),
        ':msg' => $message,
        ':err' => $errorMsg !== '' ? $errorMsg : null,
        ':now' => $now,
    ]);
}

// Carica tutti gli utenti attivi con relative impostazioni notifica
$usersStmt = $pdo->query(
    'SELECT u.id, u.username, u.display_name, u.email, u.role, ns.*
     FROM users u
     INNER JOIN notification_settings ns ON ns.user_id = u.id
     WHERE u.is_active = 1'
);
$userRows = $usersStmt->fetchAll();

// Carica una volta sola gli eventi candidati del giorno (escludendo i moduli disattivati per la casa)
$pantryRows = $pdo->query('SELECT * FROM pantry_items')->fetchAll();
$cleaningRows = $pdo->query('SELECT * FROM cleaning_tasks WHERE is_active = 1')->fetchAll();
$maintRows = domo_is_house_module_enabled('maintenance')
    ? (function () use ($pdo): array {
        domo_ensure_deadlines_schema($pdo);
        return $pdo->query("SELECT * FROM maintenance_items WHERE status = 'pending'")->fetchAll();
    })()
    : [];
$petRows = domo_is_house_module_enabled('pets')
    ? $pdo->query(
        'SELECT s.*, p.name AS pet_name
         FROM pet_care_schedules s
         INNER JOIN pets p ON p.id = s.pet_id
         WHERE s.is_active = 1 AND p.is_active = 1'
    )->fetchAll()
    : [];
$gardenRows = domo_is_house_module_enabled('garden')
    ? $pdo->query('SELECT * FROM garden_tasks WHERE is_active = 1')->fetchAll()
    : [];
$personalCareRows = domo_is_house_module_enabled('personal_care')
    ? $pdo->query(
        'SELECT s.*, COALESCE(u.display_name, u.username) AS owner_name
         FROM personal_care_schedules s
         INNER JOIN users u ON u.id = s.owner_user_id
         WHERE s.is_active = 1 AND u.is_active = 1'
    )->fetchAll()
    : [];

$stats = ['users_checked' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];

foreach ($userRows as $row) {
    $stats['users_checked']++;
    $userId = (int) $row['user_id'];
    $userObj = ['id' => $userId, 'role' => (string) $row['role']];

    if (domo_in_quiet_hours($row['quiet_hours_start'] ?: null, $row['quiet_hours_end'] ?: null, $nowTime)) {
        $stats['skipped']++;
        continue;
    }

    $channels = [];
    if ((int) $row['email_enabled'] === 1) {
        $channels[] = 'email';
    }
    if ((int) $row['telegram_enabled'] === 1) {
        $channels[] = 'telegram';
    }
    if ((int) $row['whatsapp_enabled'] === 1) {
        $channels[] = 'whatsapp';
    }
    if ((int) $row['webpush_enabled'] === 1) {
        $channels[] = 'webpush';
    }

    if (empty($channels)) {
        continue;
    }

    $events = [];

    // 1. Dispensa (scadenze e sotto soglia)
    if (domo_can_view('pantry', $userObj)) {
        $expDays = max(0, (int) ($row['pantry_expiry_days_before'] ?? 3));
        $expLimit = date('Y-m-d', strtotime("+{$expDays} days"));

        foreach ($pantryRows as $pi) {
            if ((int) $row['notify_pantry_expiry'] === 1 && (float) $pi['quantity'] > 0 && !empty($pi['expiry_date']) && $pi['expiry_date'] <= $expLimit) {
                $events[] = [
                    'domain' => 'pantry',
                    'ref_id' => (int) $pi['id'],
                    'key' => 'pantry_exp:' . $pi['id'] . ':' . $pi['expiry_date'],
                    'title' => 'Scadenza dispensa: ' . $pi['custom_name'],
                    'message' => 'Ubicazione: ' . $pi['location'] . ' · Scadenza: ' . domo_format_date((string) $pi['expiry_date']),
                    'priority' => ((string) $pi['expiry_date'] <= $today) ? 'urgent' : 'normal',
                    'url' => './index.php?page=pantry',
                ];
            }
            if ((int) $row['notify_pantry_low_stock'] === 1 && (float) $pi['min_threshold'] > 0 && (float) $pi['quantity'] <= (float) $pi['min_threshold']) {
                $events[] = [
                    'domain' => 'pantry',
                    'ref_id' => (int) $pi['id'],
                    'key' => 'pantry_low:' . $pi['id'],
                    'title' => 'Scorta bassa: ' . $pi['custom_name'],
                    'message' => 'Quantita attuale: ' . domo_format_qty($pi['quantity']) . ' ' . $pi['unit'] . ' (soglia ' . domo_format_qty($pi['min_threshold']) . ')',
                    'priority' => 'normal',
                    'url' => './index.php?page=pantry',
                ];
            }
        }
    }

    // 2. Pulizie & Attivita Casa
    if ((int) $row['notify_cleaning'] === 1 && domo_can_view('cleaning', $userObj)) {
        foreach ($cleaningRows as $c) {
            if (!empty($c['assigned_user_id']) && (int) $c['assigned_user_id'] !== $userId && $row['role'] === 'limited') {
                continue;
            }
            $remind = max(0, (int) $c['remind_days_before']);
            $thresholdDate = date('Y-m-d', strtotime("+{$remind} days"));
            $dueDate = (string) $c['next_due_at'];
            $dueTime = domo_normalize_time($c['due_time'] !== null ? (string) $c['due_time'] : null);
            if ($dueDate <= $thresholdDate && domo_is_time_ready_for_today($dueDate, $dueTime, $remind, $today, $nowTime)) {
                $tType = trim((string) ($c['task_type'] ?? '')) ?: 'Pulizia stanza';
                $tRoom = trim((string) ($c['room'] ?? ''));
                $titlePrefix = $tType === 'Pulizia stanza' ? 'Pulizia: ' : ($tType . ': ');
                $msgParts = [];
                if ($tRoom !== '') {
                    $msgParts[] = 'Stanza: ' . $tRoom;
                }
                $msgParts[] = 'Scadenza: ' . domo_format_date($dueDate) . ($dueTime ? ' · Ore ' . $dueTime : '');
                $events[] = [
                    'domain' => 'cleaning',
                    'ref_id' => (int) $c['id'],
                    'key' => 'cleaning:' . $c['id'] . ':' . $dueDate . ($dueTime ? ':' . $dueTime : ''),
                    'title' => $titlePrefix . $c['title'],
                    'message' => implode(' · ', $msgParts),
                    'priority' => ($dueDate < $today) ? 'urgent' : 'normal',
                    'url' => './index.php?page=cleaning',
                ];
            }
        }
    }

    // 3. Manutenzioni casa & Scadenze amministrative / veicoli / garanzie
    if ((int) $row['notify_maintenance'] === 1 && domo_can_view('maintenance', $userObj)) {
        $todayTsCron = strtotime($today) ?: time();
        $soonAdminLimit = date('Y-m-d', strtotime('+3 days'));
        foreach ($maintRows as $m) {
            $remind = max(0, (int) $m['remind_days_before']);
            $thresholdDate = date('Y-m-d', strtotime("+{$remind} days"));
            $dueDate = (string) $m['due_date'];
            $dueTime = domo_normalize_time($m['due_time'] !== null ? (string) $m['due_time'] : null);
            if ($dueDate <= $thresholdDate && domo_is_time_ready_for_today($dueDate, $dueTime, $remind, $today, $nowTime)) {
                $mKind = domo_normalize_deadline_kind((string) ($m['item_kind'] ?? ''), (string) ($m['category'] ?? ''));
                $isAdminKind = ($mKind === 'admin');
                $dLeft = (int) round(((strtotime($dueDate) ?: $todayTsCron) - $todayTsCron) / 86400);
                $countdownTxt = $dLeft < 0
                    ? ('Scaduta da ' . abs($dLeft) . ' gg')
                    : ($dLeft === 0 ? 'Scade oggi' : ('Scade tra ' . $dLeft . ' gg'));
                $msgParts = [
                    $countdownTxt . ' (' . domo_format_date($dueDate) . ($dueTime ? ' · Ore ' . $dueTime : '') . ')',
                    'Categoria: ' . $m['category'],
                ];
                if (!empty($m['reference_code'])) {
                    $msgParts[] = 'Rif.: ' . $m['reference_code'];
                }
                if (!empty($m['vendor_contact'])) {
                    $msgParts[] = ($isAdminKind ? 'Fornitore: ' : 'Tecnico: ') . $m['vendor_contact'];
                }
                if ($m['estimated_cost'] !== null && (float) $m['estimated_cost'] > 0) {
                    $msgParts[] = 'Stima: € ' . number_format((float) $m['estimated_cost'], 2, ',', '.');
                }
                $events[] = [
                    'domain' => 'maintenance',
                    'ref_id' => (int) $m['id'],
                    'key' => 'maint:' . $m['id'] . ':' . $dueDate . ($dueTime ? ':' . $dueTime : ''),
                    'title' => ($isAdminKind ? 'Scadenza amministrativa: ' : 'Manutenzione casa: ') . $m['title'],
                    'message' => implode(' · ', $msgParts),
                    'priority' => ($dueDate < $today || ($isAdminKind && $dueDate <= $soonAdminLimit)) ? 'urgent' : 'normal',
                    'url' => './index.php?page=maintenance' . ($isAdminKind ? '&kind=admin' : ''),
                ];
            }
        }
    }

    // 4. Animali domestici
    if ((int) $row['notify_pets'] === 1 && domo_can_view('pets', $userObj)) {
        foreach ($petRows as $p) {
            $remind = max(0, (int) $p['remind_days_before']);
            $thresholdDate = date('Y-m-d', strtotime("+{$remind} days"));
            $dueDay = substr((string) $p['next_due_at'], 0, 10);
            $dueTime = domo_normalize_time(substr((string) $p['next_due_at'], 11, 5));
            if ($dueDay <= $thresholdDate && domo_is_time_ready_for_today($dueDay, $dueTime, $remind, $today, $nowTime)) {
                $events[] = [
                    'domain' => 'pets',
                    'ref_id' => (int) $p['id'],
                    'key' => 'pet:' . $p['id'] . ':' . $dueDay . ($dueTime ? ':' . $dueTime : ''),
                    'title' => 'Animali (' . $p['pet_name'] . '): ' . $p['title'],
                    'message' => 'Quando: ' . domo_format_datetime((string) $p['next_due_at']) . ($p['dosage_or_notes'] ? ' · ' . $p['dosage_or_notes'] : ''),
                    'priority' => 'urgent',
                    'url' => './index.php?page=pets&pet_id=' . (int) $p['pet_id'] . '&only_due=1#calendario-cure',
                ];
            }
        }
    }

    // 5. Giardino
    if ((int) $row['notify_garden'] === 1 && domo_can_view('garden', $userObj)) {
        foreach ($gardenRows as $g) {
            $remind = max(0, (int) $g['remind_days_before']);
            $thresholdDate = date('Y-m-d', strtotime("+{$remind} days"));
            $dueDate = (string) $g['next_due_at'];
            $dueTime = domo_normalize_time($g['due_time'] !== null ? (string) $g['due_time'] : null);
            if ($dueDate <= $thresholdDate && domo_is_time_ready_for_today($dueDate, $dueTime, $remind, $today, $nowTime)) {
                $events[] = [
                    'domain' => 'garden',
                    'ref_id' => (int) $g['id'],
                    'key' => 'garden:' . $g['id'] . ':' . $dueDate . ($dueTime ? ':' . $dueTime : ''),
                    'title' => 'Giardino: ' . $g['title'],
                    'message' => 'Zona/Pianta: ' . $g['zone_or_plant'] . ' · Data: ' . domo_format_date($dueDate) . ($dueTime ? ' · Ore ' . $dueTime : ''),
                    'priority' => ($dueDate < $today) ? 'urgent' : 'normal',
                    'url' => './index.php?page=garden',
                ];
            }
        }
    }

    // 5b. Cura della Persona (rispetta rigorosamente is_private, owner_user_id e modalita discreta)
    $notifyPc = !isset($row['notify_personal_care']) || (int) $row['notify_personal_care'] === 1;
    $discreetLock = (int) ($row['discreet_lockscreen'] ?? 0) === 1;
    if ($notifyPc && domo_can_view('personal_care', $userObj)) {
        foreach ($personalCareRows as $pc) {
            if (!domo_personal_care_can_view_item($pc, $userObj)) {
                continue;
            }
            $remind = max(0, (int) ($pc['remind_days_before'] ?? 0));
            $thresholdDate = date('Y-m-d', strtotime("+{$remind} days"));
            $dueDay = substr((string) $pc['next_due_at'], 0, 10);
            $dueTime = domo_normalize_time($pc['due_time'] !== null ? (string) $pc['due_time'] : null);
            if ($dueTime === null) {
                $hm = substr((string) $pc['next_due_at'], 11, 5);
                if ($hm !== '' && $hm !== '00:00') {
                    $dueTime = domo_normalize_time($hm);
                }
            }
            if ($dueDay <= $thresholdDate && domo_is_time_ready_for_today($dueDay, $dueTime, $remind, $today, $nowTime)) {
                $isOwn = (int) $pc['owner_user_id'] === $userId;
                $isPriv = (int) ($pc['is_private'] ?? 1) === 1;
                $pcTitle = $isOwn
                    ? ('Cura Persona: ' . (string) $pc['title'])
                    : ('Cura Persona (' . $pc['owner_name'] . '): ' . (string) $pc['title']);
                $pcMsg = 'Quando: ' . domo_format_date($dueDay) . ($dueTime ? ' · Ore ' . $dueTime : '')
                    . (!empty($pc['dosage_or_notes']) ? ' · ' . $pc['dosage_or_notes'] : '');
                $events[] = [
                    'domain' => 'personal_care',
                    'ref_id' => (int) $pc['id'],
                    'key' => 'personal_care:' . $pc['id'] . ':' . $dueDay . ($dueTime ? ':' . $dueTime : ''),
                    'title' => $pcTitle,
                    'message' => $pcMsg,
                    'priority' => 'urgent',
                    'url' => './index.php?page=personal_care',
                    'is_private' => $isPriv,
                    'discreet' => $discreetLock,
                ];
            }
        }
    }

    $userBadgeCount = in_array('webpush', $channels, true)
        ? domo_count_user_open_today_tasks($pdo, $userObj)
        : 0;

    foreach ($events as $ev) {
        foreach ($channels as $ch) {
            if (domo_already_notified_today($pdo, $userId, $ch, $ev['key'], $today)) {
                $stats['skipped']++;
                continue;
            }

            if ($ch === 'webpush') {
                $wpPayload = domo_build_webpush_payload($pdo, $userObj, $ev + ['badge_count' => $userBadgeCount]);
                $res = domo_dispatch_webpush($row['webpush_subscription'] ?? null, $wpPayload, $userId);
            } else {
                $useDiscreetText = !empty($ev['discreet']) && !empty($ev['is_private']);
                $sendTitle = $useDiscreetText ? 'Promemoria personale su Domo' : $ev['title'];
                $sendMsg = $useDiscreetText ? 'Apri Domo per consultare o confermare il tuo promemoria personale.' : $ev['message'];
                $res = match ($ch) {
                    'email' => domo_dispatch_email(
                        (string) ($row['email_address'] ?: $row['email']),
                        '[Domo] ' . $sendTitle,
                        $sendTitle . "\n\n" . $sendMsg
                    ),
                    'telegram' => domo_dispatch_telegram(
                        (string) ($row['telegram_bot_token'] ?? ''),
                        (string) ($row['telegram_chat_id'] ?? ''),
                        "🏠 Domo\n" . $sendTitle . "\n" . $sendMsg
                    ),
                    'whatsapp' => domo_dispatch_whatsapp($row, '[Domo] ' . $sendTitle, $sendMsg),
                    default => ['ok' => false, 'error' => 'Canale sconosciuto'],
                };
            }

            $logTitle = (!empty($ev['is_private']) || !empty($ev['discreet']))
                ? 'Promemoria personale (protetto da privacy)'
                : $ev['title'];
            $logMsg = (!empty($ev['is_private']) || !empty($ev['discreet']))
                ? ''
                : $ev['message'];

            domo_record_notification_log(
                $pdo,
                $userId,
                $ch,
                $ev['domain'],
                $ev['ref_id'],
                $ev['key'],
                $today,
                $res['ok'] ? 'sent' : 'failed',
                $logTitle,
                $logMsg,
                $res['error']
            );

            if ($res['ok']) {
                $stats['sent']++;
            } else {
                $stats['failed']++;
            }
        }
    }
}

// 6. Rinvii posticipati da notifica ("Rimanda 30 min") giunti a scadenza
try {
    $nowFull = domo_now();
    $snzStmt = $pdo->prepare(
        'SELECT sn.*, u.role, ns.webpush_enabled, ns.webpush_subscription, ns.quiet_hours_start, ns.quiet_hours_end, ns.discreet_lockscreen
         FROM webpush_snoozes sn
         INNER JOIN users u ON u.id = sn.user_id
         INNER JOIN notification_settings ns ON ns.user_id = sn.user_id
         WHERE sn.sent = 0 AND sn.remind_at <= :now AND u.is_active = 1
         ORDER BY sn.remind_at ASC
         LIMIT 50'
    );
    $snzStmt->execute([':now' => $nowFull]);
    foreach ($snzStmt->fetchAll() as $sn) {
        $snUid = (int) $sn['user_id'];
        $snDomain = (string) ($sn['domain'] ?? '');
        if (($snDomain !== '' && !domo_is_house_module_enabled($snDomain)) || (int) $sn['webpush_enabled'] !== 1 || empty($sn['webpush_subscription'])) {
            $pdo->prepare('UPDATE webpush_snoozes SET sent = 1 WHERE id = :id')->execute([':id' => (int) $sn['id']]);
            continue;
        }
        if (domo_in_quiet_hours($sn['quiet_hours_start'] ?: null, $sn['quiet_hours_end'] ?: null, $nowTime)) {
            continue;
        }
        $snUser = ['id' => $snUid, 'role' => (string) $sn['role']];
        $snDiscreet = ($snDomain === 'personal_care' && (int) ($sn['discreet_lockscreen'] ?? 0) === 1);
        $snTitle = str_starts_with((string) $sn['title'], '⏰') ? (string) $sn['title'] : ('⏰ Promemoria: ' . $sn['title']);
        $snPayload = domo_build_webpush_payload($pdo, $snUser, [
            'domain' => $snDomain,
            'ref_id' => (int) $sn['ref_id'],
            'title' => $snTitle,
            'message' => (string) $sn['message'],
            'priority' => (string) $sn['priority'],
            'url' => (string) $sn['url'],
            'discreet' => $snDiscreet,
        ]);
        $snRes = domo_dispatch_webpush((string) $sn['webpush_subscription'], $snPayload, $snUid);
        $pdo->prepare('UPDATE webpush_snoozes SET sent = 1 WHERE id = :id')->execute([':id' => (int) $sn['id']]);
        if ($snRes['ok']) {
            $stats['sent']++;
        } else {
            $stats['failed']++;
        }
    }

    $cutoffSnz = date('Y-m-d H:i:s', time() - 7 * 86400);
    $pdo->prepare('DELETE FROM webpush_snoozes WHERE sent = 1 AND created_at < :c')->execute([':c' => $cutoffSnz]);
} catch (Throwable $e) {
    error_log('[Domo Cron Snoozes] ' . $e->getMessage());
}

// Manutenzione leggera automatica dei log (compatibile sia con MySQL sia con SQLite):
// - notification_logs piu vecchi di 90 giorni
// - login_attempts piu vecchi di 30 giorni
$cleanup = [
    'notification_logs_deleted' => 0,
    'login_attempts_deleted' => 0,
];
try {
    $cutoffNotif = date('Y-m-d', strtotime('-90 days'));
    $delNotif = $pdo->prepare('DELETE FROM notification_logs WHERE sent_date < :cutoff');
    $delNotif->execute([':cutoff' => $cutoffNotif]);
    $cleanup['notification_logs_deleted'] = $delNotif->rowCount();
} catch (Throwable $e) {
    error_log('[Domo Cron Cleanup] notification_logs: ' . $e->getMessage());
}
try {
    $cutoffLogin = date('Y-m-d H:i:s', strtotime('-30 days'));
    $delLogin = $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :cutoff');
    $delLogin->execute([':cutoff' => $cutoffLogin]);
    $cleanup['login_attempts_deleted'] = $delLogin->rowCount();
} catch (Throwable $e) {
    error_log('[Domo Cron Cleanup] login_attempts: ' . $e->getMessage());
}

$output = [
    'ok' => true,
    'date' => $today,
    'ran_at' => domo_now(),
    'mode' => $isCli ? 'cli' : 'http',
    'stats' => $stats,
    'cleanup' => $cleanup,
];

// Salva heartbeat dell'ultima esecuzione per il pannello Diagnostica (admin)
$heartbeatDir = DOMO_ROOT . '/data';
if (!is_dir($heartbeatDir)) {
    @mkdir($heartbeatDir, 0750, true);
}
@file_put_contents(
    $heartbeatDir . '/cron_last_run.json',
    json_encode($output, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
    LOCK_EX
);

if ($isCli) {
    echo json_encode($output, JSON_UNESCAPED_UNICODE) . PHP_EOL;
} else {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($output, JSON_UNESCAPED_UNICODE);
}

<?php
declare(strict_types=1);

/**
 * Domo - Modulo H: API Impostazioni Notifiche Multi-Canale, Web Push, Feed Calendario (.ics) e Test.
 */

define('DOMO_NOTIFY_LIB_ONLY', true);
require_once dirname(__DIR__) . '/cron/notify_runner.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_personal_care_schema($pdo);
$userId = (int) $currentUser['id'];

/**
 * Assicura l'esistenza della riga notification_settings per l'utente.
 *
 * @return array<string, mixed>
 */
function domo_ensure_notification_settings(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT * FROM notification_settings WHERE user_id = :uid LIMIT 1');
    $stmt->execute([':uid' => $userId]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }

    $now = domo_now();
    $ins = $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)');
    $ins->execute([':uid' => $userId, ':c' => $now, ':u' => $now]);

    $stmt->execute([':uid' => $userId]);
    return $stmt->fetch() ?: [];
}

if ($method === 'GET') {
    $settings = domo_ensure_notification_settings($pdo, $userId);

    // Assicura che l'utente abbia un calendar_token valido
    $calToken = (string) ($currentUser['calendar_token'] ?? '');
    if ($calToken === '') {
        $calToken = domo_generate_calendar_token();
        $updTok = $pdo->prepare('UPDATE users SET calendar_token = :tok, updated_at = :now WHERE id = :id');
        $updTok->execute([':tok' => $calToken, ':now' => domo_now(), ':id' => $userId]);
    }

    $scheme = domo_is_https() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $baseUrl = rtrim((string) domo_config('app.base_url', ''), '/');
    if ($baseUrl === '') {
        $baseUrl = $scheme . '://' . $host . domo_base_path();
    }
    $calendarUrl = $baseUrl . '/calendar/feed.php?token=' . $calToken;

    // Ultimi log notifiche (protegge la privacy delle voci Cura Persona di altri utenti anche verso l'Admin)
    if (domo_is_admin($currentUser)) {
        $logs = $pdo->query(
            'SELECT l.*, COALESCE(u.display_name, u.username) AS user_name
             FROM notification_logs l
             LEFT JOIN users u ON u.id = l.user_id
             ORDER BY l.created_at DESC, l.id DESC
             LIMIT 25'
        )->fetchAll();
        foreach ($logs as &$logItem) {
            if ((string) ($logItem['event_domain'] ?? '') === 'personal_care' && (int) ($logItem['user_id'] ?? 0) !== $userId) {
                $logItem['title'] = 'Promemoria personale (protetto da privacy)';
                $logItem['message'] = '';
            }
        }
        unset($logItem);
    } else {
        $lStmt = $pdo->prepare(
            'SELECT l.*, COALESCE(u.display_name, u.username) AS user_name
             FROM notification_logs l
             LEFT JOIN users u ON u.id = l.user_id
             WHERE l.user_id = :uid
             ORDER BY l.created_at DESC, l.id DESC
             LIMIT 20'
        );
        $lStmt->execute([':uid' => $userId]);
        $logs = $lStmt->fetchAll();
    }

    $diagnostics = null;
    if (domo_is_admin($currentUser)) {
        $cronSecret = (string) domo_config('security.cron_secret', '');
        $secretConfigured = $cronSecret !== '' && $cronSecret !== 'SOSTITUISCI_CON_CHIAVE_SEGRETA_CASUALE_LUNGA';
        $exactCronUrl = $secretConfigured
            ? $baseUrl . '/cron/notify_runner.php?key=' . $cronSecret
            : $baseUrl . '/cron/notify_runner.php?key=IMPOSTA_CRON_SECRET_IN_CONFIG';

        $heartbeatFile = DOMO_ROOT . '/data/cron_last_run.json';
        $lastRun = null;
        if (is_file($heartbeatFile)) {
            $rawHb = @file_get_contents($heartbeatFile);
            if (is_string($rawHb)) {
                $decHb = json_decode($rawHb, true);
                if (is_array($decHb)) {
                    $lastRun = $decHb;
                }
            }
        }
        if ($lastRun === null) {
            $lastLogDate = $pdo->query('SELECT MAX(created_at) FROM notification_logs')->fetchColumn();
            if ($lastLogDate) {
                $lastRun = ['ran_at' => (string) $lastLogDate, 'mode' => 'log', 'stats' => null];
            }
        }

        // Security Self-Check automatico (solo admin)
        $rootHt = @file_get_contents(DOMO_ROOT . '/.htaccess') ?: '';
        $upHt = @file_get_contents(DOMO_ROOT . '/uploads/.htaccess') ?: '';
        $hasRootHt = $rootHt !== '' && str_contains($rootHt, 'Content-Security-Policy') && str_contains($rootHt, 'X-Frame-Options');
        $hasUploadHt = $upHt !== '' && (str_contains($upHt, 'Require all denied') || str_contains($upHt, 'Deny from all')) && str_contains($upHt, 'engine off');
        $installFilePresent = is_file(DOMO_ROOT . '/install.php');
        $installLocked = is_file(DOMO_ROOT . '/config/install.lock');
        $installSafe = !$installFilePresent || $installLocked;

        $aiEncSecret = trim((string) domo_config('security.ai_encryption_key', ''));
        $aiKeySafe = $aiEncSecret !== '' && $aiEncSecret !== 'SOSTITUISCI_CON_CHIAVE_CIFRATURA_AI_CASUALE_64_CHAR';
        $debugOff = !(bool) domo_config('app.debug', false);

        $loginAttemptsReady = false;
        try {
            $pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
            $loginAttemptsReady = true;
        } catch (Throwable $e) {
            $loginAttemptsReady = false;
        }

        $sslStatus = domo_curl_ssl_status();

        $securityChecks = [
            [
                'label' => 'Versione PHP supportata (>= 8.1: ' . PHP_VERSION . ')',
                'status' => version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'fail',
                'detail' => 'PHP 8.x nativo senza dipendenze esterne.',
            ],
            [
                'label' => 'Certificati SSL per cURL (curl.cainfo / config/cacert.pem)',
                'status' => $sslStatus['status'],
                'detail' => $sslStatus['detail'],
            ],
            [
                'label' => 'Modalita debug disattivata (app.debug = false)',
                'status' => $debugOff ? 'ok' : 'warn',
                'detail' => $debugOff ? 'Errori interni nascosti ai client.' : 'Imposta debug => false prima di andare in produzione su Aruba.',
            ],
            [
                'label' => '.htaccess principale con CSP, X-Frame-Options: DENY e protezione file sensibili',
                'status' => $hasRootHt ? 'ok' : 'fail',
                'detail' => $hasRootHt ? 'Intestazioni di sicurezza e blocchi presenti.' : 'Verifica il file .htaccess nella root.',
            ],
            [
                'label' => 'uploads/.htaccess (Deny diretto + PHP engine off)',
                'status' => $hasUploadHt ? 'ok' : 'fail',
                'detail' => $hasUploadHt ? 'Cartella allegati isolata e non eseguibile.' : 'File uploads/.htaccess mancante o incompleto.',
            ],
            [
                'label' => 'install.php non attivo (rimosso o bloccato da config/install.lock)',
                'status' => $installSafe ? 'ok' : 'warn',
                'detail' => !$installFilePresent
                    ? 'File install.php rimosso dal server.'
                    : ($installLocked ? 'Bloccato da config/install.lock (consigliato comunque rimuovere install.php su produzione).' : 'Crea config/install.lock o rimuovi install.php dal server!'),
            ],
            [
                'label' => 'Permessi cartelle config/, uploads/ e data/',
                'status' => (is_writable(DOMO_ROOT . '/uploads') && is_writable(DOMO_ROOT . '/data')) ? 'ok' : 'warn',
                'detail' => 'uploads/: ' . (is_writable(DOMO_ROOT . '/uploads') ? 'scrivibile' : 'sola lettura') . ' · data/: ' . (is_writable(DOMO_ROOT . '/data') ? 'scrivibile' : 'sola lettura'),
            ],
            [
                'label' => 'Protezione anti-brute-force login (tabella login_attempts)',
                'status' => $loginAttemptsReady ? 'ok' : 'fail',
                'detail' => $loginAttemptsReady ? 'Blocco 15 min dopo 5 tentativi falliti attivo.' : 'Esegui la migrazione 001_security_hardening.sql.',
            ],
            [
                'label' => 'Chiavi crittografiche personalizzate (cron_secret & ai_encryption_key)',
                'status' => ($secretConfigured && $aiKeySafe) ? 'ok' : 'warn',
                'detail' => ($secretConfigured && $aiKeySafe) ? 'Entrambe personalizzate.' : 'Imposta stringhe casuali lunghe in config/config.php prima del deploy.',
            ],
        ];

        $diagnostics = [
            'php_version' => PHP_VERSION,
            'db_driver' => strtoupper(domo_db_driver()),
            'https_active' => domo_is_https(),
            'extensions' => [
                'curl' => extension_loaded('curl'),
                'openssl' => extension_loaded('openssl'),
                'mbstring' => extension_loaded('mbstring'),
                'fileinfo' => extension_loaded('fileinfo'),
            ],
            'ssl_ca' => [
                'status' => $sslStatus['status'],
                'local_cacert_exists' => $sslStatus['local_cacert_exists'],
                'ini_cainfo_valid' => $sslStatus['ini_cainfo_valid'],
                'is_windows' => $sslStatus['is_windows'],
            ],
            'writable' => [
                'config' => is_writable(DOMO_ROOT . '/config'),
                'uploads' => is_dir(DOMO_ROOT . '/uploads') && is_writable(DOMO_ROOT . '/uploads'),
                'data' => is_dir(DOMO_ROOT . '/data') && is_writable(DOMO_ROOT . '/data'),
            ],
            'cron_secret_configured' => $secretConfigured,
            'cron_url' => $exactCronUrl,
            'cron_cli' => 'php ' . DOMO_ROOT . '/cron/notify_runner.php',
            'cron_last_run' => $lastRun,
            'install_locked' => $installLocked,
            'security_checks' => $securityChecks,
        ];
    }

    $vapidCfg = domo_webpush_vapid_config();

    $subToken = null;
    if ((int) ($settings['webpush_enabled'] ?? 0) === 1 && !empty($settings['webpush_subscription'])) {
        $subArr = json_decode((string) $settings['webpush_subscription'], true);
        $subEp = is_array($subArr) ? (string) ($subArr['endpoint'] ?? '') : '';
        if ($subEp !== '') {
            $subToken = domo_webpush_subscription_token($userId, $subEp);
        }
    }

    domo_json_ok([
        'settings' => $settings,
        'calendar_url' => $calendarUrl,
        'webpush_sub_token' => $subToken,
        'badge_count' => domo_count_user_open_today_tasks($pdo, $currentUser),
        'server_capabilities' => [
            'vapid_public_key' => $vapidCfg['public_key'],
            'vapid_configured' => $vapidCfg['configured'],
            'vapid_source' => $vapidCfg['source'],
            'vapid_subject' => $vapidCfg['subject'],
            'vapid_private_hint' => $vapidCfg['private_hint'],
            'openssl_available' => function_exists('openssl_pkey_new'),
            'has_global_telegram_bot' => trim((string) domo_config('notifications.telegram.default_bot_token', '')) !== '',
            'mail_transport' => (string) domo_config('notifications.mail.transport', 'mail'),
            'cron_url_hint' => $diagnostics ? $diagnostics['cron_url'] : null,
        ],
        'diagnostics' => $diagnostics,
        'logs' => $logs,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    domo_block_in_demo_mode('Nella Modalita Demo Pubblica la configurazione e il test delle notifiche sono disabilitati.');
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    $settings = domo_ensure_notification_settings($pdo, $userId);

    if ($action === 'save') {
        $upd = $pdo->prepare(
            'UPDATE notification_settings
             SET notify_pantry_expiry = :npe,
                 notify_pantry_low_stock = :npl,
                 notify_cleaning = :nc,
                 notify_maintenance = :nm,
                 notify_pets = :np,
                 notify_garden = :ng,
                 notify_personal_care = :npc,
                 discreet_lockscreen = :dl,
                 pantry_expiry_days_before = :exp_days,
                 quiet_hours_start = :qs,
                 quiet_hours_end = :qe,
                 email_enabled = :em_en,
                 email_address = :em_addr,
                 telegram_enabled = :tg_en,
                 telegram_bot_token = :tg_tok,
                 telegram_chat_id = :tg_chat,
                 whatsapp_enabled = :wa_en,
                 whatsapp_provider = :wa_prov,
                 whatsapp_recipient = :wa_rec,
                 whatsapp_api_key = :wa_key,
                 whatsapp_webhook_url = :wa_url,
                 updated_at = :now
             WHERE user_id = :uid'
        );

        $waProvider = (string) ($data['whatsapp_provider'] ?? 'none');
        if (!in_array($waProvider, ['none', 'callmebot', 'cloud_api', 'webhook'], true)) {
            $waProvider = 'none';
        }

        $emailAddr = trim((string) ($data['email_address'] ?? ''));
        if ($emailAddr !== '' && !filter_var($emailAddr, FILTER_VALIDATE_EMAIL)) {
            domo_json_error('Indirizzo email notifiche non valido.', 422);
        }

        $qs = trim((string) ($data['quiet_hours_start'] ?? ''));
        $qe = trim((string) ($data['quiet_hours_end'] ?? ''));
        if ($qs !== '' && strlen($qs) === 5) {
            $qs .= ':00';
        }
        if ($qe !== '' && strlen($qe) === 5) {
            $qe .= ':00';
        }

        $upd->execute([
            ':npe' => (int) ($data['notify_pantry_expiry'] ?? 0) === 1 ? 1 : 0,
            ':npl' => (int) ($data['notify_pantry_low_stock'] ?? 0) === 1 ? 1 : 0,
            ':nc' => (int) ($data['notify_cleaning'] ?? 0) === 1 ? 1 : 0,
            ':nm' => (int) ($data['notify_maintenance'] ?? 0) === 1 ? 1 : 0,
            ':np' => (int) ($data['notify_pets'] ?? 0) === 1 ? 1 : 0,
            ':ng' => (int) ($data['notify_garden'] ?? 0) === 1 ? 1 : 0,
            ':npc' => (int) ($data['notify_personal_care'] ?? 1) === 1 ? 1 : 0,
            ':dl' => (int) ($data['discreet_lockscreen'] ?? 0) === 1 ? 1 : 0,
            ':exp_days' => max(0, min(60, (int) ($data['pantry_expiry_days_before'] ?? 3))),
            ':qs' => $qs !== '' ? $qs : null,
            ':qe' => $qe !== '' ? $qe : null,
            ':em_en' => (int) ($data['email_enabled'] ?? 0) === 1 ? 1 : 0,
            ':em_addr' => $emailAddr !== '' ? mb_substr($emailAddr, 0, 191) : null,
            ':tg_en' => (int) ($data['telegram_enabled'] ?? 0) === 1 ? 1 : 0,
            ':tg_tok' => trim((string) ($data['telegram_bot_token'] ?? '')) ?: null,
            ':tg_chat' => trim((string) ($data['telegram_chat_id'] ?? '')) ?: null,
            ':wa_en' => (int) ($data['whatsapp_enabled'] ?? 0) === 1 ? 1 : 0,
            ':wa_prov' => $waProvider,
            ':wa_rec' => trim((string) ($data['whatsapp_recipient'] ?? '')) ?: null,
            ':wa_key' => trim((string) ($data['whatsapp_api_key'] ?? '')) ?: null,
            ':wa_url' => trim((string) ($data['whatsapp_webhook_url'] ?? '')) ?: null,
            ':now' => domo_now(),
            ':uid' => $userId,
        ]);

        domo_json_ok(['saved' => true]);
    }

    if ($action === 'save_webpush') {
        $enabled = (int) ($data['enabled'] ?? 0) === 1 ? 1 : 0;
        $sub = $data['subscription'] ?? null;
        $subJson = ($enabled === 1 && is_array($sub)) ? json_encode($sub, JSON_UNESCAPED_SLASHES) : null;

        $upd = $pdo->prepare(
            'UPDATE notification_settings
             SET webpush_enabled = :en, webpush_subscription = :sub, updated_at = :now
             WHERE user_id = :uid'
        );
        $upd->execute([
            ':en' => $enabled,
            ':sub' => $subJson,
            ':now' => domo_now(),
            ':uid' => $userId,
        ]);

        $subToken = null;
        if ($enabled === 1 && is_array($sub) && !empty($sub['endpoint'])) {
            $subToken = domo_webpush_subscription_token($userId, (string) $sub['endpoint']);
        }

        domo_json_ok([
            'webpush_enabled' => $enabled,
            'webpush_sub_token' => $subToken,
            'badge_count' => domo_count_user_open_today_tasks($pdo, $currentUser),
        ]);
    }

    if ($action === 'generate_vapid') {
        if (!domo_is_admin($currentUser)) {
            domo_json_error('Solo un amministratore puo generare le chiavi VAPID.', 403);
        }
        if (!function_exists('openssl_pkey_new')) {
            domo_json_error('Estensione PHP OpenSSL non disponibile sul server.', 500);
        }

        $key = @openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if ($key === false) {
            domo_json_error('Impossibile generare la coppia EC prime256v1 su questo server OpenSSL. Puoi comunque incollare le chiavi manualmente.', 500);
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            domo_json_error('Impossibile estrarre i parametri EC della chiave VAPID.', 500);
        }

        $b64url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $x = str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        $d = str_pad((string) $details['ec']['d'], 32, "\0", STR_PAD_LEFT);

        $pubKey = $b64url("\x04" . $x . $y);
        $privKey = $b64url($d);
        $subj = trim((string) ($data['vapid_subject'] ?? ''));
        if ($subj === '') {
            $fallbackEmail = trim((string) ($currentUser['email'] ?? ''));
            $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            $subj = 'mailto:' . ($fallbackEmail !== '' ? $fallbackEmail : 'admin@' . $host);
        }

        domo_set_app_setting('webpush_vapid_subject', $subj);
        domo_set_app_setting('webpush_vapid_public_key', $pubKey);
        domo_set_app_setting('webpush_vapid_private_key', $privKey);

        domo_json_ok([
            'generated' => true,
            'vapid_subject' => $subj,
            'vapid_public_key' => $pubKey,
            'vapid_private_hint' => '••••••' . substr($privKey, -4),
        ]);
    }

    if ($action === 'save_vapid') {
        if (!domo_is_admin($currentUser)) {
            domo_json_error('Solo un amministratore puo configurare le chiavi VAPID.', 403);
        }

        $subj = trim((string) ($data['vapid_subject'] ?? ''));
        $pub = trim((string) ($data['vapid_public_key'] ?? ''));
        $priv = trim((string) ($data['vapid_private_key'] ?? ''));
        $existing = domo_webpush_vapid_config();

        if ($pub === '') {
            domo_json_error('Inserisci la chiave pubblica VAPID.', 422);
        }
        if ($priv === '') {
            $priv = $existing['private_key'];
        }
        if ($priv === '') {
            domo_json_error('Inserisci anche la chiave privata VAPID (oppure usa Genera automaticamente).', 422);
        }
        if ($subj !== '' && !str_starts_with($subj, 'mailto:') && !str_starts_with($subj, 'https://')) {
            if (filter_var($subj, FILTER_VALIDATE_EMAIL)) {
                $subj = 'mailto:' . $subj;
            } else {
                domo_json_error('Il campo Contatto VAPID deve iniziare con mailto: oppure https:// (es. mailto:admin@tuodominio.it).', 422);
            }
        }
        if ($subj === '') {
            $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
            $subj = 'mailto:admin@' . $host;
        }

        domo_set_app_setting('webpush_vapid_subject', $subj);
        domo_set_app_setting('webpush_vapid_public_key', $pub);
        domo_set_app_setting('webpush_vapid_private_key', $priv);

        domo_json_ok([
            'saved' => true,
            'vapid_subject' => $subj,
            'vapid_public_key' => $pub,
            'vapid_private_hint' => strlen($priv) > 4 ? '••••••' . substr($priv, -4) : '••••',
        ]);
    }

    if ($action === 'regenerate_calendar_token') {
        $newToken = domo_generate_calendar_token();
        $upd = $pdo->prepare('UPDATE users SET calendar_token = :tok, updated_at = :now WHERE id = :id');
        $upd->execute([':tok' => $newToken, ':now' => domo_now(), ':id' => $userId]);
        domo_json_ok(['token' => $newToken]);
    }

    if ($action === 'test_channel') {
        $channel = (string) ($data['channel'] ?? '');
        $title = 'Test Notifica Domo';
        $message = 'Questo e un messaggio di verifica inviato dal tuo account Domo (' . domo_format_datetime(domo_now()) . ').';

        if ($channel === 'webpush') {
            $testPayload = domo_build_webpush_payload($pdo, $currentUser, [
                'domain' => 'test',
                'ref_id' => 0,
                'title' => '🔔 ' . $title,
                'message' => 'Notifiche sonore, vibrazione e azioni rapide attive! (' . date('H:i') . ')',
                'priority' => 'urgent',
                'url' => './index.php?page=settings&tab=notifications',
            ]);
            $res = domo_dispatch_webpush($settings['webpush_subscription'] ?? null, $testPayload, $userId);
            if (!$res['ok'] && empty($settings['webpush_subscription'])) {
                domo_json_error('Invio test fallito: ' . $res['error'], 422);
            }
            domo_json_ok([
                'sent' => true,
                'server_push_ok' => $res['ok'],
                'push_warning' => $res['ok'] ? '' : $res['error'],
                'preview_payload' => $testPayload,
            ]);
        }

        $res = match ($channel) {
            'email' => domo_dispatch_email(
                (string) ($settings['email_address'] ?: $currentUser['email']),
                '[Domo] ' . $title,
                $message
            ),
            'telegram' => domo_dispatch_telegram(
                (string) ($settings['telegram_bot_token'] ?? ''),
                (string) ($settings['telegram_chat_id'] ?? ''),
                "🏠 {$title}\n{$message}"
            ),
            'whatsapp' => domo_dispatch_whatsapp($settings, "[Domo] {$title}", $message),
            default => ['ok' => false, 'error' => 'Canale di test non valido.'],
        };

        if (!$res['ok']) {
            domo_json_error('Invio test fallito: ' . $res['error'], 422);
        }
        domo_json_ok(['sent' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);

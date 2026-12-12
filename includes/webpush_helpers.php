<?php
declare(strict_types=1);

/**
 * Domo - Helper Web Push Avanzati (Modulo H / Prompt 19):
 * - Firma HMAC per azioni rapide da tendina notifiche (Segna fatto / Rimanda 30 min) e fetch payload in background
 * - Costruzione payload ricco (icon, badge monocromatico, vibrate, tag, renotify, requireInteraction, actions, badge_count)
 * - Firma VAPID ES256 (ECDSA P-256) nativa PHP OpenSSL (zero dipendenze esterne)
 * - Tabelle idempotenti webpush_pending e webpush_snoozes (MySQL + SQLite)
 * - Conteggio attività/scadenze aperte oggi per App Badge (navigator.setAppBadge)
 */

require_once __DIR__ . '/helpers.php';

/**
 * Codifica Base64URL senza padding.
 */
function domo_b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/**
 * Decodifica Base64URL tollerante al padding.
 */
function domo_b64url_decode(string $str): string
{
    $pad = (4 - (strlen($str) % 4)) % 4;
    $raw = base64_decode(strtr($str . str_repeat('=', $pad), '-_', '+/'), true);
    return is_string($raw) ? $raw : '';
}

/**
 * Assicura in modo idempotente le tabelle webpush_pending e webpush_snoozes (MySQL + SQLite).
 */
function domo_ensure_webpush_schema(PDO $pdo): bool
{
    static $checked = false;
    static $ready = false;
    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        if (domo_db_driver() === 'sqlite') {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS webpush_pending (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    payload_json TEXT NOT NULL,
                    consumed INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL
                )'
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_wp_pending_user ON webpush_pending (user_id, consumed, id)');

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS webpush_snoozes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    domain TEXT NOT NULL,
                    ref_id INTEGER NOT NULL DEFAULT 0,
                    title TEXT NOT NULL,
                    message TEXT NOT NULL,
                    url TEXT NOT NULL,
                    priority TEXT NOT NULL DEFAULT \'normal\',
                    remind_at TEXT NOT NULL,
                    sent INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL
                )'
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_wp_snooze_due ON webpush_snoozes (sent, remind_at)');
        } else {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS webpush_pending (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    payload_json MEDIUMTEXT NOT NULL,
                    consumed TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_wp_pending_user (user_id, consumed, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS webpush_snoozes (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    user_id INT UNSIGNED NOT NULL,
                    domain VARCHAR(32) NOT NULL,
                    ref_id INT UNSIGNED NOT NULL DEFAULT 0,
                    title VARCHAR(191) NOT NULL,
                    message TEXT NOT NULL,
                    url VARCHAR(255) NOT NULL,
                    priority VARCHAR(16) NOT NULL DEFAULT \'normal\',
                    remind_at DATETIME NOT NULL,
                    sent TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_wp_snooze_due (sent, remind_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }
        $ready = true;
    } catch (Throwable $e) {
        error_log('[Domo WebPush Schema] ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Chiave segreta HMAC per firmare i token delle azioni rapide push (auto-generata se assente).
 */
function domo_webpush_hmac_secret(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $stored = trim((string) (domo_get_app_setting('webpush_action_secret', '') ?? ''));
    if (strlen($stored) >= 32) {
        $cached = $stored;
        return $cached;
    }

    $candidates = [
        trim((string) domo_config('security.ai_encryption_key', '')),
        trim((string) domo_config('security.cron_secret', '')),
    ];
    foreach ($candidates as $cand) {
        if (
            strlen($cand) >= 24
            && !str_contains($cand, 'SOSTITUISCI_CON_')
        ) {
            $cached = hash('sha256', 'domo-webpush-hmac:' . $cand);
            return $cached;
        }
    }

    // Genera e persiste un segreto casuale dedicato nel DB
    try {
        $gen = bin2hex(random_bytes(32));
        domo_set_app_setting('webpush_action_secret', $gen);
        $cached = $gen;
        return $cached;
    } catch (Throwable $e) {
        $cached = hash('sha256', DOMO_ROOT . '|domo-push-fallback');
        return $cached;
    }
}

/**
 * Genera un token firmato HMAC-SHA256 compatto (scadenza configurabile, default 48 ore).
 *
 * @param array<string, mixed> $claims
 */
function domo_webpush_sign_token(array $claims, int $ttlSeconds = 172800): string
{
    $claims['iat'] = time();
    $claims['exp'] = time() + max(60, $ttlSeconds);
    $body = domo_b64url_encode((string) json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $sig = domo_b64url_encode(hash_hmac('sha256', $body, domo_webpush_hmac_secret(), true));
    return $body . '.' . $sig;
}

/**
 * Verifica un token firmato HMAC-SHA256 e restituisce i claims se valido e non scaduto.
 *
 * @return array<string, mixed>|null
 */
function domo_webpush_verify_token(string $token): ?array
{
    $parts = explode('.', trim($token), 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return null;
    }
    [$body, $sig] = $parts;
    $expected = domo_b64url_encode(hash_hmac('sha256', $body, domo_webpush_hmac_secret(), true));
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $decoded = json_decode(domo_b64url_decode($body), true);
    if (!is_array($decoded)) {
        return null;
    }
    $exp = (int) ($decoded['exp'] ?? 0);
    if ($exp > 0 && time() > $exp) {
        return null;
    }
    return $decoded;
}

/**
 * Genera il token persistente (valido 180 giorni) che consente al Service Worker in background
 * di recuperare l'ultimo payload ricco Web Push per l'utente sottoscritto.
 */
function domo_webpush_subscription_token(int $userId, string $endpoint): string
{
    return domo_webpush_sign_token([
        'typ' => 'sub',
        'uid' => $userId,
        'eh' => substr(hash('sha256', $endpoint), 0, 16),
    ], 86400 * 180);
}

/**
 * Calcola il numero di attività/scadenze aperte oggi (o arretrate) per un utente,
 * rispettando i permessi RBAC per aggiornare il badge sull'icona della PWA (navigator.setAppBadge).
 *
 * @param array<string, mixed> $user
 */
function domo_count_user_open_today_tasks(PDO $pdo, array $user): int
{
    $today = date('Y-m-d');
    $uid = (int) ($user['id'] ?? 0);
    $role = (string) ($user['role'] ?? 'limited');
    $count = 0;

    try {
        if (domo_can_view('cleaning', $user)) {
            if ($role === 'limited' && $uid > 0) {
                $st = $pdo->prepare(
                    'SELECT COUNT(*) FROM cleaning_tasks
                     WHERE is_active = 1 AND next_due_at <= :d AND (assigned_user_id IS NULL OR assigned_user_id = :uid)'
                );
                $st->execute([':d' => $today, ':uid' => $uid]);
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) FROM cleaning_tasks WHERE is_active = 1 AND next_due_at <= :d');
                $st->execute([':d' => $today]);
            }
            $count += (int) $st->fetchColumn();
        }

        if (domo_can_view('maintenance', $user)) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM maintenance_items WHERE status = 'pending' AND due_date <= :d");
            $st->execute([':d' => $today]);
            $count += (int) $st->fetchColumn();
        }

        if (domo_can_view('garden', $user)) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM garden_tasks WHERE is_active = 1 AND next_due_at <= :d');
            $st->execute([':d' => $today]);
            $count += (int) $st->fetchColumn();
        }

        if (domo_can_view('pets', $user)) {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM pet_care_schedules s
                 INNER JOIN pets p ON p.id = s.pet_id
                 WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at <= :dt'
            );
            $st->execute([':dt' => $today . ' 23:59:59']);
            $count += (int) $st->fetchColumn();
        }

        if (domo_can_view('personal_care', $user)) {
            domo_ensure_personal_care_schema($pdo);
            $visSql = domo_personal_care_visibility_sql('s', ':pc_uid');
            $st = $pdo->prepare(
                "SELECT COUNT(*) FROM personal_care_schedules s
                 INNER JOIN users u ON u.id = s.owner_user_id
                 WHERE s.is_active = 1 AND u.is_active = 1 AND {$visSql} AND s.next_due_at <= :dt"
            );
            $st->execute([':pc_uid' => $uid, ':dt' => $today . ' 23:59:59']);
            $count += (int) $st->fetchColumn();
        }

        if (domo_can_view('pantry', $user)) {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM pantry_items
                 WHERE (quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :d)
                    OR (min_threshold > 0 AND quantity <= min_threshold)'
            );
            $st->execute([':d' => $today]);
            $count += (int) $st->fetchColumn();
        }
    } catch (Throwable $e) {
        error_log('[Domo AppBadge] ' . $e->getMessage());
    }

    return max(0, $count);
}

/**
 * URL relativo del modulo pertinente al tocco della notifica.
 */
function domo_webpush_target_url(string $domain, int $refId = 0): string
{
    return match ($domain) {
        'cleaning' => './index.php?page=cleaning',
        'maintenance' => './index.php?page=maintenance',
        'garden' => './index.php?page=garden',
        'pets' => './index.php?page=pets&only_due=1#calendario-cure',
        'personal_care' => './index.php?page=personal_care',
        'pantry' => './index.php?page=pantry',
        'shopping' => './index.php?page=shopping',
        default => './index.php?page=dashboard',
    };
}

/**
 * Costruisce un payload Web Push ricco pronto per sw.js (icon, badge monocromatico,
 * vibrazione, tag, renotify, requireInteraction, actions rapide e token HMAC firmato).
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $ev
 * @return array<string, mixed>
 */
function domo_build_webpush_payload(PDO $pdo, array $user, array $ev): array
{
    $uid = (int) ($user['id'] ?? 0);
    $domain = (string) ($ev['domain'] ?? 'dashboard');
    $refId = (int) ($ev['ref_id'] ?? 0);
    $title = (string) ($ev['title'] ?? 'Domo');
    $body = (string) ($ev['message'] ?? $ev['body'] ?? 'Hai un nuovo promemoria per la casa.');
    $isDiscreet = !empty($ev['discreet']);
    if ($isDiscreet) {
        $title = 'Promemoria personale su Domo';
        $body = 'Tocca per aprire o confermare su Domo.';
    }
    $priority = (string) ($ev['priority'] ?? (($domain === 'pets' || $domain === 'personal_care') ? 'urgent' : 'normal'));
    $isUrgent = ($priority === 'urgent' || $priority === 'high');
    $url = (string) ($ev['url'] ?? domo_webpush_target_url($domain, $refId));

    $vibrate = $isUrgent
        ? [300, 100, 300, 100, 400]
        : [200, 100, 200];

    $tag = 'domo-' . preg_replace('/[^a-z0-9_-]/i', '', $domain) . ($refId > 0 ? '-' . $refId : '');
    $badgeCount = isset($ev['badge_count'])
        ? max(0, (int) $ev['badge_count'])
        : domo_count_user_open_today_tasks($pdo, $user);

    $actionToken = domo_webpush_sign_token([
        'typ' => 'act',
        'uid' => $uid,
        'dom' => $domain,
        'id' => $refId,
        'title' => mb_substr($title, 0, 140),
        'msg' => mb_substr($body, 0, 220),
        'url' => $url,
        'prio' => $isUrgent ? 'urgent' : 'normal',
    ], 172800);

    $actions = [];
    $actionableDomains = ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care'];
    if (in_array($domain, $actionableDomains, true) && $refId > 0 && domo_can_operate($domain, $user)) {
        $completeTitle = match ($domain) {
            'pets' => '✓ Somministrato',
            'personal_care' => '✓ Preso',
            default => '✓ Segna fatto',
        };
        $actions[] = [
            'action' => 'complete',
            'title' => $completeTitle,
        ];
        $actions[] = [
            'action' => 'snooze',
            'title' => '⏰ Rimanda 30 min',
        ];
    } elseif ($domain === 'test') {
        $actions[] = [
            'action' => 'complete',
            'title' => '✓ Segna fatto',
        ];
        $actions[] = [
            'action' => 'snooze',
            'title' => '⏰ Rimanda 30 min',
        ];
    } else {
        $actions[] = [
            'action' => 'snooze',
            'title' => '⏰ Rimanda 30 min',
        ];
    }

    return [
        'title' => $title,
        'body' => $body,
        'icon' => './assets/icons/icon-192.png',
        'badge' => './assets/icons/badge-mono.svg',
        'vibrate' => $vibrate,
        'tag' => $tag,
        'renotify' => true,
        'requireInteraction' => $isUrgent,
        'timestamp' => time() * 1000,
        'actions' => array_slice($actions, 0, 2),
        'data' => [
            'url' => $url,
            'domain' => $domain,
            'ref_id' => $refId,
            'priority' => $isUrgent ? 'urgent' : 'normal',
            'action_token' => $actionToken,
            'action_url' => './api/notification_action.php',
            'badge_count' => $badgeCount,
        ],
    ];
}

/**
 * Accoda il payload ricco in webpush_pending così il Service Worker può leggerlo
 * anche quando il push server riceve un tickle senza body cifrato.
 *
 * @param array<string, mixed> $payload
 */
function domo_webpush_enqueue_payload(PDO $pdo, int $userId, array $payload): void
{
    if ($userId <= 0 || !domo_ensure_webpush_schema($pdo)) {
        return;
    }
    try {
        $ins = $pdo->prepare(
            'INSERT INTO webpush_pending (user_id, payload_json, consumed, created_at)
             VALUES (:uid, :json, 0, :now)'
        );
        $ins->execute([
            ':uid' => $userId,
            ':json' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':now' => domo_now(),
        ]);

        // Mantiene pulita la coda (ultime 48h)
        $cutoff = date('Y-m-d H:i:s', time() - 172800);
        $del = $pdo->prepare('DELETE FROM webpush_pending WHERE created_at < :c');
        $del->execute([':c' => $cutoff]);
    } catch (Throwable $e) {
        error_log('[Domo WebPush Queue] ' . $e->getMessage());
    }
}

/**
 * Converte una coppia VAPID grezza (privata 32B + pubblica 65B non compressa) in PEM SEC1
 * per firmare JWT ES256 tramite OpenSSL nativo PHP (zero dipendenze).
 */
function domo_vapid_ec_pem(string $pubB64, string $privB64): ?string
{
    $pub = domo_b64url_decode($pubB64);
    $priv = domo_b64url_decode($privB64);
    if (strlen($priv) !== 32 || strlen($pub) !== 65 || $pub[0] !== "\x04") {
        return null;
    }

    // SEC1 ECPrivateKey DER per prime256v1 (OID 1.2.840.10045.3.1.7)
    $oid = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";
    $der = "\x30\x77"
        . "\x02\x01\x01"
        . "\x04\x20" . $priv
        . "\xa0\x0a" . $oid
        . "\xa1\x44\x03\x42\x00" . $pub;

    return "-----BEGIN EC PRIVATE KEY-----\n"
        . chunk_split(base64_encode($der), 64, "\n")
        . "-----END EC PRIVATE KEY-----\n";
}

/**
 * Converte una firma ECDSA ASN.1 DER (openssl_sign) in formato JWS ES256 raw R||S (64 byte).
 */
function domo_ecdsa_der_to_raw(string $der): ?string
{
    $pos = 0;
    $len = strlen($der);
    if ($len < 8 || ord($der[$pos++]) !== 0x30) {
        return null;
    }
    $seqLen = ord($der[$pos++]);
    if ($seqLen & 0x80) {
        $pos += ($seqLen & 0x7f);
    }
    if ($pos >= $len || ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $rLen = ord($der[$pos++]);
    $r = substr($der, $pos, $rLen);
    $pos += $rLen;

    if ($pos >= $len || ord($der[$pos++]) !== 0x02) {
        return null;
    }
    $sLen = ord($der[$pos++]);
    $s = substr($der, $pos, $sLen);

    $r = ltrim($r, "\x00");
    $s = ltrim($s, "\x00");
    if (strlen($r) > 32 || strlen($s) > 32) {
        return null;
    }
    return str_pad($r, 32, "\x00", STR_PAD_LEFT) . str_pad($s, 32, "\x00", STR_PAD_LEFT);
}

/**
 * Costruisce gli header VAPID Authorization (RFC 8292) per l'endpoint push destinatario.
 *
 * @return list<string>
 */
function domo_vapid_auth_headers(string $endpoint, string $subject, string $pubKey, string $privKey): array
{
    if (!function_exists('openssl_sign')) {
        return [];
    }
    $parts = parse_url($endpoint);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return [];
    }
    $aud = $parts['scheme'] . '://' . $parts['host'] . (!empty($parts['port']) ? ':' . $parts['port'] : '');
    $pem = domo_vapid_ec_pem($pubKey, $privKey);
    if ($pem === null) {
        return [];
    }

    $header = domo_b64url_encode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $claims = domo_b64url_encode((string) json_encode([
        'aud' => $aud,
        'exp' => time() + 43200,
        'sub' => $subject !== '' ? $subject : 'mailto:admin@localhost',
    ], JSON_UNESCAPED_SLASHES));

    $signingInput = $header . '.' . $claims;
    $derSig = '';
    $ok = @openssl_sign($signingInput, $derSig, $pem, OPENSSL_ALGO_SHA256);
    if (!$ok || $derSig === '') {
        return [];
    }
    $rawSig = domo_ecdsa_der_to_raw($derSig);
    if ($rawSig === null) {
        return [];
    }

    $jwt = $signingInput . '.' . domo_b64url_encode($rawSig);
    return [
        'Authorization: vapid t=' . $jwt . ', k=' . $pubKey,
    ];
}

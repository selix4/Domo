<?php
declare(strict_types=1);

/**
 * Domo - Protezione Anti-Brute-Force sul Login (Rate Limiting su IP e Username).
 *
 * Blocca temporaneamente ulteriori tentativi per 15 minuti dopo 5 login errati
 * consecutivi dallo stesso IP o sullo stesso username, senza rivelare se l'account esiste.
 */

require_once __DIR__ . '/session.php';

const DOMO_LOGIN_MAX_FAILURES = 5;
const DOMO_LOGIN_WINDOW_SECONDS = 900; // 15 minuti

/**
 * Restituisce l'IP remoto reale della connessione (non si fida di header falsificabili).
 */
function domo_client_ip(): string
{
    $raw = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    if (filter_var($raw, FILTER_VALIDATE_IP) !== false) {
        return substr($raw, 0, 45);
    }
    return '0.0.0.0';
}

/**
 * Conta i fallimenti consecutivi piu recenti dentro la finestra di 15 minuti
 * per un dato criterio ('ip_address' o 'username_attempted').
 *
 * @return array{failures: int, last_failed_at: ?string}
 */
function domo_count_consecutive_failures(string $column, string $value, string $cutoff): array
{
    $pdo = domo_db();
    $sql = ($column === 'username_attempted')
        ? 'SELECT is_success, attempted_at FROM login_attempts
           WHERE LOWER(username_attempted) = LOWER(:val) AND attempted_at >= :cutoff
           ORDER BY attempted_at DESC, id DESC
           LIMIT 20'
        : 'SELECT is_success, attempted_at FROM login_attempts
           WHERE ip_address = :val AND attempted_at >= :cutoff
           ORDER BY attempted_at DESC, id DESC
           LIMIT 20';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':val' => $value,
        ':cutoff' => $cutoff,
    ]);

    $failures = 0;
    $lastFailedAt = null;
    foreach ($stmt->fetchAll() as $row) {
        if ((int) $row['is_success'] === 1) {
            break; // Reset della sequenza consecutiva all'ultimo login riuscito
        }
        if ($lastFailedAt === null) {
            $lastFailedAt = (string) $row['attempted_at'];
        }
        $failures++;
    }

    return [
        'failures' => $failures,
        'last_failed_at' => $lastFailedAt,
    ];
}

/**
 * Verifica se l'IP o lo username e temporaneamente bloccato.
 *
 * @return array{blocked: bool, retry_after_seconds: int}
 */
function domo_login_check_rate_limit(string $ip, string $username): array
{
    $cutoff = date('Y-m-d H:i:s', time() - DOMO_LOGIN_WINDOW_SECONDS);

    try {
        $byIp = domo_count_consecutive_failures('ip_address', $ip, $cutoff);
        $byUser = $username !== ''
            ? domo_count_consecutive_failures('username_attempted', mb_substr($username, 0, 191), $cutoff)
            : ['failures' => 0, 'last_failed_at' => null];
    } catch (Throwable $e) {
        // Se la tabella non e ancora stata migrata su un vecchio MySQL, non bloccare l'accesso di emergenza
        return ['blocked' => false, 'retry_after_seconds' => 0];
    }

    $blocked = $byIp['failures'] >= DOMO_LOGIN_MAX_FAILURES || $byUser['failures'] >= DOMO_LOGIN_MAX_FAILURES;
    if (!$blocked) {
        return ['blocked' => false, 'retry_after_seconds' => 0];
    }

    $timestamps = [];
    if ($byIp['failures'] >= DOMO_LOGIN_MAX_FAILURES && $byIp['last_failed_at']) {
        $timestamps[] = strtotime($byIp['last_failed_at']) ?: time();
    }
    if ($byUser['failures'] >= DOMO_LOGIN_MAX_FAILURES && $byUser['last_failed_at']) {
        $timestamps[] = strtotime($byUser['last_failed_at']) ?: time();
    }

    $refTs = !empty($timestamps) ? max($timestamps) : time();
    $retryAfter = max(60, ($refTs + DOMO_LOGIN_WINDOW_SECONDS) - time());

    return [
        'blocked' => true,
        'retry_after_seconds' => $retryAfter,
    ];
}

/**
 * Registra un tentativo di login (riuscito o fallito) in login_attempts
 * e scrive un evento di sicurezza minimale nel log PHP del server.
 */
function domo_record_login_attempt(string $ip, string $username, bool $isSuccess): void
{
    $cleanUser = mb_substr(trim($username), 0, 191);
    $now = domo_now();

    try {
        $pdo = domo_db();
        $ins = $pdo->prepare(
            'INSERT INTO login_attempts (ip_address, username_attempted, attempted_at, is_success)
             VALUES (:ip, :user, :at, :ok)'
        );
        $ins->execute([
            ':ip' => substr($ip, 0, 45),
            ':user' => $cleanUser !== '' ? $cleanUser : '-',
            ':at' => $now,
            ':ok' => $isSuccess ? 1 : 0,
        ]);

        // Pulizia leggera (1 volta su ~50 tentativi) dei record piu vecchi di 30 giorni
        if (random_int(1, 50) === 1) {
            $oldCutoff = date('Y-m-d H:i:s', time() - (30 * 86400));
            $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :old')->execute([':old' => $oldCutoff]);
        }
    } catch (Throwable $e) {
        // Non blocca il login se la tabella non e ancora stata creata
    }

    $statusTag = $isSuccess ? 'LOGIN_OK' : 'LOGIN_FAIL';
    error_log(sprintf('[Domo Security] %s ip=%s user=%s at=%s', $statusTag, $ip, $cleanUser, $now));
}

<?php
declare(strict_types=1);

/**
 * Domo - Gestione sessioni sicure, autenticazione e protezione CSRF.
 */

require_once dirname(__DIR__) . '/config/db.php';

/**
 * Rileva se la richiesta corrente avviene su HTTPS (incluso reverse proxy Aruba).
 */
function domo_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')) === 'on') {
        return true;
    }
    return false;
}

/**
 * Avvia la sessione PHP con impostazioni di sicurezza hardening
 * (HttpOnly, SameSite=Lax, Strict Mode, Secure automatico su HTTPS).
 */
function domo_start_session(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $sessionName = (string) domo_config('security.session_name', 'DOMO_SESSID');
    $lifetime = (int) domo_config('security.session_lifetime', 604800);
    $cookieSecureSetting = domo_config('security.cookie_secure', 'auto');
    $isSecure = $cookieSecureSetting === 'auto'
        ? domo_is_https()
        : (bool) $cookieSecureSetting;
    $sameSite = (string) domo_config('security.cookie_samesite', 'Lax');
    if (!in_array($sameSite, ['Lax', 'Strict', 'None'], true)) {
        $sameSite = 'Lax';
    }

    $cookiePath = domo_base_path();
    $cookiePath = $cookiePath === '' ? '/' : $cookiePath . '/';

    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.cookie_httponly', '1');
    @ini_set('session.cookie_samesite', $sameSite);
    @ini_set('session.gc_maxlifetime', (string) max($lifetime, 3600));

    session_name($sessionName);
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => $cookiePath,
        'domain' => '',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => $sameSite,
    ]);

    session_start();

    if (empty($_SESSION['_domo_csrf'])) {
        $_SESSION['_domo_csrf'] = bin2hex(random_bytes(32));
    }

    // Rotazione periodica dell'ID di sessione per mitigare session fixation
    $regenInterval = (int) domo_config('security.session_regenerate_interval', 1800);
    $lastRegen = (int) ($_SESSION['_domo_last_regen'] ?? 0);
    if ($lastRegen === 0) {
        $_SESSION['_domo_last_regen'] = time();
    } elseif ($regenInterval > 0 && (time() - $lastRegen) >= $regenInterval) {
        session_regenerate_id(true);
        $_SESSION['_domo_last_regen'] = time();
    }
}

/**
 * Restituisce il token CSRF della sessione corrente.
 */
function domo_csrf_token(): string
{
    domo_start_session();
    if (empty($_SESSION['_domo_csrf']) || !is_string($_SESSION['_domo_csrf'])) {
        $_SESSION['_domo_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_domo_csrf'];
}

/**
 * Restituisce il campo hidden HTML con il token CSRF per i form.
 */
function domo_csrf_field(): string
{
    $token = htmlspecialchars(domo_csrf_token(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="_csrf" value="' . $token . '">';
}

/**
 * Verifica il token CSRF da parametro esplicito, header HTTP X-CSRF-Token o POST _csrf.
 */
function domo_verify_csrf(?string $providedToken = null): bool
{
    domo_start_session();
    $sessionToken = $_SESSION['_domo_csrf'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }

    if ($providedToken === null) {
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $providedToken = (string) $_SERVER['HTTP_X_CSRF_TOKEN'];
        } elseif (isset($_POST['_csrf']) && is_string($_POST['_csrf'])) {
            $providedToken = $_POST['_csrf'];
        }
    }

    if (!is_string($providedToken) || $providedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $providedToken);
}

/**
 * Impone la verifica CSRF sulle richieste mutative (POST, PUT, PATCH, DELETE).
 */
function domo_require_csrf(bool $jsonResponse = false, ?string $providedToken = null): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    if (domo_verify_csrf($providedToken)) {
        return;
    }

    if (!headers_sent()) {
        http_response_code(403);
    }

    if ($jsonResponse) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => 'Token di sicurezza CSRF non valido o scaduto. Ricarica la pagina e riprova.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>403 - CSRF</title></head>';
    echo '<body><h1>Richiesta non autorizzata</h1><p>Token CSRF non valido o sessione scaduta. Torna indietro e riprova.</p></body></html>';
    exit;
}

/**
 * Verifica una password contro l'hash salvato (rifiuta segnaposto di primo avvio).
 */
function domo_verify_password(string $plainPassword, string $storedHash): bool
{
    if ($plainPassword === '' || $storedHash === '' || $storedHash === '__FIRST_SETUP__') {
        return false;
    }
    return password_verify($plainPassword, $storedHash);
}

/**
 * Aggiorna automaticamente l'hash della password se l'algoritmo PHP predefinito evolve.
 */
function domo_maybe_rehash_password(int $userId, string $plainPassword, string $storedHash): void
{
    if (!password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
        return;
    }
    $newHash = password_hash($plainPassword, PASSWORD_DEFAULT);
    $stmt = domo_db()->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
    $stmt->execute([
        ':hash' => $newHash,
        ':id' => $userId,
    ]);
}

/**
 * Genera un token casuale sicuro per il feed calendario (.ics) di un utente.
 */
function domo_generate_calendar_token(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Effettua il login dell'utente in sessione rigenerando ID di sessione e token CSRF.
 *
 * @param array<string, mixed> $user
 */
function domo_login_user(array $user): void
{
    domo_start_session();
    session_regenerate_id(true);

    $_SESSION['domo_user_id'] = (int) $user['id'];
    $_SESSION['_domo_csrf'] = bin2hex(random_bytes(32));
    $_SESSION['_domo_last_regen'] = time();

    $stmt = domo_db()->prepare('UPDATE users SET last_login_at = :now WHERE id = :id');
    $stmt->execute([
        ':now' => domo_now(),
        ':id' => (int) $user['id'],
    ]);
}

/**
 * Distrugge completamente la sessione corrente e invalida il cookie.
 */
function domo_logout_user(): void
{
    domo_start_session();

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires' => time() - 42000,
                'path' => $params['path'] ?? '/',
                'domain' => $params['domain'] ?? '',
                'secure' => (bool) ($params['secure'] ?? false),
                'httponly' => (bool) ($params['httponly'] ?? true),
                'samesite' => $params['samesite'] ?? 'Lax',
            ]
        );
    }

    session_destroy();
}

/**
 * Restituisce i dati aggiornati dell'utente autenticato corrente, oppure null.
 * Se l'account e stato disattivato o eliminato nel DB, chiude la sessione.
 *
 * @return array<string, mixed>|null
 */
function domo_current_user(bool $refresh = false): ?array
{
    static $cached = false;
    static $user = null;

    if ($cached && !$refresh) {
        return $user;
    }

    domo_start_session();
    $userId = (int) ($_SESSION['domo_user_id'] ?? 0);
    if ($userId <= 0) {
        $cached = true;
        $user = null;
        return null;
    }

    try {
        $stmt = domo_db()->prepare(
            'SELECT id, username, display_name, email, role, is_active, must_change_password,
                    theme_preference, avatar_type, avatar_value, avatar_color,
                    calendar_token, created_by, last_login_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
    } catch (PDOException $e) {
        // Fallback retrocompatibile prima dell'applicazione della migrazione 005_avatars.sql
        $stmt = domo_db()->prepare(
            'SELECT id, username, display_name, email, role, is_active, must_change_password,
                    theme_preference, calendar_token, created_by, last_login_at
             FROM users
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $row['avatar_type'] = 'initials';
            $row['avatar_value'] = null;
            $row['avatar_color'] = null;
        }
    }

    if (!$row || (int) $row['is_active'] !== 1) {
        domo_logout_user();
        $cached = true;
        $user = null;
        return null;
    }

    $row['id'] = (int) $row['id'];
    $row['is_active'] = (int) $row['is_active'];
    $row['must_change_password'] = (int) $row['must_change_password'];

    $cached = true;
    $user = $row;
    return $user;
}

/**
 * Impone l'autenticazione per viste HTML o endpoint API JSON.
 *
 * @return array<string, mixed>
 */
function domo_require_auth(bool $jsonResponse = false): array
{
    $user = domo_current_user();
    if ($user !== null) {
        return $user;
    }

    if ($jsonResponse) {
        if (!headers_sent()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => 'Autenticazione richiesta.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $loginUrl = domo_url('login.php');
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if ($requestUri !== '' && str_starts_with($requestUri, '/') && !str_starts_with($requestUri, '//')) {
        $loginUrl .= '?next=' . rawurlencode($requestUri);
    }

    if (!headers_sent()) {
        header('Location: ' . $loginUrl);
    }
    exit;
}

/**
 * Verifica se il sistema e nello stato di primo avvio (utente admin senza password).
 */
function domo_needs_first_run_setup(): bool
{
    if (!(bool) domo_config('app.allow_first_run_setup', true)) {
        return false;
    }

    $stmt = domo_db()->query(
        "SELECT COUNT(*) FROM users WHERE role = 'admin' AND password_hash = '__FIRST_SETUP__' AND is_active = 1"
    );
    return (int) $stmt->fetchColumn() > 0;
}

<?php
declare(strict_types=1);

/**
 * Domo - Motore ruoli e permessi granulari per modulo.
 *
 * Ruoli supportati:
 * - admin    : controllo totale su tutti i moduli, utenti/ruoli, notifiche, calendario, backup/ripristino.
 * - standard : accesso operativo completo a tutti i moduli + gestione degli utenti 'limited' e relativi permessi.
 * - limited  : accesso esclusivamente ai moduli abilitati in user_permissions (none | view | operate).
 */

require_once __DIR__ . '/session.php';

/**
 * Catalogo canonico dei moduli operativi assegnabili agli utenti 'limited'.
 *
 * @return array<string, array{label: string, icon: string, description: string, page: string}>
 */
function domo_assignable_modules(): array
{
    return [
        'dashboard' => [
            'label' => 'Dashboard',
            'icon' => 'home',
            'description' => 'Panoramica giornaliera e avvisi rapidi',
            'page' => 'dashboard',
        ],
        'shopping' => [
            'label' => 'Lista Spesa',
            'icon' => 'cart',
            'description' => 'Lista della spesa condivisa e spunta rapida',
            'page' => 'shopping',
        ],
        'pantry' => [
            'label' => 'Dispensa',
            'icon' => 'box',
            'description' => 'Giacenze, soglie minime e scadenze',
            'page' => 'pantry',
        ],
        'products' => [
            'label' => 'Catalogo Prodotti',
            'icon' => 'barcode',
            'description' => 'Catalogo privato e scanner codici a barre EAN',
            'page' => 'products',
        ],
        'recipes' => [
            'label' => 'Ricettario & Pasti',
            'icon' => 'utensils',
            'description' => 'Ricette di casa, verifica Dispensa, invio mancanti in Spesa e piano pasti settimanale',
            'page' => 'recipes',
        ],
        'cleaning' => [
            'label' => 'Pulizie & Casa',
            'icon' => 'sparkles',
            'description' => 'Pulizie stanze, lavatrice, stendere, differenziata e faccende ricorrenti',
            'page' => 'cleaning',
        ],
        'maintenance' => [
            'label' => 'Manut. & Scadenze',
            'icon' => 'wrench',
            'description' => 'Manutenzioni casa, bollo/assicurazione/revisione auto, utenze, contratti e garanzie',
            'page' => 'maintenance',
        ],
        'pets' => [
            'label' => 'Animali',
            'icon' => 'paw',
            'description' => 'Anagrafica, vaccini, visite, terapie e scorte',
            'page' => 'pets',
        ],
        'garden' => [
            'label' => 'Giardino',
            'icon' => 'leaf',
            'description' => 'Annaffiature, potature e cure stagionali',
            'page' => 'garden',
        ],
        'personal_care' => [
            'label' => 'Cura Persona',
            'icon' => 'heart',
            'description' => 'Terapie personali, farmaci, integratori, visite mediche, esami e benessere (privato o condiviso)',
            'page' => 'personal_care',
        ],
        'household_board' => [
            'label' => 'Bacheca & Rubrica',
            'icon' => 'clipboard',
            'description' => 'Note condivise fissabili in Dashboard, checklist riutilizzabili e contatti utili/emergenza della casa',
            'page' => 'household_board',
        ],
        'history' => [
            'label' => 'Storico',
            'icon' => 'clock',
            'description' => 'Registro operativo delle attivita svolte',
            'page' => 'history',
        ],
    ];
}

/**
 * Mappa numerica dei livelli di permesso.
 */
function domo_permission_rank(string $level): int
{
    return match ($level) {
        'operate' => 2,
        'view' => 1,
        default => 0,
    };
}

function domo_is_admin(?array $user = null): bool
{
    $user ??= domo_current_user();
    return $user !== null && ($user['role'] ?? '') === 'admin';
}

function domo_is_standard_or_admin(?array $user = null): bool
{
    $user ??= domo_current_user();
    return $user !== null && in_array((string) ($user['role'] ?? ''), ['admin', 'standard'], true);
}

/**
 * Carica la mappa [module_key => 'none'|'view'|'operate'] per un utente.
 *
 * @return array<string, string>
 */
function domo_user_module_permissions(int $userId, string $role, bool $refresh = false): array
{
    static $cache = [];

    if (!$refresh && isset($cache[$userId])) {
        return $cache[$userId];
    }

    $assignable = array_keys(domo_assignable_modules());
    $perms = [];

    if ($role === 'admin') {
        foreach ($assignable as $module) {
            $perms[$module] = 'operate';
        }
        $perms['users'] = 'operate';
        $perms['settings'] = 'operate';
        $perms['backup'] = 'operate';
        $cache[$userId] = $perms;
        return $perms;
    }

    if ($role === 'standard') {
        foreach ($assignable as $module) {
            $perms[$module] = 'operate';
        }
        // Standard puo creare/gestire solo utenti 'limited' (controllato dai helper dedicati)
        $perms['users'] = 'operate';
        $perms['settings'] = 'operate';
        $perms['backup'] = 'none';
        $cache[$userId] = $perms;
        return $perms;
    }

    // Utente 'limited': tutto negato per default, abilitato solo cio che e in user_permissions
    foreach ($assignable as $module) {
        $perms[$module] = 'none';
    }
    $perms['users'] = 'none';
    $perms['settings'] = 'view'; // Solo preferenze personali (tema, cambio password, proprie notifiche se consentite)
    $perms['backup'] = 'none';

    $stmt = domo_db()->prepare(
        'SELECT module_key, permission_level FROM user_permissions WHERE user_id = :uid'
    );
    $stmt->execute([':uid' => $userId]);

    foreach ($stmt->fetchAll() as $row) {
        $key = (string) $row['module_key'];
        $level = (string) $row['permission_level'];
        if (array_key_exists($key, $perms) && in_array($level, ['none', 'view', 'operate'], true)) {
            $perms[$key] = $level;
        }
    }

    $cache[$userId] = $perms;
    return $perms;
}

/**
 * Verifica se l'utente ha almeno il livello richiesto ('view' o 'operate') sul modulo.
 */
function domo_can(string $module, string $requiredLevel = 'view', ?array $user = null): bool
{
    $user ??= domo_current_user();
    if ($user === null) {
        return false;
    }

    if (function_exists('domo_is_house_module_enabled') && !domo_is_house_module_enabled($module)) {
        return false;
    }

    $perms = domo_user_module_permissions((int) $user['id'], (string) $user['role']);
    $actual = $perms[$module] ?? 'none';

    return domo_permission_rank($actual) >= domo_permission_rank($requiredLevel);
}

function domo_can_view(string $module, ?array $user = null): bool
{
    return domo_can($module, 'view', $user);
}

function domo_can_operate(string $module, ?array $user = null): bool
{
    return domo_can($module, 'operate', $user);
}

/**
 * Impone autenticazione + permesso minimo sul modulo indicato.
 *
 * @return array<string, mixed>
 */
function domo_require_permission(string $module, string $requiredLevel = 'view', bool $jsonResponse = false): array
{
    $user = domo_require_auth($jsonResponse);

    if (function_exists('domo_is_house_module_enabled') && !domo_is_house_module_enabled($module)) {
        domo_forbidden_response($jsonResponse, 'Questo modulo e disattivato nelle impostazioni della casa.');
    }

    if (domo_can($module, $requiredLevel, $user)) {
        return $user;
    }

    domo_forbidden_response($jsonResponse, 'Permessi insufficienti per questa operazione.');
}

/**
 * Impone ruolo amministratore.
 *
 * @return array<string, mixed>
 */
function domo_require_admin(bool $jsonResponse = false): array
{
    $user = domo_require_auth($jsonResponse);

    if (domo_is_admin($user)) {
        return $user;
    }

    domo_forbidden_response($jsonResponse, 'Sezione riservata agli amministratori.');
}

/**
 * Verifica se l'attore puo accedere alla gestione utenti (admin o standard).
 */
function domo_can_manage_users(?array $actor = null): bool
{
    return domo_is_standard_or_admin($actor);
}

/**
 * Verifica se l'attore puo modificare/gestire uno specifico utente target.
 * - admin: qualsiasi utente
 * - standard: esclusivamente utenti con ruolo 'limited'
 *
 * @param array<string, mixed> $actor
 * @param array<string, mixed> $targetUser
 */
function domo_can_manage_target_user(array $actor, array $targetUser): bool
{
    $actorRole = (string) ($actor['role'] ?? '');
    $targetRole = (string) ($targetUser['role'] ?? '');

    if ($actorRole === 'admin') {
        return true;
    }

    if ($actorRole === 'standard' && $targetRole === 'limited') {
        return true;
    }

    return false;
}

/**
 * Ruoli che l'attore e autorizzato ad assegnare creando o modificando un utente.
 *
 * @param array<string, mixed> $actor
 * @return list<string>
 */
function domo_allowed_roles_to_assign(array $actor): array
{
    return match ((string) ($actor['role'] ?? '')) {
        'admin' => ['admin', 'standard', 'limited'],
        'standard' => ['limited'],
        default => [],
    };
}

/**
 * Salva in modo transazionale i permessi granulari di un utente 'limited'.
 *
 * @param array<string, string> $moduleLevels Mappa [module_key => 'none'|'view'|'operate']
 */
function domo_save_user_permissions(int $targetUserId, array $moduleLevels, int $actorId): void
{
    $validModules = array_keys(domo_assignable_modules());
    $validLevels = ['none', 'view', 'operate'];

    $pdo = domo_db();
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        if (domo_db_driver() === 'sqlite') {
            $sql = 'INSERT INTO user_permissions (user_id, module_key, permission_level, updated_by, updated_at)
                    VALUES (:uid, :module_key, :level, :actor_id, :now)
                    ON CONFLICT(user_id, module_key) DO UPDATE SET
                        permission_level = excluded.permission_level,
                        updated_by = excluded.updated_by,
                        updated_at = excluded.updated_at';
        } else {
            $sql = 'INSERT INTO user_permissions (user_id, module_key, permission_level, updated_by, updated_at)
                    VALUES (:uid, :module_key, :level, :actor_id, :now)
                    ON DUPLICATE KEY UPDATE
                        permission_level = VALUES(permission_level),
                        updated_by = VALUES(updated_by),
                        updated_at = VALUES(updated_at)';
        }

        $stmt = $pdo->prepare($sql);
        $now = domo_now();

        foreach ($validModules as $moduleKey) {
            $level = (string) ($moduleLevels[$moduleKey] ?? 'none');
            if (!in_array($level, $validLevels, true)) {
                $level = 'none';
            }

            $stmt->execute([
                ':uid' => $targetUserId,
                ':module_key' => $moduleKey,
                ':level' => $level,
                ':actor_id' => $actorId,
                ':now' => $now,
            ]);
        }

        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Restituisce i soli moduli visibili nella navigazione per l'utente corrente
 * (nasconde completamente le sezioni non autorizzate agli utenti 'limited').
 *
 * @return array<string, array{label: string, icon: string, description: string, page: string, level: string}>
 */
function domo_visible_nav_modules(?array $user = null): array
{
    $user ??= domo_current_user();
    if ($user === null) {
        return [];
    }

    $perms = domo_user_module_permissions((int) $user['id'], (string) $user['role']);
    $visible = [];

    $canAnySchedule = domo_can_view('cleaning', $user)
        || domo_can_view('maintenance', $user)
        || domo_can_view('garden', $user)
        || domo_can_view('pets', $user)
        || domo_can_view('personal_care', $user)
        || domo_can_view('recipes', $user);
    $calendarInserted = false;
    $calendarNavItem = [
        'label' => 'Calendario',
        'icon' => 'calendar',
        'description' => 'Agenda centrale stile Google Calendar con Drag & Drop',
        'page' => 'calendar',
        'level' => 'view',
    ];

    foreach (domo_assignable_modules() as $key => $meta) {
        // Se l'utente non vede la Dashboard, inserisci Calendario come prima voce operativa
        if ($canAnySchedule && !$calendarInserted && $key !== 'dashboard') {
            $visible['calendar'] = $calendarNavItem;
            $calendarInserted = true;
        }
        $moduleEnabled = !function_exists('domo_is_house_module_enabled') || domo_is_house_module_enabled($key);
        $level = $perms[$key] ?? 'none';
        if ($moduleEnabled && domo_permission_rank($level) >= 1) {
            $visible[$key] = $meta + ['level' => $level];
        }
        // Voce Calendario subito sotto Dashboard e prima di Lista Spesa, Dispensa e Pulizie & Casa
        if ($key === 'dashboard' && $canAnySchedule && !$calendarInserted) {
            $visible['calendar'] = $calendarNavItem;
            $calendarInserted = true;
        }
    }

    if (domo_can_manage_users($user)) {
        $visible['users'] = [
            'label' => 'Utenti',
            'icon' => 'users',
            'description' => domo_is_admin($user)
                ? 'Gestione utenti, ruoli e permessi'
                : 'Gestione utenti con accesso limitato',
            'page' => 'users',
            'level' => 'operate',
        ];
    }

    if (domo_can_view('settings', $user)) {
        $visible['settings'] = [
            'label' => 'Impostazioni',
            'icon' => 'settings',
            'description' => 'Tema, notifiche, calendario e backup',
            'page' => 'settings',
            'level' => $perms['settings'] ?? 'view',
        ];
    }

    $visible['help'] = [
        'label' => 'Guida & Aiuto',
        'icon' => 'help',
        'description' => 'Guide passo-passo per AI, notifiche, calendario, spesa e temi',
        'page' => 'help',
        'level' => 'view',
    ];

    return $visible;
}

/**
 * Determina il modulo di atterraggio predefinito dopo il login.
 */
function domo_default_module_for_user(array $user): string
{
    if (domo_can_view('dashboard', $user)) {
        return 'dashboard';
    }

    foreach (array_keys(domo_assignable_modules()) as $moduleKey) {
        if (domo_can_view($moduleKey, $user)) {
            return $moduleKey;
        }
    }

    return 'settings';
}

/**
 * Risposta standard HTTP 403 (JSON per API o HTML per viste).
 */
function domo_forbidden_response(bool $jsonResponse, string $message): never
{
    if (!headers_sent()) {
        http_response_code(403);
    }

    if ($jsonResponse) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok' => false,
            'error' => $message,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    $safe = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><title>403 - Accesso negato</title></head>';
    echo "<body><h1>Accesso negato</h1><p>{$safe}</p></body></html>";
    exit;
}

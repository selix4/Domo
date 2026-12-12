<?php
declare(strict_types=1);

/**
 * Domo - API Gestione Utenti, Ruoli, Permessi Granulari e Profilo Personale.
 *
 * Regole:
 * - admin    : gestisce tutti gli utenti e tutti i ruoli (admin, standard, limited).
 * - standard : puo creare, modificare, attivare/disattivare ed eliminare SOLO utenti 'limited'
 *              e configurarne i permessi granulari per modulo (none | view | operate).
 * - limited  : puo aggiornare solo il proprio profilo/password (action=update_profile).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_avatar_columns($pdo);
domo_ensure_personal_care_schema($pdo);

/**
 * Salva in modo transazionale le deleghe Caregiver Cura Persona per un utente delegato.
 *
 * @param list<int|string> $ownerIds
 */
function domo_save_pc_delegations(PDO $pdo, int $delegateUserId, array $ownerIds, int $actorId): void
{
    $pdo->prepare('DELETE FROM personal_care_delegations WHERE delegate_user_id = :duid')
        ->execute([':duid' => $delegateUserId]);

    $clean = [];
    foreach ($ownerIds as $raw) {
        $oid = (int) $raw;
        if ($oid > 0 && $oid !== $delegateUserId) {
            $clean[$oid] = true;
        }
    }
    if (empty($clean)) {
        return;
    }

    $now = domo_now();
    $ins = $pdo->prepare(
        'INSERT INTO personal_care_delegations (owner_user_id, delegate_user_id, can_operate, created_by, created_at)
         VALUES (:oid, :duid, 1, :actor, :c)'
    );
    foreach (array_keys($clean) as $oid) {
        $ins->execute([
            ':oid' => $oid,
            ':duid' => $delegateUserId,
            ':actor' => $actorId,
            ':c' => $now,
        ]);
    }
}

// ----------------------------------------------------------------------------
// GET: Elenco utenti gestibili + matrice permessi granulari
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    if (!domo_can_manage_users($currentUser)) {
        domo_json_error('Permessi insufficienti per visualizzare la gestione utenti.', 403);
    }

    $isAdmin = domo_is_admin($currentUser);

    if ($isAdmin) {
        $stmt = $pdo->query(
            'SELECT u.id, u.username, u.display_name, u.email, u.role, u.is_active,
                    u.must_change_password, u.theme_preference, u.avatar_type, u.avatar_value, u.avatar_color,
                    u.last_login_at, u.created_at,
                    COALESCE(c.display_name, c.username) AS created_by_name
             FROM users u
             LEFT JOIN users c ON c.id = u.created_by
             ORDER BY CASE u.role WHEN \'admin\' THEN 0 WHEN \'standard\' THEN 1 ELSE 2 END, u.username ASC'
        );
        $users = $stmt->fetchAll();
    } else {
        // Utente 'standard': vede tutti gli utenti 'limited' + se stesso (sola lettura)
        $stmt = $pdo->prepare(
            "SELECT u.id, u.username, u.display_name, u.email, u.role, u.is_active,
                    u.must_change_password, u.theme_preference, u.avatar_type, u.avatar_value, u.avatar_color,
                    u.last_login_at, u.created_at,
                    COALESCE(c.display_name, c.username) AS created_by_name
             FROM users u
             LEFT JOIN users c ON c.id = u.created_by
             WHERE u.role = 'limited' OR u.id = :self_id
             ORDER BY CASE u.role WHEN 'standard' THEN 0 ELSE 1 END, u.username ASC"
        );
        $stmt->execute([':self_id' => (int) $currentUser['id']]);
        $users = $stmt->fetchAll();
    }

    // Carica i permessi granulari per gli utenti limited e le deleghe Caregiver Cura Persona
    $permRows = $pdo->query('SELECT user_id, module_key, permission_level FROM user_permissions')->fetchAll();
    $permsByUser = [];
    foreach ($permRows as $pr) {
        $uid = (int) $pr['user_id'];
        $permsByUser[$uid][(string) $pr['module_key']] = (string) $pr['permission_level'];
    }

    $delRows = $pdo->query('SELECT owner_user_id, delegate_user_id FROM personal_care_delegations WHERE can_operate = 1')->fetchAll();
    $delByDelegate = [];
    foreach ($delRows as $dr) {
        $duid = (int) $dr['delegate_user_id'];
        $delByDelegate[$duid][] = (int) $dr['owner_user_id'];
    }

    $allActiveUsers = $pdo->query(
        'SELECT id, username, display_name FROM users WHERE is_active = 1 ORDER BY display_name ASC, username ASC'
    )->fetchAll();

    $assignableKeys = array_keys(domo_assignable_modules());
    foreach ($users as &$u) {
        $uid = (int) $u['id'];
        $u['id'] = $uid;
        $u['is_active'] = (int) $u['is_active'];
        $u['must_change_password'] = (int) $u['must_change_password'];
        $u['can_manage'] = domo_can_manage_target_user($currentUser, $u);
        $av = domo_avatar_payload('user', $u);
        $u['avatar_type'] = $av['avatar_type'];
        $u['avatar_value'] = $av['avatar_value'];
        $u['avatar_color'] = $av['avatar_color'];
        $u['avatar_url'] = $av['avatar_url'];
        $u['pc_delegated_owners'] = $delByDelegate[$uid] ?? [];

        $map = [];
        foreach ($assignableKeys as $mk) {
            if ($u['role'] === 'limited') {
                $map[$mk] = $permsByUser[$uid][$mk] ?? 'none';
            } else {
                $map[$mk] = 'operate';
            }
        }
        $u['permissions'] = $map;
    }
    unset($u);

    $scheme = domo_is_https() ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $appBaseUrl = rtrim((string) domo_config('app.base_url', ''), '/');
    if ($appBaseUrl === '') {
        $appBaseUrl = $scheme . '://' . $host . domo_base_path();
    }

    domo_json_ok([
        'users' => $users,
        'all_active_users' => $allActiveUsers,
        'modules' => domo_assignable_modules(),
        'allowed_roles' => domo_allowed_roles_to_assign($currentUser),
        'app_base_url' => $appBaseUrl,
    ]);
}

// ----------------------------------------------------------------------------
// POST: Gestione utenti o profilo personale
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    domo_block_in_demo_mode('Nella Modalita Demo Pubblica la gestione utenti e il cambio password sono disabilitati.');
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    // Aggiornamento profilo / password personale (accessibile a qualunque utente autenticato)
    if ($action === 'update_profile') {
        $displayName = trim((string) ($data['display_name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $theme = (string) ($data['theme_preference'] ?? $currentUser['theme_preference'] ?? 'system');
        $currentPassword = (string) ($data['current_password'] ?? '');
        $newPassword = (string) ($data['new_password'] ?? '');

        if ($displayName === '') {
            domo_json_error('Il nome visualizzato non puo essere vuoto.', 422);
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            domo_json_error('Indirizzo email non valido.', 422);
        }
        if (!in_array($theme, ['system', 'light', 'dark'], true)) {
            $theme = 'system';
        }

        // Verifica univocita email
        if ($email !== '') {
            $chk = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
            $chk->execute([':email' => $email, ':id' => (int) $currentUser['id']]);
            if ($chk->fetchColumn()) {
                domo_json_error('Questa email e gia utilizzata da un altro utente.', 409);
            }
        }

        $now = domo_now();
        $passwordChanged = false;

        if ($newPassword !== '') {
            if (strlen($newPassword) < 8) {
                domo_json_error('La nuova password deve avere almeno 8 caratteri.', 422);
            }
            $pwdStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
            $pwdStmt->execute([':id' => (int) $currentUser['id']]);
            $storedHash = (string) $pwdStmt->fetchColumn();
            if (!domo_verify_password($currentPassword, $storedHash)) {
                domo_json_error('La password attuale inserita non e corretta.', 422);
            }

            $upd = $pdo->prepare(
                'UPDATE users
                 SET display_name = :display_name, email = :email, theme_preference = :theme,
                     password_hash = :hash, must_change_password = 0, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':display_name' => mb_substr($displayName, 0, 100),
                ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                ':theme' => $theme,
                ':hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                ':now' => $now,
                ':id' => (int) $currentUser['id'],
            ]);
            $passwordChanged = true;
        } else {
            $upd = $pdo->prepare(
                'UPDATE users
                 SET display_name = :display_name, email = :email, theme_preference = :theme, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':display_name' => mb_substr($displayName, 0, 100),
                ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                ':theme' => $theme,
                ':now' => $now,
                ':id' => (int) $currentUser['id'],
            ]);
        }

        domo_json_ok([
            'updated' => true,
            'password_changed' => $passwordChanged,
        ]);
    }

    // Da qui in poi solo admin e standard
    if (!domo_can_manage_users($currentUser)) {
        domo_json_error('Permessi insufficienti per gestire utenti.', 403);
    }

    $allowedRoles = domo_allowed_roles_to_assign($currentUser);

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $username = trim((string) ($data['username'] ?? ''));
        $displayName = trim((string) ($data['display_name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $role = (string) ($data['role'] ?? 'limited');
        $password = (string) ($data['password'] ?? '');
        $isActive = (int) ($data['is_active'] ?? 1) === 1 ? 1 : 0;
        $mustChange = (int) ($data['must_change_password'] ?? 0) === 1 ? 1 : 0;
        $permissions = is_array($data['permissions'] ?? null) ? $data['permissions'] : [];
        $hasDelegations = array_key_exists('pc_delegated_owners', $data) && is_array($data['pc_delegated_owners']);
        $pcDelegatedOwners = $hasDelegations ? $data['pc_delegated_owners'] : [];

        if ($displayName === '') {
            $displayName = $username;
        }

        if (!in_array($role, $allowedRoles, true)) {
            domo_json_error('Non sei autorizzato ad assegnare il ruolo selezionato.', 403);
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            domo_json_error('Indirizzo email non valido.', 422);
        }

        $now = domo_now();

        if ($id > 0) {
            $stmtTarget = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $stmtTarget->execute([':id' => $id]);
            $target = $stmtTarget->fetch();
            if (!$target) {
                domo_json_error('Utente non trovato.', 404);
            }

            if (!domo_can_manage_target_user($currentUser, $target)) {
                domo_json_error('Puoi gestire esclusivamente utenti con ruolo limited.', 403);
            }

            // Salvaguardia ultimo admin attivo
            if ($target['role'] === 'admin' && ($role !== 'admin' || $isActive === 0)) {
                $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
                if ($adminCount <= 1) {
                    domo_json_error('Impossibile disattivare o cambiare ruolo all\'ultimo amministratore attivo.', 422);
                }
            }

            if ($email !== '') {
                $chkE = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
                $chkE->execute([':email' => $email, ':id' => $id]);
                if ($chkE->fetchColumn()) {
                    domo_json_error('Email gia registrata per un altro utente.', 409);
                }
            }

            if ($password !== '' && strlen($password) < 8) {
                domo_json_error('La nuova password deve contenere almeno 8 caratteri.', 422);
            }

            $pdo->beginTransaction();
            try {
                if ($password !== '') {
                    $upd = $pdo->prepare(
                        'UPDATE users
                         SET display_name = :display_name, email = :email, role = :role,
                             is_active = :active, must_change_password = :must_change,
                             password_hash = :hash, updated_at = :now
                         WHERE id = :id'
                    );
                    $upd->execute([
                        ':display_name' => mb_substr($displayName, 0, 100),
                        ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                        ':role' => $role,
                        ':active' => $isActive,
                        ':must_change' => $mustChange,
                        ':hash' => password_hash($password, PASSWORD_DEFAULT),
                        ':now' => $now,
                        ':id' => $id,
                    ]);
                } else {
                    $upd = $pdo->prepare(
                        'UPDATE users
                         SET display_name = :display_name, email = :email, role = :role,
                             is_active = :active, must_change_password = :must_change, updated_at = :now
                         WHERE id = :id'
                    );
                    $upd->execute([
                        ':display_name' => mb_substr($displayName, 0, 100),
                        ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                        ':role' => $role,
                        ':active' => $isActive,
                        ':must_change' => $mustChange,
                        ':now' => $now,
                        ':id' => $id,
                    ]);
                }

                if ($role === 'limited') {
                    domo_save_user_permissions($id, $permissions, (int) $currentUser['id']);
                }
                if ($hasDelegations) {
                    domo_save_pc_delegations($pdo, $id, $pcDelegatedOwners, (int) $currentUser['id']);
                }

                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            domo_json_ok(['id' => $id, 'updated' => true]);
        }

        // Creazione nuovo utente
        if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
            domo_json_error('Username non valido (3-64 caratteri: lettere, numeri, punto, trattino o underscore).', 422);
        }
        if (strlen($password) < 8) {
            domo_json_error('La password iniziale deve avere almeno 8 caratteri.', 422);
        }

        $chkU = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
        $chkU->execute([':u' => $username]);
        if ($chkU->fetchColumn()) {
            domo_json_error('Questo username esiste gia.', 409);
        }

        if ($email !== '') {
            $chkE = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(:e) LIMIT 1');
            $chkE->execute([':e' => $email]);
            if ($chkE->fetchColumn()) {
                domo_json_error('Questa email e gia utilizzata da un altro utente.', 409);
            }
        }

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare(
                'INSERT INTO users
                    (username, display_name, email, password_hash, role, is_active,
                     must_change_password, theme_preference, calendar_token, created_by, created_at, updated_at)
                 VALUES
                    (:username, :display_name, :email, :hash, :role, :active,
                     :must_change, :theme, :cal_token, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':username' => $username,
                ':display_name' => mb_substr($displayName, 0, 100),
                ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                ':hash' => password_hash($password, PASSWORD_DEFAULT),
                ':role' => $role,
                ':active' => $isActive,
                ':must_change' => $mustChange,
                ':theme' => 'system',
                ':cal_token' => domo_generate_calendar_token(),
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            $newUserId = (int) $pdo->lastInsertId();

            // Crea riga notification_settings di default
            $ns = $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)');
            $ns->execute([':uid' => $newUserId, ':c' => $now, ':u' => $now]);

            if ($role === 'limited') {
                domo_save_user_permissions($newUserId, $permissions, (int) $currentUser['id']);
            }
            if ($hasDelegations) {
                domo_save_pc_delegations($pdo, $newUserId, $pcDelegatedOwners, (int) $currentUser['id']);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        domo_json_ok(['id' => $newUserId, 'created' => true], 201);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID utente non valido.', 422);
        }
        if ($id === (int) $currentUser['id']) {
            domo_json_error('Non puoi eliminare il tuo stesso account.', 422);
        }

        $stmtTarget = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmtTarget->execute([':id' => $id]);
        $target = $stmtTarget->fetch();
        if (!$target) {
            domo_json_error('Utente non trovato.', 404);
        }

        if (!domo_can_manage_target_user($currentUser, $target)) {
            domo_json_error('Puoi eliminare esclusivamente utenti con ruolo limited.', 403);
        }

        if ($target['role'] === 'admin') {
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
            if ($adminCount <= 1) {
                domo_json_error('Impossibile eliminare l\'ultimo amministratore attivo.', 422);
            }
        }

        if (($target['avatar_type'] ?? '') === 'upload' && !empty($target['avatar_value'])) {
            $oldAvPath = domo_avatars_dir() . '/' . basename((string) $target['avatar_value']);
            if (is_file($oldAvPath)) {
                @unlink($oldAvPath);
            }
        }
        $del = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $del->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    if ($action === 'send_invite_email') {
        $id = (int) ($data['id'] ?? 0);
        $toEmail = trim((string) ($data['email'] ?? ''));
        $customMessage = trim((string) ($data['message'] ?? ''));

        if ($id <= 0) {
            domo_json_error('ID utente non valido.', 422);
        }

        $stmtTarget = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
        $stmtTarget->execute([':id' => $id]);
        $target = $stmtTarget->fetch();
        if (!$target) {
            domo_json_error('Utente non trovato.', 404);
        }

        if (!domo_can_manage_target_user($currentUser, $target)) {
            domo_json_error('Non sei autorizzato a inviare inviti per questo utente.', 403);
        }

        if ($toEmail === '') {
            $toEmail = trim((string) ($target['email'] ?? ''));
        }
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            domo_json_error('Inserisci un indirizzo email valido per inviare l\'invito.', 422);
        }

        $scheme = domo_is_https() ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $appBaseUrl = rtrim((string) domo_config('app.base_url', ''), '/');
        if ($appBaseUrl === '') {
            $appBaseUrl = $scheme . '://' . $host . domo_base_path();
        }
        $loginLink = $appBaseUrl . '/login.php?u=' . rawurlencode((string) $target['username']);
        $appName = (string) domo_config('app.name', 'Domo');
        $inviterName = (string) ($currentUser['display_name'] ?: $currentUser['username']);
        $targetName = (string) ($target['display_name'] ?: $target['username']);

        if ($customMessage === '') {
            $customMessage = "Ciao {$targetName},\n\n"
                . "{$inviterName} ti ha creato un account su {$appName} per organizzare la casa insieme.\n\n"
                . "Accedi da qui:\n{$loginLink}\n\n"
                . "Username: {$target['username']}\n\n"
                . "Suggerimento smartphone: dopo l'accesso puoi aggiungere {$appName} alla schermata Home dal menu del browser per usarla come un'app!";
        }

        if (!defined('DOMO_NOTIFY_LIB_ONLY')) {
            define('DOMO_NOTIFY_LIB_ONLY', true);
        }
        require_once dirname(__DIR__) . '/cron/notify_runner.php';

        $subject = "[{$appName}] Il tuo invito per accedere all'app di casa";
        $res = domo_dispatch_email($toEmail, $subject, $customMessage);
        if (!$res['ok']) {
            domo_json_error('Invio email non riuscito: ' . $res['error'], 500);
        }

        domo_json_ok([
            'sent' => true,
            'to' => $toEmail,
            'message' => "Invito inviato via email a {$toEmail}!",
        ]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);

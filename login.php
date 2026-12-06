<?php
declare(strict_types=1);

/**
 * Domo - Accesso utente e configurazione guidata al primo avvio (admin).
 */

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/auth/rate_limit.php';

domo_start_session();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Se gia autenticato, vai alla pagina di default dell'utente
$existingUser = domo_current_user();
if ($existingUser !== null) {
    $defaultPage = domo_default_module_for_user($existingUser);
    header('Location: ' . domo_url('index.php?page=' . rawurlencode($defaultPage)));
    exit;
}

$firstRun = domo_needs_first_run_setup();
$error = '';
$usernameValue = '';
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['u'])) {
    $prefillU = trim((string) $_GET['u']);
    if (preg_match('/^[a-zA-Z0-9._-]{1,64}$/', $prefillU)) {
        $usernameValue = $prefillU;
    }
}

// Destinazione sicura post-login (solo URL relativi interni)
$nextUrl = (string) ($_GET['next'] ?? $_POST['next'] ?? '');
if ($nextUrl !== '' && (!str_starts_with($nextUrl, '/') || str_starts_with($nextUrl, '//'))) {
    $nextUrl = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    domo_require_csrf(false);

    $mode = (string) ($_POST['mode'] ?? 'login');

    // Accesso rapido 1-clic per Modalita Demo Pubblica (DEMO_MODE === true)
    if ($mode === 'demo_login' && domo_is_demo_mode()) {
        $demoRole = (string) ($_POST['demo_role'] ?? 'admin') === 'standard' ? 'standard' : 'admin';
        $targetUser = $demoRole === 'standard' ? 'demo_familiare' : 'demo_admin';
        $pdo = domo_db();

        $stmt = $pdo->prepare(
            'SELECT id, username, display_name, email, password_hash, role, is_active, must_change_password
             FROM users
             WHERE username = :u AND is_active = 1
             LIMIT 1'
        );
        $stmt->execute([':u' => $targetUser]);
        $demoRow = $stmt->fetch();

        if (!$demoRow) {
            // Fallback: primo utente attivo con quel ruolo, oppure crea l'account demo al volo
            $sRole = $pdo->prepare(
                'SELECT id, username, display_name, email, password_hash, role, is_active, must_change_password
                 FROM users
                 WHERE role = :r AND is_active = 1
                 ORDER BY id ASC
                 LIMIT 1'
            );
            $sRole->execute([':r' => $demoRole]);
            $demoRow = $sRole->fetch();

            if (!$demoRow) {
                $now = domo_now();
                $ins = $pdo->prepare(
                    'INSERT INTO users
                        (username, display_name, email, password_hash, role, is_active, must_change_password,
                         theme_preference, calendar_token, created_at, updated_at)
                     VALUES
                        (:u, :dn, NULL, :ph, :r, 1, 0, \'system\', :ct, :c, :up)'
                );
                $ins->execute([
                    ':u' => $targetUser,
                    ':dn' => $demoRole === 'standard' ? 'Familiare Demo' : 'Admin Demo',
                    ':ph' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
                    ':r' => $demoRole,
                    ':ct' => bin2hex(random_bytes(32)),
                    ':c' => $now,
                    ':up' => $now,
                ]);
                $newId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)')
                    ->execute([':uid' => $newId, ':c' => $now, ':u' => $now]);

                $stmt->execute([':u' => $targetUser]);
                $demoRow = $stmt->fetch();
            }
        }

        if ($demoRow) {
            domo_login_user($demoRow);
            $defaultPage = domo_default_module_for_user($demoRow);
            header('Location: ' . domo_url('index.php?page=' . rawurlencode($defaultPage)));
            exit;
        }
        $error = 'Impossibile avviare la sessione demo.';
    } elseif ($mode === 'first_setup' && $firstRun) {
        $displayName = trim((string) ($_POST['display_name'] ?? 'Amministratore'));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

        if ($displayName === '') {
            $displayName = 'Amministratore';
        }

        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Inserisci un indirizzo email valido oppure lascialo vuoto.';
        } elseif (strlen($password) < 8) {
            $error = 'La password iniziale deve avere almeno 8 caratteri.';
        } elseif (!hash_equals($password, $passwordConfirm)) {
            $error = 'Le due password non coincidono.';
        } else {
            $pdo = domo_db();
            $stmt = $pdo->prepare(
                "SELECT id, username, display_name, email, role, is_active, theme_preference
                 FROM users
                 WHERE role = 'admin' AND password_hash = '__FIRST_SETUP__' AND is_active = 1
                 ORDER BY id ASC
                 LIMIT 1"
            );
            $stmt->execute();
            $adminRow = $stmt->fetch();

            if (!$adminRow) {
                $error = 'Account amministratore gia configurato. Effettua il login.';
                $firstRun = false;
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare(
                    'UPDATE users
                     SET display_name = :display_name,
                         email = :email,
                         password_hash = :password_hash,
                         must_change_password = 0,
                         updated_at = :now
                     WHERE id = :id'
                );
                $upd->execute([
                    ':display_name' => mb_substr($displayName, 0, 100),
                    ':email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                    ':password_hash' => $hash,
                    ':now' => domo_now(),
                    ':id' => (int) $adminRow['id'],
                ]);

                $adminRow['display_name'] = $displayName;
                domo_login_user($adminRow);
                domo_flash_set('success', 'Benvenuto in Domo! Account amministratore configurato con successo.');
                header('Location: ' . domo_url('index.php?page=dashboard'));
                exit;
            }
        }
    } else {
        $identifier = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $usernameValue = $identifier;
        $clientIp = domo_client_ip();

        $rateStatus = domo_login_check_rate_limit($clientIp, $identifier);
        if ($rateStatus['blocked']) {
            $waitMin = max(1, (int) ceil($rateStatus['retry_after_seconds'] / 60));
            http_response_code(429);
            $error = "Troppi tentativi di accesso non riusciti. Per sicurezza l'accesso e temporaneamente bloccato: riprova tra circa {$waitMin} minuti.";
        } elseif ($identifier === '' || $password === '') {
            $error = 'Inserisci username (o email) e password.';
        } else {
            $stmt = domo_db()->prepare(
                'SELECT id, username, display_name, email, password_hash, role, is_active, must_change_password
                 FROM users
                 WHERE username = :u1 OR email = :u2
                 LIMIT 1'
            );
            $stmt->execute([
                ':u1' => $identifier,
                ':u2' => $identifier,
            ]);
            $userRow = $stmt->fetch();

            if (
                !$userRow ||
                (int) $userRow['is_active'] !== 1 ||
                !domo_verify_password($password, (string) $userRow['password_hash'])
            ) {
                domo_record_login_attempt($clientIp, $identifier, false);
                usleep(250000);
                $error = 'Credenziali non valide o accesso temporaneamente non consentito.';
            } else {
                domo_record_login_attempt($clientIp, (string) $userRow['username'], true);
                domo_maybe_rehash_password((int) $userRow['id'], $password, (string) $userRow['password_hash']);
                domo_login_user($userRow);

                if ($nextUrl !== '') {
                    header('Location: ' . $nextUrl);
                    exit;
                }

                $defaultPage = domo_default_module_for_user($userRow);
                header('Location: ' . domo_url('index.php?page=' . rawurlencode($defaultPage)));
                exit;
            }
        }
    }
}

$appName = (string) domo_config('app.name', 'Domo');
$driverInfo = domo_db_driver();
$loginThemeState = domo_get_user_theme_state(null);
$loginThemeSlug = $loginThemeState['slug'];
$loginThemeVariant = (string) ($loginThemeState['theme']['variant'] ?? 'light');
?>
<!doctype html>
<html lang="it" data-theme="<?= domo_e($loginThemeVariant) ?>" data-theme-slug="<?= domo_e($loginThemeSlug) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0b6e7c">
    <title><?= $firstRun ? 'Configurazione iniziale' : 'Accedi' ?> · <?= domo_e($appName) ?></title>
    <link rel="manifest" href="<?= domo_e(domo_url('manifest.json')) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= domo_e(domo_url('assets/icons/favicon.svg')) ?>">
    <link rel="icon" type="image/png" sizes="192x192" href="<?= domo_e(domo_url('assets/icons/icon-192.png')) ?>">
    <link rel="shortcut icon" href="<?= domo_e(domo_url('assets/icons/favicon.ico')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= domo_e(domo_url('assets/icons/apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= domo_e(domo_url('assets/css/app.css?v=' . (string) (@filemtime(DOMO_ROOT . '/assets/css/app.css') ?: '12'))) ?>">
    <link rel="stylesheet" href="<?= domo_e(domo_url('themes/' . $loginThemeSlug . '/theme.css')) ?>">
</head>
<body class="auth-body">
<main class="auth-wrap">
    <section class="auth-card">
        <div class="auth-brand">
            <img src="<?= domo_e(domo_url('assets/icon.svg')) ?>" alt="Domo" width="44" height="44">
            <div>
                <h1><?= domo_e($appName) ?></h1>
                <p><?= $firstRun ? 'Configurazione iniziale amministratore' : 'Organizzazione e vita quotidiana della casa' ?></p>
            </div>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert">
                <?= domo_icon('alert') ?>
                <span><?= domo_e($error) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($firstRun && !domo_is_demo_mode()): ?>
            <div class="alert alert-info">
                <span>Primo avvio rilevato (DB: <strong><?= domo_e(strtoupper($driverInfo)) ?></strong>). Imposta la password dell'account <strong>admin</strong> per iniziare.</span>
            </div>

            <form method="post" action="<?= domo_e(domo_url('login.php')) ?>" class="stack-md" autocomplete="on">
                <?= domo_csrf_field() ?>
                <input type="hidden" name="mode" value="first_setup">

                <div class="field">
                    <label for="setup_username">Username amministratore</label>
                    <input id="setup_username" type="text" value="admin" disabled>
                </div>

                <div class="field">
                    <label for="display_name">Nome visualizzato</label>
                    <input id="display_name" name="display_name" type="text" value="Amministratore" maxlength="100" required>
                </div>

                <div class="field">
                    <label for="email">Email (opzionale, usata anche per notifiche)</label>
                    <input id="email" name="email" type="email" placeholder="nome@esempio.it" maxlength="191">
                </div>

                <div class="field">
                    <label for="password">Nuova password (min. 8 caratteri)</label>
                    <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" required autofocus>
                </div>

                <div class="field">
                    <label for="password_confirm">Conferma password</label>
                    <input id="password_confirm" name="password_confirm" type="password" minlength="8" autocomplete="new-password" required>
                </div>

                <button type="submit" class="btn btn-primary btn-block">Attiva Domo e accedi</button>
            </form>
        <?php else: ?>
            <?php if (domo_is_demo_mode()): ?>
                <div class="alert alert-info" style="flex-direction:column;align-items:stretch;gap:0.65rem;">
                    <div>
                        <strong>Modalita Demo Pubblica attiva</strong><br>
                        Esplora tutte le funzionalita di Domo con un clic. I dati vengono ripristinati automaticamente ogni <strong><?= domo_demo_reset_hours() ?> ore</strong>.
                    </div>
                    <div class="toolbar-group" style="width:100%;">
                        <form method="post" action="<?= domo_e(domo_url('login.php')) ?>" style="flex:1;">
                            <?= domo_csrf_field() ?>
                            <input type="hidden" name="mode" value="demo_login">
                            <input type="hidden" name="demo_role" value="admin">
                            <button type="submit" class="btn btn-primary btn-block btn-sm">Entra come Admin Demo</button>
                        </form>
                        <form method="post" action="<?= domo_e(domo_url('login.php')) ?>" style="flex:1;">
                            <?= domo_csrf_field() ?>
                            <input type="hidden" name="mode" value="demo_login">
                            <input type="hidden" name="demo_role" value="standard">
                            <button type="submit" class="btn btn-soft btn-block btn-sm">Entra come Familiare Demo</button>
                        </form>
                    </div>
                    <?php if (domo_donation_url() !== ''): ?>
                        <div style="text-align:center;">
                            <?= domo_donation_link_html('Supporta Domo · Dona ora', 'btn btn-ghost btn-sm') ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form method="post" action="<?= domo_e(domo_url('login.php')) ?>" class="stack-md" autocomplete="on">
                <?= domo_csrf_field() ?>
                <input type="hidden" name="mode" value="login">
                <?php if ($nextUrl !== ''): ?>
                    <input type="hidden" name="next" value="<?= domo_e($nextUrl) ?>">
                <?php endif; ?>

                <div class="field">
                    <label for="username">Username o Email</label>
                    <input id="username" name="username" type="text" value="<?= domo_e($usernameValue) ?>" autocomplete="username" required<?= $usernameValue === '' ? ' autofocus' : '' ?>>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required<?= $usernameValue !== '' ? ' autofocus' : '' ?>>
                </div>

                <button type="submit" class="btn btn-primary btn-block">Accedi a Domo</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

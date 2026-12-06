<?php
declare(strict_types=1);

/**
 * Domo - Wizard Guidato di Installazione (Hosting Linux Aruba & Locale).
 *
 * SICUREZZA:
 * Si blocca automaticamente appena esiste config/install.lock OPPURE
 * quando config/config.php esiste gia e il database contiene almeno un admin configurato.
 */

define('DOMO_INSTALLER_ROOT', __DIR__);

// Controllo immediato versione PHP (compatibile anche con PHP 7.x per evitare errori criptici su 'mixed')
if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $ver = htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">';
    echo '<title>Domo — Versione PHP non supportata</title><link rel="stylesheet" href="assets/css/app.css"></head>';
    echo '<body class="auth-body" style="padding:1.5rem 1rem;"><main class="auth-wrap" style="max-width:620px;"><section class="auth-card">';
    echo '<div class="auth-brand"><img src="assets/icon.svg" alt="Domo" width="44" height="44"><div><h1>Versione PHP non supportata</h1><p>Domo richiede PHP 8.1 o superiore</p></div></div>';
    echo '<div class="alert alert-danger"><div>Il server sta eseguendo <strong>PHP ' . $ver . '</strong>, mentre Domo utilizza sintassi nativa di <strong>PHP 8.1+</strong> (consigliato <strong>PHP 8.2</strong> o <strong>8.3</strong>).</div></div>';
    echo '<div class="lookup-result stack-sm"><strong>Come risolvere su Hosting Linux Aruba (1 minuto):</strong>';
    echo '<ol style="margin:0.35rem 0 0 1.2rem;">';
    echo '<li>Accedi al <strong>Pannello di Controllo Hosting Aruba</strong> (<code>admin.aruba.it</code>).</li>';
    echo '<li>Apri <strong>Hosting Linux → Strumenti e Impostazioni → Scegli versione PHP</strong>.</li>';
    echo '<li>Seleziona <strong>PHP 8.2</strong> o <strong>PHP 8.3</strong> e salva (attendi 1–2 minuti la propagazione).</li>';
    echo '<li>Ricarica questa pagina (<code>install.php</code>).</li>';
    echo '</ol></div>';
    echo '</section></main></body></html>';
    exit;
}

$lockFile = DOMO_INSTALLER_ROOT . '/config/install.lock';
$configFile = DOMO_INSTALLER_ROOT . '/config/config.php';

/**
 * Controlla se l'installazione e gia stata completata.
 */
function domo_installer_is_locked(string $lockFile, string $configFile): bool
{
    if (is_file($lockFile)) {
        return true;
    }

    if (is_file($configFile)) {
        try {
            $cfg = require $configFile;
            if (is_array($cfg) && !empty($cfg['db'])) {
                $driver = strtolower((string) ($cfg['db']['driver'] ?? 'mysql'));
                if ($driver === 'sqlite') {
                    $path = (string) ($cfg['db']['sqlite_path'] ?? DOMO_INSTALLER_ROOT . '/data/domo.sqlite');
                    if (is_file($path)) {
                        $pdo = new PDO('sqlite:' . $path);
                        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND password_hash <> '__FIRST_SETUP__' AND is_active = 1")->fetchColumn();
                        if ($cnt > 0) {
                            return true;
                        }
                    }
                } elseif (!empty($cfg['db']['name']) && !empty($cfg['db']['user'])) {
                    $dsn = sprintf(
                        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                        (string) ($cfg['db']['host'] ?? '127.0.0.1'),
                        (int) ($cfg['db']['port'] ?? 3306),
                        (string) $cfg['db']['name']
                    );
                    $pdo = new PDO($dsn, (string) $cfg['db']['user'], (string) ($cfg['db']['pass'] ?? ''));
                    $cnt = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND password_hash <> '__FIRST_SETUP__' AND is_active = 1")->fetchColumn();
                    if ($cnt > 0) {
                        return true;
                    }
                }
            }
        } catch (Throwable $e) {
            // DB non ancora pronto: consente di completare l'installazione
        }
    }

    return false;
}

if (domo_installer_is_locked($lockFile, $configFile)) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">';
    echo '<title>Domo — Installazione completata</title><link rel="stylesheet" href="assets/css/app.css"></head>';
    echo '<body class="auth-body"><main class="auth-wrap"><section class="auth-card">';
    echo '<h1>Installazione bloccata</h1>';
    echo '<p class="muted">Domo risulta gia installata e protetta (<code>config/install.lock</code> o account amministratore gia attivo).</p>';
    echo '<p class="muted" style="font-size:0.86rem;">Per sicurezza puoi anche eliminare il file <code>install.php</code> dal server.</p>';
    echo '<a class="btn btn-primary btn-block" href="login.php">Vai al Login</a>';
    echo '</section></main></body></html>';
    exit;
}

function h($v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Esegue uno script SQL composto da piu istruzioni in modo sicuro.
 */
function domo_installer_exec_sql_file(PDO $pdo, string $sqlPath, string $driver): void
{
    $sql = file_get_contents($sqlPath);
    if ($sql === false) {
        throw new RuntimeException("Impossibile leggere il file SQL: {$sqlPath}");
    }

    if ($driver === 'sqlite') {
        // Adatta eventuali sintassi MySQL di seed.sql per SQLite
        $sql = preg_replace('/^\s*SET\s+NAMES\s+[^;]+;/im', '', $sql) ?? $sql;
        $sql = str_ireplace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
        $pdo->exec($sql);
        return;
    }

    // Rimuove commenti SQL di riga e divide in statement
    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $clean[] = $line;
    }
    $full = implode("\n", $clean);
    $statements = preg_split('/;\s*(?:\R|$)/', $full) ?: [];

    foreach ($statements as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        $pdo->exec($stmt);
    }
}

// Verifica requisiti hosting
$configDir = DOMO_INSTALLER_ROOT . '/config';
$uploadsDir = DOMO_INSTALLER_ROOT . '/uploads';
$dataDir = DOMO_INSTALLER_ROOT . '/data';
if (!is_dir($uploadsDir)) {
    @mkdir($uploadsDir, 0750, true);
}
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0750, true);
}

$checks = [
    ['label' => 'Versione PHP >= 8.1 (attuale: ' . PHP_VERSION . ')', 'ok' => version_compare(PHP_VERSION, '8.1.0', '>='), 'required' => true],
    ['label' => 'Estensione PDO MySQL (pdo_mysql)', 'ok' => in_array('mysql', PDO::getAvailableDrivers(), true), 'required' => false],
    ['label' => 'Estensione PDO SQLite (pdo_sqlite)', 'ok' => in_array('sqlite', PDO::getAvailableDrivers(), true), 'required' => false],
    ['label' => 'Estensione cURL (barcode, Telegram, WhatsApp, AI)', 'ok' => extension_loaded('curl'), 'required' => true],
    ['label' => 'Estensione OpenSSL (cifratura AES-256 API key AI)', 'ok' => extension_loaded('openssl'), 'required' => true],
    ['label' => 'Estensione JSON', 'ok' => extension_loaded('json'), 'required' => true],
    ['label' => 'Estensione mbstring (UTF-8 / utf8mb4)', 'ok' => extension_loaded('mbstring'), 'required' => true],
    ['label' => 'Estensione fileinfo (verifica MIME allegati)', 'ok' => extension_loaded('fileinfo'), 'required' => false],
    ['label' => 'Permessi di scrittura su config/', 'ok' => is_writable($configDir), 'required' => true],
    ['label' => 'Permessi di scrittura su uploads/', 'ok' => is_dir($uploadsDir) && is_writable($uploadsDir), 'required' => true],
];

$hasFatalReqError = false;
foreach ($checks as $c) {
    if ($c['required'] && !$c['ok']) {
        $hasFatalReqError = true;
    }
}

// Calcolo automatico base_url / base_path suggeriti
$scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
    ? 'https' : 'http';
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
$defaultBasePath = $scriptDir === '' ? '' : $scriptDir;
$defaultBaseUrl = $scheme . '://' . $host . $defaultBasePath;

$error = '';
$success = false;
$generatedInfo = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$hasFatalReqError) {
    $driver = (string) ($_POST['db_driver'] ?? 'mysql') === 'sqlite' ? 'sqlite' : 'mysql';
    $dbHost = trim((string) ($_POST['db_host'] ?? '127.0.0.1'));
    $dbPort = max(1, (int) ($_POST['db_port'] ?? 3306));
    $dbName = trim((string) ($_POST['db_name'] ?? ''));
    $dbUser = trim((string) ($_POST['db_user'] ?? ''));
    $dbPass = (string) ($_POST['db_pass'] ?? '');
    $baseUrl = rtrim(trim((string) ($_POST['base_url'] ?? $defaultBaseUrl)), '/');
    $basePath = trim((string) ($_POST['base_path'] ?? $defaultBasePath));
    if ($basePath === '/') {
        $basePath = '';
    } elseif ($basePath !== '' && substr($basePath, 0, 1) !== '/') {
        $basePath = '/' . $basePath;
    }

    $adminUser = trim((string) ($_POST['admin_username'] ?? 'admin'));
    $adminName = trim((string) ($_POST['admin_display_name'] ?? 'Amministratore'));
    $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
    $adminPass = (string) ($_POST['admin_password'] ?? '');
    $adminPass2 = (string) ($_POST['admin_password_confirm'] ?? '');
    $importDemo = !empty($_POST['import_demo']);

    if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $adminUser)) {
        $error = 'Username admin non valido (3-64 caratteri alfanumerici).';
    } elseif (strlen($adminPass) < 8) {
        $error = 'La password admin deve avere almeno 8 caratteri.';
    } elseif (!hash_equals($adminPass, $adminPass2)) {
        $error = 'Le due password admin non coincidono.';
    } elseif ($adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Indirizzo email admin non valido.';
    } elseif ($driver === 'mysql' && ($dbHost === '' || $dbName === '' || $dbUser === '')) {
        $error = 'Compila host, nome database e utente MySQL Aruba.';
    } else {
        try {
            $pdoOpts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];

            if ($driver === 'sqlite') {
                if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                    throw new RuntimeException('Driver pdo_sqlite non disponibile.');
                }
                $sqlitePath = DOMO_INSTALLER_ROOT . '/data/domo.sqlite';
                $dataHt = DOMO_INSTALLER_ROOT . '/data/.htaccess';
                if (!is_file($dataHt)) {
                    @file_put_contents($dataHt, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes\n", LOCK_EX);
                }
                $pdo = new PDO('sqlite:' . $sqlitePath, null, null, $pdoOpts);
                $pdo->exec('PRAGMA foreign_keys = ON;');
                $sqliteSchema = is_file(DOMO_INSTALLER_ROOT . '/sql/schema_sqlite.sql')
                    ? DOMO_INSTALLER_ROOT . '/sql/schema_sqlite.sql'
                    : DOMO_INSTALLER_ROOT . '/sql/schema.sqlite.sql';
                domo_installer_exec_sql_file($pdo, $sqliteSchema, 'sqlite');
            } else {
                if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
                    throw new RuntimeException('Driver pdo_mysql non disponibile.');
                }
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
                $pdo = new PDO($dsn, $dbUser, $dbPass, $pdoOpts);
                domo_installer_exec_sql_file($pdo, DOMO_INSTALLER_ROOT . '/sql/schema.sql', 'mysql');
            }

            // Configura il primo account admin
            $hash = password_hash($adminPass, PASSWORD_DEFAULT);
            $calToken = bin2hex(random_bytes(32));
            $now = date('Y-m-d H:i:s');

            $existingAdminId = (int) $pdo->query("SELECT id FROM users WHERE username = 'admin' LIMIT 1")->fetchColumn();
            if ($existingAdminId > 0) {
                $upd = $pdo->prepare(
                    'UPDATE users
                     SET username = :u, display_name = :dn, email = :em, password_hash = :ph,
                         role = \'admin\', is_active = 1, must_change_password = 0, calendar_token = :ct, updated_at = :now
                     WHERE id = :id'
                );
                $upd->execute([
                    ':u' => $adminUser,
                    ':dn' => $adminName !== '' ? $adminName : 'Amministratore',
                    ':em' => $adminEmail !== '' ? $adminEmail : null,
                    ':ph' => $hash,
                    ':ct' => $calToken,
                    ':now' => $now,
                    ':id' => $existingAdminId,
                ]);
                $adminFinalId = $existingAdminId;
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO users (username, display_name, email, password_hash, role, is_active, must_change_password, theme_preference, calendar_token, created_at, updated_at)
                     VALUES (:u, :dn, :em, :ph, \'admin\', 1, 0, \'system\', :ct, :c, :up)'
                );
                $ins->execute([
                    ':u' => $adminUser,
                    ':dn' => $adminName !== '' ? $adminName : 'Amministratore',
                    ':em' => $adminEmail !== '' ? $adminEmail : null,
                    ':ph' => $hash,
                    ':ct' => $calToken,
                    ':c' => $now,
                    ':up' => $now,
                ]);
                $adminFinalId = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)')
                    ->execute([':uid' => $adminFinalId, ':c' => $now, ':u' => $now]);
            }

            // Segna come applicate le migrazioni gia incluse nello schema appena creato
            $migFiles = glob(DOMO_INSTALLER_ROOT . '/sql/migrations/*.sql') ?: [];
            $migSql = $driver === 'sqlite'
                ? 'INSERT OR IGNORE INTO schema_migrations (version, description, applied_at) VALUES (:v, :d, :a)'
                : 'INSERT IGNORE INTO schema_migrations (version, description, applied_at) VALUES (:v, :d, :a)';
            $migIns = $pdo->prepare($migSql);
            foreach ($migFiles as $mf) {
                $ver = pathinfo(basename($mf), PATHINFO_FILENAME);
                $migIns->execute([':v' => $ver, ':d' => 'Inclusa nello schema iniziale', ':a' => $now]);
            }

            // Caricamento opzionale del dataset dimostrativo italiano (is_demo = 1)
            $demoInsertedCount = 0;
            if ($importDemo && is_file(DOMO_INSTALLER_ROOT . '/includes/demo_dataset.php')) {
                require_once DOMO_INSTALLER_ROOT . '/includes/demo_dataset.php';
                $demoRes = domo_demo_load($pdo, $adminFinalId, $adminName !== '' ? $adminName : 'Amministratore', $driver);
                $demoInsertedCount = (int) ($demoRes['inserted_total'] ?? 0);
            }

            // Genera chiavi crittografiche casuali e scrive config/config.php
            $cronSecret = bin2hex(random_bytes(32));
            $aiEncKey = bin2hex(random_bytes(32));

            $cfgExport = [
                'app' => [
                    'name' => 'Domo',
                    'base_url' => $baseUrl,
                    'base_path' => $basePath,
                    'timezone' => 'Europe/Rome',
                    'debug' => false,
                    'allow_first_run_setup' => false,
                    'demo_mode' => false,
                    'demo_reset_hours' => 6,
                    'donation_url' => '',
                ],
                'db' => [
                    'driver' => $driver,
                    'sqlite_path' => DOMO_INSTALLER_ROOT . '/data/domo.sqlite',
                    'host' => $dbHost,
                    'port' => $dbPort,
                    'name' => $dbName,
                    'user' => $dbUser,
                    'pass' => $dbPass,
                    'charset' => 'utf8mb4',
                ],
                'security' => [
                    'session_name' => 'DOMO_SESSID',
                    'session_lifetime' => 604800,
                    'session_regenerate_interval' => 1800,
                    'cookie_secure' => 'auto',
                    'cookie_samesite' => 'Lax',
                    'cron_secret' => $cronSecret,
                    'allow_http_cron' => true,
                    'ai_encryption_key' => $aiEncKey,
                ],
                'notifications' => [
                    'mail' => [
                        'transport' => 'mail',
                        'from_email' => $adminEmail !== '' ? $adminEmail : 'noreply@' . preg_replace('/:\d+$/', '', $host),
                        'from_name' => 'Domo',
                        'smtp_host' => 'smtps.aruba.it',
                        'smtp_port' => 465,
                        'smtp_encryption' => 'ssl',
                        'smtp_user' => '',
                        'smtp_pass' => '',
                    ],
                    'webpush' => [
                        'vapid_subject' => 'mailto:' . ($adminEmail !== '' ? $adminEmail : 'admin@localhost'),
                        'vapid_public_key' => '',
                        'vapid_private_key' => '',
                    ],
                    'telegram' => [
                        'default_bot_token' => '',
                    ],
                    'whatsapp' => [
                        'default_provider' => 'none',
                        'default_webhook_url' => '',
                        'cloud_api_token' => '',
                        'cloud_api_phone_number_id' => '',
                    ],
                ],
                'external_apis' => [
                    'user_agent' => 'DomoHomeApp/1.0 (+' . $baseUrl . ')',
                    'timeout_seconds' => 6,
                    'upcitemdb_api_key' => '',
                ],
                'backup' => [
                    'local_dir' => DOMO_INSTALLER_ROOT . '/backups',
                ],
            ];

            $phpCode = "<?php\ndeclare(strict_types=1);\n\n// Generato automaticamente da Domo install.php il {$now}\nreturn " . var_export($cfgExport, true) . ";\n";
            if (file_put_contents($configFile, $phpCode, LOCK_EX) === false) {
                throw new RuntimeException('Impossibile scrivere config/config.php. Verifica i permessi di scrittura su config/.');
            }

            // Blocca definitivamente install.php creando config/install.lock
            file_put_contents($lockFile, "installed_at={$now}\ndriver={$driver}\n", LOCK_EX);

            $success = true;
            $generatedInfo = [
                'cron_url' => $baseUrl . '/cron/notify_runner.php?key=' . $cronSecret,
                'admin_user' => $adminUser,
                'driver' => $driver,
                'demo_count' => $demoInsertedCount,
            ];
        } catch (Throwable $e) {
            $error = 'Errore durante l\'installazione: ' . $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Installazione guidata · Domo</title>
    <link rel="icon" type="image/svg+xml" href="assets/icons/favicon.svg">
    <link rel="shortcut icon" href="assets/icons/favicon.ico">
    <link rel="apple-touch-icon" sizes="180x180" href="assets/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= (string) (@filemtime(__DIR__ . '/assets/css/app.css') ?: '13') ?>">
</head>
<body class="auth-body" style="padding:1.5rem 1rem;">
<main style="width:100%;max-width:760px;">
    <section class="auth-card">
        <div class="auth-brand">
            <img src="assets/icon.svg" alt="Domo" width="44" height="44">
            <div>
                <h1>Installazione guidata Domo</h1>
                <p>Verifica requisiti Aruba, configurazione database, chiavi crittografiche e primo utente admin</p>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <div>
                    <strong>Installazione completata con successo!</strong><br>
                    <code>config/config.php</code> generato, schema applicato e <code>install.php</code> bloccato tramite <code>config/install.lock</code>.
                </div>
            </div>
            <div class="lookup-result stack-sm">
                <div><strong>Account admin:</strong> <code><?= h($generatedInfo['admin_user']) ?></code></div>
                <div><strong>Database:</strong> <code><?= h(strtoupper($generatedInfo['driver'])) ?></code></div>
                <?php if (!empty($generatedInfo['demo_count'])): ?>
                    <div><strong>Dati demo caricati:</strong> <span class="badge badge-info"><?= (int) $generatedInfo['demo_count'] ?> record di esempio</span> <small class="muted">(rimovibili in qualsiasi momento da Impostazioni → Sistema)</small></div>
                <?php endif; ?>
                <div><strong>URL Cron Job Aruba (salvalo):</strong><br><code style="word-break:break-all;"><?= h($generatedInfo['cron_url']) ?></code></div>
            </div>
            <p class="muted" style="font-size:0.86rem;">
                Ricorda di attivare il redirect HTTPS in <code>.htaccess</code> su Aruba e, se preferisci, puoi eliminare <code>install.php</code> dal server.
            </p>
            <a class="btn btn-primary btn-block" href="login.php">Accedi ora a Domo</a>
        <?php else: ?>
            <!-- Step 1: Verifica requisiti PHP -->
            <div class="stack-sm">
                <h3>1. Verifica requisiti server</h3>
                <div class="table-wrap">
                    <table class="data-table">
                        <tbody>
                        <?php foreach ($checks as $c): ?>
                            <tr>
                                <td><?= h($c['label']) ?></td>
                                <td style="text-align:right;">
                                    <?php if ($c['ok']): ?>
                                        <span class="badge badge-success">OK</span>
                                    <?php elseif ($c['required']): ?>
                                        <span class="badge badge-danger">Mancante</span>
                                    <?php else: ?>
                                        <span class="badge badge-warning">Opzionale</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
            <?php endif; ?>

            <?php if ($hasFatalReqError): ?>
                <div class="alert alert-danger">
                    Risolvi i requisiti mancanti indicati in rosso dal pannello hosting Aruba (PHP 8.x + permessi cartelle) e ricarica questa pagina.
                </div>
            <?php else: ?>
                <form method="post" action="install.php" class="stack-md">
                    <h3>2. Scelta Motore Database &amp; URL</h3>
                    <div class="form-grid">
                        <label class="lookup-result" style="margin-top:0;cursor:pointer;display:flex;gap:0.65rem;align-items:flex-start;">
                            <input type="radio" name="db_driver" value="sqlite" <?= (($_POST['db_driver'] ?? 'sqlite') === 'sqlite') ? 'checked' : '' ?> style="margin-top:0.2rem;">
                            <div>
                                <strong>SQLite 3</strong> <span class="badge badge-success">Avvio immediato</span>
                                <div class="muted" style="font-size:0.82rem;margin-top:0.2rem;">
                                    Consigliato per avvio immediato senza configurare un server DB (PC locale, VPS leggero o Docker). Crea il file protetto <code>data/domo.sqlite</code>.
                                </div>
                            </div>
                        </label>
                        <label class="lookup-result" style="margin-top:0;cursor:pointer;display:flex;gap:0.65rem;align-items:flex-start;">
                            <input type="radio" name="db_driver" value="mysql" <?= (($_POST['db_driver'] ?? '') === 'mysql') ? 'checked' : '' ?> style="margin-top:0.2rem;">
                            <div>
                                <strong>MySQL / MariaDB</strong> <span class="badge badge-primary">Hosting / Aruba</span>
                                <div class="muted" style="font-size:0.82rem;margin-top:0.2rem;">
                                    Consigliato per hosting condiviso (Aruba, cPanel, Plesk) o installazioni multi-utente ad alte prestazioni.
                                </div>
                            </div>
                        </label>
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label for="base_url">URL base dell'app</label>
                            <input type="url" id="base_url" name="base_url" value="<?= h($_POST['base_url'] ?? $defaultBaseUrl) ?>" required>
                        </div>
                        <div class="field">
                            <label for="base_path">Percorso relativo (vuoto se in root)</label>
                            <input type="text" id="base_path" name="base_path" value="<?= h($_POST['base_path'] ?? $defaultBasePath) ?>" placeholder="/domo">
                        </div>
                    </div>

                    <div id="mysqlFields" class="form-grid">
                        <div class="field">
                            <label for="db_host">Host MySQL / MariaDB</label>
                            <input type="text" id="db_host" name="db_host" value="<?= h($_POST['db_host'] ?? '127.0.0.1') ?>" placeholder="31.11.39.xxx o localhost">
                        </div>
                        <div class="field">
                            <label for="db_port">Porta</label>
                            <input type="number" id="db_port" name="db_port" value="<?= h($_POST['db_port'] ?? '3306') ?>">
                        </div>
                        <div class="field">
                            <label for="db_name">Nome Database</label>
                            <input type="text" id="db_name" name="db_name" value="<?= h($_POST['db_name'] ?? '') ?>" placeholder="Sql123456_1">
                        </div>
                        <div class="field">
                            <label for="db_user">Utente Database</label>
                            <input type="text" id="db_user" name="db_user" value="<?= h($_POST['db_user'] ?? '') ?>" placeholder="Sql123456">
                        </div>
                        <div class="field">
                            <label for="db_pass">Password Database</label>
                            <input type="password" id="db_pass" name="db_pass" value="">
                        </div>
                    </div>

                    <label class="checkbox-row">
                        <input type="checkbox" name="import_demo" value="1" <?= isset($_POST['import_demo']) ? 'checked' : '' ?>>
                        <span><strong>Popola Domo con dati demo di esempio</strong> per esplorare subito tutte le funzionalita (prodotti, dispensa, spesa, pulizie, manutenzioni, 3 animali, giardino e storico — rimovibili con 1 clic da Impostazioni → Sistema)</span>
                    </label>

                    <h3>3. Primo account Amministratore</h3>
                    <div class="form-grid">
                        <div class="field">
                            <label for="admin_username">Username admin *</label>
                            <input type="text" id="admin_username" name="admin_username" value="<?= h($_POST['admin_username'] ?? 'admin') ?>" required>
                        </div>
                        <div class="field">
                            <label for="admin_display_name">Nome visualizzato *</label>
                            <input type="text" id="admin_display_name" name="admin_display_name" value="<?= h($_POST['admin_display_name'] ?? 'Amministratore') ?>" required>
                        </div>
                        <div class="field">
                            <label for="admin_email">Email (opzionale)</label>
                            <input type="email" id="admin_email" name="admin_email" value="<?= h($_POST['admin_email'] ?? '') ?>">
                        </div>
                    </div>

                    <div class="form-grid">
                        <div class="field">
                            <label for="admin_password">Password admin * (min. 8 caratteri)</label>
                            <input type="password" id="admin_password" name="admin_password" minlength="8" required>
                        </div>
                        <div class="field">
                            <label for="admin_password_confirm">Conferma password *</label>
                            <input type="password" id="admin_password_confirm" name="admin_password_confirm" minlength="8" required>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block">Testa connessione e installa Domo</button>
                </form>
                <script>
                    (function () {
                        const radios = document.querySelectorAll('input[name="db_driver"]');
                        const box = document.getElementById('mysqlFields');
                        const sync = () => {
                            const checked = document.querySelector('input[name="db_driver"]:checked');
                            box.hidden = !checked || checked.value === 'sqlite';
                        };
                        radios.forEach((r) => r.addEventListener('change', sync));
                        sync();
                    })();
                </script>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

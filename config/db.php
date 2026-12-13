<?php
declare(strict_types=1);

/**
 * Domo - Caricamento configurazione e connessione PDO MySQL (utf8mb4).
 */

if (!defined('DOMO_ROOT')) {
    define('DOMO_ROOT', dirname(__DIR__));
}

/**
 * Restituisce l'intera configurazione o un valore tramite dot-notation
 * (es. domo_config('db.host'), domo_config('app.timezone', 'Europe/Rome')).
 *
 * @param string|null $path
 * @param mixed $default
 * @return mixed
 */
function domo_config(?string $path = null, mixed $default = null): mixed
{
    static $config = null;

    if ($config === null) {
        $configFile = __DIR__ . '/config.php';
        if (!is_file($configFile)) {
            domo_fatal_bootstrap_error(
                'File di configurazione mancante: copia config/config.example.php in config/config.php e inserisci i parametri del database.'
            );
        }

        $loaded = require $configFile;
        if (!is_array($loaded)) {
            domo_fatal_bootstrap_error('Il file config/config.php non restituisce un array valido.');
        }

        $config = $loaded;

        $timezone = (string) ($config['app']['timezone'] ?? 'Europe/Rome');
        if ($timezone !== '') {
            @date_default_timezone_set($timezone);
        }
    }

    if ($path === null || $path === '') {
        return $config;
    }

    $segments = explode('.', $path);
    $current = $config;
    foreach ($segments as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            return $default;
        }
        $current = $current[$segment];
    }

    return $current;
}

/**
 * Restituisce il driver database attivo ('mysql' oppure 'sqlite').
 */
function domo_db_driver(): string
{
    $driver = strtolower(trim((string) domo_config('db.driver', 'mysql')));
    return $driver === 'sqlite' ? 'sqlite' : 'mysql';
}

/**
 * Restituisce data/ora corrente nel fuso configurato (portabile tra MySQL e SQLite).
 */
function domo_now(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Restituisce una connessione PDO singleton configurata per MySQL (utf8mb4)
 * oppure SQLite (per sviluppo/uso locale su PC con auto-inizializzazione schema).
 */
function domo_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = domo_db_driver();

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
    ];

    try {
        if ($driver === 'sqlite') {
            if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                $iniPath = php_ini_loaded_file() ?: 'php.ini';
                domo_fatal_bootstrap_error(
                    "Estensione PHP 'pdo_sqlite' non attiva (driver PDO disponibili: "
                    . implode(', ', PDO::getAvailableDrivers())
                    . "). Abilita 'extension=pdo_sqlite' in {$iniPath} oppure avvia il server locale con: php -d extension=pdo_sqlite -S localhost:8080"
                );
            }

            $sqlitePath = (string) domo_config('db.sqlite_path', DOMO_ROOT . '/data/domo.sqlite');
            $dir = dirname($sqlitePath);
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                domo_fatal_bootstrap_error("Impossibile creare la directory per il database SQLite: {$dir}");
            }
            // Assicura la protezione HTTP della directory data/ (Deny from all)
            $dataHt = $dir . '/.htaccess';
            if (!is_file($dataHt)) {
                @file_put_contents(
                    $dataHt,
                    "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\nOptions -Indexes\n",
                    LOCK_EX
                );
            }

            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');

            // Auto-inizializza lo schema SQLite se il DB e nuovo/vuoto
            $hasUsers = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
            if ($hasUsers === false) {
                $schemaFile = is_file(DOMO_ROOT . '/sql/schema_sqlite.sql')
                    ? DOMO_ROOT . '/sql/schema_sqlite.sql'
                    : DOMO_ROOT . '/sql/schema.sqlite.sql';
                if (!is_file($schemaFile)) {
                    domo_fatal_bootstrap_error('File sql/schema_sqlite.sql mancante per inizializzare SQLite.');
                }
                $sql = file_get_contents($schemaFile);
                if ($sql === false) {
                    domo_fatal_bootstrap_error('Impossibile leggere sql/schema_sqlite.sql.');
                }
                $pdo->exec($sql);
            } else {
                domo_ensure_sqlite_migrations($pdo);
            }

            return $pdo;
        }

        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            domo_fatal_bootstrap_error("Estensione PHP 'pdo_mysql' non attiva sul server.");
        }

        $host = (string) domo_config('db.host', '127.0.0.1');
        $port = (int) domo_config('db.port', 3306);
        $dbname = (string) domo_config('db.name', '');
        $user = (string) domo_config('db.user', '');
        $pass = (string) domo_config('db.pass', '');
        $charset = (string) domo_config('db.charset', 'utf8mb4');

        if ($dbname === '' || $user === '') {
            domo_fatal_bootstrap_error('Credenziali database non configurate in config/config.php.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $dbname,
            $charset
        );

        if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci";
        }

        $pdo = new PDO($dsn, $user, $pass, $options);
    } catch (PDOException $e) {
        $debug = (bool) domo_config('app.debug', false);
        error_log("[Domo DB:{$driver}] Connessione fallita: " . $e->getMessage());
        $publicMessage = $debug
            ? "Errore connessione database ({$driver}): " . $e->getMessage()
            : 'Servizio temporaneamente non disponibile: impossibile connettersi al database.';
        domo_fatal_bootstrap_error($publicMessage);
    }

    return $pdo;
}

/**
 * Assicura la presenza della colonna is_demo (0/1) nelle tabelle operative
 * sia su SQLite sia su MySQL (idempotente, sicura su DB gia esistenti).
 */
function domo_ensure_is_demo_columns(PDO $pdo, ?string $driver = null): void
{
    $drv = $driver ?? domo_db_driver();
    $tables = [
        'products',
        'pantry_items',
        'shopping_items',
        'cleaning_tasks',
        'maintenance_items',
        'pets',
        'pet_care_schedules',
        'garden_tasks',
        'personal_care_schedules',
        'recipes',
        'meal_plan_entries',
        'household_notes',
        'reusable_checklists',
        'household_contacts',
        'operational_history',
    ];

    foreach ($tables as $tbl) {
        try {
            if ($drv === 'sqlite') {
                $cols = $pdo->query("PRAGMA table_info({$tbl})")->fetchAll(PDO::FETCH_COLUMN, 1);
                if (!empty($cols) && !in_array('is_demo', $cols, true)) {
                    $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN is_demo INTEGER NOT NULL DEFAULT 0");
                }
            } else {
                $col = $pdo->query("SHOW COLUMNS FROM `{$tbl}` LIKE 'is_demo'")->fetch();
                if ($col === false) {
                    $pdo->exec("ALTER TABLE `{$tbl}` ADD COLUMN `is_demo` TINYINT(1) NOT NULL DEFAULT 0");
                }
            }
        } catch (Throwable $e) {
            // Ignora eventuali tabelle non ancora create in fasi intermedie
        }
    }
}

/**
 * Auto-migrazione incrementale e sicura per database SQLite locali gia esistenti
 * (crea lookup_options, rimuove vecchi CHECK rigidi e aggiunge maintenance_items.room).
 */
function domo_ensure_sqlite_migrations(PDO $pdo): void
{
    // Migrazione 6: colonna is_demo sulle tabelle operative (gestione dati demo)
    domo_ensure_is_demo_columns($pdo, 'sqlite');

    // Migrazione 5: tabelle sistema temi (app_settings + user_theme_settings)
    $hasThemesTbl = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'user_theme_settings'")->fetchColumn();
    if ($hasThemesTbl === false) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT NULL DEFAULT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
            );
            CREATE TABLE IF NOT EXISTS user_theme_settings (
                user_id INTEGER PRIMARY KEY,
                active_theme_slug TEXT NOT NULL DEFAULT 'nordic-light',
                theme_overrides_json TEXT NULL DEFAULT NULL,
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
            );
            INSERT OR IGNORE INTO app_settings (setting_key, setting_value) VALUES ('default_theme_slug', 'nordic-light');
        ");
    }

    // Migrazione 4: tabelle login_attempts (anti-brute-force) e schema_migrations
    $hasLoginAtt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'login_attempts'")->fetchColumn();
    if ($hasLoginAtt === false) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS login_attempts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip_address TEXT NOT NULL,
                username_attempted TEXT NOT NULL,
                attempted_at TEXT NOT NULL,
                is_success INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_time ON login_attempts(ip_address, attempted_at);
            CREATE INDEX IF NOT EXISTS idx_login_attempts_user_time ON login_attempts(username_attempted, attempted_at);
            CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                description TEXT NOT NULL,
                applied_at TEXT NOT NULL
            );
        ");
    }

    // Migrazione 3: tabella attachments (allegati protetti Manutenzioni e Animali)
    $hasAtt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'attachments'")->fetchColumn();
    if ($hasAtt === false) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS attachments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                entity_type TEXT NOT NULL CHECK (entity_type IN ('maintenance', 'pet', 'pet_care')),
                entity_id INTEGER NOT NULL,
                original_name TEXT NOT NULL,
                stored_name TEXT NOT NULL UNIQUE,
                mime_type TEXT NOT NULL,
                file_size INTEGER NOT NULL DEFAULT 0,
                notes TEXT NULL DEFAULT NULL,
                uploaded_by INTEGER NULL DEFAULT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS idx_attachments_entity ON attachments(entity_type, entity_id);
        ");
    }

    // Migrazione 2: tabella ai_settings (AI BYOK opzionale)
    $hasAi = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'ai_settings'")->fetchColumn();
    if ($hasAi === false) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL UNIQUE,
                provider TEXT NOT NULL DEFAULT 'none' CHECK (provider IN ('none', 'gemini', 'openai', 'anthropic', 'openai_compatible')),
                api_key_encrypted TEXT NULL DEFAULT NULL,
                api_key_hint TEXT NULL DEFAULT NULL,
                model_name TEXT NULL DEFAULT NULL,
                custom_endpoint TEXT NULL DEFAULT NULL,
                is_shared_with_family INTEGER NOT NULL DEFAULT 0,
                is_enabled INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS idx_ai_settings_shared ON ai_settings(is_enabled, is_shared_with_family);
        ");
    }

    $hasLookups = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'lookup_options'")->fetchColumn();
    if ($hasLookups !== false) {
        return;
    }

    $pdo->exec('PRAGMA foreign_keys = OFF;');
    $pdo->beginTransaction();

    try {
        // 1. Crea lookup_options e popola i valori predefiniti
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS lookup_options (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                domain TEXT NOT NULL CHECK (domain IN ('shopping_category', 'pantry_location', 'house_room', 'pet_care_type')),
                label TEXT NOT NULL,
                icon_or_color TEXT NULL DEFAULT NULL,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                UNIQUE (domain, label)
            );
            CREATE INDEX IF NOT EXISTS idx_lookup_domain_active_sort ON lookup_options(domain, is_active, sort_order);
        ");

        $seedRows = [
            ['shopping_category', 'Ortofrutta', '#16a34a', 10],
            ['shopping_category', 'Latticini e Uova', '#0ea5e9', 20],
            ['shopping_category', 'Carne', '#dc2626', 30],
            ['shopping_category', 'Pesce', '#0284c7', 40],
            ['shopping_category', 'Pane e Forno', '#d97706', 50],
            ['shopping_category', 'Dispensa e Pasta', '#ca8a04', 60],
            ['shopping_category', 'Surgelati', '#2563eb', 70],
            ['shopping_category', 'Bevande', '#0891b2', 80],
            ['shopping_category', 'Colazione e Snack', '#ea580c', 90],
            ['shopping_category', 'Detersivi e Pulizia', '#7c3aed', 100],
            ['shopping_category', 'Igiene Persona', '#db2777', 110],
            ['shopping_category', 'Animali', '#0f766e', 120],
            ['shopping_category', 'Giardino', '#15803d', 130],
            ['shopping_category', 'Farmacia', '#e11d48', 140],
            ['shopping_category', 'Altro', '#64748b', 150],

            ['pantry_location', 'Frigorifero', '#0284c7', 10],
            ['pantry_location', 'Freezer', '#2563eb', 20],
            ['pantry_location', 'Dispensa cucina', '#0f766e', 30],
            ['pantry_location', 'Ripostiglio', '#7c3aed', 40],
            ['pantry_location', 'Lavanderia', '#0891b2', 50],
            ['pantry_location', 'Cantina', '#92400e', 60],
            ['pantry_location', 'Garage', '#475569', 70],
            ['pantry_location', 'Altro', '#64748b', 80],

            ['house_room', 'Cucina', '#ea580c', 10],
            ['house_room', 'Soggiorno', '#0f766e', 20],
            ['house_room', 'Camera matrimoniale', '#4f46e5', 30],
            ['house_room', 'Camera 2', '#6366f1', 40],
            ['house_room', 'Bagno principale', '#0284c7', 50],
            ['house_room', 'Bagno servizio', '#0891b2', 60],
            ['house_room', 'Ingresso / Corridoio', '#64748b', 70],
            ['house_room', 'Lavanderia / Ripostiglio', '#7c3aed', 80],
            ['house_room', 'Balcone / Terrazzo', '#16a34a', 90],
            ['house_room', 'Giardino / Esterno', '#15803d', 100],
            ['house_room', 'Generale', '#475569', 110],

            ['pet_care_type', 'Vaccini', '#0f766e', 10],
            ['pet_care_type', 'Visite veterinarie', '#0284c7', 20],
            ['pet_care_type', 'Farmaci', '#dc2626', 30],
            ['pet_care_type', 'Terapie cicliche', '#e11d48', 40],
            ['pet_care_type', 'Antiparassitari', '#d97706', 50],
            ['pet_care_type', 'Toelettatura', '#9333ea', 60],
            ['pet_care_type', 'Pesatura', '#0891b2', 70],
            ['pet_care_type', 'Scorte dedicate', '#15803d', 80],
            ['pet_care_type', 'Altro', '#64748b', 90],
        ];
        $insSeed = $pdo->prepare(
            'INSERT OR IGNORE INTO lookup_options (domain, label, icon_or_color, sort_order, is_active) VALUES (?, ?, ?, ?, 1)'
        );
        foreach ($seedRows as $sr) {
            $insSeed->execute($sr);
        }

        // 2. Aggiunge colonna room a maintenance_items se assente
        $mCols = array_column($pdo->query('PRAGMA table_info(maintenance_items)')->fetchAll(), 'name');
        if (!in_array('room', $mCols, true)) {
            $pdo->exec('ALTER TABLE maintenance_items ADD COLUMN room TEXT NULL DEFAULT NULL;');
        }

        // 3. Ricrea products, pantry_items e pet_care_schedules senza i vecchi vincoli CHECK rigidi
        $prodSql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'products'")->fetchColumn();
        if (str_contains($prodSql, 'CHECK (default_location IN')) {
            $pdo->exec("
                CREATE TABLE products_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ean TEXT NULL UNIQUE,
                    name TEXT NOT NULL,
                    brand TEXT NULL DEFAULT NULL,
                    category TEXT NOT NULL DEFAULT 'Altro',
                    is_food INTEGER NOT NULL DEFAULT 1,
                    default_unit TEXT NOT NULL DEFAULT 'pz',
                    default_min_threshold REAL NOT NULL DEFAULT 1.00,
                    default_location TEXT NOT NULL DEFAULT 'Dispensa cucina',
                    image_url TEXT NULL DEFAULT NULL,
                    lookup_source TEXT NOT NULL DEFAULT 'manual' CHECK (lookup_source IN ('local', 'openfoodfacts', 'openproductsfacts', 'upcitemdb', 'manual')),
                    notes TEXT NULL DEFAULT NULL,
                    is_archived INTEGER NOT NULL DEFAULT 0,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
                );
                INSERT INTO products_new SELECT * FROM products;
                DROP TABLE products;
                ALTER TABLE products_new RENAME TO products;
                CREATE INDEX IF NOT EXISTS idx_products_name ON products(name);
                CREATE INDEX IF NOT EXISTS idx_products_category ON products(category);
                CREATE INDEX IF NOT EXISTS idx_products_is_food ON products(is_food);
                CREATE INDEX IF NOT EXISTS idx_products_archived ON products(is_archived);
            ");
        }

        $pantrySql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'pantry_items'")->fetchColumn();
        if (str_contains($pantrySql, 'CHECK (location IN')) {
            $pdo->exec("
                CREATE TABLE pantry_items_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id INTEGER NULL DEFAULT NULL,
                    custom_name TEXT NOT NULL,
                    location TEXT NOT NULL DEFAULT 'Dispensa cucina',
                    quantity REAL NOT NULL DEFAULT 1.00,
                    unit TEXT NOT NULL DEFAULT 'pz',
                    min_threshold REAL NOT NULL DEFAULT 0.00,
                    auto_reorder INTEGER NOT NULL DEFAULT 1,
                    expiry_date TEXT NULL DEFAULT NULL,
                    opened_at TEXT NULL DEFAULT NULL,
                    lot_code TEXT NULL DEFAULT NULL,
                    notes TEXT NULL DEFAULT NULL,
                    updated_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE,
                    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
                );
                INSERT INTO pantry_items_new SELECT * FROM pantry_items;
                DROP TABLE pantry_items;
                ALTER TABLE pantry_items_new RENAME TO pantry_items;
                CREATE INDEX IF NOT EXISTS idx_pantry_product ON pantry_items(product_id);
                CREATE INDEX IF NOT EXISTS idx_pantry_location ON pantry_items(location);
                CREATE INDEX IF NOT EXISTS idx_pantry_expiry ON pantry_items(expiry_date);
                CREATE INDEX IF NOT EXISTS idx_pantry_stock ON pantry_items(quantity, min_threshold);
            ");
        }

        $petSql = (string) $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'pet_care_schedules'")->fetchColumn();
        if (str_contains($petSql, 'CHECK (care_type IN')) {
            $pdo->exec("
                CREATE TABLE pet_care_schedules_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    pet_id INTEGER NOT NULL,
                    care_type TEXT NOT NULL DEFAULT 'Farmaci',
                    title TEXT NOT NULL,
                    dosage_or_notes TEXT NULL DEFAULT NULL,
                    product_id INTEGER NULL DEFAULT NULL,
                    is_recurring INTEGER NOT NULL DEFAULT 1,
                    recurrence_unit TEXT NOT NULL DEFAULT 'days' CHECK (recurrence_unit IN ('none', 'hours', 'days', 'weeks', 'months', 'years')),
                    recurrence_value INTEGER NOT NULL DEFAULT 1,
                    next_due_at TEXT NOT NULL,
                    remind_days_before INTEGER NOT NULL DEFAULT 1,
                    last_done_at TEXT NULL DEFAULT NULL,
                    last_done_by INTEGER NULL DEFAULT NULL,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                    FOREIGN KEY (pet_id) REFERENCES pets(id) ON DELETE CASCADE ON UPDATE CASCADE,
                    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE,
                    FOREIGN KEY (last_done_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
                );
                INSERT INTO pet_care_schedules_new SELECT * FROM pet_care_schedules;
                DROP TABLE pet_care_schedules;
                ALTER TABLE pet_care_schedules_new RENAME TO pet_care_schedules;
                CREATE INDEX IF NOT EXISTS idx_pet_care_pet ON pet_care_schedules(pet_id);
                CREATE INDEX IF NOT EXISTS idx_pet_care_active_due ON pet_care_schedules(is_active, next_due_at);
                CREATE INDEX IF NOT EXISTS idx_pet_care_type ON pet_care_schedules(care_type);
                CREATE INDEX IF NOT EXISTS idx_pet_care_product ON pet_care_schedules(product_id);
            ");
        }

        // 4. Allinea eventuali vecchi valori slug alle nuove label leggibili
        $pdo->exec("
            UPDATE products SET default_location = 'Dispensa cucina' WHERE default_location = 'dispensa';
            UPDATE products SET default_location = 'Frigorifero' WHERE default_location = 'frigo';
            UPDATE products SET default_location = 'Freezer' WHERE default_location = 'freezer';
            UPDATE products SET default_location = 'Ripostiglio' WHERE default_location = 'ripostiglio';
            UPDATE products SET default_location = 'Altro' WHERE default_location = 'altro';

            UPDATE pantry_items SET location = 'Dispensa cucina' WHERE location = 'dispensa';
            UPDATE pantry_items SET location = 'Frigorifero' WHERE location = 'frigo';
            UPDATE pantry_items SET location = 'Freezer' WHERE location = 'freezer';
            UPDATE pantry_items SET location = 'Ripostiglio' WHERE location = 'ripostiglio';
            UPDATE pantry_items SET location = 'Altro' WHERE location = 'altro';

            UPDATE pet_care_schedules SET care_type = 'Vaccini' WHERE care_type = 'vaccine';
            UPDATE pet_care_schedules SET care_type = 'Visite veterinarie' WHERE care_type = 'vet_visit';
            UPDATE pet_care_schedules SET care_type = 'Farmaci' WHERE care_type = 'medication';
            UPDATE pet_care_schedules SET care_type = 'Antiparassitari' WHERE care_type = 'antiparasitic';
            UPDATE pet_care_schedules SET care_type = 'Scorte dedicate' WHERE care_type = 'supply';
            UPDATE pet_care_schedules SET care_type = 'Altro' WHERE care_type = 'other';
        ");

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[Domo SQLite Migration] ' . $e->getMessage());
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON;');
    }
}

/**
 * Restituisce il percorso base configurato (senza slash finale, es. '/domo' oppure '').
 */
function domo_base_path(): string
{
    $basePath = trim((string) domo_config('app.base_path', ''));
    if ($basePath === '' || $basePath === '/') {
        return '';
    }
    return '/' . trim($basePath, '/');
}

/**
 * Compone un percorso relativo all'applicazione (es. domo_url('login.php')).
 */
function domo_url(string $path = ''): string
{
    $base = domo_base_path();
    $clean = ltrim($path, '/');
    return $clean === '' ? ($base === '' ? '/' : $base . '/') : $base . '/' . $clean;
}

/**
 * Gestione sicura degli errori fatali di bootstrap (CLI, API JSON o HTML).
 */
function domo_fatal_bootstrap_error(string $message): never
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "[Domo Error] {$message}\n");
        exit(1);
    }

    if (!headers_sent()) {
        http_response_code(503);
    }

    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $isApi = str_contains($accept, 'application/json') || str_contains($requestUri, '/api/');

    if ($isApi) {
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
    echo "<!doctype html><html lang=\"it\"><head><meta charset=\"utf-8\"><title>Domo - Configurazione</title>";
    echo "<style>body{font-family:system-ui,sans-serif;background:#f8fafc;color:#0f172a;padding:2rem;}";
    echo ".box{max-width:600px;margin:3rem auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:1.5rem;}</style>";
    echo "</head><body><div class=\"box\"><h1>Domo</h1><p>{$safe}</p></div></body></html>";
    exit;
}

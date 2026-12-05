<?php
declare(strict_types=1);

/**
 * Domo - File di configurazione di esempio.
 *
 * ISTRUZIONI:
 * 1. Copia questo file in config/config.php
 * 2. Compila le credenziali MySQL di Aruba e le chiavi segrete
 * 3. Verifica che .htaccess blocchi l'accesso diretto a config/config.php
 *    (non committare MAI config/config.php su Git).
 */

return [
    'app' => [
        'name' => 'Domo',
        // URL base senza slash finale (es. 'https://tuodominio.it/domo' oppure '' se in root)
        'base_url' => '',
        // Percorso relativo della directory applicativa per cookie/PWA (es. '/domo' oppure '')
        'base_path' => '',
        'timezone' => 'Europe/Rome',
        // Imposta SEMPRE false in produzione su Aruba
        'debug' => false,
        // Consente di impostare da login.php la prima password dell'utente 'admin'
        // quando password_hash === '__FIRST_SETUP__'. Disattivabile dopo il primo accesso.
        'allow_first_run_setup' => true,
        // Modalita Demo Pubblica (false di default). Se true attiva login rapido 1-clic,
        // banner informativo in alto, blocchi di sicurezza e supporto a cron/demo_reset.php
        'demo_mode' => false,
        // Ogni quante ore il Cron Job ripristina l'istanza demo (mostrato nel banner)
        'demo_reset_hours' => 6,
        // Link opzionale per donazioni/supporto al progetto (es. https://ko-fi.com/..., https://paypal.me/...)
        // Se vuoto (''), il pulsante "Supporta Domo / Dona ora" resta nascosto ovunque.
        'donation_url' => '',
    ],

    'db' => [
        // 'mysql' per Aruba / produzione | 'sqlite' per test rapido in locale sul PC
        'driver' => 'mysql',
        // Usato solo se driver === 'sqlite' (creato e inizializzato automaticamente al primo avvio)
        'sqlite_path' => dirname(__DIR__) . '/data/domo.sqlite',
        // Su Aruba l'host MySQL ha solitamente forma 31.11.39.xxx (fornito via email/pannello)
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'Sql123456_1',
        'user' => 'Sql123456',
        'pass' => 'CAMBIA_CON_PASSWORD_MYSQL',
        'charset' => 'utf8mb4',
    ],

    'security' => [
        'session_name' => 'DOMO_SESSID',
        // Durata cookie sessione in secondi (es. 604800 = 7 giorni, comodo su PWA mobile)
        'session_lifetime' => 604800,
        // Intervallo in secondi per la rotazione automatica dell'ID di sessione
        'session_regenerate_interval' => 1800,
        // 'auto' imposta Secure=true automaticamente quando HTTPS e attivo
        'cookie_secure' => 'auto',
        'cookie_samesite' => 'Lax',
        // Chiave segreta per proteggere il cron via HTTP (es. cron/notify_runner.php?key=...)
        // Genera almeno 48-64 caratteri casuali prima di andare in produzione
        'cron_secret' => 'SOSTITUISCI_CON_CHIAVE_SEGRETA_CASUALE_LUNGA',
        'allow_http_cron' => true,
        // Chiave dedicata (almeno 32 caratteri casuali) per cifrare AES-256-CBC le API key AI BYOK nel database
        'ai_encryption_key' => 'SOSTITUISCI_CON_CHIAVE_CIFRATURA_AI_CASUALE_64_CHAR',
    ],

    'notifications' => [
        'mail' => [
            // 'mail' usa la funzione PHP mail() di Aruba; 'smtp' abilita invio SMTP autenticato
            'transport' => 'mail',
            'from_email' => 'noreply@tuodominio.it',
            'from_name' => 'Domo',
            'smtp_host' => 'smtps.aruba.it',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl', // 'ssl' | 'tls' | 'none'
            'smtp_user' => '',
            'smtp_pass' => '',
        ],
        'webpush' => [
            'vapid_subject' => 'mailto:admin@tuodominio.it',
            'vapid_public_key' => '',
            'vapid_private_key' => '',
        ],
        'telegram' => [
            // Bot Token globale opzionale: se impostato, gli utenti possono inserire solo il proprio Chat ID
            'default_bot_token' => '',
        ],
        'whatsapp' => [
            'default_provider' => 'none', // 'none' | 'callmebot' | 'cloud_api' | 'webhook'
            'default_webhook_url' => '',
            'cloud_api_token' => '',
            'cloud_api_phone_number_id' => '',
        ],
    ],

    'external_apis' => [
        // User-Agent descrittivo richiesto da Open Food Facts / Open Products Facts
        'user_agent' => 'DomoHomeApp/1.0 (+https://tuodominio.it)',
        'timeout_seconds' => 6,
        // Opzionale: UPCitemdb ha anche endpoint trial gratuito senza chiave
        'upcitemdb_api_key' => '',
    ],

    'backup' => [
        // Directory opzionale per backup temporanei lato server (protetta da .htaccess)
        'local_dir' => dirname(__DIR__) . '/backups',
    ],
];

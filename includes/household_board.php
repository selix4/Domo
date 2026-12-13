<?php
declare(strict_types=1);

/**
 * Domo - Modulo Bacheca & Rubrica Casa (household_board):
 * - Auto-migrazione idempotente (MySQL 8 + SQLite 3) per:
 *     * household_notes (post-it condivisi fissabili in Dashboard)
 *     * reusable_checklists + reusable_checklist_items (liste riutilizzabili con reset spunte)
 *     * household_contacts (rubrica contatti utili e di emergenza con link tel: e allegati protetti)
 */

function domo_ensure_household_board_schema(?PDO $pdo = null): bool
{
    static $checked = false;
    static $ready = false;

    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $pdo ??= domo_db();
        $driver = domo_db_driver();

        if ($driver === 'sqlite') {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS household_notes (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    title TEXT NOT NULL,
                    content TEXT NULL DEFAULT NULL,
                    tag TEXT NULL DEFAULT NULL,
                    color TEXT NOT NULL DEFAULT '#f59e0b',
                    expires_at TEXT NULL DEFAULT NULL,
                    is_pinned INTEGER NOT NULL DEFAULT 0,
                    is_archived INTEGER NOT NULL DEFAULT 0,
                    created_by INTEGER NULL DEFAULT NULL,
                    updated_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hnotes_pin_arch ON household_notes (is_archived, is_pinned, expires_at)');

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS reusable_checklists (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    title TEXT NOT NULL,
                    category TEXT NOT NULL DEFAULT 'Viaggio & Casa',
                    icon TEXT NOT NULL DEFAULT '📋',
                    description TEXT NULL DEFAULT NULL,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS reusable_checklist_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    checklist_id INTEGER NOT NULL,
                    label TEXT NOT NULL,
                    is_checked INTEGER NOT NULL DEFAULT 0,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    checked_at TEXT NULL DEFAULT NULL,
                    checked_by INTEGER NULL DEFAULT NULL,
                    FOREIGN KEY (checklist_id) REFERENCES reusable_checklists(id) ON DELETE CASCADE
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rchk_items_list ON reusable_checklist_items (checklist_id, sort_order)');

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS household_contacts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    role_category TEXT NOT NULL DEFAULT 'Tecnico / Casa',
                    phone TEXT NULL DEFAULT NULL,
                    phone_alt TEXT NULL DEFAULT NULL,
                    email TEXT NULL DEFAULT NULL,
                    address TEXT NULL DEFAULT NULL,
                    hours_or_notes TEXT NULL DEFAULT NULL,
                    is_emergency INTEGER NOT NULL DEFAULT 0,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_hcontacts_emerg_cat ON household_contacts (is_active, is_emergency, role_category)');
        } else {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `household_notes` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `title` VARCHAR(191) NOT NULL,
                    `content` TEXT NULL DEFAULT NULL,
                    `tag` VARCHAR(60) NULL DEFAULT NULL,
                    `color` VARCHAR(20) NOT NULL DEFAULT '#f59e0b',
                    `expires_at` DATE NULL DEFAULT NULL,
                    `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
                    `is_archived` TINYINT(1) NOT NULL DEFAULT 0,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `updated_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_hnotes_pin_arch` (`is_archived`, `is_pinned`, `expires_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `reusable_checklists` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `title` VARCHAR(191) NOT NULL,
                    `category` VARCHAR(60) NOT NULL DEFAULT 'Viaggio & Casa',
                    `icon` VARCHAR(16) NOT NULL DEFAULT '📋',
                    `description` TEXT NULL DEFAULT NULL,
                    `sort_order` INT NOT NULL DEFAULT 0,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `reusable_checklist_items` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `checklist_id` INT UNSIGNED NOT NULL,
                    `label` VARCHAR(191) NOT NULL,
                    `is_checked` TINYINT(1) NOT NULL DEFAULT 0,
                    `sort_order` INT NOT NULL DEFAULT 0,
                    `checked_at` DATETIME NULL DEFAULT NULL,
                    `checked_by` INT UNSIGNED NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_rchk_items_list` (`checklist_id`, `sort_order`),
                    CONSTRAINT `fk_rchk_items_list` FOREIGN KEY (`checklist_id`) REFERENCES `reusable_checklists` (`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `household_contacts` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `name` VARCHAR(191) NOT NULL,
                    `role_category` VARCHAR(80) NOT NULL DEFAULT 'Tecnico / Casa',
                    `phone` VARCHAR(60) NULL DEFAULT NULL,
                    `phone_alt` VARCHAR(60) NULL DEFAULT NULL,
                    `email` VARCHAR(191) NULL DEFAULT NULL,
                    `address` VARCHAR(255) NULL DEFAULT NULL,
                    `hours_or_notes` TEXT NULL DEFAULT NULL,
                    `is_emergency` TINYINT(1) NOT NULL DEFAULT 0,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_hcontacts_emerg_cat` (`is_active`, `is_emergency`, `role_category`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        // Assicura che attachments accetti entity_type = 'household_contact' (senza CHECK/ENUM restrittivo)
        if (function_exists('domo_ensure_personal_care_schema')) {
            domo_ensure_personal_care_schema($pdo);
        }

        $ready = true;
    } catch (Throwable $e) {
        error_log('[Domo HouseholdBoard Schema] ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Palette colori post-it per le note della bacheca famiglia.
 *
 * @return array<string, string>
 */
function domo_household_note_colors(): array
{
    return [
        '#f59e0b' => 'Ambra / Post-it',
        '#0284c7' => 'Blu cielo / Info',
        '#15803d' => 'Verde / Casa',
        '#e11d48' => 'Corallo / Urgente',
        '#7c3aed' => 'Viola / Famiglia',
        '#475569' => 'Ardesia / Neutro',
    ];
}

/**
 * Categorie predefinite per la Rubrica Contatti Casa.
 *
 * @return list<string>
 */
function domo_household_contact_categories(): array
{
    return [
        'Emergenze',
        'Medico / Guardia medica',
        'Veterinario',
        'Clinica veterinaria H24',
        'Idraulico',
        'Elettricista',
        'Caldaista / Clima',
        'Amministratore condominio',
        'Scuola / Famiglia',
        'Fornitori & Utenze',
        'Altro',
    ];
}

/**
 * Modelli rapidi pronti per creare checklist riutilizzabili con 1 clic.
 *
 * @return array<string, array{title: string, category: string, icon: string, description: string, items: list<string>}>
 */
function domo_household_checklist_templates(): array
{
    return [
        'weekend' => [
            'title' => 'Partenza weekend / Valigia',
            'category' => 'Viaggio',
            'icon' => '🧳',
            'description' => 'Controllo rapido prima di partire per il fine settimana.',
            'items' => [
                'Documenti, patente e tessera sanitaria',
                'Caricabatterie smartphone e powerbank',
                'Farmaci personali e cerotti',
                'Beauty case (spazzolino, dentifricio, spazzola)',
                'Cambi biancheria e pigiama',
                'Chiavi di casa e biglietti/prenotazioni',
            ],
        ],
        'vacation_close' => [
            'title' => 'Chiusura casa per vacanza',
            'category' => 'Casa',
            'icon' => '🏠',
            'description' => 'Sicurezza e verifiche prima di lasciare casa per piu giorni.',
            'items' => [
                'Chiudere rubinetto generale acqua / gas',
                'Svuotare frigorifero da cibi deperibili',
                'Buttare tutta la spazzatura / umido',
                'Abbassare tapparelle e chiudere finestre',
                'Scollegare piccoli elettrodomestici e ciabatte',
                'Impostare termostato / caldaia in modalita vacanza',
                'Avvisare vicino o parente di fiducia',
            ],
        ],
        'guests' => [
            'title' => 'Preparazione ospiti',
            'category' => 'Ospitalita',
            'icon' => '🛋️',
            'description' => 'Tutto pronto per accogliere amici o parenti.',
            'items' => [
                'Cambiare lenzuola e federe camera ospiti',
                'Preparare set asciugamani puliti',
                'Controllare carta igienica e sapone in bagno',
                'Scrivere / condividere password Wi-Fi ospiti',
                'Fare spesa per colazione e pasti insieme',
            ],
        ],
        'first_aid' => [
            'title' => 'Cassetta pronto soccorso',
            'category' => 'Sicurezza',
            'icon' => '🩹',
            'description' => 'Verifica periodica scadenze e dotazione di casa.',
            'items' => [
                'Disinfettante cutaneo e acqua ossigenata',
                'Cerotti assortiti, garze sterili e benda elastica',
                'Termometro funzionante',
                'Antipiretico / analgesico (verificare scadenza)',
                'Antistaminico / pomata punture e scottature',
                'Forbicine, pinzette e ghiaccio istantaneo',
            ],
        ],
    ];
}

-- ============================================================================
-- Domo - Schema Database MySQL (utf8mb4)
-- Compatibile con Aruba Shared Hosting (MySQL 5.7+ / 8.0+ / MariaDB 10.3+)
-- ============================================================================
-- ISTRUZIONI IMPORTAZIONE SU ARUBA:
-- 1. Apri phpMyAdmin dal pannello Aruba e seleziona il database gia creato
--    (es. Sql123456_1). NON creare un nuovo DB da questo script.
-- 2. Importa questo file (sql/schema.sql).
--
-- PRIMA PASSWORD UTENTE ADMIN INIZIALE:
-- L'utente iniziale 'admin' viene creato con stato '__FIRST_SETUP__' e
-- must_change_password = 1. Per sicurezza non e presente alcuna password
-- predefinita in chiaro nel repository.
-- Hai due opzioni per impostare la prima password:
--   OPZIONE A (consigliata su shared hosting senza SSH):
--     Mantieni 'allow_first_run_setup' => true in config/config.php, apri
--     login.php dal browser e imposta subito la password iniziale di 'admin'.
--     Dopo il primo accesso potrai impostare 'allow_first_run_setup' => false.
--   OPZIONE B (manuale via PHP CLI / SQL):
--     Genera un hash sicuro con:
--       php -r "echo password_hash('LaTuaPasswordSicura!', PASSWORD_DEFAULT) . PHP_EOL;"
--     e aggiorna la riga in SQL:
--       UPDATE users SET password_hash = '<HASH_GENERATO>', must_change_password = 0
--       WHERE username = 'admin';
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. UTENTI
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(64) NOT NULL,
    `display_name` VARCHAR(100) NOT NULL,
    `email` VARCHAR(191) NULL DEFAULT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('admin', 'standard', 'limited') NOT NULL DEFAULT 'limited',
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
    `theme_preference` ENUM('system', 'light', 'dark') NOT NULL DEFAULT 'system',
    `avatar_type` VARCHAR(16) NOT NULL DEFAULT 'initials',
    `avatar_value` VARCHAR(255) NULL DEFAULT NULL,
    `avatar_color` VARCHAR(16) NULL DEFAULT NULL,
    `calendar_token` VARCHAR(64) NULL DEFAULT NULL,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `last_login_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`),
    UNIQUE KEY `uq_users_calendar_token` (`calendar_token`),
    KEY `idx_users_role_active` (`role`, `is_active`),
    CONSTRAINT `fk_users_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. PERMESSI GRANULARI PER MODULO (usati principalmente per utenti 'limited')
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_permissions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `module_key` VARCHAR(40) NOT NULL,
    `permission_level` ENUM('none', 'view', 'operate') NOT NULL DEFAULT 'none',
    `updated_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_permissions_user_module` (`user_id`, `module_key`),
    KEY `idx_user_permissions_module` (`module_key`),
    CONSTRAINT `fk_user_permissions_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_user_permissions_updated_by`
        FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. IMPOSTAZIONI NOTIFICHE MULTI-CANALE PER UTENTE
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notification_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `notify_pantry_expiry` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_pantry_low_stock` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_cleaning` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_maintenance` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_pets` TINYINT(1) NOT NULL DEFAULT 1,
    `notify_garden` TINYINT(1) NOT NULL DEFAULT 1,
    `pantry_expiry_days_before` SMALLINT UNSIGNED NOT NULL DEFAULT 3,
    `quiet_hours_start` TIME NULL DEFAULT NULL,
    `quiet_hours_end` TIME NULL DEFAULT NULL,
    `webpush_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `webpush_subscription` TEXT NULL DEFAULT NULL COMMENT 'JSON subscription object o array di dispositivi Web Push',
    `email_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `email_address` VARCHAR(191) NULL DEFAULT NULL COMMENT 'Override opzionale rispetto a users.email',
    `telegram_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `telegram_bot_token` VARCHAR(120) NULL DEFAULT NULL COMMENT 'Opzionale: se vuoto usa il bot globale in config.php',
    `telegram_chat_id` VARCHAR(64) NULL DEFAULT NULL,
    `whatsapp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `whatsapp_provider` ENUM('none', 'callmebot', 'cloud_api', 'webhook') NOT NULL DEFAULT 'none',
    `whatsapp_recipient` VARCHAR(64) NULL DEFAULT NULL,
    `whatsapp_api_key` VARCHAR(255) NULL DEFAULT NULL,
    `whatsapp_webhook_url` VARCHAR(500) NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_notification_settings_user` (`user_id`),
    CONSTRAINT `fk_notification_settings_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. LOG INVIO NOTIFICHE E DEDUPLICAZIONE GIORNALIERA (cron/notify_runner.php)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notification_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `channel` ENUM('webpush', 'email', 'telegram', 'whatsapp') NOT NULL,
    `event_domain` ENUM('pantry', 'cleaning', 'maintenance', 'pets', 'garden', 'system') NOT NULL,
    `event_ref_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `event_key` VARCHAR(120) NOT NULL COMMENT 'Chiave univoca logica evento (es. cleaning:12:due)',
    `sent_date` DATE NOT NULL,
    `status` ENUM('sent', 'failed', 'skipped') NOT NULL DEFAULT 'sent',
    `title` VARCHAR(191) NOT NULL,
    `message` TEXT NULL DEFAULT NULL,
    `error_message` TEXT NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_notification_logs_dedup` (`user_id`, `channel`, `event_key`, `sent_date`),
    KEY `idx_notification_logs_date_status` (`sent_date`, `status`),
    KEY `idx_notification_logs_domain_ref` (`event_domain`, `event_ref_id`),
    CONSTRAINT `fk_notification_logs_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. CATALOGO PRODOTTI PRIVATO (Modulo A + Barcode EAN)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ean` VARCHAR(32) NULL DEFAULT NULL,
    `name` VARCHAR(191) NOT NULL,
    `brand` VARCHAR(120) NULL DEFAULT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'Altro',
    `is_food` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = alimentare, 0 = casa/non alimentare/animali',
    `default_unit` VARCHAR(30) NOT NULL DEFAULT 'pz',
    `default_min_threshold` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `default_location` VARCHAR(80) NOT NULL DEFAULT 'Dispensa cucina',
    `image_url` VARCHAR(500) NULL DEFAULT NULL,
    `lookup_source` ENUM('local', 'openfoodfacts', 'openproductsfacts', 'upcitemdb', 'manual') NOT NULL DEFAULT 'manual',
    `notes` TEXT NULL DEFAULT NULL,
    `is_archived` TINYINT(1) NOT NULL DEFAULT 0,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_products_ean` (`ean`),
    KEY `idx_products_name` (`name`),
    KEY `idx_products_category` (`category`),
    KEY `idx_products_is_food` (`is_food`),
    KEY `idx_products_archived` (`is_archived`),
    CONSTRAINT `fk_products_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. DISPENSA, GIACENZE, SOGLIE E SCADENZE (Modulo B)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pantry_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id` INT UNSIGNED NULL DEFAULT NULL,
    `custom_name` VARCHAR(191) NOT NULL,
    `location` VARCHAR(80) NOT NULL DEFAULT 'Dispensa cucina',
    `quantity` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `unit` VARCHAR(30) NOT NULL DEFAULT 'pz',
    `min_threshold` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `auto_reorder` TINYINT(1) NOT NULL DEFAULT 1,
    `expiry_date` DATE NULL DEFAULT NULL,
    `opened_at` DATE NULL DEFAULT NULL,
    `lot_code` VARCHAR(64) NULL DEFAULT NULL,
    `notes` TEXT NULL DEFAULT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pantry_product` (`product_id`),
    KEY `idx_pantry_location` (`location`),
    KEY `idx_pantry_expiry` (`expiry_date`),
    KEY `idx_pantry_stock` (`quantity`, `min_threshold`),
    CONSTRAINT `fk_pantry_product`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_pantry_updated_by`
        FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. LISTA DELLA SPESA CONDIVISA (Modulo B)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shopping_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `product_id` INT UNSIGNED NULL DEFAULT NULL,
    `pantry_item_id` INT UNSIGNED NULL DEFAULT NULL,
    `item_name` VARCHAR(191) NOT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'Altro',
    `quantity` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    `unit` VARCHAR(30) NOT NULL DEFAULT 'pz',
    `priority` ENUM('low', 'normal', 'high') NOT NULL DEFAULT 'normal',
    `status` ENUM('pending', 'purchased', 'moved_to_pantry') NOT NULL DEFAULT 'pending',
    `source_type` ENUM('manual', 'auto_threshold', 'pet_supply', 'barcode') NOT NULL DEFAULT 'manual',
    `notes` VARCHAR(255) NULL DEFAULT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `added_by` INT UNSIGNED NULL DEFAULT NULL,
    `purchased_by` INT UNSIGNED NULL DEFAULT NULL,
    `purchased_at` DATETIME NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_shopping_status_category` (`status`, `category`),
    KEY `idx_shopping_product` (`product_id`),
    KEY `idx_shopping_pantry` (`pantry_item_id`),
    CONSTRAINT `fk_shopping_product`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_shopping_pantry`
        FOREIGN KEY (`pantry_item_id`) REFERENCES `pantry_items` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_shopping_added_by`
        FOREIGN KEY (`added_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_shopping_purchased_by`
        FOREIGN KEY (`purchased_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. PULIZIE E TURNI RICORRENTI (Modulo C)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `cleaning_tasks` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(191) NOT NULL,
    `task_type` VARCHAR(80) NOT NULL DEFAULT 'Pulizia stanza',
    `room` VARCHAR(80) NULL DEFAULT '',
    `description` TEXT NULL DEFAULT NULL,
    `frequency_type` ENUM('daily', 'weekly', 'monthly', 'seasonal', 'custom_days') NOT NULL DEFAULT 'weekly',
    `interval_days` SMALLINT UNSIGNED NOT NULL DEFAULT 7,
    `assigned_user_id` INT UNSIGNED NULL DEFAULT NULL,
    `last_completed_at` DATETIME NULL DEFAULT NULL,
    `last_completed_by` INT UNSIGNED NULL DEFAULT NULL,
    `next_due_at` DATE NOT NULL,
    `due_time` TIME NULL DEFAULT NULL,
    `remind_days_before` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cleaning_active_due` (`is_active`, `next_due_at`),
    KEY `idx_cleaning_room` (`room`),
    KEY `idx_cleaning_assigned` (`assigned_user_id`),
    CONSTRAINT `fk_cleaning_assigned`
        FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_cleaning_completed_by`
        FOREIGN KEY (`last_completed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_cleaning_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. MANUTENZIONI E SCADENZE CASA (Modulo D)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `maintenance_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(191) NOT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'Impianti',
    `room` VARCHAR(80) NULL DEFAULT NULL,
    `description` TEXT NULL DEFAULT NULL,
    `due_date` DATE NOT NULL,
    `due_time` TIME NULL DEFAULT NULL,
    `remind_days_before` SMALLINT UNSIGNED NOT NULL DEFAULT 14,
    `is_recurring` TINYINT(1) NOT NULL DEFAULT 0,
    `recurrence_unit` ENUM('none', 'days', 'months', 'years') NOT NULL DEFAULT 'none',
    `recurrence_value` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `status` ENUM('pending', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
    `assigned_user_id` INT UNSIGNED NULL DEFAULT NULL,
    `vendor_contact` VARCHAR(191) NULL DEFAULT NULL,
    `estimated_cost` DECIMAL(10,2) NULL DEFAULT NULL,
    `last_completed_at` DATETIME NULL DEFAULT NULL,
    `last_completed_by` INT UNSIGNED NULL DEFAULT NULL,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_maintenance_status_due` (`status`, `due_date`),
    KEY `idx_maintenance_category` (`category`),
    KEY `idx_maintenance_assigned` (`assigned_user_id`),
    CONSTRAINT `fk_maintenance_assigned`
        FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_maintenance_completed_by`
        FOREIGN KEY (`last_completed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_maintenance_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. ANIMALI DOMESTICI - ANAGRAFICA (Modulo E)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pets` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(100) NOT NULL,
    `species` VARCHAR(60) NOT NULL,
    `breed` VARCHAR(100) NULL DEFAULT NULL,
    `birth_date` DATE NULL DEFAULT NULL,
    `weight_kg` DECIMAL(5,2) NULL DEFAULT NULL,
    `microchip` VARCHAR(64) NULL DEFAULT NULL,
    `vet_info` VARCHAR(255) NULL DEFAULT NULL,
    `notes` TEXT NULL DEFAULT NULL,
    `avatar_type` VARCHAR(16) NOT NULL DEFAULT 'preset',
    `avatar_value` VARCHAR(255) NULL DEFAULT NULL,
    `avatar_color` VARCHAR(16) NULL DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pets_active` (`is_active`),
    CONSTRAINT `fk_pets_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. ANIMALI DOMESTICI - VACCINI, VISITE, TERAPIE, SCORTE (Modulo E)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pet_care_schedules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `pet_id` INT UNSIGNED NOT NULL,
    `care_type` VARCHAR(80) NOT NULL DEFAULT 'Farmaci',
    `title` VARCHAR(191) NOT NULL,
    `dosage_or_notes` TEXT NULL DEFAULT NULL,
    `product_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'Collegamento opzionale al catalogo prodotti / lista spesa',
    `is_recurring` TINYINT(1) NOT NULL DEFAULT 1,
    `recurrence_unit` ENUM('none', 'hours', 'days', 'weeks', 'months', 'years') NOT NULL DEFAULT 'days',
    `recurrence_value` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `next_due_at` DATETIME NOT NULL,
    `remind_days_before` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `last_done_at` DATETIME NULL DEFAULT NULL,
    `last_done_by` INT UNSIGNED NULL DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pet_care_pet` (`pet_id`),
    KEY `idx_pet_care_active_due` (`is_active`, `next_due_at`),
    KEY `idx_pet_care_type` (`care_type`),
    KEY `idx_pet_care_product` (`product_id`),
    CONSTRAINT `fk_pet_care_pet`
        FOREIGN KEY (`pet_id`) REFERENCES `pets` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk_pet_care_product`
        FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_pet_care_done_by`
        FOREIGN KEY (`last_done_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_pet_care_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. GIARDINO E PIANTE (Modulo F)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `garden_tasks` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(191) NOT NULL,
    `zone_or_plant` VARCHAR(120) NOT NULL DEFAULT 'Giardino',
    `activity_type` ENUM('watering', 'pruning', 'fertilizing', 'treatment', 'seeding', 'general') NOT NULL DEFAULT 'watering',
    `description` TEXT NULL DEFAULT NULL,
    `schedule_mode` ENUM('interval_days', 'seasonal') NOT NULL DEFAULT 'interval_days',
    `interval_days` SMALLINT UNSIGNED NOT NULL DEFAULT 7,
    `active_seasons` VARCHAR(60) NULL DEFAULT NULL COMMENT 'CSV stagioni: spring,summer,autumn,winter',
    `active_months` VARCHAR(40) NULL DEFAULT NULL COMMENT 'CSV mesi opzionali: es. 3,4,5,9,10',
    `assigned_user_id` INT UNSIGNED NULL DEFAULT NULL,
    `last_completed_at` DATETIME NULL DEFAULT NULL,
    `last_completed_by` INT UNSIGNED NULL DEFAULT NULL,
    `next_due_at` DATE NOT NULL,
    `due_time` TIME NULL DEFAULT NULL,
    `remind_days_before` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_garden_active_due` (`is_active`, `next_due_at`),
    KEY `idx_garden_zone` (`zone_or_plant`),
    KEY `idx_garden_assigned` (`assigned_user_id`),
    CONSTRAINT `fk_garden_assigned`
        FOREIGN KEY (`assigned_user_id`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_garden_completed_by`
        FOREIGN KEY (`last_completed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_garden_created_by`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. STORICO OPERATIVO (Modulo G - Solo event log pratico)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `operational_history` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `domain` ENUM('shopping', 'pantry', 'cleaning', 'maintenance', 'pets', 'garden') NOT NULL,
    `action_type` VARCHAR(50) NOT NULL DEFAULT 'completed',
    `entity_id` INT UNSIGNED NULL DEFAULT NULL,
    `title` VARCHAR(191) NOT NULL,
    `details` TEXT NULL DEFAULT NULL,
    `duration_seconds` INT UNSIGNED NULL DEFAULT NULL,
    `duration_minutes` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `room_or_zone` VARCHAR(120) NULL DEFAULT NULL,
    `performed_by` INT UNSIGNED NULL DEFAULT NULL,
    `performed_by_name` VARCHAR(100) NULL DEFAULT NULL,
    `performed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_demo` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_history_domain_date` (`domain`, `performed_at`),
    KEY `idx_history_domain_entity` (`domain`, `entity_id`, `performed_at`),
    KEY `idx_history_user_date` (`performed_by`, `performed_at`),
    KEY `idx_history_performed_at` (`performed_at`),
    CONSTRAINT `fk_history_performed_by`
        FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. ANAGRAFICHE DINAMICHE ("La Mia Casa" e Categorie configurabili)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lookup_options` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `domain` VARCHAR(40) NOT NULL,
    `label` VARCHAR(100) NOT NULL,
    `icon_or_color` VARCHAR(40) NULL DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_lookup_domain_label` (`domain`, `label`),
    KEY `idx_lookup_domain_active_sort` (`domain`, `is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 15. ASSISTENTE AI OPZIONALE BYOK (ai_settings)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `ai_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `provider` ENUM('none', 'gemini', 'openai', 'anthropic', 'openai_compatible') NOT NULL DEFAULT 'none',
    `api_key_encrypted` TEXT NULL DEFAULT NULL,
    `api_key_hint` VARCHAR(20) NULL DEFAULT NULL,
    `model_name` VARCHAR(120) NULL DEFAULT NULL,
    `custom_endpoint` VARCHAR(500) NULL DEFAULT NULL,
    `is_shared_with_family` TINYINT(1) NOT NULL DEFAULT 0,
    `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ai_settings_user` (`user_id`),
    KEY `idx_ai_settings_shared` (`is_enabled`, `is_shared_with_family`),
    CONSTRAINT `fk_ai_settings_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16. ALLEGATI PROTETTI (Manutenzioni Casa e Animali Domestici)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `attachments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entity_type` ENUM('maintenance', 'pet', 'pet_care') NOT NULL,
    `entity_id` INT UNSIGNED NOT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `stored_name` VARCHAR(120) NOT NULL,
    `mime_type` VARCHAR(80) NOT NULL,
    `file_size` INT UNSIGNED NOT NULL DEFAULT 0,
    `notes` VARCHAR(255) NULL DEFAULT NULL,
    `uploaded_by` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_attachments_stored_name` (`stored_name`),
    KEY `idx_attachments_entity` (`entity_type`, `entity_id`),
    CONSTRAINT `fk_attachments_uploaded_by`
        FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 17. PROTEZIONE ANTI-BRUTE-FORCE LOGIN (login_attempts)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ip_address` VARCHAR(45) NOT NULL,
    `username_attempted` VARCHAR(191) NOT NULL,
    `attempted_at` DATETIME NOT NULL,
    `is_success` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_login_attempts_ip_time` (`ip_address`, `attempted_at`),
    KEY `idx_login_attempts_user_time` (`username_attempted`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 18. VERSIONAMENTO E MIGRAZIONI SCHEMA (schema_migrations)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(80) NOT NULL,
    `description` VARCHAR(255) NOT NULL,
    `applied_at` DATETIME NOT NULL,
    PRIMARY KEY (`version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 19. SISTEMA TEMI MODULARI E PERSONALIZZAZIONI UTENTE (app_settings + user_theme_settings)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `app_settings` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_theme_settings` (
    `user_id` INT UNSIGNED NOT NULL,
    `active_theme_slug` VARCHAR(64) NOT NULL DEFAULT 'nordic-light',
    `theme_overrides_json` TEXT NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`),
    CONSTRAINT `fk_user_theme_settings_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('default_theme_slug', 'nordic-light');

SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- SEED INIZIALE: CLASSIFICAZIONI PREDEFINITE (MODIFICABILI DA IMPOSTAZIONI)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `lookup_options` (`domain`, `label`, `icon_or_color`, `sort_order`, `is_active`) VALUES
('shopping_category', 'Ortofrutta', '#16a34a', 10, 1),
('shopping_category', 'Latticini e Uova', '#0ea5e9', 20, 1),
('shopping_category', 'Carne', '#dc2626', 30, 1),
('shopping_category', 'Pesce', '#0284c7', 40, 1),
('shopping_category', 'Pane e Forno', '#d97706', 50, 1),
('shopping_category', 'Dispensa e Pasta', '#ca8a04', 60, 1),
('shopping_category', 'Surgelati', '#2563eb', 70, 1),
('shopping_category', 'Bevande', '#0891b2', 80, 1),
('shopping_category', 'Colazione e Snack', '#ea580c', 90, 1),
('shopping_category', 'Detersivi e Pulizia', '#7c3aed', 100, 1),
('shopping_category', 'Igiene Persona', '#db2777', 110, 1),
('shopping_category', 'Animali', '#0f766e', 120, 1),
('shopping_category', 'Giardino', '#15803d', 130, 1),
('shopping_category', 'Farmacia', '#e11d48', 140, 1),
('shopping_category', 'Altro', '#64748b', 150, 1),

('pantry_location', 'Frigorifero', '#0284c7', 10, 1),
('pantry_location', 'Freezer', '#2563eb', 20, 1),
('pantry_location', 'Dispensa cucina', '#0f766e', 30, 1),
('pantry_location', 'Ripostiglio', '#7c3aed', 40, 1),
('pantry_location', 'Lavanderia', '#0891b2', 50, 1),
('pantry_location', 'Cantina', '#92400e', 60, 1),
('pantry_location', 'Garage', '#475569', 70, 1),
('pantry_location', 'Altro', '#64748b', 80, 1),

('house_room', 'Cucina', '#ea580c', 10, 1),
('house_room', 'Soggiorno', '#0f766e', 20, 1),
('house_room', 'Camera matrimoniale', '#4f46e5', 30, 1),
('house_room', 'Camera 2', '#6366f1', 40, 1),
('house_room', 'Bagno principale', '#0284c7', 50, 1),
('house_room', 'Bagno servizio', '#0891b2', 60, 1),
('house_room', 'Ingresso / Corridoio', '#64748b', 70, 1),
('house_room', 'Lavanderia / Ripostiglio', '#7c3aed', 80, 1),
('house_room', 'Balcone / Terrazzo', '#16a34a', 90, 1),
('house_room', 'Giardino / Esterno', '#15803d', 100, 1),
('house_room', 'Generale', '#475569', 110, 1),

('pet_care_type', 'Vaccini', '#0f766e', 10, 1),
('pet_care_type', 'Visite veterinarie', '#0284c7', 20, 1),
('pet_care_type', 'Farmaci', '#dc2626', 30, 1),
('pet_care_type', 'Terapie cicliche', '#e11d48', 40, 1),
('pet_care_type', 'Antiparassitari', '#d97706', 50, 1),
('pet_care_type', 'Toelettatura', '#9333ea', 60, 1),
('pet_care_type', 'Pesatura', '#0891b2', 70, 1),
('pet_care_type', 'Scorte dedicate', '#15803d', 80, 1),
('pet_care_type', 'Altro', '#64748b', 90, 1),

('household_task_type', 'Pulizia stanza', '#d97706', 10, 1),
('household_task_type', 'Bucato & Lavatrice', '#0284c7', 20, 1),
('household_task_type', 'Stendere / Asciugatrice', '#0891b2', 30, 1),
('household_task_type', 'Stiratura', '#7c3aed', 40, 1),
('household_task_type', 'Raccolta differenziata / Rifiuti', '#15803d', 50, 1),
('household_task_type', 'Gestione casa generica', '#475569', 60, 1);

-- ----------------------------------------------------------------------------
-- 16. TIMER ATTIVI ESECUZIONE ATTIVITA (Pulizie, Manutenzioni, Giardino)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `active_timers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `domain` VARCHAR(20) NOT NULL,
    `task_id` INT UNSIGNED NOT NULL,
    `task_title` VARCHAR(191) NOT NULL,
    `room_or_zone` VARCHAR(120) NULL DEFAULT NULL,
    `started_at` DATETIME NOT NULL,
    `paused_at` DATETIME NULL DEFAULT NULL,
    `elapsed_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `paused_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
    `status` VARCHAR(16) NOT NULL DEFAULT 'running',
    `updated_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_active_timers_user` (`user_id`),
    KEY `idx_active_timers_domain_task` (`domain`, `task_id`),
    CONSTRAINT `fk_active_timers_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SEED INIZIALE: UTENTE ADMIN + IMPOSTAZIONI NOTIFICHE DI DEFAULT
-- ----------------------------------------------------------------------------
INSERT INTO `users` (
    `username`,
    `display_name`,
    `email`,
    `password_hash`,
    `role`,
    `is_active`,
    `must_change_password`,
    `theme_preference`,
    `calendar_token`
)
SELECT
    'admin',
    'Amministratore',
    NULL,
    '__FIRST_SETUP__',
    'admin',
    1,
    1,
    'system',
    LOWER(CONCAT(MD5(UUID()), MD5(CONCAT(RAND(), CURRENT_TIMESTAMP()))))
WHERE NOT EXISTS (
    SELECT 1 FROM `users` WHERE `username` = 'admin'
);

INSERT INTO `notification_settings` (`user_id`)
SELECT `id` FROM `users`
WHERE `username` = 'admin'
  AND NOT EXISTS (
      SELECT 1 FROM `notification_settings` ns WHERE ns.`user_id` = `users`.`id`
  );

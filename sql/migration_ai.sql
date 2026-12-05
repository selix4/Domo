-- ============================================================================
-- Domo - Migrazione MySQL: Assistente AI Opzionale (BYOK - ai_settings)
-- Esegui questo script in phpMyAdmin su un database Domo gia esistente.
-- (Per installazioni nuove e gia integrato in sql/schema.sql)
-- ============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `ai_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `provider` ENUM('none', 'gemini', 'openai', 'anthropic', 'openai_compatible') NOT NULL DEFAULT 'none',
    `api_key_encrypted` TEXT NULL DEFAULT NULL COMMENT 'Cifrata lato server con AES-256-CBC + HMAC; mai esposta al client',
    `api_key_hint` VARCHAR(20) NULL DEFAULT NULL COMMENT 'Ultimi 4 caratteri mascherati per sola visualizzazione UI',
    `model_name` VARCHAR(120) NULL DEFAULT NULL,
    `custom_endpoint` VARCHAR(500) NULL DEFAULT NULL,
    `is_shared_with_family` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Solo admin: condivide la chiave con gli altri utenti',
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

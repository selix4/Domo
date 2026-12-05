-- ============================================================================
-- Domo - Migrazione MySQL: Tabella Allegati Protetti (attachments)
-- Per Manutenzioni Casa (garanzie, libretti caldaia, fatture) e Animali (referti, libretti vaccini, ricette)
-- ============================================================================

SET NAMES utf8mb4;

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

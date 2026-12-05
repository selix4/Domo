-- ============================================================================
-- Domo - Migrazione MySQL: Anagrafiche Dinamiche (lookup_options)
-- Esegui questo script in phpMyAdmin su un database Domo gia esistente.
-- (Per installazioni nuove e gia integrato in sql/schema.sql)
-- ============================================================================

SET NAMES utf8mb4;

-- 1. Crea tabella centralizzata lookup_options
CREATE TABLE IF NOT EXISTS `lookup_options` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `domain` ENUM('shopping_category', 'pantry_location', 'house_room', 'pet_care_type') NOT NULL,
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

-- 2. Rimuove ENUM rigidi dalle tabelle operative sostituendoli con VARCHAR dinamici
ALTER TABLE `products`
    MODIFY COLUMN `default_location` VARCHAR(80) NOT NULL DEFAULT 'Dispensa cucina';

ALTER TABLE `pantry_items`
    MODIFY COLUMN `location` VARCHAR(80) NOT NULL DEFAULT 'Dispensa cucina';

ALTER TABLE `pet_care_schedules`
    MODIFY COLUMN `care_type` VARCHAR(80) NOT NULL DEFAULT 'Farmaci';

-- Aggiunge stanza/zona (collegata a "La Mia Casa") anche alle manutenzioni casa
-- Nota: se la colonna `room` esiste gia, ignora l'eventuale avviso di colonna duplicata.
ALTER TABLE `maintenance_items`
    ADD COLUMN `room` VARCHAR(80) NULL DEFAULT NULL AFTER `category`;

-- 3. Allinea eventuali valori legacy alle etichette leggibili iniziali
UPDATE `products` SET `default_location` = 'Dispensa cucina' WHERE `default_location` = 'dispensa';
UPDATE `products` SET `default_location` = 'Frigorifero' WHERE `default_location` = 'frigo';
UPDATE `products` SET `default_location` = 'Freezer' WHERE `default_location` = 'freezer';
UPDATE `products` SET `default_location` = 'Ripostiglio' WHERE `default_location` = 'ripostiglio';
UPDATE `products` SET `default_location` = 'Altro' WHERE `default_location` = 'altro';

UPDATE `pantry_items` SET `location` = 'Dispensa cucina' WHERE `location` = 'dispensa';
UPDATE `pantry_items` SET `location` = 'Frigorifero' WHERE `location` = 'frigo';
UPDATE `pantry_items` SET `location` = 'Freezer' WHERE `location` = 'freezer';
UPDATE `pantry_items` SET `location` = 'Ripostiglio' WHERE `location` = 'ripostiglio';
UPDATE `pantry_items` SET `location` = 'Altro' WHERE `location` = 'altro';

UPDATE `pet_care_schedules` SET `care_type` = 'Vaccini' WHERE `care_type` = 'vaccine';
UPDATE `pet_care_schedules` SET `care_type` = 'Visite veterinarie' WHERE `care_type` = 'vet_visit';
UPDATE `pet_care_schedules` SET `care_type` = 'Farmaci' WHERE `care_type` = 'medication';
UPDATE `pet_care_schedules` SET `care_type` = 'Antiparassitari' WHERE `care_type` = 'antiparasitic';
UPDATE `pet_care_schedules` SET `care_type` = 'Scorte dedicate' WHERE `care_type` = 'supply';
UPDATE `pet_care_schedules` SET `care_type` = 'Altro' WHERE `care_type` = 'other';

-- 4. Popolamento iniziale predefinito (completamente modificabile da Impostazioni)
INSERT IGNORE INTO `lookup_options` (`domain`, `label`, `icon_or_color`, `sort_order`, `is_active`) VALUES
-- Reparti / Categorie Spesa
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

-- Locali / Ubicazioni Dispensa
('pantry_location', 'Frigorifero', '#0284c7', 10, 1),
('pantry_location', 'Freezer', '#2563eb', 20, 1),
('pantry_location', 'Dispensa cucina', '#0f766e', 30, 1),
('pantry_location', 'Ripostiglio', '#7c3aed', 40, 1),
('pantry_location', 'Lavanderia', '#0891b2', 50, 1),
('pantry_location', 'Cantina', '#92400e', 60, 1),
('pantry_location', 'Garage', '#475569', 70, 1),
('pantry_location', 'Altro', '#64748b', 80, 1),

-- Struttura della Casa / Stanze ("La Mia Casa")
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

-- Tipi di Attivita / Cura Animali
('pet_care_type', 'Vaccini', '#0f766e', 10, 1),
('pet_care_type', 'Visite veterinarie', '#0284c7', 20, 1),
('pet_care_type', 'Farmaci', '#dc2626', 30, 1),
('pet_care_type', 'Terapie cicliche', '#e11d48', 40, 1),
('pet_care_type', 'Antiparassitari', '#d97706', 50, 1),
('pet_care_type', 'Toelettatura', '#9333ea', 60, 1),
('pet_care_type', 'Pesatura', '#0891b2', 70, 1),
('pet_care_type', 'Scorte dedicate', '#15803d', 80, 1),
('pet_care_type', 'Altro', '#64748b', 90, 1);

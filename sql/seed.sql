-- ============================================================================
-- Domo - Seed Iniziale Italiano Opzionale (sql/seed.sql)
-- Compatibile con MySQL (phpMyAdmin Aruba) e importabile anche da install.php
-- ============================================================================
-- Include:
-- 1. Reparti standard della spesa
-- 2. Ubicazioni dispensa predefinite
-- 3. Modelli base di pulizie ricorrenti (pronti all'uso)
-- 4. Modelli base di manutenzioni periodiche casa (pronti all'uso)
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- 1. Reparti standard della spesa (shopping_category)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `lookup_options` (`domain`, `label`, `icon_or_color`, `sort_order`, `is_active`) VALUES
('shopping_category', 'Ortofrutta', '#16a34a', 10, 1),
('shopping_category', 'Latticini e Frigo', '#0ea5e9', 20, 1),
('shopping_category', 'Carne e Pesce', '#dc2626', 30, 1),
('shopping_category', 'Dispensa e Conserve', '#ca8a04', 40, 1),
('shopping_category', 'Surgelati', '#2563eb', 50, 1),
('shopping_category', 'Forno e Colazione', '#d97706', 60, 1),
('shopping_category', 'Bevande', '#0891b2', 70, 1),
('shopping_category', 'Casa e Detersivi', '#7c3aed', 80, 1),
('shopping_category', 'Cura Persona', '#db2777', 90, 1),
('shopping_category', 'Animali', '#0f766e', 100, 1),
('shopping_category', 'Farmacia/Parafarmacia', '#e11d48', 110, 1);

-- ----------------------------------------------------------------------------
-- 2. Ubicazioni dispensa predefinite (pantry_location)
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `lookup_options` (`domain`, `label`, `icon_or_color`, `sort_order`, `is_active`) VALUES
('pantry_location', 'Dispensa cucina', '#0f766e', 10, 1),
('pantry_location', 'Frigorifero', '#0284c7', 20, 1),
('pantry_location', 'Freezer', '#2563eb', 30, 1),
('pantry_location', 'Ripostiglio/Lavanderia', '#7c3aed', 40, 1),
('pantry_location', 'Garage/Cantina', '#475569', 50, 1);

-- ----------------------------------------------------------------------------
-- 3. Modelli base di pulizie ricorrenti (inseriti solo se assenti)
-- ----------------------------------------------------------------------------
INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Pulizia piano cottura e lavello', 'Cucina', 'Sgrassatura piano cottura, lavello e superfici cucina', 'daily', 1, CURRENT_DATE, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Pulizia piano cottura e lavello');

INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Igienizzazione sanitari e specchi', 'Bagno principale', 'Pulizia sanitari, rubinetteria, box doccia e specchio', 'weekly', 7, CURRENT_DATE, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Igienizzazione sanitari e specchi');

INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Aspirapolvere e lavaggio pavimenti', 'Soggiorno', 'Passaggio aspirapolvere e lavaggio pavimenti zona giorno', 'weekly', 7, CURRENT_DATE, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Aspirapolvere e lavaggio pavimenti');

INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Cambio lenzuola e federe', 'Camera matrimoniale', 'Cambio biancheria letto e areazione materasso', 'weekly', 7, CURRENT_DATE, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Cambio lenzuola e federe');

INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Pulizia interna frigorifero', 'Cucina', 'Controllo scadenze, lavaggio ripiani e guarnizioni', 'monthly', 30, CURRENT_DATE, 2, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Pulizia interna frigorifero');

INSERT INTO `cleaning_tasks`
    (`title`, `room`, `description`, `frequency_type`, `interval_days`, `next_due_at`, `remind_days_before`, `is_active`)
SELECT 'Lavaggio vetri, infissi e tapparelle', 'Generale', 'Pulizia stagionale vetri, telai e davanzali', 'seasonal', 90, CURRENT_DATE, 3, 1
WHERE NOT EXISTS (SELECT 1 FROM `cleaning_tasks` WHERE `title` = 'Lavaggio vetri, infissi e tapparelle');

-- ----------------------------------------------------------------------------
-- 4. Modelli base di manutenzioni periodiche casa (inseriti solo se assenti)
-- ----------------------------------------------------------------------------
INSERT INTO `maintenance_items`
    (`title`, `category`, `room`, `description`, `due_date`, `remind_days_before`, `is_recurring`, `recurrence_unit`, `recurrence_value`, `status`)
SELECT 'Controllo annuale caldaia e fumi', 'Impianti e Caldaia', 'Cucina', 'Revisione periodica obbligatoria e aggiornamento libretto impianto', CURRENT_DATE, 30, 1, 'years', 1, 'pending'
WHERE NOT EXISTS (SELECT 1 FROM `maintenance_items` WHERE `title` = 'Controllo annuale caldaia e fumi');

INSERT INTO `maintenance_items`
    (`title`, `category`, `room`, `description`, `due_date`, `remind_days_before`, `is_recurring`, `recurrence_unit`, `recurrence_value`, `status`)
SELECT 'Pulizia filtri condizionatori', 'Filtri e Elettrodomestici', 'Soggiorno', 'Lavaggio filtri antipolvere e igienizzazione split prima del cambio stagione', CURRENT_DATE, 14, 1, 'months', 6, 'pending'
WHERE NOT EXISTS (SELECT 1 FROM `maintenance_items` WHERE `title` = 'Pulizia filtri condizionatori');

INSERT INTO `maintenance_items`
    (`title`, `category`, `room`, `description`, `due_date`, `remind_days_before`, `is_recurring`, `recurrence_unit`, `recurrence_value`, `status`)
SELECT 'Pulizia filtro lavatrice e ciclo ad alta temperatura', 'Filtri e Elettrodomestici', 'Lavanderia / Ripostiglio', 'Svuotamento filtro scarico, pulizia guarnizione e lavaggio a vuoto', CURRENT_DATE, 7, 1, 'months', 3, 'pending'
WHERE NOT EXISTS (SELECT 1 FROM `maintenance_items` WHERE `title` = 'Pulizia filtro lavatrice e ciclo ad alta temperatura');

INSERT INTO `maintenance_items`
    (`title`, `category`, `room`, `description`, `due_date`, `remind_days_before`, `is_recurring`, `recurrence_unit`, `recurrence_value`, `status`)
SELECT 'Controllo filtro e sale lavastoviglie', 'Filtri e Elettrodomestici', 'Cucina', 'Pulizia filtro vasca, ugelli e rabbocco sale rigenerante', CURRENT_DATE, 5, 1, 'months', 1, 'pending'
WHERE NOT EXISTS (SELECT 1 FROM `maintenance_items` WHERE `title` = 'Controllo filtro e sale lavastoviglie');

INSERT INTO `maintenance_items`
    (`title`, `category`, `room`, `description`, `due_date`, `remind_days_before`, `is_recurring`, `recurrence_unit`, `recurrence_value`, `status`)
SELECT 'Verifica assicurazione casa / RC famiglia', 'Documenti e Assicurazioni', 'Generale', 'Controllo scadenza polizza e condizioni di rinnovo', CURRENT_DATE, 30, 1, 'years', 1, 'pending'
WHERE NOT EXISTS (SELECT 1 FROM `maintenance_items` WHERE `title` = 'Verifica assicurazione casa / RC famiglia');

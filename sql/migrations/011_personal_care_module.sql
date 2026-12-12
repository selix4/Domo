-- Description: Modulo Cura della Persona (personal_care_schedules, privacy is_private, deleghe caregiver, modalita discreta notifiche e categorie personal_care_type)

CREATE TABLE IF NOT EXISTS personal_care_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL,
    created_by INTEGER NULL DEFAULT NULL,
    care_type VARCHAR(80) NOT NULL DEFAULT 'Terapie & Farmaci',
    title VARCHAR(191) NOT NULL,
    dosage_or_notes TEXT NULL DEFAULT NULL,
    doctor_or_location VARCHAR(191) NULL DEFAULT NULL,
    is_private TINYINT(1) NOT NULL DEFAULT 1,
    is_recurring TINYINT(1) NOT NULL DEFAULT 0,
    recurrence_unit VARCHAR(16) NOT NULL DEFAULT 'none',
    recurrence_value INTEGER NOT NULL DEFAULT 1,
    recurrence_end_mode VARCHAR(20) NOT NULL DEFAULT 'never',
    end_after_count INTEGER NULL DEFAULT NULL,
    end_until_date DATE NULL DEFAULT NULL,
    next_due_at DATETIME NOT NULL,
    due_time VARCHAR(5) NULL DEFAULT NULL,
    remind_days_before INTEGER NOT NULL DEFAULT 0,
    pantry_item_id INTEGER NULL DEFAULT NULL,
    dose_quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    discreet_shopping_label TINYINT(1) NOT NULL DEFAULT 1,
    last_done_at DATETIME NULL DEFAULT NULL,
    last_done_by INTEGER NULL DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_pc_owner_active ON personal_care_schedules (owner_user_id, is_active, next_due_at);
CREATE INDEX IF NOT EXISTS idx_pc_privacy_due ON personal_care_schedules (is_active, is_private, next_due_at);

CREATE TABLE IF NOT EXISTS personal_care_delegations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL,
    delegate_user_id INTEGER NOT NULL,
    can_operate TINYINT(1) NOT NULL DEFAULT 1,
    created_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE (owner_user_id, delegate_user_id)
);

ALTER TABLE notification_settings ADD COLUMN notify_personal_care TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE notification_settings ADD COLUMN discreet_lockscreen TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE operational_history ADD COLUMN is_private TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE operational_history ADD COLUMN owner_user_id INTEGER NULL DEFAULT NULL;

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_personal_care', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_personal_care');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Terapie & Farmaci', '#e11d48', 10, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Terapie & Farmaci');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Integratori', '#f43f5e', 20, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Integratori');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Visite mediche & Specialistiche', '#be123c', 30, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Visite mediche & Specialistiche');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Analisi & Esami', '#db2777', 40, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Analisi & Esami');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Dentista / Prevenzione', '#ec4899', 50, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Dentista / Prevenzione');

INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
SELECT 'personal_care_type', 'Benessere & Cura', '#fb7185', 60, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM lookup_options WHERE domain = 'personal_care_type' AND label = 'Benessere & Cura');

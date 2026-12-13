-- ============================================================================
-- Domo - Migrazione 014: Bacheca Famiglia, Note Rapide, Checklist Riutilizzabili e Rubrica Casa
-- Compatibile con MySQL 8.x e SQLite 3 (applicata in modo idempotente anche
-- a runtime tramite domo_ensure_household_board_schema() in includes/household_board.php).
-- ============================================================================

CREATE TABLE IF NOT EXISTS household_notes (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    title VARCHAR(191) NOT NULL,
    content TEXT NULL DEFAULT NULL,
    tag VARCHAR(60) NULL DEFAULT NULL,
    color VARCHAR(20) NOT NULL DEFAULT '#f59e0b',
    expires_at DATE NULL DEFAULT NULL,
    is_pinned TINYINT(1) NOT NULL DEFAULT 0,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    updated_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS reusable_checklists (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    title VARCHAR(191) NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'Viaggio & Casa',
    icon VARCHAR(16) NOT NULL DEFAULT '📋',
    description TEXT NULL DEFAULT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS reusable_checklist_items (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    checklist_id INTEGER NOT NULL,
    label VARCHAR(191) NOT NULL,
    is_checked TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 0,
    checked_at DATETIME NULL DEFAULT NULL,
    checked_by INTEGER NULL DEFAULT NULL
);

CREATE TABLE IF NOT EXISTS household_contacts (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    name VARCHAR(191) NOT NULL,
    role_category VARCHAR(80) NOT NULL DEFAULT 'Tecnico / Casa',
    phone VARCHAR(60) NULL DEFAULT NULL,
    phone_alt VARCHAR(60) NULL DEFAULT NULL,
    email VARCHAR(191) NULL DEFAULT NULL,
    address VARCHAR(255) NULL DEFAULT NULL,
    hours_or_notes TEXT NULL DEFAULT NULL,
    is_emergency TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_household_board', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_household_board');

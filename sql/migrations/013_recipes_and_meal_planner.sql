-- ============================================================================
-- Domo - Migrazione 013: Ricettario & Pianificatore Pasti
-- Compatibile con MySQL 8.x e SQLite 3 (eseguibile anche in modo idempotente
-- a runtime tramite domo_ensure_recipes_schema() in includes/recipes.php).
-- ============================================================================

CREATE TABLE IF NOT EXISTS recipes (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    title VARCHAR(191) NOT NULL,
    course VARCHAR(60) NOT NULL DEFAULT 'Piatto unico',
    servings INTEGER NOT NULL DEFAULT 2,
    prep_minutes INTEGER NULL DEFAULT NULL,
    instructions TEXT NULL DEFAULT NULL,
    notes TEXT NULL DEFAULT NULL,
    source_type VARCHAR(30) NOT NULL DEFAULT 'manual',
    is_favorite TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS recipe_ingredients (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    recipe_id INTEGER NOT NULL,
    ingredient_name VARCHAR(191) NOT NULL,
    quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
    unit VARCHAR(30) NOT NULL DEFAULT 'pz',
    category VARCHAR(80) NOT NULL DEFAULT 'Dispensa e Pasta',
    product_id INTEGER NULL DEFAULT NULL,
    pantry_item_id INTEGER NULL DEFAULT NULL,
    is_optional TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS meal_plan_entries (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    plan_date DATE NOT NULL,
    meal_slot VARCHAR(24) NOT NULL DEFAULT 'dinner',
    recipe_id INTEGER NULL DEFAULT NULL,
    custom_title VARCHAR(191) NULL DEFAULT NULL,
    servings INTEGER NOT NULL DEFAULT 2,
    notes TEXT NULL DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'planned',
    cooked_at DATETIME NULL DEFAULT NULL,
    cooked_by INTEGER NULL DEFAULT NULL,
    created_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_recipes', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_recipes');

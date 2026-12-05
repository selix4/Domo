-- ============================================================================
-- Domo - Schema Database SQLite 3 (Sviluppo e utilizzo locale su PC)
-- ============================================================================
-- NOTA:
-- Se configuri 'driver' => 'sqlite' in config/config.php, config/db.php
-- esegue automaticamente questo schema al primo avvio creando il file DB
-- in data/domo.sqlite.
--
-- Puoi anche importarlo manualmente con:
--   sqlite3 data/domo.sqlite < sql/schema.sqlite.sql
--
-- PRIMA PASSWORD UTENTE ADMIN:
-- Come nello schema MySQL, l'utente iniziale 'admin' ha stato '__FIRST_SETUP__'
-- e must_change_password = 1: al primo accesso su login.php potrai impostare
-- direttamente la password iniziale.
-- ============================================================================

PRAGMA foreign_keys = ON;

-- ----------------------------------------------------------------------------
-- 1. UTENTI
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL,
    email TEXT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'limited' CHECK (role IN ('admin', 'standard', 'limited')),
    is_active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 0,
    theme_preference TEXT NOT NULL DEFAULT 'system' CHECK (theme_preference IN ('system', 'light', 'dark')),
    calendar_token TEXT NULL UNIQUE,
    created_by INTEGER NULL DEFAULT NULL,
    last_login_at TEXT NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_users_role_active ON users(role, is_active);

-- ----------------------------------------------------------------------------
-- 2. PERMESSI GRANULARI PER MODULO
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS user_permissions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    module_key TEXT NOT NULL,
    permission_level TEXT NOT NULL DEFAULT 'none' CHECK (permission_level IN ('none', 'view', 'operate')),
    updated_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE (user_id, module_key),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_user_permissions_module ON user_permissions(module_key);

-- ----------------------------------------------------------------------------
-- 3. IMPOSTAZIONI NOTIFICHE MULTI-CANALE PER UTENTE
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notification_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL UNIQUE,
    notify_pantry_expiry INTEGER NOT NULL DEFAULT 1,
    notify_pantry_low_stock INTEGER NOT NULL DEFAULT 1,
    notify_cleaning INTEGER NOT NULL DEFAULT 1,
    notify_maintenance INTEGER NOT NULL DEFAULT 1,
    notify_pets INTEGER NOT NULL DEFAULT 1,
    notify_garden INTEGER NOT NULL DEFAULT 1,
    pantry_expiry_days_before INTEGER NOT NULL DEFAULT 3,
    quiet_hours_start TEXT NULL DEFAULT NULL,
    quiet_hours_end TEXT NULL DEFAULT NULL,
    webpush_enabled INTEGER NOT NULL DEFAULT 0,
    webpush_subscription TEXT NULL DEFAULT NULL,
    email_enabled INTEGER NOT NULL DEFAULT 0,
    email_address TEXT NULL DEFAULT NULL,
    telegram_enabled INTEGER NOT NULL DEFAULT 0,
    telegram_bot_token TEXT NULL DEFAULT NULL,
    telegram_chat_id TEXT NULL DEFAULT NULL,
    whatsapp_enabled INTEGER NOT NULL DEFAULT 0,
    whatsapp_provider TEXT NOT NULL DEFAULT 'none' CHECK (whatsapp_provider IN ('none', 'callmebot', 'cloud_api', 'webhook')),
    whatsapp_recipient TEXT NULL DEFAULT NULL,
    whatsapp_api_key TEXT NULL DEFAULT NULL,
    whatsapp_webhook_url TEXT NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
);

-- ----------------------------------------------------------------------------
-- 4. LOG INVIO NOTIFICHE E DEDUPLICAZIONE GIORNALIERA
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notification_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    channel TEXT NOT NULL CHECK (channel IN ('webpush', 'email', 'telegram', 'whatsapp')),
    event_domain TEXT NOT NULL CHECK (event_domain IN ('pantry', 'cleaning', 'maintenance', 'pets', 'garden', 'system')),
    event_ref_id INTEGER NOT NULL DEFAULT 0,
    event_key TEXT NOT NULL,
    sent_date TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'sent' CHECK (status IN ('sent', 'failed', 'skipped')),
    title TEXT NOT NULL,
    message TEXT NULL DEFAULT NULL,
    error_message TEXT NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE (user_id, channel, event_key, sent_date),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_notification_logs_date_status ON notification_logs(sent_date, status);
CREATE INDEX IF NOT EXISTS idx_notification_logs_domain_ref ON notification_logs(event_domain, event_ref_id);

-- ----------------------------------------------------------------------------
-- 5. CATALOGO PRODOTTI PRIVATO (Modulo A + Barcode EAN)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS products (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ean TEXT NULL UNIQUE,
    name TEXT NOT NULL,
    brand TEXT NULL DEFAULT NULL,
    category TEXT NOT NULL DEFAULT 'Altro',
    is_food INTEGER NOT NULL DEFAULT 1,
    default_unit TEXT NOT NULL DEFAULT 'pz',
    default_min_threshold REAL NOT NULL DEFAULT 1.00,
    default_location TEXT NOT NULL DEFAULT 'Dispensa cucina',
    image_url TEXT NULL DEFAULT NULL,
    lookup_source TEXT NOT NULL DEFAULT 'manual' CHECK (lookup_source IN ('local', 'openfoodfacts', 'openproductsfacts', 'upcitemdb', 'manual')),
    notes TEXT NULL DEFAULT NULL,
    is_archived INTEGER NOT NULL DEFAULT 0,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_products_name ON products(name);
CREATE INDEX IF NOT EXISTS idx_products_category ON products(category);
CREATE INDEX IF NOT EXISTS idx_products_is_food ON products(is_food);
CREATE INDEX IF NOT EXISTS idx_products_archived ON products(is_archived);

-- ----------------------------------------------------------------------------
-- 6. DISPENSA, GIACENZE, SOGLIE E SCADENZE (Modulo B)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pantry_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER NULL DEFAULT NULL,
    custom_name TEXT NOT NULL,
    location TEXT NOT NULL DEFAULT 'Dispensa cucina',
    quantity REAL NOT NULL DEFAULT 1.00,
    unit TEXT NOT NULL DEFAULT 'pz',
    min_threshold REAL NOT NULL DEFAULT 0.00,
    auto_reorder INTEGER NOT NULL DEFAULT 1,
    expiry_date TEXT NULL DEFAULT NULL,
    opened_at TEXT NULL DEFAULT NULL,
    lot_code TEXT NULL DEFAULT NULL,
    notes TEXT NULL DEFAULT NULL,
    is_demo INTEGER NOT NULL DEFAULT 0,
    updated_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_pantry_product ON pantry_items(product_id);
CREATE INDEX IF NOT EXISTS idx_pantry_location ON pantry_items(location);
CREATE INDEX IF NOT EXISTS idx_pantry_expiry ON pantry_items(expiry_date);
CREATE INDEX IF NOT EXISTS idx_pantry_stock ON pantry_items(quantity, min_threshold);

-- ----------------------------------------------------------------------------
-- 7. LISTA DELLA SPESA CONDIVISA (Modulo B)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS shopping_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id INTEGER NULL DEFAULT NULL,
    pantry_item_id INTEGER NULL DEFAULT NULL,
    item_name TEXT NOT NULL,
    category TEXT NOT NULL DEFAULT 'Altro',
    quantity REAL NOT NULL DEFAULT 1.00,
    unit TEXT NOT NULL DEFAULT 'pz',
    priority TEXT NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'purchased', 'moved_to_pantry')),
    source_type TEXT NOT NULL DEFAULT 'manual' CHECK (source_type IN ('manual', 'auto_threshold', 'pet_supply', 'barcode')),
    notes TEXT NULL DEFAULT NULL,
    is_demo INTEGER NOT NULL DEFAULT 0,
    added_by INTEGER NULL DEFAULT NULL,
    purchased_by INTEGER NULL DEFAULT NULL,
    purchased_at TEXT NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (pantry_item_id) REFERENCES pantry_items(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (added_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (purchased_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_shopping_status_category ON shopping_items(status, category);
CREATE INDEX IF NOT EXISTS idx_shopping_product ON shopping_items(product_id);
CREATE INDEX IF NOT EXISTS idx_shopping_pantry ON shopping_items(pantry_item_id);

-- ----------------------------------------------------------------------------
-- 8. PULIZIE E TURNI RICORRENTI (Modulo C)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cleaning_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    room TEXT NOT NULL DEFAULT 'Generale',
    description TEXT NULL DEFAULT NULL,
    frequency_type TEXT NOT NULL DEFAULT 'weekly' CHECK (frequency_type IN ('daily', 'weekly', 'monthly', 'seasonal', 'custom_days')),
    interval_days INTEGER NOT NULL DEFAULT 7,
    assigned_user_id INTEGER NULL DEFAULT NULL,
    last_completed_at TEXT NULL DEFAULT NULL,
    last_completed_by INTEGER NULL DEFAULT NULL,
    next_due_at TEXT NOT NULL,
    remind_days_before INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (last_completed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_cleaning_active_due ON cleaning_tasks(is_active, next_due_at);
CREATE INDEX IF NOT EXISTS idx_cleaning_room ON cleaning_tasks(room);
CREATE INDEX IF NOT EXISTS idx_cleaning_assigned ON cleaning_tasks(assigned_user_id);

-- ----------------------------------------------------------------------------
-- 9. MANUTENZIONI E SCADENZE CASA (Modulo D)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS maintenance_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    category TEXT NOT NULL DEFAULT 'Impianti',
    room TEXT NULL DEFAULT NULL,
    description TEXT NULL DEFAULT NULL,
    due_date TEXT NOT NULL,
    remind_days_before INTEGER NOT NULL DEFAULT 14,
    is_recurring INTEGER NOT NULL DEFAULT 0,
    recurrence_unit TEXT NOT NULL DEFAULT 'none' CHECK (recurrence_unit IN ('none', 'days', 'months', 'years')),
    recurrence_value INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'completed', 'cancelled')),
    assigned_user_id INTEGER NULL DEFAULT NULL,
    vendor_contact TEXT NULL DEFAULT NULL,
    estimated_cost REAL NULL DEFAULT NULL,
    last_completed_at TEXT NULL DEFAULT NULL,
    last_completed_by INTEGER NULL DEFAULT NULL,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (last_completed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_maintenance_status_due ON maintenance_items(status, due_date);
CREATE INDEX IF NOT EXISTS idx_maintenance_category ON maintenance_items(category);
CREATE INDEX IF NOT EXISTS idx_maintenance_assigned ON maintenance_items(assigned_user_id);

-- ----------------------------------------------------------------------------
-- 10. ANIMALI DOMESTICI - ANAGRAFICA (Modulo E)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    species TEXT NOT NULL,
    breed TEXT NULL DEFAULT NULL,
    birth_date TEXT NULL DEFAULT NULL,
    weight_kg REAL NULL DEFAULT NULL,
    microchip TEXT NULL DEFAULT NULL,
    vet_info TEXT NULL DEFAULT NULL,
    notes TEXT NULL DEFAULT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_pets_active ON pets(is_active);

-- ----------------------------------------------------------------------------
-- 11. ANIMALI DOMESTICI - VACCINI, VISITE, TERAPIE, SCORTE (Modulo E)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS pet_care_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    pet_id INTEGER NOT NULL,
    care_type TEXT NOT NULL DEFAULT 'Farmaci',
    title TEXT NOT NULL,
    dosage_or_notes TEXT NULL DEFAULT NULL,
    product_id INTEGER NULL DEFAULT NULL,
    is_recurring INTEGER NOT NULL DEFAULT 1,
    recurrence_unit TEXT NOT NULL DEFAULT 'days' CHECK (recurrence_unit IN ('none', 'hours', 'days', 'weeks', 'months', 'years')),
    recurrence_value INTEGER NOT NULL DEFAULT 1,
    next_due_at TEXT NOT NULL,
    remind_days_before INTEGER NOT NULL DEFAULT 1,
    last_done_at TEXT NULL DEFAULT NULL,
    last_done_by INTEGER NULL DEFAULT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (pet_id) REFERENCES pets(id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (last_done_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_pet_care_pet ON pet_care_schedules(pet_id);
CREATE INDEX IF NOT EXISTS idx_pet_care_active_due ON pet_care_schedules(is_active, next_due_at);
CREATE INDEX IF NOT EXISTS idx_pet_care_type ON pet_care_schedules(care_type);
CREATE INDEX IF NOT EXISTS idx_pet_care_product ON pet_care_schedules(product_id);

-- ----------------------------------------------------------------------------
-- 12. GIARDINO E PIANTE (Modulo F)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS garden_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    zone_or_plant TEXT NOT NULL DEFAULT 'Giardino',
    activity_type TEXT NOT NULL DEFAULT 'watering' CHECK (activity_type IN ('watering', 'pruning', 'fertilizing', 'treatment', 'seeding', 'general')),
    description TEXT NULL DEFAULT NULL,
    schedule_mode TEXT NOT NULL DEFAULT 'interval_days' CHECK (schedule_mode IN ('interval_days', 'seasonal')),
    interval_days INTEGER NOT NULL DEFAULT 7,
    active_seasons TEXT NULL DEFAULT NULL,
    active_months TEXT NULL DEFAULT NULL,
    assigned_user_id INTEGER NULL DEFAULT NULL,
    last_completed_at TEXT NULL DEFAULT NULL,
    last_completed_by INTEGER NULL DEFAULT NULL,
    next_due_at TEXT NOT NULL,
    remind_days_before INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (last_completed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_garden_active_due ON garden_tasks(is_active, next_due_at);
CREATE INDEX IF NOT EXISTS idx_garden_zone ON garden_tasks(zone_or_plant);
CREATE INDEX IF NOT EXISTS idx_garden_assigned ON garden_tasks(assigned_user_id);

-- ----------------------------------------------------------------------------
-- 13. STORICO OPERATIVO (Modulo G - Solo event log pratico)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS operational_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain TEXT NOT NULL CHECK (domain IN ('shopping', 'pantry', 'cleaning', 'maintenance', 'pets', 'garden')),
    action_type TEXT NOT NULL DEFAULT 'completed',
    entity_id INTEGER NULL DEFAULT NULL,
    title TEXT NOT NULL,
    details TEXT NULL DEFAULT NULL,
    performed_by INTEGER NULL DEFAULT NULL,
    performed_by_name TEXT NULL DEFAULT NULL,
    performed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    is_demo INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_history_domain_date ON operational_history(domain, performed_at);
CREATE INDEX IF NOT EXISTS idx_history_user_date ON operational_history(performed_by, performed_at);
CREATE INDEX IF NOT EXISTS idx_history_performed_at ON operational_history(performed_at);

-- ----------------------------------------------------------------------------
-- 14. ANAGRAFICHE DINAMICHE ("La Mia Casa" e Categorie configurabili)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS lookup_options (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain TEXT NOT NULL CHECK (domain IN ('shopping_category', 'pantry_location', 'house_room', 'pet_care_type')),
    label TEXT NOT NULL,
    icon_or_color TEXT NULL DEFAULT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    UNIQUE (domain, label)
);

CREATE INDEX IF NOT EXISTS idx_lookup_domain_active_sort ON lookup_options(domain, is_active, sort_order);

-- ----------------------------------------------------------------------------
-- 15. ASSISTENTE AI OPZIONALE BYOK (ai_settings)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS ai_settings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL UNIQUE,
    provider TEXT NOT NULL DEFAULT 'none' CHECK (provider IN ('none', 'gemini', 'openai', 'anthropic', 'openai_compatible')),
    api_key_encrypted TEXT NULL DEFAULT NULL,
    api_key_hint TEXT NULL DEFAULT NULL,
    model_name TEXT NULL DEFAULT NULL,
    custom_endpoint TEXT NULL DEFAULT NULL,
    is_shared_with_family INTEGER NOT NULL DEFAULT 0,
    is_enabled INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_ai_settings_shared ON ai_settings(is_enabled, is_shared_with_family);

-- ----------------------------------------------------------------------------
-- 16. ALLEGATI PROTETTI (Manutenzioni Casa e Animali Domestici)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS attachments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    entity_type TEXT NOT NULL CHECK (entity_type IN ('maintenance', 'pet', 'pet_care')),
    entity_id INTEGER NOT NULL,
    original_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    mime_type TEXT NOT NULL,
    file_size INTEGER NOT NULL DEFAULT 0,
    notes TEXT NULL DEFAULT NULL,
    uploaded_by INTEGER NULL DEFAULT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_attachments_entity ON attachments(entity_type, entity_id);

-- ----------------------------------------------------------------------------
-- 17. PROTEZIONE ANTI-BRUTE-FORCE LOGIN (login_attempts)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip_address TEXT NOT NULL,
    username_attempted TEXT NOT NULL,
    attempted_at TEXT NOT NULL,
    is_success INTEGER NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_time ON login_attempts(ip_address, attempted_at);
CREATE INDEX IF NOT EXISTS idx_login_attempts_user_time ON login_attempts(username_attempted, attempted_at);

-- ----------------------------------------------------------------------------
-- 18. VERSIONAMENTO E MIGRAZIONI SCHEMA (schema_migrations)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
    version TEXT PRIMARY KEY,
    description TEXT NOT NULL,
    applied_at TEXT NOT NULL
);

-- ----------------------------------------------------------------------------
-- 19. SISTEMA TEMI MODULARI E PERSONALIZZAZIONI UTENTE
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key TEXT PRIMARY KEY,
    setting_value TEXT NULL DEFAULT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

CREATE TABLE IF NOT EXISTS user_theme_settings (
    user_id INTEGER PRIMARY KEY,
    active_theme_slug TEXT NOT NULL DEFAULT 'nordic-light',
    theme_overrides_json TEXT NULL DEFAULT NULL,
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
);

INSERT OR IGNORE INTO app_settings (setting_key, setting_value) VALUES ('default_theme_slug', 'nordic-light');

-- ----------------------------------------------------------------------------
-- SEED INIZIALE: CLASSIFICAZIONI PREDEFINITE (MODIFICABILI DA IMPOSTAZIONI)
-- ----------------------------------------------------------------------------
INSERT OR IGNORE INTO lookup_options (domain, label, icon_or_color, sort_order, is_active) VALUES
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
('pet_care_type', 'Altro', '#64748b', 90, 1);

-- ----------------------------------------------------------------------------
-- SEED INIZIALE: UTENTE ADMIN + IMPOSTAZIONI NOTIFICHE DI DEFAULT
-- ----------------------------------------------------------------------------
INSERT OR IGNORE INTO users (
    username,
    display_name,
    email,
    password_hash,
    role,
    is_active,
    must_change_password,
    theme_preference,
    calendar_token
) VALUES (
    'admin',
    'Amministratore',
    NULL,
    '__FIRST_SETUP__',
    'admin',
    1,
    1,
    'system',
    lower(hex(randomblob(32)))
);

INSERT OR IGNORE INTO notification_settings (user_id)
SELECT id FROM users WHERE username = 'admin';

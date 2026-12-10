-- Description: Configurazione globale dei moduli opzionali della casa (Giardino, Animali Domestici, Manutenzioni Casa)

CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(120) PRIMARY KEY,
    setting_value TEXT NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL
);

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_garden', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_garden');

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_pets', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_pets');

INSERT INTO app_settings (setting_key, setting_value, updated_at)
SELECT 'module_enabled_maintenance', '1', CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'module_enabled_maintenance');

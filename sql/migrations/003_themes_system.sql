-- Description: Aggiunge tabelle user_theme_settings e app_settings per gestione temi e personalizzazioni JSON
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS user_theme_settings (
    user_id INTEGER NOT NULL PRIMARY KEY,
    active_theme_slug VARCHAR(64) NOT NULL DEFAULT 'nordic-light',
    theme_overrides_json TEXT NULL DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

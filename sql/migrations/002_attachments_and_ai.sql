-- Description: Garantisce presenza tabelle attachments e ai_settings su installazioni aggiornate
CREATE TABLE IF NOT EXISTS attachments (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    entity_type VARCHAR(40) NOT NULL,
    entity_id INTEGER NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(120) NOT NULL UNIQUE,
    mime_type VARCHAR(80) NOT NULL,
    file_size INTEGER NOT NULL DEFAULT 0,
    notes VARCHAR(255) NULL DEFAULT NULL,
    uploaded_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_settings (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    user_id INTEGER NOT NULL UNIQUE,
    provider VARCHAR(40) NOT NULL DEFAULT 'none',
    api_key_encrypted TEXT NULL DEFAULT NULL,
    api_key_hint VARCHAR(20) NULL DEFAULT NULL,
    model_name VARCHAR(120) NULL DEFAULT NULL,
    custom_endpoint VARCHAR(500) NULL DEFAULT NULL,
    is_shared_with_family TINYINT(1) NOT NULL DEFAULT 0,
    is_enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

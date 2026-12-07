-- Description: Aggiunge tabella active_timers per cronometro attivita e colonne durata reale/stanza in operational_history

CREATE TABLE IF NOT EXISTS active_timers (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    user_id INTEGER NOT NULL UNIQUE,
    domain VARCHAR(20) NOT NULL,
    task_id INTEGER NOT NULL,
    task_title VARCHAR(191) NOT NULL,
    room_or_zone VARCHAR(120) NULL DEFAULT NULL,
    started_at DATETIME NOT NULL,
    paused_at DATETIME NULL DEFAULT NULL,
    elapsed_seconds INTEGER NOT NULL DEFAULT 0,
    paused_seconds INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(16) NOT NULL DEFAULT 'running',
    updated_at DATETIME NOT NULL
);

ALTER TABLE operational_history ADD COLUMN duration_seconds INTEGER NULL DEFAULT NULL;
ALTER TABLE operational_history ADD COLUMN duration_minutes INTEGER NULL DEFAULT NULL;
ALTER TABLE operational_history ADD COLUMN room_or_zone VARCHAR(120) NULL DEFAULT NULL;

-- Description: Aggiunge supporto avatar (foto caricata o icona preset) a utenti e animali domestici

ALTER TABLE users ADD COLUMN avatar_type VARCHAR(16) NOT NULL DEFAULT 'initials';
ALTER TABLE users ADD COLUMN avatar_value VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE users ADD COLUMN avatar_color VARCHAR(16) NULL DEFAULT NULL;

ALTER TABLE pets ADD COLUMN avatar_type VARCHAR(16) NOT NULL DEFAULT 'preset';
ALTER TABLE pets ADD COLUMN avatar_value VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE pets ADD COLUMN avatar_color VARCHAR(16) NULL DEFAULT NULL;

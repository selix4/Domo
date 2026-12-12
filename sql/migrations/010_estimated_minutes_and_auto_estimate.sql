-- Description: Campo durata stimata (estimated_minutes) e flag auto-aggiornamento da media timer (auto_estimate_from_timer) su cleaning_tasks, maintenance_items e garden_tasks

ALTER TABLE cleaning_tasks ADD COLUMN estimated_minutes INTEGER NULL DEFAULT NULL;
ALTER TABLE cleaning_tasks ADD COLUMN auto_estimate_from_timer TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE maintenance_items ADD COLUMN estimated_minutes INTEGER NULL DEFAULT NULL;
ALTER TABLE maintenance_items ADD COLUMN auto_estimate_from_timer TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE garden_tasks ADD COLUMN estimated_minutes INTEGER NULL DEFAULT NULL;
ALTER TABLE garden_tasks ADD COLUMN auto_estimate_from_timer TINYINT(1) NOT NULL DEFAULT 1;

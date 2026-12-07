-- Description: Aggiunge tipi attivita domestiche (household_task_type), stanza opzionale e orario programmato (due_time)

ALTER TABLE cleaning_tasks ADD COLUMN task_type VARCHAR(80) NOT NULL DEFAULT 'Pulizia stanza';
ALTER TABLE cleaning_tasks ADD COLUMN due_time VARCHAR(5) NULL DEFAULT NULL;
ALTER TABLE maintenance_items ADD COLUMN due_time VARCHAR(5) NULL DEFAULT NULL;
ALTER TABLE garden_tasks ADD COLUMN due_time VARCHAR(5) NULL DEFAULT NULL;

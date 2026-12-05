-- Description: Aggiunge colonna is_demo (0/1) alle tabelle operative per gestione sicura dei dati demo

ALTER TABLE products ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE pantry_items ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE shopping_items ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE cleaning_tasks ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE maintenance_items ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE pets ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE pet_care_schedules ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE garden_tasks ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE operational_history ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0;

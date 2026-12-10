-- Description: Separazione Serie/Occorrenze ricorrenti (task_occurrences, condizioni di fine) e preferenze Timer Smart Countdown

CREATE TABLE IF NOT EXISTS task_occurrences (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    domain VARCHAR(24) NOT NULL,
    series_id INTEGER NOT NULL,
    occurrence_index INTEGER NOT NULL DEFAULT 1,
    due_date DATE NOT NULL,
    due_time VARCHAR(5) NULL DEFAULT NULL,
    original_due_date DATE NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    is_exception TINYINT(1) NOT NULL DEFAULT 0,
    override_title VARCHAR(191) NULL DEFAULT NULL,
    override_room VARCHAR(120) NULL DEFAULT NULL,
    override_duration SMALLINT NULL DEFAULT NULL,
    completed_at DATETIME NULL DEFAULT NULL,
    completed_by INTEGER NULL DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE (domain, series_id, original_due_date)
);

CREATE INDEX IF NOT EXISTS idx_task_occ_range ON task_occurrences (domain, status, due_date);
CREATE INDEX IF NOT EXISTS idx_task_occ_series ON task_occurrences (domain, series_id, due_date);

ALTER TABLE cleaning_tasks ADD COLUMN recurrence_end_mode VARCHAR(20) NOT NULL DEFAULT 'never';
ALTER TABLE cleaning_tasks ADD COLUMN end_after_count INTEGER NULL DEFAULT NULL;
ALTER TABLE cleaning_tasks ADD COLUMN end_until_date DATE NULL DEFAULT NULL;

ALTER TABLE maintenance_items ADD COLUMN recurrence_end_mode VARCHAR(20) NOT NULL DEFAULT 'never';
ALTER TABLE maintenance_items ADD COLUMN end_after_count INTEGER NULL DEFAULT NULL;
ALTER TABLE maintenance_items ADD COLUMN end_until_date DATE NULL DEFAULT NULL;

ALTER TABLE garden_tasks ADD COLUMN recurrence_end_mode VARCHAR(20) NOT NULL DEFAULT 'never';
ALTER TABLE garden_tasks ADD COLUMN end_after_count INTEGER NULL DEFAULT NULL;
ALTER TABLE garden_tasks ADD COLUMN end_until_date DATE NULL DEFAULT NULL;

ALTER TABLE pet_care_schedules ADD COLUMN recurrence_end_mode VARCHAR(20) NOT NULL DEFAULT 'never';
ALTER TABLE pet_care_schedules ADD COLUMN end_after_count INTEGER NULL DEFAULT NULL;
ALTER TABLE pet_care_schedules ADD COLUMN end_until_date DATE NULL DEFAULT NULL;

ALTER TABLE active_timers ADD COLUMN countdown_mode VARCHAR(20) NOT NULL DEFAULT 'last';
ALTER TABLE active_timers ADD COLUMN target_seconds INTEGER NULL DEFAULT NULL;
ALTER TABLE active_timers ADD COLUMN alert_on_zero TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE users ADD COLUMN timer_countdown_ref VARCHAR(16) NOT NULL DEFAULT 'last';
ALTER TABLE users ADD COLUMN timer_alert_on_zero TINYINT(1) NOT NULL DEFAULT 0;

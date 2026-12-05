-- Description: Crea tabelle login_attempts (anti-brute-force) e schema_migrations
CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTO_INCREMENT,
    ip_address VARCHAR(45) NOT NULL,
    username_attempted VARCHAR(191) NOT NULL,
    attempted_at DATETIME NOT NULL,
    is_success TINYINT(1) NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(80) NOT NULL PRIMARY KEY,
    description VARCHAR(255) NOT NULL,
    applied_at DATETIME NOT NULL
);

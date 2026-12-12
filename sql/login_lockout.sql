-- Persistent login lockout storage.
-- The auth endpoint creates this table automatically when permitted; run this
-- migration manually if the runtime database account cannot create tables.
CREATE TABLE IF NOT EXISTS auth_login_attempts (
    identifier_hash CHAR(64) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    locked_until DATETIME DEFAULT NULL,
    PRIMARY KEY (identifier_hash, ip_hash),
    KEY idx_auth_login_locked_until (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

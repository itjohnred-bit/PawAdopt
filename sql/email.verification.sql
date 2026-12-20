

ALTER TABLE users
    ADD COLUMN email_verified_at DATETIME NULL DEFAULT NULL AFTER is_active;

-- Accounts created before this feature stay usable:
UPDATE users SET email_verified_at = created_at WHERE email_verified_at IS NULL;

CREATE TABLE IF NOT EXISTS email_verification_otps (
    verify_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    email VARCHAR(255) NOT NULL,
    otp_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    request_ip VARCHAR(64) NULL,
    INDEX idx_ev_email (email),
    INDEX idx_ev_user (user_id),
    INDEX idx_ev_expiry (expires_at),
    INDEX idx_ev_request_ip (request_ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

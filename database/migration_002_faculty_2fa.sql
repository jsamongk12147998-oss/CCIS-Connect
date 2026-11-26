-- CCIS Connect migration 002: faculty Google Authenticator (TOTP) 2FA + payment webhook idempotency.
-- Idempotent: safe to run more than once. MySQL 5.7+/8 and MariaDB. NO existing data is dropped or rewritten,
-- except that FACULTY "remember me" tokens are revoked (they could otherwise skip the second factor).
-- Requires migration_001 (login_attempts table is reused for TOTP throttling).
-- Run:  mysql -u root -p ccis_connect < database/migration_002_faculty_2fa.sql
USE ccis_connect;

-- One TOTP enrollment per faculty user. secret_encrypted is libsodium ciphertext (key = APP_KEY), never plaintext.
-- enabled/verified stay 0 until the user proves possession by entering a real code from their authenticator app.
-- last_used_step = the last accepted 30-second time step (blocks replay of an already-used code).
CREATE TABLE IF NOT EXISTS faculty_totp (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    secret_encrypted VARCHAR(255) NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    verified TINYINT(1) NOT NULL DEFAULT 0,
    last_used_step BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    last_used_at DATETIME NULL,
    UNIQUE KEY uq_totp_user (user_id),
    KEY idx_totp_state (enabled, verified),
    CONSTRAINT fk_totp_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Single-use recovery codes. Only a keyed HMAC-SHA256 hash is stored; plaintext is shown once at creation.
CREATE TABLE IF NOT EXISTS faculty_backup_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    code_hash CHAR(64) NOT NULL,
    used_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_backup_lookup (user_id, code_hash),
    KEY idx_backup_unused (user_id, used_at),
    CONSTRAINT fk_backup_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- PayMongo webhook deliveries already handled (event id is unique => duplicate deliveries are no-ops).
CREATE TABLE IF NOT EXISTS webhook_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_id VARCHAR(80) NOT NULL,
    event_type VARCHAR(80) NOT NULL,
    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at DATETIME NULL,
    UNIQUE KEY uq_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Faculty can no longer use persistent logins: revoke any that already exist.
DELETE FROM remember_tokens WHERE user_id IN (SELECT id FROM users WHERE role = 'faculty');

-- Existing faculty need no rows here: an unverified row (fresh secret) is created at their next login,
-- and they are sent to /faculty/setup-2fa.php to scan the QR code. Admins never get a row.

-- Password reset by e-mail, and logging out other sessions after a password change.
-- users.password_changed_at: sessions that signed in before this moment are ended.
-- password_resets: one open reset link per account; only the SHA-256 hash of the
--   token is stored, so a database leak does not reveal usable links.
-- login_attempts: new key type 'reset' throttles reset requests per IP and address.
-- DROP CONSTRAINT (not DROP CHECK) works on MySQL 8.0.19+ and on MariaDB.

ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL AFTER password_hash;

CREATE TABLE IF NOT EXISTS password_resets (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id),
    KEY idx_password_resets_expires (expires_at),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE login_attempts DROP CONSTRAINT chk_login_attempts_type;

ALTER TABLE login_attempts ADD CONSTRAINT chk_login_attempts_type
    CHECK (key_type IN ('pair', 'account', 'ip', 'setup', 'reset'));

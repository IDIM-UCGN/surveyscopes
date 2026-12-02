-- Registration by e-mail verification.
-- registration_tokens: one open link per e-mail address; only the SHA-256 hash
--   of the token is stored, so a database leak does not reveal usable links.
--   The token belongs to an address, not to a member: the member row may not
--   exist yet and is looked up again, under lock, when the password is set.
--   display_name is what the person entered on the registration form.
-- login_attempts: new key type 'register' throttles registration requests per
--   IP and per address.
-- DROP CONSTRAINT (not DROP CHECK) works on MySQL 8.0.19+ and on MariaDB.

CREATE TABLE IF NOT EXISTS registration_tokens (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- binary collation, like members.email: one normalised ASCII address matches exactly
    email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    token_hash CHAR(64) NOT NULL,
    display_name VARCHAR(255) NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_registration_tokens_token (token_hash),
    KEY idx_registration_tokens_email (email),
    KEY idx_registration_tokens_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE login_attempts DROP CONSTRAINT chk_login_attempts_type;

ALTER TABLE login_attempts ADD CONSTRAINT chk_login_attempts_type
    CHECK (key_type IN ('pair', 'account', 'ip', 'setup', 'reset', 'register'));

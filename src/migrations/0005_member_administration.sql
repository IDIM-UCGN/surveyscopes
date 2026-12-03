-- Member administration.
-- member_profiles: optional details about a member, at most one row per member.
--   All columns are free text and nullable; nothing is format-checked (not even
--   the ORCID). `notes` is for administrators only and must never be shown to
--   anybody else. A profile is deleted together with its (unclaimed) member.
-- audit_log: who changed what in the member administration. target_id has no
--   foreign key on purpose, so an entry survives the deletion of its target;
--   actor_member_id becomes NULL if the acting admin is ever deleted. `details`
--   holds only member ids and fixed values, never e-mail addresses or free text.

CREATE TABLE IF NOT EXISTS member_profiles (
    member_id INT UNSIGNED NOT NULL,
    affiliation VARCHAR(255) NULL,
    department VARCHAR(255) NULL,
    title VARCHAR(255) NULL,
    occupation VARCHAR(255) NULL,
    city VARCHAR(255) NULL,
    country VARCHAR(255) NULL,
    orcid VARCHAR(255) NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (member_id),
    CONSTRAINT fk_member_profiles_member FOREIGN KEY (member_id)
        REFERENCES members (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_member_id INT UNSIGNED NULL,
    action VARCHAR(50) NOT NULL,
    target_type VARCHAR(30) NOT NULL,
    target_id INT UNSIGNED NULL,
    details JSON NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_log_target (target_type, target_id),
    KEY idx_audit_log_actor (actor_member_id),
    KEY idx_audit_log_created (created_at),
    CONSTRAINT fk_audit_log_actor FOREIGN KEY (actor_member_id)
        REFERENCES members (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

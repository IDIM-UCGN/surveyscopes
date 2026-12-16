-- Surveys only for invited members.
--
-- surveys.invited_only: an identified survey can be limited to the members on its invitation list;
--   the CHECK keeps it off for anonymous surveys. Added in one ALTER with its CHECK, so a repeated
--   run skips the whole statement (duplicate column, 1060).
-- survey_invitations: which members are invited to which survey. A signed-in user may answer an
--   invited-only survey if their address belongs to an invited member (membership by address, as
--   everywhere since 0008). Deleting a survey or a member removes its invitations; invited_by is
--   kept as a record and becomes NULL if that member is deleted.
-- Plain statements only (no conditional SQL, no information_schema): see 0008.

ALTER TABLE surveys
    ADD COLUMN invited_only TINYINT(1) NOT NULL DEFAULT 0 AFTER is_public,
    ADD CONSTRAINT chk_surveys_invited_only CHECK (invited_only IN (0, 1) AND (invited_only = 0 OR answer_mode = 'identified'));

CREATE TABLE IF NOT EXISTS survey_invitations (
    survey_id INT UNSIGNED NOT NULL,
    member_id INT UNSIGNED NOT NULL,
    invited_by INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (survey_id, member_id),
    KEY idx_survey_invitations_member (member_id),
    KEY idx_survey_invitations_invited_by (invited_by),
    CONSTRAINT fk_survey_invitations_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_invitations_member FOREIGN KEY (member_id)
        REFERENCES members (id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_invitations_invited_by FOREIGN KEY (invited_by)
        REFERENCES members (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

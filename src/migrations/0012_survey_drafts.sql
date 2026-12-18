-- Drafts of a paged survey (a survey with rules is answered page by page).
--
-- survey_drafts: the answers given so far by one respondent, between the pages. The respondent holds a random
--   token in the address of each page (?d=...); only its SHA-256 hash is stored here. A draft belongs to one
--   survey and, for an identified survey, to one user (user_id NULL for an anonymous respondent, who has no
--   cookie and no session). answers is JSON: {"<question id>": "<text>" | ["<option key>", ...]}, only answers
--   that passed validation. A draft is deleted when its answers are submitted; one that was not touched for
--   12 hours expires and is purged. Deleting the survey or the user removes their drafts.
--
-- One CREATE TABLE IF NOT EXISTS with its keys, repeatable after a half-applied run (see 0011).

CREATE TABLE IF NOT EXISTS survey_drafts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    answers MEDIUMTEXT NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_survey_drafts_token (token_hash),
    KEY idx_survey_drafts_survey (survey_id),
    KEY idx_survey_drafts_user (user_id),
    KEY idx_survey_drafts_expires (expires_at),
    CONSTRAINT fk_survey_drafts_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_drafts_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Survey pages, more question types, choice options.
--
-- survey_pages / survey_page_translations: a survey is a list of pages, each a list of questions. Every
--   survey has at least one page. Pages are only a grouping for now (the public form shows them one
--   below the other, under their title); walking a survey page by page comes in a later change.
--   import_key is a stable key for the import tool (NULL for pages made by hand).
-- questions.page_id: the page a question is on. Existing questions go onto one default page of their
--   survey, so a survey without pages looks and works exactly as before. A page deletes its questions
--   with it (ON DELETE CASCADE, so deleting a whole survey cannot trip over the order of the cascade);
--   a question with answers still cannot be deleted (answers.question_id is RESTRICT).
-- questions.type: widened to text, email, integer, single_choice, multiselect. DROP CONSTRAINT (not
--   DROP CHECK) works on MySQL 8.0.19+ and on MariaDB.
-- question_options / option_translations: the choices of a single_choice or multiselect question.
--   value_key is a short machine key (a-z, 0-9, _ and -), unique per question, stored in the answer;
--   it never changes once the option exists, only its label per language does.
-- answer_options: which options an answer chose (single_choice: one row, multiselect: one per choice).
--   answers.value keeps the answer as text (the key, or a JSON array of keys for multiselect); this
--   table is the same information as foreign keys, so an option that has been chosen cannot be
--   deleted (ON DELETE RESTRICT) and "who chose X" is an indexed lookup. Both are written in one
--   transaction by Responses::submit().
--
-- Every statement is plain and can be repeated after a half-applied run (see 0008): the column, its
-- key and its foreign key are added in ONE statement, so a repeat is skipped as a whole by the
-- duplicate-column error (MariaDB reports a repeated foreign key as a generic error 1005).

CREATE TABLE IF NOT EXISTS survey_pages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    import_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_survey_pages_order (survey_id, position),
    UNIQUE KEY uq_survey_pages_import_key (survey_id, import_key),
    CONSTRAINT fk_survey_pages_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_page_translations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    page_id INT UNSIGNED NOT NULL,
    locale VARCHAR(10) NOT NULL,
    title VARCHAR(250) NOT NULL,
    intro TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_survey_page_translations (page_id, locale),
    CONSTRAINT fk_survey_page_translations_page FOREIGN KEY (page_id)
        REFERENCES survey_pages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One default page for every survey that has none (surveys without questions too).
INSERT INTO survey_pages (survey_id, position, created_at, updated_at)
    SELECT s.id, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM surveys s
    WHERE NOT EXISTS (SELECT 1 FROM survey_pages p WHERE p.survey_id = s.id);

ALTER TABLE questions
    ADD COLUMN page_id INT UNSIGNED NULL AFTER survey_id,
    ADD KEY idx_questions_page (page_id, position),
    ADD CONSTRAINT fk_questions_page FOREIGN KEY (page_id) REFERENCES survey_pages (id) ON DELETE CASCADE;

UPDATE questions q
    SET q.page_id = (SELECT MIN(p.id) FROM survey_pages p WHERE p.survey_id = q.survey_id)
    WHERE q.page_id IS NULL;

ALTER TABLE questions MODIFY page_id INT UNSIGNED NOT NULL;

ALTER TABLE questions DROP CONSTRAINT chk_questions_type;

ALTER TABLE questions ADD CONSTRAINT chk_questions_type
    CHECK (type IN ('text', 'email', 'integer', 'single_choice', 'multiselect'));

CREATE TABLE IF NOT EXISTS question_options (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id INT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    value_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_question_options_key (question_id, value_key),
    KEY idx_question_options_order (question_id, position),
    CONSTRAINT fk_question_options_question FOREIGN KEY (question_id)
        REFERENCES questions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS option_translations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    option_id INT UNSIGNED NOT NULL,
    locale VARCHAR(10) NOT NULL,
    label VARCHAR(500) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_option_translations (option_id, locale),
    CONSTRAINT fk_option_translations_option FOREIGN KEY (option_id)
        REFERENCES question_options (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS answer_options (
    answer_id BIGINT UNSIGNED NOT NULL,
    option_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (answer_id, option_id),
    KEY idx_answer_options_option (option_id),
    CONSTRAINT fk_answer_options_answer FOREIGN KEY (answer_id)
        REFERENCES answers (id) ON DELETE CASCADE,
    CONSTRAINT fk_answer_options_option FOREIGN KEY (option_id)
        REFERENCES question_options (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

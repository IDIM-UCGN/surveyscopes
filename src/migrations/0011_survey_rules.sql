-- Rules: which question groups (pages) and questions a respondent sees, from earlier answers.
--
-- survey_rules: one condition per row. A rule is about exactly one target, a page (a "question group") or
--   a question (CHECK chk_survey_rules_target). Rules of one target that share a group_no must all hold
--   (AND); the target is shown if any group_no is satisfied (OR); a target without rules is always shown.
--   source_question_id is the question whose answer is looked at; operator and value say what must be true:
--     equals, not_equals          single_choice (value = the option key), integer (value = a whole number)
--     includes, not_includes      multiselect (value = an option key)
--     gt, gte, lt, lte            integer (value = a whole number; compared as numbers, never as text)
--     answered, not_answered      any type; no value (the CHECK makes the value NULL exactly for these two)
--   value has the type of question_options.value_key, so an option key fits and an integer (at most 16
--   characters) fits.
--   "The source is on an earlier page than the target" cannot be written as a CHECK (it compares rows of other
--   tables and depends on the order of the pages), and a trigger needs a privilege that shared hosting often
--   does not give; it is checked in one place in PHP (SurveyRules, on every write and after every change of the
--   layout). See docs/architecture.md.
-- Same survey, in the database: questions and survey_pages get a UNIQUE (survey_id, id), and the three
--   foreign keys of a rule are composite (survey_id, ...). A rule cannot point into another survey.
-- Deleting: a target (page or question) takes its rules with it (ON DELETE CASCADE); a question that is the
--   source of a rule cannot be deleted (ON DELETE RESTRICT, error 1451), the editor says which rules use it;
--   deleting a survey removes everything (checked on MariaDB 10.4 and MySQL 8.4: no order problem).
--
-- Plain statements, repeatable after a half-applied run (see 0008): the two keys are separate ALTERs (a repeat
-- is skipped by the duplicate key error 1061) and the table, with its foreign keys, is one CREATE TABLE IF NOT
-- EXISTS (a foreign key added by a later ALTER would give MariaDB's generic error 1005 on a repeat). The
-- constraint names carry the table name: MySQL wants them unique in the whole schema.

ALTER TABLE questions ADD UNIQUE KEY uq_questions_survey (survey_id, id);

ALTER TABLE survey_pages ADD UNIQUE KEY uq_survey_pages_survey (survey_id, id);

CREATE TABLE IF NOT EXISTS survey_rules (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    target_page_id INT UNSIGNED NULL,
    target_question_id INT UNSIGNED NULL,
    group_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
    source_question_id INT UNSIGNED NOT NULL,
    operator VARCHAR(12) CHARACTER SET ascii NOT NULL,
    value VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
    position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_survey_rules_survey (survey_id, position),
    KEY idx_survey_rules_source (source_question_id),
    KEY idx_survey_rules_target_page (target_page_id),
    KEY idx_survey_rules_target_question (target_question_id),
    CONSTRAINT chk_survey_rules_target CHECK ((target_page_id IS NULL) + (target_question_id IS NULL) = 1),
    CONSTRAINT chk_survey_rules_operator CHECK (operator IN ('equals', 'not_equals', 'includes', 'not_includes', 'answered', 'not_answered', 'gt', 'gte', 'lt', 'lte')),
    CONSTRAINT chk_survey_rules_value CHECK ((operator IN ('answered', 'not_answered')) = (value IS NULL)),
    CONSTRAINT chk_survey_rules_group CHECK (group_no BETWEEN 1 AND 20),
    CONSTRAINT fk_survey_rules_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_rules_target_page FOREIGN KEY (survey_id, target_page_id)
        REFERENCES survey_pages (survey_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_rules_target_question FOREIGN KEY (survey_id, target_question_id)
        REFERENCES questions (survey_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_survey_rules_source FOREIGN KEY (survey_id, source_question_id)
        REFERENCES questions (survey_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

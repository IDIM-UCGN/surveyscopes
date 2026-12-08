-- Surveys, first part: surveys with translations, text questions, responses, answers.
-- Deferred on purpose: survey_members (roles), question_options, option_translations.
--
-- surveys: slug is a long random string made by the application, used for both public
--   and secret links; nobody edits it. answer_mode is 'anonymous' or 'identified'
--   (the creator must choose); it may be changed later. answer_mode_locked_at is set when the
--   first response arrives, as a record of that moment; nothing is gated on it.
--   An identified survey is never public.
-- questions.type: only 'text' for now. To allow more types later, follow 0004:
--   ALTER TABLE questions DROP CONSTRAINT chk_questions_type;
--   ALTER TABLE questions ADD CONSTRAINT chk_questions_type CHECK (type IN ('text', ...));
--   (DROP CONSTRAINT, not DROP CHECK: it works on MySQL 8.0.19+ and on MariaDB.)
-- responses: created_at is a DATE, not a DATETIME (docs/roles-and-invitations.md, decision 4:
--   an exact time of an answer could be matched with server logs); applied to every response.
--   An anonymous response has anon_id and no member_id; an identified one the other way round.
--   Answers are deleted with their response; a question with answers cannot be deleted.
-- answers.value is TEXT: free text now, room for an option id or JSON later.
-- login_attempts: new key type 'survey' throttles anonymous submissions per client address.

CREATE TABLE IF NOT EXISTS surveys (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    default_locale VARCHAR(10) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'draft',
    answer_mode VARCHAR(10) NOT NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0,
    answer_mode_locked_at DATETIME NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_surveys_slug (slug),
    KEY idx_surveys_listing (status, is_public),
    KEY idx_surveys_created_by (created_by),
    CONSTRAINT chk_surveys_status CHECK (status IN ('draft', 'open', 'closed')),
    CONSTRAINT chk_surveys_answer_mode CHECK (answer_mode IN ('anonymous', 'identified')),
    CONSTRAINT chk_surveys_is_public CHECK (is_public IN (0, 1)),
    CONSTRAINT chk_surveys_identified_not_public CHECK (answer_mode = 'anonymous' OR is_public = 0),
    CONSTRAINT fk_surveys_created_by FOREIGN KEY (created_by)
        REFERENCES members (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_translations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    locale VARCHAR(10) NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_survey_translations (survey_id, locale),
    CONSTRAINT fk_survey_translations_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS questions (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    type VARCHAR(20) NOT NULL DEFAULT 'text',
    required TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_questions_order (survey_id, position),
    CONSTRAINT chk_questions_type CHECK (type IN ('text')),
    CONSTRAINT chk_questions_required CHECK (required IN (0, 1)),
    CONSTRAINT fk_questions_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS question_translations (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id INT UNSIGNED NOT NULL,
    locale VARCHAR(10) NOT NULL,
    prompt VARCHAR(1000) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_question_translations (question_id, locale),
    CONSTRAINT fk_question_translations_question FOREIGN KEY (question_id)
        REFERENCES questions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS responses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    survey_id INT UNSIGNED NOT NULL,
    anon_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    member_id INT UNSIGNED NULL,
    locale VARCHAR(10) NOT NULL,
    status VARCHAR(10) NOT NULL DEFAULT 'submitted',
    created_at DATE NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_responses_anon (anon_id),
    UNIQUE KEY uq_responses_member (survey_id, member_id),
    KEY idx_responses_survey (survey_id),
    KEY idx_responses_member (member_id),
    CONSTRAINT chk_responses_status CHECK (status IN ('draft', 'submitted')),
    CONSTRAINT chk_responses_one_identity CHECK (anon_id IS NULL OR member_id IS NULL),
    CONSTRAINT fk_responses_survey FOREIGN KEY (survey_id)
        REFERENCES surveys (id) ON DELETE CASCADE,
    CONSTRAINT fk_responses_member FOREIGN KEY (member_id)
        REFERENCES members (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS answers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    response_id BIGINT UNSIGNED NOT NULL,
    question_id INT UNSIGNED NOT NULL,
    value TEXT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_answers (response_id, question_id),
    KEY idx_answers_question (question_id),
    CONSTRAINT fk_answers_response FOREIGN KEY (response_id)
        REFERENCES responses (id) ON DELETE CASCADE,
    CONSTRAINT fk_answers_question FOREIGN KEY (question_id)
        REFERENCES questions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE login_attempts DROP CONSTRAINT chk_login_attempts_type;

ALTER TABLE login_attempts ADD CONSTRAINT chk_login_attempts_type
    CHECK (key_type IN ('pair', 'account', 'ip', 'setup', 'reset', 'register', 'survey'));

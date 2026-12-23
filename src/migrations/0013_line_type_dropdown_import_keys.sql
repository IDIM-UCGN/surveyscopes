-- A single-line text question, "show as dropdown" for single choice, and import keys for questions.
--
-- questions.type: widened by 'line' (one line of text, stored exactly as typed: no number parsing, so an
--   identifier such as a postcode keeps its leading zeros). DROP CONSTRAINT / ADD CONSTRAINT as in 0009; both
--   statements are repeatable (the runner skips "constraint not found" / "duplicate constraint").
-- questions.as_dropdown: presentation only. A single_choice question with many options is shown as a <select>
--   instead of a list of radio buttons. It changes nothing about storage, validation or conditions, so it is
--   not covered by the "question with answers is locked" rule. Only a single_choice question may set it.
-- questions.import_key: a stable key for the import tool (NULL for questions made by hand), unique per survey,
--   as survey_pages.import_key. It is the only place the id of the source variable can be kept.

ALTER TABLE questions DROP CONSTRAINT chk_questions_type;

ALTER TABLE questions ADD CONSTRAINT chk_questions_type
    CHECK (type IN ('text', 'email', 'integer', 'single_choice', 'multiselect', 'line'));

ALTER TABLE questions
    ADD COLUMN as_dropdown TINYINT(1) NOT NULL DEFAULT 0 AFTER required,
    ADD COLUMN import_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER as_dropdown,
    ADD UNIQUE KEY uq_questions_import_key (survey_id, import_key),
    ADD CONSTRAINT chk_questions_as_dropdown CHECK (as_dropdown IN (0, 1) AND (as_dropdown = 0 OR type = 'single_choice'));

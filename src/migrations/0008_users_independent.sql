-- Users become independent of members.
--
-- Until now every users row belonged to one members row (users.member_id). From now on a users
-- row is a sign-in identity of its own: it has an e-mail address and a name. Whether somebody
-- is a member is never stored: it is found by comparing users.email with members.email on every
-- request (both columns are normalised lowercase ASCII, binary collation).
--
-- users: add email and name, fill them from the linked member. users.member_id is no longer
--   read or written; it stays as an unused, nullable column without key or foreign key (like
--   members.claimed_at and registration_tokens.used_at) and goes in a later clean-up migration.
--   Keeping it means the back-fill below stays valid however often this file runs.
-- responses: add user_id (a signed-in person who is not a member answered an identified survey).
--   A response has exactly one of anon_id (anonymous), member_id (a member answered) or user_id.
--   user_id is ON DELETE RESTRICT: a user with a response can never be deleted, which backs the
--   rule that unused basic users are deleted after two hours (Users::purgeUnusedBefore()).
--
-- No conditional SQL and no information_schema queries: MariaDB 10.11 crashed on
-- "SET @x = IF((SELECT COUNT(*) FROM information_schema...) ...)" and on the SELECT ... INTO
-- variant. Every statement is plain and can be repeated after a half-applied run (MySQL cannot
-- roll back DDL; the runner skips "already applied" errors such as a duplicate column or key).

ALTER TABLE users
    ADD COLUMN email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER id,
    ADD COLUMN name VARCHAR(255) NULL AFTER email;

UPDATE users u JOIN members m ON m.id = u.member_id
SET u.email = m.email, u.name = m.display_name
WHERE u.email IS NULL;

ALTER TABLE users MODIFY email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;

ALTER TABLE users ADD UNIQUE KEY uq_users_email (email);

ALTER TABLE users DROP FOREIGN KEY fk_users_member;

ALTER TABLE users DROP INDEX uq_users_member;

ALTER TABLE users MODIFY member_id INT UNSIGNED NULL;

-- One statement: on a repeated run the duplicate column (1060) skips it as a whole, so the
-- foreign key is never added twice (MariaDB reports that as a generic error 1005).
ALTER TABLE responses
    ADD COLUMN user_id INT UNSIGNED NULL AFTER member_id,
    ADD KEY idx_responses_user (user_id),
    ADD UNIQUE KEY uq_responses_user (survey_id, user_id),
    ADD CONSTRAINT fk_responses_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT;

ALTER TABLE responses DROP CONSTRAINT chk_responses_one_identity;

ALTER TABLE responses ADD CONSTRAINT chk_responses_one_identity
    CHECK ((anon_id IS NOT NULL) + (member_id IS NOT NULL) + (user_id IS NOT NULL) = 1);

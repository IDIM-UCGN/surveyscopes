-- Users become independent of members.
--
-- Until now every users row belonged to one members row (users.member_id). From now on a users
-- row is a sign-in identity of its own: it has an e-mail address and a name. Whether somebody
-- is a member is never stored: it is found by comparing users.email with members.email on every
-- request (both columns are normalised lowercase ASCII, binary collation).
--
-- users: add email and name, fill them from the linked member, drop member_id.
-- responses: add user_id (a signed-in person who is not a member answered an identified survey).
--   A response has exactly one of anon_id (anonymous), member_id (a member answered) or user_id.
--   user_id is ON DELETE RESTRICT: a user with a response can never be deleted, which backs the
--   rule that unused basic users are deleted after two days (Users::purgeUnusedBefore()).
--
-- Written to be repeatable after a half-applied run (MySQL cannot roll back DDL; the runner skips
-- "already applied" errors). The back-fill is the one statement that needs member_id, so it is
-- prepared only while that column still exists.

ALTER TABLE users
    ADD COLUMN email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL AFTER id,
    ADD COLUMN name VARCHAR(255) NULL AFTER email;

SET @ss_backfill = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'member_id') > 0, 'UPDATE users u JOIN members m ON m.id = u.member_id SET u.email = m.email, u.name = m.display_name WHERE u.email IS NULL', 'DO 0');

PREPARE ss_backfill FROM @ss_backfill;

EXECUTE ss_backfill;

DEALLOCATE PREPARE ss_backfill;

ALTER TABLE users MODIFY email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;

ALTER TABLE users ADD UNIQUE KEY uq_users_email (email);

ALTER TABLE users DROP FOREIGN KEY fk_users_member;

ALTER TABLE users DROP INDEX uq_users_member;

ALTER TABLE users DROP COLUMN member_id;

ALTER TABLE responses ADD COLUMN user_id INT UNSIGNED NULL AFTER member_id;

ALTER TABLE responses ADD KEY idx_responses_user (user_id);

ALTER TABLE responses ADD UNIQUE KEY uq_responses_user (survey_id, user_id);

-- MariaDB reports a repeated ADD CONSTRAINT for a foreign key as a generic error 1005, which the
-- runner does not treat as "already applied", so the statement is guarded instead.
SET @ss_fk = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME = 'responses' AND CONSTRAINT_NAME = 'fk_responses_user') > 0,
    'DO 0',
    'ALTER TABLE responses ADD CONSTRAINT fk_responses_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT');

PREPARE ss_fk FROM @ss_fk;

EXECUTE ss_fk;

DEALLOCATE PREPARE ss_fk;

ALTER TABLE responses DROP CONSTRAINT chk_responses_one_identity;

ALTER TABLE responses ADD CONSTRAINT chk_responses_one_identity
    CHECK ((anon_id IS NOT NULL) + (member_id IS NOT NULL) + (user_id IS NOT NULL) = 1);

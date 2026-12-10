-- member_profiles.title becomes a short list: empty, or one of the academic titles below.
-- The titles are used as written in every language (MemberProfiles::TITLES has the same list).
--
-- Rows from before this migration may hold other free text. Nothing is thrown away: such a
-- title is moved to the end of the administrator-only notes ("Former title: ...") and the
-- title is cleared, so an administrator can pick the right entry from the list.
--
-- COLLATE utf8mb4_bin: the column is case- and accent-insensitive; the list is not.
-- To allow more titles later, follow 0004 (DROP CONSTRAINT, not DROP CHECK: it works on
-- MySQL 8.0.19+ and on MariaDB):
--   ALTER TABLE member_profiles DROP CONSTRAINT chk_member_profiles_title;
--   ALTER TABLE member_profiles ADD CONSTRAINT chk_member_profiles_title CHECK (...);
-- The migration runner skips statements that are already applied, so a half-applied run can be repeated.

UPDATE member_profiles
SET notes = CASE
        WHEN notes IS NULL OR notes = '' THEN CONCAT('Former title: ', title)
        ELSE CONCAT(notes, CHAR(10), 'Former title: ', title)
    END,
    title = NULL
WHERE title IS NOT NULL
  AND title COLLATE utf8mb4_bin NOT IN ('', 'Prof. Dr. med.', 'Prof. Dr.', 'Prof.', 'PD Dr. med.', 'PD Dr.', 'Dr. med.', 'Dr.', 'Dipl.-Ing.', 'M.Sc.', 'B.Sc.');

ALTER TABLE member_profiles ADD CONSTRAINT chk_member_profiles_title
    CHECK (title IS NULL OR title COLLATE utf8mb4_bin IN ('', 'Prof. Dr. med.', 'Prof. Dr.', 'Prof.', 'PD Dr. med.', 'PD Dr.', 'Dr. med.', 'Dr.', 'Dipl.-Ing.', 'M.Sc.', 'B.Sc.'));

<?php

declare(strict_types=1);

/**
 * Optional details about a member (one row per member, see migration 0005).
 * All fields are free text except the title, which is one of TITLES (or empty). Nothing
 * else is checked for format (not even the ORCID); only length and encoding are limited so
 * the data fits and is clean.
 *
 * NOTES ARE FOR ADMINISTRATORS ONLY. Whoever builds a view for editors or
 * members, an export or an API on top of this must not include `notes`:
 * assemble such data with withoutNotes() or from PUBLIC_FIELDS, never from
 * find() as it is.
 */
final class MemberProfiles
{
    /** The single-line fields, in display order. */
    public const LINE_FIELDS = ['affiliation', 'department', 'title', 'occupation', 'city', 'country', 'orcid'];

    /** Every field of the table (the allowlist for upsert() and for the audit log). */
    public const FIELDS = ['affiliation', 'department', 'title', 'occupation', 'city', 'country', 'orcid', 'notes'];

    /** What may be shown beyond administrators: everything except notes. */
    public const PUBLIC_FIELDS = self::LINE_FIELDS;

    /**
     * The values the title can take (besides empty). Used as written in every language; the
     * same list is in the CHECK of migration 0007 (change both together).
     */
    public const TITLES = ['Prof. Dr. med.', 'Prof. Dr.', 'Prof.', 'PD Dr. med.', 'PD Dr.', 'Dr. med.', 'Dr.', 'Dipl.-Ing.', 'M.Sc.', 'B.Sc.'];

    /** Characters; the columns are VARCHAR(255). */
    public const LINE_MAX = 255;

    /** Characters; notes is TEXT (65535 bytes), this leaves room for multi-byte text. */
    public const NOTES_MAX = 5000;

    /** The profile ['affiliation' => ?string, ..., 'notes' => ?string], or null if the member has none. */
    public static function find(int $memberId): ?array
    {
        $stmt = db()->prepare('SELECT ' . implode(', ', self::FIELDS) . ' FROM member_profiles WHERE member_id = ?');
        $stmt->execute([$memberId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $profile = [];
        foreach (self::FIELDS as $field) {
            $profile[$field] = $row[$field] === null ? null : (string) $row[$field];
        }
        return $profile;
    }

    /**
     * The profile without the administrator-only notes. Use this (or
     * PUBLIC_FIELDS) wherever profile data leaves the admin pages.
     */
    public static function withoutNotes(array $profile): array
    {
        return array_intersect_key($profile, array_flip(self::PUBLIC_FIELDS));
    }

    /**
     * A field value as stored: null if empty. Single-line fields lose control
     * characters and extra white space; notes keep line breaks. Throws
     * InvalidArgumentException for invalid UTF-8, a value that is too long, or a title that is not in TITLES.
     */
    public static function clean(string $field, ?string $value): ?string
    {
        if (!in_array($field, self::FIELDS, true)) {
            throw new InvalidArgumentException('Unknown profile field: ' . $field);
        }
        if ($value === null) {
            return null;
        }
        if ($field !== 'notes') {
            $value = Members::cleanDisplayName($value); // same cleaning, at most 255 characters
            if ($field === 'title' && $value !== null && !in_array($value, self::TITLES, true)) {
                throw new InvalidArgumentException('Unknown title.');
            }
            return $value;
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid text (not UTF-8).');
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = trim((string) preg_replace('/[^\P{C}\n]+/u', ' ', $value));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value, 'UTF-8') > self::NOTES_MAX) {
            throw new InvalidArgumentException('Notes too long (at most ' . self::NOTES_MAX . ' characters).');
        }
        return $value;
    }

    /**
     * Create or update the profile. $fields maps field names to values; names
     * outside FIELDS are ignored, fields that are not given keep their value
     * (a new profile starts empty). Values are cleaned with clean().
     */
    public static function upsert(int $memberId, array $fields): void
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $fields)) {
                $values[$field] = self::clean($field, $fields[$field] === null ? null : (string) $fields[$field]);
            }
        }
        $now = db_now();
        db()->prepare('INSERT IGNORE INTO member_profiles (member_id, created_at, updated_at) VALUES (?, ?, ?)')
            ->execute([$memberId, $now, $now]);
        if ($values === []) {
            return;
        }
        $set = implode(', ', array_map(static fn (string $f): string => $f . ' = ?', array_keys($values)));
        db()->prepare('UPDATE member_profiles SET ' . $set . ', updated_at = ? WHERE member_id = ?')
            ->execute([...array_values($values), $now, $memberId]);
    }
}

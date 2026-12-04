<?php

declare(strict_types=1);

/** Thrown when a change would leave no active admin who can log in. */
final class LastAdminException extends RuntimeException
{
}

/**
 * Members: the person record (e-mail, admin flag, status). A member may
 * exist before the person has an account; credentials live in `users`.
 * The admin flag and status are read from here on every request.
 */
final class Members
{
    public const STATUSES = ['active', 'disabled'];

    /** Characters; the column is VARCHAR(255). */
    public const DISPLAY_NAME_MAX = 255;

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * Normalised address if it is a valid ASCII e-mail address (no
     * internationalised local parts or domains), else null.
     */
    public static function validEmail(string $email): ?string
    {
        $normalized = self::normalizeEmail($email);
        return strlen($normalized) <= 254 && filter_var($normalized, FILTER_VALIDATE_EMAIL) !== false
            ? $normalized : null;
    }

    public static function findByEmail(string $email): ?array
    {
        $stmt = db()->prepare('SELECT id, email, display_name, is_admin, create_surveys_allowed, status, created_by, claimed_at
            FROM members WHERE email = ?');
        $stmt->execute([self::normalizeEmail($email)]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    /** Same as findByEmail(), locking the row (or the gap) until the transaction ends. */
    public static function findByEmailForUpdate(string $email): ?array
    {
        self::assertInTransaction();
        $stmt = db()->prepare('SELECT id, email, display_name, is_admin, create_surveys_allowed, status, created_by, claimed_at
            FROM members WHERE email = ? FOR UPDATE');
        $stmt->execute([self::normalizeEmail($email)]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    /** One member by id, with 'has_account' (a users row exists); null if unknown. */
    public static function findById(int $id): ?array
    {
        $stmt = db()->prepare('SELECT m.id, m.email, m.display_name, m.is_admin, m.create_surveys_allowed, m.status,
                m.created_by, m.claimed_at, m.created_at, (u.id IS NOT NULL) AS has_account
            FROM members m LEFT JOIN users u ON u.member_id = m.id WHERE m.id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    public const PER_PAGE = 50;

    /** Admin flag set, active, no account yet. */
    public static function countPendingAdmins(): int
    {
        return (int) db()->query("SELECT COUNT(*) FROM members m LEFT JOIN users u ON u.member_id = m.id
            WHERE m.is_admin = 1 AND m.status = 'active' AND u.id IS NULL")->fetchColumn();
    }

    /** Numbers for the dashboard: members, registered, pending_admins, creators. */
    public static function stats(): array
    {
        $row = db()->query("SELECT COUNT(*) AS members,
                SUM(u.id IS NOT NULL) AS registered,
                SUM(m.is_admin = 1 AND m.status = 'active' AND u.id IS NULL) AS pending_admins,
                SUM(m.create_surveys_allowed = 1 OR m.is_admin = 1) AS creators
            FROM members m LEFT JOIN users u ON u.member_id = m.id")->fetch();
        return array_map(static fn ($v): int => (int) $v, is_array($row) ? $row : []);
    }

    /**
     * One page of members, ordered by e-mail, optionally filtered by a search
     * text (part of the e-mail address or of the name). Rows carry 'has_account'
     * and 'state' (see state()). $page starts at 1.
     */
    public static function listAll(?string $search, int $page, int $perPage = self::PER_PAGE): array
    {
        $perPage = max(1, $perPage);
        $offset = (max(1, $page) - 1) * $perPage;
        [$where, $params] = self::searchClause($search);
        // ints are cast and written into the statement: LIMIT cannot take the strings PDO binds here
        $stmt = db()->prepare('SELECT m.id, m.email, m.display_name, m.is_admin, m.create_surveys_allowed, m.status,
                m.created_by, m.claimed_at, m.created_at, (u.id IS NOT NULL) AS has_account
            FROM members m LEFT JOIN users u ON u.member_id = m.id' . $where
            . ' ORDER BY m.email ASC LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset);
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $row = self::cast($row);
            $row['state'] = self::state($row);
            return $row;
        }, $stmt->fetchAll());
    }

    /** Number of members matching the same search as listAll(). */
    public static function countAll(?string $search): int
    {
        [$where, $params] = self::searchClause($search);
        $stmt = db()->prepare('SELECT COUNT(*) FROM members m' . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** 'disabled', else 'registered' (has an account), else 'not_registered'. */
    public static function state(array $member): string
    {
        if (($member['status'] ?? '') === 'disabled') {
            return 'disabled';
        }
        return ($member['has_account'] ?? false) === true ? 'registered' : 'not_registered';
    }

    /**
     * Delete a member who never got an account (claimed_at is NULL and no
     * users row). Returns false, changing nothing, for anybody else or an
     * unknown id. The profile goes with it; audit entries stay.
     */
    public static function deleteUnclaimed(int $id): bool
    {
        $stmt = db()->prepare('DELETE FROM members WHERE id = ? AND claimed_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM users u WHERE u.member_id = members.id)');
        $stmt->execute([$id]);
        return $stmt->rowCount() === 1;
    }

    /** WHERE clause and parameters for a search text; LIKE wildcards in it are taken literally. */
    private static function searchClause(?string $search): array
    {
        $term = mb_substr(trim((string) $search), 0, 100, 'UTF-8');
        if ($term === '') {
            return ['', []];
        }
        $like = static fn (string $s): string => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        // e-mail addresses are stored lower case in a binary column, names compare case-insensitively
        return [' WHERE (m.email LIKE ? ESCAPE \'!\' OR m.display_name LIKE ? ESCAPE \'!\')',
            [$like(mb_strtolower($term, 'UTF-8')), $like($term)]];
    }

    /**
     * Display name as stored: trimmed, control and invisible formatting
     * characters removed, inner whitespace collapsed; null if empty.
     * Throws on invalid UTF-8 or more than DISPLAY_NAME_MAX characters.
     */
    public static function cleanDisplayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        if (!mb_check_encoding($name, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid display name (not UTF-8).');
        }
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name, 'UTF-8') > self::DISPLAY_NAME_MAX) {
            throw new InvalidArgumentException('Display name too long (at most ' . self::DISPLAY_NAME_MAX . ' characters).');
        }
        return $name;
    }

    /** Create an active member; returns its id. */
    public static function create(
        string $email,
        bool $isAdmin,
        ?int $createdBy,
        ?string $displayName = null,
        bool $createSurveysAllowed = false
    ): int {
        $valid = self::validEmail($email);
        if ($valid === null) {
            throw new InvalidArgumentException('Invalid e-mail address (ASCII only).');
        }
        $name = self::cleanDisplayName($displayName);
        $now = db_now();
        db()->prepare("INSERT INTO members (email, display_name, is_admin, create_surveys_allowed, status,
                created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'active', ?, ?, ?)")
            ->execute([$valid, $name, $isAdmin ? 1 : 0, $createSurveysAllowed ? 1 : 0, $createdBy, $now, $now]);
        return (int) db()->lastInsertId();
    }

    /** Set or clear the display name (see cleanDisplayName()). */
    public static function setDisplayName(int $id, ?string $displayName): void
    {
        db()->prepare('UPDATE members SET display_name = ?, updated_at = ? WHERE id = ?')
            ->execute([self::cleanDisplayName($displayName), db_now(), $id]);
    }

    /**
     * Grant or revoke the permission to create surveys. Like the admin flag,
     * only admins (and setup or the CLI) call this; never from a request field.
     * Admins can always create surveys, whatever this flag says.
     */
    public static function setCreateSurveysAllowed(int $id, bool $allowed): void
    {
        db()->prepare('UPDATE members SET create_surveys_allowed = ?, updated_at = ? WHERE id = ?')
            ->execute([$allowed ? 1 : 0, db_now(), $id]);
    }

    /** Record that the member now has an account (only the first time). */
    public static function markClaimed(int $id): void
    {
        $now = db_now();
        db()->prepare('UPDATE members SET claimed_at = ?, updated_at = ? WHERE id = ? AND claimed_at IS NULL')
            ->execute([$now, $now, $id]);
    }

    /**
     * Grant or revoke the admin flag. Revoking is guarded: it never removes
     * the last active admin who has an account (LastAdminException).
     */
    public static function setAdmin(int $id, bool $isAdmin): void
    {
        $sql = 'UPDATE members SET is_admin = ?, updated_at = ? WHERE id = ?';
        $params = [$isAdmin ? 1 : 0, db_now(), $id];
        if ($isAdmin) {
            db()->prepare($sql)->execute($params);
            return;
        }
        self::guarded($id, $sql, $params);
    }

    /**
     * Enable or disable a member. Disabling is guarded: it never removes
     * the last active admin who has an account (LastAdminException).
     */
    public static function setStatus(int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Unknown status: ' . $status);
        }
        $sql = 'UPDATE members SET status = ?, updated_at = ? WHERE id = ?';
        $params = [$status, db_now(), $id];
        if ($status === 'active') {
            db()->prepare($sql)->execute($params);
            return;
        }
        self::guarded($id, $sql, $params);
    }

    /** Active admins who have an account; with $lock, their rows stay locked until the transaction ends. */
    public static function countActiveAdminsWithAccount(bool $lock = false): int
    {
        if ($lock) {
            self::assertInTransaction();
        }
        $stmt = db()->prepare("SELECT m.id FROM members m JOIN users u ON u.member_id = m.id
            WHERE m.is_admin = 1 AND m.status = 'active'" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute();
        return count($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Run an UPDATE that may take admin power away from member $id.
     * Uses the caller's transaction if one is open, otherwise its own.
     */
    private static function guarded(int $id, string $sql, array $params): void
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $stmt = db()->prepare('SELECT m.id, m.is_admin, m.status, u.id AS user_id
                FROM members m LEFT JOIN users u ON u.member_id = m.id
                WHERE m.id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $target = $stmt->fetch();
            if (is_array($target) && (int) $target['is_admin'] === 1 && $target['status'] === 'active'
                && $target['user_id'] !== null && self::countActiveAdminsWithAccount(true) <= 1) {
                throw new LastAdminException('The last active admin with an account cannot lose admin rights.');
            }
            db()->prepare($sql)->execute($params);
            if ($own) {
                db()->commit();
            }
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    private static function assertInTransaction(): void
    {
        if (!db()->inTransaction()) {
            throw new LogicException('FOR UPDATE needs an open transaction.');
        }
    }

    private static function cast(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['is_admin'] = (int) $row['is_admin'] === 1;
        $row['create_surveys_allowed'] = (int) $row['create_surveys_allowed'] === 1;
        $row['created_by'] = $row['created_by'] === null ? null : (int) $row['created_by'];
        if (array_key_exists('has_account', $row)) {
            $row['has_account'] = (int) $row['has_account'] === 1;
        }
        return $row;
    }
}

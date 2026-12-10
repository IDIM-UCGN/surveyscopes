<?php

declare(strict_types=1);

/**
 * Sign-in identities. A users row has its own e-mail address (normalised, lowercase ASCII,
 * binary collation, unique) and name; it is created after the mailbox was proven (registration)
 * or by an operator (setup, create-admin).
 *
 * Being a member is NOT stored on the row. Every read here finds the member of the same address
 * (members.email = users.email) in the same query, so admin flag, survey permission, status and
 * display name are current on every request and nothing is cached beyond it. A user without a
 * member is a "basic user": no flags, status 'active'.
 */
final class Users
{
    /** Everything a signed-in user needs; the member columns are NULL / defaults for a basic user. */
    private const SELECT = "SELECT u.id, u.email, COALESCE(m.display_name, u.name) AS display_name, m.id AS member_id,
            COALESCE(m.is_admin, 0) AS is_admin, COALESCE(m.create_surveys_allowed, 0) AS create_surveys_allowed,
            COALESCE(m.status, 'active') AS status, u.last_login_at, u.created_at";

    /** Account with its member (if any) and password_hash, or null. */
    public static function findByEmail(string $email): ?array
    {
        $stmt = db()->prepare(self::SELECT . ', u.password_hash
            FROM users u LEFT JOIN members m ON m.email = u.email
            WHERE u.email = ?');
        $stmt->execute([Members::normalizeEmail($email)]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    /** Account without password_hash, or null (unknown, or its member is disabled). */
    public static function findActiveById(int $id): ?array
    {
        $stmt = db()->prepare(self::SELECT . ', u.password_changed_at
            FROM users u LEFT JOIN members m ON m.email = u.email
            WHERE u.id = ? AND (m.id IS NULL OR m.status = \'active\')');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? self::cast($row) : null;
    }

    /** Id of the account of this address, locked until the transaction ends, or null. */
    public static function findIdByEmailForUpdate(string $email): ?int
    {
        if (!db()->inTransaction()) {
            throw new LogicException('FOR UPDATE needs an open transaction.');
        }
        $stmt = db()->prepare('SELECT id FROM users WHERE email = ? FOR UPDATE');
        $stmt->execute([Members::normalizeEmail($email)]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Create the account; returns its id. The address is normalised and must be valid
     * (InvalidArgumentException otherwise), the name is cleaned like a member's display name.
     */
    public static function create(string $email, ?string $name, string $passwordHash): int
    {
        $valid = Members::validEmail($email);
        if ($valid === null) {
            throw new InvalidArgumentException('Invalid e-mail address (ASCII only).');
        }
        $now = db_now();
        db()->prepare('INSERT INTO users (email, name, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$valid, Members::cleanDisplayName($name), $passwordHash, $now, $now]);
        return (int) db()->lastInsertId();
    }

    /**
     * Store a new password (change, reset, recovery). Sets password_changed_at,
     * so sessions that signed in earlier are ended (see current_user()).
     */
    public static function setPassword(int $id, string $passwordHash): void
    {
        $now = db_now();
        db()->prepare('UPDATE users SET password_hash = ?, password_changed_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$passwordHash, $now, $now, $id]);
    }

    /** Same password, new hash (PASSWORD_DEFAULT changed): other sessions stay signed in. */
    public static function rehashPassword(int $id, string $passwordHash): void
    {
        db()->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?')
            ->execute([$passwordHash, db_now(), $id]);
    }

    public static function touchLogin(int $id): void
    {
        $now = db_now();
        db()->prepare('UPDATE users SET last_login_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$now, $now, $id]);
    }

    /** How long an unused basic user stays (days after creation). */
    public const UNUSED_HOURS = 2;

    /**
     * Delete basic users nobody uses: created before $cutoff (UTC 'Y-m-d H:i:s'), no member with
     * the same address, no response that refers to them. One response exempts a user for good,
     * whatever its age. Returns the number of deleted rows.
     *
     * The conditions are part of the DELETE itself. responses.user_id is ON DELETE RESTRICT, so a
     * response that arrives between the check and the delete makes MySQL refuse the delete
     * (error 1451) instead of orphaning it: then the candidates are deleted one by one and the
     * protected ones skipped ($stats['raced'] counts them). Any other error is rethrown.
     *
     * @param array{raced?: int, fallback?: int} $stats (fallback: 1 if the single statement was refused and the row-by-row path ran)
     */
    public static function purgeUnusedBefore(string $cutoff, array &$stats = []): int
    {
        $stats['raced'] = 0;
        $stats['fallback'] = 0;
        $unused = 'created_at < ?
            AND NOT EXISTS (SELECT 1 FROM members m WHERE m.email = users.email)
            AND NOT EXISTS (SELECT 1 FROM responses r WHERE r.user_id = users.id)';
        try {
            $stmt = db()->prepare('DELETE FROM users WHERE ' . $unused);
            $stmt->execute([$cutoff]);
            return $stmt->rowCount();
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1451) {
                throw $e;
            }
            $stats['fallback'] = 1;
        }
        $ids = db()->prepare('SELECT id FROM users WHERE ' . $unused);
        $ids->execute([$cutoff]);
        $deleted = 0;
        $one = db()->prepare('DELETE FROM users WHERE id = ? AND ' . $unused);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $one->execute([(int) $id, $cutoff]);
                $deleted += $one->rowCount();
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) !== 1451) {
                    throw $e;
                }
                $stats['raced']++;
            }
        }
        return $deleted;
    }

    /** purgeUnusedBefore() with the standard age: UNUSED_HOURS hours (maintainer decision, 10.12.2026). */
    public static function purgeUnused(array &$stats = []): int
    {
        return self::purgeUnusedBefore(gmdate('Y-m-d H:i:s', time() - self::UNUSED_HOURS * 3600), $stats);
    }

    private static function cast(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['member_id'] = $row['member_id'] === null ? null : (int) $row['member_id'];
        $row['is_admin'] = (int) $row['is_admin'] === 1;
        $row['create_surveys_allowed'] = (int) $row['create_surveys_allowed'] === 1;
        return $row;
    }
}

<?php

declare(strict_types=1);

/**
 * Password reset links. Only the SHA-256 hash of a token is stored; an
 * account has at most one open link (a new request replaces the old one).
 */
final class PasswordResets
{
    /** Replace any open link of the account by a new one. */
    public static function create(int $userId, string $tokenHash, int $validMinutes): void
    {
        $now = db_now();
        self::deleteForUser($userId);
        db()->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?)')
            ->execute([$userId, $tokenHash, gmdate('Y-m-d H:i:s', time() + $validMinutes * 60), $now, $now]);
    }

    /** The unused, unexpired link with this token hash: ['id', 'user_id'], or null. */
    public static function findValid(string $tokenHash): ?array
    {
        $stmt = db()->prepare('SELECT id, user_id FROM password_resets
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$tokenHash, db_now()]);
        $row = $stmt->fetch();
        return is_array($row) ? ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id']] : null;
    }

    /** Mark a link as used. False if it was used or expired meanwhile (only one request can win). */
    public static function consume(int $id): bool
    {
        $now = db_now();
        $stmt = db()->prepare('UPDATE password_resets SET used_at = ?, updated_at = ?
            WHERE id = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$now, $now, $id, $now]);
        return $stmt->rowCount() === 1;
    }

    public static function deleteForUser(int $userId): void
    {
        db()->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
    }

    /** Delete links that expired or were used more than $hours ago; returns the number of rows. */
    public static function purgeOlderThan(int $hours): int
    {
        $limit = gmdate('Y-m-d H:i:s', time() - $hours * 3600);
        $stmt = db()->prepare('DELETE FROM password_resets WHERE expires_at < ? OR used_at < ?');
        $stmt->execute([$limit, $limit]);
        return $stmt->rowCount();
    }
}

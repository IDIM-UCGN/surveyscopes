<?php

declare(strict_types=1);

/**
 * Registration links. Only the SHA-256 hash of a token is stored; an e-mail
 * address has at most one open link (a new request replaces the old one).
 * Same shape as PasswordResets, keyed by address instead of account because
 * the member may not exist yet.
 */
final class RegistrationTokens
{
    /** Replace any open link of the address by a new one. $email must be normalised. */
    public static function create(string $email, string $tokenHash, ?string $displayName, int $validHours): void
    {
        $now = db_now();
        self::deleteForEmail($email);
        db()->prepare('INSERT INTO registration_tokens (email, token_hash, display_name, expires_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$email, $tokenHash, $displayName, gmdate('Y-m-d H:i:s', time() + $validHours * 3600), $now, $now]);
    }

    /** The unused, unexpired link with this token hash: ['id', 'email', 'display_name'], or null. */
    public static function findValid(string $tokenHash): ?array
    {
        $stmt = db()->prepare('SELECT id, email, display_name FROM registration_tokens
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$tokenHash, db_now()]);
        return self::row($stmt->fetch());
    }

    /** Same by id, locking the row until the transaction ends (the id comes from findValid()). */
    public static function findValidByIdForUpdate(int $id): ?array
    {
        if (!db()->inTransaction()) {
            throw new LogicException('FOR UPDATE needs an open transaction.');
        }
        $stmt = db()->prepare('SELECT id, email, display_name FROM registration_tokens
            WHERE id = ? AND used_at IS NULL AND expires_at > ? FOR UPDATE');
        $stmt->execute([$id, db_now()]);
        return self::row($stmt->fetch());
    }

    /** Mark a link as used. False if it was used or expired meanwhile (only one request can win). */
    public static function consume(int $id): bool
    {
        $now = db_now();
        $stmt = db()->prepare('UPDATE registration_tokens SET used_at = ?, updated_at = ?
            WHERE id = ? AND used_at IS NULL AND expires_at > ?');
        $stmt->execute([$now, $now, $id, $now]);
        return $stmt->rowCount() === 1;
    }

    public static function deleteForEmail(string $email): void
    {
        db()->prepare('DELETE FROM registration_tokens WHERE email = ?')->execute([$email]);
    }

    /** Delete links that expired or were used more than $hours ago; returns the number of rows. */
    public static function purgeOlderThan(int $hours): int
    {
        $limit = gmdate('Y-m-d H:i:s', time() - $hours * 3600);
        $stmt = db()->prepare('DELETE FROM registration_tokens WHERE expires_at < ? OR used_at < ?');
        $stmt->execute([$limit, $limit]);
        return $stmt->rowCount();
    }

    private static function row(mixed $row): ?array
    {
        return is_array($row)
            ? ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'display_name' => $row['display_name'] === null ? null : (string) $row['display_name']]
            : null;
    }
}

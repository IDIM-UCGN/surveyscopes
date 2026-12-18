<?php

declare(strict_types=1);

/**
 * The answers of a paged survey between its pages (see survey.php and migration 0012). The respondent holds a
 * random token in the address of each page; only its SHA-256 hash is stored. A draft belongs to one survey and to
 * one user (null for an anonymous respondent): a token of another survey or another user finds nothing. It expires
 * 12 hours after it was last saved (SS_SURVEY_FORM_SECONDS, the same as the form token) and is deleted when its
 * answers are submitted.
 */
final class SurveyDrafts
{
    /** A new draft with these answers; returns the token for the address (it is not stored). */
    public static function create(int $surveyId, ?int $userId, array $answers): string
    {
        self::purgeExpired();
        $token = bin2hex(random_bytes(16));
        $now = db_now();
        db()->prepare('INSERT INTO survey_drafts (survey_id, user_id, token_hash, answers, expires_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$surveyId, $userId, hash('sha256', $token), self::json($answers), self::expiry(), $now, $now]);
        return $token;
    }

    /** Is this text shaped like a token? (Anything else is not looked up.) */
    public static function isToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/\A[0-9a-f]{32}\z/', $token) === 1;
    }

    /**
     * The unexpired draft of this survey and user with this token: ['id' => int, 'answers' => question id =>
     * answer], or null.
     *
     * @return array{id: int, answers: array<int, string|list<string>>}|null
     */
    public static function find(int $surveyId, ?int $userId, string $token): ?array
    {
        if (!self::isToken($token)) {
            return null;
        }
        $stmt = db()->prepare('SELECT id, user_id, answers FROM survey_drafts WHERE token_hash = ? AND survey_id = ? AND expires_at > ?');
        $stmt->execute([hash('sha256', $token), $surveyId, db_now()]);
        $row = $stmt->fetch();
        if (!is_array($row) || ($row['user_id'] === null ? null : (int) $row['user_id']) !== $userId) {
            return null;
        }
        $stored = json_decode((string) $row['answers'], true);
        $answers = [];
        foreach (is_array($stored) ? $stored : [] as $id => $answer) {
            if (is_string($answer) || (is_array($answer) && array_is_list($answer))) {
                $answers[(int) $id] = $answer;
            }
        }
        return ['id' => (int) $row['id'], 'answers' => $answers];
    }

    /** Replace the answers of a draft; its 12 hours start again. */
    public static function save(int $id, array $answers): void
    {
        db()->prepare('UPDATE survey_drafts SET answers = ?, expires_at = ?, updated_at = ? WHERE id = ?')
            ->execute([self::json($answers), self::expiry(), db_now(), $id]);
    }

    public static function delete(int $id): void
    {
        db()->prepare('DELETE FROM survey_drafts WHERE id = ?')->execute([$id]);
    }

    /** Delete the expired drafts; returns the number of rows. */
    public static function purgeExpired(): int
    {
        $stmt = db()->prepare('DELETE FROM survey_drafts WHERE expires_at <= ?');
        $stmt->execute([db_now()]);
        return $stmt->rowCount();
    }

    private static function json(array $answers): string
    {
        return json_encode((object) $answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function expiry(): string
    {
        return gmdate('Y-m-d H:i:s', time() + SS_SURVEY_FORM_SECONDS);
    }
}

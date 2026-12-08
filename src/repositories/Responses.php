<?php

declare(strict_types=1);

/**
 * Responses and their answers. Every response is written as 'submitted' in one
 * transaction (drafts are not built yet). The date is stored without a time of day.
 */
final class Responses
{
    /**
     * Store one response with its answers ($answers: question id => text, only
     * answered questions). The survey row is locked for the transaction and checked
     * again: it must still be open, and the caller's identity must fit the answer
     * mode (anonymous: no member; identified: a member who has not answered yet).
     * The first response also locks the answer mode. Returns the response id, or
     * null if nothing was stored.
     */
    public static function submit(int $surveyId, ?int $memberId, string $locale, array $answers): ?int
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $stmt = db()->prepare('SELECT status, answer_mode FROM surveys WHERE id = ? FOR UPDATE');
            $stmt->execute([$surveyId]);
            $survey = $stmt->fetch();
            if (!is_array($survey) || $survey['status'] !== 'open'
                || ($survey['answer_mode'] === 'identified') !== ($memberId !== null)) {
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            if ($memberId !== null && self::hasResponded($surveyId, $memberId)) { // one response per member (also enforced by uq_responses_member)
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            $now = db_now();
            try {
                db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, locale, status, created_at)
                    VALUES (?, ?, ?, ?, 'submitted', ?)")
                    ->execute([$surveyId, $memberId === null ? bin2hex(random_bytes(16)) : null, $memberId, $locale, gmdate('Y-m-d')]);
            } catch (PDOException $e) {
                // Defense in depth: the survey row lock above already keeps two requests of one member apart.
                // Only this one violation is the neutral "already answered"; everything else is rethrown.
                if (!self::isDuplicateMember($e)) {
                    throw $e;
                }
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            $responseId = (int) db()->lastInsertId();

            $valid = db()->prepare('SELECT id FROM questions WHERE survey_id = ?');
            $valid->execute([$surveyId]);
            $questionIds = array_map('intval', $valid->fetchAll(PDO::FETCH_COLUMN));
            $insert = db()->prepare('INSERT INTO answers (response_id, question_id, value) VALUES (?, ?, ?)');
            foreach ($answers as $questionId => $value) {
                if (in_array((int) $questionId, $questionIds, true) && is_string($value) && $value !== '') {
                    $insert->execute([$responseId, (int) $questionId, $value]);
                }
            }
            // When the first response arrived: a record only, nothing is gated on it (mode and visibility stay editable).
            db()->prepare('UPDATE surveys SET answer_mode_locked_at = ? WHERE id = ? AND answer_mode_locked_at IS NULL')
                ->execute([$now, $surveyId]);
            if ($own) {
                db()->commit();
            }
            return $responseId;
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /**
     * True only for the duplicate-key error (SQLSTATE 23000, driver error 1062) on
     * uq_responses_member. Both MySQL ("... for key 'responses.uq_responses_member'")
     * and MariaDB ("... for key 'uq_responses_member'") name the key in the message.
     */
    public static function isDuplicateMember(PDOException $e): bool
    {
        return (string) $e->getCode() === '23000'
            && (int) ($e->errorInfo[1] ?? 0) === 1062
            && str_contains($e->getMessage(), 'uq_responses_member');
    }
    /** True if the member already answered this survey. */
    public static function hasResponded(int $surveyId, int $memberId): bool
    {
        $stmt = db()->prepare('SELECT 1 FROM responses WHERE survey_id = ? AND member_id = ? LIMIT 1');
        $stmt->execute([$surveyId, $memberId]);
        return $stmt->fetchColumn() !== false;
    }

    public static function count(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COUNT(*) FROM responses WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** One response: ['id', 'survey_id', 'anon_id', 'member_id', 'locale', 'status', 'created_at', 'answers' => [question id => value]], or null. */
    public static function find(int $id): ?array
    {
        $stmt = db()->prepare('SELECT id, survey_id, anon_id, member_id, locale, status, created_at FROM responses WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $answers = db()->prepare('SELECT question_id, value FROM answers WHERE response_id = ?');
        $answers->execute([$id]);
        $row['answers'] = [];
        foreach ($answers->fetchAll() as $a) {
            $row['answers'][(int) $a['question_id']] = (string) $a['value'];
        }
        return $row;
    }
}

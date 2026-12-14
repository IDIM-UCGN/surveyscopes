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
     * answered questions; for a multiselect question a list of option keys, for a single_choice
     * question the option key; the choices are also written to answer_options). The survey row is locked for the transaction and checked
     * again: it must still be open, and the caller's identity must fit the answer
     * mode (anonymous: nobody; identified: a signed-in user who has not answered yet).
     * $userId is the signed-in users.id and $memberId the member of the same address, if
     * any. The response is stored under exactly one identity: member_id if there is a
     * member, else user_id (anonymous responses carry a random anon_id instead). The first
     * response records its time in answer_mode_locked_at. Returns the response id, or
     * null if nothing was stored.
     */
    public static function submit(int $surveyId, ?int $userId, ?int $memberId, string $locale, array $answers): ?int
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
                || ($survey['answer_mode'] === 'identified') !== ($userId !== null)
                || ($userId === null && $memberId !== null)) {
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            if ($userId !== null && self::hasResponded($surveyId, $userId, $memberId)) { // one response per person (also enforced by uq_responses_member / uq_responses_user)
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            $now = db_now();
            try {
                db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, user_id, locale, status, created_at)
                    VALUES (?, ?, ?, ?, ?, 'submitted', ?)")
                    ->execute([
                        $surveyId,
                        $userId === null ? bin2hex(random_bytes(16)) : null,
                        $userId !== null ? $memberId : null,
                        $userId !== null && $memberId === null ? $userId : null,
                        $locale,
                        gmdate('Y-m-d'),
                    ]);
            } catch (PDOException $e) {
                // Defense in depth: the survey row lock above already keeps two requests of one person apart.
                // Only this one violation is the neutral "already answered"; everything else is rethrown.
                if (!self::isDuplicateRespondent($e)) {
                    throw $e;
                }
                if ($own) {
                    db()->rollBack();
                }
                return null;
            }
            $responseId = (int) db()->lastInsertId();

            $types = db()->prepare('SELECT id, type FROM questions WHERE survey_id = ?');
            $types->execute([$surveyId]);
            $typeOf = [];
            foreach ($types->fetchAll() as $row) {
                $typeOf[(int) $row['id']] = (string) $row['type'];
            }
            $insert = db()->prepare('INSERT INTO answers (response_id, question_id, value) VALUES (?, ?, ?)');
            $chose = db()->prepare('INSERT INTO answer_options (answer_id, option_id) VALUES (?, ?)');
            $optionIds = db()->prepare('SELECT value_key, id FROM question_options WHERE question_id = ?');
            foreach ($answers as $questionId => $value) {
                $questionId = (int) $questionId;
                if (!isset($typeOf[$questionId])) {
                    continue; // not a question of this survey
                }
                if (!in_array($typeOf[$questionId], Questions::CHOICE_TYPES, true)) {
                    if (is_string($value) && $value !== '') {
                        $insert->execute([$responseId, $questionId, $value]);
                    }
                    continue;
                }
                // single_choice: the option key; multiselect: a list of keys, stored as a JSON array
                $keys = $typeOf[$questionId] === 'multiselect' ? (is_array($value) ? array_values($value) : []) : (is_string($value) && $value !== '' ? [$value] : []);
                $optionIds->execute([$questionId]);
                $known = $optionIds->fetchAll(PDO::FETCH_KEY_PAIR);
                $keys = array_values(array_unique(array_filter($keys, 'is_string')));
                if ($keys === [] || array_diff($keys, array_map('strval', array_keys($known))) !== []) {
                    continue; // nothing chosen, or a key that is not an option of the question: not stored
                }
                $insert->execute([$responseId, $questionId, $typeOf[$questionId] === 'multiselect' ? json_encode($keys, JSON_THROW_ON_ERROR) : $keys[0]]);
                $answerId = (int) db()->lastInsertId();
                foreach ($keys as $key) {
                    $chose->execute([$answerId, (int) $known[$key]]);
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
     * uq_responses_member or uq_responses_user. Both MySQL ("... for key
     * 'responses.uq_responses_member'") and MariaDB ("... for key 'uq_responses_member'")
     * name the key in the message.
     */
    public static function isDuplicateRespondent(PDOException $e): bool
    {
        return (string) $e->getCode() === '23000'
            && (int) ($e->errorInfo[1] ?? 0) === 1062
            && (str_contains($e->getMessage(), 'uq_responses_member') || str_contains($e->getMessage(), 'uq_responses_user'));
    }

    /**
     * True if this person already answered the survey. A person is the signed-in user and, if
     * the address is a member's, that member: a response counts under either identity, so
     * somebody who answered as a basic user and was added as a member later cannot answer again
     * (and the other way round).
     */
    public static function hasResponded(int $surveyId, int $userId, ?int $memberId): bool
    {
        $stmt = db()->prepare('SELECT 1 FROM responses WHERE survey_id = ? AND (user_id = ? OR member_id = ?) LIMIT 1');
        $stmt->execute([$surveyId, $userId, $memberId ?? 0]); // member ids start at 1: 0 matches nothing
        return $stmt->fetchColumn() !== false;
    }

    public static function count(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COUNT(*) FROM responses WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** One response: ['id', 'survey_id', 'anon_id', 'member_id', 'user_id', 'locale', 'status', 'created_at', 'answers' => [question id => value]], or null. */
    public static function find(int $id): ?array
    {
        $stmt = db()->prepare('SELECT id, survey_id, anon_id, member_id, user_id, locale, status, created_at FROM responses WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $answers = db()->prepare('SELECT question_id, value FROM answers WHERE response_id = ? ORDER BY id');
        $answers->execute([$id]);
        $row['answers'] = [];
        foreach ($answers->fetchAll() as $a) {
            $row['answers'][(int) $a['question_id']] = (string) $a['value'];
        }
        return $row;
    }
}

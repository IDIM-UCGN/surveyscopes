<?php

declare(strict_types=1);

/**
 * Questions of a survey and their prompts per locale. Only the type 'text'
 * exists for now (see migration 0006). A question that has answers cannot be
 * deleted, so no answer data is ever lost by editing a survey.
 */
final class Questions
{
    public const TYPES = ['text'];

    /** Characters; the prompt column is VARCHAR(1000). */
    public const PROMPT_MAX = 1000;
    public const POSITION_MAX = 9999;

    /**
     * The questions of a survey in order: ['id', 'position', 'type', 'required',
     * 'answer_count', 'prompts' => ['de' => '…', 'en' => '…']].
     */
    public static function listForSurvey(int $surveyId): array
    {
        $stmt = db()->prepare('SELECT q.id, q.position, q.type, q.required,
                (SELECT COUNT(*) FROM answers a WHERE a.question_id = q.id) AS answer_count
            FROM questions q WHERE q.survey_id = ? ORDER BY q.position ASC, q.id ASC');
        $stmt->execute([$surveyId]);
        $questions = [];
        foreach ($stmt->fetchAll() as $row) {
            $questions[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'position' => (int) $row['position'],
                'type' => (string) $row['type'],
                'required' => (int) $row['required'] === 1,
                'answer_count' => (int) $row['answer_count'],
                'prompts' => [],
            ];
        }
        if ($questions !== []) {
            $prompts = db()->prepare('SELECT t.question_id, t.locale, t.prompt FROM question_translations t
                JOIN questions q ON q.id = t.question_id WHERE q.survey_id = ? ORDER BY t.locale');
            $prompts->execute([$surveyId]);
            foreach ($prompts->fetchAll() as $row) {
                $questions[(int) $row['question_id']]['prompts'][(string) $row['locale']] = (string) $row['prompt'];
            }
        }
        return array_values($questions);
    }

    public static function count(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COUNT(*) FROM questions WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** The position after the last question. */
    public static function nextPosition(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM questions WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return min(self::POSITION_MAX, (int) $stmt->fetchColumn());
    }

    /** Add a text question (no prompt yet; see savePrompt()); returns its id. */
    public static function create(int $surveyId, int $position, bool $required): int
    {
        $now = db_now();
        db()->prepare("INSERT INTO questions (survey_id, position, type, required, created_at, updated_at)
            VALUES (?, ?, 'text', ?, ?, ?)")
            ->execute([$surveyId, max(0, min(self::POSITION_MAX, $position)), $required ? 1 : 0, $now, $now]);
        return (int) db()->lastInsertId();
    }

    /** Position and required flag; the question must belong to the survey (false if not). */
    public static function update(int $id, int $surveyId, int $position, bool $required): bool
    {
        $stmt = db()->prepare('SELECT id FROM questions WHERE id = ? AND survey_id = ?');
        $stmt->execute([$id, $surveyId]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }
        db()->prepare('UPDATE questions SET position = ?, required = ?, updated_at = ? WHERE id = ? AND survey_id = ?')
            ->execute([max(0, min(self::POSITION_MAX, $position)), $required ? 1 : 0, db_now(), $id, $surveyId]);
        return true;
    }

    /** Create or replace the prompt in one locale ($prompt cleaned and not empty). */
    public static function savePrompt(int $questionId, string $locale, string $prompt): void
    {
        $now = db_now();
        db()->prepare('INSERT INTO question_translations (question_id, locale, prompt, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE prompt = ?, updated_at = ?')
            ->execute([$questionId, $locale, $prompt, $now, $now, $prompt, $now]);
    }

    public static function deletePrompt(int $questionId, string $locale): void
    {
        db()->prepare('DELETE FROM question_translations WHERE question_id = ? AND locale = ?')->execute([$questionId, $locale]);
    }

    /**
     * Delete a question of the survey. Returns false, changing nothing, if it has
     * answers or does not belong to the survey.
     */
    public static function delete(int $id, int $surveyId): bool
    {
        try {
            $stmt = db()->prepare('DELETE FROM questions WHERE id = ? AND survey_id = ?
                AND NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_id = questions.id)');
            $stmt->execute([$id, $surveyId]);
            return $stmt->rowCount() === 1;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1451) { // an answer arrived meanwhile: the foreign key refuses
                return false;
            }
            throw $e;
        }
    }
}

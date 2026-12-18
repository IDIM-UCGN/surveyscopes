<?php

declare(strict_types=1);

/**
 * The options of a single_choice or multiselect question and their labels per locale. An option
 * has a machine key (value_key) that is stored in the answers and never changes; only the labels
 * do. An option that an answer has chosen cannot be deleted (answer_options is ON DELETE RESTRICT).
 */
final class QuestionOptions
{
    /** The value_key pattern: lower case ASCII letters and digits, _ and -, at most 40 characters. */
    public const KEY_PATTERN = '/\A[a-z0-9][a-z0-9_-]{0,39}\z/';
    /** Characters; option_translations.label is VARCHAR(500). */
    public const LABEL_MAX = 500;
    public const POSITION_MAX = 9999;

    /** The options of a question in order: ['id', 'position', 'key', 'answer_count', 'labels' => [locale => label]]. */
    public static function listForQuestion(int $questionId): array
    {
        return self::load('o.question_id = ?', [$questionId])[$questionId] ?? [];
    }

    /**
     * The options of all questions of a survey: question id => list as above (questions without
     * options are not in the result).
     */
    public static function listForSurvey(int $surveyId): array
    {
        return self::load('o.question_id IN (SELECT id FROM questions WHERE survey_id = ?)', [$surveyId]);
    }

    private static function load(string $where, array $params): array
    {
        $stmt = db()->prepare('SELECT o.id, o.question_id, o.position, o.value_key,
                (SELECT COUNT(*) FROM answer_options ao WHERE ao.option_id = o.id) AS answer_count
            FROM question_options o WHERE ' . $where . ' ORDER BY o.question_id ASC, o.position ASC, o.id ASC');
        $stmt->execute($params);
        $byQuestion = [];
        $byId = [];
        foreach ($stmt->fetchAll() as $row) {
            $byQuestion[(int) $row['question_id']][] = [
                'id' => (int) $row['id'],
                'position' => (int) $row['position'],
                'key' => (string) $row['value_key'],
                'answer_count' => (int) $row['answer_count'],
                'labels' => [],
            ];
        }
        foreach ($byQuestion as $qid => $list) {
            foreach ($list as $i => $option) {
                $byId[$option['id']] = [$qid, $i];
            }
        }
        if ($byId !== []) {
            $labels = db()->prepare('SELECT t.option_id, t.locale, t.label FROM option_translations t
                JOIN question_options o ON o.id = t.option_id WHERE ' . $where . ' ORDER BY t.locale');
            $labels->execute($params);
            foreach ($labels->fetchAll() as $row) {
                [$qid, $i] = $byId[(int) $row['option_id']];
                $byQuestion[$qid][$i]['labels'][(string) $row['locale']] = (string) $row['label'];
            }
        }
        return $byQuestion;
    }

    /** The position after the last option of the question. */
    public static function nextPosition(int $questionId): int
    {
        $stmt = db()->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM question_options WHERE question_id = ?');
        $stmt->execute([$questionId]);
        return min(self::POSITION_MAX, (int) $stmt->fetchColumn());
    }

    /**
     * A key for a new option, from its label: lower case ASCII, other characters become '-'; a
     * number is appended while the question already has the key. 'option' if nothing is left.
     */
    public static function keyFromLabel(int $questionId, string $label): string
    {
        $ascii = function_exists('transliterator_transliterate')
            ? (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $label)
            : strtolower($label);
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
        $base = substr($base === '' ? 'option' : $base, 0, 34);
        $base = rtrim($base, '-');
        $taken = array_column(self::listForQuestion($questionId), 'key');
        $key = $base;
        for ($n = 2; in_array($key, $taken, true); $n++) {
            $key = $base . '-' . $n;
        }
        return $key;
    }

    /**
     * Add an option to a choice question. Null, changing nothing, if the question is not a
     * single_choice or multiselect question, the key is not valid or the question has the key already.
     */
    public static function add(int $questionId, string $key, int $position): ?int
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            return null;
        }
        $type = db()->prepare('SELECT type FROM questions WHERE id = ?');
        $type->execute([$questionId]);
        if (!in_array($type->fetchColumn(), Questions::CHOICE_TYPES, true)) {
            return null;
        }
        $now = db_now();
        try {
            db()->prepare('INSERT INTO question_options (question_id, position, value_key, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$questionId, max(0, min(self::POSITION_MAX, $position)), $key, $now, $now]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) { // uq_question_options_key
                return null;
            }
            throw $e;
        }
        return (int) db()->lastInsertId();
    }

    /** Move an option; false if it is not an option of the question. */
    public static function setPosition(int $id, int $questionId, int $position): bool
    {
        $stmt = db()->prepare('SELECT id FROM question_options WHERE id = ? AND question_id = ?');
        $stmt->execute([$id, $questionId]);
        if ($stmt->fetchColumn() === false) {
            return false;
        }
        db()->prepare('UPDATE question_options SET position = ?, updated_at = ? WHERE id = ?')
            ->execute([max(0, min(self::POSITION_MAX, $position)), db_now(), $id]);
        return true;
    }

    /**
     * Run $fn under the survey lock (Questions::withSurveyLock()) of the option's question;
     * $fn gets the question id. An option that does not exist is a no-op.
     */
    private static function withQuestionLock(int $optionId, callable $fn): void
    {
        $stmt = db()->prepare('SELECT question_id FROM question_options WHERE id = ?');
        $stmt->execute([$optionId]);
        $questionId = $stmt->fetchColumn();
        if ($questionId === false) {
            return;
        }
        Questions::withSurveyLock((int) $questionId, static fn () => $fn((int) $questionId));
    }

    /**
     * Create or replace the label in one locale ($label cleaned and not empty). Once the question has
     * answers the labels of ALL its options are locked: any change throws AnswersLockedException,
     * except the first label of an option that has none yet (a new option); writing the stored
     * label again is not a change.
     */
    public static function saveLabel(int $optionId, string $locale, string $label): void
    {
        self::withQuestionLock($optionId, static function (int $questionId) use ($optionId, $locale, $label): void {
            $stmt = db()->prepare('SELECT locale, label FROM option_translations WHERE option_id = ?');
            $stmt->execute([$optionId]);
            $labels = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if (($labels[$locale] ?? null) === $label) {
                return;
            }
            if ($labels !== []) {
                Questions::assertUnanswered($questionId);
            }
            $now = db_now();
            db()->prepare('INSERT INTO option_translations (option_id, locale, label, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE label = ?, updated_at = ?')
                ->execute([$optionId, $locale, $label, $now, $now, $label, $now]);
        });
    }

    /** Remove the label in one locale; throws AnswersLockedException if the question has answers and the label exists. */
    public static function deleteLabel(int $optionId, string $locale): void
    {
        self::withQuestionLock($optionId, static function (int $questionId) use ($optionId, $locale): void {
            $stmt = db()->prepare('SELECT 1 FROM option_translations WHERE option_id = ? AND locale = ?');
            $stmt->execute([$optionId, $locale]);
            if ($stmt->fetchColumn() === false) {
                return;
            }
            Questions::assertUnanswered($questionId);
            db()->prepare('DELETE FROM option_translations WHERE option_id = ? AND locale = ?')->execute([$optionId, $locale]);
        });
    }

    /**
     * Delete an option of the question. Returns false, changing nothing, if an answer has chosen it or it is not an
     * option of the question. RuleInUseException (with the rule ids) if a rule compares the question with it. Runs under
     * the survey lock, as SurveyRules::add() does: a rule naming the option cannot be written between the check and the delete.
     */
    public static function delete(int $id, int $questionId): bool
    {
        return (bool) Questions::withSurveyLock($questionId, static function () use ($id, $questionId): bool {
            $key = db()->prepare('SELECT value_key FROM question_options WHERE id = ? AND question_id = ?');
            $key->execute([$id, $questionId]);
            $value = $key->fetchColumn();
            if ($value !== false) {
                $using = SurveyRules::usingOption($questionId, (string) $value);
                if ($using !== []) {
                    throw new RuleInUseException('survey.rule_option_in_use', $using);
                }
            }
            try {
            $stmt = db()->prepare('DELETE FROM question_options WHERE id = ? AND question_id = ?
                AND NOT EXISTS (SELECT 1 FROM answer_options ao WHERE ao.option_id = question_options.id)
                AND NOT EXISTS (SELECT 1 FROM survey_rules r WHERE r.source_question_id = question_options.question_id AND r.value = question_options.value_key)');
            $stmt->execute([$id, $questionId]);
            return $stmt->rowCount() === 1;
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1451) { // an answer chose it meanwhile: the foreign key refuses
                return false;
            }
            throw $e;
        }
        });
    }
}

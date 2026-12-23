<?php

declare(strict_types=1);

/** Thrown when an edit would change what the recorded answers of a question mean. */
final class AnswersLockedException extends RuntimeException
{
}

/**
 * Questions of a survey, the page each is on, and their prompts per locale. Types: text, email, line
 * (one line of text), integer, single_choice and multiselect (the last two have options, see QuestionOptions). A
 * question that has answers cannot be deleted, so no answer data is ever lost by editing a survey.
 */
final class Questions
{
    public const TYPES = ['text', 'email', 'integer', 'single_choice', 'multiselect', 'line'];
    /** The types that have options. */
    public const CHOICE_TYPES = ['single_choice', 'multiselect'];

    /** Characters; the prompt column is VARCHAR(1000). */
    public const PROMPT_MAX = 1000;
    public const POSITION_MAX = 9999;
    /** The key the import tool gives a question (migration 0013): letters, digits, '_', '.', '-'; at most 40. */
    public const IMPORT_KEY_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,39}\z/';

    /**
     * The questions of a survey in order (page, then position; or of one page only): ['id', 'page_id',
     * 'position', 'type', 'required', 'as_dropdown', 'import_key', 'answer_count', 'prompts' => ['de' => '…', 'en' => '…'],
     * 'options' => list from QuestionOptions::listForQuestion() (empty unless a choice question)].
     */
    public static function listForSurvey(int $surveyId, ?int $pageId = null): array
    {
        $stmt = db()->prepare('SELECT q.id, q.page_id, q.position, q.type, q.required, q.as_dropdown, q.import_key,
                (SELECT COUNT(*) FROM answers a WHERE a.question_id = q.id) AS answer_count
            FROM questions q JOIN survey_pages p ON p.id = q.page_id
            WHERE q.survey_id = ?' . ($pageId !== null ? ' AND q.page_id = ?' : '') . '
            ORDER BY p.position ASC, p.id ASC, q.position ASC, q.id ASC');
        $stmt->execute($pageId !== null ? [$surveyId, $pageId] : [$surveyId]);
        $questions = [];
        foreach ($stmt->fetchAll() as $row) {
            $questions[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'page_id' => (int) $row['page_id'],
                'position' => (int) $row['position'],
                'type' => (string) $row['type'],
                'required' => (int) $row['required'] === 1,
                'as_dropdown' => (int) $row['as_dropdown'] === 1,
                'import_key' => $row['import_key'] === null ? null : (string) $row['import_key'],
                'answer_count' => (int) $row['answer_count'],
                'prompts' => [],
                'options' => [],
            ];
        }
        if ($questions !== []) {
            $prompts = db()->prepare('SELECT t.question_id, t.locale, t.prompt FROM question_translations t
                JOIN questions q ON q.id = t.question_id WHERE q.survey_id = ?' . ($pageId !== null ? ' AND q.page_id = ?' : '') . ' ORDER BY t.locale');
            $prompts->execute($pageId !== null ? [$surveyId, $pageId] : [$surveyId]);
            foreach ($prompts->fetchAll() as $row) {
                $questions[(int) $row['question_id']]['prompts'][(string) $row['locale']] = (string) $row['prompt'];
            }
            foreach (QuestionOptions::listForSurvey($surveyId) as $questionId => $options) {
                if (isset($questions[$questionId])) {
                    $questions[$questionId]['options'] = $options;
                }
            }
        }
        return array_values($questions);
    }

    /** One question of the survey (as listForSurvey() returns it), or null. */
    public static function find(int $id, int $surveyId): ?array
    {
        foreach (self::listForSurvey($surveyId) as $question) {
            if ($question['id'] === $id) {
                return $question;
            }
        }
        return null;
    }

    public static function count(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COUNT(*) FROM questions WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** The position after the last question of the page (of the first page if none is given). */
    public static function nextPosition(int $surveyId, ?int $pageId = null): int
    {
        $stmt = db()->prepare('SELECT COALESCE(MAX(position), 0) + 1 FROM questions WHERE survey_id = ? AND page_id = ?');
        $stmt->execute([$surveyId, $pageId ?? SurveyPages::firstId($surveyId)]);
        return min(self::POSITION_MAX, (int) $stmt->fetchColumn());
    }

    /**
     * Add a question (no prompt yet; see savePrompt()) at the end of the page, or of the first page if
     * none is given; returns its id. $type is one of TYPES (anything else throws); the page must
     * belong to the survey. $asDropdown (a single_choice question shown as a <select>) is only for single_choice;
     * $importKey (IMPORT_KEY_PATTERN, unique in the survey) is for the import tool.
     */
    public static function create(int $surveyId, int $position, bool $required, string $type = 'text', ?int $pageId = null, bool $asDropdown = false, ?string $importKey = null): int
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unknown question type.');
        }
        if ($asDropdown && $type !== 'single_choice') {
            throw new InvalidArgumentException('Only a single_choice question can be shown as a dropdown.');
        }
        if ($importKey !== null && preg_match(self::IMPORT_KEY_PATTERN, $importKey) !== 1) {
            throw new InvalidArgumentException('Not a valid import key.');
        }
        $pageId ??= SurveyPages::firstId($surveyId);
        if (SurveyPages::find($pageId, $surveyId) === null) {
            throw new InvalidArgumentException('The page does not belong to the survey.');
        }
        $now = db_now();
        db()->prepare('INSERT INTO questions (survey_id, page_id, position, type, required, as_dropdown, import_key, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$surveyId, $pageId, max(0, min(self::POSITION_MAX, $position)), $type, $required ? 1 : 0, $asDropdown ? 1 : 0, $importKey, $now, $now]);
        return (int) db()->lastInsertId();
    }

    /**
     * Show a single_choice question as a dropdown (or as radio buttons again). Presentation only: it changes no answer
     * and no condition, so it is allowed for a question with answers. False if the question is not a single_choice
     * question of the survey.
     */
    public static function setDropdown(int $id, int $surveyId, bool $asDropdown): bool
    {
        $stmt = db()->prepare('SELECT type FROM questions WHERE id = ? AND survey_id = ?');
        $stmt->execute([$id, $surveyId]);
        if ($stmt->fetchColumn() !== 'single_choice') {
            return false;
        }
        db()->prepare('UPDATE questions SET as_dropdown = ?, updated_at = ? WHERE id = ? AND survey_id = ?')
            ->execute([$asDropdown ? 1 : 0, db_now(), $id, $surveyId]);
        return true;
    }

    /** Whether at least one answer has been recorded for the question (the same check as delete() and answer_count). */
    public static function hasAnswers(int $questionId): bool
    {
        $stmt = db()->prepare('SELECT EXISTS (SELECT 1 FROM answers a WHERE a.question_id = ?)');
        $stmt->execute([$questionId]);
        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Run $fn inside a transaction (this one, or a new one) that holds the lock of the question's
     * survey row, the lock Responses::submit() takes too: no answer can be recorded between the
     * has-answers check in $fn and its write. Used by every edit of what an answer means.
     */
    public static function withSurveyLock(int $questionId, callable $fn): mixed
    {
        $own = !db()->inTransaction();
        if ($own) {
            db()->beginTransaction();
        }
        try {
            $stmt = db()->prepare('SELECT survey_id FROM questions WHERE id = ?');
            $stmt->execute([$questionId]);
            $surveyId = $stmt->fetchColumn();
            if ($surveyId !== false) {
                db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE')->execute([(int) $surveyId]);
            }
            $result = $fn();
            if ($own) {
                db()->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if ($own && db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /** Throws AnswersLockedException if the question has answers. Call inside withSurveyLock(). */
    public static function assertUnanswered(int $questionId): void
    {
        if (self::hasAnswers($questionId)) {
            throw new AnswersLockedException('The question has answers: its wording is locked.');
        }
    }

    /**
     * Position and required flag; the question must belong to the survey (false if not). The position
     * is always saved; a changed required flag is refused (AnswersLockedException) once the question
     * has answers. Saving the current flag again is not a change.
     */
    /**
     * Only the required flag (the editor's one-question form); same rules as update(): a changed flag
     * is refused with AnswersLockedException once the question has answers. False if the question
     * is not in the survey.
     */
    public static function setRequired(int $id, int $surveyId, bool $required): bool
    {
        return (bool) self::withSurveyLock($id, static function () use ($id, $surveyId, $required): bool {
            $stmt = db()->prepare('SELECT required FROM questions WHERE id = ? AND survey_id = ?');
            $stmt->execute([$id, $surveyId]);
            $current = $stmt->fetchColumn();
            if ($current === false) {
                return false;
            }
            if (((int) $current === 1) !== $required) {
                self::assertUnanswered($id);
                self::assertNotRuleSource($id, $required);
                db()->prepare('UPDATE questions SET required = ?, updated_at = ? WHERE id = ? AND survey_id = ?')
                    ->execute([$required ? 1 : 0, db_now(), $id, $surveyId]);
            }
            return true;
        });
    }
    /**
     * A question that rules look at stays required (see SurveyRules): making it optional is refused with
     * RuleException('survey.rule_source_must_stay_required') while a rule uses it as its source.
     */
    private static function assertNotRuleSource(int $id, bool $required): void
    {
        if ($required) {
            return;
        }
        $stmt = db()->prepare('SELECT 1 FROM survey_rules WHERE source_question_id = ? LIMIT 1');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== false) {
            throw new RuleException('survey.rule_source_must_stay_required');
        }
    }

    public static function update(int $id, int $surveyId, int $position, bool $required): bool
    {
        return (bool) self::withSurveyLock($id, static function () use ($id, $surveyId, $position, $required): bool {
            $stmt = db()->prepare('SELECT required FROM questions WHERE id = ? AND survey_id = ?');
            $stmt->execute([$id, $surveyId]);
            $current = $stmt->fetchColumn();
            if ($current === false) {
                return false;
            }
            if (((int) $current === 1) !== $required) {
                self::assertUnanswered($id);
                self::assertNotRuleSource($id, $required);
            }
            db()->prepare('UPDATE questions SET position = ?, required = ?, updated_at = ? WHERE id = ? AND survey_id = ?')
                ->execute([max(0, min(self::POSITION_MAX, $position)), $required ? 1 : 0, db_now(), $id, $surveyId]);
            return true;
        });
    }

    /**
     * Create or replace the prompt in one locale ($prompt cleaned and not empty). Once the question
     * has answers any change, adding a language included, throws AnswersLockedException; writing
     * the text that is stored already is not a change.
     */
    public static function savePrompt(int $questionId, string $locale, string $prompt): void
    {
        self::withSurveyLock($questionId, static function () use ($questionId, $locale, $prompt): void {
            $stmt = db()->prepare('SELECT prompt FROM question_translations WHERE question_id = ? AND locale = ?');
            $stmt->execute([$questionId, $locale]);
            $current = $stmt->fetchColumn();
            if ($current === $prompt) {
                return;
            }
            self::assertUnanswered($questionId);
            $now = db_now();
            db()->prepare('INSERT INTO question_translations (question_id, locale, prompt, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE prompt = ?, updated_at = ?')
                ->execute([$questionId, $locale, $prompt, $now, $now, $prompt, $now]);
        });
    }

    /** Remove the prompt in one locale; throws AnswersLockedException if the question has answers and the prompt exists. */
    public static function deletePrompt(int $questionId, string $locale): void
    {
        self::withSurveyLock($questionId, static function () use ($questionId, $locale): void {
            $stmt = db()->prepare('SELECT 1 FROM question_translations WHERE question_id = ? AND locale = ?');
            $stmt->execute([$questionId, $locale]);
            if ($stmt->fetchColumn() === false) {
                return;
            }
            self::assertUnanswered($questionId);
            db()->prepare('DELETE FROM question_translations WHERE question_id = ? AND locale = ?')->execute([$questionId, $locale]);
        });
    }

    /**
     * Delete a question of the survey. Returns false, changing nothing, if it has
     * answers or does not belong to the survey. RuleInUseException (with the rule ids) if a rule looks at its
     * answer: that is checked here, under the survey lock, and not left to the foreign key of the rules.
     */
    public static function delete(int $id, int $surveyId): bool
    {
        return SurveyPages::locked($surveyId, static function () use ($id, $surveyId): bool {
            $using = SurveyRules::usingSource($id, $surveyId);
            if ($using !== []) {
                throw new RuleInUseException('survey.rule_source_in_use', $using);
            }
            try {
                $stmt = db()->prepare('DELETE FROM questions WHERE id = ? AND survey_id = ?
                    AND NOT EXISTS (SELECT 1 FROM answers a WHERE a.question_id = questions.id)');
                $stmt->execute([$id, $surveyId]);
                $deleted = $stmt->rowCount() === 1;
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1451) { // the foreign keys are the backstop (an answer, or a rule written by something that does not take the lock)
                    return false;
                }
                throw $e;
            }
            if ($deleted) {
                SurveyPages::dropEmpty($surveyId); // a page whose last question went has no reason to exist
            }
            return $deleted;
        }) === true;
    }

    /**
     * Move a question to the place $index (1 = first, counted over the whole survey, clamped). It joins
     * the page of the question now in front of it (the first page when it becomes the first
     * question); a page it leaves empty is removed. This is how a question changes page, besides
     * the page breaks. Only page and position are written: it is not a change to what an answer
     * means, so it is allowed for a question with answers and does not go through the lock guard.
     * False if the question is not in the survey.
     */
    public static function moveTo(int $surveyId, int $questionId, int $index): bool
    {
        return SurveyPages::locked($surveyId, static function () use ($surveyId, $questionId, $index): bool {
            $layout = SurveyPages::layout($surveyId);
            $flat = [];
            $pageOf = [];
            foreach ($layout as $page) {
                foreach ($page['questions'] as $id) {
                    $flat[] = $id;
                    $pageOf[$id] = $page['id'];
                }
            }
            $from = array_search($questionId, $flat, true);
            if ($from === false) {
                return false;
            }
            $to = max(1, min(count($flat), $index)) - 1;
            if ($to === $from) {
                return true;
            }
            array_splice($flat, $from, 1);
            array_splice($flat, $to, 0, [$questionId]);
            $newPage = $to > 0 ? $pageOf[$flat[$to - 1]] : $pageOf[$flat[1]];
            foreach ($layout as $i => $page) {
                $layout[$i]['questions'] = array_values(array_filter(
                    $flat,
                    static fn (int $id): bool => ($id === $questionId ? $newPage : $pageOf[$id]) === $page['id'],
                ));
            }
            SurveyPages::apply($surveyId, $layout);
            SurveyPages::dropEmpty($surveyId);
            return true;
        }) === true;
    }

    /** Move a question one place up ($delta -1) or down (+1) in the order of the whole survey; see moveTo(). */
    public static function moveBy(int $surveyId, int $questionId, int $delta): bool
    {
        return SurveyPages::locked($surveyId, static function () use ($surveyId, $questionId, $delta): bool {
            $flat = array_merge([], ...array_column(SurveyPages::layout($surveyId), 'questions'));
            $at = array_search($questionId, $flat, true);
            return $at !== false && self::moveTo($surveyId, $questionId, $at + 1 + $delta);
        }) === true;
    }
}
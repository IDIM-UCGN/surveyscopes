<?php

declare(strict_types=1);

/**
 * A rule is refused. The message is a language key of the editor ('survey.rule_*').
 */
class RuleException extends InvalidArgumentException
{
}

/**
 * A question or an option cannot be deleted because rules look at it. The message is the language key;
 * ruleIds are the rules that use it, for a caller that wants to say which.
 */
final class RuleInUseException extends RuleException
{
    /** @param list<int> $ruleIds */
    public function __construct(string $key, public readonly array $ruleIds)
    {
        parent::__construct($key);
    }
}

/** A change of the layout (or a new rule) would put the source of a rule on the page of its target or after it. */
final class RuleOrderException extends RuleException
{
}

/**
 * The rules of a survey (table survey_rules, see migration 0011 and src/survey_rules.php for what they mean).
 *
 * What the database cannot say is checked here, in one place:
 *  - the source question is on an EARLIER page than the target page, or than the page of the target question
 *    (add(), update(), and assertOrder(), which every change of the layout calls through SurveyPages::apply());
 *  - the operator belongs to the type of the source question, and the value is an option key of it, or a whole number;
 *  - at most RULES_PER_TARGET rules per target and RULES_PER_SURVEY per survey, no rule twice;
 *  - the source question is required (maintainer decision, 18.12.2026): a condition never looks at an
 *    unanswered question, and Questions::setRequired()/update() keep a source from becoming optional;
 *  - a rule of a target that already has answers cannot be added, changed or removed (AnswersLockedException):
 *    it changes who is asked, so it would change what the recorded answers mean.
 * Everything that reads the layout and then writes runs inside SurveyPages::locked(), the survey row lock
 * that Responses::submit() takes too.
 */
final class SurveyRules
{
    public const RULES_PER_TARGET = 20;
    public const RULES_PER_SURVEY = 200;
    public const GROUP_MAX = 20;

    /**
     * All rules of the survey, in a stable order, each with 'source_type' (the type of its source question):
     * ['id', 'survey_id', 'target_page_id', 'target_question_id', 'group_no', 'source_question_id', 'operator',
     * 'value', 'position', 'source_type'].
     */
    public static function listForSurvey(int $surveyId): array
    {
        $stmt = db()->prepare('SELECT r.id, r.survey_id, r.target_page_id, r.target_question_id, r.group_no, r.source_question_id,
                r.operator, r.value, r.position, q.type AS source_type
            FROM survey_rules r JOIN questions q ON q.id = r.source_question_id
            WHERE r.survey_id = ? ORDER BY r.group_no ASC, r.position ASC, r.id ASC');
        $stmt->execute([$surveyId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'survey_id' => (int) $row['survey_id'],
            'target_page_id' => $row['target_page_id'] === null ? null : (int) $row['target_page_id'],
            'target_question_id' => $row['target_question_id'] === null ? null : (int) $row['target_question_id'],
            'group_no' => (int) $row['group_no'],
            'source_question_id' => (int) $row['source_question_id'],
            'operator' => (string) $row['operator'],
            'value' => $row['value'] === null ? null : (string) $row['value'],
            'position' => (int) $row['position'],
            'source_type' => (string) $row['source_type'],
        ], $stmt->fetchAll());
    }

    /** The rules of one target ('page' or 'question'). */
    public static function forTarget(array $rules, string $kind, int $targetId): array
    {
        $key = $kind === 'page' ? 'target_page_id' : 'target_question_id';
        return array_values(array_filter($rules, static fn (array $r): bool => $r[$key] === $targetId));
    }

    /**
     * Add a rule to a page ($kind 'page') or a question ($kind 'question') of the survey. Returns the id.
     * Throws RuleException (message: a language key) if it is not allowed, AnswersLockedException if the target has answers.
     */
    public static function add(int $surveyId, string $kind, int $targetId, int $groupNo, int $sourceId, string $operator, ?string $value): int
    {
        $id = SurveyPages::locked($surveyId, static function () use ($surveyId, $kind, $targetId, $groupNo, $sourceId, $operator, $value): int {
            if (!in_array($kind, ['page', 'question'], true) || $groupNo < 1 || $groupNo > self::GROUP_MAX) {
                throw new RuleException('survey.rule_invalid');
            }
            $layout = SurveyPages::layout($surveyId);
            self::assertTarget($surveyId, $kind, $targetId, $layout);
            $source = Questions::find($sourceId, $surveyId);
            if ($source === null) {
                throw new RuleException('survey.rule_invalid');
            }
            $value = self::checkCondition($source, $operator, $value);
            self::assertEarlier($layout, $sourceId, $kind, $targetId);
            if (!$source['required']) { // checked after the order and the condition, so those errors are named first
                throw new RuleException('survey.rule_source_not_required');
            }
            self::assertNotLocked($kind, $targetId);

            $existing = self::listForSurvey($surveyId);
            if (count($existing) >= self::RULES_PER_SURVEY || count(self::forTarget($existing, $kind, $targetId)) >= self::RULES_PER_TARGET) {
                throw new RuleException('survey.rule_too_many');
            }
            foreach (self::forTarget($existing, $kind, $targetId) as $r) {
                if ($r['group_no'] === $groupNo && $r['source_question_id'] === $sourceId && $r['operator'] === $operator && $r['value'] === $value) {
                    throw new RuleException('survey.rule_duplicate');
                }
            }
            $position = (int) db()->query('SELECT COALESCE(MAX(position), 0) + 1 FROM survey_rules WHERE survey_id = ' . $surveyId)->fetchColumn();
            $now = db_now();
            db()->prepare('INSERT INTO survey_rules (survey_id, target_page_id, target_question_id, group_no, source_question_id, operator, value, position, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$surveyId, $kind === 'page' ? $targetId : null, $kind === 'question' ? $targetId : null, $groupNo, $sourceId, $operator, $value, min(65535, $position), $now, $now]);
            return (int) db()->lastInsertId();
        });
        return is_int($id) ? $id : throw new RuleException('survey.rule_invalid'); // the survey does not exist
    }

    /**
     * Change the operator and value (and the group) of a rule; its source and target stay. False if the
     * rule is not in the survey. Same refusals as add().
     */
    public static function update(int $surveyId, int $ruleId, int $groupNo, string $operator, ?string $value): bool
    {
        return SurveyPages::locked($surveyId, static function () use ($surveyId, $ruleId, $groupNo, $operator, $value): bool {
            $rule = self::find($surveyId, $ruleId);
            if ($rule === null) {
                return false;
            }
            if ($groupNo < 1 || $groupNo > self::GROUP_MAX) {
                throw new RuleException('survey.rule_invalid');
            }
            $source = Questions::find($rule['source_question_id'], $surveyId);
            if ($source === null) {
                throw new RuleException('survey.rule_invalid');
            }
            $value = self::checkCondition($source, $operator, $value);
            $kind = $rule['target_page_id'] !== null ? 'page' : 'question';
            $targetId = $rule['target_page_id'] ?? $rule['target_question_id'];
            self::assertNotLocked($kind, (int) $targetId);
            foreach (self::forTarget(self::listForSurvey($surveyId), $kind, (int) $targetId) as $r) {
                if ($r['id'] !== $ruleId && $r['group_no'] === $groupNo && $r['source_question_id'] === $rule['source_question_id'] && $r['operator'] === $operator && $r['value'] === $value) {
                    throw new RuleException('survey.rule_duplicate');
                }
            }
            db()->prepare('UPDATE survey_rules SET group_no = ?, operator = ?, value = ?, updated_at = ? WHERE id = ? AND survey_id = ?')
                ->execute([$groupNo, $operator, $value, db_now(), $ruleId, $surveyId]);
            return true;
        }) === true;
    }

    /** Remove a rule. False if it is not in the survey. AnswersLockedException if its target has answers. */
    public static function delete(int $surveyId, int $ruleId): bool
    {
        return SurveyPages::locked($surveyId, static function () use ($surveyId, $ruleId): bool {
            $rule = self::find($surveyId, $ruleId);
            if ($rule === null) {
                return false;
            }
            self::assertNotLocked($rule['target_page_id'] !== null ? 'page' : 'question', (int) ($rule['target_page_id'] ?? $rule['target_question_id']));
            db()->prepare('DELETE FROM survey_rules WHERE id = ? AND survey_id = ?')->execute([$ruleId, $surveyId]);
            return true;
        }) === true;
    }

    /**
     * Throws RuleOrderException if some rule has its source on the same page as its target, or after it. Called
     * at the end of every change of the layout (SurveyPages::apply()), inside the survey lock, so the change is
     * rolled back as a whole.
     */
    public static function assertOrder(int $surveyId): void
    {
        $rules = self::listForSurvey($surveyId);
        if ($rules === []) {
            return;
        }
        $layout = SurveyPages::layout($surveyId);
        foreach ($rules as $rule) {
            $kind = $rule['target_page_id'] !== null ? 'page' : 'question';
            if (!self::isEarlier($layout, $rule['source_question_id'], $kind, (int) ($rule['target_page_id'] ?? $rule['target_question_id']))) {
                throw new RuleOrderException('survey.rule_order');
            }
        }
    }

    /**
     * The ids of the rules that use the question as their source (the question cannot be deleted while there are
     * any). With $surveyId only the rules of that survey are looked at.
     */
    public static function usingSource(int $questionId, ?int $surveyId = null): array
    {
        $stmt = db()->prepare('SELECT id FROM survey_rules WHERE source_question_id = ?' . ($surveyId !== null ? ' AND survey_id = ?' : '') . ' ORDER BY id');
        $stmt->execute($surveyId !== null ? [$questionId, $surveyId] : [$questionId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The ids of the rules that compare the question with this option key (the option cannot be deleted then). */
    public static function usingOption(int $questionId, string $key): array
    {
        $stmt = db()->prepare('SELECT id FROM survey_rules WHERE source_question_id = ? AND value = ? ORDER BY id');
        $stmt->execute([$questionId, $key]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** True if a rule compares the question with this option key. */
    public static function usesOption(int $questionId, string $key): bool
    {
        return self::usingOption($questionId, $key) !== [];
    }

    private static function find(int $surveyId, int $ruleId): ?array
    {
        foreach (self::listForSurvey($surveyId) as $rule) {
            if ($rule['id'] === $ruleId) {
                return $rule;
            }
        }
        return null;
    }

    /** The target is a page or a question of the survey. */
    private static function assertTarget(int $surveyId, string $kind, int $targetId, array $layout): void
    {
        foreach ($layout as $page) {
            if ($kind === 'page' ? $page['id'] === $targetId : in_array($targetId, $page['questions'], true)) {
                return;
            }
        }
        throw new RuleException('survey.rule_invalid');
    }

    /**
     * The operator fits the type of the source, and the value fits the operator: an option key of the source for
     * the choice operators, a whole number for the numeric ones, nothing for answered / not_answered. Returns the
     * value to store (a number in the form an answer is stored in).
     */
    private static function checkCondition(array $source, string $operator, ?string $value): ?string
    {
        if (!in_array($operator, survey_rule_operators((string) $source['type']), true)) {
            throw new RuleException('survey.rule_operator');
        }
        if (in_array($operator, SS_RULE_OPERATORS_WITHOUT_VALUE, true)) {
            return null;
        }
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            throw new RuleException('survey.rule_value_missing');
        }
        if ($source['type'] === 'integer') {
            if (!survey_rule_is_integer($value)) {
                throw new RuleException('survey.rule_value_number');
            }
            return (string) (int) $value; // "007" and "-0" are stored as 7 and 0, as an answer is
        }
        if (!in_array($value, array_column($source['options'], 'key'), true)) {
            throw new RuleException('survey.rule_value_option');
        }
        return $value;
    }

    /** The source is on an earlier page than the target (than the page of the target question). */
    private static function assertEarlier(array $layout, int $sourceId, string $kind, int $targetId): void
    {
        if (!self::isEarlier($layout, $sourceId, $kind, $targetId)) {
            throw new RuleOrderException('survey.rule_order');
        }
    }

    private static function isEarlier(array $layout, int $sourceId, string $kind, int $targetId): bool
    {
        $sourcePage = null;
        $targetPage = null;
        foreach ($layout as $i => $page) {
            if (in_array($sourceId, $page['questions'], true)) {
                $sourcePage = $i;
            }
            if ($kind === 'page' ? $page['id'] === $targetId : in_array($targetId, $page['questions'], true)) {
                $targetPage = $i;
            }
        }
        return $sourcePage !== null && $targetPage !== null && $sourcePage < $targetPage;
    }

    /** AnswersLockedException if the target (the question, or any question of the page) has recorded answers. */
    private static function assertNotLocked(string $kind, int $targetId): void
    {
        if ($kind === 'question') {
            $answered = Questions::hasAnswers($targetId);
        } else {
            $stmt = db()->prepare('SELECT EXISTS (SELECT 1 FROM answers a JOIN questions q ON q.id = a.question_id WHERE q.page_id = ?)');
            $stmt->execute([$targetId]);
            $answered = (int) $stmt->fetchColumn() === 1;
        }
        if ($answered) {
            throw new AnswersLockedException('The target of the rule has answers: its rules are locked.');
        }
    }
}

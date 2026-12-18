<?php

declare(strict_types=1);

/*
 * Rules: which question groups (pages) and questions a respondent is asked, from the answers on earlier
 * pages. Pure functions, no database access (like survey_answers.php); the rules come from
 * SurveyRules::listForSurvey().
 *
 * A rule is one condition about one source question: ['source_question_id', 'source_type', 'operator',
 * 'value', 'group_no', 'target_page_id' | 'target_question_id']. A target without rules is always shown.
 * Rules of one target that share a group_no must all hold (AND); the target is shown if any group_no is
 * satisfied (OR).
 */

/** The operators of each question type of a source question. text and email: only whether it was answered. */
const SS_RULE_OPERATORS = [
    'single_choice' => ['equals', 'not_equals', 'answered', 'not_answered'],
    'multiselect' => ['includes', 'not_includes', 'answered', 'not_answered'],
    'integer' => ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'answered', 'not_answered'],
    'text' => ['answered', 'not_answered'],
    'email' => ['answered', 'not_answered'],
];
/** The operators that have no value. */
const SS_RULE_OPERATORS_WITHOUT_VALUE = ['answered', 'not_answered'];
/** The operators that compare numbers. */
const SS_RULE_OPERATORS_NUMERIC = ['gt', 'gte', 'lt', 'lte'];

/** The operators allowed for a source question of this type (empty for an unknown type). */
function survey_rule_operators(string $type): array
{
    return SS_RULE_OPERATORS[$type] ?? [];
}

/** True if $text is a whole number as an integer answer is stored (see survey_validate_answers()). */
function survey_rule_is_integer(string $text): bool
{
    return preg_match('/\A-?[0-9]{1,' . SS_INTEGER_ANSWER_DIGITS . '}\z/', $text) === 1;
}

/**
 * Does one condition hold for the answer given to its source question?
 *
 * $answer is what survey_validate_answers() stores: null (not answered), a string (text, email, integer,
 * the key of a single_choice) or a list of keys (multiselect). $asked says whether the source question was
 * asked at all (a question on a group that did not apply, or with a rule that did not hold, is not asked).
 *
 * A source that was not asked has no answer to look at, not even a blank one: only not_answered holds (it
 * is true: nothing was answered); every other operator is false, including not_equals and not_includes, so
 * a condition never shows something on account of a question the respondent never saw.
 *
 * A source that was asked and left blank: answered is false, not_answered is true; not_equals and
 * not_includes are the exact negation of equals and includes, so they are true; gt, gte, lt and lte are
 * false (there is nothing to compare). Numbers are compared as numbers, never as text ("10" is more than
 * "9"); a value that is not a number makes the comparison false, it never throws.
 */
function survey_rule_holds(string $operator, ?string $value, string $sourceType, string|array|null $answer, bool $asked): bool
{
    if (!$asked) {
        return $operator === 'not_answered';
    }
    if ($operator === 'answered') {
        return $answer !== null;
    }
    if ($operator === 'not_answered') {
        return $answer === null;
    }
    if (in_array($operator, ['equals', 'not_equals'], true)) {
        $equal = is_string($answer) && $value !== null && (
            $sourceType === 'integer'
                ? survey_rule_is_integer($answer) && survey_rule_is_integer($value) && (float) $answer === (float) $value
                : $answer === $value
        );
        return $operator === 'equals' ? $equal : !$equal;
    }
    if (in_array($operator, ['includes', 'not_includes'], true)) {
        $includes = is_array($answer) && $value !== null && in_array($value, $answer, true);
        return $operator === 'includes' ? $includes : !$includes;
    }
    if (in_array($operator, SS_RULE_OPERATORS_NUMERIC, true)) {
        if (!is_string($answer) || $value === null || !survey_rule_is_integer($answer) || !survey_rule_is_integer($value)) {
            return false;
        }
        $a = (float) $answer;
        $b = (float) $value;
        return match ($operator) {
            'gt' => $a > $b,
            'gte' => $a >= $b,
            'lt' => $a < $b,
            default => $a <= $b,
        };
    }
    return false; // an operator this code does not know: never shows anything on its account
}

/**
 * Is a target shown? $rules are the rules of that one target. No rules: shown. Otherwise at least one
 * group_no must have all its rules holding.
 *
 * @param list<array> $rules
 * @param array<int, string|list<string>> $answers the effective answers so far: question id => stored answer
 * @param array<int, bool> $asked question id => whether it was asked; a question missing from it counts as not asked
 */
function survey_rules_allow(array $rules, array $answers, array $asked): bool
{
    if ($rules === []) {
        return true;
    }
    $groups = [];
    foreach ($rules as $rule) {
        $holds = survey_rule_holds((string) $rule['operator'], $rule['value'] === null ? null : (string) $rule['value'], (string) $rule['source_type'], $answers[(int) $rule['source_question_id']] ?? null, $asked[(int) $rule['source_question_id']] ?? false);
        $groups[(int) $rule['group_no']] = ($groups[(int) $rule['group_no']] ?? true) && $holds;
    }
    return in_array(true, $groups, true);
}

/**
 * Validate a submission page by page, asking only what applies. For each page in order: if the page's rules
 * do not allow it, none of its questions is asked; otherwise each question whose own rules allow it is
 * validated by survey_validate_answers(). The rules look only at the answers that were really asked before,
 * and know which questions were asked: in a chain (C depends on B, and B is hidden by A) a condition on B
 * is false, except not_answered, because B was never asked (see survey_rule_holds()). What was submitted for a question that is not asked is dropped: it is
 * not validated, not required and not returned in 'answers'.
 *
 * @param list<array{id: int, questions: list<array>}> $pages the pages in order, each with its questions (options included)
 * @param list<array> $rules all rules of the survey
 * @param array $given the submitted q[] array
 * @return array{answers: array<int, string|list<string>>, values: array<int, string|list<string>>, errors: array<int, string>, asked: array<int, bool>}
 *   asked: question id => whether the respondent was asked it (every question of the survey is in it).
 */
function survey_validate_with_rules(array $pages, array $rules, array $given): array
{
    $byPage = [];
    $byQuestion = [];
    foreach ($rules as $rule) {
        if ($rule['target_page_id'] !== null) {
            $byPage[(int) $rule['target_page_id']][] = $rule;
        } else {
            $byQuestion[(int) $rule['target_question_id']][] = $rule;
        }
    }
    $answers = [];
    $errors = [];
    $asked = [];
    $everything = [];
    foreach ($pages as $page) {
        $pageShown = survey_rules_allow($byPage[(int) $page['id']] ?? [], $answers, $asked);
        $toAsk = [];
        foreach ($page['questions'] as $q) {
            $everything[] = $q;
            $shown = $pageShown && survey_rules_allow($byQuestion[(int) $q['id']] ?? [], $answers, $asked);
            $asked[(int) $q['id']] = $shown;
            if ($shown) {
                $toAsk[] = $q;
            }
        }
        // the questions of one page do not depend on each other (a rule looks at an earlier page), so the
        // answers of this page are added only once the whole page is validated
        $result = survey_validate_answers($toAsk, $given);
        $answers += $result['answers'];
        $errors += $result['errors'];
    }
    // what to show again: what was typed for every question, asked or not (the form shows them all)
    $values = survey_validate_answers($everything, $given)['values'];
    return ['answers' => $answers, 'values' => $values, 'errors' => $errors, 'asked' => $asked];
}

/**
 * The pages the respondent walks through: those with at least one question that was asked, in order. A page
 * whose questions are all hidden (by its own rule or by the rules of each question) is skipped, not shown empty.
 * This only reads what survey_validate_with_rules() already decided ('asked'); it decides nothing itself.
 *
 * @param list<array{id: int, questions: list<array>}> $pages the pages in order, each with its questions
 * @param array<int, bool> $asked question id => whether it was asked (from survey_validate_with_rules())
 * @return list<int> page ids on the path, in order
 */
function survey_pages_on_path(array $pages, array $asked): array
{
    $path = [];
    foreach ($pages as $page) {
        foreach ($page['questions'] as $q) {
            if ($asked[(int) $q['id']] ?? false) {
                $path[] = (int) $page['id'];
                break;
            }
        }
    }
    return $path;
}

/**
 * Where the respondent is on the path and how long it can still be: "Page N of M" if the length is fixed,
 * "Page N of up to M" if it is not. N counts the path pages up to and including the current one. Each later
 * page is *decided visible* (a question of it is asked now, and every rule that applies to it, its own or its
 * page's, has its source on a page before the current one, so the answer is known), or *undecided* (not
 * decided visible, and some rule that applies to it has its source on the current page or a later one: the
 * current page is still being answered, so its answers do not count yet), or hidden. min = N + decided visible, max = min + undecided.
 * Pure: it reads the layout, the rules and the walk's 'asked' map, and decides no visibility of its own.
 *
 * @param list<array{id: int, questions: list<array>}> $pages
 * @param list<array> $rules
 * @param array<int, bool> $asked question id => whether it was asked
 * @return array{n: int, min: int, max: int} n is 0 if the current page is not on the layout
 */
function survey_path_estimate(array $pages, array $rules, array $asked, int $currentPageId): array
{
    $index = [];
    $pageOfQuestion = [];
    foreach ($pages as $i => $page) {
        $index[(int) $page['id']] = $i;
        foreach ($page['questions'] as $q) {
            $pageOfQuestion[(int) $q['id']] = $i;
        }
    }
    if (!isset($index[$currentPageId])) {
        return ['n' => 0, 'min' => 0, 'max' => 0];
    }
    $now = $index[$currentPageId];
    $n = 0;
    foreach (survey_pages_on_path($pages, $asked) as $id) {
        if ($index[$id] <= $now) {
            $n++;
        }
    }
    // does a rule have its source on the current page or later? (not answered yet; an unknown source counts as not yet answered)
    $late = static fn (array $rule): bool => ($pageOfQuestion[(int) $rule['source_question_id']] ?? PHP_INT_MAX) >= $now;
    $lateOnPage = [];   // page index => a rule of the page, or of one of its questions, looks at a page not answered yet
    $lateOnQuestion = []; // question id => the same for the question's own rules
    $lateOnPageRule = []; // page index => the page's own rules look at a page not answered yet
    foreach ($rules as $rule) {
        if ($rule['target_page_id'] !== null) {
            $i = $index[(int) $rule['target_page_id']] ?? null;
            if ($i !== null && $late($rule)) {
                $lateOnPageRule[$i] = true;
                $lateOnPage[$i] = true;
            }
        } else {
            $qid = (int) $rule['target_question_id'];
            if (isset($pageOfQuestion[$qid]) && $late($rule)) {
                $lateOnQuestion[$qid] = true;
                $lateOnPage[$pageOfQuestion[$qid]] = true;
            }
        }
    }
    $decided = 0;
    $undecided = 0;
    foreach ($pages as $i => $page) {
        if ($i <= $now) {
            continue;
        }
        $sure = false;
        foreach ($page['questions'] as $q) {
            if (($asked[(int) $q['id']] ?? false) && !isset($lateOnPageRule[$i]) && !isset($lateOnQuestion[(int) $q['id']])) {
                $sure = true;
                break;
            }
        }
        if ($sure) {
            $decided++;
        } elseif (isset($lateOnPage[$i])) {
            $undecided++;
        }
    }
    return ['n' => $n, 'min' => $n + $decided, 'max' => $n + $decided + $undecided];
}

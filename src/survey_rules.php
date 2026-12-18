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
 * The rules of one target in words, for the note the respondent reads ("“Q” is “Yes” and …, or …"), in the
 * display language. Plain text: escape it where it is printed. '' if there are no rules.
 *
 * @param list<array> $rules the rules of one target
 * @param array<int, array> $shownById the questions with 'prompt' and, for choices, options with 'key' and 'label'
 */
function survey_rules_describe(array $rules, array $shownById): string
{
    $groups = [];
    foreach ($rules as $rule) {
        $question = $shownById[(int) $rule['source_question_id']] ?? ['prompt' => '', 'options' => []];
        $value = (string) ($rule['value'] ?? '');
        foreach ($question['options'] as $option) {
            if ($option['key'] === $value) {
                $value = (string) $option['label'];
            }
        }
        $groups[(int) $rule['group_no']][] = tr('survey.rule_cond_' . $rule['operator'], ['{question}' => (string) $question['prompt'], '{value}' => $value]);
    }
    ksort($groups);
    $parts = array_map(static fn (array $conditions): string => implode(tr('survey.rule_and'), $conditions), array_values($groups));
    return implode(tr('survey.rule_or'), $parts);
}

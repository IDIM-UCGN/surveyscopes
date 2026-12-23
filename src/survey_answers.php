<?php

declare(strict_types=1);

/*
 * Checking the answers to a survey: one function for every question type. It takes the questions
 * (Questions::listForSurvey(), options included) and the submitted fields and returns what may be
 * stored, what to show again, and an error per question. No database access here.
 */

/** An e-mail answer is at most this long (the longest address SMTP allows). */
const SS_EMAIL_ANSWER_MAX = 254;
/** A line answer (one line of text: a name, a postcode, any short identifier) is at most this many characters. */
const SS_LINE_ANSWER_MAX = 255;
/** An integer answer has at most this many digits (fits PHP's int on 64 bit). */
const SS_INTEGER_ANSWER_DIGITS = 15;

/**
 * Validate the answers of one submission. A 'line' answer is one line of text kept as typed (inner white space
 * made single): never read as a number, so "01067" stays "01067".
 *
 * @param list<array> $questions the questions to check (only these are looked at; unknown field names are ignored)
 * @param array $given the submitted q[] array: question id => string (multiselect: list of strings)
 * @return array{answers: array<int, string|list<string>>, values: array<int, string|list<string>>, errors: array<int, string>}
 *   answers: question id => what to store, only answered questions. text, email, line, integer and single_choice give a string
 *     (single_choice: the option key); multiselect gives the list of chosen option keys, in the order of the options.
 *   values: what to show again in the form (as typed, cut to a safe length).
 *   errors: question id => message key ('survey.required_missing', 'survey.invalid_answer', 'survey.invalid_email',
 *     'survey.invalid_integer', 'survey.invalid_choice').
 */
function survey_validate_answers(array $questions, array $given): array
{
    $answers = [];
    $values = [];
    $errors = [];
    foreach ($questions as $q) {
        $id = (int) $q['id'];
        $raw = $given[(string) $id] ?? null;
        $required = (bool) $q['required'];
        $type = (string) $q['type'];
        $answer = null; // string, list<string> or null (not answered)

        if ($type === 'multiselect') {
            $list = is_array($raw) ? array_values(array_filter($raw, 'is_string')) : (is_string($raw) && $raw !== '' ? [$raw] : []);
            $values[$id] = array_map(static fn (string $v): string => mb_substr($v, 0, 64, 'UTF-8'), array_slice($list, 0, 200));
            $keys = array_column($q['options'] ?? [], 'key');
            if (array_diff($list, $keys) !== [] || is_array($raw) && count($raw) !== count($list)) {
                $errors[$id] = 'survey.invalid_choice';
                continue;
            }
            // in the order of the options, each at most once
            $chosen = array_values(array_filter($keys, static fn (string $k): bool => in_array($k, $list, true)));
            $answer = $chosen === [] ? null : $chosen;
        } else {
            $text = is_string($raw) ? $raw : '';
            $values[$id] = mb_substr($text, 0, SS_ANSWER_MAX + 1, 'UTF-8');
            try {
                if ($type === 'text') {
                    $answer = survey_clean_text($text, SS_ANSWER_MAX);
                } elseif ($type === 'line') {
                    $answer = survey_clean_line($text, SS_LINE_ANSWER_MAX); // too long or not UTF-8: survey.invalid_answer below
                } elseif ($type === 'email') {
                    try {
                        $answer = survey_clean_line($text, SS_EMAIL_ANSWER_MAX);
                    } catch (InvalidArgumentException) { // too long, or not UTF-8: no address
                        $errors[$id] = 'survey.invalid_email';
                        continue;
                    }
                    if ($answer !== null && !survey_is_email($answer)) {
                        $errors[$id] = 'survey.invalid_email';
                        continue;
                    }
                } elseif ($type === 'integer') {
                    $trimmed = trim($text);
                    if ($trimmed !== '') {
                        if (preg_match('/\A-?[0-9]{1,' . SS_INTEGER_ANSWER_DIGITS . '}\z/', $trimmed) !== 1) {
                            $errors[$id] = 'survey.invalid_integer';
                            continue;
                        }
                        $answer = (string) (int) $trimmed; // "007" and "-0" are stored as 7 and 0
                    }
                } elseif ($type === 'single_choice') {
                    if ($text !== '') {
                        if (!in_array($text, array_column($q['options'] ?? [], 'key'), true)) {
                            $errors[$id] = 'survey.invalid_choice';
                            continue;
                        }
                        $answer = $text;
                    }
                } else {
                    throw new InvalidArgumentException('Unknown question type.');
                }
            } catch (InvalidArgumentException) {
                $errors[$id] = 'survey.invalid_answer';
                continue;
            }
        }
        if ($answer === null) {
            if ($required) {
                $errors[$id] = 'survey.required_missing';
            }
            continue;
        }
        $answers[$id] = $answer;
    }
    return ['answers' => $answers, 'values' => $values, 'errors' => $errors];
}

/** True if $value looks like one e-mail address (what a browser accepts, plus a dot in the domain, ASCII only). */
function survey_is_email(string $value): bool
{
    return strlen($value) <= SS_EMAIL_ANSWER_MAX
        && preg_match('/\A[\x21-\x7e]+@[\x21-\x7e]+\z/', $value) === 1
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * The message for the whole form when several questions have errors: a wrong value is reported
 * before a missing one.
 *
 * @param array<int, string> $errors from survey_validate_answers()
 */
function survey_first_error(array $errors): ?string
{
    foreach ($errors as $key) {
        if ($key !== 'survey.required_missing') {
            return $key;
        }
    }
    return $errors === [] ? null : 'survey.required_missing';
}

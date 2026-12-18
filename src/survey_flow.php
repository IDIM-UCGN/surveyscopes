<?php

declare(strict_types=1);

/*
 * The navigation of a paged survey (a survey with rules): one function, pure, no I/O. survey.php reads the
 * request, calls it, and renders what it says. Visibility is not decided here: every request runs
 * survey_validate_with_rules() over all pages (the same walk as for a single-page form) and the path is read
 * from its 'asked' map (survey_pages_on_path()), so "which page is next" can never disagree with "which
 * questions apply".
 */

/**
 * What to do after one request of the paged flow.
 *
 * $nav: 'next' (default for anything unknown), 'back', 'goto:<page id>' (from the review step) or 'submit'.
 * Only 'next' and 'back' take answers from $posted, and only for the questions of $currentPage: whatever else
 * was posted (a forged field of another page) is ignored. A question of the current page that is not in
 * $posted is cleared (an unticked box sends nothing).
 *
 * @param list<array{id: int, questions: list<array>}> $pages the pages in order, each with its questions (options included)
 * @param list<array> $rules all rules of the survey
 * @param array<int, string|list<string>> $stateAnswers the answers of the signed state
 * @param array $posted the submitted q[] array
 * @return array{show: string, page: int, answers: array<int, string|list<string>>, values: array<int, string|list<string>>, errors: array<int, string>, refused: bool, asked: array<int, bool>}
 *   show: 'page' (page: the page to show), 'review' or 'submit' (answers: what to store).
 *   answers: for 'page' and 'review' what the next state carries (on a refusal: the old answers, unchanged);
 *   for 'submit' the answers to store. values: what to show in the form again. errors: only the questions of the
 *   page that is shown. refused: the request was not accepted (the page is shown again, with errors).
 */
function survey_flow_advance(array $pages, array $rules, array $stateAnswers, int $currentPage, string $nav, array $posted): array
{
    $pageIds = [];
    $questionsOf = [];
    foreach ($pages as $i => $page) {
        $pageIds[$i] = (int) $page['id'];
        $questionsOf[(int) $page['id']] = array_map(static fn (array $q): int => (int) $q['id'], $page['questions']);
    }
    $position = array_flip($pageIds); // page id => index in the layout
    $known = isset($position[$currentPage]);
    $kind = $nav === 'back' || $nav === 'submit' || str_starts_with($nav, 'goto:') ? $nav : 'next';

    $given = $stateAnswers;
    if ($known && ($kind === 'next' || $kind === 'back')) {
        foreach ($questionsOf[$currentPage] as $qid) {
            if (array_key_exists((string) $qid, $posted)) {
                $given[$qid] = $posted[(string) $qid];
            } else {
                unset($given[$qid]);
            }
        }
    }
    $walk = survey_validate_with_rules($pages, $rules, $given);
    $path = survey_pages_on_path($pages, $walk['asked']);
    $out = static fn (string $show, int $page, array $answers, bool $refused = false): array => [
        'show' => $show, 'page' => $page, 'answers' => $answers, 'values' => $walk['values'],
        'errors' => $refused ? array_intersect_key($walk['errors'], array_flip($questionsOf[$page] ?? [])) : [],
        'refused' => $refused, 'asked' => $walk['asked'],
    ];
    $first = $path[0] ?? ($pageIds[0] ?? 0);
    $here = $known ? $position[$currentPage] : -1;
    $before = null;
    $after = null;
    foreach ($path as $id) {
        if ($position[$id] < $here) {
            $before = $id;
        } elseif ($position[$id] > $here && $after === null) {
            $after = $id;
        }
    }

    if ($kind === 'submit') {
        foreach ($path as $id) { // the first page with an answer that does not hold (a changed survey, a stale state)
            if (array_intersect($questionsOf[$id], array_keys($walk['errors'])) !== []) {
                return $out('page', $id, $stateAnswers, true);
            }
        }
        return $out('submit', (int) end($path), $walk['answers']);
    }
    if (str_starts_with($kind, 'goto:')) {
        $id = (int) substr($kind, 5);
        return $out('page', in_array($id, $path, true) ? $id : $first, $walk['answers']);
    }
    if (!$known) { // the page is gone from the survey: start again, with what is still valid
        return $out('page', $first, $walk['answers']);
    }
    if ($kind === 'back') {
        return $out('page', $before ?? $currentPage, $walk['answers']);
    }
    $errors = array_intersect_key($walk['errors'], array_flip($questionsOf[$currentPage]));
    if ($errors !== []) {
        return $out('page', $currentPage, $stateAnswers, true);
    }
    return $after !== null ? $out('page', $after, $walk['answers']) : $out('review', (int) end($path), $walk['answers']);
}

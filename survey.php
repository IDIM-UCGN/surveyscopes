<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';

// /<lang>/survey/<slug>: the slug is a long random string (public and secret links alike).
$slug = is_string($_GET['slug'] ?? null) && preg_match('/\A[a-z0-9-]{1,64}\z/', (string) $_GET['slug']) === 1 ? (string) $_GET['slug'] : null;
page($slug !== null ? 'survey/' . $slug : 'survey');
$survey = $slug !== null && db_configured() ? Surveys::findBySlug($slug) : null;
if ($survey === null) {
    not_found();
}

$identified = $survey['answer_mode'] === 'identified';
$secret = !$survey['is_public'];
$open = $survey['status'] === 'open';
$self = url('survey/' . $slug);

// Secret-link surveys must not leak their address to other sites or to search engines.
// (Apache's own Referrer-Policy header may replace the header below; the page also carries a <meta> tag.)
if ($secret) {
    header('Referrer-Policy: no-referrer');
}
$page = [
    'noIndex' => $secret || !$open,
    'noFollow' => $secret || !$open,
    'noReferrer' => $secret,
    'survey' => $survey,
];

if (!$open) {
    render('survey', $page + ['pageTitle' => tr('survey.unavailable_title'), 'state' => 'unavailable']);
    exit;
}

// An identified survey needs a signed-in user; any user may answer, a member or not (registration
// only proves a mailbox). After the login the user comes back here (see safe_next_path()).
$user = null;
if ($identified) {
    $user = current_user();
    if ($user === null) {
        header('Cache-Control: no-store');
        header('Location: ' . url('login') . '?next=' . rawurlencode($self), true, 302);
        exit;
    }
    // An invited-only survey: only a user whose address belongs to an invited member (checked for
    // GET and POST alike, before anything is shown or stored).
    if ($survey['invited_only'] && ($user['member_id'] === null || !SurveyInvitations::isInvited($survey['id'], (int) $user['member_id']))) {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['pageTitle' => tr('survey.not_invited_title'), 'state' => 'not_invited', 'noIndex' => true, 'noFollow' => true]), 403);
        exit;
    }
}

$translations = Surveys::translations($survey['id']);
$locale = survey_display_locale($survey, $translations, lang());
$text = $translations[$locale] ?? ['title' => '', 'description' => ''];
$questions = Questions::listForSurvey($survey['id']);
// Texts in the display language, else in the survey's own language.
// $mixed: some text of this page was not available in $locale and is shown in the survey's own language.
$mixed = false;
$inLocale = static function (array $byLocale) use ($locale, $survey, &$mixed): string {
    if (isset($byLocale[$locale])) {
        return (string) $byLocale[$locale];
    }
    $mixed = $mixed || ($locale !== $survey['default_locale'] && isset($byLocale[$survey['default_locale']]));
    return (string) ($byLocale[$survey['default_locale']] ?? '');
};
$shown = array_map(static fn (array $q): array => $q + ['prompt' => $inLocale($q['prompts'])], $questions);
foreach ($shown as $i => $q) {
    $shown[$i]['options'] = array_map(static fn (array $o): array => $o + ['label' => $inLocale($o['labels']) ?: $o['key']], $q['options']);
}
// Rules: which pages (question groups) and questions apply only under a condition. A survey that has rules is
// answered page by page (paged mode: signed state, only the pages that apply, a review step); one without rules
// stays on one scrolling page as always. Either way the server decides what applies, with the same walk
// (survey_validate_with_rules()).
$rules = SurveyRules::listForSurvey($survey['id']);
$paged = $rules !== [];
// The pages with their questions, in order; a page without questions is left out.
$surveyPages = [];
foreach (SurveyPages::listForSurvey($survey['id']) as $p) {
    $onPage = array_values(array_filter($shown, static fn (array $q): bool => $q['page_id'] === $p['id']));
    if ($onPage !== []) {
        $surveyPages[] = ['id' => $p['id'], 'title' => $inLocale($p['titles']), 'intro' => $inLocale($p['intros']), 'questions' => $onPage];
    }
}
// The same pages with their raw questions (options by key), what the rules are evaluated against.
$rulePages = array_map(static fn (array $p): array => ['id' => $p['id'], 'questions' => array_values(array_filter($questions, static fn (array $q): bool => $q['page_id'] === $p['id']))], $surveyPages);
// Does the survey open on an introduction? Decided once, here, for the plain address of both kinds of survey.
$hasIntro = $questions !== [] && $text['description'] !== '';
$page += [
    'pageTitle' => $text['title'],
    'pageDescription' => $text['description'],
    'text' => $text,
    'questions' => $shown,
    'surveyPages' => $surveyPages,
    'fieldErrors' => [],
    'fallbackLocale' => $locale !== lang() ? $locale : null,
    'mixedLanguage' => $locale === lang() && $mixed ? (string) $survey['default_locale'] : null, // the whole-survey notice covers the other case
    'identified' => $identified,
    'action' => $self,
    'values' => [],
    'error' => null,
    'notice' => null,
    'stateField' => null,
    'stepView' => null,
    'review' => null,
];
// One response per person in an identified survey, whether they answered as a basic user or as a member
// (an address added as a member later is still the same person): a second visit gets a neutral message.
$already = $identified && Responses::hasResponded($survey['id'], (int) $user['id'], $user['member_id']);
$renderAlready = static function () use ($page): never {
    header('Cache-Control: no-store');
    render('survey', array_replace($page, ['pageTitle' => tr('survey.already_title'), 'state' => 'already', 'noIndex' => true, 'noFollow' => true]));
    exit;
};
// Anonymous visitors get no cookie, so their form carries a signed token instead of the session CSRF token.
$formToken = $identified ? null : survey_form_token($slug);
if (!$identified && $formToken === null) {
    app_log('survey: app_key missing or too short, anonymous surveys are unavailable');
    render('survey', array_replace($page, ['pageTitle' => tr('survey.unavailable_title'), 'state' => 'unavailable']));
    exit;
}

// Storing the answers (one place for both kinds of survey): the response, or a neutral message if the person was
// faster in a parallel request, or "unavailable" if the survey was closed or changed meanwhile.
$store = static function (array $answers) use ($survey, $identified, $user, $locale, $page, $self, $renderAlready): never {
    $id = Responses::submit($survey['id'], $identified ? (int) $user['id'] : null, $identified ? $user['member_id'] : null, $locale, $answers);
    if ($id === null && $identified && Responses::hasResponded($survey['id'], (int) $user['id'], $user['member_id'])) {
        $renderAlready(); // a parallel request of the same person was faster
    }
    if ($id === null) { // closed or changed meanwhile
        render('survey', array_replace($page, ['pageTitle' => tr('survey.unavailable_title'), 'state' => 'unavailable']));
        exit;
    }
    header('Location: ' . $self . '?thanks=1', true, 303);
    exit;
};

// Paged mode (a survey with rules). The state of the respondent travels in a signed field (src/survey_state.php),
// the navigation is src/survey_flow.php. Every response is rendered by this closure; $old is the state the request
// came with (page and answers), shown again if the new one cannot be made.
$stateUser = $identified ? (int) $user['id'] : 0;
$renderPaged = static function (array $flow, int $status, ?string $error, ?string $notice, array $old) use ($page, $paged, $slug, $stateUser, $surveyPages, $rulePages, $rules, $formToken): never {
    header('Cache-Control: no-store');
    $field = survey_state_encode($slug, $stateUser, $flow['page'], $flow['answers']);
    if ($field === null) { // over the size cap (or no key): do not go on, show the page the respondent was on
        $flow = ['show' => 'page', 'page' => $old['page'], 'answers' => $old['answers'], 'errors' => [], 'asked' => $flow['asked']] + $flow;
        $error = 'survey.state_too_large';
        $status = 422;
        $field = survey_state_encode($slug, $stateUser, $flow['page'], $flow['answers']);
    }
    if ($field === null) {
        render('survey', array_replace($page, ['pageTitle' => tr('survey.unavailable_title'), 'state' => 'unavailable']));
        exit;
    }
    $path = survey_pages_on_path($rulePages, $flow['asked']);
    $data = ['formToken' => $formToken, 'stateField' => $field, 'error' => $error, 'notice' => $notice, 'values' => $flow['values'], 'fieldErrors' => $flow['errors']];
    if ($flow['show'] === 'review') {
        $review = [];
        foreach ($surveyPages as $sp) {
            if (!in_array($sp['id'], $path, true)) {
                continue;
            }
            $items = [];
            foreach ($sp['questions'] as $q) {
                if (!($flow['asked'][$q['id']] ?? false)) {
                    continue;
                }
                $answer = $flow['answers'][$q['id']] ?? null;
                $labels = array_column($q['options'], 'label', 'key');
                $lines = $answer === null ? [] : (is_array($answer) ? array_map(static fn (string $k): string => $labels[$k] ?? $k, $answer) : [$q['type'] === 'single_choice' ? ($labels[$answer] ?? $answer) : $answer]);
                $items[] = ['prompt' => $q['prompt'], 'lines' => $lines, 'multiline' => $q['type'] === 'text'];
            }
            $review[] = ['id' => $sp['id'], 'n' => array_search($sp['id'], $path, true) + 1, 'title' => $sp['title'], 'items' => $items];
        }
        render('survey', array_replace($page, $data, ['state' => 'review', 'review' => $review]), $status);
        exit;
    }
    // the page to show, with only the questions that apply (a question of it can be hidden by its own rule)
    $one = array_values(array_filter($surveyPages, static fn (array $sp): bool => $sp['id'] === $flow['page']));
    foreach ($one as $i => $sp) {
        $one[$i]['questions'] = array_values(array_filter($sp['questions'], static fn (array $q): bool => $flow['asked'][$q['id']] ?? false));
    }
    $estimate = survey_path_estimate($rulePages, $rules, $flow['asked'], $flow['page']);
    $stepView = ['n' => $estimate['n'], 'min' => $estimate['min'], 'max' => $estimate['max'], 'first' => ($path[0] ?? null) === $flow['page'], 'last' => ($path === [] ? null : end($path)) === $flow['page']];
    render('survey', array_replace($page, $data, ['state' => 'step', 'surveyPages' => $one, 'stepView' => $stepView]), $status);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $validToken = $identified ? csrf_verify() : survey_form_verify($slug, $_POST['_form'] ?? null);
    if (!$validToken) {
        header('Cache-Control: no-store');
        render('400', ['pageTitle' => tr('400.title'), 'noIndex' => true, 'noFollow' => true], 400);
        exit;
    }
    // A step of the paged flow, but the survey has no rules any more (an administrator removed the last one while
    // the respondent was answering): it carries only one page of answers and must not be taken as a whole
    // submission. Start again on the single page, with a notice.
    if (!$paged && isset($_POST['_state'])) {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'notice' => 'survey.state_restart']), 200);
        exit;
    }
    // The form ends with _end. If it is missing, PHP cut the request off (max_input_vars) and answers are lost:
    // refuse before anything is counted or stored (this also keeps the throttle untouched).
    if (!$paged && ($_POST['_end'] ?? null) !== '1') {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'error' => 'survey.submit_incomplete']), 422);
        exit;
    }
    if ($already) {
        $renderAlready();
    }
    if ($paged) {
        // One step of the paged flow. A state that is missing, forged, expired or from another survey or user is
        // not trusted: the respondent starts again on the first page (with what is said in the notice). A refused
        // answer is never a restart: the page is shown again, with the errors and what was typed.
        $state = survey_state_decode($slug, $stateUser, $_POST['_state'] ?? null);
        if ($state === null) {
            $flow = survey_flow_advance($rulePages, $rules, [], 0, 'next', []);
            $renderPaged($flow, 200, null, 'survey.state_restart', ['page' => 0, 'answers' => []]);
        }
        $old = ['page' => $state['page'], 'answers' => $state['answers']];
        if (($_POST['_end'] ?? null) !== '1') { // the request was cut off: nothing of it is used
            $flow = survey_flow_advance($rulePages, $rules, $state['answers'], $state['page'], 'goto:' . $state['page'], []);
            $renderPaged($flow, 422, 'survey.submit_incomplete', null, $old);
        }
        $nav = is_string($_POST['nav'] ?? null) ? $_POST['nav'] : 'next';
        $flow = survey_flow_advance($rulePages, $rules, $state['answers'], $state['page'], $nav, is_array($_POST['q'] ?? null) ? $_POST['q'] : []);
        if ($flow['show'] === 'submit') {
            // Only the final submission counts for the throttle (the steps before it store nothing).
            if (!$identified && survey_submission_throttled()) {
                $flow['show'] = 'review';
                $renderPaged($flow, 429, 'survey.throttled', null, $old);
            }
            $store($flow['answers']);
        }
        $renderPaged($flow, $flow['refused'] ? 422 : 200, $flow['refused'] ? survey_first_error($flow['errors']) : null, null, $old);
    }
    if (!$identified && survey_submission_throttled()) {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'error' => 'survey.throttled']), 429);
        exit;
    }

    // Only what applies to this respondent is asked: a page or question whose rules do not allow it is not
    // required, not validated, and whatever was sent for it is dropped (never stored).
    $result = survey_validate_with_rules($rulePages, $rules, is_array($_POST['q'] ?? null) ? $_POST['q'] : []);
    $error = survey_first_error($result['errors']);
    if ($error !== null) {
        // Shown again with what was typed (no redirect: visitors of anonymous surveys have no session to carry it).
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'error' => $error, 'values' => $result['values'], 'fieldErrors' => $result['errors']]), 422);
        exit;
    }
    $store($result['answers']);
}

if ($already && !isset($_GET['thanks'])) {
    $renderAlready();
}
if (isset($_GET['thanks'])) {
    render('survey', array_replace($page, ['pageTitle' => tr('survey.thanks_title'), 'state' => 'thanks', 'noIndex' => true, 'noFollow' => true]));
    exit;
}
// A survey with a description opens on an introduction: title, description and a Participate button that leads
// to the questions (?start=1). Without a description there is nothing to introduce, so the plain address shows the
// questions (maintainer decision, 18.12.2026: keep it simple). The introduction is not a step of the survey (it is
// not one of the pages counted in "Page N of M"). A refused submission above goes straight back to the questions.
if ($hasIntro && !isset($_GET['start'])) {
    render('survey', array_replace($page, ['state' => 'intro', 'startUrl' => $self . '?start=1']));
    exit;
}
if ($paged) { // no state yet: the first page of the path (the plain address and ?start=1 are the same page)
    $renderPaged(survey_flow_advance($rulePages, $rules, [], 0, 'next', []), 200, null, null, ['page' => 0, 'answers' => []]);
}
render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken]));

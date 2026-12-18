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
// answered page by page (paged mode: a draft on the server, only the pages that apply, a review step); one without rules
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
    'stepView' => null,
    'review' => null,
    'backUrl' => null,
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
// faster in a parallel request, or "unavailable" if the survey was closed or changed meanwhile. A paged survey's
// draft is deleted once the response exists.
$store = static function (array $answers, ?int $draftId = null) use ($survey, $identified, $user, $locale, $page, $self, $renderAlready): never {
    $id = Responses::submit($survey['id'], $identified ? (int) $user['id'] : null, $identified ? $user['member_id'] : null, $locale, $answers);
    if ($id !== null && $draftId !== null) {
        SurveyDrafts::delete($draftId);
    }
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

// Paged mode (a survey with rules): one page per address. The answers given so far are kept on the server in a
// draft (SurveyDrafts); the address carries its random token, ?d=<token>&p=<page id> for a page and
// ?d=<token>&review=1 for the review. Every accepted step saves the draft and redirects (303) to the address of
// the next page, so the browser's own Back and reload work like on any page. The navigation is survey_flow_advance().
$draftToken = SurveyDrafts::isToken($_GET['d'] ?? null) ? (string) $_GET['d'] : null;
$draftUser = $identified ? (int) $user['id'] : null;
$draft = $paged && $draftToken !== null ? SurveyDrafts::find($survey['id'], $draftUser, $draftToken) : null;
$pageParam = is_string($_GET['p'] ?? null) && preg_match('/\A[0-9]{1,10}\z/', (string) $_GET['p']) === 1 ? (int) $_GET['p'] : null;
$stepUrl = static function (?string $token, ?int $pageId, bool $review = false) use ($self): string {
    $query = http_build_query(array_filter(['d' => $token, 'p' => $pageId, 'review' => $review ? '1' : null], static fn ($v): bool => $v !== null));
    return $self . ($query === '' ? '' : '?' . $query);
};
$pagedHeaders = static function (): void {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer'); // the address carries the draft token
};
// One page of the flow, with only the questions that apply to this respondent.
$renderStep = static function (array $asked, int $pageId, ?string $token, array $values, array $errors = [], int $status = 200, ?string $error = null, ?string $notice = null) use ($page, $surveyPages, $rulePages, $formToken, $stepUrl, $pagedHeaders): never {
    $pagedHeaders();
    $path = survey_pages_on_path($rulePages, $asked);
    $at = array_search($pageId, $path, true);
    $at = $at === false ? 0 : $at;
    $one = array_values(array_filter($surveyPages, static fn (array $sp): bool => $sp['id'] === $pageId));
    foreach ($one as $i => $sp) {
        $one[$i]['questions'] = array_values(array_filter($sp['questions'], static fn (array $q): bool => $asked[$q['id']] ?? false));
    }
    render('survey', array_replace($page, [
        'state' => 'step', 'formToken' => $formToken, 'action' => $stepUrl($token, $pageId), 'surveyPages' => $one,
        'stepView' => ['n' => $at + 1, 'first' => $at === 0, 'last' => $at === count($path) - 1],
        'values' => $values, 'fieldErrors' => $errors, 'error' => $error, 'notice' => $notice, 'noIndex' => true, 'noFollow' => true, 'noReferrer' => true,
    ]), $status);
    exit;
};
// The review: every page on the path with its answers, a Change link per page, and the button that sends them.
$renderReview = static function (array $asked, array $answers, string $token, int $status = 200, ?string $error = null) use ($page, $surveyPages, $rulePages, $formToken, $stepUrl, $pagedHeaders): never {
    $pagedHeaders();
    $path = survey_pages_on_path($rulePages, $asked);
    $review = [];
    foreach ($surveyPages as $sp) {
        if (!in_array($sp['id'], $path, true)) {
            continue;
        }
        $items = [];
        foreach ($sp['questions'] as $q) {
            if (!($asked[$q['id']] ?? false)) {
                continue;
            }
            $answer = $answers[$q['id']] ?? null;
            $labels = array_column($q['options'], 'label', 'key');
            $lines = $answer === null ? [] : (is_array($answer) ? array_map(static fn (string $k): string => $labels[$k] ?? $k, $answer) : [$q['type'] === 'single_choice' ? ($labels[$answer] ?? $answer) : $answer]);
            $items[] = ['prompt' => $q['prompt'], 'lines' => $lines, 'multiline' => $q['type'] === 'text'];
        }
        $review[] = ['n' => array_search($sp['id'], $path, true) + 1, 'title' => $sp['title'], 'items' => $items, 'change' => $stepUrl($token, $sp['id'])];
    }
    render('survey', array_replace($page, [
        'state' => 'review', 'formToken' => $formToken, 'action' => $stepUrl($token, null, true), 'review' => $review,
        'backUrl' => $path === [] ? null : $stepUrl($token, (int) end($path)),
        'error' => $error, 'noIndex' => true, 'noFollow' => true, 'noReferrer' => true,
    ]), $status);
    exit;
};
// The first page, without a draft: a fresh start (with a notice if a draft was expected but is not there).
$renderStart = static function (?string $notice = null) use ($rulePages, $rules, $renderStep): never {
    $walk = survey_validate_with_rules($rulePages, $rules, []);
    $path = survey_pages_on_path($rulePages, $walk['asked']);
    $renderStep($walk['asked'], (int) ($path[0] ?? ($rulePages[0]['id'] ?? 0)), null, [], [], 200, null, $notice);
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
    if (!$paged && (isset($_GET['d']) || $pageParam !== null || isset($_GET['review']))) {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'notice' => 'survey.state_restart']), 200);
        exit;
    }
    if ($already) {
        $renderAlready();
    }
    if ($paged) {
        // A draft that is expired, or of another survey or user, is not there: start again with a notice. So does a
        // post without a page (the single-page form, opened before the survey got its first rule).
        $isReview = isset($_GET['review']);
        if ((isset($_GET['d']) && $draft === null) || ($isReview && $draft === null) || (!$isReview && $pageParam === null)) {
            $renderStart('survey.state_restart');
        }
        $saved = $draft['answers'] ?? [];
        $before = survey_validate_with_rules($rulePages, $rules, $saved);
        $path = survey_pages_on_path($rulePages, $before['asked']);
        $current = $isReview ? (int) end($path) : (int) $pageParam;
        // The form ends with _end. If it is missing, PHP cut the request off (max_input_vars): nothing of it is used.
        if (($_POST['_end'] ?? null) !== '1') {
            if ($isReview) {
                $renderReview($before['asked'], $before['answers'], (string) $draftToken, 422, 'survey.submit_incomplete');
            }
            $renderStep($before['asked'], in_array($current, $path, true) ? $current : (int) ($path[0] ?? 0), $draftToken, $before['values'], [], 422, 'survey.submit_incomplete');
        }
        $nav = $isReview ? 'submit' : (($_POST['nav'] ?? null) === 'back' ? 'back' : 'next');
        $flow = survey_flow_advance($rulePages, $rules, $saved, $current, $nav, is_array($_POST['q'] ?? null) ? $_POST['q'] : []);
        if ($flow['refused']) { // the page is shown again with what was typed; the draft does not change
            $renderStep($flow['asked'], $flow['page'], $draftToken, $flow['values'], $flow['errors'], 422, survey_first_error($flow['errors']));
        }
        if ($flow['show'] === 'submit') {
            // Only the final submission counts for the throttle (the steps before it store no response).
            if (!$identified && survey_submission_throttled()) {
                $renderReview($flow['asked'], $flow['answers'], (string) $draftToken, 429, 'survey.throttled');
            }
            $store($flow['answers'], $draft['id']);
        }
        if ($draft === null) {
            $draftToken = SurveyDrafts::create($survey['id'], $draftUser, $flow['answers']);
        } else {
            SurveyDrafts::save($draft['id'], $flow['answers']);
        }
        $pagedHeaders();
        header('Location: ' . ($flow['show'] === 'review' ? $stepUrl($draftToken, null, true) : $stepUrl($draftToken, $flow['page'])), true, 303);
        exit;
    }
    // The form ends with _end. If it is missing, PHP cut the request off (max_input_vars) and answers are lost:
    // refuse before anything is counted or stored (this also keeps the throttle untouched).
    if (($_POST['_end'] ?? null) !== '1') {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'error' => 'survey.submit_incomplete']), 422);
        exit;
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
// not one of the pages counted in "Page N"). The addresses of a paged survey's pages never show it.
if ($hasIntro && !isset($_GET['start']) && !isset($_GET['d']) && $pageParam === null && !isset($_GET['review'])) {
    render('survey', array_replace($page, ['state' => 'intro', 'startUrl' => $self . '?start=1']));
    exit;
}
if ($paged) {
    if (isset($_GET['d']) && $draft === null) { // expired, unknown, or of another user: start again, with a notice
        $renderStart('survey.state_restart');
    }
    if ($draft === null) { // not started yet: the first page (the plain address and ?start=1 are the same page)
        $renderStart();
    }
    $walk = survey_validate_with_rules($rulePages, $rules, $draft['answers']);
    if (isset($_GET['review'])) {
        $renderReview($walk['asked'], $walk['answers'], (string) $draftToken);
    }
    $path = survey_pages_on_path($rulePages, $walk['asked']);
    // a page that is not on the path (any more) shows the first page
    $renderStep($walk['asked'], in_array($pageParam, $path, true) ? (int) $pageParam : (int) ($path[0] ?? 0), $draftToken, $walk['values']);
}
render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken]));

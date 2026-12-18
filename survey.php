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
// Rules: which pages (question groups) and questions apply only under a condition. Everything is on the one
// screen, so a conditional page or question carries a note in words; what applies is decided on submit
// (survey_validate_with_rules()). A conditional question never gets the browser's "required" (it may not apply).
$rules = SurveyRules::listForSurvey($survey['id']);
$shownById = array_column($shown, null, 'id');
// The pages with their questions, in order; a page without questions is left out.
$surveyPages = [];
foreach (SurveyPages::listForSurvey($survey['id']) as $p) {
    $onPage = array_values(array_filter($shown, static fn (array $q): bool => $q['page_id'] === $p['id']));
    if ($onPage !== []) {
        $pageNote = survey_rules_describe(SurveyRules::forTarget($rules, 'page', $p['id']), $shownById);
        foreach ($onPage as $i => $q) {
            $ownNote = survey_rules_describe(SurveyRules::forTarget($rules, 'question', $q['id']), $shownById);
            $onPage[$i]['conditional'] = $pageNote !== '' || $ownNote !== '';
            $onPage[$i]['note'] = $ownNote === '' ? '' : tr($q['required'] ? 'survey.rule_applies_required' : 'survey.rule_applies', ['{condition}' => $ownNote]);
        }
        $pageHasRequired = in_array(true, array_column($onPage, 'required'), true);
        $surveyPages[] = ['id' => $p['id'], 'title' => $inLocale($p['titles']), 'intro' => $inLocale($p['intros']), 'questions' => $onPage,
            'note' => $pageNote === '' ? '' : tr($pageHasRequired ? 'survey.rule_page_applies_required' : 'survey.rule_applies', ['{condition}' => $pageNote])];
    }
}
// The same pages with their raw questions (options by key), what the rules are evaluated against.
$rulePages = array_map(static fn (array $p): array => ['id' => $p['id'], 'questions' => array_values(array_filter($questions, static fn (array $q): bool => $q['page_id'] === $p['id']))], $surveyPages);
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

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $validToken = $identified ? csrf_verify() : survey_form_verify($slug, $_POST['_form'] ?? null);
    if (!$validToken) {
        header('Cache-Control: no-store');
        render('400', ['pageTitle' => tr('400.title'), 'noIndex' => true, 'noFollow' => true], 400);
        exit;
    }
    // The form ends with _end. If it is missing, PHP cut the request off (max_input_vars) and answers are lost:
    // refuse before anything is counted or stored (this also keeps the throttle untouched).
    if (($_POST['_end'] ?? null) !== '1') {
        header('Cache-Control: no-store');
        render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken, 'error' => 'survey.submit_incomplete']), 422);
        exit;
    }
    if ($already) {
        $renderAlready();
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
    $answers = $result['answers'];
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
if ($questions !== [] && $text['description'] !== '' && !isset($_GET['start'])) {
    render('survey', array_replace($page, ['state' => 'intro', 'startUrl' => $self . '?start=1']));
    exit;
}
render('survey', array_replace($page, ['state' => 'form', 'formToken' => $formToken]));

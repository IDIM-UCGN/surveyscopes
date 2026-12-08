<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/survey-edit');

$user = require_survey_creator();

// The survey comes from ?id=<number>; the language of the texts being edited from ?locale=<code>.
$idInput = $_GET['id'] ?? null;
if ($idInput === null) {
    header('Location: ' . url('admin/surveys'), true, 302); // e.g. after a login that dropped the query
    exit;
}
if (!is_string($idInput) || !ctype_digit($idInput) || strlen($idInput) > 10 || (int) $idInput < 1) {
    not_found();
}
$id = (int) $idInput;
$survey = Surveys::find($id);
if ($survey === null) {
    not_found();
}
// Every action of this page, reading and writing, checks this (not only the list).
if (!survey_can_edit($user, $survey)) {
    header('Cache-Control: no-store');
    render('403', ['pageTitle' => tr('403.title'), 'noIndex' => true, 'noFollow' => true], 403);
    exit;
}
$default = (string) $survey['default_locale'];
$locale = is_string($_GET['locale'] ?? null) && in_array($_GET['locale'], locales(), true) ? (string) $_GET['locale'] : $default;
$self = url('admin/survey-edit') . '?id=' . $id . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
    $field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? (string) $_POST[$key] : '';
    $back = static function (?string $error, string $notice = 'survey.saved', ?array $old = null) use ($self): never {
        flash($error !== null ? 'error' : 'notice', $error ?? $notice);
        if ($error !== null && $old !== null) {
            flash('survey_old', $old);
        }
        header('Location: ' . $self, true, 303);
        exit;
    };

    if ($action === 'save_settings') {
        $status = $field('status');
        $mode = $field('answer_mode');
        $isPublic = $field('is_public') === '1';
        if ($survey['locked']) {
            // Once the first answer is in, the mode and visibility stay as they are. The form
            // disables those fields then (disabled fields are not sent); a form that does send
            // them (an old page, a forged request) with other values is refused.
            if ($field('access_posted') === '1'
                && ($field('answer_mode') !== (string) $survey['answer_mode'] || ($field('is_public') === '1') !== (bool) $survey['is_public'])) {
                $back('survey.locked_error');
            }
            $mode = (string) $survey['answer_mode'];
            $isPublic = (bool) $survey['is_public'];
        }
        if (!in_array($status, Surveys::STATUSES, true)) {
            $back('survey.invalid_status');
        }
        if (!in_array($mode, Surveys::MODES, true)) {
            $back('survey.mode_required');
        }
        if ($mode === 'identified' && $isPublic) {
            $back('survey.identified_not_public');
        }
        if ($status === 'open' && Questions::count($id) === 0) {
            $back('survey.no_questions');
        }
        if (!$survey['locked'] && !Surveys::setAccess($id, $mode, $isPublic)) {
            $back('survey.locked_error'); // the first answer arrived meanwhile
        }
        Surveys::setStatus($id, $status);
        $back(null);
    }

    if ($action === 'save_translation') {
        $title = $description = null;
        $typed = ['locale' => $locale, 'title' => mb_substr($field('title'), 0, 250, 'UTF-8'), 'description' => mb_substr($field('description'), 0, Surveys::DESCRIPTION_MAX + 50, 'UTF-8')];
        try {
            $title = survey_clean_line($field('title'), Surveys::TITLE_MAX);
            $description = survey_clean_text($field('description'), Surveys::DESCRIPTION_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text', old: ['id' => $id, 'translation' => $typed]);
        }
        if ($title === null && $locale === $default) {
            $back('survey.invalid_title', old: ['id' => $id, 'translation' => $typed]);
        }
        if ($title === null && $description !== null) {
            $back('survey.title_needed', old: ['id' => $id, 'translation' => $typed]);
        }
        if ($title === null) {
            Surveys::deleteTranslation($id, $locale); // both empty: no translation in this language
        } else {
            Surveys::saveTranslation($id, $locale, $title, $description);
        }
        $back(null);
    }

    if ($action === 'save_questions') {
        $questions = Questions::listForSurvey($id);
        $positions = is_array($_POST['q_position'] ?? null) ? $_POST['q_position'] : [];
        $required = is_array($_POST['q_required'] ?? null) ? $_POST['q_required'] : [];
        $prompts = is_array($_POST['q_prompt'] ?? null) ? $_POST['q_prompt'] : [];
        $typed = ['locale' => $locale, 'position' => [], 'prompt' => [], 'required' => [], 'new_prompt' => '', 'new_position' => '', 'new_required' => false];
        $plan = [];
        $error = null;
        $position = static fn (mixed $v): ?int => is_string($v) && ctype_digit($v) && strlen($v) <= 4 && (int) $v <= Questions::POSITION_MAX ? (int) $v : null;
        foreach ($questions as $q) {
            $key = (string) $q['id'];
            $rawPrompt = is_string($prompts[$key] ?? null) ? (string) $prompts[$key] : '';
            $rawPosition = is_string($positions[$key] ?? null) ? (string) $positions[$key] : (string) $q['position'];
            $typed['prompt'][$key] = mb_substr($rawPrompt, 0, Questions::PROMPT_MAX + 50, 'UTF-8');
            $typed['position'][$key] = mb_substr($rawPosition, 0, 6, 'UTF-8');
            $typed['required'][$key] = isset($required[$key]);
            $pos = $position($rawPosition);
            try {
                $clean = survey_clean_line($rawPrompt, Questions::PROMPT_MAX);
            } catch (InvalidArgumentException) {
                $error ??= 'survey.invalid_text';
                continue;
            }
            if ($pos === null) {
                $error ??= 'survey.invalid_position';
            }
            if ($clean === null && $locale === $default) {
                $error ??= 'survey.prompt_required';
            }
            $plan[] = [$q['id'], $pos ?? 0, isset($required[$key]), $clean];
        }
        $newPrompt = null;
        $typed['new_prompt'] = mb_substr($field('new_prompt'), 0, Questions::PROMPT_MAX + 50, 'UTF-8');
        $typed['new_position'] = mb_substr($field('new_position'), 0, 6, 'UTF-8');
        $typed['new_required'] = $field('new_required') === '1';
        if ($locale === $default) { // a question starts in the survey's own language
            try {
                $newPrompt = survey_clean_line($field('new_prompt'), Questions::PROMPT_MAX);
            } catch (InvalidArgumentException) {
                $error ??= 'survey.invalid_text';
            }
        }
        $newPosition = $field('new_position') === '' ? Questions::nextPosition($id) : $position($field('new_position'));
        if ($newPrompt !== null && $newPosition === null) {
            $error ??= 'survey.invalid_position';
        }
        if ($error !== null) {
            $back($error, old: ['id' => $id, 'questions' => $typed]);
        }

        db()->beginTransaction();
        try {
            foreach ($plan as [$qid, $pos, $req, $clean]) {
                Questions::update($qid, $id, $pos, $req);
                $clean === null ? Questions::deletePrompt($qid, $locale) : Questions::savePrompt($qid, $locale, $clean);
            }
            if ($newPrompt !== null) {
                $qid = Questions::create($id, (int) $newPosition, $field('new_required') === '1');
                Questions::savePrompt($qid, $locale, $newPrompt);
            }
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
        $back(null);
    }

    if ($action === 'delete_question') {
        $qid = $field('question_id');
        if (ctype_digit($qid) && strlen($qid) <= 10 && Questions::delete((int) $qid, $id)) {
            $back(null, 'survey.question_deleted');
        }
        $back('survey.question_not_deleted'); // it has answers, or it is not a question of this survey
    }

    $back('survey.invalid_action');
}

$old = take_flash('survey_old');
$old = is_array($old) && ($old['id'] ?? null) === $id ? $old : null;
$translations = Surveys::translations($id);
$typedTranslation = $old !== null && is_array($old['translation'] ?? null) && ($old['translation']['locale'] ?? null) === $locale ? $old['translation'] : null;
$typedQuestions = $old !== null && is_array($old['questions'] ?? null) && ($old['questions']['locale'] ?? null) === $locale ? $old['questions'] : null;
$error = take_flash('error');
$notice = take_flash('notice');
render('admin/survey-edit', [
    'pageTitle' => tr('survey.edit_title'),
    'noIndex' => true,
    'noFollow' => true,
    'survey' => $survey,
    'locale' => $locale,
    'translations' => $translations,
    'title' => (string) ($typedTranslation['title'] ?? $translations[$locale]['title'] ?? ''),
    'description' => (string) ($typedTranslation['description'] ?? $translations[$locale]['description'] ?? ''),
    'questions' => Questions::listForSurvey($id),
    'typed' => $typedQuestions,
    'selfBase' => url('admin/survey-edit') . '?id=' . $id,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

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
// The questions are edited one page at a time (?page=<id>; none means the first page), and the options of
// a choice question in a card of their own (?question=<id>).
$firstPageId = SurveyPages::firstId($id);
$pageInput = $_GET['page'] ?? null;
$pageId = is_string($pageInput) && ctype_digit($pageInput) && strlen($pageInput) <= 10 && SurveyPages::find((int) $pageInput, $id) !== null ? (int) $pageInput : $firstPageId;
// Two tabs: the question editor (default) and the survey settings (?tab=settings).
$tab = ($_GET['tab'] ?? null) === 'settings' ? 'settings' : 'questions';
$urlFor = static fn (?int $forPage = null, ?int $forQuestion = null): string => url('admin/survey-edit') . '?id=' . $id
    . ($tab === 'settings' ? '&tab=settings' : '')
    . ($forPage !== null && $forPage !== $firstPageId ? '&page=' . $forPage : '')
    . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '')
    . ($forQuestion !== null ? '&question=' . $forQuestion : '');
$self = $urlFor($pageId);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? null) ? (string) $_POST['action'] : '';
    $field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? (string) $_POST[$key] : '';
    $back = static function (?string $error, string $notice = 'survey.saved', ?array $old = null, ?string $to = null) use (&$self): never {
        flash($error !== null ? 'error' : 'notice', $error ?? $notice);
        if ($error !== null && $old !== null) {
            flash('survey_old', $old);
        }
        header('Location: ' . ($to ?? $self), true, 303);
        exit;
    };
    $positionOf = static fn (mixed $v): ?int => is_string($v) && ctype_digit($v) && strlen($v) <= 4 && (int) $v <= Questions::POSITION_MAX ? (int) $v : null;
    $idField = static fn (string $key): ?int => is_string($_POST[$key] ?? null) && ctype_digit($_POST[$key]) && strlen($_POST[$key]) <= 10 && (int) $_POST[$key] > 0 ? (int) $_POST[$key] : null;

    if ($action === 'save_settings') {
        $status = $field('status');
        $mode = $field('answer_mode');
        $isPublic = $field('is_public') === '1';
        $invitedOnly = $field('invited_only') === '1';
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
        if ($invitedOnly && $mode !== 'identified') {
            $back('survey.invited_needs_identified');
        }
        Surveys::setAccess($id, $mode, $isPublic, $invitedOnly);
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
        // The form ends with _end. If it is missing, PHP cut the request off (max_input_vars) and the questions at
        // the end would be overwritten with empty values: refuse before reading anything.
        if (($_POST['_end'] ?? null) !== '1') {
            $back('survey.form_incomplete');
        }
        $formPage = $idField('page_id');
        if ($formPage === null || SurveyPages::find($formPage, $id) === null) {
            $back('survey.invalid_action');
        }
        $self = $urlFor($formPage); // back to the page that was edited
        $questions = Questions::listForSurvey($id, $formPage);
        $positions = is_array($_POST['q_position'] ?? null) ? $_POST['q_position'] : [];
        $required = is_array($_POST['q_required'] ?? null) ? $_POST['q_required'] : [];
        $prompts = is_array($_POST['q_prompt'] ?? null) ? $_POST['q_prompt'] : [];
        $typed = ['locale' => $locale, 'page_id' => $formPage, 'new_type' => 'text', 'position' => [], 'prompt' => [], 'required' => [], 'new_prompt' => '', 'new_position' => '', 'new_required' => false];
        $plan = [];
        $error = null;
        $position = $positionOf;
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
        $newType = $field('new_type') === '' ? 'text' : $field('new_type');
        $typed['new_type'] = mb_substr($newType, 0, 20, 'UTF-8');
        if ($newPrompt !== null && !in_array($newType, Questions::TYPES, true)) {
            $error ??= 'survey.invalid_type';
        }
        $newPosition = $field('new_position') === '' ? Questions::nextPosition($id, $formPage) : $position($field('new_position'));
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
                $newId = Questions::create($id, (int) $newPosition, $field('new_required') === '1', $newType, $formPage);
                Questions::savePrompt($newId, $locale, $newPrompt);
            }
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($e instanceof AnswersLockedException) { // a question with answers: wording and required flag are locked; nothing was saved
                $back('survey.question_locked');
            }
            throw $e;
        }
        if (isset($newId) && in_array($newType, Questions::CHOICE_TYPES, true)) {
            $back(null, 'survey.saved_add_options', to: $urlFor($formPage, $newId)); // a choice question needs its options
        }
        $back(null);
    }

    if ($action === 'delete_question') {
        $qid = $field('question_id');
        $gone = ctype_digit($qid) && strlen($qid) <= 10 ? Questions::find((int) $qid, $id) : null;
        if ($gone !== null) {
            $self = $urlFor($gone['page_id']); // back to the page the question was on
        }
        if ($gone !== null && Questions::delete((int) $qid, $id)) {
            $back(null, 'survey.question_deleted');
        }
        $back('survey.question_not_deleted'); // it has answers, or it is not a question of this survey
    }

    if ($action === 'add_page') {
        try {
            $newTitle = survey_clean_line($field('new_page_title'), SurveyPages::TITLE_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text');
        }
        $newPosition = $field('new_page_position') === '' ? SurveyPages::nextPosition($id) : $positionOf($field('new_page_position'));
        if ($newPosition === null) {
            $back('survey.invalid_position');
        }
        $newPage = SurveyPages::create($id, $newPosition);
        if ($newTitle !== null) {
            SurveyPages::saveTranslation($newPage, $locale, $newTitle, null);
        }
        $back(null, 'survey.page_added', to: $urlFor($newPage));
    }

    if ($action === 'save_page') {
        $formPage = $idField('page_id');
        if ($formPage === null || SurveyPages::find($formPage, $id) === null) {
            $back('survey.invalid_action');
        }
        $self = $urlFor($formPage);
        $positionValue = $positionOf($field('page_position'));
        try {
            $pageTitle = survey_clean_line($field('page_title'), SurveyPages::TITLE_MAX);
            $pageIntro = survey_clean_text($field('page_intro'), SurveyPages::INTRO_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text');
        }
        if ($positionValue === null) {
            $back('survey.invalid_position');
        }
        if ($pageTitle === null && $pageIntro !== null) {
            $back('survey.page_title_needed');
        }
        SurveyPages::setPosition($formPage, $id, $positionValue);
        $pageTitle === null ? SurveyPages::deleteTranslation($formPage, $locale) : SurveyPages::saveTranslation($formPage, $locale, $pageTitle, $pageIntro);
        $back(null);
    }

    if ($action === 'delete_page') {
        $formPage = $idField('page_id');
        if ($formPage !== null && SurveyPages::delete($formPage, $id)) {
            $back(null, 'survey.page_deleted', to: $urlFor());
        }
        $back('survey.page_not_deleted');
    }

    if ($action === 'save_options' || $action === 'delete_option') {
        $optionsQuestion = ($qid = $idField('question_id')) !== null ? Questions::find($qid, $id) : null;
        if ($optionsQuestion === null || !in_array($optionsQuestion['type'], Questions::CHOICE_TYPES, true)) {
            $back('survey.invalid_action');
        }
        $self = $urlFor($optionsQuestion['page_id'], $optionsQuestion['id']); // back to the options of this question
        if ($action === 'delete_option') {
            $optionId = $idField('option_id');
            if ($optionId !== null && QuestionOptions::delete($optionId, $optionsQuestion['id'])) {
                $back(null, 'survey.option_deleted');
            }
            $back('survey.option_not_deleted'); // it has been chosen in an answer, or it is not an option of this question
        }
        if (($_POST['_end'] ?? null) !== '1') { // the form was cut off (see the questions form)
            $back('survey.form_incomplete');
        }
        $positions = is_array($_POST['o_position'] ?? null) ? $_POST['o_position'] : [];
        $labels = is_array($_POST['o_label'] ?? null) ? $_POST['o_label'] : [];
        $plan = [];
        $error = null;
        foreach ($optionsQuestion['options'] as $option) {
            $key = (string) $option['id'];
            $rawLabel = is_string($labels[$key] ?? null) ? (string) $labels[$key] : '';
            $rawPosition = is_string($positions[$key] ?? null) ? (string) $positions[$key] : (string) $option['position'];
            try {
                $label = survey_clean_line($rawLabel, QuestionOptions::LABEL_MAX);
            } catch (InvalidArgumentException) {
                $error ??= 'survey.invalid_text';
                continue;
            }
            $pos = $positionOf($rawPosition);
            if ($pos === null) {
                $error ??= 'survey.invalid_position';
            }
            if ($label === null && $locale === $default) {
                $error ??= 'survey.label_required';
            }
            $plan[] = [$option['id'], $pos ?? 0, $label];
        }
        $newLabel = null;
        if ($locale === $default) { // an option starts in the survey's own language
            try {
                $newLabel = survey_clean_line($field('new_label'), QuestionOptions::LABEL_MAX);
            } catch (InvalidArgumentException) {
                $error ??= 'survey.invalid_text';
            }
        }
        $newKey = strtolower(trim($field('new_key')));
        if ($newLabel !== null && $newKey !== '' && preg_match(QuestionOptions::KEY_PATTERN, $newKey) !== 1) {
            $error ??= 'survey.invalid_option_key';
        }
        $newPosition = $field('new_position') === '' ? QuestionOptions::nextPosition($optionsQuestion['id']) : $positionOf($field('new_position'));
        if ($newLabel !== null && $newPosition === null) {
            $error ??= 'survey.invalid_position';
        }
        if ($error !== null) {
            $back($error);
        }
        db()->beginTransaction();
        try {
            foreach ($plan as [$optionId, $pos, $label]) {
                QuestionOptions::setPosition($optionId, $optionsQuestion['id'], $pos);
                $label === null ? QuestionOptions::deleteLabel($optionId, $locale) : QuestionOptions::saveLabel($optionId, $locale, $label);
            }
            if ($newLabel !== null) {
                $newOption = QuestionOptions::add($optionsQuestion['id'], $newKey !== '' ? $newKey : QuestionOptions::keyFromLabel($optionsQuestion['id'], $newLabel), (int) $newPosition);
                if ($newOption === null) {
                    db()->rollBack();
                    $back('survey.option_key_taken');
                }
                QuestionOptions::saveLabel($newOption, $locale, $newLabel);
            }
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($e instanceof AnswersLockedException) { // the labels of a question with answers are locked; nothing was saved
                $back('survey.option_locked');
            }
            throw $e;
        }
        $back(null);
    }

    // ---- participants of an invited-only survey (settings tab) ----
    $actor = acting_member_id($user);
    if ($action === 'invite_member') {
        $memberId = $idField('member_id');
        if ($memberId === null || Members::findById($memberId) === null) {
            $back('survey.invite_unknown');
        }
        SurveyInvitations::add($id, $memberId, $actor);
        $back(null, 'survey.invited');
    }

    if ($action === 'uninvite_member') {
        $memberId = $idField('member_id');
        if ($memberId === null || !SurveyInvitations::remove($id, $memberId)) {
            $back('survey.invite_unknown');
        }
        $back(null, 'survey.uninvited');
    }

    if ($action === 'add_member') {
        // A survey creator may add people to the member list (name and e-mail only, no rights) and
        // invites them at once. An address that is already a member is simply invited.
        $typed = ['add_name' => mb_substr($field('name'), 0, 255, 'UTF-8'), 'add_email' => mb_substr($field('email'), 0, 254, 'UTF-8')];
        $email = Members::validEmail($field('email'));
        if ($email === null) {
            $back('members.invalid_email', old: ['id' => $id] + $typed);
        }
        try {
            $name = Members::cleanDisplayName($field('name'));
        } catch (InvalidArgumentException) {
            $back('members.invalid_name', old: ['id' => $id] + $typed);
        }
        if ($name === null) {
            $back('survey.member_name_needed', old: ['id' => $id] + $typed);
        }
        $existing = Members::findByEmail($email);
        if ($existing !== null) {
            SurveyInvitations::add($id, (int) $existing['id'], $actor);
            $back(null, 'survey.member_exists_invited');
        }
        try {
            $memberId = Members::create($email, false, $actor, $name, false);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $memberId = (int) (Members::findByEmail($email)['id'] ?? 0); // added by someone else in the meantime
        }
        audit_member_created($actor, $memberId, false, false);
        SurveyInvitations::add($id, $memberId, $actor);
        $back(null, 'survey.member_added_invited');
    }

    if ($action === 'rename_member') {
        // Names: admins may change every member's name, a survey creator only those they added.
        $memberId = $idField('member_id');
        $member = $memberId !== null ? Members::findById($memberId) : null;
        if ($member === null || !in_array($memberId, SurveyInvitations::memberIds($id), true)) {
            $back('survey.invite_unknown');
        }
        if (!user_is_admin($user) && $member['created_by'] !== $actor) {
            $back('survey.rename_not_allowed');
        }
        try {
            $name = Members::cleanDisplayName($field('name'));
        } catch (InvalidArgumentException) {
            $back('members.invalid_name');
        }
        if ($name === null) {
            $back('survey.member_name_needed');
        }
        if ($name !== $member['display_name']) {
            Members::setDisplayName($memberId, $name);
            audit_display_name_changed($actor, $memberId);
        }
        $back(null);
    }

    $back('survey.invalid_action');
}

$old = take_flash('survey_old');
$old = is_array($old) && ($old['id'] ?? null) === $id ? $old : null;
$translations = Surveys::translations($id);
$typedTranslation = $old !== null && is_array($old['translation'] ?? null) && ($old['translation']['locale'] ?? null) === $locale ? $old['translation'] : null;
$typedQuestions = $old !== null && is_array($old['questions'] ?? null) && ($old['questions']['locale'] ?? null) === $locale && ($old['questions']['page_id'] ?? null) === $pageId ? $old['questions'] : null;
$error = take_flash('error');
$notice = take_flash('notice');
$surveyPages = SurveyPages::listForSurvey($id);
$questionInput = $_GET['question'] ?? null;
$optionsQuestion = is_string($questionInput) && ctype_digit($questionInput) && strlen($questionInput) <= 10 ? Questions::find((int) $questionInput, $id) : null;
if ($optionsQuestion !== null && !in_array($optionsQuestion['type'], Questions::CHOICE_TYPES, true)) {
    $optionsQuestion = null;
}
// Settings tab: the invitation list and a member search to invite more people (?q=).
$invitations = $tab === 'settings' ? SurveyInvitations::listForSurvey($id) : [];
$memberSearch = $tab === 'settings' && is_string($_GET['q'] ?? null) ? mb_substr(trim((string) $_GET['q']), 0, 100, 'UTF-8') : '';
$invitedIds = array_column($invitations, 'member_id');
$searchResults = $memberSearch !== ''
    ? array_values(array_filter(Members::listAll($memberSearch, 1, 20), static fn (array $m): bool => !in_array((int) $m['id'], $invitedIds, true)))
    : [];
render('admin/survey-edit', [
    'pageTitle' => tr('survey.edit_title'),
    'tab' => $tab,
    'invitations' => $invitations,
    'memberSearch' => $memberSearch,
    'searchResults' => $searchResults,
    'mayRenameAll' => user_is_admin($user),
    'actorMemberId' => acting_member_id($user),
    'addTyped' => ['name' => (string) ($old['add_name'] ?? ''), 'email' => (string) ($old['add_email'] ?? '')],
    'noIndex' => true,
    'noFollow' => true,
    'survey' => $survey,
    'locale' => $locale,
    'translations' => $translations,
    'title' => (string) ($typedTranslation['title'] ?? $translations[$locale]['title'] ?? ''),
    'translationDescription' => (string) ($typedTranslation['description'] ?? $translations[$locale]['description'] ?? ''),
    'surveyPages' => $surveyPages,
    'currentPageId' => $pageId,
    'firstPageId' => $firstPageId,
    'questions' => Questions::listForSurvey($id, $pageId),
    'optionsQuestion' => $optionsQuestion,
    'typed' => $typedQuestions,
    'selfBase' => url('admin/survey-edit') . '?id=' . $id,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

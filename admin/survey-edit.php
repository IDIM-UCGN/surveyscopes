<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/survey-edit');

$user = require_survey_creator();

// The survey comes from ?id=<number>; the language of the texts being edited from ?locale=<code>; the tab
// (questions, the default, or settings) from ?tab=. In the questions tab ?edit=<question id> opens the
// form of that one question (and its options) and ?edit_page=<page id> the title form of that page.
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
$tab = ($_GET['tab'] ?? null) === 'settings' ? 'settings' : 'questions';
$idParam = static fn (string $key): ?int => is_string($_GET[$key] ?? null) && ctype_digit($_GET[$key]) && strlen($_GET[$key]) <= 10 && (int) $_GET[$key] > 0 ? (int) $_GET[$key] : null;
$urlFor = static fn (string $forTab = 'questions', ?int $forQuestion = null, ?int $forPage = null, string $anchor = ''): string => url('admin/survey-edit') . '?id=' . $id
    . ($forTab === 'settings' ? '&tab=settings' : '')
    . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '')
    . ($forQuestion !== null ? '&edit=' . $forQuestion : '')
    . ($forPage !== null ? '&edit_page=' . $forPage : '')
    . $anchor;
$self = $urlFor($tab);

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
    // The forms with several fields end with _end. If it is missing, PHP cut the request off (max_input_vars)
    // and what is missing would be read as empty: refuse before reading anything.
    $requireEnd = static function () use ($back): void {
        if (($_POST['_end'] ?? null) !== '1') {
            $back('survey.form_incomplete');
        }
    };
    $questionOf = static fn (string $key): ?array => ($qid = $idField($key)) !== null ? Questions::find($qid, $id) : null;

    if ($action === 'save_settings') {
        $self = $urlFor('settings');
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
        // Turning "only invited members" off removes the participant list. That is asked for first
        // (a confirmation view in the settings tab, naming the number of people), and the count that was
        // shown has to be the count that is removed: if the list changed in between, it asks again.
        $turnsOff = $survey['invited_only'] && !($mode === 'identified' && $invitedOnly);
        $clearedList = false;
        if ($turnsOff && SurveyInvitations::count($id) > 0) {
            $ask = static function (int $count, bool $changed) use (&$self, $id, $status, $mode, $isPublic, $invitedOnly): never {
                flash('survey_pending', ['id' => $id, 'count' => $count, 'changed' => $changed, 'status' => $status, 'answer_mode' => $mode, 'is_public' => $isPublic, 'invited_only' => $invitedOnly]);
                header('Location: ' . $self, true, 303);
                exit;
            };
            $confirmed = $field('confirm_clear') === '1' && ctype_digit($field('confirm_count'));
            if (!$confirmed) {
                $ask(SurveyInvitations::count($id), false);
            }
            db()->beginTransaction();
            try {
                db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE')->execute([$id]); // serializes with invitations being added
                $now = SurveyInvitations::count($id);
                if ($now !== (int) $field('confirm_count')) {
                    db()->rollBack();
                    $ask($now, true);
                }
                SurveyInvitations::clear($id);
                Surveys::setAccess($id, $mode, $isPublic, $invitedOnly);
                Surveys::setStatus($id, $status);
                db()->commit();
            } catch (Throwable $e) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $e;
            }
            $back(null, 'survey.invitations_cleared');
        }
        Surveys::setAccess($id, $mode, $isPublic, $invitedOnly);
        Surveys::setStatus($id, $status);
        $back(null);
    }

    if ($action === 'save_translation') {
        $self = $urlFor('settings');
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

    // ---- the questions tab: every action below changes one thing and posts a handful of fields ----

    // A change of the order that would put a rule's source on the page of its target, or after it, is refused as a whole.
    $layoutChange = static function (callable $change) use ($back): mixed {
        try {
            return $change();
        } catch (RuleException $e) { // RuleOrderException, or a group with conditions that cannot be merged away
            $back($e->getMessage());
        }
    };

    $deleteQuestion = static function (int $qid) use ($id, $urlFor, &$self, $back): never {
        $gone = Questions::find($qid, $id);
        $self = $urlFor('questions');
        try {
            if ($gone !== null && Questions::delete($qid, $id)) {
                $back(null, 'survey.question_deleted');
            }
        } catch (RuleInUseException $e) {
            $back($e->getMessage()); // a rule looks at its answer: remove the rule first
        }
        $back('survey.question_not_deleted'); // it has answers, or it is not a question of this survey
    };
    // Where a rule panel is shown: the page card (#page-<id>), or the open question (#q-<id>).
    $ruleUrl = static fn (string $kind, int $targetId, ?int $source = null): string => $kind === 'page'
        ? $urlFor('questions') . '&rule=p:' . $targetId . ($source !== null ? '&source=' . $source : '') . '#page-' . $targetId . '-rules'
        : $urlFor('questions', $targetId) . '&rule=q:' . $targetId . ($source !== null ? '&source=' . $source : '') . '#q-' . $targetId;
    $deleteRule = static function (int $ruleId) use ($id, $ruleUrl, &$self, $back): never {
        $found = null;
        foreach (SurveyRules::listForSurvey($id) as $candidate) {
            if ($candidate['id'] === $ruleId) {
                $found = $candidate;
            }
        }
        if ($found === null) {
            $back('survey.rule_not_found');
        }
        $self = $found['target_page_id'] !== null ? $ruleUrl('page', $found['target_page_id']) : $ruleUrl('question', $found['target_question_id']);
        try {
            SurveyRules::delete($id, $ruleId) ? $back(null, 'survey.rule_removed') : $back('survey.rule_not_found');
        } catch (AnswersLockedException) {
            $back('survey.rule_locked');
        }
    };
    $deleteOption = static function (int $qid, int $optionId) use ($id, $urlFor, &$self, $back): never {
        $q = Questions::find($qid, $id);
        $self = $urlFor('questions', $qid, null, '#q-' . $qid);
        try {
            if ($q !== null && QuestionOptions::delete($optionId, $qid)) {
                $back(null, 'survey.option_deleted');
            }
        } catch (RuleInUseException $e) {
            $back($e->getMessage()); // a rule compares the question with it: remove the rule first
        }
        $back('survey.option_not_deleted'); // it has been chosen in an answer, or it is not an option of this question
    };

    if ($action === 'list_action') {
        // The buttons of the list (page breaks, up/down, delete) all belong to one small form; the browser sends only
        // the button that was pressed: act=<what>:<id>[:<id>].
        if (preg_match('/\A(break_after|break_remove|move_up|move_down|delete_question|delete_option|delete_rule):(\d{1,10})(?::(\d{1,10}))?\z/', $field('act'), $m) !== 1) {
            $back('survey.invalid_action');
        }
        [, $what, $first] = $m;
        $first = (int) $first;
        $self = $urlFor('questions');
        if ($what === 'break_after') {
            $newPage = $layoutChange(static fn (): ?int => SurveyPages::insertBreakAfter($id, $first));
            if ($newPage === null) {
                $back('survey.break_not_inserted');
            }
            $back(null, 'survey.break_added', to: $urlFor('questions', null, $newPage, '#page-' . $newPage)); // open its title form
        }
        if ($what === 'break_remove') {
            $layoutChange(static fn (): bool => SurveyPages::removeBreak($id, $first)) ? $back(null, 'survey.break_removed') : $back('survey.break_not_removed');
        }
        if ($what === 'move_up' || $what === 'move_down') {
            $layoutChange(static fn (): bool => Questions::moveBy($id, $first, $what === 'move_up' ? -1 : 1))
                ? $back(null, 'survey.question_moved', to: $urlFor('questions', null, null, '#q-' . $first))
                : $back('survey.question_not_moved');
        }
        if ($what === 'delete_question') {
            $deleteQuestion($first);
        }
        if ($what === 'delete_rule') {
            $deleteRule($first);
        }
        $deleteOption($first, isset($m[3]) ? (int) $m[3] : 0);
    }

    if ($action === 'delete_rule') { // the same, posted on its own
        $deleteRule((int) $idField('rule_id'));
    }

    // One condition added, or one changed: a handful of fields, scoped to one target (p:<page id> or q:<question id>).
    if ($action === 'add_rule' || $action === 'save_rule') {
        $requireEnd();
        if ($action === 'add_rule') {
            if (preg_match('/\A([pq]):([1-9][0-9]{0,9})\z/', $field('target'), $tm) !== 1 || $idField('source') === null) {
                $back('survey.invalid_action');
            }
            [$kind, $targetId] = [$tm[1] === 'p' ? 'page' : 'question', (int) $tm[2]];
        } else {
            $rule = null;
            foreach (SurveyRules::listForSurvey($id) as $candidate) {
                if ($candidate['id'] === $idField('rule_id')) {
                    $rule = $candidate;
                }
            }
            if ($rule === null) {
                $back('survey.rule_not_found');
            }
            [$kind, $targetId] = $rule['target_page_id'] !== null ? ['page', $rule['target_page_id']] : ['question', $rule['target_question_id']];
        }
        $self = $ruleUrl($kind, $targetId);
        $operator = $field('operator');
        $value = $field('value') === '' ? null : mb_substr($field('value'), 0, 64, 'UTF-8');
        try {
            if ($action === 'add_rule') {
                $set = $field('set');
                $groups = array_column(SurveyRules::forTarget(SurveyRules::listForSurvey($id), $kind, $targetId), 'group_no');
                $groupNo = $set === 'new' ? ($groups === [] ? 1 : max($groups) + 1) : (ctype_digit($set) && strlen($set) <= 2 ? (int) $set : 0);
                SurveyRules::add($id, $kind, $targetId, $groupNo, (int) $idField('source'), $operator, $value);
                $back(null, 'survey.rule_added');
            }
            $set = $field('set');
            if (!SurveyRules::update($id, $rule['id'], ctype_digit($set) && strlen($set) <= 2 ? (int) $set : 0, $operator, $value)) {
                $back('survey.rule_not_found');
            }
            $back(null, 'survey.rule_saved');
        } catch (AnswersLockedException) {
            $back('survey.rule_locked');
        } catch (RuleException $e) {
            $back($e->getMessage());
        }
    }

    if ($action === 'delete_question') { // the same, posted on its own
        $deleteQuestion((int) $idField('question_id'));
    }

    if ($action === 'move_question') {
        $q = $questionOf('question_id');
        $to = $field('to');
        if ($q === null || preg_match('/\A[1-9][0-9]{0,4}\z/', $to) !== 1) {
            $back('survey.invalid_action');
        }
        $self = $urlFor('questions', null, null, '#q-' . $q['id']);
        $layoutChange(static fn (): bool => Questions::moveTo($id, $q['id'], (int) $to)) ? $back(null, 'survey.question_moved') : $back('survey.question_not_moved');
    }

    if ($action === 'save_question') { // wording (in the language being edited) and required flag of one question
        $requireEnd();
        $q = $questionOf('question_id');
        if ($q === null) {
            $back('survey.invalid_action');
        }
        $self = $urlFor('questions', $q['id'], null, '#q-' . $q['id']);
        $rawPrompt = $field('q_prompt');
        $required = $field('q_required') === '1';
        $asDropdown = $field('q_dropdown') === '1';
        $typed = ['locale' => $locale, 'question_id' => $q['id'], 'dropdown' => $asDropdown, 'prompt' => mb_substr($rawPrompt, 0, Questions::PROMPT_MAX + 50, 'UTF-8'), 'required' => $required];
        try {
            $clean = survey_clean_line($rawPrompt, Questions::PROMPT_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text', old: ['id' => $id, 'question' => $typed]);
        }
        if ($clean === null && $locale === $default) {
            $back('survey.prompt_required', old: ['id' => $id, 'question' => $typed]);
        }
        db()->beginTransaction();
        try {
            Questions::setRequired($q['id'], $id, $required);
            if ($q['type'] === 'single_choice') { // presentation only: allowed for a question with answers too
                Questions::setDropdown($q['id'], $id, $asDropdown);
            }
            $clean === null ? Questions::deletePrompt($q['id'], $locale) : Questions::savePrompt($q['id'], $locale, $clean);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            if ($e instanceof AnswersLockedException) { // a question with answers: wording and required flag are locked; nothing was saved
                $back('survey.question_locked');
            }
            if ($e instanceof RuleException) { // a question that conditions look at stays required; nothing was saved
                $back($e->getMessage(), old: ['id' => $id, 'question' => $typed]);
            }
            throw $e;
        }
        $back(null);
    }

    if ($action === 'add_question') { // at the end of the survey, in the language of the survey
        $requireEnd();
        $self = $urlFor('questions');
        $newType = $field('new_type') === '' ? 'text' : $field('new_type');
        $typed = ['locale' => $locale, 'new_type' => mb_substr($newType, 0, 20, 'UTF-8'), 'new_prompt' => mb_substr($field('new_prompt'), 0, Questions::PROMPT_MAX + 50, 'UTF-8'), 'new_required' => $field('new_required') === '1'];
        if ($locale !== $default) {
            $back('survey.invalid_action');
        }
        try {
            $newPrompt = survey_clean_line($field('new_prompt'), Questions::PROMPT_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text', old: ['id' => $id, 'add' => $typed]);
        }
        if ($newPrompt === null) {
            $back('survey.prompt_required', old: ['id' => $id, 'add' => $typed]);
        }
        if (!in_array($newType, Questions::TYPES, true)) {
            $back('survey.invalid_type', old: ['id' => $id, 'add' => $typed]);
        }
        $newId = SurveyPages::locked($id, static function () use ($id, $typed, $newType, $newPrompt, $locale): int {
            $layout = SurveyPages::layout($id);
            $lastPage = $layout === [] ? SurveyPages::firstId($id) : $layout[count($layout) - 1]['id'];
            $created = Questions::create($id, Questions::nextPosition($id, $lastPage), $typed['new_required'], $newType, $lastPage);
            Questions::savePrompt($created, $locale, $newPrompt);
            return $created;
        });
        if (in_array($newType, Questions::CHOICE_TYPES, true)) {
            $back(null, 'survey.saved_add_options', to: $urlFor('questions', $newId, null, '#q-' . $newId)); // a choice question needs its options
        }
        $back(null, to: $urlFor('questions', null, null, '#q-' . $newId));
    }

    if ($action === 'save_page') { // title and intro of one page, in the language being edited
        $requireEnd();
        $formPage = $idField('page_id');
        if ($formPage === null || SurveyPages::find($formPage, $id) === null) {
            $back('survey.invalid_action');
        }
        $self = $urlFor('questions', null, null, '#page-' . $formPage);
        try {
            $pageTitle = survey_clean_line($field('page_title'), SurveyPages::TITLE_MAX);
            $pageIntro = survey_clean_text($field('page_intro'), SurveyPages::INTRO_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text', to: $urlFor('questions', null, $formPage, '#page-' . $formPage));
        }
        if ($pageTitle === null && $pageIntro !== null) {
            $back('survey.page_title_needed', to: $urlFor('questions', null, $formPage, '#page-' . $formPage));
        }
        $pageTitle === null ? SurveyPages::deleteTranslation($formPage, $locale) : SurveyPages::saveTranslation($formPage, $locale, $pageTitle, $pageIntro);
        $back(null);
    }

    if ($action === 'delete_option') { // the same as the list button, posted on its own
        $deleteOption((int) $idField('question_id'), (int) $idField('option_id'));
    }

    if ($action === 'save_option' || $action === 'add_option') { // one option row, or one new option
        $requireEnd();
        $optionsQuestion = $questionOf('question_id');
        if ($optionsQuestion === null || !in_array($optionsQuestion['type'], Questions::CHOICE_TYPES, true)) {
            $back('survey.invalid_action');
        }
        $qid = $optionsQuestion['id'];
        $self = $urlFor('questions', $qid, null, '#q-' . $qid); // back to the options of this question
        if ($action === 'save_option') {
            $option = null;
            foreach ($optionsQuestion['options'] as $candidate) {
                if ($candidate['id'] === $idField('option_id')) {
                    $option = $candidate;
                }
            }
            if ($option === null) {
                $back('survey.invalid_action');
            }
            try {
                $label = survey_clean_line($field('o_label'), QuestionOptions::LABEL_MAX);
            } catch (InvalidArgumentException) {
                $back('survey.invalid_text');
            }
            $pos = $positionOf($field('o_position'));
            if ($pos === null) {
                $back('survey.invalid_position');
            }
            if ($label === null && $locale === $default) {
                $back('survey.label_required');
            }
            db()->beginTransaction();
            try {
                QuestionOptions::setPosition($option['id'], $qid, $pos);
                $label === null ? QuestionOptions::deleteLabel($option['id'], $locale) : QuestionOptions::saveLabel($option['id'], $locale, $label);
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
        // add_option: starts in the survey's own language
        if ($locale !== $default) {
            $back('survey.invalid_action');
        }
        try {
            $newLabel = survey_clean_line($field('new_label'), QuestionOptions::LABEL_MAX);
        } catch (InvalidArgumentException) {
            $back('survey.invalid_text');
        }
        if ($newLabel === null) {
            $back('survey.label_required');
        }
        $newKey = strtolower(trim($field('new_key')));
        if ($newKey !== '' && preg_match(QuestionOptions::KEY_PATTERN, $newKey) !== 1) {
            $back('survey.invalid_option_key');
        }
        $newPosition = $field('new_position') === '' ? QuestionOptions::nextPosition($qid) : $positionOf($field('new_position'));
        if ($newPosition === null) {
            $back('survey.invalid_position');
        }
        db()->beginTransaction();
        try {
            $newOption = QuestionOptions::add($qid, $newKey !== '' ? $newKey : QuestionOptions::keyFromLabel($qid, $newLabel), $newPosition);
            if ($newOption === null) {
                db()->rollBack();
                $back('survey.option_key_taken');
            }
            QuestionOptions::saveLabel($newOption, $locale, $newLabel);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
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
$typedQuestion = $old !== null && is_array($old['question'] ?? null) && ($old['question']['locale'] ?? null) === $locale ? $old['question'] : null;
$typedAdd = $old !== null && is_array($old['add'] ?? null) && ($old['add']['locale'] ?? null) === $locale ? $old['add'] : null;
$error = take_flash('error');
$notice = take_flash('notice');
$surveyPages = SurveyPages::listForSurvey($id);
$allQuestions = Questions::listForSurvey($id);
$editInput = $idParam('edit');
$editQuestion = $editInput !== null ? Questions::find($editInput, $id) : null;
// Rules: all of the survey, and the panel that is open (?rule=p:<page id> or q:<question id>, ?source=<question id> is its second step).
$rules = SurveyRules::listForSurvey($id);
$ruleOpen = is_string($_GET['rule'] ?? null) && preg_match('/\A([pq]):([1-9][0-9]{0,9})\z/', $_GET['rule'], $rm) === 1 ? [$rm[1] === 'p' ? 'page' : 'question', (int) $rm[2]] : null;
// Settings tab: the invitation list and a member search to invite more people (?q=).
$invitations = $tab === 'settings' ? SurveyInvitations::listForSurvey($id) : [];
$memberSearch = $tab === 'settings' && is_string($_GET['q'] ?? null) ? mb_substr(trim((string) $_GET['q']), 0, 100, 'UTF-8') : '';
$pending = take_flash('survey_pending');
$pendingClear = $tab === 'settings' && is_array($pending) && ($pending['id'] ?? null) === $id ? $pending : null;
$invitedIds = array_column($invitations, 'member_id');
$searchResults = $memberSearch !== ''
    ? array_values(array_filter(Members::listAll($memberSearch, 1, 20), static fn (array $m): bool => !in_array((int) $m['id'], $invitedIds, true)))
    : [];
render('admin/survey-edit', [
    'pageTitle' => tr('survey.edit_title'),
    'invitations' => $invitations,
    'pendingClear' => $pendingClear,
    'memberSearch' => $memberSearch,
    'searchResults' => $searchResults,
    'mayRenameAll' => user_is_admin($user),
    'actorMemberId' => acting_member_id($user),
    'addTyped' => ['name' => (string) ($old['add_name'] ?? ''), 'email' => (string) ($old['add_email'] ?? '')],
    'noIndex' => true,
    'noFollow' => true,
    'survey' => $survey,
    'locale' => $locale,
    'tab' => $tab,
    'translations' => $translations,
    'title' => (string) ($typedTranslation['title'] ?? $translations[$locale]['title'] ?? ''),
    'translationDescription' => (string) ($typedTranslation['description'] ?? $translations[$locale]['description'] ?? ''),
    'surveyPages' => $surveyPages,
    'allQuestions' => $allQuestions,
    'editQuestion' => $editQuestion,
    'editPageId' => $idParam('edit_page'),
    'rules' => $rules,
    'ruleOpen' => $ruleOpen,
    'ruleSource' => $idParam('source'),
    'typedQuestion' => $typedQuestion,
    'typedAdd' => $typedAdd,
    'urlFor' => $urlFor,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

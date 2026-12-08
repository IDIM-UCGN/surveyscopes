<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/survey-add');

$user = require_survey_creator();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? (string) $_POST[$key] : '';
    $locale = $field('default_locale');
    $mode = $field('answer_mode');
    $isPublic = $field('is_public') === '1';

    $error = null;
    $title = null;
    try {
        $title = survey_clean_line($field('title'), Surveys::TITLE_MAX);
    } catch (InvalidArgumentException) {
        $error = 'survey.invalid_title';
    }
    if ($error === null && $title === null) {
        $error = 'survey.invalid_title';
    } elseif (!in_array($locale, locales(), true)) {
        $error = 'survey.invalid_locale';
    } elseif (!in_array($mode, Surveys::MODES, true)) {
        $error = 'survey.mode_required'; // the creator must choose; nothing is preselected
    } elseif ($mode === 'identified' && $isPublic) {
        $error = 'survey.identified_not_public';
    } elseif (!user_can_create_surveys($user)) {
        $error = 'survey.not_allowed';
    }

    if ($error !== null) {
        flash('error', $error);
        flash('survey_add_old', ['title' => mb_substr($field('title'), 0, 250, 'UTF-8'), 'default_locale' => $locale, 'answer_mode' => $mode, 'is_public' => $isPublic]);
        header('Location: ' . url('admin/survey-add'), true, 303);
        exit;
    }

    $id = Surveys::create($locale, (string) $title, $mode, $isPublic, (int) $user['member_id']);
    flash('notice', 'survey.added');
    header('Location: ' . url('admin/survey-edit') . '?id=' . $id, true, 303);
    exit;
}

$old = take_flash('survey_add_old');
$old = is_array($old) ? $old : [];
$error = take_flash('error');
render('admin/survey-add', [
    'pageTitle' => tr('survey.add_title'),
    'noIndex' => true,
    'noFollow' => true,
    'title' => is_string($old['title'] ?? null) ? $old['title'] : '',
    'defaultLocale' => in_array($old['default_locale'] ?? null, locales(), true) ? (string) $old['default_locale'] : default_locale(),
    'mode' => in_array($old['answer_mode'] ?? null, Surveys::MODES, true) ? (string) $old['answer_mode'] : '',
    'isPublic' => ($old['is_public'] ?? false) === true,
    'error' => is_string($error) ? $error : null,
]);

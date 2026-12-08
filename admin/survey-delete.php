<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/survey-delete');

$user = require_survey_creator();

// Same pattern as member-delete.php and logout.php: GET shows a confirmation, POST (with CSRF token) deletes.
$idInput = $_GET['id'] ?? null;
if (!is_string($idInput) || !ctype_digit($idInput) || strlen($idInput) > 10 || (int) $idInput < 1) {
    not_found();
}
$id = (int) $idInput;
$survey = Surveys::find($id);
if ($survey === null) {
    not_found();
}
if (!survey_can_edit($user, $survey)) {
    header('Cache-Control: no-store');
    render('403', ['pageTitle' => tr('403.title'), 'noIndex' => true, 'noFollow' => true], 403);
    exit;
}
$editPage = url('admin/survey-edit') . '?id=' . $id;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// A survey with responses is never deleted (that would destroy answer data); checked on every request,
// and again inside the delete itself.
if ($survey['response_count'] > 0) {
    flash('error', 'survey.delete_refused');
    header('Location: ' . $editPage, true, $isPost ? 303 : 302);
    exit;
}

if ($isPost) {
    csrf_require();
    if (Surveys::deleteWithoutResponses($id)) {
        flash('notice', 'survey.deleted');
        header('Location: ' . url('admin/surveys'), true, 303);
    } else {
        flash('error', 'survey.delete_refused'); // a response arrived meanwhile
        header('Location: ' . $editPage, true, 303);
    }
    exit;
}

$title = Surveys::translations($id)[$survey['default_locale']]['title'] ?? '';
render('admin/survey-delete', [
    'pageTitle' => tr('survey.delete'),
    'noIndex' => true,
    'noFollow' => true,
    'survey' => $survey,
    'surveyTitle' => $title,
]);

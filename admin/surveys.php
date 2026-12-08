<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/surveys');

$user = require_survey_creator();

$error = take_flash('error');
$notice = take_flash('notice');
render('admin/surveys', [
    'pageTitle' => tr('survey.list_title'),
    'noIndex' => true,
    'noFollow' => true,
    // Only surveys this member may edit (see survey_can_edit()).
    'surveys' => array_values(array_filter(Surveys::listAll(), static fn (array $s): bool => survey_can_edit($user, $s))),
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

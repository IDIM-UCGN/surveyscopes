<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('surveys');

// An admin can switch the public surveys page off (preferences): then it does not exist.
if (!surveys_page_enabled()) {
    not_found();
}

render('surveys', [
    'pageTitle' => tr('surveys.title'),
    'pageDescription' => tr('surveys.lead'),
    'surveys' => db_configured() ? Surveys::listPublic(lang()) : [], // open and public only; secret-link surveys are never listed
]);

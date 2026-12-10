<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/search');

$user = require_admin();

// The search text comes from the query string and is bounded; the topbar form of the admin layout sends it here.
$searchTerm = is_string($_GET['q'] ?? null) ? mb_substr(trim((string) $_GET['q']), 0, 100, 'UTF-8') : '';
$found = admin_search($searchTerm);
// Same rule as the survey list: only surveys this person may edit.
$found['surveys']['items'] = array_values(array_filter($found['surveys']['items'], static fn (array $s): bool => survey_can_edit($user, Surveys::find((int) $s['id']) ?? [])));

render('admin/search', [
    'pageTitle' => tr('search.title'),
    'noIndex' => true,
    'noFollow' => true,
    'searchTerm' => $searchTerm,
    'found' => $found,
]);
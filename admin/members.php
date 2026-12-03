<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/members');

$user = require_admin();

// Search text and page number come from the query string; both are bounded.
$search = is_string($_GET['q'] ?? null) ? mb_substr(trim((string) $_GET['q']), 0, 100, 'UTF-8') : '';
$total = Members::countAll($search);
$pages = max(1, (int) ceil($total / Members::PER_PAGE));
$requested = is_string($_GET['page'] ?? null) && ctype_digit((string) $_GET['page']) ? (int) $_GET['page'] : 1;
$page = min(max(1, $requested), $pages);

$error = take_flash('error');
$notice = take_flash('notice');
render('admin/members', [
    'pageTitle' => tr('members.title'),
    'noIndex' => true,
    'noFollow' => true,
    'members' => Members::listAll($search, $page),
    'search' => $search,
    'total' => $total,
    'page' => $page,
    'pages' => $pages,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

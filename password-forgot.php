<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('password-forgot');

$page = ['pageTitle' => tr('forgot.title'), 'noIndex' => true, 'noFollow' => true];

if (!auth_available()) {
    render('password-forgot', $page + ['unavailable' => true, 'error' => null, 'notice' => null]);
    exit;
}

session_begin(); // before any output: the form needs the CSRF token

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $result = password_reset_request($_POST['email'] ?? null);
    // The same message whether or not the address has an account.
    if ($result === 'sent') {
        flash('notice', 'forgot.sent');
    } else {
        flash('error', 'forgot.' . $result);
    }
    header('Location: ' . url('password-forgot'), true, 303);
    exit;
}

$error = take_flash('error');
$notice = take_flash('notice');
render('password-forgot', $page + [
    'unavailable' => false,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

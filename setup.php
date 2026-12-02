<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/setup.php';
page('setup');

// The page exists only while a valid data/setup-token file does. Otherwise it
// answers exactly like any unknown page (404, no session, no cookie).
if (setup_token() === null) {
    not_found();
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$page = ['pageTitle' => tr('setup.title'), 'noIndex' => true, 'noFollow' => true];

if (!auth_available()) {
    render('setup', $page + ['unavailable' => true, 'error' => null, 'email' => '', 'displayName' => '', 'detectedBaseUrl' => null, 'configBaseUrl' => null]);
    exit;
}

session_begin(); // before any output: the form needs the CSRF token

if ($isPost) {
    csrf_require();
    $result = setup_run(
        $_POST['token'] ?? null,
        $_POST['email'] ?? null,
        $_POST['password'] ?? null,
        $_POST['password_repeat'] ?? null,
        null,
        $_POST['display_name'] ?? null
    );
    if ($result === 'done') {
        session_regenerate_id(true);
        flash('notice', 'setup.done');
        header('Location: ' . url('login'), true, 303);
        exit;
    }
    flash('error', 'setup.' . $result);
    $email = $_POST['email'] ?? null;
    if (is_string($email) && strlen($email) <= SS_EMAIL_MAX_BYTES) {
        flash('email', $email); // never the token or a password
    }
    $name = $_POST['display_name'] ?? null;
    if (is_string($name) && strlen($name) <= 1020) {
        flash('display_name', $name);
    }
    header('Location: ' . url('setup'), true, 303);
    exit;
}

$error = take_flash('error');
$email = take_flash('email');
$name = take_flash('display_name');

render('setup', $page + [
    'unavailable' => false,
    'error' => is_string($error) ? $error : null,
    'email' => is_string($email) ? $email : '',
    'displayName' => is_string($name) ? $name : '',
    // Information only: setup saves no site address (it cannot write to config/).
    'detectedBaseUrl' => request_origin(),
    'configBaseUrl' => trusted_base_url(),
]);

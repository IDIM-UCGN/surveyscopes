<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('register');

$page = ['pageTitle' => tr('register.title'), 'noIndex' => true, 'noFollow' => true];

if (!registration_available()) {
    render('register', $page + ['unavailable' => true, 'error' => null, 'notice' => null, 'name' => '', 'email' => '']);
    exit;
}

session_begin(); // before any output: the form needs the CSRF token

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
    $email = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
    $result = registration_request($name, $email, lang());
    // The same message for every valid address, whatever is known about it.
    if ($result === 'sent') {
        flash('notice', 'register.sent');
    } else {
        flash('error', 'register.' . $result);
        if (strlen($name) <= 1020) {
            flash('name', $name);
        }
        if (strlen($email) <= SS_EMAIL_MAX_BYTES) {
            flash('email', $email); // never more than the two fields
        }
    }
    header('Location: ' . url('register'), true, 303);
    exit;
}

$error = take_flash('error');
$notice = take_flash('notice');
$name = take_flash('name');
$email = take_flash('email');
render('register', $page + [
    'unavailable' => false,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
    'name' => is_string($name) ? $name : '',
    'email' => is_string($email) ? $email : '',
]);

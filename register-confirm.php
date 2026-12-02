<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('register-confirm');

// The token arrives in the URL of the e-mail. It is moved into the session at
// once and the browser is sent to the same page without it, so the token does
// not stay in the address bar, the history or a Referer header.
header('Referrer-Policy: no-referrer');
$page = ['pageTitle' => tr('register.confirm_title'), 'noIndex' => true, 'noFollow' => true];

if (!registration_available()) {
    render('register-confirm', $page + ['unavailable' => true, 'link' => null, 'error' => null]);
    exit;
}

session_begin();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (!$isPost && isset($_GET['token'])) {
    $_SESSION['register_token'] = is_string($_GET['token']) ? $_GET['token'] : null;
    header('Location: ' . url('register-confirm'), true, 303);
    exit;
}

$token = $_SESSION['register_token'] ?? null;
$link = is_string($token) ? registration_check_token($token) : null;

if ($isPost) {
    csrf_require();
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : null;
    $repeat = is_string($_POST['password_repeat'] ?? null) ? $_POST['password_repeat'] : null;
    $result = $link === null || $password === null || $repeat === null
        ? ($link === null ? 'invalid_link' : 'mismatch')
        : registration_complete($link['id'], $password, $repeat);
    if ($result === 'done' || $result === 'invalid_link') {
        unset($_SESSION['register_token']);
    }
    if ($result === 'done') {
        if (current_user() !== null) {
            end_user_session();
        }
        session_regenerate_id(true);
        flash('notice', 'register.done');
        header('Location: ' . url('login'), true, 303);
        exit;
    }
    if ($result !== 'invalid_link') {
        flash('error', 'register.' . $result); // an invalid link is shown by the page itself
    }
    header('Location: ' . url('register-confirm'), true, 303);
    exit;
}

$error = take_flash('error');
render('register-confirm', $page + [
    'unavailable' => false,
    'link' => $link,
    'error' => is_string($error) ? $error : null,
]);

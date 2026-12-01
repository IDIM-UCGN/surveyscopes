<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('password-reset');

// The token arrives in the URL of the e-mail. It is moved into the session at
// once and the browser is sent to the same page without it, so the token does
// not stay in the address bar, the history or a Referer header.
header('Referrer-Policy: no-referrer');
$page = ['pageTitle' => tr('reset.title'), 'noIndex' => true, 'noFollow' => true];

if (!auth_available()) {
    render('password-reset', $page + ['valid' => false, 'error' => null]);
    exit;
}

session_begin();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if (!$isPost && isset($_GET['token'])) {
    $_SESSION['reset_token'] = is_string($_GET['token']) ? $_GET['token'] : null;
    header('Location: ' . url('password-reset'), true, 303);
    exit;
}

$token = $_SESSION['reset_token'] ?? null;

if ($isPost) {
    csrf_require();
    $result = password_reset_complete($token, $_POST['password'] ?? null, $_POST['password_repeat'] ?? null);
    if ($result === 'done' || $result === 'invalid_link') {
        unset($_SESSION['reset_token']);
    }
    if ($result === 'done') {
        if (current_user() !== null) {
            end_user_session();
        }
        session_regenerate_id(true);
        flash('notice', 'reset.done');
        header('Location: ' . url('login'), true, 303);
        exit;
    }
    if ($result !== 'invalid_link') {
        flash('error', 'reset.' . $result); // an invalid link is shown by the page itself
    }
    header('Location: ' . url('password-reset'), true, 303);
    exit;
}

$error = take_flash('error');
render('password-reset', $page + [
    'valid' => password_reset_lookup($token) !== null,
    'error' => is_string($error) ? $error : null,
]);

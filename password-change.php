<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
page('password-change');

$user = require_login();
$page = ['pageTitle' => tr('change.title'), 'noIndex' => true, 'noFollow' => true];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $result = password_change(
        $user,
        $_POST['current_password'] ?? null,
        $_POST['password'] ?? null,
        $_POST['password_repeat'] ?? null
    );
    flash($result === 'done' ? 'notice' : 'error', 'change.' . $result);
    header('Location: ' . url('password-change'), true, 303);
    exit;
}

$error = take_flash('error');
$notice = take_flash('notice');
render('password-change', $page + [
    'adminLayout' => true,
    'user' => $user,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/member-add');

$user = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $emailInput = is_string($_POST['email'] ?? null) ? (string) $_POST['email'] : '';
    $nameInput = is_string($_POST['name'] ?? null) ? (string) $_POST['name'] : '';
    $isAdmin = ($_POST['is_admin'] ?? '') === '1';
    $createSurveys = ($_POST['create_surveys_allowed'] ?? '') === '1';

    // Same address rules as registration: ASCII, normalised, valid.
    $email = Members::validEmail($emailInput);
    $name = null;
    $error = null;
    try {
        $name = Members::cleanDisplayName($nameInput);
    } catch (InvalidArgumentException) {
        $error = 'members.invalid_name';
    }
    if ($email === null) {
        $error = 'members.invalid_email';
    } elseif ($error === null && Members::findByEmail($email) !== null) {
        $error = 'members.email_taken';
    }

    $id = null;
    if ($error === null) {
        try {
            $id = Members::create($email, $isAdmin, (int) $user['member_id'], $name, $createSurveys);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) { // only a duplicate key means "address taken"
                throw $e;
            }
            $error = 'members.email_taken'; // somebody else added the address in the meantime
        }
    }

    if ($id === null) {
        flash('error', $error ?? 'members.invalid_email');
        flash('member_add_old', ['email' => mb_substr($emailInput, 0, 254, 'UTF-8'), 'name' => mb_substr($nameInput, 0, 255, 'UTF-8'),
            'is_admin' => $isAdmin, 'create_surveys_allowed' => $createSurveys]);
        header('Location: ' . url('admin/member-add'), true, 303);
        exit;
    }

    audit_member_created((int) $user['member_id'], $id, $isAdmin, $createSurveys);
    flash('notice', 'members.added');
    header('Location: ' . url('admin/member') . '?id=' . $id, true, 303);
    exit;
}

$old = take_flash('member_add_old');
$old = is_array($old) ? $old : [];
$error = take_flash('error');
render('admin/member-add', [
    'pageTitle' => tr('members.add_title'),
    'noIndex' => true,
    'noFollow' => true,
    'email' => is_string($old['email'] ?? null) ? $old['email'] : '',
    'name' => is_string($old['name'] ?? null) ? $old['name'] : '',
    'isAdmin' => ($old['is_admin'] ?? false) === true,
    'createSurveys' => ($old['create_surveys_allowed'] ?? false) === true,
    'error' => is_string($error) ? $error : null,
]);

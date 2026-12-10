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
    // The profile fields of the edit page, without the notes (those are edited there only); all optional.
    $typedProfile = [];
    foreach (MemberProfiles::LINE_FIELDS as $field) {
        $typedProfile[$field] = is_string($_POST['profile_' . $field] ?? null) ? (string) $_POST['profile_' . $field] : '';
    }

    // Same address rules as registration: ASCII, normalised, valid.
    $email = Members::validEmail($emailInput);
    $name = null;
    $error = null;
    try {
        $name = Members::cleanDisplayName($nameInput);
    } catch (InvalidArgumentException) {
        $error = 'members.invalid_name';
    }
    $profile = [];
    try {
        foreach (MemberProfiles::LINE_FIELDS as $field) {
            $profile[$field] = MemberProfiles::clean($field, $typedProfile[$field]);
        }
    } catch (InvalidArgumentException) {
        $error ??= 'members.invalid_profile';
    }
    if ($email === null) {
        $error = 'members.invalid_email';
    } elseif ($error === null && Members::findByEmail($email) !== null) {
        $error = 'members.email_taken';
    }

    $id = null;
    if ($error === null) {
        try {
            db()->beginTransaction();
            $id = Members::create($email, $isAdmin, acting_member_id($user), $name, $createSurveys);
            $filled = array_keys(array_filter($profile, static fn (?string $v): bool => $v !== null));
            if ($filled !== []) {
                MemberProfiles::upsert($id, $profile);
            }
            db()->commit();
        } catch (PDOException $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            $id = null;
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) { // only a duplicate key means "address taken"
                throw $e;
            }
            $error = 'members.email_taken'; // somebody else added the address in the meantime
        }
    }

    if ($id === null) {
        flash('error', $error ?? 'members.invalid_email');
        flash('member_add_old', ['email' => mb_substr($emailInput, 0, 254, 'UTF-8'), 'name' => mb_substr($nameInput, 0, 255, 'UTF-8'),
            'is_admin' => $isAdmin, 'create_surveys_allowed' => $createSurveys, 'profile' => array_map(static fn (string $v): string => mb_substr($v, 0, 300, 'UTF-8'), $typedProfile)]);
        header('Location: ' . url('admin/member-add'), true, 303);
        exit;
    }

    audit_member_created(acting_member_id($user), $id, $isAdmin, $createSurveys);
    audit_profile_changed(acting_member_id($user), $id, $filled);
    flash('notice', 'members.added');
    header('Location: ' . url('admin/member') . '?id=' . $id, true, 303);
    exit;
}

$old = take_flash('member_add_old');
$old = is_array($old) ? $old : [];
$oldProfile = [];
foreach (MemberProfiles::LINE_FIELDS as $field) {
    $value = is_array($old['profile'] ?? null) ? ($old['profile'][$field] ?? '') : '';
    $oldProfile[$field] = is_string($value) ? $value : '';
}
$error = take_flash('error');
render('admin/member-add', [
    'pageTitle' => tr('members.add_title'),
    'noIndex' => true,
    'noFollow' => true,
    'email' => is_string($old['email'] ?? null) ? $old['email'] : '',
    'name' => is_string($old['name'] ?? null) ? $old['name'] : '',
    'adminChecked' => ($old['is_admin'] ?? false) === true,
    'surveysChecked' => ($old['create_surveys_allowed'] ?? false) === true,
    'profile' => $oldProfile,
    'error' => is_string($error) ? $error : null,
]);

<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/member');

$user = require_admin();
$actor = (int) $user['member_id'];

// The member comes from ?id=<number> (the routing allows one path segment only).
$idInput = $_GET['id'] ?? null;
if (!is_string($idInput) || !ctype_digit($idInput) || strlen($idInput) > 10 || (int) $idInput < 1) {
    not_found();
}
$id = (int) $idInput;
$member = Members::findById($id);
if ($member === null) {
    not_found();
}
$self = url('admin/member') . '?id=' . $id;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? (string) $_POST[$key] : '';
    $status = $text('status');
    $isAdmin = ($_POST['is_admin'] ?? '') === '1';
    $createSurveys = ($_POST['create_surveys_allowed'] ?? '') === '1';

    // What was typed, to show again if something is wrong.
    $typed = ['id' => $id, 'name' => $text('name'), 'status' => $status, 'is_admin' => $isAdmin,
        'create_surveys_allowed' => $createSurveys, 'profile' => []];
    foreach (MemberProfiles::FIELDS as $field) {
        $typed['profile'][$field] = $text('profile_' . $field);
    }
    $fail = static function (string $key) use ($typed, $self): never {
        flash('error', $key);
        flash('member_old', $typed);
        header('Location: ' . $self, true, 303);
        exit;
    };

    try {
        $name = Members::cleanDisplayName($typed['name']);
    } catch (InvalidArgumentException) {
        $fail('members.invalid_name');
    }
    if (!in_array($status, Members::STATUSES, true)) {
        $fail('members.invalid_status');
    }
    $oldProfile = MemberProfiles::find($id) ?? array_fill_keys(MemberProfiles::FIELDS, null);
    $profile = [];
    try {
        foreach (MemberProfiles::FIELDS as $field) {
            // A title from before the list existed (not in TITLES) is kept if the form sends it back unchanged.
            $keepsOldTitle = $field === 'title' && $oldProfile['title'] !== null && $typed['profile']['title'] === $oldProfile['title'];
            $profile[$field] = $keepsOldTitle ? $oldProfile['title'] : MemberProfiles::clean($field, $typed['profile'][$field]);
        }
    } catch (InvalidArgumentException) {
        $fail('members.invalid_profile');
    }
    $changedFields = array_values(array_filter(MemberProfiles::FIELDS, static fn (string $f): bool => $profile[$f] !== $oldProfile[$f]));

    // All changes or none: a refused one (the last admin) undoes the others.
    $stage = 'members.last_admin_flag';
    db()->beginTransaction();
    try {
        if ($name !== $member['display_name']) {
            Members::setDisplayName($id, $name);
        }
        if ($createSurveys !== $member['create_surveys_allowed']) {
            Members::setCreateSurveysAllowed($id, $createSurveys);
        }
        if ($isAdmin !== $member['is_admin']) {
            Members::setAdmin($id, $isAdmin);
        }
        $stage = 'members.last_admin_status';
        if ($status !== $member['status']) {
            Members::setStatus($id, $status);
        }
        if ($changedFields !== []) {
            MemberProfiles::upsert($id, $profile);
        }
        db()->commit();
    } catch (LastAdminException) {
        db()->rollBack();
        $fail($stage);
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    // Recorded after the commit; a failing log write cannot undo the change.
    $changed = $changedFields !== [];
    if ($isAdmin !== $member['is_admin']) {
        audit_admin_flag_changed($actor, $id, $isAdmin);
        $changed = true;
    }
    if ($createSurveys !== $member['create_surveys_allowed']) {
        audit_create_surveys_allowed_changed($actor, $id, $createSurveys);
        $changed = true;
    }
    if ($status !== $member['status']) {
        audit_member_status_changed($actor, $id, $status);
        $changed = true;
    }
    if ($name !== $member['display_name']) {
        audit_display_name_changed($actor, $id);
        $changed = true;
    }
    audit_profile_changed($actor, $id, $changedFields);

    // An admin who took away their own admin rights (or disabled themselves) can no
    // longer open the admin pages: send them to the front page with a notice, not a 403.
    if ($id === $actor && (!$isAdmin || $status === 'disabled')) {
        flash('notice', 'members.self_demoted');
        header('Location: ' . url(), true, 303);
        exit;
    }
    flash('notice', $changed ? 'members.saved' : 'members.unchanged');
    header('Location: ' . $self, true, 303);
    exit;
}

$old = take_flash('member_old');
$old = is_array($old) && ($old['id'] ?? null) === $id ? $old : null;
$stored = MemberProfiles::find($id) ?? array_fill_keys(MemberProfiles::FIELDS, null);
$profile = [];
foreach (MemberProfiles::FIELDS as $field) {
    $value = $old !== null && is_array($old['profile'] ?? null) ? ($old['profile'][$field] ?? '') : $stored[$field];
    $profile[$field] = is_string($value) ? $value : '';
}
$error = take_flash('error');
$notice = take_flash('notice');
render('admin/member', [
    'pageTitle' => tr('members.detail_title'),
    'noIndex' => true,
    'noFollow' => true,
    'member' => $member,
    'form' => [
        'name' => $old !== null ? (string) ($old['name'] ?? '') : (string) ($member['display_name'] ?? ''),
        'status' => $old !== null && in_array($old['status'] ?? null, Members::STATUSES, true) ? (string) $old['status'] : $member['status'],
        'is_admin' => $old !== null ? ($old['is_admin'] ?? false) === true : $member['is_admin'],
        'create_surveys_allowed' => $old !== null ? ($old['create_surveys_allowed'] ?? false) === true : $member['create_surveys_allowed'],
    ],
    'profile' => $profile,
    'isSelf' => $id === $actor,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

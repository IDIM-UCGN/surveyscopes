<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/member-delete');

$user = require_admin();

// Same pattern as logout.php: GET shows a confirmation, POST (with CSRF token) deletes.
$idInput = $_GET['id'] ?? null;
if (!is_string($idInput) || !ctype_digit($idInput) || strlen($idInput) > 10 || (int) $idInput < 1) {
    not_found();
}
$id = (int) $idInput;
$member = Members::findById($id);
if ($member === null) {
    not_found();
}
$memberPage = url('admin/member') . '?id=' . $id;
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// Only members nobody has signed up as (no account with the same address); checked again here on every request, not only in the button.
if ($member['has_account']) {
    flash('error', 'members.delete_refused');
    header('Location: ' . $memberPage, true, $isPost ? 303 : 302);
    exit;
}

if ($isPost) {
    csrf_require();
    if (Members::deleteWithoutAccount($id)) { // refuses (false) if the member registered in the meantime
        audit_member_deleted(acting_member_id($user), $id);
        flash('notice', 'members.deleted');
        header('Location: ' . url('admin/members'), true, 303);
    } else {
        flash('error', 'members.delete_refused');
        header('Location: ' . $memberPage, true, 303);
    }
    exit;
}

render('admin/member-delete', [
    'pageTitle' => tr('members.delete'),
    'noIndex' => true,
    'noFollow' => true,
    'member' => $member,
]);

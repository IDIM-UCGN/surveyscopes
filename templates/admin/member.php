<?php

declare(strict_types=1);

/**
 * @var array $member @var array{name: string, status: string, is_admin: bool, create_surveys_allowed: bool} $form
 * @var array<string, string> $profile @var bool $isSelf @var ?string $error @var ?string $notice
 */
$action = url('admin/member') . '?id=' . (int) $member['id'];
// Deleting is offered only for a member who never registered (the server checks again).
$deletable = !$member['has_account'] && $member['claimed_at'] === null;
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
            <h1 class="display-6 fw-bold mb-1"><?= t('members.detail_title') ?></h1>
            <p class="lead mb-4"><?= e((string) $member['email']) ?><?= $isSelf ? ' (' . t('members.you') . ')' : '' ?></p>
<?php if ($notice !== null): ?>
            <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>

            <dl class="row mb-4">
                <dt class="col-sm-4"><?= t('members.col_state') ?></dt>
                <dd class="col-sm-8"><?= t('members.state.' . Members::state($member)) ?></dd>
                <dt class="col-sm-4"><?= t('members.claimed_at') ?></dt>
                <dd class="col-sm-8"><?= $member['claimed_at'] !== null ? e((string) $member['claimed_at']) . ' UTC' : t('members.not_claimed') ?></dd>
                <dt class="col-sm-4"><?= t('members.created_at') ?></dt>
                <dd class="col-sm-8"><?= e((string) $member['created_at']) ?> UTC</dd>
            </dl>

            <form method="post" action="<?= e($action) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">

                <h2 class="h5"><?= t('members.account') ?></h2>
                <div class="mb-3">
                    <label class="form-label" for="member-name"><?= t('members.name') ?></label>
                    <input class="form-control" type="text" id="member-name" name="name" value="<?= e($form['name']) ?>" maxlength="255" autocomplete="off">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="member-status"><?= t('members.status') ?></label>
                    <select class="form-select" id="member-status" name="status">
<?php foreach (Members::STATUSES as $status): ?>
                        <option value="<?= e($status) ?>"<?= $form['status'] === $status ? ' selected' : '' ?>><?= t('members.status_' . $status) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="member-admin" name="is_admin" value="1"<?= $form['is_admin'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="member-admin"><?= t('members.is_admin') ?></label>
                </div>
                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" id="member-surveys" name="create_surveys_allowed" value="1"<?= $form['create_surveys_allowed'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="member-surveys"><?= t('members.create_surveys') ?></label>
                </div>

                <h2 class="h5"><?= t('members.profile') ?></h2>
<?php foreach (MemberProfiles::LINE_FIELDS as $field): ?>
                <div class="mb-3">
                    <label class="form-label" for="profile-<?= e($field) ?>"><?= t('members.profile.' . $field) ?></label>
                    <input class="form-control" type="text" id="profile-<?= e($field) ?>" name="profile_<?= e($field) ?>" value="<?= e($profile[$field]) ?>" maxlength="255" autocomplete="off">
                </div>
<?php endforeach; ?>
                <div class="mb-4">
                    <label class="form-label" for="profile-notes"><?= t('members.profile.notes') ?></label>
                    <textarea class="form-control" id="profile-notes" name="profile_notes" rows="4" maxlength="5000"><?= e($profile['notes']) ?></textarea>
                    <div class="form-text"><?= t('members.profile.notes_help') ?></div>
                </div>

                <button class="btn btn-primary" type="submit"><?= t('members.save') ?></button>
                <a class="ms-3" href="<?= e(url('admin/members')) ?>"><?= t('members.cancel') ?></a>
            </form>

<?php if ($deletable): ?>
            <hr class="my-5">
            <h2 class="h5"><?= t('members.delete') ?></h2>
            <p><?= t('members.delete_help') ?></p>
            <a class="btn btn-outline-danger" href="<?= e(url('admin/member-delete') . '?id=' . (int) $member['id']) ?>"><?= t('members.delete') ?></a>
<?php endif; ?>
        </div>
    </div>
</main>

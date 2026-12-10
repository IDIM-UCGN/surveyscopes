<?php

declare(strict_types=1);

/** @var string $email @var string $name @var bool $adminChecked @var bool $surveysChecked @var array<string, string> $profile @var ?string $error */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <h1 class="display-6 fw-bold mb-3"><?= t('members.add_title') ?></h1>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
            <p class="mb-3"><?= t('members.add_intro') ?></p>
            <?= required_legend() ?>
            <form method="post" action="<?= e(url('admin/member-add')) ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="member-email"><?= t('members.email') ?><?= required_mark() ?></label>
                    <input class="form-control" type="email" id="member-email" name="email" value="<?= e($email) ?>" maxlength="254" autocomplete="off" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="member-name"><?= t('members.name') ?></label>
                    <input class="form-control" type="text" id="member-name" name="name" value="<?= e($name) ?>" maxlength="255" autocomplete="off">
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="member-admin" name="is_admin" value="1"<?= $adminChecked ? ' checked' : '' ?>>
                    <label class="form-check-label" for="member-admin"><?= t('members.is_admin') ?></label>
                </div>
                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" id="member-surveys" name="create_surveys_allowed" value="1"<?= $surveysChecked ? ' checked' : '' ?>>
                    <label class="form-check-label" for="member-surveys"><?= t('members.create_surveys') ?></label>
                </div>

                <h2 class="h5"><?= t('members.profile') ?></h2>
<?php require __DIR__ . '/../partials/profile-line-fields.php'; ?>
                <button class="btn btn-primary" type="submit"><?= t('members.add_submit') ?></button>
                <a class="ms-3" href="<?= e(url('admin/members')) ?>"><?= t('members.cancel') ?></a>
            </form>
        </div>
    </div>
</main>

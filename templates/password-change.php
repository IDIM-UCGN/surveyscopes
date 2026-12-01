<?php

declare(strict_types=1);

/** @var array $user @var ?string $error @var ?string $notice */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-5">
            <h1 class="display-6 fw-bold mb-3"><?= t('change.title') ?></h1>
            <p class="mb-4"><?= t('admin.signed_in_as', ['{email}' => (string) $user['email']]) ?></p>
<?php if ($notice !== null): ?>
            <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
            <form method="post" action="<?= e(url('password-change')) ?>">
                <?= csrf_field() ?>
                <input type="text" name="username" value="<?= e((string) $user['email']) ?>" autocomplete="username" hidden>
                <div class="mb-3">
                    <label class="form-label" for="change-current"><?= t('change.current') ?></label>
                    <input class="form-control" type="password" id="change-current" name="current_password" maxlength="72" autocomplete="current-password" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="change-password"><?= t('setup.password') ?></label>
                    <input class="form-control" type="password" id="change-password" name="password" maxlength="72" autocomplete="new-password" required>
                    <div class="form-text"><?= t('change.rules') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="change-password-repeat"><?= t('setup.password_repeat') ?></label>
                    <input class="form-control" type="password" id="change-password-repeat" name="password_repeat" maxlength="72" autocomplete="new-password" required>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('change.submit') ?></button>
                <a class="ms-3" href="<?= e(user_is_admin($user) ? url('admin') : url()) ?>"><?= t('change.back') ?></a>
            </form>
        </div>
    </div>
</main>

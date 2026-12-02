<?php

declare(strict_types=1);

/** @var bool $unavailable @var ?array $link (open registration link: id, email, display_name) @var ?string $error */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-5">
            <h1 class="display-6 fw-bold mb-3"><?= t('register.confirm_title') ?></h1>
<?php if ($unavailable): ?>
            <div class="alert alert-warning" role="alert"><?= t('register.unavailable') ?></div>
<?php else: ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
<?php if ($link === null): ?>
            <div class="alert alert-warning" role="alert"><?= t('register.invalid_link') ?></div>
            <a class="btn btn-primary" href="<?= e(url('register')) ?>"><?= t('register.new_link') ?></a>
<?php else: ?>
            <p class="mb-4"><?= t('register.confirm_intro', ['{email}' => $link['email']]) ?></p>
            <form method="post" action="<?= e(url('register-confirm')) ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="register-password"><?= t('setup.password') ?></label>
                    <input class="form-control" type="password" id="register-password" name="password" maxlength="72" autocomplete="new-password" required autofocus>
                    <div class="form-text"><?= t('change.rules') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="register-password-repeat"><?= t('setup.password_repeat') ?></label>
                    <input class="form-control" type="password" id="register-password-repeat" name="password_repeat" maxlength="72" autocomplete="new-password" required>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('register.confirm_submit') ?></button>
            </form>
<?php endif; ?>
<?php endif; ?>
        </div>
    </div>
</main>

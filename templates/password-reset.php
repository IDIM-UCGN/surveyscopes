<?php

declare(strict_types=1);

/** @var bool $valid @var ?string $error */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-5">
            <h1 class="display-6 fw-bold mb-3"><?= t('reset.title') ?></h1>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
<?php if (!$valid): ?>
            <div class="alert alert-warning" role="alert"><?= t('reset.invalid_link') ?></div>
            <a class="btn btn-primary" href="<?= e(url('password-forgot')) ?>"><?= t('forgot.title') ?></a>
<?php else: ?>
            <form method="post" action="<?= e(url('password-reset')) ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="reset-password"><?= t('setup.password') ?></label>
                    <input class="form-control" type="password" id="reset-password" name="password" maxlength="72" autocomplete="new-password" required autofocus>
                    <div class="form-text"><?= t('change.rules') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="reset-password-repeat"><?= t('setup.password_repeat') ?></label>
                    <input class="form-control" type="password" id="reset-password-repeat" name="password_repeat" maxlength="72" autocomplete="new-password" required>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('reset.submit') ?></button>
            </form>
<?php endif; ?>
        </div>
    </div>
</main>

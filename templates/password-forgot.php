<?php

declare(strict_types=1);

/** @var bool $unavailable @var ?string $error @var ?string $notice */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-5">
            <h1 class="display-6 fw-bold mb-3"><?= t('forgot.title') ?></h1>
<?php if ($unavailable): ?>
            <div class="alert alert-warning" role="alert"><?= t('login.unavailable') ?></div>
<?php else: ?>
<?php if ($notice !== null): ?>
            <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
            <p class="mb-4"><?= t('forgot.intro') ?></p>
            <form method="post" action="<?= e(url('password-forgot')) ?>">
                <?= csrf_field() ?>
                <div class="mb-4">
                    <label class="form-label" for="forgot-email"><?= t('login.email') ?></label>
                    <input class="form-control" type="email" id="forgot-email" name="email" maxlength="254" autocomplete="username" required autofocus>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('forgot.submit') ?></button>
                <a class="ms-3" href="<?= e(url('login')) ?>"><?= t('register.back_to_login') ?></a>
            </form>
<?php endif; ?>
        </div>
    </div>
</main>

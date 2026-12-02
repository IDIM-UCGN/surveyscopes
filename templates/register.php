<?php

declare(strict_types=1);

/** @var bool $unavailable @var ?string $error @var ?string $notice @var string $name @var string $email */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <h1 class="display-6 fw-bold mb-3"><?= t('register.title') ?></h1>
<?php if ($unavailable): ?>
            <div class="alert alert-warning" role="alert"><?= t('register.unavailable') ?></div>
<?php else: ?>
<?php if ($notice !== null): ?>
            <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
            <p class="mb-4"><?= t('register.intro') ?></p>
            <form method="post" action="<?= e(url('register')) ?>">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="register-name"><?= t('register.name') ?></label>
                    <input class="form-control" type="text" id="register-name" name="name" value="<?= e($name) ?>" maxlength="255" autocomplete="name" required autofocus>
                    <div class="form-text"><?= t('register.name_help') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="register-email"><?= t('register.email') ?></label>
                    <input class="form-control" type="email" id="register-email" name="email" value="<?= e($email) ?>" maxlength="254" autocomplete="email" required>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('register.submit') ?></button>
                <a class="ms-3" href="<?= e(url('login')) ?>"><?= t('register.back_to_login') ?></a>
            </form>
<?php endif; ?>
        </div>
    </div>
</main>

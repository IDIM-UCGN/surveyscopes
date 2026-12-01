<?php

declare(strict_types=1);
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <h1 class="display-6 fw-bold mb-3"><?= t('register.title') ?></h1>
            <div class="alert alert-info" role="status"><?= t('register.soon') ?></div>
            <a href="<?= e(url('login')) ?>"><?= t('register.back_to_login') ?></a>
        </div>
    </div>
</main>

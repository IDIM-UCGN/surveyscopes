<?php

declare(strict_types=1);

/** @var string $headline @var string $intro @var string $more @var bool $showSurveyList @var ?string $notice */
?>
<main>
<?php if (($notice ?? null) !== null): ?>
    <div class="container pt-4">
        <div class="alert alert-info mb-0" role="status"><?= t($notice) ?></div>
    </div>
<?php endif; ?>
    <section class="hero">
        <div class="container py-5">
            <div class="row">
                <div class="col-lg-8 py-lg-4">
                    <h1 class="display-5 fw-bold mb-4"><?= e($headline) ?></h1>
                    <div class="lead mb-4"><?= markup($intro) ?></div>
                    <div class="d-flex flex-wrap gap-2">
<?php if ($showSurveyList): ?>
                        <a class="btn btn-primary btn-lg" href="<?= e(url('surveys')) ?>"><?= t('front.cta') ?></a>
<?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="container py-5" aria-label="<?= t('front.features') ?>">
        <div class="row g-4">
<?php foreach (['open', 'privacy', 'languages'] as $feature): ?>
            <div class="col-md-4">
                <div class="feature-card h-100">
                    <h2 class="h5"><?= t("feature.$feature.title") ?></h2>
                    <p class="mb-0"><?= t("feature.$feature.text") ?></p>
                </div>
            </div>
<?php endforeach; ?>
        </div>
    </section>

<?php if ($more !== ''): ?>
    <section class="container pb-5">
        <div class="content-page front-more"><?= markup($more) ?></div>
    </section>
<?php endif; ?>

</main>

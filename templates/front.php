<?php

declare(strict_types=1);

/** @var string $headline @var string $intro @var string $more @var bool $showSurveyList @var ?string $notice @var string $eyebrow */
$icons = [
    'open' => '<path d="M8 9l-4 3 4 3M16 9l4 3-4 3M13.5 6l-3 12"/>',
    'privacy' => '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
    'languages' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
];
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
<?php if ($eyebrow !== ''): ?>
                    <span class="hero-eyebrow"><?= e($eyebrow) ?></span>
<?php endif; ?>
                    <h1 class="hero-title"><?= e($headline) ?></h1>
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
                    <div class="feature-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $icons[$feature] ?></svg></div>
                    <h2 class="h6 fw-semibold"><?= t("feature.$feature.title") ?></h2>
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

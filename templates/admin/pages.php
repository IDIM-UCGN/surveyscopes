<?php

declare(strict_types=1);

/**
 * @var string $pageKey @var string $locale @var string $title @var string $body
 * @var string $metaDescription @var string $eyebrow @var ?string $error @var ?string $notice
 */
$editUrl = static fn (string $page, string $code): string => url('admin/pages') . '?page=' . rawurlencode($page) . '&locale=' . rawurlencode($code);
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('admin.nav.website') ?></h1>
    <p class="admin-sub"><?= t('admin.website_intro') ?></p>
<?php if ($notice !== null): ?>
    <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
<?php $websiteTab = $pageKey; $websiteLocale = $locale; require SS_ROOT . '/templates/partials/website-tabs.php'; ?>
    <ul class="nav nav-pills mb-4">
<?php foreach (locales() as $code): ?>
        <li class="nav-item">
            <a class="nav-link<?= $code === $locale ? ' active' : '' ?>" href="<?= e($editUrl($pageKey, $code)) ?>"<?= $code === $locale ? ' aria-current="page"' : '' ?>><?= e(locale_name($code)) ?></a>
        </li>
<?php endforeach; ?>
    </ul>

    <div class="row">
        <div class="col-lg-9">
            <form method="post" action="<?= e($editUrl($pageKey, $locale)) ?>" class="card card-body">
                <?= csrf_field() ?>
<?php if ($pageKey === 'front'): ?>
                <div class="mb-3">
                    <label class="form-label" for="page-eyebrow"><?= t('pages.eyebrow') ?></label>
                    <input class="form-control" type="text" id="page-eyebrow" name="eyebrow" value="<?= e($eyebrow) ?>" maxlength="120" lang="<?= e($locale) ?>">
                    <div class="form-text"><?= t('pages.eyebrow_help') ?></div>
                </div>
<?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="page-title"><?= t($pageKey === 'front' ? 'pages.headline' : 'pages.page_title') ?></label>
                    <input class="form-control" type="text" id="page-title" name="title" value="<?= e($title) ?>" maxlength="<?= Pages::TITLE_MAX ?>" lang="<?= e($locale) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="page-body"><?= t('pages.body') ?></label>
                    <textarea class="form-control font-monospace" id="page-body" name="body" rows="16" lang="<?= e($locale) ?>"><?= e($body) ?></textarea>
                    <div class="form-text"><?= t($pageKey === 'front' ? 'pages.body_help_front' : 'pages.body_help') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="page-meta"><?= t('pages.meta_description') ?></label>
                    <input class="form-control" type="text" id="page-meta" name="meta_description" value="<?= e($metaDescription) ?>" maxlength="<?= Pages::META_MAX ?>" lang="<?= e($locale) ?>">
                    <div class="form-text"><?= t('pages.meta_help') ?></div>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('settings.save') ?></button>
                <a class="ms-3" href="<?= e(url($pageKey === 'front' ? 'index' : $pageKey, $locale)) ?>"><?= t('pages.view') ?></a>
                <a class="ms-3" href="<?= e(url('admin')) ?>"><?= t('change.back') ?></a>
            </form>
        </div>
    </div>
</main>

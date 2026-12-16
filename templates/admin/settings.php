<?php

declare(strict_types=1);

/**
 * @var string $siteNameField @var string $schemeChosen @var string $mailFrom (admin setting, '' = none)
 * @var string $configFrom (config mail.from) @var ?string $effectiveFrom
 * @var bool $surveysEnabled @var string $logoUrl @var bool $hasLogo
 * @var ?string $error @var ?string $notice
 */
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('admin.nav.website') ?></h1>
    <p class="admin-sub"><?= t('admin.website_intro') ?></p>
<?php $websiteTab = 'general'; $websiteLocale = null; require SS_ROOT . '/templates/partials/website-tabs.php'; ?>
    <div class="row">
        <div class="col-lg-8">
<?php if ($notice !== null): ?>
            <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
            <form method="post" action="<?= e(url('admin/settings')) ?>" class="card card-body mb-4" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <div class="mb-3">
                    <label class="form-label" for="settings-site-name"><?= t('settings.site_name') ?></label>
                    <input class="form-control" type="text" id="settings-site-name" name="site_name" value="<?= e($siteNameField) ?>" maxlength="100" required>
                    <div class="form-text"><?= t('settings.site_name_help') ?></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="settings-logo"><?= t('settings.logo') ?></label>
                    <div class="d-flex align-items-center gap-3 mb-2">
                        <img src="<?= e($logoUrl) ?>" alt="" height="48" class="border rounded p-1 bg-white">
<?php if ($hasLogo): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="settings-remove-logo" name="remove_logo" value="1">
                            <label class="form-check-label" for="settings-remove-logo"><?= t('settings.remove_logo') ?></label>
                        </div>
<?php endif; ?>
                    </div>
                    <input class="form-control" type="file" id="settings-logo" name="logo" accept="image/png,image/jpeg,image/webp">
                    <div class="form-text"><?= t('settings.logo_help') ?></div>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label fs-6"><?= t('settings.color_scheme') ?></legend>
<?php foreach (SS_COLOR_SCHEMES as $scheme): ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="color_scheme" id="scheme-<?= e($scheme) ?>" value="<?= e($scheme) ?>"<?= $scheme === $schemeChosen ? ' checked' : '' ?>>
                        <label class="form-check-label scheme-choice" for="scheme-<?= e($scheme) ?>"><img src="<?= e($scheme === SS_COLOR_SCHEMES[0] ? SS_DEFAULT_LOGO : '/assets/img/logo-' . $scheme . '.svg') ?>" alt=""><?= t('settings.scheme.' . $scheme) ?></label>
                    </div>
<?php endforeach; ?>
                    <div class="form-text"><?= t('settings.color_scheme_help') ?></div>
                </fieldset>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="settings-surveys" name="show_survey_list" value="1"<?= $surveysEnabled ? ' checked' : '' ?>>
                    <label class="form-check-label" for="settings-surveys"><?= t('settings.surveys_page') ?></label>
                    <div class="form-text"><?= t('settings.surveys_page_help') ?></div>
                </div>
                <div class="mb-4">
                    <label class="form-label" for="settings-mail-from"><?= t('settings.mail_from') ?></label>
                    <input class="form-control" type="email" id="settings-mail-from" name="mail_from" value="<?= e($mailFrom) ?>" maxlength="254" placeholder="<?= e($configFrom) ?>">
                    <div class="form-text"><?= t('settings.mail_from_help') ?></div>
                </div>
                <button class="btn btn-primary" type="submit"><?= t('settings.save') ?></button>
                <a class="ms-3" href="<?= e(url('admin')) ?>"><?= t('change.back') ?></a>
            </form>

            <h2 class="h5"><?= t('settings.test_title') ?></h2>
<?php if ($effectiveFrom !== null): ?>
            <p><?= t('settings.test_intro', ['{from}' => $effectiveFrom]) ?></p>
<?php else: ?>
            <p><?= t('settings.no_sender') ?></p>
<?php endif; ?>
            <form method="post" action="<?= e(url('admin/settings')) ?>" class="card card-body">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="test_mail">
                <button class="btn btn-outline-secondary" type="submit"<?= $effectiveFrom === null ? ' disabled' : '' ?>><?= t('settings.test_submit') ?></button>
            </form>
        </div>
    </div>
</main>

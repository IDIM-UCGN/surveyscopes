<?php

declare(strict_types=1);

/** @var string $title @var string $defaultLocale @var string $mode ('' = nothing chosen yet) @var bool $isPublic @var ?string $error */
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('survey.add_title') ?></h1>
    <p class="admin-sub"><?= t('survey.add_intro') ?></p>
<?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
    <div class="row">
        <div class="col-lg-7">
            <form method="post" action="<?= e(url('admin/survey-add')) ?>" class="card card-body">
                <?= csrf_field() ?>
                <?= required_legend() ?>
                <div class="mb-3">
                    <label class="form-label" for="survey-title"><?= t('survey.title_field') ?><?= required_mark() ?></label>
                    <input class="form-control" type="text" id="survey-title" name="title" value="<?= e($title) ?>" maxlength="<?= Surveys::TITLE_MAX ?>" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="survey-locale"><?= t('survey.default_locale') ?><?= required_mark() ?></label>
                    <select class="form-select" id="survey-locale" name="default_locale">
<?php foreach (locales() as $code): ?>
                        <option value="<?= e($code) ?>"<?= $code === $defaultLocale ? ' selected' : '' ?>><?= e(locale_name($code)) ?></option>
<?php endforeach; ?>
                    </select>
                    <div class="form-text"><?= t('survey.default_locale_help') ?></div>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label fs-6"><?= t('survey.answer_mode') ?><?= required_mark() ?></legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="answer_mode" id="mode-anonymous" value="anonymous"<?= $mode === 'anonymous' ? ' checked' : '' ?> required>
                        <label class="form-check-label" for="mode-anonymous"><?= t('survey.mode.anonymous') ?></label>
                        <div class="form-text"><?= t('survey.mode_anonymous_help') ?></div>
                    </div>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="radio" name="answer_mode" id="mode-identified" value="identified"<?= $mode === 'identified' ? ' checked' : '' ?> required>
                        <label class="form-check-label" for="mode-identified"><?= t('survey.mode.identified') ?></label>
                        <div class="form-text"><?= t('survey.mode_identified_help') ?></div>
                    </div>
                    <div class="form-text mt-2"><?= t('survey.mode_choose_help') ?></div>
                </fieldset>
                <div class="form-check mb-4">
                    <input class="form-check-input" type="checkbox" id="survey-public" name="is_public" value="1"<?= $isPublic ? ' checked' : '' ?>>
                    <label class="form-check-label" for="survey-public"><?= t('survey.is_public') ?></label>
                    <div class="form-text"><?= t('survey.is_public_help') ?></div>
                </div>
                <div>
                    <button class="btn btn-primary" type="submit"><?= t('survey.add_submit') ?></button>
                    <a class="ms-3" href="<?= e(url('admin/surveys')) ?>"><?= t('survey.back_list') ?></a>
                </div>
            </form>
        </div>
    </div>
</main>

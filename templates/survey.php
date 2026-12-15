<?php

declare(strict_types=1);

/**
 * @var string $state 'form', 'thanks', 'already' or 'unavailable'
 * @var array $survey @var array{title: string, description: string} $text @var list<array> $questions
 * @var bool $identified @var ?string $fallbackLocale @var string $action @var array<int, string> $values
 * @var ?string $error @var ?string $formToken (anonymous surveys only)
 */
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">
<?php if ($state === 'unavailable'): ?>
            <h1 class="display-6 fw-bold mb-3"><?= t('survey.unavailable_title') ?></h1>
            <p class="lead"><?= t('survey.unavailable') ?></p>
<?php elseif ($state === 'already'): ?>
            <h1 class="display-6 fw-bold mb-3"><?= t('survey.already_title') ?></h1>
            <p class="lead"><?= t('survey.already') ?></p>
            <p><a href="<?= e(url()) ?>"><?= t('survey.back_home') ?></a></p>
<?php elseif ($state === 'thanks'): ?>
            <h1 class="display-6 fw-bold mb-3"><?= t('survey.thanks_title') ?></h1>
            <p class="lead"><?= t('survey.thanks') ?></p>
            <p><a href="<?= e(url()) ?>"><?= t('survey.back_home') ?></a></p>
<?php else: ?>
            <h1 class="display-6 fw-bold mb-2"><?= e($text['title']) ?></h1>
<?php if ($text['description'] !== ''): ?>
            <div class="lead mb-3"><?= nl2br(e($text['description'])) ?></div>
<?php endif; ?>
<?php if ($fallbackLocale !== null): ?>
            <p class="text-body-secondary small"><?= t('survey.fallback_notice', ['{language}' => locale_name($fallbackLocale)]) ?></p>
<?php endif; ?>
            <p class="small text-body-secondary mb-4"><?= t($identified ? 'survey.mode_identified' : 'survey.mode_anonymous') ?></p>
<?php if ($error !== null): ?>
            <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
<?php if ($questions === []): ?>
            <p><?= t('survey.no_questions_public') ?></p>
<?php else: ?>
            <form method="post" action="<?= e($action) ?>">
<?php if ($identified): ?>
                <?= csrf_field() ?>
<?php else: ?>
                <input type="hidden" name="_form" value="<?= e((string) $formToken) ?>">
<?php endif; ?>
<?php foreach ($questions as $q): ?>
                <div class="mb-4">
                    <label class="form-label fw-semibold" for="q-<?= (int) $q['id'] ?>"><?= e($q['prompt']) ?><?= $q['required'] ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (' . t('survey.required') . ')</span>' : '' ?></label>
                    <textarea class="form-control" id="q-<?= (int) $q['id'] ?>" name="q[<?= (int) $q['id'] ?>]" rows="3" maxlength="<?= SS_ANSWER_MAX ?>"<?= $q['required'] ? ' required' : '' ?>><?= e((string) ($values[$q['id']] ?? '')) ?></textarea>
                </div>
<?php endforeach; ?>
                <?php /* Last field of the form: if the server cut the request off (max_input_vars), this is what is missing. */ ?>
                <input type="hidden" name="_end" value="1">
                <button class="btn btn-primary" type="submit"><?= t('survey.submit') ?></button>
            </form>
<?php endif; ?>
<?php endif; ?>
        </div>
    </div>
</main>

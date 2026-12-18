<?php

declare(strict_types=1);

/**
 * @var string $state 'intro', 'form' (every page on one screen), 'step' (one page of a paged survey), 'review' (its last step), 'thanks', 'already', 'not_invited' or 'unavailable'
 * @var array $survey @var array{title: string, description: string} $text @var list<array> $questions
 * @var bool $identified @var ?string $fallbackLocale @var ?string $mixedLanguage @var string $action @var array<int, string> $values
 * @var ?string $error @var ?string $formToken (anonymous surveys only)
 * @var list<array> $surveyPages pages that have questions: id, title, intro, questions (with prompt and options)
 * @var array<int, string> $fieldErrors question id => message key
 * @var string $startUrl (state 'intro') the address that leads to the questions
 * @var ?string $notice a warning above the questions (a restart)
 * @var ?array{n: int, first: bool, last: bool} $stepView (state 'step') where the respondent is on the path
 * @var ?string $backUrl (state 'review') the address of the last page
 * @var ?list<array> $review (state 'review') the pages on the path: n, title, items (prompt, lines), change (the page's address)
 */
// What partials/survey-progress.php shows: one step per page; $current is the page being answered, or null
// while all pages are on this one screen.
$steps = [];
foreach ($surveyPages ?? [] as $index => $surveyPage) { // not set for "unavailable", which is rendered before the pages are read
    $hasError = false;
    foreach ($surveyPage['questions'] as $question) {
        $hasError = $hasError || isset($fieldErrors[$question['id']]);
    }
    $steps[] = ['n' => $index + 1, 'id' => 'page-' . ($index + 1), 'title' => $surveyPage['title'], 'hasError' => $hasError];
}
$current = null;
?>
<main class="container py-5">
    <div class="survey-shell">
<?php if ($state === 'unavailable'): ?>
        <h1 class="display-6 fw-bold mb-3"><?= t('survey.unavailable_title') ?></h1>
        <p class="lead"><?= t('survey.unavailable') ?></p>
<?php elseif ($state === 'not_invited'): ?>
        <h1 class="display-6 fw-bold mb-3"><?= t('survey.not_invited_title') ?></h1>
        <p class="lead"><?= t('survey.not_invited') ?></p>
        <p><a href="<?= e(url()) ?>"><?= t('survey.back_home') ?></a></p>
<?php elseif ($state === 'already'): ?>
        <h1 class="display-6 fw-bold mb-3"><?= t('survey.already_title') ?></h1>
        <p class="lead"><?= t('survey.already') ?></p>
        <p><a href="<?= e(url()) ?>"><?= t('survey.back_home') ?></a></p>
<?php elseif ($state === 'thanks'): ?>
        <h1 class="display-6 fw-bold mb-3"><?= t('survey.thanks_title') ?></h1>
        <p class="lead"><?= t('survey.thanks') ?></p>
        <p><a href="<?= e(url()) ?>"><?= t('survey.back_home') ?></a></p>
<?php else: ?>
<?php if ($state === 'intro'): ?>
        <h1 class="display-6 fw-bold mb-3"><?= e($text['title']) ?></h1>
<?php if ($text['description'] !== ''): ?>
        <div class="lead mb-3"><?= nl2br(e($text['description'])) ?></div>
<?php endif; ?>
        <p class="mb-4"><a class="btn btn-primary btn-lg" href="<?= e($startUrl) ?>"><?= t('survey.participate') ?></a></p>
<?php else: ?>
        <?php /* The questions keep the survey's title; the description is only on the introduction before them. */ ?>
        <h1 class="display-6 fw-bold mb-3"><?= e($text['title']) ?></h1>
<?php endif; ?>
<?php if ($fallbackLocale !== null): ?>
        <p class="text-body-secondary small"><?= t('survey.fallback_notice', ['{language}' => locale_name($fallbackLocale)]) ?></p>
<?php endif; ?>
<?php if ($mixedLanguage !== null): ?>
        <p class="text-body-secondary small"><?= t('survey.partial_fallback_notice', ['{language}' => locale_name($mixedLanguage)]) ?></p>
<?php endif; ?>
        <p class="small text-body-secondary mb-4"><?= t($identified ? 'survey.mode_identified' : 'survey.mode_anonymous') ?></p>
<?php if ($state !== 'intro'): ?>
<?php if ($notice !== null): ?>
        <div class="alert alert-warning" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>
<?php if ($questions === []): ?>
        <p><?= t('survey.no_questions_public') ?></p>
<?php elseif ($state === 'step' || $state === 'review'): ?>
<?php require __DIR__ . '/partials/survey-step.php'; ?>
<?php else: ?>
<?php require __DIR__ . '/partials/survey-progress.php'; ?>
        <form method="post" action="<?= e($action) ?>">
<?php if ($identified): ?>
            <?= csrf_field() ?>
<?php else: ?>
            <input type="hidden" name="_form" value="<?= e((string) $formToken) ?>">
<?php endif; ?>
<?php foreach ($surveyPages as $index => $surveyPage): $step = $steps[$index]; ?>
            <section class="survey-page" id="<?= e($step['id']) ?>"<?= $surveyPage['title'] !== '' ? ' aria-labelledby="' . e($step['id']) . '-title"' : '' ?>>
<?php if (count($steps) > 1): ?>
                <p class="survey-page-eyebrow"><?= t('survey.progress', ['{current}' => (string) $step['n'], '{total}' => (string) count($steps)]) ?></p>
<?php endif; ?>
<?php if ($surveyPage['title'] !== ''): ?>
                <h2 class="h4 survey-page-title" id="<?= e($step['id']) ?>-title"><?= e($surveyPage['title']) ?></h2>
<?php endif; ?>
<?php if ($surveyPage['intro'] !== ''): ?>
                <p class="survey-page-intro"><?= nl2br(e($surveyPage['intro'])) ?></p>
<?php endif; ?>
<?php foreach ($surveyPage['questions'] as $q): ?>
<?php require __DIR__ . '/partials/question.php'; ?>
<?php endforeach; ?>
            </section>
<?php endforeach; ?>
            <?php /* Last field of the form: if the server cut the request off (max_input_vars), this is what is missing. */ ?>
            <input type="hidden" name="_end" value="1">
            <button class="btn btn-primary" type="submit"><?= t('survey.submit') ?></button>
        </form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
    </div>
</main>

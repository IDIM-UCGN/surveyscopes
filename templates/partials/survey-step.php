<?php

declare(strict_types=1);

/**
 * The form of a paged survey (a survey with rules): one page of questions ($state 'step') or the review of all
 * answers before they are sent ($state 'review'). Every button posts to the same address with the signed state;
 * which button was pressed arrives as `nav`. Reads
 *   $state, $surveyPages (the one page to show, in 'step'), $stepView (n, min, max, first, last), $review,
 *   $stateField, $values, $fieldErrors, $action, $identified, $formToken, as survey.php sets them.
 * Order of the buttons matters: Enter in a text field presses the first submit button of the form, so Next (or
 * Submit) comes first in the markup and the stylesheet shows Back on its left. Back and Change carry
 * formnovalidate: going back must not be blocked by a required question of the page that is being left. A fixed
 * hint under the buttons recommends the in-page Back over the browser's own (survey.back_hint).
 */
?>
        <form method="post" action="<?= e($action) ?>">
<?php if ($identified): ?>
            <?= csrf_field() ?>
<?php else: ?>
            <input type="hidden" name="_form" value="<?= e((string) $formToken) ?>">
<?php endif; ?>
            <input type="hidden" name="_state" value="<?= e((string) $stateField) ?>">
<?php if ($state === 'step'): $surveyPage = $surveyPages[0]; $pageId = 'page-' . (int) $surveyPage['id']; ?>
            <section class="survey-page" id="<?= e($pageId) ?>"<?= $surveyPage['title'] !== '' ? ' aria-labelledby="' . e($pageId) . '-title"' : '' ?>>
<?php if ($stepView['max'] > 1): ?>
                <p class="survey-page-eyebrow"><?= t($stepView['max'] > $stepView['min'] ? 'survey.progress_up_to' : 'survey.progress', ['{current}' => (string) $stepView['n'], '{total}' => (string) $stepView['max']]) ?></p>
<?php endif; ?>
<?php if ($surveyPage['title'] !== ''): ?>
                <h2 class="h4 survey-page-title" id="<?= e($pageId) ?>-title"><?= e($surveyPage['title']) ?></h2>
<?php endif; ?>
<?php if ($surveyPage['intro'] !== ''): ?>
                <p class="survey-page-intro"><?= nl2br(e($surveyPage['intro'])) ?></p>
<?php endif; ?>
<?php foreach ($surveyPage['questions'] as $q): ?>
<?php require __DIR__ . '/question.php'; ?>
<?php endforeach; ?>
            </section>
            <?php /* Last field of the form: if the server cut the request off (max_input_vars), this is what is missing. */ ?>
            <input type="hidden" name="_end" value="1">
            <div class="survey-step-actions">
                <button class="btn btn-primary" type="submit" name="nav" value="next"><?= t($stepView['last'] ? 'survey.review_button' : 'survey.next') ?></button>
<?php if (!$stepView['first']): ?>
                <button class="btn btn-outline-secondary" type="submit" name="nav" value="back" formnovalidate><?= t('survey.back') ?></button>
<?php endif; ?>
            </div>
<?php else: ?>
            <section class="survey-page" aria-labelledby="review-title">
                <h2 class="h4 survey-page-title" id="review-title"><?= t('survey.review_title') ?></h2>
                <p class="survey-page-intro"><?= t('survey.review_intro') ?></p>
<?php foreach ($review as $reviewPage): ?>
                <div class="survey-review-page">
                    <div class="survey-review-head">
                        <h3 class="h6 mb-0"><?= t('survey.review_page', ['{n}' => (string) $reviewPage['n']]) ?><?= $reviewPage['title'] !== '' ? ': ' . e($reviewPage['title']) : '' ?></h3>
                        <button class="btn btn-sm btn-outline-secondary" type="submit" name="nav" value="goto:<?= (int) $reviewPage['id'] ?>" formnovalidate><?= t('survey.review_change') ?><span class="visually-hidden"> – <?= t('survey.review_page', ['{n}' => (string) $reviewPage['n']]) ?></span></button>
                    </div>
                    <dl class="survey-review-items">
<?php foreach ($reviewPage['items'] as $item): ?>
                        <dt><?= e($item['prompt']) ?></dt>
<?php if ($item['lines'] === []): ?>
                        <dd class="text-body-secondary"><?= t('survey.review_no_answer') ?></dd>
<?php elseif ($item['multiline']): ?>
                        <dd><?= nl2br(e($item['lines'][0])) ?></dd>
<?php else: ?>
                        <dd><?= e(implode(', ', $item['lines'])) ?></dd>
<?php endif; ?>
<?php endforeach; ?>
                    </dl>
                </div>
<?php endforeach; ?>
            </section>
            <input type="hidden" name="_end" value="1">
            <div class="survey-step-actions">
                <button class="btn btn-primary" type="submit" name="nav" value="submit"><?= t('survey.submit') ?></button>
                <button class="btn btn-outline-secondary" type="submit" name="nav" value="back" formnovalidate><?= t('survey.back') ?></button>
            </div>
<?php endif; ?>
            <?php /* Always shown, on every step and on the review: the browser's own Back button can drop the answers (see architecture.md). */ ?>
            <p class="survey-step-hint text-body-secondary small"><?= t('survey.back_hint') ?></p>
        </form>

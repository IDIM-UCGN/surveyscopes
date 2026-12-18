<?php

declare(strict_types=1);

/**
 * Which page of a multi-page survey the respondent is on: one numbered link per page. Shown only for a
 * survey with two or more pages. Reads
 *   $steps   list of ['n' => page number from 1, 'id' => element id of the page, 'title' => string,
 *            'hasError' => bool (a question on that page was refused)]
 *   $current the number of the page being answered, or null while every page is on this one screen
 *            (then the links jump down the page; with one page per request they would be real links).
 * The names are numbers, not page titles, so a page without a title needs no special case.
 */
if (count($steps) < 2) {
    return;
}
?>
        <nav aria-label="<?= t('survey.progress_nav') ?>">
            <ol class="survey-steps">
<?php foreach ($steps as $step): ?>
                <li><a href="#<?= e($step['id']) ?>"<?= $step['hasError'] ? ' class="has-error"' : '' ?><?= $current === $step['n'] ? ' aria-current="step"' : '' ?>>
                    <span class="visually-hidden"><?= t('survey.progress', ['{current}' => (string) $step['n'], '{total}' => (string) count($steps)]) ?></span>
                    <span aria-hidden="true"><?= (int) $step['n'] ?></span>
<?php if ($step['hasError']): ?>
                    <span class="visually-hidden"> – <?= t('survey.page_has_error') ?></span>
<?php endif; ?>
                </a></li>
<?php endforeach; ?>
            </ol>
        </nav>

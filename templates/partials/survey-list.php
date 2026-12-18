<?php

declare(strict_types=1);

/** @var array<int, array{slug: string, title: string, description: string, fallback?: bool, locale?: string}> $surveys */
?>
<?php if ($surveys === []): ?>
        <div class="empty-state"><?= t('surveys.empty') ?></div>
<?php else: ?>
        <div class="list-group survey-list">
<?php foreach ($surveys as $survey): $surveyUrl = url('survey/' . $survey['slug']); ?>
            <?php /* Every survey opens in place (no JavaScript): its description, if it has one, and a Participate
                      button that goes straight to the questions. The shared name makes the rows exclusive: opening
                      one closes the one that was open (browsers without support just keep several open). */ ?>
            <details class="list-group-item survey-item" name="survey-list">
                <summary>
                    <span class="survey-item-title">
                        <?= e($survey['title']) ?>
<?php if (!empty($survey['fallback'])): ?>
                        <span class="d-block small fw-normal text-body-secondary"><?= t('survey.fallback_notice', ['{language}' => locale_name((string) $survey['locale'])]) ?></span>
<?php endif; ?>
                    </span>
                </summary>
                <div class="survey-item-body">
<?php if ($survey['description'] !== ''): ?>
                    <p><?= nl2br(e($survey['description'])) ?></p>
<?php endif; ?>
                    <a class="btn btn-primary btn-sm" href="<?= e($surveyUrl . '?start=1') ?>"><?= t('survey.participate') ?></a>
                </div>
            </details>
<?php endforeach; ?>
        </div>
<?php endif; ?>

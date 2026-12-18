<?php

declare(strict_types=1);

/**
 * One question of the survey form. Reads $q (with 'prompt' and, for choice questions, options with
 * 'label'), $values (what was typed, question id => string or list) and $fieldErrors (question id =>
 * message key); a question may carry 'conditional' (a rule decides whether it applies to the respondent) and
 * 'note' (that rule in words). The input itself comes from partials/question-<type>.php. Its own variables start
 * with "qf" so they cannot replace a variable of the page template.
 */
$qfId = 'q-' . (int) $q['id'];
$qfChoice = in_array($q['type'], Questions::CHOICE_TYPES, true);
$qfError = $fieldErrors[$q['id']] ?? null;
// The browser's "required" only for a question that always applies. A conditional one may not apply to this
// respondent, and a browser check would stop them from sending the form: the server decides (it asks only what applies).
$qfNative = $q['required'] && empty($q['conditional']);
$qfNote = (string) ($q['note'] ?? '');
$qfValue = $values[$q['id']] ?? ($q['type'] === 'multiselect' ? [] : '');
$qfPrompt = e($q['prompt']) . ($q['required'] ? ' <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden"> (' . t('survey.required') . ')</span>' : '');
?>
                <div class="mb-4">
<?php if ($qfChoice): ?>
                    <fieldset<?= $qfError !== null ? ' aria-describedby="' . $qfId . '-error"' : '' ?>>
                        <legend class="form-label fw-semibold fs-6 mb-2"><?= $qfPrompt ?></legend>
<?php if ($qfNote !== ''): ?>
                        <p class="form-text mt-0"><?= e($qfNote) ?></p>
<?php endif; ?>
<?php require __DIR__ . '/question-' . str_replace('_', '-', $q['type']) . '.php'; ?>
                    </fieldset>
<?php else: ?>
                    <label class="form-label fw-semibold" for="<?= $qfId ?>"><?= $qfPrompt ?></label>
<?php if ($qfNote !== ''): ?>
                    <p class="form-text mt-0"><?= e($qfNote) ?></p>
<?php endif; ?>
<?php require __DIR__ . '/question-' . $q['type'] . '.php'; ?>
<?php endif; ?>
<?php if ($qfError !== null): ?>
                    <div class="text-danger small mt-1" id="<?= $qfId ?>-error"><?= t($qfError) ?></div>
<?php endif; ?>
                </div>

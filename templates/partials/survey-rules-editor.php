<?php

declare(strict_types=1);

/**
 * The conditions of one target in the survey editor: a question group (page) or a question. Included from
 * templates/admin/survey-edit.php; reads the page's variables ($rules, $ruleOpen, $ruleSource, $allQuestions,
 * $surveyPages, $locale, $default, $urlFor, $surveyId) and sets its own, all starting with "rk".
 *
 * Needs: $rkKind ('page' or 'question') and $rkTarget (its id).
 *
 * A condition looks at a question in an EARLIER group, so the list of questions to look at is only those. The
 * operators offered depend on the type of that question, so adding is two steps without JavaScript: first the
 * question is chosen (a GET, the same address with &source=), then the operator and value (a POST, add_rule).
 */
$rkPrefix = $rkKind === 'page' ? 'p' : 'q';
$rkAnchor = $rkKind === 'page' ? 'page-' . $rkTarget . '-rules' : 'q-' . $rkTarget . '-rules';
$rkMine = SurveyRules::forTarget($rules, $rkKind, $rkTarget);
$rkIsOpen = $ruleOpen === [$rkKind, $rkTarget];
// the index of the page of the target, and of every question
$rkPageIndex = [];
foreach ($surveyPages as $rkI => $rkP) {
    $rkPageIndex['p' . $rkP['id']] = $rkI;
}
$rkQuestionPage = [];
foreach ($allQuestions as $rkQ) {
    $rkQuestionPage[$rkQ['id']] = $rkPageIndex['p' . $rkQ['page_id']] ?? 0;
}
$rkTargetPage = $rkKind === 'page' ? ($rkPageIndex['p' . $rkTarget] ?? 0) : ($rkQuestionPage[$rkTarget] ?? 0);
$rkSources = [];
foreach ($allQuestions as $rkN => $rkQ) {
    if ($rkQuestionPage[$rkQ['id']] < $rkTargetPage) {
        $rkSources[$rkQ['id']] = $rkQ + ['number' => $rkN + 1];
    }
}
$rkPrompt = static fn (array $question): string => (string) ($question['prompts'][$locale] ?? $question['prompts'][$default] ?? '');
$rkValueLabel = static function (array $question, ?string $value) use ($locale, $default): string {
    foreach ($question['options'] as $option) {
        if ($option['key'] === $value) {
            return (string) ($option['labels'][$locale] ?? $option['labels'][$default] ?? $option['key']);
        }
    }
    return (string) $value;
};
// the address of this panel, for the first step (a GET form) and for the links
$rkBase = static fn (?int $source = null): string => $urlFor('questions', $rkKind === 'question' ? $rkTarget : null) . '&rule=' . $rkPrefix . ':' . $rkTarget . ($source !== null ? '&source=' . $source : '') . '#' . $rkAnchor;
// answers recorded for the target: its conditions are then locked (SurveyRules refuses the change as well)
if ($rkKind === 'question') {
    $rkLocked = false;
    foreach ($allQuestions as $rkQ) {
        $rkLocked = $rkLocked || ($rkQ['id'] === $rkTarget && $rkQ['answer_count'] > 0);
    }
} else {
    $rkLocked = false;
    foreach ($allQuestions as $rkQ) {
        $rkLocked = $rkLocked || ($rkQ['page_id'] === $rkTarget && $rkQ['answer_count'] > 0);
    }
}
$rkGroups = array_values(array_unique(array_column($rkMine, 'group_no')));
sort($rkGroups);
?>
        <details class="px-3 pt-2" id="<?= e($rkAnchor) ?>"<?= $rkIsOpen ? ' open' : '' ?>>
            <summary><?= t($rkKind === 'page' ? 'survey.rules_group_title' : 'survey.rules_question_title') ?><?= $rkMine !== [] ? ' <span class="badge text-bg-light border">' . count($rkMine) . '</span>' : '' ?></summary>
<?php if ($rkMine === []): ?>
            <p class="text-body-secondary mt-2 mb-2"><?= t('survey.rules_none') ?></p>
<?php endif; ?>
<?php if ($rkLocked): ?>
            <p class="form-text" role="note"><?= t('survey.rule_locked') ?></p>
<?php endif; ?>
<?php foreach ($rkGroups as $rkGi => $rkGroup): ?>
<?php if ($rkGi > 0): ?>
            <p class="small fw-semibold text-body-secondary my-1"><?= t('survey.rule_or_label') ?></p>
<?php endif; ?>
            <div class="small text-body-secondary mb-1"><?= t('survey.rule_group_label', ['{number}' => (string) $rkGroup]) ?></div>
<?php foreach ($rkMine as $rkRule): if ($rkRule['group_no'] !== $rkGroup) { continue; } $rkSource = $allQuestions[array_search($rkRule['source_question_id'], array_column($allQuestions, 'id'), true)] ?? null; if ($rkSource === null) { continue; } ?>
            <form method="post" action="<?= e($rkBase()) ?>" class="row g-2 align-items-center mb-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_rule">
                <input type="hidden" name="rule_id" value="<?= (int) $rkRule['id'] ?>">
                <div class="col-12 col-lg-4"><span class="small">#<?= (int) (array_search($rkSource['id'], array_column($allQuestions, 'id'), true) + 1) ?> · <?= e($rkPrompt($rkSource)) ?></span></div>
                <div class="col-4 col-lg-1">
                    <input class="form-control form-control-sm" type="number" min="1" max="<?= SurveyRules::GROUP_MAX ?>" name="set" value="<?= (int) $rkRule['group_no'] ?>" aria-label="<?= t('survey.rule_set_existing', ['{number}' => '']) ?>"<?= $rkLocked ? ' readonly' : '' ?>>
                </div>
                <div class="col-8 col-lg-3">
                    <select class="form-select form-select-sm" name="operator" aria-label="<?= t('survey.rule_operator_label') ?>"<?= $rkLocked ? ' disabled' : '' ?>>
<?php foreach (survey_rule_operators((string) $rkSource['type']) as $rkOp): ?>
                        <option value="<?= e($rkOp) ?>"<?= $rkOp === $rkRule['operator'] ? ' selected' : '' ?>><?= t('survey.rule_op_' . $rkOp) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="col-8 col-lg-3">
<?php if (in_array($rkSource['type'], Questions::CHOICE_TYPES, true)): ?>
                    <select class="form-select form-select-sm" name="value" aria-label="<?= t('survey.rule_value_label') ?>"<?= $rkLocked ? ' disabled' : '' ?>>
<?php foreach ($rkSource['options'] as $rkOption): ?>
                        <option value="<?= e($rkOption['key']) ?>"<?= $rkOption['key'] === $rkRule['value'] ? ' selected' : '' ?>><?= e($rkValueLabel($rkSource, $rkOption['key'])) ?></option>
<?php endforeach; ?>
                    </select>
<?php elseif ($rkSource['type'] === 'integer'): ?>
                    <input class="form-control form-control-sm" type="text" inputmode="numeric" pattern="-?[0-9]*" maxlength="16" name="value" value="<?= e((string) $rkRule['value']) ?>" aria-label="<?= t('survey.rule_value_label') ?>"<?= $rkLocked ? ' readonly' : '' ?>>
<?php endif; ?>
                </div>
                <div class="col-4 col-lg-1 text-end">
                    <input type="hidden" name="_end" value="1">
<?php if (!$rkLocked): ?>
                    <button class="btn btn-sm btn-primary" type="submit"><?= t('survey.rule_save') ?></button>
                    <button class="btn btn-sm btn-outline-danger" type="submit" form="actions" name="act" value="delete_rule:<?= (int) $rkRule['id'] ?>"><?= t('survey.rule_remove') ?></button>
<?php endif; ?>
                </div>
            </form>
<?php endforeach; ?>
<?php endforeach; ?>
<?php if (!$rkLocked): ?>
<?php if ($rkSources === []): ?>
            <p class="form-text"><?= t('survey.rule_source_none') ?></p>
<?php else: ?>
<?php $rkChosen = $rkIsOpen && $ruleSource !== null ? ($rkSources[$ruleSource] ?? null) : null; ?>
            <p class="form-text mb-1"><?= t('survey.rules_help') ?></p>
            <form method="get" action="<?= e(url('admin/survey-edit')) ?>" class="row g-2 align-items-end mb-2">
                <input type="hidden" name="id" value="<?= (int) $surveyId ?>">
<?php if ($locale !== $default): ?>
                <input type="hidden" name="locale" value="<?= e($locale) ?>">
<?php endif; ?>
<?php if ($rkKind === 'question'): ?>
                <input type="hidden" name="edit" value="<?= (int) $rkTarget ?>">
<?php endif; ?>
                <input type="hidden" name="rule" value="<?= e($rkPrefix . ':' . $rkTarget) ?>">
                <div class="col-12 col-lg-6">
                    <label class="form-label" for="rule-source-<?= e($rkPrefix . $rkTarget) ?>"><?= t('survey.rule_add') ?>: <?= t('survey.rule_source') ?></label>
                    <select class="form-select form-select-sm" id="rule-source-<?= e($rkPrefix . $rkTarget) ?>" name="source">
                        <option value=""><?= t('survey.rule_source_pick') ?></option>
<?php foreach ($rkSources as $rkSid => $rkSq): ?>
                        <option value="<?= (int) $rkSid ?>"<?= $rkChosen !== null && $rkChosen['id'] === $rkSid ? ' selected' : '' ?>>#<?= (int) $rkSq['number'] ?> · <?= e($rkPrompt($rkSq)) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= t('survey.rule_next') ?></button></div>
            </form>
<?php if ($rkChosen !== null): ?>
            <form method="post" action="<?= e($rkBase((int) $rkChosen['id'])) ?>" class="row g-2 align-items-end mb-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_rule">
                <input type="hidden" name="target" value="<?= e($rkPrefix . ':' . $rkTarget) ?>">
                <input type="hidden" name="source" value="<?= (int) $rkChosen['id'] ?>">
                <div class="col-12 col-lg-3">
                    <label class="form-label" for="rule-set-<?= e($rkPrefix . $rkTarget) ?>"><?= t('survey.rule_set') ?></label>
                    <select class="form-select form-select-sm" id="rule-set-<?= e($rkPrefix . $rkTarget) ?>" name="set">
<?php foreach ($rkGroups as $rkGroup): ?>
                        <option value="<?= (int) $rkGroup ?>"><?= t('survey.rule_set_existing', ['{number}' => (string) $rkGroup]) ?></option>
<?php endforeach; ?>
                        <option value="new"><?= t('survey.rule_set_new') ?></option>
                    </select>
                </div>
                <div class="col-12 col-lg-4">
                    <label class="form-label" for="rule-op-<?= e($rkPrefix . $rkTarget) ?>"><?= e($rkPrompt($rkChosen)) ?></label>
                    <select class="form-select form-select-sm" id="rule-op-<?= e($rkPrefix . $rkTarget) ?>" name="operator">
<?php foreach (survey_rule_operators((string) $rkChosen['type']) as $rkOp): ?>
                        <option value="<?= e($rkOp) ?>"><?= t('survey.rule_op_' . $rkOp) ?></option>
<?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-lg-3">
<?php if (in_array($rkChosen['type'], Questions::CHOICE_TYPES, true)): ?>
                    <label class="form-label" for="rule-value-<?= e($rkPrefix . $rkTarget) ?>"><?= t('survey.rule_value_label') ?></label>
                    <select class="form-select form-select-sm" id="rule-value-<?= e($rkPrefix . $rkTarget) ?>" name="value">
<?php foreach ($rkChosen['options'] as $rkOption): ?>
                        <option value="<?= e($rkOption['key']) ?>"><?= e($rkValueLabel($rkChosen, $rkOption['key'])) ?></option>
<?php endforeach; ?>
                    </select>
<?php elseif ($rkChosen['type'] === 'integer'): ?>
                    <label class="form-label" for="rule-value-<?= e($rkPrefix . $rkTarget) ?>"><?= t('survey.rule_value_label') ?></label>
                    <input class="form-control form-control-sm" type="text" inputmode="numeric" pattern="-?[0-9]*" maxlength="16" id="rule-value-<?= e($rkPrefix . $rkTarget) ?>" name="value">
<?php endif; ?>
                </div>
                <div class="col-12 col-lg-2">
                    <input type="hidden" name="_end" value="1">
                    <button class="btn btn-sm btn-primary" type="submit"><?= t('survey.rule_add') ?></button>
                </div>
            </form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
        </details>

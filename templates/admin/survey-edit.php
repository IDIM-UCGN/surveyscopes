<?php

declare(strict_types=1);

/**
 * @var array $survey @var string $locale @var string $tab (questions|settings) @var array $translations
 * @var string $title @var string $translationDescription
 * @var list<array> $surveyPages @var list<array> $allQuestions (all questions, in order) @var ?array $editQuestion (the one whose form is open)
 * @var ?int $editPageId @var ?array $typedQuestion @var ?array $typedAdd @var Closure $urlFor
 * @var list<array> $rules (all conditions of the survey) @var ?array $ruleOpen ([kind, id] of the open conditions panel) @var ?int $ruleSource
 * @var ?string $error @var ?string $notice
 * @var list<array> $invitations @var string $memberSearch @var list<array> $searchResults
 * @var ?array $pendingClear (the settings change waiting for the participant list to be cleared)
 * @var bool $mayRenameAll @var int $actorMemberId @var array{name: string, email: string} $addTyped
 */
$default = (string) $survey['default_locale'];
$surveyId = (int) $survey['id'];
$localeUrl = static fn (string $code): string => url('admin/survey-edit') . '?id=' . $surveyId . ($tab === 'settings' ? '&tab=settings' : '') . ($code !== $default ? '&locale=' . rawurlencode($code) : '');
$tabUrl = static fn (string $forTab): string => url('admin/survey-edit') . '?id=' . $surveyId . ($forTab === 'settings' ? '&tab=settings' : '') . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '');
$participantsUrl = $urlFor('settings', null, null, '#participants');
$link = url('survey/' . (string) $survey['slug'], null, true);
$questionsByPage = [];
foreach ($allQuestions as $i => $q) {
    $questionsByPage[$q['page_id']][] = $q + ['number' => $i + 1];
}
$questionCount = count($allQuestions);
$pageHeading = static function (array $p, int $index) use ($locale, $default): string {
    $text = (string) ($p['titles'][$locale] ?? $p['titles'][$default] ?? '');
    return $text !== '' ? $text : tr('survey.page_untitled', ['{number}' => (string) ($index + 1)]);
};
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('survey.edit_title') ?></h1>
    <p class="admin-sub"><?= e((string) ($translations[$default]['title'] ?? '')) ?> ·
        <a href="<?= e(url('admin/surveys')) ?>"><?= t('survey.back_list') ?></a></p>
<?php if ($notice !== null): ?>
    <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>

    <ul class="nav nav-tabs mb-3" aria-label="<?= t('survey.tabs') ?>">
        <li class="nav-item"><a class="nav-link<?= $tab === 'questions' ? ' active' : '' ?>" href="<?= e($tabUrl('questions')) ?>"<?= $tab === 'questions' ? ' aria-current="page"' : '' ?>><?= t('survey.tab_questions') ?> <span class="badge text-bg-secondary"><?= $questionCount ?></span></a></li>
        <li class="nav-item"><a class="nav-link<?= $tab === 'settings' ? ' active' : '' ?>" href="<?= e($tabUrl('settings')) ?>"<?= $tab === 'settings' ? ' aria-current="page"' : '' ?>><?= t('survey.tab_settings') ?></a></li>
    </ul>

    <ul class="nav nav-pills mb-3" aria-label="<?= t('survey.languages') ?>">
<?php foreach (locales() as $code): ?>
        <li class="nav-item">
            <a class="nav-link<?= $code === $locale ? ' active' : '' ?>" href="<?= e($localeUrl($code)) ?>"<?= $code === $locale ? ' aria-current="page"' : '' ?>>
                <?= e(locale_name($code)) ?><?= !isset($translations[$code]) ? ' <span class="badge text-bg-warning" title="' . t('survey.translation_missing') . '">!</span>' : '' ?>
            </a>
        </li>
<?php endforeach; ?>
    </ul>

<?php if ($tab === 'settings'): ?>
<?php if ($pendingClear !== null): ?>
    <div class="alert alert-warning" role="alertdialog" aria-labelledby="clear-title" id="clear-confirm">
        <h2 class="h6 fw-semibold" id="clear-title"><?= t('survey.clear_confirm_title') ?></h2>
<?php if ($pendingClear['changed']): ?>
        <p class="mb-2"><?= t('survey.clear_count_changed') ?></p>
<?php endif; ?>
        <p><?= t('survey.clear_confirm', ['{count}' => (string) $pendingClear['count']]) ?></p>
        <form method="post" action="<?= e($urlFor('settings')) ?>" class="d-flex flex-wrap align-items-center gap-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_settings">
            <input type="hidden" name="status" value="<?= e($pendingClear['status']) ?>">
            <input type="hidden" name="answer_mode" value="<?= e($pendingClear['answer_mode']) ?>">
<?php if ($pendingClear['is_public']): ?>
            <input type="hidden" name="is_public" value="1">
<?php endif; ?>
<?php if ($pendingClear['invited_only']): ?>
            <input type="hidden" name="invited_only" value="1">
<?php endif; ?>
            <input type="hidden" name="confirm_clear" value="1">
            <input type="hidden" name="confirm_count" value="<?= (int) $pendingClear['count'] ?>">
            <button class="btn btn-danger" type="submit"><?= t('survey.clear_confirm_submit') ?></button>
            <a href="<?= e($urlFor('settings')) ?>"><?= t('members.delete_cancel') ?></a>
        </form>
    </div>
<?php endif; ?>
    <div class="row g-4">
        <div class="col-lg-5">
            <form method="post" action="<?= e($urlFor('settings')) ?>" class="card card-body mb-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_settings">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.settings') ?></h2>
                <p class="mb-3"><span class="form-label d-block"><?= t('survey.default_language') ?></span> <?= e(locale_name($default)) ?>
                    <span class="form-text d-block"><?= t('survey.default_language_help') ?></span></p>
                <div class="mb-3">
                    <label class="form-label" for="survey-status"><?= t('survey.col_status') ?></label>
                    <select class="form-select" id="survey-status" name="status">
<?php foreach (Surveys::STATUSES as $status): ?>
                        <option value="<?= e($status) ?>"<?= $survey['status'] === $status ? ' selected' : '' ?>><?= t('survey.status.' . $status) ?></option>
<?php endforeach; ?>
                    </select>
                    <div class="form-text"><?= t('survey.status_help') ?></div>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label fs-6"><?= t('survey.answer_mode') ?></legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="answer_mode" id="mode-anonymous" value="anonymous"<?= $survey['answer_mode'] === 'anonymous' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="mode-anonymous"><?= t('survey.mode.anonymous') ?></label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="answer_mode" id="mode-identified" value="identified"<?= $survey['answer_mode'] === 'identified' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="mode-identified"><?= t('survey.mode.identified') ?></label>
                        <div class="form-text"><?= t('survey.mode_identified_help') ?></div>
                    </div>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" id="survey-invited" name="invited_only" value="1"<?= $survey['invited_only'] ? ' checked' : '' ?>>
                        <label class="form-check-label" for="survey-invited"><?= t('survey.invited_only') ?></label>
                        <div class="form-text"><?= t('survey.invited_only_help') ?></div>
                    </div>
                    <div class="form-check mt-3">
                        <input class="form-check-input" type="checkbox" id="survey-public" name="is_public" value="1"<?= $survey['is_public'] ? ' checked' : '' ?>>
                        <label class="form-check-label" for="survey-public"><?= t('survey.is_public') ?></label>
                        <div class="form-text"><?= t('survey.is_public_help') ?></div>
                    </div>
                </fieldset>
<?php if ($survey['response_count'] > 0): ?>
                <div class="alert alert-info small" role="note"><?= t('survey.mode_change_help') ?></div>
<?php endif; ?>
                <div><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
            </form>

            <div class="card card-body mb-4">
                <h2 class="h6 fw-semibold mb-2"><?= t('survey.link') ?></h2>
                <p class="mb-1"><code class="user-select-all"><?= e($link) ?></code></p>
                <p class="form-text mb-0"><?= t($survey['is_public'] ? 'survey.link_public_help' : 'survey.link_secret_help') ?></p>
<?php if ($survey['status'] !== 'open'): ?>
                <p class="form-text mb-0"><?= t('survey.link_not_open') ?></p>
<?php endif; ?>
            </div>

            <div class="card card-body">
                <h2 class="h6 fw-semibold mb-2"><?= t('survey.delete') ?></h2>
<?php if ($survey['response_count'] > 0): ?>
                <p class="mb-0 small"><?= t('survey.delete_blocked', ['{count}' => (string) $survey['response_count']]) ?></p>
<?php else: ?>
                <p class="small"><?= t('survey.delete_help') ?></p>
                <div><a class="btn btn-outline-danger" href="<?= e(url('admin/survey-delete') . '?id=' . $surveyId) ?>"><?= t('survey.delete') ?></a></div>
<?php endif; ?>
            </div>

<?php if ($survey['answer_mode'] === 'identified'): ?>
            <div class="card card-body mb-4" id="participants">
                <h2 class="h6 fw-semibold mb-1"><?= t('survey.participants') ?> <span class="badge text-bg-secondary"><?= count($invitations) ?></span></h2>
                <p class="form-text"><?= t($survey['invited_only'] ? 'survey.participants_help_on' : 'survey.participants_help_off') ?></p>
<?php if ($invitations === []): ?>
                <p class="small text-body-secondary"><?= t('survey.participants_none') ?></p>
<?php else: ?>
                <ul class="list-group list-group-flush mb-3">
<?php foreach ($invitations as $inv): $mayRename = $mayRenameAll || $inv['created_by'] === $actorMemberId; ?>
                    <li class="list-group-item px-0 d-flex flex-wrap align-items-center gap-2">
<?php if ($mayRename): ?>
                        <form method="post" action="<?= e($participantsUrl) ?>" class="d-flex gap-2 flex-grow-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="rename_member">
                            <input type="hidden" name="member_id" value="<?= (int) $inv['member_id'] ?>">
                            <input class="form-control form-control-sm" type="text" name="name" value="<?= e((string) ($inv['display_name'] ?? '')) ?>" maxlength="255" aria-label="<?= t('survey.member_name') ?>">
                            <button class="btn btn-sm btn-soft" type="submit"><?= t('members.save') ?></button>
                        </form>
<?php else: ?>
                        <span class="flex-grow-1 fw-semibold"><?= e((string) ($inv['display_name'] ?? '–')) ?></span>
<?php endif; ?>
                        <span class="small text-body-secondary"><?= e($inv['email']) ?><?= $inv['has_account'] ? '' : ' · ' . t('survey.not_registered') ?></span>
                        <form method="post" action="<?= e($participantsUrl) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="uninvite_member">
                            <input type="hidden" name="member_id" value="<?= (int) $inv['member_id'] ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit"><?= t('survey.uninvite') ?></button>
                        </form>
                    </li>
<?php endforeach; ?>
                </ul>
<?php endif; ?>

                <h3 class="h6 mt-2"><?= t('survey.invite_from_members') ?></h3>
                <form method="get" action="<?= e(url('admin/survey-edit')) ?>#participants" class="d-flex gap-2 mb-2" role="search">
                    <input type="hidden" name="id" value="<?= (int) $survey['id'] ?>">
                    <input type="hidden" name="tab" value="settings">
<?php if ($locale !== $default): ?>
                    <input type="hidden" name="locale" value="<?= e($locale) ?>">
<?php endif; ?>
                    <input class="form-control" type="search" name="q" value="<?= e($memberSearch) ?>" maxlength="100" placeholder="<?= t('survey.member_search') ?>" aria-label="<?= t('survey.member_search') ?>">
                    <button class="btn btn-soft" type="submit"><?= t('search.submit') ?></button>
                </form>
<?php if ($memberSearch !== '' && $searchResults === []): ?>
                <p class="small text-body-secondary"><?= t('survey.member_search_none') ?></p>
<?php endif; ?>
<?php foreach ($searchResults as $m): ?>
                <form method="post" action="<?= e($participantsUrl) ?>" class="d-flex align-items-center gap-2 py-1 border-bottom">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="invite_member">
                    <input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>">
                    <span class="flex-grow-1"><?= e((string) ($m['display_name'] ?? '–')) ?> <span class="small text-body-secondary"><?= e((string) $m['email']) ?></span></span>
                    <button class="btn btn-sm btn-primary" type="submit"><?= t('survey.invite') ?></button>
                </form>
<?php endforeach; ?>

                <h3 class="h6 mt-4"><?= t('survey.add_member') ?></h3>
                <p class="form-text"><?= t('survey.add_member_help') ?></p>
                <form method="post" action="<?= e($participantsUrl) ?>" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_member">
                    <div class="col-sm-5"><input class="form-control" type="text" name="name" value="<?= e($addTyped['name']) ?>" maxlength="255" placeholder="<?= t('survey.member_name') ?>" aria-label="<?= t('survey.member_name') ?>" required></div>
                    <div class="col-sm-5"><input class="form-control" type="email" name="email" value="<?= e($addTyped['email']) ?>" maxlength="254" placeholder="<?= t('login.email') ?>" aria-label="<?= t('login.email') ?>" required></div>
                    <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit"><?= t('survey.add_and_invite') ?></button></div>
                </form>
            </div>
<?php endif; ?>
        </div>

        <div class="col-lg-7">
            <form method="post" action="<?= e($urlFor('settings')) ?>" class="card card-body mb-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_translation">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.texts') ?></h2>
<?php if ($locale === $default): ?>
                <?= required_legend() ?>
<?php endif; ?>
<?php if ($locale !== $default): ?>
                <p class="form-text"><?= t('survey.texts_fallback_help', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="survey-title"><?= t('survey.title_field') ?><?= $locale === $default ? required_mark() : '' ?></label>
                    <input class="form-control" type="text" id="survey-title" name="title" value="<?= e($title) ?>" maxlength="<?= Surveys::TITLE_MAX ?>" lang="<?= e($locale) ?>"<?= $locale === $default ? ' required' : '' ?>>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="survey-description"><?= t('survey.description_field') ?></label>
                    <textarea class="form-control" id="survey-description" name="description" rows="4" maxlength="<?= Surveys::DESCRIPTION_MAX ?>" lang="<?= e($locale) ?>"><?= e($translationDescription) ?></textarea>
                    <div class="form-text"><?= t('survey.description_help') ?></div>
                </div>
                <div><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
            </form>
        </div>
    </div>
<?php else: ?>
<?php if ($allQuestions === []): ?>
    <p class="text-body-secondary"><?= t('survey.questions_none') ?></p>
<?php endif; ?>
<?php foreach ($surveyPages as $pi => $surveyPage): $pid = (int) $surveyPage['id']; $onPage = $questionsByPage[$pid] ?? []; ?>
    <section class="card mb-3" id="page-<?= $pid ?>" aria-labelledby="page-heading-<?= $pid ?>">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
            <h2 class="h6 fw-semibold mb-0 me-auto" id="page-heading-<?= $pid ?>"><?= t('survey.page_untitled', ['{number}' => (string) ($pi + 1)]) ?><?= isset($surveyPage['titles'][$locale]) || isset($surveyPage['titles'][$default]) ? ' · ' . e($pageHeading($surveyPage, $pi)) : '' ?></h2>
<?php if (SurveyRules::forTarget($rules, 'page', $pid) !== []): ?>
            <span class="badge text-bg-light border"><?= t('survey.rule_badge') ?></span>
<?php endif; ?>
<?php if ($pi > 0): ?>
            <button class="btn btn-sm btn-outline-secondary" type="submit" form="actions" name="act" value="break_remove:<?= $pid ?>" title="<?= t('survey.break_remove_help') ?>"><?= t('survey.break_remove') ?></button>
<?php endif; ?>
        </div>
        <details class="px-3 pt-2"<?= $editPageId === $pid ? ' open' : '' ?>>
            <summary><?= t('survey.page_texts') ?></summary>
            <form method="post" action="<?= e($urlFor('questions', null, $pid, '#page-' . $pid)) ?>" class="py-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_page">
                <input type="hidden" name="page_id" value="<?= $pid ?>">
                <div class="mb-2">
                    <label class="form-label" for="page-title-<?= $pid ?>"><?= t('survey.page_title') ?></label>
                    <input class="form-control" type="text" id="page-title-<?= $pid ?>" name="page_title" value="<?= e((string) ($surveyPage['titles'][$locale] ?? '')) ?>" maxlength="<?= SurveyPages::TITLE_MAX ?>" lang="<?= e($locale) ?>"<?= $locale !== $default && isset($surveyPage['titles'][$default]) ? ' placeholder="' . e($surveyPage['titles'][$default]) . '"' : '' ?>>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="page-intro-<?= $pid ?>"><?= t('survey.page_intro') ?></label>
                    <textarea class="form-control" id="page-intro-<?= $pid ?>" name="page_intro" rows="2" maxlength="<?= SurveyPages::INTRO_MAX ?>" lang="<?= e($locale) ?>"><?= e((string) ($surveyPage['intros'][$locale] ?? '')) ?></textarea>
                    <div class="form-text"><?= t('survey.page_help') ?></div>
                </div>
                <input type="hidden" name="_end" value="1">
                <button class="btn btn-sm btn-primary" type="submit"><?= t('members.save') ?></button>
            </form>
        </details>
<?php $rkKind = 'page'; $rkTarget = $pid; require __DIR__ . '/../partials/survey-rules-editor.php'; ?>
        <ul class="list-group list-group-flush">
<?php foreach ($onPage as $qi => $q): $qid = (int) $q['id']; $answered = $q['answer_count'] > 0; $isEdit = $editQuestion !== null && $editQuestion['id'] === $qid; ?>
            <li class="list-group-item" id="q-<?= $qid ?>">
<?php if (!$isEdit): ?>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="text-body-secondary small">#<?= (int) $q['number'] ?></span>
                    <span class="me-auto"><?= e((string) ($q['prompts'][$locale] ?? $q['prompts'][$default] ?? '')) ?>
                        <span class="badge text-bg-light border"><?= t('survey.type_' . $q['type']) ?></span>
<?php if ($q['required']): ?>
                        <span class="badge text-bg-light border"><?= t('survey.required') ?></span>
<?php endif; ?>
<?php if ($answered): ?>
                        <span class="badge text-bg-info"><?= t('survey.answer_badge', ['{count}' => (string) $q['answer_count']]) ?></span>
<?php endif; ?>
<?php if (SurveyRules::forTarget($rules, 'question', $qid) !== []): ?>
                        <span class="badge text-bg-light border"><?= t('survey.rule_badge') ?></span>
<?php endif; ?>
                    </span>
                    <button class="btn btn-sm btn-outline-secondary" type="submit" form="actions" name="act" value="move_up:<?= $qid ?>"<?= $q['number'] === 1 ? ' disabled' : '' ?>><?= t('survey.move_up') ?></button>
                    <button class="btn btn-sm btn-outline-secondary" type="submit" form="actions" name="act" value="move_down:<?= $qid ?>"<?= $q['number'] === $questionCount ? ' disabled' : '' ?>><?= t('survey.move_down') ?></button>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e($urlFor('questions', $qid, null, '#q-' . $qid)) ?>"><?= t('survey.edit') ?></a>
<?php if (!$answered): ?>
                    <button class="btn btn-sm btn-outline-danger" type="submit" form="actions" name="act" value="delete_question:<?= $qid ?>"><?= t('survey.delete_question') ?></button>
<?php endif; ?>
                </div>
<?php else: ?>
                <form method="post" action="<?= e($urlFor('questions', $qid, null, '#q-' . $qid)) ?>" class="mb-3" id="question-form-<?= $qid ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_question">
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <?= $locale === $default ? required_legend() : '' ?>
                    <div class="mb-2">
                        <label class="form-label" for="prompt-<?= $qid ?>">#<?= (int) $q['number'] ?> · <?= t('survey.prompt') ?><?= $locale === $default ? required_mark() : '' ?> <span class="badge text-bg-light border"><?= t('survey.type_' . $q['type']) ?></span></label>
                        <input class="form-control" type="text" id="prompt-<?= $qid ?>" name="q_prompt" value="<?= e($typedQuestion !== null && ($typedQuestion['question_id'] ?? null) === $qid && is_string($typedQuestion['prompt'] ?? null) ? $typedQuestion['prompt'] : (string) ($q['prompts'][$locale] ?? '')) ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>"<?= $locale === $default ? ' aria-required="true"' : '' ?><?= isset($q['prompts'][$default]) && $locale !== $default ? ' placeholder="' . e($q['prompts'][$default]) . '"' : '' ?><?= $answered ? ' readonly aria-describedby="locked-' . $qid . '"' : '' ?>>
<?php if ($answered): ?>
                        <div class="form-text" id="locked-<?= $qid ?>"><?= t('survey.question_locked_hint', ['{count}' => (string) $q['answer_count']]) ?></div>
<?php endif; ?>
                    </div>
                    <div class="form-check mb-2">
<?php if ($answered): /* locked: shown disabled; the hidden field posts the stored state (a disabled box posts nothing) */ ?>
                        <input class="form-check-input" type="checkbox" id="required-<?= $qid ?>" disabled<?= $q['required'] ? ' checked' : '' ?> aria-describedby="locked-<?= $qid ?>">
<?php if ($q['required']): ?>
                        <input type="hidden" name="q_required" value="1">
<?php endif; ?>
<?php else: ?>
                        <input class="form-check-input" type="checkbox" id="required-<?= $qid ?>" name="q_required" value="1"<?= ($typedQuestion !== null && ($typedQuestion['question_id'] ?? null) === $qid ? ($typedQuestion['required'] ?? false) === true : $q['required']) ? ' checked' : '' ?>>
<?php endif; ?>
                        <label class="form-check-label" for="required-<?= $qid ?>"><?= t('survey.required') ?></label>
                    </div>
<?php if ($q['type'] === 'single_choice'): ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="dropdown-<?= $qid ?>" name="q_dropdown" value="1"<?= ($typedQuestion !== null && ($typedQuestion['question_id'] ?? null) === $qid ? !empty($typedQuestion['dropdown']) : $q['as_dropdown']) ? ' checked' : '' ?> aria-describedby="dropdown-hint-<?= $qid ?>">
                        <label class="form-check-label" for="dropdown-<?= $qid ?>"><?= t('survey.as_dropdown') ?></label>
                        <div class="form-text" id="dropdown-hint-<?= $qid ?>"><?= t('survey.as_dropdown_hint') ?></div>
                    </div>
<?php endif; ?>
                    <?php /* Last field of the form: if PHP cut the request off (max_input_vars), this is what is missing. */ ?>
                    <input type="hidden" name="_end" value="1">
                    <button class="btn btn-sm btn-primary" type="submit"><?= t('members.save') ?></button>
                    <a class="btn btn-sm btn-link" href="<?= e($urlFor('questions', null, null, '#q-' . $qid)) ?>"><?= t('survey.close') ?></a>
                </form>
                <form method="post" action="<?= e($urlFor('questions', $qid, null, '#q-' . $qid)) ?>" class="row g-2 align-items-end mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="move_question">
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <div class="col-auto">
                        <label class="form-label" for="move-to-<?= $qid ?>"><?= t('survey.move_to') ?> (1–<?= $questionCount ?>)</label>
                        <input class="form-control" type="number" min="1" max="<?= $questionCount ?>" id="move-to-<?= $qid ?>" name="to" value="<?= (int) $q['number'] ?>">
                    </div>
                    <div class="col-auto"><button class="btn btn-sm btn-outline-secondary" type="submit"><?= t('survey.move_question') ?></button></div>
                </form>
<?php $rkKind = 'question'; $rkTarget = $qid; require __DIR__ . '/../partials/survey-rules-editor.php'; ?>
<?php if (in_array($q['type'], Questions::CHOICE_TYPES, true)): ?>
                <h3 class="h6"><?= t('survey.options') ?></h3>
<?php if ($q['options'] === []): ?>
                <p class="text-body-secondary"><?= t('survey.options_none') ?></p>
<?php elseif ($answered): ?>
                <p class="form-text" role="note"><?= t('survey.options_locked') ?></p>
<?php endif; ?>
<?php foreach ($q['options'] as $option): $oid = (int) $option['id']; ?>
                <form method="post" action="<?= e($urlFor('questions', $qid, null, '#q-' . $qid)) ?>" class="row g-2 align-items-start mb-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_option">
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <input type="hidden" name="option_id" value="<?= $oid ?>">
                    <div class="col-3 col-md-2">
                        <input class="form-control" type="number" min="0" max="<?= QuestionOptions::POSITION_MAX ?>" name="o_position" value="<?= (int) $option['position'] ?>" aria-label="<?= t('survey.position') ?>">
                    </div>
                    <div class="col-9 col-md-5">
                        <input class="form-control" type="text" name="o_label" value="<?= e((string) ($option['labels'][$locale] ?? '')) ?>" maxlength="<?= QuestionOptions::LABEL_MAX ?>" lang="<?= e($locale) ?>" aria-label="<?= t('survey.option_label') ?>"<?= isset($option['labels'][$default]) && $locale !== $default ? ' placeholder="' . e($option['labels'][$default]) . '"' : '' ?><?= $answered && $option['labels'] !== [] ? ' readonly' : '' ?>>
<?php if ($option['answer_count'] > 0): ?>
                        <div class="form-text"><?= t('survey.question_answered', ['{count}' => (string) $option['answer_count']]) ?></div>
<?php endif; ?>
                    </div>
                    <div class="col-6 col-md-2"><code><?= e($option['key']) ?></code></div>
                    <div class="col-6 col-md-3 text-end">
                        <input type="hidden" name="_end" value="1">
                        <button class="btn btn-sm btn-primary" type="submit"><?= t('members.save') ?></button>
<?php if ($option['answer_count'] === 0): ?>
                        <button class="btn btn-sm btn-outline-danger" type="submit" form="actions" name="act" value="delete_option:<?= $qid ?>:<?= $oid ?>"><?= t('survey.delete_question') ?></button>
<?php endif; ?>
                    </div>
                </form>
<?php endforeach; ?>
<?php if ($locale === $default): ?>
                <form method="post" action="<?= e($urlFor('questions', $qid, null, '#q-' . $qid)) ?>" class="row g-2 align-items-end mt-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_option">
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <div class="col-12 col-md-5">
                        <label class="form-label" for="new-label-<?= $qid ?>"><?= t('survey.new_option') ?></label>
                        <input class="form-control" type="text" id="new-label-<?= $qid ?>" name="new_label" maxlength="<?= QuestionOptions::LABEL_MAX ?>" lang="<?= e($locale) ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="new-key-<?= $qid ?>"><?= t('survey.option_key') ?></label>
                        <input class="form-control" type="text" id="new-key-<?= $qid ?>" name="new_key" maxlength="40" pattern="[a-z0-9][a-z0-9_\-]*" autocomplete="off">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="new-option-position-<?= $qid ?>"><?= t('survey.position') ?></label>
                        <input class="form-control" type="number" min="0" max="<?= QuestionOptions::POSITION_MAX ?>" id="new-option-position-<?= $qid ?>" name="new_position" placeholder="<?= t('survey.position_last') ?>">
                    </div>
                    <div class="col-12 col-md-2">
                        <input type="hidden" name="_end" value="1">
                        <button class="btn btn-sm btn-outline-primary" type="submit"><?= t('survey.new_option') ?></button>
                    </div>
                    <div class="col-12 form-text"><?= t('survey.option_key_help') ?></div>
                </form>
<?php else: ?>
                <p class="form-text"><?= t('survey.new_question_default_only', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
            </li>
<?php if ($qi < count($onPage) - 1): ?>
            <li class="list-group-item py-1 text-center bg-body-tertiary">
                <button class="btn btn-sm btn-link" type="submit" form="actions" name="act" value="break_after:<?= $qid ?>"><?= t('survey.break_after') ?></button>
            </li>
<?php endif; ?>
<?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>

<?php if ($locale === $default): ?>
    <form method="post" action="<?= e($urlFor('questions')) ?>" class="card card-body mb-4" id="add-question-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_question">
        <h2 class="h6 fw-semibold mb-3"><?= t('survey.new_question') ?></h2>
        <div class="row g-2 align-items-end mb-2">
            <div class="col-12 col-md-6">
                <label class="form-label" for="new-prompt"><?= t('survey.prompt') ?></label>
                <input class="form-control" type="text" id="new-prompt" name="new_prompt" value="<?= e($typedAdd !== null && is_string($typedAdd['new_prompt'] ?? null) ? $typedAdd['new_prompt'] : '') ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="new-type"><?= t('survey.type') ?></label>
                <select class="form-select" id="new-type" name="new_type">
<?php foreach (Questions::TYPES as $type): ?>
                    <option value="<?= e($type) ?>"<?= $typedAdd !== null && ($typedAdd['new_type'] ?? 'text') === $type ? ' selected' : '' ?>><?= t('survey.type_' . $type) ?></option>
<?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="new-required" name="new_required" value="1"<?= $typedAdd !== null && ($typedAdd['new_required'] ?? false) === true ? ' checked' : '' ?>>
                    <label class="form-check-label" for="new-required"><?= t('survey.required') ?></label>
                </div>
            </div>
        </div>
        <p class="form-text"><?= t('survey.add_question_help') ?></p>
        <input type="hidden" name="_end" value="1">
        <div><button class="btn btn-primary" type="submit"><?= t('survey.new_question') ?></button></div>
    </form>
<?php else: ?>
    <p class="form-text"><?= t('survey.new_question_default_only', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>

    <?php /* The buttons of the list belong to this one small form; the browser sends only the button that was pressed. */ ?>
    <form method="post" action="<?= e($urlFor('questions')) ?>" id="actions">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="list_action">
    </form>
<?php endif; ?>
</main>

<?php

declare(strict_types=1);

/**
 * @var array $survey @var string $locale @var array $translations @var string $title @var string $translationDescription
 * @var list<array> $surveyPages @var int $currentPageId @var int $firstPageId
 * @var list<array> $questions (of the current page) @var ?array $optionsQuestion (a choice question whose options are edited)
 * @var ?array $typed (what was typed in the questions form, if it was refused)
 * @var string $selfBase @var ?string $error @var ?string $notice
 * @var string $tab 'questions' or 'settings'
 * @var list<array> $invitations @var string $memberSearch @var list<array> $searchResults
 * @var bool $mayRenameAll @var int $actorMemberId @var array{name: string, email: string} $addTyped
 */
$default = (string) $survey['default_locale'];
$tabParam = $tab === 'settings' ? '&tab=settings' : '';
$pageUrl = static fn (int $forPage, string $code): string => $selfBase . $tabParam . ($forPage !== $firstPageId ? '&page=' . $forPage : '') . ($code !== $default ? '&locale=' . rawurlencode($code) : '');
$tabUrl = static fn (string $to): string => $selfBase . ($to === 'settings' ? '&tab=settings' : '') . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '');
$self = $pageUrl($currentPageId, $locale);
$localeUrl = static fn (string $code): string => $pageUrl($currentPageId, $code);
$pageLabel = static function (array $p) use ($locale, $default, $surveyPages): string {
    $text = (string) ($p['titles'][$locale] ?? $p['titles'][$default] ?? '');
    return $text !== '' ? $text : tr('survey.page_untitled', ['{number}' => (string) (array_search($p['id'], array_column($surveyPages, 'id'), true) + 1)]);
};
$currentPage = $surveyPages[array_search($currentPageId, array_column($surveyPages, 'id'), true)];
$link = url('survey/' . (string) $survey['slug'], null, true);
$typedValue = static fn (string $kind, int $qid, mixed $fallback): string => is_array($typed) && isset($typed[$kind][(string) $qid]) && is_string($typed[$kind][(string) $qid])
    ? $typed[$kind][(string) $qid] : (string) $fallback;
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

    <ul class="nav nav-tabs mb-4">
        <li class="nav-item"><a class="nav-link<?= $tab === 'questions' ? ' active' : '' ?>" href="<?= e($tabUrl('questions')) ?>"<?= $tab === 'questions' ? ' aria-current="page"' : '' ?>><?= t('survey.tab_questions') ?></a></li>
        <li class="nav-item"><a class="nav-link<?= $tab === 'settings' ? ' active' : '' ?>" href="<?= e($tabUrl('settings')) ?>"<?= $tab === 'settings' ? ' aria-current="page"' : '' ?>><?= t('survey.tab_settings') ?></a></li>
    </ul>

<?php if ($tab === 'settings'): ?>
    <div class="row g-4">
        <div class="col-lg-5">
            <form method="post" action="<?= e($self) ?>" class="card card-body mb-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_settings">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.settings') ?></h2>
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
                <div><a class="btn btn-outline-danger" href="<?= e(url('admin/survey-delete') . '?id=' . (int) $survey['id']) ?>"><?= t('survey.delete') ?></a></div>
<?php endif; ?>
            </div>
        </div>

        <div class="col-lg-7">
            <ul class="nav nav-pills mb-3" aria-label="<?= t('survey.languages') ?>">
<?php foreach (locales() as $code): ?>
                <li class="nav-item">
                    <a class="nav-link<?= $code === $locale ? ' active' : '' ?>" href="<?= e($localeUrl($code)) ?>"<?= $code === $locale ? ' aria-current="page"' : '' ?>>
                        <?= e(locale_name($code)) ?><?= !isset($translations[$code]) ? ' <span class="badge text-bg-warning" title="' . t('survey.translation_missing') . '">!</span>' : '' ?>
                    </a>
                </li>
<?php endforeach; ?>
            </ul>

            <form method="post" action="<?= e($self) ?>" class="card card-body mb-4">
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
                        <form method="post" action="<?= e($self) ?>#participants" class="d-flex gap-2 flex-grow-1">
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
                        <form method="post" action="<?= e($self) ?>#participants">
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
                <form method="post" action="<?= e($self) ?>#participants" class="d-flex align-items-center gap-2 py-1 border-bottom">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="invite_member">
                    <input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>">
                    <span class="flex-grow-1"><?= e((string) ($m['display_name'] ?? '–')) ?> <span class="small text-body-secondary"><?= e((string) $m['email']) ?></span></span>
                    <button class="btn btn-sm btn-primary" type="submit"><?= t('survey.invite') ?></button>
                </form>
<?php endforeach; ?>

                <h3 class="h6 mt-4"><?= t('survey.add_member') ?></h3>
                <p class="form-text"><?= t('survey.add_member_help') ?></p>
                <form method="post" action="<?= e($self) ?>#participants" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_member">
                    <div class="col-sm-5"><input class="form-control" type="text" name="name" value="<?= e($addTyped['name']) ?>" maxlength="255" placeholder="<?= t('survey.member_name') ?>" aria-label="<?= t('survey.member_name') ?>" required></div>
                    <div class="col-sm-5"><input class="form-control" type="email" name="email" value="<?= e($addTyped['email']) ?>" maxlength="254" placeholder="<?= t('login.email') ?>" aria-label="<?= t('login.email') ?>" required></div>
                    <div class="col-sm-2"><button class="btn btn-primary w-100" type="submit"><?= t('survey.add_and_invite') ?></button></div>
                </form>
            </div>
<?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="row g-4">
        <div class="col-xl-10">
            <ul class="nav nav-pills mb-3" aria-label="<?= t('survey.languages') ?>">
<?php foreach (locales() as $code): ?>
                <li class="nav-item">
                    <a class="nav-link<?= $code === $locale ? ' active' : '' ?>" href="<?= e($localeUrl($code)) ?>"<?= $code === $locale ? ' aria-current="page"' : '' ?>>
                        <?= e(locale_name($code)) ?><?= !isset($translations[$code]) ? ' <span class="badge text-bg-warning" title="' . t('survey.translation_missing') . '">!</span>' : '' ?>
                    </a>
                </li>
<?php endforeach; ?>
            </ul>

            <div class="card card-body mb-4">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.pages') ?></h2>
                <ul class="nav nav-pills mb-3" aria-label="<?= t('survey.pages') ?>">
<?php foreach ($surveyPages as $surveyPage): ?>
                    <li class="nav-item">
                        <a class="nav-link<?= $surveyPage['id'] === $currentPageId ? ' active' : '' ?>" href="<?= e($pageUrl($surveyPage['id'], $locale)) ?>"<?= $surveyPage['id'] === $currentPageId ? ' aria-current="page"' : '' ?>>
                            <?= e($pageLabel($surveyPage)) ?> <span class="badge text-bg-secondary"><?= (int) $surveyPage['question_count'] ?></span>
                        </a>
                    </li>
<?php endforeach; ?>
                </ul>
                <form method="post" action="<?= e($self) ?>" class="mb-3" id="page-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_page">
                    <input type="hidden" name="page_id" value="<?= (int) $currentPageId ?>">
                    <div class="row g-2">
                        <div class="col-12 col-md-9">
                            <label class="form-label" for="page-title"><?= t('survey.page_title') ?></label>
                            <input class="form-control" type="text" id="page-title" name="page_title" value="<?= e((string) ($currentPage['titles'][$locale] ?? '')) ?>" maxlength="<?= SurveyPages::TITLE_MAX ?>" lang="<?= e($locale) ?>"<?= $locale !== $default && isset($currentPage['titles'][$default]) ? ' placeholder="' . e($currentPage['titles'][$default]) . '"' : '' ?>>
                        </div>
                        <div class="col-12 col-md-3">
                            <label class="form-label" for="page-position"><?= t('survey.position') ?></label>
                            <input class="form-control" type="number" min="0" max="<?= SurveyPages::POSITION_MAX ?>" id="page-position" name="page_position" value="<?= (int) $currentPage['position'] ?>">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="page-intro"><?= t('survey.page_intro') ?></label>
                            <textarea class="form-control" id="page-intro" name="page_intro" rows="2" maxlength="<?= SurveyPages::INTRO_MAX ?>" lang="<?= e($locale) ?>"><?= e((string) ($currentPage['intros'][$locale] ?? '')) ?></textarea>
                            <div class="form-text"><?= t('survey.page_help') ?></div>
                        </div>
                    </div>
                    <div class="mt-2"><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
                </form>
<?php if (count($surveyPages) > 1 && $currentPage['question_count'] === 0): ?>
                <form method="post" action="<?= e($self) ?>" class="mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete_page">
                    <input type="hidden" name="page_id" value="<?= (int) $currentPageId ?>">
                    <button class="btn btn-sm btn-outline-danger" type="submit"><?= t('survey.delete_page') ?></button>
                </form>
<?php endif; ?>
                <form method="post" action="<?= e($self) ?>" id="add-page-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_page">
                    <h3 class="h6 mt-2"><?= t('survey.add_page') ?></h3>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-md-7">
                            <label class="form-label" for="new-page-title"><?= t('survey.page_title') ?></label>
                            <input class="form-control" type="text" id="new-page-title" name="new_page_title" maxlength="<?= SurveyPages::TITLE_MAX ?>" lang="<?= e($locale) ?>">
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label" for="new-page-position"><?= t('survey.position') ?></label>
                            <input class="form-control" type="number" min="0" max="<?= SurveyPages::POSITION_MAX ?>" id="new-page-position" name="new_page_position" placeholder="<?= t('survey.position_last') ?>">
                        </div>
                        <div class="col-6 col-md-3"><button class="btn btn-outline-primary" type="submit"><?= t('survey.add_page') ?></button></div>
                    </div>
                </form>
            </div>

            <form method="post" action="<?= e($self) ?>" class="card card-body mb-4" id="questions-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_questions">
                <input type="hidden" name="page_id" value="<?= (int) $currentPageId ?>">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.questions') ?> · <?= e($pageLabel($currentPage)) ?></h2>
<?php if ($locale === $default): ?>
                <?= required_legend() ?>
<?php endif; ?>
<?php if ($questions === []): ?>
                <p class="text-body-secondary"><?= t('survey.questions_none') ?></p>
<?php else: ?>
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col"><?= t('survey.position') ?></th>
                                <th scope="col"><?= t('survey.prompt') ?><?= $locale === $default ? required_mark() : '' ?></th>
                                <th scope="col"><?= t('survey.type') ?></th>
                                <th scope="col"><?= t('survey.required') ?></th>
                                <th scope="col"><span class="visually-hidden"><?= t('survey.delete_question') ?></span></th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($questions as $q): $qid = (int) $q['id']; ?>
                            <tr>
                                <td><input class="form-control" type="number" min="0" max="<?= Questions::POSITION_MAX ?>" name="q_position[<?= $qid ?>]" value="<?= e($typedValue('position', $qid, $q['position'])) ?>" aria-label="<?= t('survey.position') ?>"></td>
                                <td>
                                    <input class="form-control" type="text" name="q_prompt[<?= $qid ?>]" value="<?= e($typedValue('prompt', $qid, $q['prompts'][$locale] ?? '')) ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>" aria-label="<?= t('survey.prompt') ?>"<?= $locale === $default ? ' aria-required="true"' : '' ?><?= isset($q['prompts'][$default]) && $locale !== $default ? ' placeholder="' . e($q['prompts'][$default]) . '"' : '' ?><?= $q['answer_count'] > 0 ? ' readonly aria-describedby="locked-' . $qid . '"' : '' ?>>
<?php if ($q['answer_count'] > 0): ?>
                                    <div class="form-text" id="locked-<?= $qid ?>"><?= t('survey.question_locked_hint', ['{count}' => (string) $q['answer_count']]) ?></div>
<?php endif; ?>
<?php if (in_array($q['type'], Questions::CHOICE_TYPES, true)): ?>
                                    <div class="form-text"><a href="<?= e($selfBase . ($currentPageId !== $firstPageId ? '&page=' . $currentPageId : '') . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '') . '&question=' . $qid . '#options') ?>"><?= t('survey.options_link', ['{count}' => (string) count($q['options'])]) ?></a></div>
<?php endif; ?>
                                </td>
                                <td><?= t('survey.type_' . $q['type']) ?></td>
                                <td>
<?php if ($q['answer_count'] > 0): /* locked: shown disabled; the hidden field posts the stored state (a disabled box posts nothing) */ ?>
                                    <input class="form-check-input" type="checkbox" disabled<?= $q['required'] ? ' checked' : '' ?> aria-label="<?= t('survey.required') ?>" aria-describedby="locked-<?= $qid ?>">
<?php if ($q['required']): ?>
                                    <input type="hidden" name="q_required[<?= $qid ?>]" value="1">
<?php endif; ?>
<?php else: ?>
                                    <input class="form-check-input" type="checkbox" name="q_required[<?= $qid ?>]" value="1"<?= (is_array($typed) ? isset($typed['required'][(string) $qid]) && $typed['required'][(string) $qid] === true : $q['required']) ? ' checked' : '' ?> aria-label="<?= t('survey.required') ?>">
<?php endif; ?>
                                </td>
                                <td class="text-end">
<?php if ($q['answer_count'] === 0): ?>
                                    <button class="btn btn-sm btn-outline-danger" type="submit" form="delete-question-<?= $qid ?>"><?= t('survey.delete_question') ?></button>
<?php endif; ?>
                                </td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
<?php endif; ?>
<?php if ($locale === $default): ?>
                <h3 class="h6 mt-2"><?= t('survey.new_question') ?></h3>
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-12 col-md-5">
                        <label class="form-label" for="new-prompt"><?= t('survey.prompt') ?></label>
                        <input class="form-control" type="text" id="new-prompt" name="new_prompt" value="<?= e(is_array($typed) && is_string($typed['new_prompt'] ?? null) ? $typed['new_prompt'] : '') ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="new-type"><?= t('survey.type') ?></label>
                        <select class="form-select" id="new-type" name="new_type">
<?php foreach (Questions::TYPES as $type): ?>
                            <option value="<?= e($type) ?>"<?= is_array($typed) && ($typed['new_type'] ?? 'text') === $type ? ' selected' : '' ?>><?= t('survey.type_' . $type) ?></option>
<?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="new-position"><?= t('survey.position') ?></label>
                        <input class="form-control" type="number" min="0" max="<?= Questions::POSITION_MAX ?>" id="new-position" name="new_position" value="<?= e(is_array($typed) && is_string($typed['new_position'] ?? null) ? $typed['new_position'] : '') ?>" placeholder="<?= t('survey.position_last') ?>">
                    </div>
                    <div class="col-12 col-md-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="new-required" name="new_required" value="1"<?= is_array($typed) && ($typed['new_required'] ?? false) === true ? ' checked' : '' ?>>
                            <label class="form-check-label" for="new-required"><?= t('survey.required') ?></label>
                        </div>
                    </div>
                </div>
<?php else: ?>
                <p class="form-text"><?= t('survey.new_question_default_only', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>
                <?php /* Last field of the form: if PHP cut the request off (max_input_vars), this is what is missing. */ ?>
                <input type="hidden" name="_end" value="1">
                <div><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
            </form>
<?php if ($optionsQuestion !== null): $optionsUrl = $selfBase . ($currentPageId !== $firstPageId ? '&page=' . $currentPageId : '') . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '') . '&question=' . (int) $optionsQuestion['id']; ?>
            <form method="post" action="<?= e($optionsUrl) ?>" class="card card-body mb-4" id="options">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_options">
                <input type="hidden" name="question_id" value="<?= (int) $optionsQuestion['id'] ?>">
                <h2 class="h6 fw-semibold mb-1"><?= t('survey.options') ?></h2>
                <p class="form-text"><?= e((string) ($optionsQuestion['prompts'][$locale] ?? $optionsQuestion['prompts'][$default] ?? '')) ?> · <?= t('survey.type_' . $optionsQuestion['type']) ?></p>
<?php if ($optionsQuestion['options'] === []): ?>
                <p class="text-body-secondary"><?= t('survey.options_none') ?></p>
<?php else: ?>
<?php if ($optionsQuestion['answer_count'] > 0): ?>
                <p class="form-text" role="note"><?= t('survey.options_locked') ?></p>
<?php endif; ?>
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col"><?= t('survey.position') ?></th>
                                <th scope="col"><?= t('survey.option_label') ?></th>
                                <th scope="col"><?= t('survey.option_key') ?></th>
                                <th scope="col"><span class="visually-hidden"><?= t('survey.delete_question') ?></span></th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($optionsQuestion['options'] as $option): $oid = (int) $option['id']; ?>
                            <tr>
                                <td><input class="form-control" type="number" min="0" max="<?= QuestionOptions::POSITION_MAX ?>" name="o_position[<?= $oid ?>]" value="<?= (int) $option['position'] ?>" aria-label="<?= t('survey.position') ?>"></td>
                                <td>
                                    <input class="form-control" type="text" name="o_label[<?= $oid ?>]" value="<?= e((string) ($option['labels'][$locale] ?? '')) ?>" maxlength="<?= QuestionOptions::LABEL_MAX ?>" lang="<?= e($locale) ?>" aria-label="<?= t('survey.option_label') ?>"<?= isset($option['labels'][$default]) && $locale !== $default ? ' placeholder="' . e($option['labels'][$default]) . '"' : '' ?><?= $optionsQuestion['answer_count'] > 0 && $option['labels'] !== [] ? ' readonly' : '' ?>>
<?php if ($option['answer_count'] > 0): ?>
                                    <div class="form-text"><?= t('survey.question_answered', ['{count}' => (string) $option['answer_count']]) ?></div>
<?php endif; ?>
                                </td>
                                <td><code><?= e($option['key']) ?></code></td>
                                <td class="text-end">
<?php if ($option['answer_count'] === 0): ?>
                                    <button class="btn btn-sm btn-outline-danger" type="submit" form="delete-option-<?= $oid ?>"><?= t('survey.delete_question') ?></button>
<?php endif; ?>
                                </td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
<?php endif; ?>
<?php if ($locale === $default): ?>
                <h3 class="h6 mt-2"><?= t('survey.new_option') ?></h3>
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-12 col-md-5">
                        <label class="form-label" for="new-label"><?= t('survey.option_label') ?></label>
                        <input class="form-control" type="text" id="new-label" name="new_label" maxlength="<?= QuestionOptions::LABEL_MAX ?>" lang="<?= e($locale) ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="new-key"><?= t('survey.option_key') ?></label>
                        <input class="form-control" type="text" id="new-key" name="new_key" maxlength="40" pattern="[a-z0-9][a-z0-9_\-]*" autocomplete="off">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="new-option-position"><?= t('survey.position') ?></label>
                        <input class="form-control" type="number" min="0" max="<?= QuestionOptions::POSITION_MAX ?>" id="new-option-position" name="new_position" placeholder="<?= t('survey.position_last') ?>">
                    </div>
                </div>
                <p class="form-text"><?= t('survey.option_key_help') ?></p>
<?php else: ?>
                <p class="form-text"><?= t('survey.new_question_default_only', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>
                <input type="hidden" name="_end" value="1">
                <div><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
            </form>
<?php foreach ($optionsQuestion['options'] as $option): if ($option['answer_count'] === 0): ?>
            <form method="post" action="<?= e($optionsUrl) ?>" id="delete-option-<?= (int) $option['id'] ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_option">
                <input type="hidden" name="question_id" value="<?= (int) $optionsQuestion['id'] ?>">
                <input type="hidden" name="option_id" value="<?= (int) $option['id'] ?>">
            </form>
<?php endif; endforeach; ?>
<?php endif; ?>
<?php foreach ($questions as $q): if ($q['answer_count'] === 0): ?>
            <form method="post" action="<?= e($self) ?>" id="delete-question-<?= (int) $q['id'] ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_question">
                <input type="hidden" name="question_id" value="<?= (int) $q['id'] ?>">
            </form>
<?php endif; endforeach; ?>
        </div>
    </div>
<?php endif; ?>
</main>

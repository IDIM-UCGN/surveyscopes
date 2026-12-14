<?php

declare(strict_types=1);

/**
 * @var array $survey @var string $locale @var array $translations @var string $title @var string $translationDescription
 * @var list<array> $questions @var ?array $typed (what was typed in the questions form, if it was refused)
 * @var string $selfBase @var ?string $error @var ?string $notice
 */
$default = (string) $survey['default_locale'];
$self = $selfBase . ($locale !== $default ? '&locale=' . rawurlencode($locale) : '');
$localeUrl = static fn (string $code): string => $selfBase . ($code !== $default ? '&locale=' . rawurlencode($code) : '');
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

            <form method="post" action="<?= e($self) ?>" class="card card-body" id="questions-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_questions">
                <h2 class="h6 fw-semibold mb-3"><?= t('survey.questions') ?></h2>
<?php if ($locale === $default && $questions !== []): ?>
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
                                <th scope="col"><?= t('survey.required') ?></th>
                                <th scope="col"><span class="visually-hidden"><?= t('survey.delete_question') ?></span></th>
                            </tr>
                        </thead>
                        <tbody>
<?php foreach ($questions as $q): $qid = (int) $q['id']; ?>
                            <tr>
                                <td><input class="form-control" type="number" min="0" max="<?= Questions::POSITION_MAX ?>" name="q_position[<?= $qid ?>]" value="<?= e($typedValue('position', $qid, $q['position'])) ?>" aria-label="<?= t('survey.position') ?>"></td>
                                <td>
                                    <input class="form-control" type="text" name="q_prompt[<?= $qid ?>]" value="<?= e($typedValue('prompt', $qid, $q['prompts'][$locale] ?? '')) ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>" aria-label="<?= t('survey.prompt') ?>"<?= $locale === $default ? ' aria-required="true"' : '' ?><?= isset($q['prompts'][$default]) && $locale !== $default ? ' placeholder="' . e($q['prompts'][$default]) . '"' : '' ?>>
<?php if ($q['answer_count'] > 0): ?>
                                    <div class="form-text"><?= t('survey.question_answered', ['{count}' => (string) $q['answer_count']]) ?></div>
<?php endif; ?>
                                </td>
                                <td><input class="form-check-input" type="checkbox" name="q_required[<?= $qid ?>]" value="1"<?= (is_array($typed) ? isset($typed['required'][(string) $qid]) && $typed['required'][(string) $qid] === true : $q['required']) ? ' checked' : '' ?> aria-label="<?= t('survey.required') ?>"></td>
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
                    <div class="col-12 col-md-7">
                        <label class="form-label" for="new-prompt"><?= t('survey.prompt') ?></label>
                        <input class="form-control" type="text" id="new-prompt" name="new_prompt" value="<?= e(is_array($typed) && is_string($typed['new_prompt'] ?? null) ? $typed['new_prompt'] : '') ?>" maxlength="<?= Questions::PROMPT_MAX ?>" lang="<?= e($locale) ?>">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label" for="new-position"><?= t('survey.position') ?></label>
                        <input class="form-control" type="number" min="0" max="<?= Questions::POSITION_MAX ?>" id="new-position" name="new_position" value="<?= e(is_array($typed) && is_string($typed['new_position'] ?? null) ? $typed['new_position'] : '') ?>" placeholder="<?= t('survey.position_last') ?>">
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="new-required" name="new_required" value="1"<?= is_array($typed) && ($typed['new_required'] ?? false) === true ? ' checked' : '' ?>>
                            <label class="form-check-label" for="new-required"><?= t('survey.required') ?></label>
                        </div>
                    </div>
                </div>
<?php else: ?>
                <p class="form-text"><?= t('survey.new_question_default_only', ['{language}' => locale_name($default)]) ?></p>
<?php endif; ?>
                <p class="form-text"><?= t('survey.question_type_text') ?></p>
                <?php /* Last field of the form: if PHP cut the request off (max_input_vars), this is what is missing. */ ?>
                <input type="hidden" name="_end" value="1">
                <div><button class="btn btn-primary" type="submit"><?= t('members.save') ?></button></div>
            </form>
<?php foreach ($questions as $q): if ($q['answer_count'] === 0): ?>
            <form method="post" action="<?= e($self) ?>" id="delete-question-<?= (int) $q['id'] ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_question">
                <input type="hidden" name="question_id" value="<?= (int) $q['id'] ?>">
            </form>
<?php endif; endforeach; ?>
        </div>
    </div>
</main>

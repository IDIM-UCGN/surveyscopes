<?php

declare(strict_types=1);

/** @var list<array> $surveys @var ?string $error @var ?string $notice */
?>
<main class="admin-page">
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h1 class="admin-title"><?= t('survey.list_title') ?></h1>
            <p class="admin-sub"><?= t('survey.list_intro') ?></p>
        </div>
        <a class="btn btn-primary" href="<?= e(url('admin/survey-add')) ?>"><?= t('survey.add') ?></a>
    </div>
<?php if ($notice !== null): ?>
    <div class="alert alert-success" role="status"><?= t($notice) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
    <div class="alert alert-danger" role="alert"><?= t($error) ?></div>
<?php endif; ?>

<?php if ($surveys === []): ?>
    <div class="empty-state"><?= t('survey.list_empty') ?></div>
<?php else: ?>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th scope="col"><?= t('survey.col_title') ?></th>
                    <th scope="col"><?= t('survey.col_status') ?></th>
                    <th scope="col"><?= t('survey.col_mode') ?></th>
                    <th scope="col"><?= t('survey.col_responses') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= t('members.open') ?></span></th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($surveys as $survey): ?>
                <tr>
                    <td><a href="<?= e(url('admin/survey-edit') . '?id=' . (int) $survey['id']) ?>"><?= e((string) ($survey['title'] ?? '–')) ?></a></td>
                    <td><?= t('survey.status.' . (string) $survey['status']) ?></td>
                    <td>
                        <?= t('survey.mode.' . (string) $survey['answer_mode']) ?>
<?php if ($survey['answer_mode'] === 'anonymous'): ?>
                        <span class="text-body-secondary small">· <?= t($survey['is_public'] ? 'survey.public_link' : 'survey.secret_link') ?></span>
<?php endif; ?>
                    </td>
                    <td><?= (int) $survey['response_count'] ?></td>
                    <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="<?= e(url('admin/survey-edit') . '?id=' . (int) $survey['id']) ?>"><?= t('members.open') ?></a></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</main>

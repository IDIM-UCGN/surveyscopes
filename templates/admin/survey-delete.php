<?php

declare(strict_types=1);

/** @var array $survey @var string $surveyTitle */
$self = url('admin/survey-delete') . '?id=' . (int) $survey['id'];
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('survey.delete') ?></h1>
    <p class="admin-sub"><?= t('survey.delete_confirm', ['{title}' => $surveyTitle]) ?></p>
    <div class="row">
        <div class="col-lg-7">
            <div class="card card-body">
                <p><?= t('survey.delete_help') ?></p>
                <form method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?>
                    <button class="btn btn-danger" type="submit"><?= t('survey.delete_submit') ?></button>
                    <a class="ms-3" href="<?= e(url('admin/survey-edit') . '?id=' . (int) $survey['id']) ?>"><?= t('members.delete_cancel') ?></a>
                </form>
            </div>
        </div>
    </div>
</main>

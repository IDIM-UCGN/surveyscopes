<?php

declare(strict_types=1);

/** @var array $member */
$self = url('admin/member-delete') . '?id=' . (int) $member['id'];
?>
<main class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-8 col-lg-6">
            <h1 class="display-6 fw-bold mb-3"><?= t('members.delete') ?></h1>
            <p class="lead"><?= t('members.delete_confirm', ['{email}' => (string) $member['email']]) ?></p>
            <p><?= t('members.delete_help') ?></p>
            <form method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?>
                <button class="btn btn-danger" type="submit"><?= t('members.delete_submit') ?></button>
                <a class="ms-3" href="<?= e(url('admin/member') . '?id=' . (int) $member['id']) ?>"><?= t('members.delete_cancel') ?></a>
            </form>
        </div>
    </div>
</main>

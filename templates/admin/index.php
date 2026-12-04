<?php

declare(strict_types=1);

/** @var array $user The signed-in user, see current_user() @var array $stats see Members::stats() */
$yesNo = static fn (bool $value): string => t($value ? 'admin.yes' : 'admin.no');
?>
<main class="admin-page">
    <h1 class="admin-title"><?= t('admin.title') ?></h1>
    <p class="admin-sub"><?= t('admin.signed_in_as', ['{email}' => user_label($user)]) ?></p>

    <div class="stat-grid mb-4">
        <a class="stat-card" href="<?= e(url('admin/members')) ?>"><small><?= t('admin.stats.members') ?></small><b><?= (int) ($stats['members'] ?? 0) ?></b></a>
        <div class="stat-card"><small><?= t('admin.stats.registered') ?></small><b><?= (int) ($stats['registered'] ?? 0) ?></b></div>
        <div class="stat-card"><small><?= t('admin.stats.pending_admins') ?></small><b><?= (int) ($stats['pending_admins'] ?? 0) ?></b></div>
        <div class="stat-card"><small><?= t('admin.stats.creators') ?></small><b><?= (int) ($stats['creators'] ?? 0) ?></b></div>
    </div>

    <div class="card card-body">
    <h2 class="h6 fw-semibold mb-3"><?= t('admin.account') ?></h2>
    <dl class="row mb-4">
        <dt class="col-sm-4"><?= t('setup.display_name') ?></dt>
        <dd class="col-sm-8"><?= e((string) ($user['display_name'] ?? '')) ?: '–' ?></dd>
        <dt class="col-sm-4"><?= t('login.email') ?></dt>
        <dd class="col-sm-8"><?= e((string) $user['email']) ?></dd>
        <dt class="col-sm-4"><?= t('admin.status') ?></dt>
        <dd class="col-sm-8"><?= t('admin.status.' . (string) $user['status']) ?></dd>
        <dt class="col-sm-4"><?= t('admin.is_admin') ?></dt>
        <dd class="col-sm-8"><?= $yesNo(user_is_admin($user)) ?></dd>
        <dt class="col-sm-4"><?= t('admin.can_create_surveys') ?></dt>
        <dd class="col-sm-8"><?= $yesNo(user_can_create_surveys($user)) ?></dd>
        <dt class="col-sm-4"><?= t('admin.survey_roles') ?></dt>
        <dd class="col-sm-8"><?= t('admin.survey_roles_none') ?></dd>
    </dl>

    </div>
</main>

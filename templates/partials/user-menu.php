<?php

declare(strict_types=1);

/**
 * Account menu (public header and admin top bar): initials, full name, and a
 * drop-down with overview (admins), change password and sign out.
 * Built with <details>, no JavaScript.
 * @var array $headerUser The signed-in member, see current_user()
 */
$menuName = user_label($headerUser);
?>
<details class="user-menu">
    <summary class="user-chip" title="<?= t('menu.account') ?>"><span class="avatar" aria-hidden="true"><?= e(user_initials($headerUser)) ?></span><span class="user-chip-name"><?= e($menuName) ?></span></summary>
    <div class="user-menu-list">
        <div class="user-menu-who"><b><?= e($menuName) ?></b><small><?= t(user_is_admin($headerUser) ? 'menu.role_admin' : ($headerUser['member_id'] !== null ? 'menu.role_member' : 'menu.role_user')) ?></small></div>
        <ul class="list-unstyled mb-0">
<?php if (user_is_admin($headerUser)): ?>
            <li><a href="<?= e(url('admin')) ?>"><?= t('admin.title') ?></a></li>
<?php elseif (user_can_create_surveys($headerUser)): ?>
            <li><a href="<?= e(url('admin/surveys')) ?>"><?= t('admin.nav.surveys') ?></a></li>
<?php endif; ?>
            <li><a href="<?= e(url('password-change')) ?>"><?= t('change.title') ?></a></li>
            <li>
                <form method="post" action="<?= e(url('logout')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit"><?= t('logout.submit') ?></button>
                </form>
            </li>
        </ul>
    </div>
</details>

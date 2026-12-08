<?php

declare(strict_types=1);

/*
 * Signed-in area (administration): <head>, a sidebar on the left and a top
 * bar with breadcrumb, member search and the account menu. On narrow screens
 * the sidebar becomes a bar at the top (CSS only).
 * @var ?array $headerUser The signed-in member
 */
require __DIR__ . '/partials/head.php';

$current = current_page();
$isAdmin = user_is_admin($headerUser ?? null);
$isCreator = user_can_create_surveys($headerUser ?? null);
$navItem = static function (string $page, string $label, string $icon, array $activeFor, ?string $badge = null) use ($current): string {
    $active = in_array($current, $activeFor, true);
    return '<a class="side-link' . ($active ? ' active' : '') . '" href="' . e(url($page)) . '"' . ($active ? ' aria-current="page"' : '') . '>'
        . $icon . '<span>' . t($label) . '</span>' . ($badge !== null ? '<span class="side-badge">' . e($badge) . '</span>' : '') . '</a>';
};
$svg = static fn (string $path): string => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
$pending = $isAdmin && db_configured() ? Members::countPendingAdmins() : 0;
?>
<body class="admin-body">
<div class="admin-shell">
    <aside class="admin-sidebar" aria-label="<?= t('admin.nav.label') ?>">
        <a class="site-brand admin-brand" href="<?= e(url()) ?>">
            <img src="<?= e(site_logo_url()) ?>" alt="" height="28" class="site-logo">
            <span><?= e($siteName) ?></span>
        </a>
        <nav class="admin-nav">
<?php if ($isAdmin): ?>
            <?= $navItem('admin', 'admin.title', $svg('<rect x="3" y="3" width="7" height="9" rx="2"/><rect x="14" y="3" width="7" height="5" rx="2"/><rect x="14" y="12" width="7" height="9" rx="2"/><rect x="3" y="16" width="7" height="5" rx="2"/>'), ['admin']) ?>
            <div class="side-group"><?= t('admin.nav.manage') ?></div>
            <?= $navItem('admin/members', 'members.title', $svg('<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><circle cx="17.5" cy="9" r="2.5"/><path d="M16 14.2a5 5 0 0 1 5.5 4.8"/>'), ['admin/members', 'admin/member', 'admin/member-add', 'admin/member-delete'], $pending > 0 ? (string) $pending : null) ?>
            <?= $navItem('admin/settings', 'admin.nav.website', $svg('<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>'), ['admin/settings', 'admin/pages']) ?>
<?php endif; ?>
<?php if ($isCreator): ?>
<?php if (!$isAdmin): ?>
            <div class="side-group"><?= t('admin.nav.manage') ?></div>
<?php endif; ?>
            <?= $navItem('admin/surveys', 'admin.nav.surveys', $svg('<path d="M9 4h6a1 1 0 0 1 1 1v1H8V5a1 1 0 0 1 1-1z"/><rect x="5" y="6" width="14" height="15" rx="2"/><path d="M9 12h6M9 16h4"/>'), ['admin/surveys', 'admin/survey-add', 'admin/survey-edit', 'admin/survey-delete']) ?>
<?php endif; ?>
            <div class="side-group"><?= t('admin.nav.account') ?></div>
            <?= $navItem('password-change', 'change.title', $svg('<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>'), ['password-change']) ?>
        </nav>
        <a class="side-back" href="<?= e(url()) ?>">← <?= t('admin.nav.back') ?></a>
    </aside>
    <div class="admin-main">
        <header class="admin-topbar">
            <div class="admin-crumbs"><?= t('admin.nav.manage') ?> / <b><?= e((string) ($pageTitle ?? '')) ?></b></div>
<?php if ($isAdmin): ?>
            <form class="admin-search" method="get" action="<?= e(url('admin/members')) ?>" role="search">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
                <input type="search" name="q" placeholder="<?= t('admin.search') ?>" aria-label="<?= t('admin.search') ?>" maxlength="100">
            </form>
<?php endif; ?>
<?php if (($headerUser ?? null) !== null): ?>
<?php require __DIR__ . '/partials/user-menu.php'; ?>
<?php endif; ?>
        </header>
        <div class="admin-content">

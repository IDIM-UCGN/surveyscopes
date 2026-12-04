<?php

declare(strict_types=1);

// Public pages: <head> (SEO, styles) and the site header.
require __DIR__ . '/partials/head.php';
?>
<body class="d-flex flex-column min-vh-100">
<header class="site-header">
    <nav class="navbar navbar-expand" aria-label="<?= e($siteName) ?>">
        <div class="container flex-wrap gap-2">
            <a class="navbar-brand site-brand me-auto" href="<?= e(url()) ?>">
                <img src="<?= e(site_logo_url()) ?>" alt="" height="32" class="site-logo">
                <span><?= e($siteName) ?></span>
            </a>
            <ul class="navbar-nav align-items-center gap-3">
<?php if (surveys_page_enabled()): ?>
                <li class="nav-item">
                    <a class="nav-link<?= current_page() === 'surveys' ? ' active' : '' ?>" href="<?= e(url('surveys')) ?>"<?= current_page() === 'surveys' ? ' aria-current="page"' : '' ?>><?= t('surveys.title') ?></a>
                </li>
<?php endif; ?>
<?php if (($headerUser ?? null) === null): ?>
<?php if (current_page() !== 'login'): ?>
                <li class="nav-item">
                    <a class="btn btn-sm btn-soft" href="<?= e(url('login')) ?>"><?= t('login.title') ?></a>
                </li>
<?php endif; ?>
<?php else: ?>
                <li class="nav-item">
<?php require __DIR__ . '/partials/user-menu.php'; ?>
                </li>
<?php endif; ?>
            </ul>
        </div>
    </nav>
</header>

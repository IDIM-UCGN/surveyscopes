<?php

declare(strict_types=1);

/**
 * Tabs of the admin area "Website": general preferences, then the editable
 * pages. @var string $websiteTab 'general' or a page key (front, imprint, privacy)
 * @var ?string $websiteLocale language of the page tabs (null = current)
 */
$tabLocale = $websiteLocale ?? lang();
?>
<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link<?= $websiteTab === 'general' ? ' active' : '' ?>" href="<?= e(url('admin/settings')) ?>"<?= $websiteTab === 'general' ? ' aria-current="page"' : '' ?>><?= t('settings.tab_general') ?></a>
    </li>
<?php foreach (Pages::EDITABLE as $key): ?>
    <li class="nav-item">
        <a class="nav-link<?= $websiteTab === $key ? ' active' : '' ?>" href="<?= e(url('admin/pages') . '?page=' . rawurlencode($key) . '&locale=' . rawurlencode($tabLocale)) ?>"<?= $websiteTab === $key ? ' aria-current="page"' : '' ?>><?= t('pages.page.' . $key) ?></a>
    </li>
<?php endforeach; ?>
</ul>

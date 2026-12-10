<?php

declare(strict_types=1);

/*
 * Language chooser: one select that navigates on change (assets/js/app.js) and, without
 * JavaScript, a "Go" button that submits to /language. Shown only if there is more than one
 * language. Used in the footer of both layouts (templates/layout-footer.php and
 * templates/admin-layout-footer.php); the current page is carried over to the other language.
 */
?>
<?php if (count(locales()) > 1): ?>
        <form class="lang-switch d-flex gap-2" action="/language" method="get">
            <select name="to" class="form-select form-select-sm" aria-label="<?= t('footer.language') ?>" data-nav>
<?php foreach (locales() as $code): ?>
                <option value="<?= e(url(current_page(), $code)) ?>" lang="<?= e($code) ?>"<?= $code === lang() ? ' selected' : '' ?>><?= e(locale_name($code)) ?></option>
<?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-sm btn-outline-secondary" data-nav-submit><?= t('footer.language_go') ?></button>
        </form>
<?php endif; ?>

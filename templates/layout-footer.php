<?php

declare(strict_types=1);
?>
<footer class="site-footer mt-auto">
    <div class="container d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3 py-4">
        <div>
            <ul class="list-inline mb-1">
                <li class="list-inline-item"><a href="<?= e(url('imprint')) ?>"><?= t('imprint.title') ?></a></li>
                <li class="list-inline-item"><a href="<?= e(url('privacy')) ?>"><?= t('privacy.title') ?></a></li>
            </ul>
            <p class="mb-0 small footer-muted">
                &copy; <?= date('Y') ?> <?= e(site_name()) ?> &middot;
                <a href="https://www.surveyscopes.org/"><?= t('footer.powered') ?></a>
            </p>
        </div>
<?php require __DIR__ . '/partials/language-switch.php'; ?>
    </div>
</footer>
</body>
</html>

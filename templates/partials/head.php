<?php

declare(strict_types=1);

/**
 * SEO head + site header.
 * Page variables: $pageTitle, $pageDescription, $noIndex (bool), $noFollow (bool), $jsonLd (array|null)
 */
$siteName = site_name();
$fullTitle = ($pageTitle ?? '') !== '' && $pageTitle !== $siteName ? $pageTitle . ' – ' . $siteName : $siteName;
$headDescription = trim((string) ($pageDescription ?? '')) ?: (string) setting('site_description', '');
$noIndex = $noIndex ?? false;
$noFollow = $noFollow ?? false;
$robots = $noIndex ? 'noindex, ' . ($noFollow ? 'nofollow' : 'follow') : null;
if ($robots !== null) {
    header('X-Robots-Tag: ' . $robots);
}
$canonical = url(current_page(), lang(), true);
$ogImage = (string) setting('og_image', config('seo.og_image', '/assets/img/og-image.png'));
if (str_starts_with($ogImage, '/')) {
    $ogImage = url_default(ltrim($ogImage, '/'));
}
?>
<!doctype html>
<html lang="<?= e(lang()) ?>"<?= color_scheme() !== SS_COLOR_SCHEMES[0] ? ' data-scheme="' . e(color_scheme()) . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!empty($noReferrer)): ?>
    <meta name="referrer" content="no-referrer">
<?php endif; ?>
    <title><?= e($fullTitle) ?></title>
<?php if ($headDescription !== ''): ?>
    <meta name="description" content="<?= e($headDescription) ?>">
<?php endif; ?>
<?php if ($noIndex): ?>
    <meta name="robots" content="<?= e($robots) ?>">
<?php else: ?>
    <link rel="canonical" href="<?= e($canonical) ?>">
<?php foreach (locales() as $code): ?>
    <link rel="alternate" hreflang="<?= e($code) ?>" href="<?= e(url(current_page(), $code, true)) ?>">
<?php endforeach; ?>
    <link rel="alternate" hreflang="x-default" href="<?= e(url_default(current_page())) ?>">
<?php endif; ?>
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= e($siteName) ?>">
    <meta property="og:title" content="<?= e($fullTitle) ?>">
<?php if ($headDescription !== ''): ?>
    <meta property="og:description" content="<?= e($headDescription) ?>">
<?php endif; ?>
    <meta property="og:url" content="<?= e($canonical) ?>">
    <meta property="og:locale" content="<?= t('_og_locale') ?>">
    <meta property="og:image" content="<?= e($ogImage) ?>">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="theme-color" content="<?= e(SS_SCHEME_THEME_COLOR[color_scheme()]) ?>">
    <link rel="icon" href="<?= e(default_logo_url()) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-5.3.8/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/css/app.css?v=<?= e(app_version()) ?>">
<?php if (is_string(config('custom_css')) && config('custom_css') !== ''): ?>
    <link rel="stylesheet" href="<?= e((string) config('custom_css')) ?>?v=<?= e(app_version()) ?>">
<?php endif; ?>
<?php if (!empty($jsonLd)): ?>
    <script type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php endif; ?>
    <script src="/assets/js/app.js?v=<?= e(app_version()) ?>" defer></script>
</head>

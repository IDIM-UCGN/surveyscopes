<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/pages');

require_admin();

// Which page and which language are edited: ?page=front|imprint|privacy&locale=<code>.
$pageKey = is_string($_GET['page'] ?? null) && in_array($_GET['page'], Pages::EDITABLE, true) ? (string) $_GET['page'] : Pages::EDITABLE[0];
$locale = is_string($_GET['locale'] ?? null) && in_array($_GET['locale'], locales(), true) ? (string) $_GET['locale'] : lang();
$self = url('admin/pages') . '?page=' . rawurlencode($pageKey) . '&locale=' . rawurlencode($locale);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? str_replace(["\r\n", "\r"], "\n", (string) $_POST[$key]) : '';
    $title = trim($field('title'));
    $body = trim($field('body'));
    $meta = trim($field('meta_description'));
    $eyebrow = trim(str_replace("\n", ' ', $field('eyebrow')));

    $error = null;
    foreach ([$title, $body, $meta, $eyebrow] as $value) {
        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[^\P{C}\n\t]/u', $value) === 1) {
            $error = 'pages.invalid';
        }
    }
    if ($error === null && (mb_strlen($title, 'UTF-8') > Pages::TITLE_MAX || mb_strlen($meta, 'UTF-8') > Pages::META_MAX
        || mb_strlen($body, 'UTF-8') > Pages::BODY_MAX || mb_strlen($eyebrow, 'UTF-8') > 120)) {
        $error = 'pages.too_long';
    }
    if ($error !== null) {
        flash('error', $error);
        flash('page_old', ['page' => $pageKey, 'locale' => $locale, 'title' => mb_substr($title, 0, Pages::TITLE_MAX, 'UTF-8'),
            'body' => mb_substr($body, 0, Pages::BODY_MAX, 'UTF-8'), 'meta_description' => mb_substr($meta, 0, Pages::META_MAX, 'UTF-8'),
            'eyebrow' => mb_substr($eyebrow, 0, 120, 'UTF-8')]);
    } else {
        Pages::save($pageKey, $locale, $title, $body, $meta);
        if ($pageKey === 'front') {
            // The line above the headline is a setting per language: {"de": "…", "en": "…"}.
            $raw = settings_all()['front_eyebrow'] ?? null;
            $lines = is_array($raw) ? $raw : [];
            if ($eyebrow === '') {
                unset($lines[$locale]);
            } else {
                $lines[$locale] = $eyebrow;
            }
            $lines === [] ? Settings::delete('front_eyebrow') : Settings::set('front_eyebrow', $lines);
        }
        flash('notice', 'pages.saved');
    }
    header('Location: ' . $self, true, 303);
    exit;
}

$stored = Pages::find($pageKey, $locale);
$old = take_flash('page_old');
$old = is_array($old) && ($old['page'] ?? null) === $pageKey && ($old['locale'] ?? null) === $locale ? $old : null;
$error = take_flash('error');
$notice = take_flash('notice');
render('admin/pages', [
    'pageTitle' => tr('admin.nav.website'),
    'noIndex' => true,
    'noFollow' => true,
    'pageKey' => $pageKey,
    'locale' => $locale,
    'title' => (string) ($old['title'] ?? $stored['title'] ?? ''),
    'body' => (string) ($old['body'] ?? $stored['body'] ?? ''),
    'metaDescription' => (string) ($old['meta_description'] ?? $stored['meta_description'] ?? ''),
    'eyebrow' => (string) ($old['eyebrow'] ?? (is_array(settings_all()['front_eyebrow'] ?? null) ? (settings_all()['front_eyebrow'][$locale] ?? '') : '')),
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

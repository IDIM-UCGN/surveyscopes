<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
page('admin/settings');

$user = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_require();
    $action = $_POST['action'] ?? 'save';

    if ($action === 'test_mail') {
        // A test message to the signed-in admin, with the saved settings.
        $sent = send_mail(
            (string) $user['email'],
            tr('settings.test_subject', ['{site}' => site_name()]),
            tr('settings.test_body', ['{site}' => site_name(), '{from}' => (string) mail_from()])
        );
        flash($sent ? 'notice' : 'error', $sent ? 'settings.test_sent' : 'settings.test_failed');
        header('Location: ' . url('admin/settings'), true, 303);
        exit;
    }

    $siteName = $_POST['site_name'] ?? null;
    $mailFrom = $_POST['mail_from'] ?? null;
    $error = null;
    $cleanName = null;
    try {
        $cleanName = is_string($siteName) ? Members::cleanDisplayName($siteName) : null;
    } catch (InvalidArgumentException) {
        $cleanName = null;
    }
    if ($cleanName === null || mb_strlen($cleanName, 'UTF-8') > 100) {
        $error = 'settings.invalid_site_name';
    } elseif (!is_string($mailFrom) || (trim($mailFrom) !== '' && Members::validEmail($mailFrom) === null)) {
        $error = 'settings.invalid_mail_from';
    }

    if ($error !== null) {
        flash('error', $error);
    } else {
        Settings::set('site_name', $cleanName);
        if (trim((string) $mailFrom) === '') {
            Settings::delete('mail_from'); // back to config mail.from
        } else {
            Settings::set('mail_from', Members::validEmail((string) $mailFrom));
        }
        flash('notice', 'settings.saved');
    }
    header('Location: ' . url('admin/settings'), true, 303);
    exit;
}

$error = take_flash('error');
$notice = take_flash('notice');
$storedFrom = setting('mail_from');
render('admin/settings', [
    'pageTitle' => tr('settings.title'),
    'noIndex' => true,
    'noFollow' => true,
    'siteName' => site_name(),
    'mailFrom' => is_string($storedFrom) ? $storedFrom : '',
    'configFrom' => is_string(config('mail.from')) ? (string) config('mail.from') : '',
    'effectiveFrom' => mail_from(),
    // Read-only: base_url comes from the configuration file only.
    'baseUrl' => trusted_base_url(),
    'baseUrlInvalid' => trim((string) (is_string(config('base_url')) ? config('base_url') : '')) !== '' && trusted_base_url() === null,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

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

    // The scheme is optional in the request (absent: unchanged); a value that is not one of the schemes is refused.
    $scheme = $_POST['color_scheme'] ?? null;
    if ($error === null && $scheme !== null && (!is_string($scheme) || !in_array($scheme, SS_COLOR_SCHEMES, true))) {
        $error = 'settings.invalid_scheme';
    }

    // A new logo is stored first: if it is refused, nothing else is saved either.
    $logo = $_FILES['logo'] ?? null;
    if ($error === null && is_array($logo) && ($logo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $problem = site_logo_store($logo);
        if ($problem !== null) {
            $error = 'settings.' . $problem;
        }
    } elseif ($error === null && ($_POST['remove_logo'] ?? '') === '1') {
        site_logo_remove();
    }

    if ($error !== null) {
        flash('error', $error);
    } else {
        Settings::set('show_survey_list', ($_POST['show_survey_list'] ?? '') === '1');
        Settings::set('site_name', $cleanName);
        if ($scheme !== null) {
            Settings::set('color_scheme', $scheme);
        }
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
    'pageTitle' => tr('admin.nav.website'),
    'noIndex' => true,
    'noFollow' => true,
    'siteNameField' => site_name(),
    'schemeChosen' => color_scheme(),
    'mailFrom' => is_string($storedFrom) ? $storedFrom : '',
    'configFrom' => is_string(config('mail.from')) ? (string) config('mail.from') : '',
    'effectiveFrom' => mail_from(),
    'surveysEnabled' => surveys_page_enabled(),
    'logoUrl' => site_logo_url(),
    'hasLogo' => site_logo_file() !== null,
    'error' => is_string($error) ? $error : null,
    'notice' => is_string($notice) ? $notice : null,
]);

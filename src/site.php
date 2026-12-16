<?php

declare(strict_types=1);

/*
 * Site-wide options an admin sets on the preferences page: the logo and
 * whether the public surveys page exists. Requires src/bootstrap.php.
 */

/** Uploaded logos: PNG, JPEG or WebP (no SVG: it can contain scripts). */
const SS_LOGO_TYPES = [IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
const SS_LOGO_MAX_BYTES = 1048576;
const SS_LOGO_MAX_PIXELS = 4000;
const SS_LOGO_PATTERN = '/\Alogo-[0-9a-f]{16}\.(png|jpg|webp)\z/';
const SS_DEFAULT_LOGO = '/assets/img/logo.svg';

/** Colour schemes an admin can choose (setting color_scheme); the first is the default. */
const SS_COLOR_SCHEMES = ['green', 'blue', 'teal', 'indigo', 'violet', 'pink', 'red', 'orange', 'ochre', 'slate'];
/** Browser toolbar colour (meta theme-color) per scheme: the dark accent. */
const SS_SCHEME_THEME_COLOR = [
    'green' => '#0f8a5f',
    'blue' => '#1a4596',
    'teal' => '#0a5f63',
    'indigo' => '#3730a3',
    'violet' => '#5b21b6',
    'pink' => '#9d174d',
    'red' => '#991b1b',
    'orange' => '#9a3412',
    'ochre' => '#7c5212',
    'slate' => '#1e293b',
];

/** The chosen colour scheme: one of SS_COLOR_SCHEMES, 'green' for a missing or unknown value. */
function color_scheme(): string
{
    $value = setting('color_scheme', SS_COLOR_SCHEMES[0]);
    return is_string($value) && in_array($value, SS_COLOR_SCHEMES, true) ? $value : SS_COLOR_SCHEMES[0];
}

/** Default logo (used while no logo is uploaded) in the colours of the chosen scheme. */
function default_logo_url(): string
{
    $scheme = color_scheme();
    return $scheme === SS_COLOR_SCHEMES[0] ? SS_DEFAULT_LOGO : '/assets/img/logo-' . $scheme . '.svg';
}

/** Is the public surveys page switched on? (setting show_survey_list, default yes) */
function surveys_page_enabled(): bool
{
    return (bool) setting('show_survey_list', true);
}

/** Directory of uploaded files: never web-accessible (.htaccess) and kept by deployments. */
function uploads_dir(): string
{
    return SS_ROOT . '/uploads';
}

/** File name of the uploaded logo (in uploads/), or null if there is none or it is missing. */
function site_logo_file(): ?string
{
    $file = setting('logo_file');
    return is_string($file) && preg_match(SS_LOGO_PATTERN, $file) === 1 && is_file(uploads_dir() . '/' . $file) ? $file : null;
}

/** URL of the logo for <img>: the uploaded one (served by site-logo.php) or the default. */
function site_logo_url(): string
{
    $file = site_logo_file();
    return $file === null ? default_logo_url() : '/site-logo?v=' . substr(hash('sha256', $file), 0, 12);
}

/**
 * Store an uploaded logo from $_FILES['…']. Returns null on success, else the
 * key of the problem: logo_failed, logo_too_large, logo_type. Replaces (and
 * deletes) the previous logo only when the new one is stored.
 */
function site_logo_store(array $upload): ?string
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        return 'logo_too_large';
    }
    $tmp = $upload['tmp_name'] ?? '';
    if ($error !== UPLOAD_ERR_OK || !is_string($tmp) || !is_uploaded_file($tmp)) {
        return 'logo_failed';
    }
    $size = @filesize($tmp);
    if ($size === false || $size > SS_LOGO_MAX_BYTES) {
        return 'logo_too_large';
    }
    // The file's content decides the type, never its name or the browser's claim.
    $info = @getimagesize($tmp);
    if (!is_array($info) || !isset(SS_LOGO_TYPES[$info[2]])
        || $info[0] < 1 || $info[1] < 1 || $info[0] > SS_LOGO_MAX_PIXELS || $info[1] > SS_LOGO_MAX_PIXELS) {
        return 'logo_type';
    }
    $dir = uploads_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        app_log('logo: uploads/ cannot be created');
        return 'logo_failed';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    $name = 'logo-' . bin2hex(random_bytes(8)) . '.' . SS_LOGO_TYPES[$info[2]][0];
    if (!@move_uploaded_file($tmp, $dir . '/' . $name)) {
        app_log('logo: the uploaded file cannot be moved to uploads/');
        return 'logo_failed';
    }
    $old = site_logo_file();
    Settings::set('logo_file', $name);
    if ($old !== null) {
        @unlink($dir . '/' . $old);
    }
    return null;
}

/** Remove the uploaded logo (back to the default). */
function site_logo_remove(): void
{
    $old = site_logo_file();
    Settings::delete('logo_file');
    if ($old !== null) {
        @unlink(uploads_dir() . '/' . $old);
    }
}

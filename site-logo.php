<?php

declare(strict_types=1);

/*
 * Serves the logo an admin uploaded (uploads/ itself is not web-accessible).
 * The URL carries a version (?v=…), so the image can be cached for long.
 * Without an uploaded logo: a redirect to the default logo.
 */

require __DIR__ . '/src/bootstrap.php';

$file = site_logo_file();
if ($file === null) {
    header('Location: ' . default_logo_url(), true, 302);
    exit;
}
$path = uploads_dir() . '/' . $file;
$type = 'application/octet-stream';
foreach (SS_LOGO_TYPES as [$extension, $mime]) {
    if (str_ends_with($file, '.' . $extension)) {
        $type = $mime;
    }
}
header('Content-Type: ' . $type);
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
readfile($path);

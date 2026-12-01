<?php

declare(strict_types=1);

/*
 * Application log. Some shared hosts disable PHP's error_log() function
 * (disable_functions); calling it then throws an Error, and inside the
 * exception handler that turns every page into an empty HTTP 500. So all
 * logging goes through app_log(): error_log() when it exists, otherwise a
 * file in data/logs/ (data/ is never web-accessible and survives deployments).
 */

/** Log one line, prefixed with "[surveyscopes]". Never throws. */
function app_log(string $message): void
{
    $line = '[surveyscopes] ' . str_replace(["\r", "\n"], ' ', $message);
    if (function_exists('error_log')) {
        error_log($line);
        return;
    }
    $dir = dirname(__DIR__) . '/data/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    @file_put_contents($dir . '/surveyscopes.log', gmdate('Y-m-d H:i:s') . ' UTC ' . $line . "\n", FILE_APPEND | LOCK_EX);
}

<?php

declare(strict_types=1);

// Minimum PHP version (docs/architecture.md §1). Checked before anything
// else, with a clear message instead of an obscure error later on.
if (PHP_VERSION_ID < 80300) {
    $message = 'SurveyScopes requires PHP 8.3 or newer; this server runs PHP ' . PHP_VERSION . '.';
    if (function_exists('error_log')) { // some hosts disable it, see src/log.php
        error_log('[surveyscopes] ' . $message);
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "500 Internal Server Error\n";
    exit;
}

const SS_ROOT = __DIR__ . '/..';

// Maintenance mode during deployments (see docs/instances.md). Checked before
// any other file is loaded: while files are being uploaded, the others may be
// missing or from different versions, so this answer needs nothing else.
if (is_file(SS_ROOT . '/.maintenance') && PHP_SAPI !== 'cli') {
    $german = str_starts_with(strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 'de');
    http_response_code(503);
    header('Retry-After: 60');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="' . ($german ? 'de' : 'en') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . ($german ? 'Wartung' : 'Maintenance') . '</title></head>'
        . '<body style="font-family:system-ui,sans-serif;text-align:center;padding:4rem 1rem">'
        . '<h1>' . ($german ? 'Wartung' : 'Maintenance') . '</h1><p>'
        . ($german ? 'Diese Seite wird gerade aktualisiert und ist gleich wieder erreichbar.' : 'This site is being updated and will be back in a moment.')
        . '</p></body></html>';
    exit;
}

require __DIR__ . '/log.php';
require __DIR__ . '/config.php';
require __DIR__ . '/view.php';
require __DIR__ . '/i18n.php';
require __DIR__ . '/db.php';
require __DIR__ . '/migrate.php';
require __DIR__ . '/content.php';
require __DIR__ . '/repositories/Members.php';
require __DIR__ . '/repositories/MemberProfiles.php';
require __DIR__ . '/repositories/AuditLog.php';
require __DIR__ . '/repositories/Users.php';
require __DIR__ . '/repositories/LoginAttempts.php';
require __DIR__ . '/repositories/PasswordResets.php';
require __DIR__ . '/repositories/RegistrationTokens.php';
require __DIR__ . '/repositories/Settings.php';
require __DIR__ . '/repositories/Pages.php';
require __DIR__ . '/repositories/Surveys.php';
require __DIR__ . '/repositories/SurveyPages.php';
require __DIR__ . '/repositories/SurveyInvitations.php';
require __DIR__ . '/repositories/Questions.php';
require __DIR__ . '/repositories/QuestionOptions.php';
require __DIR__ . '/repositories/SurveyRules.php';
require __DIR__ . '/repositories/SurveyDrafts.php';
require __DIR__ . '/repositories/Responses.php';
require __DIR__ . '/auth.php'; // no session here: only login and account pages start one
require __DIR__ . '/csrf.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/account.php';
require __DIR__ . '/site.php';
require __DIR__ . '/registration.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/surveys.php';
require __DIR__ . '/survey_answers.php';
require __DIR__ . '/survey_rules.php';
require __DIR__ . '/survey_flow.php';
require __DIR__ . '/admin_search.php';

$GLOBALS['ss_config'] = load_config(SS_ROOT . '/config');
date_default_timezone_set((string) config('timezone', 'UTC'));

// Uncaught errors: log details, show a neutral page (no internals to visitors).
set_exception_handler(static function (Throwable $e): void {
    app_log($e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        // Command line (tests, tools/): no HTML page, and a non-zero exit code so that
        // scripts and CI notice the failure. The details were logged above.
        fwrite(STDERR, 'surveyscopes: startup failed: ' . $e::class . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Retry-After: 120');
        header('Content-Type: text/html; charset=utf-8');
    }
    try {
        if (!isset($GLOBALS['ss_strings'])) {
            set_locale(browser_locale());
        }
        $GLOBALS['ss_status_page'] = 'error';
        require SS_ROOT . '/templates/status.php';
    } catch (Throwable $inner) {
        // The error page itself failed (e.g. the database is down): plain text, never an empty 500.
        app_log('error page failed: ' . $inner::class . ': ' . $inner->getMessage());
        echo "503 Service Unavailable
";
    }
});


ensure_schema();

/**
 * Start a page: take the locale from the URL prefix, or redirect
 * prefix-less URLs to the browser language. Unknown prefixes are 404.
 */
function page(string $name): void
{
    $GLOBALS['ss_page'] = $name;
    $prefix = path_prefix();

    if ($prefix === null) {
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        header('Vary: Accept-Language');
        header('Cache-Control: no-cache');
        header('Location: ' . url($name, browser_locale()) . ($query !== '' ? '?' . $query : ''), true, 302);
        exit;
    }

    if (!in_array($prefix, locales(), true)) {
        set_locale(browser_locale());
        not_found();
    }

    set_locale($prefix);
}

/** Version string of the running code. */
function app_version(): string
{
    return trim((string) @file_get_contents(SS_ROOT . '/VERSION')) ?: 'dev';
}

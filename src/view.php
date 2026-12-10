<?php

declare(strict_types=1);

function e(?string $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function request_path(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    return is_string($path) && $path !== '' ? $path : '/';
}

/** URL of a page in a locale: url('index') -> /de/, url('surveys', 'en') -> /en/surveys */
function url(string $page = 'index', ?string $locale = null, bool $absolute = false): string
{
    $path = '/' . ($locale ?? lang()) . '/' . ($page === 'index' ? '' : $page);
    if (!$absolute) {
        return $path;
    }
    $base = rtrim((string) config('base_url', ''), '/');
    if ($base === '' && isset($_SERVER['HTTP_HOST'])) {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $base = ($https ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
    }
    return $base . $path;
}

/** Absolute URL without language prefix (x-default, sitemap, robots). */
function url_default(string $page = 'index'): string
{
    $absolute = url('index', default_locale(), true);
    $base = substr($absolute, 0, -strlen('/' . default_locale() . '/'));
    return $base . '/' . ($page === 'index' ? '' : $page);
}

function current_page(): string
{
    return $GLOBALS['ss_page'] ?? 'index';
}

/** The mark after the label of a required field (a field the server refuses to save empty). */
function required_mark(): string
{
    return ' <span class="required-mark" aria-hidden="true">*</span>';
}

/** The line that explains the mark; put it near the top of a form that shows any. */
function required_legend(): string
{
    return '<p class="required-legend small text-body-secondary mb-3"><span class="required-mark" aria-hidden="true">*</span> ' . t('form.required_legend') . '</p>';
}

/** Render templates/<name>.php inside the layout. */
function render(string $template, array $vars = [], int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    // The header shows the user menu. Read the signed-in member before any output, because
    // that may start the session; visitors without a session cookie still get none.
    if (!array_key_exists('headerUser', $vars)) {
        try {
            $vars['headerUser'] = function_exists('current_user') && !headers_sent() ? current_user() : null;
        } catch (Throwable $e) {
            app_log('user menu: ' . $e::class . ': ' . $e->getMessage());
            $vars['headerUser'] = null;
        }
    }
    extract($vars, EXTR_SKIP);
    // Administration and account pages use the layout with the sidebar.
    $layout = str_starts_with($template, 'admin/') || ($vars['adminLayout'] ?? false) === true ? 'admin-layout' : 'layout';
    require SS_ROOT . '/templates/' . $layout . '-header.php';
    require SS_ROOT . '/templates/' . $template . '.php';
    require SS_ROOT . '/templates/' . $layout . '-footer.php';
}

/** Name shown for a member: the full name, else the e-mail address. */
function user_label(array $user): string
{
    $name = $user['display_name'] ?? null;
    return is_string($name) && $name !== '' ? $name : (string) ($user['email'] ?? '');
}

/** Initials for the avatar: first letters of the first and last word of the name, else of the e-mail address. */
function user_initials(array $user): string
{
    $name = $user['display_name'] ?? null;
    if (is_string($name) && trim($name) !== '') {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $first = mb_substr((string) ($words[0] ?? ''), 0, 1, 'UTF-8');
        $last = count($words) > 1 ? mb_substr((string) end($words), 0, 1, 'UTF-8') : '';
        return mb_strtoupper($first . $last, 'UTF-8');
    }
    return mb_strtoupper(mb_substr((string) ($user['email'] ?? '?'), 0, 1, 'UTF-8'), 'UTF-8');
}

/** Render the 404 page and stop. */
function not_found(): void
{
    $GLOBALS['ss_page'] = 'index';
    render('404', ['pageTitle' => tr('404.title'), 'noIndex' => true], 404);
    exit;
}

/**
 * Minimal, safe text markup for admin-managed content:
 * blank line = paragraph, "## " section heading (h2), "### " sub-heading (h3),
 * "- " lists,
 * **bold**, *italic*, [text](https://…). Everything is escaped first.
 */
function markup(string $text): string
{
    $inline = static function (string $line): string {
        $line = e($line);
        $line = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $line);
        $line = preg_replace('/\*(.+?)\*/', '<em>$1</em>', $line);
        return preg_replace_callback(
            '/\[([^\]]+)\]\(((?:https?:\/\/|mailto:|\/)[^\s)]+)\)/',
            fn (array $m): string => '<a href="' . $m[2] . '">' . $m[1] . '</a>',
            $line
        );
    };

    $html = '';
    foreach (preg_split("/\R{2,}/", trim(str_replace("\r", '', $text))) as $block) {
        $lines = explode("\n", $block);
        // A heading line may be followed directly by its text (no blank line).
        if (preg_match('/^(#{1,3}) (.+)$/', $lines[0], $m) === 1) {
            $level = max(2, strlen($m[1])); // the page title is the only <h1>
            $html .= "<h{$level}>" . $inline($m[2]) . "</h{$level}>\n";
            array_shift($lines);
            if ($lines === []) {
                continue;
            }
        }
        if (array_filter($lines, fn ($l) => !str_starts_with($l, '- ')) === []) {
            $html .= "<ul>\n" . implode('', array_map(
                fn ($l) => '<li>' . $inline(substr($l, 2)) . "</li>\n",
                $lines
            )) . "</ul>\n";
        } else {
            $html .= '<p>' . implode("<br>\n", array_map($inline, $lines)) . "</p>\n";
        }
    }
    return $html;
}

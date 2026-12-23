<?php

declare(strict_types=1);

/*
 * HTTP tests: start PHP's built-in server with tools/dev-router.php and make
 * real requests (cookies, redirects, headers). Included by tests/run.php only
 * with SS_TEST_HTTP=1, which also needs SS_TEST_DB=1.
 *
 * The server reads the repository's own configuration, so config/secrets.php
 * must contain the test database and an app_key of at least 32 characters.
 * These tests EMPTY members, users, login_attempts, registration_tokens, member_profiles and audit_log, create
 * and remove data/setup-token, and replace config/local.php for the registration
 * tests (the original is put back): only for a throw-away environment (as in CI).
 *
 * Requests use plain sockets (HTTP/1.0), so they need neither curl nor
 * $http_response_header.
 */

const SS_HTTP_PASSWORD = 'correct horse battery';

/** A free TCP port on 127.0.0.1. */
function http_free_port(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($server === false) {
        throw new RuntimeException('No free port: ' . $errstr);
    }
    $name = (string) stream_socket_get_name($server, false);
    fclose($server);
    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/** Start the built-in server; returns the process resource. */
function http_start(int $port, array $ini = []): mixed
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $extra = [];
    foreach ($ini as $key => $value) { // extra php.ini settings, e.g. a low max_input_vars
        array_push($extra, '-d', $key . '=' . $value);
    }
    $process = proc_open(
        // Like some shared hosts: error_log(), mail() and chmod() are disabled (see src/log.php).
        // OPcache (always built in since PHP 8.5, on for the built-in server) re-checks files only every 2
        // seconds, so a config/local.php that a test has just rewritten could still be served from the cache.
        [PHP_BINARY, '-d', 'disable_functions=error_log,mail,chmod', '-d', 'opcache.enable=0', ...$extra, '-S', '127.0.0.1:' . $port, 'tools/dev-router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes,
        (string) realpath(SS_ROOT)
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the built-in server.');
    }
    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            return $process;
        }
        usleep(100_000);
    }
    proc_terminate($process);
    throw new RuntimeException('The built-in server did not start.');
}

/**
 * One request. $jar is the cookie jar (name => value), updated from Set-Cookie.
 * Returns ['status' => int, 'headers' => name (lower case) => list of values, 'body' => string].
 */
function http_request(string $method, string $path, array $form = [], array &$jar = [], array $headers = [], array $files = []): array
{
    $port = (int) $GLOBALS['ss_http']['port'];
    $body = $form !== [] ? http_build_query($form) : '';
    $contentType = 'application/x-www-form-urlencoded';
    if ($files !== []) {
        // multipart/form-data: $files maps a field name to [file name, content, type]
        $boundary = '----ssTest' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($form as $name => $value) {
            $body .= '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as $name => [$fileName, $content, $type]) {
            $body .= '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $fileName . '"' . "\r\n"
                . 'Content-Type: ' . $type . "\r\n\r\n" . $content . "\r\n";
        }
        $body .= '--' . $boundary . "--\r\n";
        $contentType = 'multipart/form-data; boundary=' . $boundary;
    }
    $lines = [$method . ' ' . $path . ' HTTP/1.0', 'Host: 127.0.0.1:' . $port, 'Connection: close'];
    if ($jar !== []) {
        $lines[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($jar), $jar));
    }
    foreach ($headers as $header) {
        $lines[] = $header;
    }
    if ($body !== '') {
        $lines[] = 'Content-Type: ' . $contentType;
        $lines[] = 'Content-Length: ' . strlen($body);
    }
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
    if ($socket === false) {
        throw new RuntimeException('Cannot connect to the test server: ' . $errstr);
    }
    stream_set_timeout($socket, 15);
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    $raw = (string) stream_get_contents($socket);
    fclose($socket);

    [$head, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    $headLines = explode("\r\n", $head);
    preg_match('#^HTTP/\S+ (\d{3})#', $headLines[0], $m);
    $parsed = [];
    foreach (array_slice($headLines, 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))][] = trim($value);
        }
    }
    foreach ($parsed['set-cookie'] ?? [] as $cookie) {
        [$name, $value] = array_pad(explode('=', explode(';', $cookie, 2)[0], 2), 2, '');
        if (preg_match('/expires=Thu, 01 Jan 1970|max-age=0/i', $cookie) === 1) {
            unset($jar[$name]);
        } else {
            $jar[$name] = $value;
        }
    }
    return ['status' => (int) ($m[1] ?? 0), 'headers' => $parsed, 'body' => $content];
}

/** The CSRF token of a page. */
function http_csrf(string $html): string
{
    return preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

/** Text of the first alert box of a page, or null. */
function http_alert(string $html): ?string
{
    if (preg_match('#<div class="alert [^"]*"[^>]*>(.*?)</div>#s', $html, $m) !== 1) {
        return null;
    }
    return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** is_file() for a file the server process may have changed (PHP caches stat results per process). */
function http_file_exists(string $path): bool
{
    clearstatcache(true, $path);
    return is_file($path);
}

function http_location(array $response): ?string
{
    return $response['headers']['location'][0] ?? null;
}

/** A member with an account; returns the member id. */
function http_person(string $email, bool $admin): int
{
    $id = Members::create($email, $admin, null);
    test_account_for($id, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    return $id;
}

/** Sign in through the form; returns the response of the POST. */
function http_login(array &$jar, string $email, string $password = SS_HTTP_PASSWORD, array $extra = [], string $lang = 'en'): array
{
    $page = http_request('GET', '/' . $lang . '/login', [], $jar);
    return http_request('POST', '/' . $lang . '/login', ['_csrf' => http_csrf($page['body']), 'email' => $email, 'password' => $password] + $extra, $jar);
}

foreach (['survey_rules', 'answers', 'responses', 'question_translations', 'questions', 'survey_translations', 'surveys', 'audit_log', 'member_profiles', 'registration_tokens', 'login_attempts', 'users', 'members'] as $table) {
    db()->exec('DELETE FROM ' . $table);
}
$GLOBALS['ss_http'] = ['port' => http_free_port(), 'process' => null];
$setupToken = SS_ROOT . '/data/setup-token';

test('HTTP: the built-in server starts and login is configured', function (): void {
    $GLOBALS['ss_http']['process'] = http_start($GLOBALS['ss_http']['port']);
    register_shutdown_function(static function (): void {
        if (is_resource($GLOBALS['ss_http']['process'] ?? null)) {
            proc_terminate($GLOBALS['ss_http']['process']);
        }
    });
    $jar = [];
    $r = http_request('GET', '/en/login', [], $jar);
    same(200, $r['status'], 'login page');
    ok(str_contains($r['body'], 'name="_csrf"'), 'login form shown (config/secrets.php needs an app_key of at least 32 characters)');
});

test('HTTP: public pages set no cookie; robots.txt lists the account pages', function (): void {
    foreach (['/en/', '/de/', '/en/surveys', '/de/imprint', '/en/privacy', '/sitemap.xml', '/robots.txt'] as $path) {
        $jar = [];
        $r = http_request('GET', $path, [], $jar);
        same(200, $r['status'], 'GET ' . $path);
        same(false, isset($r['headers']['set-cookie']), 'no cookie on ' . $path);
    }
    $jar = [];
    $robots = http_request('GET', '/robots.txt', [], $jar)['body'];
    foreach (['login', 'logout', 'setup', 'admin'] as $account) {
        ok(str_contains($robots, 'Disallow: /*/' . $account . "\n"), 'Disallow for ' . $account);
    }
    $home = http_request('GET', '/en/', [], $jar)['body'];
    ok(str_contains($home, 'class="btn btn-sm btn-soft" href="/en/login"'), 'sign-in button in the header');
});

test('HTTP: login page', function (): void {
    $jar = [];
    $r = http_request('GET', '/en/login', [], $jar);
    same(200, $r['status'], 'status');
    ok(str_contains($r['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
    ok(in_array('no-store', $r['headers']['cache-control'] ?? [], true), 'Cache-Control: no-store');
    $cookie = implode(' | ', $r['headers']['set-cookie'] ?? []);
    ok(str_contains($cookie, 'ss_session='), 'session cookie');
    ok(str_contains($cookie, 'HttpOnly'), 'HttpOnly');
    ok(str_contains($cookie, 'SameSite=Lax'), 'SameSite=Lax');
    ok(!str_contains($cookie, 'Secure'), 'no Secure flag under the plain-http built-in server');
    ok(http_csrf($r['body']) !== '', 'CSRF field');
    ok(str_contains($r['body'], 'autocomplete="current-password"'), 'password field');
    $de = http_request('GET', '/de/login', [], $jar);
    same(200, $de['status'], 'German page');
    ok(str_contains($de['body'], 'Anmelden'), 'German text');
});

test('HTTP: POST without a valid CSRF token is answered with 400', function (): void {
    http_person('admin@example.org', true);
    $jar = [];
    $page = http_request('GET', '/en/login', [], $jar);
    $token = http_csrf($page['body']);
    $fields = ['email' => 'admin@example.org', 'password' => SS_HTTP_PASSWORD];
    foreach (['missing' => [], 'wrong' => ['_csrf' => 'wrong'], 'zeros' => ['_csrf' => str_repeat('0', 64)], 'array' => ['_csrf' => [$token]]] as $name => $extra) {
        $r = http_request('POST', '/en/login', $fields + $extra, $jar);
        same(400, $r['status'], $name . ': status');
        ok(str_contains($r['body'], 'Request could not be verified'), $name . ': message');
    }
    $r = http_request('GET', '/en/admin', [], $jar);
    same(302, $r['status'], 'still not signed in after the rejected posts');
});

test('HTTP: every kind of login failure gives the same message', function (): void {
    $pw = SS_HTTP_PASSWORD;
    $cases = [
        'wrong password' => ['admin@example.org', 'wrong password 1'],
        'unknown e-mail' => ['nobody@example.org', $pw],
        'invalid e-mail' => ['not-an-address', $pw],
        'non-ASCII e-mail' => ['admín@example.org', $pw],
        'password too long' => ['admin@example.org', str_repeat('a', 73)],
        'empty password' => ['admin@example.org', ''],
    ];
    $messages = [];
    foreach ($cases as $name => [$email, $password]) {
        $jar = [];
        $r = http_login($jar, $email, $password);
        same(303, $r['status'], $name . ': status');
        same('/en/login', http_location($r), $name . ': back to the form');
        $page = http_request('GET', '/en/login', [], $jar);
        $messages[$name] = http_alert($page['body']);
        ok(!str_contains($page['body'], $password) || $password === '', $name . ': password never shown again');
        $again = http_request('GET', '/en/login', [], $jar);
        same(null, http_alert($again['body']), $name . ': message is shown only once');
    }
    same(['E-mail address or password is incorrect.'], array_values(array_unique($messages)), 'one and the same message');

    $jar = [];
    $r = http_login($jar, 'admin@example.org', 'wrong password 1');
    $page = http_request('GET', '/en/login', [], $jar);
    ok(str_contains($page['body'], 'value="admin@example.org"'), 'the e-mail address is kept in the form');
});

test('HTTP: admin login, dashboard, logout', function (): void {
    $jar = [];
    $page = http_request('GET', '/en/login', [], $jar);
    $idBefore = $jar['ss_session'] ?? '';
    $r = http_request('POST', '/en/login', ['_csrf' => http_csrf($page['body']), 'email' => 'ADMIN@example.org', 'password' => SS_HTTP_PASSWORD], $jar);
    same(303, $r['status'], 'login status');
    same('/en/admin', http_location($r), 'login goes to the dashboard');
    ok(($jar['ss_session'] ?? '') !== $idBefore, 'session id changed at login');

    $dash = http_request('GET', '/en/admin', [], $jar);
    same(200, $dash['status'], 'dashboard');
    ok(str_contains($dash['body'], 'Signed in as admin@example.org'), 'e-mail address');
    ok(str_contains($dash['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
    ok(in_array('no-store', $dash['headers']['cache-control'] ?? [], true), 'no-store');
    ok(preg_match('#Administrator</dt>\s*<dd class="col-sm-8">yes</dd>#', $dash['body']) === 1, 'admin: yes');
    ok(preg_match('#May create surveys</dt>\s*<dd class="col-sm-8">yes</dd>#', $dash['body']) === 1, 'may create surveys: yes (admin)');
    $de = http_request('GET', '/de/admin', [], $jar);
    ok(str_contains($de['body'], 'Angemeldet als admin@example.org'), 'German dashboard');

    $login = http_request('GET', '/en/login', [], $jar);
    same(302, $login['status'], 'login page redirects a signed-in admin');
    same('/en/admin', http_location($login), 'to the dashboard');

    $page = http_request('GET', '/en/logout', [], $jar);
    same(200, $page['status'], 'logout confirmation');
    $token = http_csrf($page['body']);
    $old = $jar;
    $r = http_request('POST', '/en/logout', [], $jar);
    same(400, $r['status'], 'logout POST without token');
    same(200, http_request('GET', '/en/admin', [], $jar)['status'], 'still signed in after the rejected logout');
    $r = http_request('POST', '/en/logout', ['_csrf' => $token], $jar);
    same(303, $r['status'], 'logout status');
    same('/en/login?logged_out=1', http_location($r), 'logout redirect');
    $page = http_request('GET', '/en/login?logged_out=1', [], $jar);
    same('You have been signed out.', http_alert($page['body']), 'signed-out message');
    same(302, http_request('GET', '/en/admin', [], $jar)['status'], 'dashboard needs a login again');
    $replay = http_request('GET', '/en/admin', [], $old);
    same(302, $replay['status'], 'the old session cookie no longer works');

    $none = [];
    $r = http_request('GET', '/en/logout', [], $none);
    same([302, '/en/login'], [$r['status'], http_location($r)], 'GET logout while signed out');
    $r = http_request('POST', '/en/logout', ['_csrf' => 'x'], $none);
    same([303, '/en/login'], [$r['status'], http_location($r)], 'POST logout while signed out');
    same(false, isset($r['headers']['set-cookie']), 'no cookie for a signed-out logout');
});

test('HTTP: the next parameter is used only for local admin URLs', function (): void {
    $jar = [];
    $r = http_request('GET', '/en/admin', [], $jar);
    same([302, '/en/login?next=%2Fen%2Fadmin'], [$r['status'], http_location($r)], 'dashboard redirects to login with next');
    same(false, isset($r['headers']['set-cookie']), 'no cookie before the login page');

    $page = http_request('GET', '/en/login?next=%2Fde%2Fadmin', [], $jar);
    ok(str_contains($page['body'], '<input type="hidden" name="next" value="/de/admin">'), 'valid next is kept in the form');
    $page = http_request('GET', '/en/login?next=' . rawurlencode('https://evil.example'), [], $jar);
    ok(!str_contains($page['body'], 'name="next"'), 'invalid next is dropped from the form');

    $r = http_login($jar, 'admin@example.org', SS_HTTP_PASSWORD, ['next' => '/de/admin']);
    same([303, '/de/admin'], [$r['status'], http_location($r)], 'valid next is honoured');

    foreach (['https://evil.example', '//evil.example', '/\\evil.example', "/en/admin\n", '/en/admin%0A', "/en/admin\r\nX: y", '/fr/admin', 'javascript:alert(1)', '/en/login'] as $bad) {
        $fresh = [];
        $r = http_login($fresh, 'admin@example.org', SS_HTTP_PASSWORD, ['next' => $bad]);
        same([303, '/en/admin'], [$r['status'], http_location($r)], 'bad next ' . json_encode($bad));
    }
});

test('HTTP: a member without the admin flag', function (): void {
    $id = http_person('member@example.org', false);
    $jar = [];
    $r = http_login($jar, 'member@example.org');
    same([303, '/en/'], [$r['status'], http_location($r)], 'goes to the front page');
    $home = http_request('GET', '/en/', [], $jar);
    same(200, $home['status'], 'front page');
    ok(str_contains($home['body'], 'You are signed in. Your account has no access to the administration yet.'), 'notice shown');
    $again = http_request('GET', '/en/', [], $jar);
    ok(!str_contains($again['body'], 'no access to the administration'), 'notice shown only once');

    $r = http_request('GET', '/en/admin', [], $jar);
    same(403, $r['status'], 'dashboard is forbidden');
    ok(str_contains($r['body'], 'Access denied'), '403 page');
    ok(in_array('no-store', $r['headers']['cache-control'] ?? [], true), '403 is not cached');
    // The header's user menu shows the member their own address; the page content itself does not.
    ok(!str_contains((string) strstr($r['body'], '</header>'), 'member@example.org'), 'no account details in the 403 page content');

    $r = http_request('GET', '/en/login', [], $jar);
    same(302, $r['status'], 'login page redirects a signed-in member');

    Members::setStatus($id, 'disabled');
    $r = http_request('GET', '/en/admin', [], $jar);
    same([302, '/en/login?next=%2Fen%2Fadmin'], [$r['status'], http_location($r)], 'a disabled member counts as signed out');
    $fresh = [];
    $r = http_login($fresh, 'member@example.org');
    same('/en/login', http_location($r), 'a disabled member cannot sign in');
});

test('HTTP: setup page exists only while a valid token file exists', function () use ($setupToken): void {
    @mkdir(dirname($setupToken), 0777, true);
    @unlink($setupToken);

    $jar = [];
    $none = [];
    $setup = http_request('GET', '/en/setup', [], $jar);
    $unknown = http_request('GET', '/en/nonexistent', [], $none);
    same(404, $setup['status'], 'no token file: 404');
    same($unknown['body'], $setup['body'], 'identical to an unknown page');
    same(false, isset($setup['headers']['set-cookie']), 'no cookie');
    same(404, http_request('POST', '/en/setup', ['token' => 'x'], $jar)['status'], 'POST without a token file: 404');

    $token = bin2hex(random_bytes(20));
    file_put_contents($setupToken, $token . "\n");
    $page = http_request('GET', '/en/setup', [], $jar);
    same(200, $page['status'], 'token file present: page shown');
    ok(preg_match('#type="password" id="setup-token" name="token" autocomplete="off"#', $page['body']) === 1, 'token field is a password field without autocomplete');
    ok(str_contains($page['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
    $csrf = http_csrf($page['body']);
    $pw = SS_HTTP_PASSWORD;
    $origin = 'http://127.0.0.1:' . $GLOBALS['ss_http']['port'];
    Settings::delete('base_url');
    ok(!str_contains($page['body'], 'name="base_url"'), 'the setup form has no site address field');
    ok(!str_contains($page['body'], 'base_url') && !str_contains($page['body'], $origin . '<'), 'the site address is not shown on the setup page');
    same(null, settings_all(true)['base_url'] ?? null, 'the setup page saves no site address');
    $fields = ['_csrf' => $csrf, 'token' => $token, 'email' => 'first@example.org', 'password' => $pw, 'password_repeat' => $pw];

    same(400, http_request('POST', '/en/setup', array_diff_key($fields, ['_csrf' => 1]), $jar)['status'], 'POST without CSRF token');
    ok(http_file_exists($setupToken), 'token file untouched by the rejected post');

    $r = http_request('POST', '/en/setup', ['token' => 'wrong'] + $fields, $jar);
    same([303, '/en/setup'], [$r['status'], http_location($r)], 'wrong token: back to the form');
    same('The setup token is not correct.', http_alert(http_request('GET', '/en/setup', [], $jar)['body']), 'wrong token message');
    $r = http_request('POST', '/en/setup', ['password_repeat' => 'different password'] + $fields, $jar);
    same('The two passwords do not match.', http_alert(http_request('GET', '/en/setup', [], $jar)['body']), 'mismatch message');
    $r = http_request('POST', '/en/setup', ['email' => 'not an address'] + $fields, $jar);
    ok(str_contains((string) http_alert(http_request('GET', '/en/setup', [], $jar)['body']), 'valid e-mail address'), 'invalid e-mail message');
    same(null, settings_all(true)['base_url'] ?? null, 'nothing saved by the failures');
    ok(http_file_exists($setupToken), 'token file still there after the failures');
    same(null, Members::findByEmail('first@example.org'), 'nothing created by the failures');

    $page = http_request('GET', '/en/setup', [], $jar);
    $fields['_csrf'] = http_csrf($page['body']);
    $r = http_request('POST', '/en/setup', $fields + ['base_url' => 'https://posted.example.org'], $jar); // an extra field must not be saved anywhere
    same([303, '/en/login'], [$r['status'], http_location($r)], 'success: redirect to login');
    ok(!http_file_exists($setupToken), 'token file deleted');
    same(null, settings_all(true)['base_url'] ?? null, 'setup saved no site address, even though one was posted');
    same(null, settings_all(true)['_base_url'] ?? null, 'and remembered none');
    same('The administrator account is ready. You can sign in now.', http_alert(http_request('GET', '/en/login', [], $jar)['body']), 'success message');
    same(404, http_request('GET', '/en/setup', [], $jar)['status'], 'the page is gone again');
    $r = http_login($jar, 'first@example.org');
    same([303, '/en/admin'], [$r['status'], http_location($r)], 'the new admin can sign in');
    same(200, http_request('GET', '/en/admin', [], $jar)['status'], 'and reach the dashboard');
    @unlink($setupToken);
});

test('HTTP: routing of the admin pages', function (): void {
    $jar = [];
    $r = http_request('GET', '/admin', [], $jar);
    same([302, '/en/admin'], [$r['status'], http_location($r)], '/admin without language');
    $r = http_request('GET', '/admin', [], $jar, ['Accept-Language: de']);
    same([302, '/de/admin'], [$r['status'], http_location($r)], '/admin with Accept-Language: de');
    $r = http_request('GET', '/en/admin/', [], $jar);
    same([301, '/en/admin'], [$r['status'], http_location($r)], 'trailing slash');
    $r = http_request('GET', '/de/admin', [], $jar);
    same([302, '/de/login?next=%2Fde%2Fadmin'], [$r['status'], http_location($r)], '/de/admin signed out');
    same(404, http_request('GET', '/en/admin/nope', [], $jar)['status'], 'unknown admin page');
    same(404, http_request('GET', '/fr/admin', [], $jar)['status'], 'unsupported language');
});

test('HTTP: header: sign-in button when signed out, user menu when signed in; front page without account buttons', function (): void {
    $jar = [];
    $home = http_request('GET', '/en/', [], $jar);
    same(1, substr_count($home['body'], 'href="/en/login"'), 'one sign-in link: the header button (not in the hero, not in the footer)');
    ok(str_contains($home['body'], 'class="btn btn-sm btn-soft" href="/en/login"'), 'sign-in button in the header');
    ok(!str_contains($home['body'], 'user-menu'), 'no user menu when signed out');
    ok(!str_contains($home['body'], 'There are no public surveys'), 'no survey list on the front page');
    same(false, isset($home['headers']['set-cookie']), 'still no cookie for visitors');
    $loginPage = http_request('GET', '/en/login', [], $jar)['body'];
    same(0, substr_count($loginPage, 'class="btn btn-sm btn-soft" href="/en/login"'), 'no sign-in button in the header of the login page itself');

    $menuAdminId = http_person('menu-admin@example.org', true);
    Members::setDisplayName($menuAdminId, 'Mia Menu');
    $admin = [];
    http_login($admin, 'menu-admin@example.org');
    foreach (['/en/', '/en/surveys', '/en/imprint', '/en/admin'] as $path) {
        $page = http_request('GET', $path, [], $admin)['body'];
        ok(str_contains($page, '<details class="user-menu">'), 'user menu on ' . $path);
        ok(str_contains($page, '<span class="user-chip-name">Mia Menu</span>'), 'with the full name on ' . $path);
        ok(!str_contains($page, 'class="btn btn-sm btn-soft" href="/en/login"'), 'no sign-in button on ' . $path);
    }
    $page = http_request('GET', '/en/', [], $admin)['body'];
    ok(str_contains($page, '<li><a href="/en/admin">Dashboard</a></li>'), 'admin: overview link');
    ok(str_contains($page, '<li><a href="/en/password-change">Change password</a></li>'), 'change password link');
    ok(preg_match('#<form method="post" action="/en/logout">\s*<input type="hidden" name="_csrf" value="[0-9a-f]{64}">#', $page) === 1, 'sign out as a POST form with CSRF token');
    ok(!str_contains($page, 'btn-lg" href="/en/password-change"'), 'no account buttons in the hero');

    http_person('menu-member@example.org', false);
    $member = [];
    http_login($member, 'menu-member@example.org');
    $page = http_request('GET', '/en/', [], $member)['body'];
    ok(str_contains($page, '<span class="user-chip-name">menu-member@example.org</span>'), 'no name: the e-mail address is shown');
    ok(!str_contains($page, 'href="/en/admin"'), 'member without admin flag: no overview link');
    $logout = http_request('POST', '/en/logout', ['_csrf' => http_csrf($page)], $member);
    same(303, $logout['status'], 'sign out from the menu works');
    ok(str_contains(http_request('GET', '/en/', [], $member)['body'], 'href="/en/login"'), 'signed out again: the sign-in button is back');
    db()->exec('DELETE FROM login_attempts');
    $login = http_request('GET', '/en/login', [], $jar)['body'];
    ok(str_contains($login, 'href="/en/password-forgot"'), 'forgot-password link');
    ok(str_contains($login, 'href="/en/register"'), 'register button');
    $register = http_request('GET', '/de/register', [], $jar);
    same(200, $register['status'], 'register page');
    ok(str_contains($register['body'], '<meta name="robots" content="noindex, nofollow">'), 'register page noindex');
});

test('HTTP: forgot password gives one answer for every address', function (): void {
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    http_person('forgot@example.org', false);
    $messages = [];
    foreach (['forgot@example.org', 'unknown@example.org'] as $email) {
        $jar = [];
        $page = http_request('GET', '/en/password-forgot', [], $jar);
        same(200, $page['status'], 'forgot page');
        $r = http_request('POST', '/en/password-forgot', ['_csrf' => http_csrf($page['body']), 'email' => $email], $jar);
        same([303, '/en/password-forgot'], [$r['status'], http_location($r)], 'PRG for ' . $email);
        $messages[] = http_alert(http_request('GET', '/en/password-forgot', [], $jar)['body']);
    }
    ok($messages[0] !== null && $messages[0] === $messages[1], 'identical message for a known and an unknown address');
    $jar = [];
    $r = http_request('POST', '/en/password-forgot', ['email' => 'forgot@example.org'], $jar);
    same(400, $r['status'], 'CSRF required');
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
});

test('HTTP: reset link handling', function (): void {
    $jar = [];
    $r = http_request('GET', '/en/password-reset?token=' . str_repeat('0', 64), [], $jar);
    same([303, '/en/password-reset'], [$r['status'], http_location($r)], 'token moved out of the URL');
    ok(in_array('no-referrer', $r['headers']['referrer-policy'] ?? [], true), 'Referrer-Policy: no-referrer');
    $page = http_request('GET', '/en/password-reset', [], $jar);
    same(200, $page['status'], 'reset page');
    ok(str_contains($page['body'], 'This link is invalid'), 'unknown token: invalid-link message');
    ok(!str_contains($page['body'], 'name="password"'), 'no password form for an invalid link');
});

test('HTTP: change password needs a signed-in member', function (): void {
    $jar = [];
    $r = http_request('GET', '/en/password-change', [], $jar);
    same([302, '/en/login'], [$r['status'], http_location($r)], 'signed out: to the login page');
    http_person('changer@example.org', false);
    http_login($jar, 'changer@example.org');
    $page = http_request('GET', '/en/password-change', [], $jar);
    same(200, $page['status'], 'change page for a member');
    $r = http_request('POST', '/en/password-change', [
        '_csrf' => http_csrf($page['body']),
        'current_password' => SS_HTTP_PASSWORD,
        'password' => 'a brand new password',
        'password_repeat' => 'a brand new password',
    ], $jar);
    same(303, $r['status'], 'PRG');
    $after = http_request('GET', '/en/password-change', [], $jar);
    same(200, $after['status'], 'still signed in after the change');
    ok(str_contains((string) http_alert($after['body']), 'Your password has been changed'), 'success message');
    $fresh = [];
    same('/en/', http_location(http_login($fresh, 'changer@example.org', 'a brand new password')), 'new password works');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: admin preferences: site name, sender, test mail; the site address is read-only', function (): void {
    $original = db()->query("SELECT value, source FROM settings WHERE setting_key = 'site_name'")->fetch();
    Settings::delete('_base_url');
    Settings::delete('base_url');
    http_person('prefs-admin@example.org', true);
    $jar = [];
    http_login($jar, 'prefs-admin@example.org');
    same(null, settings_all(true)['_base_url'] ?? null, 'signing in does not remember a site address');
    same(null, settings_all(true)['base_url'] ?? null, 'and saves none');

    $page = http_request('GET', '/en/admin/settings', [], $jar);
    same(200, $page['status'], 'preferences page');
    ok(!str_contains($page['body'], 'name="base_url"'), 'no input field for the site address');
    ok(!str_contains($page['body'], 'base_url') && !str_contains($page['body'], 'settings-base-url'), 'the site address is not shown to admins');

    $good = ['action' => 'save', 'site_name' => 'Prefs Test Site', 'mail_from' => ''];
    $r = http_request('POST', '/en/admin/settings', ['_csrf' => http_csrf($page['body']), 'mail_from' => 'not-an-address'] + $good, $jar);
    same(303, $r['status'], 'PRG');
    ok(str_contains((string) http_alert(http_request('GET', '/en/admin/settings', [], $jar)['body']), 'valid sender address'), 'invalid sender rejected');

    $page = http_request('GET', '/en/admin/settings', [], $jar);
    http_request('POST', '/en/admin/settings', ['_csrf' => http_csrf($page['body']), 'mail_from' => 'Sender@Example.org', 'base_url' => 'https://posted.example.org'] + $good, $jar);
    $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
    ok(str_contains($page, 'value="Prefs Test Site"'), 'site name saved');
    ok(str_contains($page, 'value="sender@example.org"'), 'sender saved, normalised');
    same(null, settings_all(true)['base_url'] ?? null, 'a posted base_url is not saved anywhere');
    ok(!str_contains($page, 'posted.example.org'), 'and not shown');
    ok(str_contains(http_request('GET', '/en/', [], $jar)['body'], 'Prefs Test Site'), 'site name used on the site');

    $r = http_request('POST', '/en/admin/settings', ['_csrf' => http_csrf($page), 'action' => 'test_mail'], $jar);
    same(303, $r['status'], 'test mail: PRG');
    ok(http_alert(http_request('GET', '/en/admin/settings', [], $jar)['body']) !== null, 'test mail: result shown');

    $member = [];
    http_person('prefs-member@example.org', false);
    http_login($member, 'prefs-member@example.org');
    same(403, http_request('GET', '/en/admin/settings', [], $member)['status'], 'members without the admin flag: 403');

    Settings::delete('mail_from');
    if (is_array($original)) {
        db()->prepare("UPDATE settings SET value = ?, source = ? WHERE setting_key = 'site_name'")
            ->execute([$original['value'], $original['source']]);
    } else {
        Settings::delete('site_name');
    }
    db()->exec('DELETE FROM login_attempts');
});

/* -------------------------------------------------------------- registration */

/**
 * Let the test server write its mail to a temporary directory and know a site address: the server
 * reads config/local.php on every request, so it is replaced for the duration of the registration tests
 * (and put back, also if the run dies, by a shutdown function). $baseUrl null = no site address.
 * Returns the log directory.
 */
function http_mail_start(?string $baseUrl): string
{
    $local = SS_ROOT . '/config/local.php';
    if (!array_key_exists('local_backup', $GLOBALS['ss_http'])) {
        $GLOBALS['ss_http']['local_backup'] = is_file($local) ? (string) file_get_contents($local) : false;
        register_shutdown_function('http_mail_stop');
    }
    $dir = sys_get_temp_dir() . '/ss-http-mail-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $config = ['mail' => ['transport' => 'log', 'from' => 'noreply@example.org', 'envelope_from' => null, 'log_dir' => $dir]];
    if ($baseUrl !== null) {
        $config['base_url'] = $baseUrl;
    }
    file_put_contents($local, "<?php\nreturn " . var_export($config, true) . ";\n");
    $GLOBALS['ss_http']['mail_dir'] = $dir;
    return $dir;
}

/** Remove the temporary mail directory and put the original config/local.php back (or remove ours). */
function http_mail_stop(): void
{
    if (!array_key_exists('local_backup', $GLOBALS['ss_http'] ?? [])) {
        return;
    }
    $local = SS_ROOT . '/config/local.php';
    if ($GLOBALS['ss_http']['local_backup'] === false) {
        @unlink($local);
    } else {
        file_put_contents($local, $GLOBALS['ss_http']['local_backup']);
    }
    unset($GLOBALS['ss_http']['local_backup']);
    $dir = $GLOBALS['ss_http']['mail_dir'] ?? null;
    if (is_string($dir) && is_dir($dir)) {
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.*') ?: []) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($dir);
    }
}

/** The mails the server wrote, oldest first, as [headers, text]; the files are removed. */
function http_mails(string $dir): array
{
    $files = glob($dir . '/*.eml') ?: [];
    sort($files);
    $mails = [];
    foreach ($files as $file) {
        [$headers, $text] = mail_test_parse((string) file_get_contents($file));
        $mails[] = [$headers, $text];
        unlink($file);
    }
    return $mails;
}

/** Path (with query) of the registration link in a mail text, or null. */
function http_register_link(string $text): ?string
{
    return preg_match('#http://127\.0\.0\.1:\d+(/en/register-confirm\?token=[0-9a-f]{64})#', $text, $m) === 1 ? $m[1] : null;
}

/** Submit the registration form; returns the message the page shows afterwards. */
function http_register(array &$jar, string $name, string $email): ?string
{
    $page = http_request('GET', '/en/register', [], $jar);
    $r = http_request('POST', '/en/register', ['_csrf' => http_csrf($page['body']), 'name' => $name, 'email' => $email], $jar);
    if ($r['status'] !== 303 || http_location($r) !== '/en/register') {
        return 'unexpected response ' . $r['status'];
    }
    return http_alert(http_request('GET', '/en/register', [], $jar)['body']);
}

test('HTTP: registration page', function (): void {
    $jar = [];
    $r = http_request('GET', '/en/register', [], $jar);
    same(200, $r['status'], 'status');
    ok(str_contains($r['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
    ok(in_array('no-store', $r['headers']['cache-control'] ?? [], true), 'Cache-Control: no-store');
    ok(http_csrf($r['body']) !== '', 'CSRF field');
    ok(preg_match('#<input[^>]*type="text"[^>]*name="name"[^>]*required#', $r['body']) === 1, 'name field');
    ok(preg_match('#<input[^>]*type="email"[^>]*name="email"[^>]*required#', $r['body']) === 1, 'e-mail field');
    ok(str_contains(http_request('GET', '/de/register', [], $jar)['body'], 'Vollständiger Name'), 'German page');
    $robots = http_request('GET', '/robots.txt', [], $jar)['body'];
    ok(str_contains($robots, 'Disallow: /*/register' . "\n") && str_contains($robots, 'Disallow: /*/register-confirm' . "\n"), 'robots.txt lists both registration pages');
    same(404, http_request('GET', '/en/register/confirm', [], $jar)['status'], 'no nested page');
    same(400, http_request('POST', '/en/register', ['name' => 'A B', 'email' => 'x@example.org'], $jar)['status'], 'POST without CSRF token');
    same(400, http_request('POST', '/en/register', ['_csrf' => 'wrong', 'name' => 'A B', 'email' => 'x@example.org'], $jar)['status'], 'POST with a wrong CSRF token');
});

test('HTTP: registration end to end, the mailed link read back from the log', function (): void {
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    db()->exec('DELETE FROM registration_tokens');
    $origin = 'http://127.0.0.1:' . $GLOBALS['ss_http']['port'];
    $dir = http_mail_start($origin);
    $pw = SS_HTTP_PASSWORD;
    http_person('taken@example.org', false);
    Members::create('claim.me@example.org', true, null, 'Existing Name', true);
    $off = Members::create('disabled@example.org', false, null);
    Members::setStatus($off, 'disabled');

    // One answer for every address; only the mails differ.
    $messages = [];
    $counts = [];
    foreach (['new.person@example.org', 'claim.me@example.org', 'taken@example.org', 'disabled@example.org'] as $email) {
        $jar = [];
        $messages[$email] = http_register($jar, 'Test Person', $email);
        $counts[$email] = count(http_mails($dir));
        if ($email === 'new.person@example.org') {
            // keep this one's mail: request it again below
        }
    }
    ok($messages['new.person@example.org'] !== null && str_contains((string) $messages['new.person@example.org'], 'If this address can register'), 'the neutral message');
    same(1, count(array_unique($messages)), 'identical message for an unknown, a claimable, a registered and a disabled address');
    same([1, 1, 1, 0], array_values($counts), 'mails: a link, a link, a login hint, nothing');

    // The new person registers.
    $jar = [];
    http_register($jar, 'New Person', 'new.person@example.org');
    $mails = http_mails($dir);
    same(1, count($mails), 'one mail');
    $link = http_register_link($mails[0][1] ?? '');
    ok($link !== null, 'the mail contains a link on the configured site address (' . $origin . ')');
    $token = (string) substr((string) $link, -64);
    same('new.person@example.org', $mails[0][0]['To'] ?? null, 'sent to the address');

    $jar = []; // a different browser: the link is all that is needed
    $r = http_request('GET', (string) $link, [], $jar);
    same([303, '/en/register-confirm'], [$r['status'], http_location($r)], 'the token is moved out of the URL');
    ok(in_array('no-referrer', $r['headers']['referrer-policy'] ?? [], true), 'Referrer-Policy: no-referrer');
    $page = http_request('GET', '/en/register-confirm', [], $jar);
    same(200, $page['status'], 'password page');
    ok(str_contains($page['body'], 'name="password"') && str_contains($page['body'], 'new.person@example.org'), 'password form for that address');
    ok(!str_contains($page['body'], $token), 'the token is not in the page');
    ok(str_contains($page['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
    $csrf = http_csrf($page['body']);
    same(400, http_request('POST', '/en/register-confirm', ['password' => $pw, 'password_repeat' => $pw], $jar)['status'], 'POST without CSRF token');

    $r = http_request('POST', '/en/register-confirm', ['_csrf' => $csrf, 'password' => $pw, 'password_repeat' => $pw . 'x'], $jar);
    same([303, '/en/register-confirm'], [$r['status'], http_location($r)], 'mismatch: back to the form');
    same('The two passwords do not match.', http_alert(http_request('GET', '/en/register-confirm', [], $jar)['body']), 'mismatch message');
    $page = http_request('GET', '/en/register-confirm', [], $jar);
    $r = http_request('POST', '/en/register-confirm', ['_csrf' => http_csrf($page['body']), 'password' => 'short', 'password_repeat' => 'short'], $jar);
    ok(str_contains((string) http_alert(http_request('GET', '/en/register-confirm', [], $jar)['body']), 'at least 12 characters'), 'too short message');
    same(null, Users::findByEmail('new.person@example.org'), 'nothing created by the failures');

    $page = http_request('GET', '/en/register-confirm', [], $jar);
    $r = http_request('POST', '/en/register-confirm', ['_csrf' => http_csrf($page['body']), 'password' => $pw, 'password_repeat' => $pw], $jar);
    same([303, '/en/login'], [$r['status'], http_location($r)], 'success: redirect to the login page');
    same('Your account is ready. You can sign in now.', http_alert(http_request('GET', '/en/login', [], $jar)['body']), 'success message');
    $u = Users::findByEmail('new.person@example.org');
    same(['New Person', null, false, false, 'active'], [$u['display_name'] ?? null, $u['member_id'] ?? null, $u['is_admin'] ?? null, $u['create_surveys_allowed'] ?? null, $u['status'] ?? null], 'account with the entered name, no member, no rights');
    same(null, Members::findByEmail('new.person@example.org'), 'registration creates no member');
    $fresh = [];
    same([303, '/en/'], [http_login($fresh, 'new.person@example.org')['status'], '/en/'], 'the new member can sign in');

    // The link works once, in any browser.
    $other = [];
    http_request('GET', (string) $link, [], $other);
    ok(str_contains(http_request('GET', '/en/register-confirm', [], $other)['body'], 'This link is invalid'), 'used link: invalid-link page');
    ok(!str_contains(http_request('GET', '/en/register-confirm', [], $other)['body'], 'name="password"'), 'and no password form');

    // A pending admin record is claimed with its flags.
    $jar = [];
    http_register($jar, 'Somebody Else', 'claim.me@example.org');
    $mails = http_mails($dir);
    $link = http_register_link($mails[0][1] ?? '');
    ok($link !== null, 'a link for the member without an account');
    $jar = [];
    http_request('GET', (string) $link, [], $jar);
    $page = http_request('GET', '/en/register-confirm', [], $jar);
    http_request('POST', '/en/register-confirm', ['_csrf' => http_csrf($page['body']), 'password' => $pw, 'password_repeat' => $pw], $jar);
    $c = Members::findByEmail('claim.me@example.org');
    same([true, true, 'Existing Name'], [$c['is_admin'] ?? null, $c['create_surveys_allowed'] ?? null, $c['display_name'] ?? null], 'member record untouched');
    $cu = Users::findByEmail('claim.me@example.org');
    same([$c['id'], true, true, 'Existing Name'], [$cu['member_id'] ?? null, $cu['is_admin'] ?? null, $cu['create_surveys_allowed'] ?? null, $cu['display_name'] ?? null], 'the account is that member, by address');
    $fresh = [];
    $r = http_login($fresh, 'claim.me@example.org');
    same([303, '/en/admin'], [$r['status'], http_location($r)], 'the claimed admin record leads to the dashboard');

    // Bad and unknown links.
    foreach (['0', 'zz', str_repeat('0', 64), str_repeat('A', 64)] as $bad) {
        $jar = [];
        $r = http_request('GET', '/en/register-confirm?token=' . $bad, [], $jar);
        same([303, '/en/register-confirm'], [$r['status'], http_location($r)], 'token ' . substr($bad, 0, 6) . ' is moved out of the URL as well');
        ok(str_contains(http_request('GET', '/en/register-confirm', [], $jar)['body'], 'This link is invalid'), 'invalid-link page for ' . substr($bad, 0, 6));
    }
    $jar = [];
    ok(str_contains(http_request('GET', '/en/register-confirm', [], $jar)['body'], 'This link is invalid'), 'no token at all: the same page');
    same(400, http_request('POST', '/en/register-confirm', ['password' => $pw, 'password_repeat' => $pw], $jar)['status'], 'POST without session or CSRF token');

    // Invalid form input is told, valid input is not revealing anything.
    $jar = [];
    ok(str_contains((string) http_register($jar, 'Test Person', 'not an address'), 'valid e-mail address'), 'invalid address message');
    ok(str_contains((string) http_register($jar, '', 'someone@example.org'), 'Please enter your name'), 'missing name message');
    same(0, count(http_mails($dir)), 'no mail for invalid input');
    http_mail_stop();
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    db()->exec('DELETE FROM registration_tokens');
});

test('HTTP: registration without a site address: the same message, no token, no mail', function (): void {
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    db()->exec('DELETE FROM registration_tokens');
    $dir = http_mail_start(null);
    $jar = [];
    $message = http_register($jar, 'Test Person', 'nobase@example.org');
    ok(str_contains((string) $message, 'If this address can register'), 'the neutral message is shown');
    same(0, count(http_mails($dir)), 'no mail');
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'no token');
    // The Host header of the request is not used as a stand-in.
    $page = http_request('GET', '/en/register', [], $jar);
    http_request('POST', '/en/register', ['_csrf' => http_csrf($page['body']), 'name' => 'Test Person', 'email' => 'nobase@example.org'], $jar, ['X-Forwarded-Host: evil.example', 'X-Forwarded-Proto: https']);
    same(0, count(http_mails($dir)), 'still no mail with forwarded headers');
    http_mail_stop();
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
});

/* -------------------------------------------------------- member administration */

/** A signed-in admin session; returns [jar, member id]. */
function http_admin_session(string $email): array
{
    $id = http_person($email, true);
    $jar = [];
    http_login($jar, $email);
    return [$jar, $id];
}

/** The audit rows of a member, oldest first, as [action => details] pairs. */
function http_audit(int $memberId): array
{
    $rows = array_reverse(AuditLog::recent(100, 'member', $memberId));
    return array_map(static fn (array $r): array => [$r['action'], $r['details'], $r['actor_member_id']], $rows);
}

test('HTTP: member pages need an admin; the member page keeps only a numeric id in next', function (): void {
    $jar = [];
    foreach (['/en/admin/members' => '%2Fen%2Fadmin%2Fmembers', '/en/admin/member-add' => '%2Fen%2Fadmin%2Fmember-add',
        '/de/admin/member?id=5' => '%2Fde%2Fadmin%2Fmember%3Fid%3D5'] as $path => $next) {
        $r = http_request('GET', $path, [], $jar);
        $lang = substr($path, 1, 2);
        same([302, '/' . $lang . '/login?next=' . $next], [$r['status'], http_location($r)], 'signed out: ' . $path);
    }
    $r = http_request('GET', '/en/admin/member?id=5&x=1', [], $jar);
    same([302, '/en/login?next=%2Fen%2Fadmin%2Fmember'], [$r['status'], http_location($r)], 'an extra query parameter is dropped from next');
    $r = http_request('GET', '/en/admin/members?q=secret', [], $jar);
    same([302, '/en/login?next=%2Fen%2Fadmin%2Fmembers'], [$r['status'], http_location($r)], 'no query is kept for the list');
    $r = http_request('GET', '/en/admin/member?id=abc', [], $jar);
    same([302, '/en/login?next=%2Fen%2Fadmin%2Fmember'], [$r['status'], http_location($r)], 'a non-numeric id is dropped from next');

    http_person('ma-plain@example.org', false);
    $member = [];
    http_login($member, 'ma-plain@example.org');
    foreach (['/en/admin/members', '/en/admin/member-add', '/en/admin/member?id=1'] as $path) {
        same(403, http_request('GET', $path, [], $member)['status'], 'member without the admin flag: ' . $path);
    }
    $page = http_request('GET', '/en/', [], $member);
    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => http_csrf($page['body']), 'email' => 'sneak@example.org'], $member);
    same(403, $r['status'], 'POST by a non-admin is forbidden');
    same(null, Members::findByEmail('sneak@example.org'), 'and creates nothing');

    // after signing in the admin lands on the member page with the id
    [, $adminId] = http_admin_session('ma-next-admin@example.org');
    $fresh = [];
    $r = http_login($fresh, 'ma-next-admin@example.org', SS_HTTP_PASSWORD, ['next' => '/en/admin/member?id=' . $adminId]);
    same([303, '/en/admin/member?id=' . $adminId], [$r['status'], http_location($r)], 'next with a numeric id is honoured');
    $fresh = [];
    $r = http_login($fresh, 'ma-next-admin@example.org', SS_HTTP_PASSWORD, ['next' => '/en/admin/member?id=1&x=2']);
    same([303, '/en/admin'], [$r['status'], http_location($r)], 'next with more than the id falls back to the dashboard');
    $r = http_request('GET', '/en/admin', [], $fresh);
    ok(str_contains($r['body'], 'href="/en/admin/members"'), 'the dashboard links to the member list');
});

test('HTTP: member list: search, paging, state, pending admins', function (): void {
    [$jar, $adminId] = http_admin_session('ml-admin@example.org');
    for ($i = 1; $i <= 55; $i++) {
        Members::create(sprintf('httppg%02d@example.org', $i), false, $adminId, null);
    }
    Members::create('httppending@example.org', true, $adminId, 'Pending Paula');
    $off = Members::create('httpoff@example.org', false, $adminId, 'Disabled Dora');
    Members::setStatus($off, 'disabled');

    $page = http_request('GET', '/en/admin/members?q=httppg', [], $jar);
    same(200, $page['status'], 'list page');
    same(50, substr_count($page['body'], '/en/admin/member?id='), '50 rows on the first page');
    ok(str_contains($page['body'], '55 member(s), page 1 of 2'), 'count and page shown');
    $main = (string) substr($page['body'], (int) strpos($page['body'], '<main'));
    ok(!str_contains($main, 'href="/en/admin"'), 'no extra link back to the dashboard in the page content (the sidebar has it)');
    ok(str_contains($page['body'], 'href="/en/admin/members?q=httppg&amp;page=2"'), 'next page link keeps the search');
    ok(!str_contains($page['body'], 'page=0') && !str_contains($page['body'], '>Previous<'), 'no previous link on page 1');
    ok(str_contains($page['body'], 'httppg01@example.org') && !str_contains($page['body'], 'httppg51@example.org'), 'page 1 content');
    $second = http_request('GET', '/en/admin/members?q=httppg&page=2', [], $jar)['body'];
    same(5, substr_count($second, '/en/admin/member?id='), '5 rows on the second page');
    ok(str_contains($second, 'httppg51@example.org') && str_contains($second, '>Previous<') && !str_contains($second, '>Next<'), 'page 2 content and links');
    ok(str_contains(http_request('GET', '/en/admin/members?q=httppg&page=99', [], $jar)['body'], 'page 2 of 2'), 'a page beyond the end shows the last page');
    ok(str_contains(http_request('GET', '/en/admin/members?q=httppg&page=-3', [], $jar)['body'], 'page 1 of 2'), 'a negative page shows the first page');
    ok(str_contains(http_request('GET', '/en/admin/members?q=httppg&page=abc', [], $jar)['body'], 'page 1 of 2'), 'a non-numeric page shows the first page');
    same(200, http_request('GET', '/en/admin/members?q[]=x&page[]=1', [], $jar)['status'], 'array parameters are ignored');

    $found = http_request('GET', '/en/admin/members?q=' . rawurlencode('pending paula'), [], $jar)['body'];
    ok(str_contains($found, 'httppending@example.org') && !str_contains($found, 'httppg01'), 'search by name, ignoring case');
    ok(str_contains($found, 'class="table-warning"') && str_contains($found, 'Admin, no account yet'), 'a pending admin is highlighted');
    ok(str_contains($found, 'not registered'), 'state: not registered');
    $dis = http_request('GET', '/en/admin/members?q=httpoff', [], $jar)['body'];
    ok(str_contains($dis, 'disabled') && !str_contains($dis, 'table-warning'), 'state: disabled, not highlighted');
    $reg = http_request('GET', '/en/admin/members?q=ml-admin', [], $jar)['body'];
    ok(str_contains($reg, 'registered') && !str_contains($reg, 'table-warning'), 'state: registered (an admin with an account is not "pending")');
    ok(str_contains(http_request('GET', '/en/admin/members?q=nobody-matches-this', [], $jar)['body'], 'No members found.'), 'empty result');
    $xss = http_request('GET', '/en/admin/members?q=' . rawurlencode('"><script>alert(1)</script>'), [], $jar)['body'];
    ok(!str_contains($xss, '<script>alert(1)</script>') && str_contains($xss, '&lt;script&gt;'), 'the search text is escaped');
    $de = http_request('GET', '/de/admin/members', [], $jar)['body'];
    ok(str_contains($de, 'Mitglieder') && str_contains($de, 'href="/de/admin/member-add"'), 'German page');
    ok(str_contains($page['body'], '<meta name="robots" content="noindex, nofollow">'), 'noindex');
});

test('HTTP: add a member', function (): void {
    [$jar, $adminId] = http_admin_session('ma-admin@example.org');
    $form = http_request('GET', '/en/admin/member-add', [], $jar);
    same(200, $form['status'], 'form');
    $csrf = http_csrf($form['body']);

    $r = http_request('POST', '/en/admin/member-add', ['email' => 'nocsrf@example.org'], $jar);
    same(400, $r['status'], 'without a CSRF token: 400');
    same(null, Members::findByEmail('nocsrf@example.org'), 'nothing created');

    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'jürgen@example.org', 'name' => 'Typed Name', 'is_admin' => '1'], $jar);
    same([303, '/en/admin/member-add'], [$r['status'], http_location($r)], 'invalid address: PRG');
    $again = http_request('GET', '/en/admin/member-add', [], $jar);
    ok(str_contains((string) http_alert($again['body']), 'valid e-mail address'), 'error shown');
    ok(str_contains($again['body'], 'value="Typed Name"') && str_contains($again['body'], 'name="is_admin" value="1" checked'), 'what was typed is kept');

    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'ma-admin@example.org', 'name' => 'Dup'], $jar);
    same('/en/admin/member-add', http_location($r), 'existing address: PRG');
    ok(str_contains((string) http_alert(http_request('GET', '/en/admin/member-add', [], $jar)['body']), 'already exists'), 'duplicate rejected');
    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'MA-ADMIN@Example.ORG', 'name' => 'Dup'], $jar);
    ok(str_contains((string) http_alert(http_request('GET', '/en/admin/member-add', [], $jar)['body']), 'already exists'), 'duplicate rejected after normalising');
    http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'badname@example.org', 'name' => str_repeat('x', 300)], $jar);
    ok(str_contains((string) http_alert(http_request('GET', '/en/admin/member-add', [], $jar)['body']), 'name is too long'), 'invalid name rejected');
    same(null, Members::findByEmail('badname@example.org'), 'nothing created for an invalid name');

    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => '  MA-New@Example.org ', 'name' => '  Nia   Newperson ',
        'is_admin' => '1', 'create_surveys_allowed' => '1'], $jar);
    $m = Members::findByEmail('ma-new@example.org');
    ok($m !== null, 'member created, address normalised');
    same([303, '/en/admin/member?id=' . $m['id']], [$r['status'], http_location($r)], 'redirects to the member page');
    same(['Nia Newperson', true, true, 'active', $adminId, false], [$m['display_name'], $m['is_admin'], $m['create_surveys_allowed'], $m['status'], $m['created_by'], Members::findById($m['id'])['has_account'] ?? null], 'name, flags, creator, no account');
    ok(str_contains((string) http_alert(http_request('GET', '/en/admin/member?id=' . $m['id'], [], $jar)['body']), 'has been added'), 'success shown on the member page');
    same([['member_created', ['is_admin' => true, 'create_surveys_allowed' => true], $adminId]], http_audit($m['id']), 'audit: created, by the acting admin, flags only');

    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'plain.added@example.org'], $jar);
    $p = Members::findByEmail('plain.added@example.org');
    same([null, false, false], [$p['display_name'], $p['is_admin'], $p['create_surveys_allowed']], 'no name and no flags when none are given');
    same([['member_created', ['is_admin' => false, 'create_surveys_allowed' => false], $adminId]], http_audit($p['id']), 'audit for the plain member');

});

test('HTTP: add a member with profile fields; the title is a list on both pages', function (): void {
    [$jar, $adminId] = http_admin_session('mp-admin@example.org');
    $form = http_request('GET', '/en/admin/member-add', [], $jar);
    $html = $form['body'];
    $csrf = http_csrf($html);
    foreach (['affiliation', 'department', 'title', 'occupation', 'city', 'country', 'orcid'] as $field) {
        ok(str_contains($html, 'name="profile_' . $field . '"'), 'the add page has ' . $field);
    }
    ok(!str_contains($html, 'profile_notes'), 'but not the notes');
    ok(str_contains($html, '<select class="form-select" id="profile-title" name="profile_title">'), 'title is a select');
    foreach (['Prof. Dr. med.', 'PD Dr.', 'Dr. med.'] as $title) {
        ok(str_contains($html, '<option value="' . $title . '">' . $title . '</option>'), 'option: ' . $title);
    }
    ok(str_contains($html, '<option value="" selected>'), 'nothing chosen by default');
    ok(str_contains(http_request('GET', '/de/admin/member-add', [], $jar)['body'], '<option value="PD Dr.">PD Dr.</option>'), 'the titles are the same in German');

    // all fields
    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'mp-full@example.org', 'name' => 'Fiona Full',
        'profile_affiliation' => ' Uni  Köln ', 'profile_department' => 'IDIM', 'profile_title' => 'PD Dr.', 'profile_occupation' => 'Researcher',
        'profile_city' => 'Köln', 'profile_country' => 'Germany', 'profile_orcid' => '0000-0002-1825-0097', 'profile_notes' => 'must be ignored here'], $jar);
    $m = Members::findByEmail('mp-full@example.org');
    same([303, '/en/admin/member?id=' . $m['id']], [$r['status'], http_location($r)], 'created, redirected to the member page');
    $p = MemberProfiles::find($m['id']);
    same(['Uni Köln', 'IDIM', 'PD Dr.', 'Researcher', 'Köln', 'Germany', '0000-0002-1825-0097', null],
        [$p['affiliation'], $p['department'], $p['title'], $p['occupation'], $p['city'], $p['country'], $p['orcid'], $p['notes']], 'profile stored and cleaned; notes not taken from the add form');
    $log = http_audit($m['id']);
    same(['member_created', ['is_admin' => false, 'create_surveys_allowed' => false], $adminId], $log[0], 'audit: created');
    same(['profile_changed', ['fields' => ['affiliation', 'department', 'title', 'occupation', 'city', 'country', 'orcid']], $adminId], $log[1], 'audit: profile fields by name only');
    $edit = http_request('GET', '/en/admin/member?id=' . $m['id'], [], $jar)['body'];
    ok(str_contains($edit, '<option value="PD Dr." selected>PD Dr.</option>'), 'the edit page preselects the stored title');
    ok(str_contains($edit, 'name="profile_notes"'), 'the edit page still has the notes');

    // none of them: no profile row, no profile audit entry
    http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'mp-none@example.org', 'profile_title' => '', 'profile_city' => '  '], $jar);
    $none = Members::findByEmail('mp-none@example.org');
    same(null, MemberProfiles::find($none['id']), 'no profile row when nothing was filled in');
    same(1, count(http_audit($none['id'])), 'only the creation is logged');

    // refused: a title outside the list, a too long field; nothing is created, what was typed comes back
    foreach (['mp-badtitle@example.org' => ['profile_title' => 'Dr'], 'mp-long@example.org' => ['profile_country' => str_repeat('x', 256)]] as $email => $extra) {
        $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => $email, 'profile_city' => 'Bonn'] + $extra, $jar);
        same([303, '/en/admin/member-add'], [$r['status'], http_location($r)], 'refused with PRG: ' . $email);
        same(null, Members::findByEmail($email), 'nothing created');
        $again = http_request('GET', '/en/admin/member-add', [], $jar)['body'];
        ok(str_contains((string) http_alert($again), 'profile field'), 'error shown');
        ok(str_contains($again, 'name="profile_city" value="Bonn"'), 'the typed city is kept');
    }
    same(400, http_request('POST', '/en/admin/member-add', ['email' => 'mp-nocsrf@example.org', 'profile_title' => 'PD Dr.'], $jar)['status'], 'CSRF is still required');

    // a duplicate address creates no profile for anybody
    $before = (int) db()->query('SELECT COUNT(*) FROM member_profiles')->fetchColumn();
    http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'mp-full@example.org', 'profile_city' => 'Elsewhere'], $jar);
    same($before, (int) db()->query('SELECT COUNT(*) FROM member_profiles')->fetchColumn(), 'a duplicate address stores no profile');
    same('Köln', MemberProfiles::find($m['id'])['city'], 'and does not touch the existing one');

    // edit page: a title is chosen from the list; one from before the list is shown, kept if unchanged, never dropped silently
    $path = '/en/admin/member?id=' . $m['id'];
    $save = fn (string $title, array &$jar) => http_request('POST', $path, ['_csrf' => http_csrf(http_request('GET', $path, [], $jar)['body']), 'action' => 'save',
        'status' => 'active', 'profile_title' => $title, 'profile_city' => 'Köln'], $jar);
    $save('Prof. Dr. med.', $jar);
    same('Prof. Dr. med.', MemberProfiles::find($m['id'])['title'], 'changed in the list');
    $save('Professor', $jar);
    same('Prof. Dr. med.', MemberProfiles::find($m['id'])['title'], 'a value outside the list is refused');
    ok(str_contains((string) http_alert(http_request('GET', $path, [], $jar)['body']), 'profile field'), 'with a message');
    $save('', $jar);
    same(null, MemberProfiles::find($m['id'])['title'], 'cleared');

    db()->exec('ALTER TABLE member_profiles DROP CONSTRAINT chk_member_profiles_title');
    try {
        db()->prepare('UPDATE member_profiles SET title = ? WHERE member_id = ?')->execute(['Dr', $m['id']]);
        $page = http_request('GET', $path, [], $jar)['body'];
        ok(str_contains($page, '<option value="Dr" selected>Dr (not in the list)</option>'), 'an old title is shown, selected, and marked');
        $r = $save('Dr', $jar);
        same(303, $r['status'], 'saving the page unchanged works');
        same('Dr', MemberProfiles::find($m['id'])['title'], 'the old title is kept, not dropped');
        $save('Dr. med.', $jar);
        same('Dr. med.', MemberProfiles::find($m['id'])['title'], 'it can be replaced by a title from the list');
    } finally {
        db()->exec("ALTER TABLE member_profiles ADD CONSTRAINT chk_member_profiles_title CHECK (title IS NULL OR title COLLATE utf8mb4_bin IN ('', 'Prof. Dr. med.', 'PD Dr.', 'Dr. med.'))");
    }
});
test('HTTP: edit a member; the audit log gets one entry per real change', function (): void {
    [$jar, $adminId] = http_admin_session('me-admin@example.org');
    $id = Members::create('me-target@example.org', false, $adminId, 'Old Name');
    $path = '/en/admin/member?id=' . $id;
    $page = http_request('GET', $path, [], $jar);
    same(200, $page['status'], 'member page');
    ok(str_contains($page['body'], 'me-target@example.org') && str_contains($page['body'], 'value="Old Name"'), 'shows the member');
    ok(str_contains($page['body'], 'Visible to administrators only.'), 'notes are marked as admin-only');
    $csrf = http_csrf($page['body']);
    $base = ['_csrf' => $csrf, 'action' => 'save', 'name' => 'Old Name', 'status' => 'active'];

    $r = http_request('POST', $path, $base, $jar);
    same([303, $path], [$r['status'], http_location($r)], 'save without changes: PRG');
    same('Nothing was changed.', http_alert(http_request('GET', $path, [], $jar)['body']), 'reported as unchanged');
    same([], http_audit($id), 'no audit entry for no change');

    $r = http_request('POST', $path, array_replace($base, ['name' => 'New  Name', 'is_admin' => '1', 'create_surveys_allowed' => '1',
        'profile_affiliation' => 'Uni Köln', 'profile_city' => 'Köln', 'profile_orcid' => 'free text', 'profile_notes' => "SECRET NOTE\nsecond line"]), $jar);
    same([303, $path], [$r['status'], http_location($r)], 'save: PRG');
    $after = http_request('GET', $path, [], $jar);
    same('The changes have been saved.', http_alert($after['body']), 'saved');
    $m = Members::findById($id);
    same(['New Name', true, true, 'active'], [$m['display_name'], $m['is_admin'], $m['create_surveys_allowed'], $m['status']], 'member updated');
    $p = MemberProfiles::find($id);
    same(['Uni Köln', 'Köln', 'free text', "SECRET NOTE\nsecond line"], [$p['affiliation'], $p['city'], $p['orcid'], $p['notes']], 'profile saved as typed');
    ok(str_contains($after['body'], 'value="Uni Köln"') && str_contains($after['body'], "SECRET NOTE\nsecond line"), 'and shown again');
    same([
        ['admin_flag_changed', ['to' => true], $adminId],
        ['create_surveys_allowed_changed', ['to' => true], $adminId],
        ['display_name_changed', null, $adminId],
        ['profile_changed', ['fields' => ['affiliation', 'city', 'orcid', 'notes']], $adminId],
    ], http_audit($id), 'audit: flags and the names of the changed profile fields');
    $dump = (string) json_encode(db()->query('SELECT * FROM audit_log')->fetchAll(), JSON_UNESCAPED_UNICODE);
    foreach (['SECRET NOTE', 'Uni Köln', 'free text', 'me-target', 'New Name', '@'] as $needle) {
        ok(!str_contains($dump, $needle), 'audit log does not contain "' . $needle . '"');
    }

    // only the changed field is recorded
    http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'New Name', 'status' => 'disabled', 'is_admin' => '1', 'create_surveys_allowed' => '1',
        'profile_affiliation' => 'Uni Köln', 'profile_city' => 'Bonn', 'profile_orcid' => 'free text', 'profile_notes' => "SECRET NOTE\nsecond line"], $jar);
    $log = http_audit($id);
    same(6, count($log), 'two more entries');
    same(['member_status_changed', ['to' => 'disabled'], $adminId], $log[4], 'status change');
    same(['profile_changed', ['fields' => ['city']], $adminId], $log[5], 'only the one changed profile field');
    http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'New Name', 'status' => 'active', 'create_surveys_allowed' => '1',
        'profile_affiliation' => 'Uni Köln', 'profile_city' => 'Bonn', 'profile_orcid' => 'free text', 'profile_notes' => "SECRET NOTE\nsecond line"], $jar);
    $log = http_audit($id);
    same(['admin_flag_changed', ['to' => false], $adminId], $log[6], 'admin rights removed (the member has no account, so this is allowed)');
    same(['member_status_changed', ['to' => 'active'], $adminId], $log[7], 're-enabled');
    same(8, count($log), 'nothing else');
    http_request('GET', $path, [], $jar); // shows and clears the "saved" notice

    // invalid input: nothing is saved, what was typed is kept
    $r = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'Changed Name', 'status' => 'active', 'is_admin' => '1',
        'profile_country' => str_repeat('x', 256), 'profile_notes' => 'kept text'], $jar);
    same([303, $path], [$r['status'], http_location($r)], 'invalid profile: PRG');
    $err = http_request('GET', $path, [], $jar);
    ok(str_contains((string) http_alert($err['body']), 'Nothing was saved.'), 'error shown');
    ok(str_contains($err['body'], 'value="Changed Name"') && str_contains($err['body'], 'kept text'), 'typed values kept');
    same('New Name', Members::findById($id)['display_name'], 'the name was not saved');
    same(false, Members::findById($id)['is_admin'], 'the flag was not saved');
    same(8, count(http_audit($id)), 'no audit entry');
    $r = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'x', 'status' => 'banned'], $jar);
    ok(str_contains((string) http_alert(http_request('GET', $path, [], $jar)['body']), 'Unknown status'), 'unknown status rejected');
    same('active', Members::findById($id)['status'], 'status unchanged');
    $r = http_request('POST', $path, ['action' => 'save', 'name' => 'no token'], $jar);
    same(400, $r['status'], 'POST without CSRF token: 400');

    // unknown ids
    foreach (['id=999999', 'id=abc', 'id=0', 'id=-1', 'id=', '', 'id=1.5', 'id[]=1'] as $query) {
        same(404, http_request('GET', '/en/admin/member' . ($query === '' ? '' : '?' . $query), [], $jar)['status'], '404 for ?' . $query);
    }
    same(404, http_request('GET', '/en/admin/member-delete?id=999999', [], $jar)['status'], 'delete page for an unknown member: 404');
    same(404, http_request('POST', '/en/admin/member-delete?id=999999', ['_csrf' => $csrf], $jar)['status'], 'POST for an unknown member: 404');
    same(404, http_request('GET', '/en/admin/member-delete', [], $jar)['status'], 'delete page without an id: 404');
});

test('HTTP: the last active admin cannot lose admin rights or be disabled; a clear message, nothing saved', function (): void {
    [$jar, $soleId] = http_admin_session('last-admin@example.org');
    // make this admin the only active admin with an account (the others are restored afterwards)
    $others = db()->query("SELECT m.id FROM members m
        WHERE m.is_admin = 1 AND m.status = 'active' AND m.id <> " . $soleId)->fetchAll(PDO::FETCH_COLUMN);
    db()->exec("UPDATE members SET status = 'disabled' WHERE is_admin = 1 AND id <> " . $soleId);
    try {
        same(1, Members::countActiveAdminsWithAccount(), 'precondition: one active admin with an account');
        $path = '/en/admin/member?id=' . $soleId;
        $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
        $stay = ['_csrf' => $csrf, 'action' => 'save', 'status' => 'active', 'create_surveys_allowed' => '1', 'profile_city' => 'Never saved'];

        $r = http_request('POST', $path, $stay + ['name' => 'Renamed Admin'], $jar); // admin flag missing = removed
        same([303, $path], [$r['status'], http_location($r)], 'removing admin rights: PRG, not an error page');
        $page = http_request('GET', $path, [], $jar);
        same(200, $page['status'], 'the member page shows normally');
        same("You can't remove admin rights from the only active administrator with an account. Nothing was saved.", http_alert($page['body']), 'clear message');
        ok(str_contains($page['body'], 'value="Renamed Admin"'), 'what was typed is kept');
        $m = Members::findById($soleId);
        same([true, null, true], [$m['is_admin'], $m['display_name'], $m['create_surveys_allowed'] === false], 'nothing saved: still admin, name and flag unchanged');
        same(null, MemberProfiles::find($soleId), 'no profile row saved');
        same([], http_audit($soleId), 'no audit entry');

        $r = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => '', 'status' => 'disabled', 'is_admin' => '1'], $jar);
        same([303, $path], [$r['status'], http_location($r)], 'disabling: PRG');
        same("You can't disable the only active administrator with an account. Nothing was saved.", http_alert(http_request('GET', $path, [], $jar)['body']), 'clear message for disabling');
        same('active', Members::findById($soleId)['status'], 'still active');
        $both = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'Both', 'status' => 'disabled'], $jar);
        same(303, $both['status'], 'both at once: PRG');
        $m = Members::findById($soleId);
        same([true, 'active', null], [$m['is_admin'], $m['status'], $m['display_name']], 'both at once: nothing saved');
        same([], http_audit($soleId), 'and no audit entry');
    } finally {
        foreach ($others as $other) {
            db()->exec("UPDATE members SET status = 'active' WHERE id = " . (int) $other);
        }
    }
    // with a second admin the same change is allowed
    $second = http_person('last-admin-2@example.org', true);
    $path = '/en/admin/member?id=' . $soleId;
    $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => '', 'status' => 'active'], $jar);
    same(false, Members::findById($soleId)['is_admin'], 'allowed while another active admin exists');
    same([['admin_flag_changed', ['to' => false], $soleId]], http_audit($soleId), 'audited');
    same([303, '/en/'], [$r['status'], http_location($r)], 'own admin rights removed: to the front page, not a 403');
    $home = http_request('GET', '/en/', [], $jar);
    ok(str_contains($home['body'], 'You no longer have access to the administration.'), 'with a notice');
});

test('HTTP: delete only members who never registered, with a confirmation step', function (): void {
    [$jar, $adminId] = http_admin_session('md-admin@example.org');
    $free = Members::create('md-free@example.org', false, $adminId, 'Free Person');
    MemberProfiles::upsert($free, ['city' => 'Köln']);
    $freePath = '/en/admin/member?id=' . $free;
    $deletePath = '/en/admin/member-delete?id=' . $free;
    $page = http_request('GET', $freePath, [], $jar);
    ok(str_contains($page['body'], 'href="' . $deletePath . '"'), 'an unclaimed member has a delete link');
    ok(!str_contains($page['body'], 'value="delete"'), 'the member page itself has no delete form');

    // GET only asks; it deletes nothing
    $confirm = http_request('GET', $deletePath, [], $jar);
    same(200, $confirm['status'], 'GET shows the confirmation');
    ok(str_contains($confirm['body'], 'md-free@example.org') && str_contains($confirm['body'], 'for good?'), 'names the member and asks');
    ok(str_contains($confirm['body'], 'method="post"') && str_contains($confirm['body'], 'Cancel'), 'a POST form and a cancel link');
    $main = (string) substr($confirm['body'], (int) strpos($confirm['body'], '<main'), (int) strpos($confirm['body'], '</main>') - (int) strpos($confirm['body'], '<main'));
    ok($main !== '' && !str_contains($main, '<script') && !str_contains($main, 'onsubmit') && !str_contains($main, 'onclick'), 'no JavaScript in the page content (no confirm() call)');
    ok(Members::findById($free) !== null, 'GET deleted nothing');
    same([], http_audit($free), 'and wrote no audit entry');
    $csrf = http_csrf($confirm['body']);

    $r = http_request('POST', $deletePath, [], $jar);
    same(400, $r['status'], 'POST without CSRF token: 400');
    ok(Members::findById($free) !== null, 'still there');
    $r = http_request('POST', $deletePath, ['_csrf' => $csrf], $jar);
    same([303, '/en/admin/members'], [$r['status'], http_location($r)], 'delete: PRG to the list');
    same(null, Members::findById($free), 'deleted');
    same(null, MemberProfiles::find($free), 'with its profile');
    same('The member has been deleted.', http_alert(http_request('GET', '/en/admin/members', [], $jar)['body']), 'confirmation');
    same([['member_deleted', null, $adminId]], http_audit($free), 'audit: deleted, no content, target id kept');
    same(404, http_request('GET', $freePath, [], $jar)['status'], 'the member page is gone');
    same(404, http_request('GET', $deletePath, [], $jar)['status'], 'and so is the confirmation');

    // a member who registered: no link, and the confirmation page and POST refuse
    $claimed = http_person('md-claimed@example.org', false);
    $claimedPath = '/en/admin/member?id=' . $claimed;
    $claimedDelete = '/en/admin/member-delete?id=' . $claimed;
    $page = http_request('GET', $claimedPath, [], $jar);
    ok(!str_contains($page['body'], 'member-delete') && !str_contains($page['body'], 'Delete member'), 'a registered member has no delete link');
    $r = http_request('GET', $claimedDelete, [], $jar);
    same([302, $claimedPath], [$r['status'], http_location($r)], 'GET of the confirmation for a registered member goes back to the member');
    ok(str_contains((string) http_alert(http_request('GET', $claimedPath, [], $jar)['body']), 'cannot be deleted'), 'with a message');
    $r = http_request('POST', $claimedDelete, ['_csrf' => $csrf], $jar);
    same([303, $claimedPath], [$r['status'], http_location($r)], 'a forged POST: PRG, not an error page');
    ok(str_contains((string) http_alert(http_request('GET', $claimedPath, [], $jar)['body']), 'cannot be deleted'), 'refused with a message');
    ok(Members::findById($claimed) !== null && Users::findByEmail('md-claimed@example.org') !== null, 'member and account untouched');
    same([], http_audit($claimed), 'no audit entry for the refusals');

    // registered between the confirmation page and the POST: the POST checks again
    $late = Members::create('md-late@example.org', false, $adminId);
    $lateDelete = '/en/admin/member-delete?id=' . $late;
    $token = http_csrf(http_request('GET', $lateDelete, [], $jar)['body']);
    test_account_for($late, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $r = http_request('POST', $lateDelete, ['_csrf' => $token], $jar);
    same(303, $r['status'], 'registered meanwhile: refused');
    ok(Members::findById($late) !== null, 'the member is still there');
    same([], http_audit($late), 'no audit entry');

    // not an admin / signed out
    $plain = [];
    http_person('md-plain@example.org', false);
    http_login($plain, 'md-plain@example.org');
    $other = Members::create('md-other@example.org', false, $adminId);
    same(403, http_request('GET', '/en/admin/member-delete?id=' . $other, [], $plain)['status'], 'non-admin GET: 403');
    same(403, http_request('POST', '/en/admin/member-delete?id=' . $other, ['_csrf' => $csrf], $plain)['status'], 'non-admin POST: 403');
    ok(Members::findById($other) !== null, 'nothing deleted');
    $out = [];
    $r = http_request('GET', '/en/admin/member-delete?id=' . $other, [], $out);
    same([302, '/en/login?next=%2Fen%2Fadmin%2Fmember-delete%3Fid%3D' . $other], [$r['status'], http_location($r)], 'signed out: login, keeping the numeric id');
});

test('HTTP: a failing audit write does not stop the action', function (): void {
    [$jar, $adminId] = http_admin_session('mf-admin@example.org');
    $id = Members::create('mf-target@example.org', false, $adminId, 'Audit Fail');
    $path = '/en/admin/member?id=' . $id;
    $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
    db()->exec('RENAME TABLE audit_log TO audit_log_hidden');
    try {
        $r = http_request('POST', $path, ['_csrf' => $csrf, 'action' => 'save', 'name' => 'Audit Fail', 'status' => 'disabled', 'is_admin' => '1',
            'create_surveys_allowed' => '1', 'profile_city' => 'Köln'], $jar);
        same([303, $path], [$r['status'], http_location($r)], 'save still ends in the normal redirect');
        $m = Members::findById($id);
        same(['disabled', true, true], [$m['status'], $m['is_admin'], $m['create_surveys_allowed']], 'the changes were committed');
        same('Köln', MemberProfiles::find($id)['city'], 'also the profile');
        $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'mf-added@example.org'], $jar);
        ok(Members::findByEmail('mf-added@example.org') !== null && $r['status'] === 303, 'adding a member works as well');
    } finally {
        db()->exec('RENAME TABLE audit_log_hidden TO audit_log');
    }
    same(200, http_request('GET', $path, [], $jar)['status'], 'the member page still works');
});

test('HTTP: admin edits the front page, imprint and privacy per language', function (): void {
    [$jar] = http_admin_session('content-admin@example.org');
    $saved = db()->query("SELECT page_key, locale, title, body, meta_description, source, updated_at FROM page_translations")->fetchAll();
    try {
        $editor = http_request('GET', '/en/admin/pages?page=front&locale=en', [], $jar);
        same(200, $editor['status'], 'content page');
        foreach (['Front page', 'Imprint', 'Privacy'] as $tab) {
            ok(str_contains($editor['body'], '>' . $tab . '</a>'), 'tab ' . $tab);
        }
        $csrf = http_csrf($editor['body']);
        $r = http_request('POST', '/en/admin/pages?page=front&locale=en', ['_csrf' => $csrf, 'title' => 'Admin Headline',
            'body' => "Admin intro text.\n\n## Below\nMore <b>text</b>.", 'meta_description' => 'Admin meta'], $jar);
        same([303, '/en/admin/pages?page=front&locale=en'], [$r['status'], http_location($r)], 'save: PRG');
        same('The page has been saved.', http_alert(http_request('GET', '/en/admin/pages?page=front&locale=en', [], $jar)['body']), 'saved message');
        $home = http_request('GET', '/en/', [], $jar)['body'];
        ok(str_contains($home, 'Admin Headline') && str_contains($home, 'Admin intro text.'), 'front page shows the new headline and intro');
        ok(str_contains($home, '&lt;b&gt;text&lt;/b&gt;') && !str_contains($home, '<b>text</b>'), 'HTML in the text is escaped');
        same('admin', Pages::find('front', 'en')['source'] ?? null, 'stored as an admin edit (a newer seed never overwrites it)');

        $csrf = http_csrf(http_request('GET', '/en/admin/pages?page=imprint&locale=de', [], $jar)['body']);
        http_request('POST', '/en/admin/pages?page=imprint&locale=de', ['_csrf' => $csrf, 'title' => 'Impressum Admin', 'body' => 'Verantwortlich: Admin', 'meta_description' => ''], $jar);
        ok(str_contains(http_request('GET', '/de/imprint', [], $jar)['body'], 'Verantwortlich: Admin'), 'German imprint changed');
        same(null, Pages::find('imprint', 'en') === null ? null : (Pages::find('imprint', 'en')['body'] === 'Verantwortlich: Admin' ? 'changed' : null), 'the English imprint is not touched');

        $csrf = http_csrf(http_request('GET', '/en/admin/pages?page=privacy&locale=en', [], $jar)['body']);
        $r = http_request('POST', '/en/admin/pages?page=privacy&locale=en', ['_csrf' => $csrf, 'title' => str_repeat('x', 201), 'body' => 'b', 'meta_description' => ''], $jar);
        same(303, $r['status'], 'too long: PRG');
        $page = http_request('GET', '/en/admin/pages?page=privacy&locale=en', [], $jar)['body'];
        ok(str_contains((string) http_alert($page), 'too long'), 'too long: message');
        ok(Pages::find('privacy', 'en') === null || Pages::find('privacy', 'en')['body'] !== 'b', 'too long: nothing saved');

        same(200, http_request('GET', '/en/admin/pages?page=nope&locale=xx', [], $jar)['status'], 'unknown page or language: falls back to the front page');
        $csrfPost = http_request('POST', '/en/admin/pages?page=front&locale=en', ['title' => 'x', 'body' => 'y'], $jar);
        same(400, $csrfPost['status'], 'POST without CSRF token');
    } finally {
        db()->exec('DELETE FROM page_translations');
        $insert = db()->prepare('INSERT INTO page_translations (page_key, locale, title, body, meta_description, source, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($saved as $row) {
            $insert->execute([$row['page_key'], $row['locale'], $row['title'], $row['body'], $row['meta_description'], $row['source'], $row['updated_at']]);
        }
    }
    http_person('content-member@example.org', false);
    $member = [];
    http_login($member, 'content-member@example.org');
    same(403, http_request('GET', '/en/admin/pages', [], $member)['status'], 'members without the admin flag: 403');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: the public surveys page can be switched off and is then not linked anywhere', function (): void {
    [$jar] = http_admin_session('surveys-admin@example.org');
    $prefs = static function (array &$jar, bool $on): void {
        $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
        $form = ['_csrf' => http_csrf($page), 'action' => 'save', 'site_name' => site_name(), 'mail_from' => ''];
        if ($on) {
            $form['show_survey_list'] = '1';
        }
        same(303, http_request('POST', '/en/admin/settings', $form, $jar)['status'], 'preferences saved (' . ($on ? 'on' : 'off') . ')');
    };
    try {
        $prefs($jar, false);
        $visitor = [];
        same(404, http_request('GET', '/en/surveys', [], $visitor)['status'], 'off: the surveys page does not exist');
        same(404, http_request('GET', '/de/surveys', [], $visitor)['status'], 'off: also in German');
        $home = http_request('GET', '/en/', [], $visitor)['body'];
        ok(!str_contains($home, 'href="/en/surveys"'), 'off: no link on the front page or in the header');
        ok(!str_contains(http_request('GET', '/sitemap.xml', [], $visitor)['body'], '/surveys<'), 'off: not in the sitemap');
        ok(!str_contains(http_request('GET', '/en/admin/settings', [], $jar)['body'], 'name="show_survey_list" value="1" checked'), 'off: the switch shows off');

        $prefs($jar, true);
        same(200, http_request('GET', '/en/surveys', [], $visitor)['status'], 'on again: the page exists');
        ok(str_contains(http_request('GET', '/en/', [], $visitor)['body'], 'href="/en/surveys"'), 'on again: linked');
        ok(str_contains(http_request('GET', '/sitemap.xml', [], $visitor)['body'], '/en/surveys<'), 'on again: in the sitemap');
    } finally {
        Settings::delete('show_survey_list');
    }
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: logo upload (PNG, JPEG, WebP only), shown in the header, served by /site-logo, removable', function (): void {
    [$jar] = http_admin_session('logo-admin@example.org');
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    $form = static function (array &$jar, array $extra = []): array {
        $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
        return ['_csrf' => http_csrf($page), 'action' => 'save', 'site_name' => site_name(), 'mail_from' => '', 'show_survey_list' => '1'] + $extra;
    };
    try {
        $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
        ok(str_contains($page, 'enctype="multipart/form-data"'), 'the preferences form can upload a file');
        ok(str_contains(http_request('GET', '/en/', [], $jar)['body'], 'src="/assets/img/logo.svg"'), 'default logo first');

        $r = http_request('POST', '/en/admin/settings', $form($jar), $jar, [], ['logo' => ['evil.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/png']]);
        same(303, $r['status'], 'SVG disguised as PNG: PRG');
        ok(str_contains((string) http_alert(http_request('GET', '/en/admin/settings', [], $jar)['body']), 'must be a PNG, JPEG or WebP'), 'refused by its content, not its name');
        same(null, site_logo_file(), 'nothing stored');

        $r = http_request('POST', '/en/admin/settings', $form($jar), $jar, [], ['logo' => ['logo.png', $png, 'image/png']]);
        same(303, $r['status'], 'PNG: PRG');
        settings_all(true);
        $file = site_logo_file();
        ok($file !== null && preg_match('/\Alogo-[0-9a-f]{16}\.png\z/', $file) === 1, 'stored under a random name');
        $home = http_request('GET', '/en/', [], $jar)['body'];
        ok(preg_match('#<img src="/site-logo\?v=[0-9a-f]{12}" alt="" height="32" class="site-logo">#', $home) === 1, 'the header shows the uploaded logo');
        $visitor = [];
        $logo = http_request('GET', '/site-logo?v=1', [], $visitor);
        same([200, ['image/png']], [$logo['status'], $logo['headers']['content-type'] ?? null], '/site-logo serves it as image/png');
        same($png, $logo['body'], 'the same bytes');
        same(false, isset($logo['headers']['set-cookie']), 'no cookie');
        same(404, http_request('GET', '/uploads/' . $file, [], $visitor)['status'], 'uploads/ itself is not reachable');

        http_request('POST', '/en/admin/settings', $form($jar, ['remove_logo' => '1']), $jar);
        settings_all(true);
        same(null, site_logo_file(), 'removed');
        ok(!http_file_exists(SS_ROOT . '/uploads/' . $file), 'and the file deleted');
        ok(str_contains(http_request('GET', '/en/', [], $jar)['body'], 'src="/assets/img/logo.svg"'), 'default logo again');
        same(302, http_request('GET', '/site-logo', [], $visitor)['status'], 'without a logo /site-logo redirects to the default');
    } finally {
        site_logo_remove();
        Settings::delete('show_survey_list');
    }
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: signed-in area: sidebar layout, website tabs, line above the headline, dashboard numbers', function (): void {
    [$jar, $adminId] = http_admin_session('layout-admin@example.org');
    Members::setDisplayName($adminId, 'Lara Layout');
    foreach (['/en/admin', '/en/admin/members', '/en/admin/settings', '/en/admin/pages?page=imprint&locale=en', '/en/password-change'] as $path) {
        $page = http_request('GET', $path, [], $jar);
        same(200, $page['status'], $path);
        ok(str_contains($page['body'], '<aside class="admin-sidebar"'), 'sidebar on ' . $path);
        ok(str_contains($page['body'], '<span class="avatar" aria-hidden="true">LL</span>'), 'account menu with initials on ' . $path);
        ok(!str_contains($page['body'], '<footer class="site-footer'), 'no public footer on ' . $path);
    }
    $settings = http_request('GET', '/en/admin/settings', [], $jar)['body'];
    ok(str_contains($settings, 'class="side-link active" href="/en/admin/settings"'), 'website is the active sidebar item');
    foreach (['General', 'Front page', 'Imprint', 'Privacy'] as $tab) {
        ok(str_contains($settings, '>' . $tab . '</a>'), 'website tab ' . $tab);
    }
    $pages = http_request('GET', '/en/admin/pages?page=front&locale=de', [], $jar)['body'];
    ok(str_contains($pages, 'class="side-link active" href="/en/admin/settings"'), 'content pages belong to the same sidebar item');
    same(1, substr_count($pages, 'href="/en/admin/settings"') - 1, 'one website entry in the sidebar, plus the General tab');

    $public = http_request('GET', '/en/', [], $jar)['body'];
    ok(!str_contains($public, 'admin-sidebar') && str_contains($public, '<footer class="site-footer'), 'public pages keep the public layout');

    $dashboard = http_request('GET', '/en/admin', [], $jar)['body'];
    ok(preg_match('#<small>Members</small><b>\d+</b>#', $dashboard) === 1, 'dashboard: number of members');
    ok(preg_match('#<small>Pending admins</small><b>\d+</b>#', $dashboard) === 1, 'dashboard: pending admins');

    $saved = db()->query("SELECT page_key, locale, title, body, meta_description, source, updated_at FROM page_translations")->fetchAll();
    try {
        $csrf = http_csrf($pages);
        http_request('POST', '/en/admin/pages?page=front&locale=de', ['_csrf' => $csrf, 'eyebrow' => 'Universität zu Köln · Open Source',
            'title' => 'Umfragen', 'body' => 'Einleitung.', 'meta_description' => ''], $jar);
        $de = http_request('GET', '/de/', [], $jar)['body'];
        ok(str_contains($de, '<span class="hero-eyebrow">Universität zu Köln · Open Source</span>'), 'German line above the headline');
        $csrf = http_csrf(http_request('GET', '/en/admin/pages?page=front&locale=en', [], $jar)['body']);
        http_request('POST', '/en/admin/pages?page=front&locale=en', ['_csrf' => $csrf, 'eyebrow' => 'University of Cologne · Open Source',
            'title' => 'Surveys', 'body' => 'Intro.', 'meta_description' => ''], $jar);
        ok(str_contains(http_request('GET', '/en/', [], $jar)['body'], '<span class="hero-eyebrow">University of Cologne · Open Source</span>'), 'English line above the headline');
        ok(str_contains(http_request('GET', '/de/', [], $jar)['body'], 'Universität zu Köln · Open Source'), 'the German one is kept');
        $csrf = http_csrf(http_request('GET', '/en/admin/pages?page=front&locale=en', [], $jar)['body']);
        http_request('POST', '/en/admin/pages?page=front&locale=en', ['_csrf' => $csrf, 'eyebrow' => '', 'title' => 'Surveys', 'body' => 'Intro.', 'meta_description' => ''], $jar);
        ok(!str_contains(http_request('GET', '/en/', [], $jar)['body'], 'hero-eyebrow">University'), 'emptied: not shown');
    } finally {
        Settings::delete('front_eyebrow');
        db()->exec('DELETE FROM page_translations');
        $insert = db()->prepare('INSERT INTO page_translations (page_key, locale, title, body, meta_description, source, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach ($saved as $row) {
            $insert->execute([$row['page_key'], $row['locale'], $row['title'], $row['body'], $row['meta_description'], $row['source'], $row['updated_at']]);
        }
    }

    http_person('layout-member@example.org', false);
    $member = [];
    http_login($member, 'layout-member@example.org');
    $page = http_request('GET', '/en/password-change', [], $member)['body'];
    ok(str_contains($page, '<aside class="admin-sidebar"'), 'members also get the signed-in layout for their account');
    ok(!str_contains($page, 'href="/en/admin/members"') && !str_contains($page, 'admin-search'), 'but no administration items and no member search');
    db()->exec('DELETE FROM login_attempts');
});

/** The stateless form token of an anonymous survey page ('' if the page has none). */
function http_form_token(string $html): string
{
    return preg_match('/name="_form" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
}

/** The value of a hidden input of a page ('' if there is none), decoded. */
function http_hidden(string $html, string $name): string
{
    return preg_match('/<input type="hidden" name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
}

/** The address the form in the main content of a page posts to ('' if there is none), decoded (the header's logout form is not it). */
function http_form_action(string $html): string
{
    $main = (string) substr($html, (int) strpos($html, '<main'));
    return preg_match('/<form method="post" action="([^"]*)"/', $main, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
}

/** The draft token in the form address of a page of a paged survey ('' if there is none). */
function http_draft_token(string $html): string
{
    return preg_match('/[?&]d=([0-9a-f]{32})/', http_form_action($html), $m) === 1 ? $m[1] : '';
}

/**
 * One step of a paged survey (a survey with rules): post the form of the page in $html to its own address, as the
 * browser would, with the button $nav ('next', 'back'; the review's form only submits) and the answers $q
 * (question id => answer), and follow the redirect to the next page of the draft, as the browser would. A refusal
 * (422) or the final redirect to the thank-you page is returned as it is. The tokens come from the page; $omit
 * names fields to leave out (to test a truncated post), $replace replaces fields, $action replaces the address.
 */
function http_step(array &$jar, string $path, string $html, string $nav, array $q = [], array $omit = [], array $replace = [], ?string $action = null): array
{
    $form = ['_end' => '1', 'nav' => $nav, 'q' => $q];
    $form += http_hidden($html, '_form') !== '' ? ['_form' => http_hidden($html, '_form')] : ['_csrf' => http_csrf($html)];
    $form = $replace + $form;
    foreach ($omit as $name) {
        unset($form[$name]);
    }
    $r = http_request('POST', $action ?? (http_form_action($html) ?: $path), $form, $jar);
    $to = (string) http_location($r);
    if ($r['status'] === 303 && preg_match('/[?&]d=/', $to) === 1) {
        $r = http_request('GET', $to, [], $jar) + ['redirected' => $to];
    }
    return $r;
}

/** Create a survey through the admin form; returns its row. */
function http_survey_create(array &$jar, string $title, string $mode, bool $public, string $locale = 'en'): array
{
    $csrf = http_csrf(http_request('GET', '/en/admin/survey-add', [], $jar)['body']);
    $form = ['_csrf' => $csrf, 'title' => $title, 'default_locale' => $locale, 'answer_mode' => $mode] + ($public ? ['is_public' => '1'] : []);
    $r = http_request('POST', '/en/admin/survey-add', $form, $jar);
    if ($r['status'] !== 303 || preg_match('#/admin/survey-edit\?id=(\d+)$#', (string) http_location($r), $m) !== 1) {
        throw new RuntimeException('survey-add failed: ' . $r['status'] . ' ' . (string) http_location($r));
    }
    return Surveys::find((int) $m[1]) ?? throw new RuntimeException('survey not stored');
}

/** POST one action of the survey edit page; returns the response. */
function http_survey_post(array &$jar, int $id, array $form, string $query = ''): array
{
    $path = '/en/admin/survey-edit?id=' . $id . $query;
    $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf] + $form, $jar);
    // every outcome is a 303 back to the page; the flash message tells success from refusal
    $r['alert'] = $r['status'] === 303 ? http_alert(http_request('GET', $path . $query, [], $jar)['body']) : null;
    return $r;
}

/** True if the response of http_survey_post was a success message. */
function http_survey_ok(array $r): bool
{
    return $r['status'] === 303 && in_array($r['alert'], ['The changes have been saved.', 'The question has been deleted.', 'The question has been moved.', 'The page break has been added. You can name the new page below.', 'The page break has been removed; the questions joined the page above.'], true);
}

/** Add a text question at the end of the survey through the edit page. */
function http_survey_question(array &$jar, int $id, string $prompt, bool $required): void
{
    $r = http_survey_post($jar, $id, ['action' => 'add_question', 'new_prompt' => $prompt, 'new_type' => 'text', 'new_required' => $required ? '1' : '', '_end' => '1']);
    if (!http_survey_ok($r)) {
        throw new RuntimeException('adding a question failed: ' . $r['status'] . ' ' . (string) $r['alert']);
    }
}

test('HTTP: survey admin pages need an admin; next keeps the numeric id', function (): void {
    $jar = [];
    foreach (['/en/admin/surveys' => '%2Fen%2Fadmin%2Fsurveys', '/en/admin/survey-add' => '%2Fen%2Fadmin%2Fsurvey-add',
        '/de/admin/survey-edit?id=7' => '%2Fde%2Fadmin%2Fsurvey-edit%3Fid%3D7',
        '/en/admin/survey-delete?id=7' => '%2Fen%2Fadmin%2Fsurvey-delete%3Fid%3D7'] as $path => $next) {
        $r = http_request('GET', $path, [], $jar);
        same([302, '/' . substr($path, 1, 2) . '/login?next=' . $next], [$r['status'], http_location($r)], 'signed out: ' . $path);
    }
    http_person('sv-plain@example.org', false);
    $member = [];
    http_login($member, 'sv-plain@example.org');
    foreach (['/en/admin/surveys', '/en/admin/survey-add', '/en/admin/survey-edit?id=1', '/en/admin/survey-delete?id=1'] as $path) {
        same(403, http_request('GET', $path, [], $member)['status'], 'member without the admin flag: ' . $path);
    }
    $csrf = http_csrf(http_request('GET', '/en/', [], $member)['body']);
    $r = http_request('POST', '/en/admin/survey-add', ['_csrf' => $csrf, 'title' => 'Sneak', 'default_locale' => 'en', 'answer_mode' => 'anonymous'], $member);
    same(403, $r['status'], 'POST by a non-admin is forbidden');
    same([], Surveys::listAll(), 'and creates nothing');
});

test('HTTP: create a survey: mode required, identified cannot be public, draft with a long random slug', function (): void {
    [$jar, $adminId] = http_admin_session('sv-create@example.org');
    $page = http_request('GET', '/en/admin/survey-add', [], $jar);
    same(200, $page['status'], 'the form');
    ok(!str_contains($page['body'], ' checked'), 'nothing is preselected');
    $csrf = http_csrf($page['body']);

    $r = http_request('POST', '/en/admin/survey-add', ['title' => 'No token', 'default_locale' => 'en', 'answer_mode' => 'anonymous'], $jar);
    same(400, $r['status'], 'CSRF: 400');
    $r = http_request('POST', '/en/admin/survey-add', ['_csrf' => $csrf, 'title' => 'No mode', 'default_locale' => 'en'], $jar);
    same([303, '/en/admin/survey-add'], [$r['status'], http_location($r)], 'no mode: back to the form');
    same([], Surveys::listAll(), 'nothing created without a mode');
    $r = http_request('POST', '/en/admin/survey-add', ['_csrf' => $csrf, 'title' => 'Both', 'default_locale' => 'en', 'answer_mode' => 'identified', 'is_public' => '1'], $jar);
    same('/en/admin/survey-add', http_location($r), 'identified and public is refused');
    same([], Surveys::listAll(), 'nothing created');
    $r = http_request('POST', '/en/admin/survey-add', ['_csrf' => $csrf, 'title' => '', 'default_locale' => 'en', 'answer_mode' => 'anonymous'], $jar);
    same([], Surveys::listAll(), 'an empty title creates nothing');
    $r = http_request('POST', '/en/admin/survey-add', ['_csrf' => $csrf, 'title' => 'X', 'default_locale' => 'xx', 'answer_mode' => 'anonymous'], $jar);
    same([], Surveys::listAll(), 'an unknown language creates nothing');

    $survey = http_survey_create($jar, 'Campus survey', 'anonymous', true);
    same('draft', $survey['status'], 'starts as a draft');
    same(['anonymous', 1, $adminId, null], [$survey['answer_mode'], (int) $survey['is_public'], (int) $survey['created_by'], $survey['answer_mode_locked_at']], 'mode, public, creator, no first-response time');
    ok(preg_match('/\A[0-9a-f]{32}\z/', (string) $survey['slug']) === 1, 'a 32 character random slug');
    $list = http_request('GET', '/en/admin/surveys', [], $jar)['body'];
    ok(str_contains($list, 'Campus survey') && str_contains($list, 'href="/en/admin/survey-add"'), 'the list shows it and links to create');
    ok(str_contains($list, 'href="/en/admin/surveys"'), 'the sidebar has the entry');
    $other = http_survey_create($jar, 'Second', 'identified', false);
    ok($other['slug'] !== $survey['slug'], 'slugs differ');
});

test('HTTP: a line question is a one-line field that keeps a leading zero; a dropdown is a select that posts the option key; the admin switches it', function (): void {
    [$jar, $adminId] = http_admin_session('sv-line@example.org');
    $id = Surveys::create('en', 'Line and dropdown', 'anonymous', true, $adminId);
    $page = SurveyPages::firstId($id);
    $line = Questions::create($id, 1, true, 'line', $page);
    Questions::savePrompt($line, 'en', 'Postcode');
    $choice = Questions::create($id, 2, true, 'single_choice', $page, true);
    Questions::savePrompt($choice, 'en', 'Country');
    foreach (['de' => 'Germany', 'fr' => 'France'] as $key => $label) {
        QuestionOptions::saveLabel((int) QuestionOptions::add($choice, $key, 1), 'en', $label);
    }
    Surveys::setStatus($id, 'open');
    $public = '/en/survey/' . Surveys::find($id)['slug'];
    $anon = [];
    $html = http_request('GET', $public . '?start=1', [], $anon)['body'];
    ok(preg_match('/<input[^>]*type="text"[^>]*name="q\[' . $line . '\]"/', $html) === 1 && !str_contains($html, '<textarea'), 'line: a single-line input, no textarea');
    ok(str_contains($html, '<select class="form-select"') && str_contains($html, '<option value="de"') && !str_contains($html, 'type="radio"'), 'dropdown: a select with the option keys, no radio buttons');
    ok(str_contains($html, '<option value="" selected>'), 'it starts on an empty "choose" option');
    ok(str_contains($html, 'aria-labelledby=') && str_contains($html, '-legend"'), 'the select is labelled by the question text');
    $post = static fn (array $q): array => http_request('POST', $public, (http_hidden($html, '_form') !== '' ? ['_form' => http_hidden($html, '_form')] : ['_csrf' => http_csrf($html)]) + ['_end' => '1', 'q' => $q], $anon);
    same(422, $post([$line => '01067', $choice => ''])['status'], 'a required dropdown left on "choose": refused');
    same(422, $post([$line => '01067', $choice => 'xx'])['status'], 'an option that does not exist: refused');
    same(303, $post([$line => '01067', $choice => 'fr'])['status'], 'accepted');
    $row = db()->query('SELECT question_id, value FROM answers a JOIN responses r ON r.id = a.response_id WHERE r.survey_id = ' . $id . ' ORDER BY question_id')->fetchAll();
    same(['01067', 'fr'], array_column($row, 'value'), 'the postcode keeps its zero; the dropdown stores the key');
    // admin: the checkbox is there for a single choice only, and saving it persists
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&edit=' . $choice, [], $jar)['body'];
    same(1, substr_count($edit, 'name="q_dropdown"'), 'one dropdown checkbox: for the single choice, not for the line');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $choice, 'q_prompt' => 'Country', 'q_required' => '1', '_end' => '1'])), 'saved without the box');
    same(false, array_column(Questions::listForSurvey($id), null, 'id')[$choice]['as_dropdown'], 'switched off');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $choice, 'q_prompt' => 'Country', 'q_required' => '1', 'q_dropdown' => '1', '_end' => '1'])), 'saved with the box, although the survey has answers');
    same(true, array_column(Questions::listForSurvey($id), null, 'id')[$choice]['as_dropdown'], 'switched on');
    $anon2 = [];
    $radios = http_request('GET', $public . '?start=1', [], $anon2)['body'];
    ok(str_contains($radios, '<select'), 'shown as a dropdown again');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $line, 'q_prompt' => 'Postcode', 'q_required' => '1', 'q_dropdown' => '1', '_end' => '1'])), 'a dropdown flag sent for a line question is ignored');
    same(false, array_column(Questions::listForSurvey($id), null, 'id')[$line]['as_dropdown'], 'and not stored');
});
test('HTTP: survey edit: CSRF on every POST, translations, questions, status rules', function (): void {
    [$jar] = http_admin_session('sv-edit@example.org');
    $survey = http_survey_create($jar, 'Edit me', 'anonymous', false);
    $id = (int) $survey['id'];
    $path = '/en/admin/survey-edit?id=' . $id;
    same(302, http_request('GET', '/en/admin/survey-edit', [], $jar)['status'], 'no id: back to the list');
    same(404, http_request('GET', '/en/admin/survey-edit?id=999999', [], $jar)['status'], 'unknown id: 404');

    foreach (['save_settings' => ['status' => 'open'], 'save_translation' => ['title' => 'T'], 'add_question' => ['new_prompt' => 'Q?'],
        'delete_question' => ['question_id' => '1']] as $action => $extra) {
        $r = http_request('POST', $path, ['action' => $action] + $extra, $jar);
        same(400, $r['status'], 'no CSRF token: ' . $action);
    }
    same('draft', Surveys::find($id)['status'], 'still a draft');
    same([], Questions::listForSurvey($id), 'no question stored');

    $page = http_request('GET', $path, [], $jar)['body'];
    ok(str_contains($page, 'class="admin-page'), 'uses the admin layout wrapper');

    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    ok(!http_survey_ok($r), 'opening without questions: refused');
    same('draft', Surveys::find($id)['status'], 'opening without a question is refused');

    http_survey_question($jar, $id, 'What do you think?', true);
    http_survey_question($jar, $id, 'Anything else?', false);
    $qs = Questions::listForSurvey($id);
    same(2, count($qs), 'two questions');
    same([1, 0], [(int) $qs[0]['required'], (int) $qs[1]['required']], 'required flags');
    $q1 = (int) $qs[0]['id'];
    $q2 = (int) $qs[1]['id'];
    ok($qs[0]['position'] < $qs[1]['position'], 'positions run on');

    // reorder, flip required, translate: each one is a request of its own
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'move_up:' . $q2]);
    ok(http_survey_ok($r), 'moved up with PRG');
    $qs = Questions::listForSurvey($id);
    same([$q2, $q1], [(int) $qs[0]['id'], (int) $qs[1]['id']], 'new order');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q2, 'q_prompt' => 'Anything else?', 'q_required' => '1', '_end' => '1'])), 'required switched on');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q1, 'q_prompt' => 'What do you think?', '_end' => '1'])), 'and off');
    $qs = Questions::listForSurvey($id);
    same([1, 0], [(int) $qs[0]['required'], (int) $qs[1]['required']], 'required flipped');
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q1, 'q_prompt' => '', '_end' => '1']);
    ok(!http_survey_ok($r), 'an empty prompt in the default language is refused');
    same('What do you think?', Questions::listForSurvey($id)[1]['prompts']['en'] ?? null, 'and nothing changed');
    $r = http_survey_post($jar, $id, ['action' => 'move_question', 'question_id' => (string) $q1, 'to' => 'abc']);
    ok(!http_survey_ok($r), 'a bad place is refused');

    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q1, 'q_prompt' => 'Was denkst du?', '_end' => '1'], '&locale=de');
    ok(http_survey_ok($r), 'a German question text saved');
    http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q2, 'q_prompt' => 'Sonst noch etwas?', 'q_required' => '1', '_end' => '1'], '&locale=de');
    same('Was denkst du?', Questions::listForSurvey($id)[1]['prompts']['de'] ?? null, 'stored per locale');
    $r = http_survey_post($jar, $id, ['action' => 'save_translation', 'title' => 'Bearbeite mich', 'description' => 'Kurz.'], '&locale=de');
    ok(http_survey_ok($r), 'German title saved');
    same('Bearbeite mich', Surveys::translations($id)['de']['title'] ?? null, 'stored');
    $de = http_request('GET', $path . '&tab=settings&locale=de', [], $jar)['body'];
    ok(str_contains($de, 'Bearbeite mich'), 'the German tab shows it');
    $r = http_survey_post($jar, $id, ['action' => 'save_translation', 'title' => '', 'description' => ''], '&locale=en');
    ok(!http_survey_ok($r), 'the default language needs a title');

    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'bogus', 'answer_mode' => 'anonymous']);
    same('draft', Surveys::find($id)['status'], 'unknown status refused');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'is_public' => '1']);
    ok(!http_survey_ok($r), 'identified and public refused');
    same(['anonymous', 0], [Surveys::find($id)['answer_mode'], (int) Surveys::find($id)['is_public']], 'unchanged');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    ok(http_survey_ok($r), 'now it can be opened');
    same(['open', 1], [Surveys::find($id)['status'], (int) Surveys::find($id)['is_public']], 'open and public');

    $r = http_survey_post($jar, $id, ['action' => 'delete_question', 'question_id' => (string) $q1]);
    ok(http_survey_ok($r), 'delete a question');
    same(1, count(Questions::listForSurvey($id)), 'one left');
    $r = http_survey_post($jar, $id, ['action' => 'nonsense']);
    ok(!http_survey_ok($r), 'unknown action');
});

test('HTTP: public survey list and gating: draft, closed, secret, fallback', function (): void {
    [$jar] = http_admin_session('sv-public@example.org');
    $public = http_survey_create($jar, 'Open public', 'anonymous', true);
    $secret = http_survey_create($jar, 'Open secret', 'anonymous', false);
    $draft = http_survey_create($jar, 'Draft public', 'anonymous', true);
    $closed = http_survey_create($jar, 'Closed public', 'anonymous', true);
    foreach ([$public, $secret, $closed] as $s) {
        http_survey_question($jar, (int) $s['id'], 'Question?', false);
    }
    http_survey_post($jar, (int) $public['id'], ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    http_survey_post($jar, (int) $secret['id'], ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    http_survey_post($jar, (int) $closed['id'], ['action' => 'save_settings', 'status' => 'closed', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    http_survey_post($jar, (int) $secret['id'], ['action' => 'save_translation', 'title' => 'Geheim', 'description' => ''], '&locale=de');

    $anon = [];
    $list = http_request('GET', '/en/surveys', [], $anon);
    same(200, $list['status'], 'the list');
    same([], $anon, 'the list sets no cookie');
    ok(str_contains($list['body'], 'Open public') && str_contains($list['body'], '/en/survey/' . $public['slug']), 'open and public: listed');
    ok(!str_contains($list['body'], 'Open secret') && !str_contains($list['body'], $secret['slug']), 'secret: not listed');
    ok(!str_contains($list['body'], 'Draft public') && !str_contains($list['body'], 'Closed public'), 'draft and closed: not listed');
    $de = http_request('GET', '/de/surveys', [], $anon)['body'];
    ok(str_contains($de, 'Open public') && str_contains($de, 'in Ihrer Sprache') && str_contains($de, 'English'), 'German visitors get the English text with a notice');
    ok(!str_contains($list['body'], 'not available in your language'), 'no notice in the survey language');
    $sitemap = http_request('GET', '/sitemap.xml', [], $anon)['body'];
    ok(!str_contains($sitemap, $secret['slug']) && !str_contains($sitemap, 'survey/'), 'no survey in the sitemap');

    foreach ([$draft, $closed] as $s) {
        $r = http_request('GET', '/en/survey/' . $s['slug'], [], $anon);
        same(200, $r['status'], 'not open: a neutral page, ' . $s['status']);
        ok(str_contains($r['body'], 'not available') && !str_contains($r['body'], '<textarea'), 'with the message and no form');
    }
    same(404, http_request('GET', '/en/survey/' . str_repeat('0', 32), [], $anon)['status'], 'unknown slug: 404');

    $r = http_request('GET', '/en/survey/' . $secret['slug'] . '?start=1', [], $anon);
    same(200, $r['status'], 'secret link works');
    same('no-referrer', $r['headers']['referrer-policy'][0] ?? null, 'Referrer-Policy: no-referrer');
    ok(str_contains($r['headers']['x-robots-tag'][0] ?? '', 'noindex'), 'X-Robots-Tag noindex');
    ok(str_contains($r['body'], '<meta name="referrer" content="no-referrer">') && str_contains($r['body'], 'noindex'), 'meta referrer and robots in the page');
    same([], $anon, 'the anonymous form sets no cookie');
    ok(http_form_token($r['body']) !== '', 'it carries a form token');
    $r = http_request('GET', '/en/survey/' . $public['slug'], [], $anon);
    ok(!isset($r['headers']['referrer-policy']), 'a public survey sends no special Referrer-Policy');
    $r = http_request('GET', '/de/survey/' . $secret['slug'], [], $anon);
    ok(str_contains($r['body'], 'Geheim'), 'translated title in German');
    $r = http_request('GET', '/de/survey/' . $public['slug'], [], $anon);
    ok(str_contains($r['body'], 'Open public') && str_contains($r['body'], 'English'), 'fallback with a notice on the survey page');
});

test('HTTP: anonymous answers: token, required, locking, throttle', function (): void {
    [$jar] = http_admin_session('sv-anon@example.org');
    $survey = http_survey_create($jar, 'Anon', 'anonymous', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'Required one', true);
    http_survey_question($jar, $id, 'Optional one', false);
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    $qs = Questions::listForSurvey($id);
    $req = (int) $qs[0]['id'];
    $opt = (int) $qs[1]['id'];
    $path = '/en/survey/' . $survey['slug'];
    $anon = [];
    $form = http_form_token(http_request('GET', $path . '?start=1', [], $anon)['body']);

    $r = http_request('POST', $path, ['q' => [$req => 'x']], $anon);
    same(400, $r['status'], 'no token: 400');
    $r = http_request('POST', $path, ['_form' => 'forged.token', 'q' => [$req => 'x']], $anon);
    same(400, $r['status'], 'forged token: 400');
    same(0, Responses::count($id), 'nothing stored');

    $r = http_request('POST', $path, ['_form' => $form, '_end' => '1', 'q' => [$req => '   ', $opt => 'typed']], $anon);
    same(422, $r['status'], 'a missing required answer: 422');
    ok(str_contains($r['body'], 'typed'), 'the typed values come back');
    same(0, Responses::count($id), 'nothing stored');

    // the mode can change before the first answer
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified']);
    ok(http_survey_ok($r), 'before the first answer the mode can change');
    same('identified', Surveys::find($id)['answer_mode'], 'and it did');
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);

    $r = http_request('POST', $path, ['_form' => $form, '_end' => '1', 'q' => [$req => 'My answer', $opt => '']], $anon);
    same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], 'success: PRG to the thank-you state');
    same([], $anon, 'still no cookie');
    same(1, Responses::count($id), 'one response');
    $row = db()->query('SELECT * FROM responses WHERE survey_id = ' . $id)->fetch();
    ok(preg_match('/\A[0-9a-f]{32}\z/', (string) $row['anon_id']) === 1 && $row['member_id'] === null, 'anon_id set, member_id NULL');
    same('submitted', $row['status'], 'submitted');
    same(date('Y-m-d'), $row['created_at'], 'date only');
    same(1, (int) db()->query('SELECT COUNT(*) FROM answers WHERE response_id = ' . (int) $row['id'])->fetchColumn(), 'only the non-empty answer is stored');
    ok(Surveys::find($id)['answer_mode_locked_at'] !== null, 'the first response time is recorded');
    $thanks = http_request('GET', $path . '?thanks=1', [], $anon);
    ok(str_contains($thanks['body'], 'Thank you') && !str_contains($thanks['body'], '<textarea'), 'thank-you state');

    // after the first response the mode and visibility are still editable (the form is not disabled)
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    ok(!str_contains($edit, '<fieldset class="mb-3" disabled') && !preg_match('#<fieldset[^>]*disabled#', $edit), 'the access fieldset is not disabled');
    ok(str_contains($edit, 'Answers already given keep the way they were collected'), 'a note says what happens to the answers already given');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified']);
    ok(http_survey_ok($r), 'changing the mode after the first answer is saved');
    same('identified', Surveys::find($id)['answer_mode'], 'now identified');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified', 'is_public' => '1']);
    ok(!http_survey_ok($r), 'identified and public is still refused');
    same([false, 1], [(bool) Surveys::find($id)['is_public'], Responses::count($id)], 'nothing changed, the response is still there');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    ok(http_survey_ok($r), 'back to anonymous and public');
    same(['anonymous', true], [Surveys::find($id)['answer_mode'], (bool) Surveys::find($id)['is_public']], 'saved');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'closed', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    ok(http_survey_ok($r), 'status can change');
    same('closed', Surveys::find($id)['status'], 'closed');
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous', 'is_public' => '1']);

    // a question with answers cannot be deleted
    $r = http_survey_post($jar, $id, ['action' => 'delete_question', 'question_id' => (string) $req]);
    ok(!http_survey_ok($r), 'refused');
    same(2, count(Questions::listForSurvey($id)), 'the answered question stays');

    // throttle: 20 recent attempts from this address, then 429
    // the throttle key of this client, as the server stored it for the requests above
    $hash = (string) db()->query("SELECT key_hash FROM login_attempts WHERE key_type = 'survey' LIMIT 1")->fetchColumn();
    ok(strlen($hash) === 64, 'the server recorded a throttle key for the submissions');
    $before = LoginAttempts::countRecent('survey', $hash, auth_setting('window_minutes'));
    for ($i = $before; $i < auth_setting('max_attempts_survey_ip'); $i++) {
        LoginAttempts::record(['survey' => $hash]);
    }
    $r = http_request('POST', $path, ['_form' => $form, '_end' => '1', 'q' => [$req => 'Another']], $anon);
    same(429, $r['status'], 'throttled');
    same(1, Responses::count($id), 'nothing more stored');
    db()->exec('DELETE FROM login_attempts');
    $r = http_request('POST', $path, ['_form' => $form, '_end' => '1', 'q' => [$req => 'Another']], $anon);
    same(303, $r['status'], 'allowed again after the window');
    same(2, Responses::count($id), 'second response');
});

/** Count of the anonymous-survey throttle entries (all clients). */
function http_survey_throttle_rows(): int
{
    return (int) db()->query("SELECT COUNT(*) FROM login_attempts WHERE key_type = 'survey'")->fetchColumn();
}

/** True if _end is in $html (a whole form) exactly once and no other field follows it. */
function http_sentinel_is_last(string $html): bool
{
    $pos = strrpos($html, 'name="_end"');
    return $pos !== false && substr_count($html, 'name="_end"') === 1
        && preg_match_all('/<(?:input|textarea|select)\b/', substr($html, $pos)) === 0; // the _end tag itself opens before $pos
}

/** The HTML of the form that starts at $start (a string inside its tag), up to its </form>. */
function http_form_slice(string $html, string $start): string
{
    $from = (int) strpos($html, $start);
    return substr($html, $from, (int) strpos($html, '</form>', $from) - $from);
}

/**
 * The fields of a rendered form in the order a browser sends them (check boxes and buttons left out), name =>
 * value. A text area and a field without a value get 'a'; the fields named q_prompt[...] get 'Overwritten'.
 */
function http_form_fields(string $formHtml): array
{
    preg_match_all('/<(?:input|textarea)\b([^>]*)>/', $formHtml, $tags);
    $out = [];
    foreach ($tags[1] as $attrs) {
        if (preg_match('/\bname="([^"]+)"/', $attrs, $n) !== 1 || preg_match('/\btype="(?:checkbox|radio|submit)"/', $attrs) === 1) {
            continue;
        }
        $name = html_entity_decode($n[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_match('/\bvalue="([^"]*)"/', $attrs, $v) === 1 ? html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : 'a';
        $out[$name] = str_starts_with($name, 'q_prompt') ? 'Overwritten' : $value;
    }
    return $out;
}

test('HTTP: truncated form posts (no _end) are refused: admin questions form and public survey form', function (): void {
    [$jar] = http_admin_session('sv-trunc@example.org');
    $survey = http_survey_create($jar, 'Truncation', 'anonymous', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'First', true);
    http_survey_question($jar, $id, 'Second', false);
    $qs = Questions::listForSurvey($id);
    [$q1, $q2] = [(int) $qs[0]['id'], (int) $qs[1]['id']];
    $adminPath = '/en/admin/survey-edit?id=' . $id;
    $form = 'http_form_slice';
    // admin form: the sentinel is the last field, and a post without it changes nothing
    ok(http_sentinel_is_last($form(http_request('GET', $adminPath . '&edit=' . $q1, [], $jar)['body'], 'id="question-form-' . $q1 . '"')), 'admin question form: _end is the last field');
    $snapshot = json_encode(Questions::listForSurvey($id));
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q1, 'q_prompt' => 'Changed', 'q_required' => '1']);
    same(303, $r['status'], 'admin: a post without _end is answered with the usual redirect');
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'admin: and says nothing was saved');
    same($snapshot, json_encode(Questions::listForSurvey($id)), 'admin: positions, prompts and flags are unchanged');

    // public form: same
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous'])), 'survey opened');
    $path = '/en/survey/' . $survey['slug'];
    $anon = [];
    $page = http_request('GET', $path . '?start=1', [], $anon)['body'];
    ok(http_sentinel_is_last($form($page, '<form method="post"')), 'public form: _end is the last field');
    $token = http_form_token($page);
    $max = (int) auth_setting('max_attempts_survey_ip');
    $rows = http_survey_throttle_rows();
    for ($i = 0; $i < 5; $i++) {
        $r = http_request('POST', $path, ['_form' => $token, 'q' => [$q1 => 'answer ' . $i, $q2 => 'x']], $anon);
        same(422, $r['status'], 'public: a post without _end is refused (' . $i . ')');
        ok(str_contains($r['body'], 'could not be received completely'), 'public: with a clear message (' . $i . ')');
    }
    same(0, Responses::count($id), 'public: no response stored');
    same($rows, http_survey_throttle_rows(), 'public: five truncated posts did not touch the throttle');
    // with the limit already reached the refusal is still the _end one, not a throttle 429, and nothing is counted
    for ($i = $rows; $i < $max; $i++) {
        LoginAttempts::record(['survey' => str_repeat('d', 64)]);
    }
    $rows = http_survey_throttle_rows();
    same(422, http_request('POST', $path, ['_form' => $token, 'q' => [$q1 => 'x']], $anon)['status'], 'public: checked before the throttle');
    same($rows, http_survey_throttle_rows(), 'public: still not counted');
    db()->exec('DELETE FROM login_attempts');
    // the counter does count a complete post (so the comparison above is meaningful)
    $r = http_request('POST', $path, ['_form' => $token, '_end' => '1', 'q' => [$q1 => 'complete']], $anon);
    same(303, $r['status'], 'public: a complete post is accepted');
    same(1, http_survey_throttle_rows(), 'public: and counted once');
    same(1, Responses::count($id), 'public: one response');
    db()->exec('DELETE FROM login_attempts');

    // real truncation: a second server that accepts only a few request variables cuts the form off. The
    // request is built from the fields of the rendered form, in the order a browser sends them.
    for ($i = 0; $i < 12; $i++) {
        Questions::savePrompt(Questions::create($id, 100 + $i, false), 'en', 'Extra ' . $i);
    }
    $fields = 'http_form_fields';
    $adminFields = $fields($form(http_request('GET', $adminPath . '&edit=' . $q1, [], $jar)['body'], 'id="question-form-' . $q1 . '"'));
    $publicFields = $fields($form(http_request('GET', $path . '?start=1', [], $anon)['body'], '<form method="post"'));
    ok(count($adminFields) >= 4 && count($publicFields) > 10, 'the rendered forms are longer than the limit of the second server');
    $snapshot = json_encode(Questions::listForSurvey($id));
    $port = http_free_port();
    $process = http_start($port, ['max_input_vars' => '3', 'display_errors' => '0']);
    $normal = $GLOBALS['ss_http']['port'];
    $GLOBALS['ss_http']['port'] = $port;
    try {
        $r = http_survey_post($jar, $id, $adminFields);
        ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'admin: a really truncated request is refused');
        same($snapshot, json_encode(Questions::listForSurvey($id)), 'admin: and nothing was overwritten');

        $r = http_request('POST', $path, $publicFields, $anon);
        same(422, $r['status'], 'public: a really truncated request is refused');
        ok(str_contains($r['body'], 'could not be received completely'), 'public: with the clear message');
        same(1, Responses::count($id), 'public: nothing more stored');
        same(0, http_survey_throttle_rows(), 'public: and the throttle is untouched');
    } finally {
        $GLOBALS['ss_http']['port'] = $normal;
        proc_terminate($process);
    }
});

test('HTTP: identified surveys need a signed-in member; any member may answer', function (): void {
    [$jar, $adminId] = http_admin_session('sv-ident@example.org');
    $survey = http_survey_create($jar, 'Members only', 'identified', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'Who are you?', true);
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified']);
    $path = '/en/survey/' . $survey['slug'];

    $anon = [];
    $r = http_request('GET', $path . '?start=1', [], $anon);
    same([302, '/en/login?next=' . rawurlencode($path)], [$r['status'], http_location($r)], 'signed out: redirected through login');
    $r = http_request('POST', $path, ['q' => [1 => 'x']], $anon);
    ok($r['status'] === 302 || $r['status'] === 400, 'signed-out POST is not accepted');
    same(0, Responses::count($id), 'nothing stored');

    $memberId = http_person('sv-member@example.org', false);
    $member = [];
    $r = http_login($member, 'sv-member@example.org', SS_HTTP_PASSWORD, ['next' => $path]);
    same([303, $path], [$r['status'], http_location($r)], 'after login the member returns to the survey');
    $page = http_request('GET', $path . '?start=1', [], $member);
    same(200, $page['status'], 'the form');
    $qid = (int) Questions::listForSurvey($id)[0]['id'];
    $r = http_request('POST', $path, ['q' => [$qid => 'Me']], $member);
    same(400, $r['status'], 'CSRF: 400');
    $csrf = http_csrf($page['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => '']], $member);
    same(422, $r['status'], 'required answer missing: 422');
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'Me']], $member);
    same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], 'a plain member can answer');
    $row = db()->query('SELECT * FROM responses WHERE survey_id = ' . $id)->fetch();
    same([$memberId, null], [(int) $row['member_id'], $row['anon_id']], 'linked to the member, no anon_id');
    ok(Surveys::find($id)['answer_mode_locked_at'] !== null, 'first-response time recorded');
});

test('HTTP: delete a survey: confirmation first, blocked once responses exist', function (): void {
    [$jar] = http_admin_session('sv-del@example.org');
    $free = http_survey_create($jar, 'Delete me', 'anonymous', false);
    $path = '/en/admin/survey-delete?id=' . $free['id'];
    $confirm = http_request('GET', $path, [], $jar);
    same(200, $confirm['status'], 'GET asks');
    ok(str_contains($confirm['body'], 'Delete me') && str_contains($confirm['body'], 'method="post"'), 'names it, POST form');
    ok(Surveys::find((int) $free['id']) !== null, 'GET deleted nothing');
    $csrf = http_csrf($confirm['body']);
    same(400, http_request('POST', $path, [], $jar)['status'], 'POST without CSRF: 400');
    ok(Surveys::find((int) $free['id']) !== null, 'still there');
    $r = http_request('POST', $path, ['_csrf' => $csrf], $jar);
    same([303, '/en/admin/surveys'], [$r['status'], http_location($r)], 'deleted, PRG to the list');
    same(null, Surveys::find((int) $free['id']), 'gone');
    same(404, http_request('GET', $path, [], $jar)['status'], 'the confirmation is gone too');

    $kept = http_survey_create($jar, 'Has answers', 'anonymous', false);
    $kid = (int) $kept['id'];
    http_survey_question($jar, $kid, 'Q?', false);
    http_survey_post($jar, $kid, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    $anon = [];
    $p = '/en/survey/' . $kept['slug'];
    $form = http_form_token(http_request('GET', $p . '?start=1', [], $anon)['body']);
    $qid = (int) Questions::listForSurvey($kid)[0]['id'];
    same(303, http_request('POST', $p, ['_form' => $form, '_end' => '1', 'q' => [$qid => 'a']], $anon)['status'], 'a response arrives');
    $path = '/en/admin/survey-delete?id=' . $kid;
    $r = http_request('GET', $path, [], $jar);
    same(302, $r['status'], 'GET with responses: refused with a redirect');
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $kid, [], $jar)['body'];
    ok(str_contains($edit, 'cannot be deleted') , 'the edit page says why');
    $csrf = http_csrf(http_request('GET', '/en/admin/survey-add', [], $jar)['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf], $jar);
    same(303, $r['status'], 'POST with responses: refused with PRG');
    ok(Surveys::find($kid) !== null && Responses::count($kid) === 1, 'survey and response are intact');
});

test('HTTP: a member with create_surveys_allowed (not an admin) works on their own surveys only', function (): void {
    [$adminJar] = http_admin_session('sc-admin@example.org');
    $adminSurvey = http_survey_create($adminJar, 'Admin survey', 'anonymous', false);
    http_survey_question($adminJar, (int) $adminSurvey['id'], 'Admin question?', false);

    $id = Members::create('sc-creator@example.org', false, null, null, true);
    test_account_for($id, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $user = Users::findByEmail('sc-creator@example.org');
    same([false, true, true], [user_is_admin($user), user_can_create_surveys($user), ($user['create_surveys_allowed'] ?? null) === true], 'the flag as the app reads it');

    // where they land after signing in
    $jar = [];
    $r = http_login($jar, 'sc-creator@example.org');
    same([303, '/en/admin/surveys'], [$r['status'], http_location($r)], 'no next: the survey list');
    $fresh = [];
    $r = http_login($fresh, 'sc-creator@example.org', SS_HTTP_PASSWORD, ['next' => '/en/admin/members']);
    same([303, '/en/admin/surveys'], [$r['status'], http_location($r)], 'a next outside the survey pages is not followed');
    $fresh = [];
    $r = http_login($fresh, 'sc-creator@example.org', SS_HTTP_PASSWORD, ['next' => '/en/admin/survey-edit?id=' . $adminSurvey['id']]);
    same([303, '/en/admin/survey-edit?id=' . $adminSurvey['id']], [$r['status'], http_location($r)], 'a survey page as next is followed');

    // the page and what surrounds it
    $list = http_request('GET', '/en/admin/surveys', [], $jar);
    same(200, $list['status'], 'the survey list');
    ok(str_contains($list['body'], '<aside class="admin-sidebar"') && str_contains($list['body'], 'href="/en/admin/surveys"'), 'sidebar with the surveys entry');
    ok(!str_contains($list['body'], 'href="/en/admin/members"') && !str_contains($list['body'], 'href="/en/admin/settings"') && !str_contains($list['body'], 'admin-search'), 'no member, website or search items');
    ok(!str_contains($list['body'], 'Admin survey'), 'the list shows only their own surveys');
    foreach (['/en/admin', '/en/admin/members', '/en/admin/member-add', '/en/admin/settings', '/en/admin/pages'] as $path) {
        same(403, http_request('GET', $path, [], $jar)['status'], 'still admin only: ' . $path);
    }

    // create, edit and delete their own survey
    same(400, http_request('POST', '/en/admin/survey-add', ['title' => 'No token', 'default_locale' => 'en', 'answer_mode' => 'anonymous'], $jar)['status'], 'CSRF is still required');
    $own = http_survey_create($jar, 'Creator survey', 'anonymous', false);
    same($id, (int) $own['created_by'], 'created_by is the creator');
    ok(str_contains(http_request('GET', '/en/admin/surveys', [], $jar)['body'], 'Creator survey'), 'it is in their list');
    http_survey_question($jar, (int) $own['id'], 'Own question?', false);
    $r = http_survey_post($jar, (int) $own['id'], ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    ok(http_survey_ok($r), 'they can open it');

    // someone else's survey: forbidden, nothing changes
    $theirs = '/en/admin/survey-edit?id=' . $adminSurvey['id'];
    same(403, http_request('GET', $theirs, [], $jar)['status'], 'edit page of another survey: 403');
    same(403, http_request('GET', '/en/admin/survey-delete?id=' . $adminSurvey['id'], [], $jar)['status'], 'delete page of another survey: 403');
    $csrf = http_csrf($list['body']);
    same(403, http_request('POST', $theirs, ['_csrf' => $csrf, 'action' => 'save_settings', 'status' => 'open'], $jar)['status'], 'POST to another survey: 403');
    same(403, http_request('POST', '/en/admin/survey-delete?id=' . $adminSurvey['id'], ['_csrf' => $csrf], $jar)['status'], 'delete POST of another survey: 403');
    $kept = Surveys::find((int) $adminSurvey['id']);
    same(['draft', 1], [$kept['status'], count(Questions::listForSurvey((int) $adminSurvey['id']))], 'the admin survey is untouched');

    // deleting their own, with the confirmation step
    $del = '/en/admin/survey-delete?id=' . $own['id'];
    $confirm = http_request('GET', $del, [], $jar);
    same(200, $confirm['status'], 'confirmation');
    $r = http_request('POST', $del, ['_csrf' => http_csrf($confirm['body'])], $jar);
    same([303, '/en/admin/surveys'], [$r['status'], http_location($r)], 'deleted');
    same(null, Surveys::find((int) $own['id']), 'gone');

    // the account menu
    ok(str_contains(http_request('GET', '/en/password-change', [], $jar)['body'], 'href="/en/admin/surveys"'), 'the account menu links to the surveys');

    // revoking the flag closes the door at once
    Members::setCreateSurveysAllowed($id, false);
    same(403, http_request('GET', '/en/admin/surveys', [], $jar)['status'], 'without the flag: 403 again');
});

test('HTTP: the survey description is plain text: nothing is parsed, HTML is escaped, line breaks stay', function (): void {
    [$jar] = http_admin_session('sv-plaintext@example.org');
    $survey = http_survey_create($jar, 'Plain text', 'anonymous', true);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'Question?', false);
    $r = http_survey_post($jar, $id, ['action' => 'save_translation', 'title' => 'Plain text', 'description' => "**bold** and *italic*\n\n## Heading <script>alert(1)</script> [link](https://example.org)"]);
    ok(http_survey_ok($r), 'description saved');
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous', 'is_public' => '1']);
    $anon = [];
    // The description is shown on the survey's introduction (before the questions), as plain text.
    $body = http_request('GET', '/en/survey/' . $survey['slug'], [], $anon)['body'];
    ok(str_contains($body, '**bold** and *italic*') && str_contains($body, '## Heading'), 'markers are shown literally');
    ok(!str_contains($body, '<strong>') && !str_contains($body, '<em>') && !str_contains($body, '<h2>') && !str_contains($body, 'href="https://example.org"'), 'no bold, italic, heading or link is created');
    ok(!str_contains($body, '<script>alert(1)') && str_contains($body, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'HTML is escaped');
    ok(str_contains($body, "<br />\n<br />"), 'the blank line still breaks the text');
    // not on the questions; in the list of surveys it is the same plain text, inside the item that opens
    $questionsPage = http_request('GET', '/en/survey/' . $survey['slug'] . '?start=1', [], $anon)['body'];
    $main = (string) substr($questionsPage, (int) strpos($questionsPage, '<main'));
    ok(!str_contains($main, '**bold**') && !str_contains($main, 'alert(1)'), 'the questions do not repeat the description');
    $list = http_request('GET', '/en/surveys', [], $anon)['body'];
    $link = strpos($list, 'href="/en/survey/' . $survey['slug'] . '?start=1"');
    $open = (int) strrpos(substr($list, 0, (int) $link), '<details');
    $item = $link === false ? '' : (string) substr($list, $open, (int) strpos($list, '</details>', $open) - $open);
    ok(str_contains($item, '**bold** and *italic*') && str_contains($item, '## Heading'), 'the list shows the same text, markers literally');
    ok(!str_contains($item, '<strong>') && !str_contains($item, '<em>') && !str_contains($item, '<h2>') && !str_contains($item, 'href="https://example.org"') && !str_contains($item, '<script>alert(1)') && str_contains($item, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'nothing is parsed and HTML is escaped there too');
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id, [], $jar)['body'];
    ok(!str_contains($edit, 'Formatting:'), 'the edit page no longer promises formatting');
});

test('HTTP: a fresh "add member" form preselects nothing; typed values come back once, after a failed submission only', function (): void {
    [$jar] = http_admin_session('fresh-form-admin@example.org');
    $box = static function (string $body, string $name): ?string {
        return preg_match('/<input[^>]*name="' . $name . '"[^>]*>/', $body, $m) === 1 ? $m[0] : null;
    };
    $form = http_request('GET', '/en/admin/member-add', [], $jar);
    foreach (['is_admin', 'create_surveys_allowed'] as $name) {
        $tag = $box($form['body'], $name);
        ok($tag !== null && !str_contains($tag, 'checked'), 'fresh form: ' . $name . ' is not checked');
    }
    // another browser, nothing in its session
    $other = [];
    http_login($other, 'fresh-form-admin@example.org');
    $tag = $box(http_request('GET', '/en/admin/member-add', [], $other)['body'], 'is_admin');
    ok($tag !== null && !str_contains($tag, 'checked'), 'a second session: not checked either');

    // a failed submission is shown back once ...
    $csrf = http_csrf($form['body']);
    http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'not valid', 'name' => 'Typed', 'is_admin' => '1', 'create_surveys_allowed' => '1'], $jar);
    $again = http_request('GET', '/en/admin/member-add', [], $jar)['body'];
    ok(str_contains((string) $box($again, 'is_admin'), 'checked') && str_contains((string) $box($again, 'create_surveys_allowed'), 'checked'), 'after a failed submission what was ticked is kept');
    // ... and does not stay behind
    $third = http_request('GET', '/en/admin/member-add', [], $jar)['body'];
    foreach (['is_admin', 'create_surveys_allowed'] as $name) {
        ok(!str_contains((string) $box($third, $name), 'checked'), 'the next fresh visit: ' . $name . ' is not checked again');
    }

    // submitting the untouched defaults creates an ordinary member
    $csrf = http_csrf(http_request('GET', '/en/admin/member-add', [], $jar)['body']);
    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => $csrf, 'email' => 'defaults-only@example.org', 'name' => ''], $jar);
    same(303, $r['status'], 'accepted');
    $m = Members::findByEmail('defaults-only@example.org');
    same([false, false], [$m['is_admin'] ?? null, $m['create_surveys_allowed'] ?? null], 'a member added with the defaults is no admin and no survey creator');
});

test('HTTP: the survey edit page shows the survey\'s own description, not the site description', function (): void {
    seed_setting(db(), 'site_description', 'SITE-WIDE DESCRIPTION', true);
    [$jar] = http_admin_session('desc-admin@example.org');
    $survey = http_survey_create($jar, 'Description survey', 'anonymous', true);
    $id = (int) $survey['id'];
    $own = 'This text belongs to the survey itself.';
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_translation', 'title' => 'Description survey', 'description' => $own])), 'description saved');
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    preg_match('#<textarea[^>]*id="survey-description"[^>]*>(.*?)</textarea>#s', $edit, $m);
    same($own, html_entity_decode($m[1] ?? '', ENT_QUOTES), 'the textarea holds the survey description');
    ok(!str_contains($m[1] ?? '', 'SITE-WIDE'), 'and not the site description');
    // saving the page again unchanged keeps the text
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_translation', 'title' => 'Description survey', 'description' => html_entity_decode($m[1] ?? '', ENT_QUOTES)])), 'saved again unchanged');
    same($own, Surveys::translations($id)['en']['description'] ?? null, 'the stored description is intact');
    db()->exec("DELETE FROM settings WHERE setting_key = 'site_description'");
    settings_all(true);
});

test('HTTP: required fields carry the asterisk and a legend, exactly where the server enforces them', function (): void {
    [$jar] = http_admin_session('stars-admin@example.org');
    $marked = static fn (string $html): int => substr_count($html, 'class="required-mark"');
    $legend = static fn (string $html): bool => str_contains($html, 'class="required-legend');

    $add = http_request('GET', '/en/admin/member-add', [], $jar)['body'];
    same(1 + 1, $marked($add), 'member-add: one mark on the email label plus the one in the legend');
    ok($legend($add) && preg_match('#for="member-email">E-mail[^<]*<span class="required-mark"#', $add) === 1, 'the legend, and the mark on the e-mail label');
    ok(preg_match('#for="member-name">[^<]*</label>#', $add) === 1, 'the name label has none');

    $sa = http_request('GET', '/en/admin/survey-add', [], $jar)['body'];
    same(3 + 1, $marked($sa), 'survey-add: title, default language, answer mode, plus the legend');
    ok($legend($sa), 'with its legend');

    $survey = http_survey_create($jar, 'Stars survey', 'anonymous', true);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'First question', false);
    $q1 = (int) Questions::listForSurvey($id)[0]['id'];
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    same(1 + 1, $marked($edit), 'survey-edit settings, default language: the title and its legend');
    $edit = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&edit=' . $q1, [], $jar)['body'];
    same(1 + 1, $marked($edit), 'survey-edit questions, default language: the prompt of the open question and its legend');
    ok(str_contains($edit, 'aria-required="true"'), 'the prompt input says so to screen readers');
    foreach (['&tab=settings&locale=de', '&edit=' . $q1 . '&locale=de'] as $query) {
        $de = http_request('GET', '/en/admin/survey-edit?id=' . $id . $query, [], $jar)['body'];
        same(0, $marked($de), 'another language: nothing is required, so no mark and no legend (' . $query . ')');
        ok(!$legend($de) && !str_contains($de, 'aria-required'), 'and no legend');
    }
});

test('HTTP: the "Status" row is gone from the account overview; the language chooser is in both footers', function (): void {
    [$jar] = http_admin_session('overview-admin@example.org');
    $page = http_request('GET', '/en/admin', [], $jar)['body'];
    ok(!str_contains($page, '>Status</dt>'), 'the overview has no Status row');
    ok(str_contains($page, 'Administrator</dt>'), 'and still the Administrator row');
    ok(str_contains($page, 'May create surveys'), 'the other rows are still there');
    $strings = require SS_ROOT . '/lang/en.php';
    foreach (['admin.status', 'admin.status.active', 'admin.status.disabled'] as $key) {
        ok(!array_key_exists($key, $strings), $key . ' is removed from the language file');
    }
    ok(str_contains($page, 'class="lang-switch'), 'admin layout: language chooser in the footer');
    ok(str_contains($page, '<footer class="admin-footer">'), 'inside the admin footer');
    ok(str_contains(http_request('GET', '/en/', [], $jar)['body'], 'class="lang-switch'), 'public layout: still there');
    // it points at the same page in the other language
    ok(str_contains($page, 'value="/de/admin"'), 'the German option leads to the same page');
    same(1, substr_count($page, 'class="lang-switch'), 'only once per page');
});

test('HTTP: colour scheme: green by default, blue on choice, nothing else saved on a refusal', function (): void {
    [$jar] = http_admin_session('scheme-admin@example.org');
    db()->exec("DELETE FROM settings WHERE setting_key = 'color_scheme'");
    settings_all(true);
    $form = static function (array &$jar, array $extra = []): array {
        $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
        return ['_csrf' => http_csrf($page), 'action' => 'save', 'site_name' => site_name(), 'mail_from' => '', 'show_survey_list' => '1'] + $extra;
    };
    try {
        $home = http_request('GET', '/en/', [], $jar)['body'];
        ok(!str_contains($home, 'data-scheme') && str_contains($home, 'content="#0f8a5f"'), 'default: no attribute, green toolbar colour');
        ok(str_contains($home, '<link rel="icon" href="/assets/img/logo.svg"'), 'default: the favicon is the green logo');
        $page = http_request('GET', '/en/admin/settings', [], $jar)['body'];
        ok(preg_match('#id="scheme-green"[^>]* checked#', $page) === 1 && preg_match('#id="scheme-blue"[^>]* checked#', $page) !== 1, 'the form shows green selected');

        $r = http_request('POST', '/en/admin/settings', $form($jar, ['color_scheme' => 'blue']), $jar);
        same(303, $r['status'], 'saved');
        $home = http_request('GET', '/en/', [], $jar)['body'];
        ok(str_contains($home, '<html lang="en" data-scheme="blue">') && str_contains($home, 'content="#1a4596"'), 'blue: attribute and toolbar colour on the public page');
        ok(str_contains($home, 'src="/assets/img/logo-blue.svg"'), 'the default logo follows');
        ok(str_contains($home, '<link rel="icon" href="/assets/img/logo-blue.svg"'), 'and so does the favicon (it is the same SVG)');
        ok(str_contains(http_request('GET', '/en/admin', [], $jar)['body'], '<link rel="icon" href="/assets/img/logo-blue.svg"'), 'also on administration pages');
        $visitor = [];
        ok(str_contains(http_request('GET', '/en/', [], $visitor)['body'], 'data-scheme="blue"'), 'for visitors too');
        ok(str_contains(http_request('GET', '/en/admin', [], $jar)['body'], 'data-scheme="blue"'), 'and in the administration');
        ok(preg_match('#id="scheme-blue"[^>]* checked#', http_request('GET', '/en/admin/settings', [], $jar)['body']) === 1, 'the form shows blue selected');
        same(302, http_request('GET', '/site-logo', [], $visitor)['status'], 'no upload: /site-logo redirects');

        // an unknown value is refused and nothing else in the request is saved
        $r = http_request('POST', '/en/admin/settings', $form($jar, ['color_scheme' => 'purple', 'site_name' => 'Should Not Stick']), $jar);
        same(303, $r['status'], 'refused with a redirect');
        ok(str_contains((string) http_alert(http_request('GET', '/en/admin/settings', [], $jar)['body']), 'colour schemes'), 'with a message');
        settings_all(true);
        same('blue', color_scheme(), 'still blue');
        ok(site_name() !== 'Should Not Stick', 'and the site name was not saved either');
        // absent field: unchanged
        http_request('POST', '/en/admin/settings', $form($jar), $jar);
        settings_all(true);
        same('blue', color_scheme(), 'a request without the field leaves the scheme alone');
        // back to green
        http_request('POST', '/en/admin/settings', $form($jar, ['color_scheme' => 'green']), $jar);
        $home = http_request('GET', '/en/', [], $jar)['body'];
        ok(!str_contains($home, 'data-scheme') && str_contains($home, 'src="/assets/img/logo.svg"') && str_contains($home, '<link rel="icon" href="/assets/img/logo.svg"'), 'green again: no attribute, original logo and favicon');
    } finally {
        db()->exec("DELETE FROM settings WHERE setting_key = 'color_scheme'");
        settings_all(true);
    }
});

test('HTTP: admin search: members, surveys and pages/settings, grouped; for admins only; input is escaped', function (): void {
    [$jar] = http_admin_session('find-admin@example.org');
    $visitor = [];
    Members::create('zelda.finder@example.org', false, null, 'Zelda Finder');
    $survey = http_survey_create($jar, 'Zeppelin satisfaction', 'anonymous', true);
    $top = http_request('GET', '/en/admin', [], $jar)['body'];
    ok(str_contains($top, 'class="admin-search" method="get" action="/en/admin/search"'), 'the topbar search form leads to the shared search page');

    $q = static fn (string $term): string => http_request('GET', '/en/admin/search?q=' . rawurlencode($term), [], $jar)['body'];
    $page = $q('ze');
    ok(str_contains($page, 'id="search-members"') && str_contains($page, 'Zelda Finder'), 'members group, found by name');
    ok(str_contains($page, 'id="search-surveys"') && str_contains($page, 'Zeppelin satisfaction'), 'surveys group, found by title');
    ok(strpos($page, 'id="search-members"') < strpos($page, 'id="search-surveys"'), 'groups in a fixed order');
    ok(str_contains($q('zelda.finder@'), 'href="/en/admin/member?id='), 'a member is found by address, and links to the member page');
    ok(str_contains($q((string) $survey['slug']), 'href="/en/admin/survey-edit?id=' . $survey['id'] . '"'), 'a survey is found by slug and links to its edit page');

    $pages = $q('imprint');
    ok(str_contains($pages, 'id="search-pages"') && str_contains($pages, 'href="/en/admin/pages?page=imprint"'), 'a content page is found by name');
    ok(str_contains($q('logo'), 'href="/en/admin/settings"'), 'a setting is found by the name of what is on the page (logo)');
    ok(str_contains($q('password'), 'href="/en/password-change"'), 'change password is found');
    $de = http_request('GET', '/de/admin/search?q=impressum', [], $jar)['body'];
    ok(str_contains($de, 'href="/de/admin/pages?page=imprint"'), 'names are matched in the language of the page');

    ok(str_contains($q('qqqqqq-nothing'), 'Nothing found.'), 'nothing found says so');
    ok(str_contains($q(''), 'Enter a name'), 'an empty search explains itself');
    // LIKE wildcards are literal text, markup is escaped
    ok(str_contains($q('%'), 'Nothing found.') && str_contains($q('_'), 'Nothing found.'), '% and _ do not match everything');
    $xss = $q('<script>alert(1)</script>');
    ok(!str_contains($xss, '<script>alert(1)') && str_contains($xss, '&lt;script&gt;'), 'the search text is escaped');

    // many matches: the group shows a part, with the total and a way to the full member list
    for ($i = 1; $i <= 10; $i++) {
        Members::create('bulk' . $i . '@example.org', false, null, 'Bulk Person ' . $i);
    }
    $many = $q('bulk');
    same(8, preg_match_all('#href="/en/admin/member\?id=\d+"#', $many), 'at most eight members are listed');
    ok(str_contains($many, '(10)') && str_contains($many, 'href="/en/admin/members?q=bulk"'), 'the total, and a link to the whole list');

    // not for members without the admin flag
    http_person('find-plain@example.org', false);
    $plain = [];
    http_login($plain, 'find-plain@example.org');
    same(403, http_request('GET', '/en/admin/search?q=ze', [], $plain)['status'], 'a plain member is refused');
    same(302, http_request('GET', '/en/admin/search?q=ze', [], $visitor)['status'], 'a visitor is sent to sign in');
});

test('HTTP: a user who is not a member: signs in, is refused everywhere in the admin area, answers an identified survey as a user', function (): void {
    [$jar] = http_admin_session('basic-admin@example.org');
    $survey = http_survey_create($jar, 'For every account', 'identified', false);
    $sid = (int) $survey['id'];
    http_survey_question($jar, $sid, 'Your view?', true);
    http_survey_post($jar, $sid, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified']);
    $path = '/en/survey/' . $survey['slug'];
    $qid = (int) Questions::listForSurvey($sid)[0]['id'];

    $uid = Users::create('basic.user@example.org', 'Basic User', password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    same(null, Members::findByEmail('basic.user@example.org'), 'no member behind the account');
    $basic = [];
    $r = http_login($basic, 'basic.user@example.org');
    same([303, '/en/'], [$r['status'], http_location($r)], 'signs in, lands on the public home page (no dashboard)');
    foreach (['/en/admin', '/en/admin/members', '/en/admin/member-add', '/en/admin/surveys', '/en/admin/survey-add', '/en/admin/settings'] as $adminPath) {
        same(403, http_request('GET', $adminPath, [], $basic)['status'], 'refused: ' . $adminPath);
    }
    $page = http_request('GET', '/en/', [], $basic);
    $r = http_request('POST', '/en/admin/member-add', ['_csrf' => http_csrf($page['body']), 'email' => 'sneak2@example.org'], $basic);
    same([403, null], [$r['status'], Members::findByEmail('sneak2@example.org')], 'POST refused, nothing created');

    $page = http_request('GET', $path . '?start=1', [], $basic);
    ok(str_contains($page['body'], '<textarea'), 'sees the form of the identified survey');
    $csrf = http_csrf($page['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'From a plain account']], $basic);
    same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], 'answer accepted');
    $row = db()->query("SELECT member_id, user_id, anon_id FROM responses WHERE survey_id = $sid")->fetch();
    same([null, $uid, null], [$row['member_id'], $row['user_id'], $row['anon_id']], 'stored under the user, not a member');
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'Second']], $basic);
    ok(str_contains($r['body'], 'Already answered'), 'the second try gets the neutral message');
    same(1, Responses::count($sid), 'still one response');

    // an admin adds that address as a member: next request the same session has member rights, no link step
    $m = Members::create('basic.user@example.org', true, null);
    same(200, http_request('GET', '/en/admin/members', [], $basic)['status'], 'now an admin: the same session is let in');
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'Third']], $basic);
    ok(str_contains($r['body'], 'Already answered'), 'and the earlier answer still counts: no second answer as a member');
    same(1, Responses::count($sid), 'still one response');
    Members::setStatus($m, 'disabled');
    same(302, http_request('GET', '/en/admin/members', [], $basic)['status'], 'a disabled member is signed out on the next request');
});

test('HTTP: identified survey: a member answers once, the second try gets the neutral message', function (): void {
    [$jar] = http_admin_session('once-admin@example.org');
    $survey = http_survey_create($jar, 'Once only', 'identified', false);
    $sid = (int) $survey['id'];
    http_survey_question($jar, $sid, 'Your view?', true);
    http_survey_post($jar, $sid, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified']);
    $path = '/en/survey/' . $survey['slug'];
    $qid = (int) Questions::listForSurvey($sid)[0]['id'];

    $memberId = http_person('once-member@example.org', false);
    $member = [];
    http_login($member, 'once-member@example.org');
    $page = http_request('GET', $path . '?start=1', [], $member);
    ok(str_contains($page['body'], '<textarea'), 'first visit: the form');
    $csrf = http_csrf($page['body']);
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'First']], $member);
    same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], 'first answer accepted');
    ok(str_contains(http_request('GET', $path . '?thanks=1', [], $member)['body'], 'Thank you'), 'the thank-you page still works');

    $again = http_request('GET', $path . '?start=1', [], $member);
    same(200, $again['status'], 'second visit: a normal page, not an error');
    ok(str_contains($again['body'], 'Already answered') && !str_contains($again['body'], '<textarea'), 'neutral message, no form');
    $r = http_request('POST', $path, ['_csrf' => $csrf, '_end' => '1', 'q' => [$qid => 'Second']], $member);
    same(200, $r['status'], 'second POST: the same message, no error');
    ok(str_contains($r['body'], 'Already answered'), 'says so');
    same(400, http_request('POST', $path, ['q' => [$qid => 'Second']], $member)['status'], 'CSRF is checked first');
    same(1, Responses::count($sid), 'still one response');
    same(true, Responses::hasResponded($sid, 0, $memberId), 'stored for the member');

    // another member is not affected
    http_person('once-member2@example.org', false);
    $second = [];
    http_login($second, 'once-member2@example.org');
    $page2 = http_request('GET', $path . '?start=1', [], $second);
    ok(str_contains($page2['body'], '<textarea'), 'another member sees the form');
    same(303, http_request('POST', $path, ['_csrf' => http_csrf($page2['body']), '_end' => '1', 'q' => [$qid => 'Mine']], $second)['status'], 'and can answer');
    same(2, Responses::count($sid), 'two responses');
});

foreach (['answers', 'responses', 'question_translations', 'questions', 'survey_translations', 'surveys', 'audit_log', 'member_profiles', 'registration_tokens', 'login_attempts', 'users', 'members'] as $table) {
    db()->exec('DELETE FROM ' . $table);
}
@unlink($setupToken);
/** Add an option to a choice question through the "add option" form; returns the response. */
function http_option_add(array &$jar, int $id, int $questionId, string $label, string $key = '', string $query = ''): array
{
    return http_survey_post($jar, $id, ['action' => 'add_option', 'question_id' => (string) $questionId, '_end' => '1', 'new_label' => $label, 'new_key' => $key, 'new_position' => ''], $query);
}

/** Add a question at the end of the survey (the last page); returns the response. */
function http_page_question(array &$jar, int $id, int $pageId, string $prompt, string $type, bool $required = false): array
{
    return http_survey_post($jar, $id, ['action' => 'add_question', 'new_prompt' => $prompt, 'new_type' => $type, 'new_required' => $required ? '1' : '', '_end' => '1']);
}

test('HTTP: pages, question types and options: admin editing page by page, and the public form for every type', function (): void {
    [$jar] = http_admin_session('sv-types@example.org');
    $survey = http_survey_create($jar, 'Types', 'anonymous', false);
    $id = (int) $survey['id'];
    $path = '/en/admin/survey-edit?id=' . $id;
    $said = static fn (array $r, string $text): bool => $r['status'] === 303 && $r['alert'] === $text;
    $add = static fn (string $prompt, string $type, bool $req = false): array => http_page_question($jar, $id, 0, $prompt, $type, $req);

    $page = http_request('GET', $path, [], $jar)['body'];
    ok(str_contains($page, 'id="actions"') && str_contains($page, 'id="add-question-form"') && !str_contains($page, 'name="act" value="break_remove:'), 'the actions form and the add-question form; a survey with one page has no break to remove');
    ok(str_contains(http_request('GET', $path . '&tab=settings', [], $jar)['body'], 'id="survey-status"'), 'the survey settings are on the settings tab');
    ok(!str_contains($page, 'id="survey-status"'), 'and not on the questions tab');

    // questions of every type, each added at the end
    ok(http_survey_ok($add('Your name', 'text', true)), 'a text question');
    foreach ([['Your e-mail', 'email', true], ['Your age', 'integer', false], ['Do you agree?', 'single_choice', true], ['Which colours?', 'multiselect', false]] as [$prompt, $type, $req]) {
        $r = $add($prompt, $type, $req);
        ok(http_survey_ok($r) || $said($r, 'Saved. Add the options of the new question below.'), 'added: ' . $type);
        if (in_array($type, Questions::CHOICE_TYPES, true)) {
            ok(preg_match('/&edit=(\d+)#q-\1$/', (string) http_location($r)) === 1, 'a choice question: the redirect opens its options');
        }
    }
    [$qText, $qEmail, $qInt, $qSingle, $qMulti] = array_column(Questions::listForSurvey($id), 'id');
    same(['text', 'email', 'integer', 'single_choice', 'multiselect'], array_column(Questions::listForSurvey($id), 'type'), 'five questions in order of adding');
    same(1, count(SurveyPages::listForSurvey($id)), 'all on the one page');
    $r = $add('Bogus', 'checkbox');
    ok($said($r, 'Unknown question type.'), 'an unknown type is refused');
    same(5, Questions::count($id), 'and nothing was created');

    // a page break after the first question: the other four start page two
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_after:' . $qText]);
    ok($said($r, 'The page break has been added. You can name the new page below.'), 'a page break is added');
    $pages = SurveyPages::listForSurvey($id);
    same(2, count($pages), 'two pages');
    [$p1, $p2] = array_column($pages, 'id');
    same([$qText], array_column(Questions::listForSurvey($id, $p1), 'id'), 'page one has the first question');
    same([$qEmail, $qInt, $qSingle, $qMulti], array_column(Questions::listForSurvey($id, $p2), 'id'), 'page two has the others, in order');
    ok(str_contains((string) http_location($r), '&edit_page=' . $p2), 'the redirect opens the title form of the new page');
    $html = http_request('GET', $path . '&edit_page=' . $p2, [], $jar)['body'];
    ok(preg_match('/<details[^>]*\bopen\b/', $html) === 1 && str_contains($html, 'name="act" value="break_remove:' . $p2 . '"'), 'its title form is open and it has a remove-break button');
    $buttons = preg_match_all('/<button[^>]*name="act"/', $html);
    ok($buttons > 0 && $buttons === preg_match_all('/<button[^>]*form="actions"[^>]*name="act"/', $html), 'every list button (' . $buttons . ') belongs to the one small actions form');
    same(1, substr_count($html, 'id="actions"'), 'which exists once');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_after:' . $qMulti]);
    ok($said($r, 'A page break needs a question after it on the same page.'), 'no break after the last question of a page');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_after:999999']);
    ok(!http_survey_ok($r), 'nor after a question that does not exist');
    same(2, count(SurveyPages::listForSurvey($id)), 'no page was added by those');

    // the title and intro of a page: inline, one page per request
    $r = http_survey_post($jar, $id, ['action' => 'save_page', 'page_id' => (string) $p2, 'page_title' => 'About you', 'page_intro' => "Two lines\nof introduction", '_end' => '1']);
    ok(http_survey_ok($r), 'page title and intro saved');
    same(['en' => 'About you'], SurveyPages::find($p2, $id)['titles'], 'the title');
    same(['en' => "Two lines\nof introduction"], SurveyPages::find($p2, $id)['intros'], 'the intro');
    $r = http_survey_post($jar, $id, ['action' => 'save_page', 'page_id' => (string) $p2, 'page_title' => '', 'page_intro' => 'no title', '_end' => '1']);
    ok(!http_survey_ok($r), 'an intro needs a title');
    same('About you', SurveyPages::find($p2, $id)['titles']['en'], 'and nothing changed');
    $r = http_survey_post($jar, $id, ['action' => 'save_page', 'page_id' => (string) $p2, 'page_title' => 'x', 'page_intro' => '']);
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'the page form has the _end guard');
    $r = http_survey_post($jar, $id, ['action' => 'save_page', 'page_id' => '999999', 'page_title' => 'x', 'page_intro' => '', '_end' => '1']);
    ok($said($r, 'Unknown action.'), 'a page that is not the survey\'s: refused');
    $nav = http_request('GET', $path, [], $jar)['body'];
    ok(str_contains($nav, 'About you') && str_contains($nav, 'Page 1'), 'the list shows the pages');
    same(200, http_request('GET', $path . '&edit=999999&edit_page=abc&tab=zz', [], $jar)['status'], 'rubbish parameters are ignored');

    // one action changes one thing
    $before = json_encode(Questions::listForSurvey($id));
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $qText, 'q_prompt' => 'Your full name', 'q_required' => '1', '_end' => '1']);
    ok(http_survey_ok($r), 'one question saved');
    same('Your full name', Questions::find($qText, $id)['prompts']['en'], 'its text changed');
    same(json_decode($before, true)[1], Questions::listForSurvey($id)[1], 'the next question did not');
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $qText, 'q_prompt' => 'Your full name']);
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'the question form has the _end guard');
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => '999999', 'q_prompt' => 'x', '_end' => '1']);
    ok($said($r, 'Unknown action.'), 'a question that is not the survey\'s: refused');

    // options
    $optionsPath = $path . '&edit=' . $qSingle;
    $r = http_option_add($jar, $id, $qSingle, 'Yes');
    ok(http_survey_ok($r), 'an option is added');
    http_option_add($jar, $id, $qSingle, 'No', 'nope');
    same(['yes', 'nope'], array_column(QuestionOptions::listForQuestion($qSingle), 'key'), 'the key comes from the label, or is given');
    $r = http_option_add($jar, $id, $qSingle, 'Again', 'yes');
    ok($said($r, 'This question already has an option with that key.'), 'a key that is taken is refused');
    $r = http_option_add($jar, $id, $qSingle, 'Bad', 'Not Valid');
    ok($said($r, 'A key has lower case letters, digits, _ and - (at most 40 characters).'), 'and so is a key with the wrong characters');
    $r = http_survey_post($jar, $id, ['action' => 'add_option', 'question_id' => (string) $qSingle, 'new_label' => 'Lost']);
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'the options forms have the _end guard too');
    same(2, count(QuestionOptions::listForQuestion($qSingle)), 'two options after all that');
    $r = http_survey_post($jar, $id, ['action' => 'add_option', 'question_id' => (string) $qText, '_end' => '1', 'new_label' => 'On a text question']);
    ok($said($r, 'Unknown action.'), 'a text question has no options');
    foreach (['Red', 'Green', 'Blue'] as $label) {
        http_option_add($jar, $id, $qMulti, $label);
    }
    same(['red', 'green', 'blue'], array_column(QuestionOptions::listForQuestion($qMulti), 'key'), 'three colours');
    $yes = QuestionOptions::listForQuestion($qSingle)[0]['id'];
    $no = QuestionOptions::listForQuestion($qSingle)[1]['id'];
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_option', 'question_id' => (string) $qSingle, 'option_id' => (string) $yes, 'o_position' => '1', 'o_label' => 'Ja', '_end' => '1'], '&locale=de')), 'a German label saved (one option, one request)');
    http_survey_post($jar, $id, ['action' => 'save_option', 'question_id' => (string) $qSingle, 'option_id' => (string) $no, 'o_position' => '2', 'o_label' => 'Nein', '_end' => '1'], '&locale=de');
    same(['de' => 'Ja', 'en' => 'Yes'], QuestionOptions::listForQuestion($qSingle)[0]['labels'], 'per locale');
    $r = http_survey_post($jar, $id, ['action' => 'save_option', 'question_id' => (string) $qSingle, 'option_id' => (string) $yes, 'o_position' => '1', 'o_label' => 'Ja']);
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'the option row has the _end guard');
    $page = http_request('GET', $optionsPath, [], $jar)['body'];
    ok(str_contains($page, '<code>yes</code>') && str_contains($page, 'name="option_id" value="' . $yes . '"') && str_contains($page, 'name="act" value="delete_option:' . $qSingle . ':' . $yes . '"'), 'the open question shows its options and their buttons');
    ok(http_sentinel_is_last(http_form_slice($page, 'value="save_option"')), 'an option form ends with _end');
    same(2, substr_count($page, 'value="save_option"'), 'only the open question\'s options are rendered as forms');
    // the public form
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    ok(http_survey_ok($r), 'opened');
    $public = '/en/survey/' . $survey['slug'];
    $anon = [];
    $html = http_request('GET', $public . '?start=1', [], $anon)['body'];
    $token = http_form_token($html);
    ok(str_contains($html, '<h2 class="h4 survey-page-title" id="page-2-title">About you</h2>') && str_contains($html, 'of introduction'), 'a page with a title gets a heading and its intro');
    ok(substr_count($html, 'survey-page-title') === 1, 'the first page has no heading');
    ok(str_contains($html, 'name="q[' . $qEmail . ']"') && str_contains($html, 'type="email"'), 'an e-mail field');
    ok(str_contains($html, 'name="q[' . $qInt . ']"') && str_contains($html, 'inputmode="numeric"'), 'a number field');
    ok(substr_count($html, 'type="radio"') === 2 && str_contains($html, 'name="q[' . $qSingle . ']" value="yes"'), 'radio buttons');
    ok(substr_count($html, 'type="checkbox"') === 3 && str_contains($html, 'name="q[' . $qMulti . '][]" value="green"'), 'check boxes');
    ok(str_contains($html, '<fieldset') && str_contains($html, 'Which colours?'), 'a choice question is a fieldset with a legend');
    Surveys::saveTranslation($id, 'de', 'Typen', null);
    $de = http_request('GET', '/de/survey/' . $survey['slug'] . '?start=1', [], $anon)['body'];
    ok(str_contains($de, '>Ja<') && str_contains($de, '>Nein<'), 'the German form uses the German labels');
    ok(str_contains($de, '>Red<') && str_contains($de, 'Which colours?'), 'and falls back to the survey\'s language for what is not translated');

    $send = static fn (array $q) => http_request('POST', $public, ['_form' => $token, '_end' => '1', 'q' => $q], $anon);
    $good = [$qText => 'Ann', $qEmail => 'ann@example.org', $qInt => '42', $qSingle => 'yes', $qMulti => ['blue', 'red']];
    foreach ([
        'bad e-mail' => [[$qEmail => 'nope'] + $good, 'Please enter a valid e-mail address.', 'nope'],
        'bad number' => [[$qInt => '4.5'] + $good, 'Please enter a whole number.', '4.5'],
        'bad choice' => [[$qSingle => 'maybe'] + $good, 'Please choose one of the options offered.', ''],
        'bad multi' => [[$qMulti => ['red', 'purple']] + $good, 'Please choose one of the options offered.', ''],
        'missing single' => [[$qSingle => ''] + $good, 'Please answer all required questions.', ''],
        'missing email' => [[$qEmail => ''] + $good, 'Please answer all required questions.', ''],
    ] as $name => [$answers, $message, $typed]) {
        $r = $send($answers);
        same(422, $r['status'], $name . ': refused');
        ok(str_contains($r['body'], $message), $name . ': the message');
        ok($typed === '' || str_contains($r['body'], 'value="' . $typed . '"'), $name . ': what was typed is shown again');
    }
    same(0, Responses::count($id), 'nothing stored by those');
    $r = $send([$qEmail => 'bad', $qInt => 'bad'] + $good);
    ok(str_contains($r['body'], 'Please enter a valid e-mail address.') && str_contains($r['body'], 'Please enter a whole number.'), 'every wrong field has its own message');
    $r = $send([$qEmail => 'bad'] + $good);
    ok(str_contains($r['body'], 'value="blue" checked') && str_contains($r['body'], 'value="red" checked') && !str_contains($r['body'], 'value="green" checked') && str_contains($r['body'], 'value="yes" checked'), 'chosen boxes and buttons stay chosen');
    $r = $send($good);
    same([303, $public . '?thanks=1'], [$r['status'], http_location($r)], 'a complete answer is accepted');
    $row = db()->query('SELECT id FROM responses WHERE survey_id = ' . $id)->fetch();
    $stored = Responses::find((int) $row['id'])['answers'];
    same([$qText => 'Ann', $qEmail => 'ann@example.org', $qInt => '42', $qSingle => 'yes', $qMulti => '["red","blue"]'], $stored, 'stored: text, address, number, key, and the keys in the order of the options');
    $r = $send([$qEmail => 'b@example.org', $qSingle => 'nope', $qText => 'Bob', $qInt => '']);
    same(303, $r['status'], 'optional questions can stay empty');
    same(2, Responses::count($id), 'two responses');

    // chosen options and answered questions are protected
    $r = http_survey_post($jar, $id, ['action' => 'delete_option', 'question_id' => (string) $qSingle, 'option_id' => (string) $yes]);
    ok($said($r, 'This option has been chosen in an answer (or does not exist) and cannot be deleted.'), 'a chosen option is refused');
    $open = QuestionOptions::listForQuestion($qMulti);
    $green = $open[1]['id'];
    $r = http_survey_post($jar, $id, ['action' => 'delete_option', 'question_id' => (string) $qMulti, 'option_id' => (string) $green]);
    ok($said($r, 'The option has been deleted.'), 'an option nobody chose is deleted');
    $r = http_survey_post($jar, $id, ['action' => 'delete_option', 'question_id' => (string) $qMulti, 'option_id' => (string) $yes]);
    ok($said($r, 'This option has been chosen in an answer (or does not exist) and cannot be deleted.'), 'an option of another question is not found');
    $edit = http_request('GET', $optionsPath, [], $jar)['body'];
    ok(!str_contains($edit, 'value="delete_option:' . $qSingle . ':' . $yes . '"') && str_contains($edit, 'cannot be deleted'), 'the page offers no delete button for a chosen option');
    $r = http_survey_post($jar, $id, ['action' => 'delete_question', 'question_id' => (string) $qSingle]);
    ok(!http_survey_ok($r), 'a question with answers still cannot be deleted');
    // page breaks of a survey that has answers: removing and adding them moves questions, it does not touch the wording
    $meaning = static function () use ($id): string {
        $rows = array_map(fn (array $q): array => [$q['id'], $q['prompts'], $q['required'], $q['options'], $q['answer_count']], Questions::listForSurvey($id));
        usort($rows, fn (array $x, array $y): int => $x[0] <=> $y[0]);
        return json_encode($rows);
    };
    $answeredBefore = $meaning();
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_remove:' . $p2]);
    ok($said($r, 'The page break has been removed; the questions joined the page above.'), 'a page break can be removed while answers exist');
    same(1, count(SurveyPages::listForSurvey($id)), 'one page again');
    same([$qText, $qEmail, $qInt, $qSingle, $qMulti], array_column(Questions::listForSurvey($id, $p1), 'id'), 'all questions are on it, in order');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_remove:' . $p1]);
    ok($said($r, 'The first page has no page break to remove.'), 'the first page has no break');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_after:' . $qInt]);
    ok($said($r, 'The page break has been added. You can name the new page below.'), 'a break can be added again, also after answered questions');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'move_up:' . $qSingle]);
    ok($said($r, 'The question has been moved.'), 'an answered question moves');
    same($answeredBefore, $meaning(), 'moving and breaking changed no wording, required flag, option or answer');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'delete_question:' . $qSingle]);
    ok(!http_survey_ok($r), 'an answered question is still not deleted (also through the list button)');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'nonsense:1']);
    ok($said($r, 'Unknown action.'), 'an unknown list action is refused');
    // after the first answer the type of an existing question cannot change (the form shows it, it does not post it)
    $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $qInt, '_end' => '1', 'q_prompt' => 'Your age', 'type' => 'text']);
    same('integer', Questions::find($qInt, $id)['type'], 'a type is not changed by a post');
});

/** The most fields (named inputs, text areas, selects) any single form of the page has. */
function http_max_form_fields(string $html): int
{
    $max = 0;
    foreach (preg_split('#</form>#', $html) as $chunk) {
        $start = strrpos($chunk, '<form');
        if ($start === false) {
            continue;
        }
        $max = max($max, preg_match_all('/<(?:input|textarea|select)\b[^>]*\bname="/', substr($chunk, $start)));
    }
    return $max;
}

test('HTTP: a survey of 400 questions: the list is one cheap page, every action is a small request, also on a server limited to 100 variables', function (): void {
    [$jar] = http_admin_session('sv-many@example.org');
    $survey = http_survey_create($jar, 'Many', 'anonymous', false);
    $id = (int) $survey['id'];
    $pages = [SurveyPages::firstId($id)];
    for ($i = 2; $i <= 20; $i++) {
        $pages[] = SurveyPages::create($id, $i);
    }
    $country = 0;
    foreach ($pages as $n => $pageId) {
        for ($i = 1; $i <= 20; $i++) { // 20 pages of 20: 400 questions, 1200 fields in the old single form
            $type = $n === 0 && $i === 1 ? 'single_choice' : 'text';
            $q = Questions::create($id, $i, false, $type, $pageId);
            Questions::savePrompt($q, 'en', 'Question ' . ($n + 1) . '.' . $i);
            if ($type === 'single_choice') {
                $country = $q;
            }
        }
    }
    for ($i = 1; $i <= 168; $i++) { // a long option list, like a list of countries
        QuestionOptions::saveLabel((int) QuestionOptions::add($country, 'c' . $i, $i), 'en', 'Country ' . $i);
    }
    same(400, Questions::count($id), '400 questions');
    $path = '/en/admin/survey-edit?id=' . $id;
    $list = http_request('GET', $path, [], $jar);
    same(200, $list['status'], 'the list renders');
    same(400, substr_count($list['body'], '<li class="list-group-item" id="q-'), 'with every question, on one page');
    ok(http_max_form_fields($list['body']) <= 8, 'the largest form of the list has ' . http_max_form_fields($list['body']) . ' fields (at most 8)');
    $open = http_request('GET', $path . '&edit=' . $country, [], $jar)['body'];
    same(168, substr_count($open, 'value="save_option"'), 'the open question shows 168 option rows');
    ok(http_max_form_fields($open) <= 8, 'and each of them is a form of at most ' . http_max_form_fields($open) . ' fields');
    ok(http_sentinel_is_last(http_form_slice($open, 'value="save_option"')), 'ending with _end');

    // a server that accepts at most 100 variables per request: every action works
    $port = http_free_port();
    $process = http_start($port, ['max_input_vars' => '100', 'display_errors' => '0']);
    $normal = $GLOBALS['ss_http']['port'];
    $GLOBALS['ss_http']['port'] = $port;
    try {
        $all = fn (): array => array_column(Questions::listForSurvey($id), 'id');
        $ids = $all();
        same(200, http_request('GET', $path, [], $jar)['status'], 'the list renders there too');
        $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_after:' . $ids[5]]);
        ok(http_survey_ok($r), 'a page break is added');
        same(21, count(SurveyPages::listForSurvey($id)), 'a 21st page');
        same($ids, $all(), 'the order of the questions did not change');
        $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'move_down:' . $ids[0]]);
        ok(http_survey_ok($r), 'a question moves down');
        same($ids[1], $all()[0], 'and it did');
        $r = http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $ids[2], 'q_prompt' => 'Renamed', '_end' => '1']);
        ok(http_survey_ok($r), 'one question is saved');
        same('Renamed', Questions::find($ids[2], $id)['prompts']['en'], 'and stored');
        $first = QuestionOptions::listForQuestion($country)[0]['id'];
        $r = http_survey_post($jar, $id, ['action' => 'save_option', 'question_id' => (string) $country, 'option_id' => (string) $first, 'o_position' => '1', 'o_label' => 'Renamed country', '_end' => '1']);
        ok(http_survey_ok($r), 'one option is saved');
        same('Renamed country', QuestionOptions::listForQuestion($country)[0]['labels']['en'], 'and stored');
        $r = http_option_add($jar, $id, $country, 'One more');
        ok(http_survey_ok($r), 'an option is added');
        same(169, count(QuestionOptions::listForQuestion($country)), 'to the 168');
        $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_remove:' . SurveyPages::listForSurvey($id)[1]['id']]);
        ok(http_survey_ok($r), 'a page break is removed');
        same(20, count(SurveyPages::listForSurvey($id)), 'back to 20 pages');
        same(400, Questions::count($id), 'no question was lost');
    } finally {
        $GLOBALS['ss_http']['port'] = $normal;
        proc_terminate($process);
    }
    Surveys::deleteWithoutResponses($id);
});
test('HTTP: answered questions are locked in the admin (prompt, required, option labels), also against a direct POST; the rest stays editable', function (): void {
    [$jar] = http_admin_session('sv-lock@example.org');
    $survey = http_survey_create($jar, 'Locking', 'anonymous', false);
    $id = (int) $survey['id'];
    $path = '/en/admin/survey-edit?id=' . $id;
    $said = static fn (array $r, string $text): bool => $r['status'] === 303 && $r['alert'] === $text;
    $lockedQuestion = 'This question already has answers: its wording and required setting can no longer be changed. Nothing was saved.';
    $lockedOptions = 'This question already has answers: the option labels can no longer be changed. Nothing was saved.';

    ok(http_survey_ok(http_page_question($jar, $id, 0, 'Free question', 'text', true)), 'an unanswered question');
    ok($said(http_page_question($jar, $id, 0, 'Answered question', 'single_choice', true), 'Saved. Add the options of the new question below.'), 'a question that will be answered');
    ok(http_survey_ok(http_page_question($jar, $id, 0, 'Answered text', 'text', false)), 'another one');
    [$free, $answered, $answeredText] = array_column(Questions::listForSurvey($id), 'id');
    http_option_add($jar, $id, $answered, 'Yes', 'yes');
    http_option_add($jar, $id, $answered, 'No', 'no');
    [$oYes, $oNo] = array_column(QuestionOptions::listForQuestion($answered), 'id');
    ok(http_survey_ok(http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous'])), 'survey opened');
    $saveQuestion = fn (int $q, string $prompt, bool $required, string $query = ''): array => http_survey_post($jar, $id, ['action' => 'save_question', 'question_id' => (string) $q, 'q_prompt' => $prompt, 'q_required' => $required ? '1' : '', '_end' => '1'], $query);
    $saveOption = fn (int $o, string $label, string $position, string $query = ''): array => http_survey_post($jar, $id, ['action' => 'save_option', 'question_id' => (string) $answered, 'option_id' => (string) $o, 'o_position' => $position, 'o_label' => $label, '_end' => '1'], $query);

    // before any answer: prompt, required and labels are editable, and the page shows normal fields
    $html = http_request('GET', $path . '&edit=' . $answered, [], $jar)['body'];
    ok(!str_contains($html, 'readonly'), 'no answers: no read-only field on the page');
    ok(http_survey_ok($saveQuestion($answered, 'Answered question, reworded', true)), 'an unanswered survey: the prompt can be reworded');
    ok(http_survey_ok($saveQuestion($answered, 'Answered question', true)), 'and back');
    ok(http_survey_ok($saveOption($oNo, 'Nope', '2')), 'a label can be changed before there are answers');
    ok(http_survey_ok($saveOption($oNo, 'No', '2')), 'and changed back');

    // an answer arrives
    $rid = Responses::submit($id, null, null, 'en', [$answered => 'yes', $answeredText => 'text']);
    ok($rid !== null, 'a response with answers to two of the questions');
    $state = fn (): string => json_encode([Questions::listForSurvey($id), SurveyPages::listForSurvey($id)]);
    $before = $state();

    // the page now shows the lock
    $html = http_request('GET', $path . '&edit=' . $answered, [], $jar)['body'];
    $form = http_form_slice($html, 'id="question-form-' . $answered . '"');
    ok(preg_match('/name="q_prompt"[^>]*\breadonly\b/', $form) === 1, 'the prompt of the answered question is read-only');
    ok(preg_match('/<input[^>]*type="checkbox"[^>]*\bdisabled\b/', $form) === 1 && str_contains($form, 'name="q_required" value="1"'), 'required: a disabled box and a hidden field with the stored value');
    ok(str_contains($form, 'wording and required setting are locked'), 'and the reason is explained');
    ok(!str_contains(http_form_slice(http_request('GET', $path . '&edit=' . $free, [], $jar)['body'], 'id="question-form-' . $free . '"'), 'readonly'), 'an unanswered question is not read-only');
    $optionForm = http_form_slice($html, 'name="option_id" value="' . $oYes . '"');
    ok(preg_match('/name="o_label"[^>]*\breadonly\b/', $optionForm) === 1 && preg_match('/name="o_label"[^>]*\breadonly\b/', http_form_slice($html, 'name="option_id" value="' . $oNo . '"')) === 1, 'all option labels are read-only (also the one nobody chose)');
    ok(str_contains($html, 'existing option labels are locked') && !preg_match('/name="o_position"[^>]*readonly/', $optionForm) && str_contains($html, 'name="new_label"'), 'with a note; position and "new option" stay active');

    // the unchanged form, exactly as the browser posts it, is accepted
    $fields = http_form_fields($form);
    $fields['q_prompt'] = 'Answered question';
    ok(http_survey_ok(http_survey_post($jar, $id, $fields)), 'the form as rendered (read-only value, hidden required) can be saved');
    same($before, $state(), 'and changes nothing');
    ok(http_survey_ok($saveOption($oYes, 'Yes', '1')), 'so can an option row as rendered');
    same($before, $state(), 'also without changes');

    // blocked: every kind of change, direct POST, nothing saved (same refusal as deleting an answered question)
    foreach (['prompt' => $saveQuestion($answered, 'Answered question?', true), 'prompt of a text question' => $saveQuestion($answeredText, 'Changed', false),
        'required switched off' => $saveQuestion($answered, 'Answered question', false), 'required switched on' => $saveQuestion($answeredText, 'Answered text', true)] as $what => $r) {
        ok($said($r, $lockedQuestion), 'blocked: ' . $what . ' (' . (string) $r['alert'] . ')');
        same($before, $state(), 'and nothing changed: ' . $what);
    }
    $r = $saveQuestion($answered, '', true);
    ok(!http_survey_ok($r), 'blocked: an emptied prompt (the form validation refuses it before the lock is reached)');
    same($before, $state(), 'and nothing changed');
    $de = http_request('POST', '/de/admin/survey-edit?id=' . $id . '&locale=de', ['_csrf' => http_csrf(http_request('GET', '/de/admin/survey-edit?id=' . $id . '&locale=de', [], $jar)['body']), 'action' => 'save_question', 'question_id' => (string) $answered, 'q_prompt' => 'Neue Frage', 'q_required' => '1', '_end' => '1'], $jar);
    same(303, $de['status'], 'a German prompt for an answered question: redirected');
    same('Diese Frage hat bereits Antworten: Wortlaut und Pflichtangabe können nicht mehr geändert werden. Es wurde nichts gespeichert.', http_alert(http_request('GET', '/de/admin/survey-edit?id=' . $id . '&locale=de', [], $jar)['body']), 'the refusal is in German on the German page');
    same($before, $state(), 'and no language was added');

    // options: labels refused
    foreach ([[$oNo, 'Nope'], [$oYes, 'Yes!']] as $i => [$option, $label]) {
        $r = $saveOption($option, $label, '1');
        ok($said($r, $lockedOptions), 'blocked: option label change #' . $i . ' (' . (string) $r['alert'] . ')');
    }
    $r = $saveOption($oYes, 'Ja', '1', '&locale=de');
    ok($said($r, $lockedOptions), 'blocked: a label in a new language');
    ok(!http_survey_ok($saveOption($oNo, '', '2')), 'blocked: an emptied label (refused by the form validation first)');
    same($before, $state(), 'no label changed and none was added');

    // allowed: position of a question and of an option, a new option, the page title and intro
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'move_up:' . $answered]);
    ok(http_survey_ok($r), 'position of an answered question: moved');
    same([$answered, $free, $answeredText], array_column(Questions::listForSurvey($id), 'id'), 'and it is first now');
    $r = http_survey_post($jar, $id, ['action' => 'move_question', 'question_id' => (string) $answered, 'to' => '3']);
    ok(http_survey_ok($r), '... and moved to a place by number');
    same($answered, array_column(Questions::listForSurvey($id), 'id')[2], 'third');
    ok(http_survey_ok($saveOption($oYes, 'Yes', '5')), 'position of an option of an answered question: saved');
    same(5, array_column(QuestionOptions::listForQuestion($answered), 'position', 'id')[$oYes], 'and changed');
    $r = http_option_add($jar, $id, $answered, 'Maybe', 'maybe');
    ok(http_survey_ok($r), 'a new option on an answered question: saved');
    same(['no', 'yes', 'maybe'], array_column(QuestionOptions::listForQuestion($answered), 'key'), 'it is there');
    same('Maybe', array_column(QuestionOptions::listForQuestion($answered), 'labels', 'key')['maybe']['en'] ?? null, 'with its label');
    $pageId = SurveyPages::firstId($id);
    $r = http_survey_post($jar, $id, ['action' => 'save_page', 'page_id' => (string) $pageId, 'page_title' => 'Renamed page', 'page_intro' => 'New intro', '_end' => '1']);
    ok(http_survey_ok($r), 'page title and intro are still editable');
    same('Renamed page', SurveyPages::find($pageId, $id)['titles']['en'], 'and changed');
    foreach ([['list_action', ['act' => 'delete_question:' . $answered]], ['delete_question', ['question_id' => (string) $answered]]] as [$action, $extra]) {
        $r = http_survey_post($jar, $id, ['action' => $action] + $extra);
        ok($said($r, 'This question already has answers (or does not exist) and cannot be deleted.'), 'for comparison: deleting an answered question is refused the same way (' . $action . ')');
    }
    same('Answered question', Questions::find($answered, $id)['prompts']['en'], 'the wording is as it was');
    same([true, true], [Questions::find($answered, $id)['required'], Questions::find($free, $id)['required']], 'the required flags too');

    // the unanswered question next to it is fully editable
    ok(http_survey_ok($saveQuestion($free, 'Free, reworded', false)), 'an unanswered question: prompt and required');
    same([false, 'Free, reworded'], [Questions::find($free, $id)['required'], Questions::find($free, $id)['prompts']['en']], 'both changed');
    db()->exec('DELETE FROM responses');
    ok(http_survey_ok($saveQuestion($answered, 'Now editable', true)), 'once the answers are gone the question can be edited again');
});
test('HTTP: the public survey falls back per text to the survey language: an option added after answers has only the default-language label', function (): void {
    [$jar] = http_admin_session('sv-fallback@example.org');
    $survey = http_survey_create($jar, 'Fallback', 'anonymous', false);
    $id = (int) $survey['id'];
    $q = Questions::create($id, 1, false, 'single_choice');
    Questions::savePrompt($q, 'en', 'Pick one');
    Questions::savePrompt($q, 'de', 'Wähle eins');
    $old = QuestionOptions::add($q, 'old', 1);
    QuestionOptions::saveLabel($old, 'en', 'Old option');
    QuestionOptions::saveLabel($old, 'de', 'Alte Option');
    Surveys::saveTranslation($id, 'de', 'Rückfall', null);
    Surveys::setStatus($id, 'open');
    ok(Responses::submit($id, null, null, 'en', [$q => 'old']) !== null, 'an answer exists, so the labels are locked');
    $new = QuestionOptions::add($q, 'late', 2);
    QuestionOptions::saveLabel($new, 'en', 'Late option');
    throws(AnswersLockedException::class, fn () => QuestionOptions::saveLabel($new, 'de', 'Späte Option'), 'and it cannot get a German label any more');
    $de = http_request('GET', '/de/survey/' . $survey['slug'] . '?start=1', [])['body'];
    ok(str_contains($de, 'Wähle eins') && str_contains($de, '>Alte Option</label>'), 'German page: translated texts are shown in German');
    ok(str_contains($de, '>Late option</label>'), 'German page: the option without a German label shows the English one, not a blank');
    ok(!str_contains($de, '></label>') && !str_contains($de, '>late</label>'), 'no empty label, no raw key');
    $partial = 'Einige Texte auf dieser Seite gibt es nicht in Ihrer Sprache; sie werden auf English angezeigt.';
    ok(str_contains($de, $partial), 'German page: a notice says some texts are shown in English');
    ok(!str_contains($de, 'Diese Umfrage gibt es nicht in Ihrer Sprache'), 'and it is not the whole-survey notice');
    $en = http_request('GET', '/en/survey/' . $survey['slug'] . '?start=1', [])['body'];
    ok(str_contains($en, '>Late option</label>') && str_contains($en, '>Old option</label>'), 'English page: both in English');
    ok(!str_contains($en, 'Some texts on this page'), 'English page (the survey own language): no notice');

    // an ordinary page, everything translated: no notice
    $whole = http_survey_create($jar, 'Whole', 'anonymous', false);
    $wid = (int) $whole['id'];
    $wq = Questions::create($wid, 1, false, 'single_choice');
    Questions::savePrompt($wq, 'en', 'Pick');
    Questions::savePrompt($wq, 'de', 'Waehle');
    $wo = QuestionOptions::add($wq, 'x', 1);
    QuestionOptions::saveLabel($wo, 'en', 'Ex');
    QuestionOptions::saveLabel($wo, 'de', 'Ix');
    SurveyPages::saveTranslation(SurveyPages::firstId($wid), 'en', 'Part', null);
    SurveyPages::saveTranslation(SurveyPages::firstId($wid), 'de', 'Teil', null);
    Surveys::saveTranslation($wid, 'de', 'Ganz', null);
    Surveys::setStatus($wid, 'open');
    $wde = http_request('GET', '/de/survey/' . $whole['slug'] . '?start=1', [])['body'];
    ok(str_contains($wde, '>Ix</label>') && !str_contains($wde, 'nicht in Ihrer Sprache'), 'German page, all texts in German: no notice at all');
    // a survey with no German translation: only the whole-survey notice, not both
    $none = http_survey_create($jar, 'None', 'anonymous', false);
    $nq = Questions::create((int) $none['id'], 1, false, 'text');
    Questions::savePrompt($nq, 'en', 'Only English');
    Surveys::setStatus((int) $none['id'], 'open');
    $nde = http_request('GET', '/de/survey/' . $none['slug'] . '?start=1', [])['body'];
    ok(str_contains($nde, 'Diese Umfrage gibt es nicht in Ihrer Sprache') && !str_contains($nde, 'Einige Texte auf dieser Seite'), 'no German translation at all: the whole-survey notice only');
    Surveys::deleteWithoutResponses($wid);
    Surveys::deleteWithoutResponses((int) $none['id']);
    Surveys::deleteWithoutResponses($id);
    db()->exec('DELETE FROM responses');
    Surveys::deleteWithoutResponses($id);
});

test('HTTP: survey edit tabs; invited-only surveys: participants, new members by a creator, names, access', function (): void {
    // a survey creator without admin rights
    $creatorId = Members::create('inv-creator@example.org', false, null, 'Cleo Creator', true);
    test_account_for($creatorId, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $jar = [];
    http_login($jar, 'inv-creator@example.org');
    $survey = http_survey_create($jar, 'Invited survey', 'identified', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'How are you?', false);

    // two tabs
    $questionsTab = http_request('GET', '/en/admin/survey-edit?id=' . $id, [], $jar)['body'];
    ok(str_contains($questionsTab, 'aria-current="page">Questions '), 'the question editor is the default tab');
    ok(str_contains($questionsTab, '<span class="badge text-bg-secondary">1</span></a>'), 'the tab shows the number of questions');
    ok(str_contains($questionsTab, 'id="actions"') && !str_contains($questionsTab, 'name="answer_mode"'), 'questions tab: questions, no settings');
    $settingsTab = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    ok(str_contains($settingsTab, 'aria-current="page">Settings</a>'), 'settings tab');
    ok(str_contains($settingsTab, 'name="answer_mode"') && str_contains($settingsTab, 'name="invited_only"') && !str_contains($settingsTab, 'id="actions"'), 'settings tab: settings, no questions');
    ok(str_contains($settingsTab, 'id="participants"'), 'participants card for an identified survey');

    // invited-only needs "identified"
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'anonymous', 'invited_only' => '1'], '&tab=settings');
    same('"Only invited members" needs the answer mode "Identified".', $r['alert'], 'refused for an anonymous survey');
    same([303, '/en/admin/survey-edit?id=' . $id . '&tab=settings'], [$r['status'], http_location($r)], 'back to the settings tab');
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified', 'invited_only' => '1'], '&tab=settings');
    ok(http_survey_ok($r), 'invited-only switched on, survey opened');
    same(true, Surveys::find($id)['invited_only'], 'stored');

    // a new member, added and invited by the creator
    $r = http_survey_post($jar, $id, ['action' => 'add_member', 'name' => 'Nina New', 'email' => 'Inv-New@Example.org'], '&tab=settings');
    same('The member has been added and invited.', $r['alert'], 'added and invited');
    $nina = Members::findByEmail('inv-new@example.org');
    same([false, false, $creatorId, 'Nina New'], [$nina['is_admin'], $nina['create_surveys_allowed'], $nina['created_by'], $nina['display_name']], 'no rights, created by the creator');
    $r = http_survey_post($jar, $id, ['action' => 'add_member', 'name' => 'Nina Again', 'email' => 'inv-new@example.org'], '&tab=settings');
    same('This address is already a member and has been invited.', $r['alert'], 'an existing address is not added twice');
    same('Nina New', Members::findByEmail('inv-new@example.org')['display_name'], 'and its name is not changed that way');

    // an existing member, found by search and invited
    $otto = http_person('inv-other@example.org', false);
    Members::setDisplayName($otto, 'Otto Other');
    $found = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings&q=Otto', [], $jar)['body'];
    ok(str_contains($found, 'Otto Other') && str_contains($found, 'value="' . $otto . '"'), 'member search finds Otto');
    $r = http_survey_post($jar, $id, ['action' => 'invite_member', 'member_id' => (string) $otto], '&tab=settings');
    same('The member has been invited.', $r['alert'], 'invited');
    same([(int) $nina['id'], $otto], array_values(array_intersect(SurveyInvitations::memberIds($id), [(int) $nina['id'], $otto])), 'both on the list');

    // names: the creator may rename whom they added, not other members
    $r = http_survey_post($jar, $id, ['action' => 'rename_member', 'member_id' => (string) $nina['id'], 'name' => 'Nina Newname'], '&tab=settings');
    ok(http_survey_ok($r), 'own member renamed');
    same('Nina Newname', Members::findById((int) $nina['id'])['display_name'], 'stored');
    $r = http_survey_post($jar, $id, ['action' => 'rename_member', 'member_id' => (string) $otto, 'name' => 'Hacked'], '&tab=settings');
    same('You can only change the names of members you added yourself.', $r['alert'], 'other member: refused');
    same('Otto Other', Members::findById($otto)['display_name'], 'unchanged');
    $list = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    ok(str_contains($list, 'name="member_id" value="' . $nina['id'] . '">') && substr_count($list, 'value="rename_member"') === 1, 'only the own member has a rename form');

    // access: not invited -> 403, invited -> the form
    $link = '/en/survey/' . $survey['slug'];
    $basicJar = [];
    Users::create('inv-basic@example.org', 'Basic User', password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    http_login($basicJar, 'inv-basic@example.org');
    $r = http_request('GET', $link, [], $basicJar);
    same(403, $r['status'], 'a signed-in user who is not a member: 403');
    ok(str_contains($r['body'], 'Only for invited participants'), 'with the not-invited message');
    ok(!str_contains($r['body'], 'How are you?'), 'no questions shown');
    $form = ['_csrf' => http_csrf($r['body']), '_end' => '1'];
    same(403, http_request('POST', $link, $form, $basicJar)['status'], 'POST refused too');
    same(0, Responses::count($id), 'nothing stored');

    $ottoJar = [];
    http_login($ottoJar, 'inv-other@example.org');
    $r = http_request('GET', $link . '?start=1', [], $ottoJar);
    same(200, $r['status'], 'an invited member gets the survey');
    ok(str_contains($r['body'], 'How are you?'), 'with the questions');

    $r = http_survey_post($jar, $id, ['action' => 'uninvite_member', 'member_id' => (string) $otto], '&tab=settings');
    same('The member has been removed from the participants.', $r['alert'], 'removed');
    same(403, http_request('GET', $link, [], $ottoJar)['status'], 'removed: no access any more');

    // invited-only off: every signed-in user again
    $offForm = ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'identified'];
    http_survey_post($jar, $id, $offForm, '&tab=settings');
    same(true, Surveys::find($id)['invited_only'], 'switching off asks first (the list is not empty)');
    http_survey_post($jar, $id, $offForm + ['confirm_clear' => '1', 'confirm_count' => (string) count(SurveyInvitations::memberIds($id))], '&tab=settings');
    same(false, Surveys::find($id)['invited_only'], 'switched off');
    same(200, http_request('GET', $link, [], $basicJar)['status'], 'off: a signed-in user gets the survey');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: the removed bulk actions and the old ?page=/?question= parameters degrade harmlessly', function (): void {
    [$jar] = http_admin_session('sv-old@example.org');
    $survey = http_survey_create($jar, 'Old links', 'anonymous', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'First', true);
    http_survey_question($jar, $id, 'Second', false);
    [$q1, $q2] = array_column(Questions::listForSurvey($id), 'id');
    $pageId = SurveyPages::firstId($id);
    $snapshot = json_encode([Questions::listForSurvey($id), SurveyPages::listForSurvey($id)]);
    $path = '/en/admin/survey-edit?id=' . $id;
    // old links: the plain questions tab, no form open, no error
    foreach (['&page=' . $pageId, '&question=' . $q1, '&page=' . $pageId . '&question=' . $q1 . '&locale=de', '&page=999999&question=abc'] as $query) {
        $r = http_request('GET', $path . $query, [], $jar);
        same(200, $r['status'], 'old parameters: a normal page (' . $query . ')');
        ok(str_contains($r['body'], 'aria-current="page"') && str_contains($r['body'], 'id="actions"') && !str_contains($r['body'], 'id="question-form-') && http_alert($r['body']) === null, 'the questions tab, nothing open, no message (' . $query . ')');
    }
    // the removed actions: refused with the usual redirect and message, nothing changes
    foreach ([
        ['save_questions', ['page_id' => (string) $pageId, '_end' => '1', 'q_position' => [$q1 => '9'], 'q_prompt' => [$q1 => 'Changed'], 'new_prompt' => 'Sneaky']],
        ['save_options', ['question_id' => (string) $q1, '_end' => '1', 'new_label' => 'x']],
        ['add_page', ['new_page_title' => 'x', 'new_page_position' => '']],
        ['delete_page', ['page_id' => (string) $pageId]],
    ] as [$action, $form]) {
        $r = http_survey_post($jar, $id, ['action' => $action] + $form, '&page=' . $pageId);
        ok($r['status'] === 303 && $r['alert'] === 'Unknown action.', 'removed action refused: ' . $action);
        same($snapshot, json_encode([Questions::listForSurvey($id), SurveyPages::listForSurvey($id)]), 'and nothing changed: ' . $action);
    }
    Surveys::deleteWithoutResponses($id);
});

test('HTTP: participant actions: refusals, who ends up on the list, other surveys, where the forms post to', function (): void {
    $creatorId = Members::create('inv2-creator@example.org', false, null, 'Cora Creator', true);
    test_account_for($creatorId, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $jar = [];
    http_login($jar, 'inv2-creator@example.org');
    $survey = http_survey_create($jar, 'Invited two', 'identified', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'Any question', false);
    $other = http_survey_create($jar, 'Invited other', 'identified', false);
    $otherId = (int) $other['id'];
    $notOnList = 'This member is not on the list.';

    // the checkbox means "1" and nothing else
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'invited_only' => 'yes'], '&tab=settings');
    ok(http_survey_ok($r), 'a junk value for invited_only is not an error');
    same(false, Surveys::find($id)['invited_only'], 'and does not switch it on');
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'invited_only' => '1'], '&tab=settings');
    same(true, Surveys::find($id)['invited_only'], 'only "1" does');

    // inviting and removing people who are not (or no longer) there
    $r = http_survey_post($jar, $id, ['action' => 'invite_member', 'member_id' => '999999999'], '&tab=settings');
    same($notOnList, $r['alert'], 'inviting a member that does not exist is refused');
    $r = http_survey_post($jar, $id, ['action' => 'invite_member', 'member_id' => 'abc'], '&tab=settings');
    same($notOnList, $r['alert'], 'and so is a member id that is no number');
    same([], SurveyInvitations::memberIds($id), 'nobody invited yet');
    $pat = http_person('inv2-pat@example.org', false);
    Members::setDisplayName($pat, 'Pat Present');
    $r = http_survey_post($jar, $id, ['action' => 'uninvite_member', 'member_id' => (string) $pat], '&tab=settings');
    same($notOnList, $r['alert'], 'removing a member who is not on the list is refused, not reported as done');

    // add_member puts the person on this survey's list: a new one and one that is a member already
    http_survey_post($jar, $id, ['action' => 'add_member', 'name' => 'Nora New', 'email' => 'inv2-nora@example.org'], '&tab=settings');
    $nora = (int) Members::findByEmail('inv2-nora@example.org')['id'];
    same(true, in_array($nora, SurveyInvitations::memberIds($id), true), 'a new member is on the list');
    http_survey_post($jar, $id, ['action' => 'add_member', 'name' => 'Ignored Name', 'email' => 'inv2-pat@example.org'], '&tab=settings');
    same(true, in_array($pat, SurveyInvitations::memberIds($id), true), 'an existing member is on the list');
    same('Pat Present', Members::findById($pat)['display_name'], 'with the name they had');

    // a member of ANOTHER survey cannot be renamed through this one, even if the creator added them
    http_survey_post($jar, $otherId, ['action' => 'add_member', 'name' => 'Zed Zero', 'email' => 'inv2-zed@example.org'], '&tab=settings');
    $zed = (int) Members::findByEmail('inv2-zed@example.org')['id'];
    same($creatorId, (int) Members::findById($zed)['created_by'], 'Zed was added by this creator');
    same(false, in_array($zed, SurveyInvitations::memberIds($id), true), 'but is not a participant of the first survey');
    $r = http_survey_post($jar, $id, ['action' => 'rename_member', 'member_id' => (string) $zed, 'name' => 'Renamed'], '&tab=settings');
    same($notOnList, $r['alert'], 'renaming through the wrong survey is refused');
    same('Zed Zero', Members::findById($zed)['display_name'], 'name unchanged');

    // the participant forms post back to the settings tab; the card exists only for identified surveys
    $list = http_request('GET', '/en/admin/survey-edit?id=' . $id . '&tab=settings', [], $jar)['body'];
    ok(substr_count($list, 'tab=settings#participants') >= 3, 'rename, remove and add forms post to the settings tab');
    ok(!str_contains($list, 'survey-edit?id=' . $id . '#participants"'), 'and none to the questions tab');
    $anon = http_survey_create($jar, 'Anonymous two', 'anonymous', false);
    $anonTab = http_request('GET', '/en/admin/survey-edit?id=' . (int) $anon['id'] . '&tab=settings', [], $jar)['body'];
    ok(str_contains($anonTab, 'name="answer_mode"') && !str_contains($anonTab, 'id="participants"'), 'an anonymous survey has no participants card');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: turning "only invited members" off clears the participant list, after a confirmation that names the number', function (): void {
    $creatorId = Members::create('inv3-creator@example.org', false, null, 'Cass Creator', true);
    test_account_for($creatorId, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $jar = [];
    http_login($jar, 'inv3-creator@example.org');
    $survey = http_survey_create($jar, 'Clear list', 'identified', false);
    $id = (int) $survey['id'];
    http_survey_question($jar, $id, 'Any question', false);
    $other = http_survey_create($jar, 'Other list', 'identified', false);
    $otherId = (int) $other['id'];
    $tab = '&tab=settings';
    $settingsUrl = '/en/admin/survey-edit?id=' . $id . $tab;
    $on = ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'invited_only' => '1'];
    $off = ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified'];
    $invite = static function (int $surveyId, string $email) use (&$jar, $tab): int {
        http_survey_post($jar, $surveyId, ['action' => 'add_member', 'name' => 'P ' . $email, 'email' => $email], $tab);
        return (int) Members::findByEmail($email)['id'];
    };
    $cleared = 'The settings have been saved and the participant list has been cleared.';
    $confirmBox = static fn (string $body): bool => str_contains($body, 'id="clear-confirm"');
    // http_survey_post follows the redirect itself, which would use up the one-time confirmation view; this does not
    $rawPost = static function (array $form) use (&$jar, $id, $tab): array {
        $path = '/en/admin/survey-edit?id=' . $id . $tab;
        $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
        return http_request('POST', $path, ['_csrf' => $csrf] + $form, $jar);
    };

    // an empty list: switching off just saves, no question asked
    http_survey_post($jar, $id, $on, $tab);
    same(true, Surveys::find($id)['invited_only'], 'on');
    $r = http_survey_post($jar, $id, $off, $tab);
    ok(http_survey_ok($r) && $r['alert'] !== $cleared, 'empty list: saved at once');
    same(false, Surveys::find($id)['invited_only'], 'and off');

    // two participants; another survey has a list of its own
    http_survey_post($jar, $id, $on, $tab);
    $a = $invite($id, 'inv3-a@example.org');
    $b = $invite($id, 'inv3-b@example.org');
    $c = $invite($otherId, 'inv3-c@example.org');
    $before = json_encode([Surveys::find($id), SurveyInvitations::memberIds($id)]);

    // switching off asks first and changes nothing
    $r = $rawPost($off);
    same([303, $settingsUrl], [$r['status'], http_location($r)], 'asked: back to the settings tab');
    same($before, json_encode([Surveys::find($id), SurveyInvitations::memberIds($id)]), 'nothing changed yet');
    $view = http_request('GET', $settingsUrl, [], $jar)['body'];
    ok($confirmBox($view) && str_contains($view, 'removes all 2 participant(s)'), 'the confirmation names the number ');
    $fields = http_form_fields(http_form_slice($view, 'id="clear-confirm"'));
    ok(count($fields) <= 10, 'a small form: ' . count($fields) . ' fields');
    ok(!$confirmBox(http_request('GET', $settingsUrl, [], $jar)['body']), 'a reload shows the plain settings again');
    same($before, json_encode([Surveys::find($id), SurveyInvitations::memberIds($id)]), 'cancelling (just not confirming) leaves everything as it was');

    // confirming with the number that was shown
    $rawPost($off);
    $view = http_request('GET', $settingsUrl, [], $jar)['body'];
    $post = http_form_fields(http_form_slice($view, 'id="clear-confirm"'));
    unset($post['_csrf']);
    $r = http_survey_post($jar, $id, $post, $tab);
    same($cleared, $r['alert'], 'confirmed: cleared');
    same([false, []], [Surveys::find($id)['invited_only'], SurveyInvitations::memberIds($id)], 'flag off, list empty');
    same([$c], SurveyInvitations::memberIds($otherId), 'the other survey keeps its list');
    ok(Members::findById($a) !== null && Members::findById($b) !== null, 'the members themselves stay');

    // the number must match: a list that changed in between is asked about again
    http_survey_post($jar, $id, $on, $tab);
    $invite($id, 'inv3-d@example.org');
    $invite($id, 'inv3-e@example.org');
    http_survey_post($jar, $id, $off, $tab);
    $third = $invite($id, 'inv3-f@example.org');
    $r = $rawPost($off + ['confirm_clear' => '1', 'confirm_count' => '2']);
    same(303, $r['status'], 'stale count: redirected');
    same([true, 3], [Surveys::find($id)['invited_only'], count(SurveyInvitations::memberIds($id))], 'nothing cleared');
    $view = http_request('GET', $settingsUrl, [], $jar)['body'];
    ok(str_contains($view, 'The list changed in the meantime') && str_contains($view, 'removes all 3 participant(s)'), 'it says so and shows the new number');
    // forged confirmations: no count, a wrong count, a non-number
    foreach ([['confirm_clear' => '1'], ['confirm_clear' => '1', 'confirm_count' => '0'], ['confirm_clear' => '1', 'confirm_count' => 'x'], ['confirm_count' => '3']] as $extra) {
        $snapshot = json_encode([Surveys::find($id), SurveyInvitations::memberIds($id)]);
        $r = http_survey_post($jar, $id, $off + $extra, $tab);
        same(303, $r['status'], 'forged: redirected (asked again) ' . json_encode($extra));
        same($snapshot, json_encode([Surveys::find($id), SurveyInvitations::memberIds($id)]), 'nothing changed at all (settings and list) after ' . json_encode($extra));
    }
    $r = http_survey_post($jar, $id, $off + ['confirm_clear' => '1', 'confirm_count' => '3'], $tab);
    same($cleared, $r['alert'], 'the right number clears');
    same([], SurveyInvitations::memberIds($id), 'empty');

    // switching to anonymous is a way of turning it off, too
    http_survey_post($jar, $id, $on, $tab);
    $invite($id, 'inv3-g@example.org');
    $anon = ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'anonymous'];
    http_survey_post($jar, $id, $anon, $tab);
    same([true, 'identified', 1], [Surveys::find($id)['invited_only'], Surveys::find($id)['answer_mode'], count(SurveyInvitations::memberIds($id))], 'anonymous: asked first, nothing changed');
    $r = http_survey_post($jar, $id, $anon + ['confirm_clear' => '1', 'confirm_count' => '1'], $tab);
    same($cleared, $r['alert'], 'anonymous, confirmed');
    same([false, 'anonymous', 0], [Surveys::find($id)['invited_only'], Surveys::find($id)['answer_mode'], count(SurveyInvitations::memberIds($id))], 'anonymous, flag off, list empty');

    // no question when it does not turn off: a list prepared while the switch is off, and a change that keeps it on
    http_survey_post($jar, $id, $off, $tab);
    $invite($id, 'inv3-h@example.org');
    $r = http_survey_post($jar, $id, $off, $tab);
    ok(http_survey_ok($r) && $r['alert'] !== $cleared, 'off already: saving does not touch the list');
    same(1, count(SurveyInvitations::memberIds($id)), 'list kept');
    http_survey_post($jar, $id, $on, $tab);
    $r = http_survey_post($jar, $id, ['status' => 'open'] + $on, $tab);
    ok(http_survey_ok($r) && $r['alert'] !== $cleared, 'staying on: saved, no question');
    same([true, 1], [Surveys::find($id)['invited_only'], count(SurveyInvitations::memberIds($id))], 'list kept');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: participant lists are per survey, ordered by name, marked when not registered, search skips invited members, and the changes are audited', function (): void {
    $creatorId = Members::create('inv4-creator@example.org', false, null, 'Dora Creator', true);
    test_account_for($creatorId, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $jar = [];
    http_login($jar, 'inv4-creator@example.org');
    $s1 = (int) http_survey_create($jar, 'Lists one', 'identified', false)['id'];
    $s2 = (int) http_survey_create($jar, 'Lists two', 'identified', false)['id'];
    $tab = '&tab=settings';
    $page = static fn (int $surveyId, string $query = ''): string => http_request('GET', '/en/admin/survey-edit?id=' . $surveyId . $tab . $query, [], $jar)['body'];
    $audit = static fn (string $action, int $target): int => (int) db()->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . db()->quote($action) . ' AND target_id = ' . $target . ' AND actor_member_id = ' . $creatorId)->fetchColumn();

    // added in this order (so the ids rise): Zed first, then Amy; one registered member, one on the other survey
    http_survey_post($jar, $s1, ['action' => 'add_member', 'name' => 'Zed Zulu', 'email' => 'inv4-zed@example.org'], $tab);
    http_survey_post($jar, $s1, ['action' => 'add_member', 'name' => 'Amy Alpha', 'email' => 'inv4-amy@example.org'], $tab);
    http_survey_post($jar, $s2, ['action' => 'add_member', 'name' => 'Ola Other', 'email' => 'inv4-ola@example.org'], $tab);
    $reg = http_person('inv4-reg@example.org', false);
    Members::setDisplayName($reg, 'Rita Registered');
    http_survey_post($jar, $s1, ['action' => 'invite_member', 'member_id' => (string) $reg], $tab);
    $zed = (int) Members::findByEmail('inv4-zed@example.org')['id'];
    $amy = (int) Members::findByEmail('inv4-amy@example.org')['id'];

    $one = $page($s1);
    ok(str_contains($one, 'inv4-amy@example.org') && str_contains($one, 'inv4-zed@example.org') && str_contains($one, 'inv4-reg@example.org'), 'the list shows its three people');
    ok(!str_contains($one, 'inv4-ola@example.org'), 'and not the person of the other survey');
    ok(!str_contains($page($s2), 'inv4-zed@example.org'), 'the other survey does not show them either');
    ok(strpos($one, 'inv4-amy@example.org') < strpos($one, 'inv4-reg@example.org') && strpos($one, 'inv4-reg@example.org') < strpos($one, 'inv4-zed@example.org'), 'ordered by name, not by when they were added');
    same(2, substr_count($one, 'not registered yet'), 'two of them have no account yet; the registered one is not marked');

    // the member search does not offer people who are invited already, and finds the others
    ok(str_contains($page($s1, '&q=Amy'), 'No member found who is not invited yet.'), 'an invited member is not offered again');
    $free = http_person('inv4-free@example.org', false);
    Members::setDisplayName($free, 'Fred Free');
    $found = $page($s1, '&q=Fred');
    ok(str_contains($found, 'Fred Free') && str_contains($found, 'value="' . $free . '"'), 'a member who is not invited is offered');
    ok(str_contains($page($s2, '&q=Amy'), 'Amy Alpha'), 'and one invited to another survey is offered here');

    // audit: a new member and a changed name leave a trace, an existing member being invited does not create one
    same(1, $audit('member_created', $zed), 'member_created recorded for the new member');
    same(0, $audit('member_created', $reg), 'none for a member that existed');
    same(0, $audit('display_name_changed', $amy), 'no name change yet');
    http_survey_post($jar, $s1, ['action' => 'rename_member', 'member_id' => (string) $amy, 'name' => 'Amy Alphabet'], $tab);
    same(1, $audit('display_name_changed', $amy), 'display_name_changed recorded');
    http_survey_post($jar, $s1, ['action' => 'rename_member', 'member_id' => (string) $amy, 'name' => 'Amy Alphabet'], $tab);
    same(1, $audit('display_name_changed', $amy), 'an unchanged name is not recorded again');
    db()->exec('DELETE FROM login_attempts');
});

/** Send a request and return the open socket without reading the answer (for a request that is expected to wait). */
function http_request_begin(string $method, string $path, array $form, array $jar)
{
    $port = (int) $GLOBALS['ss_http']['port'];
    $body = http_build_query($form);
    $lines = [$method . ' ' . $path . ' HTTP/1.0', 'Host: 127.0.0.1:' . $port, 'Connection: close',
        'Cookie: ' . implode('; ', array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($jar), $jar)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)];
    $socket = fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
    if ($socket === false) {
        throw new RuntimeException('Cannot connect to the test server: ' . $errstr);
    }
    fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
    return $socket;
}

test('HTTP: clearing the participant list re-counts under the survey row lock, with a second connection inviting live in between', function (): void {
    $creatorId = Members::create('inv5-creator@example.org', false, null, 'Eli Creator', true);
    test_account_for($creatorId, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    $jar = [];
    http_login($jar, 'inv5-creator@example.org');
    $id = (int) http_survey_create($jar, 'Live race', 'identified', false)['id'];
    http_survey_question($jar, $id, 'Any question', false);
    $tab = '&tab=settings';
    $path = '/en/admin/survey-edit?id=' . $id . $tab;
    http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'invited_only' => '1'], $tab);
    foreach (['inv5-a@example.org', 'inv5-b@example.org'] as $email) {
        http_survey_post($jar, $id, ['action' => 'add_member', 'name' => 'P ' . $email, 'email' => $email], $tab);
    }
    same(2, SurveyInvitations::count($id), 'two on the list');
    $late = Members::create('inv5-late@example.org', false, null);

    // The administrator confirms "remove the 2 people". At that moment another connection (this one) holds the
    // survey row, as an invitation being added does, and adds a third person before it lets go.
    $csrf = http_csrf(http_request('GET', $path, [], $jar)['body']);
    db()->beginTransaction();
    db()->prepare('SELECT id FROM surveys WHERE id = ? FOR UPDATE')->execute([$id]);
    $socket = http_request_begin('POST', $path, ['_csrf' => $csrf, 'action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'confirm_clear' => '1', 'confirm_count' => '2'], $jar);
    $r = [$socket]; $w = $e = null;
    same(0, (int) stream_select($r, $w, $e, 1, 500000), 'the confirmation waits for the survey row: no answer while the other connection holds it');
    // While it waits it must not have started: the rows of the list can still be locked here. (A confirmation that counted
    // without the lock and had already deleted the rows would hold them, and this lock attempt would time out.)
    $waitBefore = (string) db()->query('SELECT @@innodb_lock_wait_timeout')->fetchColumn();
    db()->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $untouched = false;
    try {
        $locked = db()->prepare('SELECT member_id FROM survey_invitations WHERE survey_id = ? FOR UPDATE');
        $locked->execute([$id]);
        $untouched = count($locked->fetchAll()) === 2;
    } catch (PDOException) {
        $untouched = false;
    }
    db()->exec('SET SESSION innodb_lock_wait_timeout = ' . (int) $waitBefore);
    same(true, $untouched, 'while it waits, the confirmation has not touched the list: its two rows can still be locked here');
    if ($untouched) {
        SurveyInvitations::add($id, $late, null);
        db()->commit();
    } else {
        if (db()->inTransaction()) { // (a lock wait timeout may have ended it already)
            db()->rollBack(); // let the waiting request finish, so that the test can go on and report the rest
        }
    }
    stream_set_timeout($socket, 15);
    $raw = (string) stream_get_contents($socket);
    fclose($socket);
    ok(str_starts_with($raw, 'HTTP/1.0 303') || str_starts_with($raw, 'HTTP/1.1 303'), 'then it answers with a redirect: ' . substr($raw, 0, 12));
    same([true, 3], [Surveys::find($id)['invited_only'], SurveyInvitations::count($id)], 'nothing was cleared: the list now has 3 and the switch is still on');
    $view = http_request('GET', $path, [], $jar)['body'];
    ok(str_contains($view, 'The list changed in the meantime') && str_contains($view, 'removes all 3 participant(s)'), 'and the administrator is asked again, with the new number');

    // confirming the number that is now true goes through
    $r2 = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'draft', 'answer_mode' => 'identified', 'confirm_clear' => '1', 'confirm_count' => '3'], $tab);
    same('The settings have been saved and the participant list has been cleared.', $r2['alert'], 'confirmed with 3: cleared');
    same([false, 0], [Surveys::find($id)['invited_only'], SurveyInvitations::count($id)], 'switch off, list empty');
    db()->exec('DELETE FROM login_attempts');
});

test('HTTP: conditions between question groups: the editor, the notes, the required attribute, and what is stored', function (): void {
    $en = require SS_ROOT . '/lang/en.php';
    [$jar] = http_admin_session('sv-rules@example.org');
    $survey = http_survey_create($jar, 'Rules', 'anonymous', false);
    $id = (int) $survey['id'];
    $other = http_survey_create($jar, 'Rules other', 'anonymous', false);
    $path = '/en/admin/survey-edit?id=' . $id;

    $p1 = SurveyPages::firstId($id);
    $p2 = SurveyPages::create($id, 2);
    $p3 = SurveyPages::create($id, 3);
    $make = static function (int $sid, string $type, int $page, string $prompt, bool $required, array $keys = []): int {
        $q = Questions::create($sid, Questions::nextPosition($sid, $page), $required, $type, $page);
        Questions::savePrompt($q, 'en', $prompt);
        foreach ($keys as $i => $key) {
            QuestionOptions::saveLabel((int) QuestionOptions::add($q, $key, $i + 1), 'en', ucfirst($key));
        }
        return $q;
    };
    $choice = $make($id, 'single_choice', $p1, 'Choice', true, ['yes', 'no']);
    $age = $make($id, 'integer', $p1, 'Age', true); // a source of rules must be required
    $detail = $make($id, 'text', $p2, 'Detail', true);
    $always = $make($id, 'text', $p3, 'Always', true);
    $adult = $make($id, 'text', $p3, 'Adult', true);
    $foreign = $make((int) $other['id'], 'text', SurveyPages::firstId((int) $other['id']), 'Foreign', false);
    $said = static fn (array $r, string $key): bool => $r['status'] === 303 && $r['alert'] === html_entity_decode($en[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $count = static fn (): int => count(SurveyRules::listForSurvey($id));
    $add = static fn (string $target, int $source, string $set, string $op, string $value) => http_survey_post($jar, $id, ['action' => 'add_rule', 'target' => $target, 'source' => (string) $source, 'set' => $set, 'operator' => $op, 'value' => $value, '_end' => '1']);

    // the editor: step one offers only questions of earlier groups, step two the operators of the type
    $html = http_request('GET', $path . '&rule=p:' . $p2, [], $jar)['body'];
    $sourceSelect = preg_match('#<select[^>]*name="source".*?</select>#s', $html, $sm) === 1 ? $sm[0] : '';
    ok($sourceSelect !== '' && str_contains($sourceSelect, 'value="' . $choice . '"') && str_contains($sourceSelect, 'value="' . $age . '"'), 'step one offers the questions of group 1');
    ok(!str_contains($sourceSelect, 'value="' . $detail . '"') && !str_contains($sourceSelect, 'value="' . $always . '"'), 'and no question of its own or a later group');
    $html = http_request('GET', $path . '&rule=p:' . $p2 . '&source=' . $choice, [], $jar)['body'];
    ok(str_contains($html, 'value="add_rule"') && str_contains($html, 'value="equals"') && str_contains($html, 'value="not_answered"') && !str_contains($html, 'value="gte"') && !str_contains($html, 'value="includes"'), 'step two: the operators of a single choice');
    $html = http_request('GET', $path . '&edit=' . $adult . '&rule=q:' . $adult . '&source=' . $age, [], $jar)['body'];
    ok(str_contains($html, 'value="gte"') && str_contains($html, 'value="lt"') && !str_contains($html, 'value="includes"'), 'step two: the operators of a number');
    same(200, http_request('GET', $path . '&rule=p:999999&source=abc', [], $jar)['status'], 'rubbish in ?rule= and ?source= is ignored');

    // adding
    ok($said($add('p:' . $p2, $choice, 'new', 'equals', 'yes'), 'survey.rule_added'), 'a condition on a group');
    ok($said($add('q:' . $adult, $age, 'new', 'gte', '18'), 'survey.rule_added'), 'a condition on a question');
    same(2, $count(), 'two rules');
    $r = $add('p:' . $p2, $choice, '1', 'not_answered', '');
    ok($said($r, 'survey.rule_added'), 'a second condition in group 1 (and)');
    $rid = (int) SurveyRules::listForSurvey($id)[2]['id'];
    same(1, (int) SurveyRules::listForSurvey($id)[2]['group_no'], 'it joined the first set');
    $before = $count();
    foreach ([
        'same group' => ['p:' . $p2, $detail, 'answered', '', 'survey.rule_order'],
        'later group' => ['p:' . $p2, $always, 'answered', '', 'survey.rule_order'],
        'own group, question' => ['q:' . $adult, $always, 'answered', '', 'survey.rule_order'],
        'operator for type' => ['p:' . $p3, $choice, 'gt', '1', 'survey.rule_operator'],
        'value is no option' => ['p:' . $p3, $choice, 'equals', 'maybe', 'survey.rule_value_option'],
        'value is no number' => ['p:' . $p3, $age, 'gte', 'x', 'survey.rule_value_number'],
        'no value' => ['p:' . $p3, $choice, 'equals', '', 'survey.rule_value_missing'],
        'duplicate' => ['p:' . $p2, $choice, 'equals', 'yes', 'survey.rule_duplicate'],
    ] as $name => [$target, $source, $op, $value, $key]) {
        $set = $name === 'duplicate' ? '1' : 'new';
        ok($said($add($target, $source, $set, $op, $value), $key), 'refused: ' . $name);
    }
    ok(!http_survey_ok($add('p:' . SurveyPages::firstId((int) $other['id']), $choice, 'new', 'equals', 'yes')), 'a group of another survey is refused');
    ok(!http_survey_ok($add('q:' . $foreign, $choice, 'new', 'equals', 'yes')), 'a question of another survey is refused');
    ok(!http_survey_ok($add('p:' . $p2, $foreign, 'new', 'answered', '')), 'a source of another survey is refused');
    ok(!http_survey_ok($add('x:' . $p2, $choice, 'new', 'answered', '')), 'a target kind that does not exist is refused');
    $r = http_survey_post($jar, $id, ['action' => 'add_rule', 'target' => 'p:' . $p2, 'source' => (string) $choice, 'set' => 'new', 'operator' => 'equals', 'value' => 'no']);
    ok(is_string($r['alert']) && str_starts_with($r['alert'], 'Nothing was saved'), 'the form has the _end guard');
    same($before, $count(), 'none of those stored anything');

    // saving, removing
    $r = http_survey_post($jar, $id, ['action' => 'save_rule', 'rule_id' => (string) $rid, 'set' => '2', 'operator' => 'equals', 'value' => 'no', '_end' => '1']);
    ok($said($r, 'survey.rule_saved'), 'a condition is saved');
    $row = array_values(array_filter(SurveyRules::listForSurvey($id), static fn (array $x): bool => (int) $x['id'] === $rid))[0];
    same([2, 'equals', 'no'], [(int) $row['group_no'], $row['operator'], $row['value']], 'the new group, operator and value');
    $r = http_survey_post($jar, $id, ['action' => 'save_rule', 'rule_id' => '999999', 'set' => '1', 'operator' => 'equals', 'value' => 'no', '_end' => '1']);
    ok($said($r, 'survey.rule_not_found'), 'a rule that does not exist');
    $html = http_request('GET', $path . '&rule=p:' . $p2, [], $jar)['body'];
    ok(str_contains($html, 'name="act" value="delete_rule:' . $rid . '"') && str_contains($html, 'form="actions"'), 'a remove button of the one small actions form');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'delete_rule:' . $rid]);
    ok($said($r, 'survey.rule_removed'), 'a condition is removed');
    same($before - 1, $count(), 'and is gone');

    // the layout and what a rule depends on
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'break_remove:' . $p2]);
    ok($said($r, 'survey.rule_break_in_use'), 'a group with conditions cannot be merged away');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'delete_question:' . $choice]);
    ok($said($r, 'survey.rule_source_in_use'), 'a question a condition looks at cannot be deleted');
    $options = array_column(QuestionOptions::listForQuestion($choice), 'id', 'key');
    $r = http_survey_post($jar, $id, ['action' => 'delete_option', 'question_id' => (string) $choice, 'option_id' => (string) $options['yes']]);
    ok($said($r, 'survey.rule_option_in_use'), 'an option a condition names cannot be deleted');

    // the public form: a survey with rules is answered page by page, with a draft on the server
    $r = http_survey_post($jar, $id, ['action' => 'save_settings', 'status' => 'open', 'answer_mode' => 'anonymous']);
    ok(http_survey_ok($r), 'opened');
    $public = '/en/survey/' . $survey['slug'];
    $anon = [];
    $tag = static fn (string $h, int $q): string => preg_match('/<(?:input|textarea)[^>]*name="q\[' . $q . '\]"[^>]*>/', $h, $m) === 1 ? $m[0] : '';
    $has = static fn (string $h, int $q): bool => str_contains($h, 'name="q[' . $q . ']"');
    $start = static fn (): string => http_request('GET', $public . '?start=1', [], $anon)['body'];
    $step = static fn (string $html, string $nav, array $q = [], array $omit = [], array $replace = []): array => http_step($anon, $public, $html, $nav, $q, $omit, $replace);
    $stored = static function () use ($id): array {
        $rows = db()->query('SELECT id FROM responses WHERE survey_id = ' . $id . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $last = $rows === [] ? null : (int) end($rows);
        $a = $last === null ? [] : Responses::find($last)['answers'];
        ksort($a);
        return $a;
    };
    $sorted = static function (array $a): array { ksort($a); return $a; };
    $pageId2 = $p2; // the page ids; $p2 and $p3 below hold page HTML
    $p3id = $p3;
    // the answers saved in the draft of a page (from the token in its address)
    $draftOf = static fn (string $html): ?array => SurveyDrafts::find($id, null, http_draft_token($html))['answers'] ?? null;

    $html = $start();
    ok($has($html, $choice) && $has($html, $age) && !$has($html, $detail) && !$has($html, $always) && !$has($html, $adult), 'the first request shows the first group only');
    ok($has(http_request('GET', $public, [], $anon)['body'], $choice), 'the plain address is the same page (no description, so no introduction)');
    ok(http_form_action($html) === $public . '?p=' . $p1 && str_contains($html, 'name="nav" value="next"') && !str_contains($html, 'value="back"'), 'the form posts to the address of its page (no draft yet); a Next button, no Back on the first page');
    ok(!str_contains($html, 'name="_state"'), 'no state in the form');
    ok(str_contains($html, '<p class="survey-page-eyebrow">Page 1</p>'), '"Page 1", without a total');
    ok(!str_contains($html, 'Only applies if') && !str_contains($html, 'This group only applies'), 'no "applies only if" note: a question that is shown applies');
    ok(str_contains($tag($html, $choice), 'required') && str_contains($tag($html, $age), 'required'), 'the browser\'s own required is back');
    $de = http_request('GET', '/de/survey/' . $survey['slug'] . '?start=1', [], $anon)['body'];
    ok(str_contains($de, '>Seite 1</p>') && str_contains($de, 'Weiter'), 'the German page');

    // does not apply: page 2 is skipped; fields forged for pages that are not asked are ignored; only the final submit counts for the throttle
    $throttle = http_survey_throttle_rows();
    $r = $step($html, 'next', [$choice => 'no', $age => '10', $detail => 'forged', $always => 'forged', $adult => 'forged']);
    same(200, $r['status'], 'q1 = no: accepted');
    ok(preg_match('~^' . preg_quote($public, '~') . '\?d=[0-9a-f]{32}&p=' . $p3id . '$~', (string) ($r['redirected'] ?? '')) === 1, 'by a redirect to the address of page 3, with the draft token');
    $p3 = $r['body'];
    ok($has($p3, $always) && !$has($p3, $detail) && !$has($p3, $adult), 'page 2 is skipped; page 3 asks the question that applies, not the one for adults (age 10)');
    ok(!str_contains($p3, 'forged'), 'nothing forged is shown');
    ok(str_contains($p3, '>Page 2</p>') && str_contains($p3, 'value="back"') && str_contains($p3, 'Review your answers'), 'page 3 is the second page on this path; Back; the last page offers the review');
    same([$choice => 'no', $age => '10'], $sorted($draftOf($p3) ?? []), 'the draft holds the answers of page 1, not the forged ones');
    same(200, http_request('GET', (string) $r['redirected'], [], $anon)['status'], 'the address of the page can be opened again (browser Back, reload)');
    $r = $step($p3, 'next', [$always => 'x']);
    $review = $r['body'];
    ok(str_contains((string) ($r['redirected'] ?? ''), '&review=1'), 'the review has its own address');
    ok(str_contains($review, '<h2 class="h4 survey-page-title" id="review-title">') && str_contains($review, '<dt>Choice</dt>') && str_contains($review, '<dd>No</dd>') && str_contains($review, '<dd>10</dd>') && str_contains($review, '<dd>x</dd>'), 'the review lists what was answered');
    ok(!str_contains($review, '<dt>Detail</dt>') && !str_contains($review, '<dt>Adult</dt>'), 'and only what was asked');
    same($throttle, http_survey_throttle_rows(), 'the steps before the submit did not count for the throttle');
    $r = $step($review, 'submit');
    same([303, $public . '?thanks=1'], [$r['status'], http_location($r)], 'a respondent the conditions do not apply to is not blocked');
    same($sorted([$choice => 'no', $age => '10', $always => 'x']), $stored(), 'only the questions that were asked are stored; the forged ones are not');
    same($throttle + 1, http_survey_throttle_rows(), 'the submit counted once');
    same(null, SurveyDrafts::find($id, null, http_draft_token($review)), 'the draft is deleted once the response is stored');

    // applies: required again, with the usual inline answer; the state does not move on a refusal; Back keeps what was typed
    $r = $step($start(), 'next', [$choice => 'yes', $age => '17']);
    $p2 = $r['body'];
    ok($has($p2, $detail) && !$has($p2, $always), 'q1 = yes: page 2 is asked');
    ok(str_contains($tag($p2, $detail), 'required') && !str_contains($tag($p2, $detail), 'aria-required'), 'its required question has the browser\'s required again');
    $bad = $step($p2, 'next', [$detail => '  ']);
    same(422, $bad['status'], 'a required question left blank is refused');
    ok(str_contains($bad['body'], $en['survey.required_missing']) && $has($bad['body'], $detail), 'with the usual message, on the same page');
    same($draftOf($p2), $draftOf($bad['body']), 'the draft did not change');
    ok(http_form_action($bad['body']) === http_form_action($p2), 'and the form still posts to page 2');
    $back = $step($p2, 'back', [$detail => 'typed']);
    ok($has($back['body'], $choice) && str_contains($back['body'], 'value="yes" checked') && str_contains($back['body'], 'value="17"'), 'Back shows the first page with its answers');
    $again = $step($back['body'], 'next', [$choice => 'yes', $age => '17']);
    ok(str_contains($again['body'], '>typed</textarea>'), 'and the answer typed on the page that was left is still there');
    $r = $step($again['body'], 'next', [$detail => 'd']);
    ok($has($r['body'], $always) && !$has($r['body'], $adult), 'page 3: age 17, so no question for adults');
    $review = $step($r['body'], 'next', [$always => 'x'])['body'];
    $r = $step($review, 'submit');
    same(303, $r['status'], 'sent');
    same($sorted([$choice => 'yes', $age => '17', $always => 'x', $detail => 'd']), $stored(), 'the group that applied is stored, the question that did not is not');

    // a question with a condition of its own: required when it applies; changing an earlier answer re-skips
    $p2 = $step($start(), 'next', [$choice => 'yes', $age => '30'])['body'];
    $p3 = $step($p2, 'next', [$detail => 'd'])['body'];
    ok($has($p3, $adult) && str_contains($tag($p3, $adult), 'required'), 'age 30: the question for adults is asked, and required');
    $bad = $step($p3, 'next', [$always => 'x', $adult => '']);
    same(422, $bad['status'], 'required when it applies');
    ok(str_contains($bad['body'], 'value="x"') || str_contains($bad['body'], '>x</textarea>'), 'and what was typed is shown again');
    $review = $step($p3, 'next', [$always => 'x', $adult => 'a'])['body'];
    ok(str_contains($review, '<dt>Adult</dt>') && str_contains($review, '<dt>Detail</dt>'), 'the review lists them');
    ok(preg_match('/<a class="btn btn-sm btn-outline-secondary" href="([^"]*p=' . $p1 . ')">/', $review, $change) === 1, 'the review has a Change link to page 1');
    $edit = http_request('GET', html_entity_decode($change[1]), [], $anon);
    ok($has($edit['body'], $choice) && str_contains($edit['body'], 'value="30"'), 'Change leads to that page, with its answers');
    $afterChange = $step($edit['body'], 'next', [$choice => 'yes', $age => '10']);
    ok($has($afterChange['body'], $detail), 'next from the changed page: page 2 again');
    $p3 = $step($afterChange['body'], 'next', [$detail => 'd'])['body'];
    ok($has($p3, $always) && !$has($p3, $adult), 'age is 10 now: the question for adults is gone');
    $review = $step($p3, 'next', [$always => 'x'])['body'];
    ok(!str_contains($review, '<dt>Adult</dt>'), 'and not in the review');
    same(303, $step($review, 'submit')['status'], 'sent');
    same($sorted([$choice => 'yes', $age => '10', $always => 'x', $detail => 'd']), $stored(), 'the answer for the question that no longer applies was dropped, not stored');

    // everything asked, everything answered
    $p2 = $step($start(), 'next', [$choice => 'yes', $age => '30'])['body'];
    $p3 = $step($p2, 'next', [$detail => 'd'])['body'];
    $review = $step($p3, 'next', [$always => 'x', $adult => 'a'])['body'];
    same(303, $step($review, 'submit')['status'], 'everything asked, everything answered');
    same(5, count($stored()), 'all five answers stored');
    same(4, Responses::count($id), 'four responses in all');

    // a draft that is not there starts again; a refused answer never does
    $p2 = $step($start(), 'next', [$choice => 'yes', $age => '30'])['body'];
    $token = http_draft_token($p2);
    $other = str_repeat('0', 32);
    foreach ([
        'an unknown token' => $public . '?d=' . $other . '&p=' . $pageId2,
        'a token that is not one' => $public . '?d=not-a-token&p=' . $pageId2,
        'a draft address without a page' => $public . '?d=' . $token,
    ] as $name => $address) {
        $r = http_step($anon, $public, $p2, 'next', [$detail => 'd'], [], [], $address);
        same(200, $r['status'], $name . ': not an error page');
        ok(str_contains($r['body'], $en['survey.state_restart']) && $has($r['body'], $choice) && !$has($r['body'], $detail), $name . ': the first page again, with the notice');
        $r = http_request('GET', $address, [], $anon);
        if ($name === 'a draft address without a page') { // opening it is harmless: the first page, with the saved answers
            ok(!str_contains($r['body'], $en['survey.state_restart']) && $has($r['body'], $choice) && str_contains($r['body'], 'value="30"'), $name . ': opened, it shows the first page with the saved answers');
            continue;
        }
        ok(str_contains($r['body'], $en['survey.state_restart']) && $has($r['body'], $choice), $name . ': the same when the address is opened');
    }
    db()->exec("UPDATE survey_drafts SET expires_at = '2000-01-01 00:00:00' WHERE token_hash = '" . hash('sha256', $token) . "'");
    $r = http_request('GET', $public . '?d=' . $token . '&p=' . $pageId2, [], $anon);
    ok(str_contains($r['body'], $en['survey.state_restart']) && $has($r['body'], $choice), 'an expired draft: the first page again, with the notice');
    $html = $start();
    same(400, $step($html, 'next', [$choice => 'yes', $age => '30'], ['_form'])['status'], 'a missing form token is refused as before');
    $r = $step($html, 'next', [$choice => 'yes', $age => '30'], ['_end']);
    same(422, $r['status'], 'a post cut off (no _end) is refused');
    ok(str_contains($r['body'], $en['survey.submit_incomplete']) && $has($r['body'], $choice), 'with its message, on the same page; nothing moved');
    same(4, Responses::count($id), 'none of this stored anything');
    // answers exist: the conditions of what has answers are frozen, the others are not
    ok($said($add('p:' . $pageId2, $age, 'new', 'gte', '1'), 'survey.rule_locked'), 'a group with answers takes no new condition');
    ok($said($add('q:' . $adult, $choice, 'new', 'answered', ''), 'survey.rule_locked'), 'nor a question with answers');
    $first = (int) SurveyRules::listForSurvey($id)[0]['id'];
    $r = http_survey_post($jar, $id, ['action' => 'save_rule', 'rule_id' => (string) $first, 'set' => '1', 'operator' => 'equals', 'value' => 'no', '_end' => '1']);
    ok($said($r, 'survey.rule_locked'), 'nor a change of an existing condition');
    $r = http_survey_post($jar, $id, ['action' => 'list_action', 'act' => 'delete_rule:' . $first]);
    ok($said($r, 'survey.rule_locked'), 'nor its removal');
    ok(str_contains(http_request('GET', $path . '&rule=p:' . $pageId2, [], $jar)['body'], html_entity_decode($en['survey.rule_locked'])) || str_contains(http_request('GET', $path . '&rule=p:' . $pageId2, [], $jar)['body'], htmlspecialchars($en['survey.rule_locked'])), 'the editor says why');
});

test('HTTP: the editor says what a blank and a not-asked source do for not_equals, not_includes and not_answered, in both languages', function (): void {
    [$jar] = http_admin_session('sv-rules-wording@example.org');
    $survey = http_survey_create($jar, 'Rules wording', 'anonymous', false);
    $id = (int) $survey['id'];
    $p1 = SurveyPages::firstId($id);
    $p2 = SurveyPages::create($id, 2);
    $q = Questions::create($id, Questions::nextPosition($id, $p1), true, 'single_choice', $p1);
    Questions::savePrompt($q, 'en', 'Choice');
    QuestionOptions::saveLabel((int) QuestionOptions::add($q, 'yes', 1), 'en', 'Yes');
    $follow = Questions::create($id, Questions::nextPosition($id, $p2), false, 'text', $p2);
    Questions::savePrompt($follow, 'en', 'Follow-up');
    $query = '/admin/survey-edit?id=' . $id . '&rule=p:' . $p2 . '&source=' . $q;
    $en = http_request('GET', '/en' . $query, [], $jar)['body'];
    ok(str_contains($en, 'is not (also if left blank, but not if the question was not asked)') && str_contains($en, 'was not answered (or was not asked)'), 'English: the operator labels');
    $de = http_request('GET', '/de' . $query, [], $jar)['body'];
    ok(str_contains($de, 'ist nicht (auch wenn nicht beantwortet, aber nicht, wenn die Frage nicht gestellt wurde)') && str_contains($de, 'wurde nicht beantwortet (oder wurde nicht gestellt)'), 'German: the operator labels');
});

test('HTTP: the rules of a survey change while someone is answering: a restart with a notice, nothing partial is stored', function (): void {
    [, $adminId] = http_admin_session('sv-midflow@example.org');
    $id = Surveys::create('en', 'Midflow', 'anonymous', true, $adminId);
    $p1 = SurveyPages::firstId($id);
    $p2 = SurveyPages::create($id, 2);
    $source = Questions::create($id, Questions::nextPosition($id, $p1), true, 'single_choice', $p1);
    Questions::savePrompt($source, 'en', 'Go on?');
    QuestionOptions::saveLabel((int) QuestionOptions::add($source, 'yes', 1), 'en', 'Yes');
    $second = Questions::create($id, Questions::nextPosition($id, $p2), false, 'text', $p2); // optional: a partial post would pass
    Questions::savePrompt($second, 'en', 'More');
    Surveys::setStatus($id, 'open');
    $public = '/en/survey/' . Surveys::find($id)['slug'];
    $en = require SS_ROOT . '/lang/en.php';

    // gains a rule while someone holds the single-page form: that post has no page address
    $single = [];
    $form = http_request('GET', $public, [], $single)['body'];
    same($public, http_form_action($form), 'no rules: the single-page form, posting to the plain address');
    $ruleId = SurveyRules::add($id, 'page', $p2, 1, $source, 'equals', 'yes');
    $r = http_request('POST', $public, ['_form' => http_form_token($form), '_end' => '1', 'q' => [$source => 'yes', $second => 'text']], $single);
    same(200, $r['status'], 'a rule appeared: not an error page');
    ok(str_contains($r['body'], $en['survey.state_restart']) && http_form_action($r['body']) === $public . '?p=' . $p1, 'a restart with the notice, on the paged first page');
    same(0, Responses::count($id), 'nothing was stored');

    // loses its last rule while someone is on a page address
    $anon = [];
    $page = http_request('GET', $public . '?start=1', [], $anon)['body'];
    ok(str_contains(http_form_action($page), '?p='), 'rules: paged');
    SurveyRules::delete($id, $ruleId);
    $r = http_step($anon, $public, $page, 'next', [$source => 'yes']);
    same(200, $r['status'], 'the rules are gone: not an error page');
    ok(str_contains($r['body'], $en['survey.state_restart']) && str_contains($r['body'], 'name="q[' . $second . ']"') && http_form_action($r['body']) === $public, 'a restart with the notice, on the whole single page');
    same(0, Responses::count($id), 'the answers of one page were not stored as a whole submission');
});

test('HTTP: a paged survey escapes what it shows: prompts and answers, on the page and in the review', function (): void {
    [, $adminId] = http_admin_session('sv-escape@example.org');
    $id = Surveys::create('en', 'Escape', 'anonymous', true, $adminId);
    $p1 = SurveyPages::firstId($id);
    $p2 = SurveyPages::create($id, 2);
    $source = Questions::create($id, Questions::nextPosition($id, $p1), true, 'single_choice', $p1);
    Questions::savePrompt($source, 'en', 'Pick <b>one</b> & "go"');
    QuestionOptions::saveLabel((int) QuestionOptions::add($source, 'yes', 1), 'en', 'Yes <i>indeed</i>');
    $text = Questions::create($id, Questions::nextPosition($id, $p2), true, 'text', $p2);
    Questions::savePrompt($text, 'en', 'Why <u>so</u>?');
    SurveyRules::add($id, 'page', $p2, 1, $source, 'equals', 'yes');
    Surveys::setStatus($id, 'open');
    $slug = Surveys::find($id)['slug'];
    $public = '/en/survey/' . $slug;
    $anon = [];
    $html = http_request('GET', $public . '?start=1', [], $anon)['body'];
    ok(str_contains($html, 'Pick &lt;b&gt;one&lt;/b&gt; &amp; &quot;go&quot;') && !str_contains($html, '<b>one</b>'), 'the prompt is escaped on the page');
    ok(str_contains($html, 'Yes &lt;i&gt;indeed&lt;/i&gt;') && !str_contains($html, '<i>indeed</i>'), 'and the option label');
    $p2html = http_step($anon, $public, $html, 'next', [$source => 'yes'])['body'];
    ok(str_contains($p2html, 'Why &lt;u&gt;so&lt;/u&gt;?') && !str_contains($p2html, '<u>so</u>'), 'the next page too');
    $review = http_step($anon, $public, $p2html, 'next', [$text => "<script>alert(1)</script>\nsecond line"])['body'];
    ok(str_contains($review, '&lt;script&gt;alert(1)&lt;/script&gt;<br') && !str_contains($review, '<script>alert'), 'an answer is escaped in the review (line breaks kept)');
    ok(str_contains($review, '<dt>Pick &lt;b&gt;one&lt;/b&gt; &amp; &quot;go&quot;</dt>') && str_contains($review, '<dd>Yes &lt;i&gt;indeed&lt;/i&gt;</dd>'), 'the prompt and the chosen label too');
    $back = http_step($anon, $public, $p2html, 'back', [$text => '"><script>x</script>'])['body'];
    $again = http_step($anon, $public, $back, 'next', [$source => 'yes'])['body'];
    ok(str_contains($again, '&quot;&gt;&lt;script&gt;x&lt;/script&gt;</textarea>') && !str_contains($again, '"><script>x'), 'what was typed comes back escaped in the field');
});

test('HTTP: a paged survey that identifies its respondents: CSRF as before, the draft belongs to the user, one answer per person', function (): void {
    [$jarA, $adminId] = http_admin_session('sv-ident-a@example.org');
    [$jarB] = http_admin_session('sv-ident-b@example.org');
    $id = Surveys::create('en', 'Ident rules', 'identified', false, $adminId);
    $p1 = SurveyPages::firstId($id);
    $p2 = SurveyPages::create($id, 2);
    $source = Questions::create($id, Questions::nextPosition($id, $p1), true, 'single_choice', $p1);
    Questions::savePrompt($source, 'en', 'Yes or no?');
    QuestionOptions::saveLabel((int) QuestionOptions::add($source, 'yes', 1), 'en', 'Yes');
    QuestionOptions::saveLabel((int) QuestionOptions::add($source, 'no', 2), 'en', 'No');
    $more = Questions::create($id, Questions::nextPosition($id, $p2), true, 'text', $p2);
    Questions::savePrompt($more, 'en', 'More');
    SurveyRules::add($id, 'page', $p2, 1, $source, 'equals', 'yes');
    Surveys::setStatus($id, 'open');
    $public = '/en/survey/' . Surveys::find($id)['slug'];
    $en = require SS_ROOT . '/lang/en.php';
    $pageA = http_request('GET', $public . '?start=1', [], $jarA)['body'];
    ok(str_contains($pageA, 'name="_csrf"') && !str_contains($pageA, 'name="_form"'), 'the session token');
    $p2html = http_step($jarA, $public, $pageA, 'next', [$source => 'yes'])['body'];
    ok(str_contains($p2html, 'name="q[' . $more . ']"'), 'page 2 for a yes');
    $addressA = http_form_action($p2html);
    same(1, (int) db()->query('SELECT COUNT(*) FROM survey_drafts WHERE survey_id = ' . $id . ' AND user_id IS NOT NULL')->fetchColumn(), 'the draft belongs to the user');
    // the draft of one user does not work for another, not even with the address
    $pageB = http_request('GET', $addressA, [], $jarB)['body'];
    ok(str_contains($pageB, $en['survey.state_restart']) && !str_contains($pageB, 'name="q[' . $more . ']"'), 'another user opening the address starts again');
    $r = http_request('POST', $addressA, ['_csrf' => http_csrf($pageB), '_end' => '1', 'nav' => 'next', 'q' => [$more => 'not mine']], $jarB);
    ok(str_contains($r['body'], $en['survey.state_restart']), 'and posting to it starts again too');
    // without the CSRF token: refused as before
    same(400, http_request('POST', $addressA, ['_end' => '1', 'nav' => 'next', 'q' => [$more => 'x']], $jarA)['status'], 'no CSRF token: refused');
    $review = http_step($jarA, $public, $p2html, 'next', [$more => 'because'])['body'];
    $r = http_step($jarA, $public, $review, 'submit');
    same([303, $public . '?thanks=1'], [$r['status'], http_location($r)], 'sent');
    same([$source => 'yes', $more => 'because'], (function () use ($id): array { $a = Responses::find((int) db()->query('SELECT MAX(id) FROM responses WHERE survey_id = ' . $id)->fetchColumn())['answers']; ksort($a); return $a; })(), 'stored');
    ok(str_contains(http_request('GET', $public . '?start=1', [], $jarA)['body'], 'Already answered'), 'the second visit gets the neutral message');
    $r = http_step($jarA, $public, $review, 'submit');
    ok(str_contains($r['body'], 'Already answered'), 'and a second submit of the same state too');
    same(1, Responses::count($id), 'one response');
});

test('HTTP: the public survey page: one reading column, a section per page, and "Page N of M" with page links only from two pages on', function (): void {
    [, $adminId] = http_admin_session('sp-admin@example.org');
    // a survey with one text question per page; $titles has one entry per page ('' = a page without a title)
    $build = static function (array $titles, array $required = []) use ($adminId): array {
        $id = Surveys::create('en', 'Pages survey', 'anonymous', true, $adminId);
        $questions = [];
        foreach ($titles as $i => $title) {
            $page = $i === 0 ? SurveyPages::firstId($id) : SurveyPages::create($id, $i + 1);
            if ($title !== '') {
                SurveyPages::saveTranslation($page, 'en', $title, null);
            }
            $q = Questions::create($id, 1, in_array($i, $required, true), 'text', $page);
            Questions::savePrompt($q, 'en', 'Question on page ' . ($i + 1));
            $questions[] = $q;
        }
        Surveys::setStatus($id, 'open');
        return [$id, '/en/survey/' . Surveys::find($id)['slug'], $questions];
    };
    $anon = [];

    [$id, $path, $questions] = $build(['', 'Second page', ''], [1]);
    // without a description the survey opens on its questions, at its plain address, with its title above them
    $html = http_request('GET', $path, [], $anon)['body'];
    $body = (string) substr($html, (int) strpos($html, '<main'));
    ok(str_contains($body, '<h1 class="display-6 fw-bold mb-3">Pages survey</h1>') && !str_contains($body, 'class="lead') && str_contains($body, '<form'), 'the plain address shows the questions, with the title as a visible heading');
    $startOne = http_request('GET', $path . '?start=1', [], $anon)['body'];
    ok(str_contains($startOne, '<form') && str_contains($startOne, '<h1 class="display-6 fw-bold mb-3">Pages survey</h1>') && !str_contains($startOne, 'Participate'), '?start=1 shows the same questions');
    ok(str_contains($html, '<title>Pages survey'), 'and the title is still the title of the browser tab');
    same(1, substr_count($body, '<h1'), 'one h1');
    ok(!str_contains($body, 'Participate'), 'no introduction, so no Participate button');
    same(1, substr_count($html, '<div class="survey-shell">'), 'one reading column');
    ok(!str_contains($html, 'col-lg-8') && !str_contains($html, 'justify-content-center'), 'no grid classes decide the width');
    same(3, substr_count($html, '<section class="survey-page"'), 'a section per page');
    foreach ([1, 2, 3] as $n) {
        ok(str_contains($html, ' id="page-' . $n . '"'), 'page ' . $n . ' has its id');
        ok(str_contains($html, '<p class="survey-page-eyebrow">Page ' . $n . ' of 3</p>'), 'page ' . $n . ' has the label "Page ' . $n . ' of 3" above it');
        ok(str_contains($html, '<span class="visually-hidden">Page ' . $n . ' of 3</span>'), 'and its link in the page list says the same to screen readers');
        ok(str_contains($html, 'href="#page-' . $n . '"'), 'and has a link in the page list');
    }
    same(1, substr_count($html, '<ol class="survey-steps">'), 'one page list');
    ok(str_contains($html, '<nav aria-label="Pages of this survey">'), 'with a name for screen readers');
    same(1, substr_count($html, 'survey-page-title'), 'only the page with a title has a heading');
    ok(str_contains($html, '<h2 class="h4 survey-page-title" id="page-2-title">Second page</h2>'), 'the second page');
    same(1, substr_count($html, 'aria-labelledby="page-'), 'and only that section is labelled by it');
    ok(!str_contains($html, 'aria-current="step"'), 'no page is marked as current while all pages are on one screen');
    ok(!str_contains($html, 'needs correcting'), 'no page is flagged before anything was sent');

    // a refused answer flags the page it is on, and only that page
    $token = http_form_token($html);
    $r = http_request('POST', $path, ['_form' => $token, '_end' => '1', 'q' => [$questions[0] => 'a', $questions[1] => '', $questions[2] => 'c']], $anon);
    same(422, $r['status'], 'the required question of page 2 is missing: refused');
    same(1, substr_count($r['body'], 'class="has-error"'), 'one page is flagged');
    ok(str_contains($r['body'], 'href="#page-2" class="has-error"'), 'page 2');
    same(1, substr_count($r['body'], 'this page has an answer that needs correcting'), 'with text for screen readers');

    // German
    $de = http_request('GET', '/de' . substr($path, 3) . '?start=1', [], $anon)['body'];
    ok(str_contains($de, 'Seite 2 von 3') && str_contains($de, 'Seiten dieser Umfrage'), 'German labels');

    // a single page: no list, no "Page 1 of 1", still a section and its heading
    [, $onePath] = $build(['Only page']);
    $one = http_request('GET', $onePath . '?start=1', [], $anon)['body'];
    same(1, substr_count($one, '<section class="survey-page"'), 'one section');
    ok(!str_contains($one, 'survey-steps') && !str_contains($one, 'Page 1 of') && !str_contains($one, 'survey-page-eyebrow'), 'no page list and no page label for one page');
    ok(str_contains($one, '>Only page</h2>'), 'its heading stays');

    // the other states use the same column
    [$closed, $closedPath] = $build(['', '']);
    Surveys::setStatus($closed, 'draft');
    $unavailable = http_request('GET', $closedPath, [], $anon)['body'];
    ok(str_contains($unavailable, '<div class="survey-shell">') && !str_contains($unavailable, 'col-lg-8'), 'a survey that is not open uses the column too');

    // a survey with a description opens on an introduction: title, description, a Participate button, no questions
    Surveys::saveTranslation($id, 'en', 'Pages survey', "A description that is shown on the introduction\nin two lines");
    $intro = http_request('GET', $path, [], $anon);
    same(200, $intro['status'], 'the introduction');
    $introMain = (string) substr($intro['body'], (int) strpos($intro['body'], '<main'), (int) strpos($intro['body'], '</main>') - (int) strpos($intro['body'], '<main'));
    ok(str_contains($introMain, '<h1 class="display-6 fw-bold mb-3">Pages survey</h1>'), 'it shows the survey title');
    ok(str_contains($introMain, '<div class="lead mb-3">A description that is shown on the introduction<br />'), 'and the whole description');
    ok(str_contains($introMain, '<a class="btn btn-primary btn-lg" href="' . $path . '?start=1">Participate</a>'), 'and a Participate button that leads to the questions');
    ok(strpos($introMain, '>Participate</a>') < strpos($introMain, 'This survey is anonymous') && strpos($introMain, 'in two lines') < strpos($introMain, '>Participate</a>'), 'the button comes right after the description, before the notes');
    ok(!str_contains($introMain, '<form') && !str_contains($introMain, 'survey-page') && !str_contains($introMain, 'survey-steps'), 'but no questions and no page list');
    ok(str_contains($introMain, 'This survey is anonymous'), 'the anonymity notice is there before anyone starts');
    // Participate leads to the questions, which keep the title but not the description
    $started = http_request('GET', $path . '?start=1', [], $anon);
    $startedMain = (string) substr($started['body'], (int) strpos($started['body'], '<main'));
    ok(str_contains($startedMain, '<form') && str_contains($startedMain, 'survey-steps') && str_contains($startedMain, '<h1 class="display-6 fw-bold mb-3">Pages survey</h1>'), 'the questions, with the visible title');
    ok(!str_contains($startedMain, 'A description that is shown') && !str_contains($startedMain, 'Participate'), 'without the description or the button');
    same(1, substr_count($started['body'], 'name="description" content="A description that is shown on the introduction'), 'the description still goes to search engines');
    // a refused submission goes back to the questions, not to the introduction
    $token = http_form_token($started['body']);
    $r = http_request('POST', $path, ['_form' => $token, '_end' => '1', 'q' => [$questions[0] => 'a', $questions[1] => '', $questions[2] => 'c']], $anon);
    same(422, $r['status'], 'the required question of page 2 is missing: refused');
    ok(str_contains($r['body'], 'class="has-error"') && !str_contains($r['body'], 'Participate'), 'a refused submission shows the questions again, not the introduction');
    // German page of the same survey: no German description, so the English one is shown (with the language notice)
    $deIntro = http_request('GET', '/de' . substr($path, 3), [], $anon)['body'];
    ok(str_contains($deIntro, 'Teilnehmen</a>') && str_contains($deIntro, 'A description that is shown'), 'the German button, and the description in the survey\'s own language');
    // a description but no question: nothing to participate in
    $noQuestions = Surveys::create('en', 'Empty survey', 'anonymous', true, $adminId);
    Surveys::saveTranslation($noQuestions, 'en', 'Empty survey', 'There is a description');
    Surveys::setStatus($noQuestions, 'open');
    $empty = http_request('GET', '/en/survey/' . Surveys::find($noQuestions)['slug'], [], $anon)['body'];
    ok(str_contains($empty, 'This survey has no questions yet.') && !str_contains($empty, 'Participate'), 'a survey without questions has no Participate button');

    // the list of surveys: a survey with a description opens in place, with a Participate button that goes
    // straight to the questions; one without is a plain link to its questions
    $list = http_request('GET', '/en/surveys', [], $anon)['body'];
    $listMain = (string) substr($list, (int) strpos($list, '<main'));
    ok(str_contains($listMain, '<div class="survey-shell">') && strpos($listMain, 'survey-shell') < strpos($listMain, '<h1') && strpos($listMain, '<h1') < strpos($listMain, 'survey-list'), 'the list page uses the same centred column as the survey, heading and list inside it');
    $slugOf = static fn (string $p): string => basename($p);
    $withDescription = 'href="/en/survey/' . $slugOf($path) . '?start=1"';
    ok(str_contains($list, $withDescription), 'the list has a Participate link for the survey with a description');
    $open = (int) strrpos(substr($list, 0, (int) strpos($list, $withDescription)), '<details');
    $item = (string) substr($list, $open, (int) strpos($list, '</details>', $open) - $open);
    ok(str_contains($item, '<summary>') && str_contains($item, 'Pages survey') && str_contains($item, 'A description that is shown on the introduction<br />') && str_contains($item, 'class="btn btn-primary btn-sm" href="/en/survey/' . $slugOf($path) . '?start=1">Participate</a>'), 'its item has the title to click, the whole description and a small button');
    ok(strpos($item, '</summary>') < strpos($item, '>Participate</a>') && strpos($item, 'in two lines') < strpos($item, '>Participate</a>'), 'the button is inside the expansion, below the description');
    ok(!str_contains($item, ' open'), 'closed until it is clicked');
    $rows = substr_count($list, '<details ');
    ok($rows >= 2 && substr_count($list, '<details class="list-group-item survey-item" name="survey-list">') === $rows, 'all the rows share one name, so opening one closes the other');
    $noDescLink = 'href="/en/survey/' . $slugOf($onePath) . '?start=1"';
    $at = strpos($list, $noDescLink);
    ok($at !== false, 'a survey without a description has a Participate button too');
    $open = (int) strrpos(substr($list, 0, (int) $at), '<details');
    $item = (string) substr($list, $open, (int) strpos($list, '</details>', $open) - $open);
    ok(str_contains($item, 'Pages survey') && !str_contains($item, '<p>') && str_contains($item, '>Participate</a>'), 'its item has the title and the button, and no empty description');
});

// The introduction and the questions as one flow: each step follows the link the page above it actually offers.
test('HTTP: from the introduction (and from the list of surveys) through the Participate link to the questions and the thank-you page', function (): void {
    [, $adminId] = http_admin_session('flow-admin@example.org');
    $make = static function (string $title, ?string $description, string $prompt) use ($adminId): array {
        $id = Surveys::create('en', $title, 'anonymous', true, $adminId);
        if ($description !== null) {
            Surveys::saveTranslation($id, 'en', $title, $description);
        }
        $q = Questions::create($id, 1, false, 'text', SurveyPages::firstId($id));
        Questions::savePrompt($q, 'en', $prompt);
        Surveys::setStatus($id, 'open');
        return [$id, '/en/survey/' . Surveys::find($id)['slug'], $q];
    };
    // the address a page offers behind its Participate button
    $participate = static function (string $html): ?string {
        $main = (string) substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'));
        return preg_match('/<a class="btn btn-primary[^"]*" href="([^"]+)">Participate<\/a>/', $main, $m) === 1 ? html_entity_decode($m[1]) : null;
    };
    $anon = [];

    foreach ([['With description', 'Why this survey exists'], ['Without description', null]] as $i => [$title, $description]) {
        [$id, $path, $q] = $make('Flow ' . $title, $description, 'Flow question ' . $i);
        $intro = http_request('GET', $path, [], $anon);
        same(200, $intro['status'], $title . ': the plain address answers');
        if ($description !== null) {
            // with a description the plain address is the introduction: no questions yet
            ok(str_contains($intro['body'], 'Flow ' . $title) && str_contains($intro['body'], 'Why this survey exists') && !str_contains($intro['body'], '<textarea') && !str_contains($intro['body'], 'Flow question ' . $i), $title . ': it is the introduction, with the description and without the questions');
            // the link it offers leads to the questions
            $href = $participate($intro['body']);
            ok($href !== null, $title . ': the introduction offers a Participate link');
            $form = http_request('GET', (string) $href, [], $anon);
            same(200, $form['status'], $title . ': the link works');
        } else {
            // without a description there is no introduction: the plain address is the questions
            $form = $intro;
            ok($participate($intro['body']) === null, $title . ': no introduction, no Participate link');
        }
        ok(str_contains($form['body'], 'Flow question ' . $i) && str_contains($form['body'], '<textarea') && !str_contains($form['body'], 'Participate'), $title . ': it lands on the questions');
        // and the questions can be answered: back to the plain address, then the thank-you page it points to
        ok(preg_match('/<form method="post" action="([^"]+)"/', $form['body'], $fm) === 1 && html_entity_decode($fm[1]) === $path, $title . ': the form posts to the plain address');
        $r = http_request('POST', html_entity_decode($fm[1]), ['_form' => http_form_token($form['body']), '_end' => '1', 'q' => [$q => 'Through the flow']], $anon);
        same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], $title . ': the answer is accepted');
        $thanks = http_request('GET', (string) http_location($r), [], $anon);
        ok(str_contains($thanks['body'], 'Thank you'), $title . ': and the thank-you page follows');
        same(1, Responses::count($id), $title . ': one response stored');
    }

    // the list of surveys: the Participate link of each row leads to that survey's own questions
    [, $pathA] = $make('List A', 'About A', 'Question of A');
    [, $pathB] = $make('List B', null, 'Question of B');
    $list = http_request('GET', '/en/surveys', [], $anon)['body'];
    foreach ([['List A', 'Question of A', 'Question of B'], ['List B', 'Question of B', 'Question of A']] as [$title, $mine, $other]) {
        preg_match_all('/<details .*?<\/details>/s', $list, $rows);
        $mine_rows = array_values(array_filter($rows[0], static fn (string $r): bool => preg_match('/survey-item-title">\s*' . preg_quote($title, '/') . '\s*</', $r) === 1));
        same(1, count($mine_rows), $title . ': exactly one row in the list');
        $row = $mine_rows[0] ?? '';
        ok(preg_match('/<a class="btn btn-primary btn-sm" href="([^"]+)">Participate<\/a>/', $row, $m) === 1, $title . ': its row has a Participate link');
        $page = http_request('GET', html_entity_decode($m[1]), [], $anon);
        same(200, $page['status'], $title . ': the link from the list works');
        ok(str_contains($page['body'], $mine) && !str_contains($page['body'], $other) && str_contains($page['body'], '<textarea'), $title . ': it lands on that survey\'s questions, not the introduction');
    }
});

test('HTTP: an invited-only survey: signing in leads to the introduction, the questions and the thank-you page; others never see the introduction', function (): void {
    [, $adminId] = http_admin_session('inv-flow-admin@example.org');
    $id = Surveys::create('en', 'Invited flow', 'identified', false, $adminId);
    Surveys::saveTranslation($id, 'en', 'Invited flow', 'Only for the invited');
    $q = Questions::create($id, 1, false, 'text', SurveyPages::firstId($id));
    Questions::savePrompt($q, 'en', 'Invited question');
    Surveys::setAccess($id, 'identified', false, true);
    Surveys::setStatus($id, 'open');
    $path = '/en/survey/' . Surveys::find($id)['slug'];
    $invited = http_person('inv-flow-in@example.org', false);
    $outsider = http_person('inv-flow-out@example.org', false);
    SurveyInvitations::add($id, $invited, $adminId);

    // not signed in: to the sign-in page, which returns to the plain address
    $anon = [];
    $r = http_request('GET', $path, [], $anon);
    same(302, $r['status'], 'not signed in: sent to sign in');
    ok(str_contains((string) http_location($r), 'next=' . rawurlencode($path)), 'with the plain address to come back to');

    // signed in but not invited: refused, and neither the introduction nor the questions are shown
    $jarOut = [];
    http_login($jarOut, 'inv-flow-out@example.org');
    foreach ([$path, $path . '?start=1'] as $p) {
        $r = http_request('GET', $p, [], $jarOut);
        ok($r['status'] === 403 && !str_contains($r['body'], 'Participate') && !str_contains($r['body'], 'Only for the invited') && !str_contains($r['body'], 'Invited question'), 'not invited: ' . $p . ' is refused, with nothing of the survey');
    }

    // invited, after signing in: introduction, then the questions through its link, then the answer
    $jar = [];
    http_login($jar, 'inv-flow-in@example.org');
    $intro = http_request('GET', $path, [], $jar);
    same(200, $intro['status'], 'invited: the plain address answers');
    ok(str_contains($intro['body'], 'Only for the invited') && !str_contains($intro['body'], '<textarea'), 'it is the introduction');
    $main = (string) substr($intro['body'], (int) strpos($intro['body'], '<main'));
    ok(preg_match('/<a class="btn btn-primary btn-lg" href="([^"]+)">Participate<\/a>/', $main, $m) === 1, 'with a Participate link');
    $form = http_request('GET', html_entity_decode($m[1]), [], $jar);
    ok($form['status'] === 200 && str_contains($form['body'], 'Invited question') && str_contains($form['body'], '<textarea'), 'the link leads to the questions');
    $r = http_request('POST', $path, ['_csrf' => http_csrf($form['body']), '_end' => '1', 'q' => [$q => 'Invited answer']], $jar);
    same([303, $path . '?thanks=1'], [$r['status'], http_location($r)], 'the answer is accepted');
    ok(str_contains(http_request('GET', (string) http_location($r), [], $jar)['body'], 'Thank you'), 'and the thank-you page follows');
    same($invited, (int) db()->query('SELECT member_id FROM responses WHERE survey_id = ' . $id)->fetchColumn(), 'stored for the invited member');

    // answered: the plain address says so, instead of the introduction
    $again = http_request('GET', $path, [], $jar);
    ok(str_contains($again['body'], 'Already answered') && !str_contains($again['body'], 'Participate'), 'afterwards: the neutral message, no introduction');
});

if (is_resource($GLOBALS['ss_http']['process'])) {
    proc_terminate($GLOBALS['ss_http']['process']);
    $GLOBALS['ss_http']['process'] = null;
}

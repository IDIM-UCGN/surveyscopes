<?php

declare(strict_types=1);

/*
 * HTTP tests: start PHP's built-in server with tools/dev-router.php and make
 * real requests (cookies, redirects, headers). Included by tests/run.php only
 * with SS_TEST_HTTP=1, which also needs SS_TEST_DB=1.
 *
 * The server reads the repository's own configuration, so config/secrets.php
 * must contain the test database and an app_key of at least 32 characters.
 * These tests EMPTY members, users, login_attempts and registration_tokens, create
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
function http_start(int $port): mixed
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open(
        // Like some shared hosts: error_log(), mail() and chmod() are disabled (see src/log.php).
        // OPcache (always built in since PHP 8.5, on for the built-in server) re-checks files only every 2
        // seconds, so a config/local.php that a test has just rewritten could still be served from the cache.
        [PHP_BINARY, '-d', 'disable_functions=error_log,mail,chmod', '-d', 'opcache.enable=0', '-S', '127.0.0.1:' . $port, 'tools/dev-router.php'],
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
function http_request(string $method, string $path, array $form = [], array &$jar = [], array $headers = []): array
{
    $port = (int) $GLOBALS['ss_http']['port'];
    $body = $form !== [] ? http_build_query($form) : '';
    $lines = [$method . ' ' . $path . ' HTTP/1.0', 'Host: 127.0.0.1:' . $port, 'Connection: close'];
    if ($jar !== []) {
        $lines[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v): string => $k . '=' . $v, array_keys($jar), $jar));
    }
    foreach ($headers as $header) {
        $lines[] = $header;
    }
    if ($body !== '') {
        $lines[] = 'Content-Type: application/x-www-form-urlencoded';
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
    Users::create($id, password_hash(SS_HTTP_PASSWORD, PASSWORD_DEFAULT));
    Members::markClaimed($id);
    return $id;
}

/** Sign in through the form; returns the response of the POST. */
function http_login(array &$jar, string $email, string $password = SS_HTTP_PASSWORD, array $extra = [], string $lang = 'en'): array
{
    $page = http_request('GET', '/' . $lang . '/login', [], $jar);
    return http_request('POST', '/' . $lang . '/login', ['_csrf' => http_csrf($page['body']), 'email' => $email, 'password' => $password] + $extra, $jar);
}

foreach (['registration_tokens', 'login_attempts', 'users', 'members'] as $table) {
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
    ok(str_contains($home, 'href="/en/login"'), 'footer link to the login page');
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
    ok(!str_contains($r['body'], 'member@example.org'), 'no account details on the 403 page');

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
    if (trusted_base_url() === null) {
        ok(str_contains($page['body'], 'This request came in as ' . $origin), 'the detected address is shown as text');
        ok(str_contains($page['body'], "['base_url' =&gt; '" . $origin . "'];"), 'with the line to add to the config file');
    } else {
        ok(str_contains($page['body'], 'The site address is configured:'), 'a configured address is shown as a status');
    }
    same(null, settings_all(true)['base_url'] ?? null, 'showing the detected address saves nothing');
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

test('HTTP: sign-in button on the front page; login page links', function (): void {
    $jar = [];
    $home = http_request('GET', '/en/', [], $jar);
    ok(str_contains($home['body'], 'btn btn-outline-secondary btn-lg" href="/en/login"'), 'sign-in button in the hero');
    same(false, isset($home['headers']['set-cookie']), 'still no cookie for visitors');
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
    // The test server reads the repository's own config, so the state shown depends on it.
    if (trusted_base_url() === null) {
        ok(str_contains($page['body'], 'Not configured: set base_url in your config file'), 'warning: not configured, set base_url in your config file');
    } else {
        ok(str_contains($page['body'], '<code id="settings-base-url">' . trusted_base_url() . '</code>'), 'the configured address is shown');
    }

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
    same(null, Members::findByEmail('new.person@example.org'), 'nothing created by the failures');

    $page = http_request('GET', '/en/register-confirm', [], $jar);
    $r = http_request('POST', '/en/register-confirm', ['_csrf' => http_csrf($page['body']), 'password' => $pw, 'password_repeat' => $pw], $jar);
    same([303, '/en/login'], [$r['status'], http_location($r)], 'success: redirect to the login page');
    same('Your account is ready. You can sign in now.', http_alert(http_request('GET', '/en/login', [], $jar)['body']), 'success message');
    $m = Members::findByEmail('new.person@example.org');
    same(['New Person', false, false, 'active'], [$m['display_name'] ?? null, $m['is_admin'] ?? null, $m['create_surveys_allowed'] ?? null, $m['status'] ?? null], 'member with the entered name and no flags');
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
    same([true, true, 'Existing Name'], [$c['is_admin'] ?? null, $c['create_surveys_allowed'] ?? null, $c['display_name'] ?? null], 'claimed: flags and name untouched');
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

foreach (['registration_tokens', 'login_attempts', 'users', 'members'] as $table) {
    db()->exec('DELETE FROM ' . $table);
}
@unlink($setupToken);
if (is_resource($GLOBALS['ss_http']['process'])) {
    proc_terminate($GLOBALS['ss_http']['process']);
    $GLOBALS['ss_http']['process'] = null;
}

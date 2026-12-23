<?php

declare(strict_types=1);

/* Unit tests: pure functions and validation, no database. Included by tests/run.php. */

test('session_expiry_reason', function (): void {
    $idle = 120 * 60;
    $abs = 12 * 3600;
    $now = 1_800_000_000;
    same(null, session_expiry_reason(['login_at' => $now - 60, 'last_seen' => $now - 30], $now, $idle, $abs), 'fresh session');
    same('idle', session_expiry_reason(['login_at' => $now - 3 * 3600, 'last_seen' => $now - $idle], $now, $idle, $abs), 'idle limit reached');
    same('absolute', session_expiry_reason(['login_at' => $now - $abs, 'last_seen' => $now - 10], $now, $idle, $abs), 'absolute limit reached');
    same('absolute', session_expiry_reason(['login_at' => $now - $abs, 'last_seen' => $now - $idle], $now, $idle, $abs), 'absolute wins over idle');
    same('absolute', session_expiry_reason([], $now, $idle, $abs), 'missing timestamps');
    same('absolute', session_expiry_reason(['login_at' => (string) $now, 'last_seen' => $now], $now, $idle, $abs), 'non-integer timestamp');
});

test('uncaught exception after bootstrap: CLI exits non-zero without HTML', function (): void {
    $script = tempnam(sys_get_temp_dir(), 'ss');
    file_put_contents($script, "<?php\n\$_SERVER['REQUEST_URI'] = '/';\nrequire "
        . var_export(dirname(__DIR__) . '/src/bootstrap.php', true)
        . ";\nthrow new RuntimeException('simulated startup failure');\n");
    $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    unlink($script);
    same(1, $code, 'exit code');
    same('', $stdout, 'no HTML on stdout');
    ok(str_contains($stderr, 'startup failed: RuntimeException'), 'one clear line on stderr');
});

test('validate_new_password', function (): void {
    same('too_short', validate_new_password('elevenchars'), '11 characters');
    same(null, validate_new_password('twelve chars'), '12 characters');
    same(null, validate_new_password(str_repeat('ä', 12)), '12 multibyte characters (24 bytes)');
    same(null, validate_new_password(str_repeat('a', 72)), '72 bytes');
    same('too_long', validate_new_password(str_repeat('a', 73)), '73 bytes');
    same('too_long', validate_new_password(str_repeat('ä', 37)), '37 multibyte characters = 74 bytes');
    same('invalid', validate_new_password("valid but \0 nul"), 'NUL byte');
    same('invalid', validate_new_password("\xff\xfe invalid utf-8 bytes"), 'invalid UTF-8');
});

test('client_ip_key', function (): void {
    same('192.0.2.1', client_ip_key('192.0.2.1'), 'IPv4');
    same('192.0.2.1', client_ip_key('::ffff:192.0.2.1'), 'IPv4-mapped IPv6');
    same('20010db800010002/64', client_ip_key('2001:db8:1:2:aaaa:bbbb:cccc:dddd'), 'IPv6 reduced to /64');
    same(client_ip_key('2001:db8:1:2::1'), client_ip_key('2001:db8:1:2::ffff'), 'same /64, same key');
    same('unknown', client_ip_key('not an ip'), 'garbage');
    same('unknown', client_ip_key(''), 'empty');
});

test('Members::validEmail', function (): void {
    same('anna@example.org', Members::validEmail('  Anna@Example.ORG '), 'trimmed and lower-cased');
    same(null, Members::validEmail('änna@example.org'), 'non-ASCII local part');
    same(null, Members::validEmail('anna@exämple.org'), 'non-ASCII domain');
    same(null, Members::validEmail('no-at-sign'), 'no @');
    same(null, Members::validEmail("anna@example.org\r\nBcc: x@example.org"), 'header injection');
    same(null, Members::validEmail(str_repeat('a', 64) . '@' . str_repeat('b', 186) . '.org'), '255 characters');
});

test('Members::cleanDisplayName', function (): void {
    same(null, Members::cleanDisplayName(null), 'null');
    same(null, Members::cleanDisplayName("  \t "), 'only whitespace');
    same('Anna Müller', Members::cleanDisplayName('  Anna   Müller '), 'trim and collapse');
    same('Anna Müller', Members::cleanDisplayName("Anna\nMüller"), 'newline');
    same('Anna Müller', Members::cleanDisplayName("Anna\u{200B}\u{202E}Müller"), 'zero-width space and direction override');
    same('Anna', Members::cleanDisplayName("Anna\x07"), 'control character');
    same(str_repeat('ß', 255), Members::cleanDisplayName(str_repeat('ß', 255)), '255 multibyte characters');
    throws(InvalidArgumentException::class, fn () => Members::cleanDisplayName(str_repeat('a', 256)), '256 characters');
    throws(InvalidArgumentException::class, fn () => Members::cleanDisplayName("Anna \xff"), 'invalid UTF-8');
});

test('user_is_admin and user_can_create_surveys', function (): void {
    $member = ['is_admin' => false, 'create_surveys_allowed' => false];
    $creator = ['is_admin' => false, 'create_surveys_allowed' => true];
    $admin = ['is_admin' => true, 'create_surveys_allowed' => false];
    same(false, user_is_admin(null), 'nobody: admin');
    same(false, user_can_create_surveys(null), 'nobody: create');
    same(false, user_is_admin($member), 'member: admin');
    same(false, user_can_create_surveys($member), 'member: create');
    same(false, user_is_admin($creator), 'creator: admin');
    same(true, user_can_create_surveys($creator), 'creator: create');
    same(true, user_is_admin($admin), 'admin: admin');
    same(true, user_can_create_surveys($admin), 'admin: create (implicit)');
    same(false, user_can_create_surveys(['is_admin' => 1, 'create_surveys_allowed' => 1]), 'only real booleans count');
});

test('auth_setting falls back on invalid values', function (): void {
    $before = $GLOBALS['ss_config']['auth'] ?? [];
    set_config('auth.window_minutes', 30);
    same(30, auth_setting('window_minutes'), 'valid value');
    set_config('auth.window_minutes', 0);
    same(15, auth_setting('window_minutes'), 'zero');
    set_config('auth.window_minutes', '20');
    same(15, auth_setting('window_minutes'), 'string');
    throws(InvalidArgumentException::class, fn () => auth_setting('no_such_key'), 'unknown key');
    $GLOBALS['ss_config']['auth'] = $before;
});

test('throttle_keys', function (): void {
    $before = $GLOBALS['ss_config']['app_key'] ?? null;
    set_config('app_key', str_repeat('k', 32));
    same(['ip'], array_keys(throttle_keys(null, '192.0.2.1')), 'invalid e-mail: IP key only');
    $keys = throttle_keys('anna@example.org', '192.0.2.1');
    same(['ip', 'pair', 'account'], array_keys($keys), 'valid e-mail: all three keys');
    same($keys, throttle_keys('anna@example.org', '192.0.2.1'), 'deterministic');
    ok($keys['account'] === throttle_keys('anna@example.org', '198.51.100.7')['account'], 'account key independent of IP');
    ok($keys['pair'] !== throttle_keys('anna@example.org', '198.51.100.7')['pair'], 'pair key depends on IP');
    ok(!str_contains(implode('', $keys), 'anna'), 'no plain e-mail in keys');
    set_config('app_key', 'too short');
    same(null, auth_key(), 'short app_key rejected');
    $GLOBALS['ss_config']['app_key'] = $before;
});

test('session cookie is Secure outside the built-in server', function (): void {
    same(true, session_cookie_secure(), 'CLI (tests) counts as not the dev server');
});

test('CSRF token', function (): void {
    $token = csrf_token();
    same(64, strlen($token), 'token length');
    same($token, csrf_token(), 'stable within a session');
    ok(str_contains(csrf_field(), 'value="' . $token . '"'), 'hidden field contains the token');
    $_POST = ['_csrf' => $token];
    same(true, csrf_verify(), 'matching token');
    $_POST = ['_csrf' => 'x' . substr($token, 1)];
    same(false, csrf_verify(), 'wrong token');
    $_POST = ['_csrf' => [$token]];
    same(false, csrf_verify(), 'array instead of string');
    $_POST = [];
    same(false, csrf_verify(), 'missing token');
    logout_user();
});

test('safe_next_path accepts only local admin URLs', function (): void {
    same('/en/admin', safe_next_path('/en/admin'), 'dashboard');
    same('/de/admin/users', safe_next_path('/de/admin/users'), 'admin sub page');
    same('/en/admin/survey-edit', safe_next_path('/en/admin/survey-edit'), 'hyphen in page name');
    same(null, safe_next_path(null), 'null');
    same(null, safe_next_path(['/en/admin']), 'array');
    same(null, safe_next_path(''), 'empty');
    same(null, safe_next_path("/en/admin\n"), 'trailing newline');
    same(null, safe_next_path('/en/admin%0A'), 'encoded newline');
    same(null, safe_next_path("/en/admin\r\nSet-Cookie: x=y"), 'CRLF');
    same(null, safe_next_path('https://evil.example'), 'absolute URL');
    same(null, safe_next_path('//evil.example'), 'protocol-relative URL');
    same(null, safe_next_path('/\evil.example'), 'backslash');
    same(null, safe_next_path('/en/admin/../login'), 'dot segments');
    same(null, safe_next_path('/en/admin/'), 'trailing slash');
    same(null, safe_next_path('/en/login'), 'not an admin page');
    same(null, safe_next_path('/fr/admin'), 'unsupported language');
    same(null, safe_next_path('/en/admin?x=1'), 'query string');
    same(null, safe_next_path('en/admin'), 'no leading slash');
    same(null, safe_next_path('/en/admin/' . str_repeat('a', 300)), 'too long');
});

test('safe_next_path: the member page may carry a numeric id, nothing else', function (): void {
    same('/en/admin/member?id=7', safe_next_path('/en/admin/member?id=7'), 'member page with id');
    same('/de/admin/member?id=1234567890', safe_next_path('/de/admin/member?id=1234567890'), 'ten digits');
    same('/en/admin/member', safe_next_path('/en/admin/member'), 'member page without a query is an ordinary admin page');
    same('/en/admin/member-delete?id=7', safe_next_path('/en/admin/member-delete?id=7'), 'delete page with id');
    same(null, safe_next_path('/en/admin/member-delete?id=7&x=1'), 'delete page with an extra parameter');
    same(null, safe_next_path('/en/admin/member-delete?id=abc'), 'delete page with a non-numeric id');
    same(null, safe_next_path('/en/admin/member-add?id=7'), 'add page with an id');
    same(null, safe_next_path('/en/admin/member?id='), 'empty id');
    same(null, safe_next_path('/en/admin/member?id=0'), 'zero');
    same(null, safe_next_path('/en/admin/member?id=07'), 'leading zero');
    same(null, safe_next_path('/en/admin/member?id=-1'), 'negative');
    same(null, safe_next_path('/en/admin/member?id=1.5'), 'decimal');
    same(null, safe_next_path('/en/admin/member?id=abc'), 'letters');
    same(null, safe_next_path('/en/admin/member?id=12345678901'), 'eleven digits');
    same(null, safe_next_path('/en/admin/member?id=7&x=1'), 'extra parameter');
    same(null, safe_next_path('/en/admin/member?x=1&id=7'), 'other parameter first');
    same(null, safe_next_path('/en/admin/member?id=7#top'), 'fragment');
    same(null, safe_next_path('/en/admin/member?id=7%0A'), 'encoded newline');
    same(null, safe_next_path("/en/admin/member?id=7\n"), 'trailing newline');
    same(null, safe_next_path('/en/admin/member?id=7/..'), 'dot segment');
    same(null, safe_next_path('/en/admin/member?id[]=7'), 'array syntax');
    same(null, safe_next_path('/en/admin/members?id=7'), 'another page with an id');
    same(null, safe_next_path('/en/admin/settings?id=7'), 'settings with an id');
    same(null, safe_next_path('/en/admin?id=7'), 'dashboard with an id');
    same(null, safe_next_path('/fr/admin/member?id=7'), 'unsupported language');
    same(null, safe_next_path('//evil.example/en/admin/member?id=7'), 'other host');
});

test('MemberProfiles::clean: cleaning without format rules; notes keep line breaks', function (): void {
    same('Uni Köln', MemberProfiles::clean('affiliation', "  Uni \t Köln "), 'single line: whitespace collapsed');
    same(null, MemberProfiles::clean('city', '   '), 'blank is null');
    same(null, MemberProfiles::clean('city', null), 'null stays null');
    same('not-an-orcid', MemberProfiles::clean('orcid', ' not-an-orcid '), 'ORCID is not format-checked');
    same('0000-0002-1825-0097', MemberProfiles::clean('orcid', '0000-0002-1825-0097'), 'a real-looking ORCID passes unchanged');
    same("one\ntwo\n\nthree", MemberProfiles::clean('notes', "  one\r\ntwo\r\n\r\nthree  "), 'notes keep line breaks, CRLF becomes LF');
    same('a b', MemberProfiles::clean('notes', "a\x07b"), 'control characters in notes are replaced');
    same(str_repeat('ä', 255), MemberProfiles::clean('country', str_repeat('ä', 255)), '255 characters fit');
    throws(InvalidArgumentException::class, fn () => MemberProfiles::clean('country', str_repeat('ä', 256)), '256 characters are too long');
    same(str_repeat('n', 5000), MemberProfiles::clean('notes', str_repeat('n', 5000)), 'notes: 5000 characters fit');
    throws(InvalidArgumentException::class, fn () => MemberProfiles::clean('notes', str_repeat('n', 5001)), 'notes: 5001 are too long');
    throws(InvalidArgumentException::class, fn () => MemberProfiles::clean('notes', "\xff\xfe"), 'invalid UTF-8');
    throws(InvalidArgumentException::class, fn () => MemberProfiles::clean('password', 'x'), 'unknown field');
});

test('MemberProfiles::clean: the title is one of the list, or empty', function (): void {
    same(['Prof. Dr. med.', 'Prof. Dr.', 'Prof.', 'PD Dr. med.', 'PD Dr.', 'Dr. med.', 'Dr.', 'Dipl.-Ing.', 'M.Sc.', 'B.Sc.'], MemberProfiles::TITLES, 'the titles, as written');
    foreach (MemberProfiles::TITLES as $title) {
        same($title, MemberProfiles::clean('title', $title), 'accepted: ' . $title);
    }
    same('PD Dr.', MemberProfiles::clean('title', '  PD   Dr. '), 'white space is cleaned first');
    same(null, MemberProfiles::clean('title', ''), 'empty is no title (stored as NULL)');
    same(null, MemberProfiles::clean('title', null), 'null too');
    foreach (['Dr', 'dr.', 'dr. med.', 'PD DR.', 'prof.', 'Professor', 'Dr. med. dent.', 'MSc', 'Dipl.-Psych.'] as $other) {
        throws(InvalidArgumentException::class, fn () => MemberProfiles::clean('title', $other), 'refused: ' . $other);
    }
    same('Dr', MemberProfiles::clean('occupation', 'Dr'), 'other fields stay free text');
});

test('MemberProfiles: notes never leave the admin pages through withoutNotes()', function (): void {
    $profile = array_fill_keys(MemberProfiles::FIELDS, 'x');
    $public = MemberProfiles::withoutNotes($profile);
    same(false, array_key_exists('notes', $public), 'no notes key');
    same(MemberProfiles::LINE_FIELDS, array_keys($public), 'every other field stays');
    same(false, in_array('notes', MemberProfiles::PUBLIC_FIELDS, true), 'notes is not a public field');
    same(true, in_array('notes', MemberProfiles::FIELDS, true), 'but it is a profile field');
});

test('Members::state: disabled, registered, not registered', function (): void {
    same('disabled', Members::state(['status' => 'disabled', 'has_account' => true]), 'disabled wins');
    same('registered', Members::state(['status' => 'active', 'has_account' => true]), 'registered');
    same('not_registered', Members::state(['status' => 'active', 'has_account' => false]), 'not registered');
});

test('safe_next_path: survey pages and the survey admin pages', function (): void {
    $slug = str_repeat('a1', 16);
    same('/en/survey/' . $slug, safe_next_path('/en/survey/' . $slug), 'a survey page');
    same('/de/survey/my-slug-1', safe_next_path('/de/survey/my-slug-1'), 'slug characters');
    same(null, safe_next_path('/en/survey/'), 'no slug');
    same(null, safe_next_path('/en/survey/A1'), 'upper case');
    same(null, safe_next_path('/en/survey/' . $slug . '?x=1'), 'query');
    same(null, safe_next_path('/en/survey/' . $slug . '/'), 'trailing slash');
    same(null, safe_next_path('/en/survey/' . $slug . "\n"), 'trailing newline');
    same(null, safe_next_path('/en/survey/..%2f'), 'dot segments');
    same(null, safe_next_path('/en/survey/' . str_repeat('a', 65)), 'too long a slug');
    same(null, safe_next_path('/fr/survey/' . $slug), 'unsupported language');
    same(null, safe_next_path('//evil.example/en/survey/' . $slug), 'other host');
    same(null, safe_next_path('/en/surveys'), 'the list page is not a login target');
    same('/en/admin/survey-edit?id=12', safe_next_path('/en/admin/survey-edit?id=12'), 'survey-edit with a numeric id');
    same('/en/admin/survey-delete?id=12', safe_next_path('/en/admin/survey-delete?id=12'), 'survey-delete with a numeric id');
    same(null, safe_next_path('/en/admin/survey-edit?id=12&locale=de'), 'survey-edit with another parameter');
    same(null, safe_next_path('/en/admin/survey-edit?id=abc'), 'survey-edit with a non-numeric id');
    same(null, safe_next_path('/en/admin/survey-add?id=1'), 'survey-add takes no id');
    same(null, safe_next_path('/en/admin/surveys?id=1'), 'the list takes no id');
});

test('survey_clean_line and survey_clean_text', function (): void {
    same('Hello world', survey_clean_line("  Hello \t world \n", 50), 'single line: white space collapsed');
    same(null, survey_clean_line("  \n ", 50), 'blank is null');
    same(null, survey_clean_line(null, 50), 'null stays null');
    same(str_repeat('ä', 10), survey_clean_line(str_repeat('ä', 10), 10), 'exactly the maximum');
    throws(InvalidArgumentException::class, fn () => survey_clean_line(str_repeat('ä', 11), 10), 'one over the maximum');
    throws(InvalidArgumentException::class, fn () => survey_clean_line("\xff\xfe", 10), 'invalid UTF-8');
    same("a\nb\n\nc", survey_clean_text("  a\r\nb\r\n\r\nc ", 50), 'text keeps line breaks, CRLF becomes LF');
    same('a b', survey_clean_text("a\x07b", 50), 'control characters become spaces');
    same(null, survey_clean_text("\n \n", 50), 'blank text is null');
    throws(InvalidArgumentException::class, fn () => survey_clean_text(str_repeat('x', SS_ANSWER_MAX + 1), SS_ANSWER_MAX), 'too long an answer');
    same(str_repeat('x', SS_ANSWER_MAX), survey_clean_text(str_repeat('x', SS_ANSWER_MAX), SS_ANSWER_MAX), 'the longest answer');
});

test('survey form token: signed per survey, expires, needs app_key', function (): void {
    $key = $GLOBALS['ss_config']['app_key'] ?? null;
    set_config('app_key', str_repeat('k', 40));
    $token = survey_form_token('slug-one');
    ok(is_string($token) && preg_match('/\A\d+\.[0-9a-f]{64}\z/', $token) === 1, 'format');
    same(true, survey_form_verify('slug-one', $token), 'valid for its survey');
    same(false, survey_form_verify('slug-two', $token), 'not valid for another survey');
    same(false, survey_form_verify('slug-one', null), 'null');
    same(false, survey_form_verify('slug-one', ['x']), 'array');
    same(false, survey_form_verify('slug-one', ''), 'empty');
    same(false, survey_form_verify('slug-one', 'abc.' . str_repeat('0', 64)), 'garbage');
    [$expires, $mac] = explode('.', (string) $token);
    same(false, survey_form_verify('slug-one', ($expires + 5) . '.' . $mac), 'a changed expiry time');
    same(false, survey_form_verify('slug-one', $expires . '.' . strrev($mac)), 'a changed signature');
    $past = time() - 10;
    same(false, survey_form_verify('slug-one', $past . '.' . auth_hmac('survey-form', 'slug-one|' . $past)), 'an expired token, even with a correct signature');
    set_config('app_key', str_repeat('z', 40));
    same(false, survey_form_verify('slug-one', $token), 'not valid after the key changed');
    set_config('app_key', 'short');
    same(null, survey_form_token('slug-one'), 'no token without a usable app_key');
    same(false, survey_form_verify('slug-one', $token), 'and nothing verifies');
    set_config('app_key', $key);
});


test('setup_token_age: the later of mtime and ctime counts', function (): void {
    same(0, setup_token_age(100, 100, 100), 'brand new');
    same(50, setup_token_age(100, 100, 150), 'equal times');
    same(10, setup_token_age(100, 140, 150), 'ctime is later');
    same(10, setup_token_age(140, 100, 150), 'mtime is later');
    same(0, setup_token_age(200, 200, 100), 'clock skew is never negative');
});

test('setup_token: age, length and trimming', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'sstok');
    $token = str_repeat('a1', 20); // 40 characters
    $limit = auth_setting('setup_token_max_age_hours') * 3600;

    file_put_contents($path, $token . "\n");
    same($token, setup_token($path), 'valid, trailing newline trimmed');
    same(null, setup_token($path . '-missing'), 'no file');
    same($token, setup_token($path, time() + $limit - 120), 'just inside the age limit');
    same(null, setup_token($path, time() + $limit + 120), 'older than the limit');

    touch($path, time() - 5 * $limit); // old mtime, but the file was just created or changed
    same($token, setup_token($path), 'an old mtime alone does not expire the token');

    file_put_contents($path, str_repeat('a', 31));
    same(null, setup_token($path), '31 characters');
    file_put_contents($path, str_repeat('a', 32) . "\r\n");
    same(str_repeat('a', 32), setup_token($path), '32 characters');
    file_put_contents($path, "   \n");
    same(null, setup_token($path), 'only whitespace');
    unlink($path);
});

test('pending_notice starts no session without a session cookie', function (): void {
    unset($_COOKIE[SS_SESSION_NAME]);
    same(PHP_SESSION_NONE, session_status(), 'no session before');
    same(null, pending_notice(), 'no cookie, no notice');
    same(PHP_SESSION_NONE, session_status(), 'still no session');

    $_COOKIE[SS_SESSION_NAME] = 'test';
    flash('notice', 'login.expired');
    same('login.expired', pending_notice(), 'notice is delivered once');
    same(null, pending_notice(), 'and then gone');
    logout_user();
    unset($_COOKIE[SS_SESSION_NAME]);
});

test('language files have the same keys, none empty', function (): void {
    $en = require SS_ROOT . '/lang/en.php';
    $de = require SS_ROOT . '/lang/de.php';
    same([], array_keys(array_diff_key($en, $de)), 'keys only in en');
    same([], array_keys(array_diff_key($de, $en)), 'keys only in de');
    foreach ([$en, $de] as $strings) {
        same([], array_keys(array_filter($strings, static fn ($text): bool => trim((string) $text) === '')), 'empty texts');
    }
    foreach (['login', 'logout', 'setup', 'admin', '400', '403', 'menu.account'] as $prefix) {
        ok(array_filter(array_keys($en), static fn (string $k): bool => str_starts_with($k, $prefix)) !== [], 'strings for ' . $prefix);
    }
});

/* ------------------------------------------------------------------- mail */

/** Mail config for one test: log transport, a valid sender, a temporary log directory. Returns the directory. */
function mail_test_setup(): string
{
    $dir = sys_get_temp_dir() . '/ss-mail-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $GLOBALS['ss_mail_test'] = ['config' => $GLOBALS['ss_config']['mail'] ?? null, 'error_log' => (string) ini_get('error_log')];
    set_config('mail.transport', 'log');
    set_config('mail.from', 'noreply@example.org');
    set_config('mail.envelope_from', null);
    set_config('mail.log_dir', $dir);
    ini_set('error_log', $dir . '/php-errors.log'); // keeps the test output free of the "development only" warnings
    return $dir;
}

function mail_test_cleanup(string $dir): void
{
    ini_set('error_log', $GLOBALS['ss_mail_test']['error_log']);
    $GLOBALS['ss_config']['mail'] = $GLOBALS['ss_mail_test']['config'];
    foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.*') ?: []) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($dir);
}

/** The .eml files in a log directory, sorted. */
function mail_test_files(string $dir): array
{
    $files = glob($dir . '/*.eml') ?: [];
    sort($files);
    return $files;
}

/** Split a message into [headers (name => unfolded value), decoded body, raw body]. */
function mail_test_parse(string $raw): array
{
    [$head, $rawBody] = explode("\r\n\r\n", $raw, 2);
    $headers = [];
    foreach (explode("\r\n", (string) preg_replace('/\r\n[ \t]+/', ' ', $head)) as $line) {
        [$name, $value] = explode(': ', $line, 2);
        $headers[$name] = $value;
    }
    return [$headers, quoted_printable_decode($rawBody), $rawBody];
}

test('send_mail: the log transport writes a complete message', function (): void {
    $dir = mail_test_setup();
    $link = 'https://www.surveyscopes.example/en/register/' . str_repeat('a1b2c3d4', 8);
    $body = "Bitte bestätigen Sie Ihre E-Mail-Adresse:\n\n" . $link . "\n\nGrüße";

    same(true, send_mail('Anna@Example.org', 'Bitte bestätigen – SurveyScopes', $body), 'sent');
    $files = mail_test_files($dir);
    same(1, count($files), 'one .eml file');
    $raw = (string) file_get_contents($files[0]);
    [$h, $text, $rawBody] = mail_test_parse($raw);
    same(site_name() . ' <noreply@example.org>', mb_decode_mimeheader($h['From'] ?? ''), 'From: site name and address');
    same('anna@example.org', $h['To'] ?? null, 'To is normalised');
    same('Bitte bestätigen – SurveyScopes', mb_decode_mimeheader($h['Subject'] ?? ''), 'subject round trip');
    same('1.0', $h['MIME-Version'] ?? null, 'MIME-Version');
    same('text/plain; charset=UTF-8', $h['Content-Type'] ?? null, 'Content-Type');
    same('quoted-printable', $h['Content-Transfer-Encoding'] ?? null, 'Content-Transfer-Encoding');
    ok(preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} \+0000$/', $h['Date'] ?? '') === 1, 'Date header');
    same(['From', 'To', 'Subject', 'Date', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding'], array_keys($h), 'only the fixed headers');
    same(str_replace("\n", "\r\n", $body), $text, 'body round trip');
    same(1, substr_count($text, $link), 'the link appears exactly once, unbroken');
    ok(max(array_map('strlen', explode("\r\n", $rawBody))) <= 76, 'quoted-printable lines are at most 76 characters');

    ok(preg_match('/^\d{8}-\d{6}-[0-9a-f]{12}\.eml$/', basename($files[0])) === 1, 'file name pattern');
    same("Require all denied\n", file_get_contents($dir . '/.htaccess'), 'log directory is closed to the web');
    same([], glob($dir . '/.*.tmp') ?: [], 'no temporary files left');
    if (PHP_OS_FAMILY !== 'Windows') {
        same(0600, fileperms($files[0]) & 0777, 'file mode');
    }

    same(true, send_mail('anna@example.org', 'Second', 'Hello'), 'second message');
    same(2, count(mail_test_files($dir)), 'every message gets its own file');

    $log = (string) file_get_contents($dir . '/php-errors.log');
    same(2, substr_count($log, 'development only'), 'one warning per send');
    ok(!str_contains($log, 'anna@') && !str_contains($log, 'a1b2c3d4'), 'no address or link in the log');
    mail_test_cleanup($dir);
});

test('send_mail: unusable recipients send nothing', function (): void {
    $dir = mail_test_setup();
    $bad = [
        'empty' => '',
        'no @' => 'no-at-sign',
        'non-ASCII' => 'änna@example.org',
        'header injection' => "anna@example.org\r\nBcc: evil@example.org",
        'two addresses' => 'a@example.org, b@example.org',
        'angle brackets' => '<anna@example.org>',
        'too long' => str_repeat('a', 250) . '@example.org',
    ];
    foreach ($bad as $name => $to) {
        same(false, send_mail($to, 'Subject', 'Body'), $name);
    }
    same([], mail_test_files($dir), 'no message written');
    mail_test_cleanup($dir);
});

test('send_mail: needs a valid sender and a known transport (fails closed)', function (): void {
    $dir = mail_test_setup();
    foreach ([null, '', 'not-an-address', 'änna@example.org', ['noreply@example.org']] as $i => $from) {
        set_config('mail.from', $from);
        same(false, send_mail('anna@example.org', 'Subject', 'Body'), 'mail.from case ' . $i);
    }
    set_config('mail.from', 'noreply@example.org');
    foreach (['logg', 'MAIL', '', null, true] as $i => $transport) {
        set_config('mail.transport', $transport);
        same(null, mail_transport(), 'invalid transport case ' . $i);
        same(false, send_mail('anna@example.org', 'Subject', 'Body'), 'transport case ' . $i);
    }
    same([], mail_test_files($dir), 'nothing written in any case');
    set_config('mail.transport', 'log');
    same(true, send_mail('anna@example.org', 'Subject', 'Body'), 'works again with a valid configuration');
    mail_test_cleanup($dir);
});

test('send_mail: the subject is cleaned and encoded, header injection is impossible', function (): void {
    $dir = mail_test_setup();
    $subjectOf = function (string $subject) use ($dir): ?array {
        foreach (mail_test_files($dir) as $file) {
            unlink($file);
        }
        if (!send_mail('anna@example.org', $subject, 'Body')) {
            return null;
        }
        $raw = (string) file_get_contents(mail_test_files($dir)[0]);
        [$h] = mail_test_parse($raw);
        return [$h, explode("\r\n\r\n", $raw, 2)[0]];
    };

    [$h, $head] = $subjectOf("Hi\r\nBcc: evil@example.org");
    ok(!isset($h['Bcc']) && !str_contains($head, "\r\nBcc:"), 'CRLF in the subject cannot start a header');
    same('Hi Bcc: evil@example.org', mb_decode_mimeheader($h['Subject']), 'the text stays in the subject');

    [$h] = $subjectOf("A\u{200B}B\u{202E}C\u{0007}D");
    same('A B C D', mb_decode_mimeheader($h['Subject']), 'invisible and control characters become spaces');
    [$h] = $subjectOf('Confirm your address');
    same('Confirm your address', $h['Subject'], 'plain ASCII is left as it is');
    $long = str_repeat('ä', 150);
    [$h, $head] = $subjectOf($long);
    same(str_repeat('ä', 100), mb_decode_mimeheader($h['Subject']), 'cut to 100 characters');
    ok(max(array_map('strlen', explode("\r\n", $head))) <= 78, 'a long non-ASCII subject is folded into lines of at most 78 characters');

    same(null, $subjectOf(''), 'empty subject');
    same(null, $subjectOf(" \r\n\t "), 'only whitespace');
    same(null, $subjectOf("invalid \xff UTF-8"), 'invalid UTF-8');
    mail_test_cleanup($dir);
});

test('send_mail: line endings and encoding of the body', function (): void {
    $dir = mail_test_setup();
    $bodyOf = function (string $body) use ($dir): ?string {
        foreach (mail_test_files($dir) as $file) {
            unlink($file);
        }
        if (!send_mail('anna@example.org', 'Subject', $body)) {
            return null;
        }
        return mail_test_parse((string) file_get_contents(mail_test_files($dir)[0]))[1];
    };
    $expected = "one\r\ntwo\r\n\r\nthree";
    same($expected, $bodyOf("one\ntwo\n\nthree"), 'LF');
    same($expected, $bodyOf("one\r\ntwo\r\n\r\nthree"), 'CRLF');
    same($expected, $bodyOf("one\rtwo\r\rthree"), 'CR');
    same("a\r\n.\r\nb", $bodyOf("a\n.\nb"), 'a line with only a dot survives');
    same("Größe: ä ö ü ß €", $bodyOf("Größe: ä ö ü ß €"), 'non-ASCII text');
    $url = 'https://example.org/en/register/' . str_repeat('x', 300);
    same($url, $bodyOf($url), 'a very long line');
    same(null, $bodyOf("invalid \xff UTF-8"), 'invalid UTF-8 body');
    mail_test_cleanup($dir);
});

test('mail_compose: fixed headers, envelope address, subject folding', function (): void {
    $dir = mail_test_setup();
    $m = mail_compose('Anna@Example.org', 'Subject', 'Body', 1_800_000_000);
    same('anna@example.org', $m['to'] ?? null, 'normalised recipient');
    same(gmdate('r', 1_800_000_000), $m['headers']['Date'] ?? null, 'Date from the given time');
    foreach ($m['headers'] as $name => $value) {
        if ($name !== 'Subject') {
            same(false, str_contains($value, "\r") || str_contains($value, "\n"), 'no line break in ' . $name);
        }
    }
    same(null, mail_compose('not-an-address', 'Subject', 'Body'), 'invalid recipient');

    $folded = mail_compose('anna@example.org', str_repeat('Überschrift ', 8), 'Body')['headers']['Subject'];
    ok(str_contains($folded, "\r\n "), 'a long non-ASCII subject is folded');
    same(0, preg_match('/\r\n(?![ \t])/', $folded), 'every fold is followed by whitespace');

    same(null, $m['envelope'], 'no envelope address by default');
    foreach (['bounce@example.org' => 'bounce@example.org', 'Bounce+x@Example.org' => 'bounce+x@example.org', " x@example.org\n" => 'x@example.org'] as $in => $out) {
        set_config('mail.envelope_from', $in);
        same($out, mail_compose('anna@example.org', 'S', 'B')['envelope'], 'envelope ' . json_encode($in) . ' (normalised, surrounding whitespace trimmed)');
    }
    foreach (["o'brien@example.org", 'änna@example.org', "x@example.org\nBcc: y@example.org", 'a b@example.org', '-oQ/tmp@example.org', ['x@example.org']] as $i => $bad) {
        set_config('mail.envelope_from', $bad);
        same(null, mail_compose('anna@example.org', 'S', 'B')['envelope'], 'ignored envelope case ' . $i);
    }
    mail_test_cleanup($dir);
});

test('mail_deliver_mail with a fake sendmail (Linux and CI only)', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        ok(true, 'skipped: on Windows mail() talks SMTP and ignores sendmail_path');
        return;
    }
    $out = (string) tempnam(sys_get_temp_dir(), 'ssmail');
    $sendmail = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SS_ROOT . '/tests/fake-sendmail.php') . ' ' . escapeshellarg($out);

    // A child PHP process sends through the real mail(); sendmail_path can only be set that way (it is not settable with ini_set).
    $send = function (?string $envelope) use ($sendmail, $out): array {
        file_put_contents($out, '');
        $mail = ['transport' => 'mail', 'from' => 'noreply@example.org', 'envelope_from' => $envelope, 'log_dir' => null];
        $code = '$_SERVER["REQUEST_URI"] = "/"; require ' . var_export(SS_ROOT . '/src/bootstrap.php', true)
            . '; $GLOBALS["ss_config"]["mail"] = ' . var_export($mail, true)
            . '; exit(send_mail("Anna@Example.org", "Bitte bestätigen – SurveyScopes", "Hallo\nhttps://example.org/en/register/abc") ? 0 : 1);';
        $process = proc_open([PHP_BINARY, '-d', 'sendmail_path=' . $sendmail, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $status = proc_close($process);
        $recorded = json_decode((string) file_get_contents($out), true);
        return [$status, $stdout . $stderr, is_array($recorded) ? $recorded : ['args' => [], 'message' => '']];
    };

    [$status, $noise, $got] = $send('bounce@example.org');
    same(0, $status, 'mail() reported success');
    same('', trim($noise), 'no warnings or output from the child');
    same(['-fbounce@example.org'], $got['args'], 'envelope address passed with -f');
    [$head, $body] = preg_split('/\r?\n\r?\n/', $got['message'], 2);
    $lines = preg_split('/\r?\n/', $head);
    ok(in_array('To: anna@example.org', $lines, true), 'To header');
    ok(in_array('From: ' . mail_from_header('noreply@example.org', site_name()), $lines, true), 'From header');
    ok(in_array('Content-Type: text/plain; charset=UTF-8', $lines, true), 'Content-Type header');
    // mbstring leaves a leading all-ASCII word unencoded ("Subject: Bitte =?UTF-8?B?...?="), so check the
    // decoded value and that the non-ASCII part is MIME-encoded, not the exact prefix.
    $subjects = array_values(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'Subject: ')));
    same(1, count($subjects), 'exactly one Subject header line');
    $subject = $subjects[0] ?? '';
    ok(str_contains($subject, '=?UTF-8?B?'), 'Subject header is MIME-encoded');
    ok(preg_match('/^[\x20-\x7e]*$/', $subject) === 1, 'Subject header is pure ASCII');
    same('Bitte bestätigen – SurveyScopes', mb_decode_mimeheader(substr($subject, strlen('Subject: '))), 'Subject decodes to the original');
    same("Hallo\nhttps://example.org/en/register/abc", rtrim(str_replace("\r\n", "\n", quoted_printable_decode($body))), 'body');

    [$status, , $got] = $send(null);
    same(0, $status, 'success without an envelope address');
    same([], $got['args'], 'no -f without envelope_from');
    unlink($out);
});

test('test_db_allowed: the database tests only run on test databases', function (): void {
    foreach (['surveyscopes_test', 'test', 'app_test', 'Surveyscopes_TEST'] as $name) {
        same(true, test_db_allowed($name, null), 'named like a test database: ' . $name);
    }
    foreach (['surveyscopes', 'surveyscopes_dev', 'surveyscopes_prod', 'testing', 'test_surveyscopes', 'mytest', 'surveyscopes_test_old', ''] as $name) {
        same(false, test_db_allowed($name, null), 'refused without confirmation: ' . json_encode($name));
    }
    same(true, test_db_allowed('surveyscopes', 'surveyscopes'), 'confirmed by exact name');
    same(true, test_db_allowed('surveyscopes_dev', 'surveyscopes_dev'), 'confirmed by exact name (dev)');
    same(false, test_db_allowed('surveyscopes', 'Surveyscopes'), 'confirmation is case-sensitive');
    same(false, test_db_allowed('surveyscopes', 'surveyscopes_dev'), 'confirmation for another database');
    same(false, test_db_allowed('surveyscopes', ''), 'empty confirmation');
    same(false, test_db_allowed('surveyscopes', '1'), 'a bare "1" is not a confirmation');
    same(false, test_db_allowed('surveyscopes', null), 'no confirmation');
});

/* ------------------------------------------- accounts, preferences, reset */

test('mail_from_header: site name as encoded display name', function (): void {
    same('noreply@example.org', mail_from_header('noreply@example.org', ''), 'no name: address only');
    same('noreply@example.org', mail_from_header('noreply@example.org', " \t\u{200B}"), 'only invisible characters: address only');
    $h = mail_from_header('noreply@example.org', 'Uni Köln Surveys');
    same('Uni Köln Surveys <noreply@example.org>', mb_decode_mimeheader($h), 'round trip');
    $evil = mail_from_header('noreply@example.org', "Evil, \"Name\" <x@evil.example>\r\nBcc: all@example.org");
    ok(!str_contains($evil, "\n") && !str_contains($evil, "\r"), 'no line break in the header');
    ok(str_ends_with($evil, ' <noreply@example.org>'), 'the real address stays the only address');
    ok(preg_match('/^=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?= </', $evil) === 1, 'name is one encoded word');
    $long = mail_from_header('noreply@example.org', str_repeat('Ü', 60));
    ok(strlen(explode(' ', $long)[0]) <= 75, 'encoded word at most 75 characters');
    same(str_repeat('Ü', 22) . ' <noreply@example.org>', mb_decode_mimeheader($long), 'cut at a character boundary (45 bytes)');
});

test('password_changed_since_login', function (): void {
    $t = 1_800_000_000;
    $at = static fn (int $ts): string => gmdate('Y-m-d H:i:s', $ts);
    same(false, password_changed_since_login(null, ['login_at' => $t]), 'never changed');
    same(false, password_changed_since_login($at($t - 60), ['login_at' => $t]), 'changed before login');
    same(false, password_changed_since_login($at($t), ['login_at' => $t]), 'same second');
    same(true, password_changed_since_login($at($t + 1), ['login_at' => $t]), 'changed after login');
    same(false, password_changed_since_login($at($t + 1), ['login_at' => $t, 'password_at' => $t + 1]), 'changed in this session');
    same(true, password_changed_since_login($at($t + 5), ['login_at' => $t, 'password_at' => $t + 1]), 'changed again elsewhere');
    same(true, password_changed_since_login($at($t), []), 'session without times');
});

test('request_origin', function (): void {
    $saved = $_SERVER;
    $cases = [
        ['surveys.example.org', '', 'http://surveys.example.org'],
        ['Surveys.Example.org:8443', 'on', 'https://surveys.example.org:8443'],
        ['127.0.0.1:8000', '', 'http://127.0.0.1:8000'],
        ['[::1]:8080', '1', 'https://[::1]:8080'],
        ['evil.example/path', '', null],
        ['evil.example@good.example', '', null],
        ["good.example\r\nX: y", '', null],
        ['', '', null],
        ['-bad.example', '', null],
        ["good.example\n", '', null],
        ['good.example:99999x', '', null],
    ];
    foreach ($cases as [$host, $https, $expected]) {
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['HTTPS'] = $https;
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        same($expected, request_origin(), 'Host ' . json_encode($host));
    }
    $_SERVER = $saved;
});

test('trusted_base_url: config base_url only', function (): void {
    $before = $GLOBALS['ss_config']['base_url'] ?? null;
    $saved = $_SERVER;
    set_config('base_url', 'https://surveys.example.org/');
    same('https://surveys.example.org', trusted_base_url(), 'config, trailing slash removed');
    set_config('base_url', 'HTTPS://Surveys.Example.org:8443');
    same('https://surveys.example.org:8443', trusted_base_url(), 'config is normalised');

    // Nothing configured: null, whatever the request says (no fallback to the Host header).
    $_SERVER['HTTP_HOST'] = 'evil.example';
    $_SERVER['HTTPS'] = 'on';
    foreach ([null, '', '   '] as $unset) {
        set_config('base_url', $unset);
        same(null, trusted_base_url(), 'not configured: ' . json_encode($unset));
    }
    set_config('base_url', ['https://surveys.example.org']);
    same(null, trusted_base_url(), 'not a string');
    // A broken config value gives null, never a half-valid address.
    foreach (['https://surveys.example.org/path', 'surveys.example.org', 'https://u:p@surveys.example.org', 'javascript:alert(1)'] as $bad) {
        set_config('base_url', $bad);
        same(null, trusted_base_url(), 'invalid config ' . $bad);
    }
    $_SERVER = $saved;
    $GLOBALS['ss_config']['base_url'] = $before;
});

test('base_url is a config-only key: null default, no editable setting', function (): void {
    $defaults = require SS_ROOT . '/config/defaults.php';
    ok(array_key_exists('base_url', $defaults) && $defaults['base_url'] === null, 'config/defaults.php: base_url defaults to null');
    ok(!in_array('base_url', Settings::EDITABLE, true), 'base_url is not an editable setting');
    ok(!function_exists('remember_base_url') && !function_exists('configured_base_url'), 'no learning or settings-based helpers');
    foreach (['admin/settings.php', 'setup.php', 'src/setup.php', 'login.php', 'src/account.php', 'src/repositories/Settings.php'] as $file) {
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string) file_get_contents(SS_ROOT . '/' . $file));
        ok(preg_match('/Settings::(?:set|delete)\(\s*[\'"]_?base_url[\'"]|\$_(?:POST|REQUEST)\[\s*[\'"]base_url[\'"]|setting\(\s*[\'"]_?base_url[\'"]/', $code) !== 1,
            $file . ' neither saves, reads nor takes base_url from a form or the settings table');
    }
    foreach (['templates/setup.php', 'templates/admin/settings.php'] as $file) {
        ok(!str_contains((string) file_get_contents(SS_ROOT . '/' . $file), 'name="base_url"'), $file . ' has no base_url input');
    }
});
test('valid_base_url applies the host rules of request_origin', function (): void {
    same('https://surveys.example.org', valid_base_url('https://surveys.example.org'), 'plain');
    same('https://surveys.example.org', valid_base_url('  HTTPS://Surveys.Example.org/ '), 'trimmed, lower case, one trailing slash');
    same('http://127.0.0.1:8000', valid_base_url('http://127.0.0.1:8000'), 'http with an IP and port is fine (development)');
    same('https://[::1]:8080', valid_base_url('https://[::1]:8080'), 'IPv6 literal');
    // The same malformed hosts that request_origin() refuses are refused as a site address.
    $saved = $_SERVER;
    foreach (['evil.example/path', 'evil.example@good.example', "good.example\r\nX: y", '', '-bad.example', "good.example\n", 'good.example:99999x', 'bad_host.example', 'exa mple.org', 'good.example?x=1', 'good.example#x'] as $host) {
        $_SERVER['HTTP_HOST'] = $host;
        $_SERVER['HTTPS'] = 'on';
        same(null, request_origin(), 'request_origin refuses Host ' . json_encode($host));
        same(null, valid_base_url('https://' . $host), 'valid_base_url refuses the same host ' . json_encode($host));
    }
    $_SERVER = $saved;
    foreach (['', 'surveys.example.org', '//surveys.example.org', 'ftp://surveys.example.org', 'javascript:alert(1)', 'https://', 'https:///x',
        'https://surveys.example.org/path', 'https://surveys.example.org//', 'https://surveys.example.org?x=1', 'https://surveys.example.org#x',
        'https://user@surveys.example.org', 'https://user:pw@surveys.example.org', "https://surveys.example.org\r\nX: y", "https://sur\0veys.example.org",
        'https://surveys.example.org:99999x'] as $bad) {
        same(null, valid_base_url($bad), 'refused: ' . json_encode($bad));
    }
    same(null, valid_base_url(null), 'null');
    same(null, valid_base_url(['https://surveys.example.org']), 'array');
});

test('password_reset_lookup rejects malformed tokens', function (): void {
    same(null, password_reset_lookup(null), 'null');
    same(null, password_reset_lookup(['a']), 'array');
    same(null, password_reset_lookup('abc'), 'too short');
    same(null, password_reset_lookup(str_repeat('g', 64)), 'not hex');
    same(null, password_reset_lookup(str_repeat('A', 64)), 'upper case');
});

/* --------------------------------------------- hosts with disabled functions */

test('error_log() disabled by the host: errors still end cleanly and are logged', function (): void {
    $log = SS_ROOT . '/data/logs/surveyscopes.log';
    clearstatcache();
    $before = is_file($log) ? (int) filesize($log) : 0;
    $script = tempnam(sys_get_temp_dir(), 'ss');
    file_put_contents($script, "<?php
\$_SERVER['REQUEST_URI'] = '/';
require "
        . var_export(dirname(__DIR__) . '/src/bootstrap.php', true)
        . ";
throw new RuntimeException('simulated failure on a restricted host');
");
    $proc = proc_open([PHP_BINARY, '-d', 'disable_functions=error_log', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    unlink($script);
    same(1, $code, 'exit code');
    ok(str_contains($stderr, 'startup failed: RuntimeException'), 'the normal error line, no fatal error');
    ok(!str_contains($stdout . $stderr, 'undefined function'), 'no "Call to undefined function error_log()"');
    clearstatcache();
    $content = is_file($log) ? (string) file_get_contents($log, false, null, $before) : '';
    ok(str_contains($content, 'simulated failure on a restricted host'), 'message written to data/logs/surveyscopes.log');
});

test('no unguarded calls of functions that hosts disable', function (): void {
    $files = array_merge(glob(SS_ROOT . '/*.php') ?: [], glob(SS_ROOT . '/admin/*.php') ?: [], glob(SS_ROOT . '/src/*.php') ?: [],
        glob(SS_ROOT . '/src/repositories/*.php') ?: [], glob(SS_ROOT . '/templates/*.php') ?: [], glob(SS_ROOT . '/templates/admin/*.php') ?: []);
    $bad = [];
    foreach ($files as $file) {
        if (basename($file) === 'log.php') {
            continue; // app_log() itself checks function_exists('error_log')
        }
        $code = (string) file_get_contents($file);
        $lines = explode("\n", $code);
        $tokens = array_values(array_filter(token_get_all($code), static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($tokens as $i => $t) {
            if (!is_array($t) || $t[0] !== T_STRING || !in_array(strtolower($t[1]), ['error_log', 'mail', 'chmod'], true)) {
                continue;
            }
            $prev = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            if ($next !== '(' || (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true))) {
                continue; // not a call of the global function
            }
            $context = implode("\n", array_slice($lines, max(0, $t[2] - 5), 5));
            if (!str_contains($context, "function_exists('" . strtolower($t[1]) . "')")) {
                $bad[] = basename($file) . ':' . $t[2] . ' ' . $t[1] . '()';
            }
        }
    }
    same([], $bad, 'error_log(), mail() and chmod() only right after a function_exists() check (use app_log() for logging)');
});

/* ------------------------------------------------------------ registration */

test('registration_check_token rejects malformed tokens', function (): void {
    foreach (['', 'abc', str_repeat('g', 64), str_repeat('A', 64), str_repeat('0', 63), str_repeat('0', 65), str_repeat('0', 64) . "\n", ' ' . str_repeat('0', 64)] as $bad) {
        same(null, registration_check_token($bad), 'malformed: ' . json_encode($bad));
    }
});

test('registration: settings, attempt type and token helpers', function (): void {
    ok(in_array('register', LoginAttempts::TYPES, true), "login_attempts knows the 'register' type");
    $defaults = require SS_ROOT . '/config/defaults.php';
    foreach (['max_attempts_register' => 5, 'max_attempts_register_ip' => 30, 'register_link_hours' => 24] as $key => $value) {
        same($value, $defaults['auth'][$key] ?? null, 'config/defaults.php auth.' . $key);
        same($value, SS_AUTH_DEFAULTS[$key] ?? null, 'fallback for auth.' . $key);
    }
    ok(file_exists(SS_ROOT . '/register.php') && file_exists(SS_ROOT . '/register-confirm.php'), 'two top-level pages (.htaccess routes single path segments)');
    ok(!file_exists(SS_ROOT . '/register/confirm.php'), 'no nested page');
});

test('registration code never builds links from the request', function (): void {
    foreach (['src/registration.php', 'register.php', 'register-confirm.php', 'templates/register.php', 'templates/register-confirm.php'] as $file) {
        $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', (string) file_get_contents(SS_ROOT . '/' . $file));
        ok(!str_contains($code, 'HTTP_HOST') && !str_contains($code, 'FORWARDED') && !str_contains($code, 'request_origin')
            && preg_match('/absolute\s*:\s*true|url\([^)]*,[^)]*,\s*true\s*\)/', $code) !== 1, $file . ' does not use the Host header or an absolute URL from the request');
    }
    $code = (string) file_get_contents(SS_ROOT . '/src/registration.php');
    ok(str_contains($code, "mail_link_base('registration')"), 'the link base comes from mail_link_base()');
    ok(str_contains($code, "RegistrationTokens::create(\$address, hash('sha256', \$token),"), 'only the hash of the token is stored');
});

/*
 * render() puts the page variables in the same scope as the layout header, the partials it
 * includes and the page template, and the layout runs first. A layout that assigns a variable
 * with the name of a page variable silently replaces the page's value (this once pre-checked the
 * "administrator" box of "add member" for every admin, and showed the site description in the
 * survey description field). This test keeps the two sets of names apart.
 */
function render_scope_assigned(string $file): array
{
    $tokens = token_get_all((string) file_get_contents($file));
    $n = count($tokens);
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_VARIABLE) {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        $next = $tokens[$j] ?? null;
        $assigns = $next === '=' || (is_array($next) && in_array($next[0], [T_PLUS_EQUAL, T_MINUS_EQUAL, T_CONCAT_EQUAL, T_COALESCE_EQUAL], true));
        $k = $i - 1;
        while ($k >= 0 && is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE) {
            $k--;
        }
        $loops = $k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], [T_AS, T_DOUBLE_ARROW], true);
        if ($assigns || $loops) {
            $out[ltrim($tokens[$i][1], '$')] = true;
        }
    }
    return $out;
}

/** Keys of the second argument of every render('template', [...]) call in a file: [template => [keys]]. */
function render_call_keys(string $file): array
{
    $t = token_get_all((string) file_get_contents($file));
    $n = count($t);
    $calls = [];
    for ($i = 0; $i < $n; $i++) {
        if (!(is_array($t[$i]) && $t[$i][0] === T_STRING && $t[$i][1] === 'render')) {
            continue;
        }
        $j = $i + 1;
        while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if ($t[$j] !== '(') {
            continue;
        }
        $j++;
        while (is_array($t[$j]) && $t[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (!is_array($t[$j]) || $t[$j][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $template = trim($t[$j][1], "'\"");
        $depth = 0;
        $keys = [];
        for ($k = $j + 1; $k < $n; $k++) {
            $tk = $t[$k];
            if ($tk === '[' || $tk === '(') {
                $depth++;
            } elseif ($tk === ']' || $tk === ')') {
                $depth--;
                if ($depth < 0 || ($depth === 0 && $tk === ')')) {
                    break;
                }
            }
            if ($depth === 1 && is_array($tk) && $tk[0] === T_CONSTANT_ENCAPSED_STRING) {
                $m = $k + 1;
                while (is_array($t[$m]) && $t[$m][0] === T_WHITESPACE) {
                    $m++;
                }
                if (is_array($t[$m]) && $t[$m][0] === T_DOUBLE_ARROW) {
                    $keys[] = trim($tk[1], "'\"");
                }
            }
        }
        $calls[] = [$template, $keys];
    }
    return $calls;
}

test('render(): no page variable has the name of a variable the layout or its partials assign', function (): void {
    $root = dirname(__DIR__);
    $layout = [
        'admin' => ['templates/admin-layout-header.php', 'templates/admin-layout-footer.php', 'templates/partials/head.php', 'templates/partials/user-menu.php'],
        'public' => ['templates/layout-header.php', 'templates/layout-footer.php', 'templates/partials/head.php', 'templates/partials/user-menu.php'],
    ];
    $taken = [];
    foreach ($layout as $kind => $files) {
        $taken[$kind] = [];
        foreach ($files as $file) {
            foreach (array_keys(render_scope_assigned($root . '/' . $file)) as $name) {
                $taken[$kind][$name] = $file;
            }
        }
    }
    // head.php reads $noIndex / $noFollow (passed by the page) and gives them a default: no clash
    $allowed = ['noIndex', 'noFollow'];
    $handlers = array_merge(glob($root . '/*.php') ?: [], glob($root . '/admin/*.php') ?: [], glob($root . '/src/*.php') ?: []);
    $checked = 0;
    foreach ($handlers as $handler) {
        foreach (render_call_keys($handler) as [$template, $keys]) {
            $checked++;
            $kind = str_starts_with($template, 'admin/') || in_array('adminLayout', $keys, true) ? 'admin' : 'public';
            foreach ($keys as $key) {
                ok(in_array($key, $allowed, true) || !isset($taken[$kind][$key]),
                    basename($handler) . ' passes \'' . $key . '\' to ' . $template . ', but ' . ($taken[$kind][$key] ?? '') . ' assigns $' . $key . ' first and replaces it');
            }
        }
    }
    ok($checked >= 30, 'the scan found the render() calls (' . $checked . ')');
    // the scan itself must see the names it is meant to guard
    ok(isset($taken['admin']['isAdmin'], $taken['admin']['pending'], $taken['admin']['siteName'], $taken['public']['siteName']), 'the scan sees the layout variables it is meant to guard');
});

test('app.css: every colour comes from a token; each scheme redefines each colour token with its rgb triplet', function (): void {
    $css = (string) file_get_contents(dirname(__DIR__) . '/assets/css/app.css');
    preg_match('/^:root \{(.*?)^\}/ms', $css, $m);
    $root = $m[1] ?? '';
    ok($root !== '', 'the base palette block is found');
    $blocks = [];
    foreach (array_slice(SS_COLOR_SCHEMES, 1) as $scheme) {
        preg_match('/^html\[data-scheme="' . preg_quote($scheme, '/') . '"\] \{(.*?)^\}/ms', $css, $m);
        $blocks[$scheme] = $m[1] ?? '';
        ok($blocks[$scheme] !== '', 'palette block for ' . $scheme);
    }
    // colour values may only appear in the palette blocks (and in comments)
    $rest = str_replace(array_merge([$root], array_values($blocks)), '', $css);
    $rest = preg_replace('#/\*.*?\*/#s', '', $rest);
    preg_match_all('/#[0-9a-fA-F]{3,8}\b|rgba?\(\s*\d/', (string) $rest, $literals);
    same([], $literals[0], 'no hex or rgb() literal outside the palette blocks');
    $hex = static fn (string $block, string $token): ?string => preg_match('/--ss-' . preg_quote($token, '/') . ':\s*(#[0-9a-fA-F]{6})/', $block, $x) === 1 ? strtolower($x[1]) : null;
    $triplet = static fn (string $block, string $token): ?string => preg_match('/--ss-' . preg_quote($token, '/') . ':\s*(\d+),\s*(\d+),\s*(\d+)/', $block, $x) === 1 ? sprintf('#%02x%02x%02x', $x[1], $x[2], $x[3]) : null;
    $tokens = ['accent', 'accent-dark', 'accent-soft', 'accent-wash', 'accent-rgb', 'accent-dark-rgb', 'ink', 'ink-soft', 'ink-rgb', 'muted', 'faint', 'ground', 'border'];
    foreach ($tokens as $token) {
        ok(preg_match('/--ss-' . preg_quote($token, '/') . ':/', $root) === 1, '--ss-' . $token . ' exists in the base palette');
    }
    same($hex($root, 'accent'), $triplet($root, 'accent-rgb'), 'accent: base hex = base triplet');
    same($hex($root, 'accent-dark'), $triplet($root, 'accent-dark-rgb'), 'accent dark: hex = triplet');
    $accents = [$hex($root, 'accent')];
    foreach ($blocks as $scheme => $block) {
        foreach ($tokens as $token) {
            ok(preg_match('/--ss-' . preg_quote($token, '/') . ':/', $block) === 1, '--ss-' . $token . ' is redefined for ' . $scheme);
        }
        same($hex($block, 'accent'), $triplet($block, 'accent-rgb'), $scheme . ': accent hex = its triplet');
        same($hex($block, 'accent-dark'), $triplet($block, 'accent-dark-rgb'), $scheme . ': dark hex = its triplet');
        same(strtolower(SS_SCHEME_THEME_COLOR[$scheme]), $hex($block, 'accent-dark'), $scheme . ': browser toolbar colour = the dark accent');
        ok(is_file(dirname(__DIR__) . '/assets/img/logo-' . $scheme . '.svg'), $scheme . ': has a logo');
        $accents[] = $hex($block, 'accent');
    }
    same(count(SS_COLOR_SCHEMES), count(array_unique($accents)), 'every scheme has its own accent');
    same(10, count(SS_COLOR_SCHEMES), 'ten schemes');
    // Bootstrap's own triplets follow the tokens instead of being copied
    ok(preg_match('/--bs-primary-rgb:\s*var\(--ss-accent-rgb\)/', $root) === 1 && preg_match('/--bs-link-color-rgb:\s*var\(--ss-accent-dark-rgb\)/', $root) === 1, 'Bootstrap primary and link triplets come from the tokens');
    ok(preg_match('/--bs-btn-focus-shadow-rgb:\s*var\(--ss-accent-rgb\)/', $css) === 1, 'and the button focus shadow');
    // the accent was once called "green" in every scheme: no trace of that name may be left
    same(0, preg_match_all('/--ss-green/', $css), 'no --ss-green variable left');
    // every token the file uses is defined in the base block (a typo would silently drop the declaration)
    preg_match_all('/var\((--ss-[a-z0-9-]+)\)/', $css, $used);
    foreach (array_unique($used[1]) as $name) {
        ok(preg_match('/^\s*' . preg_quote($name, '/') . ':/m', $root) === 1, $name . ' is defined in :root');
    }
    foreach (['space-1', 'space-2', 'space-3', 'space-4', 'space-5', 'space-6', 'text-xs', 'text-sm', 'text-md', 'text-lg', 'text-xl', 'text-2xl', 'text-display', 'weight-normal', 'weight-medium', 'weight-semibold', 'weight-bold', 'radius-sm', 'radius-md', 'radius-pill'] as $token) {
        ok(preg_match('/^\s*--ss-' . preg_quote($token, '/') . ':/m', $root) === 1, '--ss-' . $token . ' exists in the scale');
        foreach ($blocks as $scheme => $block) {
            ok(!str_contains($block, '--ss-' . $token . ':'), 'a scheme does not redefine the scale: ' . $scheme . ' ' . $token);
        }
    }

    // Form controls follow the scheme. Bootstrap compiles its own blue into checked and focused checkboxes
    // and radios, so those rules are restated here from the accent; the edge of every control is the
    // control border (derived from the ink, so it follows each scheme and keeps its contrast).
    ok(preg_match('/^\s*--ss-control-border:\s*color-mix\(in srgb, var\(--ss-ink\) (\d+)%, var\(--ss-surface\)\)/m', $root, $mix) === 1 && (int) $mix[1] >= 50, '--ss-control-border is the ink mixed into the field colour, at least half');
    foreach ($blocks as $scheme => $block) {
        ok(!str_contains($block, '--ss-control-border'), 'a scheme does not redefine the control border: ' . $scheme);
    }
    $rule = static fn (string $selector): string => preg_match('/(?:^|[}\/])\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $m) === 1 ? $m[1] : '';
    ok(str_contains($rule('.form-check-input:checked'), 'background-color: var(--ss-accent)') && str_contains($rule('.form-check-input:checked'), 'border-color: var(--ss-accent)'), 'a checked checkbox or radio is drawn in the accent');
    ok(str_contains($rule('.form-check-input:focus'), 'var(--ss-accent)') && str_contains($rule('.form-check-input:focus'), 'var(--ss-accent-rgb)'), 'and so is its focus ring');
    foreach (['.form-check-input'] as $selector) {
        ok(str_contains($rule($selector), 'border-color: var(--ss-control-border)'), $selector . ' has the control border');
    }
    ok(preg_match('/\.form-control,\s*\.form-select\s*\{[^}]*border-color:\s*var\(--ss-control-border\)/', $css) === 1, 'inputs and selects have the control border');
    ok(!str_contains($css, '#0d6efd') && !str_contains($css, '13, 110, 253'), 'Bootstrap\'s own blue is not written into the theme');
    ok(preg_match('/\.survey-shell\s*\{[^}]*max-width:\s*46rem[^}]*margin-inline:\s*auto/', $css) === 1, 'the survey column is centred by its own rule, not by the grid');
    // the list of public surveys: rows that look clickable
    ok(preg_match('/\.survey-item\[open\]\s*\{[^}]*var\(--ss-accent-soft\)/', $css) === 1, 'an open survey in the list is tinted');
    ok(preg_match('/\.survey-item:not\(\[open\]\) > summary:hover[^{]*\{[^}]*var\(--ss-accent-wash\)/', $css) === 1, 'a closed row has a hover state');
    ok(preg_match('/\.survey-item > summary::after\s*\{[^}]*border-right:[^;}]*var\(--ss-accent\)[^}]*border-bottom:[^;}]*var\(--ss-accent\)/', $css) === 1 && preg_match('/\.survey-item > summary::after\s*\{[^}]*rotate\(45deg\)/', $css) === 1 && preg_match('/\.survey-item\[open\] > summary::after\s*\{[^}]*rotate\(-135deg\)/', $css) === 1, 'a chevron in the accent colour shows that a row opens, and turns over when it is open');
    ok(preg_match('/\.survey-item > summary\s*\{[^}]*padding:\s*var\(--ss-space-4\) var\(--ss-space-5\)[^}]*cursor:\s*pointer/', $css) === 1 && preg_match('/\.survey-item-title\s*\{[^}]*var\(--ss-text-lg\)/', $css) === 1, 'rows have generous padding and a larger title, from the tokens');
    $separator = $rule('.survey-page + .survey-page');
    ok(str_contains($separator, 'border-top: 1px solid var(--ss-border)') && str_contains($separator, 'padding-top: var(--ss-space-6)') && str_contains($separator, 'margin-top: var(--ss-space-6)'), 'a page after the first is set off by a rule and space, whether or not it has a title');
});

test('admin search destinations: a hand-kept list, so every entry must still lead somewhere and have its words in both languages', function (): void {
    $root = dirname(__DIR__);
    $en = require $root . '/lang/en.php';
    $de = require $root . '/lang/de.php';
    $pages = Pages::EDITABLE;
    foreach (SS_ADMIN_DESTINATIONS as [$labels, $route, $query]) {
        $file = $root . '/' . $route . '.php';
        ok(is_file($file), 'the route ' . $route . ' is a page');
        foreach ($labels as $key) {
            ok(isset($en[$key]) && isset($de[$key]), 'label ' . $key . ' exists in both languages');
        }
        if (isset($query['page'])) {
            ok(in_array($query['page'], $pages, true), 'content page ' . $query['page'] . ' is editable');
        }
    }
    // every editable content page and every admin page of the sidebar is reachable through the search
    foreach ($pages as $key) {
        $hit = array_filter(SS_ADMIN_DESTINATIONS, static fn (array $d): bool => ($d[2]['page'] ?? null) === $key);
        ok($hit !== [], 'content page ' . $key . ' is in the search list');
    }
    foreach (['admin/settings', 'admin/members', 'admin/surveys', 'admin/member-add', 'admin/survey-add', 'password-change'] as $route) {
        ok(array_filter(SS_ADMIN_DESTINATIONS, static fn (array $d): bool => $d[1] === $route) !== [], $route . ' is in the search list');
    }
});
/* ------------------------------------------------------------ survey answers (all question types) */

/** A question as Questions::listForSurvey() returns it, for the validator tests. */
function unit_question(int $id, string $type, bool $required = false, array $keys = []): array
{
    $options = [];
    foreach ($keys as $i => $key) {
        $options[] = ['id' => $i + 1, 'position' => $i + 1, 'key' => $key, 'labels' => [], 'answer_count' => 0];
    }
    return ['id' => $id, 'type' => $type, 'required' => $required, 'options' => $options];
}

test('survey_validate_answers: text', function (): void {
    $q = [unit_question(1, 'text'), unit_question(2, 'text', true)];
    $r = survey_validate_answers($q, ['1' => "  two\r\nlines ", '2' => 'x']);
    same([1 => "two\nlines", 2 => 'x'], $r['answers'], 'cleaned like before: line breaks kept, ends trimmed');
    same([], $r['errors'], 'no errors');
    $r = survey_validate_answers($q, ['1' => '   ', '2' => '  ']);
    same([], $r['answers'], 'blank is not an answer');
    same([2 => 'survey.required_missing'], $r['errors'], 'only the required one is an error');
    $r = survey_validate_answers($q, ['1' => str_repeat('a', SS_ANSWER_MAX + 1), '2' => "bad \xff utf8"]);
    same([1 => 'survey.invalid_answer', 2 => 'survey.invalid_answer'], $r['errors'], 'too long, and not UTF-8');
    same(SS_ANSWER_MAX + 1, mb_strlen($r['values'][1], 'UTF-8'), 'what is shown again is cut to a safe length');
    $r = survey_validate_answers($q, ['2' => ['a'], '1' => ['b']]);
    same([2 => 'survey.required_missing'], $r['errors'], 'an array where text is expected counts as not answered');
    $r = survey_validate_answers($q, ['2' => 'ok', '99' => 'not a question of this survey']);
    same([2 => 'ok'], $r['answers'], 'unknown question ids are ignored');
});

test('survey_validate_answers: email', function (): void {
    $q = [unit_question(1, 'email'), unit_question(2, 'email', true)];
    $r = survey_validate_answers($q, ['1' => ' Ann.Lee+x@Example.org ', '2' => 'b@c.de']);
    same([1 => 'Ann.Lee+x@Example.org', 2 => 'b@c.de'], $r['answers'], 'trimmed, otherwise as typed');
    foreach (['plain', 'a@b', 'a@b..org', '@b.org', 'a@.org', 'a b@c.org', 'ä@b.org', 'a@bü.org', 'a@b.org, c@d.org', '<a@b.org>', str_repeat('a', 65) . '@b.org', str_repeat('a', 250) . '@b.org'] as $bad) {
        same([1 => 'survey.invalid_email'], survey_validate_answers([unit_question(1, 'email')], ['1' => $bad])['errors'], 'refused: ' . substr($bad, 0, 20));
    }
    same([1 => 'survey.invalid_email'], survey_validate_answers([unit_question(1, 'email')], ['1' => "a\xff@b.org"])['errors'], 'not UTF-8');
    same([], survey_validate_answers($q, ['2' => 'b@c.de'])['errors'], 'an optional address may be left out');
    same([2 => 'survey.required_missing'], survey_validate_answers($q, ['1' => 'a@b.org'])['errors'], 'a required one may not');
});

test('survey_validate_answers: integer', function (): void {
    $one = static fn (string $v): array => survey_validate_answers([unit_question(1, 'integer')], ['1' => $v]);
    foreach (['42' => '42', '-7' => '-7', ' 12 ' => '12', '007' => '7', '-0' => '0', '0' => '0', '999999999999999' => '999999999999999', '-999999999999999' => '-999999999999999'] as $in => $stored) {
        same([1 => $stored], $one((string) $in)['answers'], 'stored: ' . json_encode($in));
    }
    foreach (['1.5', '1,5', '1e3', '12a', 'a12', '+5', '--5', '- 5', '1 2', '0x1A', '1000000000000000', "\u{0663}", '1_000'] as $bad) {
        same([1 => 'survey.invalid_integer'], $one($bad)['errors'], 'refused: ' . json_encode($bad));
    }
    same([], $one('')['errors'] + $one('  ')['answers'], 'blank: not answered, no error');
    same([1 => 'survey.required_missing'], survey_validate_answers([unit_question(1, 'integer', true)], ['1' => ''])['errors'], 'blank and required');
    same('0', $one('0')['answers'][1], 'zero is an answer (not "empty")');
});

test('survey_validate_answers: single_choice', function (): void {
    $q = [unit_question(1, 'single_choice', false, ['yes', 'no']), unit_question(2, 'single_choice', true, ['a', 'b'])];
    $r = survey_validate_answers($q, ['1' => 'no', '2' => 'a']);
    same([1 => 'no', 2 => 'a'], $r['answers'], 'the option key is stored');
    foreach (['maybe', 'YES', ' yes', 'yes ', '0', 'a'] as $bad) {
        same(['1' => 'survey.invalid_choice'], array_map('strval', survey_validate_answers([$q[0]], ['1' => $bad])['errors']), 'not an option of this question: ' . json_encode($bad));
    }
    same([2 => 'survey.required_missing'], survey_validate_answers($q, ['1' => ''])['errors'], 'blank: only the required one is an error');
    same([1 => 'survey.required_missing'], survey_validate_answers([unit_question(1, 'single_choice', true, ['a'])], ['1' => ['a']])['errors'], 'an array is not a choice');
    same([], survey_validate_answers([unit_question(1, 'single_choice', false, [])], ['1' => ''])['errors'], 'a question without options can be left blank');
});

test('survey_validate_answers: multiselect', function (): void {
    $q = unit_question(1, 'multiselect', false, ['a', 'b', 'c']);
    $one = static fn (mixed $v, ?array $question = null): array => survey_validate_answers([$question ?? $q], ['1' => $v]);
    same([1 => ['a', 'c']], $one(['a', 'c'])['answers'], 'a list of keys');
    same([1 => ['a', 'c']], $one(['c', 'a'])['answers'], 'in the order of the options, not of the request');
    same([1 => ['b']], $one(['b', 'b', 'b'])['answers'], 'each at most once');
    same([1 => ['b']], $one('b')['answers'], 'a single string is one choice');
    same([], $one([])['answers'] + $one([])['errors'], 'nothing chosen: no answer, no error');
    same([], $one('')['answers'], 'an empty string: no answer');
    foreach ([['a', 'x'], ['x'], ['A'], [1], [['a']], ['a', null], ['a', ['b']], [' a']] as $bad) {
        same([1 => 'survey.invalid_choice'], $one($bad)['errors'], 'refused: ' . json_encode($bad));
    }
    same([1 => 'survey.required_missing'], $one([], unit_question(1, 'multiselect', true, ['a']))['errors'], 'required and nothing chosen');
    same([1 => 'survey.required_missing'], $one('', unit_question(1, 'multiselect', true, ['a']))['errors'], 'required and blank');
    $r = $one(['a', 'x']);
    same([1 => ['a', 'x']], $r['values'], 'what was sent is shown again');
    same(200, count($one(array_fill(0, 500, 'a'))['values'][1]), 'and cut to a safe number of entries');
});

test('survey_first_error: a wrong value is reported before a missing one', function (): void {
    same(null, survey_first_error([]), 'no errors');
    same('survey.required_missing', survey_first_error([1 => 'survey.required_missing', 2 => 'survey.required_missing']), 'only missing answers');
    same('survey.invalid_email', survey_first_error([1 => 'survey.required_missing', 2 => 'survey.invalid_email']), 'a wrong value first');
    same('survey.invalid_integer', survey_first_error([1 => 'survey.invalid_integer', 2 => 'survey.invalid_email']), 'the first wrong one');
    $r = survey_validate_answers([unit_question(1, 'email', true), unit_question(2, 'integer'), unit_question(3, 'text')], ['1' => '', '2' => 'x', '3' => 'fine']);
    same([1 => 'survey.required_missing', 2 => 'survey.invalid_integer'], $r['errors'], 'every question has its own error');
    same([3 => 'fine'], $r['answers'], 'and the good answer is kept');
    same('survey.invalid_integer', survey_first_error($r['errors']), 'the form shows the wrong value');
});

test('the survey form messages and type names exist in both languages', function (): void {
    $en = require dirname(__DIR__) . '/lang/en.php';
    $de = require dirname(__DIR__) . '/lang/de.php';
    $keys = ['survey.invalid_email', 'survey.invalid_integer', 'survey.invalid_choice', 'survey.invalid_answer', 'survey.required_missing', 'survey.submit_incomplete', 'survey.form_incomplete'];
    foreach (Questions::TYPES as $type) {
        $keys[] = 'survey.type_' . $type;
    }
    foreach ($keys as $key) {
        ok(isset($en[$key]) && isset($de[$key]) && $en[$key] !== '' && $de[$key] !== '', $key . ' exists in both languages');
    }
    foreach (Questions::TYPES as $type) {
        ok(is_file(dirname(__DIR__) . '/templates/partials/question-' . str_replace('_', '-', $type) . '.php'), 'a form partial for ' . $type);
    }
});

// ---- rules: which question groups and questions apply (src/survey_rules.php, no database) ----

test('survey_rule_operators: the operators of each question type; text and email only say whether it was answered', function (): void {
    same(['equals', 'not_equals', 'answered', 'not_answered'], survey_rule_operators('single_choice'), 'single_choice');
    same(['includes', 'not_includes', 'answered', 'not_answered'], survey_rule_operators('multiselect'), 'multiselect');
    same(['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'answered', 'not_answered'], survey_rule_operators('integer'), 'integer');
    same(['answered', 'not_answered'], survey_rule_operators('text'), 'text');
    same(['answered', 'not_answered'], survey_rule_operators('email'), 'email');
    same([], survey_rule_operators('nonsense'), 'an unknown type has none');
});

test('survey_rule_holds: every operator, answered and not', function (): void {
    $h = static fn (string $op, ?string $value, string $type, string|array|null $answer): bool => survey_rule_holds($op, $value, $type, $answer, true);
    // choices
    ok($h('equals', 'yes', 'single_choice', 'yes'), 'equals: the same key');
    ok(!$h('equals', 'yes', 'single_choice', 'no'), 'equals: another key');
    ok(!$h('equals', 'yes', 'single_choice', 'YES'), 'equals: keys are exact, not case-insensitive');
    ok($h('not_equals', 'yes', 'single_choice', 'no'), 'not_equals: another key');
    ok(!$h('not_equals', 'yes', 'single_choice', 'yes'), 'not_equals: the same key');
    ok($h('includes', 'b', 'multiselect', ['a', 'b']), 'includes: one of the chosen');
    ok(!$h('includes', 'c', 'multiselect', ['a', 'b']), 'includes: not chosen');
    ok(!$h('includes', 'b', 'multiselect', ['bb']), 'includes: a whole key, not part of one');
    ok($h('not_includes', 'c', 'multiselect', ['a', 'b']), 'not_includes: not chosen');
    ok(!$h('not_includes', 'a', 'multiselect', ['a', 'b']), 'not_includes: chosen');
    // answered / not answered, for every kind of answer
    foreach ([['text', 'x'], ['single_choice', 'k'], ['multiselect', ['k']], ['integer', '0']] as [$type, $answer]) {
        ok($h('answered', null, $type, $answer) && !$h('not_answered', null, $type, $answer), 'answered: ' . $type);
        ok(!$h('answered', null, $type, null) && $h('not_answered', null, $type, null), 'not answered: ' . $type);
    }
    // an unanswered source: the negations are true (they are the exact negation), nothing else says yes
    ok($h('not_equals', 'none', 'single_choice', null), 'unanswered: not_equals is true');
    ok($h('not_includes', 'x', 'multiselect', null), 'unanswered: not_includes is true');
    ok(!$h('equals', 'none', 'single_choice', null) && !$h('includes', 'x', 'multiselect', null), 'unanswered: equals and includes are false');
    foreach (['gt', 'gte', 'lt', 'lte', 'equals'] as $op) {
        ok(!$h($op, '5', 'integer', null), 'unanswered: ' . $op . ' on a number is false');
    }
    ok($h('not_equals', '5', 'integer', null), 'unanswered: not_equals on a number is true as well');
});

test('survey_rule_holds: a source that was not asked: only not_answered holds', function (): void {
    foreach ([
        ['equals', 'yes', 'single_choice'], ['not_equals', 'yes', 'single_choice'], ['includes', 'a', 'multiselect'], ['not_includes', 'a', 'multiselect'],
        ['answered', null, 'text'], ['gt', '5', 'integer'], ['gte', '5', 'integer'], ['lt', '5', 'integer'], ['lte', '5', 'integer'], ['equals', '5', 'integer'], ['not_equals', '5', 'integer'],
    ] as [$op, $value, $type]) {
        ok(!survey_rule_holds($op, $value, $type, null, false), 'not asked: ' . $op . ' on ' . $type . ' is false');
        ok(!survey_rule_holds($op, $value, $type, $type === 'multiselect' ? ['a'] : ($type === 'integer' ? '9' : 'yes'), false), 'not asked: ' . $op . ' is false even if an answer was sent');
    }
    ok(survey_rule_holds('not_answered', null, 'single_choice', null, false), 'not asked: not_answered is true');
    // and asked + blank is a different thing: the negations are true there
    ok(survey_rule_holds('not_equals', 'yes', 'single_choice', null, true) && survey_rule_holds('not_includes', 'a', 'multiselect', null, true), 'asked and left blank: not_equals / not_includes are true');
});

test('survey_rules_allow: a source missing from the asked map counts as not asked', function (): void {
    $r = static fn (string $op, ?string $value): array => [[
        'source_question_id' => 1, 'source_type' => 'single_choice', 'operator' => $op, 'value' => $value, 'group_no' => 1, 'target_page_id' => 9, 'target_question_id' => null,
    ]];
    ok(!survey_rules_allow($r('not_equals', 'x'), [], []), 'not_equals on a question that is not in the map: false');
    ok(survey_rules_allow($r('not_equals', 'x'), [], [1 => true]), 'the same question asked and blank: true');
    ok(!survey_rules_allow($r('not_equals', 'x'), [], [1 => false]), 'the same question marked not asked: false');
    ok(survey_rules_allow($r('not_answered', null), [], [1 => false]), 'not_answered on a question that was not asked: true');
});

test('survey_rule_holds: numbers are compared as numbers, never as text', function (): void {
    $h = static fn (string $op, string $value, string $answer): bool => survey_rule_holds($op, $value, 'integer', $answer, true);
    ok($h('gt', '9', '10'), '"10" is more than "9" (as text it would be less)');
    ok(!$h('lt', '9', '10'), '"10" is not less than "9"');
    ok($h('gte', '10', '10') && $h('lte', '10', '10'), 'the limits are included in gte and lte');
    ok(!$h('gt', '10', '10') && !$h('lt', '10', '10'), 'and not in gt and lt');
    ok($h('lt', '-1', '-10') && $h('gt', '-10', '-1'), 'negative numbers');
    ok($h('gt', '-1', '0') && $h('lt', '0', '-1'), 'zero between the signs');
    ok($h('equals', '7', '007'), 'equals: "007" is 7 (a number, not a text)');
    ok($h('not_equals', '7', '8') && !$h('not_equals', '7', '7'), 'not_equals on numbers');
    ok($h('gt', '999999999999998', '999999999999999'), 'fifteen digits are exact');
    ok(!$h('gt', '5', 'abc') && !$h('lt', '5', 'abc') && !$h('gte', '5', ''), 'an answer that is not a number is false, never an error');
    ok(!survey_rule_holds('gt', 'x', 'integer', '5', true) && !survey_rule_holds('gt', null, 'integer', '5', true), 'a value that is not a number is false');
    ok(!survey_rule_holds('gt', '5', 'integer', ['6'], true), 'a list is not a number');
    ok(!survey_rule_holds('between', '5', 'integer', '6', true), 'an unknown operator never holds');
});

test('survey_rules_allow: no rules always shows; one group is AND, several groups are OR', function (): void {
    $rule = static fn (int $source, string $op, ?string $value, int $group, string $type = 'single_choice'): array => [
        'source_question_id' => $source, 'source_type' => $type, 'operator' => $op, 'value' => $value, 'group_no' => $group,
        'target_page_id' => 9, 'target_question_id' => null,
    ];
    $allow = static fn (array $rules, array $answers): bool => survey_rules_allow($rules, $answers, array_fill_keys(range(1, 9), true)); // every source was asked
    ok($allow([], []), 'no rules: shown');
    $and = [$rule(1, 'equals', 'a', 1), $rule(2, 'equals', 'b', 1)];
    ok($allow($and, [1 => 'a', 2 => 'b']), 'AND: both hold');
    ok(!$allow($and, [1 => 'a', 2 => 'x']), 'AND: the second fails');
    ok(!$allow($and, [1 => 'x', 2 => 'b']), 'AND: the first fails');
    ok(!$allow($and, []), 'AND: nothing answered');
    $or = [$rule(1, 'equals', 'a', 1), $rule(2, 'equals', 'b', 2)];
    ok($allow($or, [1 => 'a']), 'OR: the first group holds');
    ok($allow($or, [2 => 'b']), 'OR: the second group holds');
    ok($allow($or, [1 => 'a', 2 => 'b']), 'OR: both hold');
    ok(!$allow($or, [1 => 'x', 2 => 'x']), 'OR: neither');
    // (A and B) or C
    $mixed = [$rule(1, 'equals', 'a', 1), $rule(2, 'equals', 'b', 1), $rule(3, 'equals', 'c', 2)];
    ok($allow($mixed, [1 => 'a', 2 => 'b']), '(A and B) or C: A and B');
    ok($allow($mixed, [3 => 'c']), '(A and B) or C: C');
    ok(!$allow($mixed, [1 => 'a', 3 => 'x']), '(A and B) or C: A alone is not enough');
    // the order of the rules and of the group numbers does not matter
    ok($allow(array_reverse($mixed), [3 => 'c']), 'the order of the list is irrelevant');
    ok($allow([$rule(1, 'equals', 'a', 7), $rule(2, 'equals', 'b', 3)], [2 => 'b']), 'group numbers are only labels');
});

test('survey_validate_with_rules: only what applies is asked, required, validated and kept', function (): void {
    $q = static fn (int $id, string $type = 'text', bool $required = false, array $keys = []): array => [
        'id' => $id, 'type' => $type, 'required' => $required, 'options' => array_map(static fn (string $k): array => ['key' => $k], $keys),
    ];
    $rule = static fn (int $source, string $op, ?string $value, array $target, string $type = 'single_choice', int $group = 1): array => $target + [
        'source_question_id' => $source, 'source_type' => $type, 'operator' => $op, 'value' => $value, 'group_no' => $group,
    ];
    $toPage = static fn (int $page): array => ['target_page_id' => $page, 'target_question_id' => null];
    $toQuestion = static fn (int $question): array => ['target_page_id' => null, 'target_question_id' => $question];
    // page 1: q1 (yes/no); page 2: q2 required text, only if q1 = yes; page 3: q3 required text; page 4: q4, only if q3 answered
    $pages = [
        ['id' => 1, 'questions' => [$q(1, 'single_choice', false, ['yes', 'no'])]],
        ['id' => 2, 'questions' => [$q(2, 'text', true)]],
        ['id' => 3, 'questions' => [$q(3, 'text', true)]],
        ['id' => 4, 'questions' => [$q(4)]],
    ];
    $rules = [$rule(1, 'equals', 'yes', $toPage(2))];

    // q1 = no: page 2 is not asked, so its required question does not block, and a sent answer is dropped
    $r = survey_validate_with_rules($pages, $rules, ['1' => 'no', '2' => 'sneaked in', '3' => 'ok']);
    same([], $r['errors'], 'a required question on a page that does not apply is not an error');
    same([1 => 'no', 3 => 'ok'], $r['answers'], 'what was sent for it is dropped, not returned to be stored');
    same([1 => true, 2 => false, 3 => true, 4 => true], $r['asked'], 'asked: page 2 is not');
    same('sneaked in', $r['values'][2], 'but it is still shown again if the form is shown again');

    // q1 = yes: it applies and is required
    $r = survey_validate_with_rules($pages, $rules, ['1' => 'yes', '2' => '  ', '3' => 'ok']);
    same([2 => 'survey.required_missing'], $r['errors'], 'q1 = yes: the required question is required');
    $r = survey_validate_with_rules($pages, $rules, ['1' => 'yes', '2' => 'here', '3' => 'ok']);
    same([], $r['errors'], 'answered');
    same([1 => 'yes', 2 => 'here', 3 => 'ok'], $r['answers'], 'and kept');

    // nothing answered on page 1: not_equals is true, equals is false (see survey_rule_holds)
    $r = survey_validate_with_rules($pages, $rules, ['3' => 'ok']);
    same([], $r['errors'], 'q1 blank with "equals yes": page 2 does not apply');
    $unless = [$rule(1, 'not_equals', 'no', $toPage(2))];
    $r = survey_validate_with_rules($pages, $unless, ['3' => 'ok']);
    same([2 => 'survey.required_missing'], $r['errors'], 'q1 blank with "unless no": page 2 applies (blank is not "no")');
    $r = survey_validate_with_rules($pages, $unless, ['1' => 'no', '3' => 'ok']);
    same([], $r['errors'], '"unless no" and the answer is no: it does not apply');

    // a rule on one question
    $q4 = [$rule(3, 'answered', null, $toQuestion(4), 'text')];
    $r = survey_validate_with_rules($pages, array_merge($rules, $q4), ['1' => 'no', '3' => 'ok', '4' => 'extra']);
    same([1 => 'no', 3 => 'ok', 4 => 'extra'], $r['answers'], 'q4 applies, q3 was answered');
    $r = survey_validate_with_rules($pages, array_merge($rules, $q4), ['1' => 'no', '3' => '   ', '4' => 'extra']);
    same([3 => 'survey.required_missing'], $r['errors'], 'q3 is required');
    same([1 => 'no'], $r['answers'], 'q4 does not apply while q3 is blank: dropped');

    // a chain: the rule of page 3 looks at q2, which is itself on a page that did not apply: q2 was not asked
    $chain = [$rule(1, 'equals', 'yes', $toPage(2)), $rule(2, 'answered', null, $toPage(3), 'text')];
    $r = survey_validate_with_rules($pages, $chain, ['1' => 'no', '2' => 'forged', '3' => 'x']);
    same([1 => 'no'], $r['answers'], 'chain: page 2 hidden, so q2 is "not answered", so page 3 is hidden as well');
    same([], $r['errors'], 'and nothing is required there');
    $r = survey_validate_with_rules($pages, $chain, ['1' => 'yes', '2' => 'real', '3' => 'x']);
    same([1 => 'yes', 2 => 'real', 3 => 'x'], $r['answers'], 'chain: everything applies');

    // the chain table: C (q3, page 3) depends on B (q2, page 2, required), B only if A (q1) = yes. B is
    // required, but when A = no B is not asked, so a condition on B is false, whatever the operator;
    // only not_answered holds ("B has no answer" is a true description of a question nobody was asked).
    $bPage = $rule(1, 'equals', 'yes', $toPage(2));
    foreach ([
        // operator, value, C asked when A = yes and B = 'yes', C asked when A = no (B not asked)
        ['equals', 'yes', true, false],
        ['not_equals', 'yes', false, false],
        ['answered', null, true, false],
        ['not_answered', null, false, true],
    ] as [$op, $value, $whenAsked, $whenHidden]) {
        $cond = [$bPage, $rule(2, $op, $value, $toQuestion(3), 'text')];
        $bSource = $op === 'equals' || $op === 'not_equals' ? 'single_choice' : 'text';
        $cond[1]['source_type'] = $bSource;
        $r = survey_validate_with_rules($pages, $cond, ['1' => 'yes', '2' => 'yes', '3' => 'x']);
        same($whenAsked, $r['asked'][3], 'chain, B asked and answered: C with "' . $op . '" is asked = ' . var_export($whenAsked, true));
        $r = survey_validate_with_rules($pages, $cond, ['1' => 'no', '2' => 'sneaked in', '3' => 'x']);
        same(false, $r['asked'][2], 'chain, A = no: B is not asked (' . $op . ')');
        same($whenHidden, $r['asked'][3], 'chain, B not asked: C with "' . $op . '" is asked = ' . var_export($whenHidden, true));
    }
    // "unless B = x" while B is not asked: C is not shown (before, a blank B counted and C was shown)
    $r = survey_validate_with_rules($pages, [$bPage, $rule(2, 'not_equals', 'x', $toPage(3), 'text')], ['1' => 'no', '3' => 'x']);
    same(false, $r['asked'][3], 'a page rule "unless B = x" on a question that was not asked: not shown');
    same([1 => 'no'], $r['answers'], 'and what was sent for it is dropped');
    // a question that was asked and left blank still counts as blank (unchanged): "unless B = x" shows C
    $blankPages = [
        ['id' => 1, 'questions' => [$q(1, 'single_choice', false, ['yes', 'no'])]],
        ['id' => 2, 'questions' => [$q(2, 'single_choice', false, ['x', 'y'])]],
        ['id' => 3, 'questions' => [$q(3)]],
    ];
    $r = survey_validate_with_rules($blankPages, [$rule(2, 'not_equals', 'x', $toQuestion(3))], ['1' => 'no', '3' => 'x']);
    same(true, $r['asked'][3], 'B asked and left blank: "unless B = x" shows C');

    // an invalid value is an error only where it is asked
    $r = survey_validate_with_rules($pages, $rules, ['1' => 'maybe', '3' => 'ok']);
    same([1 => 'survey.invalid_choice'], $r['errors'], 'an invalid choice is refused');
    // multiselect source, includes
    $multi = [
        ['id' => 1, 'questions' => [$q(1, 'multiselect', false, ['a', 'b'])]],
        ['id' => 2, 'questions' => [$q(2, 'text', true)]],
    ];
    $inc = [$rule(1, 'includes', 'b', $toPage(2), 'multiselect')];
    same([], survey_validate_with_rules($multi, $inc, ['1' => ['a']])['errors'], 'includes: b not chosen, page 2 not asked');
    same([2 => 'survey.required_missing'], survey_validate_with_rules($multi, $inc, ['1' => ['a', 'b']])['errors'], 'includes: b chosen, page 2 asked');
    // the integer source
    $num = [
        ['id' => 1, 'questions' => [$q(1, 'integer')]],
        ['id' => 2, 'questions' => [$q(2, 'text', true)]],
    ];
    $age = [$rule(1, 'gte', '18', $toPage(2), 'integer')];
    same([], survey_validate_with_rules($num, $age, ['1' => '9'])['errors'], '9 is not at least 18, as numbers (as text "9" > "18")');
    same([2 => 'survey.required_missing'], survey_validate_with_rules($num, $age, ['1' => '30'])['errors'], '30 is');
});

/**
 * The layout of the flow tests, one that the editor could make (a source is always on an earlier page):
 * page 1: q1 yes/no, required. Page 2: q2, required; the page only if q1 = yes. Page 3: q3, optional.
 * Page 4: q4, required; the page only if q3 is answered.
 */
function unit_flow_fixture(): array
{
    $q = static fn (int $id, string $type, bool $required, array $keys = []): array => ['id' => $id, 'type' => $type, 'required' => $required, 'options' => array_map(static fn (string $k): array => ['key' => $k], $keys)];
    $rule = static fn (int $source, string $sourceType, string $op, ?string $value, int $page): array => ['target_page_id' => $page, 'target_question_id' => null, 'source_question_id' => $source, 'source_type' => $sourceType, 'operator' => $op, 'value' => $value, 'group_no' => 1];
    return [
        [
            ['id' => 1, 'questions' => [$q(1, 'single_choice', true, ['yes', 'no'])]],
            ['id' => 2, 'questions' => [$q(2, 'text', true)]],
            ['id' => 3, 'questions' => [$q(3, 'text', false)]],
            ['id' => 4, 'questions' => [$q(4, 'text', true)]],
        ],
        [$rule(1, 'single_choice', 'equals', 'yes', 2), $rule(3, 'text', 'answered', null, 4)],
    ];
}

test('survey_pages_on_path: a page is on the path if a question of it is asked; an emptied page is skipped', function (): void {
    [$pages, $rules] = unit_flow_fixture();
    $asked = static fn (array $given): array => survey_validate_with_rules($pages, $rules, $given)['asked'];
    same([1, 3], survey_pages_on_path($pages, $asked(['1' => 'no'])), 'q1 = no: page 2 is out; page 4 needs q3');
    same([1, 2, 3], survey_pages_on_path($pages, $asked(['1' => 'yes'])), 'q1 = yes: page 2 is in');
    same([1, 3, 4], survey_pages_on_path($pages, $asked(['1' => 'no', '3' => 'x'])), 'q3 answered: page 4 is in');
    same([], survey_pages_on_path($pages, []), 'nothing asked, no path');
    // a page whose only question is hidden by its own rule is skipped although the page has no rule
    $own = [['id' => 1, 'questions' => [['id' => 1, 'type' => 'single_choice', 'required' => true, 'options' => [['key' => 'a']]]]], ['id' => 2, 'questions' => [['id' => 2, 'type' => 'text', 'required' => false, 'options' => []]]]];
    $ownRules = [['target_page_id' => null, 'target_question_id' => 2, 'group_no' => 1, 'source_question_id' => 1, 'source_type' => 'single_choice', 'operator' => 'equals', 'value' => 'a']];
    same([1], survey_pages_on_path($own, survey_validate_with_rules($own, $ownRules, ['1' => 'b'])['asked']), 'the only question of page 2 is hidden: the page is skipped, not shown empty');
    same([1, 2], survey_pages_on_path($own, survey_validate_with_rules($own, $ownRules, ['1' => 'a'])['asked']), 'and shown once it applies');
});

test('survey_flow_advance: next, back and submit over the same walk; a refusal never moves; forged fields of other pages are ignored', function (): void {
    [$pages, $rules] = unit_flow_fixture();
    $go = static fn (array $state, int $page, string $nav, array $posted = []): array => survey_flow_advance($pages, $rules, $state, $page, $nav, $posted);
    // the entry: no state, no page: the first page of the path
    $r = $go([], 0, 'next');
    same(['page', 1, false, []], [$r['show'], $r['page'], $r['refused'], $r['answers']], 'entry: page 1, empty state');
    // forward
    $r = $go([], 1, 'next', ['1' => 'yes']);
    same(['page', 2, [1 => 'yes']], [$r['show'], $r['page'], $r['answers']], 'q1 = yes: page 2 comes next');
    $r = $go([], 1, 'next', ['1' => 'no']);
    same(['page', 3, [1 => 'no']], [$r['show'], $r['page'], $r['answers']], 'q1 = no: page 2 is skipped');
    $r = $go([1 => 'no'], 3, 'next', ['3' => '']);
    same(['review', [1 => 'no']], [$r['show'], $r['answers']], 'q3 blank: page 4 is skipped, the review follows');
    $r = $go([1 => 'no'], 3, 'next', ['3' => 'x']);
    same(['page', 4, [1 => 'no', 3 => 'x']], [$r['show'], $r['page'], $r['answers']], 'q3 answered: page 4 comes next');
    // a refusal: the page again, with the errors of that page only, and the old state
    $r = $go([1 => 'yes'], 2, 'next', ['2' => '   ']);
    same([true, 'page', 2, [2 => 'survey.required_missing'], [1 => 'yes']], [$r['refused'], $r['show'], $r['page'], $r['errors'], $r['answers']], 'q2 is required: refused, the old answers stay');
    same('   ', $r['values'][2], 'and what was typed comes back for the form');
    $r = $go([], 1, 'next', []);
    same([true, [1 => 'survey.required_missing']], [$r['refused'], $r['errors']], 'nothing answered on page 1');
    $r = $go([], 1, 'next', ['1' => 'maybe']);
    same([true, [1 => 'survey.invalid_choice']], [$r['refused'], $r['errors']], 'an option that does not exist');
    $r = $go([], 1, 'next', ['1' => 'yes']);
    same(false, $r['refused'], 'page 2 is required but not asked yet: it does not block page 1');
    // forged fields: only the current page's questions are taken
    $r = $go([], 1, 'next', ['1' => 'no', '3' => 'sneaked', '2' => 'sneaked', '4' => 'sneaked']);
    same([1 => 'no'], $r['answers'], 'answers for questions of other pages are not taken');
    // back keeps what holds, never blocks, and clears what was cleared on the page that is left
    $r = $go([1 => 'no', 3 => 'x'], 3, 'back', ['3' => '']);
    same(['page', 1, [1 => 'no']], [$r['show'], $r['page'], $r['answers']], 'back from page 3 to page 1 (page 2 is skipped); q3 was cleared on the page');
    $r = $go([1 => 'yes', 2 => 'two'], 2, 'back', ['2' => 'changed']);
    same(['page', 1, [1 => 'yes', 2 => 'changed']], [$r['show'], $r['page'], $r['answers']], 'back saves the answer typed on the page that is left');
    $r = $go([1 => 'yes'], 2, 'back', ['2' => '']);
    same(['page', 1, false], [$r['show'], $r['page'], $r['refused']], 'back is not blocked by a required question that is blank');
    $r = $go([1 => 'no'], 1, 'back', ['1' => 'no']);
    same(['page', 1], [$r['show'], $r['page']], 'back on the first page stays');
    // changing an earlier answer re-skips: the answer of a page that no longer applies is dropped
    $r = $go([1 => 'yes', 2 => 'two', 3 => 'x', 4 => 'four'], 1, 'next', ['1' => 'no']);
    same([1 => 'no', 3 => 'x', 4 => 'four'], $r['answers'], 'q1 changed to no: the answer of page 2 is dropped; pages 3 and 4 still apply and keep theirs');
    $r = $go([1 => 'no', 3 => 'x'], 1, 'next', ['1' => 'yes']);
    same(['page', 2], [$r['show'], $r['page']], 'and back to yes: page 2 is asked again');
    // an unknown nav is a next (goto: is not a navigation any more; the review links to the pages)
    same($go([1 => 'no'], 3, 'next', ['3' => 'x']), $go([1 => 'no'], 3, 'goto:1', ['3' => 'x']), 'goto:<id> is treated as next');
    // submit: everything is walked again
    $r = $go([1 => 'no'], 3, 'submit');
    same(['submit', [1 => 'no']], [$r['show'], $r['answers']], 'submit stores the walk answers');
    $r = $go([1 => 'yes', 3 => 'x'], 4, 'submit');
    same([true, 'page', 2, [2 => 'survey.required_missing']], [$r['refused'], $r['show'], $r['page'], $r['errors']], 'a state that is not complete (page 2 applies, has no answer): the first page that needs one');
    $r = $go([1 => 'no', 2 => 'ghost', 3 => 'x', 4 => 'y'], 4, 'submit', ['4' => 'forged']);
    same([1 => 'no', 3 => 'x', 4 => 'y'], $r['answers'], 'submit drops answers of questions that are not asked and ignores posted fields');
    // an unknown nav is "next"; a page that is gone starts again with what is still valid
    $r = $go([1 => 'no'], 3, 'whatever', ['3' => '']);
    same('review', $r['show'], 'an unknown nav is next');
    $r = $go([1 => 'no', 3 => 'x'], 99, 'next', ['3' => 'forged']);
    same(['page', 1, [1 => 'no', 3 => 'x']], [$r['show'], $r['page'], $r['answers']], 'a current page that is not in the survey: the first page, the valid answers kept, nothing posted taken');
});

test('survey_flow_advance: a question of the page that is not posted is cleared; a refusal keeps the old answers, not the new ones', function (): void {
    [$pages, $rules] = unit_flow_fixture();
    $r = survey_flow_advance($pages, $rules, [1 => 'no', 3 => 'x'], 3, 'next', []);
    same([1 => 'no'], $r['answers'], 'q3 was on the page and was not posted (a cleared field): it is gone from the state');
    same('review', $r['show'], 'and page 4, which depended on it, is not on the path any more');
    // two questions on one page: a changed answer next to a refused one is not kept
    $two = [
        ['id' => 1, 'questions' => [['id' => 1, 'type' => 'text', 'required' => false, 'options' => []], ['id' => 2, 'type' => 'text', 'required' => true, 'options' => []]]],
        ['id' => 2, 'questions' => [['id' => 3, 'type' => 'text', 'required' => false, 'options' => []]]],
    ];
    $r = survey_flow_advance($two, [], [1 => 'old'], 1, 'next', ['1' => 'new', '2' => '']);
    ok($r['refused'], 'the required question is blank: refused');
    same([1 => 'old'], $r['answers'], 'the state keeps the old answer');
    same('new', $r['values'][1] ?? null, 'while the form shows what was typed');
});

// ---- question type "line", and the V-reg import (src/vreg_import.php) -------------------------------------------

require_once dirname(__DIR__) . '/src/vreg_import.php';

test('survey_validate_answers: line keeps what was typed (leading zeros), one line, at most SS_LINE_ANSWER_MAX', function (): void {
    $q = [unit_question(1, 'line'), unit_question(2, 'line', true)];
    $r = survey_validate_answers($q, ['1' => ' 01067 ', '2' => "Anna \t  Maria\nNext"]);
    same([1 => '01067', 2 => 'Anna Maria Next'], $r['answers'], 'a postcode keeps its zero; white space collapses to single spaces');
    same([], $r['errors'], 'no errors');
    $r = survey_validate_answers($q, ['1' => '  ', '2' => '']);
    same([], $r['answers'], 'blank is not an answer');
    same([2 => 'survey.required_missing'], $r['errors'], 'only the required one is an error');
    same([1 => str_repeat('ä', SS_LINE_ANSWER_MAX)], survey_validate_answers([unit_question(1, 'line')], ['1' => str_repeat('ä', SS_LINE_ANSWER_MAX)])['answers'], 'the longest line');
    same([1 => 'survey.invalid_answer'], survey_validate_answers([unit_question(1, 'line')], ['1' => str_repeat('a', SS_LINE_ANSWER_MAX + 1)])['errors'], 'one over');
    same([1 => 'survey.invalid_answer'], survey_validate_answers([unit_question(1, 'line')], ['1' => "bad \xff"])['errors'], 'not UTF-8');
    same([1 => 'survey.required_missing'], survey_validate_answers([unit_question(1, 'line', true)], ['1' => ['a']])['errors'], 'an array counts as not answered');
    same(['answered', 'not_answered'], SS_RULE_OPERATORS['line'], 'rules may only ask whether it was answered');
    same(true, in_array('line', Questions::TYPES, true), 'a question type');
});

/** A small codebook in the export's format that has every shape the import has to handle (tab separated). */
function vreg_fixture(): string
{
    $t = "\t";
    $lines = [
        'Test Registry', 'Project ID' . $t . '1', 'Survey URL' . $t . 'https://example.org', 'Date' . $t . '2026-01-01', '',
        '1 Page: Container (PGID 100)', '',
        '1.1 Page: Country (PGID 101)', '',
        'Country (q_1 - Type 131)', 'v_1' . $t . 'v_423' . $t . 'int' . $t . 'Country',
        $t . $t . '99' . $t . '', $t . $t . '0' . $t . '------------------',
    ];
    for ($i = 1; $i <= 13; $i++) {
        $lines[] = $t . $t . $i . $t . 'Country ' . $i;
    }
    array_push($lines, '', '',
        'Language (q_2 - Type 131)', 'v_2' . $t . 'x' . $t . 'int' . $t . 'Language', $t . $t . '1' . $t . 'English', '', '',
        '2 Page: Adults (PGID 102)', '',
        'Birth year (q_3 - Type 131)', 'v_14' . $t . 'v_14' . $t . 'int' . $t . 'Birth year',
        $t . $t . '2008' . $t . '2008', $t . $t . '2009' . $t . '2009', $t . $t . '2010' . $t . '2010', '', '',
        '(q_4 - Type 141)', 'v_20' . $t . 'v_20' . $t . 'varchar (with type check: Integer)' . $t . 'Postcode of your place of residence',
        '(q_5 - Type 141)', 'v_21' . $t . 'v_21' . $t . 'varchar (with type check: Integer)' . $t . 'Postcode of your place of residence',
        'Your e-mail (q_6 - Type 141)', 'v_22' . $t . 'v_22' . $t . 'varchar (with type check: E-mail address)' . $t . 'E-mail',
        'Anything else? (q_7 - Type 142)', 'v_23' . $t . 'v_23' . $t . 'blob' . $t . 'Comment', '', '',
        'Pre-existing illnesses (q_8 - Type 121)',
        'v_30' . $t . 'v_30' . $t . 'int' . $t . 'Diabetes', $t . $t . '1' . $t . 'Yes',
        'v_31' . $t . 'v_31' . $t . 'int' . $t . 'Asthma', $t . $t . '1' . $t . 'Yes',
        'v_32' . $t . 'v_32' . $t . 'varchar' . $t . 'Other, please specify', '', '',
        '(q_499972 - Type 121)',
        'v_40' . $t . 'v_40' . $t . 'int' . $t . 'Contact by e-mail', $t . $t . '1' . $t . 'Yes',
        'v_41' . $t . 'v_41' . $t . 'int' . $t . 'Contact by phone', $t . $t . '1' . $t . 'Yes', '', '',
        'Scale (q_9 - Type 361)', 'v_50' . $t . 'v_50' . $t . 'int' . $t . 'Fever 95104', $t . $t . '1' . $t . 'Never', $t . $t . '2' . $t . 'Often',
        'v_51' . $t . 'v_51' . $t . 'int' . $t . 'Cough 95105', $t . $t . '1' . $t . 'Never', $t . $t . '2' . $t . 'Often', '', '',
        '3 Page: Legal (PGID 103)', '',
        'Agreement (q_500109 - Type 121)',
        'v_60' . $t . 'v_60' . $t . 'int' . $t . 'I have read the information', $t . $t . '1' . $t . 'Yes',
        'v_61' . $t . 'v_61' . $t . 'int' . $t . 'I agree to the processing', $t . $t . '1' . $t . 'Yes', '',
        'Declaration (q_10 - Type 111)', 'v_66' . $t . 'v_66' . $t . 'int' . $t . 'I am the custodian', $t . $t . '1' . $t . 'Yes', '', '',
        '4 Page: Technical (PGID 104)', '',
        '(q_11 - Type 911)', 'v_167' . $t . 'v_167' . $t . 'varchar' . $t . 'IsSaved', '',
        '(q_12 - Type 111)', 'v_3' . $t . 'v_3' . $t . 'int' . $t . 'Welcome page', '');
    return implode("\n", $lines) . "\n";
}

/** The plan of vreg_fixture() for a pinned year. */
function vreg_fixture_plan(int $year = 2012): array
{
    return vreg_plan(vreg_parse(vreg_fixture()), $year);
}

/** The questions of a plan by import key. */
function vreg_by_key(array $plan): array
{
    $by = [];
    foreach ($plan['pages'] as $page) {
        foreach ($page['questions'] as $q) {
            $by[$q['import_key']] = $q;
        }
    }
    return $by;
}

test('vreg_parse: the four line shapes, and nothing guessed', function (): void {
    $p = vreg_parse(vreg_fixture());
    same('Test Registry', $p['title'], 'the title is the first line');
    same(['Container', 'Country', 'Adults', 'Legal', 'Technical'], array_column($p['pages'], 'title'), 'pages in order');
    same([100, 101, 102, 103, 104], array_column($p['pages'], 'pgid'), 'page ids');
    same(0, count($p['pages'][0]['questions']), 'a container page has no questions');
    $country = $p['pages'][1]['questions'][0];
    same([131, 'Country'], [$country['type'], $country['text']], 'type and text of a question');
    same(['99', '0', '1'], array_slice(array_column($country['variables'][0]['options'], 'code'), 0, 3), 'options as written, placeholders included');
    same('int', $country['variables'][0]['datatype'], 'the data type');
    same('', $p['pages'][2]['questions'][1]['text'], 'a question may have no text');
    throws(RuntimeException::class, fn () => vreg_parse("T\n1 Page: A (PGID 1)\n\nnot a codebook line\n"), 'an unplaceable line');
    throws(RuntimeException::class, fn () => vreg_parse("T\n1 Page: A (PGID 1)\n\n\t\t1\tYes\n"), 'an option outside a variable');
    throws(RuntimeException::class, fn () => vreg_parse("T\nv_1\tv_1\tint\tx\n"), 'a variable outside a question');
    throws(RuntimeException::class, fn () => vreg_parse("T\n"), 'no page at all');
    try {
        vreg_parse("T\n1 Page: A (PGID 1)\n\nbad line\n");
    } catch (RuntimeException $e) {
        ok(str_contains($e->getMessage(), 'Line 4'), 'the message names the line: ' . $e->getMessage());
    }
});

test('vreg_plan: mapping, reshaping, exclusions, placeholders, years, prompts', function (): void {
    $plan = vreg_fixture_plan(2012);
    $by = vreg_by_key($plan);
    same(['pg101', 'pg102', 'pg103'], array_column($plan['pages'], 'import_key'), 'container and technical pages have no questions and are skipped');
    foreach (['v_2', 'v_3', 'v_167'] as $gone) {
        ok(!isset($by[$gone]), "$gone is excluded");
    }
    same(3, count($plan['excluded']), 'three exclusions reported');
    // single choice, placeholders out, dropdown above 12 options
    same('single_choice', $by['v_1']['type'], 'type 131 is a single choice');
    same(13, count($by['v_1']['options']), 'the blank and the dashes row are dropped');
    same(['1', 'Country 1'], [$by['v_1']['options'][0]['key'], $by['v_1']['options'][0]['label']], 'the source code is the key');
    same(true, $by['v_1']['dropdown'], '13 options: a dropdown');
    same(false, $by['v_50']['dropdown'], '2 options: radio buttons');
    // years
    same(['2008', '2009', '2010', '2011', '2012'], array_column($by['v_14']['options'], 'key'), 'the birth years run up to the pinned year');
    same('2012', $by['v_14']['options'][4]['label'], 'label = year');
    same(3, count(vreg_fixture_plan(2010)['pages'][1]['questions'][0]['options']), 'a year already covered adds nothing');
    // text types
    same(['line', 'line', 'email', 'text'], [$by['v_20']['type'], $by['v_21']['type'], $by['v_22']['type'], $by['v_23']['type']], 'integer-checked text is a line, e-mail an email, blob a text');
    same('Your e-mail', $by['v_22']['prompt'], 'the question text is the prompt');
    ok($by['v_20']['prompt'] !== $by['v_21']['prompt'], 'equal prompts on one page are told apart: ' . $by['v_20']['prompt'] . ' / ' . $by['v_21']['prompt']);
    // checkbox blocks
    same('multiselect', $by['q_8']['type'], 'a checkbox block is one multiselect');
    same([['key' => 'v_30', 'label' => 'Diabetes'], ['key' => 'v_31', 'label' => 'Asthma']], $by['q_8']['options'], 'one option per checkbox');
    same('line', $by['v_32']['type'], 'a text variable in a block stays a line question');
    same('Participation and contact consents', $by['q_499972']['prompt'], 'a block without text gets the importer prompt');
    // mandatory consents
    foreach (['v_60', 'v_61'] as $k) {
        same([true, 'single_choice', [['key' => '1', 'label' => 'Yes']]], [$by[$k]['required'], $by[$k]['type'], $by[$k]['options']], "$k: a required single-option question");
    }
    same(true, $by['v_66']['required'], 'the custodian declaration is required');
    same(['Scale – Fever', 'Scale – Cough'], [$by['v_50']['prompt'], $by['v_51']['prompt']], 'compound: text – label, trailing sub-question number stripped');
    $required = array_keys(array_filter($by, static fn (array $q): bool => $q['required']));
    same(['v_60', 'v_61', 'v_66'], $required, 'nothing else is required');
    $c = vreg_counts($plan);
    same([3, 14], [$c['pages'], $c['questions']], 'pages and questions');
    same(4, $c['multiselect_options'], 'multiselect options: 2 + 2');
    // loud failures
    throws(RuntimeException::class, fn () => vreg_plan(vreg_parse(str_replace('Type 911', 'Type 999', vreg_fixture())), 2012), 'an unknown question type');
    throws(RuntimeException::class, fn () => vreg_plan(vreg_parse(str_replace("I am the custodian\n\t\t1\tYes", 'I am the custodian', vreg_fixture())), 2012), 'a choice without options that is not excluded');
    throws(RuntimeException::class, fn () => vreg_plan(vreg_parse(str_replace("\t\t2009\t2009", "\t\t2011\t2011", vreg_fixture())), 2012), 'a year list with a gap');
});

/** A one-page codebook from the lines of its questions (tab separated). */
function vreg_mini(string ...$blocks): string
{
    return "T\n1 Page: P (PGID 1)\n\n" . implode("\n\n", $blocks) . "\n";
}

test('vreg_plan: edges (12 or 13 options, a hidden variable of any id, equal prompts with different labels), line length', function (): void {
    $options = static function (int $n): string {
        $s = '';
        for ($i = 1; $i <= $n; $i++) {
            $s .= "\n\t\t$i\tOption $i";
        }
        return $s;
    };
    $dropdown = static fn (int $n): bool => vreg_plan(vreg_parse(vreg_mini("(q_1 - Type 111)\nv_5\tv_5\tint\tPick" . $options($n))), 2026)['pages'][0]['questions'][0]['dropdown'];
    same([false, true], [$dropdown(12), $dropdown(13)], 'exactly 12 options: radio buttons; 13: dropdown');
    $plan = vreg_plan(vreg_parse(vreg_mini("(q_2 - Type 911)\nv_999\tv_999\tvarchar\tSomething saved", "(q_3 - Type 111)\nv_6\tv_6\tint\tKept\n\t\t1\tYes")), 2026);
    same(['v_6'], array_keys(vreg_by_key($plan)), 'a type 911 variable is excluded whatever its id');
    $plan = vreg_plan(vreg_parse(vreg_mini("Same text (q_4 - Type 141)\nv_7\tv_7\tvarchar\tFirst\nSame text (q_5 - Type 141)\nv_8\tv_8\tvarchar\tSecond")), 2026);
    same(['Same text – First', 'Same text – Second'], array_column($plan['pages'][0]['questions'], 'prompt'), 'equal prompts are told apart by the source label first');
    same(1, vreg_survey_line_ok(255) && !vreg_survey_line_ok(256) ? 1 : 0, 'a line of 255 characters is accepted, 256 refused (the literal limit)');
});

/** Is a line answer of this many characters accepted? */
function vreg_survey_line_ok(int $length): bool
{
    return survey_validate_answers([unit_question(1, 'line')], ['1' => str_repeat('a', $length)])['errors'] === [];
}

<?php

declare(strict_types=1);

/*
 * Database tests (MySQL). Included by tests/run.php only with SS_TEST_DB=1.
 * They EMPTY members, users, login_attempts, registration_tokens, member_profiles and audit_log first.
 */

run_migrations(db());
foreach (['survey_rules', 'answer_options', 'answers', 'responses', 'option_translations', 'question_options', 'question_translations', 'questions', 'survey_page_translations', 'survey_pages', 'survey_translations', 'surveys', 'audit_log', 'member_profiles', 'registration_tokens', 'login_attempts', 'users', 'members'] as $table) {
    db()->exec('DELETE FROM ' . $table);
}
set_config('app_key', str_repeat('t', 32));

const SS_TEST_PASSWORD = 'correct horse battery';

test('Members: create, read, flags and display name', function (): void {
    $id = Members::create('Creator@Example.org', false, null, '  Cora   Creator ', true);
    $m = Members::findByEmail('creator@example.org');
    same($id, $m['id'] ?? null, 'id');
    same('creator@example.org', $m['email'], 'normalised e-mail');
    same('Cora Creator', $m['display_name'], 'cleaned display name');
    same(false, $m['is_admin'], 'is_admin');
    same(true, $m['create_surveys_allowed'], 'create_surveys_allowed');
    same('active', $m['status'], 'status');
    same(null, Users::findByEmail('creator@example.org'), 'no account yet');

    Members::setCreateSurveysAllowed($id, false);
    Members::setDisplayName($id, '   ');
    $m = Members::findByEmail('creator@example.org');
    same(false, $m['create_surveys_allowed'], 'flag revoked');
    same(null, $m['display_name'], 'empty name stored as NULL');

    $plain = Members::create('plain@example.org', false, $id);
    $p = Members::findByEmail('plain@example.org');
    same(false, $p['create_surveys_allowed'], 'flag defaults to off');
    same(null, $p['display_name'], 'name defaults to NULL');
    same($id, $p['created_by'], 'created_by');
    same($plain, $p['id'], 'id of second member');

    throws(PDOException::class, fn () => Members::create('CREATOR@example.org', false, null), 'duplicate e-mail');
    throws(InvalidArgumentException::class, fn () => Members::create('jürgen@example.org', false, null), 'non-ASCII e-mail');
    same(null, Members::findByEmail('nobody@example.org'), 'unknown e-mail');
});

test('provision_admin', function (): void {
    $r = provision_admin('Admin1@Example.org', SS_TEST_PASSWORD, false);
    same('created', $r['result'], 'result');
    same('admin1@example.org', $r['email'], 'e-mail');
    same(null, $r['warning'], 'no warning with app_key');
    $m = Members::findByEmail('admin1@example.org');
    same(true, $m['is_admin'], 'admin flag');
    ok(Users::findByEmail('admin1@example.org') !== null, 'account created');

    throws(AdminExistsException::class, fn () => provision_admin('admin1@example.org', SS_TEST_PASSWORD, false), 'existing address without --update');
    throws(InvalidArgumentException::class, fn () => provision_admin('admin9@example.org', 'short', false), 'short password');
    same(null, Members::findByEmail('admin9@example.org'), 'nothing created on invalid password');

    // --update on a member without an account: becomes admin and gets an account
    Members::create('recover@example.org', false, null);
    Members::setStatus(Members::findByEmail('recover@example.org')['id'], 'disabled');
    $r = provision_admin('recover@example.org', SS_TEST_PASSWORD, true);
    same('updated', $r['result'], 'recover result');
    $m = Members::findByEmail('recover@example.org');
    same(true, $m['is_admin'], 'recovered: admin');
    same('active', $m['status'], 'recovered: active again');
    ok(Users::findByEmail('recover@example.org') !== null, 'recovered: account created');
});

test('last active admin with an account is protected', function (): void {
    // Two admins with accounts exist now (admin1, recover). Remove recover's admin flag.
    $admin1 = Members::findByEmail('admin1@example.org')['id'];
    $recover = Members::findByEmail('recover@example.org')['id'];
    Members::setAdmin($recover, false);
    same(1, Members::countActiveAdminsWithAccount(), 'one admin left');

    // A pending admin record (flag set, no account) does not count.
    $pending = Members::create('pending-admin@example.org', true, null);
    same(1, Members::countActiveAdminsWithAccount(), 'pending admin not counted');

    throws(LastAdminException::class, fn () => Members::setAdmin($admin1, false), 'revoke last admin');
    throws(LastAdminException::class, fn () => Members::setStatus($admin1, 'disabled'), 'disable last admin');
    same(true, Members::findByEmail('admin1@example.org')['is_admin'], 'still admin after refused change');
    ok(!db()->inTransaction(), 'no transaction left open');

    Members::setAdmin($pending, false); // no account: allowed
    same(false, Members::findByEmail('pending-admin@example.org')['is_admin'], 'pending admin flag removed');

    provision_admin('admin2@example.org', SS_TEST_PASSWORD, false);
    same(2, Members::countActiveAdminsWithAccount(), 'second admin');
    Members::setAdmin($admin1, false);
    same(false, Members::findByEmail('admin1@example.org')['is_admin'], 'first admin demoted');
    $admin2 = Members::findByEmail('admin2@example.org')['id'];
    throws(LastAdminException::class, fn () => Members::setStatus($admin2, 'disabled'), 'now admin2 is the last one');
    Members::setAdmin($admin1, true);
    same(2, Members::countActiveAdminsWithAccount(), 'restored');
});

test('login, current user and logout', function (): void {
    same('ok', attempt_login('ADMIN1@example.org', SS_TEST_PASSWORD), 'login with upper-case e-mail');
    $user = current_user();
    same('admin1@example.org', $user['email'] ?? null, 'current user');
    same(true, $user['is_admin'], 'admin flag in current user');
    same(true, user_can_create_surveys($user), 'admin may create surveys');
    ok(Users::findByEmail('admin1@example.org')['last_login_at'] !== null, 'last_login_at set');
    logout_user();
    same(null, current_user(), 'logged out');

    same('failed', attempt_login('admin1@example.org', 'wrong password!!'), 'wrong password');
    same('failed', attempt_login('nobody@example.org', SS_TEST_PASSWORD), 'unknown e-mail');
    same('failed', attempt_login(['admin1@example.org'], SS_TEST_PASSWORD), 'array input');
    same('failed', attempt_login('admin1@example.org', ''), 'empty password');
    same(null, current_user(), 'still logged out');
});

test('creator flag reaches the logged-in user', function (): void {
    $id = Members::create('editor@example.org', false, null, 'Eda Editor', true);
    test_account_for($id, password_hash(SS_TEST_PASSWORD, PASSWORD_DEFAULT));
    same('ok', attempt_login('editor@example.org', SS_TEST_PASSWORD), 'login');
    $user = current_user();
    same('Eda Editor', $user['display_name'] ?? null, 'display name');
    same(false, user_is_admin($user), 'not admin');
    same(true, user_can_create_surveys($user), 'may create surveys');

    // Disabled while logged in: the next request counts as logged out.
    Members::setStatus($id, 'disabled');
    reset_current_user();
    same(null, current_user(), 'disabled member is logged out');
    logout_user();
    same('failed', attempt_login('editor@example.org', SS_TEST_PASSWORD), 'disabled member cannot log in');
});

test('throttling', function (): void {
    set_config('auth.max_attempts_pair', 3);
    for ($i = 0; $i < 3; $i++) {
        same('failed', attempt_login('throttle@example.org', 'wrong password ' . $i), 'failure ' . ($i + 1));
    }
    same('throttled', attempt_login('throttle@example.org', 'wrong password x'), 'fourth attempt throttled');

    // A successful login clears the pair and account keys of that address.
    same('failed', attempt_login('admin2@example.org', 'wrong password!!'), 'one failure for admin2');
    same('ok', attempt_login('admin2@example.org', SS_TEST_PASSWORD), 'admin2 login');
    logout_user();
    $keys = throttle_keys('admin2@example.org', client_ip_key());
    same(0, LoginAttempts::countRecent('pair', $keys['pair'], 15), 'pair key cleared');
    same(0, LoginAttempts::countRecent('account', $keys['account'], 15), 'account key cleared');
    ok(LoginAttempts::countRecent('ip', $keys['ip'], 15) > 0, 'IP key kept');
    $GLOBALS['ss_config']['auth'] = [];
});

test('login unavailable without app_key', function (): void {
    set_config('app_key', null);
    same('unavailable', attempt_login('admin1@example.org', SS_TEST_PASSWORD), 'no app_key');
    set_config('app_key', str_repeat('t', 32));
});

test('provision_admin: beforeCommit runs before the commit and can roll everything back', function (): void {
    $ran = false;
    $r = provision_admin('hook1@example.org', SS_TEST_PASSWORD, false, null, function () use (&$ran): void {
        $ran = true;
        ok(db()->inTransaction(), 'transaction still open while the hook runs');
    });
    same('created', $r['result'], 'created');
    ok($ran, 'hook ran');
    ok(Members::findByEmail('hook1@example.org') !== null, 'committed');

    $fail = function (): void {
        throw new SetupTokenException('boom');
    };
    throws(SetupTokenException::class, fn () => provision_admin('hook2@example.org', SS_TEST_PASSWORD, false, null, $fail), 'hook failure is rethrown');
    same(null, Members::findByEmail('hook2@example.org'), 'new member rolled back');
    same(false, db()->inTransaction(), 'no transaction left open');

    // A failing hook during recovery leaves the existing account untouched.
    $id = Members::create('hook3@example.org', false, null);
    test_account_for($id, password_hash('old password 123', PASSWORD_DEFAULT));
    throws(SetupTokenException::class, fn () => provision_admin('hook3@example.org', SS_TEST_PASSWORD, true, null, $fail), 'hook failure during recovery');
    same(false, Members::findByEmail('hook3@example.org')['is_admin'], 'recovery rolled back: still not admin');
    ok(password_verify('old password 123', (string) Users::findByEmail('hook3@example.org')['password_hash']), 'recovery rolled back: old password kept');
});

test('setup_run: token, validation, single use, recovery', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'sstok');
    $token = str_repeat('Tk', 20);
    $write = static fn () => file_put_contents($path, $token . "\n");
    $write();
    $pw = SS_TEST_PASSWORD;
    db()->exec('DELETE FROM login_attempts');

    same('failed', setup_run('wrong', 'setup1@example.org', $pw, $pw, $path), 'wrong token');
    same('failed', setup_run(null, 'setup1@example.org', $pw, $pw, $path), 'missing token');
    same('failed', setup_run([$token], 'setup1@example.org', $pw, $pw, $path), 'array instead of a string');
    same('invalid_email', setup_run($token, 'not an address', $pw, $pw, $path), 'invalid e-mail');
    same('invalid_email', setup_run($token, 'änna@example.org', $pw, $pw, $path), 'non-ASCII e-mail');
    same('invalid_email', setup_run($token, null, $pw, $pw, $path), 'missing e-mail');
    same('mismatch', setup_run($token, 'setup1@example.org', $pw, $pw . 'x', $path), 'passwords differ');
    same('too_short', setup_run($token, 'setup1@example.org', 'short', 'short', $path), 'short password');
    same('too_long', setup_run($token, 'setup1@example.org', str_repeat('a', 73), str_repeat('a', 73), $path), '73 bytes');
    same('invalid', setup_run($token, 'setup1@example.org', "valid but \0 nul", "valid but \0 nul", $path), 'NUL byte');
    same(null, Members::findByEmail('setup1@example.org'), 'failed attempts create nothing');
    ok(is_file($path), 'token file still there');

    same('done', setup_run(" $token \n", 'Setup1@Example.org', $pw, $pw, $path), 'correct token (surrounding whitespace ignored)');
    ok(!is_file($path), 'token file deleted');
    $m = Members::findByEmail('setup1@example.org');
    same(true, $m['is_admin'] ?? null, 'admin flag');
    ok(Users::findByEmail('setup1@example.org') !== null, 'account created');
    same('failed', setup_run($token, 'setup2@example.org', $pw, $pw, $path), 'the token cannot be used twice');
    same(null, Members::findByEmail('setup2@example.org'), 'no second account');
    same('ok', attempt_login('setup1@example.org', $pw), 'the new admin can log in');
    logout_user();

    // Recovery: an existing, disabled member with an account becomes an active admin with the new password.
    $id = Members::create('setup3@example.org', false, null);
    test_account_for($id, password_hash('old password 123', PASSWORD_DEFAULT));
    Members::setStatus($id, 'disabled');
    $write();
    same('done', setup_run($token, 'setup3@example.org', $pw, $pw, $path), 'recovery of an existing address');
    $m = Members::findByEmail('setup3@example.org');
    same([true, 'active'], [$m['is_admin'], $m['status']], 'recovered: admin and active');
    same('ok', attempt_login('setup3@example.org', $pw), 'new password works');
    logout_user();
    same('failed', attempt_login('setup3@example.org', 'old password 123'), 'old password no longer works');

    if (is_file($path)) {
        unlink($path);
    }
    db()->exec('DELETE FROM login_attempts');
});

test('setup_run: throttled per client address, unavailable without app_key', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'sstok');
    $token = str_repeat('Tk', 20);
    file_put_contents($path, $token);
    $pw = SS_TEST_PASSWORD;
    db()->exec('DELETE FROM login_attempts');

    set_config('auth.max_attempts_setup', 3);
    for ($i = 1; $i <= 3; $i++) {
        same('failed', setup_run('wrong' . $i, 'throttle@example.org', $pw, $pw, $path), 'wrong token ' . $i);
    }
    same('throttled', setup_run('wrong4', 'throttle@example.org', $pw, $pw, $path), 'fourth attempt');
    same('throttled', setup_run($token, 'throttle@example.org', $pw, $pw, $path), 'even the right token is refused while throttled');
    ok(is_file($path), 'token file untouched');
    same(null, Members::findByEmail('throttle@example.org'), 'nothing created');
    same(3, LoginAttempts::countRecent('setup', auth_hmac('setup', client_ip_key()), 15), 'only the three wrong tokens were recorded');
    $GLOBALS['ss_config']['auth'] = [];

    db()->exec('DELETE FROM login_attempts');
    set_config('app_key', null);
    same('unavailable', setup_run($token, 'nokey@example.org', $pw, $pw, $path), 'no app_key');
    set_config('app_key', str_repeat('t', 32));
    same('done', setup_run($token, 'nokey@example.org', $pw, $pw, $path), 'works again with app_key');
    ok(!is_file($path), 'token deleted');
    db()->exec('DELETE FROM login_attempts');
});

test('setup_run: unwritable data directory (not on Windows or as root)', function (): void {
    if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
        ok(true, 'skipped');
        return;
    }
    $dir = sys_get_temp_dir() . '/ss-unwritable-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $path = $dir . '/setup-token';
    file_put_contents($path, str_repeat('Tk', 20));
    chmod($dir, 0555);
    same('not_writable', setup_run(str_repeat('Tk', 20), 'ro@example.org', SS_TEST_PASSWORD, SS_TEST_PASSWORD, $path), 'directory not writable');
    same(null, Members::findByEmail('ro@example.org'), 'nothing created');
    chmod($dir, 0755);
    unlink($path);
    rmdir($dir);
});

/* ------------------------------------------- accounts, preferences, reset */

/** A member with an account and SS_TEST_PASSWORD; returns the user id. */
function test_account(string $email, bool $admin = false): int
{
    $memberId = Members::create($email, $admin, null);
    $userId = test_account_for($memberId, password_hash(SS_TEST_PASSWORD, PASSWORD_DEFAULT));
    return $userId;
}

/**
 * Read and remove the mails in $dir. Returns [token or null, headers, text]
 * of the single mail, or [null, [], ''] if there is not exactly one.
 */
function test_take_reset_mail(string $dir): array
{
    $files = mail_test_files($dir);
    $result = [null, [], ''];
    if (count($files) === 1) {
        [$headers, $text] = mail_test_parse((string) file_get_contents($files[0]));
        $token = preg_match('#/en/password-reset\?token=([0-9a-f]{64})#', $text, $m) === 1 ? $m[1] : null;
        $result = [$token, $headers, $text];
    }
    foreach ($files as $file) {
        unlink($file);
    }
    return $result;
}

test('Settings: set, read, delete; mail_from from preferences', function (): void {
    $before = $GLOBALS['ss_config']['mail'] ?? null;
    set_config('mail.from', 'config@example.org');
    Settings::delete('mail_from');
    same('config@example.org', mail_from(), 'config fallback');
    Settings::set('mail_from', 'prefs@example.org');
    same('prefs@example.org', setting('mail_from'), 'setting stored and cache refreshed');
    same('prefs@example.org', mail_from(), 'preferences win over config');
    Settings::set('mail_from', 'not an address');
    same('config@example.org', mail_from(), 'invalid setting falls back to config');
    Settings::delete('mail_from');
    same(null, setting('mail_from'), 'deleted');
    $source = db()->query("SELECT source FROM settings WHERE setting_key = 'site_name'")->fetchColumn();
    ok($source === false || in_array($source, ['seed', 'admin'], true), 'site_name row untouched');
    $GLOBALS['ss_config']['mail'] = $before;
});

test('trusted_base_url ignores the settings table completely', function (): void {
    $saved = [$_SERVER, $GLOBALS['ss_config']['base_url'] ?? null];
    set_config('base_url', null);
    $_SERVER['HTTP_HOST'] = 'surveys.example.org';
    $_SERVER['HTTPS'] = 'on';
    foreach (['base_url', '_base_url'] as $key) {
        Settings::set($key, 'https://stored.example.org');
        same(null, trusted_base_url(), 'a valid ' . $key . ' row is not used');
        same(null, mail_link_base('test'), 'and a mailed link is refused: ' . $key);
        Settings::delete($key);
    }
    Settings::set('base_url', 'https://stored.example.org');
    set_config('base_url', 'https://config.example.org/');
    same('https://config.example.org', trusted_base_url(), 'config is used, the row is irrelevant');
    set_config('base_url', 'https://config.example.org/path');
    same(null, trusted_base_url(), 'a broken config value does not fall back to the row');
    Settings::delete('base_url');
    [$_SERVER, $GLOBALS['ss_config']['base_url']] = $saved;
});

test('setup_run saves no site address', function (): void {
    $saved = $GLOBALS['ss_config']['base_url'] ?? null;
    set_config('base_url', null);
    Settings::delete('base_url');
    same(6, (new ReflectionFunction('setup_run'))->getNumberOfParameters(), 'setup_run has no site address parameter');
    $path = sys_get_temp_dir() . '/ss-setup-base-' . bin2hex(random_bytes(4));
    $token = str_repeat('Bu', 20);
    file_put_contents($path, $token . "\n");
    $_SERVER['HTTP_HOST'] = 'surveys.example.org';
    same('done', setup_run($token, 'base1@example.org', SS_TEST_PASSWORD, SS_TEST_PASSWORD, $path), 'setup works without any site address');
    unset($_SERVER['HTTP_HOST']);
    same(null, setting('base_url'), 'nothing saved for base_url');
    same(null, setting('_base_url'), 'nothing remembered either');
    @unlink($path);
    $GLOBALS['ss_config']['base_url'] = $saved;
});

/** Render a template inside the layout and return the HTML (the runner buffers output). */
function test_render(string $template, array $vars): string
{
    ob_start();
    try {
        render($template, $vars + ['pageTitle' => 'Test', 'noIndex' => true, 'noFollow' => true]);
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}

test('the site address is not shown to admins (preferences, setup)', function (): void {
    set_locale('en');
    $prefs = test_render('admin/settings', ['siteNameField' => 'Test', 'schemeChosen' => 'green', 'mailFrom' => '', 'configFrom' => '', 'effectiveFrom' => null, 'error' => null, 'notice' => null]);
    $setup = test_render('setup', ['unavailable' => false, 'error' => null, 'email' => '', 'displayName' => '']);
    foreach (['preferences' => $prefs, 'setup' => $setup] as $page => $html) {
        ok(!str_contains($html, 'base_url'), $page . ': base_url not mentioned');
        ok(!str_contains($html, 'name="base_url"'), $page . ': no input field for the site address');
        ok(!str_contains(strtolower($html), 'site address'), $page . ': no site address status');
    }
    same(2, substr_count($prefs, 'name="_csrf"'), 'preferences: only the two forms (preferences, test mail)');
    same(1, substr_count($setup, 'name="_csrf"'), 'setup: the one setup form');
});

test('links in e-mails fail closed: without a site address nothing is sent and the reason is logged once per request', function (): void {
    $dir = mail_test_setup();
    Settings::delete('base_url');
    Settings::delete('_base_url');
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    test_account('failclosed@example.org');
    Settings::set('base_url', 'https://admin.example.org'); // a stored value must not count
    $log = $dir . '/child-errors.log';
    $mail = ['transport' => 'log', 'from' => 'noreply@example.org', 'envelope_from' => null, 'log_dir' => $dir];
    // A separate PHP process is one "request": the once-per-request memory of the log starts empty there.
    $code = '$_SERVER["REQUEST_URI"] = "/"; $_SERVER["REMOTE_ADDR"] = "192.0.2.77"; $_SERVER["HTTP_HOST"] = "evil.example"; require ' . var_export(SS_ROOT . '/src/bootstrap.php', true)
        . '; $GLOBALS["ss_config"]["base_url"] = ""; $GLOBALS["ss_config"]["app_key"] = str_repeat("t", 32); $GLOBALS["ss_config"]["mail"] = ' . var_export($mail, true)
        . '; echo json_encode([password_reset_request("failclosed@example.org"), password_reset_request("failclosed@example.org"), trusted_base_url(), registration_request("Fail Closed", "failclosed2@example.org", "en"), registration_request("Fail Closed", "failclosed2@example.org", "en")]);';
    $process = proc_open([PHP_BINARY, '-d', 'error_log=' . $log, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    same(0, proc_close($process), 'the child process ended cleanly');
    same(['sent', 'sent', null, 'sent', 'sent'], json_decode($stdout, true), 'neutral answers, and no site address from the (hostile) Host header');
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'registration created no token');
    same(null, Members::findByEmail('failclosed2@example.org'), 'and no member');
    same([], mail_test_files($dir), 'no mail was written');
    $lines = is_file($log) ? (array) file($log, FILE_IGNORE_NEW_LINES) : [];
    $reset = array_values(array_filter($lines, static fn (string $l): bool => str_contains($l, 'password reset: no site address')));
    same(1, count($reset), 'the reset problem is logged once for two requests');
    ok(str_contains($reset[0] ?? '', 'nothing was sent'), 'the log line says that nothing was sent');
    ok(str_contains($reset[0] ?? '', 'config/local.php'), 'and where to fix it: the config file');
    ok(!str_contains(implode("\n", $lines), 'failclosed@example.org'), 'no e-mail address in the log');
    $registration = array_filter($lines, static fn (string $l): bool => str_contains($l, 'registration: no site address'));
    same(1, count($registration), 'registration gets its own line, also once for two requests');
    Settings::delete('base_url');
    mail_test_cleanup($dir);
});
test('password reset: request, mail, single use, new password', function (): void {
    set_locale('en'); // pages call page() first; the CLI has no language loaded otherwise
    $dir = mail_test_setup();
    $savedBase = $GLOBALS['ss_config']['base_url'] ?? '';
    set_config('base_url', 'https://surveys.example.org');
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    $userId = test_account('reset@example.org');

    same('sent', password_reset_request('nobody@example.org'), 'unknown address: same answer');
    same([], mail_test_files($dir), 'no mail for an unknown address');
    same('sent', password_reset_request('not an address'), 'invalid input: same answer');

    same('sent', password_reset_request('Reset@Example.org'), 'known address');
    [$first, $h, $text] = test_take_reset_mail($dir);
    ok($first !== null, 'mail contains a reset link on the trusted site address');
    same('reset@example.org', $h['To'] ?? null, 'sent to the account');
    ok(str_contains($text, 'https://surveys.example.org/en/password-reset?token='), 'link uses base_url');
    ok(str_contains($text, 'within 60 minutes'), 'mail text with the validity');
    $row = db()->query("SELECT token_hash FROM password_resets WHERE user_id = $userId")->fetchColumn();
    same(hash('sha256', (string) $first), $row, 'only the hash is stored');

    same('sent', password_reset_request('reset@example.org'), 'second request');
    [$second] = test_take_reset_mail($dir);
    ok($second !== null && $second !== $first, 'new token');
    same(null, password_reset_lookup($first), 'the older link no longer works');
    ok(password_reset_lookup($second) !== null, 'the newest link works');

    same('mismatch', password_reset_complete($second, 'new password one', 'new password two'), 'mismatch');
    same('too_short', password_reset_complete($second, 'short', 'short'), 'too short');
    same('invalid_link', password_reset_complete($first, 'a new password!', 'a new password!'), 'old link');
    same('done', password_reset_complete($second, 'a new password!', 'a new password!'), 'done');
    same('invalid_link', password_reset_complete($second, 'another password', 'another password'), 'link used only once');
    same('failed', attempt_login('reset@example.org', SS_TEST_PASSWORD), 'old password no longer works');
    same('ok', attempt_login('reset@example.org', 'a new password!'), 'new password works');
    logout_user();
    same('0', (string) db()->query("SELECT COUNT(*) FROM password_resets WHERE user_id = $userId")->fetchColumn(), 'no open links left');

    // Expired link
    PasswordResets::create($userId, hash('sha256', str_repeat('ab', 32)), 0);
    same(null, password_reset_lookup(str_repeat('ab', 32)), 'expired link');

    // Disabled account: same answer, no mail
    $count = 0;
    Members::setStatus(Members::findByEmail('reset@example.org')['id'], 'disabled');
    same('sent', password_reset_request('reset@example.org'), 'disabled: same answer');
    same($count, count(mail_test_files($dir)), 'no mail for a disabled account');
    Members::setStatus(Members::findByEmail('reset@example.org')['id'], 'active');

    // No trusted site address: no mail
    set_config('base_url', '');
    Settings::delete('base_url');
    Settings::delete('_base_url');
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    same('sent', password_reset_request('reset@example.org'), 'no site address: same answer');
    same($count, count(mail_test_files($dir)), 'no mail without a trusted site address');

    $GLOBALS['ss_config']['base_url'] = $savedBase;
    mail_test_cleanup($dir);
});

test('password reset: requests are throttled per address and client', function (): void {
    $dir = mail_test_setup();
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    set_config('auth.max_attempts_reset', 2);
    same('sent', password_reset_request('limit@example.org'), 'first');
    same('sent', password_reset_request('limit@example.org'), 'second');
    same('throttled', password_reset_request('limit@example.org'), 'third is throttled');
    $GLOBALS['ss_config']['auth'] = [];
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'reset'");
    mail_test_cleanup($dir);
});

test('password change and ending other sessions', function (): void {
    $userId = test_account('change@example.org');
    same('ok', attempt_login('change@example.org', SS_TEST_PASSWORD), 'login');
    $user = current_user();
    same('wrong_current', password_change($user, 'wrong password!', 'new password 123', 'new password 123'), 'wrong current password');
    same('mismatch', password_change($user, SS_TEST_PASSWORD, 'new password 123', 'new password 456'), 'mismatch');
    same('too_short', password_change($user, SS_TEST_PASSWORD, 'short', 'short'), 'too short');
    same('done', password_change($user, SS_TEST_PASSWORD, 'new password 123', 'new password 123'), 'done');
    same('change@example.org', current_user()['email'] ?? null, 'this session stays signed in');
    ok(password_verify('new password 123', (string) Users::findByEmail('change@example.org')['password_hash']), 'new hash stored');

    // A change made elsewhere (later than this session's own change) ends this session.
    db()->prepare('UPDATE users SET password_changed_at = ? WHERE id = ?')
        ->execute([gmdate('Y-m-d H:i:s', time() + 5), $userId]);
    reset_current_user();
    same(null, current_user(), 'session ended after a change elsewhere');
    logout_user();
    db()->exec('DELETE FROM login_attempts');
});

test('provision_admin with a display name', function (): void {
    provision_admin('named@example.org', SS_TEST_PASSWORD, false, null, null, '  Nora   Named ');
    same('Nora Named', Members::findByEmail('named@example.org')['display_name'], 'name stored, cleaned');
    provision_admin('named@example.org', SS_TEST_PASSWORD, true);
    same('Nora Named', Members::findByEmail('named@example.org')['display_name'], 'recovery without a name keeps it');
    provision_admin('named@example.org', SS_TEST_PASSWORD, true, null, null, 'Nora N.');
    same('Nora N.', Members::findByEmail('named@example.org')['display_name'], 'recovery with a name updates it');
    throws(InvalidArgumentException::class, fn () => provision_admin('long@example.org', SS_TEST_PASSWORD, false, null, null, str_repeat('x', 256)), 'name too long');
    same(null, Members::findByEmail('long@example.org'), 'nothing created');
});

test('migrations: a half-applied migration is completed on the next run', function (): void {
    // MySQL cannot roll back DDL: simulate 0003, 0004 and 0006 applied but not recorded. They are
    // re-applied together, in order, so the check constraint ends in the form of the newest one.
    db()->exec("DELETE FROM schema_migrations WHERE version IN ('0003_password_resets', '0004_registration', '0006_surveys_core')");
    run_migrations(db());
    same('2', (string) db()->query("SELECT COUNT(*) FROM schema_migrations WHERE version IN ('0003_password_resets', '0004_registration')")->fetchColumn(), 'recorded again');
    $check = db()->query("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_login_attempts_type'")->fetchColumn();
    same('1', (string) $check, 'check constraint present');
    LoginAttempts::record(['reset' => str_repeat('a', 64)]);
    LoginAttempts::record(['register' => str_repeat('b', 64)]);
    ok(true, 'key types reset and register accepted');
    db()->exec("DELETE FROM login_attempts WHERE key_type IN ('reset', 'register')");
    same('1', (string) db()->query("SHOW TABLES LIKE 'registration_tokens'")->rowCount(), 'registration_tokens exists');
    throws(PDOException::class, fn () => migration_exec(db(), 'test', 'SELECT * FROM no_such_table_xyz'), 'other errors still fail');
});

/* ------------------------------------------------------------ registration */

/** Registration test setup: log transport in a temp dir, a trusted site address, a clean throttle and token state. */
function reg_setup(): string
{
    set_locale('en');
    $dir = mail_test_setup();
    set_config('base_url', 'https://surveys.example.org');
    set_config('app_key', str_repeat('t', 32));
    $GLOBALS['ss_config']['auth'] = [];
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    db()->exec('DELETE FROM registration_tokens');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    return $dir;
}

function reg_cleanup(string $dir): void
{
    mail_test_cleanup($dir);
    set_config('base_url', null);
    $GLOBALS['ss_config']['auth'] = [];
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
}

/** Read and remove the mails in $dir. Returns [token or null, headers, text] of the single mail, or [null, [], ''] if there is not exactly one. */
function test_take_register_mail(string $dir): array
{
    $files = mail_test_files($dir);
    $result = [null, [], ''];
    if (count($files) === 1) {
        [$headers, $text] = mail_test_parse((string) file_get_contents($files[0]));
        $token = preg_match('#https://surveys\.example\.org/en/register-confirm\?token=([0-9a-f]{64})#', $text, $m) === 1 ? $m[1] : null;
        $result = [$token, $headers, $text];
    }
    foreach ($files as $file) {
        unlink($file);
    }
    return $result;
}

test('registration: an unknown address gets a link; only the hash and the cleaned name are stored', function (): void {
    $dir = reg_setup();
    same('sent', registration_request('  Ada   Lovelace ', ' Ada@Example.org ', 'en'), 'result');
    [$token, $headers, $text] = test_take_register_mail($dir);
    ok($token !== null, 'the mail contains a link with a 64-hex token on the trusted site address');
    same('ada@example.org', $headers['To'] ?? null, 'sent to the normalised address');
    ok(str_contains($text, 'within 24 hours'), 'the mail states the validity');

    $rows = db()->query('SELECT email, token_hash, display_name, used_at, expires_at FROM registration_tokens')->fetchAll();
    same(1, count($rows), 'one open link');
    same('ada@example.org', $rows[0]['email'] ?? null, 'address stored normalised');
    same(hash('sha256', (string) $token), $rows[0]['token_hash'] ?? null, 'only the hash is stored');
    same('Ada Lovelace', $rows[0]['display_name'] ?? null, 'the entered name, cleaned');
    ok(array_key_exists('used_at', $rows[0]) && $rows[0]['used_at'] === null, 'unused');
    $age = strtotime($rows[0]['expires_at'] . ' UTC') - time();
    ok($age > 24 * 3600 - 120 && $age <= 24 * 3600, 'expires in 24 hours');
    ok(!str_contains((string) json_encode(db()->query('SELECT * FROM registration_tokens')->fetchAll()), (string) $token), 'the raw token is nowhere in the table');
    same(null, Members::findByEmail('ada@example.org'), 'no member is created by the request');
    reg_cleanup($dir);
});

test('registration: every valid address gets the same answer', function (): void {
    $dir = reg_setup();
    Members::create('pending@example.org', false, null);
    test_account('registered@example.org');
    $disabledId = Members::create('disabled@example.org', false, null);
    Members::setStatus($disabledId, 'disabled');

    $results = [];
    $mails = [];
    foreach (['unknown@example.org', 'pending@example.org', 'registered@example.org', 'disabled@example.org'] as $address) {
        $results[$address] = registration_request('Test Person', $address, 'en');
        $mails[$address] = test_take_register_mail($dir);
    }
    same(['sent'], array_values(array_unique($results)), 'one and the same answer for all four');
    ok($mails['unknown@example.org'][0] !== null, 'unknown: a link');
    ok($mails['pending@example.org'][0] !== null, 'member without an account: a link');
    same(null, $mails['registered@example.org'][0], 'registered: no link');
    ok(str_contains($mails['registered@example.org'][2], 'https://surveys.example.org/en/login'), 'registered: a mail that points to the login page');
    same([], $mails['disabled@example.org'][1], 'disabled: no mail at all');
    same(['pending@example.org', 'unknown@example.org'], db()->query('SELECT email FROM registration_tokens ORDER BY email')->fetchAll(PDO::FETCH_COLUMN), 'tokens only for the first two');
    reg_cleanup($dir);
});

test('registration: validation, throttling, a newer link replaces the older one', function (): void {
    $dir = reg_setup();
    foreach (['', 'nope', 'änna@example.org', "a@example.org\r\nBcc: x@example.org", str_repeat('a', 250) . '@example.org'] as $bad) {
        same('invalid_email', registration_request('Test Person', $bad, 'en'), 'invalid address: ' . json_encode(substr($bad, 0, 30)));
    }
    foreach (['', '   ', "\0\x01", str_repeat('n', 256), "bad \xff utf8"] as $bad) {
        same('invalid_name', registration_request($bad, 'name@example.org', 'en'), 'invalid name: ' . json_encode(substr($bad, 0, 20)));
    }
    same([], mail_test_files($dir), 'nothing sent for invalid input');
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'no token stored');
    same(0, (int) db()->query("SELECT COUNT(*) FROM login_attempts WHERE key_type = 'register'")->fetchColumn(), 'invalid input does not count against the limits');

    // a newer link replaces the older one
    registration_request('Test Person', 'again@example.org', 'en');
    [$first] = test_take_register_mail($dir);
    registration_request('Test Person', 'again@example.org', 'en');
    [$second] = test_take_register_mail($dir);
    ok($first !== null && $second !== null && $first !== $second, 'a new token');
    same(null, registration_check_token((string) $first), 'the older link no longer works');
    ok(registration_check_token((string) $second) !== null, 'the newest link works');
    same(1, (int) db()->query("SELECT COUNT(*) FROM registration_tokens WHERE email = 'again@example.org'")->fetchColumn(), 'one open link per address');

    // per address: 5 requests per window (2 already counted for again@), then "throttled"
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    for ($i = 1; $i <= 5; $i++) {
        same('sent', registration_request('Test Person', 'limit@example.org', 'en'), 'request ' . $i);
    }
    $before = count(mail_test_files($dir));
    same('throttled', registration_request('Test Person', 'limit@example.org', 'en'), 'sixth request for one address');
    same($before, count(mail_test_files($dir)), 'sends nothing');
    same('sent', registration_request('Test Person', 'other@example.org', 'en'), 'other addresses are not affected');

    // per client address: its own, higher limit
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'register'");
    set_config('auth.max_attempts_register_ip', 3);
    for ($i = 1; $i <= 3; $i++) {
        same('sent', registration_request('Test Person', 'ip' . $i . '@example.org', 'en'), 'client request ' . $i);
    }
    same('throttled', registration_request('Test Person', 'ip4@example.org', 'en'), 'fourth request from one client');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.99';
    same('sent', registration_request('Test Person', 'ip5@example.org', 'en'), 'another client is not affected');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    reg_cleanup($dir);
});

test('registration: without a trusted site address no token is created and nothing is sent', function (): void {
    $dir = reg_setup();
    foreach ([null, '', 'https://surveys.example.org/path'] as $base) {
        set_config('base_url', $base);
        same('sent', registration_request('Test Person', 'nobase@example.org', 'en'), 'neutral answer for base_url ' . json_encode($base));
    }
    $_SERVER['HTTP_HOST'] = 'evil.example';
    same('sent', registration_request('Test Person', 'nobase@example.org', 'en'), 'a Host header does not stand in for base_url');
    unset($_SERVER['HTTP_HOST']);
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'no token rows');
    same([], mail_test_files($dir), 'no mail');
    same(null, Members::findByEmail('nobase@example.org'), 'no member');

    set_config('base_url', 'https://surveys.example.org');
    set_config('app_key', null);
    same('unavailable', registration_request('Test Person', 'nokey@example.org', 'en'), 'no app_key: unavailable');
    set_config('app_key', str_repeat('t', 32));
    reg_cleanup($dir);
});

test('registration: a mail that could not be sent leaves no open link', function (): void {
    $dir = reg_setup();
    set_config('mail.from', null); // send_mail() fails closed without a sender
    same('sent', registration_request('Test Person', 'nomail@example.org', 'en'), 'neutral answer');
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'the link was removed again');
    reg_cleanup($dir);
});

test('registration: checking a link does not use it up; unknown, expired and used links look alike', function (): void {
    $dir = reg_setup();
    registration_request('Check Person', 'check@example.org', 'en');
    [$token] = test_take_register_mail($dir);
    $row = registration_check_token((string) $token);
    same(['check@example.org', 'Check Person'], [$row['email'] ?? null, $row['display_name'] ?? null], 'valid link');
    ok(registration_check_token((string) $token) !== null, 'checking twice (mail scanners) does not use it up');
    same(null, registration_check_token(str_repeat('0', 64)), 'wrong token');
    db()->exec("UPDATE registration_tokens SET expires_at = '2000-01-01 00:00:00'");
    same(null, registration_check_token((string) $token), 'expired');
    reg_cleanup($dir);
});

test('registration: completing creates the account (address and name), no member, and deletes the link', function (): void {
    $dir = reg_setup();
    registration_request('Fresh Person', 'fresh@example.org', 'en');
    [$token] = test_take_register_mail($dir);
    $id = (int) registration_check_token((string) $token)['id'];

    same('mismatch', registration_complete($id, 'correct horse battery', 'correct horse batterX'), 'mismatch');
    same('too_short', registration_complete($id, 'short', 'short'), 'too short');
    same('too_long', registration_complete($id, str_repeat('a', 73), str_repeat('a', 73)), 'too long');
    same('invalid', registration_complete($id, "valid but \0 nul", "valid but \0 nul"), 'invalid');
    same(null, Members::findByEmail('fresh@example.org'), 'rejected passwords change nothing');
    ok(registration_check_token((string) $token) !== null, 'and the link stays usable');

    same('done', registration_complete($id, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'done');
    same(null, Members::findByEmail('fresh@example.org'), 'no member is created');
    $user = Users::findByEmail('fresh@example.org');
    ok($user !== null && password_verify(SS_TEST_PASSWORD, (string) $user['password_hash']), 'account with the chosen password');
    same(['fresh@example.org', 'Fresh Person', null, false, false, 'active'], [$user['email'], $user['display_name'], $user['member_id'], $user['is_admin'], $user['create_surveys_allowed'], $user['status']], 'address, name, no member, no rights');
    same(0, (int) db()->query('SELECT COUNT(*) FROM registration_tokens')->fetchColumn(), 'the used link is deleted, not kept');
    same(null, registration_check_token((string) $token), 'the link is used up');
    same('invalid_link', registration_complete($id, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'the link works once');
    same('ok', attempt_login('fresh@example.org', SS_TEST_PASSWORD), 'the new account can sign in');
    logout_user();
    reg_cleanup($dir);
});

test('registration: an address that is a member becomes that member by address, nothing on the member changes', function (): void {
    $dir = reg_setup();
    $admin = Members::create('pending.admin@example.org', true, null, 'Pat Pending', true);
    registration_request('Someone Else', 'Pending.Admin@example.org', 'en');
    [$token] = test_take_register_mail($dir);
    same('done', registration_complete((int) registration_check_token((string) $token)['id'], SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'done');
    $m = Members::findByEmail('pending.admin@example.org');
    same($admin, $m['id'] ?? null, 'the same member row');
    same([true, true, 'active', 'Pat Pending'], [$m['is_admin'] ?? null, $m['create_surveys_allowed'] ?? null, $m['status'] ?? null, $m['display_name'] ?? null], 'admin flag, survey permission, status and the existing name are kept');
    $u = Users::findByEmail('pending.admin@example.org');
    same([$admin, true, true, 'Pat Pending'], [$u['member_id'] ?? null, $u['is_admin'] ?? null, $u['create_surveys_allowed'] ?? null, $u['display_name'] ?? null], 'the account is that member: found by address, with its rights and name');

    // a member without a name gets the entered one
    $plain = Members::create('nameless@example.org', false, null);
    registration_request('Nora Nameless', 'nameless@example.org', 'en');
    [$token2] = test_take_register_mail($dir);
    same('done', registration_complete((int) registration_check_token((string) $token2)['id'], SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'done');
    $n = Members::findByEmail('nameless@example.org');
    same([$plain, null, false], [$n['id'] ?? null, $n['display_name'] ?? null, $n['is_admin'] ?? null], 'the member row is not changed (no name added, no flags added)');
    same([$plain, 'Nora Nameless'], [Users::findByEmail('nameless@example.org')['member_id'] ?? null, Users::findByEmail('nameless@example.org')['display_name'] ?? null], 'the account shows the name entered at registration');
    reg_cleanup($dir);
});

test('registration: an account that appeared, or a member disabled, after the mail was sent', function (): void {
    $dir = reg_setup();
    registration_request('Late Person', 'late@example.org', 'en');
    [$token] = test_take_register_mail($dir);
    $id = (int) registration_check_token((string) $token)['id'];
    $memberId = Members::create('late@example.org', false, null);
    test_account_for($memberId, password_hash('other password 1', PASSWORD_DEFAULT));
    same('invalid_link', registration_complete($id, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'existing account');
    ok(password_verify('other password 1', (string) Users::findByEmail('late@example.org')['password_hash']), 'its password is unchanged');
    same(null, registration_check_token((string) $token), 'the link is used up');

    $off = Members::create('off@example.org', false, null);
    registration_request('Off Person', 'off@example.org', 'en');
    [$token2] = test_take_register_mail($dir);
    $id2 = (int) registration_check_token((string) $token2)['id'];
    Members::setStatus($off, 'disabled');
    same('invalid_link', registration_complete($id2, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'disabled member');
    same(null, Users::findByEmail('off@example.org'), 'no account created');
    reg_cleanup($dir);
});

test('registration: a failure while creating the account rolls everything back', function (): void {
    $dir = reg_setup();
    registration_request('Rollback Person', 'rollback@example.org', 'en');
    [$token] = test_take_register_mail($dir);
    $id = (int) registration_check_token((string) $token)['id'];
    // Make the last step fail: with the users table out of the way the INSERT throws after the member row was created.
    db()->exec('RENAME TABLE users TO users_hidden');
    try {
        throws(PDOException::class, fn () => registration_complete($id, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'the failure is reported');
    } finally {
        db()->exec('RENAME TABLE users_hidden TO users');
    }
    same(null, Members::findByEmail('rollback@example.org'), 'no member left behind');
    same(false, db()->inTransaction(), 'no open transaction');
    ok(registration_check_token((string) $token) !== null, 'the link is still usable');
    same('done', registration_complete($id, SS_TEST_PASSWORD, SS_TEST_PASSWORD), 'and works afterwards');
    reg_cleanup($dir);
});

/* ---------------------------------------------------- member administration */

/** The audit rows as one string, to look for data that must not be in them. */
function audit_dump(): string
{
    return (string) json_encode(db()->query('SELECT * FROM audit_log')->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

test('migration 0005: member_profiles and audit_log', function (): void {
    $fks = db()->query("SELECT table_name, column_name, referenced_table_name FROM information_schema.key_column_usage
        WHERE table_schema = DATABASE() AND table_name IN ('audit_log', 'member_profiles') AND referenced_table_name IS NOT NULL
        ORDER BY table_name, column_name")->fetchAll();
    same([
        ['audit_log', 'actor_member_id', 'members'],
        ['member_profiles', 'member_id', 'members'],
    ], array_map(static fn (array $r): array => array_values(array_map('strval', array_values($r))), $fks), 'the only foreign keys: the actor and the profile owner (not target_id)');
    $columns = db()->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'member_profiles' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    same(['member_id', 'affiliation', 'department', 'title', 'occupation', 'city', 'country', 'orcid', 'notes', 'created_at', 'updated_at'], $columns, 'profile columns');
});

test('Members: findById and the registered / not registered state', function (): void {
    $plain = Members::create('byid-plain@example.org', false, null, 'Plain Person');
    $acct = Members::create('byid-acct@example.org', true, null);
    test_account_for($acct, password_hash(SS_TEST_PASSWORD, PASSWORD_DEFAULT));
    $m = Members::findById($plain);
    same('byid-plain@example.org', $m['email'], 'found');
    same(false, $m['has_account'], 'no account');
    same('not_registered', Members::state($m), 'state');
    $a = Members::findById($acct);
    same([true, true, 'registered'], [$a['has_account'], $a['is_admin'], Members::state($a)], 'with account');
    same(null, Members::findById(2147483647), 'unknown id');
    Members::setStatus($plain, 'disabled');
    same('disabled', Members::state(Members::findById($plain)), 'disabled');
});

test('Members::listAll and countAll: paging, search, literal wildcards', function (): void {
    for ($i = 1; $i <= 120; $i++) {
        Members::create(sprintf('pgtest%03d@example.org', $i), false, null, $i % 2 === 0 ? sprintf('Pager Even %03d', $i) : null);
    }
    same(120, Members::countAll('pgtest'), 'count of the search');
    $first = Members::listAll('pgtest', 1);
    $second = Members::listAll('pgtest', 2);
    $third = Members::listAll('pgtest', 3);
    same([50, 50, 20], [count($first), count($second), count($third)], 'pages of 50, 50 and 20');
    same([], Members::listAll('pgtest', 4), 'beyond the last page');
    same('pgtest001@example.org', $first[0]['email'], 'ordered by e-mail: first');
    same('pgtest050@example.org', $first[49]['email'], 'end of page 1');
    same('pgtest051@example.org', $second[0]['email'], 'page 2 continues without overlap');
    same('pgtest120@example.org', $third[19]['email'], 'last row');
    same(Members::listAll('pgtest', 1), Members::listAll('pgtest', 0), 'page 0 counts as page 1');
    same(10, count(Members::listAll('pgtest', 2, 10)), 'custom page size');
    same('pgtest011@example.org', Members::listAll('pgtest', 2, 10)[0]['email'], 'custom page size: offset');

    same(60, Members::countAll('Pager Even'), 'search in the name');
    same(60, Members::countAll('pager even'), 'name search ignores case');
    same(1, Members::countAll('Pager Even 004'), 'specific name');
    same(120, Members::countAll('PGTEST'), 'e-mail search ignores case (addresses are stored in lower case)');
    same(1, Members::countAll('pgtest077@example'), 'part of an address');
    same(0, Members::countAll('no-such-member'), 'no match');
    same(Members::countAll(null), Members::countAll(''), 'empty search is no filter');
    same(Members::countAll(null), Members::countAll('   '), 'blank search is no filter');
    ok(Members::countAll(null) >= 120, 'unfiltered count includes everybody');

    // LIKE wildcards in the search text are taken literally
    Members::create('wild1@example.org', false, null, 'Fifty%Off');
    Members::create('wild2@example.org', false, null, 'Fifty Off');
    Members::create('wild3@example.org', false, null, 'Under_Score');
    Members::create('wild4@example.org', false, null, 'UnderXScore');
    Members::create('wild5@example.org', false, null, 'Bang!Name');
    same(['wild1@example.org'], array_column(Members::listAll('Fifty%Off', 1), 'email'), 'percent sign');
    same(['wild3@example.org'], array_column(Members::listAll('Under_Score', 1), 'email'), 'underscore');
    same(['wild5@example.org'], array_column(Members::listAll('Bang!Name', 1), 'email'), 'the escape character itself');
    same(1, Members::countAll('%'), 'a lone percent sign matches only the name that contains one');
    same(1, Members::countAll('y%O'), 'percent inside a name');
    same(0, Members::countAll('pgtest0%1'), 'no wildcard in the middle');

    // injection attempts are plain text
    same(0, Members::countAll("' OR '1'='1"), 'quote');
    same(0, Members::countAll('\\'), 'backslash');
    // very long search text is cut, not an error
    same(0, Members::countAll(str_repeat('x', 500)), 'long text');

    $row = Members::listAll('pgtest002', 1)[0];
    same(['Pager Even 002', false, 'not_registered'], [$row['display_name'], $row['has_account'], $row['state']], 'row contents');
    Members::setStatus((int) $row['id'], 'disabled');
    same('disabled', Members::listAll('pgtest002', 1)[0]['state'], 'disabled member');
});

test('Members::deleteWithoutAccount: only members nobody has signed up as', function (): void {
    $free = Members::create('del-free@example.org', true, null); // a pending admin
    MemberProfiles::upsert($free, ['city' => 'Köln']);
    same(true, Members::deleteWithoutAccount($free), 'an unclaimed member is deleted');
    same(null, Members::findById($free), 'gone');
    same(null, MemberProfiles::find($free), 'with the profile');
    same(0, (int) db()->query('SELECT COUNT(*) FROM member_profiles WHERE member_id = ' . $free)->fetchColumn(), 'no profile row left');
    same(false, Members::deleteWithoutAccount($free), 'deleting again returns false');
    same(false, Members::deleteWithoutAccount(2147483647), 'an unknown id returns false');

    $claimed = Members::create('del-claimed@example.org', false, null);
    test_account_for($claimed, password_hash(SS_TEST_PASSWORD, PASSWORD_DEFAULT));
    same(false, Members::deleteWithoutAccount($claimed), 'a claimed member is refused (returns false, no exception)');
    ok(Members::findById($claimed) !== null, 'still there');
    ok(Users::findByEmail('del-claimed@example.org') !== null, 'with its account');

    // an account that existed before the member was added counts too (found by address, no link)
    Users::create('del-early@example.org', 'Early', password_hash(SS_TEST_PASSWORD, PASSWORD_DEFAULT));
    $early = Members::create('del-early@example.org', false, null);
    same(false, Members::deleteWithoutAccount($early), 'an account that was there first is enough to refuse');
    ok(Members::findById($early) !== null, 'still there');
    same(true, Members::findById($early)['has_account'], 'and the member shows as registered');
});

test('Members::create sets the flags and the creator at creation time', function (): void {
    $admin = Members::create('creator-admin@example.org', true, null);
    $id = Members::create('flags@example.org', true, $admin, 'Flag Person', true);
    $m = Members::findById($id);
    same([true, true, $admin, 'Flag Person'], [$m['is_admin'], $m['create_surveys_allowed'], $m['created_by'], $m['display_name']], 'flags, creator and name');
});

test('migration 0007: the title list is enforced by the database on both engines; old titles move to the notes', function (): void {
    $insert = db()->prepare('INSERT INTO member_profiles (member_id, title, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
    $now = db_now();
    $make = fn (string $email, ?string $title, ?string $notes = null): int => (function () use ($insert, $email, $title, $notes, $now): int {
        $id = Members::create($email, false, null);
        $insert->execute([$id, $title, $notes, $now, $now]);
        return $id;
    })();

    // accepted: NULL, empty and every listed title (the CHECK and MemberProfiles::TITLES must agree)
    foreach (array_merge([null, ''], MemberProfiles::TITLES) as $n => $title) {
        $make('title-ok' . $n . '@example.org', $title);
    }
    ok(true, 'NULL, empty and the listed titles are accepted');
    // refused: anything else, including a different case (the column collation is case-insensitive, the list is not)
    foreach (['Dr', 'dr.', 'dr. med.', 'pd dr.', 'prof.', 'MSc'] as $n => $title) {
        throws(PDOException::class, fn () => $make('title-bad' . $n . '@example.org', $title), 'refused by the CHECK: ' . $title);
    }
    $check = (int) db()->query("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_member_profiles_title'")->fetchColumn();
    same(1, $check, 'one constraint of that name');

    // data from before the migration: take the constraint away, add old rows, apply the migration again
    db()->exec('ALTER TABLE member_profiles DROP CONSTRAINT chk_member_profiles_title');
    $a = $make('title-old-a@example.org', 'Dr');
    $b = $make('title-old-b@example.org', 'Dr', "Existing note\nsecond line");
    $c = $make('title-old-c@example.org', 'PD Dr.', 'untouched');
    $d = $make('title-old-d@example.org', 'dr. med.'); // wrong case: not in the list as written
    $e = $make('title-old-e@example.org', '');
    db()->exec("DELETE FROM schema_migrations WHERE version = '0007_member_title_choices'");
    run_migrations(db());
    $row = fn (int $id): array => db()->query('SELECT title, notes FROM member_profiles WHERE member_id = ' . $id)->fetch();
    same([null, 'Former title: Dr'], array_values($row($a)), 'an old title moves to the notes, the title is cleared');
    same([null, "Existing note\nsecond line\nFormer title: Dr"], array_values($row($b)), 'appended to existing notes');
    same(['PD Dr.', 'untouched'], array_values($row($c)), 'a title from the list is left alone');
    same([null, 'Former title: dr. med.'], array_values($row($d)), 'the wrong case counts as outside the list and is kept in the notes');
    same(['', null], array_values($row($e)), 'an empty title is left alone');
    same(1, (int) db()->query("SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_member_profiles_title'")->fetchColumn(), 'the constraint is back');
    throws(PDOException::class, fn () => $make('title-after@example.org', 'Dr'), 'and refuses old-style titles again');

    // a half-applied run (everything done, not recorded) can be repeated
    db()->exec("DELETE FROM schema_migrations WHERE version = '0007_member_title_choices'");
    run_migrations(db());
    same(1, (int) db()->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '0007_member_title_choices'")->fetchColumn(), 'applied again without error');
    same([null, 'Former title: Dr'], array_values($row($a)), 'and without moving anything twice');
    db()->exec('DELETE FROM member_profiles');
    db()->exec("DELETE FROM members WHERE email LIKE 'title-%'");
});

test('MemberProfiles: find, upsert, partial updates', function (): void {
    $id = Members::create('prof@example.org', false, null);
    same(null, MemberProfiles::find($id), 'no profile yet');
    MemberProfiles::upsert($id, ['affiliation' => '  Uni  Köln ', 'orcid' => 'free text', 'notes' => "line1\nline2"]);
    $p = MemberProfiles::find($id);
    same('Uni Köln', $p['affiliation'], 'cleaned');
    same('free text', $p['orcid'], 'ORCID kept as typed');
    same("line1\nline2", $p['notes'], 'notes keep their line break');
    same(null, $p['city'], 'untouched fields are null');
    same(MemberProfiles::FIELDS, array_keys($p), 'all fields present');

    MemberProfiles::upsert($id, ['city' => 'Bonn']);
    $p = MemberProfiles::find($id);
    same(['Uni Köln', 'Bonn'], [$p['affiliation'], $p['city']], 'a partial upsert keeps the other fields');
    MemberProfiles::upsert($id, ['affiliation' => '   ', 'ignored_field' => 'x']);
    $p = MemberProfiles::find($id);
    same([null, 'Bonn'], [$p['affiliation'], $p['city']], 'blank clears a field, unknown names are ignored');
    same(1, (int) db()->query('SELECT COUNT(*) FROM member_profiles WHERE member_id = ' . $id)->fetchColumn(), 'one row per member');
    throws(InvalidArgumentException::class, fn () => MemberProfiles::upsert($id, ['city' => str_repeat('x', 256)]), 'too long');
    same('Bonn', MemberProfiles::find($id)['city'], 'nothing stored by the failed call');
    $noNotes = MemberProfiles::withoutNotes(MemberProfiles::find($id));
    same(false, array_key_exists('notes', $noNotes), 'withoutNotes drops the notes');
});

test('audit: the seven events store only ids and fixed values', function (): void {
    db()->exec('DELETE FROM audit_log');
    $actor = Members::create('audit-actor@example.org', true, null, 'Secret Actor Name');
    $target = Members::create('audit-secret@example.org', false, $actor, 'Secret Target Name');

    audit_member_created($actor, $target, true, false);
    audit_admin_flag_changed($actor, $target, true);
    audit_create_surveys_allowed_changed($actor, $target, true);
    audit_member_status_changed($actor, $target, 'disabled');
    audit_display_name_changed($actor, $target);
    audit_profile_changed($actor, $target, ['city', 'notes', 'orcid']);
    audit_member_deleted($actor, $target);

    $rows = AuditLog::recent(50);
    same(7, count($rows), 'seven entries');
    $byAction = [];
    foreach ($rows as $row) {
        $byAction[$row['action']] = $row;
        same(['member', $target, $actor], [$row['target_type'], $row['target_id'], $row['actor_member_id']], $row['action'] . ': target and actor ids');
        ok(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['created_at']) === 1, $row['action'] . ': timestamp');
    }
    same(['member_created' => ['is_admin' => true, 'create_surveys_allowed' => false]], ['member_created' => $byAction['member_created']['details']], 'created: only the two flags');
    same(['to' => true], $byAction['admin_flag_changed']['details'], 'admin flag: only the new value');
    same(['to' => true], $byAction['create_surveys_allowed_changed']['details'], 'create_surveys_allowed: only the new value');
    same(['to' => 'disabled'], $byAction['member_status_changed']['details'], 'status: only the new status');
    same(null, $byAction['display_name_changed']['details'], 'name: no details at all, not even the new name');
    same(['fields' => ['city', 'orcid', 'notes']], $byAction['profile_changed']['details'], 'profile: field names only, in the fixed order');
    same(null, $byAction['member_deleted']['details'], 'deleted: no details');

    $dump = audit_dump();
    foreach (['audit-secret', 'audit-actor', '@', 'Secret Actor', 'Secret Target', 'example.org'] as $needle) {
        ok(!str_contains($dump, $needle), 'no "' . $needle . '" anywhere in the audit log');
    }
    same(7, (int) db()->query('SELECT COUNT(*) FROM audit_log WHERE target_id = ' . $target)->fetchColumn(), 'the entries survive the target being deleted');
});

test('audit: profile_changed never stores content, only allowlisted names', function (): void {
    db()->exec('DELETE FROM audit_log');
    $actor = Members::create('audit-p-actor@example.org', true, null);
    $target = Members::create('audit-p-target@example.org', false, null);
    MemberProfiles::upsert($target, ['affiliation' => 'SECRET-AFFILIATION', 'notes' => 'SECRET-NOTE with maria@example.org', 'orcid' => '0000-0001-SECRET']);
    audit_profile_changed($actor, $target, ['notes', 'affiliation', 'password_hash', 'email', 'SECRET-AFFILIATION', 'notes']);
    audit_profile_changed($actor, $target, []);
    audit_profile_changed($actor, $target, ['not_a_field']);
    $rows = AuditLog::recent(10);
    same(1, count($rows), 'one entry: nothing is written without a known field');
    same(['fields' => ['affiliation', 'notes']], $rows[0]['details'], 'unknown names dropped, duplicates merged, fixed order');
    $dump = audit_dump();
    foreach (['SECRET', 'maria', '@', '0000-0001'] as $needle) {
        ok(!str_contains($dump, $needle), 'profile content "' . $needle . '" is not in the audit log');
    }
    audit_member_status_changed($actor, $target, 'banana');
    same(1, count(AuditLog::recent(10)), 'an unknown status is not recorded');
});

test('audit: a failing log write never throws; the action stands', function (): void {
    db()->exec('DELETE FROM audit_log');
    $actor = Members::create('audit-f-actor@example.org', true, null);
    $target = Members::create('audit-f-target@example.org', false, null);
    $log = sys_get_temp_dir() . '/ss-audit-' . bin2hex(random_bytes(6)) . '.log';
    $previous = (string) ini_get('error_log');
    ini_set('error_log', $log);
    db()->exec('RENAME TABLE audit_log TO audit_log_hidden');
    try {
        Members::setStatus($target, 'disabled');
        audit_member_status_changed($actor, $target, 'disabled');
        audit_member_created($actor, $target, false, false);
        audit_member_deleted($actor, $target);
        audit_admin_flag_changed($actor, $target, false);
        audit_create_surveys_allowed_changed($actor, $target, false);
        audit_display_name_changed($actor, $target);
        audit_profile_changed($actor, $target, ['city']);
    } finally {
        db()->exec('RENAME TABLE audit_log_hidden TO audit_log');
        ini_set('error_log', $previous);
    }
    same('disabled', Members::findById($target)['status'], 'the change itself was made');
    same(0, count(AuditLog::recent(10)), 'no entry (the table was out of the way)');
    $text = (string) @file_get_contents($log);
    @unlink($log);
    same(7, substr_count($text, 'could not be written'), 'every failure is logged');
    ok(str_contains($text, 'member_status_changed for member ' . $target), 'with the action and the member id');
    ok(!str_contains($text, 'example.org'), 'and no e-mail address');
    same(false, db()->inTransaction(), 'no open transaction');
});

test('audit: entries survive the deletion of the actor and of the target', function (): void {
    db()->exec('DELETE FROM audit_log');
    $actor = Members::create('audit-gone-actor@example.org', false, null);
    $target = Members::create('audit-gone-target@example.org', false, null);
    audit_member_created($actor, $target, false, false);
    ok(Members::deleteWithoutAccount($target), 'target deleted');
    ok(Members::deleteWithoutAccount($actor), 'actor deleted');
    $rows = AuditLog::recent(10);
    same(1, count($rows), 'the entry is still there');
    same([null, $target], [$rows[0]['actor_member_id'], $rows[0]['target_id']], 'actor becomes NULL, the target id stays');
});

/* -------------------------------------------------------------- surveys core */

/** An active member to own surveys. */
function survey_test_owner(string $email = 'survey-owner@example.org'): int
{
    return Members::findByEmail($email)['id'] ?? Members::create($email, true, null);
}

/** A survey with n text questions (prompts in the default locale), opened. Returns [survey id, [question ids]]. */
/** Run the statements of one migration file again (as the migration runner does, "already applied" errors tolerated). */
function db_rerun_migration(string $file): void
{
    $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(SS_ROOT . '/src/migrations/' . $file));
    foreach (preg_split('/;\s*$/m', $sql) as $statement) {
        if (trim($statement) !== '') {
            migration_exec(db(), 'rerun-test', $statement);
        }
    }
}

function survey_test_open(string $mode = 'anonymous', bool $public = true, int $questions = 1, string $locale = 'en'): array
{
    $id = Surveys::create($locale, 'Test survey', $mode, $public, survey_test_owner());
    $ids = [];
    for ($i = 1; $i <= $questions; $i++) {
        $q = Questions::create($id, $i, false);
        Questions::savePrompt($q, $locale, 'Question ' . $i);
        $ids[] = $q;
    }
    Surveys::setStatus($id, 'open');
    return [$id, $ids];
}

test('migration 0006: surveys tables exist; constraints hold on both database engines', function (): void {
    $tables = db()->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('surveys', 'survey_translations', 'questions', 'question_translations', 'responses', 'answers')
        ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $tables = array_map('strtolower', $tables);
    sort($tables);
    same(['answers', 'question_translations', 'questions', 'responses', 'survey_translations', 'surveys'], $tables, 'the six tables');
    same(0, (int) db()->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('survey_members')")->fetchColumn(), 'the deferred table is not there');

    $owner = survey_test_owner();
    $now = db_now();
    $insertSurvey = static fn (string $slug, string $mode, int $public, string $status = 'draft') => db()->prepare(
        'INSERT INTO surveys (slug, default_locale, status, answer_mode, is_public, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$slug, 'en', $status, $mode, $public, $owner, $now, $now]);
    throws(PDOException::class, fn () => $insertSurvey('chk-identified-public', 'identified', 1), 'CHECK: an identified survey cannot be public');
    throws(PDOException::class, fn () => $insertSurvey('chk-mode', 'code', 0), 'CHECK: answer_mode only anonymous or identified');
    throws(PDOException::class, fn () => $insertSurvey('chk-status', 'anonymous', 0, 'archived'), 'CHECK: status');
    $insertSurvey('chk-ok-1', 'identified', 0);
    $insertSurvey('chk-ok-2', 'anonymous', 1);
    throws(PDOException::class, fn () => $insertSurvey('chk-ok-1', 'anonymous', 0), 'slug is unique');
    $sid = (int) db()->query("SELECT id FROM surveys WHERE slug = 'chk-ok-1'")->fetchColumn();

    $pid = SurveyPages::create($sid, 1);
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, ?, 1, 'choice', 0, ?, ?)")
        ->execute([$sid, $pid, $now, $now]), 'CHECK: an unknown question type');
    db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, ?, 1, 'text', 0, ?, ?)")->execute([$sid, $pid, $now, $now]);

    $insertResponse = static fn (?string $anon, ?int $member, string $status = 'submitted') => db()->prepare(
        'INSERT INTO responses (survey_id, anon_id, member_id, locale, status, created_at) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$sid, $anon, $member, 'en', $status, gmdate('Y-m-d')]);
    throws(PDOException::class, fn () => $insertResponse(str_repeat('a', 32), $owner), 'CHECK: a response is anonymous or identified, never both');
    throws(PDOException::class, fn () => $insertResponse(str_repeat('c', 32), null, 'maybe'), 'CHECK: response status');
    $insertResponse(null, $owner, 'draft');
    $insertResponse(str_repeat('b', 32), null);
    throws(PDOException::class, fn () => $insertResponse(str_repeat('b', 32), null), 'anon_id is unique');

    // the widening of the login_attempts check by this migration (same pattern as 0004)
    LoginAttempts::record(['survey' => str_repeat('c', 64)]);
    same(1, LoginAttempts::countRecent('survey', str_repeat('c', 64), 5), "login_attempts accepts the new type 'survey'");
    db()->exec("DELETE FROM login_attempts WHERE key_type = 'survey'");
    throws(PDOException::class, fn () => db()->exec("INSERT INTO login_attempts (key_type, key_hash, attempted_at, created_at, updated_at)
        VALUES ('bogus', '" . str_repeat('d', 64) . "', NOW(), NOW(), NOW())"), 'but still rejects unknown types');

    $dateType = (string) db()->query("SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'responses' AND column_name = 'created_at'")->fetchColumn();
    same('date', strtolower($dateType), 'responses.created_at is a DATE (no time of day)');

    db()->exec('DELETE FROM responses');
    db()->exec('DELETE FROM questions');
    db()->exec("DELETE FROM surveys WHERE slug LIKE 'chk-%'");
});

test('migration 0006: the question type check can be widened like 0004 did (DROP CONSTRAINT / ADD CONSTRAINT)', function (): void {
    db()->exec('ALTER TABLE questions DROP CONSTRAINT chk_questions_type');
    db()->exec("ALTER TABLE questions ADD CONSTRAINT chk_questions_type CHECK (type IN ('text', 'choice'))");
    [$sid] = survey_test_open();
    $pid = SurveyPages::firstId($sid);
    db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, ?, 9, 'choice', 0, NOW(), NOW())")->execute([$sid, $pid]);
    db()->exec("DELETE FROM questions WHERE type = 'choice'");
    // back to what migrations 0009 and 0013 made of it
    db()->exec('ALTER TABLE questions DROP CONSTRAINT chk_questions_type');
    db()->exec("ALTER TABLE questions ADD CONSTRAINT chk_questions_type CHECK (type IN ('text', 'email', 'integer', 'single_choice', 'multiselect', 'line'))");
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, ?, 9, 'choice', 0, NOW(), NOW())")->execute([$sid, $pid]), 'restored');
    Surveys::deleteWithoutResponses($sid);
});

test('Surveys: create, find, slug, translations and fallback', function (): void {
    $owner = survey_test_owner();
    $id = Surveys::create('de', 'Meine Umfrage', 'anonymous', false, $owner);
    $s = Surveys::find($id);
    same(['de', 'draft', 'anonymous', false, null, $owner, 0], [$s['default_locale'], $s['status'], $s['answer_mode'], $s['is_public'], $s['answer_mode_locked_at'], $s['created_by'], $s['response_count']], 'a new survey is a draft without a first-response time');
    ok(preg_match('/\A[0-9a-f]{32}\z/', $s['slug']) === 1, 'the slug is 32 random hex characters');
    $other = Surveys::create('de', 'Zweite', 'anonymous', false, $owner);
    ok(Surveys::find($other)['slug'] !== $s['slug'], 'slugs differ');
    same($id, Surveys::findBySlug($s['slug'])['id'], 'find by slug');
    same(null, Surveys::findBySlug('nope'), 'unknown slug');
    same(['de' => ['title' => 'Meine Umfrage', 'description' => '']], Surveys::translations($id), 'the title in the default locale');

    Surveys::saveTranslation($id, 'en', 'My survey', 'About it');
    Surveys::saveTranslation($id, 'en', 'My survey 2', null);
    same('My survey 2', Surveys::translations($id)['en']['title'], 'upsert replaces');
    same(1, (int) db()->query("SELECT COUNT(*) FROM survey_translations WHERE survey_id = $id AND locale = 'en'")->fetchColumn(), 'one row per locale');
    same(false, Surveys::deleteTranslation($id, 'de'), 'the default-locale translation cannot be deleted');
    same(true, Surveys::deleteTranslation($id, 'en'), 'another one can');
    same(['de'], array_keys(Surveys::translations($id)), 'only the default locale is left');

    throws(InvalidArgumentException::class, fn () => Surveys::create('de', 'X', 'identified', true, $owner), 'identified and public is refused by the repository');
    throws(InvalidArgumentException::class, fn () => Surveys::create('de', 'X', 'code', false, $owner), 'unknown mode');
    throws(InvalidArgumentException::class, fn () => Surveys::setStatus($id, 'archived'), 'unknown status');
    same(0, (int) db()->query("SELECT COUNT(*) FROM survey_translations WHERE title = 'X'")->fetchColumn(), 'a refused create leaves no translation behind');
    Surveys::deleteWithoutResponses($id);
    Surveys::deleteWithoutResponses($other);
});

test('Surveys::listPublic: open and public only; the page language or the default locale', function (): void {
    $owner = survey_test_owner();
    $make = static function (string $title, string $mode, bool $public, string $status) use ($owner): int {
        $id = Surveys::create('en', $title, $mode, $public, $owner);
        Surveys::setStatus($id, $status);
        return $id;
    };
    $pub = $make('Listed survey', 'anonymous', true, 'open');
    Surveys::saveTranslation($pub, 'en', 'Listed survey', 'English text');
    Surveys::saveTranslation($pub, 'de', 'Gelistete Umfrage', 'Deutscher Text');
    $make('English only', 'anonymous', true, 'open');
    $make('Secret survey', 'anonymous', false, 'open');
    $make('Draft survey', 'anonymous', true, 'draft');
    $make('Closed survey', 'anonymous', true, 'closed');
    $make('Identified survey', 'identified', false, 'open');

    $de = Surveys::listPublic('de');
    same(['English only', 'Gelistete Umfrage'], array_column($de, 'title'), 'only the open, public, anonymous surveys, newest first; German where a translation exists');
    same([true, false], array_column($de, 'fallback'), 'fallback is flagged only where the default locale is used');
    same(['', 'Deutscher Text'], array_column($de, 'description'), 'description in the page language');
    same(['en', 'en'], array_column($de, 'locale'), 'rows carry the survey locale (for the notice)');
    $en = Surveys::listPublic('en');
    same([false, false], [$en[0]['fallback'], $en[1]['fallback']], 'English: no fallback');
    same(32, strlen($en[0]['slug']), 'rows carry the slug');
    ok(!str_contains(json_encode($en), 'Secret survey') && !str_contains(json_encode($en), 'Identified survey')
        && !str_contains(json_encode($en), 'Draft survey') && !str_contains(json_encode($en), 'Closed survey'), 'no secret, identified, draft or closed survey');
});

test('Questions: order, prompts per locale, update, delete; a question with answers stays', function (): void {
    [$sid, [$q1]] = survey_test_open('anonymous', false, 1);
    $q2 = Questions::create($sid, 5, true);
    Questions::savePrompt($q2, 'en', 'Second');
    Questions::savePrompt($q2, 'de', 'Zweite');
    Questions::savePrompt($q2, 'de', 'Zweite!');
    $list = Questions::listForSurvey($sid);
    same([$q1, $q2], array_column($list, 'id'), 'ordered by position');
    same([false, true], array_column($list, 'required'), 'required flags');
    same(['de' => 'Zweite!', 'en' => 'Second'], $list[1]['prompts'], 'prompts per locale, upsert replaces');
    same(6, Questions::nextPosition($sid), 'next position');
    same(2, Questions::count($sid), 'count');
    same(true, Questions::update($q2, $sid, 0, false), 'update');
    same([$q2, $q1], array_column(Questions::listForSurvey($sid), 'id'), 'new order');
    [$other] = survey_test_open();
    same(false, Questions::update($q1, $other, 1, true), 'a question of another survey is not touched');
    same(false, Questions::delete($q1, $other), 'nor deleted through another survey');
    Questions::deletePrompt($q2, 'de');
    same(['en' => 'Second'], Questions::listForSurvey($sid)[0]['prompts'], 'prompt removed');

    Responses::submit($sid, null, null, 'en', [$q1 => 'an answer']);
    same(false, Questions::delete($q1, $sid), 'a question with answers is refused');
    same(true, Questions::delete($q2, $sid), 'an unanswered question is deleted');
    same(1, Questions::count($sid), 'one left');
    same(1, Questions::listForSurvey($sid)[0]['answer_count'], 'answer count shown');
    same(0, (int) db()->query("SELECT COUNT(*) FROM question_translations WHERE question_id = $q2")->fetchColumn(), 'its prompts went with it');
    throws(PDOException::class, fn () => db()->exec("DELETE FROM questions WHERE id = $q1"), 'the foreign key itself also refuses');
});

test('Responses::submit: identity must fit the mode, only open surveys, first response time is recorded', function (): void {
    [$anon, [$qa, $qb]] = survey_test_open('anonymous', true, 2);
    $member = survey_test_owner('survey-answerer@example.org');
    $uid = test_account_for($member, 'x');
    same(null, Surveys::find($anon)['answer_mode_locked_at'], 'no first-response time before the first answer');

    same(null, Responses::submit($anon, $uid, $member, 'en', [$qa => 'x']), 'a signed-in user on an anonymous survey is refused');
    same(null, Responses::submit($anon, null, $member, 'en', [$qa => 'x']), 'and so is a member id without a user');
    same(0, Responses::count($anon), 'nothing stored');
    same(null, Surveys::find($anon)['answer_mode_locked_at'], 'a refused response records nothing');

    $id = Responses::submit($anon, null, null, 'en', [$qa => "line 1\nline 2", $qb => '', 999999 => 'foreign question']);
    ok($id !== null, 'anonymous response stored');
    $r = Responses::find($id);
    same([null, 'submitted', 'en', gmdate('Y-m-d')], [$r['member_id'], $r['status'], $r['locale'], $r['created_at']], 'no member, submitted, locale, date only');
    ok(preg_match('/\A[0-9a-f]{32}\z/', (string) $r['anon_id']) === 1, 'random anon_id');
    same([$qa => "line 1\nline 2"], $r['answers'], 'only the answered question of this survey is stored');
    ok(Surveys::find($anon)['answer_mode_locked_at'] !== null, 'the first response records its time');
    $lockedAt = Surveys::find($anon)['answer_mode_locked_at'];
    Responses::submit($anon, null, null, 'en', [$qa => 'second']);
    same($lockedAt, Surveys::find($anon)['answer_mode_locked_at'], 'a later response does not move that time');
    same(2, Responses::count($anon), 'two responses');
    $ids = db()->query("SELECT anon_id FROM responses WHERE survey_id = $anon")->fetchAll(PDO::FETCH_COLUMN);
    same(2, count(array_unique($ids)), 'different anon ids');

    // mode and visibility stay editable after responses exist; the stored responses are left as they were
    Surveys::setAccess($anon, 'anonymous', false);
    same(false, Surveys::find($anon)['is_public'], 'the visibility can be changed after responses');
    Surveys::setAccess($anon, 'identified', false);
    same('identified', Surveys::find($anon)['answer_mode'], 'so can the mode');
    same(2, Responses::count($anon), 'the responses are still there');
    same([null, 32], [Responses::find($id)['member_id'], strlen((string) Responses::find($id)['anon_id'])], 'and keep how they were collected');
    throws(InvalidArgumentException::class, fn () => Surveys::setAccess($anon, 'identified', true), 'an identified survey still cannot be public');
    same('identified', Surveys::find($anon)['answer_mode'], 'the refused change left it as it was');
    throws(PDOException::class, fn () => db()->exec("UPDATE surveys SET is_public = 1 WHERE id = $anon"), 'the table CHECK refuses it too');
    Surveys::setAccess($anon, 'anonymous', true);
    same(['anonymous', true], [Surveys::find($anon)['answer_mode'], Surveys::find($anon)['is_public']], 'and back');

    [$ident, [$qi]] = survey_test_open('identified', false, 1);
    same(null, Responses::submit($ident, null, null, 'en', [$qi => 'x']), 'nobody on an identified survey is refused');
    same(null, Responses::submit($ident, null, $member, 'en', [$qi => 'x']), 'a member id without a user is refused');
    $iid = Responses::submit($ident, $uid, $member, 'de', [$qi => 'mine']);
    $ir = Responses::find($iid);
    same([$member, null, null, 'de', gmdate('Y-m-d')], [$ir['member_id'], $ir['user_id'], $ir['anon_id'], $ir['locale'], $ir['created_at']], 'identified as a member: member_id only, no user_id, no anon id, date only');

    [$draft, [$qd]] = survey_test_open();
    Surveys::setStatus($draft, 'draft');
    same(null, Responses::submit($draft, null, null, 'en', [$qd => 'x']), 'a draft survey takes no response');
    Surveys::setStatus($draft, 'closed');
    same(null, Responses::submit($draft, null, null, 'en', [$qd => 'x']), 'a closed survey takes none');
    same(0, Responses::count($draft), 'nothing stored');
    same(null, Responses::submit(2147483647, null, null, 'en', []), 'unknown survey');
    same(false, db()->inTransaction(), 'no open transaction left behind');
});

test('one response per member and survey: the unique key behaves the same on MySQL and MariaDB', function (): void {
    $member = Members::create('once@example.org', false, null);
    $other = Members::create('once2@example.org', false, null);
    [$ident, [$q]] = survey_test_open('identified', false, 1);
    [$ident2, [$q2]] = survey_test_open('identified', false, 1);
    $uid = test_account_for($member, 'x');
    $uid2 = test_account_for($other, 'x');
    same(false, Responses::hasResponded($ident, $uid, $member), 'not answered yet');
    ok(Responses::submit($ident, $uid, $member, 'en', [$q => 'first']) !== null, 'the first response is stored');
    same(true, Responses::hasResponded($ident, $uid, $member), 'now answered');
    same(false, Responses::hasResponded($ident, $uid2, $other), 'another member has not');
    same(null, Responses::submit($ident, $uid, $member, 'en', [$q => 'second']), 'a second response of the same member is refused');
    same(1, Responses::count($ident), 'only one stored');
    same(false, db()->inTransaction(), 'no open transaction left behind');
    ok(Responses::submit($ident, $uid2, $other, 'en', [$q => 'mine']) !== null, 'another member may answer');
    ok(Responses::submit($ident2, $uid, $member, 'en', [$q2 => 'other survey']) !== null, 'the same member may answer another survey');

    // the database itself refuses a duplicate, even past the application check
    $insert = db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, locale, status, created_at) VALUES (?, NULL, ?, 'en', 'submitted', ?)");
    throws(PDOException::class, fn () => $insert->execute([$ident, $member, gmdate('Y-m-d')]), 'unique (survey_id, member_id)');

    // NULL member ids (anonymous responses) do not collide: that is why no partial index is needed
    [$anon, [$qa]] = survey_test_open('anonymous', true, 1);
    foreach ([1, 2, 3] as $n) {
        ok(Responses::submit($anon, null, null, 'en', [$qa => 'a' . $n]) !== null, 'anonymous response ' . $n);
    }
    same(3, Responses::count($anon), 'any number of anonymous responses');
    $idx = db()->prepare("SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'responses' AND INDEX_NAME = 'uq_responses_member' AND SEQ_IN_INDEX = 1");
    $idx->execute();
    same('0', (string) $idx->fetchColumn(), 'the index is unique');

    // the narrow catch in submit(): only this violation counts, other errors keep their type
    $caught = null;
    try {
        $insert->execute([$ident, $member, gmdate('Y-m-d')]);
    } catch (PDOException $e) {
        $caught = $e;
    }
    ok($caught !== null && Responses::isDuplicateRespondent($caught), 'the real duplicate error of this engine is recognised');
    $dupAnon = db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, locale, status, created_at) VALUES (?, ?, NULL, 'en', 'submitted', ?)");
    $dupAnon->execute([$anon, str_repeat('a', 32), gmdate('Y-m-d')]);
    $other = null;
    try {
        $dupAnon->execute([$anon, str_repeat('a', 32), gmdate('Y-m-d')]);
    } catch (PDOException $e) {
        $other = $e;
    }
    ok($other !== null && !Responses::isDuplicateRespondent($other), 'a duplicate on another key is not mistaken for it');
    $fk = null;
    try {
        db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, locale, status, created_at) VALUES (2147483647, 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', NULL, 'en', 'submitted', ?)")->execute([gmdate('Y-m-d')]);
    } catch (PDOException $e) {
        $fk = $e;
    }
    ok($fk !== null && !Responses::isDuplicateRespondent($fk), 'a foreign key error is not mistaken for it');
});

test('Responses::submit rolls back completely if storing an answer fails', function (): void {
    [$sid, [$q]] = survey_test_open();
    db()->exec('RENAME TABLE answers TO answers_hidden');
    try {
        throws(PDOException::class, fn () => Responses::submit($sid, null, null, 'en', [$q => 'x']), 'the failure is reported');
    } finally {
        db()->exec('RENAME TABLE answers_hidden TO answers');
    }
    same(0, Responses::count($sid), 'no response left behind');
    same(null, Surveys::find($sid)['answer_mode_locked_at'], 'no first-response time');
    same(false, db()->inTransaction(), 'no open transaction');
});

test('Surveys::deleteWithoutResponses: refused once responses exist, nothing is cascaded away', function (): void {
    [$sid, [$q]] = survey_test_open();
    Surveys::saveTranslation($sid, 'de', 'Deutsch', null);
    $keep = Responses::submit($sid, null, null, 'en', [$q => 'precious']);
    same(false, Surveys::deleteWithoutResponses($sid), 'refused (returns false, no exception)');
    ok(Surveys::find($sid) !== null && Responses::find($keep) !== null, 'survey and response are still there');
    same([$q => 'precious'], Responses::find($keep)['answers'], 'and the answer');

    [$free, [$fq]] = survey_test_open();
    $before = (int) db()->query('SELECT COUNT(*) FROM question_translations')->fetchColumn();
    same(true, Surveys::deleteWithoutResponses($free), 'a survey without responses is deleted');
    same(null, Surveys::find($free), 'gone');
    same(0, (int) db()->query("SELECT COUNT(*) FROM questions WHERE id = $fq")->fetchColumn(), 'with its questions');
    same($before - 1, (int) db()->query('SELECT COUNT(*) FROM question_translations')->fetchColumn(), 'prompts');
    same(0, (int) db()->query("SELECT COUNT(*) FROM survey_translations WHERE survey_id = $free")->fetchColumn(), 'and translations');
    same(false, Surveys::deleteWithoutResponses($free), 'deleting again returns false');
    same(false, Surveys::deleteWithoutResponses(2147483647), 'unknown id returns false');
});

test('survey_can_edit: creator and admins; every other member is refused', function (): void {
    $survey = ['created_by' => 7];
    same(true, survey_can_edit(['member_id' => 7, 'is_admin' => false], $survey), 'the creator');
    same(false, survey_can_edit(['member_id' => 8, 'is_admin' => false], $survey), 'another member');
    same(true, survey_can_edit(['member_id' => 8, 'is_admin' => true], $survey), 'an admin (docs/roles-and-invitations.md §3)');
    same(false, survey_can_edit(null, $survey), 'nobody signed in');
    same(false, survey_can_edit(['is_admin' => false], ['created_by' => 7]), 'a user array without member_id');
});

test('survey admin pages check survey_can_edit() at every action (call sites)', function (): void {
    foreach (['admin/survey-edit.php' => 1, 'admin/survey-delete.php' => 1, 'admin/surveys.php' => 1] as $file => $min) {
        $code = (string) file_get_contents(SS_ROOT . '/' . $file);
        ok(substr_count($code, 'survey_can_edit(') >= $min, $file . ' calls survey_can_edit()');
    }
    // in survey-edit.php the check comes before the first POST handling
    $edit = (string) file_get_contents(SS_ROOT . '/admin/survey-edit.php');
    ok(strpos($edit, 'survey_can_edit(') < strpos($edit, "REQUEST_METHOD'] ?? 'GET') === 'POST'"), 'survey-edit.php checks before it handles any POST');
    $delete = (string) file_get_contents(SS_ROOT . '/admin/survey-delete.php');
    ok(strpos($delete, 'survey_can_edit(') < strpos($delete, 'deleteWithoutResponses('), 'survey-delete.php checks before it deletes');
});

/* ---------------------------------------------------------------- users independent of members */

/** A users row (no member) created $days ago. */
function purge_test_user(string $email, float $days): int
{
    $id = Users::create($email, 'Person', 'x');
    db()->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', (int) (time() - $days * 86400)), $id]);
    return $id;
}

function purge_test_clear(): void
{
    db()->exec('DELETE FROM answers');
    db()->exec('DELETE FROM responses');
    db()->exec('DELETE FROM questions');
    db()->exec('DELETE FROM surveys');
    db()->exec('DELETE FROM users');
    db()->exec('DELETE FROM members');
}

function purge_test_exists(int $id): bool
{
    return (int) db()->query("SELECT COUNT(*) FROM users WHERE id = $id")->fetchColumn() === 1;
}

test('migration 0008: columns, keys and the exactly-one-identity check', function (): void {
    purge_test_clear();
    $cols = db()->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetchAll(PDO::FETCH_COLUMN);
    ok(in_array('email', $cols, true) && in_array('name', $cols, true), 'users: email and name');
    // users.member_id stays as an unused, nullable column (no key, no foreign key) until a clean-up migration
    same('YES', (string) db()->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'member_id'")->fetchColumn(), 'users.member_id: nullable, unused');
    same(0, (int) db()->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'member_id'")->fetchColumn(), 'users.member_id: no key, no foreign key');
    same('0', (string) db()->query("SELECT NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'uq_users_email' AND SEQ_IN_INDEX = 1")->fetchColumn(), 'unique email');
    throws(PDOException::class, function (): void {
        Users::create('dup@example.org', 'A', 'x');
        Users::create('DUP@example.org', 'B', 'x');
    }, 'the same address (any case) cannot be registered twice');

    $member = Members::create('chk-m@example.org', false, null);
    $uid = Users::create('chk-u@example.org', 'U', 'x');
    [$s] = survey_test_open('identified', false, 1);
    $ins = db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, user_id, locale, status, created_at) VALUES (?, ?, ?, ?, 'en', 'submitted', ?)");
    $d = gmdate('Y-m-d');
    ok($ins->execute([$s, str_repeat('a', 32), null, null, $d]), 'anonymous row accepted');
    ok($ins->execute([$s, null, $member, null, $d]), 'member row accepted');
    ok($ins->execute([$s, null, null, $uid, $d]), 'user row accepted');
    throws(PDOException::class, fn () => $ins->execute([$s, null, null, null, $d]), 'no identity refused');
    throws(PDOException::class, fn () => $ins->execute([$s, null, $member, $uid, $d]), 'member and user refused');
    throws(PDOException::class, fn () => $ins->execute([$s, str_repeat('b', 32), null, $uid, $d]), 'anon and user refused');
    throws(PDOException::class, fn () => $ins->execute([$s, null, null, $uid, $d]), 'unique (survey_id, user_id)');
    throws(PDOException::class, fn () => db()->exec("DELETE FROM users WHERE id = $uid"), 'FK RESTRICT: a user with a response cannot be deleted');
    purge_test_clear();
});

test('migration 0008: back-fills an old-schema users table and can be re-run', function (): void {
    purge_test_clear();
    $m = Members::create('legacy@example.org', false, null, 'Legacy Name');
    // put the table back into its pre-0008 shape (data included), then forget the migration
    db()->exec('ALTER TABLE users DROP INDEX uq_users_email');
    db()->exec('ALTER TABLE users MODIFY email VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL');
    db()->exec("INSERT INTO users (email, name, member_id, password_hash, created_at, updated_at) VALUES (NULL, NULL, $m, 'x', NOW(), NOW())");
    db()->exec("DELETE FROM schema_migrations WHERE version = '0008_users_independent'");
    run_migrations(db());
    $u = Users::findByEmail('legacy@example.org');
    same(['legacy@example.org', 'Legacy Name', $m], [$u['email'] ?? null, $u['display_name'] ?? null, $u['member_id'] ?? null], 'email and name copied from the member; resolved by address');
    same('NO', (string) db()->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email'")->fetchColumn(), 'email is NOT NULL again');
    db()->exec('UPDATE users SET member_id = NULL'); // as the application leaves it: unused
    // a second full re-run, when everything is already applied
    db()->exec("DELETE FROM schema_migrations WHERE version = '0008_users_independent'");
    run_migrations(db());
    same('1', (string) db()->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '0008_users_independent'")->fetchColumn(), 'recorded once');
    same(1, (int) db()->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'data intact');
    purge_test_clear();
});

test('email resolution: membership comes from the address, per request, never stored', function (): void {
    purge_test_clear();
    $uid = Users::create('Resolve@Example.org', 'Plain Name', 'x');
    $u = Users::findByEmail('resolve@example.org');
    same(['resolve@example.org', 'Plain Name', null, false, false, 'active'], [$u['email'], $u['display_name'], $u['member_id'], $u['is_admin'], $u['create_surveys_allowed'], $u['status']], 'stored lowercase; no member, no rights');
    same($uid, $u['id'], 'id is the users id');

    $backup = Members::create('backup-admin@example.org', true, null);
    Users::create('backup-admin@example.org', 'Backup', 'x');
    $m = Members::create('resolve@example.org', true, null, 'Member Name', true);
    $u = Users::findByEmail('resolve@example.org');
    same([$m, 'Member Name', true, true], [$u['member_id'], $u['display_name'], $u['is_admin'], $u['create_surveys_allowed']], 'adding a member with that address is enough: no link step');
    same($uid, $u['id'], 'still the same users row');

    Members::setStatus($m, 'disabled');
    same(null, Users::findActiveById($uid), 'a disabled member counts as signed out');
    Members::setStatus($m, 'active');
    ok(Users::findActiveById($uid) !== null, 'active again');
    db()->prepare('UPDATE members SET is_admin = 0, create_surveys_allowed = 0 WHERE id = ?')->execute([$m]);
    $u = Users::findActiveById($uid);
    same([false, false, $m], [$u['is_admin'], $u['create_surveys_allowed'], $u['member_id']], 'flag changes apply on the next read');

    db()->exec("DELETE FROM members WHERE id = $m");
    $u = Users::findActiveById($uid);
    same([null, false, 'Plain Name'], [$u['member_id'], $u['is_admin'], $u['display_name']], 'without the member the user is a plain user again');

    // exact binary comparison: only the normalised form matches
    db()->exec("INSERT INTO members (email, display_name, is_admin, create_surveys_allowed, status, created_at, updated_at) VALUES ('RESOLVE@example.org', 'Upper', 1, 1, 'active', NOW(), NOW())");
    same(null, Users::findByEmail('resolve@example.org')['member_id'], 'a differently cased member address does not match');
    purge_test_clear();
});

test('a non-member user has no member powers', function (): void {
    purge_test_clear();
    $uid = Users::create('basic@example.org', 'Basic', 'x');
    $u = Users::findActiveById($uid);
    same(false, user_can_create_surveys($u), 'no survey creation');
    same(false, user_is_admin($u), 'no admin');
    throws(LogicException::class, fn () => acting_member_id($u), 'acting_member_id refuses a user without a member');
    same(false, survey_can_edit($u, ['created_by' => 0]), 'cannot edit surveys');
    $m = Members::create('basic@example.org', true, null);
    $u = Users::findActiveById($uid);
    same($m, acting_member_id($u), 'with a member the id is that of the member');
    purge_test_clear();
});

test('identified surveys: a basic user answers as user_id, a member as member_id', function (): void {
    purge_test_clear();
    [$s, [$q]] = survey_test_open('identified', false, 1);
    $basic = Users::create('basic2@example.org', 'B', 'x');
    $rid = Responses::submit($s, $basic, null, 'en', [$q => 'a']);
    ok($rid !== null, 'accepted');
    $r = Responses::find((int) $rid);
    same([null, $basic, null], [$r['member_id'], $r['user_id'], $r['anon_id']], 'user_id only');
    $m = Members::create('member2@example.org', false, null);
    $mu = Users::create('member2@example.org', 'M', 'x');
    $rid = Responses::submit($s, $mu, $m, 'en', [$q => 'a']);
    $r = Responses::find((int) $rid);
    same([$m, null, null], [$r['member_id'], $r['user_id'], $r['anon_id']], 'member_id only');
    same(null, Responses::submit($s, $basic, null, 'en', [$q => 'again']), 'one response per user');
    purge_test_clear();
});

test('one response per PERSON: answered as a basic user, promoted to member, cannot answer again', function (): void {
    purge_test_clear();
    [$s, [$q]] = survey_test_open('identified', false, 1);
    $uid = Users::create('promote@example.org', 'P', 'x');
    ok(Responses::submit($s, $uid, null, 'en', [$q => 'first']) !== null, 'answers as a basic user');
    same(true, Responses::hasResponded($s, $uid, null), 'recognised as a user');
    $m = Members::create('promote@example.org', false, null);
    $u = Users::findActiveById($uid);
    same($m, $u['member_id'], 'the same account is now a member');
    same(true, Responses::hasResponded($s, $uid, $m), 'after promotion still recognised (the user_id side of the check)');
    same(null, Responses::submit($s, $uid, $m, 'en', [$q => 'second']), 'the second answer is refused');
    same(1, Responses::count($s), 'one response stored');

    // the other direction: answered as a member (member_id stored), the same account is checked as a member
    [$s2, [$q2]] = survey_test_open('identified', false, 1);
    ok(Responses::submit($s2, $uid, $m, 'en', [$q2 => 'first']) !== null, 'answers as a member');
    same(true, Responses::hasResponded($s2, $uid, $m), 'recognised by member_id');
    same(null, Responses::submit($s2, $uid, $m, 'en', [$q2 => 'second']), 'refused');
    purge_test_clear();
});

test('Users::purgeUnusedBefore: only old, member-less users without any response', function (): void {
    purge_test_clear();
    [$s, [$q]] = survey_test_open('identified', false, 1);
    $old = purge_test_user('old@example.org', 3);
    $young = purge_test_user('young@example.org', 1 / 24);
    $member = purge_test_user('old-member@example.org', 30);
    Members::create('old-member@example.org', false, null);
    $answered = purge_test_user('old-answered@example.org', 400);
    Responses::submit($s, $answered, null, 'en', [$q => 'x']);
    db()->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())")
        ->execute([$old, str_repeat('c', 64), gmdate('Y-m-d H:i:s', time() + 3600)]);
    $stats = [];
    same(1, Users::purgeUnused($stats), 'exactly the old unused one is deleted');
    same([false, true, true, true], [purge_test_exists($old), purge_test_exists($young), purge_test_exists($member), purge_test_exists($answered)], 'younger, member and answered users stay');
    same([0, 0], [$stats['raced'], $stats['fallback']], 'no race, no fallback');
    same(0, (int) db()->query("SELECT COUNT(*) FROM password_resets WHERE user_id = $old")->fetchColumn(), 'its password resets went with it (CASCADE)');
    same(0, Users::purgeUnused(), 'nothing more to do');
    purge_test_clear();
});

test('Users::purgeUnusedBefore: the age boundary is two hours', function (): void {
    purge_test_clear();
    $just_over = purge_test_user('over@example.org', 2 / 24 + 60 / 86400);
    $just_under = purge_test_user('under@example.org', 2 / 24 - 60 / 86400);
    same(2, Users::UNUSED_HOURS, 'two hours');
    same(1, Users::purgeUnused(), 'one deleted');
    same([false, true], [purge_test_exists($just_over), purge_test_exists($just_under)], 'a minute over goes, a minute under stays');
    purge_test_clear();
    $exact = purge_test_user('exact@example.org', 0);
    $cut = db()->query("SELECT created_at FROM users WHERE id = $exact")->fetchColumn();
    same(0, Users::purgeUnusedBefore((string) $cut), 'created exactly at the cutoff: kept (strictly older only)');
    same(1, Users::purgeUnusedBefore(gmdate('Y-m-d H:i:s', strtotime((string) $cut . ' UTC') + 1)), 'one second older than the cutoff: deleted');
    purge_test_clear();
});

/** Run tests/purge-child.php (a second connection); the first line it prints is already read. */
function purge_child_start(string $cutoff): array
{
    $proc = proc_open([PHP_BINARY, __DIR__ . '/purge-child.php', $cutoff], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    ok(is_resource($proc), 'child process started');
    same("ready\n", fgets($pipes[1]), 'child is ready');
    return [$proc, $pipes];
}

/** Finish the child: its decoded JSON line. */
function purge_child_finish($proc, array $pipes): array
{
    fclose($pipes[0]);
    $line = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    $res = json_decode(trim($line), true);
    ok(is_array($res) && !isset($res['error']), 'the purge did not crash: ' . trim($line) . ' ' . trim($err));
    same(0, $code, 'exit code 0');
    return is_array($res) ? $res : [];
}

test('Users::purgeUnusedBefore: error 1451 on a delete (a response arrived after the check): fallback skips that row; other errors are rethrown', function (): void {
    purge_test_clear();
    $victim = purge_test_user('race-victim@example.org', 5);
    $victim2 = purge_test_user('race-victim2@example.org', 5);
    $other1 = purge_test_user('race-other1@example.org', 5);
    $other2 = purge_test_user('race-other2@example.org', 5);
    $cutoff = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
    // What happens at the foreign key is proven in the migration 0008 test: deleting a user that has
    // a response gives error 1451. InnoDB re-evaluates a DELETE's NOT EXISTS under the row lock, so
    // a second connection cannot slip a response past the check on a real server (the next test
    // shows that safe behaviour), and the window inside one statement cannot be hit from outside.
    // So the refusal is forced here: a scratch table with a RESTRICT foreign key to users holds a
    // row for each of the two victims. The purge's own conditions do not look at that table, just
    // as they would not see a response that arrives late, and the delete is refused with the same
    // error 1451. (A trigger would do too, but needs privileges that CI databases do not grant.)
    db()->exec('DROP TABLE IF EXISTS ss_test_ref');
    db()->exec('CREATE TABLE ss_test_ref (user_id INT UNSIGNED NOT NULL, CONSTRAINT fk_ss_test_ref FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT) ENGINE=InnoDB');
    db()->exec("INSERT INTO ss_test_ref (user_id) VALUES ($victim), ($victim2)");
    try {
        $stats = [];
        $deleted = Users::purgeUnusedBefore($cutoff, $stats);
        same(1, $stats['fallback'], 'the single statement was refused (1451): the row-by-row path ran');
        same(2, $stats['raced'], 'both refused rows were skipped and counted');
        same(2, $deleted, 'the other two unused users were deleted');
        same([true, true, false, false], [purge_test_exists($victim), purge_test_exists($victim2), purge_test_exists($other1), purge_test_exists($other2)], 'refused rows kept, the rest gone');

        // any other error is not swallowed: with the members table out of the way the purge's own
        // subquery fails (error 1146), and that must reach the caller
        db()->exec('RENAME TABLE members TO members_ss_away');
        try {
            throws(PDOException::class, fn () => Users::purgeUnusedBefore($cutoff), 'an error other than 1451 is rethrown');
        } finally {
            db()->exec('RENAME TABLE members_ss_away TO members');
        }
        same(true, purge_test_exists($victim), 'and nothing was deleted by it');
    } finally {
        db()->exec('DROP TABLE IF EXISTS ss_test_ref');
    }
    purge_test_clear();
});
test('Users::purgeUnusedBefore: a response still uncommitted on another connection while the purge runs (it waits, nothing breaks)', function (): void {
    purge_test_clear();
    [$s] = survey_test_open('identified', false, 1);
    $victim = purge_test_user('wait-victim@example.org', 5);
    $other = purge_test_user('wait-other@example.org', 5);
    db()->beginTransaction();
    db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, user_id, locale, status, created_at) VALUES (?, NULL, NULL, ?, 'en', 'submitted', ?)")
        ->execute([$s, $victim, gmdate('Y-m-d')]);
    [$proc, $pipes] = purge_child_start(gmdate('Y-m-d H:i:s', time() - 2 * 86400));
    usleep(1500000); // the purge is waiting for the victim row now
    db()->commit();
    $res = purge_child_finish($proc, $pipes);
    same([true, false], [purge_test_exists($victim), purge_test_exists($other)], 'victim kept, the other one deleted');
    same(1, (int) ($res['deleted'] ?? -1), 'one row deleted');
    same(1, (int) db()->query("SELECT COUNT(*) FROM responses WHERE user_id = $victim")->fetchColumn(), 'the response is intact');
    purge_test_clear();
});

test('purging unused users: the CLI tool and the opportunistic trigger', function (): void {
    purge_test_clear();
    $old = purge_test_user('cli-old@example.org', 4);
    $young = purge_test_user('cli-young@example.org', 0.5 / 24);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(SS_ROOT . '/tools/purge-users.php') . ' 2>&1');
    same("1 unused user(s) deleted.\n", $out, 'the tool reports the count');
    same([false, true], [purge_test_exists($old), purge_test_exists($young)], 'and deleted the old one only');
    $old2 = purge_test_user('trig-old@example.org', 4);
    for ($i = 0; $i < 2000 && purge_test_exists($old2); $i++) {
        maybe_purge_users();
    }
    same(false, purge_test_exists($old2), 'maybe_purge_users() cleans up after a number of calls');
    same(true, purge_test_exists($young), 'and still spares the young one');
    purge_test_clear();
});

test('Surveys::search: by title (any language) or slug, wildcards literal, a limit with the full total', function (): void {
    purge_test_clear();
    $owner = survey_test_owner('search-owner@example.org');
    $a = Surveys::create('en', 'Quarterly satisfaction', 'anonymous', true, $owner);
    $b = Surveys::create('en', '100% done_right', 'anonymous', true, $owner);
    Surveys::saveTranslation($a, 'de', 'Vierteljährliche Zufriedenheit', null);
    $slugA = (string) Surveys::find($a)['slug'];
    $ids = static fn (array $r): array => array_map(static fn (array $s): int => (int) $s['id'], $r['items']);
    same([$a], $ids(Surveys::search('satisfaction')), 'found by title');
    same([$a], $ids(Surveys::search('QUARTERLY')), 'case-insensitive');
    same([$a], $ids(Surveys::search('vierteljährliche')), 'found by a translated title');
    same([$a], $ids(Surveys::search(strtoupper($slugA))), 'found by slug, whatever the case typed');
    same([$b], $ids(Surveys::search('100%')), '% is literal');
    same([$b], $ids(Surveys::search('done_right')), '_ is literal');
    same([], $ids(Surveys::search('done_r_ght')), '_ is not "any character"');
    same(['total' => 0, 'items' => []], Surveys::search('   '), 'blank: nothing');
    same([], $ids(Surveys::search('zufriedenheit ä')), 'a term with non-ASCII characters does not fail on the ASCII slug column (and finds nothing here)');
    same(['total' => 0, 'items' => []], Surveys::search('no such survey'), 'no match');
    for ($i = 1; $i <= 5; $i++) {
        Surveys::create('en', 'Bulk survey ' . $i, 'anonymous', true, $owner);
    }
    $r = Surveys::search('bulk survey', 3);
    same([5, 3], [$r['total'], count($r['items'])], 'total counts all, items are limited');
    ok($r['items'][0]['title'] === 'Bulk survey 5', 'newest first, with the default-language title');
    purge_test_clear();
});

/* ------------------------------------- survey pages, question types and options (migration 0009) */

test('migration 0009: the new tables exist, the site pages are untouched, the type check and NOT NULL hold', function (): void {
    $tables = db()->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('survey_pages', 'survey_page_translations', 'question_options', 'option_translations', 'answer_options')")->fetchAll(PDO::FETCH_COLUMN);
    same(['answer_options', 'option_translations', 'question_options', 'survey_page_translations', 'survey_pages'], array_values(array_map('strtolower', (function (array $t): array { sort($t); return $t; })($tables))), 'the five tables');
    $siteColumn = db()->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'page_translations' AND column_name = 'page_key'")->fetchColumn();
    same(1, (int) $siteColumn, "the site's own page_translations table (page_key) is still what it was");

    [$sid] = survey_test_open('anonymous', false, 0);
    $page = SurveyPages::firstId($sid);
    foreach (Questions::TYPES as $type) {
        $id = Questions::create($sid, 1, false, $type, $page);
        same($type, Questions::find($id, $sid)['type'], 'type accepted: ' . $type);
    }
    throws(InvalidArgumentException::class, fn () => Questions::create($sid, 1, false, 'choice'), 'the repository refuses an unknown type');
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, ?, 1, 'checkbox', 0, NOW(), NOW())")
        ->execute([$sid, $page]), 'and so does the CHECK constraint');
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, position, type, required, created_at, updated_at) VALUES (?, 1, 'text', 0, NOW(), NOW())")
        ->execute([$sid]), 'questions.page_id is NOT NULL');
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, 999999, 1, 'text', 0, NOW(), NOW())")
        ->execute([$sid]), 'and a foreign key');
    Surveys::deleteWithoutResponses($sid);
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_pages WHERE survey_id = ' . $sid)->fetchColumn(), 'deleting a survey takes its pages and questions with it');
});

test('migration 0009: the backfill gives every survey a page and every question its survey\'s first page; running the file again changes nothing', function (): void {
    $owner = survey_test_owner();
    [$sid, [$q1, $q2]] = survey_test_open('anonymous', false, 2);
    $empty = Surveys::create('en', 'No questions', 'anonymous', false, $owner);
    $now = db_now();
    // a survey as it was before 0009: no page, questions without one
    db()->prepare("INSERT INTO surveys (slug, default_locale, status, answer_mode, is_public, created_by, created_at, updated_at) VALUES ('legacy-0009', 'en', 'draft', 'anonymous', 0, ?, ?, ?)")->execute([$owner, $now, $now]);
    $legacy = (int) db()->lastInsertId();
    db()->exec('ALTER TABLE questions MODIFY page_id INT UNSIGNED NULL');
    $insert = db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, NULL, ?, 'text', 0, ?, ?)");
    $insert->execute([$legacy, 2, $now, $now]);
    $insert->execute([$legacy, 1, $now, $now]);
    // ... and a response that was recorded back then (like the ones on the dev database): one answer per question
    $legacyQuestions = array_map('intval', db()->query('SELECT id FROM questions WHERE survey_id = ' . $legacy . ' ORDER BY position')->fetchAll(PDO::FETCH_COLUMN));
    db()->prepare("INSERT INTO responses (survey_id, anon_id, member_id, user_id, locale, status, created_at) VALUES (?, ?, NULL, NULL, 'en', 'submitted', '2026-12-08')")->execute([$legacy, str_repeat('e', 32)]);
    $legacyResponse = (int) db()->lastInsertId();
    $recorded = db()->prepare('INSERT INTO answers (response_id, question_id, value) VALUES (?, ?, ?)');
    $recorded->execute([$legacyResponse, $legacyQuestions[0], 'TEST']);
    $recorded->execute([$legacyResponse, $legacyQuestions[1], "two lines\nof text"]);
    $recordedBefore = Responses::find($legacyResponse);
    same([$legacyQuestions[0] => 'TEST', $legacyQuestions[1] => "two lines\nof text"], $recordedBefore['answers'], 'the response as it was recorded');
    $before = (int) db()->query('SELECT COUNT(*) FROM survey_pages')->fetchColumn();
    $pagesOfFirst = SurveyPages::listForSurvey($sid);

    $run = static function (): void {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(SS_ROOT . '/src/migrations/0009_survey_pages_and_question_types.sql'));
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                migration_exec(db(), '0009-test', $statement);
            }
        }
    };
    $run();
    db_rerun_migration('0013_line_type_dropdown_import_keys.sql'); // 0009 sets the question type check as it was then
    same($recordedBefore, Responses::find($legacyResponse), 'the recorded response reads back exactly as before the migration (answers, locale, status, date, identity)');
    $legacyPages = SurveyPages::listForSurvey($legacy);
    same(1, count($legacyPages), 'the legacy survey got exactly one page');
    same(1, $legacyPages[0]['position'], 'at position 1');
    same(2, $legacyPages[0]['question_count'], 'with both questions');
    $onPage = db()->prepare('SELECT COUNT(*) FROM questions WHERE survey_id = ? AND page_id = ?');
    $onPage->execute([$legacy, $legacyPages[0]['id']]);
    same(2, (int) $onPage->fetchColumn(), 'their page_id is that page');
    same($before + 1, (int) db()->query('SELECT COUNT(*) FROM survey_pages')->fetchColumn(), 'only the legacy survey got a page: the others already had one');
    same($pagesOfFirst, SurveyPages::listForSurvey($sid), 'a survey with pages is untouched');
    same(1, count(SurveyPages::listForSurvey($empty)), 'a survey without questions has its one page');
    throws(PDOException::class, fn () => db()->prepare("INSERT INTO questions (survey_id, page_id, position, type, required, created_at, updated_at) VALUES (?, NULL, 1, 'text', 0, NOW(), NOW())")->execute([$sid]), 'page_id is NOT NULL again');
    $nullable = db()->query("SELECT is_nullable FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'questions' AND column_name = 'page_id'")->fetchColumn();
    same('NO', strtoupper((string) $nullable), 'in the column definition too');
    $answerPages = db()->query('SELECT DISTINCT q.page_id FROM answers a JOIN questions q ON q.id = a.question_id WHERE a.response_id = ' . $legacyResponse)->fetchAll(PDO::FETCH_COLUMN);
    same([$legacyPages[0]['id']], array_map('intval', $answerPages), 'each answer still belongs to its question, and the question to the backfilled page');
    same(1, Responses::count($legacy), 'the survey still has its response');
    same(false, Questions::delete($legacyQuestions[0], $legacy), 'an answered question is still protected');
    $run();
    db_rerun_migration('0013_line_type_dropdown_import_keys.sql');
    same($recordedBefore, Responses::find($legacyResponse), 'and after a second run');
    same($before + 1, (int) db()->query('SELECT COUNT(*) FROM survey_pages')->fetchColumn(), 'a second run adds no page');
    $questionPage = db()->prepare('SELECT page_id FROM questions WHERE id = ?');
    $questionPage->execute([$q1]);
    same(SurveyPages::firstId($sid), (int) $questionPage->fetchColumn(), 'and moves no question');
    db()->exec('DELETE FROM responses WHERE survey_id = ' . $legacy);
    Surveys::deleteWithoutResponses($legacy);
    Surveys::deleteWithoutResponses($sid);
    Surveys::deleteWithoutResponses($empty);
});

test('SurveyPages: order, titles per locale, positions, and what cannot be deleted', function (): void {
    $owner = survey_test_owner();
    $sid = Surveys::create('en', 'Pages', 'anonymous', false, $owner);
    $other = Surveys::create('en', 'Other', 'anonymous', false, $owner);
    $p1 = SurveyPages::firstId($sid);
    same(1, count(SurveyPages::listForSurvey($sid)), 'a new survey has one page');
    same($p1, SurveyPages::firstId($sid), 'firstId is stable');
    $p2 = SurveyPages::create($sid, 5);
    $p3 = SurveyPages::create($sid, 2, 'imported-a');
    same([$p1, $p3, $p2], array_column(SurveyPages::listForSurvey($sid), 'id'), 'ordered by position');
    same('imported-a', SurveyPages::find($p3, $sid)['import_key'], 'the import key');
    throws(PDOException::class, fn () => SurveyPages::create($sid, 3, 'imported-a'), 'an import key is unique per survey');
    SurveyPages::create($other, 3, 'imported-a');
    SurveyPages::create($sid, 4);
    SurveyPages::create($sid, 4);
    same(6, SurveyPages::nextPosition($sid), 'the next position');
    same(null, SurveyPages::find($p3, $other), 'a page of another survey is not found');

    SurveyPages::saveTranslation($p2, 'de', 'Zweite Seite', "Einleitung\nzweite Zeile");
    SurveyPages::saveTranslation($p2, 'en', 'Second page', null);
    SurveyPages::saveTranslation($p2, 'en', 'Second page!', '');
    $page = SurveyPages::find($p2, $sid);
    same(['de' => 'Zweite Seite', 'en' => 'Second page!'], $page['titles'], 'titles per locale, upsert replaces');
    same(['de' => "Einleitung\nzweite Zeile"], $page['intros'], 'an empty intro is no intro');
    SurveyPages::deleteTranslation($p2, 'de');
    same(['en' => 'Second page!'], SurveyPages::find($p2, $sid)['titles'], 'a translation can be removed');

    // the order of the pages is only changed through SurveyPages::apply() (there is no setPosition: it skipped the rules' order check)
    db()->prepare('UPDATE survey_pages SET position = 0 WHERE id = ?')->execute([$p2]);
    same($p2, SurveyPages::listForSurvey($sid)[0]['id'], 'pages come in order of their position');
    db()->prepare('UPDATE survey_pages SET position = 5 WHERE id = ?')->execute([$p2]);
    same(2, SurveyPages::find($p3, $sid)['position'], 'the other pages keep theirs');

    // questions sit on pages; the order is page first, then position
    $qa = Questions::create($sid, 9, false, 'text', $p1);
    $qb = Questions::create($sid, 1, false, 'text', $p2);
    $qc = Questions::create($sid, 1, true, 'email', $p1);
    same([$qc, $qa, $qb], array_column(Questions::listForSurvey($sid), 'id'), 'questions: page order, then position');
    same([$qb], array_column(Questions::listForSurvey($sid, $p2), 'id'), 'one page only');
    same([$p1, $p1, $p2], array_column(Questions::listForSurvey($sid), 'page_id'), 'each knows its page');
    same(10, Questions::nextPosition($sid, $p1), 'the next position is per page');
    same(2, Questions::nextPosition($sid, $p2), 'also on the other page');
    same(1, Questions::nextPosition($sid, $p3), 'and on an empty one');
    throws(InvalidArgumentException::class, fn () => Questions::create($sid, 1, false, 'text', SurveyPages::firstId($other)), 'a question cannot go on a page of another survey');
    same(2, SurveyPages::find($p1, $sid)['question_count'], 'the question count of a page');

    same(false, SurveyPages::delete($p2, $sid), 'a page with questions cannot be deleted');
    same(false, SurveyPages::delete($p3, $other), 'neither can a page of another survey');
    same(true, SurveyPages::delete($p3, $sid), 'an empty page can');
    Questions::delete($qb, $sid);
    same(null, SurveyPages::find($p2, $sid), 'a page whose last question is deleted goes with it (Questions::delete drops empty pages)');
    same(false, SurveyPages::delete($p2, $sid), 'and deleting it again finds nothing');
    // the last page of a survey stays
    $solo = Surveys::create('en', 'Solo', 'anonymous', false, $owner);
    same(false, SurveyPages::delete(SurveyPages::firstId($solo), $solo), 'the last page of a survey cannot be deleted');
    same(1, count(SurveyPages::listForSurvey($solo)), 'it is still there');
    foreach ([$sid, $other, $solo] as $s) {
        Surveys::deleteWithoutResponses($s);
    }
});

test('QuestionOptions: keys, labels per locale, order; options only for choice questions', function (): void {
    [$sid] = survey_test_open('anonymous', false, 0);
    $text = Questions::create($sid, 1, false, 'text');
    $single = Questions::create($sid, 2, false, 'single_choice');
    $multi = Questions::create($sid, 3, false, 'multiselect');
    same(null, QuestionOptions::add($text, 'yes', 1), 'a text question has no options');
    same(null, QuestionOptions::add(999999, 'yes', 1), 'nor does a question that does not exist');
    foreach (['Yes', 'yes please', '-yes', '_yes', '', 'ja!', 'ü', str_repeat('a', 41)] as $bad) {
        same(null, QuestionOptions::add($single, $bad, 1), 'key refused: ' . json_encode($bad));
    }
    $yes = QuestionOptions::add($single, 'yes', 2);
    $no = QuestionOptions::add($single, 'no', 1);
    ok($yes !== null && $no !== null, 'valid keys');
    ok(QuestionOptions::add($single, str_repeat('a', 40), 3) !== null, 'forty characters are fine');
    ok(QuestionOptions::add($single, 'a-b_c9', 4) !== null, 'letters, digits, - and _');
    same(null, QuestionOptions::add($single, 'yes', 9), 'a key is unique per question');
    ok(QuestionOptions::add($multi, 'yes', 1) !== null, 'but another question may use it');
    same(['no', 'yes', str_repeat('a', 40), 'a-b_c9'], array_column(QuestionOptions::listForQuestion($single), 'key'), 'in order of position');

    QuestionOptions::saveLabel($yes, 'en', 'Yes');
    QuestionOptions::saveLabel($yes, 'de', 'Ja');
    QuestionOptions::saveLabel($yes, 'en', 'Yes!');
    $listed = QuestionOptions::listForQuestion($single);
    same(['de' => 'Ja', 'en' => 'Yes!'], $listed[1]['labels'], 'labels per locale, upsert replaces');
    QuestionOptions::deleteLabel($yes, 'de');
    same(['en' => 'Yes!'], QuestionOptions::listForQuestion($single)[1]['labels'], 'a label can be removed');
    same(true, QuestionOptions::setPosition($yes, $single, 0), 'move an option');
    same($yes, QuestionOptions::listForQuestion($single)[0]['id'], 'and it is first');
    same(false, QuestionOptions::setPosition($yes, $multi, 1), 'an option of another question cannot be moved');
    same(5, QuestionOptions::nextPosition($single), 'the next position');
    $all = QuestionOptions::listForSurvey($sid);
    same([$single, $multi], array_keys($all), 'options of a whole survey: by question');
    same(array_column($all[$single], 'key'), array_column(Questions::find($single, $sid)['options'], 'key'), 'and Questions::find carries them');
    same([], Questions::find($text, $sid)['options'], 'a text question has none');

    same('yes-please', QuestionOptions::keyFromLabel($single, 'Yes, please!'), 'a key from a label');
    QuestionOptions::add($single, 'yes-please', 9);
    same('yes-please-2', QuestionOptions::keyFromLabel($single, 'Yes, please!'), 'a number is added while the key is taken');
    same('option', QuestionOptions::keyFromLabel($single, '!!!'), 'nothing usable left');
    same('option', QuestionOptions::keyFromLabel($single, ''), 'empty');
    ok(preg_match(QuestionOptions::KEY_PATTERN, QuestionOptions::keyFromLabel($single, str_repeat('Long label ', 20))) === 1, 'a long label still gives a valid key');
    foreach (['Ünïcode Täst', '日本語', "Tab\tand\nnewline", '---'] as $label) {
        ok(preg_match(QuestionOptions::KEY_PATTERN, QuestionOptions::keyFromLabel($single, $label)) === 1, 'always a valid key: ' . json_encode($label));
    }

    same(true, QuestionOptions::delete($no, $single), 'an option nobody chose can be deleted');
    same(false, QuestionOptions::delete($yes, $multi), 'not through another question');
    same(['yes'], array_column(QuestionOptions::listForQuestion($multi), 'key'), 'and it is still there');
    Surveys::deleteWithoutResponses($sid);
    same(0, (int) db()->query('SELECT COUNT(*) FROM question_options WHERE question_id IN (' . $single . ',' . $multi . ')')->fetchColumn(), 'deleting the survey takes the options along');
    same(0, (int) db()->query("SELECT COUNT(*) FROM option_translations WHERE label = 'Yes!'")->fetchColumn(), 'and their labels');
});

test('Responses::submit: single and multiple choices are stored as keys, mirrored in answer_options, and a chosen option cannot be deleted', function (): void {
    [$sid] = survey_test_open('anonymous', false, 0);
    $text = Questions::create($sid, 1, false, 'text');
    $single = Questions::create($sid, 2, false, 'single_choice');
    $multi = Questions::create($sid, 3, false, 'multiselect');
    $opt = [];
    foreach (['a', 'b', 'c', 'd'] as $i => $key) {
        $opt['s' . $key] = QuestionOptions::add($single, $key, $i + 1);
        $opt['m' . $key] = QuestionOptions::add($multi, $key, $i + 1);
    }
    $r = Responses::submit($sid, null, null, 'en', [$text => 'hello', $single => 'b', $multi => ['c', 'a']]);
    ok($r !== null, 'stored');
    $response = Responses::find($r);
    same([$text => 'hello', $single => 'b', $multi => '["c","a"]'], $response['answers'], 'a key, and a JSON array of keys');
    same(['["c","a"]'], [json_encode(json_decode($response['answers'][$multi]))], 'valid JSON');
    $chosen = db()->prepare('SELECT ao.option_id FROM answer_options ao JOIN answers a ON a.id = ao.answer_id WHERE a.response_id = ? ORDER BY ao.option_id');
    $chosen->execute([$r]);
    $expected = [$opt['sb'], $opt['ma'], $opt['mc']];
    sort($expected);
    same($expected, array_map('intval', $chosen->fetchAll(PDO::FETCH_COLUMN)), 'one answer_options row per chosen option');
    same(1, (int) db()->query('SELECT COUNT(*) FROM answers WHERE response_id = ' . $r . ' AND question_id = ' . $multi)->fetchColumn(), 'still one answers row per question');
    throws(PDOException::class, fn () => db()->prepare('INSERT INTO answers (response_id, question_id, value) VALUES (?, ?, ?)')->execute([$r, $multi, '["d"]']), 'UNIQUE (response_id, question_id) is intact');

    // what is not an option of the question is not stored at all
    $r2 = Responses::submit($sid, null, null, 'en', [$single => 'zzz', $multi => ['a', 'zzz'], $text => 'x']);
    same([$text => 'x'], Responses::find($r2)['answers'], 'an unknown key: the answer is dropped, the rest is kept');
    $r3 = Responses::submit($sid, null, null, 'en', [$single => ['a'], $multi => 'a', $text => ['x']]);
    same([], Responses::find($r3)['answers'], 'wrong shapes are not stored');
    $r4 = Responses::submit($sid, null, null, 'en', [$multi => [], $single => '']);
    same([], Responses::find($r4)['answers'], 'nothing chosen: no answer');
    $mine = Questions::create(Surveys::create('en', 'Another', 'anonymous', false, survey_test_owner()), 1, false, 'single_choice');
    $r5 = Responses::submit($sid, null, null, 'en', [$mine => 'a']);
    same([], Responses::find($r5)['answers'], 'a question of another survey is ignored');

    // a chosen option is protected, by the foreign key and by the repository
    same(false, QuestionOptions::delete($opt['sb'], $single), 'chosen: the repository refuses');
    same(false, QuestionOptions::delete($opt['ma'], $multi), 'also in a multiselect');
    throws(PDOException::class, fn () => db()->exec('DELETE FROM question_options WHERE id = ' . $opt['mc']), 'and the foreign key itself is RESTRICT');
    same(true, QuestionOptions::delete($opt['sd'], $single), 'an option nobody chose can go');
    same(2, QuestionOptions::listForQuestion($multi)[0]['answer_count'] + QuestionOptions::listForQuestion($multi)[2]['answer_count'], 'the answer count of an option');
    same(false, Questions::delete($single, $sid), 'a question with answers still cannot be deleted');
    // removing the response frees the options
    db()->exec('DELETE FROM responses WHERE id = ' . $r);
    same(0, (int) db()->query('SELECT COUNT(*) FROM answer_options')->fetchColumn(), 'the choices go with the response');
    same(true, QuestionOptions::delete($opt['sb'], $single), 'and then the option can be deleted');
    db()->exec('DELETE FROM responses');
    Surveys::deleteWithoutResponses($sid);
});

test('answered questions are locked: prompt, required flag and option labels (all languages); position, new options and page texts stay free', function (): void {
    [$sid] = survey_test_open('anonymous', false, 0);
    $page = SurveyPages::firstId($sid);
    $free = Questions::create($sid, 1, false, 'single_choice');   // never answered
    $locked = Questions::create($sid, 2, true, 'single_choice');   // gets an answer below
    $text = Questions::create($sid, 3, false, 'text');             // answered, a text question
    $setup = static function (int $q): array {
        $ids = [QuestionOptions::add($q, 'a', 1), QuestionOptions::add($q, 'b', 2)];
        Questions::savePrompt($q, 'en', 'Prompt');
        QuestionOptions::saveLabel($ids[0], 'en', 'Alpha');
        QuestionOptions::saveLabel($ids[1], 'en', 'Beta');
        return $ids;
    };
    $oFree = $setup($free);
    $oLocked = $setup($locked);
    Questions::savePrompt($text, 'en', 'Free text');
    Surveys::setStatus($sid, 'open');
    same(false, Questions::hasAnswers($locked), 'no answer yet');

    // unanswered: everything is editable
    Questions::savePrompt($free, 'en', 'Changed');
    Questions::savePrompt($free, 'de', 'Neu');
    Questions::deletePrompt($free, 'de');
    same(true, Questions::update($free, $sid, 5, true), 'required can change');
    QuestionOptions::saveLabel($oFree[0], 'en', 'Alpha 2');
    QuestionOptions::saveLabel($oFree[0], 'de', 'Alpha de');
    QuestionOptions::deleteLabel($oFree[0], 'de');
    same(['en' => 'Alpha 2'], QuestionOptions::listForQuestion($free)[0]['labels'], 'unanswered: labels edit freely');
    same(['en' => 'Changed'], Questions::find($free, $sid)['prompts'], 'and so do prompts');

    $r = Responses::submit($sid, null, null, 'en', [$locked => 'a', $text => 'hi']);
    ok($r !== null, 'a response is recorded');
    same(true, Questions::hasAnswers($locked), 'now the question has answers');
    same(false, Questions::hasAnswers($free), 'the other one still has none');
    $snapshot = fn (): array => [Questions::find($locked, $sid), QuestionOptions::listForQuestion($locked), Questions::find($text, $sid)];
    $before = $snapshot();

    // answered: every change is refused and nothing changes
    throws(AnswersLockedException::class, fn () => Questions::savePrompt($locked, 'en', 'Different'), 'prompt change refused');
    throws(AnswersLockedException::class, fn () => Questions::savePrompt($locked, 'de', 'Neu'), 'a prompt in a new language refused too (lock everything)');
    throws(AnswersLockedException::class, fn () => Questions::deletePrompt($locked, 'en'), 'deleting the prompt refused');
    throws(AnswersLockedException::class, fn () => Questions::update($locked, $sid, 2, false), 'changing required refused');
    throws(AnswersLockedException::class, fn () => Questions::savePrompt($text, 'en', 'Other'), 'a text question is locked as well');
    throws(AnswersLockedException::class, fn () => QuestionOptions::saveLabel($oLocked[1], 'en', 'Beta 2'), 'label change refused (an option nobody chose, too: all labels lock)');
    throws(AnswersLockedException::class, fn () => QuestionOptions::saveLabel($oLocked[0], 'en', 'Alpha 2'), 'label change of the chosen option refused');
    throws(AnswersLockedException::class, fn () => QuestionOptions::saveLabel($oLocked[0], 'de', 'Alpha de'), 'a label in a new language refused');
    throws(AnswersLockedException::class, fn () => QuestionOptions::deleteLabel($oLocked[1], 'en'), 'deleting a label refused');
    same($before, $snapshot(), 'nothing changed');
    same(false, db()->inTransaction(), 'no transaction is left open');

    // writing what is stored is not a change; required stays as it is
    Questions::savePrompt($locked, 'en', 'Prompt');
    Questions::deletePrompt($locked, 'de');
    QuestionOptions::saveLabel($oLocked[0], 'en', 'Alpha');
    QuestionOptions::deleteLabel($oLocked[0], 'de');
    same(true, Questions::update($locked, $sid, 2, true), 'the same required flag is accepted');
    same($before, $snapshot(), 'idempotent writes change nothing');

    // what stays free
    same(true, Questions::update($locked, $sid, 9, true), 'the position of an answered question can change');
    same(9, Questions::find($locked, $sid)['position'], 'and it did');
    same(true, QuestionOptions::setPosition($oLocked[0], $locked, 7), 'so can the position of an option');
    $new = QuestionOptions::add($locked, 'c', 3);
    ok($new !== null, 'a new option can be added to an answered question');
    QuestionOptions::saveLabel($new, 'en', 'Gamma');
    same('Gamma', array_column(QuestionOptions::listForQuestion($locked), 'labels', 'id')[$new]['en'] ?? null, 'and gets its first label');
    throws(AnswersLockedException::class, fn () => QuestionOptions::saveLabel($new, 'en', 'Gamma 2'), 'afterwards its label is locked like the others');
    SurveyPages::saveTranslation($page, 'en', 'Page title', 'Intro');
    SurveyPages::saveTranslation($page, 'en', 'Page title 2', null);
    same('Page title 2', SurveyPages::listForSurvey($sid)[0]['titles']['en'], 'page title and intro stay editable');
    same(false, db()->inTransaction(), 'still no open transaction');

    // inside the caller's transaction the guard uses it (no commit of its own, rollback undoes the write)
    db()->beginTransaction();
    Questions::savePrompt($free, 'en', 'In a transaction');
    db()->rollBack();
    same('Changed', Questions::find($free, $sid)['prompts']['en'], 'a rolled-back edit leaves no trace');

    db()->exec('DELETE FROM responses');
    Questions::savePrompt($locked, 'en', 'Different');
    same('Different', Questions::find($locked, $sid)['prompts']['en'], 'without answers the question is editable again');
    Surveys::deleteWithoutResponses($sid);
});

test('the lock guard holds the survey row, as Responses::submit does (no answer can slip in between check and write)', function (): void {
    [$sid, [$q]] = survey_test_open('anonymous', false, 1);
    db()->beginTransaction();
    Questions::savePrompt($q, 'en', 'Edited inside a transaction'); // takes the survey row lock and keeps it until the commit
    $run = function () use ($sid): array {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/lock-child.php', (string) $sid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        ok(is_resource($proc), 'child process started');
        fclose($pipes[0]);
        $line = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $res = json_decode(trim($line), true);
        ok(is_array($res), 'the child answered: ' . trim($line));
        return is_array($res) ? $res : [];
    };
    same(true, $run()['locked_out'] ?? null, 'a second connection cannot lock the survey while a guarded edit is open');
    db()->commit();
    same(false, $run()['locked_out'] ?? null, 'after the commit it can');
    Surveys::deleteWithoutResponses($sid);
});

/** The structure of a survey as plain data: pages in order, each with its question ids. */
function layout_of(int $surveyId): array
{
    return array_column(SurveyPages::layout($surveyId), 'questions');
}

test('page breaks and moving: insertBreakAfter, removeBreak, moveTo/moveBy keep one continuous order, and never touch what an answer means', function (): void {
    [$sid, $a] = survey_test_open('anonymous', false, 6);
    Questions::update($a[2], $sid, 3, true);
    ok(Responses::submit($sid, null, null, 'en', [$a[1] => 'x', $a[4] => 'y', $a[2] => 'z']) !== null, 'answers to questions 2, 3 and 5');
    $meaning = static function () use ($sid): string {
        $rows = array_map(static fn (array $q): array => [$q['id'], $q['prompts'], $q['required'], $q['answer_count'], $q['type']], Questions::listForSurvey($sid));
        usort($rows, static fn (array $x, array $y): int => $x[0] <=> $y[0]);
        return json_encode($rows);
    };
    $before = $meaning();
    same([$a], layout_of($sid), 'one page, all questions in order');

    // insert
    $p2 = SurveyPages::insertBreakAfter($sid, $a[1]);
    ok($p2 !== null, 'a break after the second question');
    same([[$a[0], $a[1]], [$a[2], $a[3], $a[4], $a[5]]], layout_of($sid), 'the rest of the page moved to a new page');
    same(null, SurveyPages::insertBreakAfter($sid, $a[1]), 'not again at the same place (it is the last of its page now)');
    same(null, SurveyPages::insertBreakAfter($sid, $a[5]), 'nor after the very last question');
    same(null, SurveyPages::insertBreakAfter($sid, 999999), 'nor after a question that does not exist');
    same(null, SurveyPages::insertBreakAfter($sid, (int) db()->query('SELECT MIN(id) FROM questions WHERE survey_id <> ' . $sid)->fetchColumn()), 'nor after one of another survey');
    $p3 = SurveyPages::insertBreakAfter($sid, $a[3]);
    same([[$a[0], $a[1]], [$a[2], $a[3]], [$a[4], $a[5]]], layout_of($sid), 'a second break');
    SurveyPages::saveTranslation($p2, 'en', 'Middle', 'Intro');
    SurveyPages::saveTranslation($p3, 'en', 'End', null);
    same(['en' => 'Middle'], SurveyPages::find($p2, $sid)['titles'], 'the new pages can be named');

    // the numbers are kept tidy: pages 1..n, questions 1..n on their page
    $tidy = static function () use ($sid): bool {
        $pages = db()->query('SELECT position FROM survey_pages WHERE survey_id = ' . $sid . ' ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN);
        $ok = array_map('intval', $pages) === range(1, count($pages));
        foreach (SurveyPages::layout($sid) as $page) {
            $pos = db()->query('SELECT position FROM questions WHERE page_id = ' . $page['id'] . ' ORDER BY position, id')->fetchAll(PDO::FETCH_COLUMN);
            $ok = $ok && array_map('intval', $pos) === ($page['questions'] === [] ? [] : range(1, count($page['questions'])));
        }
        return $ok;
    };
    ok($tidy(), 'page numbers 1..n and question numbers 1..n per page');

    // remove
    same(false, SurveyPages::removeBreak($sid, SurveyPages::firstId($sid)), 'the first page has no break to remove');
    same(false, SurveyPages::removeBreak($sid, 999999), 'nor does a page that does not exist');
    same(true, SurveyPages::removeBreak($sid, $p3), 'the last page\'s break can be removed');
    same([[$a[0], $a[1]], [$a[2], $a[3], $a[4], $a[5]]], layout_of($sid), 'its questions joined the page above, in order');
    same(null, SurveyPages::find($p3, $sid), 'its page is gone, with its title');
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_page_translations WHERE page_id = ' . $p3)->fetchColumn(), 'and its texts');
    ok($tidy(), 'still tidy');

    // move
    same(true, Questions::moveTo($sid, $a[5], 1), 'to the top');
    same([[$a[5], $a[0], $a[1]], [$a[2], $a[3], $a[4]]], layout_of($sid), 'it joined the first page');
    same(true, Questions::moveBy($sid, $a[2], -1), 'up over the break');
    same([[$a[5], $a[0], $a[2], $a[1]], [$a[3], $a[4]]], layout_of($sid), 'the question passed one question, the break stayed where it was');
    same(true, Questions::moveBy($sid, $a[3], 1), 'down');
    same([[$a[5], $a[0], $a[2], $a[1]], [$a[4], $a[3]]], layout_of($sid), 'within its page');
    // exactly at a page break: the question joins the page of the question in front of it
    same(true, Questions::moveTo($sid, $a[3], 5), 'to the place right behind the last question of page one');
    same([[$a[5], $a[0], $a[2], $a[1], $a[3]], [$a[4]]], layout_of($sid), 'it joined page one, the page of the question in front of it');
    same(true, Questions::moveTo($sid, $a[3], 6), 'and to the very end');
    same([[$a[5], $a[0], $a[2], $a[1]], [$a[4], $a[3]]], layout_of($sid), 'it joined page two');
    same(true, Questions::moveTo($sid, $a[3], 99), 'a place past the end is the end');
    same(true, Questions::moveTo($sid, $a[3], 6), 'the same place again is fine');
    same(true, Questions::moveBy($sid, $a[5], -1), 'up from the first place is a no-op');
    same(false, Questions::moveTo($sid, 999999, 1), 'an unknown question');
    ok($tidy(), 'still tidy after moving');
    same($before, $meaning(), 'inserting, removing and moving changed no wording, required flag, answer count or type');
    same(3, (int) db()->query('SELECT COUNT(*) FROM answers a JOIN questions q ON q.id = a.question_id WHERE q.survey_id = ' . $sid)->fetchColumn(), 'and the answers are all there');

    // apply() never deletes a page that still has questions (that would cascade): it refuses
    $layout = SurveyPages::layout($sid);
    $refusal = null;
    try {
        SurveyPages::locked($sid, fn () => SurveyPages::apply($sid, [$layout[0]]));
    } catch (Throwable $e) {
        $refusal = $e;
    }
    ok($refusal instanceof RuntimeException && !$refusal instanceof PDOException && str_contains($refusal->getMessage(), 'still has questions'), 'a layout without a page that has questions is refused by apply() itself, not by a foreign key');
    same(2, count(SurveyPages::layout($sid)), 'and nothing was deleted');
    same(6, Questions::count($sid), 'no question went with it');

    // a page that loses its last question goes with it (but never the only page)
    same(true, Questions::moveTo($sid, $a[4], 1), 'one more question out of page two');
    same(true, Questions::moveTo($sid, $a[3], 1), 'and the last one');
    same([[$a[3], $a[4], $a[5], $a[0], $a[2], $a[1]]], layout_of($sid), 'one page is left');
    same(1, count(SurveyPages::listForSurvey($sid)), 'the empty page was dropped');
    same(true, Questions::delete($a[0], $sid), 'an unanswered question can be deleted');
    same(false, Questions::delete($a[1], $sid), 'an answered one cannot');
    SurveyPages::insertBreakAfter($sid, $a[3]);
    same(2, count(SurveyPages::listForSurvey($sid)), 'a page again');
    foreach (layout_of($sid)[1] as $q) {
        Questions::delete($q, $sid);
    }
    same([$a[4], $a[2], $a[1]], layout_of($sid)[1], 'of the second page only the unanswered question went; the answered ones keep their page');
    same(2, count(SurveyPages::listForSurvey($sid)), 'so the page stays');
    db()->exec('DELETE FROM responses');
    foreach (array_merge(...layout_of($sid)) as $q) {
        Questions::delete($q, $sid);
    }
    same(1, count(SurveyPages::listForSurvey($sid)), 'a survey keeps its one page even with no questions');
    Surveys::deleteWithoutResponses($sid);
});

test('the page and order operations hold the survey row lock, as Responses::submit does', function (): void {
    [$sid, $a] = survey_test_open('anonymous', false, 6);
    $child = function () use ($sid): ?bool {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/lock-child.php', (string) $sid], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fclose($pipes[0]);
        $line = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($proc);
        $res = json_decode(trim($line), true);
        return is_array($res) ? ($res['locked_out'] ?? null) : null;
    };
    $choiceQ = Questions::create($sid, 9, false, 'single_choice');
    $optionId = (int) QuestionOptions::add($choiceQ, 'x', 1);
    $ops = [
        'insertBreakAfter' => fn () => SurveyPages::insertBreakAfter($sid, $a[1]),
        'moveTo' => fn () => Questions::moveTo($sid, $a[5], 1),
        'moveBy' => fn () => Questions::moveBy($sid, $a[0], 1),
        'removeBreak' => fn () => SurveyPages::removeBreak($sid, SurveyPages::layout($sid)[1]['id']),
        'Questions::delete' => fn () => Questions::delete($a[3], $sid),
        'QuestionOptions::delete' => fn () => QuestionOptions::delete($optionId, $choiceQ),
    ];
    foreach ($ops as $name => $op) {
        db()->beginTransaction();
        $op();
        same(true, $child(), $name . ': a second connection cannot lock the survey while the operation is open');
        db()->commit();
        same(false, $child(), $name . ': and can after the commit');
    }
    Surveys::deleteWithoutResponses($sid);
});

test('invited-only (migration 0010): setAccess, the CHECK, the foreign keys and the list operations', function (): void {
    [$sid] = survey_test_open('anonymous', false);
    Surveys::setAccess($sid, 'anonymous', false, true);
    same(false, Surveys::find($sid)['invited_only'], 'an anonymous survey is never invited-only, whatever is asked');
    Surveys::setAccess($sid, 'identified', false, true);
    same(true, Surveys::find($sid)['invited_only'], 'an identified one can be');
    Surveys::setAccess($sid, 'identified', false, false);
    same(false, Surveys::find($sid)['invited_only'], 'and be switched off');
    // the table itself refuses what setAccess already prevents
    Surveys::setAccess($sid, 'anonymous', false, false);
    foreach (['invited_only = 1' => 'anonymous and invited-only', 'invited_only = 2' => 'a value that is no flag'] as $set => $what) {
        $refused = false;
        try {
            db()->exec('UPDATE surveys SET ' . $set . ' WHERE id = ' . $sid);
        } catch (PDOException) {
            $refused = true;
        }
        same(true, $refused, 'the CHECK refuses ' . $what);
    }
    same(false, Surveys::find($sid)['invited_only'], 'and nothing was stored');
    // on an identified survey only the range part of the CHECK can refuse a non-flag value
    Surveys::setAccess($sid, 'identified', false, false);
    foreach (['invited_only = 2', 'invited_only = -1'] as $set) {
        $refused = false;
        try {
            db()->exec('UPDATE surveys SET ' . $set . ' WHERE id = ' . $sid);
        } catch (PDOException) {
            $refused = true;
        }
        same(true, $refused, 'the CHECK refuses ' . $set . ' on an identified survey too');
    }
    same(false, Surveys::find($sid)['invited_only'], 'and nothing was stored there either');

    // the list: add / remove report what happened; a person is on it once
    Surveys::setAccess($sid, 'identified', false, true);
    $owner = survey_test_owner();
    $inviter = Members::create('inv-db-inviter@example.org', false, null);
    $guest = Members::create('inv-db-guest@example.org', false, null);
    same([true, false], [SurveyInvitations::add($sid, $guest, $inviter), SurveyInvitations::add($sid, $guest, $inviter)], 'add: once');
    same([true, true, false], [SurveyInvitations::isInvited($sid, $guest), SurveyInvitations::count($sid) === 1, SurveyInvitations::isInvited($sid, $inviter)], 'isInvited and count');
    same([true, false], [SurveyInvitations::remove($sid, $guest), SurveyInvitations::remove($sid, $guest)], 'remove: once');
    // foreign keys: the survey, a member and the inviter
    SurveyInvitations::add($sid, $guest, $inviter);
    $other = Members::create('inv-db-other@example.org', false, null);
    [$sid2] = survey_test_open('identified', false);
    SurveyInvitations::add($sid2, $other, null);
    same(1, SurveyInvitations::clear($sid), 'clear reports how many it removed');
    same([1, 0], [SurveyInvitations::count($sid2), SurveyInvitations::count($sid)], 'and touches only its own survey');
    SurveyInvitations::add($sid, $guest, $inviter);
    db()->prepare('DELETE FROM members WHERE id = ?')->execute([$inviter]);
    same([$guest], SurveyInvitations::memberIds($sid), 'deleting the inviter keeps the invitation');
    same(null, db()->query('SELECT invited_by FROM survey_invitations WHERE survey_id = ' . $sid)->fetchColumn() ?: null, 'but forgets who invited');
    db()->prepare('DELETE FROM members WHERE id = ?')->execute([$guest]);
    same([], SurveyInvitations::memberIds($sid), 'deleting the member removes the invitation');
    SurveyInvitations::add($sid, $other, null);
    Surveys::deleteWithoutResponses($sid);
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_invitations WHERE survey_id = ' . $sid)->fetchColumn(), 'deleting the survey removes its invitations');
    same(1, SurveyInvitations::count($sid2), 'the other survey keeps its list');
    Surveys::deleteWithoutResponses($sid2);
});

// ---- rules (migration 0011, SurveyRules) ----

/**
 * A survey for the rules tests: page 1 has a single_choice (yes/no), an integer and a multiselect (a/b); page 2 a text
 * question; page 3 a text question. Returns the ids by name.
 */
function rules_test_survey(string $mode = 'anonymous'): array
{
    $sid = Surveys::create('en', 'Rules survey', $mode, $mode === 'anonymous', survey_test_owner());
    $p1 = SurveyPages::firstId($sid);
    $p2 = SurveyPages::create($sid, 2);
    $p3 = SurveyPages::create($sid, 3);
    // Questions on the first page are the sources of the rules in these tests, and a source must be required.
    $make = static function (string $type, int $page, string $prompt, array $keys = []) use ($sid, $p1): int {
        $q = Questions::create($sid, Questions::nextPosition($sid, $page), $page === $p1, $type, $page);
        Questions::savePrompt($q, 'en', $prompt);
        foreach ($keys as $i => $key) {
            $o = QuestionOptions::add($q, $key, $i + 1);
            QuestionOptions::saveLabel((int) $o, 'en', ucfirst($key));
        }
        return $q;
    };
    $ids = ['survey' => $sid, 'p1' => $p1, 'p2' => $p2, 'p3' => $p3,
        'choice' => $make('single_choice', $p1, 'Choice', ['yes', 'no']),
        'number' => $make('integer', $p1, 'Number'),
        'multi' => $make('multiselect', $p1, 'Multi', ['a', 'b']),
        'text2' => $make('text', $p2, 'Text two'),
        'text3' => $make('text', $p3, 'Text three')];
    Surveys::setStatus($sid, 'open');
    return $ids;
}

test('migration 0011: survey_rules and its constraints hold on both database engines', function (): void {
    $s = rules_test_survey();
    $other = rules_test_survey();
    $raw = static function (array $row): void {
        $row += ['target_page_id' => null, 'target_question_id' => null, 'group_no' => 1, 'operator' => 'equals', 'value' => 'yes', 'position' => 0];
        $cols = array_keys($row);
        db()->prepare('INSERT INTO survey_rules (' . implode(', ', $cols) . ', created_at, updated_at) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?)')
            ->execute([...array_values($row), db_now(), db_now()]);
    };
    $base = ['survey_id' => $s['survey'], 'source_question_id' => $s['choice']];
    $raw($base + ['target_page_id' => $s['p2']]);
    $raw($base + ['target_question_id' => $s['text2'], 'operator' => 'answered', 'value' => null]);
    same(2, (int) db()->query('SELECT COUNT(*) FROM survey_rules WHERE survey_id = ' . $s['survey'])->fetchColumn(), 'a page rule and a question rule are stored');

    throws(PDOException::class, fn () => $raw($base), 'CHECK: a rule with no target');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'target_question_id' => $s['text2']]), 'CHECK: a rule with two targets');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'operator' => 'like']), 'CHECK: an operator that does not exist');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'value' => null]), 'CHECK: equals needs a value');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'operator' => 'not_answered', 'value' => 'x']), 'CHECK: not_answered has no value');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'group_no' => 0]), 'CHECK: group 0');
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $s['p2'], 'group_no' => 21]), 'CHECK: group 21');
    foreach (['gt', 'gte', 'lt', 'lte', 'not_equals', 'includes', 'not_includes'] as $op) {
        $raw($base + ['target_page_id' => $s['p3'], 'operator' => $op, 'value' => '5', 'group_no' => 5]);
    }
    ok(true, 'every operator of the list is accepted');
    // the same survey, in the database
    throws(PDOException::class, fn () => $raw($base + ['target_page_id' => $other['p2']]), 'FK: a target page of another survey');
    throws(PDOException::class, fn () => $raw($base + ['target_question_id' => $other['text2']]), 'FK: a target question of another survey');
    throws(PDOException::class, fn () => $raw(['survey_id' => $s['survey'], 'source_question_id' => $other['choice'], 'target_page_id' => $s['p2']]), 'FK: a source question of another survey');

    // deleting what a rule points at
    $count = static fn (): int => (int) db()->query('SELECT COUNT(*) FROM survey_rules WHERE survey_id = ' . $s['survey'])->fetchColumn();
    $before = $count();
    throws(PDOException::class, fn () => db()->exec('DELETE FROM questions WHERE id = ' . $s['choice']), 'RESTRICT: a question that is the source of a rule cannot be deleted');
    same($before, $count(), 'and the rules are still there');
    db()->exec('DELETE FROM questions WHERE id = ' . $s['text2']);
    same($before - 1, $count(), 'deleting a target question takes its rules with it');
    db()->exec('DELETE FROM survey_rules WHERE survey_id = ' . $s['survey'] . ' AND target_page_id = ' . $s['p3']);
    $raw($base + ['target_page_id' => $s['p3']]);
    db()->exec('DELETE FROM questions WHERE page_id = ' . $s['p3']);
    db()->exec('DELETE FROM survey_pages WHERE id = ' . $s['p3']);
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_rules WHERE target_page_id = ' . $s['p3'])->fetchColumn(), 'deleting a target page takes its rules with it');

    // a whole survey with rules goes (no order problem between its pages, questions and rules)
    $raw($base + ['target_page_id' => $s['p2']]);
    ok(Surveys::deleteWithoutResponses($s['survey']), 'a survey with rules can be deleted');
    foreach (['survey_rules', 'survey_pages', 'questions'] as $table) {
        same(0, (int) db()->query('SELECT COUNT(*) FROM ' . $table . ' WHERE survey_id = ' . $s['survey'])->fetchColumn(), 'nothing of it is left in ' . $table);
    }
    Surveys::deleteWithoutResponses($other['survey']);
});

test('migration 0011 can be run again after a half-applied run, and changes nothing', function (): void {
    $s = rules_test_survey();
    SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    $run = static function (): void {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(SS_ROOT . '/src/migrations/0011_survey_rules.sql'));
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                migration_exec(db(), '0011-test', $statement);
            }
        }
    };
    $run();
    $run();
    same(1, count(SurveyRules::listForSurvey($s['survey'])), 'the rule is still there after two more runs');
    Surveys::deleteWithoutResponses($s['survey']);
});

test('SurveyRules::add: what a rule may say (types, operators, values) and where (an earlier group)', function (): void {
    $s = rules_test_survey();
    $add = static fn (string $kind, int $target, int $group, int $source, string $op, ?string $value) => SurveyRules::add($s['survey'], $kind, $target, $group, $source, $op, $value);
    $refused = static function (string $key, callable $fn, string $message): void {
        try {
            $fn();
        } catch (RuleException $e) {
            same($key, $e->getMessage(), $message);
            return;
        }
        fail($message . ': nothing thrown');
    };
    ok($add('page', $s['p2'], 1, $s['choice'], 'equals', 'yes') > 0, 'a page rule on a choice');
    ok($add('question', $s['text2'], 1, $s['multi'], 'includes', 'b') > 0, 'a question rule on a multiselect');
    ok($add('page', $s['p3'], 1, $s['number'], 'gte', '18') > 0, 'a number rule');
    ok($add('page', $s['p3'], 2, $s['choice'], 'answered', null) > 0, 'answered has no value');
    $rules = SurveyRules::listForSurvey($s['survey']);
    same(4, count($rules), 'four rules');
    same('integer', $rules[array_search($s['number'], array_column($rules, 'source_question_id'), true)]['source_type'], 'the list carries the type of the source');

    // the operator must fit the type of the source
    $refused('survey.rule_operator', fn () => $add('page', $s['p2'], 1, $s['choice'], 'gt', '1'), 'a choice has no gt');
    $refused('survey.rule_operator', fn () => $add('page', $s['p2'], 1, $s['choice'], 'includes', 'yes'), 'a single choice has no includes');
    $refused('survey.rule_operator', fn () => $add('page', $s['p3'], 1, $s['multi'], 'equals', 'a'), 'a multiselect has no equals');
    $refused('survey.rule_operator', fn () => $add('page', $s['p3'], 1, $s['text2'], 'equals', 'x'), 'free text only says answered or not');
    // and the value the operator
    $refused('survey.rule_value_missing', fn () => $add('page', $s['p3'], 3, $s['choice'], 'equals', null), 'equals needs a value');
    $refused('survey.rule_value_missing', fn () => $add('page', $s['p3'], 3, $s['choice'], 'equals', '   '), 'a blank value is none');
    $refused('survey.rule_value_option', fn () => $add('page', $s['p3'], 3, $s['choice'], 'equals', 'maybe'), 'the value must be an option of the question');
    $refused('survey.rule_value_option', fn () => $add('page', $s['p3'], 3, $s['multi'], 'includes', 'yes'), 'an option of another question is not an option of this one');
    $refused('survey.rule_value_number', fn () => $add('page', $s['p3'], 3, $s['number'], 'gt', 'ten'), 'a number must be a number');
    $refused('survey.rule_value_number', fn () => $add('page', $s['p3'], 3, $s['number'], 'gt', '1.5'), 'and a whole number');
    $refused('survey.rule_value_number', fn () => $add('page', $s['p3'], 3, $s['number'], 'gt', '1e3'), 'not written as an exponent');
    $refused('survey.rule_value_number', fn () => $add('page', $s['p3'], 3, $s['number'], 'gt', '1234567890123456'), 'not longer than an answer can be');
    $id = $add('page', $s['p3'], 3, $s['number'], 'equals', '007');
    same('7', SurveyRules::listForSurvey($s['survey'])[array_search($id, array_column(SurveyRules::listForSurvey($s['survey']), 'id'), true)]['value'], '"007" is stored as 7, as an answer is');
    $nv = $add('page', $s['p3'], 4, $s['choice'], 'answered', 'ignored');
    same(null, SurveyRules::listForSurvey($s['survey'])[array_search($nv, array_column(SurveyRules::listForSurvey($s['survey']), 'id'), true)]['value'], 'a value given to answered is not stored');

    // the source on an earlier page than the target
    $refused('survey.rule_order', fn () => $add('page', $s['p1'], 1, $s['choice'], 'equals', 'yes'), 'a page cannot depend on a question on itself');
    $refused('survey.rule_order', fn () => $add('question', $s['number'], 1, $s['choice'], 'equals', 'yes'), 'a question cannot depend on a question of its own page');
    $refused('survey.rule_order', fn () => $add('page', $s['p2'], 1, $s['text3'], 'answered', null), 'a page cannot depend on a later page');
    $refused('survey.rule_order', fn () => $add('question', $s['text2'], 1, $s['text3'], 'answered', null), 'a question cannot depend on a later page');
    $refused('survey.rule_order', fn () => $add('page', $s['p2'], 1, $s['text2'], 'answered', null), 'nor on its own page');
});

test('SurveyRules: caps, duplicates, other surveys, update and delete', function (): void {
    $s = rules_test_survey();
    $other = rules_test_survey();
    $key = static function (callable $fn): string {
        try {
            $fn();
        } catch (RuleException $e) {
            return $e->getMessage();
        }
        return 'nothing thrown';
    };
    $id = SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    same('survey.rule_duplicate', $key(fn () => SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes')), 'the same rule twice');
    ok(SurveyRules::add($s['survey'], 'page', $s['p2'], 2, $s['choice'], 'equals', 'yes') > 0, 'the same condition in another group is a different rule');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'page', $other['p2'], 1, $s['choice'], 'equals', 'yes')), 'a target page of another survey');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'question', $other['text2'], 1, $s['choice'], 'equals', 'yes')), 'a target question of another survey');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $other['choice'], 'equals', 'yes')), 'a source question of another survey');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'page', $s['p2'], 0, $s['choice'], 'answered', null)), 'group 0');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'page', $s['p2'], 21, $s['choice'], 'answered', null)), 'group 21');
    same('survey.rule_invalid', $key(fn () => SurveyRules::add($s['survey'], 'nothing', $s['p2'], 1, $s['choice'], 'answered', null)), 'a target kind that does not exist');
    same(0, count(SurveyRules::listForSurvey($other['survey'])), 'nothing was written into the other survey');

    // update: group, operator, value; the source and the target stay
    ok(SurveyRules::update($s['survey'], $id, 3, 'not_equals', 'no'), 'update');
    $row = array_values(array_filter(SurveyRules::listForSurvey($s['survey']), static fn (array $r): bool => (int) $r['id'] === $id))[0];
    same([3, 'not_equals', 'no', $s['choice'], $s['p2']], [(int) $row['group_no'], $row['operator'], $row['value'], (int) $row['source_question_id'], (int) $row['target_page_id']], 'the rule changed, its source and target did not');
    same('survey.rule_operator', $key(fn () => SurveyRules::update($s['survey'], $id, 3, 'gt', '1')), 'update checks the operator against the type');
    same('survey.rule_value_option', $key(fn () => SurveyRules::update($s['survey'], $id, 3, 'equals', 'maybe')), 'update checks the value');
    same('survey.rule_duplicate', $key(fn () => SurveyRules::update($s['survey'], $id, 2, 'equals', 'yes')), 'update into a duplicate');
    same(false, SurveyRules::update($other['survey'], $id, 1, 'equals', 'yes'), 'a rule of another survey cannot be changed through it');
    same(false, SurveyRules::delete($other['survey'], $id), 'nor removed');
    ok(SurveyRules::delete($s['survey'], $id), 'delete');
    same(false, SurveyRules::delete($s['survey'], $id), 'a second delete finds nothing');

    // caps: 20 per target, 200 per survey
    $big = rules_test_survey();
    for ($i = 1; $i <= SurveyRules::RULES_PER_TARGET; $i++) {
        SurveyRules::add($big['survey'], 'page', $big['p3'], 1, $big['number'], 'equals', (string) $i);
    }
    same('survey.rule_too_many', $key(fn () => SurveyRules::add($big['survey'], 'page', $big['p3'], 1, $big['number'], 'equals', '99')), 'the 21st rule of a target');
    ok(SurveyRules::add($big['survey'], 'page', $big['p2'], 1, $big['number'], 'equals', '1') > 0, 'another target is not affected');

    foreach ([$s, $other, $big] as $x) {
        Surveys::deleteWithoutResponses($x['survey']);
    }
});

test('SurveyRules: a target with answers is locked; a source with answers is not', function (): void {
    $s = rules_test_survey();
    $onPage = SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    $onQuestion = SurveyRules::add($s['survey'], 'question', $s['text3'], 1, $s['choice'], 'answered', null);
    $rid = Responses::submit($s['survey'], null, null, 'en', [$s['choice'] => 'yes', $s['text2'] => 'hello']);
    ok($rid !== null, 'a response with an answer on page 2 and one on the source');
    $locked = static function (callable $fn): bool {
        try {
            $fn();
        } catch (AnswersLockedException) {
            return true;
        }
        return false;
    };
    ok($locked(fn () => SurveyRules::add($s['survey'], 'page', $s['p2'], 2, $s['choice'], 'equals', 'no')), 'adding to a page with answers');
    ok($locked(fn () => SurveyRules::add($s['survey'], 'question', $s['text2'], 1, $s['choice'], 'equals', 'no')), 'adding to a question with answers');
    ok($locked(fn () => SurveyRules::update($s['survey'], $onPage, 1, 'equals', 'no')), 'changing a rule of a page with answers');
    ok($locked(fn () => SurveyRules::delete($s['survey'], $onPage)), 'removing a rule of a page with answers');
    same(2, count(SurveyRules::listForSurvey($s['survey'])), 'nothing changed');
    // page 3 has no answers: its rules stay editable although the source has answers
    ok(SurveyRules::update($s['survey'], $onQuestion, 1, 'not_answered', null), 'a rule whose target has no answers can still change');
    ok(SurveyRules::add($s['survey'], 'page', $s['p3'], 1, $s['choice'], 'equals', 'no') > 0, 'and be added');
    ok(SurveyRules::delete($s['survey'], $onQuestion), 'and removed');
    $answers = (int) db()->query('SELECT COUNT(*) FROM answers WHERE response_id = ' . (int) $rid)->fetchColumn();
    same(2, $answers, 'the recorded answers were not touched');
});

test('SurveyRules: layout changes that would break the order are refused and rolled back', function (): void {
    $s = rules_test_survey();
    Questions::setRequired($s['text2'], $s['survey'], true); // the source of a rule below must be required
    SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    SurveyRules::add($s['survey'], 'question', $s['text3'], 1, $s['text2'], 'answered', null);
    $before = layout_of($s['survey']);
    throws(RuleOrderException::class, fn () => Questions::moveTo($s['survey'], $s['choice'], 4), 'the source moves to its target page');
    same($before, layout_of($s['survey']), 'and nothing moved');
    throws(RuleOrderException::class, fn () => Questions::moveTo($s['survey'], $s['text3'], 4), 'the target question moves in front of its source page');
    same($before, layout_of($s['survey']), 'and nothing moved');
    throws(RuleException::class, fn () => SurveyPages::removeBreak($s['survey'], $s['p2']), 'a group with conditions cannot be merged away (its questions would be asked of everyone)');
    same($before, layout_of($s['survey']), 'and nothing moved');
    throws(RuleOrderException::class, fn () => SurveyPages::removeBreak($s['survey'], $s['p3']), 'removing the break between the source and the target question');
    same($before, layout_of($s['survey']), 'and nothing moved');
    throws(RuleOrderException::class, fn () => Questions::moveBy($s['survey'], $s['text2'], 1), 'moving the source of the second rule down to its target page');
    same($before, layout_of($s['survey']), 'and nothing moved');
    // a change that keeps the order works
    ok(Questions::moveBy($s['survey'], $s['choice'], 1), 'moving within the page is fine');
    ok(SurveyPages::insertBreakAfter($s['survey'], $s['choice']) !== null, 'so is a new break');
    Surveys::deleteWithoutResponses($s['survey']);
});

test('SurveyRules: a source question and an option used by a rule cannot be deleted; the target can', function (): void {
    $s = rules_test_survey();
    SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    SurveyRules::add($s['survey'], 'question', $s['text3'], 1, $s['multi'], 'includes', 'a');
    $inUse = static function (callable $fn): ?RuleInUseException {
        try {
            $fn();
        } catch (RuleInUseException $e) {
            return $e;
        }
        return null;
    };
    $ruleIds = array_column(SurveyRules::listForSurvey($s['survey']), 'id', 'source_question_id');
    $e = $inUse(fn () => Questions::delete($s['choice'], $s['survey']));
    same(['survey.rule_source_in_use', [$ruleIds[$s['choice']]]], [$e?->getMessage(), $e?->ruleIds], 'the source question: refused by the repository, with the key and the ids of its rules');
    ok(Questions::find($s['choice'], $s['survey']) !== null, 'it is still there');
    same([$ruleIds[$s['choice']]], SurveyRules::usingSource($s['choice']), 'and the rules using it are listed');
    same([], SurveyRules::usingSource($s['choice'], $s['survey'] + 1000000), 'only for its own survey');
    $options = array_column(QuestionOptions::listForQuestion($s['choice']), 'id', 'key');
    $e = $inUse(fn () => QuestionOptions::delete((int) $options['yes'], $s['choice']));
    same(['survey.rule_option_in_use', [$ruleIds[$s['choice']]]], [$e?->getMessage(), $e?->ruleIds], 'the option in a rule value: refused with the key and the rule ids');
    ok(isset(array_column(QuestionOptions::listForQuestion($s['choice']), 'id', 'key')['yes']), 'and it is still there');
    ok(SurveyRules::usesOption($s['choice'], 'yes'), 'usesOption says so');
    ok(!SurveyRules::usesOption($s['choice'], 'no'), 'and not for another option');
    ok(QuestionOptions::delete((int) $options['no'], $s['choice']), 'an option no rule uses can go');
    same(false, QuestionOptions::delete((int) $options['no'], $s['choice']), 'and a second delete finds nothing (false, no exception)');
    // a source with answers: the rule is named first
    Responses::submit($s['survey'], null, null, 'en', [$s['multi'] => ['a']]);
    $e = $inUse(fn () => Questions::delete($s['multi'], $s['survey']));
    same('survey.rule_source_in_use', $e?->getMessage(), 'a source question that also has answers: the rule is what is reported');
    db()->exec('DELETE FROM answers');
    db()->exec('DELETE FROM responses');
    ok(Questions::delete($s['text3'], $s['survey']), 'a target question can be deleted');
    same(1, count(SurveyRules::listForSurvey($s['survey'])), 'its rule went with it');
    Surveys::deleteWithoutResponses($s['survey']);
});

test('rules end to end: the questions asked are the questions stored', function (): void {
    $s = rules_test_survey();
    Questions::setRequired($s['multi'], $s['survey'], false); // not a source here, and left unanswered below
    SurveyRules::add($s['survey'], 'page', $s['p2'], 1, $s['choice'], 'equals', 'yes');
    SurveyRules::add($s['survey'], 'page', $s['p3'], 1, $s['number'], 'gte', '18');
    $pages = [];
    foreach (SurveyPages::listForSurvey($s['survey']) as $p) {
        $pages[] = ['id' => (int) $p['id'], 'questions' => Questions::listForSurvey($s['survey'], (int) $p['id'])];
    }
    $rules = SurveyRules::listForSurvey($s['survey']);
    $run = static fn (array $given): array => survey_validate_with_rules($pages, $rules, $given);
    $r = $run([$s['choice'] => 'no', $s['number'] => '9', $s['text2'] => 'tampered', $s['text3'] => 'tampered']);
    same([], $r['errors'], 'no errors');
    same([(string) $s['choice'] => 'no', (string) $s['number'] => '9'], array_map('strval', array_filter($r['answers'], static fn ($v) => $v !== null && $v !== '' && $v !== [])), 'only the answers of the questions asked');
    $r = $run([$s['choice'] => 'yes', $s['number'] => '20', $s['text2'] => 'a', $s['text3'] => 'b']);
    ok(isset($r['answers'][$s['text2']], $r['answers'][$s['text3']]), 'both groups apply');
    $id = Responses::submit($s['survey'], null, null, 'en', array_filter($r['answers'], static fn ($v) => $v !== null && $v !== ''));
    ok($id !== null, 'stored');
    Surveys::deleteWithoutResponses($s['survey']);
});

test('SurveyRules: a source question must be required, and stays required while rules use it', function (): void {
    $s = rules_test_survey();
    $key = static function (callable $fn): ?string {
        try {
            $fn();
        } catch (RuleException $e) {
            return $e->getMessage();
        }
        return null;
    };
    // text2 (page 2) is optional: a rule on page 3 may not look at it
    same('survey.rule_source_not_required', $key(fn () => SurveyRules::add($s['survey'], 'page', $s['p3'], 1, $s['text2'], 'answered', null)), 'an optional source is refused');
    same(0, count(SurveyRules::listForSurvey($s['survey'])), 'nothing stored');
    ok(Questions::setRequired($s['text2'], $s['survey'], true), 'made required');
    ok(SurveyRules::add($s['survey'], 'page', $s['p3'], 1, $s['text2'], 'answered', null) > 0, 'then the rule is accepted');
    // while the rule uses it, the source cannot become optional, by either write path
    same('survey.rule_source_must_stay_required', $key(fn () => Questions::setRequired($s['text2'], $s['survey'], false)), 'setRequired(false) refused');
    same('survey.rule_source_must_stay_required', $key(fn () => Questions::update($s['text2'], $s['survey'], 1, false)), 'update(..., false) refused');
    same(true, Questions::find($s['text2'], $s['survey'])['required'], 'still required');
    ok(Questions::setRequired($s['text2'], $s['survey'], true), 'saving it required again is fine');
    // once the rule is gone it may become optional
    foreach (SurveyRules::listForSurvey($s['survey']) as $r) {
        SurveyRules::delete($s['survey'], (int) $r['id']);
    }
    ok(Questions::setRequired($s['text2'], $s['survey'], false), 'no rule left: may become optional');
    same(false, Questions::find($s['text2'], $s['survey'])['required'], 'optional now');
});

test('SurveyDrafts: only the hash is stored; a draft is found only for its survey and user, until it expires', function (): void {
    $s = rules_test_survey();
    $other = rules_test_survey();
    $uid = Users::create('draft-owner@example.org', 'Owner', 'x');
    $answers = [7 => 'yes', 9 => ['a', 'b'], 11 => "two\nlines ü"];
    $token = SurveyDrafts::create($s['survey'], null, $answers);
    ok(SurveyDrafts::isToken($token), 'the token is 32 hex characters');
    same(0, (int) db()->query("SELECT COUNT(*) FROM survey_drafts WHERE token_hash = '" . $token . "'")->fetchColumn(), 'the token itself is not stored');
    same(1, (int) db()->query("SELECT COUNT(*) FROM survey_drafts WHERE token_hash = '" . hash('sha256', $token) . "'")->fetchColumn(), 'its hash is');
    $found = SurveyDrafts::find($s['survey'], null, $token);
    same($answers, $found['answers'] ?? null, 'found with its answers, exactly (lists, newlines, non-ASCII)');
    same(null, SurveyDrafts::find($other['survey'], null, $token), 'not for another survey');
    same(null, SurveyDrafts::find($s['survey'], $uid, $token), 'not for a signed-in user when it is anonymous');
    same(null, SurveyDrafts::find($s['survey'], null, strtoupper($token)), 'not with another spelling of the token');
    same(null, SurveyDrafts::find($s['survey'], null, 'not-a-token'), 'not with something that is not a token');
    // a user's draft is only that user's
    $mine = SurveyDrafts::create($s['survey'], $uid, [7 => 'no']);
    same([7 => 'no'], SurveyDrafts::find($s['survey'], $uid, $mine)['answers'] ?? null, 'the user finds their draft');
    same(null, SurveyDrafts::find($s['survey'], null, $mine), 'nobody else does');
    // save replaces the answers; delete removes the draft
    SurveyDrafts::save($found['id'], [7 => 'no']);
    same([7 => 'no'], SurveyDrafts::find($s['survey'], null, $token)['answers'] ?? null, 'save replaces the answers');
    SurveyDrafts::delete($found['id']);
    same(null, SurveyDrafts::find($s['survey'], null, $token), 'deleted');
    // expiry: an expired draft is not found and is purged by the next create
    db()->exec("UPDATE survey_drafts SET expires_at = '2000-01-01 00:00:00' WHERE token_hash = '" . hash('sha256', $mine) . "'");
    same(null, SurveyDrafts::find($s['survey'], $uid, $mine), 'an expired draft is not found');
    SurveyDrafts::create($s['survey'], null, []);
    same(0, (int) db()->query("SELECT COUNT(*) FROM survey_drafts WHERE token_hash = '" . hash('sha256', $mine) . "'")->fetchColumn(), 'and purged when the next draft is made');
    // deleting the survey or the user deletes the drafts
    SurveyDrafts::create($other['survey'], $uid, [1 => 'x']);
    Surveys::deleteWithoutResponses($other['survey']);
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_drafts WHERE survey_id = ' . $other['survey'])->fetchColumn(), 'deleting the survey removes its drafts');
    SurveyDrafts::create($s['survey'], $uid, [1 => 'x']);
    db()->exec('DELETE FROM users WHERE id = ' . $uid);
    same(0, (int) db()->query('SELECT COUNT(*) FROM survey_drafts WHERE user_id = ' . $uid)->fetchColumn(), 'deleting the user removes their drafts');
    Surveys::deleteWithoutResponses($s['survey']);
});

// ---- migration 0013 (line, as_dropdown, import_key) and the V-reg import ------------------------------------------

test('migration 0013: line type, dropdown only for single choice, import key unique per survey', function (): void {
    $owner = survey_test_owner();
    $a = Surveys::create('en', 'Keys A', 'anonymous', false, $owner);
    $b = Surveys::create('en', 'Keys B', 'anonymous', false, $owner);
    $line = Questions::create($a, 1, false, 'line', null, false, 'v_1');
    same('line', Questions::find($line, $a)['type'], 'a line question can be stored');
    $choice = Questions::create($a, 2, false, 'single_choice', null, true, 'v_2');
    $rows = array_column(Questions::listForSurvey($a), null, 'id');
    same([false, 'v_1'], [$rows[$line]['as_dropdown'], $rows[$line]['import_key']], 'defaults and the key are read back');
    same([true, 'v_2'], [$rows[$choice]['as_dropdown'], $rows[$choice]['import_key']], 'the dropdown flag is read back');
    throws(InvalidArgumentException::class, fn () => Questions::create($a, 3, false, 'text', null, true), 'a dropdown flag on a text question is refused by the code');
    throws(InvalidArgumentException::class, fn () => Questions::create($a, 3, false, 'text', null, false, 'bad key!'), 'an invalid import key');
    throws(PDOException::class, fn () => Questions::create($a, 3, false, 'text', null, false, 'v_1'), 'the same key twice in one survey');
    Questions::create($b, 1, false, 'text', null, false, 'v_1');
    ok(true, 'the same key in another survey is fine');
    Questions::create($a, 3, false, 'text');
    Questions::create($a, 4, false, 'text');
    same(4, count(Questions::listForSurvey($a)), 'questions without a key do not collide (NULL)');
    // the database refuses what the code would refuse
    $text = Questions::create($a, 5, false, 'text');
    foreach (['UPDATE questions SET as_dropdown = 1 WHERE id = ' . $text, 'UPDATE questions SET as_dropdown = 2 WHERE id = ' . $choice] as $sql) {
        throws(PDOException::class, fn () => db()->exec($sql), 'CHECK: ' . $sql);
    }
    // setDropdown: only for a single choice of that survey; allowed with answers
    same(false, Questions::setDropdown($text, $a, true), 'not for a text question');
    same(false, Questions::setDropdown($choice, $b, false), 'not for another survey');
    same(true, Questions::setDropdown($choice, $a, false), 'switched off');
    same(false, Questions::listForSurvey($a)[1]['as_dropdown'], 'stored');
    QuestionOptions::saveLabel((int) QuestionOptions::add($choice, 'x', 1), 'en', 'X');
    Surveys::setStatus($a, 'open');
    same(true, Questions::setDropdown($choice, $a, true), 'presentation only: still possible once the survey is open');
    Surveys::setStatus($a, 'draft');
    Surveys::deleteWithoutResponses($a);
    Surveys::deleteWithoutResponses($b);
});

test('migration 0013: running it again changes nothing', function (): void {
    $before = db()->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'questions' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    db_rerun_migration('0013_line_type_dropdown_import_keys.sql');
    $after = db()->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'questions' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
    same($before, $after, 'same columns');
    ok(in_array('as_dropdown', array_map('strtolower', $after), true) && in_array('import_key', array_map('strtolower', $after), true), 'both columns exist');
    $owner = survey_test_owner();
    $id = Surveys::create('en', 'Rerun', 'anonymous', false, $owner);
    Questions::create($id, 1, false, 'line');
    ok(true, 'the line type is still allowed');
    Surveys::deleteWithoutResponses($id);
});

/** Count rows of a table for one survey (through its questions). */
function vreg_db_count(string $sql, int $surveyId): int
{
    $stmt = db()->prepare($sql);
    $stmt->execute([$surveyId]);
    return (int) $stmt->fetchColumn();
}

test('vreg_create: a draft survey with pages, questions, options and labels; no rules; one transaction', function (): void {
    $owner = survey_test_owner();
    $plan = vreg_fixture_plan(2012);
    $made = vreg_create($plan, 'anonymous', $owner);
    $id = $made['id'];
    $survey = Surveys::find($id);
    same(['draft', 'anonymous', 'Test Registry'], [$survey['status'], $survey['answer_mode'], Surveys::translations($id)['en']['title'] ?? null], 'a draft with the title of the file');
    same(0, (int) $survey['is_public'], 'not public');
    $pages = db()->prepare('SELECT p.import_key, t.title FROM survey_pages p JOIN survey_page_translations t ON t.page_id = p.id AND t.locale = ? WHERE p.survey_id = ? ORDER BY p.position');
    $pages->execute(['en', $id]);
    same([['import_key' => 'pg101', 'title' => 'Country'], ['import_key' => 'pg102', 'title' => 'Adults'], ['import_key' => 'pg103', 'title' => 'Legal']], $pages->fetchAll(), 'pages with import keys and titles, in order');
    $c = vreg_counts($plan);
    same($c['questions'], count(Questions::listForSurvey($id)), 'as many questions as planned');
    same($c['options'], vreg_db_count('SELECT COUNT(*) FROM question_options o JOIN questions q ON q.id = o.question_id WHERE q.survey_id = ?', $id), 'as many options as planned');
    same($c['options'], vreg_db_count("SELECT COUNT(*) FROM option_translations t JOIN question_options o ON o.id = t.option_id JOIN questions q ON q.id = o.question_id WHERE q.survey_id = ? AND t.locale = 'en' AND t.label <> ''", $id), 'every option has its label');
    same($c['questions'], vreg_db_count("SELECT COUNT(*) FROM question_translations t JOIN questions q ON q.id = t.question_id WHERE q.survey_id = ? AND t.locale = 'en' AND t.prompt <> ''", $id), 'every question has its prompt');
    same($c['dropdowns'], vreg_db_count('SELECT COUNT(*) FROM questions WHERE survey_id = ? AND as_dropdown = 1', $id), 'dropdown questions');
    same($c['required'], vreg_db_count('SELECT COUNT(*) FROM questions WHERE survey_id = ? AND required = 1', $id), 'required questions');
    same(0, vreg_db_count('SELECT COUNT(*) FROM survey_rules WHERE survey_id = ?', $id), 'no rules');
    same($c['questions'], vreg_db_count('SELECT COUNT(DISTINCT import_key) FROM questions WHERE survey_id = ? AND import_key IS NOT NULL', $id), 'every question has its own import key');
    // a second import is a second survey, and the same keys do not collide
    $again = vreg_create($plan, 'identified', $owner);
    ok($again['id'] !== $id, 'a new survey each time');
    same('identified', Surveys::find($again['id'])['answer_mode'], 'the chosen mode');
    // all or nothing: a plan that fails halfway leaves nothing behind
    $broken = $plan;
    $broken['pages'][1]['questions'][1]['import_key'] = $broken['pages'][1]['questions'][0]['import_key'];
    $before = (int) db()->query('SELECT COUNT(*) FROM surveys')->fetchColumn();
    throws(PDOException::class, fn () => vreg_create($broken, 'anonymous', $owner), 'a duplicate key fails');
    same($before, (int) db()->query('SELECT COUNT(*) FROM surveys')->fetchColumn(), 'and rolled back: no half-built survey');
    ok(!db()->inTransaction(), 'no transaction left open');
    Surveys::deleteWithoutResponses($id);
    Surveys::deleteWithoutResponses($again['id']);
});

test('vreg import of the real codebook: the inventory (skipped when the file is not there; it is never committed)', function (): void {
    $file = getenv('SS_VREG_CODEBOOK') ?: dirname(__DIR__, 2) . '/references/codebook_project_10567_2026_12_10.csv';
    if (!is_file($file)) {
        ok(true, 'skipped: no codebook');
        return;
    }
    $plan = vreg_plan(vreg_parse((string) file_get_contents($file)), 2026);
    $c = vreg_counts($plan);
    same([13, 161, 64, 6, 0], [$c['pages'], $c['questions'], $c['multiselect_options'], $c['type_multiselect'], $c['type_integer']], 'pages, questions, multiselect options, multiselects, no integer');
    same(224, $plan['stats']['source_variables'], 'variables in the source');
    same(5, $plan['stats']['excluded_variables'], 'excluded');
    same(64, $plan['stats']['folded_checkbox_variables'], 'checkbox variables folded');
    $made = vreg_create($plan, 'anonymous', survey_test_owner());
    same(161, count(Questions::listForSurvey($made['id'])), 'stored: 161 questions');
    same(0, vreg_db_count('SELECT COUNT(*) FROM survey_rules WHERE survey_id = ?', $made['id']), 'no rules');
    same('draft', Surveys::find($made['id'])['status'], 'a draft');
    Surveys::deleteWithoutResponses($made['id']);
});

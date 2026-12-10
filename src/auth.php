<?php

declare(strict_types=1);

/*
 * Authentication for account pages: lazy session, login, admin check,
 * throttling. Accounts belong to members (see Members/Users); the admin
 * flag and status are read from the member on every request.
 * Public pages never call anything here, so anonymous visitors never get a cookie.
 * See docs/architecture.md §10.
 */

const SS_SESSION_NAME = 'ss_session';

/** Fallbacks for invalid auth.* config values (<= 0 or not an integer). */
const SS_AUTH_DEFAULTS = [
    'idle_minutes' => 120,
    'absolute_hours' => 12,
    'window_minutes' => 15,
    'max_attempts_pair' => 5,
    'max_attempts_account' => 50,
    'max_attempts_ip' => 30,
    'max_attempts_setup' => 10,
    'setup_token_max_age_hours' => 24,
    'max_attempts_reset' => 5,
    'reset_link_minutes' => 60,
    'max_attempts_register' => 5,
    'max_attempts_register_ip' => 30,
    'register_link_hours' => 24,
    'max_attempts_survey_ip' => 20,
];

const SS_EMAIL_MAX_BYTES = 254;
const SS_PASSWORD_MIN_CHARS = 12;
const SS_PASSWORD_MAX_BYTES = 72; // bcrypt ignores everything after 72 bytes

/** Positive integer auth setting; invalid values are logged and replaced by the default. */
function auth_setting(string $key): int
{
    if (!array_key_exists($key, SS_AUTH_DEFAULTS)) {
        throw new InvalidArgumentException('Unknown auth setting: ' . $key);
    }
    static $logged = [];
    $value = config('auth.' . $key, SS_AUTH_DEFAULTS[$key]);
    if (is_int($value) && $value > 0) {
        return $value;
    }
    if (!isset($logged[$key])) {
        $logged[$key] = true;
        app_log(sprintf('invalid config auth.%s, using default %d', $key, SS_AUTH_DEFAULTS[$key]));
    }
    return SS_AUTH_DEFAULTS[$key];
}

/** The HMAC key for throttling hashes, or null if app_key is missing or too short. */
function auth_key(): ?string
{
    $key = config('app_key');
    return is_string($key) && strlen($key) >= 32 ? $key : null;
}

/** Login needs a database and an app_key; a missing key is logged. */
function auth_available(): bool
{
    if (!db_configured()) {
        return false;
    }
    if (auth_key() === null) {
        app_log('login disabled: app_key missing or shorter than 32 characters');
        return false;
    }
    return true;
}

/* ---------------------------------------------------------------- session */

/**
 * The session cookie is always "Secure", except under PHP's built-in
 * development server (tools/dev-router.php), which only speaks plain http;
 * there a Secure cookie would never be sent back and login could not work.
 */
function session_cookie_secure(): bool
{
    return PHP_SAPI !== 'cli-server';
}

/** Start the session (idempotent). Only login and account pages call this. */
function session_begin(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    if (headers_sent()) {
        throw new RuntimeException('Session must start before any output.');
    }

    $dir = SS_ROOT . '/data/sessions';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create session directory data/sessions.');
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }

    $idle = auth_setting('idle_minutes') * 60;
    session_name(SS_SESSION_NAME);
    session_save_path($dir);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => session_cookie_secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'use_trans_sid' => 0,
        'cache_limiter' => '',
        'gc_probability' => 1,
        'gc_divisor' => 100,
        'gc_maxlifetime' => $idle,
    ]);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');

    if (isset($_SESSION['user_id'])) {
        $reason = session_expiry_reason($_SESSION, time(), $idle, auth_setting('absolute_hours') * 3600);
        if ($reason !== null) {
            end_user_session();
            flash('notice', 'login.expired');
        } else {
            $_SESSION['last_seen'] = time();
        }
    }
}

/**
 * Why a logged-in session has expired: 'absolute' (too long since login),
 * 'idle' (too long since the last request) or null (still valid).
 * Pure function, so the lifetime rules are testable with injected times.
 */
function session_expiry_reason(array $session, int $now, int $idleSeconds, int $absoluteSeconds): ?string
{
    $loginAt = $session['login_at'] ?? null;
    $lastSeen = $session['last_seen'] ?? null;
    if (!is_int($loginAt) || !is_int($lastSeen)) {
        return 'absolute';
    }
    if ($now - $loginAt >= $absoluteSeconds) {
        return 'absolute';
    }
    if ($now - $lastSeen >= $idleSeconds) {
        return 'idle';
    }
    return null;
}

/** Drop the login from the session but keep the session (e.g. for a flash message). */
function end_user_session(): void
{
    unset($_SESSION['user_id'], $_SESSION['login_at'], $_SESSION['last_seen'], $_SESSION['password_at'], $_SESSION['_csrf']);
    session_regenerate_id(true);
    reset_current_user();
}

/** One-time message for the next request (PRG). */
function flash(string $key, mixed $value): void
{
    session_begin();
    $_SESSION['_flash'][$key] = $value;
}

function take_flash(string $key): mixed
{
    session_begin();
    $value = $_SESSION['_flash'][$key] ?? null;
    unset($_SESSION['_flash'][$key]);
    return $value;
}

/* ------------------------------------------------------------ users/admin */

/**
 * The logged-in user, or null: ['id' (users.id), 'email', 'display_name',
 * 'member_id' (members.id of the member with the same address, or null for a user who
 * is not a member), 'is_admin' (bool), 'create_surveys_allowed' (bool; both false
 * without a member), 'status', 'last_login_at']. Re-read from the database once per
 * request, so membership and rights are current; the address match is made in SQL
 * (see Users). A user whose member is disabled, or who was deleted, counts as logged out.
 */
function current_user(): ?array
{
    $cache = &current_user_cache();
    if ($cache['loaded']) {
        return $cache['user'];
    }
    if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[SS_SESSION_NAME])) {
        // No session cookie: nobody is logged in. Don't create a session
        // (no file in data/sessions/, no Set-Cookie) just to find that out.
        $cache = ['loaded' => true, 'user' => null];
        return null;
    }
    session_begin();
    $id = $_SESSION['user_id'] ?? null;
    $user = null;
    if (is_int($id) && db_configured()) {
        $user = Users::findActiveById($id);
        if ($user === null) {
            end_user_session(); // disabled or deleted meanwhile
        } elseif (password_changed_since_login($user['password_changed_at'] ?? null, $_SESSION)) {
            $user = null;
            end_user_session(); // password changed or reset elsewhere: this session ends
            flash('notice', 'login.password_changed_elsewhere');
        }
    }
    $cache = ['loaded' => true, 'user' => $user];
    return $user;
}

/**
 * True if the password was changed after this session signed in, so the
 * session must end. $changedAt is users.password_changed_at (UTC, or null);
 * the session's reference time is the password change made in this session
 * ('password_at'), else the login time. Pure function, so it is testable.
 */
function password_changed_since_login(?string $changedAt, array $session): bool
{
    if ($changedAt === null) {
        return false;
    }
    $changed = strtotime($changedAt . ' UTC');
    $since = $session['password_at'] ?? $session['login_at'] ?? null;
    return $changed !== false && (!is_int($since) || $changed > $since);
}

/** Per-request cache for current_user() (static, by reference). */
function &current_user_cache(): array
{
    static $cache = ['loaded' => false, 'user' => null];
    return $cache;
}

/** Forget the cached user, e.g. after login or logout. */
function reset_current_user(): void
{
    $cache = &current_user_cache();
    $cache = ['loaded' => false, 'user' => null];
}

/**
 * True only for a logged-in user whose member has the admin flag. Roles in
 * a survey (editor, participant) are separate, per-survey checks.
 */
function user_is_admin(?array $user): bool
{
    return $user !== null && ($user['is_admin'] ?? false) === true;
}

/**
 * True for a logged-in user who may create surveys: admins always, other
 * members only with the create_surveys_allowed flag (decision 9 in
 * docs/roles-and-invitations.md). Independent of any survey role.
 */
function user_can_create_surveys(?array $user): bool
{
    return user_is_admin($user) || ($user !== null && ($user['create_surveys_allowed'] ?? false) === true);
}

/**
 * Guard for admin-only pages: not logged in → 302 to the login page (with
 * next), logged in without the admin flag → 403. Returns the current user.
 */
function require_admin(): array
{
    $user = require_signed_in_user();
    if (!user_is_admin($user)) {
        header('Cache-Control: no-store');
        render('403', ['pageTitle' => tr('403.title'), 'noIndex' => true, 'noFollow' => true], 403);
        exit;
    }
    return $user;
}

/**
 * The members.id of the signed-in user, for the pages that act as a member (audit entries,
 * created_by). The pages that call this are behind require_admin() or require_survey_creator(),
 * which only let members through; a user without a member here is a bug, not a normal case,
 * so this throws instead of passing 0 or null on.
 */
function acting_member_id(array $user): int
{
    $id = $user['member_id'] ?? null;
    if (!is_int($id) || $id < 1) {
        throw new LogicException('This action needs a member.');
    }
    return $id;
}

/**
 * Guard for the survey pages of the signed-in area: like require_admin(), but
 * also open to members with the create_surveys_allowed flag
 * (user_can_create_surveys()). What such a member may do with a given survey is
 * decided separately by survey_can_edit().
 */
function require_survey_creator(): array
{
    $user = require_signed_in_user();
    if (!user_can_create_surveys($user)) {
        header('Cache-Control: no-store');
        render('403', ['pageTitle' => tr('403.title'), 'noIndex' => true, 'noFollow' => true], 403);
        exit;
    }
    return $user;
}

/** The signed-in user (a member or not); not logged in → 302 to the login page (with next). */
function require_signed_in_user(): array
{
    $user = current_user();
    if ($user === null) {
        header('Cache-Control: no-store'); // also when no session was started
        $next = request_path();
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
        if ($query !== '' && safe_next_path($next . '?' . $query) !== null) {
            $next .= '?' . $query; // only the member page's ?id=<number> passes
        }
        header('Location: ' . url('login') . '?next=' . rawurlencode($next), true, 302);
        exit;
    }
    return $user;
}

/**
 * A "next" value from a request, accepted only if it is a local URL of a
 * supported language: an admin page (/<lang>/admin or /<lang>/admin/<page>) or a
 * survey page (/<lang>/survey/<slug>, for surveys that need a login). The only
 * query string allowed is "?id=<number>" on the member and survey detail pages
 * (member, member-delete, survey-edit, survey-delete); any other query gives null.
 * Everything else (other hosts, "//host", backslashes, control characters, a
 * trailing newline) gives null. "\z" is used because "$" would accept a trailing "\n".
 */
function safe_next_path(mixed $next): ?string
{
    if (!is_string($next) || strlen($next) > 200) {
        return null;
    }
    // admin pages (the member and survey detail pages carry ?id=<number>), or a survey page /<lang>/survey/<slug>
    $admin = '/admin(?:/[a-z0-9-]+|/(?:member(?:-delete)?|survey-(?:edit|delete))\?id=[1-9][0-9]{0,9})?';
    $survey = '/survey/[a-z0-9-]{1,64}';
    if (preg_match('#^/([a-z]{2})(?:' . $admin . '|' . $survey . ')\z#', $next, $m) !== 1) {
        return null;
    }
    return in_array($m[1], locales(), true) ? $next : null;
}

/**
 * One-time notice (a translation key) left by an earlier request, or null.
 * Never starts a session for visitors without a session cookie, so public
 * pages stay cookie-free.
 */
function pending_notice(): ?string
{
    if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[SS_SESSION_NAME])) {
        return null;
    }
    $key = take_flash('notice');
    return is_string($key) ? $key : null;
}

/* ----------------------------------------------------------- throttling */

/**
 * Throttling identity of the client: REMOTE_ADDR only (forwarding headers
 * are ignored). IPv4 in full, IPv6 reduced to its /64 prefix.
 */
function client_ip_key(?string $remoteAddr = null): string
{
    $ip = $remoteAddr ?? (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return 'unknown';
    }
    if (strlen($bin) === 16) {
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return (string) inet_ntop(substr($bin, 12)); // IPv4-mapped
        }
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }
    return (string) inet_ntop($bin);
}

function auth_hmac(string $purpose, string $value): string
{
    $key = auth_key();
    if ($key === null) {
        throw new RuntimeException('app_key is required for login throttling.');
    }
    return hash_hmac('sha256', $purpose . "\0" . $value, $key);
}

/**
 * Throttling keys (type => HMAC). Without a valid e-mail only the IP key.
 * @return array<string, string>
 */
function throttle_keys(?string $email, string $ipKey): array
{
    $keys = ['ip' => auth_hmac('ip', $ipKey)];
    if ($email !== null) {
        $keys['pair'] = auth_hmac('pair', $email . "\n" . $ipKey);
        $keys['account'] = auth_hmac('account', $email);
    }
    return $keys;
}

/** True if any of the keys has reached its limit within the window. */
function is_throttled(array $keys): bool
{
    $window = auth_setting('window_minutes');
    foreach ($keys as $type => $hash) {
        if (LoginAttempts::countRecent($type, $hash, $window) >= auth_setting('max_attempts_' . $type)) {
            return true;
        }
    }
    return false;
}

/**
 * Record a failure for each key. Throttled requests never get here, so a key
 * reaches its limit exactly once per lockout: that moment is logged (no e-mail, no IP).
 */
function record_failure(array $keys): void
{
    LoginAttempts::record($keys);
    $window = auth_setting('window_minutes');
    foreach ($keys as $type => $hash) {
        if (LoginAttempts::countRecent($type, $hash, $window) === auth_setting('max_attempts_' . $type)) {
            app_log(sprintf('login throttled: key_type=%s key=%s window=%dmin', $type, substr($hash, 0, 12), $window));
        }
    }
}

/** Delete attempts older than 24 h on about 1 in 100 calls. */
function maybe_purge_attempts(): void
{
    if (random_int(1, 100) === 1) {
        LoginAttempts::purgeOlderThan(24);
    }
}

/**
 * Delete unused basic users (see Users::purgeUnusedBefore()) on about 1 in 100 calls, like the
 * other clean-ups here. A failing clean-up never stops the request it runs in.
 */
function maybe_purge_users(): void
{
    if (random_int(1, 100) === 1) {
        try {
            Users::purgeUnused();
        } catch (Throwable $e) {
            app_log('purging unused users failed: ' . $e->getMessage());
        }
    }
}

/* ------------------------------------------------------------- passwords */

/** null if acceptable, else 'too_short', 'too_long' or 'invalid'. */
function validate_new_password(string $password): ?string
{
    if (!mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")) {
        return 'invalid';
    }
    if (strlen($password) > SS_PASSWORD_MAX_BYTES) {
        return 'too_long';
    }
    if (mb_strlen($password, 'UTF-8') < SS_PASSWORD_MIN_CHARS) {
        return 'too_short';
    }
    return null;
}

/**
 * Hash used for password_verify() when there is no real hash to check, so
 * unknown and known accounts take about the same time. Generated at runtime
 * with the current PASSWORD_DEFAULT cost and cached in data/, so failure
 * paths cost one verify, not an extra hash.
 */
function dummy_password_hash(): string
{
    static $hash = null;
    if (is_string($hash)) {
        return $hash;
    }
    $valid = static fn (string $h): bool => !empty(password_get_info($h)['algo'])
        && !password_needs_rehash($h, PASSWORD_DEFAULT);

    $file = SS_ROOT . '/data/.dummy-hash';
    $stored = is_file($file) ? trim((string) @file_get_contents($file)) : '';
    if ($stored !== '' && $valid($stored)) {
        return $hash = $stored;
    }

    $created = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    if (!$valid($created)) {
        throw new RuntimeException('Could not create a valid dummy password hash.');
    }
    // Not cached: still correct, only slower on failure paths. Logging is
    // sampled (about 1 in 100 calls) because there is nowhere to keep a counter.
    if (!write_file_atomic($file, $created . "\n", 0600) && random_int(1, 100) === 1) {
        app_log('cannot cache dummy password hash in data/ (directory not writable?)');
    }
    return $hash = $created;
}

/**
 * Write a file atomically: temp file in the same directory with $mode,
 * then rename over the target. Returns false on any failure.
 */
function write_file_atomic(string $file, string $content, int $mode): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $fh = @fopen($tmp, 'xb');
    if ($fh === false) {
        return false;
    }
    if (function_exists('chmod')) { // some hosts disable it
        @chmod($tmp, $mode); // before any content is written
    }
    $ok = fwrite($fh, $content) === strlen($content);
    $ok = fclose($fh) && $ok;
    if (!$ok || !@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/* ----------------------------------------------------------------- login */

/**
 * Try to log in. Returns 'ok', 'failed', 'throttled' or 'unavailable'.
 * Unknown e-mail, wrong password, disabled member and invalid or overlong
 * input all return 'failed' and take about the same time.
 */
function attempt_login(mixed $emailInput, mixed $passwordInput): string
{
    if (!auth_available()) {
        return 'unavailable';
    }
    session_begin();
    maybe_purge_attempts();
    maybe_purge_users();

    $email = is_string($emailInput) && strlen($emailInput) <= SS_EMAIL_MAX_BYTES
        ? Members::validEmail($emailInput) : null; // ASCII only; anything else counts as invalid
    $password = is_string($passwordInput) && $passwordInput !== ''
        && strlen($passwordInput) <= SS_PASSWORD_MAX_BYTES ? $passwordInput : null;

    $keys = throttle_keys($email, client_ip_key());
    if (is_throttled($keys)) {
        return 'throttled';
    }

    $user = $email !== null && $password !== null ? Users::findByEmail($email) : null;
    if ($user !== null && $user['email'] !== $email) {
        $user = null; // defence in depth: only an exact match counts, else treat as unknown
    }
    if ($user !== null) {
        // status is the member's: a disabled member cannot log in
        $ok = password_verify($password, (string) $user['password_hash']) && $user['status'] === 'active';
    } else {
        password_verify($password ?? '', dummy_password_hash());
        $ok = false;
    }

    if (!$ok) {
        record_failure($keys); // only the IP key if the e-mail was invalid
        return 'failed';
    }

    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        Users::rehashPassword($user['id'], password_hash($password, PASSWORD_DEFAULT));
    }
    LoginAttempts::clear(['pair' => $keys['pair'], 'account' => $keys['account']]);
    Users::touchLogin($user['id']);

    session_regenerate_id(true);
    $now = time();
    $_SESSION = ['user_id' => $user['id'], 'login_at' => $now, 'last_seen' => $now];
    reset_current_user();
    return 'ok';
}

/** Log out: empty and destroy the session, expire the cookie. */
function logout_user(): void
{
    session_begin();
    $_SESSION = [];
    session_destroy();
    setcookie(SS_SESSION_NAME, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => session_cookie_secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    reset_current_user();
}

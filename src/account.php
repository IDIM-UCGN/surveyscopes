<?php

declare(strict_types=1);

/*
 * Account functions for signed-in users and password reset by e-mail.
 * Requires src/bootstrap.php (auth, mail, repositories).
 */

/* --------------------------------------------------------- site address */

/** Host (and optional port) of a site address: a DNS name, an IPv4 address or an IPv6 literal. */
const SS_HOST_PATTERN = '/\A(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])(?::\d{1,5})?\z/';

function host_is_valid(string $host): bool
{
    return preg_match(SS_HOST_PATTERN, $host) === 1;
}

/**
 * Origin of the current request ("https://host[:port]"), or null if the Host
 * header is missing or malformed. Used only to *suggest* the site address to
 * an admin (setup page); it is never saved or used for a link by itself.
 */
function request_origin(): ?string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!host_is_valid($host)) {
        return null;
    }
    $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https://' : 'http://') . $host;
}

/**
 * A site address in its normal form ("http(s)://host[:port]", lower case, no
 * trailing slash), or null. Same host rules as request_origin(); no path,
 * query, fragment, user information, spaces or control characters.
 */
function valid_base_url(mixed $value): ?string
{
    // Only plain spaces around the value are ignored; a tab, line break or any other control character makes it invalid.
    if (!is_string($value) || preg_match('#\A(https?)://([^/\s]+)/?\z#i', trim($value, ' '), $m) !== 1) {
        return null;
    }
    $host = strtolower($m[2]);
    return host_is_valid($host) ? strtolower($m[1]) . '://' . $host : null;
}

/**
 * Site address for links in e-mails: config base_url (config/instance.php,
 * config/secrets.php or config/local.php) and nothing else. It is not stored
 * in the database, not editable on any page and never derived from a request,
 * because a forged Host header would otherwise put an attacker's address into
 * a link. Null if it is not set or not a valid site address (a malformed
 * value is logged once and ignored); code that mails a link must then send
 * nothing (see mail_link_base()).
 */
function trusted_base_url(): ?string
{
    $config = config('base_url');
    if (!is_string($config) || trim($config) === '') {
        return null;
    }
    $valid = valid_base_url($config);
    if ($valid === null) {
        mail_log_once('config base_url is not a valid site address (http(s)://host[:port], no path); it is ignored');
    }
    return $valid;
}

/**
 * The site address for a link that is about to be mailed. If there is none,
 * logs once per request why (naming $purpose) and returns null: the caller
 * must not send, the same way send_mail() fails closed without a sender.
 */
function mail_link_base(string $purpose): ?string
{
    $base = trusted_base_url();
    if ($base === null) {
        mail_log_once($purpose . ': no site address (base_url) is configured, nothing was sent. Set base_url in config/local.php (or instance.php, secrets.php).');
    }
    return $base;
}
/* ------------------------------------------------------------ sign-in */

/**
 * Guard for pages of any signed-in member: not signed in → 302 to the login
 * page. Returns the current user.
 */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        header('Cache-Control: no-store');
        header('Location: ' . url('login'), true, 302);
        exit;
    }
    return $user;
}

/* ------------------------------------------------------- password change */

/**
 * Change the password of the signed-in $user. Returns 'done', or the problem:
 * wrong_current, throttled, mismatch, too_short, too_long, invalid.
 * Wrong current passwords count like failed logins. Other sessions of the
 * account end; this one stays signed in.
 */
function password_change(array $user, mixed $current, mixed $new, mixed $repeat): string
{
    $keys = throttle_keys((string) $user['email'], client_ip_key());
    if (is_throttled($keys)) {
        return 'throttled';
    }
    $account = Users::findByEmail((string) $user['email']);
    $ok = $account !== null && is_string($current) && $current !== ''
        && strlen($current) <= SS_PASSWORD_MAX_BYTES
        && password_verify($current, (string) $account['password_hash']);
    if (!$ok) {
        record_failure($keys);
        return 'wrong_current';
    }
    if (!is_string($new) || !is_string($repeat) || $new !== $repeat) {
        return 'mismatch';
    }
    $problem = validate_new_password($new);
    if ($problem !== null) {
        return $problem;
    }
    Users::setPassword((int) $account['id'], password_hash($new, PASSWORD_DEFAULT));
    PasswordResets::deleteForUser((int) $account['id']);
    session_regenerate_id(true);
    $_SESSION['password_at'] = time();
    reset_current_user();
    return 'done';
}

/* -------------------------------------------------------- password reset */

/**
 * Handle a "forgot password" request. Returns 'sent' for every address,
 * known or not (the page shows one neutral message), or 'throttled' /
 * 'unavailable'. A link is mailed only to an active account, and only if a
 * trusted site address and a sender are known.
 */
function password_reset_request(mixed $emailInput): string
{
    if (!auth_available()) {
        return 'unavailable';
    }
    $email = is_string($emailInput) && strlen($emailInput) <= SS_EMAIL_MAX_BYTES
        ? Members::validEmail($emailInput) : null;

    // Requests (not only failures) count, per client address and per e-mail address.
    $hashes = [auth_hmac('reset-ip', client_ip_key())];
    if ($email !== null) {
        $hashes[] = auth_hmac('reset-account', $email);
    }
    $window = auth_setting('window_minutes');
    foreach ($hashes as $hash) {
        if (LoginAttempts::countRecent('reset', $hash, $window) >= auth_setting('max_attempts_reset')) {
            return 'throttled';
        }
    }
    foreach ($hashes as $hash) {
        LoginAttempts::record(['reset' => $hash]);
    }
    if (random_int(1, 100) === 1) {
        PasswordResets::purgeOlderThan(24);
    }

    $account = $email !== null ? Users::findByEmail($email) : null;
    if ($account === null || $account['status'] !== 'active' || $account['email'] !== $email) {
        return 'sent';
    }
    $base = mail_link_base('password reset');
    if ($base === null) {
        return 'sent'; // the page shows its neutral message either way
    }

    $token = bin2hex(random_bytes(32));
    $minutes = auth_setting('reset_link_minutes');
    PasswordResets::create((int) $account['id'], hash('sha256', $token), $minutes);
    $replace = ['{site}' => site_name(), '{link}' => $base . url('password-reset') . '?token=' . $token, '{minutes}' => (string) $minutes];
    send_mail($email, tr('reset.mail_subject', $replace), tr('reset.mail_body', $replace));
    return 'sent';
}

/** The open reset link for a token from an e-mail: ['id', 'user_id'], or null. */
function password_reset_lookup(mixed $token): ?array
{
    if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1 || !db_configured()) {
        return null;
    }
    return PasswordResets::findValid(hash('sha256', $token));
}

/**
 * Set a new password with a reset token. Returns 'done', or the problem:
 * invalid_link, mismatch, too_short, too_long, invalid. The link can be used
 * once; all sessions of the account end and its login lockout is lifted.
 */
function password_reset_complete(mixed $token, mixed $password, mixed $repeat): string
{
    $reset = password_reset_lookup($token);
    $account = $reset !== null ? Users::findActiveById($reset['user_id']) : null;
    if ($reset === null || $account === null) {
        return 'invalid_link';
    }
    if (!is_string($password) || !is_string($repeat) || $password !== $repeat) {
        return 'mismatch';
    }
    $problem = validate_new_password($password);
    if ($problem !== null) {
        return $problem;
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!PasswordResets::consume($reset['id'])) {
            $pdo->rollBack();
            return 'invalid_link';
        }
        Users::setPassword($reset['user_id'], $hash);
        PasswordResets::deleteForUser($reset['user_id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    LoginAttempts::clear(['account' => auth_hmac('account', (string) $account['email'])]);
    return 'done';
}

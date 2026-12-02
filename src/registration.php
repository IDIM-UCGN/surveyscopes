<?php

declare(strict_types=1);

/*
 * Open registration with e-mail verification: a person enters a name and an
 * address, receives a link, and sets a password after proving control of the
 * mailbox. Requires src/bootstrap.php (auth, mail, account, repositories).
 *
 * Same control flow as password reset in account.php (throttling by IP and
 * address, one neutral answer, hash-only token storage, the raw token moved
 * into the session by register-confirm.php, one transaction to finish).
 * The link is built from the configured base_url only (mail_link_base());
 * without it no token is created and nothing is sent.
 */

/** Registration needs the same things as signing in: a database and an app_key. */
function registration_available(): bool
{
    return auth_available();
}

/**
 * Handle the registration form. Returns 'sent' for every address that is
 * valid (the page shows one neutral message), or 'invalid_email',
 * 'invalid_name', 'throttled', 'unavailable'.
 *
 *  - no member, or an active member without an account: a link is mailed
 *    (a new request replaces the older link of that address);
 *  - an address with an account: a different mail that points to the login
 *    page, no token;
 *  - a disabled member: nothing is sent.
 * Without a trusted site address (base_url) no token is created and nothing is
 * sent; the answer is the same and the reason is logged.
 */
function registration_request(string $name, string $email, string $locale): string
{
    if (!registration_available()) {
        return 'unavailable';
    }
    $address = strlen($email) <= SS_EMAIL_MAX_BYTES ? Members::validEmail($email) : null;
    if ($address === null) {
        return 'invalid_email';
    }
    try {
        $displayName = Members::cleanDisplayName($name);
    } catch (InvalidArgumentException) {
        return 'invalid_name';
    }
    if ($displayName === null) {
        return 'invalid_name';
    }

    // Requests (not only failures) count, per client address and per e-mail address.
    $limits = [
        auth_hmac('register-ip', client_ip_key()) => auth_setting('max_attempts_register_ip'),
        auth_hmac('register-email', $address) => auth_setting('max_attempts_register'),
    ];
    $window = auth_setting('window_minutes');
    foreach ($limits as $hash => $max) {
        if (LoginAttempts::countRecent('register', (string) $hash, $window) >= $max) {
            return 'throttled';
        }
    }
    foreach (array_keys($limits) as $hash) {
        LoginAttempts::record(['register' => (string) $hash]);
    }
    if (random_int(1, 100) === 1) {
        RegistrationTokens::purgeOlderThan(24);
    }

    $base = mail_link_base('registration');
    if ($base === null) {
        return 'sent'; // no token, no mail; the page shows its neutral message either way
    }
    $locale = in_array($locale, locales(), true) ? $locale : default_locale();
    if (!isset($GLOBALS['ss_strings']) || lang() !== $locale) {
        set_locale($locale); // the mail is written in the language of the page
    }

    $account = Users::findByEmail($address);
    if ($account !== null) {
        if ($account['status'] === 'active') {
            $replace = ['{site}' => site_name(), '{link}' => $base . url('login', $locale)];
            send_mail($address, tr('register.mail_registered_subject', $replace), tr('register.mail_registered_body', $replace));
        }
        return 'sent';
    }
    $member = Members::findByEmail($address);
    if ($member !== null && $member['status'] !== 'active') {
        return 'sent';
    }

    $token = bin2hex(random_bytes(32));
    $hours = auth_setting('register_link_hours');
    RegistrationTokens::create($address, hash('sha256', $token), $displayName, $hours);
    $replace = [
        '{site}' => site_name(),
        '{link}' => $base . url('register-confirm', $locale) . '?token=' . $token,
        '{hours}' => (string) $hours,
    ];
    if (!send_mail($address, tr('register.mail_subject', $replace), tr('register.mail_body', $replace))) {
        RegistrationTokens::deleteForEmail($address); // no open link for a mail that was not sent
    }
    return 'sent';
}

/**
 * The open registration link for a token from an e-mail:
 * ['id', 'email', 'display_name'], or null. Does not use it up.
 */
function registration_check_token(string $token): ?array
{
    if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1 || !db_configured()) {
        return null;
    }
    return RegistrationTokens::findValid(hash('sha256', $token));
}

/**
 * Set the password for an open link ($tokenId from registration_check_token())
 * and create the account. Returns 'done', or the problem: invalid_link,
 * mismatch, too_short, too_long, invalid.
 *
 * In one transaction the link is used up (it works once), then either the
 * existing member of the address without an account is claimed (its admin
 * flag, survey permission and status stay as they are; a name is added only if
 * it has none) or a new member without any flags is created, and the account
 * is linked to it. A disabled member, or one that got an account meanwhile,
 * ends as 'invalid_link'.
 */
function registration_complete(int $tokenId, string $password, string $repeat): string
{
    if ($password !== $repeat) {
        return 'mismatch';
    }
    $problem = validate_new_password($password);
    if ($problem !== null) {
        return $problem;
    }
    // Hash before the transaction, so no row stays locked while bcrypt runs.
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $link = RegistrationTokens::findValidByIdForUpdate($tokenId);
        if ($link === null || !RegistrationTokens::consume($tokenId)) {
            $pdo->rollBack();
            return 'invalid_link';
        }
        $member = Members::findByEmailForUpdate($link['email']);
        if ($member === null) {
            $memberId = Members::create($link['email'], false, null, $link['display_name']);
        } elseif ($member['status'] !== 'active' || Users::findIdByMemberIdForUpdate((int) $member['id']) !== null) {
            $pdo->commit(); // the link stays used up
            return 'invalid_link';
        } else {
            $memberId = (int) $member['id'];
            if ($member['display_name'] === null && $link['display_name'] !== null) {
                Members::setDisplayName($memberId, $link['display_name']);
            }
        }
        Users::create($memberId, $hash);
        Members::markClaimed($memberId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return 'done';
}

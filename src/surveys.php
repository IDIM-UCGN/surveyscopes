<?php

declare(strict_types=1);

/*
 * Survey helpers: permission check, text cleaning, the form token and the
 * throttle of anonymous submissions. SQL lives in src/repositories/.
 */

/** Characters; an answer is stored in a TEXT column. */
const SS_ANSWER_MAX = 5000;

/** Anonymous survey forms carry a signed token for this long (no session, no cookie). */
const SS_SURVEY_FORM_SECONDS = 43200;

/**
 * May this signed-in user (current_user(); in practice a member) edit or delete this survey?
 * Every edit or delete action of the survey admin pages asks this, not only
 * the list. For now: the creator, and admins (they may edit every survey,
 * docs/roles-and-invitations.md §3). When per-survey roles (editors) exist, only
 * this function changes.
 */
function survey_can_edit(?array $user, array $survey): bool
{
    if ($user === null) {
        return false;
    }
    // created_by is a member; a user without a member never matches
    return user_is_admin($user) || ($user['member_id'] ?? null) === (int) ($survey['created_by'] ?? -1);
}

/**
 * Single-line text as stored: control and invisible formatting characters
 * replaced, white space collapsed, trimmed; null if empty. Throws
 * InvalidArgumentException for invalid UTF-8 or more than $max characters.
 */
function survey_clean_line(?string $value, int $max): ?string
{
    if ($value === null) {
        return null;
    }
    if (!mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Invalid text (not UTF-8).');
    }
    $value = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value)));
    if ($value === '') {
        return null;
    }
    if (mb_strlen($value, 'UTF-8') > $max) {
        throw new InvalidArgumentException('Text too long (at most ' . $max . ' characters).');
    }
    return $value;
}

/** Multi-line text: line breaks are kept (CRLF becomes LF), other control characters become spaces. Same errors as survey_clean_line(). */
function survey_clean_text(?string $value, int $max): ?string
{
    if ($value === null) {
        return null;
    }
    if (!mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Invalid text (not UTF-8).');
    }
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = trim((string) preg_replace('/[^\P{C}\n]+/u', ' ', $value));
    if ($value === '') {
        return null;
    }
    if (mb_strlen($value, 'UTF-8') > $max) {
        throw new InvalidArgumentException('Text too long (at most ' . $max . ' characters).');
    }
    return $value;
}

/**
 * Form token of an anonymous survey: expiry time and an HMAC over slug and
 * expiry, made with app_key. It stands in for the session CSRF token because
 * visitors of anonymous surveys get no cookie. Null without a usable app_key.
 */
function survey_form_token(string $slug): ?string
{
    if (auth_key() === null) {
        return null;
    }
    $expires = time() + SS_SURVEY_FORM_SECONDS;
    return $expires . '.' . auth_hmac('survey-form', $slug . '|' . $expires);
}

/** True if $token is a valid, unexpired token for this survey. */
function survey_form_verify(string $slug, mixed $token): bool
{
    if (!is_string($token) || auth_key() === null || preg_match('/\A(\d{1,12})\.([0-9a-f]{64})\z/', $token, $m) !== 1) {
        return false;
    }
    return (int) $m[1] > time() && hash_equals(auth_hmac('survey-form', $slug . '|' . $m[1]), $m[2]);
}

/**
 * Count one anonymous submission attempt of this client and say whether the
 * limit (auth.max_attempts_survey_ip per auth.window_minutes) was reached before
 * it. Every attempt counts, successful or not. Needs app_key.
 */
function survey_submission_throttled(): bool
{
    $hash = auth_hmac('survey-ip', client_ip_key());
    if (LoginAttempts::countRecent('survey', $hash, auth_setting('window_minutes')) >= auth_setting('max_attempts_survey_ip')) {
        return true;
    }
    LoginAttempts::record(['survey' => $hash]);
    return false;
}

/** The locale a survey is shown in: the page language if the survey has a translation for it, else its default locale. */
function survey_display_locale(array $survey, array $translations, string $pageLocale): string
{
    return isset($translations[$pageLocale]) ? $pageLocale : (string) $survey['default_locale'];
}

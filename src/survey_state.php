<?php

declare(strict_types=1);

/*
 * The state of a paged survey (a survey with rules is answered one page per request, see survey.php).
 * Visitors of anonymous surveys have no cookie and no session, so what they have answered so far travels in
 * a signed hidden field of the form, `_state`, instead of being stored on the server.
 *
 *   _state = base64url(json) . "." . hmac
 *   json   = {"v":1, "exp":<unix time>, "page":<id of the page that is shown>, "a":{"<question id>": "<text>" | ["<key>", ...]}}
 *   hmac   = auth_hmac('survey-state-v1', <slug> . "|" . <user id, 0 if anonymous> . "|" . base64url(json))
 *
 * The slug and the user are part of the signature, not of the json: a state cannot be used for another survey
 * or by another signed-in user. The answers in it are those survey_validate_answers() produced, so they are
 * already cleaned. Nothing else is in it: which pages apply, which page is next and "Page N of M" are worked out
 * again from the answers on every request, never remembered (rules and layout may change in between).
 *
 * It is signed, not encrypted: the respondent can read their own answers in the page source, like any form value.
 * The json is capped at SS_SURVEY_STATE_MAX bytes; a state that would be larger is not made (the caller refuses
 * to go on), and one that arrives larger is not looked at.
 */

/** Context string of the signature; a change of the format changes it (and the version in the json). */
const SS_SURVEY_STATE_CONTEXT = 'survey-state-v1';
const SS_SURVEY_STATE_VERSION = 1;
/** The largest json (bytes) a state may carry. */
const SS_SURVEY_STATE_MAX = 65536;

function survey_state_b64_encode(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function survey_state_b64_decode(string $text): ?string
{
    if ($text === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $text) !== 1 || strlen($text) % 4 === 1) {
        return null;
    }
    $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
    return $raw === false ? null : $raw;
}

/**
 * Make the state field value, or null if it cannot be made: no app_key, or the json would be over the cap
 * (the caller then refuses to go on and says so, nothing is cut off).
 *
 * @param array<int, string|list<string>> $answers question id => stored answer
 */
function survey_state_encode(string $slug, int $userId, int $pageId, array $answers, ?int $now = null): ?string
{
    if (auth_key() === null) {
        return null;
    }
    $json = json_encode(
        ['v' => SS_SURVEY_STATE_VERSION, 'exp' => ($now ?? time()) + SS_SURVEY_FORM_SECONDS, 'page' => $pageId, 'a' => (object) $answers],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($json === false || strlen($json) > SS_SURVEY_STATE_MAX) {
        return null;
    }
    $payload = survey_state_b64_encode($json);
    return $payload . '.' . auth_hmac(SS_SURVEY_STATE_CONTEXT, $slug . '|' . $userId . '|' . $payload);
}

/**
 * The state of a field value, or null if there is none to trust: not a string, too large, a wrong signature
 * (another survey, another user, a changed byte), expired, or not the shape this code writes.
 *
 * @return array{page: int, answers: array<int, string|list<string>>}|null
 */
function survey_state_decode(string $slug, int $userId, mixed $raw, ?int $now = null): ?array
{
    // the signature is checked on the raw text before anything is decoded; the length limit comes first so a huge
    // field costs nothing (base64 makes the json a third longer; 128 is the signature, the dot and some room)
    if (!is_string($raw) || auth_key() === null || strlen($raw) > intdiv(SS_SURVEY_STATE_MAX * 4, 3) + 128
        || preg_match('/\A([A-Za-z0-9_-]+)\.([0-9a-f]{64})\z/', $raw, $m) !== 1
        || !hash_equals(auth_hmac(SS_SURVEY_STATE_CONTEXT, $slug . '|' . $userId . '|' . $m[1]), $m[2])) {
        return null;
    }
    $json = survey_state_b64_decode($m[1]);
    if ($json === null || strlen($json) > SS_SURVEY_STATE_MAX) {
        return null;
    }
    $data = json_decode($json, true, 4);
    if (!is_array($data) || ($data['v'] ?? null) !== SS_SURVEY_STATE_VERSION || !is_int($data['exp'] ?? null) || $data['exp'] <= ($now ?? time())
        || !is_int($data['page'] ?? null) || $data['page'] < 0 || !is_array($data['a'] ?? null)) {
        return null;
    }
    $answers = [];
    foreach ($data['a'] as $id => $answer) {
        if (!is_int($id) && preg_match('/\A[0-9]{1,10}\z/', (string) $id) !== 1) {
            return null;
        }
        if (is_array($answer)) {
            if (!array_is_list($answer) || count($answer) > 500) {
                return null;
            }
            foreach ($answer as $key) {
                if (!is_string($key) || strlen($key) > 200) {
                    return null;
                }
            }
        } elseif (!is_string($answer)) {
            return null;
        }
        $answers[(int) $id] = $answer;
    }
    return ['page' => $data['page'], 'answers' => $answers];
}

<?php

declare(strict_types=1);

/*
 * Audit log of the member administration. One small function per kind of
 * event, each storing only member ids and fixed values (booleans, the two
 * status words, the names of profile fields). No e-mail address, name or
 * other free text ever goes into the log, and profile_changed lists which
 * fields changed, never what they contain.
 *
 * Writing an entry must never undo or block the action it records: a failure
 * is logged with app_log() and swallowed. Call these after the change has
 * been committed.
 */

/** The target type of every member-administration entry. */
const SS_AUDIT_MEMBER = 'member';

function audit_member_created(?int $actorMemberId, int $memberId, bool $isAdmin, bool $createSurveysAllowed): void
{
    audit_write($actorMemberId, 'member_created', $memberId, [
        'is_admin' => $isAdmin,
        'create_surveys_allowed' => $createSurveysAllowed,
    ]);
}

function audit_member_deleted(?int $actorMemberId, int $memberId): void
{
    audit_write($actorMemberId, 'member_deleted', $memberId, null);
}

function audit_admin_flag_changed(?int $actorMemberId, int $memberId, bool $to): void
{
    audit_write($actorMemberId, 'admin_flag_changed', $memberId, ['to' => $to]);
}

function audit_create_surveys_allowed_changed(?int $actorMemberId, int $memberId, bool $to): void
{
    audit_write($actorMemberId, 'create_surveys_allowed_changed', $memberId, ['to' => $to]);
}

/** Only that the name changed, never the old or new name. */
function audit_display_name_changed(?int $actorMemberId, int $memberId): void
{
    audit_write($actorMemberId, 'display_name_changed', $memberId, null);
}

/** $to is 'active' or 'disabled'; anything else is not recorded. */
function audit_member_status_changed(?int $actorMemberId, int $memberId, string $to): void
{
    if (!in_array($to, Members::STATUSES, true)) {
        app_log('audit: ignored unknown status');
        return;
    }
    audit_write($actorMemberId, 'member_status_changed', $memberId, ['to' => $to]);
}

/**
 * $changedFields: names of the profile fields that changed. Only names from
 * MemberProfiles::FIELDS are kept; the values are not passed in at all.
 * Nothing is written if no (known) field remains.
 */
function audit_profile_changed(?int $actorMemberId, int $memberId, array $changedFields): void
{
    $fields = array_values(array_filter(
        MemberProfiles::FIELDS,
        static fn (string $field): bool => in_array($field, $changedFields, true)
    ));
    if ($fields === []) {
        return;
    }
    audit_write($actorMemberId, 'profile_changed', $memberId, ['fields' => $fields]);
}

/** The single place that writes; never throws. */
function audit_write(?int $actorMemberId, string $action, int $memberId, ?array $details): void
{
    try {
        AuditLog::add($actorMemberId, $action, SS_AUDIT_MEMBER, $memberId, $details);
    } catch (Throwable $e) {
        // The administration action stands; only the record is lost, and the log says so.
        app_log(sprintf('audit entry %s for member %d could not be written: %s', $action, $memberId, $e::class));
    }
}

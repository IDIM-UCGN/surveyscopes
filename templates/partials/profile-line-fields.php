<?php

declare(strict_types=1);

/*
 * The single-line profile fields of a member (everything but the administrator-only notes),
 * for admin/member-add and admin/member. Title is a list; the other fields are free text.
 * @var array<string, string> $profile field => value ('' if empty), see MemberProfiles::LINE_FIELDS
 */
foreach (MemberProfiles::LINE_FIELDS as $field):
    $value = (string) ($profile[$field] ?? '');
?>
                <div class="mb-3">
                    <label class="form-label" for="profile-<?= e($field) ?>"><?= t('members.profile.' . $field) ?></label>
<?php if ($field === 'title'): ?>
                    <select class="form-select" id="profile-title" name="profile_title">
                        <option value=""<?= $value === '' ? ' selected' : '' ?>><?= t('members.profile.title_none') ?></option>
<?php foreach (MemberProfiles::TITLES as $title): ?>
                        <option value="<?= e($title) ?>"<?= $value === $title ? ' selected' : '' ?>><?= e($title) ?></option>
<?php endforeach; ?>
<?php if ($value !== '' && !in_array($value, MemberProfiles::TITLES, true)): ?>
                        <option value="<?= e($value) ?>" selected><?= e($value) ?> (<?= t('members.profile.title_legacy') ?>)</option>
<?php endif; ?>
                    </select>
<?php else: ?>
                    <input class="form-control" type="text" id="profile-<?= e($field) ?>" name="profile_<?= e($field) ?>" value="<?= e($value) ?>" maxlength="255" autocomplete="off">
<?php endif; ?>
                </div>
<?php endforeach; ?>

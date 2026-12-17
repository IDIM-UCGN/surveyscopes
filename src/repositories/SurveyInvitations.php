<?php

declare(strict_types=1);

/**
 * Invitation lists of invited-only surveys (migration 0010): which members may answer.
 * A signed-in user counts as invited if the member with their address is on the list.
 */
final class SurveyInvitations
{
    /** Members on the list, by name: ['member_id', 'email', 'display_name', 'created_by', 'has_account']. */
    public static function listForSurvey(int $surveyId): array
    {
        $stmt = db()->prepare('SELECT m.id AS member_id, m.email, m.display_name, m.created_by,
                (EXISTS (SELECT 1 FROM users u WHERE u.email = m.email)) AS has_account
            FROM survey_invitations i JOIN members m ON m.id = i.member_id
            WHERE i.survey_id = ?
            ORDER BY COALESCE(m.display_name, m.email), m.email');
        $stmt->execute([$surveyId]);
        return array_map(static fn (array $r): array => [
            'member_id' => (int) $r['member_id'],
            'email' => (string) $r['email'],
            'display_name' => $r['display_name'] === null ? null : (string) $r['display_name'],
            'created_by' => $r['created_by'] === null ? null : (int) $r['created_by'],
            'has_account' => (int) $r['has_account'] === 1,
        ], $stmt->fetchAll());
    }

    /** How many members are on the list. */
    public static function count(int $surveyId): int
    {
        $stmt = db()->prepare('SELECT COUNT(*) FROM survey_invitations WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return (int) $stmt->fetchColumn();
    }

    /** Empty the list (a survey stops being invited-only); returns how many were removed. */
    public static function clear(int $surveyId): int
    {
        $stmt = db()->prepare('DELETE FROM survey_invitations WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return $stmt->rowCount();
    }

    /** Member ids on the list. */
    public static function memberIds(int $surveyId): array
    {
        $stmt = db()->prepare('SELECT member_id FROM survey_invitations WHERE survey_id = ?');
        $stmt->execute([$surveyId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public static function isInvited(int $surveyId, int $memberId): bool
    {
        $stmt = db()->prepare('SELECT 1 FROM survey_invitations WHERE survey_id = ? AND member_id = ?');
        $stmt->execute([$surveyId, $memberId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Put a member on the list; true if added, false if they were on it already. */
    public static function add(int $surveyId, int $memberId, ?int $invitedBy): bool
    {
        $stmt = db()->prepare('INSERT IGNORE INTO survey_invitations (survey_id, member_id, invited_by, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$surveyId, $memberId, $invitedBy, db_now()]);
        return $stmt->rowCount() === 1;
    }

    /** Take a member off the list; their response, if any, stays. */
    public static function remove(int $surveyId, int $memberId): bool
    {
        $stmt = db()->prepare('DELETE FROM survey_invitations WHERE survey_id = ? AND member_id = ?');
        $stmt->execute([$surveyId, $memberId]);
        return $stmt->rowCount() === 1;
    }
}

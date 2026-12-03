<?php

declare(strict_types=1);

/**
 * The audit log table (migration 0005). Only src/audit.php writes to it, with
 * fixed actions and details; nothing here takes free text from a request.
 */
final class AuditLog
{
    /** Append one entry. $details is encoded as JSON (null stays NULL). */
    public static function add(?int $actorMemberId, string $action, string $targetType, ?int $targetId, ?array $details): void
    {
        $now = db_now();
        db()->prepare('INSERT INTO audit_log (actor_member_id, action, target_type, target_id, details, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $actorMemberId, $action, $targetType, $targetId,
                $details === null ? null : json_encode($details, JSON_THROW_ON_ERROR),
                $now, $now,
            ]);
    }

    /**
     * Newest entries first, optionally for one target. Rows: id, actor_member_id,
     * action, target_type, target_id, details (decoded array or null), created_at.
     */
    public static function recent(int $limit = 50, ?string $targetType = null, ?int $targetId = null): array
    {
        $sql = 'SELECT id, actor_member_id, action, target_type, target_id, details, created_at FROM audit_log';
        $params = [];
        if ($targetType !== null && $targetId !== null) {
            $sql .= ' WHERE target_type = ? AND target_id = ?';
            $params = [$targetType, $targetId];
        }
        $stmt = db()->prepare($sql . ' ORDER BY id DESC LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $decoded = $row['details'] === null ? null : json_decode((string) $row['details'], true);
            return [
                'id' => (int) $row['id'],
                'actor_member_id' => $row['actor_member_id'] === null ? null : (int) $row['actor_member_id'],
                'action' => (string) $row['action'],
                'target_type' => (string) $row['target_type'],
                'target_id' => $row['target_id'] === null ? null : (int) $row['target_id'],
                'details' => is_array($decoded) ? $decoded : null,
                'created_at' => (string) $row['created_at'],
            ];
        }, $stmt->fetchAll());
    }
}

<?php
/** Append-only audit trail (spec §9/§10). DB triggers block UPDATE/DELETE. */
final class Audit
{
    public static function log(string $action, string $entity, ?int $recordId, array $context = []): void
    {
        $actorId = Auth::id();
        $actorRole = Auth::role();
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        Database::exec(
            'INSERT INTO audit_logs (actor_id, actor_role, action, entity, record_id, context, ip, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
            'isssiss',
            [$actorId, $actorRole, $action, $entity, $recordId, $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : null, $ip]
        );
    }

    /** For system actions performed by CLI scripts (actor may be absent). */
    public static function system(string $action, string $entity, ?int $recordId, array $context = []): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        Database::exec(
            'INSERT INTO audit_logs (actor_id, actor_role, action, entity, record_id, context, ip, created_at)
             VALUES (NULL, ?, ?, ?, ?, ?, ?, NOW())',
            'sssiss',
            ['system', $action, $entity, $recordId, $context ? json_encode($context, JSON_UNESCAPED_UNICODE) : null, $ip]
        );
    }

    /** Maps raw audit_logs rows (with users join) to the field names the admin/HOD audit tables render. */
    public static function present(array $rows): array
    {
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $ctx = $r['context'] ? json_decode($r['context'], true) : null;
            $r['context'] = $ctx;
            $r['actor_login_id'] = $r['login_id'] ?? null;
            $r['entity_type'] = $r['entity'];
            $r['entity_id'] = $r['record_id'];
            $r['ip_address'] = $r['ip'] ?? null;
            $r['summary_json'] = $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : null;
            $parts = [];
            if (is_array($ctx)) {
                foreach ($ctx as $k => $v) {
                    $parts[] = $k . ': ' . (is_scalar($v) || $v === null ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
                }
            }
            $summary = implode(', ', $parts);
            $r['summary'] = $summary === '' ? null : (mb_strlen($summary) > 120 ? mb_substr($summary, 0, 117) . '...' : $summary);
        }
        unset($r);
        return $rows;
    }
}

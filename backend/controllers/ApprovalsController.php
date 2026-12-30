<?php
/**
 * Approval queues (spec §9/§10): showcase publication, departmental activities
 * and club requests. Completed records cannot be changed (409).
 */
final class ApprovalsController
{
    /** HOD: requests for their department. */
    public function hodIndex(Request $req): void
    {
        $user = Auth::requireUser();
        $dept = Auth::requireHodDepartment();
        $rows = $this->queue((int) $dept, $req);
        Response::json(['requests' => $rows]);
    }

    /** Administrator: every request (monitor + escalations). */
    public function adminIndex(Request $req): void
    {
        Auth::requireUser();
        $rows = $this->queue(null, $req);
        Response::json(['requests' => $rows]);
    }

    private function queue(?int $dept, Request $req): array
    {
        $status = $req->queryStr('status', 'pending');
        if (!in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) $status = 'pending';
        $type = $req->queryStr('type');

        $where = 'r.status = ?';
        $types = 's';
        $params = [$status];
        if ($dept !== null) {
            $where .= ' AND r.department_id = ?';
            $types .= 'i';
            $params[] = $dept;
        }
        if ($type !== '' && in_array($type, ApprovalService::TYPES, true)) {
            $where .= ' AND r.type = ?';
            $types .= 's';
            $params[] = $type;
        }

        $rows = Database::rows(
            "SELECT r.id, r.type, r.subject_type, r.subject_id, r.status, r.feedback,
                    r.created_at, r.decided_at, d.name AS department_name,
                    ru.full_name AS requester_name, ru.login_id AS requester_login,
                    rv.full_name AS reviewer_name
             FROM approval_requests r
             LEFT JOIN departments d ON d.id = r.department_id
             JOIN users ru ON ru.id = r.requester_id
             LEFT JOIN users rv ON rv.id = r.reviewer_id
             WHERE $where
             ORDER BY r.status = 'pending' DESC, r.created_at DESC
             LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['subject_id'] = (int) $r['subject_id'];
            $r['subject_label'] = ApprovalService::subjectLabel($r);
            $r['history'] = Database::rows(
                'SELECT a.action, a.comment, a.created_at, u.full_name AS actor_name
                 FROM approval_actions a LEFT JOIN users u ON u.id = a.actor_id
                 WHERE a.request_id = ? ORDER BY a.created_at',
                'i',
                [(int) $r['id']]
            );
        }
        unset($r);
        return $rows;
    }

    public function hodDecision(Request $req): void
    {
        $user = Auth::requireUser();
        ApprovalService::decide(
            (int) $req->param('id'),
            $user,
            'hod',
            $req->str('decision'),
            trim((string) $req->str('feedback')) ?: null
        );
        Response::json(['ok' => true]);
    }

    public function adminDecision(Request $req): void
    {
        $user = Auth::requireUser();
        ApprovalService::decide(
            (int) $req->param('id'),
            $user,
            'admin',
            $req->str('decision'),
            trim((string) $req->str('feedback')) ?: null
        );
        Response::json(['ok' => true]);
    }
}

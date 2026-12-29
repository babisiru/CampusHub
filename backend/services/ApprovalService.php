<?php
/**
 * Approvals (spec §9/§10): showcase publication, departmental activities and
 * club requests. Records owner, type, department, reviewer, status, feedback,
 * timestamps and history. Completed records cannot be changed.
 */
final class ApprovalService
{
    public const TYPES = ['showcase_publish', 'department_activity', 'club_request', 'other'];

    /** Load a request or 404. */
    public static function find(int $requestId): array
    {
        $row = Database::row(
            'SELECT r.*, d.name AS department_name
             FROM approval_requests r LEFT JOIN departments d ON d.id = r.department_id
             WHERE r.id = ?',
            'i',
            [$requestId]
        );
        if ($row === null) throw HttpError::notFound('Approval request not found.');
        return $row;
    }

    /** Only the department HOD (or an Administrator) may review a request. */
    public static function assertReviewer(array $request, array $user, string $role): void
    {
        if ($role === 'admin') return;
        if ($role === 'hod' && (int) $request['department_id'] === (int) ($user['hod_department_id'] ?? 0)) {
            return;
        }
        throw HttpError::forbidden('You cannot review this request.');
    }

    /** Create a request (used when a student submits a project or asks to join). */
    public static function request(
        int $requesterId,
        string $type,
        ?int $departmentId,
        string $subjectType,
        int $subjectId
    ): int {
        Database::exec(
            'INSERT INTO approval_requests
                (requester_id, type, department_id, subject_type, subject_id, status)
             VALUES (?, ?, ?, ?, ?, "pending")',
            'isisi',
            [$requesterId, $type, $departmentId, $subjectType, $subjectId]
        );
        $id = Database::insertId();
        Database::exec(
            "INSERT INTO approval_actions (request_id, actor_id, action, comment) VALUES (?, ?, 'submitted', NULL)",
            'ii',
            [$id, $requesterId]
        );
        return $id;
    }

    /** Human-readable subject for lists. */
    public static function subjectLabel(array $request): string
    {
        $type = $request['subject_type'];
        $id = (int) $request['subject_id'];
        switch ($request['type']) {
            case 'showcase_publish':
                $t = Database::value('SELECT title FROM student_projects WHERE id = ?', 'i', [$id]);
                return $t !== null ? 'Project: ' . $t : 'Project #' . $id;
            case 'club_request':
                $m = Database::row(
                    'SELECT c.name, u.login_id FROM club_memberships m
                     JOIN clubs c ON c.id = m.club_id JOIN users u ON u.id = m.user_id
                     WHERE m.id = ?',
                    'i',
                    [$id]
                );
                return $m !== null ? 'Club join: ' . $m['name'] . ' (' . $m['login_id'] . ')' : 'Club request #' . $id;
            case 'department_activity':
                $a = Database::row(
                    'SELECT a.title, c.name FROM club_activities a
                     JOIN clubs c ON c.id = a.club_id WHERE a.id = ?',
                    'i',
                    [$id]
                );
                return $a !== null ? 'Activity: ' . $a['title'] . ' (' . $a['name'] . ')' : 'Activity #' . $id;
            default:
                return 'Request #' . $id;
        }
    }

    /**
     * Decide a request. Applies the side effect, records history and notifies
     * the requester. Completed records cannot be changed (409).
     */
    public static function decide(int $requestId, array $user, string $role, string $decision, ?string $feedback): void
    {
        $request = self::find($requestId);
        if ($request['status'] !== 'pending') {
            throw HttpError::conflict('APPROVAL_CLOSED', 'This request has already been decided.');
        }
        self::assertReviewer($request, $user, $role);
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'decision must be approved or rejected.');
        }
        if ($decision === 'rejected' && trim((string) $feedback) === '') {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Feedback is required when rejecting.',
                ['feedback' => 'Feedback is required.']);
        }

        $userId = (int) $user['id'];
        Database::tx(function () use ($request, $decision, $feedback, $userId, $requestId) {
            Database::exec(
                'UPDATE approval_requests SET status = ?, feedback = ?, reviewer_id = ?, decided_at = NOW() WHERE id = ?',
                'ssii',
                [$decision, $feedback, $userId, $requestId]
            );
            Database::exec(
                "INSERT INTO approval_actions (request_id, actor_id, action, comment) VALUES (?, ?, ?, ?)",
                'iiss',
                [$requestId, $userId, $decision, $feedback]
            );

            // side effects
            if ($request['type'] === 'showcase_publish') {
                $projectStatus = $decision === 'approved' ? 'published' : 'rejected';
                Database::exec(
                    'UPDATE student_projects SET status = ?, decided_at = NOW() WHERE id = ?',
                    'si',
                    [$projectStatus, (int) $request['subject_id']]
                );
            } elseif ($request['type'] === 'club_request') {
                $membershipStatus = $decision === 'approved' ? 'active' : 'rejected';
                Database::exec(
                    'UPDATE club_memberships SET status = ?, decided_at = NOW(), decided_by = ? WHERE id = ?',
                    'sii',
                    [$membershipStatus, $userId, (int) $request['subject_id']]
                );
            }
            // department_activity: the approved request itself gates visibility
        });

        Audit::log('approval.' . $decision, 'approval_requests', $requestId, [
            'type' => $request['type'],
            'subject_type' => $request['subject_type'],
            'subject_id' => (int) $request['subject_id'],
        ]);

        $subject = self::subjectLabel($request);
        NotificationService::to(
            (int) $request['requester_id'],
            'approval',
            'Approval ' . ($decision === 'approved' ? 'approved' : 'rejected') . ': ' . $subject,
            $feedback !== null && $feedback !== '' ? mb_substr($feedback, 0, 200) : null,
            self::requesterLink($request)
        );
    }

    private static function requesterLink(array $request): string
    {
        if ($request['type'] === 'showcase_publish') return '/showcase.html';
        if ($request['type'] === 'club_request') return '/clubs.html';
        return '/clubs.html';
    }
}

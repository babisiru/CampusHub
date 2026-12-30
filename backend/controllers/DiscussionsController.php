<?php
/**
 * Discussions (spec §9): by department, course or topic — posts, replies,
 * editing own content and reporting. Instructors, HODs and the Administrator
 * moderate within their scope, with history (soft deletes + report decisions).
 */
final class DiscussionsController
{
    /** Notify only the discussion's audience, using each recipient's own portal. */
    private static function notify(array $discussion, int $actorId, int $id, string $title): void
    {
        if ($discussion['scope'] === 'department') {
            $ids = NotificationService::deptUsers((int) $discussion['department_id']);
            $ids[] = NotificationService::deptHod((int) $discussion['department_id']);
            $audienceDept = (int) $discussion['department_id'];
        } elseif ($discussion['scope'] === 'course') {
            $offering = (int) $discussion['offering_id'];
            $ids = array_merge(NotificationService::offeringStudents($offering),
                NotificationService::offeringInstructors($offering));
            $dept = Database::value(
                'SELECT c.department_id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE o.id = ?',
                'i', [$offering]
            );
            $audienceDept = (int) $dept;
            if ($dept !== null) $ids[] = NotificationService::deptHod((int) $dept);
        } else {
            $audienceDept = null;
            $ids = [(int) $discussion['created_by']];
            foreach (Database::rows(
                'SELECT DISTINCT author_id FROM discussion_comments WHERE discussion_id = ? AND is_deleted = 0',
                'i', [$id]
            ) as $row) $ids[] = (int) $row['author_id'];
        }
        $ids = array_values(array_diff(array_unique(array_map('intval', $ids)), [$actorId, 0]));
        $groups = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $rows = Database::rows(
                "SELECT u.id, (SELECT h.department_id FROM hod_assignments h
                    WHERE h.user_id = u.id AND h.ended_at IS NULL LIMIT 1) AS hod_department,
                    CASE WHEN u.role = 'instructor' AND EXISTS (
                        SELECT 1 FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL
                    ) THEN 'hod' ELSE u.role END AS portal
                 FROM users u WHERE u.status = 'active' AND u.id IN ($marks)",
                str_repeat('i', count($chunk)), $chunk
            );
            foreach ($rows as $row) {
                if ($row['portal'] === 'hod' && $audienceDept !== null
                    && (int) $row['hod_department'] !== $audienceDept) continue;
                if (in_array($row['portal'], ['student', 'instructor', 'hod', 'admin'], true)) {
                    $groups[$row['portal']][] = (int) $row['id'];
                }
            }
        }
        foreach ($groups as $portal => $recipients) {
            NotificationService::many($recipients, 'discussion', $title, null,
                '/' . $portal . '/discussions.html?id=' . $id);
        }
    }

    /** Can this user see the discussion? */
    public static function canSee(array $d, array $user, string $role): bool
    {
        if ($role === 'admin') return true;
        if ($d['scope'] === 'topic') return true;
        if ($d['scope'] === 'department') {
            $dept = (int) $d['department_id'];
            if ($role === 'hod') return $dept === (int) ($user['hod_department_id'] ?? 0);
            if ($role === 'instructor') {
                return $dept === (int) Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]);
            }
            return $dept === (int) Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        }
        // course
        $offeringId = (int) $d['offering_id'];
        if ($role === 'hod') {
            return (int) Database::value(
                'SELECT c.department_id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE o.id = ?',
                'i',
                [$offeringId]
            ) === (int) ($user['hod_department_id'] ?? 0);
        }
        if ($role === 'instructor') {
            return Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [$offeringId, (int) $user['id']]
            ) !== null;
        }
        return Database::value(
            "SELECT id FROM course_registrations WHERE offering_id = ? AND student_id = (
                SELECT id FROM students WHERE user_id = ?) AND status = 'active'",
            'ii',
            [$offeringId, (int) $user['id']]
        ) !== null;
    }

    /** Can this user moderate (lock, delete any comment, review reports)? */
    public static function canModerate(array $d, array $user, string $role): bool
    {
        if ($role === 'admin') return true;
        if ($d['scope'] === 'department') {
            return $role === 'hod' && (int) $d['department_id'] === (int) ($user['hod_department_id'] ?? 0);
        }
        if ($d['scope'] === 'course') {
            $offeringId = (int) $d['offering_id'];
            if ($role === 'hod') {
                return (int) Database::value(
                    'SELECT c.department_id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE o.id = ?',
                    'i',
                    [$offeringId]
                ) === (int) ($user['hod_department_id'] ?? 0);
            }
            return Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [$offeringId, (int) $user['id']]
            ) !== null;
        }
        return false; // open topics are not moderatable
    }

    private static function visibleWhere(array $user, string $role): array
    {
        if ($role === 'admin') return ['1 = 1', '', []];
        $dept = 0;
        if ($role === 'hod') $dept = (int) ($user['hod_department_id'] ?? 0);
        elseif ($role === 'instructor') {
            $dept = (int) Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]);
        } else {
            $dept = (int) Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        }
        $uid = (int) $user['id'];
        return [
            "(d.scope = 'topic'
              OR (d.scope = 'department' AND d.department_id = ?)
              OR (d.scope = 'course' AND d.offering_id IN (
                    SELECT offering_id FROM instructor_course_assignments WHERE user_id = ?
                    UNION
                    SELECT r.offering_id FROM course_registrations r JOIN students s ON s.id = r.student_id
                      WHERE s.user_id = ? AND r.status = 'active'
                    UNION
                    SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id
                      WHERE c.department_id = ? AND ? = 1)))",
            'iiiii',
            [$dept, $uid, $uid, $dept, $role === 'hod' ? 1 : 0],
        ];
    }

    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        [$where, $types, $params] = self::visibleWhere($user, $role);

        $q = trim((string) $req->queryStr('q'));
        $scope = $req->queryStr('scope');
        $extra = '';
        if ($q !== '') {
            $extra .= ' AND d.title LIKE ?';
            $types .= 's';
            $params[] = '%' . $q . '%';
        }
        if (in_array($scope, ['department', 'course', 'topic'], true)) {
            $extra .= ' AND d.scope = ?';
            $types .= 's';
            $params[] = $scope;
        }

        $rows = Database::rows(
            "SELECT d.id, d.scope, d.department_id, d.offering_id, d.title, d.is_locked, d.created_at,
                    u.full_name AS author_name,
                    (SELECT COUNT(*) FROM discussion_comments c WHERE c.discussion_id = d.id AND c.is_deleted = 0) AS comment_count
             FROM discussions d JOIN users u ON u.id = d.created_by
             WHERE $where$extra
             ORDER BY d.created_at DESC
             LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['department_id'] = $r['department_id'] !== null ? (int) $r['department_id'] : null;
            $r['offering_id'] = $r['offering_id'] !== null ? (int) $r['offering_id'] : null;
        }
        unset($r);
        Response::json(['discussions' => $rows]);
    }

    public function create(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->oneOf('scope', ['department', 'course', 'topic']);
        $v->check();
        $scope = $req->str('scope');
        $deptId = $req->int('department_id');
        $offeringId = $req->int('offering_id');
        $message = trim($req->str('message'));
        if (mb_strlen($message) > 5000) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Message must be at most 5000 characters.');
        }

        if ($scope === 'department') {
            if ($role === 'hod') $deptId = Auth::requireHodDepartment();
            if ($deptId === null) {
                throw HttpError::unprocessable('VALIDATION_FAILED', 'department_id is required.');
            }
            // must belong to that department (admin may post anywhere)
            if ($role !== 'admin' && $role !== 'hod') {
                $own = $role === 'instructor'
                    ? Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']])
                    : Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
                if ((int) $own !== (int) $deptId) {
                    throw HttpError::forbidden('You cannot post in that department.');
                }
            }
            $offeringId = null;
        } elseif ($scope === 'course') {
            if ($offeringId === null) {
                throw HttpError::unprocessable('VALIDATION_FAILED', 'offering_id is required.');
            }
            $d = ['scope' => 'course', 'offering_id' => $offeringId, 'department_id' => null];
            if (!self::canSee($d, $user, $role)) {
                throw HttpError::forbidden('You cannot post in that course.');
            }
            $deptId = null;
        } else {
            $deptId = null;
            $offeringId = null;
        }

        $id = Database::tx(function () use ($scope, $deptId, $offeringId, $req, $user, $message) {
            Database::exec(
                'INSERT INTO discussions (scope, department_id, offering_id, title, created_by) VALUES (?, ?, ?, ?, ?)',
                'siisi',
                [$scope, $deptId, $offeringId, trim($req->str('title')), (int) $user['id']]
            );
            $id = Database::insertId();
            if ($message !== '') {
                Database::exec(
                    'INSERT INTO discussion_comments (discussion_id, author_id, body) VALUES (?, ?, ?)',
                    'iis', [$id, (int) $user['id'], $message]
                );
            }
            return $id;
        });
        Audit::log('discussion.create', 'discussions', $id, ['scope' => $scope]);
        self::notify(['scope' => $scope, 'department_id' => $deptId, 'offering_id' => $offeringId,
            'created_by' => (int) $user['id']], (int) $user['id'], $id, trim($req->str('title')));
        Response::json(['id' => $id], 201);
    }

    public function show(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $d = Database::row(
            'SELECT d.*, u.full_name AS author_name FROM discussions d JOIN users u ON u.id = d.created_by WHERE d.id = ?',
            'i',
            [(int) $req->param('id')]
        );
        if ($d === null) throw HttpError::notFound('Discussion not found.');
        if (!self::canSee($d, $user, $role)) throw HttpError::forbidden('You cannot view this discussion.');

        $comments = Database::rows(
            "SELECT c.id, c.author_id, c.parent_id, c.body, c.is_deleted, c.created_at, c.updated_at,
                    u.full_name AS author_name
             FROM discussion_comments c JOIN users u ON u.id = c.author_id
             WHERE c.discussion_id = ?
             ORDER BY c.created_at",
            'i',
            [(int) $d['id']]
        );
        foreach ($comments as &$c) {
            $c['id'] = (int) $c['id'];
            $c['author_id'] = (int) $c['author_id'];
            $c['parent_id'] = $c['parent_id'] !== null ? (int) $c['parent_id'] : null;
            $c['mine'] = (int) $c['author_id'] === (int) $user['id'];
        }
        unset($c);

        $d['id'] = (int) $d['id'];
        $d['can_moderate'] = self::canModerate($d, $user, $role);
        // soft-deleted comments keep their row for history, but their text is never returned
        foreach ($comments as &$c) {
            if ((int) $c['is_deleted'] === 1) $c['body'] = null;
        }
        unset($c);
        Response::json(['discussion' => $d, 'comments' => $comments]);
    }

    public function addComment(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $d = Database::row('SELECT * FROM discussions WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($d === null) throw HttpError::notFound('Discussion not found.');
        if (!self::canSee($d, $user, $role)) throw HttpError::forbidden('You cannot post here.');
        if ((int) $d['is_locked'] === 1 && !self::canModerate($d, $user, $role)) {
            throw HttpError::conflict('DISCUSSION_LOCKED', 'This discussion is locked.');
        }

        $body = trim((string) $req->str('body'));
        if ($body === '' || mb_strlen($body) > 5000) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'body must be 1–5000 characters.', ['body' => 'Invalid body.']);
        }
        $parentId = $req->int('parent_id');
        if ($parentId !== null) {
            $parent = Database::row(
                'SELECT id FROM discussion_comments WHERE id = ? AND discussion_id = ? AND is_deleted = 0',
                'ii',
                [$parentId, (int) $d['id']]
            );
            if ($parent === null) throw HttpError::notFound('Parent comment not found.');
        }

        Database::exec(
            'INSERT INTO discussion_comments (discussion_id, author_id, parent_id, body) VALUES (?, ?, ?, ?)',
            'iiis',
            [(int) $d['id'], (int) $user['id'], $parentId, $body]
        );
        $id = Database::insertId();
        Audit::log('discussion.comment', 'discussion_comments', $id, ['discussion_id' => (int) $d['id']]);
        self::notify($d, (int) $user['id'], (int) $d['id'], $d['title']);
        Response::json(['id' => $id], 201);
    }

    public function editComment(Request $req): void
    {
        $user = Auth::requireUser();
        $comment = Database::row('SELECT * FROM discussion_comments WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($comment === null) throw HttpError::notFound('Comment not found.');
        if ((int) $comment['author_id'] !== (int) $user['id']) {
            throw HttpError::forbidden('You can only edit your own comments.');
        }
        $body = trim((string) $req->str('body'));
        if ($body === '' || mb_strlen($body) > 5000) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'body must be 1–5000 characters.', ['body' => 'Invalid body.']);
        }
        Database::exec(
            'UPDATE discussion_comments SET body = ?, updated_at = NOW() WHERE id = ?',
            'si',
            [$body, (int) $comment['id']]
        );
        Response::json(['ok' => true]);
    }

    /** Soft delete: author or moderator. History is kept (is_deleted flag). */
    public function deleteComment(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $comment = Database::row('SELECT * FROM discussion_comments WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($comment === null) throw HttpError::notFound('Comment not found.');
        $d = Database::row('SELECT * FROM discussions WHERE id = ?', 'i', [(int) $comment['discussion_id']]);
        $isAuthor = (int) $comment['author_id'] === (int) $user['id'];
        if (!$isAuthor && !self::canModerate($d, $user, $role)) {
            throw HttpError::forbidden('You cannot delete this comment.');
        }
        Database::exec('UPDATE discussion_comments SET is_deleted = 1, updated_at = NOW() WHERE id = ?', 'i', [(int) $comment['id']]);
        Audit::log('discussion.comment_delete', 'discussion_comments', (int) $comment['id'], ['by_moderator' => !$isAuthor]);
        Response::json(['ok' => true]);
    }

    public function report(Request $req): void
    {
        $user = Auth::requireUser();
        $comment = Database::row('SELECT * FROM discussion_comments WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($comment === null) throw HttpError::notFound('Comment not found.');
        if ((int) $comment['author_id'] === (int) $user['id']) {
            throw HttpError::forbidden('You cannot report your own comment.');
        }
        $reason = trim((string) $req->str('reason'));
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'reason is required (max 255).', ['reason' => 'Reason required.']);
        }
        $existing = Database::value(
            "SELECT id FROM discussion_reports WHERE comment_id = ? AND reporter_id = ? AND status = 'pending'",
            'ii',
            [(int) $comment['id'], (int) $user['id']]
        );
        if ($existing !== null) {
            throw HttpError::conflict('ALREADY_REPORTED', 'You already reported this comment.');
        }
        Database::exec(
            'INSERT INTO discussion_reports (comment_id, reporter_id, reason) VALUES (?, ?, ?)',
            'iis',
            [(int) $comment['id'], (int) $user['id'], $reason]
        );
        Audit::log('discussion.report', 'discussion_reports', Database::insertId(), ['comment_id' => (int) $comment['id']]);
        Response::json(['ok' => true], 201);
    }

    /** Moderator: lock/unlock a discussion. */
    public function toggleLock(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $d = Database::row('SELECT * FROM discussions WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($d === null) throw HttpError::notFound('Discussion not found.');
        if (!self::canModerate($d, $user, $role)) throw HttpError::forbidden('You cannot moderate this discussion.');
        $next = (int) $d['is_locked'] === 1 ? 0 : 1;
        Database::exec('UPDATE discussions SET is_locked = ? WHERE id = ?', 'ii', [$next, (int) $d['id']]);
        Audit::log('discussion.lock', 'discussions', (int) $d['id'], ['locked' => $next]);
        Response::json(['ok' => true, 'is_locked' => $next === 1]);
    }

    /** Report queue for moderators (HOD own department, admin all). */
    public function reportsIndex(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $status = $req->queryStr('status', 'pending');
        if (!in_array($status, ['pending', 'reviewed', 'dismissed', 'actioned'], true)) $status = 'pending';

        $params = [$status];
        $types = 's';
        $scopeSql = '';
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            $scopeSql = ' AND (d.department_id = ? OR (d.scope = \'course\' AND d.offering_id IN (
                            SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE c.department_id = ?)))';
            $types .= 'ii';
            $params[] = $dept;
            $params[] = $dept;
        } elseif ($role !== 'admin') {
            throw HttpError::forbidden('Only moderators can review reports.');
        }

        $rows = Database::rows(
            "SELECT r.id, r.comment_id, r.reason, r.status, r.created_at, r.notes,
                    c.body AS comment_body, c.is_deleted AS comment_deleted,
                    d.id AS discussion_id, d.title AS discussion_title,
                    ru.full_name AS reporter_name, au.full_name AS author_name
             FROM discussion_reports r
             JOIN discussion_comments c ON c.id = r.comment_id
             JOIN discussions d ON d.id = c.discussion_id
             JOIN users ru ON ru.id = r.reporter_id
             JOIN users au ON au.id = c.author_id
             WHERE r.status = ?$scopeSql
             ORDER BY r.created_at",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['comment_id'] = (int) $r['comment_id'];
            $r['discussion_id'] = (int) $r['discussion_id'];
        }
        unset($r);
        Response::json(['reports' => $rows]);
    }

    /** Moderator decision on a report. */
    public function reviewReport(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $report = Database::row(
            'SELECT r.*, c.discussion_id FROM discussion_reports r JOIN discussion_comments c ON c.id = r.comment_id WHERE r.id = ?',
            'i',
            [(int) $req->param('id')]
        );
        if ($report === null) throw HttpError::notFound('Report not found.');
        if ($report['status'] !== 'pending') throw HttpError::conflict('ALREADY_DECIDED', 'This report has already been decided.');
        $d = Database::row('SELECT * FROM discussions WHERE id = ?', 'i', [(int) $report['discussion_id']]);
        if (!self::canModerate($d, $user, $role)) throw HttpError::forbidden('You cannot review this report.');

        $status = $req->str('status');
        if (!in_array($status, ['reviewed', 'dismissed', 'actioned'], true)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'status must be reviewed, dismissed or actioned.');
        }
        $notes = trim((string) $req->str('notes'));
        if ($status === 'actioned') {
            // actioned = the comment was removed
            Database::exec('UPDATE discussion_comments SET is_deleted = 1, updated_at = NOW() WHERE id = ?', 'i', [(int) $report['comment_id']]);
        }
        Database::exec(
            'UPDATE discussion_reports SET status = ?, reviewed_by = ?, reviewed_at = NOW(), notes = ? WHERE id = ?',
            'sisi',
            [$status, (int) $user['id'], $notes !== '' ? $notes : null, (int) $report['id']]
        );
        Audit::log('discussion.report_review', 'discussion_reports', (int) $report['id'], ['status' => $status]);
        Response::json(['ok' => true]);
    }
}

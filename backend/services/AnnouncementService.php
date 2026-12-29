<?php
/**
 * Announcements (spec §9): scope + visibility rules, audience rows.
 * Only the Administrator and HODs may publish `public` items.
 */
final class AnnouncementService
{
    /**
     * Validate create payload against the actor's role/scope.
     * @return array normalized row
     */
    public static function prepareCreate(Request $req, array $actor): array
    {
        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->required('body')->string('body', 1, 20000, 'Body')
          ->oneOf('scope', ['university', 'department', 'offering', 'club'])
          ->oneOf('visibility', ['public', 'internal'])
          ->oneOf('status', ['draft', 'published', 'archived']);
        $v->check();

        $role = Auth::role();
        $scope = $req->str('scope');
        if ($scope === '' && $req->int('offering_id')) {
            $scope = 'offering'; // instructors announce to their offering by default
        }
        if ($scope === '') {
            throw HttpError::badRequest('VALIDATION_FAILED', 'scope is required.', ['scope' => 'Scope is required.']);
        }
        $visibility = $req->str('visibility') ?: 'internal';
        $status = $req->str('status') ?: 'published';
        $departmentId = $req->int('department_id');
        $offeringId = $req->int('offering_id');
        $clubId = $req->int('club_id');

        // who may publish at which scope (spec §9)
        if ($scope === 'university' && $role !== 'admin') {
            throw HttpError::forbidden('Only the Administrator can publish university-wide announcements.');
        }
        if ($visibility === 'public' && !in_array($role, ['admin', 'hod'], true)) {
            throw HttpError::forbidden('Only the Administrator and HODs can publish public announcements.');
        }

        if ($scope === 'department') {
            if ($role === 'admin') {
                if ($departmentId === null) throw HttpError::badRequest('VALIDATION_FAILED', 'department_id is required.');
            } elseif ($role === 'hod') {
                $departmentId = Auth::requireHodDepartment(); // own department only
            } elseif ($role === 'instructor') {
                $departmentId = (int) Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int)$actor['id']]);
                if (!$departmentId) throw HttpError::forbidden('No department is linked to your account.');
            } else {
                throw HttpError::forbidden('You cannot publish department announcements.');
            }
            $ok = Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$departmentId]);
            if ($ok === null) throw HttpError::notFound('Department not found.');
        } else {
            $departmentId = null;
        }

        if ($scope === 'offering') {
            if ($offeringId === null) throw HttpError::badRequest('VALIDATION_FAILED', 'offering_id is required.');
            self::assertOfferingAccess($offeringId, $actor, $role);
        } else {
            $offeringId = null;
        }

        if ($scope === 'club') {
            // a club manager is a membership role, not a system role (spec §9)
            if ($clubId === null) throw HttpError::badRequest('VALIDATION_FAILED', 'club_id is required.');
            ClubService::assertClubPublisher($clubId, $actor, $role);
            $departmentId = null;
            $offeringId = null;
        } else {
            $clubId = null;
        }

        return [
            'author_id' => (int) $actor['id'],
            'scope' => $scope,
            'department_id' => $departmentId,
            'offering_id' => $offeringId,
            'club_id' => $clubId,
            'visibility' => $visibility,
            'title' => trim($req->str('title')),
            'body' => trim($req->str('body')),
            'status' => $status,
            'published_at' => $status === 'published' ? date('Y-m-d H:i:s') : null,
            'expires_at' => $req->str('expires_at') ?: null,
        ];
    }

    /** Instructor: only own offerings · HOD: own department · Admin: all. */
    public static function assertOfferingAccess(int $offeringId, array $actor, string $role): array
    {
        $off = Database::row(
            'SELECT o.id, o.course_id, c.department_id
             FROM course_offerings o JOIN courses c ON c.id = o.course_id
             WHERE o.id = ?',
            'i',
            [$offeringId]
        );
        if ($off === null) throw HttpError::notFound('Offering not found.');

        if ($role === 'admin') return $off;

        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            if ((int) $off['department_id'] !== $dept) {
                throw HttpError::forbidden('That offering belongs to another department.');
            }
            return $off;
        }

        if ($role === 'instructor') {
            $assigned = Database::value(
                'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                'ii',
                [$offeringId, (int) $actor['id']]
            );
            if ($assigned === null) {
                throw HttpError::forbidden('You are not assigned to that offering.');
            }
            return $off;
        }

        throw HttpError::forbidden();
    }

    public static function insert(array $row): int
    {
        Database::exec(
            'INSERT INTO announcements
                (author_id, scope, department_id, offering_id, club_id, visibility, title, body, status, published_at, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'isiiissssss',
            [
                $row['author_id'], $row['scope'], $row['department_id'], $row['offering_id'],
                $row['club_id'], $row['visibility'], $row['title'], $row['body'],
                $row['status'], $row['published_at'], $row['expires_at'],
            ]
        );
        $id = Database::insertId();

        // audience rows drive notification fan-out (Release 2)
        $audienceType = $row['scope'];
        $refId = $row['scope'] === 'department' ? $row['department_id']
            : ($row['scope'] === 'offering' ? $row['offering_id']
            : ($row['scope'] === 'club' ? $row['club_id'] : null));
        Database::exec(
            'INSERT INTO announcement_audiences (announcement_id, audience_type, ref_id) VALUES (?, ?, ?)',
            'isi',
            [$id, $audienceType, $refId]
        );

        // in-app notification fan-out (spec §9) — visibility only gates the
        // public Home page, so every published announcement notifies its audience
        if (($row['status'] ?? '') === 'published') {
            if ($row['scope'] === 'department' && $row['department_id']) {
                NotificationService::announcementsTo(NotificationService::deptUsers((int) $row['department_id']), $row['title']);
            } elseif ($row['scope'] === 'offering' && $row['offering_id']) {
                NotificationService::announcementsTo(NotificationService::offeringStudents((int) $row['offering_id']), $row['title']);
            } elseif ($row['scope'] === 'university') {
                NotificationService::announcementsTo(NotificationService::allUsers(), $row['title']);
            } elseif ($row['scope'] === 'club' && $row['club_id']) {
                NotificationService::announcementsTo(NotificationService::clubMembers((int) $row['club_id']), $row['title']);
            }
        }
        return $id;
    }

    /**
     * Which announcements can $user see (role-scoped, spec §9/§10).
     */
    public static function visibleWhere(array $user, string $role): array
    {
        // returns [sqlFragment, types, params] to append after WHERE
        if ($role === 'admin') {
            return ['1 = 1', '', []];
        }
        $clubClause = "(a.scope = 'club' AND a.club_id IN (
                        SELECT club_id FROM club_memberships WHERE user_id = ? AND status = 'active'))";
        if ($role === 'hod') {
            $dept = (int) ($user['hod_department_id'] ?? 0);
            return [
                "(a.scope = 'university'
                   OR (a.scope = 'department' AND a.department_id = ?)
                   OR (a.scope = 'offering' AND a.offering_id IN (
                        SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE c.department_id = ?))
                   OR $clubClause)",
                'iii',
                [$dept, $dept, (int) $user['id']],
            ];
        }
        if ($role === 'instructor') {
            return [
                "(a.scope = 'university'
                   OR (a.scope = 'department' AND a.department_id = (
                        SELECT department_id FROM instructors WHERE user_id = ?))
                   OR (a.scope = 'offering' AND a.offering_id IN (
                        SELECT offering_id FROM instructor_course_assignments WHERE user_id = ?))
                   OR $clubClause)",
                'iii',
                [(int) $user['id'], (int) $user['id'], (int) $user['id']],
            ];
        }
        // student
        return [
            "(a.scope = 'university'
               OR (a.scope = 'department' AND a.department_id = (
                    SELECT department_id FROM students WHERE user_id = ?))
               OR (a.scope = 'offering' AND a.offering_id IN (
                    SELECT r.offering_id FROM course_registrations r
                    JOIN students s ON s.id = r.student_id
                    WHERE s.user_id = ? AND r.status = 'active'))
               OR $clubClause)",
            'iii',
            [(int) $user['id'], (int) $user['id'], (int) $user['id']],
        ];
    }
}

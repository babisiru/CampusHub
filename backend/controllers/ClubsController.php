<?php
/**
 * Clubs (spec §9): students discover, request to join and leave; the HOD creates
 * department clubs and appoints a club manager (a membership role, not a system
 * role); the Administrator manages university-wide clubs.
 */
final class ClubsController
{
    private static function coverPath(int $id): string
    {
        return 'uploads/club-covers/' . $id;
    }

    public function uploadCover(Request $req): void
    {
        $user = Auth::requireUser();
        $club = ClubService::find((int)$req->param('id'));
        if (!ClubService::canManage($club, $user, Auth::role())) throw HttpError::forbidden('You do not manage this club.');
        $file = $req->file('image');
        if (!$file || !in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), ['jpg','jpeg','png'], true))
            throw HttpError::unprocessable('INVALID_IMAGE', 'Choose a PNG or JPEG image.');
        $stored = Files::storeUpload($file, 'club-covers');
        if (!in_array($stored['mime'], ['image/png','image/jpeg'], true)) {
            Files::deleteStored($stored['path']);
            throw HttpError::unprocessable('INVALID_IMAGE', 'Choose a PNG or JPEG image.');
        }
        $target = App::storagePath(self::coverPath((int)$club['id']));
        if (!rename(Files::absolute($stored['path']), $target)) throw new HttpError(500, 'STORAGE_ERROR', 'Could not save image.');
        Audit::log('club.cover', 'clubs', (int)$club['id']);
        Response::json(['saved'=>true]);
    }

    public function publicCover(Request $req): void
    {
        $id = (int)$req->param('id');
        if (!Database::value("SELECT id FROM clubs WHERE id = ? AND status = 'active'", 'i', [$id]))
            throw HttpError::notFound('Club not found.');
        $path = self::coverPath($id);
        $full = Files::absolute($path);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($full);
        if (!in_array($mime, ['image/png','image/jpeg'], true)) throw HttpError::notFound('Image not found.');
        header('Cache-Control: no-store');
        Files::stream($path, 'club-cover', $mime, true);
    }
    /** Public home-page listing: active clubs only, no roster and no member details. */
    public function publicIndex(Request $req): void
    {
        $rows = Database::rows(
            "SELECT c.id, c.name, c.description, d.name AS department_name,
                    (SELECT COUNT(*) FROM club_memberships m WHERE m.club_id = c.id AND m.status = 'active') AS member_count
             FROM clubs c LEFT JOIN departments d ON d.id = c.department_id
             WHERE c.status = 'active'
             ORDER BY c.name
             LIMIT 12"
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['cover_url'] = is_file(App::storagePath(self::coverPath($r['id']))) ? '/api/public/club-cover/' . $r['id'] : null;
            $r['member_count'] = (int) $r['member_count'];
        }
        unset($r);
        Response::json(['items' => $rows]);
    }
    /** Discoverable clubs with the viewer's own membership status. */
    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        [$where, $types, $params] = ClubService::visibleWhere($user, $role);

        $rows = Database::rows(
            "SELECT c.id, c.name, c.description, c.department_id, d.name AS department_name,
                    c.manager_user_id, c.status, c.created_at,
                    (SELECT COUNT(*) FROM club_memberships m WHERE m.club_id = c.id AND m.status = 'active') AS member_count
             FROM clubs c LEFT JOIN departments d ON d.id = c.department_id
             WHERE c.status = 'active' AND $where
             ORDER BY c.name",
            $types,
            $params
        );

        $uid = (int) $user['id'];
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['member_count'] = (int) $r['member_count'];
            $r['department_id'] = $r['department_id'] !== null ? (int) $r['department_id'] : null;
            $mine = Database::row(
                'SELECT status, role FROM club_memberships WHERE club_id = ? AND user_id = ?',
                'ii',
                [$r['id'], $uid]
            );
            $r['my_status'] = $mine['status'] ?? null;
            $r['my_role'] = $mine['role'] ?? null;
            $r['can_manage'] = ClubService::canManage($r, $user, $role);
        }
        unset($r);

        Response::json(['clubs' => $rows]);
    }

    /** Club detail: activities (approved ones) and, for managers, the member list. */
    public function show(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $club = ClubService::find((int) $req->param('id'));
        if ($club['status'] !== 'active' && !ClubService::canManage($club, $user, $role)) {
            throw HttpError::notFound('Club not found.');
        }
        $club['member_count'] = ClubService::memberCount((int) $club['id']);

        $manager = Database::row(
            'SELECT u.id, u.full_name, u.login_id FROM users u WHERE u.id = ?',
            'i',
            [(int) $club['manager_user_id']]
        );
        $club['manager'] = $manager ? ['id' => (int) $manager['id'], 'name' => $manager['full_name'], 'login_id' => $manager['login_id']] : null;

        // activities: only approved departmental activities are public (spec §9)
        $activities = Database::rows(
            "SELECT a.id, a.title, a.description, a.happened_at
             FROM club_activities a
             JOIN approval_requests ar ON ar.subject_type = 'club_activities'
                   AND ar.subject_id = a.id AND ar.type = 'department_activity' AND ar.status = 'approved'
             WHERE a.club_id = ?
             ORDER BY a.happened_at DESC",
            'i',
            [(int) $club['id']]
        );
        foreach ($activities as &$a) $a['id'] = (int) $a['id'];
        unset($a);

        $club['activities'] = $activities;
        $club['can_manage'] = ClubService::canManage($club, $user, $role);
        $mine = ClubService::membership((int) $club['id'], (int) $user['id']);
        $club['my_status'] = $mine['status'] ?? null;

        // member list only for managers (privacy: no public roster)
        if ($club['can_manage']) {
            $members = Database::rows(
                "SELECT m.user_id, m.role, m.status, m.requested_at, u.full_name, u.login_id
                 FROM club_memberships m JOIN users u ON u.id = m.user_id
                 WHERE m.club_id = ? AND m.status <> 'left'
                 ORDER BY m.role = 'manager' DESC, u.full_name",
                'i',
                [(int) $club['id']]
            );
            foreach ($members as &$m) $m['user_id'] = (int) $m['user_id'];
            unset($m);
            $club['members'] = $members;
        }

        Response::json(['club' => $club]);
    }

    /** Create a club: HOD (own department) or Administrator (optionally university-wide). */
    public function create(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        if (!in_array($role, ['hod', 'admin'], true)) {
            throw HttpError::forbidden('Only HODs and Administrators create clubs.');
        }
        $v = Validator::make()->input($req->body());
        $v->required('name')->string('name', 3, 120, 'Name')
          ->string('description', 0, 2000, 'Description');
        $v->check();

        $name = trim($req->str('name'));
        $deptId = $role === 'hod' ? Auth::requireHodDepartment() : $req->int('department_id');
        if ($deptId !== null) {
            if (Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$deptId]) === null) {
                throw HttpError::notFound('Department not found.');
            }
        }

        // unique (name, department_id) — NULL department compares as distinct in
        // MariaDB, so guard university-wide names explicitly too
        $dup = Database::value(
            'SELECT id FROM clubs WHERE name = ? AND department_id ' . ($deptId === null ? 'IS NULL' : '= ?'),
            $deptId === null ? 's' : 'si',
            $deptId === null ? [$name] : [$name, $deptId]
        );
        if ($dup !== null) {
            throw HttpError::conflict('DUPLICATE', 'A club with that name already exists.', ['name' => 'Name already used.']);
        }

        $cover = null;
        if ($role === 'hod') {
            $file = $req->file('image');
            if (!$file || !in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), ['jpg','jpeg','png'], true))
                throw HttpError::unprocessable('IMAGE_REQUIRED', 'A PNG or JPEG club image is required.');
            $cover = Files::storeUpload($file, 'club-covers');
            if (!in_array($cover['mime'], ['image/png','image/jpeg'], true)) {
                Files::deleteStored($cover['path']);
                throw HttpError::unprocessable('INVALID_IMAGE', 'Choose a PNG or JPEG image.');
            }
        }
        try {
        $id = Database::tx(function () use ($name, $req, $deptId, $user, $cover) {
        Database::exec(
            'INSERT INTO clubs (name, description, department_id, created_by, status) VALUES (?, ?, ?, ?, "active")',
            'ssii',
            [$name, trim((string) $req->str('description')), $deptId, (int) $user['id']]
        );
        $id = Database::insertId();
        if ($cover !== null && !rename(Files::absolute($cover['path']), App::storagePath(self::coverPath($id))))
            throw new HttpError(500, 'STORAGE_ERROR', 'Could not save club image.');
        return $id;
        });
        } catch (Throwable $e) {
            if ($cover !== null) Files::deleteStored($cover['path']);
            throw $e;
        }
        Audit::log('club.create', 'clubs', $id, ['name' => $name, 'department_id' => $deptId]);
        Response::json(['id' => $id], 201);
    }

    /** Update name/description/status (HOD of the department, or Administrator). */
    public function update(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $club = ClubService::find((int) $req->param('id'));
        if (!ClubService::canManage($club, $user, $role)) {
            throw HttpError::forbidden('You do not manage this club.');
        }
        $v = Validator::make()->input($req->body());
        $v->string('name', 3, 120, 'Name')->string('description', 0, 2000, 'Description')
          ->oneOf('status', ['active', 'inactive']);
        $v->check();

        $name = trim((string) $req->str('name', $club['name']));
        $desc = trim((string) $req->str('description', (string) $club['description']));
        $status = $req->str('status', $club['status']);

        Database::exec(
            'UPDATE clubs SET name = ?, description = ?, status = ? WHERE id = ?',
            'sssi',
            [$name, $desc, $status, (int) $club['id']]
        );
        Audit::log('club.update', 'clubs', (int) $club['id'], ['status' => $status]);
        Response::json(['ok' => true]);
    }

    /** Request to join → pending membership + club_request approval for the HOD. */
    public function join(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        if ($role === 'admin') throw HttpError::forbidden('Administrators do not join clubs.');
        $club = ClubService::find((int) $req->param('id'));
        if ($club['status'] !== 'active') throw HttpError::conflict('CLUB_INACTIVE', 'This club is not accepting members.');

        $uid = (int) $user['id'];
        $existing = ClubService::membership((int) $club['id'], $uid);
        if ($existing !== null && in_array($existing['status'], ['pending', 'active'], true)) {
            throw HttpError::conflict('ALREADY_MEMBER', 'You already have a membership request for this club.');
        }

        Database::tx(function () use ($club, $uid, $existing) {
            if ($existing !== null) {
                Database::exec(
                    "UPDATE club_memberships SET status = 'pending', role = 'member', requested_at = NOW(),
                            decided_at = NULL, decided_by = NULL WHERE id = ?",
                    'i',
                    [(int) $existing['id']]
                );
                $membershipId = (int) $existing['id'];
            } else {
                Database::exec(
                    "INSERT INTO club_memberships (club_id, user_id, role, status) VALUES (?, ?, 'member', 'pending')",
                    'ii',
                    [(int) $club['id'], $uid]
                );
                $membershipId = Database::insertId();
            }
            ApprovalService::request($uid, 'club_request', (int) $club['department_id'], 'club_memberships', $membershipId);
        });

        Audit::log('club.join_request', 'clubs', (int) $club['id'], []);
        Response::json(['ok' => true, 'status' => 'pending']);
    }

    /** Leave: own membership (pending or active) becomes 'left' — history kept. */
    public function leave(Request $req): void
    {
        $user = Auth::requireUser();
        $uid = (int) $user['id'];
        $club = ClubService::find((int) $req->param('id'));
        $mine = ClubService::membership((int) $club['id'], $uid);
        if ($mine === null || !in_array($mine['status'], ['pending', 'active'], true)) {
            throw HttpError::conflict('NOT_A_MEMBER', 'You are not a member of this club.');
        }
        Database::exec(
            "UPDATE club_memberships SET status = 'left', decided_at = NOW() WHERE id = ?",
            'i',
            [(int) $mine['id']]
        );
        // cancel any pending join request
        Database::exec(
            "UPDATE approval_requests SET status = 'cancelled', decided_at = NOW(), reviewer_id = ?
             WHERE subject_type = 'club_memberships' AND subject_id = ? AND type = 'club_request' AND status = 'pending'",
            'ii',
            [$uid, (int) $mine['id']]
        );
        Audit::log('club.leave', 'clubs', (int) $club['id'], []);
        Response::json(['ok' => true]);
    }

    /** HOD: clubs of own department with pending join requests. */
    public function hodIndex(Request $req): void
    {
        $user = Auth::requireUser();
        $dept = Auth::requireHodDepartment();

        $clubs = Database::rows(
            'SELECT c.id, c.name, c.description, c.status, c.manager_user_id,
                    (SELECT COUNT(*) FROM club_memberships m WHERE m.club_id = c.id AND m.status = "active") AS member_count
             FROM clubs c WHERE c.department_id = ? ORDER BY c.name',
            'i',
            [$dept]
        );
        foreach ($clubs as &$c) {
            $c['id'] = (int) $c['id'];
            $c['member_count'] = (int) $c['member_count'];
        }
        unset($c);

        $pending = Database::rows(
            "SELECT ar.id, ar.type, ar.subject_id, ar.created_at,
                    c.name AS club_name, u.full_name, u.login_id
             FROM approval_requests ar
             JOIN club_memberships m ON m.id = ar.subject_id
             JOIN clubs c ON c.id = m.club_id
             JOIN users u ON u.id = ar.requester_id
             WHERE ar.type = 'club_request' AND ar.status = 'pending' AND c.department_id = ?
             ORDER BY ar.created_at",
            'i',
            [$dept]
        );
        foreach ($pending as &$p) {
            $p['id'] = (int) $p['id'];
            $p['subject_id'] = (int) $p['subject_id'];
        }
        unset($p);

        Response::json(['clubs' => $clubs, 'pending' => $pending]);
    }

    /** HOD: appoint a club manager (a membership role, not a system role). */
    public function appointManager(Request $req): void
    {
        $user = Auth::requireUser();
        $dept = Auth::requireHodDepartment();
        $club = ClubService::find((int) $req->param('id'));
        if ((int) $club['department_id'] !== $dept) {
            throw HttpError::forbidden('That club belongs to another department.');
        }
        $memberUserId = $req->int('user_id');
        if ($memberUserId === null) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'user_id is required.', ['user_id' => 'Required.']);
        }
        $membership = ClubService::membership((int) $club['id'], (int) $memberUserId);
        if ($membership === null || $membership['status'] !== 'active') {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'The user must be an active club member.',
                ['user_id' => 'Not an active member.']);
        }

        Database::tx(function () use ($club, $memberUserId) {
            Database::exec(
                "UPDATE club_memberships SET role = 'manager' WHERE club_id = ? AND user_id = ?",
                'ii',
                [(int) $club['id'], (int) $memberUserId]
            );
            Database::exec('UPDATE clubs SET manager_user_id = ? WHERE id = ?', 'ii', [(int) $memberUserId, (int) $club['id']]);
        });
        Audit::log('club.manager', 'clubs', (int) $club['id'], ['user_id' => (int) $memberUserId]);
        Response::json(['ok' => true]);
    }

    /** Club manager or HOD: log an activity (needs HOD approval to become visible). */
    public function createActivity(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $club = ClubService::find((int) $req->param('id'));
        if (!ClubService::canManage($club, $user, $role)) {
            throw HttpError::forbidden('You do not manage this club.');
        }
        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->string('description', 0, 2000, 'Description');
        $v->check();
        $happened = $req->str('happened_at');
        if ($happened === '' || strtotime($happened) === false) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'happened_at is required.', ['happened_at' => 'Required.']);
        }
        $happened = date('Y-m-d', strtotime($happened));

        Database::begin();
        Database::exec(
            'INSERT INTO club_activities (club_id, title, description, happened_at, created_by) VALUES (?, ?, ?, ?, ?)',
            'isssi',
            [(int) $club['id'], trim($req->str('title')), trim((string) $req->str('description')), $happened, (int) $user['id']]
        );
        $activityId = Database::insertId();
        ApprovalService::request(
            (int) $user['id'],
            'department_activity',
            (int) $club['department_id'],
            'club_activities',
            $activityId
        );
        Database::commit();

        Audit::log('club.activity', 'club_activities', $activityId, ['club_id' => (int) $club['id']]);
        Response::json(['id' => $activityId, 'status' => 'pending'], 201);
    }

    /** Club manager (or HOD/admin): publish an announcement to club members. */
    public function announce(Request $req): void
    {
        $user = Auth::requireUser();
        $club = ClubService::find((int) $req->param('id'));
        $row = AnnouncementService::prepareCreate($req, $user);
        if ($row['scope'] !== 'club' || (int) $row['club_id'] !== (int) $club['id']) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'scope must be this club.');
        }
        $id = AnnouncementService::insert($row);
        Audit::log('announcement.create', 'announcements', $id, ['scope' => 'club', 'club_id' => (int) $club['id']]);
        Response::json(['id' => $id], 201);
    }
}

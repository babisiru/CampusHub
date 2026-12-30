<?php
/**
 * System Administrator console (role=admin, separate session).
 * Colleges, departments, staff, HOD assignments, academic years/semesters,
 * programs, cross-department courses, security, audit, backups, settings.
 */
final class AdminController
{
    /* ---------------- overview ---------------- */

    public function overview(Request $req): void
    {
        $stats = [
            'users_total' => (int) Database::value('SELECT COUNT(*) FROM users'),
            'students' => (int) Database::value("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'"),
            'instructors' => (int) Database::value("SELECT COUNT(*) FROM users WHERE role = 'instructor' AND status = 'active'"),
            'departments' => (int) Database::value('SELECT COUNT(*) FROM departments'),
            'colleges' => (int) Database::value('SELECT COUNT(*) FROM colleges'),
            'courses' => (int) Database::value("SELECT COUNT(*) FROM courses WHERE status = 'active'"),
            'offerings' => (int) Database::value('SELECT COUNT(*) FROM course_offerings'),
            'accounts_suspended' => (int) Database::value("SELECT COUNT(*) FROM users WHERE status <> 'active'"),
            'locked_accounts' => (int) Database::value(
                'SELECT COUNT(*) FROM login_throttle_state WHERE blocked_until > NOW()'
            ),
            'failed_logins_24h' => (int) Database::value(
                "SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND attempted_at > (NOW() - INTERVAL 24 HOUR)"
            ),
            'backups' => (int) Database::value("SELECT COUNT(*) FROM backup_records WHERE status = 'completed'"),
            'audit_entries' => (int) Database::value('SELECT COUNT(*) FROM audit_logs'),
            // Release 3 — community monitoring
            'pending_approvals' => (int) Database::value("SELECT COUNT(*) FROM approval_requests WHERE status = 'pending'"),
            'open_reports' => (int) Database::value("SELECT COUNT(*) FROM discussion_reports WHERE status = 'pending'"),
            'active_clubs' => (int) Database::value("SELECT COUNT(*) FROM clubs WHERE status = 'active'"),
            'published_projects' => (int) Database::value("SELECT COUNT(*) FROM student_projects WHERE status = 'published'"),
            'projects_in_review' => (int) Database::value("SELECT COUNT(*) FROM student_projects WHERE status = 'pending'"),
        ];
        $recentAudit = Database::rows(
            'SELECT a.id, a.actor_id, a.actor_role, a.action, a.entity, a.record_id, a.created_at, u.full_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             ORDER BY a.id DESC LIMIT 10'
        );
        $recentUsers = Database::rows(
            'SELECT id, login_id, full_name, role, status, created_at FROM users ORDER BY id DESC LIMIT 8'
        );
        Response::json(['stats' => $stats, 'recent_audit' => $recentAudit, 'recent_users' => $recentUsers]);
    }

    /* ---------------- colleges ---------------- */

    public function collegesIndex(Request $req): void
    {
        $rows = Database::rows(
            'SELECT c.id, c.code, c.name, c.created_at,
                    (SELECT COUNT(*) FROM departments d WHERE d.college_id = c.id) AS departments
             FROM colleges c ORDER BY c.name'
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function collegesCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('code')->pattern('code', '/^[A-Za-z0-9\-]{2,20}$/', 'Code must be 2-20 letters/digits/dashes.')
          ->required('name')->string('name', 3, 120, 'Name');
        $v->check();
        try {
            Database::exec(
                'INSERT INTO colleges (code, name, created_by) VALUES (?, ?, ?)',
                'ssi',
                [strtoupper(trim($req->str('code'))), trim($req->str('name')), Auth::id()]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_college_code')) {
                throw HttpError::conflict('DUPLICATE', 'A college with that code already exists.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('college.create', 'colleges', $id, ['code' => $req->str('code')]);
        Response::json(['id' => $id], 201);
    }

    public function collegesUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $name = trim($req->str('name'));
        if ($name === '') throw HttpError::badRequest('VALIDATION_FAILED', 'Name is required.');
        $n = Database::exec('UPDATE colleges SET name = ? WHERE id = ?', 'si', [$name, $id]);
        if ($n === 0 && Database::value('SELECT id FROM colleges WHERE id = ?', 'i', [$id]) === null) {
            throw HttpError::notFound('College not found.');
        }
        Audit::log('college.update', 'colleges', $id, ['name' => $name]);
        Response::json(['updated' => true]);
    }

    /* ---------------- departments ---------------- */

    public function departmentsIndex(Request $req): void
    {
        $rows = Database::rows(
            'SELECT d.id, d.code, d.name, d.college_id, c.name AS college_name,
                    (SELECT COUNT(*) FROM students s WHERE s.department_id = d.id) AS students,
                    (SELECT COUNT(*) FROM instructors i WHERE i.department_id = d.id) AS instructors,
                    (SELECT u.full_name FROM hod_assignments h JOIN users u ON u.id = h.user_id
                      WHERE h.department_id = d.id AND h.ended_at IS NULL) AS hod_name
             FROM departments d JOIN colleges c ON c.id = d.college_id
             ORDER BY d.name'
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function departmentsCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('college_id')->required('code')
          ->pattern('code', '/^[A-Za-z0-9\-]{2,20}$/', 'Code must be 2-20 letters/digits/dashes.')
          ->required('name')->string('name', 3, 120, 'Name');
        $v->check();
        $collegeId = (int) $req->input('college_id');
        if (Database::value('SELECT id FROM colleges WHERE id = ?', 'i', [$collegeId]) === null) {
            throw HttpError::notFound('College not found.');
        }
        $programs = $req->input('programs');
        if (!is_array($programs) || count($programs) < 1 || count($programs) > 30) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'Add at least one program to the department.');
        }
        $cleanPrograms = [];
        $seen = [];
        foreach ($programs as $program) {
            if (!is_array($program)) throw HttpError::badRequest('VALIDATION_FAILED', 'Each program must have a name and type.');
            $name = trim((string)($program['name'] ?? ''));
            $type = (string)($program['type'] ?? 'regular');
            if (mb_strlen($name) < 3 || mb_strlen($name) > 120 || !in_array($type, ['regular','extension','summer'], true)) {
                throw HttpError::badRequest('VALIDATION_FAILED', 'Each program needs a valid name and type.');
            }
            $key = mb_strtolower($name);
            if (isset($seen[$key])) throw HttpError::badRequest('VALIDATION_FAILED', 'Program names must be unique.');
            $seen[$key] = true;
            $cleanPrograms[] = [$name, $type];
        }
        try {
            $id = Database::tx(function () use ($collegeId, $req, $cleanPrograms) {
                Database::exec(
                    'INSERT INTO departments (college_id, code, name, created_by) VALUES (?, ?, ?, ?)',
                    'issi',
                    [$collegeId, strtoupper(trim($req->str('code'))), trim($req->str('name')), Auth::id()]
                );
                $id = Database::insertId();
                foreach ($cleanPrograms as [$name, $type]) {
                    Database::exec('INSERT INTO programs (department_id, name, type) VALUES (?, ?, ?)', 'iss', [$id, $name, $type]);
                }
                return $id;
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_dept_code')) {
                throw HttpError::conflict('DUPLICATE', 'A department with that code already exists.');
            }
            throw $e;
        }
        Audit::log('department.create', 'departments', $id, ['code' => $req->str('code'), 'program_count' => count($cleanPrograms)]);
        Response::json(['id' => $id], 201);
    }

    public function departmentsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $name = trim($req->str('name'));
        $collegeId = $req->int('college_id');
        if ($name === '') throw HttpError::badRequest('VALIDATION_FAILED', 'Name is required.');
        if ($collegeId) {
            Database::exec('UPDATE departments SET name = ?, college_id = ? WHERE id = ?', 'sii', [$name, $collegeId, $id]);
        } else {
            Database::exec('UPDATE departments SET name = ? WHERE id = ?', 'si', [$name, $id]);
        }
        Audit::log('department.update', 'departments', $id, ['name' => $name]);
        Response::json(['updated' => true]);
    }

    /* ---------------- staff accounts ---------------- */

    public function staffIndex(Request $req): void
    {
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(100, max(1, $req->queryInt('limit', 25) ?? 25));
        $offset = ($page - 1) * $limit;
        $role = $req->queryStr('role');           // instructor|student
        $status = $req->queryStr('status');
        $q = trim($req->queryStr('q'));
        $dept = $req->queryInt('department_id');

        $where = ["u.role IN ('instructor','student')"];
        $types = '';
        $params = [];
        if ($role === 'hod') {
            $where[] = "u.role = 'instructor' AND EXISTS (SELECT 1 FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL)";
        } elseif ($role === 'instructor') {
            $where[] = "u.role = 'instructor' AND NOT EXISTS (SELECT 1 FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL)";
        } elseif ($role === 'student') { $where[] = "u.role = 'student'"; }
        if (in_array($status, ['active', 'suspended', 'deactivated'], true)) { $where[] = 'u.status = ?'; $types .= 's'; $params[] = $status; }
        if ($dept) {
            if ($role === 'student') { $where[] = 's.department_id = ?'; $types .= 'i'; $params[] = $dept; }
            elseif (in_array($role, ['instructor','hod'], true)) { $where[] = 'i.department_id = ?'; $types .= 'i'; $params[] = $dept; }
        }
        if ($q !== '') {
            $where[] = '(u.login_id LIKE ? OR u.full_name LIKE ?)';
            $types .= 'ss';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value(
            "SELECT COUNT(*) FROM users u
             LEFT JOIN students s ON s.user_id = u.id
             LEFT JOIN instructors i ON i.user_id = u.id
             WHERE $whereSql",
            $types,
            $params
        );
        $rows = Database::rows(
            "SELECT u.id, u.login_id, u.full_name,
                    CASE WHEN u.role = 'instructor' AND EXISTS (SELECT 1 FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL) THEN 'hod' ELSE u.role END AS role,
                    u.status, u.phone, u.email,
                    u.must_change_password, u.last_login_at, u.created_at,
                    COALESCE(s.department_id, i.department_id) AS department_id, i.title,
                    COALESCE(d1.name, d2.name) AS department_name,
                    (SELECT blocked_until FROM login_throttle_state t WHERE t.login_id = u.login_id AND t.blocked_until > NOW()) AS locked_until
             FROM users u
             LEFT JOIN students s ON s.user_id = u.id
             LEFT JOIN instructors i ON i.user_id = u.id
             LEFT JOIN departments d1 ON d1.id = s.department_id
             LEFT JOIN departments d2 ON d2.id = i.department_id
             WHERE $whereSql
             ORDER BY u.full_name
             LIMIT ? OFFSET ?",
            $types . 'ii',
            array_merge($params, [$limit, $offset])
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows, 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total]]);
    }

    /** Create an instructor/staff account (students only via official list). */
    public function staffCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('login_id')->string('login_id', 3, 32, 'Login ID')
          ->required('full_name')->string('full_name', 3, 120, 'Full name')
          ->required('department_id')
          ->required('password')->string('password', 8, 200, 'Password')
          ->pattern('phone', '/^\+?[0-9][0-9\s\-]{6,19}$/', 'Phone number is invalid.', 'Phone')
          ->email('email', 'Email')
          ->oneOf('role', ['instructor', 'hod'], 'Role');
        $v->check();

        $loginId = strtoupper(trim($req->str('login_id')));
        $pattern = App::setting('login_id_pattern', '^WCU[A-Z0-9]{6}$');
        if (!preg_match('~' . $pattern . '~u', $loginId)) {
            throw HttpError::unprocessable('VALIDATION_FAILED',
                App::setting('login_id_pattern_hint') ?: 'ID format is invalid.',
                ['login_id' => App::setting('login_id_pattern_hint') ?: 'ID format is invalid.']);
        }
        $deptId = (int) $req->input('department_id');
        if (Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$deptId]) === null) {
            throw HttpError::notFound('Department not found.');
        }

        $role = $req->str('role') ?: 'instructor';
        try {
            $userId = Database::tx(function () use ($loginId, $deptId, $req, $role) {
                if ($role === 'hod') {
                    Database::row('SELECT id FROM departments WHERE id = ? FOR UPDATE', 'i', [$deptId]);
                    if (Database::value('SELECT id FROM hod_assignments WHERE department_id = ? AND ended_at IS NULL', 'i', [$deptId]) !== null) {
                        throw HttpError::conflict('HOD_EXISTS', 'This department already has an active HOD. Use Assign HOD to replace them.');
                    }
                }
                Database::exec(
                    "INSERT INTO users (login_id, password_hash, role, status, full_name, phone, email, created_by, must_change_password)
                     VALUES (?, ?, 'instructor', 'active', ?, ?, ?, ?, 1)",
                    'sssssi',
                    [
                        $loginId,
                        password_hash($req->str('password'), PASSWORD_DEFAULT),
                        trim($req->str('full_name')),
                        preg_replace('/\s+/', '', $req->str('phone')) ?: null,
                        trim($req->str('email')) ?: null,
                        Auth::id(),
                    ]
                );
                $uid = Database::insertId();
                Database::exec(
                    'INSERT INTO instructors (user_id, department_id, title) VALUES (?, ?, ?)',
                    'iis',
                    [$uid, $deptId, trim($req->str('title')) ?: null]
                );
                if ($role === 'hod') {
                    Database::exec('INSERT INTO hod_assignments (department_id, user_id, assigned_by) VALUES (?, ?, ?)',
                        'iii', [$deptId, $uid, Auth::id()]);
                }
                return $uid;
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_users_login')) {
                throw HttpError::conflict('DUPLICATE', 'An account with that ID already exists.');
            }
            throw $e;
        }
        Audit::log('staff.create', 'users', $userId, ['login_id' => $loginId, 'department_id' => $deptId, 'role' => $role]);
        Response::json(['id' => $userId, 'login_id' => $loginId], 201);
    }

    /** Edit an instructor/staff account (name, department, contact, login ID). */
    public function staffUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $user = Database::row(
            "SELECT id, login_id, role, full_name FROM users WHERE id = ? AND role IN ('instructor','student')",
            'i', [$id]
        );
        if ($user === null) throw HttpError::notFound('Account not found.');

        $v = Validator::make()->input($req->body());
        $v->string('full_name', 3, 120, 'Full name')
          ->pattern('phone', '/^\+?[0-9][0-9\s\-]{6,19}$/', 'Phone number is invalid.', 'Phone')
          ->email('email', 'Email');
        $v->check();

        $fullName = trim($req->str('full_name') ?: $user['full_name'] ?? '');
        $loginId = strtoupper(trim($req->str('login_id') ?: ''));
        if ($loginId !== '' && $loginId !== $user['login_id']) {
            $pattern = App::setting('login_id_pattern', '^WCU[A-Z0-9]{6}$');
            if (!preg_match('~' . $pattern . '~u', $loginId)) {
                throw HttpError::unprocessable('VALIDATION_FAILED',
                    App::setting('login_id_pattern_hint') ?: 'ID format is invalid.',
                    ['login_id' => App::setting('login_id_pattern_hint') ?: 'ID format is invalid.']);
            }
            $taken = Database::value('SELECT id FROM users WHERE login_id = ? AND id <> ?', 'si', [$loginId, $id]);
            if ($taken !== null) {
                throw HttpError::conflict('DUPLICATE', 'An account with that ID already exists.');
            }
        }
        $deptId = $req->int('department_id');
        if ($deptId && $user['role'] === 'instructor') {
            if (Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$deptId]) === null) {
                throw HttpError::notFound('Department not found.');
            }
            $assignedDept = Database::value('SELECT department_id FROM hod_assignments WHERE user_id = ? AND ended_at IS NULL LIMIT 1', 'i', [$id]);
            if ($assignedDept !== null && (int)$assignedDept !== $deptId) {
                throw HttpError::conflict('HOD_ASSIGNED', 'End the current HOD assignment before changing this account’s department.');
            }
        } else {
            $deptId = 0;
        }

        try {
            Database::tx(function () use ($id, $user, $fullName, $loginId, $deptId, $req) {
                Database::exec(
                    'UPDATE users SET full_name = ?, phone = ?, email = ?, login_id = ? WHERE id = ?',
                    'ssssi',
                    [
                        $fullName !== '' ? $fullName : $user['full_name'],
                        preg_replace('/\s+/', '', $req->str('phone')) ?: null,
                        trim($req->str('email')) ?: null,
                        $loginId !== '' ? $loginId : $user['login_id'],
                        $id,
                    ]
                );
                if ($deptId && $user['role'] === 'instructor') {
                    Database::exec(
                        'UPDATE instructors SET department_id = ?, title = ? WHERE user_id = ?',
                        'isi',
                        [$deptId, trim($req->str('title')) ?: null, $id]
                    );
                }
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_users_login')) {
                throw HttpError::conflict('DUPLICATE', 'An account with that ID already exists.');
            }
            throw $e;
        }
        Audit::log('staff.update', 'users', $id, ['login_id' => $loginId ?: $user['login_id']]);
        Response::json(['updated' => true]);
    }

    public function staffUpdateStatus(Request $req): void
    {
        $id = (int) $req->param('id');
        $status = $req->str('status');
        if (!in_array($status, ['active', 'suspended', 'deactivated'], true)) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'Invalid status.');
        }
        $target = Database::row("SELECT id, role, status FROM users WHERE id = ? AND role <> 'admin'", 'i', [$id]);
        if ($target === null) throw HttpError::notFound('Account not found.');
        if ($status !== 'active') {
            // never suspend the admin — guarded by role <> 'admin' above
            Database::exec('UPDATE users SET status = ? WHERE id = ?', 'si', [$status, $id]);
            Throttle::unlock((string) Database::value('SELECT login_id FROM users WHERE id = ?', 'i', [$id]));
        } else {
            Database::exec("UPDATE users SET status = 'active' WHERE id = ?", 'i', [$id]);
        }
        Audit::log('account.status', 'users', $id, ['status' => $status]);
        Response::json(['updated' => true, 'status' => $status]);
    }

    public function staffUnlock(Request $req): void
    {
        $loginId = strtoupper(trim($req->str('login_id')));
        $target = Database::row("SELECT id FROM users WHERE login_id = ? AND role <> 'admin'", 's', [$loginId]);
        if ($target === null) throw HttpError::notFound('Account not found.');
        Throttle::unlock($loginId);
        Audit::log('account.unlock', 'users', (int) $target['id'], ['login_id' => $loginId]);
        Response::json(['unlocked' => true, 'login_id' => $loginId]);
    }

    /* ---------------- HOD assignments ---------------- */

    public function hodIndex(Request $req): void
    {
        $rows = Database::rows(
            'SELECT h.id, h.department_id, d.name AS department_name, h.user_id, u.login_id, u.full_name,
                    h.assigned_at, h.ended_at, h.assigned_by
             FROM hod_assignments h
             JOIN departments d ON d.id = h.department_id
             JOIN users u ON u.id = h.user_id
             ORDER BY h.ended_at IS NOT NULL, h.assigned_at DESC'
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['is_active'] = $r['ended_at'] === null;
        }
        Response::json(['items' => $rows]);
    }

    /** Assign (or replace) a HOD — end old + start new in ONE transaction. */
    public function hodAssign(Request $req): void
    {
        $deptId = (int) $req->input('department_id');
        $userId = (int) $req->input('user_id');
        if ($deptId <= 0 || $userId <= 0) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'department_id and user_id are required.');
        }
        if (Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$deptId]) === null) {
            throw HttpError::notFound('Department not found.');
        }
        $user = Database::row("SELECT id, role, status FROM users WHERE id = ? AND role IN ('instructor','admin')", 'i', [$userId]);
        if ($user === null || $user['status'] !== 'active') {
            throw HttpError::badRequest('VALIDATION_FAILED', 'The user must be an active staff account.');
        }
        // instructors belong to a department row; if missing, require one for teaching context
        $instr = Database::row('SELECT id FROM instructors WHERE user_id = ?', 'i', [$userId]);
        if ($instr === null) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'The user has no staff (instructor) record.');
        }

        try {
            Database::tx(function () use ($deptId, $userId) {
                Database::exec(
                    'UPDATE hod_assignments SET ended_at = NOW(), ended_by = ?
                     WHERE department_id = ? AND ended_at IS NULL',
                    'ii',
                    [Auth::id(), $deptId]
                );
                Database::exec(
                    'INSERT INTO hod_assignments (department_id, user_id, assigned_by) VALUES (?, ?, ?)',
                    'iii',
                    [$deptId, $userId, Auth::id()]
                );
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_hod_one_active')) {
                throw HttpError::conflict('HOD_EXISTS', 'This department already has an active HOD.');
            }
            throw $e;
        }
        Audit::log('hod.assign', 'hod_assignments', null, ['department_id' => $deptId, 'user_id' => $userId]);
        Response::json(['assigned' => true], 201);
    }

    public function hodEnd(Request $req): void
    {
        $deptId = (int) $req->input('department_id');
        $n = Database::exec(
            'UPDATE hod_assignments SET ended_at = NOW(), ended_by = ? WHERE department_id = ? AND ended_at IS NULL',
            'ii',
            [Auth::id(), $deptId]
        );
        if ($n === 0) throw HttpError::conflict('NO_ACTIVE_HOD', 'This department has no active HOD.');
        Audit::log('hod.end', 'hod_assignments', null, ['department_id' => $deptId]);
        Response::json(['ended' => true]);
    }

    /* ---------------- academic years / semesters / programs ---------------- */

    public function yearsIndex(Request $req): void
    {
        $rows = Database::rows(
            'SELECT y.id, y.name, y.starts_on, y.ends_on, y.is_current,
                    (SELECT COUNT(*) FROM semesters s WHERE s.academic_year_id = y.id) AS semesters,
                    (SELECT COUNT(*) FROM batches b WHERE b.academic_year_id = y.id) AS batches
             FROM academic_years y ORDER BY y.starts_on DESC'
        );
        foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['is_current'] = (bool) $r['is_current']; }
        Response::json(['items' => $rows]);
    }

    public function yearsCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('name')->string('name', 4, 20, 'Name')
          ->required('starts_on')->required('ends_on');
        $v->check();
        if (strtotime($req->str('ends_on')) <= strtotime($req->str('starts_on'))) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End date must be after start date.');
        }
        $isCurrent = $req->input('is_current') ? 1 : 0;
        try {
            $id = Database::tx(function () use ($req, $isCurrent) {
                if ($isCurrent) Database::exec('UPDATE academic_years SET is_current = 0');
                Database::exec(
                    'INSERT INTO academic_years (name, starts_on, ends_on, is_current) VALUES (?, ?, ?, ?)',
                    'sssi',
                    [trim($req->str('name')), $req->str('starts_on'), $req->str('ends_on'), $isCurrent]
                );
                return Database::insertId();
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_year_name')) {
                throw HttpError::conflict('DUPLICATE', 'That academic year already exists.');
            }
            throw $e;
        }
        Audit::log('academic_year.create', 'academic_years', $id, ['name' => $req->str('name')]);
        Response::json(['id' => $id], 201);
    }

    public function yearsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $isCurrent = $req->input('is_current');
        if (Database::value('SELECT id FROM academic_years WHERE id = ?', 'i', [$id]) === null) {
            throw HttpError::notFound('Academic year not found.');
        }
        if ($isCurrent === null && trim($req->str('name')) === '') {
            throw HttpError::unprocessable('NOTHING_TO_UPDATE', 'Send a name or is_current to update.');
        }
        Database::tx(function () use ($id, $isCurrent, $req) {
            if ($isCurrent !== null) {
                if ($isCurrent) Database::exec('UPDATE academic_years SET is_current = 0');
                Database::exec('UPDATE academic_years SET is_current = ? WHERE id = ?', 'ii', [$isCurrent ? 1 : 0, $id]);
            }
            $name = trim($req->str('name'));
            if ($name !== '') Database::exec('UPDATE academic_years SET name = ? WHERE id = ?', 'si', [$name, $id]);
        });
        Audit::log('academic_year.update', 'academic_years', $id, []);
        Response::json(['updated' => true]);
    }

    public function semestersIndex(Request $req): void
    {
        $yearId = $req->queryInt('academic_year_id');
        $where = '1=1';
        $types = '';
        $params = [];
        if ($yearId) { $where = 's.academic_year_id = ?'; $types = 'i'; $params[] = $yearId; }
        $rows = Database::rows(
            "SELECT s.*, y.name AS year_name,
                    (SELECT COUNT(*) FROM course_offerings o WHERE o.semester_id = s.id) AS offerings
             FROM semesters s JOIN academic_years y ON y.id = s.academic_year_id
             WHERE $where ORDER BY y.starts_on DESC, s.term_order",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function semestersUpsert(Request $req): void
    {
        $id = $req->int('id');
        $v = Validator::make()->input($req->body());
        $v->required('academic_year_id')->required('name')->string('name', 2, 30, 'Name')
          ->required('term_order')->intRange('term_order', 1, 6)
          ->required('starts_on')->required('ends_on')
          ->datetime('registration_opens_at')->datetime('registration_closes_at');
        $v->check();

        if ($req->str('registration_opens_at') && $req->str('registration_closes_at')
            && strtotime($req->str('registration_closes_at')) <= strtotime($req->str('registration_opens_at'))) {
            throw HttpError::unprocessable('VALIDATION_FAILED',
                'Registration window close must be after open.',
                ['registration_closes_at' => 'Must be after the opening time.']);
        }
        if (strtotime($req->str('ends_on')) <= strtotime($req->str('starts_on'))) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End date must be after start date.');
        }

        if ($id > 0) {
            Database::exec(
                'UPDATE semesters SET name = ?, term_order = ?, starts_on = ?, ends_on = ?,
                        registration_opens_at = ?, registration_closes_at = ? WHERE id = ?',
                'sissssi',
                [
                    trim($req->str('name')), (int) $req->input('term_order'),
                    $req->str('starts_on'), $req->str('ends_on'),
                    $req->str('registration_opens_at') ?: null,
                    $req->str('registration_closes_at') ?: null,
                    $id,
                ]
            );
            Audit::log('semester.update', 'semesters', $id, []);
            Response::json(['id' => $id, 'updated' => true]);
        }

        try {
            Database::exec(
                'INSERT INTO semesters (academic_year_id, name, term_order, starts_on, ends_on, registration_opens_at, registration_closes_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                'isissss',
                [
                    (int) $req->input('academic_year_id'), trim($req->str('name')),
                    (int) $req->input('term_order'), $req->str('starts_on'), $req->str('ends_on'),
                    $req->str('registration_opens_at') ?: null,
                    $req->str('registration_closes_at') ?: null,
                ]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_semester')) {
                throw HttpError::conflict('DUPLICATE', 'That semester already exists in the year.');
            }
            throw $e;
        }
        $newId = Database::insertId();
        Audit::log('semester.create', 'semesters', $newId, []);
        Response::json(['id' => $newId], 201);
    }

    public function programsIndex(Request $req): void
    {
        $dept = $req->queryInt('department_id');
        $where = '1=1';
        $types = '';
        $params = [];
        if ($dept) { $where = 'p.department_id = ?'; $types = 'i'; $params[] = $dept; }
        $rows = Database::rows(
            "SELECT p.id, p.department_id, p.name, p.type, d.name AS department_name
             FROM programs p JOIN departments d ON d.id = p.department_id
             WHERE $where ORDER BY d.name, p.name",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function programsCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('department_id')->required('name')->string('name', 3, 120, 'Name')
          ->oneOf('type', ['regular', 'extension', 'summer']);
        $v->check();
        try {
            Database::exec(
                'INSERT INTO programs (department_id, name, type) VALUES (?, ?, ?)',
                'iss',
                [(int) $req->input('department_id'), trim($req->str('name')), $req->str('type') ?: 'regular']
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_program')) {
                throw HttpError::conflict('DUPLICATE', 'That program already exists in the department.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('program.create', 'programs', $id, []);
        Response::json(['id' => $id], 201);
    }

    /* ---------------- courses (any department) ---------------- */

    public function coursesIndex(Request $req): void
    {
        $dept = $req->queryInt('department_id');
        $where = '1=1';
        $types = '';
        $params = [];
        if ($dept) { $where = 'c.department_id = ?'; $types = 'i'; $params[] = $dept; }
        $rows = Database::rows(
            "SELECT c.id, c.department_id, d.name AS department_name, c.code, c.title, c.credits, c.year_level, c.status
             FROM courses c JOIN departments d ON d.id = c.department_id
             WHERE $where ORDER BY d.name, c.code",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /** Import a department's course catalog from a CSV, preserving existing codes. */
    public function coursesImport(Request $req): void
    {
        $department = $req->int('department_id') ?? 0;
        if ($department < 1 || !Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$department])) {
            throw HttpError::unprocessable('INVALID_DEPARTMENT', 'Select a valid department.');
        }
        $csv = $req->str('csv');
        if (trim($csv) === '' || strlen($csv) > 2 * 1048576) {
            throw HttpError::unprocessable('INVALID_CSV', 'Provide a CSV file up to 2 MB.');
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, preg_replace('/^\xEF\xBB\xBF/', '', $csv));
        rewind($stream);
        $header = fgetcsv($stream, 0, ',', '"', '');
        $header = array_map(static fn($v) => strtolower(trim((string) $v)), $header ?: []);
        $required = ['code', 'title', 'credits', 'year_level'];
        if (count($header) !== count(array_unique($header)) || array_diff($required, $header)) {
            fclose($stream);
            throw HttpError::unprocessable('INVALID_CSV', 'CSV must include code, title, credits and year_level columns.');
        }
        $rows = [];
        $errors = [];
        $line = 1;
        while (($values = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $line++;
            if (count($values) === 1 && trim((string) $values[0]) === '') continue;
            if ($line > 1001) { fclose($stream); throw HttpError::unprocessable('INVALID_CSV', 'Import at most 1,000 rows at a time.'); }
            if (count($values) !== count($header)) { $errors[] = "Row $line has an incorrect number of columns."; continue; }
            $record = array_combine($header, array_map(static fn($v) => trim((string) $v), $values));
            $code = strtoupper($record['code']);
            $title = $record['title'];
            $credits = $record['credits'];
            $year = $record['year_level'];
            $description = $record['description'] ?? '';
            if (mb_strlen($code) < 2 || mb_strlen($code) > 20 || mb_strlen($title) < 3 || mb_strlen($title) > 160 ||
                !ctype_digit($credits) || (int) $credits > 20 || !ctype_digit($year) || (int) $year < 1 || (int) $year > 7 ||
                mb_strlen($description) > 5000) {
                $errors[] = "Row $line has an invalid code, title, credits (0–20), year (1–7), or description.";
                continue;
            }
            $rows[] = [$line, $code, $title, (int) $credits, (int) $year, $description ?: null];
        }
        fclose($stream);
        if ($errors) throw HttpError::unprocessable('INVALID_CSV', implode(' ', array_slice($errors, 0, 10)) . ' No courses were imported.');
        if (!$rows) throw HttpError::unprocessable('INVALID_CSV', 'The CSV contains no course rows.');

        $result = Database::tx(function () use ($department, $rows) {
            $existing = [];
            foreach (Database::rows('SELECT code FROM courses WHERE department_id = ?', 'i', [$department]) as $r) {
                $existing[strtoupper($r['code'])] = true;
            }
            $imported = 0;
            $skipped = [];
            foreach ($rows as [$line, $code, $title, $credits, $year, $description]) {
                if (isset($existing[$code])) { $skipped[] = "Row $line: $code already exists."; continue; }
                try {
                    Database::exec(
                        'INSERT INTO courses (department_id, code, title, credits, year_level, description, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)',
                        'issiisi', [$department, $code, $title, $credits, $year, $description, Auth::id()]
                    );
                } catch (mysqli_sql_exception $e) {
                    if ((int) $e->getCode() !== 1062) throw $e;
                    $skipped[] = "Row $line: $code already exists.";
                    continue;
                }
                $existing[$code] = true;
                $imported++;
            }
            return ['imported' => $imported, 'skipped' => count($skipped), 'details' => array_slice($skipped, 0, 20)];
        });
        Audit::log('course.import', 'courses', null, ['department_id' => $department] + $result);
        Response::json($result);
    }

    public function coursesCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('department_id')->required('code')->string('code', 2, 20, 'Code')
          ->required('title')->string('title', 3, 160, 'Title')
          ->intRange('credits', 0, 20)->intRange('year_level', 1, 7);
        $v->check();
        try {
            Database::exec(
                'INSERT INTO courses (department_id, code, title, credits, year_level, description, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                'issiisi',
                [
                    (int) $req->input('department_id'), strtoupper(trim($req->str('code'))),
                    trim($req->str('title')), (int) ($req->input('credits') ?? 3),
                    $req->int('year_level'), trim($req->str('description')) ?: null, Auth::id(),
                ]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_course_code')) {
                throw HttpError::conflict('DUPLICATE', 'That course code already exists in the department.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('course.create', 'courses', $id, ['code' => $req->str('code')]);
        Response::json(['id' => $id], 201);
    }

    public function coursesUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $title = trim($req->str('title'));
        $credits = $req->int('credits');
        $status = $req->str('status');
        $yearLevel = $req->int('year_level');
        if (Database::value('SELECT id FROM courses WHERE id = ?', 'i', [$id]) === null) {
            throw HttpError::notFound('Course not found.');
        }
        if ($title === '' && $credits === null && $yearLevel === null && !in_array($status, ['active', 'retired'], true)) {
            throw HttpError::unprocessable('NOTHING_TO_UPDATE', 'Send a field to update (title, credits, year_level or status).');
        }
        if ($title !== '') Database::exec('UPDATE courses SET title = ? WHERE id = ?', 'si', [$title, $id]);
        if ($credits !== null) Database::exec('UPDATE courses SET credits = ? WHERE id = ?', 'ii', [$credits, $id]);
        if ($yearLevel !== null) Database::exec('UPDATE courses SET year_level = ? WHERE id = ?', 'ii', [$yearLevel, $id]);
        if (in_array($status, ['active', 'retired'], true)) {
            Database::exec('UPDATE courses SET status = ? WHERE id = ?', 'si', [$status, $id]);
        }
        Audit::log('course.update', 'courses', $id, []);
        Response::json(['updated' => true]);
    }

    /* ---------------- security ---------------- */

    public function securityAttempts(Request $req): void
    {
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(200, max(1, $req->queryInt('limit', 50) ?? 50));
        $offset = ($page - 1) * $limit;
        $loginId = strtoupper(trim($req->queryStr('login_id')));
        $onlyFail = $req->queryStr('outcome') === 'failed';

        $where = ['1=1'];
        $types = '';
        $params = [];
        if ($loginId !== '') { $where[] = 'login_id = ?'; $types .= 's'; $params[] = $loginId; }
        if ($onlyFail) $where[] = 'success = 0 AND blocked = 0';
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value("SELECT COUNT(*) FROM login_attempts WHERE $whereSql", $types, $params);
        $rows = Database::rows(
            "SELECT id, login_id, success, blocked, ip, attempted_at FROM login_attempts
             WHERE $whereSql ORDER BY id DESC LIMIT ? OFFSET ?",
            $types . 'ii',
            array_merge($params, [$limit, $offset])
        );
        $locked = Database::rows(
            "SELECT t.login_id, t.blocked_until, u.full_name
             FROM login_throttle_state t LEFT JOIN users u ON u.login_id = t.login_id
             WHERE t.blocked_until > NOW() ORDER BY t.blocked_until DESC"
        );
        Response::json([
            'items' => $rows,
            'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total],
            'locked_accounts' => $locked,
        ]);
    }

    public function ipBlocksIndex(Request $req): void
    {
        $rows = Database::rows('SELECT * FROM ip_blocks ORDER BY id DESC LIMIT 100');
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function ipBlocksCreate(Request $req): void
    {
        $ip = trim($req->str('ip'));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'A valid IP address is required.', ['ip' => 'Invalid IP.']);
        }
        Throttle::blockIp($ip, trim($req->str('reason')) ?: null, Auth::id(), $req->str('expires_at') ?: null);
        Audit::log('security.ip_block', 'ip_blocks', null, ['ip' => $ip, 'warning' => 'shared campus IP possible']);
        Response::json(['blocked' => true, 'ip' => $ip,
            'warning' => 'Remember that many users may share one campus IP address.'], 201);
    }

    public function ipBlocksDelete(Request $req): void
    {
        $id = (int) $req->param('id');
        $ip = Database::value('SELECT ip FROM ip_blocks WHERE id = ?', 'i', [$id]);
        if ($ip === null) throw HttpError::notFound('Block not found.');
        Database::exec('DELETE FROM ip_blocks WHERE id = ?', 'i', [$id]);
        Audit::log('security.ip_unblock', 'ip_blocks', $id, ['ip' => $ip]);
        Response::json(['removed' => true]);
    }

    /* ---------------- audit logs ---------------- */

    public function auditIndex(Request $req): void
    {
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(200, max(1, $req->queryInt('limit', 50) ?? 50));
        $offset = ($page - 1) * $limit;

        $where = ['1=1'];
        $types = '';
        $params = [];
        foreach (['action', 'entity', 'actor_role'] as $f) {
            $val = $req->queryStr($f);
            if ($val !== '') { $where[] = "$f = ?"; $types .= 's'; $params[] = $val; }
        }
        if ($req->queryStr('from') !== '') { $where[] = 'a.created_at >= ?'; $types .= 's'; $params[] = $req->queryStr('from'); }
        if ($req->queryStr('to') !== '') { $where[] = 'a.created_at <= ?'; $types .= 's'; $params[] = $req->queryStr('to') . ' 23:59:59'; }
        $q = trim($req->queryStr('q'));
        if ($q !== '') {
            $where[] = '(a.action LIKE ? OR a.entity LIKE ? OR u.login_id LIKE ? OR u.full_name LIKE ?)';
            $types .= 'ssss';
            array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value(
            "SELECT COUNT(*) FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id WHERE $whereSql",
            $types,
            $params
        );
        $rows = Database::rows(
            "SELECT a.id, a.actor_id, a.actor_role, a.action, a.entity, a.record_id, a.context, a.ip, a.created_at,
                    u.login_id, u.full_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             WHERE $whereSql ORDER BY a.id DESC LIMIT ? OFFSET ?",
            $types . 'ii',
            array_merge($params, [$limit, $offset])
        );
        $rows = Audit::present($rows);
        Response::json(['items' => $rows, 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total]]);
    }

    public function auditExport(Request $req): void
    {
        $rows = Database::rows(
            "SELECT a.id, a.created_at, COALESCE(u.login_id, a.actor_role) AS actor, a.action, a.entity,
                    a.record_id, a.ip, a.context
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             ORDER BY a.id DESC LIMIT 5000"
        );
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="audit_logs_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['id', 'created_at', 'actor', 'action', 'entity', 'record_id', 'ip', 'context']);
        foreach ($rows as $r) {
            fputcsv($out, [$r['id'], $r['created_at'], $r['actor'], $r['action'], $r['entity'],
                $r['record_id'], $r['ip'], $r['context']]);
        }
        fclose($out);
        exit;
    }

    /* ---------------- backups ---------------- */

    public function backupsIndex(Request $req): void
    {
        Response::json(['items' => BackupService::list()]);
    }

    public function backupsCreate(Request $req): void
    {
        $record = BackupService::create((int) Auth::id(), trim($req->str('note')) ?: null);
        Response::json(['backup' => $record], 201);
    }

    public function backupsShow(Request $req): void
    {
        $record = BackupService::record((int) $req->param('id'));
        if ($record === null) throw HttpError::notFound('Backup not found.');
        Response::json(['backup' => $record]);
    }

    /** Stream a backup file for download (admin only). */
    public function backupsDownload(Request $req): void
    {
        $record = BackupService::record((int) $req->param('id'));
        if ($record === null) throw HttpError::notFound('Backup not found.');
        $path = App::storagePath('backups/' . $record['filename']);
        if (!is_file($path)) throw HttpError::notFound('Backup file is missing from storage.');
        Audit::log('backup.download', 'backup_records', (int) $record['id'], ['filename' => $record['filename']]);
        header('Content-Type: application/gzip');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: attachment; filename="' . basename($record['filename']) . '"');
        readfile($path);
        exit;
    }

    /** Delete a backup record and its file (the live DB is never touched). */
    public function backupsDelete(Request $req): void
    {
        $record = BackupService::record((int) $req->param('id'));
        if ($record === null) throw HttpError::notFound('Backup not found.');
        $path = App::storagePath('backups/' . $record['filename']);
        if (is_file($path)) unlink($path);
        if (is_file($path . '.sha256')) unlink($path . '.sha256');
        Database::exec('DELETE FROM backup_records WHERE id = ?', 'i', [(int) $record['id']]);
        Audit::log('backup.delete', 'backup_records', (int) $record['id'], ['filename' => $record['filename']]);
        Response::json(['deleted' => true]);
    }

    /** Cross-department offerings overview (admin oversight, spec §7/§8). */
    public function offeringsIndex(Request $req): void
    {
        $rows = Database::rows(
            "SELECT o.id, o.course_id, c.code, c.title, d.name AS department_name,
                    y.name AS year_name, s.name AS semester_name, o.capacity, o.status,
                    (SELECT COUNT(*) FROM course_registrations cr
                      WHERE cr.offering_id = o.id AND cr.status = 'active') AS registered,
                    (SELECT GROUP_CONCAT(u.full_name SEPARATOR ', ')
                       FROM instructor_course_assignments ica JOIN users u ON u.id = ica.user_id
                      WHERE ica.offering_id = o.id) AS instructors
             FROM course_offerings o
             JOIN courses c ON c.id = o.course_id
             JOIN departments d ON d.id = c.department_id
             JOIN semesters s ON s.id = o.semester_id
             JOIN academic_years y ON y.id = o.academic_year_id
             ORDER BY d.name, c.code"
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['course_id'] = (int) $r['course_id'];
            $r['capacity'] = $r['capacity'] !== null ? (int) $r['capacity'] : null;
            $r['registered'] = (int) $r['registered'];
            $r['instructors'] = $r['instructors'] ?? '';
        }
        Response::json(['items' => $rows]);
    }

    /** Cross-department sections overview (admin oversight, spec §8). */
    public function sectionsIndex(Request $req): void
    {
        $rows = Database::rows(
            "SELECT sec.id, sec.name, sec.capacity,
                    b.label AS batch_label, p.name AS program_name, d.name AS department_name,
                    (SELECT COUNT(*) FROM student_section_placements sp
                      WHERE sp.section_id = sec.id AND sp.status = 'active') AS students
             FROM sections sec
             JOIN batches b ON b.id = sec.batch_id
             JOIN programs p ON p.id = b.program_id
             JOIN departments d ON d.id = p.department_id
             ORDER BY d.name, b.label, sec.name"
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['capacity'] = $r['capacity'] !== null ? (int) $r['capacity'] : null;
            $r['students'] = (int) $r['students'];
        }
        Response::json(['items' => $rows]);
    }

    /* ---------------- university announcements (spec §9) ---------------- */

    public function announcementsIndex(Request $req): void
    {
        $rows = Database::rows(
            "SELECT a.id, a.scope, a.visibility, a.title, a.body, a.status, a.published_at, a.created_at,
                    u.full_name AS author_name
             FROM announcements a LEFT JOIN users u ON u.id = a.author_id
             WHERE a.scope = 'university'
             ORDER BY a.id DESC LIMIT 200"
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function announcementsCreate(Request $req): void
    {
        $actor = Auth::requireUser();
        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->required('body')->string('body', 1, 20000, 'Body')
          ->oneOf('visibility', ['public', 'internal'])
          ->oneOf('status', ['draft', 'published', 'archived']);
        $v->check();
        $visibility = $req->str('visibility') ?: 'internal';
        $status = $req->str('status') ?: 'published';
        $id = AnnouncementService::insert([
            'author_id' => (int) $actor['id'],
            'scope' => 'university',
            'department_id' => null,
            'offering_id' => null,
            'club_id' => null,
            'visibility' => $visibility,
            'title' => trim($req->str('title')),
            'body' => trim($req->str('body')),
            'status' => $status,
            'published_at' => $status === 'published' ? date('Y-m-d H:i:s') : null,
            'expires_at' => null,
        ]);
        Audit::log('announcement.create', 'announcements', $id, ['scope' => 'university', 'visibility' => $visibility]);
        Response::json(['id' => $id], 201);
    }

    public function announcementsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        if (Database::value("SELECT id FROM announcements WHERE id = ? AND scope = 'university'", 'i', [$id]) === null) {
            throw HttpError::notFound('Announcement not found.');
        }
        $title = trim($req->str('title'));
        $body = trim($req->str('body'));
        $visibility = $req->str('visibility');
        $status = $req->str('status');
        $okVis = in_array($visibility, ['public', 'internal'], true);
        $okStatus = in_array($status, ['draft', 'published', 'archived'], true);
        if ($title === '' && $body === '' && !$okVis && !$okStatus) {
            throw HttpError::unprocessable('NOTHING_TO_UPDATE', 'Send a title, body, visibility or status to update.');
        }
        if ($title !== '') Database::exec('UPDATE announcements SET title = ? WHERE id = ?', 'si', [$title, $id]);
        if ($body !== '') Database::exec('UPDATE announcements SET body = ? WHERE id = ?', 'si', [$body, $id]);
        if ($okVis) Database::exec('UPDATE announcements SET visibility = ? WHERE id = ?', 'si', [$visibility, $id]);
        if ($okStatus) {
            Database::exec(
                "UPDATE announcements SET status = ?, published_at = IF(? = 'published', NOW(), published_at) WHERE id = ?",
                'ssi',
                [$status, $status, $id]
            );
        }
        Audit::log('announcement.update', 'announcements', $id, []);
        Response::json(['updated' => true]);
    }

    public function announcementsDelete(Request $req): void
    {
        $id = (int) $req->param('id');
        if (Database::value("SELECT id FROM announcements WHERE id = ? AND scope = 'university'", 'i', [$id]) === null) {
            throw HttpError::notFound('Announcement not found.');
        }
        Database::exec('DELETE FROM announcements WHERE id = ?', 'i', [$id]);
        Audit::log('announcement.delete', 'announcements', $id, []);
        Response::json(['deleted' => true]);
    }

    /* ---------------- settings ---------------- */

    private const EDITABLE_SETTINGS = [
        'login_id_pattern', 'login_id_pattern_hint', 'file_allowed_types', 'file_max_bytes',
        'password_min_length', 'admin_ip_allowlist', 'app_name', 'institution_name',
    ];

    public function settingsShow(Request $req): void
    {
        $out = [];
        foreach (self::EDITABLE_SETTINGS as $k) {
            $out[$k] = App::setting($k);
        }
        Response::json(['settings' => $out]);
    }

    public function settingsUpdate(Request $req): void
    {
        $body = $req->body();
        $updated = [];
        foreach (self::EDITABLE_SETTINGS as $k) {
            if (!array_key_exists($k, $body)) continue;
            $value = (string) $body[$k];
            if ($k === 'login_id_pattern') {
                if (@preg_match('~' . $value . '~u', '') === false) {
                    throw HttpError::unprocessable('VALIDATION_FAILED', 'Invalid regular expression.', ['login_id_pattern' => 'Invalid regex.']);
                }
            }
            if ($k === 'file_max_bytes') {
                $n = (int) $value;
                if ($n < 1048576 || $n > 52428800) {
                    throw HttpError::unprocessable('VALIDATION_FAILED', 'File size limit must be between 1 MB and 50 MB.', ['file_max_bytes' => 'Out of range.']);
                }
                $value = (string) $n;
            }
            if ($k === 'password_min_length') {
                $n = (int) $value;
                if ($n < 6 || $n > 64) {
                    throw HttpError::unprocessable('VALIDATION_FAILED', 'Password length must be 6-64.', ['password_min_length' => 'Out of range.']);
                }
                $value = (string) $n;
            }
            Database::exec(
                'INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at)
                 VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()',
                'ssi',
                [$k, $value, Auth::id()]
            );
            $updated[$k] = $value;
        }
        if (!$updated) throw HttpError::badRequest('VALIDATION_FAILED', 'No editable settings provided.');
        Audit::log('settings.update', 'system_settings', null, ['keys' => array_keys($updated)]);
        Response::json(['updated' => $updated]);
    }
}

<?php
/**
 * Head of Department console — own department only (spec §5).
 * Official student list, students, batches/sections, placements, courses,
 * offerings, instructor assignments, schedules, rooms, registrations,
 * announcements, department audit slice.
 */
final class HodController
{
    private function dept(): int
    {
        return Auth::requireHodDepartment();
    }

    /* ---------------- overview ---------------- */

    public function overview(Request $req): void
    {
        $dept = $this->dept();
        $stats = [
            'students' => (int) Database::value('SELECT COUNT(*) FROM students WHERE department_id = ?', 'i', [$dept]),
            'official_list' => (int) Database::value('SELECT COUNT(*) FROM official_student_list WHERE department_id = ?', 'i', [$dept]),
            'instructors' => (int) Database::value('SELECT COUNT(*) FROM instructors WHERE department_id = ?', 'i', [$dept]),
            'courses' => (int) Database::value("SELECT COUNT(*) FROM courses WHERE department_id = ? AND status = 'active'", 'i', [$dept]),
            'offerings' => (int) Database::value(
                'SELECT COUNT(*) FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE c.department_id = ?',
                'i',
                [$dept]
            ),
            'active_registrations' => (int) Database::value(
                "SELECT COUNT(*) FROM course_registrations r
                 JOIN course_offerings o ON o.id = r.offering_id
                 JOIN courses c ON c.id = o.course_id
                 WHERE c.department_id = ? AND c.status = 'active' AND r.status = 'active'",
                'i',
                [$dept]
            ),
            'sections' => (int) Database::value(
                'SELECT COUNT(*) FROM sections s JOIN batches b ON b.id = s.batch_id WHERE b.department_id = ?',
                'i',
                [$dept]
            ),
            'batches' => (int) Database::value('SELECT COUNT(*) FROM batches WHERE department_id = ?', 'i', [$dept]),
        ];
        // schedule conflicts are pre-computed cheaply: overlapping weekly slots
        $conflicts = Database::rows(
            "SELECT a.id AS a_id, b.id AS b_id
             FROM class_schedules a
             JOIN class_schedules b ON a.id < b.id
                AND (a.room_id = b.room_id OR a.instructor_id = b.instructor_id OR a.section_id = b.section_id)
                AND a.day_of_week = b.day_of_week
                AND a.start_time < b.end_time AND a.end_time > b.start_time
                AND (a.valid_from <= b.valid_to AND a.valid_to >= b.valid_from)
             JOIN course_offerings o1 ON o1.id = a.offering_id
             JOIN courses c1 ON c1.id = o1.course_id AND c1.department_id = ?
             LIMIT 20",
            'i',
            [$dept]
        );
        $stats['schedule_conflicts'] = count($conflicts);
        // Release 3 — community counts, scoped to the department
        $stats['pending_approvals'] = (int) Database::value(
            "SELECT COUNT(*) FROM approval_requests WHERE department_id = ? AND status = 'pending'", 'i', [$dept]
        );
        $stats['open_reports'] = (int) Database::value(
            "SELECT COUNT(*) FROM discussion_reports r
             JOIN discussion_comments c ON c.id = r.comment_id
             JOIN discussions d ON d.id = c.discussion_id
             LEFT JOIN course_offerings o ON o.id = d.offering_id
             LEFT JOIN courses cc ON cc.id = o.course_id
             WHERE r.status = 'pending' AND (d.department_id = ? OR cc.department_id = ?)",
            'ii', [$dept, $dept]
        );
        $stats['active_clubs'] = (int) Database::value(
            "SELECT COUNT(*) FROM clubs WHERE department_id = ? AND status = 'active'", 'i', [$dept]
        );
        $stats['published_projects'] = (int) Database::value(
            "SELECT COUNT(*) FROM student_projects p JOIN students s ON s.id = p.student_id
             WHERE s.department_id = ? AND p.status = 'published'", 'i', [$dept]
        );

        $recent = Database::rows(
            "SELECT a.id, a.action, a.entity, a.record_id, a.created_at, u.full_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             WHERE (a.actor_id IN (SELECT user_id FROM instructors WHERE department_id = ?))
                OR (a.entity IN ('departments','batches','sections','placements','offerings')
                    AND JSON_EXTRACT(a.context, '$.department_id') = ?)
             ORDER BY a.id DESC LIMIT 10",
            'ii',
            [$dept, $dept]
        );
        Response::json(['stats' => $stats, 'conflicts' => $conflicts, 'recent_activity' => $recent]);
    }

    /* ---------------- official student list ---------------- */

    public function officialListIndex(Request $req): void
    {
        $dept = Auth::role() === 'admin' ? ($req->queryInt('department_id') ?? 0) : $this->dept();
        if ($dept <= 0) throw HttpError::badRequest('VALIDATION_FAILED', 'department_id is required.');
        $rows = Database::rows(
            'SELECT o.id, o.student_id, o.full_name, o.year, o.section, o.uploaded_at,
                    u.id AS account_id, u.status AS account_status
             FROM official_student_list o
             LEFT JOIN users u ON u.login_id = o.student_id
             WHERE o.department_id = ? ORDER BY o.full_name',
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows, 'department_id' => $dept]);
    }

    /**
     * Import official list — CSV (Student ID, Full name) or pasted rows.
     * Existing rows are updated (name), new ones appended. Department-scoped.
     */
    public function officialListImport(Request $req): void
    {
        $dept = $this->dept();
        $content = trim($req->str('content'));

        // optional file upload (CSV) — structured data, not a storage file
        $file = $req->file('file');
        if ($file && ($file['error'] ?? -1) === UPLOAD_ERR_OK) {
            if ((int) $file['size'] > 2 * 1048576) {
                throw new HttpError(413, 'FILE_TOO_LARGE', 'List file exceeds 2 MB.');
            }
            $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'txt'], true)) {
                throw HttpError::unsupportedMediaType('FILE_TYPE_NOT_ALLOWED', 'Only CSV files are accepted.');
            }
            $content = (string) file_get_contents($file['tmp_name']);
        }
        if ($content === '') {
            throw HttpError::badRequest('VALIDATION_FAILED', 'Provide a CSV file or pasted rows.');
        }

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $imported = 0;
        $skipped = 0;
        $errors = [];
        $pattern = App::setting('login_id_pattern', '^WCU[A-Z0-9]{6}$');
        $lineNo = 0;

        Database::tx(function () use ($lines, $dept, &$imported, &$skipped, &$errors, $pattern, &$lineNo) {
            foreach ($lines as $line) {
                $lineNo++;
                $line = trim($line);
                if ($line === '') continue;
                // header row
                if ($lineNo === 1 && preg_match('/student\s*id|login\s*id/i', $line)) continue;

                $parts = str_getcsv($line);
                if (count($parts) < 4) { $skipped++; $errors[] = "line $lineNo: needs Student ID, Full name, Year, and Section"; continue; }
                $studentId = strtoupper(trim((string) $parts[0]));
                $fullName = trim((string) $parts[1]);
                $year = trim((string) $parts[2]);
                $section = trim((string) $parts[3]);
                if ($fullName === '' || $year === '' || $section === '' || !preg_match('~' . $pattern . '~u', $studentId)) {
                    $skipped++; $errors[] = "line $lineNo: invalid ID, name, year, or section"; continue;
                }
                // replace-or-insert (upsert on department+student_id)
                Database::exec(
                    'INSERT INTO official_student_list (department_id, student_id, full_name, year, section, uploaded_by, uploaded_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE full_name = VALUES(full_name), year = VALUES(year), section = VALUES(section), uploaded_by = VALUES(uploaded_by), uploaded_at = NOW()',
                    'issssi',
                    [$dept, $studentId, $fullName, $year, $section, Auth::id()]
                );
                $imported++;
            }
        });

        Audit::log('official_list.import', 'official_student_list', null,
            ['department_id' => $dept, 'imported' => $imported, 'skipped' => $skipped]);
        Response::json(['imported' => $imported, 'skipped' => $skipped, 'errors' => array_slice($errors, 0, 20)]);
    }

    /**
     * Reset an account that was registered with someone else's ID back to its
     * real owner (spec §4): issues a temporary password + audit record.
     */
    public function officialListResetOwner(Request $req): void
    {
        $dept = $this->dept();
        $loginId = strtoupper(trim($req->str('student_id')));
        $listed = Database::row(
            'SELECT id FROM official_student_list WHERE department_id = ? AND student_id = ?',
            'is',
            [$dept, $loginId]
        );
        if ($listed === null) throw HttpError::notFound('That ID is not on your official list.');
        $account = Database::row("SELECT id, role FROM users WHERE login_id = ?", 's', [$loginId]);
        if ($account === null) throw HttpError::conflict('NO_ACCOUNT', 'No account exists for that ID.');
        if ($account['role'] !== 'student') {
            throw HttpError::forbidden('Only student accounts can be reset this way.');
        }
        $temp = 'Temp' . bin2hex(random_bytes(4));
        Database::exec(
            "UPDATE users SET password_hash = ?, must_change_password = 1, status = 'active' WHERE id = ?",
            'si',
            [password_hash($temp, PASSWORD_DEFAULT), (int) $account['id']]
        );
        Throttle::unlock($loginId);
        Audit::log('account.reset_owner', 'users', (int) $account['id'],
            ['login_id' => $loginId, 'department_id' => $dept]);
        Response::json(['login_id' => $loginId, 'temporary_password' => $temp, 'must_change_password' => true]);
    }

    /* ---------------- students & instructors ---------------- */

    public function studentsIndex(Request $req): void
    {
        $dept = $this->dept();
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(100, max(1, $req->queryInt('limit', 25) ?? 25));
        $offset = ($page - 1) * $limit;
        $q = trim($req->queryStr('q'));
        $yearId = $req->queryInt('academic_year_id');

        $where = ['s.department_id = ?'];
        $types = 'i';
        $params = [$dept];
        if ($q !== '') { $where[] = '(u.login_id LIKE ? OR u.full_name LIKE ?)'; $types .= 'ss'; $params[] = "%$q%"; $params[] = "%$q%"; }
        if ($yearId) { $where[] = 'p.academic_year_id = ?'; $types .= 'i'; $params[] = $yearId; }
        $whereSql = implode(' AND ', $where);

        // Show one current placement per student, even after a transfer or promotion.
        $placementJoin = "LEFT JOIN student_section_placements p ON p.id = (
            SELECT p2.id FROM student_section_placements p2
            JOIN academic_years y2 ON y2.id = p2.academic_year_id
            WHERE p2.student_id = s.id AND p2.status = 'active'
            ORDER BY y2.is_current DESC, y2.starts_on DESC, p2.id DESC LIMIT 1
        )";

        $total = (int) Database::value(
            "SELECT COUNT(*) FROM students s
             JOIN users u ON u.id = s.user_id
             $placementJoin
             WHERE $whereSql",
            $types,
            $params
        );
        $rows = Database::rows(
            "SELECT s.id, s.year AS study_year, u.id AS user_id, u.login_id, u.full_name, u.status, u.phone, u.email,
                    p.academic_year_id, p.section_id, p.batch_id, p.status AS placement_status,
                    COALESCE(sec.name, s.section) AS section_name, b.label AS batch_label
             FROM students s
             JOIN users u ON u.id = s.user_id
             $placementJoin
             LEFT JOIN sections sec ON sec.id = p.section_id
             LEFT JOIN batches b ON b.id = p.batch_id
             WHERE $whereSql
             ORDER BY (s.year IS NULL OR s.year = ''), CAST(s.year AS UNSIGNED), s.year,
                      COALESCE(sec.name, s.section), u.full_name, s.id
             LIMIT ? OFFSET ?",
            $types . 'ii',
            array_merge($params, [$limit, $offset])
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows, 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total]]);
    }

    /** Update the student's study level when promoted or correcting a record. */
    public function updateStudyYear(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $level = $req->int('study_year_level');
        $labels = [1 => '1st Year', 2 => '2nd Year', 3 => '3rd Year', 4 => '4th Year',
            5 => '5th Year', 6 => '6th Year', 7 => '7th Year'];
        if ($level === null || !isset($labels[$level])) {
            throw HttpError::unprocessable('INVALID_STUDY_YEAR', 'Select a study year from 1 to 7.');
        }
        $student = Database::row('SELECT id, year FROM students WHERE id = ? AND department_id = ?', 'ii', [$id, $dept]);
        if (!$student) throw HttpError::notFound('Student not found in your department.');
        Database::exec('UPDATE students SET year = ? WHERE id = ?', 'si', [$labels[$level], $id]);
        Audit::log('student.study_year.update', 'students', $id, ['old' => $student['year'], 'new' => $labels[$level]]);
        Response::json(['study_year' => $labels[$level]]);
    }

    public function instructorsIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            'SELECT i.id, u.id AS user_id, u.login_id, u.full_name, u.status, i.title,
                    (SELECT COUNT(*) FROM instructor_course_assignments a WHERE a.user_id = u.id) AS offerings,
                    (SELECT h.id FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL) AS is_hod
             FROM instructors i JOIN users u ON u.id = i.user_id
             WHERE i.department_id = ? ORDER BY u.full_name',
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /* ---------------- batches & sections ---------------- */

    public function batchesIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            'SELECT b.id, b.label, b.status, b.program_id, b.academic_year_id,
                    p.name AS program_name, y.name AS year_name,
                    (SELECT COUNT(*) FROM sections s WHERE s.batch_id = b.id) AS sections,
                    (SELECT COUNT(*) FROM student_section_placements pl WHERE pl.batch_id = b.id AND pl.status = \'active\') AS students
             FROM batches b
             JOIN programs p ON p.id = b.program_id
             JOIN academic_years y ON y.id = b.academic_year_id
             WHERE b.department_id = ? ORDER BY y.starts_on DESC, b.label',
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function batchesCreate(Request $req): void
    {
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('program_id')->required('academic_year_id')->required('label')->string('label', 2, 40, 'Label')
          ->oneOf('status', ['active', 'completed']);
        $v->check();
        $program = Database::row('SELECT id, department_id FROM programs WHERE id = ?', 'i', [(int)$req->input('program_id')]);
        if (!$program || (int)$program['department_id'] !== $dept) throw HttpError::forbidden('Invalid department program.');
        $sections = $req->input('sections', []);
        if (!is_array($sections) || count($sections) < 1 || count($sections) > 100)
            throw HttpError::unprocessable('INVALID_SECTIONS', 'Provide 1–100 section names.');
        $names = [];
        foreach ($sections as $name) {
            if (!is_string($name) || ($name = trim($name)) === '' || mb_strlen($name) > 20 || isset($names[mb_strtolower($name)]))
                throw HttpError::unprocessable('INVALID_SECTIONS', 'Section names must be unique and at most 20 characters.');
            $names[mb_strtolower($name)] = $name;
        }
        try {
            $id = Database::tx(function () use ($dept, $req, $names) {
                Database::exec('INSERT INTO batches (department_id, program_id, academic_year_id, label, status, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    'iiissi', [$dept, (int)$req->input('program_id'), (int)$req->input('academic_year_id'), trim($req->str('label')), $req->str('status') ?: 'active', Auth::id()]);
                $id = Database::insertId();
                foreach ($names as $name) Database::exec('INSERT INTO sections (batch_id, name) VALUES (?, ?)', 'is', [$id, $name]);
                return $id;
            });
        } catch (mysqli_sql_exception $e) {
            if ((int)$e->getCode() === 1062) throw HttpError::conflict('DUPLICATE', 'Batch or section already exists.');
            throw $e;
        }
        Audit::log('batch.create', 'batches', $id, ['department_id'=>$dept, 'sections'=>array_values($names)]);
        Response::json(['id'=>$id], 201);
    }

    public function batchesUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value('SELECT id FROM batches WHERE id = ? AND department_id = ?', 'ii', [$id, $dept]);
        if ($own === null) throw HttpError::notFound('Batch not found.');
        $status = $req->str('status');
        if (in_array($status, ['active', 'completed'], true)) {
            Database::exec('UPDATE batches SET status = ? WHERE id = ?', 'si', [$status, $id]);
        }
        $label = trim($req->str('label'));
        if ($label !== '') Database::exec('UPDATE batches SET label = ? WHERE id = ?', 'si', [$label, $id]);
        Audit::log('batch.update', 'batches', $id, []);
        Response::json(['updated' => true]);
    }

    public function sectionsIndex(Request $req): void
    {
        $dept = $this->dept();
        $batchId = $req->queryInt('batch_id');
        $where = 'b.department_id = ?';
        $types = 'i';
        $params = [$dept];
        if ($batchId) { $where .= ' AND s.batch_id = ?'; $types .= 'i'; $params[] = $batchId; }
        $rows = Database::rows(
            "SELECT s.id, s.batch_id, s.name, s.capacity, b.label AS batch_label,
                    b.academic_year_id, y.name AS academic_year_name,
                    (SELECT GROUP_CONCAT(DISTINCT st.year) FROM student_section_placements p
                     JOIN students st ON st.id = p.student_id
                     WHERE p.section_id = s.id AND p.status = 'active') AS study_years,
                    (SELECT COUNT(*) FROM student_section_placements p
                      WHERE p.section_id = s.id AND p.status = 'active') AS students
             FROM sections s JOIN batches b ON b.id = s.batch_id
             JOIN academic_years y ON y.id = b.academic_year_id
             WHERE $where ORDER BY b.label, s.name",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function sectionsCreate(Request $req): void
    {
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('batch_id')->required('name')->string('name', 1, 20, 'Name')->intRange('capacity', 1, 5000);
        $v->check();
        $batch = Database::value('SELECT id FROM batches WHERE id = ? AND department_id = ?', 'ii',
            [(int) $req->input('batch_id'), $dept]);
        if ($batch === null) throw HttpError::forbidden('That batch belongs to another department.');
        try {
            Database::exec(
                'INSERT INTO sections (batch_id, name, capacity) VALUES (?, ?, ?)',
                'isi',
                [(int) $req->input('batch_id'), trim($req->str('name')), $req->int('capacity')]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_section')) {
                throw HttpError::conflict('DUPLICATE', 'That section already exists in the batch.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('section.create', 'sections', $id, []);
        Response::json(['id' => $id], 201);
    }

    public function sectionsUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            'SELECT s.id FROM sections s JOIN batches b ON b.id = s.batch_id WHERE s.id = ? AND b.department_id = ?',
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Section not found.');
        $cap = $req->int('capacity');
        if ($cap !== null) Database::exec('UPDATE sections SET capacity = ? WHERE id = ?', 'ii', [$cap, $id]);
        Response::json(['updated' => true]);
    }

    /* ---------------- placements ---------------- */

    public function placementsIndex(Request $req): void
    {
        $dept = $this->dept();
        $yearId = $req->queryInt('academic_year_id');
        $batchId = $req->queryInt('batch_id');
        $sectionId = $req->queryInt('section_id');

        $where = ['b.department_id = ?'];
        $types = 'i';
        $params = [$dept];
        if ($yearId) { $where[] = 'p.academic_year_id = ?'; $types .= 'i'; $params[] = $yearId; }
        if ($batchId) { $where[] = 'p.batch_id = ?'; $types .= 'i'; $params[] = $batchId; }
        if ($sectionId) { $where[] = 'p.section_id = ?'; $types .= 'i'; $params[] = $sectionId; }
        $rows = Database::rows(
            'SELECT p.id, p.student_id, u.login_id, u.full_name, p.academic_year_id, y.name AS year_name,
                    p.batch_id, b.label AS batch_label, p.section_id, s.name AS section_name,
                    p.status, p.placed_at, p.updated_at
             FROM student_section_placements p
             JOIN students st ON st.id = p.student_id
             JOIN users u ON u.id = st.user_id
             JOIN batches b ON b.id = p.batch_id
             JOIN sections s ON s.id = p.section_id
             JOIN academic_years y ON y.id = p.academic_year_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY u.full_name',
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /** Place (or move) a student — one row per year, history always written. */
    public function placementsSave(Request $req): void
    {
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('student_id')->required('academic_year_id')->required('batch_id')->required('section_id')
          ->oneOf('status', ['active', 'completed', 'transferred', 'cancelled']);
        $v->check();

        $studentId = (int) $req->input('student_id');
        $yearId = (int) $req->input('academic_year_id');
        $batchId = (int) $req->input('batch_id');
        $sectionId = (int) $req->input('section_id');
        $status = $req->str('status') ?: 'active';

        // scope: student must belong to this department
        $inDept = Database::value('SELECT id FROM students WHERE id = ? AND department_id = ?', 'ii', [$studentId, $dept]);
        if ($inDept === null) throw HttpError::forbidden('That student is not in your department.');
        // scope: batch/section must belong to this department
        $batchOk = Database::value('SELECT id FROM batches WHERE id = ? AND department_id = ?', 'ii', [$batchId, $dept]);
        if ($batchOk === null) throw HttpError::forbidden('That batch is not in your department.');
        $secOk = Database::value('SELECT id FROM sections WHERE id = ? AND batch_id = ?', 'ii', [$sectionId, $batchId]);
        if ($secOk === null) throw HttpError::badRequest('VALIDATION_FAILED', 'The section does not belong to that batch.');
        if (Database::value('SELECT id FROM academic_years WHERE id = ?', 'i', [$yearId]) === null) {
            throw HttpError::notFound('Academic year not found.');
        }

        $result = Database::tx(function () use ($studentId, $yearId, $batchId, $sectionId, $status) {
            $existing = Database::row(
                'SELECT * FROM student_section_placements WHERE student_id = ? AND academic_year_id = ? FOR UPDATE',
                'ii',
                [$studentId, $yearId]
            );
            $reason = null;
            if ($existing) {
                Database::exec(
                    'UPDATE student_section_placements
                     SET batch_id = ?, section_id = ?, status = ?, placed_by = ?, updated_at = NOW()
                     WHERE id = ?',
                    'iisii',
                    [$batchId, $sectionId, $status, Auth::id(), (int) $existing['id']]
                );
                $placementId = (int) $existing['id'];
                $old = $existing;
            } else {
                Database::exec(
                    'INSERT INTO student_section_placements
                        (student_id, academic_year_id, batch_id, section_id, status, placed_by)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    'iiiisi',
                    [$studentId, $yearId, $batchId, $sectionId, $status, Auth::id()]
                );
                $placementId = Database::insertId();
                $old = null;
            }
            // history row for EVERY change (spec §7)
            Database::exec(
                'INSERT INTO placement_history
                    (placement_id, student_id, academic_year_id, old_batch_id, new_batch_id,
                     old_section_id, new_section_id, old_status, new_status, changed_by, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiiiiissis',
                [
                    $placementId, $studentId, $yearId,
                    $old ? (int) $old['batch_id'] : null, $batchId,
                    $old ? (int) $old['section_id'] : null, $sectionId,
                    $old ? $old['status'] : null, $status,
                    Auth::id(), $reason,
                ]
            );
            return $placementId;
        });

        Audit::log('placement.save', 'student_section_placements', $result,
            ['student_id' => $studentId, 'year_id' => $yearId, 'section_id' => $sectionId, 'status' => $status]);
        Response::json(['id' => $result], 201);
    }

    public function placementsHistory(Request $req): void
    {
        $dept = $this->dept();
        $studentId = $req->queryInt('student_id');
        $where = 'st.department_id = ?';
        $types = 'i';
        $params = [$dept];
        if ($studentId) { $where .= ' AND h.student_id = ?'; $types .= 'i'; $params[] = $studentId; }
        $rows = Database::rows(
            "SELECT h.*, u.login_id, u.full_name, ch.full_name AS changed_by_name
             FROM placement_history h
             JOIN students st ON st.id = h.student_id
             JOIN users u ON u.id = st.user_id
             LEFT JOIN users ch ON ch.id = h.changed_by
             WHERE $where
             ORDER BY h.changed_at DESC LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /* ---------------- courses & offerings ---------------- */

    public function coursesIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            "SELECT id, code, title, credits, year_level, status FROM courses
             WHERE department_id = ? ORDER BY code",
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /** Import a department's course catalog from a CSV, preserving existing codes. */
    public function coursesImport(Request $req): void
    {
        $department = $this->dept();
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
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('code')->string('code', 2, 20, 'Code')
          ->required('title')->string('title', 3, 160, 'Title')
          ->intRange('credits', 0, 20)->intRange('year_level', 1, 7);
        $v->check();
        try {
            Database::exec(
                'INSERT INTO courses (department_id, code, title, credits, year_level, description, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                'issiisi',
                [$dept, strtoupper(trim($req->str('code'))), trim($req->str('title')),
                 (int) ($req->input('credits') ?? 3), $req->int('year_level'),
                 trim($req->str('description')) ?: null, Auth::id()]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_course_code')) {
                throw HttpError::conflict('DUPLICATE', 'That course code already exists.');
            }
            throw $e;
        }
        $id = Database::insertId();
        $yr = Database::row('SELECT id FROM academic_years ORDER BY is_current DESC, starts_on DESC, id DESC LIMIT 1');
        if ($yr !== null) {
            $sem = Database::row(
                'SELECT id FROM semesters WHERE academic_year_id = ? ORDER BY term_order ASC, id DESC LIMIT 1',
                'i',
                [(int) $yr['id']]
            );
            if ($sem !== null) {
                Database::exec(
                    'INSERT IGNORE INTO course_offerings (course_id, academic_year_id, semester_id, status) VALUES (?, ?, ?, \'planned\')',
                    'iii',
                    [$id, (int) $yr['id'], (int) $sem['id']]
                );
            }
        }
        Audit::log('course.create', 'courses', $id, ['department_id' => $dept]);
        Response::json(['id' => $id], 201);
    }

    public function coursesUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        if (Database::value('SELECT id FROM courses WHERE id = ? AND department_id = ?', 'ii', [$id, $dept]) === null) {
            throw HttpError::notFound('Course not found.');
        }
        $title = trim($req->str('title'));
        $status = $req->str('status');
        if ($title === '' && !in_array($status, ['active', 'retired'], true)) {
            throw HttpError::unprocessable('NOTHING_TO_UPDATE', 'Send a title or a status to update.');
        }
        if ($title !== '') Database::exec('UPDATE courses SET title = ? WHERE id = ?', 'si', [$title, $id]);
        if ($status === 'retired') {
            Database::tx(function () use ($id) {
                Database::exec("UPDATE courses SET status = 'retired' WHERE id = ?", 'i', [$id]);
                Database::exec("UPDATE course_offerings SET status = 'closed' WHERE course_id = ?", 'i', [$id]);
                Database::exec(
                    "UPDATE course_registrations r
                     JOIN course_offerings o ON o.id = r.offering_id
                     SET r.status = 'dropped', r.changed_at = NOW(), r.changed_by = ?
                     WHERE o.course_id = ? AND r.status = 'active'",
                    'ii',
                    [Auth::id(), $id]
                );
            });
        } elseif ($status === 'active') {
            Database::exec('UPDATE courses SET status = ? WHERE id = ?', 'si', [$status, $id]);
        }
        $credits = $req->int('credits');
        if ($credits !== null) Database::exec('UPDATE courses SET credits = ? WHERE id = ?', 'ii', [$credits, $id]);
        Audit::log('course.update', 'courses', $id, []);
        Response::json(['updated' => true]);
    }

    public function offeringsIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            "SELECT o.id, o.course_id, c.code, c.title, c.year_level, o.academic_year_id, y.name AS year_name,
                    o.semester_id, s.name AS semester_name, o.capacity, o.status,
                    (SELECT GROUP_CONCAT(os.section_id ORDER BY os.section_id)
                     FROM offering_sections os WHERE os.offering_id = o.id) AS target_section_ids,
                    (SELECT COUNT(*) FROM instructor_course_assignments a WHERE a.offering_id = o.id) AS instructors,
                    (SELECT COUNT(*) FROM course_registrations r WHERE r.offering_id = o.id AND r.status = 'active') AS registered
             FROM course_offerings o
             JOIN courses c ON c.id = o.course_id
             JOIN academic_years y ON y.id = o.academic_year_id
             JOIN semesters s ON s.id = o.semester_id
             WHERE c.department_id = ? AND c.status = 'active'
             ORDER BY y.starts_on DESC, s.term_order, c.code",
            'i',
            [$dept]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['instructors'] = (int) $r['instructors'];
            $r['registered'] = (int) $r['registered'];
        }
        Response::json(['items' => $rows]);
    }

    public function offeringsCreate(Request $req): void
    {
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('course_id')->required('academic_year_id')->required('semester_id')->intRange('capacity', 1, 10000)
          ->oneOf('status', ['planned', 'open', 'closed']);
        $v->check();

        $course = Database::row('SELECT id, department_id FROM courses WHERE id = ?', 'i', [(int) $req->input('course_id')]);
        if ($course === null || (int) $course['department_id'] !== $dept) {
            throw HttpError::forbidden('That course belongs to another department.');
        }
        // semester must belong to the given year
        $sem = Database::value('SELECT id FROM semesters WHERE id = ? AND academic_year_id = ?',
            'ii', [(int) $req->input('semester_id'), (int) $req->input('academic_year_id')]);
        if ($sem === null) throw HttpError::badRequest('VALIDATION_FAILED', 'Semester/year mismatch.');

        // optional target sections
        $targetSections = $req->input('section_ids');
        if (!is_array($targetSections)) $targetSections = [];

        try {
            $id = Database::tx(function () use ($req, $dept, $targetSections) {
                Database::exec(
                    'INSERT INTO course_offerings (course_id, academic_year_id, semester_id, capacity, status, created_by)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    'iiiisi',
                    [
                        (int) $req->input('course_id'), (int) $req->input('academic_year_id'),
                        (int) $req->input('semester_id'),
                        $req->int('capacity'), $req->str('status') ?: 'planned', Auth::id(),
                    ]
                );
                $oid = Database::insertId();
                foreach ($targetSections as $sid) {
                    $sid = (int) $sid;
                    $ok = Database::value(
                        'SELECT s.id FROM sections s JOIN batches b ON b.id = s.batch_id
                         WHERE s.id = ? AND b.department_id = ?',
                        'ii',
                        [$sid, $dept]
                    );
                    if ($ok !== null) {
                        Database::exec('INSERT IGNORE INTO offering_sections (offering_id, section_id) VALUES (?, ?)', 'ii', [$oid, $sid]);
                    }
                }
                return $oid;
            });
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_offering')) {
                throw HttpError::conflict('DUPLICATE', 'That course is already offered in this semester.');
            }
            throw $e;
        }
        Audit::log('offering.create', 'course_offerings', $id, ['course_id' => $req->input('course_id')]);
        Response::json(['id' => $id], 201);
    }

    public function offeringsUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $this->ownOffering($id, $dept);
        $status = $req->str('status');
        if (in_array($status, ['planned', 'open', 'closed'], true)) {
            Database::exec('UPDATE course_offerings SET status = ? WHERE id = ?', 'si', [$status, $id]);
        }
        $cap = $req->int('capacity');
        if ($cap !== null) Database::exec('UPDATE course_offerings SET capacity = ? WHERE id = ?', 'ii', [$cap, $id]);

        // replace target sections when provided
        $target = $req->input('section_ids');
        if (is_array($target)) {
            Database::tx(function () use ($id, $target, $dept) {
                Database::exec('DELETE FROM offering_sections WHERE offering_id = ?', 'i', [$id]);
                foreach ($target as $sid) {
                    $sid = (int) $sid;
                    $ok = Database::value(
                        'SELECT s.id FROM sections s JOIN batches b ON b.id = s.batch_id WHERE s.id = ? AND b.department_id = ?',
                        'ii', [$sid, $dept]
                    );
                    if ($ok !== null) {
                        Database::exec('INSERT IGNORE INTO offering_sections (offering_id, section_id) VALUES (?, ?)', 'ii', [$id, $sid]);
                    }
                }
            });
        }
        Audit::log('offering.update', 'course_offerings', $id, []);
        Response::json(['updated' => true]);
    }

    /** Assign / unassign instructors (cross-dept needs explicit row, spec §8). */
    public function offeringsAssignInstructor(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $this->ownOffering($id, $dept);
        $cStatus = Database::value(
            'SELECT c.status FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE o.id = ?',
            'i',
            [$id]
        );
        if ($cStatus !== 'active') {
            throw HttpError::conflict('COURSE_RETIRED', 'Cannot assign an instructor to a retired course.');
        }
        $userId = (int) $req->input('user_id');
        if ($userId <= 0) throw HttpError::badRequest('VALIDATION_FAILED', 'user_id is required.');

        $instr = Database::row('SELECT id, department_id FROM instructors WHERE user_id = ?', 'i', [$userId]);
        if ($instr === null) throw HttpError::badRequest('VALIDATION_FAILED', 'That user is not an instructor.');
        if ((int) $instr['department_id'] !== $dept) {
            // cross-department: allowed, but only via this explicit assignment (recorded)
        }
        try {
            Database::exec(
                'INSERT INTO instructor_course_assignments (offering_id, user_id, is_lead, assigned_by) VALUES (?, ?, 0, ?)',
                'iii',
                [$id, $userId, Auth::id()]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_ica')) {
                throw HttpError::conflict('DUPLICATE', 'That instructor is already assigned.');
            }
            throw $e;
        }
        Audit::log('instructor.assign', 'instructor_course_assignments', null,
            ['offering_id' => $id, 'user_id' => $userId]);
        Response::json(['assigned' => true], 201);
    }

    public function offeringsUnassignInstructor(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $this->ownOffering($id, $dept);
        $userId = (int) $req->param('user_id');
        $n = Database::exec(
            'DELETE FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
            'ii',
            [$id, $userId]
        );
        if ($n === 0) throw HttpError::notFound('Assignment not found.');
        Audit::log('instructor.unassign', 'instructor_course_assignments', null,
            ['offering_id' => $id, 'user_id' => $userId]);
        Response::json(['removed' => true]);
    }

    public function offeringInstructors(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $this->ownOffering($id, $dept);
        $rows = Database::rows(
            'SELECT a.id, a.user_id, u.login_id, u.full_name, a.is_lead
             FROM instructor_course_assignments a JOIN users u ON u.id = a.user_id
             WHERE a.offering_id = ? ORDER BY a.is_lead DESC, u.full_name',
            'i',
            [$id]
        );
        Response::json(['items' => $rows]);
    }

    /* ---------------- schedules ---------------- */

    public function schedulesIndex(Request $req): void
    {
        $dept = $this->dept();
        $hasTypes = ScheduleService::hasSessionType();
        $typeColumn = $hasTypes ? 'cs.session_type' : "'lecture' AS session_type";
        $rows = Database::rows(
            "SELECT cs.id, cs.offering_id, c.code, c.title, cs.section_id, sec.name AS section_name,
                    c.year_level, o.academic_year_id, y.name AS academic_year_name, y.is_current,
                    o.semester_id, sem.name AS semester_name, sem.starts_on AS semester_start,
                    sem.ends_on AS semester_end, sem.term_order, $typeColumn,
                    cs.room_id, r.name AS room_name, r.code AS room_code,
                    cs.instructor_id, u.full_name AS instructor_name,
                    cs.day_of_week, cs.start_time, cs.end_time, cs.valid_from, cs.valid_to
             FROM class_schedules cs
             JOIN course_offerings o ON o.id = cs.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN academic_years y ON y.id = o.academic_year_id
             JOIN semesters sem ON sem.id = o.semester_id
             JOIN sections sec ON sec.id = cs.section_id
             JOIN batches b ON b.id = sec.batch_id
             JOIN rooms r ON r.id = cs.room_id
             LEFT JOIN users u ON u.id = cs.instructor_id
             WHERE c.department_id = ? AND c.status = 'active'
             ORDER BY y.is_current DESC, y.starts_on DESC, sem.term_order,
                      FIELD(cs.day_of_week,'monday','tuesday','wednesday','thursday','friday','saturday','sunday'), cs.start_time",
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows, 'supports_session_types' => $hasTypes]);
    }

    public function schedulesCreate(Request $req): void
    {
        $dept = $this->dept();
        $payload = ScheduleService::classPayload($req);
        $this->assertOfferingDepartment($payload['offering_id'], $dept);
        $this->assertSectionDepartment($payload['section_id'], $dept);
        $targets = (int) Database::value('SELECT COUNT(*) FROM offering_sections WHERE offering_id = ?', 'i', [$payload['offering_id']]);
        if ($targets && !(int) Database::value(
            'SELECT COUNT(*) FROM offering_sections WHERE offering_id = ? AND section_id = ?',
            'ii', [$payload['offering_id'], $payload['section_id']]
        )) {
            throw HttpError::unprocessable('SECTION_NOT_TARGETED', 'This offering is not open to the selected section.');
        }

        $id = ScheduleService::checkAndInsertClass($payload, (int) Auth::id());
        Audit::log('schedule.create', 'class_schedules', $id, ['offering_id' => $payload['offering_id']]);
        NotificationService::many(
            NotificationService::sectionStudents((int) $payload['section_id']),
            'schedule',
            'Timetable updated',
            'A new class was scheduled for your section.',
            '/timetable.html'
        );
        Response::json(['id' => $id], 201);
    }

    public function schedulesDelete(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            'SELECT cs.id FROM class_schedules cs
             JOIN course_offerings o ON o.id = cs.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE cs.id = ? AND c.department_id = ?',
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Schedule not found.');
        $removedSectionId = Database::value('SELECT section_id FROM class_schedules WHERE id = ?', 'i', [$id]);
        Database::exec('DELETE FROM class_schedules WHERE id = ?', 'i', [$id]);
        Audit::log('schedule.delete', 'class_schedules', $id, []);
        if ($removedSectionId !== null) {
            NotificationService::many(
                NotificationService::sectionStudents((int) $removedSectionId),
                'schedule',
                'Class removed from timetable',
                'A scheduled class was removed from your section.',
                '/timetable.html'
            );
        }
        Response::json(['deleted' => true]);
    }

    public function examsIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            "SELECT e.id, e.offering_id, c.code, c.title, e.section_id, sec.name AS section_name,
                    e.room_id, r.name AS room_name, e.instructor_id, u.full_name AS instructor_name,
                    e.exam_date, e.start_time, e.end_time
             FROM examination_schedules e
             JOIN course_offerings o ON o.id = e.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN sections sec ON sec.id = e.section_id
             JOIN rooms r ON r.id = e.room_id
             LEFT JOIN users u ON u.id = e.instructor_id
             WHERE c.department_id = ? AND c.status = 'active'
             ORDER BY e.exam_date, e.start_time",
            'i',
            [$dept]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function examsCreate(Request $req): void
    {
        $dept = $this->dept();
        $payload = ScheduleService::examPayload($req);
        $this->assertOfferingDepartment($payload['offering_id'], $dept);
        $this->assertSectionDepartment($payload['section_id'], $dept);
        $id = ScheduleService::checkAndInsertExam($payload, (int) Auth::id());
        Audit::log('exam.create', 'examination_schedules', $id, []);
        NotificationService::many(
            NotificationService::offeringStudents((int) $payload['offering_id']),
            'exam',
            'Exam scheduled: ' . date('D d M Y', strtotime($payload['exam_date'])),
            null,
            '/calendar.html'
        );
        Response::json(['id' => $id], 201);
    }

    public function examsDelete(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            'SELECT e.id FROM examination_schedules e
             JOIN course_offerings o ON o.id = e.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE e.id = ? AND c.department_id = ?',
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Exam not found.');
        Database::exec('DELETE FROM examination_schedules WHERE id = ?', 'i', [$id]);
        Audit::log('exam.delete', 'examination_schedules', $id, []);
        Response::json(['deleted' => true]);
    }

    public function scheduleCheck(Request $req): void
    {
        $dept = $this->dept();
        $payload = !empty($req->input('exam_date'))
            ? ScheduleService::examPayload($req)
            : ScheduleService::classPayload($req);
        $this->assertOfferingDepartment($payload['offering_id'], $dept);
        $this->assertSectionDepartment($payload['section_id'], $dept);
        $conflicts = !empty($payload['exam_date'])
            ? ScheduleService::probe($payload)
            : ScheduleService::probe($payload);
        Response::json(['conflicts' => $conflicts, 'clear' => $conflicts === []]);
    }

    /* ---------------- rooms ---------------- */

    public function roomsIndex(Request $req): void
    {
        $dept = $this->dept();
        // own department rooms + shared university rooms (usable, conflict-checked)
        $rows = Database::rows(
            'SELECT id, code, name, location, capacity, type, availability, department_id
             FROM rooms WHERE department_id = ? OR department_id IS NULL
             ORDER BY department_id IS NOT NULL, name',
            'i',
            [$dept]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['is_shared'] = $r['department_id'] === null;
        }
        Response::json(['items' => $rows]);
    }

    public function roomsCreate(Request $req): void
    {
        $dept = $this->dept();
        $v = Validator::make()->input($req->body());
        $v->required('code')->string('code', 2, 20, 'Code')
          ->required('name')->string('name', 2, 120, 'Name')
          ->required('capacity')->intRange('capacity', 1, 10000)
          ->oneOf('type', ['classroom', 'lecture_hall', 'lab', 'exam_hall', 'seminar'])
          ->oneOf('availability', ['available', 'maintenance', 'unavailable']);
        $v->check();
        try {
            Database::exec(
                'INSERT INTO rooms (code, name, location, capacity, type, availability, department_id, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'sssissii',
                [
                    strtoupper(trim($req->str('code'))), trim($req->str('name')),
                    trim($req->str('location')) ?: null, (int) $req->input('capacity'),
                    $req->str('type') ?: 'classroom', $req->str('availability') ?: 'available',
                    $dept, Auth::id(),
                ]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_room_code')) {
                throw HttpError::conflict('DUPLICATE', 'A room with that code already exists.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('room.create', 'rooms', $id, ['code' => $req->str('code')]);
        Response::json(['id' => $id], 201);
    }

    public function roomsUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $room = Database::row('SELECT id, department_id FROM rooms WHERE id = ?', 'i', [$id]);
        if ($room === null) throw HttpError::notFound('Room not found.');
        if ($room['department_id'] !== null && (int) $room['department_id'] !== $dept) {
            throw HttpError::forbidden('That room belongs to another department.');
        }
        $availability = $req->str('availability');
        if (in_array($availability, ['available', 'maintenance', 'unavailable'], true)) {
            Database::exec('UPDATE rooms SET availability = ? WHERE id = ?', 'si', [$availability, $id]);
        }
        $name = trim($req->str('name'));
        if ($name !== '') Database::exec('UPDATE rooms SET name = ? WHERE id = ?', 'si', [$name, $id]);
        $cap = $req->int('capacity');
        if ($cap !== null) Database::exec('UPDATE rooms SET capacity = ? WHERE id = ?', 'ii', [$cap, $id]);
        $location = trim($req->str('location'));
        if ($location !== '') Database::exec('UPDATE rooms SET location = ? WHERE id = ?', 'si', [$location, $id]);
        Audit::log('room.update', 'rooms', $id, []);
        Response::json(['updated' => true]);
    }

    /* ---------------- registrations (staff manage) ---------------- */

    public function registrationsIndex(Request $req): void
    {
        $dept = $this->dept();
        $offeringId = $req->queryInt('offering_id');
        if (!$offeringId) throw HttpError::badRequest('VALIDATION_FAILED', 'offering_id is required.');
        $this->assertOfferingDepartment($offeringId, $dept);
        $rows = Database::rows(
            'SELECT r.id, r.status, r.registered_at, r.changed_at, st.id AS student_id,
                    u.login_id, u.full_name, sec.name AS section_name
             FROM course_registrations r
             JOIN students st ON st.id = r.student_id
             JOIN users u ON u.id = st.user_id
             LEFT JOIN student_section_placements p ON p.student_id = st.id
             LEFT JOIN sections sec ON sec.id = p.section_id
             WHERE r.offering_id = ?
             ORDER BY u.full_name',
            'i',
            [$offeringId]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function registrationsAdd(Request $req): void
    {
        $dept = $this->dept();
        $offeringId = (int) $req->input('offering_id');
        $loginId = strtoupper(trim($req->str('login_id')));
        $this->assertOfferingDepartment($offeringId, $dept);
        $student = Database::row(
            'SELECT s.id FROM students s JOIN users u ON u.id = s.user_id WHERE u.login_id = ? AND s.department_id = ?',
            'si',
            [$loginId, $dept]
        );
        if ($student === null) throw HttpError::notFound('No such student in your department.');
        $result = RegistrationService::staffAdd((int) $student['id'], $offeringId, (int) Auth::id());
        Audit::log('registration.add', 'course_registrations', $result['registration_id'],
            ['offering_id' => $offeringId, 'login_id' => $loginId]);
        Response::json($result, 201);
    }

    public function registrationsRemove(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            'SELECT r.id FROM course_registrations r
             JOIN course_offerings o ON o.id = r.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE r.id = ? AND c.department_id = ?',
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Registration not found.');
        $result = RegistrationService::staffRemove($id, (int) Auth::id());
        Audit::log('registration.remove', 'course_registrations', $id, []);
        Response::json($result);
    }

    /* ---------------- announcements ---------------- */

    public function announcementsIndex(Request $req): void
    {
        $dept = $this->dept();
        $rows = Database::rows(
            "SELECT a.id, a.scope, a.visibility, a.title, a.body, a.status, a.published_at, a.created_at,
                    u.full_name AS author_name
             FROM announcements a LEFT JOIN users u ON u.id = a.author_id
             WHERE (a.scope = 'department' AND a.department_id = ?)
                OR (a.scope = 'offering' AND a.offering_id IN (
                    SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE c.department_id = ?))
                OR a.author_id = ?
             ORDER BY a.id DESC LIMIT 100",
            'iii',
            [$dept, $dept, Auth::id()]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function announcementsCreate(Request $req): void
    {
        $actor = Auth::requireUser();
        $row = AnnouncementService::prepareCreate($req, $actor);
        if ($row['scope'] === 'university' && Auth::role() !== 'admin') {
            throw HttpError::forbidden('Only the Administrator can publish university-wide announcements.');
        }
        $id = AnnouncementService::insert($row);
        Audit::log('announcement.create', 'announcements', $id, ['scope' => $row['scope'], 'visibility' => $row['visibility']]);
        Response::json(['id' => $id], 201);
    }

    public function announcementsUpdate(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            "SELECT id FROM announcements WHERE id = ? AND scope = 'department' AND department_id = ?",
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Announcement not found.');
        $title = trim($req->str('title'));
        if ($title !== '') Database::exec('UPDATE announcements SET title = ? WHERE id = ?', 'si', [$title, $id]);
        $body = trim($req->str('body'));
        if ($body !== '') Database::exec('UPDATE announcements SET body = ? WHERE id = ?', 'si', [$body, $id]);
        $status = $req->str('status');
        if (in_array($status, ['draft', 'published', 'archived'], true)) {
            Database::exec(
                'UPDATE announcements SET status = ?, published_at = IF(? = "published", NOW(), published_at) WHERE id = ?',
                'ssi',
                [$status, $status, $id]
            );
        }
        Audit::log('announcement.update', 'announcements', $id, []);
        Response::json(['updated' => true]);
    }

    public function announcementsDelete(Request $req): void
    {
        $dept = $this->dept();
        $id = (int) $req->param('id');
        $own = Database::value(
            "SELECT id FROM announcements WHERE id = ? AND scope = 'department' AND department_id = ?",
            'ii',
            [$id, $dept]
        );
        if ($own === null) throw HttpError::notFound('Announcement not found.');
        Database::exec('DELETE FROM announcements WHERE id = ?', 'i', [$id]);
        Audit::log('announcement.delete', 'announcements', $id, []);
        Response::json(['deleted' => true]);
    }

    /* ---------------- department audit slice (read-only) ---------------- */

    public function auditIndex(Request $req): void
    {
        $dept = $this->dept();
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(100, max(1, $req->queryInt('limit', 30) ?? 30));
        $offset = ($page - 1) * $limit;

        $where = "(a.actor_id IN (SELECT user_id FROM instructors WHERE department_id = ?)
                   OR JSON_EXTRACT(a.context, '$.department_id') = ?)";
        $types = 'ii';
        $params = [$dept, $dept];

        $total = (int) Database::value("SELECT COUNT(*) FROM audit_logs a WHERE $where", $types, $params);
        $rows = Database::rows(
            "SELECT a.id, a.actor_id, a.actor_role, a.action, a.entity, a.record_id, a.context, a.created_at,
                    u.login_id, u.full_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_id
             WHERE $where ORDER BY a.id DESC LIMIT ? OFFSET ?",
            $types . 'ii',
            array_merge($params, [$limit, $offset])
        );
        $rows = Audit::present($rows);
        Response::json(['items' => $rows, 'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total]]);
    }

    /* ---------------- helpers ---------------- */

    private function ownOffering(int $id, int $dept): array
    {
        $off = Database::value(
            'SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id
             WHERE o.id = ? AND c.department_id = ?',
            'ii',
            [$id, $dept]
        );
        if ($off === null) throw HttpError::notFound('Offering not found.');
        return ['id' => $id];
    }

    private function assertOfferingDepartment(int $offeringId, int $dept): void
    {
        $ok = Database::value(
            'SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id
             WHERE o.id = ? AND c.department_id = ?',
            'ii',
            [$offeringId, $dept]
        );
        if ($ok === null) throw HttpError::forbidden('That offering belongs to another department.');
    }

    private function assertSectionDepartment(int $sectionId, int $dept): void
    {
        $ok = Database::value(
            'SELECT s.id FROM sections s JOIN batches b ON b.id = s.batch_id
             WHERE s.id = ? AND b.department_id = ?',
            'ii',
            [$sectionId, $dept]
        );
        if ($ok === null) throw HttpError::forbidden('That section belongs to another department.');
    }
}

<?php
/**
 * Instructor console — only assigned offerings (spec §5/§9).
 * Materials, assignments, submission reviews, announcements, timetable.
 */
final class InstructorController
{
    private function actor(): array
    {
        return Auth::requireRole('instructor', 'hod', 'admin');
    }

    private function isHodOrAdmin(): bool
    {
        $r = Auth::role();
        return $r === 'hod' || $r === 'admin';
    }

    /** @return array{ids:int[], role:string} */
    private function myOfferingIds(): array
    {
        $user = $this->actor();
        if ($this->isHodOrAdmin()) {
            // HOD/admin may see everything in scope (HOD scoped in queries below)
            return ['ids' => [], 'role' => Auth::role()];
        }
        $rows = Database::rows(
            'SELECT offering_id FROM instructor_course_assignments WHERE user_id = ?',
            'i',
            [(int) $user['id']]
        );
        return ['ids' => array_map(fn($r) => (int) $r['offering_id'], $rows), 'role' => 'instructor'];
    }

    /** Scope filter for HOD (own department) / instructor (own offerings) / admin (all). */
    private function offeringScope(): array
    {
        $role = Auth::role();
        if ($role === 'admin') return ['', [], 'admin'];
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            return [
                ' AND c.department_id = ? ',
                [$dept],
                'hod',
            ];
        }
        $user = Auth::requireUser();
        $rows = Database::rows('SELECT offering_id FROM instructor_course_assignments WHERE user_id = ?', 'i', [(int) $user['id']]);
        $ids = array_map(fn($r) => (int) $r['offering_id'], $rows);
        if (!$ids) return [' AND 1 = 0 ', [], 'instructor'];
        return [' AND o.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ', $ids, 'instructor'];
    }

    /* ---------------- overview ---------------- */

    public function overview(Request $req): void
    {
        [$scopeSql, $scopeParams] = $this->offeringScope();

        $offerings = (int) Database::value(
            "SELECT COUNT(*) FROM course_offerings o JOIN courses c ON c.id = o.course_id WHERE 1=1$scopeSql",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        $materials = (int) Database::value(
            "SELECT COUNT(*) FROM learning_materials m
             JOIN course_offerings o ON o.id = m.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE m.is_active = 1 $scopeSql",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        $pendingReviews = (int) Database::value(
            "SELECT COUNT(*) FROM assignment_submissions s
             JOIN assignments a ON a.id = s.assignment_id
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE s.status = 'submitted' AND a.status IN ('published','closed') $scopeSql",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        $assignments = (int) Database::value(
            "SELECT COUNT(*) FROM assignments a
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE a.status = 'published' $scopeSql",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        $students = (int) Database::value(
            "SELECT COUNT(DISTINCT r.student_id) FROM course_registrations r
             JOIN course_offerings o ON o.id = r.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE r.status = 'active' $scopeSql",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );

        $upcoming = Database::rows(
            "SELECT a.id, a.title, a.deadline_at, a.published_at, a.created_at, o.id AS offering_id, c.code
             FROM assignments a
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE a.status = 'published' AND a.deadline_at >= NOW() $scopeSql
             ORDER BY a.deadline_at ASC LIMIT 5",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        $recentReviews = Database::rows(
            "SELECT s.id, s.status, s.updated_at, a.title, u.full_name
             FROM assignment_submissions s
             JOIN assignments a ON a.id = s.assignment_id
             JOIN students st ON st.id = s.student_id
             JOIN users u ON u.id = st.user_id
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             WHERE s.status <> 'submitted' $scopeSql
             ORDER BY s.updated_at DESC LIMIT 6",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );

        Response::json([
            'stats' => [
                'offerings' => $offerings,
                'students' => $students,
                'materials' => $materials,
                'assignments' => $assignments,
                'pending_reviews' => $pendingReviews,
            ],
            'upcoming_deadlines' => $upcoming,
            'recent_reviews' => $recentReviews,
        ]);
    }

    /* ---------------- offerings ---------------- */

    public function offeringsIndex(Request $req): void
    {
        [$scopeSql, $scopeParams] = $this->offeringScope();
        $rows = Database::rows(
            "SELECT o.id, o.course_id, c.code, c.title, c.year_level, y.name AS year_name, s.name AS semester_name,
                    o.capacity, o.status,
                    (SELECT COUNT(*) FROM course_registrations r WHERE r.offering_id = o.id AND r.status = 'active') AS registered,
                    (SELECT COUNT(*) FROM instructor_course_assignments a WHERE a.offering_id = o.id) AS instructors
             FROM course_offerings o
             JOIN courses c ON c.id = o.course_id
             JOIN academic_years y ON y.id = o.academic_year_id
             JOIN semesters s ON s.id = o.semester_id
             WHERE 1=1 $scopeSql
             ORDER BY y.starts_on DESC, s.term_order, c.code",
            str_repeat('i', count($scopeParams)),
            $scopeParams
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function offeringStudents(Request $req): void
    {
        $offeringId = (int) $req->param('id');
        $this->assertCanAccess($offeringId);
        $rows = Database::rows(
            'SELECT st.id AS student_id, u.login_id, u.full_name, r.status, r.registered_at,
                    sec.name AS section_name
             FROM course_registrations r
             JOIN students st ON st.id = r.student_id
             JOIN users u ON u.id = st.user_id
             LEFT JOIN student_section_placements p ON p.student_id = st.id
             LEFT JOIN sections sec ON sec.id = p.section_id
             WHERE r.offering_id = ? AND r.status = \'active\'
             ORDER BY u.full_name',
            'i',
            [$offeringId]
        );
        Response::json(['items' => $rows]);
    }

    /* ---------------- materials ---------------- */

    public function materialsIndex(Request $req): void
    {
        [$scopeSql, $scopeParams] = $this->offeringScope();
        $offeringId = $req->queryInt('offering_id');
        $categoryId = $req->queryInt('category_id');
        $q = trim($req->queryStr('q'));

        $where = "m.is_active = 1 $scopeSql";
        $types = str_repeat('i', count($scopeParams));
        $params = $scopeParams;
        if ($offeringId) { $where .= ' AND m.offering_id = ?'; $types .= 'i'; $params[] = $offeringId; }
        if ($categoryId) { $where .= ' AND m.category_id = ?'; $types .= 'i'; $params[] = $categoryId; }
        if ($q !== '') { $where .= ' AND (m.title LIKE ? OR m.description LIKE ?)'; $types .= 'ss'; $params[] = "%$q%"; $params[] = "%$q%"; }

        $rows = Database::rows(
            "SELECT m.id, m.offering_id, c.code AS course_code, c.title AS course_title,
                    m.category_id, cat.name AS category_name, m.title, m.description,
                    m.original_filename, m.mime, m.size_bytes, m.uploaded_by, m.created_at,
                    author.full_name AS author_name, d.name AS department_name
             FROM learning_materials m
             JOIN course_offerings o ON o.id = m.offering_id
             JOIN courses c ON c.id = o.course_id
             LEFT JOIN material_categories cat ON cat.id = m.category_id
             LEFT JOIN users author ON author.id = m.uploaded_by
             LEFT JOIN instructors ins ON ins.user_id = author.id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, c.department_id)
             WHERE $where
             ORDER BY m.created_at DESC LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['download_url'] = '/api/files/material/' . $r['id'];
        }
        Response::json(['items' => $rows]);
    }

    public function materialsCreate(Request $req): void
    {
        $offeringId = (int) ($req->input('offering_id') ?? $req->queryInt('offering_id'));
        $this->assertCanAccess($offeringId);

        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 2, 160, 'Title')->string('description', 0, 4000, 'Description');
        $v->check();

        $file = $req->file('file');
        if ($file === null) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'A file is required.', ['file' => 'File is required.']);
        }
        $stored = Files::storeUpload($file, 'materials');

        Database::exec(
            'INSERT INTO learning_materials
                (offering_id, category_id, title, description, original_filename, stored_path, mime, size_bytes, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iisssssii',
            [
                $offeringId,
                $req->int('category_id'),
                trim($req->str('title')),
                trim($req->str('description')) ?: null,
                $stored['original'], $stored['path'], $stored['mime'], $stored['size'],
                Auth::id(),
            ]
        );
        $id = Database::insertId();
        Audit::log('material.create', 'learning_materials', $id, ['offering_id' => $offeringId]);
        NotificationService::many(
            NotificationService::offeringStudents($offeringId),
            'material',
            'New material: ' . $stored['original'],
            null,
            '/student/materials.html'
        );
        Response::json(['id' => $id, 'filename' => $stored['original']], 201);
    }

    public function materialsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $material = Database::row(
            'SELECT m.*, c.department_id FROM learning_materials m
             JOIN course_offerings o ON o.id = m.offering_id
             JOIN courses c ON c.id = o.course_id WHERE m.id = ?',
            'i',
            [$id]
        );
        if ($material === null) throw HttpError::notFound('Material not found.');
        $this->assertCanAccess((int) $material['offering_id']);

        $title = trim($req->str('title'));
        if ($title !== '') Database::exec('UPDATE learning_materials SET title = ? WHERE id = ?', 'si', [$title, $id]);
        $desc = $req->input('description');
        if ($desc !== null) Database::exec('UPDATE learning_materials SET description = ? WHERE id = ?', 'si', [(string) $desc, $id]);
        if ($req->input('category_id') !== null) {
            Database::exec('UPDATE learning_materials SET category_id = ? WHERE id = ?', 'ii', [$req->int('category_id'), $id]);
        }
        // optional file replacement
        $file = $req->file('file');
        if ($file !== null) {
            $stored = Files::storeUpload($file, 'materials');
            Files::deleteStored($material['stored_path']);
            Database::exec(
                'UPDATE learning_materials SET original_filename = ?, stored_path = ?, mime = ?, size_bytes = ? WHERE id = ?',
                'ssisi',
                [$stored['original'], $stored['path'], $stored['mime'], $stored['size'], $id]
            );
        }
        Audit::log('material.update', 'learning_materials', $id, []);
        Response::json(['updated' => true]);
    }

    public function materialsDelete(Request $req): void
    {
        $id = (int) $req->param('id');
        $material = Database::row(
            'SELECT m.*, c.department_id FROM learning_materials m
             JOIN course_offerings o ON o.id = m.offering_id
             JOIN courses c ON c.id = o.course_id WHERE m.id = ?',
            'i',
            [$id]
        );
        if ($material === null) throw HttpError::notFound('Material not found.');
        $this->assertCanAccess((int) $material['offering_id']);

        // soft-remove: students lose access, history/metadata kept (spec §7 spirit)
        Database::exec('UPDATE learning_materials SET is_active = 0 WHERE id = ?', 'i', [$id]);
        Audit::log('material.delete', 'learning_materials', $id, ['title' => $material['title']]);
        Response::json(['deleted' => true]);
    }

    /* ---------------- assignments ---------------- */

    public function assignmentsIndex(Request $req): void
    {
        [$scopeSql, $scopeParams] = $this->offeringScope();
        $status = $req->queryStr('status');
        $where = "1=1 $scopeSql";
        $types = str_repeat('i', count($scopeParams));
        $params = $scopeParams;
        if (in_array($status, ['draft', 'published', 'closed'], true)) {
            $where .= ' AND a.status = ?';
            $types .= 's';
            $params[] = $status;
        }
        $rows = Database::rows(
            "SELECT a.id, a.offering_id, c.code AS course_code, c.title AS course_title,
                    a.title, a.description, a.deadline_at, a.status, a.created_at, a.published_at, a.closed_at,
                    author.full_name AS author_name, d.name AS department_name,
                    (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.id) AS submissions,
                    (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.id AND s.status = 'submitted') AS pending_reviews
             FROM assignments a
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             LEFT JOIN users author ON author.id = a.created_by
             LEFT JOIN instructors ins ON ins.user_id = author.id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, c.department_id)
             WHERE $where
             ORDER BY a.created_at DESC LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['submissions'] = (int) $r['submissions'];
            $r['pending_reviews'] = (int) $r['pending_reviews'];
        }
        Response::json(['items' => $rows]);
    }

    public function assignmentsCreate(Request $req): void
    {
        $offeringId = (int) $req->input('offering_id');
        $this->assertCanAccess($offeringId);

        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 2, 160, 'Title')
          ->required('deadline_at')->datetime('deadline_at')
          ->string('description', 0, 20000, 'Description');
        $v->check();

        $deadline = date('Y-m-d H:i:s', strtotime($req->str('deadline_at')));
        if ($deadline <= date('Y-m-d H:i:s')) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Deadline must be in the future.',
                ['deadline_at' => 'Deadline must be in the future.']);
        }

        $file = $req->file('file'); // optional attachment
        $stored = $file ? Files::storeUpload($file, 'assignments') : null;

        $publish = filter_var($req->input('publish') ?? false, FILTER_VALIDATE_BOOLEAN);
        $id = Database::tx(function () use ($offeringId, $deadline, $req, $stored, $publish) {
            Database::exec(
                'INSERT INTO assignments (offering_id, title, description, deadline_at, status, created_by)
                 VALUES (?, ?, ?, ?, \'draft\', ?)',
                'isssi',
                [$offeringId, trim($req->str('title')), trim($req->str('description')) ?: null, $deadline, Auth::id()]
            );
            $aid = Database::insertId();
            if ($publish) {
                Database::exec("UPDATE assignments SET status = 'published', published_at = NOW() WHERE id = ?", 'i', [$aid]);
            }
            if ($stored) {
                Database::exec(
                    'INSERT INTO assignment_attachments (assignment_id, original_filename, stored_path, mime, size_bytes, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    'isssii',
                    [$aid, $stored['original'], $stored['path'], $stored['mime'], $stored['size'], Auth::id()]
                );
            }
            return $aid;
        });

        Audit::log('assignment.create', 'assignments', $id, ['offering_id' => $offeringId]);
        if ($publish) {
            Audit::log('assignment.publish', 'assignments', $id, []);
            NotificationService::many(NotificationService::offeringStudents($offeringId), 'assignment',
                'New assignment: ' . trim($req->str('title')), null, '/student/assignments.html');
        }
        Response::json(['id' => $id, 'status' => $publish ? 'published' : 'draft'], 201);
    }

    public function assignmentsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $asg = $this->ownAssignment($id);
        if ($asg['status'] === 'closed') {
            throw HttpError::conflict('CLOSED', 'A closed assignment cannot be edited.');
        }
        $title = trim($req->str('title'));
        if ($title !== '') Database::exec('UPDATE assignments SET title = ? WHERE id = ?', 'si', [$title, $id]);
        $desc = $req->input('description');
        if ($desc !== null) Database::exec('UPDATE assignments SET description = ? WHERE id = ?', 'si', [(string) $desc, $id]);
        $deadline = $req->str('deadline_at');
        if ($deadline !== '') {
            $ts = strtotime($deadline);
            if ($ts === false) throw HttpError::unprocessable('VALIDATION_FAILED', 'Deadline is invalid.');
            Database::exec('UPDATE assignments SET deadline_at = ? WHERE id = ?', 'si', [date('Y-m-d H:i:s', $ts), $id]);
        }
        // optional attachment replacement
        $file = $req->file('file');
        if ($file !== null) {
            $stored = Files::storeUpload($file, 'assignments');
            $old = Database::row('SELECT id, stored_path FROM assignment_attachments WHERE assignment_id = ? ORDER BY id LIMIT 1', 'i', [$id]);
            if ($old) {
                Files::deleteStored($old['stored_path']);
                Database::exec('DELETE FROM assignment_attachments WHERE id = ?', 'i', [(int) $old['id']]);
            }
            Database::exec(
                'INSERT INTO assignment_attachments (assignment_id, original_filename, stored_path, mime, size_bytes, uploaded_by)
                 VALUES (?, ?, ?, ?, ?, ?)',
                'isssii',
                [$id, $stored['original'], $stored['path'], $stored['mime'], $stored['size'], Auth::id()]
            );
        }
        Audit::log('assignment.update', 'assignments', $id, []);
        Response::json(['updated' => true]);
    }

    public function assignmentsPublish(Request $req): void
    {
        $id = (int) $req->param('id');
        $asg = $this->ownAssignment($id);
        if ($asg['status'] !== 'draft') throw HttpError::conflict('INVALID_STATE', 'Only draft assignments can be published.');
        Database::exec("UPDATE assignments SET status = 'published', published_at = NOW() WHERE id = ?", 'i', [$id]);
        Audit::log('assignment.publish', 'assignments', $id, []);
        NotificationService::many(
            NotificationService::offeringStudents((int) $asg['offering_id']),
            'assignment',
            'New assignment: ' . $asg['title'],
            null,
            '/student/assignments.html'
        );
        Response::json(['status' => 'published']);
    }

    public function assignmentsClose(Request $req): void
    {
        $id = (int) $req->param('id');
        $asg = $this->ownAssignment($id);
        if ($asg['status'] !== 'published') throw HttpError::conflict('INVALID_STATE', 'Only published assignments can be closed.');
        Database::exec("UPDATE assignments SET status = 'closed', closed_at = NOW() WHERE id = ?", 'i', [$id]);
        Audit::log('assignment.close', 'assignments', $id, []);
        Response::json(['status' => 'closed']);
    }

    /* ---------------- submissions & review ---------------- */

    public function submissionsIndex(Request $req): void
    {
        $id = (int) $req->param('id');
        $this->ownAssignment($id);
        $rows = Database::rows(
            'SELECT s.id, s.status, s.submitted_at, s.updated_at, s.replaced_count,
                    st.id AS student_id, u.login_id, u.full_name, s.content_text, s.work_url,
                    (SELECT feedback FROM submission_reviews r WHERE r.submission_id = s.id ORDER BY r.id DESC LIMIT 1) AS last_feedback,
                    (SELECT new_deadline_at FROM submission_reviews r WHERE r.submission_id = s.id ORDER BY r.id DESC LIMIT 1) AS new_deadline_at
             FROM assignment_submissions s
             JOIN students st ON st.id = s.student_id
             JOIN users u ON u.id = st.user_id
             WHERE s.assignment_id = ?
             ORDER BY s.submitted_at DESC',
            'i',
            [$id]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['attachments'] = Database::rows(
                'SELECT id, original_filename, mime, size_bytes FROM submission_attachments WHERE submission_id = ?',
                'i',
                [(int) $r['id']]
            );
            foreach ($r['attachments'] as &$a) {
                $a['id'] = (int) $a['id'];
                $a['download_url'] = '/api/files/submission/' . $a['id'];
            }
            unset($a);
        }
        Response::json(['items' => $rows]);
    }

    /** Review: reviewed (feedback) or returned (feedback + new deadline). */
    public function submissionsReview(Request $req): void
    {
        $submissionId = (int) $req->param('id');
        $sub = Database::row(
            'SELECT s.id, s.assignment_id, s.student_id, s.status, a.title, a.deadline_at
             FROM assignment_submissions s JOIN assignments a ON a.id = s.assignment_id
             WHERE s.id = ?',
            'i',
            [$submissionId]
        );
        if ($sub === null) throw HttpError::notFound('Submission not found.');
        $this->ownAssignment((int) $sub['assignment_id']);

        $status = $req->str('status');
        $feedback = trim($req->str('feedback'));
        if (!in_array($status, ['reviewed', 'returned'], true)) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'status must be reviewed or returned.');
        }
        if ($feedback === '') {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Written feedback is required.',
                ['feedback' => 'Feedback is required.']);
        }
        $newDeadline = null;
        if ($status === 'returned') {
            // a returned submission needs a NEW deadline set by the instructor (spec §9)
            $newDeadline = $req->str('new_deadline_at');
            if ($newDeadline === '' || strtotime($newDeadline) === false) {
                throw HttpError::unprocessable('VALIDATION_FAILED',
                    'A new deadline is required when returning work.',
                    ['new_deadline_at' => 'New deadline is required.']);
            }
            $newDeadline = date('Y-m-d H:i:s', strtotime($newDeadline));
        }

        Database::tx(function () use ($submissionId, $status, $feedback, $newDeadline, $sub) {
            Database::exec(
                'INSERT INTO submission_reviews (submission_id, reviewer_id, status, feedback, new_deadline_at, reviewed_at)
                 VALUES (?, ?, ?, ?, ?, NOW())',
                'iisss',
                [$submissionId, Auth::id(), $status, $feedback, $newDeadline]
            );
            Database::exec(
                'UPDATE assignment_submissions SET status = ?, updated_at = NOW() WHERE id = ?',
                'si',
                [$status, $submissionId]
            );
            if ($status === 'returned' && $newDeadline) {
                Database::exec('UPDATE assignments SET deadline_at = GREATEST(deadline_at, ?) WHERE id = ?',
                    'si', [$newDeadline, (int) $sub['assignment_id']]);
            }
        });
        Audit::log('submission.review', 'assignment_submissions', $submissionId, ['result' => $status]);
        $reviewedStudentUser = Database::value('SELECT user_id FROM students WHERE id = ?', 'i', [(int) $sub['student_id']]);
        if ($reviewedStudentUser !== null) {
            NotificationService::to(
                (int) $reviewedStudentUser,
                'review',
                'Submission ' . $status . ': ' . $sub['title'],
                $feedback !== '' ? mb_substr($feedback, 0, 200) : null,
                '/assignments.html'
            );
        }
        Response::json(['status' => $status]);
    }

    /* ---------------- announcements ---------------- */

    public function announcementsIndex(Request $req): void
    {
        $user = $this->actor();
        [$where, $types, $params] = AnnouncementService::visibleWhere($user, Auth::role());
        // plus own authored items
        $where = "($where OR a.author_id = ?)";
        $types .= 'i';
        $params[] = (int) $user['id'];

        $rows = Database::rows(
            "SELECT a.id, a.author_id, a.scope, a.visibility, a.title, a.body, a.status, a.published_at, a.created_at,
                    u.full_name AS author_name, d.name AS department_name
             FROM announcements a LEFT JOIN users u ON u.id = a.author_id
             LEFT JOIN instructors ins ON ins.user_id = u.id
             LEFT JOIN course_offerings ao ON ao.id = a.offering_id
             LEFT JOIN courses ac ON ac.id = ao.course_id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, a.department_id, ac.department_id)
             WHERE $where ORDER BY a.id DESC LIMIT 100",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function announcementsCreate(Request $req): void
    {
        $actor = Auth::requireUser();
        $row = AnnouncementService::prepareCreate($req, $actor);
        if ($row['scope'] === 'department' && !in_array(Auth::role(), ['hod', 'admin'], true)) {
            throw HttpError::forbidden('You cannot publish department announcements.');
        }
        $id = AnnouncementService::insert($row);
        Audit::log('announcement.create', 'announcements', $id, ['scope' => $row['scope']]);
        Response::json(['id' => $id], 201);
    }

    public function announcementsUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $own = Database::value('SELECT id FROM announcements WHERE id = ? AND author_id = ?', 'ii', [$id, Auth::id()]);
        if ($own === null) throw HttpError::notFound('Announcement not found.');
        $title = trim($req->str('title'));
        if ($title !== '') Database::exec('UPDATE announcements SET title = ? WHERE id = ?', 'si', [$title, $id]);
        $body = trim($req->str('body'));
        if ($body !== '') Database::exec('UPDATE announcements SET body = ? WHERE id = ?', 'si', [$body, $id]);
        $status = $req->str('status');
        if (in_array($status, ['draft', 'published', 'archived'], true)) {
            Database::exec('UPDATE announcements SET status = ? WHERE id = ?', 'si', [$status, $id]);
        }
        Audit::log('announcement.update', 'announcements', $id, []);
        Response::json(['updated' => true]);
    }

    public function announcementsDelete(Request $req): void
    {
        $id = (int) $req->param('id');
        $own = Database::value('SELECT id FROM announcements WHERE id = ? AND author_id = ?', 'ii', [$id, Auth::id()]);
        if ($own === null) throw HttpError::notFound('Announcement not found.');
        Database::exec('DELETE FROM announcements WHERE id = ?', 'i', [$id]);
        Audit::log('announcement.delete', 'announcements', $id, []);
        Response::json(['deleted' => true]);
    }

    /* ---------------- helpers ---------------- */

    private function assertCanAccess(int $offeringId): void
    {
        $role = Auth::role();
        if ($role === 'admin') return;
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            $ok = Database::value(
                'SELECT o.id FROM course_offerings o JOIN courses c ON c.id = o.course_id
                 WHERE o.id = ? AND c.department_id = ?',
                'ii',
                [$offeringId, $dept]
            );
            if ($ok === null) throw HttpError::forbidden('That offering belongs to another department.');
            return;
        }
        $user = Auth::requireUser();
        $ok = Database::value(
            'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
            'ii',
            [$offeringId, (int) $user['id']]
        );
        if ($ok === null) throw HttpError::forbidden('You are not assigned to that offering.');
    }

    private function ownAssignment(int $id): array
    {
        $a = Database::row(
            'SELECT a.id, a.offering_id, a.status, a.deadline_at, a.title FROM assignments a WHERE a.id = ?',
            'i',
            [$id]
        );
        if ($a === null) throw HttpError::notFound('Assignment not found.');
        $this->assertCanAccess((int) $a['offering_id']);
        return $a;
    }
}


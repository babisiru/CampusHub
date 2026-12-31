<?php
/**
 * Student area (spec §5/§9): profile & placement, course registration,
 * timetable, exams, materials, assignments & submissions, announcements.
 */
final class StudentController
{
    private function student(): array
    {
        $user = Auth::requireRole('student');
        $stu = Database::row(
            'SELECT s.id, s.department_id, d.name AS department_name, s.program_id, s.year
             FROM students s JOIN departments d ON d.id = s.department_id
             WHERE s.user_id = ?',
            'i',
            [(int) $user['id']]
        );
        if ($stu === null) throw HttpError::notFound('Student record not found.');
        $stu['user_id'] = (int) $user['id'];
        $stu['id'] = (int) $stu['id'];
        $stu['department_id'] = (int) $stu['department_id'];
        return $stu;
    }

    /* ---------------- overview ---------------- */

    public function overview(Request $req): void
    {
        $stu = $this->student();
        $uid = $stu['user_id'];

        $registrations = (int) Database::value(
            "SELECT COUNT(*) FROM course_registrations WHERE student_id = ? AND status = 'active'",
            'i',
            [$stu['id']]
        );
        $pending = (int) Database::value(
            "SELECT COUNT(*) FROM assignments a
             JOIN course_registrations r ON r.offering_id = a.offering_id AND r.status = 'active' AND r.student_id = ?
             LEFT JOIN assignment_submissions s ON s.assignment_id = a.id AND s.student_id = ?
             WHERE a.status = 'published'
               AND (s.id IS NULL OR s.status = 'returned')
               AND (s.id IS NULL OR a.deadline_at > NOW() OR EXISTS (
                    SELECT 1 FROM submission_reviews rv WHERE rv.submission_id = s.id
                      AND rv.status = 'returned' AND rv.new_deadline_at > NOW()))",
            'ii',
            [$stu['id'], $stu['id']]
        );
        $submitted = (int) Database::value(
            "SELECT COUNT(*) FROM assignment_submissions WHERE student_id = ?",
            'i',
            [$stu['id']]
        );
        $materials = (int) Database::value(
            "SELECT COUNT(*) FROM learning_materials m
             JOIN course_registrations r ON r.offering_id = m.offering_id AND r.status = 'active' AND r.student_id = ?
             WHERE m.is_active = 1",
            'i',
            [$stu['id']]
        );
        $announcements = (int) Database::value(
            "SELECT COUNT(*) FROM announcements a
             WHERE a.status = 'published'
               AND (a.scope = 'university'
                    OR (a.scope = 'department' AND a.department_id = ?)
                    OR (a.scope = 'offering' AND a.offering_id IN (
                        SELECT offering_id FROM course_registrations WHERE student_id = ? AND status = 'active')))
               AND a.visibility = 'internal'",
            'ii',
            [$stu['department_id'], $stu['id']]
        );

        $nextDeadlines = Database::rows(
            "SELECT a.id, a.title, a.deadline_at, c.code AS course_code,
                    s.status AS submission_status
             FROM assignments a
             JOIN course_registrations r ON r.offering_id = a.offering_id AND r.status = 'active' AND r.student_id = ?
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             LEFT JOIN assignment_submissions s ON s.assignment_id = a.id AND s.student_id = ?
             WHERE a.status = 'published' AND s.status IS NULL AND a.deadline_at > NOW()
             ORDER BY a.deadline_at ASC LIMIT 5",
            'ii',
            [$stu['id'], $stu['id']]
        );
        $todayClasses = Database::rows(
            "SELECT cs.day_of_week, cs.start_time, cs.end_time, c.code, c.title, r2.name AS room_name
             FROM class_schedules cs
             JOIN course_offerings o ON o.id = cs.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN course_registrations reg ON reg.offering_id = o.id AND reg.status = 'active' AND reg.student_id = ?
             JOIN rooms r2 ON r2.id = cs.room_id
             WHERE cs.day_of_week = DAYNAME(CURDATE())
             ORDER BY cs.start_time LIMIT 10",
            'i',
            [$stu['id']]
        );

        $placement = Database::row(
            "SELECT p.status, p.academic_year_id, y.name AS year_name, b.label AS batch_label, sec.name AS section_name
             FROM student_section_placements p
             JOIN academic_years y ON y.id = p.academic_year_id
             JOIN batches b ON b.id = p.batch_id
             JOIN sections sec ON sec.id = p.section_id
             WHERE p.student_id = ? AND p.status = 'active'
             ORDER BY y.starts_on DESC LIMIT 1",
            'i',
            [$stu['id']]
        );

        Response::json([
            'stats' => [
                'registrations' => $registrations,
                'pending_assignments' => $pending,
                'submitted_total' => $submitted,
                'materials' => $materials,
                'announcements' => $announcements,
                'clubs' => (int) Database::value(
                    "SELECT COUNT(*) FROM club_memberships WHERE user_id = ? AND status = 'active'",
                    'i',
                    [$uid]
                ),
                'projects' => (int) Database::value(
                    'SELECT COUNT(*) FROM student_projects WHERE student_id = ?',
                    'i',
                    [$stu['id']]
                ),
                'bookmarks' => (int) Database::value(
                    'SELECT COUNT(*) FROM bookmarks WHERE user_id = ?',
                    'i',
                    [$uid]
                ),
            ],
            'placement' => $placement,
            'next_deadlines' => $nextDeadlines,
            'today_classes' => $todayClasses,
        ]);
    }

    /* ---------------- profile & placement ---------------- */

    public function profile(Request $req): void
    {
        $user = Auth::requireUser();
        $stu = $this->student();
        $placement = Database::rows(
            "SELECT p.id, p.status, p.academic_year_id, y.name AS year_name,
                    b.label AS batch_label, sec.name AS section_name, p.placed_at
             FROM student_section_placements p
             JOIN academic_years y ON y.id = p.academic_year_id
             JOIN batches b ON b.id = p.batch_id
             JOIN sections sec ON sec.id = p.section_id
             WHERE p.student_id = ?
             ORDER BY y.starts_on DESC",
            'i',
            [$stu['id']]
        );
        Response::json([
            'user' => [
                'login_id' => $user['login_id'],
                'full_name' => $user['full_name'],
                'phone' => $user['phone'],
                'email' => $user['email'],
                'status' => $user['status'],
                'created_at' => $user['created_at'],
            ],
            'department' => ['id' => $stu['department_id'], 'name' => $stu['department_name']],
            'placements' => $placement,
        ]);
    }

    /* ---------------- course registration ---------------- */

    public function registrationCatalog(Request $req): void
    {
        $stu = $this->student();

        $year = RegistrationService::registrationYear();
        $level = RegistrationService::studentYearLevel($stu['year']);
        $placement = $year ? Database::row(
            "SELECT section_id FROM student_section_placements
             WHERE student_id = ? AND academic_year_id = ? AND status = 'active' LIMIT 1",
            'ii', [$stu['id'], (int) $year['id']]
        ) : null;
        $windows = Database::rows(
            'SELECT s.id, s.name, s.registration_opens_at, s.registration_closes_at
             FROM semesters s WHERE s.academic_year_id = ?
             ORDER BY s.term_order',
            'i',
            [$year ? (int) $year['id'] : 0]
        );
        $now = date('Y-m-d H:i:s');
        $window = $windows[0] ?? null;
        $windowOpen = false;
        foreach ($windows as $candidate) {
            if ($candidate['registration_opens_at'] !== null && $candidate['registration_closes_at'] !== null
                && $now >= $candidate['registration_opens_at'] && $now <= $candidate['registration_closes_at']) {
                $window = $candidate;
                $windowOpen = true;
                break;
            }
        }

        $rows = (!$year || $level === null || !$placement) ? [] : Database::rows(
            "SELECT o.id, o.capacity, o.status, c.code, c.title, c.credits, c.year_level,
                    y.name AS year_name, s.name AS semester_name,
                    s.registration_opens_at, s.registration_closes_at,
                    (SELECT COUNT(*) FROM course_registrations r WHERE r.offering_id = o.id AND r.status = 'active') AS registered,
                    (SELECT r.id FROM course_registrations r WHERE r.offering_id = o.id AND r.student_id = ? AND r.status = 'active') AS my_registration_id,
                    (SELECT r.status FROM course_registrations r WHERE r.offering_id = o.id AND r.student_id = ? AND r.status <> 'active' ORDER BY r.changed_at DESC LIMIT 1) AS my_previous_status,
                    (SELECT COUNT(*) FROM offering_sections os WHERE os.offering_id = o.id) AS section_targets,
                    EXISTS (SELECT 1 FROM offering_sections os2
                            JOIN student_section_placements p2 ON p2.section_id = os2.section_id
                            WHERE os2.offering_id = o.id AND p2.student_id = ?
                              AND p2.academic_year_id = o.academic_year_id AND p2.status = 'active') AS my_section_eligible
             FROM course_offerings o
             JOIN courses c ON c.id = o.course_id
             JOIN academic_years y ON y.id = o.academic_year_id
             JOIN semesters s ON s.id = o.semester_id
             WHERE c.department_id = ? AND o.status = 'open' AND c.status = 'active'
               AND c.year_level = ? AND o.academic_year_id = ?
               AND (NOT EXISTS (SELECT 1 FROM offering_sections os WHERE os.offering_id = o.id)
                    OR EXISTS (SELECT 1 FROM offering_sections os WHERE os.offering_id = o.id AND os.section_id = ?))
             ORDER BY y.starts_on DESC, s.term_order, c.code",
            'iiiiiii',
            [$stu['id'], $stu['id'], $stu['id'], $stu['department_id'], $level, (int) $year['id'], (int) $placement['section_id']]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['registered'] = (int) $r['registered'];
            $r['my_registration_id'] = $r['my_registration_id'] !== null ? (int) $r['my_registration_id'] : null;
            $r['section_targets'] = (int) $r['section_targets'];
            $r['my_section_eligible'] = (bool) $r['my_section_eligible'];
            $r['capacity_left'] = $r['capacity'] === null ? null : max(0, (int) $r['capacity'] - $r['registered']);
            $now = date('Y-m-d H:i:s');
            $r['registration_open'] = $r['registration_opens_at'] !== null && $r['registration_closes_at'] !== null
                && $now >= $r['registration_opens_at'] && $now <= $r['registration_closes_at'];
        }
        Response::json([
            'items' => $rows,
            'window' => $window,
            'window_open' => (bool) $windowOpen,
            'academic_year' => $year,
            'study_year_level' => $level,
            'placement_available' => $placement !== null,
        ]);
    }

    public function registrationsCreate(Request $req): void
    {
        $user = Auth::requireUser();
        $offeringId = (int) ($req->input('offering_id') ?? 0);
        if ($offeringId <= 0) throw HttpError::badRequest('VALIDATION_FAILED', 'offering_id is required.');
        $result = RegistrationService::register((int) $user['id'], $offeringId, (int) $user['id']);
        Audit::log('registration.register', 'course_registrations', $result['registration_id'],
            ['offering_id' => $offeringId]);
        Response::json($result, 201);
    }

    public function registrationsDrop(Request $req): void
    {
        $user = Auth::requireUser();
        $id = (int) $req->param('id');
        $result = RegistrationService::drop((int) $user['id'], $id);
        Audit::log('registration.drop', 'course_registrations', $id, []);
        Response::json($result);
    }

    public function myCourses(Request $req): void
    {
        $stu = $this->student();
        $rows = Database::rows(
            "SELECT r.id AS registration_id, r.status, r.registered_at,
                    o.id AS offering_id, o.capacity, o.status AS offering_status,
                    c.code, c.title, c.credits,
                    y.name AS year_name, s.name AS semester_name,
                    (SELECT COUNT(*) FROM instructor_course_assignments a
                      JOIN users u ON u.id = a.user_id
                      WHERE a.offering_id = o.id) AS instructor_count,
                    (SELECT GROUP_CONCAT(u.full_name ORDER BY a.is_lead DESC SEPARATOR ', ')
                      FROM instructor_course_assignments a JOIN users u ON u.id = a.user_id
                      WHERE a.offering_id = o.id) AS instructors
             FROM course_registrations r
             JOIN course_offerings o ON o.id = r.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN academic_years y ON y.id = o.academic_year_id
             JOIN semesters s ON s.id = o.semester_id
             WHERE r.student_id = ?
             ORDER BY r.status = 'active' DESC, y.starts_on DESC, c.code",
            'i',
            [$stu['id']]
        );
        foreach ($rows as &$r) $r['registration_id'] = (int) $r['registration_id'];
        Response::json(['items' => $rows]);
    }

    /* ---------------- timetable & exams ---------------- */

    public function timetable(Request $req): void
    {
        $stu = $this->student();
        $year = RegistrationService::registrationYear();
        $placement = Database::row(
            "SELECT section_id FROM student_section_placements
             WHERE student_id = ? AND academic_year_id = ? AND status = 'active' LIMIT 1",
            'ii',
            [$stu['id'], (int) ($year['id'] ?? 0)]
        );
        $sectionId = $placement ? (int) $placement['section_id'] : null;
        if ($sectionId === null || !$year) {
            Response::json(['items' => [], 'section_id' => null]);
            return;
        }
        $typeColumn = ScheduleService::hasSessionType() ? 'cs.session_type' : "'lecture' AS session_type";

        $rows = Database::rows(
            'SELECT cs.id, cs.day_of_week, cs.start_time, cs.end_time, cs.valid_from, cs.valid_to,
                    c.code, c.title, c.year_level, sec.name AS section_name, ' . $typeColumn . ',
                    o.semester_id, sem.name AS semester_name, sem.starts_on AS semester_start,
                    sem.ends_on AS semester_end, sem.term_order,
                    r.name AS room_name, r.code AS room_code, u.full_name AS instructor_name
             FROM class_schedules cs
             JOIN course_offerings o ON o.id = cs.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN semesters sem ON sem.id = o.semester_id
             JOIN sections sec ON sec.id = cs.section_id
             JOIN course_registrations reg ON reg.offering_id = o.id AND reg.status = \'active\' AND reg.student_id = ?
             JOIN rooms r ON r.id = cs.room_id
             LEFT JOIN users u ON u.id = cs.instructor_id
             WHERE cs.section_id = ? AND o.academic_year_id = ?
             ORDER BY FIELD(cs.day_of_week,\'monday\',\'tuesday\',\'wednesday\',\'thursday\',\'friday\',\'saturday\',\'sunday\'), cs.start_time',
            'iii',
            [$stu['id'], $sectionId, (int) $year['id']]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows, 'section_id' => $sectionId]);
    }

    public function exams(Request $req): void
    {
        $stu = $this->student();
        $placement = Database::row(
            "SELECT section_id FROM student_section_placements
             WHERE student_id = ? AND status = 'active'
             ORDER BY academic_year_id DESC LIMIT 1",
            'i',
            [$stu['id']]
        );
        $sectionId = $placement ? (int) $placement['section_id'] : null;

        $rows = Database::rows(
            'SELECT e.id, e.exam_date, e.start_time, e.end_time,
                    c.code, c.title, r.name AS room_name, r.code AS room_code
             FROM examination_schedules e
             JOIN course_offerings o ON o.id = e.offering_id
             JOIN courses c ON c.id = o.course_id
             JOIN course_registrations reg ON reg.offering_id = o.id AND reg.status = \'active\' AND reg.student_id = ?
             JOIN rooms r ON r.id = e.room_id
             WHERE ' . ($sectionId ? 'e.section_id = ?' : '1 = 1') . '
             ORDER BY e.exam_date, e.start_time',
            $sectionId ? 'ii' : 'i',
            $sectionId ? [$stu['id'], $sectionId] : [$stu['id']]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /* ---------------- materials ---------------- */

    public function materialsIndex(Request $req): void
    {
        $stu = $this->student();
        $q = trim($req->queryStr('q'));
        $categoryId = $req->queryInt('category_id');

        $where = "m.is_active = 1 AND r.status = 'active' AND r.student_id = ?";
        $types = 'i';
        $params = [$stu['id']];
        if ($categoryId) { $where .= ' AND m.category_id = ?'; $types .= 'i'; $params[] = $categoryId; }
        if ($q !== '') { $where .= ' AND (m.title LIKE ? OR m.description LIKE ? OR c.title LIKE ? OR c.code LIKE ?)'; $types .= 'ssss'; array_push($params, "%$q%", "%$q%", "%$q%", "%$q%"); }

        $rows = Database::rows(
            "SELECT m.id, m.offering_id, c.code AS course_code, c.title AS course_title,
                    m.category_id, cat.name AS category_name, m.title, m.description,
                    m.original_filename, m.mime, m.size_bytes, m.created_at,
                    author.full_name AS author_name, d.name AS department_name
             FROM learning_materials m
             JOIN course_registrations r ON r.offering_id = m.offering_id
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

        $categories = Database::rows('SELECT id, name, sort_order FROM material_categories ORDER BY sort_order');
        Response::json(['items' => $rows, 'categories' => $categories]);
    }

    /* ---------------- assignments ---------------- */

    public function assignmentsIndex(Request $req): void
    {
        $stu = $this->student();
        $statusFilter = $req->queryStr('status'); // pending | submitted | returned | all

        $rows = Database::rows(
            "SELECT a.id, a.title, a.description, a.deadline_at, a.published_at, a.status,
                    c.code AS course_code, c.title AS course_title,
                    author.full_name AS author_name, d.name AS department_name,
                    s.id AS submission_id, s.status AS submission_status, s.submitted_at,
                    (SELECT rv.new_deadline_at FROM submission_reviews rv
                      WHERE rv.submission_id = s.id AND rv.status = 'returned'
                      ORDER BY rv.id DESC LIMIT 1) AS new_deadline_at
             FROM assignments a
             JOIN course_registrations r ON r.offering_id = a.offering_id AND r.status = 'active' AND r.student_id = ?
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             LEFT JOIN users author ON author.id = a.created_by
             LEFT JOIN instructors ins ON ins.user_id = author.id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, c.department_id)
             LEFT JOIN assignment_submissions s ON s.assignment_id = a.id AND s.student_id = ?
             WHERE a.status IN ('published', 'closed')
             ORDER BY a.deadline_at DESC",
            'ii',
            [$stu['id'], $stu['id']]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['submission_id'] = $r['submission_id'] !== null ? (int) $r['submission_id'] : null;
            $effective = $r['new_deadline_at'] ?? $r['deadline_at'];
            $r['effective_deadline'] = $effective;
            $r['is_overdue'] = $r['submission_id'] === null && $r['submission_status'] === null
                && strtotime($effective) < time();
            $r['can_submit'] = $r['status'] === 'published'
                && ($r['submission_id'] === null || $r['submission_status'] === 'returned')
                && ($r['submission_status'] !== 'returned' || strtotime($effective) > time())
                && ($r['submission_id'] === null || strtotime($r['deadline_at']) > time() || $r['submission_status'] === 'returned');
        }
        unset($r);

        if (in_array($statusFilter, ['pending', 'submitted', 'returned'], true)) {
            $rows = array_values(array_filter($rows, function ($r) use ($statusFilter) {
                if ($statusFilter === 'pending') return $r['submission_id'] === null && $r['status'] === 'published';
                if ($statusFilter === 'submitted') return in_array($r['submission_status'], ['submitted', 'reviewed'], true);
                return $r['submission_status'] === 'returned';
            }));
        }
        Response::json(['items' => $rows]);
    }

    public function assignmentsShow(Request $req): void
    {
        $stu = $this->student();
        $id = (int) $req->param('id');
        $a = Database::rows(
            "SELECT a.id, a.title, a.description, a.deadline_at, a.published_at, a.status, a.published_at,
                    c.code AS course_code, c.title AS course_title,
                    author.full_name AS author_name, d.name AS department_name
             FROM assignments a
             JOIN course_registrations r ON r.offering_id = a.offering_id AND r.status = 'active' AND r.student_id = ?
             JOIN course_offerings o ON o.id = a.offering_id
             JOIN courses c ON c.id = o.course_id
             LEFT JOIN users author ON author.id = a.created_by
             LEFT JOIN instructors ins ON ins.user_id = author.id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, c.department_id)
             WHERE a.id = ? AND a.status IN ('published', 'closed')",
            'ii',
            [$stu['id'], $id]
        );
        if (!$a) throw HttpError::notFound('Assignment not found.');
        $assignment = $a[0];
        $assignment['attachments'] = Database::rows(
            'SELECT id, original_filename, mime, size_bytes FROM assignment_attachments WHERE assignment_id = ?',
            'i',
            [$id]
        );
        foreach ($assignment['attachments'] as &$att) {
            $att['id'] = (int) $att['id'];
            $att['download_url'] = '/api/files/assignment/' . $att['id'];
        }
        unset($att);

        $sub = Database::row(
            'SELECT id, content_text, work_url, status, submitted_at, updated_at, replaced_count
             FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?',
            'ii',
            [$id, $stu['id']]
        );
        $reviews = [];
        $attachments = [];
        if ($sub) {
            $reviews = Database::rows(
                'SELECT r.id, r.status, r.feedback, r.new_deadline_at, r.reviewed_at, u.full_name AS reviewer_name
                 FROM submission_reviews r LEFT JOIN users u ON u.id = r.reviewer_id
                 WHERE r.submission_id = ? ORDER BY r.id ASC',
                'i',
                [(int) $sub['id']]
            );
            $attachments = Database::rows(
                'SELECT id, original_filename, mime, size_bytes FROM submission_attachments WHERE submission_id = ?',
                'i',
                [(int) $sub['id']]
            );
            foreach ($attachments as &$att) {
                $att['id'] = (int) $att['id'];
                $att['download_url'] = '/api/files/submission/' . $att['id'];
            }
            unset($att);
            $sub['id'] = (int) $sub['id'];
            $sub['attachments'] = $attachments;
        }

        $effective = $sub
            ? (Database::value(
                "SELECT new_deadline_at FROM submission_reviews
                 WHERE submission_id = ? AND status = 'returned' ORDER BY id DESC LIMIT 1",
                'i',
                [(int) $sub['id']]
              ) ?? $assignment['deadline_at'])
            : $assignment['deadline_at'];

        Response::json([
            'assignment' => $assignment,
            'submission' => $sub,
            'reviews' => $reviews,
            'effective_deadline' => $effective,
        ]);
    }

    /** Submit or replace work until the deadline — late submissions rejected (spec §9). */
    public function assignmentsSubmit(Request $req): void
    {
        $stu = $this->student();
        $id = (int) $req->param('id');

        $a = Database::row(
            "SELECT a.id, a.status, a.deadline_at
             FROM assignments a
             JOIN course_registrations r ON r.offering_id = a.offering_id AND r.status = 'active' AND r.student_id = ?
             WHERE a.id = ?",
            'ii',
            [$stu['id'], $id]
        );
        if ($a === null) throw HttpError::notFound('Assignment not found.');
        if ($a['status'] !== 'published') {
            throw HttpError::conflict('NOT_PUBLISHED', 'This assignment is not accepting submissions.');
        }

        $existing = Database::row(
            'SELECT id, status, submitted_at FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?',
            'ii',
            [$id, $stu['id']]
        );
        $effectiveDeadline = $a['deadline_at'];
        if ($existing && $existing['status'] === 'returned') {
            $newDl = Database::value(
                "SELECT new_deadline_at FROM submission_reviews
                 WHERE submission_id = ? AND status = 'returned' ORDER BY id DESC LIMIT 1",
                'i',
                [(int) $existing['id']]
            );
            if ($newDl) $effectiveDeadline = $newDl;
        }
        // late submissions rejected (spec §9) — deadline is the allow-until time
        if (strtotime($effectiveDeadline) < time()) {
            throw HttpError::conflict('DEADLINE_PASSED',
                'The deadline has passed. Late submissions are not accepted.');
        }

        $content = trim($req->str('content_text'));
        $workUrl = trim($req->str('work_url'));
        $file = $req->file('file');
        if ($content === '' && $workUrl === '' && $file === null) {
            throw HttpError::unprocessable('VALIDATION_FAILED',
                'Provide written work, a link, or a file.',
                ['content_text' => 'Submission content is required.']);
        }
        if ($workUrl !== '' && filter_var($workUrl, FILTER_VALIDATE_URL) === false) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'The link must be a valid URL.',
                ['work_url' => 'Invalid URL.']);
        }

        $stored = $file ? Files::storeUpload($file, 'assignments/submissions') : null;

        $submissionId = Database::tx(function () use ($existing, $id, $stu, $content, $workUrl, $stored) {
            if ($existing) {
                $sid = (int) $existing['id'];
                Database::exec(
                    'UPDATE assignment_submissions
                     SET content_text = ?, work_url = ?, status = \'submitted\',
                         submitted_at = NOW(), updated_at = NOW(), replaced_count = replaced_count + 1
                     WHERE id = ?',
                    'ssi',
                    [$content ?: null, $workUrl ?: null, $sid]
                );
                // replace file: remove previous attachments
                $old = Database::rows('SELECT id, stored_path FROM submission_attachments WHERE submission_id = ?', 'i', [$sid]);
                foreach ($old as $o) {
                    Files::deleteStored($o['stored_path']);
                    Database::exec('DELETE FROM submission_attachments WHERE id = ?', 'i', [(int) $o['id']]);
                }
            } else {
                Database::exec(
                    'INSERT INTO assignment_submissions (assignment_id, student_id, content_text, work_url, status)
                     VALUES (?, ?, ?, ?, \'submitted\')',
                    'iiss',
                    [$id, $stu['id'], $content ?: null, $workUrl ?: null]
                );
                $sid = Database::insertId();
            }
            if ($stored) {
                Database::exec(
                    'INSERT INTO submission_attachments (submission_id, original_filename, stored_path, mime, size_bytes)
                     VALUES (?, ?, ?, ?, ?)',
                    'isssi',
                    [$sid, $stored['original'], $stored['path'], $stored['mime'], $stored['size']]
                );
            }
            return $sid;
        });

        Audit::log($existing ? 'submission.replace' : 'submission.create', 'assignment_submissions', $submissionId,
            ['assignment_id' => $id]);
        Response::json([
            'submission_id' => $submissionId,
            'status' => 'submitted',
            'replaced' => (bool) $existing,
        ], 201);
    }

    /* ---------------- announcements ---------------- */

    public function announcementsIndex(Request $req): void
    {
        $user = Auth::requireUser();
        [$where, $types, $params] = AnnouncementService::visibleWhere($user, 'student');
        $rows = Database::rows(
            "SELECT a.id, a.scope, a.visibility, a.title, a.body, a.status, a.published_at, a.created_at,
                    u.full_name AS author_name, d.name AS department_name
             FROM announcements a LEFT JOIN users u ON u.id = a.author_id
             LEFT JOIN instructors ins ON ins.user_id = u.id
             LEFT JOIN course_offerings ao ON ao.id = a.offering_id
             LEFT JOIN courses ac ON ac.id = ao.course_id
             LEFT JOIN departments d ON d.id = COALESCE(ins.department_id, a.department_id, ac.department_id)
             WHERE $where AND a.status = 'published'
             ORDER BY a.published_at DESC, a.id DESC LIMIT 100",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }
}

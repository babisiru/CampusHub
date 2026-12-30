<?php
/**
 * Reports (spec §12): role-limited, built from real records, with filters
 * and CSV export. HODs get department reports; the Administrator gets
 * university-wide + system reports. No attendance/grades (excluded by spec).
 */
final class ReportController
{
    /** Stream rows as CSV download. @param array<string,string> $headers label => key */
    private function csv(string $name, array $headers, array $rows): never
    {
        Audit::log('report.export', 'reports', null, ['report' => $name, 'rows' => count($rows)]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, array_values($headers));
        foreach ($rows as $r) {
            $line = [];
            foreach ($headers as $key) {
                $line[] = $r[$key] ?? '';
            }
            fputcsv($out, $line);
        }
        fclose($out);
        exit;
    }

    private function wantsCsv(Request $req): bool
    {
        return $req->queryStr('format') === 'csv';
    }

    /* ================= HOD reports (department-scoped) ================= */

    public function hodReport(Request $req): void
    {
        $dept = Auth::requireHodDepartment();
        $name = (string) $req->param('name');
        $from = $req->queryStr('from');
        $to = $req->queryStr('to');

        switch ($name) {
            case 'enrollment':
                $rows = Database::rows(
                    "SELECT b.label AS batch, sec.name AS section, y.name AS year,
                            COUNT(*) AS students_placed
                     FROM student_section_placements p
                     JOIN sections sec ON sec.id = p.section_id
                     JOIN batches b ON b.id = p.batch_id
                     JOIN academic_years y ON y.id = p.academic_year_id
                     WHERE b.department_id = ? AND p.status = 'active'
                     GROUP BY b.label, sec.name, y.name
                     ORDER BY y.name DESC, b.label, sec.name",
                    'i',
                    [$dept]
                );
                $extra = Database::row(
                    "SELECT COUNT(*) AS unplaced
                     FROM students s WHERE s.department_id = ?
                       AND NOT EXISTS (SELECT 1 FROM student_section_placements p
                                       WHERE p.student_id = s.id AND p.status = 'active')",
                    'i',
                    [$dept]
                );
                $rows[] = ['batch' => '—', 'section' => '—', 'year' => 'unplaced', 'students_placed' => (int) $extra['unplaced']];
                $this->emit($req, 'hod-enrollment', ['batch', 'section', 'year', 'students_placed'], $rows);
                break;

            case 'registrations':
                $rows = Database::rows(
                    "SELECT c.code, c.title, y.name AS year, s.name AS semester,
                            o.capacity, o.status,
                            (SELECT COUNT(*) FROM course_registrations r
                              WHERE r.offering_id = o.id AND r.status = 'active') AS registered
                     FROM course_offerings o
                     JOIN courses c ON c.id = o.course_id
                     JOIN academic_years y ON y.id = o.academic_year_id
                     JOIN semesters s ON s.id = o.semester_id
                     WHERE c.department_id = ?
                     ORDER BY y.name DESC, s.term_order, c.code",
                    'i',
                    [$dept]
                );
                $this->emit($req, 'hod-registrations', ['code', 'title', 'year', 'semester', 'capacity', 'status', 'registered'], $rows);
                break;

            case 'workload':
                $rows = Database::rows(
                    "SELECT u.full_name, u.login_id, i.title,
                            (SELECT COUNT(*) FROM instructor_course_assignments a
                              JOIN course_offerings o ON o.id = a.offering_id
                              WHERE a.user_id = u.id AND o.status <> 'archived') AS offerings,
                            (SELECT COUNT(*) FROM instructor_course_assignments a
                              JOIN course_offerings o ON o.id = a.offering_id
                              JOIN course_registrations r ON r.offering_id = o.id AND r.status = 'active'
                              WHERE a.user_id = u.id) AS students_taught
                     FROM instructors i
                     JOIN users u ON u.id = i.user_id
                     WHERE i.department_id = ? AND u.status = 'active'
                     ORDER BY u.full_name",
                    'i',
                    [$dept]
                );
                $this->emit($req, 'hod-workload', ['full_name', 'login_id', 'title', 'offerings', 'students_taught'], $rows);
                break;

            case 'conflicts':
                $rows = $this->deptConflicts($dept);
                $this->emit($req, 'hod-conflicts', ['day', 'start_time', 'end_time', 'kind', 'detail_a', 'detail_b'], $rows);
                break;

            case 'submissions':
                $rows = Database::rows(
                    "SELECT c.code, a.title AS assignment, a.deadline_at, a.status,
                            (SELECT COUNT(*) FROM assignment_submissions s WHERE s.assignment_id = a.id) AS submitted,
                            (SELECT COUNT(*) FROM assignment_submissions s
                              WHERE s.assignment_id = a.id AND s.status = 'submitted') AS awaiting_review,
                            (SELECT COUNT(*) FROM assignment_submissions s
                              WHERE s.assignment_id = a.id AND s.status = 'returned') AS returned
                     FROM assignments a
                     JOIN course_offerings o ON o.id = a.offering_id
                     JOIN courses c ON c.id = o.course_id
                     WHERE c.department_id = ?
                     ORDER BY a.deadline_at DESC",
                    'i',
                    [$dept]
                );
                $this->emit($req, 'hod-submissions', ['code', 'assignment', 'deadline_at', 'status', 'submitted', 'awaiting_review', 'returned'], $rows);
                break;

            case 'rooms':
                $rows = Database::rows(
                    "SELECT r.code, r.name, r.type, r.capacity, r.availability,
                            (SELECT COUNT(*) FROM class_schedules cs WHERE cs.room_id = r.id) AS weekly_slots
                     FROM rooms r
                     WHERE r.department_id = ? OR r.department_id IS NULL
                     ORDER BY r.code",
                    'i',
                    [$dept]
                );
                $this->emit($req, 'hod-rooms', ['code', 'name', 'type', 'capacity', 'availability', 'weekly_slots'], $rows);
                break;

            case 'support':
                $rows = Database::rows(
                    "SELECT status, COUNT(*) AS tickets, MAX(updated_at) AS last_activity
                     FROM support_tickets WHERE department_id = ?
                     GROUP BY status ORDER BY FIELD(status,'open','in_progress','waiting','resolved','closed')",
                    'i',
                    [$dept]
                );
                $this->emit($req, 'hod-support', ['status', 'tickets', 'last_activity'], $rows);
                break;

            default:
                throw HttpError::notFound('Unknown report.');
        }
    }

    /* ================= Administrator reports ================= */

    public function adminReport(Request $req): void
    {
        $name = (string) $req->param('name');

        switch ($name) {
            case 'accounts':
                $rows = Database::rows(
                    "SELECT role, status, COUNT(*) AS accounts
                     FROM users GROUP BY role, status ORDER BY role, status"
                );
                $this->emit($req, 'admin-accounts', ['role', 'status', 'accounts'], $rows);
                break;

            case 'security':
                $rows = Database::rows(
                    "SELECT login_id, attempted_at, success, ip AS ip_address
                     FROM login_attempts
                     WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                     ORDER BY attempted_at DESC LIMIT 500"
                );
                foreach ($rows as &$r) { $r['success'] = $r['success'] ? 'yes' : 'no'; }
                $this->emit($req, 'admin-security', ['login_id', 'attempted_at', 'success', 'ip_address'], $rows);
                break;

            case 'backups':
                $rows = Database::rows(
                    'SELECT filename, created_at, size_bytes, status, notes FROM backup_records ORDER BY created_at DESC'
                );
                $this->emit($req, 'admin-backups', ['filename', 'created_at', 'size_bytes', 'status', 'notes'], $rows);
                break;

            case 'support':
                $rows = Database::rows(
                    "SELECT COALESCE(c.audience, 'system') AS scope, t.status, COUNT(*) AS tickets,
                            MAX(t.updated_at) AS last_activity
                     FROM support_tickets t
                     LEFT JOIN support_categories c ON c.id = t.category_id
                     GROUP BY COALESCE(c.audience, 'system'), t.status
                     ORDER BY scope, FIELD(t.status,'open','in_progress','waiting','resolved','closed')"
                );
                $this->emit($req, 'admin-support', ['scope', 'status', 'tickets', 'last_activity'], $rows);
                break;

            case 'enrollment':
                $rows = Database::rows(
                    "SELECT d.name AS department, y.name AS year,
                            COUNT(*) AS active_placements
                     FROM student_section_placements p
                     JOIN sections sec ON sec.id = p.section_id
                     JOIN batches b ON b.id = p.batch_id
                     JOIN departments d ON d.id = b.department_id
                     JOIN academic_years y ON y.id = p.academic_year_id
                     WHERE p.status = 'active'
                     GROUP BY d.name, y.name ORDER BY d.name, y.name DESC"
                );
                $this->emit($req, 'admin-enrollment', ['department', 'year', 'active_placements'], $rows);
                break;

            case 'registrations':
                $rows = Database::rows(
                    "SELECT d.name AS department, c.code, o.capacity, o.status,
                            (SELECT COUNT(*) FROM course_registrations r
                              WHERE r.offering_id = o.id AND r.status = 'active') AS registered
                     FROM course_offerings o
                     JOIN courses c ON c.id = o.course_id
                     JOIN departments d ON d.id = c.department_id
                     ORDER BY d.name, c.code"
                );
                $this->emit($req, 'admin-registrations', ['department', 'code', 'capacity', 'status', 'registered'], $rows);
                break;

            case 'audit':
                $rows = Database::rows(
                    "SELECT action, entity_type, COUNT(*) AS occurrences, MAX(created_at) AS last_seen
                     FROM audit_logs
                     WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                     GROUP BY action, entity_type
                     ORDER BY occurrences DESC"
                );
                $this->emit($req, 'admin-audit', ['action', 'entity_type', 'occurrences', 'last_seen'], $rows);
                break;

            default:
                throw HttpError::notFound('Unknown report.');
        }
    }

    /** Available report names for the UI (role-aware; HOD + admin only). */
    public function catalog(Request $req): void
    {
        if (!in_array(Auth::role(), ['hod', 'admin'], true)) {
            throw HttpError::forbidden('Reports are available to Heads of Department and the Administrator.');
        }
        $hod = [
            ['name' => 'enrollment', 'title' => 'Enrollment by batch/section', 'description' => 'Active placements + unplaced students'],
            ['name' => 'registrations', 'title' => 'Course registrations', 'description' => 'Offerings with registered vs capacity'],
            ['name' => 'workload', 'title' => 'Instructor workload', 'description' => 'Offerings and students per instructor'],
            ['name' => 'conflicts', 'title' => 'Schedule conflicts', 'description' => 'Overlapping room/instructor/section slots'],
            ['name' => 'submissions', 'title' => 'Assignment submissions', 'description' => 'Submitted / awaiting review / returned'],
            ['name' => 'rooms', 'title' => 'Rooms & usage', 'description' => 'Department + shared rooms with slot counts'],
            ['name' => 'support', 'title' => 'Support tickets', 'description' => 'Department tickets by status'],
        ];
        $admin = array_merge($hod, [
            ['name' => 'accounts', 'title' => 'Accounts', 'description' => 'Users by role and status'],
            ['name' => 'security', 'title' => 'Security (30 days)', 'description' => 'Login attempts, successes, IPs'],
            ['name' => 'backups', 'title' => 'Backups', 'description' => 'Backup records with sizes and status'],
            ['name' => 'audit', 'title' => 'Audit activity (30 days)', 'description' => 'Action counts by entity'],
        ]);
        Response::json(['items' => Auth::role() === 'admin' ? $admin : $hod]);
    }

    /* ================= helpers ================= */

    private function emit(Request $req, string $name, array $headers, array $rows): void
    {
        if ($this->wantsCsv($req)) {
            $this->csv($name, $headers, $rows);
        }
        Response::json(['report' => $name, 'items' => $rows]);
    }

    /** Detect overlapping class slots for a department (same rules as ScheduleService). */
    private function deptConflicts(int $dept): array
    {
        $rows = Database::rows(
            "SELECT cs1.day_of_week AS day, cs1.start_time, cs1.end_time,
                    c1.code AS code_a, c2.code AS code_b,
                    r1.code AS room_a, r2.code AS room_b,
                    cs1.room_id AS room1, cs2.room_id AS room2,
                    cs1.instructor_id AS instr1, cs2.instructor_id AS instr2,
                    cs1.section_id AS sec1, cs2.section_id AS sec2
             FROM class_schedules cs1
             JOIN class_schedules cs2 ON cs1.id < cs2.id
               AND cs1.day_of_week = cs2.day_of_week
               AND cs1.start_time < cs2.end_time AND cs2.start_time < cs1.end_time
             JOIN course_offerings o1 ON o1.id = cs1.offering_id
             JOIN course_offerings o2 ON o2.id = cs2.offering_id
             JOIN courses c1 ON c1.id = o1.course_id
             JOIN courses c2 ON c2.id = o2.course_id
             JOIN rooms r1 ON r1.id = cs1.room_id
             JOIN rooms r2 ON r2.id = cs2.room_id
             WHERE c1.department_id = ? AND c2.department_id = ?",
            'ii',
            [$dept, $dept]
        );
        $out = [];
        foreach ($rows as $r) {
            $kinds = [];
            if ($r['room1'] == $r['room2']) $kinds[] = 'room';
            if ($r['instr1'] !== null && $r['instr1'] == $r['instr2']) $kinds[] = 'instructor';
            if ($r['sec1'] == $r['sec2']) $kinds[] = 'section';
            foreach ($kinds as $k) {
                $out[] = [
                    'day' => $r['day'],
                    'start_time' => substr((string) $r['start_time'], 0, 5),
                    'end_time' => substr((string) $r['end_time'], 0, 5),
                    'kind' => $k,
                    'detail_a' => $r['code_a'] . ' @ ' . $r['room_a'],
                    'detail_b' => $r['code_b'] . ' @ ' . $r['room_b'],
                ];
            }
        }
        return $out;
    }
}

<?php
/**
 * Academic calendar (spec §9): years, semesters, registration windows,
 * assignment deadlines, exams, events and calendar entries — filtered by
 * role and department. One unified feed for the calendar pages.
 */
final class CalendarController
{
    public function feed(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $items = [];

        $from = $req->queryStr('from') ?: date('Y-m-d', strtotime('-30 days'));
        $to = $req->queryStr('to') ?: date('Y-m-d', strtotime('+180 days'));
        $types = array_filter(explode(',', (string) $req->queryStr('types')));
        $want = static function (string $t) use ($types): bool {
            return !$types || in_array($t, $types, true);
        };

        // academic years + semesters + registration windows
        if ($want('year') || $want('semester') || $want('window')) {
            $years = Database::rows(
                'SELECT id, name, starts_on, ends_on, is_current FROM academic_years
                 WHERE ends_on >= ? AND starts_on <= ? ORDER BY starts_on',
                'ss',
                [$from, $to]
            );
            foreach ($years as $y) {
                if ($want('year')) {
                    $items[] = [
                        'type' => 'year', 'title' => 'Academic year ' . $y['name'],
                        'starts_on' => $y['starts_on'], 'ends_on' => $y['ends_on'],
                        'link' => null, 'highlight' => (bool) $y['is_current'],
                    ];
                }
            }
            // include semesters that overlap the range OR whose registration
            // window overlaps it (windows can be open "now" even when the
            // semester itself starts far in the future)
            $sems = Database::rows(
                'SELECT s.id, s.name, s.starts_on, s.ends_on, s.term_order,
                        CASE WHEN CURDATE() BETWEEN s.starts_on AND s.ends_on THEN 1 ELSE 0 END AS is_current,
                        s.registration_opens_at, s.registration_closes_at, y.name AS year_name
                 FROM semesters s JOIN academic_years y ON y.id = s.academic_year_id
                 WHERE (s.ends_on >= ? AND s.starts_on <= ?)
                    OR (s.registration_opens_at IS NOT NULL
                        AND DATE(s.registration_opens_at) <= ?
                        AND DATE(COALESCE(s.registration_closes_at, s.registration_opens_at)) >= ?)
                 ORDER BY s.starts_on, s.term_order',
                'ssss',
                [$from, $to, $to, $from]
            );
            foreach ($sems as $s) {
                $semOverlap = $s['ends_on'] >= $from && $s['starts_on'] <= $to;
                if ($want('semester') && $semOverlap) {
                    $items[] = [
                        'type' => 'semester', 'title' => "{$s['year_name']} · {$s['name']}",
                        'starts_on' => $s['starts_on'], 'ends_on' => $s['ends_on'],
                        'link' => null, 'highlight' => (bool) $s['is_current'],
                    ];
                }
                $winFrom = $s['registration_opens_at'] ? substr($s['registration_opens_at'], 0, 10) : null;
                $winTo = $s['registration_closes_at'] ? substr($s['registration_closes_at'], 0, 10) : $winFrom;
                $winOverlap = $winFrom && $winFrom <= $to && $winTo >= $from;
                if ($want('window') && $s['registration_opens_at'] && $winOverlap) {
                    $items[] = [
                        'type' => 'window',
                        'title' => "Registration window — {$s['name']}",
                        'starts_on' => $winFrom,
                        'ends_on' => $s['registration_closes_at'] ? substr($s['registration_closes_at'], 0, 10) : null,
                        'link' => '/register.html', 'highlight' => false,
                        'note' => 'Course registration open ' . $s['registration_opens_at'] . ' → ' . $s['registration_closes_at'],
                    ];
                }
            }
        }

        // assignment deadlines, scoped to what this user can see
        if ($want('deadline')) {
            $items = array_merge($items, $this->deadlines($user, $role, $from, $to));
        }

        // exams
        if ($want('exam')) {
            $items = array_merge($items, $this->exams($user, $role, $from, $to));
        }

        // events (same visibility rules as /api/events)
        if ($want('event')) {
            $items = array_merge($items, $this->events($user, $role, $from, $to));
        }

        // academic calendar entries (uni-wide + own department)
        if ($want('calendar')) {
            $items = array_merge($items, $this->calendarEntries($user, $role, $from, $to));
        }

        foreach ($items as &$item) {
            $item['display_kind'] = match ($item['type']) {
                'exam' => 'official_exam',
                'deadline' => 'assignment',
                'event' => EventTypes::kindForName($item['category_name'] ?? null),
                'calendar' => match ($item['event_type'] ?? '') {
                    'exam' => 'official_exam', 'deadline' => 'deadline', 'event' => 'event', default => 'academic'
                },
                default => 'academic'
            };
        }
        unset($item);
        usort($items, static fn(array $a, array $b): int => strcmp($a['starts_on'] ?? $a['starts_at'] ?? '', $b['starts_on'] ?? $b['starts_at'] ?? ''));
        Response::json(['items' => $items, 'from' => $from, 'to' => $to]);
    }

    private function deadlines(array $user, string $role, string $from, string $to): array
    {
        $out = [];
        if ($role === 'student') {
            $rows = Database::rows(
                "SELECT a.title, a.deadline_at, c.code, c.title AS course_title
                 FROM assignments a
                 JOIN course_offerings o ON o.id = a.offering_id
                 JOIN courses c ON c.id = o.course_id
                 JOIN course_registrations r ON r.offering_id = o.id AND r.status = 'active'
                 JOIN students s ON s.id = r.student_id
                 WHERE s.user_id = ? AND a.status = 'published' AND DATE(a.deadline_at) BETWEEN ? AND ?
                 ORDER BY a.deadline_at",
                'iss',
                [(int) $user['id'], $from, $to]
            );
        } elseif ($role === 'instructor' || $role === 'hod') {
            $deptClause = $role === 'hod'
                ? 'c.department_id = ' . (int) Auth::requireHodDepartment()
                : 'o.id IN (SELECT offering_id FROM instructor_course_assignments WHERE user_id = ' . (int) $user['id'] . ')';
            $rows = Database::rows(
                "SELECT a.title, a.deadline_at, c.code, c.title AS course_title
                 FROM assignments a
                 JOIN course_offerings o ON o.id = a.offering_id
                 JOIN courses c ON c.id = o.course_id
                 WHERE $deptClause AND a.status = 'published' AND DATE(a.deadline_at) BETWEEN ? AND ?
                 ORDER BY a.deadline_at",
                'ss',
                [$from, $to]
            );
        } else { // admin: everything
            $rows = Database::rows(
                "SELECT a.title, a.deadline_at, c.code, c.title AS course_title
                 FROM assignments a
                 JOIN course_offerings o ON o.id = a.offering_id
                 JOIN courses c ON c.id = o.course_id
                 WHERE a.status = 'published' AND DATE(a.deadline_at) BETWEEN ? AND ?
                 ORDER BY a.deadline_at",
                'ss',
                [$from, $to]
            );
        }
        foreach ($rows as $r) {
            $out[] = [
                'type' => 'deadline', 'title' => $r['title'] . " ({$r['code']})",
                'starts_on' => substr($r['deadline_at'], 0, 10),
                'ends_on' => null, 'link' => '/assignments.html', 'highlight' => false,
                'note' => 'Due ' . $r['deadline_at'],
            ];
        }
        return $out;
    }

    private function exams(array $user, string $role, string $from, string $to): array
    {
        if ($role === 'student') {
            $rows = Database::rows(
                "SELECT e.exam_date, e.start_time, e.end_time, c.code, r.name AS room_name
                 FROM examination_schedules e
                 JOIN course_offerings o ON o.id = e.offering_id
                 JOIN courses c ON c.id = o.course_id
                 JOIN course_registrations reg ON reg.offering_id = o.id AND reg.status = 'active'
                 JOIN students s ON s.id = reg.student_id
                 JOIN rooms r ON r.id = e.room_id
                 WHERE s.user_id = ? AND e.exam_date BETWEEN ? AND ?
                 ORDER BY e.exam_date, e.start_time",
                'iss',
                [(int) $user['id'], $from, $to]
            );
        } elseif ($role === 'hod') {
            $rows = Database::rows(
                "SELECT e.exam_date, e.start_time, e.end_time, c.code, r.name AS room_name
                 FROM examination_schedules e
                 JOIN course_offerings o ON o.id = e.offering_id
                 JOIN courses c ON c.id = o.course_id
                 JOIN rooms r ON r.id = e.room_id
                 WHERE c.department_id = ? AND e.exam_date BETWEEN ? AND ?
                 ORDER BY e.exam_date, e.start_time",
                'iss',
                [(int) Auth::requireHodDepartment(), $from, $to]
            );
        } elseif ($role === 'instructor') {
            $rows = Database::rows(
                "SELECT e.exam_date, e.start_time, e.end_time, c.code, r.name AS room_name
                 FROM examination_schedules e
                 JOIN course_offerings o ON o.id = e.offering_id
                 JOIN courses c ON c.id = o.course_id
                 JOIN rooms r ON r.id = e.room_id
                 WHERE o.id IN (SELECT offering_id FROM instructor_course_assignments WHERE user_id = ?)
                   AND e.exam_date BETWEEN ? AND ?
                 ORDER BY e.exam_date, e.start_time",
                'iss',
                [(int) $user['id'], $from, $to]
            );
        } else {
            $rows = Database::rows(
                "SELECT e.exam_date, e.start_time, e.end_time, c.code, r.name AS room_name
                 FROM examination_schedules e
                 JOIN course_offerings o ON o.id = e.offering_id
                 JOIN courses c ON c.id = o.course_id
                 JOIN rooms r ON r.id = e.room_id
                 WHERE e.exam_date BETWEEN ? AND ?
                 ORDER BY e.exam_date, e.start_time",
                'ss',
                [$from, $to]
            );
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'type' => 'exam', 'title' => "Exam — {$r['code']}",
                'starts_on' => $r['exam_date'], 'ends_on' => $r['exam_date'],
                'link' => '/exams.html', 'highlight' => true,
                'note' => substr($r['start_time'], 0, 5) . '–' . substr($r['end_time'], 0, 5) . ' · ' . $r['room_name'],
            ];
        }
        return $out;
    }

    private function events(array $user, string $role, string $from, string $to): array
    {
        $dept = 0;
        if ($role === 'hod') $dept = Auth::requireHodDepartment();
        elseif ($role === 'student') $dept = (int) (Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);
        elseif ($role === 'instructor') $dept = (int) (Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);

        $where = "e.status = 'published' AND DATE(e.starts_at) <= ? AND DATE(e.ends_at) >= ?";
        $types = 'ss';
        $params = [$to, $from];
        if ($role !== 'admin') {
            $where .= " AND (e.audience = 'public' OR e.audience = 'university'";
            if ($dept > 0) {
                $where .= " OR (e.audience = 'department' AND e.department_id = ?)";
                $types .= 'i';
                $params[] = $dept;
            }
            $where .= ')';
        }

        $rows = Database::rows(
            "SELECT e.id, e.title, e.starts_at, e.ends_at, e.location, e.audience, c.name AS category_name
             FROM events e LEFT JOIN event_categories c ON c.id = e.category_id WHERE $where ORDER BY e.starts_at",
            $types,
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'type' => 'event', 'title' => $r['title'],
                'id' => (int) $r['id'], 'category_name' => $r['category_name'],
                'starts_on' => substr($r['starts_at'], 0, 10),
                'ends_on' => substr($r['ends_at'], 0, 10),
                'link' => '/events.html', 'highlight' => $r['audience'] === 'public',
                'note' => $r['location'] ? 'At ' . $r['location'] : null,
                'starts_at' => $r['starts_at'],
            ];
        }
        return $out;
    }

    private function calendarEntries(array $user, string $role, string $from, string $to): array
    {
        $dept = 0;
        if ($role === 'hod') $dept = Auth::requireHodDepartment();
        elseif ($role === 'student') $dept = (int) (Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);
        elseif ($role === 'instructor') $dept = (int) (Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);

        $where = 'cal.starts_on <= ? AND (cal.ends_on IS NULL OR cal.ends_on >= ?) AND (cal.department_id IS NULL';
        $types = 'ss';
        $params = [$to, $from];
        if ($dept > 0) {
            $where .= ' OR cal.department_id = ?';
            $types .= 'i';
            $params[] = $dept;
        }
        $where .= ')';

        $rows = Database::rows(
            "SELECT cal.id, cal.title, cal.event_type, cal.starts_on, cal.ends_on, cal.notes
             FROM academic_calendar_events cal WHERE $where ORDER BY cal.starts_on",
            $types,
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'type' => 'calendar', 'title' => $r['title'],
                'starts_on' => $r['starts_on'], 'ends_on' => $r['ends_on'],
                'link' => null, 'highlight' => $r['event_type'] === 'registration_window',
                'note' => $r['notes'], 'event_type' => $r['event_type'],
            ];
        }
        return $out;
    }

    /** HOD/Admin: manage academic calendar entries. */
    public function manageIndex(Request $req): void
    {
        $dept = Auth::role() === 'hod' ? Auth::requireHodDepartment() : null;
        $where = $dept ? '(cal.department_id IS NULL OR cal.department_id = ?)' : '1=1';
        $rows = Database::rows(
            "SELECT cal.*, y.name AS year_name, s.name AS semester_name
             FROM academic_calendar_events cal
             JOIN academic_years y ON y.id = cal.academic_year_id
             LEFT JOIN semesters s ON s.id = cal.semester_id
             WHERE $where ORDER BY cal.starts_on DESC LIMIT 200",
            $dept ? 'i' : '',
            $dept ? [$dept] : []
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function manageCreate(Request $req): void
    {
        $role = Auth::role();
        $dept = null;
        if ($role === 'hod') $dept = Auth::requireHodDepartment();

        $v = Validator::make()->input($req->body());
        $v->required('academic_year_id')->required('title')->string('title', 3, 200, 'Title')
          ->required('event_type')->oneOf('event_type', ['registration_window', 'deadline', 'exam', 'holiday', 'event', 'other'])
          ->required('starts_on');
        $v->check();
        if (strtotime($req->str('starts_on')) === false) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Start date is invalid.', ['starts_on' => 'Invalid date.']);
        }
        $yearId = $req->int('academic_year_id');
        if (Database::value('SELECT id FROM academic_years WHERE id = ?', 'i', [$yearId]) === null) {
            throw HttpError::notFound('Academic year not found.');
        }
        $semId = $req->int('semester_id');
        if ($semId && Database::value('SELECT id FROM semesters WHERE id = ?', 'i', [$semId]) === null) {
            throw HttpError::notFound('Semester not found.');
        }
        if ($role === 'hod' && $req->input('department_id') && (int) $req->input('department_id') !== $dept) {
            throw HttpError::forbidden('HODs can only add entries for their own department.');
        }
        if ($role === 'hod') $dept = $req->input('department_id') ? $dept : $dept;

        Database::exec(
            'INSERT INTO academic_calendar_events
                (academic_year_id, semester_id, department_id, title, event_type, starts_on, ends_on, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iiisssssi',
            [
                $yearId, $semId ?: null, $dept, trim($req->str('title')), $req->str('event_type'),
                $req->str('starts_on'), $req->str('ends_on') ?: null,
                trim($req->str('notes')) ?: null, (int) Auth::id(),
            ]
        );
        $id = Database::insertId();
        Audit::log('calendar_entry.create', 'academic_calendar_events', $id, ['type' => $req->str('event_type')]);
        Response::json(['id' => $id], 201);
    }

    public function manageDelete(Request $req): void
    {
        $id = (int) $req->param('id');
        $row = Database::row('SELECT id, department_id FROM academic_calendar_events WHERE id = ?', 'i', [$id]);
        if ($row === null) throw HttpError::notFound('Calendar entry not found.');
        if (Auth::role() === 'hod') {
            $dept = Auth::requireHodDepartment();
            if ($row['department_id'] !== null && (int) $row['department_id'] !== $dept) {
                throw HttpError::forbidden();
            }
            if ($row['department_id'] === null) {
                throw HttpError::forbidden('University-wide calendar entries are managed by the Administrator.');
            }
        }
        Database::exec('DELETE FROM academic_calendar_events WHERE id = ?', 'i', [$id]);
        Audit::log('calendar_entry.delete', 'academic_calendar_events', $id, []);
        Response::json(['deleted' => true]);
    }
}

<?php
/**
 * Course registration (spec §8): window, department, placement, section,
 * capacity, duplicates and timetable conflicts — all inside one transaction.
 */
final class RegistrationService
{
    /** Convert the student registration labels to the numeric course year level. */
    public static function studentYearLevel(?string $year): ?int
    {
        $year = strtolower(trim((string) $year));
        $words = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4,
            'fifth' => 5, 'sixth' => 6, 'seventh' => 7];
        if (preg_match('/^(first|second|third|fourth|fifth|sixth|seventh)(?:\s+year)?$/', $year, $m)) {
            return $words[$m[1]];
        }
        if (preg_match('/^(?:year\s*)?([1-7])(?:st|nd|rd|th)?(?:\s*year)?$/', $year, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    /** The current academic calendar year, with the existing latest-year fallback. */
    public static function registrationYear(): ?array
    {
        return Database::row(
            'SELECT id, name, starts_on FROM academic_years ORDER BY is_current DESC, starts_on DESC, id DESC LIMIT 1'
        );
    }

    /** @throws HttpError */
    public static function register(int $studentUserId, int $offeringId, ?int $actorId): array
    {
        $student = Database::row(
            'SELECT s.id, s.department_id, s.year FROM students s WHERE s.user_id = ?',
            'i',
            [$studentUserId]
        );
        if ($student === null) throw HttpError::notFound('Student record not found.');
        $studentId = (int) $student['id'];

        return Database::tx(function () use ($studentId, $student, $offeringId, $actorId) {
            // lock the offering first (fixed order: offering → registrations)
            $off = Database::row(
                'SELECT o.id, o.course_id, o.academic_year_id, o.semester_id, o.capacity, o.status,
                        c.department_id, c.year_level, c.status AS course_status, c.code AS course_code, c.title AS course_title,
                        s.registration_opens_at, s.registration_closes_at
                 FROM course_offerings o
                 JOIN courses c ON c.id = o.course_id
                 JOIN semesters s ON s.id = o.semester_id
                 WHERE o.id = ? FOR UPDATE',
                'i',
                [$offeringId]
            );
            if ($off === null) throw HttpError::notFound('Offering not found.');

            if ($off['status'] !== 'open') {
                throw HttpError::conflict('OFFERING_NOT_OPEN', 'Course registration is not open for this course.');
            }
            // window (spec §8)
            $now = date('Y-m-d H:i:s');
            if ($off['registration_opens_at'] === null || $off['registration_closes_at'] === null
                || $now < $off['registration_opens_at'] || $now > $off['registration_closes_at']) {
                throw HttpError::conflict('WINDOW_CLOSED', 'The registration window is closed.');
            }
            // department (spec §8)
            if ((int) $off['department_id'] !== (int) $student['department_id']) {
                throw HttpError::forbidden('This course is not offered to your department.', 'NOT_YOUR_DEPARTMENT');
            }
            $level = self::studentYearLevel($student['year']);
            if ($level === null || $off['year_level'] === null || (int) $off['year_level'] !== $level) {
                throw HttpError::forbidden('This course is not for your study year. Contact your HOD if your year is incorrect.', 'YEAR_LEVEL_MISMATCH');
            }
            $year = self::registrationYear();
            if (!$year || (int) $off['academic_year_id'] !== (int) $year['id'] || $off['course_status'] !== 'active') {
                throw HttpError::conflict('OFFERING_NOT_CURRENT', 'This course is not available for the current academic year.');
            }
            // placement for the offering's academic year (spec §8)
            $placement = Database::row(
                'SELECT id, section_id, batch_id FROM student_section_placements
                 WHERE student_id = ? AND academic_year_id = ? AND status = \'active\'',
                'ii',
                [$studentId, (int) $off['academic_year_id']]
            );
            if ($placement === null) {
                throw HttpError::conflict('NO_PLACEMENT',
                    'You have no active section placement for this academic year.');
            }
            // section targeting: rows in offering_sections restrict, none = whole department
            $targets = Database::rows(
                'SELECT section_id FROM offering_sections WHERE offering_id = ?',
                'i',
                [$offeringId]
            );
            if ($targets) {
                $allowed = array_map(fn($r) => (int) $r['section_id'], $targets);
                if (!in_array((int) $placement['section_id'], $allowed, true)) {
                    throw HttpError::forbidden('This course is not open to your section.', 'SECTION_NOT_ELIGIBLE');
                }
            }

            // duplicate / re-registration (rows are never deleted — spec §7)
            $existing = Database::row(
                'SELECT id, status FROM course_registrations WHERE offering_id = ? AND student_id = ? FOR UPDATE',
                'ii',
                [$offeringId, $studentId]
            );
            if ($existing && $existing['status'] === 'active') {
                throw HttpError::conflict('ALREADY_REGISTERED', 'You are already registered for this course.');
            }

            // capacity
            if ($off['capacity'] !== null) {
                $count = (int) Database::value(
                    "SELECT COUNT(*) FROM course_registrations WHERE offering_id = ? AND status = 'active'",
                    'i',
                    [$offeringId]
                );
                if ($count >= (int) $off['capacity']) {
                    throw HttpError::conflict('CAPACITY_FULL', 'This course section has reached its capacity.');
                }
            }

            // timetable conflicts with the student's other active registrations
            $clash = Database::value(
                "SELECT COUNT(*)
                 FROM course_registrations r
                 JOIN course_offerings o2 ON o2.id = r.offering_id AND r.offering_id <> ?
                 JOIN class_schedules c2 ON c2.offering_id = o2.id
                 JOIN class_schedules c1 ON c1.offering_id = ?
                 WHERE r.student_id = ? AND r.status = 'active'
                   AND c1.day_of_week = c2.day_of_week
                   AND c1.start_time < c2.end_time AND c1.end_time > c2.start_time
                   AND (c1.valid_from IS NULL OR c2.valid_from IS NULL
                        OR (c1.valid_from <= IFNULL(c2.valid_to, '9999-12-31')
                            AND IFNULL(c1.valid_to, '9999-12-31') >= c2.valid_from))",
                'iii',
                [$offeringId, $offeringId, $studentId]
            );
            if ((int) $clash > 0) {
                throw HttpError::conflict('TIMETABLE_CONFLICT',
                    'This course conflicts with your existing timetable.');
            }

            if ($existing) {
                Database::exec(
                    "UPDATE course_registrations SET status = 'active', changed_at = NOW(), changed_by = ? WHERE id = ?",
                    'ii',
                    [$actorId ?? $studentId, (int) $existing['id']]
                );
                $regId = (int) $existing['id'];
            } else {
                Database::exec(
                    "INSERT INTO course_registrations (offering_id, student_id, status, changed_by)
                     VALUES (?, ?, 'active', ?)",
                    'iii',
                    [$offeringId, $studentId, $actorId ?? $studentId]
                );
                $regId = Database::insertId();
            }

            return [
                'registration_id' => $regId,
                'offering_id' => $offeringId,
                'course' => $off['course_code'] . ' — ' . $off['course_title'],
                'status' => 'active',
            ];
        });
    }

    /** @throws HttpError */
    public static function drop(int $studentUserId, int $registrationId): array
    {
        $student = Database::row('SELECT id FROM students WHERE user_id = ?', 'i', [$studentUserId]);
        if ($student === null) throw HttpError::notFound('Student record not found.');
        $studentId = (int) $student['id'];

        return Database::tx(function () use ($studentId, $registrationId) {
            $reg = Database::row(
                "SELECT r.id, r.status, s.registration_opens_at, s.registration_closes_at
                 FROM course_registrations r
                 JOIN course_offerings o ON o.id = r.offering_id
                 JOIN semesters s ON s.id = o.semester_id
                 WHERE r.id = ? AND r.student_id = ? FOR UPDATE",
                'ii',
                [$registrationId, $studentId]
            );
            if ($reg === null) throw HttpError::notFound('Registration not found.');
            if ($reg['status'] !== 'active') {
                throw HttpError::conflict('NOT_ACTIVE', 'This registration is not active.');
            }
            $now = date('Y-m-d H:i:s');
            if ($reg['registration_opens_at'] === null || $reg['registration_closes_at'] === null
                || $now < $reg['registration_opens_at'] || $now > $reg['registration_closes_at']) {
                throw HttpError::conflict('WINDOW_CLOSED', 'The registration window is closed.');
            }
            Database::exec(
                "UPDATE course_registrations SET status = 'dropped', changed_at = NOW(), changed_by = ? WHERE id = ?",
                'ii',
                [$studentId, $registrationId]
            );
            return ['registration_id' => $registrationId, 'status' => 'dropped'];
        });
    }

    /** HOD/Admin add (including repeat courses) — no window, no approval. */
    public static function staffAdd(int $studentId, int $offeringId, int $actorId): array
    {
        return Database::tx(function () use ($studentId, $offeringId, $actorId) {
            $off = Database::row(
                'SELECT o.id, o.capacity FROM course_offerings o WHERE o.id = ? FOR UPDATE',
                'i',
                [$offeringId]
            );
            if ($off === null) throw HttpError::notFound('Offering not found.');

            $existing = Database::row(
                'SELECT id, status FROM course_registrations WHERE offering_id = ? AND student_id = ? FOR UPDATE',
                'ii',
                [$offeringId, $studentId]
            );
            if ($existing && $existing['status'] === 'active') {
                throw HttpError::conflict('ALREADY_REGISTERED', 'The student is already registered.');
            }
            if ($off['capacity'] !== null) {
                $count = (int) Database::value(
                    "SELECT COUNT(*) FROM course_registrations WHERE offering_id = ? AND status = 'active'",
                    'i',
                    [$offeringId]
                );
                if ($count >= (int) $off['capacity']) {
                    throw HttpError::conflict('CAPACITY_FULL', 'This course section has reached its capacity.');
                }
            }
            if ($existing) {
                Database::exec(
                    "UPDATE course_registrations SET status = 'active', changed_at = NOW(), changed_by = ? WHERE id = ?",
                    'ii',
                    [$actorId, (int) $existing['id']]
                );
                $id = (int) $existing['id'];
            } else {
                Database::exec(
                    "INSERT INTO course_registrations (offering_id, student_id, status, changed_by) VALUES (?, ?, 'active', ?)",
                    'iii',
                    [$offeringId, $studentId, $actorId]
                );
                $id = Database::insertId();
            }
            return ['registration_id' => $id, 'status' => 'active'];
        });
    }

    /** HOD/Admin remove — row kept as 'removed' (never deleted, spec §7). */
    public static function staffRemove(int $registrationId, int $actorId): array
    {
        $n = Database::exec(
            "UPDATE course_registrations SET status = 'removed', changed_at = NOW(), changed_by = ?
             WHERE id = ? AND status = 'active'",
            'ii',
            [$actorId, $registrationId]
        );
        if ($n === 0) throw HttpError::conflict('NOT_ACTIVE', 'Registration not found or not active.');
        return ['registration_id' => $registrationId, 'status' => 'removed'];
    }
}

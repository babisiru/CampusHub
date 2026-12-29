<?php
/**
 * Schedule conflict detection (spec §8 Scheduling).
 * Inside ONE transaction: lock room → instructor → section rows in a fixed
 * order, evaluate overlap predicates under the locks, then save.
 * Conflict checks are university-wide but never reveal other departments'
 * details — only "slot conflicts" is returned.
 */
final class ScheduleService
{
    /** Older installations can still schedule lectures before the migration runs. */
    public static function hasSessionType(): bool
    {
        static $available = null;
        if ($available === null) {
            $available = (bool) Database::value(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'class_schedules' AND column_name = 'session_type'",
                's', [App::config()['db']['name']]
            );
        }
        return $available;
    }

    /** Weekly class schedule payload. */
    public static function checkAndInsertClass(array $p, int $actorId): int
    {
        return self::withLockedSlots($p, function (array $p) use ($actorId): int {
            $conflicts = self::classConflicts($p, null);
            if ($conflicts) {
                throw new HttpError(409, 'SCHEDULE_CONFLICT',
                    'Schedule conflicts detected.', ['conflicts' => $conflicts]);
            }
            self::checkCapacity($p);
            if (!self::hasSessionType() && $p['session_type'] !== 'lecture') {
                throw HttpError::conflict('MIGRATION_REQUIRED', 'Run the timetable migration to save labs and tutorials.');
            }
            if (self::hasSessionType()) {
                Database::exec(
                    'INSERT INTO class_schedules
                     (offering_id, section_id, room_id, instructor_id, day_of_week, start_time, end_time, valid_from, valid_to, created_by, session_type)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    'iiiisssssis',
                    [$p['offering_id'], $p['section_id'], $p['room_id'], $p['instructor_id'], $p['day'],
                     $p['start_time'], $p['end_time'], $p['valid_from'], $p['valid_to'], $actorId, $p['session_type']]
                );
                return Database::insertId();
            }
            Database::exec(
                'INSERT INTO class_schedules
                    (offering_id, section_id, room_id, instructor_id, day_of_week, start_time, end_time, valid_from, valid_to, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiisssssi',
                [
                    $p['offering_id'], $p['section_id'], $p['room_id'],
                    $p['instructor_id'], $p['day'],
                    $p['start_time'], $p['end_time'],
                    $p['valid_from'], $p['valid_to'], $actorId,
                ]
            );
            return Database::insertId();
        });
    }

    public static function checkAndInsertExam(array $p, int $actorId): int
    {
        return self::withLockedSlots($p, function (array $p) use ($actorId): int {
            $conflicts = self::examConflicts($p, null);
            if ($conflicts) {
                throw new HttpError(409, 'SCHEDULE_CONFLICT',
                    'Exam schedule conflicts detected.', ['conflicts' => $conflicts]);
            }
            self::checkCapacity($p);
            Database::exec(
                'INSERT INTO examination_schedules
                    (offering_id, section_id, room_id, instructor_id, exam_date, start_time, end_time, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                'iiiisssi',
                [
                    $p['offering_id'], $p['section_id'], $p['room_id'],
                    $p['instructor_id'], $p['exam_date'],
                    $p['start_time'], $p['end_time'], $actorId,
                ]
            );
            return Database::insertId();
        });
    }

    /** Read-only conflict probe used by the "check conflicts" UI. */
    public static function probe(array $p): array
    {
        $isExam = !empty($p['exam_date']);
        return $isExam ? self::examConflicts($p, null) : self::classConflicts($p, null);
    }

    /**
     * Lock order: room → instructor → section (fixed, spec §8).
     * @template T @param callable(array):T $fn @return T
     */
    private static function withLockedSlots(array $p, callable $fn): mixed
    {
        return Database::tx(function () use ($p, $fn) {
            // fixed lock order — never deadlock with concurrent savers
            Database::row('SELECT id FROM rooms WHERE id = ? FOR UPDATE', 'i', [$p['room_id']]);
            if (!empty($p['instructor_id'])) {
                Database::row('SELECT id FROM users WHERE id = ? FOR UPDATE', 'i', [$p['instructor_id']]);
            }
            Database::row('SELECT id FROM sections WHERE id = ? FOR UPDATE', 'i', [$p['section_id']]);
            return $fn($p);
        });
    }

    /** @return array<int, array{type:string, message:string}> */
    private static function classConflicts(array $p, ?int $excludeId): array
    {
        $out = [];
        $day = $p['day'];
        $start = $p['start_time'];
        $end = $p['end_time'];
        $vf = $p['valid_from'];
        $vt = $p['valid_to'];
        $ex = $excludeId ?? -1;

        $rangeSql = '(c.valid_from <= ? AND c.valid_to >= ?)';
        $params = [$day, $end, $start, $vt, $vf, $ex];
        $types = 'sssssi';

        // room
        $rows = Database::rows(
            "SELECT c.id FROM class_schedules c
             WHERE c.room_id = ? AND c.day_of_week = ?
               AND c.start_time < ? AND c.end_time > ?
               AND $rangeSql AND c.id <> ?",
            'i' . $types,
            array_merge([$p['room_id']], $params)
        );
        if ($rows) $out[] = ['type' => 'room', 'message' => 'This room is already booked at that time.'];

        // instructor
        if (!empty($p['instructor_id'])) {
            $rows = Database::rows(
                "SELECT c.id FROM class_schedules c
                 WHERE c.instructor_id = ? AND c.day_of_week = ?
                   AND c.start_time < ? AND c.end_time > ?
                   AND $rangeSql AND c.id <> ?",
                'i' . $types,
                array_merge([$p['instructor_id']], $params)
            );
            if ($rows) $out[] = ['type' => 'instructor', 'message' => 'The instructor is already teaching at that time.'];
        }

        // section
        $rows = Database::rows(
            "SELECT c.id FROM class_schedules c
             WHERE c.section_id = ? AND c.day_of_week = ?
               AND c.start_time < ? AND c.end_time > ?
               AND $rangeSql AND c.id <> ?",
            'i' . $types,
            array_merge([$p['section_id']], $params)
        );
        if ($rows) $out[] = ['type' => 'section', 'message' => 'The section already has a class at that time.'];

        return $out;
    }

    /** @return array<int, array{type:string, message:string}> */
    private static function examConflicts(array $p, ?int $excludeId): array
    {
        $out = [];
        $ex = $excludeId ?? -1;
        $date = $p['exam_date'];
        $start = $p['start_time'];
        $end = $p['end_time'];

        $rows = Database::rows(
            'SELECT id FROM examination_schedules
             WHERE room_id = ? AND exam_date = ? AND start_time < ? AND end_time > ? AND id <> ?',
            'isssi',
            [$p['room_id'], $date, $end, $start, $ex]
        );
        if ($rows) $out[] = ['type' => 'room', 'message' => 'This room is already booked for an exam at that time.'];

        if (!empty($p['instructor_id'])) {
            $rows = Database::rows(
                'SELECT id FROM examination_schedules
                 WHERE instructor_id = ? AND exam_date = ? AND start_time < ? AND end_time > ? AND id <> ?',
                'isssi',
                [$p['instructor_id'], $date, $end, $start, $ex]
            );
            if ($rows) $out[] = ['type' => 'instructor', 'message' => 'The instructor is already assigned to an exam at that time.'];
            // instructor also cannot invigilate an exam while teaching a class that slot
            $rows = Database::rows(
                'SELECT id FROM class_schedules WHERE instructor_id = ? AND day_of_week = DAYNAME(?) AND start_time < ? AND end_time > ?',
                'isss',
                [$p['instructor_id'], $date, $end, $start]
            );
            if ($rows) $out[] = ['type' => 'instructor', 'message' => 'The instructor has a class at that time.'];
        }

        $rows = Database::rows(
            'SELECT id FROM examination_schedules
             WHERE section_id = ? AND exam_date = ? AND start_time < ? AND end_time > ? AND id <> ?',
            'isssi',
            [$p['section_id'], $date, $end, $start, $ex]
        );
        if ($rows) $out[] = ['type' => 'section', 'message' => 'The section already has an exam at that time.'];

        return $out;
    }

    /** Room capacity vs section size (spec §8). */
    private static function checkCapacity(array $p): void
    {
        $roomCap = (int) Database::value('SELECT capacity FROM rooms WHERE id = ?', 'i', [$p['room_id']]);
        $size = (int) Database::value(
            "SELECT COUNT(*) FROM student_section_placements
             WHERE section_id = ? AND status = 'active'",
            'i',
            [$p['section_id']]
        );
        if ($roomCap > 0 && $size > $roomCap) {
            throw new HttpError(409, 'ROOM_CAPACITY_EXCEEDED',
                'The section has more students than the room capacity.',
                ['conflicts' => [['type' => 'capacity',
                    'message' => "Section size ($size) exceeds room capacity ($roomCap)."]]]);
        }
    }

    /** Validate + normalise schedule payload coming from a request. */
    public static function classPayload(Request $req): array
    {
        $v = Validator::make()->input($req->body());
        $v->required('offering_id')->required('section_id')->required('room_id')
          ->required('day')->oneOf('day', ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'])
          ->required('start_time')->required('end_time');
        $v->check();

        $sessionType = $req->str('session_type', 'lecture');
        if (!in_array($sessionType, ['lecture', 'lab', 'tutorial'], true)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Select Lecture, Lab or Tutorial.');
        }

        $start = $req->str('start_time');
        $end = $req->str('end_time');
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $start) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $end)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Times must be in HH:MM format.',
                ['start_time' => 'Invalid time.', 'end_time' => 'Invalid time.']);
        }
        $start = substr($start . ':00', 0, 5) . ':00';
        $end = substr($end . ':00', 0, 5) . ':00';
        if ($end <= $start) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End time must be after start time.',
                ['end_time' => 'End time must be after start time.']);
        }

        $offeringId = (int) $req->input('offering_id');
        $sem = Database::row(
            'SELECT s.starts_on, s.ends_on FROM course_offerings o JOIN semesters s ON s.id = o.semester_id WHERE o.id = ?',
            'i',
            [$offeringId]
        );
        if ($sem === null) throw HttpError::notFound('Offering not found.');

        $validFrom = $req->str('valid_from') ?: $sem['starts_on'];
        $validTo = $req->str('valid_to') ?: $sem['ends_on'];

        return [
            'offering_id' => $offeringId,
            'section_id' => (int) $req->input('section_id'),
            'room_id' => (int) $req->input('room_id'),
            'instructor_id' => $req->int('instructor_id'),
            'day' => $req->str('day'),
            'session_type' => $sessionType,
            'start_time' => $start,
            'end_time' => $end,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
        ];
    }

    public static function examPayload(Request $req): array
    {
        $v = Validator::make()->input($req->body());
        $v->required('offering_id')->required('section_id')->required('room_id')
          ->required('exam_date')->required('start_time')->required('end_time');
        $v->check();

        $start = $req->str('start_time');
        $end = $req->str('end_time');
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $start) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $end)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Times must be in HH:MM format.');
        }
        $start = substr($start . ':00', 0, 5) . ':00';
        $end = substr($end . ':00', 0, 5) . ':00';
        if ($end <= $start) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End time must be after start time.');
        }
        if (strtotime($req->str('exam_date')) === false) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Exam date is invalid.');
        }

        return [
            'offering_id' => (int) $req->input('offering_id'),
            'section_id' => (int) $req->input('section_id'),
            'room_id' => (int) $req->input('room_id'),
            'instructor_id' => $req->int('instructor_id'),
            'exam_date' => $req->str('exam_date'),
            'start_time' => $start,
            'end_time' => $end,
        ];
    }
}

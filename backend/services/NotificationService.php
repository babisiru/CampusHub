<?php
/**
 * In-app notifications (spec §9): new assignments, materials, announcements,
 * schedule changes, review feedback and ticket replies. No email/SMS — in-app only.
 */
final class NotificationService
{
    /** Insert one notification. */
    public static function to(int $userId, string $type, string $title, ?string $body = null, ?string $link = null): void
    {
        if ($userId <= 0) return;
        Database::exec(
            'INSERT INTO notifications (user_id, type, title, body, link) VALUES (?, ?, ?, ?, ?)',
            'issss',
            [$userId, $type, $title, $body, $link]
        );
    }

    /**
     * Insert the same notification for many users (deduplicated), inside one transaction.
     * @param int[] $userIds
     */
    public static function many(array $userIds, string $type, string $title, ?string $body = null, ?string $link = null): void
    {
        $actor = Auth::id();
        $ids = array_values(array_filter(
            array_unique(array_map('intval', $userIds)),
            static fn(int $uid): bool => $uid > 0 && ($actor === null || $uid !== $actor)
        ));
        if (!$ids) return;
        Database::tx(function () use ($ids, $type, $title, $body, $link) {
            foreach ($ids as $uid) {
                Database::exec(
                    'INSERT INTO notifications (user_id, type, title, body, link) VALUES (?, ?, ?, ?, ?)',
                    'issss',
                    [$uid, $type, $title, $body, $link]
                );
            }
        });
    }

    /** User ids of students with an ACTIVE registration on an offering. */
    public static function offeringStudents(int $offeringId): array
    {
        $rows = Database::rows(
            "SELECT u.id FROM course_registrations r
             JOIN students s ON s.id = r.student_id
             JOIN users u ON u.id = s.user_id
             WHERE r.offering_id = ? AND r.status = 'active' AND u.status = 'active'",
            'i',
            [$offeringId]
        );
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** User ids of the instructors assigned to an offering. */
    public static function offeringInstructors(int $offeringId): array
    {
        $rows = Database::rows(
            'SELECT user_id FROM instructor_course_assignments WHERE offering_id = ?',
            'i',
            [$offeringId]
        );
        return array_map(static fn(array $r): int => (int) $r['user_id'], $rows);
    }

    /** User ids of students with an ACTIVE placement in a section. */
    public static function sectionStudents(int $sectionId): array
    {
        $rows = Database::rows(
            "SELECT u.id FROM student_section_placements p
             JOIN students s ON s.id = p.student_id
             JOIN users u ON u.id = s.user_id
             WHERE p.section_id = ? AND p.status = 'active' AND u.status = 'active'",
            'i',
            [$sectionId]
        );
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** User ids of everyone in a department (students, instructors, HOD) — active accounts. */
    public static function deptUsers(int $deptId): array
    {
        $rows = Database::rows(
            "SELECT u.id FROM users u
             LEFT JOIN students s ON s.user_id = u.id
             LEFT JOIN instructors i ON i.user_id = u.id
             WHERE u.status = 'active' AND u.role <> 'admin'
               AND (s.department_id = ? OR i.department_id = ?)",
            'ii',
            [$deptId, $deptId]
        );
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** Send announcement links to the recipient's own portal. */
    public static function announcementsTo(array $userIds, string $title): void
    {
        $groups = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $userIds))), 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $rows = Database::rows(
                "SELECT u.id, CASE WHEN u.role = 'instructor' AND EXISTS (
                    SELECT 1 FROM hod_assignments h WHERE h.user_id = u.id AND h.ended_at IS NULL
                ) THEN 'hod' ELSE u.role END AS portal
                 FROM users u WHERE u.status = 'active' AND u.id IN ($marks)",
                str_repeat('i', count($ids)), $ids
            );
            foreach ($rows as $row) {
                if (in_array($row['portal'], ['student','instructor','hod','admin'], true)) {
                    $groups[$row['portal']][] = (int)$row['id'];
                }
            }
        }
        foreach ($groups as $portal => $ids) {
            self::many($ids, 'announcement', $title, null, '/' . $portal . '/announcements.html');
        }
    }

    /** Every active non-admin user (university-wide announcements/events). */
    public static function allUsers(): array
    {
        $rows = Database::rows("SELECT id FROM users WHERE status = 'active' AND role <> 'admin'");
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** User ids of the ACTIVE members of a club (spec §9 club announcements). */
    public static function clubMembers(int $clubId): array
    {
        $rows = Database::rows(
            "SELECT u.id FROM club_memberships m
             JOIN users u ON u.id = m.user_id
             WHERE m.club_id = ? AND m.status = 'active' AND u.status = 'active'",
            'i',
            [$clubId]
        );
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** All administrator user ids (system ticket handlers). */
    public static function admins(): array
    {
        $rows = Database::rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active'");
        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /** The department HOD's user id (0 if none). */
    public static function deptHod(int $deptId): int
    {
        $v = Database::value(
            'SELECT user_id FROM hod_assignments WHERE department_id = ? AND ended_at IS NULL LIMIT 1',
            'i',
            [$deptId]
        );
        return $v !== null ? (int) $v : 0;
    }

    public static function unreadCount(int $userId): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
            'i',
            [$userId]
        );
    }
}

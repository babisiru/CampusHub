<?php
/**
 * Clubs (spec §9): discovery, membership, management scope.
 * A club manager is a CLUB MEMBERSHIP ROLE, never a system role (spec §9).
 */
final class ClubService
{
    /** Load a club or 404. */
    public static function find(int $clubId): array
    {
        $club = Database::row(
            'SELECT c.*, d.name AS department_name
             FROM clubs c LEFT JOIN departments d ON d.id = c.department_id
             WHERE c.id = ?',
            'i',
            [$clubId]
        );
        if ($club === null) throw HttpError::notFound('Club not found.');
        return $club;
    }

    /**
     * Who may manage this club: Administrator, the department HOD, or a club
     * manager (membership role = manager, status active).
     */
    public static function canManage(array $club, array $user, string $role): bool
    {
        if ($role === 'admin') return true;
        if ($role === 'hod' && (int) $club['department_id'] === (int) ($user['hod_department_id'] ?? 0)) {
            return true;
        }
        return self::isManager((int) $club['id'], (int) $user['id']);
    }

    public static function isManager(int $clubId, int $userId): bool
    {
        return Database::value(
            "SELECT id FROM club_memberships WHERE club_id = ? AND user_id = ? AND role = 'manager' AND status = 'active'",
            'ii',
            [$clubId, $userId]
        ) !== null;
    }

    /** Current membership row for a user (any status), or null. */
    public static function membership(int $clubId, int $userId): ?array
    {
        return Database::row(
            'SELECT * FROM club_memberships WHERE club_id = ? AND user_id = ?',
            'ii',
            [$clubId, $userId]
        );
    }

    /** Member count with a given status. */
    public static function memberCount(int $clubId, string $status = 'active'): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM club_memberships WHERE club_id = ? AND status = ?',
            'is',
            [$clubId, $status]
        );
    }

    /**
     * Discoverable clubs for a viewer: active clubs. Students additionally get
     * their own membership status; staff see the clubs of their department.
     * @return array{sql:string,types:string,params:array}
     */
    public static function visibleWhere(array $user, string $role): array
    {
        if ($role === 'admin') return ['1 = 1', '', []];
        $dept = 0;
        if ($role === 'hod') $dept = (int) ($user['hod_department_id'] ?? 0);
        elseif ($role === 'instructor') {
            $dept = (int) Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]);
        } elseif ($role === 'student') {
            $dept = (int) Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        }
        // university-wide clubs (department_id NULL) + own department's clubs
        return [
            '(c.department_id IS NULL OR c.department_id = ?)',
            'i',
            [$dept],
        ];
    }

    /**
     * Ensure a club announcement may be published by this actor.
     * Only a club manager (membership role) may announce to their club.
     */
    public static function assertClubPublisher(int $clubId, array $actor, string $role): array
    {
        $club = self::find($clubId);
        if (!self::canManage($club, $actor, $role)) {
            throw HttpError::forbidden('Only a club manager can publish club announcements.');
        }
        return $club;
    }
}

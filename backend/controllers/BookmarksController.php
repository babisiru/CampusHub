<?php
/**
 * Bookmarks (spec §9): students and instructors save, organize, open and remove
 * materials, announcements, events, projects and discussions.
 * A bookmark never grants access — every save re-checks visibility.
 */
final class BookmarksController
{
    private const TYPES = ['material', 'announcement', 'event', 'project', 'discussion'];

    /** Can this user open the bookmarked entity? */
    public static function canAccess(string $type, int $id, array $user, string $role): bool
    {
        switch ($type) {
            case 'material': {
                $m = Database::row(
                    'SELECT m.id, m.offering_id, c.department_id FROM learning_materials m
                     JOIN course_offerings o ON o.id = m.offering_id JOIN courses c ON c.id = o.course_id
                     WHERE m.id = ? AND m.is_active = 1',
                    'i',
                    [$id]
                );
                if ($m === null) return false;
                if ($role === 'admin') return true;
                if ($role === 'hod') return (int) $m['department_id'] === (int) ($user['hod_department_id'] ?? 0);
                if ($role === 'instructor') {
                    return Database::value(
                        'SELECT id FROM instructor_course_assignments WHERE offering_id = ? AND user_id = ?',
                        'ii',
                        [(int) $m['offering_id'], (int) $user['id']]
                    ) !== null;
                }
                return Database::value(
                    "SELECT id FROM course_registrations r JOIN students s ON s.id = r.student_id
                     WHERE r.offering_id = ? AND s.user_id = ? AND r.status = 'active'",
                    'ii',
                    [(int) $m['offering_id'], (int) $user['id']]
                ) !== null;
            }
            case 'announcement': {
                $a = Database::row('SELECT * FROM announcements WHERE id = ? AND status = "published"', 'i', [$id]);
                if ($a === null) return false;
                [$where, $types, $params] = AnnouncementService::visibleWhere($user, $role);
                return Database::value("SELECT id FROM announcements WHERE id = ? AND $where", 'i' . $types, [$id, ...$params]) !== null;
            }
            case 'event': {
                $e = Database::row('SELECT * FROM events WHERE id = ?', 'i', [$id]);
                if ($e === null || $e['status'] !== 'published') return false;
                if ($role === 'admin') return true;
                if ($e['audience'] === 'public') return true;
                if ($e['audience'] === 'university') return true;
                // department audience: own department only
                if ($e['department_id'] === null) return true;
                if ($role === 'hod') return (int) $e['department_id'] === (int) ($user['hod_department_id'] ?? 0);
                $own = $role === 'instructor'
                    ? Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']])
                    : Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
                return (int) $e['department_id'] === (int) $own;
            }
            case 'project': {
                $p = Database::row('SELECT * FROM student_projects WHERE id = ?', 'i', [$id]);
                return $p !== null && ShowcaseController::canView($p, $user, $role);
            }
            case 'discussion': {
                $d = Database::row('SELECT * FROM discussions WHERE id = ?', 'i', [$id]);
                return $d !== null && DiscussionsController::canSee($d, $user, $role);
            }
            default:
                return false;
        }
    }

    /** Resolve a display label for a bookmarked entity. */
    private static function label(string $type, int $id): ?string
    {
        switch ($type) {
            case 'material':
                return Database::value('SELECT title FROM learning_materials WHERE id = ?', 'i', [$id]);
            case 'announcement':
                return Database::value('SELECT title FROM announcements WHERE id = ?', 'i', [$id]);
            case 'event':
                return Database::value('SELECT title FROM events WHERE id = ?', 'i', [$id]);
            case 'project':
                return Database::value('SELECT title FROM student_projects WHERE id = ?', 'i', [$id]);
            case 'discussion':
                return Database::value('SELECT title FROM discussions WHERE id = ?', 'i', [$id]);
            default:
                return null;
        }
    }

    private static function link(string $type): string
    {
        return match ($type) {
            'material' => '/materials.html',
            'announcement' => '/announcements.html',
            'event' => '/events.html',
            'project' => '/showcase.html',
            'discussion' => '/discussions.html',
            default => '/dashboard.html',
        };
    }

    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $rows = Database::rows(
            'SELECT * FROM bookmarks WHERE user_id = ? ORDER BY created_at DESC',
            'i',
            [(int) $user['id']]
        );
        $items = [];
        foreach ($rows as $b) {
            $label = self::label($b['entity_type'], (int) $b['entity_id']);
            // drop bookmarks whose entity is gone or no longer visible
            if ($label === null || !self::canAccess($b['entity_type'], (int) $b['entity_id'], $user, $role)) {
                continue;
            }
            $items[] = [
                'id' => (int) $b['id'],
                'entity_type' => $b['entity_type'],
                'entity_id' => (int) $b['entity_id'],
                'title' => $label,
                'created_at' => $b['created_at'],
            ];
        }
        Response::json(['bookmarks' => $items]);
    }

    public function create(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $type = $req->str('entity_type');
        if (!in_array($type, self::TYPES, true)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'Unknown entity_type.', ['entity_type' => 'Invalid type.']);
        }
        $id = $req->int('entity_id');
        if ($id === null) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'entity_id is required.', ['entity_id' => 'Required.']);
        }
        // a bookmark never grants access (spec §9)
        if (!self::canAccess($type, (int) $id, $user, $role)) {
            throw HttpError::forbidden('You do not have access to that item.');
        }
        $dup = Database::value(
            'SELECT id FROM bookmarks WHERE user_id = ? AND entity_type = ? AND entity_id = ?',
            'isi',
            [(int) $user['id'], $type, (int) $id]
        );
        if ($dup !== null) {
            throw HttpError::conflict('DUPLICATE', 'Already bookmarked.');
        }
        Database::exec(
            'INSERT INTO bookmarks (user_id, entity_type, entity_id) VALUES (?, ?, ?)',
            'isi',
            [(int) $user['id'], $type, (int) $id]
        );
        Audit::log('bookmark.create', 'bookmarks', Database::insertId(), ['entity_type' => $type, 'entity_id' => (int) $id]);
        Response::json(['ok' => true], 201);
    }

    public function delete(Request $req): void
    {
        $user = Auth::requireUser();
        $id = (int) $req->param('id');
        $bm = Database::row('SELECT * FROM bookmarks WHERE id = ?', 'i', [$id]);
        if ($bm === null) throw HttpError::notFound('Bookmark not found.');
        if ((int) $bm['user_id'] !== (int) $user['id']) throw HttpError::forbidden('This is not your bookmark.');
        Database::exec('DELETE FROM bookmarks WHERE id = ?', 'i', [$id]);
        Audit::log('bookmark.delete', 'bookmarks', $id, []);
        Response::json(['ok' => true]);
    }
}

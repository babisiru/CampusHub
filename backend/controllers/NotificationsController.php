<?php
/**
 * In-app notifications (spec §9): list, unread count, mark read.
 */
final class NotificationsController
{
    /** Resolve legacy links into the signed-in user's portal, including old notifications. */
    private function portalLink(?string $link, string $type, string $role): ?string
    {
        if (!in_array($role, ['admin','hod','instructor','student'], true)) return null;
        $path = parse_url($link ?? '', PHP_URL_PATH) ?: '';
        $page = basename($path);
        if ($page === 'timetable.html' && $role === 'hod') $page = 'schedules.html';
        if ($type === 'exam' && $role === 'student') $page = 'exams.html';
        if ($type === 'exam' && $role === 'hod') $page = 'schedules.html';
        if ($type === 'approval' && in_array($role, ['admin','hod'], true)) $page = 'approvals.html';
        if (!preg_match('/^[a-z-]+\.html$/', $page) ||
            !is_file(dirname(__DIR__, 2) . '/' . $role . '/' . $page)) {
            $page = 'dashboard.html';
        }
        return '/' . $role . '/' . $page;
    }

    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $unreadOnly = $req->queryStr('unread') === '1' || $req->queryStr('unread') === 'true';
        $limit = min(100, max(1, $req->queryInt('limit', 30) ?? 30));

        $where = 'user_id = ?';
        $types = 'i';
        $params = [(int) $user['id']];
        if ($unreadOnly) { $where .= ' AND is_read = 0'; }

        $rows = Database::rows(
            "SELECT id, type, title, body, link, is_read, created_at
             FROM notifications WHERE $where
             ORDER BY created_at DESC, id DESC LIMIT $limit",
            $types,
            $params
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['is_read'] = (bool) $r['is_read'];
            $r['link'] = $this->portalLink($r['link'], $r['type'], (string)Auth::role());
        }
        Response::json([
            'items' => $rows,
            'unread_count' => NotificationService::unreadCount((int) $user['id']),
        ]);
    }

    public function unreadCount(Request $req): void
    {
        $user = Auth::requireUser();
        Response::json(['count' => NotificationService::unreadCount((int) $user['id'])]);
    }

    public function markRead(Request $req): void
    {
        $user = Auth::requireUser();
        $id = (int) $req->param('id');
        $owned = Database::value(
            'SELECT id FROM notifications WHERE id = ? AND user_id = ?',
            'ii',
            [$id, (int) $user['id']]
        );
        if ($owned === null) throw HttpError::notFound('Notification not found.');
        Database::exec('UPDATE notifications SET is_read = 1 WHERE id = ?', 'i', [$id]);
        Response::json(['read' => true, 'unread_count' => NotificationService::unreadCount((int) $user['id'])]);
    }

    public function markAllRead(Request $req): void
    {
        $user = Auth::requireUser();
        Database::exec(
            'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
            'i',
            [(int) $user['id']]
        );
        Response::json(['read' => true, 'unread_count' => 0]);
    }
}

<?php
/**
 * Support (spec §11): categories, tickets, attachments and replies.
 * Statuses: open, in_progress, waiting, resolved, closed.
 * HODs handle department tickets; the Administrator handles system tickets and categories.
 */
final class SupportController
{
    private const STATUSES = ['open', 'in_progress', 'waiting', 'resolved', 'closed'];

    /** The department this user's tickets belong to (null for admin/system). */
    private function requesterDept(array $user): ?int
    {
        $role = Auth::role();
        if ($role === 'student') {
            $d = Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
            return $d !== null ? (int) $d : null;
        }
        if ($role === 'instructor' || $role === 'hod') {
            $d = Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]);
            return $d !== null ? (int) $d : null;
        }
        return null; // admin → system scope
    }

    /** Can this user see the ticket (participant or handler)? */
    private function canView(array $ticket, array $user): bool
    {
        if ((int) $ticket['requester_id'] === (int) $user['id']) return true;
        $role = Auth::role();
        if ($role === 'admin') return true; // administrators handle system tickets and oversee support
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            return $ticket['department_id'] !== null && (int) $ticket['department_id'] === $dept;
        }
        // instructors/students: only if they wrote a message (participant)
        $msg = Database::value(
            'SELECT id FROM support_ticket_messages WHERE ticket_id = ? AND author_id = ? LIMIT 1',
            'ii',
            [(int) $ticket['id'], (int) $user['id']]
        );
        return $msg !== null;
    }

    /** Can this user change status / act as handler? */
    private function canHandle(array $ticket): bool
    {
        $role = Auth::role();
        if ($role === 'admin') return true;
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            return $ticket['department_id'] !== null && (int) $ticket['department_id'] === $dept;
        }
        return false;
    }

    /** Notify the other side of the conversation. */
    private function notifySide(array $ticket, string $title, string $body, int $authorId): void
    {
        $requesterId = (int) $ticket['requester_id'];
        if ($authorId === $requesterId) {
            // author is requester → tell handlers
            if ($ticket['department_id'] !== null) {
                $hod = NotificationService::deptHod((int) $ticket['department_id']);
                if ($hod && $hod !== $authorId) NotificationService::to($hod, 'ticket', $title, $body, '/support.html');
            } else {
                foreach (NotificationService::admins() as $aid) {
                    if ($aid !== $authorId) NotificationService::to($aid, 'ticket', $title, $body, '/support.html');
                }
            }
        } else {
            // author is handler → tell requester
            if ($requesterId > 0 && $requesterId !== $authorId) {
                NotificationService::to($requesterId, 'ticket', $title, $body, '/support.html');
            }
        }
    }

    /* ---------------- categories ---------------- */

    public function categories(Request $req): void
    {
        $user = Auth::requireUser();
        $hasDept = $this->requesterDept($user) !== null;
        $sql = $hasDept
            ? 'SELECT id, name, audience FROM support_categories WHERE is_active = 1 ORDER BY audience, name'
            : "SELECT id, name, audience FROM support_categories WHERE is_active = 1 AND audience = 'system' ORDER BY name";
        $rows = Database::rows($sql);
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function adminCategoriesIndex(Request $req): void
    {
        $rows = Database::rows('SELECT id, name, audience, is_active FROM support_categories ORDER BY audience, name');
        foreach ($rows as &$r) { $r['id'] = (int) $r['id']; $r['is_active'] = (bool) $r['is_active']; }
        Response::json(['items' => $rows]);
    }

    public function adminCategoriesCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('name')->string('name', 2, 80, 'Name')
          ->required('audience')->oneOf('audience', ['department', 'system']);
        $v->check();
        try {
            Database::exec(
                'INSERT INTO support_categories (name, audience, is_active) VALUES (?, ?, 1)',
                'ss',
                [trim($req->str('name')), $req->str('audience')]
            );
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_supcat_name')) {
                throw HttpError::conflict('DUPLICATE', 'That category already exists.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('support_category.create', 'support_categories', $id, ['audience' => $req->str('audience')]);
        Response::json(['id' => $id], 201);
    }

    public function adminCategoriesUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        if (Database::value('SELECT id FROM support_categories WHERE id = ?', 'i', [$id]) === null) {
            throw HttpError::notFound('Category not found.');
        }
        $v = Validator::make()->input($req->body());
        $v->oneOf('is_active', [0, 1, true, false, '0', '1'])->string('name', 2, 80, 'Name');
        $v->check();
        $name = $req->input('name') !== null ? trim($req->str('name')) : null;
        $active = $req->input('is_active');
        if ($name !== null) {
            try {
                Database::exec('UPDATE support_categories SET name = ? WHERE id = ?', 'si', [$name, $id]);
            } catch (mysqli_sql_exception $e) {
                if (str_contains($e->getMessage(), 'uq_supcat_name')) {
                    throw HttpError::conflict('DUPLICATE', 'That category already exists.');
                }
                throw $e;
            }
        }
        if ($active !== null) {
            Database::exec('UPDATE support_categories SET is_active = ? WHERE id = ?', 'ii', [$active ? 1 : 0, $id]);
        }
        Audit::log('support_category.update', 'support_categories', $id, []);
        Response::json(['updated' => true]);
    }

    /* ---------------- tickets: requester side ---------------- */

    public function mine(Request $req): void
    {
        $user = Auth::requireUser();
        $rows = Database::rows(
            "SELECT t.id, t.subject, t.status, t.created_at, t.updated_at, t.department_id,
                    c.name AS category_name, c.audience AS category_audience,
                    (SELECT COUNT(*) FROM support_ticket_messages m WHERE m.ticket_id = t.id) AS messages,
                    (SELECT m.created_at FROM support_ticket_messages m WHERE m.ticket_id = t.id
                      ORDER BY m.id DESC LIMIT 1) AS last_message_at
             FROM support_tickets t
             LEFT JOIN support_categories c ON c.id = t.category_id
             WHERE t.requester_id = ?
             ORDER BY t.updated_at DESC",
            'i',
            [(int) $user['id']]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function create(Request $req): void
    {
        $user = Auth::requireUser();
        $v = Validator::make()->input($req->body());
        $v->required('subject')->string('subject', 3, 200, 'Subject')
          ->required('body')->string('body', 3, 8000, 'Message')
          ->required('category_id');
        $v->check();

        $catId = $req->int('category_id');
        $cat = Database::row('SELECT id, name, audience, is_active FROM support_categories WHERE id = ?', 'i', [$catId]);
        if ($cat === null || !$cat['is_active']) throw HttpError::notFound('Category not found.');

        $dept = null;
        if ($cat['audience'] === 'department') {
            $dept = $this->requesterDept($user);
            if ($dept === null) {
                throw HttpError::unprocessable('VALIDATION_FAILED',
                    'Department categories are not available for your account.', ['category_id' => 'Choose a system category.']);
            }
        }

        // optional attachment (same file rules as everything else)
        $stored = null;
        $file = $req->file('file');
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $stored = Files::storeUpload($file, 'support');
        }

        $ticketId = Database::tx(function () use ($req, $user, $cat, $dept, $stored) {
            Database::exec(
                'INSERT INTO support_tickets (requester_id, category_id, subject, body, status, department_id)
                 VALUES (?, ?, ?, ?, \'open\', ?)',
                'iissi',
                [(int) $user['id'], (int) $cat['id'], trim($req->str('subject')), trim($req->str('body')), $dept]
            );
            $tid = Database::insertId();
            Database::exec(
                'INSERT INTO support_ticket_messages (ticket_id, author_id, body) VALUES (?, ?, ?)',
                'iis',
                [$tid, (int) $user['id'], trim($req->str('body'))]
            );
            if ($stored) {
                Database::exec(
                    'INSERT INTO support_attachments (ticket_id, message_id, original_filename, stored_path, mime, size_bytes, uploaded_by)
                     VALUES (?, NULL, ?, ?, ?, ?, ?)',
                    'isssii',
                    [$tid, $stored['original'], $stored['path'], $stored['mime'], $stored['size'], (int) $user['id']]
                );
            }
            return $tid;
        });

        // notify handlers
        $title = 'New support ticket: ' . trim($req->str('subject'));
        if ($dept !== null) {
            $hod = NotificationService::deptHod($dept);
            if ($hod) NotificationService::to($hod, 'ticket', $title, $cat['name'], '/support.html');
        } else {
            foreach (NotificationService::admins() as $aid) {
                if ($aid !== (int) $user['id']) NotificationService::to($aid, 'ticket', $title, $cat['name'], '/support.html');
            }
        }

        Audit::log('support_ticket.create', 'support_tickets', $ticketId, ['category' => $cat['name'], 'department_id' => $dept]);
        Response::json(['id' => $ticketId], 201);
    }

    /* ---------------- tickets: shared ---------------- */

    public function show(Request $req): void
    {
        $user = Auth::requireUser();
        $ticket = $this->loadTicket((int) $req->param('id'));
        if (!$this->canView($ticket, $user)) throw HttpError::forbidden();

        $messages = Database::rows(
            'SELECT m.id, m.author_id, m.body, m.created_at, u.full_name AS author_name, u.role AS author_role
             FROM support_ticket_messages m
             LEFT JOIN users u ON u.id = m.author_id
             WHERE m.ticket_id = ? ORDER BY m.id',
            'i',
            [(int) $ticket['id']]
        );
        $attachments = Database::rows(
            'SELECT id, original_filename, size_bytes, message_id, mime FROM support_attachments WHERE ticket_id = ?',
            'i',
            [(int) $ticket['id']]
        );
        foreach ($messages as &$m) { $m['id'] = (int) $m['id']; $m['author_id'] = $m['author_id'] !== null ? (int) $m['author_id'] : null; }
        foreach ($attachments as &$a) {
            $a['id'] = (int) $a['id'];
            $a['download_url'] = '/api/files/support/' . $a['id'];
        }

        $cat = $ticket['category_id']
            ? Database::row('SELECT name, audience FROM support_categories WHERE id = ?', 'i', [(int) $ticket['category_id']])
            : null;
        $requester = $ticket['requester_id']
            ? Database::row('SELECT login_id, full_name, role FROM users WHERE id = ?', 'i', [(int) $ticket['requester_id']])
            : null;
        $assignee = $ticket['assigned_to']
            ? Database::row('SELECT login_id, full_name FROM users WHERE id = ?', 'i', [(int) $ticket['assigned_to']])
            : null;

        Response::json([
            'ticket' => [
                'id' => (int) $ticket['id'],
                'subject' => $ticket['subject'],
                'status' => $ticket['status'],
                'created_at' => $ticket['created_at'],
                'updated_at' => $ticket['updated_at'],
                'closed_at' => $ticket['closed_at'],
                'department_id' => $ticket['department_id'] !== null ? (int) $ticket['department_id'] : null,
                'category_name' => $cat['name'] ?? null,
                'category_audience' => $cat['audience'] ?? null,
                'requester' => $requester,
                'assignee' => $assignee,
            ],
            'messages' => $messages,
            'attachments' => $attachments,
            'can_handle' => $this->canHandle($ticket),
        ]);
    }

    public function reply(Request $req): void
    {
        $user = Auth::requireUser();
        $ticket = $this->loadTicket((int) $req->param('id'));
        if (!$this->canView($ticket, $user)) throw HttpError::forbidden();
        if (in_array($ticket['status'], ['closed'], true)) {
            throw HttpError::conflict('TICKET_CLOSED', 'This ticket is closed.');
        }

        $v = Validator::make()->input($req->body());
        $v->required('body')->string('body', 1, 8000, 'Message');
        $v->check();

        $stored = null;
        $file = $req->file('file');
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $stored = Files::storeUpload($file, 'support');
        }

        $messageId = Database::tx(function () use ($req, $ticket, $user, $stored) {
            Database::exec(
                'INSERT INTO support_ticket_messages (ticket_id, author_id, body) VALUES (?, ?, ?)',
                'iis',
                [(int) $ticket['id'], (int) $user['id'], trim($req->str('body'))]
            );
            $mid = Database::insertId();
            if ($stored) {
                Database::exec(
                    'INSERT INTO support_attachments (ticket_id, message_id, original_filename, stored_path, mime, size_bytes, uploaded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    'iisssii',
                    [(int) $ticket['id'], $mid, $stored['original'], $stored['path'], $stored['mime'], $stored['size'], (int) $user['id']]
                );
            }
            Database::exec('UPDATE support_tickets SET updated_at = NOW() WHERE id = ?', 'i', [(int) $ticket['id']]);
            return $mid;
        });

        $this->notifySide(
            $ticket,
            'Support reply: ' . $ticket['subject'],
            mb_substr(trim($req->str('body')), 0, 160),
            (int) $user['id']
        );
        Audit::log('support_ticket.reply', 'support_tickets', (int) $ticket['id'], []);
        Response::json(['id' => $messageId], 201);
    }

    public function updateStatus(Request $req): void
    {
        $user = Auth::requireUser();
        $ticket = $this->loadTicket((int) $req->param('id'));
        if (!$this->canHandle($ticket)) throw HttpError::forbidden('Only support handlers can change ticket status.');

        $v = Validator::make()->input($req->body());
        $v->required('status')->oneOf('status', self::STATUSES);
        $v->check();
        $status = $req->str('status');

        $closedAt = in_array($status, ['resolved', 'closed'], true) ? date('Y-m-d H:i:s') : null;
        if (in_array($status, ['resolved', 'closed'], true) && in_array($ticket['status'], ['resolved', 'closed'], true)) {
            $closedAt = $ticket['closed_at'] ?? date('Y-m-d H:i:s');
        }
        Database::exec(
            'UPDATE support_tickets SET status = ?, closed_at = ?, updated_at = NOW() WHERE id = ?',
            'ssi',
            [$status, $closedAt, (int) $ticket['id']]
        );

        if ((int) $ticket['requester_id'] > 0 && (int) $ticket['requester_id'] !== (int) $user['id']) {
            NotificationService::to(
                (int) $ticket['requester_id'],
                'ticket',
                'Ticket ' . $status . ': ' . $ticket['subject'],
                'Your support ticket is now "' . $status . '".',
                '/support.html'
            );
        }
        Audit::log('support_ticket.status', 'support_tickets', (int) $ticket['id'], ['status' => $status]);
        Response::json(['status' => $status]);
    }

    /* ---------------- tickets: handler queues ---------------- */

    public function handlerIndex(Request $req): void
    {
        $role = Auth::role();
        $where = [];
        $types = '';
        $params = [];

        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
            $where[] = 't.department_id = ?';
            $types .= 'i';
            $params[] = $dept;
        } elseif ($role === 'admin') {
            // system tickets (department_id IS NULL) + tickets the admin requested
            $where[] = '(t.department_id IS NULL OR t.requester_id = ?)';
            $types .= 'i';
            $params[] = (int) Auth::id();
        }

        $status = $req->queryStr('status');
        if (in_array($status, self::STATUSES, true)) {
            $where[] = 't.status = ?';
            $types .= 's';
            $params[] = $status;
        }
        $whereSql = $where ? implode(' AND ', $where) : '1=1';

        $rows = Database::rows(
            "SELECT t.id, t.subject, t.status, t.created_at, t.updated_at, t.department_id,
                    c.name AS category_name, c.audience AS category_audience,
                    u.full_name AS requester_name, u.login_id AS requester_login,
                    (SELECT COUNT(*) FROM support_ticket_messages m WHERE m.ticket_id = t.id) AS messages,
                    (SELECT m.created_at FROM support_ticket_messages m WHERE m.ticket_id = t.id
                      ORDER BY m.id DESC LIMIT 1) AS last_message_at
             FROM support_tickets t
             LEFT JOIN support_categories c ON c.id = t.category_id
             LEFT JOIN users u ON u.id = t.requester_id
             WHERE $whereSql
             ORDER BY t.updated_at DESC LIMIT 200",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function assign(Request $req): void
    {
        $user = Auth::requireUser();
        $ticket = $this->loadTicket((int) $req->param('id'));
        if (!$this->canHandle($ticket)) throw HttpError::forbidden();

        $assigneeId = $req->input('assigned_to') !== null && $req->input('assigned_to') !== ''
            ? $req->int('assigned_to')
            : null;
        if ($assigneeId !== null) {
            $ok = Database::value('SELECT id FROM users WHERE id = ?', 'i', [$assigneeId]);
            if ($ok === null) throw HttpError::notFound('User not found.');
        }
        Database::exec(
            'UPDATE support_tickets SET assigned_to = ?, updated_at = NOW() WHERE id = ?',
            'ii',
            [$assigneeId, (int) $ticket['id']]
        );
        Audit::log('support_ticket.assign', 'support_tickets', (int) $ticket['id'], ['assigned_to' => $assigneeId]);
        Response::json(['assigned' => true]);
    }

    /* ---------------- internals ---------------- */

    private function loadTicket(int $id): array
    {
        $t = Database::row('SELECT * FROM support_tickets WHERE id = ?', 'i', [$id]);
        if ($t === null) throw HttpError::notFound('Ticket not found.');
        return $t;
    }
}

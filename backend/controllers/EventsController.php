<?php
/**
 * Events (spec §9/§10): HODs and the Administrator create, publish, update,
 * cancel and archive events with category, location, time and audience.
 * Users search and view them; `public` events also appear on the Home page.
 */
final class EventsController
{
    /* ---------------- shared helpers ---------------- */

    /** Signed-in users see: public + university + own-department events (published). */
    private function visibleWhere(array $user, string $role, bool $includeUnpublished = false): array
    {
        $dept = 0;
        if ($role === 'hod') {
            $dept = Auth::requireHodDepartment();
        } elseif ($role === 'student') {
            $dept = (int) (Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);
        } elseif ($role === 'instructor') {
            $dept = (int) (Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]) ?? 0);
        }

        $scope = "(e.audience = 'public' OR e.audience = 'university'";
        $types = '';
        $params = [];
        if ($dept > 0) {
            $scope .= " OR (e.audience = 'department' AND e.department_id = ?)";
            $types .= 'i';
            $params[] = $dept;
        }
        $scope .= ')';

        if ($includeUnpublished) {
            // handlers additionally see unpublished events they manage
            if ($role === 'admin') {
                $scope = '(' . $scope . " OR e.status <> 'published')";
            } elseif ($role === 'hod') {
                $scope = '(' . $scope . " OR (e.status <> 'published' AND e.department_id = ?))";
                $types .= 'i';
                $params[] = $dept;
            }
        } else {
            $scope .= " AND e.status = 'published'";
        }
        return [$scope, $types, $params];
    }

    /** POST/PATCH payload validation shared by HOD + admin. */
    private function validateEvent(Request $req, bool $isCreate): array
    {
        $v = Validator::make()->input($req->body());
        if ($isCreate) {
            $v->required('title')->string('title', 3, 200, 'Title')
              ->required('starts_at')->required('ends_at');
        } else {
            $v->string('title', 3, 200, 'Title');
        }
        $v->oneOf('audience', ['university', 'department', 'public'])
          ->oneOf('status', ['draft', 'published', 'cancelled', 'archived'])
          ->string('description', 0, 4000, 'Description')
          ->string('location', 0, 160, 'Location');
        $v->check();

        if ($isCreate || $req->input('starts_at')) {
            if (strtotime((string) $req->str('starts_at')) === false) {
                throw HttpError::unprocessable('VALIDATION_FAILED', 'Start time is invalid.', ['starts_at' => 'Invalid date/time.']);
            }
        }
        if ($isCreate || $req->input('ends_at')) {
            if (strtotime((string) $req->str('ends_at')) === false) {
                throw HttpError::unprocessable('VALIDATION_FAILED', 'End time is invalid.', ['ends_at' => 'Invalid date/time.']);
            }
        }
        if ($req->str('starts_at') && $req->str('ends_at')
            && strtotime($req->str('ends_at')) <= strtotime($req->str('starts_at'))) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End must be after start.', ['ends_at' => 'Must be after start.']);
        }
        $catId = $req->int('category_id');
        if ($req->input('event_kind') !== null) {
            $catId = EventTypes::categoryId($req->str('event_kind'));
        }
        if ($catId && Database::value('SELECT id FROM event_categories WHERE id = ?', 'i', [$catId]) === null) {
            throw HttpError::notFound('Event category not found.');
        }
        return [
            'title' => trim($req->str('title')),
            'description' => trim($req->str('description')) ?: null,
            'category_id' => $catId ?: null,
            'location' => trim($req->str('location')) ?: null,
            'starts_at' => $req->str('starts_at'),
            'ends_at' => $req->str('ends_at'),
            'audience' => $req->str('audience') ?: 'university',
            'status' => $req->str('status') ?: 'draft',
        ];
    }

    private function notifyEvent(int $eventId, string $action, string $title, array $event, ?int $dept): void
    {
        $link = '/events.html';
        if ($action === 'created' || $action === 'published') {
            $type = 'event';
            if (($event['audience'] ?? '') === 'department' && $dept) {
                NotificationService::many(NotificationService::deptUsers($dept), $type, $title, $event['description'] ?? null, $link);
            } elseif (($event['audience'] ?? '') === 'public' || ($event['audience'] ?? '') === 'university') {
                NotificationService::many(NotificationService::allUsers(), $type, $title, $event['description'] ?? null, $link);
            }
        }
    }

    /* ---------------- viewer endpoints (any signed-in user) ---------------- */

    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        [$scope, $types, $params] = $this->visibleWhere($user, $role, false);

        $where = [$scope];
        $q = trim($req->queryStr('search'));
        if ($q !== '') {
            $where[] = '(e.title LIKE ? OR e.description LIKE ? OR e.location LIKE ?)';
            $types .= 'sss';
            $params[] = "%$q%";
            $params[] = "%$q%";
            $params[] = "%$q%";
        }
        $catId = $req->queryInt('category_id');
        if ($catId) { $where[] = 'e.category_id = ?'; $types .= 'i'; $params[] = $catId; }
        $from = $req->queryStr('from');
        if ($from !== '') { $where[] = 'e.ends_at >= ?'; $types .= 's'; $params[] = $from; }
        $to = $req->queryStr('to');
        if ($to !== '') { $where[] = 'e.starts_at <= ?'; $types .= 's'; $params[] = $to; }

        $rows = Database::rows(
            "SELECT e.id, e.title, e.description, e.category_id, c.name AS category_name,
                    e.location, e.starts_at, e.ends_at, e.audience, e.department_id,
                    e.status, e.published_at, d.name AS department_name
             FROM events e
             LEFT JOIN event_categories c ON c.id = e.category_id
             LEFT JOIN departments d ON d.id = e.department_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY e.starts_at
             LIMIT 200',
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function show(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        [$scope, $types, $params] = $this->visibleWhere($user, $role, false);
        $id = (int) $req->param('id');
        $row = Database::row(
            "SELECT e.*, c.name AS category_name, d.name AS department_name, u.full_name AS creator_name
             FROM events e
             LEFT JOIN event_categories c ON c.id = e.category_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN users u ON u.id = e.created_by
             WHERE e.id = ? AND $scope",
            'i' . $types,
            array_merge([$id], $params)
        );
        if ($row === null) throw HttpError::notFound('Event not found.');
        $row['id'] = (int) $row['id'];
        Response::json(['event' => $row]);
    }

    /** Categories for filter dropdowns (reference data). */
    public function categories(Request $req): void
    {
        $rows = Database::rows('SELECT id, name FROM event_categories ORDER BY name');
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /** Public Home page: upcoming published public events (spec §10). */
    public function publicIndex(Request $req): void
    {
        $rows = Database::rows(
            "SELECT e.id, e.title, e.description, e.location, e.starts_at, e.ends_at,
                    c.name AS category_name
             FROM events e
             LEFT JOIN event_categories c ON c.id = e.category_id
             WHERE e.status = 'published' AND e.audience = 'public' AND e.ends_at >= NOW()
             ORDER BY e.starts_at LIMIT 20"
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /* ---------------- HOD management (department events) ---------------- */

    public function hodIndex(Request $req): void
    {
        $dept = Auth::requireHodDepartment();
        $rows = Database::rows(
            "SELECT e.id, e.title, e.description, e.category_id, c.name AS category_name,
                    e.location, e.starts_at, e.ends_at, e.audience, e.status, e.published_at
             FROM events e
             LEFT JOIN event_categories c ON c.id = e.category_id
             WHERE (e.department_id = ? AND e.audience = 'department') OR e.created_by = ?
             ORDER BY e.starts_at DESC",
            'ii',
            [$dept, (int) Auth::id()]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function hodCreate(Request $req): void
    {
        $dept = Auth::requireHodDepartment();
        $e = $this->validateEvent($req, true);
        $e['audience'] = $req->str('audience') ?: 'department';
        if ($e['audience'] === 'university') {
            throw HttpError::forbidden('Only the Administrator can create university-wide events.');
        }
        if ($e['audience'] === 'department') { /* dept set below */ }
        $id = $this->insertEvent($e, $dept, (int) Auth::id());
        Audit::log('event.create', 'events', $id, ['audience' => $e['audience'], 'status' => $e['status']]);
        $this->notifyEvent($id, $e['status'] === 'published' ? 'published' : 'created', $e['title'], $e, $dept);
        Response::json(['id' => $id], 201);
    }

    public function hodUpdate(Request $req): void
    {
        $dept = Auth::requireHodDepartment();
        $id = (int) $req->param('id');
        $existing = Database::row(
            "SELECT * FROM events WHERE id = ? AND ((department_id = ? AND audience = 'department') OR created_by = ?)",
            'iii',
            [$id, $dept, (int) Auth::id()]
        );
        if ($existing === null) throw HttpError::notFound('Event not found.');
        $this->updateEvent($req, $id, $existing);
        Response::json(['updated' => true]);
    }

    /* ---------------- Administrator management ---------------- */

    public function adminIndex(Request $req): void
    {
        $where = '1=1';
        $types = '';
        $params = [];
        $status = $req->queryStr('status');
        if (in_array($status, ['draft', 'published', 'cancelled', 'archived'], true)) {
            $where = 'e.status = ?';
            $types = 's';
            $params[] = $status;
        }
        $rows = Database::rows(
            "SELECT e.id, e.title, e.description, e.category_id, c.name AS category_name,
                    e.location, e.starts_at, e.ends_at, e.audience, e.department_id,
                    d.name AS department_name, e.status, e.published_at, u.full_name AS creator_name
             FROM events e
             LEFT JOIN event_categories c ON c.id = e.category_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN users u ON u.id = e.created_by
             WHERE $where
             ORDER BY e.starts_at DESC",
            $types,
            $params
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    public function adminCreate(Request $req): void
    {
        $e = $this->validateEvent($req, true);
        $dept = null;
        if ($e['audience'] === 'department') {
            $dept = $req->int('department_id');
            if (!$dept || Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$dept]) === null) {
                throw HttpError::unprocessable('VALIDATION_FAILED', 'A valid department is required for department events.', ['department_id' => 'Required.']);
            }
        }
        $id = $this->insertEvent($e, $dept, (int) Auth::id());
        Audit::log('event.create', 'events', $id, ['audience' => $e['audience'], 'status' => $e['status']]);
        $this->notifyEvent($id, $e['status'] === 'published' ? 'published' : 'created', $e['title'], $e, $dept);
        Response::json(['id' => $id], 201);
    }

    public function adminUpdate(Request $req): void
    {
        $id = (int) $req->param('id');
        $existing = Database::row('SELECT * FROM events WHERE id = ?', 'i', [$id]);
        if ($existing === null) throw HttpError::notFound('Event not found.');
        $this->updateEvent($req, $id, $existing);
        Response::json(['updated' => true]);
    }

    public function adminCategoriesCreate(Request $req): void
    {
        $v = Validator::make()->input($req->body());
        $v->required('name')->string('name', 2, 60, 'Name');
        $v->check();
        try {
            Database::exec('INSERT INTO event_categories (name) VALUES (?)', 's', [trim($req->str('name'))]);
        } catch (mysqli_sql_exception $e) {
            if (str_contains($e->getMessage(), 'uq_evcat_name')) {
                throw HttpError::conflict('DUPLICATE', 'That category already exists.');
            }
            throw $e;
        }
        $id = Database::insertId();
        Audit::log('event_category.create', 'event_categories', $id, []);
        Response::json(['id' => $id], 201);
    }

    /* ---------------- internals ---------------- */

    private function insertEvent(array $e, ?int $dept, int $actorId): int
    {
        $publishedAt = $e['status'] === 'published' ? date('Y-m-d H:i:s') : null;
        Database::exec(
            'INSERT INTO events (title, description, category_id, location, starts_at, ends_at,
                                audience, department_id, status, created_by, published_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'sssssssisis',
            [
                $e['title'], $e['description'], $e['category_id'], $e['location'],
                $e['starts_at'], $e['ends_at'], $e['audience'], $dept,
                $e['status'], $actorId, $publishedAt,
            ]
        );
        return Database::insertId();
    }

    private function updateEvent(Request $req, int $id, array $existing): void
    {
        $e = $this->validateEvent($req, false);
        $title = $e['title'] !== '' && $req->input('title') !== null ? $e['title'] : $existing['title'];
        $description = $req->input('description') !== null ? $e['description'] : $existing['description'];
        $categoryId = ($req->input('category_id') !== null || $req->input('event_kind') !== null)
            ? $e['category_id'] : $existing['category_id'];
        $location = $req->input('location') !== null ? $e['location'] : $existing['location'];
        $startsAt = $req->input('starts_at') ? $e['starts_at'] : $existing['starts_at'];
        $endsAt = $req->input('ends_at') ? $e['ends_at'] : $existing['ends_at'];
        $status = $req->input('status') ? $e['status'] : $existing['status'];

        if (strtotime($endsAt) <= strtotime($startsAt)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'End must be after start.', ['ends_at' => 'Must be after start.']);
        }

        $publishedAt = $existing['published_at'];
        if ($status === 'published' && $existing['status'] !== 'published') {
            $publishedAt = date('Y-m-d H:i:s');
            NotificationService::many(
                ($existing['audience'] === 'department' && $existing['department_id'])
                    ? NotificationService::deptUsers((int) $existing['department_id'])
                    : NotificationService::allUsers(),
                'event',
                $title,
                $description,
                '/events.html'
            );
        }

        Database::exec(
            'UPDATE events SET title = ?, description = ?, category_id = ?, location = ?,
                    starts_at = ?, ends_at = ?, status = ?, published_at = ? WHERE id = ?',
            'ssssssssi',
            [$title, $description, $categoryId, $location, $startsAt, $endsAt, $status, $publishedAt, $id]
        );
        Audit::log('event.update', 'events', $id, ['status' => $status]);
    }
}

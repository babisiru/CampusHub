<?php
/**
 * Project Showcase (spec §9): students manage their own projects (title,
 * description, category, technologies, cover image, files, demo URL, repo URL).
 * Statuses draft → pending → published / rejected / archived; the department HOD
 * approves or rejects with feedback. A material edit to a published project needs
 * new review; the approved version stays visible meanwhile (approved_snapshot).
 */
final class ShowcaseController
{
    /** Snapshot of the approved content (what stays visible during re-review). */
    private static function snapshot(int $projectId): ?array
    {
        $raw = Database::value('SELECT approved_snapshot FROM student_projects WHERE id = ?', 'i', [$projectId]);
        if ($raw === null || $raw === '') return null;
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }

    public static function writeSnapshot(int $projectId): void
    {
        $row = Database::row(
            'SELECT title, description, category_id, demo_url, repo_url FROM student_projects WHERE id = ?',
            'i',
            [$projectId]
        );
        $tech = Database::rows('SELECT name FROM project_technologies WHERE project_id = ?', 'i', [$projectId]);
        $data = [
            'title' => $row['title'],
            'description' => $row['description'],
            'category_id' => $row['category_id'] !== null ? (int) $row['category_id'] : null,
            'technologies' => array_map(static fn(array $t): string => $t['name'], $tech),
            'demo_url' => $row['demo_url'],
            'repo_url' => $row['repo_url'],
        ];
        Database::exec(
            'UPDATE student_projects SET approved_snapshot = ? WHERE id = ?',
            'si',
            [json_encode($data), $projectId]
        );
    }

    /** May this user see the project (or its approved snapshot)? */
    public static function canView(array $p, array $user, string $role): bool
    {
        if ($role === 'admin') return true;
        if ($p['status'] === 'published' || ($p['status'] === 'pending' && $p['approved_snapshot'] !== null)) {
            if ($p['privacy'] === 'public') return true;
            // department privacy: same department
            $dept = (int) Database::value('SELECT department_id FROM students WHERE id = ?', 'i', [(int) $p['student_id']]);
            if ($role === 'hod') return $dept === (int) ($user['hod_department_id'] ?? 0);
            $own = $role === 'instructor'
                ? Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']])
                : Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
            return $dept === (int) $own;
        }
        // draft / pending / rejected / archived: owner + own-department HOD
        $owner = (int) Database::value('SELECT user_id FROM students WHERE id = ?', 'i', [(int) $p['student_id']]);
        if ($owner === (int) $user['id']) return true;
        if ($role === 'hod') {
            $dept = (int) Database::value('SELECT department_id FROM students WHERE id = ?', 'i', [(int) $p['student_id']]);
            return $dept === (int) ($user['hod_department_id'] ?? 0);
        }
        return false;
    }

    /** Shape a project row, using the approved snapshot when re-review is pending. */
    private static function shape(array $p, bool $useSnapshot): array
    {
        $snap = $useSnapshot ? self::snapshot((int) $p['id']) : null;
        $out = [
            'id' => (int) $p['id'],
            'student_id' => (int) $p['student_id'],
            'title' => $snap['title'] ?? $p['title'],
            'description' => $snap['description'] ?? $p['description'],
            'category_id' => $snap['category_id'] ?? ($p['category_id'] !== null ? (int) $p['category_id'] : null),
            'demo_url' => $snap['demo_url'] ?? $p['demo_url'],
            'repo_url' => $snap['repo_url'] ?? $p['repo_url'],
            'status' => $p['status'],
            'privacy' => $p['privacy'],
            'in_review' => $snap !== null,
            'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'],
            'submitted_at' => $p['submitted_at'] ?? null,
        ];
        $author = Database::row(
            "SELECT u.full_name AS student_name, d.name AS department_name,
                    y.name AS year_name, sec.name AS section_name
             FROM students s JOIN users u ON u.id = s.user_id
             LEFT JOIN departments d ON d.id = s.department_id
             LEFT JOIN student_section_placements pl ON pl.id = (
                 SELECT p2.id FROM student_section_placements p2
                 JOIN academic_years y2 ON y2.id = p2.academic_year_id
                 WHERE p2.student_id = s.id AND p2.status = 'active'
                 ORDER BY y2.starts_on DESC, p2.id DESC LIMIT 1
             )
             LEFT JOIN academic_years y ON y.id = pl.academic_year_id
             LEFT JOIN sections sec ON sec.id = pl.section_id
             WHERE s.id = ?", 'i', [(int) $p['student_id']]
        );
        foreach (['student_name', 'department_name', 'year_name', 'section_name'] as $key) {
            $out[$key] = $author[$key] ?? null;
        }
        $out['cover_file_id'] = Database::value(
            "SELECT id FROM project_files WHERE project_id = ? AND kind = 'cover' ORDER BY id LIMIT 1",
            'i',
            [(int) $p['id']]
        );
        $out['cover_file_id'] = $out['cover_file_id'] !== null ? (int) $out['cover_file_id'] : null;
        if ($out['category_id'] !== null) {
            $out['category_name'] = Database::value('SELECT name FROM project_categories WHERE id = ?', 'i', [$out['category_id']]);
        } else {
            $out['category_name'] = null;
        }
        if ($snap !== null) {
            $out['technologies'] = $snap['technologies'] ?? [];
        } else {
            $tech = Database::rows('SELECT name FROM project_technologies WHERE project_id = ?', 'i', [(int) $p['id']]);
            $out['technologies'] = array_map(static fn(array $t): string => $t['name'], $tech);
        }
        return $out;
    }

    /** Public/department catalog with search, category filter and pagination. */
    public function index(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $page = max(1, (int) $req->queryInt('page', 1));
        $per = 12;
        $offset = ($page - 1) * $per;

        $viewerDept = null;
        if ($role === 'hod') $viewerDept = (int) ($user['hod_department_id'] ?? 0);
        elseif ($role === 'instructor') {
            $viewerDept = (int) Database::value('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $user['id']]);
        } elseif ($role === 'student') {
            $viewerDept = (int) Database::value('SELECT department_id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        }

        $where = ["(p.status = 'published' OR (p.status = 'pending' AND p.approved_snapshot IS NOT NULL))"];
        $types = '';
        $params = [];
        if ($role !== 'admin') {
            // public projects, or department-private projects of the viewer's department
            $where[] = "(p.privacy = 'public' OR (p.privacy = 'department' AND (
                            SELECT s.department_id FROM students s WHERE s.id = p.student_id) = ?))";
            $types .= 'i';
            $params[] = $viewerDept;
        }
        $q = trim((string) $req->queryStr('q'));
        if ($q !== '') {
            // search the VISIBLE text: during a re-review that is the approved snapshot
            $where[] = "(COALESCE(IF(p.status = 'pending', JSON_UNQUOTE(JSON_EXTRACT(p.approved_snapshot, '$.title')), NULL), p.title) LIKE ?
                          OR COALESCE(IF(p.status = 'pending', JSON_UNQUOTE(JSON_EXTRACT(p.approved_snapshot, '$.description')), NULL), p.description) LIKE ?)";
            $types .= 'ss';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        $cat = $req->queryInt('category_id');
        if ($cat !== null) {
            $where[] = 'p.category_id = ?';
            $types .= 'i';
            $params[] = $cat;
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::value("SELECT COUNT(*) FROM student_projects p WHERE $whereSql", $types, $params);
        $rows = Database::rows(
            "SELECT p.* FROM student_projects p WHERE $whereSql ORDER BY COALESCE(p.submitted_at, p.updated_at) DESC, p.id DESC LIMIT $per OFFSET $offset",
            $types,
            $params
        );
        $items = [];
        foreach ($rows as $p) {
            $items[] = self::shape($p, $p['status'] === 'pending');
        }
        Response::json([
            'projects' => $items,
            'page' => $page,
            'per_page' => $per,
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $per)),
        ]);
    }

    public function show(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $p = Database::row('SELECT * FROM student_projects WHERE id = ?', 'i', [(int) $req->param('id')]);
        if ($p === null) throw HttpError::notFound('Project not found.');
        if (!self::canView($p, $user, $role)) throw HttpError::forbidden('You cannot view this project.');

        $out = self::shape($p, $p['status'] === 'pending');
        $student = Database::row(
            'SELECT u.full_name, u.login_id, s.department_id FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = ?',
            'i',
            [(int) $p['student_id']]
        );
        $out['student_name'] = $student['full_name'] ?? null;
        $out['department_id'] = $student['department_id'] !== null ? (int) $student['department_id'] : null;
        $out['mine'] = $student !== null && (int) Database::value('SELECT user_id FROM students WHERE id = ?', 'i', [(int) $p['student_id']]) === (int) $user['id'];

        $files = Database::rows(
            'SELECT id, kind, original_filename, mime, size_bytes, created_at FROM project_files WHERE project_id = ? ORDER BY kind, id',
            'i',
            [(int) $p['id']]
        );
        foreach ($files as &$f) $f['id'] = (int) $f['id'];
        unset($f);
        $out['files'] = $files;
        $out['cover'] = Database::row(
            "SELECT id, original_filename FROM project_files WHERE project_id = ? AND kind = 'cover' LIMIT 1",
            'i',
            [(int) $p['id']]
        );
        if ($out['cover'] !== null) $out['cover']['id'] = (int) $out['cover']['id'];

        // latest decision feedback
        $out['feedback'] = null;
        if ($p['status'] === 'rejected') {
            $fb = Database::value(
                "SELECT feedback FROM approval_requests WHERE subject_type = 'student_projects' AND subject_id = ? AND status = 'rejected' ORDER BY decided_at DESC LIMIT 1",
                'i',
                [(int) $p['id']]
            );
            $out['feedback'] = $fb;
        }
        Response::json(['project' => $out]);
    }

    /** Project categories (reference data for the showcase form). */
    public function categories(Request $req): void
    {
        Auth::requireUser();
        $rows = Database::rows('SELECT id, name FROM project_categories ORDER BY name');
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        unset($r);
        Response::json(['categories' => $rows]);
    }

    /** Student: own projects (any status). */
    public function mine(Request $req): void
    {
        $user = Auth::requireUser();
        $stu = Database::row('SELECT id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        if ($stu === null) throw HttpError::forbidden('Only students have showcase projects.');
        $rows = Database::rows(
            'SELECT * FROM student_projects WHERE student_id = ? ORDER BY updated_at DESC',
            'i',
            [(int) $stu['id']]
        );
        $items = [];
        foreach ($rows as $p) $items[] = self::shape($p, false);
        Response::json(['projects' => $items]);
    }

    /** Submit a new project with its attachments in one request. */
    public function submitNew(Request $req): void
    {
        $user = Auth::requireUser();
        $stu = Database::row('SELECT id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        if ($stu === null) throw HttpError::forbidden('Only students can submit showcase projects.');
        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->string('description', 0, 10000, 'Description')
          ->string('demo_url', 0, 300, 'Demo URL')
          ->string('repo_url', 0, 300, 'Repository URL')
          ->oneOf('privacy', ['public', 'department']);
        $v->check();
        $cat = $req->int('category_id');
        if ($cat !== null && Database::value('SELECT id FROM project_categories WHERE id = ?', 'i', [$cat]) === null) {
            throw HttpError::notFound('Category not found.');
        }
        $this->validateUrls($req);
        $id = ProjectSubmission::publish($req, (int) $stu['id']);
        Audit::log('project.publish', 'student_projects', $id, ['auto_published' => true]);
        Response::json(['id' => $id, 'status' => 'published'], 201);
    }

    public function create(Request $req): void
    {
        $user = Auth::requireUser();
        $stu = Database::row('SELECT id FROM students WHERE user_id = ?', 'i', [(int) $user['id']]);
        if ($stu === null) throw HttpError::forbidden('Only students can add showcase projects.');

        $v = Validator::make()->input($req->body());
        $v->required('title')->string('title', 3, 200, 'Title')
          ->string('description', 0, 10000, 'Description')
          ->string('demo_url', 0, 300, 'Demo URL')
          ->string('repo_url', 0, 300, 'Repository URL')
          ->oneOf('privacy', ['public', 'department']);
        $v->check();

        $cat = $req->int('category_id');
        if ($cat !== null && Database::value('SELECT id FROM project_categories WHERE id = ?', 'i', [$cat]) === null) {
            throw HttpError::notFound('Category not found.');
        }
        $this->validateUrls($req);

        $id = Database::tx(function () use ($req, $stu, $cat) {
            Database::exec(
                'INSERT INTO student_projects (student_id, title, description, category_id, demo_url, repo_url, status, privacy)
                 VALUES (?, ?, ?, ?, ?, ?, "draft", ?)',
                'ississs',
                [
                    (int) $stu['id'], trim($req->str('title')), trim((string) $req->str('description')),
                    $cat, $this->nullIfEmpty($req->str('demo_url')), $this->nullIfEmpty($req->str('repo_url')),
                    $req->str('privacy', 'department'),
                ]
            );
            $id = Database::insertId();
            $this->syncTechnologies($id, $req->input('technologies'));
            return $id;
        });

        Audit::log('project.create', 'student_projects', $id, []);
        Response::json(['id' => $id], 201);
    }

    public function update(Request $req): void
    {
        $user = Auth::requireUser();
        $p = $this->ownProject((int) $req->param('id'), $user);

        $v = Validator::make()->input($req->body());
        $v->string('title', 3, 200, 'Title')->string('description', 0, 10000, 'Description')
          ->string('demo_url', 0, 300, 'Demo URL')->string('repo_url', 0, 300, 'Repository URL')
          ->oneOf('privacy', ['public', 'department']);
        $v->check();
        $this->validateUrls($req);

        $cat = $req->int('category_id');
        if ($cat !== null && Database::value('SELECT id FROM project_categories WHERE id = ?', 'i', [$cat]) === null) {
            throw HttpError::notFound('Category not found.');
        }

        // no approval required: keep published projects published on edit
        $newStatus = $p['status'];
        if ($p['status'] === 'archived' || $p['status'] === 'pending') {
            $newStatus = 'published';
        }

        $id = (int) $p['id'];
        Database::tx(function () use ($req, $p, $id, $cat, $newStatus) {
            Database::exec(
                'UPDATE student_projects SET title = ?, description = ?, category_id = ?, demo_url = ?, repo_url = ?,
                        privacy = ?, status = ? WHERE id = ?',
                'ssissssi',
                [
                    trim((string) $req->str('title', $p['title'])),
                    trim((string) $req->str('description', (string) $p['description'])),
                    $cat !== null ? $cat : ($p['category_id'] !== null ? (int) $p['category_id'] : null),
                    $this->nullIfEmpty((string) $req->str('demo_url', (string) $p['demo_url'])),
                    $this->nullIfEmpty((string) $req->str('repo_url', (string) $p['repo_url'])),
                    $req->str('privacy', $p['privacy']),
                    $newStatus,
                    $id,
                ]
            );
            $this->syncTechnologies($id, $req->input('technologies'));
            if ($newStatus === 'published') self::writeSnapshot($id);
        });

        Audit::log('project.update', 'student_projects', $id, ['status' => $newStatus]);
        Response::json(['ok' => true, 'status' => $newStatus]);
    }

    /** Submit project: immediately published with no approval required. */
    public function submit(Request $req): void
    {
        $user = Auth::requireUser();
        $p = $this->ownProject((int) $req->param('id'), $user);
        if (!in_array($p['status'], ['draft', 'rejected', 'pending'], true)) {
            throw HttpError::conflict('NOT_SUBMITTABLE', 'This project cannot be published.');
        }

        $id = (int) $p['id'];
        Database::tx(function () use ($id) {
            Database::exec(
                "UPDATE student_projects SET status = 'published', submitted_at = NOW(), decided_at = NOW() WHERE id = ?",
                'i',
                [$id]
            );
            self::writeSnapshot($id);
        });
        Audit::log('project.publish', 'student_projects', $id, ['auto_published' => true]);
        Response::json(['ok' => true, 'status' => 'published']);
    }

    public function archive(Request $req): void
    {
        $user = Auth::requireUser();
        $p = $this->ownProject((int) $req->param('id'), $user);
        if (!in_array($p['status'], ['published', 'rejected', 'draft'], true)) {
            throw HttpError::conflict('NOT_ARCHIVABLE', 'This project cannot be archived.');
        }
        Database::exec("UPDATE student_projects SET status = 'archived' WHERE id = ?", 'i', [(int) $p['id']]);
        Audit::log('project.archive', 'student_projects', (int) $p['id'], []);
        Response::json(['ok' => true, 'status' => 'archived']);
    }

    /** Upload a cover image or an attachment. */
    public function uploadFile(Request $req): void
    {
        $user = Auth::requireUser();
        $p = $this->ownProject((int) $req->param('id'), $user);
        if (!in_array($p['status'], ['draft', 'rejected', 'pending', 'published'], true)) {
            throw HttpError::conflict('NOT_EDITABLE', 'Archived projects cannot accept new files.');
        }
        $kind = $req->str('kind', 'file');
        if (!in_array($kind, ['cover', 'file'], true)) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'kind must be cover or file.');
        }
        $file = $req->file('file');
        if ($file === null) {
            throw HttpError::unprocessable('VALIDATION_FAILED', 'file is required.', ['file' => 'File required.']);
        }
        $stored = Files::storeUpload($file, 'projects', $kind === 'file' ? ['zip'] : []);
        if ($kind === 'cover' && !in_array($stored['mime'], ['image/jpeg', 'image/png'], true)) {
            Files::deleteStored($stored['path']);
            throw HttpError::unprocessable('INVALID_COVER', 'The cover must be a JPG or PNG image.');
        }

        try {
            [$fid, $old] = Database::tx(function () use ($p, $kind, $stored) {
                $old = $kind === 'cover' ? Database::rows(
                    "SELECT stored_path FROM project_files WHERE project_id = ? AND kind = 'cover'", 'i', [(int) $p['id']]
                ) : [];
                if ($kind === 'cover') {
                    Database::exec("DELETE FROM project_files WHERE project_id = ? AND kind = 'cover'", 'i', [(int) $p['id']]);
                }
                Database::exec(
                    'INSERT INTO project_files (project_id, kind, original_filename, stored_path, mime, size_bytes)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    'issssi',
                    [(int) $p['id'], $kind, $stored['original'], $stored['path'], $stored['mime'], (int) $stored['size']]
                );
                return [Database::insertId(), $old];
            });
        } catch (Throwable $e) {
            Files::deleteStored($stored['path']);
            throw $e;
        }
        foreach ($old as $previous) Files::deleteStored($previous['stored_path']);
        Audit::log('project.file', 'project_files', $fid, ['project_id' => (int) $p['id'], 'kind' => $kind]);
        Response::json(['id' => $fid], 201);
    }

    public function deleteFile(Request $req): void
    {
        $user = Auth::requireUser();
        $role = Auth::role();
        $f = Database::row(
            'SELECT f.*, p.student_id FROM project_files f JOIN student_projects p ON p.id = f.project_id WHERE f.id = ?',
            'i',
            [(int) $req->param('id')]
        );
        if ($f === null) throw HttpError::notFound('File not found.');
        $ownerId = (int) Database::value('SELECT user_id FROM students WHERE id = ?', 'i', [(int) $f['student_id']]);
        $allowed = $ownerId === (int) $user['id'] || $role === 'admin'
            || ($role === 'hod' && (int) Database::value('SELECT department_id FROM students WHERE id = ?', 'i', [(int) $f['student_id']]) === (int) ($user['hod_department_id'] ?? 0));
        if (!$allowed) throw HttpError::forbidden('You cannot delete this file.');

        Database::exec('DELETE FROM project_files WHERE id = ?', 'i', [(int) $f['id']]);
        Files::deleteStored($f['stored_path']);
        Audit::log('project.file_delete', 'project_files', (int) $f['id'], []);
        Response::json(['ok' => true]);
    }

    private function ownProject(int $id, array $user): array
    {
        $p = Database::row('SELECT * FROM student_projects WHERE id = ?', 'i', [$id]);
        if ($p === null) throw HttpError::notFound('Project not found.');
        $ownerId = (int) Database::value('SELECT user_id FROM students WHERE id = ?', 'i', [(int) $p['student_id']]);
        if ($ownerId !== (int) $user['id']) throw HttpError::forbidden('This is not your project.');
        return $p;
    }

    private function syncTechnologies(int $projectId, mixed $technologies): void
    {
        $names = [];
        if (is_array($technologies)) {
            foreach ($technologies as $t) {
                $t = trim((string) $t);
                if ($t !== '' && mb_strlen($t) <= 40) $names[] = $t;
            }
        }
        $names = array_values(array_unique($names));
        Database::exec('DELETE FROM project_technologies WHERE project_id = ?', 'i', [$projectId]);
        foreach ($names as $n) {
            Database::exec('INSERT INTO project_technologies (project_id, name) VALUES (?, ?)', 'is', [$projectId, $n]);
        }
    }

    private function validateUrls(Request $req): void
    {
        foreach (['demo_url', 'repo_url'] as $key) {
            $val = trim((string) $req->str($key));
            $scheme = strtolower((string) parse_url($val, PHP_URL_SCHEME));
            if ($val !== '' && (!filter_var($val, FILTER_VALIDATE_URL) || !in_array($scheme, ['http', 'https'], true))) {
                throw HttpError::unprocessable('VALIDATION_FAILED', "$key must be a valid URL.", [$key => 'Invalid URL.']);
            }
        }
    }

    private function nullIfEmpty(string $v): ?string
    {
        $v = trim($v);
        return $v === '' ? null : $v;
    }
}

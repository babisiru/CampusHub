<?php
/** Public endpoints: bootstrap (CSRF + display settings) & public announcements. */
final class PublicController
{
    public function bootstrap(Request $req): void
    {
        Response::json([
            'csrf' => Csrf::token(),
            'app' => [
                'name' => App::setting('app_name', 'CampusHub'),
                'institution' => App::setting('institution_name', 'Wachemo University'),
            ],
            'settings' => [
                'login_id_pattern_hint' => App::setting('login_id_pattern_hint'),
                'file_allowed_types' => App::setting('file_allowed_types'),
                'file_max_bytes' => (int) (App::setting('file_max_bytes', '7340032') ?? 7340032),
                'password_min_length' => (int) (App::setting('password_min_length', '8') ?? 8),
            ],
        ]);
    }

    /** Departments for the registration form (public reference data only). */
    public function departments(Request $req): void
    {
        $rows = Database::rows(
            'SELECT d.id, d.name, d.code, c.name AS college_name
             FROM departments d JOIN colleges c ON c.id = d.college_id
             ORDER BY c.name, d.name'
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        Response::json(['items' => $rows]);
    }

    /** Public year & section options for the student registration dropdowns. */
    public function registrationOptions(Request $req): void
    {
        $sections = Database::rows(
            "SELECT DISTINCT s.name, b.department_id
             FROM sections s
             JOIN batches b ON b.id = s.batch_id
             WHERE b.status = 'active' AND b.academic_year_id = (
                 SELECT id FROM academic_years ORDER BY is_current DESC, starts_on DESC, id DESC LIMIT 1
             )
             ORDER BY s.name"
        );
        $years = Database::rows(
            'SELECT id, name, is_current FROM academic_years ORDER BY is_current DESC, starts_on DESC'
        );
        foreach ($years as &$y) {
            $y['id'] = (int) $y['id'];
            $y['is_current'] = (bool) $y['is_current'];
        }
        Response::json(['sections' => $sections, 'academic_years' => $years]);
    }

    /** Public showcase cards for projects explicitly published with public visibility. */
    public function projects(Request $req): void
    {
        $limit = min(12, max(1, $req->queryInt('limit', 6) ?? 6));
        $rows = Database::rows(
            "SELECT p.id, p.title, p.submitted_at, u.full_name AS student_name,
                    d.name AS department_name,
                    (SELECT f.id FROM project_files f
                     WHERE f.project_id = p.id AND f.kind = 'cover'
                       AND f.mime IN ('image/jpeg', 'image/png')
                     ORDER BY f.id LIMIT 1) AS cover_id
             FROM student_projects p
             JOIN students s ON s.id = p.student_id
             JOIN users u ON u.id = s.user_id
             LEFT JOIN departments d ON d.id = s.department_id
             WHERE p.status = 'published' AND p.privacy = 'public'
             ORDER BY p.updated_at DESC
             LIMIT ?",
            'i',
            [$limit]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['cover_url'] = $r['cover_id'] !== null ? '/api/public/project-cover/' . $r['id'] : null;
            unset($r['cover_id']);
        }
        Response::json(['items' => $rows]);
    }

    /** Only covers of currently public, published projects may be served anonymously. */
    public function projectCover(Request $req): void
    {
        $file = Database::row(
            "SELECT f.stored_path, f.original_filename, f.mime
             FROM project_files f JOIN student_projects p ON p.id = f.project_id
             WHERE p.id = ? AND p.status = 'published' AND p.privacy = 'public'
               AND f.kind = 'cover' AND f.mime IN ('image/jpeg', 'image/png')
             ORDER BY f.id LIMIT 1",
            'i', [(int) $req->param('id')]
        );
        if ($file === null) throw HttpError::notFound('Project image not found.');
        header('Cache-Control: no-store');
        Files::stream($file['stored_path'], $file['original_filename'], $file['mime'], true);
    }

    /** Announcements visible on the public Home page (published + public only). */
    public function announcements(Request $req): void
    {
        $page = max(1, $req->queryInt('page', 1) ?? 1);
        $limit = min(50, max(1, $req->queryInt('limit', 12) ?? 12));
        $offset = ($page - 1) * $limit;

        $total = (int) Database::value(
            "SELECT COUNT(*) FROM announcements
             WHERE status = 'published' AND visibility = 'public'
               AND (expires_at IS NULL OR expires_at > NOW())"
        );
        $rows = Database::rows(
            "SELECT a.id, a.title, a.body, a.published_at, a.scope,
                    u.full_name AS author_name
             FROM announcements a
             LEFT JOIN users u ON u.id = a.author_id
             WHERE a.status = 'published' AND a.visibility = 'public'
               AND (a.expires_at IS NULL OR a.expires_at > NOW())
             ORDER BY a.published_at DESC, a.id DESC
             LIMIT ? OFFSET ?",
            'ii',
            [$limit, $offset]
        );
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['published_at'] = $r['published_at'];
        }
        unset($r);

        Response::json([
            'items' => $rows,
            'pagination' => ['page' => $page, 'limit' => $limit, 'total' => $total],
        ]);
    }
}

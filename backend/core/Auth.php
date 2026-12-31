<?php
/**
 * Authentication & session management.
 * - native PHP sessions, secure cookie flags, session id regenerated at login
 * - effective role: an instructor holding an active HOD assignment acts as 'hod'
 * - account status checked on every protected request (spec §4/§6)
 */
final class Auth
{
    private static bool $started = false;
    private static ?array $user = null;
    private static ?string $effectiveRole = null;

    public static function start(): void
    {
        if (self::$started) return;
        $app = App::config()['app'];
        $secure = !empty($app['cookie_secure']);
        // Keep application sessions separate from PHP's shared session cleanup.
        $sessionPath = App::storagePath('sessions');
        if (!is_dir($sessionPath) && !mkdir($sessionPath, 0700, true) && !is_dir($sessionPath)) {
            throw new RuntimeException('Cannot create the CampusHub session directory.');
        }
        ini_set('session.gc_probability', '0');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name($app['session_name']);
        session_set_cookie_params([
            'lifetime' => 34560000,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        // Preserve sessions created before CampusHub used its own directory.
        $legacy = null;
        $cookie = $_COOKIE[session_name()] ?? '';
        $oldPath = explode(';', session_save_path());
        $oldPath = end($oldPath);
        if (ini_get('session.save_handler') === 'files' && is_string($cookie)
            && preg_match('/^[a-zA-Z0-9,-]{1,256}$/D', $cookie)
            && is_file(rtrim($oldPath, '/\\') . '/sess_' . $cookie)
            && !is_file($sessionPath . '/sess_' . $cookie)) {
            session_start();
            if (isset($_SESSION['uid'])) {
                $legacy = $_SESSION;
                session_destroy();
            } else {
                session_write_close();
            }
            session_id('');
        }
        session_save_path($sessionPath);
        session_start();
        if ($legacy !== null) $_SESSION = $legacy;
        self::$started = true;

        // Renew the browser cookie while the account is in use.
        if (isset($_SESSION['uid'])) {
            setcookie(session_name(), session_id(), [
                'expires' => time() + 34560000,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_SESSION['last_activity'] = time();
    }

    /** Successful login: rotate session id, establish identity (spec §6). */
    public static function establish(array $user, string $mode = 'web'): void
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $user['id'];
        $_SESSION['mode'] = $mode;
        $_SESSION['last_activity'] = time();
        $_SESSION['created_at'] = time();
        Csrf::rotate();
        self::$user = null;
        self::$effectiveRole = null;
        Database::exec(
            'UPDATE users SET last_login_at = NOW() WHERE id = ?',
            'i',
            [(int) $user['id']]
        );
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        self::$started = false;
        self::$user = null;
        self::$effectiveRole = null;
    }

    /** Current user row (status re-checked), or null. */
    public static function user(): ?array
    {
        if (self::$user !== null) return self::$user;
        $uid = (int) ($_SESSION['uid'] ?? 0);
        if ($uid <= 0) return null;

        $u = Database::row(
            'SELECT id, login_id, role, status, full_name, phone, email, must_change_password,
                    created_at, last_login_at
             FROM users WHERE id = ?',
            'i',
            [$uid]
        );
        if ($u === null || $u['status'] !== 'active') {
            self::logout();
            return null;
        }
        self::$user = $u;
        self::$effectiveRole = $u['role'];
        // effective role: instructor with an active HOD assignment acts as HOD
        if ($u['role'] === 'instructor') {
            $hod = Database::row(
                'SELECT id, department_id FROM hod_assignments WHERE user_id = ? AND ended_at IS NULL',
                'i',
                [$uid]
            );
            if ($hod) {
                self::$effectiveRole = 'hod';
                self::$user['hod_department_id'] = (int) $hod['department_id'];
                self::$user['hod_assignment_id'] = (int) $hod['id'];
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function role(): ?string
    {
        self::user();
        return self::$effectiveRole;
    }

    public static function isAdminSession(): bool
    {
        return ($_SESSION['mode'] ?? '') === 'admin';
    }

    public static function requireUser(): array
    {
        $u = self::user();
        if ($u === null) {
            Response::error('SESSION_EXPIRED', 'Your session has expired. Please sign in again.', 401);
        }
        return $u;
    }

    public static function requireRole(string ...$roles): array
    {
        $u = self::requireUser();
        $role = self::$effectiveRole;
        if (!in_array($role, $roles, true)) {
            Response::error('FORBIDDEN', 'You do not have access to this resource.', 403);
        }
        // Administrator console endpoints require the admin session mode too
        if (in_array('admin', $roles, true) && $role === 'admin' && !self::isAdminSession()) {
            Response::error('FORBIDDEN', 'You do not have access to this resource.', 403);
        }
        return $u;
    }

    /** Department scope helper for HOD actions: own department only (spec §5). */
    public static function requireHodDepartment(): int
    {
        self::requireRole('hod');
        $dept = self::$user['hod_department_id'] ?? 0;
        if ($dept <= 0) {
            Response::error('FORBIDDEN', 'No department is linked to your account.', 403);
        }
        return (int) $dept;
    }

    public static function sessionPayload(): array
    {
        $u = self::user();
        if ($u === null) {
            return ['authenticated' => false, 'csrf' => Csrf::token()];
        }
        $role = self::$effectiveRole;
        $data = [
            'authenticated' => true,
            'user' => [
                'id' => (int) $u['id'],
                'login_id' => $u['login_id'],
                'role' => $role,
                'base_role' => $u['role'],
                'full_name' => $u['full_name'],
                'email' => $u['email'],
                'phone' => $u['phone'],
                'must_change_password' => (bool) $u['must_change_password'],
                'avatar_url' => self::avatarUrl((int) $u['id']),
            ],
            'csrf' => Csrf::token(),
        ];
        if ($role === 'hod') {
            $data['user']['department_id'] = (int) ($u['hod_department_id'] ?? 0);
        }
        if ($role === 'instructor') {
            $instr = Database::row('SELECT department_id FROM instructors WHERE user_id = ?', 'i', [(int) $u['id']]);
            $data['user']['department_id'] = $instr ? (int) $instr['department_id'] : null;
        }
        if ($role === 'student') {
            $stu = Database::row('SELECT id, department_id FROM students WHERE user_id = ?', 'i', [(int) $u['id']]);
            $data['user']['student_pk'] = $stu ? (int) $stu['id'] : null;
            $data['user']['department_id'] = $stu ? (int) $stu['department_id'] : null;
        }
        return $data;
    }

    public static function avatarUrl(int $userId): ?string
    {
        $dir = App::storagePath('uploads/avatars');
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $path = $dir . '/user_' . $userId . '.' . $ext;
            if (is_file($path)) {
                return '/api/auth/avatar/' . $userId . '?v=' . filemtime($path);
            }
        }
        return null;
    }
}

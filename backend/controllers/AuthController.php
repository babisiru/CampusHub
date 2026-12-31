<?php
/**
 * Authentication: student self-registration (official list), login (with
 * lockout), logout, session, password change, temporary passwords.
 */
final class AuthController
{
    private const GENERIC_REGISTRATION_FAILURE =
        'Registration failed. Please check your details and try again.';

    /** POST /api/auth/register — only students register publicly (spec §4). */
    public function register(Request $req): void
    {
        Throttle::enforce('register:ip:' . $req->ip(), 10, 3600);

        $data = $req->body();
        $v = Validator::make()->input($data);
        $v->required('full_name', 'Full name')
          ->string('full_name', 3, 120, 'Full name')
          ->required('student_id', 'Student ID')
          ->string('student_id', 3, 32, 'Student ID')
          ->required('department_id', 'Department')
          ->required('year', 'Year')
          ->string('year', 1, 32, 'Year')
          ->required('section', 'Section')
          ->string('section', 1, 32, 'Section')
          ->required('gender', 'Gender')
          ->oneOf('gender', ['male', 'female', 'other'], 'Gender')
          ->required('phone', 'Phone number')
          ->pattern('phone', '/^\+?[0-9][0-9\s\-]{6,19}$/', 'Phone number is invalid.', 'Phone number')
          ->email('email', 'Email')
          ->required('password', 'Password')
          ->required('confirm_password', 'Confirm password');
        $v->check();

        $password = (string) $data['password'];
        $confirm = (string) $data['confirm_password'];
        $min = (int) (App::setting('password_min_length', '8') ?? 8);
        $fields = [];
        if (mb_strlen($password) < $min) {
            $fields['password'] = "Password must be at least $min characters.";
        }
        if ($password !== $confirm) {
            $fields['confirm_password'] = 'Passwords do not match.';
        }
        if ($fields) {
            throw new HttpError(422, 'VALIDATION_FAILED', reset($fields), $fields);
        }

        $loginId = strtoupper(trim((string) $data['student_id']));
        $pattern = App::setting('login_id_pattern', '^WCU[A-Z0-9]{6}$') ?? '^WCU[A-Z0-9]{6}$';
        if (!preg_match('~' . $pattern . '~u', $loginId)) {
            throw new HttpError(422, 'VALIDATION_FAILED',
                App::setting('login_id_pattern_hint') ?: 'Student ID format is invalid.',
                ['student_id' => App::setting('login_id_pattern_hint') ?: 'Student ID format is invalid.']);
        }

        $departmentId = (int) $data['department_id'];
        $year = trim((string) $data['year']);
        $section = trim((string) $data['section']);
        $gender = strtolower(trim((string) $data['gender']));
        $fullName = trim((string) $data['full_name']);
        $phone = preg_replace('/\s+/', '', (string) $data['phone']);
        $email = trim((string) ($data['email'] ?? ''));
        $email = $email === '' ? null : $email;

        try {
            $userId = Database::tx(function () use ($loginId, $departmentId, $year, $section, $gender, $fullName, $phone, $email, $password) {
                // official list: must exist AND department, year, section must match (spec §4)
                $listed = Database::row(
                    'SELECT id, department_id, year, section FROM official_student_list WHERE student_id = ? FOR UPDATE',
                    's',
                    [$loginId]
                );
                if ($listed === null || (int) $listed['department_id'] !== $departmentId) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }
                if (trim((string) ($listed['year'] ?? '')) !== '' && strcasecmp(trim((string) $listed['year']), $year) !== 0) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }
                if (trim((string) ($listed['section'] ?? '')) !== '' && strcasecmp(trim((string) $listed['section']), $section) !== 0) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }
                // no existing account for this ID
                $exists = Database::row('SELECT id FROM users WHERE login_id = ?', 's', [$loginId]);
                if ($exists !== null) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }
                $deptOk = Database::value('SELECT id FROM departments WHERE id = ?', 'i', [$departmentId]);
                if ($deptOk === null) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }
                // Use the same current-year sections offered by the registration form.
                $sec = Database::row(
                    "SELECT s.id AS section_id, b.id AS batch_id, b.academic_year_id
                     FROM sections s JOIN batches b ON b.id = s.batch_id
                     WHERE b.department_id = ? AND b.status = 'active'
                       AND b.academic_year_id = (
                           SELECT id FROM academic_years ORDER BY is_current DESC, starts_on DESC, id DESC LIMIT 1
                       ) AND LOWER(TRIM(s.name)) = LOWER(TRIM(?))
                     ORDER BY b.id DESC LIMIT 1",
                    'is', [$departmentId, $section]
                );
                if ($sec === null) {
                    throw new HttpError(409, 'REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE);
                }

                Database::exec(
                    'INSERT INTO users (login_id, password_hash, role, status, full_name, phone, email, created_by)
                     VALUES (?, ?, \'student\', \'active\', ?, ?, ?, NULL)',
                    'sssss',
                    [$loginId, password_hash($password, PASSWORD_DEFAULT), $fullName, $phone, $email]
                );
                $uid = Database::insertId();
                Database::exec(
                    'INSERT INTO students (user_id, department_id, year, section, gender) VALUES (?, ?, ?, ?, ?)',
                    'iisss',
                    [$uid, $departmentId, $year, $section, $gender]
                );
                $studentRowId = Database::insertId();
                // Place the student in the validated section.
                {
                    Database::exec(
                        "INSERT INTO student_section_placements (student_id, academic_year_id, batch_id, section_id, status, placed_by)
                         VALUES (?, ?, ?, ?, 'active', ?)",
                        'iiiii',
                        [$studentRowId, (int) $sec['academic_year_id'], (int) $sec['batch_id'], (int) $sec['section_id'], $uid]
                    );
                }
                return $uid;
            });
        } catch (HttpError $e) {
            // generic failure for every rejection reason (spec §4)
            Response::error('REGISTRATION_FAILED', self::GENERIC_REGISTRATION_FAILURE, 409);
        }

        Audit::log('register', 'users', $userId, ['login_id' => $loginId, 'department_id' => $departmentId]);
        Response::json([
            'registered' => true,
            'message' => 'Registration successful. You can sign in now.',
        ], 201);
    }

    /** POST /api/auth/login — students, instructors, HODs (admin rejected here). */
    public function login(Request $req): void
    {
        $loginId = strtoupper(trim($req->str('login_id')));
        $password = (string) $req->str('password');
        $ip = $req->ip();
        $ua = $req->userAgent();

        if ($loginId === '' || $password === '') {
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401);
        }
        if (Throttle::ipBlocked($ip)) {
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401);
        }

        // 1) check block BEFORE verifying the password (spec §6)
        if (Throttle::blockedUntil($loginId) !== null) {
            Throttle::recordFailure($loginId, $ip, $ua); // recorded, not counted
            Response::error('LOGIN_LOCKED',
                'Too many failed attempts. This login ID is locked for 24 hours.', 429);
        }

        $user = Database::row(
            'SELECT id, login_id, password_hash, role, status, full_name, must_change_password
             FROM users WHERE login_id = ?',
            's',
            [$loginId]
        );

        // constant-time-ish verification even when the user does not exist
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K3MYoukKs5cB'
            . 'T5P2h9pKvXkO0Wz3YdQm4e';
        $passwordOk = password_verify($password, $hash);

        if ($user === null || !$passwordOk) {
            $res = Throttle::recordFailure($loginId, $ip, $ua);
            if ($res['blocked']) {
                Response::error('LOGIN_LOCKED',
                    'Too many failed attempts. This login ID is locked for 24 hours.', 429);
            }
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401);
        }

        // status check (spec §4)
        if ($user['status'] !== 'active') {
            Throttle::recordSuccess($loginId, $ip, $ua); // credentials were correct
            Response::error('ACCOUNT_INACTIVE',
                'This account is not active. Please contact your administrator.', 403);
        }

        // the Administrator must use the separate admin login (spec §6)
        if ($user['role'] === 'admin') {
            Throttle::recordFailure($loginId, $ip, $ua);
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials.', 401);
        }

        Throttle::recordSuccess($loginId, $ip, $ua);
        Auth::establish($user, 'web');
        Audit::log('login', 'users', (int) $user['id'], ['login_id' => $loginId]);
        Response::json(Auth::sessionPayload());
    }

    /** POST /api/auth/logout */
    public function logout(Request $req): void
    {
        $uid = Auth::id();
        Auth::logout();
        if ($uid) {
            // audit after logout: actor id no longer in session → write directly
            Database::exec(
                'INSERT INTO audit_logs (actor_id, actor_role, action, entity, record_id, context, ip, created_at)
                 VALUES (?, NULL, \'logout\', \'users\', ?, NULL, ?, NOW())',
                'iis',
                [$uid, $uid, $_SERVER['REMOTE_ADDR'] ?? null]
            );
        }
        Response::json(['logged_out' => true]);
    }

    /** GET /api/auth/session */
    public function session(Request $req): void
    {
        Response::json(Auth::sessionPayload());
    }

    /** POST /api/auth/password — change own password (required after temp issue). */
    public function changePassword(Request $req): void
    {
        $user = Auth::requireUser();
        $current = (string) $req->str('current_password');
        $new = (string) $req->str('new_password');
        $confirm = (string) $req->str('confirm_password');

        $hash = Database::value('SELECT password_hash FROM users WHERE id = ?', 'i', [(int) $user['id']]);
        $fields = [];
        if (!password_verify($current, (string) $hash)) {
            $fields['current_password'] = 'Current password is incorrect.';
        }
        $min = (int) (App::setting('password_min_length', '8') ?? 8);
        if (mb_strlen($new) < $min) {
            $fields['new_password'] = "Password must be at least $min characters.";
        }
        if ($new !== $confirm) {
            $fields['confirm_password'] = 'Passwords do not match.';
        }
        if ($fields) {
            throw new HttpError(422, 'VALIDATION_FAILED', reset($fields), $fields);
        }

        Database::exec(
            'UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?',
            'si',
            [password_hash($new, PASSWORD_DEFAULT), (int) $user['id']]
        );
        Audit::log('password.change', 'users', (int) $user['id']);
        Response::json(['changed' => true]);
    }

    /**
     * POST /api/auth/temp-password — Admin for anyone, HOD for own students.
     * Returns the temporary password exactly once (spec §4).
     */
    public function issueTempPassword(Request $req): void
    {
        $actor = Auth::requireRole('hod', 'admin');
        $loginId = strtoupper(trim($req->str('login_id')));

        $target = Database::row(
            'SELECT id, login_id, role, status FROM users WHERE login_id = ?',
            's',
            [$loginId]
        );
        if ($target === null || $target['role'] === 'admin') {
            Response::error('NOT_FOUND', 'No account found for that ID.', 404);
        }

        if (Auth::role() === 'hod') {
            // HOD scope: only students of the HOD's own department
            if ($target['role'] !== 'student') {
                Response::error('FORBIDDEN', 'You can only reset passwords of your own students.', 403);
            }
            $dept = Auth::requireHodDepartment();
            $inDept = Database::value(
                'SELECT id FROM students WHERE user_id = ? AND department_id = ?',
                'ii',
                [(int) $target['id'], $dept]
            );
            if ($inDept === null) {
                Response::error('FORBIDDEN', 'You can only reset passwords of your own students.', 403);
            }
        }

        $temp = 'Temp' . bin2hex(random_bytes(4)); // 12 chars
        Database::exec(
            'UPDATE users SET password_hash = ?, must_change_password = 1, status = \'active\' WHERE id = ?',
            'si',
            [password_hash($temp, PASSWORD_DEFAULT), (int) $target['id']]
        );
        Audit::log('account.temp_password', 'users', (int) $target['id'], ['login_id' => $loginId]);
        Response::json([
            'login_id' => $loginId,
            'temporary_password' => $temp,
            'must_change_password' => true,
        ]);
    }

    /** POST /api/auth/avatar — allow any signed-in user to upload their profile image. */
    public function uploadAvatar(Request $req): void
    {
        $user = Auth::requireUser();
        $uid = (int) $user['id'];
        $file = $req->file('image');
        if (!$file || ($file['error'] ?? -1) !== UPLOAD_ERR_OK) {
            throw HttpError::badRequest('VALIDATION_FAILED', 'Please select an image file to upload.');
        }
        if ((int) $file['size'] > 7 * 1048576) {
            throw new HttpError(413, 'FILE_TOO_LARGE', 'Image must be 7 MB or smaller.');
        }
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($allowed[$ext])) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED', 'Only JPG, PNG, or WEBP images are allowed.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime !== $allowed[$ext] || !is_uploaded_file($file['tmp_name'])) {
            throw new HttpError(415, 'FILE_TYPE_NOT_ALLOWED', 'Image content does not match its extension.');
        }
        $dir = App::storagePath('uploads/avatars');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError(500, 'UPLOAD_FAILED', 'Could not create upload directory.');
        }
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $oldExt) {
            $old = $dir . '/user_' . $uid . '.' . $oldExt;
            if (is_file($old)) @unlink($old);
        }
        $dest = $dir . '/user_' . $uid . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            throw new HttpError(500, 'UPLOAD_FAILED', 'Could not save uploaded image.');
        }
        Audit::log('profile.avatar', 'users', $uid, []);
        Response::json(['avatar_url' => '/api/auth/avatar/' . $uid . '?v=' . time()]);
    }

    /** GET /api/auth/avatar/{id} — serve a user's profile image. */
    public function showAvatar(Request $req): void
    {
        $uid = (int) $req->param('id');
        if ($uid <= 0) throw HttpError::notFound('Avatar not found.');
        $dir = App::storagePath('uploads/avatars');
        $mimes = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        foreach ($mimes as $ext => $mime) {
            $path = $dir . '/user_' . $uid . '.' . $ext;
            if (is_file($path)) {
                header('Content-Type: ' . $mime);
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: public, max-age=3600');
                readfile($path);
                exit;
            }
        }
        throw HttpError::notFound('Avatar not found.');
    }
}

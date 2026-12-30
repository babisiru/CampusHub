<?php
/**
 * Administrator console authentication: password + 6-digit TOTP (or one-time
 * recovery code). No session exists until BOTH factors succeed (spec §6).
 */
final class AdminAuthController
{
    public function login(Request $req): void
    {
        $loginId = strtoupper(trim($req->str('login_id')));
        $password = (string) $req->str('password');
        $code = trim((string) $req->str('code'));
        $ip = $req->ip();
        $ua = $req->userAgent();

        if ($loginId === '' || $password === '' || $code === '') {
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials or authentication code.', 401);
        }
        if (Throttle::ipBlocked($ip)) {
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials or authentication code.', 401);
        }

        // block checked before verification, under locks (spec §6)
        if (Throttle::blockedUntil($loginId) !== null) {
            Throttle::recordFailure($loginId, $ip, $ua);
            Response::error('LOGIN_LOCKED',
                'Too many failed attempts. This login ID is locked for 24 hours.', 429);
        }

        $user = Database::row(
            'SELECT id, login_id, password_hash, role, status FROM users WHERE login_id = ?',
            's',
            [$loginId]
        );
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K3MYoukKs5cB'
            . 'T5P2h9pKvXkO0Wz3YdQm4e';
        $passwordOk = password_verify($password, $hash);

        // the admin login rejects everyone else, with the same generic error (spec §6)
        if ($user === null || !$passwordOk || $user['role'] !== 'admin' || $user['status'] !== 'active') {
            $res = Throttle::recordFailure($loginId, $ip, $ua);
            if ($res['blocked']) {
                Response::error('LOGIN_LOCKED',
                    'Too many failed attempts. This login ID is locked for 24 hours.', 429);
            }
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials or authentication code.', 401);
        }

        $mfa = Database::row(
            'SELECT secret_encrypted, algo, digits, period, last_code_window FROM admin_mfa WHERE user_id = ?',
            'i',
            [(int) $user['id']]
        );
        if ($mfa === null) {
            // MFA never enrolled → treat as generic failure (spec: no bypass)
            $res = Throttle::recordFailure($loginId, $ip, $ua);
            if ($res['blocked']) {
                Response::error('LOGIN_LOCKED',
                    'Too many failed attempts. This login ID is locked for 24 hours.', 429);
            }
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials or authentication code.', 401);
        }

        $matchedCounter = null;
        $usedRecovery = false;
        if (preg_match('/^\d{6}$/', $code)) {
            try {
                $secret = Tfa::decrypt($mfa['secret_encrypted']);
                $matchedCounter = Tfa::verify($secret, $code, (int) $mfa['period']);
            } catch (RuntimeException) {
                $matchedCounter = null;
            }
            // reject reused codes (spec §6)
            if ($matchedCounter !== null && $mfa['last_code_window'] !== null
                && (int) $mfa['last_code_window'] === $matchedCounter) {
                $matchedCounter = null;
            }
        } else {
            $usedRecovery = Tfa::consumeRecoveryCode((int) $user['id'], $code) !== null;
        }

        if ($matchedCounter === null && !$usedRecovery) {
            // wrong codes count toward the login limit (spec §6)
            $res = Throttle::recordFailure($loginId, $ip, $ua);
            if ($res['blocked']) {
                Response::error('LOGIN_LOCKED',
                    'Too many failed attempts. This login ID is locked for 24 hours.', 429);
            }
            Response::error('INVALID_CREDENTIALS', 'Invalid credentials or authentication code.', 401);
        }

        if ($matchedCounter !== null) {
            Database::exec(
                'UPDATE admin_mfa SET last_code_window = ? WHERE user_id = ?',
                'ii',
                [$matchedCounter, (int) $user['id']]
            );
        }

        Throttle::recordSuccess($loginId, $ip, $ua);
        Auth::establish($user, 'admin');
        Audit::log('login', 'users', (int) $user['id'],
            ['login_id' => $loginId, 'via' => $usedRecovery ? 'recovery_code' : 'totp']);
        Response::json(Auth::sessionPayload());
    }

    public function logout(Request $req): void
    {
        $uid = Auth::id();
        Auth::logout();
        if ($uid) {
            Database::exec(
                'INSERT INTO audit_logs (actor_id, actor_role, action, entity, record_id, context, ip, created_at)
                 VALUES (?, \'admin\', \'logout\', \'users\', ?, NULL, ?, NOW())',
                'iis',
                [$uid, $uid, $_SERVER['REMOTE_ADDR'] ?? null]
            );
        }
        Response::json(['logged_out' => true]);
    }

    public function session(Request $req): void
    {
        Response::json(Auth::sessionPayload());
    }
}

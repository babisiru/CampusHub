<?php
/** Route middleware: session auth, CSRF. Role/scope checks live in controllers. */
final class Middleware
{
    public static function run(string $name, Request $req): void
    {
        switch ($name) {
            case 'auth':
                Auth::requireUser();
                break;

            case 'admin':
                // Administrator console requests: role checked on EVERY admin request (spec §6)
                Auth::requireRole('admin');
                break;

            case 'staff':
                Auth::requireRole('instructor', 'hod', 'admin');
                break;

            case 'hod':
                Auth::requireRole('hod', 'admin');
                break;

            case 'student':
                Auth::requireRole('student');
                break;

            case 'csrf':
                Csrf::validate($req);
                break;

            default:
                throw new HttpError(500, 'MIDDLEWARE_UNKNOWN', 'Unknown middleware.');
        }
        self::mustChangeGate($req);
    }

    /**
     * After a temporary password is issued, the user must change it at next
     * login (spec §4): only session/password/logout stay reachable.
     */
    private static function mustChangeGate(Request $req): void
    {
        $user = Auth::user();
        if ($user === null || !$user['must_change_password']) return;
        $allowed = ['/api/auth/session', '/api/auth/password', '/api/auth/logout'];
        if (!in_array($req->path, $allowed, true)) {
            Response::error('PASSWORD_CHANGE_REQUIRED',
                'You must change your temporary password before continuing.', 403);
        }
    }
}

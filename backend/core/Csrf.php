<?php
/** Per-session CSRF token (double-submit header pattern). */
final class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    public static function rotate(): void
    {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public static function validate(Request $req): void
    {
        $sent = $req->header('X-CSRF-Token') ?? '';
        $have = $_SESSION['csrf'] ?? '';
        if ($sent === '' || $have === '' || !hash_equals($have, $sent)) {
            Response::error('CSRF_INVALID', 'Security token mismatch. Please reload the page and try again.', 419);
        }
    }
}

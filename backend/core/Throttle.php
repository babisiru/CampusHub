<?php
/**
 * Login lockout (spec §6) + generic fixed-window rate limits.
 * - 5 failed attempts (password wrong) per login_id in a rolling 24 h → block 24 h
 * - block checked BEFORE password verification, under row locks
 * - blocked requests are recorded but never counted as failures
 * - never auto-blocks by IP; attempts kept 45 days (cleanup script)
 */
final class Throttle
{
    public const MAX_FAILURES = 5;
    public const BLOCK_HOURS = 24;
    public const FAILURE_WINDOW_HOURS = 24;

    /** Returns blocked_until (datetime string) if the login_id is currently locked. */
    public static function blockedUntil(string $loginId): ?string
    {
        $row = Database::row(
            'SELECT blocked_until FROM login_throttle_state WHERE login_id = ?',
            's',
            [$loginId]
        );
        if ($row && $row['blocked_until'] !== null && strtotime($row['blocked_until']) > time()) {
            return $row['blocked_until'];
        }
        return null;
    }

    /**
     * Atomically record a failed attempt; lock if the rolling window reached the limit.
     * Runs in its own transaction with a row lock on login_throttle_state.
     * @return array{blocked:bool, failures:int}
     */
    public static function recordFailure(string $loginId, string $ip, ?string $ua): array
    {
        return Database::tx(function () use ($loginId, $ip, $ua) {
            // lock (create-if-missing) the throttle row — serialises concurrent failures
            Database::exec(
                'INSERT IGNORE INTO login_throttle_state (login_id) VALUES (?)',
                's',
                [$loginId]
            );
            $state = Database::row(
                'SELECT blocked_until FROM login_throttle_state WHERE login_id = ? FOR UPDATE',
                's',
                [$loginId]
            );

            $alreadyBlocked = $state && $state['blocked_until'] !== null && strtotime($state['blocked_until']) > time();

            Database::exec(
                'INSERT INTO login_attempts (login_id, success, blocked, ip, user_agent, attempted_at)
                 VALUES (?, 0, ?, ?, ?, NOW())',
                'siss',
                [$loginId, $alreadyBlocked ? 1 : 0, $ip, $ua]
            );

            if ($alreadyBlocked) {
                // blocked requests do not count as failures
                return ['blocked' => true, 'failures' => 0];
            }

            $failures = (int) Database::value(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE login_id = ? AND success = 0 AND blocked = 0
                   AND attempted_at > (NOW() - INTERVAL " . self::FAILURE_WINDOW_HOURS . " HOUR)
                   AND attempted_at >= (SELECT COALESCE(blocked_until, updated_at)
                                        FROM login_throttle_state WHERE login_id = ?)",
                'ss',
                [$loginId, $loginId]
            );

            if ($failures >= self::MAX_FAILURES) {
                Database::exec(
                    'UPDATE login_throttle_state SET blocked_until = (NOW() + INTERVAL ' . self::BLOCK_HOURS . ' HOUR) WHERE login_id = ?',
                    's',
                    [$loginId]
                );
                return ['blocked' => true, 'failures' => $failures];
            }
            return ['blocked' => false, 'failures' => $failures];
        });
    }

    public static function recordSuccess(string $loginId, string $ip, ?string $ua): void
    {
        Database::exec(
            'INSERT INTO login_attempts (login_id, success, blocked, ip, user_agent, attempted_at)
             VALUES (?, 1, 0, ?, ?, NOW())',
            'sss',
            [$loginId, $ip, $ua]
        );
    }

    /** Authorized staff unlock (HOD for own students, admin for anyone) + audit. */
    public static function unlock(string $loginId): void
    {
        Database::exec(
            'UPDATE login_throttle_state SET blocked_until = NULL, updated_at = NOW() WHERE login_id = ?',
            's',
            [$loginId]
        );
    }

    /**
     * Fixed-window rate limit. Returns true if the request is allowed.
     * @return bool allowed
     */
    public static function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $windowStart = date('Y-m-d H:i:s', time() - (time() % $windowSeconds));
        Database::exec(
            'INSERT INTO rate_limits (bucket_key, window_start, hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
            'ss',
            [$bucket, $windowStart]
        );
        $hits = (int) Database::value(
            'SELECT hits FROM rate_limits WHERE bucket_key = ? AND window_start = ?',
            'ss',
            [$bucket, $windowStart]
        );
        return $hits <= $limit;
    }

    public static function enforce(string $bucket, int $limit, int $windowSeconds): void
    {
        if (!self::hit($bucket, $limit, $windowSeconds)) {
            Response::error('RATE_LIMITED', 'Too many requests. Please try again later.', 429);
        }
    }

    /** Manually block an IP (admin action, audited upstream). */
    public static function blockIp(string $ip, ?string $reason, ?int $createdBy, ?string $expiresAt): void
    {
        Database::exec(
            'INSERT INTO ip_blocks (ip, reason, created_by, expires_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), expires_at = VALUES(expires_at)',
            'ssis',
            [$ip, $reason, $createdBy, $expiresAt]
        );
    }

    public static function ipBlocked(string $ip): bool
    {
        $row = Database::row(
            'SELECT id FROM ip_blocks WHERE ip = ? AND (expires_at IS NULL OR expires_at > NOW())',
            's',
            [$ip]
        );
        return $row !== null;
    }
}

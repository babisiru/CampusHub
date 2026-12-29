<?php
/**
 * TOTP (RFC 6238) + encrypted secret storage + recovery codes.
 * Pure PHP — no external libraries.
 */
final class Tfa
{
    /** 160-bit base32 secret (RFC 4648 alphabet, no padding). */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= $alphabet[bindec($chunk)];
        }
        return $out;
    }

    public static function base32Decode(string $str): string|false
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $str = strtoupper(rtrim($str, '='));
        $bits = '';
        foreach (str_split($str) as $c) {
            $pos = strpos($alphabet, $c);
            if ($pos === false) return false;
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) < 8) break;
            $out .= chr((int) bindec($byte));
        }
        return $out;
    }

    /** Current (or timestamped) TOTP code. */
    public static function code(string $secret, ?int $at = null, int $period = 30, int $digits = 6): string
    {
        $at ??= time();
        $counter = intdiv($at, $period);
        $key = self::base32Decode($secret);
        if ($key === false) return '';
        $binCounter = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hmac = hash_hmac('sha1', $binCounter, $key, true);
        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
        $slice = substr($hmac, $offset, 4);
        $value = (unpack('N', $slice)[1] & 0x7FFFFFFF) % (10 ** $digits);
        return str_pad((string) $value, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verify a user-supplied code against ±1 time step.
     * @return int|null matched counter (for replay protection) or null
     */
    public static function verify(string $secret, string $code, int $period = 30): ?int
    {
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) return null;
        $counter = intdiv(time(), $period);
        foreach ([$counter - 1, $counter, $counter + 1] as $c) {
            if ($c < 0) continue;
            if (hash_equals(self::code($secret, $c * $period, $period), $code)) {
                return $c;
            }
        }
        return null;
    }

    /** AES-256-GCM encryption for the authenticator secret (spec §6). */
    public static function encrypt(string $plain): string
    {
        $key = self::appKey();
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) throw new RuntimeException('Encryption failed.');
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $payload): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < 29) throw new RuntimeException('Invalid payload.');
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ct = substr($raw, 28);
        $pt = openssl_decrypt($ct, 'aes-256-gcm', self::appKey(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($pt === false) throw new RuntimeException('Decryption failed.');
        return $pt;
    }

    private static function appKey(): string
    {
        $k = App::config()['app']['key'];
        if ($k === '') {
            throw new RuntimeException('CH_APP_KEY is not configured (32-byte base64 key required).');
        }
        $raw = base64_decode($k, true);
        if ($raw !== false && strlen($raw) === 32) return $raw;
        return hash('sha256', $k, true); // fall back to derived key
    }

    public static function otpauthUri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=6&period=30';
    }

    /** @return string[] 10 one-time recovery codes (plaintext, shown once) */
    public static function createRecoveryCodes(int $userId): array
    {
        $codes = [];
        for ($i = 0; $i < 10; $i++) {
            $code = strtoupper(substr(bin2hex(random_bytes(5)), 0, 10));
            Database::exec(
                'INSERT INTO admin_recovery_codes (user_id, code_hash, created_at) VALUES (?, ?, NOW())',
                'is',
                [$userId, password_hash($code, PASSWORD_DEFAULT)]
            );
            $codes[] = $code;
        }
        return $codes;
    }

    /** @return int|null recovery-code row id when consumed */
    public static function consumeRecoveryCode(int $userId, string $code): ?int
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $code) ?? '');
        if ($code === '') return null;
        $rows = Database::rows(
            'SELECT id, code_hash FROM admin_recovery_codes WHERE user_id = ? AND used_at IS NULL',
            'i',
            [$userId]
        );
        foreach ($rows as $r) {
            if (password_verify($code, $r['code_hash'])) {
                Database::exec('UPDATE admin_recovery_codes SET used_at = NOW() WHERE id = ?', 'i', [(int) $r['id']]);
                return (int) $r['id'];
            }
        }
        return null;
    }
}

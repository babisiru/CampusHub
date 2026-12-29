<?php
/**
 * CampusHub configuration.
 * All secrets come from environment variables — no real credentials ship
 * in this file (see README → Configuration).
 */
return [
    'env' => getenv('CH_ENV') ?: 'development',   // development | production

    'db' => [
        'host'   => getenv('CH_DB_HOST') ?: '127.0.0.1',
        'port'   => (int) (getenv('CH_DB_PORT') ?: 3306),
        'socket' => getenv('CH_DB_SOCKET') ?: '',   // used when set (XAMPP/socket mode)
        'name'   => getenv('CH_DB_NAME') ?: 'campushub_db',
        'user'   => getenv('CH_DB_USER') ?: 'campushub',
        'pass'   => getenv('CH_DB_PASS') !== false ? getenv('CH_DB_PASS') : '',
        'charset'=> 'utf8mb4',
    ],

    'app' => [
        'name'                        => 'CampusHub',
        'institution'                 => 'Wachemo University',
        // 32-byte key, base64 — required for admin TOTP encryption.
        // Generate: php -r "echo base64_encode(random_bytes(32));"
        'key'                         => getenv('CH_APP_KEY') ?: '',
        'timezone'                    => 'Africa/Addis_Ababa',
        'session_name'                => 'campushub_session',
        'session_idle_minutes'        => 480,   // regular users
        'admin_session_idle_minutes'  => 15,    // Administrator (spec §6)
        'cookie_secure'               => (getenv('CH_COOKIE_SECURE') === '1'), // true behind HTTPS
        'storage_path'                => dirname(__DIR__) . '/storage',
    ],
];

<?php
/** Application bootstrap: config, timezone, autoload-ish requires. */
final class App
{
    private static ?array $config = null;

    public static function boot(): void
    {
        if (self::$config !== null) return;
        self::$config = require dirname(__DIR__) . '/config/config.php';
        date_default_timezone_set(self::$config['app']['timezone']);
        mb_internal_encoding('UTF-8');
    }

    public static function config(): array
    {
        self::boot();
        return self::$config;
    }

    public static function setting(string $key, ?string $default = null): ?string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (Database::rows('SELECT setting_key, setting_value FROM system_settings') as $r) {
                $cache[$r['setting_key']] = $r['setting_value'];
            }
        }
        return $cache[$key] ?? $default;
    }

    public static function isProduction(): bool
    {
        return self::config()['env'] === 'production';
    }

    public static function storagePath(string $sub = ''): string
    {
        $p = self::config()['app']['storage_path'];
        return $sub === '' ? $p : $p . '/' . ltrim($sub, '/');
    }
}

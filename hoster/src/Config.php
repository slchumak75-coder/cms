<?php
declare(strict_types=1);

/**
 * Application settings for the PHP deployment.
 *
 * The real config.php and database.php files are intentionally not committed.
 * Environment variables can be used instead when the hosting panel supports
 * them. No credentials are stored in this file.
 */
final class Config
{
    private static ?array $values = null;

    public static function all(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }

        $defaults = [
            'app' => [
                'name' => 'СТРОЙМАРКЕТ',
                'base_url' => self::env('PUBLIC_BASE_URL', ''),
                'secret_key' => self::env('CMS_SECRET_KEY', ''),
            ],
            'database' => [
                'driver' => self::env('CMS_DB_DRIVER', 'mysql'),
                'host' => self::env('CMS_DB_HOST', 'localhost'),
                'port' => self::env('CMS_DB_PORT', '3306'),
                'name' => self::env('CMS_DB_NAME', 'cms_catalog'),
                'username' => self::env('CMS_DB_USER', 'cms_user'),
                'password' => self::env('CMS_DB_PASSWORD', ''),
                'path' => self::env('CMS_DB_PATH', dirname(__DIR__) . '/storage/cms.sqlite'),
            ],
            'admin' => [
                'auth_required' => self::env('CMS_ADMIN_AUTH_REQUIRED', '1') !== '0',
                'password' => self::env('CMS_ADMIN_PASSWORD', ''),
                'password_hash' => self::env('CMS_ADMIN_PASSWORD_HASH', ''),
            ],
            'security' => [
                'csrf_enabled' => self::env('CMS_CSRF_ENABLED', '1') !== '0',
            ],
            'mail' => [
                'host' => self::env('CMS_SMTP_HOST', ''),
                'port' => self::env('CMS_SMTP_PORT', '587'),
                'username' => self::env('CMS_SMTP_USER', ''),
                'password' => self::env('CMS_SMTP_PASSWORD', ''),
                'from' => self::env('CMS_MAIL_FROM', ''),
            ],
            'contacts' => [
                'phone' => self::env('CMS_CONTACT_PHONE', '+375 29 122-81-19'),
                'viber' => self::env('CMS_CONTACT_VIBER', ''),
                'telegram' => self::env('CMS_CONTACT_TELEGRAM', ''),
                'sms' => self::env('CMS_CONTACT_SMS', ''),
            ],
            'payment' => [
                'erip_enabled' => false,
            ],
            'cron' => [
                'cleanup_key' => self::env('CMS_CRON_CLEANUP_KEY', ''),
            ],
        ];

        $localFile = dirname(__DIR__) . '/config/config.php';
        $local = is_file($localFile) ? require $localFile : [];
        if (!is_array($local)) {
            $local = [];
        }
        $databaseFile = dirname(__DIR__) . '/config/database.php';
        $database = is_file($databaseFile) ? require $databaseFile : [];
        if (is_array($database)) {
            // The legacy database.php remains supported during migration.
            $local['database'] = array_replace($local['database'] ?? [], $database);
        }

        $values = array_replace_recursive($defaults, $local);
        if (isset($values['database']['database']) && is_string($values['database']['database']) && $values['database']['database'] !== '' && !isset($local['database']['name'])) {
            $values['database']['name'] = $values['database']['database'];
        }
        $environment = [
            'app.base_url' => 'PUBLIC_BASE_URL',
            'app.secret_key' => 'CMS_SECRET_KEY',
            'database.driver' => 'CMS_DB_DRIVER',
            'database.host' => 'CMS_DB_HOST',
            'database.port' => 'CMS_DB_PORT',
            'database.name' => 'CMS_DB_NAME',
            'database.username' => 'CMS_DB_USER',
            'database.password' => 'CMS_DB_PASSWORD',
            'database.path' => 'CMS_DB_PATH',
            'admin.password' => 'CMS_ADMIN_PASSWORD',
            'admin.password_hash' => 'CMS_ADMIN_PASSWORD_HASH',
            'cron.cleanup_key' => 'CMS_CRON_CLEANUP_KEY',
        ];
        foreach ($environment as $path => $name) {
            $value = getenv($name);
            if ($value !== false) {
                self::set($values, $path, $value);
            }
        }
        $authRequired = getenv('CMS_ADMIN_AUTH_REQUIRED');
        if ($authRequired !== false) {
            $values['admin']['auth_required'] = $authRequired !== '0';
        }
        $csrfEnabled = getenv('CMS_CSRF_ENABLED');
        if ($csrfEnabled !== false) {
            $values['security']['csrf_enabled'] = $csrfEnabled !== '0';
        }
        self::$values = $values;
        return self::$values;
    }

    public static function get(string $path, $default = null)
    {
        $value = self::all();
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    public static function database(): array
    {
        return self::get('database', []);
    }

    public static function secretKey(): string
    {
        $key = (string)self::get('app.secret_key', '');
        if ($key !== '') {
            return $key;
        }
        // A file-backed SQLite database is explicitly a local-development
        // mode. MySQL must have a real secret configured before deployment.
        if ((string)self::get('database.driver', 'mysql') === 'sqlite') {
            return 'local-php-storefront-development-only';
        }
        throw new RuntimeException('Настройте CMS_SECRET_KEY или app.secret_key в config/config.php.');
    }

    public static function publicBaseUrl(): string
    {
        return rtrim((string)self::get('app.base_url', ''), '/');
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);
        return $value === false ? $default : $value;
    }

    private static function set(array &$values, string $path, $value): void
    {
        $parts = explode('.', $path);
        $last = array_pop($parts);
        $target = &$values;
        foreach ($parts as $part) {
            if (!isset($target[$part]) || !is_array($target[$part])) {
                $target[$part] = [];
            }
            $target = &$target[$part];
        }
        $target[$last] = $value;
    }
}

<?php
declare(strict_types=1);

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Product.php';
require_once __DIR__ . '/Unicode.php';
require_once __DIR__ . '/Schema.php';

final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $config = Config::database();
        $driver = strtolower((string)($config['driver'] ?? 'mysql'));
        if ($driver === 'sqlite') {
            $path = (string)($config['path'] ?? ':memory:');
            if ($path !== ':memory:') {
                $directory = dirname($path);
                if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                    throw new RuntimeException('Не удалось создать каталог для SQLite-базы.');
                }
            }
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            if (method_exists($pdo, 'sqliteCreateFunction')) {
                $pdo->sqliteCreateFunction('CASEFOLD', static function ($value): string {
                    return Unicode::casefold((string)($value ?? ''));
                }, 1);
            }
        } else {
            $host = (string)($config['host'] ?? 'localhost');
            $port = (string)($config['port'] ?? '3306');
            $name = (string)($config['name'] ?? '');
            $user = (string)($config['username'] ?? '');
            $password = (string)($config['password'] ?? '');
            if ($name === '' || $user === '') {
                throw new RuntimeException('Настройте config/database.php или переменные CMS_DB_* перед запуском.');
            }
            $pdo = new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec('SET NAMES utf8mb4');
        }

        self::$connection = $pdo;
        Schema::ensure($pdo);
        return self::$connection;
    }

    public static function driver(): string
    {
        return strtolower((string)(Config::database()['driver'] ?? 'mysql'));
    }

    /** Used by isolated local tests; production code does not call this. */
    public static function resetForTests(): void
    {
        self::$connection = null;
    }
}

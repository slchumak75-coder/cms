<?php
declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $configFile = dirname(__DIR__) . '/config/database.php';
        $config = is_file($configFile) ? require $configFile : [];
        if (!is_array($config)) {
            $config = [];
        }

        $host = getenv('CMS_DB_HOST') ?: ($config['host'] ?? 'localhost');
        $port = getenv('CMS_DB_PORT') ?: ($config['port'] ?? '3306');
        $name = getenv('CMS_DB_NAME') ?: ($config['database'] ?? '');
        $user = getenv('CMS_DB_USER') ?: ($config['username'] ?? '');
        $password = getenv('CMS_DB_PASSWORD') ?: ($config['password'] ?? '');

        if ($name === '' || $user === '') {
            throw new RuntimeException('Настройте config/database.php или переменные CMS_DB_* перед запуском.');
        }

        $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
        self::$connection = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::$connection->exec('SET NAMES utf8mb4');
        return self::$connection;
    }
}

<?php

declare(strict_types=1);
require_once __DIR__ . '/../app.php';

final class Database
{
    public static function connect(): PDO
    {
        $production = appEnv('APP_ENV', 'local') === 'production';
        $host = appEnv('DB_HOST', $production ? '' : '127.0.0.1');
        $port = appEnv('DB_PORT', $production ? '' : '3306');
        $name = appEnv('DB_NAME', $production ? '' : 'webstart');
        $user = appEnv('DB_USER', $production ? '' : 'root');
        $password = appEnv('DB_PASSWORD', '');
        try {
            if (!is_string($host) || !preg_match('/^[A-Za-z0-9_.:-]+$/D', $host)
                || !is_string($port) || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535
                || !is_string($name) || !preg_match('/^[A-Za-z0-9_-]+$/D', $name)
                || !is_string($user) || $user === '' || ($production && $password === '')) {
                throw new RuntimeException('Invalid database configuration');
            }
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET time_zone = '+00:00'");
            return $pdo;
        } catch (Throwable $error) {
            appLog('Database connection failed', ['type' => get_class($error)]);
            // Do not expose DSN, credentials or the driver's exception message.
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Database connection unavailable; check private configuration.\n");
                exit(1);
            }
            http_response_code(503);
            exit('Сервис временно недоступен. Попробуйте позже.');
        }
    }
}

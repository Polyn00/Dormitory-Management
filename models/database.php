<?php
require_once __DIR__ . '/../settings/database.php';
require_once __DIR__ . '/dorm_date.php';

date_default_timezone_set(DormDate::TIME_ZONE);

class Database {
    private static ?PDO $conn = null;

    public static function connect(): PDO {
        if (self::$conn === null) {
            $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            self::$conn = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            self::$conn->exec('SET SESSION time_zone = ' . self::$conn->quote(DormDate::SQL_TIME_ZONE));
        }
        return self::$conn;
    }
}

<?php
/**
 * config/db.php: one shared database connection for the whole system.
 * Database: internationalization_management
 */

// Philippine time everywhere (XAMPP's PHP defaults to UTC)
date_default_timezone_set('Asia/Manila');

if (!function_exists('db')) {

    function db(): PDO {

        static $pdo = null;

        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $host = '127.0.0.1';
        $port = 3306;
        $db   = 'internationalization_management';
        $user = 'root';
        $pass = '';

        try {
            $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4";

            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => true,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            // NOW() and created_at in Philippine time too, so saved times match the pages
            $pdo->exec("SET time_zone = '+08:00'");

            return $pdo;

        } catch (PDOException $e) {
            // The real reason goes to the PHP error log (C:\xampp\php\logs\php_error_log),
            // not to the screen, so visitors never see server details.
            error_log('Database connection failed: ' . $e->getMessage());
            http_response_code(503);
            die('The system is temporarily unavailable. Please try again in a few minutes.');
        }
    }
}
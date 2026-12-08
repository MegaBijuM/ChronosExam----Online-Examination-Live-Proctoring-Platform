<?php
// includes/db.php

// Single source of truth for time. Without this PHP falls back to the php.ini zone (XAMPP default is NOT India time)
// while MySQL uses the OS zone, so scheduled exam start times were compared against the wrong clock.
// Override with the CHRONOS_TZ environment variable if your institution is in another zone.
date_default_timezone_set(getenv('CHRONOS_TZ') ?: 'Asia/Kolkata');

$host     = getenv('CHRONOS_DB_HOST') ?: 'localhost';
$dbname   = getenv('CHRONOS_DB_NAME') ?: 'chronosexam_test';
$username = getenv('CHRONOS_DB_USER') ?: 'root';
$password = getenv('CHRONOS_DB_PASS') !== false ? getenv('CHRONOS_DB_PASS') : '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    error_log("ChronosExam DB Connection Failed: " . $e->getMessage());
    http_response_code(500);
    die("Service temporarily unavailable. Please contact the system administrator.");
}

// Keep MySQL NOW()/CURDATE() on the same clock as PHP
try { $pdo->exec("SET time_zone = '" . date('P') . "'"); } catch (PDOException $e) {}

// Global CSRF helper functions
if (!function_exists('chronos_csrf_token')) {
    function chronos_csrf_token(): string {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    function chronos_verify_csrf(?string $token): bool {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return !empty($_SESSION['csrf_token']) && !empty($token) && hash_equals($_SESSION['csrf_token'], $token);
    }
}
?>
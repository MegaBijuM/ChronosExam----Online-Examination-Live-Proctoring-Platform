<?php
session_start();
// Log user logout event if user was authenticated
if (isset($_SESSION['user_id'])) {
    require_once 'includes/db.php';
    require_once 'includes/device_lock.php';
    if (($_SESSION['role'] ?? '') === 'student') { chronos_device_lock_release($pdo, intval($_SESSION['user_id'])); }
    try {
        $logStmt = $pdo->prepare("INSERT INTO auth_logs (user_id, role, action, timestamp) VALUES (:uid, :role, 'logout', NOW())");
        $logStmt->execute([
            ':uid' => strval($_SESSION['user_id']),
            ':role' => strval($_SESSION['role'] ?? 'unknown')
        ]);
    } catch (PDOException $e) {}
}

// Remove all session variables
session_unset();
// Destroy the session completely
session_destroy();

// Redirect back to the login page
header("Location: login.php");
exit;
?>
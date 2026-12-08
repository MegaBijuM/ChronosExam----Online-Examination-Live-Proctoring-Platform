<?php
session_start();
require 'includes/db.php';
require_once 'includes/device_lock.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$ip_address = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$username   = trim($_POST['username'] ?? '');
$password   = $_POST['password'] ?? '';
$role       = trim($_POST['role'] ?? '');

// One browser = one signed-in account. A second login must not silently replace the first one
// (e.g. a teacher logging in on the same browser while a student is in the middle of an exam).
if (!empty($_SESSION['user_id']) && !empty($_SESSION['role'])) {
    echo json_encode(['status' => 'error', 'message' => 'Another account (' . htmlspecialchars((string)($_SESSION['username'] ?? ''), ENT_QUOTES, 'UTF-8') . ' - ' . $_SESSION['role'] . ') is already signed in on this browser. Please log out first, or use a different browser / private window.']);
    exit;
}

// Session-based Rate Limiting (max 5 failed attempts per 5 minutes)
$_SESSION['login_attempts'] = $_SESSION['login_attempts'] ?? [];
$_SESSION['login_attempts'] = array_filter($_SESSION['login_attempts'], fn($ts) => $ts > (time() - 300));

if (count($_SESSION['login_attempts']) >= 5) {
    echo json_encode(['status' => 'error', 'message' => 'Too many failed login attempts. Please wait 5 minutes and try again.']);
    exit;
}

// Persistent DB Login Throttling (check within last 5 minutes)
try {
    $throttleStmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM login_attempts 
        WHERE (ip_address = :ip OR username = :u) 
          AND attempted_at > NOW() - INTERVAL 5 MINUTE
    ");
    $throttleStmt->execute([':ip' => $ip_address, ':u' => $username]);
    if (intval($throttleStmt->fetchColumn()) >= 5) {
        echo json_encode(['status' => 'error', 'message' => 'Too many failed login attempts. Please wait 5 minutes and try again.']);
        exit;
    }
} catch (PDOException $e) {}

if ($username === '' || $password === '' || !in_array($role, ['student', 'teacher', 'admin'], true)) {
    echo json_encode(['status' => 'error', 'message' => 'All fields are required.']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT user_id, username, password, status, class_id, must_change_password 
        FROM users 
        WHERE (username = :u1 OR reg_no = :u2 OR email = :u3) AND role = :role 
        LIMIT 1
    ");
    $stmt->execute([':u1' => $username, ':u2' => $username, ':u3' => $username, ':role' => $role]);
    $user = $stmt->fetch();

    if (!$user) {
        $_SESSION['login_attempts'][] = time();
        try {
            $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (:ip, :u, NOW())")
                ->execute([':ip' => $ip_address, ':u' => $username]);
        } catch (PDOException $e) {}
        $notFoundMsg = ($role === 'student')
            ? 'Invalid Register Number or Password.'
            : 'Invalid username, password, or role selected.';
        echo json_encode(['status' => 'error', 'message' => $notFoundMsg]);
        exit;
    }

    if (in_array(strtolower($user['status'] ?? ''), ['blocked', 'deactive'], true)) {
        echo json_encode(['status' => 'error', 'message' => 'Your account has been BLOCKED by the Administrator. Access denied.']);
        exit;
    }

    // Strict bcrypt verification only
    if (empty($user['password']) || !password_verify($password, $user['password'])) {
        $_SESSION['login_attempts'][] = time();
        try {
            $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (:ip, :u, NOW())")
                ->execute([':ip' => $ip_address, ':u' => $username]);
        } catch (PDOException $e) {}
        echo json_encode(['status' => 'error', 'message' => 'Invalid password.']);
        exit;
    }

    // Upgrade hash cost if needed
    if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
        try {
            $pdo->prepare("UPDATE users SET password = :p WHERE user_id = :id")
                ->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $user['user_id']]);
        } catch (PDOException $e) {
            error_log("Password rehash failed: " . $e->getMessage());
        }
    }

    // One active device per student
    if ($role === 'student') {
        chronos_device_lock_ensure($pdo);
        if (chronos_device_lock_busy($pdo, $user['user_id'])) {
            echo json_encode(['status' => 'error', 'message' => 'This account is already signed in on another device. Log out there first, or wait about 2 minutes after that device is closed.']);
            exit;
        }
    }

    // Clear failed attempts in session & DB, and regenerate session ID to prevent session fixation
    $_SESSION['login_attempts'] = [];
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address = :ip OR username = :u OR username = :u2")
            ->execute([':ip' => $ip_address, ':u' => $username, ':u2' => $user['username']]);
    } catch (PDOException $e) {}
    session_regenerate_id(true);

    $_SESSION['user_id']              = intval($user['user_id']);
    $_SESSION['username']             = $user['username'];
    $_SESSION['role']                 = $role;
    $_SESSION['class_id']             = $user['class_id'] ?? null;
    $_SESSION['must_change_password'] = intval($user['must_change_password'] ?? 0);
    if ($role === 'student') { chronos_device_lock_claim($pdo, intval($user['user_id'])); }

    try {
        $logStmt = $pdo->prepare("INSERT INTO auth_logs (user_id, role, action, timestamp) VALUES (:uid, :role, 'login', NOW())");
        $logStmt->execute([':uid' => strval($user['user_id']), ':role' => $role]);
    } catch (PDOException $e) {
        error_log("Auth log insert failed: " . $e->getMessage());
    }

    if ($role === 'student') {
        require_once 'includes/notification_helper.php';
        checkScheduledExam7DayReminders($pdo, $user['user_id']);
    }

    $redirect = match ($role) {
        'admin'   => 'admin_dashboard.php',
        'teacher' => 'teacher_dashboard.php',
        default   => 'student_dashboard.php',
    };

    echo json_encode([
        'status'   => 'success',
        'message'  => 'Login successful! Redirecting...',
        'redirect' => $redirect
    ]);
} catch (PDOException $e) {
    error_log("Login Error: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'An internal server error occurred.']);
}
?>
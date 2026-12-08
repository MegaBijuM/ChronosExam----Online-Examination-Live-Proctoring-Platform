<?php
session_start();
require 'includes/db.php';

header('Content-Type: application/json');

// Security Check: Only logged-in Admins allowed
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized access.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');

    if (empty($username) || empty($password)) {
        echo json_encode(['status' => 'error', 'message' => 'Please fill in required fields (Username and Password).']);
        exit;
    }

    try {
        $checkStmt = $pdo->prepare("SELECT user_id FROM users WHERE username = :username");
        $checkStmt->execute([':username' => $username]);
        if ($checkStmt->rowCount() > 0) {
            echo json_encode(['status' => 'error', 'message' => 'This Staff ID is already registered!']);
            exit;
        }

        $hashed_password = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare("INSERT INTO users (username, password, email, phone, role, status) VALUES (:username, :password, :email, :phone, 'teacher', 'active')");
        $stmt->execute([
            ':username' => $username,
            ':password' => $hashed_password,
            ':email'    => !empty($email) ? $email : null,
            ':phone'    => !empty($phone) ? $phone : null
        ]);

        echo json_encode(['status' => 'success', 'message' => 'Teacher account created successfully!']);

    } catch (PDOException $e) {
        error_log("Add Teacher DB Error: " . $e->getMessage());
        echo json_encode(['status' => 'error', 'message' => 'Database error occurred while creating teacher account.']);
    }
}
?>
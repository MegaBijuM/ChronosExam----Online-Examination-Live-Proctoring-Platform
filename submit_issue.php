<?php
session_start();
require 'includes/db.php';

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
          || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
          || isset($_POST['ajax']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? $_POST['name'] ?? '');
    $user_identifier = trim($_POST['user_identifier'] ?? $_POST['reg_no'] ?? $_POST['staff_id'] ?? $_POST['email'] ?? '');
    $user_role = trim($_POST['user_role'] ?? $_POST['role'] ?? 'student');
    $issue_type = trim($_POST['issue_type'] ?? 'Technical Issue');
    $description = trim($_POST['description'] ?? $_POST['message'] ?? '');

    if (empty($full_name) || empty($user_identifier) || empty($description)) {
        if ($isAjax || !empty($_POST)) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Please fill in all required fields.']);
            exit;
        } else {
            header("Location: login.php?error=missing_fields");
            exit;
        }
    }

    try {
        $validRole = in_array(strtolower($user_role), ['student', 'teacher', 'other'], true) ? strtolower($user_role) : 'student';

        // Only store valid email addresses in email column
        $candidate_email = trim($_POST['email'] ?? $user_identifier);
        $clean_email = filter_var($candidate_email, FILTER_VALIDATE_EMAIL) ? $candidate_email : null;

        // Save the ticket (issue_reports is the only ticket table)
        $stmtReport = $pdo->prepare("
            INSERT INTO issue_reports (full_name, user_identifier, email, user_role, role, issue_type, description, message, status, created_at) 
            VALUES (:name, :ident, :email, :urole, :role, :type, :desc, :msg, 'Pending', NOW())
        ");
        $stmtReport->execute([
            ':name'  => $full_name,
            ':ident' => $user_identifier,
            ':email' => $clean_email,
            ':urole' => $validRole,
            ':role'  => $validRole,
            ':type'  => $issue_type,
            ':desc'  => $description,
            ':msg'   => $description
        ]);

        header('Content-Type: application/json');
        echo json_encode(['status' => 'success', 'message' => 'Your issue report has been submitted to the institutional administrator.']);
        exit;
    } catch (PDOException $e) {
        error_log("submit_issue error: " . $e->getMessage());
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => 'An internal server error occurred while processing your request.']);
        exit;
    }
} else {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}
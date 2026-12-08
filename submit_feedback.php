<?php
session_start();
require 'includes/db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['student', 'teacher', 'admin'])) {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $exam_id = intval($_POST['exam_id'] ?? 0);
    $student_id = intval($_SESSION['user_id']);
    $rating = intval($_POST['rating'] ?? 5);
    if ($rating < 1) $rating = 1;
    if ($rating > 5) $rating = 5;
    
    $feedback_text = trim($_POST['feedback_text'] ?? $_POST['comments'] ?? '');

    if ($exam_id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid exam selection.']);
        exit;
    }

    try {
        // Safe ensure table exists
        $pdo->exec("CREATE TABLE IF NOT EXISTS `exam_feedback` (
          `id` INT AUTO_INCREMENT PRIMARY KEY,
          `exam_id` INT NOT NULL,
          `student_id` INT NOT NULL,
          `rating` INT DEFAULT 5,
          `feedback_text` TEXT NULL,
          `submitted_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
          KEY idx_exam_student (exam_id, student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

        // Check if student already gave feedback
        $chk = $pdo->prepare("SELECT id FROM exam_feedback WHERE exam_id = :eid AND student_id = :sid LIMIT 1");
        $chk->execute([':eid' => $exam_id, ':sid' => $student_id]);
        $existing = $chk->fetch();

        if ($existing) {
            $upd = $pdo->prepare("UPDATE exam_feedback SET rating = :rate, feedback_text = :txt, comments = :txt2, submitted_at = NOW(), created_at = NOW() WHERE id = :id");
            $upd->execute([':rate' => $rating, ':txt' => $feedback_text, ':txt2' => $feedback_text, ':id' => $existing['id']]);
        } else {
            $ins = $pdo->prepare("INSERT INTO exam_feedback (exam_id, student_id, rating, feedback_text, comments, submitted_at, created_at) VALUES (:eid, :sid, :rate, :txt, :txt2, NOW(), NOW())");
            $ins->execute([
                ':eid'  => $exam_id,
                ':sid'  => $student_id,
                ':rate' => $rating,
                ':txt'  => $feedback_text,
                ':txt2' => $feedback_text
            ]);
        }

        echo json_encode([
            'status' => 'success', 
            'message' => 'Thank you! Your feedback has been securely submitted.'
        ]);
    } catch (PDOException $e) {
        echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $e->getMessage()]);
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
}

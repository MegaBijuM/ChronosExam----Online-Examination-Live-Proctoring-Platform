<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json');

require 'includes/db.php';

// Authentication & Authorization check
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access']);
    exit;
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Extract Exam ID safely from POST or GET
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST request expected']);
    exit;
}
$exam_id = intval($_POST['exam_id'] ?? $_POST['id'] ?? 0);

if ($exam_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid or missing Exam ID']);
    exit;
}

try {
    // Verify exam exists and verify educator ownership (admins can delete any exam)
    if ($user_role === 'teacher') {
        $chkStmt = $pdo->prepare("SELECT exam_id, exam_code, title FROM exams WHERE exam_id = :id AND teacher_id = :tid");
        $chkStmt->execute([':id' => $exam_id, ':tid' => $user_id]);
    } else {
        $chkStmt = $pdo->prepare("SELECT exam_id, exam_code, title FROM exams WHERE exam_id = :id");
        $chkStmt->execute([':id' => $exam_id]);
    }
    
    $examInfo = $chkStmt->fetch();
    if (!$examInfo) {
        echo json_encode(['success' => false, 'error' => 'Assessment not found or permission denied']);
        exit;
    }

    $exam_code = $examInfo['exam_code'] ?? '';

    // Begin strict cascading transaction
    $pdo->beginTransaction();

    // 1. DELETE FROM student_responses / attempt_questions
    try {
        $stmt1 = $pdo->prepare("DELETE FROM student_responses WHERE exam_id = :id");
        $stmt1->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    try {
        $stmt1b = $pdo->prepare("DELETE FROM attempt_questions WHERE exam_id = :id");
        $stmt1b->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 2. DELETE FROM student_attempts & student_results
    try {
        $stmt2 = $pdo->prepare("DELETE FROM student_attempts WHERE exam_id = :id");
        $stmt2->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    try {
        $stmt2b = $pdo->prepare("DELETE FROM student_results WHERE exam_id = :id");
        $stmt2b->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 3. DELETE FROM live sessions, telemetry, proctoring
    try {
        $pdo->prepare("DELETE FROM active_exam_sessions WHERE exam_id = :id")->execute([':id' => $exam_id]);
        $pdo->prepare("DELETE FROM live_student_activity WHERE exam_id = :id")->execute([':id' => $exam_id]);
        $pdo->prepare("DELETE FROM proctor_snapshots WHERE exam_id = :id")->execute([':id' => $exam_id]);
        $pdo->prepare("DELETE FROM exam_telemetry_logs WHERE exam_id = :id")->execute([':id' => $exam_id]);
        $pdo->prepare("DELETE FROM telemetry_history WHERE exam_id = :id")->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 4. DELETE FROM exam_feedback & feedbacks
    try {
        $stmt3 = $pdo->prepare("DELETE FROM exam_feedback WHERE exam_id = :id");
        $stmt3->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 5. DELETE FROM exam_allocations & exam_formats
    try {
        $pdo->prepare("DELETE FROM exam_allocations WHERE exam_id = :id")->execute([':id' => $exam_id]);
        $pdo->prepare("DELETE FROM exam_formats WHERE exam_id = :id")->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 6. DELETE FROM notifications
    try {
        $stmt4 = $pdo->prepare("DELETE FROM notifications WHERE exam_id = :id OR link LIKE CONCAT('%', :idStr, '%') OR message LIKE CONCAT('%', :codeStr, '%')");
        $stmt4->execute([
            ':id' => $exam_id,
            ':idStr' => (string)$exam_id,
            ':codeStr' => $exam_code
        ]);
    } catch (PDOException $e) {}

    // 7. DELETE FROM questions
    try {
        $stmt5 = $pdo->prepare("DELETE FROM questions WHERE exam_id = :id");
        $stmt5->execute([':id' => $exam_id]);
    } catch (PDOException $e) {}

    // 8. DELETE FROM exams
    if ($user_role === 'teacher') {
        $stmt6 = $pdo->prepare("DELETE FROM exams WHERE exam_id = :id AND teacher_id = :tid");
        $stmt6->execute([':id' => $exam_id, ':tid' => $user_id]);
    } else {
        $stmt6 = $pdo->prepare("DELETE FROM exams WHERE exam_id = :id");
        $stmt6->execute([':id' => $exam_id]);
    }

    // Commit Transaction
    $pdo->commit();

    echo json_encode([
        'success' => true,
        'message' => 'Assessment and all associated records permanently purged.'
    ]);
    exit;

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode([
        'success' => false,
        'error' => 'Database error during cascade delete: ' . $e->getMessage()
    ]);
    exit;
}
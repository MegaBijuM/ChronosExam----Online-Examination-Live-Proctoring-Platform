<?php
session_start();
require 'includes/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    session_write_close();
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$student_id = $_SESSION['user_id'];
require_once 'includes/device_lock.php';
$__dev_hash = chronos_device_hash();
session_write_close();
if (!chronos_device_lock_check($pdo, $student_id, $__dev_hash)) {
    http_response_code(409);
    echo json_encode(['status' => 'session_replaced', 'message' => 'This account was opened on another device.']);
    exit;
}
$exam_id = intval($_POST['exam_id'] ?? 0);
$q_index = intval($_POST['q_index'] ?? 0);
$q_num   = max(1, $q_index);
$raw_status = trim($_POST['status'] ?? '');
$allowed_statuses = ['Attending', 'In-Progress', 'Submitted', 'Disconnected'];
$status = in_array($raw_status, $allowed_statuses, true) ? $raw_status : 'Attending';

if ($exam_id > 0) {
    // Check if exam was force-stopped by Admin
    $exStmt = $pdo->prepare("SELECT status FROM exams WHERE exam_id = :eid");
    $exStmt->execute([':eid' => $exam_id]);
    $exData = $exStmt->fetch();
    if ($exData && strtolower($exData['status']) === 'stopped') {
        $status = 'Stopped by Admin';
    }

    $chk = $pdo->prepare("SELECT activity_id FROM live_student_activity WHERE student_id = :sid AND exam_id = :eid");
    $chk->execute([':sid' => $student_id, ':eid' => $exam_id]);
    
    if ($chk->rowCount() > 0) {
        $upd = $pdo->prepare("UPDATE live_student_activity SET current_question = :qn, current_question_index = :q, status = :st, last_heartbeat = NOW() WHERE student_id = :sid AND exam_id = :eid");
        $upd->execute([':qn' => $q_num, ':q' => ($q_num - 1), ':st' => $status, ':sid' => $student_id, ':eid' => $exam_id]);
    } else {
        $ins = $pdo->prepare("INSERT INTO live_student_activity (exam_id, student_id, current_question, current_question_index, status, last_heartbeat) VALUES (:eid, :sid, :qn, :q, :st, NOW())");
        $ins->execute([':eid' => $exam_id, ':sid' => $student_id, ':qn' => $q_num, ':q' => ($q_num - 1), ':st' => $status]);
    }

    echo json_encode(['status' => 'success', 'exam_status' => $exData['status'] ?? 'Published']);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid parameters']);
}
?>
<?php
// get_student_telemetry.php - Deep Dive Telemetry & Question Breakdown Endpoint
// Works for ANY student state (Not-Started, In-Progress/Attending, Disconnected, Blocked, Submitted).
// This endpoint is the single source of truth for the Student Telemetry Deep-Dive modal.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

require 'includes/db.php';
require_once 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

// Safe JSON output: never return an empty body (invalid UTF-8 in a question would otherwise break the modal)
function telemetry_out($payload) {
    $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
    $json = json_encode($payload, $flags);
    echo ($json === false) ? json_encode(['status' => 'error', 'message' => 'Could not encode telemetry']) : $json;
    exit;
}

// Authentication Check
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    http_response_code(403);
    telemetry_out(['status' => 'error', 'message' => 'Unauthorized access']);
}

$user_role = $_SESSION['role'];
$user_id   = $_SESSION['user_id'];
session_write_close();

$exam_id    = intval($_GET['exam_id'] ?? 0);
$student_id = intval($_GET['student_id'] ?? 0);
$reg_no     = trim($_GET['reg_no'] ?? '');

if ($exam_id <= 0) {
    telemetry_out(['status' => 'error', 'message' => 'Missing or invalid exam_id']);
}

try {

// Teacher exam ownership verification
if ($user_role === 'teacher') {
    $permStmt = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :eid AND teacher_id = :tid");
    $permStmt->execute([':eid' => $exam_id, ':tid' => $user_id]);
    if ($permStmt->rowCount() === 0) {
        http_response_code(403);
        telemetry_out(['status' => 'error', 'message' => 'Forbidden access to teacher exam']);
    }
}

// Resolve student_id if reg_no was passed
if ($student_id <= 0 && !empty($reg_no)) {
    $stuLookup = $pdo->prepare("SELECT user_id FROM users WHERE reg_no = :reg LIMIT 1");
    $stuLookup->execute([':reg' => $reg_no]);
    $student_id = intval($stuLookup->fetchColumn());
}

if ($student_id <= 0) {
    telemetry_out(['status' => 'error', 'message' => 'Missing or invalid student identifier']);
}

// 1. Student details
$stuStmt = $pdo->prepare("SELECT user_id, username, full_name, reg_no, COALESCE(class_section, class) as class, course, semester, status as user_status FROM users WHERE user_id = :sid");
$stuStmt->execute([':sid' => $student_id]);
$student = $stuStmt->fetch(PDO::FETCH_ASSOC);

if (!$student) {
    telemetry_out(['status' => 'error', 'message' => 'Student record not found']);
}

// 2. Exam details
$exStmt = $pdo->prepare("SELECT exam_id, title, duration, status, is_stopped, timer_mode FROM exams WHERE exam_id = :eid");
$exStmt->execute([':eid' => $exam_id]);
$exam = $exStmt->fetch(PDO::FETCH_ASSOC);
if (!$exam) {
    telemetry_out(['status' => 'error', 'message' => 'Exam not found']);
}
$isExamStopped = (strtolower($exam['status'] ?? '') === 'stopped' || intval($exam['is_stopped'] ?? 0) === 1);

// 3. Final result (exists once submitted)
$result = null;
try {
    $resStmt = $pdo->prepare("SELECT * FROM student_results WHERE exam_id = :eid AND student_id = :sid ORDER BY result_id DESC LIMIT 1");
    $resStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $result = $resStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) {}

// 4. Attempt row (started_at, assigned set)
$attempt = null;
try {
    $attStmt = $pdo->prepare("SELECT * FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
    $attStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $attempt = $attStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) {}

$formatName = null;
$fmtId = $attempt['assigned_format_id'] ?? ($result['assigned_format_id'] ?? null);
if (!empty($fmtId)) {
    try {
        $fnStmt = $pdo->prepare("SELECT format_name FROM exam_formats WHERE format_id = :fid");
        $fnStmt->execute([':fid' => $fmtId]);
        $formatName = $fnStmt->fetchColumn() ?: null;
    } catch (PDOException $e) {}
}

// 5. Live activity (kept after submission, so telemetry persists)
$activity = null;
try {
    $actStmt = $pdo->prepare("SELECT * FROM live_student_activity WHERE exam_id = :eid AND student_id = :sid ORDER BY activity_id DESC LIMIT 1");
    $actStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $activity = $actStmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) {}

$time_history = [];
if (!empty($activity['question_history_json'])) {
    $dec = json_decode($activity['question_history_json'], true);
    if (is_array($dec)) $time_history = $dec;
}
$time_log = [];
if (!empty($activity['question_time_log'])) {
    $dec = json_decode($activity['question_time_log'], true);
    if (is_array($dec)) $time_log = $dec;
}
$violation_logs = [];
if (!empty($activity['violation_logs'])) {
    $dec = json_decode($activity['violation_logs'], true);
    if (is_array($dec)) $violation_logs = $dec;
}

// Seconds spent on a question. update_live_status.php stores timing under the key "q_<question_id>",
// older data may use the display number, so all shapes are checked.
function telemetry_seconds($qid, $qNum, $history, $log) {
    $keys = ['q_' . $qid, 'q' . $qid, (string)$qid];
    foreach ($keys as $k) {
        if (isset($history[$k]['seconds_spent'])) return intval($history[$k]['seconds_spent']);
    }
    foreach ($keys as $k) {
        if (isset($log[$k]) && !is_array($log[$k])) return intval($log[$k]);
    }
    // legacy: keyed by display number
    if (isset($history[$qNum]['seconds_spent'])) return intval($history[$qNum]['seconds_spent']);
    if (isset($log['q' . $qNum])) return intval($log['q' . $qNum]);
    if (isset($log[$qNum]) && !is_array($log[$qNum])) return intval($log[$qNum]);
    return 0;
}

// 6. Question-by-question breakdown (the student's own allocated questions, in their own order)
$aqRows = [];
try {
    $aqStmt = $pdo->prepare("
        SELECT aq.id as aq_id, aq.display_order, aq.options_map, aq.answered_option,
               q.question_id, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_option, q.marks, aq.timed_out
        FROM attempt_questions aq
        JOIN questions q ON aq.question_id = q.question_id
        WHERE (aq.exam_id = :eid AND aq.student_id = :sid)
           OR (aq.attempt_id IN (SELECT attempt_id FROM student_attempts WHERE exam_id = :eid2 AND student_id = :sid2))
        ORDER BY aq.display_order ASC
    ");
    $aqStmt->execute([':eid' => $exam_id, ':sid' => $student_id, ':eid2' => $exam_id, ':sid2' => $student_id]);
    $aqRows = $aqStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {}

$questions = [];
$answeredCount = 0;
$correctCount = 0;
$totalMarks = 0;

if (!empty($aqRows)) {
    foreach ($aqRows as $row) {
        $qNum     = intval($row['display_order']);
        $answered = $row['answered_option'];
        $correct  = $row['correct_option'];
        $marks    = intval($row['marks'] ?? 1);
        $totalMarks += $marks;

        $isCorrect = null;
        $actualAnswer = null;   // answer translated back to the ORIGINAL option letter, comparable with the key
        if ($answered !== null && $answered !== '') {
            $actualAnswer = strtoupper(trim($answered));
            if (!empty($row['options_map'])) {
                $map = json_decode($row['options_map'], true);
                if (is_array($map) && isset($map[$actualAnswer])) {
                    $actualAnswer = strtoupper(trim((string)$map[$actualAnswer]));
                }
            }
            $isCorrect = ($actualAnswer === strtoupper(trim($correct)));
            $answeredCount++;
            if ($isCorrect) $correctCount++;
        }

        $questions[] = [
            'question_id'     => $row['question_id'],
            'display_order'   => $qNum,
            'question_text'   => $row['question_text'],
            'option_a'        => $row['option_a'],
            'option_b'        => $row['option_b'],
            'option_c'        => $row['option_c'],
            'option_d'        => $row['option_d'],
            'answered_option' => $actualAnswer,
            'timed_out'       => (empty($actualAnswer) && intval($row['timed_out'] ?? 0) === 1),
            'correct_option'  => $correct,
            'is_correct'      => $isCorrect,
            'marks'           => $marks,
            'seconds_spent'   => telemetry_seconds($row['question_id'], $qNum, $time_history, $time_log)
        ];
    }
} else {
    // No allocation rows yet (not started, or data was reset): list the exam's questions, all unanswered
    $qAllStmt = $pdo->prepare("SELECT question_id, question_text, option_a, option_b, option_c, option_d, correct_option, marks FROM questions WHERE exam_id = :eid ORDER BY question_id ASC");
    $qAllStmt->execute([':eid' => $exam_id]);
    $index = 1;
    foreach ($qAllStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $marks = intval($row['marks'] ?? 1);
        $totalMarks += $marks;
        $questions[] = [
            'question_id'     => $row['question_id'],
            'display_order'   => $index,
            'question_text'   => $row['question_text'],
            'option_a'        => $row['option_a'],
            'option_b'        => $row['option_b'],
            'option_c'        => $row['option_c'],
            'option_d'        => $row['option_d'],
            'answered_option' => null,
            'correct_option'  => $row['correct_option'],
            'is_correct'      => null,
            'marks'           => $marks,
            'seconds_spent'   => telemetry_seconds($row['question_id'], $index, $time_history, $time_log)
        ];
        $index++;
    }
}

$totalQuestions = count($questions);

// 7. Status - same rules as get_live_data.php so the modal never contradicts the grid card
$isBlocked = (strtolower($student['user_status'] ?? '') === 'blocked');
$liveStatus = 'Not-Started';
if ($result) {
    $liveStatus = 'Submitted';
} elseif ($activity) {
    $liveStatus = $activity['status'] ?? 'Attending';
    if (strtolower($liveStatus) === 'submitted') {
        $liveStatus = 'Submitted';
    }
    $hb = !empty($activity['last_heartbeat']) ? strtotime($activity['last_heartbeat']) : 0;
    if (in_array($liveStatus, ['In-Progress', 'Attending', 'Idle']) && $hb > 0 && $hb < (time() - 15)) {
        $liveStatus = 'Disconnected';
    }
    if ($isExamStopped && $liveStatus !== 'Submitted') {
        $liveStatus = 'Force Stopped';
    }
}
if ($isBlocked) {
    $liveStatus = 'Blocked';
}
$isSubmitted = ($result !== null) || (strtolower($activity['status'] ?? '') === 'submitted');

// Per-question time chips in question order
$timeBreakdown = [];
foreach ($questions as $q) {
    if ($q['seconds_spent'] > 0) {
        $timeBreakdown[] = ['question_num' => $q['display_order'], 'seconds_spent' => $q['seconds_spent']];
    }
}

// 8. Latest webcam snapshots
$snapshots = [];
try {
    $snapStmt = $pdo->prepare("SELECT snapshot_id, image_data, created_at AS captured_at FROM proctor_snapshots WHERE exam_id = :eid AND student_id = :sid ORDER BY snapshot_id DESC LIMIT 3");
    $snapStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $snapshots = $snapStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$submittedAt = $result['submitted_at'] ?? ($activity['submitted_at'] ?? null);

telemetry_out([
    'status'  => 'success',
    'student' => [
        'id'         => $student['user_id'],
        'name'       => !empty($student['full_name']) ? $student['full_name'] : $student['username'],
        'username'   => $student['username'],
        'reg_no'     => $student['reg_no'],
        'class'      => $student['class'],
        'course'     => $student['course'],
        'semester'   => $student['semester'],
        'is_blocked' => $isBlocked
    ],
    'exam' => $exam,
    'telemetry' => [
        'status'                   => $liveStatus,
        'is_submitted'             => $isSubmitted,
        'format_name'              => $formatName,
        'started_at'               => $attempt['started_at'] ?? null,
        'current_question'         => $isSubmitted ? $totalQuestions : max(1, intval($activity['current_question'] ?? 1)),
        'current_question_seconds' => $isSubmitted ? 0 : intval($activity['current_question_seconds'] ?? 0),
        'banked_time_seconds'      => intval($activity['banked_time_seconds'] ?? 0),
        'tab_switches'             => intval($activity['tab_switch_count'] ?? 0),
        'warnings'                 => intval($activity['warning_count'] ?? 0),
        'violation_count'          => intval($activity['violation_count'] ?? 0),
        'violation_logs'           => $violation_logs,
        'answered_count'           => $answeredCount,
        'unanswered_count'         => max(0, $totalQuestions - $answeredCount),
        'correct_count'            => $correctCount,
        'total_questions'          => $totalQuestions,
        'submitted_at'             => $submittedAt,
        'score'                    => $result ? intval($result['score']) : null,
        'total_marks'              => $result ? intval($result['total_marks']) : $totalMarks,
        'last_heartbeat'           => $activity['last_heartbeat'] ?? null,
        'time_breakdown'           => $timeBreakdown,
        'snapshots'                => $snapshots
    ],
    'questions' => $questions
]);

} catch (Throwable $e) {
    error_log('get_student_telemetry error: ' . $e->getMessage());
    http_response_code(500);
    telemetry_out(['status' => 'error', 'message' => 'Could not load student telemetry']);
}
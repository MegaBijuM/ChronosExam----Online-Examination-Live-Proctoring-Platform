<?php
session_start();
require 'includes/db.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) { 
    session_write_close();
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit; 
}

$user_role = $_SESSION['role'];
$user_id   = $_SESSION['user_id'];
session_write_close();

$exam_id   = intval($_GET['exam_id'] ?? 0);

// Role permission check: Teacher can only inspect their own exams
if ($user_role === 'teacher' && $exam_id > 0) {
    $permStmt = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :eid AND teacher_id = :tid");
    $permStmt->execute([':eid' => $exam_id, ':tid' => $user_id]);
    if ($permStmt->rowCount() === 0) {
        header('HTTP/1.1 403 Forbidden');
        echo json_encode(['error' => 'Forbidden access to teacher exam']);
        exit;
    }
}

// Fetch exam details
$examStmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :eid");
$examStmt->execute([':eid' => $exam_id]);
$examInfo = $examStmt->fetch();

// Fetch total questions for this exam
$totalQStmt = $pdo->prepare("SELECT COUNT(*) FROM questions WHERE exam_id = :eid");
$totalQStmt->execute([':eid' => $exam_id]);
$total_questions = intval($totalQStmt->fetchColumn());

// Fetch registered student details with full names and class sections
$studentsStmt = $pdo->query("SELECT user_id, username, full_name, reg_no, COALESCE(class_section, class) as class, course, semester, status as user_status, created_at FROM users WHERE role = 'student' ORDER BY user_id DESC");
$all_students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch latest webcam snapshots for this exam
$snapshots = [];
try {
    $snapStmt = $pdo->prepare("
        SELECT ps.student_id, ps.image_data, ps.created_at AS captured_at
        FROM proctor_snapshots ps
        INNER JOIN (
            SELECT student_id, MAX(snapshot_id) as max_id 
            FROM proctor_snapshots 
            WHERE exam_id = :eid 
            GROUP BY student_id
        ) latest ON ps.snapshot_id = latest.max_id
    ");
    $snapStmt->execute([':eid' => $exam_id]);
    foreach ($snapStmt->fetchAll(PDO::FETCH_ASSOC) as $snp) {
        $snapshots[$snp['student_id']] = [
            'image' => $snp['image_data'],
            'time' => $snp['captured_at']
        ];
    }
} catch (Exception $e) {}

// Fetch student attempts for this exam
$attemptsStmt = $pdo->prepare("SELECT student_id, started_at, assigned_format_id FROM student_attempts WHERE exam_id = :eid");
$attemptsStmt->execute([':eid' => $exam_id]);
$attempts_map = [];
$attempt_format = [];
foreach ($attemptsStmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
    $attempts_map[$att['student_id']] = $att['started_at'];
    $attempt_format[$att['student_id']] = $att['assigned_format_id'];
}

// Exam sets (formats): names, pre-assigned sets (before the student starts) and per-student question counts
$format_names = [];
$alloc_format = [];
$student_q_total = [];
$student_answered = [];
try {
    $fmtStmt = $pdo->prepare("SELECT format_id, format_name FROM exam_formats WHERE exam_id = :eid ORDER BY format_id ASC");
    $fmtStmt->execute([':eid' => $exam_id]);
    foreach ($fmtStmt->fetchAll(PDO::FETCH_ASSOC) as $fr) { $format_names[intval($fr['format_id'])] = $fr['format_name']; }

    $alStmt = $pdo->prepare("SELECT student_id, format_id FROM exam_allocations WHERE exam_id = :eid");
    $alStmt->execute([':eid' => $exam_id]);
    foreach ($alStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) { $alloc_format[$ar['student_id']] = $ar['format_id']; }

    // In set mode each student only gets the questions of their own set, so the exam-wide count is wrong for them
    $qtStmt = $pdo->prepare("SELECT student_id, COUNT(*) AS n FROM attempt_questions WHERE exam_id = :eid GROUP BY student_id");
    $qtStmt->execute([':eid' => $exam_id]);
    foreach ($qtStmt->fetchAll(PDO::FETCH_ASSOC) as $qr) { $student_q_total[$qr['student_id']] = intval($qr['n']); }

    // Real answered counts per student (used for Submitted students, whose live row no longer tracks progress)
    $ansStmt = $pdo->prepare("SELECT student_id, SUM(CASE WHEN answered_option IS NOT NULL AND answered_option <> '' THEN 1 ELSE 0 END) AS a FROM attempt_questions WHERE exam_id = :eid GROUP BY student_id");
    $ansStmt->execute([':eid' => $exam_id]);
    foreach ($ansStmt->fetchAll(PDO::FETCH_ASSOC) as $ar) { $student_answered[$ar['student_id']] = intval($ar['a']); }
} catch (PDOException $e) {}

// Fetch live student telemetry activity for this exam
$liveStmt = $pdo->prepare("SELECT * FROM live_student_activity WHERE exam_id = :eid");
$liveStmt->execute([':eid' => $exam_id]);
$live_activities = [];
foreach ($liveStmt->fetchAll(PDO::FETCH_ASSOC) as $act) {
    $live_activities[$act['student_id']] = $act;
}

// Fetch active sessions as fallback
$sessionsStmt = $pdo->prepare("SELECT * FROM active_exam_sessions WHERE exam_id = :eid");
$sessionsStmt->execute([':eid' => $exam_id]);
$sessions = [];
foreach ($sessionsStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
    $sessions[$s['student_id']] = $s;
}

$data = [];
$stats = ['total' => count($all_students), 'attending' => 0, 'submitted' => 0, 'disconnected' => 0, 'not_started' => 0, 'stopped' => 0, 'blocked' => 0];

$isExamStopped = ($examInfo && (strtolower($examInfo['status'] ?? '') === 'stopped' || intval($examInfo['is_stopped'] ?? 0) === 1));

foreach ($all_students as $st) {
    $sid = $st['user_id'];
    $my_total = (isset($student_q_total[$sid]) && $student_q_total[$sid] > 0) ? $student_q_total[$sid] : $total_questions;
    $live_state = 'Not-Started';
    $current_question_num = 1;
    $q_display = '-';
    $current_question_sec = 0;
    $tab_switches = 0;
    $warnings = 0;
    $answered_count = 0;
    $unanswered_count = 0;
    $remaining_questions = $my_total;
    $time_log = [];
    $history_log = [];
    $submitted_at = '-';
    $is_blocked = (strtolower($st['user_status'] ?? '') === 'blocked');

    // Check if student results exist
    $resCheck = $pdo->prepare("SELECT * FROM student_results WHERE student_id = :sid AND exam_id = :eid");
    $resCheck->execute([':sid' => $sid, ':eid' => $exam_id]);
    $resultRow = $resCheck->fetch(PDO::FETCH_ASSOC);

    if ($resultRow) {
        $live_state = 'Submitted';
        $submitted_at = $resultRow['submitted_at'] ?? 'Submitted';
        $answered_count = isset($student_answered[$sid]) ? $student_answered[$sid] : $my_total;
        $unanswered_count = max(0, $my_total - $answered_count);
        $remaining_questions = 0;

        // Keep telemetry visible after submission (it lives in live_student_activity)
        if (isset($live_activities[$sid])) {
            $act = $live_activities[$sid];
            $current_question_num = $my_total;
            $q_display = 'Q' . $my_total;
            $tab_switches = intval($act['tab_switch_count'] ?? 0);
            $warnings     = intval($act['warning_count'] ?? 0);
            if (!empty($act['question_time_log'])) {
                $decoded = json_decode($act['question_time_log'], true);
                if (is_array($decoded)) $time_log = $decoded;
            }
            if (!empty($act['question_history_json'])) {
                $decodedHist = json_decode($act['question_history_json'], true);
                if (is_array($decodedHist)) $history_log = $decodedHist;
            }
        }
    } elseif (isset($live_activities[$sid])) {
        $act = $live_activities[$sid];
        $live_state = $act['status'] ?? 'Attending';
        
        $current_question_num = intval($act['current_question'] ?? (intval($act['current_question_index'] ?? 0) + 1));
        $q_display = 'Q' . $current_question_num;
        $current_question_sec = intval($act['current_question_seconds'] ?? 0);
        
        $tab_switches        = intval($act['tab_switch_count'] ?? 0);
        $warnings            = intval($act['warning_count'] ?? 0);
        $answered_count      = intval($act['answered_count'] ?? 0);
        $unanswered_count    = intval($act['unanswered_count'] ?? 0);
        $remaining_questions = ($my_total > 0) ? max(0, $my_total - $answered_count) : intval($act['remaining_count'] ?? 0);

        if (!empty($act['submitted_at'])) {
            $submitted_at = $act['submitted_at'];
        }

        if (!empty($act['question_time_log'])) {
            $decoded = json_decode($act['question_time_log'], true);
            if (is_array($decoded)) $time_log = $decoded;
        }

        if (!empty($act['question_history_json'])) {
            $decodedHist = json_decode($act['question_history_json'], true);
            if (is_array($decodedHist)) $history_log = $decodedHist;
        }

        // Heartbeat timeout detection (> 15 seconds)
        $heartbeatTime = !empty($act['last_heartbeat']) ? strtotime($act['last_heartbeat']) : 0;
        if (in_array($live_state, ['In-Progress', 'Attending', 'Idle']) && $heartbeatTime > 0 && $heartbeatTime < (time() - 15)) {
            $live_state = 'Disconnected';
        }

        if ($isExamStopped) {
            $live_state = 'Force Stopped';
        }

        if ($is_blocked) {
            $live_state = 'Blocked';
        }
    } elseif (isset($sessions[$sid])) {
        $live_state = $sessions[$sid]['status'] ?? 'Attending';
        $q_display = 'Active';
        $lastActive = !empty($sessions[$sid]['last_active']) ? strtotime($sessions[$sid]['last_active']) : 0;
        if (in_array($live_state, ['In-Progress', 'Attending', 'Idle']) && $lastActive > 0 && $lastActive < (time() - 15)) {
            $live_state = 'Disconnected';
        }
        if ($isExamStopped) {
            $live_state = 'Force Stopped';
        }
        if ($is_blocked) {
            $live_state = 'Blocked';
        }
    }

    if ($is_blocked) $live_state = 'Blocked';

    if ($live_state === 'Attending' || $live_state === 'In-Progress') $stats['attending']++;
    elseif ($live_state === 'Submitted') $stats['submitted']++;
    elseif ($live_state === 'Disconnected') $stats['disconnected']++;
    elseif ($live_state === 'Force Stopped') $stats['stopped']++;
    elseif ($live_state === 'Blocked') $stats['blocked']++;
    else $stats['not_started']++;

    $violation_logs_arr = [];
    $last_hb = 'N/A';
    if (isset($live_activities[$sid])) {
        if (!empty($live_activities[$sid]['violation_logs'])) {
            $decV = json_decode($live_activities[$sid]['violation_logs'], true);
            if (is_array($decV)) $violation_logs_arr = $decV;
        }
        $last_hb = $live_activities[$sid]['last_heartbeat'] ?? 'N/A';
    } elseif (isset($sessions[$sid])) {
        $last_hb = $sessions[$sid]['last_active'] ?? 'N/A';
    }

    // Which set this student has (started attempt first, otherwise the teacher's pre-assignment)
    $fmt_id = null; $fmt_source = null;
    if (!empty($attempt_format[$sid])) { $fmt_id = intval($attempt_format[$sid]); $fmt_source = 'assigned'; }
    elseif (!empty($alloc_format[$sid])) { $fmt_id = intval($alloc_format[$sid]); $fmt_source = 'pre-assigned'; }
    $fmt_name = ($fmt_id !== null && isset($format_names[$fmt_id])) ? $format_names[$fmt_id] : null;

    $total_seconds_spent = 0;
    if (is_array($time_log)) {
        foreach ($time_log as $ts) {
            $total_seconds_spent += intval($ts);
        }
    }

    $data[] = [
        'id'                       => $sid,
        'name'                     => !empty($st['full_name']) ? $st['full_name'] : $st['username'],
        'username'                 => $st['username'],
        'reg_no'                   => !empty($st['reg_no']) ? $st['reg_no'] : 'STU-' . $sid,
        'class'                    => !empty($st['class']) ? $st['class'] : 'BCA',
        'course'                   => !empty($st['course']) ? $st['course'] : '',
        'semester'                 => !empty($st['semester']) ? $st['semester'] : '',
        'status'                   => $live_state,
        'live_connection_state'    => $live_state,
        'current_question'         => $current_question_num,
        'current_question_display' => $q_display,
        'current_question_seconds' => $current_question_sec,
        'total_seconds_spent'      => $total_seconds_spent,
        'banked_time_seconds'      => intval($live_activities[$sid]['banked_time_seconds'] ?? 0),
        'answered_count'           => $answered_count,
        'unanswered_count'         => $unanswered_count,
        'remaining_questions'      => $remaining_questions,
        'remaining_count'          => $remaining_questions,
        'submitted_at'             => $submitted_at,
        'last_heartbeat'           => $last_hb,
        'tab_switches'             => $tab_switches,
        'warnings'                 => $warnings,
        'violation_count'          => intval($live_activities[$sid]['violation_count'] ?? $warnings),
        'violation_logs'           => $violation_logs_arr,
        'is_blocked'               => $is_blocked,
        'time_log'                 => $time_log,
        'question_history_json'    => $history_log,
        'webcam_snapshot'          => $snapshots[$sid]['image'] ?? null,
        'webcam_timestamp'         => $snapshots[$sid]['time'] ?? null,
        'attempt_started_at'       => $attempts_map[$sid] ?? null,
        'format_id'                => $fmt_id,
        'format_name'              => $fmt_name,
        'format_source'            => $fmt_source,
        'question_total'           => $my_total,
        'registered_at'            => $st['created_at'] ?? 'Enrolled',
        'score'                    => $resultRow ? $resultRow['score'] : null,
        'total_marks'              => $resultRow ? $resultRow['total_marks'] : $my_total
    ];
}

header('Content-Type: application/json');
echo json_encode([
    'exam_status' => $examInfo['status'] ?? 'Published',
    'total_questions' => $total_questions,
    'exam_mode' => intval($examInfo['exam_mode'] ?? 1),
    'format_names' => array_values($format_names),
    'stats' => $stats, 
    'students' => $data
]);
?>
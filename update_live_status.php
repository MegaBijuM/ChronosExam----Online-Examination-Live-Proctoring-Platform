<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['student', 'teacher', 'admin'])) {
    session_write_close();
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$student_id = $_SESSION['user_id'];
$is_student = ($_SESSION['role'] === 'student');
$exam_id = intval($_POST['exam_id'] ?? 0);
// NOTE: the browser's "banked_time_seconds" is only a hint now. The authoritative value is derived
// from exam_timer_state on the server (see below), so it can no longer be edited from dev-tools.
$client_banked_seconds = max(0, intval($_POST['banked_time_seconds'] ?? 0));
session_write_close();

if ($exam_id <= 0) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid exam ID']);
    exit;
}

$current_question         = max(1, intval($_POST['current_question'] ?? 1));
$current_q_index          = max(0, $current_question - 1);
$current_q_id             = intval($_POST['current_question_id'] ?? 0);
$current_question_seconds = max(0, intval($_POST['current_question_seconds'] ?? $_POST['time_spent_q'] ?? 0));
$answered_count           = max(0, intval($_POST['answered_count'] ?? 0));
$unanswered_count         = max(0, intval($_POST['unanswered_count'] ?? 0));
$remaining_count          = max(0, intval($_POST['remaining_count'] ?? $_POST['remaining_questions'] ?? 0));
$status                   = trim($_POST['status'] ?? 'Attending');
$action                   = trim($_POST['action'] ?? 'heartbeat');
$violation_type           = trim($_POST['violation_type'] ?? '');
$violation_reason         = trim($_POST['violation_reason'] ?? '');
$selected_option          = strtoupper(trim($_POST['selected_option'] ?? ''));

// Check if user is blocked or exam force stopped
$chkUser = $pdo->prepare("SELECT status FROM users WHERE user_id = :sid");
$chkUser->execute([':sid' => $student_id]);
$uRow = $chkUser->fetch();
if ($uRow && strtolower($uRow['status'] ?? '') === 'blocked') {
    echo json_encode(['status' => 'blocked', 'message' => 'User blocked by Admin']);
    exit;
}

// SELECT * so the optional timer columns (timer_policy, timer_mode ...) are read when they exist
$chkEx = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :eid");
$chkEx->execute([':eid' => $exam_id]);
$exRow = $chkEx->fetch(PDO::FETCH_ASSOC);
if ($exRow && (strtolower($exRow['status'] ?? '') === 'stopped' || intval($exRow['is_stopped'] ?? 0) === 1)) {
    echo json_encode(['status' => 'stopped', 'message' => 'Exam force-stopped by Admin']);
    exit;
}

// Fetch current record (+ server-measured seconds since the previous heartbeat)
$chk = $pdo->prepare("SELECT *, TIMESTAMPDIFF(SECOND, last_heartbeat, NOW()) AS hb_gap FROM live_student_activity WHERE student_id = :sid AND exam_id = :eid");
$chk->execute([':sid' => $student_id, ':eid' => $exam_id]);
$existing = $chk->fetch(PDO::FETCH_ASSOC);

// ---------------------------------------------------------------------------
// A submitted student can never be flipped back to "Attending" by a stale tab / late heartbeat.
// Only the final 'submit' action itself is allowed to touch a submitted record.
// ---------------------------------------------------------------------------
if ($existing && !empty($existing['submitted_at']) && $action !== 'submit') {
    echo json_encode([
        'status' => 'submitted',
        'message' => 'Exam already submitted',
        'live_status' => 'Submitted',
        'finished' => true
    ]);
    exit;
}

// ---------------------------------------------------------------------------
// SERVER-SIDE TIMER STATE (read-only here; take_exam.php owns and advances it)
// ---------------------------------------------------------------------------
$timer_policy = intval($exRow['timer_policy'] ?? 0);
if ($timer_policy < 1 || $timer_policy > 6) {
    // Legacy exams: old "individual" behaves like Mode 3, old "global" like Mode 5
    $timer_policy = (strtolower($exRow['timer_mode'] ?? 'global') === 'individual') ? 3 : 5;
}
$has_global = in_array($timer_policy, [3, 4, 5], true);
$has_q      = in_array($timer_policy, [1, 2, 3, 4, 6], true);

$now = time();
$server_banked_seconds   = null;   // null = no server state yet
$server_q_seconds        = null;
$server_q_allowed        = null;
$server_q_remaining      = null;
$server_global_remaining = null;
$server_q_index          = null;
$time_up                 = false;

if ($is_student) {
    try {
        $attStmt = $pdo->prepare("SELECT attempt_id FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
        $attStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
        $attempt_id = intval($attStmt->fetchColumn());

        $tsStmt = $pdo->prepare("SELECT * FROM exam_timer_state WHERE exam_id = :eid AND student_id = :sid");
        $tsStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
        $ts = $tsStmt->fetch(PDO::FETCH_ASSOC);

        // A state row that belongs to an older (reset) attempt is ignored
        if ($ts && intval($ts['attempt_id']) === $attempt_id && intval($ts['begun']) === 1) {
            $server_banked_seconds = intval($ts['q_carry_in']);
            $server_q_index        = intval($ts['q_index']);
            if ($has_q) {
                $server_q_allowed   = intval($ts['q_allowed']);
                $server_q_seconds   = max(0, min($server_q_allowed, $now - intval($ts['q_started_at'])));
                $server_q_remaining = max(0, intval($ts['q_started_at']) + $server_q_allowed - $now);
            }
            if ($has_global && intval($ts['global_deadline']) > 0) {
                $server_global_remaining = max(0, intval($ts['global_deadline']) - $now);
                if ($now >= intval($ts['global_deadline'])) { $time_up = true; }
                if ($server_q_remaining !== null) {
                    $server_q_remaining = min($server_q_remaining, $server_global_remaining);
                }
            }
        }
    } catch (PDOException $e) {
        // exam_timer_state not created yet (exam never opened with the new engine) -> fall through
    }
}

// Banked (carried-forward) time: the browser can never raise it.
if ($server_banked_seconds !== null) {
    $banked_time_seconds = $server_banked_seconds;
} else {
    $prev_banked = intval($existing['banked_time_seconds'] ?? 0);
    $banked_time_seconds = min($client_banked_seconds, $prev_banked);
}

// Modes with a question timer: current-question seconds come from the server clock, not the browser
if ($server_q_seconds !== null) {
    $current_question_seconds = $server_q_seconds;
}

// Keep the session copy in step with the server value (used by older code paths)
if ($exam_id > 0) {
    session_start();
    if (!isset($_SESSION['banked_time'])) { $_SESSION['banked_time'] = []; }
    $_SESSION['banked_time'][$exam_id] = $banked_time_seconds;
    session_write_close();
}

// If an answer selection was provided, save immediately to MySQL attempt_questions
// (refused once the question / global timer has run out, in modes that have those timers)
if (!empty($selected_option) && in_array($selected_option, ['A', 'B', 'C', 'D'], true) && $current_q_id > 0) {
    $answer_ok = !$time_up;
    if ($answer_ok && $server_q_remaining !== null && $server_q_remaining <= 0) { $answer_ok = false; }
    if ($answer_ok) {
        try {
            $updAQ = $pdo->prepare("UPDATE attempt_questions SET answered_option = :opt WHERE exam_id = :eid AND student_id = :sid AND question_id = :qid");
            $updAQ->execute([':opt' => $selected_option, ':eid' => $exam_id, ':sid' => $student_id, ':qid' => $current_q_id]);
        } catch (PDOException $e) {}
    }
}

$timeLog = [];
$historyLog = [];
$violationLogs = [];
$tabSwitchCount = intval($existing['tab_switch_count'] ?? 0);
$violationCount = intval($existing['violation_count'] ?? 0);

if ($existing) {
    if (!empty($existing['question_time_log'])) {
        $decoded = json_decode($existing['question_time_log'], true);
        if (is_array($decoded)) $timeLog = $decoded;
    }
    if (!empty($existing['question_history_json'])) {
        $decodedHist = json_decode($existing['question_history_json'], true);
        if (is_array($decodedHist)) $historyLog = $decodedHist;
    }
    if (!empty($existing['violation_logs'])) {
        $decodedVio = json_decode($existing['violation_logs'], true);
        if (is_array($decodedVio)) $violationLogs = $decodedVio;
    }
}

// Violations are only recorded while detection is active for this exam (global admin switch AND the exam's own switch)
// and only for real students. A page that was opened before the switch was turned off (a stale page) may still send
// violations or a "Malpractice Alert" status: they are ignored, nothing is counted and no warning is stored.
$detection_active = $is_student && isViolationDetectionActiveForExam($pdo, $exRow ?: []);
$violation_ignored = false;
$is_violation_post = ($action === 'violation' || !empty($violation_type));
if (!$detection_active) {
    if ($is_violation_post) {
        $violation_ignored = true;
        $action = 'heartbeat';
        $violation_type = '';
        $violation_reason = '';
    }
    if (stripos($status, 'Malpractice') === 0) {
        $status = ($existing && !empty($existing['status']) && stripos($existing['status'], 'Malpractice') !== 0) ? $existing['status'] : 'Attending';
        $violation_ignored = true;
    }
}

// Record security violations
if ($detection_active && $is_violation_post) {
    $violationCount++;
    $tabSwitchCount++;
    $violationEntry = [
        'type' => $violation_type ?: 'Proctoring Alert',
        'reason' => $violation_reason ?: 'Tab/Window focus lost',
        'timestamp' => date('Y-m-d H:i:s'),
        'question' => $current_question
    ];
    $violationLogs[] = $violationEntry;
    $status = "Malpractice Alert ({$violationCount}/3)";
}

// Per-question time tracking. The time added is the gap the SERVER measured since the previous
// heartbeat (capped), never a number supplied by the browser, so it cannot be inflated or reset.
if ($current_q_id > 0) {
    $qKey = 'q_' . $current_q_id;
    if (!isset($timeLog[$qKey])) $timeLog[$qKey] = 0;
    $delta = $existing ? max(0, min(15, intval($existing['hb_gap'] ?? 0))) : 0;
    $timeLog[$qKey] += $delta;

    $historyLog[$qKey] = [
        'question_num' => $current_question,
        'question_id'  => $current_q_id,
        'seconds_spent' => $timeLog[$qKey],
        'current_seconds' => $current_question_seconds,
        'last_updated' => date('Y-m-d H:i:s')
    ];
}

$jsonTimeLog = json_encode($timeLog);
$jsonHistoryLog = json_encode($historyLog);
$jsonViolationLogs = json_encode($violationLogs);
$submitted_at = ($action === 'submit' || $status === 'Submitted') ? date('Y-m-d H:i:s') : ($existing['submitted_at'] ?? null);
if ($action === 'submit') { $status = 'Submitted'; }

try {
    if ($existing) {
        $subClause = ($submitted_at !== null) ? ", submitted_at = :sub" : "";
        $updParams = [
            ':cq'   => $current_question,
            ':cqi'  => $current_q_index,
            ':cqs'  => $current_question_seconds,
            ':bts'  => $banked_time_seconds,
            ':qtl'  => $jsonTimeLog,
            ':qhj'  => $jsonHistoryLog,
            ':ac'   => $answered_count,
            ':uc'   => $unanswered_count,
            ':rc'   => $remaining_count,
            ':tsc'  => $tabSwitchCount,
            ':rc2'  => $remaining_count,
            ':vc'   => $violationCount,
            ':vc2'  => $violationCount,
            ':vl'   => $jsonViolationLogs,
            ':st'   => $status,
            ':sid'  => $student_id,
            ':eid'  => $exam_id
        ];
        if ($submitted_at !== null) {
            $updParams[':sub'] = $submitted_at;
        }

        $upd = $pdo->prepare("
            UPDATE live_student_activity 
            SET current_question = :cq,
                current_question_index = :cqi,
                current_question_seconds = :cqs,
                banked_time_seconds = :bts,
                question_time_log = :qtl,
                question_history_json = :qhj,
                answered_count = :ac,
                unanswered_count = :uc,
                remaining_count = :rc,
                remaining_questions = :rc2,
                tab_switch_count = :tsc,
                warning_count = :vc,
                violation_count = :vc2,
                violation_logs = :vl,
                status = :st,
                last_heartbeat = NOW()
                {$subClause}
            WHERE student_id = :sid AND exam_id = :eid
        ");
        $upd->execute($updParams);
    } else {
        $ins = $pdo->prepare("
            INSERT INTO live_student_activity 
            (exam_id, student_id, current_question, current_question_index, current_question_seconds, banked_time_seconds, question_time_log, question_history_json, answered_count, unanswered_count, remaining_count, remaining_questions, tab_switch_count, warning_count, violation_count, violation_logs, status, submitted_at, last_heartbeat) 
            VALUES 
            (:eid, :sid, :cq, :cqi, :cqs, :bts, :qtl, :qhj, :ac, :uc, :rc, :rc2, :tsc, :vc, :vc2, :vl, :st, :sub, NOW())
        ");
        $ins->execute([
            ':eid'  => $exam_id,
            ':sid'  => $student_id,
            ':cq'   => $current_question,
            ':cqi'  => $current_q_index,
            ':cqs'  => $current_question_seconds,
            ':bts'  => $banked_time_seconds,
            ':qtl'  => $jsonTimeLog,
            ':qhj'  => $jsonHistoryLog,
            ':ac'   => $answered_count,
            ':uc'   => $unanswered_count,
            ':rc'   => $remaining_count,
            ':rc2'  => $remaining_count,
            ':tsc'  => $tabSwitchCount,
            ':vc'   => $violationCount,
            ':vc2'  => $violationCount,
            ':vl'   => $jsonViolationLogs,
            ':st'   => $status,
            ':sub'  => $submitted_at
        ]);
    }

    echo json_encode([
        'status' => $time_up ? 'time_up' : 'success',
        'current_question' => $current_question,
        'current_question_seconds' => $current_question_seconds,
        'banked_time_seconds' => $banked_time_seconds,
        'timer_policy' => $timer_policy,
        'q_index' => $server_q_index,
        'q_remaining' => $server_q_remaining,
        'global_remaining' => $server_global_remaining,
        'finished' => $time_up,
        'server_now' => $now,
        'violation_count' => $violationCount,
        'violation_detection' => $detection_active,
        'violation_ignored' => $violation_ignored,
        'live_status' => $status,
        'log_synced' => true
    ]);
} catch (PDOException $e) {
    error_log("update_live_status error: " . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'An error occurred updating live status.']);
}
?>
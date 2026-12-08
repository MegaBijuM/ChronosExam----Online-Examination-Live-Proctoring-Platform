<?php
/**
 * ChronosExam - Result report (print / save as PDF)
 *
 *   ?exam_id=ID                       -> Scorecard
 *                                         students : simple (marks, %, grade, pass/fail, counts)
 *                                         teachers : detailed (sections, every answer, correct answer, time)
 *   ?exam_id=ID&view=sheet            -> Right / Wrong sheet (NO correct answers shown)
 *                                         students : only when the admin has allowed it
 *   ?exam_id=ID&view=key              -> Questions + correct answers sheet (teacher / admin only)
 *                                         teachers : always, for their own exams
 *   add &autoprint=1 to open the print dialog straight away (choose "Save as PDF")
 *   staff can add &student_id=ID to open one student's report
 *
 * Admin switch (system_settings table):
 *   student_answer_sheet_download  (default 0 = off)
 */
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$role = $_SESSION['role'] ?? '';
$uid  = intval($_SESSION['user_id']);
$isStaff = in_array($role, ['teacher', 'admin'], true);
if (!$isStaff && $role !== 'student') {
    header("Location: login.php");
    exit;
}

/* ---------- small helpers ---------- */
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Plain readable text: removes tags, decodes &#039; style entities, optional shortening. */
function rtxt($s, $max = 0) {
    $s = html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if ($max > 0 && mb_strlen($s) > $max) {
        $s = rtrim(mb_substr($s, 0, $max - 1)) . '…';
    }
    return $s;
}

$exam_id = intval($_GET['exam_id'] ?? 0);
if ($exam_id <= 0) {
    die("Invalid Examination ID. Please select an exam from your dashboard.");
}

$view = $_GET['view'] ?? 'score';
if (!in_array($view, ['score', 'sheet', 'key'], true)) $view = 'score';

/* ---------- admin permissions ---------- */
$allowStudentSheet = (getSetting($pdo, 'student_answer_sheet_download', '0') === '1');

/* ---------- exam ---------- */
$exStmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :eid LIMIT 1");
$exStmt->execute([':eid' => $exam_id]);
$exam = $exStmt->fetch(PDO::FETCH_ASSOC);
if (!$exam) {
    die("Examination not found.");
}

if ($role === 'teacher' && intval($exam['teacher_id']) !== $uid) {
    http_response_code(403);
    die("Access Denied: this examination belongs to another teacher.");
}

/* ---------- who may open which view ---------- */
if ($view === 'key') {
    if (!$isStaff) {
        http_response_code(403);
        die("The answer key is only available to teachers.");
    }
}
if ($view === 'sheet' && $role === 'student' && !$allowStudentSheet) {
    die("Downloading the right / wrong sheet has not been enabled by the Administrator.");
}

/* =====================================================================
   ANSWER KEY VIEW (per exam, no student needed)
   ===================================================================== */
$keyRows = [];
if ($view === 'key') {
    $kStmt = $pdo->prepare("
        SELECT q.*, es.title AS section_title
        FROM questions q
        LEFT JOIN exam_sections es ON es.section_id = q.section_id
        WHERE q.exam_id = :eid
        ORDER BY " . chronos_question_order_sql('q', 'es'));
    $kStmt->execute([':eid' => $exam_id]);
    $keyRows = $kStmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =====================================================================
   SCORECARD / SHEET VIEW (needs one student's submission)
   ===================================================================== */
$student = null; $result = null; $items = []; $timeMap = [];
$score = 0; $total_marks = 0; $percentage = 0; $is_passed = false;
$grade = ''; $gradeNote = '';
$cnt = ['correct' => 0, 'partial' => 0, 'wrong' => 0, 'skipped' => 0, 'pending' => 0];
$sections = [];
$student_id = 0;

if ($view !== 'key') {
    if ($role === 'student') {
        $student_id = $uid;
    } else {
        $student_id = intval($_GET['student_id'] ?? 0);
        if ($student_id <= 0) {
            $look = $pdo->prepare("SELECT student_id FROM student_results WHERE exam_id = :eid ORDER BY submitted_at DESC LIMIT 1");
            $look->execute([':eid' => $exam_id]);
            $student_id = intval($look->fetchColumn() ?: 0);
        }
    }
    if ($student_id <= 0) {
        die("No student has submitted this examination yet.");
    }

    $uStmt = $pdo->prepare("SELECT user_id, username, full_name, email, reg_no, course, class_section, class, semester FROM users WHERE user_id = :uid");
    $uStmt->execute([':uid' => $student_id]);
    $student = $uStmt->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        die("Candidate record could not be found.");
    }

    $rStmt = $pdo->prepare("SELECT * FROM student_results WHERE exam_id = :eid AND student_id = :sid ORDER BY submitted_at DESC, result_id DESC LIMIT 1");
    $rStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $result = $rStmt->fetch(PDO::FETCH_ASSOC);
    if (!$result) {
        die("No assessment submission record found for Examination ID #" . h($exam_id) . ".");
    }

    // Visibility rules (unchanged)
    if ($role === 'student' && intval($exam['results_published'] ?? 0) !== 1) {
        die("Scores for this assessment are currently pending publication by the educator.");
    }
    if ($role === 'teacher' && intval($exam['teacher_results_published'] ?? 1) !== 1) {
        die("Results for this assessment are currently hidden by the Administrator.");
    }
    if ($role === 'student' && intval($result['eval_pending'] ?? 0) > 0) {
        die("Your final score is not ready yet. Some answers are still waiting for your teacher to mark them.");
    }

    // Time spent per question (teacher detail only)
    if ($isStaff && $view === 'score') {
        try {
            $tStmt = $pdo->prepare("SELECT question_id, SUM(seconds_spent) AS secs FROM exam_telemetry_logs WHERE exam_id = :eid AND student_id = :sid GROUP BY question_id");
            $tStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $t) $timeMap[intval($t['question_id'])] = intval($t['secs']);
        } catch (PDOException $e) { /* telemetry is optional */ }
    }

    // Every question of the student's latest attempt, graded with the same rules as marking
    $aStmt = $pdo->prepare("SELECT attempt_id FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
    $aStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $attempt_id = intval($aStmt->fetchColumn() ?: 0);

    if ($attempt_id > 0) {
        $iStmt = $pdo->prepare("
            SELECT aq.options_map, aq.answered_option, aq.answer_data, aq.marks_awarded, aq.eval_status, aq.teacher_feedback, aq.timed_out,
                   q.question_id, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_option, q.marks,
                   q.question_type, q.question_data, es.title AS section_title
            FROM attempt_questions aq
            JOIN questions q ON q.question_id = aq.question_id
            LEFT JOIN exam_sections es ON es.section_id = q.section_id
            WHERE aq.attempt_id = :aid
            ORDER BY aq.display_order ASC");
        $iStmt->execute([':aid' => $attempt_id]);
        $items = $iStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $sumMax = 0;
    foreach ($items as $i => $r) {
        $max = max(0, intval($r['marks'] ?: 1));
        $g = chronos_grade_question($r, $r['answered_option'], $r['options_map'], $r['answer_data'], $r['marks_awarded']);
        if ($g['status'] === 'pending')        $state = 'pending';
        elseif ($g['status'] === 'unanswered') $state = 'skipped';
        elseif ($max > 0 && $g['awarded'] >= $max) $state = 'correct';
        elseif ($g['awarded'] > 0)             $state = 'partial';
        else                                   $state = 'wrong';

        $items[$i]['_max']   = $max;
        $items[$i]['_got']   = intval($g['awarded']);
        $items[$i]['_state'] = $state;
        $cnt[$state]++;
        $sumMax += $max;

        $sec = ($r['section_title'] !== null && $r['section_title'] !== '') ? $r['section_title'] : 'General';
        if (!isset($sections[$sec])) $sections[$sec] = ['title' => $sec, 'earned' => 0, 'total' => 0, 'count' => 0, 'correct' => 0];
        $sections[$sec]['earned']  += intval($g['awarded']);
        $sections[$sec]['total']   += $max;
        $sections[$sec]['count']++;
        if ($state === 'correct') $sections[$sec]['correct']++;
    }

    $score       = intval($result['score'] ?? 0);
    $total_marks = intval($result['total_marks'] ?? 0);
    if ($total_marks <= 0) $total_marks = $sumMax;
    $percentage  = ($total_marks > 0) ? round(($score / $total_marks) * 100, 1) : 0;
    $is_passed   = ($percentage >= 40);

    if     ($percentage >= 90) { $grade = 'A+'; $gradeNote = 'Distinction'; }
    elseif ($percentage >= 75) { $grade = 'A';  $gradeNote = 'First Class with Distinction'; }
    elseif ($percentage >= 60) { $grade = 'B';  $gradeNote = 'First Class'; }
    elseif ($percentage >= 50) { $grade = 'C';  $gradeNote = 'Second Class'; }
    elseif ($percentage >= 40) { $grade = 'D';  $gradeNote = 'Pass'; }
    else                       { $grade = 'F';  $gradeNote = 'Re-test advised'; }
}

/* ---------- page meta ---------- */
$displayName = '';
if ($student) $displayName = !empty($student['full_name']) ? $student['full_name'] : $student['username'];
$regNo   = $student ? ($student['reg_no'] ?: 'CHR-STU-' . str_pad($student_id, 4, '0', STR_PAD_LEFT)) : '';
$classTx = $student ? ($student['class_section'] ?: ($student['class'] ?: '-')) : '';
$submittedAt = ($result && !empty($result['submitted_at'])) ? date('d M Y, h:i A', strtotime($result['submitted_at'])) : '';
$reportHash = strtoupper(substr(hash('sha256', "CHRONOS-REPORT-{$exam_id}-{$student_id}-" . ($result['submitted_at'] ?? 'key')), 0, 12));

$isTeacherCopy = ($isStaff && $view === 'score');
if ($view === 'key')        { $docTitle = 'Answer Key'; $docSub = 'Questions and correct answers - teacher copy'; }
elseif ($view === 'sheet')  { $docTitle = 'Right / Wrong Sheet'; $docSub = 'Question-wise result summary'; }
else                        { $docTitle = 'Exam Result'; $docSub = $isTeacherCopy ? 'Detailed report - teacher copy' : 'Your performance summary'; }

$backUrl = ($role === 'student') ? 'student_dashboard.php' : (($role === 'teacher') ? 'teacher_results.php' : 'admin_dashboard.php');
$stuQs   = $isStaff && $student_id > 0 ? '&student_id=' . $student_id : '';
$scoreUrl = 'print_exam_report.php?exam_id=' . $exam_id . $stuQs;
$sheetUrl = $scoreUrl . '&view=sheet&autoprint=1';
$keyUrl   = 'print_exam_report.php?exam_id=' . $exam_id . '&view=key&autoprint=1';

$stateMeta = [
    'correct' => ['Correct',        'st-correct', 'bi-check-circle-fill'],
    'partial' => ['Partly correct', 'st-partial', 'bi-dash-circle-fill'],
    'wrong'   => ['Wrong',          'st-wrong',   'bi-x-circle-fill'],
    'skipped' => ['Not attempted',  'st-skipped', 'bi-slash-circle'],
    'pending' => ['Awaiting marks', 'st-pending', 'bi-hourglass-split'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h($docTitle . ' - ' . $exam['title']); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <style>
        /* Standalone light report: deliberately NOT using chronos-theme.css (its dark theme made this page unreadable) */
        :root {
            --ink: #111827; --muted: #6b7280; --line: #e5e7eb; --soft: #f3f4f6; --paper: #ffffff;
            --blue: #2563eb; --blue-soft: #eff6ff;
            --green: #16a34a; --green-soft: #f0fdf4;
            --red: #dc2626; --red-soft: #fef2f2;
            --amber: #d97706; --amber-soft: #fffbeb;
            --grey-soft: #f3f4f6;
        }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { background: #eef2f7; color: var(--ink); font-family: "Segoe UI", Roboto, Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.5; -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        .topbar { position: sticky; top: 0; z-index: 50; background: #ffffff; border-bottom: 1px solid var(--line); padding: 10px 20px; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; }
        .topbar .left, .topbar .right { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--ink); font-weight: 600; font-size: 13px; text-decoration: none; cursor: pointer; }
        .btn:hover { background: var(--soft); }
        .btn.primary { background: var(--blue); border-color: var(--blue); color: #fff; }
        .btn.primary:hover { background: #1d4ed8; }

        .page { max-width: 820px; margin: 24px auto; background: var(--paper); border: 1px solid var(--line); border-radius: 14px; padding: 34px 38px; box-shadow: 0 6px 24px rgba(15, 23, 42, 0.06); }

        .doc-head { text-align: center; margin-bottom: 22px; }
        .doc-icon { width: 58px; height: 58px; border-radius: 50%; background: var(--blue-soft); color: var(--blue); display: inline-flex; align-items: center; justify-content: center; font-size: 26px; }
        .doc-head h1 { margin: 10px 0 2px; font-size: 26px; font-weight: 700; }
        .doc-head .sub { color: var(--muted); font-size: 13px; }
        .doc-head .brand { color: var(--muted); font-size: 11px; letter-spacing: 1.2px; text-transform: uppercase; margin-top: 4px; }

        .teacher-flag { background: var(--amber-soft); border: 1px solid #fde68a; color: #92400e; border-radius: 8px; padding: 8px 12px; font-size: 12.5px; margin-bottom: 16px; display: flex; gap: 8px; align-items: center; }

        .info { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 18px; }
        .info .cell { background: #f9fafb; border: 1px solid var(--line); border-radius: 10px; padding: 9px 13px; }
        .info .lbl { font-size: 11px; color: var(--muted); text-transform: uppercase; letter-spacing: .5px; font-weight: 600; }
        .info .val { font-size: 14.5px; font-weight: 600; color: var(--ink); word-break: break-word; }
        .info .cell.wide { grid-column: 1 / -1; }

        .tiles { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 12px; }
        .tile { border-radius: 10px; padding: 12px 14px; border: 1px solid var(--line); }
        .tile .lbl { font-size: 12px; font-weight: 600; margin-bottom: 2px; }
        .tile .num { font-size: 26px; font-weight: 700; line-height: 1.15; }
        .tile .num small { font-size: 14px; font-weight: 600; opacity: .7; }
        .tile .note { font-size: 11.5px; color: var(--muted); }
        .t-blue  { background: var(--blue-soft);  border-color: #bfdbfe; } .t-blue .lbl, .t-blue .num  { color: #1d4ed8; }
        .t-green { background: var(--green-soft); border-color: #bbf7d0; } .t-green .lbl, .t-green .num { color: #15803d; }
        .t-red   { background: var(--red-soft);   border-color: #fecaca; } .t-red .lbl, .t-red .num   { color: #b91c1c; }
        .t-grey  { background: var(--grey-soft);  border-color: var(--line); } .t-grey .lbl, .t-grey .num { color: #374151; }
        .t-amber { background: var(--amber-soft); border-color: #fde68a; } .t-amber .lbl, .t-amber .num { color: #b45309; }
        .verdict { display: inline-block; padding: 4px 16px; border-radius: 999px; font-weight: 700; font-size: 18px; letter-spacing: .5px; }
        .verdict.pass { background: #dcfce7; color: #166534; }
        .verdict.fail { background: #fee2e2; color: #991b1b; }

        h2.sec { font-size: 15px; margin: 22px 0 8px; font-weight: 700; display: flex; align-items: center; gap: 8px; }
        h2.sec .count { color: var(--muted); font-weight: 500; font-size: 12.5px; margin-left: auto; }

        table.grid { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        table.grid th { background: #1f2937; color: #fff; text-align: left; padding: 8px 10px; font-weight: 600; font-size: 12px; }
        table.grid td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; color: var(--ink); }
        table.grid tr:nth-child(even) td { background: #f9fafb; }
        table.grid .c { text-align: center; white-space: nowrap; }
        table.grid .qn { font-weight: 700; color: var(--muted); white-space: nowrap; }
        table.grid .small { font-size: 11.5px; color: var(--muted); }
        table.grid .ans { word-break: break-word; }
        table.grid tr { page-break-inside: avoid; }
        thead { display: table-header-group; }

        .chip { display: inline-flex; align-items: center; gap: 4px; padding: 2px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
        .st-correct { background: #dcfce7; color: #166534; border-color: #86efac; }
        .st-partial { background: #fef3c7; color: #92400e; border-color: #fcd34d; }
        .st-wrong   { background: #fee2e2; color: #991b1b; border-color: #fca5a5; }
        .st-skipped { background: #f3f4f6; color: #4b5563; border-color: #d1d5db; }
        .st-pending { background: #dbeafe; color: #1e40af; border-color: #93c5fd; }

        .opts { margin-top: 3px; font-size: 11.5px; color: var(--muted); }
        .opts .ok { color: #15803d; font-weight: 700; }
        .keyans { color: #15803d; font-weight: 600; }

        .foot { margin-top: 24px; padding-top: 12px; border-top: 1px solid var(--line); display: flex; justify-content: space-between; gap: 12px; color: var(--muted); font-size: 11.5px; flex-wrap: wrap; }

        @media (max-width: 640px) {
            .page { margin: 0; border-radius: 0; padding: 20px 16px; }
            .tiles { grid-template-columns: 1fr 1fr; }
            .info { grid-template-columns: 1fr; }
            table.grid { font-size: 11.5px; }
        }
        @media print {
            @page { size: A4 portrait; margin: 12mm; }
            body { background: #fff; font-size: 12px; }
            .no-print { display: none !important; }
            .page { max-width: 100%; margin: 0; border: none; border-radius: 0; box-shadow: none; padding: 0; }
            .tiles, .info, .teacher-flag { page-break-inside: avoid; }
        }
    </style>
</head>
<body>

    <!-- SCREEN-ONLY ACTION BAR -->
    <div class="topbar no-print">
        <div class="left">
            <?php if ($view === 'score'): ?>
                <a class="btn" href="<?php echo h($backUrl); ?>"><i class="bi bi-arrow-left"></i> Back</a>
            <?php elseif ($view === 'sheet'): ?>
                <a class="btn" href="<?php echo h($scoreUrl); ?>"><i class="bi bi-arrow-left"></i> Back to Result</a>
            <?php else: ?>
                <a class="btn" href="<?php echo h($backUrl); ?>"><i class="bi bi-arrow-left"></i> Back</a>
            <?php endif; ?>
            <span style="color:var(--muted);font-size:12.5px;">Exam code: <strong style="color:var(--ink);"><?php echo h($exam['exam_code']); ?></strong></span>
        </div>
        <div class="right">
            <?php if ($view === 'score' && $role === 'student' && $allowStudentSheet): ?>
                <a class="btn" href="<?php echo h($sheetUrl); ?>" target="_blank"><i class="bi bi-file-earmark-pdf"></i> Right / Wrong Sheet (PDF)</a>
            <?php endif; ?>
            <?php if ($view !== 'key' && $isStaff): ?>
                <a class="btn" href="<?php echo h($keyUrl); ?>" target="_blank"><i class="bi bi-key"></i> Answer Key (PDF)</a>
            <?php endif; ?>
            <button type="button" class="btn primary" onclick="window.print();"><i class="bi bi-printer"></i> Print / Save as PDF</button>
        </div>
    </div>

    <div class="page">

        <div class="doc-head">
            <div class="doc-icon"><i class="bi <?php echo $view === 'key' ? 'bi-key' : ($view === 'sheet' ? 'bi-list-check' : 'bi-trophy'); ?>"></i></div>
            <h1><?php echo h($docTitle); ?></h1>
            <div class="sub"><?php echo h($docSub); ?></div>
            <div class="brand">ChronosExam</div>
        </div>

        <?php if ($isTeacherCopy || $view === 'key'): ?>
            <div class="teacher-flag"><i class="bi bi-shield-lock-fill"></i> Teacher copy - contains answers. Do not hand this page to students.</div>
        <?php endif; ?>

        <?php /* ================= ANSWER KEY ================= */ ?>
        <?php if ($view === 'key'): ?>

            <div class="info">
                <div class="cell wide"><div class="lbl">Exam</div><div class="val"><?php echo h($exam['title']); ?></div></div>
                <div class="cell"><div class="lbl">Subject</div><div class="val"><?php echo h($exam['subject']); ?></div></div>
                <div class="cell"><div class="lbl">Exam Code</div><div class="val"><?php echo h($exam['exam_code']); ?></div></div>
            </div>

            <h2 class="sec"><i class="bi bi-key" style="color:var(--blue)"></i> Questions &amp; correct answers <span class="count"><?php echo count($keyRows); ?> questions</span></h2>
            <?php if (count($keyRows) > 0): ?>
            <table class="grid">
                <thead><tr><th style="width:6%">#</th><th style="width:50%">Question</th><th>Correct answer</th><th class="c" style="width:9%">Marks</th></tr></thead>
                <tbody>
                <?php $lastSec = null; foreach ($keyRows as $n => $q):
                    $qt = chronos_qtype_key($q['question_type'] ?? 'mcq');
                    $sec = ($q['section_title'] !== null && $q['section_title'] !== '') ? $q['section_title'] : null;
                    if ($sec !== $lastSec && $sec !== null): ?>
                        <tr><td colspan="4" style="background:#e5e7eb;font-weight:700;"><?php echo h($sec); ?></td></tr>
                    <?php endif; $lastSec = $sec; ?>
                    <tr>
                        <td class="qn"><?php echo $n + 1; ?></td>
                        <td>
                            <?php echo nl2br(h(trim(html_entity_decode(strip_tags((string)$q['question_text']), ENT_QUOTES | ENT_HTML5, 'UTF-8')))); ?>
                            <div class="small"><?php echo h(chronos_qtype_label($qt)); ?><?php if (!empty($q['difficulty'])): ?> &middot; <?php echo h($q['difficulty']); ?><?php endif; ?></div>
                            <?php if (in_array($qt, ['mcq', 'tf', 'pseudocode', 'image'], true)): ?>
                                <div class="opts">
                                <?php foreach (['A', 'B', 'C', 'D'] as $L): $ov = rtxt($q['option_' . strtolower($L)] ?? ''); if ($ov === '') continue; ?>
                                    <div class="<?php echo (strtoupper((string)$q['correct_option']) === $L) ? 'ok' : ''; ?>"><?php echo $L; ?>. <?php echo h($ov); ?></div>
                                <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="ans keyans"><?php $ct = rtxt(chronos_correct_answer_text($q)); echo $ct !== '' ? h($ct) : '<span class="small">Marked manually by the teacher</span>'; ?></td>
                        <td class="c"><?php echo max(0, intval($q['marks'] ?: 1)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <p style="color:var(--muted);">This exam has no questions yet.</p>
            <?php endif; ?>

        <?php /* ================= SCORECARD + SHEET ================= */ ?>
        <?php else: ?>

            <div class="info">
                <div class="cell"><div class="lbl">Student</div><div class="val"><?php echo h($displayName); ?></div></div>
                <div class="cell"><div class="lbl">Register No.</div><div class="val"><?php echo h($regNo); ?></div></div>
                <div class="cell wide"><div class="lbl">Exam</div><div class="val"><?php echo h($exam['title']); ?></div></div>
                <div class="cell"><div class="lbl">Subject</div><div class="val"><?php echo h($exam['subject']); ?></div></div>
                <div class="cell"><div class="lbl">Exam Code</div><div class="val"><?php echo h($exam['exam_code']); ?></div></div>
                <?php if ($isTeacherCopy): ?>
                    <div class="cell"><div class="lbl">Course / Class</div><div class="val"><?php echo h(($student['course'] ?: '-') . ' / ' . $classTx); ?></div></div>
                    <div class="cell"><div class="lbl">Duration</div><div class="val"><?php echo h($exam['duration']); ?> minutes</div></div>
                <?php endif; ?>
                <div class="cell wide"><div class="lbl">Submitted on</div><div class="val"><?php echo h($submittedAt); ?></div></div>
            </div>

            <div class="tiles">
                <div class="tile t-blue"><div class="lbl">Total Score</div><div class="num"><?php echo $score; ?><small> / <?php echo $total_marks; ?></small></div></div>
                <div class="tile t-grey"><div class="lbl">Percentage</div><div class="num"><?php echo $percentage; ?>%</div></div>
                <div class="tile t-grey"><div class="lbl">Grade</div><div class="num"><?php echo h($grade); ?></div><div class="note"><?php echo h($gradeNote); ?></div></div>
                <div class="tile <?php echo $is_passed ? 't-green' : 't-red'; ?>">
                    <div class="lbl">Result</div>
                    <div class="verdict <?php echo $is_passed ? 'pass' : 'fail'; ?>"><?php echo $is_passed ? 'PASSED' : 'FAILED'; ?></div>
                    <div class="note">Pass mark: 40%</div>
                </div>
            </div>

            <?php if (count($items) > 0): ?>
            <div class="tiles">
                <div class="tile t-green"><div class="lbl">Correct Answers</div><div class="num"><?php echo $cnt['correct']; ?></div></div>
                <div class="tile t-red"><div class="lbl">Wrong Answers</div><div class="num"><?php echo $cnt['wrong']; ?></div></div>
                <div class="tile t-grey"><div class="lbl">Not Attempted</div><div class="num"><?php echo $cnt['skipped']; ?></div></div>
                <?php if ($cnt['partial'] > 0): ?>
                    <div class="tile t-amber"><div class="lbl">Partly Correct</div><div class="num"><?php echo $cnt['partial']; ?></div></div>
                <?php elseif ($cnt['pending'] > 0): ?>
                    <div class="tile t-amber"><div class="lbl">Awaiting Marks</div><div class="num"><?php echo $cnt['pending']; ?></div></div>
                <?php else: ?>
                    <div class="tile t-blue"><div class="lbl">Total Questions</div><div class="num"><?php echo count($items); ?></div></div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php /* ---- Teacher detail: sections ---- */ ?>
            <?php if ($isTeacherCopy && count($sections) > 0): ?>
                <h2 class="sec"><i class="bi bi-diagram-3" style="color:var(--blue)"></i> Section-wise performance</h2>
                <table class="grid">
                    <thead><tr><th>Section</th><th class="c">Questions</th><th class="c">Correct</th><th class="c">Marks</th><th class="c">Score %</th></tr></thead>
                    <tbody>
                    <?php foreach ($sections as $s): $sp = $s['total'] > 0 ? round(($s['earned'] / $s['total']) * 100) : 0; ?>
                        <tr>
                            <td><?php echo h($s['title']); ?></td>
                            <td class="c"><?php echo $s['count']; ?></td>
                            <td class="c"><?php echo $s['correct']; ?></td>
                            <td class="c"><?php echo $s['earned']; ?> / <?php echo $s['total']; ?></td>
                            <td class="c"><?php echo $sp; ?>%</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php /* ---- Teacher detail: every answer ---- */ ?>
            <?php if ($isTeacherCopy && count($items) > 0): ?>
                <h2 class="sec"><i class="bi bi-list-check" style="color:var(--blue)"></i> Question-by-question analysis <span class="count">time shown as min:sec</span></h2>
                <table class="grid">
                    <thead><tr><th style="width:5%">#</th><th style="width:30%">Question</th><th style="width:20%">Student's answer</th><th style="width:20%">Correct answer</th><th class="c">Marks</th><th class="c">Time</th><th class="c">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $n => $r):
                        $qa = ['question_type' => $r['question_type'], 'question_data' => $r['question_data'], 'correct_option' => $r['correct_option'],
                               'option_a' => $r['option_a'], 'option_b' => $r['option_b'], 'option_c' => $r['option_c'], 'option_d' => $r['option_d']];
                        $given = rtxt(chronos_student_answer_text($qa, $r['answered_option'], $r['answer_data'], $r['options_map']), 220);
                        $right = rtxt(chronos_correct_answer_text($qa), 220);
                        $secs  = $timeMap[intval($r['question_id'])] ?? null;
                        $sm    = $stateMeta[$r['_state']];
                    ?>
                        <tr>
                            <td class="qn"><?php echo $n + 1; ?></td>
                            <td>
                                <?php echo h(rtxt($r['question_text'], 140)); ?>
                                <div class="small"><?php echo h(chronos_qtype_label($r['question_type'])); ?><?php if (!empty($r['timed_out'])): ?> &middot; timed out<?php endif; ?></div>
                            </td>
                            <td class="ans"><?php echo $given !== '' ? h($given) : '<span class="small">-</span>'; ?></td>
                            <td class="ans keyans"><?php echo $right !== '' ? h($right) : '<span class="small">Manual</span>'; ?></td>
                            <td class="c"><?php echo $r['_got']; ?> / <?php echo $r['_max']; ?></td>
                            <td class="c"><?php echo $secs !== null ? floor($secs / 60) . ':' . str_pad($secs % 60, 2, '0', STR_PAD_LEFT) : '-'; ?></td>
                            <td class="c"><span class="chip <?php echo $sm[1]; ?>"><?php echo h($sm[0]); ?></span></td>
                        </tr>
                        <?php if (!empty($r['teacher_feedback'])): ?>
                        <tr><td></td><td colspan="6" class="small"><strong>Teacher feedback:</strong> <?php echo h(rtxt($r['teacher_feedback'], 300)); ?></td></tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <?php /* ---- Right / wrong sheet (never shows the correct answer) ---- */ ?>
            <?php if ($view === 'sheet'): ?>
                <h2 class="sec"><i class="bi bi-list-check" style="color:var(--blue)"></i> Your answers <span class="count"><?php echo count($items); ?> questions</span></h2>
                <?php if (count($items) > 0): ?>
                <table class="grid">
                    <thead><tr><th style="width:7%">#</th><th>Question</th><th class="c" style="width:18%">Result</th><th class="c" style="width:12%">Marks</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $n => $r): $sm = $stateMeta[$r['_state']]; ?>
                        <tr>
                            <td class="qn"><?php echo $n + 1; ?></td>
                            <td><?php echo h(rtxt($r['question_text'], 160)); ?></td>
                            <td class="c"><span class="chip <?php echo $sm[1]; ?>"><i class="bi <?php echo $sm[2]; ?>"></i> <?php echo h($sm[0]); ?></span></td>
                            <td class="c"><?php echo $r['_got']; ?> / <?php echo $r['_max']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                    <p style="color:var(--muted);">A question-wise breakdown is not available for this submission.</p>
                <?php endif; ?>
            <?php endif; ?>

        <?php endif; ?>

        <div class="foot">
            <span>Generated on <?php echo date('d M Y, h:i A'); ?></span>
            <span>Ref: <?php echo h($reportHash); ?></span>
        </div>

    </div>

    <script>
        (function () {
            var params = new URLSearchParams(window.location.search);
            if (params.get('autoprint') === '1') {
                window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 500); });
            }
        })();
    </script>
</body>
</html>
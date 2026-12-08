<?php
session_start();
require 'includes/db.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'], true)) {
    header("Location: login.php");
    exit;
}

$result_id = intval($_GET['result_id'] ?? 0);
if ($result_id <= 0) {
    echo "Invalid Result ID.";
    exit;
}

// Fetch the result along with e.teacher_id to enforce ownership
$resStmt = $pdo->prepare("
    SELECT r.*, e.title, e.exam_mode, e.teacher_id, COALESCE(e.teacher_results_published, 1) AS teacher_results_published, u.full_name, u.username as student_name, u.reg_no 
    FROM student_results r 
    JOIN exams e ON r.exam_id = e.exam_id 
    JOIN users u ON r.student_id = u.user_id 
    WHERE r.result_id = :rid
    LIMIT 1
");
$resStmt->execute([':rid' => $result_id]);
$result = $resStmt->fetch();

if (!$result) {
    echo "Result not found.";
    exit;
}

// Enforce teacher ownership check (only admin OR the teacher who owns the exam can review)
if ($_SESSION['role'] !== 'admin' && intval($result['teacher_id']) !== intval($_SESSION['user_id'])) {
    http_response_code(403);
    die("Access Denied: You do not have permission to review this attempt.");
}

// Respect the admin's per-exam Teacher result switch
if ($_SESSION['role'] !== 'admin' && intval($result['teacher_results_published']) !== 1) {
    http_response_code(403);
    die("Results for this exam are currently hidden by the Administrator.");
}

$exam_id    = intval($result['exam_id']);
$student_id = intval($result['student_id']);
$display_student_name = !empty($result['full_name']) ? $result['full_name'] : $result['student_name'];

// Fetch the attempt if it exists
$attStmt = $pdo->prepare("SELECT * FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
$attStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
$attempt = $attStmt->fetch();

$questions = [];
if ($attempt) {
    // Join with attempt_questions
    $aqStmt = $pdo->prepare("
        SELECT aq.*, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_option, q.marks,
               q.question_type, q.question_data, q.image_path, q.section_id, es.title AS section_title, es.sort_order AS section_order
        FROM attempt_questions aq 
        JOIN questions q ON aq.question_id = q.question_id 
        LEFT JOIN exam_sections es ON es.section_id = q.section_id
        WHERE aq.attempt_id = :aid 
        ORDER BY aq.display_order ASC
    ");
    $aqStmt->execute([':aid' => $attempt['attempt_id']]);
    $questions = $aqStmt->fetchAll();
}

if (empty($questions)) {
    // Fallback if attempt_questions rows were not mapped
    $qStmt = $pdo->prepare("
        SELECT q.*, aq.options_map, aq.answered_option, aq.answer_data, aq.marks_awarded, aq.eval_status, aq.teacher_feedback, aq.timed_out,
               es.title AS section_title, es.sort_order AS section_order
        FROM questions q 
        LEFT JOIN attempt_questions aq 
            ON q.question_id = aq.question_id AND aq.exam_id = :eid1 AND aq.student_id = :sid
        LEFT JOIN exam_sections es ON es.section_id = q.section_id
        WHERE q.exam_id = :eid2 
        ORDER BY COALESCE(es.sort_order, 9999) ASC, q.sort_order ASC, q.question_id ASC
    ");
    $qStmt->execute([':eid1' => $exam_id, ':sid' => $student_id, ':eid2' => $exam_id]);
    $questions = $qStmt->fetchAll();
}

// Grade every question once (all types, teacher marks override) and build per-section totals
$review_rows = [];
$sec_totals  = [];
$pending_total = 0;
$timedout_total = 0;
foreach ($questions as $i => $q) {
    $qtype = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $marks = max(0, intval($q['marks'] ?? 1));
    $g = chronos_grade_question($q, $q['answered_option'] ?? null, $q['options_map'] ?? null, $q['answer_data'] ?? null, $q['marks_awarded'] ?? null);
    $secTitle = !empty($q['section_title']) ? $q['section_title'] : 'General';
    if (!isset($sec_totals[$secTitle])) $sec_totals[$secTitle] = ['earned' => 0, 'total' => 0, 'count' => 0, 'pending' => 0];
    $sec_totals[$secTitle]['earned'] += $g['awarded'];
    $sec_totals[$secTitle]['total']  += $marks;
    $sec_totals[$secTitle]['count']++;
    if (intval($q['timed_out'] ?? 0) === 1 && $g['status'] === 'unanswered') { $timedout_total++; }
    if ($g['status'] === 'pending') { $sec_totals[$secTitle]['pending']++; $pending_total++; }
    $review_rows[$i] = ['type' => $qtype, 'marks' => $marks, 'grade' => $g, 'section' => $secTitle];
}
$review_can_mark = ($pending_total > 0) || in_array(true, array_map(function($r){ return !chronos_qtypes()[$r['type']]['auto']; }, $review_rows), true);

// Fetch WebRTC Snapshots
$snapshots = [];
try {
    $snapStmt = $pdo->prepare("SELECT * FROM proctor_snapshots WHERE exam_id = :eid AND student_id = :sid ORDER BY created_at ASC");
    $snapStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $snapshots = $snapStmt->fetchAll();
} catch (PDOException $e) {
    $snapshots = [];
}

// Find format name
$format_name = "Default";
$assigned_fid = $attempt['assigned_format_id'] ?? ($result['assigned_format_id'] ?? null);
if (!empty($assigned_fid)) {
    $fStmt = $pdo->prepare("SELECT format_name FROM exam_formats WHERE format_id = :fid LIMIT 1");
    $fStmt->execute([':fid' => $assigned_fid]);
    $fRow = $fStmt->fetch();
    if ($fRow && !empty($fRow['format_name'])) {
        $format_name = $fRow['format_name'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Attempt - <?php echo htmlspecialchars($display_student_name, ENT_QUOTES, 'UTF-8'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
    <script>
        (function() {
            var t = localStorage.getItem('chronos_theme');
            if (t && t !== 'signature') {
                document.documentElement.setAttribute('data-theme', t);
            }
        })();
    </script>
    <style>
        .snapshot-img { width: 100%; border-radius: 8px; border: 2px solid var(--accent-emerald, #10b981); }
    </style>
</head>
<body class="p-3 p-md-4">
    <div class="container-fluid">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-0">
                    <i class="bi bi-card-checklist text-emerald me-1"></i>
                    Paper Review: <?php echo htmlspecialchars($display_student_name, ENT_QUOTES, 'UTF-8'); ?>
                    (<?php echo htmlspecialchars($result['reg_no'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?>)
                </h4>
                <small class="text-muted">Assessment: <strong><?php echo htmlspecialchars($result['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong></small>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="badge bg-success fs-6">Score: <?php echo intval($result['score']); ?> / <?php echo intval($result['total_marks']); ?></span>
                <?php if ($pending_total > 0): ?>
                    <span class="badge bg-warning text-dark fs-6"><i class="bi bi-hourglass-split me-1"></i>Marking pending: <?php echo $pending_total; ?></span>
                <?php endif; ?>
                <?php if ($timedout_total > 0): ?>
                    <span class="badge text-white fs-6" style="background:#3b82f6;"><i class="bi bi-alarm me-1"></i>Timed out: <?php echo $timedout_total; ?></span>
                <?php endif; ?>
                <?php if ($review_can_mark): ?>
                    <a href="grade_essays.php?result_id=<?php echo $result_id; ?>" class="btn btn-emerald btn-sm fw-bold"><i class="bi bi-pencil-square me-1"></i>Mark</a>
                <?php endif; ?>
                <span class="badge bg-info text-dark fs-6">Format: <?php echo htmlspecialchars($format_name, ENT_QUOTES, 'UTF-8'); ?></span>
                <button class="btn btn-secondary btn-sm" onclick="window.close()">Close Review</button>
            </div>
        </div>

        <?php if (!empty($snapshots)): ?>
        <div class="card card-modern p-4 mb-4">
            <h5 class="fw-bold text-danger mb-3"><i class="bi bi-camera-video-fill me-1"></i> Proctoring Timeline Snapshots</h5>
            <div class="row g-2">
                <?php foreach ($snapshots as $snap): ?>
                    <div class="col-6 col-md-2 text-center">
                        <img src="<?php echo htmlspecialchars($snap['image_data'], ENT_QUOTES, 'UTF-8'); ?>" class="snapshot-img mb-1" alt="Snapshot">
                        <small class="text-muted"><?php echo htmlspecialchars(date('H:i:s', strtotime($snap['created_at'] ?? 'now')), ENT_QUOTES, 'UTF-8'); ?></small>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (count($sec_totals) > 1 || (count($sec_totals) === 1 && key($sec_totals) !== 'General')): ?>
        <div class="card card-modern p-4 mb-4">
            <h5 class="fw-bold mb-3"><i class="bi bi-diagram-3 text-emerald me-1"></i> Section-wise Score</h5>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Section</th><th class="text-center">Questions</th><th class="text-center">Score</th><th class="text-center">Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($sec_totals as $sTitle => $sv): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo htmlspecialchars($sTitle, ENT_QUOTES, 'UTF-8'); ?></td>
                            <td class="text-center"><?php echo $sv['count']; ?></td>
                            <td class="text-center fw-bold"><?php echo $sv['earned']; ?> / <?php echo $sv['total']; ?></td>
                            <td class="text-center"><?php echo $sv['pending'] > 0 ? '<span class="badge bg-warning text-dark">Marking pending (' . $sv['pending'] . ')</span>' : '<span class="badge bg-success-subtle text-success border border-success">Complete</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <div class="card card-modern p-4">
            <h5 class="fw-bold mb-4"><i class="bi bi-list-check text-emerald me-1"></i> Exam Questions (Snapshot Accurate)</h5>
            <?php $lastSection = null; foreach ($questions as $index => $q): 
                $rv = $review_rows[$index];
                $qtype = $rv['type']; $g = $rv['grade']; $qMarks = $rv['marks'];
                $is_letter = chronos_qtype_is_letter($qtype);
                $options_map = json_decode($q['options_map'] ?? '{}', true);
                $base_options = [
                    'A' => $q['option_a'] ?? '',
                    'B' => $q['option_b'] ?? '',
                    'C' => $q['option_c'] ?? '',
                    'D' => $q['option_d'] ?? ''
                ];
                $answered_raw = isset($q['answered_option']) ? strtoupper(trim((string)$q['answered_option'])) : '';
                $correct_orig = strtoupper(trim((string)($q['correct_option'] ?? '')));

                $display_options = [];
                if (!empty($options_map) && is_array($options_map)) {
                    foreach ($options_map as $display_letter => $original_letter) {
                        $dispU = strtoupper(trim((string)$display_letter));
                        $origU = strtoupper(trim((string)$original_letter));
                        $display_options[$dispU] = [
                            'text'        => $base_options[$origU] ?? '',
                            'is_correct'  => ($origU === $correct_orig),
                            'is_selected' => ($answered_raw !== '' && $answered_raw === $dispU)
                        ];
                    }
                } else {
                    foreach ($base_options as $letter => $text) {
                        $letU = strtoupper(trim((string)$letter));
                        $display_options[$letU] = [
                            'text'        => $text,
                            'is_correct'  => ($letU === $correct_orig),
                            'is_selected' => ($answered_raw !== '' && $answered_raw === $letU)
                        ];
                    }
                }
            ?>
                <?php if (count($sec_totals) > 1 && $lastSection !== $rv['section']): $lastSection = $rv['section']; ?>
                    <div class="fw-bold text-uppercase small text-emerald border-bottom pb-1 mb-3 mt-2"><i class="bi bi-bookmark-fill me-1"></i><?php echo htmlspecialchars($rv['section'], ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <div class="mb-4 pb-3 border-bottom">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <h6 class="fw-bold mb-1">Q<?php echo ($index + 1); ?>: <?php echo htmlspecialchars(strip_tags($q['question_text'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></h6>
                        <div class="d-flex flex-wrap gap-1 justify-content-end flex-shrink-0">
                            <span class="badge bg-light text-muted border"><i class="bi <?php echo chronos_qtype_icon($qtype); ?> me-1"></i><?php echo htmlspecialchars(chronos_qtype_label($qtype), ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php if ($g['status'] === 'pending'): ?>
                                <span class="badge bg-warning text-dark">Marking pending</span>
                            <?php elseif ($g['status'] === 'unanswered' && intval($q['timed_out'] ?? 0) === 1): ?>
                                <span class="badge text-white" style="background:#3b82f6;"><i class="bi bi-alarm me-1"></i>Timed out</span>
                            <?php elseif ($g['status'] === 'unanswered'): ?>
                                <span class="badge bg-secondary">Unanswered</span>
                            <?php elseif ($g['correct']): ?>
                                <span class="badge bg-success">Correct</span>
                            <?php elseif ($g['awarded'] > 0): ?>
                                <span class="badge bg-info text-dark">Partial</span>
                            <?php else: ?>
                                <span class="badge bg-danger">Wrong</span>
                            <?php endif; ?>
                            <span class="badge bg-secondary-subtle text-secondary border"><?php echo ($g['status'] === 'pending') ? '?' : $g['awarded']; ?> / <?php echo $qMarks; ?> pt</span>
                        </div>
                    </div>
                    <?php $q_img = $q['image_path'] ?? ''; if ($q_img !== ''): ?>
                        <img src="<?php echo htmlspecialchars($q_img, ENT_QUOTES, 'UTF-8'); ?>" alt="Question image" class="img-fluid rounded border my-2" style="max-height:220px;">
                    <?php endif; ?>
                    <?php if (!$is_letter): ?>
                    <div class="ms-3 mt-2">
                        <?php $stuTxt = chronos_student_answer_text($q, $q['answered_option'] ?? null, $q['answer_data'] ?? null, $q['options_map'] ?? null); $keyTxt = chronos_correct_answer_text($q); ?>
                        <div class="small text-muted fw-bold text-uppercase">Student's answer</div>
                        <div class="p-2 rounded border mb-2" style="white-space: pre-wrap; font-family: <?php echo $qtype === 'coding' ? 'monospace' : 'inherit'; ?>;"><?php if ($stuTxt !== ''): echo htmlspecialchars($stuTxt, ENT_QUOTES, 'UTF-8'); elseif (intval($q['timed_out'] ?? 0) === 1): ?><span style="color:#3b82f6;">Timed out - no answer submitted</span><?php else: ?><span class="text-warning">Unanswered by candidate</span><?php endif; ?></div>
                        <?php if ($keyTxt !== ''): ?>
                            <div class="small text-muted fw-bold text-uppercase"><?php echo in_array($qtype, ['essay','coding'], true) ? 'Rubric / expected answer' : 'Correct answer'; ?></div>
                            <div class="p-2 rounded border border-success-subtle" style="white-space: pre-wrap;"><?php echo htmlspecialchars($keyTxt, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($q['teacher_feedback'])): ?>
                        <div class="ms-3 mt-2 small"><i class="bi bi-chat-left-text text-emerald me-1"></i><strong>Teacher feedback:</strong> <?php echo htmlspecialchars($q['teacher_feedback'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                    <?php if ($is_letter): ?>
                    <div class="ms-3 mt-2">
                        <?php foreach ($display_options as $letter => $optInfo): 
                            $badgeClass = 'bg-secondary';
                            if ($optInfo['is_correct']) {
                                $badgeClass = 'bg-success';
                            } elseif ($optInfo['is_selected'] && !$optInfo['is_correct']) {
                                $badgeClass = 'bg-danger';
                            }
                        ?>
                            <div class="d-flex align-items-center mb-1.5 flex-wrap gap-1">
                                <span class="badge <?php echo $badgeClass; ?> me-2"><?php echo htmlspecialchars($letter, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span><?php echo htmlspecialchars($optInfo['text'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php if ($optInfo['is_correct']): ?>
                                    <span class="badge bg-success-subtle text-success border border-success ms-2 py-0.5 px-2">
                                        <i class="bi bi-check-circle-fill me-1"></i>Correct Key
                                    </span>
                                <?php endif; ?>
                                <?php if ($optInfo['is_selected']): ?>
                                    <span class="badge <?php echo $optInfo['is_correct'] ? 'bg-emerald text-white' : 'bg-danger-subtle text-danger border border-danger'; ?> ms-1 py-0.5 px-2">
                                        <i class="bi <?php echo $optInfo['is_correct'] ? 'bi-person-check-fill' : 'bi-person-x-fill'; ?> me-1"></i>Student Selected
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <?php if ($answered_raw === ''): ?>
                            <div class="small text-warning mt-1"><i class="bi bi-dash-circle me-1"></i>Unanswered by candidate</div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</body>
</html>
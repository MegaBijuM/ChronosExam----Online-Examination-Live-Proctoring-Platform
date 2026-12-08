<?php
session_start();
require 'includes/db.php';

// Safe schema checks
try {
    $cols = $pdo->query("SHOW COLUMNS FROM exam_formats LIKE 'difficulty_level'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE exam_formats ADD COLUMN difficulty_level VARCHAR(20) DEFAULT 'Mixed'");
    }
    $cols2 = $pdo->query("SHOW COLUMNS FROM exams LIKE 'format_distribution_type'")->fetchAll();
    if (empty($cols2)) {
        $pdo->exec("ALTER TABLE exams ADD COLUMN format_distribution_type VARCHAR(50) DEFAULT 'manual'");
    }
} catch (PDOException $e) {}

// Columns for the 6 Exam Timer Modes (shared helper, safe to run repeatedly)
require_once __DIR__ . '/includes/schema_helper.php';
chronos_ensure_timer_schema($pdo);
require_once __DIR__ . '/includes/question_helper.php';
chronos_ensure_question_schema($pdo);   // adds exams.calculator_enabled / exams.violation_detection if missing

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];
$exam_id = intval($_GET['id'] ?? $_GET['exam_id'] ?? $_POST['exam_id'] ?? 0);

if ($exam_id <= 0) {
    header("Location: my_exams.php");
    exit;
}

// Fetch exam details
$stmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :id AND teacher_id = :tid");
$stmt->execute([':id' => $exam_id, ':tid' => $teacher_id]);
$exam = $stmt->fetch();

if (!$exam) {
    $_SESSION['error'] = "Assessment not found or access denied.";
    header("Location: my_exams.php");
    exit;
}

// Current timer mode for the form
$cur_policy = isset($exam['timer_policy']) ? intval($exam['timer_policy']) : 0;
if ($cur_policy < 1 || $cur_policy > 6) {
    $cur_policy = (strtolower($exam['timer_mode'] ?? 'global') === 'individual') ? 3 : 5;
}
$cur_q_time  = intval($exam['q_time_seconds'] ?? 60);
$cur_cap     = intval($exam['carry_cap_seconds'] ?? 30);
$cur_easy    = intval($exam['diff_easy_seconds'] ?? 30);
$cur_medium  = intval($exam['diff_medium_seconds'] ?? 60);
$cur_hard    = intval($exam['diff_hard_seconds'] ?? 90);

// Check if students have already started taking this exam
$chkAttempts = $pdo->prepare("
    SELECT 
        (SELECT COUNT(*) FROM student_attempts WHERE exam_id = :e1) as attempt_count,
        (SELECT COUNT(*) FROM active_exam_sessions WHERE exam_id = :e2) as active_count,
        (SELECT COUNT(*) FROM student_results WHERE exam_id = :e3) as result_count
");
$chkAttempts->execute([':e1' => $exam_id, ':e2' => $exam_id, ':e3' => $exam_id]);
$counts = $chkAttempts->fetch();
$attempt_count = intval($counts['attempt_count'] ?? 0);
$active_count = intval($counts['active_count'] ?? 0);
$result_count = intval($counts['result_count'] ?? 0);
$total_started = $attempt_count + $active_count + $result_count;
$is_locked = ($total_started > 0);

// Count questions
$qCountStmt = $pdo->prepare("SELECT COUNT(*) FROM questions WHERE exam_id = :eid");
$qCountStmt->execute([':eid' => $exam_id]);
$question_count = intval($qCountStmt->fetchColumn());

// Fetch existing format sets
$fStmt = $pdo->prepare("SELECT * FROM exam_formats WHERE exam_id = :eid ORDER BY format_id ASC");
$fStmt->execute([':eid' => $exam_id]);
$existing_formats = $fStmt->fetchAll();

$message = '';
$statusClass = '';

// Fetch all available classes from classes table
$allClasses = $pdo->query("SELECT class_id, class_name, class_code FROM classes ORDER BY class_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_exam_settings'])) {
    if ($is_locked) {
        $message = "Cannot modify assessment parameters: Candidate attempts have already started for this exam.";
        $statusClass = "alert-danger";
    } else {
        $title = trim($_POST['title'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $duration = intval($_POST['duration'] ?? 60);
        $class_id = !empty($_POST['class_id']) ? intval($_POST['class_id']) : null;
        // Timer mode 1-6 (1 Individual, 2 Individual+Carry cap, 3 Strict Global+Individual, 4 Extendable Global+Individual, 5 Global only, 6 Difficulty-based)
        $timer_policy = intval($_POST['timer_policy'] ?? 5);
        if ($timer_policy < 1 || $timer_policy > 6) { $timer_policy = 5; }
        $q_time_seconds      = max(10, min(3600, intval($_POST['q_time_seconds'] ?? $cur_q_time)));
        $carry_cap_seconds   = max(0,  min(3600, intval($_POST['carry_cap_seconds'] ?? $cur_cap)));
        $diff_easy_seconds   = max(10, min(3600, intval($_POST['diff_easy_seconds'] ?? $cur_easy)));
        $diff_medium_seconds = max(10, min(3600, intval($_POST['diff_medium_seconds'] ?? $cur_medium)));
        $diff_hard_seconds   = max(10, min(3600, intval($_POST['diff_hard_seconds'] ?? $cur_hard)));
        // Legacy column kept in sync so older pages keep working
        $timer_mode = in_array($timer_policy, [1, 2, 6]) ? 'individual' : 'global';
        // Modes without a global deadline do not use the duration box: keep a valid stored value
        if (in_array($timer_policy, [1, 2, 6]) && $duration < 5) { $duration = max(5, intval($exam['duration'])); }
        // Keep the duration within the same 5-360 minute range the form allows
        $duration = min($duration, 360);
        $status = $_POST['status'] ?? 'draft';
        $exam_mode = intval($_POST['exam_mode'] ?? 1);
        $format_distribution_type = ($exam_mode === 3) ? ($_POST['format_distribution_type'] ?? 'manual') : null;
        $webcam_proctoring = isset($_POST['webcam_proctoring']) ? 1 : 0;
        $enable_feedback = isset($_POST['enable_feedback']) ? 1 : 0;
        $calculator_enabled = isset($_POST['calculator_enabled']) ? 1 : 0;
        $violation_detection = isset($_POST['violation_detection']) ? 1 : 0;
        $scheduled_date = !empty($_POST['scheduled_date']) ? $_POST['scheduled_date'] : null;
        $scheduled_time = !empty($_POST['scheduled_time']) ? $_POST['scheduled_time'] : null;

        if (empty($title) || empty($subject) || $duration < 5) {
            $message = "Please fill in all required fields. Duration must be at least 5 minutes.";
            $statusClass = "alert-danger";
        } elseif (empty($class_id)) {
            $message = "Target Class / Cohort is required. Please select a class.";
            $statusClass = "alert-danger";
        } elseif (strtolower($status) === 'published' && empty($class_id)) {
            $message = "Assessment cannot be published without selecting a target class.";
            $statusClass = "alert-danger";
        } else {
            // Resolve class name for backward compatibility
            $assignedClassName = '';
            foreach ($allClasses as $cRow) {
                if (intval($cRow['class_id']) === $class_id) {
                    $assignedClassName = $cRow['class_name'];
                    break;
                }
            }

            try {
                $updStmt = $pdo->prepare("
                    UPDATE exams 
                    SET title = :title, 
                        subject = :subject, 
                        duration = :duration, 
                        timer_mode = :timer_mode, 
                        timer_policy = :timer_policy,
                        q_time_seconds = :q_time_seconds,
                        carry_cap_seconds = :carry_cap_seconds,
                        diff_easy_seconds = :diff_easy_seconds,
                        diff_medium_seconds = :diff_medium_seconds,
                        diff_hard_seconds = :diff_hard_seconds,
                        status = :status, 
                        exam_mode = :exam_mode, 
                        format_distribution_type = :format_distribution_type, 
                        webcam_proctoring = :webcam_proctoring,
                        class_id = :class_id,
                        class_assigned = :class_assigned,
                        class = :class,
                        enable_feedback = :enable_feedback,
                        calculator_enabled = :calculator_enabled,
                        violation_detection = :violation_detection,
                        scheduled_date = :scheduled_date,
                        scheduled_time = :scheduled_time
                    WHERE exam_id = :eid AND teacher_id = :tid
                ");
                $updStmt->execute([
                    ':title' => $title,
                    ':subject' => $subject,
                    ':duration' => $duration,
                    ':timer_mode' => $timer_mode,
                    ':timer_policy' => $timer_policy,
                    ':q_time_seconds' => $q_time_seconds,
                    ':carry_cap_seconds' => $carry_cap_seconds,
                    ':diff_easy_seconds' => $diff_easy_seconds,
                    ':diff_medium_seconds' => $diff_medium_seconds,
                    ':diff_hard_seconds' => $diff_hard_seconds,
                    ':status' => $status,
                    ':exam_mode' => $exam_mode,
                    ':format_distribution_type' => $format_distribution_type,
                    ':webcam_proctoring' => $webcam_proctoring,
                    ':class_id' => $class_id,
                    ':class_assigned' => $assignedClassName,
                    ':class' => $assignedClassName,
                    ':enable_feedback' => $enable_feedback,
                    ':calculator_enabled' => $calculator_enabled,
                    ':violation_detection' => $violation_detection,
                    ':scheduled_date' => $scheduled_date,
                    ':scheduled_time' => $scheduled_time,
                    ':eid' => $exam_id,
                    ':tid' => $teacher_id
                ]);

                // Targeted Notifications: If published, notify ONLY students of this specific class
                if (strtolower($status) === 'published' && $class_id) {
                    try {
                        $stus = $pdo->prepare("SELECT user_id FROM users WHERE role = 'student' AND class_id = ?");
                        $stus->execute([$class_id]);
                        $notifTitle = "Exam Published: " . $title;
                        $notifMsg = "Assessment " . $title . " (" . $exam['exam_code'] . ") is now live and published.";
                        $insN = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, 'upcoming_exams.php', 0, :eid, NOW())");
                        foreach ($stus->fetchAll() as $sr) {
                            $chkN = $pdo->prepare("SELECT id FROM notifications WHERE user_id = :uid AND exam_id = :eid AND title = :title LIMIT 1");
                            $chkN->execute([':uid' => $sr['user_id'], ':eid' => $exam_id, ':title' => $notifTitle]);
                            if (!$chkN->fetch()) {
                                $insN->execute([':uid' => $sr['user_id'], ':title' => $notifTitle, ':msg' => $notifMsg, ':eid' => $exam_id]);
                            }
                        }
                    } catch (Exception $e) {}
                }

                // Re-fetch exam data for updated view
                $stmt->execute([':id' => $exam_id, ':tid' => $teacher_id]);
                $exam = $stmt->fetch();

                // Sync Mode 3 Formats
                if ($exam_mode === 3 && !empty($_POST['format_names'])) {
                    $posted_fids = $_POST['format_ids'] ?? [];
                    $posted_names = $_POST['format_names'] ?? [];
                    $posted_diffs = $_POST['format_difficulties'] ?? [];
                    $kept_fids = [];

                    $updFStmt = $pdo->prepare("UPDATE exam_formats SET format_name = :fname, difficulty_level = :diff WHERE format_id = :fid AND exam_id = :eid");
                    $insFStmt = $pdo->prepare("INSERT INTO exam_formats (exam_id, format_name, difficulty_level) VALUES (:eid, :fname, :diff)");

                    foreach ($posted_names as $k => $fName) {
                        $fNameClean = trim($fName);
                        if (empty($fNameClean)) continue;
                        $fDiff = trim($posted_diffs[$k] ?? 'Mixed');
                        $fid = intval($posted_fids[$k] ?? 0);

                        if ($fid > 0) {
                            $updFStmt->execute([':fname' => $fNameClean, ':diff' => $fDiff, ':fid' => $fid, ':eid' => $exam_id]);
                            $kept_fids[] = $fid;
                        } else {
                            $insFStmt->execute([':eid' => $exam_id, ':fname' => $fNameClean, ':diff' => $fDiff]);
                            $kept_fids[] = $pdo->lastInsertId();
                        }
                    }

                    // Delete removed format sets if no attempts are tied to them
                    if (!empty($kept_fids)) {
                        $inClause = implode(',', array_map('intval', $kept_fids));
                        $pdo->exec("DELETE FROM exam_formats WHERE exam_id = $exam_id AND format_id NOT IN ($inClause)");
                    }
                }

                $message = "Assessment parameters updated successfully!";
                $statusClass = "alert-success";

                // Refresh exam data
                $stmt->execute([':id' => $exam_id, ':tid' => $teacher_id]);
                $exam = $stmt->fetch();

                $fStmt->execute([':eid' => $exam_id]);
                $existing_formats = $fStmt->fetchAll();

            } catch (PDOException $e) {
                $message = "Database Error: " . $e->getMessage();
                $statusClass = "alert-danger";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Assessment <?php echo htmlspecialchars($exam['exam_code']); ?> - ChronosExam Educator</title>
    <!-- Bootstrap CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <!-- Chronos SaaS Theme -->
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
        .sidebar { 
            min-height: 100vh; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 260px; 
            z-index: 100; 
        }
        .main-content { 
            margin-left: 260px; 
            padding: 30px; 
            min-height: 100vh;
        }
        @media (max-width: 991px) {
            .sidebar { position: relative; width: 100%; min-height: auto; }
            .main-content { margin-left: 0; padding: 20px; }
        }
        .locked-field-notice {
            background-color: var(--table-header);
            border-left: 4px solid var(--bs-warning);
        }
    </style>
</head>
<body>

    <!-- LEFT SIDEBAR -->
    <div class="sidebar d-flex flex-column justify-content-between">
        <div>
            <div class="brand-box">
                <div class="brand-badge" style="width: 34px; height: 34px; font-size: 1.15rem;">C</div>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>
            <div class="list-group list-group-flush mt-3">
                <a href="teacher_dashboard.php" class="list-group-item"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item active"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php?exam_id=<?php echo $exam_id; ?>" class="list-group-item"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="teacher_live_monitor.php" class="list-group-item"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
                <a href="teacher_profile.php" class="list-group-item"><i class="bi bi-person-lines-fill me-2"></i> Profile Settings</a>
            </div>
        </div>

        <div class="p-3 border-top" style="border-color: var(--sidebar-border) !important;">
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div class="row justify-content-center">
            <div class="col-lg-9">

                <!-- HEADER PANEL -->
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="badge bg-primary bg-opacity-10 text-primary fw-bold fs-6">
                                <?php echo htmlspecialchars($exam['exam_code']); ?>
                            </span>
                            <?php if ($is_locked): ?>
                                <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25 fw-bold">
                                    <i class="bi bi-lock-fill me-1"></i> Locked from Editing
                                </span>
                            <?php else: ?>
                                <span class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 fw-bold">
                                    <i class="bi bi-unlock-fill me-1"></i> Editable (No Attempts Yet)
                                </span>
                            <?php endif; ?>
                        </div>
                        <h4 class="fw-bold mb-0 text-dark">
                            Edit Assessment: <?php echo htmlspecialchars($exam['title']); ?>
                        </h4>
                        <small class="text-muted">Manage core configurations, timing, randomization modes, and format sets.</small>
                    </div>

                    <div class="d-flex align-items-center gap-2">
                        <a href="add_questions.php?exam_id=<?php echo $exam_id; ?>" class="btn btn-emerald btn-sm px-3 fw-bold">
                            <i class="bi bi-patch-plus me-1"></i> Manage Questions (<?php echo $question_count; ?>)
                        </a>
                        <a href="my_exams.php" class="btn btn-outline-secondary btn-sm px-3">
                            <i class="bi bi-arrow-left me-1"></i> Back to Catalog
                        </a>
                    </div>
                </div>

                <?php if (!empty($message)): ?>
                    <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-4 mb-4">
                        <?php echo $message; ?>
                    </div>
                <?php endif; ?>

                <?php if ($is_locked): ?>
                    <!-- LOCK INDICATOR CALLOUT -->
                    <div class="card card-modern p-4 mb-4 border-warning shadow-sm" style="border-left: 5px solid #f59e0b !important;">
                        <div class="d-flex align-items-start gap-3">
                            <div class="avatar-circle bg-warning text-dark flex-shrink-0" style="width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                                <i class="bi bi-lock-fill fs-3"></i>
                            </div>
                            <div>
                                <h5 class="fw-bold mb-1 text-dark">Assessment Locked from Modifications</h5>
                                <p class="text-muted small mb-2">
                                    This exam has <strong><?php echo $attempt_count; ?></strong> student attempt(s), 
                                    <strong><?php echo $active_count; ?></strong> active session(s), and 
                                    <strong><?php echo $result_count; ?></strong> submitted result(s). 
                                    To protect grading fidelity, candidate scorecards, and live telemetry, basic settings cannot be edited after an assessment has commenced.
                                </p>
                                <div class="d-flex flex-wrap gap-2 pt-1">
                                    <a href="teacher_results.php" class="btn btn-sm btn-outline-primary fw-bold">
                                        <i class="bi bi-bar-chart-fill me-1"></i> View Results
                                    </a>
                                    <a href="teacher_live_monitor.php" class="btn btn-sm btn-outline-danger fw-bold">
                                        <i class="bi bi-broadcast me-1"></i> Live Monitor
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- EDIT FORM CARD -->
                <div class="card card-modern p-4 p-md-5">
                    <form action="edit_exam.php" method="POST">
                        <input type="hidden" name="save_exam_settings" value="1">
                        <input type="hidden" name="exam_id" value="<?php echo $exam_id; ?>">

                        <!-- SECTION 1: BASICS -->
                        <h5 class="fw-bold mb-3 text-dark pb-2 border-bottom">
                            <i class="bi bi-info-circle text-emerald me-2"></i> 1. Assessment Information
                        </h5>

                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Exam Title <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="title" value="<?php echo htmlspecialchars($exam['title']); ?>" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                            <div class="form-text small">Title displayed to students on their dashboard and instruction screen.</div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Subject / Course <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="subject" value="<?php echo htmlspecialchars($exam['subject']); ?>" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Target Class / Cohort <span class="text-danger">*</span></label>
                                <select name="class_id" class="form-select" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <option value="">-- Select Class / Cohort --</option>
                                    <?php foreach ($allClasses as $cls): ?>
                                        <option value="<?php echo $cls['class_id']; ?>" <?php echo (intval($exam['class_id'] ?? 0) === intval($cls['class_id'])) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($cls['class_name'] . ' (' . $cls['class_code'] . ')'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text small">Assessment is strictly restricted to students in this cohort.</div>
                            </div>
                        </div>

                        <!-- SECTION 2: TIMING & MODES -->
                        <h5 class="fw-bold mb-3 text-dark pb-2 border-bottom pt-2">
                            <i class="bi bi-hourglass-split text-emerald me-2"></i> 2. Timing & Delivery Algorithms
                        </h5>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6" id="durationWrap">
                                <label class="form-label fw-bold small text-uppercase">Exam Duration (Minutes) <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" name="duration" id="editDuration" min="5" max="360" value="<?php echo intval($exam['duration']); ?>" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <div class="form-text small">Global time limit for the whole exam.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">
                                    Exam Timer Mode
                                    <i class="bi bi-info-circle ms-1" id="timerModeInfoIcon" data-bs-toggle="tooltip" data-bs-placement="right" title="Pick a mode to see how it works"></i>
                                </label>
                                <select class="form-select" name="timer_policy" id="editTimerMode" onchange="applyTimerMode()" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <option value="1" <?php echo ($cur_policy === 1) ? 'selected' : ''; ?> title="Each question has its own timer. No global deadline. Unused time is discarded. Exam ends when all questions are completed.">Mode 1: Individual Timer Only</option>
                                    <option value="2" <?php echo ($cur_policy === 2) ? 'selected' : ''; ?> title="Each question has its own timer. Unused time carries forward to the next question, up to a cap. No global deadline.">Mode 2: Individual Timer with Carry-Forward Cap</option>
                                    <option value="3" <?php echo ($cur_policy === 3) ? 'selected' : ''; ?> title="Global and individual timers both run. Unused time carries forward (capped). The global deadline stays fixed and the exam auto-submits when it expires.">Mode 3: Strict Global + Individual Timer</option>
                                    <option value="4" <?php echo ($cur_policy === 4) ? 'selected' : ''; ?> title="Global and individual timers both run. Unused time carries forward and extends the global deadline (bonus is never counted twice). Auto-submits when the extended deadline expires.">Mode 4: Extendable Global + Individual Timer</option>
                                    <option value="5" <?php echo ($cur_policy === 5) ? 'selected' : ''; ?> title="Only the global timer runs. Students manage their own time across questions. No carry-forward. Auto-submits when time is up.">Mode 5: Global Timer Only</option>
                                    <option value="6" <?php echo ($cur_policy === 6) ? 'selected' : ''; ?> title="Each question's starting time depends on its difficulty (Easy, Medium, Hard). No global deadline. Unused time is discarded.">Mode 6: Difficulty-Based Individual Timer</option>
                                </select>
                            </div>
                        </div>

                        <!-- Mode parameters: appear right under the dropdown, editable, defaults fill any blank value -->
                        <div class="row g-3 mb-3 p-3 mx-0 rounded-3 border" id="timerParams" style="background: var(--table-header);">
                            <div class="col-md-4" id="paramQTime">
                                <label class="form-label fw-bold small text-uppercase">Time per question (seconds)</label>
                                <input type="number" class="form-control" name="q_time_seconds" id="inputQTime" min="10" max="3600" value="<?php echo $cur_q_time; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <div class="form-text small">Starting time given to every question.</div>
                            </div>
                            <div class="col-md-4" id="paramCap">
                                <label class="form-label fw-bold small text-uppercase">Carry-forward cap (seconds)</label>
                                <input type="number" class="form-control" name="carry_cap_seconds" id="inputCarryCap" min="0" max="3600" value="<?php echo $cur_cap; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <div class="form-text small">Most unused time that can roll into the next question.</div>
                            </div>
                            <div class="col-12" id="paramDiff">
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label fw-bold small text-uppercase">Easy question (seconds)</label>
                                        <input type="number" class="form-control" name="diff_easy_seconds" id="inputDiffEasy" min="10" max="3600" value="<?php echo $cur_easy; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label fw-bold small text-uppercase">Medium question (seconds)</label>
                                        <input type="number" class="form-control" name="diff_medium_seconds" id="inputDiffMedium" min="10" max="3600" value="<?php echo $cur_medium; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label fw-bold small text-uppercase">Hard question (seconds)</label>
                                        <input type="number" class="form-control" name="diff_hard_seconds" id="inputDiffHard" min="10" max="3600" value="<?php echo $cur_hard; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    </div>
                                </div>
                                <div class="form-text small">Each question's difficulty is set on the Add Questions page.</div>
                            </div>
                        </div>
                        <!-- Dynamic helper: explains the selected timer mode -->
                        <div class="p-3 mb-3 rounded-3 border" id="timerHelpBox" style="background: var(--table-header);">
                            <div class="fw-bold small mb-1" id="timerHelpTitle"></div>
                            <div class="small" id="timerHelpText"></div>
                            <ul class="small mb-0 mt-2 ps-3" id="timerHelpPoints"></ul>
                        </div>


                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Scheduled Date</label>
                                <input type="date" class="form-control" name="scheduled_date" value="<?php echo htmlspecialchars($exam['scheduled_date'] ?? ''); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <div class="form-text small">Scheduled examination date for candidate portals.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Scheduled Time</label>
                                <input type="time" class="form-control" name="scheduled_time" value="<?php echo !empty($exam['scheduled_time']) ? date('H:i', strtotime($exam['scheduled_time'])) : ''; ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <div class="form-text small">Scheduled start time for candidate access.</div>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-bold small text-uppercase">Exam Delivery Mode</label>
                            <select class="form-select" name="exam_mode" id="editExamMode" onchange="toggleEditMode3Settings()" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                <option value="1" <?php echo (intval($exam['exam_mode']) === 1) ? 'selected' : ''; ?>>Mode 1: Sequential (Fixed sequence for all candidates)</option>
                                <option value="2" <?php echo (intval($exam['exam_mode']) === 2) ? 'selected' : ''; ?>>Mode 2: Random Snapshot (Unique random selection per student on entry)</option>
                                <option value="3" <?php echo (intval($exam['exam_mode']) === 3) ? 'selected' : ''; ?>>Mode 3: Advanced Formats/Sets (A/B/C Sets & Shuffled Options)</option>
                            </select>
                            <div class="form-text small">Distribution engine governing question selection and option shuffling.</div>
                        </div>

                        <!-- MODE 3 FORMAT ALLOCATION & SETS CONFIGURATION -->
                        <?php 
                            $currDist = $exam['format_distribution_type'] ?? 'manual';
                            $showM3 = (intval($exam['exam_mode']) === 3);
                        ?>
                        <div id="editMode3Section" class="p-3 mb-4 rounded-3 border border-emerald shadow-sm" style="display: <?php echo $showM3 ? 'block' : 'none'; ?>; background: var(--table-header);">
                            <div class="d-flex align-items-center gap-2 mb-3">
                                <div class="p-2 rounded-2 bg-emerald bg-opacity-10 text-emerald">
                                    <i class="bi bi-layers-half fs-5"></i>
                                </div>
                                <div>
                                    <h6 class="fw-bold mb-0 text-emerald">Mode 3: Format Allocation & Question Sets</h6>
                                    <small class="text-muted">Configure candidate distribution policies and define question set difficulty tiers.</small>
                                </div>
                            </div>

                            <!-- Allocation Strategy Choice -->
                            <label class="form-label small fw-bold text-uppercase mb-2">Format Allocation Strategy</label>
                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <div class="card h-100 p-3 border format-option-card <?php echo ($currDist === 'manual') ? 'active' : ''; ?>" id="editAllocCardManual" onclick="<?php echo $is_locked ? '' : "selectEditAlloc('manual')"; ?>" style="cursor: pointer; transition: all 0.2s ease; <?php echo ($currDist === 'manual') ? 'border-color: var(--accent-emerald) !important;' : ''; ?>">
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="format_distribution_type" id="editAllocManual" value="manual" <?php echo ($currDist === 'manual') ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?> onchange="highlightEditAllocCards()">
                                            <label class="form-check-label fw-bold text-dark" for="editAllocManual">
                                                <i class="bi bi-person-gear text-primary me-1"></i> Option A: Manual Allocation
                                            </label>
                                        </div>
                                        <small class="text-muted ps-4 pt-1 d-block">
                                            Teacher manually assigns Set A, Set B, etc., to specific enrolled students.
                                        </small>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="card h-100 p-3 border format-option-card <?php echo ($currDist === 'round_robin') ? 'active' : ''; ?>" id="editAllocCardRoundRobin" onclick="<?php echo $is_locked ? '' : "selectEditAlloc('round_robin')"; ?>" style="cursor: pointer; transition: all 0.2s ease; <?php echo ($currDist === 'round_robin') ? 'border-color: var(--accent-emerald) !important;' : ''; ?>">
                                        <div class="form-check">
                                            <input class="form-check-input" type="radio" name="format_distribution_type" id="editAllocRoundRobin" value="round_robin" <?php echo ($currDist === 'round_robin') ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?> onchange="highlightEditAllocCards()">
                                            <label class="form-check-label fw-bold text-dark" for="editAllocRoundRobin">
                                                <i class="bi bi-shuffle text-emerald me-1"></i> Option B: Auto-Distribute (Round Robin)
                                            </label>
                                        </div>
                                        <small class="text-muted ps-4 pt-1 d-block">
                                            The system automatically distributes the created formats evenly across the enrolled students when the exam is activated.
                                        </small>
                                    </div>
                                </div>
                            </div>

                            <!-- Format Sets Definition with Difficulty Level -->
                            <div class="mb-2">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <label class="form-label small fw-bold text-uppercase mb-0">Format Sets &amp; Difficulty Organization</label>
                                    <?php if (!$is_locked): ?>
                                        <button type="button" class="btn btn-emerald btn-sm fw-bold px-3 py-1.5 shadow-sm d-inline-flex align-items-center gap-1.5" onclick="addEditFormatSetRow()" id="btnEditAddFormatSet">
                                            <i class="bi bi-plus-circle-fill"></i> Add Format Set
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div id="editFormatSetsContainer" class="d-flex flex-column gap-2">
                                    <?php if (!empty($existing_formats)): ?>
                                        <?php foreach ($existing_formats as $idx => $ef): 
                                            $fDiff = $ef['difficulty_level'] ?? 'Mixed';
                                        ?>
                                            <div class="row g-2 align-items-center format-set-row p-2 border rounded-2" style="background-color: var(--card-bg);">
                                                <input type="hidden" name="format_ids[]" value="<?php echo $ef['format_id']; ?>">
                                                <div class="col-md-6">
                                                    <div class="input-group input-group-sm">
                                                        <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                                                        <input type="text" class="form-control" name="format_names[]" value="<?php echo htmlspecialchars($ef['format_name']); ?>" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                    </div>
                                                </div>
                                                <div class="col-md-5">
                                                    <div class="input-group input-group-sm">
                                                        <span class="input-group-text fw-bold bg-light"><i class="bi bi-speedometer2 me-1"></i> Difficulty</span>
                                                        <select class="form-select" name="format_difficulties[]" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                            <option value="Mixed" <?php echo ($fDiff === 'Mixed') ? 'selected' : ''; ?>>Mixed (Default)</option>
                                                            <option value="Easy" <?php echo ($fDiff === 'Easy') ? 'selected' : ''; ?>>Easy</option>
                                                            <option value="Medium" <?php echo ($fDiff === 'Medium') ? 'selected' : ''; ?>>Medium</option>
                                                            <option value="Hard" <?php echo ($fDiff === 'Hard') ? 'selected' : ''; ?>>Hard</option>
                                                        </select>
                                                    </div>
                                                </div>
                                                <div class="col-md-1 text-end">
                                                    <?php if ($idx === 0 || $is_locked): ?>
                                                        <button type="button" class="btn btn-sm btn-outline-secondary disabled py-1 px-2" disabled title="Primary set or locked"><i class="bi bi-lock"></i></button>
                                                    <?php else: ?>
                                                        <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="removeEditFormatSetRow(this)" title="Remove Set"><i class="bi bi-trash"></i></button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <!-- Fallback Default Set A & Set B -->
                                        <div class="row g-2 align-items-center format-set-row p-2 border rounded-2" style="background-color: var(--card-bg);">
                                            <input type="hidden" name="format_ids[]" value="0">
                                            <div class="col-md-6">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                                                    <input type="text" class="form-control" name="format_names[]" value="Set A" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                </div>
                                            </div>
                                            <div class="col-md-5">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-speedometer2 me-1"></i> Difficulty</span>
                                                    <select class="form-select" name="format_difficulties[]" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                        <option value="Mixed" selected>Mixed (Default)</option>
                                                        <option value="Easy">Easy</option>
                                                        <option value="Medium">Medium</option>
                                                        <option value="Hard">Hard</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="col-md-1 text-end">
                                                <button type="button" class="btn btn-sm btn-outline-secondary disabled py-1 px-2" disabled><i class="bi bi-lock"></i></button>
                                            </div>
                                        </div>
                                        <div class="row g-2 align-items-center format-set-row p-2 border rounded-2" style="background-color: var(--card-bg);">
                                            <input type="hidden" name="format_ids[]" value="0">
                                            <div class="col-md-6">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                                                    <input type="text" class="form-control" name="format_names[]" value="Set B" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                </div>
                                            </div>
                                            <div class="col-md-5">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-speedometer2 me-1"></i> Difficulty</span>
                                                    <select class="form-select" name="format_difficulties[]" <?php echo $is_locked ? 'disabled' : ''; ?>>
                                                        <option value="Mixed" selected>Mixed (Default)</option>
                                                        <option value="Easy">Easy</option>
                                                        <option value="Medium">Medium</option>
                                                        <option value="Hard">Hard</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="col-md-1 text-end">
                                                <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="removeEditFormatSetRow(this)" title="Remove Set"><i class="bi bi-trash"></i></button>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="form-text small mt-2">
                                    <i class="bi bi-info-circle me-1"></i> Difficulty ratings help organize and distribute question pools accurately across candidates.
                                </div>
                            </div>
                        </div>

                        <!-- SECTION 3: PUBLISHING & SECURITY -->
                        <h5 class="fw-bold mb-3 text-dark pb-2 border-bottom pt-2">
                            <i class="bi bi-shield-check text-emerald me-2"></i> 3. Security & Visibility
                        </h5>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Publishing Status</label>
                                <select class="form-select" name="status">
                                    <option value="Published" <?php echo (strtolower($exam['status']) === 'published') ? 'selected' : ''; ?>>Published (Available for students)</option>
                                    <option value="Draft" <?php echo (strtolower($exam['status']) === 'draft') ? 'selected' : ''; ?>>Draft (Hidden until questions completed)</option>
                                    <option value="Locked" <?php echo (strtolower($exam['status']) === 'locked') ? 'selected' : ''; ?>>Locked (Closed to entries)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">WebRTC Webcam Proctoring</label>
                                <div class="form-check form-switch pt-2">
                                    <input class="form-check-input" type="checkbox" name="webcam_proctoring" id="editWebcamProctoring" value="1" <?php echo (intval($exam['webcam_proctoring'] ?? 0) === 1) ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="editWebcamProctoring">Enable AI Snapshots & Proctoring</label>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Student Feedback & Rating</label>
                                <div class="form-check form-switch pt-2">
                                    <input class="form-check-input" type="checkbox" name="enable_feedback" id="editEnableFeedback" value="1" <?php echo (intval($exam['enable_feedback'] ?? 0) === 1) ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="editEnableFeedback">Enable Student Feedback & Rating</label>
                                </div>
                                <div class="form-text small">Prompts students for 5-star rating & commentary immediately upon submission.</div>
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Built-in Calculator</label>
                                <div class="form-check form-switch pt-2">
                                    <input class="form-check-input" type="checkbox" name="calculator_enabled" id="editCalculator" value="1" <?php echo (intval($exam['calculator_enabled'] ?? 0) === 1) ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="editCalculator">Allow on-screen calculator</label>
                                </div>
                                <div class="form-text small">Adds a calculator button inside the exam.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-bold small text-uppercase">Tab-Switch Warnings</label>
                                <div class="form-check form-switch pt-2">
                                    <input class="form-check-input" type="checkbox" name="violation_detection" id="editViolationDetection" value="1" <?php echo (intval($exam['violation_detection'] ?? 1) === 1) ? 'checked' : ''; ?> <?php echo $is_locked ? 'disabled' : ''; ?>>
                                    <label class="form-check-label fw-semibold" for="editViolationDetection">Warn &amp; log tab / window switches</label>
                                </div>
                                <div class="form-text small">When off, leaving the tab is ignored for this exam.</div>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 border-top">
                            <a href="my_exams.php" class="btn btn-outline-secondary px-4 fw-bold">
                                <i class="bi bi-x-circle me-1"></i> Cancel
                            </a>

                            <div class="d-flex gap-2">
                                <a href="add_questions.php?exam_id=<?php echo $exam_id; ?>" class="btn btn-outline-emerald fw-bold px-3">
                                    <i class="bi bi-pencil-square me-1"></i> Edit Questions (<?php echo $question_count; ?>)
                                </a>
                                <?php if ($is_locked): ?>
                                    <button type="button" class="btn btn-secondary px-4 fw-bold disabled" disabled title="Assessment locked from modifications">
                                        <i class="bi bi-lock-fill me-1"></i> Locked from Editing
                                    </button>
                                <?php else: ?>
                                    <button type="submit" class="btn btn-emerald fw-bold px-5 py-2.5 shadow-sm">
                                        <i class="bi bi-check2-circle me-1"></i> Save Changes
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>

                    </form>
                </div>

            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script src="assets/js/chronos_timepicker.js"></script>

    <script>
        // === EXAM TIMER MODES ===
        const TIMER_LOCKED = <?php echo $is_locked ? 'true' : 'false'; ?>;
        const TIMER_MODES = {
            1: { title: 'Mode 1: Individual Timer Only', text: 'Each question has its own countdown.',
                 points: ['No global deadline.', 'Unused time is discarded when the student moves on.', 'The exam ends when every question is completed.'],
                 global: false, qtime: true, cap: false, diff: false },
            2: { title: 'Mode 2: Individual Timer with Carry-Forward Cap', text: 'Each question has its own countdown, and saved time helps on the next question.',
                 points: ['Unused time carries forward to the next question, up to the cap you set.', 'No global deadline.', 'The exam ends when every question is completed.'],
                 global: false, qtime: true, cap: true, diff: false },
            3: { title: 'Mode 3: Strict Global + Individual Timer', text: 'A fixed overall deadline and a per-question countdown run together.',
                 points: ['Unused time carries forward to the next question (capped).', 'The global deadline never moves.', 'The exam auto-submits when the global timer expires.'],
                 global: true, qtime: true, cap: true, diff: false },
            4: { title: 'Mode 4: Extendable Global + Individual Timer', text: 'Per-question timers run inside a global deadline that students can extend by working fast.',
                 points: ['Unused time carries forward to the next question.', 'Earned time extends the global deadline, and a bonus is never counted twice.', 'The exam auto-submits when the extended deadline expires.'],
                 global: true, qtime: true, cap: true, diff: false },
            5: { title: 'Mode 5: Global Timer Only', text: 'One countdown for the whole exam.',
                 points: ['Students manage their own time across questions.', 'No carry-forward.', 'The exam auto-submits when the global timer expires.'],
                 global: true, qtime: false, cap: false, diff: false },
            6: { title: 'Mode 6: Difficulty-Based Individual Timer', text: 'Each question starts with a time that depends on its difficulty.',
                 points: ['Easy, Medium and Hard questions each get their own starting time.', 'No global deadline.', 'Unused time is discarded.'],
                 global: false, qtime: false, cap: false, diff: true }
        };

        // Default values pre-filled into the timer fields (user can change them)
        const TIMER_DEFAULTS = { inputQTime: 60, inputCarryCap: 30, inputDiffEasy: 30, inputDiffMedium: 60, inputDiffHard: 90 };

        function fillTimerDefaults(ids) {
            ids.forEach(id => {
                const el = document.getElementById(id);
                if (!el) return;
                const v = parseInt(el.value);
                const min = parseInt(el.min) || 0;
                // Fill only when blank/invalid, so saved or typed values are kept
                if (el.value === '' || isNaN(v) || v < min) el.value = TIMER_DEFAULTS[id];
            });
        }

        function setParamVisible(wrapId, inputIds, visible) {
            const wrap = document.getElementById(wrapId);
            if (wrap) wrap.style.display = visible ? '' : 'none';
            inputIds.forEach(id => { const el = document.getElementById(id); if (el) el.disabled = TIMER_LOCKED || !visible; });
        }

        function applyTimerMode() {
            const sel = document.getElementById('editTimerMode');
            const m = TIMER_MODES[parseInt(sel.value)] || TIMER_MODES[5];

            document.getElementById('timerHelpTitle').textContent = m.title;
            document.getElementById('timerHelpText').textContent = m.text;
            document.getElementById('timerHelpPoints').innerHTML = m.points.map(p => '<li>' + p + '</li>').join('');

            // Hover tooltip on the info icon mirrors the helper text
            const icon = document.getElementById('timerModeInfoIcon');
            if (icon) {
                const tipText = m.title + ' - ' + m.text + ' ' + m.points.join(' ');
                icon.setAttribute('title', tipText);
                icon.setAttribute('data-bs-original-title', tipText);
                if (window.bootstrap && bootstrap.Tooltip) {
                    const inst = bootstrap.Tooltip.getInstance(icon);
                    if (inst) inst.dispose();
                    new bootstrap.Tooltip(icon);
                }
            }

            // Global duration is only used by modes with a global deadline
            const durWrap = document.getElementById('durationWrap');
            if (durWrap) durWrap.style.display = m.global ? '' : 'none';
            // A hidden field must not be 'required', otherwise the browser blocks Save on a control the user cannot see
            const durInput = document.getElementById('editDuration');
            if (durInput) durInput.required = !!m.global;
            if (!TIMER_LOCKED) {
                if (m.qtime) fillTimerDefaults(['inputQTime']);
                if (m.cap)   fillTimerDefaults(['inputCarryCap']);
                if (m.diff)  fillTimerDefaults(['inputDiffEasy', 'inputDiffMedium', 'inputDiffHard']);
            }
            setParamVisible('paramQTime', ['inputQTime'], m.qtime);
            setParamVisible('paramCap', ['inputCarryCap'], m.cap);
            setParamVisible('paramDiff', ['inputDiffEasy', 'inputDiffMedium', 'inputDiffHard'], m.diff);
            const params = document.getElementById('timerParams');
            if (params) params.style.display = (m.qtime || m.cap || m.diff) ? '' : 'none';
        }

        document.addEventListener('DOMContentLoaded', applyTimerMode);

        function toggleEditMode3Settings() {
            const em = document.getElementById('editExamMode');
            const sec = document.getElementById('editMode3Section');
            if (em && sec) {
                sec.style.display = (em.value === '3') ? 'block' : 'none';
            }
        }

        function selectEditAlloc(val) {
            if (val === 'manual') {
                const el = document.getElementById('editAllocManual');
                if (el) el.checked = true;
            } else {
                const el = document.getElementById('editAllocRoundRobin');
                if (el) el.checked = true;
            }
            highlightEditAllocCards();
        }

        function highlightEditAllocCards() {
            const manualChecked = document.getElementById('editAllocManual')?.checked;
            const cardM = document.getElementById('editAllocCardManual');
            const cardR = document.getElementById('editAllocCardRoundRobin');
            if (cardM && cardR) {
                if (manualChecked) {
                    cardM.style.borderColor = 'var(--accent-emerald)';
                    cardM.style.boxShadow = '0 0 0 1px var(--accent-emerald)';
                    cardR.style.borderColor = 'var(--border-color)';
                    cardR.style.boxShadow = 'none';
                } else {
                    cardR.style.borderColor = 'var(--accent-emerald)';
                    cardR.style.boxShadow = '0 0 0 1px var(--accent-emerald)';
                    cardM.style.borderColor = 'var(--border-color)';
                    cardM.style.boxShadow = 'none';
                }
            }
        }

        function getAlphabetLetter(index) {
            let s = '';
            while (index >= 0) {
                s = String.fromCharCode((index % 26) + 65) + s;
                index = Math.floor(index / 26) - 1;
            }
            return s;
        }

        function addEditFormatSetRow() {
            const container = document.getElementById('editFormatSetsContainer');
            const rows = container.querySelectorAll('.format-set-row');
            const nextLetter = getAlphabetLetter(rows.length);

            const row = document.createElement('div');
            row.className = 'row g-2 align-items-center format-set-row p-2 border rounded-2';
            row.style.backgroundColor = 'var(--card-bg)';
            row.style.transition = 'all 0.3s ease';
            row.innerHTML = `
                <input type="hidden" name="format_ids[]" value="0">
                <div class="col-md-6">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                        <input type="text" class="form-control" name="format_names[]" value="Set ${nextLetter}" placeholder="e.g. Set ${nextLetter}" required>
                    </div>
                </div>
                <div class="col-md-5">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text fw-bold bg-light"><i class="bi bi-speedometer2 me-1"></i> Difficulty</span>
                        <select class="form-select" name="format_difficulties[]">
                            <option value="Mixed" selected>Mixed (Default)</option>
                            <option value="Easy">Easy</option>
                            <option value="Medium">Medium</option>
                            <option value="Hard">Hard</option>
                        </select>
                    </div>
                </div>
                <div class="col-md-1 text-end">
                    <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="removeEditFormatSetRow(this)" title="Remove Set"><i class="bi bi-trash"></i></button>
                </div>
            `;
            container.appendChild(row);
        }

        function removeEditFormatSetRow(btn) {
            const container = document.getElementById('editFormatSetsContainer');
            const rows = container.querySelectorAll('.format-set-row');
            if (rows.length <= 1) {
                alert("Mode 3 assessments require at least one format set.");
                return;
            }
            const row = btn.closest('.format-set-row');
            if (row) {
                row.remove();
            }
        }
    </script>
</body>
</html>
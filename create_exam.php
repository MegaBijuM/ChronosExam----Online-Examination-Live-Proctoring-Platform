<?php
session_start();
require 'includes/db.php';
require_once __DIR__ . '/includes/url_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

require_once __DIR__ . '/includes/schema_helper.php';  // chronos_ensure_timer_schema()
chronos_ensure_timer_schema($pdo);
require_once __DIR__ . '/includes/question_helper.php';
chronos_ensure_question_schema($pdo);   // adds exams.calculator_enabled / exams.violation_detection if missing

// Fetch available classes from database
$allClasses = $pdo->query("SELECT class_id, class_name, class_code FROM classes ORDER BY class_name ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = trim($_POST['title'] ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $duration = min(360, intval($_POST['duration'] ?? 0)); // same 5-360 minute range as edit_exam.php
    $class_id = !empty($_POST['class_id']) ? intval($_POST['class_id']) : null;
    // Timer mode 1-6 (1 Individual, 2 Individual+Carry cap, 3 Strict Global+Individual, 4 Extendable Global+Individual, 5 Global only, 6 Difficulty-based)
    $timer_policy = intval($_POST['timer_policy'] ?? 5);
    if ($timer_policy < 1 || $timer_policy > 6) { $timer_policy = 5; }
    $q_time_seconds      = max(10, min(3600, intval($_POST['q_time_seconds'] ?? 60)));
    $carry_cap_seconds   = max(0,  min(3600, intval($_POST['carry_cap_seconds'] ?? 30)));
    $diff_easy_seconds   = max(10, min(3600, intval($_POST['diff_easy_seconds'] ?? 30)));
    $diff_medium_seconds = max(10, min(3600, intval($_POST['diff_medium_seconds'] ?? 60)));
    $diff_hard_seconds   = max(10, min(3600, intval($_POST['diff_hard_seconds'] ?? 90)));
    // Legacy column kept in sync so older pages keep working: modes with a per-question timer only => 'individual'
    $timer_mode = in_array($timer_policy, [1, 2, 6]) ? 'individual' : 'global';
    // Modes without a global deadline never show the duration box: fall back to a valid default if it was emptied
    if (in_array($timer_policy, [1, 2, 6]) && $duration < 5) { $duration = 60; }
    $status = $_POST['status'] ?? 'draft';
    $exam_mode = intval($_POST['exam_mode'] ?? 1);
    $format_distribution_type = ($exam_mode === 3) ? ($_POST['format_distribution_type'] ?? 'manual') : null;
    $webcam_proctoring = isset($_POST['webcam_proctoring']) ? 1 : 0;
    $enable_feedback = isset($_POST['enable_feedback']) ? 1 : 0;
    $calculator_enabled = isset($_POST['calculator_enabled']) ? 1 : 0;      // on-screen calculator for this exam
    $violation_detection = isset($_POST['violation_detection']) ? 1 : 0;    // tab-switch warnings for this exam
    $scheduled_date = !empty($_POST['scheduled_date']) ? $_POST['scheduled_date'] : null;
    $scheduled_time = !empty($_POST['scheduled_time']) ? $_POST['scheduled_time'] : null;
    $teacher_id = $_SESSION['user_id'];

    if (empty($title) || empty($subject) || $duration <= 0) {
        $message = "Please fill in all required fields correctly.";
        $statusClass = "alert-danger";
    } elseif (empty($class_id)) {
        $message = "Target Class / Cohort is required. Please select a class.";
        $statusClass = "alert-danger";
    } elseif (strtolower($status) === 'published' && empty($class_id)) {
        $message = "Assessment cannot be published without selecting a target class.";
        $statusClass = "alert-danger";
    } else {
        // Resolve class name for legacy column compatibility
        $assignedClassName = '';
        foreach ($allClasses as $cRow) {
            if (intval($cRow['class_id']) === $class_id) {
                $assignedClassName = $cRow['class_name'];
                break;
            }
        }

        $exam_code = 'CHR-' . date('Y') . '-' . rand(1000, 9999);
        try {
            $stmt = $pdo->prepare("INSERT INTO exams (teacher_id, class_id, class_assigned, class, title, subject, duration, timer_mode, timer_policy, q_time_seconds, carry_cap_seconds, diff_easy_seconds, diff_medium_seconds, diff_hard_seconds, exam_code, status, exam_mode, format_distribution_type, webcam_proctoring, enable_feedback, calculator_enabled, violation_detection, scheduled_date, scheduled_time) VALUES (:teacher_id, :class_id, :class_assigned, :class, :title, :subject, :duration, :timer_mode, :timer_policy, :q_time_seconds, :carry_cap_seconds, :diff_easy_seconds, :diff_medium_seconds, :diff_hard_seconds, :exam_code, :status, :exam_mode, :format_distribution_type, :webcam_proctoring, :enable_feedback, :calculator_enabled, :violation_detection, :scheduled_date, :scheduled_time)");
            $stmt->execute([
                ':teacher_id' => $teacher_id,
                ':class_id' => $class_id,
                ':class_assigned' => $assignedClassName,
                ':class' => $assignedClassName,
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
                ':exam_code' => $exam_code,
                ':status' => $status,
                ':exam_mode' => $exam_mode,
                ':format_distribution_type' => $format_distribution_type,
                ':webcam_proctoring' => $webcam_proctoring,
                ':enable_feedback' => $enable_feedback,
                ':calculator_enabled' => $calculator_enabled,
                ':violation_detection' => $violation_detection,
                ':scheduled_date' => $scheduled_date,
                ':scheduled_time' => $scheduled_time
            ]);
            $new_exam_id = $pdo->lastInsertId();
            $created_exam_code = $exam_code;

            // Targeted Notifications: If published immediately, notify ONLY students of this specific class
            if (strtolower($status) === 'published' && $class_id) {
                try {
                    $stus = $pdo->prepare("SELECT user_id FROM users WHERE role = 'student' AND class_id = ?");
                    $stus->execute([$class_id]);
                    $notifTitle = "Exam Published: " . $title;
                    $notifMsg = "Assessment " . $title . " (" . $exam_code . ") is now live and published.";
                    $insN = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, 'upcoming_exams.php', 0, :eid, NOW())");
                    foreach ($stus->fetchAll() as $sr) {
                        $insN->execute([':uid' => $sr['user_id'], ':title' => $notifTitle, ':msg' => $notifMsg, ':eid' => $new_exam_id]);
                    }
                } catch (Exception $e) {}
            }

            // Mode 3: Insert defined format sets with difficulty levels
            if ($exam_mode === 3 && !empty($_POST['format_names'])) {
                $insF = $pdo->prepare("INSERT INTO exam_formats (exam_id, format_name, difficulty_level) VALUES (:eid, :fname, :diff)");
                foreach ($_POST['format_names'] as $fIdx => $fName) {
                    $fNameClean = trim($fName);
                    if (!empty($fNameClean)) {
                        $fDiff = trim($_POST['format_difficulties'][$fIdx] ?? 'Mixed');
                        $insF->execute([
                            ':eid' => $new_exam_id,
                            ':fname' => $fNameClean,
                            ':diff' => $fDiff
                        ]);
                    }
                }
            }

            $message = "Assessment successfully configured! Generated Exam Code: <strong>{$exam_code}</strong>";
            $statusClass = "alert-success";
        } catch (PDOException $e) {
            $message = "Database Error: " . $e->getMessage();
            $statusClass = "alert-danger";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Exam Wizard - ChronosExam Educator</title>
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
        .wizard-step { display: none; }
        .wizard-step.active { display: block; }
        .step-pill {
            cursor: pointer;
            padding: 10px 18px;
            border-radius: 12px;
            font-weight: 700;
            font-size: 0.86rem;
            color: var(--text-muted);
            border: 1px solid var(--border-color);
            background-color: var(--card-bg);
            transition: all 0.2s ease;
        }
        .step-pill.active {
            background-color: var(--accent-emerald);
            color: #ffffff;
            border-color: var(--accent-emerald);
            box-shadow: 0 4px 12px var(--accent-emerald-subtle);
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
                <a href="create_exam.php" class="list-group-item active"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php" class="list-group-item"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="grade_essays.php" class="list-group-item"><i class="bi bi-pencil-square me-2"></i> Marking</a>
                <a href="teacher_live_monitor.php" class="list-group-item"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
                <a href="teacher_profile.php" class="list-group-item"><i class="bi bi-person-lines-fill me-2"></i> Profile Settings</a>
            </div>
        </div>

        <div class="p-3 border-top" style="border-color: var(--sidebar-border) !important;">
            <!-- SIDEBAR THEME SWITCHER -->
            <div class="dropdown theme-switcher-dropdown mb-2">
                <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center justify-content-between w-100 px-3 py-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                    <li>
                        <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature" type="button" onclick="setTheme('signature')">
                            <i class="bi bi-shield-fill-check text-emerald"></i> Signature Emerald Green
                        </button>
                    </li>
                    <li>
                        <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-light" type="button" onclick="setTheme('light')">
                            <i class="bi bi-sun-fill text-warning"></i> Light Mode
                        </button>
                    </li>
                    <li>
                        <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-dark" type="button" onclick="setTheme('dark')">
                            <i class="bi bi-moon-stars-fill text-info"></i> Dark Mode
                        </button>
                    </li>
                </ul>
            </div>
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div class="row justify-content-center">
            <div class="col-lg-9">
                
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
                    <div>
                        <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                            <i class="bi bi-magic text-emerald"></i> Create Assessment Wizard
                        </h4>
                        <small class="text-muted">Configure institutional assessments, timing algorithms, and randomized question rules.</small>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <!-- 3-WAY THEME SWITCHER DROPDOWN -->
                        <div class="dropdown theme-switcher-dropdown">
                            <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                                <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                                <li>
                                    <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature" type="button" onclick="setTheme('signature')">
                                        <i class="bi bi-shield-fill-check text-emerald"></i> Signature Emerald Green
                                    </button>
                                </li>
                                <li>
                                    <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-light" type="button" onclick="setTheme('light')">
                                        <i class="bi bi-sun-fill text-warning"></i> Light Mode
                                    </button>
                                </li>
                                <li>
                                    <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-dark" type="button" onclick="setTheme('dark')">
                                        <i class="bi bi-moon-stars-fill text-info"></i> Dark Mode
                                    </button>
                                </li>
                            </ul>
                        </div>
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

                <?php if (isset($new_exam_id) && $new_exam_id > 0): ?>
                    <!-- EXAM GENERATION SUCCESS CARD -->
                    <div class="card card-modern p-4 mb-4 border-emerald shadow-lg">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="avatar-circle bg-emerald text-white" style="width: 52px; height: 52px;">
                                <i class="bi bi-check2-all fs-3"></i>
                            </div>
                            <div>
                                <h5 class="fw-bold mb-0 text-dark">Assessment Successfully Generated!</h5>
                                <small class="text-muted">Unique candidate identification and direct access tokens are active.</small>
                            </div>
                        </div>

                        <div class="p-3 rounded-3 border mb-4" style="background-color: var(--table-header);">
                            <div class="row g-3 align-items-center">
                                <div class="col-md-6">
                                    <label class="form-label small text-muted text-uppercase mb-1">Unique Exam Code</label>
                                    <div class="input-group">
                                        <input type="text" id="generatedCode" class="form-control fw-bold fs-5 text-emerald" value="<?php echo htmlspecialchars($created_exam_code); ?>" readonly>
                                        <button class="btn btn-emerald px-3" type="button" onclick="copyText('generatedCode', this)">
                                            <i class="bi bi-clipboard me-1"></i> Copy Code
                                        </button>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small text-muted text-uppercase mb-1">Direct Student Link</label>
                                    <div class="input-group">
                                        <input type="text" id="directLink" class="form-control small" value="<?php echo htmlspecialchars(chronos_base_url()); ?>/exam_instructions.php?exam_id=<?php echo $new_exam_id; ?>" readonly>
                                        <button class="btn btn-outline-secondary px-3" type="button" onclick="copyText('directLink', this)">
                                            <i class="bi bi-link-45deg me-1"></i> Copy Link
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2">
                            <a href="add_questions.php?exam_id=<?php echo $new_exam_id; ?>" class="btn btn-emerald fw-bold px-4 py-2 shadow-sm">
                                <i class="bi bi-patch-plus me-1"></i> Add Questions to this Exam Now
                            </a>
                            <a href="my_exams.php" class="btn btn-outline-secondary fw-bold px-4 py-2">
                                <i class="bi bi-card-checklist me-1"></i> View in Exam Catalog
                            </a>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- MULTI-STEP WIZARD FORM -->
                <div class="card card-modern p-4 p-md-5">
                    
                    <!-- STEP TABS -->
                    <div class="d-flex flex-wrap gap-2 mb-4 pb-3 border-bottom">
                        <div class="step-pill active" id="stepPill1" onclick="goToStep(1)">
                            <i class="bi bi-1-circle me-1"></i> 1. Assessment Basics
                        </div>
                        <div class="step-pill" id="stepPill2" onclick="goToStep(2)">
                            <i class="bi bi-2-circle me-1"></i> 2. Timing & Randomization
                        </div>
                        <div class="step-pill" id="stepPill3" onclick="goToStep(3)">
                            <i class="bi bi-3-circle me-1"></i> 3. Review & Launch
                        </div>
                    </div>

                    <form action="create_exam.php" method="POST" id="wizardForm">
                        
                        <!-- STEP 1: BASICS -->
                        <div class="wizard-step active" id="wizardStep1">
                            <h5 class="fw-bold mb-3 text-dark">Step 1: General Assessment Information</h5>
                            
                            <div class="mb-3">
                                <label class="form-label">Exam Title <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="title" id="inputTitle" placeholder="e.g. Mid-Term Web Programming Assessment" required>
                                <div class="form-text small">Descriptive title displayed to students on their portal and instructions.</div>
                            </div>

                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <label class="form-label">Subject / Course Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="subject" id="inputSubject" placeholder="e.g. Computer Science - Semester V" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Target Class / Cohort <span class="text-danger">*</span></label>
                                    <select name="class_id" id="inputClassId" class="form-select" required>
                                        <option value="">-- Select Target Class --</option>
                                        <?php foreach ($allClasses as $cOpt): ?>
                                            <option value="<?php echo $cOpt['class_id']; ?>">
                                                <?php echo htmlspecialchars($cOpt['class_name'] . ' (' . $cOpt['class_code'] . ')'); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text small">Only candidates in this class can access this exam.</div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-end">
                                <button type="button" class="btn btn-emerald fw-bold px-4 py-2" onclick="validateStep1()">
                                    Next: Timing & Rules <i class="bi bi-arrow-right ms-1"></i>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 2: TIMING & RANDOMIZATION -->
                        <div class="wizard-step" id="wizardStep2">
                            <h5 class="fw-bold mb-3 text-dark">Step 2: Timing Algorithms & Question Order</h5>

                            <div class="mb-3" id="durationWrap">
                                <label class="form-label">Exam Duration (Minutes) <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" name="duration" id="inputDuration" placeholder="e.g. 60" min="5" max="360" value="60" required>
                                <div class="form-text small">Total assessment duration allowed for candidate attempts.</div>
                            </div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Scheduled Date</label>
                                    <input type="date" class="form-control" name="scheduled_date" id="inputScheduledDate">
                                    <div class="form-text small">Official assessment date for student portal & notifications.</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Scheduled Time</label>
                                    <input type="time" class="form-control" name="scheduled_time" id="inputScheduledTime">
                                    <div class="form-text small">Starting time for candidate access.</div>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">
                                    Exam Timer Mode
                                    <i class="bi bi-info-circle ms-1" id="timerModeInfoIcon" data-bs-toggle="tooltip" data-bs-placement="right" title="Pick a mode to see how it works"></i>
                                </label>
                                <select class="form-select" name="timer_policy" id="inputTimerMode" required onchange="applyTimerMode()">
                                    <option value="1" title="Each question has its own timer. No global deadline. Unused time is discarded. Exam ends when all questions are completed.">Mode 1: Individual Timer Only</option>
                                    <option value="2" title="Each question has its own timer. Unused time carries forward to the next question, up to a cap. No global deadline.">Mode 2: Individual Timer with Carry-Forward Cap</option>
                                    <option value="3" title="Global and individual timers both run. Unused time carries forward (capped). The global deadline stays fixed and the exam auto-submits when it expires.">Mode 3: Strict Global + Individual Timer</option>
                                    <option value="4" title="Global and individual timers both run. Unused time carries forward and extends the global deadline (bonus is never counted twice). Auto-submits when the extended deadline expires.">Mode 4: Extendable Global + Individual Timer</option>
                                    <option value="5" selected title="Only the global timer runs. Students manage their own time across questions. No carry-forward. Auto-submits when time is up.">Mode 5: Global Timer Only</option>
                                    <option value="6" title="Each question's starting time depends on its difficulty (Easy, Medium, Hard). No global deadline. Unused time is discarded.">Mode 6: Difficulty-Based Individual Timer</option>
                                </select>

                                <!-- Mode parameters: appear right under the dropdown, pre-filled with defaults, editable -->
                                <div class="row g-3 mt-2 p-3 mx-0 rounded-3 border" id="timerParams" style="background: var(--table-header);">
                                    <div class="col-md-4" id="paramQTime">
                                        <label class="form-label small mb-1">Time per question (seconds)</label>
                                        <input type="number" class="form-control" name="q_time_seconds" id="inputQTime" min="10" max="3600" value="60">
                                        <div class="form-text small">Starting time given to every question.</div>
                                    </div>
                                    <div class="col-md-4" id="paramCap">
                                        <label class="form-label small mb-1">Carry-forward cap (seconds)</label>
                                        <input type="number" class="form-control" name="carry_cap_seconds" id="inputCarryCap" min="0" max="3600" value="30">
                                        <div class="form-text small">Most unused time that can roll into the next question.</div>
                                    </div>
                                    <div class="col-12" id="paramDiff">
                                        <div class="row g-3">
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Easy question (seconds)</label>
                                                <input type="number" class="form-control" name="diff_easy_seconds" id="inputDiffEasy" min="10" max="3600" value="30">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Medium question (seconds)</label>
                                                <input type="number" class="form-control" name="diff_medium_seconds" id="inputDiffMedium" min="10" max="3600" value="60">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-1">Hard question (seconds)</label>
                                                <input type="number" class="form-control" name="diff_hard_seconds" id="inputDiffHard" min="10" max="3600" value="90">
                                            </div>
                                        </div>
                                        <div class="form-text small">Each question's difficulty is set when you add questions.</div>
                                    </div>
                                </div>
                                <!-- Dynamic helper: explains the selected mode -->
                                <div class="p-3 mt-3 rounded-3 border" id="timerHelpBox" style="background: var(--table-header);">
                                    <div class="fw-bold small mb-1" id="timerHelpTitle"></div>
                                    <div class="small" id="timerHelpText"></div>
                                    <ul class="small mb-0 mt-2 ps-3" id="timerHelpPoints"></ul>
                                </div>

                            </div>

                            <div class="mb-4">
                                <label class="form-label">Exam Delivery Mode</label>
                                <select class="form-select" name="exam_mode" id="inputExamMode" onchange="toggleMode3Settings()">
                                    <option value="1">Mode 1: Sequential (Fixed sequence for all)</option>
                                    <option value="2">Mode 2: Random Snapshot (Unique random selection on entry)</option>
                                    <option value="3">Mode 3: Advanced Formats/Sets (A/B/C Sets & Shuffled Options)</option>
                                </select>
                                <div class="form-text small">Select the strict distribution algorithm for questions.</div>
                            </div>

                            <!-- MODE 3 FORMAT ALLOCATION & SETS CONFIGURATION -->
                            <div id="mode3AllocationSection" class="p-3 mb-4 rounded-3 border border-emerald shadow-sm" style="display: none; background: var(--table-header);">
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
                                        <div class="card h-100 p-3 border format-option-card active" id="allocCardManual" onclick="selectAllocOption('manual')" style="cursor: pointer; transition: all 0.2s ease; border-color: var(--accent-emerald) !important;">
                                            <div class="form-check">
                                                <input class="form-check-input" type="radio" name="format_distribution_type" id="allocManual" value="manual" checked onchange="highlightAllocCards()">
                                                <label class="form-check-label fw-bold text-dark" for="allocManual">
                                                    <i class="bi bi-person-gear text-primary me-1"></i> Option A: Manual Allocation
                                                </label>
                                            </div>
                                            <small class="text-muted ps-4 pt-1 d-block">
                                                Teacher manually assigns Set A, Set B, etc., to specific enrolled students.
                                            </small>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="card h-100 p-3 border format-option-card" id="allocCardRoundRobin" onclick="selectAllocOption('round_robin')" style="cursor: pointer; transition: all 0.2s ease;">
                                            <div class="form-check">
                                                <input class="form-check-input" type="radio" name="format_distribution_type" id="allocRoundRobin" value="round_robin" onchange="highlightAllocCards()">
                                                <label class="form-check-label fw-bold text-dark" for="allocRoundRobin">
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
                                        <button type="button" class="btn btn-emerald btn-sm fw-bold px-3 py-1.5 shadow-sm d-inline-flex align-items-center gap-1.5" onclick="addFormatSetRow()" id="btnAddFormatSet">
                                            <i class="bi bi-plus-circle-fill"></i> Add Format Set
                                        </button>
                                    </div>
                                    <div id="formatSetsContainer" class="d-flex flex-column gap-2">
                                        <!-- Default Set A -->
                                        <div class="row g-2 align-items-center format-set-row p-2 border rounded-2" style="background-color: var(--card-bg);">
                                            <div class="col-md-6">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                                                    <input type="text" class="form-control" name="format_names[]" value="Set A" placeholder="e.g. Set A" required>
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
                                                <button type="button" class="btn btn-sm btn-outline-secondary disabled py-1 px-2" disabled title="Primary set cannot be deleted"><i class="bi bi-lock"></i></button>
                                            </div>
                                        </div>
                                        <!-- Default Set B -->
                                        <div class="row g-2 align-items-center format-set-row p-2 border rounded-2" style="background-color: var(--card-bg);">
                                            <div class="col-md-6">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text fw-bold bg-light"><i class="bi bi-folder2-open me-1"></i> Set Name</span>
                                                    <input type="text" class="form-control" name="format_names[]" value="Set B" placeholder="e.g. Set B" required>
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
                                                <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="removeFormatSetRow(this)" title="Remove Set"><i class="bi bi-trash"></i></button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-text small mt-2">
                                        <i class="bi bi-info-circle me-1"></i> Difficulty levels help you balance questions and tag sets for automated or manual candidate assignments.
                                    </div>
                                </div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label">WebRTC Webcam Proctoring</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="webcam_proctoring" id="inputWebcamProctoring" value="1">
                                    <label class="form-check-label" for="inputWebcamProctoring">Enable AI Webcam Snapshots & ID Verification</label>
                                </div>
                                <div class="form-text small">Takes random silent snapshots every 3-5 mins during the exam.</div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label">Candidate Feedback & Rating</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="enable_feedback" id="inputEnableFeedback" value="1" checked>
                                    <label class="form-check-label" for="inputEnableFeedback">Enable Student Feedback & Rating</label>
                                </div>
                                <div class="form-text small">Upon submission, prompts students for a 5-star rating and qualitative feedback.</div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label">Built-in Calculator</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="calculator_enabled" id="inputCalculator" value="1">
                                    <label class="form-check-label" for="inputCalculator">Allow students to use the on-screen calculator</label>
                                </div>
                                <div class="form-text small">Adds a calculator button inside the exam. Turn on for numerical / mathematics papers.</div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label">Tab-Switch Warnings</label>
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="violation_detection" id="inputViolationDetection" value="1" checked>
                                    <label class="form-check-label" for="inputViolationDetection">Warn &amp; log when a student leaves the exam tab or window</label>
                                </div>
                                <div class="form-text small">When off, tab or window changes are ignored for this exam: no warnings, no malpractice flags. (The admin's global switch must also be on.)</div>
                            </div>

                            <div class="d-flex justify-content-between">
                                <button type="button" class="btn btn-outline-secondary fw-bold px-4" onclick="goToStep(1)">
                                    <i class="bi bi-arrow-left me-1"></i> Previous
                                </button>
                                <button type="button" class="btn btn-emerald fw-bold px-4 py-2" onclick="validateStep2()">
                                    Next: Review & Launch <i class="bi bi-arrow-right ms-1"></i>
                                </button>
                            </div>
                        </div>

                        <!-- STEP 3: REVIEW & LAUNCH -->
                        <div class="wizard-step" id="wizardStep3">
                            <h5 class="fw-bold mb-3 text-dark">Step 3: Verification & Initial Visibility</h5>

                            <div class="p-3 rounded-3 border mb-4" style="background-color: var(--table-header);">
                                <h6 class="fw-bold mb-2 text-emerald"><i class="bi bi-card-checklist me-1"></i> Summary Preview</h6>
                                <div class="row g-2 small text-muted">
                                    <div class="col-sm-6"><strong>Title:</strong> <span id="summaryTitle" class="text-dark">-</span></div>
                                    <div class="col-sm-6"><strong>Subject:</strong> <span id="summarySubject" class="text-dark">-</span></div>
                                    <div class="col-sm-6"><strong>Target Cohort:</strong> <span id="summaryClass" class="text-emerald fw-bold">-</span></div>
                                    <div class="col-sm-6"><strong>Duration:</strong> <span id="summaryDuration" class="text-dark">-</span> mins</div>
                                    <div class="col-sm-6"><strong>Timing:</strong> <span id="summaryTimer" class="text-dark">-</span></div>
                                    <div class="col-sm-6"><strong>Exam Mode:</strong> <span id="summaryMode" class="text-dark">-</span></div>
                                    <div class="col-sm-6"><strong>Webcam Proctoring:</strong> <span id="summaryProctoring" class="text-dark">-</span></div>
                                    <div class="col-sm-6"><strong>Student Feedback:</strong> <span id="summaryFeedback" class="text-dark">-</span></div>
                                    <div class="col-12" id="summaryMode3Details" style="display: none;">
                                        <hr class="my-2">
                                        <div class="row g-2">
                                            <div class="col-sm-6"><strong>Format Allocation:</strong> <span id="summaryAllocation" class="badge bg-emerald">-</span></div>
                                            <div class="col-sm-6"><strong>Configured Sets:</strong> <span id="summarySets" class="text-dark">-</span></div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label">Initial Publishing Status</label>
                                <select class="form-select" name="status">
                                    <option value="published">Publish Immediately (Visible to students)</option>
                                    <option value="draft">Save as Draft (Hidden until questions are populated)</option>
                                </select>
                            </div>

                            <div class="d-flex justify-content-between">
                                <button type="button" class="btn btn-outline-secondary fw-bold px-4" onclick="goToStep(2)">
                                    <i class="bi bi-arrow-left me-1"></i> Previous
                                </button>
                                <button type="submit" class="btn btn-emerald fw-bold px-5 py-2.5 shadow-sm">
                                    <i class="bi bi-check2-circle me-1"></i> Generate Assessment & Exam Code
                                </button>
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
        function toggleMode3Settings() {
            const em = document.getElementById('inputExamMode');
            const sec = document.getElementById('mode3AllocationSection');
            if (em && sec) {
                if (em.value === '3') {
                    sec.style.display = 'block';
                } else {
                    sec.style.display = 'none';
                }
            }
        }

        function selectAllocOption(val) {
            if (val === 'manual') {
                document.getElementById('allocManual').checked = true;
            } else {
                document.getElementById('allocRoundRobin').checked = true;
            }
            highlightAllocCards();
        }

        function highlightAllocCards() {
            const manualChecked = document.getElementById('allocManual').checked;
            const cardM = document.getElementById('allocCardManual');
            const cardR = document.getElementById('allocCardRoundRobin');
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

        function addFormatSetRow() {
            const container = document.getElementById('formatSetsContainer');
            const rows = container.querySelectorAll('.format-set-row');
            const nextLetter = getAlphabetLetter(rows.length);

            const row = document.createElement('div');
            row.className = 'row g-2 align-items-center format-set-row p-2 border rounded-2';
            row.style.backgroundColor = 'var(--card-bg)';
            row.style.transition = 'all 0.3s ease';
            row.innerHTML = `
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
                    <button type="button" class="btn btn-sm btn-outline-danger py-1 px-2" onclick="removeFormatSetRow(this)" title="Remove Set"><i class="bi bi-trash"></i></button>
                </div>
            `;
            container.appendChild(row);
        }

        function removeFormatSetRow(btn) {
            const container = document.getElementById('formatSetsContainer');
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

        // === EXAM TIMER MODES ===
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
                // Fill only when blank/invalid, so anything the user typed is kept
                if (el.value === '' || isNaN(v) || v < min) el.value = TIMER_DEFAULTS[id];
            });
        }

        function setParamVisible(wrapId, inputIds, visible) {
            const wrap = document.getElementById(wrapId);
            if (wrap) wrap.style.display = visible ? '' : 'none';
            inputIds.forEach(id => { const el = document.getElementById(id); if (el) el.disabled = !visible; });
        }

        function applyTimerMode() {
            const sel = document.getElementById('inputTimerMode');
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
            if (durWrap) {
                durWrap.style.display = m.global ? '' : 'none';
            }
            // A hidden field must not be 'required', otherwise the browser blocks submit on a control the user cannot see
            const durInput = document.getElementById('inputDuration');
            if (durInput) durInput.required = !!m.global;
            if (m.qtime) fillTimerDefaults(['inputQTime']);
            if (m.cap)   fillTimerDefaults(['inputCarryCap']);
            if (m.diff)  fillTimerDefaults(['inputDiffEasy', 'inputDiffMedium', 'inputDiffHard']);
            setParamVisible('paramQTime', ['inputQTime'], m.qtime);
            setParamVisible('paramCap', ['inputCarryCap'], m.cap);
            setParamVisible('paramDiff', ['inputDiffEasy', 'inputDiffMedium', 'inputDiffHard'], m.diff);
            const params = document.getElementById('timerParams');
            if (params) params.style.display = (m.qtime || m.cap || m.diff) ? '' : 'none';
        }

        function timerSummaryText() {
            const sel = document.getElementById('inputTimerMode');
            const mode = parseInt(sel.value);
            const m = TIMER_MODES[mode] || TIMER_MODES[5];
            const parts = [];
            if (m.global) parts.push('Global ' + (document.getElementById('inputDuration').value || '60') + ' min');
            if (m.qtime) parts.push((document.getElementById('inputQTime').value || '60') + 's per question');
            if (m.cap) parts.push('carry cap ' + (document.getElementById('inputCarryCap').value || '0') + 's');
            if (m.diff) parts.push('Easy ' + document.getElementById('inputDiffEasy').value + 's / Medium ' + document.getElementById('inputDiffMedium').value + 's / Hard ' + document.getElementById('inputDiffHard').value + 's');
            return sel.options[sel.selectedIndex].text + (parts.length ? ' (' + parts.join(', ') + ')' : '');
        }

        document.addEventListener('DOMContentLoaded', applyTimerMode);

        function goToStep(stepNum) {
            document.querySelectorAll('.wizard-step').forEach(s => s.classList.remove('active'));
            document.querySelectorAll('.step-pill').forEach(p => p.classList.remove('active'));

            const step = document.getElementById('wizardStep' + stepNum);
            const pill = document.getElementById('stepPill' + stepNum);
            if (step) step.classList.add('active');
            if (pill) pill.classList.add('active');

            if (stepNum === 3) {
                document.getElementById('summaryTitle').textContent = document.getElementById('inputTitle').value || 'Untitled';
                document.getElementById('summarySubject').textContent = document.getElementById('inputSubject').value || 'Unspecified';
                document.getElementById('summaryDuration').textContent = document.getElementById('inputDuration').value || '60';
                
                const clsSel = document.getElementById('inputClassId');
                const clsText = (clsSel && clsSel.selectedIndex > 0) ? clsSel.options[clsSel.selectedIndex].text : 'Unassigned';
                if (document.getElementById('summaryClass')) {
                    document.getElementById('summaryClass').textContent = clsText;
                }
                
                document.getElementById('summaryTimer').textContent = timerSummaryText();

                const em = document.getElementById('inputExamMode');
                document.getElementById('summaryMode').textContent = em.options[em.selectedIndex].text;
                
                const wp = document.getElementById('inputWebcamProctoring');
                document.getElementById('summaryProctoring').textContent = (wp && wp.checked) ? 'Enabled' : 'Disabled';

                const ef = document.getElementById('inputEnableFeedback');
                if (document.getElementById('summaryFeedback')) {
                    document.getElementById('summaryFeedback').textContent = (ef && ef.checked) ? 'Enabled' : 'Disabled';
                }

                const m3Box = document.getElementById('summaryMode3Details');
                if (em.value === '3') {
                    m3Box.style.display = 'block';
                    const isManual = document.getElementById('allocManual').checked;
                    document.getElementById('summaryAllocation').textContent = isManual ? 'Manual Allocation' : 'Auto-Distribute (Round Robin)';
                    
                    const setNames = Array.from(document.querySelectorAll('input[name="format_names[]"]')).map(i => i.value);
                    const setDiffs = Array.from(document.querySelectorAll('select[name="format_difficulties[]"]')).map(s => s.value);
                    const formatted = setNames.map((name, i) => `${name} (${setDiffs[i] || 'Mixed'})`).join(', ');
                    document.getElementById('summarySets').textContent = formatted || 'None defined';
                } else {
                    m3Box.style.display = 'none';
                }
            }
        }

        function validateStep1() {
            const title = document.getElementById('inputTitle').value.trim();
            const subject = document.getElementById('inputSubject').value.trim();
            const classId = document.getElementById('inputClassId').value;
            if (!title || !subject || !classId) {
                alert("Please fill in Exam Title, Subject Name, and select a Target Class before proceeding.");
                return;
            }
            goToStep(2);
        }

        function validateStep2() {
            const m = TIMER_MODES[parseInt(document.getElementById('inputTimerMode').value)] || TIMER_MODES[5];
            const dur = parseInt(document.getElementById('inputDuration').value);
            if (m.global && (!dur || dur < 5)) {
                alert("Please specify a global duration of at least 5 minutes.");
                return;
            }
            const secFields = [];
            if (m.qtime) secFields.push(['inputQTime', 'Time per question']);
            if (m.diff) secFields.push(['inputDiffEasy', 'Easy question time'], ['inputDiffMedium', 'Medium question time'], ['inputDiffHard', 'Hard question time']);
            for (const [id, label] of secFields) {
                const v = parseInt(document.getElementById(id).value);
                if (!v || v < 10) { alert(label + " must be at least 10 seconds."); return; }
            }
            if (m.cap) {
                const cap = parseInt(document.getElementById('inputCarryCap').value);
                if (isNaN(cap) || cap < 0) { alert("Carry-forward cap must be 0 seconds or more."); return; }
            }
            goToStep(3);
        }

        function copyText(elementId, btn) {
            const copyInput = document.getElementById(elementId);
            if (!copyInput) return;
            copyInput.select();
            copyInput.setSelectionRange(0, 99999);
            navigator.clipboard.writeText(copyInput.value).then(() => {
                const originalHtml = btn.innerHTML;
                btn.innerHTML = '<i class="bi bi-check2"></i> Copied!';
                btn.classList.add('btn-success');
                setTimeout(() => {
                    btn.innerHTML = originalHtml;
                    btn.classList.remove('btn-success');
                }, 2000);
            });
        }
    </script>
</body>
</html>
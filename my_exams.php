<?php
session_start();
require 'includes/db.php';
require_once __DIR__ . '/includes/url_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];
$message = '';
$statusClass = '';

// Fetch all normalized classes for dropdowns
$allClasses = $pdo->query("SELECT class_id, class_name, class_code FROM classes ORDER BY class_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Handle Cascade Delete of Exam (Safe deletion with transaction)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_exam') {
    $del_id = intval($_POST['exam_id'] ?? 0);
    $vStmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :id AND teacher_id = :tid");
    $vStmt->execute([':id' => $del_id, ':tid' => $teacher_id]);
    $exToDel = $vStmt->fetch();

    if ($exToDel) {
        try {
            $pdo->beginTransaction();

            // 1. Fetch attempt IDs
            $attStmt = $pdo->prepare("SELECT attempt_id FROM student_attempts WHERE exam_id = :id");
            $attStmt->execute([':id' => $del_id]);
            $attemptIds = $attStmt->fetchAll(PDO::FETCH_COLUMN);

            // 2. Delete attempt_questions / student_responses
            if (!empty($attemptIds)) {
                $inClause = implode(',', array_map('intval', $attemptIds));
                try { $pdo->exec("DELETE FROM attempt_questions WHERE attempt_id IN ($inClause)"); } catch (PDOException $e) {}
            }
            try { $pdo->prepare("DELETE FROM attempt_questions WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 3. Delete student attempts and results
            try { $pdo->prepare("DELETE FROM student_attempts WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM student_results WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 4. Delete live telemetry, sessions, snapshots, history
            try { $pdo->prepare("DELETE FROM live_student_activity WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM active_exam_sessions WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM proctor_snapshots WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM exam_telemetry_logs WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM telemetry_history WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 5. Delete feedbacks
            try { $pdo->prepare("DELETE FROM exam_feedback WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 6. Delete allocations and formats
            try { $pdo->prepare("DELETE FROM exam_allocations WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}
            try { $pdo->prepare("DELETE FROM exam_formats WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 7. Delete questions
            try { $pdo->prepare("DELETE FROM questions WHERE exam_id = :id")->execute([':id' => $del_id]); } catch (PDOException $e) {}

            // 8. Delete notifications
            try { 
                $pdo->prepare("DELETE FROM notifications WHERE exam_id = :id OR link LIKE :lnk OR message LIKE :code")->execute([
                    ':id' => $del_id,
                    ':lnk' => "%exam_id={$del_id}%",
                    ':code' => "%{$exToDel['exam_code']}%"
                ]); 
            } catch (PDOException $e) {}

            // 9. Cascade delete exam itself
            $delExStmt = $pdo->prepare("DELETE FROM exams WHERE exam_id = :id AND teacher_id = :tid");
            $delExStmt->execute([':id' => $del_id, ':tid' => $teacher_id]);

            $pdo->commit();
            $message = "Assessment <strong>" . htmlspecialchars($exToDel['exam_code']) . "</strong> and all associated candidate attempts, results, and notifications cascade-deleted successfully.";
            $statusClass = "alert-success";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $message = "Error during cascade delete: " . $e->getMessage();
            $statusClass = "alert-danger";
        }
    } else {
        $message = "Assessment not found or access denied.";
        $statusClass = "alert-danger";
    }
}


require_once __DIR__ . '/includes/schema_helper.php';  // chronos_ensure_timer_schema()

// Handle Exam Duplication
$dup_id = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['duplicate_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Security check failed (invalid CSRF token). Please try again.";
        $statusClass = "alert-danger";
    } else {
        $dup_id = intval($_POST['duplicate_id']);
    }
} elseif (isset($_GET['duplicate_id'])) {
    $dup_id = intval($_GET['duplicate_id']);
}

if ($dup_id > 0) {
    chronos_ensure_timer_schema($pdo);
    $vStmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :id AND teacher_id = :tid");
    $vStmt->execute([':id' => $dup_id, ':tid' => $teacher_id]);
    $orig = $vStmt->fetch(PDO::FETCH_ASSOC);

    if ($orig) {
        $new_code = 'EX-' . strtoupper(substr(uniqid(), -6));
        $new_title = $orig['title'] . ' (Copy)';
        $insStmt = $pdo->prepare("
            INSERT INTO exams (
                teacher_id, title, subject, exam_code, duration, scheduled_time, end_time, status, results_published, exam_mode, 
                class_id, class, class_assigned, timer_mode, timer_policy, q_time_seconds, carry_cap_seconds, 
                diff_easy_seconds, diff_medium_seconds, diff_hard_seconds, scheduled_date, format_distribution_type, webcam_proctoring, 
                syllabus_instructions, enable_feedback
            )
            VALUES (
                :tid, :title, :subject, :code, :dur, :st, :et, 'Draft', 0, :mode, 
                :cid, :class, :ca, :tm, :tpol, :qts, :ccs, 
                :des, :dms, :dhs, :sdate, :fdt, :wp, 
                :syll, :fb
            )
        ");
        $insStmt->execute([
            ':tid'    => $teacher_id,
            ':title'  => $new_title,
            ':subject'=> $orig['subject'],
            ':code'   => $new_code,
            ':dur'    => $orig['duration'],
            ':st'     => $orig['scheduled_time'],
            ':et'     => $orig['end_time'] ?? null,
            ':mode'   => $orig['exam_mode'] ?? 1,
            ':cid'    => $orig['class_id'] ?? null,
            ':class'  => $orig['class'] ?? null,
            ':ca'     => $orig['class_assigned'] ?? null,
            ':tm'     => $orig['timer_mode'] ?? 'global',
            // Exam Timer Mode settings (NULL timer_policy = old exam that still uses timer_mode)
            ':tpol'   => (isset($orig['timer_policy']) && $orig['timer_policy'] !== null) ? intval($orig['timer_policy']) : null,
            ':qts'    => intval($orig['q_time_seconds'] ?? 60),
            ':ccs'    => intval($orig['carry_cap_seconds'] ?? 30),
            ':des'    => intval($orig['diff_easy_seconds'] ?? 30),
            ':dms'    => intval($orig['diff_medium_seconds'] ?? 60),
            ':dhs'    => intval($orig['diff_hard_seconds'] ?? 90),
            ':sdate'  => $orig['scheduled_date'] ?? null,
            ':fdt'    => $orig['format_distribution_type'] ?? null,
            ':wp'     => intval($orig['webcam_proctoring'] ?? 0),
            ':syll'   => $orig['syllabus_instructions'] ?? null,
            ':fb'     => $orig['enable_feedback'] ?? 0
        ]);
        $new_exam_id = $pdo->lastInsertId();

        // Copy Mode 3 exam_formats if present and build ID map
        $formatIdMap = [];
        $fmtStmt = $pdo->prepare("SELECT * FROM exam_formats WHERE exam_id = :orig_id ORDER BY format_id ASC");
        $fmtStmt->execute([':orig_id' => $dup_id]);
        $origFormats = $fmtStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($origFormats) {
            $insFmt = $pdo->prepare("INSERT INTO exam_formats (exam_id, format_name, difficulty_level) VALUES (:eid, :fname, :diff)");
            foreach ($origFormats as $of) {
                $insFmt->execute([
                    ':eid'   => $new_exam_id,
                    ':fname' => $of['format_name'],
                    ':diff'  => $of['difficulty_level'] ?? 'Mixed'
                ]);
                $newFmtId = $pdo->lastInsertId();
                $formatIdMap[$of['format_id']] = $newFmtId;
            }
        }

        // Copy questions with mapped format_id
        $qStmt = $pdo->prepare("SELECT * FROM questions WHERE exam_id = :id");
        $qStmt->execute([':id' => $dup_id]);
        $questions = $qStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($questions) {
            $insQ = $pdo->prepare("
                INSERT INTO questions (exam_id, question_text, option_a, option_b, option_c, option_d, correct_option, marks, format_id, difficulty)
                VALUES (:eid, :qt, :oa, :ob, :oc, :od, :co, :m, :fid, :diff)
            ");
            foreach ($questions as $q) {
                $mappedFid = (isset($q['format_id']) && isset($formatIdMap[$q['format_id']])) ? $formatIdMap[$q['format_id']] : null;
                $insQ->execute([
                    ':eid' => $new_exam_id,
                    ':qt'  => $q['question_text'],
                    ':oa'  => $q['option_a'],
                    ':ob'  => $q['option_b'],
                    ':oc'  => $q['option_c'],
                    ':od'  => $q['option_d'],
                    ':co'  => $q['correct_option'],
                    ':m'   => $q['marks'],
                    ':fid' => $mappedFid,
                    ':diff' => (isset($q['difficulty']) && $q['difficulty'] !== '') ? $q['difficulty'] : 'Medium'
                ]);
            }
        }
        $message = "Assessment successfully duplicated as <strong>" . htmlspecialchars($new_title) . "</strong> with " . count($questions) . " question(s) and settings copied!";
        $statusClass = "alert-success";
    }
}

// Handle Instant Status Toggle (Published / Locked)
$ex_id = 0;
$curr_status = 'Draft';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Security check failed (invalid CSRF token). Please try again.";
        $statusClass = "alert-danger";
    } else {
        $ex_id = intval($_POST['toggle_status_id']);
        $curr_status = $_POST['current_status'] ?? 'Draft';
    }
} elseif (isset($_GET['toggle_status_id'])) {
    $ex_id = intval($_GET['toggle_status_id']);
    $curr_status = $_GET['current_status'] ?? 'Draft';
}

if ($ex_id > 0) {
    $new_status = (strtolower($curr_status) === 'published') ? 'Locked' : 'Published';
    $stmt = $pdo->prepare("UPDATE exams SET status = :status WHERE exam_id = :id AND teacher_id = :tid");
    $stmt->execute([':status' => $new_status, ':id' => $ex_id, ':tid' => $teacher_id]);

    // Send notification strictly to students of this exam's class (Targeted)
    if (strtolower($new_status) === 'published') {
        try {
            $inf = $pdo->prepare("SELECT title, exam_code, class_id FROM exams WHERE exam_id = :id");
            $inf->execute([':id' => $ex_id]);
            $examInfo = $inf->fetch();
            if ($examInfo && !empty($examInfo['class_id'])) {
                $cid = intval($examInfo['class_id']);
                $notifTitle = "Exam Published: " . $examInfo['title'];
                $notifMsg = "Assessment " . $examInfo['title'] . " (" . $examInfo['exam_code'] . ") is now live and published.";
                $stus = $pdo->prepare("SELECT user_id FROM users WHERE role = 'student' AND class_id = ?");
                $stus->execute([$cid]);
                $insN = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, 'upcoming_exams.php', 0, :eid, NOW())");
                foreach ($stus->fetchAll() as $sr) {
                    $chkN = $pdo->prepare("SELECT id FROM notifications WHERE user_id = :uid AND exam_id = :eid AND title = :title LIMIT 1");
                    $chkN->execute([':uid' => $sr['user_id'], ':eid' => $ex_id, ':title' => $notifTitle]);
                    if (!$chkN->fetch()) {
                        $insN->execute([':uid' => $sr['user_id'], ':title' => $notifTitle, ':msg' => $notifMsg, ':eid' => $ex_id]);
                    }
                }
            }
        } catch (Exception $e) {}
    }

    header("Location: my_exams.php");
    exit;
}

// Handle Scheduling & Metadata Updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['schedule_exam'])) {
    $ex_id = intval($_POST['exam_id']);
    $sched_date = !empty($_POST['scheduled_date']) ? $_POST['scheduled_date'] : null;
    $sched_time = !empty($_POST['scheduled_time']) ? $_POST['scheduled_time'] : null;
    $end_time = !empty($_POST['end_time']) ? $_POST['end_time'] : null;
    $class_id = !empty($_POST['class_id']) ? intval($_POST['class_id']) : null;
    $syllabus = trim($_POST['syllabus_instructions'] ?? '');

    $assignedClassName = '';
    if ($class_id) {
        $cStmt = $pdo->prepare("SELECT class_name FROM classes WHERE class_id = ?");
        $cStmt->execute([$class_id]);
        $assignedClassName = $cStmt->fetchColumn() ?: '';
    }

    $upd = $pdo->prepare("UPDATE exams SET scheduled_date = :sd, scheduled_time = :st, end_time = :et, class_id = :cid, class_assigned = :ca, class = :ca2, syllabus_instructions = :syll WHERE exam_id = :id AND teacher_id = :tid");
    $upd->execute([':sd' => $sched_date, ':st' => $sched_time, ':et' => $end_time, ':cid' => $class_id, ':ca' => $assignedClassName, ':ca2' => $assignedClassName, ':syll' => $syllabus, ':id' => $ex_id, ':tid' => $teacher_id]);

    // Send in-app notification strictly to students of this exam's class
    try {
        $inf = $pdo->prepare("SELECT title, exam_code, class_id FROM exams WHERE exam_id = :id");
        $inf->execute([':id' => $ex_id]);
        $examInfo = $inf->fetch();
        if ($examInfo && !empty($examInfo['class_id'])) {
            $eTitle = $examInfo['title'];
            $notifTitle = "Exam Scheduled: " . $eTitle;
            $timeLabel = ($sched_date ? date('d M Y', strtotime($sched_date)) : '') . ($sched_time ? ' at ' . date('h:i A', strtotime($sched_time)) : '');
            $notifMsg = "Assessment '$eTitle' has been scheduled" . ($timeLabel ? " for " . $timeLabel : "") . ($assignedClassName ? " for " . $assignedClassName : "") . ".";
            
            $stus = $pdo->prepare("SELECT user_id FROM users WHERE role = 'student' AND class_id = ?");
            $stus->execute([$examInfo['class_id']]);
            $insN = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, 'upcoming_exams.php', 0, :eid, NOW())");
            foreach ($stus->fetchAll() as $sr) {
                $chkN = $pdo->prepare("SELECT id FROM notifications WHERE user_id = :uid AND exam_id = :eid AND title = :title LIMIT 1");
                $chkN->execute([':uid' => $sr['user_id'], ':eid' => $ex_id, ':title' => $notifTitle]);
                if (!$chkN->fetch()) {
                    $insN->execute([':uid' => $sr['user_id'], ':title' => $notifTitle, ':msg' => $notifMsg, ':eid' => $ex_id]);
                }
            }
        }
    } catch (Exception $e) {}

    $message = "Assessment schedule & cohort parameters updated successfully!";
    $statusClass = "alert-success";
}

// Fetch all exams for this teacher with question counts and attempt telemetry
$activeExamsStmt = $pdo->prepare("
    SELECT e.*, c.class_name, c.class_code, u.username as teacher_name, 
        COUNT(DISTINCT q.question_id) as q_count,
        (SELECT COUNT(*) FROM student_attempts sa WHERE sa.exam_id = e.exam_id) as attempt_count,
        (SELECT COUNT(*) FROM active_exam_sessions aes WHERE aes.exam_id = e.exam_id) as active_session_count,
        (SELECT COUNT(*) FROM student_results sr WHERE sr.exam_id = e.exam_id) as result_count
    FROM exams e 
    LEFT JOIN classes c ON e.class_id = c.class_id
    LEFT JOIN questions q ON e.exam_id = q.exam_id 
    JOIN users u ON e.teacher_id = u.user_id
    WHERE e.teacher_id = :tid
    GROUP BY e.exam_id 
    ORDER BY e.exam_id DESC
");
$activeExamsStmt->execute([':tid' => $teacher_id]);
$active_exams = $activeExamsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Assessments & Scheduling - ChronosExam</title>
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
        .dropdown-menu.show { z-index: 2000 !important; }
        @media (max-width: 991px) {
            .sidebar { position: relative; width: 100%; min-height: auto; }
            .main-content { margin-left: 0; padding: 20px; }
        }
    </style>
</head>
<body>

    <!-- LEFT SIDEBAR -->
    <div class="sidebar d-flex flex-column justify-content-between">
        <div>
            <div class="brand-box">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:32px; height:32px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="myClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="myClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="myClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>
            <div class="list-group list-group-flush mt-3">
                <a href="teacher_dashboard.php" class="list-group-item"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item active"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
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
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
            <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                <i class="bi bi-journal-text text-emerald"></i> Assessment Management & Scheduling
            </h4>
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

                <a href="create_exam.php" class="btn btn-primary fw-bold shadow-sm px-4">
                    <i class="bi bi-plus-circle me-1"></i> Create New Exam
                </a>
            </div>
        </div>

        <?php if (!empty($message)): ?>
            <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-4 mb-4"><?php echo $message; ?></div>
        <?php endif; ?>

        <!-- SEARCH & STATUS FILTER BAR -->
        <div class="card card-modern p-3 mb-4">
            <div class="row g-2 align-items-center">
                <div class="col-md-5">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" id="examFilterSearch" class="form-control" placeholder="Search by Exam Code, Title, Class, or Subject...">
                    </div>
                </div>
                <div class="col-md-4">
                    <select id="examStatusFilterSelect" class="form-select">
                        <option value="All">All Statuses (Published, Locked, Draft)</option>
                        <option value="Published">Published Only</option>
                        <option value="Locked">Locked Only</option>
                        <option value="Draft">Draft Only</option>
                    </select>
                </div>
                <div class="col-md-3 text-end">
                    <span class="text-muted small fw-bold" id="examMatchCount">Showing all active exams</span>
                </div>
            </div>
        </div>

        <div class="card card-modern p-3 has-dropdown">
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle" id="examsMainTable">
                        <thead>
                            <tr>
                                <th class="px-3 py-3">Class & Code</th>
                                <th class="px-3 py-3">Title & Subject</th>
                                <th class="px-3 py-3">Instructor</th>
                                <th class="px-3 py-3">Duration & Schedule</th>
                                <th class="px-3 py-3">Status</th>
                                <th class="px-3 py-3">Result Vis.</th>
                                <th class="px-3 py-3 text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($active_exams) > 0): ?>
                                <?php foreach ($active_exams as $ex): 
                                    $attCount = intval($ex['attempt_count'] ?? 0);
                                    $actCount = intval($ex['active_session_count'] ?? 0);
                                    $resCount = intval($ex['result_count'] ?? 0);
                                    $totalStarted = $attCount + $actCount + $resCount;
                                    $has_started = ($totalStarted > 0);
                                ?>
                                    <tr class="exam-row" data-status="<?php echo htmlspecialchars($ex['status']); ?>">
                                        <td class="px-3 py-3">
                                            <span class="badge bg-emerald bg-opacity-10 text-emerald fw-bold mb-1 d-inline-block">
                                                <i class="bi bi-people-fill me-1"></i> <?php echo htmlspecialchars(!empty($ex['class_name']) ? $ex['class_name'] : ($ex['class_assigned'] ?? 'BCA A')); ?>
                                            </span>
                                            <div class="fw-bold text-primary search-code"><?php echo htmlspecialchars($ex['exam_code']); ?></div>
                                        </td>
                                        <td class="px-3 py-3">
                                            <div class="fw-bold search-title d-flex align-items-center gap-2">
                                                <span><?php echo htmlspecialchars($ex['title']); ?></span>
                                                <?php if ($has_started): ?>
                                                    <span class="badge bg-warning bg-opacity-10 text-warning border border-warning border-opacity-25" title="<?php echo $totalStarted; ?> student attempt(s)/session(s) recorded">
                                                        <i class="bi bi-lock-fill"></i> In-Progress
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="d-flex flex-wrap align-items-center gap-2 mt-1">
                                                <small class="text-muted search-subject"><?php echo htmlspecialchars($ex['subject']); ?></small>
                                                <span class="text-muted">•</span>
                                                <span class="badge bg-primary bg-opacity-10 text-primary fw-bold px-2 py-0.5">
                                                    <i class="bi bi-question-circle me-1"></i> <?php echo intval($ex['q_count']); ?> Qs
                                                </span>
                                                <?php if (intval($ex['exam_mode'] ?? 1) === 3): ?>
                                                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25 px-2 py-0.5" title="Mode 3: Advanced Formats">
                                                        <i class="bi bi-layers-half me-1"></i> Mode 3 (<?php echo ($ex['format_distribution_type'] === 'round_robin') ? 'Round-Robin' : 'Manual'; ?>)
                                                    </span>
                                                <?php endif; ?>
                                                <a href="add_questions.php?exam_id=<?php echo $ex['exam_id']; ?>" class="small text-decoration-none fw-bold text-emerald ms-1" title="Edit Questions">
                                                    <i class="bi bi-pencil-square"></i> Q-Bank
                                                </a>
                                            </div>
                                        </td>
                                        <td class="px-3 py-3 fw-semibold small"><?php echo htmlspecialchars($ex['teacher_name']); ?></td>
                                        <td class="px-3 py-3">
                                            <div class="badge bg-secondary mb-1"><i class="bi bi-clock me-1"></i><?php echo htmlspecialchars($ex['duration']); ?> mins</div>
                                            <?php if (!empty($ex['scheduled_time'])): ?>
                                                <div class="small text-emerald fw-bold"><i class="bi bi-calendar-check me-1"></i> Start: <?php echo date('d M Y, h:i A', strtotime((!empty($ex['scheduled_date']) && $ex['scheduled_date'] !== '0000-00-00' ? $ex['scheduled_date'] . ' ' : date('Y-m-d') . ' ') . $ex['scheduled_time'])); ?></div>
                                                <?php if (!empty($ex['end_time'])): ?>
                                                    <div class="small text-muted"><i class="bi bi-calendar-x me-1"></i> End: <?php echo date('d M Y, h:i A', strtotime($ex['end_time'])); ?></div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <div class="small text-muted fst-italic"><i class="bi bi-lightning-charge me-1"></i> On-Demand</div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-3">
                                            <?php 
                                                $st = $ex['status'];
                                                $badgeClass = (strtolower($st) === 'published') ? 'bg-emerald' : ((strtolower($st) === 'locked') ? 'bg-danger' : 'bg-warning text-dark');
                                            ?>
                                            <a href="my_exams.php?toggle_status_id=<?php echo $ex['exam_id']; ?>&current_status=<?php echo $st; ?>" class="badge <?php echo $badgeClass; ?> text-decoration-none px-2.5 py-1.5" title="Click to toggle status">
                                                <i class="bi <?php echo (strtolower($st) === 'published') ? 'bi-check-circle-fill' : 'bi-lock-fill'; ?> me-1"></i><?php echo htmlspecialchars($st); ?>
                                            </a>
                                        </td>
                                        <td class="px-3 py-3">
                                            <?php if (intval($ex['results_published'] ?? 0) === 1): ?>
                                                <span class="badge bg-success"><i class="bi bi-eye-fill me-1"></i> Visible</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary"><i class="bi bi-eye-slash-fill me-1"></i> Hidden</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-3 text-end align-middle">
                                            <div class="table-actions justify-content-end">
                                                <!-- PRIMARY QUICK ACTION: TEST RUN / PLAY -->
                                                <a href="take_exam.php?exam_id=<?php echo $ex['exam_id']; ?>" target="_blank" class="btn btn-sm btn-emerald px-2.5 py-1.5 fw-bold" title="Test / Preview Exam Run">
                                                    <i class="bi bi-play-circle-fill me-1"></i> <span class="d-none d-lg-inline small">Test Run</span>
                                                </a>

                                                <!-- CLEAN THREE-DOTS ACTIONS DROPDOWN -->
                                                <div class="dropdown d-inline-block">
                                                    <button class="btn btn-sm btn-outline-secondary px-2 py-1.5 dropdown-toggle no-caret" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Actions Menu">
                                                        <i class="bi bi-three-dots-vertical"></i>
                                                    </button>
                                                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-2" style="min-width: 220px; z-index: 1050;">
                                                        <!-- 1. EDIT ACTION (SAFEGUARDED) -->
                                                        <?php if ($has_started): ?>
                                                            <li>
                                                                <span class="dropdown-item rounded-2 py-2 small text-muted disabled" data-bs-toggle="tooltip" data-bs-placement="left" title="Editing disabled: <?php echo $totalStarted; ?> active candidate attempt(s) recorded. Modifications are locked to preserve data integrity.">
                                                                    <i class="bi bi-lock-fill text-warning me-2"></i> Edit (Locked)
                                                                </span>
                                                            </li>
                                                        <?php else: ?>
                                                            <li>
                                                                <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="edit_exam.php?id=<?php echo $ex['exam_id']; ?>">
                                                                    <i class="bi bi-pencil-square text-primary"></i> Edit Assessment
                                                                </a>
                                                            </li>
                                                        <?php endif; ?>

                                                        <!-- 2. DUPLICATE ACTION -->
                                                        <li>
                                                            <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="my_exams.php?duplicate_id=<?php echo $ex['exam_id']; ?>" onclick="return confirm('Duplicate Exam: Create a full editable copy of this assessment and its question bank?');">
                                                                <i class="bi bi-copy text-info"></i> Duplicate Exam
                                                            </a>
                                                        </li>

                                                        <!-- 3. QR CODE ACTION -->
                                                        <li>
                                                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" type="button" data-bs-toggle="modal" data-bs-target="#qrModal<?php echo $ex['exam_id']; ?>">
                                                                <i class="bi bi-qr-code text-secondary"></i> QR Code & Share
                                                            </button>
                                                        </li>

                                                        <!-- 4. LOCK / UNLOCK TOGGLE -->
                                                        <li>
                                                            <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="my_exams.php?toggle_status_id=<?php echo $ex['exam_id']; ?>&current_status=<?php echo $ex['status']; ?>">
                                                                <i class="bi <?php echo (strtolower($ex['status']) === 'published') ? 'bi-lock text-warning' : 'bi-unlock text-emerald'; ?>"></i> <?php echo (strtolower($ex['status']) === 'published') ? 'Lock Assessment' : 'Unlock / Publish'; ?>
                                                            </a>
                                                        </li>

                                                        <!-- 5. ADVANCED ANALYTICS -->
                                                        <li>
                                                            <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="exam_advanced_analytics.php?exam_id=<?php echo $ex['exam_id']; ?>">
                                                                <i class="bi bi-graph-up text-emerald"></i> Advanced Analytics
                                                            </a>
                                                        </li>

                                                        <!-- 6. SCHEDULE & COHORT -->
                                                        <li>
                                                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" type="button" data-bs-toggle="modal" data-bs-target="#schedModal<?php echo $ex['exam_id']; ?>">
                                                                <i class="bi bi-calendar-event text-primary"></i> Schedule & Cohort
                                                            </button>
                                                        </li>

                                                        <!-- 7. QUESTION BANK -->
                                                        <li>
                                                            <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="add_questions.php?exam_id=<?php echo $ex['exam_id']; ?>">
                                                                <i class="bi bi-patch-plus text-primary"></i> Question Bank
                                                            </a>
                                                        </li>

                                                        <?php if (intval($ex['exam_mode'] ?? 1) === 3): ?>
                                                            <li>
                                                                <a class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" href="assign_formats.php?exam_id=<?php echo $ex['exam_id']; ?>">
                                                                    <i class="bi bi-people text-info"></i> Manage Exam Sets
                                                                </a>
                                                            </li>
                                                        <?php endif; ?>

                                                        <li><hr class="dropdown-divider my-1"></li>

                                                        <!-- 8. DELETE (WITH CONFIRMATION MODAL) -->
                                                        <li>
                                                            <button class="dropdown-item rounded-2 py-2 small text-danger d-flex align-items-center gap-2" type="button" onclick="openDeleteExamModal(<?php echo $ex['exam_id']; ?>, '<?php echo htmlspecialchars(addslashes($ex['title'])); ?>', '<?php echo htmlspecialchars($ex['exam_code']); ?>', <?php echo intval($ex['q_count']); ?>)">
                                                                <i class="bi bi-trash3-fill"></i> Delete Assessment
                                                            </button>
                                                        </li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="7" class="text-center text-muted py-5">No active assessments found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- MODALS FOR SCHEDULING & DETAILS -->
            <?php foreach ($active_exams as $ex): 
                $qStmt = $pdo->prepare("SELECT * FROM questions WHERE exam_id = :eid ORDER BY question_id ASC");
                $qStmt->execute([':eid' => $ex['exam_id']]);
                $exam_questions = $qStmt->fetchAll();
                $qrData = chronos_base_url() . "/exam_instructions.php?exam_id=" . $ex['exam_id'];
                $qrUrl  = "https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=" . urlencode($qrData);
            ?>
                <!-- SCHEDULE MODAL -->
                <div class="modal fade" id="schedModal<?php echo $ex['exam_id']; ?>" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header border-0 pb-0 px-4 pt-4">
                                <h5 class="fw-bold mb-0"><i class="bi bi-calendar-event text-emerald me-2"></i>Schedule Assessment</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <form action="my_exams.php" method="POST">
                                <input type="hidden" name="schedule_exam" value="1">
                                <input type="hidden" name="exam_id" value="<?php echo $ex['exam_id']; ?>">
                                <div class="modal-body p-4">
                                    <div class="mb-3">
                                        <label class="form-label small fw-bold text-uppercase">Target Class / Cohort <span class="text-danger">*</span></label>
                                        <select name="class_id" class="form-select" required>
                                            <option value="">-- Select Class / Cohort --</option>
                                            <?php foreach ($allClasses as $clsOpt): ?>
                                                <option value="<?php echo $clsOpt['class_id']; ?>" <?php echo (intval($ex['class_id'] ?? 0) === intval($clsOpt['class_id'])) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($clsOpt['class_name'] . ' (' . $clsOpt['class_code'] . ')'); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="row g-2 mb-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-uppercase">Scheduled Date <span class="text-danger">*</span></label>
                                            <input type="date" name="scheduled_date" class="form-control" value="<?php echo htmlspecialchars($ex['scheduled_date'] ?? ''); ?>" required>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-bold text-uppercase">Scheduled Time</label>
                                            <input type="time" name="scheduled_time" class="form-control" value="<?php echo !empty($ex['scheduled_time']) ? date('H:i', strtotime($ex['scheduled_time'])) : ''; ?>">
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label small fw-bold text-uppercase">Schedule Closing / Deadline</label>
                                        <input type="datetime-local" name="end_time" class="form-control" value="<?php echo !empty($ex['end_time']) ? date('Y-m-d\TH:i', strtotime($ex['end_time'])) : ''; ?>">
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label small fw-bold text-uppercase">Syllabus & Instructions for Students</label>
                                        <textarea name="syllabus_instructions" class="form-control" rows="3" placeholder="Enter key topics, syllabus units, or examination instructions..."><?php echo htmlspecialchars($ex['syllabus_instructions'] ?? ''); ?></textarea>
                                        <small class="text-muted">This will be prominently displayed to students on their Upcoming Exams portal.</small>
                                    </div>
                                </div>
                                <div class="modal-footer border-0 px-4 pb-4">
                                    <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-emerald px-4 fw-bold shadow-sm">Save Schedule & Notify</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- VIEW DETAILS MODAL -->
                <div class="modal fade" id="viewExamModal<?php echo $ex['exam_id']; ?>" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
                        <div class="modal-content">
                            <div class="modal-header border-0 pb-0 px-4 pt-4">
                                <div>
                                    <h5 class="fw-bold mb-0"><?php echo htmlspecialchars($ex['title']); ?> Complete Metadata</h5>
                                    <small class="text-muted">Code: <strong class="text-emerald"><?php echo htmlspecialchars($ex['exam_code']); ?></strong> | Duration: <?php echo $ex['duration']; ?> mins</small>
                                </div>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body p-4">
                                <div class="mb-4 p-3 rounded-3 border" style="background-color: var(--table-header);">
                                    <div class="row g-2">
                                        <div class="col-md-6"><strong>Class Attending:</strong> <?php echo htmlspecialchars($ex['class_assigned'] ?? 'BCA A'); ?></div>
                                        <div class="col-md-6"><strong>Subject:</strong> <?php echo htmlspecialchars($ex['subject']); ?></div>
                                        <div class="col-md-6"><strong>Instructor:</strong> <?php echo htmlspecialchars($ex['teacher_name']); ?></div>
                                        <div class="col-md-6"><strong>Status:</strong> <span class="badge bg-emerald"><?php echo htmlspecialchars($ex['status']); ?></span></div>
                                        <div class="col-md-6"><strong>Result Visibility:</strong> <?php echo intval($ex['results_published'] ?? 0) === 1 ? 'Published (ON)' : 'Locked (OFF)'; ?></div>
                                        <div class="col-md-6"><strong>Duration:</strong> <?php echo $ex['duration']; ?> minutes</div>
                                    </div>
                                </div>
                                <h6 class="fw-bold mb-3"><i class="bi bi-list-check me-2 text-emerald"></i>Configured Questions (<?php echo count($exam_questions); ?>)</h6>
                                <?php if (count($exam_questions) > 0): ?>
                                    <div class="d-flex flex-column gap-3">
                                        <?php foreach ($exam_questions as $idx => $q): ?>
                                            <div class="card border rounded-3 p-3">
                                                <div class="d-flex justify-content-between fw-bold mb-2">
                                                    <span class="text-primary">Q<?php echo ($idx + 1); ?>: <?php echo htmlspecialchars($q['question_text']); ?></span>
                                                    <span class="badge bg-secondary">Marks: <?php echo $q['marks']; ?></span>
                                                </div>
                                                <div class="row g-2 small text-muted ps-2">
                                                    <div class="col-6"><strong>A:</strong> <?php echo htmlspecialchars($q['option_a']); ?></div>
                                                    <div class="col-6"><strong>B:</strong> <?php echo htmlspecialchars($q['option_b']); ?></div>
                                                    <div class="col-6"><strong>C:</strong> <?php echo htmlspecialchars($q['option_c']); ?></div>
                                                    <div class="col-6"><strong>D:</strong> <?php echo htmlspecialchars($q['option_d']); ?></div>
                                                </div>
                                                <div class="mt-2 pt-2 border-top small text-emerald fw-bold">
                                                    <i class="bi bi-check-circle-fill me-1"></i> Correct Answer: Option <?php echo $q['correct_option']; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center py-4 text-muted border rounded-3">No questions configured yet.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- QR & DIRECT LINK MODAL -->
                <div class="modal fade" id="qrModal<?php echo $ex['exam_id']; ?>" tabindex="-1" aria-hidden="true">
                  <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content rounded-4 border-0 p-4 text-center">
                      <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-share-fill text-emerald me-1"></i> Exam Access & Share</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                      </div>

                      <img src="<?php echo $qrUrl; ?>" alt="QR Code" class="img-fluid mx-auto mb-3 rounded shadow-sm border p-2 bg-white" style="width: 150px; height: 150px;">
                      <p class="small text-muted mb-3">Candidates can scan this QR code or use credentials below to enter.</p>

                      <div class="text-start mb-3">
                        <label class="form-label small text-muted text-uppercase mb-1">Unique Exam Code</label>
                        <div class="input-group">
                          <input type="text" id="shareCode_<?php echo $ex['exam_id']; ?>" class="form-control fw-bold text-emerald" value="<?php echo htmlspecialchars($ex['exam_code']); ?>" readonly>
                          <button class="btn btn-emerald" type="button" onclick="copyText('shareCode_<?php echo $ex['exam_id']; ?>', this)">
                            <i class="bi bi-clipboard me-1"></i> Copy
                          </button>
                        </div>
                      </div>

                      <div class="text-start mb-2">
                        <label class="form-label small text-muted text-uppercase mb-1">Direct Student Link</label>
                        <div class="input-group">
                          <input type="text" id="shareUrl_<?php echo $ex['exam_id']; ?>" class="form-control small" value="<?php echo $qrData; ?>" readonly>
                          <button class="btn btn-outline-secondary" type="button" onclick="copyText('shareUrl_<?php echo $ex['exam_id']; ?>', this)">
                            <i class="bi bi-link-45deg me-1"></i> Copy Link
                          </button>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
            <?php endforeach; ?>

    </div>

    <!-- jQuery & Bootstrap JS & Theme Manager -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script src="assets/js/chronos_timepicker.js"></script>
    <script>
        function filterExamsTable() {
            const search = document.getElementById('examFilterSearch').value.toLowerCase();
            const statusVal = document.getElementById('examStatusFilterSelect').value.toLowerCase();
            const rows = document.querySelectorAll('#examsMainTable tbody tr.exam-row');
            let matchCount = 0;

            rows.forEach(row => {
                const code = row.querySelector('.search-code')?.textContent.toLowerCase() || '';
                const title = row.querySelector('.search-title')?.textContent.toLowerCase() || '';
                const subject = row.querySelector('.search-subject')?.textContent.toLowerCase() || '';
                const rowStatus = (row.getAttribute('data-status') || '').toLowerCase();

                const matchesSearch = code.includes(search) || title.includes(search) || subject.includes(search);
                const matchesStatus = (statusVal === 'all' || rowStatus === statusVal);

                if (matchesSearch && matchesStatus) {
                    row.style.display = '';
                    matchCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            const countBox = document.getElementById('examMatchCount');
            if (countBox) countBox.textContent = `Showing ${matchCount} matching exam(s)`;
        }

        document.getElementById('examFilterSearch')?.addEventListener('keyup', filterExamsTable);
        document.getElementById('examStatusFilterSelect')?.addEventListener('change', filterExamsTable);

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

        // Live SVG Clock Hands Sync
        function syncMyClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('myClockHour');
            const mEl = document.getElementById('myClockMinute');
            const sEl = document.getElementById('myClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncMyClock();
        setInterval(syncMyClock, 1000);

        // Strict Cascade Delete Modal Controller
        function openDeleteExamModal(examId, title, examCode, qCount) {
            $('#delete_exam_id, #delConfirmExamId').val(examId);
            $('#delConfirmTitle').text(title || 'Assessment');
            $('#delConfirmCode').text(examCode || '-');
            $('#delConfirmQCount').text(qCount || 0);
            
            $('#delAcknowledgeCheck, #confirm_delete_checkbox').prop('checked', false);
            $('#btnConfirmDelete, #delConfirmSubmitBtn')
                .prop('disabled', true)
                .css('pointer-events', 'none')
                .data('exam-id', examId)
                .attr('data-exam-id', examId);

            const modalEl = document.getElementById('confirmCascadeDeleteModal') || document.getElementById('deleteExamConfirmModal');
            if (modalEl) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            }
        }

        // Checkbox listener to enable / disable button
        $(document).on('change', '#delAcknowledgeCheck, #confirm_delete_checkbox', function() {
            const isChecked = $(this).is(':checked');
            $('#delAcknowledgeCheck, #confirm_delete_checkbox').prop('checked', isChecked);
            $('#btnConfirmDelete, #delConfirmSubmitBtn')
                .prop('disabled', !isChecked)
                .css('pointer-events', isChecked ? 'auto' : 'none');
        });

        // Event delegation click handler for Permanent Delete via delete_exam.php
        $(document).on('click', '#btnConfirmDelete, #delConfirmSubmitBtn', function(e) {
            e.preventDefault();
            const examId = $('#delete_exam_id').val() || $('#delConfirmExamId').val() || $(this).data('exam-id');
            if (!examId) {
                alert('Invalid Exam ID');
                return;
            }

            const $btn = $('#btnConfirmDelete, #delConfirmSubmitBtn');
            $btn.prop('disabled', true).css('pointer-events', 'none').html('<span class="spinner-border spinner-border-sm me-1"></span> Deleting...');

            // Execute AJAX POST to delete_exam.php
            $.ajax({
                url: 'delete_exam.php',
                type: 'POST',
                data: { exam_id: examId },
                dataType: 'json',
                success: function(response) {
                    if (response && response.success) {
                        const modalEl = document.getElementById('confirmCascadeDeleteModal') || document.getElementById('deleteExamConfirmModal');
                        if (modalEl) {
                            const modal = bootstrap.Modal.getInstance(modalEl);
                            if (modal) modal.hide();
                        }
                        location.reload();
                    } else {
                        alert('Cascade Delete Error: ' + ((response && response.error) ? response.error : 'Unknown error'));
                        location.reload();
                    }
                },
                error: function(xhr, status, error) {
                    try {
                        const res = JSON.parse(xhr.responseText);
                        if (res && res.success) {
                            location.reload();
                            return;
                        }
                    } catch(e) {}
                    alert('Error executing cascade delete: ' + error);
                    location.reload();
                }
            });
        });

        document.addEventListener('DOMContentLoaded', function() {
            var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
            tooltipTriggerList.map(function (el) {
                return new bootstrap.Tooltip(el);
            });

            // Initialize table action dropdowns with Popper fixed strategy to prevent clipping by table-responsive
            document.querySelectorAll('#examsMainTable [data-bs-toggle="dropdown"]').forEach(el => {
                const dd = el.closest('.dropdown');
                const menu = dd.querySelector('.dropdown-menu');
                new bootstrap.Dropdown(el, { popperConfig: { strategy: 'fixed' } });
                // Move the menu to <body> while open so no card/header stacking context can hide it
                dd.addEventListener('show.bs.dropdown', () => { document.body.appendChild(menu); });
                dd.addEventListener('hidden.bs.dropdown', () => { dd.appendChild(menu); });
            });
        });
    </script>

    <!-- STRICT CASCADE DELETE CONFIRMATION MODAL -->
    <div class="modal fade" id="confirmCascadeDeleteModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="modal-header bg-danger text-white border-0 px-4 py-3">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                        Confirm Cascade Delete
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                <form id="cascadeDeleteForm" action="my_exams.php" method="POST">
                    <input type="hidden" name="action" value="delete_exam">
                    <input type="hidden" name="exam_id" id="delete_exam_id" value="">
                    <input type="hidden" id="delConfirmExamId" value="">

                    <div class="modal-body p-4">
                        <div class="alert alert-danger bg-danger bg-opacity-10 border border-danger border-opacity-25 rounded-3 mb-3 small">
                            <strong class="d-block mb-1 text-danger"><i class="bi bi-radiation me-1"></i> Irreversible Action:</strong>
                            Deleting this assessment will permanently remove the exam and cascade-delete:
                            <ul class="mb-0 ps-3 mt-1 text-muted">
                                <li>All <strong><span id="delConfirmQCount">0</span></strong> question bank entries</li>
                                <li>All Mode 3 format sets & allocations</li>
                                <li>Proctoring records, telemetry logs, and student attempts</li>
                            </ul>
                        </div>

                        <div class="p-3 rounded-3 border mb-3" style="background-color: var(--table-header);">
                            <div class="small text-muted text-uppercase fw-bold mb-1">Target Assessment</div>
                            <div class="fw-bold fs-6 text-dark" id="delConfirmTitle">-</div>
                            <div class="small text-muted mt-1">Unique Code: <code class="fw-bold text-danger" id="delConfirmCode">-</code></div>
                        </div>

                        <div class="form-check p-2 rounded-2 border bg-light">
                            <input class="form-check-input ms-0 me-2" type="checkbox" id="delAcknowledgeCheck" required>
                            <input type="checkbox" id="confirm_delete_checkbox" class="d-none">
                            <label class="form-check-label small fw-semibold text-dark" for="delAcknowledgeCheck">
                                I confirm that I want to permanently delete this exam and all associated data.
                            </label>
                        </div>
                    </div>

                    <div class="modal-footer border-0 px-4 pb-4 pt-0">
                        <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" id="btnConfirmDelete" class="btn btn-danger px-4 fw-bold shadow-sm" disabled style="pointer-events: none;">
                            <i class="bi bi-trash3-fill me-1"></i> Permanently Delete
                        </button>
                        <button type="submit" id="delConfirmSubmitBtn" class="d-none" disabled></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <!-- Backward Compatibility Modal Alias -->
    <div id="deleteExamConfirmModal" class="d-none"></div>
</body>
</html>
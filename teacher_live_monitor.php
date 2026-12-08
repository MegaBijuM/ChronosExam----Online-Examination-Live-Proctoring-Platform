<?php
session_start();
require 'includes/db.php';

// Security Check: Teacher or Admin Only
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'])) {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];
$role       = $_SESSION['role'];

// Handle Session Recovery / Re-authorize Student Action
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['recover_student_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || (isset($_GET['recover_student_id']) && isset($_GET['exam_id']))) {
    $rec_student = intval($_POST['recover_student_id'] ?? $_GET['recover_student_id']);
    $rec_exam    = intval($_POST['exam_id'] ?? $_GET['exam_id']);
    
    // Verify exam belongs to teacher (or admin override)
    $chkStmt = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :eid" . ($role === 'teacher' ? " AND teacher_id = :tid" : ""));
    $chkParams = [':eid' => $rec_exam];
    if ($role === 'teacher') $chkParams[':tid'] = $teacher_id;
    $chkStmt->execute($chkParams);

    if ($chkStmt->rowCount() > 0) {
        $pdo->prepare("DELETE FROM active_exam_sessions WHERE student_id = :sid AND exam_id = :eid")->execute([':sid' => $rec_student, ':eid' => $rec_exam]);
        $pdo->prepare("DELETE FROM live_student_activity WHERE student_id = :sid AND exam_id = :eid")->execute([':sid' => $rec_student, ':eid' => $rec_exam]);
    }
    
    header("Location: teacher_live_monitor.php?exam_id=" . $rec_exam);
    exit;
}

// Handle Emergency Force Stop / Resume Exam Action
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stop_exam_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['stop_exam_id'])) {
    $stop_id = intval($_POST['stop_exam_id'] ?? $_GET['stop_exam_id']);
    $updQ = "UPDATE exams SET status = 'Stopped', is_stopped = 1 WHERE exam_id = :id" . ($role === 'teacher' ? " AND teacher_id = :tid" : "");
    $updParams = [':id' => $stop_id];
    if ($role === 'teacher') $updParams[':tid'] = $teacher_id;
    $pdo->prepare($updQ)->execute($updParams);
    $pdo->prepare("UPDATE live_student_activity SET status = 'Force Stopped' WHERE exam_id = :id")->execute([':id' => $stop_id]);

    header("Location: teacher_live_monitor.php?exam_id=" . $stop_id);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resume_exam_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['resume_exam_id'])) {
    $res_id = intval($_POST['resume_exam_id'] ?? $_GET['resume_exam_id']);
    $updQ = "UPDATE exams SET status = 'Published', is_stopped = 0 WHERE exam_id = :id" . ($role === 'teacher' ? " AND teacher_id = :tid" : "");
    $updParams = [':id' => $res_id];
    if ($role === 'teacher') $updParams[':tid'] = $teacher_id;
    $pdo->prepare($updQ)->execute($updParams);

    header("Location: teacher_live_monitor.php?exam_id=" . $res_id);
    exit;
}

// Handle Reset Telemetry Action (Archive into Telemetry History, then clear live streams)
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_telemetry_exam_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['reset_telemetry_exam_id'])) {
    $rst_exam = intval($_POST['reset_telemetry_exam_id'] ?? $_GET['reset_telemetry_exam_id']);

    $chkStmt = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :eid" . ($role === 'teacher' ? " AND teacher_id = :tid" : ""));
    $chkParams = [':eid' => $rst_exam];
    if ($role === 'teacher') $chkParams[':tid'] = $teacher_id;
    $chkStmt->execute($chkParams);

    if ($chkStmt->rowCount() > 0) {
        // 1. Archive live student activity into telemetry_history table safely
        try {
            $acts = $pdo->prepare("SELECT * FROM live_student_activity WHERE exam_id = :eid");
            $acts->execute([':eid' => $rst_exam]);
            $archiveStmt = $pdo->prepare("
                INSERT INTO telemetry_history (exam_id, student_id, status, current_question_index, current_question_seconds, question_history_json, remaining_questions, submitted_at, violation_count, tab_switch_count, warning_count, archived_at)
                VALUES (:eid, :sid, :st, :cqi, :cqs, :qhj, :rq, :sub, :vc, :tsc, :wc, NOW())
            ");
            foreach ($acts->fetchAll(PDO::FETCH_ASSOC) as $act) {
                $archiveStmt->execute([
                    ':eid' => $rst_exam,
                    ':sid' => $act['student_id'],
                    ':st'  => $act['status'] ?? 'Archived',
                    ':cqi' => intval($act['current_question_index'] ?? $act['current_question'] ?? 0),
                    ':cqs' => intval($act['current_question_seconds'] ?? 0),
                    ':qhj' => $act['question_history_json'] ?? null,
                    ':rq'  => intval($act['remaining_count'] ?? 0),
                    ':sub' => !empty($act['submitted_at']) ? $act['submitted_at'] : null,
                    ':vc'  => intval($act['violation_count'] ?? 0),
                    ':tsc' => intval($act['tab_switch_count'] ?? 0),
                    ':wc'  => intval($act['warning_count'] ?? 0)
                ]);
            }
        } catch (Exception $e) {}

        // 2. Archive student_results into results_archive safely
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `results_archive` (
              `archive_id` INT AUTO_INCREMENT PRIMARY KEY,
              `result_id` INT NULL,
              `exam_id` INT NOT NULL,
              `student_id` INT NOT NULL,
              `score` INT DEFAULT 0,
              `total_marks` INT DEFAULT 0,
              `status` VARCHAR(50) DEFAULT 'Archived',
              `submitted_at` DATETIME NULL,
              `archived_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $resStmt = $pdo->prepare("SELECT * FROM student_results WHERE exam_id = :eid");
            $resStmt->execute([':eid' => $rst_exam]);
            $insRes = $pdo->prepare("
                INSERT INTO results_archive (result_id, exam_id, student_id, score, total_marks, status, submitted_at, archived_at)
                VALUES (:rid, :eid, :sid, :score, :tm, :st, :sub, NOW())
            ");
            foreach ($resStmt->fetchAll(PDO::FETCH_ASSOC) as $resRow) {
                $insRes->execute([
                    ':rid'   => $resRow['result_id'],
                    ':eid'   => $rst_exam,
                    ':sid'   => $resRow['student_id'],
                    ':score' => intval($resRow['score'] ?? 0),
                    ':tm'    => intval($resRow['total_marks'] ?? 0),
                    ':st'    => $resRow['status'] ?? 'Archived',
                    ':sub'   => $resRow['submitted_at'] ?? null
                ]);
            }
            $pdo->prepare("DELETE FROM student_results WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
        } catch (Exception $e) {}

        // 3. Purge active attempts & attempt questions for this exam
        try {
            $pdo->prepare("DELETE FROM attempt_questions WHERE exam_id = :eid OR attempt_id IN (SELECT attempt_id FROM student_attempts WHERE exam_id = :eid2)")->execute([':eid' => $rst_exam, ':eid2' => $rst_exam]);
            $pdo->prepare("DELETE FROM student_attempts WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
        } catch (Exception $e) {}

        // 4. Purge student_responses if table exists
        try {
            $pdo->prepare("DELETE FROM student_responses WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
        } catch (Exception $e) {}

        // 5. Purge live sessions & proctor snapshots
        try {
            $pdo->prepare("DELETE FROM active_exam_sessions WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
            $pdo->prepare("DELETE FROM live_student_activity WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
            $pdo->prepare("DELETE FROM proctor_snapshots WHERE exam_id = :eid")->execute([':eid' => $rst_exam]);
        } catch (Exception $e) {}
    }

    header("Location: teacher_live_monitor.php?exam_id=" . $rst_exam . "&reset_done=1");
    exit;
}

// Handle Targeted Proctor Warning Dispatch (AJAX / POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_proctor_warning'])) {
    $target_sid = intval($_POST['student_id'] ?? 0);
    $target_eid = intval($_POST['exam_id'] ?? 0);
    $warning_msg = trim($_POST['warning_message'] ?? 'Warning: Proctor detected window/focus switch. Return to your exam immediately.');

    // Security check: Teacher must own exam
    $chkStmt = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :eid" . ($role === 'teacher' ? " AND teacher_id = :tid" : ""));
    $chkParams = [':eid' => $target_eid];
    if ($role === 'teacher') $chkParams[':tid'] = $teacher_id;
    $chkStmt->execute($chkParams);

    if ($chkStmt->rowCount() > 0) {
        $actStmt = $pdo->prepare("SELECT * FROM live_student_activity WHERE student_id = :sid AND exam_id = :eid");
        $actStmt->execute([':sid' => $target_sid, ':eid' => $target_eid]);
        $actRow = $actStmt->fetch();

        $vCount = intval($actRow['warning_count'] ?? 0) + 1;
        $vLogs = [];
        if (!empty($actRow['violation_logs'])) {
            $dec = json_decode($actRow['violation_logs'], true);
            if (is_array($dec)) $vLogs = $dec;
        }
        $vLogs[] = [
            'type' => 'Educator Direct Alert',
            'reason' => $warning_msg,
            'timestamp' => date('Y-m-d H:i:s'),
            'issued_by' => 'Teacher'
        ];
        $jsonLogs = json_encode($vLogs);

        if ($actRow) {
            $upd = $pdo->prepare("UPDATE live_student_activity SET warning_count = :wc, violation_count = :vc, violation_logs = :vl WHERE student_id = :sid AND exam_id = :eid");
            $upd->execute([':wc' => $vCount, ':vc' => $vCount, ':vl' => $jsonLogs, ':sid' => $target_sid, ':eid' => $target_eid]);
        } else {
            $ins = $pdo->prepare("INSERT INTO live_student_activity (exam_id, student_id, warning_count, violation_count, violation_logs, status) VALUES (:eid, :sid, :wc, :vc, :vl, 'Warning Sent')");
            $ins->execute([':eid' => $target_eid, ':sid' => $target_sid, ':wc' => $vCount, ':vc' => $vCount, ':vl' => $jsonLogs]);
        }

        header('Content-Type: application/json');
        try {
        require_once __DIR__ . '/includes/schema_helper.php';
        chronos_ensure_alerts_table($pdo);
        $alertIns = $pdo->prepare("INSERT INTO proctor_alerts (exam_id, student_id, message, sender_role, sender_name) VALUES (:e, :s, :m, :r, :n)");
        $alertIns->execute([':e' => $target_eid, ':s' => $target_sid, ':m' => $warning_msg, ':r' => 'teacher', ':n' => ($_SESSION['username'] ?? 'Teacher')]);
    } catch (Exception $e) {}
    echo json_encode(['status' => 'success', 'message' => 'Proctor warning dispatched directly to student!']);
        exit;
    }
}

// Fetch scoped exams for selection
if ($role === 'admin') {
    $examsStmt = $pdo->query("SELECT exam_id, title, exam_code, status, is_stopped FROM exams WHERE LOWER(status) != 'archived' ORDER BY exam_id DESC");
} else {
    $examsStmt = $pdo->prepare("SELECT exam_id, title, exam_code, status, is_stopped FROM exams WHERE teacher_id = :tid AND LOWER(status) != 'archived' ORDER BY exam_id DESC");
    $examsStmt->execute([':tid' => $teacher_id]);
}
$exams = $examsStmt->fetchAll();

$selected_exam_id = intval($_GET['exam_id'] ?? ($exams[0]['exam_id'] ?? 0));

$currentExamObj = null;
foreach ($exams as $e) {
    if ($e['exam_id'] === $selected_exam_id) {
        $currentExamObj = $e;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Educator Live Proctoring & Telemetry - ChronosExam</title>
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

        /* === KPI STAT CARDS === */
        .kpi-stat-card {
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            border-radius: 16px;
            position: relative;
            overflow: hidden;
            cursor: pointer;
        }
        .kpi-stat-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 12px 40px rgba(0,0,0,0.18);
        }
        .kpi-stat-card .kpi-value {
            font-size: 2rem;
            font-weight: 800;
            transition: all 0.4s ease;
        }
        .kpi-stat-card .kpi-label {
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
        }

        /* === RADAR & PULSE ANIMATIONS === */
        .live-pulse-badge {
            position: relative;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .live-pulse-badge .pulse-dot {
            width: 10px; height: 10px;
            border-radius: 50%;
            background: #ef4444;
            position: relative;
            flex-shrink: 0;
        }
        .live-pulse-badge .pulse-dot::before {
            content: '';
            position: absolute;
            top: 50%; left: 50%;
            width: 10px; height: 10px;
            border-radius: 50%;
            border: 2px solid #ef4444;
            transform: translate(-50%, -50%);
            animation: radarPulse 2s infinite ease-out;
        }
        @keyframes radarPulse {
            0% { width: 10px; height: 10px; opacity: 1; }
            100% { width: 40px; height: 40px; opacity: 0; }
        }

        .attending-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            background: #10b981;
            display: inline-block;
            position: relative;
        }
        .attending-dot::before {
            content: '';
            position: absolute;
            top: 50%; left: 50%;
            width: 8px; height: 8px;
            border-radius: 50%;
            border: 2px solid #10b981;
            transform: translate(-50%, -50%);
            animation: radarPulseGreen 1.8s infinite ease-out;
        }
        @keyframes radarPulseGreen {
            0% { width: 8px; height: 8px; opacity: 1; }
            100% { width: 28px; height: 28px; opacity: 0; }
        }

        /* === TELEMETRY CARDS === */
        .telemetry-card {
            transition: all 0.35s cubic-bezier(0.4, 0, 0.2, 1);
            border-left: 4px solid var(--sidebar-border);
            border-radius: 14px;
        }
        .telemetry-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 10px 30px rgba(0,0,0,0.12);
        }
        .telemetry-card.attending { border-left-color: #10b981; }
        .telemetry-card.submitted { border-left-color: #0ea5e9; }
        .telemetry-card.disconnected { border-left-color: #ef4444; }
        .telemetry-card.blocked { border-left-color: #8b5cf6; }

        /* === PROGRESS BAR SHIMMER === */
        .progress-shimmer {
            position: relative;
            overflow: hidden;
            border-radius: 6px;
        }
        .progress-shimmer .progress-bar {
            transition: width 0.6s ease;
        }
        .progress-shimmer .progress-bar::after {
            content: '';
            position: absolute;
            top: 0; left: 0;
            width: 100%; height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3), transparent);
            animation: shimmerEffect 2.5s infinite;
        }
        @keyframes shimmerEffect {
            0% { transform: translateX(-100%); }
            100% { transform: translateX(100%); }
        }

        .counter-animate {
            display: inline-block;
            transition: transform 0.3s ease, color 0.3s ease;
        }
        .counter-animate.bump {
            transform: scale(1.2);
        }

        /* === MODAL Z-INDEX FIX === */
        /* chronos-theme.css forces .modal-backdrop to 1085 and .modal to 1090 with !important.
           The old 1065 / 1060 values put the student modal BELOW that backdrop, so it looked faded and
           unclickable. An ID selector with !important beats the theme's class selectors, so 1095 always
           sits above the 1085 backdrop. */
        #studentTelemetryModal, #studentDeepDiveModal {
            z-index: 1095 !important;
        }
        #studentTelemetryModal .modal-dialog, #studentDeepDiveModal .modal-dialog {
            pointer-events: auto;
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
                    <line class="svg-clock-hand-hour" id="tchClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="tchClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="tchClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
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
                <a href="my_exams.php" class="list-group-item"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php" class="list-group-item"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="teacher_live_monitor.php" class="list-group-item active"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
                <a href="teacher_profile.php" class="list-group-item"><i class="bi bi-person-lines-fill me-2"></i> Profile Settings</a>
            </div>
        </div>

        <div class="p-3 border-top" style="border-color: var(--sidebar-border) !important;">
            <div class="dropdown theme-switcher-dropdown mb-2">
                <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center justify-content-between w-100 px-3 py-2" type="button" data-bs-toggle="dropdown">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Emerald Green</span>
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                    <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('signature')"><i class="bi bi-shield-fill-check text-emerald me-1"></i> Signature Emerald</button></li>
                    <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('light')"><i class="bi bi-sun-fill text-warning me-1"></i> Light Mode</button></li>
                    <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('dark')"><i class="bi bi-moon-stars-fill text-info me-1"></i> Dark Mode</button></li>
                </ul>
            </div>
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        
        <!-- HEADER PANEL -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
            <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                <i class="bi bi-broadcast text-danger"></i> Educator Live Assessment Telemetry
            </h4>
            
            <div class="d-flex align-items-center gap-3">
                <select class="form-select form-select-sm fw-bold border-0" id="examSelector" onchange="changeExam(this.value)" style="min-width: 220px; max-width: 320px;">
                    <?php if (count($exams) > 0): ?>
                        <?php foreach ($exams as $ex): ?>
                            <option value="<?php echo $ex['exam_id']; ?>" <?php echo ($ex['exam_id'] === $selected_exam_id) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($ex['exam_code'] . ' - ' . $ex['title']); ?>
                            </option>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <option value="0">No published exams found</option>
                    <?php endif; ?>
                </select>
                <span class="badge bg-danger shadow-sm py-2 px-3 fw-bold live-pulse-badge">
                    <span class="pulse-dot"></span> LIVE MONITOR
                </span>
            </div>
        </div>

        <!-- REAL-TIME PROCTORING ALERT TICKER -->
        <div id="proctorAlertContainer" class="mb-3 d-none"></div>

        <!-- INTERACTIVE SUMMARY STATS — 5-COLUMN HORIZONTAL GRID -->
        <div class="row row-cols-2 row-cols-md-5 g-3 mb-4">
            <!-- 1. Total Registered -->
            <div class="col">
                <div class="card card-modern kpi-stat-card p-3 text-center border-0 shadow-sm h-100" onclick="openKpiModal('total')" title="Click for enrolled candidates roster with registration timestamps">
                    <span class="kpi-label text-muted">TOTAL REGISTERED</span>
                    <div class="kpi-value counter-animate text-dark" id="statTotal">0</div>
                    <small class="text-muted d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-box-arrow-up-right me-1"></i>Inspect Roster</small>
                </div>
            </div>
            <!-- 2. Live Attending -->
            <div class="col">
                <div class="card card-modern kpi-stat-card p-3 text-center border-0 shadow-sm h-100" onclick="openKpiModal('attending')" title="Click to filter students actively answering questions">
                    <span class="kpi-label text-emerald d-flex align-items-center justify-content-center gap-2">
                        <span class="attending-dot"></span> LIVE ATTENDING
                    </span>
                    <div class="kpi-value counter-animate text-emerald" id="statAttending">0</div>
                    <small class="text-emerald d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-activity me-1"></i>Active Q Flow</small>
                </div>
            </div>
            <!-- 3. Submitted -->
            <div class="col">
                <div class="card card-modern kpi-stat-card p-3 text-center border-0 shadow-sm h-100" onclick="openKpiModal('submitted')" title="Click to view submitted candidate completion times and score summaries">
                    <span class="kpi-label text-primary">SUBMITTED</span>
                    <div class="kpi-value counter-animate text-primary" id="statSubmitted">0</div>
                    <small class="text-primary d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-check2-circle me-1"></i>Score Summaries</small>
                </div>
            </div>
            <!-- 4. Disconnected -->
            <div class="col">
                <div class="card card-modern kpi-stat-card p-3 text-center border-0 shadow-sm h-100" onclick="openKpiModal('disconnected')" title="Click to view dropped sessions with instant Resume/Recover action">
                    <span class="kpi-label text-danger">DISCONNECTED</span>
                    <div class="kpi-value counter-animate text-danger" id="statDisconnected">0</div>
                    <small class="text-danger d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-arrow-repeat me-1"></i>Resume & Recover</small>
                </div>
            </div>
            <!-- 5. Blocked / Stopped -->
            <div class="col">
                <div class="card card-modern kpi-stat-card p-3 text-center border-0 shadow-sm h-100" onclick="openKpiModal('blocked')" title="Click to inspect proctoring infractions and timestamps">
                    <span class="kpi-label text-warning">BLOCKED / STOPPED</span>
                    <div class="kpi-value counter-animate text-warning" id="statBlocked">0</div>
                    <small class="text-warning d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-shield-slash me-1"></i>Infraction Logs</small>
                </div>
            </div>
        </div>

        <!-- CONTROL & FILTER BAR -->
        <div class="card card-modern p-3 mb-4 shadow-sm">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h5 class="fw-bold mb-0 me-2">
                        <i class="bi bi-broadcast text-emerald me-1"></i> Active Candidate Telemetry
                    </h5>
                    <span class="text-muted small" id="activeTelemetryCount">Showing 0 Live Candidate Streams</span>
                    <span class="badge bg-emerald bg-opacity-10 text-emerald border border-emerald border-opacity-25 small" id="lastUpdatedBadge"><i class="bi bi-clock-history me-1"></i>Updated: <span id="lastUpdatedTime">Connecting...</span></span>
                </div>
                
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <input type="text" id="searchInput" class="form-control form-control-sm" placeholder="Search candidate..." onkeyup="renderGrid()" style="min-width: 130px; max-width: 190px;">
                    <select id="statusFilter" class="form-select form-select-sm" onchange="renderGrid()" style="min-width: 120px; max-width: 150px;">
                        <option value="All">All Live States</option>
                        <option value="Attending">Attending</option>
                        <option value="Submitted">Submitted</option>
                        <option value="Disconnected">Disconnected</option>
                        <option value="Blocked">Blocked</option>
                    </select>

                    <!-- RESET TELEMETRY ARCHIVE BUTTON -->
                    <a href="teacher_live_monitor.php?reset_telemetry_exam_id=<?php echo $selected_exam_id; ?>" class="btn btn-sm btn-outline-warning fw-bold px-3" onclick="return confirm('RESET TELEMETRY: Archive current live telemetry stream into the searchable Telemetry History table and clear active sessions? Concluded results remain safe.');" title="Archive session data to Telemetry History">
                        <i class="bi bi-arrow-repeat me-1"></i> Reset Telemetry
                    </a>

                    <!-- EMERGENCY CONTROLS -->
                    <?php if ($currentExamObj): ?>
                        <?php if (intval($currentExamObj['is_stopped'] ?? 0) === 1 || strtolower($currentExamObj['status']) === 'stopped'): ?>
                            <a href="teacher_live_monitor.php?resume_exam_id=<?php echo $selected_exam_id; ?>" class="btn btn-sm btn-success fw-bold px-3">
                                <i class="bi bi-play-circle-fill me-1"></i> Resume Exam
                            </a>
                        <?php else: ?>
                            <a href="teacher_live_monitor.php?stop_exam_id=<?php echo $selected_exam_id; ?>" class="btn btn-sm btn-danger fw-bold px-3" onclick="return confirm('EMERGENCY FORCE STOP: Terminate all active student sessions for this assessment immediately?');">
                                <i class="bi bi-octagon-fill me-1"></i> Force Stop
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- CANDIDATE TELEMETRY GRID -->
        <div class="row g-3" id="studentGrid">
            <div class="col-12 text-center text-muted py-5 card card-modern">
                <span class="spinner-border spinner-border-sm me-2 text-emerald"></span> Initializing educator telemetry stream...
            </div>
        </div>

    </div>

    <!-- KPI SUMMARY DEEP-DIVE MODAL -->
    <div class="modal fade" id="kpiModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content card-modern border shadow-lg">
                <div class="modal-header border-bottom py-3">
                    <h5 class="modal-title fw-bold" id="kpiModalTitle">Deep Dive Analytics</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4" id="kpiModalBody">
                    <!-- Populated dynamically -->
                </div>
                <div class="modal-footer border-top py-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- INDIVIDUAL STUDENT TELEMETRY MODAL -->
    <div class="modal fade" id="studentTelemetryModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content card-modern border shadow-lg">
                <div class="modal-header border-bottom py-3">
                    <div class="d-flex align-items-center gap-3">
                        <div class="avatar-circle" style="width: 44px; height: 44px;"><i class="bi bi-person-fill fs-5"></i></div>
                        <div>
                            <h5 class="modal-title fw-bold mb-0" id="stmName">Candidate Name</h5>
                            <small class="text-muted"><span id="stmRegNo">RegNo</span> &bull; <span id="stmClass">Class</span></small>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span id="stmStatus" class="badge bg-secondary fs-6">Status</span>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                </div>

                <div class="modal-body p-4">
                    <!-- WebRTC AI Proctoring Live Snapshot Preview -->
                    <div class="card p-3 mb-3 rounded-3 border bg-body-tertiary">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold text-uppercase small text-muted mb-0"><i class="bi bi-camera-video-fill text-emerald me-1"></i> WebRTC AI Webcam Snapshot</h6>
                            <span class="badge bg-emerald-subtle text-emerald"><i class="bi bi-circle-fill me-1" style="font-size: 0.5rem;"></i> Live Proctor Feed</span>
                        </div>
                        <div class="text-center p-3 rounded-2 bg-dark">
                            <img id="stmWebcamImg" src="" alt="Candidate Webcam Snapshot" class="img-fluid rounded border border-secondary" style="max-height: 200px; display: none;">
                            <div id="stmNoWebcam" class="py-4 text-muted small"><i class="bi bi-camera-video-off fs-3 d-block mb-1"></i>No live webcam snapshot recorded yet for this session.</div>
                            <small class="text-muted d-block mt-1" id="stmWebcamTime" style="font-size: 0.72rem;"></small>
                        </div>
                    </div>

                    <!-- Progress & Time-Bank Metrics -->
                    <div class="card p-3 mb-3 rounded-3 border bg-body-tertiary">
                        <h6 class="fw-bold text-uppercase small text-muted mb-3"><i class="bi bi-speedometer text-emerald me-1"></i> Live Assessment Progress</h6>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <span class="text-muted small d-block">Current Question</span>
                                <strong class="fs-6 text-emerald" id="stmCurrentQ">Q1 (0s)</strong>
                            </div>
                            <div class="col-md-4">
                                <span class="text-muted small d-block">Answers Logged</span>
                                <strong class="fs-6 text-primary" id="stmAnswered">0 qs</strong>
                            </div>
                            <div class="col-md-4">
                                <span class="text-muted small d-block">Unanswered Left</span>
                                <strong class="fs-6 text-warning" id="stmUnanswered">0 qs</strong>
                            </div>
                            <div class="col-md-6">
                                <span class="text-muted small d-block">Dynamic Banked Time</span>
                                <strong class="fs-6 text-info" id="stmBankedTime">0s</strong>
                            </div>
                            <div class="col-md-6">
                                <span class="text-muted small d-block">Submission / Sync Status</span>
                                <strong class="fs-6 text-body" id="stmSubStatus">In-Progress</strong>
                            </div>
                        </div>
                    </div>

                    <!-- Question Timing Breakdown -->
                    <div class="card p-3 mb-3 rounded-3 border bg-body-tertiary">
                        <h6 class="fw-bold text-uppercase small text-muted mb-2"><i class="bi bi-clock-history text-primary me-1"></i> Question-by-Question Timing Breakdown (in seconds)</h6>
                        <div id="stmTimeBreakdown" class="d-flex flex-wrap gap-1"></div>
                    </div>

                    <!-- Question Breakdown & Responses -->
                    <div class="card p-3 mb-3 rounded-3 border bg-body-tertiary" id="stmQuestionsContainer">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold text-uppercase small text-muted mb-0"><i class="bi bi-card-checklist text-emerald me-1"></i> Question Breakdown & Answers</h6>
                            <span id="stmQuestionsSummaryBadge" class="badge bg-secondary-subtle text-secondary">Awaiting Data</span>
                        </div>
                        <div id="stmQuestionsList" style="max-height: 250px; overflow-y: auto;" class="small">
                            <div class="text-muted text-center py-2"><span class="spinner-border spinner-border-sm me-1 text-emerald"></span> Fetching telemetry breakdown...</div>
                        </div>
                    </div>

                    <!-- Proctoring & Malpractice Violations -->
                    <div class="card p-3 mb-3 rounded-3 border bg-body-tertiary">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold text-uppercase small text-muted mb-0"><i class="bi bi-shield-lock text-danger me-1"></i> Proctoring Integrity & Flags</h6>
                            <div class="small">
                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle me-1">Tab Switches: <span id="stmTabSwitches">0</span></span>
                                <span class="badge bg-warning-subtle text-warning border border-warning-subtle">Warnings: <span id="stmWarnings">0</span></span>
                            </div>
                        </div>
                        <div id="stmViolationLogs"></div>
                    </div>

                    <!-- Targeted Proctor Warning Dispatch -->
                    <div class="card p-3 rounded-3 border bg-body-tertiary">
                        <h6 class="fw-bold text-uppercase small text-muted mb-2"><i class="bi bi-megaphone-fill text-warning me-1"></i> Dispatch Direct Proctor Alert</h6>
                        <input type="hidden" id="stmTargetSid">
                        <div class="mb-2">
                            <input type="text" class="form-control form-control-sm" id="stmWarningMsg" placeholder="Enter warning message to display on student screen...">
                        </div>
                        <button type="button" class="btn btn-emerald btn-sm fw-bold px-3" id="stmSendWarningBtn" onclick="dispatchTargetedWarning()">
                            <i class="bi bi-send-fill me-1"></i> Send Proctor Warning
                        </button>
                        <div id="stmWarningFeedback" class="d-none"></div>
                    </div>
                </div>

                <div class="modal-footer border-top py-2 d-flex justify-content-between">
                    <div>
                        <button type="button" class="btn btn-outline-danger btn-sm fw-bold me-1" id="stmRecoverBtn">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Re-authorize / Resume Session
                        </button>
                    </div>
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        const currentExamId = <?php echo $selected_exam_id; ?>;
        let cachedStudents = [];
        let previousStudentStates = {};

        function changeExam(id) {
            window.location.href = 'teacher_live_monitor.php?exam_id=' + id;
        }

        function animateStatUpdate(elementId, newValue) {
            const el = document.getElementById(elementId);
            if (!el) return;
            const oldValue = parseInt(el.textContent) || 0;
            if (oldValue !== newValue) {
                el.textContent = newValue;
                el.classList.add('bump');
                setTimeout(() => el.classList.remove('bump'), 300);
            }
        }

        function fetchLiveData() {
            if (!currentExamId) return;
            fetch('get_live_data.php?exam_id=' + currentExamId + '&_t=' + Date.now())
                .then(res => res.json())
                .then(data => {
                    animateStatUpdate('statTotal', data.stats.total || 0);
                    animateStatUpdate('statAttending', data.stats.attending || 0);
                    animateStatUpdate('statSubmitted', data.stats.submitted || 0);
                    animateStatUpdate('statDisconnected', data.stats.disconnected || 0);
                    animateStatUpdate('statBlocked', (data.stats.blocked || 0) + (data.stats.stopped || 0));

                    cachedStudents = data.students || [];
                    renderGrid();
                    const now = new Date();
                    const timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                    const badge = document.getElementById('lastUpdatedTime');
                    if (badge) badge.textContent = timeStr;
                })
                .catch(err => console.error('Live sync error:', err));
        }

        // Shows which exam set (Set A / Set B ...) a student has; "(pre)" = assigned by the teacher but not started yet
        function setBadge(s) {
            if (!s || !s.format_name) return '';
            const pre = (s.format_source === 'pre-assigned') ? ' (pre)' : '';
            return ' <span class="badge bg-info-subtle text-info border border-info-subtle py-0 px-1" title="Exam set">' + s.format_name + pre + '</span>';
        }

        function renderGrid() {
            const filter = document.getElementById('statusFilter').value;
            const search = document.getElementById('searchInput').value.toLowerCase();
            const grid = document.getElementById('studentGrid');
            grid.innerHTML = '';

            const filtered = cachedStudents.filter(st => {
                const matchesStatus = (filter === 'All' || st.status === filter || (filter === 'Attending' && (st.status === 'Attending' || st.status === 'In-Progress')));
                const matchesSearch = st.name.toLowerCase().includes(search) || st.reg_no.toLowerCase().includes(search);
                return matchesStatus && matchesSearch;
            });

            document.getElementById('activeTelemetryCount').textContent = `Showing ${filtered.length} Live Candidate Streams`;

            if (filtered.length === 0) {
                grid.innerHTML = '<div class="col-12 text-center text-muted py-5 card card-modern">No candidate telemetry records match your filter.</div>';
                return;
            }

            filtered.forEach(st => {
                let badgeClass = 'bg-secondary';
                let cardStateClass = 'attending';
                
                if (st.status === 'Attending' || st.status === 'In-Progress') { 
                    badgeClass = 'bg-emerald'; 
                    cardStateClass = 'attending';
                } else if (st.status === 'Submitted') { 
                    badgeClass = 'bg-primary'; 
                    cardStateClass = 'submitted';
                } else if (st.status === 'Disconnected') { 
                    badgeClass = 'bg-danger'; 
                    cardStateClass = 'disconnected';
                } else if (st.status === 'Blocked' || st.status === 'Force Stopped') { 
                    badgeClass = 'bg-purple text-white'; 
                    cardStateClass = 'blocked';
                }

                // Check state transition
                const prevState = previousStudentStates[st.id];
                const hasChanged = prevState && (prevState.status !== st.status || prevState.current_question !== st.current_question);
                const highlightClass = hasChanged ? ' card-highlight-pulse' : '';
                previousStudentStates[st.id] = { status: st.status, current_question: st.current_question };

                // Status dot
                let statusDotHtml = '';
                if (st.status === 'Attending' || st.status === 'In-Progress') {
                    statusDotHtml = '<span class="attending-dot me-1"></span>';
                }

                // Progress calculation
                let totalQ = (st.answered_count || 0) + (st.unanswered_count || 0) + (st.remaining_questions || 0);
                if (totalQ <= 0) totalQ = 1;
                let progressPct = Math.round(((st.answered_count || 0) / totalQ) * 100);

                let timeLogSummary = '';
                if (st.question_history_json && Object.keys(st.question_history_json).length > 0) {
                    let logItems = Object.values(st.question_history_json).map(h => `Q${h.question_num}:${h.seconds_spent}s`).join(', ');
                    timeLogSummary = `<div class="small text-muted fst-italic text-truncate mt-1" title="${logItems}"><i class="bi bi-clock-history me-1"></i> ${logItems}</div>`;
                }

                const col = document.createElement('div');
                col.className = 'col-md-4 col-lg-3';
                col.innerHTML = `
                    <div class="card card-modern p-3 telemetry-card ${cardStateClass}${highlightClass} h-100" onclick="openStudentTelemetryModal(${st.id})" style="cursor: pointer;" title="Click for complete telemetry for ${st.name}">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <div class="d-flex align-items-center gap-2 overflow-hidden">
                                <div class="avatar-circle flex-shrink-0" style="width:36px; height:36px;"><i class="bi bi-person-fill"></i></div>
                                <div class="overflow-hidden">
                                    <h6 class="fw-bold mb-0 text-truncate">${st.name}</h6>
                                    <small class="text-muted">${st.reg_no} &bull; <span class="badge bg-secondary-subtle text-secondary py-0 px-1">${st.class}</span>${setBadge(st)}</small>
                                </div>
                            </div>
                            <span class="badge ${badgeClass} small ms-1 d-flex align-items-center gap-1">${statusDotHtml}${st.status}</span>
                        </div>
                        
                        <!-- Progress Bar with Shimmer -->
                        <div class="progress progress-shimmer mb-2" style="height: 5px; background-color: var(--table-header);">
                            <div class="progress-bar bg-emerald" role="progressbar" style="width: ${progressPct}%"></div>
                        </div>
                        <div class="text-end small text-muted fw-bold mb-2" style="font-size: 0.7rem;">${st.answered_count || 0}/${totalQ} answered (${progressPct}%)</div>

                        <!-- Telemetry Metrics Breakdown -->
                        <div class="p-2 rounded-3 my-1 border small" style="background-color: var(--table-header); font-size: 0.78rem;">
                            <div class="d-flex justify-content-between mb-1 gap-2">
                                <span class="text-muted flex-shrink-0">Current Q:</span>
                                <strong class="text-emerald text-end text-truncate">Q${st.current_question || 1} (${st.current_question_seconds || 0}s)</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1 gap-2">
                                <span class="text-muted flex-shrink-0">Answered:</span>
                                <strong class="text-end text-truncate">${st.answered_count || 0} qs</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1 gap-2">
                                <span class="text-muted flex-shrink-0">Unanswered:</span>
                                <strong class="text-warning text-end text-truncate">${st.status === 'Submitted' ? ((st.unanswered_count || 0) + ' skipped') : ((st.unanswered_count || 0) + ' / ' + (st.remaining_questions || 0) + ' left')}</strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1 gap-2">
                                <span class="text-muted flex-shrink-0">Proctor Flags:</span>
                                <strong class="${st.tab_switches > 0 ? 'text-danger' : 'text-muted'} text-end text-truncate">${st.tab_switches || 0} tab loss</strong>
                            </div>
                            <div class="d-flex justify-content-between gap-2">
                                <span class="text-muted flex-shrink-0">Submitted:</span>
                                <strong class="text-end text-truncate">${st.submitted_at || 'In-Progress'}</strong>
                            </div>
                        </div>

                        ${timeLogSummary}

                        <!-- WebRTC Camera Preview Thumbnail -->
                        ${st.webcam_snapshot ? `
                            <div class="mt-2 text-center p-1 rounded-2 bg-dark">
                                <img src="${st.webcam_snapshot}" alt="Webcam Snapshot" class="img-fluid rounded" style="max-height: 90px; object-fit: cover;">
                                <div class="text-muted" style="font-size: 0.65rem;"><i class="bi bi-camera-video-fill text-emerald me-1"></i>Live AI Webcam Feed</div>
                            </div>
                        ` : ''}

                        <div class="d-flex justify-content-between align-items-center pt-2 mt-auto border-top">
                            <small class="text-emerald fw-semibold" style="font-size: 0.7rem;"><i class="bi bi-zoom-in me-1"></i>Telemetry Deep-Dive</small>
                            ${st.status === 'Disconnected' ? `<a href="teacher_live_monitor.php?recover_student_id=${st.id}&exam_id=${currentExamId}" class="btn btn-outline-danger btn-sm py-0 px-2 fw-bold" onclick="event.stopPropagation(); return confirm('Resume active session for ${st.name}?');"><i class="bi bi-arrow-repeat"></i> Recover</a>` : ''}
                        </div>
                    </div>
                `;
                grid.appendChild(col);
            });

            // Update live proctoring alert ticker
            let alerts = [];
            cachedStudents.forEach(st => {
                if ((st.tab_switches > 0 || (st.violation_count && st.violation_count > 0)) && (st.status === 'Attending' || st.status === 'In-Progress')) {
                    alerts.push({
                        id: st.id,
                        name: st.name,
                        class: st.class,
                        reg_no: st.reg_no,
                        violations: st.tab_switches || st.violation_count
                    });
                }
            });
            const alertBox = document.getElementById('proctorAlertContainer');
            if (alertBox) {
                if (alerts.length > 0) {
                    const topAlert = alerts[0];
                    alertBox.className = 'alert alert-danger border-0 shadow-sm rounded-3 py-2 px-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2';
                    alertBox.innerHTML = `
                        <div class="d-flex align-items-center gap-2 small">
                            <span class="pulse-dot" style="width: 8px; height: 8px; background: #ef4444; border-radius: 50%;"></span>
                            <span><i class="bi bi-shield-exclamation text-danger me-1"></i><strong>Proctor Violation Detected:</strong> Student <strong>${topAlert.name}</strong> (${topAlert.class} - ${topAlert.reg_no}) triggered fullscreen or tab switch (${topAlert.violations} count)</span>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-danger py-1 px-2.5 fw-bold" onclick="quickSendWarningToStudent(${topAlert.id}, '${topAlert.name}')">
                                <i class="bi bi-megaphone-fill me-1"></i> Warn ${topAlert.name} Now
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2 fw-bold" onclick="document.getElementById('statusFilter').value='Attending'; renderGrid();">Filter Violations</button>
                        </div>
                    `;
                } else {
                    alertBox.className = 'mb-3 d-none';
                    alertBox.innerHTML = '';
                }
            }
        }

        // Poll server every 2.5 seconds
        setInterval(fetchLiveData, 2500);
        fetchLiveData();

        // === 1. KPI SUMMARY MODAL HANDLER ===
        function openKpiModal(category) {
            const modalTitleEl = document.getElementById('kpiModalTitle');
            const modalBodyEl = document.getElementById('kpiModalBody');
            let filteredList = [];
            let titleText = '';

            if (category === 'total') {
                titleText = 'Total Registered Candidates Roster & Timestamps';
                filteredList = cachedStudents;
            } else if (category === 'attending') {
                titleText = 'Live Attending Students Actively Answering Questions';
                filteredList = cachedStudents.filter(s => s.status === 'Attending' || s.status === 'In-Progress');
            } else if (category === 'submitted') {
                titleText = 'Submitted Candidates & Score Summaries';
                filteredList = cachedStudents.filter(s => s.status === 'Submitted');
            } else if (category === 'disconnected') {
                titleText = 'Disconnected Sessions & Actionable Resume/Recovery';
                filteredList = cachedStudents.filter(s => s.status === 'Disconnected');
            } else if (category === 'blocked') {
                titleText = 'Blocked / Stopped Sessions & Malpractice Infractions';
                filteredList = cachedStudents.filter(s => s.status === 'Blocked' || s.status === 'Force Stopped');
            }

            modalTitleEl.innerHTML = `<i class="bi bi-funnel-fill text-emerald me-2"></i>${titleText} <span class="badge bg-secondary ms-2">${filteredList.length}</span>`;

            if (filteredList.length === 0) {
                modalBodyEl.innerHTML = `<div class="text-center py-5 text-muted"><i class="bi bi-inbox fs-2 d-block mb-2"></i>No candidate records found in this category.</div>`;
            } else {
                let rowsHtml = '';
                filteredList.forEach(s => {
                    let actionsHtml = '';
                    if (s.status === 'Disconnected') {
                        actionsHtml = `<a href="teacher_live_monitor.php?recover_student_id=${s.id}&exam_id=${currentExamId}" class="btn btn-sm btn-emerald py-1 px-2.5 fw-bold" onclick="return confirm('Resume and recover active session for ${s.name}?');"><i class="bi bi-arrow-repeat me-1"></i>Resume / Recover</a>`;
                    } else {
                        actionsHtml = `<button type="button" class="btn btn-sm btn-outline-primary py-1 px-2 btn-student-telemetry" data-student-id="${s.id}" data-reg-no="${s.reg_no}"><i class="bi bi-eye me-1"></i>Telemetry</button>`;
                    }

                    // Score summary column
                    let scoreHtml = (s.score !== null && s.score !== undefined) ? `<strong class="text-emerald">${s.score}</strong> / ${s.total_marks || '-'}` : (s.status === 'Submitted' ? '<span class="text-muted">Recorded</span>' : '<span class="text-muted fst-italic">Pending</span>');

                    rowsHtml += `
                        <tr>
                            <td class="fw-bold">${s.reg_no}</td>
                            <td>${s.name}</td>
                            <td><span class="badge bg-secondary-subtle text-secondary">${s.class || 'N/A'}</span>${setBadge(s)}</td>
                            <td><span class="badge ${s.status === 'Attending' ? 'bg-emerald' : (s.status === 'Submitted' ? 'bg-primary' : (s.status === 'Disconnected' ? 'bg-danger' : 'bg-warning text-dark'))}">${s.status}</span></td>
                            <td>${s.current_question_display || 'Q' + (s.current_question || 1)} (${s.current_question_seconds || 0}s)</td>
                            <td>${scoreHtml}</td>
                            <td class="small text-muted">${s.submitted_at !== '-' ? s.submitted_at : (s.attempt_started_at || 'Registered')}</td>
                            <td class="text-end">${actionsHtml}</td>
                        </tr>
                    `;
                });

                modalBodyEl.innerHTML = `
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Register No</th>
                                    <th>Candidate Name</th>
                                    <th>Cohort</th>
                                    <th>Status</th>
                                    <th>Current Question</th>
                                    <th>Score Summary</th>
                                    <th>Timestamp</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${rowsHtml}
                            </tbody>
                        </table>
                    </div>
                `;
            }

            const kpiModal = new bootstrap.Modal(document.getElementById('kpiModal'));
            kpiModal.show();
        }

        // Stacked modal helper: Close summary modal and open student telemetry
        function handleOpenStudentTelemetry(studentId, regNo) {
            const kpiModalEl = document.getElementById('kpiModal') || document.getElementById('submittedCandidatesModal');
            const kpiInst = kpiModalEl ? bootstrap.Modal.getInstance(kpiModalEl) : null;
            if (kpiInst && kpiModalEl.classList.contains('show')) {
                // Bootstrap ignores show() while another modal is still fading out, so wait until it is fully hidden
                kpiModalEl.addEventListener('hidden.bs.modal', function () {
                    openStudentTelemetryModal(studentId, regNo);
                }, { once: true });
                kpiInst.hide();
            } else {
                openStudentTelemetryModal(studentId, regNo);
            }
        }

        // Event delegation for .btn-student-telemetry (jQuery & Native JS)
        if (typeof $ !== 'undefined') {
            $(document).on('click', '.btn-student-telemetry', function(e) {
                e.preventDefault();
                const sid = $(this).attr('data-student-id') || $(this).data('student-id');
                const reg = $(this).attr('data-reg-no') || $(this).data('reg-no');
                handleOpenStudentTelemetry(sid, reg);
            });
        }
        document.addEventListener('click', function(e) {
            const btn = e.target.closest('.btn-student-telemetry');
            if (btn) {
                e.preventDefault();
                const sid = btn.getAttribute('data-student-id');
                const reg = btn.getAttribute('data-reg-no');
                handleOpenStudentTelemetry(sid, reg);
            }
        });

        // === 2. INDIVIDUAL STUDENT TELEMETRY MODAL HANDLER ===
        // Escapes text before it goes into innerHTML (violation reasons are typed by the student's browser)
        function chronosEsc(v) {
            return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
        let telemetryRequestSeq = 0;   // only the newest click may update the modal
        function openStudentTelemetryModal(studentId, regNo) {
            const st = cachedStudents.find(s => s.id == studentId || (regNo && s.reg_no == regNo));
            
            try {
            const __m0 = document.getElementById("studentTelemetryModal") || document.getElementById("studentDeepDiveModal");
            if (__m0) bootstrap.Modal.getOrCreateInstance(__m0).show();
            if (st) {
                document.getElementById('stmName').textContent = st.name;
                document.getElementById('stmRegNo').textContent = st.reg_no;
                document.getElementById('stmClass').textContent = (st.class || '') + (st.course ? ' (' + st.course + ')' : '') + (st.format_name ? ' \u2022 ' + st.format_name : '');
                document.getElementById('stmStatus').textContent = st.status;
                document.getElementById('stmStatus').className = 'badge ' + (st.status === 'Attending' ? 'bg-emerald' : (st.status === 'Submitted' ? 'bg-primary' : (s => s === 'Disconnected' ? 'bg-danger' : 'bg-warning text-dark'))(st.status));

                // Metrics
                const isSubmitted = (st.status === 'Submitted');
                document.getElementById('stmCurrentQ').textContent = isSubmitted ? 'Completed & Submitted' : ('Q' + (st.current_question || 1) + ' (' + (st.current_question_seconds || 0) + 's on current)');
                document.getElementById('stmAnswered').textContent = (st.answered_count || 0) + ' / ' + (st.question_total || 0) + ' answered';
                document.getElementById('stmUnanswered').textContent = isSubmitted ? ((st.unanswered_count || 0) + ' skipped') : ((st.unanswered_count || 0) + ' unanswered \u2022 ' + (st.remaining_questions || 0) + ' left');
                document.getElementById('stmBankedTime').textContent = (st.banked_time_seconds || 0) + 's';
                document.getElementById('stmSubStatus').textContent = isSubmitted ? ('Submitted (' + (st.submitted_at || 'Completed') + ')') : 'In-Progress Active';
                document.getElementById('stmTabSwitches').textContent = st.tab_switches || 0;
                document.getElementById('stmWarnings').textContent = st.warnings || 0;

                // WebRTC Snapshot
                const wImg = document.getElementById('stmWebcamImg');
                const noW = document.getElementById('stmNoWebcam');
                const wTime = document.getElementById('stmWebcamTime');
                if (st.webcam_snapshot) {
                    wImg.src = st.webcam_snapshot;
                    wImg.style.display = 'inline-block';
                    noW.style.display = 'none';
                    wTime.textContent = st.webcam_timestamp ? 'Snapshot Captured: ' + st.webcam_timestamp : 'Real-time Feed Active';
                } else {
                    wImg.style.display = 'none';
                    noW.style.display = 'block';
                    wTime.textContent = '';
                }

                // Question time breakdown
                const qBreakdownContainer = document.getElementById('stmTimeBreakdown');
                if (st.question_history_json && Object.keys(st.question_history_json).length > 0) {
                    let chipsHtml = '';
                    Object.values(st.question_history_json).forEach(item => {
                        chipsHtml += `<span class="badge border bg-body-tertiary text-body p-2 me-1 mb-1">Q${item.question_num}: <strong>${item.seconds_spent}s</strong></span>`;
                    });
                    qBreakdownContainer.innerHTML = chipsHtml;
                } else if (st.time_log && Object.keys(st.time_log).length > 0) {
                    let chipsHtml = '';
                    Object.entries(st.time_log).forEach(([k, v]) => {
                        chipsHtml += `<span class="badge border bg-body-tertiary text-body p-2 me-1 mb-1">${k.toUpperCase()}: <strong>${v}s</strong></span>`;
                    });
                    qBreakdownContainer.innerHTML = chipsHtml;
                } else {
                    qBreakdownContainer.innerHTML = '<span class="text-muted small">No per-question timing logs recorded yet.</span>';
                }

                // Malpractice logs
                const vioContainer = document.getElementById('stmViolationLogs');
                if (st.violation_logs && st.violation_logs.length > 0) {
                    let vHtml = '<ul class="list-group list-group-flush small">';
                    st.violation_logs.forEach(v => {
                        vHtml += `<li class="list-group-item px-0 py-1 d-flex justify-content-between text-danger"><span><i class="bi bi-shield-exclamation me-1"></i>${chronosEsc(v.type || 'Alert')}: ${chronosEsc(v.reason || 'Focus Lost')}</span><span class="text-muted">${chronosEsc(v.timestamp || '')}</span></li>`;
                    });
                    vHtml += '</ul>';
                    vioContainer.innerHTML = vHtml;
                } else {
                    vioContainer.innerHTML = '<span class="text-success small"><i class="bi bi-check-circle me-1"></i>No security malpractice violations registered.</span>';
                }

                // Prep Targeted Warning Form
                document.getElementById('stmTargetSid').value = st.id;
                document.getElementById('stmWarningMsg').value = `Attention ${st.name} (${st.class}): Fullscreen focus loss detected. Please return to your ChronosExam tab immediately.`;

                // Action button
                document.getElementById('stmRecoverBtn').onclick = function() {
                    if (confirm(`Resume & re-authorize active session for ${st.name}?`)) {
                        window.location.href = `teacher_live_monitor.php?recover_student_id=${st.id}&exam_id=${currentExamId}`;
                    }
                };
            }
            } catch (fillErr) { console.error("Telemetry modal fill error:", fillErr); }

            // Question breakdown container reset
            const qListContainer = document.getElementById('stmQuestionsList');
            const qBadge = document.getElementById('stmQuestionsSummaryBadge');
            if (qListContainer) {
                qListContainer.innerHTML = '<div class="text-muted text-center py-3"><span class="spinner-border spinner-border-sm me-2 text-emerald"></span>Fetching question breakdown...</div>';
            }
            if (qBadge) {
                qBadge.textContent = 'Loading...';
                qBadge.className = 'badge bg-secondary-subtle text-secondary';
            }

            const modalEl = document.getElementById('studentTelemetryModal') || document.getElementById('studentDeepDiveModal');
            let modal = bootstrap.Modal.getInstance(modalEl);
            if (!modal) {
                modal = new bootstrap.Modal(modalEl);
            }
            modal.show();

            // Fetch AJAX deep-dive telemetry and question breakdown
            const lookupSid = st ? st.id : (studentId || 0);
            const lookupReg = (st ? st.reg_no : regNo) || '';
            const reqSeq = ++telemetryRequestSeq;
            fetch(`get_student_telemetry.php?exam_id=${currentExamId}&student_id=${encodeURIComponent(lookupSid)}&reg_no=${encodeURIComponent(lookupReg)}`, { cache: 'no-store', credentials: 'same-origin' })
                .then(r => r.text().then(txt => {
                    try { return JSON.parse(txt); }
                    catch (e) { return { status: 'error', message: 'Server returned an unreadable response (HTTP ' + r.status + ').' }; }
                }))
                .then(res => {
                    if (reqSeq !== telemetryRequestSeq) return;   // a newer click replaced this one
                    if (res.status === 'success') {
                        if (!st && res.student) {
                            document.getElementById('stmName').textContent = res.student.name;
                            document.getElementById('stmRegNo').textContent = res.student.reg_no;
                            document.getElementById('stmClass').textContent = (res.student.class || '') + (res.student.course ? ' (' + res.student.course + ')' : '');
                        }
                        try {
                        if (res.telemetry) {
                            const t = res.telemetry;
                            const isSub = !!t.is_submitted;
                            const statusEl = document.getElementById('stmStatus');
                            statusEl.textContent = t.status;
                            statusEl.className = 'badge ' + (t.status === 'Attending' || t.status === 'In-Progress' ? 'bg-emerald' : (t.status === 'Submitted' ? 'bg-primary' : ((t.status === 'Disconnected' || t.status === 'Blocked' || t.status === 'Force Stopped') ? 'bg-danger' : 'bg-warning text-dark')));

                            // Progress (identical layout for In-Progress and Submitted candidates)
                            document.getElementById('stmCurrentQ').textContent = isSub
                                ? 'Completed & Submitted'
                                : ('Q' + (t.current_question || 1) + ' of ' + (t.total_questions || 0) + ' (' + (t.current_question_seconds || 0) + 's on current)');
                            document.getElementById('stmAnswered').textContent = (t.answered_count || 0) + ' / ' + (t.total_questions || 0) + ' answered'
                                + (isSub && t.score !== null ? ' \u2022 Score ' + t.score + '/' + t.total_marks : '');
                            document.getElementById('stmUnanswered').textContent = isSub
                                ? ((t.unanswered_count || 0) + ' skipped')
                                : ((t.unanswered_count || 0) + ' remaining');
                            document.getElementById('stmBankedTime').textContent = (t.banked_time_seconds || 0) + 's';
                            document.getElementById('stmSubStatus').textContent = isSub
                                ? ('Submitted (' + (t.submitted_at || 'Completed') + ')')
                                : ('In-Progress \u2022 last sync ' + (t.last_heartbeat || 'none yet'));
                            document.getElementById('stmTabSwitches').textContent = t.tab_switches || 0;
                            document.getElementById('stmWarnings').textContent = t.warnings || 0;

                            // Per-question time chips
                            const tbEl = document.getElementById('stmTimeBreakdown');
                            if (tbEl) {
                                if (t.time_breakdown && t.time_breakdown.length > 0) {
                                    tbEl.innerHTML = t.time_breakdown.map(item =>
                                        `<span class="badge border bg-body-tertiary text-body p-2 me-1 mb-1">Q${item.question_num}: <strong>${item.seconds_spent}s</strong></span>`
                                    ).join('');
                                } else {
                                    tbEl.innerHTML = '<span class="text-muted small">No per-question timing logs recorded yet.</span>';
                                }
                            }

                            // Malpractice logs
                            const vEl = document.getElementById('stmViolationLogs');
                            if (vEl) {
                                if (t.violation_logs && t.violation_logs.length > 0) {
                                    vEl.innerHTML = '<ul class="list-group list-group-flush small">' + t.violation_logs.map(v =>
                                        `<li class="list-group-item px-0 py-1 d-flex justify-content-between text-danger"><span><i class="bi bi-shield-exclamation me-1"></i>${chronosEsc(v.type || 'Alert')}: ${chronosEsc(v.reason || 'Focus Lost')}${v.question ? ' (Q' + chronosEsc(v.question) + ')' : ''}</span><span class="text-muted">${chronosEsc(v.timestamp || '')}</span></li>`
                                    ).join('') + '</ul>';
                                } else {
                                    vEl.innerHTML = '<span class="text-success small"><i class="bi bi-check-circle me-1"></i>No security malpractice violations registered.</span>';
                                }
                            }

                            // Webcam: use the latest stored snapshot if the grid had none
                            if (t.snapshots && t.snapshots.length > 0 && !(st && st.webcam_snapshot)) {
                                const wImg2 = document.getElementById('stmWebcamImg');
                                wImg2.src = t.snapshots[0].image_data;
                                wImg2.style.display = 'inline-block';
                                document.getElementById('stmNoWebcam').style.display = 'none';
                                document.getElementById('stmWebcamTime').textContent = 'Snapshot Captured: ' + (t.snapshots[0].captured_at || '');
                            }
                        }
                        } catch (panelErr) { console.error('Telemetry panel render error:', panelErr); }

                        // Render Question Breakdown
                        if (qListContainer && res.questions) {
                            if (res.questions.length === 0) {
                                qListContainer.innerHTML = '<div class="text-muted text-center py-3">No question records mapped for this candidate yet.</div>';
                                if (qBadge) qBadge.textContent = '0 Questions';
                            } else {
                                let answeredCount = 0;
                                let correctCount = 0;
                                let rowsHtml = '';
                                res.questions.forEach(q => {
                                    let badgeHtml = '<span class="badge bg-secondary-subtle text-secondary py-1 px-2">Unanswered</span>';
                                    let ansText = '<span class="text-muted">-</span>';
                                    if (!q.answered_option && q.timed_out) {
                                        badgeHtml = '<span class="badge text-white py-1 px-2" style="background:#3b82f6;"><i class="bi bi-alarm me-1"></i>Timed out</span>';
                                    }
                                    if (q.answered_option) {
                                        answeredCount++;
                                        ansText = `<strong>${q.answered_option}</strong>`;
                                        if (q.is_correct === true) {
                                            correctCount++;
                                            badgeHtml = '<span class="badge bg-emerald-subtle text-emerald py-1 px-2"><i class="bi bi-check-circle me-1"></i>Correct</span>';
                                        } else if (q.is_correct === false) {
                                            badgeHtml = '<span class="badge bg-danger-subtle text-danger py-1 px-2"><i class="bi bi-x-circle me-1"></i>Incorrect</span>';
                                        }
                                    }
                                    let timeTxt = q.seconds_spent ? `${q.seconds_spent}s` : '-';
                                    let qSnippet = q.question_text ? chronosEsc(q.question_text.replace(/<[^>]*>/g, '').substring(0, 50)) + '...' : `Question #${q.display_order}`;
                                    rowsHtml += `
                                        <tr>
                                            <td class="fw-bold text-center">${q.display_order}</td>
                                            <td class="text-truncate" style="max-width: 200px;" title="${q.question_text ? chronosEsc(q.question_text) : ''}">${qSnippet}</td>
                                            <td class="text-center">${ansText}</td>
                                            <td class="text-center fw-bold text-muted">${q.correct_option || '-'}</td>
                                            <td class="text-center">${timeTxt}</td>
                                            <td class="text-end">${badgeHtml}</td>
                                        </tr>
                                    `;
                                });

                                if (qBadge) {
                                    qBadge.textContent = `${answeredCount}/${res.questions.length} Answered (${correctCount} Correct)`;
                                    qBadge.className = 'badge bg-primary-subtle text-primary';
                                }

                                qListContainer.innerHTML = `
                                    <table class="table table-sm table-hover align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th class="text-center" style="width: 45px;">#</th>
                                                <th>Question</th>
                                                <th class="text-center">Answer</th>
                                                <th class="text-center">Key</th>
                                                <th class="text-center">Time</th>
                                                <th class="text-end">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>${rowsHtml}</tbody>
                                    </table>
                                `;
                            }
                        }
                    } else {
                        if (qListContainer) {
                            qListContainer.innerHTML = '<div class="text-danger text-center py-2"><small>' + chronosEsc((res && res.message) ? res.message : 'Could not load student details.') + '</small></div>';
                        }
                        if (qBadge) qBadge.textContent = 'Unavailable';
                    }
                })
                .catch(err => {
                    console.error('Student telemetry load failed:', err);
                    if (reqSeq !== telemetryRequestSeq) return;
                    if (qListContainer) {
                        qListContainer.innerHTML = '<div class="text-muted text-center py-2"><small>Could not load full question-level response breakdown. Please close and reopen this candidate.</small></div>';
                    }
                    if (qBadge) qBadge.textContent = 'Unavailable';
                });
        }

        // === 3. SEND TARGETED WARNING AJAX ===
        function dispatchTargetedWarning() {
            const sid = document.getElementById('stmTargetSid').value;
            const msg = document.getElementById('stmWarningMsg').value.trim();
            const btn = document.getElementById('stmSendWarningBtn');
            const feedbackEl = document.getElementById('stmWarningFeedback');

            if (!msg) {
                alert('Please provide a warning notification message.');
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Dispatching...';
            feedbackEl.className = 'd-none';

            const fd = new FormData();
            fd.append('send_proctor_warning', '1');
            fd.append('student_id', sid);
            fd.append('exam_id', currentExamId);
            fd.append('warning_message', msg);

            fetch('teacher_live_monitor.php', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-send-fill me-1"></i> Send Proctor Warning';
                feedbackEl.className = 'alert alert-success border-0 py-2 small mb-0 mt-2';
                feedbackEl.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> ' + (data.message || 'Warning dispatched!');
                fetchLiveData();
            })
            .catch(err => {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-send-fill me-1"></i> Send Proctor Warning';
                feedbackEl.className = 'alert alert-danger border-0 py-2 small mb-0 mt-2';
                feedbackEl.innerHTML = 'Error communicating with proctor gateway.';
            });
        }

        function quickSendWarningToStudent(sid, sname) {
            const customMsg = prompt(`Enter warning message to dispatch immediately to ${sname}:`, `Attention ${sname}: Fullscreen or focus violation detected. Please return to your examination immediately.`);
            if (!customMsg) return;

            const fd = new FormData();
            fd.append('send_proctor_warning', '1');
            fd.append('student_id', sid);
            fd.append('exam_id', currentExamId);
            fd.append('warning_message', customMsg);

            fetch('teacher_live_monitor.php', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                alert(data.message || 'Warning sent to student screen!');
                fetchLiveData();
            })
            .catch(err => {
                alert('Failed to dispatch warning.');
            });
        }

        // Live SVG Clock Hands Sync
        function syncTchClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('tchClockHour');
            const mEl = document.getElementById('tchClockMinute');
            const sEl = document.getElementById('tchClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }
        syncTchClock();
        setInterval(syncTchClock, 1000);
    </script>
</body>
</html>
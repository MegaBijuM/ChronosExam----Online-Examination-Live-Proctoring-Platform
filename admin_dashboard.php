<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';

// Security Check: If not logged in OR not admin, kick back to login
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

// Handle System Settings Toggle: Fullscreen Lockdown
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_fullscreen_lockdown']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['toggle_fullscreen_lockdown'])) {
    $current = intval(getSetting($pdo, 'fullscreen_lockdown', '0'));
    setSetting($pdo, 'fullscreen_lockdown', $current === 1 ? '0' : '1');
    header("Location: admin_dashboard.php");
    exit;
}

// Save result-download permissions (admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_result_settings']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
    setSetting($pdo, 'student_answer_sheet_download', isset($_POST['student_answer_sheet_download']) ? '1' : '0');
    header("Location: admin_dashboard.php?saved=results");
    exit;
}

// Fetch current system settings
$settingFullscreen = isFullscreenLockdownEnabled($pdo);

// Handle toggling student result publication status
if (($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['toggle_result_exam_id']) || isset($_POST['toggle_student_results'])) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || (isset($_GET['toggle_result_exam_id']) || isset($_GET['toggle_student_results']))) {
    $ex_id = intval($_POST['toggle_result_exam_id'] ?? ($_POST['toggle_student_results'] ?? ($_GET['toggle_result_exam_id'] ?? $_GET['toggle_student_results'])));
    $current_state = intval($_POST['current_state'] ?? ($_POST['state'] ?? ($_GET['current_state'] ?? ($_GET['state'] ?? 0))));
    $new_state = ($current_state === 1) ? 0 : 1;

    $toggleStmt = $pdo->prepare("UPDATE exams SET results_published = :state WHERE exam_id = :id");
    $toggleStmt->execute([':state' => $new_state, ':id' => $ex_id]);
    
    header("Location: admin_dashboard.php");
    exit;
}

// Handle toggling teacher result publication status
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_teacher_results']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['toggle_teacher_results'])) {
    $ex_id = intval($_POST['toggle_teacher_results'] ?? $_GET['toggle_teacher_results']);
    $current_state = intval($_POST['state'] ?? ($_GET['state'] ?? 1));
    $new_state = ($current_state === 1) ? 0 : 1;

    try {
        $toggleStmt = $pdo->prepare("UPDATE exams SET teacher_results_published = :state WHERE exam_id = :id");
        $toggleStmt->execute([':state' => $new_state, ':id' => $ex_id]);
    } catch (PDOException $e) {
        $pdo->exec("ALTER TABLE exams ADD COLUMN teacher_results_published TINYINT(1) DEFAULT 1");
        $toggleStmt = $pdo->prepare("UPDATE exams SET teacher_results_published = :state WHERE exam_id = :id");
        $toggleStmt->execute([':state' => $new_state, ':id' => $ex_id]);
    }
    
    header("Location: admin_dashboard.php");
    exit;
}

// Handle updating issue request status (issue_reports is the single source of truth)
if (isset($_GET['resolve_issue_id'])) {
    $issue_id = intval($_GET['resolve_issue_id']);
    try {
        $pdo->prepare("UPDATE issue_reports SET status = 'Resolved' WHERE id = :id")->execute([':id' => $issue_id]);
    } catch (PDOException $e) {}
    header("Location: admin_dashboard.php");
    exit;
}

// Fetch statistics
$studentCountStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'");
$totalStudents = $studentCountStmt->fetchColumn();

$teacherCountStmt = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'teacher'");
$totalTeachers = $teacherCountStmt->fetchColumn();

$examCountStmt = $pdo->query("SELECT COUNT(*) FROM exams WHERE status = 'Published'");
$activeExams = $examCountStmt->fetchColumn();

// Support issues: issue_reports is the single source of truth (the legacy admin_issues mirror is no longer read,
// otherwise tickets deleted in the Support Desk kept re-appearing here).
// Only UNRESOLVED tickets are listed, so resolved or deleted tickets disappear from the bell and this table.
$issue_requests = [];
$pendingIssuesCount = 0;
try {
    $pendingIssuesCount = intval($pdo->query("SELECT COUNT(*) FROM issue_reports WHERE LOWER(status) = 'pending'")->fetchColumn());
    $issuesStmt = $pdo->query("
        SELECT id, full_name, user_identifier, email, user_role, role, issue_type, description, message, status, created_at
        FROM issue_reports
        WHERE LOWER(status) = 'pending'
        ORDER BY id DESC
        LIMIT 25
    ");
    $issue_requests = $issuesStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $issue_requests = [];
    $pendingIssuesCount = 0;
}

// Advanced Statistics Queries
// 1. Active Exam Sessions (Live)
$activeLiveSessions = 0;
try {
    $liveSessionsStmt = $pdo->query("SELECT COUNT(DISTINCT student_id) FROM active_exam_sessions WHERE status IN ('In-Progress', 'Attending')");
    $activeLiveSessions = intval($liveSessionsStmt->fetchColumn());
} catch (PDOException $e) { $activeLiveSessions = 0; }

// 2. Average System Pass Rate
$avgPassRate = 0;
try {
    $totalResults = $pdo->query("SELECT COUNT(*) FROM student_results")->fetchColumn();
    $passResults = $pdo->query("SELECT COUNT(*) FROM student_results r WHERE (r.score / NULLIF(COALESCE(NULLIF(r.total_marks, 0), (SELECT SUM(q.marks) FROM questions q WHERE q.exam_id = r.exam_id), 1), 0)) * 100 >= 40")->fetchColumn();
    if ($totalResults > 0) {
        $avgPassRate = round(($passResults / $totalResults) * 100, 1);
    }
} catch (PDOException $e) { $avgPassRate = 0; }

// 3. Total Completed Exams (unique exam+student submissions)
$totalCompletedExams = 0;
try {
    $completedStmt = $pdo->query("SELECT COUNT(*) FROM student_results");
    $totalCompletedExams = intval($completedStmt->fetchColumn());
} catch (PDOException $e) { $totalCompletedExams = 0; }

// 4. Most Active Course
$mostActiveCourse = 'N/A';
$mostActiveCourseLink = '';
try {
    $courseStmt = $pdo->query("SELECT course, COUNT(*) AS cnt FROM users WHERE role = 'student' AND course IS NOT NULL AND course != '' GROUP BY course ORDER BY cnt DESC, course ASC");
    $courseRows = $courseStmt->fetchAll();
    if ($courseRows) {
        // If several courses share the top count, show all of them
        $topCount = $courseRows[0]['cnt'];
        $topCourses = [];
        foreach ($courseRows as $cr) {
            if ($cr['cnt'] == $topCount) { $topCourses[] = $cr['course']; }
        }
        $mostActiveCourse = implode(' / ', $topCourses);
        $mostActiveCourseLink = $topCourses[0];
    }
} catch (PDOException $e) { $mostActiveCourse = 'N/A'; }

// 5. Post-Exam Feedback & Ratings Analytics (Global Institution-Wide)
$totalFeedbackCount = 0;
$avgFeedbackRating = 0.0;
$recentFeedbackList = [];
try {
    $fbAggStmt = $pdo->query("SELECT COUNT(*) as cnt, COALESCE(ROUND(AVG(rating), 1), 0) as avg_r FROM exam_feedback");
    $fbAgg = $fbAggStmt->fetch();
    if ($fbAgg) {
        $totalFeedbackCount = intval($fbAgg['cnt']);
        $avgFeedbackRating = floatval($fbAgg['avg_r']);
    }
    $fbListStmt = $pdo->query("
        SELECT ef.*, e.title as exam_title, e.exam_code, u.username as student_name
        FROM exam_feedback ef
        JOIN exams e ON ef.exam_id = e.exam_id
        JOIN users u ON ef.student_id = u.user_id
        ORDER BY ef.id DESC LIMIT 4
    ");
    if ($fbListStmt) {
        $recentFeedbackList = $fbListStmt->fetchAll();
    }
} catch (PDOException $e) {
    $totalFeedbackCount = 0;
    $avgFeedbackRating = 0.0;
    $recentFeedbackList = [];
}

$allExamsStmt = $pdo->prepare("
    SELECT e.*, u.username as teacher_name,
           COALESCE((SELECT SUM(q.marks) FROM questions q WHERE q.exam_id = e.exam_id), 0) as total_marks 
    FROM exams e 
    JOIN users u ON e.teacher_id = u.user_id 
    ORDER BY e.exam_id DESC
");
$allExamsStmt->execute();
$all_exams = $allExamsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Control Center - ChronosExam</title>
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
        .sidebar { min-height: calc(100vh - 65px); }
        .hover-card {
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .hover-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.08) !important;
        }
        .metric-card-blue h1 {
            background: linear-gradient(135deg, #3b82f6, #2563eb);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .metric-card-emerald h1 {
            background: linear-gradient(135deg, #10b981, #059669);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .metric-card-purple h1 {
            background: linear-gradient(135deg, #a855f7, #7e22ce);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        /* Advanced Stat Cards */
        .adv-stat-card {
            position: relative;
            overflow: hidden;
            border-radius: 18px !important;
            backdrop-filter: blur(12px) !important;
            -webkit-backdrop-filter: blur(12px) !important;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1) !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
        }
        .adv-stat-card:hover {
            transform: translateY(-5px) !important;
        }
        .adv-stat-card.card-live {
            border-left: 5px solid #60a5fa !important;
            box-shadow: 0 8px 32px rgba(96, 165, 250, 0.18) !important;
        }
        .adv-stat-card.card-live:hover {
            box-shadow: 0 14px 40px rgba(96, 165, 250, 0.35) !important;
        }
        .adv-stat-card.card-pass {
            border-left: 5px solid #10b981 !important;
            box-shadow: 0 8px 32px rgba(16, 185, 129, 0.18) !important;
        }
        .adv-stat-card.card-pass:hover {
            box-shadow: 0 14px 40px rgba(16, 185, 129, 0.35) !important;
        }
        .adv-stat-card.card-total {
            border-left: 5px solid #8b5cf6 !important;
            box-shadow: 0 8px 32px rgba(139, 92, 246, 0.18) !important;
        }
        .adv-stat-card.card-total:hover {
            box-shadow: 0 14px 40px rgba(139, 92, 246, 0.35) !important;
        }
        .adv-stat-card.card-course {
            border-left: 5px solid #f97316 !important;
            box-shadow: 0 8px 32px rgba(249, 115, 22, 0.18) !important;
        }
        .adv-stat-card.card-course:hover {
            box-shadow: 0 14px 40px rgba(249, 115, 22, 0.35) !important;
        }
        .adv-stat-card::before {
            content: '';
            position: absolute;
            top: -40%; right: -20%;
            width: 160px; height: 160px;
            border-radius: 50%;
            background: rgba(255,255,255,0.06);
            pointer-events: none;
        }
        .adv-stat-card .adv-icon {
            width: 52px; height: 52px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            flex-shrink: 0;
        }
        .adv-stat-card .adv-value {
            font-size: 1.8rem;
            font-weight: 800;
            line-height: 1.1;
        }
        .adv-stat-card .adv-label {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            opacity: 0.7;
        }
        .adv-stat-card .adv-sublabel {
            font-size: 0.75rem;
            opacity: 0.55;
        }
        @keyframes advPulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.05); }
        }
        .adv-pulse-live {
            animation: advPulse 2s ease-in-out infinite;
        }
        /* Bell dropdown: readable in every theme */
        .notif-item { border-left: 3px solid #ef4444; background: rgba(239, 68, 68, 0.10) !important; }
        .notif-item:hover { background: rgba(239, 68, 68, 0.18) !important; }
        .notif-title { color: var(--text-main) !important; font-weight: 700; }
        .notif-sub { color: var(--text-muted) !important; }
        .pulse-bell {
            animation: pulseBellAnim 1.6s infinite ease-in-out;
        }
        @keyframes pulseBellAnim {
            0%, 100% { transform: scale(1); filter: drop-shadow(0 0 2px rgba(234, 179, 8, 0.4)); }
            50% { transform: scale(1.18); filter: drop-shadow(0 0 8px rgba(239, 68, 68, 0.9)); }
        }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION BAR -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm sticky-top py-2.5">
        <div class="container-fluid px-4">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="admin_dashboard.php">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:30px; height:30px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="adClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="adClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="adClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <span>Chronos<span class="text-emerald">Exam</span> Admin</span>
            </a>
            
            <div class="d-flex align-items-center gap-3">
                <!-- NOTIFICATION BELL WITH ISSUE BADGE -->
                <div class="dropdown">
                    <a href="#" class="text-decoration-none position-relative p-2 d-flex align-items-center" data-bs-toggle="dropdown" id="adminNotifDropdown" aria-expanded="false" title="Support Issue Reports">
                        <i class="bi bi-bell-fill fs-5 <?php echo ($pendingIssuesCount > 0) ? 'text-warning pulse-bell' : 'text-secondary'; ?>"></i>
                        <?php if ($pendingIssuesCount > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger border border-light" style="font-size: 0.65rem; padding: 0.25em 0.5em;">
                                <?php echo $pendingIssuesCount; ?>
                                <span class="visually-hidden">pending issues</span>
                            </span>
                        <?php endif; ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 mt-2 p-2" style="width: 320px; max-height: 400px; overflow-y: auto;">
                        <li class="d-flex justify-content-between align-items-center px-2 py-1">
                            <h6 class="dropdown-header fw-bold text-dark px-0 mb-0">Support Desk Issues</h6>
                            <a href="admin_support.php" class="text-decoration-none small text-emerald fw-semibold" style="font-size: 0.75rem;">View All</a>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <?php if (count($issue_requests) > 0): ?>
                            <?php foreach (array_slice($issue_requests, 0, 5) as $iss): 
                                $isPending = (strtolower($iss['status'] ?? '') === 'pending');
                            ?>
                                <li class="mb-1">
                                    <a class="dropdown-item notif-item py-2 px-2 rounded-2 small text-wrap d-flex align-items-start gap-2" href="admin_support.php?filter=pending">
                                        <i class="bi bi-exclamation-circle-fill text-danger mt-1 flex-shrink-0"></i>
                                        <div style="min-width: 0;">
                                            <div class="lh-sm notif-title"><?php echo htmlspecialchars($iss['full_name']); ?> (<?php echo htmlspecialchars($iss['issue_type'] ?: 'Issue'); ?>)</div>
                                            <div class="small fw-normal notif-sub mt-0.5 text-truncate" style="font-size: 0.72rem;"><?php echo htmlspecialchars($iss['description'] ?: $iss['message'] ?: ''); ?></div>
                                            <?php if (!empty($iss['created_at'])): ?>
                                                <div class="notif-sub" style="font-size: 0.65rem;"><?php echo date('M d, h:i A', strtotime($iss['created_at'])); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="text-center py-3 text-muted small">
                                <i class="bi bi-inbox d-block text-secondary fs-4 mb-1"></i>
                                No pending support requests
                            </li>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li class="text-center pt-1">
                            <a href="admin_support.php" class="btn btn-sm btn-outline-primary w-100 py-1" style="font-size: 0.75rem;">Open Support Desk Portal</a>
                        </li>
                    </ul>
                </div>

                <!-- 3-WAY THEME SWITCHER DROPDOWN -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li>
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature active" type="button" onclick="setTheme('signature')">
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

                <span class="navbar-text text-white small d-none d-md-block">
                    Welcome, <strong class="text-emerald"><?php echo htmlspecialchars($_SESSION['username']); ?></strong>
                </span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <!-- MAIN DASHBOARD LAYOUT -->
    <div class="container-fluid">
        <div class="row">
            
            <!-- LEFT SIDEBAR -->
            <div class="col-md-2 sidebar py-4">
                <div class="list-group list-group-flush border-0">
                    <a href="admin_dashboard.php" class="list-group-item active mb-1">
                        <i class="bi bi-speedometer2 me-2"></i> Overview
                    </a>
                    <a href="admin_classes.php" class="list-group-item mb-1">
                        <i class="bi bi-mortarboard me-2 text-info"></i> Manage Classes
                    </a>
                    <a href="admin_students.php" class="list-group-item mb-1">
                        <i class="bi bi-people me-2"></i> Manage Students
                    </a>
                    <a href="admin_teachers.php" class="list-group-item mb-1">
                        <i class="bi bi-person-badge me-2"></i> Manage Teachers
                    </a>
                    <a href="admin_live_monitor.php" class="list-group-item mb-1">
                        <i class="bi bi-broadcast me-2 text-danger"></i> Live Monitor & Recovery
                    </a>
                    <a href="admin_analytics.php" class="list-group-item mb-1">
                        <i class="bi bi-graph-up-arrow me-2 text-success"></i> Analytics & Time-Bank
                    </a>
                    <a href="admin_support.php" class="list-group-item mb-1">
                        <i class="bi bi-life-preserver me-2 text-warning"></i> Support Desk <?php if ($pendingIssuesCount > 0): ?><span class="badge bg-danger ms-1"><?php echo $pendingIssuesCount; ?></span><?php endif; ?>
                    </a>
                    <a href="admin_auth_logs.php" class="list-group-item mb-1">
                        <i class="bi bi-shield-lock me-2 text-info"></i> Auth Audit Logs
                    </a>
                    <a href="feedback_ratings.php" class="list-group-item mb-1">
                        <i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings
                    </a>
                    <a href="admin_exams.php" class="list-group-item mb-1">
                        <i class="bi bi-journal-check me-2"></i> View All Exams
                    </a>
                </div>
            </div>

            <!-- RIGHT CONTENT AREA -->
            <div class="col-md-10 p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h2 class="fw-bold mb-1">Institutional Overview & Control Center</h2>
                        <p class="text-muted small mb-0">System performance metrics, user access controls, and candidate score release master switches</p>
                    </div>
                </div>
                
                <div class="row g-4 mb-4">
                    <!-- Stat Card 1: Total Students -->
                    <div class="col-md-4">
                        <div class="card card-modern metric-card-blue h-100 p-4 hover-card" onclick="window.location.href='admin_students.php'" style="cursor: pointer;" title="Click to manage all student profiles">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <h6 class="text-uppercase fw-bold text-muted small">Total Students</h6>
                                    <h1 class="display-5 fw-bold mb-0 mt-2"><?php echo $totalStudents; ?></h1>
                                    <div class="mt-2">
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle small fw-semibold">
                                            <i class="bi bi-people me-1"></i>Manage Directory &rarr;
                                        </span>
                                    </div>
                                </div>
                                <div class="bg-primary text-white p-3 rounded-4 shadow-sm">
                                    <i class="bi bi-mortarboard fs-3"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Stat Card 2: Total Faculty -->
                    <div class="col-md-4">
                        <div class="card card-modern metric-card-emerald h-100 p-4 hover-card" onclick="window.location.href='admin_teachers.php'" style="cursor: pointer;" title="Click to manage teachers & staff">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <h6 class="text-uppercase fw-bold text-muted small">Total Faculty / Teachers</h6>
                                    <h1 class="display-5 fw-bold mb-0 mt-2"><?php echo $totalTeachers; ?></h1>
                                    <div class="mt-2">
                                        <span class="badge bg-success-subtle text-success border border-success-subtle small fw-semibold">
                                            <i class="bi bi-person-gear me-1"></i>Manage Faculty &rarr;
                                        </span>
                                    </div>
                                </div>
                                <div class="bg-emerald text-white p-3 rounded-4 shadow-sm">
                                    <i class="bi bi-person-badge fs-3"></i>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Stat Card 3: Active Exams -->
                    <div class="col-md-4">
                        <div class="card card-modern metric-card-purple h-100 p-4 hover-card" onclick="window.location.href='admin_exams.php'" style="cursor: pointer;" title="Click to view all active & published exams">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <h6 class="text-uppercase fw-bold text-muted small">Active Published Exams</h6>
                                    <h1 class="display-5 fw-bold mb-0 mt-2"><?php echo $activeExams; ?></h1>
                                    <div class="mt-2">
                                        <span class="badge bg-purple-subtle text-purple border border-purple-subtle small fw-semibold" style="color: #a78bfa !important; border-color: rgba(167, 139, 250, 0.3) !important;">
                                            <i class="bi bi-journal-check me-1"></i>View Assessments &rarr;
                                        </span>
                                    </div>
                                </div>
                                <div class="bg-dark text-white p-3 rounded-4 shadow-sm" style="background-color: #8b5cf6 !important;">
                                    <i class="bi bi-journal-check fs-3"></i>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ADVANCED STATISTICS CARDS -->
                <div class="row g-4 mb-4">
                    <!-- Card 4: Active Exam Sessions (Live) -->
                    <div class="col-md-6 col-lg-3">
                        <div class="card adv-stat-card card-live p-4 h-100 border-0 shadow-sm" onclick="window.location.href='admin_live_monitor.php'" style="background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%); color: #fff; cursor: pointer;" title="Click to launch real-time proctoring monitor">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <div>
                                    <div class="adv-label mb-1" style="color: #60a5fa;">Active Exam Sessions</div>
                                    <div class="adv-value adv-pulse-live" style="color: #60a5fa;"><?php echo $activeLiveSessions; ?></div>
                                </div>
                                <div class="adv-icon" style="background: rgba(96, 165, 250, 0.15); color: #60a5fa;">
                                    <i class="bi bi-broadcast"></i>
                                </div>
                            </div>
                            <div class="adv-sublabel mb-2" style="color: #94a3b8;">Students currently taking exams in real-time</div>
                            <span class="badge bg-info-subtle text-info border border-info-subtle small fw-semibold" style="font-size: 0.72rem;">
                                <i class="bi bi-activity me-1"></i>Live Telemetry &rarr;
                            </span>
                        </div>
                    </div>

                    <!-- Card 5: Average System Pass Rate -->
                    <div class="col-md-6 col-lg-3">
                        <div class="card adv-stat-card card-pass p-4 h-100 border-0 shadow-sm" onclick="window.location.href='admin_analytics.php'" style="background: linear-gradient(135deg, #052e16 0%, #065f46 100%); color: #fff; cursor: pointer;" title="Click to view complete institutional analytics">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <div>
                                    <div class="adv-label mb-1" style="color: #34d399;">Avg. System Pass Rate</div>
                                    <div class="adv-value" style="color: #34d399;"><?php echo $avgPassRate; ?>%</div>
                                </div>
                                <div class="adv-icon" style="background: rgba(52, 211, 153, 0.15); color: #34d399;">
                                    <i class="bi bi-graph-up-arrow"></i>
                                </div>
                            </div>
                            <div class="adv-sublabel mb-2" style="color: #86efac;">Based on all graded submissions (&ge;40% pass)</div>
                            <span class="badge bg-success-subtle text-success border border-success-subtle small fw-semibold" style="font-size: 0.72rem;">
                                <i class="bi bi-pie-chart me-1"></i>Analytics Portal &rarr;
                            </span>
                        </div>
                    </div>

                    <!-- Card 6: Total Completed Exams -->
                    <div class="col-md-6 col-lg-3">
                        <div class="card adv-stat-card card-total p-4 h-100 border-0 shadow-sm" onclick="window.location.href='admin_analytics.php'" style="background: linear-gradient(135deg, #1e1b4b 0%, #4338ca 100%); color: #fff; cursor: pointer;" title="Click to inspect all completed submissions">
                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <div>
                                    <div class="adv-label mb-1" style="color: #a78bfa;">Total Completed Exams</div>
                                    <div class="adv-value" style="color: #a78bfa;"><?php echo $totalCompletedExams; ?></div>
                                </div>
                                <div class="adv-icon" style="background: rgba(167, 139, 250, 0.15); color: #a78bfa;">
                                    <i class="bi bi-check2-all"></i>
                                </div>
                            </div>
                            <div class="adv-sublabel mb-2" style="color: #c4b5fd;">All-time student exam submissions</div>
                            <span class="badge border small fw-semibold" style="background: rgba(139, 92, 246, 0.2); color: #c4b5fd; border-color: rgba(139, 92, 246, 0.3) !important; font-size: 0.72rem;">
                                <i class="bi bi-award me-1"></i>Submission Logs &rarr;
                            </span>
                        </div>
                    </div>

                    <!-- Card 7: Most Active Course -->
                    <div class="col-md-6 col-lg-3">
                        <div class="card adv-stat-card card-course p-4 h-100 border-0 shadow-sm" onclick="window.location.href='admin_students.php?course=<?php echo urlencode($mostActiveCourseLink); ?>'" style="background: linear-gradient(135deg, #431407 0%, #c2410c 100%); color: #fff; cursor: pointer; min-width: 0; overflow: hidden;" title="Click to filter students by <?php echo htmlspecialchars($mostActiveCourse); ?>">
                            <div class="d-flex align-items-start justify-content-between mb-3" style="min-width: 0;">
                                <div style="min-width: 0; flex: 1 1 auto; overflow: hidden;" class="pe-2">
                                    <div class="adv-label mb-1" style="color: #fb923c;">Most Active Course</div>
                                    <div class="adv-value" style="color: #fdba74; font-size: 1.25rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; max-width: 100%;" title="<?php echo htmlspecialchars($mostActiveCourse); ?>"><?php echo htmlspecialchars($mostActiveCourse); ?></div>
                                </div>
                                <div class="adv-icon flex-shrink-0" style="background: rgba(251, 146, 60, 0.15); color: #fb923c;">
                                    <i class="bi bi-trophy"></i>
                                </div>
                            </div>
                            <div class="adv-sublabel mb-2" style="color: #fed7aa;">Course with highest student enrollment</div>
                            <span class="badge bg-warning-subtle text-warning border border-warning-subtle small fw-semibold" style="font-size: 0.72rem;">
                                <i class="bi bi-filter-circle me-1"></i>Filter Cohort &rarr;
                            </span>
                        </div>
                    </div>
                </div>

                <!-- SYSTEM SETTINGS CONTROL PANEL -->
                <div class="card card-modern analytics-card p-4 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-gear-wide-connected text-emerald me-2"></i>System Settings Control Panel</h5>
                        <span class="text-muted small">Global examination behavior switches (instant-save)</span>
                    </div>
                    <div class="row g-3">
                        <div class="col-12">
                            <div class="p-4 rounded-4 border h-100 d-flex flex-column justify-content-between" style="background-color: var(--table-header);">
                                <div class="mb-3">
                                    <h6 class="fw-bold mb-1 d-flex align-items-center gap-2">
                                        <i class="bi bi-shield-lock-fill text-primary fs-5"></i> Mandatory Fullscreen Lockdown Browser
                                    </h6>
                                    <p class="text-muted small mb-0">When ON, students are forced into fullscreen lockdown mode during exams. Exiting fullscreen triggers proctoring violations.</p>
                                </div>
                                <a href="admin_dashboard.php?toggle_fullscreen_lockdown=1" class="btn <?php echo $settingFullscreen ? 'btn-emerald' : 'btn-outline-secondary'; ?> fw-bold px-4 py-2 align-self-start">
                                    <?php if ($settingFullscreen): ?>
                                        <i class="bi bi-toggle-on me-1 fs-5"></i> Lockdown: ON
                                    <?php else: ?>
                                        <i class="bi bi-toggle-off me-1 fs-5"></i> Lockdown: OFF
                                    <?php endif; ?>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- RESULT DOWNLOADS SETTINGS -->
                <?php
                    $setStuSheet = (getSetting($pdo, 'student_answer_sheet_download', '0') === '1');
                ?>
                <div class="card card-modern analytics-card p-4 mb-4">
                    <form method="POST" action="admin_dashboard.php">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(chronos_csrf_token()); ?>">
                        <input type="hidden" name="save_result_settings" value="1">

                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <h5 class="fw-bold mb-0"><i class="bi bi-file-earmark-pdf text-emerald me-2"></i>Result Downloads</h5>
                            <span class="text-muted small">Applies to the whole system - click Save to apply</span>
                        </div>

                        <?php if (($_GET['saved'] ?? '') === 'results'): ?>
                            <div class="alert alert-success py-2 small mb-3"><i class="bi bi-check-circle-fill me-1"></i> Settings saved.</div>
                        <?php endif; ?>

                        <div class="row g-3">
                            <div class="col-12">
                                <div class="p-3 rounded-4 border h-100" style="background-color: var(--table-header);">
                                    <div class="form-check form-switch mb-2">
                                        <input class="form-check-input" type="checkbox" role="switch" id="swStudentSheet" name="student_answer_sheet_download" value="1" <?php echo $setStuSheet ? 'checked' : ''; ?>>
                                        <label class="form-check-label fw-bold" for="swStudentSheet">Students can download their Right / Wrong sheet</label>
                                    </div>
                                    <p class="text-muted small mb-0">Shows each question as Correct / Wrong / Not attempted. The correct answers are never shown to students. Needs the exam's results to be published first. Teachers are not affected.</p>
                                </div>
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-emerald fw-bold px-4"><i class="bi bi-save me-1"></i> Save settings</button>
                        </div>
                    </form>
                </div>

                <!-- POST-EXAM FEEDBACK & RATINGS OVERVIEW CARD -->
                <div class="card card-modern analytics-card p-4 mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                        <div>
                            <h5 class="fw-bold mb-1"><i class="bi bi-star-fill text-warning me-2"></i>Institutional Feedback & Star Ratings</h5>
                            <p class="text-muted small mb-0">Overview of candidate post-exam satisfaction ratings and qualitative reviews</p>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-warning-subtle text-dark border border-warning-subtle px-3 py-2 fw-bold">
                                <i class="bi bi-star-fill text-warning me-1"></i> <?php echo $avgFeedbackRating > 0 ? $avgFeedbackRating . ' / 5.0' : 'No ratings yet'; ?>
                            </span>
                            <a href="feedback_ratings.php" class="btn btn-outline-warning btn-sm px-3 fw-bold">
                                View Full Portal (<?php echo $totalFeedbackCount; ?> Reviews) <i class="bi bi-arrow-right ms-1"></i>
                            </a>
                        </div>
                    </div>

                    <?php if ($totalFeedbackCount > 0): ?>
                        <div class="row g-3">
                            <?php foreach ($recentFeedbackList as $fb): 
                                $rVal = intval($fb['rating']);
                                $rColors = ['', '#ef4444', '#f97316', '#f59e0b', '#34d399', '#10b981'];
                            ?>
                                <div class="col-md-6 col-lg-3">
                                    <div class="p-3 rounded-4 border h-100 d-flex flex-column justify-content-between" style="background-color: var(--table-header);">
                                        <div>
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="fw-bold small text-truncate"><?php echo htmlspecialchars($fb['student_name']); ?></span>
                                                <span class="badge px-2 py-0.5 fw-bold" style="background-color: <?php echo $rColors[$rVal]; ?>; color: white; font-size: 0.72rem;">
                                                    <?php echo $rVal; ?>★
                                                </span>
                                            </div>
                                            <div class="small text-muted mb-2 text-truncate"><?php echo htmlspecialchars($fb['exam_title']); ?> (<?php echo htmlspecialchars($fb['exam_code']); ?>)</div>
                                            <div class="text-warning mb-2" style="font-size: 0.8rem; letter-spacing: 1px;">
                                                <?php for ($s = 1; $s <= 5; $s++): ?>
                                                    <i class="bi <?php echo ($s <= $rVal) ? 'bi-star-fill' : 'bi-star text-secondary'; ?>"></i>
                                                <?php endfor; ?>
                                            </div>
                                            <?php if (!empty(trim($fb['comments'] ?? $fb['feedback_text'] ?? ''))): ?>
                                                <p class="small text-muted mb-0 fst-italic text-truncate" title="<?php echo htmlspecialchars($fb['comments'] ?? $fb['feedback_text']); ?>">
                                                    "<?php echo htmlspecialchars($fb['comments'] ?? $fb['feedback_text']); ?>"
                                                </p>
                                            <?php else: ?>
                                                <small class="text-muted fst-italic">No comment text</small>
                                            <?php endif; ?>
                                        </div>
                                        <div class="mt-2 pt-2 border-top border-secondary border-opacity-10 small text-muted" style="font-size: 0.7rem;">
                                            <?php echo date('M d, Y', strtotime($fb['submitted_at'] ?? $fb['created_at'])); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="p-4 rounded-3 border text-center" style="background-color: var(--table-header);">
                            <i class="bi bi-chat-square-text text-muted fs-3 mb-2 d-block"></i>
                            <p class="text-muted small mb-0">No candidate reviews received yet. When students submit exams with feedback enabled, reviews will aggregate here.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- SUBMITTED SUPPORT & ISSUE REQUESTS BOX -->
                <div class="card card-modern analytics-card p-4 mb-4" id="adminIssuesPanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-headset text-warning me-2"></i>Admin Issue Support Requests (Login & Technical)</h5>
                        <span class="badge bg-warning text-dark px-3 py-1.5"><?php echo count($issue_requests); ?> Requests</span>
                    </div>
                    <?php if (count($issue_requests) > 0): ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Sender Name</th>
                                        <th>Identifier / ID</th>
                                        <th>Role</th>
                                        <th>Issue Type</th>
                                        <th>Message Details</th>
                                        <th>Status</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($issue_requests as $iss): 
                                        $i_id   = $iss['id'] ?? $iss['issue_id'] ?? 0;
                                        $name   = $iss['full_name'] ?? 'User';
                                        $ident  = $iss['user_identifier'] ?? $iss['email'] ?? 'N/A';
                                        $role   = $iss['user_role'] ?? $iss['role'] ?? 'student';
                                        $type   = $iss['issue_type'] ?? 'Technical';
                                        $desc   = $iss['message'] ?? $iss['description'] ?? '';
                                        $status = $iss['status'] ?? 'Pending';
                                    ?>
                                        <tr>
                                            <td class="fw-bold"><?php echo htmlspecialchars($name); ?></td>
                                            <td class="fw-bold text-primary"><?php echo htmlspecialchars($ident); ?></td>
                                            <td><span class="badge bg-secondary"><?php echo ucfirst($role); ?></span></td>
                                            <td><span class="badge bg-info text-dark"><?php echo htmlspecialchars($type); ?></span></td>
                                            <td class="small text-muted text-wrap" style="max-width:280px;"><?php echo htmlspecialchars($desc); ?></td>
                                            <td>
                                                <?php if (strtolower($status) === 'resolved'): ?>
                                                    <span class="badge bg-emerald">Resolved</span>
                                                <?php else: ?>
                                                    <span class="badge bg-warning text-dark">Pending</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <?php if (strtolower($status) !== 'resolved'): ?>
                                                    <a href="admin_support.php?filter=pending" class="btn btn-sm btn-outline-success fw-bold">
                                                        <i class="bi bi-check2-circle me-1"></i> Review &amp; Resolve
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-emerald small fw-bold"><i class="bi bi-check-all fs-6"></i> Closed</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-muted small">
                            <i class="bi bi-shield-check text-emerald fs-3 d-block mb-2"></i>
                            No pending support issues reported. All student and faculty requests are resolved.
                        </div>
                    <?php endif; ?>
                </div>

                <!-- DUAL RESULT PUBLICATION MASTER CONTROL CARD -->
                <div class="card card-modern analytics-card p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-toggle-on text-emerald me-2"></i>Master Dual Result Visibility Controls</h5>
                        <span class="text-muted small">Independent switches for Student scorecards and Teacher reporting portals</span>
                    </div>
                    
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Exam Code</th>
                                    <th>Title & Subject</th>
                                    <th>Instructor</th>
                                    <th>Exam Status</th>
                                    <th class="text-end">Student Result Switch</th>
                                    <th class="text-end">Teacher Result Switch</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($all_exams) > 0): ?>
                                    <?php foreach ($all_exams as $ex): 
                                        $stu_pub = intval($ex['results_published'] ?? 0);
                                        $tea_pub = intval($ex['teacher_results_published'] ?? 1);
                                    ?>
                                        <tr>
                                            <td class="fw-bold text-primary"><?php echo htmlspecialchars($ex['exam_code']); ?></td>
                                            <td>
                                                <div class="fw-bold"><?php echo htmlspecialchars($ex['title']); ?></div>
                                                <small class="text-muted"><?php echo htmlspecialchars($ex['subject']); ?></small>
                                            </td>
                                            <td><?php echo htmlspecialchars($ex['teacher_name']); ?></td>
                                            <td>
                                                <?php if (strtolower($ex['status']) === 'published'): ?>
                                                    <span class="badge bg-emerald">Published</span>
                                                <?php elseif (strtolower($ex['status']) === 'stopped'): ?>
                                                    <span class="badge bg-danger">Stopped</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary"><?php echo htmlspecialchars($ex['status']); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <a href="admin_dashboard.php?toggle_student_results=<?php echo $ex['exam_id']; ?>&state=<?php echo $stu_pub; ?>" class="btn btn-sm <?php echo $stu_pub ? 'btn-emerald' : 'btn-outline-secondary'; ?> fw-bold px-3">
                                                    <?php echo $stu_pub ? '<i class="bi bi-eye-fill me-1"></i> Student (ON)' : '<i class="bi bi-eye-slash-fill me-1"></i> Student (OFF)'; ?>
                                                </a>
                                            </td>
                                            <td class="text-end">
                                                <a href="admin_dashboard.php?toggle_teacher_results=<?php echo $ex['exam_id']; ?>&state=<?php echo $tea_pub; ?>" class="btn btn-sm <?php echo $tea_pub ? 'btn-emerald' : 'btn-outline-secondary'; ?> fw-bold px-3">
                                                    <?php echo $tea_pub ? '<i class="bi bi-eye-fill me-1"></i> Teacher (ON)' : '<i class="bi bi-eye-slash-fill me-1"></i> Teacher (OFF)'; ?>
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4">No exams created in the system yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <script>
        // Live SVG Clock Hands Sync
        function syncAdClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('adClockHour');
            const mEl = document.getElementById('adClockMinute');
            const sEl = document.getElementById('adClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncAdClock();
        setInterval(syncAdClock, 1000);
    </script>
</body>
</html>
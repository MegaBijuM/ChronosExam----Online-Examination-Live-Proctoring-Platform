<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];

// Handle Mark Notifications as Read
if (isset($_GET['mark_notifs_read']) || (isset($_POST['action']) && $_POST['action'] === 'mark_notifs_read')) {
    try {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE (user_id = :uid OR (user_id = 0 AND role IN ('teacher', 'all'))) AND role != 'student'")->execute([':uid' => $teacher_id]);
    } catch (PDOException $e) {}

    if ((!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_GET['ajax']) || isset($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['status' => 'success']);
        exit;
    }
    header("Location: teacher_dashboard.php");
    exit;
}

if (isset($_GET['read_notif'])) {
    $notif_id = intval($_GET['read_notif']);
    try {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = :id AND (user_id = :uid OR user_id = 0)")->execute([':id' => $notif_id, ':uid' => $teacher_id]);
    } catch (PDOException $e) {}
    $target_link = !empty($_GET['redirect']) ? $_GET['redirect'] : 'teacher_dashboard.php';
    header("Location: " . $target_link);
    exit;
}

// 1. Total Exams Created by this teacher
$totalExamsStmt = $pdo->prepare("SELECT COUNT(*) FROM exams WHERE teacher_id = :tid AND LOWER(status) != 'archived'");
$totalExamsStmt->execute([':tid' => $teacher_id]);
$totalExams = $totalExamsStmt->fetchColumn();

// 2. Active/Published Exams Count
$activeExamsStmt = $pdo->prepare("SELECT COUNT(*) FROM exams WHERE teacher_id = :tid AND LOWER(status) = 'published'");
$activeExamsStmt->execute([':tid' => $teacher_id]);
$myActiveExams = $activeExamsStmt->fetchColumn();

// 3. Total Questions Banked across all exams by this teacher
$bankedQStmt = $pdo->prepare("
    SELECT COUNT(q.question_id) 
    FROM questions q 
    JOIN exams e ON q.exam_id = e.exam_id 
    WHERE e.teacher_id = :tid
");
$bankedQStmt->execute([':tid' => $teacher_id]);
$totalBankedQuestions = $bankedQStmt->fetchColumn();

// 4. Total Student Submissions & Evaluation Reports
$resultsCountStmt = $pdo->prepare("
    SELECT COUNT(r.result_id) 
    FROM student_results r 
    JOIN exams e ON r.exam_id = e.exam_id 
    WHERE e.teacher_id = :tid
");
$resultsCountStmt->execute([':tid' => $teacher_id]);
$totalSubmissions = $resultsCountStmt->fetchColumn();

// 5. Advanced Overview Metrics for Teacher Dashboard
// Total Students for this active teacher (enrolled in teacher's classes or attended exams)
$totalStudents = 0;
try {
    $stuStmt = $pdo->prepare("
        SELECT COUNT(DISTINCT u.user_id) 
        FROM users u 
        WHERE u.role = 'student' 
          AND (
              u.class_id IN (SELECT DISTINCT class_id FROM exams WHERE teacher_id = :tid AND class_id IS NOT NULL)
              OR u.user_id IN (SELECT DISTINCT student_id FROM student_results sr JOIN exams e ON sr.exam_id = e.exam_id WHERE e.teacher_id = :tid2)
              OR u.user_id IN (SELECT DISTINCT student_id FROM student_attempts sa JOIN exams e ON sa.exam_id = e.exam_id WHERE e.teacher_id = :tid3)
          )
    ");
    $stuStmt->execute([':tid' => $teacher_id, ':tid2' => $teacher_id, ':tid3' => $teacher_id]);
    $totalStudents = intval($stuStmt->fetchColumn());
} catch (PDOException $e) { $totalStudents = 0; }

// Total Faculty
$totalFaculty = 0;
try {
    $totalFaculty = intval($pdo->query("SELECT COUNT(*) FROM users WHERE role = 'teacher'")->fetchColumn());
} catch (PDOException $e) { $totalFaculty = 0; }

// Active Live Sessions for this teacher's exams
$activeLiveSessions = 0;
try {
    $liveSessionsStmt = $pdo->prepare("
        SELECT COUNT(DISTINCT aes.student_id) 
        FROM active_exam_sessions aes 
        JOIN exams e ON aes.exam_id = e.exam_id 
        WHERE e.teacher_id = :tid AND aes.status IN ('In-Progress', 'Attending')
    ");
    $liveSessionsStmt->execute([':tid' => $teacher_id]);
    $activeLiveSessions = intval($liveSessionsStmt->fetchColumn());
} catch (PDOException $e) { $activeLiveSessions = 0; }

// Average Pass Rate for this teacher's exams
$avgPassRate = 0;
try {
    $passStmt = $pdo->prepare("
        SELECT COUNT(*) as total_sub,
               SUM(CASE WHEN (r.score / NULLIF(COALESCE(NULLIF(r.total_marks, 0), (SELECT SUM(q.marks) FROM questions q WHERE q.exam_id = r.exam_id), 1), 0)) * 100 >= 40 THEN 1 ELSE 0 END) as passed_sub
        FROM student_results r 
        JOIN exams e ON r.exam_id = e.exam_id 
        WHERE e.teacher_id = :tid AND COALESCE(e.teacher_results_published, 1) = 1
    ");
    $passStmt->execute([':tid' => $teacher_id]);
    $passRow = $passStmt->fetch();
    if ($passRow && intval($passRow['total_sub']) > 0) {
        $avgPassRate = round((intval($passRow['passed_sub']) / intval($passRow['total_sub'])) * 100, 1);
    }
} catch (PDOException $e) { $avgPassRate = 0; }

// Most Active Course / Subject for this teacher
$mostActiveCourse = 'General';
try {
    $subjStmt = $pdo->prepare("
        SELECT COALESCE(NULLIF(e.class_assigned, ''), NULLIF(e.class, ''), NULLIF(e.subject, 'General')) as cname, COUNT(r.result_id) as cnt 
        FROM exams e 
        LEFT JOIN student_results r ON e.exam_id = r.exam_id 
        WHERE e.teacher_id = :tid AND ((e.class IS NOT NULL AND e.class != '') OR (e.class_assigned IS NOT NULL AND e.class_assigned != '') OR (e.subject IS NOT NULL AND e.subject != ''))
        GROUP BY cname 
        ORDER BY cnt DESC, cname ASC 
        LIMIT 1
    ");
    $subjStmt->execute([':tid' => $teacher_id]);
    $foundSubj = $subjStmt->fetchColumn();
    if ($foundSubj) $mostActiveCourse = $foundSubj;
} catch (PDOException $e) { $mostActiveCourse = 'General'; }

// 6. Recent Drafts & Published Exams for this teacher with attempt tracking
$recentExamsStmt = $pdo->prepare("
    SELECT e.exam_code, e.title as subject_title, e.subject, e.duration, e.status, e.exam_id, e.exam_mode,
        (SELECT COUNT(*) FROM student_attempts sa WHERE sa.exam_id = e.exam_id) as attempt_count,
        (SELECT COUNT(*) FROM active_exam_sessions aes WHERE aes.exam_id = e.exam_id) as active_session_count,
        (SELECT COUNT(*) FROM student_results sr WHERE sr.exam_id = e.exam_id) as result_count
    FROM exams e 
    WHERE e.teacher_id = :tid AND LOWER(e.status) != 'archived'
    ORDER BY e.exam_id DESC 
    LIMIT 5
");
$recentExamsStmt->execute([':tid' => $teacher_id]);
$recent_exams = $recentExamsStmt->fetchAll();

// 7. Post-Exam Feedback & Ratings for this teacher's exams
$teacherFeedbackCount = 0;
$teacherAvgRating = 0.0;
$teacherRecentFeedback = [];
try {
    $tfbStmt = $pdo->prepare("
        SELECT COUNT(ef.id) as cnt, COALESCE(ROUND(AVG(ef.rating), 1), 0) as avg_r
        FROM exam_feedback ef
        JOIN exams e ON ef.exam_id = e.exam_id
        WHERE e.teacher_id = :tid
    ");
    $tfbStmt->execute([':tid' => $teacher_id]);
    $tfbAgg = $tfbStmt->fetch();
    if ($tfbAgg) {
        $teacherFeedbackCount = intval($tfbAgg['cnt']);
        $teacherAvgRating = floatval($tfbAgg['avg_r']);
    }

    $tfbList = $pdo->prepare("
        SELECT ef.*, e.title as exam_title, e.exam_code, u.username as student_name
        FROM exam_feedback ef
        JOIN exams e ON ef.exam_id = e.exam_id
        JOIN users u ON ef.student_id = u.user_id
        WHERE e.teacher_id = :tid
        ORDER BY ef.id DESC LIMIT 4
    ");
    $tfbList->execute([':tid' => $teacher_id]);
    $teacherRecentFeedback = $tfbList->fetchAll();
} catch (PDOException $e) {
    $teacherFeedbackCount = 0;
    $teacherAvgRating = 0.0;
    $teacherRecentFeedback = [];
}

// Fetch In-App Notifications for Teacher (WHERE user_id = :uid based on active session, deduplicated by event)
$teacherNotifications = [];
$unreadNotifCount = 0;
try {
    $notifStmt = $pdo->prepare("
        SELECT id, user_id, role, title, message, link, is_read, created_at 
        FROM notifications 
        WHERE (user_id = :uid OR (user_id = 0 AND role IN ('teacher', 'all'))) 
          AND role != 'student'
        ORDER BY created_at DESC, id DESC 
        LIMIT 25
    ");
    $notifStmt->execute([':uid' => $teacher_id]);
    $rawNotifs = $notifStmt->fetchAll(PDO::FETCH_ASSOC);

    // Group / deduplicate by unique title & message to prevent stuck identical notifications
    $seenKeys = [];
    foreach ($rawNotifs as $n) {
        $key = trim($n['title']) . '|' . trim($n['message']);
        if (!isset($seenKeys[$key])) {
            $seenKeys[$key] = true;
            $teacherNotifications[] = $n;
            if (intval($n['is_read'] ?? 0) === 0) {
                $unreadNotifCount++;
            }
        }
    }
} catch (PDOException $e) {
    $teacherNotifications = [];
}

// Handle Quick Profile Settings Submission
$profileMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['quick_profile_update'])) {
    $upd_user = trim($_POST['username'] ?? '');
    $upd_pass = trim($_POST['password'] ?? '');
    if (!empty($upd_user)) {
        try {
            if (!empty($upd_pass)) {
                $hashed = password_hash($upd_pass, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET username = :u, password = :p, temp_password = NULL WHERE user_id = :id")->execute([':u' => $upd_user, ':p' => $hashed, ':id' => $teacher_id]);
            } else {
                $pdo->prepare("UPDATE users SET username = :u WHERE user_id = :id")->execute([':u' => $upd_user, ':id' => $teacher_id]);
            }
            $_SESSION['username'] = $upd_user;
            $profileMsg = "Profile updated successfully!";
        } catch (PDOException $e) {
            // users.username has a UNIQUE key; a duplicate used to crash the page with a fatal error
            $profileMsg = ($e->getCode() == 23000)
                ? "That username is already taken. Please choose another."
                : "Could not update profile. Please try again.";
        }
    }
}

// Fetch teacher profile username safely
$profStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = :id");
$profStmt->execute([':id' => $teacher_id]);
$t_info = $profStmt->fetch();
$teacher_name = $t_info['username'] ?? $_SESSION['username'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Dashboard - ChronosExam</title>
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
        .wave-svg {
            position: absolute;
            bottom: 0;
            right: 0;
            opacity: 0.22;
            pointer-events: none;
        }
        .header-panel {
            position: relative !important;
            z-index: 1050 !important;
            overflow: visible !important;
        }
        .welcome-banner, .welcome-back-card {
            position: relative !important;
            z-index: 1 !important;
        }
        .dropdown-menu {
            z-index: 1060 !important;
        }
        @media (max-width: 991px) {
            .sidebar { position: relative; width: 100%; min-height: auto; }
            .main-content { margin-left: 0; padding: 20px; }
        }
        /* Uniform Emerald Glow for Metric Summary Cards */
        .card, .card-modern, .dashboard-stat-card {
            box-shadow: 0 8px 32px rgba(16, 185, 129, 0.15) !important;
            transition: transform 0.3s ease, box-shadow 0.3s ease !important;
        }
        .card:hover, .card-modern:hover, .dashboard-stat-card:hover, .hover-lift:hover {
            transform: translateY(-5px) !important;
            box-shadow: 0 14px 40px rgba(16, 185, 129, 0.28) !important;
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
                    <line class="svg-clock-hand-hour" id="tbClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="tbClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="tbClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>
            <div class="list-group list-group-flush mt-3">
                <a href="teacher_dashboard.php" class="list-group-item active"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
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
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT AREA -->
    <div class="main-content">
        
        <!-- Top Header with Search Bar & Theme Switcher -->
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
            <div class="input-group" style="max-width: 380px;">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="text" id="liveSearchInput" class="form-control" placeholder="Search exams by code or title...">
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

                <div class="dropdown">
                    <a href="#" class="text-decoration-none text-muted position-relative p-2" data-bs-toggle="dropdown" id="teacherNotifDropdown" aria-expanded="false" title="Notifications">
                        <i class="bi bi-bell fs-5"></i>
                        <?php if ($unreadNotifCount > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger border border-light" style="font-size: 0.65rem; padding: 0.25em 0.5em;">
                                <?php echo $unreadNotifCount; ?>
                                <span class="visually-hidden">unread notifications</span>
                            </span>
                        <?php endif; ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 mt-2 p-2" style="width: 320px; max-height: 400px; overflow-y: auto;">
                        <li class="d-flex justify-content-between align-items-center px-2 py-1">
                            <h6 class="dropdown-header fw-bold text-dark px-0 mb-0">Notifications</h6>
                            <?php if ($unreadNotifCount > 0): ?>
                                <a href="teacher_dashboard.php?mark_notifs_read=1" onclick="markAllNotificationsRead(event)" class="text-decoration-none small text-emerald fw-semibold" style="font-size: 0.75rem;">Mark all read</a>
                            <?php endif; ?>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <?php if (count($teacherNotifications) > 0): ?>
                            <?php foreach ($teacherNotifications as $notif): 
                                $isUnread = intval($notif['is_read'] ?? 0) === 0;
                                $targetLink = !empty($notif['link']) ? $notif['link'] : 'teacher_dashboard.php';
                                $readLink = "teacher_dashboard.php?read_notif=" . $notif['id'] . "&redirect=" . urlencode($targetLink);
                            ?>
                                <li class="mb-1">
                                    <a class="dropdown-item py-2 px-2 rounded-2 small text-wrap d-flex align-items-start gap-2 <?php echo $isUnread ? 'bg-primary-subtle text-primary fw-semibold' : 'text-muted'; ?>" href="<?php echo htmlspecialchars($readLink); ?>">
                                        <i class="bi <?php echo $isUnread ? 'bi-bell-fill text-primary' : 'bi-bell text-secondary'; ?> mt-1 flex-shrink-0"></i>
                                        <div style="min-width: 0;">
                                            <div class="lh-sm"><?php echo htmlspecialchars($notif['title'] ?: 'System Alert'); ?></div>
                                            <div class="small fw-normal text-muted mt-0.5" style="font-size: 0.72rem;"><?php echo htmlspecialchars($notif['message']); ?></div>
                                            <?php if (!empty($notif['created_at'])): ?>
                                                <div class="text-muted" style="font-size: 0.65rem; opacity: 0.8;"><?php echo date('M d, h:i A', strtotime($notif['created_at'])); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="text-center py-3 text-muted small">
                                <i class="bi bi-bell-slash d-block text-secondary fs-4 mb-1"></i>
                                No notifications yet
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>

                <div class="vr"></div>

                <div class="dropdown">
                    <a href="#" class="d-flex align-items-center text-decoration-none dropdown-toggle text-dark fw-bold" data-bs-toggle="dropdown">
                        <div class="bg-primary text-white rounded-3 d-flex align-items-center justify-content-center me-2 shadow-sm" style="width: 38px; height: 38px;">
                            <span class="fw-bold"><?php echo strtoupper(substr($teacher_name, 0, 2)); ?></span>
                        </div>
                        <div class="text-start d-none d-sm-block">
                            <div class="lh-1"><?php echo htmlspecialchars($teacher_name); ?></div>
                            <small class="text-muted fw-normal">Educator</small>
                        </div>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 mt-2" style="z-index: 1060;">
                        <li><button class="dropdown-item py-2" type="button" data-bs-toggle="modal" data-bs-target="#teacherProfileModal"><i class="bi bi-gear me-2"></i> Profile Settings</button></li>
                        <li><a class="dropdown-item py-2 text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i> Logout</a></li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- Welcome Banner with Dynamic Live Time Fix -->
        <div class="welcome-banner mb-4 shadow-sm p-4 d-flex justify-content-between align-items-center">
            <div style="z-index: 2;">
                <h2 class="fw-bold mb-1">Welcome back, <?php echo htmlspecialchars($teacher_name); ?>!</h2>
                <p class="text-muted mb-0">Manage your exams, create questions, and track student performance in real-time.</p>
            </div>
            <svg class="wave-svg" viewBox="0 0 500 150" preserveAspectRatio="none" height="100" width="300">
                <path d="M0.00,49.98 C150.00,150.00 349.20,-49.98 500.00,49.98 L500.00,150.00 L0.00,150.00 Z" style="stroke: none; fill: var(--accent-emerald);"></path>
            </svg>
            <div class="text-end text-muted small d-none d-lg-block" style="z-index: 2;">
                <div class="fw-bold"><i class="bi bi-calendar-event me-1 text-primary"></i> <?php echo date('D, d M Y'); ?></div>
                <div class="fw-bold text-emerald" id="teacherLiveTime">Loading live time...</div>
            </div>
        </div>

        <?php if (!empty($profileMsg)): ?>
            <?php $profOk = (strpos($profileMsg, 'successfully') !== false); ?>
            <div class="alert alert-<?php echo $profOk ? 'success' : 'danger'; ?> border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center gap-2">
                <i class="bi <?php echo $profOk ? 'bi-check-circle-fill text-success' : 'bi-exclamation-triangle-fill text-danger'; ?> fs-5"></i>
                <span><?php echo htmlspecialchars($profileMsg); ?></span>
            </div>
        <?php endif; ?>

        <!-- PRIMARY OVERVIEW METRIC CARDS (3 CARDS) -->
        <div class="row g-4 mb-4">
            <!-- Card 1: Total Students -->
            <div class="col-md-4">
                <div class="card card-modern metric-card-blue h-100 p-4 hover-lift" onclick="window.location.href='teacher_results.php'" style="cursor: pointer;" title="Click to view candidate performance roster">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-uppercase fw-bold text-muted small mb-1">Total Students</h6>
                            <h1 class="display-5 fw-bold mb-0"><?php echo intval($totalStudents); ?></h1>
                            <div class="mt-2">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle small fw-semibold">
                                    <i class="bi bi-people me-1"></i>Enrolled Students &rarr;
                                </span>
                            </div>
                        </div>
                        <div class="bg-primary text-white p-3 rounded-4 shadow-sm">
                            <i class="bi bi-mortarboard fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 2: Total Faculty -->
            <div class="col-md-4">
                <div class="card card-modern metric-card-emerald h-100 p-4 hover-lift" onclick="openFacultyRosterModal()" style="cursor: pointer;" title="Click to inspect educator network">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-uppercase fw-bold text-muted small mb-1">Total Faculty</h6>
                            <h1 class="display-5 fw-bold mb-0"><?php echo intval($totalFaculty); ?></h1>
                            <div class="mt-2">
                                <span class="badge bg-emerald-subtle text-emerald border border-emerald-subtle small fw-semibold" style="background: rgba(16, 185, 129, 0.2); color: #34d399 !important; border-color: rgba(52, 211, 153, 0.4) !important;">
                                    <i class="bi bi-person-workspace me-1"></i>Department Staff &rarr;
                                </span>
                            </div>
                        </div>
                        <div class="bg-emerald text-white p-3 rounded-4 shadow-sm">
                            <i class="bi bi-person-badge fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card 3: Active Published Exams -->
            <div class="col-md-4">
                <div class="card card-modern metric-card-purple h-100 p-4 hover-lift" onclick="window.location.href='my_exams.php'" style="cursor: pointer;" title="Click to manage active assessments">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="text-uppercase fw-bold text-muted small mb-1">Active Published Exams</h6>
                            <h1 class="display-5 fw-bold mb-0"><?php echo intval($myActiveExams); ?></h1>
                            <div class="mt-2">
                                <span class="badge bg-purple-subtle text-purple border border-purple-subtle small fw-semibold" style="color:#a78bfa!important;">
                                    <i class="bi bi-journal-check me-1"></i>Manage Exams &rarr;
                                </span>
                            </div>
                        </div>
                        <div class="bg-dark text-white p-3 rounded-4 shadow-sm" style="background:#8b5cf6!important;">
                            <i class="bi bi-journal-check fs-3"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- SECONDARY TELEMETRY & SYSTEM ANALYTICS CARDS (4 CARDS) -->
        <div class="row g-4 mb-4">
            <!-- Card 4: Active Exam Sessions (Live) -->
            <div class="col-md-6 col-lg-3">
                <div class="card card-modern tele-blue p-4 h-100 border-0 shadow-sm hover-lift" onclick="window.location.href='teacher_live_monitor.php'"  style="cursor: pointer;" title="Click to open Live Proctoring Monitor">
                    <div class="d-flex align-items-start justify-content-between mb-3">
                        <div>
                            <div class="small fw-bold text-uppercase mb-1" style="color: #60a5fa; font-size: 0.68rem; letter-spacing: 0.8px;">Active Exam Sessions</div>
                            <div class="display-6 fw-bold" style="color: #60a5fa;"><?php echo $activeLiveSessions; ?></div>
                        </div>
                        <div class="p-2.5 rounded-3" style="background: rgba(96, 165, 250, 0.15); color: #60a5fa; font-size: 1.3rem;">
                            <i class="bi bi-broadcast"></i>
                        </div>
                    </div>
                    <div class="small mb-2" style="color: #94a3b8; font-size: 0.75rem;">Live attendees currently taking your exams</div>
                    <span class="badge bg-info-subtle text-info border border-info-subtle small fw-semibold align-self-start" style="font-size: 0.72rem;">
                        <i class="bi bi-activity me-1"></i>Live Monitor &rarr;
                    </span>
                </div>
            </div>

            <!-- Card 5: Avg System Pass Rate -->
            <div class="col-md-6 col-lg-3">
                <div class="card card-modern tele-green p-4 h-100 border-0 shadow-sm hover-lift" onclick="window.location.href='teacher_results.php'"  style="cursor: pointer;" title="Click to view candidate score reports">
                    <div class="d-flex align-items-start justify-content-between mb-3">
                        <div>
                            <div class="small fw-bold text-uppercase mb-1" style="color: #34d399; font-size: 0.68rem; letter-spacing: 0.8px;">Avg Pass Rate</div>
                            <div class="display-6 fw-bold" style="color: #34d399;"><?php echo $avgPassRate; ?>%</div>
                        </div>
                        <div class="p-2.5 rounded-3" style="background: rgba(52, 211, 153, 0.15); color: #34d399; font-size: 1.3rem;">
                            <i class="bi bi-graph-up-arrow"></i>
                        </div>
                    </div>
                    <div class="small mb-2" style="color: #86efac; font-size: 0.75rem;">Evaluation pass rate (&ge;40% pass benchmark)</div>
                    <span class="badge bg-success-subtle text-success border border-success-subtle small fw-semibold align-self-start" style="font-size: 0.72rem;">
                        <i class="bi bi-pie-chart me-1"></i>Results Portal &rarr;
                    </span>
                </div>
            </div>

            <!-- Card 6: Total Completed Exams -->
            <div class="col-md-6 col-lg-3">
                <div class="card card-modern tele-violet p-4 h-100 border-0 shadow-sm hover-lift" onclick="window.location.href='teacher_results.php'"  style="cursor: pointer;" title="Click to inspect all completed submissions">
                    <div class="d-flex align-items-start justify-content-between mb-3">
                        <div>
                            <div class="small fw-bold text-uppercase mb-1" style="color: #a78bfa; font-size: 0.68rem; letter-spacing: 0.8px;">Total Completed Exams</div>
                            <div class="display-6 fw-bold" style="color: #a78bfa;"><?php echo intval($totalSubmissions); ?></div>
                        </div>
                        <div class="p-2.5 rounded-3" style="background: rgba(167, 139, 250, 0.15); color: #a78bfa; font-size: 1.3rem;">
                            <i class="bi bi-check2-all"></i>
                        </div>
                    </div>
                    <div class="small mb-2" style="color: #c4b5fd; font-size: 0.75rem;">All graded candidate submissions recorded</div>
                    <span class="badge border small fw-semibold align-self-start" style="background: rgba(139, 92, 246, 0.2); color: #c4b5fd; border-color: rgba(139, 92, 246, 0.3) !important; font-size: 0.72rem;">
                        <i class="bi bi-award me-1"></i>Submission Records &rarr;
                    </span>
                </div>
            </div>

            <!-- Card 7: Most Active Course / Subject -->
            <div class="col-md-6 col-lg-3">
                <div class="card card-modern tele-orange p-4 h-100 border-0 shadow-sm hover-lift" onclick="window.location.href='my_exams.php'"  style="cursor: pointer; min-width: 0; overflow: hidden;" title="Click to view assessments for this course">
                    <div class="d-flex align-items-start justify-content-between mb-3" style="min-width: 0;">
                        <div style="min-width: 0; flex: 1 1 auto; overflow: hidden;" class="pe-2">
                            <div class="small fw-bold text-uppercase mb-1" style="color: #fb923c; font-size: 0.68rem; letter-spacing: 0.8px;">Most Active Course</div>
                            <div class="fw-bold" style="color: #fdba74; font-size: 1.22rem; line-height: 1.25; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; max-width: 100%;" title="<?php echo htmlspecialchars($mostActiveCourse); ?>"><?php echo htmlspecialchars($mostActiveCourse); ?></div>
                        </div>
                        <div class="p-2.5 rounded-3 flex-shrink-0" style="background: rgba(251, 146, 60, 0.15); color: #fb923c; font-size: 1.3rem;">
                            <i class="bi bi-trophy"></i>
                        </div>
                    </div>
                    <div class="small mb-2 text-truncate" style="color: #fed7aa; font-size: 0.75rem;">Top enrolled subject / cohort group</div>
                    <span class="badge bg-warning-subtle text-warning border border-warning-subtle small fw-semibold align-self-start" style="font-size: 0.72rem;">
                        <i class="bi bi-filter-circle me-1"></i>Subject Catalog &rarr;
                    </span>
                </div>
            </div>
        </div>
        
        <!-- Recent Exams Table -->
        <div class="card card-modern p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0"><i class="bi bi-journal-bookmark-fill me-2 text-primary"></i>Recent Drafts & Published Exams</h5>
                <a href="my_exams.php" class="btn btn-outline-primary btn-sm px-3 fw-bold">View All <i class="bi bi-arrow-right ms-1"></i></a>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="examsTable">
                    <thead>
                        <tr>
                            <th class="py-3">Exam Code</th>
                            <th class="py-3">Subject / Title</th>
                            <th class="py-3">Duration</th>
                            <th class="py-3">Status</th>
                            <th class="py-3 text-end">Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($recent_exams) > 0): ?>
                            <?php foreach ($recent_exams as $rex): 
                                $rStarted = intval($rex['attempt_count'] ?? 0) + intval($rex['active_session_count'] ?? 0) + intval($rex['result_count'] ?? 0);
                                $rIsLocked = ($rStarted > 0);
                            ?>
                                <tr>
                                    <td class="fw-bold text-primary exam-code"><?php echo htmlspecialchars($rex['exam_code']); ?></td>
                                    <td class="exam-title">
                                        <div class="fw-bold">
                                            <span><?php echo htmlspecialchars($rex['subject_title']); ?></span>
                                        </div>
                                        <small class="text-muted"><?php echo htmlspecialchars($rex['subject'] ?? 'Computer Applications'); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($rex['duration']); ?> mins</td>
                                    <td>
                                        <?php if (strtolower($rex['status']) === 'published'): ?>
                                            <span class="badge bg-emerald">Published</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Draft</span>
                                        <?php endif; ?>
                                        <?php if ($rIsLocked): ?>
                                            <span class="badge bg-warning text-dark ms-1" title="Locked: <?php echo $rStarted; ?> student attempts/sessions recorded">
                                                <i class="bi bi-lock-fill"></i> Locked
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex align-items-center gap-1">
                                            <?php if ($rIsLocked): ?>
                                                <button type="button" class="btn btn-sm btn-outline-secondary px-2 py-1 disabled" disabled title="Locked: Student attempts exist">
                                                    <i class="bi bi-lock-fill text-warning"></i>
                                                </button>
                                            <?php else: ?>
                                                <a href="edit_exam.php?id=<?php echo $rex['exam_id']; ?>" class="btn btn-sm btn-outline-primary px-2 py-1" title="Edit Assessment">
                                                    <i class="bi bi-pencil-fill"></i>
                                                </a>
                                            <?php endif; ?>
                                            <a href="add_questions.php?exam_id=<?php echo $rex['exam_id']; ?>" class="btn btn-sm btn-outline-emerald px-2 py-1" title="Manage Question Bank">
                                                <i class="bi bi-patch-plus"></i>
                                            </a>
                                            <a href="my_exams.php" class="btn btn-sm btn-outline-secondary px-2 py-1 fw-semibold" title="View in Catalog">Catalog</a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No exams found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- FEEDBACK & RATINGS PREVIEW MODULE -->
        <div class="card card-modern p-4 mt-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h5 class="fw-bold mb-1"><i class="bi bi-star-fill text-warning me-2"></i>Candidate Feedback & Ratings</h5>
                    <p class="text-muted small mb-0">Student reviews and ratings submitted after completing your assessments</p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-warning-subtle text-dark border border-warning-subtle px-3 py-2 fw-bold">
                        <i class="bi bi-star-fill text-warning me-1"></i> <?php echo $teacherAvgRating > 0 ? $teacherAvgRating . ' / 5.0' : 'No ratings yet'; ?>
                    </span>
                    <a href="feedback_ratings.php" class="btn btn-outline-warning btn-sm px-3 fw-bold">
                        View All (<?php echo $teacherFeedbackCount; ?>) <i class="bi bi-arrow-right ms-1"></i>
                    </a>
                </div>
            </div>

            <?php if ($teacherFeedbackCount > 0): ?>
                <div class="row g-3">
                    <?php foreach ($teacherRecentFeedback as $tfb): 
                        $rate = intval($tfb['rating']);
                        $rateColor = ['', '#ef4444', '#f97316', '#f59e0b', '#34d399', '#10b981'];
                    ?>
                        <div class="col-md-6 col-lg-3">
                            <div class="p-3 rounded-4 border h-100 d-flex flex-column justify-content-between" style="background-color: var(--table-header);">
                                <div>
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-bold small text-truncate"><?php echo htmlspecialchars($tfb['student_name']); ?></span>
                                        <span class="badge px-2 py-0.5 fw-bold" style="background-color: <?php echo $rateColor[$rate]; ?>; color: white; font-size: 0.72rem;">
                                            <?php echo $rate; ?>★
                                        </span>
                                    </div>
                                    <div class="small text-muted mb-2 text-truncate"><?php echo htmlspecialchars($tfb['exam_title']); ?></div>
                                    <div class="text-warning mb-2" style="font-size: 0.8rem; letter-spacing: 1px;">
                                        <?php for ($s = 1; $s <= 5; $s++): ?>
                                            <i class="bi <?php echo ($s <= $rate) ? 'bi-star-fill' : 'bi-star text-secondary'; ?>"></i>
                                        <?php endfor; ?>
                                    </div>
                                    <?php if (!empty(trim($tfb['comments'] ?? $tfb['feedback_text'] ?? ''))): ?>
                                        <p class="small text-muted mb-0 fst-italic text-truncate" title="<?php echo htmlspecialchars($tfb['comments'] ?? $tfb['feedback_text']); ?>">
                                            "<?php echo htmlspecialchars($tfb['comments'] ?? $tfb['feedback_text']); ?>"
                                        </p>
                                    <?php else: ?>
                                        <small class="text-muted fst-italic">No comment text</small>
                                    <?php endif; ?>
                                </div>
                                <div class="mt-2 pt-2 border-top border-secondary border-opacity-10 small text-muted" style="font-size: 0.7rem;">
                                    <?php echo date('M d, Y', strtotime($tfb['submitted_at'] ?? $tfb['created_at'])); ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="p-4 rounded-3 border text-center" style="background-color: var(--table-header);">
                    <i class="bi bi-chat-square-text text-muted fs-3 mb-2 d-block"></i>
                    <p class="text-muted small mb-0">No student feedback recorded for your exams yet. Feedback prompts appear automatically upon student submissions.</p>
                </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- Live search filter script & Live clock -->
    <script>
        function updateTeacherLiveClock() {
            const now = new Date();
            const timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            const clockEl = document.getElementById('teacherLiveTime');
            if (clockEl) clockEl.textContent = timeStr;
        }
        updateTeacherLiveClock();
        setInterval(updateTeacherLiveClock, 1000);

        document.getElementById('liveSearchInput').addEventListener('keyup', function() {
            let filter = this.value.toLowerCase();
            let rows = document.querySelectorAll('#examsTable tbody tr');
            rows.forEach(row => {
                let code = row.querySelector('.exam-code')?.textContent.toLowerCase() || '';
                let title = row.querySelector('.exam-title')?.textContent.toLowerCase() || '';
                if (code.includes(filter) || title.includes(filter)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        // Live SVG Clock Hands Sync
        function syncTbClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('tbClockHour');
            const mEl = document.getElementById('tbClockMinute');
            const sEl = document.getElementById('tbClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncTbClock();
        setInterval(syncTbClock, 1000);

        function openFacultyRosterModal() {
            const el = document.getElementById('facultyRosterModal');
            if (!el) return;
            const m = bootstrap.Modal.getOrCreateInstance(el);
            m.show();
        }

        document.addEventListener('DOMContentLoaded', function() {
            const rosterModalEl = document.getElementById('facultyRosterModal');
            if (rosterModalEl) {
                const mInstance = bootstrap.Modal.getOrCreateInstance(rosterModalEl);
                const closeBtns = rosterModalEl.querySelectorAll('.btn-close, [data-bs-dismiss="modal"]');
                closeBtns.forEach(btn => {
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        mInstance.hide();
                    });
                });
            }
        });
    </script>

    <!-- TEACHER PROFILE SETTINGS MODAL (z-index comes from chronos-theme.css: modal 1090 > backdrop 1085) -->
    <div class="modal fade" id="teacherProfileModal" tabindex="-1" aria-labelledby="teacherProfileModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border shadow-lg" style="border-radius: 18px;">
                <div class="modal-header border-bottom py-3 px-4">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2" id="teacherProfileModalLabel">
                        <i class="bi bi-person-lines-fill text-emerald"></i> Educator Profile Settings
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="teacher_dashboard.php" method="POST">
                    <input type="hidden" name="quick_profile_update" value="1">
                    <div class="modal-body p-4">
                        <div class="text-center mb-3">
                            <div class="bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center fs-2 fw-bold shadow-sm" style="width: 72px; height: 72px;">
                                <?php echo strtoupper(substr($teacher_name, 0, 2)); ?>
                            </div>
                            <div class="small text-muted mt-2">Active Faculty Account</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Username / Staff ID</label>
                            <input type="text" class="form-control" name="username" value="<?php echo htmlspecialchars($teacher_name); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">New Password (leave blank to keep unchanged)</label>
                            <input type="password" class="form-control" name="password" placeholder="••••••••">
                            <small class="text-muted">Enter a new password only if resetting.</small>
                        </div>
                    </div>
                    <div class="modal-footer border-top px-4 pb-4 pt-3 d-flex justify-content-between">
                        <a href="teacher_profile.php" class="btn btn-outline-secondary btn-sm fw-bold">Full Profile Page</a>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm fw-bold" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-emerald btn-sm px-3 fw-bold">Save Changes</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- FACULTY ROSTER MODAL -->
    <div class="modal fade" id="facultyRosterModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content border shadow-lg" style="border-radius: 18px; background-color: var(--card-bg, #ffffff);">
                <div class="modal-header border-bottom py-3 px-4">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-person-workspace text-emerald"></i> Department Faculty Directory
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close" id="closeFacultyModalX"></button>
                </div>
                <div class="modal-body p-4">
                    <?php 
                        $allFaculty = [];
                        try {
                            $fStmt = $pdo->query("SELECT user_id, username, email, phone, status FROM users WHERE role = 'teacher' ORDER BY username ASC");
                            $allFaculty = $fStmt->fetchAll();
                        } catch (PDOException $e) {}
                    ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Staff ID / Educator</th>
                                    <th>Contact Email</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($allFaculty) > 0): ?>
                                    <?php foreach ($allFaculty as $f): ?>
                                        <tr>
                                            <td class="fw-bold"><?php echo htmlspecialchars($f['username']); ?></td>
                                            <td><?php echo htmlspecialchars($f['email'] ?? 'Not provided'); ?></td>
                                            <td><span class="badge bg-emerald text-white fw-semibold px-2.5 py-1"><?php echo ucfirst($f['status'] ?? 'active'); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" class="text-center text-muted py-4">No other faculty registered.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer border-top px-4 py-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        function markAllNotificationsRead(e) {
            e.preventDefault();
            fetch('teacher_dashboard.php?mark_notifs_read=1&ajax=1', {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            }).then(() => {
                window.location.reload();
            }).catch(() => {
                window.location.href = 'teacher_dashboard.php?mark_notifs_read=1';
            });
        }
    </script>
<script src="assets/js/live-notify.js"></script>
</body>
</html>
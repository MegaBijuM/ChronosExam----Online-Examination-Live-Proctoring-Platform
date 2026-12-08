<?php
session_start();
require_once 'includes/db.php';

// Verify Admin authentication
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

// Helper to auto-generate class code
function generateClassCode($name) {
    $raw = trim($name);
    if (empty($raw)) return 'CLS' . rand(100, 999);
    $romanMap = [
        'VIII' => '8', 'VII' => '7', 'VI' => '6', 'IV' => '4', 'V' => '5',
        'III' => '3', 'II' => '2', 'I' => '1',
        '1ST' => '1', '2ND' => '2', '3RD' => '3', '4TH' => '4'
    ];
    $tokens = preg_split('/[\s\-_]+/', strtoupper($raw));
    $year = '';
    $dept = '';
    $section = '';
    foreach ($tokens as $token) {
        if (isset($romanMap[$token])) {
            $year = $romanMap[$token];
        } elseif (preg_match('/^([1-8])(ST|ND|RD|TH)?$/', $token, $m)) {
            $year = $m[1];
        } elseif (preg_match('/^[A-Z]{2,6}$/', $token) && empty($dept)) {
            $dept = $token;
        } elseif (preg_match('/^[A-Z]$/', $token)) {
            $section = $token;
        }
    }
    if (!empty($dept)) {
        $code = $dept . $year . $section;
    } else {
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($raw));
    }
    return substr($code, 0, 20) ?: ('CLS' . rand(100, 999));
}

// 1. Handle Add Class
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_class'])) {
    $class_name = trim($_POST['class_name'] ?? '');
    $class_code = strtoupper(trim($_POST['class_code'] ?? ''));

    if (empty($class_code) && !empty($class_name)) {
        $class_code = generateClassCode($class_name);
    }

    if (empty($class_name) || empty($class_code)) {
        $message = "Please provide both Class Name and Class Code.";
        $statusClass = "alert-danger";
    } else {
        // Check uniqueness
        $chk = $pdo->prepare("SELECT class_id, class_name, class_code FROM classes WHERE class_name = :name OR class_code = :code LIMIT 1");
        $chk->execute([':name' => $class_name, ':code' => $class_code]);
        $existing = $chk->fetch();

        if ($existing) {
            if (strcasecmp($existing['class_name'], $class_name) === 0) {
                $message = "A class with the name <strong>" . htmlspecialchars($class_name) . "</strong> already exists.";
            } else {
                $message = "The class code <strong>" . htmlspecialchars($class_code) . "</strong> is already taken by '" . htmlspecialchars($existing['class_name']) . "'.";
            }
            $statusClass = "alert-danger";
        } else {
            try {
                $ins = $pdo->prepare("INSERT INTO classes (class_name, class_code) VALUES (:name, :code)");
                $ins->execute([':name' => $class_name, ':code' => $class_code]);
                $message = "Class <strong>" . htmlspecialchars($class_name) . " (" . htmlspecialchars($class_code) . ")</strong> created successfully!";
                $statusClass = "alert-success";
            } catch (PDOException $e) {
                $message = "Database Error: " . htmlspecialchars($e->getMessage());
                $statusClass = "alert-danger";
            }
        }
    }
}

// 2. Handle Edit Class
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_class'])) {
    $edit_id = intval($_POST['edit_class_id'] ?? 0);
    $edit_name = trim($_POST['edit_class_name'] ?? '');
    $edit_code = strtoupper(trim($_POST['edit_class_code'] ?? ''));

    if ($edit_id <= 0 || empty($edit_name) || empty($edit_code)) {
        $message = "Invalid class parameters for editing.";
        $statusClass = "alert-danger";
    } else {
        $chk = $pdo->prepare("SELECT class_id, class_name, class_code FROM classes WHERE (class_name = :name OR class_code = :code) AND class_id != :id LIMIT 1");
        $chk->execute([':name' => $edit_name, ':code' => $edit_code, ':id' => $edit_id]);
        $existing = $chk->fetch();

        if ($existing) {
            $message = "Conflict: Another class already uses this name or code.";
            $statusClass = "alert-danger";
        } else {
            try {
                $upd = $pdo->prepare("UPDATE classes SET class_name = :name, class_code = :code WHERE class_id = :id");
                $upd->execute([':name' => $edit_name, ':code' => $edit_code, ':id' => $edit_id]);
                $message = "Class updated to <strong>" . htmlspecialchars($edit_name) . " (" . htmlspecialchars($edit_code) . ")</strong> successfully!";
                $statusClass = "alert-success";
            } catch (PDOException $e) {
                $message = "Database Error: " . htmlspecialchars($e->getMessage());
                $statusClass = "alert-danger";
            }
        }
    }
}

// 3. Handle Delete Class (POST + CSRF, Supports AJAX JSON and regular form params)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['delete_class_id']) || (isset($_POST['action']) && $_POST['action'] === 'delete_class'))) {
    $del_id = intval($_POST['delete_class_id'] ?? ($_POST['class_id'] ?? 0));
    $is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']);

    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Security token invalid or expired.']);
            exit;
        }
        $message = "Invalid security token. Deletion aborted.";
        $statusClass = "alert-danger";
    } elseif ($del_id > 0) {
        try {
            $pdo->beginTransaction();
            // Prevent foreign key crashes: unbind students and exams first
            $updUsers = $pdo->prepare("UPDATE users SET class_id = NULL WHERE class_id = ?");
            $updUsers->execute([$del_id]);

            $updExams = $pdo->prepare("UPDATE exams SET class_id = NULL WHERE class_id = ?");
            $updExams->execute([$del_id]);

            $delStmt = $pdo->prepare("DELETE FROM classes WHERE class_id = ?");
            $delStmt->execute([$del_id]);
            $pdo->commit();

            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => 'Class deleted successfully and associated references safely updated.']);
                exit;
            }
            $message = "Class deleted successfully. Associated student and exam references have been safely detached.";
            $statusClass = "alert-success";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                exit;
            }
            $message = "Error deleting class: " . htmlspecialchars($e->getMessage());
            $statusClass = "alert-danger";
        }
    }
}

// Fetch Search and Class List
$search = trim($_GET['search'] ?? '');
$searchParam = "%{$search}%";

if (!empty($search)) {
    $stmt = $pdo->prepare("
        SELECT c.*, 
               COUNT(DISTINCT u.user_id) AS student_count,
               COUNT(DISTINCT e.exam_id) AS exam_count
        FROM classes c
        LEFT JOIN users u ON u.class_id = c.class_id AND u.role = 'student'
        LEFT JOIN exams e ON e.class_id = c.class_id AND (e.is_deleted IS NULL OR e.is_deleted = 0)
        WHERE c.class_name LIKE :s1 OR c.class_code LIKE :s2
        GROUP BY c.class_id
        ORDER BY c.class_name ASC
    ");
    $stmt->execute([':s1' => $searchParam, ':s2' => $searchParam]);
} else {
    $stmt = $pdo->query("
        SELECT c.*, 
               COUNT(DISTINCT u.user_id) AS student_count,
               COUNT(DISTINCT e.exam_id) AS exam_count
        FROM classes c
        LEFT JOIN users u ON u.class_id = c.class_id AND u.role = 'student'
        LEFT JOIN exams e ON e.class_id = c.class_id AND (e.is_deleted IS NULL OR e.is_deleted = 0)
        GROUP BY c.class_id
        ORDER BY c.class_name ASC
    ");
}
$classes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate Totals
$totalClasses = count($classes);
$totalEnrolled = 0;
$totalExams = 0;
foreach ($classes as $c) {
    $totalEnrolled += intval($c['student_count']);
    $totalExams += intval($c['exam_count']);
}

// Active Cohort Filter Handling
$classFilter = isset($_GET['class_filter']) ? trim($_GET['class_filter']) : 'ALL';
$activeCohortName = 'All Cohorts';
$activeCohortCode = 'ALL';

if ($classFilter !== 'ALL' && $classFilter !== '') {
    foreach ($classes as $c) {
        if (strval($c['class_id']) === strval($classFilter)) {
            $activeCohortName = $c['class_name'];
            $activeCohortCode = $c['class_code'];
            break;
        }
    }
}

// Fetch students for interactive cohort detail view (filtered by class_id if requested)
$cohortStudents = [];
try {
    $studentsSql = "
        SELECT u.user_id, u.username, u.full_name, u.reg_no, u.email, u.class_id, c.class_name, c.class_code 
        FROM users u 
        LEFT JOIN classes c ON u.class_id = c.class_id 
        WHERE u.role = 'student'
    ";
    $studentParams = [];
    if (isset($_GET['class_filter']) && $_GET['class_filter'] !== 'ALL' && $_GET['class_filter'] !== '') {
        $studentsSql .= " AND u.class_id = ?";
        $studentParams[] = intval($_GET['class_filter']);
    }
    $studentsSql .= " ORDER BY u.full_name ASC, u.user_id ASC";

    $stuStmt = $pdo->prepare($studentsSql);
    $stuStmt->execute($studentParams);
    $cohortStudents = $stuStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $cohortStudents = [];
}
$allStudents = $cohortStudents;

// Fetch exams for interactive cohort detail view (filtered by class_id if requested)
$cohortExams = [];
try {
    $examsSql = "
        SELECT exams.exam_id, exams.title, exams.subject, exams.exam_code, exams.duration, exams.status, exams.class_id, 
               u.username as teacher_name, classes.class_name, classes.class_code 
        FROM exams 
        LEFT JOIN users u ON exams.teacher_id = u.user_id 
        LEFT JOIN classes ON exams.class_id = classes.class_id 
        WHERE (exams.is_deleted IS NULL OR exams.is_deleted = 0)
    ";
    $examParams = [];
    if (isset($_GET['class_filter']) && $_GET['class_filter'] !== 'ALL' && $_GET['class_filter'] !== '') {
        $examsSql .= " AND exams.class_id = ?";
        $examParams[] = intval($_GET['class_filter']);
    }
    $examsSql .= " ORDER BY exams.exam_id DESC";

    $exStmt = $pdo->prepare($examsSql);
    $exStmt->execute($examParams);
    $cohortExams = $exStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $cohortExams = [];
}
$allExams = $cohortExams;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Classes & Cohorts - ChronosExam Admin</title>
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
        .stat-card-gradient {
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .stat-card-gradient:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.08) !important;
        }
            /* Clickable summary cards */
        .stat-clickable { cursor: pointer; }
        .stat-clickable:focus-visible { outline: 2px solid var(--accent-emerald); outline-offset: 2px; }
        .section-pulse { animation: sectionPulse 1.6s ease-out 1; border-radius: 16px; }
        @keyframes sectionPulse {
            0%   { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.55); }
            100% { box-shadow: 0 0 0 18px rgba(16, 185, 129, 0); }
        }
</style>
</head>
<body>

    <!-- TOP NAVIGATION -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm px-4 py-2.5 sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="admin_dashboard.php">
                <div class="brand-badge" style="width: 32px; height: 32px; font-size: 1.1rem;">C</div>
                <span>Chronos<span class="text-emerald">Exam</span> Admin</span>
            </a>
            
            <div class="d-flex align-items-center gap-3">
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

    <div class="container-fluid">
        <div class="row">
            
            <!-- LEFT SIDEBAR -->
            <div class="col-md-2 sidebar py-4">
                <div class="list-group list-group-flush border-0">
                    <a href="admin_dashboard.php" class="list-group-item mb-1">
                        <i class="bi bi-speedometer2 me-2"></i> Overview
                    </a>
                    <a href="admin_classes.php" class="list-group-item active mb-1">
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
                        <i class="bi bi-life-preserver me-2 text-warning"></i> Support Desk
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
                
                <!-- HEADER & ACTION BAR -->
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
                    <div>
                        <h2 class="fw-bold mb-1 d-flex align-items-center gap-2">
                            <i class="bi bi-mortarboard text-emerald"></i> Classes & Cohort Architecture
                        </h2>
                        <p class="text-muted small mb-0">Define normalized academic cohorts, unique class identifiers, and relational boundary constraints.</p>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button class="btn btn-emerald fw-bold shadow-sm px-3 py-2" data-bs-toggle="modal" data-bs-target="#addClassModal">
                            <i class="bi bi-plus-circle-fill me-1"></i> Add New Class
                        </button>
                    </div>
                </div>

                <!-- ALERTS -->
                <?php if (!empty($message)): ?>
                    <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-4 mb-4 d-flex align-items-center justify-content-between">
                        <div><?php echo $message; ?></div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <!-- STATS ROW -->
                <div class="row g-3 mb-4">
                    <div class="col-sm-6 col-lg-4">
                        <div class="card card-modern stat-card-gradient stat-clickable p-3 border-0 shadow-sm" role="button" tabindex="0" title="Show the cohort cards" onclick="goToCohortSection('classes')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();goToCohortSection('classes');}">
                            <div class="d-flex align-items-center gap-3">
                                <div class="avatar-circle bg-emerald bg-opacity-10 text-emerald" style="width: 48px; height: 48px; font-size: 1.4rem;">
                                    <i class="bi bi-collection-fill"></i>
                                </div>
                                <div>
                                    <h3 class="fw-bold mb-0 text-dark"><?php echo $totalClasses; ?></h3>
                                    <small class="text-muted fw-semibold text-uppercase">Configured Classes</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <div class="card card-modern stat-card-gradient stat-clickable p-3 border-0 shadow-sm" role="button" tabindex="0" title="Show the students list" onclick="goToCohortSection('students')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();goToCohortSection('students');}">
                            <div class="d-flex align-items-center gap-3">
                                <div class="avatar-circle bg-primary bg-opacity-10 text-primary" style="width: 48px; height: 48px; font-size: 1.4rem;">
                                    <i class="bi bi-people-fill"></i>
                                </div>
                                <div>
                                    <h3 class="fw-bold mb-0 text-dark"><?php echo $totalEnrolled; ?></h3>
                                    <small class="text-muted fw-semibold text-uppercase">Assigned Students</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-4">
                        <div class="card card-modern stat-card-gradient stat-clickable p-3 border-0 shadow-sm" role="button" tabindex="0" title="Show the bound assessments" onclick="goToCohortSection('exams')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();goToCohortSection('exams');}">
                            <div class="d-flex align-items-center gap-3">
                                <div class="avatar-circle bg-warning bg-opacity-10 text-warning" style="width: 48px; height: 48px; font-size: 1.4rem;">
                                    <i class="bi bi-journal-text"></i>
                                </div>
                                <div>
                                    <h3 class="fw-bold mb-0 text-dark"><?php echo $totalExams; ?></h3>
                                    <small class="text-muted fw-semibold text-uppercase">Bound Assessments</small>
                                </div>
                            </div>
                        </div>
                    </div>
                <!-- INTERACTIVE CLASS SUMMARY CARDS ROW -->
                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold text-uppercase text-muted small mb-0">
                            <i class="bi bi-grid-fill text-emerald me-1"></i> Interactive Cohort Cards (Click to filter details below)
                        </h6>
                        <a href="admin_classes.php?class_filter=ALL" class="btn btn-sm btn-outline-secondary py-0.5 px-2 small">
                            <i class="bi bi-eye me-1"></i> View All
                        </a>
                    </div>
                    <div class="row g-3" id="classCardsContainer">
                        <!-- 'All Cohorts' Card -->
                        <?php $isAllActive = ($classFilter === 'ALL' || empty($classFilter)); ?>
                        <div class="col-sm-6 col-lg-3">
                            <a href="admin_classes.php?class_filter=ALL" class="text-decoration-none text-reset d-block">
                                <div class="card card-modern class-summary-card p-3 border hover-lift <?php echo $isAllActive ? 'active-cohort-card' : ''; ?>" 
                                     id="card-cohort-all" 
                                     style="cursor: pointer; <?php echo $isAllActive ? 'border-color: var(--accent-emerald) !important;' : ''; ?>" 
                                     title="Click to view all students and exams across all cohorts">
                                    <div class="d-flex justify-content-between align-items-start mb-2">
                                        <div>
                                            <div class="fw-bold text-dark fs-6">All Cohorts</div>
                                            <span class="badge bg-secondary font-monospace">ALL</span>
                                        </div>
                                        <div class="avatar-circle bg-emerald bg-opacity-10 text-emerald" style="width: 38px; height: 38px; font-size: 1.1rem;">
                                            <i class="bi bi-layers-half"></i>
                                        </div>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center mt-2 small text-muted border-top pt-2">
                                        <span><i class="bi bi-people me-1 text-primary"></i> <strong><?php echo $totalEnrolled; ?></strong> Students</span>
                                        <span><i class="bi bi-journal-check me-1 text-warning"></i> <strong><?php echo $totalExams; ?></strong> Exams</span>
                                    </div>
                                </div>
                            </a>
                        </div>

                        <?php foreach ($classes as $cls): 
                            $isClsActive = (strval($classFilter) === strval($cls['class_id']));
                        ?>
                            <div class="col-sm-6 col-lg-3">
                                <a href="admin_classes.php?class_filter=<?php echo $cls['class_id']; ?>" class="text-decoration-none text-reset d-block">
                                    <div class="card card-modern class-summary-card p-3 border hover-lift <?php echo $isClsActive ? 'active-cohort-card' : ''; ?>" 
                                         id="card-cohort-<?php echo $cls['class_id']; ?>" 
                                         style="cursor: pointer; <?php echo $isClsActive ? 'border-color: var(--accent-emerald) !important;' : ''; ?>" 
                                         title="Click to view students and exams in <?php echo htmlspecialchars($cls['class_name']); ?>">
                                        <div class="d-flex justify-content-between align-items-start mb-2">
                                            <div>
                                                <div class="fw-bold text-dark fs-6 text-truncate" style="max-width: 160px;"><?php echo htmlspecialchars($cls['class_name']); ?></div>
                                                <span class="badge bg-emerald-subtle text-emerald border border-emerald font-monospace fw-bold"><?php echo htmlspecialchars($cls['class_code']); ?></span>
                                            </div>
                                            <div class="avatar-circle bg-primary bg-opacity-10 text-primary" style="width: 38px; height: 38px; font-size: 1.1rem;">
                                                <i class="bi bi-mortarboard-fill"></i>
                                            </div>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center mt-2 small text-muted border-top pt-2">
                                            <span><i class="bi bi-people me-1 text-primary"></i> <strong><?php echo intval($cls['student_count']); ?></strong> Students</span>
                                            <span><i class="bi bi-journal-check me-1 text-warning"></i> <strong><?php echo intval($cls['exam_count']); ?></strong> Exams</span>
                                        </div>
                                    </div>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- DYNAMIC COHORT DETAIL SECTION (STUDENTS & EXAMS) -->
                <div class="card card-modern border-0 shadow-sm rounded-4 overflow-hidden mb-4" id="cohortDetailCard">
                    <div class="p-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3" style="background-color: var(--table-header);">
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="fw-bold mb-0 text-dark d-flex align-items-center gap-2" id="detailHeading">
                                <i class="bi bi-funnel-fill text-emerald"></i>
                                <span>Cohort Details:</span>
                                <span class="text-emerald" id="activeCohortName"><?php echo htmlspecialchars($activeCohortName); ?></span>
                                <span class="badge bg-secondary font-monospace" id="activeCohortCode"><?php echo htmlspecialchars($activeCohortCode); ?></span>
                            </h5>
                        </div>
                        <ul class="nav nav-pills nav-fill gap-2" id="detailTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active btn-sm px-3 py-1.5 fw-bold" id="students-tab" data-bs-toggle="tab" data-bs-target="#tab-students" type="button" role="tab">
                                    <i class="bi bi-people me-1"></i> Students (<span id="activeStudentCount"><?php echo count($cohortStudents); ?></span>)
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link btn-sm px-3 py-1.5 fw-bold" id="exams-tab" data-bs-toggle="tab" data-bs-target="#tab-exams" type="button" role="tab">
                                    <i class="bi bi-journal-check me-1"></i> Assessments (<span id="activeExamCount"><?php echo count($cohortExams); ?></span>)
                                </button>
                            </li>
                        </ul>
                    </div>

                    <div class="tab-content p-0" id="detailTabContent">
                        <!-- Students Tab -->
                        <div class="tab-pane fade show active" id="tab-students" role="tabpanel">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0" id="cohortStudentsTable">
                                    <thead class="small text-uppercase text-muted" style="background-color: var(--table-header);">
                                        <tr>
                                            <th class="ps-4">Reg No</th>
                                            <th>Student Name</th>
                                            <th>Username</th>
                                            <th>Assigned Cohort</th>
                                            <th>Email Address</th>
                                            <th class="text-end pe-4">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="cohortStudentsTableBody">
                                        <?php if (empty($cohortStudents)): ?>
                                            <tr><td colspan="6" class="text-center py-4 text-muted"><i class="bi bi-people d-block fs-3 mb-1 opacity-50"></i>No students currently assigned to this cohort.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($cohortStudents as $s): ?>
                                                <tr>
                                                    <td class="ps-4 fw-bold text-primary"><?php echo htmlspecialchars($s['reg_no'] ?: 'N/A'); ?></td>
                                                    <td class="fw-semibold text-dark"><?php echo htmlspecialchars($s['full_name'] ?: $s['username']); ?></td>
                                                    <td class="text-muted small"><?php echo htmlspecialchars($s['username']); ?></td>
                                                    <td><span class="badge bg-emerald-subtle text-emerald border border-emerald"><?php echo htmlspecialchars($s['class_name'] ?? 'Unassigned'); ?></span></td>
                                                    <td class="text-muted small"><?php echo htmlspecialchars($s['email'] ?: 'N/A'); ?></td>
                                                    <td class="text-end pe-4">
                                                        <div class="table-actions justify-content-end">
                                                            <a href="edit_student.php?id=<?php echo $s['user_id']; ?>" class="btn btn-sm btn-outline-primary py-0.5 px-2" title="Edit Student"><i class="bi bi-pencil-square"></i></a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Exams Tab -->
                        <div class="tab-pane fade" id="tab-exams" role="tabpanel">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0" id="cohortExamsTable">
                                    <thead class="small text-uppercase text-muted" style="background-color: var(--table-header);">
                                        <tr>
                                            <th class="ps-4">Code</th>
                                            <th>Exam Title</th>
                                            <th>Subject</th>
                                            <th>Assigned Cohort</th>
                                            <th>Educator</th>
                                            <th>Duration</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody id="cohortExamsTableBody">
                                        <?php if (empty($cohortExams)): ?>
                                            <tr><td colspan="7" class="text-center py-4 text-muted"><i class="bi bi-journal-x d-block fs-3 mb-1 opacity-50"></i>No assessments currently bound to this cohort.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($cohortExams as $exam): 
                                                $isPub = (strtolower($exam['status'] ?? '') === 'published');
                                                $badgeClass = $isPub ? 'bg-emerald' : 'bg-warning text-dark';
                                            ?>
                                                <tr>
                                                    <td class="ps-4 fw-bold text-primary font-monospace"><?php echo htmlspecialchars($exam['exam_code']); ?></td>
                                                    <td class="fw-semibold text-dark"><?php echo htmlspecialchars($exam['title']); ?></td>
                                                    <td class="text-muted small"><?php echo htmlspecialchars($exam['subject'] ?? 'General'); ?></td>
                                                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($exam['class_name'] ?? 'Unassigned'); ?></span></td>
                                                    <td class="text-muted small"><?php echo htmlspecialchars($exam['teacher_name'] ?? 'Faculty'); ?></td>
                                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($exam['duration']); ?> mins</span></td>
                                                    <td><span class="badge <?php echo $badgeClass; ?>"><?php echo htmlspecialchars($exam['status']); ?></span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- MAIN TABLE CARD -->
                <div class="card card-modern border-0 shadow-sm rounded-4 overflow-hidden">
                    <div class="p-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3" style="background-color: var(--table-header);">
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="fw-bold mb-0 text-dark">All Registered Cohorts</h5>
                            <span class="badge bg-secondary"><?php echo count($classes); ?> total</span>
                        </div>
                        <form action="admin_classes.php" method="GET" class="d-flex align-items-center gap-2">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                                <input type="text" name="search" class="form-control border-start-0" placeholder="Search name or code..." value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                            <?php if (!empty($search)): ?>
                                <a href="admin_classes.php" class="btn btn-outline-secondary btn-sm" title="Clear Filter"><i class="bi bi-x-lg"></i></a>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="small text-uppercase text-muted" style="background-color: var(--table-header);">
                                <tr>
                                    <th class="ps-4" style="width: 70px;">ID</th>
                                    <th>Class Name / Description</th>
                                    <th>Class Code (Identifier)</th>
                                    <th class="text-center">Enrolled Students</th>
                                    <th class="text-center">Linked Exams</th>
                                    <th class="text-end pe-4" style="width: 160px;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($classes)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-5 text-muted">
                                            <i class="bi bi-mortarboard display-6 d-block mb-2 text-secondary opacity-50"></i>
                                            <p class="mb-2">No classes found matching your query.</p>
                                            <button class="btn btn-sm btn-emerald" data-bs-toggle="modal" data-bs-target="#addClassModal">
                                                <i class="bi bi-plus-lg me-1"></i> Add Your First Class
                                            </button>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($classes as $cls): ?>
                                        <tr>
                                            <td class="ps-4 fw-bold text-muted small">#<?php echo $cls['class_id']; ?></td>
                                            <td>
                                                <div class="fw-bold text-dark fs-6"><?php echo htmlspecialchars($cls['class_name']); ?></div>
                                                <small class="text-muted">Registered <?php echo date('M d, Y', strtotime($cls['created_at'] ?? 'now')); ?></small>
                                            </td>
                                            <td>
                                                <span class="badge bg-emerald-subtle text-emerald border border-emerald px-2.5 py-1.5 font-monospace fw-bold">
                                                    <?php echo htmlspecialchars($cls['class_code']); ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <a href="admin_students.php?filter_class_id=<?php echo $cls['class_id']; ?>" class="badge rounded-pill bg-primary text-decoration-none px-3 py-1.5" title="View Students in <?php echo htmlspecialchars($cls['class_name']); ?>">
                                                    <i class="bi bi-people me-1"></i> <?php echo intval($cls['student_count']); ?> Students
                                                </a>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge rounded-pill bg-light text-dark border px-3 py-1.5">
                                                    <i class="bi bi-journal-check me-1 text-warning"></i> <?php echo intval($cls['exam_count']); ?> Exams
                                                </span>
                                            </td>
                                            <td class="text-end pe-4">
                                                <div class="table-actions justify-content-end">
                                                    <button type="button" class="btn btn-sm btn-outline-primary" 
                                                            data-bs-toggle="modal" 
                                                            data-bs-target="#editClassModal" 
                                                            data-id="<?php echo $cls['class_id']; ?>"
                                                            data-name="<?php echo htmlspecialchars($cls['class_name'], ENT_QUOTES); ?>"
                                                            data-code="<?php echo htmlspecialchars($cls['class_code'], ENT_QUOTES); ?>"
                                                            onclick="populateEditModal(this)"
                                                            title="Edit Class">
                                                        <i class="bi bi-pencil-square"></i>
                                                    </button>
                                                    
                                                    <button type="button" class="btn btn-sm btn-outline-danger" 
                                                            onclick="confirmDeleteClass(<?php echo $cls['class_id']; ?>, '<?php echo htmlspecialchars(addslashes($cls['class_name'])); ?>')"
                                                            title="Delete Class">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- MODAL: ADD CLASS -->
    <div class="modal fade" id="addClassModal" tabindex="-1" aria-labelledby="addClassModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern border-0 shadow-lg">
                <form action="admin_classes.php" method="POST">
                    <input type="hidden" name="add_class" value="1">
                    <div class="modal-header border-bottom">
                        <h5 class="modal-title fw-bold" id="addClassModalLabel">
                            <i class="bi bi-mortarboard-fill text-emerald me-2"></i>Add New Class / Cohort
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Class / Cohort Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="class_name" id="newClassName" placeholder="e.g. III BCA A, III CS B, I MCA" required oninput="autoSuggestCode(this.value)">
                            <div class="form-text small">Full institutional name of the student batch/class.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Class Code (Unique Key) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" class="form-control font-monospace text-uppercase" name="class_code" id="newClassCode" placeholder="e.g. BCA3A" required maxlength="20">
                                <button class="btn btn-outline-secondary btn-sm" type="button" onclick="autoSuggestCode(document.getElementById('newClassName').value)">
                                    <i class="bi bi-magic me-1"></i> Auto
                                </button>
                            </div>
                            <div class="form-text small">Short alphanumeric key used across the system (e.g. BCA3A).</div>
                        </div>
                    </div>
                    <div class="modal-footer border-top bg-light rounded-bottom-4">
                        <button type="button" class="btn btn-outline-secondary fw-bold" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-emerald fw-bold px-4">
                            <i class="bi bi-check2-circle me-1"></i> Create Class
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL: EDIT CLASS -->
    <div class="modal fade" id="editClassModal" tabindex="-1" aria-labelledby="editClassModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern border-0 shadow-lg">
                <form action="admin_classes.php" method="POST">
                    <input type="hidden" name="edit_class" value="1">
                    <input type="hidden" name="edit_class_id" id="editClassId" value="">
                    <div class="modal-header border-bottom">
                        <h5 class="modal-title fw-bold" id="editClassModalLabel">
                            <i class="bi bi-pencil-square text-primary me-2"></i>Edit Class Parameters
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Class Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="edit_class_name" id="editClassName" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Class Code <span class="text-danger">*</span></label>
                            <input type="text" class="form-control font-monospace text-uppercase" name="edit_class_code" id="editClassCode" required maxlength="20">
                            <div class="form-text small">Updating the class code automatically updates references in the database.</div>
                        </div>
                    </div>
                    <div class="modal-footer border-top bg-light rounded-bottom-4">
                        <button type="button" class="btn btn-outline-secondary fw-bold" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary fw-bold px-4">
                            <i class="bi bi-check2-circle me-1"></i> Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- MODAL: CONFIRM SAFE DELETE CLASS -->
    <div class="modal fade" id="deleteClassConfirmModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="modal-header bg-danger text-white border-0 px-4 py-3">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-exclamation-triangle-fill"></i> Delete Class / Cohort
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="text-dark mb-2">Are you sure you want to delete class <strong id="deleteClassNameText">-</strong>?</p>
                    <div class="alert alert-warning border-0 small mb-0 rounded-3">
                        <i class="bi bi-info-circle me-1"></i> <strong>Safe Foreign Key Cleanup:</strong> Any enrolled students or linked exams will have their class assignment detached (set to <code>NULL</code>) so no accounts, records, or exams are lost.
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4 pt-0">
                    <button type="button" class="btn btn-outline-secondary px-3 fw-bold" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger px-4 fw-bold" id="btnExecuteDeleteClass">
                        <i class="bi bi-trash me-1"></i> Delete Class
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const allStudentsData = <?php echo json_encode($allStudents); ?>;
        const allExamsData = <?php echo json_encode($allExams); ?>;

        // Top summary cards: jump to the matching details (the selected cohort filter is kept)
        function goToCohortSection(target) {
            let el = null;
            if (target === 'classes') {
                el = document.getElementById('classCardsContainer');
            } else {
                const tabBtn = document.getElementById(target === 'exams' ? 'exams-tab' : 'students-tab');
                if (tabBtn && window.bootstrap && bootstrap.Tab) {
                    bootstrap.Tab.getOrCreateInstance(tabBtn).show();
                } else if (tabBtn) {
                    tabBtn.click();
                }
                el = document.getElementById('cohortDetailCard');
            }
            if (!el) return;
            el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            el.classList.remove('section-pulse');
            void el.offsetWidth;   // restart the animation
            el.classList.add('section-pulse');
            setTimeout(() => el.classList.remove('section-pulse'), 1700);
        }

        let currentSelectedClassId = 'all';

        function filterCohortDetail(classId, className, classCode) {
            currentSelectedClassId = classId;
            
            // Update card styling
            document.querySelectorAll('.class-summary-card').forEach(c => {
                c.style.borderColor = '';
                c.classList.remove('active-cohort-card');
            });
            const activeCard = document.getElementById('card-cohort-' + classId);
            if (activeCard) {
                activeCard.style.borderColor = 'var(--accent-emerald)';
                activeCard.classList.add('active-cohort-card');
            }

            // Update Header
            document.getElementById('activeCohortName').textContent = className;
            document.getElementById('activeCohortCode').textContent = classCode;

            // Filter Students
            const filteredStudents = (classId === 'all') 
                ? allStudentsData 
                : allStudentsData.filter(s => parseInt(s.class_id) === parseInt(classId));

            // Filter Exams
            const filteredExams = (classId === 'all') 
                ? allExamsData 
                : allExamsData.filter(e => parseInt(e.class_id) === parseInt(classId));

            document.getElementById('activeStudentCount').textContent = filteredStudents.length;
            document.getElementById('activeExamCount').textContent = filteredExams.length;

            renderStudentsTable(filteredStudents);
            renderExamsTable(filteredExams);
        }

        function renderStudentsTable(students) {
            const tbody = document.getElementById('cohortStudentsTableBody');
            if (!tbody) return;
            if (students.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" class="text-center py-4 text-muted"><i class="bi bi-people d-block fs-3 mb-1 opacity-50"></i>No students currently assigned to this cohort.</td></tr>`;
                return;
            }
            let html = '';
            students.forEach(s => {
                html += `
                    <tr>
                        <td class="ps-4 fw-bold text-primary">${escapeHtml(s.reg_no || 'N/A')}</td>
                        <td class="fw-semibold text-dark">${escapeHtml(s.full_name || s.username)}</td>
                        <td class="text-muted small">${escapeHtml(s.username)}</td>
                        <td><span class="badge bg-emerald-subtle text-emerald border border-emerald">${escapeHtml(s.class_name || 'Unassigned')}</span></td>
                        <td class="text-muted small">${escapeHtml(s.email || 'N/A')}</td>
                        <td class="text-end pe-4">
                            <a href="edit_student.php?id=${s.user_id}" class="btn btn-sm btn-outline-primary py-0.5 px-2" title="Edit Student"><i class="bi bi-pencil-square"></i></a>
                        </td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
        }

        function renderExamsTable(exams) {
            const tbody = document.getElementById('cohortExamsTableBody');
            if (!tbody) return;
            if (exams.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="text-center py-4 text-muted"><i class="bi bi-journal-x d-block fs-3 mb-1 opacity-50"></i>No assessments currently bound to this cohort.</td></tr>`;
                return;
            }
            let html = '';
            exams.forEach(e => {
                const isPub = (e.status || '').toLowerCase() === 'published';
                const badgeClass = isPub ? 'bg-emerald' : 'bg-warning text-dark';
                html += `
                    <tr>
                        <td class="ps-4 fw-bold text-primary font-monospace">${escapeHtml(e.exam_code)}</td>
                        <td class="fw-semibold text-dark">${escapeHtml(e.title)}</td>
                        <td class="text-muted small">${escapeHtml(e.subject || 'General')}</td>
                        <td><span class="badge bg-secondary">${escapeHtml(e.class_name || 'Unassigned')}</span></td>
                        <td class="text-muted small">${escapeHtml(e.teacher_name || 'Faculty')}</td>
                        <td><span class="badge bg-light text-dark border">${escapeHtml(e.duration)} mins</span></td>
                        <td><span class="badge ${badgeClass}">${escapeHtml(e.status)}</span></td>
                    </tr>
                `;
            });
            tbody.innerHTML = html;
        }

        function escapeHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        let pendingDeleteClassId = null;
        function confirmDeleteClass(classId, className) {
            pendingDeleteClassId = classId;
            document.getElementById('deleteClassNameText').textContent = className;
            const modalEl = document.getElementById('deleteClassConfirmModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            modal.show();
        }

        document.getElementById('btnExecuteDeleteClass')?.addEventListener('click', function() {
            if (!pendingDeleteClassId) return;
            const btn = this;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Deleting...';

            const formData = new FormData();
            formData.append('action', 'delete_class');
            formData.append('delete_class_id', pendingDeleteClassId);
            formData.append('csrf_token', '<?php echo chronos_csrf_token(); ?>');
            formData.append('ajax', '1');

            fetch('admin_classes.php', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            })
            .then(r => r.json())
            .then(res => {
                if (res && res.success) {
                    window.location.reload();
                } else {
                    alert('Delete Error: ' + ((res && res.error) ? res.error : 'Failed to delete class.'));
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-trash me-1"></i> Delete Class';
                }
            })
            .catch(err => {
                alert('Network/Server error deleting class.');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-trash me-1"></i> Delete Class';
            });
        });

        function populateEditModal(btn) {
            document.getElementById('editClassId').value = btn.getAttribute('data-id');
            document.getElementById('editClassName').value = btn.getAttribute('data-name');
            document.getElementById('editClassCode').value = btn.getAttribute('data-code');
        }

        function autoSuggestCode(name) {
            if (!name) return;
            const romanMap = {
                'VIII': '8', 'VII': '7', 'VI': '6', 'IV': '4', 'V': '5',
                'III': '3', 'II': '2', 'I': '1',
                '1ST': '1', '2ND': '2', '3RD': '3', '4TH': '4'
            };
            const tokens = name.trim().toUpperCase().split(/[\s\-_]+/);
            let year = '', dept = '', section = '';
            for (let t of tokens) {
                if (romanMap[t]) {
                    year = romanMap[t];
                } else if (/^[1-8](ST|ND|RD|TH)?$/.test(t)) {
                    year = t.match(/^[1-8]/)[0];
                } else if (/^[A-Z]{2,6}$/.test(t) && !dept) {
                    dept = t;
                } else if (/^[A-Z]$/.test(t)) {
                    section = t;
                }
            }
            let code = dept ? (dept + year + section) : name.replace(/[^A-Z0-9]/gi, '').toUpperCase();
            document.getElementById('newClassCode').value = code.substring(0, 20);
        }

        // Theme management
        function setTheme(t) {
            localStorage.setItem('chronos_theme', t);
            if (t === 'signature') {
                document.documentElement.removeAttribute('data-theme');
            } else {
                document.documentElement.setAttribute('data-theme', t);
            }
            updateThemeLabel(t);
        }

        function updateThemeLabel(t) {
            const btn = document.querySelector('.btn-theme-toggle');
            if (!btn) return;
            let icon = 'bi-shield-fill-check text-emerald';
            let label = 'Signature Emerald Green';
            if (t === 'light') {
                icon = 'bi-sun-fill text-warning';
                label = 'Light Mode';
            } else if (t === 'dark') {
                icon = 'bi-moon-stars-fill text-info';
                label = 'Dark Mode';
            }
            btn.innerHTML = `<i class="bi ${icon} theme-icon-active"></i> <span class="theme-label-text small fw-bold">${label}</span>`;
        }

        document.addEventListener('DOMContentLoaded', function() {
            var saved = localStorage.getItem('chronos_theme') || 'signature';
            updateThemeLabel(saved);
        });
    </script>
</body>
</html>
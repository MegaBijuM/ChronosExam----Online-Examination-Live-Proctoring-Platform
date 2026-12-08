<?php
session_start();
require 'includes/db.php';

// Security Check: Admin only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

// Handle Toggling Student Result Visibility
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_student_results']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['toggle_student_results'])) {
    $ex_id = intval($_POST['toggle_student_results'] ?? $_GET['toggle_student_results']);
    $curr = intval($_POST['state'] ?? ($_GET['state'] ?? 0));
    $next = ($curr === 1) ? 0 : 1;
    $stmt = $pdo->prepare("UPDATE exams SET results_published = :st WHERE exam_id = :id");
    $stmt->execute([':st' => $next, ':id' => $ex_id]);
    header("Location: admin_exams.php");
    exit;
}

// Handle Toggling Teacher Result Visibility
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_teacher_results']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['toggle_teacher_results'])) {
    $ex_id = intval($_POST['toggle_teacher_results'] ?? $_GET['toggle_teacher_results']);
    $curr = intval($_POST['state'] ?? ($_GET['state'] ?? 1));
    $next = ($curr === 1) ? 0 : 1;
    try {
        $stmt = $pdo->prepare("UPDATE exams SET teacher_results_published = :st WHERE exam_id = :id");
        $stmt->execute([':st' => $next, ':id' => $ex_id]);
    } catch (PDOException $e) {
        // Safe fallback if column created on the fly
        $pdo->exec("ALTER TABLE exams ADD COLUMN teacher_results_published TINYINT(1) DEFAULT 1");
        $stmt = $pdo->prepare("UPDATE exams SET teacher_results_published = :st WHERE exam_id = :id");
        $stmt->execute([':st' => $next, ':id' => $ex_id]);
    }
    header("Location: admin_exams.php");
    exit;
}

// Handle Force Stop / Resume Exam
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stop_exam_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['stop_exam_id'])) {
    $stop_id = intval($_POST['stop_exam_id'] ?? $_GET['stop_exam_id']);
    try {
        $pdo->prepare("UPDATE exams SET status = 'Stopped', is_stopped = 1 WHERE exam_id = ?")->execute([$stop_id]);
    } catch (PDOException $e) {}
    header("Location: admin_exams.php");
    exit;
}

if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resume_exam_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['resume_exam_id'])) {
    $res_id = intval($_POST['resume_exam_id'] ?? $_GET['resume_exam_id']);
    try {
        $pdo->prepare("UPDATE exams SET status = 'Published', is_stopped = 0 WHERE exam_id = ?")->execute([$res_id]);
    } catch (PDOException $e) {}
    header("Location: admin_exams.php");
    exit;
}

// Fetch all exams across the entire institution with teacher names & filters
// Ensure class and class_assigned columns exist in exams table
try {
    $chkCol = $pdo->query("SHOW COLUMNS FROM exams LIKE 'class'");
    if (!$chkCol || $chkCol->rowCount() === 0) {
        $pdo->exec("ALTER TABLE exams ADD COLUMN class VARCHAR(100) DEFAULT NULL");
    }
} catch (PDOException $e) {}

try {
    $chkCol2 = $pdo->query("SHOW COLUMNS FROM exams LIKE 'class_assigned'");
    if (!$chkCol2 || $chkCol2->rowCount() === 0) {
        $pdo->exec("ALTER TABLE exams ADD COLUMN class_assigned VARCHAR(100) DEFAULT NULL");
    }
} catch (PDOException $e) {}

$filter_status = trim($_GET['status'] ?? '');
$filter_class  = trim($_GET['class'] ?? '');
$filter_search = trim($_GET['search'] ?? '');

$sql = "SELECT e.*, c.class_name, c.class_code, u.username as teacher_name 
        FROM exams e 
        LEFT JOIN classes c ON e.class_id = c.class_id
        JOIN users u ON e.teacher_id = u.user_id 
        WHERE 1=1";
$params = [];

if (!empty($filter_status)) {
    $sql .= " AND e.status = :status";
    $params[':status'] = $filter_status;
}
if (!empty($filter_class)) {
    // every placeholder must be unique (PDO cannot reuse one named parameter)
    $sql .= " AND (c.class_name = :class1 OR c.class_code = :class2 OR e.class = :class3 OR e.class_assigned = :class4)";
    foreach ([':class1', ':class2', ':class3', ':class4'] as $cp) { $params[$cp] = $filter_class; }
}
if (!empty($filter_search)) {
    $sql .= " AND (e.title LIKE :srch1 OR e.subject LIKE :srch2 OR u.username LIKE :srch3 OR e.exam_code LIKE :srch4)";
    foreach ([':srch1', ':srch2', ':srch3', ':srch4'] as $sp) { $params[$sp] = "%{$filter_search}%"; }
}

$sql .= " ORDER BY e.exam_id DESC";

$examsStmt = $pdo->prepare($sql);
$examsStmt->execute($params);
$all_exams = $examsStmt->fetchAll();

// Extract unique classes/cohorts for dynamic selector safely
$classOptions = [];
try {
    $allClassesStmt = $pdo->query("
        SELECT DISTINCT class as cohort FROM users WHERE role = 'student' AND class IS NOT NULL AND class != ''
        UNION
        SELECT DISTINCT class_assigned as cohort FROM exams WHERE class_assigned IS NOT NULL AND class_assigned != ''
        UNION
        SELECT DISTINCT class as cohort FROM exams WHERE class IS NOT NULL AND class != ''
    ");
    if ($allClassesStmt) {
        $classOptions = array_values(array_filter($allClassesStmt->fetchAll(PDO::FETCH_COLUMN)));
    }
} catch (PDOException $e) {
    $classOptions = [];
}

// Ensure institutional cohorts are always available in selector
$defaultCohorts = ['III BCA A', 'III BCA B', 'II BCA A', 'II BCA B', 'I BCA A', 'I BCA B', 'MCA I', 'MCA II', 'B.Sc CS A', 'B.Sc CS B', 'B.Com A', 'B.Com B'];
foreach ($defaultCohorts as $dc) {
    if (!in_array($dc, $classOptions)) {
        $classOptions[] = $dc;
    }
}
sort($classOptions);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>View All Exams - ChronosExam Admin</title>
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
                        <i class="bi bi-life-preserver me-2 text-warning"></i> Support Desk
                    </a>
                    <a href="admin_auth_logs.php" class="list-group-item mb-1">
                        <i class="bi bi-shield-lock me-2 text-info"></i> Auth Audit Logs
                    </a>
                    <a href="feedback_ratings.php" class="list-group-item mb-1">
                        <i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings
                    </a>
                    <a href="admin_exams.php" class="list-group-item active mb-1">
                        <i class="bi bi-journal-check me-2"></i> View All Exams
                    </a>
                </div>
            </div>

            <!-- RIGHT CONTENT AREA -->
            <div class="col-md-10 p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h2 class="fw-bold mb-1"><i class="bi bi-journal-check text-primary me-2"></i>Institutional Exam Registry</h2>
                        <p class="text-muted small mb-0">Master catalog of assessments created across departments</p>
                    </div>
                </div>

                <!-- FILTER BAR & REGISTRY CONTROLS -->
                <div class="card card-modern p-3 mb-4">
                    <form action="admin_exams.php" method="GET" class="row g-3 align-items-center" id="adminExamFilterForm">
                        <div class="col-md-4">
                            <div class="input-group">
                                <span class="input-group-text bg-transparent border-end-0 text-muted"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" id="adminExamLiveSearch" class="form-control border-start-0 ps-0" placeholder="Filter by Title, Subject, Code or Instructor..." value="<?php echo htmlspecialchars($filter_search); ?>">
                            </div>
                        </div>
                        <div class="col-md-3">
                            <select name="status" id="adminExamStatusFilter" class="form-select">
                                <option value="">All Statuses (Published/Stopped/Draft)</option>
                                <option value="Published" <?php echo ($filter_status === 'Published') ? 'selected' : ''; ?>>Published</option>
                                <option value="Stopped" <?php echo ($filter_status === 'Stopped') ? 'selected' : ''; ?>>Stopped</option>
                                <option value="Draft" <?php echo ($filter_status === 'Draft') ? 'selected' : ''; ?>>Draft</option>
                                <option value="Archived" <?php echo ($filter_status === 'Archived') ? 'selected' : ''; ?>>Archived</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <select name="class" id="adminExamCohortFilter" class="form-select">
                                <option value="">All Classes / Cohorts (Dynamic)</option>
                                <?php foreach ($classOptions as $cOpt): ?>
                                    <option value="<?php echo htmlspecialchars($cOpt); ?>" <?php echo ($filter_class === $cOpt) ? 'selected' : ''; ?>><?php echo htmlspecialchars($cOpt); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 d-flex gap-2">
                            <button type="submit" class="btn btn-emerald fw-bold w-100"><i class="bi bi-funnel-fill me-1"></i> Filter</button>
                            <a href="admin_exams.php" class="btn btn-outline-secondary fw-bold" title="Reset Filters"><i class="bi bi-arrow-counterclockwise"></i></a>
                        </div>
                    </form>
                    <div class="mt-2 text-end">
                        <small class="text-muted fw-bold" id="adminExamMatchCounter">Showing <?php echo count($all_exams); ?> examination(s)</small>
                    </div>
                </div>

                <!-- EXAMS TABLE -->
                <div class="card card-modern p-4">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="adminExamsRegistryTable">
                            <thead>
                                <tr>
                                    <th class="px-3 py-3">Cohort & Code</th>
                                    <th class="px-3 py-3">Title & Subject</th>
                                    <th class="px-3 py-3">Instructor</th>
                                    <th class="px-3 py-3">Duration</th>
                                    <th class="px-3 py-3">Exam Status & Control</th>
                                    <th class="px-3 py-3 text-center">Results Vis.</th>
                                    <th class="px-3 py-3 text-end">Actions & Reporting</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($all_exams) > 0): ?>
                                    <?php foreach ($all_exams as $ex): 
                                        $stu_pub = intval($ex['results_published'] ?? 0);
                                        $tea_pub = intval($ex['teacher_results_published'] ?? 1);
                                        $is_stopped = (strtolower($ex['status']) === 'stopped' || intval($ex['is_stopped'] ?? 0) === 1);
                                        $cohortVal = !empty($ex['class_name']) ? ($ex['class_name'] . ' (' . $ex['class_code'] . ')') : (!empty($ex['class_assigned']) ? $ex['class_assigned'] : (!empty($ex['class']) ? $ex['class'] : 'All Cohorts'));
                                    ?>
                                        <tr class="admin-exam-row" data-status="<?php echo htmlspecialchars($ex['status']); ?>" data-cohort="<?php echo htmlspecialchars($cohortVal); ?>">
                                            <td class="px-3 py-3">
                                                <span class="badge bg-emerald bg-opacity-10 text-emerald fw-bold mb-1 d-inline-block">
                                                    <i class="bi bi-people-fill me-1"></i> <span class="row-cohort"><?php echo htmlspecialchars($cohortVal); ?></span>
                                                </span>
                                                <div class="fw-bold text-primary row-code"><?php echo htmlspecialchars($ex['exam_code']); ?></div>
                                            </td>
                                            <td class="px-3 py-3">
                                                <div class="fw-bold row-title"><?php echo htmlspecialchars($ex['title']); ?></div>
                                                <small class="text-muted row-subject"><?php echo htmlspecialchars($ex['subject']); ?></small>
                                            </td>
                                            <td class="px-3 py-3 fw-semibold row-teacher"><?php echo htmlspecialchars($ex['teacher_name']); ?></td>
                                            <td class="px-3 py-3"><span class="badge bg-secondary"><?php echo htmlspecialchars($ex['duration']); ?> mins</span></td>
                                            <td class="px-3 py-3">
                                                <?php if ($is_stopped): ?>
                                                    <span class="badge bg-danger mb-1 d-inline-block"><i class="bi bi-slash-circle-fill me-1"></i> Stopped</span>
                                                    <div>
                                                        <a href="admin_exams.php?resume_exam_id=<?php echo $ex['exam_id']; ?>" class="btn btn-xs btn-outline-success fw-bold py-0 px-2" style="font-size:0.75rem;">Resume Exam</a>
                                                    </div>
                                                <?php elseif (strtolower($ex['status']) === 'published'): ?>
                                                    <span class="badge bg-emerald mb-1 d-inline-block"><i class="bi bi-check-circle-fill me-1"></i> Active</span>
                                                    <div>
                                                        <a href="admin_exams.php?stop_exam_id=<?php echo $ex['exam_id']; ?>" class="btn btn-xs btn-outline-danger fw-bold py-0 px-2" style="font-size:0.75rem;" onclick="return confirm('Emergency Action: Force stop this examination now? Students will be immediately locked out.');">Stop Exam Now</a>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="badge bg-warning text-dark"><?php echo htmlspecialchars($ex['status']); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-3 py-3 text-center">
                                                <div class="d-flex flex-column gap-1 align-items-center">
                                                    <a href="admin_exams.php?toggle_student_results=<?php echo $ex['exam_id']; ?>&state=<?php echo $stu_pub; ?>" class="badge <?php echo $stu_pub ? 'bg-success' : 'bg-secondary'; ?> text-decoration-none px-2 py-1" title="Toggle Student Result Visibility">
                                                        Student: <?php echo $stu_pub ? 'ON' : 'OFF'; ?>
                                                    </a>
                                                    <a href="admin_exams.php?toggle_teacher_results=<?php echo $ex['exam_id']; ?>&state=<?php echo $tea_pub; ?>" class="badge <?php echo $tea_pub ? 'bg-info' : 'bg-secondary'; ?> text-decoration-none px-2 py-1" title="Toggle Teacher Result Visibility">
                                                        Faculty: <?php echo $tea_pub ? 'ON' : 'OFF'; ?>
                                                    </a>
                                                </div>
                                            </td>
                                            <td class="px-3 py-3 text-end text-nowrap">
                                                <div class="d-inline-flex align-items-center gap-1">
                                                    <a href="exam_advanced_analytics.php?exam_id=<?php echo $ex['exam_id']; ?>" class="btn btn-sm btn-outline-info fw-bold py-1 px-2.5" title="Deep-Dive Exam Analytics & Velocity">
                                                        <i class="bi bi-graph-up me-1"></i> Analytics
                                                    </a>
                                                    <a href="admin_live_monitor.php?exam_id=<?php echo $ex['exam_id']; ?>" class="btn btn-sm btn-outline-danger fw-bold py-1 px-2" title="Live Telemetry Monitor">
                                                        <i class="bi bi-broadcast"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-5">No examinations found matching your filter query.</td>
                                    </tr>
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
        // Real-Time Dynamic Search & Client Filtering
        function liveFilterAdminExams() {
            const searchVal = (document.getElementById('adminExamLiveSearch')?.value || '').toLowerCase().trim();
            const cohortVal = (document.getElementById('adminExamCohortFilter')?.value || '').toLowerCase().trim();
            const statusVal = (document.getElementById('adminExamStatusFilter')?.value || '').toLowerCase().trim();

            const rows = document.querySelectorAll('#adminExamsRegistryTable tbody tr.admin-exam-row');
            let matchCount = 0;

            rows.forEach(row => {
                const code = row.querySelector('.row-code')?.textContent.toLowerCase() || '';
                const title = row.querySelector('.row-title')?.textContent.toLowerCase() || '';
                const subject = row.querySelector('.row-subject')?.textContent.toLowerCase() || '';
                const teacher = row.querySelector('.row-teacher')?.textContent.toLowerCase() || '';
                const cohort = (row.getAttribute('data-cohort') || '').toLowerCase();
                const status = (row.getAttribute('data-status') || '').toLowerCase();

                const matchesSearch = !searchVal || code.includes(searchVal) || title.includes(searchVal) || subject.includes(searchVal) || teacher.includes(searchVal);
                const matchesCohort = !cohortVal || cohort.includes(cohortVal);
                const matchesStatus = !statusVal || status === statusVal;

                if (matchesSearch && matchesCohort && matchesStatus) {
                    row.style.display = '';
                    matchCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            const counter = document.getElementById('adminExamMatchCounter');
            if (counter) counter.textContent = `Showing ${matchCount} matching examination(s)`;
        }

        document.getElementById('adminExamLiveSearch')?.addEventListener('input', liveFilterAdminExams);
        document.getElementById('adminExamCohortFilter')?.addEventListener('change', liveFilterAdminExams);
        document.getElementById('adminExamStatusFilter')?.addEventListener('change', liveFilterAdminExams);
    </script>
</body>
</html>
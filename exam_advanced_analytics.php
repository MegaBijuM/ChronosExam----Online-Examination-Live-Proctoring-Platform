<?php
session_start();
require 'includes/db.php';

// Security Check: Admin or Teacher Only
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$current_role = $_SESSION['role'];
$user_id      = $_SESSION['user_id'];

// Fetch accessible exams list for selector
if ($current_role === 'admin') {
    $examsListStmt = $pdo->query("SELECT exam_id, title, exam_code, subject, class_assigned FROM exams ORDER BY exam_id DESC");
} else {
    $examsListStmt = $pdo->prepare("SELECT exam_id, title, exam_code, subject, class_assigned FROM exams WHERE teacher_id = :tid AND COALESCE(teacher_results_published, 1) = 1 ORDER BY exam_id DESC");
    $examsListStmt->execute([':tid' => $user_id]);
}
$available_exams = $examsListStmt->fetchAll();

// Determine target exam_id
$target_exam_id = intval($_GET['exam_id'] ?? 0);
if ($target_exam_id <= 0 && count($available_exams) > 0) {
    $target_exam_id = intval($available_exams[0]['exam_id']);
}

// Fetch target exam details
$exam = null;
if ($target_exam_id > 0) {
    if ($current_role === 'admin') {
        $exStmt = $pdo->prepare("
            SELECT e.*, u.username as teacher_name,
                COALESCE((SELECT SUM(marks) FROM questions WHERE exam_id = e.exam_id), 0) AS calculated_total_marks,
                (SELECT COUNT(*) FROM questions WHERE exam_id = e.exam_id) as total_questions
            FROM exams e 
            JOIN users u ON e.teacher_id = u.user_id 
            WHERE e.exam_id = :eid
        ");
        $exStmt->execute([':eid' => $target_exam_id]);
    } else {
        $exStmt = $pdo->prepare("
            SELECT e.*, u.username as teacher_name,
                COALESCE((SELECT SUM(marks) FROM questions WHERE exam_id = e.exam_id), 0) AS calculated_total_marks,
                (SELECT COUNT(*) FROM questions WHERE exam_id = e.exam_id) as total_questions
            FROM exams e 
            JOIN users u ON e.teacher_id = u.user_id 
            WHERE e.exam_id = :eid AND e.teacher_id = :tid AND COALESCE(e.teacher_results_published, 1) = 1
        ");
        $exStmt->execute([':eid' => $target_exam_id, ':tid' => $user_id]);
    }
    $exam = $exStmt->fetch();
}

// Handle Selective CSV Export
if (isset($_GET['action']) && $_GET['action'] === 'export_csv' && $exam) {
    $export_cohort = trim($_GET['export_cohort'] ?? '');
    $selected_cols = $_GET['cols'] ?? ['reg', 'name', 'class', 'start', 'submit', 'score', 'total', 'pct', 'status'];

    $rows = [];
    try {
        $expSql = "
            SELECT 
                u.user_id,
                COALESCE(u.reg_no, u.username) as reg_no,
                COALESCE(u.full_name, u.username) as student_name,
                COALESCE(u.class_section, u.class, 'N/A') as cohort,
                sr.score,
                sr.total_marks,
                sr.submitted_at,
                sa.started_at,
                CASE 
                    WHEN sr.submitted_at IS NOT NULL THEN 'Synchronized / Completed'
                    WHEN aes.session_id IS NOT NULL THEN 'In-Progress / Active'
                    ELSE 'Disconnected / Incomplete'
                END as sync_status
            FROM users u
            LEFT JOIN student_results sr ON u.user_id = sr.student_id AND sr.exam_id = :eid1
            LEFT JOIN student_attempts sa ON u.user_id = sa.student_id AND sa.exam_id = :eid2
            LEFT JOIN active_exam_sessions aes ON u.user_id = aes.student_id AND aes.exam_id = :eid3
            WHERE (sr.result_id IS NOT NULL OR sa.attempt_id IS NOT NULL OR aes.session_id IS NOT NULL)
        ";
        $expParams = [':eid1' => $target_exam_id, ':eid2' => $target_exam_id, ':eid3' => $target_exam_id];
        if (!empty($export_cohort)) {
            $expSql .= " AND (u.class = :ec1 OR u.class_section = :ec2)";
            $expParams[':ec1'] = $export_cohort;
            $expParams[':ec2'] = $export_cohort;
        }
        $expSql .= " ORDER BY sr.submitted_at DESC, sa.started_at DESC";

        $expStmt = $pdo->prepare($expSql);
        $expStmt->execute($expParams);
        $rows = $expStmt->fetchAll();
    } catch (PDOException $e) {
        error_log("Error exporting CSV analytics for exam " . $target_exam_id . ": " . $e->getMessage());
        $rows = [];
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=exam_analytics_' . $exam['exam_code'] . '_' . date('Y-m-d') . '.csv');
    $out = fopen('php://output', 'w');

    // Build header based on selected columns
    $headerRow = [];
    if (in_array('reg', $selected_cols))    $headerRow[] = 'Register No';
    if (in_array('name', $selected_cols))   $headerRow[] = 'Candidate Name';
    if (in_array('class', $selected_cols))  $headerRow[] = 'Class / Cohort';
    if (in_array('start', $selected_cols))  $headerRow[] = 'Attendance (Started At)';
    if (in_array('submit', $selected_cols)) $headerRow[] = 'Submission Timestamp';
    if (in_array('score', $selected_cols))  $headerRow[] = 'Score Obtained';
    if (in_array('total', $selected_cols))  $headerRow[] = 'Total Marks';
    if (in_array('pct', $selected_cols))    $headerRow[] = 'Percentage (%)';
    if (in_array('status', $selected_cols)) $headerRow[] = 'Sync Completion Status';

    fputcsv($out, $headerRow);

    foreach ($rows as $r) {
        $totMarks = floatval($r['total_marks'] ?: $exam['calculated_total_marks']);
        $pct = ($totMarks > 0 && $r['score'] !== null) ? round((floatval($r['score']) / $totMarks) * 100, 1) : 0;

        $csvLine = [];
        if (in_array('reg', $selected_cols))    $csvLine[] = $r['reg_no'];
        if (in_array('name', $selected_cols))   $csvLine[] = $r['student_name'];
        if (in_array('class', $selected_cols))  $csvLine[] = $r['cohort'];
        if (in_array('start', $selected_cols))  $csvLine[] = $r['started_at'] ?: 'N/A';
        if (in_array('submit', $selected_cols)) $csvLine[] = $r['submitted_at'] ?: 'Pending';
        if (in_array('score', $selected_cols))  $csvLine[] = ($r['score'] !== null) ? $r['score'] : 'N/A';
        if (in_array('total', $selected_cols))  $csvLine[] = $totMarks;
        if (in_array('pct', $selected_cols))    $csvLine[] = ($r['score'] !== null) ? $pct . '%' : 'N/A';
        if (in_array('status', $selected_cols)) $csvLine[] = $r['sync_status'];

        fputcsv($out, $csvLine);
    }
    fclose($out);
    exit;
}

// Fetch Candidate Results & Telemetry Breakdown
$candidates = [];
$analytics_error = '';
$total_attempts = 0;
$total_submissions = 0;
$active_sessions = 0;
$score_sum = 0;
$highest_score = 0;
$lowest_score = 999999;
$passed_count = 0;

// Score distribution brackets: [0-39], [40-59], [60-79], [80-100]
$score_dist = ['0-39' => 0, '40-59' => 0, '60-79' => 0, '80-100' => 0];

if ($exam) {
    try {
        $candSql = "
            SELECT 
                u.user_id,
                COALESCE(u.reg_no, u.username) as reg_no,
                COALESCE(u.full_name, u.username) as student_name,
                COALESCE(u.class_section, u.class, 'General') as cohort,
                sr.result_id,
                sr.score,
                sr.total_marks,
                sr.submitted_at,
                sa.started_at,
                aes.session_id,
                aes.last_active,
                CASE 
                    WHEN sr.submitted_at IS NOT NULL THEN 'Completed'
                    WHEN aes.session_id IS NOT NULL AND TIMESTAMPDIFF(SECOND, aes.last_active, NOW()) < 90 THEN 'Live Active'
                    WHEN sa.started_at IS NOT NULL THEN 'Disconnected'
                    ELSE 'Not Started'
                END as sync_status
            FROM users u
            LEFT JOIN student_results sr ON u.user_id = sr.student_id AND sr.exam_id = :eid1
            LEFT JOIN student_attempts sa ON u.user_id = sa.student_id AND sa.exam_id = :eid2
            LEFT JOIN active_exam_sessions aes ON u.user_id = aes.student_id AND aes.exam_id = :eid3
            WHERE (sr.result_id IS NOT NULL OR sa.attempt_id IS NOT NULL OR aes.session_id IS NOT NULL)
            ORDER BY sr.submitted_at DESC, sa.started_at DESC
        ";
        $candStmt = $pdo->prepare($candSql);
        $candStmt->execute([':eid1' => $target_exam_id, ':eid2' => $target_exam_id, ':eid3' => $target_exam_id]);
        $candidates = $candStmt->fetchAll();

        $totMarksForCalc = floatval($exam['calculated_total_marks'] > 0 ? $exam['calculated_total_marks'] : 100);

        foreach ($candidates as $c) {
            $total_attempts++;
            if ($c['sync_status'] === 'Completed') {
                $total_submissions++;
                $sc = floatval($c['score']);
                $score_sum += $sc;
                if ($sc > $highest_score) $highest_score = $sc;
                if ($sc < $lowest_score)  $lowest_score = $sc;

                $rowTotal = floatval($c['total_marks']) > 0 ? floatval($c['total_marks']) : $totMarksForCalc;
                $pct = ($rowTotal > 0) ? ($sc / $rowTotal) * 100 : 0;
                if ($pct >= 40) $passed_count++;

                if ($pct < 40)       $score_dist['0-39']++;
                elseif ($pct < 60)   $score_dist['40-59']++;
                elseif ($pct < 80)   $score_dist['60-79']++;
                else                 $score_dist['80-100']++;
            } elseif ($c['sync_status'] === 'Live Active') {
                $active_sessions++;
            }
        }
        if ($total_submissions === 0 || $lowest_score >= 999999) $lowest_score = 0;
    } catch (PDOException $e) {
        error_log("Error fetching candidates analytics for exam " . $target_exam_id . ": " . $e->getMessage());
        $analytics_error = 'Candidate analytics could not be loaded (database query failed). Check the PHP error log.';
        $candidates = [];
    }
}

$avg_score = ($total_submissions > 0) ? round($score_sum / $total_submissions, 1) : 0;
$pass_rate = ($total_submissions > 0) ? round(($passed_count / $total_submissions) * 100, 1) : 0;

// Fetch Time-Velocity metrics (Daily, Weekly, Monthly, Yearly completion counts)
$dailyVelocity = [];
$weeklyVelocity = [];
$monthlyVelocity = [];
$yearlyVelocity = [];

if ($exam) {
    try {
        // Daily (Last 14 days)
        $dStmt = $pdo->prepare("
            SELECT DATE(submitted_at) as period, COUNT(*) as cnt 
            FROM student_results 
            WHERE exam_id = :eid AND submitted_at IS NOT NULL
            GROUP BY DATE(submitted_at) 
            ORDER BY period ASC LIMIT 14
        ");
        $dStmt->execute([':eid' => $target_exam_id]);
        $dailyVelocity = $dStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Weekly (Last 8 weeks)
        $wStmt = $pdo->prepare("
            SELECT CONCAT('Wk ', WEEK(submitted_at), ' (', YEAR(submitted_at), ')') as period, COUNT(*) as cnt 
            FROM student_results 
            WHERE exam_id = :eid AND submitted_at IS NOT NULL
            GROUP BY YEAR(submitted_at), WEEK(submitted_at)
            ORDER BY MIN(submitted_at) ASC LIMIT 8
        ");
        $wStmt->execute([':eid' => $target_exam_id]);
        $weeklyVelocity = $wStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Monthly
        $mStmt = $pdo->prepare("
            SELECT DATE_FORMAT(submitted_at, '%b %Y') as period, COUNT(*) as cnt 
            FROM student_results 
            WHERE exam_id = :eid AND submitted_at IS NOT NULL
            GROUP BY YEAR(submitted_at), MONTH(submitted_at)
            ORDER BY MIN(submitted_at) ASC LIMIT 12
        ");
        $mStmt->execute([':eid' => $target_exam_id]);
        $monthlyVelocity = $mStmt->fetchAll(PDO::FETCH_KEY_PAIR);

        // Yearly
        $yStmt = $pdo->prepare("
            SELECT YEAR(submitted_at) as period, COUNT(*) as cnt 
            FROM student_results 
            WHERE exam_id = :eid AND submitted_at IS NOT NULL
            GROUP BY YEAR(submitted_at)
            ORDER BY period ASC
        ");
        $yStmt->execute([':eid' => $target_exam_id]);
        $yearlyVelocity = $yStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        error_log("Error fetching velocity metrics for exam " . $target_exam_id . ": " . $e->getMessage());
        if ($analytics_error === '') $analytics_error = 'Completion-velocity charts could not be loaded (database query failed). Check the PHP error log.';
    }
}

// Unique cohorts from candidates list for filter modal
$cohortOptions = array_values(array_unique(array_filter(array_column($candidates, 'cohort'))));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Deep-Dive Exam Analytics & Velocity - ChronosExam</title>
    <!-- Bootstrap CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <!-- Chronos SaaS Theme -->
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
    <style>
        .assessment-header-toolbar {
            position: relative !important;
            z-index: 10 !important;
            overflow: visible !important;
        }
        .assessment-header-toolbar .dropdown {
            overflow: visible !important;
            position: relative;
        }
        .assessment-header-toolbar .dropdown-menu {
            position: absolute !important;
            z-index: 1060 !important;
        }
        .overview-kpi-row, .analytics-stat-card {
            position: relative;
            z-index: 1;
        }
    </style>
    <script>
        (function() {
            var t = localStorage.getItem('chronos_theme');
            if (t && t !== 'signature') {
                document.documentElement.setAttribute('data-theme', t);
            }
        })();
    </script>
</head>
<body>

    <!-- TOP NAVIGATION (HIDDEN ON PRINT) -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm px-4 py-2.5 sticky-top no-print">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="<?php echo ($current_role === 'admin') ? 'admin_dashboard.php' : 'teacher_dashboard.php'; ?>">
                <div class="brand-badge" style="width: 32px; height: 32px; font-size: 1.1rem;">C</div>
                <span>Chronos<span class="text-emerald">Exam</span> Analytics</span>
            </a>

            <div class="d-flex align-items-center gap-3">
                <a href="<?php echo ($current_role === 'admin') ? 'admin_exams.php' : 'my_exams.php'; ?>" class="btn btn-sm btn-outline-secondary d-flex align-items-center gap-1">
                    <i class="bi bi-arrow-left"></i> Back to Catalog
                </a>

                <!-- THEME SWITCHER -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Emerald</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('signature')"><i class="bi bi-shield-fill-check text-emerald me-1"></i> Signature Emerald</button></li>
                        <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('light')"><i class="bi bi-sun-fill text-warning me-1"></i> Light Mode</button></li>
                        <li><button class="dropdown-item rounded-2 py-2 small" onclick="setTheme('dark')"><i class="bi bi-moon-stars-fill text-info me-1"></i> Dark Mode</button></li>
                    </ul>
                </div>

                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <!-- MAIN CONTAINER -->
    <div class="container-fluid px-4 py-4 py-md-5">

        <!-- ASSESSMENT SELECTOR & ACTIONS HEADER -->
        <div class="card card-modern p-4 mb-4 assessment-header-toolbar" style="position: relative !important; z-index: 10 !important; overflow: visible !important;">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3" style="overflow: visible !important;">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-emerald bg-opacity-10 text-emerald border border-emerald border-opacity-25 px-2.5 py-1 fw-bold">
                            <i class="bi bi-cpu-fill me-1"></i> Time-Bank & Real-Time Telemetry Engine
                        </span>
                        <?php if ($exam): ?>
                            <span class="badge bg-secondary"><?php echo htmlspecialchars($exam['exam_code']); ?></span>
                        <?php endif; ?>
                    </div>
                    <h2 class="fw-bold mb-1">
                        <i class="bi bi-bar-chart-line-fill text-emerald me-2"></i>
                        <?php echo $exam ? htmlspecialchars($exam['title']) : 'No Assessment Selected'; ?>
                    </h2>
                    <p class="text-muted small mb-0">
                        Instructor: <strong><?php echo $exam ? htmlspecialchars($exam['teacher_name']) : 'N/A'; ?></strong> | 
                        Subject: <strong><?php echo $exam ? htmlspecialchars($exam['subject']) : 'N/A'; ?></strong> | 
                        Cohort: <strong><?php echo $exam ? htmlspecialchars($exam['class_assigned'] ?: 'All Cohorts') : 'N/A'; ?></strong>
                    </p>
                </div>

                <!-- CONTROLS & EXPORT BUTTONS (HIDDEN ON PRINT) -->
                <div class="d-flex flex-wrap align-items-center gap-2 no-print" style="overflow: visible !important; position: relative;">
                    <!-- ASSESSMENT SELECTOR DROPDOWN -->
                    <div class="dropdown" style="overflow: visible !important; position: relative;">
                        <button class="btn btn-outline-secondary dropdown-toggle fw-bold" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-journals me-1"></i> Switch Assessment
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-4 p-2" style="position: absolute !important; z-index: 1060 !important; max-height: 350px; overflow-y: auto; min-width: 280px;">
                            <li class="dropdown-header small fw-bold text-uppercase">Select Assessment to Inspect</li>
                            <?php foreach ($available_exams as $ae): ?>
                                <li>
                                    <a class="dropdown-item rounded-3 py-2 small <?php echo ($ae['exam_id'] == $target_exam_id) ? 'active bg-emerald text-white' : ''; ?>" href="exam_advanced_analytics.php?exam_id=<?php echo $ae['exam_id']; ?>">
                                        <div class="fw-bold"><?php echo htmlspecialchars($ae['title']); ?></div>
                                        <small class="text-muted d-block"><?php echo htmlspecialchars($ae['exam_code']); ?> • <?php echo htmlspecialchars($ae['subject']); ?></small>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>

                    <!-- SELECTIVE EXPORT MODAL TRIGGER -->
                    <button type="button" class="btn btn-emerald fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#selectiveExportModal">
                        <i class="bi bi-file-earmark-spreadsheet me-1"></i> Selective Export
                    </button>

                    <!-- PRINT BUTTON -->
                    <button type="button" class="btn btn-outline-primary fw-bold" onclick="window.print()">
                        <i class="bi bi-printer-fill me-1"></i> Print Sanitized Report
                    </button>
                </div>
            </div>
        </div>

        <?php if ($exam): ?>

            <?php if ($analytics_error !== ''): ?>
                <div class="alert alert-danger d-flex align-items-center gap-2 no-print" role="alert">
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <div><?php echo htmlspecialchars($analytics_error); ?></div>
                </div>
            <?php endif; ?>

            <!-- OVERVIEW KPI METRIC CARDS -->
            <div class="row g-3 mb-4 overview-kpi-row" style="position: relative; z-index: 1;">
                <div class="col-md-3 col-sm-6">
                    <div class="card card-modern p-3 h-100 border-start border-4 border-primary">
                        <div class="text-muted small fw-bold text-uppercase">Total Examinees</div>
                        <div class="fs-3 fw-bold text-dark mt-1"><?php echo $total_attempts; ?></div>
                        <small class="text-muted"><?php echo $total_submissions; ?> Completed • <?php echo $active_sessions; ?> Live</small>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6">
                    <div class="card card-modern p-3 h-100 border-start border-4 border-success">
                        <div class="text-muted small fw-bold text-uppercase">Pass Rate</div>
                        <div class="fs-3 fw-bold text-success mt-1"><?php echo $pass_rate; ?>%</div>
                        <small class="text-muted"><?php echo $passed_count; ?> passed / <?php echo $total_submissions; ?> submitted</small>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6">
                    <div class="card card-modern p-3 h-100 border-start border-4 border-info">
                        <div class="text-muted small fw-bold text-uppercase">Avg System Score</div>
                        <div class="fs-3 fw-bold text-info mt-1"><?php echo $avg_score; ?> <span class="fs-6 text-muted">/ <?php echo $exam['calculated_total_marks']; ?></span></div>
                        <small class="text-muted">High: <?php echo $highest_score; ?> • Low: <?php echo $lowest_score; ?></small>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6">
                    <div class="card card-modern p-3 h-100 border-start border-4 border-warning">
                        <div class="text-muted small fw-bold text-uppercase">Sync Status</div>
                        <div class="fs-3 fw-bold text-warning mt-1">
                            <?php echo ($total_attempts > 0) ? round(($total_submissions / $total_attempts) * 100, 1) : 100; ?>%
                        </div>
                        <small class="text-muted">Synchronized submissions</small>
                    </div>
                </div>
            </div>

            <!-- TIME-VELOCITY METRICS & SCORE DISTRIBUTION CHARTS -->
            <div class="row g-4 mb-4">
                <!-- TIME-VELOCITY COMPLETION CHART -->
                <div class="col-lg-8">
                    <div class="card card-modern p-4 h-100">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                            <div>
                                <h5 class="fw-bold mb-0"><i class="bi bi-speedometer text-emerald me-2"></i>Time-Velocity Completion Trends</h5>
                                <small class="text-muted">Submission throughput counts across selected temporal intervals</small>
                            </div>
                            <div class="btn-group btn-group-sm no-print" role="group">
                                <button type="button" class="btn btn-outline-secondary active" id="btnVelDaily" onclick="setVelPeriod('daily')">Daily</button>
                                <button type="button" class="btn btn-outline-secondary" id="btnVelWeekly" onclick="setVelPeriod('weekly')">Weekly</button>
                                <button type="button" class="btn btn-outline-secondary" id="btnVelMonthly" onclick="setVelPeriod('monthly')">Monthly</button>
                                <button type="button" class="btn btn-outline-secondary" id="btnVelYearly" onclick="setVelPeriod('yearly')">Yearly</button>
                            </div>
                        </div>
                        <div style="height: 280px; position: relative;">
                            <canvas id="velocityChart"></canvas>
                        </div>
                    </div>
                </div>

                <!-- SCORE DISTRIBUTION HISTOGRAM -->
                <div class="col-lg-4">
                    <div class="card card-modern p-4 h-100">
                        <h5 class="fw-bold mb-1"><i class="bi bi-pie-chart-fill text-primary me-2"></i>Score Distribution</h5>
                        <small class="text-muted d-block mb-3">Candidate mastery histogram</small>
                        <div style="height: 260px; position: relative;">
                            <canvas id="scoreDistChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ATTENDANCE TIMESTAMPS & TELEMETRY BREAKDOWN TABLE -->
            <div class="card card-modern p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
                    <div>
                        <h5 class="fw-bold mb-0"><i class="bi bi-people-fill text-emerald me-2"></i>Candidate Telemetry & Attendance Timestamps</h5>
                        <small class="text-muted">Real-time synchronization logs and performance breakdown</small>
                    </div>
                    <div class="no-print">
                        <input type="text" id="candidateSearch" class="form-control form-control-sm" placeholder="Search by Reg No, Name, or Cohort...">
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" id="candidateTelemetryTable">
                        <thead>
                            <tr>
                                <th class="px-3 py-3">Register No</th>
                                <th class="px-3 py-3">Candidate Name</th>
                                <th class="px-3 py-3">Cohort</th>
                                <th class="px-3 py-3">Attendance (Start)</th>
                                <th class="px-3 py-3">Submission Timestamp</th>
                                <th class="px-3 py-3 text-center">Score / Total</th>
                                <th class="px-3 py-3 text-center">Percentage</th>
                                <th class="px-3 py-3 text-end">Sync Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($candidates) > 0): ?>
                                <?php foreach ($candidates as $c): 
                                    $totMarks = floatval($c['total_marks'] ?: $exam['calculated_total_marks']);
                                    $pct = ($totMarks > 0 && $c['score'] !== null) ? round((floatval($c['score']) / $totMarks) * 100, 1) : null;
                                ?>
                                    <tr class="cand-row">
                                        <td class="px-3 py-3 fw-bold text-primary cand-reg"><?php echo htmlspecialchars($c['reg_no']); ?></td>
                                        <td class="px-3 py-3 fw-semibold text-dark cand-name"><?php echo htmlspecialchars($c['student_name']); ?></td>
                                        <td class="px-3 py-3">
                                            <span class="badge bg-secondary-subtle text-secondary border cand-cohort"><?php echo htmlspecialchars($c['cohort']); ?></span>
                                        </td>
                                        <td class="px-3 py-3 small text-muted">
                                            <?php echo $c['started_at'] ? date('d M Y, h:i:s A', strtotime($c['started_at'])) : '<span class="fst-italic text-muted">Not Recorded</span>'; ?>
                                        </td>
                                        <td class="px-3 py-3 small">
                                            <?php if ($c['submitted_at']): ?>
                                                <span class="text-emerald fw-bold"><i class="bi bi-check2-circle me-1"></i><?php echo date('d M Y, h:i:s A', strtotime($c['submitted_at'])); ?></span>
                                            <?php else: ?>
                                                <span class="text-warning fst-italic"><i class="bi bi-hourglass-split me-1"></i>In-Progress / Pending</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-3 text-center fw-bold">
                                            <?php echo ($c['score'] !== null) ? $c['score'] . ' / ' . $totMarks : '-'; ?>
                                        </td>
                                        <td class="px-3 py-3 text-center">
                                            <?php if ($pct !== null): ?>
                                                <span class="badge <?php echo ($pct >= 40) ? 'bg-success' : 'bg-danger'; ?> px-2 py-1">
                                                    <?php echo $pct; ?>%
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary">Pending</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-3 py-3 text-end">
                                            <?php if ($c['sync_status'] === 'Completed'): ?>
                                                <span class="badge bg-emerald"><i class="bi bi-cloud-check-fill me-1"></i> Synced</span>
                                            <?php elseif ($c['sync_status'] === 'Live Active'): ?>
                                                <span class="badge bg-warning text-dark"><i class="bi bi-broadcast me-1"></i> Live</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i> <?php echo htmlspecialchars($c['sync_status']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-5">No examinee attempts recorded for this assessment yet.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- SELECTIVE EXPORT MODAL -->
            <div class="modal fade no-print" id="selectiveExportModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content rounded-4 border-0 shadow-lg">
                        <div class="modal-header border-0 pb-0 px-4 pt-4">
                            <h5 class="fw-bold mb-0"><i class="bi bi-file-earmark-spreadsheet text-emerald me-2"></i>Selective Data Export</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <form action="exam_advanced_analytics.php" method="GET">
                            <input type="hidden" name="action" value="export_csv">
                            <input type="hidden" name="exam_id" value="<?php echo $target_exam_id; ?>">

                            <div class="modal-body p-4">
                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-uppercase">Filter by Cohort / Batch</label>
                                    <select name="export_cohort" class="form-select">
                                        <option value="">All Cohorts (Full Institutional Dataset)</option>
                                        <?php foreach ($cohortOptions as $cOpt): ?>
                                            <option value="<?php echo htmlspecialchars($cOpt); ?>"><?php echo htmlspecialchars($cOpt); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold text-uppercase d-block">Select Columns to Include</label>
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="reg" id="colReg" checked>
                                                <label class="form-check-label small" for="colReg">Register No</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="name" id="colName" checked>
                                                <label class="form-check-label small" for="colName">Candidate Name</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="class" id="colClass" checked>
                                                <label class="form-check-label small" for="colClass">Class / Batch</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="start" id="colStart" checked>
                                                <label class="form-check-label small" for="colStart">Attendance Time</label>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="submit" id="colSubmit" checked>
                                                <label class="form-check-label small" for="colSubmit">Submission Time</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="score" id="colScore" checked>
                                                <label class="form-check-label small" for="colScore">Score Obtained</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="total" id="colTotal" checked>
                                                <label class="form-check-label small" for="colTotal">Total Marks</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="pct" id="colPct" checked>
                                                <label class="form-check-label small" for="colPct">Percentage (%)</label>
                                            </div>
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="cols[]" value="status" id="colStatus" checked>
                                                <label class="form-check-label small" for="colStatus">Sync Status</label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="modal-footer border-0 px-4 pb-4">
                                <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-emerald px-4 fw-bold shadow-sm">
                                    <i class="bi bi-download me-1"></i> Generate Export CSV
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <div class="card card-modern text-center py-5">
                <i class="bi bi-exclamation-circle text-muted display-4 mb-3"></i>
                <h4 class="fw-bold">No Examination Selected</h4>
                <p class="text-muted small">Please select an assessment from your catalog to view deep-dive analytics.</p>
            </div>
        <?php endif; ?>

    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <?php if ($exam): ?>
    <script>
        // Data for Time-Velocity Charts
        const velocityDatasets = {
            daily: {
                labels: <?php echo json_encode(array_keys($dailyVelocity)); ?>,
                data: <?php echo json_encode(array_values($dailyVelocity)); ?>
            },
            weekly: {
                labels: <?php echo json_encode(array_keys($weeklyVelocity)); ?>,
                data: <?php echo json_encode(array_values($weeklyVelocity)); ?>
            },
            monthly: {
                labels: <?php echo json_encode(array_keys($monthlyVelocity)); ?>,
                data: <?php echo json_encode(array_values($monthlyVelocity)); ?>
            },
            yearly: {
                labels: <?php echo json_encode(array_keys($yearlyVelocity)); ?>,
                data: <?php echo json_encode(array_values($yearlyVelocity)); ?>
            }
        };

        // Fallback default if empty
        if (velocityDatasets.daily.labels.length === 0) {
            velocityDatasets.daily.labels = ['Today'];
            velocityDatasets.daily.data = [<?php echo $total_submissions; ?>];
        }

        const vCtx = document.getElementById('velocityChart')?.getContext('2d');
        let velChart = null;

        if (vCtx) {
            velChart = new Chart(vCtx, {
                type: 'line',
                data: {
                    labels: velocityDatasets.daily.labels,
                    datasets: [{
                        label: 'Completed Submissions',
                        data: velocityDatasets.daily.data,
                        borderColor: '#10b981',
                        backgroundColor: 'rgba(16, 185, 129, 0.1)',
                        fill: true,
                        tension: 0.35,
                        pointBackgroundColor: '#10b981',
                        pointRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: { precision: 0 }
                        }
                    }
                }
            });
        }

        function setVelPeriod(period) {
            ['Daily', 'Weekly', 'Monthly', 'Yearly'].forEach(p => {
                const b = document.getElementById('btnVel' + p);
                if (b) b.classList.remove('active');
            });
            document.getElementById('btnVel' + period.charAt(0).toUpperCase() + period.slice(1))?.classList.add('active');

            if (velChart && velocityDatasets[period]) {
                velChart.data.labels = velocityDatasets[period].labels.length ? velocityDatasets[period].labels : ['No Data'];
                velChart.data.datasets[0].data = velocityDatasets[period].data.length ? velocityDatasets[period].data : [0];
                velChart.update();
            }
        }

        // Score Distribution Histogram
        const sCtx = document.getElementById('scoreDistChart')?.getContext('2d');
        if (sCtx) {
            new Chart(sCtx, {
                type: 'bar',
                data: {
                    labels: ['0-39% (Fail)', '40-59% (Pass)', '60-79% (Merit)', '80-100% (Distinction)'],
                    datasets: [{
                        label: 'Candidate Count',
                        data: [
                            <?php echo $score_dist['0-39']; ?>,
                            <?php echo $score_dist['40-59']; ?>,
                            <?php echo $score_dist['60-79']; ?>,
                            <?php echo $score_dist['80-100']; ?>
                        ],
                        backgroundColor: ['#ef4444', '#f59e0b', '#3b82f6', '#10b981'],
                        borderRadius: 6
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: { legend: { display: false } },
                    scales: {
                        y: { beginAtZero: true, ticks: { precision: 0 } }
                    }
                }
            });
        }

        // Real-Time Table Filter
        document.getElementById('candidateSearch')?.addEventListener('input', function() {
            const q = this.value.toLowerCase().trim();
            const rows = document.querySelectorAll('#candidateTelemetryTable tbody tr.cand-row');
            rows.forEach(r => {
                const reg = r.querySelector('.cand-reg')?.textContent.toLowerCase() || '';
                const name = r.querySelector('.cand-name')?.textContent.toLowerCase() || '';
                const cohort = r.querySelector('.cand-cohort')?.textContent.toLowerCase() || '';
                if (!q || reg.includes(q) || name.includes(q) || cohort.includes(q)) {
                    r.style.display = '';
                } else {
                    r.style.display = 'none';
                }
            });
        });
    </script>
    <?php endif; ?>
</body>
</html>
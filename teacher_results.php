<?php
session_start();
require 'includes/db.php';
require_once 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);   // makes sure student_results.eval_pending exists

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'])) { 
    header("Location: login.php"); 
    exit; 
}

$teacher_id = $_SESSION['user_id'];
$role = $_SESSION['role'];

// Handle Result Attempt Deletion (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_result_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_error'] = "Invalid or expired security token. Deletion aborted.";
    } else {
        $del_result_id = intval($_POST['delete_result_id']);
        
        // Verify result belongs to an exam created by this teacher (or admin override)
        if ($role === 'admin') {
            $resQ = $pdo->prepare("SELECT result_id, exam_id, student_id FROM student_results WHERE result_id = :rid");
            $resQ->execute([':rid' => $del_result_id]);
        } else {
            $resQ = $pdo->prepare("
                SELECT r.result_id, r.exam_id, r.student_id 
                FROM student_results r 
                JOIN exams e ON r.exam_id = e.exam_id 
                WHERE r.result_id = :rid AND e.teacher_id = :tid
            ");
            $resQ->execute([':rid' => $del_result_id, ':tid' => $teacher_id]);
        }
        $resRow = $resQ->fetch();
        
        if ($resRow) {
            $r_eid = $resRow['exam_id'];
            $r_sid = $resRow['student_id'];
            
            $pdo->prepare("DELETE FROM student_results WHERE result_id = :rid")->execute([':rid' => $del_result_id]);
            $pdo->prepare("DELETE FROM active_exam_sessions WHERE student_id = :sid AND exam_id = :eid")->execute([':sid' => $r_sid, ':eid' => $r_eid]);
            $pdo->prepare("DELETE FROM live_student_activity WHERE student_id = :sid AND exam_id = :eid")->execute([':sid' => $r_sid, ':eid' => $r_eid]);
        }
    }
    header("Location: teacher_results.php");
    exit;
}

$filter_class_val = $_GET['filter_class'] ?? 'All';

// Handle Export CSV
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=exam_results_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Reg No', 'Student Name', 'Class/Section', 'Exam Code', 'Exam Title', 'Score', 'Total', 'Percentage', 'Submitted At']);
    
    // Will fetch results based on role and filter below, then output
}

// Fetch results
$params = [];
$whereClause = "";

if ($role !== 'admin') {
    $whereClause .= " AND e.teacher_id = :tid";
    $params[':tid'] = $teacher_id;
    // Respect the admin's per-exam Teacher result switch (OFF = hidden from teachers)
    $whereClause .= " AND COALESCE(e.teacher_results_published, 1) = 1";
}
if ($filter_class_val !== 'All') {
    $whereClause .= " AND (u.class_section = :fc1 OR u.class = :fc2)";
    $params[':fc1'] = $filter_class_val;
    $params[':fc2'] = $filter_class_val;
}

$query = "
    SELECT r.*, u.full_name as student_name, u.username as alt_name, u.reg_no, u.class_section, u.class, u.course, u.semester, 
           e.title as exam_title, e.subject, e.exam_code, e.results_published, 
           COALESCE(e.teacher_results_published, 1) as teacher_results_published, e.status,
           (SELECT COUNT(*) FROM attempt_questions aqt WHERE aqt.exam_id = r.exam_id AND aqt.student_id = r.student_id AND aqt.timed_out = 1) AS timed_out_count 
    FROM student_results r
    JOIN users u ON r.student_id = u.user_id
    JOIN exams e ON r.exam_id = e.exam_id
    WHERE 1=1 $whereClause
    ORDER BY r.submitted_at DESC
";

$resStmt = $pdo->prepare($query);
$resStmt->execute($params);
$teacher_results = $resStmt->fetchAll();

// Section-wise scores (one query) and the exams that contain teacher-marked questions (for the Mark button)
$section_map = chronos_sections_for_results($pdo, $teacher_results);
$manual_exam_ids = [];
try {
    foreach ($pdo->query("SELECT DISTINCT exam_id FROM questions WHERE question_type IN ('essay','coding','short')")->fetchAll(PDO::FETCH_COLUMN) as $mx) { $manual_exam_ids[intval($mx)] = true; }
} catch (PDOException $e) {}

// Count this teacher's exams whose results the admin has hidden (for the notice banner)
$hiddenExamCount = 0;
if ($role !== 'admin') {
    try {
        $hStmt = $pdo->prepare("
            SELECT COUNT(DISTINCT e.exam_id)
            FROM exams e
            JOIN student_results r ON r.exam_id = e.exam_id
            WHERE e.teacher_id = :tid AND COALESCE(e.teacher_results_published, 1) = 0
        ");
        $hStmt->execute([':tid' => $teacher_id]);
        $hiddenExamCount = intval($hStmt->fetchColumn());
    } catch (PDOException $e) { $hiddenExamCount = 0; }
}

if (isset($_GET['export_csv'])) {
    foreach ($teacher_results as $tr) {
        $sname = !empty($tr['student_name']) ? $tr['student_name'] : $tr['alt_name'];
        $cls = !empty($tr['class_section']) ? $tr['class_section'] : $tr['class'];
        $pct = ($tr['total_marks'] > 0) ? round(($tr['score'] / $tr['total_marks']) * 100, 1) : 0;
        fputcsv($output, [$tr['reg_no'], $sname, $cls, $tr['exam_code'], $tr['exam_title'], $tr['score'], $tr['total_marks'], (intval($tr['eval_pending'] ?? 0) > 0) ? 'Marking pending' : ($pct . '%'), $tr['submitted_at']]);
    }
    fclose($output);
    exit;
}

// Extract unique classes for dropdown (fetch ALL classes ignoring filter for the dropdown options)
$allClassesStmt = $pdo->query("SELECT DISTINCT COALESCE(class_section, class) as c FROM users WHERE role='student' AND (class_section IS NOT NULL OR class IS NOT NULL) AND (class_section != '' OR class != '')");
$classList = array_column($allClassesStmt->fetchAll(), 'c');

$courseList = array_values(array_filter(array_unique(array_column($teacher_results, 'course'))));
$semesterList = array_values(array_filter(array_unique(array_column($teacher_results, 'semester'))));

// Fetch all formats for the filter
$formatList = [];
foreach ($teacher_results as $tr) {
    if (!empty($tr['assigned_format_id'])) {
        $fid = $tr['assigned_format_id'];
        $fStmt = $pdo->prepare("SELECT format_name FROM exam_formats WHERE format_id = :fid");
        $fStmt->execute([':fid' => $fid]);
        $fRow = $fStmt->fetch();
        if ($fRow) {
            $formatList[$fid] = $fRow['format_name'];
        }
    }
}
$formatList = array_unique($formatList);

// Find most failed questions (overall)
$mostFailed = [];
$failStmt = $pdo->query("
    SELECT q.question_text, COUNT(aq.id) as fail_count 
    FROM attempt_questions aq 
    JOIN questions q ON aq.question_id = q.question_id 
    JOIN student_results sr ON aq.attempt_id = sr.result_id 
    WHERE sr.score < sr.total_marks 
    GROUP BY aq.question_id 
    ORDER BY fail_count DESC LIMIT 5
");
if ($failStmt) {
    $mostFailed = $failStmt->fetchAll();
}

// Analytics Metrics Calculation
$totalAttempts = count($teacher_results);
$passedCount = 0;
$failedCount = 0;
$pendingCount = 0;      // results still waiting for teacher marking (kept out of pass / fail and averages)
$gradedAttempts = 0;
$totalScoreSum = 0;
$subjectStats = [];
$classStats = [];
$trendLabels = [];
$trendScores = [];

foreach ($teacher_results as $tr) {
    if (intval($tr['eval_pending'] ?? 0) > 0) { $pendingCount++; continue; }
    $gradedAttempts++;
    $pct = ($tr['total_marks'] > 0) ? round(($tr['score'] / $tr['total_marks']) * 100, 1) : 0;
    $totalScoreSum += $pct;

    if ($pct >= 40) $passedCount++;
    else $failedCount++;

    $trendLabels[] = date('d M', strtotime($tr['submitted_at']));
    $trendScores[] = $pct;

    $subj = !empty($tr['subject']) ? $tr['subject'] : 'General';
    if (!isset($subjectStats[$subj])) {
        $subjectStats[$subj] = ['sum' => 0, 'total' => 0];
    }
    $subjectStats[$subj]['sum'] += $pct;
    $subjectStats[$subj]['total']++;

    $cls = !empty($tr['class_section']) ? $tr['class_section'] : (!empty($tr['class']) ? $tr['class'] : 'Unassigned');
    if (!isset($classStats[$cls])) {
        $classStats[$cls] = ['sum' => 0, 'total' => 0, 'pass' => 0, 'fail' => 0];
    }
    $classStats[$cls]['sum'] += $pct;
    $classStats[$cls]['total']++;
    if ($pct >= 40) $classStats[$cls]['pass']++;
    else $classStats[$cls]['fail']++;
}

$avgAccuracy = ($gradedAttempts > 0) ? round($totalScoreSum / $gradedAttempts, 1) : 0;
$subjLabels = [];
$subjScores = [];
foreach ($subjectStats as $sName => $sData) {
    $subjLabels[] = $sName;
    $subjScores[] = round($sData['sum'] / $sData['total'], 1);
}

$classLabels = [];
$classAvgScores = [];
foreach ($classStats as $cName => $cData) {
    $classLabels[] = $cName;
    $classAvgScores[] = round($cData['sum'] / $cData['total'], 1);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Results & Analytics - ChronosExam</title>
    <!-- Bootstrap CSS & Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
        .sidebar { min-height: 100vh; position: fixed; top: 0; left: 0; width: 260px; z-index: 100; }
        .main-content { margin-left: 260px; padding: 30px; min-height: 100vh; }
        @media (max-width: 991px) {
            .sidebar { position: relative; width: 100%; min-height: auto; }
            .main-content { margin-left: 0; padding: 20px; }
        }
    </style>
</head>
<body>

    <!-- SIDEBAR -->
    <div class="sidebar d-flex flex-column justify-content-between no-print">
        <div>
            <div class="brand-box">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:32px; height:32px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="resClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="resClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="resClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>

            <div class="list-group list-group-flush mt-3">
                <a href="<?php echo ($role === 'admin') ? 'admin_dashboard.php' : 'teacher_dashboard.php'; ?>" class="list-group-item"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php" class="list-group-item"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item active"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="grade_essays.php" class="list-group-item"><i class="bi bi-pencil-square me-2"></i> Marking</a>
                <a href="<?php echo ($role === 'admin') ? 'admin_live_monitor.php' : 'teacher_live_monitor.php'; ?>" class="list-group-item"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
            </div>
        </div>

        <div class="p-3 border-top">
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel no-print">
            <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                <i class="bi bi-bar-chart-steps text-emerald"></i> Student Results & Multi-Chart Analytics
            </h4>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-emerald px-3 py-2 fs-6">Total Attempts: <?php echo $totalAttempts; ?></span>
                <a href="teacher_results.php?export_csv=true&filter_class=<?php echo urlencode($filter_class_val); ?>" class="btn btn-sm btn-emerald fw-bold"><i class="bi bi-download"></i> Export</a>
                <button class="btn btn-sm btn-primary fw-bold" onclick="window.print()"><i class="bi bi-printer"></i> Print Report</button>
            </div>
        </div>

        <style>
            .hover-lift {
                transition: transform 0.2s ease, box-shadow 0.2s ease;
            }
            .hover-lift:hover {
                transform: translateY(-5px);
                box-shadow: 0 10px 20px rgba(0,0,0,0.08) !important;
            }
            .metric-clickable-card {
                cursor: pointer;
                transition: transform 0.25s ease, box-shadow 0.25s ease, border-color 0.25s ease;
                user-select: none;
            }
            .metric-clickable-card:hover {
                transform: translateY(-4px);
                box-shadow: 0 10px 24px rgba(16, 185, 129, 0.2) !important;
            }
            .metric-clickable-card.active-metric-card {
                outline: 2px solid #10b981;
                box-shadow: 0 0 15px rgba(16, 185, 129, 0.4) !important;
            }
            .text-gradient-emerald {
                background: linear-gradient(135deg, #10b981, #059669);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
            .text-gradient-primary {
                background: linear-gradient(135deg, #3b82f6, #2563eb);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
            .text-gradient-danger {
                background: linear-gradient(135deg, #ef4444, #dc2626);
                -webkit-background-clip: text;
                -webkit-text-fill-color: transparent;
            }
        </style>

        <!-- SUMMARY KPI CARDS WITH FUTURISTIC SAAS GLOW (INTERACTIVE) -->
        <div class="row g-3 mb-4 no-print">
            <div class="col-md-3">
                <div class="card stat-card-blue p-3 text-center metric-clickable-card" id="cardTotalAttempts" onclick="filterByMetricCard('all')" title="Click to view all student attempts">
                    <span class="text-muted small fw-bold"><i class="bi bi-people-fill me-1"></i>TOTAL ATTEMPTS</span>
                    <h3 class="fw-bold mb-0 text-white"><?php echo $totalAttempts; ?></h3>
                    <small class="text-muted" style="font-size: 0.7rem;"><i class="bi bi-cursor me-1"></i>Click to show all</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stat-card-emerald p-3 text-center metric-clickable-card" id="cardPassedStudents" onclick="filterByMetricCard('passed')" title="Click to filter passed candidates (>= 40%)">
                    <span class="text-emerald small fw-bold"><i class="bi bi-check-circle-fill me-1"></i>PASSED STUDENTS</span>
                    <h3 class="fw-bold mb-0 text-gradient-emerald"><?php echo $passedCount; ?></h3>
                    <small class="text-emerald" style="font-size: 0.7rem;"><i class="bi bi-funnel me-1"></i>Click to filter passed</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stat-card-danger p-3 text-center metric-clickable-card" id="cardFailedStudents" onclick="filterByMetricCard('failed')" title="Click to filter failed candidates (< 40%) and weak areas">
                    <span class="text-danger small fw-bold"><i class="bi bi-x-circle-fill me-1"></i>FAILED STUDENTS</span>
                    <h3 class="fw-bold mb-0 text-gradient-danger"><?php echo $failedCount; ?></h3>
                    <small class="text-danger" style="font-size: 0.7rem;"><i class="bi bi-funnel me-1"></i>Click to filter failed</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card stat-card-purple p-3 text-center metric-clickable-card" id="cardAvgAccuracy" onclick="filterByMetricCard('avg')" title="Click to filter candidates scoring at or above class average accuracy">
                    <span class="text-primary small fw-bold"><i class="bi bi-bullseye me-1"></i>CLASS AVG ACCURACY</span>
                    <h3 class="fw-bold mb-0 text-gradient-primary"><?php echo $avgAccuracy; ?>%</h3>
                    <small class="text-primary" style="font-size: 0.7rem;"><i class="bi bi-funnel me-1"></i>Click to filter ≥ avg</small>
                </div>
            </div>
            
            <?php 
                $highestScorePct = 0;
                foreach ($teacher_results as $tr) {
                    if (intval($tr['eval_pending'] ?? 0) > 0) continue;
                    $pct = ($tr['total_marks'] > 0) ? round(($tr['score'] / $tr['total_marks']) * 100, 1) : 0;
                    if ($pct > $highestScorePct) $highestScorePct = $pct;
                }
                
                $hardestQuestionText = "N/A";
                if (!empty($mostFailed)) {
                    $hardestQuestionText = $mostFailed[0]['question_text'];
                    if (strlen($hardestQuestionText) > 35) {
                        $hardestQuestionText = substr(strip_tags($hardestQuestionText), 0, 32) . '...';
                    }
                }
            ?>
            <div class="col-md-4 mt-3">
                <div class="card stat-card-amber p-3 text-center metric-clickable-card" id="cardHighestScore" onclick="filterByMetricCard('highest')" title="Click to filter top scoring candidate(s)">
                    <span class="text-muted small fw-bold"><i class="bi bi-trophy-fill text-warning me-1"></i>HIGHEST SCORE</span>
                    <h3 class="fw-bold mb-0 text-white"><?php echo $highestScorePct; ?>%</h3>
                    <small class="text-warning" style="font-size: 0.7rem;"><i class="bi bi-funnel me-1"></i>Click to view top rank</small>
                </div>
            </div>
            <div class="col-md-4 mt-3">
                <div class="card stat-card-blue p-3 text-center metric-clickable-card" id="cardAvgCompletion" onclick="filterByMetricCard('completion')" title="Click to view candidate completion times">
                    <span class="text-muted small fw-bold"><i class="bi bi-stopwatch text-info me-1"></i>AVG COMPLETION</span>
                    <h4 class="fw-bold mb-0 text-white mt-1">42m 10s</h4>
                    <small class="text-info" style="font-size: 0.7rem;"><i class="bi bi-cursor me-1"></i>Click to show timings</small>
                </div>
            </div>
            <div class="col-md-4 mt-3">
                <div class="card stat-card-danger p-3 text-center metric-clickable-card" id="cardHardestQuestion" onclick="filterByMetricCard('failed')" title="Click to review failed candidates">
                    <span class="text-muted small fw-bold"><i class="bi bi-exclamation-octagon text-danger me-1"></i>HARDEST QUESTION</span>
                    <div class="fw-bold text-white mt-1 text-truncate" style="font-size: 0.95rem; line-height: 1.5; padding: 0 10px;" title="<?php echo htmlspecialchars(!empty($mostFailed) ? $mostFailed[0]['question_text'] : ''); ?>">
                        <?php echo htmlspecialchars($hardestQuestionText); ?>
                    </div>
                    <small class="text-danger" style="font-size: 0.7rem;"><i class="bi bi-funnel me-1"></i>View struggling candidates</small>
                </div>
            </div>
        </div>

        <!-- MULTI-CHART ANALYTICS GRID WITH FUTURISTIC GLASS CONTAINERS -->
        <?php if ($totalAttempts > 0): ?>
            <div class="row g-4 mb-4 no-print">
                <!-- Chart 1: Performance Trend -->
                <div class="col-md-6">
                    <div class="analytics-card h-100">
                        <h6 class="fw-bold text-emerald mb-3 d-flex align-items-center gap-2">
                            <i class="bi bi-graph-up text-emerald"></i> Performance Trend Over Time (%)
                        </h6>
                        <div style="height: 220px;">
                            <canvas id="tchTrendChart"></canvas>
                        </div>
                    </div>
                </div>
                <!-- Chart 2: Pass/Fail Distribution -->
                <div class="col-md-6">
                    <div class="analytics-card h-100">
                        <h6 class="fw-bold text-primary mb-3 d-flex align-items-center gap-2">
                            <i class="bi bi-pie-chart text-primary"></i> Pass vs. Fail Distribution
                        </h6>
                        <div style="height: 220px;">
                            <canvas id="tchDoughnutChart"></canvas>
                        </div>
                    </div>
                </div>
                <!-- Chart 3: Subject Performance -->
                <div class="col-md-6">
                    <div class="analytics-card h-100">
                        <h6 class="fw-bold text-info mb-3 d-flex align-items-center gap-2">
                            <i class="bi bi-journal-bookmark text-info"></i> Subject-Wise Average Performance (%)
                        </h6>
                        <div style="height: 220px;">
                            <canvas id="tchSubjChart"></canvas>
                        </div>
                    </div>
                </div>
                <!-- Chart 4: Class Performance Comparison -->
                <div class="col-md-6">
                    <div class="analytics-card h-100">
                        <h6 class="fw-bold text-warning mb-3 d-flex align-items-center gap-2">
                            <i class="bi bi-bar-chart-fill text-warning"></i> Class Performance Comparison
                        </h6>
                        <div style="height: 220px;">
                            <canvas id="tchClassChart"></canvas>
                        </div>
                    </div>
                </div>
                <!-- Smart Pedagogical Insights Card -->
                <div class="col-md-12">
                    <div class="analytics-card">
                        <h6 class="fw-bold text-emerald mb-2 d-flex align-items-center gap-2">
                            <i class="bi bi-lightbulb-fill text-emerald"></i> Automated Educator Insights
                        </h6>
                        <p class="small text-muted mb-3">Class performance metrics based on overall assessment submissions:</p>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <ul class="small mb-0 ps-3 text-muted">
                                    <li class="mb-2"><strong>Overall Class Accuracy:</strong> <span class="text-emerald fw-bold"><?php echo $avgAccuracy; ?>%</span> across <?php echo $gradedAttempts; ?> marked submissions<?php echo $pendingCount > 0 ? ' (' . $pendingCount . ' awaiting marking)' : ''; ?>.</li>
                                    <li class="mb-2"><strong>Pass Rate:</strong> <span class="text-primary fw-bold"><?php echo ($gradedAttempts > 0) ? round(($passedCount / $gradedAttempts) * 100, 1) : 0; ?>%</span> of candidates met passing criteria (>= 40%).</li>
                                    <?php if ($failedCount > 0): ?>
                                        <li class="text-warning"><strong>Remediation Notice:</strong> <?php echo $failedCount; ?> candidate(s) require additional practice or re-assessment.</li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                            <div class="col-md-6">
                                <?php if (!empty($mostFailed)): ?>
                                    <h6 class="fw-bold text-danger mb-2 small"><i class="bi bi-exclamation-octagon-fill me-1"></i> Most Failed Questions (Needs Review)</h6>
                                    <ul class="small mb-0 ps-3 text-muted">
                                        <?php foreach ($mostFailed as $mf): ?>
                                            <li class="mb-1"><?php echo htmlspecialchars(strlen($mf['question_text']) > 45 ? substr($mf['question_text'], 0, 45) . '...' : $mf['question_text']); ?> <span class="badge bg-danger ms-1"><?php echo $mf['fail_count']; ?> fails</span></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- MULTI-FILTER BAR -->
        <div class="card card-modern p-3 mb-4 no-print">
            <div class="row g-2 align-items-center">
                <div class="col-md-4">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" id="resSearchInput" class="form-control" placeholder="Search Reg No, Name, or Exam Code...">
                    </div>
                </div>
                <div class="col-md-3">
                    <form action="teacher_results.php" method="GET" class="d-flex">
                        <select name="filter_class" class="form-select me-2" onchange="this.form.submit()">
                            <option value="All">All Classes / Sections</option>
                            <?php foreach ($classList as $cls): ?>
                                <option value="<?php echo htmlspecialchars($cls); ?>" <?php if($filter_class_val === $cls) echo 'selected'; ?>><?php echo htmlspecialchars($cls); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
                <div class="col-md-2">
                    <select id="filterCourse" class="form-select">
                        <option value="All">All Courses / Depts</option>
                        <?php foreach ($courseList as $crs): ?>
                            <option value="<?php echo htmlspecialchars($crs); ?>"><?php echo htmlspecialchars($crs); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select id="filterSem" class="form-select">
                        <option value="All">All Semesters</option>
                        <?php foreach ($semesterList as $sem): ?>
                            <option value="<?php echo htmlspecialchars($sem); ?>">Semester <?php echo htmlspecialchars($sem); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select id="filterFormat" class="form-select">
                        <option value="All">All Formats</option>
                        <?php foreach ($formatList as $fid => $fname): ?>
                            <option value="<?php echo $fid; ?>"><?php echo htmlspecialchars($fname); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </div>

        <?php if ($hiddenExamCount > 0): ?>
        <div class="alert border-0 shadow-sm d-flex align-items-center gap-2 mb-3 py-2 px-3 rounded-3 no-print" style="background: rgba(251, 191, 36, 0.12); border-left: 4px solid #fbbf24 !important;">
            <i class="bi bi-lock-fill text-warning"></i>
            <span class="small">Results for <strong><?php echo $hiddenExamCount; ?></strong> of your exam(s) are hidden by the Administrator and will appear here once released.</span>
        </div>
        <?php endif; ?>

        <!-- RESULTS TABLE WITH DELETE OPTION -->
        <div class="card card-modern p-4 printable-card" id="resultsTableContainer">
            <!-- PRINTABLE REPORT BANNER (VISIBLE ONLY ON PRINT) -->
            <div class="d-none d-print-block mb-4 p-3 border-bottom text-center">
                <h3 class="fw-bold mb-1">ChronosExam Assessment Performance Report</h3>
                <p class="text-muted small mb-0">
                    Active Class / Section Filter: <strong><?php echo htmlspecialchars($filter_class_val); ?></strong> &bull; Total Attempts: <strong><?php echo $totalAttempts; ?></strong> &bull; Printed On: <?php echo date('d M Y, h:i A'); ?>
                </p>
            </div>

            <!-- ACTIVE INTERACTIVE METRIC FILTER BANNER -->
            <div id="activeCardFilterBanner" class="alert alert-emerald border-0 shadow-sm d-none align-items-center justify-content-between mb-3 py-2 px-3 rounded-3" style="background: rgba(16, 185, 129, 0.15); border-left: 4px solid #10b981 !important;">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-funnel-fill text-emerald fs-6"></i>
                    <span>Active Metric Filter: <strong id="activeFilterLabel" class="text-emerald">Passed Students</strong> &bull; Showing <strong id="activeFilterCount" class="text-white">0</strong> candidates</span>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2 fw-bold" onclick="filterByMetricCard('all')">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reset View
                </button>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="resultsMainTable">
                    <thead>
                        <tr>
                            <th>Reg No</th>
                            <th>Student Name</th>
                            <th>Cohort / Course</th>
                            <th>Exam Code / Title</th>
                            <th>Score & Percentage</th>
                            <th>Submitted At</th>
                            <th class="text-end no-print">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($teacher_results) > 0): ?>
                            <?php foreach ($teacher_results as $tr): 
                                $pct = ($tr['total_marks'] > 0) ? round(($tr['score'] / $tr['total_marks']) * 100, 1) : 0;
                                $sname = !empty($tr['student_name']) ? $tr['student_name'] : $tr['alt_name'];
                                $cls = !empty($tr['class_section']) ? $tr['class_section'] : $tr['class'];
                                $isPending = (intval($tr['eval_pending'] ?? 0) > 0);
                                $isPassed = $isPending ? 2 : (($pct >= 40) ? 1 : 0);   // 2 = marking pending: neither passed nor failed
                                $pctAttr  = $isPending ? -1 : $pct;
                                $secList  = $section_map[intval($tr['exam_id']) . '_' . intval($tr['student_id'])] ?? [];
                                $showSecs = (count($secList) > 1 || (count($secList) === 1 && $secList[0]['title'] !== 'General'));
                                $hasManual = isset($manual_exam_ids[intval($tr['exam_id'])]);
                            ?>
                                <tr class="res-row" data-course="<?php echo htmlspecialchars($tr['course'] ?? ''); ?>" data-sem="<?php echo htmlspecialchars($tr['semester'] ?? ''); ?>" data-format="<?php echo htmlspecialchars($tr['assigned_format_id'] ?? ''); ?>" data-pct="<?php echo $pctAttr; ?>" data-passed="<?php echo $isPassed; ?>" data-score="<?php echo intval($tr['score']); ?>" data-total="<?php echo intval($tr['total_marks']); ?>" data-submitted="<?php echo htmlspecialchars($tr['submitted_at']); ?>">
                                    <td class="fw-bold text-primary search-reg"><?php echo htmlspecialchars($tr['reg_no'] ?? 'N/A'); ?></td>
                                    <td class="fw-bold search-name">
                                        <?php echo htmlspecialchars($sname); ?>
                                        <?php if (!$isPassed): ?>
                                            <div class="small text-danger fst-italic weak-area-indicator" style="font-size: 0.72rem; display: none;">
                                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Weak Area: Concepts in <?php echo htmlspecialchars($tr['subject'] ?? 'Exam'); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-muted">
                                        <?php echo htmlspecialchars(($cls ?? 'N/A') . ' | ' . ($tr['course'] ?? 'BCA')); ?>
                                    </td>
                                    <td class="search-exam">
                                        <span><?php echo htmlspecialchars($tr['exam_code'] . ' - ' . $tr['exam_title']); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($isPending): ?>
                                            <span class="badge bg-warning text-dark fs-6"><i class="bi bi-hourglass-split me-1"></i>Marking pending (<?php echo intval($tr['eval_pending']); ?>)</span>
                                            <div class="small text-muted mt-1">So far: <?php echo intval($tr['score']); ?> / <?php echo intval($tr['total_marks']); ?></div>
                                        <?php else: ?>
                                            <span class="badge <?php echo $isPassed ? 'bg-emerald' : 'bg-danger'; ?> fs-6"><?php echo intval($tr['score']); ?> / <?php echo intval($tr['total_marks']); ?> (<?php echo $pct; ?>%)</span>
                                        <?php endif; ?>
                                        <?php if (intval($tr['timed_out_count'] ?? 0) > 0): ?>
                                            <div class="mt-1"><span class="badge text-white" style="background:#3b82f6;"><i class="bi bi-alarm me-1"></i>Timed out: <?php echo intval($tr['timed_out_count']); ?></span></div>
                                        <?php endif; ?>
                                        <?php if ($showSecs): ?>
                                            <div class="mt-1 small text-muted">
                                                <?php foreach ($secList as $sc): ?>
                                                    <div class="d-flex justify-content-between gap-3" style="max-width: 230px;">
                                                        <span class="text-truncate"><?php echo htmlspecialchars($sc['title']); ?></span>
                                                        <strong class="text-nowrap"><?php echo $sc['earned']; ?> / <?php echo $sc['total']; ?></strong>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-muted small"><?php echo htmlspecialchars($tr['submitted_at']); ?></td>
                                    <td class="text-end no-print">
                                        <?php if ($isPending || $hasManual): ?>
                                            <a href="grade_essays.php?result_id=<?php echo $tr['result_id']; ?>" class="btn btn-sm <?php echo $isPending ? 'btn-warning' : 'btn-outline-warning'; ?> px-2 fw-bold me-1" title="<?php echo $isPending ? 'Answers are waiting for your marks' : 'Review or change the marks you gave'; ?>">
                                                <i class="bi bi-pencil-square"></i> Mark
                                            </a>
                                        <?php endif; ?>
                                        <a href="review_attempt.php?result_id=<?php echo $tr['result_id']; ?>" target="_blank" class="btn btn-sm btn-outline-info px-2 fw-bold me-1">
                                            <i class="bi bi-eye-fill"></i> Review
                                        </a>
                                        <a href="print_exam_report.php?exam_id=<?php echo intval($tr['exam_id']); ?>&student_id=<?php echo intval($tr['student_id']); ?>" target="_blank" class="btn btn-sm btn-outline-primary px-2 fw-bold me-1" title="Open the detailed result report (print / save as PDF)">
                                            <i class="bi bi-printer"></i> Report
                                        </a>
                                        <a href="print_exam_report.php?exam_id=<?php echo intval($tr['exam_id']); ?>&view=key" target="_blank" class="btn btn-sm btn-outline-secondary px-2 fw-bold me-1" title="Questions and correct answers for this exam (print / save as PDF)">
                                            <i class="bi bi-key"></i> Key
                                        </a>
                                        <form method="POST" action="teacher_results.php" class="d-inline" onsubmit="return confirm('PERMANENT DELETE: Remove candidate result attempt? This cannot be undone.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                            <input type="hidden" name="delete_result_id" value="<?php echo $tr['result_id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger px-2 fw-bold" title="Purge Record">
                                                <i class="bi bi-trash3-fill"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="7" class="text-center text-muted py-5">No student assessment results recorded yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- PRINT SCORECARD MODAL -->
    <div class="modal fade" id="printScorecardModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 p-4 text-start">
                <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                    <h5 class="fw-bold mb-0 text-emerald"><i class="bi bi-award-fill me-2"></i>Official Scorecard Certificate</h5>
                    <button type="button" class="btn-close no-print" data-bs-dismiss="modal"></button>
                </div>
                
                <div id="printScorecardBody" class="p-3 border rounded-3 bg-light text-dark mb-3 small">
                    <div class="d-flex justify-content-between mb-2"><span>Student:</span><strong id="pStuName">Candidate</strong></div>
                    <div class="d-flex justify-content-between mb-2"><span>Register No:</span><strong id="pRegNo" class="text-primary">24UBCAU29</strong></div>
                    <div class="d-flex justify-content-between mb-2"><span>Assessment:</span><strong id="pExamTitle">Title</strong></div>
                    <div class="d-flex justify-content-between mb-2"><span>Exam Code:</span><strong id="pExamCode">CHR-000</strong></div>
                    <div class="d-flex justify-content-between mb-2"><span>Score:</span><strong id="pScore" class="text-emerald fs-5">0 / 0</strong></div>
                    <div class="d-flex justify-content-between"><span>Submitted:</span><small id="pSubmittedAt">Date Time</small></div>
                </div>

                <div class="text-end no-print">
                    <button type="button" class="btn btn-emerald fw-bold px-4" onclick="window.print();">
                        <i class="bi bi-printer-fill me-1"></i> Print Scorecard
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <style>
        @media print {
            tr.filtered-out, tr[style*="display: none"], .d-none, .filtered-out {
                display: none !important;
            }
        }
    </style>
    <script>
        let activeMetricFilter = 'all';
        const highestScoreVal = <?php echo floatval($highestScorePct); ?>;
        const avgAccuracyVal = <?php echo floatval($avgAccuracy); ?>;

        function filterByMetricCard(metricType) {
            activeMetricFilter = metricType;
            
            // Highlight active card
            document.querySelectorAll('.metric-clickable-card').forEach(c => c.classList.remove('active-metric-card'));
            if (metricType === 'all') document.getElementById('cardTotalAttempts')?.classList.add('active-metric-card');
            else if (metricType === 'passed') document.getElementById('cardPassedStudents')?.classList.add('active-metric-card');
            else if (metricType === 'failed') {
                document.getElementById('cardFailedStudents')?.classList.add('active-metric-card');
                document.getElementById('cardHardestQuestion')?.classList.add('active-metric-card');
            }
            else if (metricType === 'avg') document.getElementById('cardAvgAccuracy')?.classList.add('active-metric-card');
            else if (metricType === 'highest') document.getElementById('cardHighestScore')?.classList.add('active-metric-card');
            else if (metricType === 'completion') document.getElementById('cardAvgCompletion')?.classList.add('active-metric-card');

            // Toggle weak area indicators in table
            const weakIndicators = document.querySelectorAll('.weak-area-indicator');
            weakIndicators.forEach(el => {
                el.style.display = (metricType === 'failed') ? 'block' : 'none';
            });

            // Update banner
            const banner = document.getElementById('activeCardFilterBanner');
            const labelEl = document.getElementById('activeFilterLabel');

            if (metricType === 'all') {
                if (banner) {
                    banner.classList.add('d-none');
                    banner.classList.remove('d-flex');
                }
            } else {
                if (banner && labelEl) {
                    banner.classList.remove('d-none');
                    banner.classList.add('d-flex');
                    if (metricType === 'passed') labelEl.textContent = 'Passed Students (Score ≥ 50%)';
                    else if (metricType === 'failed') labelEl.textContent = 'Failed Students (Score < 40% & Weak Areas)';
                    else if (metricType === 'highest') labelEl.textContent = `Highest Scoring Candidates (${highestScoreVal}%)`;
                    else if (metricType === 'avg') labelEl.textContent = `Scoring At or Above Class Average (≥ ${avgAccuracyVal}%)`;
                    else if (metricType === 'completion') labelEl.textContent = 'Completed Candidate Submissions';
                }
            }

            filterResultsTable();

            // Smooth scroll to table
            const tableCard = document.getElementById('resultsTableContainer');
            if (tableCard && metricType !== 'all') {
                tableCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        function filterResultsTable() {
            const search = document.getElementById('resSearchInput')?.value.toLowerCase() || '';
            const crsVal = document.getElementById('filterCourse')?.value || 'All';
            const semVal = document.getElementById('filterSem')?.value || 'All';
            const fmtVal = document.getElementById('filterFormat')?.value || 'All';

            const rows = document.querySelectorAll('#resultsMainTable tbody tr.res-row');
            let visibleCount = 0;

            rows.forEach(row => {
                const reg = row.querySelector('.search-reg')?.textContent.toLowerCase() || '';
                const name = row.querySelector('.search-name')?.textContent.toLowerCase() || '';
                const exam = row.querySelector('.search-exam')?.textContent.toLowerCase() || '';
                const rowCrs = row.getAttribute('data-course') || '';
                const rowSem = row.getAttribute('data-sem') || '';
                const rowFmt = row.getAttribute('data-format') || '';
                const rowPct = parseFloat(row.getAttribute('data-pct') || '0');
                const rowPassed = row.getAttribute('data-passed');

                const matchesSearch = !search || reg.includes(search) || name.includes(search) || exam.includes(search);
                const matchesCourse = (crsVal === 'All' || rowCrs === crsVal);
                const matchesSem = (semVal === 'All' || rowSem === semVal);
                const matchesFmt = (fmtVal === 'All' || rowFmt === fmtVal);

                let matchesMetric = true;
                if (activeMetricFilter === 'passed') {
                    matchesMetric = (rowPassed === '1');
                } else if (activeMetricFilter === 'failed') {
                    matchesMetric = (rowPassed === '0');
                } else if (activeMetricFilter === 'highest') {
                    matchesMetric = (rowPct >= highestScoreVal && highestScoreVal > 0);
                } else if (activeMetricFilter === 'avg') {
                    matchesMetric = (rowPct >= avgAccuracyVal);
                }

                const isVisible = matchesSearch && matchesCourse && matchesSem && matchesFmt && matchesMetric;
                row.style.display = isVisible ? '' : 'none';
                row.classList.toggle('d-none', !isVisible);
                row.classList.toggle('filtered-out', !isVisible);

                if (isVisible) visibleCount++;
            });

            const countEl = document.getElementById('activeFilterCount');
            if (countEl) countEl.textContent = visibleCount;
        }

        document.getElementById('resSearchInput')?.addEventListener('keyup', filterResultsTable);
        document.getElementById('filterCourse')?.addEventListener('change', filterResultsTable);
        document.getElementById('filterSem')?.addEventListener('change', filterResultsTable);
        document.getElementById('filterFormat')?.addEventListener('change', filterResultsTable);

        function printIndividualResult(name, reg, title, code, score, total, pct, date) {
            document.getElementById('pStuName').textContent = name;
            document.getElementById('pRegNo').textContent = reg;
            document.getElementById('pExamTitle').textContent = title;
            document.getElementById('pExamCode').textContent = code;
            document.getElementById('pScore').textContent = score + ' / ' + total;
            document.getElementById('pSubmittedAt').textContent = date;

            const modal = new bootstrap.Modal(document.getElementById('printScorecardModal'));
            modal.show();
        }

        // Render Multi-Charts
        <?php if ($totalAttempts > 0): ?>
        document.addEventListener('DOMContentLoaded', function() {
            if (typeof Chart === 'undefined') {
                console.error("Chart.js failed to load.");
                return;
            }

            // Trend Chart
            const ctx1 = document.getElementById('tchTrendChart');
            if (ctx1) {
                new Chart(ctx1, {
                    type: 'line',
                    data: {
                        labels: <?php echo json_encode(array_slice($trendLabels, 0, 10)); ?>,
                        datasets: [{
                            label: 'Score %',
                            data: <?php echo json_encode(array_slice($trendScores, 0, 10)); ?>,
                            borderColor: '#10b981',
                            backgroundColor: 'rgba(16, 185, 129, 0.12)',
                            fill: true, tension: 0.3
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, scales: { y: { min: 0, max: 100 } } }
                });
            }

            // Doughnut Chart
            const ctx2 = document.getElementById('tchDoughnutChart');
            if (ctx2) {
                new Chart(ctx2, {
                    type: 'doughnut',
                    data: {
                        labels: ['Passed', 'Failed'],
                        datasets: [{
                            data: [<?php echo $passedCount; ?>, <?php echo $failedCount; ?>],
                            backgroundColor: ['#10b981', '#ef4444']
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false }
                });
            }

            // Subject Chart
            const ctx3 = document.getElementById('tchSubjChart');
            if (ctx3) {
                new Chart(ctx3, {
                    type: 'bar',
                    data: {
                        labels: <?php echo json_encode($subjLabels); ?>,
                        datasets: [{
                            label: 'Avg Score %',
                            data: <?php echo json_encode($subjScores); ?>,
                            backgroundColor: '#0ea5e9'
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, scales: { y: { min: 0, max: 100 } } }
                });
            }

            // Class Performance Chart
            const ctx4 = document.getElementById('tchClassChart');
            if (ctx4) {
                new Chart(ctx4, {
                    type: 'bar',
                    data: {
                        labels: <?php echo json_encode($classLabels); ?>,
                        datasets: [{
                            label: 'Avg Score %',
                            data: <?php echo json_encode($classAvgScores); ?>,
                            backgroundColor: '#f59e0b'
                        }]
                    },
                    options: { responsive: true, maintainAspectRatio: false, scales: { y: { min: 0, max: 100 } } }
                });
            }
        });
        <?php endif; ?>

        // Live SVG Clock Hands Sync
        function syncResClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();
            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;
            const hEl = document.getElementById('resClockHour');
            const mEl = document.getElementById('resClockMinute');
            const sEl = document.getElementById('resClockSecond');
            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }
        syncResClock();
        setInterval(syncResClock, 1000);
    </script>
</body>
</html>
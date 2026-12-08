<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

// Handle Deep-Dive JSON Request for Exam Analytics
if (isset($_GET['get_exam_analytics_id'])) {
    $eid = intval($_GET['get_exam_analytics_id']);
    $exStmt = $pdo->prepare("
        SELECT e.*, 
               u.username as teacher_name,
               COALESCE((SELECT SUM(q.marks) FROM questions q WHERE q.exam_id = e.exam_id), 0) as total_marks
        FROM exams e 
        LEFT JOIN users u ON e.teacher_id = u.user_id 
        WHERE e.exam_id = :id
    ");
    $exStmt->execute([':id' => $eid]);
    $exam = $exStmt->fetch(PDO::FETCH_ASSOC);

    $resultsStmt = $pdo->prepare("
        SELECT r.*, 
               ROUND((r.score / NULLIF(r.total_marks, 0)) * 100, 1) as percentage,
               u.full_name, u.username, u.reg_no, COALESCE(u.class_section, u.class) as class, u.course 
        FROM student_results r 
        JOIN users u ON r.student_id = u.user_id 
        WHERE r.exam_id = :eid 
        ORDER BY r.score DESC
    ");
    $resultsStmt->execute([':eid' => $eid]);
    $results = $resultsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Live activity telemetry count
    $liveCountStmt = $pdo->prepare("SELECT COUNT(*) FROM live_student_activity WHERE exam_id = :eid");
    $liveCountStmt->execute([':eid' => $eid]);
    $liveCount = $liveCountStmt->fetchColumn();

    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'success',
        'exam' => $exam,
        'candidates' => $results,
        'live_telemetry_count' => $liveCount
    ]);
    exit;
}

$analyticsStmt = $pdo->prepare("
    SELECT e.exam_id, e.title, e.exam_code, e.subject, e.timer_mode, e.status, 
           COALESCE(e.exam_mode, 1) as exam_mode,
           u.username as teacher_name, 
           COALESCE((SELECT SUM(q.marks) FROM questions q WHERE q.exam_id = e.exam_id), 0) as total_marks,
           COUNT(DISTINCT r.result_id) as total_attendees, 
           ROUND(AVG((r.score / NULLIF(COALESCE(NULLIF(r.total_marks, 0), (SELECT SUM(q2.marks) FROM questions q2 WHERE q2.exam_id = e.exam_id), 1), 0)) * 100), 1) as avg_score, 
           ROUND(MAX((r.score / NULLIF(COALESCE(NULLIF(r.total_marks, 0), (SELECT SUM(q2.marks) FROM questions q2 WHERE q2.exam_id = e.exam_id), 1), 0)) * 100), 1) as top_score
    FROM exams e 
    LEFT JOIN users u ON e.teacher_id = u.user_id 
    LEFT JOIN student_results r ON e.exam_id = r.exam_id 
    GROUP BY e.exam_id 
    ORDER BY e.exam_id DESC
");
$analyticsStmt->execute();
$analytics_data = $analyticsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics & Time-Bank - ChronosExam Admin</title>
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
        .hover-link:hover { text-decoration: underline !important; }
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
                    <a href="admin_analytics.php" class="list-group-item active mb-1">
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
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h2 class="fw-bold mb-1"><i class="bi bi-graph-up-arrow text-emerald me-2"></i>Time-Bank & Performance Analytics</h2>
                        <p class="text-muted small mb-0">Telemetry aggregation of candidate participation, time-banking metrics, and score throughput</p>
                    </div>
                </div>

                <div class="card card-modern analytics-card p-4">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Assessment Title & Code</th>
                                    <th>Teacher</th>
                                    <th>Candidates Attended</th>
                                    <th>Avg. Score</th>
                                    <th>Top Score</th>
                                    <th>Telemetry Status</th>
                                    <th class="text-end">Deep Dive</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($analytics_data) > 0): ?>
                                    <?php foreach ($analytics_data as $an): ?>
                                        <tr>
                                            <td class="fw-bold">
                                                <a href="javascript:void(0)" onclick="openExamAnalytics(<?php echo $an['exam_id']; ?>)" class="text-decoration-none text-emerald d-inline-flex align-items-center gap-1 hover-link" title="Click to view candidate timestamps and score breakdowns">
                                                    <span><?php echo htmlspecialchars($an['title']); ?></span>
                                                    <i class="bi bi-box-arrow-up-right small"></i>
                                                </a>
                                                <div class="small text-muted fw-normal mt-1">
                                                    Code: <code><?php echo htmlspecialchars($an['exam_code']); ?></code> &bull; Timer: <span class="badge bg-secondary-subtle text-secondary"><?php echo htmlspecialchars(ucfirst($an['timer_mode'] ?? 'global')); ?></span>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="small fw-semibold"><?php echo htmlspecialchars($an['teacher_name'] ?? 'Faculty'); ?></span>
                                            </td>
                                            <td>
                                                <span class="badge bg-primary px-3 py-2 fs-6"><?php echo $an['total_attendees']; ?> Candidates</span>
                                            </td>
                                            <td>
                                                <strong class="<?php echo ($an['avg_score'] >= 40) ? 'text-success' : 'text-danger'; ?>">
                                                    <?php echo ($an['avg_score'] !== null) ? $an['avg_score'] . '%' : '-'; ?>
                                                </strong>
                                            </td>
                                            <td>
                                                <strong class="text-emerald">
                                                    <?php echo ($an['top_score'] !== null) ? $an['top_score'] . '%' : '-'; ?>
                                                </strong>
                                            </td>
                                            <td class="text-emerald fw-bold">
                                                <i class="bi bi-check-circle-fill me-1"></i> Synchronized
                                            </td>
                                            <td class="text-end">
                                                <button type="button" class="btn btn-sm btn-emerald fw-bold px-3 shadow-sm" onclick="openExamAnalytics(<?php echo $an['exam_id']; ?>)">
                                                    <i class="bi bi-eye me-1"></i> Deep Dive
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="7" class="text-center text-muted py-5">No analytics telemetry recorded yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- EXAM DEEP-DIVE ANALYTICS MODAL -->
    <div class="modal fade" id="examAnalyticsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
            <div class="modal-content card-modern border shadow-lg">
                <div class="modal-header border-bottom py-3">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-pie-chart-fill text-emerald fs-4"></i>
                        <div>
                            <h5 class="modal-title fw-bold mb-0" id="eamTitle">Assessment Performance Analytics</h5>
                            <small class="text-muted" id="eamSubtitle">Code: - &bull; Faculty: -</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <div class="modal-body p-4">
                    <!-- KPI Summary Cards -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <div class="card p-3 rounded-3 border bg-body-tertiary text-center">
                                <span class="text-muted small text-uppercase fw-bold">Candidates Attended</span>
                                <h3 class="fw-bold mb-0 text-primary mt-1" id="eamTotalCandidates">0</h3>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card p-3 rounded-3 border bg-body-tertiary text-center">
                                <span class="text-muted small text-uppercase fw-bold">Average Score</span>
                                <h3 class="fw-bold mb-0 text-success mt-1" id="eamAvgScore">0%</h3>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card p-3 rounded-3 border bg-body-tertiary text-center">
                                <span class="text-muted small text-uppercase fw-bold">Highest Score</span>
                                <h3 class="fw-bold mb-0 text-emerald mt-1" id="eamTopScore">0%</h3>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card p-3 rounded-3 border bg-body-tertiary text-center">
                                <span class="text-muted small text-uppercase fw-bold">Telemetry Sync Status</span>
                                <h5 class="fw-bold mb-0 text-emerald mt-2"><i class="bi bi-check-circle-fill me-1"></i> Live Streamed</h5>
                            </div>
                        </div>
                    </div>

                    <!-- Candidates Breakdown Table -->
                    <div class="card p-3 rounded-3 border bg-body-tertiary">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold text-uppercase small text-muted mb-0">
                                <i class="bi bi-people-fill text-emerald me-1"></i> Candidate Submissions & Attendance Timestamps
                            </h6>
                            <span class="badge bg-secondary" id="eamCandidateCountBadge">0 records</span>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Register No</th>
                                        <th>Candidate Name</th>
                                        <th>Class / Cohort</th>
                                        <th>Attendance / Submitted At</th>
                                        <th>Score</th>
                                        <th>Percentage</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody id="eamCandidatesTbody">
                                    <!-- Populated dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="modal-footer border-top py-2 d-flex justify-content-between">
                    <div>
                        <a href="#" id="eamLiveLink" class="btn btn-outline-danger btn-sm fw-bold me-2">
                            <i class="bi bi-broadcast me-1"></i> Open Live Proctoring
                        </a>
                        <button type="button" class="btn btn-outline-primary btn-sm fw-bold" onclick="window.print()">
                            <i class="bi bi-printer me-1"></i> Print Report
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
        function openExamAnalytics(examId) {
            fetch('admin_analytics.php?get_exam_analytics_id=' + examId)
                .then(res => res.json())
                .then(data => {
                    if (data.status === 'success') {
                        const exam = data.exam;
                        const candidates = data.candidates || [];

                        document.getElementById('eamTitle').textContent = exam.title;
                        document.getElementById('eamSubtitle').textContent = `Code: ${exam.exam_code} • Faculty: ${exam.teacher_name || 'N/A'} • Timer: ${exam.timer_mode || 'Global'}`;
                        document.getElementById('eamTotalCandidates').textContent = candidates.length;
                        document.getElementById('eamCandidateCountBadge').textContent = `${candidates.length} candidates`;
                        document.getElementById('eamLiveLink').href = 'admin_live_monitor.php?exam_id=' + exam.exam_id;

                        // Stats calculation
                        if (candidates.length > 0) {
                            let totalPct = 0;
                            let maxPct = 0;
                            candidates.forEach(c => {
                                const p = parseFloat(c.percentage) || 0;
                                totalPct += p;
                                if (p > maxPct) maxPct = p;
                            });
                            document.getElementById('eamAvgScore').textContent = Math.round(totalPct / candidates.length) + '%';
                            document.getElementById('eamTopScore').textContent = Math.round(maxPct) + '%';
                        } else {
                            document.getElementById('eamAvgScore').textContent = '0%';
                            document.getElementById('eamTopScore').textContent = '0%';
                        }

                        // Populate candidates table
                        const tbody = document.getElementById('eamCandidatesTbody');
                        if (candidates.length === 0) {
                            tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">No completed submissions recorded for this assessment.</td></tr>';
                        } else {
                            let html = '';
                            candidates.forEach(c => {
                                const passed = (parseFloat(c.percentage) >= 40);
                                html += `
                                    <tr>
                                        <td class="fw-bold">${c.reg_no || 'N/A'}</td>
                                        <td>${c.full_name || c.username}</td>
                                        <td><span class="badge bg-secondary-subtle text-secondary">${c.class || 'N/A'}</span></td>
                                        <td class="small text-muted"><i class="bi bi-clock me-1"></i>${c.submitted_at || 'In-Progress'}</td>
                                        <td><strong>${c.score}</strong> / ${c.total_marks || exam.total_marks}</td>
                                        <td><strong class="${passed ? 'text-success' : 'text-danger'}">${c.percentage}%</strong></td>
                                        <td><span class="badge ${passed ? 'bg-success' : 'bg-danger'}">${passed ? 'PASSED' : 'FAILED'}</span></td>
                                    </tr>
                                `;
                            });
                            tbody.innerHTML = html;
                        }

                        const modal = new bootstrap.Modal(document.getElementById('examAnalyticsModal'));
                        modal.show();
                    } else {
                        alert('Unable to load assessment analytics.');
                    }
                })
                .catch(err => {
                    console.error('Analytics load error:', err);
                    alert('Error connecting to assessment analytics gateway.');
                });
        }
    </script>
</body>
</html>
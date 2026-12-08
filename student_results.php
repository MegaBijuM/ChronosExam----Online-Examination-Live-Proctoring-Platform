<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);   // makes sure student_results.eval_pending exists

// Global admin visibility setting

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$student_id = $_SESSION['user_id'];

// Fetch student details
$userStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = :id");
$userStmt->execute([':id' => $student_id]);
$student = $userStmt->fetch();

// Handle Mark Notifications as Read
if (isset($_GET['mark_notifs_read'])) {
    try {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE (user_id = :uid OR user_id = 0) AND role = 'student'")->execute([':uid' => $student_id]);
    } catch (PDOException $e) {}
    header("Location: student_results.php");
    exit;
}

// Fetch in-app notifications (ONLY unread, Item 5)
$notifications = [];
$unreadNotifCount = 0;
try {
    $notifsStmt = $pdo->prepare("SELECT * FROM notifications WHERE (user_id = :uid OR user_id = 0) AND role = 'student' AND is_read = 0 ORDER BY created_at DESC LIMIT 10");
    $notifsStmt->execute([':uid' => $student_id]);
    $notifications = $notifsStmt->fetchAll();
    $unreadNotifCount = count($notifications);
} catch (PDOException $e) {}

// Fetch student results with exams join (Item 1: completed exams, scores, pass/fail status)
$exam_results = [];
try {
    $resultsStmt = $pdo->prepare("
        SELECT r.*, e.title, e.subject, e.exam_code, e.duration, e.results_published, e.status as exam_status,
               e.scheduled_date, e.scheduled_time,
               (SELECT COUNT(*) FROM attempt_questions aqt WHERE aqt.exam_id = r.exam_id AND aqt.student_id = r.student_id AND aqt.timed_out = 1) AS timed_out_count
        FROM student_results r 
        JOIN exams e ON r.exam_id = e.exam_id 
        WHERE r.student_id = :student_id AND LOWER(e.status) != 'archived'
        ORDER BY r.submitted_at DESC
    ");
    $resultsStmt->execute([':student_id' => $student_id]);
    $exam_results = $resultsStmt->fetchAll();
} catch (PDOException $e) {
    $exam_results = [];
}

// Compute Performance KPIs
$totalCompleted = count($exam_results);
$passedCount = 0;
$failedCount = 0;
$scoreSumPct = 0;
$highestPct = 0;

// Section-wise scores per result (one query); results still waiting for teacher marking are left out of the KPIs
$section_map = chronos_sections_for_results($pdo, $exam_results);
foreach ($exam_results as $r) {
    if (intval($r['eval_pending'] ?? 0) > 0) continue;
    if (intval($r['results_published']) === 1 && $r['total_marks'] > 0) {
        $pct = ($r['score'] / $r['total_marks']) * 100;
        $scoreSumPct += $pct;
        if ($pct > $highestPct) $highestPct = $pct;
        if ($pct >= 40) $passedCount++;
        else $failedCount++;
    }
}

$publishedCount = $passedCount + $failedCount;
$avgScorePct = ($publishedCount > 0) ? round($scoreSumPct / $publishedCount, 1) : 0;
$passRate = ($publishedCount > 0) ? round(($passedCount / $publishedCount) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Results & Scorecards - ChronosExam</title>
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
</head>
<body>

    <!-- TOP NAVIGATION (HIGH CONTRAST, CONSISTENT WITH CHRONOSEXAM) -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm px-4 py-2.5 sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="student_dashboard.php">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:30px; height:30px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="resClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="resClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="resClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <span>Chronos<span class="text-emerald">Exam</span> Student Portal</span>
            </a>

            <div class="d-flex align-items-center gap-2">
                <!-- Theme Switcher -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-2" type="button" data-bs-toggle="dropdown">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Theme</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li><button class="dropdown-item py-2 small" type="button" onclick="setTheme('signature')"><i class="bi bi-shield-fill-check text-emerald me-2"></i> Signature Emerald</button></li>
                        <li><button class="dropdown-item py-2 small" type="button" onclick="setTheme('light')"><i class="bi bi-sun-fill text-warning me-2"></i> Light Mode</button></li>
                        <li><button class="dropdown-item py-2 small" type="button" onclick="setTheme('dark')"><i class="bi bi-moon-stars-fill text-info me-2"></i> Dark Mode</button></li>
                    </ul>
                </div>

                <!-- Navigation Links with High Contrast -->
                <a href="student_dashboard.php" class="btn btn-sm btn-outline-secondary text-white fw-bold d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-speedometer2"></i> <span class="d-none d-md-inline">Dashboard</span>
                </a>

                <a href="upcoming_exams.php" class="btn btn-sm btn-outline-secondary text-white fw-bold d-flex align-items-center gap-1 shadow-sm">
                    <i class="bi bi-clock-history"></i> <span class="d-none d-md-inline">Upcoming Exams</span>
                </a>

                <a href="student_results.php" class="btn btn-sm btn-emerald fw-bold d-flex align-items-center gap-1 shadow-sm active">
                    <i class="bi bi-trophy-fill"></i> <span class="d-none d-md-inline">My Results</span>
                </a>

                <!-- Notification Bell (Item 5: unread count & clean popover) -->
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary position-relative p-2 text-white" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Notifications">
                        <i class="bi bi-bell-fill fs-5"></i>
                        <?php if ($unreadNotifCount > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger border border-light" style="font-size: 0.65rem;">
                                <?php echo $unreadNotifCount; ?>
                            </span>
                        <?php endif; ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 p-2" style="width: 320px; max-height: 400px; overflow-y: auto;">
                        <li class="d-flex justify-content-between align-items-center px-2 py-1">
                            <h6 class="dropdown-header px-0 mb-0 fw-bold text-dark">Notifications</h6>
                            <?php if ($unreadNotifCount > 0): ?>
                                <a href="student_results.php?mark_notifs_read=1" class="small text-emerald text-decoration-none fw-semibold">Mark all read</a>
                            <?php endif; ?>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <?php if (count($notifications) > 0): ?>
                            <?php foreach ($notifications as $notif): ?>
                                <li class="p-2 rounded-2 mb-1 bg-body-secondary">
                                    <a href="<?php echo !empty($notif['link']) ? htmlspecialchars($notif['link']) : 'upcoming_exams.php'; ?>" class="text-decoration-none text-dark d-block">
                                        <div class="fw-bold small d-flex justify-content-between align-items-center">
                                            <span><?php echo htmlspecialchars($notif['title']); ?></span>
                                            <span class="badge bg-emerald" style="font-size: 0.55rem;">NEW</span>
                                        </div>
                                        <div class="small text-muted text-wrap mt-0.5" style="font-size: 0.78rem;"><?php echo htmlspecialchars($notif['message']); ?></div>
                                        <small class="text-muted d-block mt-1" style="font-size: 0.68rem;"><i class="bi bi-clock me-1"></i><?php echo date('d M, h:i A', strtotime($notif['created_at'])); ?></small>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="text-center text-muted small py-3">
                                <i class="bi bi-check2-circle text-emerald me-1"></i> No unread notifications. You're all caught up!
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>

                <span class="navbar-text text-white small d-none d-lg-block ms-1">
                    <i class="bi bi-person-circle me-1 text-emerald"></i> <?php echo htmlspecialchars($student['username']); ?>
                </span>
                
                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
            </div>
        </div>
    </nav>

    <!-- LIVE CLOCK SCRIPT -->
    <script>
        (function() {
            function syncResClock() {
                var now = new Date();
                var hours = now.getHours() % 12;
                var minutes = now.getMinutes();
                var seconds = now.getSeconds();
                var hourDeg = (hours * 30) + (minutes * 0.5);
                var minDeg = (minutes * 6) + (seconds * 0.1);
                var secDeg = seconds * 6;
                var hEl = document.getElementById('resClockHour');
                var mEl = document.getElementById('resClockMinute');
                var sEl = document.getElementById('resClockSecond');
                if (hEl) hEl.style.transform = 'rotate(' + hourDeg + 'deg)';
                if (mEl) mEl.style.transform = 'rotate(' + minDeg + 'deg)';
                if (sEl) sEl.style.transform = 'rotate(' + secDeg + 'deg)';
            }
            syncResClock();
            setInterval(syncResClock, 1000);
        })();
    </script>

    <div class="container py-4">

        <!-- BREADCRUMB & HEADER BANNER -->
        <div class="welcome-banner p-4 mb-4 shadow-sm d-flex flex-wrap justify-content-between align-items-center rounded-4">
            <div>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-1 small">
                        <li class="breadcrumb-item"><a href="student_dashboard.php" class="text-emerald text-decoration-none fw-bold">Dashboard</a></li>
                        <li class="breadcrumb-item active text-muted" aria-current="page">My Results</li>
                    </ol>
                </nav>
                <h3 class="fw-bold mb-1 d-flex align-items-center gap-2">
                    <i class="bi bi-award-fill text-emerald"></i> My Examination Results & Scorecards
                </h3>
                <p class="text-muted mb-0">View all your completed assessments, scores, pass/fail status, and generate printable reports.</p>
            </div>
            <div class="text-end mt-2 mt-md-0">
                <div class="fw-bold text-emerald fs-6"><i class="bi bi-calendar-event me-1"></i> <?php echo date('l, d M Y'); ?></div>
                <div class="small fw-semibold text-muted">Academic Term: <?php echo htmlspecialchars($student['semester'] ?? 'Standard'); ?></div>
            </div>
        </div>

        <!-- KPI SUMMARY CARDS -->
        <div class="row row-cols-2 row-cols-md-4 g-3 mb-4 align-items-stretch">
            <div class="col">
                <div class="card card-modern stat-card-emerald p-3.5 text-center border-0 shadow-sm h-100 d-flex flex-column justify-content-center">
                    <span class="text-emerald small fw-bold text-uppercase">Completed Exams</span>
                    <h3 class="fw-bold mb-0 text-emerald"><?php echo $totalCompleted; ?></h3>
                    <small class="text-muted mt-1" style="font-size: 0.72rem;">All recorded assessments</small>
                </div>
            </div>
            <div class="col">
                <div class="card card-modern stat-card-purple p-3.5 text-center border-0 shadow-sm h-100 d-flex flex-column justify-content-center">
                    <span class="text-primary small fw-bold text-uppercase">Pass Rate</span>
                    <h3 class="fw-bold mb-0 text-primary"><?php echo $passRate; ?>%</h3>
                    <small class="text-muted mt-1" style="font-size: 0.72rem;"><?php echo $passedCount; ?> Passed / <?php echo $publishedCount; ?> Graded</small>
                </div>
            </div>
            <div class="col">
                <div class="card card-modern stat-card-blue p-3.5 text-center border-0 shadow-sm h-100 d-flex flex-column justify-content-center">
                    <span class="text-info small fw-bold text-uppercase">Average Score</span>
                    <h3 class="fw-bold mb-0 text-info"><?php echo $avgScorePct; ?>%</h3>
                    <small class="text-muted mt-1" style="font-size: 0.72rem;">Mean overall accuracy</small>
                </div>
            </div>
            <div class="col">
                <div class="card card-modern stat-card-amber p-3.5 text-center border-0 shadow-sm h-100 d-flex flex-column justify-content-center">
                    <span class="text-warning small fw-bold text-uppercase">Highest Score</span>
                    <h3 class="fw-bold mb-0 text-warning"><?php echo round($highestPct, 1); ?>%</h3>
                    <small class="text-muted mt-1" style="font-size: 0.72rem;">Peak performance recorded</small>
                </div>
            </div>
        </div>

        <!-- COMPLETED EXAMS TABLE (ITEM 1, ITEM 3) -->
        <div class="card card-modern p-1 border-0 shadow-sm">
            <div class="p-3.5 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2" style="background-color: var(--table-header);">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-file-earmark-check-fill text-emerald fs-5"></i>
                    <h5 class="fw-bold mb-0">Examination Performance Records</h5>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-secondary px-3 py-2">
                        <?php echo count($exam_results); ?> Record<?php echo count($exam_results) === 1 ? '' : 's'; ?>
                    </span>
                    <a href="student_dashboard.php?tab=analytics" class="btn btn-sm btn-outline-emerald fw-bold d-flex align-items-center gap-1">
                        <i class="bi bi-pie-chart-fill"></i> View Pacing & Analytics
                    </a>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="px-4 py-3">Exam Details</th>
                            <th class="px-4 py-3">Subject & Code</th>
                            <th class="px-4 py-3">Submitted At</th>
                            <th class="px-4 py-3">Score & Percentage</th>
                            <th class="px-4 py-3 text-center">Status</th>
                            <th class="px-4 py-3 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($exam_results) > 0): ?>
                            <?php foreach ($exam_results as $res): ?>
                                <?php 
                                    $isPublished = (intval($res['results_published']) === 1);
                                    $percentage = ($res['total_marks'] > 0) ? ($res['score'] / $res['total_marks']) * 100 : 0;
                                    $is_passed = ($percentage >= 40);
                                    $isPending = (intval($res['eval_pending'] ?? 0) > 0);   // teacher has not finished marking
                                    $secList = $section_map[intval($res['exam_id']) . '_' . intval($res['student_id'])] ?? [];
                                    $showSecs = (count($secList) > 1 || (count($secList) === 1 && $secList[0]['title'] !== 'General'));
                                ?>
                                <tr>
                                    <!-- Exam Title & Duration -->
                                    <td class="px-4 py-3">
                                        <div class="fw-bold text-dark fs-6"><?php echo htmlspecialchars($res['title']); ?></div>
                                        <small class="text-muted d-flex align-items-center gap-1">
                                            <i class="bi bi-stopwatch"></i> Duration: <?php echo htmlspecialchars($res['duration']); ?> mins
                                        </small>
                                    </td>

                                    <!-- Subject & Exam Code -->
                                    <td class="px-4 py-3">
                                        <div class="fw-semibold"><?php echo htmlspecialchars($res['subject']); ?></div>
                                        <span class="badge bg-light text-primary border font-monospace mt-1"><?php echo htmlspecialchars($res['exam_code']); ?></span>
                                    </td>

                                    <!-- Date Taken -->
                                    <td class="px-4 py-3">
                                        <div class="small fw-bold text-dark"><?php echo date('d M Y', strtotime($res['submitted_at'])); ?></div>
                                        <small class="text-muted"><i class="bi bi-clock me-1"></i><?php echo date('h:i A', strtotime($res['submitted_at'])); ?></small>
                                    </td>

                                    <!-- Score & Percentage -->
                                    <td class="px-4 py-3">
                                        <?php if ($isPublished && $isPending): ?>
                                            <span class="badge bg-warning-subtle text-warning border border-warning px-2.5 py-1.5 small">
                                                <i class="bi bi-hourglass-split me-1"></i> Marking pending
                                            </span>
                                            <div class="small text-muted mt-1">Final score appears once your teacher finishes marking.</div>
                                        <?php elseif ($isPublished): ?>
                                            <div class="fw-bold text-emerald fs-6">
                                                <?php echo $res['score']; ?> / <?php echo $res['total_marks']; ?>
                                            </div>
                                            <div class="progress mt-1" style="height: 6px; width: 110px;">
                                                <div class="progress-bar <?php echo $is_passed ? 'bg-emerald' : 'bg-danger'; ?>" style="width: <?php echo min(100, $percentage); ?>%"></div>
                                            </div>
                                            <small class="text-muted fw-semibold"><?php echo round($percentage, 1); ?>% accuracy</small>
                                            <?php if (intval($res['timed_out_count'] ?? 0) > 0): ?>
                                                <div class="mt-1"><span class="badge text-white" style="background:#3b82f6;"><i class="bi bi-alarm me-1"></i>Timed out: <?php echo intval($res['timed_out_count']); ?></span></div>
                                            <?php endif; ?>
                                            <?php if ($showSecs): ?>
                                                <div class="mt-1 small">
                                                    <?php foreach ($secList as $sc): ?>
                                                        <div class="d-flex justify-content-between gap-3 text-muted" style="max-width: 230px;">
                                                            <span class="text-truncate"><?php echo htmlspecialchars($sc['title']); ?></span>
                                                            <strong class="text-nowrap"><?php echo $sc['earned']; ?> / <?php echo $sc['total']; ?></strong>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge bg-warning-subtle text-warning border border-warning px-2.5 py-1.5 small">
                                                <i class="bi bi-hourglass-split me-1"></i> Pending Publication
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Pass / Fail Status Badge -->
                                    <td class="px-4 py-3 text-center">
                                        <?php if ($isPublished && $isPending): ?>
                                            <span class="badge bg-warning text-dark px-3 py-2 rounded-pill shadow-sm">
                                                <i class="bi bi-hourglass-split me-1"></i> MARKING PENDING
                                            </span>
                                        <?php elseif ($isPublished): ?>
                                            <?php if ($is_passed): ?>
                                                <span class="badge bg-emerald px-3 py-2 rounded-pill shadow-sm">
                                                    <i class="bi bi-check-circle-fill me-1"></i> PASSED
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-danger px-3 py-2 rounded-pill shadow-sm">
                                                    <i class="bi bi-x-circle-fill me-1"></i> FAILED
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted small fst-italic">Under Evaluation</span>
                                        <?php endif; ?>
                                    </td>

                                    <!-- Actions: Print Report (Item 3) & Detailed Analytics (Item 1) -->
                                    <td class="px-4 py-3 text-end">
                                        <div class="d-inline-flex gap-1.5">
                                            <?php if ($isPublished && !$isPending): ?>
                                                <!-- Selective Printing: opens dedicated single-exam printable report (Item 3) -->
                                                <a href="print_exam_report.php?exam_id=<?php echo $res['exam_id']; ?>" target="_blank" class="btn btn-sm btn-outline-primary fw-bold px-2.5 py-1.5 shadow-sm" title="Print Official Scorecard">
                                                    <i class="bi bi-printer-fill me-1"></i> Print Report
                                                </a>

                                                <!-- Detailed Analytics Link (Item 1) -->
                                                <a href="student_dashboard.php?tab=analytics&exam_id=<?php echo $res['exam_id']; ?>" class="btn btn-sm btn-emerald fw-bold px-2.5 py-1.5 shadow-sm" title="View Question Pacing & Telemetry">
                                                    <i class="bi bi-bar-chart-fill me-1"></i> Analytics
                                                </a>
                                            <?php else: ?>
                                                <button type="button" class="btn btn-sm btn-outline-secondary px-3 py-1.5 text-muted" disabled title="<?php echo $isPending ? 'Awaiting teacher marking' : 'Awaiting educator publication'; ?>">
                                                    <i class="bi bi-lock-fill me-1"></i> <?php echo $isPending ? 'Awaiting Marking' : 'Results Locked'; ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="text-center py-5">
                                    <div class="text-muted mb-2">
                                        <i class="bi bi-clipboard2-x text-muted" style="font-size: 3rem;"></i>
                                    </div>
                                    <h5 class="fw-bold text-dark">No examination records found</h5>
                                    <p class="text-muted small mb-3">You have not completed any online assessments yet.</p>
                                    <a href="upcoming_exams.php" class="btn btn-emerald fw-bold px-4">
                                        <i class="bi bi-play-circle me-1"></i> View Upcoming Exams
                                    </a>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

</body>
</html>
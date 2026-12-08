<?php
session_start();
require 'includes/db.php';

// Security Check: Student Only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    header("Location: login.php");
    exit;
}

$student_id = $_SESSION['user_id'];

// Fetch Student Profile & Cohort
$stStmt = $pdo->prepare("
    SELECT users.*, classes.class_name, classes.class_code 
    FROM users 
    LEFT JOIN classes ON users.class_id = classes.class_id 
    WHERE users.user_id = :id
");
$stStmt->execute([':id' => $student_id]);
$student = $stStmt->fetch();

$student_class = trim(!empty($student['class_name']) ? $student['class_name'] : ($student['class'] ?? $student['class_section'] ?? ''));
$register_no   = $student['reg_no'] ?? $student['register_no'] ?? $student['username'];

// Ensure session class_id is up to date from database
$student_class_id = $_SESSION['class_id'] ?? ($student['class_id'] ?? null);
if ($student_class_id === null && !empty($student['class_id'])) {
    $student_class_id = intval($student['class_id']);
    $_SESSION['class_id'] = $student_class_id;
}

// Handle Mark Notification as Read
if (isset($_GET['read_notif'])) {
    $nid = intval($_GET['read_notif']);
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE id = :id AND (user_id = :uid OR user_id = 0)")->execute([':id' => $nid, ':uid' => $student_id]);
    header("Location: upcoming_exams.php");
    exit;
}

// Handle Mark All Notifications as Read
if (isset($_GET['mark_notifs_read'])) {
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE (user_id = :uid OR user_id = 0) AND role = 'student'")->execute([':uid' => $student_id]);
    header("Location: upcoming_exams.php");
    exit;
}

// Fetch In-App Notifications for Student (ONLY unread notifications, Item 5)
$notifStmt = $pdo->prepare("
    SELECT * FROM notifications 
    WHERE (user_id = :uid OR user_id = 0) AND role = 'student' AND is_read = 0
    ORDER BY created_at DESC, id DESC LIMIT 10
");
$notifStmt->execute([':uid' => $student_id]);
$notifications = $notifStmt->fetchAll();
$unread_count = count($notifications);

// Fetch Upcoming / Active Exams strictly enforced for this student's class_id
$upcoming_exams = [];
if (!empty($student_class_id)) {
    $examQuery = "
        SELECT e.*, u.username as teacher_name, c.class_name, c.class_code,
            (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.exam_id) as q_count,
            (SELECT COUNT(*) FROM student_results sr WHERE sr.exam_id = e.exam_id AND sr.student_id = :sid) as completed_count
        FROM exams e
        JOIN users u ON e.teacher_id = u.user_id
        LEFT JOIN classes c ON e.class_id = c.class_id
        WHERE (LOWER(e.status) = 'published' OR LOWER(e.status) = 'scheduled')
          AND (e.is_deleted IS NULL OR e.is_deleted = 0)
          AND e.class_id = :class_id
        ORDER BY 
            CASE 
                WHEN e.scheduled_time IS NOT NULL AND TIMESTAMP(COALESCE(e.scheduled_date, CURDATE()), COALESCE(e.scheduled_time, '00:00:00')) > NOW() THEN 1
                WHEN e.scheduled_time IS NOT NULL AND TIMESTAMP(COALESCE(e.scheduled_date, CURDATE()), COALESCE(e.scheduled_time, '00:00:00')) <= NOW() AND (e.end_time IS NULL OR e.end_time >= NOW()) THEN 0
                ELSE 2
            END,
            TIMESTAMP(COALESCE(e.scheduled_date, CURDATE()), COALESCE(e.scheduled_time, '00:00:00')) ASC, e.exam_id DESC
    ";

    $exStmt = $pdo->prepare($examQuery);
    $exStmt->execute([':sid' => $student_id, ':class_id' => $student_class_id]);
    $upcoming_exams = $exStmt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upcoming Assessments Portal - ChronosExam</title>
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
        .countdown-pill {
            font-family: 'JetBrains Mono', monospace, monospace;
            font-weight: 700;
            letter-spacing: 0.5px;
        }
        .live-pulse-dot {
            width: 10px;
            height: 10px;
            background-color: #10b981;
            border-radius: 50%;
            display: inline-block;
            box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
            animation: pulse-ring 1.5s infinite;
        }
        @keyframes pulse-ring {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm px-4 py-2.5 sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="student_dashboard.php">
                <div class="brand-badge" style="width: 32px; height: 32px; font-size: 1.1rem;">C</div>
                <span>Chronos<span class="text-emerald">Exam</span> Student</span>
            </a>

            <div class="d-flex align-items-center gap-3">
                <!-- NAV LINKS -->
                <a href="student_dashboard.php" class="btn btn-sm btn-outline-secondary text-white fw-bold d-none d-md-inline-flex align-items-center gap-1">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
                <a href="upcoming_exams.php" class="btn btn-sm btn-emerald text-white fw-bold d-none d-md-inline-flex align-items-center gap-1">
                    <i class="bi bi-calendar-check"></i> Upcoming Exams
                </a>
                <a href="student_results.php" class="btn btn-sm btn-outline-secondary text-white fw-bold d-none d-md-inline-flex align-items-center gap-1">
                    <i class="bi bi-journal-check"></i> My Results
                </a>

                <!-- IN-APP NOTIFICATION BELL -->
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary position-relative px-2.5 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Notifications">
                        <i class="bi bi-bell-fill fs-6 text-white"></i>
                        <?php if ($unread_count > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger border border-dark" style="font-size: 0.65rem;">
                                <?php echo $unread_count; ?>
                            </span>
                        <?php endif; ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-4 p-2 mt-2" style="min-width: 320px; max-height: 420px; overflow-y: auto;">
                        <li class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <span class="fw-bold small text-uppercase"><i class="bi bi-bell text-emerald me-1"></i> Notifications</span>
                            <?php if ($unread_count > 0): ?>
                                <a href="upcoming_exams.php?mark_notifs_read=1" class="small text-emerald text-decoration-none fw-semibold">Mark all read</a>
                            <?php endif; ?>
                        </li>
                        <?php if (count($notifications) > 0): ?>
                            <?php foreach ($notifications as $notif): ?>
                                <li>
                                    <a class="dropdown-item rounded-3 py-2 px-3 small <?php echo intval($notif['is_read']) === 0 ? 'bg-emerald bg-opacity-10 fw-bold' : ''; ?>" href="<?php echo htmlspecialchars($notif['link'] ?: 'upcoming_exams.php'); ?>?read_notif=<?php echo $notif['id']; ?>">
                                        <div class="d-flex justify-content-between">
                                            <span class="text-emerald"><?php echo htmlspecialchars($notif['title']); ?></span>
                                            <small class="text-muted" style="font-size: 0.7rem;"><?php echo date('d M, H:i', strtotime($notif['created_at'])); ?></small>
                                        </div>
                                        <div class="text-muted text-wrap mt-1" style="font-size: 0.78rem; font-weight: normal;">
                                            <?php echo htmlspecialchars($notif['message']); ?>
                                        </div>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <li class="text-center py-3 text-muted small"><i class="bi bi-check2-circle text-emerald me-1"></i> No unread notifications. You're all caught up!</li>
                        <?php endif; ?>
                    </ul>
                </div>

                <!-- 3-WAY THEME SWITCHER -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Emerald</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li>
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" type="button" onclick="setTheme('signature')">
                                <i class="bi bi-shield-fill-check text-emerald"></i> Signature Emerald
                            </button>
                        </li>
                        <li>
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" type="button" onclick="setTheme('light')">
                                <i class="bi bi-sun-fill text-warning"></i> Light Mode
                            </button>
                        </li>
                        <li>
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2" type="button" onclick="setTheme('dark')">
                                <i class="bi bi-moon-stars-fill text-info"></i> Dark Mode
                            </button>
                        </li>
                    </ul>
                </div>

                <span class="navbar-text text-white small d-none d-md-block">
                    Candidate: <strong class="text-emerald"><?php echo htmlspecialchars($student['full_name'] ?? $student['username']); ?></strong>
                    <span class="badge bg-secondary ms-1"><?php echo htmlspecialchars(!empty($student['class_name']) ? $student['class_name'] : ($student_class ?: 'Candidate')); ?></span>
                </span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <!-- MAIN CONTAINER -->
    <div class="container py-4 py-md-5">

        <!-- HEADER BANNER -->
        <div class="card card-modern p-4 mb-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge bg-emerald bg-opacity-10 text-emerald border border-emerald border-opacity-25 px-3 py-1.5 fw-bold">
                            <i class="bi bi-mortarboard-fill me-1"></i> Cohort: <?php echo htmlspecialchars(!empty($student['class_name']) ? $student['class_name'] : ($student_class ?: 'General Institutional')); ?>
                        </span>
                        <span class="badge bg-secondary px-3 py-1.5">
                            <i class="bi bi-person-badge me-1"></i> Reg: <?php echo htmlspecialchars($register_no); ?>
                        </span>
                    </div>
                    <h2 class="fw-bold mb-1"><i class="bi bi-calendar-week text-emerald me-2"></i>Upcoming & Scheduled Assessments</h2>
                    <p class="text-muted small mb-0">Official schedule of examinations, syllabus blueprints, and live examination portals</p>
                </div>
                <div class="d-flex gap-2">
                    <a href="student_dashboard.php" class="btn btn-outline-secondary fw-bold px-3">
                        <i class="bi bi-arrow-left me-1"></i> Back to Dashboard
                    </a>
                </div>
            </div>
        </div>

        <!-- SEARCH & FILTER BAR -->
        <div class="card card-modern p-3 mb-4">
            <div class="row g-2 align-items-center">
                <div class="col-md-8">
                    <div class="input-group">
                        <span class="input-group-text bg-transparent border-end-0 text-muted"><i class="bi bi-search"></i></span>
                        <input type="text" id="upcomingExamSearch" class="form-control border-start-0 ps-0" placeholder="Search by Assessment Title, Subject, Code, or Faculty...">
                    </div>
                </div>
                <div class="col-md-4 text-end">
                    <span class="text-muted small fw-bold" id="upcomingExamCount">Found <?php echo count($upcoming_exams); ?> scheduled exam(s)</span>
                </div>
            </div>
        </div>

        <!-- UPCOMING EXAM CARDS GRID -->
        <div class="row g-4" id="upcomingExamsGrid">
            <?php if (count($upcoming_exams) > 0): ?>
                <?php foreach ($upcoming_exams as $ex): 
                    $isCompleted = intval($ex['completed_count']) > 0;
                    $schedDate = !empty($ex['scheduled_date']) && $ex['scheduled_date'] !== '0000-00-00' ? $ex['scheduled_date'] : null;
                    $schedTimeStr = !empty($ex['scheduled_time']) ? $ex['scheduled_time'] : null;

                    $fullSchedStr = null;
                    if ($schedDate && $schedTimeStr) {
                        $fullSchedStr = $schedDate . ' ' . $schedTimeStr;
                    } elseif ($schedDate) {
                        $fullSchedStr = $schedDate . ' 00:00:00';
                    } elseif ($schedTimeStr) {
                        $fullSchedStr = $schedTimeStr;
                    }
                    $schedTime = !empty($fullSchedStr) ? strtotime($fullSchedStr) : null;
                    $endTime   = !empty($ex['end_time']) ? strtotime($ex['end_time']) : null;
                    $now       = time();

                    $isLive = false;
                    $isUpcoming = false;
                    $isConcluded = false;

                    if ($schedTime) {
                        if ($now < $schedTime) {
                            $isUpcoming = true;
                        } elseif ($endTime && $now > $endTime) {
                            $isConcluded = true;
                        } else {
                            $isLive = true;
                        }
                    } else {
                        // On-demand exam is always live unless completed
                        $isLive = true;
                    }

                    $isoSched = $schedTime ? date('c', $schedTime) : '';
                    $isoEnd   = $endTime ? date('c', $endTime) : '';
                ?>
                    <div class="col-lg-6 upcoming-exam-card-wrap">
                        <div class="card card-modern h-100 p-4 d-flex flex-column justify-content-between position-relative overflow-hidden">
                            <?php if ($isLive && !$isCompleted): ?>
                                <div class="position-absolute top-0 end-0 px-3 py-1 bg-emerald text-white fw-bold small rounded-bottom-start shadow-sm d-flex align-items-center gap-1.5">
                                    <span class="live-pulse-dot"></span> LIVE NOW
                                </div>
                            <?php endif; ?>

                            <div>
                                <!-- HEADER INFO -->
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div>
                                        <span class="badge bg-emerald bg-opacity-10 text-emerald fw-bold mb-1">
                                            <?php echo htmlspecialchars($ex['exam_code']); ?>
                                        </span>
                                        <h4 class="fw-bold mb-1 text-card-title"><?php echo htmlspecialchars($ex['title']); ?></h4>
                                        <div class="d-flex align-items-center gap-2 text-muted small">
                                            <span><i class="bi bi-book me-1"></i><?php echo htmlspecialchars($ex['subject']); ?></span>
                                            <span>•</span>
                                            <span><i class="bi bi-person me-1"></i><?php echo htmlspecialchars($ex['teacher_name']); ?></span>
                                        </div>
                                    </div>
                                </div>

                                <!-- SCHEDULE METRICS -->
                                <div class="p-3 rounded-3 mb-3 border" style="background-color: var(--table-header);">
                                    <div class="row g-2 small">
                                        <div class="col-sm-6">
                                            <div class="text-muted text-uppercase fw-bold" style="font-size: 0.7rem;">Scheduled Date &amp; Time</div>
                                            <div class="fw-bold text-dark mt-0.5">
                                                <i class="bi bi-calendar-event text-emerald me-1"></i>
                                                <?php 
                                                    if ($schedDate) {
                                                        echo '<span class="text-emerald fw-bold">' . date('d M Y', strtotime($schedDate)) . '</span>';
                                                        if ($schedTimeStr) {
                                                            echo ' <span class="text-muted small">(' . date('h:i A', strtotime($schedTimeStr)) . ')</span>';
                                                        }
                                                    } elseif ($schedTime) {
                                                        echo date('d M Y, h:i A', $schedTime);
                                                    } else {
                                                        echo '<span class="text-muted fst-italic">Immediate / On-Demand</span>';
                                                    }
                                                ?>
                                            </div>
                                        </div>
                                        <div class="col-sm-6">
                                            <div class="text-muted text-uppercase fw-bold" style="font-size: 0.7rem;">Session Duration</div>
                                            <div class="fw-bold text-dark mt-0.5">
                                                <i class="bi bi-stopwatch text-primary me-1"></i>
                                                <?php echo htmlspecialchars($ex['duration']); ?> minutes (<?php echo intval($ex['q_count']); ?> Qs)
                                            </div>
                                        </div>
                                        <?php if ($endTime): ?>
                                            <div class="col-12 mt-2 pt-2 border-top">
                                                <div class="text-muted text-uppercase fw-bold" style="font-size: 0.7rem;">Closing / Deadline</div>
                                                <div class="fw-semibold text-muted">
                                                    <i class="bi bi-calendar-x me-1"></i>
                                                    <?php echo date('d M Y, h:i A', $endTime); ?>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- LIVE COUNTDOWN BADGE -->
                                <?php if ($isUpcoming): ?>
                                    <div class="p-2.5 rounded-3 mb-3 bg-primary bg-opacity-10 border border-primary border-opacity-25 d-flex align-items-center justify-content-between">
                                        <span class="small fw-bold text-primary"><i class="bi bi-hourglass-split me-1"></i> Starts In:</span>
                                        <span class="badge bg-primary text-white countdown-pill countdown-timer" data-target="<?php echo $isoSched; ?>">
                                            Calculating...
                                        </span>
                                    </div>
                                <?php elseif ($isLive && !$isCompleted): ?>
                                    <div class="p-2.5 rounded-3 mb-3 bg-emerald bg-opacity-10 border border-emerald border-opacity-25 d-flex align-items-center justify-content-between">
                                        <span class="small fw-bold text-emerald"><i class="bi bi-broadcast me-1"></i> Examination In Session</span>
                                        <span class="badge bg-emerald text-white fw-bold">PORTAL OPEN</span>
                                    </div>
                                <?php elseif ($isCompleted): ?>
                                    <div class="p-2.5 rounded-3 mb-3 bg-secondary bg-opacity-10 border border-secondary border-opacity-25 d-flex align-items-center justify-content-between">
                                        <span class="small fw-bold text-muted"><i class="bi bi-check-circle-fill text-success me-1"></i> Attempt Submitted</span>
                                        <span class="badge bg-success">COMPLETED</span>
                                    </div>
                                <?php endif; ?>

                                <!-- SYLLABUS & INSTRUCTIONS ACCORDION -->
                                <div class="mb-3">
                                    <button class="btn btn-sm btn-outline-secondary w-100 text-start d-flex justify-content-between align-items-center py-2" type="button" data-bs-toggle="collapse" data-bs-target="#syllCollapse<?php echo $ex['exam_id']; ?>">
                                        <span class="small fw-bold"><i class="bi bi-card-text text-emerald me-1"></i> Syllabus & Candidate Guidelines</span>
                                        <i class="bi bi-chevron-down small"></i>
                                    </button>
                                    <div class="collapse mt-2" id="syllCollapse<?php echo $ex['exam_id']; ?>">
                                        <div class="card card-body border small p-3 bg-light">
                                            <?php if (!empty($ex['syllabus_instructions'])): ?>
                                                <div class="text-dark" style="white-space: pre-wrap;"><?php echo htmlspecialchars($ex['syllabus_instructions']); ?></div>
                                            <?php else: ?>
                                                <div class="text-muted fst-italic">Standard online assessment instructions apply. Please ensure a stable network connection, grant webcam proctoring access when requested, and refrain from switching browser tabs.</div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- ACTION BUTTON -->
                            <div class="mt-3 pt-3 border-top">
                                <?php if ($isCompleted): ?>
                                    <a href="student_results.php" class="btn btn-outline-success fw-bold w-100 py-2.5">
                                        <i class="bi bi-file-earmark-check me-1"></i> View Result & Feedback
                                    </a>
                                <?php elseif ($isLive): ?>
                                    <a href="exam_instructions.php?exam_id=<?php echo $ex['exam_id']; ?>" class="btn btn-emerald fw-bold w-100 py-2.5 shadow-sm d-flex align-items-center justify-content-center gap-2">
                                        <i class="bi bi-door-open-fill"></i> Enter Examination Room
                                    </a>
                                <?php elseif ($isUpcoming): ?>
                                    <button class="btn btn-outline-secondary fw-bold w-100 py-2.5 disabled" disabled title="Opens when scheduled start time arrives">
                                        <i class="bi bi-lock-fill me-1"></i> Scheduled Exam (Locked)
                                    </button>
                                <?php else: ?>
                                    <button class="btn btn-outline-danger fw-bold w-100 py-2.5 disabled" disabled>
                                        <i class="bi bi-slash-circle me-1"></i> Examination Concluded
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="col-12">
                    <div class="card card-modern text-center py-5">
                        <i class="bi bi-calendar-x text-muted display-4 mb-3"></i>
                        <h4 class="fw-bold">No Upcoming Assessments Scheduled</h4>
                        <p class="text-muted small mb-3">There are currently no active or upcoming exams scheduled for your cohort (<strong><?php echo htmlspecialchars(!empty($student['class_name']) ? $student['class_name'] : ($student_class ?: 'General')); ?></strong>).</p>
                        <div>
                            <a href="student_dashboard.php" class="btn btn-emerald fw-bold px-4">
                                <i class="bi bi-speedometer2 me-1"></i> Return to Dashboard
                            </a>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        // Real-Time Countdown Badges Engine
        function updateCountdowns() {
            const timers = document.querySelectorAll('.countdown-timer');
            const now = new Date().getTime();

            timers.forEach(t => {
                const targetIso = t.getAttribute('data-target');
                if (!targetIso) return;

                const targetTime = new Date(targetIso).getTime();
                const diff = targetTime - now;

                if (diff <= 0) {
                    t.textContent = 'Starting Now...';
                    t.className = 'badge bg-success text-white countdown-pill';
                    // Auto reload if just started
                    if (diff > -5000 && !t.hasAttribute('data-reloaded')) {
                        t.setAttribute('data-reloaded', '1');
                        setTimeout(() => window.location.reload(), 2000);
                    }
                    return;
                }

                const days = Math.floor(diff / (1000 * 60 * 60 * 24));
                const hours = Math.floor((diff % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60));
                const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
                const seconds = Math.floor((diff % (1000 * 60)) / 1000);

                let str = '';
                if (days > 0) str += days + 'd ';
                str += String(hours).padStart(2, '0') + 'h ';
                str += String(minutes).padStart(2, '0') + 'm ';
                str += String(seconds).padStart(2, '0') + 's';

                t.textContent = str;
            });
        }

        updateCountdowns();
        setInterval(updateCountdowns, 1000);

        // Real-time Search Filter
        document.getElementById('upcomingExamSearch')?.addEventListener('input', function() {
            const query = this.value.toLowerCase().trim();
            const cards = document.querySelectorAll('.upcoming-exam-card-wrap');
            let count = 0;

            cards.forEach(c => {
                const text = c.textContent.toLowerCase();
                if (!query || text.includes(query)) {
                    c.style.display = '';
                    count++;
                } else {
                    c.style.display = 'none';
                }
            });

            const countEl = document.getElementById('upcomingExamCount');
            if (countEl) countEl.textContent = `Found ${count} scheduled exam(s)`;
        });
    </script>
</body>
</html>
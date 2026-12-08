<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';

// Security Check: Admin role only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

// Handle Resolve Issue (marks it resolved AND notifies the user in-app + by email)
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resolve_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['resolve_id'])) {
    $res_id = intval($_POST['resolve_id'] ?? $_GET['resolve_id']);
    $adminNote = trim((string)($_POST['note'] ?? ($_GET['note'] ?? '')));
    if (strlen($adminNote) > 500) { $adminNote = substr($adminNote, 0, 500); }
    $doReset = (($_POST['reset_pw'] ?? ($_GET['reset_pw'] ?? '')) === '1');

    // Load the report first so we know who to notify
    $issueRow = null;
    try {
        $q = $pdo->prepare("SELECT * FROM issue_reports WHERE id = :id");
        $q->execute([':id' => $res_id]);
        $foundRow = $q->fetch(PDO::FETCH_ASSOC);
        if ($foundRow) { $issueRow = $foundRow; }
    } catch (PDOException $e) {}

    try {
        $pdo->prepare("UPDATE issue_reports SET status = 'Resolved' WHERE id = :id")->execute([':id' => $res_id]);
    } catch (PDOException $e) {}

    $flashParts = [];
    if ($issueRow) {
        require_once 'includes/notify_helper.php';
        $issueType = (string)($issueRow['issue_type'] ?? 'Issue');
        $reporter  = (string)($issueRow['full_name'] ?? 'User');
        $roleHint  = (string)($issueRow['user_role'] ?? ($issueRow['role'] ?? ''));
        $target = chronos_find_user($pdo, $issueRow['user_identifier'] ?? '', $issueRow['email'] ?? '', $roleHint);

        $tempPw = '';
        if ($doReset && $target) {
            $tempPw = chronos_generate_temp_password();
            try {
                $pdo->prepare("UPDATE users SET password = :p, temp_password = NULL WHERE user_id = :id")
                    ->execute([':p' => password_hash($tempPw, PASSWORD_DEFAULT), ':id' => $target['user_id']]);
                $flashParts[] = 'Password reset for ' . $target['username'] . '.';
            } catch (PDOException $e) {
                $tempPw = '';
                $flashParts[] = 'Password reset failed.';
            }
        } elseif ($doReset && !$target) {
            $flashParts[] = 'No matching user account was found, so the password was not reset.';
        }

        if ($target) {
            $notifText = 'Your report "' . $issueType . '" has been resolved by the administrator.';
            if ($adminNote !== '') { $notifText .= ' Message from admin: ' . $adminNote; }
            if ($tempPw !== '') { $notifText .= ' A new temporary password has been issued (check your email or ask the administrator).'; }
            $notifOk = chronos_notify_user($pdo, $target['user_id'], $target['role'], 'Your reported issue was resolved', $notifText, null);
            $flashParts[] = $notifOk ? ('In-app notification sent to ' . $target['username'] . '.') : 'In-app notification failed.';
        } else {
            $flashParts[] = 'No matching user account found, so no in-app notification was sent.';
        }

        $emailTo = trim((string)($issueRow['email'] ?? ''));
        // submit_issue.php stores whatever the reporter typed (often a Reg No) in the email column,
        // so if it is not a valid address use the email on the matching user account instead.
        if (!filter_var($emailTo, FILTER_VALIDATE_EMAIL) && $target) { $emailTo = trim((string)($target['email'] ?? '')); }
        $mailBody = "Hello {$reporter},\n\nYour reported issue (\"{$issueType}\") has been resolved by the administrator.\n";
        if ($adminNote !== '') { $mailBody .= "\nMessage from admin: {$adminNote}\n"; }
        if ($tempPw !== '') { $mailBody .= "\nYour new temporary password: {$tempPw}\nPlease log in and change it as soon as possible.\n"; }
        $mailBody .= "\n- ChronosExam Support";
        list($mailOk, $mailInfo) = chronos_send_mail($emailTo, 'ChronosExam: your reported issue was resolved', $mailBody);
        $flashParts[] = $mailOk ? ('Email sent to ' . $emailTo . '.') : ('Email not sent: ' . $mailInfo . '.');
        if ($tempPw !== '') { $flashParts[] = 'Temporary password (shown once): ' . $tempPw; }
    }
    $_SESSION['support_flash'] = htmlspecialchars(implode(' ', $flashParts), ENT_QUOTES, 'UTF-8');
    header("Location: admin_support.php?resolved=1");
    exit;
}

// Handle Re-open Issue
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reopen_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || isset($_GET['reopen_id'])) {
    $reopen_id = intval($_POST['reopen_id'] ?? $_GET['reopen_id']);
    try {
        $pdo->prepare("UPDATE issue_reports SET status = 'Pending' WHERE id = :id")->execute([':id' => $reopen_id]);
    } catch (PDOException $e) {}
    header("Location: admin_support.php?reopened=1");
    exit;
}

// Handle Delete Issue (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['support_flash'] = "Security token invalid. Deletion aborted.";
        $_SESSION['support_flash_type'] = "alert-danger";
    } else {
        $del_id = intval($_POST['delete_id']);
        try {
            $pdo->prepare("DELETE FROM issue_reports WHERE id = :id")->execute([':id' => $del_id]);
            $_SESSION['support_flash'] = "Issue report deleted successfully.";
            $_SESSION['support_flash_type'] = "alert-info";
        } catch (PDOException $e) {
            error_log("Failed to delete issue report: " . $e->getMessage());
        }
    }
    header("Location: admin_support.php");
    exit;
}

// Handle Purge All Resolved Issues (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['purge_resolved'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['support_flash'] = "Security token invalid. Purge aborted.";
        $_SESSION['support_flash_type'] = "alert-danger";
    } else {
        try {
            $pdo->exec("DELETE FROM issue_reports WHERE LOWER(status) = 'resolved'");
            $_SESSION['support_flash'] = "All resolved issue reports have been purged.";
            $_SESSION['support_flash_type'] = "alert-success";
        } catch (PDOException $e) {
            error_log("Failed to purge resolved issues: " . $e->getMessage());
        }
    }
    header("Location: admin_support.php");
    exit;
}

// Notification feedback
if (isset($_GET['resolved'])) {
    $message = "Issue marked as Resolved successfully.";
    $statusClass = "alert-success";
} elseif (isset($_GET['reopened'])) {
    $message = "Issue status moved back to Pending.";
    $statusClass = "alert-warning";
} elseif (isset($_GET['deleted'])) {
    $message = "Issue report deleted successfully.";
    $statusClass = "alert-info";
} elseif (isset($_GET['purged'])) {
    $message = "All resolved issue reports have been purged.";
    $statusClass = "alert-success";
}

if (!empty($_SESSION['support_flash'])) {
    $message = trim($message . ' ' . $_SESSION['support_flash']);
    unset($_SESSION['support_flash']);
}

// Fetch stats
$totalIssues = 0;
$pendingIssues = 0;
$resolvedIssues = 0;

try {
    $totStmt = $pdo->query("SELECT COUNT(*) FROM issue_reports");
    $totalIssues = intval($totStmt->fetchColumn());

    $penStmt = $pdo->query("SELECT COUNT(*) FROM issue_reports WHERE LOWER(status) = 'pending'");
    $pendingIssues = intval($penStmt->fetchColumn());

    $resStmt = $pdo->query("SELECT COUNT(*) FROM issue_reports WHERE LOWER(status) = 'resolved'");
    $resolvedIssues = intval($resStmt->fetchColumn());
} catch (PDOException $e) {}

// Filtering & Search
$filter = strtolower(trim($_GET['filter'] ?? 'all'));
if (!in_array($filter, ['all', 'pending', 'resolved'], true)) { $filter = 'all'; }
$search = trim($_GET['search'] ?? '');

$where = "WHERE 1=1";
$params = [];

if ($filter === 'pending') {
    $where .= " AND LOWER(status) = 'pending'";
} elseif ($filter === 'resolved') {
    $where .= " AND LOWER(status) = 'resolved'";
}

if (!empty($search)) {
    $where .= " AND (full_name LIKE :s1 OR user_identifier LIKE :s2 OR email LIKE :s3 OR issue_type LIKE :s4 OR description LIKE :s5 OR message LIKE :s6)";
    foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $k) { $params[':' . $k] = "%{$search}%"; }
}

$issuesList = [];
try {
    $listStmt = $pdo->prepare("
        SELECT id, full_name, user_identifier, email, 
               COALESCE(user_role, role, 'student') as role,
               issue_type, 
               COALESCE(description, message, '') as description,
               COALESCE(status, 'Pending') as status, 
               created_at
        FROM issue_reports
        $where
        ORDER BY id DESC
        LIMIT 100
    ");
    $listStmt->execute($params);
    $issuesList = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $issuesList = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Desk & Issue Reports - ChronosExam Admin</title>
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
            transform: translateY(-4px);
            box-shadow: 0 10px 24px rgba(0,0,0,0.08) !important;
        }
        /* ---- Support desk polish ---- */
        .sd-stat-link { display: block; text-decoration: none; color: inherit; height: 100%; }
        .sd-stat-link .card { height: 100%; cursor: pointer; border: 2px solid transparent !important; }
        .sd-stat-link.active .card { border-color: var(--sd-accent) !important; box-shadow: 0 0 0 3px color-mix(in srgb, var(--sd-accent) 25%, transparent) !important; }
        .sd-stat-icon { width: 52px; height: 52px; flex: 0 0 52px; display: inline-flex; align-items: center; justify-content: center; border-radius: 12px; color: #fff; }
        #ticketsPanel { scroll-margin-top: 80px; }
        .sd-name { color: var(--text-main) !important; font-weight: 700; }
        .sd-ident { color: var(--text-light) !important; font-size: 0.78rem; }
        .sd-act { height: 36px; display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; padding: 0 0.85rem; white-space: nowrap; border-radius: 0.5rem; font-size: 0.85rem; }
        .sd-act-icon { width: 36px; padding: 0; }
        .pulse-pending {
            animation: pulseWarning 2s infinite ease-in-out;
        }
        @keyframes pulseWarning {
            0%, 100% { transform: scale(1); opacity: 1; }
            50% { transform: scale(1.08); opacity: 0.85; }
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
                    <line class="svg-clock-hand-hour" id="spClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="spClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="spClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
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

    <!-- MAIN LAYOUT -->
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
                    <a href="admin_support.php" class="list-group-item active mb-1">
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
                
                <!-- HEADER & BREADCRUMB -->
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
                    <div>
                        <h2 class="fw-bold mb-1"><i class="bi bi-life-preserver text-emerald me-2"></i>Admin Support Desk</h2>
                        <p class="text-muted mb-0">Track, resolve, and audit student & faculty assistance requests</p>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <?php if ($resolvedIssues > 0): ?>
                            <form method="POST" action="admin_support.php" class="d-inline" onsubmit="return confirm('Permanently delete all resolved issue tickets?');">
                                <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                <input type="hidden" name="purge_resolved" value="1">
                                <button type="submit" class="btn btn-outline-danger btn-sm fw-bold px-3">
                                    <i class="bi bi-trash3 me-1"></i> Purge Resolved (<?php echo $resolvedIssues; ?>)
                                </button>
                            </form>
                        <?php endif; ?>
                        <a href="admin_dashboard.php" class="btn btn-outline-secondary btn-sm fw-bold px-3">
                            <i class="bi bi-arrow-left me-1"></i> Back to Dashboard
                        </a>
                    </div>
                </div>

                <?php if (!empty($message)): ?>
                    <div class="alert <?php echo $statusClass; ?> alert-dismissible fade show rounded-3 shadow-sm mb-4" role="alert">
                        <i class="bi bi-info-circle-fill me-2"></i> <?php echo $message; ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <!-- STATS CARDS (click a card to list only those tickets) -->
                <?php
                $sdCards = [
                    ['key' => 'all',      'label' => 'Total Issues Submitted', 'value' => $totalIssues,    'color' => '#3b82f6', 'bg' => 'rgba(59,130,246,0.12)', 'icon' => 'bi-inbox'],
                    ['key' => 'pending',  'label' => 'Pending Review',         'value' => $pendingIssues,  'color' => '#ef4444', 'bg' => 'rgba(239,68,68,0.12)',  'icon' => 'bi-exclamation-octagon'],
                    ['key' => 'resolved', 'label' => 'Resolved Issues',        'value' => $resolvedIssues, 'color' => '#10b981', 'bg' => 'rgba(16,185,129,0.12)', 'icon' => 'bi-check-circle'],
                ];
                ?>
                <div class="row g-3 mb-4">
                    <?php foreach ($sdCards as $sc): ?>
                        <div class="col-12 col-md-4">
                            <a href="admin_support.php?filter=<?php echo $sc['key']; ?>#ticketsPanel" class="sd-stat-link <?php echo ($filter === $sc['key'] && $search === '') ? 'active' : ''; ?>" style="--sd-accent: <?php echo $sc['color']; ?>;" title="Show: <?php echo htmlspecialchars($sc['label']); ?>">
                                <div class="card card-modern p-3 hover-card shadow-sm" style="background: linear-gradient(135deg, <?php echo $sc['bg']; ?> 0%, rgba(255,255,255,0.02) 100%);">
                                    <div class="d-flex align-items-center justify-content-between gap-2">
                                        <div>
                                            <div class="small text-muted fw-bold text-uppercase"><?php echo $sc['label']; ?></div>
                                            <h2 class="fw-bold mb-0 mt-1 <?php echo ($sc['key'] === 'pending' && $pendingIssues > 0) ? 'pulse-pending' : ''; ?>" style="color: <?php echo $sc['color']; ?>;"><?php echo $sc['value']; ?></h2>
                                        </div>
                                        <div class="sd-stat-icon shadow-sm" style="background-color: <?php echo $sc['color']; ?>;"><i class="bi <?php echo $sc['icon']; ?> fs-4"></i></div>
                                    </div>
                                </div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- TABLE CARD WITH FILTER CONTROLS -->
                <div class="card card-modern border-0 shadow-sm" id="ticketsPanel">
                    <div class="card-header bg-transparent py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <!-- Filter Tabs -->
                        <div class="btn-group" role="group">
                            <a href="admin_support.php?filter=all<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="btn btn-sm <?php echo $filter === 'all' ? 'btn-emerald fw-bold' : 'btn-outline-secondary'; ?>">
                                All Tickets (<?php echo $totalIssues; ?>)
                            </a>
                            <a href="admin_support.php?filter=pending<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="btn btn-sm <?php echo $filter === 'pending' ? 'btn-danger fw-bold' : 'btn-outline-secondary'; ?>">
                                Pending (<?php echo $pendingIssues; ?>)
                            </a>
                            <a href="admin_support.php?filter=resolved<?php echo !empty($search) ? '&search=' . urlencode($search) : ''; ?>" class="btn btn-sm <?php echo $filter === 'resolved' ? 'btn-success fw-bold' : 'btn-outline-secondary'; ?>">
                                Resolved (<?php echo $resolvedIssues; ?>)
                            </a>
                        </div>

                        <!-- Search Form -->
                        <form method="GET" action="admin_support.php" class="d-flex align-items-center gap-2">
                            <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
                            <div class="input-group input-group-sm" style="min-width: 260px;">
                                <span class="input-group-text bg-body-tertiary border-end-0"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" class="form-control border-start-0" placeholder="Search name, ID, issue..." value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                            <button type="submit" class="btn btn-sm btn-emerald fw-bold px-3">Search</button>
                            <?php if (!empty($search)): ?>
                                <a href="admin_support.php?filter=<?php echo htmlspecialchars($filter); ?>" class="btn btn-sm btn-outline-secondary">Clear</a>
                            <?php endif; ?>
                        </form>
                    </div>

                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4 py-3" style="width: 60px;">#ID</th>
                                        <th class="py-3">Reporter</th>
                                        <th class="py-3">Role</th>
                                        <th class="py-3">Issue Category</th>
                                        <th class="py-3" style="max-width: 320px;">Message / Description</th>
                                        <th class="py-3">Date Submitted</th>
                                        <th class="py-3">Status</th>
                                        <th class="pe-4 py-3 text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($issuesList) > 0): ?>
                                        <?php foreach ($issuesList as $iss): 
                                            $isResolved = (strtolower($iss['status']) === 'resolved');
                                            $roleBadge = strtolower($iss['role']) === 'teacher' ? 'bg-primary-subtle text-primary' : 'bg-info-subtle text-info';
                                        ?>
                                            <tr>
                                                <td class="ps-4 fw-bold text-muted">#<?php echo $iss['id']; ?></td>
                                                <td>
                                                    <div class="sd-name"><?php echo htmlspecialchars($iss['full_name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                                    <small class="sd-ident font-monospace"><?php echo htmlspecialchars($iss['user_identifier'] ?: ($iss['email'] ?: '-'), ENT_QUOTES, 'UTF-8'); ?></small>
                                                </td>
                                                <td>
                                                    <span class="badge <?php echo $roleBadge; ?> px-2 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;">
                                                        <?php echo htmlspecialchars($iss['role'], ENT_QUOTES, 'UTF-8'); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge bg-secondary-subtle text-secondary px-2 py-1 fw-bold">
                                                        <i class="bi bi-tag-fill me-1"></i><?php echo htmlspecialchars($iss['issue_type'] ?: 'General', ENT_QUOTES, 'UTF-8'); ?>
                                                    </span>
                                                </td>
                                                <td style="max-width: 320px;">
                                                    <div class="text-break small text-muted" style="max-height: 80px; overflow-y: auto;">
                                                        <?php echo nl2br(htmlspecialchars($iss['description'] ?: ($iss['message'] ?? ''), ENT_QUOTES, 'UTF-8')); ?>
                                                    </div>
                                                </td>
                                                <td class="small text-muted">
                                                    <?php echo !empty($iss['created_at']) ? date('M d, Y h:i A', strtotime($iss['created_at'])) : '-'; ?>
                                                </td>
                                                <td>
                                                    <?php if ($isResolved): ?>
                                                        <span class="badge bg-emerald-subtle text-emerald px-2.5 py-1.5 fw-bold">
                                                            <i class="bi bi-check-circle-fill me-1"></i> Resolved
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge bg-danger-subtle text-danger px-2.5 py-1.5 fw-bold pulse-pending">
                                                            <i class="bi bi-clock-history me-1"></i> Pending
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="pe-4 text-end">
                                                    <div class="d-flex align-items-center justify-content-end gap-2 flex-nowrap">
                                                        <?php if (!$isResolved): ?>
                                                            <a href="admin_support.php?resolve_id=<?php echo $iss['id']; ?>" onclick="return chronosResolve(this, <?php echo htmlspecialchars(json_encode((string)$iss['issue_type']), ENT_QUOTES); ?>);" class="btn btn-success sd-act fw-bold" title="Mark Resolved">
                                                                <i class="bi bi-check-lg me-1"></i> Resolve
                                                            </a>
                                                        <?php else: ?>
                                                            <a href="admin_support.php?reopen_id=<?php echo $iss['id']; ?>" class="btn btn-outline-warning sd-act sd-act-icon" title="Re-open Ticket">
                                                                <i class="bi bi-arrow-counterclockwise"></i>
                                                            </a>
                                                        <?php endif; ?>
                                                        
                                                        <form method="POST" action="admin_support.php" class="d-inline" onsubmit="return confirm('Permanently delete ticket #<?php echo $iss['id']; ?>?');">
                                                            <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                                            <input type="hidden" name="delete_id" value="<?php echo $iss['id']; ?>">
                                                            <button type="submit" class="btn btn-outline-danger sd-act sd-act-icon" title="Delete Ticket">
                                                                <i class="bi bi-trash"></i>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="8" class="text-center py-5 text-muted">
                                                <i class="bi bi-inbox fs-1 d-block mb-2 text-secondary opacity-50"></i>
                                                <h6 class="fw-bold mb-1">No Support Tickets Found</h6>
                                                <p class="small text-muted mb-0">No issue reports matching your current filter criteria.</p>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- Live SVG Clock Hands Sync Script -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        function syncSupportClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('spClockHour');
            const mEl = document.getElementById('spClockMinute');
            const sEl = document.getElementById('spClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }
        syncSupportClock();
        setInterval(syncSupportClock, 1000);
    </script>
<script>
function chronosResolve(el, issueType) {
    var note = prompt('Optional note to include in the user\'s notification and email (e.g. "Your password was reset"). Leave blank to send none. Press Cancel to stop.', '');
    if (note === null) { return false; }
    var url = el.getAttribute('href') + '&note=' + encodeURIComponent(note);
    if (/password|login|account|access/i.test(issueType || '')) {
        if (confirm('Also generate a NEW temporary password and email it to the user?\n\nOK = reset password\nCancel = resolve without resetting')) {
            url += '&reset_pw=1';
        }
    }
    window.location.href = url;
    return false;
}
</script>
</body>
</html>
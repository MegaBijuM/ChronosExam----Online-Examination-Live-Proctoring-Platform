<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';

// Security Check: Only admin can access system audit logs
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

// Handle Clear All Logs (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_logs']) && $_POST['clear_logs'] === '1') {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Invalid or expired security token. Deletion aborted.";
        $statusClass = "alert-danger";
    } else {
        try {
            $pdo->exec("TRUNCATE TABLE auth_logs");
            $message = "All authentication audit logs have been successfully cleared.";
            $statusClass = "alert-success";
        } catch (PDOException $e) {
            try {
                $pdo->exec("DELETE FROM auth_logs");
                $message = "All authentication audit logs have been deleted.";
                $statusClass = "alert-success";
            } catch (PDOException $e2) {
                error_log("Error clearing audit logs: " . $e2->getMessage());
                $message = "Error clearing audit logs.";
                $statusClass = "alert-danger";
            }
        }
    }
}

// Handle Delete Single Log (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Invalid or expired security token. Deletion aborted.";
        $statusClass = "alert-danger";
    } else {
        $del_id = intval($_POST['delete_id']);
        try {
            $pdo->prepare("DELETE FROM auth_logs WHERE id = :id")->execute([':id' => $del_id]);
            $message = "Audit log entry #{$del_id} deleted successfully.";
            $statusClass = "alert-info";
        } catch (PDOException $e) {
            error_log("Failed to delete log entry: " . $e->getMessage());
            $message = "Failed to delete log entry.";
            $statusClass = "alert-danger";
        }
    }
}

// Fetch Log Stats
$totalEvents = 0;
$totalLogins = 0;
$totalLogouts = 0;
$todayEvents = 0;

try {
    $totStmt = $pdo->query("SELECT COUNT(*) FROM auth_logs");
    $totalEvents = intval($totStmt->fetchColumn());

    $linStmt = $pdo->query("SELECT COUNT(*) FROM auth_logs WHERE LOWER(action) = 'login'");
    $totalLogins = intval($linStmt->fetchColumn());

    $loutStmt = $pdo->query("SELECT COUNT(*) FROM auth_logs WHERE LOWER(action) = 'logout'");
    $totalLogouts = intval($loutStmt->fetchColumn());

    $tdyStmt = $pdo->query("SELECT COUNT(*) FROM auth_logs WHERE DATE(timestamp) = CURDATE()");
    $todayEvents = intval($tdyStmt->fetchColumn());
} catch (PDOException $e) {}

// Filtering & Search
$roleFilter   = strtolower(trim($_GET['role'] ?? 'all'));
$actionFilter = strtolower(trim($_GET['action'] ?? 'all'));
$period       = strtolower(trim($_GET['period'] ?? 'all'));
$search       = trim($_GET['search'] ?? '');

if (!in_array($roleFilter, ['all', 'student', 'teacher', 'admin'], true))  { $roleFilter = 'all'; }
if (!in_array($actionFilter, ['all', 'login', 'logout'], true))            { $actionFilter = 'all'; }
if (!in_array($period, ['all', 'today'], true))                            { $period = 'all'; }

$where  = "WHERE 1=1";
$params = [];

if ($roleFilter !== 'all') {
    $where .= " AND LOWER(al.role) = :role";
    $params[':role'] = $roleFilter;
}
if ($actionFilter !== 'all') {
    $where .= " AND LOWER(al.action) = :action";
    $params[':action'] = $actionFilter;
}
if ($period === 'today') {
    $where .= " AND DATE(al.timestamp) = CURDATE()";
}
if ($search !== '') {
    // each placeholder is used once (re-using one named placeholder is fragile in PDO)
    $where .= " AND (al.user_id LIKE :s1 OR u.username LIKE :s2 OR u.full_name LIKE :s3 OR u.reg_no LIKE :s4 OR u.email LIKE :s5)";
    $like = '%' . $search . '%';
    foreach (['s1', 's2', 's3', 's4', 's5'] as $k) { $params[':' . $k] = $like; }
}

// auth_logs is utf8mb4_unicode_ci while users is utf8mb4_general_ci. Joining them without an explicit
// COLLATE raised "Illegal mix of collations", the old code swallowed that error and fell back to an
// unfiltered "SELECT *" - which is why the filters appeared to do nothing and names showed as "User #1".
$fromSql = "
    FROM auth_logs al
    LEFT JOIN users u ON CAST(u.user_id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci = al.user_id COLLATE utf8mb4_unicode_ci
    $where
";

$logsList = [];
$matchTotal = 0;
try {
    $logStmt = $pdo->prepare("
        SELECT al.id, al.user_id, al.role, al.action, al.timestamp,
               u.username, u.full_name, u.reg_no, u.email
        $fromSql
        ORDER BY al.timestamp DESC, al.id DESC
        LIMIT 100
    ");
    $logStmt->execute($params);
    $logsList = $logStmt->fetchAll(PDO::FETCH_ASSOC);

    $cntStmt = $pdo->prepare("SELECT COUNT(*) $fromSql");
    $cntStmt->execute($params);
    $matchTotal = intval($cntStmt->fetchColumn());
} catch (PDOException $e) {
    $message = "Could not load audit logs: " . htmlspecialchars($e->getMessage());
    $statusClass = "alert-danger";
}

// Which stat card (if any) is the active view
$activeCard = 'none';
if ($roleFilter === 'all' && $actionFilter === 'all' && $period === 'all' && $search === '') { $activeCard = 'all'; }
elseif ($actionFilter === 'login'  && $period === 'all') { $activeCard = 'login'; }
elseif ($actionFilter === 'logout' && $period === 'all') { $activeCard = 'logout'; }
elseif ($period === 'today' && $actionFilter === 'all')  { $activeCard = 'today'; }

$viewLabels = ['all' => 'All events', 'login' => 'Logins only', 'logout' => 'Logouts only', 'today' => "Today's activity", 'none' => 'Custom filter'];
$statCards = [
    ['key' => 'all',    'url' => 'admin_auth_logs.php',               'label' => 'Total Auth Events', 'value' => $totalEvents,  'color' => '#3b82f6', 'icon' => 'bi-shield-shaded',       'bg' => 'rgba(59,130,246,0.12)'],
    ['key' => 'login',  'url' => 'admin_auth_logs.php?action=login',  'label' => 'Total Logins',      'value' => $totalLogins,  'color' => '#10b981', 'icon' => 'bi-box-arrow-in-right', 'bg' => 'rgba(16,185,129,0.12)'],
    ['key' => 'logout', 'url' => 'admin_auth_logs.php?action=logout', 'label' => 'Total Logouts',     'value' => $totalLogouts, 'color' => '#f59e0b', 'icon' => 'bi-box-arrow-left',     'bg' => 'rgba(245,158,11,0.12)'],
    ['key' => 'today',  'url' => 'admin_auth_logs.php?period=today',  'label' => "Today's Activity",  'value' => $todayEvents,  'color' => '#8b5cf6', 'icon' => 'bi-clock-history',      'bg' => 'rgba(139,92,246,0.12)'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Authentication Logs - ChronosExam Admin</title>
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

        /* ---- Auth log page layout ---- */
        .al-stat-link { display: block; text-decoration: none; color: inherit; height: 100%; }
        .al-stat-link .card { height: 100%; cursor: pointer; border: 2px solid transparent !important; }
        .al-stat-link.active .card { border-color: var(--al-accent) !important; box-shadow: 0 0 0 3px color-mix(in srgb, var(--al-accent) 25%, transparent) !important; }
        .al-stat-icon { width: 52px; height: 52px; flex: 0 0 52px; display: inline-flex; align-items: center; justify-content: center; border-radius: 12px; color: #fff; }
        #logsPanel { scroll-margin-top: 80px; }

        .al-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; flex: 1 1 auto; margin: 0; }
        .al-toolbar .form-select { width: auto; min-width: 150px; height: 40px; }
        .al-search { flex: 1 1 240px; min-width: 220px; max-width: 360px; display: flex; }
        .al-search .input-group-text, .al-search .form-control { height: 40px; }

        .al-btn { height: 40px; display: inline-flex; align-items: center; justify-content: center; gap: 0.4rem;
                  padding: 0 1rem; font-weight: 700; font-size: 0.875rem; line-height: 1; white-space: nowrap; border-radius: 0.5rem; }
        .al-icon-btn { width: 34px; height: 34px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 0.5rem; }
        .al-header-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; }
        .al-name { color: var(--text-main) !important; font-weight: 700; }
        .al-view-badge { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.35rem 0.75rem; border-radius: 999px;
                         background: rgba(16,185,129,0.14); color: var(--text-main); font-weight: 700; font-size: 0.8rem; }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION BAR -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm sticky-top py-2.5">
        <div class="container-fluid px-4">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="admin_dashboard.php">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:30px; height:30px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="alClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="alClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="alClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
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
                    <a href="admin_support.php" class="list-group-item mb-1">
                        <i class="bi bi-life-preserver me-2 text-warning"></i> Support Desk
                    </a>
                    <a href="admin_auth_logs.php" class="list-group-item active mb-1">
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
                
                <!-- HEADER & ACTIONS -->
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
                    <div>
                        <h2 class="fw-bold mb-1"><i class="bi bi-shield-lock text-emerald me-2"></i>Authentication Audit Logs</h2>
                        <p class="text-muted mb-0">Live audit trail of student, teacher, and administrative sign-ins and sign-outs</p>
                    </div>
                    <div class="al-header-actions">
                        <?php if ($totalEvents > 0): ?>
                            <form method="POST" action="admin_auth_logs.php" class="d-inline" onsubmit="return confirm('WARNING: Are you sure you want to permanently delete all authentication audit logs? This cannot be undone.');">
                                <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                <input type="hidden" name="clear_logs" value="1">
                                <button type="submit" class="btn btn-outline-danger al-btn">
                                    <i class="bi bi-trash3-fill me-1"></i> Clear All Logs
                                </button>
                            </form>
                        <?php endif; ?>
                        <a href="admin_dashboard.php" class="btn btn-outline-secondary al-btn">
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

                <!-- STATS CARDS (click a card to list only those events) -->
                <div class="row g-3 mb-4">
                    <?php foreach ($statCards as $sc): ?>
                        <div class="col-6 col-md-3">
                            <a href="<?php echo $sc['url']; ?>#logsPanel" class="al-stat-link <?php echo $activeCard === $sc['key'] ? 'active' : ''; ?>" style="--al-accent: <?php echo $sc['color']; ?>;" title="Show: <?php echo htmlspecialchars($sc['label']); ?>">
                                <div class="card card-modern p-3 hover-card shadow-sm" style="background: linear-gradient(135deg, <?php echo $sc['bg']; ?> 0%, rgba(255,255,255,0.02) 100%);">
                                    <div class="d-flex align-items-center justify-content-between gap-2">
                                        <div>
                                            <div class="small text-muted fw-bold text-uppercase"><?php echo $sc['label']; ?></div>
                                            <h2 class="fw-bold mb-0 mt-1" style="color: <?php echo $sc['color']; ?>;"><?php echo $sc['value']; ?></h2>
                                        </div>
                                        <div class="al-stat-icon shadow-sm" style="background-color: <?php echo $sc['color']; ?>;">
                                            <i class="bi <?php echo $sc['icon']; ?> fs-4"></i>
                                        </div>
                                    </div>
                                </div>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- FILTER CONTROLS & TABLE CARD -->
                <div class="card card-modern border-0 shadow-sm" id="logsPanel">
                    <div class="card-header bg-transparent py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <!-- Filters -->
                        <form method="GET" action="admin_auth_logs.php#logsPanel" class="al-toolbar">
                            <select name="role" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Role">
                                <option value="all" <?php echo $roleFilter === 'all' ? 'selected' : ''; ?>>All Roles</option>
                                <option value="student" <?php echo $roleFilter === 'student' ? 'selected' : ''; ?>>Students</option>
                                <option value="teacher" <?php echo $roleFilter === 'teacher' ? 'selected' : ''; ?>>Teachers</option>
                                <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admins</option>
                            </select>

                            <select name="action" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Action">
                                <option value="all" <?php echo $actionFilter === 'all' ? 'selected' : ''; ?>>All Actions</option>
                                <option value="login" <?php echo $actionFilter === 'login' ? 'selected' : ''; ?>>Login Only</option>
                                <option value="logout" <?php echo $actionFilter === 'logout' ? 'selected' : ''; ?>>Logout Only</option>
                            </select>

                            <select name="period" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Period">
                                <option value="all" <?php echo $period === 'all' ? 'selected' : ''; ?>>All Time</option>
                                <option value="today" <?php echo $period === 'today' ? 'selected' : ''; ?>>Today</option>
                            </select>

                            <div class="input-group input-group-sm al-search">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" name="search" class="form-control" placeholder="Search user ID, name, reg no..." value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                            <button type="submit" class="btn btn-emerald al-btn"><i class="bi bi-funnel-fill"></i> Filter</button>
                            <?php if ($activeCard !== 'all'): ?>
                                <a href="admin_auth_logs.php#logsPanel" class="btn btn-outline-secondary al-btn"><i class="bi bi-x-circle"></i> Reset</a>
                            <?php endif; ?>
                        </form>

                        <div class="d-flex align-items-center gap-3 flex-wrap">
                            <span class="al-view-badge"><i class="bi bi-eye-fill"></i> <?php echo htmlspecialchars($viewLabels[$activeCard]); ?></span>
                            <div class="small text-muted fw-bold">
                                Showing <strong><?php echo count($logsList); ?></strong> of <strong><?php echo $matchTotal; ?></strong> matching
                            </div>
                        </div>
                    </div>

                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4 py-3" style="width: 70px;">#ID</th>
                                        <th class="py-3">Account Identifier</th>
                                        <th class="py-3">User Role</th>
                                        <th class="py-3">Event Action</th>
                                        <th class="py-3">Timestamp</th>
                                        <th class="pe-4 py-3 text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (count($logsList) > 0): ?>
                                        <?php foreach ($logsList as $log): 
                                            $isLogin = (strtolower($log['action'] ?? '') === 'login');
                                            $roleLower = strtolower($log['role'] ?? '');
                                            $roleBadgeClass = ($roleLower === 'admin') ? 'bg-danger-subtle text-danger' : (($roleLower === 'teacher') ? 'bg-primary-subtle text-primary' : 'bg-info-subtle text-info');
                                            $userNameDisplay = !empty($log['full_name']) ? $log['full_name'] : (!empty($log['username']) ? $log['username'] : 'User #' . $log['user_id']);
                                        ?>
                                            <tr>
                                                <td class="ps-4 fw-bold text-muted">#<?php echo $log['id']; ?></td>
                                                <td>
                                                    <div class="al-name"><?php echo htmlspecialchars($userNameDisplay); ?></div>
                                                    <small class="text-muted font-monospace">UID: <?php echo htmlspecialchars($log['user_id']); ?></small>
                                                </td>
                                                <td>
                                                    <span class="badge <?php echo $roleBadgeClass; ?> px-2.5 py-1 text-uppercase fw-semibold" style="font-size: 0.72rem;">
                                                        <?php echo htmlspecialchars($log['role'] ?? ''); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php if ($isLogin): ?>
                                                        <span class="badge bg-emerald-subtle text-emerald px-2.5 py-1.5 fw-bold">
                                                            <i class="bi bi-box-arrow-in-right me-1"></i> Login
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge bg-warning-subtle text-warning px-2.5 py-1.5 fw-bold" style="color: #d97706 !important;">
                                                            <i class="bi bi-box-arrow-left me-1"></i> Logout
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="small text-muted font-monospace">
                                                    <i class="bi bi-clock me-1 text-secondary"></i>
                                                    <?php echo !empty($log['timestamp']) ? date('M d, Y - h:i:s A', strtotime($log['timestamp'])) : '-'; ?>
                                                </td>
                                                <td class="pe-4 text-end">
                                                    <form method="POST" action="admin_auth_logs.php" class="d-inline" onsubmit="return confirm('Delete this log entry?');">
                                                        <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                                        <input type="hidden" name="delete_id" value="<?php echo $log['id']; ?>">
                                                        <button type="submit" class="btn btn-outline-danger al-icon-btn" title="Delete Log Entry">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr>
                                            <td colspan="6" class="text-center py-5 text-muted">
                                                <i class="bi bi-shield-x fs-1 d-block mb-2 text-secondary opacity-50"></i>
                                                <h6 class="fw-bold mb-1">No Authentication Logs Found</h6>
                                                <p class="small text-muted mb-0">Logs will appear automatically whenever users log in or out.</p>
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
        function syncAuthClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('alClockHour');
            const mEl = document.getElementById('alClockMinute');
            const sEl = document.getElementById('alClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }
        syncAuthClock();
        setInterval(syncAuthClock, 1000);
    </script>
</body>
</html>
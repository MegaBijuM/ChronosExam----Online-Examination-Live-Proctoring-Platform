<?php
session_start();
require 'includes/db.php';

// Security Check: Only logged-in Admins can access
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

// Handle Add Teacher Form Submission (Phone is optional)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_teacher'])) {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');

    if (empty($username)) {
        $message = "Please enter Staff ID / Username.";
        $statusClass = "alert-danger";
    } else {
        $checkStmt = $pdo->prepare("SELECT user_id FROM users WHERE username = :username");
        $checkStmt->execute([':username' => $username]);
        if ($checkStmt->rowCount() > 0) {
            $message = "This Staff ID/Username is already registered!";
            $statusClass = "alert-danger";
        } else {
            // Auto-generate password if left blank by admin
            $raw_password = !empty($password) ? $password : ('Tch' . rand(1000, 9999));
            $hashed = password_hash($raw_password, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT INTO users (username, password, temp_password, email, phone, role, status) VALUES (:username, :password, NULL, :email, :phone, 'teacher', 'active')");
            $stmt->execute([
                ':username'  => $username,
                ':password'  => $hashed,
                ':email'     => !empty($email) ? $email : null,
                ':phone'     => !empty($phone) ? $phone : null
            ]);
            $message = "Teacher account created successfully! Username: <strong>" . htmlspecialchars($username) . "</strong> &bull; Temporary Password: <span class='badge bg-dark font-monospace px-2 py-1'>" . htmlspecialchars($raw_password) . "</span> (Please record this temporary password now; it will not be displayed again.)";
            $statusClass = "alert-success";
        }
    }
}

// Handle 1-click Reset Teacher Password Action (AJAX)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_teacher_password') {
    header('Content-Type: application/json');
    $uid = intval($_POST['user_id'] ?? 0);
    if ($uid <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid teacher ID']);
        exit;
    }
    $newRaw = 'Tch' . rand(1000, 9999);
    $newHash = password_hash($newRaw, PASSWORD_DEFAULT);
    $upd = $pdo->prepare("UPDATE users SET password = :p, temp_password = NULL WHERE user_id = :id AND role = 'teacher'");
    $upd->execute([':p' => $newHash, ':id' => $uid]);
    echo json_encode(['status' => 'success', 'temp_password' => $newRaw]);
    exit;
}

// Handle Instant Block / Unblock Toggle Action
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_status_id']) && chronos_verify_csrf($_POST['csrf_token'] ?? '')) || (isset($_GET['toggle_status_id']) && isset($_GET['status']))) {
    $toggle_id = intval($_POST['toggle_status_id'] ?? $_GET['toggle_status_id']);
    $st_val = $_POST['status'] ?? ($_GET['status'] ?? '');
    $new_status = ($st_val === 'blocked') ? 'blocked' : 'active';
    $toggleStmt = $pdo->prepare("UPDATE users SET status = :status WHERE user_id = :id AND role = 'teacher'");
    $toggleStmt->execute([':status' => $new_status, ':id' => $toggle_id]);
    header("Location: admin_teachers.php");
    exit;
}

if (empty($_SESSION['csrf_teacher_bulk'])) {
    $_SESSION['csrf_teacher_bulk'] = bin2hex(random_bytes(16));
}

if (isset($_SESSION['flash_teacher_msg'])) {
    $message = $_SESSION['flash_teacher_msg'];
    $statusClass = $_SESSION['flash_teacher_cls'] ?? 'alert-info';
    unset($_SESSION['flash_teacher_msg'], $_SESSION['flash_teacher_cls']);
}

// Handle selective actions (delete / export selected teachers)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_action'])) {
    $tIds = (isset($_POST['ids']) && is_array($_POST['ids'])) ? array_unique(array_map('intval', $_POST['ids'])) : [];
    $tIds = array_values(array_filter($tIds, function ($v) { return $v > 0; }));
    $tokenOk = hash_equals((string)($_SESSION['csrf_teacher_bulk'] ?? ''), (string)($_POST['csrf'] ?? ''));
    $bulkAction = (string)$_POST['bulk_action'];

    if (!$tokenOk) {
        $_SESSION['flash_teacher_msg'] = "Security token expired. Please reload the page and try again.";
        $_SESSION['flash_teacher_cls'] = "alert-danger";
    } elseif (empty($tIds)) {
        $_SESSION['flash_teacher_msg'] = "No teachers were selected.";
        $_SESSION['flash_teacher_cls'] = "alert-warning";
    } elseif ($bulkAction === 'export') {
        $marks = implode(',', array_fill(0, count($tIds), '?'));
        $exStmt = $pdo->prepare("SELECT user_id, username, email, phone, status, created_at FROM users WHERE role = 'teacher' AND user_id IN ($marks) ORDER BY user_id ASC");
        $exStmt->execute($tIds);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=teachers_export_' . date('Y-m-d_His') . '.csv');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['ID', 'Staff ID / Username', 'Email', 'Phone', 'Status', 'Created On']);
        while ($r = $exStmt->fetch(PDO::FETCH_ASSOC)) {
            fputcsv($out, $r);
        }
        fclose($out);
        exit;
    } elseif ($bulkAction === 'delete') {
        $tDeleted = 0;
        $tFailed = 0;
        $tDel = $pdo->prepare("DELETE FROM users WHERE user_id = :id AND role = 'teacher'");
        foreach ($tIds as $tid) {
            try {
                $tDel->execute([':id' => $tid]);
                $tDeleted += $tDel->rowCount();
            } catch (PDOException $e) {
                $tFailed++;
            }
        }
        $msg = "Deleted <strong>{$tDeleted}</strong> teacher account(s).";
        if ($tFailed > 0) { $msg .= " <strong>{$tFailed}</strong> could not be deleted (they still own exams or other linked data)."; }
        $_SESSION['flash_teacher_msg'] = $msg;
        $_SESSION['flash_teacher_cls'] = ($tFailed > 0) ? "alert-warning" : "alert-success";
    }
    header("Location: admin_teachers.php");
    exit;
}

// Handle Delete Teacher Action (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Invalid or expired security token. Deletion aborted.";
        $statusClass = "alert-danger";
    } else {
        $del_id = intval($_POST['delete_id']);
        $delStmt = $pdo->prepare("DELETE FROM users WHERE user_id = :id AND role = 'teacher'");
        $delStmt->execute([':id' => $del_id]);
        $message = "Teacher account deleted successfully.";
        $statusClass = "alert-warning";
    }
}

// Handle Edit Teacher Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_teacher'])) {
    $edit_id = intval($_POST['user_id'] ?? 0);
    $edit_username = trim($_POST['username'] ?? '');
    $edit_password = $_POST['password'] ?? '';
    $edit_email = trim($_POST['email'] ?? '');
    $edit_phone = trim($_POST['phone'] ?? '');

    if (empty($edit_username)) {
        $message = "Username cannot be empty.";
        $statusClass = "alert-danger";
    } else {
        if (!empty($edit_password)) {
            $hashed = password_hash($edit_password, PASSWORD_DEFAULT);
            $updStmt = $pdo->prepare("UPDATE users SET username = :username, password = :password, temp_password = NULL, email = :email, phone = :phone WHERE user_id = :id AND role = 'teacher'");
            $updStmt->execute([':username' => $edit_username, ':password' => $hashed, ':email' => $edit_email, ':phone' => $edit_phone, ':id' => $edit_id]);
        } else {
            $updStmt = $pdo->prepare("UPDATE users SET username = :username, email = :email, phone = :phone WHERE user_id = :id AND role = 'teacher'");
            $updStmt->execute([':username' => $edit_username, ':email' => $edit_email, ':phone' => $edit_phone, ':id' => $edit_id]);
        }
        $message = "Teacher details updated successfully!";
        $statusClass = "alert-success";
    }
}

// Handle Search Filter for Teachers
$search = trim($_GET['search'] ?? '');
if (!empty($search)) {
    try {
        $teachersStmt = $pdo->prepare("SELECT * FROM users WHERE role = 'teacher' AND (username LIKE :s1 OR email LIKE :s2 OR phone LIKE :s3) ORDER BY user_id DESC");
        $teachersStmt->execute([':s1' => "%{$search}%", ':s2' => "%{$search}%", ':s3' => "%{$search}%"]);
    } catch (PDOException $e) {
        $teachersStmt = $pdo->prepare("SELECT * FROM users WHERE role = 'teacher' AND (username LIKE :s1 OR email LIKE :s2) ORDER BY user_id DESC");
        $teachersStmt->execute([':s1' => "%{$search}%", ':s2' => "%{$search}%"]);
    }
} else {
    $teachersStmt = $pdo->query("SELECT * FROM users WHERE role = 'teacher' ORDER BY user_id DESC");
}
$teachers = $teachersStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Management - ChronosExam Admin</title>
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
                    <a href="admin_teachers.php" class="list-group-item active mb-1">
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
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
                    <div>
                        <h2 class="fw-bold mb-1">Faculty & Educator Management</h2>
                        <p class="text-muted small mb-0">Search, add, block, or edit teacher credentials with immediate database synchronization.</p>
                    </div>
                    <button class="btn btn-emerald fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#addTeacherModal">
                        <i class="bi bi-plus-lg me-1"></i> Add New Teacher
                    </button>
                </div>

                <?php if (!empty($message)): ?>
                    <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-4 mb-4">
                        <?php echo $message; ?>
                    </div>
                <?php endif; ?>

                <!-- TEACHER SEARCH FILTER BAR (LIVE JS + SERVER FILTER) -->
                <div class="card card-modern p-3 mb-4">
                    <form action="admin_teachers.php" method="GET" class="row g-2 align-items-center" id="teacherSearchForm">
                        <div class="col-md-8">
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-search"></i></span>
                                <input type="text" id="teacherSearchInput" name="search" class="form-control" placeholder="Search by Staff ID, Username, Email, or Phone Number..." value="<?php echo htmlspecialchars($search); ?>">
                            </div>
                        </div>
                        <div class="col-md-4 d-flex flex-wrap gap-2">
                            <button type="submit" class="btn btn-primary fw-bold px-4">Filter Teachers</button>
                            <?php if (!empty($search)): ?>
                                <a href="admin_teachers.php" class="btn btn-outline-secondary fw-bold px-3">Reset</a>
                            <?php endif; ?>
                            <button type="submit" form="teacherBulkForm" name="bulk_action" value="export" id="tExportBtn" class="btn btn-outline-success btn-sm py-1 px-2 text-nowrap" style="font-size: 0.8rem;" title="Download the selected teachers as CSV" disabled>
                                <i class="bi bi-download"></i> Export (<span class="t-sel-count">0</span>)
                            </button>
                            <button type="submit" form="teacherBulkForm" name="bulk_action" value="delete" id="tDeleteBtn" class="btn btn-outline-danger btn-sm py-1 px-2 text-nowrap" style="font-size: 0.8rem;" title="Delete the selected teachers" onclick="return confirmTeacherDelete();" disabled>
                                <i class="bi bi-trash3"></i> Delete (<span class="t-sel-count">0</span>)
                            </button>
                        </div>
                    </form>
                    <form id="teacherBulkForm" method="post" action="admin_teachers.php">
                        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf_teacher_bulk']); ?>">
                    </form>
                </div>

                <!-- TEACHERS LIST TABLE -->
                <div class="card card-modern p-4">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="teachersTable">
                            <thead>
                                <tr>
                                    <th class="px-3 py-3" style="width: 44px;"><input type="checkbox" class="form-check-input" id="selectAllTeachers" title="Select all shown"></th>
                                    <th class="px-4 py-3" title="Internal database ID (assigned automatically)"># ID</th>
                                    <th class="px-4 py-3">Staff ID / Username</th>
                                    <th class="px-4 py-3">Email & Phone (Optional)</th>
                                    <th class="px-4 py-3">Credentials</th>
                                    <th class="px-4 py-3">Status</th>
                                    <th class="px-4 py-3 text-end">Instant Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($teachers) > 0): ?>
                                    <?php foreach ($teachers as $t): ?>
                                        <tr>
                                            <td class="px-3 py-3"><input type="checkbox" class="form-check-input t-chk" name="ids[]" value="<?php echo (int)$t['user_id']; ?>" form="teacherBulkForm"></td>
                                            <td class="px-4 py-3 fw-bold text-primary">#<?php echo $t['user_id']; ?></td>
                                            <td class="px-4 py-3 fw-bold text-dark"><?php echo htmlspecialchars($t['username']); ?></td>
                                            <td class="px-4 py-3 small text-muted">
                                                <div><i class="bi bi-envelope me-1"></i> <?php echo htmlspecialchars($t['email'] ?? 'Not provided'); ?></div>
                                                <div><i class="bi bi-telephone me-1"></i> <?php echo htmlspecialchars($t['phone'] ?? 'Optional / Not set'); ?></div>
                                            </td>
                                            <td class="px-4 py-3">
                                                <div class="d-flex align-items-center gap-1">
                                                    <span class="badge bg-secondary-subtle text-secondary font-monospace px-2 py-1.5 border" id="pwdDisplay_<?php echo $t['user_id']; ?>" style="font-size: 0.82rem; letter-spacing: 1px;">••••••••</span>
                                                    <button type="button" class="btn btn-sm btn-outline-warning py-0 px-1.5 ms-1 fw-bold" style="font-size: 0.72rem;" onclick="resetTeacherPassword(<?php echo $t['user_id']; ?>, '<?php echo htmlspecialchars(addslashes($t['username'])); ?>')" title="1-Click Reset Temporary Password">
                                                        <i class="bi bi-key-fill"></i> Reset
                                                    </button>
                                                </div>
                                            </td>
                                            <td class="px-4 py-3">
                                                <?php 
                                                    $curr_st = strtolower($t['status'] ?? 'active');
                                                    $st_badge = ($curr_st === 'blocked') ? 'bg-danger' : 'bg-emerald';
                                                    $next_st = ($curr_st === 'blocked') ? 'active' : 'blocked';
                                                ?>
                                                <a href="admin_teachers.php?toggle_status_id=<?php echo $t['user_id']; ?>&status=<?php echo $next_st; ?>" class="badge <?php echo $st_badge; ?> text-decoration-none px-2.5 py-1.5" title="Click to toggle status">
                                                    <?php echo ucfirst($curr_st); ?>
                                                </a>
                                            </td>
                                            <td class="px-3 py-3 text-end" style="min-width: 150px;">
                                                <div class="d-flex flex-wrap justify-content-end gap-1">
                                                <!-- SEND CREDENTIALS DISPATCHER BUTTON -->
                                                <button type="button" class="btn btn-sm btn-outline-info fw-bold text-nowrap" title="Send credentials (email or login slip)" onclick="openDispatchModal('Teacher', <?php echo $t['user_id']; ?>, '<?php echo htmlspecialchars(addslashes($t['username'])); ?>', '<?php echo htmlspecialchars(addslashes($t['email'] ?? '')); ?>', document.getElementById('pwdDisplay_<?php echo $t['user_id']; ?>').getAttribute('data-val'), '<?php echo htmlspecialchars(addslashes($t['username'])); ?>')" title="Send / Copy Credentials">
                                                    <i class="bi bi-send-fill"></i><span class="d-none d-xxl-inline ms-1">Send</span>
                                                </button>
                                                <!-- EDIT BUTTON -->
                                                <button class="btn btn-sm btn-outline-primary fw-bold text-nowrap" title="Edit teacher" data-bs-toggle="modal" data-bs-target="#editTeacherModal<?php echo $t['user_id']; ?>">
                                                    <i class="bi bi-pencil-square"></i><span class="d-none d-xxl-inline ms-1">Edit</span>
                                                </button>
                                                <!-- DELETE BUTTON (POST + CSRF) -->
                                                <form method="POST" action="admin_teachers.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this teacher account?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                                    <input type="hidden" name="delete_id" value="<?php echo $t['user_id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger fw-bold text-nowrap" title="Delete teacher">
                                                        <i class="bi bi-trash"></i><span class="d-none d-xxl-inline ms-1">Delete</span>
                                                    </button>
                                                </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-5">No teacher accounts matching your query.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- EDIT MODALS FOR TEACHERS (RENDERED OUTSIDE TABLE & CARD CONTAINER TO PREVENT OVERFLOW CUTOFF) -->
                <?php if (count($teachers) > 0): ?>
                    <?php foreach ($teachers as $t): ?>
                        <div class="modal fade" id="editTeacherModal<?php echo $t['user_id']; ?>" tabindex="-1" aria-labelledby="editTeacherModalLabel<?php echo $t['user_id']; ?>" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                                <div class="modal-content card-modern border-0 shadow-lg" style="border-radius: 18px;">
                                    <div class="modal-header border-bottom border-light border-opacity-10 px-4 pt-4 pb-3">
                                        <h5 class="fw-bold mb-0 d-flex align-items-center gap-2" id="editTeacherModalLabel<?php echo $t['user_id']; ?>">
                                            <i class="bi bi-pencil-square text-primary"></i> Edit Teacher: <?php echo htmlspecialchars($t['username']); ?>
                                        </h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <form action="admin_teachers.php" method="POST">
                                        <input type="hidden" name="edit_teacher" value="1">
                                        <input type="hidden" name="user_id" value="<?php echo $t['user_id']; ?>">
                                        <div class="modal-body p-4">
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-uppercase">Staff ID / Username</label>
                                                <input type="text" class="form-control" name="username" value="<?php echo htmlspecialchars($t['username']); ?>" required>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-uppercase">Email Address</label>
                                                <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($t['email'] ?? ''); ?>" placeholder="e.g. teacher@college.edu">
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-uppercase">Phone Number (Optional)</label>
                                                <input type="text" class="form-control" name="phone" value="<?php echo htmlspecialchars($t['phone'] ?? ''); ?>" placeholder="Optional phone number">
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label small fw-bold text-uppercase">New Password (Optional)</label>
                                                <div class="input-group">
                                                    <input type="password" class="form-control" name="password" id="editPass<?php echo $t['user_id']; ?>" placeholder="Leave blank to keep current password">
                                                    <button class="btn btn-outline-secondary" type="button" onclick="toggleInputVisibility('editPass<?php echo $t['user_id']; ?>', this)">
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                </div>
                                                <div class="form-text small text-muted">Enter a new password only if you wish to reset it. Masked for security.</div>
                                            </div>
                                        </div>
                                        <div class="modal-footer border-top border-light border-opacity-10 px-4 pb-4 pt-3">
                                            <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-emerald px-4 fw-bold shadow-sm">Save Changes</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>

            </div>
        </div>
    </div>

    <!-- ADD TEACHER MODAL (PHONE IS OPTIONAL) -->
    <div class="modal fade" id="addTeacherModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0 pb-0 px-4 pt-4">
                    <h5 class="fw-bold"><i class="bi bi-person-plus-fill text-emerald me-2"></i>Register New Teacher Account</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form action="admin_teachers.php" method="POST">
                    <input type="hidden" name="add_teacher" value="1">
                    <div class="modal-body p-4">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Staff ID / Username *</label>
                            <input type="text" class="form-control" name="username" placeholder="e.g. staff_john" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Temporary Password *</label>
                            <div class="input-group">
                                <input type="password" class="form-control" id="addTeacherPassword" name="password" placeholder="Enter secure password" required>
                                <button class="btn btn-outline-secondary" type="button" onclick="toggleInputVisibility('addTeacherPassword', this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Email ID</label>
                            <input type="email" class="form-control" name="email" placeholder="e.g. staff_john@college.edu">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-uppercase">Phone Number <span class="text-muted fw-normal">(Optional)</span></label>
                            <input type="text" class="form-control" name="phone" placeholder="Optional contact number">
                        </div>
                    </div>
                    <div class="modal-footer border-0 px-4 pb-4">
                        <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-emerald px-4 fw-bold shadow-sm">Create Educator Account</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- DISPATCH CREDENTIALS MODAL -->
    <div class="modal fade" id="dispatchCredentialsModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern border-0 shadow-lg" style="border-radius: 18px;">
                <div class="modal-header border-bottom border-light border-opacity-10 px-4 pt-4 pb-3">
                    <h5 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-send-fill text-info"></i> Dispatch Credentials
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="p-3 rounded-3 mb-3 border bg-body-tertiary">
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted small">Account:</span>
                            <strong id="dispUserIdentifier" class="text-body">STF-101</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted small">Assigned Role:</span>
                            <span class="badge bg-primary" id="dispUserRole">Teacher</span>
                        </div>
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted small">Temporary Password:</span>
                            <strong class="text-emerald font-monospace" id="dispTempPassword">••••••••</strong>
                        </div>
                        <div class="d-flex justify-content-between">
                            <span class="text-muted small">Portal URL:</span>
                            <small class="text-info text-truncate" id="dispPortalUrl" style="max-width: 250px;"></small>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-uppercase">Recipient Email Address</label>
                        <input type="email" class="form-control" id="dispRecipientEmail" placeholder="Enter recipient email for automated dispatch...">
                    </div>

                    <div id="dispStatusAlert" class="d-none"></div>

                    <div class="row g-2 mt-2">
                        <div class="col-md-6">
                            <button type="button" class="btn btn-outline-primary w-100 fw-bold py-2" onclick="copyLoginSlip()">
                                <i class="bi bi-clipboard-check me-1"></i> Copy Login Slip
                            </button>
                        </div>
                        <div class="col-md-6">
                            <button type="button" class="btn btn-emerald w-100 fw-bold py-2 shadow-sm" id="btnSendEmailDispatch" onclick="sendCredentialEmail()">
                                <i class="bi bi-envelope-fill me-1"></i> Send Email
                            </button>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top border-light border-opacity-10 px-4 py-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        function toggleInputVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const icon = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) { icon.classList.remove('bi-eye'); icon.classList.add('bi-eye-slash'); }
            } else {
                input.type = 'password';
                if (icon) { icon.classList.remove('bi-eye-slash'); icon.classList.add('bi-eye'); }
            }
        }

        function toggleTempPassword(rawPass, btn) {
            const span = document.getElementById('tempPassDisp');
            if (!span) return;
            const icon = btn.querySelector('i');
            if (span.textContent === '••••••••') {
                span.textContent = rawPass;
                if (icon) { icon.classList.remove('bi-eye-fill'); icon.classList.add('bi-eye-slash-fill'); }
            } else {
                span.textContent = '••••••••';
                if (icon) { icon.classList.remove('bi-eye-slash-fill'); icon.classList.add('bi-eye-fill'); }
            }
        }

        function togglePasswordVisibility(spanId, btn) {
            const span = document.getElementById(spanId);
            if (!span) return;
            const icon = btn.querySelector('i');
            const realVal = span.getAttribute('data-val');
            if (span.getAttribute('data-masked') === '1') {
                span.textContent = realVal || '••••••••';
                span.setAttribute('data-masked', '0');
                if (icon) { icon.classList.remove('bi-eye'); icon.classList.add('bi-eye-slash'); }
            } else {
                span.textContent = '••••••••';
                span.setAttribute('data-masked', '1');
                if (icon) { icon.classList.remove('bi-eye-slash'); icon.classList.add('bi-eye'); }
            }
        }

        function copyPasswordDirect(spanId, btn) {
            const span = document.getElementById(spanId);
            const pwd = span ? span.getAttribute('data-val') : '';
            if (!pwd) { alert('No temporary password registered. Click Reset to generate one.'); return; }
            navigator.clipboard.writeText(pwd).then(() => {
                const icon = btn.querySelector('i');
                if (icon) { icon.classList.remove('bi-clipboard'); icon.classList.add('bi-check-lg'); }
                setTimeout(() => { if (icon) { icon.classList.remove('bi-check-lg'); icon.classList.add('bi-clipboard'); } }, 1500);
            });
        }

        function resetTeacherPassword(userId, username) {
            if (!confirm(`Generate a new temporary password for educator ${username}?`)) return;
            const fd = new FormData();
            fd.append('action', 'reset_teacher_password');
            fd.append('user_id', userId);

            fetch('admin_teachers.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'success') {
                        const span = document.getElementById('pwdDisplay_' + userId);
                        if (span) {
                            span.setAttribute('data-val', res.temp_password);
                            span.textContent = res.temp_password;
                            span.setAttribute('data-masked', '0');
                        }
                        const parentTd = span ? span.closest('td') : null;
                        if (parentTd) {
                            parentTd.querySelectorAll('.btn-toggle-pw, .btn-copy-pw').forEach(b => b.style.display = 'inline-block');
                        }
                        navigator.clipboard.writeText(res.temp_password);
                        alert(`New temporary password for ${username}: ${res.temp_password}\n(Copied to clipboard!)`);
                    } else {
                        alert(res.message || 'Failed to reset password.');
                    }
                })
                .catch(e => alert('Error connecting to server.'));
        }

        let currentDispatchData = {};

        function openDispatchModal(role, userId, identifier, email, tempPassword, fullName) {
            currentDispatchData = {
                role: role,
                userId: userId,
                identifier: identifier,
                email: email || '',
                tempPassword: tempPassword || '',
                fullName: fullName || identifier,
                portalUrl: window.location.origin + window.location.pathname.replace(/\/[^\/]+$/, '/login.php')
            };

            document.getElementById('dispUserIdentifier').textContent = currentDispatchData.identifier;
            document.getElementById('dispUserRole').textContent = currentDispatchData.role;
            document.getElementById('dispTempPassword').textContent = currentDispatchData.tempPassword || '(Click Reset to create)';
            document.getElementById('dispPortalUrl').textContent = currentDispatchData.portalUrl;
            document.getElementById('dispRecipientEmail').value = currentDispatchData.email;
            
            const alertBox = document.getElementById('dispStatusAlert');
            alertBox.className = 'd-none';

            const modal = new bootstrap.Modal(document.getElementById('dispatchCredentialsModal'));
            modal.show();
        }

        function copyLoginSlip() {
            const pwd = currentDispatchData.tempPassword || 'Contact administrator';
            const slip = `===========================================
ChronosExam Official Login Slip
===========================================
Portal URL: ${currentDispatchData.portalUrl}
Login ID / Staff ID: ${currentDispatchData.identifier}
Temporary Password: ${pwd}
Assigned Role: ${currentDispatchData.role}
===========================================
Security Notice: Please update your password immediately upon first sign-in.`;

            navigator.clipboard.writeText(slip).then(() => {
                const alertBox = document.getElementById('dispStatusAlert');
                alertBox.className = 'alert alert-success border-0 py-2 small mb-3';
                alertBox.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Login Slip copied to clipboard!';
            });
        }

        function sendCredentialEmail() {
            const email = document.getElementById('dispRecipientEmail').value.trim();
            const alertBox = document.getElementById('dispStatusAlert');
            const btn = document.getElementById('btnSendEmailDispatch');

            if (!email) {
                alertBox.className = 'alert alert-danger border-0 py-2 small mb-3';
                alertBox.innerHTML = '<i class="bi bi-exclamation-circle-fill me-1"></i> Please provide a valid email address.';
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Dispatching...';
            alertBox.className = 'd-none';

            const fd = new FormData();
            fd.append('action', 'send_email');
            fd.append('user_id', currentDispatchData.userId);
            fd.append('email', email);
            fd.append('identifier', currentDispatchData.identifier);
            fd.append('temp_password', currentDispatchData.tempPassword || 'Tch' + Math.floor(1000 + Math.random() * 9000));
            fd.append('full_name', currentDispatchData.fullName);
            fd.append('role', currentDispatchData.role);
            fd.append('portal_url', currentDispatchData.portalUrl);

            fetch('dispatch_credentials.php', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(res => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-envelope-fill me-1"></i> Send Email';
                    if (res.status === 'success') {
                        alertBox.className = 'alert alert-success border-0 py-2 small mb-3';
                        alertBox.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> ' + res.message;
                    } else {
                        alertBox.className = 'alert alert-danger border-0 py-2 small mb-3';
                        alertBox.innerHTML = '<i class="bi bi-x-circle-fill me-1"></i> ' + res.message;
                    }
                })
                .catch(e => {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-envelope-fill me-1"></i> Send Email';
                    alertBox.className = 'alert alert-danger border-0 py-2 small mb-3';
                    alertBox.innerHTML = '<i class="bi bi-x-circle-fill me-1"></i> Communication failure with mail gateway.';
                });
        }

        // Live Directory Filter without AJAX Crashes
        const searchInput = document.getElementById('teacherSearchInput');
        if (searchInput) {
            searchInput.addEventListener('input', function() {
                const query = this.value.toLowerCase().trim();
                const rows = document.querySelectorAll('#teachersTable tbody tr');
                rows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    row.style.display = text.includes(query) ? '' : 'none';
                });
            });
        }
    </script>
    <script>
        (function () {
            var all = document.getElementById('selectAllTeachers');
            function boxes() { return Array.prototype.slice.call(document.querySelectorAll('.t-chk')); }
            function checkedCount() { return boxes().filter(function (b) { return b.checked; }).length; }
            function refresh() {
                var n = checkedCount();
                document.querySelectorAll('.t-sel-count').forEach(function (s) { s.textContent = n; });
                var ex = document.getElementById('tExportBtn'), de = document.getElementById('tDeleteBtn');
                if (ex) { ex.disabled = (n === 0); }
                if (de) { de.disabled = (n === 0); }
                if (all) { all.checked = (n > 0 && n === boxes().length); }
            }
            if (all) {
                all.addEventListener('change', function () {
                    boxes().forEach(function (b) {
                        var row = b.closest('tr');
                        if (!row || row.style.display !== 'none') { b.checked = all.checked; }
                    });
                    refresh();
                });
            }
            document.addEventListener('change', function (ev) {
                if (ev.target && ev.target.classList && ev.target.classList.contains('t-chk')) { refresh(); }
            });
            window.confirmTeacherDelete = function () {
                var n = checkedCount();
                if (n === 0) { return false; }
                return confirm('Delete ' + n + ' selected teacher account(s)? This cannot be undone.');
            };
            refresh();
        })();
    </script>
</body>
</html>
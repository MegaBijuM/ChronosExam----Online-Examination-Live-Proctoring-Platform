<?php
session_start();
require 'includes/db.php';

// Fallback CSRF helpers in case includes/db.php has not been updated yet
if (!function_exists('chronos_csrf_token')) {
    function chronos_csrf_token(): string {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    function chronos_verify_csrf(?string $token): bool {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return !empty($_SESSION['csrf_token']) && !empty($token) && hash_equals($_SESSION['csrf_token'], $token);
    }
}

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = intval($_SESSION['user_id']);
$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $err = "Invalid security token. Please reload the page and try again.";
    } else {
        $new_user   = trim($_POST['username'] ?? '');
        $new_pass   = trim($_POST['password'] ?? '');
        $remove_pic = isset($_POST['remove_pic']) && $_POST['remove_pic'] === '1';

        // Handle Avatar Upload Securely
        $avatar_path = null;
        if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['profile_pic']['error'] !== UPLOAD_ERR_OK) {
                $err = "File upload error occurred. Please try a different image.";
            } else {
                $tmp_name  = $_FILES['profile_pic']['tmp_name'];
                $file_size = intval($_FILES['profile_pic']['size']);

                // Verify actual image dimensions & MIME type using getimagesize()
                $img_info = @getimagesize($tmp_name);
                $allowed_mimes = [
                    'image/jpeg' => 'jpg',
                    'image/png'  => 'png',
                    'image/webp' => 'webp'
                ];

                if ($img_info === false || !isset($allowed_mimes[$img_info['mime']])) {
                    $err = "Invalid image file. Only JPG, PNG, and WEBP images are allowed.";
                } elseif ($file_size > 2 * 1024 * 1024) {
                    $err = "Profile picture must be smaller than 2 MB.";
                } else {
                    $ext = $allowed_mimes[$img_info['mime']];
                    $upload_dir = __DIR__ . '/uploads/';
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0755, true);
                    }

                    // Block script execution inside uploads/
                    $htaccess = $upload_dir . '.htaccess';
                    if (!file_exists($htaccess)) {
                        @file_put_contents(
                            $htaccess,
                            "php_flag engine off\nOptions -Indexes -ExecCGI\nAddType text/plain .php .php8 .phtml .phar .sh .cgi\n"
                        );
                    }

                    $filename = 'teacher_' . $teacher_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                    if (move_uploaded_file($tmp_name, $upload_dir . $filename)) {
                        $avatar_path = 'uploads/' . $filename;
                    } else {
                        $err = "Failed to save uploaded image.";
                    }
                }
            }
        }

        if ($err === '') {
            if ($new_user === '') {
                $err = "Username / Staff ID cannot be empty.";
            } else {
                if ($remove_pic) {
                    // Clear profile pic in DB
                    $stmt = $pdo->prepare("UPDATE users SET username = :u, profile_pic = NULL WHERE user_id = :id");
                    $stmt->execute([':u' => $new_user, ':id' => $teacher_id]);
                } elseif ($avatar_path) {
                    // Update with new uploaded picture
                    $stmt = $pdo->prepare("UPDATE users SET username = :u, profile_pic = :pic WHERE user_id = :id");
                    $stmt->execute([':u' => $new_user, ':pic' => $avatar_path, ':id' => $teacher_id]);
                } else {
                    // Update username only
                    $stmt = $pdo->prepare("UPDATE users SET username = :u WHERE user_id = :id");
                    $stmt->execute([':u' => $new_user, ':id' => $teacher_id]);
                }

                if ($new_pass !== '') {
                    $hashed = password_hash($new_pass, PASSWORD_DEFAULT);
                    $passStmt = $pdo->prepare("UPDATE users SET password = :p, temp_password = NULL WHERE user_id = :id");
                    $passStmt->execute([':p' => $hashed, ':id' => $teacher_id]);
                }

                $_SESSION['username'] = $new_user;
                $msg = "Profile updated successfully!";
            }
        }
    }
}

$curr = $pdo->prepare("SELECT * FROM users WHERE user_id = :id");
$curr->execute([':id' => $teacher_id]);
$tdata = $curr->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Profile - ChronosExam</title>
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
        .sidebar { 
            min-height: 100vh; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 260px; 
            z-index: 100; 
        }
        .main-content { 
            margin-left: 260px; 
            padding: 30px; 
            min-height: 100vh;
        }
        @media (max-width: 991px) {
            .sidebar { position: relative; width: 100%; min-height: auto; }
            .main-content { margin-left: 0; padding: 20px; }
        }
    </style>
</head>
<body>

    <!-- LEFT SIDEBAR -->
    <div class="sidebar d-flex flex-column justify-content-between">
        <div>
            <div class="brand-box">
                <div class="brand-badge" style="width: 34px; height: 34px; font-size: 1.15rem;">C</div>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>
            <div class="list-group list-group-flush mt-3">
                <a href="teacher_dashboard.php" class="list-group-item"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php" class="list-group-item"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="grade_essays.php" class="list-group-item"><i class="bi bi-pencil-square me-2"></i> Marking</a>
                <a href="teacher_live_monitor.php" class="list-group-item"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
                <a href="teacher_profile.php" class="list-group-item active"><i class="bi bi-person-lines-fill me-2"></i> Profile Settings</a>
            </div>
        </div>

        <div class="p-3 border-top" style="border-color: var(--sidebar-border) !important;">
            <!-- SIDEBAR THEME SWITCHER -->
            <div class="dropdown theme-switcher-dropdown mb-2">
                <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center justify-content-between w-100 px-3 py-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                    </span>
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
            <a href="logout.php" class="btn btn-outline-danger w-100 fw-bold btn-sm"><i class="bi bi-box-arrow-right me-1"></i> Logout</a>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div class="main-content">
        <div class="row justify-content-center">
            <div class="col-lg-8">
                
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
                    <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-person-lines-fill text-emerald"></i> Educator Profile Settings
                    </h4>
                    <div class="d-flex align-items-center gap-3">
                        <!-- 3-WAY THEME SWITCHER DROPDOWN -->
                        <div class="dropdown theme-switcher-dropdown">
                            <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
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
                        <a href="teacher_dashboard.php" class="btn btn-outline-secondary btn-sm px-3">
                            <i class="bi bi-arrow-left me-1"></i> Dashboard
                        </a>
                    </div>
                </div>

                <form method="POST" enctype="multipart/form-data" class="card card-modern p-4">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(chronos_csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">

                    <?php if ($err !== ''): ?>
                        <div class="alert alert-danger border-0 shadow-sm rounded-4 mb-4">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i> <?php echo htmlspecialchars($err, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($msg !== ''): ?>
                        <div class="alert alert-success border-0 shadow-sm rounded-4 mb-4">
                            <i class="bi bi-check-circle-fill me-1"></i> <?php echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                    
                    <div class="text-center mb-4">
                        <?php if (!empty($tdata['profile_pic'])): ?>
                            <img src="<?php echo htmlspecialchars($tdata['profile_pic'], ENT_QUOTES, 'UTF-8'); ?>" class="rounded-circle shadow mb-2 border border-3 border-primary" style="width: 90px; height: 90px; object-fit: cover;" alt="Avatar">
                            <div>
                                <div class="form-check d-inline-block mt-1">
                                    <input class="form-check-input" type="checkbox" name="remove_pic" value="1" id="removePicCheck">
                                    <label class="form-check-label text-danger small fw-semibold" for="removePicCheck">
                                        <i class="bi bi-trash me-1"></i> Remove profile picture
                                    </label>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center fs-2 fw-bold mb-2 shadow" style="width: 90px; height: 90px;">
                                <?php echo htmlspecialchars(strtoupper(substr($tdata['username'] ?? 'TC', 0, 2)), ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        <?php endif; ?>
                        <div><small class="text-muted">Account Avatar Preview</small></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Upload New Profile Picture (JPG, PNG, WEBP — Max 2 MB)</label>
                        <input type="file" class="form-control" name="profile_pic" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Username / Staff ID</label>
                        <input type="text" class="form-control" name="username" value="<?php echo htmlspecialchars($tdata['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="mb-4">
                        <label class="form-label">New Password (leave blank to keep unchanged)</label>
                        <input type="password" class="form-control" name="password" placeholder="••••••••">
                    </div>
                    <button type="submit" class="btn btn-emerald fw-bold w-100 py-2.5 shadow-sm">
                        <i class="bi bi-check2-circle me-1"></i> Save Changes
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
</body>
</html>
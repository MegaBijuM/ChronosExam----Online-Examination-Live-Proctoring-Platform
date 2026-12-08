<?php
session_start();
require 'includes/db.php';

function chronos_clean_text_es($s) {
    $s = str_replace("\xC2\xA0", ' ', (string)$s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';
$student_id = intval($_GET['id'] ?? 0);

// Fetch student details
$stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = :id AND role = 'student'");
$stmt->execute([':id' => $student_id]);
$student = $stmt->fetch();

if (!$student) {
    header("Location: admin_students.php");
    exit;
}

// Handle update submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $username = $full_name; // used below for the password-reset email
    $reg_no = trim($_POST['reg_no'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $class_id = !empty($_POST['class_id']) ? intval($_POST['class_id']) : null;

    // Check if reset password requested
    if (isset($_POST['reset_password']) && $_POST['reset_password'] == '1' && !empty($_POST['dob'])) {
        $dob = $_POST['dob'];
        $dob_digits = preg_replace('/[^0-9]/', '', $dob); 
        $first_four_dob = substr($dob_digits, 0, 4);
        $trimmed_name = preg_replace('/[^a-zA-Z]/', '', $username);
        $last_letters = strtolower(substr($trimmed_name, -2)); 
        $raw_password = $first_four_dob . $last_letters;
        $hashed_password = password_hash($raw_password, PASSWORD_DEFAULT);

        $passStmt = $pdo->prepare("UPDATE users SET password = :pass, temp_password = :tp, must_change_password = 1 WHERE user_id = :id");
        $passStmt->execute([':pass' => $hashed_password, ':tp' => $raw_password, ':id' => $student_id]);

        if (!empty($email)) {
            @mail($email, "ChronosExam Password Reset", "Hello {$username},\nYour password has been reset to: {$raw_password}", "From: admin@chronosexam.com");
        }
        $message = "Password successfully reset to: <strong>{$raw_password}</strong> and emailed!";
        $statusClass = "alert-success";
    }

    // Resolve class name for backward compatibility
    $assignedClassName = '';
    if ($class_id) {
        $clsStmt = $pdo->prepare("SELECT class_name FROM classes WHERE class_id = ?");
        $clsStmt->execute([$class_id]);
        $assignedClassName = $clsStmt->fetchColumn() ?: '';
    }

    // Update details query
    $newUsername = (($student['username'] ?? '') === ($student['reg_no'] ?? '')) ? $reg_no : ($student['username'] ?? $reg_no);
    $updateStmt = $pdo->prepare("UPDATE users SET full_name = :full_name, username = :username, reg_no = :reg_no, email = :email, class_id = :class_id, class_section = :class, class = :class2 WHERE user_id = :id");
    if ($updateStmt->execute([':full_name' => $full_name, ':username' => $newUsername, ':reg_no' => $reg_no, ':email' => $email, ':class_id' => $class_id, ':class' => $assignedClassName, ':class2' => $assignedClassName, ':id' => $student_id])) {
        // Save Date of Birth when a valid date was entered
        $dobIn = trim($_POST['dob'] ?? '');
        if ($dobIn !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dobIn, $dm) && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) {
            $pdo->prepare("UPDATE users SET dob = :dob WHERE user_id = :id")->execute([':dob' => $dobIn, ':id' => $student_id]);
        }
        $message = "Student details updated successfully!";
        $statusClass = "alert-success";
        
        // Refresh student data
        $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = :id");
        $stmt->execute([':id' => $student_id]);
        $student = $stmt->fetch();
    } else {
        $message = "Error updating student details.";
        $statusClass = "alert-danger";
    }
}

// Fetch all normalized classes from classes table
$allClassesList = $pdo->query("SELECT class_id, class_name, class_code FROM classes ORDER BY class_name ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Student - ChronosExam Admin</title>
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
<body class="d-flex flex-column min-vh-100 justify-content-between">

    <!-- TOP HEADER -->
    <header class="p-3 p-md-4">
        <div class="container d-flex justify-content-between align-items-center">
            <a href="admin_students.php" class="d-flex align-items-center gap-2 text-decoration-none">
                <div class="brand-badge" style="width: 34px; height: 34px; font-size: 1.15rem;">C</div>
                <span class="fs-4 fw-bold text-dark">Chronos<span class="text-emerald">Exam</span> Admin</span>
            </a>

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
        </div>
    </header>

    <main class="container my-auto py-4">
        <div class="row justify-content-center">
            <div class="col-12 col-md-8 col-lg-6">
                <div class="card card-modern p-4 shadow-lg border">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                            <i class="bi bi-person-gear text-emerald"></i> Edit Student Account
                        </h4>
                        <a href="admin_students.php" class="btn btn-outline-secondary btn-sm px-3">
                            <i class="bi bi-arrow-left me-1"></i> Back to Roster
                        </a>
                    </div>

                    <?php if (!empty($message)): ?>
                        <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-4 mb-4"><?php echo $message; ?></div>
                    <?php endif; ?>

                    <form action="edit_student.php?id=<?php echo $student_id; ?>" method="POST">
                        <div class="mb-3">
                            <label class="form-label">Student Full Name</label>
                            <input type="text" class="form-control" name="full_name" value="<?php echo htmlspecialchars(!empty($student['full_name']) ? $student['full_name'] : $student['username']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Register Number</label>
                            <input type="text" class="form-control" name="reg_no" value="<?php echo htmlspecialchars($student['reg_no']); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email ID</label>
                            <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($student['email'] ?? ''); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Date of Birth (Required if resetting password)</label>
                            <input type="date" class="form-control" name="dob" value="<?php echo htmlspecialchars((!empty($student['dob']) && $student['dob'] !== '0000-00-00') ? $student['dob'] : ''); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold">Assigned Class / Cohort <span class="text-danger">*</span></label>
                            <select name="class_id" class="form-select" required>
                                <option value="">-- Select Class / Cohort --</option>
                                <?php foreach ($allClassesList as $cOpt): ?>
                                    <option value="<?php echo $cOpt['class_id']; ?>" <?php echo (intval($student['class_id'] ?? 0) === intval($cOpt['class_id'])) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cOpt['class_name'] . ' (' . $cOpt['class_code'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small">Student will strictly have access only to examinations bound to this class.</div>
                        </div>

                        <div class="form-check p-3 rounded-3 mb-4 border" style="background-color: var(--table-header);">
                            <input class="form-check-input ms-0 me-2" type="checkbox" name="reset_password" value="1" id="resetCheck">
                            <label class="form-check-label text-danger fw-bold small" for="resetCheck">
                                <i class="bi bi-key-fill me-1"></i> Reset Password using Algorithm & Email Student
                            </label>
                        </div>

                        <button type="submit" class="btn btn-emerald w-100 fw-bold py-2.5 shadow-sm">
                            <i class="bi bi-check2-circle me-1"></i> Update Student Details
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </main>

    <footer class="py-3 text-center small text-muted">
        ChronosExam Administration &copy; <?php echo date('Y'); ?>
    </footer>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
</body>
</html>
<?php
session_start();
require 'includes/db.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

// Allow student, teacher, or admin to preview/take
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['student', 'teacher', 'admin'])) {
    header("Location: login.php");
    exit;
}

$exam_id = intval($_GET['exam_id'] ?? 0);
$exam_code = trim($_GET['exam_code'] ?? '');

if ($exam_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :id AND LOWER(status) != 'archived'");
    $stmt->execute([':id' => $exam_id]);
    $exam = $stmt->fetch();
} elseif (!empty($exam_code)) {
    $stmt = $pdo->prepare("SELECT * FROM exams WHERE UPPER(exam_code) = :code AND LOWER(status) != 'archived'");
    $stmt->execute([':code' => strtoupper($exam_code)]);
    $exam = $stmt->fetch();
    if ($exam) {
        $exam_id = intval($exam['exam_id']);
    }
} else {
    $exam = false;
}

if (!$exam) {
    $redir = ($_SESSION['role'] === 'student') ? "student_dashboard.php" : "my_exams.php";
    header("Location: " . $redir);
    exit;
}

// Strict Security Gate for students entering exam instructions
if ($_SESSION['role'] === 'student') {
    $student_id = $_SESSION['user_id'];
    $student_class_id = $_SESSION['class_id'] ?? null;
    if ($student_class_id === null) {
        $uStmt = $pdo->prepare("SELECT class_id FROM users WHERE user_id = :uid");
        $uStmt->execute([':uid' => $student_id]);
        $student_class_id = $uStmt->fetchColumn();
        $_SESSION['class_id'] = $student_class_id;
    }

    if (empty($exam['class_id']) || empty($student_class_id) || intval($student_class_id) !== intval($exam['class_id'])) {
        echo "
        <!DOCTYPE html>
        <html lang='en'>
        <head>
            <meta charset='UTF-8'>
            <title>Access Denied - ChronosExam</title>
            <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
            <link rel='stylesheet' href='https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css'>
            <link rel='stylesheet' href='assets/css/chronos-theme.css'>
        </head>
        <body class='d-flex align-items-center justify-content-center min-vh-100 p-4' style='background-color: var(--body-bg, #f8fafc);'>
            <div class='card card-modern p-5 text-center shadow-lg border-danger' style='max-width:550px;'>
                <div class='text-danger mb-3 display-3'><i class='bi bi-shield-lock-fill'></i></div>
                <h3 class='fw-bold text-danger mb-2'>Access Denied</h3>
                <p class='text-secondary fs-6 mb-4'>Access Denied: This examination is restricted to a different class/cohort.</p>
                <div class='alert alert-warning border-0 small text-start rounded-3 mb-4'>
                    <i class='bi bi-exclamation-triangle-fill me-1'></i> <strong>Cohort Protection Gate:</strong> Your registered cohort credentials do not authorize access to this assessment. If you believe this is an error, please contact your faculty administrator.
                </div>
                <a href='student_dashboard.php' class='btn btn-emerald btn-lg fw-bold px-4'>Back to Student Dashboard</a>
            </div>
        </body>
        </html>
        ";
        exit;
    }
}

$is_preview = ($_SESSION['role'] !== 'student');
$sections = chronos_section_summary($pdo, $exam_id);
$tot_q = 0; $tot_m = 0;
foreach ($sections as $sec) { $tot_q += intval($sec['q_count']); $tot_m += intval($sec['total_marks']); }
$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$start_url = 'take_exam.php?exam_id=' . intval($exam['exam_id']);
$back_url = $is_preview ? 'my_exams.php' : 'student_dashboard.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Exam Instructions - ChronosExam</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
</head>
<body class="py-4" style="background-color: var(--body-bg, #f8fafc);">
<div class="container" style="max-width: 860px;">
    <div class="card card-modern p-4 p-md-5 shadow-lg">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h3 class="fw-bold mb-1"><?php echo $h($exam['title']); ?></h3>
                <div class="text-secondary"><?php echo $h($exam['subject']); ?></div>
            </div>
            <?php if ($is_preview): ?><span class="badge bg-warning text-dark align-self-start">Preview mode</span><?php endif; ?>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3"><div class="border rounded-3 p-3 text-center h-100"><div class="small text-secondary">Duration</div><div class="fw-bold fs-5"><?php echo intval($exam['duration']); ?> min</div></div></div>
            <div class="col-6 col-md-3"><div class="border rounded-3 p-3 text-center h-100"><div class="small text-secondary">Sections</div><div class="fw-bold fs-5"><?php echo count($sections); ?></div></div></div>
            <div class="col-6 col-md-3"><div class="border rounded-3 p-3 text-center h-100"><div class="small text-secondary">Questions</div><div class="fw-bold fs-5"><?php echo $tot_q; ?></div></div></div>
            <div class="col-6 col-md-3"><div class="border rounded-3 p-3 text-center h-100"><div class="small text-secondary">Total marks</div><div class="fw-bold fs-5"><?php echo $tot_m; ?></div></div></div>
        </div>

        <?php if (!empty(trim((string)($exam['syllabus_instructions'] ?? '')))): ?>
            <div class="alert alert-info border-0 rounded-3">
                <div class="fw-bold mb-1"><i class="bi bi-info-circle me-1"></i> General instructions</div>
                <div style="white-space: pre-line;"><?php echo $h($exam['syllabus_instructions']); ?></div>
            </div>
        <?php endif; ?>

        <h5 class="fw-bold mb-3"><i class="bi bi-list-check me-1"></i> Exam structure</h5>
        <?php if (empty($sections)): ?>
            <div class="alert alert-warning border-0 rounded-3">No questions have been added to this exam yet.</div>
        <?php else: ?>
            <div class="table-responsive mb-4">
                <table class="table align-middle">
                    <thead>
                        <tr><th style="width:50px;">#</th><th>Section</th><th class="text-center">Questions</th><th class="text-center">Marks</th><th>Instructions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach (array_values($sections) as $n => $sec): ?>
                        <tr>
                            <td class="fw-bold"><?php echo $n + 1; ?></td>
                            <td class="fw-semibold"><?php echo $h($sec['title']); ?></td>
                            <td class="text-center"><?php echo intval($sec['q_count']); ?></td>
                            <td class="text-center"><?php echo intval($sec['total_marks']); ?></td>
                            <td class="small text-secondary" style="white-space: pre-line;"><?php echo trim((string)$sec['instructions']) !== '' ? $h($sec['instructions']) : '-'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold"><td></td><td>Total</td><td class="text-center"><?php echo $tot_q; ?></td><td class="text-center"><?php echo $tot_m; ?></td><td></td></tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2 justify-content-between">
            <a href="<?php echo $h($back_url); ?>" class="btn btn-outline-secondary fw-bold px-4">Back</a>
            <a href="<?php echo $h($start_url); ?>" class="btn btn-emerald btn-lg fw-bold px-4">
                <?php echo $is_preview ? 'Open preview' : 'Continue to exam'; ?> <i class="bi bi-arrow-right ms-1"></i>
            </a>
        </div>
        <div class="small text-secondary mt-3">The timer does not start on this page. Rules and the start button appear on the next screen.</div>
    </div>
</div>
</body>
</html>
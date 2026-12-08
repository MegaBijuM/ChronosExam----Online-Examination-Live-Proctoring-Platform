<?php
// assign_formats.php
// Teachers/admins choose which Set (A/B/C/D...) each student gets for a "Sets" (mode 3) exam,
// or auto-distribute evenly. Students who already started the exam are locked.
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'teacher'], true)) {
    header("Location: login.php");
    exit;
}

$role = $_SESSION['role'];
$uid  = intval($_SESSION['user_id']);

if (empty($_SESSION['csrf_assign'])) {
    $_SESSION['csrf_assign'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_assign'];

function chx_h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$exam_id   = intval($_GET['exam_id'] ?? ($_POST['exam_id'] ?? 0));
$backUrl   = ($role === 'admin') ? 'admin_exams.php' : 'my_exams.php';
$flash     = '';
$flashType = 'success';

// Exams that use Sets (mode 3), for the picker
$setExams = [];
try {
    $sql = "SELECT exam_id, title, exam_code FROM exams WHERE exam_mode = 3 AND (is_deleted IS NULL OR is_deleted = 0)";
    $params = [];
    if ($role === 'teacher') {
        $sql .= " AND teacher_id = :t";
        $params[':t'] = $uid;
    }
    $sql .= " ORDER BY exam_id DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $setExams = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
}

$exam = null;
$formats = [];
$students = [];
$alloc = [];
$started = [];

if ($exam_id > 0) {
    try {
        $sql = "SELECT * FROM exams WHERE exam_id = :e AND (is_deleted IS NULL OR is_deleted = 0)";
        $params = [':e' => $exam_id];
        if ($role === 'teacher') {
            $sql .= " AND teacher_id = :t";
            $params[':t'] = $uid;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $found = $st->fetch(PDO::FETCH_ASSOC);
        if ($found) { $exam = $found; }
    } catch (PDOException $e) {
    }

    if ($exam) {
        $st = $pdo->prepare("SELECT format_id, format_name FROM exam_formats WHERE exam_id = :e ORDER BY format_id ASC");
        $st->execute([':e' => $exam_id]);
        $formats = $st->fetchAll(PDO::FETCH_ASSOC);

        $cls = trim((string)($exam['class_assigned'] ?? ''));
        if ($cls === '') { $cls = trim((string)($exam['class'] ?? '')); }
        if ($cls === '' || stripos($cls, 'all') === 0) {
            $st = $pdo->query("SELECT user_id, username, reg_no, class, class_section FROM users WHERE role = 'student' ORDER BY username ASC");
        } else {
            $st = $pdo->prepare("SELECT user_id, username, reg_no, class, class_section FROM users WHERE role = 'student' AND (class_section = :c1 OR class = :c2) ORDER BY username ASC");
            $st->execute([':c1' => $cls, ':c2' => $cls]);
        }
        $students = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT student_id, assigned_format_id FROM student_attempts WHERE exam_id = :e");
        $st->execute([':e' => $exam_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $started[intval($r['student_id'])] = ($r['assigned_format_id'] === null) ? 0 : intval($r['assigned_format_id']);
        }
    }
}

// Handle saving
if ($exam && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $flash = 'Security token expired. Please reload the page and try again.';
        $flashType = 'danger';
    } elseif (empty($formats)) {
        $flash = 'This exam has no sets yet. Add questions with sets first.';
        $flashType = 'warning';
    } else {
        $action = (string)($_POST['action'] ?? 'save');
        $validIds = [];
        foreach ($formats as $f) { $validIds[] = intval($f['format_id']); }

        $open = [];
        foreach ($students as $s) {
            $sid = intval($s['user_id']);
            if (!isset($started[$sid])) { $open[] = $sid; }
        }

        try {
            $pdo->beginTransaction();
            $del = $pdo->prepare("DELETE FROM exam_allocations WHERE exam_id = :e AND student_id = :s");
            $ins = $pdo->prepare("INSERT INTO exam_allocations (exam_id, student_id, format_id) VALUES (:e, :s, :f)");
            $changed = 0;

            if ($action === 'auto') {
                $i = 0;
                $n = count($validIds);
                foreach ($open as $sid) {
                    $del->execute([':e' => $exam_id, ':s' => $sid]);
                    $ins->execute([':e' => $exam_id, ':s' => $sid, ':f' => $validIds[$i % $n]]);
                    $i++;
                    $changed++;
                }
            } elseif ($action === 'clear') {
                foreach ($open as $sid) {
                    $del->execute([':e' => $exam_id, ':s' => $sid]);
                    $changed++;
                }
            } else {
                $posted = (isset($_POST['fmt']) && is_array($_POST['fmt'])) ? $_POST['fmt'] : [];
                foreach ($open as $sid) {
                    $val = isset($posted[$sid]) ? intval($posted[$sid]) : 0;
                    $del->execute([':e' => $exam_id, ':s' => $sid]);
                    if ($val > 0 && in_array($val, $validIds, true)) {
                        $ins->execute([':e' => $exam_id, ':s' => $sid, ':f' => $val]);
                    }
                    $changed++;
                }
            }
            $pdo->commit();
            $flash = "Saved. {$changed} student(s) updated.";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $flash = 'Could not save: ' . $e->getMessage();
            $flashType = 'danger';
        }
    }
}

// Load current allocations (after any save)
if ($exam) {
    try {
        $st = $pdo->prepare("SELECT student_id, format_id FROM exam_allocations WHERE exam_id = :e");
        $st->execute([':e' => $exam_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $alloc[intval($r['student_id'])] = intval($r['format_id']);
        }
    } catch (PDOException $e) {
    }
}

$fname = [];
$counts = [];
foreach ($formats as $f) {
    $fname[intval($f['format_id'])] = $f['format_name'];
    $counts[intval($f['format_id'])] = 0;
}
$unassigned = 0;
foreach ($students as $s) {
    $sid = intval($s['user_id']);
    if (isset($started[$sid])) {
        $fid = $started[$sid];
    } else {
        $fid = isset($alloc[$sid]) ? $alloc[$sid] : 0;
    }
    if ($fid > 0 && isset($counts[$fid])) { $counts[$fid]++; } else { $unassigned++; }
}
$isSetMode = $exam ? (intval($exam['exam_mode'] ?? 1) === 3) : false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assign Sets - ChronosExam</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
    <style>
        body { min-height: 100vh; }
        .assign-wrap { max-width: 980px; margin: 0 auto; padding: 16px; }
        .set-pill { display: inline-block; padding: 2px 10px; border-radius: 999px; border: 1px solid currentColor; font-size: .8rem; font-weight: 600; margin: 2px 4px 2px 0; }
        @media (max-width: 575px) { .assign-wrap { padding: 10px; } }
    </style>
</head>
<body>
<div class="assign-wrap">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h4 class="mb-0"><i class="bi bi-shuffle me-2"></i>Assign Sets to Students</h4>
        <a href="<?php echo chx_h($backUrl); ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>

    <?php if ($flash !== ''): ?>
        <div class="alert alert-<?php echo chx_h($flashType); ?>"><?php echo chx_h($flash); ?></div>
    <?php endif; ?>

    <?php if (!$exam): ?>
        <?php if ($exam_id > 0): ?>
            <div class="alert alert-danger">Exam not found, or you do not have access to it.</div>
        <?php endif; ?>
        <div class="card p-3">
            <h6 class="mb-3">Choose an exam that uses Sets</h6>
            <?php if (empty($setExams)): ?>
                <p class="text-muted mb-0">No exams with the "Sets" mode were found.</p>
            <?php else: ?>
                <div class="list-group">
                    <?php foreach ($setExams as $ex): ?>
                        <a class="list-group-item list-group-item-action" href="assign_formats.php?exam_id=<?php echo intval($ex['exam_id']); ?>">
                            <?php echo chx_h($ex['title']); ?> <span class="text-muted small">(<?php echo chx_h($ex['exam_code']); ?>)</span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="card p-3 mb-3">
            <div class="fw-bold"><?php echo chx_h($exam['title']); ?> <span class="text-muted small">(<?php echo chx_h($exam['exam_code']); ?>)</span></div>
            <div class="mt-2">
                <?php foreach ($formats as $f): ?>
                    <span class="set-pill"><?php echo chx_h($f['format_name']); ?>: <?php echo intval($counts[intval($f['format_id'])]); ?></span>
                <?php endforeach; ?>
                <span class="set-pill">Auto/unassigned: <?php echo intval($unassigned); ?></span>
            </div>
            <?php if (!$isSetMode): ?>
                <div class="alert alert-warning mt-3 mb-0">This exam is not in "Sets" mode, so these assignments will not be used. Change the exam mode to Sets first.</div>
            <?php endif; ?>
            <?php if (empty($formats)): ?>
                <div class="alert alert-warning mt-3 mb-0">This exam has no sets yet. Add questions and assign them to sets first.</div>
            <?php endif; ?>
        </div>

        <form method="post" action="assign_formats.php?exam_id=<?php echo intval($exam_id); ?>">
            <input type="hidden" name="csrf" value="<?php echo chx_h($csrf); ?>">
            <input type="hidden" name="exam_id" value="<?php echo intval($exam_id); ?>">

            <div class="card p-0 mb-3">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Student</th>
                                <th>Class</th>
                                <th style="min-width:170px;">Set</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($students)): ?>
                            <tr><td colspan="5" class="text-center text-muted py-4">No students found for this exam's class.</td></tr>
                        <?php endif; ?>
                        <?php $n = 0; foreach ($students as $s): $n++; $sid = intval($s['user_id']); $isLocked = isset($started[$sid]); ?>
                            <tr>
                                <td><?php echo $n; ?></td>
                                <td>
                                    <div class="fw-semibold"><?php echo chx_h($s['username']); ?></div>
                                    <div class="small text-muted"><?php echo chx_h($s['reg_no']); ?></div>
                                </td>
                                <td class="small"><?php echo chx_h(!empty($s['class_section']) ? $s['class_section'] : $s['class']); ?></td>
                                <td>
                                    <?php if ($isLocked): ?>
                                        <select class="form-select form-select-sm" disabled>
                                            <option><?php echo chx_h(($started[$sid] > 0 && isset($fname[$started[$sid]])) ? $fname[$started[$sid]] : 'Not recorded'); ?></option>
                                        </select>
                                    <?php else: ?>
                                        <select class="form-select form-select-sm" name="fmt[<?php echo $sid; ?>]">
                                            <option value="0">Auto (system decides)</option>
                                            <?php foreach ($formats as $f): $fid = intval($f['format_id']); ?>
                                                <option value="<?php echo $fid; ?>"<?php echo (isset($alloc[$sid]) && $alloc[$sid] === $fid) ? ' selected' : ''; ?>><?php echo chx_h($f['format_name']); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    <?php endif; ?>
                                </td>
                                <td class="small">
                                    <?php if ($isLocked): ?>
                                        <span class="badge bg-secondary">Started - locked</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Not started</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2">
                <button type="submit" name="action" value="save" class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Save assignments</button>
                <button type="submit" name="action" value="auto" class="btn btn-outline-info" onclick="return confirm('Distribute sets evenly to all students who have not started? This replaces their current selection.');"><i class="bi bi-shuffle me-1"></i>Auto-distribute evenly</button>
                <button type="submit" name="action" value="clear" class="btn btn-outline-danger" onclick="return confirm('Clear manual sets for students who have not started? They will get a set automatically when they begin.');"><i class="bi bi-eraser me-1"></i>Clear all</button>
            </div>
            <p class="text-muted small mt-3 mb-0">Students who already started keep their set. Students left on "Auto" are given a set when they open the exam.</p>
        </form>
    <?php endif; ?>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/chronos-theme.js"></script>
</body>
</html>

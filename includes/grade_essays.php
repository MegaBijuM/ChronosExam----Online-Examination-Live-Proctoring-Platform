<?php
session_start();
require 'includes/db.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['teacher', 'admin'], true)) {
    header("Location: login.php");
    exit;
}
$teacher_id = intval($_SESSION['user_id']);
$role       = $_SESSION['role'];
$is_admin   = ($role === 'admin');
$home_link  = $is_admin ? 'admin_dashboard.php' : 'teacher_dashboard.php';

function chronos_ge_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Re-grade every answer of an attempt (teacher marks override) and store the new score and pending count. */
function chronos_ge_recalc(PDO $pdo, $result_id, $attempt_id) {
    $st = $pdo->prepare("SELECT aq.options_map, aq.answered_option, aq.answer_data, aq.marks_awarded,
                                q.question_type, q.question_data, q.correct_option, q.marks
                         FROM attempt_questions aq JOIN questions q ON q.question_id = aq.question_id
                         WHERE aq.attempt_id = :a");
    $st->execute([':a' => $attempt_id]);
    $score = 0; $pending = 0;
    foreach ($st->fetchAll() as $r) {
        $marks = intval($r['marks'] ?: 1);
        $g = chronos_grade_question(
            ['question_type' => $r['question_type'], 'question_data' => $r['question_data'], 'correct_option' => $r['correct_option'], 'marks' => $marks],
            $r['answered_option'], $r['options_map'], $r['answer_data'], $r['marks_awarded']
        );
        $score += $g['awarded'];
        if ($g['status'] === 'pending') $pending++;
    }
    $pdo->prepare("UPDATE student_results SET score = :s, eval_pending = :p WHERE result_id = :r")
        ->execute([':s' => $score, ':p' => $pending, ':r' => $result_id]);
    return ['score' => $score, 'pending' => $pending];
}

/** Result row + exam + student, only if this teacher may mark it. */
function chronos_ge_load_result(PDO $pdo, $rid, $is_admin, $teacher_id) {
    $sql = "SELECT r.*, u.full_name, u.reg_no, e.title AS exam_title, e.exam_code, e.teacher_id
            FROM student_results r
            JOIN users u ON u.user_id = r.student_id
            JOIN exams e ON e.exam_id = r.exam_id
            WHERE r.result_id = :r";
    $p = [':r' => $rid];
    if (!$is_admin) { $sql .= " AND e.teacher_id = :t"; $p[':t'] = $teacher_id; }
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetch();
}

function chronos_ge_attempt_rows(PDO $pdo, $exam_id, $student_id) {
    $a = $pdo->prepare("SELECT attempt_id FROM student_attempts WHERE exam_id = :e AND student_id = :s ORDER BY attempt_id DESC LIMIT 1");
    $a->execute([':e' => $exam_id, ':s' => $student_id]);
    $attempt_id = intval($a->fetchColumn());
    if ($attempt_id <= 0) return [0, []];
    $st = $pdo->prepare("SELECT aq.*, q.question_text, q.question_type, q.question_data, q.correct_option, q.option_a, q.option_b, q.option_c, q.option_d,
                                q.marks, q.image_path, es.title AS section_title
                         FROM attempt_questions aq
                         JOIN questions q ON q.question_id = aq.question_id
                         LEFT JOIN exam_sections es ON es.section_id = q.section_id
                         WHERE aq.attempt_id = :a ORDER BY aq.display_order ASC");
    $st->execute([':a' => $attempt_id]);
    return [$attempt_id, $st->fetchAll()];
}

/** Does this answer need (or allow) a teacher's mark? */
function chronos_ge_manual(array $r) {
    $t = chronos_qtype_key($r['question_type'] ?? 'mcq');
    if (in_array($t, ['essay', 'coding'], true)) return true;
    if ($t === 'short') { $qd = chronos_qdata($r); if (empty($qd['answers'])) return true; }
    return ($r['eval_status'] ?? '') === 'pending' || ($r['marks_awarded'] !== null && $r['marks_awarded'] !== '');
}

$rid = intval($_GET['result_id'] ?? ($_POST['result_id'] ?? 0));
$flash = null;

// ------------------------------------------------------------------ SAVE MARKS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_marks']) && $rid > 0) {
    $res = chronos_ge_load_result($pdo, $rid, $is_admin, $teacher_id);
    if (!$res || !chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['ge_flash'] = ['danger', 'Could not save: invalid or expired security token, or you may not mark this result.'];
        header("Location: grade_essays.php" . ($res ? "?result_id=$rid" : ''));
        exit;
    }
    list($attempt_id, $rows) = chronos_ge_attempt_rows($pdo, intval($res['exam_id']), intval($res['student_id']));
    $upd = $pdo->prepare("UPDATE attempt_questions SET marks_awarded = :m, eval_status = 'done', teacher_feedback = :f WHERE id = :id");
    $updF = $pdo->prepare("UPDATE attempt_questions SET teacher_feedback = :f WHERE id = :id");
    foreach ($rows as $r) {
        $qid = intval($r['question_id']);
        if (!isset($_POST['m_' . $qid]) && !isset($_POST['f_' . $qid])) continue; // question was not on the form
        $max = intval($r['marks'] ?: 1);
        $fb  = trim(mb_substr((string)($_POST['f_' . $qid] ?? ''), 0, 2000));
        $fb  = ($fb === '') ? null : $fb;
        $mv  = trim((string)($_POST['m_' . $qid] ?? ''));
        if ($mv !== '' && is_numeric($mv)) {
            $m = max(0, min($max, intval(round(floatval($mv)))));
            $upd->execute([':m' => $m, ':f' => $fb, ':id' => $r['id']]);
        } else {
            $updF->execute([':f' => $fb, ':id' => $r['id']]);   // feedback only, mark left as it was
        }
    }
    $new = chronos_ge_recalc($pdo, $rid, $attempt_id);

    if (isset($_POST['go_next'])) {
        $sql = "SELECT r.result_id FROM student_results r JOIN exams e ON e.exam_id = r.exam_id
                WHERE r.eval_pending > 0 AND r.exam_id = :ex AND r.result_id <> :rid" . ($is_admin ? "" : " AND e.teacher_id = :t") . " ORDER BY r.result_id ASC LIMIT 1";
        $p = [':ex' => $res['exam_id'], ':rid' => $rid];
        if (!$is_admin) $p[':t'] = $teacher_id;
        $nx = $pdo->prepare($sql); $nx->execute($p);
        $next = intval($nx->fetchColumn());
        $_SESSION['ge_flash'] = ['success', 'Saved. ' . $res['full_name'] . ' now has ' . $new['score'] . ' / ' . intval($res['total_marks']) . ($new['pending'] ? " ({$new['pending']} still pending)" : '') . '.'];
        header("Location: grade_essays.php" . ($next ? "?result_id=$next" : "?exam_id=" . intval($res['exam_id'])));
        exit;
    }
    $_SESSION['ge_flash'] = ['success', 'Marks saved. Score is now ' . $new['score'] . ' / ' . intval($res['total_marks']) . ($new['pending'] ? " - {$new['pending']} answer(s) still waiting for marking." : ' - marking is complete.')];
    header("Location: grade_essays.php?result_id=$rid" . (isset($_POST['all_q']) ? '&all_q=1' : ''));
    exit;
}
if (!empty($_SESSION['ge_flash'])) { $flash = $_SESSION['ge_flash']; unset($_SESSION['ge_flash']); }

$show_all_q = isset($_GET['all_q']);
$csrf = chronos_csrf_token();
$res = null; $rows = []; $attempt_id = 0; $list = []; $exams = [];

if ($rid > 0) {
    $res = chronos_ge_load_result($pdo, $rid, $is_admin, $teacher_id);
    if ($res) list($attempt_id, $rows) = chronos_ge_attempt_rows($pdo, intval($res['exam_id']), intval($res['student_id']));
} else {
    $filter_exam = intval($_GET['exam_id'] ?? 0);
    $show_all    = isset($_GET['all']);
    $ep = []; $esql = "SELECT exam_id, title, exam_code FROM exams" . ($is_admin ? "" : " WHERE teacher_id = :t") . " ORDER BY exam_id DESC";
    if (!$is_admin) $ep[':t'] = $teacher_id;
    $es = $pdo->prepare($esql); $es->execute($ep); $exams = $es->fetchAll();

    $sql = "SELECT r.result_id, r.exam_id, r.score, r.total_marks, r.eval_pending, r.submitted_at, u.full_name, u.reg_no, e.title AS exam_title, e.exam_code
            FROM student_results r JOIN users u ON u.user_id = r.student_id JOIN exams e ON e.exam_id = r.exam_id WHERE 1=1";
    $p = [];
    if (!$is_admin) { $sql .= " AND e.teacher_id = :t"; $p[':t'] = $teacher_id; }
    if ($filter_exam > 0) { $sql .= " AND r.exam_id = :ex"; $p[':ex'] = $filter_exam; }
    if (!$show_all) $sql .= " AND r.eval_pending > 0";
    $sql .= " ORDER BY r.eval_pending DESC, r.submitted_at DESC LIMIT 500";
    $ls = $pdo->prepare($sql); $ls->execute($p); $list = $ls->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Marking - ChronosExam</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link rel="stylesheet" href="assets/css/chronos-theme.css">
    <script>
        (function () {
            var t = localStorage.getItem('chronos_theme');
            if (t && t !== 'signature') document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <style>
        .ans-box { white-space: pre-wrap; word-break: break-word; background: var(--table-header); border: 1px solid var(--border-color);
            border-radius: 8px; padding: .7rem .9rem; margin: 0; font-family: inherit; max-height: 340px; overflow: auto; }
        .ans-box.code { background: #0f172a; color: #e2e8f0; font-family: Consolas, 'Courier New', monospace; font-size: .88rem; border-color: #334155; }
        .ans-empty { color: var(--text-muted, #64748b); font-style: italic; }
        .key-box { font-size: .85rem; border-left: 4px solid var(--accent-emerald); padding: .35rem .7rem; background: var(--table-header); border-radius: 6px; white-space: pre-wrap; }
        .mark-input { max-width: 110px; font-weight: 700; }
    </style>
</head>
<body>
<header class="py-2 px-3 px-md-4 border-bottom" style="border-color: var(--card-border) !important;">
    <div class="container d-flex justify-content-between align-items-center flex-wrap gap-2">
        <a href="<?php echo $home_link; ?>" class="d-flex align-items-center gap-2 text-decoration-none">
            <div class="brand-badge" style="width:32px;height:32px;font-size:1.1rem;">C</div>
            <span class="fs-5 fw-bold">Chronos<span class="text-emerald">Exam</span></span>
        </a>
        <div class="d-flex gap-2 flex-wrap">
            <a href="grade_essays.php" class="btn btn-sm btn-outline-secondary fw-bold"><i class="bi bi-pencil-square me-1"></i> Marking</a>
            <a href="teacher_results.php" class="btn btn-sm btn-outline-secondary fw-bold"><i class="bi bi-bar-chart-steps me-1"></i> Results</a>
            <a href="<?php echo $home_link; ?>" class="btn btn-sm btn-outline-secondary fw-bold"><i class="bi bi-house-door me-1"></i> Dashboard</a>
        </div>
    </div>
</header>

<main class="container py-4">
<?php if ($flash): ?>
    <div class="alert alert-<?php echo chronos_ge_h($flash[0]); ?> border-0 shadow-sm"><?php echo chronos_ge_h($flash[1]); ?></div>
<?php endif; ?>

<?php if ($rid > 0 && !$res): ?>
    <div class="card card-modern p-5 text-center">
        <h4 class="fw-bold">Result not found</h4>
        <p class="text-muted">This submission does not exist or belongs to another teacher.</p>
        <a href="grade_essays.php" class="btn btn-emerald fw-bold align-self-center">Back to marking list</a>
    </div>

<?php elseif ($res): ?>
    <?php
        $visible = [];
        foreach ($rows as $r) { if ($show_all_q || chronos_ge_manual($r)) $visible[] = $r; }
        $pend_now = intval($res['eval_pending']);
    ?>
    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-3">
        <div>
            <a href="grade_essays.php?exam_id=<?php echo intval($res['exam_id']); ?>" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Back to list</a>
            <h3 class="fw-bold mb-0 mt-1"><?php echo chronos_ge_h($res['full_name']); ?> <span class="text-muted fs-6">(<?php echo chronos_ge_h($res['reg_no']); ?>)</span></h3>
            <div class="text-muted"><?php echo chronos_ge_h($res['exam_title']); ?> &middot; <?php echo chronos_ge_h($res['exam_code']); ?></div>
        </div>
        <div class="text-end">
            <div class="fs-3 fw-bold text-emerald"><?php echo intval($res['score']); ?> <span class="fs-6 text-muted">/ <?php echo intval($res['total_marks']); ?></span></div>
            <?php if ($pend_now > 0): ?>
                <span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i><?php echo $pend_now; ?> pending</span>
            <?php else: ?>
                <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Marking complete</span>
            <?php endif; ?>
            <div class="mt-2">
                <?php if ($show_all_q): ?>
                    <a class="small" href="grade_essays.php?result_id=<?php echo $rid; ?>">Show only answers that need marking</a>
                <?php else: ?>
                    <a class="small" href="grade_essays.php?result_id=<?php echo $rid; ?>&all_q=1">Show all questions (override any mark)</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!$attempt_id): ?>
        <div class="alert alert-warning">No attempt data was found for this submission.</div>
    <?php elseif (!$visible): ?>
        <div class="card card-modern p-4 text-center text-muted">This submission has no answers that need manual marking.</div>
    <?php else: ?>
    <form method="POST" action="grade_essays.php">
        <input type="hidden" name="csrf_token" value="<?php echo chronos_ge_h($csrf); ?>">
        <input type="hidden" name="result_id" value="<?php echo $rid; ?>">
        <?php if ($show_all_q): ?><input type="hidden" name="all_q" value="1"><?php endif; ?>

        <?php foreach ($visible as $n => $r):
            $qid  = intval($r['question_id']);
            $type = chronos_qtype_key($r['question_type']);
            $max  = intval($r['marks'] ?: 1);
            $d    = chronos_qdata($r);
            $given = chronos_student_answer_text($r, $r['answered_option'], $r['answer_data'], $r['options_map']);
            $isText = in_array($type, ['essay', 'short', 'coding'], true);
            $auto = chronos_grade_question(
                ['question_type' => $type, 'question_data' => $r['question_data'], 'correct_option' => $r['correct_option'], 'marks' => $max],
                $r['answered_option'], $r['options_map'], $r['answer_data'], null);
            $is_marked = ($r['marks_awarded'] !== null && $r['marks_awarded'] !== '');
            $key = trim(chronos_correct_answer_text($r));
            $words = ($type === 'essay' && $given !== '') ? count(preg_split('/\s+/u', trim($given))) : 0;
        ?>
        <div class="card card-modern p-3 p-md-4 mb-3">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                <div>
                    <span class="badge bg-secondary me-1"><i class="bi <?php echo chronos_qtype_icon($type); ?> me-1"></i><?php echo chronos_ge_h(chronos_qtype_label($type)); ?></span>
                    <?php if (!empty($r['section_title'])): ?><span class="badge border text-muted"><?php echo chronos_ge_h($r['section_title']); ?></span><?php endif; ?>
                    <span class="text-muted small ms-1">Question <?php echo intval($r['display_order']); ?></span>
                </div>
                <div>
                    <?php if ($is_marked): ?><span class="badge bg-success">Marked: <?php echo intval($r['marks_awarded']); ?> / <?php echo $max; ?></span>
                    <?php elseif ($auto['status'] === 'pending'): ?><span class="badge bg-warning text-dark">Needs marking</span>
                    <?php else: ?><span class="badge bg-light text-dark border">Auto: <?php echo intval($auto['awarded']); ?> / <?php echo $max; ?></span><?php endif; ?>
                </div>
            </div>

            <div class="fw-semibold mb-2" style="white-space: pre-wrap;"><?php echo chronos_ge_h($r['question_text']); ?></div>
            <?php if (!empty($r['image_path'])): ?>
                <img src="<?php echo chronos_ge_h($r['image_path']); ?>" class="img-fluid rounded border mb-2" style="max-height:200px;" alt="Question image">
            <?php endif; ?>
            <?php if ($type === 'pseudocode' && !empty($d['code'])): ?>
                <pre class="ans-box code mb-2"><?php echo chronos_ge_h($d['code']); ?></pre>
            <?php endif; ?>

            <div class="small text-uppercase fw-bold text-muted mb-1">Student's answer<?php echo $words ? " ({$words} words)" : ''; ?></div>
            <?php if ($given === ''): ?>
                <div class="ans-empty mb-2">No answer given.</div>
            <?php else: ?>
                <pre class="ans-box<?php echo $type === 'coding' ? ' code' : ''; ?> mb-2"><?php echo chronos_ge_h($given); ?></pre>
            <?php endif; ?>

            <?php if ($key !== ''): ?>
                <div class="key-box mb-2"><strong><?php
                    echo $type === 'essay' ? 'Rubric / marking guide' : ($type === 'coding' ? 'Expected output / reference' : 'Correct answer');
                ?>:</strong> <?php echo chronos_ge_h($key); ?></div>
            <?php endif; ?>

            <div class="row g-2 align-items-end mt-1">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label small fw-bold mb-1">Marks (0 - <?php echo $max; ?>)</label>
                    <div class="input-group">
                        <input type="number" class="form-control mark-input" name="m_<?php echo $qid; ?>" id="m_<?php echo $qid; ?>" min="0" max="<?php echo $max; ?>" step="1"
                               value="<?php echo $is_marked ? intval($r['marks_awarded']) : ''; ?>" placeholder="-">
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="document.getElementById('m_<?php echo $qid; ?>').value = <?php echo $max; ?>" title="Full marks">Full</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="document.getElementById('m_<?php echo $qid; ?>').value = 0" title="Zero">0</button>
                    </div>
                </div>
                <div class="col-sm-8 col-md-9">
                    <label class="form-label small fw-bold mb-1">Feedback for the student (optional)</label>
                    <textarea class="form-control" name="f_<?php echo $qid; ?>" rows="2" maxlength="2000"><?php echo chronos_ge_h($r['teacher_feedback'] ?? ''); ?></textarea>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <div class="d-flex gap-2 flex-wrap justify-content-end sticky-bottom py-2" style="background: var(--body-bg, transparent);">
            <button type="submit" name="save_marks" value="1" class="btn btn-emerald fw-bold px-4"><i class="bi bi-check2-circle me-1"></i> Save marks &amp; recalculate</button>
            <button type="submit" name="save_marks" value="1" class="btn btn-outline-success fw-bold px-4" onclick="var h=document.createElement('input');h.type='hidden';h.name='go_next';h.value='1';this.form.appendChild(h);"><i class="bi bi-skip-forward me-1"></i> Save &amp; next student</button>
        </div>
    </form>
    <?php endif; ?>

<?php else: ?>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h3 class="fw-bold mb-0"><i class="bi bi-pencil-square text-emerald me-2"></i>Marking</h3>
            <div class="text-muted small">Essay, coding and short answers that need a teacher's marks.</div>
        </div>
        <form method="GET" class="d-flex gap-2 flex-wrap align-items-center">
            <select name="exam_id" class="form-select form-select-sm" style="min-width:220px;" onchange="this.form.submit()">
                <option value="0">All exams</option>
                <?php foreach ($exams as $ex): ?>
                    <option value="<?php echo intval($ex['exam_id']); ?>" <?php echo ($filter_exam === intval($ex['exam_id'])) ? 'selected' : ''; ?>>
                        <?php echo chronos_ge_h($ex['title'] . ' (' . $ex['exam_code'] . ')'); ?></option>
                <?php endforeach; ?>
            </select>
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="all" value="1" id="allChk" <?php echo $show_all ? 'checked' : ''; ?> onchange="this.form.submit()">
                <label class="form-check-label small" for="allChk">Include fully marked</label>
            </div>
        </form>
    </div>

    <div class="card card-modern p-0 overflow-hidden">
        <?php if (!$list): ?>
            <div class="p-5 text-center text-muted"><i class="bi bi-check2-all fs-1 text-emerald d-block mb-2"></i>Nothing is waiting for marking.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Student</th><th>Exam</th><th class="text-center">Score</th><th class="text-center">Status</th><th>Submitted</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($list as $l): ?>
                    <tr>
                        <td><div class="fw-bold"><?php echo chronos_ge_h($l['full_name']); ?></div><div class="small text-muted"><?php echo chronos_ge_h($l['reg_no']); ?></div></td>
                        <td><?php echo chronos_ge_h($l['exam_title']); ?><div class="small text-muted"><?php echo chronos_ge_h($l['exam_code']); ?></div></td>
                        <td class="text-center fw-bold"><?php echo intval($l['score']); ?> / <?php echo intval($l['total_marks']); ?></td>
                        <td class="text-center">
                            <?php if (intval($l['eval_pending']) > 0): ?><span class="badge bg-warning text-dark"><?php echo intval($l['eval_pending']); ?> pending</span>
                            <?php else: ?><span class="badge bg-success">Complete</span><?php endif; ?>
                        </td>
                        <td class="small text-muted"><?php echo chronos_ge_h($l['submitted_at']); ?></td>
                        <td class="text-end"><a href="grade_essays.php?result_id=<?php echo intval($l['result_id']); ?>" class="btn btn-sm btn-emerald fw-bold">Mark</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
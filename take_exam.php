<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

// ==========================================================================
// QUESTION TYPES - helpers used by this page (fetching, saving, rendering)
// ==========================================================================
function chronos_te_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Questions of an exam in the teacher's order: sections first, then question order. Shuffling stays INSIDE each section. */
function chronos_te_fetch_questions(PDO $pdo, $exam_id, $shuffle, $format_id = null) {
    $sql = "SELECT q.*, es.title AS section_title, es.instructions AS section_instructions
            FROM questions q LEFT JOIN exam_sections es ON es.section_id = q.section_id
            WHERE q.exam_id = :e";
    $p = [':e' => $exam_id];
    if ($format_id) { $sql .= " AND (q.format_id = :f OR q.format_id IS NULL)"; $p[':f'] = $format_id; }
    $sql .= " ORDER BY COALESCE(es.sort_order, 9999) ASC, COALESCE(q.section_id, 0) ASC, "
          . ($shuffle ? "RAND()" : "q.sort_order ASC, q.question_id ASC");
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}

/** Deterministic shuffle: the same student sees the same order after a page reload. */
function chronos_te_seeded_shuffle(array $items, $seed) {
    $keyed = [];
    foreach (array_values($items) as $i => $it) {
        $keyed[] = [crc32($seed . '|' . $i . '|' . (is_array($it) ? json_encode($it) : (string)$it)), $i, $it];
    }
    usort($keyed, function ($a, $b) { return ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]); });
    return array_map(function ($k) { return $k[2]; }, $keyed);
}

/**
 * Validate and normalise an answer sent by the browser for a non single-letter question.
 * Returns array = clean answer, null = empty answer (clears it), false = invalid (ignored).
 */
function chronos_te_clean_answer($type, array $q, $ans) {
    $d = chronos_qdata($q);
    $str = function ($v, $max) {
        $v = is_scalar($v) ? (string)$v : '';
        return mb_substr(str_replace("\0", '', $v), 0, $max);
    };
    switch ($type) {
        case 'msq':
            $n = count($d['options'] ?? []);
            $out = [];
            foreach ((array)$ans as $v) {
                if (is_numeric($v) && intval($v) >= 0 && intval($v) < $n) { $out[intval($v)] = (string)intval($v); }
            }
            ksort($out);
            $out = array_values($out);
            return $out ? $out : null;

        case 'fib':
            $n = count($d['blanks'] ?? []);
            if ($n < 1) return false;
            $given = is_array($ans) ? array_values($ans) : [];
            $out = []; $any = false;
            for ($i = 0; $i < $n; $i++) {
                $s = trim($str($given[$i] ?? '', 300));
                if ($s !== '') $any = true;
                $out[] = $s;
            }
            return $any ? $out : null;

        case 'numerical': case 'short': case 'essay': case 'coding':
            $max = ['numerical' => 40, 'short' => 1000, 'essay' => 50000, 'coding' => 50000][$type];
            $v = is_array($ans) ? reset($ans) : $ans;
            $s = $str($v, $max);
            if (trim($s) === '') return null;
            return [$type === 'numerical' ? trim($s) : $s];

        case 'match':
            $pairs = $d['pairs'] ?? [];
            if (count($pairs) < 1) return false;
            $allowed = [];
            foreach ($pairs as $p) { $allowed[] = (string)($p['r'] ?? ''); }
            foreach (($d['distractors'] ?? []) as $x) { $allowed[] = (string)$x; }
            $given = is_array($ans) ? array_values($ans) : [];
            $out = []; $any = false;
            for ($i = 0; $i < count($pairs); $i++) {
                $g = $str($given[$i] ?? '', 500);
                if ($g !== '' && !in_array($g, $allowed, true)) $g = '';
                if ($g !== '') $any = true;
                $out[] = $g;
            }
            return $any ? $out : null;

        case 'order':
            $items = array_map('strval', $d['items'] ?? []);
            if (count($items) < 2) return false;
            $given = is_array($ans) ? array_map('strval', array_values($ans)) : [];
            $a = $items; $b = $given;
            sort($a); sort($b);
            if ($a !== $b) return false;
            return $given;
    }
    return false;
}

/** HTML of the answer area for every non single-letter type. Never prints the correct answer. */
function chronos_te_answer_html(array $q, $index, $saved_raw, $seed) {
    $type = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $d    = chronos_qdata($q);
    $qid  = intval($q['question_id']);
    $saved = ($saved_raw !== '' && $saved_raw !== null) ? json_decode((string)$saved_raw, true) : null;
    if (!is_array($saved)) $saved = null;
    $h = 'chronos_te_h';

    ob_start();
    echo '<div class="cx-answer" id="cxAns_' . intval($index) . '" data-type="' . $type . '" data-index="' . intval($index) . '" data-qid="' . $qid . '">';

    switch ($type) {
        case 'msq':
            echo '<div class="cx-hint"><i class="bi bi-info-circle me-1"></i>More than one option can be correct. Select all that apply.</div>';
            $savedSet = $saved ? array_map('strval', $saved) : [];
            foreach (($d['options'] ?? []) as $i => $opt) {
                $sel = in_array((string)$i, $savedSet, true);
                echo '<div class="option-card cx-msq-card' . ($sel ? ' selected' : '') . '" data-i="' . intval($i) . '" onclick="cxToggleMsq(this)">'
                   . '<div class="d-flex align-items-center gap-3"><div class="option-badge">' . chr(65 + intval($i)) . '</div>'
                   . '<span class="option-text">' . $h($opt) . '</span></div>'
                   . '<i class="bi bi-check-circle-fill text-emerald fs-5 check-icon' . ($sel ? '' : ' d-none') . '"></i></div>';
            }
            break;

        case 'fib':
            $n = count($d['blanks'] ?? []);
            $vals = $saved ? array_values($saved) : [];
            $input = function ($i) use ($vals, $h) {
                return '<input type="text" class="cx-blank" data-b="' . $i . '" maxlength="300" autocomplete="off" spellcheck="false" '
                     . 'value="' . $h($vals[$i] ?? '') . '" oninput="cxInput(this)" onblur="cxBlur(this)" placeholder="answer">';
            };
            $parts = explode('___', (string)$q['question_text']);
            echo '<div class="q-text-heading cx-pre">';
            $used = 0;
            foreach ($parts as $pi => $part) {
                echo $h($part);
                if ($pi < count($parts) - 1) {
                    if ($used < $n) { echo $input($used); $used++; } else { echo '___'; }
                }
            }
            echo '</div>';
            if ($used < $n) {
                echo '<div class="cx-extra-blanks">';
                for (; $used < $n; $used++) { echo '<div class="mb-2"><span class="cx-muted me-2">Blank ' . ($used + 1) . '</span>' . $input($used) . '</div>'; }
                echo '</div>';
            }
            break;

        case 'numerical':
            echo '<div class="cx-num-wrap"><input type="text" inputmode="decimal" class="form-control cx-field cx-num" maxlength="40" autocomplete="off" '
               . 'placeholder="Enter your numerical answer" value="' . $h($saved[0] ?? '') . '" oninput="cxInput(this)" onblur="cxBlur(this)">';
            if (!empty($d['unit'])) echo '<span class="cx-unit">' . $h($d['unit']) . '</span>';
            echo '</div>';
            break;

        case 'short':
            echo '<textarea class="form-control cx-field" rows="3" maxlength="1000" placeholder="Type your answer here" oninput="cxInput(this)" onblur="cxBlur(this)">'
               . $h($saved[0] ?? '') . '</textarea>';
            break;

        case 'essay':
            $limit = intval($d['word_limit'] ?? 0);
            echo '<textarea class="form-control cx-field cx-essay" rows="12" placeholder="Write your answer here" oninput="cxInput(this)" onblur="cxBlur(this)">'
               . $h($saved[0] ?? '') . '</textarea>';
            echo '<div class="cx-hint mt-1"><span class="cx-wc">0</span> words' . ($limit > 0 ? ' &middot; suggested limit: ' . $limit . ' words' : '') . '</div>';
            break;

        case 'coding':
            $lang = (string)($d['language'] ?? 'python');
            $starter = (string)($d['starter'] ?? '');
            $code = ($saved && isset($saved[0])) ? (string)$saved[0] : $starter;
            echo '<div class="cx-editor"><div class="cx-editor-bar"><span><i class="bi bi-code-slash me-1"></i>' . $h($lang) . '</span>'
               . '<span class="cx-muted">Tab = 4 spaces &middot; Esc then Tab leaves the editor &middot; Marked by your teacher</span></div>'
               . '<div class="cx-editor-body"><pre class="cx-gutter" aria-hidden="true">1</pre>'
               . '<textarea class="cx-field cx-code-ta" spellcheck="false" autocomplete="off" autocapitalize="off" wrap="off" data-starter="' . $h($starter) . '" '
               . 'oninput="cxInput(this)" onblur="cxBlur(this)" onkeydown="cxCodeKey(event, this)" '
               . 'onscroll="this.parentNode.querySelector(\'.cx-gutter\').scrollTop = this.scrollTop">' . $h($code) . '</textarea></div></div>';
            break;

        case 'match':
            $pairs = $d['pairs'] ?? [];
            $texts = [];
            foreach ($pairs as $p) { $texts[] = (string)($p['r'] ?? ''); }
            foreach (($d['distractors'] ?? []) as $x) { $texts[] = (string)$x; }
            $chips = [];
            foreach ($texts as $cid => $t) { $chips[] = ['cid' => $cid, 't' => $t]; }
            $chips = chronos_te_seeded_shuffle($chips, $seed . '-m' . $qid);
            // restore the saved placement (slot => chip id)
            $placed = []; $usedCid = [];
            foreach ($pairs as $i => $p) {
                $want = $saved[$i] ?? '';
                if ($want === '') continue;
                foreach ($chips as $c) {
                    if (!isset($usedCid[$c['cid']]) && $c['t'] === $want) { $placed[$i] = $c; $usedCid[$c['cid']] = true; break; }
                }
            }
            $chipHtml = function ($c) use ($h) {
                return '<div class="cx-chip" draggable="true" data-cid="' . $c['cid'] . '" data-txt="' . $h($c['t']) . '">' . $h($c['t']) . '</div>';
            };
            echo '<div class="cx-hint"><i class="bi bi-hand-index me-1"></i>Drag an option into a box, or tap an option and then tap a box. Tap a placed option to take it back.</div>';
            echo '<div class="cx-match"><div class="cx-match-left">';
            foreach ($pairs as $i => $p) {
                echo '<div class="cx-match-row"><div class="cx-match-l">' . $h($p['l'] ?? '') . '</div>'
                   . '<div class="cx-slot' . (isset($placed[$i]) ? ' filled' : '') . '" data-slot="' . intval($i) . '">'
                   . (isset($placed[$i]) ? $chipHtml($placed[$i]) : '') . '<span class="cx-slot-ph">Drop here</span></div></div>';
            }
            echo '</div><div class="cx-match-right"><div class="cx-bank-title">Options</div><div class="cx-bank">';
            foreach ($chips as $c) { if (!isset($usedCid[$c['cid']])) echo $chipHtml($c); }
            echo '</div></div></div>';
            break;

        case 'order':
            $items = array_map('strval', $d['items'] ?? []);
            $initial = chronos_te_seeded_shuffle($items, $seed . '-o' . $qid);
            if (count($initial) > 1 && $initial === $items) { $first = array_shift($initial); $initial[] = $first; }
            $display = $initial;
            if ($saved) {
                $sv = array_map('strval', array_values($saved));
                $a = $items; $b = $sv; sort($a); sort($b);
                if ($a === $b) $display = $sv;
            }
            // data-pos = position in the initial (shuffled) list, used by "Reset Answer"
            $posUsed = [];
            echo '<div class="cx-hint"><i class="bi bi-hand-index me-1"></i>Drag the items (or use the arrows) to put them in the correct order, first to last.</div>';
            echo '<ol class="cx-order">';
            foreach ($display as $t) {
                $pos = 0;
                foreach ($initial as $pi => $it) { if (!isset($posUsed[$pi]) && $it === $t) { $pos = $pi; $posUsed[$pi] = true; break; } }
                echo '<li draggable="true" data-txt="' . $h($t) . '" data-pos="' . $pos . '"><i class="bi bi-grip-vertical cx-grip"></i>'
                   . '<span class="cx-order-text">' . $h($t) . '</span>'
                   . '<span class="cx-order-btns"><button type="button" onclick="cxMoveItem(this, -1)" title="Move up"><i class="bi bi-chevron-up"></i></button>'
                   . '<button type="button" onclick="cxMoveItem(this, 1)" title="Move down"><i class="bi bi-chevron-down"></i></button></span></li>';
            }
            echo '</ol>';
            break;
    }
    echo '</div>';
    return ob_get_clean();
}


if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['student', 'teacher', 'admin'])) {
    header("Location: login.php");
    exit;
}

$student_id = $_SESSION['user_id'];
$is_preview = in_array($_SESSION['role'], ['teacher', 'admin']);
if (!$is_preview) {
    require_once 'includes/device_lock.php';
    chronos_device_lock_ensure($pdo);
    if (!chronos_device_lock_check($pdo, $student_id)) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(409);
            echo json_encode(['status' => 'session_replaced', 'message' => 'This account was opened on another device.']);
            exit;
        }
        session_unset(); session_destroy();
        header('Location: login.php');
        exit;
    }
}
$exam_id = intval($_GET['exam_id'] ?? 0);

$examStmt = $pdo->prepare("
    SELECT exams.*, classes.class_name, classes.class_code 
    FROM exams 
    LEFT JOIN classes ON exams.class_id = classes.class_id 
    WHERE exams.exam_id = :exam_id
");
$examStmt->execute([':exam_id' => $exam_id]);
$exam = $examStmt->fetch();

if (!$exam) {
    header("Location: " . ($is_preview ? "my_exams.php" : "student_dashboard.php"));
    exit;
}

// Strict Class/Cohort Security Gateway for students
$student_user = null;
if (!$is_preview) {
    $uStmt = $pdo->prepare("
        SELECT users.*, classes.class_name, classes.class_code 
        FROM users 
        LEFT JOIN classes ON users.class_id = classes.class_id 
        WHERE users.user_id = :uid
    ");
    $uStmt->execute([':uid' => $student_id]);
    $student_user = $uStmt->fetch();
    $student_class_id = $student_user['class_id'] ?? ($_SESSION['class_id'] ?? null);
    if ($student_class_id !== null) {
        $_SESSION['class_id'] = intval($student_class_id);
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

// Server-Side Schedule & Status Enforcement for Students
if (!$is_preview) {
    $exam_status = strtolower($exam['status'] ?? '');
    if ($exam_status !== 'published' || intval($exam['is_locked'] ?? 0) === 1) {
        $status_label = ($exam_status === 'draft') ? 'Draft (Not Yet Published)' : (($exam_status === 'locked' || intval($exam['is_locked'] ?? 0) === 1) ? 'Locked by Administrator' : ucfirst($exam_status ?: 'Unavailable'));
        echo "
        <!DOCTYPE html>
        <html lang='en'>
        <head>
            <meta charset='UTF-8'>
            <title>Assessment Unavailable - ChronosExam</title>
            <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
            <link rel='stylesheet' href='https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css'>
            <link rel='stylesheet' href='assets/css/chronos-theme.css'>
        </head>
        <body class='d-flex align-items-center justify-content-center min-vh-100 p-4' style='background-color: var(--body-bg, #f8fafc);'>
            <div class='card card-modern p-5 text-center shadow-lg border-warning' style='max-width:550px;'>
                <div class='text-warning mb-3 display-3'><i class='bi bi-lock-fill'></i></div>
                <h3 class='fw-bold text-dark mb-2'>Assessment Unavailable</h3>
                <p class='text-secondary fs-6 mb-4'>This examination is currently not open. Status: <strong>" . htmlspecialchars($status_label) . "</strong>.</p>
                <a href='student_dashboard.php' class='btn btn-emerald btn-lg fw-bold px-4'>Back to Student Dashboard</a>
            </div>
        </body>
        </html>
        ";
        exit;
    }

    $now = time();
    if (!empty($exam['scheduled_date'])) {
        $sched_str = $exam['scheduled_date'];
        if (!empty($exam['scheduled_time'])) {
            $sched_str .= ' ' . $exam['scheduled_time'];
        } elseif (!empty($exam['start_time'])) {
            $sched_str .= ' ' . $exam['start_time'];
        } else {
            $sched_str .= ' 00:00:00';
        }
        $sched_ts = strtotime($sched_str);
        if ($sched_ts !== false && $sched_ts > $now) {
            echo "
            <!DOCTYPE html>
            <html lang='en'>
            <head>
                <meta charset='UTF-8'>
                <title>Assessment Not Started - ChronosExam</title>
                <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
                <link rel='stylesheet' href='https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css'>
                <link rel='stylesheet' href='assets/css/chronos-theme.css'>
            </head>
            <body class='d-flex align-items-center justify-content-center min-vh-100 p-4' style='background-color: var(--body-bg, #f8fafc);'>
                <div class='card card-modern p-5 text-center shadow-lg border-info' style='max-width:550px;'>
                    <div class='text-primary mb-3 display-3'><i class='bi bi-clock-history'></i></div>
                    <h3 class='fw-bold text-dark mb-2'>Assessment Not Yet Started</h3>
                    <p class='text-secondary fs-6 mb-3'>This examination is scheduled to begin on:</p>
                    <div class='badge bg-primary fs-6 py-2 px-3 mb-4'>" . htmlspecialchars(date('M d, Y - h:i A', $sched_ts)) . "</div>
                    <p class='text-muted small mb-4'>Please return at the scheduled time to attempt the examination.</p>
                    <a href='student_dashboard.php' class='btn btn-emerald btn-lg fw-bold px-4'>Back to Student Dashboard</a>
                </div>
            </body>
            </html>
            ";
            exit;
        }
    }

    if (!empty($exam['end_time'])) {
        $end_ts = strtotime($exam['end_time']);
        if ($end_ts !== false && $end_ts < $now) {
            echo "
            <!DOCTYPE html>
            <html lang='en'>
            <head>
                <meta charset='UTF-8'>
                <title>Assessment Expired - ChronosExam</title>
                <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
                <link rel='stylesheet' href='https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css'>
                <link rel='stylesheet' href='assets/css/chronos-theme.css'>
            </head>
            <body class='d-flex align-items-center justify-content-center min-vh-100 p-4' style='background-color: var(--body-bg, #f8fafc);'>
                <div class='card card-modern p-5 text-center shadow-lg border-danger' style='max-width:550px;'>
                    <div class='text-danger mb-3 display-3'><i class='bi bi-calendar-x-fill'></i></div>
                    <h3 class='fw-bold text-dark mb-2'>Assessment Closed</h3>
                    <p class='text-secondary fs-6 mb-4'>The scheduled window for this examination concluded on " . htmlspecialchars(date('M d, Y - h:i A', $end_ts)) . ".</p>
                    <a href='student_dashboard.php' class='btn btn-emerald btn-lg fw-bold px-4'>Back to Student Dashboard</a>
                </div>
            </body>
            </html>
            ";
            exit;
        }
    }
}

// Check if examination has been Force-Stopped by Administrator
if (strtolower($exam['status'] ?? '') === 'stopped' || intval($exam['is_stopped'] ?? 0) === 1) {
    echo "
    <!DOCTYPE html>
    <html lang='en'>
    <head>
        <meta charset='UTF-8'>
        <title>Exam Stopped - ChronosExam</title>
        <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
        <link rel='stylesheet' href='assets/css/chronos-theme.css'>
    </head>
    <body class='d-flex align-items-center justify-content-center min-vh-100 p-4'>
        <div class='card card-modern p-5 text-center shadow-lg border-danger' style='max-width:550px;'>
            <div class='text-danger mb-3 display-1'><i class='bi bi-octagon-fill'></i></div>
            <h3 class='fw-bold text-danger mb-2'>Examination Force-Stopped</h3>
            <p class='text-muted mb-4 fs-6'>This assessment session has been immediately halted by the Administrator. All current answers have been preserved.</p>
            <a href='student_dashboard.php' class='btn btn-emerald btn-lg fw-bold px-4'>Back to Student Dashboard</a>
        </div>
    </body>
    </html>
    ";
    exit;
}

// Block students from re-entering an exam they have already submitted
if (!$is_preview) {
    $doneStmt = $pdo->prepare("SELECT result_id FROM student_results WHERE exam_id = :exam_id AND student_id = :student_id LIMIT 1");
    $doneStmt->execute([':exam_id' => $exam_id, ':student_id' => $student_id]);
    if ($doneStmt->fetchColumn()) {
        header("Location: student_results.php");
        exit;
    }
}

// Register active proctor session for real students
if (!$is_preview) {
    $checkSessionStmt = $pdo->prepare("SELECT * FROM active_exam_sessions WHERE student_id = :student_id AND exam_id = :exam_id");
    $checkSessionStmt->execute([':student_id' => $student_id, ':exam_id' => $exam_id]);
    if ($checkSessionStmt->rowCount() === 0) {
        $insSess = $pdo->prepare("INSERT INTO active_exam_sessions (exam_id, student_id, status) VALUES (:exam_id, :student_id, 'In-Progress')");
        $insSess->execute([':exam_id' => $exam_id, ':student_id' => $student_id]);
    }
}

// Fetch questions for this exam
if (!isset($_SESSION['exam_questions'][$exam_id])) {
    $exam_mode = intval($exam['exam_mode'] ?? 1);
    
    if (!$is_preview) {
        $attemptStmt = $pdo->prepare("SELECT * FROM student_attempts WHERE exam_id = :exam_id AND student_id = :student_id");
        $attemptStmt->execute([':exam_id' => $exam_id, ':student_id' => $student_id]);
        $attempt = $attemptStmt->fetch();

        if (!$attempt) {
            try { $pdo->query("SELECT GET_LOCK('chronos_fmt_" . intval($exam_id) . "', 5)")->fetchColumn(); } catch (PDOException $lockEx) {}
            $assigned_format_id = null;
            if ($exam_mode === 3) {
                // Check if admin manually auto-allocated a format
                try {
                    $chkAlloc = $pdo->prepare("SELECT format_id FROM exam_allocations WHERE exam_id = :eid AND student_id = :sid");
                    $chkAlloc->execute([':eid' => $exam_id, ':sid' => $student_id]);
                    $alloc = $chkAlloc->fetch();
                    if ($alloc) {
                        $assigned_format_id = $alloc['format_id'];
                    }
                } catch (PDOException $e) {}

                if (!$assigned_format_id) {
                    $distType = $exam['format_distribution_type'] ?? 'manual';
                    if ($distType === 'round_robin') {
                        // Auto-distribute evenly across formats based on attempt count
                        $fStmt = $pdo->prepare("
                            SELECT ef.format_id 
                            FROM exam_formats ef 
                            LEFT JOIN student_attempts sa ON ef.format_id = sa.assigned_format_id AND sa.exam_id = :eid1
                            WHERE ef.exam_id = :eid2
                            GROUP BY ef.format_id 
                            ORDER BY COUNT(sa.attempt_id) ASC, ef.format_id ASC 
                            LIMIT 1
                        ");
                        $fStmt->execute([':eid1' => $exam_id, ':eid2' => $exam_id]);
                        $format = $fStmt->fetch();
                        if ($format) {
                            $assigned_format_id = $format['format_id'];
                        }
                    } else {
                        // Fallback to random distribution
                        $fStmt = $pdo->prepare("SELECT format_id FROM exam_formats WHERE exam_id = :exam_id ORDER BY RAND() LIMIT 1");
                        $fStmt->execute([':exam_id' => $exam_id]);
                        $format = $fStmt->fetch();
                        if ($format) {
                            $assigned_format_id = $format['format_id'];
                        }
                    }
                }
            }
            $insAtt = $pdo->prepare("INSERT INTO student_attempts (exam_id, student_id, assigned_format_id) VALUES (:exam_id, :student_id, :format_id)");
            try {
                $insAtt->execute([':exam_id' => $exam_id, ':student_id' => $student_id, ':format_id' => $assigned_format_id]);
            } catch (PDOException $dupEx) {
                // Two tabs/requests raced to create the same attempt (unique key exam_id + student_id)
                try { $pdo->query("SELECT RELEASE_LOCK('chronos_fmt_" . intval($exam_id) . "')")->fetchColumn(); } catch (PDOException $lockEx) {}
                if ($dupEx->getCode() !== '23000') { throw $dupEx; }
                usleep(500000);
                header("Location: take_exam.php?exam_id=" . $exam_id);
                exit;
            }
            $attempt_id = $pdo->lastInsertId();
            try { $pdo->query("SELECT RELEASE_LOCK('chronos_fmt_" . intval($exam_id) . "')")->fetchColumn(); } catch (PDOException $lockEx) {}

            // Teacher's order: sections first, then question order. Random modes shuffle INSIDE each section only.
            $shuffle_q = in_array($exam_mode, [2, 3], true);
            $qlist = chronos_te_fetch_questions($pdo, $exam_id, $shuffle_q, ($exam_mode === 3 && $assigned_format_id) ? $assigned_format_id : null);
            if (empty($qlist) && $exam_mode === 3) {
                // assigned set has no questions: fall back to all questions (otherwise the failsafe below loops forever)
                $qlist = chronos_te_fetch_questions($pdo, $exam_id, true, null);
            }

            if (!empty($qlist)) {
                $insertAQ = "INSERT INTO attempt_questions (attempt_id, exam_id, student_id, question_id, display_order, options_map) VALUES ";
                $vals = [];
                $params = [];
                foreach ($qlist as $index => $q) {
                    $display_order = $index + 1;
                    $options_map = null;
                    if ($exam_mode === 3 && in_array(chronos_qtype_key($q['question_type'] ?? 'mcq'), ['mcq', 'pseudocode', 'image'], true)) {
                        $opts = ['A', 'B', 'C', 'D'];
                        shuffle($opts);
                        $map = ['A' => $opts[0], 'B' => $opts[1], 'C' => $opts[2], 'D' => $opts[3]];
                        $options_map = json_encode($map);
                    }
                    $vals[] = "(?, ?, ?, ?, ?, ?)";
                    array_push($params, $attempt_id, $exam_id, $student_id, $q['question_id'], $display_order, $options_map);
                }
                $insAQStmt = $pdo->prepare($insertAQ . implode(',', $vals));
                $insAQStmt->execute($params);
            }
            $attempt = ['attempt_id' => $attempt_id, 'assigned_format_id' => $assigned_format_id];
        }

        $aqStmt = $pdo->prepare("SELECT aq.*, q.question_text, q.option_a, q.option_b, q.option_c, q.option_d, q.correct_option, q.marks,
                                        q.question_type, q.question_data, q.image_path, q.section_id, q.difficulty,
                                        es.title AS section_title, es.instructions AS section_instructions
                                 FROM attempt_questions aq
                                 JOIN questions q ON aq.question_id = q.question_id
                                 LEFT JOIN exam_sections es ON es.section_id = q.section_id
                                 WHERE aq.attempt_id = :attempt_id
                                 ORDER BY aq.display_order ASC");
        $aqStmt->execute([':attempt_id' => $attempt['attempt_id']]);
        $_SESSION['exam_questions'][$exam_id] = $aqStmt->fetchAll();
        
        // Failsafe: If attempt exists but no mapped questions are found, the attempt_questions mapping failed.
        // If the exam actually has questions, delete this corrupted attempt and reload to rebuild.
        if (count($_SESSION['exam_questions'][$exam_id]) === 0) {
            $checkQ = $pdo->prepare("SELECT COUNT(*) FROM questions WHERE exam_id = :exam_id");
            $checkQ->execute([':exam_id' => $exam_id]);
            if ($checkQ->fetchColumn() > 0) {
                $pdo->prepare("DELETE FROM student_attempts WHERE attempt_id = :attempt_id")->execute([':attempt_id' => $attempt['attempt_id']]);
                unset($_SESSION['exam_questions'][$exam_id]);
                unset($_SESSION['exam_attempt'][$exam_id]);
                header("Location: take_exam.php?exam_id=" . $exam_id);
                exit;
            }
        }

        $_SESSION['exam_attempt'][$exam_id] = $attempt;
    } else {
        // Preview mode logic
        $_SESSION['exam_questions'][$exam_id] = chronos_te_fetch_questions($pdo, $exam_id, intval($exam['exam_mode'] ?? 1) === 2, null);
        $_SESSION['exam_attempt'][$exam_id] = null;
    }
}

$questions = $_SESSION['exam_questions'][$exam_id];
$attempt_info = $_SESSION['exam_attempt'][$exam_id] ?? null;

$format_name = "";
$exam_mode = intval($exam['exam_mode'] ?? 1);
if ($exam_mode === 3) {
    $assigned_fid = $attempt_info['assigned_format_id'] ?? null;
    if (empty($assigned_fid) && !$is_preview) {
        try {
            $chkAttFid = $pdo->prepare("SELECT assigned_format_id FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
            $chkAttFid->execute([':eid' => $exam_id, ':sid' => $student_id]);
            $assigned_fid = $chkAttFid->fetchColumn();
        } catch (PDOException $e) {}
    }
    if (empty($assigned_fid) && !$is_preview) {
        try {
            $chkAllocFid = $pdo->prepare("SELECT format_id FROM exam_allocations WHERE exam_id = :eid AND student_id = :sid LIMIT 1");
            $chkAllocFid->execute([':eid' => $exam_id, ':sid' => $student_id]);
            $assigned_fid = $chkAllocFid->fetchColumn();
        } catch (PDOException $e) {}
    }
    if (!empty($assigned_fid)) {
        try {
            $fNameStmt = $pdo->prepare("SELECT format_name FROM exam_formats WHERE format_id = :fid LIMIT 1");
            $fNameStmt->execute([':fid' => $assigned_fid]);
            $formatRow = $fNameStmt->fetch();
            if ($formatRow && !empty($formatRow['format_name'])) {
                $format_name = $formatRow['format_name'];
            }
        } catch (PDOException $e) {}
    }
    if (empty($format_name)) {
        try {
            $fFirst = $pdo->prepare("SELECT format_name FROM exam_formats WHERE exam_id = :eid ORDER BY format_id ASC LIMIT 1");
            $fFirst->execute([':eid' => $exam_id]);
            $firstRow = $fFirst->fetch();
            if ($firstRow && !empty($firstRow['format_name'])) {
                $format_name = $firstRow['format_name'];
            } else {
                $format_name = "Set A";
            }
        } catch (PDOException $e) {
            $format_name = "Set A";
        }
    }
}
$format_display_title = $format_name;
if (!empty($format_name) && preg_match('/^[A-Za-z0-9]$/', trim($format_name))) {
    $format_display_title = "Set " . strtoupper(trim($format_name));
}
$total_questions = count($questions);

if ($total_questions === 0) {
    $backLink = $is_preview ? 'my_exams.php' : 'student_dashboard.php';
    echo "<div class='container py-5 text-center'><h3>No questions found for this exam.</h3><a href='{$backLink}' class='btn btn-primary mt-3'>Back to Dashboard</a></div>";
    exit;
}

// Time per question calculation
$total_exam_seconds = intval($exam['duration']) * 60;
$seconds_per_question = max(15, floor($total_exam_seconds / $total_questions));

// Palette state of one question. "Marked for review" is a separate flag, so answering a marked question
// (or un-marking it) never loses the answered state, and an "answered" tile always has a real answer behind it.
if (!function_exists('chronos_pal_state')) {
    function chronos_pal_state($st) {
        $status = $st['status'] ?? 'unanswered';
        if ($status === 'expired') return 'expired';
        if (!empty($st['review'])) return 'review';
        if ($status === 'answered' && ($st['answer'] ?? '') === '') return 'visited';
        return $status === 'review' ? 'visited' : $status;
    }
}

if (!isset($_SESSION['exam_states'][$exam_id])) {
    $_SESSION['exam_states'][$exam_id] = [];
    $_SESSION['answers'][$exam_id] = [];
    foreach ($questions as $q) {
        $qt0 = chronos_qtype_key($q['question_type'] ?? 'mcq');
        if (chronos_qtype_is_letter($qt0)) {
            $existingAns = $q['answered_option'] ?? '';
        } else {
            $existingAns = chronos_has_answer($qt0, $q['answered_option'] ?? null, $q['answer_data'] ?? null) ? (string)$q['answer_data'] : '';
        }
        $existingStatus = !empty($existingAns) ? 'answered' : 'unanswered';
        $_SESSION['exam_states'][$exam_id][$q['question_id']] = ['status' => $existingStatus, 'answer' => $existingAns, 'review' => false];
        if (!empty($existingAns)) {
            $_SESSION['answers'][$exam_id][$q['question_id']] = $existingAns;
        }
    }
}

$server_time_left = intval($exam['duration']) * 60;
if (!$is_preview) {
    try {
        $attTimeStmt = $pdo->prepare("SELECT started_at FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
        $attTimeStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
        $attStartedAt = $attTimeStmt->fetchColumn();
        if ($attStartedAt) {
            $elapsed = max(0, time() - strtotime($attStartedAt));
            $server_time_left = max(0, (intval($exam['duration']) * 60) - $elapsed);
        }
    } catch (PDOException $e) {}
}

if (!isset($_SESSION['dynamic_total_time']) || !is_array($_SESSION['dynamic_total_time'])) {
    $_SESSION['dynamic_total_time'] = [];
}
if (!isset($_SESSION['dynamic_total_time'][$exam_id])) {
    $_SESSION['dynamic_total_time'][$exam_id] = $server_time_left;
} else {
    if (!$is_preview) {
        $_SESSION['dynamic_total_time'][$exam_id] = min(intval($_SESSION['dynamic_total_time'][$exam_id]), $server_time_left);
    }
}

// ==========================================================================
// EXAM TIMER ENGINE (6 timer modes) - server is the single source of truth
//   1 Individual only | 2 Individual + carry-forward cap | 3 Strict global + individual
//   4 Extendable global + individual | 5 Global only | 6 Difficulty-based individual
// ==========================================================================
$timer_policy = intval($exam['timer_policy'] ?? 0);
$legacy_timer = false;
if ($timer_policy < 1 || $timer_policy > 6) {
    // Exams created before the timer modes existed keep their old behaviour:
    // old "global" = Mode 5, old "individual" (per-question time-bank + global countdown) = Mode 3
    $legacy_timer = true;
    $timer_policy = (strtolower($exam['timer_mode'] ?? 'global') === 'individual') ? 3 : 5;
}
$tcfg = [
    'q_time' => $legacy_timer ? intval($seconds_per_question) : max(10, intval($exam['q_time_seconds'] ?? 60)),
    'cap'    => $legacy_timer ? intval(floor($seconds_per_question / 2)) : max(0, intval($exam['carry_cap_seconds'] ?? 30)),
    'easy'   => max(10, intval($exam['diff_easy_seconds'] ?? 30)),
    'medium' => max(10, intval($exam['diff_medium_seconds'] ?? 60)),
    'hard'   => max(10, intval($exam['diff_hard_seconds'] ?? 90))
];
$tp_has_global = in_array($timer_policy, [3, 4, 5], true);
$tp_has_q      = in_array($timer_policy, [1, 2, 3, 4, 6], true);
$tp_carry      = in_array($timer_policy, [2, 3, 4], true);
$tp_extend     = ($timer_policy === 4);

// Difficulty of each question (Mode 6) - looked up by question id so it works with Sequential, Random and Set modes
$tp_diff_map = [];
if ($timer_policy === 6) {
    try {
        $dStmt = $pdo->prepare("SELECT question_id, difficulty FROM questions WHERE exam_id = :eid");
        $dStmt->execute([':eid' => $exam_id]);
        foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
            $tp_diff_map[intval($dRow['question_id'])] = $dRow['difficulty'];
        }
    } catch (PDOException $e) {}
}

function chronos_tp_q_base($policy, $cfg, $difficulty) {
    if ($policy === 6) {
        $d = strtolower(trim((string)$difficulty));
        if ($d === 'easy') return $cfg['easy'];
        if ($d === 'hard') return $cfg['hard'];
        return $cfg['medium'];
    }
    return $cfg['q_time'];
}

$tp_qids = [];
$tp_q_base_list = [];
foreach ($questions as $tpq) {
    $tpid = intval($tpq['question_id']);
    $tp_qids[] = $tpid;
    $tp_q_base_list[] = chronos_tp_q_base($timer_policy, $tcfg, $tp_diff_map[$tpid] ?? ($tpq['difficulty'] ?? 'Medium'));
}

$tp_ctx = [
    'policy'       => $timer_policy,
    'cfg'          => $tcfg,
    'has_q'        => $tp_has_q,
    'has_global'   => $tp_has_global,
    'carry'        => $tp_carry,
    'extend'       => $tp_extend,
    'cap'          => $tcfg['cap'],
    'total'        => $total_questions,
    'qids'         => $tp_qids,
    'base'         => $tp_q_base_list,
    'global_total' => intval($exam['duration']) * 60
];

// ---- storage: MySQL for students, session for teacher/admin preview ----
if (empty($_SESSION['tp_table_ok'])) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS exam_timer_state (
            state_id INT AUTO_INCREMENT PRIMARY KEY,
            exam_id INT NOT NULL,
            student_id INT NOT NULL,
            attempt_id INT NOT NULL DEFAULT 0,
            policy TINYINT NOT NULL DEFAULT 5,
            begun TINYINT NOT NULL DEFAULT 0,
            started_at BIGINT NOT NULL DEFAULT 0,
            global_deadline BIGINT NOT NULL DEFAULT 0,
            extension_seconds INT NOT NULL DEFAULT 0,
            q_index INT NOT NULL DEFAULT 0,
            q_started_at BIGINT NOT NULL DEFAULT 0,
            q_allowed INT NOT NULL DEFAULT 0,
            q_carry_in INT NOT NULL DEFAULT 0,
            prev_qid INT NOT NULL DEFAULT 0,
            prev_ended_at BIGINT NOT NULL DEFAULT 0,
            q_log MEDIUMTEXT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_timer_exam_student (exam_id, student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $_SESSION['tp_table_ok'] = true;
    } catch (PDOException $e) {}
}

function chronos_tp_default_state($ctx) {
    return [
        'begun' => 0, 'started_at' => 0, 'global_deadline' => 0, 'extension' => 0,
        'q_index' => 0, 'q_started_at' => 0, 'q_allowed' => intval($ctx['base'][0] ?? 0),
        'q_carry_in' => 0, 'prev_qid' => 0, 'prev_ended_at' => 0, 'q_log' => []
    ];
}

function chronos_tp_load($pdo, $exam_id, $student_id, $attempt_id, $preview, $lock = false) {
    if ($preview) {
        return $_SESSION['tp_preview'][$exam_id] ?? null;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM exam_timer_state WHERE exam_id = :e AND student_id = :s" . ($lock ? " FOR UPDATE" : ""));
        $stmt->execute([':e' => $exam_id, ':s' => $student_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return null;
    }
    if (!$row) return null;
    if (intval($row['attempt_id']) !== intval($attempt_id)) {
        // The attempt was reset (e.g. telemetry reset): old timer state no longer applies
        try { $pdo->prepare("DELETE FROM exam_timer_state WHERE state_id = :id")->execute([':id' => $row['state_id']]); } catch (PDOException $e) {}
        return null;
    }
    $log = json_decode($row['q_log'] ?? '', true);
    return [
        'begun' => intval($row['begun']), 'started_at' => intval($row['started_at']),
        'global_deadline' => intval($row['global_deadline']), 'extension' => intval($row['extension_seconds']),
        'q_index' => intval($row['q_index']), 'q_started_at' => intval($row['q_started_at']),
        'q_allowed' => intval($row['q_allowed']), 'q_carry_in' => intval($row['q_carry_in']),
        'prev_qid' => intval($row['prev_qid']), 'prev_ended_at' => intval($row['prev_ended_at']),
        'q_log' => is_array($log) ? $log : []
    ];
}

function chronos_tp_store($pdo, $exam_id, $student_id, $attempt_id, $preview, $policy, $st) {
    if ($preview) {
        $_SESSION['tp_preview'][$exam_id] = $st;
        return;
    }
    try {
        $stmt = $pdo->prepare("INSERT INTO exam_timer_state
            (exam_id, student_id, attempt_id, policy, begun, started_at, global_deadline, extension_seconds, q_index, q_started_at, q_allowed, q_carry_in, prev_qid, prev_ended_at, q_log)
            VALUES (:e, :s, :a, :p, :b, :sa, :gd, :ex, :qi, :qs, :qa, :qc, :pq, :pe, :ql)
            ON DUPLICATE KEY UPDATE attempt_id = VALUES(attempt_id), policy = VALUES(policy), begun = VALUES(begun), started_at = VALUES(started_at),
                global_deadline = VALUES(global_deadline), extension_seconds = VALUES(extension_seconds), q_index = VALUES(q_index),
                q_started_at = VALUES(q_started_at), q_allowed = VALUES(q_allowed), q_carry_in = VALUES(q_carry_in),
                prev_qid = VALUES(prev_qid), prev_ended_at = VALUES(prev_ended_at), q_log = VALUES(q_log)");
        $stmt->execute([
            ':e' => $exam_id, ':s' => $student_id, ':a' => intval($attempt_id), ':p' => $policy,
            ':b' => intval($st['begun']), ':sa' => intval($st['started_at']), ':gd' => intval($st['global_deadline']),
            ':ex' => intval($st['extension']), ':qi' => intval($st['q_index']), ':qs' => intval($st['q_started_at']),
            ':qa' => intval($st['q_allowed']), ':qc' => intval($st['q_carry_in']), ':pq' => intval($st['prev_qid']),
            ':pe' => intval($st['prev_ended_at']), ':ql' => json_encode($st['q_log'])
        ]);
    } catch (PDOException $e) {
        error_log('exam_timer_state store failed: ' . $e->getMessage());
    }
}

// Starts the clocks (called when the student actually starts the exam, after the instructions screen)
function chronos_tp_begin(&$st, $ctx, $now, $global_start = null) {
    if ($st['begun']) return;
    $start = ($global_start !== null) ? intval($global_start) : $now;
    $st['begun'] = 1;
    $st['started_at'] = $start;
    $st['q_started_at'] = $now;
    $st['global_deadline'] = $ctx['has_global'] ? ($start + $ctx['global_total']) : 0;
}

// Moves from the current question to $to. $now is the moment the student left (or the moment the question expired).
function chronos_tp_advance(&$st, $to, $reason, $answered, $ctx, $now) {
    $cur = $st['q_index'];
    if ($to > $ctx['total'] - 1) $to = $ctx['total'] - 1;
    if ($to <= $cur) return;

    $qdl = ($st['q_allowed'] > 0) ? ($st['q_started_at'] + $st['q_allowed']) : 0;
    $remaining = 0;
    if ($reason !== 'timeout' && $qdl > 0) {
        $remaining = max(0, $qdl - $now);
        if ($ctx['has_global'] && $st['global_deadline'] > 0) {
            $remaining = min($remaining, max(0, $st['global_deadline'] - $now));
        }
    }
    // Only time left on an ANSWERED question is "unused time"
    $unused = $answered ? $remaining : 0;
    $carry_out = $ctx['carry'] ? min($unused, $ctx['cap']) : 0;

    $earned = 0;
    if ($ctx['extend'] && $unused > 0) {
        // Seconds that came from the previous bonus were already added to the deadline once - only the fresh part extends it
        $earned = min(max(0, $unused - $st['q_carry_in']), $ctx['cap']);
        if ($earned > 0) {
            $st['extension'] += $earned;
            if ($st['global_deadline'] > 0) $st['global_deadline'] += $earned;
        }
    }

    $curQid = intval($ctx['qids'][$cur] ?? 0);
    $st['q_log'][(string)$curQid] = [
        'allowed' => $st['q_allowed'],
        'spent'   => ($reason === 'timeout') ? $st['q_allowed'] : max(0, min($st['q_allowed'], $now - $st['q_started_at'])),
        'carry_in' => $st['q_carry_in'],
        'carry_out' => $carry_out,
        'extended_by' => $earned,
        'reason' => $reason
    ];

    $st['prev_qid'] = $curQid;
    $st['prev_ended_at'] = $now;
    $st['q_index'] = $to;
    $st['q_started_at'] = $now;
    $st['q_allowed'] = intval($ctx['base'][$to] ?? 0) + $carry_out;
    $st['q_carry_in'] = $carry_out;
}

// Applies everything that happened while the student was offline: expired questions are skipped,
// an expired global deadline ends the exam. Returns 'finished' when the exam is over.
function chronos_tp_catchup(&$st, $ctx, $now) {
    if (!$st['begun']) return 'ok';
    if ($ctx['has_global'] && $st['global_deadline'] > 0 && $now >= $st['global_deadline']) return 'finished';
    if (!$ctx['has_q']) return 'ok';
    $guard = 0;
    while ($st['q_allowed'] > 0 && $guard++ < 2000) {
        $qdl = $st['q_started_at'] + $st['q_allowed'];
        if ($now < $qdl) break;
        if ($ctx['has_global'] && $st['global_deadline'] > 0 && $qdl >= $st['global_deadline']) return 'finished';
        if ($st['q_index'] >= $ctx['total'] - 1) return 'finished';
        chronos_tp_advance($st, $st['q_index'] + 1, 'timeout', false, $ctx, $qdl);
    }
    return 'ok';
}

function chronos_tp_snapshot($st, $ctx, $now) {
    $g = null; $q = null;
    if ($ctx['has_global']) {
        $g = $st['begun'] ? max(0, $st['global_deadline'] - $now) : $ctx['global_total'];
    }
    if ($ctx['has_q']) {
        $q = $st['begun'] ? max(0, $st['q_started_at'] + $st['q_allowed'] - $now) : $st['q_allowed'];
        if ($g !== null && $st['begun']) $q = min($q, $g);
    }
    return [
        'begun' => (bool)$st['begun'], 'q_index' => $st['q_index'], 'q_allowed' => $st['q_allowed'],
        'q_remaining' => $q, 'global_remaining' => $g, 'carry_in' => $st['q_carry_in'],
        'extension' => $st['extension'], 'server_now' => $now
    ];
}

// May an answer for $q_id still be saved right now?
function chronos_tp_answer_allowed($st, $ctx, $q_id, $now) {
    if (!$st['begun']) return true;
    if ($ctx['has_global'] && $st['global_deadline'] > 0 && $now > $st['global_deadline'] + 5) {
        return false;
    }
    if ($ctx['has_q']) {
        $curQid = intval($ctx['qids'][$st['q_index']] ?? 0);
        $qdl = $st['q_started_at'] + $st['q_allowed'];
        if ($q_id === $curQid && $now <= $qdl + 2) return true;                              // active question (2s network grace)
        if ($q_id === intval($st['prev_qid']) && ($now - $st['prev_ended_at']) <= 3) return true; // answer clicked just as time ran out
        return false;
    }
    return true;
}

// Marks palette states of questions the student left without answering
function chronos_tp_mark_expired($exam_id, $ctx, $from_index, $to_index_exclusive) {
    for ($i = $from_index; $i < $to_index_exclusive; $i++) {
        $qid = intval($ctx['qids'][$i] ?? 0);
        if ($qid > 0 && isset($_SESSION['exam_states'][$exam_id][$qid])
            && ($_SESSION['exam_states'][$exam_id][$qid]['status'] ?? '') !== 'answered') {
            $_SESSION['exam_states'][$exam_id][$qid]['status'] = 'expired';
            if (!empty($GLOBALS['tp_attempt_id']) && !empty($GLOBALS['pdo']) && empty($GLOBALS['is_preview'])) {
                chronos_mark_timed_out($GLOBALS['pdo'], $GLOBALS['tp_attempt_id'], $qid);
            }
        }
    }
}

$tp_attempt_id = intval($attempt_info['attempt_id'] ?? 0);
$tp_now = time();
$tp_state = chronos_tp_load($pdo, $exam_id, $student_id, $tp_attempt_id, $is_preview);
$tp_dirty = false;
if ($tp_state === null) {
    $tp_state = chronos_tp_default_state($tp_ctx);
    $tp_dirty = true;
}
// Instructions were already confirmed earlier (page reload / exam started before this update): clocks must be running
if (!$tp_state['begun'] && isset($_SESSION['instructions_viewed'][$exam_id]) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $global_start = null;
    if (!$is_preview && !empty($attStartedAt ?? null)) { $global_start = strtotime($attStartedAt); }
    chronos_tp_begin($tp_state, $tp_ctx, $tp_now, $global_start);
    $tp_dirty = true;
}
$tp_prev_index = $tp_state['q_index'];
$tp_result = chronos_tp_catchup($tp_state, $tp_ctx, $tp_now);
if ($tp_state['q_index'] !== $tp_prev_index) {
    chronos_tp_mark_expired($exam_id, $tp_ctx, $tp_prev_index, $tp_state['q_index']);
    $tp_dirty = true;
}
if ($tp_result === 'finished' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($is_preview) {
        // Preview: just start the preview over
        unset($_SESSION['tp_preview'][$exam_id]);
        $tp_state = chronos_tp_default_state($tp_ctx);
        $tp_result = 'ok';
        $tp_dirty = false;
    } else {
        chronos_tp_store($pdo, $exam_id, $student_id, $tp_attempt_id, false, $timer_policy, $tp_state);
        header("Location: submit_exam.php?exam_id=" . $exam_id);
        exit;
    }
}
if ($tp_dirty) {
    chronos_tp_store($pdo, $exam_id, $student_id, $tp_attempt_id, $is_preview, $timer_policy, $tp_state);
}
$tp_snap = chronos_tp_snapshot($tp_state, $tp_ctx, $tp_now);

// Keep the values older code paths (and submit_exam.php) read in sync with the engine
if ($tp_has_global && $tp_state['begun']) {
    $server_time_left = intval($tp_snap['global_remaining']);
    $_SESSION['dynamic_total_time'][$exam_id] = $server_time_left;
}

function chronos_tp_fmt($s) {
    $s = intval($s);
    return ($s >= 120 && $s % 60 === 0) ? (($s / 60) . ' min') : ($s . 's');
}

$current_index = intval($_GET['q'] ?? 0);
if ($current_index < 0) $current_index = 0;
if ($current_index >= $total_questions) $current_index = $total_questions - 1;
// Timed-question modes are forward-only: after a reload the student resumes on the question the server says is active
if ($tp_has_q && $tp_state['begun']) {
    $current_index = min($total_questions - 1, max(0, intval($tp_state['q_index'])));
}

$current_q = $questions[$current_index];
$current_q_id = $current_q['question_id'];

if ($_SESSION['exam_states'][$exam_id][$current_q_id]['status'] === 'unanswered') {
    $_SESSION['exam_states'][$exam_id][$current_q_id]['status'] = 'visited';
}

// AJAX Timer Engine: begin / advance / sync (server keeps the authoritative clocks)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_timer'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $tp_act = $_POST['timer_action'] ?? 'sync';
    $tp_t = time();
    $tp_in_tx = false;
    if (!$is_preview && ($tp_act === 'begin' || $tp_act === 'advance')) {
        try { $pdo->beginTransaction(); $tp_in_tx = true; } catch (PDOException $e) {}
        $tp_locked = chronos_tp_load($pdo, $exam_id, $student_id, $tp_attempt_id, false, true);
        if ($tp_locked !== null) { $tp_state = $tp_locked; }
    }
    $tp_changed = false;
    if ($tp_act === 'begin') {
        if (!$tp_state['begun']) { chronos_tp_begin($tp_state, $tp_ctx, $tp_t); $tp_changed = true; }
    } elseif ($tp_act === 'advance' && $tp_has_q && $tp_state['begun']) {
        $tp_to = intval($_POST['to_index'] ?? 0);
        $tp_reason = (($_POST['reason'] ?? '') === 'timeout') ? 'timeout' : 'next';
        if ($tp_to > $tp_state['q_index']) {
            $tp_cur_qid = intval($tp_qids[$tp_state['q_index']] ?? 0);
            $tp_answered = !empty($_SESSION['answers'][$exam_id][$tp_cur_qid]);
            $tp_from = $tp_state['q_index'];
            chronos_tp_advance($tp_state, $tp_to, $tp_reason, $tp_answered, $tp_ctx, $tp_t);
            chronos_tp_mark_expired($exam_id, $tp_ctx, $tp_from, $tp_state['q_index']);
            $tp_changed = true;
        }
    }
    $tp_pre_idx = $tp_state['q_index'];
    $tp_res = chronos_tp_catchup($tp_state, $tp_ctx, $tp_t);
    if ($tp_state['q_index'] !== $tp_pre_idx) {
        chronos_tp_mark_expired($exam_id, $tp_ctx, $tp_pre_idx, $tp_state['q_index']);
        $tp_changed = true;
    }
    if ($tp_changed) {
        chronos_tp_store($pdo, $exam_id, $student_id, $tp_attempt_id, $is_preview, $timer_policy, $tp_state);
    }
    if ($tp_in_tx) { try { $pdo->commit(); } catch (PDOException $e) {} }
    $tp_out = chronos_tp_snapshot($tp_state, $tp_ctx, $tp_t);
    $tp_out['status'] = 'ok';
    $tp_out['finished'] = ($tp_res === 'finished');
    if ($tp_has_global && $tp_state['begun']) { $_SESSION['dynamic_total_time'][$exam_id] = intval($tp_out['global_remaining']); }
    $_SESSION['banked_time'][$exam_id] = intval($tp_state['q_carry_in']);
    session_write_close();
    echo json_encode($tp_out);
    exit;
}

// AJAX Answer Auto-Saving with Immediate MySQL Persistence
// Single-letter types (MCQ, True/False, Pseudocode, Image) send selected_option; every other type sends answer_json.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $q_id = intval($_POST['question_id'] ?? 0);
    // Timer enforcement: no answers after the question's (or the whole exam's) time has run out
    if (!$is_preview && $tp_state['begun'] && !chronos_tp_answer_allowed($tp_state, $tp_ctx, $q_id, time())) {
        session_write_close();
        echo json_encode(['status' => 'expired', 'question_id' => $q_id]);
        exit;
    }
    $q_row = null;
    foreach ($questions as $__qq) {
        if (intval($__qq['question_id']) === $q_id) { $q_row = $__qq; break; }
    }
    $q_type = $q_row ? chronos_qtype_key($q_row['question_type'] ?? 'mcq') : 'mcq';
    $save_ok = false; $cleared = false; $stored_option = null; $stored_json = null;
    if ($q_row && isset($_SESSION['exam_states'][$exam_id][$q_id])) {
        if (chronos_qtype_is_letter($q_type)) {
            $selected_option = strtoupper(trim($_POST['selected_option'] ?? ''));
            if (in_array($selected_option, ['A', 'B', 'C', 'D'], true)) {
                $save_ok = true; $stored_option = $selected_option;
            }
        } elseif (isset($_POST['answer_json'])) {
            $clean = chronos_te_clean_answer($q_type, $q_row, json_decode((string)$_POST['answer_json'], true));
            if ($clean === null) {
                $save_ok = true; $cleared = true;          // empty answer = the student removed it
            } elseif ($clean !== false) {
                $save_ok = true; $stored_option = 'ANS'; $stored_json = json_encode($clean, JSON_UNESCAPED_UNICODE);
            }
        }
    }
    if ($save_ok) {
        if ($cleared) {
            $prevSt = $_SESSION['exam_states'][$exam_id][$q_id]['status'] ?? 'visited';
            $_SESSION['exam_states'][$exam_id][$q_id]['answer'] = '';
            $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'visited';  // review flag is kept separately
            unset($_SESSION['answers'][$exam_id][$q_id]);
        } else {
            $state_answer = chronos_qtype_is_letter($q_type) ? $stored_option : $stored_json;
            $_SESSION['exam_states'][$exam_id][$q_id]['answer'] = $state_answer;
            $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'answered';
            $_SESSION['answers'][$exam_id][$q_id] = $state_answer;
        }
        if (isset($_POST['client_time_left'])) {
            $clTime = intval($_POST['client_time_left']);
            if (!$is_preview && isset($server_time_left)) {
                $clTime = min($clTime, $server_time_left);
            }
            $_SESSION['dynamic_total_time'][$exam_id] = max(0, $clTime);
        }

        // Immediate database persist to MySQL using prepared statements
        if (!empty($student_id) && $exam_id > 0 && !$is_preview) {
            try {
                $updAQ = $pdo->prepare("UPDATE attempt_questions SET answered_option = :opt, answer_data = :ad WHERE exam_id = :eid AND student_id = :sid AND question_id = :qid");
                $updAQ->execute([':opt' => $cleared ? null : $stored_option, ':ad' => $stored_json, ':eid' => $exam_id, ':sid' => $student_id, ':qid' => $q_id]);

                $ansCount = count($_SESSION['answers'][$exam_id] ?? []);
                $totQ = count($_SESSION['exam_questions'][$exam_id] ?? []);
                // Telemetry semantics: unanswered = everything not answered (timed-out included); remaining = still open
                $expCount = 0;
                foreach (($_SESSION['exam_questions'][$exam_id] ?? []) as $__q) {
                    if (($_SESSION['exam_states'][$exam_id][$__q['question_id']]['status'] ?? '') === 'expired') { $expCount++; }
                }
                $unansCount = max(0, $totQ - $ansCount);
                $remCount = max(0, $totQ - $ansCount - $expCount);

                $updLive = $pdo->prepare("UPDATE live_student_activity SET answered_count = :ac, unanswered_count = :uc, remaining_count = :rc, last_heartbeat = NOW() WHERE student_id = :sid AND exam_id = :eid");
                $updLive->execute([':ac' => $ansCount, ':uc' => $unansCount, ':rc' => $remCount, ':sid' => $student_id, ':eid' => $exam_id]);
            } catch (PDOException $e) {}
        }

        $newSt = chronos_pal_state($_SESSION['exam_states'][$exam_id][$q_id] ?? []);
        session_write_close();
        echo json_encode(['status' => 'success', 'question_id' => $q_id, 'option' => $stored_option, 'cleared' => $cleared, 'new_state' => $newSt]);
    } else {
        session_write_close();
        echo json_encode(['status' => 'ignored']);
    }
    exit;
}

// AJAX WebRTC Proctoring Snapshot Save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['proctor_snapshot'])) {
    header('Content-Type: application/json');
    $image_data = $_POST['image_data'] ?? '';
    if ($image_data && $exam_id > 0 && $student_id > 0) {
        $snpStmt = $pdo->prepare("INSERT INTO proctor_snapshots (exam_id, student_id, image_data) VALUES (:exam_id, :student_id, :image_data)");
        $snpStmt->execute([
            ':exam_id' => $exam_id,
            ':student_id' => $student_id,
            ':image_data' => $image_data
        ]);
        echo json_encode(['status' => 'success']);
    } else {
        echo json_encode(['status' => 'error']);
    }
    exit;
}

// AJAX State Update (Review / Clear / Mark Visited)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_update_state'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $q_id = intval($_POST['question_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    
    if (isset($_POST['client_time_left'])) {
        $clTime = intval($_POST['client_time_left']);
        if (!$is_preview && isset($server_time_left)) {
            $clTime = min($clTime, $server_time_left);
        }
        $_SESSION['dynamic_total_time'][$exam_id] = max(0, $clTime);
    }

    if ($q_id > 0) {
        if ($action === 'clear_response') {
            // Timer enforcement: an answer can only be removed while its question is still open
            if (!$is_preview && $tp_state['begun'] && !chronos_tp_answer_allowed($tp_state, $tp_ctx, $q_id, time())) {
                session_write_close();
                echo json_encode(['status' => 'expired', 'new_state' => ($_SESSION['exam_states'][$exam_id][$q_id]['status'] ?? 'visited')]);
                exit;
            }
            $prevClearSt = $_SESSION['exam_states'][$exam_id][$q_id]['status'] ?? 'visited';
            $_SESSION['exam_states'][$exam_id][$q_id]['answer'] = '';
            // A question marked for review stays yellow after its answer is reset
            $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'visited';  // review flag is kept separately
            unset($_SESSION['answers'][$exam_id][$q_id]);

            if (!empty($student_id) && $exam_id > 0 && !$is_preview) {
                try {
                    $updAQ = $pdo->prepare("UPDATE attempt_questions SET answered_option = NULL, answer_data = NULL WHERE exam_id = :eid AND student_id = :sid AND question_id = :qid");
                    $updAQ->execute([':eid' => $exam_id, ':sid' => $student_id, ':qid' => $q_id]);

                    $ansCount = count($_SESSION['answers'][$exam_id] ?? []);
                    $totQ = count($_SESSION['exam_questions'][$exam_id] ?? []);
                    // Telemetry semantics: unanswered = everything not answered (timed-out included); remaining = still open
                    $expCount = 0;
                    foreach (($_SESSION['exam_questions'][$exam_id] ?? []) as $__q) {
                        if (($_SESSION['exam_states'][$exam_id][$__q['question_id']]['status'] ?? '') === 'expired') { $expCount++; }
                    }
                    $unansCount = max(0, $totQ - $ansCount);
                    $remCount = max(0, $totQ - $ansCount - $expCount);

                    $updLive = $pdo->prepare("UPDATE live_student_activity SET answered_count = :ac, unanswered_count = :uc, remaining_count = :rc, last_heartbeat = NOW() WHERE student_id = :sid AND exam_id = :eid");
                    $updLive->execute([':ac' => $ansCount, ':uc' => $unansCount, ':rc' => $remCount, ':sid' => $student_id, ':eid' => $exam_id]);
                } catch (PDOException $e) {}
            }
        } elseif ($action === 'toggle_review' && !$tp_has_q) {
            // Flip only the review flag; the answered / visited state underneath stays as it is
            $_SESSION['exam_states'][$exam_id][$q_id]['review'] = empty($_SESSION['exam_states'][$exam_id][$q_id]['review']);
            if (($_SESSION['exam_states'][$exam_id][$q_id]['status'] ?? 'unanswered') === 'unanswered') {
                $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'visited';
            }
        } elseif ($action === 'visited') {
            $currSt = $_SESSION['exam_states'][$exam_id][$q_id]['status'] ?? 'unanswered';
            if ($currSt === 'unanswered') {
                $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'visited';
            }
        } elseif ($action === 'timeout') {
            $_SESSION['exam_states'][$exam_id][$q_id]['status'] = 'expired';
            if (!$is_preview) { chronos_mark_timed_out($pdo, intval($_SESSION['exam_attempt'][$exam_id]['attempt_id'] ?? 0), $q_id); }
        }
        $newSt = chronos_pal_state($_SESSION['exam_states'][$exam_id][$q_id] ?? []);
        session_write_close();
        echo json_encode(['status' => 'success', 'new_state' => $newSt]);
    } else {
        session_write_close();
        echo json_encode(['status' => 'error']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action']) && $_POST['ajax_action'] === 'mark_instructions_viewed') {
    $_SESSION['instructions_viewed'][$exam_id] = true;
    echo json_encode(['status' => 'success']);
    exit;
}

// Final Submit action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'finish') {
    if (isset($_POST['client_time_left'])) {
        $clTime = intval($_POST['client_time_left']);
        if (!$is_preview && isset($server_time_left)) {
            $clTime = min($clTime, $server_time_left);
        }
        $_SESSION['dynamic_total_time'][$exam_id] = max(0, $clTime);
    }
    header("Location: submit_exam.php?exam_id=" . $exam_id);
    exit;
}

// Summary stats calculation
$answered_count = 0;
$unanswered_count = 0;
$review_count = 0;
$expired_count = 0;

foreach ($questions as $q) {
    $__qs = $_SESSION['exam_states'][$exam_id][$q['question_id']] ?? [];
    $st = chronos_pal_state($__qs);
    if (!empty($__qs['review']) && $st !== 'expired') { $review_count++; }
    if ($st === 'answered' || ($st === 'review' && ($__qs['status'] ?? '') === 'answered')) {
        $answered_count++;
    } elseif ($st === 'review') {
        // marked for review, not answered: counted under "review" only
    } elseif ($st === 'expired') {
        $expired_count++;
    } else {
        $unanswered_count++;
    }
}
$completion_percentage = round(($answered_count / $total_questions) * 100);

// Fetch admin fullscreen lockdown setting
$lockdownEnabled = isFullscreenLockdownEnabled($pdo);
$is_individual_timer = $tp_has_q;   // forward-only, per-question timed flow

// ---- Question types: page-level data ----
$violation_detection_on = (!$is_preview && isViolationDetectionActiveForExam($pdo, $exam));
$calc_on = (intval($exam['calculator_enabled'] ?? 0) === 1);
$has_mixed = false; $has_numerical = false; $sec_stats = []; $cx_types = []; $answered_ids = [];
foreach ($questions as $__q) {
    $__t = chronos_qtype_key($__q['question_type'] ?? 'mcq');
    $cx_types[] = $__t;
    if ($__t !== 'mcq') $has_mixed = true;
    if ($__t === 'numerical') $has_numerical = true;
    $__sid = intval($__q['section_id'] ?? 0);
    if (!isset($sec_stats[$__sid])) $sec_stats[$__sid] = ['n' => 0, 'm' => 0.0];
    $sec_stats[$__sid]['n']++;
    $sec_stats[$__sid]['m'] += floatval($__q['marks'] ?? 0);
    if (!empty($_SESSION['exam_states'][$exam_id][$__q['question_id']]['answer'])) $answered_ids[intval($__q['question_id'])] = true;
}
$cx_seed = ($attempt_info['attempt_id'] ?? session_id());
function chronos_te_marks($m) { return rtrim(rtrim(number_format((float)$m, 2, '.', ''), '0'), '.'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($exam['title']); ?> - Secure Exam Portal</title>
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
        /* ==========================================================================
           RESPONSIVE FIT-TO-SCREEN EXAM WORKSPACE (100dvh SYSTEM)
           Optimized for 1366x768, 1536x864, 1920x1080 and 125%/150% scaling
           ========================================================================== */
        html, body {
            height: 100dvh;
            max-height: 100dvh;
            overflow: hidden !important;
            user-select: none;
            -webkit-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
            margin: 0;
            padding: 0;
        }

        #examContentWrap {
            height: 100dvh;
            max-height: 100dvh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            position: relative;
        }

        /* 1. COMPACT GLASS HEADER */
        .exam-glass-header {
            background: var(--card-bg);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--sidebar-border);
            z-index: 1020;
            padding: clamp(0.3rem, 0.6vh, 0.5rem) clamp(0.75rem, 1.5vw, 1.25rem);
            flex-shrink: 0;
        }

        .exam-glass-header .brand-title {
            font-size: clamp(1rem, 1.15vw, 1.15rem);
        }

        .header-timer-box {
            padding: 0.2rem 0.55rem;
            border-radius: 8px;
            background-color: var(--table-header);
            border: 1px solid var(--border-color);
            min-width: 80px;
            text-align: center;
        }

        .header-timer-box small {
            display: block;
            font-size: 0.62rem;
            text-transform: uppercase;
            font-weight: 700;
            line-height: 1.1;
            color: var(--text-muted);
        }

        .header-timer-box span {
            font-size: clamp(0.85rem, 0.95vw, 0.98rem);
            font-weight: 700;
        }

        /* 2. DUAL-PANE VIEWPORT WORKSPACE */
        .exam-main-workspace {
            flex: 1 1 0%;
            min-height: 0;
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(260px, 310px);
            gap: clamp(0.5rem, 0.9vw, 0.9rem);
            padding: clamp(0.35rem, 0.7vh, 0.65rem) clamp(0.6rem, 1.2vw, 1.1rem);
            overflow: hidden;
        }

        /* 3. QUESTION WORKSPACE CARD (LEFT) */
        .exam-question-card {
            display: flex;
            flex-direction: column;
            height: 100%;
            min-height: 0;
            padding: clamp(0.65rem, 1.2vh, 1rem) clamp(0.85rem, 1.5vw, 1.25rem);
            overflow: hidden;
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            box-shadow: var(--shadow-sm);
        }

        #questionForm {
            display: flex;
            flex-direction: column;
            height: 100%;
            min-height: 0;
            overflow: hidden;
        }

        .question-container {
            display: flex;
            flex-direction: column;
            height: 100%;
            min-height: 0;
            overflow: hidden;
        }

        /* Question Meta Header */
        .q-meta-bar {
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: clamp(0.3rem, 0.6vh, 0.5rem);
            padding-bottom: clamp(0.25rem, 0.5vh, 0.4rem);
            border-bottom: 1px solid var(--border-color);
        }

        /* Internal Scrollable Question & Options Panel */
        .q-scrollable-body {
            flex: 1 1 0%;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 6px;
            scrollbar-width: thin;
            scrollbar-color: var(--accent-emerald) var(--table-header);
        }

        .q-scrollable-body::-webkit-scrollbar {
            width: 6px;
        }
        .q-scrollable-body::-webkit-scrollbar-track {
            background: var(--table-header);
            border-radius: 4px;
        }
        .q-scrollable-body::-webkit-scrollbar-thumb {
            background: var(--accent-emerald);
            border-radius: 4px;
        }

        /* Question Text */
        .question-text {
            font-family: 'Inter', 'Plus Jakarta Sans', sans-serif;
            font-size: clamp(1.2rem, 1.35vw, 1.45rem); /* 20px - 23px */
            font-weight: 700;
            line-height: 1.35;
            margin-bottom: clamp(0.5rem, 1vh, 0.75rem);
            color: var(--text-main) !important;
        }

        /* Options Container & Cards */
        .options-container {
            display: flex;
            flex-direction: column;
            gap: clamp(0.35rem, 0.7vh, 0.55rem);
            margin-bottom: clamp(0.4rem, 0.8vh, 0.65rem);
        }

        .option-card {
            border: 2px solid var(--sidebar-border);
            background: var(--input-bg);
            border-radius: 10px;
            padding: clamp(0.5rem, 0.9vh, 0.7rem) clamp(0.75rem, 1.2vw, 1rem);
            min-height: 44px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            transition: all 0.15s ease;
            font-size: clamp(0.95rem, 1.05vw, 1.05rem); /* >= 15-16px */
            user-select: none;
        }

        .option-card:hover {
            border-color: var(--accent-emerald);
            background: rgba(16, 185, 129, 0.05);
            transform: translateY(-1px);
        }

        .option-card.selected {
            border-color: var(--accent-emerald) !important;
            background: rgba(16, 185, 129, 0.12) !important;
        }

        .option-badge {
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: var(--table-header);
            color: var(--text-main);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 0.85rem;
            flex-shrink: 0;
            border: 1px solid var(--border-color);
        }

        .option-card.selected .option-badge {
            background: var(--accent-emerald);
            color: #ffffff;
            border-color: var(--accent-emerald);
        }

        /* Action Toolbar */
        .q-action-toolbar {
            flex-shrink: 0;
            margin-top: auto;
            padding-top: clamp(0.35rem, 0.7vh, 0.55rem);
            border-top: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 0.4rem;
        }

        .q-action-toolbar .btn {
            min-height: 40px; /* User constraint: >= 40px */
            font-size: clamp(0.88rem, 0.95vw, 0.96rem);
            font-weight: 700;
            padding: 0.45rem clamp(0.75rem, 1.2vw, 1.2rem);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
        }

        /* 4. QUESTION PALETTE SIDEBAR (RIGHT) */
        .exam-palette-card {
            display: flex;
            flex-direction: column;
            height: 100%;
            min-height: 0;
            padding: clamp(0.55rem, 1vh, 0.8rem);
            overflow: hidden;
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 14px;
            box-shadow: var(--shadow-sm);
        }

        .palette-header {
            flex-shrink: 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: clamp(0.3rem, 0.5vh, 0.45rem);
        }

        .palette-tiles-grid {
            flex: 1 1 auto;
            max-height: 250px;
            min-height: 80px;
            overflow-y: auto !important;
            overflow-x: hidden;
            display: flex;
            flex-wrap: wrap;
            gap: clamp(4px, 0.45vw, 6px);
            align-content: flex-start;
            padding: 4px;
            scrollbar-width: thin;
            scrollbar-color: var(--accent-emerald) var(--table-header);
        }

        .palette-tiles-grid::-webkit-scrollbar {
            width: 5px;
        }
        .palette-tiles-grid::-webkit-scrollbar-track {
            background: var(--table-header);
            border-radius: 3px;
        }
        .palette-tiles-grid::-webkit-scrollbar-thumb {
            background: var(--accent-emerald);
            border-radius: 3px;
        }

        .pal-btn {
            width: clamp(32px, 2.3vw, 36px);
            height: clamp(32px, 2.3vw, 36px);
            border-radius: 7px;
            font-weight: 700;
            font-size: clamp(0.8rem, 0.88vw, 0.9rem);
            display: flex;
            align-items: center;
            justify-content: center;
            border: 1px solid transparent;
            transition: all 0.15s ease;
            cursor: pointer;
            padding: 0;
        }

        /* Palette: Grey = not visited | Red = visited / not answered | Green = answered | Yellow = marked for review | Blue = timed out */
        .pal-answered   { background-color: #10b981 !important; color: white !important; }
        .pal-unanswered { background-color: #8b95a5 !important; color: white !important; }   /* not visited */
        .pal-visited    { background-color: #ef4444 !important; color: white !important; }   /* visited, not answered */
        .pal-review     { background-color: #facc15 !important; color: #1f2937 !important; }
        .pal-expired    { background-color: #3b82f6 !important; color: white !important; }
        /* Last 5 minutes (global timer): questions that still need an answer blink */
        .final-minutes .pal-btn.pal-unanswered,
        .final-minutes .pal-btn.pal-visited { animation: palBlink 1s ease-in-out infinite; }
        @keyframes palBlink {
            0%, 100% { opacity: 1;    box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.65); }
            50%      { opacity: 0.45; box-shadow: 0 0 0 5px rgba(239, 68, 68, 0); }
        }
        .pal-current { outline: 2px solid #10b981; border: 2px solid white !important; transform: scale(1.06); z-index: 2; }
        
        .timer-blink { animation: blinker 1s linear infinite; }
        @keyframes blinker { 50% { opacity: 0.4; } }
        
        .timer-locked-palette {
            pointer-events: none;
            opacity: 0.85;
        }

        .palette-legend {
            flex-shrink: 0;
            position: static !important;
            margin-top: 10px !important;
            padding: clamp(0.35rem, 0.6vh, 0.55rem);
            border-radius: 8px;
            background: var(--table-header);
            border: 1px solid var(--border-color);
            font-size: 0.72rem;
            margin-bottom: 12px !important;
            width: 100%;
        }

        .btn-submit-exam {
            flex-shrink: 0;
            min-height: 42px;
            font-size: clamp(0.88rem, 0.95vw, 0.96rem);
            font-weight: 700;
            width: 100%;
            border-radius: 8px;
            margin-top: 5px;
            position: relative;
            z-index: 5;
        }

        /* 5. FIT-TO-SCREEN INSTRUCTIONS DIALOG */
        .instructions-opaque-overlay {
            position: fixed;
            inset: 0;
            width: 100vw;
            height: 100dvh;
            z-index: 99999;
            background-color: rgba(6, 20, 18, 0.97) !important;
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(0.5rem, 1.5vh, 1.25rem);
            overflow: hidden;
        }

        .instructions-opaque-overlay.hidden {
            display: none !important;
            pointer-events: none !important;
            z-index: -1;
        }

        .instructions-card-dialog {
            width: 850px;
            max-width: 90%;
            max-height: 80vh;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: 16px;
            box-shadow: 0 16px 48px rgba(0, 0, 0, 0.6);
            padding: 2rem;
        }

        .instructions-header {
            flex-shrink: 0;
            margin-bottom: clamp(0.35rem, 0.7vh, 0.6rem);
        }

        .instructions-body {
            flex: 1 1 0%;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 6px;
            scrollbar-width: thin;
            scrollbar-color: var(--accent-emerald) var(--table-header);
        }

        .instructions-body::-webkit-scrollbar {
            width: 5px;
        }
        .instructions-body::-webkit-scrollbar-thumb {
            background: var(--accent-emerald);
            border-radius: 3px;
        }

        .instructions-footer {
            flex-shrink: 0;
            margin-top: auto;
            padding-top: clamp(0.35rem, 0.7vh, 0.6rem);
        }

        .btn-next-disabled {
            opacity: 0.45 !important;
            cursor: not-allowed !important;
            pointer-events: none !important;
        }

        /* 6. PROCTORING NOTIFICATIONS */
        .proctor-toast-container {
            position: fixed;
            top: 60px;
            right: 16px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 6px;
            max-width: 360px;
        }
        .proctor-toast {
            background: rgba(15, 23, 42, 0.94);
            backdrop-filter: blur(12px);
            color: #fff;
            padding: 10px 14px;
            border-radius: 10px;
            border-left: 4px solid #f59e0b;
            box-shadow: 0 6px 24px rgba(0,0,0,0.35);
            font-size: 0.8rem;
            display: flex;
            align-items: flex-start;
            gap: 8px;
            animation: toastSlideIn 0.35s ease, toastFadeOut 0.4s ease 5s forwards;
            opacity: 1;
        }
        .proctor-toast.critical {
            border-left-color: #ef4444;
        }
        .proctor-toast .toast-icon {
            font-size: 1.1rem;
            flex-shrink: 0;
        }
        .proctor-toast .toast-body {
            flex: 1;
        }
        .proctor-toast .toast-title {
            font-weight: 700;
            margin-bottom: 2px;
        }
        .proctor-toast .toast-detail {
            opacity: 0.85;
            font-size: 0.75rem;
        }
        @keyframes toastSlideIn {
            from { transform: translateX(120%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        @keyframes toastFadeOut {
            from { opacity: 1; }
            to { opacity: 0; pointer-events: none; }
        }

        .exam-container-blur {
            filter: blur(8px);
            pointer-events: none;
        }
        #webcamStream {
            width: 140px;
            height: 105px;
            object-fit: cover;
            border-radius: 8px;
            border: 2px solid var(--accent-emerald);
            position: fixed;
            bottom: 16px;
            left: 16px;
            z-index: 1040;
            display: none;
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
        }

        /* 7. MEDIA QUERIES FOR TABLET & MOBILE */
        @media (max-width: 1024px) {
            .exam-main-workspace {
                grid-template-columns: 1fr;
                grid-template-rows: minmax(0, 1fr) auto;
                overflow-y: auto;
            }
            .exam-palette-card {
                max-height: 230px;
            }
        }

        @media (max-width: 768px) {
            html, body {
                overflow-y: auto !important;
                height: auto;
                min-height: 100dvh;
            }
            #examContentWrap {
                height: auto;
                min-height: 100dvh;
                overflow-y: visible;
            }
            .exam-main-workspace {
                display: flex;
                flex-direction: column;
                overflow: visible;
                height: auto;
            }
            .exam-question-card, .exam-palette-card {
                height: auto;
                overflow: visible;
            }
            .q-scrollable-body {
                overflow: visible;
                max-height: none;
            }
            .palette-tiles-grid {
                max-height: 220px !important;
                overflow-y: auto !important;
            }
            .q-action-toolbar {
                flex-direction: column;
                align-items: stretch;
            }
            .q-action-toolbar > div {
                width: 100%;
                justify-content: space-between;
            }
            .instructions-card-dialog {
                width: 95%;
                max-width: 95%;
                max-height: 85vh;
                padding: 1.25rem;
                overflow-y: auto;
            }
        }

        /* EDUCATOR PREVIEW BANNER */
        .educator-preview-banner, .preview-mode-banner {
            display: flex !important;
            justify-content: space-between !important;
            align-items: center !important;
            padding: 10px 18px !important;
            background: linear-gradient(90deg, #1e3a8a 0%, #1e40af 100%) !important;
            color: #ffffff !important;
            border-bottom: 2px solid rgba(59, 130, 246, 0.4) !important;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25) !important;
            position: relative;
            z-index: 1025;
            flex-wrap: wrap;
            gap: 10px;
        }
        .educator-preview-banner .btn-exit-preview, .preview-mode-banner .btn-exit-preview {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
            font-weight: 700;
            padding: 5px 14px;
            border-radius: 6px;
            background: #ffffff;
            color: #1e3a8a;
            border: 1px solid rgba(255, 255, 255, 0.8);
            text-decoration: none;
            transition: all 0.2s ease;
            box-shadow: 0 2px 6px rgba(0,0,0,0.15);
            white-space: nowrap;
        }
        .educator-preview-banner .btn-exit-preview:hover, .preview-mode-banner .btn-exit-preview:hover {
            background: #f1f5f9;
            color: #0f172a;
            transform: translateY(-1px);
        }

        /* ==========================================================================
           QUESTION TYPES (sections, captions, match, order, coding, calculator)
           ========================================================================== */
        input, textarea { user-select: text !important; -webkit-user-select: text !important; }
        .cx-muted { color: var(--text-muted, #64748b); font-size: 0.78rem; }
        .cx-hint { color: var(--text-muted, #64748b); font-size: 0.82rem; margin: 0.25rem 0 0.6rem; }
        .cx-pre { white-space: pre-wrap; }
        .cx-section-head {
            border: 1px solid var(--border-color); border-left: 4px solid var(--accent-emerald);
            border-radius: 10px; padding: 0.55rem 0.85rem; margin-bottom: 0.65rem; background: var(--table-header);
        }
        .cx-sec-title { font-weight: 800; color: var(--text-heading); font-size: 1.02rem; }
        .cx-sec-meta { font-size: 0.8rem; color: var(--text-muted, #64748b); font-weight: 600; }
        .cx-sec-instr { font-size: 0.85rem; margin-top: 0.3rem; white-space: pre-wrap; }
        .cx-sec-chip { display: inline-block; font-size: 0.74rem; font-weight: 700; padding: 0.1rem 0.5rem; border-radius: 20px;
            border: 1px solid var(--border-color); color: var(--text-muted, #64748b); margin-bottom: 0.4rem; }
        .cx-caption { display: flex; align-items: center; gap: 0.45rem; font-weight: 700; color: var(--text-heading); font-size: 0.88rem; margin-bottom: 0.4rem; }
        .cx-caption.run-start { font-size: 1.02rem; padding: 0.35rem 0.7rem; border-left: 4px solid var(--accent-emerald);
            background: var(--table-header); border-radius: 6px; }
        .cx-code-view { background: #0f172a; color: #e2e8f0; border-radius: 10px; padding: 0.8rem 1rem; margin: 0.4rem 0 0.8rem;
            font-family: Consolas, 'Courier New', monospace; font-size: 0.88rem; overflow: auto; max-height: 260px; white-space: pre; }
        .cx-answer.cx-locked { opacity: 0.65; pointer-events: none; }

        .cx-blank { border: 0; border-bottom: 2px solid var(--accent-emerald); background: transparent; color: var(--text-heading);
            min-width: 110px; width: 150px; padding: 0 0.3rem; margin: 0 0.25rem; text-align: center; font-weight: 600; outline: none; }
        .cx-blank:focus { background: var(--table-header); border-radius: 4px 4px 0 0; }
        .cx-num-wrap { display: flex; align-items: center; gap: 0.6rem; max-width: 420px; }
        .cx-num { font-size: 1.1rem; font-weight: 600; }
        .cx-unit { font-weight: 700; color: var(--text-muted, #64748b); }
        .cx-essay { min-height: 220px; }

        .cx-editor { border: 1px solid #334155; border-radius: 10px; overflow: hidden; background: #0f172a; }
        .cx-editor-bar { display: flex; justify-content: space-between; align-items: center; padding: 0.35rem 0.75rem;
            background: #1e293b; color: #e2e8f0; font-size: 0.8rem; font-weight: 700; gap: 0.5rem; flex-wrap: wrap; }
        .cx-editor-bar .cx-muted { color: #94a3b8; font-weight: 500; }
        .cx-editor-body { display: flex; height: 300px; }
        .cx-gutter { margin: 0; padding: 0.7rem 0.5rem; width: 3rem; text-align: right; color: #64748b; background: #0b1220;
            font-family: Consolas, 'Courier New', monospace; font-size: 0.88rem; line-height: 1.5; overflow: hidden; user-select: none; }
        .cx-code-ta { flex: 1; border: 0; outline: none; resize: none; background: #0f172a; color: #e2e8f0; padding: 0.7rem 0.8rem;
            font-family: Consolas, 'Courier New', monospace; font-size: 0.88rem; line-height: 1.5; tab-size: 4; white-space: pre; overflow: auto; }

        .cx-match { display: grid; grid-template-columns: 1.2fr 1fr; gap: 1.2rem; align-items: start; }
        @media (max-width: 767px) { .cx-match { grid-template-columns: 1fr; } }
        .cx-match-row { display: flex; align-items: center; gap: 0.7rem; margin-bottom: 0.55rem; }
        .cx-match-l { flex: 1; padding: 0.55rem 0.8rem; border: 1px solid var(--border-color); border-radius: 8px; background: var(--card-bg);
            color: var(--text-heading); font-weight: 600; }
        .cx-slot { flex: 1; min-height: 44px; border: 2px dashed var(--border-color); border-radius: 8px; display: flex; align-items: center;
            justify-content: center; padding: 3px; position: relative; transition: background .15s, border-color .15s; }
        .cx-slot.filled { border-style: solid; border-color: var(--accent-emerald); }
        .cx-slot.filled .cx-slot-ph { display: none; }
        .cx-slot-ph { color: var(--text-muted, #64748b); font-size: 0.78rem; }
        .cx-slot.over, .cx-bank.over { background: var(--table-header); border-color: var(--accent-emerald); }
        .cx-bank-title { font-weight: 800; font-size: 0.8rem; text-transform: uppercase; letter-spacing: .5px; color: var(--text-muted, #64748b); margin-bottom: 0.4rem; }
        .cx-bank { display: flex; flex-wrap: wrap; gap: 0.5rem; min-height: 56px; padding: 0.5rem; border: 2px dashed var(--border-color); border-radius: 10px; }
        .cx-chip { padding: 0.4rem 0.75rem; border-radius: 8px; background: var(--table-header); border: 1px solid var(--accent-emerald);
            color: var(--text-heading); font-weight: 600; cursor: grab; max-width: 100%; word-break: break-word; }
        .cx-chip.sel { background: var(--accent-emerald); color: #fff; }
        .cx-chip.drag { opacity: .4; }

        .cx-order { list-style: none; padding: 0; margin: 0; counter-reset: cxo; }
        .cx-order li { counter-increment: cxo; display: flex; align-items: center; gap: 0.6rem; padding: 0.55rem 0.8rem; margin-bottom: 0.5rem;
            border: 1px solid var(--border-color); border-radius: 8px; background: var(--card-bg); color: var(--text-heading); cursor: grab; }
        .cx-order li::before { content: counter(cxo); min-width: 1.6rem; height: 1.6rem; border-radius: 50%; background: var(--accent-emerald); color: #fff;
            display: inline-flex; align-items: center; justify-content: center; font-size: 0.8rem; font-weight: 800; }
        .cx-order li.drag { opacity: .4; }
        .cx-grip { color: var(--text-muted, #64748b); }
        .cx-order-text { flex: 1; font-weight: 600; word-break: break-word; }
        .cx-order-btns button { border: 1px solid var(--border-color); background: transparent; color: var(--text-heading); border-radius: 6px;
            width: 28px; height: 28px; margin-left: 2px; }

        .cx-calc { position: fixed; right: 24px; top: 110px; width: 270px; z-index: 3000; background: var(--card-bg);
            border: 1px solid var(--border-color); border-radius: 12px; box-shadow: 0 12px 40px rgba(0,0,0,.25); user-select: none; }
        .cx-calc-head { display: flex; justify-content: space-between; align-items: center; padding: 0.4rem 0.6rem; cursor: move;
            background: var(--table-header); border-radius: 12px 12px 0 0; font-weight: 700; font-size: 0.85rem; color: var(--text-heading); }
        .cx-calc-head button { border: 0; background: transparent; color: var(--text-heading); font-weight: 700; padding: 0 6px; }
        .cx-calc-in { width: calc(100% - 16px); margin: 8px; padding: 6px 8px; font-size: 1.05rem; border: 1px solid var(--border-color);
            border-radius: 8px; background: var(--card-bg); color: var(--text-heading); }
        .cx-calc-res { min-height: 1.6rem; margin: 0 10px 4px; text-align: right; font-weight: 800; font-size: 1.2rem; color: var(--accent-emerald); }
        .cx-calc-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 5px; padding: 0 8px 10px; }
        .cx-calc-grid button { padding: 7px 0; border: 1px solid var(--border-color); border-radius: 8px; background: var(--table-header);
            color: var(--text-heading); font-weight: 700; font-size: 0.85rem; }
        .cx-calc-grid button.op { background: var(--card-bg); }
        .cx-calc-grid button.eq { background: var(--accent-emerald); color: #fff; border-color: var(--accent-emerald); }
    </style>
</head>
<body>
    
    <?php if (intval($exam['webcam_proctoring'] ?? 0) === 1 && !$is_preview): ?>
    <video id="webcamStream" autoplay playsinline muted></video>
    <canvas id="snapshotCanvas" style="display:none;"></canvas>
    <?php endif; ?>

    <!-- PROCTORING TOAST CONTAINER (non-blocking) -->
    <div class="proctor-toast-container" id="proctorToastContainer"></div>

    <?php 
    $show_instructions = !isset($_SESSION['instructions_viewed'][$exam_id]); 
    ?>
    <!-- INSTRUCTIONS & LOCKDOWN OVERLAY -->
    <div class="instructions-opaque-overlay <?php echo $show_instructions ? '' : 'hidden'; ?>" id="fsLockdownOverlay">
        <div class="instructions-card-dialog">
            <!-- Compact Header -->
            <div class="instructions-header text-center">
                <div class="d-inline-flex align-items-center justify-content-center text-emerald mb-1" style="font-size: 32px; line-height: 1;">
                    <i class="bi bi-shield-lock-fill"></i>
                </div>
                <h3 class="fw-bold mb-1 text-light" style="font-size: clamp(1.15rem, 1.4vw, 1.35rem);">Candidate Protocol & Instructions</h3>
                <p class="text-muted mb-0 small">
                    Examination protocol for <strong class="text-emerald"><?php echo htmlspecialchars($exam['title']); ?></strong>
                </p>
            </div>

            <!-- Scrollable Body with 2-column layout -->
            <div class="instructions-body">
                <?php if ($exam_mode === 3): ?>
                    <div class="alert d-flex align-items-center mb-2.5 p-2 rounded-3 border-0 shadow-sm" style="background: linear-gradient(135deg, rgba(16,185,129,0.18) 0%, rgba(5,150,105,0.08) 100%); border: 1px solid rgba(16,185,129,0.35) !important;">
                        <i class="bi bi-layers-fill fs-5 text-emerald me-2 flex-shrink-0"></i>
                        <div>
                            <strong class="d-block text-white small">Allocated Paper: <span class="text-emerald"><?php echo htmlspecialchars($format_display_title); ?></span></strong>
                            <span class="text-muted" style="font-size: 0.76rem;">Mode 3: Question and option order is randomized for this format.</span>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row g-2 mb-2">
                    <div class="col-12 col-md-6">
                        <div class="p-2.5 rounded-3 h-100 border" style="background: var(--table-header); border-color: var(--border-color) !important;">
                            <h6 class="fw-bold mb-1.5 small text-light"><i class="bi bi-clock-history me-1 text-emerald"></i> Assessment Rules</h6>
                            <ul class="mb-0 ps-3 small text-muted" style="line-height: 1.4; font-size: 0.8rem;">
                                <?php
                                $tp_names = [1 => 'Individual Timer Only', 2 => 'Individual Timer with Carry-Forward Cap', 3 => 'Strict Global + Individual Timer', 4 => 'Extendable Global + Individual Timer', 5 => 'Global Timer Only', 6 => 'Difficulty-Based Individual Timer'];
                                $tp_rule_lines = [];
                                if ($tp_has_global) {
                                    $tp_rule_lines[] = 'Total time: ' . intval($exam['duration']) . ' mins for the whole exam.' . ($timer_policy === 3 ? ' This deadline is fixed.' : '') . ($timer_policy === 4 ? ' Finishing questions early adds time to it.' : '');
                                }
                                if ($timer_policy === 6) {
                                    $tp_rule_lines[] = 'Question time depends on difficulty: Easy ' . chronos_tp_fmt($tcfg['easy']) . ', Medium ' . chronos_tp_fmt($tcfg['medium']) . ', Hard ' . chronos_tp_fmt($tcfg['hard']) . '.';
                                } elseif ($tp_has_q) {
                                    $tp_rule_lines[] = 'Each question has its own timer: ' . chronos_tp_fmt($tcfg['q_time']) . '.';
                                }
                                if ($tp_carry) {
                                    $tp_rule_lines[] = 'Unused time carries to the next question (up to ' . chronos_tp_fmt($tcfg['cap']) . ').';
                                } elseif ($tp_has_q) {
                                    $tp_rule_lines[] = 'Unused time is discarded when you move on.';
                                }
                                if (!$tp_has_global) {
                                    $tp_rule_lines[] = 'No overall deadline: the exam ends after the last question.';
                                } else {
                                    $tp_rule_lines[] = 'The exam is submitted automatically when time runs out.';
                                }
                                ?>
                                <li><strong>Timer:</strong> Mode <?php echo $timer_policy; ?> - <?php echo htmlspecialchars($tp_names[$timer_policy]); ?>.</li>
                                <?php foreach ($tp_rule_lines as $tp_line): ?>
                                    <li><?php echo htmlspecialchars($tp_line); ?></li>
                                <?php endforeach; ?>
                                <?php if ($tp_has_q): ?>
                                    <li class="text-warning"><strong>Strict:</strong> Questions are timed one at a time. You cannot return once answered/expired.</li>
                                <?php else: ?>
                                    <li class="text-success"><strong>Flexible:</strong> Navigate questions freely via palette.</li>
                                <?php endif; ?>
                                <?php if ($lockdownEnabled && !$is_preview): ?>
                                    <li><strong>Fullscreen:</strong> Required to begin.</li>
                                <?php endif; ?>
                                <?php if ($violation_detection_on): ?><li><strong>Integrity:</strong> Tab switching or minimizing logs violations.</li><?php endif; ?>
                            </ul>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="p-2.5 rounded-3 h-100 border" style="background: var(--table-header); border-color: var(--border-color) !important;">
                            <h6 class="fw-bold mb-1.5 small text-light"><i class="bi bi-palette me-1 text-emerald"></i> Palette Legend</h6>
                            <div class="d-flex flex-column gap-1" style="font-size: 0.78rem;">
                                <div class="d-flex align-items-center gap-2">
                                    <span style="width:13px;height:13px;border-radius:3px;background:#8b95a5;display:inline-block;flex-shrink:0;"></span>
                                    <span class="text-light"><strong>Grey:</strong> Not visited yet</span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span style="width:13px;height:13px;border-radius:3px;background:#ef4444;display:inline-block;flex-shrink:0;"></span>
                                    <span class="text-light"><strong>Red:</strong> Visited, not answered</span>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span style="width:13px;height:13px;border-radius:3px;background:#10b981;display:inline-block;flex-shrink:0;"></span>
                                    <span class="text-light"><strong>Green:</strong> Answered</span>
                                </div>
                                <?php if (!$is_individual_timer): ?>
                                <div class="d-flex align-items-center gap-2">
                                    <span style="width:13px;height:13px;border-radius:3px;background:#facc15;display:inline-block;flex-shrink:0;"></span>
                                    <span class="text-light"><strong>Yellow:</strong> Marked for review (answer still counts)</span>
                                </div>
                                <?php endif; ?>
                                <?php if ($tp_has_q || $tp_has_global): ?>
                                <div class="d-flex align-items-center gap-2">
                                    <span style="width:13px;height:13px;border-radius:3px;background:#3b82f6;display:inline-block;flex-shrink:0;"></span>
                                    <span class="text-light"><strong>Blue:</strong> Timed out</span>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="timerAlert" class="alert alert-warning text-center fw-bold mb-2 py-1.5 border-0 shadow-sm rounded-3 small">
                    <i class="bi bi-hourglass-split me-1"></i>Read protocol carefully. Proceed in <span id="countdown" class="badge bg-warning text-dark ms-1">5</span>s...
                </div>

                <div class="form-check d-flex align-items-center p-2 rounded-3 border" style="background: var(--table-header); border-color: var(--border-color) !important;">
                    <input class="form-check-input ms-1 me-2 mt-0" type="checkbox" id="agreeCheck" disabled>
                    <label class="form-check-label small fw-semibold text-light mb-0" for="agreeCheck" style="cursor: pointer;">
                        I agree to the proctoring rules, fullscreen protocol, and academic integrity code.
                    </label>
                </div>
            </div>

            <!-- Compact Footer with Start Button -->
            <div class="instructions-footer text-center">
                <button type="button" id="startBtn" onclick="startSecureExam()" class="btn btn-emerald w-100 fw-bold py-2 shadow-sm rounded-3 text-uppercase" style="min-height: 42px; font-size: clamp(0.92rem, 1vw, 1rem);" disabled>
                    <i class="bi bi-arrows-fullscreen me-2"></i> <?php echo ($lockdownEnabled && !$is_preview) ? 'Enter Fullscreen & Start Exam' : 'Start Exam'; ?>
                </button>
            </div>
        </div>
    </div>

    <!-- Blurrable Exam Content Wrapper -->
    <div id="examContentWrap" <?php echo $show_instructions ? 'style="visibility:hidden;"' : ''; ?>>

    <!-- GLASSMORRHIC SLIM HEADER -->
    <header class="exam-glass-header sticky-top">
        <div class="w-100 d-flex align-items-center justify-content-between flex-wrap gap-2 gap-md-3">
            
            <!-- Left: Logo & Exam Badge & Mode 3 Format Set Badge -->
            <div class="d-flex align-items-center gap-2 gap-md-3 flex-wrap">
                <div class="d-flex align-items-center gap-1.5 flex-shrink-0">
                    <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:26px; height:26px;">
                        <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                        <line class="svg-clock-hand-hour" id="examClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                        <line class="svg-clock-hand-minute" id="examClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                        <line class="svg-clock-hand-second" id="examClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                        <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                    </svg>
                    <span class="fw-bold brand-title" style="font-size: 1.05rem;">Chronos<span class="text-emerald">Exam</span></span>
                </div>
                <div class="vr opacity-25 d-none d-md-block" style="height: 20px;"></div>
                <div class="d-flex align-items-center gap-1.5 gap-md-2 flex-wrap">
                    <span class="badge bg-emerald shadow-sm px-2.5 py-1.5 fs-6 d-none d-sm-inline-block" style="font-size: 0.82rem !important;"><?php echo htmlspecialchars($exam['title']); ?></span>
                    <?php if ($exam_mode === 3): ?>
                        <span class="badge shadow-sm px-2 py-1 border border-emerald-subtle" style="display: inline-flex; align-items: center; gap: 4px; background: linear-gradient(135deg, #10b981 0%, #059669 100%); color: #fff; font-size: 0.78rem; font-weight: 700;" title="Mode 3: Advanced Formats/Sets Allocated Paper">
                            <i class="bi bi-layers-fill text-warning"></i>
                            <span><?php echo htmlspecialchars($format_display_title); ?></span>
                            <span class="badge bg-black bg-opacity-30 text-white px-1.5 py-0.5 rounded-pill" style="font-size: 0.62rem;">M3</span>
                        </span>
                    <?php endif; ?>
                    <span class="badge bg-secondary px-2 py-1 d-none d-md-inline-block" style="font-size: 0.78rem !important;"><?php echo htmlspecialchars($exam['subject'] ?? 'General'); ?></span>
                    <?php if (!empty($exam['class_name'])): ?>
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 px-2 py-1 d-none d-sm-inline-block" style="font-size: 0.78rem !important;">
                            <i class="bi bi-people me-1"></i><?php echo htmlspecialchars($exam['class_name']); ?>
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Center: Progress Bar & Auto-Saved Badge -->
            <div class="d-none d-lg-flex flex-column align-items-center" style="width:180px;">
                <div class="d-flex justify-content-between w-100 small text-muted mb-0.5 fw-bold" style="font-size: 0.72rem;">
                    <span>Progress: <?php echo $answered_count; ?>/<?php echo $total_questions; ?></span>
                    <span class="text-emerald" id="saveSyncIndicator"><i class="bi bi-check-circle-fill me-0.5"></i> Auto-Saved</span>
                </div>
                <div class="progress w-100" style="height: 5px; background-color: var(--table-header);">
                    <div class="progress-bar bg-emerald progress-bar-striped progress-bar-animated" role="progressbar" style="width: <?php echo $completion_percentage; ?>%"></div>
                </div>
            </div>

            <!-- Right: Dual Timers & Theme Switcher -->
            <div class="d-flex align-items-center gap-2 gap-md-3 flex-wrap ms-auto">
                <div class="d-flex align-items-center gap-1.5 gap-md-2">
                    <!-- Per-Question Timer -->
                    <div class="header-timer-box" style="<?php echo $tp_has_q ? '' : 'display:none;'; ?>">
                        <small class="d-block text-muted fw-bold" style="font-size:0.62rem; text-transform:uppercase; line-height: 1;">Q-Timer</small>
                        <span class="fw-bold text-emerald" style="font-size: 0.95rem; line-height: 1.1;" id="qTimer">00:00</span>
                    </div>

                    <!-- Total Exam Countdown Timer -->
                    <div class="header-timer-box" style="<?php echo $tp_has_global ? '' : 'display:none;'; ?>">
                        <small class="d-block text-muted fw-bold" style="font-size:0.62rem; text-transform:uppercase; line-height: 1;">Total Left</small>
                        <span class="fw-bold text-primary" style="font-size: 0.95rem; line-height: 1.1;" id="totalTimer">00:00:00</span>
                    </div>
                </div>

                <!-- Theme Toggle Dropdown -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle px-2 py-1" type="button" data-bs-toggle="dropdown" style="min-height: 36px;">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li><button class="dropdown-item py-1.5 small" type="button" onclick="setTheme('signature')"><i class="bi bi-shield-fill-check text-emerald me-2"></i> Emerald Green</button></li>
                        <li><button class="dropdown-item py-1.5 small" type="button" onclick="setTheme('light')"><i class="bi bi-sun-fill text-warning me-2"></i> Light Mode</button></li>
                        <li><button class="dropdown-item py-1.5 small" type="button" onclick="setTheme('dark')"><i class="bi bi-moon-stars-fill text-info me-2"></i> Dark Mode</button></li>
                    </ul>
                </div>
            </div>

        </div>
    </header>

    <?php if ($is_preview): ?>
        <div class="educator-preview-banner preview-mode-banner" id="previewModeBanner">
            <div class="d-flex align-items-center gap-2">
                <i class="bi bi-eye-fill fs-5 text-warning flex-shrink-0"></i>
                <span><strong>Educator Preview Mode:</strong> Non-grading test evaluation run. Responses will not be recorded in gradebook.</span>
            </div>
            <div class="d-flex align-items-center gap-2 ms-auto">
                <a href="my_exams.php" class="btn-exit-preview">
                    <i class="bi bi-box-arrow-left"></i> Exit Preview
                </a>
                <button type="button" class="btn-close btn-close-white" style="font-size: 0.7rem;" onclick="this.closest('#previewModeBanner').remove();" aria-label="Dismiss banner"></button>
            </div>
        </div>
    <?php endif; ?>

    <!-- MAIN RESPONSIVE WORKSPACE -->
    <main class="exam-main-workspace" id="examMainWorkspace">
        
        <!-- MAIN QUESTION WORKSPACE (LEFT) -->
        <section class="exam-question-card" id="examQuestionSection">
            <form id="questionForm" action="take_exam.php?exam_id=<?php echo $exam_id; ?>" method="POST" style="display:contents;">
                <input type="hidden" name="action" id="formAction" value="finish">
                <input type="hidden" name="client_time_left" id="clientTimeLeft" value="<?php echo $_SESSION['dynamic_total_time'][$exam_id]; ?>">

                <?php foreach ($questions as $index => $q): 
                    $q_id = $q['question_id'];
                    $saved_ans = $_SESSION['exam_states'][$exam_id][$q_id]['answer'] ?? '';
                    $is_current = ($index === $current_index);
                    $qtype = chronos_qtype_key($q['question_type'] ?? 'mcq');
                    $is_letter = chronos_qtype_is_letter($qtype);
                    $qd = chronos_qdata($q);
                    $prevQ = $index > 0 ? $questions[$index - 1] : null;
                    $sid = intval($q['section_id'] ?? 0);
                    $prevSid = $prevQ ? intval($prevQ['section_id'] ?? 0) : -1;
                    $prevType = $prevQ ? chronos_qtype_key($prevQ['question_type'] ?? 'mcq') : '';
                    $has_sec = !empty($q['section_title']);
                    $sec_start = $has_sec && ($sid !== $prevSid);
                    $run_start = ($index === 0) || ($qtype !== $prevType) || ($sid !== $prevSid);
                    $q_img = !empty($q['image_path']) ? $q['image_path'] : ($q['question_image'] ?? '');
                ?>
                <div class="question-container" id="qContainer_<?php echo $index; ?>" style="display: <?php echo $is_current ? 'flex' : 'none'; ?>; flex-direction: column; height: 100%; min-height: 0;">
                    
                    <!-- Question Top Meta Bar -->
                    <div class="q-meta-bar">
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-emerald bg-opacity-15 text-emerald border border-emerald border-opacity-30 px-2.5 py-1 fw-bold" style="font-size: 0.85rem;">
                                Question <?php echo ($index + 1); ?> of <?php echo $total_questions; ?>
                            </span>
                            <?php if (intval($exam['exam_mode'] ?? 1) === 3 && !empty($format_name)): ?>
                                <span class="badge bg-dark border border-emerald text-emerald px-2 py-1 fw-bold" style="font-size: 0.78rem; letter-spacing: 0.5px;">
                                    <i class="bi bi-layers-fill text-warning me-1"></i><?php echo htmlspecialchars($format_name); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge text-muted border px-2.5 py-1" style="background: var(--table-header); font-size: 0.82rem;">
                                Marks: <?php echo htmlspecialchars($q['marks'] ?? '1.00'); ?>
                            </span>
                        </div>
                    </div>

                    <!-- Scrollable Question Body -->
                    <div class="q-scrollable-body" id="qScrollBody_<?php echo $index; ?>">
                        <?php if ($sec_start): ?>
                            <div class="cx-section-head">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <div class="cx-sec-title"><i class="bi bi-collection me-1"></i><?php echo htmlspecialchars($q['section_title']); ?></div>
                                    <div class="cx-sec-meta"><?php echo $sec_stats[$sid]['n']; ?> question<?php echo $sec_stats[$sid]['n'] === 1 ? '' : 's'; ?> &middot; <?php echo chronos_te_marks($sec_stats[$sid]['m']); ?> marks</div>
                                </div>
                                <?php if (trim((string)($q['section_instructions'] ?? '')) !== ''): ?>
                                    <div class="cx-sec-instr"><?php echo htmlspecialchars($q['section_instructions']); ?></div>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($has_sec): ?>
                            <div class="cx-sec-chip"><i class="bi bi-collection me-1"></i><?php echo htmlspecialchars($q['section_title']); ?></div>
                        <?php endif; ?>

                        <?php if ($has_mixed): ?>
                            <div class="cx-caption<?php echo $run_start ? ' run-start' : ''; ?>">
                                <i class="bi <?php echo chronos_qtype_icon($qtype); ?> text-emerald"></i> <?php echo htmlspecialchars(chronos_qtype_caption($qtype)); ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($qtype !== 'fib'): ?>
                        <div class="q-text-heading<?php echo $is_letter ? '' : ' cx-pre'; ?>">
                            <?php echo htmlspecialchars($q['question_text']); ?>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($q_img)): ?>
                            <div class="text-center my-2">
                                <img src="<?php echo htmlspecialchars($q_img); ?>" class="img-fluid rounded-3 border" style="max-height: 260px; object-fit: contain;" alt="Question Image">
                            </div>
                        <?php endif; ?>

                        <?php if ($qtype === 'pseudocode' && trim((string)($qd['code'] ?? '')) !== ''): ?>
                            <pre class="cx-code-view"><?php echo htmlspecialchars($qd['code']); ?></pre>
                        <?php endif; ?>

                        <?php if (!$is_letter): ?>
                            <?php echo chronos_te_answer_html($q, $index, $saved_ans, $cx_seed); ?>
                        <?php endif; ?>

                        <!-- Interactive MCQ Options Grid (single-letter types) -->
                        <?php if ($is_letter): ?>
                        <div class="options-container" id="optionsContainer_<?php echo $index; ?>">
                            <?php
                                $options_map = json_decode($q['options_map'] ?? '{}', true);
                                $base_options = [
                                    'A' => $q['option_a'],
                                    'B' => $q['option_b'],
                                    'C' => $q['option_c'],
                                    'D' => $q['option_d']
                                ];
                                $display_options = [];
                                if (!empty($options_map) && is_array($options_map)) {
                                    foreach ($options_map as $display_letter => $original_letter) {
                                        $display_options[$display_letter] = $base_options[$original_letter];
                                    }
                                } else {
                                    $display_options = $base_options;
                                }

                                foreach ($display_options as $optKey => $optVal):
                                    if (empty($optVal)) continue;
                                    $isSelected = ($saved_ans === $optKey);
                            ?>
                                <label class="option-card <?php echo $isSelected ? 'selected' : ''; ?>" onclick="selectOption(<?php echo $index; ?>, <?php echo $q_id; ?>, '<?php echo $optKey; ?>', this)">
                                    <div class="d-flex align-items-center gap-3">
                                        <div class="option-badge"><?php echo $optKey; ?></div>
                                        <span class="option-text"><?php echo htmlspecialchars($optVal); ?></span>
                                    </div>
                                    <input type="radio" name="ans_<?php echo $q_id; ?>" value="<?php echo $optKey; ?>" class="d-none" <?php echo $isSelected ? 'checked' : ''; ?>>
                                    <i class="bi bi-check-circle-fill text-emerald fs-5 check-icon <?php echo $isSelected ? '' : 'd-none'; ?>"></i>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- Action Toolbar -->
                    <div class="q-action-toolbar">
                        <div class="d-flex align-items-center gap-2">
                            <?php if (!$is_individual_timer): ?>
                            <button type="button" onclick="toggleReview(<?php echo $index; ?>, <?php echo $q_id; ?>)" class="btn btn-outline-warning fw-bold btn-action" id="btnReview_<?php echo $index; ?>">
                                <i class="bi bi-bookmark-star me-1"></i> 
                                <?php echo !empty($_SESSION['exam_states'][$exam_id][$q_id]['review']) ? 'Unmark Review' : 'Mark for Review'; ?>
                            </button>
                            <?php endif; ?>
                            <button type="button" onclick="clearResponse(<?php echo $index; ?>, <?php echo $q_id; ?>)" class="btn btn-outline-secondary fw-bold btn-action" title="Remove the selected answer">
                                <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Answer
                            </button>
                            <?php if ($calc_on && $qtype === 'numerical'): ?>
                            <button type="button" onclick="cxToggleCalc()" class="btn btn-outline-primary fw-bold btn-action" title="Open the calculator">
                                <i class="bi bi-calculator me-1"></i> Calculator
                            </button>
                            <?php endif; ?>
                        </div>

                        <div class="d-flex align-items-center gap-2">
                            <?php if ($index > 0 && !$is_individual_timer): ?>
                                <button type="button" onclick="jumpTo(<?php echo $index - 1; ?>)" class="btn btn-outline-secondary fw-bold btn-action px-3">
                                    <i class="bi bi-chevron-left me-1"></i> Previous
                                </button>
                            <?php endif; ?>

                            <?php if ($index < $total_questions - 1): ?>
                                <button type="button" id="btnNext_<?php echo $index; ?>" onclick="jumpTo(<?php echo $index + 1; ?>)" class="btn btn-emerald fw-bold btn-action px-3.5 shadow-sm <?php echo $is_individual_timer && empty($saved_ans) ? 'btn-next-disabled' : ''; ?>" <?php echo $is_individual_timer && empty($saved_ans) ? 'disabled' : ''; ?>>
                                    Save & Next <i class="bi bi-chevron-right ms-1"></i>
                                </button>
                            <?php else: ?>
                                <button type="button" onclick="openSubmitModal()" class="btn btn-emerald fw-bold btn-action px-3.5 shadow-sm">
                                    Finish & Review <i class="bi bi-check-all ms-1"></i>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                </div>
                <?php endforeach; ?>

            </form>
            
<?php if ($calc_on && $has_numerical): ?>
<div id="cxCalc" class="cx-calc" style="display:none;">
    <div class="cx-calc-head" id="cxCalcHead">
        <span><i class="bi bi-calculator me-1"></i> Calculator</span>
        <span><button type="button" id="cxCalcMode" onclick="cxCalcToggleMode()" title="Angle mode">DEG</button><button type="button" onclick="cxToggleCalc()" title="Close">&times;</button></span>
    </div>
    <input type="text" id="cxCalcIn" class="cx-calc-in" autocomplete="off" spellcheck="false" placeholder="0" onkeydown="if (event.key === 'Enter') { event.preventDefault(); cxCalcKey('='); }">
    <div id="cxCalcRes" class="cx-calc-res"></div>
    <div class="cx-calc-grid">
        <?php
        $calc_keys = [['sin','sin(','op'],['cos','cos(','op'],['tan','tan(','op'],['log','log(','op'],['ln','ln(','op'],
                      ['√','sqrt(','op'],['x^y','^','op'],['(','(','op'],[')',')','op'],['C','C','op'],
                      ['7','7',''],['8','8',''],['9','9',''],['÷','/','op'],['⌫','BS','op'],
                      ['4','4',''],['5','5',''],['6','6',''],['×','*','op'],['π','pi','op'],
                      ['1','1',''],['2','2',''],['3','3',''],['−','-','op'],['e','e','op'],
                      ['0','0',''],['.','.',''],['=','=','eq'],['+','+','op'],['|x|','abs(','op']];
        foreach ($calc_keys as $ck) {
            echo '<button type="button" class="' . $ck[2] . '" onclick="cxCalcKey(\'' . $ck[1] . '\')">' . htmlspecialchars($ck[0]) . '</button>';
        }
        ?>
    </div>
</div>
<?php endif; ?>

        </section>

        <!-- QUESTION PALETTE SIDEBAR (RIGHT) -->
        <aside class="exam-palette-card <?php echo $is_individual_timer ? 'timer-locked-palette' : ''; ?>" id="examPaletteSection">
            <div class="palette-header">
                <span class="fw-bold d-flex align-items-center gap-1.5" style="font-size: 0.88rem; color: var(--text-heading);">
                    <i class="bi bi-grid-3x3-gap-fill text-emerald"></i> Palette
                </span>
                <span class="badge bg-light text-muted border small"><?php echo $total_questions; ?> Qs</span>
            </div>

            <!-- Scrollable Tiles Grid -->
            <div class="palette-tiles-grid" id="paletteTilesGrid">
                <?php foreach ($questions as $idx => $q): 
                    $q_id = $q['question_id'];
                    $st = chronos_pal_state($_SESSION['exam_states'][$exam_id][$q_id] ?? []);
                    $pal_class = 'pal-unanswered';
                    if ($st === 'answered') $pal_class = 'pal-answered';
                    elseif ($st === 'review') $pal_class = 'pal-review';
                    elseif ($st === 'visited') $pal_class = 'pal-visited';
                    elseif ($st === 'expired') $pal_class = 'pal-expired';
                    if ($idx === $current_index) $pal_class .= ' pal-current';
                ?>
                    <button type="button" id="palBtn_<?php echo $q_id; ?>" onclick="jumpTo(<?php echo $idx; ?>)" class="pal-btn <?php echo $pal_class; ?>">
                        <?php echo ($idx + 1); ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <!-- Palette Status Legend -->
            <div class="palette-legend">
                <div class="row g-1 text-muted">
                    <div class="col-6 d-flex align-items-center gap-1.5">
                        <span class="badge pal-unanswered p-0" style="width: 10px; height: 10px; border-radius: 3px;">&nbsp;</span> Not Visited
                    </div>
                    <div class="col-6 d-flex align-items-center gap-1.5">
                        <span class="badge pal-visited p-0" style="width: 10px; height: 10px; border-radius: 3px;">&nbsp;</span> Not Answered
                    </div>
                    <div class="col-6 d-flex align-items-center gap-1.5">
                        <span class="badge pal-answered p-0" style="width: 10px; height: 10px; border-radius: 3px;">&nbsp;</span> Answered
                    </div>
                    <?php if (!$is_individual_timer): ?>
                    <div class="col-6 d-flex align-items-center gap-1.5">
                        <span class="badge pal-review p-0" style="width: 10px; height: 10px; border-radius: 3px;">&nbsp;</span> Review
                    </div>
                    <?php endif; ?>
                    <?php if ($tp_has_q || $tp_has_global): ?>
                    <div class="col-6 d-flex align-items-center gap-1.5">
                        <span class="badge pal-expired p-0" style="width: 10px; height: 10px; border-radius: 3px;">&nbsp;</span> Timed Out
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Submit Action Button -->
            <button type="button" onclick="openSubmitModal()" class="btn btn-emerald btn-submit-exam shadow-sm">
                <i class="bi bi-box-arrow-up-right me-1"></i> Submit Exam
            </button>
        </aside>

    </main>

    <!-- SUBMISSION CONFIRMATION MODAL -->
    <div class="modal fade" id="submitConfirmModal" tabindex="-1" aria-labelledby="submitConfirmModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header border-0 pb-0 px-4 pt-4">
                    <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="submitConfirmModalLabel">
                        <i class="bi bi-shield-check text-emerald fs-3"></i> Confirm Examination Submission
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="text-muted small mb-3">
                        Review your response summary below before finalizing. Once submitted, answers cannot be modified.
                    </p>
                    <div class="row g-2 mb-4">
                        <div class="col-6 col-sm-3">
                            <div class="p-2 py-3 rounded-3 text-center border" style="background-color: var(--table-header);">
                                <div class="fs-4 fw-bold text-emerald" id="modalAnsweredCount"><?php echo $answered_count; ?></div>
                                <small class="text-muted fw-bold">Answered</small>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <div class="p-2 py-3 rounded-3 text-center border" style="background-color: var(--table-header);">
                                <div class="fs-4 fw-bold text-danger" id="modalUnansweredCount"><?php echo $unanswered_count; ?></div>
                                <small class="text-muted fw-bold">Unanswered</small>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <div class="p-2 py-3 rounded-3 text-center border" style="background-color: var(--table-header);">
                                <div class="fs-4 fw-bold text-warning" id="modalReviewCount"><?php echo $review_count; ?></div>
                                <small class="text-muted fw-bold">In Review</small>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <div class="p-2 py-3 rounded-3 text-center border" style="background-color: var(--table-header);">
                                <div class="fs-4 fw-bold" style="color: #f97316;" id="modalTimedOutCount"><?php echo $expired_count; ?></div>
                                <small class="text-muted fw-bold">Timed Out</small>
                            </div>
                        </div>
                    </div>
                    <div class="alert alert-warning border-0 small mb-0 d-flex align-items-center gap-2 rounded-3">
                        <i class="bi bi-exclamation-triangle-fill fs-5 flex-shrink-0"></i>
                        <span>Are you ready to finalize? Remaining examination time will be closed immediately.</span>
                    </div>
                </div>
                <div class="modal-footer border-0 px-4 pb-4">
                    <button type="button" class="btn btn-outline-secondary px-4 fw-bold" data-bs-dismiss="modal">Return to Exam</button>
                    <button type="button" onclick="executeFinalSubmission()" class="btn btn-emerald px-4 fw-bold shadow-sm">
                        <i class="bi bi-check-circle-fill me-1"></i> Yes, Submit Exam Now
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <script>
        const isPreview = <?php echo $is_preview ? 'true' : 'false'; ?>;
        const examId = <?php echo $exam_id; ?>;
        const totalQuestions = <?php echo $total_questions; ?>;
        const currentQIndex = <?php echo $current_index; ?>;
        const currentQId = <?php echo $current_q_id; ?>;
        const isIndividualTimer = <?php echo $is_individual_timer ? 'true' : 'false'; ?>;
        const totalExamDuration = <?php echo $total_exam_seconds; ?>;
        // Timer mode configuration (the server enforces it; the page only displays it)
        const timerPolicy = <?php echo $timer_policy; ?>;
        const hasQTimer = <?php echo $tp_has_q ? 'true' : 'false'; ?>;
        const hasGlobalTimer = <?php echo $tp_has_global ? 'true' : 'false'; ?>;
        const carryEnabled = <?php echo $tp_carry ? 'true' : 'false'; ?>;
        const carryCap = <?php echo intval($tcfg['cap']); ?>;
        const qBaseSeconds = <?php echo json_encode(array_values($tp_q_base_list)); ?>;
        const secondsPerQuestion = qBaseSeconds[currentQIndex] || 0;
        
        // ISOLATED TIMERS: Global timer is absolute, never modified by Q-Timer
        let qAllowed = <?php echo $tp_has_q ? intval($tp_snap['q_allowed']) : 0; ?>;
        let qTime = <?php echo $tp_has_q ? intval($tp_snap['q_remaining']) : 0; ?>;
        let globalTimeLeft = <?php echo $tp_has_global ? intval($tp_snap['global_remaining']) : 0; ?>;
        let bankedTimeSeconds = <?php echo intval($tp_snap['carry_in']); ?>;
        let qElapsed = <?php echo $tp_has_q ? max(0, intval($tp_snap['q_allowed']) - intval($tp_snap['q_remaining'])) : 0; ?>;
        // Legacy alias — kept for backward compat in form submission
        let totalTime = globalTimeLeft;
        let globalTimerStartValue = globalTimeLeft; // snapshot at page load
        let isSubmitting = false;
        let violationCount = 0;
        
        // Question IDs map for telemetry
        const questionIds = [<?php echo implode(',', array_map(function($q){ return $q['question_id']; }, $questions)); ?>];
        const maxViolations = 3;
        // Warning switch: off = no warning shown and no violation recorded (global admin switch AND this exam's switch)
        const violationDetection = <?php echo $violation_detection_on ? 'true' : 'false'; ?>;
        const qTypes = <?php echo json_encode($cx_types); ?>;
        const answeredMap = <?php echo json_encode((object)$answered_ids); ?>;

        // ==========================================
        // NON-BLOCKING PROCTORING TOAST SYSTEM
        // ==========================================
        function showProctorToast(title, detail, isCritical) {
            const container = document.getElementById('proctorToastContainer');
            if (!container) return;

            const toast = document.createElement('div');
            toast.className = 'proctor-toast' + (isCritical ? ' critical' : '');
            toast.innerHTML = `
                <span class="toast-icon">${isCritical ? '🔴' : '⚠️'}</span>
                <div class="toast-body">
                    <div class="toast-title">${title}</div>
                    <div class="toast-detail">${detail}</div>
                </div>
            `;
            container.appendChild(toast);

            // Auto-remove after animation completes (5.5s)
            setTimeout(function() {
                if (toast.parentNode) toast.parentNode.removeChild(toast);
            }, 5500);

            // Keep max 4 toasts visible
            while (container.children.length > 4) {
                container.removeChild(container.firstChild);
            }
        }

        // ==========================================
        // WEBRTC PROCTORING
        // ==========================================
        const webcamProctoring = <?php echo intval($exam['webcam_proctoring'] ?? 0); ?>;
        if (webcamProctoring && !isPreview) {
            const video = document.getElementById('webcamStream');
            const canvas = document.getElementById('snapshotCanvas');
            
            navigator.mediaDevices.getUserMedia({ video: true })
                .then(stream => {
                    video.srcObject = stream;
                    video.style.display = 'block';
                    
                    // Take random snapshots every 3-5 mins
                    function scheduleNextSnapshot() {
                        const randomInterval = Math.floor(Math.random() * (300000 - 180000 + 1) + 180000);
                        setTimeout(() => {
                            takeSnapshot();
                            scheduleNextSnapshot();
                        }, randomInterval);
                    }
                    
                    // Pre-exam selfie could also be triggered here
                    setTimeout(takeSnapshot, 2000); 
                    scheduleNextSnapshot();
                })
                .catch(err => {
                    alert("Webcam access is strictly required for this examination. Please allow camera access and reload.");
                });
                
            function takeSnapshot() {
                if (!video.srcObject) return;
                canvas.width = video.videoWidth;
                canvas.height = video.videoHeight;
                canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
                const imageData = canvas.toDataURL('image/jpeg', 0.6);
                
                let fd = new FormData();
                fd.append('proctor_snapshot', '1');
                fd.append('image_data', imageData);
                
                fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: fd })
                .then(r => r.json())
                .catch(e => console.error(e));
            }
        }

        // Interactive MCQ Option Selection
        let activeIndex = <?php echo $current_index; ?>;
        const examStartedFlag = <?php echo $show_instructions ? 'false' : 'true'; ?>;
        let examStarted = examStartedFlag;
        
        <?php if ($show_instructions): ?>
        let instrTimeLeft = 5;
        const countdownEl = document.getElementById('countdown');
        const startBtn = document.getElementById('startBtn');
        const agreeCheck = document.getElementById('agreeCheck');
        const timerAlert = document.getElementById('timerAlert');

        const instrTimer = setInterval(() => {
            instrTimeLeft--;
            if (countdownEl) countdownEl.textContent = instrTimeLeft;
            if (instrTimeLeft <= 0) {
                clearInterval(instrTimer);
                if (timerAlert) {
                    timerAlert.className = "alert alert-success text-center fw-bold mb-4 py-3 border-0";
                    timerAlert.textContent = "You may now check the agreement box and launch your assessment.";
                }
                if (agreeCheck) agreeCheck.disabled = false;
            }
        }, 1000);

        if (agreeCheck) {
            agreeCheck.addEventListener('change', function() {
                if (startBtn) startBtn.disabled = !(this.checked && instrTimeLeft <= 0);
            });
        }
        <?php endif; ?>

        function selectOption(index, qId, optKey, element) {
            answeredMap[qId] = true;
            const container = document.getElementById('optionsContainer_' + index);
            container.querySelectorAll('.option-card').forEach(card => {
                card.classList.remove('selected');
                card.querySelector('.check-icon')?.classList.add('d-none');
                const radio = card.querySelector('input[type="radio"]');
                if(radio) radio.checked = false;
            });

            element.classList.add('selected');
            element.querySelector('.check-icon')?.classList.remove('d-none');
            const radio = element.querySelector('input[type="radio"]');
            radio.checked = true;

            let formData = new FormData();
            formData.append('ajax_save', '1');
            formData.append('exam_id', examId);
            formData.append('question_id', qId);
            formData.append('selected_option', optKey);
            formData.append('client_time_left', globalTimeLeft);

            sendTelemetryWithRetry('take_exam.php?exam_id=' + examId, formData, 2).then(d => {
                if (d && d.status === 'expired') {
                    // Time for this question (or the exam) was already over: the server refused to store the answer
                    answeredMap[qId] = false;
                    showProctorToast('Answer not saved', 'The time for this question had already expired.', false);
                    element.classList.remove('selected');
                    element.querySelector('.check-icon')?.classList.add('d-none');
                    const rd = element.querySelector('input[type="radio"]');
                    if (rd) rd.checked = false;
                    return;
                }
                const syncEl = document.getElementById('saveSyncIndicator');
                if (syncEl) syncEl.style.opacity = '1';
                const palBtn = document.getElementById('palBtn_' + qId);
                if (palBtn && !palBtn.classList.contains('pal-review')) {
                    palBtn.className = 'pal-btn pal-answered' + (activeIndex === index ? ' pal-current' : '');
                }
            }).catch(e => {});

            // Enable Next button in Individual Timer mode once answered
            if (isIndividualTimer) {
                const nextBtn = document.getElementById('btnNext_' + index);
                if (nextBtn) {
                    nextBtn.disabled = false;
                    nextBtn.classList.remove('btn-next-disabled');
                }
            }

            // Fire telemetry sync on every answer click immediately
            syncTelemetry('answer_selected');
        }

        // ==========================================
        // QUESTION TYPES: answer widgets, saving, calculator
        // ==========================================
        const LETTER_TYPES = ['mcq', 'tf', 'pseudocode', 'image'];
        const cxPending = {};
        function isAnsweredIdx(i) { return !!answeredMap[questionIds[i]]; }

        // Read the current answer of a widget. null = nothing answered.
        function cxCollect(root) {
            const type = root.dataset.type;
            const out = [];
            let any = false;
            if (type === 'msq') {
                root.querySelectorAll('.cx-msq-card.selected').forEach(function (c) { out.push(c.dataset.i); });
                return out.length ? out : null;
            }
            if (type === 'fib') {
                root.querySelectorAll('.cx-blank').forEach(function (i) { out.push(i.value); if (i.value.trim() !== '') any = true; });
                return any ? out : null;
            }
            if (type === 'match') {
                root.querySelectorAll('.cx-slot').forEach(function (s) {
                    const c = s.querySelector('.cx-chip');
                    const t = c ? c.dataset.txt : '';
                    out.push(t);
                    if (t) any = true;
                });
                return any ? out : null;
            }
            if (type === 'order') {
                root.querySelectorAll('.cx-order li').forEach(function (li) { out.push(li.dataset.txt); });
                return out;
            }
            const f = root.querySelector('.cx-field');
            if (!f || f.value.trim() === '') return null;
            return [f.value];
        }

        function cxLock(index) {
            const root = document.getElementById('cxAns_' + index);
            if (!root) return;
            root.classList.add('cx-locked');
            root.querySelectorAll('input, textarea, button').forEach(function (e) { e.disabled = true; });
        }

        // Save the answer of a non single-letter question (empty answer = cleared)
        function cxSave(index, qId, val) {
            const empty = (val === null);
            answeredMap[qId] = !empty;
            const fd = new FormData();
            fd.append('ajax_save', '1');
            fd.append('exam_id', examId);
            fd.append('question_id', qId);
            fd.append('answer_json', JSON.stringify(empty ? [] : val));
            fd.append('client_time_left', globalTimeLeft);

            const nextBtn = document.getElementById('btnNext_' + index);
            if (isIndividualTimer && nextBtn) {
                nextBtn.disabled = empty;
                nextBtn.classList.toggle('btn-next-disabled', empty);
            }
            const palBtn = document.getElementById('palBtn_' + qId);
            if (palBtn && !palBtn.classList.contains('pal-review')) {
                palBtn.className = 'pal-btn ' + (empty ? 'pal-visited' : 'pal-answered') + (activeIndex === index ? ' pal-current' : '');
            }
            return sendTelemetryWithRetry('take_exam.php?exam_id=' + examId, fd, 2).then(function (d) {
                if (d && d.status === 'expired') {
                    showProctorToast('Answer not saved', 'The time for this question had already expired.', false);
                    cxLock(index);
                    return;
                }
                const syncEl = document.getElementById('saveSyncIndicator');
                if (syncEl) syncEl.style.opacity = '1';
                syncTelemetry('answer_selected');
            }).catch(function () {});
        }

        function cxChanged(el, immediate) {
            const root = el.closest('.cx-answer');
            if (!root) return;
            const index = parseInt(root.dataset.index, 10);
            const qId = parseInt(root.dataset.qid, 10);
            const run = function () { delete cxPending[qId]; return cxSave(index, qId, cxCollect(root)); };
            if (cxPending[qId]) clearTimeout(cxPending[qId].t);
            if (immediate) { delete cxPending[qId]; run(); return; }
            cxPending[qId] = { run: run, t: setTimeout(run, 500) };
        }

        // Sends every answer that is still waiting in the typing delay. Returns a Promise.
        function cxFlushAll() {
            const ps = [];
            Object.keys(cxPending).forEach(function (k) {
                const p = cxPending[k];
                if (!p) return;
                clearTimeout(p.t);
                ps.push(p.run());
            });
            return Promise.all(ps);
        }

        function cxRefresh(el) {
            const root = el.closest('.cx-answer');
            if (!root) return;
            if (el.classList.contains('cx-code-ta')) {
                const g = el.parentNode.querySelector('.cx-gutter');
                if (g) {
                    const n = el.value.split('\n').length;
                    let s = '';
                    for (let i = 1; i <= n; i++) s += i + '\n';
                    g.textContent = s;
                    g.scrollTop = el.scrollTop;
                }
            }
            const wc = root.querySelector('.cx-wc');
            if (wc) { const t = el.value.trim(); wc.textContent = t ? t.split(/\s+/).length : 0; }
        }
        function cxInput(el) { cxRefresh(el); cxChanged(el, false); }
        function cxBlur(el) {
            const root = el.closest('.cx-answer');
            if (root && cxPending[root.dataset.qid]) cxChanged(el, true);
        }

        function cxCodeKey(e, ta) {
            if (e.key === 'Escape') { ta._esc = true; return; }
            if (e.key === 'Tab' && !e.shiftKey) {
                if (ta._esc) { ta._esc = false; return; }
                e.preventDefault();
                ta.setRangeText('    ', ta.selectionStart, ta.selectionEnd, 'end');
                cxInput(ta);
            }
        }

        function cxToggleMsq(card) {
            const root = card.closest('.cx-answer');
            if (!root || root.classList.contains('cx-locked')) return;
            card.classList.toggle('selected');
            const ic = card.querySelector('.check-icon');
            if (ic) ic.classList.toggle('d-none', !card.classList.contains('selected'));
            cxChanged(card, true);
        }

        // ---- Match the following ----
        let cxDragEl = null, cxSelChip = null;
        function cxSlotRefresh(root) {
            root.querySelectorAll('.cx-slot').forEach(function (s) { s.classList.toggle('filled', !!s.querySelector('.cx-chip')); });
        }
        function cxPlace(root, chip, slot) {
            const old = slot.querySelector('.cx-chip');
            if (old && old !== chip) root.querySelector('.cx-bank').appendChild(old);
            slot.appendChild(chip);
            chip.classList.remove('sel', 'drag');
            cxSelChip = null;
            cxSlotRefresh(root);
            cxChanged(root, true);
        }
        function cxUnplace(root, chip) {
            root.querySelector('.cx-bank').appendChild(chip);
            chip.classList.remove('sel', 'drag');
            cxSelChip = null;
            cxSlotRefresh(root);
            cxChanged(root, true);
        }
        function cxActiveRoot(el) {
            const root = el && el.closest ? el.closest('.cx-answer') : null;
            return (root && !root.classList.contains('cx-locked')) ? root : null;
        }

        document.addEventListener('dragstart', function (e) {
            const chip = e.target.closest ? e.target.closest('.cx-chip') : null;
            const li = e.target.closest ? e.target.closest('.cx-order li') : null;
            const el = chip || li;
            if (!el || !cxActiveRoot(el)) return;
            cxDragEl = el;
            el.classList.add('drag');
            if (e.dataTransfer) { e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', 'x'); } catch (_) {} }
        });
        document.addEventListener('dragend', function () {
            if (!cxDragEl) return;
            const el = cxDragEl;
            cxDragEl = null;
            el.classList.remove('drag');
            document.querySelectorAll('.cx-slot.over, .cx-bank.over').forEach(function (n) { n.classList.remove('over'); });
            if (el.tagName === 'LI') cxChanged(el, true);
        });
        document.addEventListener('dragover', function (e) {
            if (!cxDragEl || !e.target.closest) return;
            const root = cxActiveRoot(cxDragEl);
            if (!root) return;
            if (cxDragEl.classList.contains('cx-chip')) {
                const tgt = e.target.closest('.cx-slot, .cx-bank');
                if (tgt && root.contains(tgt)) {
                    e.preventDefault();
                    document.querySelectorAll('.cx-slot.over, .cx-bank.over').forEach(function (n) { if (n !== tgt) n.classList.remove('over'); });
                    tgt.classList.add('over');
                }
            } else {
                const li = e.target.closest('.cx-order li');
                if (li && li !== cxDragEl && li.parentNode === cxDragEl.parentNode) {
                    e.preventDefault();
                    const r = li.getBoundingClientRect();
                    li.parentNode.insertBefore(cxDragEl, (e.clientY - r.top) > r.height / 2 ? li.nextSibling : li);
                }
            }
        });
        document.addEventListener('drop', function (e) {
            if (!cxDragEl || !cxDragEl.classList.contains('cx-chip') || !e.target.closest) return;
            const root = cxActiveRoot(cxDragEl);
            const tgt = e.target.closest('.cx-slot, .cx-bank');
            if (!root || !tgt || !root.contains(tgt)) return;
            e.preventDefault();
            const chip = cxDragEl;
            cxDragEl = null;
            document.querySelectorAll('.cx-slot.over, .cx-bank.over').forEach(function (n) { n.classList.remove('over'); });
            if (tgt.classList.contains('cx-slot')) cxPlace(root, chip, tgt); else cxUnplace(root, chip);
        });
        // Tap / click alternative (touch screens have no HTML5 drag and drop)
        document.addEventListener('click', function (e) {
            if (!e.target.closest) return;
            const chip = e.target.closest('.cx-chip');
            const slot = e.target.closest('.cx-slot');
            const root = cxActiveRoot(chip || slot);
            if (!root) return;
            if (chip) {
                if (chip.parentNode.classList.contains('cx-slot')) { cxUnplace(root, chip); return; }
                if (cxSelChip && cxSelChip !== chip) cxSelChip.classList.remove('sel');
                chip.classList.toggle('sel');
                cxSelChip = chip.classList.contains('sel') ? chip : null;
            } else if (slot && cxSelChip && root.contains(cxSelChip)) {
                cxPlace(root, cxSelChip, slot);
            }
        });

        // ---- Arrange in correct order ----
        function cxMoveItem(btn, dir) {
            const li = btn.closest('li');
            const root = li ? cxActiveRoot(li) : null;
            if (!root) return;
            if (dir < 0 && li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling);
            else if (dir > 0 && li.nextElementSibling) li.parentNode.insertBefore(li.nextElementSibling, li);
            else return;
            cxChanged(li, true);
        }

        // "Reset Answer" for the new types (the server call is made by clearResponse)
        function cxResetWidget(index) {
            const root = document.getElementById('cxAns_' + index);
            if (!root) return;
            const t = root.dataset.type;
            delete cxPending[root.dataset.qid];
            if (t === 'msq') {
                root.querySelectorAll('.cx-msq-card').forEach(function (c) {
                    c.classList.remove('selected');
                    const ic = c.querySelector('.check-icon'); if (ic) ic.classList.add('d-none');
                });
            } else if (t === 'fib') {
                root.querySelectorAll('.cx-blank').forEach(function (i) { i.value = ''; });
            } else if (t === 'match') {
                root.querySelectorAll('.cx-slot .cx-chip').forEach(function (c) { root.querySelector('.cx-bank').appendChild(c); });
                cxSlotRefresh(root);
            } else if (t === 'order') {
                const ol = root.querySelector('.cx-order');
                Array.from(ol.children).sort(function (a, b) { return a.dataset.pos - b.dataset.pos; }).forEach(function (li) { ol.appendChild(li); });
            } else {
                const f = root.querySelector('.cx-field');
                if (f) { f.value = f.dataset.starter || ''; cxRefresh(f); }
            }
        }

        // ---- Calculator (numerical questions, when the teacher enabled it) ----
        let cxCalcDeg = true;
        function cxToggleCalc() {
            const c = document.getElementById('cxCalc');
            if (!c) return;
            const show = (c.style.display === 'none' || !c.style.display);
            c.style.display = show ? 'block' : 'none';
            if (show) { const i = document.getElementById('cxCalcIn'); if (i) i.focus(); }
        }
        function cxOnQuestionChange(index) {
            const c = document.getElementById('cxCalc');
            if (c && qTypes[index] !== 'numerical') c.style.display = 'none';
        }
        function cxCalcToggleMode() {
            cxCalcDeg = !cxCalcDeg;
            const b = document.getElementById('cxCalcMode');
            if (b) b.textContent = cxCalcDeg ? 'DEG' : 'RAD';
        }
        function cxCalcParse(src) {
            const s = src.replace(/×/g, '*').replace(/÷/g, '/').replace(/−/g, '-').replace(/\s+/g, '').toLowerCase();
            let i = 0;
            function num() {
                const m = /^(\d+\.?\d*|\.\d+)(e[+-]?\d+)?/.exec(s.slice(i));
                if (!m) throw new Error('num');
                i += m[0].length;
                return parseFloat(m[0]);
            }
            function primary() {
                if (s[i] === '(') {
                    i++;
                    const v = expr();
                    if (s[i] !== ')') throw new Error(')');
                    i++;
                    return v;
                }
                const m = /^[a-z]+/.exec(s.slice(i));
                if (m) {
                    const name = m[0];
                    i += name.length;
                    if (name === 'pi') return Math.PI;
                    if (name === 'e') return Math.E;
                    if (s[i] !== '(') throw new Error('fn');
                    i++;
                    const a = expr();
                    if (s[i] !== ')') throw new Error(')');
                    i++;
                    const r = cxCalcDeg ? Math.PI / 180 : 1;
                    switch (name) {
                        case 'sqrt': return Math.sqrt(a);
                        case 'sin': return Math.sin(a * r);
                        case 'cos': return Math.cos(a * r);
                        case 'tan': return Math.tan(a * r);
                        case 'log': return Math.log10(a);
                        case 'ln': return Math.log(a);
                        case 'abs': return Math.abs(a);
                        default: throw new Error('fn');
                    }
                }
                return num();
            }
            function power() {
                const b = primary();
                if (s[i] === '^') { i++; return Math.pow(b, unary()); }
                return b;
            }
            function unary() {
                if (s[i] === '-') { i++; return -unary(); }
                if (s[i] === '+') { i++; return unary(); }
                return power();
            }
            function term() {
                let v = unary();
                while (s[i] === '*' || s[i] === '/') { const o = s[i++]; const r = unary(); v = (o === '*') ? v * r : v / r; }
                return v;
            }
            function expr() {
                let v = term();
                while (s[i] === '+' || s[i] === '-') { const o = s[i++]; const r = term(); v = (o === '+') ? v + r : v - r; }
                return v;
            }
            const v = expr();
            if (i !== s.length) throw new Error('end');
            return v;
        }
        function cxCalcKey(v) {
            const inp = document.getElementById('cxCalcIn');
            const res = document.getElementById('cxCalcRes');
            if (!inp || !res) return;
            if (v === 'C') { inp.value = ''; res.textContent = ''; }
            else if (v === 'BS') { inp.value = inp.value.slice(0, -1); }
            else if (v === '=') {
                try {
                    const r = cxCalcParse(inp.value);
                    if (!isFinite(r)) throw new Error('inf');
                    const out = String(parseFloat(r.toPrecision(12)));
                    res.textContent = out;
                    inp.value = out;
                } catch (e) { res.textContent = 'Error'; }
            } else { inp.value += v; }
            inp.focus();
        }
        (function () {
            const head = document.getElementById('cxCalcHead');
            const box = document.getElementById('cxCalc');
            if (!head || !box) return;
            let dx = 0, dy = 0, drag = false;
            head.addEventListener('mousedown', function (e) {
                if (e.target.tagName === 'BUTTON') return;
                drag = true;
                const r = box.getBoundingClientRect();
                dx = e.clientX - r.left; dy = e.clientY - r.top;
                e.preventDefault();
            });
            document.addEventListener('mousemove', function (e) {
                if (!drag) return;
                box.style.left = Math.max(0, Math.min(window.innerWidth - 60, e.clientX - dx)) + 'px';
                box.style.top = Math.max(0, Math.min(window.innerHeight - 40, e.clientY - dy)) + 'px';
                box.style.right = 'auto';
            });
            document.addEventListener('mouseup', function () { drag = false; });
        })();
        // Show correct line numbers / word counts for answers restored after a reload
        document.querySelectorAll('.cx-field').forEach(function (f) { cxRefresh(f); });

        function setReviewBtn(index, marked) {
            const b = document.getElementById('btnReview_' + index);
            if (b) b.innerHTML = '<i class="bi bi-bookmark-star me-1"></i> ' + (marked ? 'Unmark Review' : 'Mark for Review');
        }

        function clearResponse(index, qId) {
            const wasAns = !!answeredMap[qId];
            answeredMap[qId] = false;
            if (LETTER_TYPES.indexOf(qTypes[index]) === -1) { cxResetWidget(index); }
            const container = document.getElementById('optionsContainer_' + index) || document.createElement('div');
            const prevCard = container.querySelector('.option-card.selected');
            container.querySelectorAll('.option-card').forEach(card => {
                card.classList.remove('selected');
                card.querySelector('.check-icon')?.classList.add('d-none');
                const radio = card.querySelector('input[type="radio"]');
                if(radio) radio.checked = false;
            });

            let formData = new FormData();
            formData.append('ajax_update_state', '1');
            formData.append('action', 'clear_response');
            formData.append('question_id', qId);
            formData.append('client_time_left', globalTimeLeft);

            fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: formData }).then(r=>r.json()).then(d=>{
                if (d && d.status === 'expired') {
                    // Too late: the server kept the answer, so show it again
                    showProctorToast('Answer kept', 'The time for this question had already expired.', false);
                    answeredMap[qId] = wasAns;
                    if (prevCard) {
                        prevCard.classList.add('selected');
                        prevCard.querySelector('.check-icon')?.classList.remove('d-none');
                        const rd = prevCard.querySelector('input[type="radio"]');
                        if (rd) rd.checked = true;
                    }
                    return;
                }
                const palBtn = document.getElementById('palBtn_' + qId);
                const newState = (d && d.new_state === 'review') ? 'review' : 'visited';
                if (palBtn) palBtn.className = 'pal-btn pal-' + newState + (activeIndex === index ? ' pal-current' : '');
                setReviewBtn(index, newState === 'review');
            });
        }

        let reviewBusy = false;
        function toggleReview(index, qId) {
            if (reviewBusy) return;           // ignore double clicks while the server is answering
            reviewBusy = true;
            let formData = new FormData();
            formData.append('ajax_update_state', '1');
            formData.append('action', 'toggle_review');
            formData.append('question_id', qId);
            formData.append('client_time_left', globalTimeLeft);

            fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: formData }).then(r=>r.json()).then(d=>{
                if (!d || d.status !== 'success') return;
                const palBtn = document.getElementById('palBtn_' + qId);
                // new_state is review / answered / visited; an answered question keeps its green tile when un-marked
                if (palBtn) palBtn.className = 'pal-btn pal-' + d.new_state + (activeIndex === index ? ' pal-current' : '');
                setReviewBtn(index, d.new_state === 'review');
            }).catch(()=>{}).finally(()=>{ reviewBusy = false; });
        }

        function jumpTo(index) {
            cxFlushAll();
            <?php if ($tp_has_q): ?>
            if (index < activeIndex) return;
            // In individual mode, check if current question has an answer before allowing manual navigation
            const hasAnswer = isAnsweredIdx(activeIndex);
            // Only block if user manually clicks (not auto-forwarded by timeout)
            if (!hasAnswer && !window._autoForwarding && index > activeIndex) {
                // Don't allow skipping without answering
                return;
            }

            // Provisional carry-forward (the server recalculates it right after and corrects the clocks)
            const wasTimeout = !!window._autoForwarding;
            let bonus = (carryEnabled && hasAnswer && !wasTimeout) ? Math.min(Math.max(0, qTime), carryCap) : 0;
            <?php endif; ?>
            
            cxOnQuestionChange(index);
            document.getElementById('qContainer_' + activeIndex).style.display = 'none';
            const nextContainer = document.getElementById('qContainer_' + index);
            if (nextContainer) nextContainer.style.display = 'flex';
            const nextScrollBody = document.getElementById('qScrollBody_' + index);
            if (nextScrollBody) nextScrollBody.scrollTop = 0;
            
            const oldPal = document.querySelector('.pal-current');
            if (oldPal) oldPal.classList.remove('pal-current');
            
            const newPalBtn = document.querySelectorAll('.pal-btn')[index];
            if (newPalBtn) {
                newPalBtn.classList.add('pal-current');
                newPalBtn.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                if (newPalBtn.classList.contains('pal-unanswered')) {
                    const qId = newPalBtn.id.split('_')[1];
                    let formData = new FormData();
                    formData.append('ajax_update_state', '1');
                    formData.append('action', 'visited');
                    formData.append('question_id', qId);
                    fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: formData }).then(r=>r.json()).then(d=>{
                        if (d.new_state === 'visited') {
                            newPalBtn.classList.remove('pal-unanswered');
                            newPalBtn.classList.add('pal-visited');
                        }
                    });
                }
            }
            
            activeIndex = index;
            window._autoForwarding = false;
            <?php if ($tp_has_q): ?>
            // Reset Q-Timer for the new question (base time of THAT question + carried bonus)
            qAllowed = (qBaseSeconds[index] || 0) + bonus;
            qTime = qAllowed;
            if (hasGlobalTimer) qTime = Math.min(qTime, Math.max(0, globalTimeLeft));
            bankedTimeSeconds = bonus;
            if (qTimerDisplay) qTimerDisplay.className = "fw-bold fs-6 text-emerald";
            if (!window._skipServerAdvance) timerAdvance(index, wasTimeout ? 'timeout' : 'next');
            <?php endif; ?>
            qElapsed = 0;
            
            // Immediately sync question navigation to server
            syncTelemetry('question_change');
            
            document.getElementById('examContentWrap').scrollIntoView({ behavior: 'smooth' });
        }
        
        // Auto-forwarding flag for timeout-based navigation
        window._autoForwarding = false;

        // ==========================================
        // COMPLETELY ISOLATED DUAL TIMER ENGINE
        // Global Timer: absolute countdown, NEVER reset/incremented
        // Q-Timer: per-question, resets on navigation
        // ==========================================
        const qTimerDisplay = document.getElementById('qTimer');
        const totalTimerDisplay = document.getElementById('totalTimer');

        const timerInterval = setInterval(() => {
            if (isSubmitting || !examStarted) return;

            // Decrement Q-Timer independently
            if (hasQTimer) qTime--;
            qElapsed++;
            
            // Decrement Global Timer independently — ABSOLUTE countdown
            if (hasGlobalTimer) globalTimeLeft--;
            totalTime = globalTimeLeft; // keep legacy alias in sync

            // Update Per-Question Timer display
            let qMin = Math.floor(Math.max(0, qTime) / 60);
            let qSec = Math.max(0, qTime) % 60;
            if (qTimerDisplay) {
                qTimerDisplay.textContent = (qMin < 10 ? '0' : '') + qMin + ':' + (qSec < 10 ? '0' : '') + qSec;
                if (qTime <= 10 && qTime > 0) {
                    qTimerDisplay.className = "fw-bold fs-6 text-danger timer-blink";
                } else if (qTime > 10) {
                    qTimerDisplay.className = "fw-bold fs-6 text-emerald";
                }
            }

            // Update Global Countdown Timer display — strictly independent
            let tHrs = Math.floor(Math.max(0, globalTimeLeft) / 3600);
            let tMin = Math.floor((Math.max(0, globalTimeLeft) % 3600) / 60);
            let tSec = Math.max(0, globalTimeLeft) % 60;
            if (totalTimerDisplay) {
                totalTimerDisplay.textContent = (tHrs < 10 ? '0' : '') + tHrs + ':' + (tMin < 10 ? '0' : '') + tMin + ':' + (tSec < 10 ? '0' : '') + tSec;
                if (hasGlobalTimer && globalTimeLeft <= 300) {
                    totalTimerDisplay.className = "fw-bold fs-6 text-danger timer-blink";
                }
            }
            // Final 5 minutes of the global timer: questions that still need an answer blink in the palette
            const palGrid = document.getElementById('paletteTilesGrid');
            if (palGrid) palGrid.classList.toggle('final-minutes', hasGlobalTimer && globalTimeLeft > 0 && globalTimeLeft <= 300);

            // Update hidden form field for server sync
            const timeField = document.getElementById('clientTimeLeft');
            if (timeField) timeField.value = globalTimeLeft;

            // Auto advance on question timeout (Individual Timer Mode)
            <?php if ($tp_has_q): ?>
            if (qTime <= 0) {
                const currPal = document.querySelectorAll('.pal-btn')[activeIndex];
                // Check if the question was already answered
                const wasAnswered = isAnsweredIdx(activeIndex);
                
                // Mark as expired (orange) ONLY if unanswered
                if (!wasAnswered && currPal) {
                    currPal.className = 'pal-btn pal-expired' + ' pal-current';
                }
                
                const qId = currPal ? currPal.id.split('_')[1] : null;
                if (qId && !wasAnswered) {
                    let fd = new FormData();
                    fd.append('ajax_update_state', '1');
                    fd.append('action', 'timeout');
                    fd.append('question_id', qId);
                    fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: fd });
                }

                // Force-forward to next question
                if (activeIndex < totalQuestions - 1) {
                    window._autoForwarding = true;
                    jumpTo(activeIndex + 1);
                } else {
                    clearInterval(timerInterval);
                    executeFinalSubmission();
                }
            }
            <?php endif; ?>

            // Auto submit on GLOBAL time expiration
            if (hasGlobalTimer && globalTimeLeft <= 0) {
                clearInterval(timerInterval);
                executeFinalSubmission();
            }
        }, 1000);

        // ==========================================
        // SERVER-AUTHORITATIVE TIMER SYNC
        // The server owns the deadlines; the page counts down locally and is corrected by every response.
        // ==========================================
        function applyTimerSnapshot(d) {
            if (!d || d.status !== 'ok') return;
            if (hasQTimer && d.q_remaining !== null && d.q_remaining !== undefined) {
                qTime = d.q_remaining;
                qAllowed = d.q_allowed;
            }
            if (hasGlobalTimer && d.global_remaining !== null && d.global_remaining !== undefined) {
                globalTimeLeft = d.global_remaining;
                totalTime = globalTimeLeft;
            }
            bankedTimeSeconds = d.carry_in || 0;
            if (d.finished && !isSubmitting) {
                executeFinalSubmission();
                return;
            }
            // The server moved on (a question timed out while this page was not ticking): follow it
            if (hasQTimer && typeof d.q_index === 'number' && d.q_index > activeIndex) {
                window._autoForwarding = true;
                window._skipServerAdvance = true;
                jumpTo(d.q_index);
                window._skipServerAdvance = false;
                qTime = d.q_remaining;
                qAllowed = d.q_allowed;
            }
        }

        function timerPost(action, extra) {
            const fd = new FormData();
            fd.append('ajax_timer', '1');
            fd.append('timer_action', action);
            Object.keys(extra || {}).forEach(k => fd.append(k, extra[k]));
            return fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: fd, cache: 'no-store' })
                .then(r => r.json())
                .then(applyTimerSnapshot)
                .catch(() => {});
        }

        function timerAdvance(index, reason) {
            if (!hasQTimer) return;
            timerPost('advance', { to_index: index, reason: reason });
        }

        function timerBegin() {
            if (!hasQTimer && !hasGlobalTimer) return;
            timerPost('begin', {});
        }

        // Re-sync with the server every 10 seconds (corrects drift, catches timeouts that happened while the tab was throttled)
        setInterval(function () {
            if (examStarted && !isSubmitting && (hasQTimer || hasGlobalTimer)) timerPost('sync', {});
        }, 10000);

        function openSubmitModal() {
            let answered = document.querySelectorAll('.pal-btn.pal-answered').length;
            let expired  = document.querySelectorAll('.pal-btn.pal-expired').length;
            let review   = document.querySelectorAll('.pal-btn.pal-review').length;
            let total    = totalQuestions;
            let unanswered = Math.max(0, total - answered - expired - review);
            
            document.getElementById('modalAnsweredCount').textContent = answered;
            document.getElementById('modalUnansweredCount').textContent = unanswered;
            document.getElementById('modalReviewCount').textContent = review;
            const timedOutEl = document.getElementById('modalTimedOutCount');
            if (timedOutEl) timedOutEl.textContent = expired;

            // Global Mode: Strict unanswered warning intercept
            if (!isIndividualTimer && unanswered > 0) {
                const confirmed = confirm(
                    '⚠️ Warning: You have ' + unanswered + ' unanswered question' + (unanswered > 1 ? 's' : '') + '.\n\n' +
                    'Unanswered questions will be scored as 0 marks.\n\n' +
                    'Are you sure you want to submit your exam now?'
                );
                if (!confirmed) return;
            }

            const modal = new bootstrap.Modal(document.getElementById('submitConfirmModal'));
            modal.show();
        }

        function executeFinalSubmission() {
            if (isSubmitting) return;
            isSubmitting = true;
            // send answers still waiting in the typing delay (max 1.5 s) before leaving the page
            const go = function () { cxSubmitNow(); };
            Promise.race([cxFlushAll(), new Promise(function (r) { setTimeout(r, 1500); })]).then(go, go);
        }

        function cxSubmitNow() {
            document.getElementById('clientTimeLeft').value = globalTimeLeft;
            document.getElementById('formAction').value = 'finish';

            let formData = new FormData();
            formData.append('exam_id', examId);
            formData.append('current_question', activeIndex + 1);
            formData.append('current_question_id', questionIds[activeIndex] || currentQId);
            formData.append('answered_count', document.querySelectorAll('.pal-btn.pal-answered').length);
            formData.append('unanswered_count', Math.max(0, totalQuestions - document.querySelectorAll('.pal-btn.pal-answered').length));
            formData.append('remaining_count', 0);
            formData.append('remaining_questions', 0);
            formData.append('status', 'Submitted');
            formData.append('action', 'submit');
            fetch('update_live_status.php', { method: 'POST', body: formData }).catch(e => {});

            document.getElementById('questionForm').submit();
        }

        // Robust fetch with automatic retry on network failure
        function sendTelemetryWithRetry(url, formData, retries = 2) {
            return fetch(url, { method: 'POST', body: formData, cache: 'no-store' })
                .then(response => {
                    if (!response.ok) throw new Error('HTTP ' + response.status);
                    return response.json();
                })
                .catch(err => {
                    if (retries > 0) {
                        return new Promise(resolve => {
                            setTimeout(() => {
                                resolve(sendTelemetryWithRetry(url, formData, retries - 1));
                            }, 1000);
                        });
                    }
                    throw err;
                });
        }

        // ==========================================
        // LIVE TELEMETRY SYNC ENGINE
        // Fires: on page load, answer selection, question navigation, every 5s heartbeat
        // ==========================================
        function syncTelemetry(actionName = 'heartbeat') {
            if (isPreview || isSubmitting) return;
            
            const answered = document.querySelectorAll('.pal-btn.pal-answered').length;
            const expired  = document.querySelectorAll('.pal-btn.pal-expired').length;
            // unanswered = everything not answered (timed-out included); remaining = still open
            const unanswered = Math.max(0, totalQuestions - answered);
            const currentQIdNow = questionIds[activeIndex] || currentQId;
            
            let fd = new FormData();
            fd.append('exam_id', examId);
            fd.append('current_question', activeIndex + 1);
            fd.append('current_question_id', currentQIdNow);
            fd.append('current_question_seconds', Math.max(0, qElapsed));
            fd.append('time_spent_q', Math.max(1, qElapsed));
            fd.append('timer_policy', timerPolicy);
            fd.append('q_allowed_seconds', qAllowed);
            fd.append('banked_time_seconds', bankedTimeSeconds);
            fd.append('answered_count', answered);
            fd.append('unanswered_count', unanswered);
            fd.append('remaining_questions', Math.max(0, totalQuestions - answered - expired));
            fd.append('remaining_count', Math.max(0, totalQuestions - answered - expired));
            fd.append('status', 'Attending');
            fd.append('action', actionName);
            
            sendTelemetryWithRetry('update_live_status.php', fd, 2).catch(e => {});
        }

        // Telemetry heartbeat interval: every 5 seconds (with retry on failure)
        let telemetryInterval = null;
        function startTelemetrySync() {
            // Immediate sync on exam start
            syncTelemetry('exam_start');
            // Then every 5 seconds
            telemetryInterval = setInterval(syncTelemetry, 5000);
        }

        // ==========================================
        // LIVE ALERTS FROM ADMIN / TEACHER (checked every 4 seconds)
        // ==========================================
        function chronosEscapeHtml(s) {
            return String(s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
        function showLiveProctorAlert(sender, message) {
            var box = document.createElement('div');
            box.setAttribute('role', 'alertdialog');
            box.style.cssText = 'position:fixed;left:50%;top:16px;transform:translateX(-50%);width:min(92vw,520px);z-index:99999;background:#7f1d1d;color:#fff;border:2px solid #fecaca;border-radius:12px;padding:14px 16px;box-shadow:0 10px 30px rgba(0,0,0,.5);';
            box.innerHTML = '<div style="font-weight:700;margin-bottom:6px;">&#9888; Proctor message from ' + chronosEscapeHtml(sender || 'your examiner') + '</div>' +
                '<div style="margin-bottom:10px;word-break:break-word;">' + chronosEscapeHtml(message) + '</div>' +
                '<button type="button" style="background:#fff;color:#7f1d1d;border:0;border-radius:8px;padding:6px 14px;font-weight:700;cursor:pointer;">I understand</button>';
            box.querySelector('button').addEventListener('click', function () {
                if (box.parentNode) { box.parentNode.removeChild(box); }
            });
            document.body.appendChild(box);
        }
        function pollLiveProctorAlerts() {
            if (isPreview || isSubmitting) { return; }
            fetch('get_proctor_alerts.php?exam_id=' + examId + '&_t=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d || !d.alerts) { return; }
                    d.alerts.forEach(function (a) { showLiveProctorAlert(a.sender, a.message); });
                })
                .catch(function () {});
        }
        setInterval(pollLiveProctorAlerts, 4000);

        // ==========================================
        // NON-INTRUSIVE PROCTORING ENGINE
        // (No fullscreen trap, no blocking overlays)
        // ==========================================

        // 1. Tab Switch & Window Blur Detection (toast-based, non-blocking)
        document.addEventListener('visibilitychange', function() {
            if (document.hidden && !isPreview && !isSubmitting) {
                triggerProctoringViolation('Tab Switch Detected', 'Tab switch recorded — stay on the exam tab.');
            }
        });

        window.addEventListener('blur', function() {
            if (!document.hidden && !isPreview && !isSubmitting) {
                triggerProctoringViolation('Window Focus Lost', 'Window focus lost — please remain focused on the exam screen.');
            }
        });

        // 2. Disable Context Menu, Clipboard & Keyboard Shortcuts
        document.addEventListener('contextmenu', e => e.preventDefault());
        document.addEventListener('copy', e => e.preventDefault());
        document.addEventListener('cut', e => e.preventDefault());
        document.addEventListener('paste', e => e.preventDefault());

        document.addEventListener('keydown', function(e) {
            // Block Ctrl+C, Ctrl+V, Ctrl+X, Ctrl+A, Ctrl+P, Ctrl+S, Ctrl+U, F12, Ctrl+Shift+I/J/C
            if (e.ctrlKey || e.metaKey) {
                const key = e.key.toLowerCase();
                if (['c', 'v', 'x', 'a', 'p', 's', 'u'].includes(key) && !(key === 'a' && e.target && e.target.closest && e.target.closest('.cx-answer, .cx-calc'))) {
                    e.preventDefault();
                    triggerProctoringViolation('Blocked Shortcut', 'Ctrl+' + key.toUpperCase() + ' is disabled during the exam.');
                }
            }
            if (e.key === 'F12' || (e.ctrlKey && e.shiftKey && ['i', 'j', 'c'].includes(e.key.toLowerCase()))) {
                e.preventDefault();
                triggerProctoringViolation('Dev Tools Blocked', 'Developer tools access is restricted during the exam.');
            }
        });

        // 3. Non-Blocking Violation Recorder with Toast Notifications
        function triggerProctoringViolation(type, reason) {
            if (!violationDetection || isSubmitting || isPreview) return;
            violationCount++;

            // Send telemetry to server
            let formData = new FormData();
            formData.append('exam_id', examId);
            formData.append('current_question', currentQIndex + 1);
            formData.append('action', 'violation');
            formData.append('violation_type', type);
            formData.append('violation_reason', reason);
            formData.append('status', 'Malpractice Alert (' + violationCount + '/' + maxViolations + ')');
            sendTelemetryWithRetry('update_live_status.php', formData, 2).catch(e => {});

            // Show non-blocking toast notification
            const isCritical = violationCount >= maxViolations;
            showProctorToast(
                'Proctoring Notice: ' + type + ' (' + violationCount + '/' + maxViolations + ')',
                reason,
                isCritical
            );

            // Auto-submit on max violations
            if (violationCount >= maxViolations) {
                setTimeout(function() {
                    showProctorToast(
                        '🚨 Auto-Submitting Exam',
                        'Maximum violations reached. Your exam is being submitted automatically.',
                        true
                    );
                    setTimeout(executeFinalSubmission, 2000);
                }, 1000);
            }
        }

        // Live SVG Clock Hands Sync
        function syncExamClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('examClockHour');
            const mEl = document.getElementById('examClockMinute');
            const sEl = document.getElementById('examClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }
        syncExamClock();
        setInterval(syncExamClock, 1000);

        // ==========================================
        // CONDITIONAL FULLSCREEN LOCKDOWN ENGINE
        // Only active when admin has toggled it ON
        // ==========================================
        const lockdownEnabled = <?php echo ($lockdownEnabled && !$is_preview) ? 'true' : 'false'; ?>;

        function startSecureExam() {
            let formData = new FormData();
            formData.append('ajax_action', 'mark_instructions_viewed');
            fetch('take_exam.php?exam_id=' + examId, { method: 'POST', body: formData });
            timerBegin();   // the server starts the authoritative clocks now

            const docEl = document.documentElement;
            const requestFS = docEl.requestFullscreen || docEl.webkitRequestFullscreen || docEl.msRequestFullscreen;
            if (lockdownEnabled) {
                if (requestFS) {
                    requestFS.call(docEl).then(function() {
                        // SUCCESS: Immediately hide overlay and unblur exam
                        hideFullscreenOverlay();
                        startTelemetrySync();
                        examStarted = true;
                    }).catch(function(err) {
                        // Browser denied fullscreen — show toast, but allow exam anyway
                        showProctorToast('Fullscreen Unavailable', 'Your browser blocked fullscreen. The exam will continue without lockdown.', false);
                        hideFullscreenOverlay();
                        startTelemetrySync();
                        examStarted = true;
                    });
                } else {
                    // Fallback for unsupported browsers
                    hideFullscreenOverlay();
                    examStarted = true;
                    startTelemetrySync();
                }
            } else {
                hideFullscreenOverlay();
                examStarted = true;
                startTelemetrySync();
            }
        }

        function hideFullscreenOverlay() {
            const overlay = document.getElementById('fsLockdownOverlay');
            const wrap = document.getElementById('examContentWrap');
            if (overlay) overlay.classList.add('hidden');
            if (wrap) {
                wrap.classList.remove('exam-container-blur');
                wrap.style.visibility = 'visible';
            }
        }

        function showFullscreenOverlay() {
            const overlay = document.getElementById('fsLockdownOverlay');
            const wrap = document.getElementById('examContentWrap');
            if (overlay) overlay.classList.remove('hidden');
            if (wrap) wrap.classList.add('exam-container-blur');
        }

        if (lockdownEnabled) {
            // Initial state: blur exam content until fullscreen is entered
            (function() {
                const wrap = document.getElementById('examContentWrap');
                if (wrap && !document.fullscreenElement) {
                    wrap.classList.add('exam-container-blur');
                }
            })();

            // Listen for fullscreen exit
            document.addEventListener('fullscreenchange', function() {
                if (!document.fullscreenElement && !isSubmitting) {
                    showFullscreenOverlay();
                    triggerProctoringViolation('Fullscreen Exited', 'You exited fullscreen mode. Please re-enter to continue the exam securely.');
                } else if (document.fullscreenElement) {
                    hideFullscreenOverlay();
                }
            });
            document.addEventListener('webkitfullscreenchange', function() {
                if (!document.webkitFullscreenElement && !isSubmitting) {
                    showFullscreenOverlay();
                } else if (document.webkitFullscreenElement) {
                    hideFullscreenOverlay();
                    startTelemetrySync();
                }
            });
        }
        // If instructions were already viewed, start telemetry immediately
        <?php if (!$show_instructions): ?>
        if (!isPreview) {
            startTelemetrySync();
        }
        <?php endif; ?>
    </script>

    </div><!-- /examContentWrap -->
</body>
</html>
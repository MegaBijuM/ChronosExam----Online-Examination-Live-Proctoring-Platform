<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    header("Location: login.php");
    exit;
}

$teacher_id = $_SESSION['user_id'];
$message = '';
$statusClass = '';

// Per-question difficulty (used by Timer Mode 6). Added automatically if missing.
require_once __DIR__ . '/includes/schema_helper.php';
chronos_ensure_difficulty_column($pdo);

function chronos_norm_difficulty($v) {
    $v = ucfirst(strtolower(trim((string)$v)));
    return in_array($v, ['Easy', 'Medium', 'Hard'], true) ? $v : 'Medium';
}

$pre_selected_exam = intval($_GET['exam_id'] ?? $_POST['exam_id'] ?? 0);

// ---------------------------------------------------------------------------
// Question types, sections, ordering (shared helper + auto-migration)
// ---------------------------------------------------------------------------
require_once __DIR__ . '/includes/question_helper.php';
chronos_ensure_question_schema($pdo);

// Template download (dropdown on the Bulk Upload card): add_questions.php?download_template=all|mcq|msq|...
if (isset($_GET['download_template'])) {
    $tpl = (string)$_GET['download_template'];
    $tpl = ($tpl === 'all') ? 'all' : chronos_qtype_key($tpl);
    $fname = ($tpl === 'all') ? 'chronos_question_template_all_types.csv' : 'chronos_question_template_' . $tpl . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    echo chronos_bulk_template_csv($tpl);
    exit;
}

function chronos_owns_exam(PDO $pdo, $exam_id, $teacher_id) {
    $st = $pdo->prepare("SELECT exam_id FROM exams WHERE exam_id = :e AND teacher_id = :t");
    $st->execute([':e' => $exam_id, ':t' => $teacher_id]);
    return (bool)$st->fetchColumn();
}

function chronos_next_sort(PDO $pdo, $exam_id) {
    $st = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM questions WHERE exam_id = :e");
    $st->execute([':e' => $exam_id]);
    return intval($st->fetchColumn());
}

/** Save an optional uploaded question image. Returns relative path, or null (see $err). */
function chronos_save_question_image($f, &$err) {
    $err = '';
    if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($f['error'] !== UPLOAD_ERR_OK) { $err = 'The image could not be uploaded.'; return null; }
    if ($f['size'] > 2 * 1024 * 1024) { $err = 'The image must be 2 MB or smaller.'; return null; }
    $info = @getimagesize($f['tmp_name']);
    $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
    if (defined('IMAGETYPE_WEBP')) $allowed[IMAGETYPE_WEBP] = 'webp';
    if (!$info || !isset($allowed[$info[2]])) { $err = 'Only JPG, PNG, GIF or WEBP images are allowed.'; return null; }
    $dir = __DIR__ . '/uploads/questions';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $name = 'q_' . bin2hex(random_bytes(8)) . '.' . $allowed[$info[2]];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { $err = 'Could not store the image on the server.'; return null; }
    return 'uploads/questions/' . $name;
}

function chronos_delete_question_image($path) {
    if ($path && strpos($path, 'uploads/questions/') === 0 && strpos($path, '..') === false) {
        $full = __DIR__ . '/' . $path;
        if (is_file($full)) @unlink($full);
    }
}

/** Section select: '' = none, number = existing section of this exam, 'new' = create from $newTitle. */
function chronos_resolve_section(PDO $pdo, $exam_id, $sel, $newTitle) {
    if ($sel === 'new') return chronos_get_or_create_section($pdo, $exam_id, $newTitle);
    $sid = intval($sel);
    if ($sid <= 0) return null;
    $st = $pdo->prepare("SELECT section_id FROM exam_sections WHERE section_id = :s AND exam_id = :e");
    $st->execute([':s' => $sid, ':e' => $exam_id]);
    return $st->fetchColumn() ? $sid : null;
}

/**
 * Build a question record from the add/edit form. Same shape as chronos_parse_bulk_row()['q'].
 * $hasImage: an image already exists/was uploaded (needed by the "image" type).
 */
function chronos_build_q_from_post(array $p, $type, &$error, $hasImage = false) {
    $error = '';
    $type = chronos_qtype_key($type);
    $text = chronos_clean_q_html($p['question_text'] ?? '');
    if (trim(strip_tags($text)) === '') { $error = 'Question text is required.'; return null; }
    $diff = ucfirst(strtolower(trim((string)($p['difficulty'] ?? 'Medium'))));
    $q = ['question_type' => $type, 'question_text' => $text, 'option_a' => '', 'option_b' => '', 'option_c' => '', 'option_d' => '',
          'correct_option' => null, 'marks' => max(1, intval($p['marks'] ?? 1)),
          'difficulty' => in_array($diff, ['Easy', 'Medium', 'Hard'], true) ? $diff : 'Medium', 'data' => []];
    $list = function ($k) use ($p) { return array_map('trim', array_map('strval', (array)($p[$k] ?? []))); };

    switch ($type) {
        case 'tf':
            $c = strtoupper(trim((string)($p['correct_option'] ?? '')));
            if (!in_array($c, ['A', 'B'], true)) { $error = 'Choose True or False as the correct answer.'; return null; }
            $q['option_a'] = 'True'; $q['option_b'] = 'False'; $q['correct_option'] = $c;
            break;

        case 'mcq': case 'image': case 'pseudocode':
            foreach (['a', 'b', 'c', 'd'] as $L) {
                $v = trim((string)($p['option_' . $L] ?? ''));
                if ($v === '') { $error = 'All four options are required.'; return null; }
                $q['option_' . $L] = mb_substr($v, 0, 255);
            }
            $c = strtoupper(trim((string)($p['correct_option'] ?? '')));
            if (!in_array($c, ['A', 'B', 'C', 'D'], true)) { $error = 'Select the correct option.'; return null; }
            $q['correct_option'] = $c;
            if ($type === 'pseudocode') {
                $code = rtrim((string)($p['pc_code'] ?? ''));
                if (trim($code) === '') { $error = 'Enter the pseudocode.'; return null; }
                $sub = (string)($p['pc_subtype'] ?? 'output');
                $q['data'] = ['subtype' => in_array($sub, ['output', 'error', 'complete'], true) ? $sub : 'output', 'code' => $code];
            }
            if ($type === 'image' && !$hasImage) { $error = 'Please attach an image for an Image-Based question.'; return null; }
            break;

        case 'msq':
            $opts = $list('msq_opt'); $chk = array_map('intval', (array)($p['msq_correct'] ?? []));
            $final = []; $correct = [];
            foreach ($opts as $i => $o) {
                if ($o === '') continue;
                if (in_array($i, $chk, true)) $correct[] = count($final);
                $final[] = mb_substr($o, 0, 255);
            }
            if (count($final) < 2) { $error = 'Enter at least two options.'; return null; }
            if (!$correct) { $error = 'Tick at least one correct option.'; return null; }
            $q['data'] = ['options' => $final, 'correct' => $correct];
            break;

        case 'fib':
            $blanks = [];
            foreach ($list('fib_ans') as $a) {
                if ($a === '') continue;
                $alts = array_values(array_filter(array_map('trim', explode(';', $a)), function ($v) { return $v !== ''; }));
                if ($alts) $blanks[] = $alts;
            }
            $n = substr_count($text, '___');
            if (!$blanks) { $error = 'Enter the correct answer for each blank.'; return null; }
            if ($n !== count($blanks)) { $error = "The question has $n blank(s) (___) but you gave " . count($blanks) . " answer(s). They must match."; return null; }
            $q['data'] = ['blanks' => $blanks, 'case_sensitive' => !empty($p['fib_case'])];
            break;

        case 'match':
            $L = $list('match_l'); $R = $list('match_r'); $pairs = [];
            foreach ($L as $i => $l) { $r = $R[$i] ?? ''; if ($l !== '' && $r !== '') $pairs[] = ['l' => mb_substr($l, 0, 255), 'r' => mb_substr($r, 0, 255)]; }
            if (count($pairs) < 2) { $error = 'Enter at least two matching pairs.'; return null; }
            $extra = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($p['match_extra'] ?? ''))), function ($v) { return $v !== ''; }));
            $q['data'] = ['pairs' => $pairs, 'distractors' => $extra];
            break;

        case 'numerical':
            $ans = str_replace(',', '', trim((string)($p['num_answer'] ?? '')));
            if (!is_numeric($ans)) { $error = 'Enter the correct numerical answer.'; return null; }
            $tol = trim((string)($p['num_tolerance'] ?? ''));
            $q['data'] = ['answer' => floatval($ans), 'tolerance' => is_numeric($tol) ? abs(floatval($tol)) : 0, 'unit' => mb_substr(trim((string)($p['num_unit'] ?? '')), 0, 20)];
            break;

        case 'short':
            $ans = array_values(array_filter(array_map('trim', preg_split('/\R/', (string)($p['short_answers'] ?? ''))), function ($v) { return $v !== ''; }));
            $q['data'] = ['answers' => $ans, 'match' => (($p['short_match'] ?? '') === 'contains') ? 'contains' : 'exact'];
            break;

        case 'coding':
            $q['data'] = ['language' => mb_substr(trim((string)($p['code_lang'] ?? 'python')) ?: 'python', 0, 20),
                          'starter' => rtrim((string)($p['code_starter'] ?? '')), 'expected' => trim((string)($p['code_expected'] ?? ''))];
            break;

        case 'essay':
            $q['data'] = ['word_limit' => max(0, intval($p['essay_limit'] ?? 0)), 'rubric' => trim((string)($p['essay_rubric'] ?? ''))];
            break;

        case 'order':
            $items = array_values(array_filter($list('order_item'), function ($v) { return $v !== ''; }));
            if (count($items) < 2) { $error = 'Enter at least two items, in the CORRECT order.'; return null; }
            $q['data'] = ['items' => array_map(function ($v) { return mb_substr($v, 0, 255); }, $items)];
            break;
    }
    return $q;
}

function chronos_insert_question(PDO $pdo, $exam_id, array $q, $format_id, $section_id, $image_path) {
    $st = $pdo->prepare("INSERT INTO questions (exam_id, format_id, section_id, sort_order, question_type, question_text, option_a, option_b, option_c, option_d, correct_option, marks, difficulty, question_data, image_path)
        VALUES (:e, :f, :s, :o, :t, :q, :a, :b, :c, :d, :corr, :m, :diff, :data, :img)");
    $st->execute([
        ':e' => $exam_id, ':f' => $format_id, ':s' => $section_id, ':o' => chronos_next_sort($pdo, $exam_id),
        ':t' => $q['question_type'], ':q' => $q['question_text'],
        ':a' => $q['option_a'], ':b' => $q['option_b'], ':c' => $q['option_c'], ':d' => $q['option_d'],
        ':corr' => $q['correct_option'], ':m' => $q['marks'], ':diff' => $q['difficulty'],
        ':data' => empty($q['data']) ? null : json_encode($q['data'], JSON_UNESCAPED_UNICODE),
        ':img' => $image_path
    ]);
}

// Drag & drop reorder (AJAX): payload = JSON [{"section_id":0|n,"ids":[question ids...]}, ...] in display order
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_reorder'])) {
    header('Content-Type: application/json');
    $exam_id = intval($_POST['exam_id'] ?? 0);
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '') || !chronos_owns_exam($pdo, $exam_id, $teacher_id)) {
        echo json_encode(['ok' => false, 'error' => 'Not allowed']); exit;
    }
    $payload = json_decode($_POST['order'] ?? '[]', true);
    if (!is_array($payload)) { echo json_encode(['ok' => false, 'error' => 'Bad data']); exit; }
    $validSec = $pdo->prepare("SELECT section_id FROM exam_sections WHERE exam_id = :e");
    $validSec->execute([':e' => $exam_id]);
    $validSec = array_map('intval', $validSec->fetchAll(PDO::FETCH_COLUMN));
    $updQ = $pdo->prepare("UPDATE questions SET section_id = :s, sort_order = :o WHERE question_id = :q AND exam_id = :e");
    $updS = $pdo->prepare("UPDATE exam_sections SET sort_order = :o WHERE section_id = :s AND exam_id = :e");
    $n = 0; $secPos = 0;
    $pdo->beginTransaction();
    try {
        foreach ($payload as $grp) {
            $sid = intval($grp['section_id'] ?? 0);
            if ($sid > 0 && !in_array($sid, $validSec, true)) continue;
            if ($sid > 0) { $updS->execute([':o' => ++$secPos, ':s' => $sid, ':e' => $exam_id]); }
            foreach ((array)($grp['ids'] ?? []) as $qid) {
                $updQ->execute([':s' => $sid > 0 ? $sid : null, ':o' => ++$n, ':q' => intval($qid), ':e' => $exam_id]);
            }
        }
        $pdo->commit();
        echo json_encode(['ok' => true]);
    } catch (Exception $ex) { $pdo->rollBack(); echo json_encode(['ok' => false, 'error' => 'Could not save the order']); }
    exit;
}

// Sections: add / edit / delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['section_action'])) {
    $exam_id = intval($_POST['exam_id'] ?? 0);
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Security check failed (invalid CSRF token). Please try again."; $statusClass = "alert-danger";
    } elseif (!chronos_owns_exam($pdo, $exam_id, $teacher_id)) {
        $message = "Access denied: You do not own this assessment."; $statusClass = "alert-danger";
    } else {
        $act = $_POST['section_action']; $title = trim((string)($_POST['section_title'] ?? ''));
        $instr = trim((string)($_POST['section_instructions'] ?? ''));
        if ($act === 'add' && $title !== '') {
            $mx = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM exam_sections WHERE exam_id = :e"); $mx->execute([':e' => $exam_id]);
            $pdo->prepare("INSERT INTO exam_sections (exam_id, title, instructions, sort_order) VALUES (:e,:t,:i,:o)")
                ->execute([':e' => $exam_id, ':t' => mb_substr($title, 0, 150), ':i' => $instr, ':o' => intval($mx->fetchColumn())]);
            $message = "Section added."; $statusClass = "alert-success";
        } elseif ($act === 'edit' && $title !== '') {
            $pdo->prepare("UPDATE exam_sections SET title = :t, instructions = :i WHERE section_id = :s AND exam_id = :e")
                ->execute([':t' => mb_substr($title, 0, 150), ':i' => $instr, ':s' => intval($_POST['section_id'] ?? 0), ':e' => $exam_id]);
            $message = "Section updated."; $statusClass = "alert-success";
        } elseif ($act === 'delete') {
            $sid = intval($_POST['section_id'] ?? 0);
            $pdo->prepare("UPDATE questions SET section_id = NULL WHERE section_id = :s AND exam_id = :e")->execute([':s' => $sid, ':e' => $exam_id]);
            $pdo->prepare("DELETE FROM exam_sections WHERE section_id = :s AND exam_id = :e")->execute([':s' => $sid, ':e' => $exam_id]);
            $message = "Section deleted. Its questions are now unsectioned."; $statusClass = "alert-warning";
        } else { $message = "Section title is required."; $statusClass = "alert-danger"; }
        $pre_selected_exam = $exam_id;
    }
}


// Handle Deleting an Existing Question (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_q']) && intval($_POST['delete_q']) > 0) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Invalid or expired security token. Deletion aborted.";
        $statusClass = "alert-danger";
    } else {
        $del_id = intval($_POST['delete_q']);
        $delStmt = $pdo->prepare("
            DELETE q FROM questions q 
            JOIN exams e ON q.exam_id = e.exam_id 
            WHERE q.question_id = :qid AND e.teacher_id = :tid
        ");
        $delStmt->execute([':qid' => $del_id, ':tid' => $teacher_id]);
        header("Location: add_questions.php?exam_id=" . $pre_selected_exam . "&msg=deleted");
        exit;
    }
}

// Question text is stored as simple rich text. Keep only harmless formatting tags and strip every attribute.
function chronos_clean_q_html($html) {
    $html = strip_tags((string)$html, '<b><i><u><strong><em><ul><ol><li><br><div><p><span>');
    return trim(preg_replace('/<(\/?[a-z0-9]+)\s+[^>]*>/i', '<$1>', $html));
}

// Handle Editing an Existing Question (POST + CSRF + ownership check). The question type itself cannot be changed.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_q']) && intval($_POST['edit_q']) > 0) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Invalid or expired security token. Update aborted.";
        $statusClass = "alert-danger";
    } else {
        $edit_id = intval($_POST['edit_q']);
        $cur = $pdo->prepare("SELECT q.* FROM questions q JOIN exams e ON q.exam_id = e.exam_id WHERE q.question_id = :qid AND e.teacher_id = :tid");
        $cur->execute([':qid' => $edit_id, ':tid' => $teacher_id]);
        $curQ = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$curQ) {
            $message = "Question not found or access denied.";
            $statusClass = "alert-danger";
        } else {
            $imgErr = '';
            $newImg = chronos_save_question_image($_FILES['question_image'] ?? null, $imgErr);
            $imagePath = $curQ['image_path'];
            $oldImage = null;   // old file is deleted only after the question has been saved successfully
            if ($newImg) { $oldImage = $imagePath; $imagePath = $newImg; }
            elseif (!empty($_POST['remove_image'])) { $oldImage = $imagePath; $imagePath = null; }
            $qErr = '';
            $rec = $imgErr ? null : chronos_build_q_from_post($_POST, $curQ['question_type'] ?? 'mcq', $qErr, !empty($imagePath));
            if (!$rec) {
                if ($newImg) chronos_delete_question_image($newImg);   // discard the new upload, keep the old image
                $message = $imgErr ?: $qErr;
                $statusClass = "alert-danger";
            } else {
                $secId = chronos_resolve_section($pdo, intval($curQ['exam_id']), $_POST['section_id'] ?? '', $_POST['new_section_title'] ?? '');
                $pdo->prepare("UPDATE questions SET question_text = :qt, option_a = :a, option_b = :b, option_c = :c, option_d = :d,
                        correct_option = :corr, marks = :m, difficulty = :diff, question_data = :data, image_path = :img, section_id = :sec
                    WHERE question_id = :qid")
                    ->execute([
                        ':qt' => $rec['question_text'], ':a' => $rec['option_a'], ':b' => $rec['option_b'], ':c' => $rec['option_c'], ':d' => $rec['option_d'],
                        ':corr' => $rec['correct_option'], ':m' => $rec['marks'], ':diff' => $rec['difficulty'],
                        ':data' => empty($rec['data']) ? null : json_encode($rec['data'], JSON_UNESCAPED_UNICODE),
                        ':img' => $imagePath, ':sec' => $secId, ':qid' => $edit_id
                    ]);
                if ($oldImage) chronos_delete_question_image($oldImage);
                header("Location: add_questions.php?exam_id=" . intval($curQ['exam_id']) . "&msg=updated");
                exit;
            }
        }
    }
}

if (isset($_GET['msg']) && $_GET['msg'] === 'updated') {
    $message = "Question updated successfully.";
    $statusClass = "alert-success";
}

if (isset($_GET['msg']) && $_GET['msg'] === 'deleted') {
    $message = "Question deleted successfully.";
    $statusClass = "alert-warning";
}

// Handle Adding a New Single Question (any of the 12 types)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_single_question'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Security check failed (invalid CSRF token). Please try again.";
        $statusClass = "alert-danger";
    } else {
        $exam_id = intval($_POST['exam_id']);
        $format_id = !empty($_POST['format_id']) ? intval($_POST['format_id']) : null;
        if ($exam_id <= 0) {
            $message = "Please select an exam first.";
            $statusClass = "alert-danger";
        } elseif (!chronos_owns_exam($pdo, $exam_id, $teacher_id)) {
            $message = "Access denied: You do not own this assessment.";
            $statusClass = "alert-danger";
        } else {
            $imgErr = '';
            $imagePath = chronos_save_question_image($_FILES['question_image'] ?? null, $imgErr);
            $qErr = '';
            $rec = $imgErr ? null : chronos_build_q_from_post($_POST, $_POST['question_type'] ?? 'mcq', $qErr, !empty($imagePath));
            if (!$rec) {
                chronos_delete_question_image($imagePath);
                $message = $imgErr ?: $qErr;
                $statusClass = "alert-danger";
                $pre_selected_exam = $exam_id;
            } else {
                $secId = chronos_resolve_section($pdo, $exam_id, $_POST['section_id'] ?? '', $_POST['new_section_title'] ?? '');
                chronos_insert_question($pdo, $exam_id, $rec, $format_id, $secId, $imagePath);
                $message = chronos_qtype_label($rec['question_type']) . " question added successfully to the assessment!";
                $statusClass = "alert-success";
                $pre_selected_exam = $exam_id;
            }
        }
    }
}

// Handle Bulk Question CSV Upload (mixed question types, sections and order come from the CSV)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_questions'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = "Security check failed (invalid CSRF token). Please try again.";
        $statusClass = "alert-danger";
    } else {
        $exam_id = intval($_POST['exam_id']);
        $bulk_format_id = !empty($_POST['bulk_format_id']) ? intval($_POST['bulk_format_id']) : null;
        if ($exam_id > 0 && isset($_FILES['csv_questions']) && $_FILES['csv_questions']['error'] === UPLOAD_ERR_OK) {
            if (!chronos_owns_exam($pdo, $exam_id, $teacher_id)) {
                $message = "Access denied: You do not own this assessment.";
                $statusClass = "alert-danger";
            } else {
                $parsed = chronos_parse_bulk_csv($_FILES['csv_questions']['tmp_name']);
                $count = 0;
                foreach ($parsed['rows'] as $rec) {
                    $secId = ($rec['section'] ?? '') !== '' ? chronos_get_or_create_section($pdo, $exam_id, $rec['section']) : null;
                    $rec['question_text'] = chronos_clean_q_html(nl2br(htmlspecialchars($rec['question_text'], ENT_QUOTES, 'UTF-8'), false));
                    chronos_insert_question($pdo, $exam_id, $rec, $bulk_format_id, $secId, $rec['image_path'] ?? null);
                    $count++;
                }
                $skipped = count($parsed['errors']);
                $message = "Bulk import finished: {$count} question(s) imported" . ($skipped ? ", {$skipped} row(s) skipped." : ".");
                if ($skipped) {
                    $message .= "<ul class='mb-0 mt-2 small'>";
                    foreach (array_slice($parsed['errors'], 0, 10) as $er) $message .= "<li>" . htmlspecialchars($er) . "</li>";
                    if ($skipped > 10) $message .= "<li>…and " . ($skipped - 10) . " more.</li>";
                    $message .= "</ul>";
                }
                $statusClass = $count > 0 ? ($skipped ? "alert-warning" : "alert-success") : "alert-danger";
                $pre_selected_exam = $exam_id;
            }
        } else {
            $message = "Please choose a target exam and a valid CSV file.";
            $statusClass = "alert-danger";
        }
    }
}

// Small preview of a question's options / answer key for the "Already Added Questions" list
function chronos_q_preview_html($q) {
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $t = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $d = chronos_qdata($q);
    $h = '';
    if (!empty($q['image_path'])) $h .= '<div class="mb-2 ps-2"><img src="' . $e($q['image_path']) . '" alt="Question image" style="max-height:110px;max-width:100%;" class="rounded border"></div>';
    if (in_array($t, ['pseudocode'], true) && !empty($d['code'])) $h .= '<pre class="q-code small ms-2">' . $e($d['code']) . '</pre>';
    if ($t === 'coding' && !empty($d['starter'])) $h .= '<pre class="q-code small ms-2">' . $e($d['starter']) . '</pre>';
    if (in_array($t, ['mcq', 'pseudocode', 'image'], true)) {
        $h .= '<div class="row g-2 small ps-2 mb-2 q-opts">';
        foreach (['a', 'b', 'c', 'd'] as $L) $h .= '<div class="col-12 col-md-6"><strong>' . strtoupper($L) . ':</strong> ' . $e($q['option_' . $L]) . '</div>';
        $h .= '</div>';
    } elseif ($t === 'msq') {
        $h .= '<div class="row g-2 small ps-2 mb-2 q-opts">';
        foreach (($d['options'] ?? []) as $i => $o) $h .= '<div class="col-12 col-md-6"><strong>' . chr(65 + $i) . ':</strong> ' . $e($o) . '</div>';
        $h .= '</div>';
    } elseif ($t === 'match') {
        $h .= '<div class="small ps-2 mb-2 q-opts">';
        foreach (($d['pairs'] ?? []) as $p) $h .= '<div>' . $e($p['l'] ?? '') . ' <i class="bi bi-arrow-right mx-1"></i> ' . $e($p['r'] ?? '') . '</div>';
        if (!empty($d['distractors'])) $h .= '<div class="text-muted">Extra choices: ' . $e(implode(', ', $d['distractors'])) . '</div>';
        $h .= '</div>';
    } elseif ($t === 'order') {
        $h .= '<ol class="small ps-4 mb-2 q-opts">';
        foreach (($d['items'] ?? []) as $it) $h .= '<li>' . $e($it) . '</li>';
        $h .= '</ol>';
    }
    if (in_array($t, ['mcq', 'tf', 'pseudocode', 'image'], true)) {
        $h .= '<div class="pt-2 border-top small text-emerald fw-bold"><i class="bi bi-check-circle-fill me-1"></i> Correct Option: ' . $e($q['correct_option']) . ($t === 'tf' ? ' (' . ($q['correct_option'] === 'A' ? 'True' : 'False') . ')' : '') . '</div>';
    } elseif (in_array($t, ['essay', 'coding'], true)) {
        $h .= '<div class="pt-2 border-top small text-muted fw-bold"><i class="bi bi-person-check me-1"></i> Marked manually by the teacher' . (($key = chronos_correct_answer_text($q)) !== '' ? ' &middot; <span class="fw-normal">Guide: ' . $e($key) . '</span>' : '') . '</div>';
    } else {
        $key = chronos_correct_answer_text($q);
        $h .= '<div class="pt-2 border-top small text-emerald fw-bold"><i class="bi bi-check-circle-fill me-1"></i> ' . ($key !== '' ? 'Answer: ' . $e($key) : '<span class="text-muted">No answer key: the teacher marks this question</span>') . '</div>';
    }
    return $h;
}

// Fetch all active exams for this teacher with question counts
$examsStmt = $pdo->prepare("
    SELECT e.*, (SELECT COUNT(*) FROM questions q WHERE q.exam_id = e.exam_id) as q_count 
    FROM exams e 
    WHERE e.teacher_id = :teacher_id AND LOWER(e.status) != 'archived'
    ORDER BY e.exam_id DESC
");
$examsStmt->execute([':teacher_id' => $teacher_id]);
$exams = $examsStmt->fetchAll();

// Fetch already added questions for the pre-selected exam
$existing_questions = [];
$selected_exam_obj = null;
$exam_formats = [];
$exam_sections = [];
$groups = [];
if ($pre_selected_exam > 0) {
    foreach ($exams as $e) {
        if (intval($e['exam_id']) === $pre_selected_exam) {
            $selected_exam_obj = $e;
            break;
        }
    }
    if ($selected_exam_obj && intval($selected_exam_obj['exam_mode']) === 3) {
        $efStmt = $pdo->prepare("SELECT * FROM exam_formats WHERE exam_id = :eid ORDER BY format_id ASC");
        $efStmt->execute([':eid' => $pre_selected_exam]);
        $exam_formats = $efStmt->fetchAll();
    }

    $eqStmt = $pdo->prepare("
        SELECT q.*, ef.format_name, ef.difficulty_level 
        FROM questions q 
        LEFT JOIN exam_formats ef ON q.format_id = ef.format_id 
        LEFT JOIN exam_sections es ON es.section_id = q.section_id
        WHERE q.exam_id = :eid 
        ORDER BY " . chronos_question_order_sql('q', 'es') . "
    ");
    $eqStmt->execute([':eid' => $pre_selected_exam]);
    $existing_questions = $eqStmt->fetchAll();

    $secStmt = $pdo->prepare("SELECT * FROM exam_sections WHERE exam_id = :eid ORDER BY sort_order ASC, section_id ASC");
    $secStmt->execute([':eid' => $pre_selected_exam]);
    $exam_sections = $secStmt->fetchAll();
    $groups = [];
    foreach ($exam_sections as $s) $groups[(int)$s['section_id']] = ['sec' => $s, 'qs' => []];
    $groups[0] = ['sec' => null, 'qs' => []];
    foreach ($existing_questions as $__q) {
        $k = intval($__q['section_id'] ?? 0);
        if (!isset($groups[$k])) $k = 0;
        $groups[$k]['qs'][] = $__q;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage & Add Questions - ChronosExam Educator</title>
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
    <style>
        .q-handle, .q-sec-handle { cursor: grab; color: var(--text-muted, #94a3b8); font-size: 1.15rem; margin-right: .35rem; flex-shrink: 0; }
        .q-handle:active, .q-sec-handle:active { cursor: grabbing; }
        .q-sec { border: 1px dashed var(--border-color, #cbd5e1); border-radius: 14px; padding: 12px; }
        .q-sec-head { padding-bottom: 2px; }
        .q-sec-list { min-height: 38px; }
        .q-sec-list:empty::after { content: 'Drop questions here'; display: block; text-align: center; font-size: .82rem; color: #94a3b8; padding: 8px; }
        .q-ghost { opacity: .45; }
        .q-code { background: rgba(100,116,139,.12); border-radius: 8px; padding: 8px 10px; white-space: pre-wrap; margin-bottom: 8px; }
        .tf-row { display: flex; gap: 8px; align-items: center; margin-bottom: 8px; }
    </style>
</head>
<body>

    <div class="sidebar d-flex flex-column justify-content-between">
        <div>
            <div class="brand-box">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:32px; height:32px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" id="qClockHour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" id="qClockMinute" x1="24" y1="24" x2="24" y2="9"></line>
                    <line class="svg-clock-hand-second" id="qClockSecond" x1="24" y1="24" x2="24" y2="7"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <div>
                    <span class="fs-5 d-block fw-bold brand-title">ChronosExam</span>
                    <small class="brand-subtitle">Educator SaaS Portal</small>
                </div>
            </div>
            <div class="list-group list-group-flush mt-3">
                <a href="teacher_dashboard.php" class="list-group-item"><i class="bi bi-house-door me-2"></i> Dashboard Home</a>
                <a href="create_exam.php" class="list-group-item"><i class="bi bi-plus-circle-dotted me-2"></i> Create New Exam</a>
                <a href="my_exams.php" class="list-group-item"><i class="bi bi-card-checklist me-2"></i> My Exams</a>
                <a href="add_questions.php" class="list-group-item active"><i class="bi bi-patch-plus me-2"></i> Add Questions</a>
                <a href="teacher_results.php" class="list-group-item"><i class="bi bi-bar-chart-steps me-2"></i> Student Results</a>
                <a href="grade_essays.php" class="list-group-item"><i class="bi bi-pencil-square me-2"></i> Marking</a>
                <a href="teacher_live_monitor.php" class="list-group-item"><i class="bi bi-broadcast me-2 text-danger"></i> Live Monitoring</a>
                <a href="feedback_ratings.php" class="list-group-item"><i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings</a>
                <a href="teacher_profile.php" class="list-group-item"><i class="bi bi-person-lines-fill me-2"></i> Profile Settings</a>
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
                        <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature" type="button" onclick="setTheme('signature')">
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

    <div class="main-content">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 p-3 header-panel">
            <h4 class="fw-bold mb-0 d-flex align-items-center gap-2">
                <i class="bi bi-patch-plus text-emerald"></i> Voice AI Question Bank & Editor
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
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature" type="button" onclick="setTheme('signature')">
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
                <a href="my_exams.php" class="btn btn-outline-secondary btn-sm px-3">
                    <i class="bi bi-arrow-left me-1"></i> Back to My Exams
                </a>
            </div>
        </div>

        <?php if (!empty($message)): ?>
            <div class="alert <?php echo $statusClass; ?> mb-4 shadow-sm border-0 rounded-4"><?php echo $message; ?></div>
        <?php endif; ?>

        <!-- TARGET EXAM SELECTOR -->
        <div class="card card-modern p-4 mb-4">
            <form method="GET" action="add_questions.php" id="switchExamForm">
                <label class="form-label fw-bold small text-uppercase">Select Target Exam to Manage</label>
                <div class="input-group">
                    <select class="form-select rounded-2" name="exam_id" id="examSelectDropdown" required onchange="this.form.submit()">
                        <option value="">-- Choose Exam --</option>
                        <?php foreach ($exams as $ex): ?>
                            <option value="<?php echo $ex['exam_id']; ?>" data-count="<?php echo $ex['q_count']; ?>" <?php echo ($pre_selected_exam === intval($ex['exam_id'])) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($ex['title'] . ' (' . $ex['exam_code'] . ') — ' . $ex['q_count'] . ' Questions'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-text mt-2 fw-semibold text-primary" id="selectedExamCountInfo">
                    <i class="bi bi-info-circle me-1"></i> Choose an exam to display its active question list below.
                </div>
            </form>
        </div>

        <?php if ($pre_selected_exam > 0): ?>
            <?php if ($selected_exam_obj && intval($selected_exam_obj['exam_mode']) === 3): ?>
                <!-- MODE 3 FORMAT SETS NOTIFICATION BANNER -->
                <div class="alert alert-emerald bg-emerald bg-opacity-10 border border-emerald border-opacity-25 rounded-4 mb-4 p-3 shadow-sm">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="p-2 rounded-3 bg-emerald text-white">
                                <i class="bi bi-layers-half fs-4"></i>
                            </div>
                            <div>
                                <div class="fw-bold d-flex align-items-center gap-2 text-dark">
                                    <span>Mode 3: Advanced Formats & Sets Active</span>
                                    <span class="badge bg-emerald">
                                        <?php echo ($selected_exam_obj['format_distribution_type'] === 'round_robin') ? 'Auto-Distribute (Round Robin)' : 'Manual Allocation'; ?>
                                    </span>
                                </div>
                                <div class="small text-muted mt-1">
                                    Configured Sets: 
                                    <?php if (!empty($exam_formats)): ?>
                                        <?php foreach ($exam_formats as $ef): ?>
                                            <span class="badge bg-light text-dark border me-1">
                                                <strong><?php echo htmlspecialchars($ef['format_name']); ?></strong> 
                                                <span class="text-emerald">(<?php echo htmlspecialchars($ef['difficulty_level'] ?? 'Mixed'); ?>)</span>
                                            </span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="fst-italic text-warning">No sets defined yet.</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <a href="edit_exam.php?id=<?php echo $pre_selected_exam; ?>" class="btn btn-sm btn-outline-emerald fw-bold px-3">
                            <i class="bi bi-gear me-1"></i> Edit Formats & Allocation
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- SECTIONS SUMMARY + ALREADY ADDED QUESTIONS (drag to reorder / move between sections) -->
            <?php $csrfTok = chronos_csrf_token(); ?>
            <div class="card card-modern p-4 mb-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <div class="fw-bold"><i class="bi bi-collection me-2 text-primary"></i>Paper Sections</div>
                        <div class="small text-muted">Group questions into sections (e.g. Section A - MCQ). Students see each section's title, instructions, question count and marks.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-primary fw-bold" id="addSectionBtn"><i class="bi bi-plus-lg me-1"></i> Add Section</button>
                </div>
                <?php $totalQ = count($existing_questions); $totalM = 0; foreach ($existing_questions as $__q) $totalM += intval($__q['marks']); ?>
                <div class="d-flex flex-wrap gap-2 mb-1" id="secChips">
                    <?php foreach ($exam_sections as $s): $sq = count($groups[$s['section_id']]['qs']); $sm = 0; foreach ($groups[$s['section_id']]['qs'] as $__q) $sm += intval($__q['marks']); ?>
                        <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 fw-semibold px-3 py-2"><?php echo htmlspecialchars($s['title']); ?> &middot; <?php echo $sq; ?> Q &middot; <?php echo $sm; ?> marks</span>
                    <?php endforeach; ?>
                    <span class="badge bg-secondary px-3 py-2">Total &middot; <?php echo $totalQ; ?> Q &middot; <?php echo $totalM; ?> marks</span>
                </div>
            </div>

            <div class="card card-modern p-4 mb-4">
                <?php if (count($existing_questions) > 0 || count($exam_sections) > 0): ?>
                    <button type="button" class="q-acc-head" id="qAccToggle" aria-expanded="false" aria-controls="qAccBody">
                        <span><i class="bi bi-list-check me-2"></i> Already Added Questions <span class="q-acc-count"><?php echo count($existing_questions); ?></span></span>
                        <i class="bi bi-chevron-down q-acc-chevron"></i>
                    </button>

                    <div class="q-acc-body" id="qAccBody">
                        <div class="q-acc-inner">
                            <div class="small text-muted mb-2"><i class="bi bi-arrows-move me-1"></i>Drag the <i class="bi bi-grip-vertical"></i> handle to change the order, or to move a question into another section. <span id="orderStatus" class="fw-bold text-emerald ms-2"></span></div>
                            <div id="qList" class="q-acc-scroll d-flex flex-column gap-3" data-exam="<?php echo (int)$pre_selected_exam; ?>" data-csrf="<?php echo htmlspecialchars($csrfTok); ?>">
                                <?php $qNo = 0; foreach ($groups as $sid => $g): ?>
                                    <?php if ($sid === 0 && empty($g['qs']) && empty($exam_sections)) continue; ?>
                                    <?php $sec = $g['sec']; ?>
                                    <div class="q-sec" data-section-id="<?php echo (int)$sid; ?>">
                                        <div class="q-sec-head d-flex flex-wrap align-items-center gap-2">
                                            <?php if ($sid > 0): ?><i class="bi bi-grip-vertical q-sec-handle" title="Drag to reorder section"></i><?php endif; ?>
                                            <span class="fw-bold"><?php echo $sid > 0 ? htmlspecialchars($sec['title']) : (!empty($exam_sections) ? 'No section (unassigned)' : 'Questions'); ?></span>
                                            <span class="badge bg-secondary"><span class="sec-count">0</span> Q &middot; <span class="sec-marks">0</span> marks</span>
                                            <?php if ($sid > 0): ?>
                                                <span class="ms-auto d-flex gap-1">
                                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 sec-edit-btn" data-sec="<?php echo htmlspecialchars(json_encode(['id' => (int)$sid, 'title' => $sec['title'], 'instructions' => $sec['instructions']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>"><i class="bi bi-pencil-square"></i></button>
                                                    <form method="POST" action="add_questions.php?exam_id=<?php echo (int)$pre_selected_exam; ?>" class="d-inline" onsubmit="return confirm('Delete this section? Its questions are kept but become unassigned.');">
                                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfTok); ?>">
                                                        <input type="hidden" name="section_action" value="delete">
                                                        <input type="hidden" name="section_id" value="<?php echo (int)$sid; ?>">
                                                        <input type="hidden" name="exam_id" value="<?php echo (int)$pre_selected_exam; ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"><i class="bi bi-trash"></i></button>
                                                    </form>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if ($sid > 0 && trim((string)$sec['instructions']) !== ''): ?>
                                            <div class="small text-muted fst-italic mt-1"><?php echo nl2br(htmlspecialchars($sec['instructions'])); ?></div>
                                        <?php endif; ?>
                                        <div class="q-sec-list d-flex flex-column gap-3 mt-2" data-section-id="<?php echo (int)$sid; ?>">
                                <?php foreach ($g['qs'] as $q): $qNo++; $idx = $qNo - 1; ?>
                                    <?php
                                        $qType = chronos_qtype_key($q['question_type'] ?? 'mcq');
                                        $qDiff = $q['difficulty'] ?? 'Medium';
                                        $qDiffClass = ($qDiff === 'Easy') ? 'success' : (($qDiff === 'Hard') ? 'danger' : 'warning');
                                        $editPayload = [
                                            'id' => (int)$q['question_id'],
                                            'text' => chronos_clean_q_html($q['question_text']),
                                            'a' => $q['option_a'], 'b' => $q['option_b'], 'c' => $q['option_c'], 'd' => $q['option_d'],
                                            'correct' => $q['correct_option'], 'marks' => (int)$q['marks'], 'difficulty' => $qDiff,
                                            'type' => $qType, 'data' => chronos_qdata($q), 'section_id' => (int)($q['section_id'] ?? 0),
                                            'image' => $q['image_path'] ?? ''
                                        ];
                                    ?>
                                    <div class="card border rounded-3 p-3 shadow-sm q-item" data-qid="<?php echo (int)$q['question_id']; ?>" data-marks="<?php echo (int)$q['marks']; ?>" style="background-color: var(--card-bg); --i: <?php echo (int)$idx; ?>;">
                                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2 q-head">
                                            <div class="d-flex align-items-start flex-grow-1" style="min-width:0;">
                                                <i class="bi bi-grip-vertical q-handle" title="Drag to reorder"></i>
                                                <span class="q-text fs-6"><span class="q-no">Q<?php echo $qNo; ?></span>: <?php echo chronos_clean_q_html($q['question_text']); ?></span>
                                            </div>
                                            <div class="d-flex align-items-center gap-1 q-actions flex-wrap justify-content-end">
                                                <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25"><i class="bi <?php echo chronos_qtype_icon($qType); ?> me-1"></i><?php echo htmlspecialchars(chronos_qtype_label($qType)); ?></span>
                                                <?php if (!empty($q['format_name'])): ?>
                                                    <span class="badge bg-info bg-opacity-10 text-info border border-info border-opacity-25">
                                                        <i class="bi bi-layers-half me-1"></i> <?php echo htmlspecialchars($q['format_name']); ?> (<?php echo htmlspecialchars($q['difficulty_level'] ?? 'Mixed'); ?>)
                                                    </span>
                                                <?php endif; ?>
                                                <span class="badge bg-<?php echo $qDiffClass; ?> bg-opacity-10 text-<?php echo $qDiffClass; ?> border border-<?php echo $qDiffClass; ?> border-opacity-25"><?php echo htmlspecialchars($qDiff); ?></span>
                                                <span class="badge bg-secondary">Marks: <?php echo intval($q['marks']); ?></span>
                                                <button type="button" class="btn btn-sm btn-outline-primary px-2 py-1 ms-1 q-edit-btn" title="Edit Question"
                                                        data-q="<?php echo htmlspecialchars(json_encode($editPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>">
                                                    <i class="bi bi-pencil-square"></i> Edit
                                                </button>
                                                <form method="POST" action="add_questions.php?exam_id=<?php echo $pre_selected_exam; ?>" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this question?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfTok); ?>">
                                                    <input type="hidden" name="delete_q" value="<?php echo $q['question_id']; ?>">
                                                    <input type="hidden" name="exam_id" value="<?php echo $pre_selected_exam; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1" title="Delete Question">
                                                        <i class="bi bi-trash"></i> Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                        <?php echo chronos_q_preview_html($q); ?>
                                    </div>
                                <?php endforeach; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <h5 class="fw-bold mb-3"><i class="bi bi-list-check me-2 text-primary"></i> Already Added Questions (0)</h5>
                    <div class="text-center py-4 text-muted rounded-3 border">No questions have been added to this exam yet. Use the form below to add new questions.</div>
                <?php endif; ?>
            </div>

            <!-- SECTION ADD / EDIT MODAL -->
            <div class="modal fade" id="sectionModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog">
                    <form method="POST" action="add_questions.php?exam_id=<?php echo (int)$pre_selected_exam; ?>" class="modal-content">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfTok); ?>">
                        <input type="hidden" name="section_action" id="secAction" value="add">
                        <input type="hidden" name="section_id" id="secId" value="">
                        <input type="hidden" name="exam_id" value="<?php echo (int)$pre_selected_exam; ?>">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold" id="secModalTitle"><i class="bi bi-collection me-2 text-primary"></i>Add Section</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <label class="form-label fw-bold small text-uppercase">Section Title</label>
                            <input type="text" class="form-control mb-3" name="section_title" id="secTitle" maxlength="150" placeholder="e.g. Section A - Multiple Choice" required>
                            <label class="form-label fw-bold small text-uppercase">Instructions for students (optional)</label>
                            <textarea class="form-control" name="section_instructions" id="secInstr" rows="3" placeholder="e.g. Answer all questions. Each question carries 1 mark."></textarea>
                            <div class="form-text">The number of questions and total marks are shown automatically.</div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary fw-bold" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-emerald fw-bold"><i class="bi bi-check2-circle me-1"></i> Save Section</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- EDIT QUESTION MODAL -->
            <div class="modal fade" id="editQuestionModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
                    <form method="POST" action="add_questions.php?exam_id=<?php echo $pre_selected_exam; ?>" enctype="multipart/form-data" class="modal-content" id="editQuestionForm">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfTok); ?>">
                        <input type="hidden" name="edit_q" id="editQId" value="">
                        <input type="hidden" name="exam_id" value="<?php echo $pre_selected_exam; ?>">
                        <input type="hidden" name="question_text" id="editQTextHidden">
                        <div class="modal-header">
                            <h5 class="modal-title fw-bold"><i class="bi bi-pencil-square me-2 text-primary"></i>Edit Question <span class="badge bg-primary bg-opacity-10 text-primary border border-primary border-opacity-25 ms-2" id="editQTypeBadge"></span></h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <label class="form-label">Question Text</label>
                            <div class="form-control q-editor mb-3" id="editQText" contenteditable="true" data-placeholder="Question text..." style="min-height:90px; max-height:200px; overflow-y:auto;"></div>
                            <div id="editLetterBlock">
                                <div class="row g-3 mb-3">
                                    <div class="col-md-6"><label class="form-label">Option A</label><input type="text" class="form-control" name="option_a" id="editQA" required></div>
                                    <div class="col-md-6"><label class="form-label">Option B</label><input type="text" class="form-control" name="option_b" id="editQB" required></div>
                                    <div class="col-md-6" id="editQCcol"><label class="form-label">Option C</label><input type="text" class="form-control" name="option_c" id="editQC" required></div>
                                    <div class="col-md-6" id="editQDcol"><label class="form-label">Option D</label><input type="text" class="form-control" name="option_d" id="editQD" required></div>
                                    <div class="col-md-4">
                                        <label class="form-label">Correct Answer</label>
                                        <select class="form-select" name="correct_option" id="editQCorrect" required>
                                            <option value="A">Option A</option><option value="B">Option B</option>
                                            <option value="C">Option C</option><option value="D">Option D</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div id="editTypeFields" class="mb-3"></div>
                            <div class="row g-3">
                                <div class="col-md-4"><label class="form-label">Marks</label><input type="number" class="form-control" name="marks" id="editQMarks" min="1" required></div>
                                <div class="col-md-4">
                                    <label class="form-label">Difficulty</label>
                                    <select class="form-select" name="difficulty" id="editQDiff">
                                        <option value="Easy">Easy</option><option value="Medium">Medium</option><option value="Hard">Hard</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Section</label>
                                    <select class="form-select" name="section_id" id="editQSection">
                                        <option value="">No section</option>
                                        <?php foreach ($exam_sections as $s): ?><option value="<?php echo (int)$s['section_id']; ?>"><?php echo htmlspecialchars($s['title']); ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Image (optional)</label>
                                    <div id="editQImgWrap" class="mb-2 d-none">
                                        <img id="editQImg" src="" alt="" style="max-height:120px; max-width:100%;" class="rounded border">
                                        <div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="remove_image" value="1" id="editQRemoveImg"><label class="form-check-label small" for="editQRemoveImg">Remove current image</label></div>
                                    </div>
                                    <input type="file" class="form-control" name="question_image" accept="image/png,image/jpeg,image/gif,image/webp">
                                    <div class="form-text">JPG, PNG, GIF or WEBP, up to 2 MB. Uploading a new image replaces the current one.</div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary fw-bold" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-emerald fw-bold"><i class="bi bi-check2-circle me-1"></i> Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <!-- MAIN GRID: MANUAL / VOICE FORM & BULK CSV UPLOAD -->
        <div class="row g-4">
            <div class="col-lg-8">
                <div class="card card-modern p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-plus-circle text-primary me-2"></i>Add Question (Voice Command AI)</h5>
                        <button type="button" class="btn btn-sm btn-danger fw-bold shadow-sm" id="startVoiceBtn">
                            <i class="bi bi-mic-fill me-1"></i> Voice Command Assistant
                        </button>
                    </div>

                    <!-- VOICE COMMAND CHEATSHEET (theme-aware; readable in all 3 themes) -->
                    <div class="voice-panel small mb-3">
                        <div class="voice-title mb-2"><i class="bi bi-mic-fill me-1 text-emerald"></i> Voice Commands Supported:</div>
                        <div class="row g-2 voice-cmds">
                            <div class="col-md-6"><code>"add question [text]"</code> or <code>"question [text]"</code></div>
                            <div class="col-md-6"><code>"add option A [text]"</code> / <code>"option B [text]"</code></div>
                            <div class="col-md-6"><code>"add correct answer [A/B/C/D]"</code></div>
                            <div class="col-md-6"><code>"submit"</code> or <code>"submit question"</code></div>
                            <div class="col-md-6"><code>"marks [number]"</code> / <code>"difficulty easy|medium|hard"</code></div>
                            <div class="col-md-6"><code>"clear question"</code> / <code>"clear options"</code></div>
                        </div>
                        <div id="voiceFeedbackText" class="voice-status mt-2" role="status" aria-live="polite"></div>
                    </div>

                    <form action="add_questions.php" method="POST" enctype="multipart/form-data" id="questionForm">
                        <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                        <input type="hidden" name="add_single_question" value="1">
                        <input type="hidden" name="exam_id" value="<?php echo $pre_selected_exam; ?>">
                        
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase mb-1">Question Text</label>

                            <!-- Rich Text Toolbar -->
                            <div class="btn-toolbar border border-bottom-0 p-1 rounded-top-2 gap-1 align-items-center" style="background-color: var(--table-header);" role="toolbar">
                                <div class="input-group input-group-sm me-1" style="width: 35px;" title="Text Color">
                                    <input type="color" class="form-control form-control-color p-0 border-0 bg-transparent" onchange="document.execCommand('foreColor', false, this.value);" value="#10b981" style="width: 30px; height: 30px; cursor: pointer;">
                                </div>
                                <div class="vr mx-1"></div>
                                <div class="btn-group btn-group-sm me-1" role="group">
                                    <button type="button" class="btn btn-outline-secondary" onclick="document.execCommand('bold', false, null);" title="Bold"><i class="bi bi-type-bold"></i></button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="document.execCommand('italic', false, null);" title="Italic"><i class="bi bi-type-italic"></i></button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="document.execCommand('underline', false, null);" title="Underline"><i class="bi bi-type-underline"></i></button>
                                </div>
                                <div class="vr mx-1"></div>
                                <div class="btn-group btn-group-sm me-1" role="group">
                                    <button type="button" class="btn btn-outline-secondary" onclick="document.execCommand('insertUnorderedList', false, null);" title="Bullet List"><i class="bi bi-list-ul"></i></button>
                                    <button type="button" class="btn btn-outline-secondary" onclick="document.execCommand('insertOrderedList', false, null);" title="Numbered List"><i class="bi bi-list-ol"></i></button>
                                </div>
                            </div>

                            <div class="form-control q-editor rounded-bottom-2" id="questionTextBox" contenteditable="true" data-placeholder="Type or dictate your question here..." style="min-height: 100px; max-height: 180px; overflow-y: auto;"></div>
                            <input type="hidden" name="question_text" id="hiddenQuestionText">
                        </div>

                        <!-- QUESTION TYPE SELECTOR (12 types) -->
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold small text-uppercase">Question Type</label>
                                <select class="form-select rounded-2" name="question_type" id="questionTypeSelect" onchange="setQuestionType(this.value)">
                                    <?php foreach (chronos_qtypes() as $tk => $tv): ?>
                                        <option value="<?php echo $tk; ?>"><?php echo htmlspecialchars($tv['label']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text" id="typeCaptionHint"></div>
                            </div>
                            <div class="col-md-6 mb-3" id="imageUploadCol">
                                <label class="form-label fw-bold small text-uppercase">Image <span id="imgReqStar" class="text-danger d-none">*</span> <span class="text-muted fw-normal text-lowercase">(optional)</span></label>
                                <input type="file" class="form-control rounded-2" name="question_image" id="questionImageInput" accept="image/png,image/jpeg,image/gif,image/webp">
                                <div class="form-text">Shown above the question. JPG, PNG, GIF or WEBP, up to 2 MB.</div>
                            </div>
                        </div>

                        <!-- OPTIONS A-D + CORRECT ANSWER: MCQ, True/False, Pseudocode, Image-Based -->
                        <div id="letterBlock">
                            <div class="row" id="optionsContainer">
                                <div class="col-md-6 mb-3" id="optA_col">
                                    <label class="form-label fw-bold small text-uppercase" id="optA_label">Option A</label>
                                    <input type="text" class="form-control rounded-2" name="option_a" id="inputOptA" placeholder="Enter option A content" required>
                                </div>
                                <div class="col-md-6 mb-3" id="optB_col">
                                    <label class="form-label fw-bold small text-uppercase" id="optB_label">Option B</label>
                                    <input type="text" class="form-control rounded-2" name="option_b" id="inputOptB" placeholder="Enter option B content" required>
                                </div>
                                <div class="col-md-6 mb-3" id="optC_col">
                                    <label class="form-label fw-bold small text-uppercase" id="optC_label">Option C</label>
                                    <input type="text" class="form-control rounded-2" name="option_c" id="inputOptC" placeholder="Enter option C content" required>
                                </div>
                                <div class="col-md-6 mb-3" id="optD_col">
                                    <label class="form-label fw-bold small text-uppercase" id="optD_label">Option D</label>
                                    <input type="text" class="form-control rounded-2" name="option_d" id="inputOptD" placeholder="Enter option D content" required>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label fw-bold small text-uppercase">Correct Answer</label>
                                    <select class="form-select rounded-2" name="correct_option" id="correctOptionSelect" required>
                                        <option value="">-- Select Correct Option --</option>
                                        <option value="A" id="optA_choice">Option A</option>
                                        <option value="B" id="optB_choice">Option B</option>
                                        <option value="C" id="optC_choice">Option C</option>
                                        <option value="D" id="optD_choice">Option D</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- Type specific fields (filled by JavaScript) -->
                        <div id="typeFields" class="mb-3"></div>

                        <div class="row">
                            <div class="<?php echo !empty($exam_formats) ? 'col-md-3' : 'col-md-6'; ?> mb-3">
                                <label class="form-label fw-bold small text-uppercase">Marks Awarded</label>
                                <input type="number" class="form-control rounded-2" name="marks" value="1" min="1" required>
                            </div>
                            <div class="<?php echo !empty($exam_formats) ? 'col-md-5' : 'col-md-6'; ?> mb-3">
                                <label class="form-label fw-bold small text-uppercase">Section</label>
                                <select class="form-select rounded-2" name="section_id" id="addSectionSelect" onchange="document.getElementById('newSectionWrap').classList.toggle('d-none', this.value !== 'new');">
                                    <option value="">No section</option>
                                    <?php foreach ($exam_sections as $s): ?>
                                        <option value="<?php echo (int)$s['section_id']; ?>"><?php echo htmlspecialchars($s['title']); ?></option>
                                    <?php endforeach; ?>
                                    <option value="new">+ Create a new section...</option>
                                </select>
                                <div id="newSectionWrap" class="mt-2 d-none">
                                    <input type="text" class="form-control rounded-2" name="new_section_title" maxlength="150" placeholder="New section title, e.g. Section B - Match the Following">
                                </div>
                            </div>
                            <?php if (!empty($exam_formats)): ?>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label fw-bold small text-uppercase">Target Format Set</label>
                                    <select class="form-select rounded-2 border-emerald" name="format_id">
                                        <option value="">All Sets (General)</option>
                                        <?php foreach ($exam_formats as $ef): ?>
                                            <option value="<?php echo $ef['format_id']; ?>">
                                                <?php echo htmlspecialchars($ef['format_name']); ?> (<?php echo htmlspecialchars($ef['difficulty_level'] ?? 'Mixed'); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label fw-bold small text-uppercase">Difficulty</label>
                                <select class="form-select rounded-2" name="difficulty" id="difficultySelect">
                                    <option value="Easy">Easy</option>
                                    <option value="Medium" selected>Medium</option>
                                    <option value="Hard">Hard</option>
                                </select>
                                <div class="form-text small">
                                    <?php if ($selected_exam_obj && intval($selected_exam_obj['timer_policy'] ?? 0) === 6): ?>
                                        This exam uses Timer Mode 6: Easy = <?php echo intval($selected_exam_obj['diff_easy_seconds']); ?>s,
                                        Medium = <?php echo intval($selected_exam_obj['diff_medium_seconds']); ?>s,
                                        Hard = <?php echo intval($selected_exam_obj['diff_hard_seconds']); ?>s.
                                    <?php else: ?>
                                        Only used when the exam's timer is Mode 6 (Difficulty-Based).
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-emerald w-100 fw-bold py-2.5 shadow-sm mt-3" <?php echo ($pre_selected_exam <= 0) ? 'disabled' : ''; ?>>
                            <i class="bi bi-plus-circle me-1"></i> <?php echo ($pre_selected_exam > 0) ? 'Save Question to Selected Exam' : 'Please Select an Exam Above First'; ?>
                        </button>
                    </form>
                </div>
            </div>

            <!-- BULK UPLOAD CSV CARD -->
            <div class="col-lg-4">
                <div class="card card-modern p-4">
                    <div class="mb-3">
                        <h5 class="fw-bold mb-0"><i class="bi bi-file-earmark-spreadsheet text-success me-2"></i>Bulk Upload (CSV)</h5>
                    </div>

                    <!-- Template dropdown -->
                    <div class="mb-3 p-3 rounded-3 border" style="background-color: var(--table-header);">
                        <label class="form-label fw-bold small text-uppercase mb-1">Download a Template</label>
                        <div class="input-group">
                            <select class="form-select" id="tplSelect">
                                <option value="all">All question types (mixed sample)</option>
                                <?php foreach (chronos_qtypes() as $tk => $tv): ?>
                                    <option value="<?php echo $tk; ?>"><?php echo htmlspecialchars($tv['label']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <a class="btn btn-outline-primary fw-bold" id="tplBtn" href="add_questions.php?download_template=all"><i class="bi bi-download me-1"></i> Download</a>
                        </div>
                        <div class="form-text small mt-2" id="tplTip"></div>
                    </div>

                    <form action="add_questions.php" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(chronos_csrf_token()); ?>">
                        <input type="hidden" name="bulk_questions" value="1">
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Select Target Exam</label>
                            <select class="form-select rounded-2" name="exam_id" required>
                                <option value="">-- Choose Exam --</option>
                                <?php foreach ($exams as $ex): ?>
                                    <option value="<?php echo $ex['exam_id']; ?>" <?php echo ($pre_selected_exam === intval($ex['exam_id'])) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($ex['title']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold small text-uppercase">Upload CSV File</label>
                            <input type="file" class="form-control rounded-2" name="csv_questions" accept=".csv" required>
                            <div class="form-text small mt-1">Questions are added in the same order as the rows. Rows with the same <code>Section</code> name are grouped into that section (created automatically). Old 8-column MCQ files still work.</div>
                        </div>
                        <?php if (!empty($exam_formats)): ?>
                            <div class="mb-3">
                                <label class="form-label fw-bold small text-uppercase">Assign Batch to Format Set (Optional)</label>
                                <select class="form-select rounded-2" name="bulk_format_id">
                                    <option value="">-- All Sets / General Pool --</option>
                                    <?php foreach ($exam_formats as $ef): ?>
                                        <option value="<?php echo $ef['format_id']; ?>">
                                            <?php echo htmlspecialchars($ef['format_name']); ?> (<?php echo htmlspecialchars($ef['difficulty_level'] ?? 'Mixed'); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-success w-100 fw-bold py-2 shadow-sm">Upload Question Batch</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Web Speech API Voice Command Parser Script -->
    <script>
        // ------------------------------------------------------------------
        // Voice Command Assistant
        // ------------------------------------------------------------------
        const questionForm   = document.getElementById('questionForm');
        const voiceBtn       = document.getElementById('startVoiceBtn');
        const questionBox    = document.getElementById('questionTextBox');
        const hiddenQuestion = document.getElementById('hiddenQuestionText');
        const voiceFeedback  = document.getElementById('voiceFeedbackText');

        // Always copy the editor content into the hidden field and block empty questions
        questionForm.addEventListener('submit', function (e) {
            if (!questionBox.textContent.trim()) {
                e.preventDefault();
                showVoiceFeedback('Please enter the question text first.', 'error');
                questionBox.focus();
                return;
            }
            hiddenQuestion.value = questionBox.innerHTML;
        });

        function showVoiceFeedback(msg, kind) {
            if (!voiceFeedback) return;
            voiceFeedback.className = 'voice-status mt-2' + (kind === 'error' ? ' is-error' : kind === 'live' ? ' is-live' : '');
            voiceFeedback.textContent = '';
            const icon = document.createElement('i');
            icon.className = 'bi me-1 ' + (kind === 'error' ? 'bi-exclamation-triangle-fill' : kind === 'live' ? 'bi-soundwave' : 'bi-check-circle-fill');
            voiceFeedback.appendChild(icon);
            voiceFeedback.appendChild(document.createTextNode(msg));   // textContent => never interpreted as HTML
        }

        const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;

        if (!SpeechRec) {
            voiceBtn.disabled = true;
            voiceBtn.title = 'Voice input is not supported in this browser';
            showVoiceFeedback('Voice input needs Google Chrome or Microsoft Edge. Your browser does not support it.', 'error');
        } else {
            const LETTERS = { a:'A', ay:'A', '1':'A', one:'A', b:'B', be:'B', bee:'B', '2':'B', two:'B',
                              c:'C', see:'C', sea:'C', '3':'C', three:'C', d:'D', dee:'D', '4':'D', four:'D' };
            const LETTER_RE = '(a|b|c|d|1|2|3|4|one|two|three|four|ay|be|bee|see|sea|dee)';
            const NUMBERS = { one:1, two:2, three:3, four:4, five:5, six:6, seven:7, eight:8, nine:9, ten:10 };

            const recognition = new SpeechRec();
            recognition.lang = 'en-IN';
            recognition.continuous = true;
            recognition.interimResults = true;
            recognition.maxAlternatives = 1;

            let wantListening = false;
            let lastStart = 0, quickEnds = 0;

            function setBtn(on) {
                voiceBtn.classList.toggle('is-listening', on);
                voiceBtn.classList.toggle('btn-danger', !on);
                voiceBtn.classList.toggle('btn-warning', on);
                voiceBtn.classList.toggle('text-dark', on);
                voiceBtn.innerHTML = on
                    ? '<span class="spinner-grow spinner-grow-sm me-1"></span> Listening... (click to stop)'
                    : '<i class="bi bi-mic-fill me-1"></i> Voice Command Assistant';
                voiceBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
            }

            function startListening() {
                wantListening = true; quickEnds = 0;
                try { recognition.start(); } catch (e) { /* already started */ }
            }
            function stopListening() {
                wantListening = false;
                try { recognition.stop(); } catch (e) {}
                setBtn(false);
            }

            voiceBtn.addEventListener('click', () => { wantListening ? stopListening() : startListening(); });
            window.addEventListener('beforeunload', () => { wantListening = false; try { recognition.abort(); } catch (e) {} });

            recognition.onstart = () => {
                lastStart = Date.now();
                setBtn(true);
                showVoiceFeedback('Listening... say e.g. "question what is dropout" or "option A overfitting".', 'live');
            };

            recognition.onend = () => {
                // Chrome ends a session after a pause; keep going while the teacher has not pressed stop
                if (!wantListening) { setBtn(false); return; }
                quickEnds = (Date.now() - lastStart < 800) ? quickEnds + 1 : 0;
                if (quickEnds >= 4) {
                    stopListening();
                    showVoiceFeedback('Voice input stopped unexpectedly. Check your microphone and click the button again.', 'error');
                    return;
                }
                setTimeout(() => { if (wantListening) { try { recognition.start(); } catch (e) {} } }, 250);
            };

            recognition.onerror = (ev) => {
                const err = ev.error;
                if (err === 'no-speech' || err === 'aborted') return;       // normal; onend restarts
                if (err === 'not-allowed' || err === 'service-not-allowed') {
                    stopListening();
                    showVoiceFeedback('Microphone access is blocked. Click the lock icon in the address bar, allow the microphone, then try again.', 'error');
                } else if (err === 'audio-capture') {
                    stopListening();
                    showVoiceFeedback('No microphone was found. Connect one and try again.', 'error');
                } else if (err === 'network') {
                    stopListening();
                    showVoiceFeedback('Voice recognition needs an internet connection (Chrome sends audio to Google). Please check your network.', 'error');
                } else {
                    showVoiceFeedback('Voice error: ' + err, 'error');
                }
            };

            recognition.onresult = (event) => {
                let interim = '';
                for (let i = event.resultIndex; i < event.results.length; i++) {
                    const r = event.results[i];
                    if (r.isFinal) { handleTranscript(r[0].transcript); }
                    else { interim += r[0].transcript; }
                }
                if (interim.trim()) showVoiceFeedback('Hearing: "' + interim.trim() + '"', 'live');
            };

            const cap = (t) => t ? t.charAt(0).toUpperCase() + t.slice(1) : t;
            const trimEnd = (t) => t.replace(/[\s.,!?;:]+$/, '').trim();

            function setOption(letter, text) {
                const input = document.getElementById('inputOpt' + letter);
                const col = document.getElementById('opt' + letter + '_col');
                if (!input || (col && col.style.display === 'none')) {
                    showVoiceFeedback('Option ' + letter + ' is not used for this question format.', 'error'); return;
                }
                if (input.readOnly) {
                    showVoiceFeedback('Option ' + letter + ' is fixed for this question format.', 'error'); return;
                }
                if (!text) { showVoiceFeedback('Say the text after "option ' + letter + '".', 'error'); return; }
                input.value = cap(trimEnd(text));
                showVoiceFeedback('Option ' + letter + ' set: "' + input.value + '"');
            }

            function submitByVoice() {
                const select = document.getElementById('correctOptionSelect');
                const missing = [];
                if (!questionBox.textContent.trim()) missing.push('question');
                ['A', 'B', 'C', 'D'].forEach(L => {
                    const col = document.getElementById('opt' + L + '_col');
                    const inp = document.getElementById('inputOpt' + L);
                    if (col && col.style.display !== 'none' && inp && !inp.value.trim()) missing.push('option ' + L);
                });
                if (!select.value) missing.push('correct answer');
                if (missing.length) { showVoiceFeedback('Cannot submit yet. Missing: ' + missing.join(', ') + '.', 'error'); return; }
                const submitBtn = questionForm.querySelector('button[type="submit"]');
                if (submitBtn && submitBtn.disabled) { showVoiceFeedback('Select a target exam above first.', 'error'); return; }
                showVoiceFeedback('Submitting question...');
                stopListening();
                hiddenQuestion.value = questionBox.innerHTML;
                if (questionForm.requestSubmit) questionForm.requestSubmit(); else questionForm.submit();
            }

            function handleTranscript(raw) {
                const original = raw.replace(/\s+/g, ' ').trim();
                if (!original) return;
                const t = trimEnd(original);
                let m;

                if (/^(?:please\s+)?(?:submit|save)(?:\s+(?:the\s+)?question)?$/i.test(t)) { submitByVoice(); return; }

                if (/^clear\s+(?:the\s+)?question/i.test(t)) {
                    questionBox.textContent = ''; hiddenQuestion.value = '';
                    showVoiceFeedback('Question field cleared.'); return;
                }
                if (/^(?:clear|reset)\s+(?:the\s+)?(?:all\s+)?options?/i.test(t)) {
                    ['A', 'B', 'C', 'D'].forEach(L => { const i = document.getElementById('inputOpt' + L); if (i && !i.readOnly) i.value = ''; });
                    showVoiceFeedback('All editable option fields cleared.'); return;
                }

                if ((m = t.match(new RegExp('(?:correct|right)\\s+(?:answer|option)\\s*(?:is|:)?\\s*(?:option\\s+)?' + LETTER_RE + '\\b', 'i'))) ||
                    (m = t.match(new RegExp('^answer\\s+(?:is\\s+)?(?:option\\s+)?' + LETTER_RE + '$', 'i')))) {
                    const L = LETTERS[m[1].toLowerCase()];
                    const col = document.getElementById('opt' + L + '_col');
                    if (col && col.style.display === 'none') { showVoiceFeedback('Option ' + L + ' is not used for this question format.', 'error'); return; }
                    document.getElementById('correctOptionSelect').value = L;
                    showVoiceFeedback('Correct answer set to Option ' + L + '.'); return;
                }

                if ((m = t.match(/^(?:set\s+)?marks?\s*(?:to|is|:)?\s*(\d+|one|two|three|four|five|six|seven|eight|nine|ten)$/i))) {
                    const v = NUMBERS[m[1].toLowerCase()] || parseInt(m[1], 10);
                    const marksInput = questionForm.querySelector('input[name="marks"]');
                    if (v >= 1 && marksInput) { marksInput.value = v; showVoiceFeedback('Marks set to ' + v + '.'); }
                    return;
                }

                if ((m = t.match(/^(?:set\s+)?difficulty\s*(?:to|is|:)?\s*(easy|medium|hard)$/i))) {
                    const d = cap(m[1].toLowerCase());
                    document.getElementById('difficultySelect').value = d;
                    showVoiceFeedback('Difficulty set to ' + d + '.'); return;
                }

                if ((m = original.match(new RegExp('^(?:add\\s+)?option\\s+' + LETTER_RE + '\\b[\\s:,\\-]*(.*)$', 'i')))) {
                    setOption(LETTERS[m[1].toLowerCase()], m[2].trim()); return;
                }

                if ((m = original.match(/^(?:add\s+)?question\b[\s:,\-]*(.*)$/i))) {
                    const text = cap(m[1].trim());
                    if (!text) { showVoiceFeedback('Say the question after the word "question".', 'error'); return; }
                    questionBox.textContent = text;
                    showVoiceFeedback('Question set: "' + text + '"'); return;
                }

                // Anything else is plain dictation appended to the question
                const prev = questionBox.textContent.trim();
                questionBox.textContent = prev ? prev + ' ' + original : cap(original);
                showVoiceFeedback('Added to question: "' + original + '"');
            }
        }

        function updateQuestionCountBadge() {
            let select = document.getElementById('examSelectDropdown');
            let opt = select.options[select.selectedIndex];
            let count = opt.getAttribute('data-count');
            let infoBox = document.getElementById('selectedExamCountInfo');
            if (count !== null && count !== "") {
                infoBox.innerHTML = `<i class="bi bi-check-circle-fill text-success me-1"></i> This exam currently has <strong>${count}</strong> questions added.`;
            } else {
                infoBox.innerHTML = `<i class="bi bi-info-circle me-1"></i> Choose an exam to display its active question list below.`;
            }
        }
        window.addEventListener('DOMContentLoaded', updateQuestionCountBadge);

        // ------------------------------------------------------------------
        // Question types: dynamic fields (shared by the Add form and the Edit modal)
        // ------------------------------------------------------------------
        const Q_CAPTIONS = <?php echo json_encode(array_map(function ($t) { return $t['caption']; }, chronos_qtypes()), JSON_UNESCAPED_UNICODE); ?>;
        const LETTER_TYPES = ['mcq', 'tf', 'pseudocode', 'image'];
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const lbl = t => `<label class="form-label fw-bold small text-uppercase">${t}</label>`;

        function renderTypeFields(type, d, el) {
            d = d || {}; let h = '';
            if (type === 'msq') {
                const o = d.options || [], c = (d.correct || []).map(String);
                h += lbl('Options - tick every correct one (up to 6, leave unused rows empty)');
                for (let i = 0; i < 6; i++) {
                    h += `<div class="input-group mb-2"><div class="input-group-text"><input class="form-check-input mt-0" type="checkbox" name="msq_correct[]" value="${i}" ${c.includes(String(i)) ? 'checked' : ''} title="Correct"></div>
                          <input type="text" class="form-control" name="msq_opt[]" maxlength="255" placeholder="Option ${String.fromCharCode(65 + i)}" value="${esc(o[i] || '')}"></div>`;
                }
            } else if (type === 'fib') {
                const b = (d.blanks && d.blanks.length) ? d.blanks.map(x => x.join('; ')) : ['', ''];
                h += lbl('Correct answer for each blank, in order');
                h += `<div class="form-text mb-2">Type <code>___</code> (three underscores) in the question wherever a blank goes. Separate accepted alternatives with <code>;</code> (e.g. <code>Paris; paris</code>).</div><div class="fib-rows">`;
                b.forEach((v, i) => { h += fibRow(i, v); });
                h += `</div><button type="button" class="btn btn-sm btn-outline-secondary mb-2" onclick="addFibRow(this)"><i class="bi bi-plus-lg"></i> Add blank</button>
                      <label class="d-flex align-items-center gap-2 small"><input class="form-check-input mt-0" type="checkbox" name="fib_case" value="1" ${d.case_sensitive ? 'checked' : ''}> Case-sensitive answers</label>`;
            } else if (type === 'match') {
                const p = d.pairs || [];
                h += lbl('Matching pairs (2 to 6)');
                h += `<div class="form-text mb-2">Students see the left items fixed and drag the shuffled right items onto them.</div>`;
                for (let i = 0; i < 6; i++) {
                    h += `<div class="row g-2 mb-2"><div class="col-6"><input type="text" class="form-control" name="match_l[]" maxlength="255" placeholder="Left item ${i + 1}" value="${esc((p[i] || {}).l || '')}"></div>
                          <div class="col-6"><input type="text" class="form-control" name="match_r[]" maxlength="255" placeholder="Matching right item ${i + 1}" value="${esc((p[i] || {}).r || '')}"></div></div>`;
                }
                h += lbl('Extra wrong choices (optional, one per line)') + `<textarea class="form-control" name="match_extra" rows="2">${esc((d.distractors || []).join('\n'))}</textarea>`;
            } else if (type === 'numerical') {
                h += `<div class="row g-3"><div class="col-md-4">${lbl('Correct answer')}<input type="text" inputmode="decimal" class="form-control" name="num_answer" value="${esc(d.answer != null ? d.answer : '')}" required></div>
                      <div class="col-md-4">${lbl('Allowed tolerance (±)')}<input type="text" inputmode="decimal" class="form-control" name="num_tolerance" placeholder="0" value="${esc(d.tolerance || '')}"></div>
                      <div class="col-md-4">${lbl('Unit (optional)')}<input type="text" class="form-control" name="num_unit" maxlength="20" placeholder="e.g. m/s" value="${esc(d.unit || '')}"></div></div>
                      <div class="form-text">An on-screen calculator can be enabled per exam in the exam settings.</div>`;
            } else if (type === 'pseudocode') {
                h += `<div class="row g-3"><div class="col-md-5">${lbl('Pseudocode question kind')}<select class="form-select" name="pc_subtype">
                        ${[['output','Output Prediction'],['error','Find the Error'],['complete','Complete the Code']].map(x => `<option value="${x[0]}" ${(d.subtype || 'output') === x[0] ? 'selected' : ''}>${x[1]}</option>`).join('')}</select></div>
                      <div class="col-12">${lbl('Pseudocode / code shown to the student')}<textarea class="form-control font-monospace" name="pc_code" rows="6" spellcheck="false" required>${esc(d.code || '')}</textarea>
                      <div class="form-text">Use options A-D above for the answer choices. For "Complete the Code" write <code>_____</code> where the code is missing.</div></div></div>`;
            } else if (type === 'coding') {
                h += `<div class="row g-3"><div class="col-md-4">${lbl('Language')}<input class="form-control" name="code_lang" list="langList" maxlength="20" value="${esc(d.language || 'python')}"><datalist id="langList"><option>python</option><option>java</option><option>c</option><option>cpp</option><option>javascript</option><option>php</option><option>sql</option></datalist></div>
                      <div class="col-12">${lbl('Starter code (optional)')}<textarea class="form-control font-monospace" name="code_starter" rows="4" spellcheck="false">${esc(d.starter || '')}</textarea></div>
                      <div class="col-12">${lbl('Expected output / marking guide (teacher only)')}<textarea class="form-control" name="code_expected" rows="2">${esc(d.expected || '')}</textarea>
                      <div class="form-text">Students get a code editor. The teacher marks coding answers on the marking page.</div></div></div>`;
            } else if (type === 'short') {
                h += `${lbl('Accepted answers (one per line)')}<textarea class="form-control mb-2" name="short_answers" rows="3" placeholder="HTTP&#10;HyperText Transfer Protocol">${esc((d.answers || []).join('\n'))}</textarea>
                      <div class="row g-3"><div class="col-md-6">${lbl('Matching')}<select class="form-select" name="short_match"><option value="exact" ${d.match !== 'contains' ? 'selected' : ''}>Answer must equal an accepted answer</option><option value="contains" ${d.match === 'contains' ? 'selected' : ''}>Answer must contain an accepted keyword</option></select></div></div>
                      <div class="form-text">Capitals and extra spaces are ignored. Leave the list empty if the teacher should mark it manually.</div>`;
            } else if (type === 'essay') {
                h += `<div class="row g-3"><div class="col-md-4">${lbl('Word limit (0 = none)')}<input type="number" class="form-control" name="essay_limit" min="0" value="${esc(d.word_limit || 0)}"></div>
                      <div class="col-12">${lbl('Marking guide (teacher only, optional)')}<textarea class="form-control" name="essay_rubric" rows="3">${esc(d.rubric || '')}</textarea>
                      <div class="form-text">Essays are marked by the teacher on the marking page.</div></div></div>`;
            } else if (type === 'order') {
                const it = d.items || [];
                h += lbl('Items - enter them in the CORRECT order (2 to 6)');
                h += `<div class="form-text mb-2">Students see them shuffled and drag them into order.</div>`;
                for (let i = 0; i < 6; i++) h += `<div class="input-group mb-2"><span class="input-group-text">${i + 1}</span><input type="text" class="form-control" name="order_item[]" maxlength="255" placeholder="Step ${i + 1}" value="${esc(it[i] || '')}"></div>`;
            }
            el.innerHTML = h;
        }
        function fibRow(i, v) { return `<div class="input-group mb-2"><span class="input-group-text">Blank ${i + 1}</span><input type="text" class="form-control" name="fib_ans[]" maxlength="255" value="${esc(v || '')}" placeholder="Correct answer; alternative"></div>`; }
        function addFibRow(btn) { const box = btn.previousElementSibling; box.insertAdjacentHTML('beforeend', fibRow(box.children.length, '')); }

        function toggleBlock(block, show) {
            block.style.display = show ? '' : 'none';
            block.querySelectorAll('input,select,textarea').forEach(i => { i.disabled = !show; });
        }

        // ---- Add form -----------------------------------------------------
        let _curType = 'mcq';
        function setQuestionType(type) {
            if (!Q_CAPTIONS[type]) type = 'mcq';
            document.getElementById('questionTypeSelect').value = type;
            const letter = LETTER_TYPES.includes(type);
            toggleBlock(document.getElementById('letterBlock'), letter);
            const optA = document.getElementById('inputOptA'), optB = document.getElementById('inputOptB');
            const optC = document.getElementById('inputOptC'), optD = document.getElementById('inputOptD');
            const colC = document.getElementById('optC_col'), colD = document.getElementById('optD_col');
            const chC = document.getElementById('optC_choice'), chD = document.getElementById('optD_choice');
            const sel = document.getElementById('correctOptionSelect');
            if (letter) {
                if (type === 'tf') {
                    optA.value = 'True'; optB.value = 'False'; optC.value = 'N/A'; optD.value = 'N/A';
                    optA.readOnly = optB.readOnly = true;
                    colC.style.display = colD.style.display = 'none'; chC.style.display = chD.style.display = 'none';
                    optC.disabled = optD.disabled = true;
                    document.getElementById('optA_choice').textContent = 'Option A (True)';
                    document.getElementById('optB_choice').textContent = 'Option B (False)';
                    if (!['A', 'B'].includes(sel.value)) sel.value = 'A';
                } else {
                    if (_curType === 'tf') { optA.value = optB.value = optC.value = optD.value = ''; sel.value = ''; }
                    optA.readOnly = optB.readOnly = false;
                    colC.style.display = colD.style.display = 'block'; chC.style.display = chD.style.display = 'block';
                    document.getElementById('optA_choice').textContent = 'Option A';
                    document.getElementById('optB_choice').textContent = 'Option B';
                }
            }
            renderTypeFields(type, {}, document.getElementById('typeFields'));
            document.getElementById('typeCaptionHint').innerHTML = 'Students will see the heading: <strong>' + esc(Q_CAPTIONS[type]) + '</strong>';
            const img = document.getElementById('questionImageInput');
            img.required = (type === 'image');
            document.getElementById('imgReqStar').classList.toggle('d-none', type !== 'image');
            _curType = type;
        }
        document.addEventListener('DOMContentLoaded', () => setQuestionType('mcq'));

        // Live SVG Clock Hands Sync
        function syncQClock() {
            const now = new Date();
            const hours = now.getHours() % 12;
            const minutes = now.getMinutes();
            const seconds = now.getSeconds();

            const hourDeg = (hours * 30) + (minutes * 0.5);
            const minDeg = (minutes * 6) + (seconds * 0.1);
            const secDeg = seconds * 6;

            const hEl = document.getElementById('qClockHour');
            const mEl = document.getElementById('qClockMinute');
            const sEl = document.getElementById('qClockSecond');

            if (hEl) hEl.style.transform = `rotate(${hourDeg}deg)`;
            if (mEl) mEl.style.transform = `rotate(${minDeg}deg)`;
            if (sEl) sEl.style.transform = `rotate(${secDeg}deg)`;
        }

        syncQClock();
        setInterval(syncQClock, 1000);

        // ------------------------------------------------------------------
        // "Already Added Questions" dropdown (click header to open / close)
        // ------------------------------------------------------------------
        (function () {
            const btn = document.getElementById('qAccToggle');
            const body = document.getElementById('qAccBody');
            if (!btn || !body) return;
            const key = 'chronos_qacc_' + (new URLSearchParams(location.search).get('exam_id') || '0');

            function setOpen(open, remember) {
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                body.classList.toggle('open', open);
                body.inert = !open;                         // hidden Edit/Delete buttons cannot be tabbed to
                if (remember) { try { sessionStorage.setItem(key, open ? '1' : '0'); } catch (e) {} }
            }
            btn.addEventListener('click', () => setOpen(btn.getAttribute('aria-expanded') !== 'true', true));

            // Closed by default; stay open after an Edit / Delete reload
            let wasOpen = false;
            try { wasOpen = sessionStorage.getItem(key) === '1'; } catch (e) {}
            setOpen(false, false);
            if (wasOpen) requestAnimationFrame(() => requestAnimationFrame(() => setOpen(true, false)));
        })();

        // ------------------------------------------------------------------
        // Edit question modal (all types)
        // ------------------------------------------------------------------
        (function () {
            const modalEl = document.getElementById('editQuestionModal');
            if (!modalEl) return;
            const editor = document.getElementById('editQText');
            const typeNames = <?php echo json_encode(array_map(function ($t) { return $t['label']; }, chronos_qtypes()), JSON_UNESCAPED_UNICODE); ?>;
            document.querySelectorAll('.q-edit-btn').forEach(function (b) {
                b.addEventListener('click', function () {
                    let d; try { d = JSON.parse(b.getAttribute('data-q')); } catch (e) { return; }
                    const type = d.type || 'mcq';
                    document.getElementById('editQId').value = d.id;
                    document.getElementById('editQTypeBadge').textContent = typeNames[type] || type;
                    editor.innerHTML = d.text || '';
                    const letter = LETTER_TYPES.includes(type);
                    toggleBlock(document.getElementById('editLetterBlock'), letter);
                    const isTf = (type === 'tf');
                    ['A', 'B', 'C', 'D'].forEach(L => { document.getElementById('editQ' + L).value = d[L.toLowerCase()] || ''; });
                    document.getElementById('editQA').readOnly = document.getElementById('editQB').readOnly = isTf;
                    document.getElementById('editQCcol').style.display = document.getElementById('editQDcol').style.display = isTf ? 'none' : '';
                    if (isTf) { document.getElementById('editQC').disabled = document.getElementById('editQD').disabled = true;
                        document.querySelectorAll('#editQCorrect option').forEach(o => { o.hidden = (o.value === 'C' || o.value === 'D'); }); }
                    else { document.querySelectorAll('#editQCorrect option').forEach(o => { o.hidden = false; }); }
                    document.getElementById('editQCorrect').value = d.correct || 'A';
                    renderTypeFields(type, d.data, document.getElementById('editTypeFields'));
                    document.getElementById('editQMarks').value = d.marks || 1;
                    document.getElementById('editQDiff').value = d.difficulty || 'Medium';
                    document.getElementById('editQSection').value = d.section_id ? String(d.section_id) : '';
                    const wrap = document.getElementById('editQImgWrap');
                    document.getElementById('editQRemoveImg').checked = false;
                    if (d.image) { document.getElementById('editQImg').src = d.image; wrap.classList.remove('d-none'); } else { wrap.classList.add('d-none'); }
                    modalEl.querySelector('input[type=file]').value = '';
                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                });
            });
            document.getElementById('editQuestionForm').addEventListener('submit', function (e) {
                if (!editor.textContent.trim()) { e.preventDefault(); editor.focus(); return; }
                document.getElementById('editQTextHidden').value = editor.innerHTML;
            });
        })();

        // ------------------------------------------------------------------
        // Sections modal
        // ------------------------------------------------------------------
        (function () {
            const m = document.getElementById('sectionModal'); if (!m) return;
            const open = (mode, d) => {
                document.getElementById('secAction').value = mode;
                document.getElementById('secId').value = d ? d.id : '';
                document.getElementById('secTitle').value = d ? d.title : '';
                document.getElementById('secInstr').value = d ? (d.instructions || '') : '';
                document.getElementById('secModalTitle').innerHTML = '<i class="bi bi-collection me-2 text-primary"></i>' + (mode === 'add' ? 'Add Section' : 'Edit Section');
                bootstrap.Modal.getOrCreateInstance(m).show();
            };
            const add = document.getElementById('addSectionBtn'); if (add) add.addEventListener('click', () => open('add', null));
            document.querySelectorAll('.sec-edit-btn').forEach(b => b.addEventListener('click', () => { try { open('edit', JSON.parse(b.getAttribute('data-sec'))); } catch (e) {} }));
        })();

        // ------------------------------------------------------------------
        // Drag & drop ordering (SortableJS): reorder questions, move between sections, reorder sections
        // ------------------------------------------------------------------
        (function () {
            const root = document.getElementById('qList');
            if (!root || typeof Sortable === 'undefined') return;
            const status = document.getElementById('orderStatus');
            function refresh() {
                let n = 0;
                root.querySelectorAll('.q-sec').forEach(sec => {
                    let cnt = 0, marks = 0;
                    sec.querySelectorAll('.q-item').forEach(it => { n++; cnt++; marks += parseInt(it.dataset.marks || '0', 10); const no = it.querySelector('.q-no'); if (no) no.textContent = 'Q' + n; });
                    sec.querySelector('.sec-count').textContent = cnt; sec.querySelector('.sec-marks').textContent = marks;
                });
            }
            function save() {
                const payload = [...root.querySelectorAll('.q-sec')].map(sec => ({ section_id: parseInt(sec.dataset.sectionId, 10), ids: [...sec.querySelectorAll('.q-item')].map(i => parseInt(i.dataset.qid, 10)) }));
                const fd = new FormData();
                fd.append('ajax_reorder', '1'); fd.append('exam_id', root.dataset.exam); fd.append('csrf_token', root.dataset.csrf); fd.append('order', JSON.stringify(payload));
                status.textContent = 'Saving order...';
                fetch('add_questions.php?exam_id=' + root.dataset.exam, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(r => r.json()).then(d => { status.textContent = d.ok ? 'Order saved' : (d.error || 'Could not save'); setTimeout(() => { status.textContent = ''; }, 2500); })
                    .catch(() => { status.textContent = 'Could not save the order'; });
            }
            root.querySelectorAll('.q-sec-list').forEach(list => Sortable.create(list, {
                group: 'questions', handle: '.q-handle', animation: 150, ghostClass: 'q-ghost',
                onEnd: () => { refresh(); save(); }
            }));
            Sortable.create(root, { handle: '.q-sec-handle', animation: 150, draggable: '.q-sec', filter: '[data-section-id="0"]',
                onMove: ev => ev.related.dataset.sectionId !== '0', onEnd: () => { refresh(); save(); } });
            refresh();
        })();

        // ------------------------------------------------------------------
        // Bulk upload: template dropdown
        // ------------------------------------------------------------------
        (function () {
            const sel = document.getElementById('tplSelect'); if (!sel) return;
            const tips = {
                all: 'Columns: Section, Type, Question, OptA-OptF, Answer, Marks, Difficulty, Extra. Row order = question order. Delete the sample rows you do not need.',
                mcq: 'OptA-OptD = choices. Answer = A, B, C or D.',
                msq: 'OptA-OptF = choices. Answer = all correct letters separated by | (e.g. A|C).',
                tf: 'Answer = True or False. Option columns are not needed.',
                fib: 'Put ___ in the Question for each blank. Answer = one answer per blank separated by |; alternatives separated by ; (e.g. Paris;paris|Rome). Extra = case for case-sensitive.',
                match: 'OptA-OptF = pairs written left=>right (2 to 6 pairs). Answer (optional) = extra wrong choices separated by |.',
                numerical: 'Answer = the number. Extra = allowed tolerance (e.g. 0.01).',
                pseudocode: 'Put the code between ``` lines inside Question. OptA-OptD + Answer letter. Extra = output, error or complete.',
                coding: 'Optional starter code between ``` in Question. Answer = expected output (teacher only). Extra = language. Marked by the teacher.',
                short: 'Answer = accepted answers separated by |. Extra = exact or contains. Leave Answer empty for manual marking.',
                essay: 'Answer = optional marking guide. Extra = word limit. Marked by the teacher.',
                order: 'OptA-OptF = the items in the CORRECT order (2 to 6). Students see them shuffled.',
                image: 'Same as MCQ. Extra = image path (optional); you can also attach the image later with Edit.'
            };
            const btn = document.getElementById('tplBtn'), tip = document.getElementById('tplTip');
            function upd() { btn.href = 'add_questions.php?download_template=' + encodeURIComponent(sel.value); tip.textContent = tips[sel.value] || ''; }
            sel.addEventListener('change', upd); upd();
        })();
    </script>
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
</body>
</html>
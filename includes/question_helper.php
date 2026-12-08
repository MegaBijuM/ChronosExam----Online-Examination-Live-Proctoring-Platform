<?php
/**
 * ChronosExam - Question Types helper
 * Shared by add_questions.php, take_exam.php, submit_exam.php, review/result pages and the essay marking page.
 *
 * Storage model
 *  questions.question_type   : key from chronos_qtypes()
 *  questions.question_data   : JSON, shape depends on type (see chronos_grade_question)
 *  questions.image_path      : optional image shown above the question (any type; required for "image")
 *  questions.section_id      : exam_sections.section_id (NULL = no section)
 *  questions.sort_order      : teacher-controlled order inside the exam
 *  attempt_questions.answered_option : letter for single-choice types, 'ANS' marker for the others (keeps counts working)
 *  attempt_questions.answer_data     : JSON with the student's answer for non single-choice types
 *  attempt_questions.marks_awarded / eval_status / teacher_feedback : manual marking
 */

if (!function_exists('chronos_qtypes')) {

/** Registry of all question types. auto = can be graded by the server without a teacher. */
function chronos_qtypes() {
    return [
        'mcq'       => ['label' => 'Multiple Choice (MCQ)',       'caption' => 'Choose the correct answer',                 'auto' => true,  'icon' => 'bi-ui-radios'],
        'msq'       => ['label' => 'Multiple Select',             'caption' => 'Select ALL the correct options',            'auto' => true,  'icon' => 'bi-ui-checks'],
        'tf'        => ['label' => 'True or False',               'caption' => 'State whether the statement is True or False', 'auto' => true, 'icon' => 'bi-toggle2-on'],
        'fib'       => ['label' => 'Fill in the Blanks',          'caption' => 'Fill in the blanks',                        'auto' => true,  'icon' => 'bi-input-cursor-text'],
        'match'     => ['label' => 'Match the Following',         'caption' => 'Match the following',                       'auto' => true,  'icon' => 'bi-arrow-left-right'],
        'numerical' => ['label' => 'Numerical / Mathematics',     'caption' => 'Solve and enter the numerical answer',      'auto' => true,  'icon' => 'bi-calculator'],
        'pseudocode'=> ['label' => 'Pseudocode',                  'caption' => 'Pseudocode',                                'auto' => true,  'icon' => 'bi-braces'],
        'coding'    => ['label' => 'Programming / Coding',        'caption' => 'Write the program',                         'auto' => false, 'icon' => 'bi-code-slash'],
        'short'     => ['label' => 'Short Answer',                'caption' => 'Write a short answer',                      'auto' => true,  'icon' => 'bi-chat-left-text'],
        'essay'     => ['label' => 'Essay / Long Answer',         'caption' => 'Answer in detail',                          'auto' => false, 'icon' => 'bi-file-earmark-text'],
        'order'     => ['label' => 'Arrange in Correct Order',    'caption' => 'Arrange in the correct order',              'auto' => true,  'icon' => 'bi-list-ol'],
        'image'     => ['label' => 'Image-Based',                 'caption' => 'Look at the image and answer',              'auto' => true,  'icon' => 'bi-image'],
    ];
}

function chronos_qtype_key($t) {
    $t = strtolower(trim((string)$t));
    $alias = ['multiple choice'=>'mcq','multiple select'=>'msq','true/false'=>'tf','true or false'=>'tf','truefalse'=>'tf',
              'fill'=>'fib','blanks'=>'fib','fill in the blanks'=>'fib','match the following'=>'match','matching'=>'match',
              'numeric'=>'numerical','math'=>'numerical','maths'=>'numerical','code'=>'coding','programming'=>'coding',
              'long'=>'essay','long answer'=>'essay','arrange'=>'order','ordering'=>'order','sequence'=>'order','image-based'=>'image'];
    if (isset($alias[$t])) $t = $alias[$t];
    return isset(chronos_qtypes()[$t]) ? $t : 'mcq';
}

function chronos_qtype_label($t)   { $r = chronos_qtypes(); $t = chronos_qtype_key($t); return $r[$t]['label']; }
function chronos_qtype_caption($t) { $r = chronos_qtypes(); $t = chronos_qtype_key($t); return $r[$t]['caption']; }
function chronos_qtype_icon($t)    { $r = chronos_qtypes(); $t = chronos_qtype_key($t); return $r[$t]['icon']; }

/** Types whose answer is a single option letter (stored in attempt_questions.answered_option). */
function chronos_qtype_is_letter($t) { return in_array(chronos_qtype_key($t), ['mcq','tf','pseudocode','image'], true); }

/** Decode question_data JSON into an array (always returns an array). */
function chronos_qdata($q) {
    $raw = is_array($q) ? ($q['question_data'] ?? '') : (string)$q;
    if ($raw === null || $raw === '') return [];
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/* ------------------------------------------------------------------ */
/*  Schema (auto-migration, safe to run repeatedly)                    */
/* ------------------------------------------------------------------ */
function chronos_ensure_question_schema(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS exam_sections (
            section_id INT AUTO_INCREMENT PRIMARY KEY,
            exam_id INT NOT NULL,
            title VARCHAR(150) NOT NULL,
            instructions TEXT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_sec_exam (exam_id, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $have = [];
        foreach ($pdo->query("SHOW COLUMNS FROM questions")->fetchAll(PDO::FETCH_COLUMN) as $c) $have[$c] = true;
        $q = [
            'question_type' => "VARCHAR(20) NOT NULL DEFAULT 'mcq'",
            'question_data' => "LONGTEXT NULL",
            'image_path'    => "VARCHAR(255) NULL",
            'section_id'    => "INT NULL",
            'sort_order'    => "INT NOT NULL DEFAULT 0",
        ];
        foreach ($q as $col => $def) if (!isset($have[$col])) $pdo->exec("ALTER TABLE questions ADD COLUMN `$col` $def");
        // Non-MCQ questions do not use the four option columns / correct letter.
        $pdo->exec("ALTER TABLE questions MODIFY option_a VARCHAR(255) NOT NULL DEFAULT '', MODIFY option_b VARCHAR(255) NOT NULL DEFAULT '', MODIFY option_c VARCHAR(255) NOT NULL DEFAULT '', MODIFY option_d VARCHAR(255) NOT NULL DEFAULT ''");
        $pdo->exec("ALTER TABLE questions MODIFY correct_option ENUM('A','B','C','D') NULL DEFAULT NULL");
        if (!isset($have['sort_order'])) { // first run: keep the existing order
            $pdo->exec("UPDATE questions SET sort_order = question_id WHERE sort_order = 0");
        }

        $have = [];
        foreach ($pdo->query("SHOW COLUMNS FROM attempt_questions")->fetchAll(PDO::FETCH_COLUMN) as $c) $have[$c] = true;
        $a = [
            'answer_data'      => "LONGTEXT NULL",
            'marks_awarded'    => "INT NULL",
            'eval_status'      => "VARCHAR(10) NOT NULL DEFAULT 'auto'",
            'teacher_feedback' => "TEXT NULL",
            'timed_out'        => "TINYINT(1) NOT NULL DEFAULT 0",
        ];
        foreach ($a as $col => $def) if (!isset($have[$col])) $pdo->exec("ALTER TABLE attempt_questions ADD COLUMN `$col` $def");

        $have = [];
        foreach ($pdo->query("SHOW COLUMNS FROM exams")->fetchAll(PDO::FETCH_COLUMN) as $c) $have[$c] = true;
        $e = [
            'calculator_enabled' => "TINYINT(1) NOT NULL DEFAULT 0",
            'violation_detection'=> "TINYINT(1) NOT NULL DEFAULT 1",
        ];
        foreach ($e as $col => $def) if (!isset($have[$col])) $pdo->exec("ALTER TABLE exams ADD COLUMN `$col` $def");

        $have = [];
        foreach ($pdo->query("SHOW COLUMNS FROM student_results")->fetchAll(PDO::FETCH_COLUMN) as $c) $have[$c] = true;
        if (!isset($have['eval_pending'])) $pdo->exec("ALTER TABLE student_results ADD COLUMN `eval_pending` INT NOT NULL DEFAULT 0");
    } catch (PDOException $e) { /* column/table already exists or insufficient rights: ignore */ }
}

/* ------------------------------------------------------------------ */
/*  Sections                                                           */
/* ------------------------------------------------------------------ */
/** Sections of an exam with question count and total marks each (plus a virtual "General" bucket if needed). */
function chronos_section_summary(PDO $pdo, $exam_id) {
    $st = $pdo->prepare("SELECT s.section_id, s.title, s.instructions, s.sort_order,
            COUNT(q.question_id) AS q_count, COALESCE(SUM(q.marks),0) AS total_marks
        FROM exam_sections s LEFT JOIN questions q ON q.section_id = s.section_id
        WHERE s.exam_id = :e GROUP BY s.section_id ORDER BY s.sort_order, s.section_id");
    $st->execute([':e' => $exam_id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT COUNT(*) c, COALESCE(SUM(marks),0) m FROM questions WHERE exam_id = :e AND (section_id IS NULL OR section_id = 0 OR section_id NOT IN (SELECT section_id FROM exam_sections WHERE exam_id = :e2))");
    $st->execute([':e' => $exam_id, ':e2' => $exam_id]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if ($g && intval($g['c']) > 0) {
        $rows[] = ['section_id' => 0, 'title' => $rows ? 'Other Questions' : 'All Questions', 'instructions' => '', 'sort_order' => 9999, 'q_count' => intval($g['c']), 'total_marks' => intval($g['m'])];
    }
    return $rows;
}

/** Remember (permanently) that a question ran out of time without an answer, so review/results pages can show it. */
function chronos_mark_timed_out(PDO $pdo, $attempt_id, $question_id) {
    $attempt_id = intval($attempt_id); $question_id = intval($question_id);
    if ($attempt_id < 1 || $question_id < 1) return;
    try {
        $pdo->prepare("UPDATE attempt_questions SET timed_out = 1 WHERE attempt_id = :a AND question_id = :q AND (answered_option IS NULL OR answered_option = '') AND (answer_data IS NULL OR answer_data = '')")
            ->execute([':a' => $attempt_id, ':q' => $question_id]);
    } catch (PDOException $e) { /* column missing: ignore */ }
}

function chronos_get_or_create_section(PDO $pdo, $exam_id, $title) {
    $title = trim((string)$title);
    if ($title === '') return null;
    $st = $pdo->prepare("SELECT section_id FROM exam_sections WHERE exam_id = :e AND LOWER(title) = LOWER(:t) LIMIT 1");
    $st->execute([':e' => $exam_id, ':t' => $title]);
    $id = $st->fetchColumn();
    if ($id) return intval($id);
    $mx = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM exam_sections WHERE exam_id = :e");
    $mx->execute([':e' => $exam_id]);
    $ins = $pdo->prepare("INSERT INTO exam_sections (exam_id, title, sort_order) VALUES (:e, :t, :o)");
    $ins->execute([':e' => $exam_id, ':t' => mb_substr($title, 0, 150), ':o' => intval($mx->fetchColumn())]);
    return intval($pdo->lastInsertId());
}

/**
 * ORDER BY clause that follows the teacher's order: section order first, then question order.
 * Use with `questions q LEFT JOIN exam_sections es ON es.section_id = q.section_id`.
 */
function chronos_question_order_sql($alias = 'q', $secAlias = 'es') {
    return "COALESCE($secAlias.sort_order, 9999) ASC, $alias.sort_order ASC, $alias.question_id ASC";
}

/* ------------------------------------------------------------------ */
/*  Grading                                                            */
/* ------------------------------------------------------------------ */
function chronos_norm($s, $caseSensitive = false) {
    $s = trim(preg_replace('/\s+/u', ' ', (string)$s));
    return $caseSensitive ? $s : mb_strtolower($s);
}

/** Decode a student's stored answer_data (array/string or null). */
function chronos_decode_answer($raw) {
    if ($raw === null || $raw === '') return null;
    $d = json_decode($raw, true);
    return (json_last_error() === JSON_ERROR_NONE) ? $d : $raw;
}

/** True when the student gave some answer (used for "answered" counts on review pages). */
function chronos_has_answer($type, $answered_option, $answer_data_raw) {
    if (chronos_qtype_is_letter($type)) return $answered_option !== null && $answered_option !== '';
    $d = chronos_decode_answer($answer_data_raw);
    if ($d === null) return false;
    if (is_array($d)) {
        foreach ($d as $v) { if (is_array($v) ? count($v) : trim((string)$v) !== '') return true; }
        return false;
    }
    return trim((string)$d) !== '';
}

/**
 * Grade one question.
 * @param array       $q               questions row (needs question_type, question_data, correct_option, marks)
 * @param string|null $answered_option attempt_questions.answered_option
 * @param string|null $options_map     attempt_questions.options_map JSON (shuffled display letter -> original letter)
 * @param string|null $answer_data     attempt_questions.answer_data JSON
 * @param int|null    $manual_awarded  attempt_questions.marks_awarded when a teacher has marked it (overrides everything)
 * @return array ['awarded'=>int, 'status'=>'graded'|'pending'|'unanswered', 'correct'=>bool|null]
 */
function chronos_grade_question(array $q, $answered_option, $options_map = null, $answer_data = null, $manual_awarded = null) {
    $type  = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $marks = max(0, intval($q['marks'] ?? 1));
    $data  = chronos_qdata($q);

    if ($manual_awarded !== null && $manual_awarded !== '') {
        $a = max(0, min($marks, intval($manual_awarded)));
        return ['awarded' => $a, 'status' => 'graded', 'correct' => $a >= $marks];
    }
    if (!chronos_has_answer($type, $answered_option, $answer_data)) {
        return ['awarded' => 0, 'status' => 'unanswered', 'correct' => false];
    }
    $ans = chronos_decode_answer($answer_data);
    $ok  = false;

    switch ($type) {
        case 'essay':
        case 'coding':
            return ['awarded' => 0, 'status' => 'pending', 'correct' => null];

        case 'mcq': case 'tf': case 'pseudocode': case 'image':
            $letter = strtoupper(trim((string)$answered_option));
            if (!empty($options_map)) {
                $map = is_array($options_map) ? $options_map : json_decode($options_map, true);
                if (is_array($map) && isset($map[$letter])) $letter = strtoupper(trim((string)$map[$letter]));
            }
            $ok = ($letter !== '' && $letter === strtoupper(trim((string)($q['correct_option'] ?? ''))));
            break;

        case 'msq':
            $given = array_map('strval', is_array($ans) ? $ans : []);
            $right = array_map('strval', $data['correct'] ?? []);
            sort($given); sort($right);
            $ok = !empty($right) && $given === $right;
            break;

        case 'fib':
            $blanks = $data['blanks'] ?? [];
            $cs = !empty($data['case_sensitive']);
            $given = is_array($ans) ? array_values($ans) : [];
            $ok = !empty($blanks);
            foreach ($blanks as $i => $accepted) {
                $g = chronos_norm($given[$i] ?? '', $cs);
                $hit = false;
                foreach ((array)$accepted as $a) { if ($g !== '' && $g === chronos_norm($a, $cs)) { $hit = true; break; } }
                if (!$hit) { $ok = false; break; }
            }
            break;

        case 'numerical':
            $g = str_replace([',', ' '], ['', ''], (string)(is_array($ans) ? reset($ans) : $ans));
            if (is_numeric($g) && isset($data['answer']) && is_numeric($data['answer'])) {
                $tol = isset($data['tolerance']) && is_numeric($data['tolerance']) ? abs(floatval($data['tolerance'])) : 0;
                $ok = abs(floatval($g) - floatval($data['answer'])) <= $tol + 1e-9;
            }
            break;

        case 'short':
            $accepted = $data['answers'] ?? [];
            if (empty($accepted)) return ['awarded' => 0, 'status' => 'pending', 'correct' => null]; // no key: teacher marks it
            $g = chronos_norm(is_array($ans) ? reset($ans) : $ans);
            $mode = $data['match'] ?? 'exact';
            foreach ($accepted as $a) {
                $a = chronos_norm($a);
                if ($a === '') continue;
                if ($mode === 'contains' ? (mb_strpos($g, $a) !== false) : ($g === $a)) { $ok = true; break; }
            }
            break;

        case 'match':
            $pairs = $data['pairs'] ?? [];
            $given = is_array($ans) ? $ans : [];
            $ok = !empty($pairs);
            foreach ($pairs as $i => $p) {
                if (chronos_norm($given[$i] ?? '') !== chronos_norm($p['r'] ?? '')) { $ok = false; break; }
            }
            break;

        case 'order':
            $items = $data['items'] ?? [];
            $given = is_array($ans) ? array_values($ans) : [];
            $ok = !empty($items) && count($given) === count($items);
            if ($ok) foreach ($items as $i => $it) { if (chronos_norm($given[$i] ?? '') !== chronos_norm($it)) { $ok = false; break; } }
            break;
    }
    return ['awarded' => $ok ? $marks : 0, 'status' => 'graded', 'correct' => $ok];
}

/** Human readable "correct answer" for review pages. */
function chronos_correct_answer_text(array $q) {
    $type = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $d = chronos_qdata($q);
    switch ($type) {
        case 'mcq': case 'tf': case 'pseudocode': case 'image':
            $L = strtoupper((string)($q['correct_option'] ?? '')); $col = 'option_' . strtolower($L);
            return $L !== '' ? $L . '. ' . ($q[$col] ?? '') : '';
        case 'msq':
            $o = $d['options'] ?? []; $out = [];
            foreach (($d['correct'] ?? []) as $i) { $out[] = chr(65 + intval($i)) . '. ' . ($o[$i] ?? ''); }
            return implode('; ', $out);
        case 'fib':
            $out = []; foreach (($d['blanks'] ?? []) as $i => $acc) $out[] = ($i + 1) . ') ' . implode(' / ', (array)$acc);
            return implode('   ', $out);
        case 'numerical':
            return (string)($d['answer'] ?? '') . (!empty($d['unit']) ? ' ' . $d['unit'] : '') . (!empty($d['tolerance']) ? ' (±' . $d['tolerance'] . ')' : '');
        case 'short':
            return implode(' / ', $d['answers'] ?? []);
        case 'match':
            $out = []; foreach (($d['pairs'] ?? []) as $p) $out[] = ($p['l'] ?? '') . ' → ' . ($p['r'] ?? '');
            return implode('; ', $out);
        case 'order':
            return implode(' → ', $d['items'] ?? []);
        case 'coding':
            return (string)($d['expected'] ?? '');
        default:
            return (string)($d['rubric'] ?? '');
    }
}

/**
 * Readable text of what the student answered (marking page, review pages).
 * $answered_option / $answer_data_raw / $options_map come from attempt_questions. Returns '' when nothing was answered.
 */
function chronos_student_answer_text(array $q, $answered_option, $answer_data_raw, $options_map = null) {
    $type = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $d = chronos_qdata($q);
    if (!chronos_has_answer($type, $answered_option, $answer_data_raw)) return '';
    $ans = chronos_decode_answer($answer_data_raw);

    switch ($type) {
        case 'mcq': case 'tf': case 'pseudocode': case 'image':
            $disp = strtoupper(trim((string)$answered_option));
            $orig = $disp;
            if (!empty($options_map)) {
                $map = is_array($options_map) ? $options_map : json_decode($options_map, true);
                if (is_array($map) && isset($map[$disp])) $orig = strtoupper(trim((string)$map[$disp]));
            }
            return $disp . '. ' . ($q['option_' . strtolower($orig)] ?? '');
        case 'msq':
            $o = $d['options'] ?? []; $out = [];
            foreach ((array)$ans as $i) { $out[] = chr(65 + intval($i)) . '. ' . ($o[intval($i)] ?? ''); }
            return implode('; ', $out);
        case 'fib':
            $out = [];
            foreach ((array)$ans as $i => $v) { $out[] = ($i + 1) . ') ' . $v; }
            return implode('   ', $out);
        case 'match':
            $out = [];
            foreach (($d['pairs'] ?? []) as $i => $p) { $g = is_array($ans) ? ($ans[$i] ?? '') : ''; $out[] = ($p['l'] ?? '') . ' → ' . ($g !== '' ? $g : '(blank)'); }
            return implode('; ', $out);
        case 'order':
            return implode(' → ', (array)$ans);
        case 'numerical':
            return trim((string)(is_array($ans) ? reset($ans) : $ans) . (!empty($d['unit']) ? ' ' . $d['unit'] : ''));
        default: // short, essay, coding
            return (string)(is_array($ans) ? reset($ans) : $ans);
    }
}

/* ------------------------------------------------------------------ */
/*  Bulk upload (CSV)                                                  */
/* ------------------------------------------------------------------ */
function chronos_bulk_header() {
    return ['Section','Type','Question','OptA','OptB','OptC','OptD','OptE','OptF','Answer','Marks','Difficulty','Extra'];
}

/** Split "a;b|c" style cells: '|' separates blanks/items, ';' separates alternatives. */
function chronos_split($s, $sep = '|') {
    return array_values(array_filter(array_map('trim', explode($sep, (string)$s)), function ($v) { return $v !== ''; }));
}

/** Pull a ```fenced``` code block out of the question text. Returns [textWithoutCode, code]. */
function chronos_extract_code($text) {
    if (preg_match('/```[a-zA-Z0-9]*\R?(.*?)```/s', $text, $m)) {
        return [trim(str_replace($m[0], '', $text)), rtrim($m[1])];
    }
    return [trim($text), ''];
}

/**
 * Convert one CSV row (assoc, keys from chronos_bulk_header) to a question record.
 * Returns ['ok'=>true,'q'=>[...]] or ['ok'=>false,'error'=>'...'].
 */
function chronos_parse_bulk_row(array $r) {
    $type = chronos_qtype_key($r['Type'] ?? 'mcq');
    $text = trim((string)($r['Question'] ?? ''));
    if ($text === '') return ['ok' => false, 'error' => 'Question text is empty'];
    $marks = max(1, intval($r['Marks'] ?? 1));
    $diffRaw = ucfirst(strtolower(trim((string)($r['Difficulty'] ?? 'Medium'))));
    $diff = in_array($diffRaw, ['Easy','Medium','Hard'], true) ? $diffRaw : 'Medium';
    $ans = trim((string)($r['Answer'] ?? ''));
    $extra = trim((string)($r['Extra'] ?? ''));
    $opts = [];
    foreach (['OptA','OptB','OptC','OptD','OptE','OptF'] as $k) { $v = trim((string)($r[$k] ?? '')); if ($v !== '') $opts[] = $v; }

    $q = ['question_type' => $type, 'question_text' => $text, 'option_a' => '', 'option_b' => '', 'option_c' => '', 'option_d' => '',
          'correct_option' => null, 'marks' => $marks, 'difficulty' => $diff, 'data' => [], 'section' => trim((string)($r['Section'] ?? ''))];

    switch ($type) {
        case 'mcq': case 'image': case 'pseudocode':
            if ($type === 'pseudocode') {
                list($q['question_text'], $code) = chronos_extract_code($text);
                if ($q['question_text'] === '') $q['question_text'] = 'Study the pseudocode below.';
                $sub = in_array(strtolower($extra), ['output','error','complete'], true) ? strtolower($extra) : 'output';
                $q['data'] = ['subtype' => $sub, 'code' => $code];
            }
            if (count($opts) < 2) return ['ok' => false, 'error' => 'At least two options (OptA, OptB) are required'];
            $L = strtoupper(substr($ans, 0, 1));
            if (!in_array($L, ['A','B','C','D'], true) || $L > chr(64 + min(4, count($opts)))) return ['ok' => false, 'error' => 'Answer must be A, B, C or D and point to an existing option'];
            foreach (array_slice($opts, 0, 4) as $i => $o) $q['option_' . chr(97 + $i)] = $o;
            $q['correct_option'] = $L;
            if ($type === 'image' && $extra !== '') $q['image_path'] = $extra; // optional: existing path/URL; otherwise attach image by editing the question
            break;

        case 'tf':
            $v = strtolower($ans);
            if (in_array($v, ['true','t','yes','a'], true)) $q['correct_option'] = 'A';
            elseif (in_array($v, ['false','f','no','b'], true)) $q['correct_option'] = 'B';
            else return ['ok' => false, 'error' => 'Answer must be True or False'];
            $q['option_a'] = 'True'; $q['option_b'] = 'False';
            break;

        case 'msq':
            if (count($opts) < 2) return ['ok' => false, 'error' => 'At least two options are required'];
            $idx = [];
            foreach (preg_split('/[|,;\s]+/', strtoupper($ans), -1, PREG_SPLIT_NO_EMPTY) as $l) {
                $i = ord($l[0]) - 65;
                if ($i < 0 || $i >= count($opts)) return ['ok' => false, 'error' => "Answer letter '$l' has no matching option"];
                $idx[] = $i;
            }
            if (!$idx) return ['ok' => false, 'error' => 'Answer needs at least one letter, e.g. A|C'];
            $q['data'] = ['options' => $opts, 'correct' => array_values(array_unique($idx))];
            break;

        case 'fib':
            $blanks = [];
            foreach (chronos_split($ans, '|') as $part) $blanks[] = chronos_split($part, ';');
            if (!$blanks) return ['ok' => false, 'error' => 'Answer is empty. Use | between blanks and ; between accepted alternatives'];
            if (substr_count($text, '___') !== count($blanks)) return ['ok' => false, 'error' => 'Number of ___ in the question (' . substr_count($text, '___') . ') must equal number of blank answers (' . count($blanks) . ')'];
            $q['data'] = ['blanks' => $blanks, 'case_sensitive' => (strtolower($extra) === 'case')];
            break;

        case 'numerical':
            $n = str_replace(',', '', $ans);
            if (!is_numeric($n)) return ['ok' => false, 'error' => 'Answer must be a number'];
            $q['data'] = ['answer' => floatval($n), 'tolerance' => is_numeric($extra) ? abs(floatval($extra)) : 0, 'unit' => ''];
            break;

        case 'short':
            $q['data'] = ['answers' => chronos_split($ans, '|'), 'match' => (strtolower($extra) === 'contains') ? 'contains' : 'exact'];
            break;

        case 'match':
            $pairs = [];
            foreach ($opts as $o) {
                $p = preg_split('/\s*(=>|->|=)\s*/', $o, 2);
                if (count($p) < 2 || trim($p[0]) === '' || trim($p[1]) === '') return ['ok' => false, 'error' => "Pair '$o' must look like left=>right"];
                $pairs[] = ['l' => trim($p[0]), 'r' => trim($p[1])];
            }
            if (count($pairs) < 2) return ['ok' => false, 'error' => 'At least two pairs are required (OptA..OptF as left=>right)'];
            $q['data'] = ['pairs' => $pairs, 'distractors' => chronos_split($ans, '|')];
            break;

        case 'order':
            if (count($opts) < 2) return ['ok' => false, 'error' => 'At least two items are required, listed in the CORRECT order'];
            $q['data'] = ['items' => $opts];
            break;

        case 'coding':
            list($q['question_text'], $code) = chronos_extract_code($text);
            if ($q['question_text'] === '') $q['question_text'] = $text;
            $q['data'] = ['language' => $extra !== '' ? $extra : 'python', 'starter' => $code, 'expected' => $ans];
            break;

        case 'essay':
            $q['data'] = ['word_limit' => ctype_digit($extra) ? intval($extra) : 0, 'rubric' => $ans];
            break;
    }
    return ['ok' => true, 'q' => $q];
}

/**
 * Read an uploaded CSV. Supports the new mixed-type format and the old
 * "Question,OptA,OptB,OptC,OptD,Correct,Marks,Difficulty" format.
 * Returns ['rows'=>[parsed q...], 'errors'=>['Row 5: ...']].
 */
function chronos_parse_bulk_csv($path) {
    $out = ['rows' => [], 'errors' => []];
    if (($h = fopen($path, 'r')) === false) { $out['errors'][] = 'Could not read the file'; return $out; }
    $first = fgetcsv($h);
    if ($first === false) { fclose($h); $out['errors'][] = 'The file is empty'; return $out; }
    if (isset($first[0])) $first[0] = preg_replace('/^\xEF\xBB\xBF/', '', $first[0]); // strip Excel BOM
    $norm = array_map(function ($x) { return strtolower(trim($x)); }, $first);
    $legacy = ($norm[0] ?? '') === 'question';
    $map = [];
    if (!$legacy) {
        $canon = array_combine(array_map('strtolower', chronos_bulk_header()), chronos_bulk_header());
        foreach ($norm as $i => $name) if (isset($canon[$name])) $map[$i] = $canon[$name];
        if (!in_array('Question', $map, true)) { fclose($h); $out['errors'][] = "Header row not recognised. Download the template and keep its first row."; return $out; }
    }
    $line = 1;
    while (($d = fgetcsv($h)) !== false) {
        $line++;
        if (count($d) === 1 && trim((string)$d[0]) === '') continue; // blank line
        if ($legacy) {
            $row = ['Type' => 'mcq', 'Question' => $d[0] ?? '', 'OptA' => $d[1] ?? '', 'OptB' => $d[2] ?? '', 'OptC' => $d[3] ?? '', 'OptD' => $d[4] ?? '',
                    'Answer' => $d[5] ?? '', 'Marks' => $d[6] ?? 1, 'Difficulty' => $d[7] ?? 'Medium'];
        } else {
            $row = [];
            foreach ($map as $i => $name) $row[$name] = $d[$i] ?? '';
        }
        $res = chronos_parse_bulk_row($row);
        if ($res['ok']) $out['rows'][] = $res['q']; else $out['errors'][] = "Row $line: " . $res['error'];
    }
    fclose($h);
    return $out;
}

/** CSV text for a template. $type = 'all' or a type key. Row order = question order. */
function chronos_bulk_template_csv($type = 'all') {
    $H = chronos_bulk_header();
    $ex = [
        'mcq'       => ['Section A - Basics','mcq','What does HTML stand for?','Hyper Text Markup Language','High Text Machine Language','Hyperlinks and Text','Home Tool Markup','','','A','1','Easy',''],
        'msq'       => ['Section A - Basics','msq','Select all programming languages','Python','HTML','Java','CSS','','','A|C','2','Medium',''],
        'tf'        => ['Section A - Basics','tf','The Earth revolves around the Sun.','','','','','','','True','1','Easy',''],
        'fib'       => ['Section B - Short','fib','The capital of France is ___ and of Italy is ___.','','','','','','','Paris;paris|Rome','2','Easy','(put "case" here for case-sensitive)'],
        'match'     => ['Section C - Match','match','Match the following','HTML=>Markup language','CSS=>Styling language','PHP=>Server-side language','SQL=>Database language','','','JavaScript','4','Medium','(Answer = optional extra wrong choices, separated by |)'],
        'numerical' => ['Section B - Short','numerical','Solve: 12.5 x 4 = ?','','','','','','','50','2','Easy','0 (tolerance; use 0.01 etc.)'],
        'pseudocode'=> ['Section D - Code','pseudocode',"What is the output of this pseudocode?\n```\nx = 5\nFOR i = 1 TO 3\n  x = x + i\nPRINT x\n```",'8','11','14','Error','','','B','2','Medium','output  (or: error / complete)'],
        'coding'    => ['Section D - Code','coding',"Write a program to print the largest of three numbers.\n```\n# starter code (optional)\n```",'','','','','','','Expected sample output for the teacher','5','Hard','python'],
        'short'     => ['Section B - Short','short','Name the protocol used to load web pages.','','','','','','','HTTP|HTTPS','1','Easy','exact  (or: contains)'],
        'essay'     => ['Section E - Essay','essay','Explain the OSI model in detail.','','','','','','','Marking guide for the teacher (optional)','10','Hard','300  (word limit, optional)'],
        'order'     => ['Section C - Match','order','Arrange the SDLC phases in the correct order.','Requirements','Design','Implementation','Testing','Deployment','','','3','Medium','(list items OptA..OptF in the CORRECT order)'],
        'image'     => ['Section A - Basics','image','Which shape is shown in the image?','Circle','Square','Triangle','Star','','','C','1','Easy','(optional image path; or attach the image later with Edit)'],
    ];
    $rows = ($type !== 'all' && isset($ex[$type])) ? [$ex[$type]] : array_values($ex);
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, $H);
    foreach ($rows as $r) fputcsv($fh, $r);
    rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
    return "\xEF\xBB\xBF" . $csv;
}

} // function_exists guard

/* ------------------------------------------------------------------ */
/*  Section-wise scores for a list of student_results rows             */
/* ------------------------------------------------------------------ */
if (!function_exists('chronos_sections_for_results')) {
/**
 * One query for all given result rows (each needs exam_id and student_id). Uses each student's latest attempt.
 * Returns [ "<exam_id>_<student_id>" => [ ['title'=>..., 'earned'=>int, 'total'=>int, 'count'=>int, 'pending'=>int], ... ] ]
 * Teacher marks override automatic grading; questions without a section are grouped as "General".
 */
function chronos_sections_for_results(PDO $pdo, array $results) {
    $out = [];
    if (!$results) return $out;
    $ids = [];
    foreach ($results as $r) { $ids[intval($r['exam_id'])] = true; }
    $in = implode(',', array_keys($ids));
    try {
        $st = $pdo->query("SELECT aq.attempt_id, aq.exam_id, aq.student_id, aq.options_map, aq.answered_option, aq.answer_data, aq.marks_awarded,
                                  q.question_type, q.question_data, q.correct_option, q.marks,
                                  COALESCE(es.title, '') AS section_title, COALESCE(es.sort_order, 9999) AS sec_order
                           FROM attempt_questions aq
                           JOIN questions q ON q.question_id = aq.question_id
                           LEFT JOIN exam_sections es ON es.section_id = q.section_id
                           WHERE aq.exam_id IN ($in)
                           ORDER BY sec_order ASC, aq.display_order ASC");
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { return $out; }

    $wanted = []; $latest = [];
    foreach ($results as $r) { $wanted[intval($r['exam_id']) . '_' . intval($r['student_id'])] = true; }
    foreach ($rows as $r) {
        $k = $r['exam_id'] . '_' . $r['student_id'];
        if (isset($wanted[$k]) && (!isset($latest[$k]) || intval($r['attempt_id']) > $latest[$k])) $latest[$k] = intval($r['attempt_id']);
    }
    foreach ($rows as $r) {
        $k = $r['exam_id'] . '_' . $r['student_id'];
        if (!isset($latest[$k]) || intval($r['attempt_id']) !== $latest[$k]) continue;
        $marks = max(0, intval($r['marks'] ?: 1));
        $g = chronos_grade_question(
            ['question_type' => $r['question_type'], 'question_data' => $r['question_data'], 'correct_option' => $r['correct_option'], 'marks' => $marks],
            $r['answered_option'], $r['options_map'], $r['answer_data'], $r['marks_awarded']
        );
        $title = $r['section_title'] !== '' ? $r['section_title'] : 'General';
        if (!isset($out[$k][$title])) $out[$k][$title] = ['title' => $title, 'earned' => 0, 'total' => 0, 'count' => 0, 'pending' => 0];
        $out[$k][$title]['earned'] += $g['awarded'];
        $out[$k][$title]['total']  += $marks;
        $out[$k][$title]['count']++;
        if ($g['status'] === 'pending') $out[$k][$title]['pending']++;
    }
    foreach ($out as $k => $secs) { $out[$k] = array_values($secs); }
    return $out;
}
}
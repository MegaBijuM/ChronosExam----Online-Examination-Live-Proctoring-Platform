<?php
session_start();
require 'includes/db.php';
require 'includes/settings_helper.php';
require 'includes/question_helper.php';
chronos_ensure_question_schema($pdo);

/**
 * Grade one question from the answer kept in the session (preview mode / fallback when attempt_questions is empty).
 * Single-letter types keep the letter, every other type keeps its JSON answer.
 */
function chronos_submit_grade_session(array $q, $sess) {
    $type = chronos_qtype_key($q['question_type'] ?? 'mcq');
    $q['marks'] = intval($q['marks'] ?? 0) ?: 1;
    if ($sess === null || $sess === '') return chronos_grade_question($q, null, null, null);
    if (chronos_qtype_is_letter($type)) {
        return chronos_grade_question($q, is_array($sess) ? '' : (string)$sess, null, null);
    }
    return chronos_grade_question($q, 'ANS', null, is_array($sess) ? json_encode($sess) : (string)$sess);
}

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['student', 'teacher', 'admin'], true)) {
    header("Location: login.php");
    exit;
}

$user_id    = intval($_SESSION['user_id']);
$role       = $_SESSION['role'];
$is_preview = in_array($role, ['teacher', 'admin'], true);
$exam_id    = intval($_GET['exam_id'] ?? ($_POST['exam_id'] ?? 0));

if ($exam_id <= 0) {
    header("Location: " . ($is_preview ? "my_exams.php" : "student_dashboard.php"));
    exit;
}

// 1. Fetch Exam Metadata
$examMetaStmt = $pdo->prepare("SELECT * FROM exams WHERE exam_id = :exam_id LIMIT 1");
$examMetaStmt->execute([':exam_id' => $exam_id]);
$examMeta = $examMetaStmt->fetch();

if (!$examMeta) {
    header("Location: " . ($is_preview ? "my_exams.php" : "student_dashboard.php"));
    exit;
}

// 2. Teacher Ownership Check in Preview Mode
if ($role === 'teacher' && intval($examMeta['teacher_id']) !== $user_id) {
    http_response_code(403);
    die("Access Denied: You do not own this examination.");
}

$exam_title        = $examMeta['title'] ?? 'Assessment';
$results_published = intval($examMeta['results_published'] ?? 0);
$enable_feedback   = isset($examMeta['enable_feedback']) && $examMeta['enable_feedback'] !== null ? intval($examMeta['enable_feedback']) : 1;

$score        = 0;
$total_marks  = 0;
$eval_pending = 0;   // answers (essay, coding, short answer without key) still waiting for a teacher's marks

// Support both exam-keyed session answers and flat session answers
$session_exam_answers = (isset($_SESSION['answers'][$exam_id]) && is_array($_SESSION['answers'][$exam_id]))
    ? $_SESSION['answers'][$exam_id]
    : ($_SESSION['answers'] ?? []);

if (!$is_preview) {
    $student_id = $user_id;

    // 3. Verify Student Cohort/Class Allocation
    $uStmt = $pdo->prepare("SELECT class_id FROM users WHERE user_id = :uid AND role = 'student' LIMIT 1");
    $uStmt->execute([':uid' => $student_id]);
    $stuRow = $uStmt->fetch();

    if (!$stuRow || (!empty($examMeta['class_id']) && intval($stuRow['class_id']) !== intval($examMeta['class_id']))) {
        http_response_code(403);
        die("Access Denied: You are not allocated to this examination's cohort.");
    }

    // 4. Duplicate-Submit Guard: Check if student already submitted this exam
    $existingResStmt = $pdo->prepare("SELECT score, total_marks, eval_pending FROM student_results WHERE exam_id = :eid AND student_id = :sid ORDER BY result_id DESC LIMIT 1");
    $existingResStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
    $existingResult = $existingResStmt->fetch();

    if ($existingResult) {
        // Reuse existing graded result so refreshing the page never inserts duplicate rows
        $score       = intval($existingResult['score']);
        $total_marks = intval($existingResult['total_marks']);
        $eval_pending = intval($existingResult['eval_pending'] ?? 0);
    } else {
        // 5. Verify Student Actually Started an Attempt
        $attStmt = $pdo->prepare("SELECT * FROM student_attempts WHERE exam_id = :eid AND student_id = :sid ORDER BY attempt_id DESC LIMIT 1");
        $attStmt->execute([':eid' => $exam_id, ':sid' => $student_id]);
        $attempt = $attStmt->fetch();

        if (!$attempt) {
            header("Location: student_dashboard.php");
            exit;
        }

        // 6. Grade from attempt_questions (all question types, Mode 3 options_map de-shuffling for single-letter types)
        $pending_qids = [];
        $aqStmt = $pdo->prepare("
            SELECT aq.question_id, aq.options_map, aq.answered_option, aq.answer_data, aq.marks_awarded,
                   q.correct_option, q.marks, q.question_type, q.question_data
            FROM attempt_questions aq
            JOIN questions q ON aq.question_id = q.question_id
            WHERE aq.attempt_id = :aid
        ");
        $aqStmt->execute([':aid' => $attempt['attempt_id']]);
        $mappedQuestions = $aqStmt->fetchAll();

        if (!empty($mappedQuestions)) {
            foreach ($mappedQuestions as $mq) {
                $marks = intval($mq['marks'] ?: 1);
                $total_marks += $marks;
                $qid = intval($mq['question_id']);
                $qtype = chronos_qtype_key($mq['question_type'] ?? 'mcq');

                // Prefer the DB persisted answer, fall back to the session answer
                $chosen = $mq['answered_option'];
                $adata  = $mq['answer_data'];
                if (($chosen === null || $chosen === '') && isset($session_exam_answers[$qid])) {
                    $sess = $session_exam_answers[$qid];
                    if (chronos_qtype_is_letter($qtype)) {
                        if (!is_array($sess)) $chosen = $sess;
                    } else {
                        $chosen = 'ANS';
                        $adata  = is_array($sess) ? json_encode($sess) : (string)$sess;
                    }
                }

                $g = chronos_grade_question(
                    ['question_type' => $qtype, 'question_data' => $mq['question_data'], 'correct_option' => $mq['correct_option'], 'marks' => $marks],
                    $chosen, $mq['options_map'], $adata, $mq['marks_awarded']
                );
                $score += $g['awarded'];
                if ($g['status'] === 'pending') { $eval_pending++; $pending_qids[] = $qid; }
            }
        } else {
            // Fallback if attempt_questions had no rows
            $qStmt = $pdo->prepare("SELECT * FROM questions WHERE exam_id = :exam_id");
            $qStmt->execute([':exam_id' => $exam_id]);
            foreach ($qStmt->fetchAll() as $q) {
                $marks = intval($q['marks'] ?: 1);
                $total_marks += $marks;
                $g = chronos_submit_grade_session($q, $session_exam_answers[intval($q['question_id'])] ?? null);
                $score += $g['awarded'];
                if ($g['status'] === 'pending') $eval_pending++;
            }
        }

        // Save result to database with status 'Completed'
        $saveStmt = $pdo->prepare("
            INSERT INTO student_results (exam_id, student_id, score, total_marks, status, assigned_format_id, eval_pending) 
            VALUES (:exam_id, :student_id, :score, :total_marks, 'Completed', :fid, :pend)
        ");
        $saveStmt->execute([
            ':exam_id'     => $exam_id,
            ':student_id'  => $student_id,
            ':score'       => $score,
            ':total_marks' => $total_marks,
            ':fid'         => $attempt['assigned_format_id'] ?? null,
            ':pend'        => $eval_pending
        ]);

        // Flag the answers that wait for a teacher (used by the marking page)
        if (!empty($pending_qids)) {
            try {
                $ph = implode(',', array_fill(0, count($pending_qids), '?'));
                $pdo->prepare("UPDATE attempt_questions SET eval_status = 'pending' WHERE attempt_id = ? AND question_id IN ($ph)")
                    ->execute(array_merge([intval($attempt['attempt_id'])], $pending_qids));
            } catch (PDOException $e) {}
        }

        // Clear active session upon successful submission for Live Monitoring
        $clearSess = $pdo->prepare("DELETE FROM active_exam_sessions WHERE student_id = :student_id AND exam_id = :exam_id");
        $clearSess->execute([':student_id' => $student_id, ':exam_id' => $exam_id]);

        // Update live telemetry status in live_student_activity
        $updLive = $pdo->prepare("UPDATE live_student_activity SET status = 'Submitted', submitted_at = NOW(), last_heartbeat = NOW() WHERE student_id = :student_id AND exam_id = :exam_id");
        $updLive->execute([':student_id' => $student_id, ':exam_id' => $exam_id]);

        // Timer engine: record HOW the exam ended (deadline auto-submit vs normal submit). This never blocks a submission.
        // Late answers were already refused by take_exam.php when they were saved, so grading above only used valid answers.
        try {
            $tsStmt = $pdo->prepare("SELECT policy, global_deadline, q_log FROM exam_timer_state WHERE exam_id = :e AND student_id = :s AND attempt_id = :a LIMIT 1");
            $tsStmt->execute([':e' => $exam_id, ':s' => $student_id, ':a' => intval($attempt['attempt_id'])]);
            $tsRow = $tsStmt->fetch(PDO::FETCH_ASSOC);
            if ($tsRow) {
                $nowTs     = time();
                $gDeadline = intval($tsRow['global_deadline']);
                $hasGlobal = in_array(intval($tsRow['policy']), [3, 4, 5], true) && $gDeadline > 0;
                $tsLog     = json_decode($tsRow['q_log'] ?? '', true);
                if (!is_array($tsLog)) { $tsLog = []; }
                $tsLog['_submit'] = [
                    'at'                     => $nowTs,
                    'reason'                 => ($hasGlobal && $nowTs >= $gDeadline) ? 'global_deadline' : 'submitted',
                    'seconds_after_deadline' => $hasGlobal ? max(0, $nowTs - $gDeadline) : 0
                ];
                $pdo->prepare("UPDATE exam_timer_state SET q_log = :ql WHERE exam_id = :e AND student_id = :s")
                    ->execute([':ql' => json_encode($tsLog), ':e' => $exam_id, ':s' => $student_id]);
            }
        } catch (PDOException $e) {
            // exam_timer_state may not exist on very old databases: ignore
        }
    }
} else {
    // Educator / Admin Preview Mode Grading
    $qStmt = $pdo->prepare("SELECT * FROM questions WHERE exam_id = :exam_id");
    $qStmt->execute([':exam_id' => $exam_id]);
    $questions = $qStmt->fetchAll();

    foreach ($questions as $q) {
        $marks = intval($q['marks'] ?: 1);
        $total_marks += $marks;
        $g = chronos_submit_grade_session($q, $session_exam_answers[intval($q['question_id'])] ?? null);
        $score += $g['awarded'];
        if ($g['status'] === 'pending') $eval_pending++;
    }
}

// Clear session answers and states for this exam
if (isset($_SESSION['answers'][$exam_id])) {
    unset($_SESSION['answers'][$exam_id]);
}
unset($_SESSION['answers']);
unset(
    $_SESSION['exam_states'][$exam_id],
    $_SESSION['exam_questions'][$exam_id],
    $_SESSION['exam_attempt'][$exam_id],
    $_SESSION['dynamic_total_time'][$exam_id],
    $_SESSION['banked_time'][$exam_id],
    $_SESSION['dynamic_total_time'],
    $_SESSION['tp_preview'][$exam_id]
);

$has_given_feedback = false;
if (!$is_preview) {
    try {
        $fbCheck = $pdo->prepare("SELECT COUNT(*) FROM exam_feedback WHERE exam_id = :eid AND student_id = :sid");
        $fbCheck->execute([':eid' => $exam_id, ':sid' => $user_id]);
        $has_given_feedback = (intval($fbCheck->fetchColumn()) > 0);
    } catch (PDOException $e) {
        $has_given_feedback = false;
    }
}
$should_prompt_feedback = (!$is_preview && !$has_given_feedback && $enable_feedback !== 0);

$percentage = ($total_marks > 0) ? round(($score / $total_marks) * 100, 1) : 0;
$is_passed  = $percentage >= 40;
$has_pending = ($eval_pending > 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exam Submitted - ChronosExam</title>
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
    <header class="py-2.5 px-3 px-md-4 border-bottom" style="border-color: var(--card-border) !important;">
        <div class="container d-flex justify-content-between align-items-center">
            <a href="index.php" class="d-flex align-items-center gap-2 text-decoration-none">
                <div class="brand-badge" style="width: 32px; height: 32px; font-size: 1.1rem;">C</div>
                <span class="fs-5 fw-bold text-dark">Chronos<span class="text-emerald">Exam</span></span>
            </a>

            <!-- 3-WAY THEME SWITCHER DROPDOWN -->
            <div class="dropdown theme-switcher-dropdown">
                <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="min-height: 36px;">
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
        </div>
    </header>

    <main class="container my-auto py-3 py-md-4 text-center">
        <div class="row justify-content-center">
            <div class="col-12 col-md-9 col-lg-7 col-xl-6">
                <div class="card card-modern p-3.5 p-md-4 shadow-lg border">
                    <div class="text-emerald mb-2" style="font-size: clamp(38px, 4.5vw, 52px); line-height: 1;">
                        <i class="bi bi-check-circle-fill"></i>
                    </div>

                    <?php if ($is_preview): ?>
                        <span class="badge bg-info text-dark px-3 py-1.5 fw-bold mb-2 align-self-center">Educator Preview Mode</span>
                        <h4 class="fw-bold mb-1.5">Assessment Preview Completed!</h4>
                        <p class="text-muted small mb-3">Calculated preview score: <strong class="text-emerald fs-6"><?php echo $score; ?> / <?php echo $total_marks; ?> (<?php echo $percentage; ?>%)</strong>. No permanent grade committed.<?php if ($has_pending): ?> <span class="text-warning fw-bold"><?php echo $eval_pending; ?> answer<?php echo $eval_pending === 1 ? '' : 's'; ?> would wait for manual marking.</span><?php endif; ?></p>
                        
                        <div class="row g-2.5 mb-3 text-start">
                            <div class="col-6">
                                <div class="p-2.5 rounded-3 border" style="background-color: var(--table-header);">
                                    <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.7rem;">Score / Total</small>
                                    <span class="fs-5 fw-bold text-dark"><?php echo $score; ?> / <?php echo $total_marks; ?></span>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2.5 rounded-3 border" style="background-color: var(--table-header);">
                                    <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.7rem;">Calculated Ratio</small>
                                    <span class="fs-5 fw-bold text-emerald"><?php echo $percentage; ?>%</span>
                                </div>
                            </div>
                        </div>

                        <a href="my_exams.php" class="btn btn-emerald fw-bold px-4 py-2 shadow-sm" style="min-height: 42px;">
                            <i class="bi bi-arrow-left me-1"></i> Return to My Exams
                        </a>

                    <?php elseif ($results_published === 1): ?>
                        <span class="badge bg-emerald px-3 py-1.5 fw-bold mb-2 align-self-center">Instant Result Summary</span>
                        <h4 class="fw-bold mb-1"><?php echo htmlspecialchars($exam_title); ?></h4>
                        <p class="text-muted small mb-3">Your examination responses have been graded and calculated instantly.</p>

                        <!-- PERFORMANCE REPORT CARD -->
                        <div class="row g-2.5 mb-3 text-start">
                            <div class="col-sm-4">
                                <div class="p-2.5 rounded-3 border text-center" style="background-color: var(--table-header);">
                                    <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.68rem;">Score Obtained</small>
                                    <span class="fs-4 fw-bold text-dark"><?php echo $score; ?> <span class="fs-6 text-muted">/ <?php echo $total_marks; ?></span></span>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="p-2.5 rounded-3 border text-center" style="background-color: var(--table-header);">
                                    <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.68rem;">Percentage</small>
                                    <span class="fs-4 fw-bold text-emerald"><?php echo $percentage; ?>%</span>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <div class="p-2.5 rounded-3 border text-center" style="background-color: var(--table-header);">
                                    <small class="text-muted text-uppercase fw-bold d-block" style="font-size: 0.68rem;">Outcome</small>
                                    <?php if ($has_pending): ?>
                                        <span class="badge bg-warning text-dark mt-1 px-2.5 py-1" style="font-size: 0.85rem;"><i class="bi bi-hourglass-split me-1"></i> Pending</span>
                                    <?php elseif ($is_passed): ?>
                                        <span class="badge bg-emerald mt-1 px-2.5 py-1" style="font-size: 0.85rem;"><i class="bi bi-award-fill me-1"></i> Passed</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger mt-1 px-2.5 py-1" style="font-size: 0.85rem;"><i class="bi bi-x-circle me-1"></i> Failed</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <?php if ($has_pending): ?>
                        <div class="alert alert-warning border-0 small text-start py-2 mb-3">
                            <i class="bi bi-hourglass-split me-1"></i> <strong>Marking pending:</strong> <?php echo $eval_pending; ?> answer<?php echo $eval_pending === 1 ? ' is' : 's are'; ?> waiting for your teacher to mark. This score is provisional and will change once marking is complete.
                        </div>
                        <?php endif; ?>

                        <a href="student_dashboard.php" class="btn btn-emerald fw-bold px-4 py-2 shadow-sm" style="min-height: 42px;">
                            <i class="bi bi-speedometer2 me-1"></i> Return to Student Dashboard
                        </a>

                    <?php else: ?>
                        <span class="badge bg-emerald px-3 py-1.5 fw-bold mb-2 align-self-center">Assessment Submitted</span>
                        <h4 class="fw-bold mb-1"><?php echo htmlspecialchars($exam_title); ?></h4>
                        <p class="text-muted small mb-3">Your examination responses have been securely recorded and submitted successfully.</p>

                        <div class="p-3 rounded-4 border text-center mb-3" style="background-color: var(--table-header);">
                            <div class="text-emerald mb-1.5" style="font-size: 36px;"><i class="bi bi-lock-fill"></i></div>
                            <h6 class="fw-bold mb-1">Scores Pending Release</h6>
                            <p class="text-muted small mb-0">Your responses have been securely recorded. Scores and performance reports will be visible once released by the Administrator.</p>
                        </div>

                        <a href="student_dashboard.php" class="btn btn-emerald fw-bold px-4 py-2 shadow-sm" style="min-height: 42px;">
                            <i class="bi bi-speedometer2 me-1"></i> Return to Dashboard
                        </a>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </main>

    <footer class="py-2.5 text-center small text-muted">
        ChronosExam Candidate Examination Environment &copy; <?php echo date('Y'); ?>. All telemetry synchronized.
    </footer>

    <!-- Bootstrap JS & Theme Manager -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>

    <?php if ($should_prompt_feedback): ?>
    <!-- POST-EXAM 5-STAR RATING & FEEDBACK MODAL -->
    <div class="modal fade" id="examFeedbackModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="examFeedbackModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern border shadow-lg" style="background: rgba(18, 24, 38, 0.96); backdrop-filter: blur(16px); color: #f8fafc; border-color: rgba(16, 185, 129, 0.3) !important;">
                <div class="modal-header border-bottom border-secondary border-opacity-25 py-3">
                    <div class="d-flex align-items-center gap-2">
                        <div class="p-2 rounded-3 bg-warning bg-opacity-10 text-warning">
                            <i class="bi bi-star-fill fs-5"></i>
                        </div>
                        <div>
                            <h5 class="modal-title fw-bold mb-0 text-white" id="examFeedbackModalLabel">Candidate Feedback</h5>
                            <small class="text-muted">How was your exam experience for <strong><?php echo htmlspecialchars($exam_title); ?></strong>?</small>
                        </div>
                    </div>
                </div>
                <div class="modal-body p-4 text-center">
                    <p class="text-muted small mb-3">Your rating helps instructors evaluate difficulty calibration and test fairness.</p>
                    
                    <!-- 5-STAR RATING SELECTOR -->
                    <div class="d-flex justify-content-center align-items-center gap-2 mb-2" id="starRatingContainer">
                        <i class="bi bi-star-fill text-warning fs-1 star-rating-icon" data-value="1" style="cursor: pointer; transition: transform 0.15s ease;"></i>
                        <i class="bi bi-star-fill text-warning fs-1 star-rating-icon" data-value="2" style="cursor: pointer; transition: transform 0.15s ease;"></i>
                        <i class="bi bi-star-fill text-warning fs-1 star-rating-icon" data-value="3" style="cursor: pointer; transition: transform 0.15s ease;"></i>
                        <i class="bi bi-star-fill text-warning fs-1 star-rating-icon" data-value="4" style="cursor: pointer; transition: transform 0.15s ease;"></i>
                        <i class="bi bi-star-fill text-warning fs-1 star-rating-icon" data-value="5" style="cursor: pointer; transition: transform 0.15s ease;"></i>
                    </div>
                    <div class="fw-bold text-warning small mb-4" id="ratingTextDesc">5 / 5 - Excellent Experience</div>
                    <input type="hidden" id="selectedStarRating" value="5">

                    <!-- FEEDBACK COMMENT -->
                    <div class="text-start mb-3">
                        <label class="form-label small fw-bold text-uppercase text-muted">Feedback Comments (Optional)</label>
                        <textarea class="form-control bg-dark border-secondary text-white" id="feedbackCommentText" rows="3" placeholder="Questions clarity, platform pacing, difficulty notes..."></textarea>
                    </div>

                    <div id="feedbackAlertBox" class="alert d-none py-2 px-3 small text-start"></div>
                </div>
                <div class="modal-footer border-top border-secondary border-opacity-25 d-flex justify-content-between p-3">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="dismissFeedbackModal()">
                        <i class="bi bi-skip-forward me-1"></i> Skip Feedback
                    </button>
                    <button type="button" class="btn btn-emerald fw-bold px-4" id="btnSubmitFeedback" onclick="submitExamFeedback()">
                        <i class="bi bi-send-check me-1"></i> Submit &amp; View Results
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const fbModalEl = document.getElementById('examFeedbackModal');
        if (fbModalEl) {
            const modalObj = new bootstrap.Modal(fbModalEl, { backdrop: 'static', keyboard: false });
            modalObj.show();
            setupStarRating();
        }
    });

    function setupStarRating() {
        const stars = document.querySelectorAll('.star-rating-icon');
        const inputVal = document.getElementById('selectedStarRating');
        const desc = document.getElementById('ratingTextDesc');
        const labels = {
            1: '1 / 5 - Very Difficult / Issues Encountered',
            2: '2 / 5 - Challenging / Needs Improvement',
            3: '3 / 5 - Average / Fair Assessment',
            4: '4 / 5 - Good / Clear & Well Paced',
            5: '5 / 5 - Excellent Experience'
        };

        stars.forEach(star => {
            star.addEventListener('mouseenter', function() {
                const v = parseInt(this.getAttribute('data-value'));
                highlightStars(v);
                desc.textContent = labels[v];
            });

            star.addEventListener('click', function() {
                const v = parseInt(this.getAttribute('data-value'));
                inputVal.value = v;
                highlightStars(v);
                desc.textContent = labels[v];
            });
        });

        const container = document.getElementById('starRatingContainer');
        if (container) {
            container.addEventListener('mouseleave', function() {
                const curr = parseInt(inputVal.value);
                highlightStars(curr);
                desc.textContent = labels[curr];
            });
        }

        function highlightStars(val) {
            stars.forEach(s => {
                const sv = parseInt(s.getAttribute('data-value'));
                if (sv <= val) {
                    s.className = 'bi bi-star-fill text-warning fs-1 star-rating-icon';
                } else {
                    s.className = 'bi bi-star text-secondary fs-1 star-rating-icon';
                }
            });
        }
    }

    function dismissFeedbackModal() {
        const el = document.getElementById('examFeedbackModal');
        if (el) {
            const modalInstance = bootstrap.Modal.getInstance(el);
            if (modalInstance) modalInstance.hide();
        }
    }

    function submitExamFeedback() {
        const rating = document.getElementById('selectedStarRating').value;
        const comment = document.getElementById('feedbackCommentText').value.trim();
        const btn = document.getElementById('btnSubmitFeedback');
        const alertBox = document.getElementById('feedbackAlertBox');

        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Recording...';

        const formData = new FormData();
        formData.append('exam_id', '<?php echo $exam_id; ?>');
        formData.append('rating', rating);
        formData.append('feedback_text', comment);
        formData.append('comments', comment);

        fetch('submit_feedback.php', {
            method: 'POST',
            body: formData
        })
        .then(r => r.json())
        .then(data => {
            alertBox.className = 'alert alert-success py-2 px-3 small text-start d-block';
            alertBox.textContent = data.message || 'Feedback recorded successfully!';
            setTimeout(() => {
                dismissFeedbackModal();
            }, 1000);
        })
        .catch(err => {
            alertBox.className = 'alert alert-danger py-2 px-3 small text-start d-block';
            alertBox.textContent = 'Feedback registered. Showing results...';
            setTimeout(() => {
                dismissFeedbackModal();
            }, 1200);
        });
    }
    </script>
    <?php endif; ?>
</body>
</html>
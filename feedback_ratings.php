<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'teacher'])) {
    header("Location: login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['role'];

// Handle review deletion (POST + CSRF; teachers may only delete feedback on their own exams)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_feedback') {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['fb_flash'] = ['type' => 'danger', 'msg' => 'Security check failed (invalid or expired token). Please reload the page and try again.'];
    } else {
        $fid = intval($_POST['feedback_id'] ?? 0);
        if ($fid <= 0) {
            $_SESSION['fb_flash'] = ['type' => 'danger', 'msg' => 'Invalid review selected.'];
        } else {
            try {
                if ($role === 'admin') {
                    $del = $pdo->prepare("DELETE FROM exam_feedback WHERE id = :fid");
                    $del->execute([':fid' => $fid]);
                } else {
                    $del = $pdo->prepare("DELETE ef FROM exam_feedback ef JOIN exams e ON ef.exam_id = e.exam_id WHERE ef.id = :fid AND e.teacher_id = :tid");
                    $del->execute([':fid' => $fid, ':tid' => $user_id]);
                }
                $_SESSION['fb_flash'] = ($del->rowCount() > 0)
                    ? ['type' => 'success', 'msg' => 'Review deleted successfully.']
                    : ['type' => 'warning', 'msg' => 'Review not found, or you do not have permission to delete it.'];
            } catch (PDOException $e) {
                error_log("Error deleting feedback #" . $fid . ": " . $e->getMessage());
                $_SESSION['fb_flash'] = ['type' => 'danger', 'msg' => 'Could not delete the review due to a database error.'];
            }
        }
    }
    header("Location: feedback_ratings.php");
    exit;
}
$flash = $_SESSION['fb_flash'] ?? null;
unset($_SESSION['fb_flash']);
$csrfToken = chronos_csrf_token();

// Fetch feedback data - teachers see only their exams, admin sees all
if ($role === 'admin') {
    $feedbackStmt = $pdo->query("
        SELECT ef.*, 
               COALESCE(NULLIF(ef.comments, ''), ef.feedback_text, '') AS display_comment,
               COALESCE(ef.created_at, ef.submitted_at, NOW()) AS display_date,
               e.title AS exam_title, e.subject, e.exam_code, u.username AS student_name
        FROM exam_feedback ef
        JOIN exams e ON ef.exam_id = e.exam_id
        JOIN users u ON ef.student_id = u.user_id
        ORDER BY display_date DESC
    ");
} else {
    $feedbackStmt = $pdo->prepare("
        SELECT ef.*, 
               COALESCE(NULLIF(ef.comments, ''), ef.feedback_text, '') AS display_comment,
               COALESCE(ef.created_at, ef.submitted_at, NOW()) AS display_date,
               e.title AS exam_title, e.subject, e.exam_code, u.username AS student_name
        FROM exam_feedback ef
        JOIN exams e ON ef.exam_id = e.exam_id
        JOIN users u ON ef.student_id = u.user_id
        WHERE e.teacher_id = :tid
        ORDER BY display_date DESC
    ");
    $feedbackStmt->execute([':tid' => $user_id]);
}
$all_feedback = $feedbackStmt->fetchAll();

// Aggregate per-exam stats
if ($role === 'admin') {
    $statsStmt = $pdo->query("
        SELECT e.exam_id, e.title, e.subject, e.exam_code,
               COUNT(ef.id) AS total_reviews,
               ROUND(AVG(ef.rating), 1) AS avg_rating,
               MIN(ef.rating) AS min_rating,
               MAX(ef.rating) AS max_rating
        FROM exams e
        LEFT JOIN exam_feedback ef ON e.exam_id = ef.exam_id
        GROUP BY e.exam_id
        HAVING total_reviews > 0
        ORDER BY avg_rating DESC, total_reviews DESC
    ");
} else {
    $statsStmt = $pdo->prepare("
        SELECT e.exam_id, e.title, e.subject, e.exam_code,
               COUNT(ef.id) AS total_reviews,
               ROUND(AVG(ef.rating), 1) AS avg_rating,
               MIN(ef.rating) AS min_rating,
               MAX(ef.rating) AS max_rating
        FROM exams e
        LEFT JOIN exam_feedback ef ON e.exam_id = ef.exam_id
        WHERE e.teacher_id = :tid
        GROUP BY e.exam_id
        HAVING total_reviews > 0
        ORDER BY avg_rating DESC, total_reviews DESC
    ");
    $statsStmt->execute([':tid' => $user_id]);
}
$exam_stats = $statsStmt->fetchAll();

// Global average
$globalAvg = 0;
$globalCount = count($all_feedback);
if ($globalCount > 0) {
    $sum = array_sum(array_column($all_feedback, 'rating'));
    $globalAvg = round($sum / $globalCount, 1);
}

// Rating distribution (1-5)
$ratingDist = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
foreach ($all_feedback as $fb) {
    $r = intval($fb['rating']);
    if ($r >= 1 && $r <= 5) $ratingDist[$r]++;
}

$backUrl = ($role === 'admin') ? 'admin_dashboard.php' : 'teacher_dashboard.php';
$backLabel = ($role === 'admin') ? 'Admin Dashboard' : 'Teacher Dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Feedback & Ratings - ChronosExam</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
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
        .feedback-stars { color: #f59e0b; letter-spacing: 2px; }
        .feedback-stars .empty { color: #4b5563; }
        .rating-bar-track {
            height: 8px;
            border-radius: 4px;
            background: var(--table-header);
            overflow: hidden;
        }
        .rating-bar-fill {
            height: 100%;
            border-radius: 4px;
            transition: width 0.6s ease;
        }
        .feedback-card {
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .feedback-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 24px rgba(0,0,0,0.1) !important;
        }
        .avg-ring {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-direction: column;
            border: 4px solid #f59e0b;
            background: rgba(245, 158, 11, 0.08);
        }
        .filter-active {
            background-color: var(--emerald-primary) !important;
            color: white !important;
            border-color: var(--emerald-primary) !important;
        }
    </style>
</head>
<body>
    <!-- TOP NAVIGATION BAR -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm sticky-top py-2">
        <div class="container-fluid px-4">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="<?php echo $backUrl; ?>">
                <svg class="svg-clock-logo" viewBox="0 0 48 48" style="width:28px; height:28px;">
                    <circle class="svg-clock-face" cx="24" cy="24" r="20"></circle>
                    <line class="svg-clock-hand-hour" x1="24" y1="24" x2="24" y2="13"></line>
                    <line class="svg-clock-hand-minute" x1="24" y1="24" x2="24" y2="9"></line>
                    <circle class="svg-clock-center" cx="24" cy="24" r="3.5"></circle>
                </svg>
                <span>Chronos<span class="text-emerald">Exam</span></span>
            </a>

            <div class="d-flex align-items-center gap-3">
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Theme</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li><button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature" type="button" onclick="setTheme('signature')"><i class="bi bi-shield-fill-check text-emerald"></i> Signature Emerald</button></li>
                        <li><button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-light" type="button" onclick="setTheme('light')"><i class="bi bi-sun-fill text-warning"></i> Light Mode</button></li>
                        <li><button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-dark" type="button" onclick="setTheme('dark')"><i class="bi bi-moon-stars-fill text-info"></i> Dark Mode</button></li>
                    </ul>
                </div>
                <a href="<?php echo $backUrl; ?>" class="btn btn-outline-light btn-sm fw-bold px-3">
                    <i class="bi bi-arrow-left me-1"></i> <?php echo $backLabel; ?>
                </a>
                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <div class="container-fluid p-4 p-md-5">
        <!-- PAGE HEADER -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <h2 class="fw-bold mb-1"><i class="bi bi-star-fill text-warning me-2"></i>Feedback & Ratings</h2>
                <p class="text-muted small mb-0">Student post-exam reviews, satisfaction ratings, and assessment quality insights</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-warning text-dark px-3 py-2 fs-6">
                    <i class="bi bi-chat-square-text me-1"></i> <?php echo $globalCount; ?> Total Reviews
                </span>
            </div>
        </div>

        <?php if ($flash): ?>
            <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?> alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($flash['msg']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- GLOBAL SUMMARY CARDS -->
        <div class="row g-4 mb-4">
            <!-- Overall Average Rating -->
            <div class="col-md-4">
                <div class="card card-modern p-4 h-100 text-center">
                    <div class="d-flex justify-content-center mb-3">
                        <div class="avg-ring">
                            <span class="fw-bold fs-2" style="color: #f59e0b;"><?php echo $globalAvg; ?></span>
                            <small class="text-muted fw-bold" style="font-size: 0.65rem;">OUT OF 5</small>
                        </div>
                    </div>
                    <h6 class="fw-bold mb-1">Overall Average Rating</h6>
                    <div class="feedback-stars fs-4">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <i class="bi <?php echo ($i <= round($globalAvg)) ? 'bi-star-fill' : 'bi-star empty'; ?>"></i>
                        <?php endfor; ?>
                    </div>
                    <small class="text-muted mt-2">Based on <?php echo $globalCount; ?> student reviews</small>
                </div>
            </div>

            <!-- Rating Distribution -->
            <div class="col-md-4">
                <div class="card card-modern p-4 h-100">
                    <h6 class="fw-bold mb-3"><i class="bi bi-bar-chart-fill text-primary me-2"></i>Rating Distribution</h6>
                    <?php for ($r = 5; $r >= 1; $r--): 
                        $count = $ratingDist[$r];
                        $pct = ($globalCount > 0) ? round(($count / $globalCount) * 100) : 0;
                        $barColors = [5 => '#10b981', 4 => '#34d399', 3 => '#f59e0b', 2 => '#f97316', 1 => '#ef4444'];
                    ?>
                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="fw-bold small" style="width: 20px;"><?php echo $r; ?></span>
                            <i class="bi bi-star-fill text-warning" style="font-size: 0.75rem;"></i>
                            <div class="rating-bar-track flex-grow-1">
                                <div class="rating-bar-fill" style="width: <?php echo $pct; ?>%; background-color: <?php echo $barColors[$r]; ?>;"></div>
                            </div>
                            <span class="small text-muted fw-bold" style="width: 45px; text-align: right;"><?php echo $count; ?> (<?php echo $pct; ?>%)</span>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>

            <!-- Quick Stats -->
            <div class="col-md-4">
                <div class="card card-modern p-4 h-100">
                    <h6 class="fw-bold mb-3"><i class="bi bi-lightning-fill text-warning me-2"></i>Quick Insights</h6>
                    <div class="d-flex flex-column gap-3">
                        <div class="d-flex justify-content-between align-items-center p-3 rounded-3 border" style="background-color: var(--table-header);">
                            <span class="small fw-bold text-muted">Exams Reviewed</span>
                            <span class="fw-bold text-emerald fs-5"><?php echo count($exam_stats); ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center p-3 rounded-3 border" style="background-color: var(--table-header);">
                            <span class="small fw-bold text-muted">5-Star Reviews</span>
                            <span class="fw-bold text-warning fs-5"><?php echo $ratingDist[5]; ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center p-3 rounded-3 border" style="background-color: var(--table-header);">
                            <span class="small fw-bold text-muted">Low Ratings (1-2★)</span>
                            <span class="fw-bold text-danger fs-5"><?php echo $ratingDist[1] + $ratingDist[2]; ?></span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center p-3 rounded-3 border" style="background-color: var(--table-header);">
                            <span class="small fw-bold text-muted">With Comments</span>
                            <span class="fw-bold text-primary fs-5"><?php echo count(array_filter($all_feedback, function($f){ return !empty(trim($f['display_comment'] ?? $f['comments'] ?? $f['feedback_text'] ?? '')); })); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- PER-EXAM RATINGS BREAKDOWN TABLE -->
        <?php if (count($exam_stats) > 0): ?>
        <div class="card card-modern p-4 mb-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0"><i class="bi bi-journal-check text-emerald me-2"></i>Per-Exam Rating Summary</h5>
                <span class="badge bg-emerald px-3 py-1.5"><?php echo count($exam_stats); ?> Exams</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="py-3">Exam Code</th>
                            <th class="py-3">Title / Subject</th>
                            <th class="py-3 text-center">Reviews</th>
                            <th class="py-3 text-center">Avg Rating</th>
                            <th class="py-3 text-center">Stars</th>
                            <th class="py-3 text-center">Range</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($exam_stats as $es): ?>
                            <tr>
                                <td class="fw-bold text-primary"><?php echo htmlspecialchars($es['exam_code']); ?></td>
                                <td>
                                    <div class="fw-bold"><?php echo htmlspecialchars($es['title']); ?></div>
                                    <small class="text-muted"><?php echo htmlspecialchars($es['subject']); ?></small>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-light text-dark border px-3 py-1"><?php echo $es['total_reviews']; ?></span>
                                </td>
                                <td class="text-center">
                                    <span class="fw-bold fs-5" style="color: #f59e0b;"><?php echo $es['avg_rating']; ?></span>
                                    <small class="text-muted"> / 5</small>
                                </td>
                                <td class="text-center feedback-stars">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="bi <?php echo ($i <= round($es['avg_rating'])) ? 'bi-star-fill' : 'bi-star empty'; ?>" style="font-size: 0.9rem;"></i>
                                    <?php endfor; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-success-subtle text-success border border-success-subtle small"><?php echo $es['min_rating']; ?>★ - <?php echo $es['max_rating']; ?>★</span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- INDIVIDUAL FEEDBACK CARDS -->
        <div class="card card-modern p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <h5 class="fw-bold mb-0"><i class="bi bi-chat-square-text-fill text-warning me-2"></i>All Student Reviews</h5>
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-sm btn-outline-secondary fw-bold filter-btn filter-active" data-filter="all" onclick="filterFeedback('all', this)">All</button>
                    <button class="btn btn-sm btn-outline-success fw-bold filter-btn" data-filter="5" onclick="filterFeedback('5', this)">5★</button>
                    <button class="btn btn-sm btn-outline-success fw-bold filter-btn" data-filter="4" onclick="filterFeedback('4', this)">4★</button>
                    <button class="btn btn-sm btn-outline-warning fw-bold filter-btn" data-filter="3" onclick="filterFeedback('3', this)">3★</button>
                    <button class="btn btn-sm btn-outline-danger fw-bold filter-btn" data-filter="low" onclick="filterFeedback('low', this)">1-2★</button>
                </div>
            </div>

            <?php if (count($all_feedback) > 0): ?>
                <div class="row g-3" id="feedbackGrid">
                    <?php foreach ($all_feedback as $fb): 
                        $rating = intval($fb['rating']);
                        $ratingLabel = ['', 'Very Difficult', 'Challenging', 'Average', 'Good', 'Excellent'];
                        $ratingColor = ['', '#ef4444', '#f97316', '#f59e0b', '#34d399', '#10b981'];
                        $commentText = trim($fb['display_comment'] ?? $fb['comments'] ?? $fb['feedback_text'] ?? '');
                        $hasComment = !empty($commentText);
                        $dateVal = $fb['display_date'] ?? $fb['submitted_at'] ?? $fb['created_at'] ?? 'now';
                    ?>
                        <div class="col-md-6 col-lg-4 feedback-item" data-rating="<?php echo $rating; ?>">
                            <div class="card feedback-card p-3 h-100 border shadow-sm rounded-4">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <div>
                                        <div class="fw-bold"><?php echo htmlspecialchars($fb['student_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars($fb['exam_title'] ?? '', ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($fb['exam_code'] ?? '', ENT_QUOTES, 'UTF-8'); ?>)</small>
                                    </div>
                                    <span class="badge px-2 py-1 fw-bold" style="background-color: <?php echo $ratingColor[$rating]; ?>; color: white;">
                                        <?php echo $rating; ?>★
                                    </span>
                                </div>
                                <div class="feedback-stars mb-2" style="font-size: 0.9rem;">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <i class="bi <?php echo ($i <= $rating) ? 'bi-star-fill' : 'bi-star empty'; ?>"></i>
                                    <?php endfor; ?>
                                    <span class="ms-2 small fw-bold" style="color: <?php echo $ratingColor[$rating]; ?>;"><?php echo $ratingLabel[$rating]; ?></span>
                                </div>
                                <?php if ($hasComment): ?>
                                    <div class="p-2 rounded-3 border small text-muted mb-2" style="background-color: var(--table-header);">
                                        <i class="bi bi-quote me-1"></i><?php echo htmlspecialchars($commentText, ENT_QUOTES, 'UTF-8'); ?>
                                    </div>
                                <?php else: ?>
                                    <div class="small text-muted fst-italic mb-2"><i class="bi bi-dash-circle me-1"></i>No written comments provided</div>
                                <?php endif; ?>
                                <div class="d-flex justify-content-between align-items-center mt-auto">
                                    <div class="small text-muted">
                                        <i class="bi bi-clock me-1"></i><?php echo date('M d, Y \a\t h:i A', strtotime($dateVal)); ?>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-danger fw-bold"
                                            data-feedback-id="<?php echo intval($fb['id']); ?>"
                                            data-student="<?php echo htmlspecialchars($fb['student_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                            onclick="confirmDeleteFeedback(this)">
                                        <i class="bi bi-trash me-1"></i> Delete
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-5">
                    <div class="text-muted mb-3" style="font-size: 64px;"><i class="bi bi-chat-square-text"></i></div>
                    <h5 class="fw-bold text-muted">No Feedback Received Yet</h5>
                    <p class="text-muted small">Student reviews will appear here once exams with feedback enabled are completed.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- DELETE CONFIRMATION MODAL -->
    <div class="modal fade" id="deleteFeedbackModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="feedback_ratings.php" class="modal-content">
                <input type="hidden" name="action" value="delete_feedback">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                <input type="hidden" name="feedback_id" id="deleteFeedbackId" value="">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="bi bi-trash text-danger me-2"></i>Delete Review</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    Are you sure you want to permanently delete the review from <strong id="deleteFeedbackStudent"></strong>? This cannot be undone.
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger fw-bold"><i class="bi bi-trash me-1"></i>Delete</button>
                </div>
            </form>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        function confirmDeleteFeedback(btn) {
            document.getElementById('deleteFeedbackId').value = btn.getAttribute('data-feedback-id');
            document.getElementById('deleteFeedbackStudent').textContent = btn.getAttribute('data-student') || 'this student';
            bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteFeedbackModal')).show();
        }

        function filterFeedback(filter, btnEl) {
            document.querySelectorAll('.filter-btn').forEach(function(b) { b.classList.remove('filter-active'); });
            if (btnEl) btnEl.classList.add('filter-active');

            document.querySelectorAll('.feedback-item').forEach(function(item) {
                var rating = parseInt(item.getAttribute('data-rating'));
                if (filter === 'all') {
                    item.style.display = '';
                } else if (filter === 'low') {
                    item.style.display = (rating <= 2) ? '' : 'none';
                } else {
                    item.style.display = (rating === parseInt(filter)) ? '' : 'none';
                }
            });
        }
    </script>
</body>
</html>
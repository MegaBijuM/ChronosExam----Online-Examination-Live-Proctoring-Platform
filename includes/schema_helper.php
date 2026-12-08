<?php
// includes/schema_helper.php
// Creates the extra table used by the live proctor-alert feature if it does not exist yet.
function chronos_ensure_alerts_table(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS proctor_alerts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        exam_id INT NOT NULL,
        student_id INT NOT NULL,
        message TEXT NOT NULL,
        sender_role VARCHAR(20) DEFAULT NULL,
        sender_name VARCHAR(100) DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        delivered_at DATETIME NULL DEFAULT NULL,
        KEY idx_alert_lookup (student_id, exam_id, delivered_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}


// Per-question difficulty column (used by Exam Timer Mode 6). Safe to run repeatedly.
if (!function_exists('chronos_ensure_difficulty_column')) {
    function chronos_ensure_difficulty_column(PDO $pdo) {
        try {
            $qHave = [];
            foreach ($pdo->query("SHOW COLUMNS FROM questions")->fetchAll(PDO::FETCH_COLUMN) as $c) { $qHave[$c] = true; }
            if (!isset($qHave['difficulty'])) {
                $pdo->exec("ALTER TABLE questions ADD COLUMN `difficulty` VARCHAR(10) NOT NULL DEFAULT 'Medium'");
            }
        } catch (PDOException $e) {}
    }
}

// Columns needed by the 6 Exam Timer Modes + per-question difficulty. Safe to run repeatedly.
// (Previously copy-pasted in create_exam.php, edit_exam.php and my_exams.php.)
if (!function_exists('chronos_ensure_timer_schema')) {
    function chronos_ensure_timer_schema(PDO $pdo) {
        try {
            $have = [];
            foreach ($pdo->query("SHOW COLUMNS FROM exams")->fetchAll(PDO::FETCH_COLUMN) as $c) { $have[$c] = true; }
            $adds = [
                'timer_policy'         => "TINYINT NULL DEFAULT NULL COMMENT 'Timer mode 1-6; NULL = legacy timer_mode'",
                'q_time_seconds'       => "INT NOT NULL DEFAULT 60 COMMENT 'Base seconds per question (modes 1-4)'",
                'carry_cap_seconds'    => "INT NOT NULL DEFAULT 30 COMMENT 'Max unused seconds carried to next question (modes 2-4)'",
                'diff_easy_seconds'    => "INT NOT NULL DEFAULT 30 COMMENT 'Mode 6 easy question seconds'",
                'diff_medium_seconds'  => "INT NOT NULL DEFAULT 60 COMMENT 'Mode 6 medium question seconds'",
                'diff_hard_seconds'    => "INT NOT NULL DEFAULT 90 COMMENT 'Mode 6 hard question seconds'"
            ];
            foreach ($adds as $col => $def) {
                if (!isset($have[$col])) { $pdo->exec("ALTER TABLE exams ADD COLUMN `$col` $def"); }
            }
        } catch (PDOException $e) {}
        chronos_ensure_difficulty_column($pdo);
    }
}
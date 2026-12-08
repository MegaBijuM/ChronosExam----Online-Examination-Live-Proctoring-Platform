<?php
// includes/notification_helper.php

/**
 * Checks for scheduled exams occurring exactly 7 days from today,
 * and inserts a reminder notification into the notifications table without duplicates.
 */
function checkScheduledExam7DayReminders(PDO $pdo, $target_user_id = null) {
    try {
        // Query published/scheduled exams that have a scheduled_date
        // exactly 7 days before an exam's scheduled_date (DATEDIFF = 7)
        $sql = "
            SELECT exam_id, title, exam_code, scheduled_date, scheduled_time, class_id, class_assigned, class 
            FROM exams 
            WHERE (LOWER(status) = 'published' OR LOWER(status) = 'scheduled')
              AND (is_deleted IS NULL OR is_deleted = 0)
              AND scheduled_date IS NOT NULL 
              AND scheduled_date != '0000-00-00'
              AND DATEDIFF(scheduled_date, CURDATE()) = 7
        ";
        $stmt = $pdo->query($sql);
        $exams7Days = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($exams7Days)) {
            return;
        }

        foreach ($exams7Days as $ex) {
            $eid = intval($ex['exam_id']);
            $eTitle = $ex['title'];
            $eCode = $ex['exam_code'];
            $schedDate = date('d M Y', strtotime($ex['scheduled_date']));
            $schedTime = !empty($ex['scheduled_time']) ? date('h:i A', strtotime($ex['scheduled_time'])) : '';
            $timePart = $schedTime ? " at {$schedTime}" : "";

            $notifTitle = "Exam Reminder: 7 Days to " . $eTitle;
            $notifMsg = "Reminder: Assessment '{$eTitle}' ({$eCode}) is scheduled for {$schedDate}{$timePart}. Please review syllabus topics and prepare accordingly.";
            $link = "upcoming_exams.php";

            $clsId = !empty($ex['class_id']) ? intval($ex['class_id']) : null;

            // Target students based strictly on class_id
            if (!empty($clsId)) {
                $stuStmt = $pdo->prepare("SELECT user_id FROM users WHERE role = 'student' AND class_id = ?");
                $stuStmt->execute([$clsId]);
                $students = $stuStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($students as $stu) {
                    $uid = intval($stu['user_id']);
                    if ($target_user_id !== null && intval($target_user_id) !== $uid) {
                        continue;
                    }
                    // Deduplication check
                    $chk = $pdo->prepare("SELECT id FROM notifications WHERE user_id = :uid AND exam_id = :eid AND title = :title LIMIT 1");
                    $chk->execute([':uid' => $uid, ':eid' => $eid, ':title' => $notifTitle]);
                    if (!$chk->fetch()) {
                        $ins = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, :link, 0, :eid, NOW())");
                        $ins->execute([
                            ':uid'   => $uid,
                            ':title' => $notifTitle,
                            ':msg'   => $notifMsg,
                            ':link'  => $link,
                            ':eid'   => $eid
                        ]);
                    }
                }
            } else {
                // Broadcast for all cohorts
                if ($target_user_id !== null) {
                    $uid = intval($target_user_id);
                    $chk = $pdo->prepare("SELECT id FROM notifications WHERE user_id = :uid AND exam_id = :eid AND title = :title LIMIT 1");
                    $chk->execute([':uid' => $uid, ':eid' => $eid, ':title' => $notifTitle]);
                    if (!$chk->fetch()) {
                        $ins = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (:uid, 'student', :title, :msg, :link, 0, :eid, NOW())");
                        $ins->execute([
                            ':uid'   => $uid,
                            ':title' => $notifTitle,
                            ':msg'   => $notifMsg,
                            ':link'  => $link,
                            ':eid'   => $eid
                        ]);
                    }
                } else {
                    $chk = $pdo->prepare("SELECT id FROM notifications WHERE user_id = 0 AND exam_id = :eid AND title = :title LIMIT 1");
                    $chk->execute([':eid' => $eid, ':title' => $notifTitle]);
                    if (!$chk->fetch()) {
                        $ins = $pdo->prepare("INSERT IGNORE INTO notifications (user_id, role, title, message, link, is_read, exam_id, created_at) VALUES (0, 'student', :title, :msg, :link, 0, :eid, NOW())");
                        $ins->execute([
                            ':title' => $notifTitle,
                            ':msg'   => $notifMsg,
                            ':link'  => $link,
                            ':eid'   => $eid
                        ]);
                    }
                }
            }
        }
    } catch (PDOException $e) {
        // Silently fail on DB edge cases
    }
}

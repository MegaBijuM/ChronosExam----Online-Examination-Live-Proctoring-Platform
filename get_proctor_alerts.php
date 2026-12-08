<?php
// get_proctor_alerts.php
// Called by the student's exam page every few seconds. Returns alerts sent by admin/teacher
// that have not been shown yet, then marks them as delivered.
session_start();
require 'includes/db.php';
require_once 'includes/schema_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    session_write_close();
    http_response_code(401);
    echo json_encode(['alerts' => []]);
    exit;
}

$student_id = intval($_SESSION['user_id']);
session_write_close();
$exam_id = intval($_GET['exam_id'] ?? 0);
$alerts = [];

if ($exam_id > 0) {
    try {
        $st = $pdo->prepare("SELECT id, message, sender_name, created_at FROM proctor_alerts WHERE student_id = :s AND exam_id = :e AND delivered_at IS NULL AND created_at > (NOW() - INTERVAL 6 HOUR) ORDER BY id ASC LIMIT 10");
        $st->execute([':s' => $student_id, ':e' => $exam_id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $ids = [];
        foreach ($rows as $r) {
            $alerts[] = [
                'id'         => intval($r['id']),
                'message'    => (string)$r['message'],
                'sender'     => !empty($r['sender_name']) ? (string)$r['sender_name'] : 'your examiner',
                'created_at' => (string)$r['created_at']
            ];
            $ids[] = intval($r['id']);
        }
        if (!empty($ids)) {
            $pdo->exec("UPDATE proctor_alerts SET delivered_at = NOW() WHERE id IN (" . implode(',', $ids) . ")");
        }
    } catch (PDOException $e) {
        // Table may not exist yet (no alert has ever been sent). Nothing to deliver.
    }
}

echo json_encode(['alerts' => $alerts]);

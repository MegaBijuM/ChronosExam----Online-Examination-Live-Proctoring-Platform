<?php
// get_notifications.php
// Lets student/teacher pages check for new in-app notifications without reloading.
session_start();
require 'includes/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$role = $_SESSION['role'] ?? '';
if (!isset($_SESSION['user_id']) || !in_array($role, ['student', 'teacher'], true)) {
    session_write_close();
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}

$uid = intval($_SESSION['user_id']);
session_write_close();
$since = intval($_GET['since'] ?? -1);

$count = 0;
$maxId = 0;
$new = [];
try {
    $st = $pdo->prepare("SELECT id, title, message, link FROM notifications WHERE (user_id = :u OR user_id = 0) AND role = :r AND is_read = 0 ORDER BY id DESC LIMIT 20");
    $st->execute([':u' => $uid, ':r' => $role]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $count = count($rows);
    foreach ($rows as $r) {
        $id = intval($r['id']);
        if ($id > $maxId) { $maxId = $id; }
        if ($since >= 0 && $id > $since) {
            $new[] = ['id' => $id, 'title' => (string)$r['title'], 'message' => (string)$r['message'], 'link' => $r['link']];
        }
    }
} catch (PDOException $e) {
}

echo json_encode(['count' => $count, 'max_id' => $maxId, 'items' => array_reverse($new)]);

<?php
/**
 * One active device per student.
 *  - users.active_session : hash of the PHP session id that currently "owns" the student's account
 *  - users.active_seen    : last time that session talked to the server (heartbeat / exam requests)
 * A second device cannot log in while the first one was seen in the last CHRONOS_DEVICE_LOCK_SECONDS seconds.
 * If the first device is closed or goes silent for that long, the account is free again.
 */
if (!defined('CHRONOS_DEVICE_LOCK_SECONDS')) define('CHRONOS_DEVICE_LOCK_SECONDS', 120);

function chronos_device_lock_ensure(PDO $pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = [];
        foreach ($pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN) as $c) $have[$c] = true;
        if (!isset($have['active_session'])) $pdo->exec("ALTER TABLE users ADD COLUMN active_session VARCHAR(64) NULL");
        if (!isset($have['active_seen']))    $pdo->exec("ALTER TABLE users ADD COLUMN active_seen DATETIME NULL");
    } catch (PDOException $e) { /* no rights: lock stays inactive */ }
}

function chronos_device_hash() { return hash('sha256', session_id()); }

/** True when this student's account is currently in use by another live session. */
function chronos_device_lock_busy(PDO $pdo, $user_id) {
    try {
        $st = $pdo->prepare("SELECT active_session, TIMESTAMPDIFF(SECOND, active_seen, NOW()) AS idle FROM users WHERE user_id = :u");
        $st->execute([':u' => $user_id]);
        $r = $st->fetch();
        if (!$r || empty($r['active_session']) || $r['idle'] === null) return false;
        return intval($r['idle']) < CHRONOS_DEVICE_LOCK_SECONDS;
    } catch (PDOException $e) { return false; }
}

function chronos_device_lock_claim(PDO $pdo, $user_id) {
    try {
        $pdo->prepare("UPDATE users SET active_session = :h, active_seen = NOW() WHERE user_id = :u")
            ->execute([':h' => chronos_device_hash(), ':u' => $user_id]);
    } catch (PDOException $e) {}
}

/** Called on every exam request. Returns false if another device has taken over this account. Also refreshes "seen". */
function chronos_device_lock_check(PDO $pdo, $user_id, $hash = null) {
    $hash = $hash ?: chronos_device_hash();
    try {
        $st = $pdo->prepare("SELECT active_session FROM users WHERE user_id = :u");
        $st->execute([':u' => $user_id]);
        $cur = $st->fetchColumn();
        if ($cur === false || $cur === null || $cur === '') {   // nobody owns it (e.g. lock column just added): claim it
            if ($hash === chronos_device_hash()) chronos_device_lock_claim($pdo, $user_id);
            return true;
        }
        if (!hash_equals((string)$cur, $hash)) return false;
        $pdo->prepare("UPDATE users SET active_seen = NOW() WHERE user_id = :u")->execute([':u' => $user_id]);
        return true;
    } catch (PDOException $e) { return true; }
}

function chronos_device_lock_release(PDO $pdo, $user_id) {
    try {
        $pdo->prepare("UPDATE users SET active_session = NULL, active_seen = NULL WHERE user_id = :u AND active_session = :h")
            ->execute([':u' => $user_id, ':h' => chronos_device_hash()]);
    } catch (PDOException $e) {}
}
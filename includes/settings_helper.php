<?php
/**
 * ChronosExam System Settings Helper
 * Provides safe getters/setters for global admin toggles
 * stored in the `system_settings` table.
 */

/**
 * Ensure the system_settings table exists (auto-migration).
 */
function ensureSettingsTable($pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL DEFAULT '',
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Seed defaults if empty
        $chk = $pdo->query("SELECT COUNT(*) FROM system_settings")->fetchColumn();
        if (intval($chk) === 0) {
            $pdo->exec("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES 
                ('fullscreen_lockdown', '0'),
                ('student_result_visibility', '1'),
                ('violation_detection', '1')
            ");
        } else {
            // Ensure keys exist even if table was partially seeded
            $pdo->exec("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('fullscreen_lockdown', '0')");
            $pdo->exec("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('student_result_visibility', '1')");
        }
        // Tab/window-switch violation detection (default ON; admin can turn it off, e.g. while testing)
        $pdo->exec("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES ('violation_detection', '1')");
    } catch (PDOException $e) {
        // Silently fail — table may already exist
    }
}

/**
 * Get a system setting value by key.
 * Returns the default if not found.
 */
function getSetting($pdo, $key, $default = '') {
    try {
        ensureSettingsTable($pdo);
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = :key LIMIT 1");
        $stmt->execute([':key' => $key]);
        $row = $stmt->fetch();
        return $row ? $row['setting_value'] : $default;
    } catch (PDOException $e) {
        return $default;
    }
}

/**
 * Set a system setting value by key (upsert).
 */
function setSetting($pdo, $key, $value) {
    try {
        ensureSettingsTable($pdo);
        $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (:key, :val)
            ON DUPLICATE KEY UPDATE setting_value = :val2, updated_at = NOW()");
        $stmt->execute([':key' => $key, ':val' => $value, ':val2' => $value]);
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Convenience: Check if fullscreen lockdown is enabled.
 */
function isFullscreenLockdownEnabled($pdo) {
    return intval(getSetting($pdo, 'fullscreen_lockdown', '0')) === 1;
}

/**
 * Convenience: Is tab/window-switch violation detection enabled globally? (default ON)
 */
function isViolationDetectionEnabled($pdo) {
    return intval(getSetting($pdo, 'violation_detection', '1')) === 1;
}

/**
 * Violations are only recorded when BOTH the global admin switch and the exam's own switch are ON.
 * $exam is the exam row; a missing/NULL exam column counts as ON so old exams keep their behaviour.
 */
function isViolationDetectionActiveForExam($pdo, $exam) {
    if (!isViolationDetectionEnabled($pdo)) return false;
    if (is_array($exam) && array_key_exists('violation_detection', $exam) && $exam['violation_detection'] !== null) {
        return intval($exam['violation_detection']) === 1;
    }
    return true;
}

?>
<?php
session_start();
require 'includes/db.php';
require_once __DIR__ . '/includes/url_helper.php';

// Clean spacing in class/course/semester text (turns "III BCA  A" into "III BCA A")
function chronos_clean_text($s) {
    $s = str_replace("\xC2\xA0", ' ', (string)$s);
    return trim(preg_replace('/\s+/', ' ', $s));
}

// Turn many date styles (2006-04-03, 03-04-2006, 03/04/2006) into 2006-04-03. Returns '' if unreadable.
function chronos_parse_dob($s) {
    $s = trim((string)$s);
    if ($s === '') { return ''; }
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $s, $m)) {
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
    } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
        $d = (int)$m[1]; $mo = (int)$m[2]; $y = (int)$m[3];
    } else {
        return '';
    }
    if ($y < 1900 || !checkdate($mo, $d, $y)) { return ''; }
    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
}

if (empty($_SESSION['csrf_bulk_delete'])) {
    $_SESSION['csrf_bulk_delete'] = bin2hex(random_bytes(16));
}

// Security Check: Only admins allowed
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit;
}

$message = '';
$statusClass = '';

// Handle Export CSV (Standard & Selective)
if (isset($_GET['export']) || isset($_POST['export'])) {
    $expReq = $_GET['export'] ?? $_POST['export'] ?? '';
    // Filters
    $exp_class = trim($_GET['export_class'] ?? $_POST['export_class'] ?? 'All');
    $exp_course = trim($_GET['export_course'] ?? $_POST['export_course'] ?? 'All');
    $exp_semester = trim($_GET['export_semester'] ?? $_POST['export_semester'] ?? 'All');
    $exp_status = trim($_GET['export_status'] ?? $_POST['export_status'] ?? 'All');
    
    // Available columns mapping
    $availableColumns = [
        'reg_no' => 'Register No',
        'full_name' => 'Student Name',
        'email' => 'Email Address',
        'dob' => 'Date of Birth',
        'class' => 'Class',
        'course' => 'Course',
        'semester' => 'Semester',
        'status' => 'Status',
        'created_at' => 'Registration Date'
    ];
    
    $colsParam = $_GET['columns'] ?? $_POST['columns'] ?? [];
    $selectedColumns = [];
    if (!empty($colsParam) && is_array($colsParam)) {
        foreach ($colsParam as $col) {
            if (isset($availableColumns[$col])) {
                $selectedColumns[$col] = $availableColumns[$col];
            }
        }
    }
    
    // Default fallback columns if none selected (or if requested directly via export=csv)
    if (empty($selectedColumns)) {
        $selectedColumns = [
            'reg_no' => 'Register No',
            'full_name' => 'Student Name',
            'email' => 'Email Address',
            'dob' => 'Date of Birth',
            'class' => 'Class',
            'course' => 'Course',
            'semester' => 'Semester',
            'status' => 'Status'
        ];
    }
    
    $whereClause = "WHERE users.role = 'student'";
    $expParams = [];
    
    if ($exp_class !== 'All' && !empty($exp_class)) {
        $whereClause .= " AND (TRIM(REGEXP_REPLACE(COALESCE(users.class_section, ''), '[[:space:]]+', ' ')) = :exp_cls OR TRIM(REGEXP_REPLACE(COALESCE(users.class, ''), '[[:space:]]+', ' ')) = :exp_cls3 OR c.class_name = :exp_cls2)";
        $expParams[':exp_cls'] = $exp_class;
        $expParams[':exp_cls2'] = $exp_class;
        $expParams[':exp_cls3'] = $exp_class;
    }
    if ($exp_course !== 'All' && !empty($exp_course)) {
        $whereClause .= " AND users.course = :exp_course";
        $expParams[':exp_course'] = $exp_course;
    }
    if ($exp_semester !== 'All' && !empty($exp_semester)) {
        $whereClause .= " AND users.semester = :exp_sem";
        $expParams[':exp_sem'] = $exp_semester;
    }
    if ($exp_status !== 'All' && !empty($exp_status)) {
        $whereClause .= " AND users.status = :exp_status";
        $expParams[':exp_status'] = $exp_status;
    }
    
    $selectFields = [];
    foreach (array_keys($selectedColumns) as $colKey) {
        if ($colKey === 'full_name') {
            $selectFields[] = "COALESCE(users.full_name, users.username) AS full_name";
        } elseif ($colKey === 'class') {
            $selectFields[] = "COALESCE(c.class_name, users.class_section, users.class) AS class";
        } elseif ($colKey === 'dob') {
            $selectFields[] = "users.dob";
        } else {
            $selectFields[] = "users." . $colKey;
        }
    }
    $selectSql = implode(', ', $selectFields);
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=students_export_' . date('Y-m-d_His') . '.csv');
    $output = fopen('php://output', 'w');
    // Output UTF-8 BOM for Microsoft Excel
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    // Write CSV header row
    fputcsv($output, array_values($selectedColumns));
    
    $expStmt = $pdo->prepare("SELECT $selectSql FROM users LEFT JOIN classes c ON users.class_id = c.class_id $whereClause ORDER BY users.reg_no ASC");
    $expStmt->execute($expParams);
    while ($row = $expStmt->fetch(PDO::FETCH_ASSOC)) {
        $dataRow = [];
        foreach (array_keys($selectedColumns) as $colKey) {
            if ($colKey === 'dob') {
                $dobTs = (!empty($row['dob']) && $row['dob'] !== '0000-00-00') ? strtotime($row['dob']) : false;
                $dataRow[] = $dobTs ? date('d-m-Y', $dobTs) : ($row['dob'] ?? '');
            } else {
                $dataRow[] = $row[$colKey] ?? '';
            }
        }
        fputcsv($output, $dataRow);
    }
    fclose($output);
    exit;
}

// Handle Download Sample CSV Template
if (isset($_GET['sample']) && $_GET['sample'] === 'true') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=student_import_sample.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Name', 'RegisterNo', 'Email', 'DOB', 'Class', 'Course', 'Semester']);
    fputcsv($output, ['Mega Biju M', '24UBCAU29', 'megabijumj@gmail.com', '2006-04-03', 'BCA A', 'BCA', 'V']);
    fclose($output);
    exit;
}

// Handle creating a single new student account
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_student'])) {
    $username = trim($_POST['username'] ?? '');
    $reg_no = trim($_POST['reg_no'] ?? '');
    $student_email = trim($_POST['student_email'] ?? '');
    $class_id = !empty($_POST['class_id']) ? intval($_POST['class_id']) : null;
    $dob = $_POST['dob'] ?? '';
    $role = 'student';
    $status = 'active';

    if (empty($username) || empty($reg_no) || empty($dob) || empty($class_id)) {
        $message = "Please fill in all required fields including Class / Cohort and Date of Birth.";
        $statusClass = "alert-danger";
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE reg_no = :reg_no");
        $stmt->execute([':reg_no' => $reg_no]);

        if ($stmt->rowCount() > 0) {
            $message = "A student with this Register Number already exists.";
            $statusClass = "alert-danger";
        } else {
            try {
            // Find class name for legacy column compatibility
            $clsNameStmt = $pdo->prepare("SELECT class_name FROM classes WHERE class_id = ?");
            $clsNameStmt->execute([$class_id]);
            $assignedClassName = $clsNameStmt->fetchColumn() ?: '';

            $cleanName = preg_replace('/[^a-zA-Z]/', '', $username);
            $namePrefix = ucfirst(strtolower(substr($cleanName ?: 'Stud', 0, 4)));
            $raw_password = $namePrefix . '@' . strtoupper(bin2hex(random_bytes(2)));
            $hashed_password = password_hash($raw_password, PASSWORD_DEFAULT);

            $insertStmt = $pdo->prepare("INSERT INTO users (username, full_name, reg_no, email, class_id, class_section, class, dob, password, temp_password, role, status, must_change_password) VALUES (:username, :full_name, :reg_no, :email, :class_id, :class_section, :class, :dob, :password, :temp_pwd, :role, :status, 1)");
            
            if ($insertStmt->execute([
                ':username' => $reg_no, ':full_name' => $username, ':reg_no' => $reg_no, ':email' => $student_email,
                ':class_id' => $class_id, ':class_section' => $assignedClassName, ':class' => $assignedClassName, ':dob' => $dob,
                ':password' => $hashed_password, ':temp_pwd' => $raw_password, ':role' => $role, ':status' => $status
            ])) {
                if (!empty($student_email)) {
                    $to = $student_email;
                    $subject = "Your ChronosExam Portal Credentials";
                    $email_message = "Hello {$username},\n\nYour student account has been created.\nRegister Number: {$reg_no}\nTemporary Password: {$raw_password}\nLogin at: " . chronos_base_url() . "/login.php";
                    @mail($to, $subject, $email_message, "From: admin@chronosexam.com");
                }
                $message = "Student account created successfully for <strong>{$reg_no}</strong>! (Auto-Password: <code>{$raw_password}</code>)";
                $statusClass = "alert-success";
            } else {
                $message = "Database error while creating student account.";
                $statusClass = "alert-danger";
            }
                    } catch (PDOException $e) {
                $message = "Could not create the student: " . htmlspecialchars($e->getMessage());
                $statusClass = "alert-danger";
            }
}
    }
}

// One-time download of the passwords generated by the last bulk import
if (isset($_GET['download_credentials']) && !empty($_SESSION['bulk_credentials'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=student_credentials_' . date('Y-m-d_His') . '.csv');
    $credOut = fopen('php://output', 'w');
    fwrite($credOut, "\xEF\xBB\xBF");
    fputcsv($credOut, ['Register No', 'Name', 'Class / Cohort', 'Email', 'Temporary Password']);
    foreach ($_SESSION['bulk_credentials'] as $credRow) { fputcsv($credOut, $credRow); }
    fclose($credOut);
    unset($_SESSION['bulk_credentials']);
    exit;
}

// Handle Bulk CSV Import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_import'])) {
    if (isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
        $fileTmpPath = $_FILES['csv_file']['tmp_name'];
        if (($handle = fopen($fileTmpPath, "r")) !== FALSE) {
            // Optional: put EVERY student of this file into the cohort picked in the form
            $forcedClass = null;
            $forcedClassId = intval($_POST['bulk_class_id'] ?? 0);
            if ($forcedClassId > 0) {
                $fc = $pdo->prepare("SELECT class_id, class_name FROM classes WHERE class_id = ?");
                $fc->execute([$forcedClassId]);
                $forcedClass = $fc->fetch(PDO::FETCH_ASSOC) ?: null;
            }
            // Otherwise match the CSV "Class" column to a cohort, ignoring case and spaces
            // ("III CS B", "iiicsb" and "III CSB" all match the same cohort).
            $classLookup = [];
            foreach ($pdo->query("SELECT class_id, class_name, class_code FROM classes")->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                foreach (['class_name', 'class_code'] as $k) {
                    $norm = strtolower(preg_replace('/\s+/', '', (string)$cr[$k]));
                    if ($norm !== '' && !isset($classLookup[$norm])) { $classLookup[$norm] = $cr; }
                }
            }

            $insertStmt = $pdo->prepare("INSERT INTO users (username, full_name, reg_no, email, class_id, class_section, class, course, semester, dob, password, temp_password, role, status, must_change_password) VALUES (:username, :full_name, :reg_no, :email, :class_id, :class_section, :class, :course, :semester, :dob, :password, :temp_pwd, :role, :status, 1)");

            fgetcsv($handle); // Skip header
            $imported_count = 0;
            $skipped_count = 0;
            $invalid_dob_count = 0;
            $unassigned_count = 0;
            $unmatchedClasses = [];
            $importedCreds = [];
            while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                $full_name = trim($data[0] ?? '');
                $reg_no = trim($data[1] ?? '');
                $student_email = trim($data[2] ?? '');
                $dob_raw = trim($data[3] ?? '');
                $dob = chronos_parse_dob($dob_raw);
                if ($dob_raw !== '' && $dob === '') { $invalid_dob_count++; }
                $class_section = chronos_clean_text(trim($data[4] ?? ''));
                $course = chronos_clean_text(trim($data[5] ?? ''));
                $semester = chronos_clean_text(trim($data[6] ?? ''));

                if (!empty($full_name) && !empty($reg_no) && !empty($dob)) {
                    $cleanName = preg_replace('/[^a-zA-Z]/', '', $full_name);
                    $namePrefix = ucfirst(strtolower(substr($cleanName ?: 'Stud', 0, 4)));
                    $raw_password = $namePrefix . '@' . strtoupper(bin2hex(random_bytes(2)));
                    $hashed_password = password_hash($raw_password, PASSWORD_DEFAULT);

                    // Decide the cohort
                    $matchedClassId = null;
                    $assignedClassName = $class_section;
                    if ($forcedClass) {
                        $matchedClassId = (int)$forcedClass['class_id'];
                        $assignedClassName = $forcedClass['class_name'];
                    } elseif ($class_section !== '') {
                        $norm = strtolower(preg_replace('/\s+/', '', $class_section));
                        if (isset($classLookup[$norm])) {
                            $matchedClassId = (int)$classLookup[$norm]['class_id'];
                            $assignedClassName = $classLookup[$norm]['class_name'];
                        } else {
                            $unmatchedClasses[$class_section] = ($unmatchedClasses[$class_section] ?? 0) + 1;
                        }
                    }

                    try {
                        if ($insertStmt->execute([
                            ':username' => $reg_no, ':full_name' => $full_name, ':reg_no' => $reg_no, ':email' => $student_email,
                            ':class_id' => $matchedClassId, ':class_section' => $assignedClassName, ':class' => $assignedClassName,
                            ':course' => $course, ':semester' => $semester, ':dob' => $dob,
                            ':password' => $hashed_password, ':temp_pwd' => $raw_password, ':role' => 'student', ':status' => 'active'
                        ])) {
                            $imported_count++;
                            if ($matchedClassId === null) { $unassigned_count++; }
                            $importedCreds[] = [$reg_no, $full_name, $assignedClassName, $student_email, $raw_password];
                        }
                    } catch (PDOException $e) {
                        if ($e->getCode() == 23000) {
                            $skipped_count++;
                        } else {
                            error_log("CSV Import Error: " . $e->getMessage());
                        }
                    }
                }
            }
            fclose($handle);
            $message = "Successfully imported <strong>{$imported_count}</strong> students. Skipped <strong>{$skipped_count}</strong> duplicates.";
            if ($forcedClass) {
                $message .= " All were assigned to <strong>" . htmlspecialchars($forcedClass['class_name']) . "</strong>.";
            }
            if ($invalid_dob_count > 0) {
                $message .= " <strong>{$invalid_dob_count}</strong> row(s) were skipped because the Date of Birth could not be read (use YYYY-MM-DD or DD-MM-YYYY).";
            }
            if ($unassigned_count > 0) {
                $names = [];
                foreach ($unmatchedClasses as $label => $cnt) { $names[] = htmlspecialchars($label) . " ({$cnt})"; }
                $message .= " <strong>{$unassigned_count}</strong> student(s) have <strong>no cohort</strong>"
                          . (!empty($names) ? " - class not found in Manage Classes: " . implode(', ', $names) : " - the Class column was empty")
                          . ". Create the cohort first, or pick one in the Bulk Import box, then re-import or use Edit to assign.";
            }
            if (!empty($importedCreds)) {
                $_SESSION['bulk_credentials'] = $importedCreds;
                $message .= ' <a href="admin_students.php?download_credentials=1" class="fw-bold text-decoration-underline">Download login passwords (CSV)</a> - available once.';
            }
            $statusClass = ($unassigned_count > 0 || $invalid_dob_count > 0) ? "alert-warning" : "alert-success";
        }
    } else {
        $message = "Please upload a valid CSV file.";
        $statusClass = "alert-danger";
    }
}

// Handle selective (bulk) delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['bulk_delete'])) {
    $bulkIds = (isset($_POST['ids']) && is_array($_POST['ids'])) ? array_unique(array_map('intval', $_POST['ids'])) : [];
    $bulkIds = array_values(array_filter($bulkIds, function ($v) { return $v > 0; }));
    $tokenOk = hash_equals((string)($_SESSION['csrf_bulk_delete'] ?? ''), (string)($_POST['csrf'] ?? ''));
    if (!$tokenOk) {
        $_SESSION['flash_message'] = "Security token expired. Please reload the page and try again.";
        $_SESSION['flash_status'] = "alert-danger";
    } elseif (empty($bulkIds)) {
        $_SESSION['flash_message'] = "No students were selected.";
        $_SESSION['flash_status'] = "alert-warning";
    } else {
        $bulkDeleted = 0;
        $bulkFailed = 0;
        $bulkStmt = $pdo->prepare("DELETE FROM users WHERE user_id = :id AND role = 'student'");
        foreach ($bulkIds as $bid) {
            try {
                $bulkStmt->execute([':id' => $bid]);
                $bulkDeleted += $bulkStmt->rowCount();
            } catch (PDOException $e) {
                $bulkFailed++;
            }
        }
        $msg = "Deleted <strong>{$bulkDeleted}</strong> student(s).";
        if ($bulkFailed > 0) { $msg .= " <strong>{$bulkFailed}</strong> could not be deleted (they still have linked exam data)."; }
        $_SESSION['flash_message'] = $msg;
        $_SESSION['flash_status'] = ($bulkFailed > 0) ? "alert-warning" : "alert-success";
    }
    $back = [];
    if (!empty($_POST['filter_class']) && $_POST['filter_class'] !== 'All') { $back['filter_class'] = (string)$_POST['filter_class']; }
    if (!empty($_POST['search'])) { $back['search'] = (string)$_POST['search']; }
    header("Location: admin_students.php" . (empty($back) ? '' : '?' . http_build_query($back)));
    exit;
}

// Handle Delete (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!chronos_verify_csrf($_POST['csrf_token'] ?? '')) {
        $_SESSION['flash_message'] = "Invalid or expired security token. Deletion aborted.";
        $_SESSION['flash_status'] = "alert-danger";
    } else {
        $delete_id = intval($_POST['delete_id']);
        $delStmt = $pdo->prepare("DELETE FROM users WHERE user_id = :id AND role = 'student'");
        $delStmt->execute([':id' => $delete_id]);
        $_SESSION['flash_message'] = "Student account deleted successfully.";
        $_SESSION['flash_status'] = "alert-success";
    }
    header("Location: admin_students.php");
    exit;
}

// Handle Status Toggle
if (isset($_GET['toggle_id']) && isset($_GET['status'])) {
    $toggle_id = intval($_GET['toggle_id']);
    $new_status = ($_GET['status'] === 'deactive') ? 'deactive' : 'active';
    $toggleStmt = $pdo->prepare("UPDATE users SET status = :status WHERE user_id = :id");
    $toggleStmt->execute([':status' => $new_status, ':id' => $toggle_id]);
    header("Location: admin_students.php");
    exit;
}

// Handle Student Password Override & Email Reset
if (isset($_POST['save_custom_password']) || isset($_GET['reset_pwd_id']) || isset($_POST['reset_pwd_id'])) {
    $reset_id = intval($_POST['student_id'] ?? $_POST['reset_pwd_id'] ?? $_GET['reset_pwd_id'] ?? 0);
    $custom_pwd = trim($_POST['custom_password'] ?? '');
    $send_email = !empty($_POST['send_email']) ? 1 : 0;
    
    $stmt = $pdo->prepare("SELECT user_id, full_name, username, reg_no, email, dob FROM users WHERE user_id = :id AND role = 'student'");
    $stmt->execute([':id' => $reset_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
              || isset($_POST['ajax']) || isset($_GET['ajax']);

    if ($user) {
        $name = !empty($user['full_name']) ? $user['full_name'] : $user['username'];
        
        // If no custom password typed, auto-generate dynamic password
        if (empty($custom_pwd)) {
            $cleanName = preg_replace('/[^a-zA-Z]/', '', $name);
            $namePrefix = ucfirst(strtolower(substr($cleanName ?: 'Stud', 0, 4)));
            $custom_pwd = $namePrefix . '@' . strtoupper(bin2hex(random_bytes(2)));
        }
        
        $hashed_password = password_hash($custom_pwd, PASSWORD_DEFAULT);
        
        $updateStmt = $pdo->prepare("UPDATE users SET password = :password, temp_password = :tp, must_change_password = 1 WHERE user_id = :id AND role = 'student'");
        $updateStmt->execute([':password' => $hashed_password, ':tp' => $custom_pwd, ':id' => $reset_id]);
        
        $emailStatus = false;
        $emailNotice = '';
        if ($send_email) {
            if (!empty($user['email'])) {
                $to = $user['email'];
                $subject = "ChronosExam - Student Portal Password Reset";
                $headers = "From: admin@chronosexam.com\r\n" .
                           "Reply-To: admin@chronosexam.com\r\n" .
                           "X-Mailer: PHP/" . phpversion();
                $body = "Hello " . $name . ",\r\n\r\n"
                      . "Your ChronosExam portal temporary password has been reset by the Administrator.\r\n\r\n"
                      . "Login Credentials:\r\n"
                      . "Register Number / Username: " . $user['reg_no'] . "\r\n"
                      . "Temporary Password: " . $custom_pwd . "\r\n\r\n"
                      . "Please log in at: " . chronos_base_url() . "/login.php\r\n\r\n"
                      . "Best regards,\r\nChronosExam Administration";
                $emailStatus = @mail($to, $subject, $body, $headers);
                $emailNotice = $emailStatus ? " (Password emailed to {$user['email']})" : " (Email dispatch queued for {$user['email']})";
            } else {
                $emailNotice = " (Student has no registered email address)";
            }
        }
        
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'success',
                'message' => "Password for {$name} successfully updated to '{$custom_pwd}'." . $emailNotice,
                'temp_password' => $custom_pwd,
                'email_sent' => $emailStatus,
                'student_id' => $reset_id
            ]);
            exit;
        }
        
        $_SESSION['flash_message'] = "Password for {$name} updated: <strong>{$custom_pwd}</strong>" . $emailNotice;
        $_SESSION['flash_status'] = "alert-success";
    } else {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Student record not found.']);
            exit;
        }
        $_SESSION['flash_message'] = "Student record not found.";
        $_SESSION['flash_status'] = "alert-danger";
    }
    
    header("Location: admin_students.php");
    exit;
}

if (isset($_SESSION['flash_message'])) {
    $message = $_SESSION['flash_message'];
    $statusClass = $_SESSION['flash_status'];
    unset($_SESSION['flash_message'], $_SESSION['flash_status']);
}

// Handle Search & Fetch Students
$search = trim($_GET['search'] ?? '');
$filter_class_id = intval($_GET['filter_class_id'] ?? 0);
$filter_class = trim($_GET['filter_class'] ?? 'All');
$filter_course = trim($_GET['course'] ?? 'All');
$params = [];
$whereSql = "WHERE u.role = 'student'";

if (!empty($search)) {
    // each placeholder must be unique (PDO cannot reuse the same named parameter several times)
    $whereSql .= " AND (u.reg_no LIKE :s1 OR u.username LIKE :s2 OR u.full_name LIKE :s3 OR c.class_name LIKE :s4 OR c.class_code LIKE :s5 OR u.class_section LIKE :s6)";
    $like = "%{$search}%";
    foreach ([':s1', ':s2', ':s3', ':s4', ':s5', ':s6'] as $sp) { $params[$sp] = $like; }
}

if ($filter_class_id > 0) {
    $whereSql .= " AND u.class_id = :fcid";
    $params[':fcid'] = $filter_class_id;
} elseif ($filter_class !== 'All' && !empty($filter_class)) {
    $whereSql .= " AND (c.class_name = :fc1 OR c.class_code = :fc2 OR TRIM(REGEXP_REPLACE(COALESCE(u.class_section, ''), '[[:space:]]+', ' ')) = :fc3 OR TRIM(REGEXP_REPLACE(COALESCE(u.class, ''), '[[:space:]]+', ' ')) = :fc4)";
    foreach ([':fc1', ':fc2', ':fc3', ':fc4'] as $fp) { $params[$fp] = $filter_class; }
}

if ($filter_course !== 'All') {
    $whereSql .= " AND u.course = :fcourse";
    $params[':fcourse'] = $filter_course;
}

$studentStmt = $pdo->prepare("
    SELECT u.*, c.class_name, c.class_code 
    FROM users u 
    LEFT JOIN classes c ON u.class_id = c.class_id 
    $whereSql 
    ORDER BY u.user_id DESC
");
$studentStmt->execute($params);
$students = $studentStmt->fetchAll();

// Get all normalized classes for dropdowns
$allClassesList = $pdo->query("SELECT class_id, class_name, class_code FROM classes ORDER BY class_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Unique classes, courses, and semesters for filters
$classList = array_column($allClassesList, 'class_name');

$allCoursesStmt = $pdo->query("SELECT DISTINCT course FROM users WHERE role='student' AND course IS NOT NULL AND course != '' ORDER BY course");
$courseList = array_column($allCoursesStmt->fetchAll(), 'course');

$allSemestersStmt = $pdo->query("SELECT DISTINCT semester FROM users WHERE role='student' AND semester IS NOT NULL AND semester != '' ORDER BY semester");
$semesterList = array_column($allSemestersStmt->fetchAll(), 'semester');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Students - ChronosExam Admin</title>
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
        .sidebar { min-height: calc(100vh - 65px); }
    </style>
</head>
<body>

    <!-- TOP NAVIGATION -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark shadow-sm px-4 py-2.5 sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand fw-bold d-flex align-items-center gap-2" href="admin_dashboard.php">
                <div class="brand-badge" style="width: 32px; height: 32px; font-size: 1.1rem;">C</div>
                <span>Chronos<span class="text-emerald">Exam</span> Admin</span>
            </a>
            
            <div class="d-flex align-items-center gap-3">
                <!-- 3-WAY THEME SWITCHER DROPDOWN -->
                <div class="dropdown theme-switcher-dropdown">
                    <button class="btn btn-sm btn-theme-toggle dropdown-toggle d-flex align-items-center gap-2 px-3 py-1.5" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="bi bi-shield-fill-check text-emerald theme-icon-active"></i>
                        <span class="theme-label-text small fw-bold">Signature Emerald Green</span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3 p-1">
                        <li>
                            <button class="dropdown-item rounded-2 py-2 small d-flex align-items-center gap-2 theme-opt-signature active" type="button" onclick="setTheme('signature')">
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

                <span class="navbar-text text-white small d-none d-md-block">Administrator</span>
                <a href="logout.php" class="btn btn-outline-danger btn-sm fw-bold px-3">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </nav>

    <div class="container-fluid">
        <div class="row">
            
            <!-- LEFT SIDEBAR -->
            <div class="col-md-2 sidebar py-4">
                <div class="list-group list-group-flush border-0">
                    <a href="admin_dashboard.php" class="list-group-item mb-1">
                        <i class="bi bi-speedometer2 me-2"></i> Overview
                    </a>
                    <a href="admin_classes.php" class="list-group-item mb-1">
                        <i class="bi bi-mortarboard me-2 text-info"></i> Manage Classes
                    </a>
                    <a href="admin_students.php" class="list-group-item active mb-1">
                        <i class="bi bi-people me-2"></i> Manage Students
                    </a>
                    <a href="admin_teachers.php" class="list-group-item mb-1">
                        <i class="bi bi-person-badge me-2"></i> Manage Teachers
                    </a>
                    <a href="admin_live_monitor.php" class="list-group-item mb-1">
                        <i class="bi bi-broadcast me-2 text-danger"></i> Live Monitor & Recovery
                    </a>
                    <a href="admin_analytics.php" class="list-group-item mb-1">
                        <i class="bi bi-graph-up-arrow me-2 text-success"></i> Analytics & Time-Bank
                    </a>
                    <a href="admin_support.php" class="list-group-item mb-1">
                        <i class="bi bi-life-preserver me-2 text-warning"></i> Support Desk
                    </a>
                    <a href="admin_auth_logs.php" class="list-group-item mb-1">
                        <i class="bi bi-shield-lock me-2 text-info"></i> Auth Audit Logs
                    </a>
                    <a href="feedback_ratings.php" class="list-group-item mb-1">
                        <i class="bi bi-star-fill me-2 text-warning"></i> Feedback & Ratings
                    </a>
                    <a href="admin_exams.php" class="list-group-item mb-1">
                        <i class="bi bi-journal-check me-2"></i> View All Exams
                    </a>
                </div>
            </div>

            <!-- RIGHT CONTENT AREA -->
            <div class="col-md-10 p-4 p-md-5">
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h2 class="fw-bold mb-1">Student Account Management</h2>
                        <p class="text-muted small mb-0">Enroll students, configure cohort rosters, or bulk import via CSV</p>
                    </div>
                    <div>
                        <button type="button" class="btn btn-emerald btn-sm fw-bold me-2" data-bs-toggle="modal" data-bs-target="#selectiveExportModal">
                            <i class="bi bi-file-earmark-arrow-down me-1"></i> Selective Export
                        </button>
                        <a href="admin_dashboard.php" class="btn btn-outline-secondary btn-sm fw-bold">Dashboard</a>
                    </div>
                </div>

                <?php if (!empty($message)): ?>
                    <div class="alert <?php echo $statusClass; ?> border-0 shadow-sm rounded-3 mb-4">
                        <?php echo $message; ?>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <!-- LEFT COLUMN: FORMS -->
                    <div class="col-md-4 mb-4">
                        <!-- CREATE SINGLE STUDENT -->
                        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-person-plus-fill me-2 text-primary"></i>Create Student ID</h5>
                            <form action="admin_students.php" method="POST">
                                <input type="hidden" name="create_student" value="1">
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Student Full Name</label>
                                    <input type="text" class="form-control bg-light" name="username" placeholder="e.g. Mega Biju M" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Register Number</label>
                                    <input type="text" class="form-control bg-light" name="reg_no" placeholder="e.g. 24UBCAU29" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Email ID (For Credentials)</label>
                                    <input type="email" class="form-control bg-light" name="student_email" placeholder="e.g. student@college.com">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Date of Birth</label>
                                    <input type="date" class="form-control bg-light" name="dob" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Assigned Class / Cohort <span class="text-danger">*</span></label>
                                    <select name="class_id" class="form-select bg-light" required>
                                        <option value="">-- Select Class / Cohort --</option>
                                        <?php foreach ($allClassesList as $cOpt): ?>
                                            <option value="<?php echo $cOpt['class_id']; ?>">
                                                <?php echo htmlspecialchars($cOpt['class_name'] . ' (' . $cOpt['class_code'] . ')'); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text small">Select from normalized academic classes.</div>
                                </div>
                                <button type="submit" class="btn btn-primary w-100 fw-bold py-2 shadow-sm">
                                    <i class="bi bi-check-circle me-1"></i> Create Student Account
                                </button>
                            </form>
                        </div>

                        <!-- BULK UPLOAD CSV -->
                        <div class="card border-0 shadow-sm rounded-4 p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="fw-bold mb-0"><i class="bi bi-file-earmark-excel-fill me-2 text-success"></i>Bulk Import</h5>
                                <a href="admin_students.php?sample=true" class="small text-decoration-none fw-bold"><i class="bi bi-download"></i> Sample CSV</a>
                            </div>
                            <form action="admin_students.php" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="bulk_import" value="1">
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Upload CSV File</label>
                                    <input type="file" class="form-control bg-light" name="csv_file" accept=".csv" required>
                                    <div class="form-text small text-muted mt-1">Columns: Name, RegNo, Email, DOB, Class, Course, Semester</div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold text-muted small text-uppercase">Assign to Class / Cohort</label>
                                    <select name="bulk_class_id" class="form-select">
                                        <option value="0">Use the "Class" column in the CSV</option>
                                        <?php foreach ($allClassesList as $bc): ?>
                                            <option value="<?php echo (int)$bc['class_id']; ?>"><?php echo htmlspecialchars($bc['class_name']); ?><?php echo !empty($bc['class_code']) ? ' (' . htmlspecialchars($bc['class_code']) . ')' : ''; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text small text-muted mt-1">Pick a cohort to put every student of this file into it, or leave on the default to match each row's Class column.</div>
                                </div>
                                <button type="submit" class="btn btn-success w-100 fw-bold py-2 shadow-sm">
                                    <i class="bi bi-upload me-1"></i> Import Bulk Students
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- STUDENTS LIST TABLE & SEARCH -->
                    <div class="col-md-8">
                        <div class="card card-modern border-0 shadow-sm rounded-4 p-1">
                            <div class="card-header py-3 border-0 d-flex flex-wrap justify-content-between align-items-center gap-2" style="background-color: var(--table-header);">
                                <h5 class="fw-bold mb-0"><i class="bi bi-list-check me-2 text-success"></i>Registered Students</h5>
                                <form action="admin_students.php" method="GET" class="d-flex align-items-center gap-2">
                                    <select name="filter_class_id" class="form-select form-select-sm" style="min-width: 160px;" onchange="this.form.submit()">
                                        <option value="0">All Classes</option>
                                        <?php foreach ($allClassesList as $cOpt): ?>
                                            <option value="<?php echo $cOpt['class_id']; ?>" <?php echo ($filter_class_id === intval($cOpt['class_id'])) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($cOpt['class_name'] . ' (' . $cOpt['class_code'] . ')'); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="search" class="form-control form-control-sm" placeholder="Search Reg No, Name..." value="<?php echo htmlspecialchars($search); ?>" style="min-width: 180px;">
                                    <button type="submit" class="btn btn-primary btn-sm fw-bold">Filter</button>
                                    <?php if(!empty($search) || $filter_class_id > 0 || $filter_class !== 'All'): ?>
                                        <a href="admin_students.php" class="btn btn-outline-secondary btn-sm">Reset</a>
                                    <?php endif; ?>
                                    <button type="submit" form="bulkDeleteForm" id="bulkDeleteBtn" class="btn btn-outline-danger btn-sm fw-bold" disabled>
                                        <i class="bi bi-trash3 me-1"></i>Delete selected (<span id="selCount">0</span>)
                                    </button>
                                </form>
                                <form id="bulkDeleteForm" method="post" action="admin_students.php" onsubmit="return confirmBulkDelete();">
                                    <input type="hidden" name="bulk_delete" value="1">
                                    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($_SESSION['csrf_bulk_delete']); ?>">
                                    <input type="hidden" name="filter_class" value="<?php echo htmlspecialchars($filter_class); ?>">
                                    <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                                </form>
                            </div>
                            <div class="card-body p-0">
                                <table class="table table-hover mb-0 align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="px-3 py-3" style="width: 44px;"><input type="checkbox" class="form-check-input" id="selectAllStudents" title="Select all shown"></th>
                                            <th class="px-4 py-3">Register No</th>
                                            <th class="px-4 py-3">Student Name</th>
                                            <th class="px-4 py-3">Class / Course / Sem</th>
                                            <th class="px-4 py-3 text-end">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (count($students) > 0): ?>
                                            <?php foreach ($students as $stu): ?>
                                                <tr>
                                                    <td class="px-3 py-3"><input type="checkbox" class="form-check-input stu-chk" name="ids[]" value="<?php echo (int)$stu['user_id']; ?>" form="bulkDeleteForm"></td>
                                                    <td class="px-4 py-3 fw-bold text-primary"><?php echo htmlspecialchars($stu['reg_no']); ?></td>
                                                    <td class="px-4 py-3 fw-bold text-dark">
                                                        <?php echo htmlspecialchars($stu['full_name'] ?? $stu['username']); ?>
                                                        <div class="small text-muted fw-normal mt-1" style="font-size: 0.75rem;">
                                                            <?php if (!empty($stu['temp_password'])): ?>
                                                                <span class="d-inline-flex align-items-center gap-2">
                                                                    <i class="bi bi-key-fill text-warning"></i>
                                                                    <code class="stu-pwd" data-pwd="<?php echo htmlspecialchars($stu['temp_password'], ENT_QUOTES); ?>">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</code>
                                                                    <button type="button" class="btn btn-link p-0 stu-pwd-btn" onclick="toggleStuPwd(this)" title="Show / hide password"><i class="bi bi-eye"></i></button>
                                                                    <button type="button" class="btn btn-link p-0 stu-pwd-btn" onclick="copyStuPwd(this)" title="Copy password"><i class="bi bi-clipboard"></i></button>
                                                                </span>
                                                            <?php else: ?>
                                                                <i class="bi bi-shield-lock text-emerald"></i> <span class="text-secondary" title="No issued password is stored for this student. Use the key button to issue a new one.">Password Protected</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                    
                                                    <!-- Clean Class / Cohort Display -->
                                                    <td class="px-4 py-3 text-muted small">
                                                        <?php 
                                                            if (!empty($stu['class_name'])) {
                                                                echo '<span class="badge bg-emerald-subtle text-emerald border border-emerald px-2.5 py-1 font-monospace fw-bold">' . htmlspecialchars($stu['class_name']) . '</span>';
                                                                echo ' <span class="badge bg-secondary-subtle text-secondary small font-monospace">' . htmlspecialchars($stu['class_code']) . '</span>';
                                                            } else {
                                                                $fallbackCls = !empty($stu['class_section']) ? $stu['class_section'] : (!empty($stu['class']) ? $stu['class'] : 'Unassigned');
                                                                echo '<span class="badge bg-light text-muted border px-2 py-1">' . htmlspecialchars($fallbackCls) . '</span>';
                                                            }
                                                        ?>
                                                    </td>

                                                    <!-- Properly Aligned Action Buttons & Status Badge -->
                                                    <td class="px-4 py-3 text-end">
                                                        <div class="table-actions justify-content-end">
                                                            <?php 
                                                                $current_status = $stu['status'] ?? 'active';
                                                                $badge_class = ($current_status === 'active') ? 'bg-success' : 'bg-danger';
                                                                $next_status = ($current_status === 'active') ? 'deactive' : 'active';
                                                            ?>
                                                            <a href="admin_students.php?toggle_id=<?php echo $stu['user_id']; ?>&status=<?php echo $next_status; ?>" class="badge <?php echo $badge_class; ?> text-decoration-none px-2 py-1" title="Click to toggle status">
                                                                <?php echo ucfirst($current_status); ?>
                                                            </a>

                                                            <button type="button" class="btn btn-sm btn-outline-warning" title="Reset / Override Temporary Password" onclick="openResetPasswordModal(<?php echo $stu['user_id']; ?>, '<?php echo htmlspecialchars(addslashes($stu['full_name'] ?? $stu['username'])); ?>', '<?php echo htmlspecialchars(addslashes($stu['reg_no'])); ?>', '<?php echo htmlspecialchars(addslashes($stu['email'] ?? '')); ?>')">
                                                                <i class="bi bi-key-fill"></i>
                                                            </button>

                                                            <a href="edit_student.php?id=<?php echo $stu['user_id']; ?>" class="btn btn-sm btn-outline-primary" title="Edit Student">
                                                                <i class="bi bi-pencil-square"></i>
                                                            </a>
                                                            
                                                            <form method="POST" action="admin_students.php" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this student account?');">
                                                                <input type="hidden" name="csrf_token" value="<?php echo chronos_csrf_token(); ?>">
                                                                <input type="hidden" name="delete_id" value="<?php echo $stu['user_id']; ?>">
                                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete Student">
                                                                    <i class="bi bi-trash"></i>
                                                                </button>
                                                            </form>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="5" class="text-center text-muted py-4">
                                                    No student accounts found.
                                                </td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- SELECTIVE EXPORT MODAL -->
    <div class="modal fade" id="selectiveExportModal" tabindex="-1" aria-labelledby="selectiveExportModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content card-modern border shadow-lg">
                <form action="admin_students.php" method="GET">
                    <input type="hidden" name="export" value="selective">
                    
                    <div class="modal-header border-bottom py-3">
                        <h5 class="modal-title fw-bold d-flex align-items-center gap-2" id="selectiveExportModalLabel">
                            <i class="bi bi-file-earmark-spreadsheet-fill text-emerald fs-4"></i>
                            <span>Selective Student Roster Export</span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body p-4">
                        <p class="text-muted small mb-4">
                            Configure cohort filter criteria and choose the specific attributes you wish to include in your downloadable CSV file.
                        </p>

                        <!-- SECTION 1: FILTER CRITERIA -->
                        <div class="card p-3 mb-4 rounded-3 border bg-body-tertiary">
                            <h6 class="fw-bold text-uppercase small text-muted mb-3">
                                <i class="bi bi-funnel-fill text-primary me-1"></i> 1. Cohort Filtering Criteria
                            </h6>
                            <div class="row g-3">
                                <div class="col-md-6 col-lg-3">
                                    <label class="form-label small fw-bold">Class / Section</label>
                                    <select name="export_class" class="form-select form-select-sm">
                                        <option value="All">All Classes</option>
                                        <?php foreach ($classList as $cls): ?>
                                            <option value="<?php echo htmlspecialchars($cls); ?>" <?php if($filter_class === $cls) echo 'selected'; ?>>
                                                <?php echo htmlspecialchars($cls); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 col-lg-3">
                                    <label class="form-label small fw-bold">Course</label>
                                    <select name="export_course" class="form-select form-select-sm">
                                        <option value="All">All Courses</option>
                                        <?php foreach ($courseList as $crs): ?>
                                            <option value="<?php echo htmlspecialchars($crs); ?>" <?php if($filter_course === $crs) echo 'selected'; ?>>
                                                <?php echo htmlspecialchars($crs); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 col-lg-3">
                                    <label class="form-label small fw-bold">Semester</label>
                                    <select name="export_semester" class="form-select form-select-sm">
                                        <option value="All">All Semesters</option>
                                        <?php foreach ($semesterList as $sem): ?>
                                            <option value="<?php echo htmlspecialchars($sem); ?>">
                                                Sem <?php echo htmlspecialchars($sem); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 col-lg-3">
                                    <label class="form-label small fw-bold">Account Status</label>
                                    <select name="export_status" class="form-select form-select-sm">
                                        <option value="All">All Statuses</option>
                                        <option value="active">Active Only</option>
                                        <option value="deactive">Deactivated / Blocked</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <!-- SECTION 2: COLUMN CHECKLIST -->
                        <div class="card p-3 rounded-3 border bg-body-tertiary">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold text-uppercase small text-muted mb-0">
                                    <i class="bi bi-check2-square text-emerald me-1"></i> 2. Select Columns To Include
                                </h6>
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="toggleAllExportCols(true)">Select All</button>
                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="toggleAllExportCols(false)">Clear</button>
                                </div>
                            </div>

                            <div class="row g-2">
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="reg_no" id="col_reg_no" checked>
                                        <label class="form-check-label small" for="col_reg_no">Register Number</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="full_name" id="col_full_name" checked>
                                        <label class="form-check-label small" for="col_full_name">Student Full Name</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="email" id="col_email" checked>
                                        <label class="form-check-label small" for="col_email">Email Address</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="dob" id="col_dob" checked>
                                        <label class="form-check-label small" for="col_dob">Date of Birth</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="class" id="col_class" checked>
                                        <label class="form-check-label small" for="col_class">Class / Section</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="course" id="col_course" checked>
                                        <label class="form-check-label small" for="col_course">Course Program</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="semester" id="col_semester" checked>
                                        <label class="form-check-label small" for="col_semester">Semester</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="status" id="col_status" checked>
                                        <label class="form-check-label small" for="col_status">Account Status</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4">
                                    <div class="form-check">
                                        <input class="form-check-input exp-col-chk" type="checkbox" name="columns[]" value="created_at" id="col_created_at">
                                        <label class="form-check-label small" for="col_created_at">Registration Date</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer border-top py-3">
                        <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-emerald btn-sm px-4 fw-bold">
                            <i class="bi bi-download me-1"></i> Download CSV Export
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- STUDENT PASSWORD RESET & EMAIL OVERRIDE MODAL -->
    <div class="modal fade" id="studentPasswordResetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content card-modern border shadow-lg">
                <div class="modal-header border-bottom py-3">
                    <div class="d-flex align-items-center gap-2">
                        <div class="avatar-circle" style="width: 38px; height: 38px; background: rgba(245, 158, 11, 0.15); color: #f59e0b; border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                            <i class="bi bi-key-fill fs-5"></i>
                        </div>
                        <div>
                            <h5 class="modal-title fw-bold mb-0">Reset Student Password</h5>
                            <small class="text-muted" id="resetModalStudentSub">Override credentials & notify student</small>
                        </div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <input type="hidden" id="resetStudentId" value="">
                    <input type="hidden" id="resetStudentEmailRaw" value="">
                    
                    <div class="mb-3">
                        <label class="form-label small text-muted fw-bold">Candidate</label>
                        <div class="p-3 rounded-3 bg-body-tertiary border d-flex justify-content-between align-items-center">
                            <div>
                                <strong id="resetStudentName" class="d-block text-body fs-6">Student Name</strong>
                                <span class="font-monospace text-primary small" id="resetStudentReg">Register No</span>
                            </div>
                            <span class="badge bg-secondary-subtle text-secondary small px-2 py-1" id="resetStudentEmailBadge">Email Address</span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="customTempPassword" class="form-label small text-muted fw-bold">Custom Temporary Password</label>
                        <div class="input-group">
                            <input type="text" class="form-control font-monospace fw-bold" id="customTempPassword" required placeholder="Type custom temporary password">
                            <button class="btn btn-outline-secondary btn-sm px-3" type="button" onclick="generateAutoPassword()" title="Generate Random Password">
                                <i class="bi bi-arrow-repeat me-1"></i> Suggest
                            </button>
                        </div>
                        <small class="text-muted d-block mt-1" style="font-size: 0.75rem;">
                            <i class="bi bi-info-circle me-1"></i>You can type a custom temporary password or click Suggest to generate based on student data.
                        </small>
                    </div>

                    <div class="alert alert-light border small text-muted mb-0 rounded-3">
                        <i class="bi bi-envelope-check text-emerald me-1"></i>
                        Click <strong>Save & Email Password</strong> to update the password hash in the database and email the plain-text password to the student's registered address.
                    </div>
                </div>
                <div class="modal-footer border-top py-2.5 d-flex justify-content-between">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                    <div class="d-flex gap-2">
                        <button type="button" id="savePasswordOnlyBtn" class="btn btn-warning btn-sm fw-bold px-3" onclick="executePasswordReset(false)">
                            <i class="bi bi-check2-circle me-1"></i> Save Password
                        </button>
                        <button type="button" id="saveAndEmailBtn" class="btn btn-emerald btn-sm fw-bold px-3" onclick="executePasswordReset(true)">
                            <i class="bi bi-send-fill me-1"></i> Save & Email Password
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/chronos-theme.js"></script>
    <script>
        function toggleAllExportCols(checked) {
            document.querySelectorAll('.exp-col-chk').forEach(function(chk) {
                chk.checked = checked;
            });
        }

        let currentResetStudentData = {};

        function openResetPasswordModal(studentId, studentName, regNo, email) {
            currentResetStudentData = { id: studentId, name: studentName, reg: regNo, email: email };
            
            document.getElementById('resetStudentId').value = studentId;
            document.getElementById('resetStudentName').textContent = studentName;
            document.getElementById('resetStudentReg').textContent = regNo;
            document.getElementById('resetStudentEmailRaw').value = email;
            
            const emailBadge = document.getElementById('resetStudentEmailBadge');
            if (email && email.trim().length > 0) {
                emailBadge.textContent = email;
                emailBadge.className = 'badge bg-primary-subtle text-primary small px-2 py-1';
            } else {
                emailBadge.textContent = 'No Email Registered';
                emailBadge.className = 'badge bg-warning-subtle text-warning small px-2 py-1';
            }

            // Generate initial suggestion: First 4 letters + last 4 of reg_no
            generateAutoPassword();

            const modalEl = document.getElementById('studentPasswordResetModal');
            let modal = bootstrap.Modal.getInstance(modalEl);
            if (!modal) {
                modal = new bootstrap.Modal(modalEl);
            }
            modal.show();
        }

        function generateAutoPassword() {
            const rawName = currentResetStudentData.name || 'Student';
            const cleanName = rawName.replace(/[^a-zA-Z]/g, '');
            const prefix = (cleanName.substring(0, 4) || 'Stud');
            const cleanPrefix = prefix.charAt(0).toUpperCase() + prefix.slice(1).toLowerCase();
            const regNo = currentResetStudentData.reg || '';
            const cleanReg = regNo.replace(/[^a-zA-Z0-9]/g, '');
            const suffix = cleanReg.length >= 4 ? cleanReg.slice(-4) : '2026';
            
            document.getElementById('customTempPassword').value = cleanPrefix + '@' + suffix;
        }

        function executePasswordReset(sendEmail) {
            const studentId = document.getElementById('resetStudentId').value;
            const customPassword = document.getElementById('customTempPassword').value.trim();
            const studentName = currentResetStudentData.name || 'Student';

            if (!customPassword) {
                alert('Please enter or suggest a temporary password.');
                return;
            }

            const targetBtn = sendEmail ? document.getElementById('saveAndEmailBtn') : document.getElementById('savePasswordOnlyBtn');
            const originalHtml = targetBtn.innerHTML;
            targetBtn.disabled = true;
            targetBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Processing...';

            const formData = new FormData();
            formData.append('save_custom_password', '1');
            formData.append('student_id', studentId);
            formData.append('custom_password', customPassword);
            if (sendEmail) {
                formData.append('send_email', '1');
            }
            formData.append('ajax', '1');

            fetch('admin_students.php', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(res => res.json())
            .then(data => {
                targetBtn.disabled = false;
                targetBtn.innerHTML = originalHtml;
                
                if (data.status === 'success') {
                    // Update table UI
                    const pwdEl = document.getElementById('pwd_' + studentId);
                    if (pwdEl) {
                        pwdEl.textContent = data.temp_password || customPassword;
                        pwdEl.className = 'font-monospace text-success fw-bold';
                    }
                    
                    // Close modal
                    const modalEl = document.getElementById('studentPasswordResetModal');
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();

                    alert(data.message || `Password for ${studentName} updated successfully.`);
                } else {
                    alert(data.message || 'Failed to update student password.');
                }
            })
            .catch(err => {
                targetBtn.disabled = false;
                targetBtn.innerHTML = originalHtml;
                alert('Network error while resetting password.');
            });
        }
    </script>
    <script>
        (function () {
            var all = document.getElementById('selectAllStudents');
            var btn = document.getElementById('bulkDeleteBtn');
            var cnt = document.getElementById('selCount');
            function boxes() { return Array.prototype.slice.call(document.querySelectorAll('.stu-chk')); }
            function refresh() {
                var n = boxes().filter(function (b) { return b.checked; }).length;
                if (cnt) { cnt.textContent = n; }
                if (btn) { btn.disabled = (n === 0); }
                if (all) { all.checked = (n > 0 && n === boxes().length); }
            }
            if (all) { all.addEventListener('change', function () { boxes().forEach(function (b) { b.checked = all.checked; }); refresh(); }); }
            document.addEventListener('change', function (ev) { if (ev.target && ev.target.classList && ev.target.classList.contains('stu-chk')) { refresh(); } });
            window.confirmBulkDelete = function () {
                var n = boxes().filter(function (b) { return b.checked; }).length;
                if (n === 0) { return false; }
                return confirm('Delete ' + n + ' selected student(s)? This cannot be undone.');
            };
            refresh();
        })();
    </script>
<style>
        .stu-pwd { color: var(--text-main, inherit); background: rgba(16,185,129,0.12); padding: 1px 8px; border-radius: 6px; font-size: 0.8rem; letter-spacing: 0.5px; }
        .stu-pwd-btn { color: var(--text-muted, #6c757d) !important; line-height: 1; text-decoration: none !important; }
        .stu-pwd-btn:hover { color: #10b981 !important; }
    </style>
    <script>
        function toggleStuPwd(btn) {
            var code = btn.parentNode.querySelector('.stu-pwd');
            var icon = btn.querySelector('i');
            var shown = code.getAttribute('data-shown') === '1';
            code.textContent = shown ? '\u2022\u2022\u2022\u2022\u2022\u2022\u2022\u2022' : code.getAttribute('data-pwd');
            code.setAttribute('data-shown', shown ? '0' : '1');
            icon.className = shown ? 'bi bi-eye' : 'bi bi-eye-slash';
        }
        function copyStuPwd(btn) {
            var code = btn.parentNode.querySelector('.stu-pwd');
            var pwd = code.getAttribute('data-pwd');
            var done = function () { var i = btn.querySelector('i'); i.className = 'bi bi-clipboard-check text-success'; setTimeout(function () { i.className = 'bi bi-clipboard'; }, 1200); };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(pwd).then(done); }
            else { var ta = document.createElement('textarea'); ta.value = pwd; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch (e) {} document.body.removeChild(ta); done(); }
        }
    </script>
</body>
</html>
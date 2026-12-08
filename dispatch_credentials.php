<?php
// dispatch_credentials.php - Credential Dispatcher Endpoint for Admin
session_start();
header('Content-Type: application/json; charset=utf-8');

require 'includes/db.php';

// Security Check: Super Admin only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized access']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'POST request expected']);
    exit;
}

$action         = trim($_POST['action'] ?? 'send_email');
$user_id        = intval($_POST['user_id'] ?? 0);
$recipient_email = trim($_POST['email'] ?? '');
$identifier     = trim($_POST['identifier'] ?? '');
$temp_password  = trim($_POST['temp_password'] ?? '');
$full_name      = trim($_POST['full_name'] ?? $identifier);
$role           = ucfirst(trim($_POST['role'] ?? 'User'));
$portal_url     = trim($_POST['portal_url'] ?? '');

if (empty($portal_url)) {
    require_once __DIR__ . '/includes/url_helper.php';
    $portal_url = chronos_base_url() . '/login.php';   // http://localhost/ChronosExam_test/login.php
}

if ($action === 'send_email') {
    if (empty($recipient_email) || !filter_var($recipient_email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['status' => 'error', 'message' => 'Valid email address is required to dispatch credentials.']);
        exit;
    }

    if (empty($identifier) || empty($temp_password)) {
        echo json_encode(['status' => 'error', 'message' => 'Missing account credentials for dispatch.']);
        exit;
    }

    $subject = "ChronosExam Account Credentials & Sign-in Invitation";

    $htmlContent = "
    <!DOCTYPE html>
    <html>
    <head>
      <meta charset='UTF-8'>
    </head>
    <body style='font-family: -apple-system, BlinkMacSystemFont, Segoe UI, Roboto, sans-serif; background-color: #0b1120; color: #f1f5f9; padding: 25px; margin: 0;'>
      <div style='max-width: 580px; margin: 0 auto; background-color: #1e293b; border-radius: 14px; padding: 32px; border: 1px solid #334155; box-shadow: 0 10px 30px rgba(0,0,0,0.3);'>
        <div style='text-align: center; margin-bottom: 24px;'>
          <h2 style='color: #10b981; margin: 0; font-size: 24px; font-weight: 700;'>ChronosExam Portal Access</h2>
          <p style='color: #94a3b8; margin: 6px 0 0 0; font-size: 14px;'>Official Assessment Management Invitation</p>
        </div>

        <p style='font-size: 15px; line-height: 1.6; color: #e2e8f0;'>Hello <strong>" . htmlspecialchars($full_name) . "</strong>,</p>
        <p style='font-size: 14px; line-height: 1.6; color: #cbd5e1;'>Your <strong>" . htmlspecialchars($role) . "</strong> account has been configured on the ChronosExam platform. Below are your official sign-in credentials:</p>

        <div style='background-color: #0f172a; border-radius: 10px; padding: 18px 22px; margin: 20px 0; border-left: 4px solid #10b981; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 14px;'>
          <div style='margin-bottom: 8px;'><span style='color: #94a3b8;'>Portal URL:</span> <a href='" . htmlspecialchars($portal_url) . "' style='color: #38bdf8; text-decoration: none; font-weight: 600;'>" . htmlspecialchars($portal_url) . "</a></div>
          <div style='margin-bottom: 8px;'><span style='color: #94a3b8;'>Login ID / Username:</span> <strong style='color: #ffffff;'>" . htmlspecialchars($identifier) . "</strong></div>
          <div style='margin-bottom: 8px;'><span style='color: #94a3b8;'>Temporary Password:</span> <strong style='color: #34d399; font-size: 15px;'>" . htmlspecialchars($temp_password) . "</strong></div>
          <div><span style='color: #94a3b8;'>Assigned Role:</span> <strong style='color: #cbd5e1;'>" . htmlspecialchars($role) . "</strong></div>
        </div>

        <div style='text-align: center; margin: 28px 0;'>
          <a href='" . htmlspecialchars($portal_url) . "' style='background-color: #10b981; color: #ffffff; text-decoration: none; font-weight: 700; padding: 12px 28px; border-radius: 8px; display: inline-block; font-size: 14px;'>Log in to ChronosExam</a>
        </div>

        <p style='font-size: 13px; line-height: 1.5; color: #94a3b8;'>Please navigate to the portal link above and sign in. You can modify your password in your profile settings upon initial sign-in.</p>

        <div style='border-top: 1px solid #334155; margin-top: 24px; padding-top: 16px; text-align: center; font-size: 12px; color: #64748b;'>
          &copy; " . date('Y') . " ChronosExam Academic Assessment Platform. Automated dispatch.
        </div>
      </div>
    </body>
    </html>
    ";

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "From: ChronosExam Portal <noreply@chronosexam.com>\r\n";
    $headers .= "Reply-To: noreply@chronosexam.com\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();

    $mailSent = false;
    $mailNote = '';
    require_once __DIR__ . '/includes/notify_helper.php';
    list($smtpOk, $smtpInfo) = chronos_send_mail($recipient_email, $subject, $htmlContent, true);
    if ($smtpOk) {
        $mailSent = true;
    } else {
        $mailNote = $smtpInfo;
        // Fall back to PHP's built-in mail() (only works if the server has a mail service)
        $mailSent = @mail($recipient_email, $subject, $htmlContent, $headers);
    }

    // Ensure temp_password remains null in the database
    if ($user_id > 0) {
        try {
            $upd = $pdo->prepare("UPDATE users SET temp_password = NULL WHERE user_id = :id");
            $upd->execute([':id' => $user_id]);
        } catch (Exception $e) {}
    }

    if ($mailSent) {
        echo json_encode([
            'status' => 'success',
            'message' => "Credential email sent to {$recipient_email}!"
        ]);
    } else {
        echo json_encode([
            'status' => 'error',
            'message' => "Email could not be sent" . ($mailNote !== '' ? " ({$mailNote})" : "") . ". Use 'Copy Login Slip' to share the credentials instead."
        ]);
    }
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
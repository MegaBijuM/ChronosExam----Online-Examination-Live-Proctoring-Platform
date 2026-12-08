<?php
// includes/notify_helper.php
// Helpers: find a user for an issue report, send an in-app notification, send an email (SMTP).

function chronos_find_user(PDO $pdo, $identifier, $email, $role = '') {
    $identifier = trim((string)$identifier);
    $email      = trim((string)$email);
    $role       = strtolower(trim((string)$role));
    $queries = [];
    if ($identifier !== '') {
        $queries[] = [
            "SELECT user_id, username, full_name, email, role FROM users WHERE reg_no = :v1 OR username = :v2 LIMIT 5",
            [':v1' => $identifier, ':v2' => $identifier]
        ];
    }
    if ($email !== '') {
        $queries[] = [
            "SELECT user_id, username, full_name, email, role FROM users WHERE email = :v1 LIMIT 5",
            [':v1' => $email]
        ];
    }
    foreach ($queries as $q) {
        try {
            $st = $pdo->prepare($q[0]);
            $st->execute($q[1]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            continue;
        }
        if (!$rows) { continue; }
        foreach ($rows as $r) {
            if ($role !== '' && strtolower((string)$r['role']) === $role) { return $r; }
        }
        return $rows[0];
    }
    return null;
}

function chronos_notify_user(PDO $pdo, $userId, $role, $title, $message, $link = null) {
    try {
        $st = $pdo->prepare("INSERT INTO notifications (user_id, role, title, message, link, is_read, created_at) VALUES (:u, :r, :t, :m, :l, 0, NOW())");
        $st->execute([
            ':u' => intval($userId),
            ':r' => (string)$role,
            ':t' => (string)$title,
            ':m' => (string)$message,
            ':l' => $link
        ]);
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function chronos_generate_temp_password($len = 10) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $len - 2; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out . '@' . random_int(1, 9);
}

// Returns [true, 'sent'] or [false, 'reason'].
function chronos_send_mail($to, $subject, $body, $isHtml = false) {
    $cfgFile = __DIR__ . '/mail_config.php';
    if (!file_exists($cfgFile)) { return [false, 'email is not configured']; }
    $cfg = include $cfgFile;
    if (!is_array($cfg) || empty($cfg['enabled'])) { return [false, 'email is not enabled (edit includes/mail_config.php)']; }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return [false, 'no valid email address for this user']; }
    return chronos_smtp_send($cfg, $to, $subject, $body, $isHtml);
}

function chronos_smtp_send(array $cfg, $to, $subject, $body, $isHtml = false) {
    $secure = strtolower((string)($cfg['secure'] ?? 'tls'));
    $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $cfg['host'] . ':' . intval($cfg['port']);
    $verify = !isset($cfg['verify_ssl']) || $cfg['verify_ssl'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify]]);

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { return [false, 'could not connect to mail server (' . $errstr . ')']; }
    stream_set_timeout($fp, 15);

    $fail = function ($msg) use ($fp) {
        @fclose($fp);
        return [false, $msg];
    };
    $read = function () use ($fp) {
        $data = '';
        while (($line = fgets($fp, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') { break; }
        }
        return $data;
    };
    $cmd = function ($c) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        return $read();
    };
    $ok = function ($resp, $codes) {
        foreach ((array)$codes as $c) {
            if (strpos($resp, (string)$c) === 0) { return true; }
        }
        return false;
    };

    $r = $read();
    if (!$ok($r, 220)) { return $fail('mail server did not accept the connection'); }
    $r = $cmd('EHLO chronosexam.local');
    if (!$ok($r, 250)) { return $fail('mail server rejected EHLO'); }

    if ($secure !== 'ssl') {
        $r = $cmd('STARTTLS');
        if (!$ok($r, 220)) { return $fail('mail server refused STARTTLS'); }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fail('secure connection failed (if this says certificate, set verify_ssl to false)');
        }
        $r = $cmd('EHLO chronosexam.local');
        if (!$ok($r, 250)) { return $fail('mail server rejected EHLO after TLS'); }
    }

    $r = $cmd('AUTH LOGIN');
    if (!$ok($r, 334)) { return $fail('mail server refused login'); }
    $r = $cmd(base64_encode((string)$cfg['username']));
    if (!$ok($r, 334)) { return $fail('mail username rejected'); }
    $r = $cmd(base64_encode((string)$cfg['password']));
    if (!$ok($r, 235)) { return $fail('mail login failed (check the app password)'); }

    $from = trim((string)($cfg['from'] ?? ''));
    if ($from === '') { $from = (string)$cfg['username']; }
    $fromName = str_replace(["\r", "\n"], '', (string)($cfg['from_name'] ?? 'ChronosExam'));

    $r = $cmd('MAIL FROM:<' . $from . '>');
    if (!$ok($r, 250)) { return $fail('sender address rejected'); }
    $r = $cmd('RCPT TO:<' . $to . '>');
    if (!$ok($r, [250, 251])) { return $fail('recipient address rejected'); }
    $r = $cmd('DATA');
    if (!$ok($r, 354)) { return $fail('mail server refused DATA'); }

    $headers = 'From: ' . $fromName . ' <' . $from . ">\r\n"
        . 'To: <' . $to . ">\r\n"
        . 'Subject: =?UTF-8?B?' . base64_encode((string)$subject) . "?=\r\n"
        . "MIME-Version: 1.0\r\n"
        . 'Content-Type: ' . ($isHtml ? 'text/html' : 'text/plain') . "; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . 'Date: ' . date('r') . "\r\n\r\n";
    fwrite($fp, $headers . chunk_split(base64_encode((string)$body)) . ".\r\n");
    $r = $read();
    if (!$ok($r, 250)) { return $fail('mail server did not accept the message'); }

    $cmd('QUIT');
    @fclose($fp);
    return [true, 'sent'];
}
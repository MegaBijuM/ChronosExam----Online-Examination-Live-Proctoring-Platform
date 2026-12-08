<?php
// includes/url_helper.php
// ONE place that decides the folder name used in every generated link
// (QR codes, direct exam links, login links inside emails).
//
//   Now   : http://localhost/ChronosExam_test/...
//   ngrok : https://xxxx.ngrok-free.app/ChronosExam_test/...
//
// If you ever rename the project folder, change it here only.
// If you later host the app in the web root of a domain, set it to '' (empty).
if (!defined('CHRONOS_APP_FOLDER')) {
    define('CHRONOS_APP_FOLDER', 'ChronosExam_test');
}

if (!function_exists('chronos_base_url')) {
    function chronos_base_url() {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')   // ngrok / proxies terminate TLS
              || (isset($_SERVER['SERVER_PORT']) && intval($_SERVER['SERVER_PORT']) === 443);
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $path = (CHRONOS_APP_FOLDER !== '') ? '/' . trim(CHRONOS_APP_FOLDER, '/') : '';
        return ($https ? 'https://' : 'http://') . $host . $path;
    }
}
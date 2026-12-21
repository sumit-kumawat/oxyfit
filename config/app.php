<?php
// OxyFit Manager - Application Configuration

define('APP_NAME', 'OxyFit Management Portal ERP');

$versionFile = __DIR__ . '/../version.txt';
$appVersion = file_exists($versionFile) ? trim(file_get_contents($versionFile)) : '1.0.0';
define('APP_VERSION', $appVersion ?: '1.0.0');

// System Build Token for version checks
$appJsFile = __DIR__ . '/../app.js';
$indexFile = __DIR__ . '/../index.php';
$buildHashInput = (file_exists($appJsFile) ? filesize($appJsFile) : 0) . (file_exists($indexFile) ? filesize($indexFile) : 0) . (file_exists($versionFile) ? filesize($versionFile) : 0);
define('SERVER_BUILD_ID', 'BUILD_' . substr(md5('OXYFIT_MANAGER_V2_' . $buildHashInput . '_' . APP_VERSION), 0, 12));

// Security & Session Settings
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=()');
}
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if ($isHttps) {
        ini_set('session.cookie_secure', '1');
    }
    @session_start();
}

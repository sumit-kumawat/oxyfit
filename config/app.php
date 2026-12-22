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

// Detect HTTPS reliably behind shared-hosting reverse proxies (Hostinger/LiteSpeed/Cloudflare)
function oxyfit_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($proto === 'https') return true;
    if (stripos((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https') !== false) return true;
    return false;
}

// Canonical site URL (honours proxy headers; used for OAuth redirect URIs and links)
function oxyfit_site_url() {
    $envUrl = getenv('OXYFIT_SITE_URL');
    if ($envUrl) return rtrim($envUrl, '/');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) $host = 'localhost';
    $scheme = oxyfit_is_https() ? 'https' : 'http';
    return $scheme . '://' . $host;
}

// Security & Session Settings
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=()');
    if (oxyfit_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    // Content-Security-Policy: allow the CDNs/assets the SPA uses, disallow object/plugin + frame embedding
    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://checkout.razorpay.com https://js.stripe.com https://sdk.cashfree.com https://uat.billdesk.com https://pay.billdesk.com; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net https://checkout.razorpay.com https://uat.billdesk.com https://pay.billdesk.com; "
        . "font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com data:; "
        . "img-src 'self' data: blob: https:; "
        . "connect-src 'self' https://cdn.jsdelivr.net https://accounts.google.com https://oauth2.googleapis.com https://www.googleapis.com https://api.razorpay.com https://lumberjack.razorpay.com https://api.stripe.com https://api.cashfree.com https://api-sandbox.cashfree.com https://pguat.billdesk.io https://api.billdesk.com; "
        . "frame-src 'self' https://accounts.google.com https://api.razorpay.com https://checkout.razorpay.com https://js.stripe.com https://checkout.stripe.com https://payments.cashfree.com https://uat.billdesk.com https://pay.billdesk.com https://pguat.billdesk.io https://api.billdesk.com; "
        . "object-src 'none'; base-uri 'self'; "
        . "form-action 'self' https://accounts.google.com https://api.razorpay.com https://checkout.razorpay.com https://checkout.stripe.com https://payments.cashfree.com https://uat.billdesk.com https://pay.billdesk.com https://pguat.billdesk.io https://api.billdesk.com";
    header('Content-Security-Policy: ' . $csp);
}
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = oxyfit_is_https();
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if ($isHttps) {
        ini_set('session.cookie_secure', '1');
    }
    @session_start();
}

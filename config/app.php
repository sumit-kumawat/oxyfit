<?php
// OxyFit - Application Configuration

// Production-safe defaults (entry pages inherit this when they require app.php).
if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
    @ini_set('log_errors', '1');
}
error_reporting(E_ALL);

define('APP_NAME', 'OxyFit Management Portal ERP');
// Central OxyFit product contact details and public URLs. Override with env vars per deployment.
$oxyfitEnvEmail = trim((string)(getenv('OXYFIT_PUBLIC_EMAIL') ?: ''));
$oxyfitEnvPhone = trim((string)(getenv('OXYFIT_PUBLIC_PHONE') ?: ''));
$oxyfitProductPhone = preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $oxyfitEnvPhone) ? $oxyfitEnvPhone : '+91 80070 60308';
define('OXYFIT_PRODUCT_EMAIL', filter_var($oxyfitEnvEmail, FILTER_VALIDATE_EMAIL) ? $oxyfitEnvEmail : 'oxyfit@oxyfit.app');
define('OXYFIT_PRODUCT_URL', rtrim(getenv('OXYFIT_PUBLIC_SITE_URL') ?: 'https://www.oxyfit.app', '/'));
// Central multi-tenant base domain used for tenant subdomains (demo.oxyfit.app, cust1.oxyfit.app, ...).
define('OXYFIT_PLATFORM_BASE_DOMAIN', strtolower(trim((string)(getenv('OXYFIT_PLATFORM_BASE_DOMAIN') ?: 'oxyfit.app'))));
define('OXYFIT_PRODUCT_PHONE', $oxyfitProductPhone);
define('OXYFIT_PRODUCT_PHONE_E164', '+' . preg_replace('/\D+/', '', $oxyfitProductPhone));
define('OXYFIT_PRODUCT_WHATSAPP', 'https://wa.me/' . ltrim(OXYFIT_PRODUCT_PHONE_E164, '+'));
define('OXYFIT_LOGIN_URL', rtrim(getenv('OXYFIT_LOGIN_URL') ?: 'https://app.oxyfit.app', '/') . '/');
define('OXYFIT_DOCS_URL', rtrim(getenv('OXYFIT_DOCS_URL') ?: 'https://docs.oxyfit.app', '/'));

$versionFile = __DIR__ . '/../version.txt';
$appVersion = file_exists($versionFile) ? trim(file_get_contents($versionFile)) : '1.0.0';
define('APP_VERSION', $appVersion ?: '1.0.0');

// System Build Token for version checks
$appJsFile = __DIR__ . '/../app.js';
$indexFile = __DIR__ . '/../index.php';
$stylesFile = __DIR__ . '/../styles.css';
$buildHashInput = (file_exists($appJsFile) ? filesize($appJsFile) : 0) . (file_exists($indexFile) ? filesize($indexFile) : 0) . (file_exists($stylesFile) ? filesize($stylesFile) : 0) . (file_exists($versionFile) ? filesize($versionFile) : 0);
define('SERVER_BUILD_ID', 'BUILD_' . substr(md5('OXYFIT_MANAGER_V2_' . $buildHashInput . '_' . APP_VERSION), 0, 12));

// Check whether an IP matches an allowlist entry (plain IP or CIDR).
function oxyfit_ip_in_list($ip, $list) {
    $ip = trim((string)$ip);
    if ($ip === '') return false;
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) return false;
    foreach (preg_split('/[\s,]+/', (string)$list) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        if (strpos($entry, '/') === false) {
            $eBin = @inet_pton($entry);
            if ($eBin !== false && $eBin === $ipBin) return true;
            continue;
        }
        [$subnet, $bits] = explode('/', $entry, 2);
        $subBin = @inet_pton($subnet);
        if ($subBin === false || !is_numeric($bits) || strlen($subBin) !== strlen($ipBin)) continue;
        $bits = (int)$bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) continue;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) continue;
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) continue;
        }
        return true;
    }
    return false;
}

function oxyfit_is_trusted_proxy() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($remote === '') return false;
    $configured = getenv('OXYFIT_TRUSTED_PROXIES');
    if ($configured === false || trim($configured) === '') {
        // Safe default: loopback proxies only. Override via OXYFIT_TRUSTED_PROXIES for
        // shared-hosting/Cloudflare setups that need to trust a specific proxy range.
        $configured = '127.0.0.1,::1';
    }
    return oxyfit_ip_in_list($remote, $configured);
}

// Detect HTTPS. Proxy headers are only honoured when the request arrived from a trusted proxy.
function oxyfit_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (!oxyfit_is_trusted_proxy()) return false;
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($proto === 'https') return true;
    if (stripos((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https') !== false) return true;
    return false;
}

function oxyfit_normalize_canonical_url($url) {
    $url = trim((string)$url);
    if ($url === '') return '';
    $parts = @parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return '';
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
    $host = strtolower($parts['host']);
    if (!preg_match('/^[a-z0-9.\-:\[\]]+$/', $host)) return '';
    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
    return $scheme . '://' . $host . $port . $path;
}

// Canonical site URL (canonical env/config first; Host header only when allowlisted/local)
function oxyfit_site_url() {
    foreach (['OXYFIT_SITE_URL', 'APP_URL'] as $envKey) {
        $envUrl = getenv($envKey);
        if ($envUrl !== false) {
            $normalized = oxyfit_normalize_canonical_url($envUrl);
            if ($normalized !== '') return $normalized;
        }
    }
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) $host = '';
    $hostLower = strtolower($host);
    $bareHost = preg_replace('/:\d+$/', '', $hostLower);
    $isLocal = in_array($bareHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    $allowed = getenv('OXYFIT_ALLOWED_HOSTS');
    $serverName = strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
    $isAllowed = false;
    if ($hostLower !== '') {
        if ($allowed !== false && trim((string)$allowed) !== '') {
            foreach (preg_split('/[\s,]+/', (string)$allowed) as $allowHost) {
                $allowHost = strtolower(trim($allowHost));
                if ($allowHost !== '' && ($allowHost === $hostLower || $allowHost === $bareHost)) {
                    $isAllowed = true;
                    break;
                }
            }
        } elseif ($serverName !== '' && ($serverName === $hostLower || $serverName === $bareHost)) {
            $isAllowed = true;
        }
    }
    if ($hostLower === '' || (!$isLocal && !$isAllowed)) {
        $host = 'localhost';
    }
    $scheme = oxyfit_is_https() ? 'https' : 'http';
    return $scheme . '://' . $host . oxyfit_base_path();
}

/** URL folder the app is installed in ("" at the web root, "/oxyfit" in a sub-folder). */
function oxyfit_base_path(): string {
    static $base = null;
    if ($base !== null) return $base;
    $base = '';
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root = realpath(dirname(__DIR__));
    if ($scriptName === '' || !$scriptFile || !$root || strpos($scriptFile, $root) !== 0) return $base;
    $rel = str_replace('\\', '/', substr($scriptFile, strlen($root)));
    if ($rel !== '' && substr($scriptName, -strlen($rel)) === $rel) {
        $candidate = rtrim(substr($scriptName, 0, -strlen($rel)), '/');
        if (preg_match('#^(/[A-Za-z0-9._~\-]+)*$#', $candidate)) $base = $candidate;
    }
    return $base;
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

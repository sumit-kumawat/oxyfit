<?php
// OxyFit Manager - Local PHP Server & Universal API Routing Handler

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Block direct HTTP access to sensitive config, SQLite/JSON data, scripts & dotfiles
if (preg_match('#^/(config/|includes/|scripts/|tests/|backups/|schema\.sql$|db\.json$|oxyfit_manager\.sqlite|version\.txt$|\.)#i', $uri)) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (strpos($uri, '/api/') === 0 || $uri === '/api') {
    require __DIR__ . '/api/router.php';
    exit;
}

if ($uri === '/admission' || $uri === '/admission/') {
    require __DIR__ . '/admission.php';
    exit;
}

if ($uri === '/belt-exam' || $uri === '/belt-exam/' || $uri === '/belt_exam') {
    require __DIR__ . '/belt_exam.php';
    exit;
}

if ($uri === '/verify' || $uri === '/verify/') {
    require __DIR__ . '/verify.php';
    exit;
}

if ($uri === '/setup' || $uri === '/setup/' || $uri === '/setup.php') {
    require __DIR__ . '/setup.php';
    exit;
}

// Public website (/public): PHP pages; old .html links redirect permanently.
if ($uri === '/public') {
    header('Location: /public/', true, 301);
    exit;
}
if (preg_match('#^/public/([a-z\-]+)\.html$#', $uri, $pubMatch)) {
    $pubTarget = $pubMatch[1] === 'contact' ? 'support' : $pubMatch[1];
    if (is_file(__DIR__ . '/public/' . $pubTarget . '.php')) {
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        header('Location: /public/' . $pubTarget . '.php' . ($qs !== '' ? '?' . $qs : ''), true, 301);
        exit;
    }
}
if ($uri === '/public/_layout.php') {
    http_response_code(404);
    exit;
}
if ($uri === '/public/' || $uri === '/public/index.php') {
    chdir(__DIR__ . '/public');
    require __DIR__ . '/public/index.php';
    exit;
}

if ($uri !== '/' && file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false;
}

// 1st-Load Auto-Installer Redirect when deployed fresh on a server
$isInstalled = file_exists(__DIR__ . '/config/installed.lock') && file_exists(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
if (!$isInstalled) {
    header('Location: /setup.php');
    exit;
}

require __DIR__ . '/index.php';

<?php
// OxyFit - Local PHP Server & Universal API Routing Handler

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

$isReadRequest = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
$queryString = (string)($_SERVER['QUERY_STRING'] ?? '');
$redirectClean = function (string $target) use ($queryString) {
    header('Location: ' . $target . ($queryString !== '' ? '?' . $queryString : ''), true, 301);
    exit;
};

// Addresses never show .php / .html: old links redirect to the clean form.
// Only GET/HEAD are redirected so form posts and API-style calls keep working.
$cleanAliases = [
    '/index.php' => '/',
    '/admission.php' => '/admission', '/admission.html' => '/admission',
    '/belt_exam.php' => '/belt-exam', '/belt_exam.html' => '/belt-exam', '/belt_exam' => '/belt-exam',
    '/verify.php' => '/verify',
    '/setup.php' => '/setup',
];
if ($isReadRequest && isset($cleanAliases[$uri])) {
    $redirectClean($cleanAliases[$uri]);
}

$portalPages = ['/admission' => 'admission.php', '/belt-exam' => 'belt_exam.php', '/verify' => 'verify.php', '/setup' => 'setup.php'];
$portalKey = rtrim($uri, '/');
if ($isReadRequest && isset($portalPages[$portalKey]) && $portalKey !== $uri) {
    $redirectClean($portalKey);
}
if (isset($portalPages[$portalKey]) || (!$isReadRequest && isset($cleanAliases[$uri]) && $uri !== '/index.php')) {
    $file = $portalPages[$portalKey] ?? ltrim($uri, '/');
    require __DIR__ . '/' . $file;
    exit;
}

// Public website (/public): extensionless pages.
if ($uri === '/public') {
    $redirectClean('/public/');
}
if (preg_match('#^/public/([a-z\-]+)\.(php|html)$#', $uri, $pubMatch) && $isReadRequest) {
    $pubTarget = $pubMatch[1] === 'contact' ? 'support' : $pubMatch[1];
    $redirectClean($pubTarget === 'index' ? '/public/' : '/public/' . $pubTarget);
}
if ($uri === '/public/' || preg_match('#^/public/([a-z\-]+)/?$#', $uri, $pubMatch)) {
    $pubPage = $uri === '/public/' ? 'index' : $pubMatch[1];
    if ($uri !== '/public/' && substr($uri, -1) === '/' && $isReadRequest) {
        $redirectClean('/public/' . $pubPage);
    }
    if (is_file(__DIR__ . '/public/' . $pubPage . '.php') && $pubPage[0] !== '_') {
        chdir(__DIR__ . '/public');
        require __DIR__ . '/public/' . $pubPage . '.php';
        exit;
    }
}

if ($uri !== '/' && file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false;
}

if ($uri !== '/') {
    if (strpos($uri, '/public/') === 0) {
        chdir(__DIR__ . '/public');
        $_SERVER['SCRIPT_NAME'] = '/public/404.php';
        require __DIR__ . '/public/404.php';
    } else {
        require __DIR__ . '/404.php';
    }
    exit;
}

// 1st-Load Auto-Installer Redirect when deployed fresh on a server
$isInstalled = file_exists(__DIR__ . '/config/installed.lock') && file_exists(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
if (!$isInstalled) {
    header('Location: /setup');
    exit;
}

require __DIR__ . '/index.php';

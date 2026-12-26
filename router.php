<?php
// OxyFit - Local PHP Server & Universal API Routing Handler

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// Block direct HTTP access to sensitive config, SQLite/JSON data, scripts & dotfiles
if (preg_match('#^/(config/|includes/|scripts/|tests/|backups/|public/_[^/]*\.php$|schema\.sql$|db\.json$|oxyfit_manager\.sqlite|version\.txt$|\.)#i', $uri)) {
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
    $pubTarget = $pubMatch[1];
    $redirectClean($pubTarget === 'index' ? '/public/' : '/public/' . $pubTarget);
}
// Public login shortcut always redirects to the hosted OxyFit app sign-in page.
if ($uri === '/login' || $uri === '/login/') {
    require __DIR__ . '/public/login.php';
    exit;
}
// Documentation (served from public/docs at both /docs and /public/docs).
if (preg_match('#^(/public)?/docs(?:/(.*))?$#', $uri, $docsMatch)) {
    $docsBase = ($docsMatch[1] ?? '') === '/public' ? '/public/docs' : '/docs';
    $docsSub = (string)($docsMatch[2] ?? '');
    // Serve physical docs assets/images without exposing markdown or PHP internals.
    if (preg_match('#^(assets|images)/([A-Za-z0-9._\-/]+)$#', $docsSub, $assetMatch)) {
        $assetFile = __DIR__ . '/public/docs/' . $assetMatch[1] . '/' . $assetMatch[2];
        if (strpos($assetMatch[2], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    if (preg_match('#\.(md|php|json)$#i', $docsSub) && $docsSub !== 'index.php') {
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    $_SERVER['OXYFIT_DOCS_BASE_PATH'] = $docsBase;
    chdir(__DIR__ . '/public/docs');
    require __DIR__ . '/public/docs/index.php';
    exit;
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

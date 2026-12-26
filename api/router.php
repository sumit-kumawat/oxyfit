<?php
// OxyFit - Central Modular PHP API Router

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';

// Central host validation: reject malformed or unconfigured Host headers before auth/routing.
oxyfitEnforceHostPolicy(null, 'app');

// Strict Same-Origin / Allowlist CORS Headers (never reflect arbitrary origins with credentials)
$origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
$serverHost = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$serverHostNoPort = explode(':', $serverHost)[0];
$envAllowed = array_filter(array_map('trim', explode(',', (string)(getenv('OXYFIT_ALLOWED_ORIGINS') ?: ''))));
$originAllowed = false;
if ($origin !== '') {
    if (oxyfitRequestOriginMatches($origin) || in_array($origin, $envAllowed, true)) {
        $originAllowed = true;
    }
}
if ($originAllowed) {
    header("Access-Control-Allow-Origin: {$origin}");
    header("Access-Control-Allow-Credentials: true");
    header("Vary: Origin");
} elseif (oxyfitIsProductWebsiteRequest()) {
    // The product website may be hosted on its own domain; it only needs the public
    // captcha and enquiry endpoints, and never sends cookies.
    header("Access-Control-Allow-Origin: {$origin}");
    header("Vary: Origin");
}
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Branch-Id, X-Institution-Id, X-CSRF-Token, X-Cron-Secret");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Parse request path
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$path = preg_replace('/^.*?\/api\//', '/', $path);
$path = '/' . trim($path, '/');
if ($path === '/') {
    $path = '/';
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Manual or external-cron trigger for hourly demo dataset restoration.
if ($path === '/cron/demo-restore' && ($method === 'GET' || $method === 'POST')) {
    $demoCronAuthorized = (php_sapi_name() === 'cli');
    if (!$demoCronAuthorized) {
        $providedSecret = trim((string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ''));
        $envSecret = trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        $dbSecret = '';
        if ($dbTmp = getDB()) {
            try { $dbSecret = oxyfitGetCronSecret($dbTmp); } catch (Throwable $e) {}
        }
        $expectedSecret = $envSecret !== '' ? $envSecret : $dbSecret;
        if ($expectedSecret !== '' && $providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
            $demoCronAuthorized = true;
        } else {
            $authUser = getCurrentUser();
            if ($authUser && isRootUser($authUser)) $demoCronAuthorized = true;
        }
    }
    if (!$demoCronAuthorized) {
        jsonError('403 Forbidden. Demo restore requires CLI access, valid cron secret, or ROOT authentication.', 403);
    }
    require_once __DIR__ . '/../includes/demo_data.php';
    $demoDb = getDB();
    if (!$demoDb) jsonError('Database unavailable.', 503);
    $force = filter_var($_GET['force'] ?? ($method === 'POST' ? (getJsonBody()['force'] ?? false) : false), FILTER_VALIDATE_BOOLEAN);
    $tick = $force ? oxyfitDemoRunRestore($demoDb, 'inst_default', 'cron', null, true) : oxyfitDemoCronTick($demoDb);
    jsonResponse(['success' => empty($tick['error']), 'result' => $tick, 'timestamp' => date('c')]);
}

// Handle Public HTML aliases if requested via /api/
if ($path === '/belt_exam.html' || $path === '/belt_exam') {
    header("Location: " . oxyfit_base_path() . "/belt-exam");
    exit;
}
if ($path === '/admission.html' || $path === '/admission') {
    header("Location: " . oxyfit_base_path() . "/admission");
    exit;
}

// Automated GitHub Code Update Sync Cron (`/cron/update` - Requires CLI, valid Cron Secret, or Root Auth)
if (($path === '/cron/update') && ($method === 'GET' || $method === 'POST')) {
    $isAuthorizedCron = (php_sapi_name() === 'cli');
    if (!$isAuthorizedCron) {
        // Secrets are accepted only via the X-Cron-Secret header (never query string).
        $providedSecret = trim((string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ''));
        $envSecret = trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        $dbSecret = '';
        if ($dbTmp = getDB()) {
            try { $dbSecret = oxyfitGetCronSecret($dbTmp); } catch (Throwable $e) {}
        }
        $expectedSecret = $envSecret !== '' ? $envSecret : $dbSecret;
        if ($expectedSecret !== '' && $providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
            $isAuthorizedCron = true;
        } else {
            $authUser = getCurrentUser();
            if ($authUser && isRootUser($authUser)) {
                $isAuthorizedCron = true;
            }
        }
    }
    if (!$isAuthorizedCron) {
        jsonError('403 Forbidden. Cron update requires CLI access, valid cron secret, or platform authentication.', 403);
    }
    $projectDir = realpath(__DIR__ . '/..');
    $localCommit = '';
    $remoteCommit = '';
    $updated = false;

    if ($projectDir && is_dir($projectDir . '/.git')) {
        @exec("cd " . escapeshellarg($projectDir) . " && git rev-parse HEAD 2>&1", $localOut, $localRet);
        if ($localRet === 0 && !empty($localOut[0])) {
            $localCommit = trim($localOut[0]);
        }
        @exec("cd " . escapeshellarg($projectDir) . " && git ls-remote origin main 2>&1", $remoteOut, $remoteRet);
        if ($remoteRet === 0 && !empty($remoteOut[0])) {
            $remoteParts = preg_split('/\s+/', trim($remoteOut[0]));
            $remoteCommit = $remoteParts[0] ?? '';
        }

        if (!empty($localCommit) && !empty($remoteCommit) && $localCommit === $remoteCommit) {
            logActivity('Cron Update Checked', 'Local codebase is up to date with remote main branch.', 'system', 'cPanel Cron');
            jsonResponse([
                'success' => true,
                'status' => 'up_to_date',
                'updated' => false,
                'localCommit' => substr($localCommit, 0, 8),
                'remoteCommit' => substr($remoteCommit, 0, 8),
                'message' => 'No new code updates detected. Database untouched.',
                'timestamp' => date('c')
            ]);
        } else {
            @exec("cd " . escapeshellarg($projectDir) . " && git pull origin main --no-rebase 2>&1", $pullOut, $pullRet);
            $updated = ($pullRet === 0);
            $newVer = APP_VERSION;
            $points = [];
            if ($updated && !empty($localCommit)) {
                @exec("cd " . escapeshellarg($projectDir) . " && git log " . escapeshellarg($localCommit . '..HEAD') . " --pretty=format:%s -n 6 2>&1", $logOut, $logRet);
                if ($logRet === 0 && !empty($logOut)) {
                    $points = parseReleaseBulletPoints(implode("\n", $logOut));
                }
                $verFile = $projectDir . '/version.txt';
                $pulledVer = file_exists($verFile) ? trim((string)file_get_contents($verFile)) : APP_VERSION;
                if ($pulledVer === APP_VERSION) {
                    $newVer = incrementSemanticVersion(APP_VERSION, 'patch');
                    @file_put_contents($verFile, $newVer . "\n");
                } else {
                    $newVer = $pulledVer;
                }
                saveReleaseNotesMetadata($newVer, "Update v{$newVer}", $points ?: ['Latest repository fixes pulled']);
                if ($db = getDB()) {
                    try {
                        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                        $sql = $driver === 'mysql'
                            ? "REPLACE INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, 'git-sync', ?)"
                            : "INSERT OR REPLACE INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, 'git-sync', ?)";
                        $db->prepare($sql)->execute(['ver_' . str_replace('.', '_', $newVer), $newVer, "Auto Update v{$newVer}", implode("\n", $points ?: ['Latest code fixes applied']), date('c')]);
                    } catch (Throwable $e) {}
                }
            }
            if ($updated) {
                logActivity('Cron Code Pulled', "Code update v{$newVer} applied.", 'system', 'cPanel Cron');
            } else {
                error_log('[Cron Update] git pull failed (exit ' . $pullRet . '): ' . implode(" ", $pullOut));
                logActivity('Cron Update Failed', 'Remote code update check failed. Details recorded in the server error log.', 'system', 'cPanel Cron');
            }
            jsonResponse([
                'success' => $updated,
                'status' => $updated ? 'updated' : 'pull_error',
                'updated' => $updated,
                'version' => $newVer,
                'updates' => $updated ? $points : [],
                'previousCommit' => substr($localCommit, 0, 8),
                'remoteCommit' => substr($remoteCommit, 0, 8),
                'message' => $updated ? "New code update v{$newVer} applied." : 'Git pull failed. Please check the server error log for details.',
                'timestamp' => date('c')
            ]);
        }
    } else {
        jsonResponse([
            'success' => true,
            'status' => 'non_git_deployment',
            'updated' => false,
            'message' => 'Deployment is not a git repository. GitHub pull skipped.',
            'timestamp' => date('c')
        ]);
    }
}

// CSRF Protection: issue token cookie/header for every request, and reject cookie-authenticated
// mutating requests that do not carry a matching X-CSRF-Token header.
getOrCreateCsrfToken();
// Payment gateway webhooks/return callbacks are cross-site POSTs authenticated by signatures
// (HMAC/JWS) or server-side verification, never by ambient session cookies.
$isPaymentCallbackPath = (bool)preg_match('#^/public/payment-(webhook|return)/#', $path);
if (!$isPaymentCallbackPath && !verifyCsrfRequest()) {
    jsonError('CSRF validation failed. Refresh the page and try again.', 403);
}

// Never allow browsers or proxies to cache API responses (they may contain session-scoped data).
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

// Global server-side authentication gate (defense in depth over per-route requireAuth()).
// Every API path not explicitly public requires a live, non-expired session; unauthenticated
// callers get a hard 401 before any route handler or data source is touched.
$publicExactPaths = [
    '/version', '/public/version',
    '/public/captcha', '/public/branding', '/public/form-config', '/public/mobile-config',
    '/public/admissions', '/admissions',
    '/public/belt-exam', '/belt-exam',
    '/public/applications/submit',
    '/auth/reset-password', '/auth/request-reset',
    '/public/contact', '/public/enquiry', '/public/bug-report',
    '/login', '/login/mfa', '/logout', '/verify-session',
    '/auth/google/start', '/auth/google/callback', '/auth/google/exchange', '/auth/google/signup',
    '/auth/oidc/start', '/auth/oidc/callback', '/auth/oidc/exchange',
];
$publicPrefixes = ['/public/verify-athlete', '/public/candidate-details'];
$isPublicApiPath = in_array($path, $publicExactPaths, true) || $isPaymentCallbackPath;
if (!$isPublicApiPath) {
    foreach ($publicPrefixes as $prefix) {
        if (strpos($path, $prefix) === 0) { $isPublicApiPath = true; break; }
    }
}
if (!$isPublicApiPath && !getCurrentUser()) {
    jsonError('Unauthorized. Session expired or invalid token.', 401, ['reason' => oxyfitPublicAuthReason()]);
}

// Forced password change is enforced server-side: until the initial/reset password is replaced,
// the session may read data but cannot perform any state-changing action.
if (!$isPublicApiPath && !in_array($method, ['GET', 'HEAD'], true)) {
    $gateUser = getCurrentUser();
    $passwordChangePaths = ['/auth/change-password', '/logout', '/auth/step-up', '/login/mfa'];
    if ($gateUser && !empty($gateUser['mustChangePassword']) && !in_array($path, $passwordChangePaths, true)) {
        jsonResponse([
            'success' => false,
            'error' => 'You must change your password before making changes.',
            'code' => 'password_change_required',
        ], 403);
    }
}

// Route Dispatch Pipeline
require_once __DIR__ . '/routes/public.php';
require_once __DIR__ . '/routes/core.php';
require_once __DIR__ . '/routes/students_attendance.php';
require_once __DIR__ . '/routes/finance.php';
require_once __DIR__ . '/routes/comms_admin.php';
require_once __DIR__ . '/routes/support_member.php';
require_once __DIR__ . '/routes/auth_google.php';
require_once __DIR__ . '/routes/crm.php';
require_once __DIR__ . '/routes/demo_data.php';

try {
    handlePublicRoutes($path, $method);
    handleCoreRoutes($path, $method);
    handleGoogleAuthRoutes($path, $method);
    handleStudentsAttendanceRoutes($path, $method);
    handleFinanceRoutes($path, $method);
    handleCommsAdminRoutes($path, $method);
    handleSupportAndMemberRoutes($path, $method);
    handleDemoDataRoutes($path, $method);
    handleCrmRoutes($path, $method);
} catch (Throwable $e) {
    error_log('[API Exception] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    jsonError('A server error occurred. Please try again later.', 500);
}

jsonError("API endpoint route '{$path}' not found", 404);

<?php
// OxyFit - Production Installation & Setup Wizard (Steps 0 -> 1 -> 2 -> 3)

error_reporting(E_ALL);
ini_set('display_errors', '0');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';

function buildSetupRequirements() {
    $uploadsDir = __DIR__ . '/uploads';
    $backupsDir = __DIR__ . '/backups';
    $configDir = __DIR__ . '/config';

    return [
        'php_version' => [
            'name' => 'PHP Runtime (7.4 or higher)',
            'pass' => version_compare(PHP_VERSION, '7.4.0', '>='),
            'current' => 'PHP ' . PHP_VERSION,
            'kind' => 'ext'
        ],
        'pdo_driver' => [
            'name' => 'PDO Database Driver (MySQL / SQLite)',
            'pass' => extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'),
            'current' => trim((extension_loaded('pdo_mysql') ? 'MySQL ' : '') . (extension_loaded('pdo_sqlite') ? 'SQLite' : '')) ?: 'Missing',
            'kind' => 'ext'
        ],
        'json_ext' => [
            'name' => 'JSON Extension',
            'pass' => extension_loaded('json'),
            'current' => extension_loaded('json') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'mbstring' => [
            'name' => 'Mbstring Extension',
            'pass' => extension_loaded('mbstring'),
            'current' => extension_loaded('mbstring') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'openssl' => [
            'name' => 'OpenSSL Extension',
            'pass' => extension_loaded('openssl'),
            'current' => extension_loaded('openssl') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'curl' => [
            'name' => 'cURL Extension (OIDC / payment gateways)',
            'pass' => extension_loaded('curl'),
            'current' => extension_loaded('curl') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'root_writable' => [
            'name' => 'Application Root Writable',
            'pass' => is_writable(__DIR__),
            'current' => is_writable(__DIR__) ? 'Writable' : 'Not Writable (chmod 755)',
            'kind' => 'perm'
        ],
        'config_writable' => [
            'name' => 'Config Directory (/config) Writable',
            'pass' => is_dir($configDir) ? is_writable($configDir) : is_writable(__DIR__),
            'current' => (is_dir($configDir) ? (is_writable($configDir) ? 'Writable' : 'Not Writable') : 'Will Auto-Create'),
            'kind' => 'perm'
        ],
        'uploads_writable' => [
            'name' => 'Uploads Directory (/uploads) Writable',
            'pass' => is_dir($uploadsDir) ? is_writable($uploadsDir) : is_writable(__DIR__),
            'current' => is_dir($uploadsDir) ? (is_writable($uploadsDir) ? 'Writable' : 'Not Writable') : (is_writable(__DIR__) ? 'Ready to Create' : 'Not Writable'),
            'kind' => 'perm'
        ],
        'backups_writable' => [
            'name' => 'Backups Directory (/backups) Writable',
            'pass' => is_dir($backupsDir) ? is_writable($backupsDir) : is_writable(__DIR__),
            'current' => is_dir($backupsDir) ? (is_writable($backupsDir) ? 'Writable' : 'Not Writable') : (is_writable(__DIR__) ? 'Ready to Create' : 'Not Writable'),
            'kind' => 'perm'
        ]
    ];
}

// Privileged setup actions (fix_perms, test_db, forced re-install) require an
// authenticated ROOT / SUPER_ADMIN session against the installed database.
// Fresh installations (no DB yet) are exempt so the wizard keeps working.
function setup_is_installed() {
    $lockFile = __DIR__ . '/config/installed.lock';
    $configFile = __DIR__ . '/config/database.php';
    return file_exists($lockFile) && file_exists($configFile) && filesize($configFile) > 50;
}

function setup_is_root_session_installed() {
    static $cached = null;
    if ($cached !== null) return $cached;
    $cfgFile = __DIR__ . '/config/database.php';
    $db = null;
    if (is_readable($cfgFile)) {
        try {
            require_once __DIR__ . '/includes/db.php';
            $db = getDB(true);
        } catch (Throwable $e) {
            $db = null;
        }
    }
    if (!$db instanceof PDO) {
        $cached = false;
        return false;
    }
    try {
        $token = '';
        $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) $token = substr($auth, 7);
        if ($token === '') $token = (string)($_COOKIE['oxyfit_session'] ?? '');
        if ($token === '') $token = (string)($_SESSION['token'] ?? '');
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/i', $token)) {
            $cached = false;
            return false;
        }
        $st = $db->prepare("SELECT s.expiresAt, s.userJson FROM sessions s WHERE s.token = ? AND s.expiresAt > ? LIMIT 1");
        $st->execute([$token, date('c')]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $cached = false;
            return false;
        }
        $u = json_decode((string)$row['userJson'], true);
        if (!is_array($u)) {
            $cached = false;
            return false;
        }
        $role = strtolower((string)($u['role'] ?? ($u['user']['role'] ?? '')));
        $cached = in_array($role, ['root', 'super_admin'], true);
    } catch (Throwable $e) {
        $cached = false;
    }
    return (bool)$cached;
}

function setup_require_root_or_deny() {
    // Fresh installs are allowed through so the wizard works on first run.
    if (!setup_is_installed()) return;
    header('Content-Type: application/json');
    if (!setup_is_root_session_installed()) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'error' => 'This action requires an active Root (administrator) session in the portal. Sign in as root and retry from the installed application.'
        ]);
        exit;
    }
}

// Resolve a user-supplied SQLite path to a file directly inside the app root.
// Returns null for traversal/arbitrary paths so the installer can never open or
// create a database outside the application directory.
function setup_resolve_sqlite_path($input) {
    $raw = trim((string)$input);
    if ($raw === '') {
        return __DIR__ . '/oxyfit_manager.sqlite';
    }
    if (strpos($raw, "\0") !== false) {
        return null;
    }
    $isAbsolute = (strpos($raw, '/') === 0) || (bool)preg_match('/^[A-Za-z]:[\\\\\/]/', $raw);
    $candidate = $isAbsolute ? $raw : (__DIR__ . '/' . $raw);
    $appRoot = realpath(__DIR__);
    $realDir = realpath(dirname($candidate));
    if ($appRoot === false || $realDir === false || $realDir !== $appRoot) {
        return null;
    }
    $base = basename($candidate);
    if ($base === '' || $base === '.' || $base === '..' || !preg_match('/^[A-Za-z0-9._-]+\.sqlite$/i', $base)) {
        return null;
    }
    return $appRoot . DIRECTORY_SEPARATOR . $base;
}

// One-time credential backup download. The payload lives only in the installer
// session for 15 minutes and is never embedded in the rendered HTML/JS.
if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required.']);
        exit;
    }
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security token mismatch.']);
        exit;
    }
    $payload = $_SESSION['setup_backup_payload'] ?? null;
    $expires = (int)($_SESSION['setup_backup_expires'] ?? 0);
    if (!is_array($payload) || $expires < time()) {
        unset($_SESSION['setup_backup_payload'], $_SESSION['setup_backup_expires']);
        http_response_code(410);
        echo json_encode(['success' => false, 'error' => 'Credentials backup is no longer available. Sign in as root to manage credentials.']);
        exit;
    }
    $format = strtolower(trim((string)($_POST['format'] ?? 'json')));
    if ($format !== 'txt' && $format !== 'json') {
        $format = 'json';
    }
    $filename = 'oxyfit-manager-credentials-backup.' . $format;
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $cron = is_array($payload['cron'] ?? null) ? $payload['cron'] : [];
    $lines = [
        'OxyFit MANAGER - INSTALLATION CREDENTIALS & DATABASE BACKUP',
        '==========================================================',
        'Installed At : ' . ($payload['installedAt'] ?? ''),
        'Portal URL   : ' . ($payload['appUrl'] ?? ''),
        '',
        '[1. ROOT USER ACCOUNT]',
        'Username     : ' . ($payload['rootAccount']['username'] ?? ''),
        'Display Name : ' . ($payload['rootAccount']['name'] ?? ''),
        'Email        : ' . (($payload['rootAccount']['email'] ?? '') !== '' ? $payload['rootAccount']['email'] : '(none)'),
        'Password     : ' . ($payload['rootAccount']['password'] ?? ''),
        '',
        '[2. DEFAULT TENANT ADMIN ACCOUNT]',
        'Username     : ' . ($payload['defaultAdminAccount']['username'] ?? ''),
        'Display Name : ' . ($payload['defaultAdminAccount']['name'] ?? ''),
        'Email        : ' . ($payload['defaultAdminAccount']['email'] ?? ''),
        'Password     : ' . ($payload['defaultAdminAccount']['password'] ?? ''),
        '',
        '[3. DATABASE CONFIGURATION]',
        'Driver       : ' . ($payload['database']['driver'] ?? ''),
        'Host         : ' . ($payload['database']['host'] ?? ''),
        'Port         : ' . ($payload['database']['port'] ?? ''),
        'DB Name      : ' . ($payload['database']['name'] ?? ''),
        'DB Username  : ' . ($payload['database']['username'] ?? ''),
        'DB Password  : ' . (($payload['database']['password'] ?? '') !== '' ? $payload['database']['password'] : '(none)'),
        'Install Mode : ' . ($payload['database']['mode'] ?? ''),
        'Tables Count : ' . ($payload['database']['tablesVerified'] ?? ''),
        '',
        '[4. CRON SYNC]',
        'Schedule     : ' . ($cron['schedule'] ?? '*/5 * * * *'),
        'CLI Command  : ' . ($cron['command'] ?? ''),
        'URL          : ' . ($cron['url'] ?? ''),
        'Header       : X-Cron-Secret: ' . ($cron['secret'] ?? ''),
        '',
        'KEEP THIS FILE SECURE AND DELETE FROM PUBLIC DOWNLOADS AFTER STORING.'
    ];
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", $lines);
    exit;
}

// Action: Attempt to create & set directory permissions safely
if (isset($_GET['action']) && $_GET['action'] === 'fix_perms') {
    setup_require_root_or_deny();
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required.']);
        exit;
    }
    $permCsrf = (string)($_POST['csrf_token'] ?? '');
    $permSess = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($permSess === '' || !hash_equals($permSess, $permCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security token mismatch. Please refresh and try again.']);
        exit;
    }
    $dirs = [__DIR__ . '/config', __DIR__ . '/uploads', __DIR__ . '/backups'];
    foreach ($dirs as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0755, true);
        }
        @chmod($d, 0755);
    }
    $reqs = buildSetupRequirements();
    $allOk = true;
    foreach ($reqs as $r) {
        if (!$r['pass']) { $allOk = false; break; }
    }
    echo json_encode(['success' => $allOk, 'requirements' => $reqs]);
    exit;
}

// Action: AJAX DB Connection Test + Codebase Table/Column Inspection
if (isset($_GET['action']) && $_GET['action'] === 'test_db') {
    setup_require_root_or_deny();
    header('Content-Type: application/json');
    require_once __DIR__ . '/includes/migrations.php';

    $dbDriver = strtolower(trim($_POST['db_driver'] ?? 'mysql'));
    $dbHost = trim($_POST['db_host'] ?? '');
    $dbPort = trim($_POST['db_port'] ?? '') ?: '3306';
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $sqliteFile = setup_resolve_sqlite_path($_POST['sqlite_file'] ?? '');

    if ($dbDriver === 'sqlite') {
        if (!extension_loaded('pdo_sqlite')) {
            echo json_encode(['success' => false, 'error' => 'PDO SQLite extension is not enabled on this PHP runtime.']);
            exit;
        }
        if ($sqliteFile === null) {
            echo json_encode(['success' => false, 'error' => 'SQLite database file must be a .sqlite file inside the application root directory.']);
            exit;
        }
        try {
            $dir = dirname($sqliteFile);
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new Exception("Directory is not writable for SQLite database: {$dir}");
            }
            $pdo = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $audit = inspectSchemaAgainstCodebase($pdo);
            echo json_encode([
                'success' => true,
                'dbName' => basename($sqliteFile),
                'existingTables' => $audit['existingCount'],
                'missingTables' => $audit['missingTables'],
                'missingColumns' => $audit['missingColumns'],
                'needsMigration' => $audit['needsMigration'],
                'message' => $audit['existingCount'] > 0
                    ? "Connected to existing SQLite DB ({$audit['existingCount']} tables found). Choose whether to verify/repair schema or wipe fresh."
                    : 'SQLite database path verified cleanly and ready for fresh installation.'
            ]);
            exit;
        } catch (Throwable $t) {
            echo json_encode(['success' => false, 'error' => 'SQLite Error: ' . $t->getMessage()]);
            exit;
        }
    }

    if (empty($dbHost) || empty($dbName) || empty($dbUser)) {
        echo json_encode(['success' => false, 'error' => 'Please enter DB Host, DB Name, and DB Username before testing.']);
        exit;
    }

    try {
        $dbPortValue = preg_replace('/[^0-9]/', '', $dbPort) ?: '3306';
        $dsnWithDb = "mysql:host={$dbHost};port={$dbPortValue};dbname={$dbName};charset=utf8mb4";
        $dsnNoDb = "mysql:host={$dbHost};port={$dbPortValue};charset=utf8mb4";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4];

        $pdo = null;
        $dbSelected = false;
        try {
            $pdo = new PDO($dsnWithDb, $dbUser, $dbPass, $options);
            $dbSelected = true;
        } catch (PDOException $e) {
            $pdo = new PDO($dsnNoDb, $dbUser, $dbPass, $options);
        }

        $test = $pdo->query("SELECT 1");
        if (!$test || $test->fetchColumn() != 1) {
            echo json_encode(['success' => false, 'error' => 'Could not execute test query on database server.']);
            exit;
        }

        $audit = ['existingCount' => 0, 'missingTables' => [], 'missingColumns' => [], 'needsMigration' => true];
        if ($dbSelected) {
            $audit = inspectSchemaAgainstCodebase($pdo);
        }

        $msg = $audit['existingCount'] > 0
            ? "Connected to '{$dbName}' ({$audit['existingCount']} existing tables detected). Choose below whether to continue & sync missing tables/columns or clear tables for a fresh install."
            : "Database connection & credentials verified for '{$dbName}'. Ready to build fresh schema.";

        echo json_encode([
            'success' => true,
            'dbName' => $dbName,
            'existingTables' => $audit['existingCount'],
            'missingTables' => $audit['missingTables'],
            'missingColumns' => $audit['missingColumns'],
            'needsMigration' => $audit['needsMigration'],
            'message' => $msg
        ]);
        exit;
    } catch (Throwable $t) {
        echo json_encode(['success' => false, 'error' => 'Database Connection Failed: ' . $t->getMessage()]);
        exit;
    }
}

// Permanent Lockdown Check unless explicitly forced or not yet installed.
// Forcing the wizard against an already-installed system requires Root.
$force = isset($_GET['force']) && $_GET['force'] === '1';
$installed = setup_is_installed();
if ($installed && $force) {
    setup_require_root_or_deny();
}
if (!$force && $installed) {
    header("Location: ./");
    exit;
}

if (empty($_SESSION['setup_csrf_token'])) {
    $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['setup_csrf_token'];

$requirements = buildSetupRequirements();
$allRequirementsPassed = true;
foreach ($requirements as $req) {
    if (!$req['pass']) {
        $allRequirementsPassed = false;
        break;
    }
}

$error = '';
$success = '';
$installSummary = null;

$dbDriver = strtolower(trim($_POST['db_driver'] ?? 'mysql'));
$dbHost = trim($_POST['db_host'] ?? '');
$dbPort = trim($_POST['db_port'] ?? '');
$dbName = trim($_POST['db_name'] ?? '');
$dbUser = trim($_POST['db_user'] ?? '');
$dbPass = (string)($_POST['db_pass'] ?? '');
$sqliteFileRaw = trim($_POST['sqlite_file'] ?? '');
$sqliteFileInput = setup_resolve_sqlite_path($sqliteFileRaw);

$rootName = trim($_POST['root_name'] ?? 'ROOT');
$rootEmail = trim($_POST['root_email'] ?? '');
$rootPass = (string)($_POST['root_pass'] ?? '');
$adminName = trim($_POST['admin_name'] ?? '');
$adminEmail = trim($_POST['admin_email'] ?? '');
$adminPass = (string)($_POST['admin_pass'] ?? '');
$orgName = trim($_POST['org_name'] ?? '');
$orgCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['org_code'] ?? '')));
$businessCategory = trim((string)($_POST['business_category'] ?? 'gym_fitness'));
$cronInterval = $_POST['cron_interval'] ?? '5';
$dbMode = strtolower(trim($_POST['db_mode'] ?? ''));
$overwriteDb = ($dbMode === 'fresh') || !empty($_POST['overwrite_db']);
$appTitle = trim((string)($_POST['app_title'] ?? ''));
$appSubtitle = trim((string)($_POST['app_subtitle'] ?? ''));
$appTimezone = trim((string)($_POST['app_timezone'] ?? ''));
$appBaseUrl = trim((string)($_POST['app_url'] ?? ''));
$postedModules = isset($_POST['enabled_modules']) && is_array($_POST['enabled_modules']) ? $_POST['enabled_modules'] : null;
$demoImport = filter_var($_POST['demo_import'] ?? false, FILTER_VALIDATE_BOOLEAN);

// Optional Branding step inputs (all skippable)
$brandingInputs = [
    'logo' => ['data' => (string)($_POST['brand_logo_data'] ?? ''), 'url' => trim((string)($_POST['brand_logo_url'] ?? ''))],
    'icon' => ['data' => (string)($_POST['brand_icon_data'] ?? ''), 'url' => trim((string)($_POST['brand_icon_url'] ?? ''))],
    'bg' => ['data' => (string)($_POST['brand_bg_data'] ?? ''), 'url' => trim((string)($_POST['brand_bg_url'] ?? ''))],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['setup_csrf_token'], $postedCsrf)) {
        $error = 'Security Token Mismatch. Please refresh the page and try again.';
    } elseif (!$allRequirementsPassed) {
        $error = 'Step 0 prerequisite or directory permission checks failed. Please fix permissions before continuing.';
    } elseif ($dbDriver === 'sqlite' && $sqliteFileInput === null) {
        $error = 'SQLite database file must be a .sqlite file inside the application root directory.';
    } elseif ($dbDriver === 'mysql' && (empty($dbHost) || empty($dbName) || empty($dbUser))) {
        $error = 'Step 1 requires DB Host, DB Name, and DB Username.';
    } elseif ($orgName === '') {
        $error = 'Organisation Name is required.';
    } elseif ($rootName === '' || $rootPass === '') {
        $error = 'ROOT / Administrator Name and Password are required (Username is locked as root). Owner Email is optional.';
    } elseif ($rootEmail !== '' && !filter_var($rootEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid ROOT Email address.';
    } elseif (strlen($rootPass) < 8) {
        $error = 'ROOT Password must be at least 8 characters long.';
    } elseif ($adminPass !== '' && strlen($adminPass) < 6) {
        $error = 'If provided, Default Admin Password must be at least 6 characters long.';
    } elseif ($adminEmail !== '' && !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid Default Admin email address.';
    } elseif ($appTitle !== '' && strlen($appTitle) > 120) {
        $error = 'Application title must be 120 characters or fewer.';
    } elseif ($appTimezone !== '' && !in_array($appTimezone, timezone_identifiers_list(), true)) {
        $error = 'Please choose a valid application timezone.';
    } elseif ($appBaseUrl !== '' && !filter_var($appBaseUrl, FILTER_VALIDATE_URL)) {
        $error = 'Please enter a valid application URL (or leave it blank to use the current host).';
    } else {
        // Validate optional branding inputs up front (before touching the database).
        require_once __DIR__ . '/includes/functions.php';
        $brandingAssets = [];
        $brandingError = '';
        $brandingAllowedImageMimes = ['image/jpeg', 'image/png', 'image/webp'];
        foreach ($brandingInputs as $bSlot => $bVal) {
            $bData = $bVal['data'];
            $bUrl = $bVal['url'];
            if ($bData !== '') {
                if (preg_match('/^https?:\/\//i', trim($bData))) {
                    $brandingError = 'Branding images must be uploaded as files, not remote URLs.';
                    break;
                }
                $bChk = validateUploadedFileData($bData, 5242880, $brandingAllowedImageMimes);
                if (empty($bChk['valid'])) {
                    $brandingError = 'Branding image (' . $bSlot . '): ' . ($bChk['error'] ?? 'Invalid image file.');
                    break;
                }
                if (!preg_match('/^data:([a-zA-Z0-9\/+.-]+);base64,(.+)$/s', $bData, $bm)) {
                    $brandingError = 'Branding image (' . $bSlot . ') has an invalid format.';
                    break;
                }
                $bExt = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][strtolower($bm[1])] ?? '';
                if ($bExt === '') {
                    $brandingError = 'Branding image (' . $bSlot . ') must be PNG, JPG or WebP.';
                    break;
                }
                $bDecoded = base64_decode($bm[2], true);
                if ($bDecoded === false || $bDecoded === '') {
                    $brandingError = 'Branding image (' . $bSlot . ') could not be decoded.';
                    break;
                }
                $brandingAssets[$bSlot] = ['type' => 'data', 'bytes' => $bDecoded, 'ext' => $bExt];
            } elseif ($bUrl !== '') {
                $bSafe = sanitizeConfigUrl($bUrl);
                if ($bSafe === '') {
                    $brandingError = 'Branding URL (' . $bSlot . ') is not a valid URL or app path.';
                    break;
                }
                $brandingAssets[$bSlot] = ['type' => 'url', 'url' => $bSafe];
            }
        }
        if ($brandingError !== '') {
            $error = $brandingError;
        } else {
        try {
            $dbPortValue = preg_replace('/[^0-9]/', '', $dbPort) ?: '3306';
            $pdo = null;

            if ($dbDriver === 'sqlite') {
                $pdo = new PDO('sqlite:' . $sqliteFileInput, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                ]);
                $pdo->exec('PRAGMA journal_mode = WAL;');
                $pdo->exec('PRAGMA foreign_keys = ON;');
                $dbHost = 'localhost';
                $dbName = basename($sqliteFileInput);
            } else {
                $dsnWithDb = "mysql:host={$dbHost};port={$dbPortValue};dbname={$dbName};charset=utf8mb4";
                $dsnNoDb = "mysql:host={$dbHost};port={$dbPortValue};charset=utf8mb4";
                $options = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
                ];

                try {
                    $pdo = new PDO($dsnWithDb, $dbUser, $dbPass, $options);
                } catch (PDOException $ex) {
                    try {
                        $pdo = new PDO($dsnNoDb, $dbUser, $dbPass, $options);
                        $safeDbName = str_replace('`', '', $dbName);
                        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
                        $pdo->exec("USE `{$safeDbName}`;");
                    } catch (PDOException $ex2) {
                        throw new Exception("Could not connect to MySQL database: " . $ex2->getMessage());
                    }
                }
            }

            $test = $pdo->query("SELECT 1");
            if (!$test || $test->fetchColumn() != 1) {
                throw new Exception("Database connection verified, but test query failed.");
            }

            require_once __DIR__ . '/includes/provisioning.php';
            require_once __DIR__ . '/includes/migrations.php';
            require_once __DIR__ . '/includes/functions.php';

            // Clear older DB tables if fresh mode selected
            if ($overwriteDb) {
                if ($dbDriver === 'sqlite') {
                    $pdo->exec('PRAGMA foreign_keys = OFF;');
                    $existingTbls = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($existingTbls as $tName) {
                        $pdo->exec("DROP TABLE IF EXISTS `" . str_replace('`', '', $tName) . "`");
                    }
                    $pdo->exec('PRAGMA foreign_keys = ON;');
                } else {
                    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
                    $existingTbls = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                    foreach ($existingTbls as $tName) {
                        $pdo->exec("DROP TABLE IF EXISTS `" . str_replace('`', '', $tName) . "`");
                    }
                    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
                }
            }

            // Create/verify all required codebase tables & columns
            $preAudit = inspectSchemaAgainstCodebase($pdo);
            if ($dbDriver !== 'sqlite') {
                $schemaFile = __DIR__ . '/schema.sql';
                if (file_exists($schemaFile)) {
                    $schemaSql = preg_replace('/--.*$/m', '', file_get_contents($schemaFile) ?: '');
                    $statements = array_filter(array_map('trim', explode(';', $schemaSql)));
                    foreach ($statements as $stmtSql) {
                        if (!empty($stmtSql)) {
                            $pdo->exec($stmtSql);
                        }
                    }
                }
            }
            runDatabaseMigrations($pdo);
            $postAudit = inspectSchemaAgainstCodebase($pdo);

            // Persist optional first-run branding (logo, icon-only logo, login background)
            $brandingApplied = [];
            if (!empty($brandingAssets)) {
                $brandRelDir = 'uploads/branding';
                $brandAbsDir = __DIR__ . '/' . $brandRelDir;
                if (!is_dir($brandAbsDir) && !@mkdir($brandAbsDir, 0755, true) && !is_dir($brandAbsDir)) {
                    throw new Exception('Unable to create uploads/branding directory. Check /uploads permissions.');
                }
                $brandWrites = [];
                foreach ($brandingAssets as $bSlot => $bAsset) {
                    if ($bAsset['type'] === 'data') {
                        $bFile = sprintf('%s-%s-%s.%s', $bSlot, date('Ymd'), bin2hex(random_bytes(8)), $bAsset['ext']);
                        $bAbsFile = $brandAbsDir . '/' . $bFile;
                        if (@file_put_contents($bAbsFile, $bAsset['bytes']) === false) {
                            throw new Exception('Failed to save uploaded branding image (' . $bSlot . ').');
                        }
                        @chmod($bAbsFile, 0644);
                        $bPublic = $brandRelDir . '/' . $bFile;
                        if (sanitizeConfigUrl($bPublic) === '') {
                            @unlink($bAbsFile);
                            throw new Exception('Uploaded branding image path was rejected by validation.');
                        }
                    } else {
                        $bPublic = $bAsset['url'];
                    }
                    if ($bSlot === 'logo') {
                        $brandWrites['logoUrl'] = $bPublic;
                    } elseif ($bSlot === 'icon') {
                        $brandWrites['appIcon'] = $bPublic;
                        $brandWrites['faviconUrl'] = $bPublic;
                    } elseif ($bSlot === 'bg') {
                        $brandWrites['loginBackgroundUrl'] = $bPublic;
                    }
                }
                if (!empty($brandWrites)) {
                    $brandDriver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $brandSql = $brandDriver === 'mysql'
                        ? "REPLACE INTO config (`key`, `value`) VALUES (?, ?)"
                        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                    $brandStmt = $pdo->prepare($brandSql);
                    foreach ($brandWrites as $bk => $bv) {
                        $brandStmt->execute([$bk, $bv]);
                        $brandingApplied[] = $bk;
                    }
                    // Keep institution fallback columns in sync for the default institution
                    try {
                        $instCols = ['logoUrl', 'appIcon', 'faviconUrl', 'loginBackgroundUrl'];
                        foreach (['logoUrl' => $brandWrites['logoUrl'] ?? null, 'appIcon' => $brandWrites['appIcon'] ?? null, 'faviconUrl' => $brandWrites['faviconUrl'] ?? null, 'loginBackgroundUrl' => $brandWrites['loginBackgroundUrl'] ?? null] as $ic => $iv) {
                            if ($iv !== null) {
                                $pdo->prepare("UPDATE institutions SET {$ic} = ? WHERE id = 'inst_default'")->execute([$iv]);
                            }
                        }
                    } catch (Throwable $ignored) {}
                }
            }

            // Auto-provision admin password cleanly if left optional/blank during install
            $effectiveAdminPass = $adminPass !== '' ? $adminPass : generateStrongInitialSecret(14);

            // Customer installs never receive localhost default passwords.
            ensureReservedAccounts($pdo, [
                'rootPassword' => $rootPass,
                'rootName' => $rootName ?: 'ROOT',
                'rootEmail' => $rootEmail,
                'adminPassword' => $effectiveAdminPass,
                'adminName' => $adminName ?: 'OxyFit Administrator',
                'adminEmail' => $adminEmail,
                'forceReset' => true,
                'requireChange' => true,
                'requireRootChange' => false,
                'customerInstall' => true,
            ]);

            // Apply organisation identity + business category (modules, terminology, fees)
            require_once __DIR__ . '/includes/business_categories.php';
            $businessCategory = normalizeBusinessCategoryId($businessCategory);
            $catDef = getBusinessCategoryDefinition($businessCategory);
            try {
                if ($orgName !== '') {
                    $pdo->prepare("UPDATE institutions SET name = ?, appTitle = COALESCE(NULLIF(appTitle, ''), ?), updatedAt = ? WHERE id = 'inst_default'")
                        ->execute([$orgName, $orgName, date('c')]);
                    $cfgUpsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                        ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                    $pdo->prepare($cfgUpsert)->execute(['appTitle', $orgName]);
                }
                if ($orgCode !== '') {
                    $pdo->prepare("UPDATE institutions SET code = ? WHERE id = 'inst_default'")->execute([$orgCode]);
                }
                // Application configuration step: title, subtitle, timezone and optional base URL.
                $cfgUpsertApp = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                    : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                $appCfgStmt = $pdo->prepare($cfgUpsertApp);
                if ($appTitle !== '') {
                    $pdo->prepare("UPDATE institutions SET appTitle = ?, updatedAt = ? WHERE id = 'inst_default'")->execute([$appTitle, date('c')]);
                    $appCfgStmt->execute(['appTitle', $appTitle]);
                }
                if ($appSubtitle !== '') {
                    $pdo->prepare("UPDATE institutions SET appSubtitle = ? WHERE id = 'inst_default'")->execute([$appSubtitle]);
                    $appCfgStmt->execute(['appSubtitle', $appSubtitle]);
                }
                if ($appTimezone !== '' && in_array($appTimezone, timezone_identifiers_list(), true)) {
                    $pdo->prepare("UPDATE institutions SET timezone = ? WHERE id = 'inst_default'")->execute([$appTimezone]);
                }
                if ($appBaseUrl !== '') {
                    $appCfgStmt->execute(['appBaseUrl', rtrim($appBaseUrl, '/')]);
                }
                // Member / invoice / staff IDs should carry the customer's prefix, not the vendor's.
                $currentIdCfg = getEcosystemIdConfig($pdo);
                $prefixIsVendorDefault = strtoupper((string)($currentIdCfg['orgPrefix'] ?? '')) === strtoupper((string)(getDefaultEcosystemIdConfig()['orgPrefix'] ?? ''));
                $noMembersYet = (int)$pdo->query("SELECT COUNT(*) FROM students")->fetchColumn() === 0;
                if ($prefixIsVendorDefault && $noMembersYet && ($orgCode !== '' || $orgName !== '')) {
                    $prefixSource = $orgCode;
                    if ($prefixSource === '') {
                        $words = preg_split('/[^A-Za-z0-9]+/', $orgName, -1, PREG_SPLIT_NO_EMPTY);
                        $prefixSource = count($words) > 1 ? implode('', array_map(fn($w) => $w[0], $words)) : ($words[0] ?? '');
                    }
                    $prefix = substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefixSource)), 0, 6);
                    if (strlen($prefix) >= 2) {
                        saveEcosystemIdConfig($pdo, ['orgPrefix' => $prefix]);
                    }
                }
                // Module Selection step overrides the category defaults for admissions/exams.
                $selectedModules = getDefaultModulesForCategory($businessCategory);
                if ($postedModules !== null) {
                    $cleanSel = [];
                    foreach ($postedModules as $mSel) {
                        $mSel = strtolower(trim((string)$mSel));
                        if (in_array($mSel, ['admissions', 'exams'], true)) $cleanSel[] = $mSel;
                    }
                    $selectedModules = array_values(array_diff($defaultMods = getDefaultModulesForCategory($businessCategory), ['admissions', 'exams']));
                    if (in_array('admissions', $cleanSel, true)) $selectedModules[] = 'admissions';
                    if (in_array('exams', $cleanSel, true)) $selectedModules[] = 'exams';
                }
                $selectedModules = array_values(array_unique($selectedModules));
                applyBusinessCategoryToInstitution($pdo, 'inst_default', $businessCategory, ['modules' => $selectedModules]);
                $admissionsOn = in_array('admissions', $selectedModules, true);
                $examsOn = in_array('exams', $selectedModules, true);
                $pdo->prepare("UPDATE institutions SET enabledModulesJson = ?, beltExamEnabled = ?, updatedAt = ? WHERE id = 'inst_default'")
                    ->execute([json_encode($selectedModules, JSON_UNESCAPED_UNICODE), $examsOn ? 1 : 0, date('c')]);
                $cfgUpsertMod = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                    : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                $modCfgStmt = $pdo->prepare($cfgUpsertMod);
                $modCfgStmt->execute(['enabledModules', json_encode($selectedModules, JSON_UNESCAPED_UNICODE)]);
                $modCfgStmt->execute(['newAdmissionEnabled', $admissionsOn ? 'true' : 'false']);
                $modCfgStmt->execute(['new_admission_active', $admissionsOn ? '1' : '0']);
                $modCfgStmt->execute(['beltExamEnabled', $examsOn ? 'true' : 'false']);
                $modCfgStmt->execute(['belt_exam_active', $examsOn ? '1' : '0']);
            } catch (Throwable $catEx) {
                error_log('[Setup Category] ' . $catEx->getMessage());
            }

            // Post-install credential verification: prove the form-provided passwords actually work now
            $credChecks = [];
            foreach ([
                ['root', 'root', $rootPass],
                ['admin', 'admin', $effectiveAdminPass]
            ] as $chk) {
                $chkStmt = $pdo->prepare("SELECT password, status FROM users WHERE LOWER(username) = ? LIMIT 1");
                $chkStmt->execute([$chk[1]]);
                $chkRow = $chkStmt->fetch(PDO::FETCH_ASSOC);
                $credChecks[$chk[1]] = [
                    'found' => (bool)$chkRow,
                    'status' => $chkRow['status'] ?? '',
                    'passwordMatches' => !empty($chkRow) && password_verify($chk[2], $chkRow['password'] ?? ''),
                    'active' => in_array($chkRow['status'] ?? '', ['active', ''], true)
                ];
            }
            foreach ($credChecks as $credName => $credRes) {
                if (!$credRes['found'] || !$credRes['passwordMatches'] || !$credRes['active']) {
                    throw new Exception("Verification failed for reserved '{$credName}' account after install — credentials were not written correctly. Re-run this step or contact support before launching.");
                }
            }

            // Ensure directories exist cleanly
            foreach ([__DIR__ . '/config', __DIR__ . '/uploads', __DIR__ . '/backups'] as $ensureDir) {
                if (!is_dir($ensureDir)) {
                    @mkdir($ensureDir, 0755, true);
                }
            }

            $sqliteExport = ($sqliteFileInput === __DIR__ . '/oxyfit_manager.sqlite')
                ? "__DIR__ . '/../oxyfit_manager.sqlite'"
                : var_export($sqliteFileInput, true);
            $configContent = "<?php\n" .
                "// OxyFit - Production Database Configuration\n\n" .
                "define('DB_DRIVER', getenv('DB_DRIVER') ?: " . var_export($dbDriver, true) . ");\n" .
                "define('DB_HOST', getenv('DB_HOST') ?: " . var_export($dbHost ?: '127.0.0.1', true) . ");\n" .
                "define('DB_PORT', getenv('DB_PORT') ?: " . var_export($dbPortValue, true) . ");\n" .
                "define('DB_NAME', getenv('DB_NAME') ?: " . var_export($dbName ?: 'oxyfit_manager', true) . ");\n" .
                "define('DB_USER', getenv('DB_USER') ?: " . var_export($dbUser ?: 'root', true) . ");\n" .
                "define('DB_PASS', getenv('DB_PASS') ?: " . var_export($dbPass, true) . ");\n" .
                "define('DB_CHARSET', 'utf8mb4');\n\n" .
                "define('SQLITE_FILE', getenv('SQLITE_FILE') ?: {$sqliteExport});\n" .
                "define('JSON_DB_FILE', getenv('JSON_DB_FILE') ?: (__DIR__ . '/../db.json'));\n";

            if (@file_put_contents($configFile, $configContent) === false) {
                throw new Exception("Database initialized, but unable to write config/database.php. Check /config directory permissions.");
            }
            if (@file_put_contents($lockFile, "INSTALLED_ON=" . date('c')) === false) {
                throw new Exception("Database initialized, but unable to write config/installed.lock. Check /config directory permissions before launching.");
            }

            $scheme = function_exists('oxyfit_is_https') && oxyfit_is_https() ? 'https' : 'http';
            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $siteBase = function_exists('oxyfit_site_url') ? rtrim((string)oxyfit_site_url(), '/') : "{$scheme}://{$host}";
            if ($appBaseUrl !== '' && filter_var($appBaseUrl, FILTER_VALIDATE_URL)) {
                $siteBase = rtrim($appBaseUrl, '/');
            }
            $cronCliPath = realpath(__DIR__ . '/api/cron.php') ?: (__DIR__ . '/api/cron.php');

            $installSummary = [
                'installedAt' => date('c'),
                'appUrl' => $siteBase,
                'database' => [
                    'driver' => $dbDriver,
                    'host' => $dbHost,
                    'port' => $dbPortValue,
                    'name' => $dbName,
                    'username' => $dbDriver === 'sqlite' ? 'sqlite_local' : $dbUser,
                    'password' => $dbDriver === 'sqlite' ? '' : $dbPass,
                    'sqliteFile' => $dbDriver === 'sqlite' ? $sqliteFileInput : '',
                    'mode' => $overwriteDb ? 'Fresh Install (Older tables cleared)' : 'Synced / Verified Existing DB',
                    'tablesVerified' => $postAudit['existingCount'],
                    'repairedTables' => $preAudit['missingTables'],
                    'repairedColumns' => $preAudit['missingColumns']
                ],
                'rootAccount' => [
                    'username' => 'root',
                    'name' => $rootName,
                    'email' => $rootEmail,
                    'password' => $rootPass
                ],
                'defaultAdminAccount' => [
                    'username' => 'admin',
                    'name' => $adminName ?: 'OxyFit Administrator',
                    'email' => $adminEmail ?: 'admin@oxyfit.app',
                    'password' => $effectiveAdminPass
                ],
                'credentialsVerified' => true,
                'brandingApplied' => $brandingApplied
            ];

            // Generate a persistent cron secret for URL-based cron runners (shared hosting / cPanel).
            // Stored encrypted at rest (same envelope as SMTP/OAuth/payment secrets).
            $cronSecret = '';
            try {
                require_once __DIR__ . '/includes/functions.php';
                $cronSecret = function_exists('oxyfitGetCronSecret') ? oxyfitGetCronSecret($pdo) : '';
                if ($cronSecret === '') {
                    $cronSecret = bin2hex(random_bytes(24));
                    if (function_exists('oxyfitStoreCronSecret')) {
                        oxyfitStoreCronSecret($pdo, $cronSecret);
                    } else {
                        $cronStmt = $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES ('cron_secret', ?)");
                        $cronStmt->execute([$cronSecret]);
                    }
                } elseif (function_exists('oxyfitStoreCronSecret') && function_exists('isEncryptedSecret')) {
                    // Upgrade legacy plaintext cron secrets on successful install completion.
                    $rawRow = (string)$pdo->query("SELECT `value` FROM config WHERE `key` = 'cron_secret' LIMIT 1")->fetchColumn();
                    if ($rawRow !== '' && !isEncryptedSecret($rawRow)) {
                        oxyfitStoreCronSecret($pdo, $cronSecret);
                    }
                }
            } catch (Throwable $t) {
                $cronSecret = '';
            }
            $intervalMins = preg_replace('/[^0-9]/', '', (string)$cronInterval) ?: '5';
            $installSummary['cron'] = [
                'intervalMinutes' => $intervalMins,
                'schedule' => '*/' . $intervalMins . ' * * * *',
                'phpBinary' => PHP_BINARY ?: 'php',
                'scriptPath' => $cronCliPath,
                'command' => escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg($cronCliPath),
                'url' => $siteBase . '/api/cron.php',
                'secret' => $cronSecret
            ];

            // Optional demo dataset import (clearly marked, removable later).
            $demoSummary = ['imported' => false, 'requested' => $demoImport, 'message' => 'Skipped during setup.', 'total' => 0];
            if ($demoImport) {
                try {
                    require_once __DIR__ . '/includes/demo_data.php';
                    $demoRes = oxyfitDemoImport($pdo, 'inst_default', 'setup', 'setup', false, 'import');
                    $demoSummary = [
                        'imported' => !empty($demoRes['success']),
                        'requested' => true,
                        'message' => $demoRes['message'] ?? ($demoRes['error'] ?? 'Demo import completed.'),
                        'total' => (int)($demoRes['total'] ?? 0)
                    ];
                } catch (Throwable $demoEx) {
                    $demoSummary = ['imported' => false, 'requested' => true, 'message' => 'Demo import failed: ' . $demoEx->getMessage(), 'total' => 0];
                }
            }
            $installSummary['demoData'] = $demoSummary;
            $installSummary['modules'] = [
                'admissions' => $admissionsOn,
                'exams' => $examsOn
            ];
            $installSummary['application'] = [
                'title' => $appTitle !== '' ? $appTitle : ($orgName !== '' ? $orgName : 'OxyFit'),
                'subtitle' => $appSubtitle,
                'timezone' => $appTimezone !== '' ? $appTimezone : date_default_timezone_get(),
                'url' => $appBaseUrl !== '' ? rtrim($appBaseUrl, '/') : $siteBase
            ];

            // Deliver full credentials only through a one-time, session-backed download.
            // The rendered page never embeds passwords or secrets in HTML/JS.
            session_regenerate_id(true);
            $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
            $csrfToken = $_SESSION['setup_csrf_token'];
            $_SESSION['setup_backup_payload'] = $installSummary;
            $_SESSION['setup_backup_expires'] = time() + 900;

            $displaySummary = $installSummary;
            $displaySummary['database']['password'] = $installSummary['database']['password'] !== '' ? '••••••••' : '';
            $displaySummary['rootAccount']['password'] = '••••••••';
            $displaySummary['defaultAdminAccount']['password'] = '••••••••';
            $displaySummary['cron']['secret'] = $installSummary['cron']['secret'] !== '' ? '••••••••' : '';
            $installSummary = $displaySummary;

            $success = "Installation Completed! Database verified ({$postAudit['existingCount']} tables ready), ROOT account initialized, and both reserved logins (root + admin) were verified against the passwords you provided." . ($demoImport ? ' ' . $demoSummary['message'] : '');
        } catch (Throwable $t) {
            $error = "Installation Error: " . $t->getMessage();
        }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-50">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Installation Wizard • OxyFit</title>
  <link rel="icon" type="image/png" href="assets/oxyfit-icon.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet" />
  <script src="https://cdn.tailwindcss.com"></script>
  <link rel="stylesheet" href="styles.css" />
</head>
<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col justify-between p-3 sm:p-4 md:p-8 overflow-x-hidden">

  <?php
  // Full catalogue of valid timezones for the Application Configuration step.
  require_once __DIR__ . '/includes/business_categories.php';
  $setupCats = getBusinessCategoryCatalog();
  $selectedCat = normalizeBusinessCategoryId($businessCategory ?: 'gym_fitness');
  $wizardDefaultModules = getDefaultModulesForCategory($selectedCat);
  $wizardAdmissions = in_array('admissions', $wizardDefaultModules, true);
  $wizardExams = in_array('exams', $wizardDefaultModules, true);
  if ($postedModules !== null) {
      $postedClean = array_map(fn($m) => strtolower(trim((string)$m)), $postedModules);
      $wizardAdmissions = in_array('admissions', $postedClean, true);
      $wizardExams = in_array('exams', $postedClean, true);
  }
  $selectedTz = ($appTimezone !== '' && in_array($appTimezone, timezone_identifiers_list(), true))
      ? $appTimezone
      : 'Asia/Kolkata';
  $wizardSteps = [
      0 => ['Welcome', 'Start here', 'waving_hand'],
      1 => ['Environment Check', 'PHP & permissions', 'fact_check'],
      2 => ['Database', 'Connection & test', 'database'],
      3 => ['Application', 'Branding & locale', 'palette'],
      4 => ['Organisation', 'Tenant identity', 'apartment'],
      5 => ['Administrator', 'Platform owner login', 'admin_panel_settings'],
      6 => ['Modules', 'Enable optional modules', 'toggle_on'],
      7 => ['Demo Data', 'Optional import', 'dataset'],
      8 => ['Review & Apply', 'Confirm & install', 'rocket_launch'],
      9 => ['Installation Complete', 'Download & launch', 'check_circle']
  ];
  $initialStep = 0;
  if ($error !== '') {
      if (preg_match('/database|sqlite|mysql|connection|schema|table/i', $error)) $initialStep = 2;
      elseif (preg_match('/timezone|application url|title|branding|image/i', $error)) $initialStep = 3;
      elseif (preg_match('/organisation|business category/i', $error)) $initialStep = 4;
      elseif (preg_match('/root|admin|password|email/i', $error)) $initialStep = 5;
      elseif (preg_match('/security token|prerequisite|permission/i', $error)) $initialStep = 1;
  }
  ?>

  <header class="max-w-5xl mx-auto w-full flex items-center justify-between py-4 border-b border-slate-200 mb-6">
    <div class="flex items-center gap-3">
      <div class="w-11 h-11 rounded-[12px] bg-white p-1.5 shadow-sm border border-slate-200 flex items-center justify-center">
        <img src="assets/oxyfit-logo.png" alt="OxyFit Logo" class="max-w-full max-h-full object-contain" />
      </div>
      <div>
        <h1 class="font-bold text-lg text-slate-900 tracking-tight flex items-center gap-2">
          <span>OxyFit</span>
          <span class="text-[10px] font-semibold px-2 py-0.5 rounded-[12px] bg-red-50 text-red-600 border border-red-200">Installation Wizard</span>
        </h1>
        <p class="text-xs text-slate-500">10-step guided setup for hosting, database, tenancy and administrator security</p>
      </div>
    </div>
    <div class="hidden sm:flex items-center gap-2 text-xs font-medium text-slate-600 bg-white px-3 py-1.5 rounded-[12px] border border-slate-200 shadow-sm">
      <span class="material-symbols-outlined text-emerald-600 text-sm">verified_user</span>
      <span>Secure First-Run Installer</span>
    </div>
  </header>

  <main class="max-w-5xl mx-auto w-full bg-white rounded-[12px] border border-slate-200 shadow-lg overflow-hidden my-auto">

    <?php if ($success && $installSummary): ?>
      <div class="bg-emerald-50/70 border-b border-emerald-200 p-4 sm:p-5">
        <div class="flex items-center justify-between gap-3 text-xs">
          <div class="flex items-center gap-2 font-bold text-emerald-900">
            <span class="material-symbols-outlined text-emerald-600">task_alt</span>
            <span>Step 10 of 10 — Installation Complete</span>
          </div>
          <span class="font-semibold text-emerald-700">100%</span>
        </div>
        <div class="mt-2 h-2 rounded-full bg-emerald-100 overflow-hidden"><div class="h-full w-full bg-emerald-600 rounded-full"></div></div>
      </div>
    <?php else: ?>
      <div class="bg-slate-100/80 border-b border-slate-200 p-3 sm:p-4">
        <div class="grid grid-cols-2 sm:grid-cols-5 gap-1.5 relative">
          <?php foreach ($wizardSteps as $si => $st): ?>
            <button type="button" id="step-tab-<?= $si ?>" class="step-tab relative z-10 flex flex-col items-center text-center cursor-pointer rounded-[12px] px-1.5 py-2 transition hover:bg-white/70" onclick="goToStep(<?= $si ?>)">
              <div id="step-badge-<?= $si ?>" class="w-8 h-8 rounded-[12px] bg-slate-200 text-slate-600 font-bold text-[11px] flex items-center justify-center"><?= $si + 1 ?></div>
              <span id="step-title-<?= $si ?>" class="text-[10px] sm:text-[11px] font-medium text-slate-500 mt-1 leading-tight"><?= htmlspecialchars($st[0]) ?></span>
              <span class="text-[9px] text-slate-400 hidden md:block leading-tight"><?= htmlspecialchars($st[1]) ?></span>
            </button>
          <?php endforeach; ?>
        </div>
        <div class="mt-3 flex items-center justify-between gap-3">
          <span id="wizard-progress-label" class="text-[11px] font-semibold text-slate-600">Step 1 of 10 — Welcome</span>
          <span id="wizard-draft-note" class="text-[10px] text-slate-400">Draft progress is kept in this browser session (passwords are never stored).</span>
        </div>
        <div class="mt-2 h-1.5 rounded-full bg-slate-200 overflow-hidden"><div id="wizard-progress-bar" class="h-full bg-red-600 rounded-full transition-all" style="width: 10%"></div></div>
      </div>
    <?php endif; ?>

    <div class="p-4 sm:p-6 md:p-8">

      <?php if ($error): ?>
        <div class="p-4 rounded-[12px] bg-red-50 border border-red-200 text-red-700 text-xs font-semibold flex items-start gap-3 mb-6">
          <span class="material-symbols-outlined text-red-600 text-lg">error</span>
          <div>
            <div class="font-bold">Installation could not complete</div>
            <div class="font-medium mt-0.5"><?= htmlspecialchars($error) ?></div>
            <div class="font-medium mt-1 text-red-600">Your non-secret entries are preserved. Review the highlighted step, re-enter any required passwords, and submit again.</div>
          </div>
        </div>
      <?php endif; ?>

      <?php if ($success && $installSummary): ?>
        <div class="p-6 rounded-[12px] bg-emerald-50 border border-emerald-200 text-emerald-950 space-y-5">
          <div class="text-center space-y-2">
            <div class="w-14 h-14 rounded-[12px] bg-emerald-600 text-white mx-auto flex items-center justify-center shadow">
              <span class="material-symbols-outlined text-2xl">check_circle</span>
            </div>
            <h2 class="text-xl font-bold text-emerald-900">Installation Complete</h2>
            <p class="text-xs text-emerald-800 font-medium"><?= htmlspecialchars($success) ?></p>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs bg-white p-4 rounded-[12px] border border-emerald-200">
            <div class="space-y-1.5">
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px] border-b border-slate-100 pb-1">Platform Owner Credentials</div>
              <div>Username (Fixed): <strong class="font-mono text-red-600">root</strong></div>
              <div>Password: <strong class="font-mono text-red-600"><?= htmlspecialchars($installSummary['rootAccount']['password']) ?></strong> <?php if (!empty($installSummary['credentialsVerified'])): ?><span class="text-emerald-700 font-bold inline-flex items-center gap-1 ml-1"><span class="material-symbols-outlined text-sm">verified</span>Verified</span><?php endif; ?></div>
              <div>Name: <strong><?= htmlspecialchars($installSummary['rootAccount']['name']) ?></strong></div>
              <div>Email: <strong class="font-mono"><?= $installSummary['rootAccount']['email'] !== '' ? htmlspecialchars($installSummary['rootAccount']['email']) : '<span class="text-slate-400">(none provided)</span>' ?></strong></div>
              <div class="pt-1 mt-2 border-t border-slate-100">Default Admin Login: <strong class="font-mono">admin</strong></div>
              <div>Admin Password (One-Time): <strong class="font-mono text-amber-600"><?= htmlspecialchars($installSummary['defaultAdminAccount']['password']) ?></strong> <?php if (!empty($installSummary['credentialsVerified'])): ?><span class="text-emerald-700 font-bold inline-flex items-center gap-1 ml-1"><span class="material-symbols-outlined text-sm">verified</span>Verified</span><?php endif; ?></div>
              <div class="text-[11px] text-slate-500 pt-1">Passwords are masked here for safety. Use <strong>Download Backup</strong> below to save the full credentials; the download link is one-time and expires in 15 minutes.</div>
            </div>
            <div class="space-y-1.5">
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px] border-b border-slate-100 pb-1">Installation Summary</div>
              <div>Application: <strong><?= htmlspecialchars($installSummary['application']['title'] ?? 'OxyFit') ?></strong></div>
              <div>Organisation: <strong><?= htmlspecialchars($orgName !== '' ? $orgName : 'Default Organisation') ?></strong></div>
              <div>Modules: <strong><?= !empty($installSummary['modules']['admissions']) ? 'Admissions' : '' ?><?= !empty($installSummary['modules']['admissions']) && !empty($installSummary['modules']['exams']) ? ' • ' : '' ?><?= !empty($installSummary['modules']['exams']) ? 'Belt Exams' : '' ?><?= empty($installSummary['modules']['admissions']) && empty($installSummary['modules']['exams']) ? 'Core only' : '' ?></strong></div>
              <div>Database: <strong class="uppercase"><?= htmlspecialchars($installSummary['database']['driver']) ?></strong> — <strong class="font-mono"><?= htmlspecialchars($installSummary['database']['host']) ?> / <?= htmlspecialchars($installSummary['database']['name']) ?></strong></div>
              <div>Tables Verified: <strong><?= (int)$installSummary['database']['tablesVerified'] ?></strong> · Mode: <strong><?= htmlspecialchars($installSummary['database']['mode']) ?></strong></div>
              <div>Demo dataset: <strong><?= !empty($installSummary['demoData']['imported']) ? 'Imported (' . (int)$installSummary['demoData']['total'] . ' records)' : (!empty($installSummary['demoData']['requested']) ? htmlspecialchars($installSummary['demoData']['message']) : 'Skipped (optional)') ?></strong></div>
              <div class="text-[11px] text-slate-500 pt-1">Database username and password are included in the credentials backup file only.</div>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-emerald-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <div class="text-xs font-bold text-slate-900">Download Credentials &amp; DB Backup File</div>
              <div class="text-[11px] text-slate-500">Save your platform owner login, Default Admin login, and Database connection credentials locally before launching. Nothing plaintext is stored on the server.</div>
            </div>
            <div class="flex items-center gap-2 shrink-0 flex-wrap">
              <button type="button" onclick="downloadInstallBackup('txt')" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">download</span>
                <span>Download .TXT Backup</span>
              </button>
              <button type="button" onclick="downloadInstallBackup('json')" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 font-semibold text-xs rounded-[12px] border border-slate-300 inline-flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">data_object</span>
                <span>Download .JSON</span>
              </button>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-slate-200 text-left space-y-3 text-xs">
            <div>
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px]">Optional Hosting Cron Sync (Every <?= htmlspecialchars($installSummary['cron']['intervalMinutes'] ?? $cronInterval) ?> Mins)</div>
              <p class="text-[11px] text-slate-500 mt-1">Pick the method your hosting panel supports. Never paste the schedule (<span class="font-mono">*/N * * * *</span>) into the Command field — cPanel/Webmin have separate schedule fields. When a field is split, copy each box separately. Hourly demo restoration runs on the same cron once enabled.</p>
            </div>
            <div class="space-y-2">
              <div>
                <div class="font-semibold text-slate-700 text-[11px]">Option A — PHP CLI (cPanel "Add Cron Job" / system crontab)</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-1">
                  <div>
                    <div class="text-[10px] text-slate-500 mb-0.5">Schedule field(s)</div>
                    <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['schedule'] ?? '') ?>" onclick="this.select()" />
                  </div>
                  <div>
                    <div class="text-[10px] text-slate-500 mb-0.5">Command field (no redirection needed)</div>
                    <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['command'] ?? '') ?>" onclick="this.select()" />
                  </div>
                </div>
              </div>
              <div>
                <div class="font-semibold text-slate-700 text-[11px]">Option B — URL Cron (shared hosting, no CLI required)</div>
                <div class="text-[10px] text-slate-500 mb-0.5 mt-1">Cron target URL</div>
                <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['url'] ?? '') ?>" onclick="this.select()" />
                <div class="text-[10px] text-slate-500 mt-1">Send header <span class="font-mono">X-Cron-Secret: <?= htmlspecialchars($installSummary['cron']['secret'] ?? '') ?></span> with the request. Copy the exact secret value from your downloaded backup file — the secret is stored encrypted in the database and is never placed in the URL.</div>
              </div>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-slate-200 text-[11px] text-slate-600">
            <strong class="text-slate-800">Post-install security:</strong> the installer is locked and redirects away from this page. Sign in with your administrator account, change any temporary password if prompted, review <strong>System → Demo Data Management</strong> if you imported demo data, and keep the credentials backup in a safe place.
          </div>

          <div class="text-center pt-1">
            <a href="./" class="inline-flex items-center gap-2 px-7 py-3 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-[12px] shadow transition">
              <span>Launch OxyFit</span>
              <span class="material-symbols-outlined text-sm">arrow_forward</span>
            </a>
          </div>
        </div>
        <script>
          try { sessionStorage.removeItem('oxyfit_setup_draft_v2'); } catch (_) {}
          async function downloadInstallBackup(ext) {
            const format = ext === 'json' ? 'json' : 'txt';
            try {
              const body = new URLSearchParams();
              body.set('csrf_token', __OxyFit_SETUP_CSRF);
              body.set('format', format);
              const res = await fetch('setup?action=download_backup', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
              });
              if (!res.ok) {
                let message = 'Credentials backup is no longer available.';
                try {
                  const data = await res.json();
                  if (data && data.error) message = data.error;
                } catch (_) {}
                alert(message);
                return;
              }
              const blob = await res.blob();
              const url = URL.createObjectURL(blob);
              const a = document.createElement('a');
              a.href = url;
              a.download = 'oxyfit-manager-credentials-backup.' + format;
              document.body.appendChild(a);
              a.click();
              a.remove();
              setTimeout(() => URL.revokeObjectURL(url), 1000);
            } catch (err) {
              alert('Could not download the credentials backup. Please try again.');
            }
          }
        </script>
      <?php else: ?>

        <form method="POST" id="wizard-form" autocomplete="off" class="space-y-6" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />

          <!-- STEP 1: WELCOME -->
          <div id="step-content-0" class="step-content space-y-4">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">waving_hand</span>
                <span>Step 1 of 10: Welcome to OxyFit</span>
              </h2>
              <p class="text-xs text-slate-500">This wizard configures the environment, database, application, organisation, administrator account, modules and optional demo data in 10 guided steps.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">security</span>
                <div class="font-bold text-slate-900 mt-1.5">No universal passwords</div>
                <p class="text-slate-500 mt-1 text-[11px]">You create the administrator credentials. The installer verifies them against the database before finishing.</p>
              </div>
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">save</span>
                <div class="font-bold text-slate-900 mt-1.5">Progress safety</div>
                <p class="text-slate-500 mt-1 text-[11px]">Non-secret entries are kept in your browser session if you refresh. Passwords are never stored in the browser.</p>
              </div>
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">lock</span>
                <div class="font-bold text-slate-900 mt-1.5">Safe lockdown</div>
                <p class="text-slate-500 mt-1 text-[11px]">After installation the wizard writes a lock file and cannot be reopened without an authenticated platform administrator.</p>
              </div>
            </div>
            <div class="p-3.5 rounded-[12px] bg-blue-50 border border-blue-200 text-[11px] text-blue-900 font-medium">
              Have your database details ready if you plan to use MySQL. SQLite works out of the box on local hosting. Demo data is optional and can be skipped.
            </div>
          </div>

          <!-- STEP 2: ENVIRONMENT CHECK -->
          <div id="step-content-1" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-red-600 text-xl">fact_check</span>
                  <span>Step 2 of 10: Environment Check</span>
                </h2>
                <p class="text-xs text-slate-500">Verify PHP extensions and writable directories before configuring database access.</p>
              </div>
              <button type="button" onclick="attemptFixPermissions()" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5 shrink-0">
                <span class="material-symbols-outlined text-sm">build</span>
                <span>Create &amp; Fix Permissions</span>
              </button>
            </div>
            <div id="requirements-list" class="space-y-2">
              <?php foreach ($requirements as $req): ?>
                <div class="flex items-center justify-between p-3 rounded-[12px] border <?= $req['pass'] ? 'bg-emerald-50/50 border-emerald-200' : 'bg-red-50/60 border-red-200' ?>">
                  <div class="flex items-center gap-2.5">
                    <span class="material-symbols-outlined text-base <?= $req['pass'] ? 'text-emerald-600' : 'text-red-600' ?>"><?= $req['pass'] ? 'check_circle' : 'cancel' ?></span>
                    <span class="text-xs font-semibold text-slate-800"><?= htmlspecialchars($req['name']) ?></span>
                  </div>
                  <span class="text-xs font-mono font-semibold px-2.5 py-1 rounded-[12px] <?= $req['pass'] ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800' ?>">
                    <?= htmlspecialchars($req['current']) ?>
                  </span>
                </div>
              <?php endforeach; ?>
            </div>
            <div id="perm-warning-banner" class="<?= $allRequirementsPassed ? 'hidden' : '' ?> p-3.5 rounded-[12px] bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">
              One or more prerequisites or folder permissions failed. Click <strong>Create &amp; Fix Permissions</strong> or set <code>chmod 755</code> on your server folders, then refresh.
            </div>
          </div>

          <!-- STEP 3: DATABASE CONFIGURATION -->
          <div id="step-content-2" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">database</span>
                <span>Step 3 of 10: Database Configuration</span>
              </h2>
              <p class="text-xs text-slate-500">Choose SQLite or MySQL, enter connection details and run a live connection test. Existing databases can be synced or cleared.</p>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
              <label class="flex items-center gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[12px] cursor-pointer">
                <input type="radio" name="db_driver" value="mysql" checked onchange="toggleDbDriverFields()" class="text-red-600" />
                <div><strong class="block text-slate-900">MySQL / MariaDB (Hosting Standard)</strong><span class="text-slate-500 text-[11px]">Host, Port, DB Name, Username &amp; Password</span></div>
              </label>
              <label class="flex items-center gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[12px] cursor-pointer">
                <input type="radio" name="db_driver" value="sqlite" onchange="toggleDbDriverFields()" class="text-red-600" />
                <div><strong class="block text-slate-900">SQLite (Embedded Local File)</strong><span class="text-slate-500 text-[11px]">Single-file database inside the application directory</span></div>
              </label>
            </div>
            <div id="db-test-status" class="hidden p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2"></div>
            <div id="db-existing-options" class="hidden p-4 rounded-[12px] bg-amber-50 border border-amber-200 space-y-2.5 text-xs"></div>
            <div id="sqlite-fields-wrap" class="hidden">
              <label class="block text-xs font-semibold text-slate-700 mb-1">SQLite Database Path</label>
              <input type="text" name="sqlite_file" id="sqlite_file" value="<?= htmlspecialchars(__DIR__ . '/oxyfit_manager.sqlite') ?>" class="w-full font-mono" />
              <p class="text-[11px] text-slate-500 mt-1">Must be a <code>.sqlite</code> file directly inside the application root directory.</p>
            </div>
            <div id="mysql-fields-wrap" class="space-y-3.5">
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Host <span class="text-red-600">*</span></label>
                  <input type="text" name="db_host" id="db_host" value="" autocomplete="off" placeholder="e.g. localhost or 127.0.0.1" class="w-full font-mono" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Port</label>
                  <input type="text" name="db_port" id="db_port" value="" autocomplete="off" placeholder="3306" class="w-full font-mono" />
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">DB Name <span class="text-red-600">*</span></label>
                <input type="text" name="db_name" id="db_name" value="" autocomplete="off" placeholder="Enter target database name" class="w-full font-mono" />
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Username <span class="text-red-600">*</span></label>
                  <input type="text" name="db_user" id="db_user" value="" autocomplete="new-password" placeholder="Enter database user" class="w-full font-mono" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Password</label>
                  <input type="password" name="db_pass" id="db_pass" value="" autocomplete="new-password" placeholder="Enter database password" class="w-full font-mono" />
                </div>
              </div>
            </div>
            <div class="pt-1">
              <button type="button" onclick="testDbConnection()" id="btn-test-db" class="px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] shadow-sm transition inline-flex items-center gap-2">
                <span class="material-symbols-outlined text-sm text-emerald-400">sync</span>
                <span>Test Database Connection</span>
              </button>
            </div>
          </div>

          <!-- STEP 4: APPLICATION CONFIGURATION -->
          <div id="step-content-3" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">palette</span>
                <span>Step 4 of 10: Application Configuration</span>
              </h2>
              <p class="text-xs text-slate-500">Set application identity, timezone and optional base URL. Branding assets are optional and can be configured later.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5 text-xs">
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Application Title <span class="text-slate-400 font-medium">(defaults to organisation name)</span></label>
                <input type="text" name="app_title" id="app_title" value="<?= htmlspecialchars($appTitle) ?>" maxlength="120" placeholder="e.g. Peak Fitness Portal" class="w-full" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Application Subtitle <span class="text-slate-400 font-medium">(optional)</span></label>
                <input type="text" name="app_subtitle" id="app_subtitle" value="<?= htmlspecialchars($appSubtitle) ?>" maxlength="120" placeholder="e.g. Member & Operations Portal" class="w-full" />
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Timezone</label>
                <select name="app_timezone" id="app_timezone" class="w-full">
                  <?php foreach (timezone_identifiers_list() as $tzId): ?>
                    <option value="<?= htmlspecialchars($tzId) ?>"<?= $tzId === $selectedTz ? ' selected' : '' ?>><?= htmlspecialchars($tzId) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Application Base URL <span class="text-slate-400 font-medium">(optional)</span></label>
                <input type="url" name="app_url" id="app_url" value="<?= htmlspecialchars($appBaseUrl) ?>" placeholder="https://app.example.com" class="w-full font-mono" />
                <p class="text-[11px] text-slate-500 mt-1">Leave blank to use the current host automatically. Used for links in emails and cron.</p>
              </div>
            </div>

            <div class="pt-2 border-t border-slate-100">
              <div class="text-xs font-semibold text-slate-800 uppercase tracking-wider mb-1">Branding (Optional)</div>
              <p class="text-[11px] text-slate-500 mb-3">Upload a full logo, an icon-only logo and/or a login background image — or paste image URLs / app paths. Uploads are validated server-side (PNG/JPG/WebP, max 5MB each).</p>
              <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Full Logo</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-logo-preview" alt="Logo preview" class="max-w-full max-h-full object-contain hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-logo-placeholder">image</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_logo_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'logo')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_logo_data" id="brand_logo_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Logo URL / app path</label>
                    <input type="text" name="brand_logo_url" id="brand_logo_url" value="" placeholder="assets/oxyfit-logo.png" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Icon-Only Logo</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-icon-preview" alt="Icon preview" class="max-w-full max-h-full object-contain hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-icon-placeholder">apps</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_icon_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'icon')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_icon_data" id="brand_icon_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Icon URL / app path</label>
                    <input type="text" name="brand_icon_url" id="brand_icon_url" value="" placeholder="assets/oxyfit-icon.png" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Login Background Image</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-bg-preview" alt="Background preview" class="max-w-full max-h-full object-cover hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-bg-placeholder">wallpaper</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_bg_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'bg')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_bg_data" id="brand_bg_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Background URL / app path</label>
                    <input type="text" name="brand_bg_url" id="brand_bg_url" value="" placeholder="assets/login-bg.jpg" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- STEP 5: ORGANISATION / TENANT SETUP -->
          <div id="step-content-4" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">apartment</span>
                <span>Step 5 of 10: Organisation / Tenant Setup</span>
              </h2>
              <p class="text-xs text-slate-500">Configure the default organisation (tenant) identity and business category. Each hosted domain resolves to its tenant.</p>
            </div>
            <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-3">
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Organisation Name <span class="text-red-600">*</span></label>
                  <input type="text" name="org_name" id="org_name" value="<?= htmlspecialchars($orgName ?: '') ?>" placeholder="e.g. Peak Fitness Studio" class="w-full" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Organisation Code / ID <span class="text-slate-400 font-medium">(optional)</span></label>
                  <input type="text" name="org_code" id="org_code" value="<?= htmlspecialchars($orgCode ?: '') ?>" placeholder="e.g. PEAKFIT" class="w-full font-mono uppercase" />
                  <p class="text-[11px] text-slate-500 mt-1">Used as a prefix for member, invoice and staff IDs.</p>
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Business Category <span class="text-red-600">*</span></label>
                <select name="business_category" id="business_category" onchange="syncModuleDefaultsFromCategory()" class="w-full">
                  <?php foreach ($setupCats as $cid => $cdef): ?>
                    <option value="<?= htmlspecialchars($cid) ?>"<?= $cid === $selectedCat ? ' selected' : '' ?>><?= htmlspecialchars($cdef['name']) ?> — <?= htmlspecialchars($cdef['description']) ?></option>
                  <?php endforeach; ?>
                </select>
                <p class="text-[11px] text-slate-500 mt-1">Sets default modules, terminology and fee presets. You can refine these later in Administration settings.</p>
              </div>
            </div>
            <div class="p-3.5 rounded-[12px] bg-blue-50 border border-blue-200 text-[11px] text-blue-900 font-medium">
              The default organisation receives the <code>inst_default</code> identifier. Additional customer tenants and custom domains can be added after installation and resolved securely by hostname.
            </div>
          </div>

          <!-- STEP 6: ROOT / ADMINISTRATOR ACCOUNT -->
          <div id="step-content-5" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">admin_panel_settings</span>
                <span>Step 6 of 10: ROOT / Administrator Account</span>
              </h2>
              <p class="text-xs text-slate-500">Create the platform owner account (username <code>root</code> is fixed) and optional default organisation administrator. No universal passwords exist.</p>
            </div>
            <div class="p-4 rounded-[12px] bg-red-50/50 border border-red-200 space-y-3">
              <div class="text-xs font-semibold text-red-900 uppercase tracking-wider">1. Platform Owner Account (Required)</div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Username (Default Fixed)</label>
                  <input type="text" value="root" readonly class="w-full bg-slate-100 font-mono font-bold text-slate-700 cursor-not-allowed" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Full Name <span class="text-red-600">*</span></label>
                  <input type="text" name="root_name" id="root_name" value="<?= htmlspecialchars($rootName ?: 'ROOT') ?>" required placeholder="Platform Owner" class="w-full font-semibold" />
                </div>
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Owner Email Address <span class="text-slate-400 font-medium">(Optional)</span></label>
                  <input type="email" name="root_email" id="root_email" value="" autocomplete="off" placeholder="root@yourdomain.com — leave blank if not available" class="w-full" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Owner Password <span class="text-red-600">*</span></label>
                  <input type="password" name="root_pass" id="root_pass" value="" required autocomplete="new-password" placeholder="Minimum 8 characters" class="w-full font-mono" />
                </div>
              </div>
              <p class="text-[11px] text-slate-500">Passwords require at least 8 characters here and are never stored in browser storage or rendered in HTML. The installer verifies this login against the database before completing.</p>
            </div>

            <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-3">
              <div class="text-xs font-semibold text-slate-800 uppercase tracking-wider">2. Default Organisation Administrator (username: admin)</div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Admin Display Name</label>
                  <input type="text" name="admin_name" id="admin_name" value="" placeholder="Organisation Administrator" class="w-full" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">Admin Email (Optional)</label>
                  <input type="email" name="admin_email" id="admin_email" value="" autocomplete="off" placeholder="admin@yourdomain.com" class="w-full" />
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">Admin Password (Optional — if blank, a secure one-time password is auto-generated and shown only on the final step)</label>
                <input type="password" name="admin_pass" id="admin_pass" value="" autocomplete="new-password" placeholder="Min. 6 characters, or leave blank to auto-generate" class="w-full font-mono" />
              </div>
            </div>
          </div>

          <!-- STEP 7: MODULE SELECTION -->
          <div id="step-content-6" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">toggle_on</span>
                <span>Step 7 of 10: Module Selection</span>
              </h2>
              <p class="text-xs text-slate-500">Choose which optional modules start enabled. Module availability is separate from user permissions and can be changed later without deleting data.</p>
            </div>
            <input type="hidden" name="enabled_modules[]" value="" />
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
              <label class="flex items-start gap-3 p-4 rounded-[12px] bg-slate-50 border border-slate-200 cursor-pointer">
                <input type="checkbox" name="enabled_modules[]" value="admissions" id="module_admissions" class="mt-0.5 text-red-600" <?= $wizardAdmissions ? 'checked' : '' ?> />
                <div>
                  <strong class="block text-slate-900">New Admissions</strong>
                  <span class="text-slate-500 text-[11px]">Public admission form, admission workflow and approval queue. Existing admission records are preserved if disabled later.</span>
                </div>
              </label>
              <label class="flex items-start gap-3 p-4 rounded-[12px] bg-slate-50 border border-slate-200 cursor-pointer">
                <input type="checkbox" name="enabled_modules[]" value="exams" id="module_exams" class="mt-0.5 text-red-600" <?= $wizardExams ? 'checked' : '' ?> />
                <div>
                  <strong class="block text-slate-900">Belt Exams</strong>
                  <span class="text-slate-500 text-[11px]">Belt examination applications and workflow. Most relevant for martial arts categories; can be enabled or disabled later.</span>
                </div>
              </label>
            </div>
            <div class="flex items-center gap-2 p-3.5 rounded-[12px] bg-blue-50 border border-blue-200 text-[11px] text-blue-900 font-medium">
              <span class="material-symbols-outlined text-sm">info</span>
              <span>Core modules (members, attendance, fees, staff, reports and settings) are always included. You can adjust module defaults after installation in Branding &amp; Config.</span>
            </div>
          </div>

          <!-- STEP 8: OPTIONAL DEMO DATA IMPORT -->
          <div id="step-content-7" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">dataset</span>
                <span>Step 8 of 10: Optional Demo Data Import</span>
              </h2>
              <p class="text-xs text-slate-500">Optionally create a clearly marked demo dataset with five records per category and valid relationships. This step is completely optional.</p>
            </div>
            <label class="flex items-start gap-3 p-4 rounded-[12px] bg-slate-50 border border-slate-200 cursor-pointer text-xs">
              <input type="checkbox" name="demo_import" value="1" id="demo_import" class="mt-0.5 text-red-600" />
              <div>
                <strong class="block text-slate-900">Import demo dataset after installation</strong>
                <span class="block text-slate-500 text-[11px] mt-1">Creates 5 clearly marked demo records for members, attendance, fee payments, vendors, expenses, schedules, batches, batch members, enquiries, belt exams, pending admissions and ledger entries. Every row carries a dedicated demo marker, and deletion never touches genuine records. You can import, restore, schedule or delete it later from System → Demo Data Management.</span>
              </div>
            </label>
            <div class="flex items-center gap-2 p-3.5 rounded-[12px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 font-medium">
              <span class="material-symbols-outlined text-sm">warning</span>
              <span>Skip this step for a clean production install. Demo data can be added or removed at any time without affecting real business records.</span>
            </div>
          </div>

          <!-- STEP 9: REVIEW & APPLY -->
          <div id="step-content-8" class="step-content space-y-4 hidden">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-xl">rocket_launch</span>
                <span>Step 9 of 10: Review &amp; Apply</span>
              </h2>
              <p class="text-xs text-slate-500">Review all configuration below, then click Install &amp; Finish. Installation locks on submission to prevent duplicate runs.</p>
            </div>
            <div class="bg-slate-50 p-4 rounded-[12px] border border-slate-200 space-y-2.5 text-xs">
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Application:</span><strong id="summary-app" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Organisation:</span><strong id="summary-org" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Administrator Accounts:</span><strong id="summary-accounts" class="font-mono text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Database Target:</span><strong id="summary-db" class="font-mono text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Database Mode:</span><strong id="summary-db-mode" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Modules Enabled:</span><strong id="summary-modules" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Demo Data Import:</span><strong id="summary-demo" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4"><span class="text-slate-500">Branding:</span><strong id="summary-branding" class="text-slate-900 text-right">Skipped (configure later)</strong></div>
            </div>
            <div class="p-3.5 rounded-[12px] bg-red-50/60 border border-red-200 text-[11px] text-red-800 font-medium">
              <strong>Important:</strong> installation writes database configuration and a lock file, creates and verifies the reserved <code>root</code> and <code>admin</code> accounts with the passwords you entered, and closes this wizard. Credentials are downloadable only once from the next screen.
            </div>
          </div>

          <!-- Navigation Footer -->
          <div class="flex items-center justify-between gap-3 pt-4 border-t border-slate-100">
            <button type="button" id="btn-prev" onclick="prevStep()" class="hidden px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold text-xs rounded-[12px] transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm">arrow_back</span>
              <span>Back</span>
            </button>
            <div class="ml-auto flex items-center gap-3">
              <button type="button" id="btn-next" onclick="nextStep()" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] shadow transition inline-flex items-center gap-1.5">
                <span>Continue</span>
                <span class="material-symbols-outlined text-sm">arrow_forward</span>
              </button>
              <button type="submit" id="btn-submit" class="hidden px-6 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[12px] shadow transition inline-flex items-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
                <span class="material-symbols-outlined text-base" id="btn-submit-icon">check_circle</span>
                <span id="btn-submit-label">Install &amp; Finish</span>
              </button>
            </div>
          </div>
        </form>

      <?php endif; ?>
    </div>
  </main>

  <footer class="max-w-5xl mx-auto w-full text-center py-4 text-xs text-slate-400">
    OxyFit • Installation Wizard
  </footer>

  <script>
    const __OxyFit_SETUP_CSRF = <?= json_encode($csrfToken, JSON_UNESCAPED_SLASHES) ?>;
    const SETUP_DRAFT_KEY = 'oxyfit_setup_draft_v2';
    const SETUP_TOTAL_STEPS = 10;
    let currentStep = <?= (int)$initialStep ?>;
    let prerequisitesOk = <?= $allRequirementsPassed ? 'true' : 'false' ?>;
    let isDbTestedAndVerified = false;
    let isSubmitting = false;

    function escSetupHtml(value) {
      return String(value == null ? '' : value)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function setupVal(id) {
      const el = document.getElementById(id);
      if (!el) return '';
      return el.type === 'checkbox' ? (el.checked ? '1' : '') : String(el.value || '').trim();
    }

    function collectSetupDraft() {
      // Non-secret fields only. Passwords, DB password and uploaded file data are never persisted.
      const driver = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const dbMode = document.querySelector('input[name="db_mode"]:checked')?.value || 'sync';
      return {
        step: currentStep,
        db_driver: driver,
        db_host: setupVal('db_host'),
        db_port: setupVal('db_port'),
        db_name: setupVal('db_name'),
        db_user: setupVal('db_user'),
        sqlite_file: setupVal('sqlite_file'),
        db_mode: dbMode,
        app_title: setupVal('app_title'),
        app_subtitle: setupVal('app_subtitle'),
        app_timezone: setupVal('app_timezone'),
        app_url: setupVal('app_url'),
        brand_logo_url: setupVal('brand_logo_url'),
        brand_icon_url: setupVal('brand_icon_url'),
        brand_bg_url: setupVal('brand_bg_url'),
        org_name: setupVal('org_name'),
        org_code: setupVal('org_code'),
        business_category: setupVal('business_category'),
        root_name: setupVal('root_name'),
        root_email: setupVal('root_email'),
        admin_name: setupVal('admin_name'),
        admin_email: setupVal('admin_email'),
        module_admissions: !!document.getElementById('module_admissions')?.checked,
        module_exams: !!document.getElementById('module_exams')?.checked,
        demo_import: !!document.getElementById('demo_import')?.checked
      };
    }

    function saveSetupDraft() {
      try { sessionStorage.setItem(SETUP_DRAFT_KEY, JSON.stringify(collectSetupDraft())); } catch (_) {}
    }

    function applySetupDraft() {
      let d = null;
      try { d = JSON.parse(sessionStorage.getItem(SETUP_DRAFT_KEY) || 'null'); } catch (_) { d = null; }
      if (!d || typeof d !== 'object') return false;
      const setVal = (id, v) => { const el = document.getElementById(id); if (el && v !== undefined && v !== null && !el.value) el.value = String(v); };
      if (d.db_driver) {
        const radio = document.querySelector(`input[name="db_driver"][value="${d.db_driver}"]`);
        if (radio) radio.checked = true;
      }
      setVal('db_host', d.db_host); setVal('db_port', d.db_port); setVal('db_name', d.db_name); setVal('db_user', d.db_user); setVal('sqlite_file', d.sqlite_file);
      setVal('app_title', d.app_title); setVal('app_subtitle', d.app_subtitle); setVal('app_url', d.app_url);
      if (d.app_timezone && document.getElementById('app_timezone')) document.getElementById('app_timezone').value = d.app_timezone;
      setVal('brand_logo_url', d.brand_logo_url); setVal('brand_icon_url', d.brand_icon_url); setVal('brand_bg_url', d.brand_bg_url);
      setVal('org_name', d.org_name); setVal('org_code', d.org_code);
      if (d.business_category && document.getElementById('business_category')) document.getElementById('business_category').value = d.business_category;
      setVal('root_name', d.root_name); setVal('root_email', d.root_email); setVal('admin_name', d.admin_name); setVal('admin_email', d.admin_email);
      if (typeof d.module_admissions === 'boolean' && document.getElementById('module_admissions')) document.getElementById('module_admissions').checked = d.module_admissions;
      if (typeof d.module_exams === 'boolean' && document.getElementById('module_exams')) document.getElementById('module_exams').checked = d.module_exams;
      if (typeof d.demo_import === 'boolean' && document.getElementById('demo_import')) document.getElementById('demo_import').checked = d.demo_import;
      if (d.db_mode) {
        const modeRadio = document.querySelector(`input[name="db_mode"][value="${d.db_mode}"]`);
        if (modeRadio) modeRadio.checked = true;
      }
      const note = document.getElementById('wizard-draft-note');
      if (note) note.textContent = 'Restored your saved non-secret draft from this browser session (passwords must be re-entered).';
      toggleDbDriverFields();
      return true;
    }

    function stepTitleLabel(step) {
      const labels = ['Welcome', 'Environment Check', 'Database Configuration', 'Application Configuration', 'Organisation / Tenant Setup', 'ROOT / Administrator Account', 'Module Selection', 'Optional Demo Data Import', 'Review & Apply', 'Installation Complete'];
      return labels[step] || '';
    }

    function updateStepUI() {
      if (currentStep > 8) currentStep = 8;
      for (let i = 0; i < 9; i++) {
        const content = document.getElementById('step-content-' + i);
        const badge = document.getElementById('step-badge-' + i);
        const title = document.getElementById('step-title-' + i);
        const tab = document.getElementById('step-tab-' + i);
        if (content) content.classList.toggle('hidden', i !== currentStep);
        if (badge && title) {
          if (i < currentStep) {
            badge.className = 'w-8 h-8 rounded-[12px] bg-emerald-600 text-white font-bold text-[11px] flex items-center justify-center shadow-sm';
            badge.innerHTML = '<span class="material-symbols-outlined text-sm">check</span>';
            title.className = 'text-[10px] sm:text-[11px] font-semibold text-emerald-700 mt-1 leading-tight';
          } else if (i === currentStep) {
            badge.className = 'w-8 h-8 rounded-[12px] bg-red-600 text-white font-bold text-[11px] flex items-center justify-center shadow-sm';
            badge.textContent = String(i + 1);
            title.className = 'text-[10px] sm:text-[11px] font-bold text-slate-900 mt-1 leading-tight';
          } else {
            badge.className = 'w-8 h-8 rounded-[12px] bg-slate-200 text-slate-600 font-bold text-[11px] flex items-center justify-center';
            badge.textContent = String(i + 1);
            title.className = 'text-[10px] sm:text-[11px] font-medium text-slate-500 mt-1 leading-tight';
          }
        }
        if (tab) tab.classList.toggle('bg-white', i === currentStep);
        if (tab) tab.classList.toggle('shadow-sm', i === currentStep);
      }
      const lastBadge = document.getElementById('step-badge-9');
      const lastTitle = document.getElementById('step-title-9');
      if (lastBadge && lastTitle) {
        lastBadge.className = 'w-8 h-8 rounded-[12px] bg-slate-200 text-slate-500 font-bold text-[11px] flex items-center justify-center';
        lastTitle.className = 'text-[10px] sm:text-[11px] font-medium text-slate-400 mt-1 leading-tight';
      }
      const label = document.getElementById('wizard-progress-label');
      if (label) label.textContent = `Step ${currentStep + 1} of ${SETUP_TOTAL_STEPS} — ${stepTitleLabel(currentStep)}`;
      const bar = document.getElementById('wizard-progress-bar');
      if (bar) bar.style.width = Math.max(8, Math.round(((currentStep + 1) / SETUP_TOTAL_STEPS) * 100)) + '%';

      const btnPrev = document.getElementById('btn-prev');
      const btnNext = document.getElementById('btn-next');
      const btnSubmit = document.getElementById('btn-submit');
      if (!btnPrev || !btnNext || !btnSubmit) return;
      btnPrev.classList.toggle('hidden', currentStep === 0);
      btnNext.classList.toggle('hidden', currentStep >= 8);
      btnSubmit.classList.toggle('hidden', currentStep !== 8);
      btnNext.disabled = false;
      btnNext.className = 'px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] shadow transition inline-flex items-center gap-1.5 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed';
      if (currentStep === 1 && !prerequisitesOk) {
        btnNext.disabled = true;
        btnNext.className = 'px-5 py-2.5 bg-slate-200 text-slate-400 font-semibold text-xs rounded-[12px] border border-slate-300 inline-flex items-center gap-1.5 cursor-not-allowed';
      }
      if (currentStep === 8) populateReviewSummary();
      saveSetupDraft();
    }

    function populateReviewSummary() {
      const setText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
      const drv = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const host = drv === 'sqlite' ? 'SQLite' : (setupVal('db_host') || 'localhost');
      const dbName = drv === 'sqlite' ? (setupVal('sqlite_file') || 'oxyfit_manager.sqlite') : (setupVal('db_name') || '-');
      const modeVal = document.querySelector('input[name="db_mode"]:checked')?.value || 'sync';
      setText('summary-db', `${drv.toUpperCase()} (${host} / ${dbName})`);
      setText('summary-db-mode', modeVal === 'fresh' ? 'Fresh setup (clears older tables)' : 'Verify / create missing tables & columns');
      const appTitle = setupVal('app_title') || setupVal('org_name') || 'OxyFit';
      const tz = setupVal('app_timezone') || 'Default';
      setText('summary-app', `${appTitle} • ${tz}${setupVal('app_url') ? ' • ' + setupVal('app_url') : ''}`);
      const orgCat = document.getElementById('business_category');
      const catLabel = orgCat && orgCat.selectedOptions && orgCat.selectedOptions[0] ? orgCat.selectedOptions[0].textContent.split(' — ')[0] : '';
      setText('summary-org', `${setupVal('org_name') || '—'} (${setupVal('org_code') || 'no code'}) • ${catLabel || 'Category'}`);
      setText('summary-accounts', `@root${setupVal('root_email') ? ' (' + setupVal('root_email') + ')' : ''} • @admin ${setupVal('admin_name') || 'default'}`);
      const mods = [];
      if (document.getElementById('module_admissions')?.checked) mods.push('Admissions');
      if (document.getElementById('module_exams')?.checked) mods.push('Belt Exams');
      setText('summary-modules', mods.length ? mods.join(', ') : 'Core only');
      setText('summary-demo', document.getElementById('demo_import')?.checked ? 'Yes — 5 records per category (marked demo batch)' : 'No — skipped (optional)');
      const brandBits = [];
      if (setupVal('brand_logo_data') || setupVal('brand_logo_url')) brandBits.push('Full logo');
      if (setupVal('brand_icon_data') || setupVal('brand_icon_url')) brandBits.push('Icon-only logo');
      if (setupVal('brand_bg_data') || setupVal('brand_bg_url')) brandBits.push('Login background');
      setText('summary-branding', brandBits.length ? brandBits.join(', ') : 'Skipped (configure later)');
    }

    async function attemptFixPermissions() {
      try {
        const body = new URLSearchParams();
        body.set('csrf_token', __OxyFit_SETUP_CSRF);
        const res = await fetch('setup?action=fix_perms', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString()
        });
        const data = await res.json();
        prerequisitesOk = Boolean(data.success);
        const list = document.getElementById('requirements-list');
        if (list && data.requirements) {
          list.innerHTML = Object.values(data.requirements).map(r => `
            <div class="flex items-center justify-between p-3 rounded-[12px] border ${r.pass ? 'bg-emerald-50/50 border-emerald-200' : 'bg-red-50/60 border-red-200'}">
              <div class="flex items-center gap-2.5">
                <span class="material-symbols-outlined text-base ${r.pass ? 'text-emerald-600' : 'text-red-600'}">${r.pass ? 'check_circle' : 'cancel'}</span>
                <span class="text-xs font-semibold text-slate-800">${escSetupHtml(r.name)}</span>
              </div>
              <span class="text-xs font-mono font-semibold px-2.5 py-1 rounded-[12px] ${r.pass ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'}">${escSetupHtml(r.current)}</span>
            </div>
          `).join('');
        }
        document.getElementById('perm-warning-banner')?.classList.toggle('hidden', prerequisitesOk);
        updateStepUI();
      } catch (e) {}
    }

    function validateAppConfig(showAlert = true) {
      const title = setupVal('app_title');
      const url = setupVal('app_url');
      if (title.length > 120) { if (showAlert) alert('Application title must be 120 characters or fewer.'); return false; }
      if (url !== '' && !/^https?:\/\/[^\s]+$/i.test(url)) { if (showAlert) alert('Please enter a valid Application Base URL starting with http:// or https:// (or leave it blank).'); return false; }
      return true;
    }

    function validateOrganisation(showAlert = true) {
      const name = setupVal('org_name');
      const code = setupVal('org_code');
      if (!name) { if (showAlert) { alert('Please enter your Organisation Name.'); document.getElementById('org_name')?.focus(); } return false; }
      if (code && !/^[A-Za-z0-9]{2,12}$/.test(code)) { if (showAlert) alert('Organisation Code should be 2–12 letters or numbers.'); return false; }
      return true;
    }

    function validateAccounts(showAlert = true) {
      const rName = setupVal('root_name');
      const rEmail = setupVal('root_email');
      const rPass = document.getElementById('root_pass')?.value || '';
      const aPass = document.getElementById('admin_pass')?.value || '';
      const aEmail = setupVal('admin_email');
      if (!rName || !rPass) { if (showAlert) alert('Please fill in the Platform Owner Full Name and Owner Password.'); return false; }
      if (rEmail !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(rEmail)) { if (showAlert) alert('Please enter a valid Owner Email address (or leave it blank).'); return false; }
      if (rPass.length < 8) { if (showAlert) alert('Owner Password must be at least 8 characters long.'); return false; }
      if (aEmail !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(aEmail)) { if (showAlert) alert('Please enter a valid Administrator Email address (or leave it blank).'); return false; }
      if (aPass !== '' && aPass.length < 6) { if (showAlert) alert('If entered, Administrator Password must be at least 6 characters long.'); return false; }
      return true;
    }

    function validateStep(step, showAlert = true) {
      if (step === 0) return true;
      if (step === 1) {
        if (!prerequisitesOk) { if (showAlert) alert('Resolve environment prerequisites and folder permissions first.'); return false; }
        return true;
      }
      if (step === 2) {
        if (!isDbTestedAndVerified) { if (showAlert) alert('Test the database connection successfully before continuing.'); return false; }
        return true;
      }
      if (step === 3) return validateAppConfig(showAlert);
      if (step === 4) return validateOrganisation(showAlert);
      if (step === 5) return validateAccounts(showAlert);
      return true;
    }

    function goToStep(step) {
      if (step < 0 || step > 8) return;
      if (step > currentStep) {
        for (let s = currentStep; s < step; s++) {
          if (!validateStep(s, s === currentStep)) {
            if (s !== currentStep) { currentStep = s; updateStepUI(); }
            return;
          }
        }
      }
      currentStep = step;
      updateStepUI();
    }

    function handleSetupBrandUpload(input, slot) {
      const file = input.files && input.files[0];
      if (!file) return;
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
        alert('Only PNG, JPG or WebP images are allowed.');
        input.value = '';
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        alert('Image is too large. Maximum size is 5MB.');
        input.value = '';
        return;
      }
      const reader = new FileReader();
      reader.onload = (ev) => {
        const dataField = document.getElementById('brand_' + slot + '_data');
        if (dataField) dataField.value = ev.target.result;
        const img = document.getElementById('brand-' + slot + '-preview');
        const placeholder = document.getElementById('brand-' + slot + '-placeholder');
        if (img) { img.src = ev.target.result; img.classList.remove('hidden'); }
        if (placeholder) placeholder.classList.add('hidden');
        const urlField = document.getElementById('brand_' + slot + '_url');
        if (urlField) urlField.value = '';
      };
      reader.onerror = () => alert('Could not read the selected image.');
      reader.readAsDataURL(file);
    }

    function syncModuleDefaultsFromCategory() {
      // Only update module pre-selection when the user has not manually changed it yet.
      const derive = () => {
        const cat = document.getElementById('business_category')?.value || 'gym_fitness';
        const examCats = ['martial_arts', 'self_defense', 'boxing_mma'];
        document.getElementById('module_admissions').checked = true;
        document.getElementById('module_exams').checked = examCats.includes(cat);
      };
      const adm = document.getElementById('module_admissions');
      if (adm && !adm.dataset.touched) derive();
      saveSetupDraft();
    }

    function toggleDbDriverFields() {
      const driver = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const isSqlite = driver === 'sqlite';
      document.getElementById('mysql-fields-wrap')?.classList.toggle('hidden', isSqlite);
      document.getElementById('sqlite-fields-wrap')?.classList.toggle('hidden', !isSqlite);
      resetDbTestStatus();
    }

    function resetDbTestStatus() {
      isDbTestedAndVerified = false;
      const status = document.getElementById('db-test-status');
      if (status) status.classList.add('hidden');
      const opts = document.getElementById('db-existing-options');
      if (opts) opts.classList.add('hidden');
      updateStepUI();
    }

    async function testDbConnection() {
      const driver = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const host = setupVal('db_host');
      const name = setupVal('db_name');
      const user = setupVal('db_user');
      const pass = document.getElementById('db_pass')?.value || '';
      const port = setupVal('db_port');
      const sqliteFile = setupVal('sqlite_file');
      const status = document.getElementById('db-test-status');
      const optionsContainer = document.getElementById('db-existing-options');
      const testBtn = document.getElementById('btn-test-db');

      if (driver === 'mysql' && (!host || !name || !user)) {
        isDbTestedAndVerified = false;
        updateStepUI();
        status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
        status.innerHTML = '<span class="material-symbols-outlined text-red-600 text-base">error</span><span>Enter DB Host, DB Name, and DB Username before testing.</span>';
        status.classList.remove('hidden');
        return false;
      }

      if (testBtn) testBtn.disabled = true;
      status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-blue-50 text-blue-700 border border-blue-200';
      status.innerHTML = '<span class="material-symbols-outlined text-blue-600 text-base animate-spin">sync</span><span>Verifying database credentials &amp; inspecting existing schema...</span>';
      status.classList.remove('hidden');
      if (optionsContainer) optionsContainer.classList.add('hidden');

      const fd = new FormData();
      fd.append('db_driver', driver);
      fd.append('db_host', host);
      fd.append('db_port', port);
      fd.append('db_name', name);
      fd.append('db_user', user);
      fd.append('db_pass', pass);
      fd.append('sqlite_file', sqliteFile);

      try {
        const res = await fetch('setup?action=test_db', { method: 'POST', credentials: 'same-origin', body: fd });
        const data = await res.json();
        if (data.success) {
          isDbTestedAndVerified = true;
          updateStepUI();
          status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-emerald-50 text-emerald-800 border border-emerald-200';
          status.innerHTML = `<span class="material-symbols-outlined text-emerald-600 text-base">check_circle</span><span>${escSetupHtml(data.message)}</span>`;

          if (data.existingTables && data.existingTables > 0) {
            const missT = (data.missingTables || []).length;
            const missC = (data.missingColumns || []).length;
            const diffTxt = (missT || missC)
              ? `Detected <strong>${missT}</strong> missing table(s) and <strong>${missC}</strong> missing column(s) needed by this codebase.`
              : `All required codebase tables and columns are already present.`;
            optionsContainer.innerHTML = `
              <div class="font-bold text-amber-950">Existing Database Detected (${Number(data.existingTables) || 0} tables in '${escSetupHtml(data.dbName)}')</div>
              <div class="text-amber-800">${diffTxt} Select how to proceed:</div>
              <label class="flex items-start gap-2.5 p-2.5 bg-white rounded-[12px] border border-amber-300 cursor-pointer">
                <input type="radio" name="db_mode" value="sync" checked class="mt-0.5 text-red-600" />
                <div><strong class="text-slate-900">Continue with Existing Database (Recommended)</strong><span class="block text-[11px] text-slate-600">Keep existing data and automatically create any missing tables &amp; columns required by the code.</span></div>
              </label>
              <label class="flex items-start gap-2.5 p-2.5 bg-white rounded-[12px] border border-red-200 cursor-pointer">
                <input type="radio" name="db_mode" value="fresh" class="mt-0.5 text-red-600" />
                <div><strong class="text-red-700">Fresh Setup (Clear All Existing Tables)</strong><span class="block text-[11px] text-slate-600">Drop older tables in '${escSetupHtml(data.dbName)}' and build a completely clean database from scratch.</span></div>
              </label>
            `;
            optionsContainer.classList.remove('hidden');
          }
          return true;
        } else {
          isDbTestedAndVerified = false;
          updateStepUI();
          status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
          status.innerHTML = `<span class="material-symbols-outlined text-red-600 text-base">cancel</span><span>${escSetupHtml(data.error || 'Connection Failed')}</span>`;
          return false;
        }
      } catch (err) {
        isDbTestedAndVerified = false;
        updateStepUI();
        status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
        status.innerHTML = `<span class="material-symbols-outlined text-red-600 text-base">error</span><span>Request failed: ${escSetupHtml(err && err.message ? err.message : 'Network error')}</span>`;
        return false;
      } finally {
        if (testBtn) testBtn.disabled = false;
      }
    }

    async function nextStep() {
      if (currentStep === 2 && !isDbTestedAndVerified) {
        const ok = await testDbConnection();
        if (!ok) return;
      }
      if (!validateStep(currentStep, true)) return;
      if (currentStep < 8) {
        currentStep++;
        updateStepUI();
      }
    }

    function prevStep() {
      if (currentStep > 0) {
        currentStep--;
        updateStepUI();
      }
    }

    // Browsers cannot show validation bubbles on fields inside hidden steps, so jump to that step first.
    document.getElementById('wizard-form')?.addEventListener('invalid', (ev) => {
      const stepEl = ev.target.closest('.step-content');
      const step = stepEl ? parseInt(stepEl.id.replace('step-content-', ''), 10) : NaN;
      if (!Number.isNaN(step) && step !== currentStep) {
        currentStep = step;
        updateStepUI();
        setTimeout(() => ev.target.reportValidity(), 50);
      }
    }, true);

    // Duplicate-submit protection: lock the form while installing and restore on failed/invalid submissions.
    document.getElementById('wizard-form')?.addEventListener('submit', (ev) => {
      for (let s = 0; s < 9; s++) {
        if (!validateStep(s, true)) {
          ev.preventDefault();
          currentStep = s;
          updateStepUI();
          return;
        }
      }
      if (isSubmitting) {
        ev.preventDefault();
        return;
      }
      isSubmitting = true;
      saveSetupDraft();
      const btn = document.getElementById('btn-submit');
      const label = document.getElementById('btn-submit-label');
      const icon = document.getElementById('btn-submit-icon');
      if (btn) btn.disabled = true;
      if (label) label.textContent = 'Installing… do not close this window';
      if (icon) { icon.textContent = 'sync'; icon.classList.add('animate-spin'); }
    });

    window.addEventListener('pageshow', () => {
      // Restore button if the page was restored from bfcache after navigation.
      isSubmitting = false;
      const btn = document.getElementById('btn-submit');
      const label = document.getElementById('btn-submit-label');
      const icon = document.getElementById('btn-submit-icon');
      if (btn) btn.disabled = false;
      if (label) label.textContent = 'Install & Finish';
      if (icon) { icon.textContent = 'check_circle'; icon.classList.remove('animate-spin'); }
    });

    document.addEventListener('DOMContentLoaded', () => {
      applySetupDraft();
      ['db_host', 'db_port', 'db_name', 'db_user', 'db_pass', 'sqlite_file'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
          el.addEventListener('input', () => { if (id !== 'db_pass') saveSetupDraft(); });
          el.addEventListener('change', () => { if (id !== 'db_pass') saveSetupDraft(); });
        }
      });
      ['db_host', 'db_port', 'db_name', 'db_user', 'db_pass', 'sqlite_file'].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
          el.addEventListener('input', resetDbTestStatus);
          el.addEventListener('change', resetDbTestStatus);
        }
      });
      ['app_title', 'app_subtitle', 'app_url', 'org_name', 'org_code', 'root_name', 'root_email', 'admin_name', 'admin_email', 'brand_logo_url', 'brand_icon_url', 'brand_bg_url'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('input', saveSetupDraft);
      });
      ['app_timezone', 'business_category'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('change', saveSetupDraft);
      });
      ['module_admissions', 'module_exams'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('change', () => { el.dataset.touched = '1'; saveSetupDraft(); });
      });
      document.getElementById('demo_import')?.addEventListener('change', saveSetupDraft);
      document.querySelectorAll('input[name="db_driver"]').forEach(el => el.addEventListener('change', saveSetupDraft));
      toggleDbDriverFields();
      updateStepUI();
    });
  </script>
</body>
</html>

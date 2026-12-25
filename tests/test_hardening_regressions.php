<?php
/**
 * Focused regression suite for the v1.6 security, RBAC, tenant-isolation and
 * validation hardening work. Runs fully isolated against a throwaway SQLite DB
 * and a local PHP built-in server, plus direct unit checks of pure helpers.
 *
 * Run: php tests/test_hardening_regressions.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$rootDir = realpath(__DIR__ . '/..');
$testDbFile = sys_get_temp_dir() . '/oxyfit_hardening_' . uniqid() . '.sqlite';
$testRootPass = 'RootHrd#' . bin2hex(random_bytes(4));
$testAdminPass = 'AdminHrd#' . bin2hex(random_bytes(4));
$appKey = base64_encode(random_bytes(32));
$port = random_int(29001, 39000);
$baseUrl = "http://127.0.0.1:{$port}";

putenv('DB_DRIVER=sqlite');
putenv("SQLITE_FILE={$testDbFile}");
putenv('JSON_DB_FILE=' . sys_get_temp_dir() . '/oxyfit_no_json.json');
putenv('OXYFIT_ENV=test');
putenv("OXYFIT_APP_KEY={$appKey}");
putenv("OXYFIT_ROOT_PASSWORD={$testRootPass}");
putenv("OXYFIT_ADMIN_PASSWORD={$testAdminPass}");

// Parent-process isolated PDO for seeding/verifying rows without touching the app DB layer.
function testPdo(): PDO {
    global $testDbFile;
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . $testDbFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('PRAGMA foreign_keys = ON;');
    }
    return $pdo;
}

// Start local server
$logFile = sys_get_temp_dir() . '/oxyfit_hardening_server_' . $port . '.log';
$cmd = sprintf(
    'DB_DRIVER=sqlite SQLITE_FILE=%s JSON_DB_FILE=%s OXYFIT_ENV=test OXYFIT_APP_KEY=%s OXYFIT_ROOT_PASSWORD=%s OXYFIT_ADMIN_PASSWORD=%s php -S 127.0.0.1:%d -t %s %s > %s 2>&1 & echo $!',
    escapeshellarg($testDbFile),
    escapeshellarg(sys_get_temp_dir() . '/oxyfit_no_json.json'),
    escapeshellarg($appKey),
    escapeshellarg($testRootPass),
    escapeshellarg($testAdminPass),
    $port,
    escapeshellarg($rootDir),
    escapeshellarg($rootDir . '/router.php'),
    escapeshellarg($logFile)
);
$pid = trim((string)shell_exec($cmd));

register_shutdown_function(function () use ($pid, $testDbFile, $logFile) {
    if ($pid && is_numeric($pid)) {
        @exec("kill {$pid} 2>/dev/null");
    }
    foreach ([$testDbFile, "{$testDbFile}-wal", "{$testDbFile}-shm", $logFile] as $f) @unlink($f);
});

$ready = false;
for ($i = 0; $i < 40; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) { fclose($fp); $ready = true; break; }
    usleep(100000);
}
if (!$ready) {
    fwrite(STDERR, "Failed to start local PHP test server on {$baseUrl}\n" . @file_get_contents($logFile) . "\n");
    exit(1);
}

$passed = 0;
$failed = 0;
function assertTrue($cond, $name, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " -> {$detail}" : '') . "\n";
    }
}

function httpReq($method, $path, $body = null, $token = null, $extraHeaders = [], $rawBody = false) {
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $headers = ['Accept: application/json'];
    $respHeaders = [];
    if ($body !== null) {
        $headers[] = 'Content-Type: ' . ($rawBody ? 'application/x-www-form-urlencoded' : 'application/json');
    }
    if ($token) {
        $headers[] = "Authorization: Bearer {$token}";
    }
    foreach ($extraHeaders as $h) {
        $headers[] = $h;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $respHeaders[] = trim($line);
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $json = json_decode((string)$raw, true);
    if ($method === 'POST' && $path === '/api/staff' && $code === 200 && !empty($json['id'])) {
        // Test users skip the forced first-login password change.
        testPdo()->prepare("UPDATE users SET mustChangePassword = 0 WHERE id = ?")->execute([$json['id']]);
    }
    return ['code' => $code, 'raw' => $raw, 'json' => $json, 'err' => $err, 'headers' => $respHeaders];
}

function headerValue(array $headers, string $name): string {
    foreach ($headers as $h) {
        if (stripos($h, $name . ':') === 0) {
            return trim(substr($h, strlen($name) + 1));
        }
    }
    return '';
}

function loginUser($username, $password) {
    $r = httpReq('POST', '/api/login', ['username' => $username, 'password' => $password]);
    return $r['json']['token'] ?? '';
}

function createStaff($token, array $payload) {
    return httpReq('POST', '/api/staff', array_merge([
        'password' => 'TempPass@123',
        'branchId' => 'HQ',
    ], $payload), $token);
}

function captchaPair(): array {
    $c = httpReq('GET', '/api/public/captcha')['json'] ?? [];
    return [
        'captchaToken' => $c['captchaToken'] ?? '',
        'captchaAnswer' => (int)($c['num1'] ?? 0) + (int)($c['num2'] ?? 0),
    ];
}

function userRow($username): array {
    $st = testPdo()->prepare("SELECT * FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1");
    $st->execute([$username]);
    return $st->fetch() ?: [];
}

echo "=== OxyFit Hardening Regression Suite ===\n";

// ---------------------------------------------------------------------------
// 1. Auth bootstrap & branches / tenants
// ---------------------------------------------------------------------------
$rootToken = loginUser('root', $testRootPass);
$adminToken = loginUser('admin', $testAdminPass);
assertTrue($rootToken !== '' && $adminToken !== '', 'Root and default admin login succeed');

$rNorth = httpReq('POST', '/api/branches', ['institutionId' => 'inst_default', 'name' => 'North Dojo', 'code' => 'NORTH', 'city' => 'Delhi'], $rootToken);
$rSouth = httpReq('POST', '/api/branches', ['institutionId' => 'inst_default', 'name' => 'South Dojo', 'code' => 'SOUTH', 'city' => 'Pune'], $rootToken);
assertTrue($rNorth['code'] === 200 && $rSouth['code'] === 200, 'Root creates NORTH and SOUTH branches');

// Seed a second tenant + branch + tenant admin
$rInstBeta = httpReq('POST', '/api/institutions', ['id' => 'inst_beta', 'name' => 'Beta Academy', 'code' => 'BETA'], $rootToken);
$rBetaBr = httpReq('POST', '/api/branches', ['institutionId' => 'inst_beta', 'name' => 'Beta North', 'code' => 'BETA_N'], $rootToken);
$rBetaAdmin = createStaff($rootToken, [
    'name' => 'Beta Admin', 'username' => 'beta_admin', 'email' => 'beta.admin@example.com',
    'role' => 'admin', 'branchId' => 'BETA_N', 'institutionId' => 'inst_beta',
]);
assertTrue($rInstBeta['code'] === 200 && $rBetaBr['code'] === 200 && $rBetaAdmin['code'] === 200, 'Root provisions beta tenant, branch and tenant admin');
$betaToken = loginUser('beta_admin', 'TempPass@123');
assertTrue($betaToken !== '', 'Beta tenant admin authenticates');

// ---------------------------------------------------------------------------
// 2. Setup wizard privileged endpoints: root session + POST + CSRF only
// ---------------------------------------------------------------------------
$rSetupNoAuth = httpReq('GET', '/setup?action=fix_perms');
$rSetupGet = httpReq('GET', '/setup?action=fix_perms', null, $rootToken);
$rSetupPostNoCsrf = httpReq('POST', '/setup.php?action=fix_perms', null, $rootToken);
$rSetupBackupGet = httpReq('GET', '/setup?action=download_backup');
$rSetupBackupPost = httpReq('POST', '/setup.php?action=download_backup', '');
$rSetupTestDb = httpReq('POST', '/setup.php?action=test_db', 'db_driver=sqlite', null, [], true);
assertTrue($rSetupNoAuth['code'] === 403, 'setup.php fix_perms without ROOT session denied (403)', 'code=' . $rSetupNoAuth['code'] . ' raw=' . substr((string)$rSetupNoAuth['raw'], 0, 160));
assertTrue($rSetupGet['code'] === 405 && ($rSetupGet['json']['error'] ?? '') === 'POST required.', 'setup.php fix_perms GET rejected (405 POST required)', 'code=' . $rSetupGet['code'] . ' raw=' . substr((string)$rSetupGet['raw'], 0, 160));
assertTrue($rSetupPostNoCsrf['code'] === 403 && stripos((string)($rSetupPostNoCsrf['json']['error'] ?? ''), 'Security token mismatch') !== false, 'setup.php fix_perms POST without setup CSRF rejected (403)', 'code=' . $rSetupPostNoCsrf['code'] . ' raw=' . substr((string)$rSetupPostNoCsrf['raw'], 0, 160));
assertTrue($rSetupBackupGet['code'] === 405, 'setup.php download_backup GET rejected (405)', 'code=' . $rSetupBackupGet['code'] . ' raw=' . substr((string)$rSetupBackupGet['raw'], 0, 160));
assertTrue($rSetupBackupPost['code'] === 403, 'setup.php download_backup POST without setup CSRF rejected (403)');
assertTrue($rSetupTestDb['code'] === 403, 'setup.php test_db without ROOT session denied (403)');

// ---------------------------------------------------------------------------
// 3. /api/db payload redaction & least-privilege projections
// ---------------------------------------------------------------------------
$pdo = testPdo();
$stInsCfg = $pdo->prepare("INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)");
foreach ([
    'test_api_token' => 'super_secret_token_xyz',
    'paymentGatewayKeySecret' => 'gw_secret_abc',
    'backup_api_token' => 'backup_secret_123',
    'local_dev_default_admin' => 'should_not_leak',
] as $k => $v) {
    $stInsCfg->execute([$k, $v]);
}

// Configure bank/UPI details for inst_default
$rBank = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default',
    'bankName' => 'State Bank of India',
    'bankAccountName' => 'OxyFit Academy',
    'bankAccountNumber' => '123456789012',
    'bankIfsc' => 'SBIN0001234',
    'upiId' => 'oxyfit@upi',
    'paymentInstructions' => 'Share UTR after paying',
], $adminToken);
assertTrue($rBank['code'] === 200, 'Admin saves institution bank/UPI details');

$rAdminDb = httpReq('GET', '/api/db', null, $adminToken);
$adminConfig = $rAdminDb['json']['config'] ?? [];
assertTrue($rAdminDb['code'] === 200 && ($adminConfig['test_api_token'] ?? '') === '••••••••' && ($adminConfig['paymentGatewayKeySecret'] ?? '') === '••••••••', 'Admin /api/db masks secret config values');
assertTrue(strpos((string)$rAdminDb['raw'], 'super_secret_token_xyz') === false && strpos((string)$rAdminDb['raw'], 'gw_secret_abc') === false, 'Admin /api/db raw payload never contains plaintext secret values');
assertTrue(!array_key_exists('local_dev_default_admin', $adminConfig), 'Admin /api/db strips local_dev_* config keys');
$adminInst = $rAdminDb['json']['institutions'][0] ?? [];
assertTrue(($adminInst['bankName'] ?? '') === 'State Bank of India', 'Admin /api/db receives full institution payment settings');

createStaff($adminToken, ['name' => 'Viewer DB', 'username' => 'viewer_db', 'email' => 'viewer.db@example.com', 'role' => 'viewer']);
$viewerToken = loginUser('viewer_db', 'TempPass@123');
$rViewerDb = httpReq('GET', '/api/db', null, $viewerToken);
$vInst = $rViewerDb['json']['institutions'][0] ?? [];
$vUsers = $rViewerDb['json']['users'] ?? [];
$vConfig = $rViewerDb['json']['config'] ?? [];
assertTrue($rViewerDb['code'] === 200 && !array_key_exists('bankName', $vInst) && !array_key_exists('bankAccountNumber', $vInst) && !array_key_exists('upiId', $vInst), 'Viewer /api/db institutions omit bank/UPI/tax settings');
assertTrue(!empty($vUsers) && !array_key_exists('email', $vUsers[0]) && !array_key_exists('monthlySalary', $vUsers[0]) && ($vUsers[0]['permissions'] ?? null) === [], 'Viewer /api/db users get minimal staff projection (no email/salary/permissions)');
assertTrue(!array_key_exists('test_api_token', $vConfig) && strpos((string)$rViewerDb['raw'], 'super_secret_token_xyz') === false && strpos((string)$rViewerDb['raw'], 'bankAccountNumber') === false, 'Viewer /api/db config is restricted to public branding/non-secret keys');
assertTrue(($rViewerDb['json']['financials'] ?? []) === [] && ($rViewerDb['json']['staffSalaries'] ?? []) === [], 'Viewer /api/db omits financial and salary collections');

// ---------------------------------------------------------------------------
// 4. RBAC privilege-escalation ceilings
// ---------------------------------------------------------------------------
$rGm = createStaff($adminToken, ['name' => 'Limited Manager', 'username' => 'gm_limited', 'email' => 'gm.limited@example.com', 'role' => 'global_manager']);
$gmId = $rGm['json']['id'] ?? '';
$rTargetV = createStaff($adminToken, ['name' => 'Viewer Target', 'username' => 'viewer_target', 'email' => 'viewer.target@example.com', 'role' => 'viewer']);
$viewerId = $rTargetV['json']['id'] ?? '';
assertTrue($rGm['code'] === 200 && $rTargetV['code'] === 200 && $gmId !== '' && $viewerId !== '', 'Admin creates global_manager and viewer staff accounts');
$gmToken = loginUser('gm_limited', 'TempPass@123');

// Give the manager only rbac + limited users/students capabilities via explicit override.
$rSetGmPerms = httpReq('POST', '/api/rbac-policy/user', [
    'userId' => $gmId,
    'userPermissions' => [
        'rbac' => ['manage', 'configure'],
        'users' => ['view', 'create', 'edit'],
        'students' => ['view'],
    ],
], $rootToken);
assertTrue($rSetGmPerms['code'] === 200, 'Root assigns narrow user-specific permissions to manager', 'code=' . $rSetGmPerms['code'] . ' raw=' . substr((string)$rSetGmPerms['raw'], 0, 300));

$gmSelf = userRow('gm_limited');
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => $gmId, 'module' => 'students', 'action' => 'view', 'enabled' => true], $gmToken)['code'] === 403,
    'Non-root caller blocked from modifying own permissions'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => (userRow('admin')['id'] ?? 'admin'), 'module' => 'students', 'action' => 'view', 'enabled' => true], $gmToken)['code'] === 403,
    'Manager blocked from modifying Administrator permissions via toggle'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => $viewerId, 'module' => 'settings', 'action' => 'configure', 'enabled' => true], $gmToken)['code'] === 403,
    'Manager cannot grant a permission they do not hold (settings:configure)'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => $viewerId, 'module' => 'students', 'action' => 'delete', 'enabled' => true], $gmToken)['code'] === 403,
    'Manager cannot grant students:delete beyond own/global ceiling'
);
$rValidToggle = httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => $viewerId, 'module' => 'students', 'action' => 'view', 'enabled' => true], $gmToken);
assertTrue($rValidToggle['code'] === 200, 'Manager can grant a permission they hold to a subordinate viewer', 'code=' . $rValidToggle['code'] . ' raw=' . substr((string)$rValidToggle['raw'], 0, 300));

assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'role', 'role' => 'admin', 'module' => 'students', 'action' => 'view', 'enabled' => false], $gmToken)['code'] === 403,
    'Manager blocked from editing admin role policy'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'role', 'role' => 'global_manager', 'module' => 'students', 'action' => 'view', 'enabled' => false], $gmToken)['code'] === 403,
    'Manager blocked from editing global_manager role policy'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'role', 'role' => 'viewer', 'module' => 'settings', 'action' => 'configure', 'enabled' => true], $gmToken)['code'] === 403,
    'Manager cannot grant settings:configure to a role beyond own authority'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'role', 'role' => 'root', 'module' => 'students', 'action' => 'view', 'enabled' => true], $gmToken)['code'] === 403,
    'Root role cannot be edited via policy toggle'
);

$rUserMapOverride = httpReq('POST', '/api/rbac-policy/user', [
    'userId' => $viewerId,
    'userPermissions' => ['settings' => ['configure', 'view'], 'students' => ['view', 'delete'], 'rbac' => ['view']],
], $gmToken);
$savedViewerPerms = json_decode((string)(userRow('viewer_target')['userPermissionsJson'] ?? '{}'), true) ?: [];
assertTrue(
    $rUserMapOverride['code'] === 200 &&
    $savedViewerPerms === ['students' => ['view']],
    'Manager user permission map is filtered to caller-held permissions'
);

$rBulk = httpReq('POST', '/api/rbac-policy', [
    'granularMatrix' => [
        'admin' => ['students' => ['view', 'delete']],
        'viewer' => ['settings' => ['configure'], 'students' => ['view', 'delete'], 'attendance' => ['view']],
    ],
], $gmToken);
$viewerPolicyRow = $pdo->query("SELECT permissionsJson FROM rbac_policies WHERE institutionId = 'inst_default' AND role = 'viewer'")->fetch();
$viewerPolicyPerms = json_decode((string)($viewerPolicyRow['permissionsJson'] ?? '{}'), true) ?: [];
$adminPolicyRow = $pdo->query("SELECT permissionsJson FROM rbac_policies WHERE institutionId = 'inst_default' AND role = 'admin'")->fetch();
$adminPolicyPerms = json_decode((string)($adminPolicyRow['permissionsJson'] ?? 'null'), true);
assertTrue(
    $rBulk['code'] === 200 &&
    !isset($viewerPolicyPerms['settings']) &&
    !in_array('delete', $viewerPolicyPerms['students'] ?? [], true) &&
    in_array('view', $viewerPolicyPerms['students'] ?? [], true) &&
    in_array('view', $viewerPolicyPerms['attendance'] ?? [], true),
    'Bulk role matrix save clamps permissions to caller ceiling'
);
assertTrue(!is_array($adminPolicyPerms) || !in_array('delete', $adminPolicyPerms['students'] ?? [], true), 'Bulk role matrix save skips admin role for non-root caller');

assertTrue(
    createStaff($gmToken, ['name' => 'Bad Admin', 'username' => 'bad_admin', 'email' => 'bad.admin@example.com', 'role' => 'admin'])['code'] === 403,
    'Manager blocked from creating admin role'
);
assertTrue(
    createStaff($gmToken, ['name' => 'Bad Gm', 'username' => 'bad_gm', 'email' => 'bad.gm@example.com', 'role' => 'global_manager'])['code'] === 403,
    'Manager blocked from creating global_manager role'
);
assertTrue(
    httpReq('PUT', '/api/staff', ['id' => $viewerId, 'role' => 'branch_manager'], $gmToken)['code'] === 403,
    'Manager blocked from changing user roles via staff update'
);
assertTrue(
    createStaff($adminToken, ['name' => 'Bad Tenant Admin', 'username' => 'bad_ta', 'email' => 'bad.ta@example.com', 'role' => 'admin'])['code'] === 403,
    'Tenant admin blocked from creating another admin account'
);
assertTrue(
    httpReq('POST', '/api/rbac-policy/toggle', ['scopeType' => 'user', 'userId' => $rBetaAdmin['json']['id'] ?? '', 'module' => 'students', 'action' => 'view', 'enabled' => true], $adminToken)['code'] === 403,
    'Cross-tenant RBAC user toggle denied for tenant admin'
);

// ---------------------------------------------------------------------------
// 5. Member portal + linked payer enforcement + payment ownership
// ---------------------------------------------------------------------------
$rStuA = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Linked', 'lastName' => 'Member', 'phone' => '9800000001',
    'email' => 'linked.member@example.com', 'belt' => 'White Belt', 'monthlyFee' => 1000,
], $adminToken);
$stuAId = $rStuA['json']['studentId'] ?? '';
$rStuB = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Other', 'lastName' => 'Member', 'phone' => '9800000002',
    'email' => 'other.member@example.com', 'belt' => 'White Belt', 'monthlyFee' => 1000,
], $adminToken);
$stuBId = $rStuB['json']['studentId'] ?? '';
assertTrue($rStuA['code'] === 200 && $rStuB['code'] === 200 && $stuAId !== '' && $stuBId !== '', 'Admin creates two member-linked student records');

$rMemA = createStaff($adminToken, ['name' => 'Linked Member', 'username' => 'mem_linked', 'email' => 'linked.member@example.com', 'role' => 'member', 'linkedStudentId' => $stuAId]);
$rMemB = createStaff($adminToken, ['name' => 'Other Member', 'username' => 'mem_other', 'email' => 'other.member@example.com', 'role' => 'member', 'linkedStudentId' => $stuBId]);
$rMemU = createStaff($adminToken, ['name' => 'Unlinked Member', 'username' => 'mem_unlinked', 'email' => 'unlinked.member@example.com', 'role' => 'member']);
assertTrue($rMemA['code'] === 200 && $rMemB['code'] === 200 && $rMemU['code'] === 200, 'Admin creates linked and unlinked member accounts');
$mA = loginUser('mem_linked', 'TempPass@123');
$mB = loginUser('mem_other', 'TempPass@123');
$mU = loginUser('mem_unlinked', 'TempPass@123');

$roA = httpReq('GET', '/api/member/overview', null, $mA);
$roU = httpReq('GET', '/api/member/overview', null, $mU);
assertTrue($roA['code'] === 200 && ($roA['json']['profile']['memberCode'] ?? '') === $stuAId, 'Linked member overview returns own profile/student code');
assertTrue($roU['code'] === 200 && !empty($roU['json']['success']), 'Approved unlinked member can still open portal overview');
assertTrue(httpReq('POST', '/api/member/pay-online', ['amount' => 1000, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'X1'], $mU)['code'] === 403, 'Unlinked member cannot initiate payment (403)');
assertTrue(httpReq('POST', '/api/member/payments/initiate', ['amount' => 1000, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'X2'], $mU)['code'] === 403, 'Unlinked member cannot initiate payment order (403)');
assertTrue(httpReq('POST', '/api/member/partial-payment', ['amount' => 500, 'reason' => 'Need time'], $mU)['code'] === 403, 'Unlinked member cannot request partial payment (403)');
assertTrue(httpReq('GET', '/api/member/overview', null, $adminToken)['code'] === 403, 'Non-member staff blocked from member overview (403)');

$rPayOrder = httpReq('POST', '/api/member/payments/initiate', ['amount' => 1000, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'UTR-HARD-0001'], $mA);
$orderId = $rPayOrder['json']['orderId'] ?? '';
assertTrue($rPayOrder['code'] === 200 && ($rPayOrder['json']['status'] ?? '') === 'pending' && $orderId !== '', 'Linked member submits manual bank transfer order (pending verification)');
$rOtherVerify = httpReq('POST', '/api/member/payments/verify', ['orderId' => $orderId, 'transactionRef' => 'UTR-HARD-0001'], $mB);
assertTrue($rOtherVerify['code'] === 403, 'Another member cannot access or verify someone else\'s payment order (403)');
$rOwnVerify = httpReq('POST', '/api/member/payments/verify', ['orderId' => $orderId, 'transactionRef' => 'UTR-HARD-0001'], $mA);
assertTrue($rOwnVerify['code'] === 200 && ($rOwnVerify['json']['status'] ?? '') === 'pending', 'Order owner can re-attach UTR and stays pending for admin verification');

$rMemberDb = httpReq('GET', '/api/db', null, $mA);
assertTrue(
    $rMemberDb['code'] === 200 &&
    ($rMemberDb['json']['financials'] ?? []) === [] &&
    ($rMemberDb['json']['users'] ?? []) === [] &&
    !array_key_exists('test_api_token', $rMemberDb['json']['config'] ?? []) &&
    strpos((string)$rMemberDb['raw'], 'bankAccountNumber') === false,
    'Member /api/db payload is restricted to portal bootstrap without staff/finance/bank data'
);

// ---------------------------------------------------------------------------
// 6. Attendance, matHours corrections, notify & ID-card email recipient rules
// ---------------------------------------------------------------------------
$rStuAtt = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Attend', 'lastName' => 'Test', 'phone' => '9800000003',
    'email' => 'attend.test@example.com', 'belt' => 'White Belt', 'monthlyFee' => 1000,
], $adminToken);
$attStdId = $rStuAtt['json']['studentId'] ?? '';
$rStuNoEmail = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'NoEmail', 'lastName' => 'Test', 'phone' => '9800000004',
    'belt' => 'White Belt', 'monthlyFee' => 1000,
], $adminToken);
$noEmailStdId = $rStuNoEmail['json']['studentId'] ?? '';
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$rAttPost = httpReq('POST', '/api/attendance', ['studentId' => $attStdId, 'date' => $today, 'status' => 'present'], $adminToken);
$matAfterPost = (int)($pdo->query("SELECT matHours FROM students WHERE studentId = " . $pdo->quote($attStdId))->fetchColumn());
assertTrue($rAttPost['code'] === 200 && $matAfterPost === 1, 'Attendance POST today present increments matHours');
assertTrue(httpReq('POST', '/api/attendance', ['studentId' => $attStdId, 'date' => $today, 'status' => 'present'], $adminToken)['code'] === 409, 'Duplicate attendance POST rejected (409)');
$rAttPut = httpReq('PUT', '/api/attendance', ['studentId' => $attStdId, 'date' => $today, 'status' => 'absent', 'correctionReason' => 'Marked wrong'], $adminToken);
$attRow = $pdo->query("SELECT status FROM attendance WHERE studentId = " . $pdo->quote($attStdId) . " AND date = " . $pdo->quote($today))->fetch();
$matAfterPut = (int)($pdo->query("SELECT matHours FROM students WHERE studentId = " . $pdo->quote($attStdId))->fetchColumn());
assertTrue($rAttPut['code'] === 200 && ($attRow['status'] ?? '') === 'absent' && $matAfterPut === 0, 'Attendance PUT correction adjusts matHours delta and status');
assertTrue(httpReq('PUT', '/api/attendance', ['studentId' => $attStdId, 'date' => $tomorrow, 'status' => 'present'], $adminToken)['code'] === 404, 'Attendance PUT for missing record returns 404');

$rNotifyOk = httpReq('POST', '/api/attendance/notify', ['studentId' => $attStdId, 'targetEmail' => 'attacker@evil.example'], $adminToken);
$jobPayload = json_decode((string)$pdo->query("SELECT payloadJson FROM job_queue WHERE institutionId = 'inst_default' AND jobType = 'email' ORDER BY createdAt DESC LIMIT 1")->fetchColumn(), true) ?: [];
$jobTarget = $jobPayload['targetEmail'] ?? '';
assertTrue($rNotifyOk['code'] === 200 && $jobTarget === 'attend.test@example.com', 'Attendance notify ignores targetEmail override and uses stored student email', 'code=' . $rNotifyOk['code'] . ' target=' . $jobTarget . ' raw=' . substr((string)$rNotifyOk['raw'], 0, 200));
assertTrue(httpReq('POST', '/api/attendance/notify', ['studentId' => $noEmailStdId, 'targetEmail' => 'attacker@evil.example'], $adminToken)['code'] === 400, 'Attendance notify without stored student email is rejected (400)');

$rIdOk = httpReq('POST', '/api/students/idcard-email', ['studentId' => $attStdId, 'targetEmail' => 'attacker@evil.example'], $adminToken);
$idPayload = json_decode((string)$pdo->query("SELECT payloadJson FROM job_queue WHERE institutionId = 'inst_default' AND jobType = 'email' ORDER BY createdAt DESC LIMIT 1")->fetchColumn(), true) ?: [];
$idTarget = $idPayload['targetEmail'] ?? '';
assertTrue($rIdOk['code'] === 200 && $idTarget === 'attend.test@example.com', 'ID card email ignores arbitrary targetEmail and uses stored student email', 'code=' . $rIdOk['code'] . ' target=' . $idTarget . ' raw=' . substr((string)$rIdOk['raw'], 0, 200));
assertTrue(httpReq('POST', '/api/students/idcard-email', ['studentId' => $noEmailStdId, 'targetEmail' => 'attacker@evil.example'], $adminToken)['code'] === 400, 'ID card email without stored student email is rejected (400)');
assertTrue(httpReq('DELETE', '/api/students?id=' . urlencode($attStdId), null, $adminToken)['code'] === 403, 'Tenant admin cannot delete students via API (root-only)');

// ---------------------------------------------------------------------------
// 7. Admission & belt-exam approval level validation / progression
// ---------------------------------------------------------------------------
$rCfgEnable = httpReq('POST', '/api/admin/config', ['beltExamEnabled' => 'true', 'belt_exam_active' => '1'], $rootToken);
assertTrue($rCfgEnable['code'] === 200, 'Root enables belt exam portal for level tests');

$admCap = captchaPair();
$rAdmSubmit = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Level', 'lastName' => 'Candidate', 'parentName' => 'Parent',
    'email' => 'level.candidate@example.com', 'phone' => '9811122299',
    'govIdNumber' => '123456789012', 'branchId' => 'HQ',
] + $admCap);
$admId = $rAdmSubmit['json']['applicationId'] ?? '';
assertTrue($rAdmSubmit['code'] === 200 && $admId !== '', 'Public admission submits for level validation');
assertTrue(httpReq('POST', '/api/admissions/approve', ['admissionId' => $admId, 'assignedBelt' => 'Ultra Mythic Belt', 'monthlyFee' => 1000], $adminToken)['code'] === 422, 'Admission approval rejects invalid institution level (422)');
$rAdmApprove = httpReq('POST', '/api/admissions/approve', ['admissionId' => $admId, 'assignedBelt' => 'white belt', 'monthlyFee' => 1000], $adminToken);
$levelStd = $rAdmApprove['json']['student']['studentId'] ?? '';
assertTrue($rAdmApprove['code'] === 200 && $levelStd !== '' && ($rAdmApprove['json']['student']['belt'] ?? '') === 'White Belt', 'Admission approval canonicalizes valid level case-insensitively');
assertTrue(httpReq('POST', '/api/admissions/approve', ['admissionId' => $admId, 'assignedBelt' => 'White Belt'], $adminToken)['code'] === 409, 'Re-approving already approved admission rejected (409)');

$examCap = captchaPair();
$rExamSubmit = httpReq('POST', '/api/public/belt-exam', [
    'studentId' => $levelStd, 'targetBelt' => 'Yellow Belt',
] + $examCap);
$examId = $rExamSubmit['json']['examAppId'] ?? '';
assertTrue($rExamSubmit['code'] === 200 && $examId !== '', 'Public belt exam submission succeeds for valid target');
assertTrue(httpReq('POST', '/api/belt-exams/approve', ['examId' => $examId, 'targetBelt' => 'Unknown Belt'], $adminToken)['code'] === 422, 'Belt exam approval rejects invalid target level (422)');
assertTrue(httpReq('POST', '/api/belt-exams/approve', ['examId' => $examId, 'targetBelt' => 'White Belt'], $adminToken)['code'] === 422, 'Belt exam approval rejects non-advancing target level (422)');
$rExamApprove = httpReq('POST', '/api/belt-exams/approve', ['examId' => $examId], $adminToken);
$beltNow = $pdo->query("SELECT belt FROM students WHERE studentId = " . $pdo->quote($levelStd))->fetchColumn();
assertTrue($rExamApprove['code'] === 200 && $beltNow === 'Yellow Belt', 'Belt exam approval promotes to higher canonical level');
assertTrue(httpReq('POST', '/api/belt-exams/approve', ['examId' => $examId, 'targetBelt' => 'Orange Belt'], $adminToken)['code'] === 409, 'Re-approving already approved belt exam rejected (409)');

// ---------------------------------------------------------------------------
// 8. Workflows: ownership preservation, cross-tenant denial, branch rules
// ---------------------------------------------------------------------------
$rBetaWf = httpReq('POST', '/api/workflows', [
    'name' => 'Beta Original Workflow', 'triggerEvent' => 'admission_submitted', 'branchId' => 'BETA_N',
], $betaToken);
$wfBetaId = $rBetaWf['json']['id'] ?? '';
$wfBetaBefore = $pdo->query("SELECT * FROM automation_workflows WHERE id = " . $pdo->quote($wfBetaId))->fetch();
assertTrue($rBetaWf['code'] === 200 && !empty($wfBetaBefore), 'Beta tenant admin creates a workflow');
$rRootWfEdit = httpReq('POST', '/api/workflows', ['id' => $wfBetaId, 'name' => 'Root Edited Beta Workflow', 'triggerEvent' => 'admission_submitted', 'branchId' => 'BETA_N'], $rootToken);
$wfBetaAfter = $pdo->query("SELECT * FROM automation_workflows WHERE id = " . $pdo->quote($wfBetaId))->fetch();
assertTrue(
    $rRootWfEdit['code'] === 200 &&
    ($wfBetaAfter['institutionId'] ?? '') === 'inst_beta' &&
    ($wfBetaAfter['createdBy'] ?? '') === ($wfBetaBefore['createdBy'] ?? 'x') &&
    ($wfBetaAfter['createdAt'] ?? '') === ($wfBetaBefore['createdAt'] ?? 'x') &&
    ($wfBetaAfter['name'] ?? '') === 'Root Edited Beta Workflow',
    'Root editing foreign workflow preserves tenant ownership and createdAt/createdBy'
);
assertTrue(httpReq('POST', '/api/workflows', ['id' => $wfBetaId, 'name' => 'Hijack', 'triggerEvent' => 'admission_submitted', 'branchId' => 'HQ'], $adminToken)['code'] === 403, 'Tenant admin blocked from cross-tenant workflow modification');
httpReq('DELETE', '/api/workflows?id=' . urlencode($wfBetaId), null, $adminToken);
$wfStillThere = (int)$pdo->query("SELECT COUNT(*) FROM automation_workflows WHERE id = " . $pdo->quote($wfBetaId))->fetchColumn();
assertTrue($wfStillThere === 1, 'Cross-tenant workflow DELETE is scoped and does not remove foreign tenant row');

// Give viewer_target workflows:configure so branch rule is evaluated.
httpReq('POST', '/api/rbac-policy/user', [
    'userId' => $viewerId,
    'userPermissions' => ['workflows' => ['view', 'configure', 'delete'], 'rbac' => ['manage', 'configure']],
], $rootToken);
assertTrue(httpReq('POST', '/api/workflows', ['name' => 'All Branch Rogue', 'triggerEvent' => 'admission_submitted', 'branchId' => 'all'], $viewerToken)['code'] === 403, 'Non-management role cannot create branchId=all workflow (403)');

// ---------------------------------------------------------------------------
// 9. WhatsApp secret masking & preservation, backup redaction, retention
// ---------------------------------------------------------------------------
$rWaSave = httpReq('POST', '/api/whatsapp/config', [
    'provider' => 'meta_cloud_api', 'phoneNumberId' => '123456', 'to preserve' => 'x',
    'apiToken' => 'wa_real_secret_token', 'webhookVerifyToken' => 'wa_real_verify_token', 'senderName' => 'OxyFit',
], $adminToken);
$rWaGet = httpReq('GET', '/api/whatsapp/config', null, $adminToken);
$waCfg = $rWaGet['json']['config'] ?? [];
assertTrue(
    $rWaSave['code'] === 200 && $rWaGet['code'] === 200 &&
    ($waCfg['apiToken'] ?? '') === '••••••••' && ($waCfg['webhookVerifyToken'] ?? '') === '••••••••' &&
    strpos((string)$rWaGet['raw'], 'wa_real_secret_token') === false,
    'WhatsApp config GET masks API and webhook tokens'
);
$rWaResave = httpReq('POST', '/api/whatsapp/config', [
    'provider' => 'meta_cloud_api', 'phoneNumberId' => '123456',
    'apiToken' => '••••••••', 'webhookVerifyToken' => '••••••••', 'senderName' => 'OxyFit Updated',
], $adminToken);
$waStoredEnc = (string)$pdo->query("SELECT apiToken FROM whatsapp_configs WHERE institutionId = 'inst_default' LIMIT 1")->fetchColumn();
$waStoredWebhook = (string)$pdo->query("SELECT webhookVerifyToken FROM whatsapp_configs WHERE institutionId = 'inst_default' LIMIT 1")->fetchColumn();
assertTrue($rWaResave['code'] === 200 && $waStoredWebhook === 'wa_real_verify_token', 'WhatsApp config re-save preserves stored webhook token when masked value submitted');

$rRetentionGm = httpReq('POST', '/api/system-logs/retention', ['retentionDays' => 30], $gmToken);
$rRetentionAdmin = httpReq('POST', '/api/system-logs/retention', ['retentionDays' => 45], $adminToken);
$rRetentionRoot = httpReq('POST', '/api/system-logs/retention', ['retentionDays' => 60], $rootToken);
assertTrue($rRetentionGm['code'] === 403, 'Retention update denied without audit_logs:manage (403)');
assertTrue($rRetentionAdmin['code'] === 200 && $rRetentionRoot['code'] === 200, 'Retention update allowed for tenant admin and root');

$rBackupAdmin = httpReq('GET', '/api/admin/backup?format=json', null, $adminToken);
assertTrue($rBackupAdmin['code'] === 403, 'Tenant admin blocked from full platform backup (403)');
$rBackupJson = httpReq('GET', '/api/admin/backup?format=json', null, $rootToken);
$rBackupCsv = httpReq('GET', '/api/admin/backup?format=csv', null, $rootToken);
assertTrue(
    $rBackupJson['code'] === 200 && $rBackupCsv['code'] === 200 &&
    strpos((string)$rBackupJson['raw'], '[REDACTED]') !== false &&
    strpos((string)$rBackupJson['raw'], 'backup_secret_123') === false &&
    strpos((string)$rBackupCsv['raw'], 'backup_secret_123') === false &&
    strpos((string)$rBackupCsv['raw'], 'wa_real_secret_token') === false,
    'Backup JSON/CSV exports redact secret config and secret columns'
);

// ---------------------------------------------------------------------------
// 10. Captcha pruning/rate limit & password reset ambiguity behavior
// ---------------------------------------------------------------------------
$pdo->prepare("INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('captcha_expired_test', ?)")->execute([json_encode(['ans' => 3, 'exp' => time() - 60])]);
$rCap = httpReq('GET', '/api/public/captcha');
$expiredLeft = (int)$pdo->query("SELECT COUNT(*) FROM config WHERE `key` = 'captcha_expired_test'")->fetchColumn();
assertTrue($rCap['code'] === 200 && $expiredLeft === 0, 'Captcha generation prunes expired captcha rows');
$pdo->prepare("INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES ('public_captcha:127.0.0.1', 60, ?)")->execute([time()]);
$rCapLimited = httpReq('GET', '/api/public/captcha');
$pdo->exec("DELETE FROM rate_limits WHERE rateKey = 'public_captcha:127.0.0.1'");
assertTrue($rCapLimited['code'] === 429, 'Captcha endpoint rate-limits excessive requests (429)');

$rResetNoCap = httpReq('POST', '/api/auth/request-reset', ['identifier' => 'admin']);
assertTrue($rResetNoCap['code'] === 400, 'Password reset request requires valid captcha (400)');

// Create ambiguous cross-tenant email: copy beta_admin row with new id/username/email matching inst_default admin? Use same email on two tenants.
$betaAdminRow = userRow('beta_admin');
$pdo->prepare("UPDATE users SET email = 'shared.reset@example.com' WHERE id = ?")->execute([$betaAdminRow['id']]);
$rAmbUser = createStaff($adminToken, ['name' => 'Shared Reset', 'username' => 'shared_reset', 'email' => 'shared.reset@example.com', 'role' => 'viewer']);
$ambUserId = $rAmbUser['json']['id'] ?? '';
$beforeTokens = (int)$pdo->query("SELECT COUNT(*) FROM password_resets")->fetchColumn();
$rAmbReset = httpReq('POST', '/api/auth/request-reset', ['identifier' => 'shared.reset@example.com'] + captchaPair());
$afterTokens = (int)$pdo->query("SELECT COUNT(*) FROM password_resets")->fetchColumn();
assertTrue(
    $rAmbReset['code'] === 200 && ($rAmbReset['json']['message'] ?? '') === 'If an account with that information exists and has a valid email on file, a password reset link has been sent.' && $afterTokens === $beforeTokens,
    'Ambiguous cross-tenant reset identifier returns generic response and creates no token'
);

// ---------------------------------------------------------------------------
// 11. Origin/CORS matching
// ---------------------------------------------------------------------------
$rCorsSame = httpReq('GET', '/api/version', null, null, ['Origin: ' . $baseUrl]);
$rCorsEvil = httpReq('GET', '/api/version', null, null, ['Origin: http://evil.example']);
assertTrue(headerValue($rCorsSame['headers'], 'Access-Control-Allow-Origin') === $baseUrl, 'CORS reflects exact same-origin scheme+host+port');
assertTrue(headerValue($rCorsEvil['headers'], 'Access-Control-Allow-Origin') === '', 'CORS does not reflect untrusted Origin');
$rCorsPort = httpReq('GET', '/api/version', null, null, ['Origin: http://127.0.0.1:1']);
assertTrue(headerValue($rCorsPort['headers'], 'Access-Control-Allow-Origin') === '', 'CORS rejects mismatched port on same host');

// ---------------------------------------------------------------------------
// 12. Direct unit checks of pure helpers
// ---------------------------------------------------------------------------
require_once $rootDir . '/includes/auth.php';
require_once $rootDir . '/includes/business_categories.php';
require_once $rootDir . '/includes/services/oidc.php';
require_once $rootDir . '/includes/services/payments.php';
require_once $rootDir . '/api/routes/comms_admin.php';
require_once $rootDir . '/includes/services/partial_payments.php';

// Origin matching helper
$_SERVER['HTTP_HOST'] = 'example.com';
unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
assertTrue(oxyfitRequestOriginMatches('http://example.com'), 'Origin helper matches same host/scheme/port');
assertTrue(oxyfitRequestOriginMatches('http://example.com:80'), 'Origin helper treats explicit default port as match');
assertTrue(!oxyfitRequestOriginMatches('http://example.com:8080'), 'Origin helper rejects mismatched port');
assertTrue(!oxyfitRequestOriginMatches('https://example.com'), 'Origin helper rejects scheme mismatch');
assertTrue(!oxyfitRequestOriginMatches('http://example.com.evil.com'), 'Origin helper rejects host suffix attacks');
assertTrue(!oxyfitRequestOriginMatches('http://user@example.com'), 'Origin helper rejects userinfo');
assertTrue(!oxyfitRequestOriginMatches('ftp://example.com'), 'Origin helper rejects non-http(s) scheme');
$_SERVER['HTTP_HOST'] = 'example.com:8080';
assertTrue(oxyfitRequestOriginMatches('http://example.com:8080') && !oxyfitRequestOriginMatches('http://example.com'), 'Origin helper respects non-default Host port');
unset($_SERVER['HTTP_HOST']);

// Rich email HTML sanitization
$dirty = '<p>Hello <strong>Team</strong></p><script>alert(1)</script><a href="javascript:alert(2)" onclick="evil()">x</a><iframe src="https://evil.example"></iframe><a href="https://oxyfit.example/ok">ok</a><img src="data:image/png;base64,iVBORw0KGgo=" onerror="x()">';
$clean = sanitizeRichEmailHtml($dirty);
assertTrue(stripos($clean, '<script') === false && stripos($clean, 'onclick') === false && stripos($clean, 'javascript:') === false && stripos($clean, '<iframe') === false && stripos($clean, 'onerror') === false, 'sanitizeRichEmailHtml strips scripts, handlers, javascript URLs and iframes');
assertTrue(strpos($clean, 'https://oxyfit.example/ok') !== false && strpos($clean, '<strong>Team</strong>') !== false, 'sanitizeRichEmailHtml preserves safe markup/links');

// Document validation
$png1x1 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
$vGoodPng = validateUploadedFileData($png1x1, 5242880, ['image/png']);
$vSpoofPng = validateUploadedFileData('data:image/png;base64,' . base64_encode('<script>alert(1)</script>'), 5242880, ['image/png']);
$vGoodUrl = validateUploadedFileData('https://example.com/files/doc.pdf', 5242880, ['application/pdf']);
$vBadUrl = validateUploadedFileData('javascript:alert(1)', 5242880, ['image/png']);
$vLocalUrl = validateUploadedFileData('http://127.0.0.1/doc.pdf', 5242880, ['application/pdf']);
assertTrue(!empty($vGoodPng['valid']) && ($vGoodPng['mime'] ?? '') === 'image/png', 'validateUploadedFileData accepts magic-byte-verified PNG');
assertTrue(empty($vSpoofPng['valid']), 'validateUploadedFileData rejects spoofed PNG payload');
assertTrue(!empty($vGoodUrl['valid']) && empty($vBadUrl['valid']) && empty($vLocalUrl['valid']), 'validateUploadedFileData enforces URL scheme/public host/file extension');
$docNorm = oxyfitNormalizeDocumentList([['id' => 'doc_1', 'name' => 'Aadhaar<script>.png', 'data' => $png1x1]], 5);
$docBad = oxyfitNormalizeDocumentList([['id' => 'doc_2', 'name' => 'Bad', 'data' => 'data:image/png;base64,' . base64_encode('not an image')]], 5);
assertTrue(!empty($docNorm['ok']) && count($docNorm['documents'] ?? []) === 1 && strpos((string)($docNorm['documents'][0]['name'] ?? ''), '<') === false && empty($docBad['ok']), 'oxyfitNormalizeDocumentList sanitizes names and rejects invalid docs');

// Permission map filtering / clamping
$caller = ['role' => 'admin', 'userPermissions' => ['students' => ['view'], 'rbac' => ['manage']]];
$filtered = oxyfitFilterPermissionMapForCaller(['students' => ['view', 'delete'], 'settings' => ['configure']], $caller);
assertTrue($filtered === ['students' => ['view']], 'oxyfitFilterPermissionMapForCaller filters to caller-held permissions');
$clamped = clampTenantRolePermissions(['students' => ['view', 'delete'], 'extra' => ['view']], ['students' => ['view'], 'settings' => ['view']]);
assertTrue($clamped === ['students' => ['view']], 'clampTenantRolePermissions enforces root ceiling');

// Institution level helpers
$levels = oxyfitInstitutionLevelOptions($pdo, 'inst_default');
assertTrue(in_array('White Belt', $levels, true) && in_array('Black Belt 1st Dan', $levels, true), 'Institution level options include extended martial-arts belts');
assertTrue(oxyfitCanonicalMemberLevel($pdo, 'inst_default', 'yellow belt') === 'Yellow Belt', 'Canonical member level resolves case-insensitively');
assertTrue(oxyfitCanonicalMemberLevel($pdo, 'inst_default', 'Super Saiyan Belt') === null, 'Canonical member level rejects unknown levels');

// Nested transaction savepoints
$pdo->prepare("DELETE FROM config WHERE `key` IN ('sp_outer_test','sp_inner_test')")->execute();
dbRunInTransaction(function (PDO $tx) {
    $tx->prepare("INSERT INTO config (`key`, `value`) VALUES ('sp_outer_test', 'outer')")->execute();
    try {
        dbRunInTransaction(function (PDO $tx2) {
            $tx2->prepare("INSERT INTO config (`key`, `value`) VALUES ('sp_inner_test', 'inner')")->execute();
            throw new RuntimeException('inner failure');
        });
    } catch (Throwable $e) {
    }
    $tx->prepare("INSERT INTO config (`key`, `value`) VALUES ('sp_outer_after', 'ok')")->execute();
});
$spOuter = $pdo->query("SELECT `value` FROM config WHERE `key` = 'sp_outer_test'")->fetchColumn();
$spInner = (int)$pdo->query("SELECT COUNT(*) FROM config WHERE `key` = 'sp_inner_test'")->fetchColumn();
$spAfter = $pdo->query("SELECT `value` FROM config WHERE `key` = 'sp_outer_after'")->fetchColumn();
assertTrue($spOuter === 'outer' && $spInner === 0 && $spAfter === 'ok', 'Nested dbRunInTransaction uses savepoints and keeps outer transaction usable');
$pdo->prepare("DELETE FROM config WHERE `key` IN ('sp_outer_test','sp_outer_after','sp_inner_test')")->execute();

// OIDC fail-closed verification
function b64uTestEncode($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function makeJwtTest(array $header, array $payload, string $sig = ''): string {
    return b64uTestEncode(json_encode($header)) . '.' . b64uTestEncode(json_encode($payload)) . '.' . b64uTestEncode($sig);
}
$iss = 'https://idp.example.com';
$provider = ['issuer' => $iss, 'clientId' => 'client-123'];
$discovery = ['issuer' => $iss, 'jwks_uri' => 'https://idp.example.com/jwks.json'];
$validClaims = ['iss' => $iss, 'aud' => 'client-123', 'exp' => time() + 300, 'nonce' => 'n-1', 'email_verified' => true, 'sub' => 's1', 'email' => 'x@example.com'];
assertTrue(oidcVerifyIdToken('not-a-jwt', $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects malformed JWT');
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'none'], $validClaims), $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects alg=none');
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'RS256'], array_merge($validClaims, ['nonce' => 'wrong'])), $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects nonce mismatch');
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'RS256'], array_merge($validClaims, ['exp' => time() - 60])), $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects expired token');
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'RS256'], array_merge($validClaims, ['email_verified' => false])), $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects unverified email');
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'RS256'], array_merge($validClaims, ['iss' => 'https://evil.example.com'])), $provider, $discovery, 'n-1') === null, 'OIDC verifier rejects issuer mismatch');
$httpDiscovery = ['issuer' => $iss, 'jwks_uri' => 'http://idp.example.com/jwks.json'];
assertTrue(oidcVerifyIdToken(makeJwtTest(['alg' => 'RS256'], $validClaims), $provider, $httpDiscovery, 'n-1') === null, 'OIDC verifier rejects non-HTTPS JWKS URI');

// OIDC account resolution / linking / provisioning
$rootRow = $pdo->query("SELECT * FROM users WHERE LOWER(role) IN ('root','super_admin') LIMIT 1")->fetch();
if ($rootRow) {
    $pdo->prepare("UPDATE users SET email = 'oidc.root@example.com' WHERE id = ?")->execute([$rootRow['id']]);
}
$rOidcRoot = oidcResolveOrProvisionUser($pdo, ['email' => 'oidc.root@example.com', 'sub' => 'root-sub', 'email_verified' => true, 'name' => 'Root'], $iss);
assertTrue(empty($rOidcRoot['success']), 'OIDC never links or signs in ROOT accounts');
$rLinkUser = createStaff($adminToken, ['name' => 'OIDC Link', 'username' => 'oidc_link', 'email' => 'oidc.link@example.com', 'role' => 'receptionist']);
$linkId = $rLinkUser['json']['id'] ?? '';
$rOidcLink = oidcResolveOrProvisionUser($pdo, ['email' => 'oidc.link@example.com', 'sub' => 'link-sub-1', 'email_verified' => true, 'name' => 'OIDC Link'], $iss);
$rOidcBound = oidcResolveOrProvisionUser($pdo, ['email' => 'changed.email@example.com', 'sub' => 'link-sub-1', 'email_verified' => true, 'name' => 'OIDC Link'], $iss);
$rOidcConflict = oidcResolveOrProvisionUser($pdo, ['email' => 'oidc.link@example.com', 'sub' => 'different-sub', 'email_verified' => true, 'name' => 'OIDC Link'], $iss);
assertTrue(!empty($rOidcLink['success']) && ($rOidcLink['user']['id'] ?? '') === $linkId && !empty($rOidcBound['success']) && ($rOidcBound['user']['id'] ?? '') === $linkId, 'OIDC links existing non-root by verified email then resolves by issuer+subject');
assertTrue(empty($rOidcConflict['success']), 'OIDC rejects email already bound to a different subject');
$rOidcNew = oidcResolveOrProvisionUser($pdo, ['email' => 'brand.new.oidc@example.com', 'sub' => 'new-sub-9', 'email_verified' => true, 'name' => 'New OIDC'], $iss);
$newOidcRow = $rOidcNew['user']['id'] ?? '';
if ($newOidcRow !== '') {
    $stNew = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stNew->execute([$newOidcRow]);
    $newOidcRow = $stNew->fetch();
}
assertTrue(!empty($rOidcNew['success']) && is_array($newOidcRow) && ($newOidcRow['role'] ?? '') === 'member' && ($newOidcRow['approvalStatus'] ?? '') === 'pending' && ($newOidcRow['oauthSubject'] ?? '') === 'new-sub-9', 'OIDC self-provisions new users as pending members');
assertTrue(empty(oidcResolveOrProvisionUser($pdo, ['email' => 'unverified@example.com', 'sub' => 'u1', 'email_verified' => false], $iss)['success']), 'OIDC rejects unverified email at resolution');
assertTrue(empty(oidcResolveOrProvisionUser($pdo, ['email' => 'x@example.com', 'sub' => ''], $iss)['success']), 'OIDC rejects missing subject/issuer claims');

// Payment order completion amount/currency enforcement & idempotency
$orderBase = [
    'provider' => 'razorpay',
    'orderAmount' => 1500,
    'finalPaid' => 1500,
    'institutionId' => 'inst_default',
    'branchId' => 'HQ',
    'studentId' => $stuAId,
    'studentName' => 'Linked Member',
    'createdBy' => 'test',
];
$errMissing = '';
$appDb = getDB();
$ord1 = oxyfitCreatePaymentOrder($appDb, $orderBase);
try { oxyfitCompletePaymentOrder($appDb, $ord1, ['currency' => 'INR', 'transactionId' => 'pay_missing']); } catch (Throwable $e) { $errMissing = $e->getMessage(); }
assertTrue($errMissing === 'Gateway confirmation did not include a verified payment amount.', 'Payment completion rejects missing verified amount');
$errAmount = '';
try { oxyfitCompletePaymentOrder($appDb, $ord1, ['amountMinor' => 100, 'currency' => 'INR', 'transactionId' => 'pay_bad']); } catch (Throwable $e) { $errAmount = $e->getMessage(); }
assertTrue($errAmount === 'Gateway-confirmed amount does not match the payment order.', 'Payment completion rejects mismatched amount');
$errCurr = '';
try { oxyfitCompletePaymentOrder($appDb, $ord1, ['amountMinor' => 150000, 'currency' => 'USD', 'transactionId' => 'pay_cur']); } catch (Throwable $e) { $errCurr = $e->getMessage(); }
assertTrue($errCurr === 'Gateway-confirmed currency does not match the payment order.', 'Payment completion rejects mismatched currency');
$ord1Fresh = oxyfitGetPaymentOrder($appDb, $ord1['id']);
$comp1 = oxyfitCompletePaymentOrder($appDb, $ord1Fresh, ['amountMinor' => 150000, 'currency' => 'INR', 'transactionId' => 'pay_good_1']);
$comp2 = oxyfitCompletePaymentOrder($appDb, oxyfitGetPaymentOrder($appDb, $ord1['id']), ['amountMinor' => 150000, 'currency' => 'INR', 'transactionId' => 'pay_good_1']);
assertTrue(empty($comp1['alreadyRecorded']) && ($comp1['status'] ?? '') === 'paid' && !empty($comp1['invoiceId']) && !empty($comp2['alreadyRecorded']), 'Payment completion enforces matching amount, records invoice once and is idempotent');

// Backup row redaction helper
$redRow = oxyfitRedactBackupRow('users', ['id' => 'u1', 'name' => 'A', 'password' => '$2y$hash', 'email' => 'a@b.c']);
$redCfg = oxyfitRedactBackupRow('config', ['key' => 'paymentGatewayKeySecret', 'value' => 'topsecret']);
$redCfgSafe = oxyfitRedactBackupRow('config', ['key' => 'appTitle', 'value' => 'OxyFit']);
$redWa = oxyfitRedactBackupRow('whatsapp_configs', ['id' => 'w1', 'apiToken' => 'tok', 'webhookVerifyToken' => 'wtok']);
assertTrue(($redRow['password'] ?? '') === '[REDACTED]' && ($redRow['name'] ?? '') === 'A', 'Backup redaction masks password columns only');
assertTrue(($redCfg['value'] ?? '') === '[REDACTED]' && ($redCfgSafe['value'] ?? '') === 'OxyFit' && ($redWa['apiToken'] ?? '') === '[REDACTED]' && ($redWa['webhookVerifyToken'] ?? '') === '[REDACTED]', 'Backup redaction handles config keys and token columns');
assertTrue(maskSecretValue('abc') === '••••••••' && maskSecretValue('') === '', 'maskSecretValue returns masked placeholder only for non-empty secrets');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

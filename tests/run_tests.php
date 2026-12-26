<?php
// OxyFit - Comprehensive Automated Integration & Security Test Suite
// Tests Authentication, RBAC, Multi-Branch Isolation, Financial Ledger, Attendance, Applications, Exports & Health.

error_reporting(E_ALL);
ini_set('display_errors', '1');

$testDbFile = '/tmp/oxyfit_test_' . uniqid() . '.sqlite';
$testRootPass = 'RootTest#' . bin2hex(random_bytes(4));
$testAdminPass = 'AdminTest#' . bin2hex(random_bytes(4));
putenv("DB_DRIVER=sqlite");
putenv("SQLITE_FILE={$testDbFile}");
putenv("OXYFIT_ENV=test");
putenv("OXYFIT_ROOT_PASSWORD={$testRootPass}");
putenv("OXYFIT_ADMIN_PASSWORD={$testAdminPass}");
$_ENV['OXYFIT_ENV'] = 'test';
$_ENV['OXYFIT_ROOT_PASSWORD'] = $testRootPass;
$_ENV['OXYFIT_ADMIN_PASSWORD'] = $testAdminPass;

$port = random_int(18000, 29000);
$baseUrl = "http://127.0.0.1:{$port}";
$rootDir = realpath(__DIR__ . '/..');

// Start PHP built-in server in background
$cmd = sprintf(
    'DB_DRIVER=sqlite SQLITE_FILE=%s JSON_DB_FILE=/tmp/oxyfit_no_json.json OXYFIT_ENV=test OXYFIT_ROOT_PASSWORD=%s OXYFIT_ADMIN_PASSWORD=%s php -S 127.0.0.1:%d -t %s %s > /tmp/oxyfit_test_server.log 2>&1 & echo $!',
    escapeshellarg($testDbFile),
    escapeshellarg($testRootPass),
    escapeshellarg($testAdminPass),
    $port,
    escapeshellarg($rootDir),
    escapeshellarg($rootDir . '/router.php')
);
$pid = trim((string)shell_exec($cmd));

register_shutdown_function(function () use ($pid, $testDbFile) {
    if ($pid && is_numeric($pid)) {
        @exec("kill {$pid} 2>/dev/null");
    }
    @unlink($testDbFile);
    @unlink($testDbFile . '-wal');
    @unlink($testDbFile . '-shm');
});

// Wait for server readiness
$ready = false;
for ($i = 0; $i < 30; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}

if (!$ready) {
    fwrite(STDERR, "Failed to start local PHP test server on {$baseUrl}\n");
    fwrite(STDERR, @file_get_contents('/tmp/oxyfit_test_server.log') . "\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function httpReq($method, $path, $body = null, $token = null, $extraHeaders = []) {
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $headers = ['Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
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
        CURLOPT_TIMEOUT => 10
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    }
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $json = json_decode((string)$raw, true);
    if ($method === 'POST' && $path === '/api/staff' && $code === 200 && !empty($json['id']) && empty($GLOBALS['keepFirstLoginFlag'])) {
        // Stand-in for the new user completing their forced first-login password change.
        global $testDbFile;
        (new PDO('sqlite:' . $testDbFile))->prepare("UPDATE users SET mustChangePassword = 0 WHERE id = ?")->execute([$json['id']]);
    }
    return ['code' => $code, 'raw' => $raw, 'json' => $json, 'err' => $err];
}

function assertTrue($cond, $name, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail ? " -> {$detail}" : '') . "\n";
    }
}

echo "=== Running OxyFit Automated Test Suite ===\n";

// 1. Public Routes & HTML Portals
$expectedAppVersion = trim((string)@file_get_contents($rootDir . '/version.txt')) ?: '0.0.0';
$r = httpReq('GET', '/api/version');
assertTrue(
    $r['code'] === 200 && !empty($r['json']['buildId']) && ($r['json']['version'] ?? '') === $expectedAppVersion,
    'Public /api/version returns buildId and central version ' . $expectedAppVersion
);

$r = httpReq('GET', '/api/public/form-config');
assertTrue($r['code'] === 200 && !empty($r['json']['branches']), 'Public /api/public/form-config returns active branches');

$rAdmHtml = httpReq('GET', '/admission');
assertTrue($rAdmHtml['code'] === 200 && (strpos($rAdmHtml['raw'], 'Join OxyFit') !== false || strpos($rAdmHtml['raw'], 'Join <span data-pb-name>') !== false), 'Public /admission page renders cleanly');

// Default martial_arts category enables exams; gym/yoga categories keep the portal gated off.
$rExamHtml = httpReq('GET', '/belt-exam');
$beltStartsEnabled = (($r['json']['beltExamEnabled'] ?? false) === true);
assertTrue(
    ($beltStartsEnabled && $rExamHtml['code'] === 200) || (!$beltStartsEnabled && $rExamHtml['code'] === 403),
    'Belt Exam Portal gate matches form-config (enabled portal 200 / disabled portal 403)'
);

// 2. Authentication Security & Root vs Default Admin Provisioning
$rBad = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => 'admin']);
assertTrue($rBad['code'] === 401, 'Hardcoded legacy admin/admin password bypass is blocked (401)');

$rRootLogin = httpReq('POST', '/api/login', ['username' => 'root', 'password' => $testRootPass]);
assertTrue($rRootLogin['code'] === 200 && !empty($rRootLogin['json']['token']) && !empty($rRootLogin['json']['user']['isRootUser']), 'Root Core Administrator login succeeds and issues token');
$rootToken = $rRootLogin['json']['token'];

$rLogin = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $testAdminPass]);
assertTrue($rLogin['code'] === 200 && !empty($rLogin['json']['token']) && empty($rLogin['json']['user']['isRootUser']), 'Reserved Default Admin login succeeds as tenant-scoped admin (not Root)');
assertTrue(!isset($rLogin['json']['user']['password']), 'Login response strips password hash');
$adminToken = $rLogin['json']['token'];

// Verify /api/db strips password hashes AND hides Root from Admin
$rDb = httpReq('GET', '/api/db', null, $adminToken);
$dbUsernames = array_column($rDb['json']['users'] ?? [], 'username');
assertTrue($rDb['code'] === 200 && isset($rDb['json']['users'][0]) && !isset($rDb['json']['users'][0]['password']), '/api/db never leaks user password hashes');
assertTrue(!in_array('root', $dbUsernames, true) && in_array('admin', $dbUsernames, true), 'Root account is completely hidden from Default Admin user listings');

// Verify reserved core account uniqueness & immutability
$rDupRoot = httpReq('POST', '/api/staff', ['name' => 'Fake Root', 'username' => 'root', 'email' => 'x@oxyfit.test', 'password' => 'Pass@1234', 'role' => 'manager', 'branchId' => 'HQ'], $rootToken);
assertTrue($rDupRoot['code'] === 403, 'Duplicate root username creation is blocked (403)');

$rDupAdmin = httpReq('POST', '/api/staff', ['name' => 'Fake Admin', 'username' => 'admin', 'email' => 'y@oxyfit.test', 'password' => 'Pass@1234', 'role' => 'manager', 'branchId' => 'HQ'], $rootToken);
assertTrue($rDupAdmin['code'] === 403, 'Duplicate reserved admin username creation is blocked (403)');

$rDelAdmin = httpReq('POST', '/api/staff/delete', ['staffId' => 'admin'], $rootToken);
assertTrue($rDelAdmin['code'] === 403, 'Deleting reserved default admin account is blocked (403)');

// Verify Root is hidden in /api/staff & /api/users/activity & cannot be modified by Admin
$rStaffListByAdmin = httpReq('GET', '/api/staff', null, $adminToken);
$staffUsernames = array_column($rStaffListByAdmin['json']['users'] ?? [], 'username');
assertTrue(!in_array('root', $staffUsernames, true), 'Root account hidden from /api/staff for Admin');

$rAdminTouchRoot = httpReq('POST', '/api/rbac-policy/user', ['userId' => 'root_0', 'userPermissions' => ['students' => []]], $adminToken);
assertTrue($rAdminTouchRoot['code'] === 403, 'Admin blocked (403) from modifying Root permissions');

// 3. Multi-Branch Setup (Root-Only Create) & RBAC User Creation
$rAdminBrBlock = httpReq('POST', '/api/branches', ['name' => 'Rogue Branch', 'code' => 'ROGUE', 'city' => 'Delhi'], $adminToken);
assertTrue($rAdminBrBlock['code'] === 403, 'Default Admin is disabled (403) from creating branches');

$rBr1 = httpReq('POST', '/api/branches', ['institutionId' => 'inst_default', 'name' => 'North Dojo', 'code' => 'NORTH', 'city' => 'Delhi'], $rootToken);
assertTrue($rBr1['code'] === 200 && !empty($rBr1['json']['success']), 'Root creates NORTH branch cleanly');

$rBr2 = httpReq('POST', '/api/branches', ['institutionId' => 'inst_default', 'name' => 'South Dojo', 'code' => 'SOUTH', 'city' => 'Pune'], $rootToken);
assertTrue($rBr2['code'] === 200 && !empty($rBr2['json']['success']), 'Root creates SOUTH branch cleanly');

$rRemovedBranchAdmin = httpReq('POST', '/api/staff', [
    'name' => 'Legacy Branch Admin',
    'username' => 'legacy_ba',
    'email' => 'ba@oxyfit.test',
    'password' => 'Pass@123',
    'role' => 'branch_admin',
    'branchId' => 'NORTH'
], $adminToken);
assertTrue($rRemovedBranchAdmin['code'] === 400, 'Removed branch_admin role is rejected (400)');

$rStaff1 = httpReq('POST', '/api/staff', [
    'name' => 'North Branch Manager',
    'username' => 'north_mgr',
    'email' => 'north@oxyfit.test',
    'password' => 'North@123',
    'role' => 'branch_manager',
    'branchId' => 'NORTH',
    'monthlySalary' => 30000
], $adminToken);
assertTrue($rStaff1['code'] === 200 && !empty($rStaff1['json']['staffId']), 'Create NORTH branch_manager user succeeds');

$rStaff2 = httpReq('POST', '/api/staff', [
    'name' => 'North Viewer',
    'username' => 'north_viewer',
    'email' => 'viewer@oxyfit.test',
    'password' => 'Viewer@123',
    'role' => 'viewer',
    'branchId' => 'NORTH'
], $adminToken);
assertTrue($rStaff2['code'] === 200 && !empty($rStaff2['json']['staffId']), 'Create NORTH viewer user succeeds');

$northToken = httpReq('POST', '/api/login', ['username' => 'north_mgr', 'password' => 'North@123'])['json']['token'] ?? '';
$viewerToken = httpReq('POST', '/api/login', ['username' => 'north_viewer', 'password' => 'Viewer@123'])['json']['token'] ?? '';
assertTrue($northToken !== '' && $viewerToken !== '', 'Both branch_manager and viewer can authenticate');

$GLOBALS['keepFirstLoginFlag'] = true;
$rFirst = httpReq('POST', '/api/staff', [
    'name' => 'First Login Desk', 'username' => 'first_login_desk', 'email' => 'firstdesk@oxyfit.test',
    'password' => 'Desk@1234', 'role' => 'receptionist', 'branchId' => 'NORTH'
], $adminToken);
$GLOBALS['keepFirstLoginFlag'] = false;
$rFirstLogin = httpReq('POST', '/api/login', ['username' => 'first_login_desk', 'password' => 'Desk@1234']);
$firstTok = $rFirstLogin['json']['token'] ?? '';
$rFirstBlocked = httpReq('POST', '/api/enquiries', ['name' => 'Blocked Lead', 'phone' => '9000000001'], $firstTok);
$rFirstRotate = httpReq('POST', '/api/auth/change-password', ['currentPassword' => 'Desk@1234', 'newPassword' => 'Desk!Rotated2026'], $firstTok);
$rFirstRelogin = httpReq('POST', '/api/login', ['username' => 'first_login_desk', 'password' => 'Desk!Rotated2026']);
assertTrue(
    $rFirst['code'] === 200 && !empty($rFirstLogin['json']['user']['mustChangePassword'])
    && $rFirstBlocked['code'] === 403 && ($rFirstBlocked['json']['code'] ?? '') === 'password_change_required'
    && $rFirstRotate['code'] === 200 && empty($rFirstRelogin['json']['user']['mustChangePassword']),
    'Staff accounts created by an admin must change their password at first sign-in before saving anything',
    json_encode([$rFirstLogin['json']['user']['mustChangePassword'] ?? null, $rFirstBlocked['code'], $rFirstRotate['code'], $rFirstRotate['json']['error'] ?? ''])
);

// Verify staff & receptionist roles & default RBAC enforcement
$rRecCreate = httpReq('POST', '/api/staff', ['name' => 'HQ Receptionist', 'username' => 'hq_recep', 'email' => 'rec@oxyfit.test', 'password' => 'Rec@1234', 'role' => 'receptionist', 'branchId' => 'NORTH'], $adminToken);
$rStfCreate = httpReq('POST', '/api/staff', ['name' => 'HQ Coach', 'username' => 'hq_coach', 'email' => 'coach@oxyfit.test', 'password' => 'Coach@123', 'role' => 'staff', 'branchId' => 'NORTH'], $adminToken);
$recToken = httpReq('POST', '/api/login', ['username' => 'hq_recep', 'password' => 'Rec@1234'])['json']['token'] ?? '';
$stfToken = httpReq('POST', '/api/login', ['username' => 'hq_coach', 'password' => 'Coach@123'])['json']['token'] ?? '';
$rStfNoFin = httpReq('GET', '/api/financials', null, $stfToken);
$rRecNoExpApprove = httpReq('POST', '/api/expenses/approve', ['id' => 'fake', 'decision' => 'approved'], $recToken);
assertTrue(
    $rRecCreate['code'] === 200 && $rStfCreate['code'] === 200 &&
    $recToken !== '' && $stfToken !== '' &&
    $rStfNoFin['code'] === 403 && $rRecNoExpApprove['code'] === 403,
    'Staff & Receptionist authenticate cleanly and enforce default RBAC restrictions'
);

// 4. Student Creation & Branch Isolation Tests
$rStdN = httpReq('POST', '/api/students', [
    'branchId' => 'NORTH',
    'firstName' => 'Aarav',
    'lastName' => 'Verma',
    'phone' => '9876543210',
    'email' => 'aarav@oxyfit.test',
    'belt' => 'White Belt',
    'monthlyFee' => 2500
], $adminToken);
assertTrue($rStdN['code'] === 200 && !empty($rStdN['json']['studentId']), 'Admin creates student in NORTH branch');
$northStudentId = $rStdN['json']['studentId'];

$rStdS = httpReq('POST', '/api/students', [
    'branchId' => 'SOUTH',
    'firstName' => 'Rohan',
    'lastName' => 'Patil',
    'phone' => '9876500000',
    'email' => 'rohan@oxyfit.test',
    'belt' => 'Yellow Belt',
    'monthlyFee' => 3000
], $adminToken);
assertTrue($rStdS['code'] === 200 && !empty($rStdS['json']['studentId']), 'Admin creates student in SOUTH branch');
$southStudentId = $rStdS['json']['studentId'];

$rNorthList = httpReq('GET', '/api/students', null, $northToken);
$northVisibleIds = array_column($rNorthList['json']['students'] ?? [], 'studentId');
assertTrue(in_array($northStudentId, $northVisibleIds, true) && !in_array($southStudentId, $northVisibleIds, true), 'Branch isolation: NORTH branch_admin sees NORTH student and NOT SOUTH student');

$rCrossWrite = httpReq('POST', '/api/students', [
    'branchId' => 'SOUTH',
    'firstName' => 'Hacker',
    'lastName' => 'Test'
], $northToken);
assertTrue($rCrossWrite['code'] === 403, 'Branch isolation: NORTH branch_admin blocked (403) from creating student in SOUTH');

// 5. Granular RBAC Enforcement for Viewer
$rViewerCreate = httpReq('POST', '/api/students', ['branchId' => 'NORTH', 'firstName' => 'Test', 'lastName' => 'User'], $viewerToken);
assertTrue($rViewerCreate['code'] === 403, 'RBAC: Viewer blocked (403) from creating student');

$rViewerFin = httpReq('GET', '/api/financials', null, $viewerToken);
assertTrue($rViewerFin['code'] === 403, 'RBAC: Viewer blocked (403) from viewing financials');

$rViewerExport = httpReq('GET', '/api/exports/data?dataset=financials&format=csv', null, $viewerToken);
assertTrue($rViewerExport['code'] === 403, 'RBAC: Viewer blocked (403) from exporting financials');

// Viewer self-service bug reports: every signed-in role can file & view own support tickets
$rViewerBug = httpReq('POST', '/api/support-tickets', [
    'subject' => 'Viewer self bug report',
    'description' => 'Sidebar button did not open.',
    'category' => 'Bug Report: UI',
    'selfReport' => true
], $viewerToken);
$rViewerSupportList = httpReq('GET', '/api/support-tickets', null, $viewerToken);
$viewerSupportIds = array_column($rViewerSupportList['json']['tickets'] ?? [], 'ticketId');
assertTrue(
    $rViewerBug['code'] === 200 && !empty($rViewerBug['json']['ticketId']) &&
    $rViewerSupportList['code'] === 200 &&
    in_array($rViewerBug['json']['ticketId'], $viewerSupportIds, true),
    'RBAC: Viewer can submit a self-report bug ticket and view own support tickets'
);

// 6. Financial Transactions, Duplicate Prevention & Ledger Integrity
$rPay = httpReq('POST', '/api/financials', [
    'studentId' => $northStudentId,
    'studentName' => 'Aarav Verma',
    'branchId' => 'NORTH',
    'feeType' => 'tuition',
    'origAmount' => 2500,
    'discount' => 200,
    'paymentMethod' => 'UPI',
    'transactionRef' => 'UTR123456789'
], $northToken);
assertTrue($rPay['code'] === 200 && ($rPay['json']['invoice']['finalPaid'] ?? 0) == 2300, 'Fee payment recorded (finalPaid = 2300)');

$rDupPay = httpReq('POST', '/api/financials', [
    'studentId' => $northStudentId,
    'studentName' => 'Aarav Verma',
    'branchId' => 'NORTH',
    'origAmount' => 2500,
    'transactionRef' => 'UTR123456789'
], $northToken);
assertTrue($rDupPay['code'] === 400, 'Duplicate financial transactionRef prevented');

$rExp = httpReq('POST', '/api/expenses', [
    'branchId' => 'NORTH',
    'category' => 'Equipment',
    'vendor' => 'Mat Co',
    'amount' => 500,
    'description' => 'Training pads'
], $northToken);
assertTrue($rExp['code'] === 200 && !empty($rExp['json']['success']), 'Operational expense submitted (pending approval for branch_admin)');
$expId = $rExp['json']['expenses'][0]['id'] ?? '';
$rExpApprove = httpReq('POST', '/api/expenses/approve', ['id' => $expId, 'decision' => 'approved'], $adminToken);
assertTrue($rExpApprove['code'] === 200, 'Admin approves expense and posts debit to ledger');

$rLedger = httpReq('GET', '/api/ledger?branch=NORTH', null, $northToken);
assertTrue(
    $rLedger['code'] === 200 &&
    ($rLedger['json']['summary']['totalCredits'] ?? 0) == 2300 &&
    ($rLedger['json']['summary']['totalDebits'] ?? 0) == 500 &&
    ($rLedger['json']['summary']['netBalance'] ?? 0) == 1800,
    'Financial Ledger accurately computes Credits (2300) - Debits (500) = Net (1800)'
);

$rPdf = httpReq('GET', '/api/reports/financial-ledger-pdf?branch=NORTH', null, $northToken);
assertTrue($rPdf['code'] === 200 && strpos($rPdf['raw'], '%PDF-1.4') === 0, 'Financial Ledger PDF statement generates valid PDF binary');

// 7. Attendance Duplicate Prevention & Staff Attendance
$today = date('Y-m-d');
$rAtt1 = httpReq('POST', '/api/attendance', ['studentId' => $northStudentId, 'date' => $today, 'status' => 'present'], $northToken);
assertTrue($rAtt1['code'] === 200, 'Student attendance check-in succeeds');

$rAttDup = httpReq('POST', '/api/attendance', ['studentId' => $northStudentId, 'date' => $today, 'status' => 'present'], $northToken);
assertTrue($rAttDup['code'] === 409, 'Duplicate attendance entry on same date is prevented (409)');

$rAttCorr = httpReq('PUT', '/api/attendance', ['studentId' => $northStudentId, 'date' => $today, 'status' => 'excused', 'correctionReason' => 'Medical note'], $northToken);
assertTrue($rAttCorr['code'] === 200, 'Attendance correction with PUT succeeds');

$rStaffAtt = httpReq('POST', '/api/staff-attendance', ['staffId' => $rStaff1['json']['staffId'], 'date' => $today, 'status' => 'present'], $northToken);
assertTrue($rStaffAtt['code'] === 200, 'Staff attendance marking succeeds');

// Idempotent re-saves (same values) must succeed even on MySQL where affected rows = 0
$rAttCorrSame = httpReq('PUT', '/api/attendance', ['studentId' => $northStudentId, 'date' => $today, 'status' => 'excused', 'correctionReason' => 'Medical note'], $northToken);
$rStaffAttSame = httpReq('POST', '/api/staff-attendance', ['staffId' => $rStaff1['json']['staffId'], 'date' => $today, 'status' => 'present'], $northToken);
assertTrue(
    $rAttCorrSame['code'] === 200 && $rStaffAttSame['code'] === 200,
    'No-op attendance corrections and same-value staff attendance re-saves succeed'
);

// 8. Public CAPTCHA, Admission Workflow, Belt Exam & Dynamic Link Expiration
$cap1 = httpReq('GET', '/api/public/captcha')['json'];
$ans1 = (int)$cap1['num1'] + (int)$cap1['num2'];

$rBadCap = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Bot', 'lastName' => 'Test', 'email' => 'bot@test.com', 'phone' => '9999999999',
    'captchaToken' => $cap1['captchaToken'], 'captchaAnswer' => 9999
]);
assertTrue($rBadCap['code'] === 400, 'Wrong CAPTCHA answer is rejected');

$cap2 = httpReq('GET', '/api/public/captcha')['json'];
$ans2 = (int)$cap2['num1'] + (int)$cap2['num2'];
$rBadPhone = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Kabir', 'lastName' => 'Singh', 'parentName' => 'Raj Singh',
    'phone' => '98111abc33', 'email' => '', 'govIdNumber' => '123456789012',
    'branchId' => 'NORTH', 'captchaToken' => $cap2['captchaToken'], 'captchaAnswer' => $ans2
]);
assertTrue($rBadPhone['code'] === 400, 'Public admission rejects non-10-digit / alphabetic phone number');

$cap2b = httpReq('GET', '/api/public/captcha')['json'];
$ans2b = (int)$cap2b['num1'] + (int)$cap2b['num2'];
$rNoGov = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Kabir', 'lastName' => 'Singh', 'parentName' => 'Raj Singh',
    'phone' => '9811122233', 'email' => '', 'govIdNumber' => '',
    'branchId' => 'NORTH', 'captchaToken' => $cap2b['captchaToken'], 'captchaAnswer' => $ans2b
]);
assertTrue($rNoGov['code'] === 400, 'Public admission requires Government ID Number');

$cap2c = httpReq('GET', '/api/public/captcha')['json'];
$ans2c = (int)$cap2c['num1'] + (int)$cap2c['num2'];
$rAdmNoEmail = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Asha', 'lastName' => 'Rao', 'parentName' => 'Suresh Rao',
    'phone' => '9822233344', 'email' => '', 'govIdNumber' => '998877665544',
    'branchId' => 'NORTH',
    'captchaToken' => $cap2c['captchaToken'], 'captchaAnswer' => $ans2c
]);
assertTrue($rAdmNoEmail['code'] === 200 && !empty($rAdmNoEmail['json']['applicationId']), 'Public admission succeeds when optional email is empty');

$cap2d = httpReq('GET', '/api/public/captcha')['json'];
$ans2d = (int)$cap2d['num1'] + (int)$cap2d['num2'];
$rAdm = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Kabir', 'lastName' => 'Singh', 'parentName' => 'Raj Singh',
    'email' => 'kabir@oxyfit.test', 'phone' => '9811122233', 'govIdNumber' => '123456789012',
    'branchId' => 'NORTH',
    'captchaToken' => $cap2d['captchaToken'], 'captchaAnswer' => $ans2d
]);
assertTrue($rAdm['code'] === 200 && !empty($rAdm['json']['applicationId']), 'Public admission submits with valid CAPTCHA, 10-digit phone & Gov ID');
$admId = $rAdm['json']['applicationId'];

$rApprove = httpReq('POST', '/api/admissions/approve', ['admissionId' => $admId, 'assignedBelt' => 'White Belt', 'monthlyFee' => 2500], $northToken);
assertTrue($rApprove['code'] === 200 && !empty($rApprove['json']['student']['studentId']), 'Admission approval creates student + initial invoice');
$approvedStdId = $rApprove['json']['student']['studentId'];

// Enable Belt Exam Portal via Admin (or Manager) & verify public lookup + submission
$rEnableBelt = httpReq('POST', '/api/admin/config', ['beltExamEnabled' => 'true', 'belt_exam_active' => '1'], $adminToken);
assertTrue($rEnableBelt['code'] === 200, 'Admin can enable Belt Exam Portal visibility & access');

// Public Belt Exam Lookup & Submission
$rCand = httpReq('GET', '/api/public/candidate-details?studentId=' . urlencode($approvedStdId));
assertTrue($rCand['code'] === 200 && ($rCand['json']['candidate']['studentId'] ?? '') === $approvedStdId, 'Public belt exam candidate lookup finds newly approved student');

$cap3 = httpReq('GET', '/api/public/captcha')['json'];
$ans3 = (int)$cap3['num1'] + (int)$cap3['num2'];
$rExam = httpReq('POST', '/api/public/belt-exam', [
    'studentId' => $approvedStdId, 'targetBelt' => 'Yellow Belt',
    'captchaToken' => $cap3['captchaToken'], 'captchaAnswer' => $ans3
]);
assertTrue($rExam['code'] === 200 && !empty($rExam['json']['examAppId']), 'Public belt exam submission succeeds');

$rExamApprove = httpReq('POST', '/api/belt-exams/approve', ['examId' => $rExam['json']['examAppId']], $northToken);
assertTrue($rExamApprove['code'] === 200, 'Belt exam promotion approval succeeds');

// Dynamic Expired Form Link Check
$rFormForbidden = httpReq('POST', '/api/application-forms', [
    'title' => 'Unauthorized Form', 'formType' => 'admission', 'branchId' => 'NORTH'
], $northToken);
assertTrue($rFormForbidden['code'] === 403, 'RBAC: branch_admin blocked (403) from configuring application forms without configure permission');

$rForm = httpReq('POST', '/api/application-forms', [
    'title' => 'Expired Camp Form', 'formType' => 'admission', 'branchId' => 'NORTH',
    'expiresAt' => date('c', time() - 3600)
], $adminToken);
assertTrue($rForm['code'] === 200 && !empty($rForm['json']['form']['slug']), 'Admin creates dynamic application form with expiration');
$expiredSlug = $rForm['json']['form']['slug'] ?? '';

$rExpCfg = httpReq('GET', '/api/public/form-config?slug=' . urlencode($expiredSlug));
assertTrue($rExpCfg['code'] === 200 && !empty($rExpCfg['json']['formError']), 'Expired application link reports formError on public config');

// 9. Exports, System Health, Audit Logs & Backup
$rCsv = httpReq('GET', '/api/exports/data?dataset=students&format=csv&branch=NORTH', null, $northToken);
assertTrue($rCsv['code'] === 200 && strpos($rCsv['raw'], $northStudentId) !== false && strpos($rCsv['raw'], $southStudentId) === false, 'CSV Export respects branch isolation');

$rHealth = httpReq('GET', '/api/admin/system-health', null, $adminToken);
assertTrue($rHealth['code'] === 200 && ($rHealth['json']['health']['status'] ?? '') === 'healthy', 'System health diagnostics returns healthy');

$rAud = httpReq('GET', '/api/audit-logs', null, $adminToken);
assertTrue($rAud['code'] === 200 && count($rAud['json']['auditLogs'] ?? []) > 5, 'Audit trail logs administrative & financial actions');

$rBakForbidden = httpReq('GET', '/api/admin/backup', null, $adminToken);
assertTrue($rBakForbidden['code'] === 403, 'Default Admin blocked (403) from Root-only full platform backup');

$rBak = httpReq('GET', '/api/admin/backup', null, $rootToken);
assertTrue($rBak['code'] === 200 && !empty($rBak['json']['tables']['students']), 'Root User database backup export succeeds');

// 10. Multi-Tenant Root vs Default Admin vs Tenant Admin, RBAC Toggle, Centralised Logs & Notifications
$rAdminTenantBlocked = httpReq('POST', '/api/institutions', ['id' => 'inst_hack', 'name' => 'Hack Org', 'code' => 'HCK'], $adminToken);
assertTrue($rAdminTenantBlocked['code'] === 403, 'Default Admin blocked (403) from Root-only institution creation');

$rInstB = httpReq('POST', '/api/institutions', ['id' => 'inst_beta', 'name' => 'Beta Martial Arts', 'code' => 'BETA'], $rootToken);
assertTrue($rInstB['code'] === 200 && !empty($rInstB['json']['success']), 'Root User creates second tenant (inst_beta)');

$rTenantAdm = httpReq('POST', '/api/staff', [
    'name' => 'Beta Tenant Admin', 'username' => 'beta_admin', 'email' => 'beta@oxyfit.test',
    'password' => 'Beta@1234', 'role' => 'tenant_admin', 'institutionId' => 'inst_beta', 'branchId' => 'BETA_HQ'
], $rootToken);
assertTrue($rTenantAdm['code'] === 200 && !empty($rTenantAdm['json']['id']), 'Root User assigns Tenant Administrator to inst_beta');
$betaToken = httpReq('POST', '/api/login', ['username' => 'beta_admin', 'password' => 'Beta@1234'])['json']['token'] ?? '';
assertTrue($betaToken !== '', 'Tenant Administrator can authenticate');

// Single-click RBAC toggle persistence & Root vs Admin ceiling
$rToggleRole = httpReq('POST', '/api/rbac-policy/toggle', [
    'scopeType' => 'role', 'role' => 'staff', 'module' => 'students', 'action' => 'edit', 'enabled' => true
], $adminToken);
assertTrue($rToggleRole['code'] === 200 && ($rToggleRole['json']['enabled'] ?? false) === true, 'Admin single-click RBAC toggle enables permission and persists');

$rToggleAdminBlocked = httpReq('POST', '/api/rbac-policy/toggle', [
    'scopeType' => 'role', 'role' => 'admin', 'module' => 'students', 'action' => 'delete', 'enabled' => false
], $adminToken);
assertTrue($rToggleAdminBlocked['code'] === 403, 'Default Admin blocked (403) from altering Admin/Root role ceiling');

$rRootToggleAdmin = httpReq('POST', '/api/rbac-policy/toggle', [
    'scopeType' => 'role', 'role' => 'admin', 'module' => 'students', 'action' => 'delete', 'enabled' => true, 'scope' => 'global'
], $rootToken);
assertTrue($rRootToggleAdmin['code'] === 200, 'Root User controls permissions assigned to Default Admin');

// Manager & Staff account verification
$rMgrCreate = httpReq('POST', '/api/staff', [
    'name' => 'HQ Manager', 'username' => 'hq_manager', 'email' => 'mgr@oxyfit.test',
    'password' => 'Mgr@1234', 'role' => 'manager', 'branchId' => 'HQ', 'branchIds' => ['HQ', 'NORTH']
], $adminToken);
$mgrToken = httpReq('POST', '/api/login', ['username' => 'hq_manager', 'password' => 'Mgr@1234'])['json']['token'] ?? '';
assertTrue($rMgrCreate['code'] === 200 && $mgrToken !== '', 'Admin creates Manager and Manager authenticates');

// Root activity logs privacy vs Tenant Admin logs visibility across 14-tab endpoint
$rSysLogsRoot = httpReq('GET', '/api/system-logs?tab=config_changes&institutionId=all', null, $rootToken);
$rootActors = array_column($rSysLogsRoot['json']['logs'] ?? [], 'actor');
$rSysLogsAdmin = httpReq('GET', '/api/system-logs?tab=overview', null, $adminToken);
$adminActors = array_column($rSysLogsAdmin['json']['logs'] ?? [], 'actor');
assertTrue($rSysLogsRoot['code'] === 200 && in_array('root', $rootActors, true), 'Root sees private Root audit logs in centralised /api/system-logs');
assertTrue($rSysLogsAdmin['code'] === 200 && !in_array('root', $adminActors, true), 'Root audit logs remain strictly private from Default Admin in /api/system-logs');

// Individual student notification & Bulk notification endpoints
$rIndNotif = httpReq('POST', '/api/notifications/send', [
    'studentId' => $northStudentId, 'eventCode' => 'fee_overdue', 'templateCode' => 'fee_overdue',
    'channel' => 'both', 'messageText' => 'Tuition fee reminder'
], $adminToken);
assertTrue(isset($rIndNotif['json']['notificationId']) && ($rIndNotif['json']['whatsappStatus'] ?? '') === 'failed', 'Individual student notification runs real backend pipeline and records explicit status');

$rUserNotifyBlock = httpReq('POST', '/api/notifications/send', [
    'userId' => $rStaff1['json']['id'] ?? '', 'eventCode' => 'announcement', 'channel' => 'both', 'messageText' => 'Staff alert'
], $adminToken);
assertTrue($rUserNotifyBlock['code'] === 403, 'Non-Root Admin blocked (403) from notifying portal users');

$rBulkNotif = httpReq('POST', '/api/notifications/bulk', [
    'audience' => 'all_students', 'branchId' => 'NORTH', 'channel' => 'both', 'messageText' => 'Tournament notice'
], $adminToken);
assertTrue(($rBulkNotif['json']['dispatched'] ?? 0) >= 1, 'Bulk notification backend processes active branch students');

$rMarkRead = httpReq('POST', '/api/notifications/mark-read', ['markAll' => true], $adminToken);
assertTrue($rMarkRead['code'] === 200, 'Notification mark-all-read endpoint succeeds');

// Cross-tenant isolation enforcement
$rCrossSwitch = httpReq('POST', '/api/auth/switch-branch', ['institutionId' => 'inst_default', 'branchId' => 'HQ'], $betaToken);
assertTrue($rCrossSwitch['code'] === 403, 'Tenant isolation: Tenant Admin blocked (403) from switching to another tenant');

$rTenantRootBlock = httpReq('POST', '/api/institutions', ['name' => 'Rogue', 'code' => 'RGE'], $betaToken);
assertTrue($rTenantRootBlock['code'] === 403, 'Tenant Admin blocked (403) from Root-only tenant creation');

// Root creates branches for Beta tenant; Tenant Admin disabled (403) from creating branches
$rBetaBrBlock = httpReq('POST', '/api/branches', ['name' => 'Beta Rogue', 'code' => 'BETA_R'], $betaToken);
assertTrue($rBetaBrBlock['code'] === 403, 'Tenant Admin disabled (403) from creating branches');

$rBetaBr1 = httpReq('POST', '/api/branches', ['institutionId' => 'inst_beta', 'name' => 'Beta North', 'code' => 'BETA_N'], $rootToken);
$rBetaBr2 = httpReq('POST', '/api/branches', ['institutionId' => 'inst_beta', 'name' => 'Beta South', 'code' => 'BETA_S'], $rootToken);
assertTrue($rBetaBr1['code'] === 200 && $rBetaBr2['code'] === 200, 'Root creates multiple branches across tenant institutions');

$rRootDbOv = httpReq('GET', '/api/db', null, $rootToken)['json']['globalOverview'] ?? [];
assertTrue(($rRootDbOv['scope'] ?? '') === 'global' && ($rRootDbOv['totalInstitutions'] ?? 0) >= 2 && ($rRootDbOv['totalBranches'] ?? 0) >= 4, 'Root /api/db globalOverview aggregates global platform metrics across all institutions');

$rRootNotifyUser = httpReq('POST', '/api/notifications/send', [
    'userId' => $rStaff1['json']['id'] ?? '', 'eventCode' => 'announcement', 'channel' => 'both', 'messageText' => 'Root notice'
], $rootToken);
assertTrue($rRootNotifyUser['code'] !== 403 && isset($rRootNotifyUser['json']['notificationId']), 'Root can initiate direct user notification pipeline');

$rBetaSwitch = httpReq('POST', '/api/auth/switch-branch', ['institutionId' => 'inst_beta', 'branchId' => 'BETA_S'], $betaToken);
assertTrue($rBetaSwitch['code'] === 200, 'Tenant Admin switches between own tenant branches');

$rBetaStd = httpReq('POST', '/api/students', ['branchId' => 'BETA_N', 'firstName' => 'Zoya', 'lastName' => 'Khan', 'phone' => '9833344455'], $betaToken);
assertTrue($rBetaStd['code'] === 200 && !empty($rBetaStd['json']['studentId']), 'Tenant Admin creates student in own branch');
$betaList = httpReq('GET', '/api/students', null, $betaToken)['json']['students'] ?? [];
$betaIds = array_column($betaList, 'studentId');
assertTrue(!in_array($northStudentId, $betaIds, true) && in_array($rBetaStd['json']['studentId'], $betaIds, true), 'Tenant DB isolation: inst_beta never sees inst_default students');

// White-label: Tenant Admin may update their own institution branding (isolated); platform-wide /admin/config stays Root-only.
$rTenantBrand = httpReq('POST', '/api/tenant/branding', ['appSubtitle' => 'Beta Academy Portal', 'whatsappSignature' => 'Beta Team'], $betaToken);
assertTrue($rTenantBrand['code'] === 200, 'Tenant Admin updates own organisation branding (white-label isolation)');

$rTenantBank = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_beta',
    'bankName' => 'HDFC Bank',
    'bankAccountName' => 'Beta Karate Federation',
    'bankAccountNumber' => '123456789012',
    'bankIfsc' => 'HDFC0001234',
    'upiId' => 'betakarate@hdfcbank',
    'paymentInstructions' => 'Share UTR after payment'
], $betaToken);
assertTrue($rTenantBank['code'] === 200, 'Tenant Admin configures institution Bank & UPI payment details');

// RBAC Policy separation & User Activity
$rRbacGet = httpReq('GET', '/api/rbac-policy', null, $betaToken);
assertTrue($rRbacGet['code'] === 200 && !empty($rRbacGet['json']['effectiveMatrix']), 'Dedicated RBAC Policy endpoint returns matrices');

$rUserAct = httpReq('GET', '/api/users/activity', null, $betaToken);
assertTrue($rUserAct['code'] === 200 && isset($rUserAct['json']['history']), 'Dedicated User Management activity history endpoint succeeds');

// WhatsApp providers comparison, templates, notifications failure tracking & workflows
$rWaInfo = httpReq('GET', '/api/whatsapp/providers-info', null, $betaToken);
$waProviderIds = array_column($rWaInfo['json']['providers'] ?? [], 'id');
assertTrue(
    $rWaInfo['code'] === 200 &&
    count($waProviderIds) === 2 &&
    in_array('meta_cloud_api', $waProviderIds, true) &&
    in_array('whatsapp_web_qr', $waProviderIds, true),
    'WhatsApp providers comparison exposes Meta Cloud API and WhatsApp Web QR only'
);

$rMsgTmpl = httpReq('POST', '/api/message-templates', [
    'code' => 'fee_overdue', 'name' => 'Beta Overdue Reminder', 'channel' => 'both',
    'subject' => 'Due: {outstandingBalance}', 'whatsappBodyText' => 'Dear {parentName}, {studentName} has {outstandingBalance} due at {branchName}.'
], $betaToken);
assertTrue($rMsgTmpl['code'] === 200, 'Dynamic Message Template customization saves cleanly');

$rNotifFail = httpReq('POST', '/api/notifications/send', [
    'recipientName' => 'Zoya Khan', 'recipientPhone' => '9833344455', 'recipientEmail' => '',
    'channel' => 'both', 'messageText' => 'Test alert'
], $betaToken);
assertTrue($rNotifFail['code'] === 400 && ($rNotifFail['json']['whatsappStatus'] ?? '') === 'failed', 'Disconnected WhatsApp records explicit failed delivery without silent success');

$rWfCreate = httpReq('POST', '/api/workflows', [
    'name' => 'Admission Ack Workflow', 'category' => 'admission', 'triggerEvent' => 'admission_submitted',
    'scheduleCron' => 'immediate', 'templateCode' => 'admission_submitted', 'channel' => 'both', 'branchId' => 'all'
], $betaToken);
assertTrue($rWfCreate['code'] === 200 && !empty($rWfCreate['json']['id']), 'Tenant Admin creates Workflow Automation rule');

// Core platform config protection: non-Root blocked from overwriting global appTitle
$rCoreCfgBlock = httpReq('POST', '/api/admin/config', ['appTitle' => 'Hijacked Platform Title'], $adminToken);
assertTrue($rCoreCfgBlock['code'] === 403, 'Default Admin blocked (403) from modifying core platform branding/config');

// Dynamic Belt Exam Portal visibility & backend enforcement (Root controls global config)
$rAdminCfgBlock = httpReq('POST', '/api/admin/config', ['beltExamEnabled' => 'false'], $rootToken);
httpReq('POST', '/api/admin/config', ['beltExamEnabled' => 'false', 'belt_exam_active' => '0'], $rootToken);
$rGateCfg = httpReq('GET', '/api/public/form-config');
$rGatePage = httpReq('GET', '/belt-exam');
$rGateCand = httpReq('GET', '/api/public/candidate-details?studentId=' . urlencode($approvedStdId));
assertTrue(
    ($rGateCfg['json']['beltExamEnabled'] ?? true) === false &&
    $rGatePage['code'] === 403 &&
    $rGateCand['code'] === 403,
    'Belt Exam Portal disabled state hides public flag and blocks direct /belt-exam & API access (403)'
);
httpReq('POST', '/api/admin/config', ['beltExamEnabled' => 'true', 'belt_exam_active' => '1'], $rootToken);
$rGateRestored = httpReq('GET', '/belt-exam');
assertTrue($rGateRestored['code'] === 200 && strpos($rGateRestored['raw'], 'Belt Examination Application') !== false, 'Re-enabling Belt Exam restores direct /belt-exam portal access (200)');

// Auto-username generation, role-change restrictions, soft-retire, & tenant_admin lock
$rAutoUser = httpReq('POST', '/api/staff', [
    'name' => 'Rohan Deshmukh',
    'email' => 'rohan.deshmukh@example.com',
    'password' => 'TempPass@123',
    'role' => 'staff',
    'branchId' => 'HQ'
], $adminToken);
assertTrue($rAutoUser['code'] === 200 && !empty($rAutoUser['json']['username']), 'Staff creation auto-generates username from full name when omitted');
$autoStaffDbId = $rAutoUser['json']['id'] ?? null;

$rNoTenantAdm = httpReq('POST', '/api/staff', [
    'name' => 'Illegal Tenant Admin',
    'email' => 'illegal.ta@example.com',
    'password' => 'TempPass@123',
    'role' => 'tenant_admin',
    'branchId' => 'all'
], $adminToken);
assertTrue($rNoTenantAdm['code'] === 403, 'Tenant Admin blocked (403) from creating another Tenant Admin');

// Manager/Branch Admin cannot change staff roles or retire users
$rMgrCreate = httpReq('POST', '/api/staff', [
    'name' => 'Vikram Manager',
    'email' => 'vikram.mgr@example.com',
    'password' => 'TempPass@123',
    'role' => 'manager',
    'branchId' => 'HQ'
], $adminToken);
$mgrLogin = httpReq('POST', '/api/login', ['username' => $rMgrCreate['json']['username'], 'password' => 'TempPass@123']);
$mgrToken = $mgrLogin['json']['token'] ?? '';
$rMgrRoleBlock = httpReq('PUT', '/api/staff', ['id' => $autoStaffDbId, 'role' => 'branch_manager'], $mgrToken);
$rMgrRetireBlock = httpReq('POST', '/api/staff/delete', ['staffId' => $autoStaffDbId], $mgrToken);
assertTrue($rMgrRoleBlock['code'] === 403 && $rMgrRetireBlock['code'] === 403, 'Non-Admin manager blocked (403) from changing staff role or retiring users');

$rAdmRoleChange = httpReq('PUT', '/api/staff', ['id' => $autoStaffDbId, 'role' => 'receptionist'], $adminToken);
assertTrue($rAdmRoleChange['code'] === 200, 'Admin updates staff role successfully (200)');

$rAdmRetireOk = httpReq('POST', '/api/staff/status', ['staffId' => $autoStaffDbId, 'status' => 'retired'], $adminToken);
$rRetiredLogin = httpReq('POST', '/api/login', ['username' => $rAutoUser['json']['username'], 'password' => 'TempPass@123']);
$rAdmReactivateOk = httpReq('POST', '/api/staff/status', ['staffId' => $autoStaffDbId, 'status' => 'active'], $adminToken);
$rReactivatedLogin = httpReq('POST', '/api/login', ['username' => $rAutoUser['json']['username'], 'password' => 'TempPass@123']);
$rAdmPermDelBlock = httpReq('POST', '/api/staff/delete', ['staffId' => $autoStaffDbId], $adminToken);
$rRootPermDelOk = httpReq('POST', '/api/staff/delete', ['staffId' => $autoStaffDbId], $rootToken);
assertTrue(
    $rAdmRetireOk['code'] === 200 &&
    $rRetiredLogin['code'] === 401 &&
    $rAdmReactivateOk['code'] === 200 &&
    $rReactivatedLogin['code'] === 200 &&
    $rAdmPermDelBlock['code'] === 403 &&
    $rRootPermDelOk['code'] === 200,
    'Admin can retire & reactivate rejoined user while permanent delete is strictly Root-only'
);

// Payslips disabled for Admin & Root; Staff Attendance blocked for Admin; Branch status toggle for Root
$rRootPayslipBlock = httpReq('POST', '/api/staff/invoice', ['staffId' => $rMgrCreate['json']['id'], 'amount' => 15000], $rootToken);
$rAdmPayslipBlock = httpReq('POST', '/api/staff/invoice', ['staffId' => $rMgrCreate['json']['id'], 'amount' => 15000], $adminToken);
$rAdmAttBlock = httpReq('POST', '/api/staff-attendance', ['userId' => 'admin', 'status' => 'present'], $adminToken);
$rBrDisableOk = httpReq('POST', '/api/branches/status', ['id' => 'NORTH', 'status' => 'inactive'], $rootToken);
$rBrEnableOk = httpReq('POST', '/api/branches/status', ['id' => 'NORTH', 'status' => 'active'], $rootToken);
assertTrue(
    $rRootPayslipBlock['code'] === 403 &&
    $rAdmPayslipBlock['code'] === 403 &&
    $rAdmAttBlock['code'] === 403 &&
    $rBrDisableOk['code'] === 200 &&
    $rBrEnableOk['code'] === 200,
    'Payslips disabled for Admin & Root (403), Admin attendance disabled (403), Root branch disable/enable works (200)'
);

// WhatsApp QR pairing is available to Root as well (no 403); bridge URL validation rejects private hosts
require_once __DIR__ . '/../includes/services/whatsapp.php';
$rRootWaInfo = httpReq('GET', '/api/whatsapp/providers-info', null, $rootToken);
$rRootWaQrAllowed = httpReq('POST', '/api/whatsapp/qr', ['provider' => 'whatsapp_web_qr'], $rootToken);
$rRootWaQrBadUrl = httpReq('POST', '/api/whatsapp/qr', ['provider' => 'whatsapp_web_qr', 'apiBaseUrl' => 'http://10.0.0.5:3001'], $rootToken);
$rRootWaBadUrlCfg = httpReq('POST', '/api/whatsapp/config', ['provider' => 'whatsapp_web_qr', 'apiBaseUrl' => 'http://192.168.1.10:3001'], $rootToken);
assertTrue(
    $rRootWaInfo['code'] === 200 &&
    in_array('whatsapp_web_qr', array_column($rRootWaInfo['json']['providers'] ?? [], 'id'), true) &&
    $rRootWaQrAllowed['code'] !== 403 && $rRootWaQrAllowed['code'] !== 401 &&
    $rRootWaQrBadUrl['code'] === 400 &&
    $rRootWaBadUrlCfg['code'] === 400 &&
    isValidWhatsAppBridgeUrl('http://127.0.0.1:3001') &&
    isValidWhatsAppBridgeUrl('https://example.com') &&
    !isValidWhatsAppBridgeUrl('http://example.com') &&
    !isValidWhatsAppBridgeUrl('https://192.168.1.10:3001'),
    'WhatsApp QR pairing is permitted for Root and QR bridge URL validation accepts loopback/public HTTPS while rejecting private HTTP hosts'
);

// Root Global Backup formats SQL / JSON / CSV
$rBakSql = httpReq('GET', '/api/admin/backup?format=sql', null, $rootToken);
$rBakCsv = httpReq('GET', '/api/admin/backup?format=csv', null, $rootToken);
assertTrue(
    $rBakSql['code'] === 200 && strpos($rBakSql['raw'], 'INSERT INTO') !== false &&
    $rBakCsv['code'] === 200 && strpos($rBakCsv['raw'], '=== TABLE:') !== false,
    'Root Data Export Center exports full SQL and CSV database dumps globally'
);

// Aadhaar / PAN / Passport strict validation
$capGov1 = httpReq('GET', '/api/public/captcha')['json'];
$ansGov1 = (int)$capGov1['num1'] + (int)$capGov1['num2'];
$rBadPan = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Bad', 'lastName' => 'GovId', 'phone' => '9812345670', 'email' => 'badgov@example.com',
    'govIdType' => 'PAN', 'govIdNumber' => '12345ABCDE', 'branchId' => 'HQ',
    'captchaToken' => $capGov1['captchaToken'], 'captchaAnswer' => $ansGov1
]);
$capGov2 = httpReq('GET', '/api/public/captcha')['json'];
$ansGov2 = (int)$capGov2['num1'] + (int)$capGov2['num2'];
$rBadAadhaar = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Bad', 'lastName' => 'Aadhaar', 'phone' => '9812345671', 'email' => 'badaadhaar@example.com',
    'govIdType' => 'Aadhaar', 'govIdNumber' => '12345', 'branchId' => 'HQ',
    'captchaToken' => $capGov2['captchaToken'], 'captchaAnswer' => $ansGov2
]);
$capGov3 = httpReq('GET', '/api/public/captcha')['json'];
$ansGov3 = (int)$capGov3['num1'] + (int)$capGov3['num2'];
$rGoodPan = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Meera', 'lastName' => 'Patel', 'phone' => '9812345672', 'email' => 'meera.patel@example.com',
    'govIdType' => 'PAN', 'govIdNumber' => 'ABCPE1234F', 'branchId' => 'HQ',
    'captchaToken' => $capGov3['captchaToken'], 'captchaAnswer' => $ansGov3
]);
assertTrue($rBadPan['code'] === 400 && $rBadAadhaar['code'] === 400 && $rGoodPan['code'] === 200, 'Aadhaar/PAN/Passport strict format validation rejects invalid IDs (400) and accepts valid PAN (200)');

// Public verify endpoint works without exposing private contact info
$rPubVerify = httpReq('GET', '/api/public/verify-athlete?id=' . urlencode($approvedStdId));
assertTrue(
    $rPubVerify['code'] === 200 &&
    !empty($rPubVerify['json']['verified']) &&
    !isset($rPubVerify['json']['profile']['phone']) &&
    !isset($rPubVerify['json']['profile']['email']),
    'Public QR verification profile succeeds without exposing private phone/email'
);

// Payment Gateway (Root-only), Member Portal, & Support Tickets
$rNonRootGw = httpReq('POST', '/api/admin/payment-gateway', ['enabled' => true, 'provider' => 'razorpay'], $adminToken);
$rRootGw = httpReq('POST', '/api/admin/payment-gateway', ['enabled' => true, 'provider' => 'razorpay', 'mode' => 'test', 'keyId' => 'rzp_test_123456'], $rootToken);
assertTrue($rNonRootGw['code'] === 403 && $rRootGw['code'] === 200, 'Payment Gateway configuration enforced as Root-only (403 non-Root, 200 Root)');

$rMemUser = httpReq('POST', '/api/staff', [
    'name' => 'Kiran Candidate',
    'email' => 'kiran.member@example.com',
    'password' => 'MemberPass@123',
    'role' => 'member',
    'branchId' => 'HQ',
    'linkedStudentId' => $approvedStdId
], $adminToken);
$memLogin = httpReq('POST', '/api/login', ['username' => $rMemUser['json']['username'], 'password' => 'MemberPass@123']);
$memToken = $memLogin['json']['token'] ?? '';
$rMemOverview = httpReq('GET', '/api/member/overview', null, $memToken);
httpReq('POST', '/api/admin/partial-payments/decide', ['decision' => 'grant', 'studentId' => $approvedStdId, 'approvedAmount' => 100000], $adminToken);
$rMemPay = httpReq('POST', '/api/member/pay-online', ['amount' => 1500, 'paymentMode' => 'gateway'], $memToken);
$rMemTicket = httpReq('POST', '/api/support-tickets', [
    'subject' => 'Need membership receipt copy',
    'category' => 'fees',
    'description' => 'Please share receipt details for March.'
], $memToken);
$ticketCode = $rMemTicket['json']['ticketId'] ?? '';
$ticketId = $rMemTicket['json']['id'] ?? '';
$rAdmTicketUpd = httpReq('PUT', '/api/support-tickets', [
    'id' => $ticketId,
    'status' => 'resolved',
    'adminReply' => 'Verified and updated receipt.'
], $adminToken);
assertTrue(
    $rMemOverview['code'] === 200 &&
    $rMemPay['code'] === 200 &&
    $rMemTicket['code'] === 200 &&
    preg_match('/^OXYFITB\d{3}TKT\d{6}\d{3}$/', $ticketCode) === 1 &&
    $rAdmTicketUpd['code'] === 200,
    'Member Portal overview, online payment, unique TKT support submission, and Admin resolution succeed end-to-end'
);

// Ticket requires valid candidate/staff for non-members; closed lock enforced for Admin while Root can edit/delete
$rInvalidTkt = httpReq('POST', '/api/support-tickets', [
    'relatedType' => 'student', 'relatedId' => 'FAKE_NONEXISTENT_999',
    'subject' => 'Invalid target test', 'description' => 'Should reject fake ID'
], $adminToken);
$rAdmTktCreate = httpReq('POST', '/api/support-tickets', [
    'relatedType' => 'student', 'relatedId' => $approvedStdId,
    'subject' => 'Valid candidate ticket', 'description' => 'Attached to valid student'
], $adminToken);
$admTktId = $rAdmTktCreate['json']['id'] ?? '';
$rCloseTkt = httpReq('PUT', '/api/support-tickets', ['id' => $admTktId, 'status' => 'closed', 'adminReply' => 'Closed now'], $adminToken);
$rAdmReopenClosedBlock = httpReq('PUT', '/api/support-tickets', ['id' => $admTktId, 'status' => 'open'], $adminToken);
$rAdmDelTktBlock = httpReq('DELETE', '/api/support-tickets?id=' . urlencode($admTktId), null, $adminToken);
$rRootEditClosedOk = httpReq('PUT', '/api/support-tickets', ['id' => $admTktId, 'status' => 'open', 'adminReply' => 'Root reopened'], $rootToken);
$rRootDelTktOk = httpReq('DELETE', '/api/support-tickets?id=' . urlencode($admTktId), null, $rootToken);
assertTrue(
    $rInvalidTkt['code'] === 400 &&
    $rAdmTktCreate['code'] === 200 &&
    $rCloseTkt['code'] === 200 &&
    $rAdmReopenClosedBlock['code'] === 403 &&
    $rAdmDelTktBlock['code'] === 403 &&
    $rRootEditClosedOk['code'] === 200 &&
    $rRootDelTktOk['code'] === 200,
    'Support ticket requires valid student/staff, locks closed tickets from Admin edit/delete, and lets Root edit/delete'
);

// Support Ticket Escalation Hierarchy: Branch Manager (0) -> Global Manager (1) -> Admin (2) -> Root (3)
$rEscListNorth = httpReq('GET', '/api/support-tickets', null, $northToken);
$northTix = $rEscListNorth['json']['tickets'] ?? [];
$memTktRow = null;
foreach ($northTix as $row) { if (($row['id'] ?? '') === $ticketId) { $memTktRow = $row; break; } }
$rEscEventsStart = httpReq('GET', '/api/support-tickets/events?id=' . urlencode($ticketId), null, $northToken);
$startActions = array_column($rEscEventsStart['json']['events'] ?? [], 'action');
assertTrue(
    $rEscListNorth['code'] === 200 && is_array($memTktRow) &&
    (int)($memTktRow['escalationLevel'] ?? -1) === 0 &&
    ($memTktRow['assignedRole'] ?? '') === 'branch_manager' &&
    $rEscEventsStart['code'] === 200 && in_array('created', $startActions, true),
    'Escalation: member ticket starts at L0 Branch Manager with created history event'
);

// Viewer / receptionist / member cannot put or escalate
$rEscViewerPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'in_progress'], $viewerToken);
$rEscViewerEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $viewerToken);
$rEscRecEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $recToken);
$rEscMemEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $memToken);
assertTrue(
    $rEscViewerPut['code'] === 403 && $rEscViewerEsc['code'] === 403 &&
    $rEscRecEsc['code'] === 403 && $rEscMemEsc['code'] === 403,
    'Escalation: viewer, receptionist and member are blocked (403) from escalating tickets'
);

// Branch Manager (NORTH) handles and escalates L0 -> L1 Global Manager
$rEscBmPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'in_progress', 'adminReply' => 'Branch manager working on it.'], $northToken);
$rEscBmEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId, 'note' => 'Needs global review'], $northToken);
$rEscLowerPutBlock = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'resolved'], $northToken);
$rEscLowerEscBlock = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $northToken);
assertTrue(
    $rEscBmPut['code'] === 200 &&
    $rEscBmEsc['code'] === 200 && (int)($rEscBmEsc['json']['escalationLevel'] ?? -1) === 1 &&
    ($rEscBmEsc['json']['assignedRole'] ?? '') === 'global_manager' &&
    $rEscLowerPutBlock['code'] === 403 && $rEscLowerEscBlock['code'] === 403,
    'Escalation: Branch Manager handles ticket, escalates to Global Manager (L1), then is blocked at L1'
);

// Global Manager (tenant-wide) handles L1 and escalates L1 -> L2 Admin
$rEscGmLogin = httpReq('POST', '/api/login', ['username' => 'hq_manager', 'password' => 'Mgr@1234']);
$gmToken = $rEscGmLogin['json']['token'] ?? '';
$rEscGmList = httpReq('GET', '/api/support-tickets', null, $gmToken);
$gmSeesTicket = false;
foreach (($rEscGmList['json']['tickets'] ?? []) as $row) { if (($row['id'] ?? '') === $ticketId) { $gmSeesTicket = true; break; } }
$rEscGmPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'in_progress', 'adminReply' => 'Global manager reviewed.'], $gmToken);
$rEscGmEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId, 'note' => 'Escalating to Admin'], $gmToken);
assertTrue(
    $gmToken !== '' && $rEscGmList['code'] === 200 && $gmSeesTicket &&
    $rEscGmPut['code'] === 200 &&
    $rEscGmEsc['code'] === 200 && (int)($rEscGmEsc['json']['escalationLevel'] ?? -1) === 2 &&
    ($rEscGmEsc['json']['assignedRole'] ?? '') === 'admin',
    'Escalation: Global Manager sees tenant-wide tickets, handles L1, and escalates to Admin (L2)'
);

// Admin handles L2 and escalates L2 -> L3 Root
$rEscAdmPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'in_progress', 'adminReply' => 'Admin reviewing.'], $adminToken);
$rEscAdmEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId, 'note' => 'Root decision required'], $adminToken);
$rEscAtTopEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $adminToken);
assertTrue(
    $rEscAdmPut['code'] === 200 &&
    $rEscAdmEsc['code'] === 200 && (int)($rEscAdmEsc['json']['escalationLevel'] ?? -1) === 3 &&
    ($rEscAdmEsc['json']['assignedRole'] ?? '') === 'root' &&
    $rEscAtTopEsc['code'] === 400,
    'Escalation: Admin handles L2, escalates to Root (L3), and further escalation returns 400'
);

// Root resolves the L3 ticket and history includes full chain
$rEscRootPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'resolved', 'adminReply' => 'Root resolved.'], $rootToken);
$rEscEvents = httpReq('GET', '/api/support-tickets/events?id=' . urlencode($ticketId), null, $rootToken);
$escActions = array_column($rEscEvents['json']['events'] ?? [], 'action');
$escLevels = array_map('intval', array_column($rEscEvents['json']['events'] ?? [], 'toLevel'));
assertTrue(
    $rEscRootPut['code'] === 200 &&
    $rEscEvents['code'] === 200 &&
    count(array_keys($escActions, 'escalated', true)) === 3 &&
    in_array(1, $escLevels, true) && in_array(2, $escLevels, true) && in_array(3, $escLevels, true),
    'Escalation: Root resolves L3 ticket and event history records every escalation level 1->2->3'
);

// Other-branch Branch Manager cannot view, edit or escalate a NORTH ticket (branch scope)
$rEscHqBmCreate = httpReq('POST', '/api/staff', [
    'name' => 'HQ Branch Manager', 'username' => 'hq_bm_esc', 'email' => 'hqbm@oxyfit.test',
    'password' => 'HqBm@1234', 'role' => 'branch_manager', 'branchId' => 'HQ'
], $adminToken);
$hqBmToken = httpReq('POST', '/api/login', ['username' => 'hq_bm_esc', 'password' => 'HqBm@1234'])['json']['token'] ?? '';
$rEscHqBmList = httpReq('GET', '/api/support-tickets', null, $hqBmToken);
$hqBmSees = false;
foreach (($rEscHqBmList['json']['tickets'] ?? []) as $row) { if (($row['id'] ?? '') === $ticketId) { $hqBmSees = true; break; } }
$rEscHqBmPut = httpReq('PUT', '/api/support-tickets', ['id' => $ticketId, 'status' => 'open'], $hqBmToken);
$rEscHqBmEsc = httpReq('POST', '/api/support-tickets/escalate', ['id' => $ticketId], $hqBmToken);
$rEscHqBmEv = httpReq('GET', '/api/support-tickets/events?id=' . urlencode($ticketId), null, $hqBmToken);
assertTrue(
    $rEscHqBmCreate['code'] === 200 && $hqBmToken !== '' &&
    $rEscHqBmList['code'] === 200 && $hqBmSees === false &&
    $rEscHqBmPut['code'] === 403 && $rEscHqBmEsc['code'] === 403 && $rEscHqBmEv['code'] === 403,
    'Escalation: Branch Manager of another branch cannot view, edit, escalate or read history of this customer ticket'
);

// Root DELETE also clears ticket event history
$rEscTmpTkt = httpReq('POST', '/api/support-tickets', [
    'subject' => 'Temp escalation delete test', 'description' => 'temp', 'selfReport' => true
], $adminToken);
$tmpEscTktId = $rEscTmpTkt['json']['id'] ?? '';
$rEscTmpDel = httpReq('DELETE', '/api/support-tickets?id=' . urlencode($tmpEscTktId), null, $rootToken);
$rEscTmpEv = httpReq('GET', '/api/support-tickets/events?id=' . urlencode($tmpEscTktId), null, $rootToken);
assertTrue(
    $rEscTmpTkt['code'] === 200 && $rEscTmpDel['code'] === 200 && $rEscTmpEv['code'] === 404,
    'Escalation: Root ticket delete removes the ticket and its history (events endpoint 404)'
);

// Verify Training Schedule CRUD (Admin/Manager/Branch Manager edit, Viewer blocked)
$rSchedList = httpReq('GET', '/api/schedules', null, $viewerToken);
$rSchedViewerBlock = httpReq('POST', '/api/schedules', ['dayOfWeek' => 'Monday', 'startTime' => '06:00', 'endTime' => '07:00', 'sessionTitle' => 'Unauthorized'], $viewerToken);
$rSchedMgrOk = httpReq('POST', '/api/schedules', ['dayOfWeek' => 'Saturday', 'startTime' => '07:00', 'endTime' => '08:30', 'sessionTitle' => 'Morning Weapons Kata', 'programFocus' => 'Kobudo', 'instructorName' => 'Sensei', 'branchId' => 'NORTH'], $northToken);
$schedId = $rSchedMgrOk['json']['id'] ?? '';
$rSchedAdmPut = httpReq('PUT', '/api/schedules?id=' . urlencode($schedId), ['dayOfWeek' => 'Saturday', 'startTime' => '07:30', 'endTime' => '09:00', 'sessionTitle' => 'Updated Weapons Kata', 'programFocus' => 'Kobudo', 'instructorName' => 'Sensei', 'branchId' => 'NORTH'], $adminToken);
$rSchedDel = httpReq('DELETE', '/api/schedules?id=' . urlencode($schedId), null, $adminToken);
assertTrue(
    $rSchedList['code'] === 200 && is_array($rSchedList['json']['schedules'] ?? null) &&
    $rSchedViewerBlock['code'] === 403 &&
    $rSchedMgrOk['code'] === 200 &&
    $rSchedAdmPut['code'] === 200 &&
    $rSchedDel['code'] === 200,
    'Training Schedule timings editable by Admin/Manager/Branch Manager and read-only for Viewer (403)'
);

// Verify Root Ecosystem ID Variables & Sticky Admin + Cross-Tenant User Directory + Clear Activity Logs
$rAdminOrder = httpReq('GET', '/api/staff', null, $adminToken);
$firstAdminRow = $rAdminOrder['json']['users'][0]['username'] ?? '';
$rRootIdFmt = httpReq('POST', '/api/admin/id-formats', [
    'orgPrefix' => 'OXYFIT',
    'branchPrefix' => 'B',
    'branchDigits' => 3,
    'dateFormat' => 'YYYYMM',
    'seqDigits' => 3,
    'entities' => ['staff' => 'STF', 'student' => 'STD', 'ticket' => 'TKT']
], $rootToken);
$rNonRootIdFmt = httpReq('POST', '/api/admin/id-formats', ['orgPrefix' => 'HACK'], $adminToken);
$rRootResetPwd = httpReq('POST', '/api/staff/reset-password', ['userId' => $rStaff2['json']['id'] ?? '', 'newPassword' => 'ViewerReset#123'], $rootToken);
$rClearLogsOk = httpReq('POST', '/api/logs/clear', ['institutionId' => 'all'], $rootToken);
assertTrue(
    $firstAdminRow === 'admin' &&
    $rNonRootIdFmt['code'] === 403 &&
    $rRootIdFmt['code'] === 200 &&
    strpos($rRootIdFmt['json']['previews']['student'] ?? '', 'OXYFITB001STD') === 0 &&
    strpos($rRootIdFmt['json']['previews']['staff'] ?? '', 'OXYFITB001STF') === 0 &&
    strpos($rRootIdFmt['json']['previews']['ticket'] ?? '', 'OXYFITB001TKT') === 0 &&
    $rRootResetPwd['code'] === 200 &&
    $rClearLogsOk['code'] === 200 && !empty($rClearLogsOk['json']['success']),
    'Admin sticks at top of users, Root controls ecosystem ID format variables & password reset, and Clear Activity Logs succeeds'
);

// Root Danger Zone Deep-Clean Wipe Wizard (supports lowercase phrase normalization too)
$rWipeBadPhrase = httpReq('POST', '/api/admin/danger-wipe', ['confirmPhrase' => 'WRONG', 'rootPassword' => $testRootPass], $rootToken);
$rWipeBadPass = httpReq('POST', '/api/admin/danger-wipe', ['confirmPhrase' => 'DESTROY ALL DATA', 'rootPassword' => 'WrongPassword'], $rootToken);
$rWipeNonRoot = httpReq('POST', '/api/admin/danger-wipe', ['confirmPhrase' => 'DESTROY ALL DATA', 'rootPassword' => $testAdminPass], $adminToken);
$rWipeOk = httpReq('POST', '/api/admin/danger-wipe', ['confirmPhrase' => 'destroy all data', 'rootPassword' => $testRootPass], $rootToken);
$rAfterWipeDb = httpReq('GET', '/api/db', null, $rootToken)['json'] ?? [];
assertTrue(
    $rWipeBadPhrase['code'] === 400 &&
    $rWipeBadPass['code'] === 403 &&
    $rWipeNonRoot['code'] === 403 &&
    $rWipeOk['code'] === 200 &&
    count($rAfterWipeDb['students'] ?? ['x']) === 0 &&
    count($rAfterWipeDb['branches'] ?? []) === 1,
    'Danger Zone 3-step wipe wizard validates phrase & Root password, clears data, and resets fresh DB'
);

// 0-9 Rollover Versioning & Dynamic Update Changelog Dropdown Feed
require_once __DIR__ . '/../includes/functions.php';
assertTrue(
    incrementSemanticVersion('1.4.6', 'patch') === '1.4.7' &&
    incrementSemanticVersion('1.4.9', 'patch') === '1.5.0' &&
    incrementSemanticVersion('1.9.9', 'patch') === '2.0.0' &&
    incrementSemanticVersion('1.9.5', 'minor') === '2.0.0',
    'Semantic version rollover increments 0..9 per build-minor-major counter cleanly'
);

$origVerContent = @file_get_contents(__DIR__ . '/../version.txt');
$origNotesContent = @file_get_contents(__DIR__ . '/../config/release_notes.json');
$currentVer = trim((string)($origVerContent !== false ? $origVerContent : $expectedAppVersion));
$expectedNextVer = incrementSemanticVersion($currentVer, 'patch');
$rVerFeed = httpReq('GET', '/api/version');
$rRelPub = httpReq('POST', '/api/admin/versions', [
    'bumpType' => 'patch',
    'title' => 'Test Rollover Release',
    'notes' => "- Fixed attendance lock\n- Added update dropdown"
], $rootToken);
$rVerFeedAfter = httpReq('GET', '/api/version');
if ($origVerContent !== false) @file_put_contents(__DIR__ . '/../version.txt', $origVerContent);
if ($origNotesContent !== false) @file_put_contents(__DIR__ . '/../config/release_notes.json', $origNotesContent);
assertTrue(
    $rVerFeed['code'] === 200 &&
    is_array($rVerFeed['json']['updates'] ?? null) &&
    $rRelPub['code'] === 200 &&
    ($rRelPub['json']['version'] ?? '') === $expectedNextVer &&
    ($rVerFeedAfter['json']['version'] ?? '') === $expectedNextVer &&
    in_array('Fixed attendance lock', $rVerFeedAfter['json']['updates'] ?? [], true),
    'Version release updates central version cleanly and exposes concise dynamic bullet updates on /api/version'
);

// First-Time Setup Schema Creation + Custom Root Email/Password Provisioning
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/provisioning.php';
$setupTestDb = '/tmp/oxyfit_setup_verify_' . uniqid() . '.sqlite';
$setupPdo = new PDO('sqlite:' . $setupTestDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
runDatabaseMigrations($setupPdo);
ensureReservedAccounts($setupPdo, [
    'rootPassword' => 'CustomRoot#99',
    'rootEmail' => 'owner.root@academy.test',
    'rootName' => 'Owner Root',
    'adminPassword' => 'CustomAdmin#99',
    'adminEmail' => 'tenant@academy.test',
    'forceReset' => true
]);
$setupRootRow = $setupPdo->query("SELECT username, email, role FROM users WHERE LOWER(username) = 'root'")->fetch(PDO::FETCH_ASSOC);
$setupTables = $setupPdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
$schemaAuditOk = inspectSchemaAgainstCodebase($setupPdo);
@unlink($setupTestDb);
assertTrue(
    in_array('users', $setupTables, true) &&
    in_array('support_tickets', $setupTables, true) &&
    in_array('notifications', $setupTables, true) &&
    in_array('students', $setupTables, true) &&
    empty($schemaAuditOk['needsMigration']) &&
    ($setupRootRow['username'] ?? '') === 'root' &&
    ($setupRootRow['email'] ?? '') === 'owner.root@academy.test' &&
    ($setupRootRow['role'] ?? '') === 'root',
    'First-time wizard provisioning creates all schema tables/columns and configures default root user with custom email/password'
);

// Re-authenticate Root & Admin after Danger Wipe cleared sessions table
$rootToken = httpReq('POST', '/api/login', ['username' => 'root', 'password' => $testRootPass])['json']['token'] ?? '';
$adminToken = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $testAdminPass])['json']['token'] ?? '';

// Drag-and-drop branch reordering & single-branch default invariant + Admin/Root login/password reset
$rBrNorth2 = httpReq('POST', '/api/branches', ['name' => 'North Branch Reorder Test', 'code' => 'NRT', 'city' => 'Delhi', 'institutionId' => 'inst_default'], $rootToken);
$rBrReorder = httpReq('POST', '/api/branches/reorder', ['orderedIds' => ['NRT', 'HQ'], 'institutionId' => 'inst_default'], $adminToken);
$reorderedTop = $rBrReorder['json']['branches'][0] ?? [];
$rBrRestoreHq = httpReq('POST', '/api/branches/reorder', ['orderedIds' => ['HQ', 'NRT'], 'institutionId' => 'inst_default'], $rootToken);
$rBrDelNrt = httpReq('DELETE', '/api/branches?id=NRT&institutionId=inst_default', null, $rootToken);
assertTrue(
    $rBrNorth2['code'] === 200 &&
    $rBrReorder['code'] === 200 &&
    ($reorderedTop['id'] ?? '') === 'NRT' &&
    (int)($reorderedTop['isDefault'] ?? 0) === 1 &&
    $rBrRestoreHq['code'] === 200 &&
    $rBrDelNrt['code'] === 200 &&
    (int)($rBrDelNrt['json']['branches'][0]['isDefault'] ?? 0) === 1,
    'Branch drag-and-drop reorder sets top branch as Default and preserves default when single branch remains'
);

$rCreateSubStaff = httpReq('POST', '/api/staff', ['name' => 'Resettable Staff', 'role' => 'staff', 'branchId' => 'HQ', 'password' => 'InitPass#123'], $adminToken);
$subStaffId = $rCreateSubStaff['json']['id'] ?? '';
$rAdminResetStaff = httpReq('POST', '/api/staff/reset-password', ['userId' => $subStaffId, 'newPassword' => 'AdminUpdated#456'], $adminToken);
$rAdminResetAdminBlocked = httpReq('POST', '/api/staff/reset-password', ['userId' => 'admin', 'newPassword' => 'HackAdmin#123'], $adminToken);
$rAdminResetRootBlocked = httpReq('POST', '/api/staff/reset-password', ['userId' => 'root', 'newPassword' => 'HackRoot#123'], $adminToken);
$rRootResetAdminOk = httpReq('POST', '/api/staff/reset-password', ['userId' => 'admin', 'newPassword' => 'RootUpdatedAdm#789'], $rootToken);
$rSubStaffLoginOk = httpReq('POST', '/api/login', ['username' => $rCreateSubStaff['json']['username'] ?? '', 'password' => 'AdminUpdated#456']);
$rAdminLoginNewOk = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => 'RootUpdatedAdm#789']);
assertTrue(
    $rCreateSubStaff['code'] === 200 &&
    $rAdminResetStaff['code'] === 200 &&
    $rAdminResetAdminBlocked['code'] === 403 &&
    $rAdminResetRootBlocked['code'] === 403 &&
    $rRootResetAdminOk['code'] === 200 &&
    $rSubStaffLoginOk['code'] === 200 &&
    $rAdminLoginNewOk['code'] === 200,
    'Admin resets subordinate login/password cleanly while blocked from Admin/Root, and Root resets Admin and all accounts'
);

// Canonical 8-role model, root/admin ordering, password reset links & self-service reset flow
// Re-use the fresh Admin session (the previous token was revoked by Root's password reset above)
$adminToken = $rAdminLoginNewOk['json']['token'] ?? $adminToken;
// A Root-issued password is temporary: the server blocks every write until the owner rotates it.
$rAdminBlockedBeforeRotate = httpReq('POST', '/api/enquiries', ['name' => 'Blocked Lead', 'phone' => '9000000099'], $adminToken);
$rAdminRotate = httpReq('POST', '/api/auth/change-password', ['currentPassword' => 'RootUpdatedAdm#789', 'newPassword' => 'Tenant!Rotated#2026x'], $adminToken);
assertTrue(
    !empty($rAdminLoginNewOk['json']['user']['mustChangePassword']) &&
    $rAdminBlockedBeforeRotate['code'] === 403 &&
    ($rAdminBlockedBeforeRotate['json']['code'] ?? '') === 'password_change_required' &&
    $rAdminRotate['code'] === 200,
    'Root-reset password forces a change: writes are blocked server-side (403) until the user rotates it'
);
$adminListAfter = httpReq('GET', '/api/staff', null, $adminToken);
$adminFirstRow = $adminListAfter['json']['users'][0] ?? [];
assertTrue(
    $adminListAfter['code'] === 200 &&
    strtolower((string)($adminFirstRow['username'] ?? '')) === 'admin' &&
    ($adminFirstRow['roleLabel'] ?? 'ADMIN') === 'ADMIN',
    'Admin /api/staff lists @admin (ADMIN) as the primary top row'
);

$rootListAfter = httpReq('GET', '/api/staff', null, $rootToken);
$rootFirstRow = $rootListAfter['json']['users'][0] ?? [];
assertTrue(
    $rootListAfter['code'] === 200 &&
    strtolower((string)($rootFirstRow['username'] ?? '')) === 'root' &&
    ($rootFirstRow['roleLabel'] ?? 'ROOT') === 'ROOT',
    'Root /api/staff lists @root (ROOT) as the primary top row'
);

$rInvalidRole = httpReq('POST', '/api/staff', ['name' => 'Bad Role', 'email' => 'badrole@academy.test', 'password' => 'Pass@1234', 'role' => 'wizard', 'branchId' => 'HQ'], $adminToken);
$rAdminAssignAdmin = httpReq('POST', '/api/staff', ['name' => 'Rogue Admin', 'email' => 'rogueadmin@academy.test', 'password' => 'Pass@1234', 'role' => 'admin', 'branchId' => 'HQ'], $adminToken);
$rAdminAssignRoot = httpReq('POST', '/api/staff', ['name' => 'Rogue Root', 'email' => 'rogueroot@academy.test', 'password' => 'Pass@1234', 'role' => 'root', 'branchId' => 'HQ'], $rootToken);
assertTrue(
    $rInvalidRole['code'] === 400 && $rAdminAssignAdmin['code'] === 403 && $rAdminAssignRoot['code'] === 403,
    'Invalid roles are rejected (400), Admin cannot assign admin (403), and root role is always unassignable (403)'
);

$rResetTarget = httpReq('POST', '/api/staff', [
    'name' => 'Reset Link Target',
    'username' => 'reset_target',
    'email' => 'reset_target@academy.test',
    'password' => 'OriginalPass#1',
    'role' => 'instructor',
    'branchId' => 'HQ'
], $adminToken);
$resetTargetId = $rResetTarget['json']['id'] ?? '';
$rPlaceholderTarget = httpReq('POST', '/api/staff', [
    'name' => 'Placeholder Email User',
    'username' => 'placeholder_target',
    'password' => 'OriginalPass#2',
    'role' => 'viewer',
    'branchId' => 'HQ'
], $adminToken);
$placeholderTargetId = $rPlaceholderTarget['json']['id'] ?? '';
$rSendResetNonRoot = httpReq('POST', '/api/staff/send-reset-link', ['userId' => $resetTargetId], $adminToken);
$rSendResetPlaceholder = httpReq('POST', '/api/staff/send-reset-link', ['userId' => $placeholderTargetId], $rootToken);
$rSendResetValid = httpReq('POST', '/api/staff/send-reset-link', ['userId' => $resetTargetId], $rootToken);
$rSendResetProtected = httpReq('POST', '/api/staff/send-reset-link', ['userId' => 'admin'], $rootToken);
assertTrue(
    $rResetTarget['code'] === 200 &&
    $rPlaceholderTarget['code'] === 200 &&
    $rSendResetNonRoot['code'] === 403 &&
    $rSendResetPlaceholder['code'] === 400 &&
    in_array($rSendResetValid['code'], [200, 502], true) &&
    ($rSendResetValid['code'] === 200 ? !empty($rSendResetValid['json']['resetLink']) : ($rSendResetValid['json']['emailSent'] ?? null) === false) &&
    $rSendResetProtected['code'] === 400,
    'Send Reset Link is Root-only (Admin 403), requires a real email (400), and generates/sends for valid targets (Root can reset Admin directly)'
);

// Self-service request-reset always returns a generic response (no account enumeration)
$rReqResetNoCaptcha = httpReq('POST', '/api/auth/request-reset', ['identifier' => 'nobody_here_xyz']);
$capReset1 = httpReq('GET', '/api/public/captcha')['json'] ?? [];
$ansReset1 = (int)($capReset1['num1'] ?? 0) + (int)($capReset1['num2'] ?? 0);
$rReqResetUnknown = httpReq('POST', '/api/auth/request-reset', [
    'identifier' => 'nobody_here_xyz',
    'captchaToken' => $capReset1['captchaToken'] ?? ($capReset1['token'] ?? ''),
    'captchaAnswer' => $ansReset1,
]);
$capReset2 = httpReq('GET', '/api/public/captcha')['json'] ?? [];
$ansReset2 = (int)($capReset2['num1'] ?? 0) + (int)($capReset2['num2'] ?? 0);
$rReqResetKnown = httpReq('POST', '/api/auth/request-reset', [
    'identifier' => 'reset_target',
    'captchaToken' => $capReset2['captchaToken'] ?? ($capReset2['token'] ?? ''),
    'captchaAnswer' => $ansReset2,
]);
assertTrue(
    $rReqResetNoCaptcha['code'] === 400 &&
    $rReqResetUnknown['code'] === 200 &&
    $rReqResetKnown['code'] === 200 &&
    ($rReqResetUnknown['json']['message'] ?? '') === ($rReqResetKnown['json']['message'] ?? '') &&
    strpos((string)($rReqResetUnknown['json']['message'] ?? ''), 'If an account with that information exists') === 0,
    'Self-service /auth/request-reset requires captcha and returns the same generic message for unknown and known identifiers'
);

// Valid one-time reset token flow (insert token directly, as email transport is unavailable in the test sandbox)
$pwdResetDb = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$plainResetToken = bin2hex(random_bytes(32));
$pwdResetDb->prepare("INSERT INTO password_resets (id, userId, institutionId, tokenHash, expiresAt, usedAt, requestedBy, createdAt) VALUES (?, ?, ?, ?, ?, NULL, ?, ?)")
    ->execute(['pwr_test_' . bin2hex(random_bytes(4)), $resetTargetId, 'inst_default', hash('sha256', $plainResetToken), date('c', time() + 3600), 'test', date('c')]);
$rResetBadToken = httpReq('POST', '/api/auth/reset-password', ['token' => 'deadbeef', 'newPassword' => 'NewResetPass#1', 'confirmPassword' => 'NewResetPass#1']);
$rResetWeakPass = httpReq('POST', '/api/auth/reset-password', ['token' => $plainResetToken, 'newPassword' => 'short', 'confirmPassword' => 'short']);
$rResetMismatch = httpReq('POST', '/api/auth/reset-password', ['token' => $plainResetToken, 'newPassword' => 'NewResetPass#1', 'confirmPassword' => 'DifferentPass#2']);
$rResetOk = httpReq('POST', '/api/auth/reset-password', ['token' => $plainResetToken, 'newPassword' => 'NewResetPass#1', 'confirmPassword' => 'NewResetPass#1']);
$rResetReuse = httpReq('POST', '/api/auth/reset-password', ['token' => $plainResetToken, 'newPassword' => 'AnotherPass#2', 'confirmPassword' => 'AnotherPass#2']);
$rResetOldLogin = httpReq('POST', '/api/login', ['username' => 'reset_target', 'password' => 'OriginalPass#1']);
$rResetNewLogin = httpReq('POST', '/api/login', ['username' => 'reset_target', 'password' => 'NewResetPass#1']);
assertTrue(
    $rResetBadToken['code'] === 400 &&
    $rResetWeakPass['code'] === 400 &&
    $rResetMismatch['code'] === 400 &&
    $rResetOk['code'] === 200 &&
    ($rResetOk['json']['success'] ?? false) === true &&
    $rResetReuse['code'] === 400 &&
    $rResetOldLogin['code'] === 401 &&
    $rResetNewLogin['code'] === 200,
    'Password reset token flow validates input, updates login credentials, and enforces single-use tokens'
);

// Root/Admin accounts are exempt from user-management notifications
$adminUserId = '';
$rootUserId = '';
foreach (($rootListAfter['json']['users'] ?? []) as $usrRow) {
    $un = strtolower((string)($usrRow['username'] ?? ''));
    if ($un === 'admin') $adminUserId = (string)($usrRow['id'] ?? '');
    if ($un === 'root') $rootUserId = (string)($usrRow['id'] ?? '');
}
$rRootNotifyAdmin = httpReq('POST', '/api/notifications/send', [
    'userId' => $adminUserId, 'eventCode' => 'announcement', 'channel' => 'inapp', 'messageText' => 'Should be blocked'
], $rootToken);
$rRootNotifyRoot = httpReq('POST', '/api/notifications/send', [
    'userId' => $rootUserId, 'eventCode' => 'announcement', 'channel' => 'inapp', 'messageText' => 'Should be blocked'
], $rootToken);
assertTrue(
    $rRootNotifyAdmin['code'] === 403 && $rRootNotifyRoot['code'] === 403,
    'Root and Admin accounts are exempt (403) from user-management notifications even when Root sends them'
);

// Security Hardening Verification: Cron Auth, Upload Magic Bytes, CSV Formula Neutralization, SSRF & Cross-Tenant IDOR
$adminTokenNew = $rAdminLoginNewOk['json']['token'] ?? '';
$rCronUnauth = httpReq('GET', '/api/cron/update');
$rCronAdminBlock = httpReq('GET', '/api/cron/update', null, $adminTokenNew);
assertTrue(
    $rCronUnauth['code'] === 403 && $rCronAdminBlock['code'] === 403,
    'Unauthenticated & non-Root HTTP access to /api/cron/update is blocked (403)'
);

$fakePngHtml = 'data:image/png;base64,' . base64_encode('<script>alert(1)</script>');
$realPngBytes = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR");
$upBad = validateUploadedFileData($fakePngHtml, 102400, ['image/png']);
$upGood = validateUploadedFileData($realPngBytes, 102400, ['image/png']);
assertTrue(
    $upBad['valid'] === false &&
    $upGood['valid'] === true &&
    sanitizeCsvCell('=CMD|"/C calc"!A0') === "'=CMD|\"/C calc\"!A0" &&
    sanitizeCsvCell('+2+2') === "'+2+2" &&
    sanitizeCsvCell('-500.50') === '-500.50',
    'Upload magic-byte verification rejects spoofed payloads and CSV export neutralizes formula injection'
);

$rSsrfWaBlock = httpReq('POST', '/api/whatsapp/config', [
    'provider' => 'approved_bsp',
    'apiBaseUrl' => 'https://169.254.169.254/latest/meta-data/'
], $adminTokenNew);
assertTrue(
    !isSafeExternalHttpUrl('http://127.0.0.1:8080', false) &&
    !isSafeExternalHttpUrl('https://169.254.169.254/latest', true) &&
    !isSafeExternalHttpUrl('https://10.0.0.5/api', true) &&
    isSafeExternalHttpUrl('https://example.com/v1/messages', true) &&
    $rSsrfWaBlock['code'] === 400,
    'SSRF protection blocks private, loopback, and cloud metadata endpoints'
);

// Cross-Tenant IDOR Guard Verification
$rInstIdor = httpReq('POST', '/api/institutions', ['id' => 'inst_idor', 'name' => 'IDOR Test Inst', 'code' => 'IDOR'], $rootToken);
$rTenantBAdm = httpReq('POST', '/api/staff', [
    'institutionId' => 'inst_idor',
    'name' => 'Tenant IDOR Admin',
    'username' => 'idor_admin_' . rand(100, 999),
    'password' => 'IdorPass#123',
    'role' => 'tenant_admin',
    'branchId' => 'HQ'
], $rootToken);
$tenantBToken = httpReq('POST', '/api/login', ['username' => $rTenantBAdm['json']['username'] ?? '', 'password' => 'IdorPass#123'])['json']['token'] ?? '';
$rDefSmtp = httpReq('POST', '/api/smtp-profiles', ['id' => 'smtp_default_owned', 'name' => 'Default SMTP', 'host' => 'smtp.example.com'], $adminTokenNew);
$rIdorSmtp = httpReq('POST', '/api/smtp-profiles', ['id' => 'smtp_default_owned', 'name' => 'Hijacked SMTP', 'host' => 'evil.example.com'], $tenantBToken);
$rDefVendor = httpReq('POST', '/api/vendors', ['id' => 'vnd_default_owned', 'name' => 'Original Vendor', 'branchId' => 'HQ'], $adminTokenNew);
$rIdorVendor = httpReq('POST', '/api/vendors', ['id' => 'vnd_default_owned', 'name' => 'Hijacked Vendor', 'branchId' => 'HQ'], $tenantBToken);
assertTrue(
    $rInstIdor['code'] === 200 &&
    $rTenantBAdm['code'] === 200 &&
    $rDefSmtp['code'] === 200 &&
    $rIdorSmtp['code'] === 403 &&
    $rDefVendor['code'] === 200 &&
    $rIdorVendor['code'] === 403,
    'Cross-tenant REPLACE/UPSERT IDOR attempts against SMTP profiles and vendors are blocked (403)'
);

// ID Card QR Verify / Dynamic Branch Branding (item 17)
$rBrBrand = httpReq('POST', '/api/branches', [
    'name' => 'Branded Branch',
    'code' => 'BRB',
    'city' => 'Pune',
    'state' => 'Maharashtra',
    'address' => '12 FC Road',
    'phone' => '+91 98765 43210',
    'email' => 'branded.branch@oxyfit.test',
    'logoUrl' => 'assets/oxyfit-icon.png',
    'accentColor' => '#123abc',
    'institutionId' => 'inst_default'
], $rootToken);
$rBrBrandRow = null;
foreach (($rBrBrand['json']['branches'] ?? []) as $bRow) {
    if (($bRow['code'] ?? '') === 'BRB') { $rBrBrandRow = $bRow; break; }
}
$rBrBadBrand = httpReq('POST', '/api/branches', [
    'name' => 'Sanitized Branch',
    'code' => 'SNZ',
    'email' => 'not-an-email',
    'logoUrl' => 'javascript:alert(1)',
    'accentColor' => 'red',
    'institutionId' => 'inst_default'
], $rootToken);
$rBrBadRow = null;
foreach (($rBrBadBrand['json']['branches'] ?? []) as $bRow) {
    if (($bRow['code'] ?? '') === 'SNZ') { $rBrBadRow = $bRow; break; }
}
assertTrue(
    $rBrBrand['code'] === 200 &&
    $rBrBrandRow !== null &&
    ($rBrBrandRow['phone'] ?? '') === '+91 98765 43210' &&
    ($rBrBrandRow['email'] ?? '') === 'branded.branch@oxyfit.test' &&
    ($rBrBrandRow['logoUrl'] ?? '') === 'assets/oxyfit-icon.png' &&
    ($rBrBrandRow['accentColor'] ?? '') === '#123abc' &&
    $rBrBadBrand['code'] === 200 &&
    $rBrBadRow !== null &&
    ($rBrBadRow['email'] ?? '') === '' &&
    ($rBrBadRow['logoUrl'] ?? '') === '' &&
    ($rBrBadRow['accentColor'] ?? '') === '#d90429',
    'Branch ID-card branding (contact email, logo, accent color) persists for Root and unsafe values are sanitized'
);

$rBrandStd = httpReq('POST', '/api/students', [
    'branchId' => 'BRB',
    'firstName' => 'Ishan',
    'lastName' => 'Rao',
    'phone' => '9876512340',
    'email' => 'ishan.rao@oxyfit.test',
    'belt' => 'Blue Belt'
], $rootToken);
$brandStdId = $rBrandStd['json']['studentId'] ?? '';
$rBrandVerify = httpReq('GET', '/api/public/verify-athlete?id=' . urlencode($brandStdId));
$bv = $rBrandVerify['json']['member'] ?? [];
assertTrue(
    $brandStdId !== '' &&
    $rBrandVerify['code'] === 200 &&
    !empty($rBrandVerify['json']['verified']) &&
    ($bv['branchName'] ?? '') === 'Branded Branch' &&
    strpos((string)($bv['branchAddress'] ?? ''), '12 FC Road') !== false &&
    strpos((string)($bv['branchAddress'] ?? ''), 'Pune') !== false &&
    ($bv['branchPhone'] ?? '') === '+91 98765 43210' &&
    ($bv['branchEmail'] ?? '') === 'branded.branch@oxyfit.test' &&
    ($bv['branchLogo'] ?? '') === 'assets/oxyfit-icon.png' &&
    !empty($bv['brandTitle']) &&
    !empty($bv['brandLogo']) &&
    array_key_exists('idCardShowContact', $bv) &&
    array_key_exists('contactPhone', $bv) &&
    !isset($rBrandVerify['json']['profile']) &&
    !isset($bv['phone']) &&
    !isset($bv['email']),
    'Public verify-athlete exposes dynamic branch/logo/contact branding without leaking personal contact details'
);
httpReq('DELETE', '/api/branches?id=BRB&institutionId=inst_default', null, $rootToken);
httpReq('DELETE', '/api/branches?id=SNZ&institutionId=inst_default', null, $rootToken);

// Payment Gateway provider links (Razorpay / Stripe / Cashfree / BillDesk) & BillDesk deep config
$rBdCfg = httpReq('POST', '/api/admin/payment-gateway', [
    'enabled' => true,
    'provider' => 'billdesk',
    'mode' => 'test',
    'keyId' => 'BD_KEY_001',
    'keySecret' => 'BD_SECRET_001',
    'clientId' => 'BD_CLIENT_001',
    'hmacKey' => 'BD_HMAC_001',
    'merchantId' => 'BD_MERCH_001',
    'itemCode' => 'FEE',
    'merchantLogo' => 'https://cdn.oxyfit.test/logo.png',
    'sdkBase' => 'https://uat.billdesk.com/jssdk/v1/dist/',
    'childWindow' => true,
    'retryCount' => 4
], $rootToken);
$rBdGet = httpReq('GET', '/api/admin/payment-gateway', null, $rootToken);
$bdGw = $rBdGet['json']['gateway'] ?? [];
$bdLinks = $rBdGet['json']['links'] ?? [];
assertTrue(
    $rBdCfg['code'] === 200 &&
    $rBdCfg['json']['providerReady'] === true &&
    ($bdGw['provider'] ?? '') === 'billdesk' &&
    ($bdGw['clientId'] ?? '') === 'BD_CLIENT_001' &&
    ($bdGw['hmacKey'] ?? '') === 'BD_HMAC_001' &&
    ($bdGw['merchantId'] ?? '') === 'BD_MERCH_001' &&
    ($bdGw['itemCode'] ?? '') === 'FEE' &&
    !empty($bdGw['childWindow']) &&
    (int)($bdGw['retryCount'] ?? 0) === 4 &&
    !empty($bdLinks['billdesk']['webhookUrl']) &&
    !empty($bdLinks['billdesk']['returnUrl']) &&
    strpos((string)($bdLinks['billdesk']['webhookUrl'] ?? ''), '/api/public/payment-webhook/billdesk') !== false &&
    !empty($bdLinks['razorpay']['webhookUrl']) &&
    !empty($bdLinks['stripe']['returnUrl']) &&
    !empty($bdLinks['cashfree']['webhookUrl']),
    'Root configures BillDesk gateway deeply (client/hmac/merchant/sdkBase/childWindow/retry) and GET exposes provider-ready + webhook/return links for all four providers'
);
$rBdBadSdk = httpReq('POST', '/api/admin/payment-gateway', [
    'enabled' => true, 'provider' => 'billdesk', 'mode' => 'test', 'sdkBase' => 'http://evil.example/sdk/'
], $rootToken);
assertTrue($rBdBadSdk['code'] === 400, 'BillDesk SDK base URL rejects non-https origins');

$rAdminViewBd = httpReq('GET', '/api/admin/payment-gateway', null, $adminToken);
$bdAdminGw = $rAdminViewBd['json']['gateway'] ?? [];
assertTrue(
    $rAdminViewBd['code'] === 200 &&
    ($bdAdminGw['keySecret'] ?? '') === '••••••••' &&
    ($bdAdminGw['hmacKey'] ?? '') === '••••••••',
    'Tenant Admin view of payment gateway masks secrets'
);

httpReq('POST', '/api/admin/payment-gateway', [
    'enabled' => true, 'provider' => 'razorpay', 'mode' => 'test', 'keyId' => 'rzp_test_123456'
], $rootToken);

// UPI Details Panel (branding / payee / VPA) for institution
$rUpiSave = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default',
    'upiId' => 'oxyfit.hq@upi',
    'upiPayeeName' => 'OxyFit Academy',
    'upiBrandName' => 'OxyFit HQ',
    'upiLogoUrl' => 'https://cdn.oxyfit.test/upi-logo.png',
    'upiBranchLabel' => 'HQ Desk',
    'upiEnabled' => true,
    'bankName' => 'ICICI Bank',
    'bankAccountName' => 'OxyFit Academy',
    'bankAccountNumber' => '000111222333',
    'bankIfsc' => 'ICIC0000456',
    'paymentInstructions' => 'Scan UPI QR or transfer and share UTR.'
], $rootToken);
$rUpiGet = httpReq('GET', '/api/tenant/bank-details?institutionId=inst_default', null, $rootToken);
$upiRow = $rUpiGet['json']['bankDetails'] ?? [];
assertTrue(
    $rUpiSave['code'] === 200 &&
    $rUpiGet['code'] === 200 &&
    ($upiRow['upiId'] ?? '') === 'oxyfit.hq@upi' &&
    ($upiRow['upiPayeeName'] ?? '') === 'OxyFit Academy' &&
    ($upiRow['upiBrandName'] ?? '') === 'OxyFit HQ' &&
    ($upiRow['upiLogoUrl'] ?? '') === 'https://cdn.oxyfit.test/upi-logo.png' &&
    ($upiRow['upiBranchLabel'] ?? '') === 'HQ Desk' &&
    ($upiRow['upiEnabled'] ?? false) === true &&
    ($upiRow['bankIfsc'] ?? '') === 'ICIC0000456',
    'Dedicated UPI details panel persists VPA, payee name, branding, logo, branch label and enabled flag'
);

// Member payment flows: manual bank transfer (UTR mandatory) + dynamic UPI order/QR payload + verify
// Danger Zone wipe cleared earlier sessions/students, so provision a fresh student + member login.
$rPayStd = httpReq('POST', '/api/students', [
    'branchId' => 'HQ',
    'firstName' => 'Payal',
    'lastName' => 'Member',
    'phone' => '9899988888',
    'email' => 'payal.member@example.com',
    'belt' => 'White Belt',
    'monthlyFee' => 1500
], $adminToken);
$payStdId = $rPayStd['json']['studentId'] ?? '';
$rPayMemUser = httpReq('POST', '/api/staff', [
    'name' => 'Payal Member',
    'email' => 'payal.member@example.com',
    'password' => 'MemberPass@123',
    'role' => 'member',
    'branchId' => 'HQ',
    'linkedStudentId' => $payStdId
], $adminToken);
$payMemLogin = httpReq('POST', '/api/login', ['username' => $rPayMemUser['json']['username'] ?? '', 'password' => 'MemberPass@123']);
$memToken = $payMemLogin['json']['token'] ?? '';

$rMemUpiOv = httpReq('GET', '/api/member/overview', null, $memToken);
$memUpiBank = $rMemUpiOv['json']['bankDetails'] ?? [];
assertTrue(
    $rMemUpiOv['code'] === 200 &&
    ($memUpiBank['upiId'] ?? '') === 'oxyfit.hq@upi' &&
    ($memUpiBank['upiPayeeName'] ?? '') === 'OxyFit Academy' &&
    ($memUpiBank['upiBrandName'] ?? '') === 'OxyFit HQ' &&
    ($memUpiBank['upiEnabled'] ?? false) === true &&
    isset($rMemUpiOv['json']['paymentGateway']),
    'Member overview exposes UPI payment panel branding and gateway status for QR / checkout'
);

// Partial payments: members must pay the server-computed payable amount unless an admin/manager approves otherwise.
$payableNow = (float)($rMemUpiOv['json']['dues']['payable'] ?? 0);
$rOddAmount = httpReq('POST', '/api/member/payments/initiate', ['amount' => $payableNow + 37, 'paymentMode' => 'upi'], $memToken);
$rFullAmount = $payableNow > 0 ? httpReq('POST', '/api/member/payments/initiate', ['amount' => $payableNow, 'paymentMode' => 'upi'], $memToken) : ['code' => 200];
$rPartReq = httpReq('POST', '/api/member/partial-payment', ['amount' => 600, 'reason' => 'Paying the rest next week'], $memToken);
$rPartReqDup = httpReq('POST', '/api/member/partial-payment', ['amount' => 500, 'reason' => 'Again'], $memToken);
$rPartMemberDecide = httpReq('POST', '/api/admin/partial-payments/decide', ['decision' => 'approve', 'id' => $rPartReq['json']['id'] ?? ''], $memToken);
$rPartList = httpReq('GET', '/api/admin/partial-payments?status=requested', null, $adminToken);
$rPartApprove = httpReq('POST', '/api/admin/partial-payments/decide', ['decision' => 'approve', 'id' => $rPartReq['json']['id'] ?? '', 'approvedAmount' => 100000], $adminToken);
$rPartAmount = httpReq('POST', '/api/member/payments/initiate', ['amount' => 600, 'paymentMode' => 'upi'], $memToken);
assertTrue(
    $rOddAmount['code'] === 400 && $rFullAmount['code'] === 200 &&
    $rPartReq['code'] === 200 && $rPartReqDup['code'] === 409 && $rPartMemberDecide['code'] === 403 &&
    in_array($rPartReq['json']['id'] ?? '', array_column($rPartList['json']['requests'] ?? [], 'id'), true) &&
    $rPartApprove['code'] === 200 && $rPartAmount['code'] === 200,
    'Members cannot change the payable amount until an admin/manager approves a partial payment request'
);

// UPI without UTR: awaiting_payment -> member taps "I have paid" -> verifying -> admin approves without UTR -> paid
$rNoUtrInit = httpReq('POST', '/api/member/payments/initiate', ['amount' => 450, 'paymentMode' => 'upi'], $memToken);
$noUtrOrder = $rNoUtrInit['json']['orderId'] ?? '';
$rNoUtrSt1 = httpReq('GET', '/api/member/payments/status?orderId=' . urlencode($noUtrOrder), null, $memToken);
$rNoUtrConfirm = httpReq('POST', '/api/member/payments/verify', ['orderId' => $noUtrOrder], $memToken);
$rNoUtrSt2 = httpReq('GET', '/api/member/payments/status?orderId=' . urlencode($noUtrOrder), null, $memToken);
$rNoUtrApprove = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $noUtrOrder, 'action' => 'approve'], $adminToken);
$rNoUtrSt3 = httpReq('GET', '/api/member/payments/status?orderId=' . urlencode($noUtrOrder), null, $memToken);
assertTrue(
    $rNoUtrInit['code'] === 200 && ($rNoUtrSt1['json']['stage'] ?? '') === 'awaiting_payment' &&
    $rNoUtrConfirm['code'] === 200 && ($rNoUtrSt2['json']['stage'] ?? '') === 'verifying' &&
    $rNoUtrApprove['code'] === 200 && ($rNoUtrSt3['json']['stage'] ?? '') === 'paid' && ($rNoUtrSt3['json']['invoiceId'] ?? '') !== '',
    'UPI payments need no UTR: status moves awaiting_payment -> verifying -> paid with a server-issued receipt'
);

$rBtNoRef = httpReq('POST', '/api/member/payments/initiate', ['amount' => 1200, 'paymentMode' => 'bank_transfer'], $memToken);
$btRef = 'UTRBT' . strtoupper(bin2hex(random_bytes(4)));
$rBtOk = httpReq('POST', '/api/member/payments/initiate', ['amount' => 1200, 'paymentMode' => 'bank_transfer', 'transactionRef' => $btRef], $memToken);
$rBtDup = httpReq('POST', '/api/member/payments/initiate', ['amount' => 1200, 'paymentMode' => 'bank_transfer', 'transactionRef' => $btRef], $memToken);
$btOrderId = $rBtOk['json']['orderId'] ?? '';
$rBtQueue = httpReq('GET', '/api/admin/payment-orders?status=pending&provider=bank_transfer', null, $rootToken);
$btQueueIds = array_column($rBtQueue['json']['orders'] ?? [], 'id');
$rBtSelfVerify = httpReq('POST', '/api/member/payments/verify', ['orderId' => $btOrderId], $memToken);
$rBtApprove = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $btOrderId, 'action' => 'approve'], $rootToken);
$rBtApproveAgain = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $btOrderId, 'action' => 'approve'], $rootToken);
$btInvoiceId = $rBtApprove['json']['invoiceId'] ?? '';
$btRef2 = 'UTRBT' . strtoupper(bin2hex(random_bytes(4)));
$rBtSecond = httpReq('POST', '/api/member/payments/initiate', ['amount' => 500, 'paymentMode' => 'bank_transfer', 'transactionRef' => $btRef2], $memToken);
$btOrderId2 = $rBtSecond['json']['orderId'] ?? '';
$rBtApproveReuse = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $btOrderId2, 'action' => 'approve', 'transactionRef' => $btRef], $rootToken);
assertTrue(
    $rBtNoRef['code'] === 400 &&
    $rBtOk['code'] === 200 &&
    ($rBtOk['json']['status'] ?? '') === 'pending' &&
    $btOrderId !== '' &&
    $rBtDup['code'] === 400 &&
    $rBtQueue['code'] === 200 && in_array($btOrderId, $btQueueIds, true) &&
    $rBtSelfVerify['code'] === 200 && ($rBtSelfVerify['json']['status'] ?? '') === 'pending' &&
    $rBtApprove['code'] === 200 &&
    ($rBtApprove['json']['status'] ?? '') === 'paid' &&
    $btInvoiceId !== '' &&
    ($rBtApprove['json']['alreadyRecorded'] ?? true) === false &&
    $rBtApproveAgain['code'] === 200 &&
    ($rBtApproveAgain['json']['status'] ?? '') === 'paid' &&
    ($rBtApproveAgain['json']['invoiceId'] ?? '') === $btInvoiceId &&
    ($rBtApproveAgain['json']['alreadyRecorded'] ?? false) === true &&
    $rBtSecond['code'] === 200 &&
    $btOrderId2 !== '' &&
    $rBtApproveReuse['code'] === 400,
    'Manual bank transfer requires UTR reference, creates pending order, admin approval records the invoice once, and duplicate UTRs are rejected'
);

$rUpiInit = httpReq('POST', '/api/member/payments/initiate', ['amount' => 999, 'paymentMode' => 'upi', 'customerUpi' => 'payer@upi'], $memToken);
$upiOrderId = $rUpiInit['json']['orderId'] ?? '';
$upiPayload = (string)($rUpiInit['json']['upiPayloadUrl'] ?? '');
assertTrue(
    $rUpiInit['code'] === 200 &&
    ($rUpiInit['json']['status'] ?? '') === 'pending' &&
    $upiOrderId !== '' &&
    strpos($upiPayload, 'upi://pay?') === 0 &&
    strpos($upiPayload, 'pa=oxyfit.hq%40upi') !== false &&
    strpos($upiPayload, 'am=999.00') !== false &&
    ($rUpiInit['json']['upiPayeeName'] ?? '') === 'OxyFit Academy',
    'UPI payment initiation creates pending order with dynamic upi://pay QR payload (VPA, payee, amount)'
);
$rUpiPending = httpReq('POST', '/api/member/payments/verify', ['orderId' => $upiOrderId], $memToken);
$upiUtr = 'UTRUPI' . strtoupper(bin2hex(random_bytes(4)));
$rUpiSubmit = httpReq('POST', '/api/member/payments/verify', ['orderId' => $upiOrderId, 'transactionRef' => $upiUtr, 'customerUpi' => 'payer@upi'], $memToken);
$rUpiSubmitAgain = httpReq('POST', '/api/member/payments/verify', ['orderId' => $upiOrderId, 'transactionRef' => $upiUtr], $memToken);
$rUpiOther = httpReq('POST', '/api/member/payments/initiate', ['amount' => 120, 'paymentMode' => 'upi', 'customerUpi' => 'payer@upi'], $memToken);
$rUpiOtherId = $rUpiOther['json']['orderId'] ?? '';
$rUpiDup = httpReq('POST', '/api/member/payments/verify', ['orderId' => $rUpiOtherId, 'transactionRef' => $upiUtr], $memToken);
$rUpiApprove = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $upiOrderId, 'action' => 'approve'], $rootToken);
$rUpiPaidAgain = httpReq('POST', '/api/member/payments/verify', ['orderId' => $upiOrderId, 'transactionRef' => $upiUtr], $memToken);
assertTrue(
    $rUpiPending['code'] === 200 &&
    ($rUpiPending['json']['status'] ?? '') === 'pending' &&
    $rUpiSubmit['code'] === 200 &&
    ($rUpiSubmit['json']['status'] ?? '') === 'pending' &&
    ($rUpiSubmit['json']['transactionRef'] ?? '') === $upiUtr &&
    $rUpiSubmitAgain['code'] === 200 &&
    ($rUpiSubmitAgain['json']['status'] ?? '') === 'pending' &&
    $rUpiOtherId !== '' &&
    $rUpiDup['code'] === 400 &&
    $rUpiApprove['code'] === 200 &&
    ($rUpiApprove['json']['status'] ?? '') === 'paid' &&
    !empty($rUpiApprove['json']['invoiceId']) &&
    $rUpiPaidAgain['code'] === 200 &&
    ($rUpiPaidAgain['json']['status'] ?? '') === 'paid' &&
    ($rUpiPaidAgain['json']['invoiceId'] ?? '') === ($rUpiApprove['json']['invoiceId'] ?? '-'),
    'UPI order stays pending without UTR, submitting UTR keeps it pending for admin approval, duplicate UTRs are rejected, and approved orders report paid idempotently'
);

$rUpiDisabled = httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'upiEnabled' => false], $rootToken);
$rUpiBlocked = httpReq('POST', '/api/member/payments/initiate', ['amount' => 50, 'paymentMode' => 'upi'], $memToken);
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'upiEnabled' => true], $rootToken);
assertTrue(
    $rUpiDisabled['code'] === 200 && $rUpiBlocked['code'] === 400,
    'Disabling UPI blocks new UPI payment initiation'
);

// Section 4: UPI Pay Now — server-authoritative status, dynamic dues, isolation, no false success
$rSec4Ov = httpReq('GET', '/api/member/overview', null, $memToken);
$sec4Dues = $rSec4Ov['json']['dues'] ?? null;
assertTrue(
    $rSec4Ov['code'] === 200 &&
    is_array($sec4Dues) &&
    isset($sec4Dues['key'], $sec4Dues['payable']) &&
    is_numeric($sec4Dues['payable']) &&
    array_key_exists('dueAmount', $sec4Dues) &&
    array_key_exists('advanceAmount', $sec4Dues) &&
    array_key_exists('paid', $sec4Dues) &&
    in_array($sec4Dues['key'], ['upcoming', 'due', 'advance', 'paid'], true),
    'Member overview returns server-computed dues (status key, paid, due/advance and dynamic payable amount)'
);

$rSec4Init = httpReq('POST', '/api/member/payments/initiate', ['amount' => 321, 'paymentMode' => 'upi', 'customerUpi' => 'payer@upi'], $memToken);
$sec4OrderId = $rSec4Init['json']['orderId'] ?? '';
assertTrue(
    $rSec4Init['code'] === 200 &&
    $sec4OrderId !== '' &&
    !empty($rSec4Init['json']['statusUrl']) &&
    !empty($rSec4Init['json']['platformName']) &&
    array_key_exists('platformLogo', $rSec4Init['json'] ?? []) &&
    strpos((string)($rSec4Init['json']['message'] ?? ''), 'server') !== false,
    'UPI initiation response exposes server status URL and platform branding'
);

$rSec4StatusPending = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, $memToken);
$rSec4StatusAnon = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, '');
$rSec4StaffCreate = httpReq('POST', '/api/staff', ['name' => 'Sec4 Staff', 'username' => 'sec4_staff', 'email' => 'sec4staff@oxyfit.test', 'password' => 'Staff@1234', 'role' => 'staff', 'branchId' => 'HQ'], $adminToken);
$sec4StaffToken = httpReq('POST', '/api/login', ['username' => 'sec4_staff', 'password' => 'Staff@1234'])['json']['token'] ?? '';
$rSec4StatusStaff = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, $sec4StaffToken);
$rSec4StatusUnknown = httpReq('GET', '/api/member/payments/status?orderId=nonexistent-order-xyz', null, $memToken);
$rSec4StatusNoParam = httpReq('GET', '/api/member/payments/status', null, $memToken);
$rSec4ReturnCheck = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, $memToken);
assertTrue(
    $rSec4StatusPending['code'] === 200 &&
    ($rSec4StatusPending['json']['status'] ?? '') === 'pending' &&
    ($rSec4StatusPending['json']['isVerified'] ?? true) === false &&
    ($rSec4StatusPending['json']['invoiceId'] ?? 'x') === '' &&
    $rSec4StatusAnon['code'] === 401 &&
    $rSec4StatusStaff['code'] === 403 &&
    $rSec4StatusUnknown['code'] === 404 &&
    $rSec4StatusNoParam['code'] === 400 &&
    $rSec4ReturnCheck['code'] === 200 &&
    ($rSec4ReturnCheck['json']['status'] ?? '') === 'pending' &&
    ($rSec4ReturnCheck['json']['isVerified'] ?? true) === false,
    'UPI status endpoint is authenticated, owner/manager scoped, returns pending (not paid) before server verification, and never treats a return/refresh as success'
);

$rSec4StatusRootPending = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, $rootToken);
assertTrue(
    $rSec4StatusRootPending['code'] === 200 && ($rSec4StatusRootPending['json']['status'] ?? '') === 'pending',
    'Root can read authoritative pending status for a member payment order'
);

$rSec4Approve = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $sec4OrderId, 'action' => 'approve', 'transactionRef' => 'UTR-SEC4-321'], $rootToken);
$rSec4StatusPaid = httpReq('GET', '/api/member/payments/status?orderId=' . rawurlencode($sec4OrderId), null, $memToken);
assertTrue(
    $rSec4Approve['code'] === 200 &&
    ($rSec4Approve['json']['status'] ?? '') === 'paid' &&
    $rSec4StatusPaid['code'] === 200 &&
    ($rSec4StatusPaid['json']['status'] ?? '') === 'paid' &&
    ($rSec4StatusPaid['json']['isVerified'] ?? false) === true &&
    ($rSec4StatusPaid['json']['invoiceId'] ?? '') === ($rSec4Approve['json']['invoiceId'] ?? '-') &&
    (float)($rSec4StatusPaid['json']['amount'] ?? 0) === 321.0,
    'After admin server-side approval the status endpoint reports paid with matching receipt and amount'
);

$rSec4Zero = httpReq('POST', '/api/member/payments/initiate', ['amount' => 0, 'paymentMode' => 'upi'], $memToken);
$rSec4Neg = httpReq('POST', '/api/member/payments/initiate', ['amount' => -50, 'paymentMode' => 'upi'], $memToken);
$rSec4BadMode = httpReq('POST', '/api/member/payments/initiate', ['amount' => 50, 'paymentMode' => 'upi_manual_app'], $memToken);
assertTrue(
    $rSec4Zero['code'] === 400 && $rSec4Neg['code'] === 400 && $rSec4BadMode['code'] === 400,
    'UPI initiation rejects zero/negative amounts and invalid payment modes'
);

// Section 6: independent payment-method toggles (UPI / Net Banking / Bank Transfer)
$rToggleAllOff = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default', 'upiEnabled' => true, 'bankTransferEnabled' => true, 'netBankingEnabled' => true
], $rootToken);
$rToggleGetAll = httpReq('GET', '/api/tenant/bank-details?institutionId=inst_default', null, $rootToken);
$tgAll = $rToggleGetAll['json']['bankDetails'] ?? [];
assertTrue(
    $rToggleAllOff['code'] === 200 && $rToggleGetAll['code'] === 200 &&
    ($tgAll['upiEnabled'] ?? false) === true &&
    ($tgAll['bankTransferEnabled'] ?? false) === true &&
    ($tgAll['netBankingEnabled'] ?? false) === true,
    'Payment method toggles (UPI, Bank Transfer, Net Banking) round-trip independently in tenant bank details'
);

// Disable Bank Transfer only: bank transfer blocked; UPI and Net Banking still work.
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'bankTransferEnabled' => false], $rootToken);
$rBtOffBt = httpReq('POST', '/api/member/payments/initiate', ['amount' => 111, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'UTROFF1' . strtoupper(bin2hex(random_bytes(3)))], $memToken);
$rBtOffPayOnline = httpReq('POST', '/api/member/pay-online', ['amount' => 112, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'UTROFF2' . strtoupper(bin2hex(random_bytes(3)))], $memToken);
$rBtOffUpiStill = httpReq('POST', '/api/member/payments/initiate', ['amount' => 113, 'paymentMode' => 'upi', 'customerUpi' => 'payer@upi'], $memToken);
$nbRef1 = 'UTRnb1'. strtoupper(bin2hex(random_bytes(4)));
$rBtOffNbStill = httpReq('POST', '/api/member/payments/initiate', ['amount' => 114, 'paymentMode' => 'netbanking', 'transactionRef' => $nbRef1], $memToken);
$rBtOffOv = httpReq('GET', '/api/member/overview', null, $memToken);
$btOffFlags = $rBtOffOv['json']['bankDetails'] ?? [];
assertTrue(
    $rBtOffBt['code'] === 400 && stripos((string)($rBtOffBt['json']['error'] ?? ''), 'Bank transfer') !== false &&
    $rBtOffPayOnline['code'] === 400 &&
    $rBtOffUpiStill['code'] === 200 &&
    $rBtOffNbStill['code'] === 200 &&
    ($btOffFlags['bankTransferEnabled'] ?? true) === false &&
    ($btOffFlags['upiEnabled'] ?? false) === true &&
    ($btOffFlags['netBankingEnabled'] ?? false) === true,
    'Disabling Bank Transfer blocks only bank transfer (both initiate and pay-online) while UPI and Net Banking stay usable'
);

// Disable Net Banking only (bank transfer re-enabled): net banking blocked; UPI and Bank Transfer work.
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'bankTransferEnabled' => true, 'netBankingEnabled' => false], $rootToken);
$rNbOffNb = httpReq('POST', '/api/member/payments/initiate', ['amount' => 115, 'paymentMode' => 'netbanking', 'transactionRef' => 'UTRnb2' . strtoupper(bin2hex(random_bytes(4)))], $memToken);
$rNbOffPayOnline = httpReq('POST', '/api/member/pay-online', ['amount' => 116, 'paymentMode' => 'netbanking', 'transactionRef' => 'UTRnb3' . strtoupper(bin2hex(random_bytes(4)))], $memToken);
$rNbOffUpi = httpReq('POST', '/api/member/payments/initiate', ['amount' => 117, 'paymentMode' => 'upi', 'customerUpi' => 'payer@upi'], $memToken);
$rNbOffBt = httpReq('POST', '/api/member/payments/initiate', ['amount' => 118, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'UTRnb4' . strtoupper(bin2hex(random_bytes(4)))], $memToken);
assertTrue(
    $rNbOffNb['code'] === 400 && stripos((string)($rNbOffNb['json']['error'] ?? ''), 'Net Banking') !== false &&
    $rNbOffPayOnline['code'] === 400 &&
    $rNbOffUpi['code'] === 200 &&
    $rNbOffBt['code'] === 200,
    'Disabling Net Banking blocks only net banking while UPI and Bank Transfer stay usable'
);

// Disable UPI only (net banking re-enabled): UPI blocked; Net Banking and Bank Transfer work.
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'netBankingEnabled' => true, 'upiEnabled' => false], $rootToken);
$rUpiOffUpi = httpReq('POST', '/api/member/payments/initiate', ['amount' => 119, 'paymentMode' => 'upi'], $memToken);
$rUpiOffNb = httpReq('POST', '/api/member/payments/initiate', ['amount' => 120, 'paymentMode' => 'netbanking', 'transactionRef' => 'UTRnb5' . strtoupper(bin2hex(random_bytes(4)))], $memToken);
$rUpiOffBt = httpReq('POST', '/api/member/payments/initiate', ['amount' => 121, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'UTRnb6' . strtoupper(bin2hex(random_bytes(4)))], $memToken);
assertTrue(
    $rUpiOffUpi['code'] === 400 &&
    $rUpiOffNb['code'] === 200 &&
    $rUpiOffBt['code'] === 200,
    'Disabling UPI blocks only UPI while Net Banking and Bank Transfer stay usable'
);
// Restore all methods enabled.
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'upiEnabled' => true, 'bankTransferEnabled' => true, 'netBankingEnabled' => true], $rootToken);

// Net banking manual order lifecycle: pending -> admin filter -> approve -> Net Banking receipt recorded
httpReq('POST', '/api/tenant/bank-details', ['institutionId' => 'inst_default', 'netBankingEnabled' => true], $rootToken);
$nbRefLife = 'UTRnbL' . strtoupper(bin2hex(random_bytes(4)));
$nbOrderInit = httpReq('POST', '/api/member/payments/initiate', ['amount' => 222, 'paymentMode' => 'netbanking', 'transactionRef' => $nbRefLife], $memToken);
$nbOrderId = $nbOrderInit['json']['orderId'] ?? '';
$rNbQueue = httpReq('GET', '/api/admin/payment-orders?status=pending&provider=netbanking', null, $rootToken);
$nbQueueIds = array_column($rNbQueue['json']['orders'] ?? [], 'id');
$rNbManualQueue = httpReq('GET', '/api/admin/payment-orders?status=pending&provider=manual', null, $rootToken);
$nbManualIds = array_column($rNbManualQueue['json']['orders'] ?? [], 'id');
$rNbApprove = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $nbOrderId, 'action' => 'approve'], $rootToken);
$nbInvoiceId = $rNbApprove['json']['invoiceId'] ?? '';
$nbMethodRecorded = '';
if ($nbInvoiceId !== '') {
    try {
        $nbPdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $nbStmt = $nbPdo->prepare("SELECT paymentMethod, category FROM financials WHERE institutionId = 'inst_default' AND invoiceId = ? LIMIT 1");
        $nbStmt->execute([$nbInvoiceId]);
        $nbRow = $nbStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $nbMethodRecorded = (string)($nbRow['paymentMethod'] ?? '');
        $nbPdo = null;
    } catch (Throwable $e) {}
}
assertTrue(
    $nbOrderInit['code'] === 200 && ($nbOrderInit['json']['status'] ?? '') === 'pending' && $nbOrderId !== '' &&
    $rNbQueue['code'] === 200 && in_array($nbOrderId, $nbQueueIds, true) &&
    $rNbManualQueue['code'] === 200 && in_array($nbOrderId, $nbManualIds, true) &&
    $rNbApprove['code'] === 200 && ($rNbApprove['json']['status'] ?? '') === 'paid' && $nbInvoiceId !== '' &&
    $nbMethodRecorded === 'Net Banking',
    'Net Banking creates a pending manual order visible in admin queues and approval records a Net Banking receipt'
);

// Clear preserved provider secrets so the active Razorpay config is incomplete (keyId only).
$cfgPdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$cfgPdo->exec("DELETE FROM config WHERE `key` IN ('paymentGatewayKeySecret','paymentGatewayClientId','paymentGatewayHmacKey','paymentGatewayMerchantId')");
$cfgPdo = null;
$rGwNotReady = httpReq('POST', '/api/member/payments/initiate', ['amount' => 500, 'paymentMode' => 'gateway'], $memToken);
assertTrue($rGwNotReady['code'] === 400, 'Gateway payment initiation is blocked cleanly while provider credentials are incomplete');

// Rejected orders are terminal: member cannot resubmit and admin cannot approve them
$btRejectRef = 'UTRREJ' . strtoupper(bin2hex(random_bytes(4)));
$rRejInit = httpReq('POST', '/api/member/payments/initiate', ['amount' => 300, 'paymentMode' => 'bank_transfer', 'transactionRef' => $btRejectRef], $memToken);
$rejOrderId = $rRejInit['json']['orderId'] ?? '';
$rRejAction = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $rejOrderId, 'action' => 'reject', 'reason' => 'Invalid UTR'], $rootToken);
$rRejMemberVerify = httpReq('POST', '/api/member/payments/verify', ['orderId' => $rejOrderId, 'transactionRef' => $btRejectRef], $memToken);
$rRejAdminApprove = httpReq('POST', '/api/admin/payment-orders/verify', ['orderId' => $rejOrderId, 'action' => 'approve', 'transactionRef' => $btRejectRef], $rootToken);
assertTrue(
    $rRejInit['code'] === 200 && $rejOrderId !== '' &&
    $rRejAction['code'] === 200 && ($rRejAction['json']['status'] ?? '') === 'failed' &&
    $rRejMemberVerify['code'] === 409 &&
    $rRejAdminApprove['code'] === 400,
    'Rejected payment orders are terminal: member verification returns 409 and admin approval is blocked (400)'
);

// ============================================================================
// Admission Date Validation/Default + Date-Driven Fee Status + Dynamic Version
// ============================================================================
$todayYmd = date('Y-m-d');
$pastYmd = date('Y-m-d', strtotime('-10 days'));
$futureYmd = date('Y-m-d', strtotime('+10 days'));

// A. Admission date & fee-status helper unit checks
$feeUnitFuture = oxyfitComputeStudentFeeStatus(['joinDate' => $futureYmd, 'monthlyFee' => 2500], 0, $todayYmd);
$feeUnitPastDue = oxyfitComputeStudentFeeStatus(['joinDate' => $pastYmd, 'monthlyFee' => 2000], 0, $todayYmd);
$feeUnitPaid = oxyfitComputeStudentFeeStatus(['joinDate' => $pastYmd, 'monthlyFee' => 2000], 2000, $todayYmd);
$feeUnitAdvance = oxyfitComputeStudentFeeStatus(['joinDate' => $pastYmd, 'monthlyFee' => 2000], 2600, $todayYmd);
$feeUnitFallback = oxyfitComputeStudentFeeStatus([], 0, $todayYmd);
$feeUnitUpcomingPaid = oxyfitComputeStudentFeeStatus(['joinDate' => $futureYmd, 'monthlyFee' => 2500], 9999, $todayYmd);
assertTrue(
    oxyfitIsValidYmdDate('2024-02-29') === true &&
    oxyfitIsValidYmdDate('2026-02-29') === false &&
    oxyfitIsValidYmdDate('2026-02-30') === false &&
    oxyfitIsValidYmdDate('2026-1-1') === false &&
    oxyfitIsValidYmdDate('not-a-date') === false &&
    oxyfitIsValidYmdDate('') === false &&
    oxyfitIsValidYmdDate($todayYmd) === true &&
    oxyfitResolveAdmissionDate('', true) === $todayYmd &&
    oxyfitResolveAdmissionDate('', false) === null &&
    oxyfitResolveAdmissionDate('bad') === null &&
    oxyfitResolveAdmissionDate('2026-01-01') === '2026-01-01' &&
    oxyfitResolveAdmissionDate(['joinDate' => '2026-01-01']) === '2026-01-01' &&
    oxyfitResolveAdmissionDate(['admissionDate' => '2026-05-05', 'joinDate' => '2026-01-01']) === '2026-05-05',
    'Admission date helpers validate calendar dates and default empty manual input to today'
);
assertTrue(
    $feeUnitFuture['key'] === 'upcoming' && $feeUnitFuture['isUpcoming'] === true &&
    $feeUnitFuture['dueAmount'] == 0 && $feeUnitFuture['expected'] == 2500 &&
    $feeUnitUpcomingPaid['key'] === 'upcoming' && $feeUnitUpcomingPaid['dueAmount'] == 0 &&
    $feeUnitPastDue['key'] === 'due' && $feeUnitPastDue['dueAmount'] == 2000 &&
    $feeUnitPaid['key'] === 'paid' && $feeUnitPaid['dueAmount'] == 0 && $feeUnitPaid['advanceAmount'] == 0 &&
    $feeUnitAdvance['key'] === 'advance' && $feeUnitAdvance['advanceAmount'] == 600 &&
    $feeUnitFallback['expected'] == 0 && $feeUnitFallback['dueAmount'] == 0,
    'Fee status helper derives upcoming/paid/due/advance from admission date and payments'
);

// Plan fees are per organisation, blank on a fresh install, and only admins can change them.
$rFeesGet = httpReq('GET', '/api/tenant/fees', null, $adminToken);
$rFeesMgr = httpReq('POST', '/api/tenant/fees', ['monthlyFee' => 999], $sec4StaffToken);
$rFeesMember = httpReq('POST', '/api/tenant/fees', ['monthlyFee' => 999], $memToken);
$rFeesBad = httpReq('POST', '/api/tenant/fees', ['monthlyFee' => -5], $adminToken);
$rFeesSave = httpReq('POST', '/api/tenant/fees', ['regFee' => 500, 'monthlyFee' => 1800, 'quarterlyFee' => 5000, 'halfYearlyFee' => 0, 'yearlyFee' => 18000, 'uniformFee' => 0], $adminToken);
$rFeesDb = httpReq('GET', '/api/db', null, $adminToken);
assertTrue(
    ($rFeesGet['code'] ?? 0) === 200 && isset($rFeesGet['json']['fees']['monthlyFee']) &&
    ($rFeesMgr['code'] ?? 0) === 403 && ($rFeesMember['code'] ?? 0) === 403 &&
    ($rFeesBad['code'] ?? 0) === 422 &&
    ($rFeesSave['code'] ?? 0) === 200 && (float)($rFeesSave['json']['fees']['monthlyFee'] ?? 0) === 1800.0 &&
    (float)($rFeesDb['json']['config']['monthlyFee'] ?? 0) === 1800.0 && (float)($rFeesDb['json']['config']['yearlyFee'] ?? 0) === 18000.0,
    'Organisation plan fees: admin-only save, validated, applied to the app config'
);
httpReq('POST', '/api/tenant/fees', ['regFee' => 0, 'monthlyFee' => 0, 'quarterlyFee' => 0, 'halfYearlyFee' => 0, 'yearlyFee' => 0, 'uniformFee' => 0], $adminToken);

// B. Manual admission date: default today, validation, create + update persistence
$uSuffix = substr(uniqid('', true), -6);
$rStdDefaultDate = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Date', 'lastName' => 'Default' . $uSuffix,
    'phone' => '9811100' . substr(strval(mt_rand(100, 999)), 0, 3), 'monthlyFee' => 2000
], $adminToken);
assertTrue(
    $rStdDefaultDate['code'] === 200 &&
    ($rStdDefaultDate['json']['joinDate'] ?? '') === $todayYmd,
    'Manual student admission date is required and defaults to current date when omitted'
);
$rStdBadDate1 = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Bad', 'lastName' => 'Date1' . $uSuffix, 'joinDate' => '2026-02-30'
], $adminToken);
$rStdBadDate2 = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Bad', 'lastName' => 'Date2' . $uSuffix, 'joinDate' => 'not-a-date'
], $adminToken);
assertTrue(
    $rStdBadDate1['code'] === 400 && $rStdBadDate2['code'] === 400,
    'Manual student creation rejects invalid admission dates'
);

$rStdPast = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Past', 'lastName' => 'Dues' . $uSuffix,
    'phone' => '9811100' . substr(strval(mt_rand(100, 999)), 0, 3),
    'monthlyFee' => 2000, 'joinDate' => $pastYmd
], $adminToken);
$pastStdId = $rStdPast['json']['studentId'] ?? '';
assertTrue(
    $rStdPast['code'] === 200 && $pastStdId !== '' && ($rStdPast['json']['joinDate'] ?? '') === $pastYmd,
    'Manual student creation persists explicit past admission date'
);

$rStdFuture = httpReq('POST', '/api/students', [
    'branchId' => 'HQ', 'firstName' => 'Future', 'lastName' => 'Join' . $uSuffix,
    'phone' => '9811100' . substr(strval(mt_rand(100, 999)), 0, 3),
    'monthlyFee' => 2000, 'admissionDate' => $futureYmd
], $adminToken);
$futureStdId = $rStdFuture['json']['studentId'] ?? '';
assertTrue(
    $rStdFuture['code'] === 200 && $futureStdId !== '' && ($rStdFuture['json']['joinDate'] ?? '') === $futureYmd,
    'Manual student creation persists explicit upcoming admission date'
);

$rStdUpdateBad = httpReq('PUT', '/api/students', [
    'studentId' => $pastStdId, 'branchId' => 'HQ', 'joinDate' => '2026-13-40'
], $adminToken);
assertTrue($rStdUpdateBad['code'] === 400, 'Student update rejects invalid admission date');
$rStdUpdateOk = httpReq('PUT', '/api/students', [
    'studentId' => $pastStdId, 'branchId' => 'HQ', 'joinDate' => date('Y-m-d', strtotime('-20 days'))
], $adminToken);

$rDbAfterCreate = httpReq('GET', '/api/db', null, $adminToken);
$dbStudentsBySid = [];
foreach (($rDbAfterCreate['json']['students'] ?? []) as $stRow) {
    $dbStudentsBySid[(string)($stRow['studentId'] ?? '')] = $stRow;
}
$defaultStdId = $rStdDefaultDate['json']['studentId'] ?? '';
assertTrue(
    $rStdUpdateOk['code'] === 200 &&
    ($dbStudentsBySid[$defaultStdId]['joinDate'] ?? '') === $todayYmd &&
    ($dbStudentsBySid[$pastStdId]['joinDate'] ?? '') === date('Y-m-d', strtotime('-20 days')) &&
    ($dbStudentsBySid[$futureStdId]['joinDate'] ?? '') === $futureYmd,
    'Admission date defaults and edits persist to the student directory'
);

// C. /api/db fee status fields driven by admission date + payments
$pastStdRow = $dbStudentsBySid[$pastStdId] ?? [];
$futureStdRow = $dbStudentsBySid[$futureStdId] ?? [];
assertTrue(
    ($pastStdRow['feeStatusKey'] ?? '') === 'due' &&
    ($pastStdRow['feeStatusLabel'] ?? '') === 'Due' &&
    ($pastStdRow['feeDueAmount'] ?? -1) == 2000 &&
    ($pastStdRow['feeAdvanceAmount'] ?? -1) == 0 &&
    ($pastStdRow['feeExpectedAmount'] ?? 0) == 2000 &&
    ($pastStdRow['feePaidAmount'] ?? -1) == 0 &&
    ($pastStdRow['isUpcomingAdmission'] ?? true) === false &&
    ($futureStdRow['feeStatusKey'] ?? '') === 'upcoming' &&
    ($futureStdRow['feeStatusLabel'] ?? '') === 'Upcoming' &&
    ($futureStdRow['feeDueAmount'] ?? -1) == 0 &&
    ($futureStdRow['isUpcomingAdmission'] ?? false) === true,
    'Students expose upcoming/due finance status derived from admission date'
);

$rPayDue = httpReq('POST', '/api/financials', [
    'studentId' => $pastStdId, 'studentName' => 'Past Dues ' . $uSuffix, 'branchId' => 'HQ',
    'origAmount' => 2000, 'finalPaid' => 2000, 'transactionRef' => 'ADMDATE-PAID-' . $uSuffix
], $adminToken);
$rDbAfterPaid = httpReq('GET', '/api/db', null, $adminToken);
$paidStdRow = null;
foreach (($rDbAfterPaid['json']['students'] ?? []) as $stRow) {
    if (($stRow['studentId'] ?? '') === $pastStdId) { $paidStdRow = $stRow; break; }
}
assertTrue(
    $rPayDue['code'] === 200 &&
    ($paidStdRow['feeStatusKey'] ?? '') === 'paid' &&
    ($paidStdRow['feePaidAmount'] ?? -1) == 2000 &&
    ($paidStdRow['feeDueAmount'] ?? -1) == 0 &&
    ($paidStdRow['feeAdvanceAmount'] ?? -1) == 0,
    'Full payment moves past-admission student from Due to Paid'
);


$rPayExtra = httpReq('POST', '/api/financials', [
    'studentId' => $pastStdId, 'studentName' => 'Past Dues ' . $uSuffix, 'branchId' => 'HQ',
    'origAmount' => 400, 'finalPaid' => 400, 'transactionRef' => 'ADMDATE-ADV-' . $uSuffix
], $adminToken);
$rDbAfterAdvance = httpReq('GET', '/api/db', null, $adminToken);
$advStdRow = null;
foreach (($rDbAfterAdvance['json']['students'] ?? []) as $stRow) {
    if (($stRow['studentId'] ?? '') === $pastStdId) { $advStdRow = $stRow; break; }
}
assertTrue(
    $rPayExtra['code'] === 200 &&
    ($advStdRow['feeStatusKey'] ?? '') === 'advance' &&
    ($advStdRow['feeStatusLabel'] ?? '') === 'Advance' &&
    ($advStdRow['feePaidAmount'] ?? -1) == 2400 &&
    ($advStdRow['feeAdvanceAmount'] ?? -1) == 400 &&
    ($advStdRow['feeDueAmount'] ?? -1) == 0,
    'Overpayment moves past-admission student from Paid to Advance'
);

// Tax registration: platform-operator only, validated, snapshotted on each new receipt.
$rTaxAdmin = httpReq('GET', '/api/admin/tax-settings', null, $adminToken);
$rTaxAdminSave = httpReq('POST', '/api/admin/tax-settings', ['institutionId' => 'inst_default', 'enabled' => true, 'label' => 'GST', 'taxId' => '27ABCDE1234F1Z5', 'rate' => 18], $adminToken);
$rTaxBad = httpReq('POST', '/api/admin/tax-settings', ['institutionId' => 'inst_default', 'enabled' => true, 'label' => 'GST', 'taxId' => 'NOT-A-GSTIN', 'rate' => 18], $rootToken);
$rTaxSave = httpReq('POST', '/api/admin/tax-settings', ['institutionId' => 'inst_default', 'enabled' => true, 'label' => 'GST', 'taxId' => '27ABCDE1234F1Z5', 'rate' => 18, 'legalName' => 'Test Fitness Pvt Ltd'], $rootToken);
$rTaxPay = httpReq('POST', '/api/financials', [
    'studentId' => $pastStdId, 'studentName' => 'Past Dues ' . $uSuffix, 'branchId' => 'HQ',
    'origAmount' => 1180, 'finalPaid' => 1180, 'transactionRef' => 'TAX-RCPT-' . $uSuffix
], $adminToken);
$rTaxDb = httpReq('GET', '/api/db', null, $adminToken);
$taxRow = null;
foreach (($rTaxDb['json']['financials'] ?? []) as $fRow) {
    if (($fRow['transactionRef'] ?? '') === 'TAX-RCPT-' . $uSuffix) { $taxRow = $fRow; break; }
}
httpReq('POST', '/api/admin/tax-settings', ['institutionId' => 'inst_default', 'enabled' => false, 'label' => 'GST', 'taxId' => '27ABCDE1234F1Z5', 'rate' => 18], $rootToken);
assertTrue(
    $rTaxAdmin['code'] === 403 && $rTaxAdminSave['code'] === 403 && $rTaxBad['code'] === 422 && $rTaxSave['code'] === 200 &&
    ($rTaxDb['json']['config']['tax']['taxId'] ?? '') === '27ABCDE1234F1Z5' &&
    $rTaxPay['code'] === 200 && $taxRow !== null &&
    abs((float)($taxRow['taxAmount'] ?? 0) - 180) < 0.01 && abs((float)($taxRow['taxableAmount'] ?? 0) - 1000) < 0.01 &&
    (float)($taxRow['taxRate'] ?? 0) == 18.0,
    'Tax settings are platform-operator only, GSTIN is validated, and receipts snapshot 18% inclusive GST'
);

// D. Public admission date validation/default + approval carry-over
$capIns = httpReq('GET', '/api/public/captcha')['json'];
$rPubBadDate = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Pub', 'lastName' => 'BadDate' . $uSuffix, 'parentName' => 'Parent',
    'phone' => '9822200' . substr(strval(mt_rand(100, 999)), 0, 3), 'email' => '',
    'govIdNumber' => '123456789012', 'branchId' => 'HQ',
    'admissionDate' => '2026-02-30',
    'captchaToken' => $capIns['captchaToken'] ?? '', 'captchaAnswer' => (int)($capIns['num1'] ?? 0) + (int)($capIns['num2'] ?? 0)
], null);
assertTrue($rPubBadDate['code'] === 400, 'Public admission rejects invalid admission date');

$capDef = httpReq('GET', '/api/public/captcha')['json'];
$rPubDefaultDate = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Pub', 'lastName' => 'DefaultDate' . $uSuffix, 'parentName' => 'Parent',
    'phone' => '9822200' . substr(strval(mt_rand(100, 999)), 0, 3), 'email' => '',
    'govIdNumber' => '223456789012', 'branchId' => 'HQ',
    'captchaToken' => $capDef['captchaToken'] ?? '', 'captchaAnswer' => (int)($capDef['num1'] ?? 0) + (int)($capDef['num2'] ?? 0)
], null);
$pubDefaultAppId = $rPubDefaultDate['json']['applicationId'] ?? '';

$capFut = httpReq('GET', '/api/public/captcha')['json'];
$rPubFutureDate = httpReq('POST', '/api/public/admissions', [
    'firstName' => 'Pub', 'lastName' => 'FutureDate' . $uSuffix, 'parentName' => 'Parent',
    'phone' => '9822200' . substr(strval(mt_rand(100, 999)), 0, 3), 'email' => '',
    'govIdNumber' => '323456789012', 'branchId' => 'HQ',
    'admissionDate' => $futureYmd,
    'captchaToken' => $capFut['captchaToken'] ?? '', 'captchaAnswer' => (int)($capFut['num1'] ?? 0) + (int)($capFut['num2'] ?? 0)
], null);
$pubFutureAppId = $rPubFutureDate['json']['applicationId'] ?? '';

$rDbPending = httpReq('GET', '/api/db', null, $adminToken);
$pendingByApp = [];
foreach (($rDbPending['json']['pendingAdmissions'] ?? []) as $paRow) {
    $pendingByApp[(string)($paRow['applicationId'] ?? '')] = $paRow;
}
assertTrue(
    $rPubDefaultDate['code'] === 200 && $rPubFutureDate['code'] === 200 &&
    ($pendingByApp[$pubDefaultAppId]['admissionDate'] ?? '') === $todayYmd &&
    ($pendingByApp[$pubFutureAppId]['admissionDate'] ?? '') === $futureYmd,
    'Public admission stores default-today or explicit admission date on the pending application'
);

$rApproveFuture = httpReq('POST', '/api/admissions/approve', [
    'admissionId' => $pubFutureAppId, 'assignedBelt' => 'White Belt', 'monthlyFee' => 2000, 'regFee' => 0
], $adminToken);
$rApproveOverride = httpReq('POST', '/api/admissions/approve', [
    'admissionId' => $pubDefaultAppId, 'assignedBelt' => 'White Belt', 'monthlyFee' => 2000, 'regFee' => 0,
    'admissionDate' => $pastYmd
], $adminToken);
assertTrue(
    $rApproveFuture['code'] === 200 &&
    ($rApproveFuture['json']['student']['joinDate'] ?? '') === $futureYmd &&
    $rApproveOverride['code'] === 200 &&
    ($rApproveOverride['json']['student']['joinDate'] ?? '') === $pastYmd,
    'Admission approval carries pending admission date and honours manual date override'
);

// E. globalOverview finance breakdown consistent with students list
$rDbOverview = httpReq('GET', '/api/db', null, $adminToken);
$ovSnapStudents = $rDbOverview['json']['students'] ?? [];
$ovSnap = $rDbOverview['json']['globalOverview'] ?? [];
$ovCalcUpcoming = 0; $ovCalcPaid = 0; $ovCalcDue = 0; $ovCalcAdvance = 0;
$ovCalcDues = 0.0; $ovCalcAdvanceAmt = 0.0; $ovCalcUpcomingExp = 0.0;
foreach ($ovSnapStudents as $stRow) {
    if (($stRow['accountStatus'] ?? 'active') === 'inactive') continue;
    $k = $stRow['feeStatusKey'] ?? '';
    if ($k === 'upcoming') { $ovCalcUpcoming++; $ovCalcUpcomingExp += (float)($stRow['feeExpectedAmount'] ?? 0); }
    elseif ($k === 'due') { $ovCalcDue++; $ovCalcDues += (float)($stRow['feeDueAmount'] ?? 0); }
    elseif ($k === 'advance') { $ovCalcAdvance++; $ovCalcAdvanceAmt += (float)($stRow['feeAdvanceAmount'] ?? 0); }
    else { $ovCalcPaid++; }
}
assertTrue(
    ($ovSnap['scope'] ?? '') === 'tenant' &&
    (int)($ovSnap['upcomingStudents'] ?? -1) === $ovCalcUpcoming &&
    (int)($ovSnap['paidStudents'] ?? -1) === $ovCalcPaid &&
    (int)($ovSnap['dueStudents'] ?? -1) === $ovCalcDue &&
    (int)($ovSnap['advanceStudents'] ?? -1) === $ovCalcAdvance &&
    abs((float)($ovSnap['outstandingDues'] ?? -1) - $ovCalcDues) < 0.01 &&
    abs((float)($ovSnap['totalAdvance'] ?? -1) - $ovCalcAdvanceAmt) < 0.01 &&
    abs((float)($ovSnap['upcomingExpected'] ?? -1) - $ovCalcUpcomingExp) < 0.01 &&
    $ovCalcUpcoming >= 1 && $ovCalcDue >= 1,
    'globalOverview finance breakdown matches admission-date driven student statuses'
);

// G. Branch selection (id !== code) for multi-branch users adding students
$legacyDb = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyDb->exec('PRAGMA busy_timeout = 5000');
$legacyBranchId = 'BR_LEGACY_' . $uSuffix;
$legacyBranchCode = 'LEG' . strtoupper(substr($uSuffix, 0, 3));
$rLegacyExtraBr = httpReq('POST', '/api/branches', ['name' => 'Legacy Extra ' . $uSuffix, 'code' => 'LEGX' . strtoupper(substr($uSuffix, 0, 3)), 'city' => 'Pune', 'institutionId' => 'inst_default'], $rootToken);
$legacyExtraCode = (string)($rLegacyExtraBr['json']['branch']['code'] ?? ('LEGX' . strtoupper(substr($uSuffix, 0, 3))));
$legacyDb->prepare("INSERT INTO branches (id, institutionId, name, code, city, status, isDefault, sortOrder, createdAt, updatedAt) VALUES (?, 'inst_default', ?, ?, 'Jaipur', 'active', 0, 50, ?, ?)")
    ->execute([$legacyBranchId, 'Legacy Branch ' . $uSuffix, $legacyBranchCode, date('c'), date('c')]);
$rLegacyStaff = httpReq('POST', '/api/staff', [
    'name' => 'Legacy Multi Manager',
    'username' => 'legacy_multi_' . $uSuffix,
    'email' => 'legacy_multi_' . $uSuffix . '@oxyfit.test',
    'password' => 'Legacy@123',
    'role' => 'branch_manager',
    'branchId' => $legacyBranchId,
    'branchIds' => [$legacyBranchId, $legacyExtraCode]
], $adminToken);
$legacyTok = httpReq('POST', '/api/login', ['username' => 'legacy_multi_' . $uSuffix, 'password' => 'Legacy@123'])['json']['token'] ?? '';
$rLegacyDb = httpReq('GET', '/api/db', null, $legacyTok);
$legacyDbBranchIds = array_merge(array_column($rLegacyDb['json']['branches'] ?? [], 'code'), array_column($rLegacyDb['json']['branches'] ?? [], 'id'));
$rLegacyDbBranchesList = httpReq('GET', '/api/branches', null, $legacyTok);
$rLegacyStudentByCode = httpReq('POST', '/api/students', [
    'branchId' => $legacyBranchCode,
    'firstName' => 'Legacy',
    'lastName' => 'Learner' . $uSuffix,
    'phone' => '9876512345',
    'monthlyFee' => 2000
], $legacyTok);
$rLegacyStudentById = httpReq('POST', '/api/students', [
    'branchId' => $legacyBranchId,
    'firstName' => 'LegacyId',
    'lastName' => 'Learner' . $uSuffix,
    'phone' => '9876512346',
    'monthlyFee' => 2000
], $legacyTok);
$rLegacyOtherBranch = httpReq('POST', '/api/students', [
    'branchId' => 'HQ',
    'firstName' => 'NotAllowed',
    'lastName' => 'Learner' . $uSuffix
], $legacyTok);
$legacyStoredStmt = $legacyDb->prepare("SELECT branchId FROM students WHERE studentId = ?");
$legacyStoredStmt->execute([(string)($rLegacyStudentByCode['json']['studentId'] ?? '')]);
$legacyStoredBranch = (string)$legacyStoredStmt->fetchColumn();
$legacyStoredStmt->closeCursor();
assertTrue(
    $rLegacyStaff['code'] === 200 && $legacyTok !== '' &&
    $rLegacyDb['code'] === 200 && in_array($legacyBranchCode, $legacyDbBranchIds, true) &&
    $rLegacyDbBranchesList['code'] === 200 &&
    $rLegacyStudentByCode['code'] === 200 && !empty($rLegacyStudentByCode['json']['studentId']) &&
    $legacyStoredBranch === $legacyBranchCode &&
    $rLegacyStudentById['code'] === 200 && !empty($rLegacyStudentById['json']['studentId']) &&
    $rLegacyOtherBranch['code'] === 403,
    'Multi-branch user can select and create students in permitted branches even when branch id !== code (code and id payloads both accepted, stored canonically)'
);

// H. Google first-time sign-in automated member sign-up (one-time marker flow)
$googleDb = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$googleDb->exec('PRAGMA busy_timeout = 5000');
$mkSignupMarker = function (string $email, string $name, bool $verified = true, int $ttl = 600) use ($googleDb) {
    $code = bin2hex(random_bytes(24));
    $googleDb->prepare("INSERT OR REPLACE INTO sessions (token, institutionId, activeBranchId, userJson, ipAddress, userAgent, expiresAt, createdAt) VALUES (?, 'inst_default', 'HQ', ?, '127.0.0.1', 'google-oauth', ?, ?)")
        ->execute(['gsu_' . $code, json_encode(['gx_signup' => ['email' => $email, 'name' => $name, 'picture' => '', 'sub' => 'sub_' . $code, 'email_verified' => $verified]]), date('c', time() + $ttl), date('c')]);
    return $code;
};
$newGoogleEmail = 'new.goog.' . $uSuffix . '@gmail.test';
$signupCode1 = $mkSignupMarker($newGoogleEmail, 'New Google Member');
$rGoogleSignup = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCode1]);
$rGoogleSignupReuse = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCode1]);
$rGoogleSignupBad = httpReq('POST', '/api/auth/google/signup', ['code' => 'not-a-valid-code']);
$signupCodeUnverified = $mkSignupMarker('unverified.' . $uSuffix . '@gmail.test', 'Unverified', false);
$rGoogleSignupUnverified = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCodeUnverified]);
$signupCodeExpired = $mkSignupMarker('expired.' . $uSuffix . '@gmail.test', 'Expired', true, -30);
$rGoogleSignupExpired = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCodeExpired]);
$newGoogleUserId = (string)($rGoogleSignup['json']['user']['id'] ?? '');
$newGoogleStmt = $googleDb->prepare("SELECT id, role, email, status, branchId, branchIdsJson FROM users WHERE id = ?");
$newGoogleStmt->execute([$newGoogleUserId]);
$newGoogleRow = $newGoogleStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$newGoogleStmt->closeCursor();
$newGoogleUbStmt = $googleDb->prepare("SELECT branchId FROM user_branches WHERE userId = ?");
$newGoogleUbStmt->execute([$newGoogleUserId]);
$newGoogleUbBranches = array_column($newGoogleUbStmt->fetchAll(PDO::FETCH_ASSOC), 'branchId');
$newGoogleUbStmt->closeCursor();
$markerGoneStmt = $googleDb->prepare("SELECT COUNT(*) FROM sessions WHERE token = ?");
$markerGoneStmt->execute(['gsu_' . $signupCode1]);
$markerGone = ((int)$markerGoneStmt->fetchColumn()) === 0;
$markerGoneStmt->closeCursor();
$rGoogleSignupDb = httpReq('GET', '/api/db', null, (string)($rGoogleSignup['json']['token'] ?? ''));
// Existing account: signup marker for an email that already exists should return that account, not create a duplicate
$existingGoogleEmailRow = $googleDb->query("SELECT email FROM users WHERE role = 'admin' AND email <> '' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$existingGoogleEmail = strtolower((string)($existingGoogleEmailRow['email'] ?? ''));
$existingGoogleRoleRow = $googleDb->prepare("SELECT role FROM users WHERE LOWER(email) = ? LIMIT 1");
$existingGoogleRoleRow->execute([$existingGoogleEmail]);
$existingGoogleRole = (string)$existingGoogleRoleRow->fetchColumn();
$existingGoogleRoleRow->closeCursor();
$signupCodeExisting = $mkSignupMarker($existingGoogleEmail, 'Existing User');
$rGoogleSignupExisting = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCodeExisting]);
$dupUserStmt = $googleDb->prepare("SELECT COUNT(*) FROM users WHERE LOWER(email) = ?");
$dupUserStmt->execute([$existingGoogleEmail]);
$dupUserCount = (int)$dupUserStmt->fetchColumn();
$dupUserStmt->closeCursor();
assertTrue(
    $rGoogleSignup['code'] === 200 &&
    ($rGoogleSignup['json']['success'] ?? false) === true &&
    ($rGoogleSignup['json']['autoSignedUp'] ?? false) === true &&
    !empty($rGoogleSignup['json']['token']) &&
    ($rGoogleSignup['json']['user']['role'] ?? '') === 'member' &&
    ($newGoogleRow['role'] ?? '') === 'member' &&
    strtolower((string)($newGoogleRow['email'] ?? '')) === $newGoogleEmail &&
    ($newGoogleRow['status'] ?? '') === 'active' &&
    !empty($newGoogleRow['branchId']) &&
    in_array($newGoogleRow['branchId'], json_decode((string)($newGoogleRow['branchIdsJson'] ?? '[]'), true) ?: [], true) &&
    in_array($newGoogleRow['branchId'], $newGoogleUbBranches, true) &&
    $markerGone &&
    $rGoogleSignupReuse['code'] === 400 &&
    $rGoogleSignupBad['code'] === 400 &&
    $rGoogleSignupUnverified['code'] === 403 &&
    $rGoogleSignupExpired['code'] === 400 &&
    $rGoogleSignupDb['code'] === 200 &&
    ($rGoogleSignupDb['json']['currentUser']['role'] ?? '') === 'member',
    'Google first-time sign-in creates an active member account on the default branch with a working session; marker is one-time, validated and expired markers are rejected'
);
// Section 3: member strict separation + approval workflow
$newGoogleApprovalStmt = $googleDb->prepare("SELECT approvalStatus, approvedBy, approvedAt FROM users WHERE id = ?");
$newGoogleApprovalStmt->execute([$newGoogleUserId]);
$newGoogleApprovalRow = $newGoogleApprovalStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$newGoogleApprovalStmt->closeCursor();
$newGoogleEventStmt = $googleDb->prepare("SELECT action, fromStatus, toStatus FROM user_approval_events WHERE userId = ? ORDER BY createdAt ASC");
$newGoogleEventStmt->execute([$newGoogleUserId]);
$newGoogleEvents = $newGoogleEventStmt->fetchAll(PDO::FETCH_ASSOC);
$newGoogleEventStmt->closeCursor();
$pendingGoogleToken = (string)($rGoogleSignup['json']['token'] ?? '');
$rPendingOverview = httpReq('GET', '/api/member/overview', null, $pendingGoogleToken);
$rPendingPayInit = httpReq('POST', '/api/member/payments/initiate', ['amount' => 500, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'PENDUTR' . $uSuffix], $pendingGoogleToken);
$rPendingPayOnline = httpReq('POST', '/api/member/pay-online', ['amount' => 500, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'PENDUTR2' . $uSuffix], $pendingGoogleToken);
$rPendingTickets = httpReq('GET', '/api/support-tickets', null, $pendingGoogleToken);
$rPendingTicketCreate = httpReq('POST', '/api/support-tickets', ['subject' => 'Pending ticket', 'description' => 'Should not be allowed'], $pendingGoogleToken);
assertTrue(
    ($rGoogleSignup['json']['user']['approvalStatus'] ?? '') === 'pending' &&
    ($rGoogleSignup['json']['user']['isPendingApproval'] ?? false) === true &&
    ($newGoogleApprovalRow['approvalStatus'] ?? '') === 'pending' &&
    empty($newGoogleApprovalRow['approvedBy']) && empty($newGoogleApprovalRow['approvedAt']) &&
    count($newGoogleEvents) === 1 &&
    ($newGoogleEvents[0]['action'] ?? '') === 'registered' &&
    ($newGoogleEvents[0]['toStatus'] ?? '') === 'pending' &&
    $rPendingOverview['code'] === 200 &&
    ($rPendingOverview['json']['profile']['approvalStatus'] ?? '') === 'pending' &&
    ($rPendingOverview['json']['profile']['isPendingApproval'] ?? false) === true &&
    empty($rPendingOverview['json']['invoices']) &&
    empty($rPendingOverview['json']['tickets']) &&
    $rPendingPayInit['code'] === 403 &&
    $rPendingPayOnline['code'] === 403 &&
    $rPendingTickets['code'] === 403 &&
    $rPendingTicketCreate['code'] === 403,
    'Self-registered Google members start Pending Approval with registration history and are blocked from restricted portal features until approved'
);
// Members are never listed in staff/management directories
$rStaffDirAdmin = httpReq('GET', '/api/staff', null, $adminToken);
$staffDirRoles = array_map(function ($u) { return strtolower((string)($u['role'] ?? '')); }, $rStaffDirAdmin['json']['users'] ?? []);
$staffDirHasMember = count(array_intersect($staffDirRoles, ['member', 'student', 'candidate'])) > 0;
assertTrue(
    $rStaffDirAdmin['code'] === 200 &&
    !$staffDirHasMember &&
    count($staffDirRoles) > 0 &&
    in_array('admin', array_map(function ($u) { return strtolower((string)($u['username'] ?? '')); }, $rStaffDirAdmin['json']['users'] ?? []), true),
    'Member accounts are excluded from staff/management directory listings'
);
// Fresh manager + receptionist on HQ provisioned for approval workflow
$rApprMgrCreate = httpReq('POST', '/api/staff', [
    'name' => 'Approval Manager', 'username' => 'appr_mgr_' . $uSuffix, 'email' => 'appr.mgr.' . $uSuffix . '@oxyfit.test',
    'password' => 'ApprMgr@1234', 'role' => 'branch_manager', 'branchId' => 'HQ'
], $adminToken);
$rApprMgrLogin = httpReq('POST', '/api/login', ['username' => 'appr_mgr_' . $uSuffix, 'password' => 'ApprMgr@1234']);
$mgrToken = $rApprMgrLogin['json']['token'] ?? '';
$rApprRecCreate = httpReq('POST', '/api/staff', [
    'name' => 'Approval Receptionist', 'username' => 'appr_rec_' . $uSuffix, 'email' => 'appr.rec.' . $uSuffix . '@oxyfit.test',
    'password' => 'ApprRec@1234', 'role' => 'receptionist', 'branchId' => 'HQ'
], $adminToken);
$rApprRecLogin = httpReq('POST', '/api/login', ['username' => 'appr_rec_' . $uSuffix, 'password' => 'ApprRec@1234']);
$recToken = $rApprRecLogin['json']['token'] ?? '';
$rStaffMadeMember = httpReq('POST', '/api/staff', [
    'name' => 'Desk Added Member', 'username' => 'desk_mem_' . $uSuffix, 'email' => 'desk.mem.' . $uSuffix . '@oxyfit.test',
    'password' => 'DeskMem@1234', 'role' => 'member', 'branchId' => 'HQ'
], $adminToken);
$staffMadeRow = $googleDb->query("SELECT id, approvalStatus, signupSource FROM users WHERE username = " . $googleDb->quote('desk_mem_' . $uSuffix))->fetch(PDO::FETCH_ASSOC) ?: [];
$rAllApprovals = httpReq('GET', '/api/member-approvals?status=all', null, $adminToken);
$allApprovalIds = array_map(function ($m) { return (string)($m['id'] ?? ''); }, $rAllApprovals['json']['members'] ?? []);
assertTrue(
    $rStaffMadeMember['code'] === 200 &&
    ($staffMadeRow['approvalStatus'] ?? '') === 'approved' &&
    ($staffMadeRow['signupSource'] ?? '') === 'staff' &&
    $rAllApprovals['code'] === 200 &&
    !in_array((string)($staffMadeRow['id'] ?? ''), $allApprovalIds, true) &&
    in_array($newGoogleUserId, $allApprovalIds, true),
    'Staff-created members are approved immediately and never enter the Member Approvals queue; public sign-ups do'
);
$rMgrApprovals = httpReq('GET', '/api/member-approvals?status=pending', null, $mgrToken);
$rRecApprovalsList = httpReq('GET', '/api/member-approvals?status=pending', null, $recToken);
$mgrPendingIds = array_map(function ($m) { return (string)($m['id'] ?? ''); }, $rMgrApprovals['json']['members'] ?? []);
$rMgrHistoryBefore = httpReq('GET', '/api/member-approvals/history?userId=' . urlencode($newGoogleUserId), null, $mgrToken);
$rMgrApprove = httpReq('POST', '/api/member-approvals/approve', ['userId' => $newGoogleUserId, 'note' => 'Verified by manager'], $mgrToken);
$rMgrApproveAgain = httpReq('POST', '/api/member-approvals/approve', ['userId' => $newGoogleUserId], $mgrToken);
$rMgrHistoryAfter = httpReq('GET', '/api/member-approvals/history?userId=' . urlencode($newGoogleUserId), null, $mgrToken);
$afterApproveDbStmt = $googleDb->prepare("SELECT approvalStatus, approvedBy, approvedAt, rejectedBy, rejectionReason FROM users WHERE id = ?");
$afterApproveDbStmt->execute([$newGoogleUserId]);
$afterApproveDbRow = $afterApproveDbStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$afterApproveDbStmt->closeCursor();
$rApprovedOverview = httpReq('GET', '/api/member/overview', null, $pendingGoogleToken);
$rApprovedPay = httpReq('POST', '/api/member/payments/initiate', ['amount' => 500, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'APPRUTR' . $uSuffix], $pendingGoogleToken);
assertTrue(
    $rApprMgrCreate['code'] === 200 && $mgrToken !== '' &&
    $rApprRecCreate['code'] === 200 && $recToken !== '' &&
    $rMgrApprovals['code'] === 200 &&
    $rRecApprovalsList['code'] === 200 &&
    in_array($newGoogleUserId, $mgrPendingIds, true) &&
    in_array($newGoogleUserId, array_map(function ($m) { return (string)($m['id'] ?? ''); }, $rRecApprovalsList['json']['members'] ?? []), true) &&
    $rMgrHistoryBefore['code'] === 200 && count($rMgrHistoryBefore['json']['events'] ?? []) === 1 &&
    $rMgrApprove['code'] === 200 &&
    ($rMgrApprove['json']['approvalStatus'] ?? '') === 'approved' &&
    $rMgrApproveAgain['code'] === 400 &&
    ($afterApproveDbRow['approvalStatus'] ?? '') === 'approved' &&
    !empty($afterApproveDbRow['approvedBy']) && !empty($afterApproveDbRow['approvedAt']) &&
    count($rMgrHistoryAfter['json']['events'] ?? []) === 2 &&
    ($rMgrHistoryAfter['json']['events'][0]['action'] ?? '') === 'approved' &&
    ($rMgrHistoryAfter['json']['events'][0]['actorRole'] ?? '') === 'branch_manager' &&
    ($rMgrHistoryAfter['json']['events'][0]['note'] ?? '') === 'Verified by manager' &&
    ($rMgrHistoryAfter['json']['events'][0]['fromStatus'] ?? '') === 'pending' &&
    ($rMgrHistoryAfter['json']['events'][0]['toStatus'] ?? '') === 'approved' &&
    $rApprovedOverview['code'] === 200 &&
    ($rApprovedOverview['json']['profile']['approvalStatus'] ?? '') === 'approved' &&
    ($rApprovedOverview['json']['profile']['isPendingApproval'] ?? true) === false &&
    $rApprovedPay['code'] === 403 &&
    ($rApprovedPay['json']['error'] ?? '') !== '',
    'Manager approves pending member with actor/timestamp history; approved member regains portal access but unlinked accounts cannot initiate payments'
);
// Reject flow requires reason, blocks portal, and records history with rejecting user
$signupCodeReject = $mkSignupMarker('reject.' . $uSuffix . '@gmail.test', 'Rejected Member');
$rGoogleSignupReject = httpReq('POST', '/api/auth/google/signup', ['code' => $signupCodeReject]);
$rejectUserId = (string)($rGoogleSignupReject['json']['user']['id'] ?? '');
$rejectToken = (string)($rGoogleSignupReject['json']['token'] ?? '');
$rRejectNoReason = httpReq('POST', '/api/member-approvals/reject', ['userId' => $rejectUserId], $adminToken);
$rRejectOk = httpReq('POST', '/api/member-approvals/reject', ['userId' => $rejectUserId, 'reason' => 'Incomplete membership details'], $adminToken);
$rRejectAgain = httpReq('POST', '/api/member-approvals/reject', ['userId' => $rejectUserId, 'reason' => 'Again'], $adminToken);
$rRejectHistory = httpReq('GET', '/api/member-approvals/history?userId=' . urlencode($rejectUserId), null, $adminToken);
$rejectDbStmt = $googleDb->prepare("SELECT approvalStatus, rejectedBy, rejectedAt, rejectionReason, approvedBy FROM users WHERE id = ?");
$rejectDbStmt->execute([$rejectUserId]);
$rejectDbRow = $rejectDbStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$rejectDbStmt->closeCursor();
$rRejectedOverview = httpReq('GET', '/api/member/overview', null, $rejectToken);
$rRejectedPay = httpReq('POST', '/api/member/payments/initiate', ['amount' => 500, 'paymentMode' => 'bank_transfer', 'transactionRef' => 'REJUTR' . $uSuffix], $rejectToken);
assertTrue(
    $rGoogleSignupReject['code'] === 200 &&
    ($rGoogleSignupReject['json']['user']['isPendingApproval'] ?? false) === true &&
    $rRejectNoReason['code'] === 400 &&
    $rRejectOk['code'] === 200 &&
    ($rRejectOk['json']['approvalStatus'] ?? '') === 'rejected' &&
    $rRejectAgain['code'] === 400 &&
    ($rejectDbRow['approvalStatus'] ?? '') === 'rejected' &&
    !empty($rejectDbRow['rejectedBy']) && !empty($rejectDbRow['rejectedAt']) &&
    ($rejectDbRow['rejectionReason'] ?? '') === 'Incomplete membership details' &&
    empty($rejectDbRow['approvedBy']) &&
    count($rRejectHistory['json']['events'] ?? []) === 2 &&
    ($rRejectHistory['json']['events'][0]['action'] ?? '') === 'rejected' &&
    ($rRejectHistory['json']['events'][0]['actorRole'] ?? '') === 'admin' &&
    ($rRejectHistory['json']['events'][0]['note'] ?? '') === 'Incomplete membership details' &&
    $rRejectedOverview['code'] === 200 &&
    ($rRejectedOverview['json']['profile']['isRejectedApproval'] ?? false) === true &&
    empty($rRejectedOverview['json']['invoices']) &&
    $rRejectedPay['code'] === 403,
    'Rejection requires a reason, records rejecting user/timestamp history, and blocks portal payment access'
);
// Member accounts hold only member-portal permissions even when staff modules are requested
$rStaffMemberCreate = httpReq('POST', '/api/staff', [
    'name' => 'Clamped Member', 'username' => 'clamped.' . $uSuffix, 'email' => 'clamped.' . $uSuffix . '@oxyfit.test',
    'password' => 'Member@1234', 'role' => 'member', 'branchId' => 'HQ',
    'permissions' => ['attendance', 'directory', 'finances', 'users'],
    'userPermissions' => ['financials' => ['view', 'manage'], 'users' => ['view', 'edit']]
], $adminToken);
$clampedDbStmt = $googleDb->prepare("SELECT approvalStatus, approvedBy, approvedAt, permissions, userPermissionsJson FROM users WHERE username = ?");
$clampedDbStmt->execute(['clamped.' . $uSuffix]);
$clampedDbRow = $clampedDbStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$clampedDbStmt->closeCursor();
$clampedPerms = json_decode((string)($clampedDbRow['permissions'] ?? '[]'), true) ?: [];
$clampedOverride = $clampedDbRow['userPermissionsJson'] ?? null;
$rClampedLogin = httpReq('POST', '/api/login', ['username' => 'clamped.' . $uSuffix, 'password' => 'Member@1234']);
$clampedToken = (string)($rClampedLogin['json']['token'] ?? '');
$rClampedDb = httpReq('GET', '/api/db', null, $clampedToken);
$rClampedStaffApi = httpReq('GET', '/api/staff', null, $clampedToken);
$rClampedFinCreate = httpReq('POST', '/api/financials', ['studentId' => 'x', 'amount' => 100, 'status' => 'Paid'], $clampedToken);
$rClampedMemberLogins = httpReq('POST', '/api/login', ['username' => 'clamped.' . $uSuffix, 'password' => 'Member@1234']);
assertTrue(
    $rStaffMemberCreate['code'] === 200 &&
    ($clampedDbRow['approvalStatus'] ?? '') === 'approved' &&
    !empty($clampedDbRow['approvedBy']) && !empty($clampedDbRow['approvedAt']) &&
    !empty($clampedPerms) &&
    array_diff($clampedPerms, ['membership', 'idcards', 'payments', 'support']) === [] &&
    $clampedOverride === null &&
    $rClampedMemberLogins['code'] === 200 &&
    !empty($rClampedMemberLogins['json']['user']['permissions'] ?? []) &&
    array_diff($rClampedMemberLogins['json']['user']['permissions'] ?? [], ['membership', 'idcards', 'payments', 'support']) === [] &&
    !in_array('attendance', $rClampedMemberLogins['json']['user']['permissions'] ?? [], true) &&
    !in_array('directory', $rClampedMemberLogins['json']['user']['permissions'] ?? [], true) &&
    !in_array('finances', $rClampedMemberLogins['json']['user']['permissions'] ?? [], true) &&
    !in_array('users', $rClampedMemberLogins['json']['user']['permissions'] ?? [], true) &&
    empty($rClampedMemberLogins['json']['user']['userPermissions'] ?? []) &&
    $rClampedDb['code'] === 200 &&
    ($rClampedDb['json']['currentUser']['role'] ?? '') === 'member' &&
    $rClampedStaffApi['code'] === 403 &&
    $rClampedFinCreate['code'] === 403,
    'Member accounts are auto-approved when provisioned by admins but strictly clamped to member-portal modules with no staff/management API access'
);
assertTrue(
    $rGoogleSignupExisting['code'] === 200 &&
    ($rGoogleSignupExisting['json']['autoSignedUp'] ?? true) === false &&
    ($rGoogleSignupExisting['json']['user']['email'] ?? '') === $existingGoogleEmail &&
    ($rGoogleSignupExisting['json']['user']['role'] ?? '') === $existingGoogleRole && $existingGoogleRole !== '' &&
    $dupUserCount === 1,
    'Google sign-up confirmation for an already-linked email signs into the existing account without creating a duplicate'
);

// E2. Branding uploads/URLs validation, RBAC, replacement cleanup, public payload & caching
$tinyPngB64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=';
$tinyPngUri = 'data:image/png;base64,' . $tinyPngB64;
$brandUploadDirAbs = $rootDir . '/uploads/branding';
$brandFilesBefore = is_dir($brandUploadDirAbs) ? array_values(array_diff(scandir($brandUploadDirAbs) ?: [], ['.', '..'])) : [];

$rBrandUnauth = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => $tinyPngUri]);
$rBrandAdmin = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => $tinyPngUri], $adminToken);
$rBrandMember = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => $tinyPngUri], $memToken);
$rBrandBadKind = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'evil', 'dataUri' => $tinyPngUri], $rootToken);
$rBrandHtml = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => 'data:text/html;base64,' . base64_encode('<script>alert(1)</script>')], $rootToken);
$rBrandFakePng = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => 'data:image/png;base64,' . base64_encode('not a real png')], $rootToken);
$rBrandRemote = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => 'https://evil.example/logo.png'], $rootToken);
$rBrandEmpty = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => ''], $rootToken);
assertTrue(
    $rBrandUnauth['code'] === 401 &&
    $rBrandAdmin['code'] === 403 &&
    $rBrandMember['code'] === 403 &&
    $rBrandBadKind['code'] === 422 &&
    $rBrandHtml['code'] === 422 &&
    $rBrandFakePng['code'] === 422 &&
    $rBrandRemote['code'] === 422 &&
    $rBrandEmpty['code'] === 422,
    'Branding upload endpoint enforces root-only RBAC and rejects unsupported kinds, HTML/forged data URIs, remote URLs and empty payloads'
);

$rBrandOk1 = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => $tinyPngUri], $rootToken);
$brandUrl1 = (string)($rBrandOk1['json']['url'] ?? '');
$brandFile1 = $rootDir . '/' . $brandUrl1;
$rBrandOk2 = httpReq('POST', '/api/admin/branding/upload', ['kind' => 'logo', 'dataUri' => $tinyPngUri], $rootToken);
$brandUrl2 = (string)($rBrandOk2['json']['url'] ?? '');
$brandFile2 = $rootDir . '/' . $brandUrl2;
$firstCleanedAfterReplace = !file_exists($brandFile1) && file_exists($brandFile2);
assertTrue(
    $rBrandOk1['code'] === 200 &&
    $rBrandOk2['code'] === 200 &&
    strpos($brandUrl1, 'uploads/branding/') === 0 &&
    strpos($brandUrl2, 'uploads/branding/') === 0 &&
    $brandUrl1 !== $brandUrl2 &&
    $firstCleanedAfterReplace &&
    ($rBrandOk2['json']['mime'] ?? '') === 'image/png',
    'Root branding upload saves a real PNG under uploads/branding and replacing it cleans up the previous generated asset'
);

$rBrandCfgSave = httpReq('POST', '/api/admin/config', ['logoUrl' => $brandUrl2, 'appIcon' => $brandUrl2, 'loginBackgroundUrl' => $brandUrl2], $rootToken);
// Capture headers via raw curl to verify public branding is not cached
$chBrand = curl_init($baseUrl . '/api/public/branding');
curl_setopt_array($chBrand, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
$rawBrandResp = (string)curl_exec($chBrand);
$brandHeaderSize = (int)curl_getinfo($chBrand, CURLINFO_HEADER_SIZE);
$brandRespHeaders = substr($rawBrandResp, 0, $brandHeaderSize);
$brandRespBody = json_decode(substr($rawBrandResp, $brandHeaderSize), true);
$brandPayload = is_array($brandRespBody['branding'] ?? null) ? $brandRespBody['branding'] : [];
$rBrandJunkUrlSave = httpReq('POST', '/api/admin/config', ['logoUrl' => 'javascript:alert(1)'], $rootToken);
assertTrue(
    $rBrandCfgSave['code'] === 200 &&
    stripos($brandRespHeaders, 'no-store') !== false &&
    ($brandPayload['logoUrl'] ?? '') === $brandUrl2 &&
    ($brandPayload['appIcon'] ?? '') === $brandUrl2 &&
    ($brandPayload['loginBackgroundUrl'] ?? '') === $brandUrl2 &&
    $rBrandJunkUrlSave['code'] === 422,
    'Uploaded branding URLs persist to public branding payload with no-store caching and unsafe URLs are rejected'
);

// Verify public pages apply branding consistently and setup wizard offers an optional branding step
$rAdmPage = httpReq('GET', '/admission');
$rBeltPage = httpReq('GET', '/belt-exam');
$rVerifyPage = httpReq('GET', '/verify');
$setupSrc = (string)file_get_contents($rootDir . '/setup.php');
$idxSrc = (string)file_get_contents($rootDir . '/index.php');
$pbJsSrc = (string)file_get_contents($rootDir . '/assets/public-branding.js');
assertTrue(
    strpos($rAdmPage['raw'], 'public-branding.js') !== false &&
    strpos($rVerifyPage['raw'], 'public-branding.js') !== false &&
    strpos($pbJsSrc, 'no-store') !== false &&
    strpos($pbJsSrc, 'uploads') !== false &&
    strpos($setupSrc, 'step-content-3') !== false &&
    strpos($setupSrc, 'brand_logo_data') !== false &&
    strpos($setupSrc, 'brand_icon_data') !== false &&
    strpos($setupSrc, 'brand_bg_data') !== false &&
    strpos($setupSrc, 'Application Configuration') !== false &&
    strpos($setupSrc, 'SETUP_DRAFT_KEY') !== false &&
    strpos($setupSrc, 'validateUploadedFileData') !== false &&
    strpos($idxSrc, 'brand-upload-input') !== false &&
    strpos($idxSrc, 'cfg-loginbackground-file') !== false &&
    strpos((string)file_get_contents($rootDir . '/app.js'), 'setupBrandingUploaders') !== false,
    'Branding applies across public portals, admin branding form supports uploads/reset, and setup wizard includes an optional skippable branding step'
);

// Cleanup uploaded test assets
if (strpos($brandUrl2, 'uploads/branding/') === 0) @unlink($brandFile2);
if (is_dir($brandUploadDirAbs)) {
    foreach ((array_diff(scandir($brandUploadDirAbs) ?: [], ['.', '..'])) as $bf) {
        if (!in_array($bf, $brandFilesBefore, true)) @unlink($brandUploadDirAbs . '/' . $bf);
    }
}

// E3. Root-only Bug Tracker (central store, reporter metadata, isolation, status workflow)
$bugPngUri = 'data:image/png;base64,' . $tinyPngB64;
$rBugUnauth = httpReq('POST', '/api/bug-reports', ['subject' => 'Unauth bug', 'description' => 'No token']);
$rBugRootPost = httpReq('POST', '/api/bug-reports', [
    'subject' => 'Root should not report',
    'description' => 'Root interface has no Report Bug option.',
    'bugType' => 'UI'
], $rootToken);
assertTrue(
    $rBugUnauth['code'] === 401 &&
    $rBugRootPost['code'] === 403,
    'Bug Tracker: anonymous cannot submit (401) and Root is blocked from reporting (403)'
);

$bugViewerSubject = 'Viewer bug ' . $uSuffix;
$rBugViewerCreate = httpReq('POST', '/api/staff', [
    'name' => 'North Viewer',
    'username' => 'bug_viewer_' . $uSuffix,
    'email' => 'viewer@oxyfit.test',
    'password' => 'Viewer@123',
    'role' => 'viewer',
    'branchId' => 'HQ'
], $adminToken);
$bugViewerToken = httpReq('POST', '/api/login', ['username' => 'bug_viewer_' . $uSuffix, 'password' => 'Viewer@123'])['json']['token'] ?? '';
$rBugViewerPost = httpReq('POST', '/api/bug-reports', [
    'subject' => $bugViewerSubject,
    'description' => 'Sidebar toggle stuck on mobile viewport.',
    'bugType' => 'UI',
    'priority' => 'high',
    'errorInfo' => 'TypeError: cannot read properties of null (reading classList)',
    'pageUrl' => 'https://app.oxyfit.test/#dashboard',
    'userAgent' => 'Mozilla/5.0 OxyFitTest',
    'screenshot' => $bugPngUri
], $bugViewerToken);
$bugViewerId = $rBugViewerPost['json']['id'] ?? '';
$rBugRecPost = httpReq('POST', '/api/bug-reports', [
    'subject' => 'Receptionist bug ' . $uSuffix,
    'description' => 'Fee receipt print preview blank.',
    'category' => 'Bug Report: Payments',
    'errorInfo' => 'Uncaught ReferenceError: printReceipt is not defined'
], $recToken);
$bugRecId = $rBugRecPost['json']['id'] ?? '';
$bugMemberPost = httpReq('POST', '/api/bug-reports', [
    'subject' => 'Member bug ' . $uSuffix,
    'description' => 'UPI QR does not load on my phone.',
    'bugType' => 'Payment',
    'priority' => 'urgent'
], $memToken);
$bugMemberId = $bugMemberPost['json']['id'] ?? '';

$bugDbPdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bugDbStmt = $bugDbPdo->prepare("SELECT * FROM bug_reports WHERE id = ?");
$bugDbStmt->execute([$bugViewerId]);
$bugViewerRow = $bugDbStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$bugDbStmt->closeCursor();
assertTrue(
    $rBugViewerPost['code'] === 201 && strpos($bugViewerId, 'bug_') === 0 &&
    $rBugRecPost['code'] === 201 && strpos($bugRecId, 'bug_') === 0 &&
    $bugMemberPost['code'] === 201 && strpos($bugMemberId, 'bug_') === 0 &&
    ($bugViewerRow['reporterName'] ?? '') === 'North Viewer' &&
    strtolower((string)($bugViewerRow['reporterEmail'] ?? '')) === 'viewer@oxyfit.test' &&
    ($bugViewerRow['reporterRole'] ?? '') === 'viewer' &&
    ($bugViewerRow['branchId'] ?? '') === 'HQ' &&
    ($bugViewerRow['subject'] ?? '') === $bugViewerSubject &&
    ($bugViewerRow['description'] ?? '') === 'Sidebar toggle stuck on mobile viewport.' &&
    ($bugViewerRow['bugType'] ?? '') === 'UI' &&
    ($bugViewerRow['priority'] ?? '') === 'high' &&
    ($bugViewerRow['status'] ?? '') === 'open' &&
    strpos((string)($bugViewerRow['errorInfo'] ?? ''), 'TypeError') !== false &&
    ($bugViewerRow['pageUrl'] ?? '') === 'https://app.oxyfit.test/#dashboard' &&
    ($bugViewerRow['userAgent'] ?? '') === 'Mozilla/5.0 OxyFitTest' &&
    strpos((string)($bugViewerRow['screenshot'] ?? ''), 'data:image/png') === 0 &&
    !empty($bugViewerRow['createdAt']) &&
    ($rBugRecPost['json']['report']['bugType'] ?? '') === 'Payments' &&
    ($rBugRecPost['json']['report']['reporterRole'] ?? '') === 'receptionist' &&
    ($bugMemberPost['json']['report']['reporterRole'] ?? '') === 'member',
    'Bug Tracker: non-root roles (viewer, receptionist, member) submit reports stored with reporter name/email/role/branch, description, error info and screenshot'
);

$rBugViewerList = httpReq('GET', '/api/bug-reports', null, $bugViewerToken);
$bugViewerIds = array_column($rBugViewerList['json']['reports'] ?? [], 'id');
$rBugRecList = httpReq('GET', '/api/bug-reports', null, $recToken);
$bugRecIds = array_column($rBugRecList['json']['reports'] ?? [], 'id');
$rBugMemberList = httpReq('GET', '/api/bug-reports', null, $memToken);
$bugMemberIds = array_column($rBugMemberList['json']['reports'] ?? [], 'id');
assertTrue(
    $rBugViewerList['code'] === 200 && ($rBugViewerList['json']['scope'] ?? '') === 'own' &&
    in_array($bugViewerId, $bugViewerIds, true) &&
    !in_array($bugRecId, $bugViewerIds, true) && !in_array($bugMemberId, $bugViewerIds, true) &&
    in_array($bugRecId, $bugRecIds, true) &&
    !in_array($bugViewerId, $bugRecIds, true) && !in_array($bugMemberId, $bugRecIds, true) &&
    in_array($bugMemberId, $bugMemberIds, true) &&
    !in_array($bugViewerId, $bugMemberIds, true) && !in_array($bugRecId, $bugMemberIds, true),
    'Bug Tracker isolation: each non-root user sees only their own reports and never another user\'s'
);

$rBugRootList = httpReq('GET', '/api/bug-reports', null, $rootToken);
$bugRootIds = array_column($rBugRootList['json']['reports'] ?? [], 'id');
$rBugRootFiltered = httpReq('GET', '/api/bug-reports?status=open', null, $rootToken);
assertTrue(
    $rBugRootList['code'] === 200 && ($rBugRootList['json']['scope'] ?? '') === 'all' &&
    in_array($bugViewerId, $bugRootIds, true) && in_array($bugRecId, $bugRootIds, true) && in_array($bugMemberId, $bugRootIds, true) &&
    isset($rBugRootList['json']['stats']['open'], $rBugRootList['json']['stats']['total']) &&
    (int)$rBugRootList['json']['stats']['total'] >= 3 &&
    (int)$rBugRootList['json']['stats']['open'] >= 3 &&
    $rBugRootFiltered['code'] === 200 && count($rBugRootFiltered['json']['reports'] ?? []) >= 3,
    'Bug Tracker: Root sees every report centrally with status statistics and status filter'
);

$rBugViewerPut = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'closed'], $bugViewerToken);
$rBugAdminPut = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'resolved'], $adminToken);
$rBugRecPut = httpReq('PUT', '/api/bug-reports', ['id' => $bugRecId, 'status' => 'in_progress'], $recToken);
assertTrue(
    $rBugViewerPut['code'] === 403 && $rBugAdminPut['code'] === 403 && $rBugRecPut['code'] === 403,
    'Bug Tracker: only Root can review/update status (viewer, admin, receptionist all 403)'
);

$rBugBadStatus = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'wontfix'], $rootToken);
$rBugMissing = httpReq('PUT', '/api/bug-reports', ['id' => 'bug_does_not_exist', 'status' => 'closed'], $rootToken);
$rBugProgress = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'in_progress', 'adminNotes' => 'Reproduced on mobile.'], $rootToken);
$rBugProgressRow = $rBugProgress['json']['report'] ?? [];
assertTrue(
    $rBugBadStatus['code'] === 400 && $rBugMissing['code'] === 404 &&
    $rBugProgress['code'] === 200 && ($rBugProgressRow['status'] ?? '') === 'in_progress' &&
    ($rBugProgressRow['adminNotes'] ?? '') === 'Reproduced on mobile.' &&
    !empty($rBugProgressRow['reviewedBy']) && !empty($rBugProgressRow['reviewedAt']) &&
    empty($rBugProgressRow['resolvedAt']) && empty($rBugProgressRow['closedAt']),
    'Bug Tracker: invalid status rejected (400), missing report 404, and Open -> In Progress records reviewer, timestamp and notes'
);

$rBugResolved = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'resolved'], $rootToken);
$rBugResolvedRow = $rBugResolved['json']['report'] ?? [];
$rBugClosed = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'closed'], $rootToken);
$rBugClosedRow = $rBugClosed['json']['report'] ?? [];
$rBugReopen = httpReq('PUT', '/api/bug-reports', ['id' => $bugViewerId, 'status' => 'open'], $rootToken);
$rBugReopenRow = $rBugReopen['json']['report'] ?? [];
assertTrue(
    $rBugResolved['code'] === 200 && ($rBugResolvedRow['status'] ?? '') === 'resolved' &&
    !empty($rBugResolvedRow['resolvedBy']) && !empty($rBugResolvedRow['resolvedAt']) &&
    ($rBugResolvedRow['adminNotes'] ?? '') === 'Reproduced on mobile.' &&
    $rBugClosed['code'] === 200 && ($rBugClosedRow['status'] ?? '') === 'closed' &&
    !empty($rBugClosedRow['closedBy']) && !empty($rBugClosedRow['closedAt']) &&
    empty($rBugClosedRow['resolvedAt']) &&
    $rBugReopen['code'] === 200 && ($rBugReopenRow['status'] ?? '') === 'open' &&
    empty($rBugReopenRow['reviewedAt']) && empty($rBugReopenRow['resolvedAt']) && empty($rBugReopenRow['closedAt']),
    'Bug Tracker: Resolved/Closed transitions set the matching actor + timestamp, preserve notes, and reopening clears review metadata'
);

$rBugViewerAfterClose = httpReq('GET', '/api/bug-reports', null, $bugViewerToken);
$rBugViewerAfterRow = null;
foreach (($rBugViewerAfterClose['json']['reports'] ?? []) as $rep) {
    if (($rep['id'] ?? '') === $bugViewerId) { $rBugViewerAfterRow = $rep; break; }
}
$bugPendStd = httpReq('POST', '/api/students', [
    'branchId' => 'HQ',
    'firstName' => 'Pending',
    'lastName' => 'BugMember',
    'phone' => '9899912345',
    'email' => 'bug.pend.' . $uSuffix . '@oxyfit.test',
    'belt' => 'White Belt',
    'monthlyFee' => 1000
], $adminToken);
$bugPendUserId = '';
$bugPendUser = httpReq('POST', '/api/staff', [
    'name' => 'Pending Bug Member',
    'username' => 'bug_pend_' . $uSuffix,
    'email' => 'bug.pend.' . $uSuffix . '@oxyfit.test',
    'password' => 'BugPend@1234',
    'role' => 'member',
    'branchId' => 'HQ',
    'linkedStudentId' => $bugPendStd['json']['studentId'] ?? ''
], $adminToken);
$bugPendUserId = (string)($bugPendUser['json']['id'] ?? '');
if ($bugPendUserId === '') {
    $bugPendLookup = $bugDbPdo->prepare("SELECT id FROM users WHERE username = ?");
    $bugPendLookup->execute(['bug_pend_' . $uSuffix]);
    $bugPendUserId = (string)$bugPendLookup->fetchColumn();
    $bugPendLookup->closeCursor();
}
if ($bugPendUserId !== '') {
    $bugDbPdo->prepare("UPDATE users SET approvalStatus = 'pending' WHERE id = ?")->execute([$bugPendUserId]);
}
$bugPendLogin = httpReq('POST', '/api/login', ['username' => 'bug_pend_' . $uSuffix, 'password' => 'BugPend@1234']);
$bugPendToken = (string)($bugPendLogin['json']['token'] ?? '');
$rPendingBugPost = httpReq('POST', '/api/bug-reports', ['subject' => 'Pending member bug', 'description' => 'Should be blocked'], $bugPendToken);
assertTrue(
    $rPendingBugPost['code'] === 403 &&
    $rPendingBugPost['json']['error'] !== null &&
    $rBugViewerAfterRow !== null && ($rBugViewerAfterRow['status'] ?? '') === 'open',
    'Bug Tracker: pending-approval members cannot submit reports (403), and reporters see their own updated status'
);

$idxBugSrc = (string)file_get_contents($rootDir . '/index.php');
$rVersionPub = httpReq('GET', '/api/version');
$rootWordLeaks = [];
foreach (['index.php', 'app.js'] as $srcFile) {
    foreach (preg_split('/\R/', (string)file_get_contents($rootDir . '/' . $srcFile)) as $ln => $line) {
        if (preg_match('/^\s*(\/\/|\*|<!--)/', $line)) continue;
        if (preg_match('/(>[^<]*\b(ROOT|Root)\b[^<]*<|[\'"`][^\'"`]*\b(ROOT|Root)\b[^\'"`]*[\'"`])/', $line)) $rootWordLeaks[] = "$srcFile:" . ($ln + 1);
    }
}
$versionText = json_encode([$rVersionPub['json']['releaseTitle'] ?? '', $rVersionPub['json']['updates'] ?? []]);
assertTrue(
    empty($rootWordLeaks) && !preg_match('/\broot\b/i', (string)$versionText),
    'UI text and published update notes never mention the platform root account' . ($rootWordLeaks ? ' (' . implode(', ', array_slice($rootWordLeaks, 0, 5)) . ')' : '')
);
$appBugSrc = (string)file_get_contents($rootDir . '/app.js');
assertTrue(
    preg_match('/<a[^>]*data-admin-sec="bug-tracker"[^>]*id="nav-admin-bug-tracker-link"[^>]*class="[^"]*root-only-nav/', $idxBugSrc) === 1 &&
    strpos($idxBugSrc, 'id="admin-sec-bug-tracker"') !== false &&
    strpos($idxBugSrc, 'id="bug-tracker-table-body"') !== false &&
    strpos($appBugSrc, "'bug-tracker'") !== false &&
    strpos($appBugSrc, "/api/bug-reports") !== false &&
    preg_match('/sidebar-report-bug-btn\'?\)?\?\.classList\.toggle\(\'hidden\', isRoot\)/', $appBugSrc) === 1 &&
    strpos((string)file_get_contents($rootDir . '/api/routes/support_member.php'), "if (isRootUser(\$user)) {\n                jsonError('Bug reports are reviewed in the Bug Tracker.") !== false,
    'Bug Tracker UI: Root-only sidebar section in ROOT dashboard, Report Bug hidden for Root (and guarded), reporting retained for other authorised roles'
);

// F. Dynamic versioning: file read per request, auth gates, live bump + restore
$verFileAbs = __DIR__ . '/../version.txt';
$notesFileAbs = __DIR__ . '/../config/release_notes.json';
$savedVerContent = file_get_contents($verFileAbs);
$savedNotesContent = file_get_contents($notesFileAbs);
$rVerBase = httpReq('GET', '/api/version');
$currentVerFromFile = trim((string)$savedVerContent);
$rVerAdminInfo = httpReq('GET', '/api/admin/versions', null, $rootToken);
$rVerAdminUnauth = httpReq('GET', '/api/admin/versions');
$rVerPostAdmin = httpReq('POST', '/api/admin/versions', ['bumpType' => 'patch', 'title' => 'Forbidden'], $adminToken);
$expectedNextVer = incrementSemanticVersion($currentVerFromFile, 'patch');
$newVerTitle = 'Dynamic Version Test ' . $uSuffix;
$rVerBump = httpReq('POST', '/api/admin/versions', [
    'bumpType' => 'patch',
    'title' => $newVerTitle,
    'notes' => "- Dynamic version bump " . $uSuffix
], $rootToken);
try {
    $versionFileChangedOnDisk = trim((string)@file_get_contents($verFileAbs)) === $expectedNextVer;
    $rVerAfterBump = httpReq('GET', '/api/version');
    $rVerAdminAfter = httpReq('GET', '/api/admin/versions', null, $rootToken);
    $rDbAfterBump = httpReq('GET', '/api/db', null, $adminToken);
} finally {
    if ($savedVerContent !== false) @file_put_contents($verFileAbs, $savedVerContent);
    if ($savedNotesContent !== false) @file_put_contents($notesFileAbs, $savedNotesContent);
}
$rVerRestored = httpReq('GET', '/api/version');
$historyHit = false;
foreach (($rVerAdminAfter['json']['history'] ?? []) as $hRow) {
    if (($hRow['version'] ?? '') === $expectedNextVer && ($hRow['title'] ?? '') === $newVerTitle) { $historyHit = true; break; }
}
assertTrue(
    $rVerBase['code'] === 200 &&
    ($rVerBase['json']['version'] ?? '') === $currentVerFromFile &&
    ($rVerAdminInfo['code'] ?? 0) === 200 &&
    ($rVerAdminInfo['json']['currentVersion'] ?? '') === $currentVerFromFile &&
    !empty($rVerAdminInfo['json']['buildId']) &&
    is_array($rVerAdminInfo['json']['history'] ?? null) &&
    $rVerAdminUnauth['code'] === 401 &&
    $rVerPostAdmin['code'] === 403 &&
    $rVerBump['code'] === 200 &&
    ($rVerBump['json']['version'] ?? '') === $expectedNextVer &&
    $versionFileChangedOnDisk &&
    ($rVerAfterBump['json']['version'] ?? '') === $expectedNextVer &&
    ($rVerAdminAfter['json']['currentVersion'] ?? '') === $expectedNextVer &&
    ($rDbAfterBump['json']['version'] ?? '') === $expectedNextVer &&
    $historyHit,
    'Version control updates dynamically and propagates to /api/version, /api/admin/versions and /api/db with root-only writes'
);
assertTrue(
    $rVerRestored['code'] === 200 &&
    ($rVerRestored['json']['version'] ?? '') === $currentVerFromFile &&
    trim((string)file_get_contents($verFileAbs)) === $currentVerFromFile,
    'Version bump test restores original version and release notes files'
);

// G. Critical security: no dashboard splash before login (server-side gate, revocation, no-store)
// The Admin password was reset by Root and then rotated by the Admin earlier in this suite.
$secAdminCurrentPass = 'Tenant!Rotated#2026x';
$secRootLogin = httpReq('POST', '/api/login', ['username' => 'root', 'password' => $testRootPass]);
$secAdminLogin = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $secAdminCurrentPass]);
$secRootToken = (string)($secRootLogin['json']['token'] ?? '');
$secAdminToken = (string)($secAdminLogin['json']['token'] ?? '');

// G1. Unauthenticated shell HTML: login only, dashboard markup not emitted at all
$rShellAnon = httpReq('GET', '/');
$rShellAnonHeaders = httpReq('GET', '/');
$chShellAnon = curl_init($baseUrl . '/');
curl_setopt_array($chShellAnon, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
$rawShellAnon = (string)curl_exec($chShellAnon);
$shellAnonHeaderSize = (int)curl_getinfo($chShellAnon, CURLINFO_HEADER_SIZE);
$shellAnonHeaders = substr($rawShellAnon, 0, $shellAnonHeaderSize);
$rShellBadCookie = httpReq('GET', '/', null, null, ['Cookie: oxyfit_session=deadbeefdeadbeef']);
assertTrue(
    $rShellAnon['code'] === 200 &&
    strpos($rShellAnon['raw'], 'id="view-login"') !== false &&
    strpos($rShellAnon['raw'], 'id="app-wrapper"') === false &&
    strpos($rShellAnon['raw'], 'id="desktop-sidebar"') === false &&
    strpos($rShellAnon['raw'], 'OXYFIT_SERVER_AUTHENTICATED = false') !== false &&
    strpos($rShellAnon['raw'], 'OXYFIT_SERVER_USER_ID = null') !== false &&
    $rShellBadCookie['code'] === 200 &&
    strpos($rShellBadCookie['raw'], 'id="app-wrapper"') === false,
    'Security (no splash): unauthenticated GET / emits login-only markup, never the dashboard shell, even with a forged session cookie'
);
assertTrue(
    stripos($shellAnonHeaders, 'Cache-Control: no-store') !== false &&
    stripos($shellAnonHeaders, 'Pragma: no-cache') !== false,
    'Security (no splash): unauthenticated shell page is served with no-store / no-cache headers'
);

// G2. Authenticated shell via Bearer token and via HttpOnly session cookie
$rShellBearer = httpReq('GET', '/', null, $secRootToken);
$rShellCookie = httpReq('GET', '/', null, null, ['Cookie: oxyfit_session=' . $secAdminToken]);
assertTrue(
    $rShellBearer['code'] === 200 &&
    strpos($rShellBearer['raw'], 'id="app-wrapper"') !== false &&
    strpos($rShellBearer['raw'], 'id="desktop-sidebar"') !== false &&
    strpos($rShellBearer['raw'], 'OXYFIT_SERVER_AUTHENTICATED = true') !== false &&
    preg_match('/id="view-login" class="hidden /', $rShellBearer['raw']) === 1 &&
    $rShellCookie['code'] === 200 &&
    strpos($rShellCookie['raw'], 'id="app-wrapper"') !== false &&
    strpos($rShellCookie['raw'], 'OXYFIT_SERVER_AUTHENTICATED = true') !== false,
    'Security (no splash): server renders the dashboard shell only for a verified Bearer or session-cookie user and hides login'
);

// G3. Session cookie is HttpOnly, re-issued with sliding expiry, and works for API auth
$chSecBearer = curl_init($baseUrl . '/');
curl_setopt_array($chSecBearer, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $secRootToken]
]);
$rawSecBearer = (string)curl_exec($chSecBearer);
$secBearerHeaderSize = (int)curl_getinfo($chSecBearer, CURLINFO_HEADER_SIZE);
$secBearerHeaders = substr($rawSecBearer, 0, $secBearerHeaderSize);
$rCookieDb = httpReq('GET', '/api/db', null, null, ['Cookie: oxyfit_session=' . $secAdminToken]);
assertTrue(
    stripos($secBearerHeaders, 'Set-Cookie: oxyfit_session=' . $secRootToken) !== false &&
    stripos($secBearerHeaders, 'HttpOnly') !== false &&
    $rCookieDb['code'] === 200 &&
    isset($rCookieDb['json']['users'][0]),
    'Security (no splash): session cookie is HttpOnly, refreshed on authenticated shell loads, and authenticates API calls'
);

// G4. Protected APIs hard-require a live session (401 for missing/bogus token)
$secProtectedPaths = ['/api/db', '/api/students', '/api/staff', '/api/financials', '/api/bug-reports', '/api/audit-logs', '/api/branches', '/api/admin/versions'];
$secProtectedAllBlocked = true;
$secProtectedDetail = [];
foreach ($secProtectedPaths as $secPath) {
    $resAnon = httpReq('GET', $secPath);
    $resBad = httpReq('GET', $secPath, null, 'bogus_token_' . $uSuffix);
    if ($resAnon['code'] !== 401 || $resBad['code'] !== 401) {
        $secProtectedAllBlocked = false;
        $secProtectedDetail[] = $secPath . ':anon=' . $resAnon['code'] . ',bogus=' . $resBad['code'];
    }
}
$rSecPostAnon = httpReq('POST', '/api/students', ['firstName' => 'Anon', 'lastName' => 'Hack', 'branchId' => 'HQ']);
$rSecVerifyAnon = httpReq('POST', '/api/verify-session', []);
$rSecPublicVer = httpReq('GET', '/api/version');
assertTrue(
    $secProtectedAllBlocked &&
    $rSecPostAnon['code'] === 401 &&
    $rSecVerifyAnon['code'] === 401 &&
    ($rSecVerifyAnon['json']['valid'] ?? true) === false &&
    $rSecPublicVer['code'] === 200,
    'Security (no splash): every protected API returns 401 without a valid session while public endpoints stay reachable'
        . (empty($secProtectedDetail) ? '' : ' [' . implode('; ', $secProtectedDetail) . ']')
);

// G5. Logout revokes the session server-side and removes shell access immediately
$rSecLogout = httpReq('POST', '/api/logout', [], $secAdminToken);
$rSecDbAfterLogout = httpReq('GET', '/api/db', null, $secAdminToken);
$rSecVerifyAfterLogout = httpReq('POST', '/api/verify-session', ['token' => $secAdminToken], $secAdminToken);
$rSecShellAfterLogout = httpReq('GET', '/', null, $secAdminToken);
$rSecShellCookieAfterLogout = httpReq('GET', '/', null, null, ['Cookie: oxyfit_session=' . $secAdminToken]);
assertTrue(
    $rSecLogout['code'] === 200 &&
    ($rSecLogout['json']['success'] ?? false) === true &&
    $rSecDbAfterLogout['code'] === 401 &&
    $rSecVerifyAfterLogout['code'] === 401 &&
    $rSecShellAfterLogout['code'] === 200 &&
    strpos($rSecShellAfterLogout['raw'], 'id="app-wrapper"') === false &&
    strpos($rSecShellAfterLogout['raw'], 'OXYFIT_SERVER_AUTHENTICATED = false') !== false &&
    strpos($rSecShellCookieAfterLogout['raw'], 'id="app-wrapper"') === false,
    'Security (no splash): logout terminates the server session so the old token/cookie can no longer load the dashboard or call APIs'
);

// G6. Idle-expired session is rejected server-side and cannot render the shell
$secExpLogin = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $secAdminCurrentPass]);
$secExpToken = (string)($secExpLogin['json']['token'] ?? '');
$secExpUpdated = false;
try {
    $secDbPdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $secDbPdo->exec('PRAGMA busy_timeout = 5000;');
    $secExpStmt = $secDbPdo->prepare("UPDATE sessions SET expiresAt = ? WHERE token = ?");
    $secExpStmt->execute([date('c', time() - 3600), $secExpToken]);
    $secExpUpdated = $secExpStmt->rowCount() > 0;
    $secDbPdo = null;
} catch (Throwable $e) {
    $secExpUpdated = false;
}
$rSecExpDb = httpReq('GET', '/api/db', null, $secExpToken);
$rSecExpVerify = httpReq('POST', '/api/verify-session', ['token' => $secExpToken], $secExpToken);
$rSecExpShell = httpReq('GET', '/', null, $secExpToken);
assertTrue(
    $secExpToken !== '' &&
    $secExpUpdated &&
    $rSecExpDb['code'] === 401 &&
    $rSecExpVerify['code'] === 401 &&
    $rSecExpShell['code'] === 200 &&
    strpos($rSecExpShell['raw'], 'id="app-wrapper"') === false &&
    strpos($rSecExpShell['raw'], 'OXYFIT_SERVER_AUTHENTICATED = false') !== false,
    'Security (no splash): an expired session is purged and rejected by the API and the shell renderer'
);

// G7. API responses and dashboard shell are uncacheable (no-store headers + client/proxy rules)
$chSecDb = curl_init($baseUrl . '/api/db');
curl_setopt_array($chSecDb, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $secRootToken]
]);
$rawSecDb = (string)curl_exec($chSecDb);
$secDbHeaderSize = (int)curl_getinfo($chSecDb, CURLINFO_HEADER_SIZE);
$secDbHeaders = substr($rawSecDb, 0, $secDbHeaderSize);
$chSecShellAuth = curl_init($baseUrl . '/');
curl_setopt_array($chSecShellAuth, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $secRootToken]
]);
$rawSecShellAuth = (string)curl_exec($chSecShellAuth);
$secShellAuthHeaderSize = (int)curl_getinfo($chSecShellAuth, CURLINFO_HEADER_SIZE);
$secShellAuthHeaders = substr($rawSecShellAuth, 0, $secShellAuthHeaderSize);
$htaccessSrc = (string)@file_get_contents($rootDir . '/.htaccess');
assertTrue(
    stripos($secDbHeaders, 'Cache-Control: no-store') !== false &&
    stripos($secShellAuthHeaders, 'Cache-Control: no-store') !== false &&
    stripos($htaccessSrc, 'OXYFIT_PRIVATE_RESPONSE') !== false &&
    stripos($htaccessSrc, 'Header always set Cache-Control "no-store') !== false &&
    stripos($htaccessSrc, 'Header always set Pragma "no-cache"') !== false,
    'Security (no splash): dashboard shell, authenticated shell and API responses all carry no-store / no-cache headers (PHP + .htaccess)'
);

// G8. Client lifecycle source hardening: shell detection, bfcache defeat, non-splash navigation
$secAppSrc = (string)file_get_contents($rootDir . '/app.js');
$secIdxSrc = (string)file_get_contents($rootDir . '/index.php');
$secRouterSrc = (string)file_get_contents($rootDir . '/api/router.php');
$secAuthSrc = (string)file_get_contents($rootDir . '/includes/auth.php');
assertTrue(
    strpos($secIdxSrc, '<?php if ($serverAuthUser): ?>') !== false &&
    strpos($secIdxSrc, 'OXYFIT_SERVER_AUTHENTICATED') !== false &&
    strpos($secRouterSrc, '$publicExactPaths') !== false &&
    strpos($secRouterSrc, "jsonError('Unauthorized. Session expired or invalid token.', 401, ['reason'") !== false &&
    strpos($secAuthSrc, "setcookie('oxyfit_session', \$token, oxyfit_session_cookie_options(\$newExpTs))") !== false &&
    strpos($secAppSrc, 'function hasServerDashboardShell()') !== false &&
    strpos($secAppSrc, 'function isServerAuthenticatedShell()') !== false &&
    strpos($secAppSrc, 'function redirectToServerLogin(') !== false &&
    strpos($secAppSrc, 'function handleSessionExpired(') !== false &&
    strpos($secAppSrc, 'function finishLoginAndEnterApp(') !== false &&
    strpos($secAppSrc, 'function setupSessionLifecycleGuards()') !== false &&
    strpos($secAppSrc, "event.persisted") !== false &&
    strpos($secAppSrc, "addEventListener('pageshow'") !== false &&
    strpos($secAppSrc, 'oxyfit_reauth_guard') !== false &&
    strpos($secAppSrc, 'window.location.replace(appPath())') !== false &&
    strpos($secAppSrc, "credentials: 'same-origin'") !== false &&
    strpos($secAppSrc, "cache: 'no-store'") !== false,
    'Security (no splash): server-rendered auth gate, router default-deny and client bfcache/session-expiry hardening are wired end-to-end'
);


// H1. Section 8: Responsive navigation source & markup (mobile / tablet / desktop)
$respCssSrc = (string)file_get_contents($rootDir . '/styles.css');
$respIdxSrc = (string)file_get_contents($rootDir . '/index.php');
$respAppSrc = (string)file_get_contents($rootDir . '/app.js');
$respSetupSrc = (string)file_get_contents($rootDir . '/setup.php');
$respVerifySrc = (string)file_get_contents($rootDir . '/verify.php');
assertTrue(
    strpos($respCssSrc, '@media (max-width: 767px)') !== false &&
    preg_match('/@media\s*\(max-width:\s*767px\)\s*\{[^}]*#desktop-sidebar\s*,\s*#mobile-sidebar-backdrop\s*\{\s*display:\s*none\s*!important;/s', $respCssSrc) === 1 &&
    strpos($respCssSrc, '#desktop-sidebar.sidebar-collapsed') !== false &&
    strpos($respCssSrc, '@media (min-width: 1024px)') !== false &&
    strpos($respCssSrc, 'env(safe-area-inset-bottom') !== false &&
    strpos($respCssSrc, '#mobile-more-sheet') !== false,
    'Section 8 (mobile): desktop sidebar is completely hidden below 768px via CSS, bottom nav respects safe-area, More sheet styles exist'
);
assertTrue(
    strpos($respIdxSrc, 'id="mobile-more-btn"') !== false &&
    strpos($respIdxSrc, 'id="mobile-more-sheet"') !== false &&
    strpos($respIdxSrc, 'id="mobile-more-list"') !== false &&
    strpos($respIdxSrc, 'toggleMobileMoreSheet(true)') !== false &&
    strpos($respIdxSrc, 'onclick="toggleMobileSidebar(true)"') === false &&
    strpos($respIdxSrc, 'id="sidebar-collapse-toggle"') !== false &&
    strpos($respIdxSrc, 'toggleSidebarCollapse()') !== false,
    'Section 8 (mobile + tablet): mobile bottom bar exposes More sheet, drawer hamburger removed, tablet sidebar collapse toggle present'
);
assertTrue(
    strpos($respAppSrc, 'function setupResponsiveNavigation()') !== false &&
    strpos($respAppSrc, 'function refreshMobileMoreSheet()') !== false &&
    strpos($respAppSrc, 'window.toggleMobileMoreSheet = function') !== false &&
    strpos($respAppSrc, 'window.toggleSidebarCollapse = function') !== false &&
    strpos($respAppSrc, 'function applySidebarCollapsed(') !== false &&
    strpos($respAppSrc, 'const SIDEBAR_COLLAPSE_KEY') !== false &&
    strpos($respAppSrc, 'localStorage.getItem(SIDEBAR_COLLAPSE_KEY)') !== false &&
    strpos($respAppSrc, 'refreshMobileMoreSheet();') !== false &&
    strpos($respAppSrc, 'setupResponsiveNavigation') !== false &&
    strpos($respAppSrc, "window.matchMedia('(max-width: 767px)')") !== false,
    'Section 8 (JS): responsive navigation controller wired — More sheet, tablet collapse, localStorage persistence, desktop reset'
);
assertTrue(
    strpos($respCssSrc, '.table-scroll-container') !== false &&
    substr_count($respIdxSrc, 'overflow-x-auto table-scroll-container') >= 2 &&
    strpos($respIdxSrc, 'class="modern-search-wrapper relative flex-1 min-w-0') !== false &&
    strpos($respIdxSrc, 'id="adm-users-role-filter" onchange="renderAdminUsersTable()" class="bg-white border border-slate-300 text-xs font-medium rounded-xl w-full sm:w-auto sm:min-w-[150px]"') !== false &&
    strpos($respIdxSrc, 'id="schedule-branch-filter" onchange="renderTrainingSchedule()" class="bg-slate-50 border border-slate-200 text-xs font-medium rounded-xl w-full sm:w-auto sm:min-w-[150px]"') !== false &&
    strpos($respIdxSrc, 'id="rbac-active-role-select"') !== false &&
    strpos($respIdxSrc, 'grid grid-cols-1 sm:grid-cols-3 gap-2 text-center') !== false &&
    strpos($respIdxSrc, 'grid grid-cols-1 sm:grid-cols-2 gap-3') !== false &&
    strpos($respIdxSrc, 'grid grid-cols-1 sm:grid-cols-2 gap-2') !== false,
    'Section 8 (overflow): filter selects wrap/full-width on mobile, grids stack, student-detail tables scroll horizontally'
);
assertTrue(
    strpos($respSetupSrc, 'grid grid-cols-2 sm:grid-cols-5 gap-1.5 relative') !== false &&
    strpos($respSetupSrc, 'text-[10px] sm:text-[11px] font-bold text-slate-900 mt-1 leading-tight') !== false &&
    strpos($respVerifySrc, 'grid grid-cols-1 sm:grid-cols-2 gap-3 p-4 rounded-xl bg-slate-50') !== false,
    'Section 8 (setup/verify): installer stepper and verification grid fit small mobile widths'
);

assertTrue(
    strpos($respCssSrc, "#mobile-bottom-nav #mobile-more-btn {\n    flex: 0 0 3.25rem;") !== false &&
    strpos($respCssSrc, "#mobile-bottom-nav a {\n    flex: 1 1 0%;") !== false &&
    strpos($respCssSrc, "max-height: calc(100dvh - 1rem) !important;") !== false &&
    strpos($respIdxSrc, 'id="mobile-more-btn" onclick="toggleMobileMoreSheet(true)" class="shrink-0 flex flex-col items-center justify-center gap-1 px-1 py-1.5') !== false &&
    strpos($respIdxSrc, 'p-4 sm:p-6 overflow-y-auto flex-1 min-h-0 max-h-[530px]') !== false &&
    strpos($respAppSrc, 'grid grid-cols-1 sm:grid-cols-2 gap-3">') !== false,
    'Section 9 (mobile polish): bottom-nav More button keeps fixed width, modals fit small viewports, student-detail modal and approval grids are responsive'
);
assertTrue(
    strpos($respIdxSrc, 'bg-white/95 backdrop-blur-md w-full max-w-md rounded-xl shadow-2xl border border-slate-200 p-5 sm:p-8 space-y-6') !== false,
    'Section 9 (login): login card padding adapts to small screens'
);

// ---------------------------------------------------------------------------
// Auth / Audit / OIDC / Localhost-default hardening (source + behavioural)
// ---------------------------------------------------------------------------
require_once $rootDir . '/includes/services/oidc.php';
$badJwt = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.' . rtrim(strtr(base64_encode(json_encode([
    'iss' => 'https://evil.example',
    'aud' => 'wrong-client',
    'exp' => time() + 3600,
    'nonce' => 'n1',
    'email' => 'x@y.z',
    'sub' => 'sub1'
])), '+/', '-_'), '=') . '.fakesig';
$oidcReject = oidcVerifyIdToken($badJwt, [
    'issuer' => 'https://login.microsoftonline.com/tenant/v2.0',
    'clientId' => 'real-client'
], ['jwks_uri' => ''], 'n1');
assertTrue($oidcReject === null, 'OIDC rejects ID tokens with wrong issuer/audience (untrusted claims)');

$loginIdx = (string)file_get_contents($rootDir . '/index.php');
$posUser = strpos($loginIdx, 'id="login-username"');
$posPass = strpos($loginIdx, 'id="login-password"');
$posRemember = strpos($loginIdx, 'id="login-remember"');
$posSubmit = strpos($loginIdx, 'id="btn-login-submit"');
$posOidc = strpos($loginIdx, 'id="btn-oidc-login"');
$posForgot = strpos($loginIdx, 'id="link-forgot-password"');
$forgotTag = $posForgot !== false ? substr($loginIdx, $posForgot, (int)strpos($loginIdx, '>', $posForgot) - $posForgot) : '';
assertTrue(
    $posUser !== false && $posPass !== false && $posRemember !== false && $posSubmit !== false &&
    $posOidc !== false && $posForgot !== false &&
    $posUser < $posPass && $posPass < $posRemember && $posRemember < $posSubmit &&
    $posSubmit < $posOidc && $posOidc < $posForgot &&
    strpos($forgotTag, 'tabindex="-1"') === false &&
    strpos($loginIdx, 'cfg-oidc-enabled') !== false,
    'Login markup: Username → Password → Remember → Sign In → alternative auth → Forgot Password (keyboard reachable, last)'
);

$auditFn = (string)file_get_contents($rootDir . '/includes/functions.php');
assertTrue(
    strpos($auditFn, 'function resolveAuditActorSnapshot') !== false &&
    strpos($auditFn, 'actorSnapshot') !== false &&
    strpos($auditFn, 'actorName') !== false,
    'Audit logger stores durable username/name/role snapshots resolved from the users table'
);

$localDevSrc = (string)file_get_contents($rootDir . '/includes/localhost_dev.php');
assertTrue(
    strpos($localDevSrc, 'function oxyfitIsLocalDevelopmentEnvironment') !== false &&
    strpos($localDevSrc, 'Adm1n@123') === false &&
    strpos($localDevSrc, 'local_dev_password.txt') !== false &&
    strpos($localDevSrc, 'env_credentials_present') !== false &&
    strpos($localDevSrc, 'mustChangePassword = 1') !== false,
    'Localhost-only default ROOT/ADMIN passwords are gated by secure env detection and force password change'
);

$setupSrc = (string)file_get_contents($rootDir . '/setup.php');
assertTrue(
    strpos($setupSrc, "'customerInstall' => true") !== false &&
    strpos($setupSrc, 'buildSetupRequirements') !== false &&
    strpos($setupSrc, 'cURL Extension') !== false,
    'Customer installation wizard never applies localhost defaults and checks hosting requirements including cURL'
);

$oidcRouteSrc = (string)file_get_contents($rootDir . '/api/routes/auth_google.php');
assertTrue(
    strpos($oidcRouteSrc, "/auth/oidc/start") !== false &&
    strpos($oidcRouteSrc, "/auth/oidc/callback") !== false &&
    strpos($oidcRouteSrc, "/auth/oidc/exchange") !== false &&
    strpos($oidcRouteSrc, "/admin/oidc-config") !== false &&
    strpos($oidcRouteSrc, 'oidcVerifyIdToken') !== false,
    'OIDC authorization-code + PKCE routes and ROOT config endpoint are wired'
);

$rOidcStart = httpReq('GET', '/api/auth/oidc/start');
assertTrue(
    $rOidcStart['code'] === 400 || $rOidcStart['code'] === 502,
    'OIDC start is rejected when no provider is configured (does not break password login)'
);

// Branch payment inheritance + VPA validation + selected gateway links UI
require_once $rootDir . '/includes/services/branch_payments.php';
require_once $rootDir . '/includes/services/identifiers.php';
$vpaOk = oxyfitValidateUpiVpa('academy@oksbi');
$vpaBad = oxyfitValidateUpiVpa('not-a-vpa');
assertTrue(!empty($vpaOk['ok']) && empty($vpaBad['ok']), 'UPI VPA validator accepts NPCI-style IDs and rejects invalid values');

$rBadVpa = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default',
    'upiId' => 'invalid'
], $rootToken);
assertTrue($rBadVpa['code'] === 400, 'Organisation bank details reject invalid UPI VPA');

// Danger-zone wipe earlier in the suite removes custom branches — recreate one for payment override coverage.
$rPayBranch = httpReq('POST', '/api/branches', [
    'institutionId' => 'inst_default',
    'name' => 'Payment Desk Branch',
    'code' => 'PAYDESK',
    'city' => 'Jaipur'
], $rootToken);
$rBranchPay = httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default',
    'branchId' => 'PAYDESK',
    'upiId' => 'north.desk@oksbi',
    'upiPayeeName' => 'North Desk',
    'upiEnabled' => true
], $rootToken);
$rBranchGet = httpReq('GET', '/api/tenant/bank-details?institutionId=inst_default&branchId=PAYDESK', null, $rootToken);
$branchPay = $rBranchGet['json']['bankDetails'] ?? [];
assertTrue(
    ($rPayBranch['code'] === 200 || $rPayBranch['code'] === 409) &&
    $rBranchPay['code'] === 200 &&
    ($branchPay['upiId'] ?? '') === 'north.desk@oksbi' &&
    ($branchPay['source'] ?? '') === 'branch' &&
    in_array('upiId', $branchPay['overrides'] ?? [], true),
    'Branch payment overrides persist and report inheritance metadata'
);
httpReq('POST', '/api/tenant/bank-details', [
    'institutionId' => 'inst_default',
    'branchId' => 'PAYDESK',
    'revertToOrganisation' => true
], $rootToken);

$pgAppSrc = (string)file_get_contents($rootDir . '/app.js');
$pgIdxSrc = (string)file_get_contents($rootDir . '/index.php');
assertTrue(
    strpos($pgIdxSrc, 'selected gateway only') !== false &&
    strpos($pgAppSrc, "const selected = (document.getElementById('pg-provider')") !== false &&
    strpos($pgAppSrc, 'Credentials present') !== false &&
    strpos($pgAppSrc, 'for (const c of cards)') === false,
    'Payment gateway setup links render only the selected provider'
);
assertTrue(
    strpos($pgAppSrc, 'oxyfitIsValidUpiVpa') !== false &&
    strpos($pgAppSrc, 'rbacSelectAllForActiveRole') !== false &&
    strpos($pgAppSrc, 'rbacCopyPermissionsFromRole') !== false,
    'RBAC select-all/copy and UPI VPA preview helpers are present'
);
assertTrue(
    function_exists('oxyfitResolveDefaultBranchId') &&
    function_exists('oxyfitGenerateEntityId') &&
    oxyfitResolveDefaultBranchId(null, 'inst_default') !== '',
    'Central Ecosystem ID / context helpers are available'
);

// Clean URLs: no .php/.html in addresses; unknown paths are real 404s.
$probeUrl = function (string $method, string $path) use ($baseUrl) {
    $ch = curl_init($baseUrl . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10]);
    $raw = (string)curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc = preg_match('/^Location:\s*(\S+)/mi', $raw, $m) ? $m[1] : '';
    return ['code' => $code, 'location' => $loc, 'body' => $raw];
};
$cleanChecks = [
    ['/public/product.php', 301, '/public/product'],
    ['/public/index.php', 301, '/public/'],
    ['/public/contact.html', 301, '/public/contact'],
    ['/admission.php', 301, '/admission'],
    ['/belt_exam.php', 301, '/belt-exam'],
    ['/verify.php?id=X1', 301, '/verify?id=X1'],
    ['/index.php', 301, '/'],
];
$cleanOk = true;
foreach ($cleanChecks as [$p, $code, $loc]) {
    $r = $probeUrl('GET', $p);
    if ($r['code'] !== $code || $r['location'] !== $loc) { $cleanOk = false; echo "   clean-url mismatch: {$p} -> {$r['code']} {$r['location']}\n"; }
}
$productPage = $probeUrl('GET', '/public/product');
$pricingPage = $probeUrl('GET', '/public/pricing');
$unknownPage = $probeUrl('GET', '/public/does-not-exist');
$unknownRoot = $probeUrl('GET', '/no-such-page');
$layoutPage = $probeUrl('GET', '/public/_layout');
$publicLayoutSrc = (string)file_get_contents($rootDir . '/public/_layout.php');
assertTrue(
    $cleanOk &&
    $productPage['code'] === 200 &&
    $pricingPage['code'] === 404 &&
    !is_file($rootDir . '/public/pricing.php') && !is_file($rootDir . '/public/data/pricing.json') &&
    $unknownPage['code'] === 404 && $unknownRoot['code'] === 404 && $layoutPage['code'] === 404 &&
    !preg_match('/href="[a-z\-]+\.php/', $publicLayoutSrc) &&
    stripos($publicLayoutSrc, 'pricing') === false,
    'Clean URLs and pricing removal: .php/.html addresses redirect, public pages resolve, pricing is gone, unknown paths return 404'
);

// The product website on its own domain may use only the public captcha/enquiry endpoints.
$siteOrigin = 'Origin: https://www.oxyfit.org';
$chCors = curl_init($baseUrl . '/api/public/captcha');
curl_setopt_array($chCors, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => [$siteOrigin], CURLOPT_TIMEOUT => 10]);
$corsRaw = (string)curl_exec($chCors);
$siteContact = httpReq('POST', '/api/public/contact', ['name' => 'Cors Test', 'email' => 'cors@example.org', 'message' => 'hello there', 'captchaToken' => 'x', 'captchaAnswer' => '1'], null, [$siteOrigin]);
$evilContact = httpReq('POST', '/api/public/contact', ['name' => 'Cors Test', 'email' => 'cors@example.org', 'message' => 'hello there', 'captchaToken' => 'x', 'captchaAnswer' => '1'], null, ['Origin: https://evil.example']);
$legacyOrigin = 'Origin: https://www.oxyfit.app';
$legacyContact = httpReq('POST', '/api/public/contact', ['name' => 'Cors Test', 'email' => 'cors@example.org', 'message' => 'hello there', 'captchaToken' => 'x', 'captchaAnswer' => '1'], null, [$legacyOrigin]);
$siteLogin = httpReq('POST', '/api/login', ['username' => 'nobody', 'password' => 'x'], null, [$siteOrigin]);
assertTrue(
    stripos($corsRaw, "Access-Control-Allow-Origin: https://www.oxyfit.org") !== false &&
    stripos($corsRaw, 'Access-Control-Allow-Credentials') === false &&
    $siteContact['code'] === 400 && stripos((string)($siteContact['json']['error'] ?? ''), 'Security verification') !== false &&
    $evilContact['code'] === 403 &&
    $legacyContact['code'] === 403 &&
    $siteLogin['code'] === 403,
    'Product website origin may use public captcha/enquiry endpoints only (no credentials); other origins and endpoints stay blocked'
);


// Public docs, central contact details, demo login redirect and ROOT banner/gallery configuration.
$docsManifestSrc = (string)file_get_contents($rootDir . '/public/docs/manifest.php');
$docsIndex = $probeUrl('GET', '/docs');
$docsTopic = $probeUrl('GET', '/docs/getting-started');
$docsDeep = $probeUrl('GET', '/docs/start/getting-started');
$docsCssPage = $probeUrl('GET', '/docs/assets/docs.css');
$docsMissing = $probeUrl('GET', '/docs/no-such-topic');
$docsSourceBlocked = $probeUrl('GET', '/docs/README.md');
$docsManifestBlocked = $probeUrl('GET', '/docs/manifest.php');
$layoutBlocked = $probeUrl('GET', '/public/_layout.php');
$docsTopicCount = preg_match_all('/"file"\\s*=>|"file":/', $docsManifestSrc);
assertTrue(
    $docsIndex['code'] === 200 &&
    strpos($docsIndex['body'], 'OxyFit Documentation') !== false &&
    strpos($docsIndex['body'], 'docs.css') !== false &&
    $docsTopic['code'] === 200 &&
    $docsDeep['code'] === 200 &&
    $docsCssPage['code'] === 200 &&
    $docsMissing['code'] === 404 &&
    $docsSourceBlocked['code'] === 404 &&
    $docsManifestBlocked['code'] === 404 &&
    in_array($layoutBlocked['code'], [403, 404], true) &&
    substr_count($docsManifestSrc, '"file"') >= 22 &&
    strpos($docsIndex['body'], 'oxyfit@oxyfit.org') !== false &&
    strpos($docsIndex['body'], '+91 80070 60308') !== false &&
    strpos($docsIndex['body'], 'docs.oxyfit.org') !== false,
    // Documented canonical docs host is the only docs domain.
    'Docs: /docs and nested topic routes resolve, 22+ topics exist, private sources are blocked and contact details are central'
);

$contactPage = $probeUrl('GET', '/public/contact');
$faqPage = $probeUrl('GET', '/public/faq');
$loginRedirect = $probeUrl('GET', '/public/login');
$publicHome = $probeUrl('GET', '/public/');
$bugsPage = $probeUrl('GET', '/public/bugs');
$publicPagesOk = $contactPage['code'] === 200 && $faqPage['code'] === 200 && $bugsPage['code'] === 200;
foreach (['/public/about', '/public/product', '/public/features', '/public/solutions', '/public/company', '/public/support', '/public/demo', '/public/privacy', '/public/terms', '/public/cookie'] as $pubPath) {
    if ($probeUrl('GET', $pubPath)['code'] !== 200) $publicPagesOk = false;
}
assertTrue(
    $publicPagesOk &&
    $loginRedirect['code'] === 302 && $loginRedirect['location'] === 'https://oxyfit.app/' &&
    strpos($contactPage['body'], 'oxyfit@oxyfit.org') !== false &&
    strpos($contactPage['body'], '+91 80070 60308') !== false &&
    strpos($contactPage['body'], 'mailto:oxyfit@oxyfit.org') !== false &&
    strpos($contactPage['body'], 'tel:+918007060308') !== false &&
    strpos($contactPage['body'], 'https://wa.me/918007060308') !== false &&
    strpos($contactPage['body'], 'rel="canonical" href="https://www.oxyfit.org/contact"') !== false &&
    strpos($faqPage['body'], 'mailto:oxyfit@oxyfit.org') !== false &&
    strpos($faqPage['body'], 'tel:+918007060308') !== false &&
    strpos($faqPage['body'], 'https://wa.me/918007060308') !== false &&
    strpos($faqPage['body'], 'https://docs.oxyfit.org') !== false &&
    strpos($faqPage['body'], '<?=') === false &&
    strpos($publicHome['body'], '<?=') === false &&
    strpos($contactPage['body'], '<?=') === false &&
    strpos($publicHome['body'], 'oxy-contact-email') !== false &&
    strpos($publicHome['body'], 'https://docs.oxyfit.org') !== false &&
    strpos($publicHome['body'], 'info@oxyfit.app') === false &&
    strpos($publicHome['body'], 'oxyfit@oxyfit.app') === false &&
    strpos($publicHome['body'], 'www.oxyfit.app') === false &&
    strpos($publicHome['body'], '7040925257') === false &&
    strpos($publicHome['body'], 'Where Champions Are Made') === false &&
    strpos($publicHome['body'], 'href="pricing"') === false &&
    strpos($bugsPage['body'], 'data-bug-form') !== false,
    'Public site: clean pages resolve, contact details are centralized (oxyfit.org), docs point to docs.oxyfit.org, login uses oxyfit.app and legacy demo branding is gone'
);

$rBannerBad = httpReq('POST', '/api/admin/config', [
    'mainBannerConfig' => ['enabled' => true, 'imageUrl' => 'javascript:alert(1)', 'heading' => 'Bad']
], $rootToken);
$rGalleryBad = httpReq('POST', '/api/admin/config', [
    'instagramGalleryConfig' => ['enabled' => true, 'profileUrl' => 'https://evil.example/profile', 'items' => [['url' => 'https://evil.example/p/1']]]
], $rootToken);
$rBannerSave = httpReq('POST', '/api/admin/config', [
    'mainBannerConfig' => [
        'enabled' => true,
        'imageUrl' => 'https://example.com/banner.jpg',
        'alt' => 'Open house banner',
        'linkUrl' => '/product',
        'heading' => 'Open House Week',
        'body' => 'Join a free trial session'
    ],
    'instagramGalleryConfig' => [
        'enabled' => true,
        'profileUrl' => 'https://www.instagram.com/oxyfit/',
        'title' => 'OxyFit on Instagram',
        'items' => [[
            'url' => 'https://www.instagram.com/p/ABC123/',
            'caption' => 'Morning batch',
            'alt' => 'Members training'
        ]]
    ]
], $rootToken);
$publicWithBanner = $probeUrl('GET', '/public/');
$rPublicBranding = httpReq('GET', '/api/public/branding');
$pbCfg = $rPublicBranding['json']['branding'] ?? [];
assertTrue(
    $rBannerBad['code'] === 422 &&
    $rGalleryBad['code'] === 422 &&
    $rBannerSave['code'] === 200 &&
    ($pbCfg['mainBannerConfig']['enabled'] ?? false) === true &&
    ($pbCfg['mainBannerConfig']['imageUrl'] ?? '') === 'https://example.com/banner.jpg' &&
    ($pbCfg['instagramGalleryConfig']['items'][0]['url'] ?? '') === 'https://www.instagram.com/p/ABC123/' &&
    strpos($publicWithBanner['body'], 'site-banner') !== false &&
    strpos($publicWithBanner['body'], 'Open House Week') !== false &&
    strpos($publicWithBanner['body'], 'https://example.com/banner.jpg') !== false &&
    strpos($publicWithBanner['body'], 'instagram-grid') !== false &&
    strpos($publicWithBanner['body'], 'https://www.instagram.com/p/ABC123/') !== false,
    'ROOT main banner and Instagram gallery validate URLs, persist centrally and render on the public site'
);
httpReq('POST', '/api/admin/config', [
    'mainBannerConfig' => ['enabled' => false, 'imageUrl' => '', 'alt' => '', 'linkUrl' => '', 'heading' => '', 'body' => ''],
    'instagramGalleryConfig' => ['enabled' => false, 'profileUrl' => '', 'title' => '', 'subtitle' => '', 'items' => []]
], $rootToken);

// Dashboard tables: every table sits inside an internal scroll container so sticky headers work in real scroll parents.
$idxTableSrc = (string)file_get_contents($rootDir . '/index.php');
preg_match_all('/<table\b/i', $idxTableSrc, $tableMatches);
$scrollContainerCount = substr_count($idxTableSrc, 'table-scroll-container');
$stylesSrc = (string)file_get_contents($rootDir . '/styles.css');
assertTrue(
    count($tableMatches[0]) === 35 &&
    $scrollContainerCount >= count($tableMatches[0]) &&
    strpos($stylesSrc, 'position: sticky') !== false &&
    strpos($stylesSrc, '#app-main-scroll') !== false &&
    strpos($stylesSrc, 'min-height: 0') !== false &&
    strpos($stylesSrc, '#view-attendance .table-scroll-container') !== false,
    'Dashboard shell: all dashboard tables are wrapped in internal scroll containers with sticky headers and shell scroll boundaries'
);


// ============================================================================
// v2 UPGRADE TESTS: docs 26 topics, host policy, demo data, setup wizard,
// shared save component, module gating, logout classification.
// ============================================================================
$v2Manifest = (string)file_get_contents($rootDir . '/public/docs/manifest.php');
$v2DocsFiles = ['installation-wizard.md', 'multi-tenant-domains.md', 'demo-data-management.md', 'module-access.md'];
$v2DocsPresent = true;
foreach ($v2DocsFiles as $df) {
    if (!is_file($rootDir . '/public/docs/content/' . $df) || filesize($rootDir . '/public/docs/content/' . $df) < 200) $v2DocsPresent = false;
}
$v2DocsCss = (string)file_get_contents($rootDir . '/public/docs/assets/docs.css');
$v2DocsIndexBody = $probeUrl('GET', '/docs')['body'];
$v2DocsNewTopic = $probeUrl('GET', '/docs/demo-data-management')['body'];
assertTrue(
    substr_count($v2Manifest, '"file"') === 26 &&
    $v2DocsPresent &&
    strpos($v2Manifest, '"installation-wizard"') !== false &&
    strpos($v2Manifest, '"multi-tenant-domains"') !== false &&
    strpos($v2Manifest, '"demo-data-management"') !== false &&
    strpos($v2Manifest, '"module-access"') !== false &&
    strpos($v2DocsIndexBody, 'docs-version-badge') !== false &&
    strpos($v2DocsNewTopic, 'docs-toc') !== false &&
    strpos($v2DocsNewTopic, 'docs-article-layout') !== false &&
    strpos($v2DocsNewTopic, 'docs-callout') !== false &&
    strpos($v2DocsCss, '.docs-toc') !== false &&
    strpos($v2DocsCss, '.docs-callout-warning') !== false,
    'v2 Docs: 26 topics with deployment category, on-page TOC, version badge and callout styling render'
);

// Host policy: central resolution and HTTP enforcement.
$domainCfg = oxyfitDomainConfig();
$ctxEvil = oxyfitResolveHostContext(null, 'evil.example');
$ctxLocal = oxyfitResolveHostContext(null, 'localhost:8080');
$ctxPublic = oxyfitResolveHostContext(null, 'www.oxyfit.org');
$ctxBarePublic = oxyfitResolveHostContext(null, 'oxyfit.org');
$ctxLegacyPublic = oxyfitResolveHostContext(null, 'www.oxyfit.app');
$ctxDocsLegacy = oxyfitResolveHostContext(null, 'docs.oxyfit.app');
$ctxApex = oxyfitResolveHostContext(null, 'oxyfit.app');
$ctxBad = oxyfitResolveHostContext(null, 'bad host');
$rHostTenant = httpReq('POST', '/api/institutions', ['id' => 'inst_hostpolicy', 'name' => 'Host Policy Tenant', 'code' => 'HOSTPOL'], $rootToken);
$ctxDemo = oxyfitResolveHostContext(null, 'demo.oxyfit.app');
$ctxTenant = oxyfitResolveHostContext(null, 'hostpol.oxyfit.app');
$ctxOrg = oxyfitResolveHostContext(null, 'docs.oxyfit.org');
$classDemo = oxyfitDomainClassifyHost('demo.oxyfit.app');
assertTrue(
    $rHostTenant['code'] === 200 &&
    ($domainCfg['publicUrl'] ?? '') === 'https://www.oxyfit.org' &&
    ($domainCfg['docsUrl'] ?? '') === 'https://docs.oxyfit.org' &&
    ($domainCfg['saasUrl'] ?? '') === 'https://oxyfit.app' &&
    ($domainCfg['loginUrl'] ?? '') === 'https://oxyfit.app/' &&
    ($domainCfg['apiUrl'] ?? '') === 'https://oxyfit.app/api' &&
    ($domainCfg['demoUrl'] ?? '') === 'https://demo.oxyfit.app' &&
    ($domainCfg['mobileConfigUrl'] ?? '') === 'https://oxyfit.app/api/public/mobile-config' &&
    ($domainCfg['contactEmail'] ?? '') === 'oxyfit@oxyfit.org' &&
    oxyfitPublicUrl('/about') === 'https://www.oxyfit.org/about' &&
    oxyfitDocsUrl('/getting-started') === 'https://docs.oxyfit.org/getting-started' &&
    oxyfitTenantUrl('demo') === 'https://demo.oxyfit.app/' &&
    ($ctxEvil['kind'] ?? '') === 'unknown' && ($ctxLocal['kind'] ?? '') === 'app' && ($ctxLocal['institutionId'] ?? '') === 'inst_default' &&
    ($ctxPublic['kind'] ?? '') === 'public' && ($ctxBarePublic['kind'] ?? '') === 'public' && ($ctxBarePublic['redirect'] ?? '') === 'https://www.oxyfit.org' &&
    ($ctxLegacyPublic['kind'] ?? '') === 'public_legacy' && ($ctxLegacyPublic['redirect'] ?? '') === 'https://www.oxyfit.org' &&
    ($ctxDocsLegacy['kind'] ?? '') === 'docs_legacy' && ($ctxDocsLegacy['redirect'] ?? '') === 'https://docs.oxyfit.org' &&
    ($ctxApex['kind'] ?? '') === 'app' && ($ctxApex['redirect'] ?? 'not-empty') === '' &&
    empty($ctxBad['valid']) &&
    ($classDemo['kind'] ?? '') === 'tenant_candidate' && ($ctxDemo['redirect'] ?? 'not-empty') === '' &&
    ($ctxTenant['kind'] ?? '') === 'tenant' && ($ctxTenant['institutionId'] ?? '') === 'inst_hostpolicy' && ($ctxTenant['redirect'] ?? 'not-empty') === '' &&
    ($ctxOrg['kind'] ?? '') === 'docs',
    'Host policy: central domains resolve, legacy/bare hosts redirect, tenant subdomains never redirect and malformed hosts are rejected'
);

function httpReqHostV2($method, $path, $host, $body = null, $token = null, $extraHeaders = []) {
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $headers = array_merge(['Accept: application/json', 'Host: ' . $host], $extraHeaders);
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    $raw = (string)curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsz = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $bodyRaw = substr($raw, $hsz);
    return ['code' => $code, 'headers' => substr($raw, 0, $hsz), 'body' => $bodyRaw, 'json' => json_decode($bodyRaw, true)];
}
$httpsHeader = ['X-Forwarded-Proto: https'];
$v2EvilApi = httpReqHostV2('GET', '/api/version', 'evil.example');
$v2ApexApi = httpReqHostV2('GET', '/api/version', 'oxyfit.app');
$v2BarePublicApi = httpReqHostV2('GET', '/api/version', 'oxyfit.org');
$v2LegacyPublicApi = httpReqHostV2('GET', '/api/version', 'www.oxyfit.app');
$v2DocsOrgApi = httpReqHostV2('GET', '/api/version', 'docs.oxyfit.org', null, null, $httpsHeader);
$v2DocsLegacyApi = httpReqHostV2('GET', '/api/version', 'docs.oxyfit.app');
$v2OrgDocsPage = httpReqHostV2('GET', '/docs', 'docs.oxyfit.org', null, null, $httpsHeader);
$v2DocsLegacyPage = httpReqHostV2('GET', '/docs/getting-started', 'docs.oxyfit.app');
$v2PublicDocs = httpReqHostV2('GET', '/docs', 'www.oxyfit.org', null, null, $httpsHeader);
$v2LegacyPublicPage = httpReqHostV2('GET', '/public/contact', 'www.oxyfit.app');
$v2PublicContact = httpReqHostV2('GET', '/public/contact', 'www.oxyfit.org', null, null, $httpsHeader);
$v2TenantApi = httpReqHostV2('GET', '/api/version', 'hostpol.oxyfit.app');
$v2DemoApi = httpReqHostV2('GET', '/api/version', 'demo.oxyfit.app');
$v2TenantPublic = httpReqHostV2('GET', '/public/contact', 'hostpol.oxyfit.app', null, null, $httpsHeader);
$v2PublicSiteApi = httpReqHostV2('GET', '/api/version', 'www.oxyfit.org', null, null, $httpsHeader);
assertTrue(
    $v2EvilApi['code'] === 400 &&
    $v2ApexApi['code'] === 200 && ($v2ApexApi['json']['success'] ?? false) === true &&
    $v2BarePublicApi['code'] === 301 && stripos($v2BarePublicApi['headers'], 'https://www.oxyfit.org/api/version') !== false &&
    $v2LegacyPublicApi['code'] === 301 && stripos($v2LegacyPublicApi['headers'], 'https://www.oxyfit.org/api/version') !== false &&
    $v2DocsOrgApi['code'] === 421 &&
    $v2DocsLegacyApi['code'] === 301 && stripos($v2DocsLegacyApi['headers'], 'https://docs.oxyfit.org/api/version') !== false &&
    $v2OrgDocsPage['code'] === 200 && strpos($v2OrgDocsPage['body'], 'OxyFit Documentation') !== false && strpos($v2OrgDocsPage['body'], 'docs.oxyfit.org') !== false &&
    $v2DocsLegacyPage['code'] === 301 && stripos($v2DocsLegacyPage['headers'], 'https://docs.oxyfit.org/getting-started') !== false &&
    $v2PublicDocs['code'] === 301 && stripos($v2PublicDocs['headers'], 'https://docs.oxyfit.org/') !== false &&
    $v2LegacyPublicPage['code'] === 301 && stripos($v2LegacyPublicPage['headers'], 'https://www.oxyfit.org/') !== false &&
    $v2PublicContact['code'] === 200 && strpos($v2PublicContact['body'], 'rel="canonical" href="https://www.oxyfit.org/contact"') !== false &&
    $v2TenantApi['code'] === 200 && ($v2TenantApi['json']['success'] ?? false) === true && stripos($v2TenantApi['headers'], 'Location:') === false &&
    $v2DemoApi['code'] === 400 && stripos($v2DemoApi['headers'], 'Location:') === false &&
    $v2TenantPublic['code'] === 421 && stripos($v2TenantPublic['headers'], 'Location:') === false &&
    $v2PublicSiteApi['code'] === 301 && stripos($v2PublicSiteApi['headers'], 'https://www.oxyfit.org/api/version') !== false,
    'Host policy enforced: public/doc/tenant separation, legacy 301s, docs-host 421, tenants never redirect and apex stays SaaS'
);

// Demo data lifecycle via ROOT-only API.
$v2RootLogin = httpReq('POST', '/api/login', ['username' => 'root', 'password' => $testRootPass]);
$v2RootToken = $v2RootLogin['json']['token'] ?? $rootToken;
$v2AdminLogin = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => 'Tenant!Rotated#2026x']);
$v2AdminToken = $v2AdminLogin['json']['token'] ?? $adminToken;
$v2DemoAnon = httpReq('GET', '/api/admin/demo-data');
$v2DemoAdmin = httpReq('GET', '/api/admin/demo-data', null, $v2AdminToken);
$v2DemoRootStatus = httpReq('GET', '/api/admin/demo-data', null, $v2RootToken);
$v2Pdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$v2GenuineBefore = (int)$v2Pdo->query("SELECT COUNT(*) FROM students WHERE COALESCE(isDemo,0) = 0")->fetchColumn();
$v2DemoImport = httpReq('POST', '/api/admin/demo-data/import', [], $v2RootToken);
$v2DemoAfterImport = httpReq('GET', '/api/admin/demo-data', null, $v2RootToken);
$v2Counts = $v2DemoAfterImport['json']['counts'] ?? [];
$v2AllFive = count($v2Counts) === 12;
foreach ($v2Counts as $tbl => $cnt) { if ((int)$cnt !== 5) $v2AllFive = false; }
$v2DemoSettingsOff = httpReq('POST', '/api/admin/demo-data/settings', ['autoRestoreEnabled' => false], $v2RootToken);
$v2DemoSettingsOn = httpReq('POST', '/api/admin/demo-data/settings', ['autoRestoreEnabled' => true], $v2RootToken);
$v2DemoCronSkipped = httpReq('POST', '/api/cron/demo-restore', [], $v2RootToken);
$v2DemoDelete = httpReq('POST', '/api/admin/demo-data/delete', [], $v2RootToken);
$v2DemoAfterDelete = httpReq('GET', '/api/admin/demo-data', null, $v2RootToken);
$v2GenuineAfter = (int)$v2Pdo->query("SELECT COUNT(*) FROM students WHERE COALESCE(isDemo,0) = 0")->fetchColumn();
$v2DemoLeft = array_sum(array_map('intval', $v2DemoAfterDelete['json']['counts'] ?? ['x' => 1]));
assertTrue(
    $v2DemoAnon['code'] === 401 &&
    $v2DemoAdmin['code'] === 403 &&
    $v2DemoRootStatus['code'] === 200 && ($v2DemoRootStatus['json']['success'] ?? false) === true &&
    $v2DemoImport['code'] === 200 && (int)($v2DemoImport['json']['total'] ?? 0) === 60 &&
    $v2AllFive &&
    ($v2DemoSettingsOff['json']['autoRestoreEnabled'] ?? true) === false &&
    ($v2DemoSettingsOn['json']['autoRestoreEnabled'] ?? false) === true &&
    $v2DemoCronSkipped['code'] === 200 && empty($v2DemoCronSkipped['json']['result']['ran']) &&
    $v2DemoDelete['code'] === 200 && (int)($v2DemoDelete['json']['total'] ?? 0) === 60 &&
    $v2DemoLeft === 0 &&
    $v2GenuineBefore === $v2GenuineAfter,
    'Demo data: ROOT-only API, 5 records across all 12 categories, enable/disable, idempotent cron skip, transactional delete preserving genuine records'
);

// Logout classification: normal logout vs inactivity/forced reasons.
$v2AdminCurrentPass = 'Tenant!Rotated#2026x';
$v2LogoutToken = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $v2AdminCurrentPass])['json']['token'] ?? '';
$v2LogoutNormal = $v2LogoutToken ? httpReq('POST', '/api/logout', ['reason' => 'logout'], $v2LogoutToken) : ['code' => 0, 'json' => []];
$v2LogoutToken2 = httpReq('POST', '/api/login', ['username' => 'admin', 'password' => $v2AdminCurrentPass])['json']['token'] ?? '';
$v2LogoutInactivity = $v2LogoutToken2 ? httpReq('POST', '/api/logout', ['reason' => 'inactivity'], $v2LogoutToken2) : ['code' => 0, 'json' => []];
$v2AppSrc = (string)file_get_contents($rootDir . '/app.js');
assertTrue(
    $v2LogoutNormal['code'] === 200 && ($v2LogoutNormal['json']['reason'] ?? '') === 'logout' &&
    $v2LogoutInactivity['code'] === 200 && ($v2LogoutInactivity['json']['reason'] ?? '') === 'inactivity' &&
    strpos($v2AppSrc, 'applyAuthNoticeToLoginShell') !== false &&
    strpos($v2AppSrc, "const noticeReasons = ['inactivity', 'expired', 'invalid', 'forced_signout']") !== false &&
    strpos($v2AppSrc, "body: JSON.stringify({ reason })") !== false,
    'Logout classification: reason is preserved for logout/inactivity/forced_signout and client redirect handling distinguishes them'
);

// Setup wizard: 10 steps, optional demo import, module selection, draft persistence, submit lock.
$v2SetupSrc = (string)file_get_contents($rootDir . '/setup.php');
$v2SetupPage = $probeUrl('GET', '/setup');
$v2SetupStepLabels = ['Welcome', 'Environment Check', 'Database Configuration', 'Application Configuration', 'Organisation / Tenant Setup', 'ROOT / Administrator Account', 'Module Selection', 'Optional Demo Data Import', 'Review & Apply', 'Installation Complete'];
$v2AllSteps = true;
foreach ($v2SetupStepLabels as $lbl) { if (strpos($v2SetupSrc, $lbl) === false) $v2AllSteps = false; }
assertTrue(
    in_array($v2SetupPage['code'], [200, 302], true) &&
    $v2AllSteps &&
    strpos($v2SetupSrc, 'name="enabled_modules[]"') !== false &&
    strpos($v2SetupSrc, 'name="demo_import"') !== false &&
    strpos($v2SetupSrc, 'SETUP_DRAFT_KEY') !== false &&
    strpos($v2SetupSrc, 'sessionStorage') !== false &&
    strpos($v2SetupSrc, 'isSubmitting') !== false &&
    strpos($v2SetupSrc, 'pageshow') !== false &&
    strpos($v2SetupSrc, "root_pass") !== false &&
    strpos($v2SetupSrc, 'minlength') === false,
    'Setup wizard: all 10 steps present, optional demo/module selection, draft persistence without passwords and duplicate-submit lock'
);

// Shared save component + global card/section layout CSS + module gating + branding centralisation.
$v2StylesSrc = (string)file_get_contents($rootDir . '/styles.css');
$v2IdxSrc = (string)file_get_contents($rootDir . '/index.php');
$v2FunctionsSrc = (string)file_get_contents($rootDir . '/includes/functions.php');
$v2DemoSrc = (string)file_get_contents($rootDir . '/includes/demo_data.php');
assertTrue(
    strpos($v2AppSrc, 'oxyStandardSaveDone') !== false &&
    strpos($v2AppSrc, 'oxyStandardSaveFail') !== false &&
    strpos($v2AppSrc, 'dataset.requiredPerm') !== false &&
    strpos($v2AppSrc, 'dataset.requiredRoot') !== false &&
    strpos($v2IdxSrc, 'data-required-perm') !== false &&
    strpos($v2AppSrc, "btn.classList.add(stateClass)") !== false &&
    strpos($v2StylesSrc, '.oxy-card-grid') !== false &&
    strpos($v2StylesSrc, '.oxy-section-stack') !== false &&
    strpos($v2StylesSrc, '.oxy-savebar') !== false &&
    strpos($v2StylesSrc, '.oxy-btn-primary') !== false &&
    strpos($v2IdxSrc, 'data-oxy-save="1"') !== false &&
    strpos($v2IdxSrc, 'oxy-section-stack') !== false &&
    strpos($v2FunctionsSrc, 'function oxyfitGetModuleGateStatus') !== false &&
    strpos($v2FunctionsSrc, 'function oxyfitRequireModuleEnabled') !== false &&
    strpos($v2DemoSrc, "isDemo = 1 AND demoBatchId = ?") !== false &&
    strpos($v2DemoSrc, 'oxyfitDemoAcquireLock') !== false &&
    strpos($v2DemoSrc, 'oxyfitDemoSetAutoRestore') !== false &&
    strpos($v2FunctionsSrc, 'oxyfitDomainConfig') !== false &&
    strpos((string)file_get_contents($rootDir . '/public/docs/index.php'), '_domains.php') !== false &&
    strpos((string)file_get_contents($rootDir . '/public/docs/index.php'), 'docs.oxyfit.org') !== false,
    'v2 platform: shared save states, global card/section styles, module gates, marker-scoped demo data and central domain/docs config are wired'
);


// Domain separation: central mobile config, public demo/contact, public bug tracker, SEO and process hardening.
$domSuffix = bin2hex(random_bytes(4));
$domPdo = new PDO('sqlite:' . $testDbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$domFetchCaptcha = function () {
    $c = httpReq('GET', '/api/public/captcha')['json'] ?? [];
    return [
        'captchaToken' => (string)($c['captchaToken'] ?? ($c['token'] ?? '')),
        'captchaAnswer' => (int)($c['num1'] ?? 0) + (int)($c['num2'] ?? 0),
    ];
};

// Central mobile app configuration comes from the SaaS API (never the public website, never a hardcoded tenant).
$rMobileCfg = httpReq('GET', '/api/public/mobile-config');
$mCfg = $rMobileCfg['json']['config'] ?? [];
assertTrue(
    $rMobileCfg['code'] === 200 && ($rMobileCfg['json']['success'] ?? false) === true &&
    ($mCfg['apiBaseUrl'] ?? '') === 'https://oxyfit.app/api' &&
    ($mCfg['saasBaseUrl'] ?? '') === 'https://oxyfit.app' &&
    ($mCfg['tenantPattern'] ?? '') === 'https://{tenant}.oxyfit.app' &&
    ($mCfg['loginUrl'] ?? '') === 'https://oxyfit.app/' &&
    ($mCfg['demoUrl'] ?? '') === 'https://demo.oxyfit.app' &&
    ($mCfg['publicSiteUrl'] ?? '') === 'https://www.oxyfit.org' &&
    ($mCfg['docsUrl'] ?? '') === 'https://docs.oxyfit.org' &&
    ($mCfg['contactEmail'] ?? '') === 'oxyfit@oxyfit.org' &&
    stripos($rMobileCfg['raw'], 'cust1') === false &&
    stripos($rMobileCfg['raw'], 'inst_beta') === false,
    'Mobile config: SaaS API exposes central api/tenant/demo/public/docs URLs without a hardcoded customer tenant'
);

// Environment overrides feed the single-source domain config everywhere.
$domPhpBin = (defined('PHP_BINARY') && PHP_BINARY) ? PHP_BINARY : 'php';
$domOverrideCmd = 'OXYFIT_PUBLIC_SITE_URL=https://public.example.test OXYFIT_DOCS_URL=https://docs.example.test '
    . 'OXYFIT_SAAS_URL=https://app.example.test OXYFIT_PLATFORM_BASE_DOMAIN=example.test '
    . 'OXYFIT_APEX_REDIRECT_TO_PUBLIC=1 OXYFIT_PUBLIC_EMAIL=hello@example.test '
    . 'OXYFIT_PUBLIC_PHONE="+1 555 010 0100" '
    . escapeshellarg($domPhpBin) . ' -r '
    . escapeshellarg('require ' . var_export($rootDir . '/public/_domains.php', true) . '; echo json_encode(oxyfitDomainConfig());');
$domOverrideCfg = json_decode((string)shell_exec($domOverrideCmd), true) ?: [];
assertTrue(
    ($domOverrideCfg['publicUrl'] ?? '') === 'https://public.example.test' &&
    ($domOverrideCfg['docsUrl'] ?? '') === 'https://docs.example.test' &&
    ($domOverrideCfg['saasUrl'] ?? '') === 'https://app.example.test' &&
    ($domOverrideCfg['apiUrl'] ?? '') === 'https://app.example.test/api' &&
    ($domOverrideCfg['demoUrl'] ?? '') === 'https://demo.example.test' &&
    ($domOverrideCfg['tenantPattern'] ?? '') === 'https://{tenant}.example.test' &&
    ($domOverrideCfg['mobileConfigUrl'] ?? '') === 'https://app.example.test/api/public/mobile-config' &&
    ($domOverrideCfg['loginUrl'] ?? '') === 'https://app.example.test/' &&
    ($domOverrideCfg['contactEmail'] ?? '') === 'hello@example.test' &&
    ($domOverrideCfg['apexRedirectToPublic'] ?? false) === true,
    'Central domain config: all URL/email/apex values flow from env overrides in public/_domains.php'
);

// Legacy stored branding/links normalise at render time without rewriting the database.
$domLegacyNorm = oxyfitNormalizeLegacyBrandingValues([
    'appTitle' => 'OxyFit Manager',
    'appSubtitle' => 'Where Champions Are Made',
    'contactEmail' => 'info@oxyfit.app',
    'contactPhone' => '7040925257',
    'receiptFooter' => 'Call +91 70409 25257 for help',
    'footerLink' => 'https://www.oxyfit.app/',
    'supportUrl' => 'https://oxyfit.app/support',
    'privacyUrl' => 'https://www.oxyfit.app/docs/privacy',
    'termsUrl' => 'https://www.oxyfit.org/terms',
]);
assertTrue(
    ($domLegacyNorm['appTitle'] ?? '') === 'OxyFit' &&
    ($domLegacyNorm['appSubtitle'] ?? '') === '' &&
    ($domLegacyNorm['contactEmail'] ?? '') === 'oxyfit@oxyfit.org' &&
    ($domLegacyNorm['contactPhone'] ?? '') === '+91 80070 60308' &&
    strpos((string)($domLegacyNorm['receiptFooter'] ?? ''), '+91 80070 60308') !== false &&
    ($domLegacyNorm['footerLink'] ?? '') === 'https://www.oxyfit.org' &&
    ($domLegacyNorm['supportUrl'] ?? '') === 'https://www.oxyfit.org/support' &&
    ($domLegacyNorm['privacyUrl'] ?? '') === 'https://docs.oxyfit.org/privacy' &&
    ($domLegacyNorm['termsUrl'] ?? '') === 'https://www.oxyfit.org/terms',
    'Legacy branding/links: old oxyfit.app emails, phone and stored links normalise to oxyfit.org/docs.oxyfit.org'
);

// Public Book a Demo: server-side validation and CRM storage with authorised access.
$domDemoEmail = 'demo.' . $domSuffix . '@example.org';
$domDemoBad = httpReq('POST', '/api/public/contact', array_merge([
    'type' => 'demo',
    'name' => 'Demo Tester',
    'email' => $domDemoEmail,
    'message' => 'We would like to book a demo for our gym.',
], $domFetchCaptcha()));
$domDemoGood = httpReq('POST', '/api/public/contact', array_merge([
    'type' => 'demo',
    'name' => 'Demo Tester',
    'email' => $domDemoEmail,
    'phone' => '9876543210',
    'business' => 'Sharma Fitness Studio',
    'businessType' => 'Gym & Fitness Centre',
    'approximateUsers' => '26–50',
    'preferredDate' => date('Y-m-d', strtotime('+2 days')),
    'preferredTime' => 'Morning (10 AM – 12 PM)',
    'preferredDetails' => 'Show attendance and online payments',
    'message' => 'We run two gym branches and want to replace spreadsheets.',
], $domFetchCaptcha()));
$domDemoStmt = $domPdo->prepare("SELECT * FROM enquiries WHERE email = ? ORDER BY createdAt DESC LIMIT 1");
$domDemoStmt->execute([$domDemoEmail]);
$domDemoRow = $domDemoStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$domDemoStmt->closeCursor();
$domDemoCustom = json_decode((string)($domDemoRow['customJson'] ?? ''), true) ?: [];
$domDemoRef = (string)($domDemoGood['json']['reference'] ?? '');
$rDemoRootList = httpReq('GET', '/api/enquiries?q=' . rawurlencode($domDemoEmail), null, $rootToken);
$demoRootIds = array_column($rDemoRootList['json']['enquiries'] ?? [], 'id');
assertTrue(
    $domDemoBad['code'] === 400 && stripos((string)($domDemoBad['json']['error'] ?? ''), 'business') !== false &&
    $domDemoGood['code'] === 200 && ($domDemoGood['json']['success'] ?? false) === true &&
    $domDemoRef !== '' && ($domDemoRow['id'] ?? '') !== '' &&
    ($domDemoRow['source'] ?? '') === 'website' &&
    ($domDemoRow['institutionId'] ?? '') === 'inst_default' &&
    ($domDemoRow['phone'] ?? '') === '+9876543210' &&
    strpos((string)($domDemoRow['notes'] ?? ''), 'Sharma Fitness Studio') !== false &&
    strpos((string)($domDemoRow['notes'] ?? ''), 'Gym & Fitness Centre') !== false &&
    strpos((string)($domDemoRow['notes'] ?? ''), '26–50') !== false &&
    strpos((string)($domDemoRow['notes'] ?? ''), 'Show attendance and online payments') !== false &&
    ($domDemoCustom['businessName'] ?? '') === 'Sharma Fitness Studio' &&
    ($domDemoCustom['businessCategory'] ?? '') === 'Gym & Fitness Centre' &&
    ($domDemoCustom['approximateUsers'] ?? '') === '26–50' &&
    ($domDemoCustom['preferredTime'] ?? '') === 'Morning (10 AM – 12 PM)' &&
    $rDemoRootList['code'] === 200 && in_array($domDemoRow['id'] ?? '', $demoRootIds, true),
    'Book a Demo: invalid submissions rejected, valid demo stored with all fields in CRM enquiries for Root and readable by authorised Root CRM access'
);

// Public Bug Tracker: separate private store, validation, ROOT-only management, no internal leak.
$domBugSubject = 'Public website bug ' . $domSuffix;
$domBugBadCap = httpReq('POST', '/api/public/bug-report', [
    'subject' => $domBugSubject,
    'description' => 'The contact form does not submit on mobile Chrome.',
    'captchaToken' => 'invalid',
    'captchaAnswer' => '0',
]);
$domBugShort = httpReq('POST', '/api/public/bug-report', array_merge([
    'subject' => 'Hi',
    'description' => 'short',
], $domFetchCaptcha()));
$domBugGood = httpReq('POST', '/api/public/bug-report', array_merge([
    'name' => 'Public Reporter',
    'email' => 'reporter.' . $domSuffix . '@example.org',
    'subject' => $domBugSubject,
    'description' => 'The contact form shows an error after submitting on mobile Chrome.',
    'bugType' => 'Website',
    'pageUrl' => 'https://www.oxyfit.org/contact',
    'environment' => 'Chrome 120 / Android',
], $domFetchCaptcha()));
$domBugRef = (string)($domBugGood['json']['reference'] ?? '');
$domPublicBugStmt = $domPdo->prepare("SELECT * FROM public_bug_reports WHERE subject = ? LIMIT 1");
$domPublicBugStmt->execute([$domBugSubject]);
$domPublicBugRow = $domPublicBugStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$domPublicBugStmt->closeCursor();
$domInternalBugStmt = $domPdo->prepare("SELECT COUNT(*) FROM bug_reports WHERE subject = ?");
$domInternalBugStmt->execute([$domBugSubject]);
$domInternalCount = (int)$domInternalBugStmt->fetchColumn();
$domPublicBugId = (string)($domPublicBugRow['id'] ?? '');
assertTrue(
    $domBugBadCap['code'] === 400 && stripos((string)($domBugBadCap['json']['error'] ?? ''), 'Security verification') !== false &&
    $domBugShort['code'] === 400 &&
    $domBugGood['code'] === 200 && ($domBugGood['json']['success'] ?? false) === true &&
    strpos($domBugRef, 'PBG-') === 0 &&
    $domPublicBugId !== '' && ($domPublicBugRow['status'] ?? '') === 'open' &&
    ($domPublicBugRow['reporterEmail'] ?? '') === 'reporter.' . $domSuffix . '@example.org' &&
    ($domPublicBugRow['bugType'] ?? '') === 'Website' &&
    ($domPublicBugRow['pageUrl'] ?? '') === 'https://www.oxyfit.org/contact' &&
    $domInternalCount === 0 &&
    $domPdo->query("SELECT COUNT(*) FROM bug_reports WHERE subject = 'Hi'")->fetchColumn() == 0,
    'Public Bug Tracker: captcha/validation enforced, report stored in private public_bug_reports only, never in internal bug_reports'
);

$rPubBugAnon = httpReq('GET', '/api/public-bug-reports');
$rPubBugAdmin = httpReq('GET', '/api/public-bug-reports', null, $adminToken);
$rPubBugViewer = httpReq('GET', '/api/public-bug-reports', null, $bugViewerToken);
$rPubBugRoot = httpReq('GET', '/api/public-bug-reports', null, $rootToken);
$pubBugRootIds = array_column($rPubBugRoot['json']['reports'] ?? [], 'id');
$rPubBugInvalid = httpReq('PUT', '/api/public-bug-reports', ['id' => $domPublicBugId, 'status' => 'wontfix'], $rootToken);
$rPubBugMissing = httpReq('PUT', '/api/public-bug-reports', ['id' => 'pbug_missing', 'status' => 'closed'], $rootToken);
$rPubBugResolve = httpReq('PUT', '/api/public-bug-reports', ['id' => $domPublicBugId, 'status' => 'resolved', 'adminNotes' => 'Fixed on public site.'], $rootToken);
$rPubBugResolvedRow = $rPubBugResolve['json']['report'] ?? [];
$rInternalRootList = httpReq('GET', '/api/bug-reports', null, $rootToken);
$internalRootSubjects = array_column($rInternalRootList['json']['reports'] ?? [], 'subject');
$rPublicBugListGet = httpReq('GET', '/api/public/bug-report');
assertTrue(
    $rPubBugAnon['code'] === 401 &&
    $rPubBugAdmin['code'] === 403 && $rPubBugViewer['code'] === 403 &&
    $rPubBugRoot['code'] === 200 && ($rPubBugRoot['json']['scope'] ?? '') === 'public_website' &&
    in_array($domPublicBugId, $pubBugRootIds, true) &&
    ($rPubBugRoot['json']['stats']['total'] ?? 0) >= 1 &&
    $rPubBugInvalid['code'] === 400 && $rPubBugMissing['code'] === 404 &&
    $rPubBugResolve['code'] === 200 && ($rPubBugResolvedRow['status'] ?? '') === 'resolved' &&
    !empty($rPubBugResolvedRow['resolvedBy']) && !empty($rPubBugResolvedRow['resolvedAt']) &&
    ($rPubBugResolvedRow['adminNotes'] ?? '') === 'Fixed on public site.' &&
    $rInternalRootList['code'] === 200 && !in_array($domBugSubject, $internalRootSubjects, true) &&
    $rPublicBugListGet['code'] !== 200 &&
    stripos($rPublicBugListGet['raw'], 'reporter.' . $domSuffix) === false,
    'Public bug reports: ROOT-only listing/updating, other roles denied, internal bug store unpolluted and public GET cannot expose reports'
);

// Public website SEO metadata, canonical URLs, new pages and docs canonical host.
$domSeoPages = [
    '/public/' => 'https://www.oxyfit.org/',
    '/public/product' => 'https://www.oxyfit.org/product',
    '/public/about' => 'https://www.oxyfit.org/about',
    '/public/company' => 'https://www.oxyfit.org/company',
    '/public/cookie' => 'https://www.oxyfit.org/cookie',
    '/public/bugs' => 'https://www.oxyfit.org/bugs',
    '/public/demo' => 'https://www.oxyfit.org/demo',
    '/public/contact' => 'https://www.oxyfit.org/contact',
    '/public/features' => 'https://www.oxyfit.org/features',
    '/public/solutions' => 'https://www.oxyfit.org/solutions',
    '/public/faq' => 'https://www.oxyfit.org/faq',
    '/public/support' => 'https://www.oxyfit.org/support',
    '/public/privacy' => 'https://www.oxyfit.org/privacy',
    '/public/terms' => 'https://www.oxyfit.org/terms',
];
$domSeoOk = true;
foreach ($domSeoPages as $seoPath => $canonical) {
    $seoRes = $probeUrl('GET', $seoPath);
    $seoBody = $seoRes['body'] ?? '';
    if ($seoRes['code'] !== 200
        || strpos($seoBody, 'rel="canonical" href="' . $canonical . '"') === false
        || strpos($seoBody, 'property="og:title"') === false
        || strpos($seoBody, 'property="og:description"') === false
        || strpos($seoBody, 'property="og:url" content="' . $canonical . '"') === false
        || strpos($seoBody, 'name="twitter:card"') === false
        || strpos($seoBody, 'name="viewport"') === false
        || stripos($seoBody, '"offers"') !== false
        || stripos($seoBody, 'priceRange') !== false) {
        $domSeoOk = false;
        echo "   SEO metadata mismatch: {$seoPath}\n";
    }
}
assertTrue(
    $domSeoOk &&
    strpos((string)($docsIndex['body'] ?? ''), 'rel="canonical" href="https://docs.oxyfit.org"') !== false &&
    strpos((string)($docsIndex['body'] ?? ''), 'property="og:title"') !== false,
    'Public SEO: every public page has canonical/OG/Twitter metadata with no pricing schema, and docs canonicalise to docs.oxyfit.org'
);

// Server routing/process hardening for the separated ecosystem.
$domRootHt = (string)file_get_contents($rootDir . '/.htaccess');
$domPubHt = (string)file_get_contents($rootDir . '/public/.htaccess');
$domDocsHt = (string)file_get_contents($rootDir . '/public/docs/.htaccess');
$domPkgSrc = (string)file_get_contents($rootDir . '/scripts/package-release.sh');
assertTrue(
    strpos($domPubHt, '^(www\\.oxyfit\\.app|oxyfit\\.org)') !== false &&
    strpos($domRootHt, 'public/_[^/]*\\.php$') !== false &&
    strpos($domRootHt, 'docs\\.oxyfit\\.app') !== false &&
    strpos($domDocsHt, 'https://docs.oxyfit.org%{REQUEST_URI}') !== false &&
    strpos($domDocsHt, 'X-Forwarded-Proto') !== false &&
    strpos($domPubHt, '_domains') !== false &&
    strpos($domPkgSrc, 'config/_domains.php') !== false &&
    strpos($domPkgSrc, '$TMP/docs/_domains.php') !== false,
    'Deployment hardening: htaccess canonical/HTTPS/private-file rules and core/public/docs packaging carry the central domain config'
);

echo "\n=== Test Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);

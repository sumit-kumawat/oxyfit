<?php
// OxyFit Manager - Comprehensive Automated Integration & Security Test Suite
// Tests Authentication, RBAC, Multi-Branch Isolation, Financial Ledger, Attendance, Applications, Exports & Health.

error_reporting(E_ALL);
ini_set('display_errors', '1');

$testDbFile = '/tmp/oxyfit_test_' . uniqid() . '.sqlite';
$testRootPass = 'RootTest#' . bin2hex(random_bytes(4));
$testAdminPass = 'AdminTest#' . bin2hex(random_bytes(4));
putenv("DB_DRIVER=sqlite");
putenv("SQLITE_FILE={$testDbFile}");
putenv("OXYFIT_ROOT_PASSWORD={$testRootPass}");
putenv("OXYFIT_ADMIN_PASSWORD={$testAdminPass}");

$port = random_int(18000, 29000);
$baseUrl = "http://127.0.0.1:{$port}";
$rootDir = realpath(__DIR__ . '/..');

// Start PHP built-in server in background
$cmd = sprintf(
    'DB_DRIVER=sqlite SQLITE_FILE=%s JSON_DB_FILE=/tmp/oxyfit_no_json.json OXYFIT_ROOT_PASSWORD=%s OXYFIT_ADMIN_PASSWORD=%s php -S 127.0.0.1:%d -t %s %s > /tmp/oxyfit_test_server.log 2>&1 & echo $!',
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

echo "=== Running OxyFit Manager Automated Test Suite ===\n";

// 1. Public Routes & HTML Portals
$r = httpReq('GET', '/api/version');
assertTrue($r['code'] === 200 && !empty($r['json']['buildId']) && ($r['json']['version'] ?? '') === '1.4.6', 'Public /api/version returns buildId and central version 1.4.6');

$r = httpReq('GET', '/api/public/form-config');
assertTrue($r['code'] === 200 && !empty($r['json']['branches']), 'Public /api/public/form-config returns active branches');

$rAdmHtml = httpReq('GET', '/admission');
assertTrue($rAdmHtml['code'] === 200 && (strpos($rAdmHtml['raw'], 'Join OxyFit') !== false || strpos($rAdmHtml['raw'], 'Join <span data-pb-name>') !== false), 'Public /admission page renders cleanly');

$rExamHtml = httpReq('GET', '/belt-exam');
assertTrue(($r['json']['beltExamEnabled'] ?? true) === false && $rExamHtml['code'] === 403, 'Belt Exam Portal starts hidden & blocked (403) until enabled by Admin/Manager');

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

$rTenantBrand = httpReq('POST', '/api/tenant/branding', ['appSubtitle' => 'Beta Academy Portal', 'whatsappSignature' => 'Beta Team'], $betaToken);
assertTrue($rTenantBrand['code'] === 403, 'Tenant Admin blocked (403) from Branding & Application Configuration (Root-only)');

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
assertTrue($rWaInfo['code'] === 200 && count($rWaInfo['json']['providers'] ?? []) >= 3, 'WhatsApp providers comparison separates free QR vs official/paid providers');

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
$rRootWaQrAllowed = httpReq('POST', '/api/whatsapp/qr', ['provider' => 'whatsapp_web_experimental'], $rootToken);
$rRootWaQrBadUrl = httpReq('POST', '/api/whatsapp/qr', ['provider' => 'whatsapp_web_experimental', 'apiBaseUrl' => 'http://10.0.0.5:3001'], $rootToken);
$rRootWaBadUrlCfg = httpReq('POST', '/api/whatsapp/config', ['provider' => 'whatsapp_web_experimental', 'apiBaseUrl' => 'http://192.168.1.10:3001'], $rootToken);
assertTrue(
    $rRootWaInfo['code'] === 200 &&
    in_array('whatsapp_web_experimental', array_column($rRootWaInfo['json']['providers'] ?? [], 'id'), true) &&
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
    $rSchedList['code'] === 200 && count($rSchedList['json']['schedules'] ?? []) >= 7 &&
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
    ($rRelPub['json']['version'] ?? '') === '1.4.7' &&
    ($rVerFeedAfter['json']['version'] ?? '') === '1.4.7' &&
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
$rReqResetUnknown = httpReq('POST', '/api/auth/request-reset', ['identifier' => 'nobody_here_xyz']);
$rReqResetKnown = httpReq('POST', '/api/auth/request-reset', ['identifier' => 'reset_target']);
assertTrue(
    $rReqResetUnknown['code'] === 200 &&
    $rReqResetKnown['code'] === 200 &&
    ($rReqResetUnknown['json']['message'] ?? '') === ($rReqResetKnown['json']['message'] ?? '') &&
    strpos((string)($rReqResetUnknown['json']['message'] ?? ''), 'If an account with that information exists') === 0,
    'Self-service /auth/request-reset returns the same generic message for unknown and known identifiers'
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
    $feeUnitFallback['key'] === 'due' && $feeUnitFallback['expected'] == 2500 && $feeUnitFallback['dueAmount'] == 2500,
    'Fee status helper derives upcoming/paid/due/advance from admission date and payments'
);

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
assertTrue(
    $rGoogleSignupExisting['code'] === 200 &&
    ($rGoogleSignupExisting['json']['autoSignedUp'] ?? true) === false &&
    ($rGoogleSignupExisting['json']['user']['email'] ?? '') === $existingGoogleEmail &&
    ($rGoogleSignupExisting['json']['user']['role'] ?? '') === $existingGoogleRole && $existingGoogleRole !== '' &&
    $dupUserCount === 1,
    'Google sign-up confirmation for an already-linked email signs into the existing account without creating a duplicate'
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

echo "\n=== Test Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);

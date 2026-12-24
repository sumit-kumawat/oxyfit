<?php
/**
 * Security policy unit tests (no HTTP server required).
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/includes/security_policy.php';

$passed = 0;
$failed = 0;
function assertTrue($cond, $name) {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "PASS  {$name}\n";
    } else {
        $failed++;
        echo "FAIL  {$name}\n";
    }
}

$policy = oxyfitDefaultPasswordPolicy();
assertTrue($policy['minLength'] === 6 && $policy['rootMinLength'] >= 12, 'Default policy floors');

$ok = validatePasswordAgainstPolicy('Pass@1234', ['forRoot' => false]);
assertTrue(!empty($ok['valid']), 'Strong user password accepted');

$weak = validatePasswordAgainstPolicy('short', ['forRoot' => false]);
assertTrue(empty($weak['valid']), 'Short password rejected');

$noUpper = validatePasswordAgainstPolicy('pass@1234', ['forRoot' => false]);
if (!empty(getPasswordPolicy()['requireUpper'])) {
    assertTrue(empty($noUpper['valid']), 'Missing uppercase rejected');
} else {
    assertTrue(!empty($noUpper['valid']), 'Missing uppercase allowed when the saved policy disables it');
}
assertTrue(!empty(oxyfitDefaultPasswordPolicy()['requireUpper']), 'Default policy requires an uppercase letter');

$rootWeak = validatePasswordAgainstPolicy('Pass@1234', ['forRoot' => true]);
assertTrue(empty($rootWeak['valid']), 'ROOT rejects under-length password');

$rootOk = validatePasswordAgainstPolicy('RootSecure#2026', ['forRoot' => true]);
assertTrue(!empty($rootOk['valid']), 'ROOT accepts strong password');

$containsUser = validatePasswordAgainstPolicy('AdminUser@99', ['forRoot' => false, 'username' => 'adminuser']);
assertTrue(empty($containsUser['valid']), 'Password containing username rejected');

$shortEmailOk = validatePasswordAgainstPolicy('North@123', ['forRoot' => false, 'username' => 'north_mgr', 'email' => 'north@oxyfit.test']);
assertTrue(!empty($shortEmailOk['valid']), 'Short email local-part does not false-positive');

$secret = oxyfitGenerateMfaSecret();
assertTrue(strlen($secret) >= 16, 'MFA secret generated');
$code = oxyfitTotpCode($secret);
assertTrue(preg_match('/^\d{6}$/', $code) === 1, 'TOTP code is 6 digits');
assertTrue(oxyfitVerifyTotp($secret, $code), 'TOTP verifies current window');
assertTrue($code === '000000' || !oxyfitVerifyTotp($secret, '000000'), 'TOTP rejects wrong numeric code');
assertTrue(!oxyfitVerifyTotp($secret, 'abcdef'), 'TOTP rejects non-numeric');

$hash = oxyfitHashPassword('TempPass@123');
assertTrue(oxyfitIsPasswordHash($hash) && oxyfitVerifyStoredPassword('TempPass@123', $hash), 'Bcrypt hash + verify');
assertTrue(!oxyfitVerifyStoredPassword('wrong', $hash), 'Wrong password fails verify');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);

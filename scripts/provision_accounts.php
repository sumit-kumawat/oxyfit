<?php
// OxyFit - Secure CLI Account Provisioning Tool
// Usage:
//   OXYFIT_ROOT_PASSWORD='YourStrongRootPassword' OXYFIT_ADMIN_PASSWORD='YourStrongAdminPassword' php scripts/provision_accounts.php --force

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/provisioning.php';

$db = getDB();
if (!$db) {
    fwrite(STDERR, "Database connection unavailable.\n");
    exit(1);
}

$force = in_array('--force', $argv ?? [], true);
$requireChange = in_array('--require-change', $argv ?? [], true);

$rootPass = getEnvCredential('OXYFIT_ROOT_PASSWORD');
$adminPass = getEnvCredential('OXYFIT_ADMIN_PASSWORD');

if ($force && (!$rootPass && !$adminPass)) {
    fwrite(STDERR, "Set OXYFIT_ROOT_PASSWORD and/or OXYFIT_ADMIN_PASSWORD environment variables when passing --force.\n");
    exit(1);
}

ensureReservedAccounts($db, [
    'rootPassword' => $rootPass,
    'adminPassword' => $adminPass,
    'forceReset' => $force,
    'requireChange' => $requireChange
]);

echo "Reserved core accounts ('root' and 'admin') verified and provisioned cleanly.\n";

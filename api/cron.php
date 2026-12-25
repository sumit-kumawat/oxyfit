<?php
// OxyFit - Background Queue Worker & cPanel CLI Cron Job Executor

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/queue.php';
require_once __DIR__ . '/../includes/services/workflows.php';
require_once __DIR__ . '/../includes/demo_data.php';

$isAuthorizedCron = (php_sapi_name() === 'cli');
if (!$isAuthorizedCron) {
    // Secrets are accepted only via the X-Cron-Secret header (never query string, which leaks in logs/referrers).
    $providedSecret = trim((string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ''));
    $envSecret = trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
    $dbSecret = '';
    if ($dbChk = getDB()) {
        try { $dbSecret = oxyfitGetCronSecret($dbChk); } catch (Throwable $e) {}
    }
    $expectedSecret = $envSecret !== '' ? $envSecret : $dbSecret;
    if ($expectedSecret !== '' && $providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
        $isAuthorizedCron = true;
    } else {
        $cronUser = getCurrentUser();
        if ($cronUser && isRootUser($cronUser)) {
            $isAuthorizedCron = true;
        }
    }
}

if (!$isAuthorizedCron) {
    http_response_code(403);
    die("403 Forbidden: CLI, Valid Cron Secret, or Root Administrator Access Required.\n");
}

error_reporting(E_ALL);
ini_set('display_errors', '0');

$timestamp = date('Y-m-d H:i:s');
$db = getDB();
$jobStats = ['processed' => 0, 'succeeded' => 0, 'failed' => 0];
$wfStats = ['scheduledExecuted' => 0];
$demoStats = ['ran' => false, 'skipped' => true, 'status' => 'idle', 'message' => ''];

if ($db) {
    try {
        $wfStats = runScheduledWorkflows($db);
        $jobStats = processPendingJobs($db, 50);
        // Hourly idempotent demo dataset restoration (respects enable/disable + 1h interval).
        $demoStats = oxyfitDemoCronTick($db);
        $demoNote = !empty($demoStats['ran'])
            ? " demo restore: {$demoStats['status']} ({$demoStats['message']})"
            : " demo restore: skipped" . (!empty($demoStats['reason']) ? " ({$demoStats['reason']})" : '');
        logActivity(
            'Automated Cron Sync',
            "Cron executed: {$jobStats['processed']} jobs processed ({$jobStats['succeeded']} succeeded, {$jobStats['failed']} failed), {$wfStats['scheduledExecuted']} scheduled workflow(s).{$demoNote}",
            'system',
            'cPanel Cron'
        );
    } catch (Throwable $t) {
        error_log('[Cron Error] ' . $t->getMessage());
    }
}

echo "[{$timestamp}] OxyFit Cron Sync Completed (Processed: {$jobStats['processed']}, Succeeded: {$jobStats['succeeded']}, Failed: {$jobStats['failed']}, Workflows: {$wfStats['scheduledExecuted']}, DemoRestore: " . (!empty($demoStats['ran']) ? (string)$demoStats['status'] : 'skipped') . ").\n";

<?php
/**
 * Focused regression checks for Fitness & Sports SaaS foundations.
 * Run: php tests/test_fitness_platform.php
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
require_once $root . '/includes/db.php';
require_once $root . '/includes/business_categories.php';
require_once $root . '/includes/services/crm.php';
require_once $root . '/includes/services/whatsapp.php';

$pass = 0;
$fail = 0;
function assertTrue($cond, $label) {
    global $pass, $fail;
    if ($cond) {
        echo "PASS  {$label}\n";
        $pass++;
    } else {
        echo "FAIL  {$label}\n";
        $fail++;
    }
}

$db = getDB(true);
assertTrue($db instanceof PDO, 'Database connection available');

$cats = getBusinessCategoryCatalog();
assertTrue(count($cats) >= 8, 'At least 8 business categories defined');
assertTrue(isset($cats['gym_fitness'], $cats['martial_arts'], $cats['yoga_meditation']), 'Core categories present');

$norm = normalizeBusinessCategoryId('gym');
assertTrue($norm === 'gym_fitness', 'Category alias gym → gym_fitness');

$terms = getDefaultTerminologyForCategory('cricket_academy');
assertTrue(($terms['member'] ?? '') === 'Player' && ($terms['staff'] ?? '') === 'Coach', 'Cricket terminology');

$mods = getDefaultModulesForCategory('personal_training');
assertTrue(!in_array('exams', $mods, true), 'Personal training disables exams by default');
assertTrue(in_array('enquiries', $mods, true), 'CRM/enquiries enabled by default');

$providers = array_column(getWhatsAppProvidersMetadata(), 'id');
assertTrue($providers === ['meta_cloud_api', 'whatsapp_web_qr'], 'Only Meta + WhatsApp Web QR providers');
assertTrue(normalizeWhatsAppProviderId('approved_bsp') === 'meta_cloud_api', 'Legacy BSP maps to Meta');
assertTrue(normalizeWhatsAppProviderId('whatsapp_web_experimental') === 'whatsapp_web_qr', 'Legacy QR id normalized');

$tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['enquiries', 'enquiry_activities', 'training_batches', 'equipment_assets', 'facilities', 'rbac_policy_history'] as $t) {
    assertTrue(in_array($t, $tables, true), "Table exists: {$t}");
}

$inst = $db->query("SELECT businessCategory, terminologyJson FROM institutions WHERE id='inst_default'")->fetch(PDO::FETCH_ASSOC);
assertTrue(!empty($inst['businessCategory']), 'Institution has businessCategory');
assertTrue(!empty($inst['terminologyJson']), 'Institution has terminologyJson');

$enq = createEnquiry($db, [
    'institutionId' => 'inst_default',
    'branchId' => 'HQ',
    'name' => 'Platform Test Lead',
    'phone' => '+917777777777',
    'interest' => 'Quarterly plan',
    'status' => 'new',
    'source' => 'walk_in'
], ['id' => 'test', 'name' => 'Tester', 'username' => 'tester', 'role' => 'admin']);
assertTrue(!empty($enq['id']) && $enq['status'] === 'new', 'CRM enquiry created');

$pipe = enquiryPipelineSummary($db, 'inst_default', 'HQ');
assertTrue(($pipe['new'] ?? 0) >= 1, 'Pipeline counts new enquiries');

$follow = updateEnquiry($db, $enq['id'], [
    'status' => 'follow_up',
    'activityNote' => 'Called prospect',
    'nextFollowUpAt' => date('c', strtotime('+2 days')),
    'markContacted' => true
], ['id' => 'test', 'name' => 'Tester', 'username' => 'tester', 'role' => 'admin']);
assertTrue($follow['status'] === 'follow_up', 'CRM follow-up status update');

$acts = listEnquiryActivities($db, $enq['id']);
assertTrue(count($acts) >= 2, 'CRM activity history recorded');

$conv = convertEnquiryToAdmission($db, $enq['id'], [
    'id' => 'test', 'name' => 'Tester', 'username' => 'tester', 'role' => 'admin', 'institutionId' => 'inst_default'
]);
assertTrue(!empty($conv['admissionId']) && ($conv['enquiry']['status'] ?? '') === 'converted', 'CRM convert → admission');

$brand = getPublicBrandingPayload($db);
assertTrue(!empty($brand['terminology']['member']), 'Public branding includes terminology');
assertTrue(!empty($brand['businessCategory']), 'Public branding includes businessCategory');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);

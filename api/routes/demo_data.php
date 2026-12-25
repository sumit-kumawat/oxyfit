<?php
// OxyFit - ROOT-only Demo Data Management Routes

require_once __DIR__ . '/../../includes/demo_data.php';

function oxyfitDemoRouteInstitution($body = []): string {
    $inst = trim((string)($body['institutionId'] ?? ($_GET['institutionId'] ?? 'inst_default')));
    return oxyfitDemoNormalizeInstitution($inst);
}

function oxyfitDemoRequireRoot() {
    $user = requireAuth();
    if (!isRootUser($user)) {
        jsonError('403 Forbidden. Demo Data Management is restricted to the platform ROOT administrator.', 403);
    }
    return $user;
}

function handleDemoDataRoutes($path, $method) {
    if (strpos($path, '/admin/demo-data') !== 0) return;
    $db = getDB();
    if (!$db) jsonError('Database unavailable.', 503);

    if (($path === '/admin/demo-data' || $path === '/admin/demo-data/status') && $method === 'GET') {
        $user = oxyfitDemoRequireRoot();
        $instId = oxyfitDemoRouteInstitution();
        $status = oxyfitDemoStatus($db, $instId);
        $status['canManage'] = true;
        jsonResponse($status);
    }

    if ($path === '/admin/demo-data/import' && $method === 'POST') {
        $user = oxyfitDemoRequireRoot();
        $body = getJsonBody();
        $instId = oxyfitDemoRouteInstitution($body);
        $actor = (string)($user['username'] ?? 'root');
        $res = oxyfitDemoImport($db, $instId, 'manual', $actor, false, 'import');
        if (empty($res['success'])) {
            if (!empty($res['error'])) jsonError($res['error'], 409);
        }
        logAudit('system', 'demo_data_imported', 'institution', $instId, 'Imported demo dataset: ' . ($res['message'] ?? ''), ['batchId' => $res['batchId'] ?? null, 'total' => $res['total'] ?? 0], $user, $instId);
        $res['status'] = oxyfitDemoStatus($db, $instId);
        jsonResponse($res);
    }

    if ($path === '/admin/demo-data/delete' && $method === 'POST') {
        $user = oxyfitDemoRequireRoot();
        $body = getJsonBody();
        $instId = oxyfitDemoRouteInstitution($body);
        $actor = (string)($user['username'] ?? 'root');
        $res = oxyfitDemoDelete($db, $instId, 'manual', $actor);
        if (empty($res['success'])) {
            jsonError($res['error'] ?? 'Unable to delete demo data.', 409);
        }
        logAudit('system', 'demo_data_deleted', 'institution', $instId, 'Deleted demo dataset: ' . ($res['message'] ?? ''), ['total' => $res['total'] ?? 0], $user, $instId);
        $res['status'] = oxyfitDemoStatus($db, $instId);
        jsonResponse($res);
    }

    if (($path === '/admin/demo-data/restore' || $path === '/admin/demo-data/run') && $method === 'POST') {
        $user = oxyfitDemoRequireRoot();
        $body = getJsonBody();
        $instId = oxyfitDemoRouteInstitution($body);
        $actor = (string)($user['username'] ?? 'root');
        $runType = $path === '/admin/demo-data/restore' ? 'restore_default' : 'manual_run';
        $source = $path === '/admin/demo-data/restore' ? 'manual_restore_default' : 'manual_run';
        $res = oxyfitDemoImport($db, $instId, $source, $actor, false, $runType);
        if (empty($res['success'])) {
            jsonError($res['error'] ?? 'Unable to restore demo data.', 409);
        }
        oxyfitDemoUpdateState($db, $instId, ['nextRestoreAt' => date('c', time() + 3600)]);
        logAudit('system', 'demo_data_restored', 'institution', $instId, 'Restored default demo dataset: ' . ($res['message'] ?? ''), ['batchId' => $res['batchId'] ?? null, 'total' => $res['total'] ?? 0], $user, $instId);
        $res['status'] = oxyfitDemoStatus($db, $instId);
        jsonResponse($res);
    }

    if ($path === '/admin/demo-data/settings' && $method === 'POST') {
        $user = oxyfitDemoRequireRoot();
        $body = getJsonBody();
        $instId = oxyfitDemoRouteInstitution($body);
        $enabledRaw = $body['autoRestoreEnabled'] ?? null;
        if (!is_bool($enabledRaw) && !in_array((string)$enabledRaw, ['0', '1', 'true', 'false'], true)) {
            jsonError('autoRestoreEnabled must be true or false.');
        }
        $enabled = filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN);
        $res = oxyfitDemoSetAutoRestore($db, $instId, $enabled);
        logAudit('system', 'demo_data_settings_updated', 'institution', $instId, $res['message'] ?? 'Demo restoration setting updated.', ['autoRestoreEnabled' => $enabled], $user, $instId);
        $res['status'] = oxyfitDemoStatus($db, $instId);
        jsonResponse($res);
    }

    if (strpos($path, '/admin/demo-data') === 0) {
        jsonError('Method not allowed for demo data route.', 405);
    }
}

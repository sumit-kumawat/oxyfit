<?php
/**
 * CRM Enquiries / Leads / Follow-ups API routes.
 */

require_once __DIR__ . '/../../includes/services/crm.php';
require_once __DIR__ . '/../../includes/business_categories.php';

function handleCrmRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    // GET /enquiries/pipeline — dashboard summary
    if ($path === '/enquiries/pipeline' && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($_GET['branch'] ?? ($user['activeBranchId'] ?? $user['branchId'] ?? 'all')));
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            assertBranchAccess($user, $branchId === 'all' ? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : $branchId);
            if ($branchId === 'all') {
                $scoped = getScopedBranchIds($user);
                if (is_array($scoped) && count($scoped) === 1) $branchId = $scoped[0];
            }
        }
        jsonResponse([
            'success' => true,
            'pipeline' => enquiryPipelineSummary($db, $instId, $branchId),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // GET /enquiries
    if ($path === '/enquiries' && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($_GET['branch'] ?? 'all'));
        if (!isRootUser($user) && !isTenantAdmin($user) && $branchId !== 'all') {
            assertBranchAccess($user, $branchId);
        }
        $filters = [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'status' => $_GET['status'] ?? null,
            'assignedTo' => $_GET['assignedTo'] ?? null,
            'q' => $_GET['q'] ?? null,
            'dueFollowUps' => !empty($_GET['due']),
            'limit' => (int)($_GET['limit'] ?? 200)
        ];
        // Branch-scoped roles: force visible branches when branch=all
        if (!isRootUser($user) && !isTenantAdmin($user) && ($user['role'] ?? '') !== 'global_manager' && $branchId === 'all') {
            $scoped = getScopedBranchIds($user);
            if (is_array($scoped) && !in_array('*', $scoped, true) && count($scoped) > 0) {
                $filters['branchId'] = $scoped[0];
            }
        }
        jsonResponse([
            'success' => true,
            'enquiries' => listEnquiries($db, $filters),
            'pipeline' => enquiryPipelineSummary($db, $instId, $filters['branchId']),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // GET /enquiries/{id}
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requirePermission('enquiries', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $enq = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$enq) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $enq['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        jsonResponse([
            'success' => true,
            'enquiry' => $enq,
            'activities' => listEnquiryActivities($db, $enq['id']),
            'statuses' => getEnquiryPipelineStatuses()
        ]);
    }

    // POST /enquiries
    if ($path === '/enquiries' && $method === 'POST') {
        $user = requirePermission('enquiries', 'create');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $branchId = trim((string)($body['branchId'] ?? ($user['activeBranchId'] ?? $user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)))) ?: oxyfitResolveDefaultBranchId($db, $instId);
        assertBranchAccess($user, $branchId);
        $body['institutionId'] = $instId;
        $body['branchId'] = $branchId;
        try {
            $enq = createEnquiry($db, $body, $user);
            logAudit('enquiries', 'created', 'enquiry', $enq['id'], "Enquiry {$enq['enquiryId']} created for {$enq['name']}.", $body, $user);
            jsonResponse(['success' => true, 'enquiry' => $enq], 201);
        } catch (EnquiryDuplicateException $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage(), 'duplicate' => true, 'duplicates' => $e->duplicates], 409);
        } catch (InvalidArgumentException $e) {
            jsonError($e->getMessage(), 400);
        } catch (Throwable $e) {
            error_log('[CRM create] ' . $e->getMessage());
            jsonError('Could not register the enquiry. Please try again.', 500);
        }
    }

    // POST /enquiries/{id}/update  | PATCH /enquiries/{id}
    if ((preg_match('#^/enquiries/([A-Za-z0-9_-]+)/update$#', $path, $m) && $method === 'POST')
        || (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PATCH', 'PUT'], true))) {
        $user = requirePermission('enquiries', 'edit');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        if (!empty($body['branchId'])) assertBranchAccess($user, $body['branchId']);
        try {
            $enq = updateEnquiry($db, $existing['id'], $body, $user);
            logAudit('enquiries', 'updated', 'enquiry', $enq['id'], "Enquiry {$enq['enquiryId']} updated.", $body, $user);
            jsonResponse(['success' => true, 'enquiry' => $enq, 'activities' => listEnquiryActivities($db, $enq['id'])]);
        } catch (Throwable $e) {
            jsonError($e->getMessage(), 400);
        }
    }

    // POST /enquiries/{id}/follow-up
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/follow-up$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'edit');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $nextStatus = normalizeEnquiryStatus($body['status'] ?? ($existing['status'] === 'new' ? 'follow_up' : $existing['status']));
        $patch = [
            'status' => $nextStatus,
            'nextFollowUpAt' => $body['nextFollowUpAt'] ?? null,
            'activityNote' => $body['note'] ?? 'Follow-up recorded.',
            'activityType' => 'follow_up',
            'channel' => $body['channel'] ?? 'call',
            'markContacted' => true
        ];
        if (!empty($body['assignedTo'])) $patch['assignedTo'] = $body['assignedTo'];
        if (!empty($body['assignedName'])) $patch['assignedName'] = $body['assignedName'];
        $enq = updateEnquiry($db, $existing['id'], $patch, $user);
        jsonResponse(['success' => true, 'enquiry' => $enq, 'activities' => listEnquiryActivities($db, $enq['id'])]);
    }

    // POST /enquiries/{id}/convert
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/convert$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'approve');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        try {
            $result = convertEnquiryToAdmission($db, $existing['id'], $user, $body);
            logAudit('enquiries', 'converted', 'enquiry', $existing['id'], "Enquiry converted to admission.", $result, $user);
            jsonResponse(['success' => true] + $result);
        } catch (Throwable $e) {
            jsonError($e->getMessage(), 400);
        }
    }

    // POST /enquiries/{id}/lose
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)/lose$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('enquiries', 'reject');
        $instId = $user['institutionId'] ?? 'inst_default';
        $body = getJsonBody();
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $enq = updateEnquiry($db, $existing['id'], [
            'status' => 'lost',
            'lostReason' => $body['reason'] ?? ($body['lostReason'] ?? 'Not interested'),
            'activityNote' => $body['note'] ?? ('Marked lost: ' . ($body['reason'] ?? 'Not interested')),
            'activityType' => 'lost'
        ], $user);
        jsonResponse(['success' => true, 'enquiry' => $enq]);
    }

    // DELETE /enquiries/{id}
    if (preg_match('#^/enquiries/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requirePermission('enquiries', 'delete');
        $instId = $user['institutionId'] ?? 'inst_default';
        $existing = getEnquiryById($db, $m[1], isRootUser($user) ? null : $instId);
        if (!$existing) jsonError('Enquiry not found.', 404);
        assertBranchAccess($user, $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $db->prepare("DELETE FROM enquiry_activities WHERE enquiryId = ?")->execute([$existing['id']]);
        $db->prepare("DELETE FROM enquiries WHERE id = ?")->execute([$existing['id']]);
        logAudit('enquiries', 'deleted', 'enquiry', $existing['id'], "Enquiry {$existing['enquiryId']} deleted.", [], $user);
        jsonResponse(['success' => true]);
    }
}

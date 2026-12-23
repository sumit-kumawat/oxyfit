<?php
// Support Tickets, Candidate/Member Portal, Root Payment Gateway & Tenant Bank Details Routes

require_once __DIR__ . '/../../includes/services/payments.php';


/**
 * Resolve a member portal user's linked student, institution, branch and contact details.
 */
function oxyfitResolveMemberPayer(PDO $db, array $user): array {
    $instId = $user['institutionId'] ?? 'inst_default';
    $linkedId = $user['linkedStudentId'] ?? '';
    $student = null;
    if ($linkedId !== '') {
        $sStmt = $db->prepare("SELECT id, studentId, name, branchId, email, phone FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
        $sStmt->execute([$linkedId, $linkedId, $instId]);
        $student = $sStmt->fetch() ?: null;
    }
    if (!$student && !empty($user['email'])) {
        $sStmt = $db->prepare("SELECT id, studentId, name, branchId, email, phone FROM students WHERE LOWER(email) = LOWER(?) AND institutionId = ? LIMIT 1");
        $sStmt->execute([$user['email'], $instId]);
        $student = $sStmt->fetch() ?: null;
    }
    $studentId = $student['studentId'] ?? ($linkedId !== '' ? $linkedId : ($user['staffId'] ?? $user['username'] ?? ''));
    $branchId = $student['branchId'] ?? ($user['branchId'] ?? 'HQ');
    $studentName = $student['name'] ?? ($user['name'] ?? $user['username'] ?? 'Member');
    $email = trim((string)($student['email'] ?? ($user['email'] ?? '')));
    $phone = trim((string)($student['phone'] ?? ($user['phone'] ?? '')));
    return [
        'institutionId' => $instId,
        'branchId' => $branchId,
        'studentId' => $studentId,
        'studentName' => $studentName,
        'customerEmail' => $email,
        'customerPhone' => $phone
    ];
}

/**
 * Load the institution payment profile (bank, UPI branding and instructions).
 */
function oxyfitLoadInstitutionPaymentInfo(PDO $db, string $instId): array {
    $stmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, paymentInstructions FROM institutions WHERE id = ?");
    $stmt->execute([$instId]);
    $row = $stmt->fetch();
    return $row ?: [
        'id' => $instId,
        'name' => 'OxyFit',
        'logoUrl' => '',
        'upiEnabled' => 1
    ];
}

function handleSupportAndMemberRoutes($path, $method) {
    $db = getDB();

    // 1. Support Tickets Management (Members create/view own; Staff/Admin/Root manage tenant/platform)
    if ($path === '/support-tickets') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            $isRoot = isRootUser($user);
            $isMember = isMemberPortalRole($user['role'] ?? '');
            $statusFilter = trim((string)($_GET['status'] ?? 'all'));

            if (!$isRoot && !$isMember && !isTenantAdmin($user['role']) && !hasPermission($user, 'support', 'view')) {
                jsonError('403 Forbidden. Support view permission required.', 403);
            }

            $params = [];
            $isTenantWideManager = supportTicketIsTenantWideManager($user);
            if ($isMember) {
                $where = "institutionId = ? AND (userId = ? OR (studentId IS NOT NULL AND studentId != '' AND studentId = ?))";
                $params[] = $user['institutionId'] ?? 'inst_default';
                $params[] = $user['id'];
                $params[] = $user['linkedStudentId'] ?? ($user['staffId'] ?? '');
            } elseif ($isRoot) {
                $where = "1=1";
                if (!empty($_GET['institutionId']) && $_GET['institutionId'] !== 'all') {
                    $where .= " AND institutionId = ?";
                    $params[] = trim((string)$_GET['institutionId']);
                }
            } elseif ($isTenantWideManager || isTenantAdmin($user['role'] ?? '')) {
                // Global Manager / Admin oversee every branch within their own tenant
                $where = "institutionId = ?";
                $params[] = $user['institutionId'] ?? 'inst_default';
                $reqBranch = trim((string)($_GET['branch'] ?? 'all'));
                if ($reqBranch !== '' && $reqBranch !== 'all') {
                    $where .= " AND branchId = ?";
                    $params[] = $reqBranch;
                }
            } else {
                $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            }

            if ($statusFilter !== '' && $statusFilter !== 'all') {
                $where .= " AND status = ?";
                $params[] = $statusFilter;
            }

            $stmt = $db->prepare("SELECT * FROM support_tickets WHERE {$where} ORDER BY createdAt DESC LIMIT 300");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'tickets' => $stmt->fetchAll()]);
        }

        if ($method === 'POST') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            $isMember = isMemberPortalRole($user['role'] ?? '');
            $body = getJsonBody();
            $isSelfBugReportReq = !empty($body['selfReport']) || stripos(trim((string)($body['category'] ?? '')), 'bug report') === 0;
            if (!$isMember && !$isSelfBugReportReq && !isRootUser($user) && !isTenantAdmin($user['role']) && !hasPermission($user, 'support', 'create')) {
                jsonError('403 Forbidden. Permission required to submit support ticket.', 403);
            }

            $subject = trim((string)($body['subject'] ?? ''));
            $description = trim((string)($body['description'] ?? ''));
            $category = trim((string)($body['category'] ?? 'General Query')) ?: 'General Query';
            $priority = strtolower(trim((string)($body['priority'] ?? 'normal')));
            if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $priority = 'normal';

            if ($subject === '' || $description === '') {
                jsonError('Ticket subject and description are required.');
            }

            // Optional screenshot: base64 data-URI or public http(s) URL (SSRF-guarded), stored alongside the ticket
            $screenshot = (string)($body['screenshot'] ?? '');
            if ($screenshot !== '') {
                $shotCheck = validateUploadedFileData($screenshot, 5242880, ['image/jpeg', 'image/png', 'image/webp']);
                if (!$shotCheck['valid']) {
                    jsonError($shotCheck['error'] ?? 'Invalid screenshot file.', 400);
                }
            }

            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = $user['branchId'] ?? 'HQ';
            $relatedType = strtolower(trim((string)($body['relatedType'] ?? '')));
            $relatedId = trim((string)($body['relatedId'] ?? $body['studentId'] ?? $body['staffId'] ?? ''));

            $resolvedStudentId = null;
            $resolvedUserId = $user['id'];
            $resolvedName = $user['name'] ?? $user['username'];
            $resolvedRole = $user['role'] ?? 'member';

            if ($isMember) {
                $linked = trim((string)($user['linkedStudentId'] ?? ''));
                if ($linked !== '') {
                    $stStmt = $db->prepare("SELECT studentId, name, branchId FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
                    $stStmt->execute([$linked, $linked, $instId]);
                    if ($stRow = $stStmt->fetch()) {
                        $resolvedStudentId = $stRow['studentId'];
                        $resolvedName = $stRow['name'];
                        $branchId = $stRow['branchId'] ?: $branchId;
                    }
                }
            } else {
                // Self bug-report path: a non-member may file their own bug ticket without attaching a
                // related person when selfReport=true (or when the category is a Bug Report) and no
                // relatedId was provided. The requester becomes the authenticated user themselves.
                $isSelfBugReport = !empty($body['selfReport']) || stripos($category, 'bug report') === 0;
                if ($relatedId === '') {
                    if (!$isSelfBugReport) {
                        jsonError('Please select a valid Candidate/Student or Staff member from the list.', 400);
                    }
                } else {
                    $foundValid = false;
                if ($relatedType === 'student' || $relatedType === '') {
                    $stStmt = $db->prepare("SELECT id, studentId, name, branchId FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ? LIMIT 1");
                    $stStmt->execute([$relatedId, $relatedId, $instId]);
                    if ($stRow = $stStmt->fetch()) {
                        $resolvedStudentId = $stRow['studentId'];
                        $resolvedName = $stRow['name'];
                        $resolvedRole = 'student';
                        $branchId = $stRow['branchId'] ?: $branchId;
                        $foundValid = true;
                    }
                }
                if (!$foundValid && ($relatedType === 'staff' || $relatedType === '')) {
                    $uStmt = $db->prepare("SELECT id, staffId, username, name, role, branchId FROM users WHERE (id = ? OR staffId = ? OR username = ?) AND institutionId = ? AND LOWER(role) NOT IN ('root','super_admin') LIMIT 1");
                    $uStmt->execute([$relatedId, $relatedId, $relatedId, $instId]);
                    if ($uRow = $uStmt->fetch()) {
                        $resolvedUserId = $uRow['id'];
                        $resolvedStudentId = $uRow['staffId'] ?: $uRow['username'];
                        $resolvedName = $uRow['name'];
                        $resolvedRole = normalizeRoleKey($uRow['role'] ?: 'instructor');
                        $branchId = $uRow['branchId'] ?: $branchId;
                        $foundValid = true;
                    }
                }
                if (!$foundValid) {
                    jsonError('Selected candidate or staff member is not valid in the database.', 400);
                }
                }
            }

            $ticketId = generateSupportTicketId($db, $branchId, $instId);
            $id = generateUuid('tkt');
            $now = date('c');

            $db->prepare("INSERT INTO support_tickets (id, ticketId, institutionId, branchId, userId, studentId, requesterName, requesterRole, category, subject, description, priority, status, assignedRole, escalationLevel, screenshot, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', 'branch_manager', 0, ?, ?, ?)")
               ->execute([
                   $id,
                   $ticketId,
                   $instId,
                   $branchId,
                   $resolvedUserId,
                   $resolvedStudentId,
                   $resolvedName,
                   $resolvedRole,
                   $category,
                   $subject,
                   $description,
                   $priority,
                   $screenshot,
                   $now,
                   $now
               ]);

            supportTicketLogEvent($db, ['ticketId' => $ticketId, 'institutionId' => $instId, 'branchId' => $branchId], 'created', 0, 0, $user, "Ticket submitted by {$resolvedName} ({$resolvedRole}); routed to Branch Manager.");
            logAudit('support', 'ticket_created', 'support_ticket', $ticketId, "Submitted support ticket {$ticketId}: {$subject}", ['category' => $category, 'priority' => $priority], $user, $instId, $branchId);
            $isBug = stripos($category, 'bug report') === 0;
            jsonResponse([
                'success' => true,
                'id' => $id,
                'ticketId' => $ticketId,
                'message' => $isBug
                    ? "Bug report {$ticketId} submitted cleanly — our team will look into it."
                    : "Support ticket {$ticketId} submitted cleanly."
            ]);
        }

        if ($method === 'PUT') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            if (!isRootUser($user) && !isTenantAdmin($user['role']) && !hasPermission($user, 'support', 'edit') && !hasPermission($user, 'support', 'manage')) {
                jsonError('403 Forbidden. Permission required to update support tickets.', 403);
            }
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? $body['ticketId'] ?? ''));
            if ($id === '') jsonError('Ticket ID is required.');

            $stmt = $db->prepare("SELECT * FROM support_tickets WHERE id = ? OR ticketId = ? LIMIT 1");
            $stmt->execute([$id, $id]);
            $ticket = $stmt->fetch();
            if (!$ticket) jsonError('Support ticket not found.', 404);
            $isRoot = isRootUser($user);
            if (!$isRoot && $ticket['institutionId'] !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant ticket access denied.', 403);
            }
            $userTier = supportTicketTierForRole($user['role'] ?? '');
            $ticketLevel = (int)($ticket['escalationLevel'] ?? 0);
            if (!$isRoot) {
                if (!isTenantAdmin($user['role'] ?? '') && !supportTicketIsTenantWideManager($user)) {
                    assertBranchAccess($user, $ticket['branchId'], $ticket['institutionId']);
                }
                if ($userTier < $ticketLevel) {
                    jsonError('403 Forbidden. This ticket is escalated to ' . supportTicketTierLabel($ticketLevel) . ' and can only be handled at that level or above.', 403);
                }
            }
            if (strtolower((string)($ticket['status'] ?? '')) === 'closed' && !$isRoot) {
                jsonError('403 Forbidden. Closed tickets are locked read-only; only Root Administrator can edit or reopen them.', 403);
            }

            $status = strtolower(trim((string)($body['status'] ?? $ticket['status'])));
            if (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
                $status = $ticket['status'];
            }
            $adminReply = array_key_exists('adminReply', $body) ? trim((string)$body['adminReply']) : $ticket['adminReply'];
            $now = date('c');
            $resolvedBy = in_array($status, ['resolved', 'closed'], true) ? ($user['username'] ?? 'admin') : $ticket['resolvedBy'];
            $resolvedAt = in_array($status, ['resolved', 'closed'], true) ? $now : $ticket['resolvedAt'];

            $db->prepare("UPDATE support_tickets SET status = ?, adminReply = ?, resolvedBy = ?, resolvedAt = ?, updatedAt = ? WHERE id = ?")
               ->execute([$status, $adminReply, $resolvedBy, $resolvedAt, $now, $ticket['id']]);

            $prevStatus = strtolower((string)($ticket['status'] ?? ''));
            if ($prevStatus !== $status || (string)$adminReply !== (string)($ticket['adminReply'] ?? '')) {
                $note = "Status {$prevStatus} → {$status}";
                if ((string)$adminReply !== (string)($ticket['adminReply'] ?? '')) {
                    $note .= '; reply updated';
                }
                supportTicketLogEvent($db, $ticket, 'updated', $ticketLevel, $ticketLevel, $user, $note);
            }
            logAudit('support', 'ticket_updated', 'support_ticket', $ticket['ticketId'], "Updated support ticket {$ticket['ticketId']} to '{$status}'.", ['status' => $status], $user, $ticket['institutionId'], $ticket['branchId']);
            jsonResponse(['success' => true, 'message' => "Ticket {$ticket['ticketId']} updated to " . strtoupper($status) . "."]);
        }

        if ($method === 'DELETE') {
            $user = requireRoot();
            if (!$db) jsonError('Database unavailable.', 503);
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('Ticket ID is required.');
            $stmt = $db->prepare("SELECT * FROM support_tickets WHERE id = ? OR ticketId = ? LIMIT 1");
            $stmt->execute([$id, $id]);
            $ticket = $stmt->fetch();
            if (!$ticket) jsonError('Support ticket not found.', 404);
            try { $db->prepare("DELETE FROM support_ticket_events WHERE ticketId = ?")->execute([$ticket['ticketId']]); } catch (Throwable $e) {}
            $db->prepare("DELETE FROM support_tickets WHERE id = ?")->execute([$ticket['id']]);
            logAudit('support', 'ticket_deleted', 'support_ticket', $ticket['ticketId'], "Root permanently deleted support ticket {$ticket['ticketId']}.", [], $user, $ticket['institutionId'], $ticket['branchId']);
            jsonResponse(['success' => true, 'message' => "Ticket {$ticket['ticketId']} deleted."]);
        }
    }

    // 1a. Escalate a support ticket up the handling chain:
    //     Branch Manager (0) → Global Manager (1) → Admin (2) → Root (3)
    if ($path === '/support-tickets/escalate' && $method === 'POST') {
        $user = requireAuth();
        if (!$db) jsonError('Database unavailable.', 503);
        $isRoot = isRootUser($user);
        $userTier = supportTicketTierForRole($user['role'] ?? '');
        if (!$isRoot && $userTier < 0) {
            jsonError('403 Forbidden. Only Branch Manager, Global Manager, Admin or Root can escalate support tickets.', 403);
        }
        $body = getJsonBody();
        $id = trim((string)($body['id'] ?? $body['ticketId'] ?? ''));
        if ($id === '') jsonError('Ticket ID is required.');
        $stmt = $db->prepare("SELECT * FROM support_tickets WHERE id = ? OR ticketId = ? LIMIT 1");
        $stmt->execute([$id, $id]);
        $ticket = $stmt->fetch();
        if (!$ticket) jsonError('Support ticket not found.', 404);
        if (!$isRoot && $ticket['institutionId'] !== ($user['institutionId'] ?? 'inst_default')) {
            jsonError('403 Forbidden. Cross-tenant ticket access denied.', 403);
        }
        if (!$isRoot && !isTenantAdmin($user['role'] ?? '') && !supportTicketIsTenantWideManager($user)) {
            assertBranchAccess($user, $ticket['branchId'], $ticket['institutionId']);
        }
        if (strtolower((string)($ticket['status'] ?? '')) === 'closed' && !$isRoot) {
            jsonError('403 Forbidden. Closed tickets are locked read-only; only Root Administrator can edit or reopen them.', 403);
        }
        $ticketLevel = (int)($ticket['escalationLevel'] ?? 0);
        if ($ticketLevel >= 3) {
            jsonError('Ticket is already at the highest escalation level (Root).', 400);
        }
        if (!$isRoot && $userTier < $ticketLevel) {
            jsonError('403 Forbidden. This ticket is already escalated to ' . supportTicketTierLabel($ticketLevel) . ' and can only be managed at that level or above.', 403);
        }
        $nextLevel = min(3, max($ticketLevel, $userTier) + 1);
        $nextRoleKey = supportTicketRoleKeyForLevel($nextLevel);
        $nextLabel = supportTicketTierLabel($nextLevel);
        $note = trim((string)($body['note'] ?? ''));
        $now = date('c');
        $db->prepare("UPDATE support_tickets SET escalationLevel = ?, assignedRole = ?, escalatedBy = ?, escalatedAt = ?, updatedAt = ? WHERE id = ?")
           ->execute([$nextLevel, $nextRoleKey, $user['username'] ?? '', $now, $now, $ticket['id']]);
        supportTicketLogEvent($db, $ticket, 'escalated', $ticketLevel, $nextLevel, $user, $note !== '' ? $note : "Escalated from " . supportTicketTierLabel($ticketLevel) . " to {$nextLabel}.");
        logAudit('support', 'ticket_escalated', 'support_ticket', $ticket['ticketId'], "Escalated support ticket {$ticket['ticketId']} to {$nextLabel}.", ['fromLevel' => $ticketLevel, 'toLevel' => $nextLevel, 'assignedRole' => $nextRoleKey], $user, $ticket['institutionId'], $ticket['branchId']);
        jsonResponse([
            'success' => true,
            'message' => "Ticket {$ticket['ticketId']} escalated to {$nextLabel}.",
            'escalationLevel' => $nextLevel,
            'assignedRole' => $nextRoleKey,
            'escalatedTo' => $nextLabel
        ]);
    }

    // 1b. Ticket escalation / handling history
    if ($path === '/support-tickets/events' && $method === 'GET') {
        $user = requireAuth();
        if (!$db) jsonError('Database unavailable.', 503);
        $id = trim((string)($_GET['id'] ?? ''));
        if ($id === '') jsonError('Ticket ID is required.');
        $isRoot = isRootUser($user);
        $isMember = isMemberPortalRole($user['role'] ?? '');
        if (!$isRoot && !$isMember && !isTenantAdmin($user['role'] ?? '') && !supportTicketIsTenantWideManager($user) && !hasPermission($user, 'support', 'view')) {
            jsonError('403 Forbidden. Support view permission required.', 403);
        }
        $stmt = $db->prepare("SELECT * FROM support_tickets WHERE id = ? OR ticketId = ? LIMIT 1");
        $stmt->execute([$id, $id]);
        $ticket = $stmt->fetch();
        if (!$ticket) jsonError('Support ticket not found.', 404);
        if ($isMember) {
            $linked = (string)($user['linkedStudentId'] ?? ($user['staffId'] ?? ''));
            $own = ((string)($ticket['userId'] ?? '') === (string)($user['id'] ?? ''))
                || ($linked !== '' && (string)($ticket['studentId'] ?? '') === $linked);
            if (!$own || (string)$ticket['institutionId'] !== (string)($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. You can only view your own support tickets.', 403);
            }
        } elseif (!$isRoot) {
            if ($ticket['institutionId'] !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant ticket access denied.', 403);
            }
            if (!isTenantAdmin($user['role'] ?? '') && !supportTicketIsTenantWideManager($user)) {
                assertBranchAccess($user, $ticket['branchId'], $ticket['institutionId']);
            }
        }
        $evStmt = $db->prepare("SELECT * FROM support_ticket_events WHERE ticketId = ? ORDER BY createdAt ASC, id ASC");
        $evStmt->execute([$ticket['ticketId']]);
        jsonResponse([
            'success' => true,
            'events' => $evStmt->fetchAll(),
            'ticket' => [
                'id' => $ticket['id'],
                'ticketId' => $ticket['ticketId'],
                'status' => $ticket['status'],
                'escalationLevel' => (int)($ticket['escalationLevel'] ?? 0),
                'assignedRole' => $ticket['assignedRole'] ?? supportTicketRoleKeyForLevel((int)($ticket['escalationLevel'] ?? 0)),
                'escalatedBy' => $ticket['escalatedBy'] ?? null,
                'escalatedAt' => $ticket['escalatedAt'] ?? null
            ]
        ]);
    }

    // 2. Root-Only Online Payment Gateway Config
    if ($path === '/admin/payment-gateway') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (!isRootUser($user) && !isTenantAdmin($user['role'])) {
                jsonError('403 Forbidden. Only Root Administrator can view platform payment gateway settings.', 403);
            }
            $isRoot = isRootUser($user);
            $rawCfg = [];
            foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'paymentGateway%'")->fetchAll() as $r) {
                $rawCfg[$r['key']] = $r['value'];
            }
            $s = getPaymentGatewaySettings($db);
            $mask = '••••••••';
            $isSet = static function (string $raw) { return trim((string)$raw) !== ''; };
            $out = [
                'enabled' => $s['enabled'],
                'provider' => $s['provider'],
                'mode' => $s['mode'],
                'keyId' => $s['keyId'],
                'keySecret' => ($isRoot ? $s['keySecret'] : ($s['keySecret'] !== '' ? $mask : '')),
                'clientId' => ($isRoot ? $s['clientId'] : ($s['clientId'] !== '' ? $mask : '')),
                'hmacKey' => ($isRoot ? $s['hmacKey'] : ($s['hmacKey'] !== '' ? $mask : '')),
                'merchantId' => ($isRoot ? $s['merchantId'] : ($s['merchantId'] !== '' ? $mask : '')),
                'itemCode' => $s['itemCode'],
                'webhookSecret' => ($isRoot ? $s['webhookSecret'] : ($s['webhookSecret'] !== '' ? $mask : '')),
                'uatPrefix' => $s['uatPrefix'],
                'merchantLogo' => $s['merchantLogo'],
                'sdkBase' => $s['sdkBase'],
                'childWindow' => $s['childWindow'],
                'retryCount' => $s['retryCount'],
                'currency' => $s['currency'],
                'providerReady' => $s['providerReady'],
                'configured' => [
                    'keySecret' => $isSet($s['keySecret']),
                    'clientId' => $isSet($rawCfg['paymentGatewayClientId'] ?? ''),
                    'hmacKey' => $isSet($rawCfg['paymentGatewayHmacKey'] ?? ''),
                    'merchantId' => $isSet($rawCfg['paymentGatewayMerchantId'] ?? ''),
                    'webhookSecret' => $isSet($rawCfg['paymentGatewayWebhookSecret'] ?? '')
                ]
            ];
            jsonResponse([
                'success' => true,
                'gateway' => $out,
                'links' => paymentProviderPublicInfo(oxyfit_site_url()),
                'siteUrl' => rtrim(oxyfit_site_url(), '/')
            ]);
        }
        if ($method === 'POST') {
            $user = requireRoot();
            $body = getJsonBody();
            $allowedProviders = ['razorpay', 'stripe', 'cashfree', 'billdesk'];
            $allowedModes = ['test', 'live'];
            $provider = strtolower(trim((string)($body['provider'] ?? 'razorpay')));
            if (!in_array($provider, $allowedProviders, true)) {
                jsonError('Unsupported payment gateway provider. Choose razorpay, stripe, cashfree or billdesk.');
            }
            $mode = strtolower(trim((string)($body['mode'] ?? 'test')));
            if (!in_array($mode, $allowedModes, true)) {
                jsonError('Payment gateway mode must be test or live.');
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
            $stmt = $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)");
            $mask = '••••••••';

            $stmt->execute(['paymentGatewayEnabled', filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false']);
            $stmt->execute(['paymentGatewayProvider', $provider]);
            $stmt->execute(['paymentGatewayMode', $mode]);
            $stmt->execute(['paymentGatewayKeyId', trim((string)($body['keyId'] ?? ''))]);

            // Secret fields: encrypt at rest; ignore empty or masked values so existing secrets are preserved.
            $secretMap = [
                'keySecret' => 'paymentGatewayKeySecret',
                'clientId' => 'paymentGatewayClientId',
                'hmacKey' => 'paymentGatewayHmacKey',
                'merchantId' => 'paymentGatewayMerchantId',
                'webhookSecret' => 'paymentGatewayWebhookSecret'
            ];
            foreach ($secretMap as $field => $cfgKey) {
                if (!array_key_exists($field, $body)) continue;
                $val = trim((string)($body[$field] ?? ''));
                if ($val === '' || $val === $mask || strpos($val, 'enc:v1:') === 0) continue;
                $stmt->execute([$cfgKey, oxyfitEncryptSecret($val)]);
            }

            // Plain config fields: only update when explicitly provided.
            $plainMap = [
                'itemCode' => 'paymentGatewayItemCode',
                'uatPrefix' => 'paymentGatewayUatPrefix',
                'merchantLogo' => 'paymentGatewayMerchantLogo',
                'currency' => 'paymentGatewayCurrency'
            ];
            foreach ($plainMap as $field => $cfgKey) {
                if (!array_key_exists($field, $body)) continue;
                $val = trim((string)($body[$field] ?? ''));
                if ($field === 'currency') $val = strtoupper($val !== '' ? $val : 'INR');
                if ($field === 'itemCode' && $val === '') $val = 'DIRECT';
                $stmt->execute([$cfgKey, $val]);
            }
            if (array_key_exists('sdkBase', $body)) {
                $sdkBase = trim((string)($body['sdkBase'] ?? ''));
                if ($sdkBase !== '' && !preg_match('#^https://[A-Za-z0-9.\-]+/#', $sdkBase)) {
                    jsonError('BillDesk SDK base URL must be a valid https:// URL.');
                }
                $stmt->execute(['paymentGatewaySdkBase', $sdkBase]);
            }
            if (array_key_exists('childWindow', $body)) {
                $stmt->execute(['paymentGatewayChildWindow', filter_var($body['childWindow'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false']);
            }
            if (array_key_exists('retryCount', $body)) {
                $retry = max(0, min(10, (int)$body['retryCount']));
                $stmt->execute(['paymentGatewayRetryCount', (string)$retry]);
            }

            logAudit('settings', 'payment_gateway_updated', 'config', 'payment_gateway', "Root User updated platform online payment gateway settings ({$provider}, {$mode}).", [], $user);
            $settings = getPaymentGatewaySettings($db);
            jsonResponse([
                'success' => true,
                'message' => 'Platform payment gateway configuration saved.',
                'providerReady' => $settings['providerReady'],
                'provider' => $settings['provider'],
                'mode' => $settings['mode']
            ]);
        }
    }

    // 3. Tenant-Admin Bank & UPI Payment Details
    if ($path === '/tenant/bank-details') {
        if ($method === 'GET') {
            $user = requireAuth();
            $instId = (isRootUser($user) && !empty($_GET['institutionId'])) ? trim($_GET['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $stmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, paymentInstructions FROM institutions WHERE id = ?");
            $stmt->execute([$instId]);
            $row = $stmt->fetch() ?: [];
            if ($row) {
                $row['upiEnabled'] = ((int)($row['upiEnabled'] ?? 1)) === 1;
            }
            jsonResponse(['success' => true, 'bankDetails' => $row]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            if (!isRootUser($user) && !isTenantAdmin($user['role'])) {
                jsonError('403 Forbidden. Only Tenant Admin or Root can configure bank payment details.', 403);
            }
            $body = getJsonBody();
            $instId = (isRootUser($user) && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $columnMap = [
                'bankName' => 'bankName',
                'bankAccountName' => 'bankAccountName',
                'bankAccountNumber' => 'bankAccountNumber',
                'bankIfsc' => 'bankIfsc',
                'upiId' => 'upiId',
                'upiPayeeName' => 'upiPayeeName',
                'upiBrandName' => 'upiBrandName',
                'upiLogoUrl' => 'upiLogoUrl',
                'upiBranchLabel' => 'upiBranchLabel',
                'paymentInstructions' => 'paymentInstructions'
            ];
            $sets = [];
            $params = [];
            foreach ($columnMap as $field => $column) {
                if (!array_key_exists($field, $body)) continue;
                $val = trim((string)($body[$field] ?? ''));
                if ($field === 'bankIfsc') $val = strtoupper($val);
                $sets[] = "{$column} = ?";
                $params[] = $val;
            }
            if (array_key_exists('upiEnabled', $body)) {
                $sets[] = "upiEnabled = ?";
                $params[] = filter_var($body['upiEnabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
            $sets[] = "updatedAt = ?";
            $params[] = date('c');
            $params[] = $instId;
            $db->prepare("UPDATE institutions SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
            logAudit('settings', 'bank_details_updated', 'institution', $instId, "Updated payment bank/UPI details for tenant {$instId}.", [], $user, $instId);
            jsonResponse(['success' => true, 'message' => 'Bank & UPI payment details saved cleanly.']);
        }
    }

    // 4. Member / Candidate / Student Portal Live Read-Only Snapshot + Online/Bank Fee Payment
    if ($path === '/member/overview' && $method === 'GET') {
        $user = requireAuth();
        $instId = $user['institutionId'] ?? 'inst_default';
        $linkedId = $user['linkedStudentId'] ?? '';

        $student = null;
        if ($linkedId !== '') {
            $sStmt = $db->prepare("SELECT id, institutionId, studentId, name, belt, branchId, accountStatus, joinDate, matHours, monthlyFee, membershipPlan, avatar FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
            $sStmt->execute([$linkedId, $linkedId, $instId]);
            $student = $sStmt->fetch();
        }
        if (!$student && !empty($user['email'])) {
            $sStmt = $db->prepare("SELECT id, institutionId, studentId, name, belt, branchId, accountStatus, joinDate, matHours, monthlyFee, membershipPlan, avatar FROM students WHERE LOWER(email) = LOWER(?) AND institutionId = ? LIMIT 1");
            $sStmt->execute([$user['email'], $instId]);
            $student = $sStmt->fetch();
        }

        $invoices = [];
        $attendanceCount = 0;
        if ($student) {
            $fStmt = $db->prepare("SELECT id, invoiceId, date, feeType, category, amount, discount, finalPaid, paymentMethod, transactionRef, status, createdAt FROM financials WHERE studentId = ? AND institutionId = ? ORDER BY createdAt DESC LIMIT 50");
            $fStmt->execute([$student['studentId'], $instId]);
            $invoices = $fStmt->fetchAll();

            $aStmt = $db->prepare("SELECT COUNT(*) FROM attendance WHERE studentId = ? AND institutionId = ? AND status = 'present'");
            $aStmt->execute([$student['studentId'], $instId]);
            $attendanceCount = (int)$aStmt->fetchColumn();
        }

        $iStmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, paymentInstructions FROM institutions WHERE id = ?");
        $iStmt->execute([$instId]);
        $instInfo = $iStmt->fetch() ?: [];

        $gwSettings = getPaymentGatewaySettings($db);

        $tStmt = $db->prepare("SELECT * FROM support_tickets WHERE institutionId = ? AND (userId = ? OR (studentId IS NOT NULL AND studentId = ?)) ORDER BY createdAt DESC LIMIT 50");
        $tStmt->execute([$instId, $user['id'], $student['studentId'] ?? ($linkedId ?: '')]);
        $tickets = $tStmt->fetchAll();

        $attendanceLogs = [];
        if ($student) {
            $alStmt = $db->prepare("SELECT id, date, time, status, branchId, notes FROM attendance WHERE studentId = ? AND institutionId = ? ORDER BY date DESC, time DESC LIMIT 30");
            $alStmt->execute([$student['studentId'], $instId]);
            $attendanceLogs = $alStmt->fetchAll();
        }

        $mBranch = $student['branchId'] ?? ($user['branchId'] ?? 'HQ');
        $schStmt = $db->prepare("SELECT id, branchId, dayOfWeek, startTime, endTime, sessionTitle, programFocus, instructorName FROM training_schedules WHERE institutionId = ? AND isActive = 1 AND (branchId = 'all' OR branchId = ?) ORDER BY sortOrder ASC, startTime ASC");
        $schStmt->execute([$instId, $mBranch]);
        $schedules = $schStmt->fetchAll();

        jsonResponse([
            'success' => true,
            'profile' => [
                'userId' => $user['id'],
                'name' => $student['name'] ?? $user['name'],
                'memberCode' => $student['studentId'] ?? ($user['staffId'] ?? $user['username']),
                'role' => $user['role'],
                'branchId' => $mBranch,
                'institutionName' => $instInfo['name'] ?? 'OxyFit',
                'institutionLogo' => $instInfo['logoUrl'] ?? 'assets/oxyfit-logo.png',
                'belt' => $student['belt'] ?? 'Member',
                'membershipPlan' => $student['membershipPlan'] ?? 'Standard',
                'monthlyFee' => (float)($student['monthlyFee'] ?? 2500),
                'accountStatus' => $student['accountStatus'] ?? ($user['status'] ?? 'active'),
                'joinDate' => $student['joinDate'] ?? ($user['joiningDate'] ?? ''),
                'attendanceDays' => $attendanceCount,
                'avatar' => ($student['avatar'] ?? '') ?: ($user['avatar'] ?? 'assets/user.jpg')
            ],
            'invoices' => $invoices,
            'attendanceLogs' => $attendanceLogs,
            'schedules' => $schedules,
            'bankDetails' => [
                'bankName' => $instInfo['bankName'] ?? '',
                'bankAccountName' => $instInfo['bankAccountName'] ?? '',
                'bankAccountNumber' => $instInfo['bankAccountNumber'] ?? '',
                'bankIfsc' => $instInfo['bankIfsc'] ?? '',
                'upiId' => $instInfo['upiId'] ?? '',
                'upiPayeeName' => $instInfo['upiPayeeName'] ?? '',
                'upiBrandName' => $instInfo['upiBrandName'] ?? '',
                'upiLogoUrl' => $instInfo['upiLogoUrl'] ?? '',
                'upiBranchLabel' => $instInfo['upiBranchLabel'] ?? '',
                'upiEnabled' => ((int)($instInfo['upiEnabled'] ?? 1)) === 1,
                'paymentInstructions' => $instInfo['paymentInstructions'] ?? ''
            ],
            'paymentGateway' => [
                'enabled' => (bool)$gwSettings['enabled'],
                'provider' => $gwSettings['provider'],
                'mode' => $gwSettings['mode'],
                'keyId' => $gwSettings['keyId'],
                'providerReady' => (bool)$gwSettings['providerReady'],
                'currency' => $gwSettings['currency']
            ],
            'tickets' => $tickets
        ]);
    }

    if ($path === '/member/pay-online' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $amount = round((float)($body['amount'] ?? 0), 2);
        $mode = strtolower(trim((string)($body['paymentMode'] ?? 'bank_transfer')));
        $txnRef = trim((string)($body['transactionRef'] ?? ''));

        if ($amount <= 0) jsonError('Payment amount must be greater than zero.');
        if (!in_array($mode, ['gateway', 'bank_transfer', 'upi'], true)) {
            jsonError('Unsupported payment mode. Use gateway, upi or bank_transfer.', 400);
        }

        if ($mode === 'gateway') {
            $gwSettingsLegacy = getPaymentGatewaySettings($db);
            if (!$gwSettingsLegacy['enabled'] || $gwSettingsLegacy['keyId'] === '') {
                jsonError('Online payment gateway is not enabled by platform Root Administrator. Please use tenant Bank/UPI details.', 400);
            }
            if ($txnRef === '') {
                $txnRef = 'GW-' . strtoupper(bin2hex(random_bytes(5)));
            }
        } else {
            if ($txnRef === '') {
                jsonError($mode === 'upi'
                    ? 'UPI transaction reference (UTR) is required to record this payment.'
                    : 'Transaction / UTR Reference is required for bank transfer.');
            }
        }

        $payer = oxyfitResolveMemberPayer($db, $user);

        $categoryMap = [
            'gateway' => 'Online Gateway Payment',
            'upi' => 'UPI Transfer',
            'bank_transfer' => 'Bank Transfer'
        ];
        $methodMap = [
            'gateway' => 'Online Gateway',
            'upi' => 'UPI',
            'bank_transfer' => 'Bank Transfer'
        ];

        try {
            $res = recordFeePaymentTransaction([
                'institutionId' => $instId,
                'branchId' => $payer['branchId'],
                'studentId' => $payer['studentId'],
                'studentName' => $payer['studentName'],
                'feeType' => 'tuition',
                'category' => $categoryMap[$mode],
                'origAmount' => $amount,
                'discount' => 0,
                'finalPaid' => $amount,
                'paymentMethod' => $methodMap[$mode],
                'transactionRef' => $txnRef
            ], $user);

            jsonResponse([
                'success' => true,
                'status' => 'paid',
                'mode' => $mode,
                'invoiceId' => $res['invoiceId'],
                'transactionRef' => $txnRef,
                'message' => "Payment recorded cleanly (Receipt #{$res['invoiceId']})."
            ]);
        } catch (Exception $e) {
            jsonError($e->getMessage(), 400);
        }
    }

    if ($path === '/member/payments/initiate' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $amount = round((float)($body['amount'] ?? 0), 2);
        $mode = strtolower(trim((string)($body['paymentMode'] ?? 'upi')));
        $txnRef = trim((string)($body['transactionRef'] ?? ''));
        $customerUpi = trim((string)($body['customerUpi'] ?? ''));

        if ($amount <= 0) jsonError('Payment amount must be greater than zero.');
        if (!in_array($mode, ['upi', 'bank_transfer', 'gateway'], true)) {
            jsonError('Unsupported payment mode. Use upi, bank_transfer or gateway.', 400);
        }

        $payer = oxyfitResolveMemberPayer($db, $user);
        $instId = $payer['institutionId'];

        // --- Manual Bank Transfer: UTR / Transaction reference is mandatory ---
        if ($mode === 'bank_transfer') {
            if ($txnRef === '') {
                jsonError('Transaction / UTR Reference is required for bank transfer.', 400);
            }
            try {
                $res = recordFeePaymentTransaction([
                    'institutionId' => $instId,
                    'branchId' => $payer['branchId'],
                    'studentId' => $payer['studentId'],
                    'studentName' => $payer['studentName'],
                    'feeType' => 'tuition',
                    'category' => 'Bank Transfer',
                    'origAmount' => $amount,
                    'discount' => 0,
                    'finalPaid' => $amount,
                    'paymentMethod' => 'Bank Transfer',
                    'transactionRef' => $txnRef,
                    'notes' => 'Manual bank transfer payment submitted by member (UTR ' . $txnRef . ').'
                ], $user);
                jsonResponse([
                    'success' => true,
                    'status' => 'paid',
                    'mode' => 'bank_transfer',
                    'invoiceId' => $res['invoiceId'],
                    'transactionRef' => $txnRef,
                    'message' => "Bank transfer recorded cleanly (Receipt #{$res['invoiceId']})."
                ]);
            } catch (Exception $e) {
                jsonError($e->getMessage(), 400);
            }
        }

        // --- UPI: generate dynamic UPI payload + pending order ---
        if ($mode === 'upi') {
            $inst = oxyfitLoadInstitutionPaymentInfo($db, $instId);
            $upiId = trim((string)($inst['upiId'] ?? ''));
            if ($upiId === '') {
                jsonError('UPI ID (VPA) is not configured for this institution yet. Please use bank transfer.', 400);
            }
            if (((int)($inst['upiEnabled'] ?? 1)) !== 1) {
                jsonError('UPI payments are currently disabled for this institution. Please use bank transfer.', 400);
            }
            $payloadUrl = oxyfitUpiPayloadUrl($inst, $amount, $customerUpi);
            $orderId = 'ord_' . bin2hex(random_bytes(8));
            try {
                $order = oxyfitCreatePaymentOrder($db, [
                    'id' => $orderId,
                    'institutionId' => $instId,
                    'branchId' => $payer['branchId'],
                    'userId' => $user['id'] ?? null,
                    'studentId' => $payer['studentId'],
                    'studentName' => $payer['studentName'],
                    'provider' => 'upi',
                    'providerMode' => 'manual',
                    'orderMode' => 'upi',
                    'orderAmount' => $amount,
                    'discount' => 0,
                    'finalPaid' => $amount,
                    'paymentMethod' => 'UPI',
                    'paymentInstructions' => $inst['paymentInstructions'] ?? '',
                    'upiId' => $upiId,
                    'upiPayloadUrl' => $payloadUrl,
                    'currency' => 'INR',
                    'transactionRef' => $txnRef !== '' ? $txnRef : null,
                    'customerUpi' => $customerUpi !== '' ? $customerUpi : null,
                    'createdBy' => $user['username'] ?? 'member'
                ]);
            } catch (Exception $e) {
                jsonError('Could not create UPI payment order: ' . $e->getMessage(), 500);
            }
            $payee = trim((string)($inst['upiPayeeName'] ?? ''));
            if ($payee === '') $payee = trim((string)($inst['upiBrandName'] ?? ''));
            if ($payee === '') $payee = trim((string)($inst['bankAccountName'] ?? ''));
            if ($payee === '') $payee = trim((string)($inst['bankName'] ?? ''));
            if ($payee === '') $payee = $inst['name'] ?? 'OxyFit';
            jsonResponse([
                'success' => true,
                'status' => 'pending',
                'mode' => 'upi',
                'orderId' => $orderId,
                'amount' => $amount,
                'currency' => 'INR',
                'upiId' => $upiId,
                'upiPayeeName' => $payee,
                'upiBrandName' => $inst['upiBrandName'] ?? '',
                'upiLogoUrl' => $inst['upiLogoUrl'] ?? '',
                'upiBranchLabel' => $inst['upiBranchLabel'] ?? '',
                'institutionName' => $inst['name'] ?? 'OxyFit',
                'institutionLogo' => $inst['logoUrl'] ?? '',
                'upiPayloadUrl' => $payloadUrl,
                'instructions' => $inst['paymentInstructions'] ?? '',
                'transactionRef' => $order['transactionRef'] ?? '',
                'message' => 'Scan the UPI QR or open your UPI app to pay. After paying, submit the UPI reference / UTR to confirm.'
            ]);
        }

        // --- Online Payment Gateway (Razorpay / Stripe / Cashfree / BillDesk) ---
        $settings = getPaymentGatewaySettings($db);
        if (!$settings['enabled']) {
            jsonError('Online payment gateway is not enabled by platform Root Administrator. Please use UPI or bank transfer.', 400);
        }
        if (!$settings['providerReady']) {
            jsonError('Payment gateway is not fully configured yet. Please use UPI or bank transfer.', 400);
        }
        $provider = strtolower((string)$settings['provider']);
        if (!in_array($provider, ['razorpay', 'stripe', 'cashfree', 'billdesk'], true)) {
            jsonError('Unsupported payment gateway provider.', 400);
        }
        $inst = oxyfitLoadInstitutionPaymentInfo($db, $instId);
        $instName = $inst['name'] ?? 'OxyFit';
        $currency = strtoupper((string)($settings['currency'] ?: 'INR'));
        $localOrderId = 'ord_' . bin2hex(random_bytes(8));
        $publicLinks = paymentProviderPublicInfo(oxyfit_site_url());
        $returnUrl = $publicLinks[$provider]['returnUrl'] ?? (rtrim(oxyfit_site_url(), '/') . '/api/public/payment-return/' . $provider);

        try {
            $orderRow = oxyfitCreatePaymentOrder($db, [
                'id' => $localOrderId,
                'institutionId' => $instId,
                'branchId' => $payer['branchId'],
                'userId' => $user['id'] ?? null,
                'studentId' => $payer['studentId'],
                'studentName' => $payer['studentName'],
                'provider' => $provider,
                'providerMode' => $settings['mode'],
                'orderMode' => 'gateway',
                'orderAmount' => $amount,
                'discount' => 0,
                'finalPaid' => $amount,
                'paymentMethod' => ucfirst($provider) . ' Gateway',
                'currency' => $currency,
                'createdBy' => $user['username'] ?? 'member'
            ]);
        } catch (Exception $e) {
            jsonError('Could not create payment order: ' . $e->getMessage(), 500);
        }

        $providerOrderId = '';
        $providerAuthToken = '';
        $providerRedirectUrl = '';
        $providerPayload = '';
        $checkout = [];

        try {
            if ($provider === 'razorpay') {
                $res = razorpayCreateOrder([
                    'orderId' => $localOrderId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'studentId' => $payer['studentId'],
                    'institutionId' => $instId,
                    'branchId' => $payer['branchId'],
                    'customerName' => $payer['studentName'],
                    'customerEmail' => $payer['customerEmail']
                ], $settings);
                $providerOrderId = (string)($res['providerOrderId'] ?? '');
                $providerPayload = json_encode($res['raw'] ?? []);
                if ($providerOrderId === '') throw new Exception('Razorpay did not return an order id.');
                $checkout = [
                    'mode' => 'razorpay',
                    'provider' => 'razorpay',
                    'providerKeyId' => $settings['keyId'],
                    'providerOrderId' => $providerOrderId,
                    'amount' => (int)($res['amount'] ?? 0),
                    'amountDisplay' => $amount,
                    'currency' => $res['currency'] ?? $currency,
                    'customerName' => $payer['studentName'],
                    'customerEmail' => $payer['customerEmail'],
                    'customerPhone' => $payer['customerPhone'],
                    'institutionName' => $instName
                ];
            } elseif ($provider === 'stripe') {
                $res = stripeCreateCheckoutSession([
                    'orderId' => $localOrderId,
                    'amount' => $amount,
                    'currency' => strtolower($currency),
                    'successUrl' => $returnUrl,
                    'cancelUrl' => $returnUrl,
                    'customerName' => $instName . ' Fee Payment',
                    'studentId' => $payer['studentId'],
                    'institutionId' => $instId
                ], $settings);
                $providerOrderId = (string)($res['providerOrderId'] ?? '');
                $providerRedirectUrl = (string)($res['redirectUrl'] ?? '');
                $providerPayload = json_encode($res['raw'] ?? []);
                if ($providerOrderId === '' || $providerRedirectUrl === '') throw new Exception('Stripe did not return a checkout session URL.');
                $checkout = [
                    'mode' => 'redirect',
                    'provider' => 'stripe',
                    'providerOrderId' => $providerOrderId,
                    'redirectUrl' => $providerRedirectUrl,
                    'publishableKey' => $settings['keyId'],
                    'amountDisplay' => $amount,
                    'currency' => $currency
                ];
            } elseif ($provider === 'cashfree') {
                $res = cashfreeCreateOrder([
                    'orderId' => $localOrderId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'studentId' => $payer['studentId'],
                    'customerName' => $payer['studentName'],
                    'customerEmail' => $payer['customerEmail'] !== '' ? $payer['customerEmail'] : 'member@oxyfit.app',
                    'customerPhone' => $payer['customerPhone'] !== '' ? $payer['customerPhone'] : '9999999999',
                    'returnUrl' => $returnUrl
                ], $settings);
                $providerOrderId = (string)($res['providerOrderId'] ?? '');
                $providerAuthToken = (string)($res['paymentSessionId'] ?? '');
                $providerRedirectUrl = (string)($res['redirectUrl'] ?? '');
                $providerPayload = json_encode($res['raw'] ?? []);
                if ($providerOrderId === '' || $providerAuthToken === '') throw new Exception('Cashfree did not return a payment session.');
                $checkout = [
                    'mode' => 'cashfree',
                    'provider' => 'cashfree',
                    'providerOrderId' => $providerOrderId,
                    'paymentSessionId' => $providerAuthToken,
                    'redirectUrl' => $providerRedirectUrl,
                    'providerMode' => $settings['mode'],
                    'environment' => $settings['mode'] === 'live' ? 'production' : 'sandbox',
                    'amountDisplay' => $amount,
                    'currency' => $currency
                ];
            } elseif ($provider === 'billdesk') {
                $res = billdeskCreateOrder([
                    'orderId' => $localOrderId,
                    'localOrderId' => $localOrderId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'returnUrl' => $returnUrl,
                    'studentId' => $payer['studentId'],
                    'institutionId' => $instId,
                    'customerName' => $payer['studentName'],
                    'customerEmail' => $payer['customerEmail'] !== '' ? $payer['customerEmail'] : 'member@oxyfit.app',
                    'customerPhone' => $payer['customerPhone'] !== '' ? $payer['customerPhone'] : '9999999999'
                ], $settings);
                $providerOrderId = (string)($res['providerOrderId'] ?? '');
                $providerAuthToken = (string)($res['authToken'] ?? '');
                $providerRedirectUrl = (string)($res['redirectUrl'] ?? '');
                $providerPayload = json_encode($res['raw'] ?? []);
                if ($providerOrderId === '' || $providerAuthToken === '') throw new Exception('BillDesk did not return an authentication token.');
                $checkout = [
                    'mode' => 'billdesk',
                    'provider' => 'billdesk',
                    'providerOrderId' => $providerOrderId,
                    'bdOrderId' => $res['bdOrderId'] ?? '',
                    'authToken' => $providerAuthToken,
                    'merchantId' => $settings['merchantId'],
                    'sdkBase' => $settings['sdkBase'],
                    'merchantLogo' => $settings['merchantLogo'],
                    'childWindow' => (bool)$settings['childWindow'],
                    'retryCount' => (int)$settings['retryCount'],
                    'redirectUrl' => $providerRedirectUrl,
                    'providerMode' => $settings['mode'],
                    'amountDisplay' => $amount,
                    'currency' => $currency
                ];
            }
        } catch (Throwable $e) {
            oxyfitFailPaymentOrder($db, $orderRow, 'Gateway initiation failed: ' . $e->getMessage());
            jsonError('Unable to start ' . ucfirst($provider) . ' checkout: ' . $e->getMessage(), 502);
        }

        try {
            $db->prepare("UPDATE payment_orders SET providerOrderId = ?, providerAuthToken = ?, providerRedirectUrl = ?, providerPayload = ?, updatedAt = ? WHERE id = ?")
                ->execute([
                    $providerOrderId !== '' ? $providerOrderId : null,
                    $providerAuthToken !== '' ? $providerAuthToken : null,
                    $providerRedirectUrl !== '' ? $providerRedirectUrl : null,
                    $providerPayload !== '' ? $providerPayload : null,
                    date('c'),
                    $localOrderId
                ]);
        } catch (Throwable $e) {
            oxyfitFailPaymentOrder($db, $orderRow, 'Could not persist gateway order: ' . $e->getMessage());
            jsonError('Could not store payment order details.', 500);
        }

        jsonResponse(array_merge([
            'success' => true,
            'status' => 'pending',
            'orderId' => $localOrderId,
            'amountDisplay' => $amount,
            'currency' => $currency,
            'returnUrl' => $returnUrl
        ], $checkout));
    }

    if ($path === '/member/payments/verify' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $orderId = trim((string)($body['orderId'] ?? ''));
        if ($orderId === '') jsonError('Payment order ID is required.');

        $order = oxyfitGetPaymentOrder($db, $orderId);
        if (!$order) jsonError('Payment order not found.', 404);

        $isOwner = ($order['userId'] ?? '') !== '' && $order['userId'] === ($user['id'] ?? '');
        $isManager = isRootUser($user) || isTenantAdmin($user['role'] ?? '');
        if (!$isOwner && !$isManager) {
            jsonError('403 Forbidden. You cannot access this payment order.', 403);
        }

        if (($order['status'] ?? '') === 'paid') {
            jsonResponse([
                'success' => true,
                'status' => 'paid',
                'orderId' => $orderId,
                'invoiceId' => $order['recordedInvoiceId'] ?? ($order['invoiceId'] ?? ''),
                'message' => 'Payment already verified and recorded.'
            ]);
        }

        $txnRef = trim((string)($body['transactionRef'] ?? ''));
        $customerUpi = trim((string)($body['customerUpi'] ?? ''));
        $provider = strtolower((string)($order['provider'] ?? ''));

        // --- UPI manual order: attach UTR / reference to confirm ---
        if ($provider === 'upi') {
            $utr = $txnRef !== '' ? $txnRef : trim((string)($order['transactionRef'] ?? ''));
            if ($utr === '') {
                if ($customerUpi !== '') {
                    $db->prepare("UPDATE payment_orders SET customerUpi = ?, updatedAt = ? WHERE id = ?")
                        ->execute([$customerUpi, date('c'), $orderId]);
                }
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'orderId' => $orderId,
                    'message' => 'Waiting for UPI payment confirmation. Submit the UPI reference / UTR after paying.'
                ]);
            }
            try {
                $instId = $order['institutionId'] ?? ($user['institutionId'] ?? 'inst_default');
                $branchId = $order['branchId'] ?? 'HQ';
                $studentId = $order['studentId'] ?? '';
                $invoiceId = ($order['invoiceId'] ?? '') !== '' ? $order['invoiceId'] : generateInvoiceNo($studentId, $branchId, $instId);
                $res = recordFeePaymentTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'studentId' => $studentId,
                    'studentName' => $order['studentName'] ?? '',
                    'feeType' => 'tuition',
                    'category' => 'UPI Transfer',
                    'origAmount' => $order['orderAmount'],
                    'discount' => $order['discount'],
                    'finalPaid' => $order['finalPaid'],
                    'paymentMethod' => 'UPI',
                    'transactionRef' => $utr,
                    'date' => date('Y-m-d'),
                    'invoiceId' => $invoiceId,
                    'referenceKey' => "txn:{$instId}:{$utr}",
                    'notes' => 'UPI payment verified by member (order ' . $orderId . ', VPA ' . ($order['upiId'] ?? '') . ').',
                    'status' => 'Paid',
                    'createdBy' => $user['username'] ?? 'member'
                ], $user);
                $recordedInvoice = $res['invoiceId'] ?? $invoiceId;
                $db->prepare("UPDATE payment_orders SET status = 'paid', verifiedAt = ?, recordedInvoiceId = ?, transactionRef = ?, customerUpi = CASE WHEN ? != '' THEN ? ELSE customerUpi END, updatedAt = ? WHERE id = ?")
                    ->execute([date('c'), $recordedInvoice, $utr, $customerUpi, $customerUpi, date('c'), $orderId]);
                logAudit('financials', 'payment_recorded', 'financials', $recordedInvoice,
                    "UPI payment verified for order {$orderId} (UTR {$utr}).", [], $user, $instId);
                jsonResponse([
                    'success' => true,
                    'status' => 'paid',
                    'orderId' => $orderId,
                    'invoiceId' => $recordedInvoice,
                    'transactionRef' => $utr,
                    'message' => "UPI payment recorded cleanly (Receipt #{$recordedInvoice})."
                ]);
            } catch (Exception $e) {
                jsonError($e->getMessage(), 400);
            }
        }

        // --- Gateway order: verify server-side with the provider ---
        $settings = getPaymentGatewaySettings($db);
        if (strtolower((string)$settings['provider']) !== $provider || !$settings['providerReady']) {
            jsonError('Payment gateway is not configured for this order. Please contact the administrator.', 400);
        }

        $verified = null;
        try {
            if ($provider === 'razorpay') {
                $paymentId = trim((string)($body['razorpayPaymentId'] ?? ($body['transactionId'] ?? '')));
                if ($paymentId !== '') {
                    $v = razorpayVerifyPayment($paymentId, $settings);
                    if (!empty($v['orderId']) && !empty($order['providerOrderId']) && $v['orderId'] !== $order['providerOrderId']) {
                        jsonError('Payment does not belong to this order.', 400);
                    }
                    $verified = $v;
                } else {
                    $verified = razorpayVerifyOrderPayments((string)$order['providerOrderId'], $settings);
                }
            } elseif ($provider === 'stripe') {
                $verified = stripeRetrieveSession((string)$order['providerOrderId'], $settings);
            } elseif ($provider === 'cashfree') {
                $verified = cashfreeGetOrder((string)$order['providerOrderId'], $settings);
            } elseif ($provider === 'billdesk') {
                $verified = billdeskVerifyTransactionStatus((string)$order['providerOrderId'], $settings);
            } else {
                jsonError('Unsupported payment provider.', 400);
            }
        } catch (Throwable $e) {
            jsonError('Unable to verify payment with ' . ucfirst($provider) . ': ' . $e->getMessage(), 502);
        }

        $vStatus = strtolower((string)($verified['status'] ?? 'pending'));
        if ($vStatus === 'succeeded') {
            try {
                $verifiedTxnId = trim((string)($verified['transactionId'] ?? ''));
                if ($verifiedTxnId !== '') {
                    $db->prepare("UPDATE payment_orders SET providerTransactionId = ?, updatedAt = ? WHERE id = ?")
                        ->execute([$verifiedTxnId, date('c'), $orderId]);
                    $order['providerTransactionId'] = $verifiedTxnId;
                }
                $res = oxyfitCompletePaymentOrder($db, $order, $verified, $user);
                $invoiceId = $res['invoiceId'] ?? '';
                jsonResponse([
                    'success' => true,
                    'status' => 'paid',
                    'orderId' => $orderId,
                    'invoiceId' => $invoiceId,
                    'alreadyRecorded' => !empty($res['alreadyRecorded']),
                    'message' => "Payment verified and recorded cleanly (Receipt #{$invoiceId})."
                ]);
            } catch (Throwable $e) {
                jsonError($e->getMessage(), 400);
            }
        }
        if ($vStatus === 'failed') {
            $reason = trim((string)($verified['description'] ?? ($verified['authStatus'] ?? 'Payment failed')));
            oxyfitFailPaymentOrder($db, $order, $reason !== '' ? $reason : 'Payment failed');
            jsonResponse([
                'success' => true,
                'status' => 'failed',
                'orderId' => $orderId,
                'message' => 'Payment was not completed.' . ($reason !== '' ? ' ' . $reason : '')
            ]);
        }
        jsonResponse([
            'success' => true,
            'status' => 'pending',
            'orderId' => $orderId,
            'message' => 'Payment is still pending. Please complete it in the gateway window.'
        ]);
    }
}

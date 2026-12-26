<?php
// Support Tickets, Candidate/Member Portal, Root Payment Gateway & Tenant Bank Details Routes

require_once __DIR__ . '/../../includes/services/payments.php';
require_once __DIR__ . '/../../includes/services/partial_payments.php';


/**
 * Resolve a member portal user's linked student, institution, branch and contact details.
 */
function oxyfitResolveMemberPayer(PDO $db, array $user): array {
    $instId = $user['institutionId'] ?? 'inst_default';
    $linkedId = trim((string)($user['linkedStudentId'] ?? ''));
    $student = null;
    // Only the explicitly linked student record is trusted; never infer ownership by email or staff id.
    if ($linkedId !== '') {
        $sStmt = $db->prepare("SELECT id, studentId, name, branchId, email, phone FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
        $sStmt->execute([$linkedId, $linkedId, $instId]);
        $student = $sStmt->fetch() ?: null;
    }
    $branchId = $student['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
    $studentName = $student['name'] ?? ($user['name'] ?? $user['username'] ?? 'Member');
    $email = trim((string)($student['email'] ?? ($user['email'] ?? '')));
    $phone = trim((string)($student['phone'] ?? ($user['phone'] ?? '')));
    return [
        'institutionId' => $instId,
        'branchId' => $branchId,
        'studentId' => (string)($student['studentId'] ?? ''),
        'studentName' => $studentName,
        'customerEmail' => $email,
        'customerPhone' => $phone,
        'linked' => (bool)$student
    ];
}

function oxyfitRequireMemberPortalUser(array $user, string $actionLabel = 'access this feature'): void {
    if (!isMemberPortalRole($user['role'] ?? '')) {
        jsonError('403 Forbidden. Member portal access is restricted to member accounts.', 403);
    }
    oxyfitAssertMemberApprovalActive($user, $actionLabel);
}

function oxyfitRequireLinkedMemberPayer(array $payer): void {
    if (empty($payer['linked']) || trim((string)($payer['studentId'] ?? '')) === '') {
        jsonError('Your member account is not linked to an active student membership record. Please contact the administration.', 403);
    }
}

/**
 * Load the institution payment profile (bank, UPI branding and instructions).
 */
function oxyfitLoadInstitutionPaymentInfo(PDO $db, string $instId): array {
    try {
        $stmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, bankTransferEnabled, netBankingEnabled, paymentInstructions FROM institutions WHERE id = ?");
        $stmt->execute([$instId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        // Older schema without independent payment-method toggles: fall back gracefully.
        $stmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, paymentInstructions FROM institutions WHERE id = ?");
        $stmt->execute([$instId]);
        $row = $stmt->fetch();
    }
    if (!$row) {
        $row = ['id' => $instId, 'name' => 'OxyFit', 'logoUrl' => '', 'upiEnabled' => 1];
    }
    $row['upiEnabled'] = !array_key_exists('upiEnabled', $row) || ((int)$row['upiEnabled']) === 1 ? 1 : 0;
    $row['bankTransferEnabled'] = !array_key_exists('bankTransferEnabled', $row) || ((int)$row['bankTransferEnabled']) === 1 ? 1 : 0;
    $row['netBankingEnabled'] = !array_key_exists('netBankingEnabled', $row) || ((int)$row['netBankingEnabled']) === 1 ? 1 : 0;
    return $row;
}

function oxyfitAssertMemberApprovalActive(array $user, string $actionLabel = 'use this feature'): void {
    if (oxyfitIsPendingMember($user)) {
        jsonError('Your member account is pending approval by a manager or receptionist. You cannot ' . $actionLabel . ' until your registration is approved.', 403);
    }
    if (oxyfitIsRejectedMember($user)) {
        jsonError('Your member registration was rejected. Please contact the administration regarding ' . $actionLabel . '.', 403);
    }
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
            if ($isMember) {
                oxyfitAssertMemberApprovalActive($user, 'access support tickets');
            }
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
                $params[] = trim((string)($user['linkedStudentId'] ?? ''));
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
            if ($isMember) {
                oxyfitAssertMemberApprovalActive($user, 'create support tickets');
            }
            $body = getJsonBody();
            // Every ticket submission requires support:create (or member portal / root / tenant admin).
            // The selfReport flag only binds the ticket to the caller's own identity; it never grants permission.
            if (!$isMember && !isRootUser($user) && !isTenantAdmin($user['role'] ?? '') && !hasPermission($user, 'support', 'create')) {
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
            $branchId = $user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId);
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
                // Self-report path: only the explicit selfReport flag routes a ticket to the caller's
                // own identity. The caller cannot attach arbitrary relatedId / impersonate another
                // user through this path; category text alone never grants that behaviour.
                $isSelfBugReport = !empty($body['selfReport']);
                if ($isSelfBugReport) {
                    $resolvedUserId = $user['id'] ?? '';
                    $resolvedStudentId = null;
                    $resolvedName = $user['name'] ?? ($user['username'] ?? 'Staff');
                    $resolvedRole = normalizeRoleKey($user['role'] ?? 'staff');
                    $branchId = $user['branchId'] ?? $branchId;
                    $relatedId = '';
                } elseif ($relatedId === '') {
                    jsonError('Please select a valid Candidate/Student or Staff member from the list.', 400);
                } else {
                    $foundValid = false;
                if ($relatedType === 'student' || $relatedType === '') {
                    $stStmt = $db->prepare("SELECT id, studentId, name, branchId FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ? LIMIT 1");
                    $stStmt->execute([$relatedId, $relatedId, $instId]);
                    if ($stRow = $stStmt->fetch()) {
                        assertBranchAccess($user, $stRow['branchId'], $instId);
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
                        assertBranchAccess($user, $uRow['branchId'], $instId);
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
            jsonError('403 Forbidden. Only managers and administrators can escalate support tickets.', 403);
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
            jsonError('Ticket is already at the highest escalation level.', 400);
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
                jsonError('403 Forbidden. You do not have permission to view platform payment gateway settings.', 403);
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

    // 3. Tenant-Admin Bank & UPI Payment Details (organisation + optional branch override)
    if ($path === '/tenant/bank-details') {
        require_once __DIR__ . '/../../includes/services/branch_payments.php';
        if ($method === 'GET') {
            $user = requireAuth();
            $instId = (isRootUser($user) && !empty($_GET['institutionId'])) ? trim($_GET['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $branchId = trim((string)($_GET['branchId'] ?? ''));
            $effective = oxyfitResolveEffectivePaymentConfig($db, $instId, $branchId !== '' ? $branchId : null);
            $orgDefaults = oxyfitInstitutionPaymentDefaults($db, $instId);
            jsonResponse([
                'success' => true,
                'bankDetails' => $effective,
                'organisationDefaults' => $orgDefaults,
                'scope' => ($branchId !== '' ? 'branch' : 'organisation'),
                'branchId' => $branchId !== '' ? $branchId : null,
            ]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            if (!isRootUser($user) && !isTenantAdmin($user['role'])) {
                jsonError('403 Forbidden. Only an Administrator can configure bank payment details.', 403);
            }
            $body = getJsonBody();
            $instId = (isRootUser($user) && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $branchId = trim((string)($body['branchId'] ?? ''));
            $revertBranch = !empty($body['revertToOrganisation']);

            // Branch-level override (or revert to organisation defaults)
            if ($branchId !== '' && strcasecmp($branchId, 'all') !== 0) {
                try {
                    $saved = oxyfitSaveBranchPaymentOverride($db, $instId, $branchId, $body, $revertBranch);
                } catch (InvalidArgumentException $ex) {
                    jsonError($ex->getMessage(), 400);
                }
                logAudit('settings', $revertBranch ? 'branch_payment_reverted' : 'branch_payment_updated', 'branch', $branchId, ($revertBranch ? 'Reverted' : 'Updated') . " branch payment details for {$branchId} ({$instId}).", ['overrides' => $saved['overrides'] ?? []], $user, $instId, $branchId);
                jsonResponse(['success' => true, 'bankDetails' => $saved, 'message' => $revertBranch ? 'Branch payment details reverted to organisation defaults.' : 'Branch bank & UPI payment details saved.']);
            }

            if (!empty($body['upiId'])) {
                $vpaCheck = oxyfitValidateUpiVpa((string)$body['upiId']);
                if (!$vpaCheck['ok']) {
                    jsonError($vpaCheck['error'], 400);
                }
                $body['upiId'] = $vpaCheck['vpa'];
            }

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
            foreach (['upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'] as $toggleCol) {
                if (array_key_exists($toggleCol, $body)) {
                    $sets[] = "{$toggleCol} = ?";
                    $params[] = filter_var($body[$toggleCol], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true ? 1 : 0;
                }
            }
            if (empty($sets)) {
                jsonError('No payment fields provided to update.', 400);
            }
            $sets[] = "updatedAt = ?";
            $params[] = date('c');
            $params[] = $instId;
            $db->prepare("UPDATE institutions SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
            logAudit('settings', 'bank_details_updated', 'institution', $instId, "Updated organisation payment bank/UPI details for tenant {$instId}.", [], $user, $instId);
            $effective = oxyfitResolveEffectivePaymentConfig($db, $instId, null);
            jsonResponse(['success' => true, 'bankDetails' => $effective, 'message' => 'Organisation bank & UPI payment details saved.']);
        }
    }

    // 4. Member / Candidate / Student Portal Live Read-Only Snapshot + Online/Bank Fee Payment
    if ($path === '/member/overview' && $method === 'GET') {
        $user = requireAuth();
        if (!isMemberPortalRole($user['role'] ?? '')) {
            jsonError('403 Forbidden. Member portal access is restricted to member accounts.', 403);
        }
        $instId = $user['institutionId'] ?? 'inst_default';
        $linkedId = trim((string)($user['linkedStudentId'] ?? ''));
        $isPendingApproval = oxyfitIsPendingMember($user);
        $isRejectedApproval = oxyfitIsRejectedMember($user);
        $isApprovalRestricted = $isPendingApproval || $isRejectedApproval;
        $approvalStatus = strtolower(trim((string)($user['approvalStatus'] ?? 'approved'))) ?: 'approved';

        $student = null;
        // Ownership is only via the explicit account link; never match another student by email.
        if ($linkedId !== '') {
            $sStmt = $db->prepare("SELECT id, institutionId, studentId, name, belt, branchId, accountStatus, joinDate, matHours, monthlyFee, membershipPlan, avatar FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
            $sStmt->execute([$linkedId, $linkedId, $instId]);
            $student = $sStmt->fetch() ?: null;
        }

        $invoices = [];
        $attendanceCount = 0;
        $dues = null;
        if ($student && !$isApprovalRestricted) {
            $fStmt = $db->prepare("SELECT id, invoiceId, date, feeType, category, amount, discount, finalPaid, paymentMethod, transactionRef, status, branchId, studentName, studentId, taxLabel, taxId, taxRate, taxableAmount, taxAmount, createdAt FROM financials WHERE studentId = ? AND institutionId = ? ORDER BY createdAt DESC LIMIT 50");
            $fStmt->execute([$student['studentId'], $instId]);
            $invoices = $fStmt->fetchAll();

            $aStmt = $db->prepare("SELECT COUNT(*) FROM attendance WHERE studentId = ? AND institutionId = ? AND status = 'present'");
            $aStmt->execute([$student['studentId'], $instId]);
            $attendanceCount = (int)$aStmt->fetchColumn();

            // Server-computed fee status / dynamic payable amount (single source of truth).
            $dues = oxyfitMemberDues($db, $student, $instId);
            $activePartial = oxyfitActivePartialApproval($db, $instId, (string)$student['studentId']);
            $lastReq = $db->prepare("SELECT * FROM partial_payment_requests WHERE institutionId = ? AND studentId = ? ORDER BY createdAt DESC LIMIT 1");
            $lastReq->execute([$instId, $student['studentId']]);
            $lastReqRow = $lastReq->fetch(PDO::FETCH_ASSOC);
            $dues['partialApproval'] = $activePartial ? oxyfitPartialRequestRow($activePartial) : null;
            $dues['partialRequest'] = $lastReqRow ? oxyfitPartialRequestRow($lastReqRow) : null;
        }

        $instInfo = oxyfitLoadInstitutionPaymentInfo($db, $instId);
        $mBranchForPay = $student['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        require_once __DIR__ . '/../../includes/services/branch_payments.php';
        $effectivePay = oxyfitResolveEffectivePaymentConfig($db, $instId, $mBranchForPay);

        $gwSettings = getPaymentGatewaySettings($db);

        $tickets = [];
        if (!$isApprovalRestricted) {
            $tStmt = $db->prepare("SELECT * FROM support_tickets WHERE institutionId = ? AND (userId = ? OR (studentId IS NOT NULL AND studentId = ?)) ORDER BY createdAt DESC LIMIT 50");
            $tStmt->execute([$instId, $user['id'], $student['studentId'] ?? ($linkedId ?: '')]);
            $tickets = $tStmt->fetchAll();
        }

        $attendanceLogs = [];
        if ($student && !$isApprovalRestricted) {
            $alStmt = $db->prepare("SELECT id, date, time, status, branchId, notes FROM attendance WHERE studentId = ? AND institutionId = ? ORDER BY date DESC, time DESC LIMIT 30");
            $alStmt->execute([$student['studentId'], $instId]);
            $attendanceLogs = $alStmt->fetchAll();
        }

        $mBranch = $student['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $schStmt = $db->prepare("SELECT id, branchId, dayOfWeek, startTime, endTime, sessionTitle, programFocus, instructorName FROM training_schedules WHERE institutionId = ? AND isActive = 1 AND (branchId = 'all' OR branchId = ?) ORDER BY sortOrder ASC, startTime ASC");
        $schStmt->execute([$instId, $mBranch]);
        $schedules = $schStmt->fetchAll();

        $platformBrand = function_exists('getPublicBrandingPayload') ? getPublicBrandingPayload($db) : ['appTitle' => 'OxyFit', 'logoUrl' => ''];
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
                'monthlyFee' => (float)($student['monthlyFee'] ?? oxyfitDefaultMonthlyFee($instId)),
                'accountStatus' => $student['accountStatus'] ?? ($user['status'] ?? 'active'),
                'joinDate' => $student['joinDate'] ?? ($user['joiningDate'] ?? ''),
                'attendanceDays' => $attendanceCount,
                'avatar' => ($student['avatar'] ?? '') ?: ($user['avatar'] ?? 'assets/user.jpg'),
                'approvalStatus' => $approvalStatus,
                'isPendingApproval' => $isPendingApproval,
                'isRejectedApproval' => $isRejectedApproval,
                'approvalMessage' => $isPendingApproval
                    ? 'Your member account is pending approval by a manager or receptionist.'
                    : ($isRejectedApproval ? 'Your member registration was rejected. Please contact the administration.' : '')
            ],
            'approvalStatus' => $approvalStatus,
            'isPendingApproval' => $isPendingApproval,
            'isRejectedApproval' => $isRejectedApproval,
            'invoices' => $invoices,
            'dues' => $dues,
            'platformName' => $platformBrand['appTitle'] ?? 'OxyFit',
            'platformLogo' => $platformBrand['logoUrl'] ?? '',
            'attendanceLogs' => $attendanceLogs,
            'schedules' => $schedules,
            'bankDetails' => [
                'bankName' => $effectivePay['bankName'] ?? '',
                'bankAccountName' => $effectivePay['bankAccountName'] ?? '',
                'bankAccountNumber' => $effectivePay['bankAccountNumber'] ?? '',
                'bankIfsc' => $effectivePay['bankIfsc'] ?? '',
                'upiId' => $effectivePay['upiId'] ?? '',
                'upiPayeeName' => $effectivePay['upiPayeeName'] ?? '',
                'upiBrandName' => $effectivePay['upiBrandName'] ?? '',
                'upiLogoUrl' => $effectivePay['upiLogoUrl'] ?? '',
                'upiBranchLabel' => $effectivePay['upiBranchLabel'] ?? '',
                'upiEnabled' => !empty($effectivePay['upiEnabled']),
                'bankTransferEnabled' => !empty($effectivePay['bankTransferEnabled']),
                'netBankingEnabled' => !empty($effectivePay['netBankingEnabled']),
                'paymentInstructions' => $effectivePay['paymentInstructions'] ?? '',
                'source' => $effectivePay['source'] ?? 'organisation',
                'inherited' => !empty($effectivePay['inherited']),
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
        oxyfitRequireMemberPortalUser($user, 'make online payments');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $amount = round((float)($body['amount'] ?? 0), 2);
        $mode = strtolower(trim((string)($body['paymentMode'] ?? 'bank_transfer')));
        $txnRef = trim((string)($body['transactionRef'] ?? ''));
        $customerUpi = trim((string)($body['customerUpi'] ?? ''));

        if ($amount <= 0) jsonError('Payment amount must be greater than zero.');
        if (!in_array($mode, ['gateway', 'bank_transfer', 'upi', 'netbanking'], true)) {
            jsonError('Unsupported payment mode. Use gateway, upi, netbanking or bank_transfer.', 400);
        }

        if ($mode === 'gateway') {
            $gwSettingsLegacy = getPaymentGatewaySettings($db);
            if (!$gwSettingsLegacy['enabled'] || $gwSettingsLegacy['keyId'] === '') {
                jsonError('Online payment gateway is not enabled. Please use tenant Bank/UPI details.', 400);
            }
            if ($txnRef === '') {
                $txnRef = 'GW-' . strtoupper(bin2hex(random_bytes(5)));
            }
        } elseif ($mode !== 'upi' && $txnRef === '') {
            jsonError($mode === 'netbanking'
                ? 'Net Banking transaction reference (UTR) is required to submit this payment.'
                : 'Transaction / UTR Reference is required for bank transfer.');
        }

        $payer = oxyfitResolveMemberPayer($db, $user);
        oxyfitRequireLinkedMemberPayer($payer);
        $instId = $payer['institutionId'];
        $partialApproval = oxyfitAssertMemberPayAmount($db, $user, $payer, $amount);

        if ($mode !== 'gateway') {
            $instInfo = oxyfitLoadInstitutionPaymentInfo($db, $instId);
            if ($mode === 'upi' && ((int)($instInfo['upiEnabled'] ?? 1)) !== 1) {
                jsonError('UPI payments are currently disabled for this institution.', 400);
            }
            if ($mode === 'bank_transfer' && ((int)($instInfo['bankTransferEnabled'] ?? 1)) !== 1) {
                jsonError('Bank transfer payments are currently disabled for this institution.', 400);
            }
            if ($mode === 'netbanking' && ((int)($instInfo['netBankingEnabled'] ?? 1)) !== 1) {
                jsonError('Net Banking payments are currently disabled for this institution.', 400);
            }
            if ($txnRef !== '') {
                $dupOrder = $db->prepare("SELECT id FROM payment_orders WHERE institutionId = ? AND transactionRef = ? AND provider IN ('upi','bank_transfer','netbanking') LIMIT 1");
                $dupOrder->execute([$instId, $txnRef]);
                $dupFin = $db->prepare("SELECT id FROM financials WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
                $dupFin->execute([$instId, "txn:{$instId}:{$txnRef}"]);
                if ($dupOrder->fetchColumn() || $dupFin->fetchColumn()) {
                    jsonError('This transaction reference / UTR has already been submitted.', 400);
                }
            }
        }

        $categoryMap = [
            'gateway' => 'Online Gateway Payment',
            'upi' => 'UPI Transfer',
            'bank_transfer' => 'Bank Transfer',
            'netbanking' => 'Net Banking'
        ];
        $methodMap = [
            'gateway' => 'Online Gateway',
            'upi' => 'UPI',
            'bank_transfer' => 'Bank Transfer',
            'netbanking' => 'Net Banking'
        ];

        try {
            // Members cannot self-confirm payments: create a pending order for admin/manager verification.
            $orderId = 'ord_' . bin2hex(random_bytes(8));
            oxyfitCreatePaymentOrder($db, [
                'id' => $orderId,
                'institutionId' => $instId,
                'branchId' => $payer['branchId'],
                'userId' => $user['id'] ?? null,
                'studentId' => $payer['studentId'],
                'studentName' => $payer['studentName'],
                'provider' => $mode,
                'providerMode' => 'manual',
                'orderMode' => $mode,
                'orderAmount' => $amount,
                'discount' => 0,
                'finalPaid' => $amount,
                'paymentMethod' => $methodMap[$mode],
                'currency' => 'INR',
                'transactionRef' => $txnRef !== '' ? $txnRef : null,
                'customerUpi' => $customerUpi !== '' ? $customerUpi : null,
                'partialApprovalId' => $partialApproval['id'] ?? null,
                'createdBy' => $user['username'] ?? 'member'
            ]);
            logAudit('financials', 'payment_order_created', 'payment_orders', $orderId,
                "Member submitted {$mode} payment of {$amount} (pending verification).", [], $user, $instId, $payer['branchId']);

            jsonResponse([
                'success' => true,
                'status' => 'pending',
                'mode' => $mode,
                'orderId' => $orderId,
                'transactionRef' => $txnRef,
                'message' => 'Payment submitted — awaiting verification by the administration.'
            ]);
        } catch (Throwable $e) {
            error_log('Member pay-online order creation failed: ' . $e->getMessage());
            jsonError('Could not submit payment right now. Please try again.', 500);
        }
    }

    if ($path === '/member/payments/initiate' && $method === 'POST') {
        $user = requireAuth();
        oxyfitRequireMemberPortalUser($user, 'make online payments');
        $brand = function_exists('getPublicBrandingPayload') ? getPublicBrandingPayload($db) : ['appTitle' => 'OxyFit', 'logoUrl' => ''];
        $body = getJsonBody();
        $amount = round((float)($body['amount'] ?? 0), 2);
        $mode = strtolower(trim((string)($body['paymentMode'] ?? 'upi')));
        $txnRef = trim((string)($body['transactionRef'] ?? ''));
        $customerUpi = trim((string)($body['customerUpi'] ?? ''));

        if ($amount <= 0) jsonError('Payment amount must be greater than zero.');
        if (!in_array($mode, ['upi', 'bank_transfer', 'netbanking', 'gateway'], true)) {
            jsonError('Unsupported payment mode. Use upi, netbanking, bank_transfer or gateway.', 400);
        }

        $payer = oxyfitResolveMemberPayer($db, $user);
        oxyfitRequireLinkedMemberPayer($payer);
        $instId = $payer['institutionId'];
        $partialApproval = oxyfitAssertMemberPayAmount($db, $user, $payer, $amount);

        // --- Manual Bank Transfer: UTR / Transaction reference is mandatory (pending admin verification) ---
        if ($mode === 'bank_transfer') {
            $instBt = oxyfitLoadInstitutionPaymentInfo($db, $instId);
            if (((int)($instBt['bankTransferEnabled'] ?? 1)) !== 1) {
                jsonError('Bank transfer payments are currently disabled for this institution.', 400);
            }
            if ($txnRef === '') {
                jsonError('Transaction / UTR Reference is required for bank transfer.', 400);
            }
            // Reject duplicate UTRs across pending manual orders and already-recorded transactions.
            $dupOrder = $db->prepare("SELECT id FROM payment_orders WHERE institutionId = ? AND transactionRef = ? AND provider IN ('upi','bank_transfer','netbanking') LIMIT 1");
            $dupOrder->execute([$instId, $txnRef]);
            $dupFin = $db->prepare("SELECT id FROM financials WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
            $dupFin->execute([$instId, "txn:{$instId}:{$txnRef}"]);
            if ($dupOrder->fetchColumn() || $dupFin->fetchColumn()) {
                jsonError('This transaction reference / UTR has already been submitted.', 400);
            }
            try {
                // Members cannot self-confirm: create a pending order for admin/manager verification.
                $orderId = 'ord_' . bin2hex(random_bytes(8));
                oxyfitCreatePaymentOrder($db, [
                    'id' => $orderId,
                    'institutionId' => $instId,
                    'branchId' => $payer['branchId'],
                    'userId' => $user['id'] ?? null,
                    'studentId' => $payer['studentId'],
                    'studentName' => $payer['studentName'],
                    'provider' => 'bank_transfer',
                    'providerMode' => 'manual',
                    'orderMode' => 'bank_transfer',
                    'orderAmount' => $amount,
                    'discount' => 0,
                    'finalPaid' => $amount,
                    'paymentMethod' => 'Bank Transfer',
                    'currency' => 'INR',
                    'transactionRef' => $txnRef,
                    'customerUpi' => $customerUpi !== '' ? $customerUpi : null,
                    'partialApprovalId' => $partialApproval['id'] ?? null,
                'createdBy' => $user['username'] ?? 'member'
                ]);
                logAudit('financials', 'payment_order_created', 'payment_orders', $orderId,
                    "Member submitted bank transfer of {$amount} (UTR {$txnRef}, pending verification).", [], $user, $instId, $payer['branchId']);
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'mode' => 'bank_transfer',
                    'orderId' => $orderId,
                    'transactionRef' => $txnRef,
                    'message' => 'Bank transfer submitted — awaiting verification by the administration.'
                ]);
            } catch (Throwable $e) {
                error_log('Member bank transfer order creation failed: ' . $e->getMessage());
                jsonError('Could not submit bank transfer right now. Please try again.', 500);
            }
        }

        // --- Manual Net Banking: UTR / Transaction reference is mandatory (pending admin verification) ---
        if ($mode === 'netbanking') {
            $instNb = oxyfitLoadInstitutionPaymentInfo($db, $instId);
            if (((int)($instNb['netBankingEnabled'] ?? 1)) !== 1) {
                jsonError('Net Banking payments are currently disabled for this institution.', 400);
            }
            if ($txnRef === '') {
                jsonError('Net Banking transaction reference (UTR) is required to submit this payment.', 400);
            }
            $dupOrder = $db->prepare("SELECT id FROM payment_orders WHERE institutionId = ? AND transactionRef = ? AND provider IN ('upi','bank_transfer','netbanking') LIMIT 1");
            $dupOrder->execute([$instId, $txnRef]);
            $dupFin = $db->prepare("SELECT id FROM financials WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
            $dupFin->execute([$instId, "txn:{$instId}:{$txnRef}"]);
            if ($dupOrder->fetchColumn() || $dupFin->fetchColumn()) {
                jsonError('This transaction reference / UTR has already been submitted.', 400);
            }
            try {
                // Members cannot self-confirm: create a pending order for admin/manager verification.
                $orderId = 'ord_' . bin2hex(random_bytes(8));
                oxyfitCreatePaymentOrder($db, [
                    'id' => $orderId,
                    'institutionId' => $instId,
                    'branchId' => $payer['branchId'],
                    'userId' => $user['id'] ?? null,
                    'studentId' => $payer['studentId'],
                    'studentName' => $payer['studentName'],
                    'provider' => 'netbanking',
                    'providerMode' => 'manual',
                    'orderMode' => 'netbanking',
                    'orderAmount' => $amount,
                    'discount' => 0,
                    'finalPaid' => $amount,
                    'paymentMethod' => 'Net Banking',
                    'currency' => 'INR',
                    'transactionRef' => $txnRef,
                    'customerUpi' => $customerUpi !== '' ? $customerUpi : null,
                    'partialApprovalId' => $partialApproval['id'] ?? null,
                'createdBy' => $user['username'] ?? 'member'
                ]);
                logAudit('financials', 'payment_order_created', 'payment_orders', $orderId,
                    "Member submitted net banking payment of {$amount} (UTR {$txnRef}, pending verification).", [], $user, $instId, $payer['branchId']);
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'mode' => 'netbanking',
                    'orderId' => $orderId,
                    'transactionRef' => $txnRef,
                    'message' => 'Net Banking payment submitted — awaiting verification by the administration.'
                ]);
            } catch (Throwable $e) {
                error_log('Member net banking order creation failed: ' . $e->getMessage());
                jsonError('Could not submit net banking payment right now. Please try again.', 500);
            }
        }

        // --- UPI: generate dynamic UPI payload + pending order ---
        if ($mode === 'upi') {
            require_once __DIR__ . '/../../includes/services/branch_payments.php';
            $inst = oxyfitResolveEffectivePaymentConfig($db, $instId, $payer['branchId'] ?? null);
            $upiId = trim((string)($inst['upiId'] ?? ''));
            if ($upiId === '') {
                jsonError('UPI ID (VPA) is not configured for this institution yet. Please use bank transfer.', 400);
            }
            $vpaOk = oxyfitValidateUpiVpa($upiId);
            if (!$vpaOk['ok']) {
                jsonError('Configured UPI ID is invalid. Please contact the administration.', 400);
            }
            $upiId = $vpaOk['vpa'];
            if (empty($inst['upiEnabled'])) {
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
                    'partialApprovalId' => $partialApproval['id'] ?? null,
                'createdBy' => $user['username'] ?? 'member'
                ]);
            } catch (Throwable $e) {
                error_log('UPI order creation failed: ' . $e->getMessage());
                jsonError('Could not create UPI payment order. Please try again.', 500);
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
                'platformName' => $brand['appTitle'] ?? 'OxyFit',
                'platformLogo' => $brand['logoUrl'] ?? '',
                'upiPayloadUrl' => $payloadUrl,
                'statusUrl' => '/api/member/payments/status?orderId=' . rawurlencode($orderId),
                'instructions' => $inst['paymentInstructions'] ?? '',
                'transactionRef' => $order['transactionRef'] ?? '',
                'message' => 'UPI payment request created. Complete the payment in your UPI app — status is confirmed by the server.'
            ]);
        }

        // --- Online Payment Gateway (Razorpay / Stripe / Cashfree / BillDesk) ---
        $settings = getPaymentGatewaySettings($db);
        if (!$settings['enabled']) {
            jsonError('Online payment gateway is not enabled. Please use UPI or bank transfer.', 400);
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
                'partialApprovalId' => $partialApproval['id'] ?? null,
                'createdBy' => $user['username'] ?? 'member'
            ]);
        } catch (Throwable $e) {
            error_log('Gateway order creation failed: ' . $e->getMessage());
            jsonError('Could not create payment order. Please try again.', 500);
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
            error_log('Gateway initiation failed: ' . $e->getMessage());
            try {
                oxyfitFailPaymentOrder($db, $orderRow, 'Gateway initiation failed.');
            } catch (Throwable $ignore) {
                error_log('Failed to mark gateway order failed: ' . $ignore->getMessage());
            }
            jsonError('Unable to start ' . ucfirst($provider) . ' checkout. Please try again.', 502);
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
            error_log('Gateway order persistence failed: ' . $e->getMessage());
            try {
                oxyfitFailPaymentOrder($db, $orderRow, 'Could not persist gateway order.');
            } catch (Throwable $ignore) {
                error_log('Failed to mark gateway order failed: ' . $ignore->getMessage());
            }
            jsonError('Could not store payment order details. Please try again.', 500);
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

    // Read-only, server-authoritative payment status (used for "Pay Now" polling).
    // Never trusts app-return / redirect parameters; state only changes via gateway webhook/verify or admin approval.
    if ($path === '/member/payments/status' && $method === 'GET') {
        $user = requireAuth();
        $orderId = trim((string)($_GET['orderId'] ?? ''));
        if ($orderId === '') jsonError('Payment order ID is required.');
        $order = oxyfitGetPaymentOrder($db, $orderId);
        if (!$order) jsonError('Payment order not found.', 404);

        $isRoot = isRootUser($user);
        $userInst = (string)($user['institutionId'] ?? 'inst_default');
        $orderInst = (string)($order['institutionId'] ?? 'inst_default');
        if (!$isRoot && $orderInst !== $userInst) {
            jsonError('403 Forbidden. You cannot access this payment order.', 403);
        }
        $isOwner = ($order['userId'] ?? '') !== '' && $order['userId'] === ($user['id'] ?? '');
        $isManager = $isRoot || (
            $orderInst === $userInst &&
            (isTenantAdmin($user['role'] ?? '') || supportTicketIsTenantWideManager($user)) &&
            hasPermission($user, 'financials', 'manage')
        );
        if (!$isOwner && !$isManager) {
            jsonError('403 Forbidden. You cannot access this payment order.', 403);
        }

        $order = oxyfitExpireStalePaymentOrder($db, $order);
        $status = strtolower((string)($order['status'] ?? 'pending')) ?: 'pending';
        $isVerified = $status === 'paid';
        $stage = oxyfitPaymentOrderStage($order);
        jsonResponse([
            'stage' => $stage,
            'memberConfirmedAt' => (string)($order['memberConfirmedAt'] ?? ''),
            'expiresAt' => (string)($order['expiresAt'] ?? ''),
            'createdAt' => (string)($order['createdAt'] ?? ''),
            'success' => true,
            'orderId' => $orderId,
            'status' => $status,
            'isVerified' => $isVerified,
            'invoiceId' => $isVerified ? (string)($order['recordedInvoiceId'] ?? ($order['invoiceId'] ?? '')) : '',
            'amount' => (float)($order['orderAmount'] ?? 0),
            'currency' => (string)($order['currency'] ?? 'INR'),
            'transactionRef' => (string)($order['transactionRef'] ?? ''),
            'failureReason' => (string)($order['failureReason'] ?? ''),
            'verifiedAt' => (string)($order['verifiedAt'] ?? ''),
            'provider' => (string)($order['provider'] ?? ''),
            'providerMode' => (string)($order['providerMode'] ?? ''),
            'orderMode' => (string)($order['orderMode'] ?? ''),
            'message' => $isVerified
                ? 'Payment verified and recorded.'
                : ($status === 'failed'
                    ? 'Payment failed' . (($order['failureReason'] ?? '') !== '' ? ': ' . $order['failureReason'] : '.')
                    : ($status === 'expired'
                        ? 'Payment request expired. Please start a new payment.'
                        : ($stage === 'verifying'
                            ? 'Payment received for verification — your receipt is issued once the administration confirms it.'
                            : 'Waiting for payment. Complete it in your UPI app, then tap "I have paid".')))
        ]);
    }

    if ($path === '/member/payments/verify' && $method === 'POST') {
        $user = requireAuth();
        if (normalizeRoleKey($user['role'] ?? '') === 'member') {
            oxyfitAssertMemberApprovalActive($user, 'submit payment confirmation');
        }
        $body = getJsonBody();
        $orderId = trim((string)($body['orderId'] ?? ''));
        if ($orderId === '') jsonError('Payment order ID is required.');

        $order = oxyfitGetPaymentOrder($db, $orderId);
        if (!$order) jsonError('Payment order not found.', 404);

        // Institution scoping: never allow cross-tenant order access.
        $isRoot = isRootUser($user);
        $userInst = (string)($user['institutionId'] ?? 'inst_default');
        $orderInst = (string)($order['institutionId'] ?? 'inst_default');
        if (!$isRoot && $orderInst !== $userInst) {
            jsonError('403 Forbidden. You cannot access this payment order.', 403);
        }

        $isOwner = ($order['userId'] ?? '') !== '' && $order['userId'] === ($user['id'] ?? '');
        $isManager = $isRoot || (
            $orderInst === $userInst &&
            (isTenantAdmin($user['role'] ?? '') || supportTicketIsTenantWideManager($user)) &&
            hasPermission($user, 'financials', 'manage')
        );
        if (!$isOwner && !$isManager) {
            jsonError('403 Forbidden. You cannot access this payment order.', 403);
        }

        $order = oxyfitExpireStalePaymentOrder($db, $order);
        if (($order['status'] ?? '') === 'paid') {
            jsonResponse([
                'success' => true,
                'status' => 'paid',
                'orderId' => $orderId,
                'invoiceId' => $order['recordedInvoiceId'] ?? ($order['invoiceId'] ?? ''),
                'message' => 'Payment already verified and recorded.'
            ]);
        }
        if (in_array((string)($order['status'] ?? ''), ['failed', 'expired'], true)) {
            jsonError('This payment order is no longer pending and cannot be updated. Please start a new payment.', 409);
        }

        $txnRef = trim((string)($body['transactionRef'] ?? ''));
        $customerUpi = trim((string)($body['customerUpi'] ?? ''));
        $provider = strtolower((string)($order['provider'] ?? ''));

        // --- Manual orders (UPI / bank transfer / net banking): attach UTR / reference, stay pending until admin approval ---
        if (in_array($provider, ['upi', 'bank_transfer', 'netbanking'], true)) {
            $providerLabel = $provider === 'upi' ? 'UPI' : ($provider === 'netbanking' ? 'Net Banking' : 'Bank transfer');
            $utr = $txnRef !== '' ? $txnRef : trim((string)($order['transactionRef'] ?? ''));
            if ($utr !== '') {
                // Reject a UTR that is already attached to another order or already recorded as a transaction.
                $dupOrder = $db->prepare("SELECT id FROM payment_orders WHERE institutionId = ? AND transactionRef = ? AND id != ? AND provider IN ('upi','bank_transfer','netbanking') LIMIT 1");
                $dupOrder->execute([$orderInst, $utr, $orderId]);
                $dupFin = $db->prepare("SELECT id FROM financials WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
                $dupFin->execute([$orderInst, "txn:{$orderInst}:{$utr}"]);
                if ($dupOrder->fetchColumn() || $dupFin->fetchColumn()) {
                    jsonError('This transaction reference / UTR has already been submitted.', 400);
                }
            }
            if ($utr === '' && $customerUpi === '' && $provider === 'upi') {
                $db->prepare("UPDATE payment_orders SET memberConfirmedAt = COALESCE(memberConfirmedAt, ?), updatedAt = ? WHERE id = ? AND status = 'pending'")
                    ->execute([date('c'), date('c'), $orderId]);
                logAudit('financials', 'payment_order_submitted', 'payment_orders', $orderId,
                    "Member confirmed UPI payment for order {$orderId} (pending verification).", [], $user, $orderInst, $order['branchId'] ?? null);
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'stage' => 'verifying',
                    'orderId' => $orderId,
                    'message' => 'Thanks! Your UPI payment is now with the administration for verification.'
                ]);
            }
            if ($utr === '' && $customerUpi === '') {
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'orderId' => $orderId,
                    'message' => $provider === 'upi'
                        ? 'Waiting for UPI payment confirmation. Submit the UPI reference / UTR after paying.'
                        : ($provider === 'netbanking'
                            ? 'Waiting for Net Banking confirmation. Submit the transaction / UTR reference.'
                            : 'Waiting for bank transfer details. Submit the transaction / UTR reference.')
                ]);
            }
            try {
                $db->prepare("UPDATE payment_orders SET transactionRef = CASE WHEN ? != '' THEN ? ELSE transactionRef END, customerUpi = CASE WHEN ? != '' THEN ? ELSE customerUpi END, memberConfirmedAt = COALESCE(memberConfirmedAt, ?), updatedAt = ? WHERE id = ? AND status = 'pending'")
                    ->execute([$utr, $utr, $customerUpi, $customerUpi, date('c'), date('c'), $orderId]);
                logAudit('financials', 'payment_order_submitted', 'payment_orders', $orderId,
                    "Member submitted {$provider} reference " . ($utr !== '' ? $utr : '(none)') . " for order {$orderId} (pending verification).", [], $user, $orderInst, $order['branchId'] ?? null);
                jsonResponse([
                    'success' => true,
                    'status' => 'pending',
                    'orderId' => $orderId,
                    'transactionRef' => $utr,
                    'message' => $providerLabel . ' payment details submitted — awaiting verification by the administration.'
                ]);
            } catch (Throwable $e) {
                error_log('Member payment reference submission failed: ' . $e->getMessage());
                jsonError('Could not submit payment details right now. Please try again.', 500);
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
                $storedProviderOrder = trim((string)($order['providerOrderId'] ?? ''));
                if ($storedProviderOrder === '') {
                    jsonError('Payment order is missing its gateway reference. Please contact the administrator.', 400);
                }
                if ($paymentId !== '') {
                    $v = razorpayVerifyPayment($paymentId, $settings);
                    $verifiedOrderId = trim((string)($v['orderId'] ?? ''));
                    if ($verifiedOrderId === '' || $verifiedOrderId !== $storedProviderOrder) {
                        jsonError('Payment does not belong to this order.', 400);
                    }
                    $verified = $v;
                } else {
                    $v = razorpayVerifyOrderPayments($storedProviderOrder, $settings);
                    $verifiedOrderId = trim((string)($v['orderId'] ?? ''));
                    if ($verifiedOrderId !== '' && $verifiedOrderId !== $storedProviderOrder) {
                        jsonError('Payment does not belong to this order.', 400);
                    }
                    $verified = $v;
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
            error_log('Gateway verification failed: ' . $e->getMessage());
            jsonError('Unable to verify payment with ' . ucfirst($provider) . '. Please try again later.', 502);
        }

        $vStatus = strtolower((string)($verified['status'] ?? 'pending'));
        if ($vStatus === 'succeeded') {
            try {
                $verifiedTxnId = trim((string)($verified['transactionId'] ?? ''));
                if ($verifiedTxnId === '') {
                    throw new RuntimeException('Gateway verification did not return a transaction id.');
                }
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
                error_log('Gateway payment recording failed: ' . $e->getMessage());
                jsonError('Could not record this payment. Please contact the administrator.', 400);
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

    // ========================================================================
    // Admin / Manager: Payment Order Queue & Manual Verification
    // ========================================================================

    if ($path === '/admin/payment-orders' && $method === 'GET') {
        $user = requirePermission('financials', 'view');
        if (!$db) jsonError('Database unavailable.', 503);

        $params = [];
        $whereClauses = [];
        $isRoot = isRootUser($user);

        if ($isRoot) {
            $instFilter = trim((string)($_GET['institutionId'] ?? ''));
            if ($instFilter !== '' && $instFilter !== 'all') {
                $whereClauses[] = 'institutionId = ?';
                $params[] = $instFilter;
            }
        } else {
            $scope = buildScopeWhere($user, '', $params, $_GET['branch'] ?? ($_GET['branchId'] ?? 'all'));
            if ($scope !== '') $whereClauses[] = $scope;
        }

        $statusFilter = strtolower(trim((string)($_GET['status'] ?? 'pending')));
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            if (!in_array($statusFilter, ['pending', 'paid', 'failed', 'expired'], true)) {
                jsonError('Invalid status filter. Use pending, paid, failed, expired or all.', 400);
            }
            $whereClauses[] = 'status = ?';
            $params[] = $statusFilter;
        }

        $providerFilter = strtolower(trim((string)($_GET['provider'] ?? 'manual')));
        if ($providerFilter !== '' && $providerFilter !== 'all') {
            if (!in_array($providerFilter, ['manual', 'upi', 'bank_transfer', 'netbanking', 'gateway', 'razorpay', 'stripe', 'cashfree', 'billdesk'], true)) {
                jsonError('Invalid provider filter.', 400);
            }
            if ($providerFilter === 'manual') {
                $whereClauses[] = "provider IN ('upi','bank_transfer','netbanking')";
            } elseif ($providerFilter === 'gateway') {
                $whereClauses[] = "provider IN ('razorpay','stripe','cashfree','billdesk','gateway')";
            } else {
                $whereClauses[] = 'provider = ?';
                $params[] = $providerFilter;
            }
        }

        $whereSql = $whereClauses ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';
        try {
            $stmt = $db->prepare("SELECT id, institutionId, branchId, userId, studentId, studentName, invoiceId, provider, providerMode, orderMode, orderAmount, discount, finalPaid, paymentMethod, upiId, transactionRef, customerUpi, status, currency, failureReason, expiresAt, verifiedAt, recordedInvoiceId, memberConfirmedAt, partialApprovalId, createdBy, createdAt, updatedAt FROM payment_orders {$whereSql} ORDER BY createdAt DESC LIMIT 500");
            $stmt->execute($params);
            $orders = array_map(function ($o) use ($db) {
                $o = oxyfitExpireStalePaymentOrder($db, $o);
                $o['stage'] = oxyfitPaymentOrderStage($o);
                return $o;
            }, $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (Throwable $e) {
            error_log('Payment order listing failed: ' . $e->getMessage());
            jsonError('Could not load payment orders. Please try again.', 500);
        }

        jsonResponse(['success' => true, 'orders' => $orders]);
    }

    // Member + transaction context for a payment verification record. Used by the queue rows
    // to open the real member profile with the matching fee receipt highlighted. Enforces the
    // same financials/students permissions plus tenant and branch scope as the queue itself.
    if ($path === '/admin/payment-orders/context' && $method === 'GET') {
        $user = requirePermission('financials', 'view');
        requirePermission('students', 'view');
        if (!$db) jsonError('Database unavailable.', 503);

        $kind = strtolower(trim((string)($_GET['type'] ?? 'order')));
        $id = trim((string)($_GET['id'] ?? ''));
        if (!in_array($kind, ['order', 'partial'], true)) {
            jsonError('Invalid record type. Use order or partial.', 400);
        }
        if ($id === '') jsonError('Payment reference is required.', 400);

        $record = null;
        if ($kind === 'order') {
            $st = $db->prepare("SELECT * FROM payment_orders WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $record = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } else {
            $st = $db->prepare("SELECT * FROM partial_payment_requests WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $rawPartial = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($rawPartial) {
                $recInstRaw = (string)($rawPartial['institutionId'] ?? 'inst_default');
                $record = oxyfitPartialRequestRow($rawPartial);
                $record['institutionId'] = $recInstRaw;
            }
        }
        if (!$record) jsonError('Payment record not found.', 404);

        $recInst = (string)($record['institutionId'] ?? 'inst_default');
        if (!isRootUser($user) && $recInst !== (string)($user['institutionId'] ?? '')) {
            jsonError('403 Forbidden. Cross-institution data access denied.', 403);
        }
        assertBranchAccess($user, $record['branchId'] ?? null, $recInst);

        $studentKey = trim((string)($record['studentId'] ?? ''));
        $student = null;
        if ($studentKey !== '') {
            $sStmt = $db->prepare("SELECT * FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
            $sStmt->execute([$recInst, $studentKey, $studentKey]);
            $student = $sStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($student) assertBranchAccess($user, $student['branchId'] ?? null, $recInst);
        }

        $invoices = [];
        $highlightInvoiceId = '';
        if ($student) {
            $fStmt = $db->prepare("SELECT * FROM financials WHERE institutionId = ? AND studentId = ? ORDER BY createdAt DESC, date DESC LIMIT 100");
            $fStmt->execute([$recInst, $student['studentId']]);
            $invoices = $fStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($kind === 'order') {
            $candidates = array_values(array_filter([
                (string)($record['recordedInvoiceId'] ?? ''),
                (string)($record['invoiceId'] ?? ''),
                (string)($record['transactionRef'] ?? ''),
            ], fn($v) => $v !== ''));
            foreach ($invoices as $inv) {
                $invKeys = [(string)($inv['id'] ?? ''), (string)($inv['invoiceId'] ?? ''), (string)($inv['transactionRef'] ?? '')];
                if (array_intersect($candidates, array_filter($invKeys, fn($v) => $v !== ''))) {
                    $highlightInvoiceId = (string)($inv['id'] ?? $inv['invoiceId'] ?? '');
                    break;
                }
            }
            if ($highlightInvoiceId === '' && $candidates) {
                foreach ($candidates as $cand) {
                    $fq = $db->prepare("SELECT * FROM financials WHERE institutionId = ? AND (id = ? OR invoiceId = ? OR transactionRef = ?) LIMIT 1");
                    $fq->execute([$recInst, $cand, $cand, $cand]);
                    $found = $fq->fetch(PDO::FETCH_ASSOC);
                    if ($found) {
                        $invoices[] = $found;
                        $highlightInvoiceId = (string)($found['id'] ?? $found['invoiceId'] ?? '');
                        break;
                    }
                }
            }
        }

        $context = [
            'success' => true,
            'type' => $kind,
            'order' => $kind === 'order' ? $record : null,
            'partial' => $kind === 'partial' ? $record : null,
            'student' => $student,
            'invoices' => $invoices,
            'highlightInvoiceId' => $highlightInvoiceId,
            'branchId' => $record['branchId'] ?? null,
        ];
        jsonResponse($context);
    }

    if ($path === '/admin/payment-orders/verify' && $method === 'POST') {
        // Manual payment confirmation is a privileged action.
        $user = requirePermission('financials', 'manage');
        if (!$db) jsonError('Database unavailable.', 503);

        $body = getJsonBody();
        $orderId = trim((string)($body['orderId'] ?? ''));
        $action = strtolower(trim((string)($body['action'] ?? 'approve')));
        $reason = trim((string)($body['reason'] ?? ''));
        if ($orderId === '') jsonError('Payment order ID is required.', 400);
        if (!in_array($action, ['approve', 'reject'], true)) {
            jsonError('Invalid action. Use approve or reject.', 400);
        }

        $order = oxyfitGetPaymentOrder($db, $orderId);
        if (!$order) jsonError('Payment order not found.', 404);

        $isRoot = isRootUser($user);
        $userInst = (string)($user['institutionId'] ?? 'inst_default');
        $orderInst = (string)($order['institutionId'] ?? 'inst_default');
        if (!$isRoot && $orderInst !== $userInst) {
            jsonError('403 Forbidden. Cross-institution payment order access denied.', 403);
        }
        if (!in_array(strtolower((string)($order['provider'] ?? '')), ['upi', 'bank_transfer', 'netbanking'], true)) {
            jsonError('Only manual UPI, bank transfer or net banking payment orders can be verified here.', 400);
        }
        // Branch-scoped managers may only act on orders within their allowed branches.
        assertBranchAccess($user, $order['branchId'] ?? null, $orderInst);

        if (($order['status'] ?? '') === 'paid') {
            jsonResponse([
                'success' => true,
                'status' => 'paid',
                'orderId' => $orderId,
                'invoiceId' => $order['recordedInvoiceId'] ?? ($order['invoiceId'] ?? ''),
                'alreadyRecorded' => true,
                'message' => 'Payment order was already verified and recorded.'
            ]);
        }

        if ($action === 'reject') {
            if (($order['status'] ?? '') === 'failed') {
                jsonResponse([
                    'success' => true,
                    'status' => 'failed',
                    'orderId' => $orderId,
                    'message' => 'Payment order was already rejected.'
                ]);
            }
            $rejectReason = $reason !== '' ? $reason : 'Rejected by administrator';
            try {
                oxyfitFailPaymentOrder($db, $order, $rejectReason);
                logAudit('financials', 'payment_order_rejected', 'payment_orders', $orderId,
                    "Manual payment order {$orderId} rejected: {$rejectReason}", [], $user, $orderInst, $order['branchId'] ?? null);
            } catch (Throwable $e) {
                error_log('Payment order rejection failed: ' . $e->getMessage());
                jsonError('Could not reject this payment order. Please try again.', 500);
            }
            jsonResponse([
                'success' => true,
                'status' => 'failed',
                'orderId' => $orderId,
                'message' => 'Payment order rejected.'
            ]);
        }

        if (($order['status'] ?? '') === 'failed' || ($order['status'] ?? '') === 'expired') {
            jsonError('This payment order is no longer pending and cannot be approved.', 400);
        }

        $utr = trim((string)($body['transactionRef'] ?? ''));
        if ($utr === '') $utr = trim((string)($order['transactionRef'] ?? ''));
        $provider = strtolower((string)$order['provider']);
        if ($utr === '' && $provider !== 'upi') {
            jsonError('A transaction reference / UTR is required before approving this payment.', 400);
        }
        $referenceKey = $utr !== '' ? "txn:{$orderInst}:{$utr}" : "order:{$orderInst}:{$orderId}";

        $paymentMethod = $provider === 'upi' ? 'UPI' : ($provider === 'netbanking' ? 'Net Banking' : 'Bank Transfer');
        $category = $provider === 'upi' ? 'UPI Transfer' : ($provider === 'netbanking' ? 'Net Banking' : 'Bank Transfer');
        $actorName = $user['username'] ?? ($user['name'] ?? 'admin');

        try {
            $result = dbRunInTransaction(function (PDO $tx) use ($orderId, $orderInst, $utr, $referenceKey, $paymentMethod, $category, $actorName, $user, $reason) {
                // Re-read inside the transaction so concurrent approvals cannot double-record.
                $fresh = oxyfitGetPaymentOrder($tx, $orderId);
                if (!$fresh) {
                    throw new RuntimeException('Payment order disappeared during approval.');
                }
                if (($fresh['status'] ?? '') === 'paid') {
                    return [
                        'alreadyRecorded' => true,
                        'invoiceId' => $fresh['recordedInvoiceId'] ?? ($fresh['invoiceId'] ?? ''),
                        'transactionRef' => $fresh['transactionRef'] ?? $utr
                    ];
                }
                if (($fresh['status'] ?? '') !== 'pending') {
                    throw new RuntimeException('Payment order is not pending.');
                }

                $branchId = $fresh['branchId'] ?? oxyfitResolveDefaultBranchId($tx, $orderInst);
                $studentId = $fresh['studentId'] ?? '';
                $invoiceId = ($fresh['invoiceId'] ?? '') !== '' ? $fresh['invoiceId'] : generateInvoiceNo($studentId, $branchId, $orderInst);
                $notes = "Manual {$paymentMethod} payment approved by {$actorName} (order {$orderId})"
                    . ($reason !== '' ? ". Note: {$reason}" : '.');
                $res = recordFeePaymentTransaction([
                    'institutionId' => $orderInst,
                    'branchId' => $branchId,
                    'studentId' => $studentId,
                    'studentName' => $fresh['studentName'] ?? '',
                    'feeType' => 'tuition',
                    'category' => $category,
                    'origAmount' => $fresh['orderAmount'],
                    'discount' => $fresh['discount'],
                    'finalPaid' => $fresh['finalPaid'],
                    'paymentMethod' => $paymentMethod,
                    'transactionRef' => $utr,
                    'date' => date('Y-m-d'),
                    'invoiceId' => $invoiceId,
                    'referenceKey' => $referenceKey,
                    'notes' => $notes,
                    'status' => 'Paid',
                    'createdBy' => $actorName
                ], $user);
                $recordedInvoice = $res['invoiceId'] ?? $invoiceId;

                $upd = $tx->prepare("UPDATE payment_orders SET status = 'paid', verifiedAt = ?, recordedInvoiceId = ?, transactionRef = ?, updatedAt = ? WHERE id = ? AND status = 'pending'");
                $upd->execute([date('c'), $recordedInvoice, $utr !== '' ? $utr : null, date('c'), $orderId]);
                if ($upd->rowCount() < 1) {
                    throw new RuntimeException('Payment order changed state during approval.');
                }
                logAudit('financials', 'payment_recorded', 'financials', $recordedInvoice,
                    "Manual {$paymentMethod} payment verified for order {$orderId}" . ($utr !== '' ? " (UTR {$utr})." : ' (no UTR; confirmed against bank statement).'), [], $user, $orderInst, $branchId);
                return [
                    'alreadyRecorded' => false,
                    'invoiceId' => $recordedInvoice,
                    'transactionRef' => $utr
                ];
            });
        } catch (Throwable $e) {
            error_log('Manual payment approval failed: ' . $e->getMessage());
            $eMsg = $e->getMessage();
            // Concurrent state change: the order was paid/rejected/expired while approving.
            if (stripos($eMsg, 'not pending') !== false || stripos($eMsg, 'changed state') !== false || stripos($eMsg, 'disappeared') !== false) {
                jsonError('This payment order is no longer pending and could not be approved. Refresh and try again.', 409);
            }
            $msg = strpos($eMsg, 'Duplicate') !== false || strpos($eMsg, 'already exists') !== false || strpos($eMsg, 'already been') !== false
                ? 'This transaction reference / UTR has already been recorded.'
                : 'Could not record this payment. Please check the details and try again.';
            jsonError($msg, 400);
        }

        jsonResponse([
            'success' => true,
            'status' => 'paid',
            'orderId' => $orderId,
            'invoiceId' => $result['invoiceId'] ?? '',
            'transactionRef' => $result['transactionRef'] ?? $utr,
            'alreadyRecorded' => !empty($result['alreadyRecorded']),
            'message' => !empty($result['alreadyRecorded'])
                ? 'Payment order was already verified and recorded.'
                : 'Payment verified and recorded cleanly (Receipt #' . ($result['invoiceId'] ?? '') . ').'
        ]);
    }

    // Partial payments: members request, admins / managers approve.
    if ($path === '/member/partial-payment' && $method === 'POST') {
        $user = requireAuth();
        oxyfitRequireMemberPortalUser($user, 'request a partial payment');
        $body = getJsonBody();
        $amount = round((float)($body['amount'] ?? 0), 2);
        $reason = mb_substr(trim(strip_tags((string)($body['reason'] ?? ''))), 0, 500);
        if ($amount <= 0) jsonError('Enter the amount you would like to pay.', 400);
        if ($reason === '') jsonError('Please add a short reason for the partial payment.', 400);
        $payer = oxyfitResolveMemberPayer($db, $user);
        oxyfitRequireLinkedMemberPayer($payer);
        $instId = $payer['institutionId'];
        $studentId = (string)($payer['studentId'] ?? '');
        if ($studentId === '') jsonError('Your membership record could not be found.', 404);
        $open = $db->prepare("SELECT id FROM partial_payment_requests WHERE institutionId = ? AND studentId = ? AND status = 'requested' LIMIT 1");
        $open->execute([$instId, $studentId]);
        if ($open->fetchColumn()) jsonError('You already have a partial payment request awaiting review.', 409);
        $id = 'ppr_' . bin2hex(random_bytes(8));
        $now = date('c');
        $db->prepare("INSERT INTO partial_payment_requests (id, institutionId, branchId, studentId, studentName, userId, requestedAmount, approvedAmount, reason, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, 'requested', ?, ?)")
            ->execute([$id, $instId, $payer['branchId'], $studentId, $payer['studentName'], $user['id'] ?? null, $amount, $reason, $now, $now]);
        logAudit('financials', 'partial_payment_requested', 'partial_payment_requests', $id,
            "Member requested a partial payment of {$amount}.", [], $user, $instId, $payer['branchId']);
        jsonResponse(['success' => true, 'id' => $id, 'status' => 'requested', 'message' => 'Request sent. You can pay the approved amount once an administrator or manager approves it.']);
    }

    if ($path === '/admin/partial-payments' && $method === 'GET') {
        $user = requirePermission('financials', 'view');
        if (!oxyfitCanApprovePartialPayments($user)) jsonError('403 Forbidden. Only administrators and managers can review partial payments.', 403);
        $params = [];
        $where = [];
        if (!isRootUser($user)) {
            $scope = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            if ($scope !== '') $where[] = $scope;
        }
        $statusFilter = strtolower(trim((string)($_GET['status'] ?? 'requested')));
        if ($statusFilter !== 'all') {
            if (!in_array($statusFilter, ['requested', 'approved', 'rejected', 'expired', 'revoked'], true)) jsonError('Invalid status filter.', 400);
            $where[] = 'status = ?';
            $params[] = $statusFilter;
        }
        $sql = 'SELECT * FROM partial_payment_requests' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY createdAt DESC LIMIT 300';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        jsonResponse(['success' => true, 'requests' => array_map('oxyfitPartialRequestRow', $stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }

    if ($path === '/admin/partial-payments/decide' && $method === 'POST') {
        $user = requirePermission('financials', 'edit');
        if (!oxyfitCanApprovePartialPayments($user)) jsonError('403 Forbidden. Only administrators and managers can approve partial payments.', 403);
        $body = getJsonBody();
        $decision = strtolower(trim((string)($body['decision'] ?? '')));
        if (!in_array($decision, ['approve', 'reject', 'revoke', 'grant'], true)) jsonError('Invalid decision. Use approve, reject, revoke or grant.', 400);
        $note = mb_substr(trim(strip_tags((string)($body['note'] ?? ''))), 0, 500);
        $now = date('c');
        $actorName = $user['name'] ?? ($user['username'] ?? 'staff');
        $instUser = (string)($user['institutionId'] ?? 'inst_default');

        if ($decision === 'grant') {
            $studentId = trim((string)($body['studentId'] ?? ''));
            $approvedAmount = round((float)($body['approvedAmount'] ?? 0), 2);
            if ($studentId === '' || $approvedAmount <= 0) jsonError('Member and approved amount are required.', 400);
            $st = $db->prepare("SELECT studentId, name, branchId, institutionId FROM students WHERE institutionId = ? AND studentId = ? LIMIT 1");
            $st->execute([$instUser, $studentId]);
            $stu = $st->fetch(PDO::FETCH_ASSOC);
            if (!$stu) jsonError('Member not found.', 404);
            assertBranchAccess($user, $stu['branchId'] ?? null, $instUser);
            $db->prepare("UPDATE partial_payment_requests SET status = 'revoked', updatedAt = ? WHERE institutionId = ? AND studentId = ? AND status IN ('approved', 'requested')")
                ->execute([$now, $instUser, $studentId]);
            $id = 'ppr_' . bin2hex(random_bytes(8));
            $db->prepare("INSERT INTO partial_payment_requests (id, institutionId, branchId, studentId, studentName, requestedAmount, approvedAmount, reason, status, decidedBy, decidedByName, decidedRole, decisionNote, decidedAt, expiresAt, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $instUser, $stu['branchId'], $studentId, $stu['name'], $approvedAmount, $approvedAmount, 'Granted by staff', $user['id'] ?? null, $actorName, $user['role'] ?? '', $note, $now, date('c', strtotime('+' . OXYFIT_PARTIAL_APPROVAL_DAYS . ' days')), $now, $now]);
            logAudit('financials', 'partial_payment_granted', 'partial_payment_requests', $id,
                "Partial payment of {$approvedAmount} granted for {$studentId}.", [], $user, $instUser, $stu['branchId'] ?? null);
            jsonResponse(['success' => true, 'id' => $id, 'status' => 'approved', 'message' => 'Partial payment approved for ' . OXYFIT_PARTIAL_APPROVAL_DAYS . ' days.']);
        }

        $id = trim((string)($body['id'] ?? ''));
        if ($id === '') jsonError('Request ID is required.', 400);
        $rq = $db->prepare("SELECT * FROM partial_payment_requests WHERE id = ? LIMIT 1");
        $rq->execute([$id]);
        $row = $rq->fetch(PDO::FETCH_ASSOC);
        if (!$row || (!isRootUser($user) && $row['institutionId'] !== $instUser)) jsonError('Request not found.', 404);
        assertBranchAccess($user, $row['branchId'] ?? null, $row['institutionId']);

        if ($decision === 'revoke') {
            if ($row['status'] !== 'approved') jsonError('Only approved requests can be revoked.', 409);
            $db->prepare("UPDATE partial_payment_requests SET status = 'revoked', decisionNote = ?, updatedAt = ? WHERE id = ?")->execute([$note, $now, $id]);
            logAudit('financials', 'partial_payment_revoked', 'partial_payment_requests', $id, "Partial payment approval revoked.", [], $user, $row['institutionId'], $row['branchId'] ?? null);
            jsonResponse(['success' => true, 'status' => 'revoked', 'message' => 'Approval revoked.']);
        }
        if ($row['status'] !== 'requested') jsonError('This request has already been decided.', 409);
        if ($decision === 'reject') {
            $db->prepare("UPDATE partial_payment_requests SET status = 'rejected', decidedBy = ?, decidedByName = ?, decidedRole = ?, decisionNote = ?, decidedAt = ?, updatedAt = ? WHERE id = ? AND status = 'requested'")
                ->execute([$user['id'] ?? null, $actorName, $user['role'] ?? '', $note, $now, $now, $id]);
            logAudit('financials', 'partial_payment_rejected', 'partial_payment_requests', $id, "Partial payment request rejected.", [], $user, $row['institutionId'], $row['branchId'] ?? null);
            jsonResponse(['success' => true, 'status' => 'rejected', 'message' => 'Request rejected.']);
        }
        $approvedAmount = round((float)($body['approvedAmount'] ?? $row['requestedAmount']), 2);
        if ($approvedAmount <= 0) jsonError('Approved amount must be greater than zero.', 400);
        $db->prepare("UPDATE partial_payment_requests SET status = 'approved', approvedAmount = ?, decidedBy = ?, decidedByName = ?, decidedRole = ?, decisionNote = ?, decidedAt = ?, expiresAt = ?, updatedAt = ? WHERE id = ? AND status = 'requested'")
            ->execute([$approvedAmount, $user['id'] ?? null, $actorName, $user['role'] ?? '', $note, $now, date('c', strtotime('+' . OXYFIT_PARTIAL_APPROVAL_DAYS . ' days')), $now, $id]);
        logAudit('financials', 'partial_payment_approved', 'partial_payment_requests', $id,
            "Partial payment of {$approvedAmount} approved for {$row['studentId']}.", [], $user, $row['institutionId'], $row['branchId'] ?? null);
        jsonResponse(['success' => true, 'status' => 'approved', 'message' => 'Partial payment approved for ' . OXYFIT_PARTIAL_APPROVAL_DAYS . ' days.']);
    }

    // 2. Root-only Bug Tracker (central store; non-root users only ever see their own reports)
    if ($path === '/bug-reports') {
        if ($method === 'POST') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            if (isRootUser($user)) {
                jsonError('Bug reports are reviewed in the Bug Tracker.', 403);
            }
            $isMember = isMemberPortalRole($user['role'] ?? '');
            if ($isMember) {
                oxyfitAssertMemberApprovalActive($user, 'submit bug reports');
            }
            $body = getJsonBody();
            $subject = trim((string)($body['subject'] ?? ''));
            $description = trim((string)($body['description'] ?? ''));
            $bugTypeRaw = trim((string)($body['bugType'] ?? ($body['category'] ?? 'Other')));
            if (stripos($bugTypeRaw, 'Bug Report:') === 0) {
                $bugTypeRaw = trim(substr($bugTypeRaw, strlen('Bug Report:')));
            }
            $bugType = $bugTypeRaw !== '' ? $bugTypeRaw : 'Other';
            $priorityRaw = strtolower(trim((string)($body['priority'] ?? 'normal')));
            $priority = in_array($priorityRaw, ['low', 'normal', 'high', 'urgent'], true) ? $priorityRaw : 'normal';

            if ($subject === '' || $description === '') {
                jsonError('Bug subject and description are required.');
            }
            if (mb_strlen($subject) > 255) {
                $subject = mb_substr($subject, 0, 255);
            }

            $screenshot = (string)($body['screenshot'] ?? '');
            if ($screenshot !== '') {
                $shotCheck = validateUploadedFileData($screenshot, 5242880, ['image/jpeg', 'image/png', 'image/webp']);
                if (!$shotCheck['valid']) {
                    jsonError($shotCheck['error'] ?? 'Invalid screenshot file.', 400);
                }
            }

            $trunc = static function ($v, $max) {
                $v = trim((string)($v ?? ''));
                return $v === '' ? null : (function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max));
            };
            $errorInfo = $trunc($body['errorInfo'] ?? '', 8000);
            $pageUrl = $trunc($body['pageUrl'] ?? '', 2000);
            $userAgent = $trunc($body['userAgent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''), 1000);
            if ($userAgent === null) {
                $userAgent = $trunc($_SERVER['HTTP_USER_AGENT'] ?? '', 1000);
            }

            $id = generateUuid('bug');
            $now = date('c');
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = $user['activeBranchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
            $reporterName = $user['name'] ?? ($user['username'] ?? '');
            $reporterEmail = $user['email'] ?? '';
            $reporterRole = normalizeRoleKey($user['role'] ?? '');
            $reporterPhone = $user['phone'] ?? '';

            $stmt = $db->prepare("INSERT INTO bug_reports (id, institutionId, branchId, userId, reporterName, reporterEmail, reporterRole, reporterPhone, subject, description, bugType, priority, errorInfo, pageUrl, userAgent, screenshot, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)");
            $stmt->execute([
                $id, $instId, $branchId, $user['id'] ?? null, $reporterName, $reporterEmail, $reporterRole, $reporterPhone,
                $subject, $description, $bugType, $priority, $errorInfo, $pageUrl, $userAgent, $screenshot !== '' ? $screenshot : null,
                $now, $now
            ]);

            logAudit('bug_tracker', 'bug_report_created', 'bug_report', $id,
                "Bug report '{$subject}' submitted by {$reporterName} ({$reporterRole}).",
                ['priority' => $priority, 'bugType' => $bugType], $user, $instId, $branchId);

            $fetch = $db->prepare("SELECT * FROM bug_reports WHERE id = ? LIMIT 1");
            $fetch->execute([$id]);
            $row = $fetch->fetch();
            jsonResponse([
                'success' => true,
                'id' => $id,
                'reportId' => $id,
                'ticketId' => $id,
                'report' => $row ?: null,
                'message' => 'Bug report submitted. Thank you for helping us improve OxyFit.'
            ], 201);
        }

        if ($method === 'GET') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            $isRoot = isRootUser($user);
            $isMember = isMemberPortalRole($user['role'] ?? '');
            if ($isMember) {
                oxyfitAssertMemberApprovalActive($user, 'access bug reports');
            }
            $statusFilter = trim((string)($_GET['status'] ?? 'all'));
            $statusesAllowed = ['open', 'in_progress', 'resolved', 'closed'];

            if ($isRoot) {
                $where = "1=1";
                $params = [];
                if (!empty($_GET['institutionId']) && $_GET['institutionId'] !== 'all') {
                    $where .= " AND institutionId = ?";
                    $params[] = trim((string)$_GET['institutionId']);
                }
                if ($statusFilter !== '' && $statusFilter !== 'all' && in_array($statusFilter, $statusesAllowed, true)) {
                    $where .= " AND status = ?";
                    $params[] = $statusFilter;
                }
                $stmt = $db->prepare("SELECT * FROM bug_reports WHERE {$where} ORDER BY createdAt DESC LIMIT 500");
                $stmt->execute($params);
                $reports = $stmt->fetchAll();

                $counts = ['open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0, 'total' => 0];
                $cStmt = $db->query("SELECT status, COUNT(*) AS c FROM bug_reports GROUP BY status");
                foreach (($cStmt ? $cStmt->fetchAll() : []) as $cRow) {
                    $st = (string)($cRow['status'] ?? '');
                    if (isset($counts[$st])) {
                        $counts[$st] = (int)$cRow['c'];
                    }
                    $counts['total'] += (int)$cRow['c'];
                }
                jsonResponse(['success' => true, 'reports' => $reports, 'stats' => $counts, 'scope' => 'all']);
            }

            // Non-root: only the caller's own reports — never another user's.
            $where = "(userId = ? OR (reporterEmail IS NOT NULL AND reporterEmail != '' AND LOWER(reporterEmail) = LOWER(?)))";
            $params = [$user['id'] ?? '', (string)($user['email'] ?? '')];
            if ($statusFilter !== '' && $statusFilter !== 'all' && in_array($statusFilter, $statusesAllowed, true)) {
                $where .= " AND status = ?";
                $params[] = $statusFilter;
            }
            $stmt = $db->prepare("SELECT * FROM bug_reports WHERE {$where} ORDER BY createdAt DESC LIMIT 200");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'reports' => $stmt->fetchAll(), 'scope' => 'own']);
        }

        if ($method === 'PUT' || $method === 'PATCH') {
            $user = requireAuth();
            if (!$db) jsonError('Database unavailable.', 503);
            if (!isRootUser($user)) {
                jsonError('403 Forbidden. You do not have permission to review or update bug reports.', 403);
            }
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ($body['reportId'] ?? '')));
            if ($id === '') {
                jsonError('Bug report id is required.');
            }
            $stmt = $db->prepare("SELECT * FROM bug_reports WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $existing = $stmt->fetch();
            if (!$existing) {
                jsonError('Bug report not found.', 404);
            }
            $allowedStatuses = ['open', 'in_progress', 'resolved', 'closed'];
            $status = strtolower(trim((string)($body['status'] ?? '')));
            if ($status === '') {
                $status = (string)$existing['status'];
            }
            if (!in_array($status, $allowedStatuses, true)) {
                jsonError('Invalid status. Allowed values: open, in_progress, resolved, closed.', 400);
            }
            $adminNotes = array_key_exists('adminNotes', $body) ? trim((string)$body['adminNotes']) : (string)($existing['adminNotes'] ?? '');
            $now = date('c');
            $actorName = $user['name'] ?? ($user['username'] ?? 'Root');
            $actorLabel = $actorName . ' (' . ($user['username'] ?? 'root') . ')';

            $reviewedBy = $existing['reviewedBy'] ?? null;
            $reviewedAt = $existing['reviewedAt'] ?? null;
            $resolvedBy = $existing['resolvedBy'] ?? null;
            $resolvedAt = $existing['resolvedAt'] ?? null;
            $closedBy = $existing['closedBy'] ?? null;
            $closedAt = $existing['closedAt'] ?? null;

            if ($status !== 'open' && empty($reviewedAt)) {
                $reviewedBy = $actorLabel;
                $reviewedAt = $now;
            }
            if ($status === 'resolved') {
                if (($existing['status'] ?? '') !== 'resolved' || empty($resolvedAt)) {
                    $resolvedBy = $actorLabel;
                    $resolvedAt = $now;
                }
            } else {
                $resolvedBy = null;
                $resolvedAt = null;
            }
            if ($status === 'closed') {
                if (($existing['status'] ?? '') !== 'closed' || empty($closedAt)) {
                    $closedBy = $actorLabel;
                    $closedAt = $now;
                }
            } else {
                $closedBy = null;
                $closedAt = null;
            }
            if ($status === 'open') {
                $reviewedBy = null;
                $reviewedAt = null;
            }

            $upd = $db->prepare("UPDATE bug_reports SET status = ?, adminNotes = ?, reviewedBy = ?, reviewedAt = ?, resolvedBy = ?, resolvedAt = ?, closedBy = ?, closedAt = ?, updatedAt = ? WHERE id = ?");
            $upd->execute([$status, $adminNotes, $reviewedBy, $reviewedAt, $resolvedBy, $resolvedAt, $closedBy, $closedAt, $now, $id]);

            logAudit('bug_tracker', 'bug_report_status_updated', 'bug_report', $id,
                "Bug report '{$existing['subject']}' status changed from {$existing['status']} to {$status}.",
                ['previousStatus' => $existing['status'], 'status' => $status], $user, $existing['institutionId'] ?? null, $existing['branchId'] ?? null);

            $fetch = $db->prepare("SELECT * FROM bug_reports WHERE id = ? LIMIT 1");
            $fetch->execute([$id]);
            jsonResponse([
                'success' => true,
                'id' => $id,
                'status' => $status,
                'report' => $fetch->fetch() ?: null,
                'message' => 'Bug report status updated to ' . str_replace('_', ' ', $status) . '.'
            ]);
        }
    }

    // 2b. ROOT-only Public Bug Tracker inbox (website reports live in a separate private store;
    // they are never exposed to tenants or on the public website).
    if ($path === '/public-bug-reports') {
        $user = requireAuth();
        if (!isRootUser($user)) {
            jsonError('403 Forbidden. Public bug reports are only accessible to platform administrators.', 403);
        }
        if (!$db) jsonError('Database unavailable.', 503);
        $allowedStatuses = ['open', 'in_progress', 'resolved', 'closed'];
        if ($method === 'GET') {
            $statusFilter = trim((string)($_GET['status'] ?? 'all'));
            $where = '1=1';
            $params = [];
            if ($statusFilter !== '' && $statusFilter !== 'all' && in_array($statusFilter, $allowedStatuses, true)) {
                $where .= ' AND status = ?';
                $params[] = $statusFilter;
            }
            $stmt = $db->prepare("SELECT * FROM public_bug_reports WHERE {$where} ORDER BY createdAt DESC LIMIT 500");
            $stmt->execute($params);
            $reports = $stmt->fetchAll();
            $counts = ['open' => 0, 'in_progress' => 0, 'resolved' => 0, 'closed' => 0, 'total' => 0];
            $cStmt = $db->query("SELECT status, COUNT(*) AS c FROM public_bug_reports GROUP BY status");
            foreach (($cStmt ? $cStmt->fetchAll() : []) as $cRow) {
                $st = (string)($cRow['status'] ?? '');
                if (isset($counts[$st])) $counts[$st] = (int)$cRow['c'];
                $counts['total'] += (int)$cRow['c'];
            }
            jsonResponse(['success' => true, 'reports' => $reports, 'stats' => $counts, 'scope' => 'public_website']);
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ($body['reportId'] ?? '')));
            if ($id === '') jsonError('Bug report id is required.');
            $stmt = $db->prepare("SELECT * FROM public_bug_reports WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $existing = $stmt->fetch();
            if (!$existing) jsonError('Public bug report not found.', 404);
            $status = strtolower(trim((string)($body['status'] ?? '')));
            if ($status === '') $status = (string)$existing['status'];
            if (!in_array($status, $allowedStatuses, true)) {
                jsonError('Invalid status. Allowed values: open, in_progress, resolved, closed.', 400);
            }
            $adminNotes = array_key_exists('adminNotes', $body) ? trim((string)$body['adminNotes']) : (string)($existing['adminNotes'] ?? '');
            $now = date('c');
            $actorLabel = ($user['name'] ?? ($user['username'] ?? 'Platform')) . ' (' . ($user['username'] ?? 'platform') . ')';
            $reviewedBy = $existing['reviewedBy'] ?? null;
            $reviewedAt = $existing['reviewedAt'] ?? null;
            $resolvedBy = $existing['resolvedBy'] ?? null;
            $resolvedAt = $existing['resolvedAt'] ?? null;
            $closedBy = $existing['closedBy'] ?? null;
            $closedAt = $existing['closedAt'] ?? null;
            if ($status !== 'open' && empty($reviewedAt)) { $reviewedBy = $actorLabel; $reviewedAt = $now; }
            if ($status === 'resolved') {
                if (($existing['status'] ?? '') !== 'resolved' || empty($resolvedAt)) { $resolvedBy = $actorLabel; $resolvedAt = $now; }
            } else { $resolvedBy = null; $resolvedAt = null; }
            if ($status === 'closed') {
                if (($existing['status'] ?? '') !== 'closed' || empty($closedAt)) { $closedBy = $actorLabel; $closedAt = $now; }
            } else { $closedBy = null; $closedAt = null; }
            if ($status === 'open') { $reviewedBy = null; $reviewedAt = null; }
            $db->prepare("UPDATE public_bug_reports SET status = ?, adminNotes = ?, reviewedBy = ?, reviewedAt = ?, resolvedBy = ?, resolvedAt = ?, closedBy = ?, closedAt = ?, updatedAt = ? WHERE id = ?")
               ->execute([$status, $adminNotes, $reviewedBy, $reviewedAt, $resolvedBy, $resolvedAt, $closedBy, $closedAt, $now, $id]);
            $fetch = $db->prepare("SELECT * FROM public_bug_reports WHERE id = ? LIMIT 1");
            $fetch->execute([$id]);
            jsonResponse(['success' => true, 'id' => $id, 'status' => $status, 'report' => $fetch->fetch() ?: null, 'message' => 'Public bug report updated.']);
        }
        jsonError('Method not allowed.', 405);
    }
}

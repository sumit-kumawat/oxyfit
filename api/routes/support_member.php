<?php
// Support Tickets, Candidate/Member Portal, Root Payment Gateway & Tenant Bank Details Routes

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
            if (!$isMember && !isRootUser($user) && !isTenantAdmin($user['role']) && !hasPermission($user, 'support', 'create')) {
                jsonError('403 Forbidden. Permission required to submit support ticket.', 403);
            }

            $body = getJsonBody();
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
                        $resolvedRole = $uRow['role'] ?: 'staff';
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

            $db->prepare("INSERT INTO support_tickets (id, ticketId, institutionId, branchId, userId, studentId, requesterName, requesterRole, category, subject, description, priority, status, screenshot, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?, ?)")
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
            if (!isRootUser($user) && $ticket['institutionId'] !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant ticket access denied.', 403);
            }
            if (strtolower((string)($ticket['status'] ?? '')) === 'closed' && !isRootUser($user)) {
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
            $db->prepare("DELETE FROM support_tickets WHERE id = ?")->execute([$ticket['id']]);
            logAudit('support', 'ticket_deleted', 'support_ticket', $ticket['ticketId'], "Root permanently deleted support ticket {$ticket['ticketId']}.", [], $user, $ticket['institutionId'], $ticket['branchId']);
            jsonResponse(['success' => true, 'message' => "Ticket {$ticket['ticketId']} deleted."]);
        }
    }

    // 2. Root-Only Online Payment Gateway Config
    if ($path === '/admin/payment-gateway') {
        if ($method === 'GET') {
            $user = requireAuth();
            $cfg = [];
            foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'paymentGateway%'")->fetchAll() as $r) {
                $cfg[$r['key']] = $r['value'];
            }
            $isRoot = isRootUser($user);
            if (!$isRoot && isset($cfg['paymentGatewayKeySecret'])) {
                $cfg['paymentGatewayKeySecret'] = $cfg['paymentGatewayKeySecret'] !== '' ? '••••••••' : '';
            }
            jsonResponse([
                'success' => true,
                'gateway' => [
                    'enabled' => ($cfg['paymentGatewayEnabled'] ?? 'false') === 'true',
                    'provider' => $cfg['paymentGatewayProvider'] ?? 'razorpay',
                    'mode' => $cfg['paymentGatewayMode'] ?? 'test',
                    'keyId' => $cfg['paymentGatewayKeyId'] ?? '',
                    'keySecret' => $cfg['paymentGatewayKeySecret'] ?? ''
                ]
            ]);
        }
        if ($method === 'POST') {
            $user = requireRoot();
            $body = getJsonBody();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
            $stmt = $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)");
            $stmt->execute(['paymentGatewayEnabled', filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false']);
            $stmt->execute(['paymentGatewayProvider', trim((string)($body['provider'] ?? 'razorpay'))]);
            $stmt->execute(['paymentGatewayMode', trim((string)($body['mode'] ?? 'test'))]);
            $stmt->execute(['paymentGatewayKeyId', trim((string)($body['keyId'] ?? ''))]);
            if (!empty($body['keySecret']) && $body['keySecret'] !== '••••••••') {
                $stmt->execute(['paymentGatewayKeySecret', trim((string)$body['keySecret'])]);
            }
            logAudit('settings', 'payment_gateway_updated', 'config', 'payment_gateway', 'Root User updated platform online payment gateway settings.', [], $user);
            jsonResponse(['success' => true, 'message' => 'Platform payment gateway configuration saved.']);
        }
    }

    // 3. Tenant-Admin Bank & UPI Payment Details
    if ($path === '/tenant/bank-details') {
        if ($method === 'GET') {
            $user = requireAuth();
            $instId = (isRootUser($user) && !empty($_GET['institutionId'])) ? trim($_GET['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $stmt = $db->prepare("SELECT id, name, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, paymentInstructions FROM institutions WHERE id = ?");
            $stmt->execute([$instId]);
            $row = $stmt->fetch() ?: [];
            jsonResponse(['success' => true, 'bankDetails' => $row]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            if (!isRootUser($user) && !isTenantAdmin($user['role'])) {
                jsonError('403 Forbidden. Only Tenant Admin or Root can configure bank payment details.', 403);
            }
            $body = getJsonBody();
            $instId = (isRootUser($user) && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $db->prepare("UPDATE institutions SET bankName = ?, bankAccountName = ?, bankAccountNumber = ?, bankIfsc = ?, upiId = ?, paymentInstructions = ?, updatedAt = ? WHERE id = ?")
               ->execute([
                   trim((string)($body['bankName'] ?? '')),
                   trim((string)($body['bankAccountName'] ?? '')),
                   trim((string)($body['bankAccountNumber'] ?? '')),
                   strtoupper(trim((string)($body['bankIfsc'] ?? ''))),
                   trim((string)($body['upiId'] ?? '')),
                   trim((string)($body['paymentInstructions'] ?? '')),
                   date('c'),
                   $instId
               ]);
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

        $iStmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, paymentInstructions FROM institutions WHERE id = ?");
        $iStmt->execute([$instId]);
        $instInfo = $iStmt->fetch() ?: [];

        $gw = [];
        foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` IN ('paymentGatewayEnabled','paymentGatewayProvider','paymentGatewayMode','paymentGatewayKeyId')")->fetchAll() as $r) {
            $gw[$r['key']] = $r['value'];
        }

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
                'paymentInstructions' => $instInfo['paymentInstructions'] ?? ''
            ],
            'paymentGateway' => [
                'enabled' => ($gw['paymentGatewayEnabled'] ?? 'false') === 'true' && !empty($gw['paymentGatewayKeyId']),
                'provider' => $gw['paymentGatewayProvider'] ?? 'razorpay',
                'mode' => $gw['paymentGatewayMode'] ?? 'test',
                'keyId' => $gw['paymentGatewayKeyId'] ?? ''
            ],
            'tickets' => $tickets
        ]);
    }

    if ($path === '/member/pay-online' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $amount = (float)($body['amount'] ?? 0);
        $mode = trim((string)($body['paymentMode'] ?? 'bank_transfer')); // 'gateway' or 'bank_transfer'
        $txnRef = trim((string)($body['transactionRef'] ?? ''));

        if ($amount <= 0) jsonError('Payment amount must be greater than zero.');

        if ($mode === 'gateway') {
            $gwEnabled = ($db->query("SELECT `value` FROM config WHERE `key` = 'paymentGatewayEnabled'")->fetchColumn() ?: 'false') === 'true';
            $gwKey = $db->query("SELECT `value` FROM config WHERE `key` = 'paymentGatewayKeyId'")->fetchColumn() ?: '';
            if (!$gwEnabled || $gwKey === '') {
                jsonError('Online payment gateway is not enabled by platform Root Administrator. Please use tenant Bank/UPI details.', 400);
            }
            if ($txnRef === '') {
                $txnRef = 'GW-' . strtoupper(bin2hex(random_bytes(5)));
            }
        } else {
            if ($txnRef === '') {
                jsonError('Bank / UPI transaction reference number (UTR) is required.');
            }
        }

        $linkedId = $user['linkedStudentId'] ?? ($user['staffId'] ?? $user['username']);
        $branchId = $user['branchId'] ?? 'HQ';

        try {
            $res = recordFeePaymentTransaction([
                'institutionId' => $instId,
                'branchId' => $branchId,
                'studentId' => $linkedId,
                'studentName' => $user['name'] ?? $user['username'],
                'feeType' => 'tuition',
                'category' => $mode === 'gateway' ? 'Online Gateway Payment' : 'Bank / UPI Transfer',
                'origAmount' => $amount,
                'discount' => 0,
                'finalPaid' => $amount,
                'paymentMethod' => $mode === 'gateway' ? 'Online Gateway' : 'Bank / UPI Transfer',
                'transactionRef' => $txnRef
            ], $user);

            jsonResponse([
                'success' => true,
                'invoiceId' => $res['invoiceId'],
                'message' => "Payment recorded cleanly (Receipt #{$res['invoiceId']})."
            ]);
        } catch (Exception $e) {
            jsonError($e->getMessage(), 400);
        }
    }
}

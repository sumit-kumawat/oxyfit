<?php
// Financial Management, Vendors, Expenses, Ledger, PDF & CSV/Excel Export Routes

require_once __DIR__ . '/../../includes/services/ledger.php';
require_once __DIR__ . '/../../includes/services/pdf.php';
require_once __DIR__ . '/../../includes/services/workflows.php';

function handleFinanceRoutes($path, $method) {
    $db = getDB();

    // 1. Financials (Tuition, Admission, Exam & Other Income)
    if ($path === '/financials') {
        if ($method === 'GET') {
            $user = requirePermission('financials', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM financials WHERE {$where} ORDER BY createdAt DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'financials' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('financials', 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
            $studentId = trim((string)($body['studentId'] ?? ''));

            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($date)) {
                jsonError('Invalid transaction date. Expected YYYY-MM-DD.', 400);
            }
            $dueDate = trim((string)($body['dueDate'] ?? ''));
            if ($dueDate === '') $dueDate = $date;
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($dueDate)) {
                jsonError('Invalid due date. Expected YYYY-MM-DD.', 400);
            }
            $status = trim((string)($body['status'] ?? 'Paid'));
            if ($status === '') $status = 'Paid';

            assertBranchAccess($user, $branchId, $instId);

            // If a real student record exists, enforce branch access against the student's own branch.
            $studentLookup = null;
            if ($studentId !== '') {
                $sLookup = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
                $sLookup->execute([$studentId, $studentId, $instId]);
                $studentLookup = $sLookup->fetch();
                if ($studentLookup) {
                    assertBranchAccess($user, $studentLookup['branchId'] ?? $branchId, $instId);
                }
            }

            try {
                $res = recordFeePaymentTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'studentId' => $studentId,
                    'studentName' => $body['studentName'] ?? ($studentLookup['name'] ?? 'Student'),
                    'feeType' => $body['feeType'] ?? 'tuition',
                    'category' => $body['category'] ?? 'Tuition Fee',
                    'origAmount' => $body['origAmount'] ?? $body['amount'] ?? 0,
                    'discount' => $body['discount'] ?? 0,
                    'finalPaid' => $body['finalPaid'] ?? null,
                    'paymentMethod' => $body['paymentMethod'] ?? 'Cash',
                    'transactionRef' => $body['transactionRef'] ?? '',
                    'notes' => $body['notes'] ?? '',
                    'date' => $date,
                    'dueDate' => $dueDate,
                    'status' => $status
                ], $user);

                // Fire fee_paid notification + workflow (WhatsApp mandatory + Email if valid)
                try {
                    $sStmt = $db->prepare("SELECT name, parentName, phone, email, dueAmount FROM students WHERE studentId = ? AND institutionId = ?");
                    $sStmt->execute([$studentId, $instId]);
                    $stRow = $sStmt->fetch();
                    if ($stRow) {
                        triggerWorkflowEvent($db, 'fee_paid', [
                            'institutionId' => $instId,
                            'branchId' => $branchId,
                            'entityId' => $res['invoiceId'],
                            'recipientName' => $stRow['parentName'] ?: $stRow['name'],
                            'recipientPhone' => $stRow['phone'] ?? '',
                            'recipientEmail' => $stRow['email'] ?? '',
                            'variables' => [
                                'studentName' => $stRow['name'],
                                'parentName' => $stRow['parentName'] ?: $stRow['name'],
                                'paymentAmount' => '₹' . number_format((float)$res['finalPaid'], 2),
                                'outstandingBalance' => '₹' . number_format((float)($stRow['dueAmount'] ?? 0), 2),
                                'receiptLink' => "#receipt={$res['invoiceId']}"
                            ]
                        ]);
                    }
                } catch (Throwable $we) {}

                jsonResponse(['success' => true, 'invoice' => $res, 'message' => "Payment recorded: Invoice #{$res['invoiceId']}"]);
            } catch (Exception $e) {
                jsonError($e->getMessage(), 400);
            }
        }
    }

    // 2. Email Receipt Endpoint
    if ($path === '/email-receipt' && $method === 'POST') {
        $user = requirePermission('financials', 'view');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';

        $invInput = $body['invoiceObj'] ?? [];
        $invoiceKey = trim((string)($body['invoiceId'] ?? ($invInput['invoiceId'] ?? ($invInput['id'] ?? ''))));
        if ($invoiceKey === '') {
            jsonError('Invoice ID is required.', 400);
        }

        $invStmt = $db->prepare("SELECT * FROM financials WHERE institutionId = ? AND (invoiceId = ? OR id = ?) LIMIT 1");
        $invStmt->execute([$instId, $invoiceKey, $invoiceKey]);
        $invRow = $invStmt->fetch();
        if (!$invRow) {
            jsonError('Receipt/invoice not found.', 404);
        }
        assertBranchAccess($user, $invRow['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null))), $instId);

        $studentRow = null;
        $invStudentId = trim((string)($invRow['studentId'] ?? ''));
        if ($invStudentId !== '') {
            $stStmt = $db->prepare("SELECT id, studentId, name, email, branchId FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
            $stStmt->execute([$instId, $invStudentId, $invStudentId]);
            $studentRow = $stStmt->fetch();
        }

        $email = trim((string)($studentRow['email'] ?? ''));
        if ($email === '') {
            jsonError('No student email address is on file for this receipt.', 400);
        }
        $name = trim((string)($invRow['studentName'] ?? '')) ?: trim((string)($studentRow['name'] ?? 'Athlete'));
        $invId = trim((string)($invRow['invoiceId'] ?? '')) ?: (string)$invRow['id'];
        $amount = (float)($invRow['finalPaid'] ?? $invRow['amount'] ?? 0);
        $method = trim((string)($invRow['paymentMethod'] ?? '')) ?: 'Online';
        $payDate = trim((string)($invRow['date'] ?? ''));

        $contentHtml = "<p>Payment received for Invoice <strong>#" . htmlspecialchars($invId, ENT_QUOTES, 'UTF-8') . "</strong>.</p>"
            . "<p><strong>Student:</strong> " . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
            . "<br/><strong>Amount Paid:</strong> ₹" . number_format($amount, 2)
            . "<br/><strong>Method:</strong> " . htmlspecialchars($method, ENT_QUOTES, 'UTF-8')
            . ($payDate !== '' ? "<br/><strong>Date:</strong> " . htmlspecialchars($payDate, ENT_QUOTES, 'UTF-8') : '')
            . "</p>";

        $res = dispatchAutomatedEmail([
            'institutionId' => $instId,
            'branchId' => $invRow['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null))),
            'category' => 'receipt',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => "Official Payment Receipt #" . htmlspecialchars($invId, ENT_QUOTES, 'UTF-8') . " - OxyFit",
            'subtitle' => 'Tuition Fee Payment Confirmation',
            'contentHtml' => $contentHtml,
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    // 3. Vendors Management
    if ($path === '/vendors') {
        if ($method === 'GET') {
            $user = requirePermission('expenses', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM vendors WHERE {$where} ORDER BY name ASC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'vendors' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $user = requirePermission('expenses', $method === 'PUT' ? 'edit' : 'create');
            $body = getJsonBody();
            $name = trim($body['name'] ?? '');
            if ($name === '') jsonError('Vendor name is required.');
            $instId = $user['institutionId'] ?? 'inst_default';
            $providedId = trim((string)($body['id'] ?? ''));
            if ($providedId !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $providedId)) {
                jsonError('Invalid vendor ID format.', 400);
            }

            $existing = null;
            if ($providedId !== '') {
                $chk = $db->prepare("SELECT * FROM vendors WHERE id = ? LIMIT 1");
                $chk->execute([$providedId]);
                $existing = $chk->fetch() ?: null;
            }
            if ($existing && ($existing['institutionId'] ?? '') !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant vendor modification denied.', 403);
            }

            if ($method === 'PUT' && !$existing) {
                jsonError('Vendor not found.', 404);
            }

            if ($existing) {
                $targetInstId = $existing['institutionId'];
                assertBranchAccess($user, $existing['branchId'] ?? '', $targetInstId);
                $branchId = trim((string)($body['branchId'] ?? '')) ?: ($existing['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null)));
                assertBranchAccess($user, $branchId, $targetInstId);
                $db->prepare("UPDATE vendors SET branchId = ?, name = ?, category = ?, phone = ?, email = ?, gstNumber = ?, address = ?, status = ? WHERE id = ? AND institutionId = ?")
                   ->execute([
                       $branchId,
                       $name,
                       trim($body['category'] ?? ($existing['category'] ?? 'General')),
                       trim($body['phone'] ?? ($existing['phone'] ?? '')),
                       trim($body['email'] ?? ($existing['email'] ?? '')),
                       trim($body['gstNumber'] ?? ($existing['gstNumber'] ?? '')),
                       trim($body['address'] ?? ($existing['address'] ?? '')),
                       trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))) ?: 'active',
                       $existing['id'],
                       $targetInstId
                   ]);
                $id = $existing['id'];
                logAudit('expenses', 'vendor_saved', 'vendor', $id, "Updated vendor '{$name}'.", [], $user, $targetInstId, $branchId);
            } else {
                $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
                assertBranchAccess($user, $branchId, $instId);
                $id = $providedId !== '' ? $providedId : generateUuid('vnd');
                $db->prepare("INSERT INTO vendors (id, institutionId, branchId, name, category, phone, email, gstNumber, address, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([
                       $id,
                       $instId,
                       $branchId,
                       $name,
                       trim($body['category'] ?? 'General'),
                       trim($body['phone'] ?? ''),
                       trim($body['email'] ?? ''),
                       trim($body['gstNumber'] ?? ''),
                       trim($body['address'] ?? ''),
                       trim((string)($body['status'] ?? 'active')) ?: 'active',
                       date('c')
                   ]);
                logAudit('expenses', 'vendor_saved', 'vendor', $id, "Saved vendor '{$name}'.", [], $user, $instId, $branchId);
            }

            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all');
            $vStmt = $db->prepare("SELECT * FROM vendors WHERE {$where} ORDER BY name ASC");
            $vStmt->execute($params);
            jsonResponse(['success' => true, 'vendors' => $vStmt->fetchAll(), 'message' => 'Vendor saved.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('expenses', 'delete');
            $id = trim($_GET['id'] ?? '');
            if ($id === '') jsonError('Vendor ID is required.', 400);
            $instId = $user['institutionId'] ?? 'inst_default';
            $vStmt = $db->prepare("SELECT * FROM vendors WHERE id = ? AND institutionId = ? LIMIT 1");
            $vStmt->execute([$id, $instId]);
            $vendor = $vStmt->fetch();
            if (!$vendor) jsonError('Vendor not found.', 404);
            assertBranchAccess($user, $vendor['branchId'] ?? '', $instId);
            $db->prepare("DELETE FROM vendors WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
            logAudit('expenses', 'vendor_deleted', 'vendor', $id, "Deleted vendor '{$vendor['name']}'.", [], $user, $instId, $vendor['branchId'] ?? null);
            jsonResponse(['success' => true, 'message' => 'Vendor deleted.']);
        }
    }

    // 4. Expenses Management & Approval
    if ($path === '/expenses') {
        if ($method === 'GET') {
            $user = requirePermission('expenses', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM expenses WHERE {$where} ORDER BY date DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'expenses' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('expenses', 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
            assertBranchAccess($user, $branchId, $instId);

            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($date)) {
                jsonError('Invalid expense date. Expected YYYY-MM-DD.', 400);
            }

            // Only approvers can mark directly approved if approval workflow is used, default approved for admin/manager
            $canApprove = hasPermission($user, 'expenses', 'approve');
            $requestedApproval = strtolower(trim((string)($body['approvalStatus'] ?? 'approved')));
            if ($canApprove) {
                $approvalStatus = in_array($requestedApproval, ['approved', 'pending'], true) ? $requestedApproval : 'approved';
            } else {
                $approvalStatus = 'pending';
            }

            $vendorId = trim((string)($body['vendorId'] ?? ''));
            $vendorName = trim((string)($body['vendor'] ?? ''));
            if ($vendorId !== '') {
                $vStmt = $db->prepare("SELECT * FROM vendors WHERE id = ? AND institutionId = ? LIMIT 1");
                $vStmt->execute([$vendorId, $instId]);
                $vendorRow = $vStmt->fetch();
                if (!$vendorRow) jsonError('Vendor not found.', 400);
                assertBranchAccess($user, $vendorRow['branchId'] ?? '', $instId);
                if ($vendorName === '') $vendorName = (string)$vendorRow['name'];
            }
            if ($vendorName === '') $vendorName = 'Vendor';

            try {
                recordExpenseTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'date' => $date,
                    'category' => $body['category'] ?? 'Equipment',
                    'vendorId' => $vendorId !== '' ? $vendorId : null,
                    'vendor' => $vendorName,
                    'description' => $body['description'] ?? '',
                    'amount' => $body['amount'] ?? 0,
                    'receiptData' => $body['receiptData'] ?? null,
                    'approvalStatus' => $approvalStatus,
                    'status' => $approvalStatus === 'approved' ? ($body['status'] ?? 'paid') : 'pending_approval'
                ], $user);
            } catch (Exception $e) {
                jsonError($e->getMessage(), 400);
            }

            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all');
            $eStmt = $db->prepare("SELECT * FROM expenses WHERE {$where} ORDER BY date DESC");
            $eStmt->execute($params);
            jsonResponse(['success' => true, 'expenses' => $eStmt->fetchAll(), 'message' => 'Expense entry recorded.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('expenses', 'delete');
            $id = trim($_GET['id'] ?? '');
            if ($id === '') jsonError('Expense ID is required.', 400);
            $instId = $user['institutionId'] ?? 'inst_default';
            $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
            $stmt->execute([$id, $instId]);
            $exp = $stmt->fetch();
            if (!$exp) jsonError('Expense not found.', 404);
            assertBranchAccess($user, $exp['branchId'], $instId);

            $removedEntries = [];
            dbRunInTransaction(function (PDO $tx) use ($exp, $id, $instId, &$removedEntries) {
                $lStmt = $tx->prepare("SELECT id, entryNo FROM financial_ledger WHERE institutionId = ? AND referenceKey = ?");
                $lStmt->execute([$instId, "exp:{$exp['id']}"]);
                $removedEntries = $lStmt->fetchAll();
                // Remove the linked expense ledger entry so books stay consistent with the deleted expense.
                $tx->prepare("DELETE FROM financial_ledger WHERE institutionId = ? AND referenceKey = ?")
                   ->execute([$instId, "exp:{$exp['id']}"]);
                $tx->prepare("DELETE FROM expenses WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
            });
            logAudit('expenses', 'expense_deleted', 'expense', $id, "Deleted expense {$exp['expenseId']}.", [
                'expenseId' => $exp['expenseId'],
                'removedLedgerEntries' => array_column($removedEntries, 'entryNo')
            ], $user, $instId, $exp['branchId']);
            jsonResponse(['success' => true, 'message' => 'Expense deleted.']);
        }
    }

    if ($path === '/expenses/approve' && $method === 'POST') {
        $user = requirePermission('expenses', 'approve');
        $body = getJsonBody();
        $id = trim($body['id'] ?? '');
        $decision = ($body['decision'] ?? 'approved') === 'rejected' ? 'rejected' : 'approved';
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
        $stmt->execute([$id, $instId]);
        $exp = $stmt->fetch();
        if (!$exp) jsonError('Expense not found.', 404);
        assertBranchAccess($user, $exp['branchId'], $instId);
        if (($exp['approvalStatus'] ?? '') !== 'pending') {
            jsonError('Expense has already been processed.', 409);
        }

        try {
            dbRunInTransaction(function (PDO $tx) use ($id, $instId, $decision, $user) {
                $fStmt = $tx->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
                $fStmt->execute([$id, $instId]);
                $fresh = $fStmt->fetch();
                if (!$fresh) throw new RuntimeException('Expense not found.', 404);
                if (($fresh['approvalStatus'] ?? '') !== 'pending') {
                    throw new RuntimeException('Expense has already been processed.', 409);
                }
                $now = date('c');
                $newStatus = $decision === 'approved' ? 'paid' : 'rejected';
                $upd = $tx->prepare("UPDATE expenses SET approvalStatus = ?, approvedBy = ?, approvedAt = ?, status = ? WHERE id = ? AND institutionId = ? AND approvalStatus = 'pending'");
                $upd->execute([$decision, $user['username'], $now, $newStatus, $id, $instId]);
                if ($upd->rowCount() === 0) {
                    throw new RuntimeException('Expense has already been processed.', 409);
                }
                if ($decision === 'approved' && (float)$fresh['amount'] > 0) {
                    $ledgerDate = trim((string)($fresh['date'] ?? ''));
                    if ($ledgerDate === '' || (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($ledgerDate))) {
                        $ledgerDate = date('Y-m-d');
                    }
                    postLedgerEntry($tx, [
                        'institutionId' => $fresh['institutionId'],
                        'branchId' => $fresh['branchId'],
                        'txnDate' => $ledgerDate,
                        'entryType' => 'debit',
                        'category' => $fresh['category'] ?: 'Expense',
                        'sourceType' => 'expense',
                        'sourceId' => $fresh['expenseId'],
                        'referenceKey' => "exp:{$fresh['id']}",
                        'description' => ($fresh['category'] ?? 'Expense') . ' - ' . ($fresh['description'] ?? $fresh['vendor'] ?? ''),
                        'partyName' => $fresh['vendor'] ?? 'Vendor',
                        'amount' => (float)$fresh['amount'],
                        'createdBy' => $user['username']
                    ]);
                }
            });
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code === 409 || stripos($e->getMessage(), 'already been processed') !== false) {
                jsonError('Expense has already been processed.', 409);
            }
            if ($code === 404) {
                jsonError('Expense not found.', 404);
            }
            jsonError($e->getMessage(), 400);
        }
        logAudit('expenses', "expense_{$decision}", 'expense', $id, "Marked expense {$exp['expenseId']} as {$decision}.", [], $user, $instId, $exp['branchId']);
        jsonResponse(['success' => true, 'message' => "Expense marked as {$decision}."]);
    }

    // 5. Financial Ledger Endpoint
    if ($path === '/ledger' && $method === 'GET') {
        $user = requirePermission('ledger', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        if (!empty($_GET['type']) && in_array($_GET['type'], ['credit', 'debit'], true)) {
            $where .= " AND entryType = ?";
            $params[] = $_GET['type'];
        }
        if (!empty($_GET['from'])) {
            $from = trim((string)$_GET['from']);
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($from)) {
                jsonError('Invalid from date. Expected YYYY-MM-DD.', 400);
            }
            $where .= " AND txnDate >= ?";
            $params[] = $from;
        }
        if (!empty($_GET['to'])) {
            $to = trim((string)$_GET['to']);
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($to)) {
                jsonError('Invalid to date. Expected YYYY-MM-DD.', 400);
            }
            $where .= " AND txnDate <= ?";
            $params[] = $to;
        }

        $stmt = $db->prepare("SELECT * FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC, createdAt DESC LIMIT 2000");
        $stmt->execute($params);
        $entries = $stmt->fetchAll();

        // Aggregate summary over the entire filtered dataset, not just the returned page.
        $sumStmt = $db->prepare("SELECT entryType, COALESCE(SUM(amount), 0) AS total FROM financial_ledger WHERE {$where} GROUP BY entryType");
        $sumStmt->execute($params);
        $totalCredits = 0.0;
        $totalDebits = 0.0;
        foreach ($sumStmt->fetchAll() as $bucket) {
            if (($bucket['entryType'] ?? '') === 'credit') $totalCredits += (float)$bucket['total'];
            else $totalDebits += (float)$bucket['total'];
        }

        jsonResponse([
            'success' => true,
            'entries' => $entries,
            'summary' => [
                'totalCredits' => round($totalCredits, 2),
                'totalDebits' => round($totalDebits, 2),
                'netBalance' => round($totalCredits - $totalDebits, 2)
            ]
        ]);
    }

    // 6. Financial Ledger PDF Statement Download
    if ($path === '/reports/financial-ledger-pdf' && $method === 'GET') {
        $user = requirePermission('reports', 'export');
        $branch = trim($_GET['branch'] ?? 'all');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $branch);

        $lStmt = $db->prepare("SELECT txnDate, entryNo, entryType, category, partyName, branchId, amount FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC LIMIT 500");
        $lStmt->execute($params);
        $entries = $lStmt->fetchAll();

        $sumStmt = $db->prepare("SELECT entryType, COALESCE(SUM(amount), 0) AS total FROM financial_ledger WHERE {$where} GROUP BY entryType");
        $sumStmt->execute($params);
        $credits = 0.0;
        $debits = 0.0;
        foreach ($sumStmt->fetchAll() as $bucket) {
            if (($bucket['entryType'] ?? '') === 'credit') $credits += (float)$bucket['total'];
            else $debits += (float)$bucket['total'];
        }

        $pdfRows = [];
        foreach ($entries as $e) {
            $amt = (float)$e['amount'];
            $pdfRows[] = [
                $e['txnDate'],
                $e['entryNo'],
                strtoupper($e['entryType']),
                $e['category'],
                $e['partyName'] ?: '-',
                $e['branchId'],
                'INR ' . number_format($amt, 2)
            ];
        }

        $pdfBytes = generateSimpleReportPdf(
            'OxyFit - Financial Ledger Statement',
            'Generated: ' . date('Y-m-d H:i') . ' | Scope: ' . strtoupper($branch) . ' | By: ' . $user['username'],
            [
                'Total Credits (Income): INR ' . number_format($credits, 2) . '   |   Total Debits (Expenses & Payroll): INR ' . number_format($debits, 2),
                'Net Account Balance: INR ' . number_format($credits - $debits, 2)
            ],
            ['Date', 'Entry #', 'Type', 'Category', 'Party', 'Branch', 'Amount'],
            $pdfRows
        );

        logAudit('reports', 'ledger_pdf_exported', 'financial_ledger', $branch, "Exported Financial Ledger PDF ({$branch}).", [], $user);

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="Financial_Ledger_Statement_' . date('Y-m-d') . '.pdf"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    // 7. Comprehensive RBAC & Branch-Scoped Data Export (CSV / Excel)
    if ($path === '/exports/data' && $method === 'GET') {
        $dataset = trim($_GET['dataset'] ?? 'students');
        $format = strtolower(trim($_GET['format'] ?? 'csv'));
        $branch = trim($_GET['branch'] ?? 'all');

        // Align each export dataset with the granular RBAC matrix actions.
        $permMap = [
            'students' => ['students', 'export'],
            'staff' => ['users', 'view'],
            'attendance' => ['attendance', 'export'],
            'staff_attendance' => ['attendance', 'export'],
            'admissions' => ['applications', 'export'],
            'belt_exams' => ['exams', 'export'],
            'financials' => ['financials', 'export'],
            'expenses' => ['expenses', 'export'],
            'ledger' => ['ledger', 'export'],
            'branches' => ['branches', 'view'],
            'audit_logs' => ['audit_logs', 'view']
        ];
        if (!isset($permMap[$dataset])) {
            jsonError('Unknown export dataset.');
        }
        $user = requirePermission($permMap[$dataset][0], $permMap[$dataset][1]);
        $params = [];
        $headers = [];
        $rows = [];

        switch ($dataset) {
            case 'students':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT studentId, name, belt, gender, phone, email, branchId, membershipPlan, monthlyFee, accountStatus, joinDate FROM students WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['Student ID', 'Name', 'Belt', 'Gender', 'Phone', 'Email', 'Branch', 'Plan', 'Monthly Fee', 'Status', 'Join Date'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'staff':
                $where = buildScopeWhere($user, '', $params, $branch) . nonRootUsersWhere($user);
                $stmt = $db->prepare("SELECT staffId, username, name, email, phone, role, branchId, designation, monthlySalary, status FROM users WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['Staff ID', 'Username', 'Name', 'Email', 'Phone', 'Role', 'Branch', 'Designation', 'Monthly Salary', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'attendance':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT date, studentId, studentName, branchId, time, status, checkInBy FROM attendance WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Date', 'Student ID', 'Student Name', 'Branch', 'Time', 'Status', 'Marked By'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'staff_attendance':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT date, staffId, staffName, branchId, time, status, markedBy FROM staff_attendance WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Date', 'Staff ID', 'Staff Name', 'Branch', 'Time', 'Status', 'Marked By'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'admissions':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT applicationId, name, email, phone, branchId, belt, membershipPlan, status, submittedAt FROM pending_admissions WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Application ID', 'Name', 'Email', 'Phone', 'Branch', 'Belt', 'Plan', 'Status', 'Submitted At'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'belt_exams':
                $where = buildScopeWhere($user, '', $params, $branch, 'dojoBranch');
                $stmt = $db->prepare("SELECT examAppId, studentId, candidateName, dojoBranch, currentBelt, targetBelt, status, submittedAt FROM belt_exams WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Exam Ref', 'Student ID', 'Candidate Name', 'Branch', 'Current Belt', 'Target Belt', 'Status', 'Submitted At'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'financials':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT invoiceId, date, studentId, studentName, branchId, category, origAmount, discount, finalPaid, paymentMethod, status FROM financials WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Invoice #', 'Date', 'Student ID', 'Student Name', 'Branch', 'Category', 'Original Amount', 'Discount', 'Final Paid', 'Method', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'expenses':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT expenseId, date, category, vendor, branchId, amount, approvalStatus, status, description FROM expenses WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Expense ID', 'Date', 'Category', 'Vendor', 'Branch', 'Amount', 'Approval', 'Status', 'Description'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'ledger':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT entryNo, txnDate, entryType, category, sourceType, sourceId, partyName, branchId, paymentMethod, amount, status FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC");
                $stmt->execute($params);
                $headers = ['Entry #', 'Date', 'Type', 'Category', 'Source', 'Ref ID', 'Party', 'Branch', 'Method', 'Amount', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'branches':
                // Branch codes are what getScopedBranchIds() returns; match against both code and id.
                $params = [];
                $instId = $user['institutionId'] ?? 'inst_default';
                $clauses = ['institutionId = ?'];
                $params[] = $instId;
                $allowed = getScopedBranchIds($user);
                if ($branch !== '' && $branch !== 'all') {
                    if ($allowed !== null && !in_array($branch, $allowed, true)) {
                        jsonError("403 Forbidden. Access denied for branch '{$branch}'.", 403);
                    }
                    $clauses[] = "(code = ? OR id = ?)";
                    $params[] = $branch;
                    $params[] = $branch;
                } elseif ($allowed !== null) {
                    if (empty($allowed)) {
                        $clauses[] = '1 = 0';
                    } else {
                        $ph = implode(',', array_fill(0, count($allowed), '?'));
                        $clauses[] = "(code IN ({$ph}) OR id IN ({$ph}))";
                        foreach ($allowed as $b) $params[] = $b;
                        foreach ($allowed as $b) $params[] = $b;
                    }
                }
                $where = implode(' AND ', $clauses);
                $stmt = $db->prepare("SELECT id, code, name, city, state, phone, email, status FROM branches WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['ID', 'Code', 'Branch Name', 'City', 'State', 'Phone', 'Email', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'audit_logs':
                $where = buildScopeWhere($user, '', $params, $branch) . visibleLogsWhere($user);
                $stmt = $db->prepare("SELECT createdAt, actorUsername, actorRole, branchId, module, action, entityType, entityId, summary, ipAddress FROM audit_logs WHERE {$where} ORDER BY createdAt DESC LIMIT 1000");
                $stmt->execute($params);
                $headers = ['Timestamp', 'Actor', 'Role', 'Branch', 'Module', 'Action', 'Entity Type', 'Entity ID', 'Summary', 'IP'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
        }

        logAudit('exports', 'data_exported', $dataset, $branch, "Exported {$dataset} ({$format}) for branch {$branch}.", ['count' => count($rows)], $user);

        $dateStr = date('Y-m-d');
        if ($format === 'excel' || $format === 'xls') {
            outputExcelDownload("OXYFIT_{$dataset}_{$dateStr}.xls", ucfirst($dataset), $headers, $rows);
        } elseif ($format === 'pdf') {
            $pdfBytes = generateSimpleReportPdf(
                'OxyFit - ' . strtoupper($dataset) . ' Report',
                'Generated: ' . date('Y-m-d H:i') . ' | Scope: ' . strtoupper($branch) . ' | By: ' . $user['username'],
                ['Total Records: ' . count($rows)],
                array_slice($headers, 0, 7),
                array_map(fn($r) => array_slice($r, 0, 7), $rows)
            );
            header('Content-Type: application/pdf');
            header("Content-Disposition: attachment; filename=\"OXYFIT_{$dataset}_{$dateStr}.pdf\"");
            echo $pdfBytes;
            exit;
        } else {
            outputCsvDownload("OXYFIT_{$dataset}_{$dateStr}.csv", $headers, $rows);
        }
    }

    return false;
}

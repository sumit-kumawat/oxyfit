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
            $branchId = trim($body['branchId'] ?? ($user['branchId'] ?? 'HQ')) ?: 'HQ';
            assertBranchAccess($user, $branchId, $instId);

            try {
                $res = recordFeePaymentTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'studentId' => $body['studentId'] ?? '',
                    'studentName' => $body['studentName'] ?? 'Student',
                    'feeType' => $body['feeType'] ?? 'tuition',
                    'category' => $body['category'] ?? 'Tuition Fee',
                    'origAmount' => $body['origAmount'] ?? $body['amount'] ?? 0,
                    'discount' => $body['discount'] ?? 0,
                    'finalPaid' => $body['finalPaid'] ?? null,
                    'paymentMethod' => $body['paymentMethod'] ?? 'Cash',
                    'transactionRef' => $body['transactionRef'] ?? '',
                    'notes' => $body['notes'] ?? '',
                    'date' => $body['date'] ?? date('Y-m-d'),
                    'dueDate' => $body['dueDate'] ?? date('Y-m-d'),
                    'status' => $body['status'] ?? 'Paid'
                ], $user);

                // Fire fee_paid notification + workflow (WhatsApp mandatory + Email if valid)
                try {
                    $sStmt = $db->prepare("SELECT name, parentName, phone, email, dueAmount FROM students WHERE studentId = ? AND institutionId = ?");
                    $sStmt->execute([$body['studentId'] ?? '', $instId]);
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
        $email = trim($body['studentEmail'] ?? $body['targetEmail'] ?? '');
        $name = trim($body['studentName'] ?? $body['targetName'] ?? 'Athlete');
        $inv = $body['invoiceObj'] ?? [];
        $invId = $body['invoiceId'] ?? ($inv['id'] ?? 'INV');
        $amount = (float)($inv['finalPaid'] ?? $inv['amount'] ?? 0);

        $res = dispatchAutomatedEmail([
            'institutionId' => $user['institutionId'] ?? 'inst_default',
            'branchId' => $inv['branchId'] ?? ($user['branchId'] ?? 'HQ'),
            'category' => 'receipt',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => "Official Payment Receipt #" . htmlspecialchars((string)$invId, ENT_QUOTES, 'UTF-8') . " - OxyFit",
            'subtitle' => 'Tuition Fee Payment Confirmation',
            'contentHtml' => "<p>Payment received for Invoice <strong>#" . htmlspecialchars((string)$invId, ENT_QUOTES, 'UTF-8') . "</strong>.</p><p><strong>Amount Paid:</strong> ₹" . number_format($amount, 2) . "<br/><strong>Method:</strong> " . htmlspecialchars($inv['paymentMethod'] ?? 'Online', ENT_QUOTES, 'UTF-8') . "</p>",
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
            $branchId = trim($body['branchId'] ?? ($user['branchId'] ?? 'HQ')) ?: 'HQ';
            assertBranchAccess($user, $branchId, $instId);

            $id = trim($body['id'] ?? '') ?: generateUuid('vnd');
            $chkOwner = $db->prepare("SELECT institutionId FROM vendors WHERE id = ? LIMIT 1");
            $chkOwner->execute([$id]);
            $ownerInst = $chkOwner->fetchColumn();
            if ($ownerInst && $ownerInst !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant vendor modification denied.', 403);
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO vendors (id, institutionId, branchId, name, category, phone, email, gstNumber, address, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO vendors (id, institutionId, branchId, name, category, phone, email, gstNumber, address, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $db->prepare($sql)->execute([
                $id, $instId, $branchId, $name,
                trim($body['category'] ?? 'General'),
                trim($body['phone'] ?? ''),
                trim($body['email'] ?? ''),
                trim($body['gstNumber'] ?? ''),
                trim($body['address'] ?? ''),
                $body['status'] ?? 'active',
                $body['createdAt'] ?? date('c')
            ]);
            logAudit('expenses', 'vendor_saved', 'vendor', $id, "Saved vendor '{$name}'.", [], $user);
            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all');
            $vStmt = $db->prepare("SELECT * FROM vendors WHERE {$where} ORDER BY name ASC");
            $vStmt->execute($params);
            jsonResponse(['success' => true, 'vendors' => $vStmt->fetchAll(), 'message' => 'Vendor saved.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('expenses', 'delete');
            $id = trim($_GET['id'] ?? '');
            $instId = $user['institutionId'] ?? 'inst_default';
            $db->prepare("DELETE FROM vendors WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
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
            $branchId = trim($body['branchId'] ?? ($user['branchId'] ?? 'HQ')) ?: 'HQ';
            assertBranchAccess($user, $branchId, $instId);

            // Only approvers can mark directly approved if approval workflow is used, default approved for admin/manager
            $canApprove = hasPermission($user, 'expenses', 'approve');
            $approvalStatus = $canApprove ? ($body['approvalStatus'] ?? 'approved') : 'pending';

            try {
                recordExpenseTransaction([
                    'id' => $body['id'] ?? null,
                    'expenseId' => $body['expenseId'] ?? null,
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'date' => $body['date'] ?? date('Y-m-d'),
                    'category' => $body['category'] ?? 'Equipment',
                    'vendorId' => $body['vendorId'] ?? null,
                    'vendor' => $body['vendor'] ?? 'Vendor',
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
            $instId = $user['institutionId'] ?? 'inst_default';
            $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ?");
            $stmt->execute([$id, $instId]);
            $exp = $stmt->fetch();
            if (!$exp) jsonError('Expense not found.', 404);
            assertBranchAccess($user, $exp['branchId'], $instId);
            $db->prepare("DELETE FROM expenses WHERE id = ?")->execute([$id]);
            logAudit('expenses', 'expense_deleted', 'expense', $id, "Deleted expense {$id}.", [], $user);
            jsonResponse(['success' => true, 'message' => 'Expense deleted.']);
        }
    }

    if ($path === '/expenses/approve' && $method === 'POST') {
        $user = requirePermission('expenses', 'approve');
        $body = getJsonBody();
        $id = trim($body['id'] ?? '');
        $decision = ($body['decision'] ?? 'approved') === 'rejected' ? 'rejected' : 'approved';
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ?");
        $stmt->execute([$id, $instId]);
        $exp = $stmt->fetch();
        if (!$exp) jsonError('Expense not found.', 404);
        assertBranchAccess($user, $exp['branchId'], $instId);

        dbRunInTransaction(function (PDO $tx) use ($exp, $decision, $user) {
            $now = date('c');
            $newStatus = $decision === 'approved' ? 'paid' : 'rejected';
            $tx->prepare("UPDATE expenses SET approvalStatus = ?, approvedBy = ?, approvedAt = ?, status = ? WHERE id = ?")
               ->execute([$decision, $user['username'], $now, $newStatus, $exp['id']]);
            if ($decision === 'approved') {
                postLedgerEntry($tx, [
                    'institutionId' => $exp['institutionId'],
                    'branchId' => $exp['branchId'],
                    'txnDate' => $exp['date'] ?: date('Y-m-d'),
                    'entryType' => 'debit',
                    'category' => $exp['category'] ?: 'Expense',
                    'sourceType' => 'expense',
                    'sourceId' => $exp['expenseId'],
                    'referenceKey' => "exp:{$exp['id']}",
                    'description' => ($exp['category'] ?? 'Expense') . ' - ' . ($exp['description'] ?? $exp['vendor'] ?? ''),
                    'partyName' => $exp['vendor'] ?? 'Vendor',
                    'amount' => (float)$exp['amount'],
                    'createdBy' => $user['username']
                ]);
            }
        });
        logAudit('expenses', "expense_{$decision}", 'expense', $id, "Marked expense {$exp['expenseId']} as {$decision}.", [], $user);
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
            $where .= " AND txnDate >= ?";
            $params[] = $_GET['from'];
        }
        if (!empty($_GET['to'])) {
            $where .= " AND txnDate <= ?";
            $params[] = $_GET['to'];
        }

        $stmt = $db->prepare("SELECT * FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC, createdAt DESC LIMIT 2000");
        $stmt->execute($params);
        $entries = $stmt->fetchAll();

        $totalCredits = 0.0;
        $totalDebits = 0.0;
        foreach ($entries as $e) {
            if ($e['entryType'] === 'credit') $totalCredits += (float)$e['amount'];
            else $totalDebits += (float)$e['amount'];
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

        $credits = 0.0;
        $debits = 0.0;
        $pdfRows = [];
        foreach ($entries as $e) {
            $amt = (float)$e['amount'];
            if ($e['entryType'] === 'credit') $credits += $amt;
            else $debits += $amt;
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

        $permMap = [
            'students' => 'students',
            'staff' => 'users',
            'attendance' => 'attendance',
            'staff_attendance' => 'attendance',
            'admissions' => 'applications',
            'belt_exams' => 'exams',
            'financials' => 'financials',
            'expenses' => 'expenses',
            'ledger' => 'ledger',
            'branches' => 'branches',
            'audit_logs' => 'audit_logs'
        ];
        if (!isset($permMap[$dataset])) {
            jsonError('Unknown export dataset.');
        }
        $user = requirePermission($permMap[$dataset], 'export');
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
                $where = buildScopeWhere($user, '', $params, 'all', 'id', 'institutionId');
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

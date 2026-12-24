<?php
// OxyFit - Transactional Financial Ledger Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';

function postLedgerEntry(PDO $db, array $opts) {
    $institutionId = trim((string)($opts['institutionId'] ?? 'inst_default')) ?: 'inst_default';
    $branchId = oxyfitNormalizeBranchId($db, $opts['branchId'] ?? '', $institutionId);
    $referenceKey = isset($opts['referenceKey']) ? trim((string)$opts['referenceKey']) : null;
    if ($referenceKey === '') $referenceKey = null;

    if ($referenceKey !== null) {
        $chk = $db->prepare("SELECT id, entryNo FROM financial_ledger WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
        $chk->execute([$institutionId, $referenceKey]);
        $existing = $chk->fetch();
        if ($existing) {
            return ['duplicate' => true, 'id' => $existing['id'], 'entryNo' => $existing['entryNo']];
        }
    }

    $id = $opts['id'] ?? generateUuid('led');
    $entryNo = $opts['entryNo'] ?? generateLedgerEntryNo($branchId, $institutionId);
    $txnDate = trim((string)($opts['txnDate'] ?? ''));
    if ($txnDate === '') $txnDate = date('Y-m-d');
    if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($txnDate)) {
        throw new Exception('Invalid ledger transaction date. Expected YYYY-MM-DD.');
    }
    $entryType = strtolower((string)($opts['entryType'] ?? 'credit')) === 'debit' ? 'debit' : 'credit';
    $rawAmount = $opts['amount'] ?? 0;
    if (!is_numeric($rawAmount) || !is_finite((float)$rawAmount)) {
        throw new Exception('Ledger amount must be a valid number.');
    }
    $amount = round((float)$rawAmount, 2);
    if ($amount < 0) {
        throw new Exception('Ledger amount cannot be negative.');
    }

    $stmt = $db->prepare("INSERT INTO financial_ledger (id, institutionId, branchId, entryNo, txnDate, entryType, category, sourceType, sourceId, referenceKey, description, partyName, paymentMethod, amount, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    try {
        $stmt->execute([
            $id,
            $institutionId,
            $branchId,
            $entryNo,
            $txnDate,
            $entryType,
            $opts['category'] ?? 'General',
            $opts['sourceType'] ?? 'other',
            $opts['sourceId'] ?? null,
            $referenceKey,
            $opts['description'] ?? '',
            $opts['partyName'] ?? '',
            $opts['paymentMethod'] ?? 'Cash',
            $amount,
            $opts['status'] ?? 'posted',
            $opts['createdBy'] ?? 'system',
            date('c')
        ]);
    } catch (PDOException $e) {
        // Handle unique-key races on referenceKey / entryNo gracefully.
        if ($referenceKey !== null) {
            $chk = $db->prepare("SELECT id, entryNo FROM financial_ledger WHERE institutionId = ? AND referenceKey = ? LIMIT 1");
            $chk->execute([$institutionId, $referenceKey]);
            $existing = $chk->fetch();
            if ($existing) {
                return ['duplicate' => true, 'id' => $existing['id'], 'entryNo' => $existing['entryNo']];
            }
        }
        throw new Exception('Unable to post ledger entry: ' . $e->getMessage());
    }

    return ['duplicate' => false, 'id' => $id, 'entryNo' => $entryNo];
}

function recordFeePaymentTransaction(array $opts, ?array $actor = null) {
    return dbRunInTransaction(function (PDO $db) use ($opts, $actor) {
        $institutionId = $opts['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default');
        $branchId = oxyfitNormalizeBranchId($db, $opts['branchId'] ?? ($actor['branchId'] ?? ''), $institutionId);
        $studentId = trim((string)($opts['studentId'] ?? ''));
        $studentName = trim((string)($opts['studentName'] ?? 'Student'));

        $rawOrig = $opts['origAmount'] ?? $opts['amount'] ?? 0;
        if (!is_numeric($rawOrig) || !is_finite((float)$rawOrig)) {
            throw new Exception('Invalid original amount.');
        }
        $origAmount = round((float)$rawOrig, 2);
        if ($origAmount < 0) {
            throw new Exception('Original amount cannot be negative.');
        }

        $rawDiscount = $opts['discount'] ?? 0;
        if (!is_numeric($rawDiscount) || !is_finite((float)$rawDiscount)) {
            throw new Exception('Invalid discount amount.');
        }
        $discount = max(0, round((float)$rawDiscount, 2));
        if ($discount > $origAmount) $discount = $origAmount;

        $rawFinal = $opts['finalPaid'] ?? max(0, $origAmount - $discount);
        if (!is_numeric($rawFinal) || !is_finite((float)$rawFinal)) {
            throw new Exception('Invalid paid amount.');
        }
        $finalPaid = round((float)$rawFinal, 2);
        if ($finalPaid < 0) {
            throw new Exception('Paid amount cannot be negative.');
        }

        $feeType = $opts['feeType'] ?? 'tuition';
        $category = $opts['category'] ?? ($feeType === 'admission' ? 'Admission Fee' : ($feeType === 'exam' ? 'Examination Fee' : 'Tuition Fee'));
        $paymentMethod = $opts['paymentMethod'] ?? 'Cash';
        $transactionRef = trim((string)($opts['transactionRef'] ?? ''));

        $txnDate = trim((string)($opts['date'] ?? ''));
        if ($txnDate === '') $txnDate = date('Y-m-d');
        if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($txnDate)) {
            throw new Exception('Invalid transaction date. Expected YYYY-MM-DD.');
        }

        $dueDate = trim((string)($opts['dueDate'] ?? ''));
        if ($dueDate === '') $dueDate = $txnDate;
        if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($dueDate)) {
            throw new Exception('Invalid due date. Expected YYYY-MM-DD.');
        }

        $status = trim((string)($opts['status'] ?? 'Paid'));
        if ($status === '') $status = 'Paid';

        $invoiceId = $opts['invoiceId'] ?? generateInvoiceNo($studentId, $branchId, $institutionId);
        $referenceKey = $opts['referenceKey'] ?? ($transactionRef ? "txn:{$institutionId}:{$transactionRef}" : "inv:{$invoiceId}");

        // Prevent duplicate invoice or duplicate transaction reference within the same institution
        $dupChk = $db->prepare("SELECT id, invoiceId FROM financials WHERE institutionId = ? AND (invoiceId = ? OR (referenceKey IS NOT NULL AND referenceKey = ?)) LIMIT 1");
        $dupChk->execute([$institutionId, $invoiceId, $referenceKey]);
        if ($dupChk->fetch()) {
            throw new Exception("Duplicate financial transaction detected for invoice/reference '{$invoiceId}'.");
        }

        $finId = $opts['id'] ?? $invoiceId;
        $now = date('c');

        $stmt = $db->prepare("INSERT INTO financials (id, institutionId, invoiceId, date, studentId, studentName, branchId, feeType, category, amount, discount, finalPaid, paymentMethod, transactionRef, referenceKey, notes, status, createdBy, createdAt, origAmount, dueDate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        try {
            $stmt->execute([
                $finId,
                $institutionId,
                $invoiceId,
                $txnDate,
                $studentId,
                $studentName,
                $branchId,
                $feeType,
                $category,
                $origAmount,
                $discount,
                $finalPaid,
                $paymentMethod,
                $transactionRef,
                $referenceKey,
                $opts['notes'] ?? '',
                $status,
                $actor['username'] ?? 'system',
                $now,
                $origAmount,
                $dueDate
            ]);
        } catch (PDOException $e) {
            throw new Exception("Duplicate or invalid financial transaction for invoice/reference '{$invoiceId}'.");
        }

        require_once __DIR__ . '/tax.php';
        $taxCfg = oxyfitLoadTaxSettings($db, $institutionId);
        if ($taxCfg['enabled']) {
            $split = oxyfitTaxBreakdown($finalPaid, $taxCfg);
            $db->prepare("UPDATE financials SET taxLabel = ?, taxId = ?, taxRate = ?, taxableAmount = ?, taxAmount = ? WHERE id = ?")
                ->execute([$taxCfg['label'], $taxCfg['taxId'], $taxCfg['rate'], $split['taxable'], $split['tax'], $finId]);
        }

        // Post immutable credit ledger entry if paid > 0 and status is Paid
        if ($finalPaid > 0 && strtolower($status) === 'paid') {
            postLedgerEntry($db, [
                'institutionId' => $institutionId,
                'branchId' => $branchId,
                'txnDate' => $txnDate,
                'entryType' => 'credit',
                'category' => $category,
                'sourceType' => $feeType === 'admission' ? 'admission' : ($feeType === 'exam' ? 'exam' : 'fee'),
                'sourceId' => $invoiceId,
                'referenceKey' => "fin:{$finId}",
                'description' => "{$category} payment for {$studentName} ({$studentId}) - Invoice #{$invoiceId}",
                'partyName' => $studentName,
                'paymentMethod' => $paymentMethod,
                'amount' => $finalPaid,
                'createdBy' => $actor['username'] ?? 'system'
            ]);
        }

        // Update student payment metadata and persist recomputed fee status
        if ($studentId !== '') {
            $sStmt = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
            $sStmt->execute([$studentId, $studentId, $institutionId]);
            $studentRow = $sStmt->fetch();
            if ($studentRow) {
                $paidStmt = $db->prepare("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) FROM financials WHERE institutionId = ? AND studentId IN (?, ?) AND LOWER(COALESCE(status, '')) = 'paid'");
                $paidStmt->execute([$institutionId, $studentId, (string)$studentRow['studentId']]);
                $totalPaid = (float)$paidStmt->fetchColumn();
                if (function_exists('oxyfitComputeStudentFeeStatus')) {
                    $feeInfo = oxyfitComputeStudentFeeStatus($studentRow, $totalPaid, date('Y-m-d'));
                    $db->prepare("UPDATE students SET lastPaymentDate = ?, dueAmount = ?, feeStatus = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                       ->execute([$txnDate, $feeInfo['dueAmount'], $feeInfo['key'], $now, $studentRow['id'], $institutionId]);
                } else {
                    $db->prepare("UPDATE students SET lastPaymentDate = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                       ->execute([$txnDate, $now, $studentRow['id'], $institutionId]);
                }
            }
        }

        logAudit('financials', 'payment_recorded', 'invoice', $invoiceId, "Recorded {$category} ₹{$finalPaid} for {$studentName} ({$studentId}).", [
            'invoiceId' => $invoiceId,
            'amount' => $finalPaid,
            'method' => $paymentMethod,
            'branchId' => $branchId
        ], $actor, $institutionId, $branchId);

        return [
            'id' => $finId,
            'invoiceId' => $invoiceId,
            'institutionId' => $institutionId,
            'branchId' => $branchId,
            'studentId' => $studentId,
            'studentName' => $studentName,
            'feeType' => $feeType,
            'category' => $category,
            'origAmount' => $origAmount,
            'discount' => $discount,
            'finalPaid' => $finalPaid,
            'paymentMethod' => $paymentMethod,
            'date' => $txnDate,
            'dueDate' => $dueDate,
            'status' => $status
        ];
    });
}

function recordExpenseTransaction(array $opts, ?array $actor = null) {
    return dbRunInTransaction(function (PDO $db) use ($opts, $actor) {
        $institutionId = $opts['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default');
        $branchId = oxyfitNormalizeBranchId($db, $opts['branchId'] ?? ($actor['branchId'] ?? ''), $institutionId);
        // Never trust client-supplied row IDs for expenses (prevents REPLACE overwrite / IDOR).
        $id = generateUuid('exp');
        $expenseId = generateExpenseId($branchId, $institutionId);

        $txnDate = trim((string)($opts['date'] ?? ''));
        if ($txnDate === '') $txnDate = date('Y-m-d');
        if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($txnDate)) {
            throw new Exception('Invalid expense date. Expected YYYY-MM-DD.');
        }

        $rawAmount = $opts['amount'] ?? 0;
        if (!is_numeric($rawAmount) || !is_finite((float)$rawAmount)) {
            throw new Exception('Expense amount must be a valid number.');
        }
        $amount = round((float)$rawAmount, 2);
        if ($amount <= 0) {
            throw new Exception('Expense amount must be greater than zero.');
        }

        $approvalStatus = strtolower(trim((string)($opts['approvalStatus'] ?? 'approved')));
        if (!in_array($approvalStatus, ['approved', 'pending', 'rejected'], true)) {
            $approvalStatus = 'pending';
        }
        $category = trim((string)($opts['category'] ?? 'Equipment')) ?: 'Equipment';
        $status = $approvalStatus === 'approved' ? ($opts['status'] ?? 'paid') : 'pending_approval';
        $now = date('c');

        $db->prepare("INSERT INTO expenses (id, institutionId, expenseId, date, category, vendorId, vendor, description, amount, branchId, receiptData, approvalStatus, approvedBy, approvedAt, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
            $id,
            $institutionId,
            $expenseId,
            $txnDate,
            $category,
            $opts['vendorId'] ?? null,
            $opts['vendor'] ?? 'Vendor',
            $opts['description'] ?? '',
            $amount,
            $branchId,
            $opts['receiptData'] ?? null,
            $approvalStatus,
            $approvalStatus === 'approved' ? ($actor['username'] ?? 'system') : null,
            $approvalStatus === 'approved' ? $now : null,
            $status,
            $actor['username'] ?? 'system',
            $now
        ]);

        if ($approvalStatus === 'approved' && strtolower((string)$status) === 'paid') {
            postLedgerEntry($db, [
                'institutionId' => $institutionId,
                'branchId' => $branchId,
                'txnDate' => $txnDate,
                'entryType' => 'debit',
                'category' => $category,
                'sourceType' => 'expense',
                'sourceId' => $expenseId,
                'referenceKey' => "exp:{$id}",
                'description' => $category . ' - ' . ($opts['description'] ?? $opts['vendor'] ?? ''),
                'partyName' => $opts['vendor'] ?? 'Vendor',
                'paymentMethod' => $opts['paymentMethod'] ?? 'Bank/Cash',
                'amount' => $amount,
                'createdBy' => $actor['username'] ?? 'system'
            ]);
        }

        logAudit('expenses', 'expense_recorded', 'expense', $expenseId, "Recorded expense ₹{$amount} ({$category}) for {$branchId}.", [
            'expenseId' => $expenseId,
            'amount' => $amount,
            'approvalStatus' => $approvalStatus
        ], $actor, $institutionId, $branchId);

        return ['id' => $id, 'expenseId' => $expenseId, 'amount' => $amount, 'approvalStatus' => $approvalStatus, 'status' => $status];
    });
}

function recordSalaryTransaction(array $opts, ?array $actor = null) {
    return dbRunInTransaction(function (PDO $db) use ($opts, $actor) {
        $institutionId = $opts['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default');
        $branchId = oxyfitNormalizeBranchId($db, $opts['branchId'] ?? ($actor['branchId'] ?? ''), $institutionId);
        $staffId = trim((string)($opts['staffId'] ?? ''));
        $staffName = trim((string)($opts['staffName'] ?? 'Staff Member'));
        $month = trim((string)($opts['month'] ?? date('F Y')));
        $baseSalary = round((float)($opts['baseSalary'] ?? $opts['amount'] ?? 0), 2);
        $bonus = round((float)($opts['bonus'] ?? 0), 2);
        $deductions = round((float)($opts['deductions'] ?? 0), 2);
        $paidAmount = round((float)($opts['paidAmount'] ?? max(0, $baseSalary + $bonus - $deductions)), 2);
        $paymentDate = $opts['paymentDate'] ?? date('Y-m-d');
        $paymentMethod = $opts['paymentMethod'] ?? 'Bank Direct Transfer';
        $invoiceId = $opts['invoiceId'] ?? generateStaffInvoiceNo($staffId, $branchId, $institutionId);

        // Prevent duplicate payroll for same staff & month
        $dup = $db->prepare("SELECT id FROM staff_salaries WHERE institutionId = ? AND staffId = ? AND month = ?");
        $dup->execute([$institutionId, $staffId, $month]);
        if ($dup->fetch()) {
            throw new Exception("Salary payslip already generated for {$staffName} ({$staffId}) for {$month}.");
        }

        $stmt = $db->prepare("INSERT INTO staff_salaries (id, institutionId, invoiceId, staffId, staffName, role, branchId, month, baseSalary, bonus, deductions, paidAmount, paymentDate, paymentMethod, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PAID', ?, ?)");
        $stmt->execute([
            $invoiceId,
            $institutionId,
            $invoiceId,
            $staffId,
            $staffName,
            $opts['role'] ?? 'Staff',
            $branchId,
            $month,
            $baseSalary,
            $bonus,
            $deductions,
            $paidAmount,
            $paymentDate,
            $paymentMethod,
            $actor['username'] ?? 'system',
            date('c')
        ]);

        if ($paidAmount > 0) {
            postLedgerEntry($db, [
                'institutionId' => $institutionId,
                'branchId' => $branchId,
                'txnDate' => $paymentDate,
                'entryType' => 'debit',
                'category' => 'Staff Payroll',
                'sourceType' => 'salary',
                'sourceId' => $invoiceId,
                'referenceKey' => "sal:{$invoiceId}",
                'description' => "Salary disbursement for {$staffName} ({$staffId}) - {$month}",
                'partyName' => $staffName,
                'paymentMethod' => $paymentMethod,
                'amount' => $paidAmount,
                'createdBy' => $actor['username'] ?? 'system'
            ]);
        }

        logAudit('financials', 'salary_paid', 'staff_salary', $invoiceId, "Paid salary ₹{$paidAmount} to {$staffName} for {$month}.", [], $actor, $institutionId, $branchId);

        return ['id' => $invoiceId, 'invoiceId' => $invoiceId, 'paidAmount' => $paidAmount, 'month' => $month];
    });
}

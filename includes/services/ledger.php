<?php
// OxyFit - Transactional Financial Ledger Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

function postLedgerEntry(PDO $db, array $opts) {
    $referenceKey = $opts['referenceKey'] ?? null;
    if ($referenceKey) {
        $chk = $db->prepare("SELECT id, entryNo FROM financial_ledger WHERE referenceKey = ?");
        $chk->execute([$referenceKey]);
        $existing = $chk->fetch();
        if ($existing) {
            return ['duplicate' => true, 'id' => $existing['id'], 'entryNo' => $existing['entryNo']];
        }
    }

    $id = $opts['id'] ?? generateUuid('led');
    $branchForId = $opts['branchId'] ?? 'HQ';
    $instForId = $opts['institutionId'] ?? 'inst_default';
    $entryNo = $opts['entryNo'] ?? generateLedgerEntryNo($branchForId, $instForId);
    $txnDate = $opts['txnDate'] ?? date('Y-m-d');
    $entryType = strtolower($opts['entryType'] ?? 'credit') === 'debit' ? 'debit' : 'credit';
    $amount = round((float)($opts['amount'] ?? 0), 2);
    if ($amount < 0) {
        throw new Exception('Ledger amount cannot be negative.');
    }

    $stmt = $db->prepare("INSERT INTO financial_ledger (id, institutionId, branchId, entryNo, txnDate, entryType, category, sourceType, sourceId, referenceKey, description, partyName, paymentMethod, amount, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $id,
        $opts['institutionId'] ?? 'inst_default',
        $opts['branchId'] ?? 'HQ',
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

    return ['duplicate' => false, 'id' => $id, 'entryNo' => $entryNo];
}

function recordFeePaymentTransaction(array $opts, ?array $actor = null) {
    return dbRunInTransaction(function (PDO $db) use ($opts, $actor) {
        $institutionId = $opts['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default');
        $branchId = $opts['branchId'] ?? ($actor['branchId'] ?? 'HQ');
        $studentId = trim((string)($opts['studentId'] ?? ''));
        $studentName = trim((string)($opts['studentName'] ?? 'Student'));
        $origAmount = round((float)($opts['origAmount'] ?? $opts['amount'] ?? 0), 2);
        $discount = max(0, round((float)($opts['discount'] ?? 0), 2));
        if ($discount > $origAmount) $discount = $origAmount;
        $finalPaid = round((float)($opts['finalPaid'] ?? max(0, $origAmount - $discount)), 2);
        $feeType = $opts['feeType'] ?? 'tuition';
        $category = $opts['category'] ?? ($feeType === 'admission' ? 'Admission Fee' : ($feeType === 'exam' ? 'Examination Fee' : 'Tuition Fee'));
        $paymentMethod = $opts['paymentMethod'] ?? 'Cash';
        $transactionRef = trim((string)($opts['transactionRef'] ?? ''));
        $txnDate = $opts['date'] ?? date('Y-m-d');
        $invoiceId = $opts['invoiceId'] ?? generateInvoiceNo($studentId, $branchId, $institutionId);
        $referenceKey = $opts['referenceKey'] ?? ($transactionRef ? "txn:{$institutionId}:{$transactionRef}" : "inv:{$invoiceId}");

        // Prevent duplicate invoice or duplicate transaction reference
        $dupChk = $db->prepare("SELECT id, invoiceId FROM financials WHERE invoiceId = ? OR (referenceKey IS NOT NULL AND referenceKey = ?)");
        $dupChk->execute([$invoiceId, $referenceKey]);
        if ($dupChk->fetch()) {
            throw new Exception("Duplicate financial transaction detected for invoice/reference '{$invoiceId}'.");
        }

        $finId = $opts['id'] ?? $invoiceId;
        $now = date('c');

        $stmt = $db->prepare("INSERT INTO financials (id, institutionId, invoiceId, date, studentId, studentName, branchId, feeType, category, amount, discount, finalPaid, paymentMethod, transactionRef, referenceKey, notes, status, createdBy, createdAt, origAmount, dueDate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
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
            $opts['status'] ?? 'Paid',
            $actor['username'] ?? 'system',
            $now,
            $origAmount,
            $opts['dueDate'] ?? $txnDate
        ]);

        // Post immutable credit ledger entry if paid > 0 and status is Paid
        if ($finalPaid > 0 && strtolower($opts['status'] ?? 'Paid') === 'paid') {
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

        // Update student payment metadata if student exists
        if ($studentId !== '') {
            $db->prepare("UPDATE students SET lastPaymentDate = ?, updatedAt = ? WHERE (studentId = ? OR id = ?) AND institutionId = ?")
               ->execute([$txnDate, $now, $studentId, $studentId, $institutionId]);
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
            'dueDate' => $opts['dueDate'] ?? $txnDate,
            'status' => $opts['status'] ?? 'Paid'
        ];
    });
}

function recordExpenseTransaction(array $opts, ?array $actor = null) {
    return dbRunInTransaction(function (PDO $db) use ($opts, $actor) {
        $institutionId = $opts['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default');
        $branchId = $opts['branchId'] ?? ($actor['branchId'] ?? 'HQ');
        $id = $opts['id'] ?? generateUuid('exp');
        $expenseId = $opts['expenseId'] ?? generateExpenseId($branchId, $institutionId);
        $txnDate = $opts['date'] ?? date('Y-m-d');
        $amount = round((float)($opts['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new Exception('Expense amount must be greater than zero.');
        }

        $approvalStatus = $opts['approvalStatus'] ?? 'approved';
        $status = $approvalStatus === 'approved' ? ($opts['status'] ?? 'paid') : 'pending_approval';
        $now = date('c');

        $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "REPLACE INTO expenses (id, institutionId, expenseId, date, category, vendorId, vendor, description, amount, branchId, receiptData, approvalStatus, approvedBy, approvedAt, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            : "INSERT OR REPLACE INTO expenses (id, institutionId, expenseId, date, category, vendorId, vendor, description, amount, branchId, receiptData, approvalStatus, approvedBy, approvedAt, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $db->prepare($sql)->execute([
            $id,
            $institutionId,
            $expenseId,
            $txnDate,
            $opts['category'] ?? 'Equipment',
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

        if ($approvalStatus === 'approved' && strtolower($status) === 'paid') {
            postLedgerEntry($db, [
                'institutionId' => $institutionId,
                'branchId' => $branchId,
                'txnDate' => $txnDate,
                'entryType' => 'debit',
                'category' => $opts['category'] ?? 'Expense',
                'sourceType' => 'expense',
                'sourceId' => $expenseId,
                'referenceKey' => "exp:{$id}",
                'description' => ($opts['category'] ?? 'Expense') . ' - ' . ($opts['description'] ?? $opts['vendor'] ?? ''),
                'partyName' => $opts['vendor'] ?? 'Vendor',
                'paymentMethod' => $opts['paymentMethod'] ?? 'Bank/Cash',
                'amount' => $amount,
                'createdBy' => $actor['username'] ?? 'system'
            ]);
        }

        logAudit('expenses', 'expense_recorded', 'expense', $expenseId, "Recorded expense ₹{$amount} ({$opts['category']}) for {$branchId}.", [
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
        $branchId = $opts['branchId'] ?? ($actor['branchId'] ?? 'HQ');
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

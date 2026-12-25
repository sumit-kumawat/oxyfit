<?php
/**
 * Member payable amount enforcement and partial-payment approvals.
 *
 * Members always pay the server-computed payable amount. A different (partial) amount is only
 * accepted while an approved, unexpired partial-payment request exists for that member.
 */

const OXYFIT_PARTIAL_APPROVAL_DAYS = 7;
const OXYFIT_PARTIAL_APPROVER_ROLES = ['admin', 'global_manager', 'branch_manager'];

function oxyfitMemberDues(PDO $db, array $student, string $instId): array {
    $paidStmt = $db->prepare("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) FROM financials WHERE studentId = ? AND institutionId = ? AND LOWER(COALESCE(status, '')) = 'paid'");
    $paidStmt->execute([$student['studentId'], $instId]);
    $paidTotal = round((float)$paidStmt->fetchColumn(), 2);
    $feeState = oxyfitComputeStudentFeeStatus([
        'admissionDate' => $student['joinDate'] ?? '',
        'joinDate' => $student['joinDate'] ?? '',
        'monthlyFee' => $student['monthlyFee'] ?? 0,
    ], $paidTotal);
    $payable = $feeState['key'] === 'due' ? (float)$feeState['dueAmount'] : (float)$feeState['expected'];
    return [
        'key' => $feeState['key'],
        'label' => $feeState['label'],
        'expected' => (float)$feeState['expected'],
        'paid' => (float)$feeState['paid'],
        'dueAmount' => (float)$feeState['dueAmount'],
        'advanceAmount' => (float)$feeState['advanceAmount'],
        'payable' => round(max(0.0, $payable), 2),
        'isUpcoming' => (bool)$feeState['isUpcoming'],
        'admissionDate' => $feeState['admissionDate'],
    ];
}

function oxyfitCanApprovePartialPayments(array $user): bool {
    if (isRootUser($user)) return true;
    $role = normalizeRoleKey($user['role'] ?? '');
    return in_array($role, OXYFIT_PARTIAL_APPROVER_ROLES, true) || isTenantAdmin($user['role'] ?? '');
}

function oxyfitActivePartialApproval(PDO $db, string $instId, string $studentId): ?array {
    if ($studentId === '') return null;
    $stmt = $db->prepare("SELECT * FROM partial_payment_requests WHERE institutionId = ? AND studentId = ? AND status = 'approved' ORDER BY decidedAt DESC LIMIT 1");
    $stmt->execute([$instId, $studentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if (!empty($row['expiresAt']) && strtotime((string)$row['expiresAt']) < time()) {
        $db->prepare("UPDATE partial_payment_requests SET status = 'expired', updatedAt = ? WHERE id = ? AND status = 'approved'")
            ->execute([date('c'), $row['id']]);
        return null;
    }
    return $row;
}

/**
 * Validate a member-submitted amount. Returns the active approval (if the amount relies on one).
 * Calls jsonError() when the amount is not allowed.
 */
function oxyfitAssertMemberPayAmount(PDO $db, array $user, array $payer, float $amount): ?array {
    if (normalizeRoleKey($user['role'] ?? '') !== 'member') return null;
    $studentId = (string)($payer['studentId'] ?? '');
    if ($studentId === '') {
        jsonError('Your member account is not linked to an active student membership record. Please contact the administration.', 403);
    }
    $instId = (string)($payer['institutionId'] ?? ($user['institutionId'] ?? 'inst_default'));
    $stmt = $db->prepare("SELECT studentId, joinDate, monthlyFee FROM students WHERE institutionId = ? AND studentId = ? LIMIT 1");
    $stmt->execute([$instId, $studentId]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$student) {
        jsonError('Your membership record could not be found. Please contact the administration.', 403);
    }
    $dues = oxyfitMemberDues($db, $student, $instId);
    $payable = (float)$dues['payable'];
    if ($payable > 0 && abs($amount - $payable) < 0.01) return null;

    $approval = oxyfitActivePartialApproval($db, $instId, $studentId);
    if ($approval) {
        $cap = max($payable, (float)($approval['approvedAmount'] ?? 0));
        if ($amount > 0 && ($cap <= 0 || $amount <= $cap + 0.001)) return $approval;
        jsonError('This amount exceeds the partial payment approved for you. Please pay the approved or full payable amount.', 400);
    }
    if ($payable <= 0) {
        jsonError('There is no payable amount on your account right now.', 400);
    }
    jsonError('Please pay the full payable amount. A different amount needs approval from your administrator or manager — request a partial payment first.', 400);
    return null;
}

function oxyfitPartialRequestRow(array $r): array {
    return [
        'id' => $r['id'],
        'studentId' => $r['studentId'],
        'studentName' => $r['studentName'] ?? '',
        'branchId' => $r['branchId'] ?? '',
        'requestedAmount' => (float)($r['requestedAmount'] ?? 0),
        'approvedAmount' => (float)($r['approvedAmount'] ?? 0),
        'reason' => $r['reason'] ?? '',
        'status' => $r['status'],
        'decidedByName' => $r['decidedByName'] ?? '',
        'decisionNote' => $r['decisionNote'] ?? '',
        'decidedAt' => $r['decidedAt'] ?? '',
        'expiresAt' => $r['expiresAt'] ?? '',
        'createdAt' => $r['createdAt'] ?? '',
    ];
}

/** Expire unpaid UPI/gateway orders the member never confirmed once their window has passed. */
function oxyfitExpireStalePaymentOrder(PDO $db, array $order): array {
    if (($order['status'] ?? '') !== 'pending') return $order;
    if (!empty($order['memberConfirmedAt']) || trim((string)($order['transactionRef'] ?? '')) !== '') return $order;
    $exp = (string)($order['expiresAt'] ?? '');
    if ($exp === '' || strtotime($exp) === false || strtotime($exp) >= time()) return $order;
    $upd = $db->prepare("UPDATE payment_orders SET status = 'expired', failureReason = COALESCE(failureReason, 'Payment window expired'), updatedAt = ? WHERE id = ? AND status = 'pending'");
    $upd->execute([date('c'), $order['id']]);
    if ($upd->rowCount() > 0) {
        $order['status'] = 'expired';
        $order['failureReason'] = $order['failureReason'] ?: 'Payment window expired';
    }
    return $order;
}

/** created → awaiting_payment, member confirmed / UTR → verifying, then paid / failed / expired. */
function oxyfitPaymentOrderStage(array $order): string {
    $status = strtolower((string)($order['status'] ?? 'pending'));
    if (in_array($status, ['paid', 'failed', 'expired'], true)) return $status;
    if (!empty($order['memberConfirmedAt']) || trim((string)($order['transactionRef'] ?? '')) !== '') return 'verifying';
    return 'awaiting_payment';
}

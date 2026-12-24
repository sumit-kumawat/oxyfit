<?php
// OxyFit - Workflow Automation & Scheduled Follow-Up Engine

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/queue.php';

function triggerWorkflowEvent(PDO $db, $triggerEvent, array $ctx) {
    $institutionId = $ctx['institutionId'] ?? 'inst_default';
    $branchId = $ctx['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null));
    $entityId = trim((string)($ctx['entityId'] ?? ''));
    $bucket = trim((string)($ctx['bucket'] ?? date('Y-m-d')));

    $stmt = $db->prepare("SELECT * FROM automation_workflows WHERE institutionId = ? AND triggerEvent = ? AND isActive = 1 AND (branchId = 'all' OR branchId = ?)");
    $stmt->execute([$institutionId, $triggerEvent, $branchId]);
    $workflows = $stmt->fetchAll();

    // If no tenant-specific workflow matches and not inst_default, fallback only if tenant has workflows? No: tenant isolation!
    $executed = 0;
    $results = [];
    $now = date('c');

    foreach ($workflows as $wf) {
        $targetKey = "{$wf['id']}:{$triggerEvent}:{$entityId}:{$bucket}";
        $dup = $db->prepare("SELECT id FROM workflow_execution_logs WHERE targetKey = ?");
        $dup->execute([$targetKey]);
        if ($dup->fetch()) {
            continue; // Duplicate prevention
        }

        $payload = [
            'institutionId' => $institutionId,
            'branchId' => $branchId,
            'eventCode' => $triggerEvent,
            'recipientType' => $wf['targetAudience'] ?? ($ctx['recipientType'] ?? 'parent'),
            'recipientName' => $ctx['recipientName'] ?? ($ctx['variables']['studentName'] ?? 'Applicant'),
            'recipientPhone' => $ctx['recipientPhone'] ?? '',
            'recipientEmail' => $ctx['recipientEmail'] ?? '',
            'channel' => $wf['channel'] ?? 'both',
            'templateCode' => $wf['templateCode'] ?: $triggerEvent,
            'variables' => $ctx['variables'] ?? [],
            'maxAttempts' => (int)($wf['maxRetries'] ?? 3),
            'triggeredBy' => "Workflow: {$wf['name']}"
        ];

        $delayMins = (int)($wf['delayMinutes'] ?? 0);
        $status = 'executed';
        $notifId = null;
        $details = '';

        if ($delayMins > 0) {
            $runAt = date('c', time() + ($delayMins * 60));
            $jobId = enqueueJob($db, 'notification', $payload, $institutionId, $branchId, (int)($wf['maxRetries'] ?? 3), $runAt);
            $status = 'queued';
            $details = "Scheduled job {$jobId} with {$delayMins}m delay.";
        } else {
            $res = dispatchCentralNotification($db, $payload);
            $notifId = $res['notificationId'] ?? null;
            $status = !empty($res['success']) ? 'executed' : 'failed';
            $details = $res['error'] ?? "Sent via {$wf['channel']}";
        }

        $logId = generateUuid('wfel');
        $db->prepare("INSERT INTO workflow_execution_logs (id, workflowId, institutionId, branchId, targetKey, triggerEvent, status, notificationId, details, executedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$logId, $wf['id'], $institutionId, $branchId, $targetKey, $triggerEvent, $status, $notifId, $details, $now]);

        $db->prepare("UPDATE automation_workflows SET lastRunAt = ? WHERE id = ?")->execute([$now, $wf['id']]);
        $executed++;
        $results[] = ['workflowId' => $wf['id'], 'status' => $status, 'notificationId' => $notifId, 'details' => $details];
    }

    return ['executed' => $executed, 'results' => $results];
}

function runScheduledWorkflows(PDO $db) {
    $today = date('Y-m-d');
    $totalExecuted = 0;

    $workflows = $db->query("SELECT * FROM automation_workflows WHERE isActive = 1 AND scheduleCron IS NOT NULL AND scheduleCron != '' AND scheduleCron != 'immediate'")->fetchAll();

    foreach ($workflows as $wf) {
        $instId = $wf['institutionId'];
        $branchScope = $wf['branchId'];
        $trigger = $wf['triggerEvent'];
        $offsetDays = max(0, (int)($wf['offsetDays'] ?? 0));

        // 1. Overdue Tuition Fee Reminder / Due-Date Reminder
        if ($trigger === 'fee_overdue' || $trigger === 'fee_on_due') {
            $sql = "SELECT id, studentId, name, parentName, phone, email, branchId, dueAmount, monthlyFee, joinDate FROM students WHERE institutionId = ? AND accountStatus = 'active' AND dueAmount > 0";
            $params = [$instId];
            if ($branchScope !== 'all') {
                $sql .= " AND branchId = ?";
                $params[] = $branchScope;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $st) {
                // Due date is derived from the admission/join date plus the workflow's offset.
                $joinDate = (string)($st['joinDate'] ?? '');
                if ($trigger === 'fee_on_due') {
                    // Remind exactly on the due date only (joinDate + offsetDays == today).
                    if (!oxyfitIsValidYmdDate($joinDate)) continue;
                    $dueTs = strtotime($joinDate . ' +' . $offsetDays . ' days');
                    if ($dueTs === false || date('Y-m-d', $dueTs) !== $today) continue;
                } else {
                    // Overdue: remind only once the due date has passed (joinDate + offsetDays < today).
                    if (oxyfitIsValidYmdDate($joinDate)) {
                        $dueTs = strtotime($joinDate . ' +' . $offsetDays . ' days');
                        if ($dueTs !== false && date('Y-m-d', $dueTs) >= $today) continue;
                    }
                }
                $res = triggerWorkflowEvent($db, $trigger, [
                    'institutionId' => $instId,
                    'branchId' => $st['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null)),
                    'entityId' => $st['studentId'],
                    'bucket' => $today,
                    'recipientName' => $st['parentName'] ?: $st['name'],
                    'recipientPhone' => $st['phone'] ?? '',
                    'recipientEmail' => $st['email'] ?? '',
                    'variables' => [
                        'studentName' => $st['name'],
                        'parentName' => $st['parentName'] ?: $st['name'],
                        'outstandingBalance' => '₹' . number_format((float)$st['dueAmount'], 2),
                        'paymentAmount' => '₹' . number_format((float)$st['monthlyFee'], 2)
                    ]
                ]);
                $totalExecuted += $res['executed'];
            }
        }

        // 2. Pending Admission Reminder to Branch/Tenant Admin
        if ($trigger === 'pending_approval_reminder' || $trigger === 'admission_incomplete_followup') {
            $sql = "SELECT id, applicationId, name, parentName, phone, email, branchId, createdAt FROM pending_admissions WHERE institutionId = ? AND status = 'pending'";
            $params = [$instId];
            if ($branchScope !== 'all') {
                $sql .= " AND branchId = ?";
                $params[] = $branchScope;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $adm) {
                $res = triggerWorkflowEvent($db, $trigger, [
                    'institutionId' => $instId,
                    'branchId' => $adm['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null)),
                    'entityId' => $adm['applicationId'],
                    'bucket' => $today,
                    'recipientName' => $adm['parentName'] ?: $adm['name'],
                    'recipientPhone' => $adm['phone'] ?? '',
                    'recipientEmail' => $adm['email'] ?? '',
                    'variables' => [
                        'studentName' => $adm['name'],
                        'parentName' => $adm['parentName'] ?: $adm['name'],
                        'applicationNumber' => $adm['applicationId']
                    ]
                ]);
                $totalExecuted += $res['executed'];
            }
        }

        // 3. Daily Attendance Summary for Tenant / Branch Admins
        if ($trigger === 'attendance_daily_summary') {
            $bSql = "SELECT code, name FROM branches WHERE institutionId = ? AND status = 'active'";
            $bParams = [$instId];
            if ($branchScope !== 'all') {
                $bSql .= " AND code = ?";
                $bParams[] = $branchScope;
            }
            $bStmt = $db->prepare($bSql);
            $bStmt->execute($bParams);
            foreach ($bStmt->fetchAll() as $br) {
                $pCnt = (int)$db->query("SELECT COUNT(*) FROM attendance WHERE institutionId = " . $db->quote($instId) . " AND branchId = " . $db->quote($br['code']) . " AND date = " . $db->quote($today) . " AND status = 'present'")->fetchColumn();
                $aCnt = (int)$db->query("SELECT COUNT(*) FROM attendance WHERE institutionId = " . $db->quote($instId) . " AND branchId = " . $db->quote($br['code']) . " AND date = " . $db->quote($today) . " AND status = 'absent'")->fetchColumn();
                // Prefer branch manager(s) of this branch, then tenant admins.
                $admStmt = $db->prepare("SELECT name, phone, email FROM users WHERE institutionId = ? AND role IN ('branch_manager', 'admin', 'global_manager') AND status = 'active' AND (branchId = ? OR role IN ('admin', 'global_manager') OR branchId IS NULL OR branchId = '' OR branchId = 'all') ORDER BY CASE WHEN branchId = ? THEN 0 WHEN role = 'admin' THEN 1 ELSE 2 END LIMIT 1");
                $admStmt->execute([$instId, $br['code'], $br['code']]);
                $admUser = $admStmt->fetch();
                if ($admUser) {
                    $res = triggerWorkflowEvent($db, $trigger, [
                        'institutionId' => $instId,
                        'branchId' => $br['code'],
                        'entityId' => $br['code'],
                        'bucket' => $today,
                        'recipientName' => $admUser['name'],
                        'recipientPhone' => $admUser['phone'] ?? '',
                        'recipientEmail' => $admUser['email'] ?? '',
                        'variables' => [
                            'branchName' => $br['name'],
                            'attendanceDate' => $today,
                            'examDetails' => "Daily Summary for {$br['name']} ({$today}): {$pCnt} Present, {$aCnt} Absent."
                        ]
                    ]);
                    $totalExecuted += $res['executed'];
                }
            }
        }
    }

    return ['scheduledExecuted' => $totalExecuted];
}

<?php
/**
 * OxyFit - ROOT Demo Data Management
 *
 * Dedicated, marker-scoped demo dataset (5 records per applicable category) with
 * transactional import/cleanup, hourly idempotent restoration and per-tenant state.
 * Genuine records are never modified or deleted: every managed row carries
 * isDemo = 1 + demoBatchId and cleanup is restricted to those markers.
 */

require_once __DIR__ . '/functions.php';

/** Applicable demo tables in dependency-safe cleanup order. */
function oxyfitDemoTables(): array {
    return [
        'batch_members' => ['label' => 'Batch Members', 'icon' => 'groups', 'group' => 'Training'],
        'attendance' => ['label' => 'Attendance', 'icon' => 'fact_check', 'group' => 'Members'],
        'belt_exams' => ['label' => 'Belt Exams', 'icon' => 'sports_martial_arts', 'group' => 'Exams'],
        'pending_admissions' => ['label' => 'Pending Admissions', 'icon' => 'person_add', 'group' => 'Admissions'],
        'enquiries' => ['label' => 'Enquiries', 'icon' => 'handshake', 'group' => 'CRM'],
        'financial_ledger' => ['label' => 'Ledger Entries', 'icon' => 'receipt_long', 'group' => 'Finance'],
        'financials' => ['label' => 'Fee Payments', 'icon' => 'payments', 'group' => 'Finance'],
        'expenses' => ['label' => 'Expenses', 'icon' => 'shopping_cart', 'group' => 'Finance'],
        'training_batches' => ['label' => 'Training Batches', 'icon' => 'school', 'group' => 'Training'],
        'training_schedules' => ['label' => 'Training Schedules', 'icon' => 'calendar_month', 'group' => 'Training'],
        'vendors' => ['label' => 'Vendors', 'icon' => 'storefront', 'group' => 'Finance'],
        'students' => ['label' => 'Members', 'icon' => 'group', 'group' => 'Members'],
    ];
}

/** Tables that receive the dedicated demo marker columns. */
function oxyfitDemoMarkedTables(): array {
    return array_keys(oxyfitDemoTables());
}

function oxyfitDemoTableExists(PDO $db, string $table): bool {
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $st = $db->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ? LIMIT 1");
            $st->execute([$table]);
            return (bool)$st->fetchColumn();
        }
        $st = $db->prepare("SHOW TABLES LIKE ?");
        $st->execute([$table]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function oxyfitDemoColumnExists(PDO $db, string $table, string $column): bool {
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            foreach ($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (strcasecmp((string)$r['name'], $column) === 0) return true;
            }
            return false;
        }
        foreach ($db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (strcasecmp((string)($r['Field'] ?? ''), $column) === 0) return true;
        }
        return false;
    } catch (Throwable $e) {
        return false;
    }
}

function oxyfitDemoNow(): string {
    return date('c');
}

function oxyfitDemoNormalizeInstitution($institutionId): string {
    $id = trim((string)($institutionId ?? ''));
    if ($id === '' || !preg_match('/^[A-Za-z0-9._\-]{1,50}$/', $id)) return 'inst_default';
    return $id;
}

function oxyfitDemoDefaultBranch(PDO $db, string $institutionId): string {
    try {
        $st = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND LOWER(COALESCE(status, 'active')) = 'active' ORDER BY COALESCE(isDefault, 0) DESC, COALESCE(sortOrder, 1) ASC, id ASC LIMIT 1");
        $st->execute([$institutionId]);
        $id = trim((string)$st->fetchColumn());
        if ($id !== '') return $id;
    } catch (Throwable $e) {}
    return 'HQ';
}

/** Insert a row using only whitelisted column names from internal seed arrays. */
function oxyfitDemoInsertRow(PDO $db, string $table, array $row): void {
    $cols = [];
    $marks = [];
    $vals = [];
    foreach ($row as $col => $val) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', (string)$col)) continue;
        $cols[] = "`{$col}`";
        $marks[] = '?';
        $vals[] = $val;
    }
    $sql = "INSERT INTO `{$table}` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $marks) . ')';
    $db->prepare($sql)->execute($vals);
}

function oxyfitDemoEnsureState(PDO $db, string $institutionId): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $st = $db->prepare("SELECT * FROM demo_data_state WHERE institutionId = ? LIMIT 1");
    $st->execute([$institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;
    $now = oxyfitDemoNow();
    try {
        $ins = $db->prepare("INSERT INTO demo_data_state (institutionId, autoRestoreEnabled, createdAt, updatedAt) VALUES (?, 1, ?, ?)");
        $ins->execute([$institutionId, $now, $now]);
    } catch (Throwable $e) {
        // Concurrent request may have inserted first.
    }
    $st->execute([$institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: [
        'institutionId' => $institutionId,
        'activeBatchId' => null,
        'autoRestoreEnabled' => 1,
        'lastImportedAt' => null,
        'lastRestoredAt' => null,
        'lastDeletedAt' => null,
        'lastRunAt' => null,
        'lastRunStatus' => null,
        'lastRunMessage' => null,
        'nextRestoreAt' => null,
        'lockOwner' => null,
        'lockExpiresAt' => null,
    ];
}

function oxyfitDemoUpdateState(PDO $db, string $institutionId, array $fields): void {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    oxyfitDemoEnsureState($db, $institutionId);
    $allowed = ['activeBatchId', 'autoRestoreEnabled', 'lastImportedAt', 'lastRestoredAt', 'lastDeletedAt', 'lastRunAt', 'lastRunStatus', 'lastRunMessage', 'nextRestoreAt', 'lockOwner', 'lockExpiresAt', 'updatedAt', 'restoreCount'];
    $set = [];
    $vals = [];
    foreach ($fields as $k => $v) {
        if (!in_array($k, $allowed, true)) continue;
        $set[] = "`{$k}` = ?";
        $vals[] = $v;
    }
    if (!$set) return;
    if (!in_array('updatedAt', array_keys($fields), true)) {
        $set[] = "`updatedAt` = ?";
        $vals[] = oxyfitDemoNow();
    }
    $vals[] = $institutionId;
    $db->prepare("UPDATE demo_data_state SET " . implode(', ', $set) . " WHERE institutionId = ?")->execute($vals);
}

function oxyfitDemoRecordRun(PDO $db, string $institutionId, string $runType, string $triggerSource, string $status, string $message, array $stats = [], ?string $batchId = null, ?string $actor = null): void {
    try {
        $now = oxyfitDemoNow();
        $id = 'demorun_' . str_replace('.', '', uniqid('', true)) . '_' . bin2hex(random_bytes(3));
        $db->prepare("INSERT INTO demo_data_runs (id, institutionId, batchId, runType, triggerSource, status, message, statsJson, actor, startedAt, completedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $institutionId, $batchId, $runType, $triggerSource, $status, $message, json_encode($stats, JSON_UNESCAPED_SLASHES), $actor, $now, $now]);
    } catch (Throwable $e) {
        error_log('[Demo Data Run Log] ' . $e->getMessage());
    }
}

function oxyfitDemoAcquireLock(PDO $db, string $institutionId, string $owner, int $ttlSeconds = 300): bool {
    oxyfitDemoEnsureState($db, $institutionId);
    $now = oxyfitDemoNow();
    $expires = date('c', time() + $ttlSeconds);
    try {
        $st = $db->prepare("UPDATE demo_data_state SET lockOwner = ?, lockExpiresAt = ?, updatedAt = ? WHERE institutionId = ? AND (lockOwner IS NULL OR lockOwner = '' OR lockExpiresAt IS NULL OR lockExpiresAt < ?)");
        $st->execute([$owner, $expires, $now, $institutionId, $now]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function oxyfitDemoReleaseLock(PDO $db, string $institutionId, string $owner): void {
    try {
        $db->prepare("UPDATE demo_data_state SET lockOwner = NULL, lockExpiresAt = NULL, updatedAt = ? WHERE institutionId = ? AND lockOwner = ?")
            ->execute([oxyfitDemoNow(), $institutionId, $owner]);
    } catch (Throwable $e) {}
}

/** Delete demo rows. $batchId = null removes every marked demo row for the tenant. */
function oxyfitDemoCleanupRows(PDO $db, string $institutionId, ?string $batchId = null): array {
    $deleted = [];
    foreach (oxyfitDemoMarkedTables() as $table) {
        if (!oxyfitDemoTableExists($db, $table) || !oxyfitDemoColumnExists($db, $table, 'isDemo') || !oxyfitDemoColumnExists($db, $table, 'demoBatchId')) {
            $deleted[$table] = 0;
            continue;
        }
        if ($batchId !== null) {
            $st = $db->prepare("DELETE FROM `{$table}` WHERE isDemo = 1 AND demoBatchId = ? AND institutionId = ?");
            $st->execute([$batchId, $institutionId]);
        } else {
            $st = $db->prepare("DELETE FROM `{$table}` WHERE isDemo = 1 AND institutionId = ?");
            $st->execute([$institutionId]);
        }
        $deleted[$table] = $st->rowCount();
    }
    return $deleted;
}

/**
 * Create a complete fresh demo batch with exactly five records per category and
 * valid internal relationships. Replaces the active batch atomically when present.
 * If $skipIfActive is true and an active batch exists, returns idempotently unchanged.
 */
function oxyfitDemoImport(PDO $db, string $institutionId = 'inst_default', string $source = 'manual', ?string $actor = null, bool $skipIfActive = false, string $runType = 'import'): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $state = oxyfitDemoEnsureState($db, $institutionId);
    $existingBatchId = trim((string)($state['activeBatchId'] ?? ''));
    if ($skipIfActive && $existingBatchId !== '') {
        return ['success' => true, 'skipped' => true, 'batchId' => $existingBatchId, 'message' => 'Demo data already present; skipped duplicate import.', 'counts' => oxyfitDemoCounts($db, $institutionId)];
    }

    $owner = 'import_' . getmypid() . '_' . bin2hex(random_bytes(4));
    if (!oxyfitDemoAcquireLock($db, $institutionId, $owner)) {
        return ['success' => false, 'error' => 'Another demo data operation is currently running. Please try again shortly.'];
    }

    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        // Remove the previous active demo batch only (marker-scoped).
        if ($existingBatchId !== '') {
            oxyfitDemoCleanupRows($db, $institutionId, $existingBatchId);
            $db->prepare("UPDATE demo_data_batches SET status = 'replaced', replacedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([oxyfitDemoNow(), $existingBatchId, $institutionId]);
        }

        $now = oxyfitDemoNow();
        $batchId = 'demo_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $short = substr($batchId, -8);
        $branchId = oxyfitDemoDefaultBranch($db, $institutionId);
        $today = date('Y-m-d');

        $db->prepare("INSERT INTO demo_data_batches (id, institutionId, label, source, actor, status, recordCount, createdAt) VALUES (?, ?, ?, ?, ?, 'active', 0, ?)")
            ->execute([$batchId, $institutionId, 'Demo dataset ' . gmdate('Y-m-d H:i') . ' UTC', $source, $actor, $now]);

        $base = ['institutionId' => $institutionId, 'isDemo' => 1, 'demoBatchId' => $batchId];
        $counts = array_fill_keys(oxyfitDemoMarkedTables(), 0);

        // 1. Members (5)
        $studentIds = [];
        $studentNames = [];
        $memberSeed = [
            ['Demo Member One', 'Female', 'White Belt', 'Monthly'],
            ['Demo Member Two', 'Male', 'Yellow Belt', 'Quarterly'],
            ['Demo Member Three', 'Female', 'Orange Belt', 'Half-Yearly'],
            ['Demo Member Four', 'Male', 'Green Belt', 'Monthly'],
            ['Demo Member Five', 'Female', 'Blue Belt', 'Annual'],
        ];
        foreach ($memberSeed as $i => $m) {
            $n = $i + 1;
            $sid = "demo_{$short}_std_{$n}";
            $studentIds[] = $sid;
            $studentNames[] = $m[0];
            oxyfitDemoInsertRow($db, 'students', array_merge($base, [
                'id' => $sid,
                'studentId' => "DEMO-{$short}-" . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'name' => $m[0],
                'firstName' => 'Demo',
                'lastName' => 'Member ' . $n,
                'gender' => $m[1],
                'dob' => '199' . (2 + $i) . '-0' . ($i + 1) . '-1' . $n,
                'bloodGroup' => ['O+', 'A+', 'B+', 'AB+', 'O-'][$i],
                'belt' => $m[2],
                'phone' => '90000000' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'email' => "demo.member{$n}@example.test",
                'parentName' => 'Demo Guardian ' . $n,
                'emergName' => 'Demo Guardian ' . $n,
                'emergPhone' => '90000001' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'city' => 'Demo City',
                'state' => 'Demo State',
                'pincode' => '00000' . $n,
                'accountStatus' => 'active',
                'branchId' => $branchId,
                'joinDate' => date('Y-m-d', strtotime('-' . (30 * $n) . ' days')),
                'matHours' => 10 * $n,
                'monthlyFee' => 2500.00,
                'dueAmount' => $n % 2 === 0 ? 0.00 : 500.00,
                'feeStatus' => $n % 2 === 0 ? 'current' : 'due',
                'status' => 'present',
                'membershipPlan' => $m[3],
                'notes' => 'Demo record — safe to delete from System → Demo Data Management.',
                'isDemo' => 1,
                'demoBatchId' => $batchId,
                'createdAt' => $now,
                'updatedAt' => $now,
            ]));
            $counts['students']++;
        }

        // 2. Attendance (5)
        foreach ($studentIds as $i => $sid) {
            oxyfitDemoInsertRow($db, 'attendance', array_merge($base, [
                'id' => "demo_{$short}_att_" . ($i + 1),
                'date' => $today,
                'studentId' => $sid,
                'studentName' => $studentNames[$i],
                'branchId' => $branchId,
                'time' => sprintf('07:%02d', 15 + $i),
                'status' => 'present',
                'checkInBy' => 'demo_manager',
                'checkInAt' => $now,
                'createdAt' => $now,
                'updatedAt' => $now,
            ]));
            $counts['attendance']++;
        }

        // 3. Fee payments (5)
        $financeIds = [];
        foreach ($studentIds as $i => $sid) {
            $n = $i + 1;
            $fid = "demo_{$short}_fin_{$n}";
            $financeIds[] = $fid;
            $amount = 2500.00;
            oxyfitDemoInsertRow($db, 'financials', array_merge($base, [
                'id' => $fid,
                'invoiceId' => "DEMO-{$short}-INV-{$n}",
                'date' => date('Y-m-d', strtotime('-' . $i . ' days')),
                'studentId' => $sid,
                'studentName' => $studentNames[$i],
                'branchId' => $branchId,
                'feeType' => 'tuition',
                'category' => 'Tuition Fee',
                'amount' => $amount,
                'origAmount' => $amount,
                'discount' => 0,
                'finalPaid' => $amount,
                'paymentMethod' => 'UPI',
                'transactionRef' => "DEMOUPI{$short}{$n}",
                'referenceKey' => "demo:{$batchId}:fin:{$n}",
                'notes' => 'Demo fee payment record.',
                'status' => 'PAID',
                'createdBy' => 'demo_manager',
                'createdAt' => $now,
            ]));
            $counts['financials']++;
        }

        // 4. Vendors (5)
        $vendorIds = [];
        $vendorNames = [];
        $vendorSeed = [
            ['Demo Sports Gear Vendor', 'Equipment'],
            ['Demo Uniform Supplier', 'Uniforms'],
            ['Demo Mats & Flooring', 'Equipment'],
            ['Demo Cleaning Services', 'Maintenance'],
            ['Demo Snacks & Beverages', 'Pantry'],
        ];
        foreach ($vendorSeed as $i => $v) {
            $n = $i + 1;
            $vid = "demo_{$short}_vendor_{$n}";
            $vendorIds[] = $vid;
            $vendorNames[] = $v[0];
            oxyfitDemoInsertRow($db, 'vendors', array_merge($base, [
                'id' => $vid,
                'branchId' => $branchId,
                'name' => $v[0],
                'category' => $v[1],
                'phone' => '90000002' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'email' => "demo.vendor{$n}@example.test",
                'gstNumber' => 'DEMOGST' . $short . $n,
                'address' => 'Demo Vendor Address ' . $n,
                'status' => 'active',
                'createdAt' => $now,
            ]));
            $counts['vendors']++;
        }

        // 5. Expenses (5) — linked to demo vendors
        foreach ($vendorIds as $i => $vid) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'expenses', array_merge($base, [
                'id' => "demo_{$short}_exp_{$n}",
                'expenseId' => "DEMO-{$short}-EXP-{$n}",
                'date' => date('Y-m-d', strtotime('-' . ($i + 1) . ' days')),
                'category' => $vendorSeed[$i][1],
                'vendorId' => $vid,
                'vendor' => $vendorNames[$i],
                'description' => 'Demo expense entry ' . $n . ' (' . $vendorNames[$i] . ')',
                'amount' => 500.00 * $n,
                'branchId' => $branchId,
                'approvalStatus' => 'approved',
                'approvedBy' => 'demo_manager',
                'approvedAt' => $now,
                'status' => 'paid',
                'createdBy' => 'demo_manager',
                'createdAt' => $now,
            ]));
            $counts['expenses']++;
        }

        // 6. Training schedules (5)
        $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
        foreach ($days as $i => $day) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'training_schedules', array_merge($base, [
                'id' => "demo_{$short}_sched_{$n}",
                'branchId' => $branchId,
                'dayOfWeek' => $day,
                'startTime' => '17:30',
                'endTime' => '19:00',
                'sessionTitle' => 'Demo Training Session ' . $n,
                'programFocus' => ['Basics', 'Kata', 'Sparring', 'Fitness', 'Weapons'][$i],
                'instructorName' => 'Demo Coach ' . $n,
                'isActive' => 1,
                'sortOrder' => $n,
                'updatedBy' => 'demo_manager',
                'updatedAt' => $now,
            ]));
            $counts['training_schedules']++;
        }

        // 7. Training batches (5)
        $batchIds = [];
        foreach ($studentIds as $i => $sid) {
            $n = $i + 1;
            $bid = "demo_{$short}_batch_{$n}";
            $batchIds[] = $bid;
            oxyfitDemoInsertRow($db, 'training_batches', array_merge($base, [
                'id' => $bid,
                'branchId' => $branchId,
                'name' => 'Demo Batch ' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'code' => "DEMO-{$short}-B{$n}",
                'program' => 'Demo Foundation Program',
                'levelLabel' => ['Beginner', 'Intermediate', 'Advanced', 'Kids', 'Adults'][$i],
                'coachName' => 'Demo Coach ' . $n,
                'capacity' => 20,
                'scheduleJson' => json_encode([['day' => $days[$i], 'startTime' => '17:30', 'endTime' => '19:00']]),
                'status' => 'active',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]));
            $counts['training_batches']++;
        }

        // 8. Batch members (5) — links demo batches to demo students
        foreach ($batchIds as $i => $bid) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'batch_members', array_merge($base, [
                'id' => "demo_{$short}_bm_{$n}",
                'batchId' => $bid,
                'studentId' => $studentIds[$i],
                'assignedAt' => $now,
                'status' => 'active',
            ]));
            $counts['batch_members']++;
        }

        // 9. Enquiries (5)
        $enquiryStatuses = ['new', 'follow_up', 'contacted', 'qualified', 'follow_up'];
        foreach ($enquiryStatuses as $i => $status) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'enquiries', array_merge($base, [
                'id' => "demo_{$short}_enq_{$n}",
                'enquiryId' => "DEMO-{$short}-ENQ-{$n}",
                'branchId' => $branchId,
                'name' => 'Demo Enquiry ' . $n,
                'phone' => '90000003' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'email' => "demo.enquiry{$n}@example.test",
                'source' => ['website', 'walk_in', 'referral', 'social', 'website'][$i],
                'interest' => ['Membership', 'Belt Exam', 'Personal Training', 'Kids Program', 'Fitness'][$i],
                'status' => $status,
                'priority' => $i % 2 === 0 ? 'normal' : 'high',
                'assignedName' => 'Demo Staff ' . $n,
                'nextFollowUpAt' => date('c', strtotime('+' . ($i + 1) . ' days')),
                'notes' => 'Demo CRM enquiry record.',
                'createdBy' => 'demo_manager',
                'createdAt' => $now,
                'updatedAt' => $now,
            ]));
            $counts['enquiries']++;
        }

        // 10. Belt exams (5) — linked to demo students
        $belts = [
            ['White Belt', 'Yellow Belt'],
            ['Yellow Belt', 'Orange Belt'],
            ['Orange Belt', 'Green Belt'],
            ['Green Belt', 'Blue Belt'],
            ['Blue Belt', 'Purple Belt'],
        ];
        foreach ($studentIds as $i => $sid) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'belt_exams', array_merge($base, [
                'id' => "demo_{$short}_exam_{$n}",
                'examAppId' => "DEMO-{$short}-EXAM-{$n}",
                'studentId' => $sid,
                'candidateName' => $studentNames[$i],
                'dojoBranch' => $branchId,
                'joinDate' => date('Y-m-d', strtotime('-' . (30 * $n) . ' days')),
                'matHours' => 10 * $n,
                'currentBelt' => $belts[$i][0],
                'targetBelt' => $belts[$i][1],
                'instructorRec' => 'Demo coach recommendation for belt promotion.',
                'notes' => 'Demo belt exam application.',
                'status' => 'pending',
                'submittedAt' => $now,
                'createdAt' => $now,
            ]));
            $counts['belt_exams']++;
        }

        // 11. Pending admissions (5)
        foreach ($studentNames as $i => $name) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'pending_admissions', array_merge($base, [
                'id' => "demo_{$short}_padm_{$n}",
                'applicationId' => "DEMO-{$short}-ADM-{$n}",
                'name' => 'Demo Applicant ' . $n,
                'firstName' => 'Demo',
                'lastName' => 'Applicant ' . $n,
                'email' => "demo.applicant{$n}@example.test",
                'phone' => '90000004' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'branchId' => $branchId,
                'gender' => $i % 2 === 0 ? 'Female' : 'Male',
                'dob' => '200' . $i . '-0' . ($i + 1) . '-1' . $n,
                'bloodGroup' => 'O+',
                'belt' => 'White Belt',
                'membershipPlan' => 'Monthly',
                'admissionDate' => $today,
                'parentName' => 'Demo Parent ' . $n,
                'emergName' => 'Demo Parent ' . $n,
                'emergPhone' => '90000005' . str_pad((string)$n, 2, '0', STR_PAD_LEFT),
                'city' => 'Demo City',
                'state' => 'Demo State',
                'pincode' => '00010' . $n,
                'status' => 'pending',
                'submittedAt' => $now,
                'createdAt' => $now,
            ]));
            $counts['pending_admissions']++;
        }

        // 12. Financial ledger (5) — linked to demo fee payments
        foreach ($financeIds as $i => $fid) {
            $n = $i + 1;
            oxyfitDemoInsertRow($db, 'financial_ledger', array_merge($base, [
                'id' => "demo_{$short}_led_{$n}",
                'branchId' => $branchId,
                'entryNo' => "DEMO-{$short}-LED-{$n}",
                'txnDate' => date('Y-m-d', strtotime('-' . $i . ' days')),
                'entryType' => 'income',
                'category' => 'Tuition Fee',
                'sourceType' => 'fee',
                'sourceId' => $fid,
                'referenceKey' => "demo:{$batchId}:ledger:{$n}",
                'description' => 'Demo fee payment ledger entry ' . $n,
                'partyName' => $studentNames[$i],
                'paymentMethod' => 'UPI',
                'amount' => 2500.00,
                'status' => 'posted',
                'createdBy' => 'demo_manager',
                'createdAt' => $now,
            ]));
            $counts['financial_ledger']++;
        }

        $total = array_sum($counts);
        $db->prepare("UPDATE demo_data_batches SET recordCount = ? WHERE id = ?")->execute([$total, $batchId]);

        $nextRestore = date('c', time() + 3600);
        oxyfitDemoUpdateState($db, $institutionId, [
            'activeBatchId' => $batchId,
            'lastImportedAt' => $now,
            'lastRestoredAt' => $runType === 'import' ? ($state['lastRestoredAt'] ?? null) : $now,
            'lastRunAt' => $now,
            'lastRunStatus' => 'success',
            'lastRunMessage' => $total . ' demo records imported in batch ' . $batchId . '.',
            'nextRestoreAt' => $nextRestore,
        ]);
        oxyfitDemoRecordRun($db, $institutionId, $runType, $source, 'success', "Imported {$total} demo records (5 per category).", ['counts' => $counts, 'total' => $total], $batchId, $actor);

        if ($startedTx && $db->inTransaction()) {
            $db->commit();
        }
        oxyfitDemoReleaseLock($db, $institutionId, $owner);

        return ['success' => true, 'batchId' => $batchId, 'message' => "Imported {$total} demo records across " . count($counts) . ' categories.', 'counts' => $counts, 'total' => $total];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        oxyfitDemoReleaseLock($db, $institutionId, $owner);
        $msg = 'Demo import failed: ' . $e->getMessage();
        try {
            oxyfitDemoUpdateState($db, $institutionId, ['lastRunAt' => oxyfitDemoNow(), 'lastRunStatus' => 'failed', 'lastRunMessage' => $msg]);
            oxyfitDemoRecordRun($db, $institutionId, $runType, $source, 'failed', $msg, [], $existingBatchId ?: null, $actor);
        } catch (Throwable $ignored) {}
        return ['success' => false, 'error' => $msg];
    }
}

/** Delete every marked demo row for the tenant (never genuine records). */
function oxyfitDemoDelete(PDO $db, string $institutionId = 'inst_default', string $source = 'manual', ?string $actor = null): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $state = oxyfitDemoEnsureState($db, $institutionId);
    $owner = 'delete_' . getmypid() . '_' . bin2hex(random_bytes(4));
    if (!oxyfitDemoAcquireLock($db, $institutionId, $owner)) {
        return ['success' => false, 'error' => 'Another demo data operation is currently running. Please try again shortly.'];
    }
    $startedTx = false;
    try {
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }
        $deleted = oxyfitDemoCleanupRows($db, $institutionId, null);
        $db->prepare("UPDATE demo_data_batches SET status = 'deleted', deletedAt = ? WHERE institutionId = ? AND status = 'active'")
            ->execute([oxyfitDemoNow(), $institutionId]);
        $totalDeleted = array_sum($deleted);
        $now = oxyfitDemoNow();
        oxyfitDemoUpdateState($db, $institutionId, [
            'activeBatchId' => null,
            'lastDeletedAt' => $now,
            'lastRunAt' => $now,
            'lastRunStatus' => 'success',
            'lastRunMessage' => "Deleted {$totalDeleted} demo records. Genuine records were not touched.",
            'nextRestoreAt' => null,
        ]);
        oxyfitDemoRecordRun($db, $institutionId, 'delete', $source, 'success', "Deleted {$totalDeleted} marked demo records.", ['deleted' => $deleted, 'total' => $totalDeleted], $state['activeBatchId'] ?? null, $actor);
        if ($startedTx && $db->inTransaction()) $db->commit();
        oxyfitDemoReleaseLock($db, $institutionId, $owner);
        return ['success' => true, 'message' => "Deleted {$totalDeleted} demo records. Genuine records were not touched.", 'deleted' => $deleted, 'total' => $totalDeleted];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) $db->rollBack();
        oxyfitDemoReleaseLock($db, $institutionId, $owner);
        $msg = 'Demo delete failed: ' . $e->getMessage();
        try {
            oxyfitDemoUpdateState($db, $institutionId, ['lastRunAt' => oxyfitDemoNow(), 'lastRunStatus' => 'failed', 'lastRunMessage' => $msg]);
            oxyfitDemoRecordRun($db, $institutionId, 'delete', $source, 'failed', $msg, [], null, $actor);
        } catch (Throwable $ignored) {}
        return ['success' => false, 'error' => $msg];
    }
}

/** Per-table demo counts for the tenant. */
function oxyfitDemoCounts(PDO $db, string $institutionId): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $counts = [];
    foreach (oxyfitDemoTables() as $table => $meta) {
        $n = 0;
        if (oxyfitDemoTableExists($db, $table) && oxyfitDemoColumnExists($db, $table, 'isDemo')) {
            try {
                $st = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE isDemo = 1 AND institutionId = ?");
                $st->execute([$institutionId]);
                $n = (int)$st->fetchColumn();
            } catch (Throwable $e) {}
        }
        $counts[$table] = $n;
    }
    return $counts;
}

/** Full status payload for ROOT UI and API. */
function oxyfitDemoStatus(PDO $db, string $institutionId = 'inst_default'): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $state = oxyfitDemoEnsureState($db, $institutionId);
    $counts = oxyfitDemoCounts($db, $institutionId);
    $total = array_sum($counts);
    $activeBatch = null;
    $activeBatchId = trim((string)($state['activeBatchId'] ?? ''));
    try {
        if ($activeBatchId !== '') {
            $st = $db->prepare("SELECT * FROM demo_data_batches WHERE id = ? AND institutionId = ? LIMIT 1");
            $st->execute([$activeBatchId, $institutionId]);
            $activeBatch = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $e) {}
    $categories = [];
    foreach (oxyfitDemoTables() as $table => $meta) {
        $categories[] = [
            'table' => $table,
            'label' => $meta['label'],
            'icon' => $meta['icon'],
            'group' => $meta['group'],
            'count' => $counts[$table] ?? 0,
        ];
    }
    $runs = [];
    try {
        $st = $db->prepare("SELECT * FROM demo_data_runs WHERE institutionId = ? ORDER BY completedAt DESC LIMIT 10");
        $st->execute([$institutionId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $stats = json_decode((string)($r['statsJson'] ?? ''), true);
            $runs[] = [
                'id' => $r['id'],
                'batchId' => $r['batchId'],
                'runType' => $r['runType'],
                'triggerSource' => $r['triggerSource'],
                'status' => $r['status'],
                'message' => $r['message'],
                'actor' => $r['actor'],
                'total' => is_array($stats) ? (int)($stats['total'] ?? 0) : 0,
                'startedAt' => $r['startedAt'],
                'completedAt' => $r['completedAt'],
            ];
        }
    } catch (Throwable $e) {}
    return [
        'success' => true,
        'institutionId' => $institutionId,
        'active' => $total > 0 && $activeBatchId !== '',
        'activeBatchId' => $activeBatchId !== '' ? $activeBatchId : null,
        'activeBatch' => $activeBatch,
        'autoRestoreEnabled' => (int)($state['autoRestoreEnabled'] ?? 0) === 1,
        'lastImportedAt' => $state['lastImportedAt'] ?? null,
        'lastRestoredAt' => $state['lastRestoredAt'] ?? null,
        'lastDeletedAt' => $state['lastDeletedAt'] ?? null,
        'lastRunAt' => $state['lastRunAt'] ?? null,
        'lastRunStatus' => $state['lastRunStatus'] ?? null,
        'lastRunMessage' => $state['lastRunMessage'] ?? null,
        'nextRestoreAt' => $state['nextRestoreAt'] ?? null,
        'running' => !empty($state['lockOwner']) && !empty($state['lockExpiresAt']) && $state['lockExpiresAt'] >= oxyfitDemoNow(),
        'total' => $total,
        'counts' => $counts,
        'categories' => $categories,
        'recentRuns' => $runs,
        'restoreIntervalMinutes' => 60,
    ];
}

function oxyfitDemoSetAutoRestore(PDO $db, string $institutionId, bool $enabled): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $state = oxyfitDemoEnsureState($db, $institutionId);
    $now = oxyfitDemoNow();
    $next = null;
    if ($enabled) {
        $next = !empty($state['activeBatchId']) ? date('c', time() + 3600) : null;
    }
    oxyfitDemoUpdateState($db, $institutionId, [
        'autoRestoreEnabled' => $enabled ? 1 : 0,
        'nextRestoreAt' => $next,
        'lastRunMessage' => $enabled ? 'Automatic hourly restoration enabled.' : 'Automatic hourly restoration disabled.',
    ]);
    return ['success' => true, 'autoRestoreEnabled' => $enabled, 'nextRestoreAt' => $next, 'message' => $enabled ? 'Automatic hourly demo restoration enabled.' : 'Automatic hourly demo restoration disabled.'];
}

/**
 * Run a restoration when due (scheduled) or immediately (manual / $force).
 * Idempotent: a scheduled run within the 1-hour window does nothing.
 */
function oxyfitDemoRunRestore(PDO $db, string $institutionId = 'inst_default', string $source = 'manual', ?string $actor = null, bool $force = false): array {
    $institutionId = oxyfitDemoNormalizeInstitution($institutionId);
    $state = oxyfitDemoEnsureState($db, $institutionId);
    $now = oxyfitDemoNow();
    $autoEnabled = (int)($state['autoRestoreEnabled'] ?? 0) === 1;
    $activeBatchId = trim((string)($state['activeBatchId'] ?? ''));
    if (!$force) {
        if (!$autoEnabled) {
            return ['success' => true, 'skipped' => true, 'reason' => 'disabled', 'message' => 'Automatic demo restoration is disabled.'];
        }
        if ($activeBatchId === '') {
            oxyfitDemoRecordRun($db, $institutionId, 'hourly_restore', $source, 'skipped', 'No active demo dataset to restore.', [], null, $actor);
            return ['success' => true, 'skipped' => true, 'reason' => 'no_active_demo', 'message' => 'No active demo dataset to restore.'];
        }
        $next = trim((string)($state['nextRestoreAt'] ?? ''));
        if ($next !== '' && $next > $now) {
            return ['success' => true, 'skipped' => true, 'reason' => 'not_due', 'message' => 'Next demo restoration is due at ' . $next . '.', 'nextRestoreAt' => $next];
        }
    }
    $runType = $force ? 'manual_restore' : 'hourly_restore';
    $res = oxyfitDemoImport($db, $institutionId, $source, $actor, false, $runType);
    if (!empty($res['success'])) {
        $nextRestore = date('c', time() + 3600);
        oxyfitDemoUpdateState($db, $institutionId, ['nextRestoreAt' => $nextRestore]);
        $res['nextRestoreAt'] = $nextRestore;
    }
    return $res;
}

/** Hourly cron entry used by api/cron.php. Restores every tenant that is due. */
function oxyfitDemoCronTick(PDO $db): array {
    $institutions = [];
    try {
        $institutions = $db->query("SELECT institutionId FROM demo_data_state")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {}
    $institutions = array_values(array_filter(array_map(static fn($v) => oxyfitDemoNormalizeInstitution($v), $institutions)));
    if (empty($institutions)) $institutions = ['inst_default'];

    $results = [];
    $ranCount = 0;
    $failedCount = 0;
    $messages = [];
    foreach ($institutions as $instId) {
        try {
            $state = oxyfitDemoEnsureState($db, $instId);
            $res = oxyfitDemoRunRestore($db, $instId, 'cron', null, false);
            $ran = empty($res['skipped']);
            $ok = !empty($res['success']);
            if ($ran) $ranCount++;
            if (!$ok) $failedCount++;
            $msg = $res['message'] ?? ($res['error'] ?? '');
            if ($msg !== '') $messages[] = $instId . ': ' . $msg;
            $results[] = [
                'institutionId' => $instId,
                'ran' => $ran,
                'skipped' => !$ran,
                'reason' => $res['reason'] ?? '',
                'status' => $ok ? ($ran ? 'success' : (($res['reason'] ?? '') === 'disabled' ? 'disabled' : 'skipped')) : 'failed',
                'message' => $msg,
                'nextRestoreAt' => $res['nextRestoreAt'] ?? ($state['nextRestoreAt'] ?? null),
            ];
        } catch (Throwable $e) {
            $failedCount++;
            $msg = 'Demo cron tick failed: ' . $e->getMessage();
            try {
                oxyfitDemoUpdateState($db, $instId, ['lastRunAt' => oxyfitDemoNow(), 'lastRunStatus' => 'failed', 'lastRunMessage' => $msg]);
                oxyfitDemoRecordRun($db, $instId, 'hourly_restore', 'cron', 'failed', $msg, [], null, null);
            } catch (Throwable $ignored) {}
            $messages[] = $instId . ': ' . $msg;
            $results[] = [
                'institutionId' => $instId,
                'ran' => true,
                'skipped' => false,
                'reason' => 'exception',
                'status' => 'failed',
                'message' => $msg,
                'nextRestoreAt' => null,
            ];
        }
    }

    $first = $results[0] ?? [
        'institutionId' => 'inst_default',
        'ran' => false,
        'skipped' => true,
        'reason' => 'none',
        'status' => 'skipped',
        'message' => '',
        'nextRestoreAt' => null,
    ];
    $first['ran'] = $ranCount > 0;
    $first['skipped'] = $ranCount === 0;
    $first['status'] = $failedCount > 0 ? 'failed' : ($ranCount > 0 ? 'success' : $first['status']);
    $first['message'] = implode(' | ', $messages);
    $first['tenants'] = $results;
    return $first;
}

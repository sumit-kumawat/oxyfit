<?php
/**
 * CRM enquiry / lead / follow-up service.
 * Separate from support tickets (technical support).
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/../business_categories.php';

function generateEnquiryId($institutionId = 'inst_default', $branchId = 'HQ') {
    if (function_exists('generateFormattedEcosystemId')) {
        try {
            return generateFormattedEcosystemId('ticket', $branchId, $institutionId);
        } catch (Throwable $e) {}
    }
    return 'ENQ' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

function createEnquiry(PDO $db, array $data, array $actor = []) {
    $now = date('c');
    $instId = trim((string)($data['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default'))) ?: 'inst_default';
    $branchId = oxyfitNormalizeBranchId($db, $data['branchId'] ?? ($actor['branchId'] ?? ''), $instId);
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Enquiry name is required.');
    }
    $id = 'enq_' . bin2hex(random_bytes(8));
    $enquiryId = trim((string)($data['enquiryId'] ?? '')) ?: generateEnquiryId($instId, $branchId);
    $status = normalizeEnquiryStatus($data['status'] ?? 'new');
    $assignedTo = trim((string)($data['assignedTo'] ?? ''));
    $assignedName = trim((string)($data['assignedName'] ?? ''));
    if ($assignedTo !== '' && $assignedName === '') {
        try {
            $u = $db->prepare("SELECT name FROM users WHERE id = ? OR username = ? LIMIT 1");
            $u->execute([$assignedTo, $assignedTo]);
            $assignedName = (string)($u->fetchColumn() ?: '');
        } catch (Throwable $e) {}
    }

    $stmt = $db->prepare("INSERT INTO enquiries (id, enquiryId, institutionId, branchId, name, phone, email, source, interest, status, priority, assignedTo, assignedName, ownerUserId, nextFollowUpAt, notes, tagsJson, customJson, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $id,
        $enquiryId,
        $instId,
        $branchId,
        $name,
        trim((string)($data['phone'] ?? '')),
        trim((string)($data['email'] ?? '')),
        trim((string)($data['source'] ?? 'walk_in')) ?: 'walk_in',
        trim((string)($data['interest'] ?? '')),
        $status,
        trim((string)($data['priority'] ?? 'normal')) ?: 'normal',
        $assignedTo !== '' ? $assignedTo : null,
        $assignedName !== '' ? $assignedName : null,
        trim((string)($data['ownerUserId'] ?? ($actor['id'] ?? ''))) ?: null,
        trim((string)($data['nextFollowUpAt'] ?? '')) ?: null,
        trim((string)($data['notes'] ?? '')),
        !empty($data['tags']) ? json_encode($data['tags']) : null,
        !empty($data['custom']) ? json_encode($data['custom']) : null,
        $actor['username'] ?? ($actor['name'] ?? 'system'),
        $now,
        $now
    ]);

    addEnquiryActivity($db, [
        'enquiryId' => $id,
        'institutionId' => $instId,
        'branchId' => $branchId,
        'activityType' => 'created',
        'statusTo' => $status,
        'note' => 'Enquiry registered.',
        'nextFollowUpAt' => $data['nextFollowUpAt'] ?? null
    ], $actor);

    return getEnquiryById($db, $id, $instId);
}

function getEnquiryById(PDO $db, $idOrCode, $institutionId = null) {
    $sql = "SELECT * FROM enquiries WHERE (id = ? OR enquiryId = ?)";
    $params = [$idOrCode, $idOrCode];
    if ($institutionId) {
        $sql .= " AND institutionId = ?";
        $params[] = $institutionId;
    }
    $sql .= " LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['tags'] = !empty($row['tagsJson']) ? (json_decode($row['tagsJson'], true) ?: []) : [];
    $row['custom'] = !empty($row['customJson']) ? (json_decode($row['customJson'], true) ?: []) : [];
    return $row;
}

function listEnquiries(PDO $db, array $filters = []) {
    $where = ['1=1'];
    $params = [];
    if (!empty($filters['institutionId'])) {
        $where[] = 'institutionId = ?';
        $params[] = $filters['institutionId'];
    }
    if (!empty($filters['branchId']) && $filters['branchId'] !== 'all') {
        $where[] = 'branchId = ?';
        $params[] = $filters['branchId'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'status = ?';
        $params[] = normalizeEnquiryStatus($filters['status']);
    }
    if (!empty($filters['assignedTo'])) {
        $where[] = 'assignedTo = ?';
        $params[] = $filters['assignedTo'];
    }
    if (!empty($filters['q'])) {
        $where[] = '(name LIKE ? OR phone LIKE ? OR email LIKE ? OR enquiryId LIKE ? OR interest LIKE ?)';
        $q = '%' . $filters['q'] . '%';
        array_push($params, $q, $q, $q, $q, $q);
    }
    if (!empty($filters['dueFollowUps'])) {
        $where[] = "nextFollowUpAt IS NOT NULL AND nextFollowUpAt <= ? AND status NOT IN ('converted', 'lost')";
        $params[] = date('c');
    }
    $sql = 'SELECT * FROM enquiries WHERE ' . implode(' AND ', $where) . ' ORDER BY CASE status WHEN "new" THEN 0 WHEN "follow_up" THEN 1 WHEN "in_progress" THEN 2 WHEN "interested" THEN 3 ELSE 4 END, COALESCE(nextFollowUpAt, updatedAt) ASC LIMIT ' . max(1, min(500, (int)($filters['limit'] ?? 200)));
    // SQLite uses single quotes for string literals in CASE; rewrite for SQLite
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql = str_replace(
            'CASE status WHEN "new" THEN 0 WHEN "follow_up" THEN 1 WHEN "in_progress" THEN 2 WHEN "interested" THEN 3 ELSE 4 END',
            "CASE status WHEN 'new' THEN 0 WHEN 'follow_up' THEN 1 WHEN 'in_progress' THEN 2 WHEN 'interested' THEN 3 ELSE 4 END",
            $sql
        );
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function enquiryPipelineSummary(PDO $db, $institutionId, $branchId = 'all') {
    $statuses = array_keys(getEnquiryPipelineStatuses());
    $summary = array_fill_keys($statuses, 0);
    $where = 'institutionId = ?';
    $params = [$institutionId];
    if ($branchId && $branchId !== 'all') {
        $where .= ' AND branchId = ?';
        $params[] = $branchId;
    }
    $stmt = $db->prepare("SELECT status, COUNT(*) AS cnt FROM enquiries WHERE {$where} GROUP BY status");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $st = normalizeEnquiryStatus($row['status'] ?? 'new');
        $summary[$st] = (int)($row['cnt'] ?? 0);
    }
    $dueStmt = $db->prepare("SELECT COUNT(*) FROM enquiries WHERE {$where} AND nextFollowUpAt IS NOT NULL AND nextFollowUpAt <= ? AND status NOT IN ('converted', 'lost')");
    $dueParams = $params;
    $dueParams[] = date('c');
    $dueStmt->execute($dueParams);
    $summary['due_followups'] = (int)$dueStmt->fetchColumn();
    $summary['total'] = array_sum(array_intersect_key($summary, array_flip($statuses)));
    return $summary;
}

function addEnquiryActivity(PDO $db, array $data, array $actor = []) {
    $id = 'ena_' . bin2hex(random_bytes(8));
    $now = date('c');
    $stmt = $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, statusFrom, statusTo, subject, note, nextFollowUpAt, channel, actorId, actorName, actorRole, metaJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $id,
        $data['enquiryId'],
        $data['institutionId'] ?? 'inst_default',
        $data['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null)),
        $data['activityType'] ?? 'note',
        $data['statusFrom'] ?? null,
        $data['statusTo'] ?? null,
        $data['subject'] ?? null,
        $data['note'] ?? null,
        !empty($data['nextFollowUpAt']) ? $data['nextFollowUpAt'] : null,
        $data['channel'] ?? null,
        $actor['id'] ?? null,
        $actor['name'] ?? ($actor['username'] ?? null),
        $actor['role'] ?? null,
        !empty($data['meta']) ? json_encode($data['meta']) : null,
        $now
    ]);
    return $id;
}

function updateEnquiry(PDO $db, $idOrCode, array $patch, array $actor = []) {
    $existing = getEnquiryById($db, $idOrCode, $patch['institutionId'] ?? ($actor['institutionId'] ?? null));
    if (!$existing) {
        throw new RuntimeException('Enquiry not found.');
    }
    $now = date('c');
    $fields = [];
    $params = [];
    $allowed = ['name', 'phone', 'email', 'source', 'interest', 'priority', 'assignedTo', 'assignedName', 'ownerUserId', 'nextFollowUpAt', 'notes', 'lostReason', 'branchId'];
    foreach ($allowed as $key) {
        if (array_key_exists($key, $patch)) {
            $fields[] = "{$key} = ?";
            $val = $patch[$key];
            $params[] = ($val === '' ? null : $val);
        }
    }
    if (isset($patch['tags'])) {
        $fields[] = 'tagsJson = ?';
        $params[] = json_encode($patch['tags']);
    }
    if (isset($patch['custom'])) {
        $fields[] = 'customJson = ?';
        $params[] = json_encode($patch['custom']);
    }

    $statusFrom = $existing['status'];
    $statusTo = null;
    if (isset($patch['status'])) {
        $statusTo = normalizeEnquiryStatus($patch['status']);
        $fields[] = 'status = ?';
        $params[] = $statusTo;
        if ($statusTo === 'converted') {
            $fields[] = 'convertedAt = ?';
            $params[] = $now;
            if (!empty($patch['convertedStudentId'])) {
                $fields[] = 'convertedStudentId = ?';
                $params[] = $patch['convertedStudentId'];
            }
            if (!empty($patch['convertedAdmissionId'])) {
                $fields[] = 'convertedAdmissionId = ?';
                $params[] = $patch['convertedAdmissionId'];
            }
        }
        if ($statusTo === 'lost' && empty($patch['lostReason']) && empty($existing['lostReason'])) {
            // allow empty; UI can require
        }
    }
    if (!empty($patch['markContacted'])) {
        $fields[] = 'lastContactedAt = ?';
        $params[] = $now;
    }

    if (empty($fields)) {
        return $existing;
    }
    $fields[] = 'updatedAt = ?';
    $params[] = $now;
    $params[] = $existing['id'];
    $db->prepare('UPDATE enquiries SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

    $activityType = 'updated';
    $note = trim((string)($patch['activityNote'] ?? 'Enquiry updated.'));
    if ($statusTo && $statusTo !== $statusFrom) {
        $activityType = 'status_change';
        $note = $note !== 'Enquiry updated.' ? $note : ('Status changed to ' . (getEnquiryPipelineStatuses()[$statusTo] ?? $statusTo));
    }
    if (!empty($patch['activityType'])) $activityType = $patch['activityType'];

    addEnquiryActivity($db, [
        'enquiryId' => $existing['id'],
        'institutionId' => $existing['institutionId'],
        'branchId' => $existing['branchId'],
        'activityType' => $activityType,
        'statusFrom' => $statusFrom,
        'statusTo' => $statusTo ?: $statusFrom,
        'note' => $note,
        'nextFollowUpAt' => $patch['nextFollowUpAt'] ?? null,
        'channel' => $patch['channel'] ?? null
    ], $actor);

    return getEnquiryById($db, $existing['id']);
}

function listEnquiryActivities(PDO $db, $enquiryId) {
    $stmt = $db->prepare("SELECT * FROM enquiry_activities WHERE enquiryId = ? ORDER BY createdAt DESC LIMIT 200");
    $stmt->execute([$enquiryId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function convertEnquiryToAdmission(PDO $db, $enquiryId, array $actor = [], array $extra = []) {
    $enq = getEnquiryById($db, $enquiryId, $actor['institutionId'] ?? null);
    if (!$enq) throw new RuntimeException('Enquiry not found.');
    if ($enq['status'] === 'converted') {
        return ['enquiry' => $enq, 'alreadyConverted' => true];
    }

    $now = date('c');
    $appId = function_exists('generateAdmissionId')
        ? generateAdmissionId($enq['branchId'], $enq['institutionId'])
        : ('ADM' . strtoupper(bin2hex(random_bytes(4))));

    $nameParts = preg_split('/\s+/', trim($enq['name']), 3);
    $firstName = $nameParts[0] ?? $enq['name'];
    $lastName = $nameParts[count($nameParts) - 1] ?? '';
    if (count($nameParts) === 1) $lastName = '';
    $middleName = count($nameParts) === 3 ? $nameParts[1] : '';

    $id = 'padm_' . bin2hex(random_bytes(6));
    // pending_admissions schema varies across installs — insert core columns only (no notes).
    $stmt = $db->prepare("INSERT INTO pending_admissions (id, institutionId, applicationId, name, firstName, middleName, lastName, email, phone, branchId, membershipPlan, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
    $stmt->execute([
        $id,
        $enq['institutionId'],
        $appId,
        $enq['name'],
        $firstName,
        $middleName,
        $lastName,
        $enq['email'],
        $enq['phone'],
        $enq['branchId'],
        $extra['membershipPlan'] ?? 'Monthly',
        $now,
        $now
    ]);

    $updated = updateEnquiry($db, $enq['id'], [
        'status' => 'converted',
        'convertedAdmissionId' => $appId,
        'activityNote' => 'Converted to admission ' . $appId,
        'activityType' => 'converted'
    ], $actor);

    return ['enquiry' => $updated, 'admissionId' => $appId, 'pendingAdmissionId' => $id];
}

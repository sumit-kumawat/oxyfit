<?php
/**
 * CRM enquiry / lead / follow-up service.
 * Separate from support tickets (technical support).
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/../business_categories.php';

function generateEnquiryId(PDO $db, $institutionId, $branchId) {
    try {
        return generateFormattedEcosystemId($db, 'enquiry', $branchId, $institutionId);
    } catch (Throwable $e) {
        error_log('[CRM] Ecosystem enquiry ID generation failed: ' . $e->getMessage());
    }
    return 'ENQ' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

class EnquiryDuplicateException extends RuntimeException {
    public array $duplicates;
    public function __construct(array $duplicates) {
        parent::__construct('An open enquiry already exists for this phone number or email.');
        $this->duplicates = $duplicates;
    }
}

/**
 * Open (not converted/lost) enquiries in the same organisation matching the phone
 * (last 10 digits) or email. Used to warn before registering a duplicate lead.
 */
function findDuplicateEnquiries(PDO $db, $institutionId, $phone, $email) {
    $digits = substr(preg_replace('/\D+/', '', (string)$phone), -10);
    $email = strtolower(trim((string)$email));
    if ($digits === '' && $email === '') return [];
    $stmt = $db->prepare("SELECT id, enquiryId, name, phone, email, status, branchId, createdAt FROM enquiries WHERE institutionId = ? AND status NOT IN ('converted', 'lost')");
    $stmt->execute([$institutionId]);
    $matches = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rowDigits = substr(preg_replace('/\D+/', '', (string)$row['phone']), -10);
        $phoneHit = $digits !== '' && strlen($digits) >= 7 && $rowDigits === $digits;
        $emailHit = $email !== '' && strtolower(trim((string)$row['email'])) === $email;
        if ($phoneHit || $emailHit) $matches[] = $row;
        if (count($matches) >= 5) break;
    }
    return $matches;
}

function createEnquiry(PDO $db, array $data, array $actor = []) {
    $now = date('c');
    $instId = trim((string)($data['institutionId'] ?? ($actor['institutionId'] ?? 'inst_default'))) ?: 'inst_default';
    $branchId = oxyfitNormalizeBranchId($db, $data['branchId'] ?? ($actor['branchId'] ?? ''), $instId);
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        throw new InvalidArgumentException('Enquiry name is required.');
    }
    $phone = trim((string)($data['phone'] ?? ''));
    $email = strtolower(trim((string)($data['email'] ?? '')));
    if ($phone === '' && $email === '') {
        throw new InvalidArgumentException('Provide a phone number or email address for the enquiry.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if ($phone !== '' && strlen(preg_replace('/\D+/', '', $phone)) < 7) {
        throw new InvalidArgumentException('Enter a valid phone number.');
    }
    if (empty($data['confirmDuplicate'])) {
        $dupes = findDuplicateEnquiries($db, $instId, $phone, $email);
        if ($dupes) {
            throw new EnquiryDuplicateException($dupes);
        }
    }
    $id = 'enq_' . bin2hex(random_bytes(8));
    // Enquiry numbers are Ecosystem identifiers: always server-generated, never client-supplied.
    $enquiryId = generateEnquiryId($db, $instId, $branchId);
    $status = normalizeEnquiryStatus($data['status'] ?? 'new');
    $priority = strtolower(trim((string)($data['priority'] ?? 'normal')));
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $priority = 'normal';
    $assignedTo = trim((string)($data['assignedTo'] ?? ''));
    $assignedName = '';
    if ($assignedTo !== '') {
        $u = $db->prepare("SELECT id, name FROM users WHERE (id = ? OR username = ?) AND institutionId = ? AND role <> 'member' LIMIT 1");
        $u->execute([$assignedTo, $assignedTo, $instId]);
        $assignee = $u->fetch(PDO::FETCH_ASSOC);
        if (!$assignee) {
            throw new InvalidArgumentException('Assigned staff member was not found in this organisation.');
        }
        $assignedTo = (string)$assignee['id'];
        $assignedName = (string)$assignee['name'];
    }

    $stmt = $db->prepare("INSERT INTO enquiries (id, enquiryId, institutionId, branchId, name, phone, email, source, interest, status, priority, assignedTo, assignedName, ownerUserId, nextFollowUpAt, notes, tagsJson, customJson, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $id,
        $enquiryId,
        $instId,
        $branchId,
        $name,
        $phone,
        $email,
        trim((string)($data['source'] ?? 'walk_in')) ?: 'walk_in',
        trim((string)($data['interest'] ?? '')),
        $status,
        $priority,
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
        $data['branchId'] ?? oxyfitResolveDefaultBranchId($db, $data['institutionId'] ?? ($actor['institutionId'] ?? null)),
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

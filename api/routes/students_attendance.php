<?php
// Student, Candidate, Application Console, Exam & Attendance Routes

require_once __DIR__ . '/../../includes/services/workflows.php';

function handleStudentsAttendanceRoutes($path, $method) {
    $db = getDB();

    // 1. Students CRUD + Pagination + History + Bulk Branch Move
    if ($path === '/students' && $method === 'GET') {
        $user = requirePermission('students', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');

        $search = strtolower(trim($_GET['q'] ?? ''));
        $belt = trim($_GET['belt'] ?? 'all');
        $status = trim($_GET['status'] ?? 'all');

        if ($belt !== 'all' && $belt !== '') {
            $where .= " AND belt = ?";
            $params[] = $belt;
        }
        if ($status === 'active' || $status === 'inactive') {
            $where .= " AND accountStatus = ?";
            $params[] = $status;
        }
        if ($search !== '') {
            $where .= " AND (LOWER(name) LIKE ? OR LOWER(studentId) LIKE ? OR LOWER(phone) LIKE ? OR LOWER(email) LIKE ?)";
            $like = "%{$search}%";
            array_push($params, $like, $like, $like, $like);
        }

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(500, max(1, (int)($_GET['limit'] ?? 100)));
        $offset = ($page - 1) * $limit;

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM students WHERE {$where}");
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();

        $sortMap = ['name' => 'name', 'studentId' => 'studentId', 'joinDate' => 'joinDate', 'belt' => 'belt', 'createdAt' => 'createdAt'];
        $sortCol = $sortMap[$_GET['sort'] ?? 'createdAt'] ?? 'createdAt';
        $sortDir = strtoupper($_GET['dir'] ?? 'DESC') === 'ASC' ? 'ASC' : 'DESC';

        $stmt = $db->prepare("SELECT * FROM students WHERE {$where} ORDER BY {$sortCol} {$sortDir} LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        jsonResponse(['success' => true, 'total' => $total, 'page' => $page, 'limit' => $limit, 'students' => $rows]);
    }

    if ($path === '/students' && ($method === 'POST' || $method === 'PUT')) {
        $action = $method === 'PUT' ? 'edit' : 'create';
        $user = requirePermission('students', $action);
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim($body['branchId'] ?? ($user['branchId'] ?? 'HQ')) ?: 'HQ';
        assertBranchAccess($user, $branchId, $instId);

        $now = date('c');
        if ($method === 'POST') {
            $firstName = trim($body['firstName'] ?? '');
            $middleName = trim($body['middleName'] ?? '');
            $lastName = trim($body['lastName'] ?? '');
            $name = trim($body['name'] ?? implode(' ', array_filter([$firstName, $middleName, $lastName])));
            if ($name === '') jsonError('Student name is required.');

            $studentId = trim($body['studentId'] ?? '') ?: generateStudentId($instId, $branchId);
            $id = (string)($body['id'] ?? generateUuid('std'));
            $monthlyFee = (float)($body['monthlyFee'] ?? 2500);
            $admissionDate = oxyfitResolveAdmissionDate($body, true);
            if ($admissionDate === null) jsonError('Admission date must be a valid date (YYYY-MM-DD).');

            $emailCheck = validateEmailValue($body['email'] ?? $body['contactEmail'] ?? '', false);
            if (!$emailCheck['valid']) jsonError($emailCheck['error']);
            if (!empty($body['govIdNumber'])) {
                $gChk = validateGovIdNumber($body['govIdType'] ?? 'Aadhaar Card', $body['govIdNumber']);
                if (!$gChk['valid']) jsonError($gChk['error']);
            }
            $defaultAvatar = 'assets/user.jpg';
            $avatarVal = trim((string)($body['avatar'] ?? '')) ?: $defaultAvatar;

            dbRunInTransaction(function (PDO $tx) use ($id, $instId, $studentId, $name, $firstName, $middleName, $lastName, $body, $branchId, $monthlyFee, $admissionDate, $now, $user, $emailCheck, $avatarVal) {
                $tx->prepare("INSERT INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, gender, dob, bloodGroup, belt, parentName, phone, email, emergName, emergPhone, emergRelation, address, city, state, pincode, avatar, accountStatus, branchId, joinDate, matHours, monthlyFee, status, createdAt, updatedAt, medicalNotes, membershipPlan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, 0, ?, 'present', ?, ?, ?, ?)")
                   ->execute([
                       $id, $instId, $studentId, $name, $firstName, $middleName, $lastName,
                       $body['gender'] ?? 'Male', $body['dob'] ?? '', $body['bloodGroup'] ?? '',
                       $body['belt'] ?? 'White Belt', $body['parentName'] ?? $name,
                       trim($body['phone'] ?? $body['contactPhone'] ?? ''),
                       $emailCheck['email'],
                       trim($body['emergName'] ?? ''), trim($body['emergPhone'] ?? ''),
                       $body['emergRelation'] ?? 'Parent / Guardian',
                       trim($body['address'] ?? ''), trim($body['city'] ?? 'Jaipur'),
                       trim($body['state'] ?? 'Rajasthan'), trim($body['pincode'] ?? ''),
                       $avatarVal, $branchId, $admissionDate,
                       $monthlyFee, $now, $now, $body['medicalNotes'] ?? '', $body['membershipPlan'] ?? 'Monthly'
                   ]);

                if (!empty($body['initialFeePaid']) && (float)$body['initialFeePaid'] > 0) {
                    recordFeePaymentTransaction([
                        'institutionId' => $instId,
                        'branchId' => $branchId,
                        'studentId' => $studentId,
                        'studentName' => $name,
                        'feeType' => 'admission',
                        'category' => 'Admission & Enrolment Fee',
                        'origAmount' => (float)($body['origAmount'] ?? $body['initialFeePaid']),
                        'discount' => (float)($body['discount'] ?? 0),
                        'finalPaid' => (float)$body['initialFeePaid'],
                        'paymentMethod' => $body['paymentMethod'] ?? 'Registration Enrolment'
                    ], $user);
                }
            });

            logAudit('students', 'student_created', 'student', $studentId, "Registered student {$name} ({$studentId}) on branch {$branchId}.", [], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'id' => $id, 'studentId' => $studentId, 'joinDate' => $admissionDate, 'message' => "Student {$name} registered with ID {$studentId}."]);
        } else {
            $id = trim($body['id'] ?? $body['studentId'] ?? '');
            $stmt = $db->prepare("SELECT * FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ?");
            $stmt->execute([$id, $id, $instId]);
            $existing = $stmt->fetch();
            if (!$existing) jsonError('Student not found.', 404);
            assertBranchAccess($user, $existing['branchId'], $existing['institutionId']);

            $emailCheck = validateEmailValue($body['email'] ?? $body['contactEmail'] ?? $existing['email'], false);
            if (!$emailCheck['valid']) jsonError($emailCheck['error']);
            if (!empty($body['govIdNumber'])) {
                $gChk = validateGovIdNumber($body['govIdType'] ?? $existing['govIdType'] ?? 'Aadhaar Card', $body['govIdNumber']);
                if (!$gChk['valid']) jsonError($gChk['error']);
            }
            $defaultAvatar = 'assets/user.jpg';
            $avatarVal = trim((string)($body['avatar'] ?? $existing['avatar'] ?? '')) ?: $defaultAvatar;
            $admissionDate = array_key_exists('admissionDate', $body) || array_key_exists('joinDate', $body)
                ? oxyfitResolveAdmissionDate($body, false)
                : (oxyfitIsValidYmdDate($existing['joinDate'] ?? '') ? $existing['joinDate'] : date('Y-m-d'));
            if ($admissionDate === null) jsonError('Admission date must be a valid date (YYYY-MM-DD).');

            $db->prepare("UPDATE students SET name = ?, gender = ?, dob = ?, belt = ?, phone = ?, email = ?, emergName = ?, emergPhone = ?, address = ?, city = ?, state = ?, pincode = ?, monthlyFee = ?, accountStatus = ?, branchId = ?, avatar = ?, notes = ?, joinDate = ?, updatedAt = ? WHERE id = ?")
               ->execute([
                   trim($body['name'] ?? $existing['name']),
                   $body['gender'] ?? $existing['gender'],
                   $body['dob'] ?? $existing['dob'],
                   $body['belt'] ?? $existing['belt'],
                   trim($body['phone'] ?? $body['contactPhone'] ?? $existing['phone']),
                   $emailCheck['email'],
                   trim($body['emergName'] ?? $existing['emergName']),
                   trim($body['emergPhone'] ?? $existing['emergPhone']),
                   trim($body['address'] ?? $existing['address']),
                   trim($body['city'] ?? $existing['city']),
                   trim($body['state'] ?? $existing['state']),
                   trim($body['pincode'] ?? $existing['pincode']),
                   isset($body['monthlyFee']) ? (float)$body['monthlyFee'] : (float)$existing['monthlyFee'],
                   $body['accountStatus'] ?? $existing['accountStatus'],
                   $branchId,
                   $avatarVal,
                   $body['notes'] ?? $existing['notes'],
                   $admissionDate,
                   $now,
                   $existing['id']
               ]);

            logAudit('students', 'student_updated', 'student', $existing['studentId'], "Updated student {$existing['name']}.", [], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'message' => 'Student profile updated successfully.']);
        }
    }

    if ($path === '/students' && $method === 'DELETE') {
        $user = requireRoot();
        $id = trim($_GET['id'] ?? '');
        $stmt = $db->prepare("SELECT * FROM students WHERE id = ? OR studentId = ? LIMIT 1");
        $stmt->execute([$id, $id]);
        $existing = $stmt->fetch();
        if (!$existing) jsonError('Student not found.', 404);

        $db->prepare("DELETE FROM students WHERE id = ?")->execute([$existing['id']]);
        logAudit('students', 'student_deleted', 'student', $existing['studentId'], "Root permanently deleted student {$existing['name']} ({$existing['studentId']}).", [], $user, $existing['institutionId'] ?? 'inst_default', $existing['branchId'] ?? 'HQ');
        jsonResponse(['success' => true, 'message' => 'Student permanently deleted.']);
    }

    if ($path === '/students/bulk-branch' && $method === 'POST') {
        $user = requirePermission('students', 'edit');
        $body = getJsonBody();
        $targetBranch = trim($body['branchId'] ?? '');
        $ids = $body['studentIds'] ?? [];
        if ($targetBranch === '' || empty($ids) || !is_array($ids)) {
            jsonError('Target branch and student IDs are required.');
        }
        $instId = $user['institutionId'] ?? 'inst_default';
        assertBranchAccess($user, $targetBranch, $instId);

        $updated = 0;
        $stmt = $db->prepare("UPDATE students SET branchId = ?, updatedAt = ? WHERE (id = ? OR studentId = ?) AND institutionId = ?");
        $now = date('c');
        foreach ($ids as $sid) {
            $stmt->execute([$targetBranch, $now, $sid, $sid, $instId]);
            $updated += $stmt->rowCount();
        }
        logAudit('students', 'bulk_branch_change', 'student', implode(',', array_slice($ids, 0, 10)), "Moved {$updated} students to branch {$targetBranch}.", [], $user, $instId, $targetBranch);
        jsonResponse(['success' => true, 'updated' => $updated, 'message' => "Moved {$updated} students to branch {$targetBranch}."]);
    }

    if ($path === '/students/history' && $method === 'GET') {
        $user = requirePermission('students', 'view');
        $studentId = trim($_GET['studentId'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';
        $stmt = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ?");
        $stmt->execute([$studentId, $studentId, $instId]);
        $student = $stmt->fetch();
        if (!$student) jsonError('Student not found.', 404);
        assertBranchAccess($user, $student['branchId'], $instId);

        $att = $db->prepare("SELECT * FROM attendance WHERE studentId = ? AND institutionId = ? ORDER BY date DESC LIMIT 100");
        $att->execute([$student['studentId'], $instId]);
        $fin = $db->prepare("SELECT * FROM financials WHERE studentId = ? AND institutionId = ? ORDER BY createdAt DESC LIMIT 100");
        $fin->execute([$student['studentId'], $instId]);
        $exams = $db->prepare("SELECT * FROM belt_exams WHERE studentId = ? AND institutionId = ? ORDER BY createdAt DESC LIMIT 50");
        $exams->execute([$student['studentId'], $instId]);

        jsonResponse([
            'success' => true,
            'student' => $student,
            'attendance' => $att->fetchAll(),
            'financials' => $fin->fetchAll(),
            'exams' => $exams->fetchAll()
        ]);
    }

    if ($path === '/students/idcard-email' && $method === 'POST') {
        $user = requirePermission('idcards', 'view');
        $body = getJsonBody();
        $email = trim($body['targetEmail'] ?? $body['email'] ?? '');
        $name = trim($body['targetName'] ?? $body['name'] ?? 'Athlete');
        $studentId = trim($body['studentId'] ?? '');
        $belt = trim($body['belt'] ?? 'White Belt');
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = ($user['activeBranchId'] ?? 'all') === 'all' ? ($user['branchId'] ?? 'HQ') : $user['activeBranchId'];
        $brand = getSiteBrandingConfig($db, $instId, false);
        $brandTitle = trim((string)($brand['idCardTitle'] ?? '')) ?: trim((string)($brand['appTitle'] ?? '')) ?: 'OxyFit';
        $siteUrl = rtrim((string)($brand['siteUrl'] ?? ''), '/');
        $verifyUrl = $siteUrl !== '' && $studentId !== '' ? $siteUrl . '/verify?id=' . rawurlencode($studentId) : '';
        $esc = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };

        // Resolve branch-level contact details (falls back to ID card / core contacts).
        $branchPhone = '';
        $branchEmail = '';
        $branchAddress = '';
        $branchName = '';
        $branchLogo = '';
        if ($db) {
            try {
                $bStmt = $db->prepare("SELECT name, code, address, city, state, phone, email, logoUrl FROM branches WHERE (code = ? OR id = ?) AND institutionId = ? LIMIT 1");
                $bStmt->execute([$branchId, $branchId, $instId]);
                $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($bRow)) {
                    $branchName = trim((string)($bRow['name'] ?? ''));
                    $branchPhone = trim((string)($bRow['phone'] ?? ''));
                    $branchEmail = trim((string)($bRow['email'] ?? ''));
                    $branchAddress = implode(', ', array_unique(array_filter([
                        trim((string)($bRow['address'] ?? '')),
                        trim((string)($bRow['city'] ?? '')),
                        trim((string)($bRow['state'] ?? '')),
                    ], static function ($v) { return $v !== ''; })));
                    $branchLogo = trim((string)($bRow['logoUrl'] ?? ''));
                }
            } catch (Throwable $e) {}
        }
        $contactPhone = $branchPhone !== '' ? $branchPhone : trim((string)($brand['idCardContactPhone'] ?? ''));
        $contactEmail = $branchEmail !== '' ? $branchEmail : trim((string)($brand['idCardContactEmail'] ?? ''));
        $showContact = ($brand['idCardShowContact'] ?? true) !== false;
        $showBranch = ($brand['idCardShowBranch'] ?? true) !== false;

        $lines = [
            "<p>Your official Digital Mat Pass is active.</p>",
            "<p><strong>Student ID:</strong> " . $esc($studentId) . "<br/><strong>Current Belt:</strong> " . $esc($belt) . "</p>"
        ];
        if ($showBranch) {
            $branchLabel = $branchName !== '' ? $branchName . ($branchId !== '' ? " ({$branchId})" : '') : $branchId;
            if ($branchLabel !== '') {
                $lines[] = "<p><strong>Branch:</strong> " . $esc($branchLabel) . "</p>";
            }
        }
        if ($verifyUrl !== '') {
            $lines[] = "<p><strong>Online Verification:</strong> <a href=\"" . $esc($verifyUrl) . "\">" . $esc($verifyUrl) . "</a></p>";
        }
        if ($showContact) {
            $contactBits = [];
            if ($branchAddress !== '') $contactBits[] = "<strong>Address:</strong> " . $esc($branchAddress);
            if ($contactPhone !== '') $contactBits[] = "<strong>Phone:</strong> " . $esc($contactPhone);
            if ($contactEmail !== '') $contactBits[] = "<strong>Email:</strong> " . $esc($contactEmail);
            if ($contactBits) {
                $lines[] = "<p>" . implode('<br/>', $contactBits) . "</p>";
            }
        }

        $res = dispatchAutomatedEmail([
            'institutionId' => $instId,
            'branchId' => $branchId,
            'category' => 'id_card',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => "Official Student Digital ID Card (" . $esc($studentId) . ") - " . $esc($brandTitle),
            'subtitle' => 'Digital Mat Pass & Athlete Credentials',
            'contentHtml' => implode("\n", $lines),
            'brandLogo' => $branchLogo !== '' ? $branchLogo : (string)($brand['idCardLogoUrl'] ?? ''),
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    // 2. Admissions Queue, Approval & Rejection
    if ($path === '/admissions/pending' && $method === 'GET') {
        $user = requirePermission('applications', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $status = trim($_GET['status'] ?? 'pending');
        if ($status !== 'all') {
            $where .= " AND status = ?";
            $params[] = $status;
        }
        $stmt = $db->prepare("SELECT * FROM pending_admissions WHERE {$where} ORDER BY createdAt DESC");
        $stmt->execute($params);
        $list = array_map(function ($a) {
            $a['documents'] = json_decode($a['documentsJson'] ?? '[]', true) ?: [];
            $a['submittedAt'] = $a['submittedAt'] ?: ($a['createdAt'] ?? '');
            return $a;
        }, $stmt->fetchAll());
        jsonResponse(['success' => true, 'count' => count($list), 'admissions' => $list]);
    }

    if ($path === '/admissions/approve' && $method === 'POST') {
        $user = requirePermission('applications', 'approve');
        $body = getJsonBody();
        $admissionId = trim($body['admissionId'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM pending_admissions WHERE (id = ? OR applicationId = ?) AND institutionId = ?");
        $stmt->execute([$admissionId, $admissionId, $instId]);
        $admission = $stmt->fetch();
        if (!$admission) jsonError('Admission application not found.', 404);
        if (($admission['status'] ?? '') === 'approved') jsonError('This admission application is already approved.');
        assertBranchAccess($user, $admission['branchId'], $instId);

        $belt = trim($body['assignedBelt'] ?? $body['belt'] ?? $admission['belt'] ?? 'White Belt');
        $monthlyFee = (float)($body['monthlyFee'] ?? $body['initialFee'] ?? 2500);
        $regFee = (float)($body['regFee'] ?? 1000);
        $totalInitial = $monthlyFee + $regFee;
        $branchId = $admission['branchId'] ?? ($user['branchId'] ?? 'HQ');
        $admissionDate = oxyfitResolveAdmissionDate($admission['admissionDate'] ?? '', false);
        if (array_key_exists('admissionDate', $body) || array_key_exists('joinDate', $body)) {
            $admissionDate = oxyfitResolveAdmissionDate($body, false);
        }
        if ($admissionDate === null) $admissionDate = date('Y-m-d');

        $result = dbRunInTransaction(function (PDO $tx) use ($admission, $belt, $monthlyFee, $totalInitial, $branchId, $admissionDate, $instId, $user) {
            $studentId = generateStudentId($instId, $branchId);
            $newId = (string)(time() . random_int(10, 99));
            $now = date('c');

            $tx->prepare("INSERT INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, belt, dob, gender, bloodGroup, parentName, phone, email, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, monthlyFee, branchId, status, accountStatus, joinDate, matHours, medicalNotes, membershipPlan, admissionRef, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'present', 'active', ?, 0, ?, ?, ?, ?, ?)")
               ->execute([
                   $newId, $instId, $studentId, $admission['name'],
                   $admission['firstName'] ?? '', $admission['middleName'] ?? '', $admission['lastName'] ?? '',
                   $belt, $admission['dob'] ?? '', $admission['gender'] ?? 'Male', $admission['bloodGroup'] ?? '',
                   $admission['parentName'] ?? $admission['name'], $admission['phone'] ?? '', $admission['email'] ?? '',
                   $admission['emergName'] ?? '', $admission['emergPhone'] ?? '', $admission['emergRelation'] ?? 'Parent / Guardian',
                   $admission['address'] ?? '', $admission['city'] ?? 'Jaipur', $admission['state'] ?? 'Rajasthan',
                   $admission['pincode'] ?? '', $admission['govIdType'] ?? 'Aadhaar Card', $admission['govIdNumber'] ?? '',
                   $admission['avatar'] ?? '', $admission['documentsJson'] ?? '[]',
                   $monthlyFee, $branchId, $admissionDate,
                   $admission['medicalNotes'] ?? '', $admission['membershipPlan'] ?? 'Monthly',
                   $admission['applicationId'], $now, $now
               ]);

            $fin = recordFeePaymentTransaction([
                'institutionId' => $instId,
                'branchId' => $branchId,
                'studentId' => $studentId,
                'studentName' => $admission['name'],
                'feeType' => 'admission',
                'category' => 'Admission Enrolment',
                'origAmount' => $totalInitial,
                'discount' => 0,
                'finalPaid' => $totalInitial,
                'paymentMethod' => 'Admission Enrolment',
                'referenceKey' => "adm:{$admission['applicationId']}"
            ], $user);

            $tx->prepare("UPDATE pending_admissions SET status = 'approved', approvedAt = ?, approvedBy = ?, assignedStudentId = ? WHERE id = ?")
               ->execute([$now, $user['name'], $studentId, $admission['id']]);

            return [
                'student' => [
                    'id' => $newId,
                    'studentId' => $studentId,
                    'name' => $admission['name'],
                    'belt' => $belt,
                    'branchId' => $branchId,
                    'monthlyFee' => $monthlyFee,
                    'joinDate' => $admissionDate,
                    'accountStatus' => 'active'
                ],
                'invoiceId' => $fin['invoiceId']
            ];
        });

        logActivity('Admission Approved', "Admission for {$admission['name']} approved by {$user['name']}. Assigned ID {$result['student']['studentId']}.", 'enrollment', $user['name'], '', $instId, $branchId, $user['id']);
        logAudit('applications', 'admission_approved', 'pending_admission', $admission['applicationId'], "Approved admission #{$admission['applicationId']} -> Student {$result['student']['studentId']}.", [], $user, $instId, $branchId);

        try {
            triggerWorkflowEvent($db, 'admission_approved', [
                'institutionId' => $instId,
                'branchId' => $branchId,
                'entityId' => $admission['applicationId'],
                'recipientName' => $admission['parentName'] ?: $admission['name'],
                'recipientPhone' => $admission['phone'] ?? '',
                'recipientEmail' => $admission['email'] ?? '',
                'variables' => [
                    'studentName' => $admission['name'],
                    'parentName' => $admission['parentName'] ?: $admission['name'],
                    'applicationNumber' => $admission['applicationId'],
                    'receiptLink' => "#invoice={$result['invoiceId']}"
                ]
            ]);
        } catch (Throwable $we) {}

        jsonResponse([
            'success' => true,
            'message' => "Admission approved for {$admission['name']}! Assigned ID {$result['student']['studentId']}.",
            'student' => $result['student'],
            'invoiceId' => $result['invoiceId']
        ]);
    }

    if ($path === '/admissions/reject' && $method === 'POST') {
        $user = requirePermission('applications', 'approve');
        $body = getJsonBody();
        $admissionId = trim($body['admissionId'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM pending_admissions WHERE (id = ? OR applicationId = ?) AND institutionId = ?");
        $stmt->execute([$admissionId, $admissionId, $instId]);
        $admission = $stmt->fetch();
        if (!$admission) jsonError('Admission application not found.', 404);
        assertBranchAccess($user, $admission['branchId'], $instId);

        $reason = trim($body['rejectionReason'] ?? 'Details did not meet requirements.');
        $db->prepare("UPDATE pending_admissions SET status = 'rejected', rejectedAt = ?, rejectedBy = ?, rejectionReason = ? WHERE id = ?")
           ->execute([date('c'), $user['name'], $reason, $admission['id']]);

        logActivity('Admission Rejected', "Admission #{$admissionId} rejected by {$user['name']}.", 'enrollment', $user['name'], '', $instId, $admission['branchId'], $user['id']);
        logAudit('applications', 'admission_rejected', 'pending_admission', $admissionId, "Rejected admission #{$admissionId}: {$reason}", [], $user);
        try {
            triggerWorkflowEvent($db, 'admission_rejected', [
                'institutionId' => $instId,
                'branchId' => $admission['branchId'] ?? 'HQ',
                'entityId' => $admission['applicationId'],
                'recipientName' => $admission['parentName'] ?: $admission['name'],
                'recipientPhone' => $admission['phone'] ?? '',
                'recipientEmail' => $admission['email'] ?? '',
                'variables' => [
                    'studentName' => $admission['name'],
                    'parentName' => $admission['parentName'] ?: $admission['name'],
                    'applicationNumber' => $admission['applicationId']
                ]
            ]);
        } catch (Throwable $we) {}
        jsonResponse(['success' => true, 'message' => "Admission #{$admissionId} marked as rejected."]);
    }

    // 3. Belt Examinations Approval / Rejection / Delete
    if ($path === '/belt-exams' && $method === 'GET') {
        $user = requirePermission('exams', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all', 'dojoBranch');
        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE {$where} ORDER BY createdAt DESC");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'beltExams' => $stmt->fetchAll()]);
    }

    if ($path === '/belt-exams/approve' && $method === 'POST') {
        $user = requirePermission('exams', 'approve');
        $body = getJsonBody();
        $examId = trim($body['examId'] ?? $body['id'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$examId, $examId, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);

        $targetBelt = trim($body['targetBelt'] ?? $exam['targetBelt']);
        $now = date('c');

        dbRunInTransaction(function (PDO $tx) use ($exam, $targetBelt, $now, $user, $instId) {
            $tx->prepare("UPDATE belt_exams SET status = 'approved', targetBelt = ?, approvedBy = ?, approvedAt = ? WHERE id = ?")
               ->execute([$targetBelt, $user['name'], $now, $exam['id']]);
            $tx->prepare("UPDATE students SET belt = ?, updatedAt = ? WHERE studentId = ? AND institutionId = ?")
               ->execute([$targetBelt, $now, $exam['studentId'], $instId]);
        });

        logAudit('exams', 'belt_exam_approved', 'belt_exam', $exam['examAppId'], "Promoted {$exam['candidateName']} ({$exam['studentId']}) to {$targetBelt}.", [], $user, $instId, $exam['dojoBranch']);
        try {
            $sStmt = $db->prepare("SELECT name, parentName, phone, email FROM students WHERE studentId = ? AND institutionId = ?");
            $sStmt->execute([$exam['studentId'], $instId]);
            $stRow = $sStmt->fetch();
            if ($stRow) {
                triggerWorkflowEvent($db, 'exam_notification', [
                    'institutionId' => $instId,
                    'branchId' => $exam['dojoBranch'] ?? 'HQ',
                    'entityId' => $exam['examAppId'] . ':approved',
                    'recipientName' => $stRow['name'],
                    'recipientPhone' => $stRow['phone'] ?? '',
                    'recipientEmail' => $stRow['email'] ?? '',
                    'variables' => [
                        'studentName' => $stRow['name'],
                        'parentName' => $stRow['parentName'] ?: $stRow['name'],
                        'applicationNumber' => $exam['examAppId'],
                        'examDetails' => "Belt Exam APPROVED: Promoted to {$targetBelt}"
                    ]
                ]);
            }
        } catch (Throwable $we) {}
        jsonResponse(['success' => true, 'message' => "{$exam['candidateName']} promoted to {$targetBelt}."]);
    }

    if ($path === '/belt-exams/reject' && $method === 'POST') {
        $user = requirePermission('exams', 'approve');
        $body = getJsonBody();
        $examId = trim($body['examId'] ?? $body['id'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$examId, $examId, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);

        $db->prepare("UPDATE belt_exams SET status = 'rejected', rejectedBy = ?, rejectedAt = ?, rejectionReason = ? WHERE id = ?")
           ->execute([$user['name'], date('c'), $body['reason'] ?? 'Not approved', $exam['id']]);

        logAudit('exams', 'belt_exam_rejected', 'belt_exam', $exam['examAppId'], "Rejected belt exam application #{$exam['examAppId']}.", [], $user);
        jsonResponse(['success' => true, 'message' => 'Belt exam application rejected.']);
    }

    if ($path === '/belt-exams' && $method === 'DELETE') {
        $user = requirePermission('exams', 'delete');
        $id = trim($_GET['id'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';
        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$id, $id, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);
        $db->prepare("DELETE FROM belt_exams WHERE id = ?")->execute([$exam['id']]);
        jsonResponse(['success' => true, 'message' => 'Belt exam application deleted.']);
    }

    // 4. Dynamic Application Forms (Custom Links, Expiry, Access Control)
    if ($path === '/application-forms') {
        if ($method === 'GET') {
            $user = requirePermission('applications', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM application_forms WHERE {$where} ORDER BY createdAt DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'forms' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $user = requirePermission('applications', 'configure');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = trim($body['branchId'] ?? ($user['branchId'] ?? 'HQ')) ?: 'HQ';
            assertBranchAccess($user, $branchId, $instId);

            $title = trim($body['title'] ?? '');
            if ($title === '') jsonError('Form title is required.');
            $id = trim($body['id'] ?? '') ?: generateUuid('frm');
            $chkFrmOwner = $db->prepare("SELECT institutionId FROM application_forms WHERE id = ? LIMIT 1");
            $chkFrmOwner->execute([$id]);
            $frmOwner = $chkFrmOwner->fetchColumn();
            if ($frmOwner && $frmOwner !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant application form modification denied.', 403);
            }
            $slug = trim($body['slug'] ?? '') ?: generateSlug($title);
            $accessMode = ($body['accessMode'] ?? 'public') === 'token' ? 'token' : 'public';
            $accessToken = $accessMode === 'token' ? (trim($body['accessToken'] ?? '') ?: bin2hex(random_bytes(8))) : null;
            $now = date('c');

            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO application_forms (id, institutionId, branchId, slug, title, formType, description, fieldsJson, accessMode, accessToken, expiresAt, maxSubmissions, submissionCount, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE((SELECT submissionCount FROM application_forms f2 WHERE f2.id = ?), 0), ?, ?, COALESCE((SELECT createdAt FROM application_forms f3 WHERE f3.id = ?), ?), ?)"
                : "INSERT OR REPLACE INTO application_forms (id, institutionId, branchId, slug, title, formType, description, fieldsJson, accessMode, accessToken, expiresAt, maxSubmissions, submissionCount, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE((SELECT submissionCount FROM application_forms WHERE id = ?), 0), ?, ?, COALESCE((SELECT createdAt FROM application_forms WHERE id = ?), ?), ?)";

            $db->prepare($sql)->execute([
                $id, $instId, $branchId, $slug, $title,
                $body['formType'] ?? 'custom',
                trim($body['description'] ?? ''),
                json_encode($body['fields'] ?? []),
                $accessMode, $accessToken,
                trim($body['expiresAt'] ?? '') ?: null,
                (int)($body['maxSubmissions'] ?? 0),
                $id,
                $body['status'] ?? 'active',
                $user['username'],
                $id, $now, $now
            ]);

            logAudit('applications', 'form_configured', 'application_form', $id, "Configured dynamic form '{$title}' (slug: {$slug}, expires: " . ($body['expiresAt'] ?? 'never') . ").", [], $user);
            $fStmt = $db->prepare("SELECT * FROM application_forms WHERE id = ?");
            $fStmt->execute([$id]);
            jsonResponse(['success' => true, 'form' => $fStmt->fetch(), 'message' => 'Application form link saved successfully.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('applications', 'configure');
            $id = trim($_GET['id'] ?? '');
            $instId = $user['institutionId'] ?? 'inst_default';
            $db->prepare("DELETE FROM application_forms WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
            jsonResponse(['success' => true, 'message' => 'Application form deleted.']);
        }
    }

    if ($path === '/custom-applications' && $method === 'GET') {
        $user = requirePermission('applications', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $stmt = $db->prepare("SELECT * FROM custom_applications WHERE {$where} ORDER BY createdAt DESC");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'applications' => $stmt->fetchAll()]);
    }

    if ($path === '/custom-applications/status' && $method === 'POST') {
        $user = requirePermission('applications', 'approve');
        $body = getJsonBody();
        $id = trim($body['id'] ?? '');
        $status = in_array($body['status'] ?? '', ['approved', 'rejected', 'pending'], true) ? $body['status'] : 'pending';
        $instId = $user['institutionId'] ?? 'inst_default';
        $db->prepare("UPDATE custom_applications SET status = ?, reviewedBy = ?, reviewedAt = ?, reviewNotes = ? WHERE id = ? AND institutionId = ?")
           ->execute([$status, $user['username'], date('c'), $body['reviewNotes'] ?? '', $id, $instId]);
        logAudit('applications', 'custom_app_reviewed', 'custom_application', $id, "Marked custom application {$id} as {$status}.", [], $user);
        jsonResponse(['success' => true, 'message' => "Application marked as {$status}."]);
    }

    // 5. Student Attendance (Duplicate Prevention + Corrections + Notifications)
    if ($path === '/attendance') {
        if ($method === 'GET') {
            $user = requirePermission('attendance', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            if (!empty($_GET['date'])) {
                $where .= " AND date = ?";
                $params[] = $_GET['date'];
            }
            $stmt = $db->prepare("SELECT * FROM attendance WHERE {$where} ORDER BY date DESC, createdAt DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'attendance' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $isCorrection = ($method === 'PUT');
            $user = requirePermission('attendance', $isCorrection ? 'edit' : 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $studentId = trim($body['studentId'] ?? '');
            $date = trim($body['date'] ?? date('Y-m-d'));
            $status = in_array(strtolower($body['status'] ?? 'present'), ['present', 'absent', 'excused'], true) ? strtolower($body['status']) : 'present';

            if ($studentId === '') jsonError('Student ID is required.');
            $sStmt = $db->prepare("SELECT * FROM students WHERE (LOWER(studentId) = LOWER(?) OR id = ?) AND institutionId = ?");
            $sStmt->execute([$studentId, $studentId, $instId]);
            $student = $sStmt->fetch();
            if (!$student) jsonError('Student not found.', 404);
            $branchId = $student['branchId'] ?? ($user['branchId'] ?? 'HQ');
            assertBranchAccess($user, $branchId, $instId);

            $now = date('c');
            $timeStr = date('h:i A');

            $chk = $db->prepare("SELECT * FROM attendance WHERE institutionId = ? AND branchId = ? AND studentId = ? AND date = ?");
            $chk->execute([$instId, $branchId, $student['studentId'], $date]);
            $existing = $chk->fetch();

            if ($existing) {
                if (!$isCorrection && empty($body['allowUpdate'])) {
                    jsonError("Duplicate attendance prevented: {$student['name']} is already marked {$existing['status']} on {$date}.", 409);
                }
                $db->prepare("UPDATE attendance SET status = ?, correctedBy = ?, correctionReason = ?, notes = ?, updatedAt = ? WHERE id = ?")
                   ->execute([$status, $user['username'], $body['correctionReason'] ?? 'Manual correction', $body['notes'] ?? '', $now, $existing['id']]);
                logAudit('attendance', 'attendance_corrected', 'attendance', $existing['id'], "Updated attendance for {$student['studentId']} on {$date} ({$existing['status']} -> {$status}).", [], $user, $instId, $branchId);
            } else {
                $attId = generateUuid('att');
                $db->prepare("INSERT INTO attendance (id, institutionId, date, studentId, studentName, branchId, time, status, checkInBy, checkInAt, notes, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$attId, $instId, $date, $student['studentId'], $student['name'], $branchId, $timeStr, $status, $user['username'], $now, $body['notes'] ?? '', $now, $now]);
                if ($date === date('Y-m-d')) {
                    $db->prepare("UPDATE students SET status = ?, matHours = matHours + ?, updatedAt = ? WHERE id = ?")
                       ->execute([$status, $status === 'present' ? 1 : 0, $now, $student['id']]);
                }
                logAudit('attendance', 'attendance_marked', 'attendance', $attId, "Marked {$student['studentId']} as {$status} on {$date}.", [], $user, $instId, $branchId);
                if ($status === 'present' || $status === 'absent') {
                    try {
                        triggerWorkflowEvent($db, $status === 'present' ? 'attendance_present' : 'attendance_absent', [
                            'institutionId' => $instId,
                            'branchId' => $branchId,
                            'entityId' => $student['studentId'] . ':' . $date,
                            'bucket' => $date,
                            'recipientName' => $student['parentName'] ?: $student['name'],
                            'recipientPhone' => $student['phone'] ?? '',
                            'recipientEmail' => $student['email'] ?? '',
                            'variables' => [
                                'studentName' => $student['name'],
                                'parentName' => $student['parentName'] ?: $student['name'],
                                'attendanceDate' => $date
                            ]
                        ]);
                    } catch (Throwable $we) {}
                }
            }

            jsonResponse(['success' => true, 'message' => "Attendance saved for {$student['name']} ({$status})."]);
        }
    }

    // 6. Staff Attendance Management
    if ($path === '/staff-attendance') {
        if ($method === 'GET') {
            $user = requirePermission('attendance', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            if (!empty($_GET['date'])) {
                $where .= " AND date = ?";
                $params[] = $_GET['date'];
            }
            $stmt = $db->prepare("SELECT * FROM staff_attendance WHERE {$where} ORDER BY date DESC, createdAt DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'staffAttendance' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('attendance', 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $staffId = trim($body['staffId'] ?? $body['userId'] ?? '');
            $date = trim($body['date'] ?? date('Y-m-d'));
            $status = in_array(strtolower($body['status'] ?? 'present'), ['present', 'absent', 'half_day', 'leave'], true) ? strtolower($body['status']) : 'present';

            $uStmt = $db->prepare("SELECT * FROM users WHERE (staffId = ? OR id = ? OR LOWER(username) = LOWER(?)) AND institutionId = ?");
            $uStmt->execute([$staffId, $staffId, $staffId, $instId]);
            $staff = $uStmt->fetch();
            if (!$staff) jsonError('Staff member not found.', 404);
            $targetRole = strtolower((string)($staff['role'] ?? ''));
            $targetUname = strtolower((string)($staff['username'] ?? ''));
            if (isProtectedPrivilegedAccount(['username' => $targetUname, 'role' => $targetRole])) {
                jsonError('403 Forbidden. Admin and Root accounts are exempt from Staff Attendance marking.', 403);
            }
            $branchId = $staff['branchId'] ?? ($user['branchId'] ?? 'HQ');
            assertBranchAccess($user, $branchId, $instId);

            $now = date('c');
            $timeStr = date('h:i A');
            $resolvedStaffId = $staff['staffId'] ?: $staff['id'];

            $chk = $db->prepare("SELECT id FROM staff_attendance WHERE institutionId = ? AND branchId = ? AND staffId = ? AND date = ?");
            $chk->execute([$instId, $branchId, $resolvedStaffId, $date]);
            $exId = $chk->fetchColumn();

            if ($exId) {
                $db->prepare("UPDATE staff_attendance SET status = ?, checkOutAt = ?, notes = ?, updatedAt = ? WHERE id = ?")
                   ->execute([$status, $body['checkOut'] ? $now : null, $body['notes'] ?? '', $now, $exId]);
            } else {
                $id = generateUuid('sa');
                $db->prepare("INSERT INTO staff_attendance (id, institutionId, branchId, staffId, userId, staffName, date, time, checkInAt, status, notes, markedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$id, $instId, $branchId, $resolvedStaffId, $staff['id'], $staff['name'], $date, $timeStr, $now, $status, $body['notes'] ?? '', $user['username'], $now, $now]);
            }

            logAudit('attendance', 'staff_attendance_marked', 'staff_attendance', $resolvedStaffId, "Marked staff {$staff['name']} as {$status} on {$date}.", [], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'message' => "Staff attendance updated for {$staff['name']}."]);
        }
    }

    // 7. Attendance Notifications & Holiday Notice
    if ($path === '/attendance/notify' && $method === 'POST') {
        $user = requirePermission('attendance', 'create');
        $body = getJsonBody();
        $email = trim($body['studentEmail'] ?? '');
        $name = trim($body['studentName'] ?? 'Athlete');
        $status = strtoupper(trim($body['status'] ?? 'PRESENT'));
        $date = trim($body['date'] ?? date('Y-m-d'));
        $time = trim($body['time'] ?? date('h:i A'));
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = $user['activeBranchId'] === 'all' ? ($user['branchId'] ?? 'HQ') : $user['activeBranchId'];

        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            enqueueJob($db, 'email', [
                'institutionId' => $instId,
                'branchId' => $branchId,
                'category' => $status === 'PRESENT' ? 'attendance_present' : 'attendance_absent',
                'targetEmail' => $email,
                'targetName' => $name,
                'subject' => "Attendance Update ({$status}) - {$name}",
                'contentHtml' => "<p><strong>{$name}</strong> was marked <strong>{$status}</strong> on {$date} at {$time}.</p>",
                'triggeredBy' => $user['username']
            ], $instId, $branchId);
        }
        jsonResponse(['success' => true, 'message' => 'Attendance check-in notification queued.']);
    }

    if ($path === '/attendance/holiday' && $method === 'POST') {
        $user = requirePermission('attendance', 'manage');
        $body = getJsonBody();
        $holidayName = trim($body['holidayName'] ?? 'Academy Holiday');
        $date = trim($body['date'] ?? date('Y-m-d'));
        $notes = trim($body['notes'] ?? 'Regular training resumes on the next working day.');
        $instId = $user['institutionId'] ?? 'inst_default';

        $params = [];
        $where = buildScopeWhere($user, '', $params, $user['activeBranchId'] ?? 'all');
        $stmt = $db->prepare("SELECT name, email, branchId FROM students WHERE {$where} AND accountStatus = 'active'");
        $stmt->execute($params);
        $queued = 0;
        foreach ($stmt->fetchAll() as $st) {
            if (!empty($st['email']) && filter_var($st['email'], FILTER_VALIDATE_EMAIL)) {
                enqueueJob($db, 'email', [
                    'institutionId' => $instId,
                    'branchId' => $st['branchId'],
                    'category' => 'holiday',
                    'targetEmail' => $st['email'],
                    'targetName' => $st['name'],
                    'subject' => "Holiday Notice: {$holidayName} ({$date})",
                    'contentHtml' => "<p>Please note that the academy will remain closed on <strong>{$date}</strong> for <strong>{$holidayName}</strong>.</p><p>{$notes}</p>",
                    'triggeredBy' => $user['username']
                ], $instId, $st['branchId']);
                $queued++;
            }
        }

        logActivity('Holiday Notice Dispatched', "Holiday notice for {$holidayName} on {$date} queued for {$queued} athletes.", 'system', $user['name'], '', $instId, $user['branchId'], $user['id']);
        jsonResponse(['success' => true, 'queued' => $queued, 'message' => "Holiday notices queued for {$queued} active athletes."]);
    }

    return false;
}

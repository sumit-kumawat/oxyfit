<?php
// Student, Candidate, Application Console, Exam & Attendance Routes

require_once __DIR__ . '/../../includes/services/workflows.php';
require_once __DIR__ . '/../../includes/services/smtp.php';
require_once __DIR__ . '/../../includes/services/queue.php';
require_once __DIR__ . '/../../includes/services/ledger.php';

/**
 * Parse a numeric non-negative amount from a request body.
 * Returns null when the value is missing/empty, or false when invalid.
 */
function oxyfitParseOptionalAmount($raw, float $default = 0.0) {
    if ($raw === null || $raw === '') return $default;
    if (!is_numeric($raw)) return false;
    $val = (float)$raw;
    if (!is_finite($val) || $val < 0) return false;
    return $val;
}

/**
 * Escape output for safe HTML email interpolation.
 */
function oxyfitSaEsc($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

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
        $now = date('c');

        if ($method === 'POST') {
            $branchInput = trim((string)($body['branchId'] ?? '')) ?: ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
            // Accept either branch id or code from the UI and store the canonical code.
            $branchId = oxyfitCanonicalBranchCode($db, $instId, $branchInput);
            assertBranchAccess($user, $branchId, $instId);

            $firstName = trim((string)($body['firstName'] ?? ''));
            $middleName = trim((string)($body['middleName'] ?? ''));
            $lastName = trim((string)($body['lastName'] ?? ''));
            $name = trim((string)($body['name'] ?? implode(' ', array_filter([$firstName, $middleName, $lastName]))));
            if ($name === '') jsonError('Student name is required.');

            $customStudentId = trim((string)($body['studentId'] ?? ''));
            if ($customStudentId !== '') {
                $idChk = $db->prepare("SELECT 1 FROM students WHERE studentId = ? LIMIT 1");
                $idChk->execute([$customStudentId]);
                if ($idChk->fetchColumn()) jsonError('Student ID already exists.', 409);
                $studentId = $customStudentId;
            } else {
                $studentId = generateStudentId($instId, $branchId);
            }
            $id = generateUuid('std');

            $monthlyFee = oxyfitParseOptionalAmount($body['monthlyFee'] ?? null, oxyfitDefaultMonthlyFee($instId));
            if ($monthlyFee === false) jsonError('Monthly fee must be a valid non-negative number.');

            $admissionDate = oxyfitResolveAdmissionDate($body, true);
            if ($admissionDate === null) jsonError('Admission date must be a valid date (YYYY-MM-DD).');

            $dob = trim((string)($body['dob'] ?? ''));
            if ($dob !== '' && !oxyfitIsValidYmdDate($dob)) jsonError('Date of birth must be a valid date (YYYY-MM-DD).');

            $emailCheck = validateEmailValue($body['email'] ?? $body['contactEmail'] ?? '', false);
            if (!$emailCheck['valid']) jsonError($emailCheck['error']);

            $govIdType = trim((string)($body['govIdType'] ?? '')) ?: 'Aadhaar Card';
            $govIdNumber = '';
            if (trim((string)($body['govIdNumber'] ?? '')) !== '') {
                $gChk = validateGovIdNumber($govIdType, $body['govIdNumber']);
                if (!$gChk['valid']) jsonError($gChk['error']);
                $govIdNumber = $gChk['normalized'];
            }

            $initialFee = oxyfitParseOptionalAmount($body['initialFeePaid'] ?? null, 0.0);
            if ($initialFee === false) jsonError('Initial fee paid must be a valid non-negative number.');
            $origAmount = array_key_exists('origAmount', $body)
                ? oxyfitParseOptionalAmount($body['origAmount'], $initialFee)
                : $initialFee;
            if ($origAmount === false) jsonError('Original amount must be a valid non-negative number.');
            $discount = oxyfitParseOptionalAmount($body['discount'] ?? null, 0.0);
            if ($discount === false) jsonError('Discount must be a valid non-negative number.');

            $documentsRaw = $body['documentsJson'] ?? ($body['documents'] ?? null);
            $docNorm = oxyfitNormalizeDocumentList($documentsRaw, 10);
            if (empty($docNorm['ok'])) jsonError($docNorm['error'] ?? 'Invalid document upload.');
            $documentsJson = $docNorm['json'] ?? '[]';

            $defaultAvatar = 'assets/user.jpg';
            $avatarVal = trim((string)($body['avatar'] ?? '')) ?: $defaultAvatar;
            $phone = trim((string)($body['phone'] ?? $body['contactPhone'] ?? ''));
            $parentName = trim((string)($body['parentName'] ?? '')) ?: $name;
            $emergName = trim((string)($body['emergName'] ?? ''));
            $emergPhone = trim((string)($body['emergPhone'] ?? ''));
            $emergRelation = trim((string)($body['emergRelation'] ?? '')) ?: 'Parent / Guardian';
            $gender = trim((string)($body['gender'] ?? '')) ?: 'Male';
            $bloodGroup = trim((string)($body['bloodGroup'] ?? ''));
            $belt = trim((string)($body['belt'] ?? '')) ?: oxyfitDefaultMemberLevel($db, $body['institutionId'] ?? ($user['institutionId'] ?? 'inst_default'));
            $address = trim((string)($body['address'] ?? ''));
            $city = trim((string)($body['city'] ?? ''));
            $state = trim((string)($body['state'] ?? '')) ?: 'Rajasthan';
            $pincode = trim((string)($body['pincode'] ?? ''));
            $medicalNotes = trim((string)($body['medicalNotes'] ?? ''));
            $notes = trim((string)($body['notes'] ?? ''));
            $membershipPlan = trim((string)($body['membershipPlan'] ?? '')) ?: 'Monthly';
            $paymentMethod = trim((string)($body['paymentMethod'] ?? '')) ?: 'Registration Enrolment';

            try {
                dbRunInTransaction(function (PDO $tx) use ($id, $instId, $studentId, $name, $firstName, $middleName, $lastName, $gender, $dob, $bloodGroup, $belt, $parentName, $phone, $emailCheck, $emergName, $emergPhone, $emergRelation, $address, $city, $state, $pincode, $avatarVal, $branchId, $admissionDate, $monthlyFee, $now, $medicalNotes, $membershipPlan, $govIdType, $govIdNumber, $documentsJson, $notes, $initialFee, $origAmount, $discount, $paymentMethod, $user) {
                    $tx->prepare("INSERT INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, gender, dob, bloodGroup, belt, parentName, phone, email, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, accountStatus, branchId, joinDate, matHours, monthlyFee, status, createdAt, updatedAt, medicalNotes, notes, membershipPlan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, 0, ?, 'present', ?, ?, ?, ?, ?)")
                       ->execute([
                           $id, $instId, $studentId, $name, $firstName, $middleName, $lastName,
                           $gender, $dob, $bloodGroup, $belt, $parentName, $phone, $emailCheck['email'],
                           $emergName, $emergPhone, $emergRelation, $address, $city, $state, $pincode,
                           $govIdType, $govIdNumber, $avatarVal, $documentsJson,
                           $branchId, $admissionDate, $monthlyFee, $now, $now,
                           $medicalNotes, $notes, $membershipPlan
                       ]);

                    if ($initialFee > 0) {
                        recordFeePaymentTransaction([
                            'institutionId' => $instId,
                            'branchId' => $branchId,
                            'studentId' => $studentId,
                            'studentName' => $name,
                            'feeType' => 'admission',
                            'category' => 'Admission & Enrolment Fee',
                            'origAmount' => $origAmount,
                            'discount' => $discount,
                            'finalPaid' => $initialFee,
                            'paymentMethod' => $paymentMethod
                        ], $user);
                    }
                });
            } catch (Throwable $e) {
                if ($e instanceof PDOException) {
                    if (preg_match('/UNIQUE|Duplicate entry|students\.studentId/i', $e->getMessage())) {
                        jsonError('Student ID already exists.', 409);
                    }
                    throw $e;
                }
                $code = (int)$e->getCode();
                $msg = $e->getMessage();
                if ($code === 409 || $code === 404) jsonError($msg, $code);
                if (stripos($msg, 'Duplicate financial transaction') !== false || stripos($msg, 'Duplicate or invalid financial transaction') !== false) {
                    jsonError($msg, 409);
                }
                jsonError($msg, 400);
            }

            logAudit('students', 'student_created', 'student', $studentId, "Registered student {$name} ({$studentId}) on branch {$branchId}.", [], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'id' => $id, 'studentId' => $studentId, 'joinDate' => $admissionDate, 'message' => "Student {$name} registered with ID {$studentId}."]);
        } else {
            $id = trim((string)($body['id'] ?? $body['studentId'] ?? ''));
            if ($id === '') jsonError('Student ID is required.');
            $stmt = $db->prepare("SELECT * FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ?");
            $stmt->execute([$id, $id, $instId]);
            $existing = $stmt->fetch();
            if (!$existing) jsonError('Student not found.', 404);
            assertBranchAccess($user, $existing['branchId'], $existing['institutionId']);

            $newBranchRaw = (array_key_exists('branchId', $body) && trim((string)$body['branchId']) !== '')
                ? trim((string)$body['branchId'])
                : ($existing['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)));
            $newBranchId = oxyfitCanonicalBranchCode($db, $instId, $newBranchRaw);
            assertBranchAccess($user, $newBranchId, $instId);

            $emailCheck = validateEmailValue($body['email'] ?? $body['contactEmail'] ?? $existing['email'], false);
            if (!$emailCheck['valid']) jsonError($emailCheck['error']);

            $govIdType = trim((string)($body['govIdType'] ?? $existing['govIdType'] ?? '')) ?: 'Aadhaar Card';
            $govIdNumber = (string)($existing['govIdNumber'] ?? '');
            if (array_key_exists('govIdNumber', $body)) {
                if (trim((string)$body['govIdNumber']) !== '') {
                    $gChk = validateGovIdNumber($govIdType, $body['govIdNumber']);
                    if (!$gChk['valid']) jsonError($gChk['error']);
                    $govIdNumber = $gChk['normalized'];
                } else {
                    $govIdNumber = '';
                }
            }

            $dob = array_key_exists('dob', $body) ? trim((string)$body['dob']) : (string)($existing['dob'] ?? '');
            if ($dob !== '' && !oxyfitIsValidYmdDate($dob)) jsonError('Date of birth must be a valid date (YYYY-MM-DD).');

            $monthlyFee = (float)($existing['monthlyFee'] ?? oxyfitDefaultMonthlyFee($instId));
            if (array_key_exists('monthlyFee', $body) && $body['monthlyFee'] !== '' && $body['monthlyFee'] !== null) {
                $parsedFee = oxyfitParseOptionalAmount($body['monthlyFee'], (float)$existing['monthlyFee']);
                if ($parsedFee === false) jsonError('Monthly fee must be a valid non-negative number.');
                $monthlyFee = $parsedFee;
            }

            $accountStatus = (string)($existing['accountStatus'] ?? 'active');
            if (isset($body['accountStatus']) && in_array($body['accountStatus'], ['active', 'inactive'], true)) {
                $accountStatus = $body['accountStatus'];
            }

            $defaultAvatar = 'assets/user.jpg';
            $avatarVal = trim((string)($body['avatar'] ?? $existing['avatar'] ?? '')) ?: $defaultAvatar;
            $admissionDate = array_key_exists('admissionDate', $body) || array_key_exists('joinDate', $body)
                ? oxyfitResolveAdmissionDate($body, false)
                : (oxyfitIsValidYmdDate($existing['joinDate'] ?? '') ? $existing['joinDate'] : date('Y-m-d'));
            if ($admissionDate === null) jsonError('Admission date must be a valid date (YYYY-MM-DD).');

            // Name handling: explicit firstName/lastName win; a combined name is split sensibly.
            $firstName = array_key_exists('firstName', $body) ? trim((string)$body['firstName']) : (string)($existing['firstName'] ?? '');
            $middleName = array_key_exists('middleName', $body) ? trim((string)$body['middleName']) : (string)($existing['middleName'] ?? '');
            $lastName = array_key_exists('lastName', $body) ? trim((string)$body['lastName']) : (string)($existing['lastName'] ?? '');
            $name = array_key_exists('name', $body) ? trim((string)$body['name']) : (string)($existing['name'] ?? '');
            if ($name === '' && array_key_exists('firstName', $body)) {
                $name = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));
            }
            if (array_key_exists('name', $body) && !array_key_exists('firstName', $body) && !array_key_exists('lastName', $body)) {
                if ($name === '') jsonError('Student name is required.');
                $parts = preg_split('/\s+/', $name) ?: [];
                $firstName = $parts[0] ?? '';
                if (count($parts) > 1) {
                    $lastName = $parts[count($parts) - 1];
                    $middleName = count($parts) > 2 ? implode(' ', array_slice($parts, 1, -1)) : '';
                }
            }
            if ($name === '') $name = (string)($existing['name'] ?? '');

            $documentsJson = (string)($existing['documentsJson'] ?? '[]');
            if (array_key_exists('documentsJson', $body) || array_key_exists('documents', $body)) {
                $documentsRaw = $body['documentsJson'] ?? ($body['documents'] ?? null);
                $docNorm = oxyfitNormalizeDocumentList($documentsRaw, 10);
                if (empty($docNorm['ok'])) jsonError($docNorm['error'] ?? 'Invalid document upload.');
                $documentsJson = $docNorm['json'] ?? '[]';
            }

            $db->prepare("UPDATE students SET name = ?, firstName = ?, middleName = ?, lastName = ?, gender = ?, dob = ?, belt = ?, phone = ?, email = ?, emergName = ?, emergPhone = ?, emergRelation = ?, address = ?, city = ?, state = ?, pincode = ?, govIdType = ?, govIdNumber = ?, documentsJson = ?, monthlyFee = ?, accountStatus = ?, branchId = ?, avatar = ?, notes = ?, medicalNotes = ?, membershipPlan = ?, joinDate = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
               ->execute([
                   $name,
                   $firstName,
                   $middleName,
                   $lastName,
                   trim((string)($body['gender'] ?? $existing['gender'] ?? '')) ?: ($existing['gender'] ?? 'Male'),
                   $dob,
                   trim((string)($body['belt'] ?? $existing['belt'] ?? '')) ?: ($existing['belt'] ?? 'White Belt'),
                   trim((string)($body['phone'] ?? $body['contactPhone'] ?? $existing['phone'] ?? '')),
                   $emailCheck['email'],
                   trim((string)($body['emergName'] ?? $existing['emergName'] ?? '')),
                   trim((string)($body['emergPhone'] ?? $existing['emergPhone'] ?? '')),
                   trim((string)($body['emergRelation'] ?? $existing['emergRelation'] ?? '')) ?: 'Parent / Guardian',
                   trim((string)($body['address'] ?? $existing['address'] ?? '')),
                   trim((string)($body['city'] ?? $existing['city'] ?? '')),
                   trim((string)($body['state'] ?? $existing['state'] ?? '')),
                   trim((string)($body['pincode'] ?? $existing['pincode'] ?? '')),
                   $govIdType,
                   $govIdNumber,
                   $documentsJson,
                   $monthlyFee,
                   $accountStatus,
                   $newBranchId,
                   $avatarVal,
                   trim((string)($body['notes'] ?? $existing['notes'] ?? '')),
                   trim((string)($body['medicalNotes'] ?? $existing['medicalNotes'] ?? '')),
                   trim((string)($body['membershipPlan'] ?? $existing['membershipPlan'] ?? '')) ?: 'Monthly',
                   $admissionDate,
                   $now,
                   $existing['id'],
                   $existing['institutionId']
               ]);

            logAudit('students', 'student_updated', 'student', $existing['studentId'], "Updated student {$name}.", [], $user, $existing['institutionId'], $newBranchId);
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
        logAudit('students', 'student_deleted', 'student', $existing['studentId'], "Root permanently deleted student {$existing['name']} ({$existing['studentId']}).", [], $user, $existing['institutionId'] ?? 'inst_default', $existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        jsonResponse(['success' => true, 'message' => 'Student permanently deleted.']);
    }

    if ($path === '/students/bulk-branch' && $method === 'POST') {
        $user = requirePermission('students', 'edit');
        $body = getJsonBody();
        $targetBranchRaw = trim((string)($body['branchId'] ?? ''));
        $ids = $body['studentIds'] ?? [];
        if ($targetBranchRaw === '' || empty($ids) || !is_array($ids)) {
            jsonError('Target branch and student IDs are required.');
        }
        $instId = $user['institutionId'] ?? 'inst_default';
        $targetBranch = oxyfitCanonicalBranchCode($db, $instId, $targetBranchRaw);
        assertBranchAccess($user, $targetBranch, $instId);

        // Resolve each student and enforce access against their CURRENT branch before moving.
        $lookup = $db->prepare("SELECT id, studentId, branchId FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ?");
        $toMove = [];
        foreach ($ids as $sid) {
            $sid = trim((string)$sid);
            if ($sid === '') continue;
            $lookup->execute([$sid, $sid, $instId]);
            $row = $lookup->fetch();
            if (!$row) continue;
            assertBranchAccess($user, $row['branchId'], $instId);
            $toMove[$row['id']] = $row['studentId'];
        }

        $updated = 0;
        $now = date('c');
        if (!empty($toMove)) {
            try {
                dbRunInTransaction(function (PDO $tx) use ($toMove, $targetBranch, $now, $instId, &$updated) {
                    $upd = $tx->prepare("UPDATE students SET branchId = ?, updatedAt = ? WHERE id = ? AND institutionId = ?");
                    foreach (array_keys($toMove) as $rowId) {
                        $upd->execute([$targetBranch, $now, $rowId, $instId]);
                        $updated += $upd->rowCount();
                    }
                });
            } catch (Throwable $e) {
                error_log('Bulk branch move failed: ' . $e->getMessage());
                jsonError('Could not move students. Please try again.', 500);
            }
        }
        logAudit('students', 'bulk_branch_change', 'student', implode(',', array_slice(array_values($toMove), 0, 10)), "Moved {$updated} students to branch {$targetBranch}.", [], $user, $instId, $targetBranch);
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
        $instId = $user['institutionId'] ?? 'inst_default';
        $studentKey = trim((string)($body['studentId'] ?? ''));
        if ($studentKey === '') jsonError('Student ID is required.');

        $sStmt = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
        $sStmt->execute([$studentKey, $studentKey, $instId]);
        $student = $sStmt->fetch();
        if (!$student) jsonError('Student not found.', 404);
        assertBranchAccess($user, $student['branchId'], $instId);

        $studentId = (string)$student['studentId'];
        $name = trim((string)($student['name'] ?? '')) ?: 'Athlete';
        $belt = trim((string)($student['belt'] ?? '')) ?: 'White Belt';
        $branchId = (string)($student['branchId'] ?: ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)));

        // Restrict delivery to the student's stored email; never allow an arbitrary
        // targetEmail override to turn this into an open email relay.
        $emailChk = validateEmailValue($student['email'] ?? '', false);
        if (!$emailChk['valid'] || $emailChk['email'] === '') {
            jsonError('This student does not have a valid email address on file.');
        }
        $email = $emailChk['email'];

        $brand = getSiteBrandingConfig($db, $instId, false);
        $brandTitle = trim((string)($brand['idCardTitle'] ?? '')) ?: trim((string)($brand['appTitle'] ?? '')) ?: 'OxyFit';
        $siteUrl = rtrim((string)($brand['siteUrl'] ?? ''), '/');
        $verifyUrl = $siteUrl !== '' ? $siteUrl . '/verify?id=' . rawurlencode($studentId) : '';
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
        oxyfitRequireModuleEnabled($db, 'admissions', $user['institutionId'] ?? null);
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
        oxyfitRequireModuleEnabled($db, 'admissions', $user['institutionId'] ?? null);
        $body = getJsonBody();
        $admissionId = trim((string)($body['admissionId'] ?? ''));
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($admissionId === '') jsonError('Admission ID is required.');

        $stmt = $db->prepare("SELECT * FROM pending_admissions WHERE (id = ? OR applicationId = ?) AND institutionId = ?");
        $stmt->execute([$admissionId, $admissionId, $instId]);
        $admission = $stmt->fetch();
        if (!$admission) jsonError('Admission application not found.', 404);
        assertBranchAccess($user, $admission['branchId'], $instId);
        if (($admission['status'] ?? '') !== 'pending') {
            jsonError('This admission application is no longer pending.', 409);
        }

        $beltRaw = trim((string)($body['assignedBelt'] ?? $body['belt'] ?? $admission['belt'] ?? ''));
        if ($beltRaw === '') $beltRaw = oxyfitDefaultMemberLevel($db, $instId);
        $belt = oxyfitCanonicalMemberLevel($db, $instId, $beltRaw);
        if ($belt === null) {
            jsonError('Assigned level is not valid for this institution.', 422);
        }
        // Re-sanitize uploaded documents and avatar before storing (legacy pending rows
        // may predate upload validation).
        $admissionDocsRaw = json_decode((string)($admission['documentsJson'] ?? '[]'), true);
        $admissionDocNorm = oxyfitNormalizeDocumentList(is_array($admissionDocsRaw) ? $admissionDocsRaw : [], 5);
        $admissionDocsJson = !empty($admissionDocNorm['ok']) ? (string)($admissionDocNorm['json'] ?? '[]') : '[]';
        $admissionAvatarRaw = trim((string)($admission['avatar'] ?? ''));
        if ($admissionAvatarRaw === 'assets/user.jpg' || $admissionAvatarRaw === 'assets/avatar-placeholder.png') {
            $admissionAvatarRaw = '';
        }
        $admissionAvatarChk = validateUploadedFileData($admissionAvatarRaw, 5242880, ['image/jpeg', 'image/png', 'image/webp']);
        $admissionAvatar = !empty($admissionAvatarChk['valid']) ? (string)($admissionAvatarChk['data'] ?? '') : '';
        $monthlyFee = oxyfitParseOptionalAmount($body['monthlyFee'] ?? $body['initialFee'] ?? null, oxyfitDefaultMonthlyFee($instId));
        if ($monthlyFee === false) jsonError('Monthly fee must be a valid non-negative number.');
        $regFee = oxyfitParseOptionalAmount($body['regFee'] ?? null, (float)oxyfitInstitutionFees($instId)['regFee']);
        if ($regFee === false) jsonError('Registration fee must be a valid non-negative number.');
        $totalInitial = $monthlyFee + $regFee;
        $branchId = oxyfitCanonicalBranchCode($db, $instId, $admission['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)));
        $admissionDate = oxyfitResolveAdmissionDate($admission['admissionDate'] ?? '', false);
        if (array_key_exists('admissionDate', $body) || array_key_exists('joinDate', $body)) {
            $admissionDate = oxyfitResolveAdmissionDate($body, false);
        }
        if ($admissionDate === null) $admissionDate = date('Y-m-d');

        try {
            $result = dbRunInTransaction(function (PDO $tx) use ($admission, $belt, $monthlyFee, $totalInitial, $branchId, $admissionDate, $instId, $user, $admissionDocsJson, $admissionAvatar) {
                $now = date('c');
                $studentId = generateStudentId($instId, $branchId);
                $newId = generateUuid('std');

                // Claim the pending application atomically so concurrent approvals cannot double-enrol.
                $claim = $tx->prepare("UPDATE pending_admissions SET status = 'approved', approvedAt = ?, approvedBy = ?, assignedStudentId = ? WHERE id = ? AND institutionId = ? AND status = 'pending'");
                $claim->execute([$now, $user['username'] ?? $user['name'] ?? '', $studentId, $admission['id'], $instId]);
                if ($claim->rowCount() < 1) {
                    throw new RuntimeException('This admission application is no longer pending.', 409);
                }

                $tx->prepare("INSERT INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, belt, dob, gender, bloodGroup, parentName, phone, email, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, monthlyFee, branchId, status, accountStatus, joinDate, matHours, medicalNotes, membershipPlan, admissionRef, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'present', 'active', ?, 0, ?, ?, ?, ?, ?)")
                   ->execute([
                       $newId, $instId, $studentId, $admission['name'],
                       $admission['firstName'] ?? '', $admission['middleName'] ?? '', $admission['lastName'] ?? '',
                       $belt, $admission['dob'] ?? '', $admission['gender'] ?? 'Male', $admission['bloodGroup'] ?? '',
                       $admission['parentName'] ?? $admission['name'], $admission['phone'] ?? '', $admission['email'] ?? '',
                       $admission['emergName'] ?? '', $admission['emergPhone'] ?? '', $admission['emergRelation'] ?? 'Parent / Guardian',
                       $admission['address'] ?? '', $admission['city'] ?? 'Jaipur', $admission['state'] ?? 'Rajasthan',
                       $admission['pincode'] ?? '', $admission['govIdType'] ?? 'Aadhaar Card', $admission['govIdNumber'] ?? '',
                       $admissionAvatar, $admissionDocsJson,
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
                    'referenceKey' => "adm:{$admission['applicationId']}",
                    'notes' => "Admission approval for application {$admission['applicationId']}"
                ], $user);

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
        } catch (Throwable $e) {
            if ($e instanceof PDOException) {
                if (preg_match('/UNIQUE|Duplicate entry/i', $e->getMessage())) {
                    jsonError('This admission application has already been processed.', 409);
                }
                throw $e;
            }
            $code = (int)$e->getCode();
            $msg = $e->getMessage();
            if ($code === 409 || $code === 404) jsonError($msg, $code);
            if (stripos($msg, 'Duplicate financial transaction') !== false || stripos($msg, 'Duplicate or invalid financial transaction') !== false) {
                jsonError($msg, 409);
            }
            jsonError($msg, 400);
        }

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
        oxyfitRequireModuleEnabled($db, 'admissions', $user['institutionId'] ?? null);
        $body = getJsonBody();
        $admissionId = trim((string)($body['admissionId'] ?? ''));
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($admissionId === '') jsonError('Admission ID is required.');

        $stmt = $db->prepare("SELECT * FROM pending_admissions WHERE (id = ? OR applicationId = ?) AND institutionId = ?");
        $stmt->execute([$admissionId, $admissionId, $instId]);
        $admission = $stmt->fetch();
        if (!$admission) jsonError('Admission application not found.', 404);
        assertBranchAccess($user, $admission['branchId'], $instId);
        if (($admission['status'] ?? '') !== 'pending') {
            jsonError('This admission application is no longer pending.', 409);
        }

        $reason = oxyfitSafeText($body['rejectionReason'] ?? '', 300) ?: 'Details did not meet requirements.';
        try {
            dbRunInTransaction(function (PDO $tx) use ($admission, $reason, $user, $instId) {
                $upd = $tx->prepare("UPDATE pending_admissions SET status = 'rejected', rejectedAt = ?, rejectedBy = ?, rejectionReason = ? WHERE id = ? AND institutionId = ? AND status = 'pending'");
                $upd->execute([date('c'), $user['username'] ?? $user['name'] ?? '', $reason, $admission['id'], $instId]);
                if ($upd->rowCount() < 1) {
                    throw new RuntimeException('This admission application is no longer pending.', 409);
                }
            });
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code === 409 || $code === 404) jsonError($e->getMessage(), $code);
            error_log('Admission rejection failed: ' . $e->getMessage());
            jsonError('Could not reject this admission application. Please try again.', 500);
        }

        $appRef = $admission['applicationId'] ?? $admissionId;
        logActivity('Admission Rejected', "Admission #{$appRef} rejected by {$user['name']}.", 'enrollment', $user['name'], '', $instId, $admission['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId), $user['id']);
        logAudit('applications', 'admission_rejected', 'pending_admission', $appRef, "Rejected admission #{$appRef}: {$reason}", [], $user, $instId, $admission['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        try {
            triggerWorkflowEvent($db, 'admission_rejected', [
                'institutionId' => $instId,
                'branchId' => $admission['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId),
                'entityId' => $appRef,
                'recipientName' => $admission['parentName'] ?: $admission['name'],
                'recipientPhone' => $admission['phone'] ?? '',
                'recipientEmail' => $admission['email'] ?? '',
                'variables' => [
                    'studentName' => $admission['name'],
                    'parentName' => $admission['parentName'] ?: $admission['name'],
                    'applicationNumber' => $appRef
                ]
            ]);
        } catch (Throwable $we) {}
        jsonResponse(['success' => true, 'message' => "Admission #{$appRef} marked as rejected."]);
    }

    // 3. Belt Examinations Approval / Rejection / Delete
    if ($path === '/belt-exams' && $method === 'GET') {
        $user = requirePermission('exams', 'view');
        oxyfitRequireModuleEnabled($db, 'exams', $user['institutionId'] ?? null);
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all', 'dojoBranch');
        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE {$where} ORDER BY createdAt DESC");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'beltExams' => $stmt->fetchAll()]);
    }

    if ($path === '/belt-exams/approve' && $method === 'POST') {
        $user = requirePermission('exams', 'approve');
        oxyfitRequireModuleEnabled($db, 'exams', $user['institutionId'] ?? null);
        $body = getJsonBody();
        $examId = trim((string)($body['examId'] ?? $body['id'] ?? ''));
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($examId === '') jsonError('Exam application ID is required.');

        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$examId, $examId, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);
        if (($exam['status'] ?? '') !== 'pending') {
            jsonError('This belt exam application is no longer pending.', 409);
        }

        $targetRaw = trim((string)($body['targetBelt'] ?? $exam['targetBelt'] ?? ''));
        if ($targetRaw === '') jsonError('Target belt is required.');
        $targetBelt = oxyfitCanonicalMemberLevel($db, $instId, $targetRaw);
        if ($targetBelt === null) {
            jsonError('Target level is not valid for this institution.', 422);
        }
        $allowedLevels = oxyfitInstitutionLevelOptions($db, $instId);
        $now = date('c');

        try {
            dbRunInTransaction(function (PDO $tx) use ($exam, $targetBelt, $now, $user, $instId, $allowedLevels) {
                // Fetch student first: promotion requires an existing record and must
                // advance to a higher configured level (never demote or no-op).
                $stuStmt = $tx->prepare("SELECT id, belt FROM students WHERE studentId = ? AND institutionId = ? LIMIT 1");
                $stuStmt->execute([$exam['studentId'], $instId]);
                $stuRow = $stuStmt->fetch();
                if (!$stuRow) {
                    throw new RuntimeException('Student record not found for this exam application.', 404);
                }
                $currentRaw = trim((string)($stuRow['belt'] ?? ''));
                if ($currentRaw !== '') {
                    $currentCanon = oxyfitCanonicalMemberLevel($tx, $instId, $currentRaw);
                    $curIdx = $currentCanon !== null ? array_search($currentCanon, $allowedLevels, true) : false;
                    $tgtIdx = array_search($targetBelt, $allowedLevels, true);
                    if ($curIdx !== false && $tgtIdx !== false && $tgtIdx <= $curIdx) {
                        throw new RuntimeException('Target level must be higher than the student\'s current level.', 422);
                    }
                }
                $upd = $tx->prepare("UPDATE belt_exams SET status = 'approved', targetBelt = ?, approvedBy = ?, approvedAt = ? WHERE id = ? AND institutionId = ? AND status = 'pending'");
                $upd->execute([$targetBelt, $user['username'] ?? $user['name'] ?? '', $now, $exam['id'], $instId]);
                if ($upd->rowCount() < 1) {
                    throw new RuntimeException('This belt exam application is no longer pending.', 409);
                }
                $tx->prepare("UPDATE students SET belt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                    ->execute([$targetBelt, $now, $stuRow['id'], $instId]);
            });
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code === 409 || $code === 404 || $code === 422) jsonError($e->getMessage(), $code);
            error_log('Belt exam approval failed: ' . $e->getMessage());
            jsonError('Could not approve this belt exam application. Please try again.', 500);
        }

        logAudit('exams', 'belt_exam_approved', 'belt_exam', $exam['examAppId'], "Promoted {$exam['candidateName']} ({$exam['studentId']}) to {$targetBelt}.", [], $user, $instId, $exam['dojoBranch']);
        try {
            $sStmt = $db->prepare("SELECT name, parentName, phone, email FROM students WHERE studentId = ? AND institutionId = ?");
            $sStmt->execute([$exam['studentId'], $instId]);
            $stRow = $sStmt->fetch();
            if ($stRow) {
                triggerWorkflowEvent($db, 'exam_notification', [
                    'institutionId' => $instId,
                    'branchId' => $exam['dojoBranch'] ?? oxyfitResolveDefaultBranchId($db, $instId),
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
        oxyfitRequireModuleEnabled($db, 'exams', $user['institutionId'] ?? null);
        $body = getJsonBody();
        $examId = trim((string)($body['examId'] ?? $body['id'] ?? ''));
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($examId === '') jsonError('Exam application ID is required.');

        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$examId, $examId, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);
        if (($exam['status'] ?? '') !== 'pending') {
            jsonError('This belt exam application is no longer pending.', 409);
        }

        $reason = oxyfitSafeText($body['reason'] ?? '', 300) ?: 'Not approved';
        try {
            dbRunInTransaction(function (PDO $tx) use ($exam, $reason, $user, $instId) {
                $upd = $tx->prepare("UPDATE belt_exams SET status = 'rejected', rejectedBy = ?, rejectedAt = ?, rejectionReason = ? WHERE id = ? AND institutionId = ? AND status = 'pending'");
                $upd->execute([$user['username'] ?? $user['name'] ?? '', date('c'), $reason, $exam['id'], $instId]);
                if ($upd->rowCount() < 1) {
                    throw new RuntimeException('This belt exam application is no longer pending.', 409);
                }
            });
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code === 409 || $code === 404) jsonError($e->getMessage(), $code);
            error_log('Belt exam rejection failed: ' . $e->getMessage());
            jsonError('Could not reject this belt exam application. Please try again.', 500);
        }

        logAudit('exams', 'belt_exam_rejected', 'belt_exam', $exam['examAppId'], "Rejected belt exam application #{$exam['examAppId']}.", [], $user, $instId, $exam['dojoBranch'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        jsonResponse(['success' => true, 'message' => 'Belt exam application rejected.']);
    }

    if ($path === '/belt-exams' && $method === 'DELETE') {
        $user = requirePermission('exams', 'delete');
        oxyfitRequireModuleEnabled($db, 'exams', $user['institutionId'] ?? null);
        $id = trim($_GET['id'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($id === '') jsonError('Exam application ID is required.');
        $stmt = $db->prepare("SELECT * FROM belt_exams WHERE (id = ? OR examAppId = ?) AND institutionId = ?");
        $stmt->execute([$id, $id, $instId]);
        $exam = $stmt->fetch();
        if (!$exam) jsonError('Belt exam application not found.', 404);
        assertBranchAccess($user, $exam['dojoBranch'], $instId);
        $db->prepare("DELETE FROM belt_exams WHERE id = ? AND institutionId = ?")->execute([$exam['id'], $instId]);
        logAudit('exams', 'belt_exam_deleted', 'belt_exam', $exam['examAppId'], "Deleted belt exam application #{$exam['examAppId']} ({$exam['candidateName']}).", [], $user, $instId, $exam['dojoBranch'] ?? oxyfitResolveDefaultBranchId($db, $instId));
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
            $now = date('c');
            $existing = null;

            if ($method === 'PUT') {
                $id = trim((string)($body['id'] ?? ''));
                if ($id === '') jsonError('Form ID is required.');
                $fStmt = $db->prepare("SELECT * FROM application_forms WHERE id = ? LIMIT 1");
                $fStmt->execute([$id]);
                $existing = $fStmt->fetch();
                if (!$existing) jsonError('Application form not found.', 404);
                if (!isRootUser($user) && $existing['institutionId'] !== $instId) {
                    jsonError('403 Forbidden. Cross-tenant application form modification denied.', 403);
                }
                assertBranchAccess($user, $existing['branchId'], $existing['institutionId']);
            } else {
                $id = generateUuid('frm');
            }

            $formInstId = ($existing && isRootUser($user)) ? ($existing['institutionId'] ?: $instId) : $instId;
            $branchId = (array_key_exists('branchId', $body) && trim((string)$body['branchId']) !== '')
                ? trim((string)$body['branchId'])
                : ($existing ? ($existing['branchId'] ?: ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId))) : ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)));
            if ($branchId === '') $branchId = oxyfitResolveDefaultBranchId($db, $formInstId);
            assertBranchAccess($user, $branchId, $formInstId);

            $title = array_key_exists('title', $body)
                ? trim((string)$body['title'])
                : trim((string)($existing['title'] ?? ''));
            if ($title === '') jsonError('Form title is required.');

            $slug = array_key_exists('slug', $body) && trim((string)$body['slug']) !== ''
                ? trim((string)$body['slug'])
                : ($existing ? (string)$existing['slug'] : generateSlug($title));
            if ($existing && $slug === '') $slug = generateSlug($title);

            $slugChk = $db->prepare("SELECT id FROM application_forms WHERE slug = ? AND id <> ? LIMIT 1");
            $slugChk->execute([$slug, $id]);
            if ($slugChk->fetchColumn()) jsonError('This form slug is already in use.', 409);

            $formType = array_key_exists('formType', $body) && trim((string)$body['formType']) !== ''
                ? trim((string)$body['formType'])
                : ($existing ? ($existing['formType'] ?: 'admission') : 'custom');

            $description = array_key_exists('description', $body)
                ? trim((string)$body['description'])
                : (string)($existing['description'] ?? '');

            if (array_key_exists('fields', $body)) {
                $fieldsJson = json_encode($body['fields'] ?? [], JSON_UNESCAPED_UNICODE) ?: '[]';
            } elseif ($existing) {
                $fieldsJson = (string)($existing['fieldsJson'] ?? '[]');
            } else {
                $fieldsJson = '[]';
            }

            $accessMode = array_key_exists('accessMode', $body)
                ? (($body['accessMode'] === 'token') ? 'token' : 'public')
                : (($existing && ($existing['accessMode'] ?? '') === 'token') ? 'token' : 'public');
            if ($accessMode === 'token') {
                $accessToken = trim((string)($body['accessToken'] ?? ''));
                if ($accessToken === '') {
                    $accessToken = ($existing && trim((string)($existing['accessToken'] ?? '')) !== '')
                        ? (string)$existing['accessToken']
                        : bin2hex(random_bytes(8));
                }
            } else {
                $accessToken = null;
            }

            $expiresAt = null;
            if (array_key_exists('expiresAt', $body)) {
                $expiresRaw = trim((string)($body['expiresAt'] ?? ''));
                if ($expiresRaw !== '') {
                    if (strtotime($expiresRaw) === false) {
                        jsonError('Expiry must be a valid date/time.');
                    }
                    $expiresAt = $expiresRaw;
                }
            } elseif ($existing) {
                $expiresAt = ($existing['expiresAt'] ?? '') !== '' ? $existing['expiresAt'] : null;
            }

            $maxSubmissions = array_key_exists('maxSubmissions', $body)
                ? max(0, (int)$body['maxSubmissions'])
                : ($existing ? (int)($existing['maxSubmissions'] ?? 0) : 0);

            $status = array_key_exists('status', $body) && in_array($body['status'], ['active', 'inactive'], true)
                ? $body['status']
                : ($existing ? (($existing['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active') : 'active');

            try {
                if ($existing) {
                    $db->prepare("UPDATE application_forms SET branchId = ?, slug = ?, title = ?, formType = ?, description = ?, fieldsJson = ?, accessMode = ?, accessToken = ?, expiresAt = ?, maxSubmissions = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                       ->execute([
                           $branchId, $slug, $title, $formType, $description, $fieldsJson,
                           $accessMode, $accessToken, $expiresAt, $maxSubmissions, $status, $now,
                           $id, $existing['institutionId']
                       ]);
                } else {
                    $db->prepare("INSERT INTO application_forms (id, institutionId, branchId, slug, title, formType, description, fieldsJson, accessMode, accessToken, expiresAt, maxSubmissions, submissionCount, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)")
                       ->execute([
                           $id, $formInstId, $branchId, $slug, $title, $formType, $description, $fieldsJson,
                           $accessMode, $accessToken, $expiresAt, $maxSubmissions, $status,
                           $user['username'], $now, $now
                       ]);
                }
            } catch (PDOException $e) {
                if (preg_match('/UNIQUE|Duplicate entry|application_forms\.slug/i', $e->getMessage())) {
                    jsonError('This form slug is already in use.', 409);
                }
                throw $e;
            }

            logAudit('applications', 'form_configured', 'application_form', $id, "Configured dynamic form '{$title}' (slug: {$slug}, expires: " . ($expiresAt ?? 'never') . ").", [], $user, $formInstId, $branchId);
            $fStmt = $db->prepare("SELECT * FROM application_forms WHERE id = ?");
            $fStmt->execute([$id]);
            jsonResponse(['success' => true, 'form' => $fStmt->fetch(), 'message' => 'Application form link saved successfully.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('applications', 'configure');
            $id = trim($_GET['id'] ?? '');
            $instId = $user['institutionId'] ?? 'inst_default';
            if ($id === '') jsonError('Form ID is required.');
            $fStmt = $db->prepare("SELECT * FROM application_forms WHERE id = ? LIMIT 1");
            $fStmt->execute([$id]);
            $row = $fStmt->fetch();
            if (!$row) jsonError('Application form not found.', 404);
            if (!isRootUser($user) && $row['institutionId'] !== $instId) {
                jsonError('403 Forbidden. Cross-tenant application form deletion denied.', 403);
            }
            assertBranchAccess($user, $row['branchId'], $row['institutionId']);
            $db->prepare("DELETE FROM application_forms WHERE id = ? AND institutionId = ?")->execute([$id, $row['institutionId']]);
            logAudit('applications', 'form_deleted', 'application_form', $id, "Deleted application form '{$row['title']}' (slug: {$row['slug']}).", [], $user, $row['institutionId'] ?: $instId, $row['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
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
        $id = trim((string)($body['id'] ?? ''));
        if ($id === '') jsonError('Application ID is required.');
        $status = in_array($body['status'] ?? '', ['approved', 'rejected', 'pending'], true) ? $body['status'] : 'pending';
        $instId = $user['institutionId'] ?? 'inst_default';

        $cStmt = $db->prepare("SELECT * FROM custom_applications WHERE id = ? AND institutionId = ? LIMIT 1");
        $cStmt->execute([$id, $instId]);
        $row = $cStmt->fetch();
        if (!$row) jsonError('Application not found.', 404);
        assertBranchAccess($user, $row['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId), $instId);

        $db->prepare("UPDATE custom_applications SET status = ?, reviewedBy = ?, reviewedAt = ?, reviewNotes = ? WHERE id = ? AND institutionId = ?")
           ->execute([$status, $user['username'], date('c'), trim((string)($body['reviewNotes'] ?? '')), $id, $instId]);
        $appRef = $row['applicationId'] ?? $id;
        logAudit('applications', 'custom_app_reviewed', 'custom_application', $appRef, "Marked custom application {$appRef} as {$status}.", [], $user, $instId, $row['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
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
            $studentId = trim((string)($body['studentId'] ?? ''));
            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (!oxyfitIsValidYmdDate($date)) jsonError('Attendance date must be a valid date (YYYY-MM-DD).');
            $statusRaw = strtolower(trim((string)($body['status'] ?? 'present')));
            $status = in_array($statusRaw, ['present', 'absent', 'excused'], true) ? $statusRaw : 'present';

            if ($studentId === '') jsonError('Student ID is required.');
            $sStmt = $db->prepare("SELECT * FROM students WHERE (LOWER(studentId) = LOWER(?) OR id = ?) AND institutionId = ?");
            $sStmt->execute([$studentId, $studentId, $instId]);
            $student = $sStmt->fetch();
            if (!$student) jsonError('Student not found.', 404);
            $branchId = $student['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
            assertBranchAccess($user, $branchId, $instId);

            $now = date('c');
            $timeStr = date('h:i A');

            $chk = $db->prepare("SELECT * FROM attendance WHERE institutionId = ? AND studentId = ? AND date = ? LIMIT 1");
            $chk->execute([$instId, $student['studentId'], $date]);
            $existing = $chk->fetch();
            if ($existing) {
                assertBranchAccess($user, $existing['branchId'] ?? $branchId, $instId);
                if (!$isCorrection) {
                    jsonError("Duplicate attendance prevented: {$student['name']} is already marked {$existing['status']} on {$date}.", 409);
                }
            }

            if (!$existing && $isCorrection) {
                jsonError('Attendance record not found to correct for this student and date.', 404);
            }

            if ($existing) {
                $correctionReason = oxyfitSafeText($body['correctionReason'] ?? '', 200) ?: 'Manual correction';
                $notes = trim((string)($body['notes'] ?? $existing['notes'] ?? ''));
                $oldPresent = (($existing['status'] ?? '') === 'present') ? 1 : 0;
                $newPresent = ($status === 'present') ? 1 : 0;
                $matDelta = $newPresent - $oldPresent;
                $isToday = ($date === date('Y-m-d'));
                try {
                    dbRunInTransaction(function (PDO $tx) use ($existing, $status, $user, $correctionReason, $notes, $now, $instId, $student, $matDelta, $isToday) {
                        $upd = $tx->prepare("UPDATE attendance SET status = ?, correctedBy = ?, correctionReason = ?, notes = ?, updatedAt = ? WHERE id = ? AND institutionId = ?");
                        $upd->execute([$status, $user['username'], $correctionReason, $notes, $now, $existing['id'], $instId]);
                        if ($upd->rowCount() < 1) {
                            // MySQL reports 0 affected rows for a no-op same-values update; distinguish that from a missing row.
                            $chkRow = $tx->prepare("SELECT id FROM attendance WHERE id = ? AND institutionId = ? LIMIT 1");
                            $chkRow->execute([$existing['id'], $instId]);
                            if (!$chkRow->fetchColumn()) {
                                throw new RuntimeException('Attendance record could not be updated.', 409);
                            }
                        }
                        // Keep today's status and matHours counter consistent with the corrected value.
                        if ($isToday) {
                            $driver = $tx->getAttribute(PDO::ATTR_DRIVER_NAME);
                            $clamp = $driver === 'mysql' ? 'GREATEST(matHours + ?, 0)' : 'MAX(matHours + ?, 0)';
                            $tx->prepare("UPDATE students SET status = ?, matHours = {$clamp}, updatedAt = ? WHERE id = ? AND institutionId = ?")
                               ->execute([$status, $matDelta, $now, $student['id'], $instId]);
                        }
                    });
                } catch (Throwable $e) {
                    $code = (int)$e->getCode();
                    if ($code === 409 || $code === 404) jsonError($e->getMessage(), $code);
                    throw $e;
                }
                logAudit('attendance', 'attendance_corrected', 'attendance', $existing['id'], "Updated attendance for {$student['studentId']} on {$date} ({$existing['status']} -> {$status}).", [], $user, $instId, $existing['branchId'] ?? $branchId);
            } else {
                $attId = generateUuid('att');
                $notes = trim((string)($body['notes'] ?? ''));
                try {
                    dbRunInTransaction(function (PDO $tx) use ($attId, $instId, $date, $student, $branchId, $timeStr, $status, $user, $now, $notes) {
                        $tx->prepare("INSERT INTO attendance (id, institutionId, date, studentId, studentName, branchId, time, status, checkInBy, checkInAt, notes, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$attId, $instId, $date, $student['studentId'], $student['name'], $branchId, $timeStr, $status, $user['username'], $now, $notes, $now, $now]);
                        if ($date === date('Y-m-d')) {
                            $tx->prepare("UPDATE students SET status = ?, matHours = matHours + ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                               ->execute([$status, $status === 'present' ? 1 : 0, $now, $student['id'], $instId]);
                        }
                    });
                } catch (PDOException $e) {
                    if (preg_match('/UNIQUE|Duplicate entry/i', $e->getMessage())) {
                        jsonError('Duplicate attendance entry on same date is prevented.', 409);
                    }
                    throw $e;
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
            $staffId = trim((string)($body['staffId'] ?? $body['userId'] ?? ''));
            if ($staffId === '') jsonError('Staff ID is required.');
            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (!oxyfitIsValidYmdDate($date)) jsonError('Staff attendance date must be a valid date (YYYY-MM-DD).');
            $statusRaw = strtolower(trim((string)($body['status'] ?? 'present')));
            $status = in_array($statusRaw, ['present', 'absent', 'half_day', 'leave'], true) ? $statusRaw : 'present';

            $uStmt = $db->prepare("SELECT * FROM users WHERE (staffId = ? OR id = ? OR LOWER(username) = LOWER(?)) AND institutionId = ?");
            $uStmt->execute([$staffId, $staffId, $staffId, $instId]);
            $staff = $uStmt->fetch();
            if (!$staff) jsonError('Staff member not found.', 404);
            $targetRole = strtolower((string)($staff['role'] ?? ''));
            $targetUname = strtolower((string)($staff['username'] ?? ''));
            if (isProtectedPrivilegedAccount(['username' => $targetUname, 'role' => $targetRole])) {
                jsonError('403 Forbidden. Administrator accounts are exempt from Staff Attendance marking.', 403);
            }
            $branchId = $staff['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
            assertBranchAccess($user, $branchId, $instId);

            $now = date('c');
            $timeStr = date('h:i A');
            $resolvedStaffId = ($staff['staffId'] ?? '') ?: $staff['id'];
            $hasCheckOut = !empty($body['checkOut']);
            $notes = trim((string)($body['notes'] ?? ''));

            $chk = $db->prepare("SELECT id, branchId, checkOutAt FROM staff_attendance WHERE institutionId = ? AND staffId = ? AND date = ? LIMIT 1");
            $chk->execute([$instId, $resolvedStaffId, $date]);
            $existing = $chk->fetch();
            if ($existing) {
                assertBranchAccess($user, $existing['branchId'] ?? $branchId, $instId);
            }

            try {
                dbRunInTransaction(function (PDO $tx) use ($existing, $status, $hasCheckOut, $now, $notes, $instId, $resolvedStaffId, $branchId, $staff, $date, $timeStr, $user) {
                    if ($existing) {
                        $checkOutAt = $hasCheckOut ? $now : ($existing['checkOutAt'] ?? null);
                        $upd = $tx->prepare("UPDATE staff_attendance SET status = ?, checkOutAt = ?, notes = ?, updatedAt = ? WHERE id = ? AND institutionId = ?");
                        $upd->execute([$status, $checkOutAt, $notes, $now, $existing['id'], $instId]);
                        if ($upd->rowCount() < 1) {
                            // MySQL reports 0 affected rows for a no-op same-values update; distinguish that from a missing row.
                            $chkRow = $tx->prepare("SELECT id FROM staff_attendance WHERE id = ? AND institutionId = ? LIMIT 1");
                            $chkRow->execute([$existing['id'], $instId]);
                            if (!$chkRow->fetchColumn()) {
                                throw new RuntimeException('Staff attendance could not be updated.', 409);
                            }
                        }
                    } else {
                        $id = generateUuid('sa');
                        $tx->prepare("INSERT INTO staff_attendance (id, institutionId, branchId, staffId, userId, staffName, date, time, checkInAt, status, notes, markedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$id, $instId, $branchId, $resolvedStaffId, $staff['id'], $staff['name'], $date, $timeStr, $now, $status, $notes, $user['username'], $now, $now]);
                    }
                });
            } catch (PDOException $e) {
                if (preg_match('/UNIQUE|Duplicate entry/i', $e->getMessage())) {
                    jsonError('Duplicate staff attendance entry on same date is prevented.', 409);
                }
                throw $e;
            } catch (Throwable $e) {
                $code = (int)$e->getCode();
                if ($code === 409 || $code === 404) jsonError($e->getMessage(), $code);
                throw $e;
            }

            logAudit('attendance', 'staff_attendance_marked', 'staff_attendance', $resolvedStaffId, "Marked staff {$staff['name']} as {$status} on {$date}.", [], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'message' => "Staff attendance updated for {$staff['name']}."]);
        }
    }

    // 7. Attendance Notifications & Holiday Notice
    if ($path === '/attendance/notify' && $method === 'POST') {
        $user = requirePermission('attendance', 'create');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $activeBranch = $user['activeBranchId'] ?? 'all';
        $fallbackBranch = $activeBranch === 'all' ? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : $activeBranch;

        $studentKey = trim((string)($body['studentId'] ?? ''));
        if ($studentKey === '') jsonError('Student ID is required.');
        $name = '';
        $branchId = $fallbackBranch;
        $email = '';

        $sStmt = $db->prepare("SELECT * FROM students WHERE (LOWER(studentId) = LOWER(?) OR id = ?) AND institutionId = ? LIMIT 1");
        $sStmt->execute([$studentKey, $studentKey, $instId]);
        $student = $sStmt->fetch();
        if (!$student) jsonError('Student not found.', 404);
        $branchId = $student['branchId'] ?? $fallbackBranch;
        assertBranchAccess($user, $branchId, $instId);
        $name = trim((string)($student['name'] ?? '')) ?: 'Athlete';

        // Recipient must be the student's stored email (no arbitrary override relay).
        $emailChk = validateEmailValue($student['email'] ?? '', false);
        $email = $emailChk['valid'] ? $emailChk['email'] : '';
        if ($email === '') jsonError('This student does not have a valid email address on file.');

        $status = strtoupper(trim((string)($body['status'] ?? 'PRESENT')));
        if (!in_array($status, ['PRESENT', 'ABSENT', 'EXCUSED'], true)) $status = 'PRESENT';
        $date = trim((string)($body['date'] ?? ''));
        if ($date === '') $date = date('Y-m-d');
        if (!oxyfitIsValidYmdDate($date)) jsonError('Attendance date must be a valid date (YYYY-MM-DD).');
        $time = trim((string)($body['time'] ?? '')) ?: date('h:i A');

        $eName = oxyfitSaEsc($name);
        $eStatus = oxyfitSaEsc($status);
        $eDate = oxyfitSaEsc($date);
        $eTime = oxyfitSaEsc($time);

        enqueueJob($db, 'email', [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'category' => $status === 'PRESENT' ? 'attendance_present' : 'attendance_absent',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => "Attendance Update ({$eStatus}) - {$eName}",
            'contentHtml' => "<p><strong>{$eName}</strong> was marked <strong>{$eStatus}</strong> on {$eDate} at {$eTime}.</p>",
            'triggeredBy' => $user['username']
        ], $instId, $branchId);
        jsonResponse(['success' => true, 'message' => 'Attendance check-in notification queued.']);
    }

    if ($path === '/attendance/holiday' && $method === 'POST') {
        $user = requirePermission('attendance', 'manage');
        $body = getJsonBody();
        $holidayName = trim((string)($body['holidayName'] ?? '')) ?: 'Academy Holiday';
        $date = trim((string)($body['date'] ?? ''));
        if ($date === '') $date = date('Y-m-d');
        if (!oxyfitIsValidYmdDate($date)) jsonError('Holiday date must be a valid date (YYYY-MM-DD).');
        $notes = trim((string)($body['notes'] ?? '')) ?: 'Regular training resumes on the next working day.';
        $instId = $user['institutionId'] ?? 'inst_default';
        $activeBranch = $user['activeBranchId'] ?? 'all';

        $params = [];
        $where = buildScopeWhere($user, '', $params, $activeBranch);
        $stmt = $db->prepare("SELECT name, email, branchId FROM students WHERE {$where} AND accountStatus = 'active'");
        $stmt->execute($params);
        $queued = 0;
        $eHoliday = oxyfitSaEsc($holidayName);
        $eDate = oxyfitSaEsc($date);
        $eNotes = oxyfitSaEsc($notes);
        foreach ($stmt->fetchAll() as $st) {
            if (!empty($st['email']) && filter_var($st['email'], FILTER_VALIDATE_EMAIL)) {
                enqueueJob($db, 'email', [
                    'institutionId' => $instId,
                    'branchId' => $st['branchId'],
                    'category' => 'holiday',
                    'targetEmail' => $st['email'],
                    'targetName' => $st['name'],
                    'subject' => "Holiday Notice: {$eHoliday} ({$eDate})",
                    'contentHtml' => "<p>Please note that the academy will remain closed on <strong>{$eDate}</strong> for <strong>{$eHoliday}</strong>.</p><p>{$eNotes}</p>",
                    'triggeredBy' => $user['username']
                ], $instId, $st['branchId']);
                $queued++;
            }
        }

        logActivity('Holiday Notice Dispatched', "Holiday notice for {$holidayName} on {$date} queued for {$queued} athletes.", 'system', $user['name'], '', $instId, $user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId), $user['id']);
        jsonResponse(['success' => true, 'queued' => $queued, 'message' => "Holiday notices queued for {$queued} active athletes."]);
    }

    return false;
}

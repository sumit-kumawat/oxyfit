<?php
// Public API Routes (Unauthenticated Portals & Health/Version)

require_once __DIR__ . '/../../includes/services/workflows.php';

function handlePublicRoutes($path, $method) {
    $db = getDB();

    // 1. Version Endpoint (includes short dynamic release bullet points for update dropdown)
    if ($path === '/version' || $path === '/public/version') {
        $rel = getLatestReleaseUpdateInfo($db ?: null);
        jsonResponse([
            'success' => true,
            'version' => APP_VERSION,
            'nextVersion' => incrementSemanticVersion(APP_VERSION, 'patch'),
            'releaseTitle' => $rel['title'],
            'updates' => $rel['updates'],
            'releasedAt' => $rel['releasedAt'],
            'serverBuildId' => SERVER_BUILD_ID,
            'buildId' => SERVER_BUILD_ID,
            'status' => 'online'
        ]);
    }

    // 2. Public CAPTCHA Challenge
    if ($path === '/public/captcha' && $method === 'GET') {
        jsonResponse(generateCaptcha());
    }

    // 3. Public Form & Portal Config (supports dynamic ?slug=... and active branches)
    if ($path === '/public/form-config' && $method === 'GET') {
        $slug = trim($_GET['slug'] ?? '');
        $form = null;
        $formError = null;
        $instId = 'inst_default';

        if ($db && $slug !== '') {
            $stmt = $db->prepare("SELECT * FROM application_forms WHERE slug = ?");
            $stmt->execute([$slug]);
            $form = $stmt->fetch();
            if (!$form) {
                $formError = 'Application form link not found.';
            } else {
                $instId = $form['institutionId'] ?? 'inst_default';
                if (($form['status'] ?? 'active') !== 'active') {
                    $formError = 'This application form has been deactivated by administration.';
                } elseif (!empty($form['expiresAt']) && strtotime($form['expiresAt']) < time()) {
                    $formError = 'This application link has expired on ' . date('d M Y', strtotime($form['expiresAt'])) . '.';
                } elseif ((int)$form['maxSubmissions'] > 0 && (int)$form['submissionCount'] >= (int)$form['maxSubmissions']) {
                    $formError = 'Maximum application submission limit reached for this link.';
                } elseif (($form['accessMode'] ?? 'public') === 'token') {
                    $tok = trim($_GET['token'] ?? '');
                    if (!$tok || !hash_equals((string)$form['accessToken'], $tok)) {
                        $formError = 'A valid access token is required to open this application form.';
                    }
                }
            }
        }

        $cfg = [];
        $branches = [];
        if ($db) {
            foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
                $cfg[$r['key']] = $r['value'];
            }
            $bStmt = $db->prepare("SELECT id, institutionId, name, code, city, isDefault, sortOrder, status FROM branches WHERE institutionId = ? AND status = 'active' ORDER BY isDefault DESC, COALESCE(sortOrder, 999) ASC, name ASC");
            $bStmt->execute([$instId]);
            $branches = $bStmt->fetchAll();
        }

        $gate = getBeltExamGateStatus($db, $instId);

        jsonResponse([
            'success' => true,
            'version' => APP_VERSION,
            'systemName' => $cfg['appSubtitle'] ?? $cfg['system_name'] ?? 'OxyFit',
            'logoUrl' => $cfg['logoUrl'] ?? 'https://www.oxyfit.app/logo.png',
            'branches' => $branches,
            'beltExamEnabled' => $gate['enabled'],
            'beltExamReason' => $gate['reason'],
            'form' => $form ? [
                'id' => $form['id'],
                'slug' => $form['slug'],
                'title' => $form['title'],
                'formType' => $form['formType'],
                'description' => $form['description'],
                'branchId' => $form['branchId'],
                'fields' => json_decode($form['fieldsJson'] ?? '[]', true) ?: [],
                'expiresAt' => $form['expiresAt'],
                'status' => $form['status']
            ] : null,
            'formError' => $formError
        ]);
    }

    // 4. Public Member / Athlete / Staff Verification (Hides Private Contact Details Strictly)
    if (strpos($path, '/public/verify-athlete') === 0 && $method === 'GET') {
        $id = trim($_GET['id'] ?? ($_GET['studentId'] ?? ''));
        if ($id === '' || !$db) {
            jsonError('Verification record not found.', 404);
        }
        $defaultLogo = 'https://www.oxyfit.app/logo.png';
        $stmt = $db->prepare("SELECT s.id, s.institutionId, s.studentId, s.name, s.belt, s.branchId, s.accountStatus, s.joinDate, s.matHours, s.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, b.name AS branchName FROM students s LEFT JOIN institutions i ON i.id = s.institutionId LEFT JOIN branches b ON (b.code = s.branchId OR b.id = s.branchId) AND b.institutionId = s.institutionId WHERE LOWER(s.studentId) = LOWER(?) OR s.id = ? LIMIT 1");
        $stmt->execute([$id, $id]);
        $student = $stmt->fetch();
        if ($student) {
            if (empty($student['avatar'])) $student['avatar'] = $defaultLogo;
            if (empty($student['institutionLogo'])) $student['institutionLogo'] = $defaultLogo;
            $student['memberType'] = 'Student';
            $student['memberCode'] = $student['studentId'];
            $student['roleOrBelt'] = $student['belt'] ?: 'White Belt';
            $student['status'] = $student['accountStatus'] ?: 'active';
            jsonResponse(['verified' => true, 'success' => true, 'member' => $student, 'student' => $student]);
        }

        // Also support Staff / Employee verification by Staff ID or User ID (excluding Root)
        $uStmt = $db->prepare("SELECT u.id, u.institutionId, u.staffId, u.username, u.name, u.role, u.designation, u.branchId, u.status, u.joiningDate, u.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, b.name AS branchName FROM users u LEFT JOIN institutions i ON i.id = u.institutionId LEFT JOIN branches b ON (b.code = u.branchId OR b.id = u.branchId) AND b.institutionId = u.institutionId WHERE (LOWER(COALESCE(u.staffId, '')) = LOWER(?) OR u.id = ?) AND LOWER(u.username) != 'root' AND LOWER(u.role) NOT IN ('root', 'super_admin') LIMIT 1");
        $uStmt->execute([$id, $id]);
        $staff = $uStmt->fetch();
        if ($staff) {
            if (empty($staff['avatar'])) $staff['avatar'] = $defaultLogo;
            if (empty($staff['institutionLogo'])) $staff['institutionLogo'] = $defaultLogo;
            $staffOut = [
                'id' => $staff['id'],
                'institutionId' => $staff['institutionId'],
                'memberType' => 'Staff',
                'memberCode' => $staff['staffId'] ?: $staff['username'],
                'staffId' => $staff['staffId'] ?: $staff['username'],
                'name' => $staff['name'],
                'roleOrBelt' => ($staff['designation'] ?: strtoupper($staff['role'])),
                'branchId' => $staff['branchId'] ?: 'HQ',
                'branchName' => $staff['branchName'] ?: ($staff['branchId'] ?: 'HQ'),
                'institutionName' => $staff['institutionName'] ?: 'OxyFit',
                'institutionLogo' => $staff['institutionLogo'],
                'joinDate' => $staff['joiningDate'] ?: '',
                'status' => $staff['status'] ?: 'active',
                'avatar' => $staff['avatar']
            ];
            jsonResponse(['verified' => true, 'success' => true, 'member' => $staffOut]);
        }
        jsonError('Verification record not found.', 404);
    }

    // 5. Public Candidate Details Lookup (for Belt Exam Portal)
    if (strpos($path, '/public/candidate-details') === 0 && $method === 'GET') {
        $gate = getBeltExamGateStatus($db);
        if (!$gate['enabled']) {
            jsonError($gate['reason'] ?: 'Belt Examination Portal is disabled.', 403);
        }
        $rawQuery = trim($_GET['studentId'] ?? ($_GET['query'] ?? ($_GET['id'] ?? '')));
        $query = strtolower($rawQuery);
        if ($query === '' || !$db) {
            jsonError('Please enter a valid Student ID.', 400);
        }
        $stmt = $db->prepare("SELECT id, institutionId, studentId, name, belt, branchId, joinDate, matHours, avatar, accountStatus FROM students WHERE LOWER(studentId) = ? OR LOWER(name) LIKE ? OR phone = ? LIMIT 1");
        $stmt->execute([$query, "%{$query}%", $rawQuery]);
        $student = $stmt->fetch();
        if ($student) {
            jsonResponse([
                'success' => true,
                'found' => true,
                'candidate' => $student,
                'student' => $student
            ]);
        }
        jsonError('Student candidate record not found.', 404);
    }

    // 6. Public Admission Submission
    if (($path === '/public/admissions' || $path === '/admissions') && $method === 'POST') {
        if (!checkRateLimit('public_adm:' . getClientIp(), 20, 300)) {
            jsonError('Too many submissions. Please wait a few minutes.', 429);
        }
        $body = getJsonBody();
        if (!verifyCaptcha($body['captchaToken'] ?? '', $body['captchaAnswer'] ?? '')) {
            jsonError('Security CAPTCHA verification failed.');
        }
        if (!$db) {
            jsonError('Database unavailable.', 503);
        }

        $firstName = trim($body['firstName'] ?? '');
        $lastName = trim($body['lastName'] ?? '');
        $fullName = trim($body['name'] ?? implode(' ', array_filter([$firstName, trim($body['middleName'] ?? ''), $lastName])));
        $parentName = trim($body['parentName'] ?? $fullName);
        $phone = trim((string)($body['phone'] ?? ''));
        if (!preg_match('/^\d{10}$/', $phone)) {
            jsonError('Primary mobile number must be exactly 10 digits (digits only).', 400);
        }
        $emailCheck = validateEmailValue($body['email'] ?? '', false);
        if (!$emailCheck['valid']) {
            jsonError($emailCheck['error']);
        }
        $email = $emailCheck['email'];
        $govIdType = trim((string)($body['govIdType'] ?? 'Aadhaar Card'));
        $govCheck = validateGovIdNumber($govIdType, $body['govIdNumber'] ?? '');
        if (!$govCheck['valid']) {
            jsonError($govCheck['error']);
        }
        $govIdNumber = $govCheck['normalized'];

        $institutionId = 'inst_default';
        $branchId = trim($body['branchId'] ?? 'HQ') ?: 'HQ';
        $formId = null;

        if (!empty($body['formSlug'])) {
            $fStmt = $db->prepare("SELECT * FROM application_forms WHERE slug = ?");
            $fStmt->execute([trim($body['formSlug'])]);
            $form = $fStmt->fetch();
            if (!$form || ($form['status'] ?? '') !== 'active') {
                jsonError('Application form link is inactive or invalid.', 403);
            }
            if (!empty($form['expiresAt']) && strtotime($form['expiresAt']) < time()) {
                jsonError('This application link has expired.', 403);
            }
            if ((int)$form['maxSubmissions'] > 0 && (int)$form['submissionCount'] >= (int)$form['maxSubmissions']) {
                jsonError('Maximum submissions reached for this form link.', 403);
            }
            $formId = $form['id'];
            $institutionId = $form['institutionId'] ?? $institutionId;
            if (!empty($form['branchId'])) $branchId = $form['branchId'];
        }

        // Validate photo & documents
        $avatarCheck = validateUploadedFileData($body['avatar'] ?? '', 5242880, ['image/jpeg', 'image/png', 'image/webp']);
        if (!$avatarCheck['valid']) {
            jsonError('Photo error: ' . $avatarCheck['error']);
        }
        $docs = [];
        foreach (($body['documents'] ?? []) as $idx => $doc) {
            if ($idx >= 5) break;
            $docCheck = validateUploadedFileData($doc['data'] ?? '', 5242880);
            if (!$docCheck['valid']) {
                jsonError('Document error: ' . $docCheck['error']);
            }
            $docs[] = [
                'id' => $doc['id'] ?? generateUuid('doc'),
                'name' => substr(preg_replace('/[^A-Za-z0-9._ -]/', '', $doc['name'] ?? ("Document_" . ($idx + 1))), 0, 120),
                'size' => (int)($doc['size'] ?? ($docCheck['size'] ?? 0)),
                'type' => $doc['type'] ?? ($docCheck['mime'] ?? 'application/octet-stream'),
                'data' => $docCheck['data']
            ];
        }

        $appId = generateAdmissionId($branchId, $institutionId);
        $now = date('c');

        $stmt = $db->prepare("INSERT INTO pending_admissions (id, institutionId, formId, applicationId, name, firstName, middleName, lastName, email, phone, branchId, gender, dob, bloodGroup, belt, membershipPlan, medicalNotes, parentName, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
        $stmt->execute([
            $appId,
            $institutionId,
            $formId,
            $appId,
            $fullName,
            $firstName,
            trim($body['middleName'] ?? ''),
            $lastName,
            $email,
            $phone,
            $branchId,
            $body['gender'] ?? 'Male',
            $body['dob'] ?? '',
            $body['bloodGroup'] ?? '',
            'White Belt',
            $body['membershipPlan'] ?? 'Monthly',
            $body['medicalNotes'] ?? '',
            $parentName,
            '',
            '',
            'Parent / Guardian',
            $body['address'] ?? '',
            $body['city'] ?? 'Jaipur',
            $body['state'] ?? 'Rajasthan',
            $body['pincode'] ?? '',
            $body['govIdType'] ?? 'Aadhaar Card',
            $govIdNumber,
            $avatarCheck['data'],
            json_encode($docs),
            $now,
            $now
        ]);

        if ($formId) {
            $db->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ?")->execute([$formId]);
        }

        logActivity('Online Admission Submitted', "Application #{$appId} submitted for {$fullName}.", 'enrollment', 'Public Portal', '', $institutionId, $branchId);
        logAudit('applications', 'admission_submitted', 'pending_admission', $appId, "Public admission #{$appId} submitted for {$fullName}.", ['branchId' => $branchId], null, $institutionId, $branchId);

        // Fire Admission Submitted notification + workflow automation
        try {
            triggerWorkflowEvent($db, 'admission_submitted', [
                'institutionId' => $institutionId,
                'branchId' => $branchId,
                'entityId' => $appId,
                'recipientName' => $parentName,
                'recipientPhone' => $phone,
                'recipientEmail' => $email,
                'variables' => [
                    'studentName' => $fullName,
                    'parentName' => $parentName,
                    'applicationNumber' => $appId
                ]
            ]);
        } catch (Throwable $we) {
            error_log('[Workflow Admission Hook] ' . $we->getMessage());
        }

        jsonResponse(['success' => true, 'applicationId' => $appId, 'message' => 'Online Admission Application submitted successfully!']);
    }

    // 7. Public Belt Exam Submission
    if (($path === '/public/belt-exam' || $path === '/belt-exam') && $method === 'POST') {
        if (!checkRateLimit('public_exam:' . getClientIp(), 20, 300)) {
            jsonError('Too many submissions. Please wait a few minutes.', 429);
        }
        $gate = getBeltExamGateStatus($db);
        if (!$gate['enabled']) {
            jsonError($gate['reason'] ?: 'Belt Examination Portal is disabled.', 403);
        }
        $body = getJsonBody();
        if (!verifyCaptcha($body['captchaToken'] ?? '', $body['captchaAnswer'] ?? '')) {
            jsonError('Security CAPTCHA verification failed.');
        }
        if (!$db) {
            jsonError('Database unavailable.', 503);
        }

        $studentId = trim($body['studentId'] ?? '');
        $stmt = $db->prepare("SELECT * FROM students WHERE LOWER(studentId) = LOWER(?) OR id = ?");
        $stmt->execute([$studentId, $studentId]);
        $student = $stmt->fetch();
        if (!$student) {
            jsonError('Student record not found for Student ID provided.', 404);
        }
        if (($student['accountStatus'] ?? 'active') === 'inactive') {
            jsonError('This student account is inactive and cannot apply for belt examination.', 403);
        }

        $targetBelt = trim($body['targetBelt'] ?? 'Yellow Belt');
        $dupStmt = $db->prepare("SELECT id FROM belt_exams WHERE studentId = ? AND targetBelt = ? AND status = 'pending'");
        $dupStmt->execute([$student['studentId'], $targetBelt]);
        if ($dupStmt->fetch()) {
            jsonError("A pending application already exists for {$student['name']} targeting {$targetBelt}.");
        }

        $examAppId = generateBeltExamId($student['branchId'] ?? 'HQ', $student['institutionId'] ?? 'inst_default');
        $now = date('c');

        $db->prepare("INSERT INTO belt_exams (id, institutionId, formId, examAppId, studentId, candidateName, dojoBranch, joinDate, matHours, currentBelt, targetBelt, instructorRec, notes, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)")
           ->execute([
               $examAppId,
               $student['institutionId'] ?? 'inst_default',
               $body['formId'] ?? null,
               $examAppId,
               $student['studentId'],
               $student['name'],
               $student['branchId'] ?? 'HQ',
               $student['joinDate'] ?? '',
               (int)($student['matHours'] ?? 0),
               $student['belt'] ?? 'White Belt',
               $targetBelt,
               $body['instructorRec'] ?? 'Recommended',
               $body['notes'] ?? '',
               $now,
               $now
           ]);

        logActivity('Belt Exam Application', "Belt exam application submitted for {$student['name']} ({$targetBelt}).", 'system', 'Public Portal', '', $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? 'HQ');
        logAudit('exams', 'belt_exam_submitted', 'belt_exam', $examAppId, "Belt exam #{$examAppId} submitted for {$student['studentId']}.", ['targetBelt' => $targetBelt], null, $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? 'HQ');

        try {
            triggerWorkflowEvent($db, 'exam_submitted', [
                'institutionId' => $student['institutionId'] ?? 'inst_default',
                'branchId' => $student['branchId'] ?? 'HQ',
                'entityId' => $examAppId,
                'recipientName' => $student['name'],
                'recipientPhone' => $student['phone'] ?? '',
                'recipientEmail' => $student['email'] ?? '',
                'variables' => [
                    'studentName' => $student['name'],
                    'parentName' => $student['parentName'] ?: $student['name'],
                    'applicationNumber' => $examAppId,
                    'examDetails' => "{$student['belt']} -> {$targetBelt}"
                ]
            ]);
        } catch (Throwable $we) {}

        jsonResponse([
            'success' => true,
            'examAppId' => $examAppId,
            'candidateName' => $student['name'],
            'currentBelt' => $student['belt'] ?? 'White Belt',
            'targetBelt' => $targetBelt,
            'message' => 'Belt Examination Application submitted successfully!'
        ]);
    }

    // 8. Public Custom Application Form Submission
    if ($path === '/public/applications/submit' && $method === 'POST') {
        if (!checkRateLimit('public_custom:' . getClientIp(), 20, 300)) {
            jsonError('Too many submissions.', 429);
        }
        $body = getJsonBody();
        if (!verifyCaptcha($body['captchaToken'] ?? '', $body['captchaAnswer'] ?? '')) {
            jsonError('Security CAPTCHA verification failed.');
        }
        if (!$db) jsonError('Database unavailable.', 503);

        $slug = trim($body['slug'] ?? '');
        $fStmt = $db->prepare("SELECT * FROM application_forms WHERE slug = ?");
        $fStmt->execute([$slug]);
        $form = $fStmt->fetch();
        if (!$form || ($form['status'] ?? '') !== 'active') {
            jsonError('Application form is unavailable.', 404);
        }
        if (!empty($form['expiresAt']) && strtotime($form['expiresAt']) < time()) {
            jsonError('This application link has expired.', 403);
        }
        if ((int)$form['maxSubmissions'] > 0 && (int)$form['submissionCount'] >= (int)$form['maxSubmissions']) {
            jsonError('Maximum submissions reached for this form.', 403);
        }
        if (($form['accessMode'] ?? 'public') === 'token') {
            $tok = trim($body['accessToken'] ?? '');
            if (!$tok || !hash_equals((string)$form['accessToken'], $tok)) {
                jsonError('Invalid form access token.', 403);
            }
        }

        $applicantName = trim($body['applicantName'] ?? '');
        if ($applicantName === '') {
            jsonError('Applicant name is required.');
        }

        $appId = 'KAIAPP' . date('Y') . strtoupper(bin2hex(random_bytes(3)));
        $now = date('c');
        $db->prepare("INSERT INTO custom_applications (id, applicationId, formId, institutionId, branchId, applicantName, email, phone, dataJson, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)")
           ->execute([
               $appId,
               $appId,
               $form['id'],
               $form['institutionId'],
               $form['branchId'],
               $applicantName,
               trim($body['email'] ?? ''),
               trim($body['phone'] ?? ''),
               json_encode($body['fields'] ?? []),
               $now
           ]);

        $db->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ?")->execute([$form['id']]);
        logAudit('applications', 'custom_app_submitted', 'custom_application', $appId, "Custom application #{$appId} submitted.", ['formSlug' => $slug], null, $form['institutionId'], $form['branchId']);

        jsonResponse(['success' => true, 'applicationId' => $appId, 'message' => 'Application submitted successfully!']);
    }

    return false;
}

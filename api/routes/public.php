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

    // 2b. Public Branding Payload (safe subset for login/public pages — never includes secrets)
    if ($path === '/public/branding' && $method === 'GET') {
        jsonResponse([
            'success' => true,
            'branding' => getPublicBrandingPayload($db ?: null)
        ]);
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
        $branding = getPublicBrandingPayload($db ?: null);

        jsonResponse([
            'success' => true,
            'version' => APP_VERSION,
            'systemName' => $branding['appSubtitle'] ?: ($cfg['system_name'] ?? 'OxyFit'),
            'logoUrl' => $branding['logoUrl'],
            'branding' => $branding,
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
        if (!checkRateLimit('public_verify:' . getClientIp(), 60, 300)) {
            jsonError('Too many verification requests. Please try again later.', 429);
        }
        $id = trim((string)($_GET['id'] ?? ($_GET['studentId'] ?? '')));
        if ($id === '' || strlen($id) > 64 || !$db) {
            jsonError('Verification record not found.', 404);
        }
        $defaultLogo = 'assets/oxyfit-logo.png';
        $stmt = $db->prepare("SELECT s.id, s.institutionId, s.studentId, s.name, s.belt, s.branchId, s.accountStatus, s.joinDate, s.matHours, s.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, b.name AS branchName FROM students s LEFT JOIN institutions i ON i.id = s.institutionId LEFT JOIN branches b ON (b.code = s.branchId OR b.id = s.branchId) AND b.institutionId = s.institutionId WHERE LOWER(s.studentId) = LOWER(?) AND s.accountStatus != 'retired' LIMIT 1");
        $stmt->execute([$id]);
        $student = $stmt->fetch();
        if ($student) {
            $avatar = $student['avatar'] ?: '';
            if ($avatar !== '' && !isSafeExternalHttpUrl($avatar) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $avatar)) {
                $avatar = '';
            }
            $instLogo = $student['institutionLogo'] ?: '';
            if ($instLogo !== '' && !isSafeExternalHttpUrl($instLogo) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $instLogo)) {
                $instLogo = '';
            }
            $member = [
                'id' => $student['id'],
                'institutionId' => $student['institutionId'],
                'memberType' => 'Student',
                'memberCode' => $student['studentId'],
                'studentId' => $student['studentId'],
                'name' => $student['name'],
                'roleOrBelt' => $student['belt'] ?: 'White Belt',
                'belt' => $student['belt'] ?: 'White Belt',
                'branchId' => $student['branchId'] ?: 'HQ',
                'branchName' => $student['branchName'] ?: ($student['branchId'] ?: 'HQ'),
                'institutionName' => $student['institutionName'] ?: 'OxyFit',
                'institutionLogo' => $instLogo ?: $defaultLogo,
                'joinDate' => $student['joinDate'] ?: '',
                'matHours' => (int)($student['matHours'] ?? 0),
                'accountStatus' => $student['accountStatus'] ?: 'active',
                'status' => $student['accountStatus'] ?: 'active',
                'avatar' => $avatar ?: $defaultLogo
            ];
            jsonResponse(['verified' => true, 'success' => true, 'member' => $member]);
        }

        // Also support Staff / Employee verification by Staff ID (excluding Root/Super Admin accounts)
        $uStmt = $db->prepare("SELECT u.id, u.institutionId, u.staffId, u.username, u.name, u.role, u.designation, u.branchId, u.status, u.joiningDate, u.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, b.name AS branchName FROM users u LEFT JOIN institutions i ON i.id = u.institutionId LEFT JOIN branches b ON (b.code = u.branchId OR b.id = u.branchId) AND b.institutionId = u.institutionId WHERE LOWER(COALESCE(u.staffId, '')) = LOWER(?) AND u.staffId IS NOT NULL AND u.staffId != '' AND LOWER(u.username) != 'root' AND LOWER(u.role) NOT IN ('root', 'super_admin') AND LOWER(COALESCE(u.status, 'active')) = 'active' LIMIT 1");
        $uStmt->execute([$id]);
        $staff = $uStmt->fetch();
        if ($staff) {
            $avatar = $staff['avatar'] ?: '';
            if ($avatar !== '' && !isSafeExternalHttpUrl($avatar) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $avatar)) {
                $avatar = '';
            }
            $instLogo = $staff['institutionLogo'] ?: '';
            if ($instLogo !== '' && !isSafeExternalHttpUrl($instLogo) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $instLogo)) {
                $instLogo = '';
            }
            $staffOut = [
                'id' => $staff['id'],
                'institutionId' => $staff['institutionId'],
                'memberType' => 'Staff',
                'memberCode' => $staff['staffId'] ?: $staff['username'],
                'staffId' => $staff['staffId'] ?: $staff['username'],
                'name' => $staff['name'],
                'roleOrBelt' => ($staff['designation'] ?: strtoupper((string)$staff['role'])),
                'branchId' => $staff['branchId'] ?: 'HQ',
                'branchName' => $staff['branchName'] ?: ($staff['branchId'] ?: 'HQ'),
                'institutionName' => $staff['institutionName'] ?: 'OxyFit',
                'institutionLogo' => $instLogo ?: $defaultLogo,
                'joinDate' => $staff['joiningDate'] ?: '',
                'status' => $staff['status'] ?: 'active',
                'avatar' => $avatar ?: $defaultLogo
            ];
            jsonResponse(['verified' => true, 'success' => true, 'member' => $staffOut]);
        }
        jsonError('Verification record not found.', 404);
    }

    // 5. Public Candidate Details Lookup (for Belt Exam Portal)
    if (strpos($path, '/public/candidate-details') === 0 && $method === 'GET') {
        if (!checkRateLimit('public_cand:' . getClientIp(), 60, 300)) {
            jsonError('Too many lookup requests. Please try again later.', 429);
        }
        $gate = getBeltExamGateStatus($db);
        if (!$gate['enabled']) {
            jsonError($gate['reason'] ?: 'Belt Examination Portal is disabled.', 403);
        }
        $rawQuery = trim((string)($_GET['studentId'] ?? ($_GET['query'] ?? ($_GET['id'] ?? ''))));
        if ($rawQuery === '' || strlen($rawQuery) > 64 || !$db) {
            jsonError('Please enter a valid Student ID.', 400);
        }
        // Exact Student ID match only — never expose directory search by name/phone.
        $stmt = $db->prepare("SELECT studentId, name, belt, branchId, joinDate, matHours, avatar, accountStatus FROM students WHERE LOWER(studentId) = LOWER(?) AND accountStatus = 'active' LIMIT 1");
        $stmt->execute([$rawQuery]);
        $student = $stmt->fetch();
        if ($student) {
            $avatar = $student['avatar'] ?: '';
            if ($avatar !== '' && !isSafeExternalHttpUrl($avatar) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $avatar)) {
                $avatar = '';
            }
            $candidate = [
                'studentId' => $student['studentId'],
                'name' => $student['name'],
                'belt' => $student['belt'] ?: 'White Belt',
                'branchId' => $student['branchId'] ?: 'HQ',
                'joinDate' => $student['joinDate'] ?: '',
                'matHours' => (int)($student['matHours'] ?? 0),
                'avatar' => $avatar,
                'accountStatus' => $student['accountStatus'] ?: 'active'
            ];
            jsonResponse([
                'success' => true,
                'found' => true,
                'candidate' => $candidate,
                'student' => $candidate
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

        $firstName = oxyfitSafeText($body['firstName'] ?? '', 80);
        $middleName = oxyfitSafeText($body['middleName'] ?? '', 80);
        $lastName = oxyfitSafeText($body['lastName'] ?? '', 80);
        $fullName = oxyfitSafeText($body['name'] ?? implode(' ', array_filter([$firstName, $middleName, $lastName])), 150);
        if ($fullName === '') {
            jsonError('Full name is required.', 400);
        }
        $parentName = oxyfitSafeText($body['parentName'] ?? $fullName, 150) ?: $fullName;
        $phone = preg_replace('/\D/', '', (string)($body['phone'] ?? ''));
        if (!preg_match('/^\d{10}$/', $phone)) {
            jsonError('Primary mobile number must be exactly 10 digits (digits only).', 400);
        }
        $emailCheck = validateEmailValue($body['email'] ?? '', false);
        if (!$emailCheck['valid']) {
            jsonError($emailCheck['error']);
        }
        $email = $emailCheck['email'];
        $govIdTypeRaw = oxyfitSafeText($body['govIdType'] ?? 'Aadhaar Card', 40) ?: 'Aadhaar Card';
        // Normalize common aliases ('PAN', 'Aadhaar', 'Passport', ...) to the canonical
        // stored labels before validating, so a valid ID sent with a short alias is not
        // coerced to Aadhaar Card and rejected.
        $govTypeKey = strtolower($govIdTypeRaw);
        if (strpos($govTypeKey, 'aadhaar') !== false || strpos($govTypeKey, 'aadhar') !== false) {
            $govIdType = 'Aadhaar Card';
        } elseif (strpos($govTypeKey, 'pan') !== false) {
            $govIdType = 'PAN Card';
        } elseif (strpos($govTypeKey, 'passport') !== false) {
            $govIdType = 'Passport';
        } elseif (strpos($govTypeKey, 'birth') !== false) {
            $govIdType = 'Birth Certificate';
        } elseif (strpos($govTypeKey, 'school') !== false) {
            $govIdType = 'School ID';
        } else {
            $govIdType = 'Aadhaar Card';
        }
        $govCheck = validateGovIdNumber($govIdType, $body['govIdNumber'] ?? '');
        if (!$govCheck['valid']) {
            jsonError($govCheck['error']);
        }
        $govIdNumber = $govCheck['normalized'];

        $gender = oxyfitSafeText($body['gender'] ?? 'Male', 20);
        if (!in_array($gender, ['Male', 'Female', 'Other'], true)) $gender = 'Male';

        $dob = oxyfitSafeText($body['dob'] ?? '', 10);
        if ($dob !== '') {
            $dobDt = DateTime::createFromFormat('Y-m-d', $dob);
            if (!$dobDt || $dobDt->format('Y-m-d') !== $dob || $dobDt->getTimestamp() > time()) {
                jsonError('Please provide a valid date of birth (YYYY-MM-DD).', 400);
            }
        }

        $bloodGroup = oxyfitSafeText($body['bloodGroup'] ?? '', 10);
        if ($bloodGroup !== '' && !in_array($bloodGroup, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'], true)) {
            $bloodGroup = '';
        }

        $membershipPlan = oxyfitSafeText($body['membershipPlan'] ?? 'Monthly', 40) ?: 'Monthly';

        $institutionId = 'inst_default';
        $branchId = oxyfitSafeText($body['branchId'] ?? 'HQ', 40) ?: 'HQ';
        $formId = null;

        if (!empty($body['formSlug'])) {
            $slug = oxyfitSafeText($body['formSlug'], 120);
            $fStmt = $db->prepare("SELECT * FROM application_forms WHERE slug = ?");
            $fStmt->execute([$slug]);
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
            if (($form['accessMode'] ?? 'public') === 'token') {
                $tok = trim((string)($body['accessToken'] ?? ''));
                if ($tok === '' || !hash_equals((string)$form['accessToken'], $tok)) {
                    jsonError('A valid access token is required to submit this application form.', 403);
                }
            }
            $formId = $form['id'];
            $institutionId = $form['institutionId'] ?? $institutionId;
            if (!empty($form['branchId'])) $branchId = $form['branchId'];
        }

        // Ensure the selected branch exists and is active within the institution
        $bChk = $db->prepare("SELECT id FROM branches WHERE (id = ? OR code = ?) AND institutionId = ? AND status = 'active' LIMIT 1");
        $bChk->execute([$branchId, $branchId, $institutionId]);
        if (!$bChk->fetch()) {
            jsonError('Selected branch is invalid or inactive.', 400);
        }

        // Validate photo & documents
        $avatarCheck = validateUploadedFileData($body['avatar'] ?? '', 5242880, ['image/jpeg', 'image/png', 'image/webp']);
        if (!$avatarCheck['valid']) {
            jsonError('Photo error: ' . $avatarCheck['error']);
        }
        $docs = [];
        $rawDocs = is_array($body['documents'] ?? null) ? $body['documents'] : [];
        foreach ($rawDocs as $idx => $doc) {
            if ($idx >= 5) break;
            if (!is_array($doc)) continue;
            $docCheck = validateUploadedFileData($doc['data'] ?? '', 5242880);
            if (!$docCheck['valid']) {
                jsonError('Document error: ' . $docCheck['error']);
            }
            $docs[] = [
                'id' => oxyfitSafeText($doc['id'] ?? generateUuid('doc'), 64),
                'name' => mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '', (string)($doc['name'] ?? ("Document_" . ($idx + 1)))), 0, 120),
                'size' => (int)($doc['size'] ?? ($docCheck['size'] ?? 0)),
                'type' => $docCheck['mime'] ?? 'application/octet-stream',
                'data' => $docCheck['data']
            ];
        }

        $medicalNotes = oxyfitSafeText($body['medicalNotes'] ?? '', 1000);
        $address = oxyfitSafeText($body['address'] ?? '', 300);
        $city = oxyfitSafeText($body['city'] ?? 'Jaipur', 80) ?: 'Jaipur';
        $state = oxyfitSafeText($body['state'] ?? 'Rajasthan', 80) ?: 'Rajasthan';
        $pincode = oxyfitSafeText($body['pincode'] ?? '', 12);
        if ($pincode !== '' && !preg_match('/^[A-Za-z0-9 \-]{3,12}$/', $pincode)) {
            jsonError('Please provide a valid pincode.', 400);
        }

        $appId = generateAdmissionId($branchId, $institutionId);
        $now = date('c');

        try {
        dbRunInTransaction(function (PDO $tx) use ($formId, $appId, $institutionId, $fullName, $firstName, $middleName, $lastName, $email, $phone, $branchId, $gender, $dob, $bloodGroup, $membershipPlan, $medicalNotes, $parentName, $address, $city, $state, $pincode, $govIdType, $govIdNumber, $avatarCheck, $docs, $now) {
            if ($formId) {
                // Atomic quota enforcement: only increment while under the max limit.
                $inc = $tx->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ? AND (COALESCE(maxSubmissions, 0) = 0 OR submissionCount < maxSubmissions)");
                $inc->execute([$formId]);
                if ($inc->rowCount() < 1) {
                    throw new DomainException('MAX_SUBMISSIONS');
                }
            }
            $stmt = $tx->prepare("INSERT INTO pending_admissions (id, institutionId, formId, applicationId, name, firstName, middleName, lastName, email, phone, branchId, gender, dob, bloodGroup, belt, membershipPlan, medicalNotes, parentName, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
            $stmt->execute([
                $appId,
                $institutionId,
                $formId,
                $appId,
                $fullName,
                $firstName,
                $middleName,
                $lastName,
                $email,
                $phone,
                $branchId,
                $gender,
                $dob,
                $bloodGroup,
                'White Belt',
                $membershipPlan,
                $medicalNotes,
                $parentName,
                '',
                '',
                'Parent / Guardian',
                $address,
                $city,
                $state,
                $pincode,
                $govIdType,
                $govIdNumber,
                $avatarCheck['data'],
                json_encode($docs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $now,
                $now
            ]);
        });
        } catch (DomainException $de) {
            if ($de->getMessage() === 'MAX_SUBMISSIONS') {
                jsonError('Maximum submissions reached for this form link.', 403);
            }
            throw $de;
        } catch (Throwable $txe) {
            error_log('[Public Admission] ' . $txe->getMessage());
            jsonError('Unable to submit application right now. Please try again.', 500);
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

        $studentId = oxyfitSafeText($body['studentId'] ?? '', 64);
        if ($studentId === '') {
            jsonError('Student ID is required.', 400);
        }
        $stmt = $db->prepare("SELECT * FROM students WHERE LOWER(studentId) = LOWER(?) AND accountStatus = 'active' LIMIT 1");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student) {
            jsonError('Student record not found for Student ID provided.', 404);
        }
        if (in_array(($student['accountStatus'] ?? 'active'), ['inactive', 'retired'], true)) {
            jsonError('This student account is inactive and cannot apply for belt examination.', 403);
        }

        $allowedBelts = ['White Belt', 'Yellow Belt', 'Orange Belt', 'Green Belt', 'Blue Belt', 'Purple Belt', 'Brown Belt 3rd Kyu', 'Brown Belt 2nd Kyu', 'Brown Belt 1st Kyu', 'Black Belt 1st Dan', 'Black Belt 2nd Dan'];
        $targetBelt = oxyfitSafeText($body['targetBelt'] ?? 'Yellow Belt', 60) ?: 'Yellow Belt';
        if (!in_array($targetBelt, $allowedBelts, true)) {
            jsonError('Please select a valid target belt.', 400);
        }
        $allowedInstructorRec = ['Recommended by Chief Instructor', 'Pre-qualified via Mat Attendance', 'Self Application for Open Examination', 'Recommended'];
        $instructorRec = oxyfitSafeText($body['instructorRec'] ?? 'Recommended', 80) ?: 'Recommended';
        if (!in_array($instructorRec, $allowedInstructorRec, true)) {
            $instructorRec = 'Recommended';
        }
        $notes = oxyfitSafeText($body['notes'] ?? '', 1000);

        $formId = null;
        if (!empty($body['formId'])) {
            $candFormId = oxyfitSafeText($body['formId'], 64);
            $chkForm = $db->prepare("SELECT id FROM application_forms WHERE id = ? AND institutionId = ? AND status = 'active' LIMIT 1");
            $chkForm->execute([$candFormId, $student['institutionId'] ?? 'inst_default']);
            $validForm = $chkForm->fetch();
            if ($validForm) $formId = $validForm['id'];
        }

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
               $formId,
               $examAppId,
               $student['studentId'],
               $student['name'],
               $student['branchId'] ?? 'HQ',
               $student['joinDate'] ?? '',
               (int)($student['matHours'] ?? 0),
               $student['belt'] ?? 'White Belt',
               $targetBelt,
               $instructorRec,
               $notes,
               $now,
               $now
           ]);

        logActivity('Belt Exam Application', "Belt exam application submitted for {$student['name']} ({$targetBelt}).", 'system', 'Public Portal', '', $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? 'HQ');
        logAudit('exams', 'belt_exam_submitted', 'belt_exam', $examAppId, "Belt exam #{$examAppId} submitted for {$student['studentId']}.", ['targetBelt' => $targetBelt], null, $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? 'HQ');

        try {
            $parentName = trim((string)($student['parentName'] ?? ''));
            triggerWorkflowEvent($db, 'exam_submitted', [
                'institutionId' => $student['institutionId'] ?? 'inst_default',
                'branchId' => $student['branchId'] ?? 'HQ',
                'entityId' => $examAppId,
                'recipientName' => $parentName !== '' ? $parentName : $student['name'],
                'recipientPhone' => $student['phone'] ?? '',
                'recipientEmail' => $student['email'] ?? '',
                'variables' => [
                    'studentName' => $student['name'],
                    'parentName' => $parentName !== '' ? $parentName : $student['name'],
                    'applicationNumber' => $examAppId,
                    'examDetails' => ($student['belt'] ?? 'White Belt') . ' -> ' . $targetBelt
                ]
            ]);
        } catch (Throwable $we) {
            error_log('[Workflow Exam Hook] ' . $we->getMessage());
        }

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

        $slug = oxyfitSafeText($body['slug'] ?? '', 120);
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
            $tok = trim((string)($body['accessToken'] ?? ''));
            if ($tok === '' || !hash_equals((string)$form['accessToken'], $tok)) {
                jsonError('Invalid form access token.', 403);
            }
        }

        $applicantName = oxyfitSafeText($body['applicantName'] ?? '', 150);
        if ($applicantName === '') {
            jsonError('Applicant name is required.', 400);
        }
        $emailVal = '';
        if (trim((string)($body['email'] ?? '')) !== '') {
            $emCheck = validateEmailValue($body['email'], false);
            if (!$emCheck['valid']) {
                jsonError($emCheck['error'], 400);
            }
            $emailVal = $emCheck['email'];
        }
        $phoneVal = oxyfitSafeText($body['phone'] ?? '', 30);
        if ($phoneVal !== '' && !preg_match('/^\+?[0-9][0-9\s\-().]{4,29}$/', $phoneVal)) {
            jsonError('Please provide a valid phone number.', 400);
        }

        // Sanitize submitted custom field map: scalar values only, bounded depth/length.
        $fieldsIn = is_array($body['fields'] ?? null) ? $body['fields'] : [];
        $fieldsOut = [];
        $count = 0;
        foreach ($fieldsIn as $fk => $fv) {
            if ($count >= 100) break;
            $key = substr(preg_replace('/[^A-Za-z0-9_.\- ]/', '', (string)$fk), 0, 100);
            if ($key === '') continue;
            if (is_array($fv)) {
                $vals = [];
                foreach (array_slice($fv, 0, 50) as $sub) {
                    if (is_scalar($sub)) $vals[] = oxyfitSafeText((string)$sub, 1000);
                }
                $fieldsOut[$key] = $vals;
            } elseif (is_scalar($fv)) {
                $fieldsOut[$key] = oxyfitSafeText((string)$fv, 2000);
            } else {
                $fieldsOut[$key] = '';
            }
            $count++;
        }
        $fieldsJson = json_encode($fieldsOut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen((string)$fieldsJson) > 65536) {
            jsonError('Submitted application data is too large.', 413);
        }

        $appId = 'OXYFITAPP' . date('Y') . strtoupper(bin2hex(random_bytes(4)));
        $now = date('c');
        try {
            dbRunInTransaction(function (PDO $tx) use ($appId, $form, $applicantName, $emailVal, $phoneVal, $fieldsJson, $now) {
                $inc = $tx->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ? AND (COALESCE(maxSubmissions, 0) = 0 OR submissionCount < maxSubmissions)");
                $inc->execute([$form['id']]);
                if ($inc->rowCount() < 1) {
                    throw new DomainException('MAX_SUBMISSIONS');
                }
                $tx->prepare("INSERT INTO custom_applications (id, applicationId, formId, institutionId, branchId, applicantName, email, phone, dataJson, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)")
                   ->execute([
                       $appId,
                       $appId,
                       $form['id'],
                       $form['institutionId'],
                       $form['branchId'],
                       $applicantName,
                       $emailVal,
                       $phoneVal,
                       $fieldsJson,
                       $now
                   ]);
            });
        } catch (DomainException $de) {
            if ($de->getMessage() === 'MAX_SUBMISSIONS') {
                jsonError('Maximum submissions reached for this form.', 403);
            }
            throw $de;
        } catch (Throwable $txe) {
            error_log('[Public Custom Application] ' . $txe->getMessage());
            jsonError('Unable to submit application right now. Please try again.', 500);
        }

        logAudit('applications', 'custom_app_submitted', 'custom_application', $appId, "Custom application #{$appId} submitted.", ['formSlug' => $slug], null, $form['institutionId'], $form['branchId']);

        jsonResponse(['success' => true, 'applicationId' => $appId, 'message' => 'Application submitted successfully!']);
    }

    return false;
}

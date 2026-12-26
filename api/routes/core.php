<?php
// Core Authenticated Routes: Auth, Context Switching, /db Sync, Institutions, Branches, Staff, RBAC

require_once __DIR__ . '/../../includes/services/smtp.php';

function handleCoreRoutes($path, $method) {
    $db = getDB();

    // 1. Login
    if ($path === '/login' && $method === 'POST') {
        $body = getJsonBody();
        $username = $body['username'] ?? '';
        $password = $body['password'] ?? '';
        $mfaCode = (string)($body['mfaCode'] ?? ($body['totp'] ?? ''));
        if (empty($username) || empty($password)) {
            jsonError('Username and password are required.');
        }
        $res = authenticateUser($username, $password, $mfaCode);
        if (!$res['success']) {
            $code = !empty($res['mfaRequired']) ? 401 : (!empty($res['locked']) ? 429 : 401);
            // Preserve MFA challenge fields for the client.
            if (!empty($res['mfaRequired'])) {
                jsonResponse([
                    'success' => false,
                    'error' => $res['error'] ?? 'Multi-factor authentication required.',
                    'mfaRequired' => true,
                    'mfaToken' => $res['mfaToken'] ?? null,
                ], $code);
            }
            jsonError($res['error'] ?? 'Authentication failed.', $code);
        }
        logActivity('User Logged In', "User {$res['user']['name']} ({$res['user']['username']}) logged in successfully.", 'system', $res['user']['username'], '', $res['user']['institutionId'], $res['user']['branchId'], $res['user']['id']);
        $res['buildId'] = SERVER_BUILD_ID;
        jsonResponse($res);
    }

    // 1b. Complete MFA challenge after password verification
    if ($path === '/login/mfa' && $method === 'POST') {
        $body = getJsonBody();
        $mfaToken = (string)($body['mfaToken'] ?? '');
        $mfaCode = (string)($body['mfaCode'] ?? ($body['totp'] ?? ''));
        if ($mfaToken === '' || $mfaCode === '') {
            jsonError('MFA token and authentication code are required.');
        }
        $res = completeMfaLogin($mfaToken, $mfaCode);
        if (!$res['success']) {
            jsonError($res['error'] ?? 'MFA verification failed.', 401);
        }
        logActivity('User Logged In', "User {$res['user']['name']} ({$res['user']['username']}) completed MFA login.", 'system', $res['user']['username'], '', $res['user']['institutionId'], $res['user']['branchId'], $res['user']['id']);
        $res['buildId'] = SERVER_BUILD_ID;
        jsonResponse($res);
    }

    // 2. Logout
    if ($path === '/logout' && $method === 'POST') {
        $body = getJsonBody();
        $clientReason = strtolower(trim((string)($body['reason'] ?? 'logout')));
        $logoutReason = in_array($clientReason, ['inactivity', 'forced_signout', 'logout'], true) ? $clientReason : 'logout';
        $user = getCurrentUser();
        $token = getRequestBearerToken();
        if ($token) {
            removeTokenInDb($token);
        }
        if ($user) {
            $label = $logoutReason === 'inactivity' ? 'logged out after inactivity timeout' : ($logoutReason === 'forced_signout' ? 'was signed out' : 'logged out');
            logAudit('auth', 'logout', 'user', $user['id'], "User {$user['username']} {$label}.", ['reason' => $logoutReason], $user);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
        }
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            // Explicit user logout is intentional: clear any stale expiry notice.
            @setcookie('oxyfit_auth_notice', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            @setcookie('oxyfit_session', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        }
        jsonResponse(['success' => true, 'reason' => $logoutReason, 'message' => 'Session terminated successfully.']);
    }

    // 3. Verify Session
    if ($path === '/verify-session') {
        $user = getCurrentUser();
        if ($user) {
            jsonResponse([
                'valid' => true,
                'user' => $user,
                'serverBuildId' => SERVER_BUILD_ID,
                'buildId' => SERVER_BUILD_ID
            ]);
        }
        $reason = oxyfitPublicAuthReason();
        $messages = [
            'inactivity' => 'Your session expired due to inactivity. Please sign in again.',
            'expired' => 'Your session expired. Please sign in again.',
            'forced_signout' => 'You have been signed out. Please sign in again.',
            'invalid' => 'Your session is no longer valid. Please sign in again.',
        ];
        jsonResponse([
            'valid' => false,
            'reason' => $reason,
            'code' => $reason === 'inactivity' ? 'session_inactivity' : ($reason === 'expired' ? 'session_expired' : 'session_invalid'),
            'error' => $messages[$reason] ?? 'No active user session.'
        ], 401);
    }

    // 4. Change Password (Authenticated User Self-Service)
    if ($path === '/auth/change-password' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $currentPass = (string)($body['currentPassword'] ?? '');
        $newPass = (string)($body['newPassword'] ?? '');

        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$user['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            jsonError('Account not found.', 404);
        }
        if (!oxyfitVerifyStoredPassword($currentPass, (string)$row['password'])) {
            jsonError('Current password is incorrect.', 403);
        }

        $set = oxyfitSetUserPassword($db, $row, $newPass, ['forRoot' => isRootUser($user), 'mustChangePassword' => false]);
        if (empty($set['success'])) {
            jsonError($set['error'] ?? 'Password does not meet security requirements.');
        }
        // Revoke every other session for this account; keep the current session alive.
        $currentToken = $user['sessionToken'] ?? getRequestBearerToken();
        revokeUserSessions($db, (string)$user['id'], $currentToken ? (string)$currentToken : null);
        if (isRootUser($user)) {
            oxyfitMarkRootStepUp();
        }
        logAudit('auth', 'password_changed', 'user', $user['id'], "User {$user['username']} updated their password.", [], $user);
        jsonResponse(['success' => true, 'message' => 'Password updated successfully.']);
    }

    // 4b. ROOT step-up re-authentication for sensitive controls
    if ($path === '/auth/step-up' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        requireRootStepUp($body);
        jsonResponse(['success' => true, 'message' => 'Additional authentication confirmed.', 'validForSeconds' => (int)getPasswordPolicy()['stepUpSeconds']]);
    }

    // 5. Switch Active Institution / Branch Context
    if ($path === '/auth/switch-branch' && $method === 'POST') {
        $user = requireAuth();
        if (isSuperAdminRole($user['role'])) {
            jsonError('403 Forbidden. This account does not use branch switching.', 403);
        }
        $body = getJsonBody();
        $targetBranch = trim((string)($body['branchId'] ?? ''));
        $targetInst = trim((string)($body['institutionId'] ?? $user['institutionId']));

        $homeInst = (string)($user['homeInstitutionId'] ?? ($user['institutionId'] ?? ''));
        $liveInst = (string)($user['institutionId'] ?? '');
        if ($targetInst !== $homeInst || ($liveInst !== '' && $targetInst !== $liveInst)) {
            jsonError('403 Forbidden. Cross-institution switch denied.', 403);
        }
        if ($targetBranch === '') {
            $targetBranch = $user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $targetInst);
        }
        if ($targetBranch !== 'all') {
            assertBranchAccess($user, $targetBranch, $targetInst);
            // Store the canonical branch code so all id/code variants map to one context.
            $targetBranch = oxyfitCanonicalBranchCode($db, $targetInst, $targetBranch);
        }
        // 'all' is allowed for every role: queries are clamped to permitted branches.

        $token = $user['sessionToken'] ?? getRequestBearerToken();
        if ($token) {
            $db->prepare("UPDATE sessions SET institutionId = ?, activeBranchId = ? WHERE token = ?")
               ->execute([$targetInst, $targetBranch, $token]);
        }
        logAudit('auth', 'branch_switched', 'branch', $targetBranch, "User {$user['username']} switched context to {$targetInst} / {$targetBranch}.", [], $user, $targetInst, $targetBranch);
        jsonResponse([
            'success' => true,
            'institutionId' => $targetInst,
            'activeBranchId' => $targetBranch,
            'message' => "Switched context to {$targetBranch}."
        ]);
    }

    // 6. Scoped Database Snapshot & Sync (`/db`)
    if ($path === '/db') {
        $user = requireAuth();
        if (!$db) jsonError('Database unavailable.', 503);

        if ($method === 'GET') {
            $requestedBranch = trim($_GET['branch'] ?? ($user['activeBranchId'] ?? 'all'));
            $isSuper = isSuperAdminRole($user['role']);
            $isMemberPortal = isMemberPortalRole($user['role'] ?? '');
            $isTenantFull = $isSuper || isTenantAdmin($user['role'] ?? '');
            $memberRoleKey = normalizeRoleKey($user['role'] ?? 'viewer');

            // Module-level payload gates. Every collection is filtered by the same
            // granular RBAC/server checks used by the dedicated API routes.
            $canViewStudents = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'students', 'view') || hasPermission($user, 'members', 'view'));
            $canViewAttendance = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'attendance', 'view'));
            $canViewApplications = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'applications', 'view'));
            $canViewExams = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'exams', 'view') || hasPermission($user, 'belt_exams', 'view') || hasPermission($user, 'applications', 'view'));
            $canViewSchedules = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'schedules', 'view'));
            $canViewUsersFull = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'users', 'view'));
            $canViewAuditActivity = !$isMemberPortal && ($isTenantFull || in_array($memberRoleKey, ['global_manager', 'branch_manager'], true) || hasPermission($user, 'audit_logs', 'view'));
            $canViewComms = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'communications', 'view'));
            $canViewWorkflows = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'workflows', 'view'));
            $canViewRbac = !$isMemberPortal && ($isTenantFull || hasPermission($user, 'rbac', 'view') || hasPermission($user, 'rbac', 'manage') || hasPermission($user, 'rbac', 'configure'));

            $canViewFullSettings = $isSuper
                || isTenantAdmin($user['role'] ?? '')
                || hasPermission($user, 'settings', 'view')
                || hasPermission($user, 'settings', 'configure');

            // Institutions list (bank/UPI/tax configuration is only exposed to settings managers)
            if ($isSuper) {
                $institutions = $db->query("SELECT * FROM institutions ORDER BY name ASC")->fetchAll();
            } else {
                $iStmt = $db->prepare("SELECT * FROM institutions WHERE id = ?");
                $iStmt->execute([$user['institutionId']]);
                $institutions = $iStmt->fetchAll();
            }
            if (function_exists('oxyfitNormalizeLegacyBrandingValues')) {
                $institutions = array_map(static fn($row) => is_array($row) ? oxyfitNormalizeLegacyBrandingValues($row) : $row, $institutions);
            }
            if (!$canViewFullSettings) {
                $safeInstKeys = ['id', 'name', 'code', 'logoUrl', 'faviconUrl', 'appIcon', 'primaryColor', 'appTitle', 'appSubtitle', 'receiptHeader', 'receiptFooter', 'whatsappSignature', 'businessCategory', 'terminologyJson', 'enabledModulesJson', 'currency', 'timezone', 'locale', 'loginBackgroundUrl', 'beltExamEnabled', 'letterhead', 'status'];
                $institutions = array_map(function ($instRow) use ($safeInstKeys) {
                    return array_intersect_key($instRow, array_flip($safeInstKeys));
                }, $institutions);
            }

            // Branches list scoped by user permissions (Top is always Default)
            $bParams = [];
            $bWhere = buildScopeWhere($user, '', $bParams, 'all', 'id', 'institutionId');
            $bStmt = $db->prepare("SELECT * FROM branches WHERE {$bWhere} ORDER BY isDefault DESC, COALESCE(sortOrder, 999) ASC, CASE WHEN UPPER(code) = 'HQ' THEN 0 ELSE 1 END ASC, name ASC");
            $bStmt->execute($bParams);
            $branches = $bStmt->fetchAll();
            if (!$canViewFullSettings) {
                $safeBranchKeys = ['id', 'institutionId', 'name', 'code', 'city', 'state', 'address', 'phone', 'email', 'logoUrl', 'accentColor', 'isDefault', 'sortOrder', 'managerUserId', 'status', 'createdAt', 'updatedAt'];
                $branches = array_map(function ($brRow) use ($safeBranchKeys) {
                    return array_intersect_key($brRow, array_flip($safeBranchKeys));
                }, $branches);
            }

            // Users list (STRICTLY WITHOUT PASSWORD HASHES, ADMIN STUCK AT TOP, ROOT HIDDEN FROM NON-ROOT USERS)
            $uParams = [];
            if ($isSuper) {
                $uWhere = ($requestedBranch !== '' && $requestedBranch !== 'all') ? "branchId = ?" : "1=1";
                if ($requestedBranch !== '' && $requestedBranch !== 'all') $uParams[] = $requestedBranch;
            } else {
                $uWhere = buildScopeWhere($user, '', $uParams, $requestedBranch, 'branchId', 'institutionId') . nonRootUsersWhere($user);
            }
            $uOrderSql = $isSuper
                ? "CASE WHEN LOWER(username) = 'root' THEN 0 WHEN LOWER(username) = 'admin' THEN 1 WHEN LOWER(role) IN ('admin','tenant_admin') THEN 2 ELSE 3 END ASC, createdAt DESC"
                : "CASE WHEN LOWER(username) = 'admin' THEN 0 WHEN LOWER(role) IN ('admin','tenant_admin') THEN 1 ELSE 2 END ASC, createdAt DESC";
            $users = [];
            if ($canViewUsersFull) {
                $uStmt = $db->prepare("SELECT id, institutionId, username, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, avatar, status, retiredAt, retiredBy, linkedStudentId, approvalStatus, approvedBy, approvedAt, rejectedBy, rejectedAt, rejectionReason, createdAt, updatedAt, lastLoginAt, permissions, userPermissionsJson, isSystemReserved, mustChangePassword, monthlySalary, staffId FROM users WHERE {$uWhere} ORDER BY {$uOrderSql}");
                $uStmt->execute($uParams);
                $users = array_map(function ($u) {
                    $u['permissions'] = is_string($u['permissions'] ?? null) ? (json_decode($u['permissions'], true) ?: []) : [];
                    $u['userPermissions'] = is_string($u['userPermissionsJson'] ?? null) ? (json_decode($u['userPermissionsJson'], true) ?: []) : [];
                    unset($u['userPermissionsJson']);
                    $u['branchIds'] = is_string($u['branchIdsJson'] ?? null) ? (json_decode($u['branchIdsJson'], true) ?: [$u['branchId']]) : [$u['branchId']];
                    $normRole = normalizeRoleKey($u['role'] ?? '');
                    $u['role'] = isValidRoleKey($normRole) ? $normRole : 'viewer';
                    $u['roleLabel'] = roleDisplayLabel($u['role']);
                    $u['approvalStatus'] = strtolower(trim((string)($u['approvalStatus'] ?? 'approved'))) ?: 'approved';
                    $u['isMember'] = $u['role'] === 'member';
                    $u['isPendingApproval'] = $u['role'] === 'member' && $u['approvalStatus'] === 'pending';
                    return $u;
                }, $uStmt->fetchAll());
            } elseif (!$isMemberPortal) {
                // Minimal staff directory for operational roles (attendance, branch counts,
                // assignments, ID cards) without emails, phones, salaries or permission payloads.
                $uStmt = $db->prepare("SELECT id, institutionId, username, name, role, branchId, branchIdsJson, designation, joiningDate, avatar, status, createdAt FROM users WHERE {$uWhere} ORDER BY {$uOrderSql}");
                $uStmt->execute($uParams);
                $users = array_map(function ($u) {
                    unset($u['branchIdsJson']);
                    $normRole = normalizeRoleKey($u['role'] ?? '');
                    $u['role'] = isValidRoleKey($normRole) ? $normRole : 'viewer';
                    $u['roleLabel'] = roleDisplayLabel($u['role']);
                    $u['isMember'] = $u['role'] === 'member';
                    $u['permissions'] = [];
                    $u['userPermissions'] = [];
                    return $u;
                }, $uStmt->fetchAll());
            }

            // Students list (Root sees global directory across institutions; Tenant users strictly scoped)
            $feePaidByStudent = [];
            $students = [];
            if ($canViewStudents) {
                $sParams = [];
                if ($isSuper) {
                    $sWhere = ($requestedBranch !== '' && $requestedBranch !== 'all') ? "branchId = ?" : "1=1";
                    if ($requestedBranch !== '' && $requestedBranch !== 'all') $sParams[] = $requestedBranch;
                } else {
                    $sWhere = buildScopeWhere($user, '', $sParams, $requestedBranch);
                }
                $sStmt = $db->prepare("SELECT * FROM students WHERE {$sWhere} ORDER BY createdAt DESC");
                $sStmt->execute($sParams);
                // Aggregate paid fees per student so each student carries an
                // admission-date driven finance status (upcoming / paid / due / advance).
                try {
                    $fpParams = [];
                    $fpWhere = buildScopeWhere($user, '', $fpParams, $requestedBranch);
                    // Only verified (status = paid) receipts count as received income.
                    $fpStmt = $db->prepare("SELECT studentId, COALESCE(finalPaid, amount) AS paid FROM financials WHERE {$fpWhere} AND LOWER(COALESCE(status, '')) = 'paid'");
                    $fpStmt->execute($fpParams);
                    foreach ($fpStmt->fetchAll() as $fpRow) {
                        $sidKey = (string)($fpRow['studentId'] ?? '');
                        if ($sidKey === '') continue;
                        $feePaidByStudent[$sidKey] = ($feePaidByStudent[$sidKey] ?? 0.0) + (float)($fpRow['paid'] ?? 0);
                    }
                } catch (Throwable $e) {}

                $students = array_map(function ($s) use ($feePaidByStudent) {
                    $s['contactPhone'] = $s['phone'];
                    $s['contactEmail'] = $s['email'];
                    $s['emergencyContactPerson'] = $s['emergName'];
                    $s['emergencyContactPhone'] = $s['emergPhone'];
                    $feeInfo = oxyfitComputeStudentFeeStatus($s, $feePaidByStudent[(string)($s['studentId'] ?? '')] ?? 0.0, date('Y-m-d'));
                    $s['feeStatusKey'] = $feeInfo['key'];
                    $s['feeStatusLabel'] = $feeInfo['label'];
                    $s['feeDueAmount'] = $feeInfo['dueAmount'];
                    $s['feeAdvanceAmount'] = $feeInfo['advanceAmount'];
                    $s['feeExpectedAmount'] = $feeInfo['expected'];
                    $s['feePaidAmount'] = $feeInfo['paid'];
                    $s['isUpcomingAdmission'] = $feeInfo['isUpcoming'];
                    return $s;
                }, $sStmt->fetchAll());
            }

            // Attendance
            $attendance = [];
            $staffAttendance = [];
            if ($canViewAttendance) {
                $aParams = [];
                $aWhere = buildScopeWhere($user, '', $aParams, $requestedBranch);
                $aStmt = $db->prepare("SELECT * FROM attendance WHERE {$aWhere} ORDER BY date DESC, createdAt DESC LIMIT 2000");
                $aStmt->execute($aParams);
                $attendance = array_map(function ($a) {
                    $a['timestamp'] = $a['time'] ?? '';
                    return $a;
                }, $aStmt->fetchAll());

                // Staff Attendance
                $saParams = [];
                $saWhere = buildScopeWhere($user, '', $saParams, $requestedBranch);
                $saStmt = $db->prepare("SELECT * FROM staff_attendance WHERE {$saWhere} ORDER BY date DESC LIMIT 1000");
                $saStmt->execute($saParams);
                $staffAttendance = $saStmt->fetchAll();
            }

            // Financials & Expenses & Salaries & Ledger (hidden if no permission)
            $financials = [];
            $expenses = [];
            $staffSalaries = [];
            $financialLedger = [];
            $vendors = [];

            if (hasPermission($user, 'financials', 'view')) {
                $fParams = [];
                $fWhere = buildScopeWhere($user, '', $fParams, $requestedBranch);
                $fStmt = $db->prepare("SELECT * FROM financials WHERE {$fWhere} ORDER BY createdAt DESC LIMIT 2000");
                $fStmt->execute($fParams);
                $financials = $fStmt->fetchAll();

                $salParams = [];
                $salWhere = buildScopeWhere($user, '', $salParams, $requestedBranch);
                $salStmt = $db->prepare("SELECT * FROM staff_salaries WHERE {$salWhere} ORDER BY createdAt DESC LIMIT 1000");
                $salStmt->execute($salParams);
                $staffSalaries = $salStmt->fetchAll();
            }

            if (hasPermission($user, 'expenses', 'view')) {
                $eParams = [];
                $eWhere = buildScopeWhere($user, '', $eParams, $requestedBranch);
                $eStmt = $db->prepare("SELECT * FROM expenses WHERE {$eWhere} ORDER BY date DESC LIMIT 1000");
                $eStmt->execute($eParams);
                $expenses = $eStmt->fetchAll();

                $vParams = [];
                $vWhere = buildScopeWhere($user, '', $vParams, $requestedBranch);
                $vStmt = $db->prepare("SELECT * FROM vendors WHERE {$vWhere} ORDER BY name ASC");
                $vStmt->execute($vParams);
                $vendors = $vStmt->fetchAll();
            }

            if (hasPermission($user, 'ledger', 'view')) {
                $lParams = [];
                $lWhere = buildScopeWhere($user, '', $lParams, $requestedBranch);
                $lStmt = $db->prepare("SELECT * FROM financial_ledger WHERE {$lWhere} ORDER BY txnDate DESC, createdAt DESC LIMIT 2000");
                $lStmt->execute($lParams);
                $financialLedger = $lStmt->fetchAll();
            }

            // Admissions & Belt Exams & Custom Forms
            $pendingAdmissions = [];
            if ($canViewApplications) {
                $paParams = [];
                $paWhere = buildScopeWhere($user, '', $paParams, $requestedBranch);
                $paStmt = $db->prepare("SELECT * FROM pending_admissions WHERE {$paWhere} ORDER BY createdAt DESC LIMIT 500");
                $paStmt->execute($paParams);
                $pendingAdmissions = array_map(function ($a) {
                    $a['documents'] = json_decode($a['documentsJson'] ?? '[]', true) ?: [];
                    $a['submittedAt'] = $a['submittedAt'] ?: ($a['createdAt'] ?? '');
                    return $a;
                }, $paStmt->fetchAll());
            }

            $beltExams = [];
            if ($canViewExams) {
                $beParams = [];
                $beWhere = buildScopeWhere($user, '', $beParams, $requestedBranch, 'dojoBranch');
                $beStmt = $db->prepare("SELECT * FROM belt_exams WHERE {$beWhere} ORDER BY createdAt DESC LIMIT 500");
                $beStmt->execute($beParams);
                $beltExams = $beStmt->fetchAll();
            }

            $applicationForms = [];
            $customApplications = [];
            if ($canViewApplications || $canViewExams) {
                $afParams = [];
                $afWhere = buildScopeWhere($user, '', $afParams, $requestedBranch);
                $afStmt = $db->prepare("SELECT * FROM application_forms WHERE {$afWhere} ORDER BY createdAt DESC");
                $afStmt->execute($afParams);
                $applicationForms = $afStmt->fetchAll();

                $caParams = [];
                $caWhere = buildScopeWhere($user, '', $caParams, $requestedBranch);
                $caStmt = $db->prepare("SELECT * FROM custom_applications WHERE {$caWhere} ORDER BY createdAt DESC LIMIT 500");
                $caStmt->execute($caParams);
                $customApplications = $caStmt->fetchAll();
            }

            // Activity logs & Email logs & WhatsApp logs & Audit logs (Root logs isolated from tenants)
            $activityLogs = [];
            if ($canViewAuditActivity) {
                $alParams = [];
                $alWhere = buildScopeWhere($user, '', $alParams, $requestedBranch) . visibleActivityWhere($user);
                $alStmt = $db->prepare("SELECT * FROM activity_logs WHERE {$alWhere} ORDER BY id DESC LIMIT 200");
                $alStmt->execute($alParams);
                $activityLogs = array_map(function ($l) {
                    $l['isRead'] = (bool)$l['isRead'];
                    return $l;
                }, $alStmt->fetchAll());
            }

            $emailLogs = [];
            $waLogs = [];
            if ($canViewComms) {
                $elParams = [];
                $elWhere = buildScopeWhere($user, '', $elParams, $requestedBranch);
                $elStmt = $db->prepare("SELECT id, institutionId, branchId, category, targetEmail, targetName, targetEmail AS recipientEmail, targetName AS recipientName, subject, subtitle, status, error, timestamp, retryCount FROM email_logs WHERE {$elWhere} ORDER BY timestamp DESC LIMIT 200");
                $elStmt->execute($elParams);
                $emailLogs = $elStmt->fetchAll();

                $wlParams = [];
                $wlWhere = buildScopeWhere($user, '', $wlParams, $requestedBranch);
                $wlStmt = $db->prepare("SELECT * FROM whatsapp_logs WHERE {$wlWhere} ORDER BY createdAt DESC LIMIT 200");
                $wlStmt->execute($wlParams);
                $waLogs = $wlStmt->fetchAll();
            }

            // Config (skip ephemeral captcha_ keys; secrets are NEVER returned to any client)
            $canViewFullConfig = $isSuper
                || isTenantAdmin($user['role'] ?? '')
                || hasPermission($user, 'settings', 'view')
                || hasPermission($user, 'settings', 'configure');
            $configRows = $db->query("SELECT `key`, `value` FROM config WHERE `key` NOT LIKE 'captcha_%'")->fetchAll();
            $decodedConfig = [];
            foreach ($configRows as $r) {
                $decoded = json_decode($r['value'], true);
                $decodedConfig[$r['key']] = $decoded !== null ? $decoded : $r['value'];
            }
            $redactConfigForClient = function ($value, $key = '') use (&$redactConfigForClient) {
                if (is_array($value)) {
                    $out = [];
                    foreach ($value as $k => $v) {
                        if (is_string($k) && strpos($k, 'local_dev_') === 0) continue;
                        $out[$k] = $redactConfigForClient($v, (string)$k);
                    }
                    return $out;
                }
                $nonSecretKeys = ['password_policy_json'];
                if ($key !== '' && !in_array($key, $nonSecretKeys, true)
                    && preg_match('/secret|passw|token|api[_-]?key|private[_-]?key|hmac|credential/i', $key)) {
                    return is_scalar($value) ? maskSecretValue((string)$value) : maskSecretValue('');
                }
                return $value;
            };
            if ($canViewFullConfig) {
                $config = $redactConfigForClient($decodedConfig);
            } else {
                // Non-privileged users only receive the public UI/branding payload they render.
                $config = getSiteBrandingConfig($db, (string)($user['institutionId'] ?: 'inst_default'), false);
                $publicExtraKeys = ['beltExamEnabled', 'beltExamExpiry', 'beltExamLimit', 'belt_exam_active', 'newAdmissionEnabled', 'new_admission_active', 'regFee', 'uniformFee', 'monthlyFee', 'quarterlyFee', 'halfYearlyFee', 'yearlyFee', 'enabledModules'];
                foreach ($publicExtraKeys as $publicKey) {
                    if (array_key_exists($publicKey, $decodedConfig)) {
                        $config[$publicKey] = $decodedConfig[$publicKey];
                    }
                }
            }
            $config['siteUrl'] = function_exists('oxyfit_site_url') ? oxyfit_site_url() : '';

            // Apply active institution branding overrides cleanly
            $activeInstObj = null;
            foreach ($institutions as $instItem) {
                if ($instItem['id'] === $user['institutionId']) {
                    $activeInstObj = $instItem;
                    break;
                }
            }
            if ($activeInstObj) {
                $activeInstObj = oxyfitNormalizeLegacyBrandingValues($activeInstObj);
                if (!empty($activeInstObj['appTitle'])) $config['appTitle'] = $activeInstObj['appTitle'];
                if (!empty($activeInstObj['appSubtitle'])) $config['appSubtitle'] = $activeInstObj['appSubtitle'];
                if (!empty($activeInstObj['logoUrl'])) $config['logoUrl'] = $activeInstObj['logoUrl'];
                if (!empty($activeInstObj['receiptHeader'])) $config['receiptHeader'] = $activeInstObj['receiptHeader'];
                if (!empty($activeInstObj['receiptFooter'])) $config['receiptFooter'] = $activeInstObj['receiptFooter'];
                if (isset($activeInstObj['beltExamEnabled']) && $activeInstObj['beltExamEnabled'] !== null && !$isSuper) {
                    $config['beltExamEnabled'] = ((int)$activeInstObj['beltExamEnabled'] === 1) ? 'true' : 'false';
                }
            }
            $config['businessCategory'] = normalizeBusinessCategoryId(($activeInstObj['businessCategory'] ?? '') ?: ($decodedConfig['businessCategory'] ?? ''));
            $config['terminology'] = resolveInstitutionTerminology($activeInstObj ?: [], is_array($decodedConfig) ? $decodedConfig : []);
            $config['currency'] = oxyfitSafeText(($activeInstObj['currency'] ?? '') ?: ($decodedConfig['currency'] ?? 'INR'), 10) ?: 'INR';
            $config['locale'] = oxyfitSafeText(($activeInstObj['locale'] ?? '') ?: ($decodedConfig['locale'] ?? 'en-IN'), 20) ?: 'en-IN';
            require_once __DIR__ . '/../../includes/services/tax.php';
            $config['tax'] = oxyfitLoadTaxSettings($db, (string)($user['institutionId'] ?? 'inst_default'));
            foreach (oxyfitInstitutionFees((string)($user['institutionId'] ?? 'inst_default')) as $feeKey => $feeVal) {
                $config[$feeKey] = $feeVal;
            }

            $rbacGlobal = $canViewRbac ? getGlobalRbacMatrix($db) : new stdClass();
            $rbacEffective = $canViewRbac ? getGranularRbacMatrix($db, $user['institutionId']) : new stdClass();

            $messageTemplates = [];
            if ($canViewComms) {
                $mtStmt = $db->prepare("SELECT * FROM message_templates WHERE institutionId = ? ORDER BY name ASC");
                $mtStmt->execute([$user['institutionId']]);
                $messageTemplates = $mtStmt->fetchAll();
                if (empty($messageTemplates) && $user['institutionId'] !== 'inst_default') {
                    $messageTemplates = $db->query("SELECT * FROM message_templates WHERE institutionId = 'inst_default' ORDER BY name ASC")->fetchAll();
                }
            }

            $notifications = [];
            if ($canViewComms) {
                $ntParams = [];
                $ntWhere = buildScopeWhere($user, '', $ntParams, $requestedBranch);
                $ntStmt = $db->prepare("SELECT * FROM notifications WHERE {$ntWhere} ORDER BY createdAt DESC LIMIT 200");
                $ntStmt->execute($ntParams);
                $notifications = $ntStmt->fetchAll();
            }

            $automationWorkflows = [];
            $workflowLogs = [];
            if ($canViewWorkflows) {
                $wfStmt = $db->prepare("SELECT * FROM automation_workflows WHERE institutionId = ? ORDER BY createdAt DESC");
                $wfStmt->execute([$user['institutionId']]);
                $automationWorkflows = $wfStmt->fetchAll();

                $wfelStmt = $db->prepare("SELECT * FROM workflow_execution_logs WHERE institutionId = ? ORDER BY executedAt DESC LIMIT 200");
                $wfelStmt->execute([$user['institutionId']]);
                $workflowLogs = $wfelStmt->fetchAll();
            }

            $versionHistory = $isTenantFull
                ? $db->query("SELECT * FROM version_history ORDER BY releasedAt DESC LIMIT 30")->fetchAll()
                : [];

            // Support tickets scoped by role
            $supportTickets = [];
            try {
                if ($isSuper) {
                    $supportTickets = $db->query("SELECT * FROM support_tickets ORDER BY createdAt DESC LIMIT 200")->fetchAll();
                } elseif (isMemberPortalRole($user['role'] ?? '')) {
                    $tStmt = $db->prepare("SELECT * FROM support_tickets WHERE institutionId = ? AND (userId = ? OR (studentId IS NOT NULL AND studentId = ?)) ORDER BY createdAt DESC LIMIT 100");
                    $tStmt->execute([$user['institutionId'] ?? 'inst_default', $user['id'], $user['linkedStudentId'] ?? '']);
                    $supportTickets = $tStmt->fetchAll();
                } elseif (supportTicketIsTenantWideManager($user) || isTenantAdmin($user['role'] ?? '')) {
                    // Global Manager & Admin oversee every branch within their own tenant
                    $tParams = [(string)($user['institutionId'] ?? 'inst_default')];
                    $tWhere = "institutionId = ?";
                    if ($requestedBranch !== '' && $requestedBranch !== 'all') {
                        $tWhere .= " AND branchId = ?";
                        $tParams[] = $requestedBranch;
                    }
                    $tStmt = $db->prepare("SELECT * FROM support_tickets WHERE {$tWhere} ORDER BY createdAt DESC LIMIT 200");
                    $tStmt->execute($tParams);
                    $supportTickets = $tStmt->fetchAll();
                } elseif (hasPermission($user, 'support', 'view')) {
                    $tParams = [];
                    $tWhere = buildScopeWhere($user, '', $tParams, $requestedBranch);
                    $tStmt = $db->prepare("SELECT * FROM support_tickets WHERE {$tWhere} ORDER BY createdAt DESC LIMIT 200");
                    $tStmt->execute($tParams);
                    $supportTickets = $tStmt->fetchAll();
                }
            } catch (Throwable $e) {}

            // Global Administration Overview Stats (Platform-wide for Root; branch-scoped for tenant users)
            $allBranches = $isSuper
                ? $db->query("SELECT * FROM branches ORDER BY institutionId ASC, name ASC")->fetchAll()
                : $branches;
            $todayDate = date('Y-m-d');
            $canViewFinancials = hasPermission($user, 'financials', 'view') || hasPermission($user, 'financials', 'manage');
            $canViewExpenses = hasPermission($user, 'expenses', 'view') || hasPermission($user, 'expenses', 'manage');
            if ($isSuper) {
                $totalInstCount = (int)$db->query("SELECT COUNT(*) FROM institutions")->fetchColumn();
                $totalBranchCount = (int)$db->query("SELECT COUNT(*) FROM branches")->fetchColumn();
                $ovStudents = $canViewStudents ? $db->query("SELECT studentId, accountStatus, monthlyFee, joinDate FROM students")->fetchAll() : [];
                $ovUsers = array_values(array_filter(
                    $db->query("SELECT status, role FROM users WHERE LOWER(username) != 'root'")->fetchAll(),
                    function ($uRow) { return !isMemberPortalRole($uRow['role'] ?? ''); }
                ));
                $ovFin = $canViewFinancials ? $db->query("SELECT studentId, date AS txnDate, paymentMethod, transactionRef, category, COALESCE(finalPaid, amount) AS paid FROM financials WHERE LOWER(COALESCE(status, '')) = 'paid'")->fetchAll() : [];
                $ovExp = $canViewExpenses ? (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM expenses")->fetchColumn() : 0.0;
                $ovSal = $canViewExpenses ? (float)$db->query("SELECT COALESCE(SUM(paidAmount), 0) FROM staff_salaries")->fetchColumn() : 0.0;
                $ovPresent = 0;
                if ($canViewAttendance) {
                    $pStmt = $db->prepare("SELECT COUNT(DISTINCT studentId) FROM attendance WHERE date = ? AND status = 'present'");
                    $pStmt->execute([$todayDate]);
                    $ovPresent = (int)$pStmt->fetchColumn();
                }
            } else {
                $totalInstCount = 1;
                $totalBranchCount = count($branches);

                if ($canViewStudents) {
                    $ovSParams = [];
                    $ovSWhere = buildScopeWhere($user, '', $ovSParams, $requestedBranch);
                    $sOvStmt = $db->prepare("SELECT studentId, accountStatus, monthlyFee, joinDate FROM students WHERE {$ovSWhere}");
                    $sOvStmt->execute($ovSParams);
                    $ovStudents = $sOvStmt->fetchAll();
                } else {
                    $ovStudents = [];
                }

                if ($canViewUsersFull || !$isMemberPortal) {
                    $ovUParams = [];
                    $ovUWhere = buildScopeWhere($user, '', $ovUParams, $requestedBranch) . nonRootUsersWhere($user);
                    $uOvStmt = $db->prepare("SELECT status, role FROM users WHERE {$ovUWhere}");
                    $uOvStmt->execute($ovUParams);
                    $ovUsers = array_values(array_filter(
                        $uOvStmt->fetchAll(),
                        function ($uRow) { return !isMemberPortalRole($uRow['role'] ?? ''); }
                    ));
                } else {
                    $ovUsers = [];
                }

                $ovFin = [];
                if ($canViewFinancials) {
                    $ovFParams = [];
                    $ovFWhere = buildScopeWhere($user, '', $ovFParams, $requestedBranch);
                    $fOvStmt = $db->prepare("SELECT studentId, date AS txnDate, paymentMethod, transactionRef, category, COALESCE(finalPaid, amount) AS paid FROM financials WHERE {$ovFWhere} AND LOWER(COALESCE(status, '')) = 'paid'");
                    $fOvStmt->execute($ovFParams);
                    $ovFin = $fOvStmt->fetchAll();
                }

                $ovExp = 0.0;
                $ovSal = 0.0;
                if ($canViewExpenses) {
                    $ovEParams = [];
                    $ovEWhere = buildScopeWhere($user, '', $ovEParams, $requestedBranch);
                    $eOvStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE {$ovEWhere}");
                    $eOvStmt->execute($ovEParams);
                    $ovExp = (float)$eOvStmt->fetchColumn();

                    $ovSaParams = [];
                    $ovSaWhere = buildScopeWhere($user, '', $ovSaParams, $requestedBranch);
                    $saOvStmt = $db->prepare("SELECT COALESCE(SUM(paidAmount), 0) FROM staff_salaries WHERE {$ovSaWhere}");
                    $saOvStmt->execute($ovSaParams);
                    $ovSal = (float)$saOvStmt->fetchColumn();
                }

                $ovPresent = 0;
                if ($canViewAttendance) {
                    $ovPParams = [];
                    $ovPWhere = buildScopeWhere($user, '', $ovPParams, $requestedBranch);
                    $pStmt = $db->prepare("SELECT COUNT(DISTINCT studentId) FROM attendance WHERE {$ovPWhere} AND date = ? AND status = 'present'");
                    $pStmt->execute(array_merge($ovPParams, [$todayDate]));
                    $ovPresent = (int)$pStmt->fetchColumn();
                }
            }

            $paidByStudent = [];
            $ovRevTotal = 0.0;
            $incomeByDate = [];
            $incomeByMethod = [];
            $txnKeysSeen = [];
            foreach ($ovFin as $fRow) {
                $amt = (float)($fRow['paid'] ?? 0);
                $ovRevTotal += $amt;
                $sid = (string)($fRow['studentId'] ?? '');
                if ($sid !== '') {
                    $paidByStudent[$sid] = ($paidByStudent[$sid] ?? 0.0) + $amt;
                }
                // Income is dated by the actual payment transaction date (never admission/expected date).
                $txnDateKey = trim((string)($fRow['txnDate'] ?? ''));
                if ($txnDateKey !== '' && function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($txnDateKey)) {
                    $txnDateKey = '';
                }
                if ($txnDateKey !== '') {
                    $incomeByDate[$txnDateKey] = round(($incomeByDate[$txnDateKey] ?? 0.0) + $amt, 2);
                    $tKey = strtoupper(trim((string)($fRow['transactionRef'] ?? '')));
                    if ($tKey !== '') $txnKeysSeen[$txnDateKey . '|' . $tKey] = true;
                }
                $methKey = trim((string)($fRow['paymentMethod'] ?? '')) ?: 'Other';
                $incomeByMethod[$methKey] = round(($incomeByMethod[$methKey] ?? 0.0) + $amt, 2);
            }
            ksort($incomeByDate);
            arsort($incomeByMethod);
            $ovRevToday = 0.0;
            $ovRevMonth = 0.0;
            $monthPrefix = date('Y-m', strtotime($todayDate));
            foreach ($incomeByDate as $dKey => $dAmt) {
                if ($dKey === $todayDate) $ovRevToday += $dAmt;
                if (strpos($dKey, $monthPrefix) === 0) $ovRevMonth += $dAmt;
            }
            $ovActiveStudents = 0;
            $ovDues = 0.0;
            $ovUpcomingStudents = 0;
            $ovPaidStudents = 0;
            $ovDueStudents = 0;
            $ovAdvanceStudents = 0;
            $ovAdvanceTotal = 0.0;
            $ovUpcomingAmount = 0.0;
            foreach ($ovStudents as $stRow) {
                if (($stRow['accountStatus'] ?? 'active') !== 'inactive') {
                    $ovActiveStudents++;
                    // Same verified-receipt totals as the per-member fee status, whatever the viewer may see of finance.
                    $sidKey = (string)$stRow['studentId'];
                    $paid = isset($feePaidByStudent) ? ($feePaidByStudent[$sidKey] ?? 0.0) : ($paidByStudent[$sidKey] ?? 0.0);
                    $stStatus = oxyfitComputeStudentFeeStatus($stRow, $paid, $todayDate);
                    if ($stStatus['key'] === 'upcoming') {
                        $ovUpcomingStudents++;
                        $ovUpcomingAmount += $stStatus['expected'];
                    } elseif ($stStatus['key'] === 'due') {
                        $ovDueStudents++;
                        $ovDues += $stStatus['dueAmount'];
                    } elseif ($stStatus['key'] === 'advance') {
                        $ovAdvanceStudents++;
                        $ovAdvanceTotal += $stStatus['advanceAmount'];
                    } else {
                        $ovPaidStudents++;
                    }
                }
            }
            $ovActiveStaff = 0;
            foreach ($ovUsers as $uRow) {
                if (($uRow['status'] ?? 'active') !== 'disabled') $ovActiveStaff++;
            }
            $globalOverview = [
                'scope' => $isSuper ? 'global' : 'tenant',
                'totalInstitutions' => $totalInstCount,
                'totalBranches' => $totalBranchCount,
                'totalStudents' => count($ovStudents),
                'activeStudents' => $ovActiveStudents,
                'totalStaff' => count($ovUsers),
                'activeStaff' => $ovActiveStaff,
                'presentToday' => $ovPresent,
                'attendanceRate' => $ovActiveStudents > 0 ? (int)round(($ovPresent / $ovActiveStudents) * 100) : 0,
                'totalRevenue' => $ovRevTotal,
                'totalExpenses' => $ovExp + $ovSal,
                'outstandingDues' => $ovDues,
                'upcomingStudents' => $ovUpcomingStudents,
                'paidStudents' => $ovPaidStudents,
                'dueStudents' => $ovDueStudents,
                'advanceStudents' => $ovAdvanceStudents,
                'totalAdvance' => round($ovAdvanceTotal, 2),
                'upcomingExpected' => round($ovUpcomingAmount, 2),
                'revenueToday' => round($ovRevToday, 2),
                'revenueThisMonth' => round($ovRevMonth, 2),
                'incomeByDate' => $incomeByDate,
                'incomeByMethod' => $incomeByMethod
            ];
            if (!oxyfitCanViewTotalIncome($user)) {
                foreach (['totalRevenue', 'revenueToday', 'revenueThisMonth', 'incomeByDate', 'incomeByMethod'] as $incomeKey) {
                    unset($globalOverview[$incomeKey]);
                }
                $globalOverview['incomeRestricted'] = true;
            }
            if ($isMemberPortal) {
                // Member accounts bootstrap their own portal through /api/member/overview.
                $globalOverview = null;
            }

            $schedules = [];
            if ($canViewSchedules) {
                try {
                    if ($isSuper) {
                        $schedules = $db->query("SELECT * FROM training_schedules ORDER BY sortOrder ASC, startTime ASC, id ASC")->fetchAll();
                    } else {
                        $scParams = [$user['institutionId'] ?? 'inst_default'];
                        $scSql = "SELECT * FROM training_schedules WHERE institutionId = ?";
                        if ($requestedBranch && $requestedBranch !== 'all') {
                            $scSql .= " AND (branchId = 'all' OR branchId = ?)";
                            $scParams[] = $requestedBranch;
                        }
                        $scSql .= " ORDER BY sortOrder ASC, startTime ASC, id ASC";
                        $scStmt = $db->prepare($scSql);
                        $scStmt->execute($scParams);
                        $schedules = $scStmt->fetchAll();
                    }
                } catch (Throwable $e) {}
            }

            jsonResponse([
                'success' => true,
                'buildId' => SERVER_BUILD_ID,
                'version' => APP_VERSION,
                'idFormats' => getEcosystemIdConfig($db),
                'currentUser' => $user,
                'institutions' => $institutions,
                'branches' => $branches,
                'allBranches' => $allBranches,
                'globalOverview' => $globalOverview,
                'users' => $users,
                'students' => $students,
                'schedules' => $schedules,
                'attendance' => $attendance,
                'staffAttendance' => $staffAttendance,
                'financials' => $financials,
                'expenses' => $expenses,
                'vendors' => $vendors,
                'staffSalaries' => $staffSalaries,
                'financialLedger' => $financialLedger,
                'pendingAdmissions' => $pendingAdmissions,
                'pendingBeltExams' => $beltExams,
                'beltExams' => $beltExams,
                'applicationForms' => $applicationForms,
                'customApplications' => $customApplications,
                'activityLogs' => $activityLogs,
                'emailLogs' => $emailLogs,
                'whatsappLogs' => $waLogs,
                'rbacGlobal' => $rbacGlobal,
                'rbacEffective' => $rbacEffective,
                'messageTemplates' => $messageTemplates,
                'notifications' => $notifications,
                'automationWorkflows' => $automationWorkflows,
                'workflowLogs' => $workflowLogs,
                'versionHistory' => $versionHistory,
                'supportTickets' => $supportTickets,
                'config' => $config
            ]);
        }

        if ($method === 'POST') {
            if (normalizeRoleKey($user['role']) === 'viewer') {
                jsonError('403 Forbidden. Viewer role is read-only.', 403);
            }
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $now = date('c');

            // Non-terminating branch guard: throws so the transaction rolls back cleanly;
            // the 403 is converted back to a JSON error after dbRunInTransaction() exits.
            $guardBranch = function (string $branchId) use ($user, $instId) {
                $err = getBranchAccessError($user, $branchId, $instId);
                if ($err !== null) {
                    throw new RuntimeException($err, 403);
                }
            };

            try {
            dbRunInTransaction(function (PDO $tx) use ($body, $user, $instId, $now, $guardBranch) {
                $driver = $tx->getAttribute(PDO::ATTR_DRIVER_NAME);
                $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';

                // 1. Config update (Admin/Super Admin only) — strict whitelist, no secrets
                if (!empty($body['config']) && is_array($body['config']) && isSuperAdminRole($user['role'])) {
                    $existingMap = oxyfitLoadConfigMap($tx);
                    $san = oxyfitSanitizeConfigUpdates($body['config'], $existingMap, false);
                    $stmt = $tx->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)");
                    foreach ($san['updates'] as $k => $v) {
                        $stmt->execute([$k, (string)$v]);
                    }
                }

                // 2. Sync Students if provided and user has permission.
                // Existing rows are matched strictly within the caller's institution,
                // validated for branch access, and updated in place (never REPLACE).
                if (!empty($body['students']) && is_array($body['students']) && hasPermission($user, 'students', 'create')) {
                    $chkByStudentId = $tx->prepare("SELECT * FROM students WHERE institutionId = ? AND studentId = ? LIMIT 1");
                    $chkById = $tx->prepare("SELECT * FROM students WHERE institutionId = ? AND id = ? LIMIT 1");
                    $insStmt = $tx->prepare("INSERT INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, gender, dob, belt, phone, email, emergName, emergPhone, address, city, state, pincode, avatar, accountStatus, branchId, joinDate, matHours, monthlyFee, status, createdAt, updatedAt, membershipPlan) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    foreach ($body['students'] as $s) {
                        if (!is_array($s)) continue;
                        $brId = trim((string)($s['branchId'] ?? ($user['branchId'] ?? '')));
                        if ($brId === '') $brId = oxyfitResolveDefaultBranchId($tx, $instId);
                        $guardBranch($brId);
                        $reqSid = trim((string)($s['studentId'] ?? ''));
                        $reqId = trim((string)($s['id'] ?? ''));
                        $existing = false;
                        if ($reqSid !== '') {
                            $chkByStudentId->execute([$instId, $reqSid]);
                            $existing = $chkByStudentId->fetch();
                        }
                        if (!$existing && $reqId !== '') {
                            $chkById->execute([$instId, $reqId]);
                            $existing = $chkById->fetch();
                        }
                        $common = [
                            $s['name'] ?? 'Student',
                            $s['firstName'] ?? '',
                            $s['middleName'] ?? '',
                            $s['lastName'] ?? '',
                            $s['gender'] ?? 'Male',
                            $s['dob'] ?? '',
                            $s['belt'] ?? oxyfitDefaultMemberLevel($db, $s['institutionId'] ?? 'inst_default'),
                            $s['contactPhone'] ?? $s['phone'] ?? '',
                            $s['contactEmail'] ?? $s['email'] ?? '',
                            $s['emergName'] ?? $s['emergencyContactPerson'] ?? '',
                            $s['emergPhone'] ?? $s['emergencyContactPhone'] ?? '',
                            $s['address'] ?? '',
                            $s['city'] ?? 'Jaipur',
                            $s['state'] ?? 'Rajasthan',
                            $s['pincode'] ?? '',
                            $s['avatar'] ?? '',
                            $s['accountStatus'] ?? 'active',
                            $s['joinDate'] ?? date('Y-m-d'),
                            (int)($s['matHours'] ?? 0),
                            (float)($s['monthlyFee'] ?? oxyfitDefaultMonthlyFee($instId ?? ($user['institutionId'] ?? null))),
                            $s['status'] ?? 'present',
                            $s['membershipPlan'] ?? 'Monthly'
                        ];
                        if ($existing) {
                            // Verify branch scope for the existing row too (cannot move rows across branches).
                            $existingBranch = (string)($existing['branchId'] ?? '');
                            if ($existingBranch !== '' && $existingBranch !== $brId) {
                                $guardBranch($existingBranch);
                            }
                            $guardBranch($brId);
                            $sidOut = $reqSid !== '' ? $reqSid : $existing['studentId'];
                            $stmt = $tx->prepare("UPDATE students SET studentId = ?, name = ?, firstName = ?, middleName = ?, lastName = ?, gender = ?, dob = ?, belt = ?, phone = ?, email = ?, emergName = ?, emergPhone = ?, address = ?, city = ?, state = ?, pincode = ?, avatar = ?, accountStatus = ?, branchId = ?, joinDate = ?, matHours = ?, monthlyFee = ?, status = ?, updatedAt = ?, membershipPlan = ? WHERE id = ? AND institutionId = ?");
                            $stmt->execute(array_merge([$sidOut], array_slice($common, 0, 17), [$brId], array_slice($common, 17, 4), [$now], array_slice($common, 21, 1), [$existing['id'], $instId]));
                        } else {
                            $sidOut = $reqSid !== '' ? $reqSid : generateStudentId($instId);
                            $insStmt->execute(array_merge([
                                generateUuid('std'),
                                $instId,
                                $sidOut,
                            ], array_slice($common, 0, 17), [
                                $brId,
                            ], array_slice($common, 17, 4), [
                                $now,
                                $now,
                            ], array_slice($common, 21, 1)));
                        }
                    }
                }

                // 3. Sync Attendance if provided and user has permission
                if (!empty($body['attendance']) && is_array($body['attendance']) && hasPermission($user, 'attendance', 'create')) {
                    $attLookup = $tx->prepare("SELECT * FROM attendance WHERE institutionId = ? AND studentId = ? AND date = ? LIMIT 1");
                    $attInsert = $tx->prepare("INSERT INTO attendance (id, institutionId, date, studentId, studentName, branchId, time, status, checkInBy, checkInAt, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $attUpdate = $tx->prepare("UPDATE attendance SET studentName = ?, time = ?, status = ?, branchId = ?, checkInBy = ?, checkInAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?");
                    $stuLookup = $tx->prepare("SELECT id, branchId, name FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
                    $attIdLookup = $tx->prepare("SELECT id FROM attendance WHERE institutionId = ? AND id = ? LIMIT 1");
                    foreach ($body['attendance'] as $a) {
                        if (!is_array($a)) continue;
                        $brId = trim((string)($a['branchId'] ?? ($user['branchId'] ?? '')));
                        if ($brId === '') $brId = oxyfitResolveDefaultBranchId($tx, $instId);
                        $guardBranch($brId);
                        $date = trim((string)($a['date'] ?? date('Y-m-d')));
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) continue;
                        $sid = trim((string)($a['studentId'] ?? ''));
                        if ($sid === '') continue;
                        // Student must belong to this institution (and the requested branch).
                        $stuLookup->execute([$instId, $sid, $sid]);
                        $stu = $stuLookup->fetch();
                        if (!$stu) continue;
                        $stuBranch = (string)($stu['branchId'] ?? '');
                        if ($stuBranch !== '' && $stuBranch !== $brId) continue;
                        // Reuse existing ID for unique (institutionId, studentId, date)
                        $attLookup->execute([$instId, $sid, $date]);
                        $existing = $attLookup->fetch();
                        $timeVal = $a['timestamp'] ?? $a['time'] ?? date('h:i A');
                        // Reports and dashboards match lowercase values; never store client casing as-is.
                        $statusVal = strtolower(trim((string)($a['status'] ?? 'present')));
                        if (!in_array($statusVal, ['present', 'absent', 'late', 'leave', 'excused'], true)) {
                            $statusVal = 'present';
                        }
                        if ($existing) {
                            $existingBranch = (string)($existing['branchId'] ?? '');
                            if ($existingBranch !== '' && $existingBranch !== $brId) {
                                $guardBranch($existingBranch);
                            }
                            $attUpdate->execute([
                                $a['studentName'] ?? $existing['studentName'] ?? $stu['name'] ?? '',
                                $timeVal,
                                $statusVal,
                                $brId,
                                $user['username'],
                                $now,
                                $now,
                                $existing['id'],
                                $instId
                            ]);
                        } else {
                            // Never accept a client-chosen primary key that could point at another row.
                            $newId = generateUuid('att');
                            $clientId = trim((string)($a['id'] ?? ''));
                            if ($clientId !== '') {
                                $attIdLookup->execute([$instId, $clientId]);
                                if (!$attIdLookup->fetchColumn()) $newId = $clientId;
                            }
                            $attInsert->execute([
                                $newId,
                                $instId,
                                $date,
                                $sid,
                                $a['studentName'] ?? $stu['name'] ?? '',
                                $brId,
                                $timeVal,
                                $statusVal,
                                $user['username'],
                                $now,
                                $now,
                                $now
                            ]);
                        }
                    }
                }

                // 4. Payments are never accepted through bulk sync; they must go through
                //    /financials so invoice numbers, amounts and verification stay server-controlled.

                // 5. Sync Belt Exams statuses
                if (!empty($body['beltExams']) && is_array($body['beltExams']) && hasPermission($user, 'exams', 'approve')) {
                    $exLookup = $tx->prepare("SELECT id, institutionId, dojoBranch, status FROM belt_exams WHERE institutionId = ? AND (id = ? OR examAppId = ?) LIMIT 1");
                    $uEx = $tx->prepare("UPDATE belt_exams SET targetBelt = ?, status = ? WHERE id = ? AND institutionId = ?");
                    $allowedExamStatus = ['pending', 'submitted', 'approved', 'rejected', 'cancelled', 'completed'];
                    foreach ($body['beltExams'] as $be) {
                        if (!is_array($be)) continue;
                        $beId = trim((string)($be['id'] ?? ''));
                        $examAppId = trim((string)($be['examAppId'] ?? $beId));
                        if ($beId === '' && $examAppId === '') continue;
                        $exLookup->execute([$instId, $beId, $examAppId]);
                        $row = $exLookup->fetch();
                        if (!$row) continue;
                        $rowBranch = trim((string)($row['dojoBranch'] ?? ($be['branchId'] ?? '')));
                        if ($rowBranch !== '') {
                            $guardBranch($rowBranch);
                        } else {
                            $guardBranch(trim((string)($be['branchId'] ?? '')));
                        }
                        $newStatus = strtolower(trim((string)($be['status'] ?? $row['status'] ?? 'pending')));
                        if (!in_array($newStatus, $allowedExamStatus, true)) $newStatus = (string)($row['status'] ?? 'pending');
                        $newBeltRaw = trim((string)($be['targetBelt'] ?? ($row['targetBelt'] ?? 'Yellow Belt')));
                        $newBelt = oxyfitCanonicalMemberLevel($tx, $instId, $newBeltRaw);
                        if ($newBelt === null) {
                            throw new RuntimeException('Invalid target level on exam sync.', 422);
                        }
                        $uEx->execute([$newBelt, $newStatus, $row['id'], $instId]);
                    }
                }
            });
            } catch (Throwable $syncErr) {
                if ((int)$syncErr->getCode() === 403) {
                    jsonError($syncErr->getMessage(), 403);
                }
                throw $syncErr;
            }

            jsonResponse(['success' => true, 'message' => 'Database synchronized successfully.']);
        }
    }

    // 7. Institutions Management (Multi-Tenant SaaS)
    if ($path === '/institutions') {
        if ($method === 'GET') {
            $user = requireAuth();
            if (isSuperAdminRole($user['role'])) {
                $rows = $db->query("SELECT * FROM institutions ORDER BY name ASC")->fetchAll();
            } else {
                $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ?");
                $stmt->execute([$user['institutionId']]);
                $rows = $stmt->fetchAll();
            }
            jsonResponse(['success' => true, 'institutions' => $rows]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $user = requireRoot();
            $body = getJsonBody();
            $id = trim((string)($body['id'] ?? ''));
            $name = trim((string)($body['name'] ?? ''));
            $code = strtoupper(trim((string)($body['code'] ?? '')));
            if ($name === '' || $code === '') {
                jsonError('Institution name and code are required.');
            }
            if (!preg_match('/^[A-Z0-9_\-]{2,32}$/', $code)) {
                jsonError('Institution code must be 2-32 characters using letters, numbers, hyphen or underscore.');
            }
            $isUpdate = false;
            $existing = [];
            if ($id !== '') {
                $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ?");
                $stmt->execute([$id]);
                $existing = $stmt->fetch() ?: [];
                $isUpdate = !empty($existing);
            }
            if ($method === 'PUT' && !$isUpdate) {
                jsonError('Institution not found.', 404);
            }
            if (!$isUpdate && $id === '') {
                $id = generateUuid('inst');
            }
            $dupStmt = $db->prepare("SELECT id FROM institutions WHERE UPPER(code) = ? AND id != ? LIMIT 1");
            $dupStmt->execute([$code, $id]);
            if ($dupStmt->fetchColumn()) {
                jsonError('An institution with this code already exists.', 409);
            }
            $emailCheck = validateEmailValue($body['email'] ?? ($existing['email'] ?? ''));
            if (!$emailCheck['valid']) {
                jsonError($emailCheck['error']);
            }
            $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'active')))) === 'inactive' ? 'inactive' : 'active';
            $primaryColor = trim((string)($body['primaryColor'] ?? ($existing['primaryColor'] ?? '#d90429')));
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
                $primaryColor = '#d90429';
            }
            $maxBranches = max(1, (int)($body['maxBranches'] ?? ($existing['maxBranches'] ?? 50)));
            $maxStudents = max(1, (int)($body['maxStudents'] ?? ($existing['maxStudents'] ?? 10000)));
            $now = date('c');
            $fields = [
                'name' => $name,
                'code' => $code,
                'email' => $emailCheck['email'],
                'phone' => trim((string)($body['phone'] ?? ($existing['phone'] ?? ''))),
                'address' => trim((string)($body['address'] ?? ($existing['address'] ?? ''))),
                'city' => trim((string)($body['city'] ?? ($existing['city'] ?? ''))),
                'state' => trim((string)($body['state'] ?? ($existing['state'] ?? ''))),
                'logoUrl' => sanitizeConfigUrl((string)($body['logoUrl'] ?? ($existing['logoUrl'] ?? 'assets/oxyfit-logo.png'))),
                'primaryColor' => $primaryColor,
                'plan' => trim((string)($body['plan'] ?? ($existing['plan'] ?? 'enterprise'))) ?: 'enterprise',
                'maxBranches' => $maxBranches,
                'maxStudents' => $maxStudents,
                'status' => $status,
                'updatedAt' => $now,
            ];
            if ($isUpdate) {
                $setSql = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($fields)));
                $params = array_values($fields);
                $params[] = $id;
                $db->prepare("UPDATE institutions SET {$setSql} WHERE id = ?")->execute($params);
            } else {
                $fields['id'] = $id;
                $fields['createdAt'] = $now;
                $cols = array_keys($fields);
                $placeholders = implode(', ', array_fill(0, count($cols), '?'));
                $db->prepare("INSERT INTO institutions (" . implode(', ', $cols) . ") VALUES ({$placeholders})")->execute(array_values($fields));
            }
            logAudit('institutions', 'institution_saved', 'institution', $id, "Saved institution {$name} ({$code}).", $body, $user);
            $all = $db->query("SELECT * FROM institutions ORDER BY name ASC")->fetchAll();
            jsonResponse(['success' => true, 'institutions' => $all, 'message' => "Institution '{$name}' saved."]);
        }
        if ($method === 'DELETE') {
            $user = requireRoot();
            $id = trim($_GET['id'] ?? '');
            if ($id === '' || $id === 'inst_default') {
                jsonError('Cannot delete primary default institution.');
            }
            $existsStmt = $db->prepare("SELECT id, name FROM institutions WHERE id = ?");
            $existsStmt->execute([$id]);
            $instRow = $existsStmt->fetch();
            if (!$instRow) {
                jsonError('Institution not found.', 404);
            }
            $dependencyCounts = [
                'branches' => "SELECT COUNT(*) FROM branches WHERE institutionId = ?",
                'users' => "SELECT COUNT(*) FROM users WHERE institutionId = ?",
                'students' => "SELECT COUNT(*) FROM students WHERE institutionId = ?",
                'financials' => "SELECT COUNT(*) FROM financials WHERE institutionId = ?",
            ];
            foreach ($dependencyCounts as $label => $sql) {
                $cStmt = $db->prepare($sql);
                $cStmt->execute([$id]);
                if ((int)$cStmt->fetchColumn() > 0) {
                    jsonError("Cannot delete institution with existing {$label}. Remove or migrate dependent records first.", 409);
                }
            }
            dbRunInTransaction(function ($tx) use ($id) {
                $tx->prepare("DELETE FROM institutions WHERE id = ?")->execute([$id]);
            });
            logAudit('institutions', 'institution_deleted', 'institution', $id, "Deleted institution {$id}.", [], $user, $id);
            $all = $db->query("SELECT * FROM institutions ORDER BY name ASC")->fetchAll();
            jsonResponse(['success' => true, 'institutions' => $all, 'message' => 'Institution deleted.']);
        }
    }

    // 8. Branches Management (Root Only Create / Update / Delete; View Scoped by Role; Top is Always Default)
    if ($path === '/branches') {
        $branchOrderSql = "isDefault DESC, COALESCE(sortOrder, 999) ASC, CASE WHEN UPPER(code) = 'HQ' THEN 0 ELSE 1 END ASC, name ASC";
        if ($method === 'GET') {
            $user = requirePermission('branches', 'view');
            if (isSuperAdminRole($user['role']) && (($_GET['scope'] ?? '') === 'global' || !empty($_GET['institutionId']))) {
                if (!empty($_GET['institutionId']) && $_GET['institutionId'] !== 'all') {
                    $stmt = $db->prepare("SELECT * FROM branches WHERE institutionId = ? ORDER BY {$branchOrderSql}");
                    $stmt->execute([trim($_GET['institutionId'])]);
                } else {
                    $stmt = $db->query("SELECT * FROM branches ORDER BY institutionId ASC, {$branchOrderSql}");
                }
                jsonResponse(['success' => true, 'branches' => $stmt->fetchAll()]);
            }
            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all', 'id', 'institutionId');
            $stmt = $db->prepare("SELECT * FROM branches WHERE {$where} ORDER BY {$branchOrderSql}");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'branches' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $body = getJsonBody();
            $idLookup = trim((string)($body['id'] ?? ''));
            $codeLookup = strtoupper(trim((string)($body['code'] ?? '')));
            $isLikelyUpdate = ($method === 'PUT') || $idLookup !== '';

            // Create = ROOT only. Operational update = Admin/GM with branches:edit. Identity (name/code) = ROOT only.
            if (!$isLikelyUpdate) {
                $user = requireRoot();
            } else {
                $user = requireAuth();
                if (!isRootUser($user) && !hasPermission($user, 'branches', 'edit') && !hasPermission($user, 'branches', 'manage')) {
                    jsonError('403 Forbidden. Branch edit permission required.', 403);
                }
            }

            $requestedInstId = trim((string)($body['institutionId'] ?? ''));
            $instId = isRootUser($user)
                ? ($requestedInstId !== '' ? $requestedInstId : ($user['institutionId'] ?? 'inst_default'))
                : ($user['institutionId'] ?? 'inst_default');
            $instCheckStmt = $db->prepare("SELECT id FROM institutions WHERE id = ?");
            $instCheckStmt->execute([$instId]);
            if (!$instCheckStmt->fetchColumn()) {
                jsonError('Target institution not found.', 404);
            }

            $now = date('c');
            $existingRow = [];
            if ($idLookup !== '') {
                $existingByIdStmt = $db->prepare("SELECT * FROM branches WHERE id = ? AND institutionId = ? LIMIT 1");
                $existingByIdStmt->execute([$idLookup, $instId]);
                $existingRow = $existingByIdStmt->fetch() ?: [];
            }
            if (empty($existingRow) && $codeLookup !== '') {
                $existingByCodeStmt = $db->prepare("SELECT * FROM branches WHERE code = ? AND institutionId = ? LIMIT 1");
                $existingByCodeStmt->execute([$codeLookup, $instId]);
                $existingRow = $existingByCodeStmt->fetch() ?: [];
            }
            $isUpdate = !empty($existingRow);
            if ($method === 'PUT' && !$isUpdate) {
                jsonError('Branch not found.', 404);
            }
            if (!$isUpdate && !isRootUser($user)) {
                jsonError('You do not have permission to create new branches.', 403);
            }

            // Identity fields: name + code locked for non-ROOT on updates
            if ($isUpdate && !isRootUser($user)) {
                $name = (string)($existingRow['name'] ?? '');
                $code = (string)($existingRow['code'] ?? '');
                $id = (string)$existingRow['id'];
                if (isset($body['name']) && trim((string)$body['name']) !== '' && trim((string)$body['name']) !== $name) {
                    jsonError('You do not have permission to change Branch Name.', 403);
                }
                if (isset($body['code']) && strtoupper(trim((string)$body['code'])) !== '' && strtoupper(trim((string)$body['code'])) !== strtoupper($code)) {
                    jsonError('You do not have permission to change Branch ID / code.', 403);
                }
            } else {
                $code = strtoupper(trim($body['code'] ?? ($existingRow['code'] ?? '')));
                $name = trim($body['name'] ?? ($existingRow['name'] ?? ''));
                if ($name === '' || $code === '') {
                    jsonError('Branch name and code are required.');
                }
                if (!preg_match('/^[A-Z0-9_\-]{2,32}$/', $code)) {
                    jsonError('Branch code must be 2-32 characters using letters, numbers, hyphen or underscore.');
                }
                $id = $isUpdate ? $existingRow['id'] : (trim((string)($body['id'] ?? '')) ?: $code);
            }

            $dupStmt = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND UPPER(code) = ? AND id != ? LIMIT 1");
            $dupStmt->execute([$instId, $code, $id]);
            if ($dupStmt->fetchColumn()) {
                jsonError('A branch with this code already exists in the institution.', 409);
            }

            $serialCode = strtoupper(trim((string)($body['serialCode'] ?? ($existingRow['serialCode'] ?? ''))));
            if ($serialCode === '') {
                $idCfg = getEcosystemIdConfig($db);
                $cntBStmt = $db->prepare("SELECT COUNT(*) FROM branches WHERE institutionId = ?");
                $cntBStmt->execute([$instId]);
                $branchCount = (int)$cntBStmt->fetchColumn();
                $seq = !empty($existingRow['isDefault']) ? 1 : ($isUpdate ? max(1, $branchCount) : $branchCount + 1);
                $serialCode = ($idCfg['branchPrefix'] ?? 'B') . str_pad((string)$seq, (int)($idCfg['branchDigits'] ?? 3), '0', STR_PAD_LEFT);
            }
            // Non-ROOT cannot rewrite serial identity either
            if ($isUpdate && !isRootUser($user)) {
                $serialCode = (string)($existingRow['serialCode'] ?? $serialCode);
            }

            $instCountStmt = $db->prepare("SELECT COUNT(*) FROM branches WHERE institutionId = ?");
            $instCountStmt->execute([$instId]);
            $instBranchCount = (int)$instCountStmt->fetchColumn();
            $isDefaultVal = isset($existingRow['isDefault']) ? (int)$existingRow['isDefault'] : ($instBranchCount === 0 ? 1 : 0);
            $sortOrderVal = isset($existingRow['sortOrder']) && (int)$existingRow['sortOrder'] > 0 ? (int)$existingRow['sortOrder'] : ($instBranchCount + 1);

            $branchEmail = trim((string)($body['email'] ?? ($existingRow['email'] ?? '')));
            if ($branchEmail !== '' && !filter_var($branchEmail, FILTER_VALIDATE_EMAIL)) {
                $branchEmail = '';
            }
            $branchLogoInput = $body['logoUrl'] ?? ($existingRow['logoUrl'] ?? '');
            $branchLogo = sanitizeConfigUrl((string)$branchLogoInput);
            $branchAccent = trim((string)($body['accentColor'] ?? ($existingRow['accentColor'] ?? '#d90429')));
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $branchAccent)) {
                $branchAccent = '#d90429';
            }
            $branchStatus = strtolower(trim((string)($body['status'] ?? ($existingRow['status'] ?? 'active')))) === 'inactive' ? 'inactive' : 'active';
            $managerUserId = array_key_exists('managerUserId', $body)
                ? (trim((string)($body['managerUserId'] ?? '')) ?: null)
                : ($existingRow['managerUserId'] ?? null);
            if ($managerUserId !== null) {
                $mgrChk = $db->prepare("SELECT id FROM users WHERE id = ? AND institutionId = ? AND LOWER(COALESCE(role,'')) NOT IN ('root','member') LIMIT 1");
                $mgrChk->execute([$managerUserId, $instId]);
                if (!$mgrChk->fetchColumn()) {
                    jsonError('Branch manager must be an existing staff account in this institution.', 422);
                }
            }
            $fields = [
                'institutionId' => $instId,
                'name' => $name,
                'code' => $code,
                'city' => trim((string)($body['city'] ?? ($existingRow['city'] ?? ''))),
                'state' => trim((string)($body['state'] ?? ($existingRow['state'] ?? ''))),
                'address' => trim((string)($body['address'] ?? ($existingRow['address'] ?? ''))),
                'phone' => trim((string)($body['phone'] ?? ($existingRow['phone'] ?? ''))),
                'email' => $branchEmail,
                'logoUrl' => $branchLogo,
                'accentColor' => $branchAccent,
                'serialCode' => $serialCode,
                'isDefault' => $isDefaultVal,
                'sortOrder' => $sortOrderVal,
                'managerUserId' => $managerUserId,
                'status' => $branchStatus,
                'updatedAt' => $now,
            ];
            if ($isUpdate) {
                $setSql = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($fields)));
                $params = array_values($fields);
                $params[] = $id;
                $params[] = $instId;
                $db->prepare("UPDATE branches SET {$setSql} WHERE id = ? AND institutionId = ?")->execute($params);
            } else {
                $fields['id'] = $id;
                $fields['createdAt'] = $now;
                $cols = array_keys($fields);
                $placeholders = implode(', ', array_fill(0, count($cols), '?'));
                $db->prepare("INSERT INTO branches (" . implode(', ', $cols) . ") VALUES ({$placeholders})")->execute(array_values($fields));
            }
            $auditAction = $isUpdate ? 'branch_updated' : 'branch_created';
            logAudit('branches', $auditAction, 'branch', $id, "Branch '{$name}' ({$code}) saved for tenant {$instId}.", $body, $user, $instId);

            $allBranches = isRootUser($user)
                ? $db->query("SELECT * FROM branches ORDER BY institutionId ASC, {$branchOrderSql}")->fetchAll()
                : [];
            $stmt = $db->prepare("SELECT * FROM branches WHERE institutionId = ? ORDER BY {$branchOrderSql}");
            $stmt->execute([$user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'branches' => $stmt->fetchAll(), 'allBranches' => $allBranches, 'message' => 'Branch updated successfully.']);
        }
        if ($method === 'DELETE') {
            $user = requireRoot();
            $id = trim($_GET['id'] ?? '');
            if ($id === '') {
                jsonError('Branch ID is required.');
            }
            $instId = trim($_GET['institutionId'] ?? '');
            $findStmt = $instId !== ''
                ? $db->prepare("SELECT id, institutionId, code, isDefault FROM branches WHERE id = ? AND institutionId = ?")
                : $db->prepare("SELECT id, institutionId, code, isDefault FROM branches WHERE id = ?");
            $findStmt->execute($instId !== '' ? [$id, $instId] : [$id]);
            $branchRow = $findStmt->fetch();
            if (!$branchRow) {
                jsonError('Branch not found.', 404);
            }
            if ((int)($branchRow['isDefault'] ?? 0) === 1) {
                jsonError('Cannot delete the organisation\'s default branch. Set another branch as default first.');
            }
            $remInst = $branchRow['institutionId'] ?: ($user['institutionId'] ?? 'inst_default');
            $branchCode = $branchRow['code'] ?: $branchRow['id'];
            $depChecks = [
                'staff' => ["SELECT COUNT(*) FROM users WHERE institutionId = ? AND (branchId = ? OR branchId = ?)", [$remInst, $branchRow['id'], $branchCode]],
                'students' => ["SELECT COUNT(*) FROM students WHERE institutionId = ? AND branchId IN (?, ?)", [$remInst, $branchRow['id'], $branchCode]],
            ];
            foreach ($depChecks as $label => $cfg) {
                $cStmt = $db->prepare($cfg[0]);
                $cStmt->execute($cfg[1]);
                if ((int)$cStmt->fetchColumn() > 0) {
                    jsonError("Cannot delete branch with assigned {$label}. Reassign them first.", 409);
                }
            }
            // Ensure top remaining branch stays default (especially when only 1 branch remains)
            dbRunInTransaction(function ($tx) use ($branchRow, $remInst, $branchOrderSql) {
                $tx->prepare("DELETE FROM user_branches WHERE branchId = ? AND institutionId = ?")->execute([$branchRow['id'], $remInst]);
                $tx->prepare("DELETE FROM branches WHERE id = ? AND institutionId = ?")->execute([$branchRow['id'], $remInst]);
                $remRows = $tx->prepare("SELECT id, isDefault FROM branches WHERE institutionId = ? ORDER BY {$branchOrderSql}");
                $remRows->execute([$remInst]);
                $remList = $remRows->fetchAll();
                if (!empty($remList)) {
                    $hasDef = false;
                    foreach ($remList as $r) { if ((int)($r['isDefault'] ?? 0) === 1) { $hasDef = true; break; } }
                    if (count($remList) === 1 || !$hasDef) {
                        $tx->prepare("UPDATE branches SET isDefault = 0 WHERE institutionId = ?")->execute([$remInst]);
                        $tx->prepare("UPDATE branches SET isDefault = 1, sortOrder = 1 WHERE id = ? AND institutionId = ?")->execute([$remList[0]['id'], $remInst]);
                    }
                }
            });
            logAudit('branches', 'branch_deleted', 'branch', $id, "Root User deleted branch {$id}.", [], $user, $remInst);

            $allBranches = $db->query("SELECT * FROM branches ORDER BY institutionId ASC, {$branchOrderSql}")->fetchAll();
            $stmt = $db->prepare("SELECT * FROM branches WHERE institutionId = ? ORDER BY {$branchOrderSql}");
            $stmt->execute([$user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'branches' => $stmt->fetchAll(), 'allBranches' => $allBranches, 'message' => 'Branch deleted.']);
        }
    }

    if ($path === '/branches/reorder' && $method === 'POST') {
        $user = requireAuth();
        $isRoot = isRootUser($user);
        $isAdm = isTenantAdmin($user['role']);
        if (!$isRoot && !$isAdm && !hasPermission($user, 'branches', 'edit') && !hasPermission($user, 'branches', 'manage')) {
            jsonError('403 Forbidden. Permission required to reorder branches or change default branch.', 403);
        }
        $body = getJsonBody();
        $orderedIds = is_array($body['orderedIds'] ?? null) ? array_values(array_filter(array_map('strval', $body['orderedIds']))) : [];
        $instId = ($isRoot && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');

        $curStmt = $db->prepare("SELECT id, code, name, status FROM branches WHERE institutionId = ? ORDER BY isDefault DESC, COALESCE(sortOrder, 999) ASC, name ASC");
        $curStmt->execute([$instId]);
        $existing = $curStmt->fetchAll();
        if (empty($existing)) {
            jsonError('No branches found for this institution.', 404);
        }

        $existingById = [];
        foreach ($existing as $row) {
            $existingById[$row['id']] = $row;
        }
        $finalOrder = [];
        foreach ($orderedIds as $oid) {
            if (isset($existingById[$oid]) && !in_array($oid, $finalOrder, true)) {
                $finalOrder[] = $oid;
            }
        }
        foreach ($existing as $row) {
            if (!in_array($row['id'], $finalOrder, true)) {
                $finalOrder[] = $row['id'];
            }
        }

        // Top active branch becomes default; if only 1 branch exists, top is always default
        $defaultId = $finalOrder[0];
        foreach ($finalOrder as $candId) {
            if (strtolower((string)($existingById[$candId]['status'] ?? 'active')) !== 'inactive') {
                $defaultId = $candId;
                break;
            }
        }
        // Keep chosen default pinned at index 0 cleanly
        if ($defaultId !== $finalOrder[0]) {
            $finalOrder = array_values(array_merge([$defaultId], array_values(array_diff($finalOrder, [$defaultId]))));
        }

        $now = date('c');
        dbRunInTransaction(function ($tx) use ($finalOrder, $defaultId, $instId, $now) {
            foreach ($finalOrder as $idx => $bid) {
                $isDef = ($bid === $defaultId || count($finalOrder) === 1) ? 1 : 0;
                $tx->prepare("UPDATE branches SET sortOrder = ?, isDefault = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                   ->execute([$idx + 1, $isDef, $now, $bid, $instId]);
            }
        });

        $defName = $existingById[$defaultId]['name'] ?? $defaultId;
        logAudit('branches', 'branches_reordered', 'branch', $defaultId, "Reordered branches via drag-and-drop; default branch set to {$defName}.", ['orderedIds' => $finalOrder], $user, $instId, $defaultId);

        $orderSql = "isDefault DESC, COALESCE(sortOrder, 999) ASC, name ASC";
        $allBranches = $isRoot ? $db->query("SELECT * FROM branches ORDER BY institutionId ASC, {$orderSql}")->fetchAll() : [];
        $bStmt = $db->prepare("SELECT * FROM branches WHERE institutionId = ? ORDER BY {$orderSql}");
        $bStmt->execute([$user['institutionId'] ?? 'inst_default']);
        jsonResponse([
            'success' => true,
            'defaultBranchId' => $defaultId,
            'branches' => $bStmt->fetchAll(),
            'allBranches' => $allBranches,
            'message' => "Default branch set to {$defName}."
        ]);
    }

    if ($path === '/branches/status' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        $id = trim((string)($body['id'] ?? $body['branchId'] ?? ''));
        if ($id === '') {
            jsonError('Branch ID is required.');
        }
        $status = strtolower(trim((string)($body['status'] ?? 'active'))) === 'inactive' ? 'inactive' : 'active';
        $instFilter = trim((string)($body['institutionId'] ?? ''));
        if ($instFilter !== '') {
            $findStmt = $db->prepare("SELECT id, institutionId FROM branches WHERE (id = ? OR code = ?) AND institutionId = ? LIMIT 1");
            $findStmt->execute([$id, $id, $instFilter]);
        } else {
            $findStmt = $db->prepare("SELECT id, institutionId FROM branches WHERE id = ? OR code = ? ORDER BY CASE WHEN institutionId = ? THEN 0 ELSE 1 END LIMIT 1");
            $findStmt->execute([$id, $id, $user['institutionId'] ?? 'inst_default']);
        }
        $branchTarget = $findStmt->fetch();
        if (!$branchTarget) {
            jsonError('Branch not found.', 404);
        }
        if ($status === 'inactive') {
            $defChk = $db->prepare("SELECT isDefault FROM branches WHERE id = ? AND institutionId = ?");
            $defChk->execute([$branchTarget['id'], $branchTarget['institutionId']]);
            if ((int)$defChk->fetchColumn() === 1) {
                jsonError('Cannot disable the organisation\'s default branch. Set another branch as default first.');
            }
        }
        $db->prepare("UPDATE branches SET status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
           ->execute([$status, date('c'), $branchTarget['id'], $branchTarget['institutionId']]);
        logAudit('branches', 'branch_status_changed', 'branch', $branchTarget['id'], "Root User set branch {$branchTarget['id']} status to {$status}.", [], $user, $branchTarget['institutionId']);
        $allBranches = $db->query("SELECT * FROM branches ORDER BY institutionId ASC, isDefault DESC, COALESCE(sortOrder, 999) ASC, name ASC")->fetchAll();
        jsonResponse(['success' => true, 'status' => $status, 'branches' => $allBranches, 'allBranches' => $allBranches, 'message' => 'Branch status set to ' . strtoupper($status) . '.']);
    }

    // 9. Staff & User Management (Scoped by Tenant for Admin/Staff; Global All Users Directory for Root)
    // Primary ordering: Root sees @root pinned at top; every other role sees @admin pinned at top.
    if ($path === '/staff' && $method === 'GET') {
        $user = requirePermission('users', 'view');
        $params = [];
        $isRootViewer = isRootUser($user);
        if ($isRootViewer) {
            $reqBr = trim($_GET['branch'] ?? 'all');
            $where = ($reqBr !== '' && $reqBr !== 'all') ? "branchId = ?" : "1=1";
            if ($reqBr !== '' && $reqBr !== 'all') $params[] = $reqBr;
        } else {
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all') . nonRootUsersWhere($user);
        }
        // Strict separation: member accounts are never listed in staff/management directories.
        $where .= " AND LOWER(COALESCE(role,'')) NOT IN ('member','student','candidate')";
        $orderSql = $isRootViewer
            ? "CASE WHEN LOWER(username) = 'root' THEN 0 WHEN LOWER(username) = 'admin' THEN 1 WHEN LOWER(role) IN ('admin','tenant_admin') THEN 2 ELSE 3 END ASC, createdAt DESC"
            : "CASE WHEN LOWER(username) = 'admin' THEN 0 WHEN LOWER(role) IN ('admin','tenant_admin') THEN 1 ELSE 2 END ASC, createdAt DESC";
        $stmt = $db->prepare("SELECT id, institutionId, username, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, avatar, status, retiredAt, retiredBy, linkedStudentId, createdAt, lastLoginAt, permissions, userPermissionsJson, isSystemReserved, mustChangePassword, monthlySalary, staffId, approvalStatus, approvedBy, approvedAt, rejectedBy, rejectedAt, rejectionReason FROM users WHERE {$where} ORDER BY {$orderSql}");
        $stmt->execute($params);
        $list = array_map(function ($u) {
            $u['permissions'] = is_string($u['permissions'] ?? null) ? (json_decode($u['permissions'], true) ?: []) : [];
            $u['userPermissions'] = is_string($u['userPermissionsJson'] ?? null) ? (json_decode($u['userPermissionsJson'], true) ?: []) : [];
            unset($u['userPermissionsJson']);
            $u['branchIds'] = is_string($u['branchIdsJson'] ?? null) ? (json_decode($u['branchIdsJson'], true) ?: [$u['branchId']]) : [$u['branchId']];
            $u['role'] = normalizeRoleKey($u['role'] ?? '');
            $u['roleLabel'] = roleDisplayLabel($u['role']);
            $u['approvalStatus'] = strtolower(trim((string)($u['approvalStatus'] ?? 'approved'))) ?: 'approved';
            $u['isPendingApproval'] = $u['approvalStatus'] === 'pending';
            $u['isRejectedApproval'] = $u['approvalStatus'] === 'rejected';
            return $u;
        }, $stmt->fetchAll());
        jsonResponse(['success' => true, 'users' => $list]);
    }

    if ($path === '/users/activity' && $method === 'GET') {
        $user = requirePermission('users', 'view');
        $targetUserId = trim($_GET['userId'] ?? '');
        $instId = $user['institutionId'] ?? 'inst_default';
        if ($targetUserId !== '' && !isRootUser($user)) {
            $chkRoot = $db->prepare("SELECT username, role FROM users WHERE id = ?");
            $chkRoot->execute([$targetUserId]);
            $tRow = $chkRoot->fetch();
            if ($tRow && isRootUser($tRow)) {
                jsonError('403 Forbidden. Access denied.', 403);
            }
        }
        $audParams = [$instId];
        $audSql = "SELECT * FROM audit_logs WHERE institutionId = ?" . visibleLogsWhere($user);
        if ($targetUserId !== '') {
            $audSql .= " AND (actorUserId = ? OR entityId = ?)";
            $audParams[] = $targetUserId;
            $audParams[] = $targetUserId;
        }
        $audSql .= " ORDER BY createdAt DESC LIMIT 150";
        $aStmt = $db->prepare($audSql);
        $aStmt->execute($audParams);

        $uWhere = "institutionId = ?" . nonRootUsersWhere($user);
        $uStmt = $db->prepare("SELECT id, username, name, role, branchId, status, lastLoginAt, createdAt FROM users WHERE {$uWhere} ORDER BY lastLoginAt DESC");
        $uStmt->execute([$instId]);
        $activityUsers = array_map(function ($u) {
            $u['role'] = normalizeRoleKey($u['role'] ?? '');
            $u['roleLabel'] = roleDisplayLabel($u['role']);
            return $u;
        }, $uStmt->fetchAll());

        jsonResponse([
            'success' => true,
            'users' => $activityUsers,
            'history' => $aStmt->fetchAll()
        ]);
    }

    if ($path === '/staff' && $method === 'POST') {
        $user = requirePermission('users', 'create');
        $body = getJsonBody();
        $password = (string)($body['password'] ?? '');
        $name = trim($body['name'] ?? '');
        $username = trim($body['username'] ?? '');
        $rawRole = strtolower(trim((string)($body['role'] ?? 'receptionist')));
        if ($rawRole === 'branch_admin') {
            jsonError("Role 'branch_admin' has been removed. Please assign 'branch_manager'.", 400);
        }
        $role = normalizeRoleKey($rawRole);

        if ($password === '' || $name === '') {
            jsonError('Full name and password are required.');
        }
        if ($username === '' || strtolower($username) === 'auto') {
            $username = generateUniqueUsername($db, $name);
        }
        if (isReservedCoreUsername($username)) {
            jsonError("Username '{$username}' is reserved by the platform and cannot be duplicated.", 403);
        }
        $pwdCheck = validatePasswordAgainstPolicy($password, [
            'forRoot' => false,
            'username' => $username,
            'name' => $name,
            'email' => (string)($body['email'] ?? ''),
        ], $db);
        if (!$pwdCheck['valid']) {
            jsonError($pwdCheck['error'] ?? 'Password does not meet security requirements.');
        }
        if (in_array($role, ['root', 'admin'], true)) {
            if ($role === 'root' || !isRootUser($user)) {
                jsonError("Role '{$role}' is reserved for single system core accounts.", 403);
            }
        }
        if (!isAssignableRoleKey($role)) {
            jsonError("Invalid role '{$rawRole}'. Allowed roles: admin, global_manager, branch_manager, receptionist, instructor, viewer, member.", 400);
        }
        if (!isRootUser($user)) {
            $actorRoleKey = normalizeRoleKey($user['role'] ?? '');
            if (in_array($role, ['root', 'admin'], true)) {
                jsonError('403 Forbidden. This role cannot be assigned.', 403);
            }
            if ($role === 'global_manager' && !isTenantAdmin($actorRoleKey)) {
                jsonError('403 Forbidden. Only an Administrator can create Global Manager accounts.', 403);
            }
            if (!in_array($actorRoleKey, ['admin', 'global_manager', 'branch_manager'], true) && $role === 'branch_manager') {
                jsonError('403 Forbidden. Only management roles can create Branch Manager accounts.', 403);
            }
        }
        $emailCheck = validateEmailValue($body['email'] ?? '', false);
        if (!$emailCheck['valid']) {
            jsonError($emailCheck['error']);
        }
        $oxyfitDomainCfg = function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig() : ['publicBareHost' => 'oxyfit.org'];
        $emailVal = $emailCheck['email'] !== '' ? $emailCheck['email'] : ($username . '@' . $oxyfitDomainCfg['publicBareHost']);

        $isRootActor = isRootUser($user);
        $instId = ($isRootActor && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
        if ($isRootActor) {
            $instChk = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
            $instChk->execute([$instId]);
            if (!$instChk->fetch()) {
                // Root provisioning may target a newly staged tenant id; keep contracts permissive.
                $instId = trim((string)$body['institutionId']) ?: ($user['institutionId'] ?? 'inst_default');
            }
        }

        $rawBranchId = trim((string)($body['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId))));
        $branchId = $rawBranchId !== '' ? oxyfitCanonicalBranchCode($db, $instId, $rawBranchId) : oxyfitResolveDefaultBranchId($db, $instId);
        $rawBranchIds = (!empty($body['branchIds']) && is_array($body['branchIds'])) ? $body['branchIds'] : [$branchId];
        $branchIds = [];
        foreach ($rawBranchIds as $bid) {
            $bid = trim((string)$bid);
            if ($bid === '') continue;
            if ($bid !== 'all' && $bid !== '*') $bid = oxyfitCanonicalBranchCode($db, $instId, $bid);
            if (!in_array($bid, $branchIds, true)) $branchIds[] = $bid;
        }
        if (empty($branchIds)) $branchIds = [$branchId];
        if (!in_array($branchId, $branchIds, true)) array_unshift($branchIds, $branchId);
        if (in_array('*', $branchIds, true) || $branchId === '*') {
            jsonError("Wildcard branch assignment '*' is not permitted.", 400);
        }

        $roleKeyActor = normalizeRoleKey($user['role'] ?? '');
        $canAssignAllBranches = $isRootActor || isTenantAdmin($roleKeyActor) || $roleKeyActor === 'global_manager';
        foreach ($branchIds as $bid) {
            if ($bid === 'all') {
                if (!$canAssignAllBranches) {
                    jsonError("403 Forbidden. Cannot assign the 'all' branch sentinel.", 403);
                }
                continue;
            }
            assertBranchAccess($user, $bid, $instId);
            if (!$isRootActor) {
                $bChk = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
                $bChk->execute([$instId, $bid, $bid]);
                if (!$bChk->fetch()) {
                    jsonError("Invalid branch '{$bid}' for this institution.", 400);
                }
            }
        }

        $chk = $db->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)");
        $chk->execute([$username]);
        if ((int)$chk->fetchColumn() > 0) {
            jsonError('Username already exists.');
        }

        // Sanitize legacy module list permissions
        $rawLegacyPerms = $body['permissions'] ?? ['attendance', 'directory'];
        if (is_string($rawLegacyPerms)) {
            $decodedLegacy = json_decode($rawLegacyPerms, true);
            $rawLegacyPerms = is_array($decodedLegacy) ? $decodedLegacy : [];
        }
        $legacyPerms = [];
        if (is_array($rawLegacyPerms)) {
            foreach ($rawLegacyPerms as $p) {
                if (!is_string($p)) continue;
                $p = strtolower(trim($p));
                if ($p === '' || $p === '*') continue;
                if (!preg_match('/^[a-z0-9_]{1,64}$/', $p)) continue;
                if (!in_array($p, $legacyPerms, true)) $legacyPerms[] = $p;
            }
        }
        if (empty($legacyPerms)) $legacyPerms = ['attendance', 'directory'];
        if ($role === 'member') {
            // Hard separation: member accounts only ever hold member-portal modules.
            $legacyPerms = OXYFIT_MEMBER_MODULES;
            $rawLegacyPerms = OXYFIT_MEMBER_MODULES;
        }

        // Sanitize and clamp structured user permissions
        $userPermsJson = null;
        if (array_key_exists('userPermissions', $body) && $body['userPermissions'] !== null) {
            $rawUp = $body['userPermissions'];
            if (is_string($rawUp)) {
                $rawUp = json_decode($rawUp, true);
            }
            if (!is_array($rawUp)) {
                jsonError('userPermissions must be an object map of module to actions.');
            }
            $cleanUp = oxyfit_sanitize_permission_map($rawUp);
            if (!$isRootActor) {
                $cleanUp = oxyfitFilterPermissionMapForCaller($cleanUp, $user);
                $globalMatrix = getGlobalRbacMatrix($db);
                if (!empty($globalMatrix)) {
                    $cleanUp = clampTenantRolePermissions($cleanUp, $globalMatrix[$role] ?? []);
                } else {
                    $cleanUp = [];
                }
            }
            if (!empty($cleanUp)) $userPermsJson = json_encode($cleanUp);
        }
        if ($role === 'member') {
            $userPermsJson = null;
        }

        $linkedStdIdIn = trim((string)($body['linkedStudentId'] ?? ''));
        // Member portal logins carry the member's own ID, never a staff number.
        $staffId = $role === 'member'
            ? ($linkedStdIdIn !== '' ? $linkedStdIdIn : null)
            : generateStaffId($branchId, $instId);
        $newId = generateUuid('usr');
        $now = date('c');
        $defaultAvatar = 'assets/user.jpg';
        $avatarVal = trim((string)($body['avatar'] ?? '')) ?: $defaultAvatar;
        $linkedStdId = trim((string)($body['linkedStudentId'] ?? ''));
        $legacyPermsJson = json_encode($legacyPerms);
        // Accounts provisioned by an authorized manager/receptionist/admin are approved immediately.
        $approvalStatus = 'approved';
        $approvedBy = (string)($user['id'] ?? $user['username'] ?? 'system');
        $approvedAt = $now;

        dbRunInTransaction(function (PDO $tx) use ($newId, $instId, $username, $password, $name, $emailVal, $body, $role, $branchId, $branchIds, $staffId, $now, $userPermsJson, $legacyPermsJson, $avatarVal, $linkedStdId, $approvalStatus, $approvedBy, $approvedAt, $user) {
            $tx->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, avatar, status, createdAt, updatedAt, permissions, userPermissionsJson, monthlySalary, staffId, linkedStudentId, approvalStatus, approvedBy, approvedAt, mustChangePassword) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)")
               ->execute([
                   $newId, $instId, $username,
                   password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
                   $name,
                   $emailVal,
                   trim($body['phone'] ?? ''),
                   $role,
                   $branchId,
                   json_encode($branchIds),
                   trim($body['designation'] ?? ''),
                   trim($body['department'] ?? 'Operations'),
                   trim($body['joiningDate'] ?? date('Y-m-d')),
                   $avatarVal,
                   $now, $now,
                   $legacyPermsJson,
                   $userPermsJson,
                   (float)($body['monthlySalary'] ?? 15000),
                   $staffId,
                   $linkedStdId !== '' ? $linkedStdId : null,
                   $approvalStatus,
                   $approvedBy,
                   $approvedAt
               ]);
            $tx->prepare("UPDATE users SET signupSource = 'staff' WHERE id = ?")->execute([$newId]);

            $ubStmt = $tx->prepare("INSERT INTO user_branches (id, userId, institutionId, branchId, createdAt) VALUES (?, ?, ?, ?, ?)");
            foreach ($branchIds as $bId) {
                $ubStmt->execute([generateUuid('ub'), $newId, $instId, $bId, $now]);
            }
            if ($role === 'member') {
                $tx->prepare("INSERT INTO user_approval_events (id, institutionId, branchId, userId, action, fromStatus, toStatus, actorId, actorName, actorRole, note, createdAt) VALUES (?, ?, ?, ?, 'created', NULL, 'approved', ?, ?, ?, ?, ?)")
                   ->execute([generateUuid('uae'), $instId, $branchId, $newId, (string)($user['id'] ?? ''), (string)($user['name'] ?? $user['username'] ?? ''), normalizeRoleKey($user['role'] ?? ''), 'Provisioned by staff/management', oxyfitApprovalTimestamp()]);
            }
        });

        logActivity('Staff Created', "Account {$name} (@{$username} • {$staffId}) created by {$user['name']}.", 'user', $user['name'], '', $instId, $branchId, $user['id']);
        logAudit('users', 'staff_created', 'user', $newId, "Created user {$username} ({$role}) on branch {$branchId}.", ['staffId' => $staffId, 'branchIds' => $branchIds], $user);

        jsonResponse(['success' => true, 'id' => $newId, 'username' => $username, 'staffId' => $staffId, 'message' => $staffId ? "Account {$name} (@{$username}) created successfully! Assigned ID {$staffId}." : "Account {$name} (@{$username}) created successfully!"]);
    }

    if ($path === '/staff' && $method === 'PUT') {
        $user = requirePermission('users', 'edit');
        $body = getJsonBody();
        $targetId = trim($body['id'] ?? ($body['staffId'] ?? ''));
        if ($targetId === '') jsonError('User ID is required.');

        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();
        if (!$target) jsonError('User not found.', 404);

        assertBranchAccess($user, $target['branchId'], $target['institutionId']);
        if (isRootUser($target) && !isRootUser($user)) {
            jsonError('403 Forbidden. This reserved system account cannot be accessed or modified.', 403);
        }
        if (isProtectedPrivilegedAccount($target) && !isRootUser($user) && $target['id'] !== $user['id']) {
            jsonError('403 Forbidden. Administrator accounts are locked and cannot be changed here.', 403);
        }
        if (strtolower((string)$target['username']) === 'admin' && !isRootUser($user) && $target['id'] !== $user['id']) {
            jsonError('Only the account owner can update this profile.', 403);
        }

        $currentTargetRole = normalizeRoleKey($target['role']);
        $rawNewRole = strtolower(trim((string)($body['role'] ?? $target['role'])));
        if ($rawNewRole === 'branch_admin') {
            jsonError("Role 'branch_admin' has been removed. Please use 'branch_manager'.", 400);
        }
        $newRole = normalizeRoleKey($rawNewRole);
        if ($newRole !== $currentTargetRole && !isRootUser($user) && !isTenantAdmin($user['role'])) {
            jsonError('403 Forbidden. Only an Administrator can change user roles.', 403);
        }
        if (!isValidRoleKey($newRole)) {
            jsonError("Invalid role '{$rawNewRole}'. Allowed roles: admin, global_manager, branch_manager, receptionist, instructor, viewer, member.", 400);
        }
        if ($newRole === 'root' && !isRootUser($target)) {
            jsonError('This role cannot be assigned.', 403);
        }
        if (!isRootUser($user) && $newRole !== $currentTargetRole) {
            $actorRoleKeyForRoleChange = normalizeRoleKey($user['role'] ?? '');
            if ($newRole === 'admin' && !isRootUser($user)) {
                jsonError('403 Forbidden. You do not have permission to assign the Admin role.', 403);
            }
            if ($newRole === 'global_manager' && !isTenantAdmin($actorRoleKeyForRoleChange)) {
                jsonError('403 Forbidden. Only an Administrator can assign the Global Manager role.', 403);
            }
        }
        if ($newRole === 'admin' && !isRootUser($user) && $newRole !== $currentTargetRole) {
            jsonError('403 Forbidden. You do not have permission to assign the Admin role.', 403);
        }
        if ($newRole === 'admin' && $currentTargetRole !== 'admin' && strtolower((string)$target['username']) !== 'admin') {
            jsonError('Cannot duplicate the reserved default admin role.', 403);
        }
        if (isReservedCoreUsername($target['username'])) {
            $newRole = $target['role']; // Reserved account roles remain immutable via standard edit
        }

        $emailCheck = validateEmailValue($body['email'] ?? $target['email'] ?? '', false);
        if (!$emailCheck['valid']) {
            jsonError($emailCheck['error']);
        }

        $isRootActor = isRootUser($user);
        $actorRoleKey = normalizeRoleKey($user['role'] ?? '');
        $targetInstId = $target['institutionId'];
        if ($isRootActor && !empty($body['institutionId'])) {
            $targetInstId = trim((string)$body['institutionId']);
        } elseif (isset($body['institutionId']) && trim((string)$body['institutionId']) !== '' && trim((string)$body['institutionId']) !== $target['institutionId']) {
            jsonError('403 Forbidden. You do not have permission to move accounts between institutions.', 403);
        }

        $hasBranchInput = array_key_exists('branchId', $body) || array_key_exists('branchIds', $body);
        $existingBranchIds = json_decode($target['branchIdsJson'] ?? '[]', true);
        if (!is_array($existingBranchIds) || empty($existingBranchIds)) $existingBranchIds = [$target['branchId']];
        $branchId = ($hasBranchInput && isset($body['branchId']) && trim((string)$body['branchId']) !== '')
            ? trim((string)$body['branchId'])
            : $target['branchId'];
        if ($branchId !== 'all' && $branchId !== '*' && $branchId !== '') {
            $branchId = oxyfitCanonicalBranchCode($db, $targetInstId, $branchId);
        }
        if (!empty($body['branchIds']) && is_array($body['branchIds'])) {
            $rawBranchIds = $body['branchIds'];
        } elseif ($hasBranchInput && array_key_exists('branchId', $body)) {
            $rawBranchIds = [$branchId];
        } else {
            $rawBranchIds = $existingBranchIds;
        }
        $branchIds = [];
        foreach ($rawBranchIds as $bid) {
            $bid = trim((string)$bid);
            if ($bid === '') continue;
            if ($bid !== 'all' && $bid !== '*') $bid = oxyfitCanonicalBranchCode($db, $targetInstId, $bid);
            if (!in_array($bid, $branchIds, true)) $branchIds[] = $bid;
        }
        if (empty($branchIds)) $branchIds = [$branchId];
        if (!in_array($branchId, $branchIds, true)) array_unshift($branchIds, $branchId);
        if (in_array('*', $branchIds, true) || $branchId === '*') {
            jsonError("Wildcard branch assignment '*' is not permitted.", 400);
        }
        $canAssignAllBranches = $isRootActor || isTenantAdmin($actorRoleKey) || $actorRoleKey === 'global_manager';
        if ($hasBranchInput) {
            foreach ($branchIds as $bid) {
                if ($bid === 'all') {
                    if (!$canAssignAllBranches) {
                        jsonError("403 Forbidden. Cannot assign the 'all' branch sentinel.", 403);
                    }
                    continue;
                }
                assertBranchAccess($user, $bid, $targetInstId);
                if (!$isRootActor) {
                    $bChk = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
                    $bChk->execute([$targetInstId, $bid, $bid]);
                    if (!$bChk->fetch()) {
                        jsonError("Invalid branch '{$bid}' for this institution.", 400);
                    }
                }
            }
        } elseif (in_array('*', $branchIds, true) || in_array('all', $branchIds, true)) {
            if (in_array('all', $branchIds, true) && !$canAssignAllBranches) {
                jsonError("403 Forbidden. Cannot retain the 'all' branch sentinel.", 403);
            }
            if (in_array('*', $branchIds, true)) {
                $branchIds = array_values(array_filter($existingBranchIds, function ($b) {
                    $b = trim((string)$b);
                    return $b !== '' && $b !== '*' && $b !== 'all';
                }));
                if (empty($branchIds)) $branchIds = [$branchId];
                if (!in_array($branchId, $branchIds, true)) array_unshift($branchIds, $branchId);
            }
        }

        // Legacy module permissions sanitization
        $rawPerms = $body['permissions'] ?? json_decode($target['permissions'] ?? '[]', true);
        if (is_string($rawPerms)) {
            $decodedPerms = json_decode($rawPerms, true);
            $rawPerms = is_array($decodedPerms) ? $decodedPerms : [];
        }
        $perms = [];
        if (is_array($rawPerms)) {
            foreach ($rawPerms as $p) {
                if (!is_string($p)) continue;
                $p = strtolower(trim($p));
                if ($p === '' || $p === '*') continue;
                if (!preg_match('/^[a-z0-9_]{1,64}$/', $p)) continue;
                if (!in_array($p, $perms, true)) $perms[] = $p;
            }
        }

        if ($newRole === 'member') {
            // Hard separation: member accounts only ever hold member-portal modules.
            $perms = OXYFIT_MEMBER_MODULES;
        }

        // Structured user permission overrides sanitization & escalation clamp
        if (array_key_exists('userPermissions', $body)) {
            $rawUp = $body['userPermissions'];
            if (is_string($rawUp)) {
                $rawUp = json_decode($rawUp, true);
            }
            if ($rawUp !== null && !is_array($rawUp)) {
                jsonError('userPermissions must be an object map of module to actions.');
            }
            if (is_array($rawUp)) {
                $cleanUp = oxyfit_sanitize_permission_map($rawUp);
                if (!$isRootActor) {
                    $cleanUp = oxyfitFilterPermissionMapForCaller($cleanUp, $user);
                    $globalMatrix = getGlobalRbacMatrix($db);
                    if (!empty($globalMatrix)) {
                        $cleanUp = clampTenantRolePermissions($cleanUp, $globalMatrix[$newRole] ?? []);
                    } else {
                        $cleanUp = [];
                    }
                }
                $userPermsJson = empty($cleanUp) ? null : json_encode($cleanUp);
            } else {
                $userPermsJson = null;
            }
        } else {
            $userPermsJson = $target['userPermissionsJson'] ?? null;
        }
        if ($newRole === 'member') {
            $userPermsJson = null;
        }

        // Validate status whitelist
        $newStatus = $target['status'] ?? 'active';
        if (array_key_exists('status', $body)) {
            $rawStatus = strtolower(trim((string)$body['status']));
            if (!in_array($rawStatus, ['active', 'disabled', 'retired'], true)) {
                jsonError("Invalid status '{$rawStatus}'. Allowed: active, disabled, retired.", 400);
            }
            if (isRootUser($target) && $rawStatus !== 'active' && !$isRootActor) {
                jsonError('403 Forbidden.', 403);
            }
            if ((isReservedCoreUsername($target['username']) || !empty($target['isSystemReserved'])) && $rawStatus !== 'active') {
                jsonError('Cannot disable reserved system accounts.', 403);
            }
            $newStatus = $rawStatus;
        }

        $now = date('c');
        $permsJson = json_encode($perms);
        $isPromotedOffMember = ($currentTargetRole === 'member' && $newRole !== 'member');
        $isOnboardedMemberRole = ($newRole === 'member' && $currentTargetRole !== 'member');
        $needsSessionRevoke = ($newRole !== $currentTargetRole)
            || ($branchId !== $target['branchId'])
            || (json_encode(array_values($branchIds)) !== json_encode(array_values($existingBranchIds)))
            || ($newStatus !== ($target['status'] ?? 'active'));

        dbRunInTransaction(function (PDO $tx) use ($targetId, $target, $targetInstId, $body, $emailCheck, $newRole, $branchId, $branchIds, $permsJson, $userPermsJson, $newStatus, $now, $isPromotedOffMember, $isOnboardedMemberRole, $currentTargetRole, $user) {
            $tx->prepare("UPDATE users SET institutionId = ?, name = ?, email = ?, phone = ?, role = ?, branchId = ?, branchIdsJson = ?, designation = ?, department = ?, monthlySalary = ?, permissions = ?, userPermissionsJson = ?, status = ?, updatedAt = ? WHERE id = ?")
               ->execute([
                   $targetInstId,
                   trim((string)($body['name'] ?? $target['name'])),
                   $emailCheck['email'],
                   trim((string)($body['phone'] ?? $target['phone'])),
                   $newRole,
                   $branchId,
                   json_encode($branchIds),
                   trim((string)($body['designation'] ?? $target['designation'])),
                   trim((string)($body['department'] ?? $target['department'])),
                   isset($body['monthlySalary']) ? (float)$body['monthlySalary'] : (float)$target['monthlySalary'],
                   $permsJson,
                   $userPermsJson,
                   $newStatus,
                   $now,
                   $targetId
               ]);
            // Moving off member role clears the member approval workflow state.
            if ($isPromotedOffMember) {
                $tx->prepare("UPDATE users SET approvalStatus = 'approved', rejectedBy = NULL, rejectedAt = NULL, rejectionReason = NULL, updatedAt = ? WHERE id = ?")
                   ->execute([$now, $targetId]);
                $tx->prepare("INSERT INTO user_approval_events (id, institutionId, branchId, userId, action, fromStatus, toStatus, actorId, actorName, actorRole, note, createdAt) VALUES (?, ?, ?, ?, 'role_changed', ?, 'approved', ?, ?, ?, ?, ?)")
                   ->execute([generateUuid('uae'), $targetInstId, $branchId, $targetId, strtolower((string)($target['approvalStatus'] ?? 'approved')), (string)($user['id'] ?? ''), (string)($user['name'] ?? $user['username'] ?? ''), normalizeRoleKey($user['role'] ?? ''), "Role changed to {$newRole}", oxyfitApprovalTimestamp()]);
            }
            // Staff converting an account into a member is a trusted action: approve it directly.
            // Only public self-sign-ups (Google / OIDC) enter the pending approval queue.
            if ($isOnboardedMemberRole) {
                $tx->prepare("UPDATE users SET approvalStatus = 'approved', approvedBy = ?, approvedAt = ?, rejectedBy = NULL, rejectedAt = NULL, rejectionReason = NULL, updatedAt = ? WHERE id = ?")
                   ->execute([(string)($user['id'] ?? $user['username'] ?? 'system'), $now, $now, $targetId]);
                $tx->prepare("INSERT INTO user_approval_events (id, institutionId, branchId, userId, action, fromStatus, toStatus, actorId, actorName, actorRole, note, createdAt) VALUES (?, ?, ?, ?, 'role_changed', ?, 'approved', ?, ?, ?, ?, ?)")
                   ->execute([generateUuid('uae'), $targetInstId, $branchId, $targetId, $currentTargetRole, (string)($user['id'] ?? ''), (string)($user['name'] ?? $user['username'] ?? ''), normalizeRoleKey($user['role'] ?? ''), "Role changed to member", oxyfitApprovalTimestamp()]);
            }

            $tx->prepare("DELETE FROM user_branches WHERE userId = ?")->execute([$targetId]);
            $ubStmt = $tx->prepare("INSERT INTO user_branches (id, userId, institutionId, branchId, createdAt) VALUES (?, ?, ?, ?, ?)");
            $seen = [];
            foreach ($branchIds as $bId) {
                if (isset($seen[$bId])) continue;
                $seen[$bId] = true;
                $ubStmt->execute([generateUuid('ub'), $targetId, $targetInstId, $bId, $now]);
            }
        });
        if ($needsSessionRevoke) {
            try { revokeUserSessions($db, $targetId); } catch (Throwable $se) {}
        }

        logAudit('users', 'staff_updated', 'user', $targetId, "Updated user {$target['username']} (role: {$newRole}, branches: " . implode(',', $branchIds) . ").", ['role' => $newRole, 'branchId' => $branchId, 'branchIds' => $branchIds, 'status' => $newStatus], $user);
        jsonResponse(['success' => true, 'message' => 'Staff account updated successfully.']);
    }

    // 9b. Member Approval Workflow (Pending -> Approved / Rejected) with full history
    $approvalManagerRoles = ['admin', 'global_manager', 'branch_manager', 'receptionist'];

    if ($path === '/member-approvals' && $method === 'GET') {
        $user = requireAuth($approvalManagerRoles);
        $statusFilter = strtolower(trim((string)($_GET['status'] ?? 'pending')));
        if (!in_array($statusFilter, ['pending', 'approved', 'rejected', 'all'], true)) $statusFilter = 'pending';
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $where .= " AND LOWER(COALESCE(role,'')) IN ('member','student','candidate') AND COALESCE(signupSource, 'staff') <> 'staff'";
        if ($statusFilter !== 'all') {
            $where .= " AND LOWER(COALESCE(approvalStatus,'approved')) = ?";
            $params[] = $statusFilter;
        }
        $stmt = $db->prepare("SELECT id, institutionId, username, name, email, phone, role, branchId, branchIdsJson, designation, department, linkedStudentId, avatar, status, createdAt, lastLoginAt, approvalStatus, approvedBy, approvedAt, rejectedBy, rejectedAt, rejectionReason FROM users WHERE {$where} ORDER BY createdAt DESC LIMIT 500");
        $stmt->execute($params);
        $members = array_map(function ($m) {
            $m['role'] = normalizeRoleKey($m['role'] ?? 'member');
            $m['roleLabel'] = roleDisplayLabel($m['role']);
            $m['branchIds'] = is_string($m['branchIdsJson'] ?? null) ? (json_decode($m['branchIdsJson'], true) ?: [$m['branchId']]) : [$m['branchId']];
            unset($m['branchIdsJson']);
            $m['approvalStatus'] = strtolower(trim((string)($m['approvalStatus'] ?? 'approved'))) ?: 'approved';
            $m['isPendingApproval'] = $m['approvalStatus'] === 'pending';
            $m['isRejectedApproval'] = $m['approvalStatus'] === 'rejected';
            $m['approvedByName'] = $m['approvedBy'] ?: null;
            return $m;
        }, $stmt->fetchAll());
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        $cParams = [];
        $cWhere = buildScopeWhere($user, '', $cParams, 'all');
        $cWhere .= " AND LOWER(COALESCE(role,'')) IN ('member','student','candidate') AND COALESCE(signupSource, 'staff') <> 'staff'";
        $cStmt = $db->prepare("SELECT LOWER(COALESCE(approvalStatus,'approved')) AS st, COUNT(*) AS c FROM users WHERE {$cWhere} GROUP BY LOWER(COALESCE(approvalStatus,'approved'))");
        $cStmt->execute($cParams);
        foreach ($cStmt->fetchAll() as $row) {
            $k = $row['st'] ?: 'approved';
            if (isset($counts[$k])) $counts[$k] = (int)$row['c'];
        }
        jsonResponse(['success' => true, 'members' => $members, 'counts' => $counts, 'status' => $statusFilter]);
    }

    if ($path === '/member-approvals/history' && $method === 'GET') {
        $user = requireAuth($approvalManagerRoles);
        $targetUserId = trim((string)($_GET['userId'] ?? ($_GET['id'] ?? '')));
        if ($targetUserId === '') jsonError('userId is required.');
        $tStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $tStmt->execute([$targetUserId]);
        $target = $tStmt->fetch();
        if (!$target) jsonError('Member not found.', 404);
        if (normalizeRoleKey($target['role'] ?? '') !== 'member') jsonError('Target account is not a member account.', 400);
        assertBranchAccess($user, $target['branchId'], $target['institutionId']);
        $hStmt = $db->prepare("SELECT * FROM user_approval_events WHERE institutionId = ? AND userId = ? ORDER BY createdAt DESC LIMIT 200");
        $hStmt->execute([$target['institutionId'], $targetUserId]);
        $events = array_map(function ($e) {
            $e['actionLabel'] = ucwords(str_replace('_', ' ', (string)$e['action']));
            return $e;
        }, $hStmt->fetchAll());
        jsonResponse(['success' => true, 'userId' => $targetUserId, 'events' => $events]);
    }

    if (($path === '/member-approvals/approve' || $path === '/member-approvals/reject') && $method === 'POST') {
        $user = requireAuth($approvalManagerRoles);
        $isApprove = ($path === '/member-approvals/approve');
        $body = getJsonBody();
        $targetUserId = trim((string)($body['userId'] ?? ($body['id'] ?? '')));
        if ($targetUserId === '') jsonError('userId is required.');
        $tStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $tStmt->execute([$targetUserId]);
        $target = $tStmt->fetch();
        if (!$target) jsonError('Member not found.', 404);
        if (isProtectedPrivilegedAccount($target) || isRootUser($target)) {
            jsonError('403 Forbidden. Reserved accounts cannot be modified.', 403);
        }
        if (normalizeRoleKey($target['role'] ?? '') !== 'member') {
            jsonError('Only member accounts can be approved or rejected.', 400);
        }
        assertBranchAccess($user, $target['branchId'], $target['institutionId']);

        $currentStatus = strtolower(trim((string)($target['approvalStatus'] ?? 'approved'))) ?: 'approved';
        $note = trim((string)($body['note'] ?? ($body['reason'] ?? '')));
        if (!$isApprove && $note === '') {
            jsonError('A rejection reason is required.', 400);
        }
        if ($isApprove && $currentStatus === 'approved') {
            jsonError('Member is already approved.', 400);
        }
        if (!$isApprove && $currentStatus === 'rejected') {
            jsonError('Member registration is already rejected.', 400);
        }

        $now = date('c');
        $actorId = (string)($user['id'] ?? '');
        $actorName = (string)($user['name'] ?? $user['username'] ?? '');
        $actorRole = normalizeRoleKey($user['role'] ?? '');
        $targetInstId = $target['institutionId'];
        $targetBranchId = $target['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId);
        $toStatus = $isApprove ? 'approved' : 'rejected';
        $action = $isApprove ? 'approved' : 'rejected';

        dbRunInTransaction(function (PDO $tx) use ($isApprove, $targetUserId, $actorId, $actorName, $now, $note, $targetInstId, $targetBranchId, $toStatus, $action, $currentStatus, $actorRole, $target) {
            if ($isApprove) {
                // Issue Member/Staff ID only on authorised approval when missing.
                $issuedStaffId = trim((string)($target['staffId'] ?? ''));
                if ($issuedStaffId === '' && normalizeRoleKey($target['role'] ?? '') === 'member') {
                    $issuedStaffId = trim((string)($target['linkedStudentId'] ?? ''));
                }
                if ($issuedStaffId === '' && normalizeRoleKey($target['role'] ?? '') !== 'member' && function_exists('generateStaffId')) {
                    $issuedStaffId = generateStaffId($targetBranchId, $targetInstId);
                }
                if ($issuedStaffId !== '') {
                    $tx->prepare("UPDATE users SET approvalStatus = 'approved', approvedBy = ?, approvedAt = ?, rejectedBy = NULL, rejectedAt = NULL, rejectionReason = NULL, staffId = COALESCE(NULLIF(staffId, ''), ?), updatedAt = ? WHERE id = ?")
                       ->execute([$actorId !== '' ? $actorId : $actorName, $now, $issuedStaffId, $now, $targetUserId]);
                } else {
                    $tx->prepare("UPDATE users SET approvalStatus = 'approved', approvedBy = ?, approvedAt = ?, rejectedBy = NULL, rejectedAt = NULL, rejectionReason = NULL, updatedAt = ? WHERE id = ?")
                       ->execute([$actorId !== '' ? $actorId : $actorName, $now, $now, $targetUserId]);
                }
            } else {
                $tx->prepare("UPDATE users SET approvalStatus = 'rejected', rejectedBy = ?, rejectedAt = ?, rejectionReason = ?, approvedBy = NULL, approvedAt = NULL, updatedAt = ? WHERE id = ?")
                   ->execute([$actorId !== '' ? $actorId : $actorName, $now, $note, $now, $targetUserId]);
            }
            $tx->prepare("INSERT INTO user_approval_events (id, institutionId, branchId, userId, action, fromStatus, toStatus, actorId, actorName, actorRole, note, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute([generateUuid('uae'), $targetInstId, $targetBranchId, $targetUserId, $action, $currentStatus, $toStatus, $actorId, $actorName, $actorRole, $note !== '' ? $note : null, oxyfitApprovalTimestamp()]);
        });

        $label = $isApprove ? 'approved' : 'rejected';
        logActivity('Member ' . ucfirst($label), "Member {$target['name']} (@{$target['username']}) {$label} by {$actorName}.", 'user', $actorName, '', $targetInstId, $targetBranchId, $actorId);
        logAudit('users', 'member_' . $action, 'user', $targetUserId, "Member {$target['username']} {$label} by {$actorName}.", ['fromStatus' => $currentStatus, 'toStatus' => $toStatus, 'note' => $note], $user, $targetInstId, $targetBranchId);

        jsonResponse([
            'success' => true,
            'userId' => $targetUserId,
            'approvalStatus' => $toStatus,
            'message' => $isApprove ? "Member {$target['name']} approved successfully." : "Member {$target['name']} registration rejected."
        ]);
    }

    if ($path === '/staff/status' && $method === 'POST') {
        $user = requirePermission('users', 'edit');
        $body = getJsonBody();
        $staffId = $body['staffId'] ?? '';
        $rawStatus = strtolower(trim((string)($body['status'] ?? '')));
        if (!in_array($rawStatus, ['active', 'disabled', 'retired'], true)) {
            jsonError("Invalid status. Allowed values: active, disabled, retired.", 400);
        }
        $status = $rawStatus;
        $stmt = $db->prepare("SELECT * FROM users WHERE staffId = ? OR id = ?");
        $stmt->execute([$staffId, $staffId]);
        $target = $stmt->fetch();
        if (!$target) jsonError('Staff user not found.', 404);
        if (isRootUser($target) && !isRootUser($user)) jsonError('403 Forbidden. Access denied.', 403);
        if (isProtectedPrivilegedAccount($target) && !isRootUser($user)) jsonError('403 Forbidden. Administrator accounts are locked and cannot be changed here.', 403);
        if (isReservedCoreUsername($target['username']) || !empty($target['isSystemReserved'])) jsonError('Cannot disable reserved system accounts.', 403);
        assertBranchAccess($user, $target['branchId'], $target['institutionId']);

        $now = date('c');
        $retiredAt = $status === 'retired' ? ($target['retiredAt'] ?: $now) : null;
        $retiredBy = $status === 'retired' ? ($target['retiredBy'] ?: ($user['username'] ?? 'admin')) : null;
        $db->prepare("UPDATE users SET status = ?, retiredAt = ?, retiredBy = ?, updatedAt = ? WHERE id = ?")
           ->execute([$status, $retiredAt, $retiredBy, $now, $target['id']]);
        if ($status !== 'active') {
            revokeUserSessions($db, (string)$target['id']);
        }
        logAudit('users', 'staff_status_changed', 'user', $target['id'], "Set {$target['username']} status to {$status}.", [], $user);
        jsonResponse(['success' => true, 'status' => $status, 'message' => "Account status updated to " . strtoupper($status)]);
    }

    if ($path === '/staff/delete' || $path === '/users/delete') {
        // Strictly Root-only for permanent profile deletion (Admin uses /staff/status to disable/retire/reactivate)
        $user = requireRoot();
        $body = getJsonBody();
        $staffId = $body['staffId'] ?? ($body['username'] ?? ($body['id'] ?? ''));
        $stmt = $db->prepare("SELECT * FROM users WHERE staffId = ? OR id = ? OR username = ?");
        $stmt->execute([$staffId, $staffId, $staffId]);
        $target = $stmt->fetch();
        if (!$target) jsonError('User not found.', 404);
        if (isRootUser($target) || isReservedCoreUsername($target['username']) || !empty($target['isSystemReserved'])) {
            jsonError('Cannot delete reserved system accounts.', 403);
        }

        dbRunInTransaction(function () use ($db, $target, $user) {
            revokeUserSessions($db, (string)$target['id']);
            $db->prepare("DELETE FROM user_branches WHERE userId = ?")->execute([$target['id']]);
            $db->prepare("DELETE FROM users WHERE id = ?")->execute([$target['id']]);
            logAudit('users', 'profile_deleted', 'user', $target['id'], "Root permanently deleted profile {$target['username']} ({$target['role']}).", [], $user);
        });
        jsonResponse(['success' => true, 'message' => "Profile {$target['username']} permanently deleted."]);
    }

    if ($path === '/staff/reset-password' && $method === 'POST') {
        $user = requireAuth();
        $isRoot = isRootUser($user);
        $isAdm = isTenantAdmin($user['role'] ?? '');
        if (!$isRoot && !$isAdm) {
            jsonError('403 Forbidden. Only an Administrator can reset user login credentials.', 403);
        }

        $body = getJsonBody();
        $targetId = trim((string)($body['userId'] ?? $body['id'] ?? ''));
        $newPass = (string)($body['newPassword'] ?? '');
        $newUsername = trim((string)($body['newUsername'] ?? ''));

        if ($targetId === '' || ($newPass === '' && $newUsername === '')) {
            jsonError('Target userId and a new password or username are required.');
        }
        $stmt = $db->prepare("SELECT * FROM users WHERE id = ? OR username = ? OR staffId = ? LIMIT 1");
        $stmt->execute([$targetId, $targetId, $targetId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) jsonError('User account not found.', 404);

        if (!$isRoot) {
            if (isProtectedPrivilegedAccount($target) || !empty($target['isSystemReserved'])) {
                jsonError('403 Forbidden. You do not have permission to reset Admin or reserved core account credentials.', 403);
            }
            if (($target['institutionId'] ?? 'inst_default') !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant password reset denied.', 403);
            }
        }

        if ($newPass !== '') {
            $pwdCheck = validatePasswordAgainstPolicy($newPass, [
                'forRoot' => isRootUser($target),
                'username' => $target['username'] ?? '',
                'name' => $target['name'] ?? '',
                'email' => $target['email'] ?? '',
            ], $db);
            if (!$pwdCheck['valid']) {
                jsonError($pwdCheck['error'] ?? 'Password does not meet security requirements.');
            }
            $histErr = assertPasswordNotInHistory($db, (string)$target['id'], $newPass, isRootUser($target));
            if ($histErr) {
                jsonError($histErr);
            }
        }

        $now = date('c');
        $updatedUsername = $target['username'];
        if ($newUsername !== '' && strtolower($newUsername) !== strtolower((string)$target['username'])) {
            if (isReservedCoreUsername($target['username']) || !empty($target['isSystemReserved'])) {
                jsonError('Reserved system usernames cannot be renamed.', 403);
            }
            if (!preg_match('/^[a-zA-Z0-9._-]{3,40}$/', $newUsername)) {
                jsonError('Username must be 3-40 alphanumeric, dot, underscore, or hyphen characters.');
            }
            if (isReservedCoreUsername($newUsername)) {
                jsonError('This username is reserved.', 403);
            }
            $dup = $db->prepare("SELECT id FROM users WHERE LOWER(username) = LOWER(?) AND id != ? LIMIT 1");
            $dup->execute([$newUsername, $target['id']]);
            if ($dup->fetch()) {
                jsonError("Username '@{$newUsername}' is already taken.", 409);
            }
            $updatedUsername = $newUsername;
        }

        $sets = ['updatedAt = ?'];
        $vals = [$now];
        if ($updatedUsername !== $target['username']) {
            $sets[] = 'username = ?';
            $vals[] = $updatedUsername;
        }
        if ($newPass !== '') {
            $oldHash = (string)($target['password'] ?? '');
            if ($oldHash !== '' && oxyfitIsPasswordHash($oldHash)) {
                recordPasswordHistory($db, (string)$target['id'], $oldHash);
            }
            $sets[] = 'password = ?';
            $vals[] = oxyfitHashPassword($newPass);
            $sets[] = 'passwordChangedAt = ?';
            $vals[] = $now;
            $sets[] = 'mustChangePassword = ?';
            $vals[] = 1;
        }
        $vals[] = $target['id'];
        $db->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
        if ($newPass !== '') {
            oxyfitClearLoginFailures($db, (string)$target['id']);
        }

        // Terminate active sessions for target so updated credentials are enforced immediately
        revokeUserSessions($db, (string)$target['id'], !$isRoot && (string)($target['id'] ?? '') === (string)($user['id'] ?? '') ? getRequestBearerToken() : null);

        $actorTag = $isRoot ? 'Root' : 'Admin';
        logAudit('users', 'credentials_reset', 'user', $target['id'], "{$actorTag} reset login credentials for @{$updatedUsername}.", ['usernameChanged' => ($updatedUsername !== $target['username']), 'passwordChanged' => ($newPass !== '')], $user, $target['institutionId'] ?? 'inst_default');
        jsonResponse([
            'success' => true,
            'username' => $updatedUsername,
            'message' => "Login credentials updated for @{$updatedUsername}."
        ]);
    }

    // Root-only: send a one-time password reset link to the user's email address
    if ($path === '/staff/send-reset-link' && $method === 'POST') {
        $user = requireAuth();
        if (!isRootUser($user)) {
            jsonError('403 Forbidden. You do not have permission to send password reset links.', 403);
        }

        $body = getJsonBody();
        $targetId = trim((string)($body['userId'] ?? $body['id'] ?? $body['username'] ?? ''));
        if ($targetId === '') {
            jsonError('Target userId is required.');
        }

        $stmt = $db->prepare("SELECT id, institutionId, branchId, username, name, email, role FROM users WHERE id = ? OR username = ? OR staffId = ? LIMIT 1");
        $stmt->execute([$targetId, $targetId, $targetId]);
        $target = $stmt->fetch();
        if (!$target) jsonError('User account not found.', 404);

        $email = trim((string)($target['email'] ?? ''));
        if (isPlaceholderEmail($email)) {
            jsonError('Target account does not have a valid email address. Update the user email first.', 400);
        }

        $reset = createPasswordResetToken($db, $target, $user['username'] ?? 'root', 3600);
        $siteUrl = function_exists('oxyfit_site_url') ? rtrim(oxyfit_site_url(), '/') : '';
        $resetUrl = $siteUrl . '/?reset_token=' . urlencode($reset['token']);

        $safeName = htmlspecialchars((string)($target['name'] ?? $target['username']), ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $safeUser = htmlspecialchars((string)$target['username'], ENT_QUOTES, 'UTF-8');
        $contentHtml = "<p>Hello {$safeName},</p>"
            . "<p>Root Administrator has initiated a password reset for your account (@{$safeUser}).</p>"
            . "<p style=\"margin:24px 0;\"><a href=\"{$safeUrl}\" style=\"display:inline-block;padding:12px 22px;background:#0ea5e9;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;\">Reset My Password</a></p>"
            . "<p>Or copy and paste this link into your browser:<br><span style=\"word-break:break-all;\">{$safeUrl}</span></p>"
            . "<p>This link expires in 1 hour and can be used only once. If you did not request this, you can safely ignore this email.</p>";

        $mailRes = dispatchAutomatedEmail([
            'institutionId' => $target['institutionId'] ?? ($user['institutionId'] ?? 'inst_default'),
            'branchId' => $target['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)),
            'category' => 'password_reset',
            'targetEmail' => $email,
            'targetName' => $target['name'] ?? $target['username'],
            'subject' => 'Password Reset Link - OxyFit',
            'subtitle' => 'Password Reset Request',
            'contentHtml' => $contentHtml,
            'triggeredBy' => $user['username'] ?? 'root',
            'meta' => ['userId' => $target['id']]
        ]);

        logAudit('users', 'reset_link_sent', 'user', $target['id'], "Root sent password reset link to @{$target['username']}.", ['emailSent' => !empty($mailRes['success'])], $user, $target['institutionId'] ?? 'inst_default', $target['branchId'] ?? null);

        if (empty($mailRes['success'])) {
            jsonResponse([
                'success' => false,
                'emailSent' => false,
                'error' => $mailRes['error'] ?? 'Unable to send reset email. Check SMTP configuration.',
                'message' => 'Reset link generated but email could not be sent: ' . ($mailRes['error'] ?? 'SMTP delivery failed.')
            ], 502);
        }

        jsonResponse([
            'success' => true,
            'emailSent' => true,
            'expiresAt' => $reset['expiresAt'],
            'message' => "Password reset link sent to {$email}.",
            'resetLink' => $resetUrl
        ]);
    }

    if (($path === '/staff/invoice' || $path === '/staff-salary') && $method === 'POST') {
        $user = requirePermission('financials', 'create');
        if (isRootUser($user) || isTenantAdmin($user['role'])) {
            jsonError('403 Forbidden. Payslips feature is disabled for Administrator accounts.', 403);
        }
        $body = getJsonBody();
        $staffId = trim($body['staffId'] ?? '');
        $stmt = $db->prepare("SELECT * FROM users WHERE staffId = ? OR id = ?");
        $stmt->execute([$staffId, $staffId]);
        $staffRow = $stmt->fetch();
        $brId = $staffRow['branchId'] ?? ($body['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)));
        $instId = $staffRow['institutionId'] ?? ($user['institutionId'] ?? 'inst_default');
        assertBranchAccess($user, $brId, $instId);

        try {
            $res = recordSalaryTransaction([
                'institutionId' => $instId,
                'branchId' => $brId,
                'staffId' => $staffRow['staffId'] ?? $staffId,
                'staffName' => $staffRow['name'] ?? ($body['staffName'] ?? 'Staff Member'),
                'role' => $staffRow['role'] ?? 'Staff',
                'month' => $body['month'] ?? date('F Y'),
                'baseSalary' => (float)($body['amount'] ?? $body['salary'] ?? $staffRow['monthlySalary'] ?? 15000),
                'bonus' => (float)($body['bonus'] ?? 0),
                'deductions' => (float)($body['deductions'] ?? 0),
                'paymentMethod' => $body['paymentMethod'] ?? 'Bank Direct Transfer'
            ], $user);
            jsonResponse(['success' => true, 'message' => "Salary invoice {$res['invoiceId']} generated successfully.", 'invoiceId' => $res['invoiceId']]);
        } catch (Exception $e) {
            jsonError($e->getMessage(), 400);
        }
    }

    // 10. Dedicated RBAC Policy Page Endpoints (Global Root + Tenant-Scoped Policies + User Overrides + Single-Click Toggle)
    if ($path === '/rbac-policy' && $method === 'GET') {
        $user = requirePermission('rbac', 'view');
        $instId = (isSuperAdminRole($user['role']) && !empty($_GET['institutionId']))
            ? trim($_GET['institutionId'])
            : ($user['institutionId'] ?? 'inst_default');
        $global = getGlobalRbacMatrix($db);
        $effective = getGranularRbacMatrix($db, $instId);

        $uWhere = "institutionId = ?" . nonRootUsersWhere($user);
        $uOrderSql = isRootUser($user)
            ? "CASE WHEN LOWER(username) = 'root' THEN 0 WHEN LOWER(username) = 'admin' THEN 1 ELSE 2 END ASC, name ASC"
            : "CASE WHEN LOWER(username) = 'admin' THEN 0 ELSE 1 END ASC, name ASC";
        $uStmt = $db->prepare("SELECT id, username, name, role, branchId, userPermissionsJson FROM users WHERE {$uWhere} ORDER BY {$uOrderSql}");
        $uStmt->execute([$instId]);
        $userOverrides = array_map(function ($u) {
            $u['userPermissions'] = json_decode($u['userPermissionsJson'] ?? '{}', true) ?: [];
            unset($u['userPermissionsJson']);
            $normRole = normalizeRoleKey($u['role'] ?? '');
            $u['role'] = isValidRoleKey($normRole) ? $normRole : 'viewer';
            $u['roleLabel'] = roleDisplayLabel($u['role']);
            return $u;
        }, $uStmt->fetchAll());

        $customRoles = function_exists('getCustomRoles') ? getCustomRoles($db, $instId) : [];
        $editableRoles = function_exists('getEditableRbacRoleKeys')
            ? getEditableRbacRoleKeys($db, $instId, isRootUser($user))
            : ['admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
        $roleLabels = [];
        foreach ($editableRoles as $rk) {
            $roleLabels[$rk] = roleDisplayLabel($rk);
        }
        foreach ($customRoles as $cr) {
            $roleLabels[$cr['roleKey']] = $cr['label'];
        }

        jsonResponse([
            'success' => true,
            'institutionId' => $instId,
            'globalMatrix' => $global,
            'effectiveMatrix' => $effective,
            'userOverrides' => $userOverrides,
            'customRoles' => $customRoles,
            'editableRoles' => $editableRoles,
            'roleLabels' => $roleLabels
        ]);
    }

    if ($path === '/rbac-policy/custom-role' && $method === 'POST') {
        $user = requireAuth();
        $isRoot = isRootUser($user);
        $isAdm = isTenantAdmin($user['role']);
        if (!$isRoot && !$isAdm && !hasPermission($user, 'rbac', 'configure') && !hasPermission($user, 'rbac', 'manage')) {
            jsonError('403 Forbidden. Missing permission to create custom roles.', 403);
        }
        $body = getJsonBody();
        $label = trim((string)($body['label'] ?? ''));
        $baseRole = normalizeRoleKey($body['baseRole'] ?? 'viewer');
        $rawKey = strtolower(trim((string)($body['roleKey'] ?? '')));
        if ($label === '' || strlen($label) < 2) {
            jsonError('Custom role label is required (min 2 characters).');
        }
        if (!in_array($baseRole, ['global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'], true)) {
            jsonError('Base role must be a staff role (not Administrator).');
        }
        if ($rawKey === '') {
            $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower($label));
            $slug = trim((string)$slug, '_');
            $rawKey = 'custom_' . substr($slug !== '' ? $slug : 'role', 0, 32);
        }
        if (strpos($rawKey, 'custom_') !== 0) {
            $rawKey = 'custom_' . preg_replace('/[^a-z0-9_]/', '', $rawKey);
        }
        if (!isCustomRoleKey($rawKey)) {
            jsonError('Invalid custom role key. Use custom_lowercase_slug (2–40 chars after prefix).');
        }
        $instId = $isRoot ? trim((string)($body['institutionId'] ?? ($user['institutionId'] ?? 'inst_default'))) : ($user['institutionId'] ?? 'inst_default');
        if ($instId === '' || $instId === 'global') $instId = $user['institutionId'] ?? 'inst_default';

        $exists = $db->prepare("SELECT id FROM custom_roles WHERE institutionId = ? AND roleKey = ? LIMIT 1");
        $exists->execute([$instId, $rawKey]);
        if ($exists->fetchColumn()) {
            jsonError("Custom role '{$rawKey}' already exists for this organisation.", 409);
        }

        $now = date('c');
        $id = 'crole_' . bin2hex(random_bytes(8));
        $db->prepare("INSERT INTO custom_roles (id, institutionId, roleKey, label, baseRole, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, 'active', ?, ?, ?)")
           ->execute([$id, $instId, $rawKey, $label, $baseRole, $user['username'] ?? $user['id'], $now, $now]);

        $matrix = getGranularRbacMatrix($db, $instId);
        $seedPerms = $matrix[$baseRole] ?? [];
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
        $db->prepare("{$replacePrefix} rbac_policies (id, institutionId, role, permissionsJson, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute(["rbac_{$instId}_{$rawKey}", $instId, $rawKey, json_encode($seedPerms), $user['username'] ?? 'system', $now]);

        logAudit('rbac', 'custom_role_created', 'custom_role', $id, "Created custom role {$label} ({$rawKey}) from {$baseRole}.", ['roleKey' => $rawKey, 'baseRole' => $baseRole], $user);
        jsonResponse([
            'success' => true,
            'customRole' => ['id' => $id, 'roleKey' => $rawKey, 'label' => $label, 'baseRole' => $baseRole, 'institutionId' => $instId],
            'effectiveMatrix' => getGranularRbacMatrix($db, $instId),
            'message' => "Custom role '{$label}' created."
        ]);
    }

    if ($path === '/rbac-policy/custom-role' && $method === 'DELETE') {
        $user = requireAuth();
        $isRoot = isRootUser($user);
        $isAdm = isTenantAdmin($user['role']);
        if (!$isRoot && !$isAdm && !hasPermission($user, 'rbac', 'configure')) {
            jsonError('403 Forbidden. Missing permission to delete custom roles.', 403);
        }
        $body = getJsonBody();
        $roleKey = strtolower(trim((string)($body['roleKey'] ?? '')));
        if (!isCustomRoleKey($roleKey)) {
            jsonError('Only custom_* roles can be deleted.');
        }
        $instId = $isRoot ? trim((string)($body['institutionId'] ?? ($user['institutionId'] ?? 'inst_default'))) : ($user['institutionId'] ?? 'inst_default');
        $inUse = $db->prepare("SELECT COUNT(*) FROM users WHERE institutionId = ? AND LOWER(role) = ?");
        $inUse->execute([$instId, $roleKey]);
        if ((int)$inUse->fetchColumn() > 0) {
            jsonError('Cannot delete a custom role while users are assigned to it. Reassign users first.', 409);
        }
        $db->prepare("UPDATE custom_roles SET status = 'archived', updatedAt = ? WHERE institutionId = ? AND roleKey = ?")
           ->execute([date('c'), $instId, $roleKey]);
        $db->prepare("DELETE FROM rbac_policies WHERE institutionId = ? AND role = ?")->execute([$instId, $roleKey]);
        logAudit('rbac', 'custom_role_archived', 'custom_role', $roleKey, "Archived custom role {$roleKey}.", [], $user);
        jsonResponse(['success' => true, 'message' => 'Custom role archived.']);
    }

    if ($path === '/rbac-policy/toggle' && $method === 'POST') {
        $user = requireAuth();
        $isRoot = isRootUser($user);
        $isAdm = isTenantAdmin($user['role']);
        if (!$isRoot && !$isAdm && !hasPermission($user, 'rbac', 'manage') && !hasPermission($user, 'rbac', 'configure')) {
            jsonError("403 Forbidden. Missing permission to modify RBAC policies.", 403);
        }

        $body = getJsonBody();
        $scopeType = strtolower(trim((string)($body['scopeType'] ?? 'role'))); // 'role' or 'user'
        $mod = trim((string)($body['module'] ?? ''));
        $act = trim((string)($body['action'] ?? ''));
        $enabled = filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($mod === '' || $act === '') {
            jsonError('Permission module and action are required.');
        }

        $instId = ($isRoot && !empty($body['institutionId']))
            ? trim((string)$body['institutionId'])
            : ($user['institutionId'] ?? 'inst_default');

        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
        $now = date('c');

        if ($scopeType === 'user') {
            $targetUserId = trim((string)($body['userId'] ?? ''));
            $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
            $stmt->execute([$targetUserId]);
            $target = $stmt->fetch();
            if (!$target) jsonError('Target user not found.', 404);
            if (isRootUser($target)) jsonError('403 Forbidden. The permissions of this account cannot be modified.', 403);
            if (!$isRoot && $target['institutionId'] !== $user['institutionId']) {
                jsonError('403 Forbidden. Cross-tenant permission modification denied.', 403);
            }
            $tRoleKey = normalizeRoleKey($target['role']);
            if (!$isRoot && in_array($tRoleKey, ['admin', 'global_manager'], true)) {
                jsonError('403 Forbidden. Managers cannot modify Administrator permissions.', 403);
            }
            if (!$isRoot && (string)$target['id'] === (string)($user['id'] ?? '')) {
                jsonError('403 Forbidden. You cannot modify your own permissions.', 403);
            }
            assertBranchAccess($user, $target['branchId'], $target['institutionId']);

            if ($enabled && !$isRoot && !hasPermission($user, $mod, $act)) {
                jsonError("403 Forbidden. Cannot grant permission '{$mod}:{$act}' exceeding your own authority.", 403);
            }

            // Initialize user override from current effective role matrix if empty so disabling one permission preserves other defaults cleanly
            $current = json_decode($target['userPermissionsJson'] ?? 'null', true);
            if (!is_array($current) || empty($current)) {
                $eff = getGranularRbacMatrix($db, $target['institutionId']);
                $current = $eff[$tRoleKey] ?? [];
            }
            $list = isset($current[$mod]) && is_array($current[$mod]) ? $current[$mod] : [];
            if ($enabled) {
                if (!in_array($act, $list, true)) $list[] = $act;
            } else {
                $list = array_values(array_diff($list, [$act, '*']));
            }
            if (!empty($list)) $current[$mod] = $list;
            else unset($current[$mod]);

            $db->prepare("UPDATE users SET userPermissionsJson = ?, updatedAt = ? WHERE id = ?")
               ->execute([json_encode($current), $now, $targetUserId]);
            logAudit('rbac', 'permission_toggled', 'user', $targetUserId, ($enabled ? 'Enabled' : 'Disabled') . " '{$mod}:{$act}' for user {$target['username']}.", ['module' => $mod, 'action' => $act, 'enabled' => $enabled], $user);
            jsonResponse(['success' => true, 'enabled' => $enabled, 'userPermissions' => $current, 'message' => ($enabled ? 'Enabled' : 'Disabled')]);
        }

        // Role permission toggle
        $rawRoleKey = strtolower(trim((string)($body['role'] ?? '')));
        $roleKey = normalizeRoleKey($rawRoleKey);
        if ($roleKey === '' || $roleKey === 'root' || in_array($rawRoleKey, ['root', 'super_admin'], true)) {
            jsonError('This account does not use role policies.', 403);
        }
        if (!isValidRoleKey($roleKey)) {
            jsonError("Invalid role '{$rawRoleKey}'. Allowed roles: admin, global_manager, branch_manager, receptionist, instructor, viewer, member.", 400);
        }
        if (!$isRoot && $roleKey === 'admin') {
            jsonError('403 Forbidden. Administrator role permissions are locked.', 403);
        }
        if (!$isRoot && in_array($roleKey, ['admin', 'global_manager'], true)) {
            jsonError('403 Forbidden. Managers can only adjust subordinate staff roles.', 403);
        }

        $targetScope = $isRoot ? trim((string)($body['scope'] ?? 'global')) : $instId;
        if (!$isRoot && $targetScope === 'global') $targetScope = $instId;

        $globalCeiling = getGlobalRbacMatrix($db);
        if ($enabled && !$isRoot && !hasPermission($user, $mod, $act)) {
            jsonError("403 Forbidden. Cannot grant permission '{$mod}:{$act}' exceeding your own authority.", 403);
        }

        $effMatrix = ($targetScope === 'global') ? $globalCeiling : getGranularRbacMatrix($db, $targetScope);
        $rolePerms = $effMatrix[$roleKey] ?? [];
        $list = isset($rolePerms[$mod]) && is_array($rolePerms[$mod]) ? $rolePerms[$mod] : [];
        if ($enabled) {
            if (!in_array($act, $list, true)) $list[] = $act;
        } else {
            $list = array_values(array_diff($list, [$act, '*']));
        }
        if (!empty($list)) $rolePerms[$mod] = $list;
        else unset($rolePerms[$mod]);

        $effMatrix[$roleKey] = $rolePerms;
        $db->prepare("{$replacePrefix} rbac_policies (id, institutionId, role, permissionsJson, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute(["rbac_{$targetScope}_{$roleKey}", $targetScope, $roleKey, json_encode($rolePerms), $user['username'], $now]);

        if ($targetScope === 'global' && $isRoot) {
            $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('rbac_granular_matrix', ?)")
               ->execute([json_encode($effMatrix)]);
        }

        logAudit('rbac', 'role_permission_toggled', 'rbac_policy', "{$targetScope}:{$roleKey}", ($enabled ? 'Enabled' : 'Disabled') . " '{$mod}:{$act}' for role {$roleKey}.", ['module' => $mod, 'action' => $act, 'enabled' => $enabled], $user);
        jsonResponse(['success' => true, 'enabled' => $enabled, 'effectiveMatrix' => $effMatrix, 'message' => ($enabled ? 'Enabled' : 'Disabled')]);
    }

    if ($path === '/rbac-policy/user' && $method === 'POST') {
        $user = requirePermission('rbac', 'manage');
        $body = getJsonBody();
        $targetUserId = trim($body['userId'] ?? '');
        $perms = $body['userPermissions'] ?? null;
        if ($targetUserId === '') jsonError('Target userId is required.');

        $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$targetUserId]);
        $target = $stmt->fetch();
        if (!$target) jsonError('User not found.', 404);
        assertBranchAccess($user, $target['branchId'], $target['institutionId']);

        if (isRootUser($target)) {
            jsonError('403 Forbidden. This account does not use role assignments.', 403);
        }
        if (!isSuperAdminRole($user['role'])) {
            if ($target['institutionId'] !== $user['institutionId']) {
                jsonError('403 Forbidden. Cross-tenant permission modification denied.', 403);
            }
            if ((string)$target['id'] === (string)($user['id'] ?? '')) {
                jsonError('403 Forbidden. You cannot modify your own permissions.', 403);
            }
            $targetRoleKey = normalizeRoleKey($target['role']);
            if (in_array($targetRoleKey, ['admin', 'global_manager'], true)) {
                jsonError('403 Forbidden. Manager accounts cannot be modified here.', 403);
            }
        }

        if (is_array($perms)) {
            if (!isSuperAdminRole($user['role'])) {
                $perms = oxyfitFilterPermissionMapForCaller($perms, $user);
            } else {
                $perms = oxyfit_sanitize_permission_map($perms);
            }
        } else {
            $perms = null;
        }

        $jsonVal = (is_array($perms) && !empty($perms)) ? json_encode($perms) : null;
        $db->prepare("UPDATE users SET userPermissionsJson = ?, updatedAt = ? WHERE id = ?")->execute([$jsonVal, date('c'), $targetUserId]);
        logAudit('rbac', 'user_permissions_updated', 'user', $targetUserId, "Updated user-specific RBAC permissions for {$target['username']}.", $perms ?: [], $user);
        jsonResponse(['success' => true, 'message' => "User-specific permissions saved for {$target['name']}."]);
    }

    if (($path === '/admin/rbac-policy' || $path === '/rbac-policy') && $method === 'POST') {
        $user = requirePermission('rbac', 'configure');
        $body = getJsonBody();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
        $isRoot = isSuperAdminRole($user['role']);
        $targetScope = $isRoot ? trim($body['institutionId'] ?? 'global') : ($user['institutionId'] ?? 'inst_default');
        if (!$isRoot && $targetScope === 'global') {
            $targetScope = $user['institutionId'] ?? 'inst_default';
        }

        if (!empty($body['granularMatrix']) && is_array($body['granularMatrix'])) {
            $globalCeiling = getGlobalRbacMatrix($db);
            $rStmt = $db->prepare("{$replacePrefix} rbac_policies (id, institutionId, role, permissionsJson, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?)");
            $now = date('c');
            $savedMatrix = [];
            foreach ($body['granularMatrix'] as $roleName => $rolePerms) {
                $roleKey = normalizeRoleKey((string)$roleName);
                if ($roleKey === 'root' || !isValidRoleKey($roleKey)) continue;
                if (!$isRoot && in_array($roleKey, ['admin', 'global_manager'], true)) continue;
                if (!is_array($rolePerms)) continue;

                if (!$isRoot) {
                    $finalPerms = oxyfitFilterPermissionMapForCaller($rolePerms, $user);
                    if (isset($globalCeiling[$roleKey])) {
                        $finalPerms = clampTenantRolePermissions($finalPerms, $globalCeiling[$roleKey]);
                    }
                } else {
                    $finalPerms = oxyfit_sanitize_permission_map($rolePerms);
                }
                $savedMatrix[$roleKey] = $finalPerms;
                $rStmt->execute(["rbac_{$targetScope}_{$roleKey}", $targetScope, $roleKey, json_encode($finalPerms), $user['username'], $now]);
            }
            if ($targetScope === 'global' && $isRoot) {
                $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('rbac_granular_matrix', ?)")
                   ->execute([json_encode($savedMatrix)]);
            }
        }
        if (!empty($body['policies']) && is_array($body['policies']) && $isRoot) {
            $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('rbac_policies', ?)")
               ->execute([json_encode($body['policies'])]);
        }

        logActivity('RBAC Policy Updated', "Updated RBAC permissions ({$targetScope}) by {$user['username']}.", 'system', $user['username'], '', $user['institutionId'], $user['branchId'], $user['id']);
        logAudit('rbac', 'policy_updated', 'rbac_policy', $targetScope, "Updated RBAC policy matrix for scope '{$targetScope}'.", $body, $user);
        jsonResponse(['success' => true, 'scope' => $targetScope, 'message' => 'RBAC Permission Policies updated successfully.']);
    }

    // Tax registration per organisation (platform operator only).
    if ($path === '/admin/tax-settings') {
        $user = requireAuth();
        if (!isRootUser($user)) jsonError('403 Forbidden.', 403);
        require_once __DIR__ . '/../../includes/services/tax.php';
        if ($method === 'GET') {
            $rows = $db->query("SELECT id, name FROM institutions ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
            $out = array_map(function ($r) use ($db) {
                return ['institutionId' => $r['id'], 'name' => $r['name']] + oxyfitLoadTaxSettings($db, $r['id']);
            }, $rows);
            jsonResponse(['success' => true, 'institutions' => $out]);
        }
        if ($method === 'POST') {
            $body = getJsonBody();
            $instId = trim((string)($body['institutionId'] ?? ''));
            $chk = $db->prepare("SELECT id FROM institutions WHERE id = ?");
            $chk->execute([$instId]);
            if ($instId === '' || !$chk->fetchColumn()) jsonError('Organisation not found.', 404);
            $v = oxyfitValidateTaxInput($body);
            if (!$v['ok']) jsonError($v['error'], 422);
            $db->prepare("UPDATE institutions SET taxEnabled = ?, taxLabel = ?, taxId = ?, taxRate = ?, legalName = ?, updatedAt = ? WHERE id = ?")
                ->execute([$v['enabled'], $v['label'], $v['taxId'] !== '' ? $v['taxId'] : null, $v['rate'], $v['legalName'] !== '' ? $v['legalName'] : null, date('c'), $instId]);
            logAudit('settings', 'tax_settings_updated', 'institution', $instId,
                "Tax settings updated ({$v['label']} {$v['rate']}%, " . ($v['enabled'] ? 'enabled' : 'disabled') . ").", [], $user, $instId);
            jsonResponse(['success' => true, 'tax' => oxyfitLoadTaxSettings($db, $instId), 'message' => 'Tax settings saved.']);
        }
        jsonError('Method not allowed.', 405);
    }

    if ($path === '/tenant/fees') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            jsonResponse(['success' => true, 'fees' => oxyfitInstitutionFees($instId)]);
        }
        if ($method === 'POST') {
            if (!isTenantAdmin($user) && !isRootUser($user) && !hasPermission($user, 'settings', 'configure')) {
                jsonError('403 Forbidden. Admin role required to update plan fees.', 403);
            }
            $body = getJsonBody();
            $fees = [];
            foreach (OXYFIT_FEE_KEYS as $k) {
                $raw = $body[$k] ?? 0;
                if ($raw === '' || $raw === null) $raw = 0;
                if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 10000000) {
                    jsonError('Fees must be numbers between 0 and 1,00,00,000.', 422);
                }
                $fees[$k] = round((float)$raw, 2);
            }
            $db->prepare("UPDATE institutions SET feePlansJson = ?, updatedAt = ? WHERE id = ?")
                ->execute([json_encode($fees), date('c'), $instId]);
            logAudit('settings', 'plan_fees_updated', 'institution', $instId, 'Membership plan fees updated.', ['fees' => $fees], $user, $instId);
            jsonResponse(['success' => true, 'fees' => $fees, 'message' => 'Plan fees saved.']);
        }
        jsonError('Method not allowed.', 405);
    }

    // 11. Tenant-Specific Branding & Settings (Tenant Admin + Root)
    if ($path === '/tenant/branding') {
        $user = requireAuth();
        $instId = (isSuperAdminRole($user['role']) && !empty($_GET['institutionId'])) ? trim($_GET['institutionId']) : ($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $stmt = $db->prepare("SELECT id, name, code, email, phone, address, city, state, logoUrl, primaryColor, appTitle, appSubtitle, receiptHeader, receiptFooter, whatsappSignature, beltExamEnabled, notificationPrefsJson FROM institutions WHERE id = ?");
            $stmt->execute([$instId]);
            jsonResponse(['success' => true, 'tenant' => $stmt->fetch()]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'settings', 'configure')) {
                jsonError('403 Forbidden. Admin role required to update organisation branding.', 403);
            }
            $body = getJsonBody();
            // Non-root can only update their own institution (white-label isolation).
            $targetInst = isRootUser($user) && !empty($body['institutionId'])
                ? trim((string)$body['institutionId'])
                : ($user['institutionId'] ?? 'inst_default');
            if (!isRootUser($user) && $targetInst !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden. Cross-tenant branding changes are not allowed.', 403);
            }
            $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ?");
            $stmt->execute([$targetInst]);
            $inst = $stmt->fetch();
            if (!$inst) jsonError('Tenant institution not found.', 404);

            $beltExamFlag = isset($body['beltExamEnabled']) ? ((filter_var($body['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0)) : (int)($inst['beltExamEnabled'] ?? 1);
            $name = oxyfitSafeText($body['name'] ?? $inst['name'], 120);
            $appTitle = oxyfitSafeText($body['appTitle'] ?? ($inst['appTitle'] ?? 'OxyFit'), 120);
            $appSubtitle = oxyfitSafeText($body['appSubtitle'] ?? ($inst['appSubtitle'] ?? $inst['name']), 120);
            $logoRaw = trim((string)($body['logoUrl'] ?? ($inst['logoUrl'] ?? '')));
            $logoUrl = $logoRaw === '' ? '' : sanitizeConfigUrl($logoRaw);
            if ($logoRaw !== '' && $logoUrl === '') jsonError('Logo URL is not a valid URL or safe path.', 422);
            $primaryColor = trim((string)($body['primaryColor'] ?? ($inst['primaryColor'] ?? '#d90429')));
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) jsonError('Brand accent color must be a hex color like #d90429.', 422);
            $receiptHeader = oxyfitSafeText($body['receiptHeader'] ?? ($inst['receiptHeader'] ?? $inst['name']), 200);
            $receiptFooter = oxyfitSafeText($body['receiptFooter'] ?? ($inst['receiptFooter'] ?? ''), 500);
            $waSig = oxyfitSafeText($body['whatsappSignature'] ?? ($inst['whatsappSignature'] ?? $inst['name']), 200);
            $phone = oxyfitSafeText($body['phone'] ?? ($inst['phone'] ?? ''), 40);
            $emailVal = trim((string)($body['email'] ?? ($inst['email'] ?? '')));
            if ($emailVal !== '') {
                $ev = validateEmailValue($emailVal, false);
                if (empty($ev['valid'])) jsonError('Institution email address is invalid.', 422);
                $emailVal = $ev['email'];
            }
            $db->prepare("UPDATE institutions SET name = ?, appTitle = ?, appSubtitle = ?, logoUrl = ?, primaryColor = ?, receiptHeader = ?, receiptFooter = ?, whatsappSignature = ?, beltExamEnabled = ?, phone = ?, email = ?, updatedAt = ? WHERE id = ?")
               ->execute([
                   $name,
                   $appTitle,
                   $appSubtitle,
                   $logoUrl,
                   strtolower($primaryColor),
                   $receiptHeader,
                   $receiptFooter,
                   $waSig,
                   $beltExamFlag,
                   $phone,
                   $emailVal,
                   date('c'),
                   $targetInst
               ]);
            logAudit('settings', 'tenant_branding_updated', 'institution', $targetInst, "Updated tenant-specific branding & settings for {$targetInst}.", [], $user);
            jsonResponse(['success' => true, 'message' => 'Tenant branding and configuration saved successfully.']);
        }
    }

    // 12. Admin Config Save (Global Root Platform Config or Tenant/Manager Belt Exam Toggle)
    if ($path === '/admin/config' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $isRoot = isSuperAdminRole($user['role']);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';

        if (!$isRoot) {
            // Non-root admin or manager may update portal availability configuration ONLY
            $allowedBeltKeys = ['beltExamEnabled', 'belt_exam_active', 'beltExamLimit', 'beltExamExpiry'];
            $allowedAdmissionKeys = ['newAdmissionEnabled', 'new_admission_active'];
            $allowedTenantCfgKeys = array_merge($allowedBeltKeys, $allowedAdmissionKeys);
            foreach (array_keys($body) as $k) {
                if (!in_array($k, $allowedTenantCfgKeys, true)) {
                    jsonError('403 Forbidden. Core platform configuration is not available for your account.', 403);
                }
            }
            $roleKey = normalizeRoleKey($user['role']);
            $isTenantAdminRole = isTenantAdmin($user['role']);
            $canToggleBeltExam = $isTenantAdminRole || $roleKey === 'global_manager' || hasPermission($user, 'settings', 'configure') || hasPermission($user, 'exams', 'manage');
            $canToggleNewAdmission = $isTenantAdminRole || $roleKey === 'global_manager' || hasPermission($user, 'applications', 'manage') || hasPermission($user, 'applications', 'configure') || hasPermission($user, 'settings', 'configure');
            $hasBeltKeys = count(array_intersect(array_keys($body), $allowedBeltKeys)) > 0;
            $hasAdmissionKeys = count(array_intersect(array_keys($body), $allowedAdmissionKeys)) > 0;
            if ($hasBeltKeys && !$canToggleBeltExam) {
                jsonError('403 Forbidden. Administration or manager role required to configure Belt Exam Portal.', 403);
            }
            if ($hasAdmissionKeys && !$canToggleNewAdmission) {
                jsonError('403 Forbidden. Administration or manager role required to configure New Admission Portal.', 403);
            }
            $sanTenant = oxyfitSanitizeConfigUpdates($body, oxyfitLoadConfigMap($db), false);
            if (!empty($sanTenant['errors'])) {
                jsonError(implode(' ', $sanTenant['errors']), 422);
            }
            $instId = $user['institutionId'] ?? 'inst_default';
            if (isset($body['beltExamEnabled'])) {
                $isEn = filter_var($body['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN);
                $db->prepare("UPDATE institutions SET beltExamEnabled = ?, updatedAt = ? WHERE id = ?")
                   ->execute([$isEn ? 1 : 0, date('c'), $instId]);
            }
            if ($instId === 'inst_default') {
                $cStmt = $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)");
                foreach ($allowedTenantCfgKeys as $bk) {
                    if (array_key_exists($bk, $sanTenant['updates'])) {
                        $cStmt->execute([$bk, (string)$sanTenant['updates'][$bk]]);
                    }
                }
            }
            $portalLabels = [];
            if ($hasBeltKeys) $portalLabels[] = 'Belt Exam';
            if ($hasAdmissionKeys) $portalLabels[] = 'New Admission';
            $portalLabel = implode(' & ', $portalLabels) ?: 'Portal';
            logAudit('settings', 'tenant_config_updated', 'institution', $instId, "Updated {$portalLabel} Portal configuration.", array_keys($body), $user);
            jsonResponse(['success' => true, 'message' => "{$portalLabel} configuration updated successfully."]);
        }

        // Root global configuration — strict whitelist + validation (no arbitrary keys/secrets)
        $allowedRootKeys = [
            'appTitle', 'appSubtitle', 'logoUrl', 'faviconUrl', 'appIcon', 'primaryColor',
            'footerText', 'footerLink', 'supportUrl', 'privacyUrl', 'termsUrl', 'legalContent',
            'loginBackgroundUrl', 'receiptHeader', 'receiptFooter', 'whatsappSignature',
            'contactPhone', 'contactEmail',
            'sidebarShowLogo', 'sidebarShowTitle', 'sidebarShowSubtitle', 'sidebarLogoIconOnly',
            'sidebarLogoUrl', 'sidebarTitle', 'sidebarSubtitle',
            'loginShowLogo', 'loginShowTitle', 'loginShowSubtitle', 'loginShowVersion', 'loginLogoIconOnly',
            'loginLogoUrl', 'loginTitle', 'loginSubtitle',
            'mobileShowLogo', 'mobileShowTitle', 'mobileLogoIconOnly', 'mobileLogoUrl', 'mobileTitle',
            'idCardShowLogo', 'idCardShowTitle', 'idCardShowBranch', 'idCardShowContact', 'idCardShowQr', 'idCardLogoIconOnly',
            'idCardLogoUrl', 'idCardTitle', 'idCardFooterNote',
            'idCardContactPhone', 'idCardContactEmail',
            'beltExamEnabled', 'belt_exam_active', 'beltExamLimit', 'beltExamExpiry',
            'newAdmissionEnabled', 'new_admission_active',
            'googleOAuthEnabled', 'googleClientId', 'googleClientSecret', 'googleClientSecretClear',
            'smtp',
            'businessCategory', 'terminologyJson', 'enabledModules', 'currency', 'timezone', 'locale',
            'mainBannerConfig', 'instagramGalleryConfig'
        ];
        $feeConfigKeys = ['regFee', 'monthlyFee', 'monthly_fee', 'quarterlyFee', 'halfYearlyFee', 'uniformFee'];
        foreach (array_keys($body) as $k) {
            if (in_array($k, $feeConfigKeys, true)) {
                jsonError('403 Forbidden. Fee management is not available for this account.', 403);
            }
            if (!in_array($k, $allowedRootKeys, true)) {
                jsonError("Unsupported configuration key: {$k}.");
            }
        }
        $existingMap = oxyfitLoadConfigMap($db);
        $san = oxyfitSanitizeConfigUpdates($body, $existingMap, true);
        if (!empty($san['errors'])) {
            jsonError(implode(' ', $san['errors']), 422);
        }
        if (empty($san['updates'])) {
            jsonError('No valid configuration values were provided.', 422);
        }
        dbRunInTransaction(function (PDO $tx) use ($san, $body, $replacePrefix) {
            $stmt = $tx->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)");
            foreach ($san['updates'] as $k => $v) {
                $stmt->execute([$k, (string)$v]);
            }
            // Keep institution legacy/fallback branding columns aligned with root global values
            if (isset($san['updates']['appTitle']) || isset($san['updates']['appSubtitle']) || isset($san['updates']['logoUrl']) || isset($san['updates']['receiptHeader']) || isset($san['updates']['receiptFooter']) || isset($san['updates']['whatsappSignature']) || isset($san['updates']['primaryColor'])) {
                $sets = [];
                $params = [];
                $colMap = [
                    'appTitle' => 'appTitle', 'appSubtitle' => 'appSubtitle', 'logoUrl' => 'logoUrl',
                    'primaryColor' => 'primaryColor', 'receiptHeader' => 'receiptHeader',
                    'receiptFooter' => 'receiptFooter', 'whatsappSignature' => 'whatsappSignature'
                ];
                foreach ($colMap as $key => $col) {
                    if (array_key_exists($key, $san['updates'])) {
                        $sets[] = "{$col} = ?";
                        $params[] = (string)$san['updates'][$key];
                    }
                }
                if (!empty($sets)) {
                    $sets[] = "updatedAt = ?";
                    $params[] = date('c');
                    $params[] = 'inst_default';
                    $tx->prepare("UPDATE institutions SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
                }
            }
            if (isset($san['updates']['beltExamEnabled'])) {
                $isEn = ($san['updates']['beltExamEnabled'] === 'true');
                $tx->prepare("UPDATE institutions SET beltExamEnabled = ?, updatedAt = ? WHERE id = 'inst_default'")->execute([$isEn ? 1 : 0, date('c')]);
            }
        });
        $changedKeys = array_keys($san['updates']);
        logAudit('settings', 'config_updated', 'config', 'system', 'Root User updated global system configuration.', $changedKeys, $user);
        jsonResponse([
            'success' => true,
            'updatedKeys' => $changedKeys,
            'message' => 'Global configuration updated successfully.'
        ]);
    }

    // 12b. Branding Asset Upload (Root only) — persists logo / icon / background images to uploads/branding
    if ($path === '/admin/branding/upload' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        $kind = strtolower(trim((string)($body['kind'] ?? '')));
        $allowedKinds = ['logo', 'favicon', 'appicon', 'loginbackground', 'sidebarlogo', 'loginlogo', 'mobilelogo', 'idcardlogo', 'mainbanner'];
        if (!in_array($kind, $allowedKinds, true)) {
            jsonError('Unsupported branding asset type.', 422);
        }
        $dataUri = $body['dataUri'] ?? ($body['file'] ?? ($body['data'] ?? ''));
        if (!is_string($dataUri) || trim($dataUri) === '') {
            jsonError('No image data was provided.', 422);
        }
        // Reject remote URLs here: URL entries are saved through the branding config fields directly.
        if (preg_match('/^https?:\/\//i', trim($dataUri))) {
            jsonError('Please enter remote URLs in the URL field instead of uploading them.', 422);
        }
        $allowedImageMimes = ['image/jpeg', 'image/png', 'image/webp'];
        $val = validateUploadedFileData($dataUri, 5242880, $allowedImageMimes);
        if (empty($val['valid'])) {
            jsonError($val['error'] ?? 'Invalid image file.', 422);
        }
        if (!preg_match('/^data:([a-zA-Z0-9\/+.-]+);base64,(.+)$/s', $dataUri, $m)) {
            jsonError('Invalid image file format.', 422);
        }
        $mime = strtolower($m[1]);
        $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $ext = $extMap[$mime] ?? '';
        if ($ext === '') {
            jsonError('Unsupported image type.', 422);
        }
        $decoded = base64_decode($m[2], true);
        if ($decoded === false || $decoded === '') {
            jsonError('Unable to decode the uploaded image.', 422);
        }
        $relDir = 'uploads/branding';
        $absDir = dirname(__DIR__, 2) . '/' . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            jsonError('Server could not create the branding uploads directory. Check uploads/ permissions.', 500);
        }
        if (!is_writable($absDir)) {
            jsonError('Branding uploads directory is not writable. Check uploads/branding permissions.', 500);
        }
        $safeKind = preg_replace('/[^a-z0-9]/', '', $kind) ?: 'branding';
        $fileName = sprintf('%s-%s-%s.%s', $safeKind, date('Ymd'), bin2hex(random_bytes(8)), $ext);
        $absFile = $absDir . '/' . $fileName;
        if (@file_put_contents($absFile, $decoded) === false) {
            jsonError('Failed to save the uploaded image.', 500);
        }
        @chmod($absFile, 0644);
        $publicUrl = $relDir . '/' . $fileName;
        if (sanitizeConfigUrl($publicUrl) === '') {
            @unlink($absFile);
            jsonError('Generated asset path was rejected by URL validation.', 500);
        }
        // Track current asset per kind so previous uploads can be cleaned up when replaced.
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
            $prevStmt = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
            $prevStmt->execute(['brandingAsset_' . $kind]);
            $prevUrl = (string)$prevStmt->fetchColumn();
            if ($prevUrl !== '' && strpos($prevUrl, $relDir . '/') === 0 && $prevUrl !== $publicUrl) {
                $prevAbs = dirname(__DIR__, 2) . '/' . $prevUrl;
                $realPrev = realpath($prevAbs);
                $realDir = realpath($absDir);
                if ($realPrev !== false && $realDir !== false && strpos($realPrev, $realDir . DIRECTORY_SEPARATOR) === 0) {
                    @unlink($realPrev);
                }
            }
            $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES (?, ?)")->execute(['brandingAsset_' . $kind, $publicUrl]);
        } catch (Throwable $e) {
            // Asset bookkeeping is best-effort; upload itself succeeded.
        }
        logAudit('settings', 'branding_asset_uploaded', 'config', 'branding', "Uploaded branding asset ({$kind}).", ['kind' => $kind, 'url' => $publicUrl], $user);
        jsonResponse([
            'success' => true,
            'kind' => $kind,
            'url' => $publicUrl,
            'mime' => $mime,
            'size' => strlen($decoded),
            'message' => 'Image uploaded successfully. Save branding settings to apply it.'
        ]);
    }

    // 13. Centralised Platform Versioning & Release History (Root User Only for Release)
    if ($path === '/admin/versions') {
        if ($method === 'GET') {
            $user = requireAuth();
            $latestUpdate = getLatestReleaseUpdateInfo($db);
            $history = $db->query("SELECT * FROM version_history ORDER BY releasedAt DESC LIMIT 50")->fetchAll();
            jsonResponse([
                'success' => true,
                'currentVersion' => APP_VERSION,
                'buildId' => SERVER_BUILD_ID,
                'latestUpdate' => $latestUpdate,
                'history' => $history
            ]);
        }
        if ($method === 'POST') {
            $user = requireRoot();
            $body = getJsonBody();
            $bumpType = in_array($body['bumpType'] ?? 'patch', ['patch', 'minor', 'major'], true) ? (string)$body['bumpType'] : 'patch';
            $customVer = oxyfitSafeText(is_scalar($body['version'] ?? '') ? (string)($body['version'] ?? '') : '', 20);
            $title = oxyfitSafeText(is_scalar($body['title'] ?? '') ? (string)($body['title'] ?? '') : '', 160);
            $notes = oxyfitSafeText(is_scalar($body['notes'] ?? '') ? (string)($body['notes'] ?? '') : '', 5000);

            $current = APP_VERSION;
            $newVersion = $customVer;
            if ($newVersion === '') {
                $newVersion = incrementSemanticVersion($current, $bumpType);
            }
            if (!preg_match('/^\d+\.\d+\.\d+$/', $newVersion)) {
                jsonError('Version must follow semantic format MAJOR.MINOR.PATCH (e.g. 1.4.7).');
            }
            if ($title === '') $title = "Release v{$newVersion}";
            $points = parseReleaseBulletPoints($notes);
            if (empty($points)) {
                $points = [$title];
            }

            $verFile = __DIR__ . '/../../version.txt';
            $notesFile = __DIR__ . '/../../config/release_notes.json';
            $verDir = dirname($verFile);
            $notesDir = dirname($notesFile);
            if ((file_exists($verFile) && !is_writable($verFile)) || (!file_exists($verFile) && !is_writable($verDir))) {
                jsonError('version.txt is not writable by the web process. Fix file permissions before publishing a release.', 500);
            }
            if ((file_exists($notesFile) && !is_writable($notesFile)) || (!file_exists($notesFile) && !is_writable($notesDir))) {
                jsonError('config/release_notes.json is not writable by the web process. Fix file permissions before publishing a release.', 500);
            }
            if (@file_put_contents($verFile, $newVersion . "\n") === false) {
                jsonError('Unable to write version.txt after writability check. Check hosting permissions.', 500);
            }
            $now = date('c');
            saveReleaseNotesMetadata($newVersion, $title, $points);
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, ?, ?)";
            $db->prepare($sql)->execute([
                'ver_' . str_replace('.', '_', $newVersion),
                $newVersion,
                $title,
                implode("\n", $points),
                $user['username'],
                $now
            ]);
            logAudit('system', 'version_released', 'version', $newVersion, "Released platform version {$newVersion}: {$title}", [], $user);
            jsonResponse([
                'success' => true,
                'version' => $newVersion,
                'releaseTitle' => $title,
                'updates' => $points,
                'releasedAt' => $now,
                'message' => "Platform updated cleanly to v{$newVersion}."
            ]);
        }
    }

    // 14. Training Schedules CRUD (View by RBAC; Admin, Manager, Branch Manager & Root can modify)
    if ($path === '/schedules') {
        if ($method === 'GET') {
            $user = requirePermission('schedules', 'view');
            $instId = $user['institutionId'] ?? 'inst_default';
            $branch = trim((string)($_GET['branch'] ?? 'all'));
            $params = [];
            if (isRootUser($user)) {
                $sql = "SELECT * FROM training_schedules WHERE 1=1";
            } else {
                $sql = "SELECT * FROM training_schedules WHERE institutionId = ?";
                $params[] = $instId;
            }
            if ($branch !== '' && $branch !== 'all') {
                $sql .= " AND (branchId = 'all' OR branchId = ?)";
                $params[] = $branch;
            }
            $sql .= " ORDER BY sortOrder ASC, startTime ASC, id ASC";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            jsonResponse(['success' => true, 'schedules' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $user = requireAuth();
            $role = normalizeRoleKey($user['role'] ?? '');
            $canManage = isRootUser($user) || isTenantAdmin($role) || in_array($role, ['global_manager', 'branch_manager'], true) || hasPermission($user, 'schedules', 'manage') || hasPermission($user, 'schedules', 'edit');
            if (!$canManage) {
                jsonError('403 Forbidden. Only an Administrator or Manager can manage training schedule.', 403);
            }
            $body = getJsonBody();
            $instId = (isRootUser($user) && !empty($body['institutionId'])) ? trim((string)$body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $branchId = trim((string)($body['branchId'] ?? 'all')) ?: 'all';
            if ($branchId === 'all') {
                if (!isRootUser($user) && !isTenantAdmin($role) && $role !== 'global_manager') {
                    jsonError('403 Forbidden. Only admin/global managers can manage organisation-wide schedules.', 403);
                }
            } else {
                assertBranchAccess($user, $branchId, $instId);
            }
            $dayOfWeek = trim((string)($body['dayOfWeek'] ?? ''));
            $sessionTitle = trim((string)($body['sessionTitle'] ?? ''));
            $startTime = trim((string)($body['startTime'] ?? '17:30'));
            $endTime = trim((string)($body['endTime'] ?? '19:00'));
            if ($dayOfWeek === '' || $sessionTitle === '') {
                jsonError('Day of week and session title are required.');
            }
            $dayOrder = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
            $sortOrder = (int)($body['sortOrder'] ?? ($dayOrder[strtolower($dayOfWeek)] ?? 10));
            $reqId = trim((string)($body['id'] ?? ''));
            $existingSch = null;
            if ($reqId !== '') {
                $chkSch = $db->prepare("SELECT * FROM training_schedules WHERE id = ? LIMIT 1");
                $chkSch->execute([$reqId]);
                $existingSch = $chkSch->fetch() ?: null;
                if ($existingSch && $existingSch['institutionId'] !== $instId && !isRootUser($user)) {
                    jsonError('403 Forbidden. Cross-tenant schedule modification denied.', 403);
                }
                if ($existingSch && !empty($existingSch['branchId']) && $existingSch['branchId'] !== 'all') {
                    assertBranchAccess($user, $existingSch['branchId'], $existingSch['institutionId']);
                }
            }
            $id = $existingSch ? (string)$existingSch['id'] : generateUuid('sch');
            $now = date('c');
            $params = [
                $instId, $branchId, $dayOfWeek, $startTime, $endTime,
                $sessionTitle, trim((string)($body['programFocus'] ?? '')),
                trim((string)($body['instructorName'] ?? '')),
                isset($body['isActive']) ? (!empty($body['isActive']) ? 1 : 0) : 1,
                $sortOrder, $user['username'], $now
            ];
            if ($existingSch) {
                $db->prepare("UPDATE training_schedules SET institutionId = ?, branchId = ?, dayOfWeek = ?, startTime = ?, endTime = ?, sessionTitle = ?, programFocus = ?, instructorName = ?, isActive = ?, sortOrder = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
                    ->execute(array_merge($params, [$id]));
            } else {
                $db->prepare("INSERT INTO training_schedules (institutionId, branchId, dayOfWeek, startTime, endTime, sessionTitle, programFocus, instructorName, isActive, sortOrder, updatedBy, updatedAt, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute(array_merge($params, [$id]));
            }
            logAudit('schedules', 'schedule_saved', 'training_schedule', $id, "Saved schedule '{$sessionTitle}' ({$dayOfWeek} {$startTime}-{$endTime}).", [], $user, $instId, $branchId === 'all' ? 'HQ' : $branchId);
            $sStmt = $db->prepare("SELECT * FROM training_schedules WHERE institutionId = ? ORDER BY sortOrder ASC, startTime ASC, id ASC");
            $sStmt->execute([$instId]);
            jsonResponse(['success' => true, 'id' => $id, 'schedules' => $sStmt->fetchAll(), 'message' => 'Training schedule updated cleanly.']);
        }
        if ($method === 'DELETE') {
            $user = requireAuth();
            $role = normalizeRoleKey($user['role'] ?? '');
            $canDel = isRootUser($user) || isTenantAdmin($role) || in_array($role, ['global_manager', 'branch_manager'], true) || hasPermission($user, 'schedules', 'delete') || hasPermission($user, 'schedules', 'manage');
            if (!$canDel) {
                jsonError('403 Forbidden. Permission required to remove schedule.', 403);
            }
            $id = trim((string)($_GET['id'] ?? ''));
            if ($id === '') jsonError('Schedule ID is required.');
            $stmt = $db->prepare("SELECT * FROM training_schedules WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) jsonError('Schedule slot not found.', 404);
            if (!isRootUser($user) && $row['institutionId'] !== ($user['institutionId'] ?? 'inst_default')) {
                jsonError('403 Forbidden.', 403);
            }
            $db->prepare("DELETE FROM training_schedules WHERE id = ?")->execute([$id]);
            logAudit('schedules', 'schedule_deleted', 'training_schedule', $id, "Deleted training schedule slot {$id}.", [], $user);
            jsonResponse(['success' => true, 'message' => 'Schedule slot deleted.']);
        }
    }

    // 15. Root Ecosystem ID Format Variables Config
    // Business category catalog + apply (Root / Tenant Admin)
    if ($path === '/admin/business-categories' && $method === 'GET') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'settings', 'configure')) {
            jsonError('403 Forbidden.', 403);
        }
        require_once __DIR__ . '/../../includes/business_categories.php';
        $instId = $user['institutionId'] ?? 'inst_default';
        $row = $db->prepare("SELECT businessCategory, terminologyJson, enabledModulesJson, currency, timezone, locale, domain FROM institutions WHERE id = ? LIMIT 1");
        $row->execute([$instId]);
        $inst = $row->fetch(PDO::FETCH_ASSOC) ?: [];
        jsonResponse([
            'success' => true,
            'categories' => array_values(getBusinessCategoryCatalog()),
            'current' => [
                'businessCategory' => normalizeBusinessCategoryId($inst['businessCategory'] ?? 'martial_arts'),
                'terminology' => resolveInstitutionTerminology($inst, []),
                'enabledModules' => resolveInstitutionEnabledModules($inst, []),
                'currency' => $inst['currency'] ?? 'INR',
                'timezone' => $inst['timezone'] ?? 'Asia/Kolkata',
                'locale' => $inst['locale'] ?? 'en-IN',
                'domain' => $inst['domain'] ?? ''
            ]
        ]);
    }

    if ($path === '/admin/business-category' && $method === 'POST') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'settings', 'configure')) {
            jsonError('403 Forbidden. Admin role required to change business category.', 403);
        }
        require_once __DIR__ . '/../../includes/business_categories.php';
        $body = getJsonBody();
        $instId = isRootUser($user) && !empty($body['institutionId'])
            ? trim((string)$body['institutionId'])
            : ($user['institutionId'] ?? 'inst_default');
        $categoryId = normalizeBusinessCategoryId($body['businessCategory'] ?? ($body['category'] ?? ''));
        $overrides = [];
        if (!empty($body['terminology']) && is_array($body['terminology'])) {
            $overrides['terminology'] = $body['terminology'];
        }
        if (!empty($body['modules']) && is_array($body['modules'])) {
            $overrides['modules'] = $body['modules'];
        }
        $result = applyBusinessCategoryToInstitution($db, $instId, $categoryId, $overrides);
        if (!empty($body['currency'])) {
            $db->prepare("UPDATE institutions SET currency = ? WHERE id = ?")->execute([oxyfitSafeText($body['currency'], 10), $instId]);
            $result['currency'] = oxyfitSafeText($body['currency'], 10);
        }
        if (!empty($body['timezone'])) {
            $db->prepare("UPDATE institutions SET timezone = ? WHERE id = ?")->execute([oxyfitSafeText($body['timezone'], 64), $instId]);
            $result['timezone'] = oxyfitSafeText($body['timezone'], 64);
        }
        if (!empty($body['locale'])) {
            $db->prepare("UPDATE institutions SET locale = ? WHERE id = ?")->execute([oxyfitSafeText($body['locale'], 20), $instId]);
            $result['locale'] = oxyfitSafeText($body['locale'], 20);
        }
        if (array_key_exists('domain', $body)) {
            $domain = strtolower(trim((string)$body['domain']));
            $domain = preg_replace('#^https?://#', '', $domain);
            $domain = rtrim(explode('/', $domain)[0], '.');
            $domain = explode(':', $domain)[0];
            if ($domain !== '' && !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain) && $domain !== 'localhost') {
                jsonError('Custom domain must be a valid hostname (e.g. club.example.com).', 400);
            }
            $db->prepare("UPDATE institutions SET domain = ? WHERE id = ?")->execute([$domain !== '' ? $domain : null, $instId]);
            $result['domain'] = $domain;
        }
        logAudit('settings', 'business_category_updated', 'institution', $instId, "Business category set to {$categoryId}.", $result, $user, $instId);
        jsonResponse(['success' => true, 'message' => 'Business category applied. Modules and terminology updated.', 'result' => $result]);
    }

    if ($path === '/admin/id-formats') {
        if ($method === 'GET') {
            $user = requirePermission('settings', 'view');
            $cfg = getEcosystemIdConfig($db);
            $previews = [];
            foreach (array_keys($cfg['entities']) as $k) {
                $previews[$k] = generateFormattedEcosystemId($db, $k, 'HQ', $user['institutionId'] ?? 'inst_default');
            }
            jsonResponse(['success' => true, 'idFormats' => $cfg, 'previews' => $previews]);
        }
        if ($method === 'POST') {
            $user = requireRoot();
            $body = getJsonBody();
            $saved = saveEcosystemIdConfig($db, $body);
            $previews = [];
            foreach (array_keys($saved['entities']) as $k) {
                $previews[$k] = generateFormattedEcosystemId($db, $k, 'HQ', 'inst_default');
            }
            logAudit('settings', 'id_formats_updated', 'config', 'id_format_config', 'Root updated ecosystem ID format variables.', $saved, $user);
            jsonResponse(['success' => true, 'idFormats' => $saved, 'previews' => $previews, 'message' => 'Ecosystem ID format variables saved globally.']);
        }
    }

    return false;
}

<?php
// OxyFit - Authentication, Granular RBAC & Multi-Tenant Branch Isolation Middleware

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

function isRootUser($roleOrUser) {
    if (is_array($roleOrUser)) {
        $uname = strtolower(trim((string)($roleOrUser['username'] ?? '')));
        $r = strtolower(trim((string)($roleOrUser['role'] ?? '')));
        return $uname === 'root' || $r === 'root' || $r === 'super_admin';
    }
    $r = strtolower(trim((string)$roleOrUser));
    return $r === 'root' || $r === 'super_admin';
}

function isSuperAdminRole($roleOrUser) {
    return isRootUser($roleOrUser);
}

function isTenantAdmin($role) {
    $r = strtolower(trim((string)$role));
    return $r === 'admin' || $r === 'tenant_admin';
}

function isMemberPortalRole($role) {
    $r = strtolower(trim((string)$role));
    return in_array($r, ['member', 'student', 'candidate'], true);
}

function isReservedCoreUsername($username) {
    return in_array(strtolower(trim((string)$username)), ['root', 'admin'], true);
}

function nonRootUsersWhere($user, $alias = '') {
    if (isRootUser($user)) {
        return '';
    }
    $p = $alias ? "{$alias}." : '';
    return " AND LOWER({$p}username) != 'root' AND LOWER({$p}role) NOT IN ('root', 'super_admin')";
}

function visibleLogsWhere($user, $alias = '') {
    if (isRootUser($user)) {
        return '';
    }
    $p = $alias ? "{$alias}." : '';
    return " AND COALESCE({$p}isPrivateRoot, 0) = 0 AND LOWER(COALESCE({$p}actorUsername, '')) != 'root' AND LOWER(COALESCE({$p}actorRole, '')) NOT IN ('root', 'super_admin')";
}

function visibleActivityWhere($user, $alias = '') {
    if (isRootUser($user)) {
        return '';
    }
    $p = $alias ? "{$alias}." : '';
    return " AND COALESCE({$p}isPrivateRoot, 0) = 0 AND LOWER(COALESCE({$p}user, '')) != 'root'";
}

function getUserBranchIds(PDO $db, array $userRow) {
    $role = strtolower((string)($userRow['role'] ?? 'receptionist'));
    $instId = $userRow['institutionId'] ?? 'inst_default';

    // Root Users and Tenant Administrators can access all branches within their tenant scope
    if (isRootUser($role) || isTenantAdmin($role)) {
        try {
            $bStmt = $db->prepare("SELECT code, id FROM branches WHERE institutionId = ?");
            $bStmt->execute([$instId]);
            $all = [];
            foreach ($bStmt->fetchAll() as $b) {
                $c = $b['code'] ?: $b['id'];
                if ($c !== '' && !in_array($c, $all, true)) {
                    $all[] = $c;
                }
            }
            if (!empty($all)) return $all;
        } catch (Throwable $e) {}
    }

    $branches = [];
    if (!empty($userRow['branchId'])) {
        $branches[] = $userRow['branchId'];
    }
    if (!empty($userRow['branchIdsJson'])) {
        $decoded = json_decode($userRow['branchIdsJson'], true);
        if (is_array($decoded)) {
            foreach ($decoded as $b) {
                if ($b !== '' && !in_array($b, $branches, true)) {
                    $branches[] = $b;
                }
            }
        }
    }
    try {
        $stmt = $db->prepare("SELECT branchId FROM user_branches WHERE userId = ?");
        $stmt->execute([$userRow['id']]);
        foreach ($stmt->fetchAll() as $r) {
            if (!empty($r['branchId']) && !in_array($r['branchId'], $branches, true)) {
                $branches[] = $r['branchId'];
            }
        }
    } catch (Throwable $e) {}
    return empty($branches) ? ['HQ'] : $branches;
}

function getGlobalRbacMatrix(PDO $db) {
    $matrix = [];
    try {
        $rows = $db->query("SELECT role, permissionsJson FROM rbac_policies WHERE institutionId = 'global'")->fetchAll();
        foreach ($rows as $r) {
            $decoded = json_decode($r['permissionsJson'] ?? '{}', true);
            if (is_array($decoded)) {
                $matrix[strtolower($r['role'])] = $decoded;
            }
        }
    } catch (Throwable $e) {}
    if (!empty($matrix)) return $matrix;

    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'rbac_granular_matrix'");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if ($val) {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) return $decoded;
        }
    } catch (Throwable $e) {}
    return [];
}

function clampTenantRolePermissions(array $tenantPerms, array $rootCeiling) {
    if (empty($rootCeiling)) return $tenantPerms;
    $clamped = [];
    foreach ($tenantPerms as $module => $actions) {
        if (!is_array($actions) || !isset($rootCeiling[$module]) || !is_array($rootCeiling[$module])) {
            continue;
        }
        if (in_array('*', $rootCeiling[$module], true)) {
            $clamped[$module] = array_values(array_unique($actions));
        } else {
            $allowed = array_values(array_intersect($actions, $rootCeiling[$module]));
            if (!empty($allowed)) {
                $clamped[$module] = $allowed;
            }
        }
    }
    return $clamped;
}

function getGranularRbacMatrix(PDO $db, $institutionId = 'global') {
    $global = getGlobalRbacMatrix($db);
    if (!$institutionId || $institutionId === 'global') {
        return $global;
    }
    $effective = $global;
    try {
        $stmt = $db->prepare("SELECT role, permissionsJson FROM rbac_policies WHERE institutionId = ?");
        $stmt->execute([$institutionId]);
        foreach ($stmt->fetchAll() as $r) {
            $roleKey = strtolower($r['role']);
            $decoded = json_decode($r['permissionsJson'] ?? '{}', true);
            if (is_array($decoded)) {
                $ceiling = $global[$roleKey] ?? [];
                $effective[$roleKey] = clampTenantRolePermissions($decoded, $ceiling);
            }
        }
    } catch (Throwable $e) {}
    return $effective;
}

function sanitizeUserDto(array $userRow, ?PDO $db = null, $activeBranchId = null, $activeInstitutionId = null) {
    $role = strtolower($userRow['role'] ?? 'receptionist');
    $branchIds = $db ? getUserBranchIds($db, $userRow) : [$userRow['branchId'] ?? 'HQ'];
    $rawPerms = is_string($userRow['permissions'] ?? null)
        ? (json_decode($userRow['permissions'], true) ?: [])
        : ($userRow['permissions'] ?? []);

    $instId = $userRow['institutionId'] ?? 'inst_default';
    if (isSuperAdminRole($role) && $activeInstitutionId) {
        $instId = $activeInstitutionId;
    }

    $resolvedBranch = $userRow['branchId'] ?? ($branchIds[0] ?? 'HQ');
    if ($activeBranchId) {
        if ($activeBranchId === 'all' && (isRootUser($role) || isTenantAdmin($role) || $role === 'manager')) {
            $resolvedBranch = 'all';
        } elseif (isRootUser($role) || isTenantAdmin($role) || in_array($activeBranchId, $branchIds, true) || in_array('*', $branchIds, true)) {
            $resolvedBranch = $activeBranchId;
        }
    }

    $matrix = $db ? getGranularRbacMatrix($db, $instId) : [];
    $roleGranular = $matrix[$role] ?? ($role === 'admin' ? ($matrix['tenant_admin'] ?? []) : []);
    $userPermsOverride = is_string($userRow['userPermissionsJson'] ?? null)
        ? (json_decode($userRow['userPermissionsJson'], true) ?: [])
        : ($userRow['userPermissionsJson'] ?? []);
    $isRoot = isRootUser($userRow);

    return [
        'id' => (string)$userRow['id'],
        'institutionId' => $instId,
        'homeInstitutionId' => $userRow['institutionId'] ?? 'inst_default',
        'isRootUser' => $isRoot,
        'isTenantAdmin' => isTenantAdmin($role),
        'isSystemReserved' => !empty($userRow['isSystemReserved']) || isReservedCoreUsername($userRow['username'] ?? ''),
        'mustChangePassword' => !empty($userRow['mustChangePassword']),
        'username' => $userRow['username'],
        'name' => $userRow['name'] ?? $userRow['username'],
        'email' => $userRow['email'] ?? '',
        'phone' => $userRow['phone'] ?? '',
        'role' => $role,
        'branchId' => $userRow['branchId'] ?? 'HQ',
        'branchIds' => $branchIds,
        'activeBranchId' => $resolvedBranch,
        'designation' => $userRow['designation'] ?? '',
        'department' => $userRow['department'] ?? '',
        'joiningDate' => $userRow['joiningDate'] ?? '',
        'avatar' => $userRow['avatar'] ?? '',
        'status' => $userRow['status'] ?? 'active',
        'staffId' => $userRow['staffId'] ?? null,
        'monthlySalary' => (float)($userRow['monthlySalary'] ?? 0),
        'permissions' => $isRoot ? ['*'] : $rawPerms,
        'userPermissions' => $isRoot ? ['*' => ['*']] : $userPermsOverride,
        'granularPermissions' => $isRoot ? ['*' => ['*']] : $roleGranular
    ];
}

function getRequestBearerToken() {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
        return trim($matches[1]);
    }
    if (!empty($_COOKIE['oxyfit_session'])) {
        return trim($_COOKIE['oxyfit_session']);
    }
    if (!empty($_SESSION['token'])) {
        return trim($_SESSION['token']);
    }
    return null;
}

function getCurrentUser() {
    $token = getRequestBearerToken();
    if (!$token) {
        return null;
    }

    $db = getDB();
    if (!$db) {
        return null;
    }

    try {
        $stmt = $db->prepare("SELECT * FROM sessions WHERE token = ?");
        $stmt->execute([$token]);
        $sessionRow = $stmt->fetch();
        if (!$sessionRow || empty($sessionRow['userJson'])) {
            return null;
        }
        if (!empty($sessionRow['expiresAt']) && strtotime($sessionRow['expiresAt']) < time()) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            return null;
        }

        $sessionUser = json_decode($sessionRow['userJson'], true);
        if (!is_array($sessionUser) || empty($sessionUser['id'])) {
            return null;
        }

        // Always re-fetch live user state from DB so role/status/permissions take effect immediately
        $uStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $uStmt->execute([$sessionUser['id']]);
        $liveUser = $uStmt->fetch();
        if (!$liveUser || in_array(strtolower((string)($liveUser['status'] ?? 'active')), ['disabled', 'retired'], true)) {
            return null;
        }

        // Sliding 15-minute idle expiration for active sessions
        $newExp = date('c', time() + (15 * 60));
        try {
            $db->prepare("UPDATE sessions SET expiresAt = ? WHERE token = ?")->execute([$newExp, $token]);
        } catch (Throwable $e) {}

        $headerBranch = isset($_SERVER['HTTP_X_BRANCH_ID']) ? trim((string)$_SERVER['HTTP_X_BRANCH_ID']) : null;
        $headerInst = isset($_SERVER['HTTP_X_INSTITUTION_ID']) ? trim((string)$_SERVER['HTTP_X_INSTITUTION_ID']) : null;
        if ($headerBranch !== null && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $headerBranch)) $headerBranch = null;
        if ($headerInst !== null && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $headerInst)) $headerInst = null;

        // Non-root users must never be able to switch institution context via spoofed headers
        $liveRole = strtolower((string)($liveUser['role'] ?? ''));
        $isPrivileged = in_array($liveRole, ['root', 'super_admin'], true);
        if (!$isPrivileged) {
            $headerInst = null;
            if ($headerBranch !== null && $headerBranch !== 'all') {
                $allowedBranches = array_map('strval', getUserBranchIds($db, $liveUser));
                if (!empty($allowedBranches) && !in_array($headerBranch, $allowedBranches, true) && $headerBranch !== (string)($liveUser['branchId'] ?? '')) {
                    $headerBranch = null;
                }
            }
            if ($headerBranch === 'all' && !in_array($liveRole, ['admin', 'tenant_admin', 'manager'], true)) {
                $headerBranch = null;
            }
        }

        $activeBranch = $headerBranch ?: ($sessionRow['activeBranchId'] ?? ($liveUser['branchId'] ?? 'HQ'));
        $activeInst = $headerInst ?: ($sessionRow['institutionId'] ?? ($liveUser['institutionId'] ?? 'inst_default'));
        if ($isPrivileged && $headerInst !== null) {
            try {
                $chk = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
                $chk->execute([$headerInst]);
                if (!$chk->fetchColumn()) $activeInst = $liveUser['institutionId'] ?? 'inst_default';
            } catch (Throwable $e) { $activeInst = $liveUser['institutionId'] ?? 'inst_default'; }
        }

        $dto = sanitizeUserDto($liveUser, $db, $activeBranch, $activeInst);
        $dto['sessionToken'] = $token;
        $dto['linkedStudentId'] = $liveUser['linkedStudentId'] ?? null;
        $_SESSION['user'] = $dto;
        return $dto;
    } catch (Throwable $e) {
        return null;
    }
}

function saveTokenInDb($token, array $userDto, $institutionId = 'inst_default', $activeBranchId = 'HQ') {
    $db = getDB();
    if (!$db) return;
    $userJson = json_encode($userDto);
    $createdAt = date('c');
    $expiresAt = date('c', time() + (15 * 60));

    $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "REPLACE INTO sessions (token, institutionId, activeBranchId, userJson, ipAddress, userAgent, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        : "INSERT OR REPLACE INTO sessions (token, institutionId, activeBranchId, userJson, ipAddress, userAgent, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";

    $db->prepare($sql)->execute([
        $token,
        $institutionId,
        $activeBranchId,
        $userJson,
        getClientIp(),
        getClientUserAgent(),
        $expiresAt,
        $createdAt
    ]);
}

function removeTokenInDb($token) {
    $db = getDB();
    if (!$db || !$token) return;
    try {
        $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
    } catch (Throwable $e) {}
}

function authenticateUser($username, $password) {
    $usernameClean = strtolower(trim((string)$username));
    $ip = getClientIp();
    $rlKey = "login:{$ip}:{$usernameClean}";

    if (isRateLimitExceeded($rlKey, 15, 300)) {
        return ['success' => false, 'error' => 'Too many failed login attempts. Please wait 5 minutes and try again.'];
    }

    $db = getDB();
    if (!$db) {
        return ['success' => false, 'error' => 'Database connection unavailable.'];
    }

    $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(username) = ? OR (email IS NOT NULL AND email != '' AND LOWER(email) = ?) LIMIT 1");
    $stmt->execute([$usernameClean, $usernameClean]);
    $user = $stmt->fetch();

    if (!$user) {
        checkRateLimit($rlKey, 15, 300);
        logAudit('auth', 'login_failed', 'user', $usernameClean, "Failed login attempt for unknown account '{$usernameClean}'.");
        return ['success' => false, 'error' => 'Invalid username or password credentials.'];
    }

    if (in_array(strtolower((string)($user['status'] ?? 'active')), ['disabled', 'retired'], true)) {
        logAudit('auth', 'login_blocked', 'user', $user['id'], "Blocked login for {$user['status']} account '{$user['username']}'.", [], $user);
        return ['success' => false, 'error' => 'Your account is currently disabled or retired. Please contact the administrator.'];
    }

    $storedPass = $user['password'] ?? '';
    $isHashed = (strpos($storedPass, '$2y$') === 0 || strpos($storedPass, '$argon2') === 0);
    $match = $isHashed ? password_verify((string)$password, $storedPass) : hash_equals((string)$storedPass, (string)$password);

    if (!$match) {
        checkRateLimit($rlKey, 15, 300);
        logAudit('auth', 'login_failed', 'user', $user['id'], "Invalid password for user '{$user['username']}'.", [], $user);
        return ['success' => false, 'error' => 'Invalid username or password credentials.'];
    }

    clearRateLimit($rlKey);

    // Upgrade legacy plaintext password to bcrypt
    if (!$isHashed) {
        $newHash = password_hash($password, PASSWORD_BCRYPT);
        $db->prepare("UPDATE users SET password = ?, updatedAt = ? WHERE id = ?")->execute([$newHash, date('c'), $user['id']]);
    }

    $db->prepare("UPDATE users SET lastLoginAt = ? WHERE id = ?")->execute([date('c'), $user['id']]);

    $initialBranch = (isRootUser($user) || isTenantAdmin($user['role'] ?? '')) ? 'all' : ($user['branchId'] ?? 'HQ');
    $dto = sanitizeUserDto($user, $db, $initialBranch, $user['institutionId'] ?? 'inst_default');
    $dto['linkedStudentId'] = $user['linkedStudentId'] ?? null;
    $token = bin2hex(random_bytes(24));
    saveTokenInDb($token, $dto, $dto['institutionId'], $dto['activeBranchId']);

    $_SESSION['user'] = $dto;
    $_SESSION['token'] = $token;
    @setcookie('oxyfit_session', $token, [
        'expires' => time() + (15 * 60),
        'path' => '/',
        'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    logAudit('auth', 'login_success', 'user', $dto['id'], "User {$dto['username']} logged in.", ['role' => $dto['role']], $dto);

    return ['success' => true, 'token' => $token, 'user' => $dto];
}

function requireRoot() {
    $user = getCurrentUser();
    if (!$user) {
        jsonError('Unauthorized. Session expired or invalid token.', 401);
    }
    if (!isRootUser($user)) {
        jsonError('403 Forbidden. Root Core Administrator privileges required.', 403);
    }
    return $user;
}

function requireAuth($allowedRoles = []) {
    $user = getCurrentUser();
    if (!$user) {
        jsonError('Unauthorized. Session expired or invalid token.', 401);
    }

    if (!empty($allowedRoles)) {
        if (isRootUser($user)) {
            return $user;
        }
        $role = strtolower((string)$user['role']);
        $effectiveAllowed = array_map('strtolower', $allowedRoles);
        if (in_array('admin', $effectiveAllowed, true) && !in_array('tenant_admin', $effectiveAllowed, true)) {
            $effectiveAllowed[] = 'tenant_admin';
        }
        if (!in_array($role, $effectiveAllowed, true)) {
            jsonError('403 Forbidden. Access denied for current user role.', 403);
        }
    }
    return $user;
}

function hasPermission(array $user, $module, $action = 'view') {
    if (isRootUser($user)) {
        return true;
    }
    $role = strtolower($user['role'] ?? 'viewer');

    // Check explicit structured user-specific permissions (userPermissionsJson)
    $uSpecific = $user['userPermissions'] ?? [];
    if (is_array($uSpecific) && isset($uSpecific[$module]) && is_array($uSpecific[$module])) {
        if (in_array('*', $uSpecific[$module], true) || in_array($action, $uSpecific[$module], true)) {
            return true;
        }
        if (array_key_exists($module, $uSpecific)) {
            return false; // explicit user override restricts actions on this module
        }
    }

    // Check explicit user permission overrides if structured in legacy field
    $userPerms = $user['permissions'] ?? [];
    if (in_array('*', $userPerms, true)) {
        return true;
    }
    if (isset($userPerms[$module]) && is_array($userPerms[$module])) {
        if (in_array('*', $userPerms[$module], true) || in_array($action, $userPerms[$module], true)) {
            return true;
        }
    }

    // Check role granular matrix (tenant-scoped clamped to root ceiling)
    $matrix = $user['granularPermissions'] ?? [];
    if (isset($matrix[$module]) && is_array($matrix[$module])) {
        return in_array('*', $matrix[$module], true) || in_array($action, $matrix[$module], true);
    }

    // Legacy module-level permissions compatibility
    if (in_array($module, $userPerms, true) && $action === 'view') {
        return true;
    }

    return false;
}

function requirePermission($module, $action = 'view') {
    $user = requireAuth();
    if (!hasPermission($user, $module, $action)) {
        logAudit('rbac', 'permission_denied', $module, '', "Denied '{$action}' on '{$module}' for {$user['username']} ({$user['role']}).", [], $user);
        jsonError("403 Forbidden. Missing permission '{$module}:{$action}'.", 403);
    }
    return $user;
}

function getScopedBranchIds(array $user, ?PDO $db = null) {
    $role = strtolower($user['role'] ?? 'viewer');
    if (isRootUser($role) || isTenantAdmin($role)) {
        return null; // Unrestricted across branches within active institution
    }
    $branchIds = $user['branchIds'] ?? [$user['branchId'] ?? 'HQ'];
    if ($role === 'manager' && in_array('*', $branchIds, true)) {
        return null;
    }
    return array_values(array_unique(array_filter($branchIds)));
}

function assertBranchAccess(array $user, $targetBranchId, $targetInstitutionId = null) {
    if ($targetInstitutionId !== null && !isSuperAdminRole($user['role']) && $targetInstitutionId !== $user['institutionId']) {
        jsonError('403 Forbidden. Cross-institution data access denied.', 403);
    }
    $allowed = getScopedBranchIds($user);
    if ($allowed !== null && $targetBranchId !== null && $targetBranchId !== '' && !in_array($targetBranchId, $allowed, true)) {
        jsonError("403 Forbidden. Access denied for branch '{$targetBranchId}'.", 403);
    }
}

function buildScopeWhere(array $user, $alias, array &$params, $requestedBranch = 'all', $branchCol = 'branchId', $instCol = 'institutionId') {
    $clauses = [];
    $prefix = $alias ? "{$alias}." : '';

    if ($instCol) {
        $clauses[] = "{$prefix}{$instCol} = ?";
        $params[] = $user['institutionId'] ?? 'inst_default';
    }

    $allowed = getScopedBranchIds($user);
    if ($branchCol) {
        if ($requestedBranch && $requestedBranch !== 'all') {
            if ($allowed !== null && !in_array($requestedBranch, $allowed, true)) {
                jsonError("403 Forbidden. Access denied for branch '{$requestedBranch}'.", 403);
            }
            $clauses[] = "{$prefix}{$branchCol} = ?";
            $params[] = $requestedBranch;
        } elseif ($allowed !== null) {
            $placeholders = implode(',', array_fill(0, count($allowed), '?'));
            $clauses[] = "{$prefix}{$branchCol} IN ({$placeholders})";
            foreach ($allowed as $b) {
                $params[] = $b;
            }
        }
    }

    return implode(' AND ', $clauses);
}

<?php
// OxyFit - Authentication, Granular RBAC & Multi-Tenant Branch Isolation Middleware

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/services/identifiers.php';
require_once __DIR__ . '/security_policy.php';
require_once __DIR__ . '/localhost_dev.php';

// Canonical OxyFit role model: 8 system roles + optional tenant custom_* roles (dynamic RBAC).
const OXYFIT_ROLES = ['root', 'admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
const OXYFIT_ASSIGNABLE_ROLES = ['admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
const OXYFIT_CUSTOM_ROLE_PATTERN = '/^custom_[a-z0-9_]{2,40}$/';

// Map legacy/removed role keys onto the canonical 8-role model so older rows keep working.
function normalizeRoleKey($role) {
    $r = strtolower(trim((string)$role));
    $map = [
        'super_admin' => 'root',
        'tenant_admin' => 'admin',
        'manager' => 'global_manager',
        'staff' => 'instructor',
        'instructur' => 'instructor',
        'branch_admin' => 'branch_manager',
        'student' => 'member',
        'candidate' => 'member',
    ];
    return $map[$r] ?? $r;
}

function isCustomRoleKey($role) {
    return (bool)preg_match(OXYFIT_CUSTOM_ROLE_PATTERN, strtolower(trim((string)$role)));
}

function isValidRoleKey($role) {
    $r = strtolower(trim((string)$role));
    if (in_array($r, OXYFIT_ROLES, true)) return true;
    return isCustomRoleKey($r);
}

function isAssignableRoleKey($role) {
    $r = strtolower(trim((string)$role));
    if (in_array($r, OXYFIT_ASSIGNABLE_ROLES, true)) return true;
    return isCustomRoleKey($r);
}

function roleDisplayLabel($role) {
    $r = normalizeRoleKey($role);
    $labels = [
        'root' => 'ROOT',
        'admin' => 'ADMIN',
        'global_manager' => 'GLOBAL MANAGER',
        'branch_manager' => 'BRANCH MANAGER',
        'receptionist' => 'RECEPTIONIST',
        'instructor' => 'INSTRUCTOR',
        'viewer' => 'VIEWER',
        'member' => 'MEMBER',
    ];
    if (isset($labels[$r])) return $labels[$r];
    if (isCustomRoleKey($r)) {
        $cached = $GLOBALS['_oxyfit_custom_role_labels'][$r] ?? null;
        if (is_string($cached) && $cached !== '') return strtoupper($cached);
        return strtoupper(str_replace('_', ' ', preg_replace('/^custom_/', '', $r)));
    }
    return strtoupper($r);
}

/**
 * Load active custom roles for an institution (and optional global scope).
 * @return array<int, array{roleKey:string,label:string,baseRole:string,institutionId:string}>
 */
function getCustomRoles(PDO $db, $institutionId = 'inst_default') {
    $instId = trim((string)$institutionId) ?: 'inst_default';
    try {
        $stmt = $db->prepare("SELECT roleKey, label, baseRole, institutionId, status FROM custom_roles WHERE status = 'active' AND (institutionId = ? OR institutionId = 'global') ORDER BY label ASC");
        $stmt->execute([$instId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    $labels = [];
    foreach ($rows as $row) {
        $key = strtolower(trim((string)($row['roleKey'] ?? '')));
        if (!isCustomRoleKey($key)) continue;
        $label = trim((string)($row['label'] ?? '')) ?: $key;
        $base = normalizeRoleKey($row['baseRole'] ?? 'viewer');
        if (!in_array($base, OXYFIT_ASSIGNABLE_ROLES, true) || $base === 'admin') $base = 'viewer';
        $out[] = [
            'roleKey' => $key,
            'label' => $label,
            'baseRole' => $base,
            'institutionId' => (string)($row['institutionId'] ?? $instId),
        ];
        $labels[$key] = $label;
    }
    $GLOBALS['_oxyfit_custom_role_labels'] = array_merge($GLOBALS['_oxyfit_custom_role_labels'] ?? [], $labels);
    return $out;
}

function getEditableRbacRoleKeys(PDO $db, $institutionId = 'inst_default', $includeAdmin = true) {
    $keys = $includeAdmin
        ? ['admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member']
        : ['global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member'];
    foreach (getCustomRoles($db, $institutionId) as $cr) {
        if (!in_array($cr['roleKey'], $keys, true)) $keys[] = $cr['roleKey'];
    }
    return $keys;
}

function isRootUser($roleOrUser) {
    if (is_array($roleOrUser)) {
        return normalizeRoleKey($roleOrUser['role'] ?? '') === 'root';
    }
    return normalizeRoleKey($roleOrUser) === 'root';
}

function isSuperAdminRole($roleOrUser) {
    return isRootUser($roleOrUser);
}

function isTenantAdmin($roleOrUser) {
    if (is_array($roleOrUser)) {
        return normalizeRoleKey($roleOrUser['role'] ?? '') === 'admin';
    }
    return normalizeRoleKey($roleOrUser) === 'admin';
}

function isMemberPortalRole($role) {
    return normalizeRoleKey($role) === 'member';
}

// Modules a member (student/candidate/end-user) may ever hold. Members are never
// granted staff/management permissions, even via legacy or per-user overrides.
const OXYFIT_MEMBER_MODULES = ['membership', 'idcards', 'payments', 'support'];

function oxyfitIsMemberAllowedModule($module) {
    return in_array(strtolower(trim((string)$module)), OXYFIT_MEMBER_MODULES, true);
}

// True when the account is a member awaiting Manager/Receptionist approval.
function oxyfitIsPendingMember($userOrRow) {
    if (!is_array($userOrRow)) return false;
    $role = normalizeRoleKey($userOrRow['role'] ?? '');
    if ($role !== 'member') return false;
    $status = strtolower(trim((string)($userOrRow['approvalStatus'] ?? 'approved')));
    if ($status === '') $status = 'approved';
    return $status === 'pending';
}

function oxyfitIsRejectedMember($userOrRow) {
    if (!is_array($userOrRow)) return false;
    $role = normalizeRoleKey($userOrRow['role'] ?? '');
    if ($role !== 'member') return false;
    $status = strtolower(trim((string)($userOrRow['approvalStatus'] ?? 'approved')));
    return $status === 'rejected';
}

/**
 * Monotonic, microsecond-precision timestamp used for approval workflow events.
 * This gives deterministic chronological ordering (portable across SQLite & MySQL)
 * even when two events occur within the same wall-clock second.
 */
function oxyfitApprovalTimestamp() {
    $t = microtime(true);
    $sec = (int)floor($t);
    $usec = (int)round(($t - $sec) * 1000000);
    if ($usec >= 1000000) { $sec++; $usec = 0; }
    return date('Y-m-d\TH:i:s', $sec) . sprintf('.%06d', $usec) . date('P', $sec);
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

// True for the single protected Root account or an account carrying the Admin role.
function isProtectedPrivilegedAccount($userOrRow) {
    if (is_array($userOrRow)) {
        $uname = strtolower(trim((string)($userOrRow['username'] ?? '')));
        $r = normalizeRoleKey($userOrRow['role'] ?? '');
        return $uname === 'root' || $r === 'root' || $r === 'admin' || $uname === 'admin';
    }
    $r = normalizeRoleKey($userOrRow);
    return $r === 'root' || $r === 'admin';
}

// ---- One-time password reset tokens (stored hashed; never persisted in plaintext) ----
function passwordResetTokenHash($token) {
    return hash('sha256', trim((string)$token));
}

function isPlaceholderEmail($email) {
    $e = strtolower(trim((string)$email));
    if ($e === '' || !filter_var($e, FILTER_VALIDATE_EMAIL)) return true;
    return (bool)preg_match('/@(oxyfit\.app|oxyfit\.org|oxyfit\.local|example\.com|example\.org|localhost)$/i', $e);
}

// Create a single-use reset token for a user; invalidates any previously issued unused tokens.
function createPasswordResetToken(PDO $db, array $target, string $requestedBy = 'root', int $ttlSeconds = 3600) {
    try {
        $db->prepare("UPDATE password_resets SET usedAt = ? WHERE userId = ? AND usedAt IS NULL")
           ->execute([date('c'), $target['id']]);
    } catch (Throwable $e) {}
    $token = bin2hex(random_bytes(32));
    $id = generateUuid('pwr');
    $now = date('c');
    $expiresAt = date('c', time() + $ttlSeconds);
    $db->prepare("INSERT INTO password_resets (id, userId, institutionId, tokenHash, expiresAt, usedAt, requestedBy, createdAt) VALUES (?, ?, ?, ?, ?, NULL, ?, ?)")
       ->execute([$id, $target['id'], $target['institutionId'] ?? 'inst_default', passwordResetTokenHash($token), $expiresAt, $requestedBy, $now]);
    return ['id' => $id, 'token' => $token, 'expiresAt' => $expiresAt];
}

// Look up an active (unused, unexpired) reset token row joined with the target user.
function findPasswordResetByToken(PDO $db, $token) {
    $raw = trim((string)$token);
    if ($raw === '' || !preg_match('/^[a-f0-9]{32,128}$/i', $raw)) return null;
    $stmt = $db->prepare("SELECT * FROM password_resets WHERE tokenHash = ? LIMIT 1");
    $stmt->execute([passwordResetTokenHash($raw)]);
    $row = $stmt->fetch();
    if (!$row) return null;
    if (!empty($row['usedAt'])) return null;
    if (strtotime((string)$row['expiresAt']) < time()) return null;
    return $row;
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

/**
 * Resolve a branch identifier (either branch `id` or `code`) to all known
 * identifiers for that branch within an institution. Legacy imports can create
 * rows where `id !== code`, while the UI historically mixed both forms.
 */
function oxyfitExpandBranchIdentifiers(PDO $db, $institutionId, array $identifiers) {
    $out = [];
    $clean = [];
    foreach ($identifiers as $v) {
        $v = trim((string)$v);
        if ($v === '' || $v === '*' || $v === 'all') continue;
        if (!in_array($v, $clean, true)) $clean[] = $v;
    }
    if (empty($clean)) return $out;
    try {
        $ph = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $db->prepare("SELECT id, code FROM branches WHERE institutionId = ? AND (id IN ({$ph}) OR code IN ({$ph}))");
        $stmt->execute(array_merge([(string)$institutionId], $clean, $clean));
        foreach ($stmt->fetchAll() as $b) {
            foreach ([$b['code'] ?? '', $b['id'] ?? ''] as $alias) {
                $alias = trim((string)$alias);
                if ($alias !== '' && !in_array($alias, $out, true)) $out[] = $alias;
            }
        }
    } catch (Throwable $e) {}
    return $out;
}

/**
 * Canonical branch identifier used for storage/filtering: prefer `code`,
 * falling back to `id`, then to the original input if no branch row exists.
 */
function oxyfitCanonicalBranchCode(PDO $db, $institutionId, $identifier) {
    $identifier = trim((string)$identifier);
    if ($identifier === '' || $identifier === 'all' || $identifier === '*') return $identifier;
    try {
        $stmt = $db->prepare("SELECT id, code FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) ORDER BY CASE WHEN code = ? THEN 0 ELSE 1 END LIMIT 1");
        $stmt->execute([(string)$institutionId, $identifier, $identifier, $identifier]);
        $row = $stmt->fetch();
        if ($row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') return $code;
            $id = trim((string)($row['id'] ?? ''));
            if ($id !== '') return $id;
        }
    } catch (Throwable $e) {}
    return $identifier;
}

/**
 * All identifiers (id + code forms) a user is permitted to access.
 */
function oxyfitBranchAliasesForUser(PDO $db, array $user) {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $raw = $user['branchIds'] ?? [$user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)];
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [$raw];
    }
    if (!is_array($raw)) $raw = [];
    if (in_array('*', $raw, true)) return ['*'];
    $raw = array_values(array_unique(array_filter(array_map(static fn($v) => trim((string)$v), $raw), static fn($v) => $v !== '')));
    if (empty($raw)) $raw = [oxyfitResolveDefaultBranchId($db, $instId)];

    static $cache = [];
    $key = $instId . '|' . implode(',', $raw);
    if (isset($cache[$key])) return $cache[$key];

    $expanded = $raw;
    foreach (oxyfitExpandBranchIdentifiers($db, $instId, $raw) as $v) {
        if (!in_array($v, $expanded, true)) $expanded[] = $v;
    }
    return $cache[$key] = $expanded;
}

function getUserBranchIds(PDO $db, array $userRow) {
    $role = normalizeRoleKey($userRow['role'] ?? 'receptionist');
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
    if (empty($branches)) return ['HQ'];

    // Normalise legacy identifiers (branch ids) to canonical branch codes.
    $canonical = [];
    foreach ($branches as $b) {
        $c = oxyfitCanonicalBranchCode($db, $instId, $b);
        if ($c !== '' && !in_array($c, $canonical, true)) $canonical[] = $c;
    }
    return empty($canonical) ? $branches : $canonical;
}

function getGlobalRbacMatrix(PDO $db) {
    $matrix = [];
    $exact = [];
    try {
        $rows = $db->query("SELECT role, permissionsJson FROM rbac_policies WHERE institutionId = 'global' ORDER BY role ASC")->fetchAll();
        foreach ($rows as $r) {
            $decoded = json_decode($r['permissionsJson'] ?? '{}', true);
            if (!is_array($decoded)) continue;
            $raw = strtolower(trim((string)($r['role'] ?? '')));
            $key = normalizeRoleKey($raw);
            // Canonical role rows always win over legacy aliases that normalise to the same key.
            if (isset($exact[$key]) && $raw !== $key) continue;
            $matrix[$key] = $decoded;
            if ($raw === $key) $exact[$key] = true;
        }
    } catch (Throwable $e) {}
    if (!empty($matrix)) {
        $normalized = [];
        foreach ($matrix as $k => $v) {
            $nk = normalizeRoleKey($k);
            if (isValidRoleKey($nk)) $normalized[$nk] = $v;
        }
        if (!empty($normalized)) return $normalized;
    }

    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'rbac_granular_matrix'");
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if ($val) {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) {
                $normalized = [];
                foreach ($decoded as $k => $v) {
                    $nk = normalizeRoleKey($k);
                    if (isValidRoleKey($nk) && is_array($v)) $normalized[$nk] = $v;
                }
                return $normalized;
            }
        }
    } catch (Throwable $e) {}
    return [];
}

function oxyfit_sanitize_permission_map($perms) {
    if (!is_array($perms)) return [];
    $out = [];
    foreach ($perms as $module => $actions) {
        if (!is_string($module) || !preg_match('/^[a-z0-9_]{1,64}$/', $module)) continue;
        if (!is_array($actions)) continue;
        $clean = [];
        foreach ($actions as $act) {
            if (!is_string($act)) continue;
            $act = strtolower(trim($act));
            if ($act === '' || $act === '*') continue;
            if (!preg_match('/^[a-z0-9_:\-]{1,64}$/', $act)) continue;
            if (!in_array($act, $clean, true)) $clean[] = $act;
        }
        if (!empty($clean)) $out[$module] = $clean;
    }
    return $out;
}

/**
 * Clamp a permission map to actions the acting user is themselves allowed to hold.
 * Used to prevent privilege escalation when managing user overrides or roles.
 */
function oxyfitFilterPermissionMapForCaller(array $perms, array $caller): array {
    if (isRootUser($caller)) {
        return oxyfit_sanitize_permission_map($perms);
    }
    $clean = oxyfit_sanitize_permission_map($perms);
    $out = [];
    foreach ($clean as $module => $actions) {
        $allowed = [];
        foreach ($actions as $act) {
            if (hasPermission($caller, $module, $act)) {
                $allowed[] = $act;
            }
        }
        if (!empty($allowed)) $out[$module] = $allowed;
    }
    return $out;
}

function clampTenantRolePermissions(array $tenantPerms, array $rootCeiling) {
    // A tenant role with no root-granted ceiling gets no permissions at all.
    if (empty($rootCeiling)) return [];
    $tenantPerms = oxyfit_sanitize_permission_map($tenantPerms);
    $clamped = [];
    // Root ceiling may be the flat wildcard form ['*'] -> allow tenant explicit actions.
    if (in_array('*', $rootCeiling, true)) {
        return $tenantPerms;
    }
    foreach ($tenantPerms as $module => $actions) {
        if (!isset($rootCeiling[$module]) || !is_array($rootCeiling[$module])) continue;
        $ceilingActions = oxyfit_sanitize_permission_map([$module => $rootCeiling[$module]])[$module] ?? [];
        if (in_array('*', $rootCeiling[$module], true)) {
            $clamped[$module] = array_values(array_unique($actions));
            continue;
        }
        $allowed = array_values(array_intersect($actions, $ceilingActions));
        if (!empty($allowed)) $clamped[$module] = $allowed;
    }
    return $clamped;
}

function getGranularRbacMatrix(PDO $db, $institutionId = 'global') {
    $global = getGlobalRbacMatrix($db);
    if (!$institutionId || $institutionId === 'global') {
        return $global;
    }
    $effective = $global;
    // Ensure custom roles appear in the effective matrix even before first toggle.
    foreach (getCustomRoles($db, $institutionId) as $cr) {
        $key = $cr['roleKey'];
        if (!isset($effective[$key])) {
            $base = $cr['baseRole'] ?? 'viewer';
            $effective[$key] = $global[$base] ?? [];
        }
    }
    try {
        $stmt = $db->prepare("SELECT role, permissionsJson FROM rbac_policies WHERE institutionId = ?");
        $stmt->execute([$institutionId]);
        foreach ($stmt->fetchAll() as $r) {
            $roleKey = normalizeRoleKey($r['role']);
            if (!isValidRoleKey($roleKey)) continue;
            $decoded = json_decode($r['permissionsJson'] ?? '{}', true);
            if (is_array($decoded)) {
                // Custom roles inherit ceiling from their base system role; system roles use self ceiling.
                $ceiling = $global[$roleKey] ?? [];
                if (isCustomRoleKey($roleKey)) {
                    $base = 'viewer';
                    foreach (getCustomRoles($db, $institutionId) as $cr) {
                        if ($cr['roleKey'] === $roleKey) { $base = $cr['baseRole']; break; }
                    }
                    $ceiling = $global[$base] ?? $global['admin'] ?? [];
                }
                $effective[$roleKey] = clampTenantRolePermissions($decoded, $ceiling);
            }
        }
    } catch (Throwable $e) {}
    return $effective;
}

function sanitizeUserDto(array $userRow, ?PDO $db = null, $activeBranchId = null, $activeInstitutionId = null) {
    $role = normalizeRoleKey($userRow['role'] ?? 'receptionist');
    if (!isValidRoleKey($role)) $role = 'viewer';
    $instId = $userRow['institutionId'] ?? 'inst_default';
    if (isSuperAdminRole($role) && $activeInstitutionId) {
        $instId = $activeInstitutionId;
    }
    $branchIds = $db ? getUserBranchIds($db, $userRow) : [$userRow['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)];
    $rawPerms = is_string($userRow['permissions'] ?? null)
        ? (json_decode($userRow['permissions'], true) ?: [])
        : ($userRow['permissions'] ?? []);

    $resolvedBranch = $db
        ? oxyfitCanonicalBranchCode($db, $instId, $userRow['branchId'] ?? ($branchIds[0] ?? oxyfitResolveDefaultBranchId($db, $instId)))
        : ($userRow['branchId'] ?? ($branchIds[0] ?? oxyfitResolveDefaultBranchId($db, $instId)));
    if ($activeBranchId) {
        $activeCanonical = ($activeBranchId === 'all' || $activeBranchId === '*')
            ? $activeBranchId
            : ($db ? oxyfitCanonicalBranchCode($db, $instId, $activeBranchId) : $activeBranchId);
        if ($activeBranchId === 'all') {
            // 'all' means "all branches permitted to this user"; only admin/global_manager
            // (or users explicitly granted '*') may hold the sentinel.
            if (isRootUser($role) || isTenantAdmin($role) || $role === 'global_manager' || in_array('*', $branchIds, true)) {
                $resolvedBranch = 'all';
            }
        } elseif (isRootUser($role) || isTenantAdmin($role) || in_array($activeCanonical, $branchIds, true) || in_array($activeBranchId, $branchIds, true) || in_array('*', $branchIds, true)) {
            $resolvedBranch = $activeCanonical;
        }
    }

    $matrix = $db ? getGranularRbacMatrix($db, $instId) : [];
    $roleGranular = $matrix[$role] ?? ($role === 'admin' ? ($matrix['admin'] ?? []) : []);
    $userPermsOverride = is_string($userRow['userPermissionsJson'] ?? null)
        ? (json_decode($userRow['userPermissionsJson'], true) ?: [])
        : ($userRow['userPermissionsJson'] ?? []);
    $isRoot = isRootUser($userRow);
    if (!$isRoot) {
        if (!is_array($rawPerms)) $rawPerms = [];
        $isAssocPerms = !array_is_list($rawPerms);
        if ($isAssocPerms) {
            $rawPerms = oxyfit_sanitize_permission_map($rawPerms);
        } else {
            $rawPerms = array_values(array_filter($rawPerms, function ($p) {
                return is_string($p) && $p !== '*' && preg_match('/^[a-z0-9_]{1,64}$/', $p);
            }));
        }
        $userPermsOverride = oxyfit_sanitize_permission_map($userPermsOverride);
        if ($role === 'member') {
            // Members can only ever hold member portal modules.
            $rawPerms = array_values(array_intersect($rawPerms, OXYFIT_MEMBER_MODULES));
            $safeOverride = [];
            foreach ($userPermsOverride as $m => $acts) {
                if (oxyfitIsMemberAllowedModule($m)) $safeOverride[$m] = $acts;
            }
            $userPermsOverride = $safeOverride;
        }
    }

    $approvalStatus = strtolower(trim((string)($userRow['approvalStatus'] ?? 'approved')));
    if ($approvalStatus === '') $approvalStatus = 'approved';
    $isMemberRole = $role === 'member';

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
        'roleLabel' => roleDisplayLabel($role),
        'branchId' => $db ? oxyfitCanonicalBranchCode($db, (string)($userRow['institutionId'] ?? 'inst_default'), $userRow['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : ($userRow['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)),
        'branchIds' => $branchIds,
        'activeBranchId' => $resolvedBranch,
        'designation' => $userRow['designation'] ?? '',
        'department' => $userRow['department'] ?? '',
        'joiningDate' => $userRow['joiningDate'] ?? '',
        'avatar' => $userRow['avatar'] ?? '',
        'status' => $userRow['status'] ?? 'active',
        'approvalStatus' => $isMemberRole ? $approvalStatus : 'approved',
        'isPendingApproval' => $isMemberRole && $approvalStatus === 'pending',
        'isRejectedApproval' => $isMemberRole && $approvalStatus === 'rejected',
        'approvedBy' => $userRow['approvedBy'] ?? null,
        'approvedAt' => $userRow['approvedAt'] ?? null,
        'rejectedBy' => $userRow['rejectedBy'] ?? null,
        'rejectedAt' => $userRow['rejectedAt'] ?? null,
        'rejectionReason' => $userRow['rejectionReason'] ?? null,
        'isMember' => $isMemberRole,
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

if (!defined('OXYFIT_SESSION_IDLE_SECONDS')) define('OXYFIT_SESSION_IDLE_SECONDS', 15 * 60);
if (!defined('OXYFIT_SESSION_MAX_SECONDS')) define('OXYFIT_SESSION_MAX_SECONDS', 12 * 60 * 60);

/**
 * Record why a session could not be authenticated so the login page can show an
 * accurate message (inactivity expiry vs. max lifetime vs. invalidated session).
 */
function oxyfitAuthNoticeReasons() {
    return ['inactivity', 'expired', 'invalid', 'forced_signout', 'tenant_mismatch'];
}
function oxyfitSetAuthNotice($reason) {
    $reason = strtolower(trim((string)$reason));
    if (!in_array($reason, oxyfitAuthNoticeReasons(), true)) return;
    // Preserve the first (most specific) classification for this request.
    if (empty($GLOBALS['_oxyfit_auth_notice_reason'])) {
        $GLOBALS['_oxyfit_auth_notice_reason'] = $reason;
    }
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        @setcookie('oxyfit_auth_notice', $reason, [
            'expires' => time() + 120,
            'path' => '/',
            'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}
function oxyfitClearAuthNotice() {
    unset($GLOBALS['_oxyfit_auth_notice_reason']);
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        @setcookie('oxyfit_auth_notice', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
}
function oxyfitAuthNoticeFromRequest() {
    $fromGlobal = strtolower(trim((string)($GLOBALS['_oxyfit_auth_notice_reason'] ?? '')));
    if ($fromGlobal !== '') return $fromGlobal;
    $cookie = strtolower(trim((string)($_COOKIE['oxyfit_auth_notice'] ?? '')));
    return in_array($cookie, oxyfitAuthNoticeReasons(), true) ? $cookie : '';
}
/** Map internal classification to the compact client/API reason key. */
function oxyfitPublicAuthReason() {
    $r = oxyfitAuthNoticeFromRequest();
    if ($r === 'inactivity' || $r === 'expired') return $r;
    if ($r === 'tenant_mismatch') return 'invalid';
    if ($r === 'forced_signout') return 'forced_signout';
    return 'invalid';
}
/** True when a user account may authenticate on the current host's tenant. */
function oxyfitUserAllowedOnHostTenant(PDO $db, array $userRow) {
    $hostTenant = function_exists('oxyfitRequestHostTenantId') ? oxyfitRequestHostTenantId($db) : null;
    if ($hostTenant === null || $hostTenant === '') return true;
    if (isRootUser($userRow)) return true;
    $userInst = (string)($userRow['institutionId'] ?? 'inst_default');
    return $userInst === '' || $userInst === $hostTenant;
}

function oxyfit_session_cookie_options($expires) {
    // Strict reduces CSRF surface for the session cookie. Cross-site OAuth returns
    // use one-time codes via query/body rather than relying on this cookie.
    return [
        'expires' => $expires,
        'path' => '/',
        'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
        'httponly' => true,
        'samesite' => 'Strict'
    ];
}

// Revoke all sessions for a user, optionally keeping the caller's current session token.
function revokeUserSessions(PDO $db, string $userId, ?string $keepToken = null) {
    try {
        $stmt = $db->prepare("SELECT token, userJson FROM sessions");
        $stmt->execute();
        $tokens = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $u = json_decode((string)($row['userJson'] ?? ''), true);
            if (is_array($u) && (string)($u['id'] ?? '') === $userId) {
                if ($keepToken !== null && (string)$row['token'] === $keepToken) continue;
                $tokens[] = (string)$row['token'];
            }
        }
        if (!empty($tokens)) {
            $del = $db->prepare("DELETE FROM sessions WHERE token = ?");
            foreach ($tokens as $t) $del->execute([$t]);
        }
    } catch (Throwable $e) {
        // Fallback for sessions that carry a malformed/legacy payload
        try {
            $like = '%"id":"' . $userId . '"%';
            if ($keepToken !== null) {
                $db->prepare("DELETE FROM sessions WHERE userJson LIKE ? AND token != ?")->execute([$like, $keepToken]);
            } else {
                $db->prepare("DELETE FROM sessions WHERE userJson LIKE ?")->execute([$like]);
            }
        } catch (Throwable $e2) {}
    }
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
            // Token presented but no matching session: revoked by admin/logout on another tab.
            oxyfitSetAuthNotice('invalid');
            return null;
        }
        $now = time();
        $sessionCreatedAt = !empty($sessionRow['createdAt']) ? strtotime((string)$sessionRow['createdAt']) : 0;
        $sessionMaxExpiresAt = $sessionCreatedAt > 0 ? ($sessionCreatedAt + OXYFIT_SESSION_MAX_SECONDS) : 0;
        $sessionExpiresAt = !empty($sessionRow['expiresAt']) ? strtotime((string)$sessionRow['expiresAt']) : 0;
        if ($sessionExpiresAt > 0 && $sessionExpiresAt < $now) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            oxyfitSetAuthNotice('inactivity');
            return null;
        }
        if ($sessionMaxExpiresAt > 0 && $sessionMaxExpiresAt <= $now) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            oxyfitSetAuthNotice('expired');
            return null;
        }

        $sessionUser = json_decode($sessionRow['userJson'], true);
        if (!is_array($sessionUser) || empty($sessionUser['id'])) {
            oxyfitSetAuthNotice('invalid');
            return null;
        }

        // Always re-fetch live user state from DB so role/status/permissions take effect immediately
        $uStmt = $db->prepare("SELECT * FROM users WHERE id = ?");
        $uStmt->execute([$sessionUser['id']]);
        $liveUser = $uStmt->fetch();
        if (!$liveUser) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            oxyfitSetAuthNotice('invalid');
            return null;
        }
        if (in_array(strtolower((string)($liveUser['status'] ?? 'active')), ['disabled', 'retired'], true)) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            oxyfitSetAuthNotice('forced_signout');
            return null;
        }
        // Tenant-bound hosts must never accept a session for another organization.
        if (!oxyfitUserAllowedOnHostTenant($db, $liveUser)) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            oxyfitSetAuthNotice('tenant_mismatch');
            return null;
        }

        // Sliding idle expiration, capped by the session's absolute max lifetime
        $newExpTs = min($now + OXYFIT_SESSION_IDLE_SECONDS, $sessionMaxExpiresAt > 0 ? $sessionMaxExpiresAt : PHP_INT_MAX);
        $newExp = date('c', $newExpTs);
        try {
            $db->prepare("UPDATE sessions SET expiresAt = ? WHERE token = ?")->execute([$newExp, $token]);
        } catch (Throwable $e) {}

        $headerBranch = isset($_SERVER['HTTP_X_BRANCH_ID']) ? trim((string)$_SERVER['HTTP_X_BRANCH_ID']) : null;
        $headerInst = isset($_SERVER['HTTP_X_INSTITUTION_ID']) ? trim((string)$_SERVER['HTTP_X_INSTITUTION_ID']) : null;
        if ($headerBranch !== null && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $headerBranch)) $headerBranch = null;
        if ($headerInst !== null && !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $headerInst)) $headerInst = null;

        // Non-root users must never be able to switch institution context via spoofed headers
        $liveRole = normalizeRoleKey($liveUser['role'] ?? '');
        $isPrivileged = isRootUser($liveUser);
        $liveInstitution = (string)($liveUser['institutionId'] ?? 'inst_default');
        $sessionBranch = (string)($sessionRow['activeBranchId'] ?? '');
        $sessionInst = (string)($sessionRow['institutionId'] ?? '');
        $allowedBranches = [];
        if (!$isPrivileged) {
            $headerInst = null;
            $allowedBranches = array_map('strval', getUserBranchIds($db, $liveUser));
            $liveBranch = oxyfitCanonicalBranchCode($db, $liveInstitution, (string)($liveUser['branchId'] ?? ''));
            $liveBranchAliases = oxyfitExpandBranchIdentifiers($db, $liveInstitution, [$liveBranch]);
            $userBranchAliases = oxyfitBranchAliasesForUser($db, ['institutionId' => $liveInstitution, 'branchId' => $liveUser['branchId'] ?? '', 'branchIds' => $allowedBranches]);
            // Only branch-wide roles (admin/global_manager) may use the 'all' sentinel.
            $canUseAllBranches = in_array($liveRole, ['admin', 'global_manager'], true) || in_array('*', $allowedBranches, true);
            $isBranchAllowed = function ($branch) use ($allowedBranches, $liveBranch, $liveBranchAliases, $userBranchAliases, $canUseAllBranches) {
                if ($branch === 'all') return $canUseAllBranches;
                if ($branch === $liveBranch || in_array($branch, $liveBranchAliases, true)) return true;
                return in_array($branch, $allowedBranches, true) || in_array($branch, $userBranchAliases, true);
            };
            // Revalidate stored session branch and any header branch against live permissions
            if ($sessionBranch !== '' && $sessionBranch !== 'all' && !$isBranchAllowed($sessionBranch)) {
                $sessionBranch = $liveBranch !== '' ? $liveBranch : oxyfitResolveDefaultBranchId($db, $liveInstitution);
            } elseif ($sessionBranch !== '' && $sessionBranch !== 'all') {
                $sessionBranch = oxyfitCanonicalBranchCode($db, $liveInstitution, $sessionBranch);
            }
            if ($headerBranch !== null && $headerBranch !== 'all' && !$isBranchAllowed($headerBranch)) {
                $headerBranch = null;
            } elseif ($headerBranch !== null && $headerBranch !== 'all') {
                $headerBranch = oxyfitCanonicalBranchCode($db, $liveInstitution, $headerBranch);
            }
            $sessionInst = $liveInstitution;
        } else {
            if ($sessionInst === '') $sessionInst = $liveInstitution;
            try {
                $chk = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
                $chk->execute([$sessionInst]);
                if (!$chk->fetchColumn()) $sessionInst = $liveInstitution;
            } catch (Throwable $e) { $sessionInst = $liveInstitution; }
            if ($headerInst !== null) {
                try {
                    $chk = $db->prepare("SELECT id FROM institutions WHERE id = ? LIMIT 1");
                    $chk->execute([$headerInst]);
                    if (!$chk->fetchColumn()) $headerInst = null;
                } catch (Throwable $e) { $headerInst = null; }
            }
        }

        $activeBranch = $headerBranch ?: ($sessionBranch !== '' ? $sessionBranch : ((string)($liveUser['branchId'] ?? '') ?: oxyfitResolveDefaultBranchId($db, $liveInstitution)));
        if ($activeBranch !== 'all' && $activeBranch !== '*') {
            $activeBranch = oxyfitCanonicalBranchCode($db, $liveInstitution, $activeBranch);
        }
        $activeInst = $headerInst ?: ($sessionInst !== '' ? $sessionInst : $liveInstitution);
        if (!$isPrivileged && $activeInst !== $liveInstitution) {
            $activeInst = $liveInstitution;
        }

        // Persist any revalidated branch/institution context back to the session row
        if ((string)($sessionRow['activeBranchId'] ?? '') !== $activeBranch || (string)($sessionRow['institutionId'] ?? '') !== $activeInst) {
            try {
                $db->prepare("UPDATE sessions SET activeBranchId = ?, institutionId = ? WHERE token = ?")->execute([$activeBranch, $activeInst, $token]);
            } catch (Throwable $e) {}
        }

        $dto = sanitizeUserDto($liveUser, $db, $activeBranch, $activeInst);
        $dto['sessionToken'] = $token;
        $dto['linkedStudentId'] = $liveUser['linkedStudentId'] ?? null;
        $_SESSION['user'] = $dto;

        // Keep the HttpOnly session cookie's expiry in step with the sliding server-side
        // expiry. Without this, cookie-only requests (e.g. a hard refresh after idle activity
        // past the original 15-minute cookie lifetime) would lose the session while the DB
        // row is still valid. Re-issued only on authenticated API/shell requests.
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            @setcookie('oxyfit_session', $token, oxyfit_session_cookie_options($newExpTs));
        }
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
    $expiresAt = date('c', time() + OXYFIT_SESSION_IDLE_SECONDS);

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

function authenticateUser($username, $password, $mfaCode = '') {
    $usernameClean = strtolower(trim((string)$username));
    $ip = getClientIp();
    $rlKey = "login:{$ip}:{$usernameClean}";

    $db = getDB();
    if (!$db) {
        return ['success' => false, 'error' => 'Database connection unavailable.'];
    }

    // Peek user early so ROOT can use a stricter rate limit without leaking existence.
    $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(username) = ? OR (email IS NOT NULL AND email != '' AND LOWER(email) = ?) LIMIT 1");
    $stmt->execute([$usernameClean, $usernameClean]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $limits = oxyfitLoginRateLimitsForUser($user);
    if (isRateLimitExceeded($rlKey, $limits['max'], $limits['window'])) {
        return ['success' => false, 'error' => 'Too many failed login attempts. Please wait and try again.', 'locked' => true];
    }

    if (!$user) {
        checkRateLimit($rlKey, $limits['max'], $limits['window']);
        logAudit('auth', 'login_failed', 'user', $usernameClean, "Failed login attempt for unknown account '{$usernameClean}'.");
        return ['success' => false, 'error' => 'Invalid username or password credentials.'];
    }

    if (oxyfitIsAccountLocked($user)) {
        logAudit('auth', 'login_locked', 'user', $user['id'], "Blocked login for locked account '{$user['username']}'.", ['lockedUntil' => $user['lockedUntil'] ?? ''], $user);
        return [
            'success' => false,
            'error' => 'This account is temporarily locked after too many failed attempts. Try again later or contact an administrator.',
            'locked' => true,
            'lockedUntil' => $user['lockedUntil'] ?? null,
        ];
    }

    if (in_array(strtolower((string)($user['status'] ?? 'active')), ['disabled', 'retired'], true)) {
        logAudit('auth', 'login_blocked', 'user', $user['id'], "Blocked login for {$user['status']} account '{$user['username']}'.", [], $user);
        return ['success' => false, 'error' => 'Your account is currently disabled or retired. Please contact the administrator.'];
    }

    // Block well-known localhost default password outside confirmed local environments.
    if (!oxyfitIsLocalDevelopmentEnvironment()
        && function_exists('oxyfitIsKnownDevDefaultPassword')
        && oxyfitIsKnownDevDefaultPassword((string)$password)
        && in_array(strtolower((string)$user['username']), ['root', 'admin'], true)
    ) {
        logAudit('auth', 'login_blocked', 'user', $user['id'], "Rejected localhost-default credential for '{$user['username']}' on non-local host.", ['status' => 'failure'], $user);
        return ['success' => false, 'error' => 'Default development credentials are disabled on this server. Use your provisioned administrator password.'];
    }

    $storedPass = (string)($user['password'] ?? '');
    $match = oxyfitVerifyStoredPassword((string)$password, $storedPass);

    if (!$match) {
        checkRateLimit($rlKey, $limits['max'], $limits['window']);
        $lock = oxyfitRegisterLoginFailure($db, $user);
        logAudit('auth', 'login_failed', 'user', $user['id'], "Invalid password for user '{$user['username']}'.", ['locked' => !empty($lock['locked'])], $user);
        if (!empty($lock['locked'])) {
            return [
                'success' => false,
                'error' => 'Too many failed attempts. This account is temporarily locked.',
                'locked' => true,
                'lockedUntil' => $lock['lockedUntil'],
            ];
        }
        return ['success' => false, 'error' => 'Invalid username or password credentials.'];
    }

    if (!oxyfitUserAllowedOnHostTenant($db, $user)) {
        logAudit('auth', 'login_domain_blocked', 'user', $user['id'], "Blocked login for '{$user['username']}' on a domain bound to another organization.", [], $user);
        return ['success' => false, 'error' => "This account is not authorized for this domain. Please use your organization's sign-in address."];
    }

    // Optional TOTP MFA — issue a short-lived challenge instead of a full session.
    if (oxyfitUserRequiresMfa($user, $db)) {
        $code = preg_replace('/\s+/', '', (string)$mfaCode);
        if ($code === '') {
            $challenge = oxyfitCreateMfaChallenge($db, $user);
            logAudit('auth', 'mfa_challenge', 'user', $user['id'], "MFA challenge issued for '{$user['username']}'.", [], $user);
            return [
                'success' => false,
                'mfaRequired' => true,
                'mfaToken' => $challenge,
                'error' => 'Multi-factor authentication code required.',
            ];
        }
        if (!oxyfitVerifyTotp((string)$user['mfaSecret'], $code)) {
            checkRateLimit($rlKey, $limits['max'], $limits['window']);
            oxyfitRegisterLoginFailure($db, $user);
            logAudit('auth', 'mfa_failed', 'user', $user['id'], "Invalid MFA code for '{$user['username']}'.", [], $user);
            return ['success' => false, 'error' => 'Invalid authentication code.', 'mfaRequired' => true];
        }
    }

    clearRateLimit($rlKey);
    oxyfitClearLoginFailures($db, (string)$user['id']);

    // Upgrade legacy plaintext password to bcrypt
    if (!oxyfitIsPasswordHash($storedPass)) {
        $newHash = oxyfitHashPassword((string)$password);
        $db->prepare("UPDATE users SET password = ?, updatedAt = ? WHERE id = ?")->execute([$newHash, date('c'), $user['id']]);
    } elseif (password_needs_rehash($storedPass, PASSWORD_BCRYPT, ['cost' => 12])) {
        $newHash = oxyfitHashPassword((string)$password);
        $db->prepare("UPDATE users SET password = ?, updatedAt = ? WHERE id = ?")->execute([$newHash, date('c'), $user['id']]);
    }

    $db->prepare("UPDATE users SET lastLoginAt = ? WHERE id = ?")->execute([date('c'), $user['id']]);

    $initialBranch = 'all';
    $dto = sanitizeUserDto($user, $db, $initialBranch, $user['institutionId'] ?? 'inst_default');
    $dto['linkedStudentId'] = $user['linkedStudentId'] ?? null;
    $dto['mfaEnabled'] = !empty($user['mfaEnabled']);
    $token = bin2hex(random_bytes(24));
    saveTokenInDb($token, $dto, $dto['institutionId'], $dto['activeBranchId']);

    $_SESSION['user'] = $dto;
    $_SESSION['token'] = $token;
    if (isRootUser($dto)) {
        oxyfitMarkRootStepUp();
    }
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        @setcookie('oxyfit_auth_notice', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    @setcookie('oxyfit_session', $token, oxyfit_session_cookie_options(min(time() + OXYFIT_SESSION_IDLE_SECONDS, time() + OXYFIT_SESSION_MAX_SECONDS)));

    logAudit('auth', 'login_success', 'user', $dto['id'], "User {$dto['username']} logged in.", ['role' => $dto['role'], 'mfa' => !empty($user['mfaEnabled'])], $dto);

    return ['success' => true, 'token' => $token, 'user' => $dto];
}

/**
 * Complete an MFA challenge issued by authenticateUser().
 */
function completeMfaLogin($mfaToken, $mfaCode) {
    $db = getDB();
    if (!$db) {
        return ['success' => false, 'error' => 'Database connection unavailable.'];
    }
    $challenge = oxyfitConsumeMfaChallenge($db, trim((string)$mfaToken));
    if (!$challenge || empty($challenge['userId'])) {
        return ['success' => false, 'error' => 'MFA challenge expired or invalid. Please sign in again.'];
    }
    $stmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$challenge['userId']]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return ['success' => false, 'error' => 'Account not found.'];
    }
    if (!oxyfitVerifyTotp((string)($user['mfaSecret'] ?? ''), (string)$mfaCode)) {
        oxyfitRegisterLoginFailure($db, $user);
        logAudit('auth', 'mfa_failed', 'user', $user['id'], "Invalid MFA code during challenge for '{$user['username']}'.", [], $user);
        return ['success' => false, 'error' => 'Invalid authentication code.', 'mfaRequired' => true];
    }
    if (!oxyfitUserAllowedOnHostTenant($db, $user)) {
        logAudit('auth', 'login_domain_blocked', 'user', $user['id'], "Blocked MFA login for '{$user['username']}' on a domain bound to another organization.", [], $user);
        return ['success' => false, 'error' => "This account is not authorized for this domain. Please use your organization's sign-in address."];
    }
    // Password already verified when the challenge was created — finalize session.
    oxyfitClearLoginFailures($db, (string)$user['id']);
    $db->prepare("UPDATE users SET lastLoginAt = ? WHERE id = ?")->execute([date('c'), $user['id']]);
    $dto = sanitizeUserDto($user, $db, 'all', $user['institutionId'] ?? 'inst_default');
    $dto['linkedStudentId'] = $user['linkedStudentId'] ?? null;
    $dto['mfaEnabled'] = true;
    $token = bin2hex(random_bytes(24));
    saveTokenInDb($token, $dto, $dto['institutionId'], $dto['activeBranchId']);
    $_SESSION['user'] = $dto;
    $_SESSION['token'] = $token;
    if (isRootUser($dto)) {
        oxyfitMarkRootStepUp();
    }
    @setcookie('oxyfit_session', $token, oxyfit_session_cookie_options(min(time() + OXYFIT_SESSION_IDLE_SECONDS, time() + OXYFIT_SESSION_MAX_SECONDS)));
    logAudit('auth', 'login_success', 'user', $dto['id'], "User {$dto['username']} completed MFA login.", ['role' => $dto['role'], 'mfa' => true], $dto);
    return ['success' => true, 'token' => $token, 'user' => $dto];
}

function requireRoot() {
    $user = getCurrentUser();
    if (!$user) {
        jsonError('Unauthorized. Session expired or invalid token.', 401, ['reason' => oxyfitPublicAuthReason()]);
    }
    if (!isRootUser($user)) {
        jsonError('403 Forbidden. You do not have permission to perform this action.', 403);
    }
    return $user;
}

function requireAuth($allowedRoles = []) {
    $user = getCurrentUser();
    if (!$user) {
        jsonError('Unauthorized. Session expired or invalid token.', 401, ['reason' => oxyfitPublicAuthReason()]);
    }

    if (!empty($allowedRoles)) {
        if (isRootUser($user)) {
            return $user;
        }
        $role = normalizeRoleKey($user['role']);
        $effectiveAllowed = array_values(array_unique(array_map('normalizeRoleKey', $allowedRoles)));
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
    $role = normalizeRoleKey($user['role'] ?? 'viewer');
    $module = strtolower(trim((string)$module));
    $action = strtolower(trim((string)$action));
    if ($module === '' || $action === '' || $action === '*' || $module === '*') {
        return false;
    }
    // Hard separation: member accounts can only hold member-portal modules.
    if ($role === 'member' && !oxyfitIsMemberAllowedModule($module)) {
        return false;
    }

    // Module aliases (students ↔ members, crm ↔ enquiries) so either key works.
    $moduleAliases = [
        'students' => ['students', 'members'],
        'members' => ['members', 'students'],
        'enquiries' => ['enquiries', 'crm', 'leads'],
        'crm' => ['enquiries', 'crm'],
        'leads' => ['enquiries', 'leads'],
        'exams' => ['exams', 'belt_exams'],
        'belt_exams' => ['exams', 'belt_exams'],
    ];
    $modulesToCheck = $moduleAliases[$module] ?? [$module];

    $checkMap = static function ($map, $mods, $act) {
        if (!is_array($map)) return null;
        foreach ($mods as $mod) {
            if (isset($map[$mod]) && is_array($map[$mod])) {
                if (in_array($act, $map[$mod], true)) return true;
                // Explicit module key with empty/missing action = deny for user overrides only
                return false;
            }
        }
        return null;
    };

    // Check explicit structured user-specific permissions (userPermissionsJson).
    // Wildcards stored on non-root accounts are intentionally ignored.
    $uSpecific = $user['userPermissions'] ?? [];
    $uHit = $checkMap(is_array($uSpecific) ? $uSpecific : [], $modulesToCheck, $action);
    if ($uHit === true) return true;
    if ($uHit === false) {
        // Only deny when the primary module was explicitly listed
        if (is_array($uSpecific) && array_key_exists($module, $uSpecific)) return false;
    }

    // Check explicit user permission overrides if structured in legacy field
    $userPerms = $user['permissions'] ?? [];
    if (is_string($userPerms)) {
        $decodedPerms = json_decode($userPerms, true);
        $userPerms = is_array($decodedPerms) ? $decodedPerms : [];
    }
    $pHit = $checkMap(is_array($userPerms) ? $userPerms : [], $modulesToCheck, $action);
    if ($pHit === true) return true;

    // Check role granular matrix (tenant-scoped clamped to root ceiling).
    $matrix = $user['granularPermissions'] ?? [];
    if (is_array($matrix)) {
        foreach ($modulesToCheck as $mod) {
            if (isset($matrix[$mod]) && is_array($matrix[$mod]) && in_array($action, $matrix[$mod], true)) {
                return true;
            }
        }
    }

    // Legacy module-level permissions compatibility
    if (is_array($userPerms) && in_array($module, $userPerms, true) && $action === 'view') {
        return true;
    }

    return false;
}

/**
 * Aggregate income (Total Income, revenue trends, income by method) is restricted to
 * ROOT, tenant Admin, Global Manager and Branch Manager, or roles explicitly granted
 * financials:view_income. Must match canViewTotalIncome() in app.js.
 */
function oxyfitCanViewTotalIncome(array $user) {
    if (isRootUser($user) || isTenantAdmin($user['role'] ?? '')) return true;
    $role = normalizeRoleKey($user['role'] ?? '');
    if (in_array($role, ['global_manager', 'branch_manager'], true)) return true;
    return hasPermission($user, 'financials', 'view_income');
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
    $role = normalizeRoleKey($user['role'] ?? 'viewer');
    if (isRootUser($role) || isTenantAdmin($role)) {
        return null; // Unrestricted across branches within active institution
    }
    $branchIds = $user['branchIds'] ?? [$user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $user['institutionId'] ?? null)];
    if (is_string($branchIds)) {
        $decoded = json_decode($branchIds, true);
        $branchIds = is_array($decoded) ? $decoded : [$branchIds];
    }
    if (!is_array($branchIds)) $branchIds = [];
    $branchIds = array_values(array_unique(array_filter(array_map(static fn($v) => trim((string)$v), $branchIds), static fn($v) => $v !== '')));
    if ($role === 'global_manager' && in_array('*', $branchIds, true)) {
        return null;
    }
    $branchIds = array_values(array_filter($branchIds, static fn($v) => $v !== 'all'));
    if ($db === null && function_exists('getDB')) {
        try { $db = getDB(); } catch (Throwable $e) { $db = null; }
    }
    if (!$db || empty($branchIds)) {
        return $branchIds;
    }
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $expanded = oxyfitBranchAliasesForUser($db, ['institutionId' => $instId, 'branchIds' => $branchIds]);
    return $expanded;
}

/**
 * Non-terminating branch/institution scope check.
 * Returns an error message when access is denied, or null when allowed.
 * Use this inside transactions (where jsonError() would exit before commit/rollback);
 * use assertBranchAccess() outside transactions.
 */
function getBranchAccessError(array $user, $targetBranchId, $targetInstitutionId = null) {
    if ($targetInstitutionId !== null && !isSuperAdminRole($user['role'] ?? '') && $targetInstitutionId !== ($user['institutionId'] ?? '')) {
        return '403 Forbidden. Cross-institution data access denied.';
    }
    $allowed = getScopedBranchIds($user);
    if ($allowed !== null && $targetBranchId !== null && $targetBranchId !== '') {
        $targetStr = trim((string)$targetBranchId);
        if ($targetStr === 'all') {
            return "403 Forbidden. Access denied for branch '{$targetBranchId}'.";
        }
        if (!in_array($targetStr, $allowed, true)) {
            // Accept the id/code counterpart of a permitted branch.
            $db = function_exists('getDB') ? getDB() : null;
            $instId = (string)(($targetInstitutionId ?? $user['institutionId']) ?? 'inst_default');
            $aliases = $db ? oxyfitExpandBranchIdentifiers($db, $instId, [$targetStr]) : [];
            $alien = false;
            foreach ($aliases as $a) {
                if (in_array($a, $allowed, true)) { $alien = true; break; }
            }
            if (!$alien) {
                return "403 Forbidden. Access denied for branch '{$targetBranchId}'.";
            }
        }
    }
    return null;
}

function assertBranchAccess(array $user, $targetBranchId, $targetInstitutionId = null) {
    $err = getBranchAccessError($user, $targetBranchId, $targetInstitutionId);
    if ($err !== null) {
        jsonError($err, 403);
    }
}

function buildScopeWhere(array $user, $alias, array &$params, $requestedBranch = 'all', $branchCol = 'branchId', $instCol = 'institutionId') {
    $clauses = [];
    $prefix = $alias ? "{$alias}." : '';

    if ($instCol) {
        $clauses[] = "{$prefix}{$instCol} = ?";
        $params[] = $user['institutionId'] ?? 'inst_default';
    }

    $db = function_exists('getDB') ? getDB() : null;
    $allowed = getScopedBranchIds($user, $db);
    if ($branchCol) {
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($requestedBranch && $requestedBranch !== 'all') {
            $reqAliases = $db ? oxyfitExpandBranchIdentifiers($db, $instId, [$requestedBranch]) : [];
            if ($allowed !== null) {
                $permitted = in_array((string)$requestedBranch, $allowed, true);
                foreach ($reqAliases as $a) {
                    if (in_array($a, $allowed, true)) { $permitted = true; break; }
                }
                if (!$permitted) {
                    jsonError("403 Forbidden. Access denied for branch '{$requestedBranch}'.", 403);
                }
            }
            $matchVals = array_values(array_unique(array_merge([(string)$requestedBranch], $reqAliases)));
            if (count($matchVals) === 1) {
                $clauses[] = "{$prefix}{$branchCol} = ?";
                $params[] = $matchVals[0];
            } else {
                $orParts = [];
                foreach ($matchVals as $mv) {
                    $orParts[] = "{$prefix}{$branchCol} = ?";
                    $params[] = $mv;
                }
                $clauses[] = '(' . implode(' OR ', $orParts) . ')';
            }
        } elseif ($allowed !== null) {
            if (empty($allowed)) {
                $clauses[] = '1 = 0';
            } else {
                $placeholders = implode(',', array_fill(0, count($allowed), '?'));
                $clauses[] = "{$prefix}{$branchCol} IN ({$placeholders})";
                foreach ($allowed as $b) {
                    $params[] = $b;
                }
            }
        }
    }

    return implode(' AND ', $clauses);
}

// ============================================================================
// Support Ticket Escalation Hierarchy
//   0 = Branch Manager (default handler for a branch's tickets)
//   1 = Global Manager (tenant-wide)
//   2 = Admin          (tenant-wide)
//   3 = Root           (all tenants / platform)
// ============================================================================

function supportTicketRoleKeyForRole($role) {
    $r = normalizeRoleKey($role);
    if ($r === 'root') return 'root';
    if ($r === 'admin') return 'admin';
    if ($r === 'global_manager') return 'global_manager';
    if ($r === 'branch_manager') return 'branch_manager';
    return '';
}

function supportTicketTierForRole($role) {
    $key = supportTicketRoleKeyForRole($role);
    if ($key === 'root') return 3;
    if ($key === 'admin') return 2;
    if ($key === 'global_manager') return 1;
    if ($key === 'branch_manager') return 0;
    return -1;
}

function supportTicketTierLabel($level) {
    $map = [0 => 'Branch Manager', 1 => 'Global Manager', 2 => 'Admin', 3 => 'Root'];
    $lvl = (int)$level;
    return isset($map[$lvl]) ? $map[$lvl] : 'Branch Manager';
}

function supportTicketRoleKeyForLevel($level) {
    $map = [0 => 'branch_manager', 1 => 'global_manager', 2 => 'admin', 3 => 'root'];
    $lvl = (int)$level;
    return isset($map[$lvl]) ? $map[$lvl] : 'branch_manager';
}

function supportTicketIsTenantWideManager(array $user) {
    $key = supportTicketRoleKeyForRole($user['role'] ?? '');
    return $key === 'global_manager';
}

function supportTicketLogEvent($db, array $ticket, $action, $fromLevel, $toLevel, array $user, $note = '') {
    try {
        $stmt = $db->prepare("INSERT INTO support_ticket_events (id, ticketId, institutionId, branchId, action, fromLevel, toLevel, actorId, actorName, actorRole, note, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            generateUuid('tktev'),
            $ticket['ticketId'] ?? '',
            $ticket['institutionId'] ?? 'inst_default',
            $ticket['branchId'] ?? oxyfitResolveDefaultBranchId($db, $ticket['institutionId'] ?? ($user['institutionId'] ?? null)),
            (string)$action,
            (int)$fromLevel,
            (int)$toLevel,
            $user['id'] ?? '',
            $user['name'] ?? ($user['username'] ?? ''),
            $user['role'] ?? '',
            (string)$note,
            date('c')
        ]);
    } catch (Throwable $e) {
        // Event log is best-effort; never block the ticket action itself
    }
}

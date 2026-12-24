<?php
/**
 * Central Ecosystem ID + tenant/branch context resolution for OxyFit.
 * All modules should resolve context through these helpers instead of hardcoding
 * 'HQ' / 'inst_default' in business logic (defaults remain only as safe fallbacks).
 */

require_once __DIR__ . '/../functions.php';

/** Canonical default institution id used when none is resolvable. */
function oxyfitDefaultInstitutionId(): string {
    return 'inst_default';
}

/**
 * Resolve the default / HQ branch code for an institution from the database.
 * Falls back to 'HQ' only when no default branch row exists.
 */
function oxyfitResolveDefaultBranchId(?PDO $db, ?string $institutionId = null): string {
    $instId = trim((string)($institutionId ?: oxyfitDefaultInstitutionId())) ?: oxyfitDefaultInstitutionId();
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if (!$db) {
        return 'HQ';
    }
    try {
        $stmt = $db->prepare("SELECT code, id FROM branches WHERE institutionId = ? AND (isDefault = 1 OR UPPER(code) = 'HQ' OR id = 'HQ') ORDER BY CASE WHEN isDefault = 1 THEN 0 WHEN UPPER(code) = 'HQ' OR id = 'HQ' THEN 1 ELSE 2 END ASC, sortOrder ASC LIMIT 1");
        $stmt->execute([$instId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') {
                return $code;
            }
            $id = trim((string)($row['id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }
    } catch (Throwable $e) {
    }
    return 'HQ';
}

/**
 * Normalise a branch id for writes: empty/'all' → institution default branch.
 */
function oxyfitNormalizeBranchId(?PDO $db, $branchId, ?string $institutionId = null): string {
    $raw = trim((string)$branchId);
    if ($raw === '' || strcasecmp($raw, 'all') === 0 || strcasecmp($raw, '*') === 0) {
        return oxyfitResolveDefaultBranchId($db, $institutionId);
    }
    return $raw;
}

/**
 * Normalise institution id for writes.
 */
function oxyfitNormalizeInstitutionId($institutionId): string {
    $raw = trim((string)$institutionId);
    if ($raw === '' || strcasecmp($raw, 'all') === 0 || strcasecmp($raw, '*') === 0) {
        return oxyfitDefaultInstitutionId();
    }
    return $raw;
}

/**
 * Active tenant/branch context for a session user (never trusts client-supplied foreign IDs).
 */
function oxyfitResolveActorContext(array $user, ?PDO $db = null): array {
    $instId = oxyfitNormalizeInstitutionId($user['institutionId'] ?? oxyfitDefaultInstitutionId());
    $branchId = oxyfitNormalizeBranchId(
        $db,
        $user['activeBranchId'] ?? ($user['branchId'] ?? ''),
        $instId
    );
    return [
        'institutionId' => $instId,
        'branchId' => $branchId,
        'userId' => $user['id'] ?? null,
        'role' => $user['role'] ?? 'viewer',
    ];
}

/**
 * Validate that a branch belongs to the given institution.
 */
function oxyfitAssertBranchBelongsToInstitution(PDO $db, string $branchId, string $institutionId): bool {
    $branchId = trim($branchId);
    $institutionId = oxyfitNormalizeInstitutionId($institutionId);
    if ($branchId === '' || strcasecmp($branchId, 'all') === 0) {
        return true;
    }
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ? OR LOWER(id) = LOWER(?) OR LOWER(code) = LOWER(?)) LIMIT 1");
            $stmt->execute([$institutionId, $branchId, $branchId, $branchId, $branchId]);
        } else {
            $stmt = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ? OR LOWER(id) = LOWER(?) OR LOWER(code) = LOWER(?)) LIMIT 1");
            $stmt->execute([$institutionId, $branchId, $branchId, $branchId, $branchId]);
        }
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Generate the next Ecosystem ID for an entity using configured format variables.
 */
function oxyfitGenerateEntityId(?PDO $db, string $entityKey, $branchId = null, $institutionId = null): string {
    $instId = oxyfitNormalizeInstitutionId($institutionId);
    $brId = oxyfitNormalizeBranchId($db, $branchId, $instId);
    return generateFormattedEcosystemId($db, $entityKey, $brId, $instId);
}

/**
 * Validate an Ecosystem-formatted identifier roughly matches configured prefixes.
 */
function oxyfitValidateEcosystemId(?PDO $db, string $value, ?string $entityKey = null): bool {
    $value = trim($value);
    if ($value === '' || strlen($value) < 4) {
        return false;
    }
    $cfg = getEcosystemIdConfig($db);
    $org = preg_quote((string)($cfg['orgPrefix'] ?? 'OXYFIT'), '/');
    if (!preg_match('/^' . $org . '/i', $value)) {
        // Allow legacy non-ecosystem IDs (uuid-like / short codes) for backward compatibility.
        return (bool)preg_match('/^[A-Za-z0-9._\\-]{3,80}$/', $value);
    }
    if ($entityKey) {
        $code = (string)($cfg['entities'][$entityKey] ?? '');
        if ($code !== '' && stripos($value, $code) === false) {
            return false;
        }
    }
    return true;
}

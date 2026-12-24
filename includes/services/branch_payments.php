<?php
/**
 * Branch-aware bank / UPI payment configuration with organisation inheritance.
 */

require_once __DIR__ . '/identifiers.php';

/** NPCI-style VPA: local-part @ handle (2–256 chars local, alphanumeric handle). */
function oxyfitValidateUpiVpa(string $vpa): array {
    $vpa = trim($vpa);
    if ($vpa === '') {
        return ['ok' => false, 'error' => 'UPI ID (VPA) is required.', 'vpa' => ''];
    }
    $vpa = strtolower($vpa);
    if (!preg_match('/^[a-z0-9._-]{2,256}@[a-z][a-z0-9.-]{1,63}$/', $vpa)) {
        return ['ok' => false, 'error' => 'Invalid UPI ID format. Use something like name@bank (letters, numbers, . _ -).', 'vpa' => $vpa];
    }
    return ['ok' => true, 'error' => '', 'vpa' => $vpa];
}

function oxyfitInstitutionPaymentDefaults(PDO $db, string $institutionId): array {
    $institutionId = oxyfitNormalizeInstitutionId($institutionId);
    $cols = 'id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, bankTransferEnabled, netBankingEnabled, paymentInstructions';
    try {
        $stmt = $db->prepare("SELECT {$cols} FROM institutions WHERE id = ? LIMIT 1");
        $stmt->execute([$institutionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $stmt = $db->prepare("SELECT id, name, logoUrl, bankName, bankAccountName, bankAccountNumber, bankIfsc, upiId, upiPayeeName, upiBrandName, upiLogoUrl, upiBranchLabel, upiEnabled, paymentInstructions FROM institutions WHERE id = ? LIMIT 1");
        $stmt->execute([$institutionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    return [
        'bankName' => (string)($row['bankName'] ?? ''),
        'bankAccountName' => (string)($row['bankAccountName'] ?? ''),
        'bankAccountNumber' => (string)($row['bankAccountNumber'] ?? ''),
        'bankIfsc' => (string)($row['bankIfsc'] ?? ''),
        'upiId' => (string)($row['upiId'] ?? ''),
        'upiPayeeName' => (string)($row['upiPayeeName'] ?? ''),
        'upiBrandName' => (string)($row['upiBrandName'] ?? ''),
        'upiLogoUrl' => (string)($row['upiLogoUrl'] ?? ($row['logoUrl'] ?? '')),
        'upiBranchLabel' => (string)($row['upiBranchLabel'] ?? ''),
        'paymentInstructions' => (string)($row['paymentInstructions'] ?? ''),
        'upiEnabled' => ((int)($row['upiEnabled'] ?? 1)) === 1,
        'bankTransferEnabled' => ((int)($row['bankTransferEnabled'] ?? 1)) === 1,
        'netBankingEnabled' => ((int)($row['netBankingEnabled'] ?? 1)) === 1,
        'institutionId' => $institutionId,
        'institutionName' => (string)($row['name'] ?? ''),
        'source' => 'organisation',
        'inherited' => true,
        'overrides' => [],
    ];
}

function oxyfitBranchPaymentOverrideRow(PDO $db, string $institutionId, string $branchId): ?array {
    $institutionId = oxyfitNormalizeInstitutionId($institutionId);
    $branchId = trim($branchId);
    if ($branchId === '' || strcasecmp($branchId, 'all') === 0) {
        return null;
    }
    try {
        $stmt = $db->prepare("SELECT id, code, name, paymentConfigJson FROM branches WHERE institutionId = ? AND (id = ? OR code = ? OR LOWER(id) = LOWER(?) OR LOWER(code) = LOWER(?)) LIMIT 1");
        $stmt->execute([$institutionId, $branchId, $branchId, $branchId, $branchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $cfg = [];
        if (!empty($row['paymentConfigJson'])) {
            $decoded = json_decode((string)$row['paymentConfigJson'], true);
            if (is_array($decoded)) {
                $cfg = $decoded;
            }
        }
        return [
            'branchId' => (string)($row['code'] ?: $row['id']),
            'branchName' => (string)($row['name'] ?? ''),
            'config' => $cfg,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Effective payment settings for a branch: organisation defaults + branch overrides.
 * Returns field-level inheritance metadata for the admin UI.
 */
function oxyfitResolveEffectivePaymentConfig(PDO $db, string $institutionId, ?string $branchId = null): array {
    $base = oxyfitInstitutionPaymentDefaults($db, $institutionId);
    $keys = [
        'bankName', 'bankAccountName', 'bankAccountNumber', 'bankIfsc',
        'upiId', 'upiPayeeName', 'upiBrandName', 'upiLogoUrl', 'upiBranchLabel',
        'paymentInstructions', 'upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'
    ];
    $fieldSource = [];
    foreach ($keys as $k) {
        $fieldSource[$k] = 'organisation';
    }

    $branchMeta = $branchId ? oxyfitBranchPaymentOverrideRow($db, $institutionId, $branchId) : null;
    $overrides = [];
    if ($branchMeta && !empty($branchMeta['config'])) {
        foreach ($keys as $k) {
            if (!array_key_exists($k, $branchMeta['config'])) {
                continue;
            }
            $val = $branchMeta['config'][$k];
            // Empty string on override means "clear to inherit" for string fields.
            if (is_string($val) && trim($val) === '' && !in_array($k, ['upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'], true)) {
                continue;
            }
            if (in_array($k, ['upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'], true)) {
                $base[$k] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            } else {
                $base[$k] = is_string($val) ? trim($val) : $val;
            }
            $fieldSource[$k] = 'branch';
            $overrides[] = $k;
        }
        $base['source'] = !empty($overrides) ? 'branch' : 'organisation';
        $base['inherited'] = empty($overrides);
        $base['branchId'] = $branchMeta['branchId'];
        $base['branchName'] = $branchMeta['branchName'];
    } else {
        $base['branchId'] = $branchId ? oxyfitNormalizeBranchId($db, $branchId, $institutionId) : null;
    }
    $base['overrides'] = $overrides;
    $base['fieldSource'] = $fieldSource;
    return $base;
}

function oxyfitSaveBranchPaymentOverride(PDO $db, string $institutionId, string $branchId, array $input, bool $revertAll = false): array {
    $institutionId = oxyfitNormalizeInstitutionId($institutionId);
    $branchId = oxyfitNormalizeBranchId($db, $branchId, $institutionId);
    if (!oxyfitAssertBranchBelongsToInstitution($db, $branchId, $institutionId)) {
        throw new InvalidArgumentException('Branch does not belong to this organisation.');
    }

    $allowed = [
        'bankName', 'bankAccountName', 'bankAccountNumber', 'bankIfsc',
        'upiId', 'upiPayeeName', 'upiBrandName', 'upiLogoUrl', 'upiBranchLabel',
        'paymentInstructions', 'upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'
    ];

    if ($revertAll) {
        $db->prepare("UPDATE branches SET paymentConfigJson = NULL, updatedAt = ? WHERE institutionId = ? AND (id = ? OR code = ? OR LOWER(id) = LOWER(?) OR LOWER(code) = LOWER(?))")
            ->execute([date('c'), $institutionId, $branchId, $branchId, $branchId, $branchId]);
        return oxyfitResolveEffectivePaymentConfig($db, $institutionId, $branchId);
    }

    $existing = oxyfitBranchPaymentOverrideRow($db, $institutionId, $branchId);
    $cfg = is_array($existing['config'] ?? null) ? $existing['config'] : [];

    // Explicit revert of individual fields: pass null or "__inherit__"
    foreach ($allowed as $k) {
        if (!array_key_exists($k, $input)) {
            continue;
        }
        $val = $input[$k];
        if ($val === null || $val === '__inherit__') {
            unset($cfg[$k]);
            continue;
        }
        if (in_array($k, ['upiEnabled', 'bankTransferEnabled', 'netBankingEnabled'], true)) {
            $cfg[$k] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            continue;
        }
        $str = trim((string)$val);
        if ($k === 'bankIfsc') {
            $str = strtoupper($str);
        }
        if ($k === 'upiId') {
            $check = oxyfitValidateUpiVpa($str);
            if ($str !== '' && !$check['ok']) {
                throw new InvalidArgumentException($check['error']);
            }
            $str = $check['vpa'] ?: $str;
        }
        $cfg[$k] = $str;
    }

    $json = empty($cfg) ? null : json_encode($cfg, JSON_UNESCAPED_UNICODE);
    $db->prepare("UPDATE branches SET paymentConfigJson = ?, updatedAt = ? WHERE institutionId = ? AND (id = ? OR code = ? OR LOWER(id) = LOWER(?) OR LOWER(code) = LOWER(?))")
        ->execute([$json, date('c'), $institutionId, $branchId, $branchId, $branchId, $branchId]);

    return oxyfitResolveEffectivePaymentConfig($db, $institutionId, $branchId);
}

function oxyfitBuildUpiPayUri(array $bank, float $amount = 0.0, string $note = ''): string {
    $vpaCheck = oxyfitValidateUpiVpa((string)($bank['upiId'] ?? ''));
    if (!$vpaCheck['ok']) {
        return '';
    }
    $payee = trim((string)($bank['upiPayeeName'] ?? ''));
    if ($payee === '') $payee = trim((string)($bank['upiBrandName'] ?? ''));
    if ($payee === '') $payee = trim((string)($bank['bankAccountName'] ?? ''));
    if ($payee === '') $payee = 'Merchant';
    $params = [
        'pa' => $vpaCheck['vpa'],
        'pn' => $payee,
        'cu' => 'INR',
    ];
    if ($amount > 0) {
        $params['am'] = number_format($amount, 2, '.', '');
    }
    $tn = trim($note !== '' ? $note : (string)($bank['upiBranchLabel'] ?? ($bank['upiBrandName'] ?? '')));
    if ($tn !== '') {
        $params['tn'] = mb_substr($tn, 0, 50);
    }
    return 'upi://pay?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

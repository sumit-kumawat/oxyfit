<?php
/**
 * Organisation tax registration (e.g. GST). Configured by the platform operator only;
 * fees are treated as tax-inclusive so dues never change when a rate is set.
 */

function oxyfitLoadTaxSettings(PDO $db, string $instId): array {
    $row = [];
    try {
        $stmt = $db->prepare("SELECT taxEnabled, taxLabel, taxId, taxRate, legalName, name FROM institutions WHERE id = ? LIMIT 1");
        $stmt->execute([$instId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $row = [];
    }
    $rate = round((float)($row['taxRate'] ?? 0), 2);
    return [
        'enabled' => ((int)($row['taxEnabled'] ?? 0)) === 1 && $rate > 0,
        'label' => trim((string)($row['taxLabel'] ?? '')) ?: 'GST',
        'taxId' => trim((string)($row['taxId'] ?? '')),
        'rate' => $rate,
        'legalName' => trim((string)($row['legalName'] ?? '')) ?: trim((string)($row['name'] ?? '')),
        'inclusive' => true,
    ];
}

/** Split a tax-inclusive amount into taxable value and tax. */
function oxyfitTaxBreakdown(float $grossAmount, array $tax): array {
    if (empty($tax['enabled']) || (float)$tax['rate'] <= 0 || $grossAmount <= 0) {
        return ['taxable' => round($grossAmount, 2), 'tax' => 0.0];
    }
    $rate = (float)$tax['rate'];
    $taxable = round($grossAmount * 100 / (100 + $rate), 2);
    return ['taxable' => $taxable, 'tax' => round($grossAmount - $taxable, 2)];
}

function oxyfitValidateTaxInput(array $body): array {
    $enabled = filter_var($body['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $label = strtoupper(trim((string)($body['label'] ?? 'GST')));
    if ($label === '' || !preg_match('/^[A-Z][A-Z0-9 \/-]{0,19}$/', $label)) {
        return ['ok' => false, 'error' => 'Tax name must be 1–20 letters, e.g. GST or VAT.'];
    }
    $taxId = strtoupper(preg_replace('/\s+/', '', (string)($body['taxId'] ?? '')));
    $rateRaw = $body['rate'] ?? 0;
    if (!is_numeric($rateRaw)) return ['ok' => false, 'error' => 'Tax rate must be a number.'];
    $rate = round((float)$rateRaw, 2);
    if ($rate < 0 || $rate > 50) return ['ok' => false, 'error' => 'Tax rate must be between 0 and 50%.'];
    if ($enabled) {
        if ($taxId === '') return ['ok' => false, 'error' => 'Tax registration number is required to enable tax.'];
        if ($rate <= 0) return ['ok' => false, 'error' => 'Tax rate must be greater than 0 to enable tax.'];
    }
    if ($taxId !== '') {
        if ($label === 'GST' && !preg_match('/^\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $taxId)) {
            return ['ok' => false, 'error' => 'GSTIN must be 15 characters, e.g. 27ABCDE1234F1Z5.'];
        }
        if (!preg_match('/^[A-Z0-9\/-]{5,30}$/', $taxId)) {
            return ['ok' => false, 'error' => 'Tax registration number may only contain letters, digits, / and -.'];
        }
    }
    $legalName = mb_substr(trim(strip_tags((string)($body['legalName'] ?? ''))), 0, 150);
    return ['ok' => true, 'enabled' => $enabled ? 1 : 0, 'label' => $label, 'taxId' => $taxId, 'rate' => $rate, 'legalName' => $legalName];
}

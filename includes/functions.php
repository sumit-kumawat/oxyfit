<?php
// OxyFit Manager - Application Helper Functions, Audit Logging & Utilities

require_once __DIR__ . '/db.php';

function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonError($message, $statusCode = 400, $extra = []) {
    jsonResponse(array_merge(['success' => false, 'error' => $message], $extra), $statusCode);
}

function getJsonBody() {
    $raw = file_get_contents('php://input');
    if (empty($raw)) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function getClientIp() {
    return $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
}

function getClientUserAgent() {
    return substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown', 0, 250);
}

// Rate Limiting Helper (Database-backed sliding window)
function isRateLimitExceeded($key, $maxHits = 20, $windowSeconds = 60) {
    $db = getDB();
    if (!$db) return false;
    $now = time();
    try {
        $stmt = $db->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row || ($now - (int)$row['windowStart']) >= $windowSeconds) {
            return false;
        }
        return ((int)$row['hits'] >= $maxHits);
    } catch (Throwable $e) {
        return false;
    }
}

function clearRateLimit($key) {
    $db = getDB();
    if (!$db) return;
    try {
        $db->prepare("DELETE FROM rate_limits WHERE rateKey = ?")->execute([$key]);
    } catch (Throwable $e) {}
}

function checkRateLimit($key, $maxHits = 20, $windowSeconds = 60) {
    $db = getDB();
    if (!$db) return true;
    $now = time();
    try {
        $stmt = $db->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row || ($now - (int)$row['windowStart']) >= $windowSeconds) {
            $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)"
                : "INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)";
            $db->prepare($sql)->execute([$key, $now]);
            return true;
        }
        if ((int)$row['hits'] >= $maxHits) {
            return false;
        }
        $db->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE rateKey = ?")->execute([$key]);
        return true;
    } catch (Throwable $e) {
        return true;
    }
}

// Secure Single-Use CAPTCHA Generator & Verifier
function generateCaptcha() {
    if (session_status() === PHP_SESSION_NONE) @session_start();
    $num1 = random_int(2, 15);
    $num2 = random_int(1, 12);
    $answer = $num1 + $num2;
    $token = bin2hex(random_bytes(16));
    $expiresAt = time() + 600; // 10 minutes

    $_SESSION['captcha_' . $token] = ['ans' => $answer, 'exp' => $expiresAt];

    // Also persist in DB config table so stateless/API clients work reliably
    $db = getDB();
    if ($db) {
        try {
            $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO config (`key`, `value`) VALUES (?, ?)"
                : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
            $db->prepare($sql)->execute(['captcha_' . $token, json_encode(['ans' => $answer, 'exp' => $expiresAt])]);
        } catch (Throwable $e) {}
    }

    return [
        'success' => true,
        'token' => $token,
        'captchaToken' => $token,
        'question' => "What is {$num1} + {$num2}?",
        'num1' => $num1,
        'num2' => $num2
    ];
}

function verifyCaptcha($token, $answer) {
    $token = trim((string)$token);
    if ($token === '' || !is_numeric($answer)) {
        return false;
    }
    if (session_status() === PHP_SESSION_NONE) @session_start();
    $key = 'captcha_' . $token;
    $now = time();

    if (isset($_SESSION[$key]) && is_array($_SESSION[$key])) {
        $rec = $_SESSION[$key];
        unset($_SESSION[$key]);
        $db = getDB();
        if ($db) {
            try { $db->prepare("DELETE FROM config WHERE `key` = ?")->execute([$key]); } catch (Throwable $e) {}
        }
        return ($now <= (int)$rec['exp']) && ((int)$answer === (int)$rec['ans']);
    }

    $db = getDB();
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = ?");
            $stmt->execute([$key]);
            $row = $stmt->fetch();
            if ($row && !empty($row['value'])) {
                $db->prepare("DELETE FROM config WHERE `key` = ?")->execute([$key]);
                $rec = json_decode($row['value'], true);
                if (is_array($rec) && $now <= (int)($rec['exp'] ?? 0)) {
                    return (int)$answer === (int)($rec['ans'] ?? -9999);
                }
            }
        } catch (Throwable $e) {}
    }

    return false;
}

// Ecosystem ID Format Configuration & Generator (e.g. OXYFITB001STDYYYYMM001)
function getDefaultEcosystemIdConfig() {
    return [
        'orgPrefix' => 'OXYFIT',
        'branchPrefix' => 'B',
        'branchDigits' => 3,
        'dateFormat' => 'YYYYMM',
        'seqDigits' => 3,
        'entities' => [
            'staff' => 'STF',
            'student' => 'STD',
            'ticket' => 'TKT',
            'admission' => 'ADM',
            'exam' => 'EXM',
            'invoice' => 'INV',
            'expense' => 'EXP',
            'ledger' => 'LED',
            'salary' => 'SAL'
        ]
    ];
}

function getEcosystemIdConfig(?PDO $db = null) {
    $cfg = getDefaultEcosystemIdConfig();
    $db = $db ?: getDB();
    if ($db) {
        try {
            $raw = $db->query("SELECT `value` FROM config WHERE `key` = 'id_format_config' LIMIT 1")->fetchColumn();
            if ($raw) {
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded)) {
                    $cfg['orgPrefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['orgPrefix'] ?? $cfg['orgPrefix']))) ?: 'OXYFIT';
                    $cfg['branchPrefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['branchPrefix'] ?? $cfg['branchPrefix']))) ?: 'B';
                    $cfg['branchDigits'] = max(1, min(5, (int)($decoded['branchDigits'] ?? $cfg['branchDigits'])));
                    $df = strtoupper(trim((string)($decoded['dateFormat'] ?? $cfg['dateFormat'])));
                    $cfg['dateFormat'] = in_array($df, ['YYYYMM', 'YYYY', 'YYMM', 'YYYYMMDD', 'NONE'], true) ? $df : 'YYYYMM';
                    $cfg['seqDigits'] = max(2, min(6, (int)($decoded['seqDigits'] ?? $cfg['seqDigits'])));
                    if (!empty($decoded['entities']) && is_array($decoded['entities'])) {
                        foreach ($cfg['entities'] as $k => $defCode) {
                            $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['entities'][$k] ?? $defCode)));
                            if ($v !== '') $cfg['entities'][$k] = $v;
                        }
                    }
                }
            }
        } catch (Throwable $e) {}
    }
    return $cfg;
}

function saveEcosystemIdConfig(PDO $db, array $input) {
    $base = getEcosystemIdConfig($db);
    if (isset($input['orgPrefix'])) {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['orgPrefix']));
        if ($v !== '') $base['orgPrefix'] = substr($v, 0, 10);
    }
    if (isset($input['branchPrefix'])) {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['branchPrefix']));
        $base['branchPrefix'] = substr($v, 0, 6);
    }
    if (isset($input['branchDigits'])) {
        $base['branchDigits'] = max(1, min(5, (int)$input['branchDigits']));
    }
    if (isset($input['dateFormat'])) {
        $df = strtoupper(trim((string)$input['dateFormat']));
        $base['dateFormat'] = in_array($df, ['YYYYMM', 'YYYY', 'YYMM', 'YYYYMMDD', 'NONE'], true) ? $df : 'YYYYMM';
    }
    if (isset($input['seqDigits'])) {
        $base['seqDigits'] = max(2, min(6, (int)$input['seqDigits']));
    }
    if (!empty($input['entities']) && is_array($input['entities'])) {
        foreach ($base['entities'] as $k => $cur) {
            if (isset($input['entities'][$k])) {
                $ev = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['entities'][$k]));
                if ($ev !== '') $base['entities'][$k] = substr($ev, 0, 8);
            }
        }
    }
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
    $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('id_format_config', ?)")
       ->execute([json_encode($base)]);
    return $base;
}

function resolveBranchSerialCode(?PDO $db, $branchId = 'HQ', $institutionId = 'inst_default', ?array $cfg = null) {
    $cfg = $cfg ?: getEcosystemIdConfig($db);
    $bPrefix = $cfg['branchPrefix'] ?? 'B';
    $bDigits = (int)($cfg['branchDigits'] ?? 3);
    $cleanBranch = trim((string)$branchId);
    if ($cleanBranch === '' || strcasecmp($cleanBranch, 'all') === 0 || strcasecmp($cleanBranch, 'HQ') === 0) {
        return $bPrefix . str_pad('1', $bDigits, '0', STR_PAD_LEFT);
    }
    $db = $db ?: getDB();
    if ($db) {
        try {
            $st = $db->prepare("SELECT id, code, serialCode FROM branches WHERE (code = ? OR id = ?) AND institutionId = ? LIMIT 1");
            $st->execute([$cleanBranch, $cleanBranch, $institutionId]);
            $row = $st->fetch();
            if ($row && !empty($row['serialCode'])) {
                $sc = strtoupper(trim((string)$row['serialCode']));
                if (preg_match('/(\d+)$/', $sc, $m)) {
                    return $bPrefix . str_pad((string)((int)$m[1]), $bDigits, '0', STR_PAD_LEFT);
                }
                return $sc;
            }
            $all = $db->query("SELECT id, code, serialCode FROM branches ORDER BY CASE WHEN UPPER(code) = 'HQ' OR id = 'HQ' THEN 0 ELSE 1 END ASC, createdAt ASC, id ASC")->fetchAll();
            foreach ($all as $idx => $b) {
                if (strcasecmp((string)$b['code'], $cleanBranch) === 0 || strcasecmp((string)$b['id'], $cleanBranch) === 0) {
                    $num = $idx + 1;
                    $serial = $bPrefix . str_pad((string)$num, $bDigits, '0', STR_PAD_LEFT);
                    try { $db->prepare("UPDATE branches SET serialCode = ? WHERE id = ?")->execute([$serial, $b['id']]); } catch (Throwable $ue) {}
                    return $serial;
                }
            }
        } catch (Throwable $e) {}
    }
    if (preg_match('/^B(\d+)$/i', $cleanBranch, $m)) {
        return $bPrefix . str_pad((string)((int)$m[1]), $bDigits, '0', STR_PAD_LEFT);
    }
    return $bPrefix . str_pad('1', $bDigits, '0', STR_PAD_LEFT);
}

function buildEcosystemDateSegment($dateFormat) {
    switch (strtoupper((string)$dateFormat)) {
        case 'YYYY': return date('Y');
        case 'YYMM': return date('ym');
        case 'YYYYMMDD': return date('Ymd');
        case 'NONE': return '';
        case 'YYYYMM':
        default: return date('Ym');
    }
}

function generateFormattedEcosystemId(?PDO $db, $entityKey, $branchId = 'HQ', $institutionId = 'inst_default') {
    $db = $db ?: getDB();
    $cfg = getEcosystemIdConfig($db);
    $org = $cfg['orgPrefix'] ?? 'OXYFIT';
    $branchSeg = resolveBranchSerialCode($db, $branchId ?: 'HQ', $institutionId ?: 'inst_default', $cfg);
    $entCode = $cfg['entities'][$entityKey] ?? strtoupper(substr($entityKey, 0, 3));
    $dateSeg = buildEcosystemDateSegment($cfg['dateFormat'] ?? 'YYYYMM');
    $seqDigits = max(2, min(6, (int)($cfg['seqDigits'] ?? 3)));
    $prefix = "{$org}{$branchSeg}{$entCode}{$dateSeg}";

    $tableMap = [
        'student' => ['students', 'studentId'],
        'staff' => ['users', 'staffId'],
        'ticket' => ['support_tickets', 'ticketId'],
        'admission' => ['pending_admissions', 'applicationId'],
        'exam' => ['belt_exams', 'examAppId'],
        'invoice' => ['financials', 'invoiceId'],
        'expense' => ['expenses', 'expenseId'],
        'ledger' => ['financial_ledger', 'entryNo'],
        'salary' => ['staff_salaries', 'invoiceId']
    ];

    $maxSeq = 0;
    if ($db && isset($tableMap[$entityKey])) {
        [$tbl, $col] = $tableMap[$entityKey];
        try {
            $stmt = $db->prepare("SELECT {$col} FROM {$tbl} WHERE {$col} LIKE ?");
            $stmt->execute([$prefix . '%']);
            foreach ($stmt->fetchAll() as $r) {
                $val = (string)($r[$col] ?? '');
                if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/i', $val, $m)) {
                    $num = (int)$m[1];
                    if ($num > $maxSeq) $maxSeq = $num;
                }
            }
        } catch (Throwable $e) {}
    }

    return $prefix . str_pad((string)($maxSeq + 1), $seqDigits, '0', STR_PAD_LEFT);
}

// ID Generators
function generateUuid($prefix = 'id') {
    return $prefix . '_' . bin2hex(random_bytes(8));
}

function generateStudentId($institutionId = 'inst_default', $branchId = 'HQ') {
    return generateFormattedEcosystemId(getDB(), 'student', $branchId, $institutionId);
}

function generateInvoiceNo($studentId = '', $branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'invoice', $branchId, $institutionId);
}

function generateStaffId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'staff', $branchId, $institutionId);
}

function generateStaffInvoiceNo($staffId = '', $branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'salary', $branchId, $institutionId);
}

function generateLedgerEntryNo($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'ledger', $branchId, $institutionId);
}

function generateAdmissionId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'admission', $branchId, $institutionId);
}

function generateBeltExamId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'exam', $branchId, $institutionId);
}

function generateExpenseId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'expense', $branchId, $institutionId);
}

function generateSlug($text) {
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    return ($slug ?: 'form') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
}

// Validate Optional or Required Email Strictly
function validateEmailValue($email, $required = false) {
    $email = trim((string)$email);
    if ($email === '') {
        return $required ? ['valid' => false, 'error' => 'Email address is required.', 'email' => ''] : ['valid' => true, 'email' => ''];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['valid' => false, 'error' => 'Please enter a valid email address.', 'email' => $email];
    }
    return ['valid' => true, 'email' => strtolower($email)];
}

// Validate Aadhaar (12 digits), PAN (10-char official format), Passport (1 letter + 7 digits)
function validateGovIdNumber($govIdType, $govIdNumber) {
    $type = strtolower(trim((string)$govIdType));
    $raw = strtoupper(trim((string)$govIdNumber));
    $compact = preg_replace('/\s+/', '', $raw);
    if ($compact === '') {
        return ['valid' => false, 'error' => 'Government ID Number is required.', 'normalized' => ''];
    }
    if (strpos($type, 'aadhaar') !== false || strpos($type, 'aadhar') !== false) {
        if (!preg_match('/^\d{12}$/', $compact)) {
            return ['valid' => false, 'error' => 'Aadhaar number must be exactly 12 digits (no letters or special characters).', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    if (strpos($type, 'pan') !== false) {
        if (!preg_match('/^[A-Z]{3}[PCHFATBLJG][A-Z](?!0000)\d{4}[A-Z]$/', $compact)) {
            return ['valid' => false, 'error' => 'PAN must be 10 characters: 3 letters (AAA-ZZZ), 4th holder status (P/C/H/F/A/T/B/L/J/G), 5th surname initial, 4 sequential digits (0001-9999), and 1 check letter.', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    if (strpos($type, 'passport') !== false) {
        if (!preg_match('/^[A-Z]\d{7}$/', $compact)) {
            return ['valid' => false, 'error' => 'Passport number must be 8 characters: 1 uppercase letter followed by 7 digits.', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    return ['valid' => true, 'normalized' => $compact];
}

// Auto-generate Unique Username from Full Name
function generateUniqueUsername(?PDO $db, $fullName) {
    $clean = strtolower(trim((string)$fullName));
    $parts = preg_split('/\s+/', preg_replace('/[^a-z0-9\s]/', '', $clean));
    $parts = array_values(array_filter($parts ?: []));
    $base = count($parts) >= 2 ? ($parts[0] . '.' . $parts[count($parts) - 1]) : ($parts[0] ?? 'member');
    $base = substr(preg_replace('/[^a-z0-9.]/', '', $base), 0, 24) ?: 'member';
    if (in_array($base, ['root', 'admin', 'super_admin'], true)) {
        $base .= '.user';
    }
    if (!$db) {
        return $base . rand(10, 99);
    }
    $candidate = $base;
    $seq = 1;
    $chk = $db->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)");
    while (true) {
        $chk->execute([$candidate]);
        if ((int)$chk->fetchColumn() === 0 && !in_array($candidate, ['root', 'admin'], true)) {
            return $candidate;
        }
        $seq++;
        $candidate = substr($base, 0, 20) . $seq;
    }
}

// Unique Support Ticket ID Generator
function generateSupportTicketId(?PDO $db, $branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId($db ?: getDB(), 'ticket', $branchId, $institutionId);
}

// Activity Logging
function logActivity($title, $subtitle, $type = 'system', $user = '', $action = '', $institutionId = 'inst_default', $branchId = 'HQ', $userId = null, $isPrivateRoot = null) {
    $db = getDB();
    if (!$db) return;
    $id = (string)(time() . random_int(100, 999));
    $timestamp = date('d/m/Y, h:i A');
    if ($isPrivateRoot === null) {
        $isPrivateRoot = (strtolower(trim((string)$user)) === 'root' || $userId === 'root_0') ? 1 : 0;
    }
    try {
        $stmt = $db->prepare("INSERT INTO activity_logs (id, institutionId, branchId, userId, title, subtitle, timestamp, type, user, action, isRead, isPrivateRoot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)");
        $stmt->execute([$id, $institutionId, $branchId, $userId, $title, $subtitle, $timestamp, $type, $user, $action, (int)$isPrivateRoot]);
    } catch (Throwable $e) {}
}

// Comprehensive Audit Trail Logging
function logAudit($module, $action, $entityType, $entityId, $summary, $details = [], $actor = null, $institutionId = null, $branchId = null) {
    $db = getDB();
    if (!$db) return;
    $id = generateUuid('aud');
    $instId = $institutionId ?: ($actor['institutionId'] ?? 'inst_default');
    $brId = $branchId ?: ($actor['activeBranchId'] ?? ($actor['branchId'] ?? 'HQ'));
    $actorId = $actor['id'] ?? null;
    $actorUsername = $actor['username'] ?? 'system';
    $actorRole = $actor['role'] ?? 'system';
    $isPrivateRoot = (strtolower((string)$actorUsername) === 'root' || in_array(strtolower((string)$actorRole), ['root', 'super_admin'], true)) ? 1 : 0;

    try {
        $stmt = $db->prepare("INSERT INTO audit_logs (id, institutionId, branchId, actorUserId, actorUsername, actorRole, module, action, entityType, entityId, summary, detailsJson, ipAddress, userAgent, isPrivateRoot, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $id,
            $instId,
            $brId,
            $actorId,
            $actorUsername,
            $actorRole,
            $module,
            $action,
            $entityType,
            (string)$entityId,
            $summary,
            json_encode($details),
            getClientIp(),
            getClientUserAgent(),
            $isPrivateRoot,
            date('c')
        ]);
    } catch (Throwable $e) {
        error_log('[Audit Log Warning] ' . $e->getMessage());
    }
}

// Validate External HTTP/HTTPS URL Strictly (blocks SSRF against private/loopback/link-local IPs)
function isSafeExternalHttpUrl($url, $requireHttps = false) {
    $url = trim((string)$url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($requireHttps ? ($scheme !== 'https') : !in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local') {
        return false;
    }
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : @gethostbyname($host);
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

// Validate & Sanitize Base64 or File Upload Payload (with Magic-Byte Verification)
function validateUploadedFileData($dataUri, $maxBytes = 5242880, $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']) {
    if (empty($dataUri)) return ['valid' => true, 'data' => ''];
    if (strpos($dataUri, 'https://') === 0 || strpos($dataUri, 'http://') === 0) {
        if (!filter_var($dataUri, FILTER_VALIDATE_URL)) {
            return ['valid' => false, 'error' => 'Invalid URL format.'];
        }
        return ['valid' => true, 'data' => $dataUri];
    }
    if (!preg_match('/^data:([a-zA-Z0-9\/+.-]+);base64,(.+)$/s', $dataUri, $m)) {
        return ['valid' => false, 'error' => 'Invalid file format.'];
    }
    $mime = strtolower($m[1]);
    if (!in_array($mime, $allowedMimes, true)) {
        return ['valid' => false, 'error' => "Unsupported file type ({$mime})."];
    }
    $decoded = base64_decode($m[2], true);
    if ($decoded === false || strlen($decoded) > $maxBytes) {
        return ['valid' => false, 'error' => 'File exceeds maximum allowed size (' . round($maxBytes / 1048576, 1) . 'MB).'];
    }
    // Verify file signature magic bytes to block spoofed HTML/script payloads
    if ($mime === 'image/jpeg' && substr($decoded, 0, 3) !== "\xFF\xD8\xFF") {
        return ['valid' => false, 'error' => 'Invalid JPEG file signature.'];
    }
    if ($mime === 'image/png' && substr($decoded, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return ['valid' => false, 'error' => 'Invalid PNG file signature.'];
    }
    if ($mime === 'image/webp' && (substr($decoded, 0, 4) !== 'RIFF' || substr($decoded, 8, 4) !== 'WEBP')) {
        return ['valid' => false, 'error' => 'Invalid WebP file signature.'];
    }
    if ($mime === 'application/pdf' && strpos(ltrim(substr($decoded, 0, 16)), '%PDF-') !== 0) {
        return ['valid' => false, 'error' => 'Invalid PDF file signature.'];
    }
    return ['valid' => true, 'data' => $dataUri, 'mime' => $mime, 'size' => strlen($decoded)];
}

// Neutralize CSV Spreadsheet Formula Injection (DDE / Excel Formula Execution)
function sanitizeCsvCell($val) {
    if ($val === null) return '';
    $s = (string)$val;
    if ($s === '') return '';
    $first = $s[0];
    if ($first === '=' || $first === '+' || $first === '@' || $first === "\t" || $first === "\r") {
        return "'" . $s;
    }
    if ($first === '-' && !preg_match('/^-\d+(\.\d+)?$/', $s)) {
        return "'" . $s;
    }
    return $s;
}

// CSV / Excel Export Helpers
function outputCsvDownload($filename, array $headers, array $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('sanitizeCsvCell', $headers));
    foreach ($rows as $row) {
        fputcsv($out, array_map('sanitizeCsvCell', $row));
    }
    fclose($out);
    exit;
}

function outputExcelDownload($filename, $sheetTitle, array $headers, array $rows) {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";
    echo '<Worksheet ss:Name="' . htmlspecialchars(substr($sheetTitle, 0, 31)) . '"><Table>' . "\n";
    echo '<Row>';
    foreach ($headers as $h) {
        echo '<Cell><Data ss:Type="String">' . htmlspecialchars((string)$h) . '</Data></Cell>';
    }
    echo "</Row>\n";
    foreach ($rows as $row) {
        echo '<Row>';
        foreach ($row as $cell) {
            $type = is_numeric($cell) && !preg_match('/^0\d+/', (string)$cell) ? 'Number' : 'String';
            echo '<Cell><Data ss:Type="' . $type . '">' . htmlspecialchars((string)($cell ?? '')) . '</Data></Cell>';
        }
        echo "</Row>\n";
    }
    echo "</Table></Worksheet></Workbook>";
    exit;
}

// Centralised Belt Examination Portal Visibility & Access Gate
function getBeltExamGateStatus(?PDO $db, $institutionId = null) {
    if (!$db) {
        return ['enabled' => false, 'reason' => 'Database connection unavailable.'];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}

    $globalActive = (($cfg['beltExamEnabled'] ?? 'false') === 'true') && (($cfg['belt_exam_active'] ?? '0') === '1');
    if (!$globalActive) {
        return ['enabled' => false, 'reason' => 'Belt Examination applications are currently disabled by administration.'];
    }

    if ($institutionId) {
        try {
            $stmt = $db->prepare("SELECT beltExamEnabled FROM institutions WHERE id = ?");
            $stmt->execute([$institutionId]);
            $instVal = $stmt->fetchColumn();
            if ($instVal !== false && $instVal !== null && (int)$instVal === 0) {
                return ['enabled' => false, 'reason' => 'Belt Examination portal is disabled for this institution.'];
            }
        } catch (Throwable $e) {}
    }

    $beltExamExpiry = $cfg['beltExamExpiry'] ?? '';
    if (!empty($beltExamExpiry) && strtotime($beltExamExpiry . ' 23:59:59') < time()) {
        return ['enabled' => false, 'reason' => 'Exam application deadline has passed.'];
    }

    $beltExamLimit = (int)($cfg['beltExamLimit'] ?? 0);
    if ($beltExamLimit > 0) {
        $beltExamCount = (int)$db->query("SELECT COUNT(*) FROM belt_exams")->fetchColumn();
        if ($beltExamCount >= $beltExamLimit) {
            return ['enabled' => false, 'reason' => 'Maximum exam application limit reached.'];
        }
    }

    return ['enabled' => true, 'reason' => null];
}

/**
 * Increment MAJOR.MINOR.PATCH using strict 0-9 counter rollover per segment
 * (e.g. 1.4.6 -> 1.4.7, 1.4.9 -> 1.5.0, 1.9.9 -> 2.0.0).
 */
function incrementSemanticVersion($currentVersion, $bumpType = 'patch') {
    $clean = ltrim(trim((string)$currentVersion), 'vV');
    $parts = array_map('intval', explode('.', $clean));
    while (count($parts) < 3) {
        $parts[] = 0;
    }
    [$major, $minor, $patch] = array_slice($parts, 0, 3);
    $type = strtolower(trim((string)$bumpType));

    if ($type === 'major') {
        $major++;
        $minor = 0;
        $patch = 0;
    } elseif ($type === 'minor') {
        $minor++;
        $patch = 0;
        if ($minor >= 10) {
            $minor = 0;
            $major++;
        }
    } else {
        $patch++;
        if ($patch >= 10) {
            $patch = 0;
            $minor++;
            if ($minor >= 10) {
                $minor = 0;
                $major++;
            }
        }
    }

    return "{$major}.{$minor}.{$patch}";
}

/**
 * Parse multiline or delimited release notes into concise short bullet points.
 */
function parseReleaseBulletPoints($notesText, $limit = 8) {
    $raw = str_replace(["\r\n", "\r"], "\n", trim((string)$notesText));
    if ($raw === '') {
        return [];
    }
    $lines = preg_split('/\n+|(?<=[.;])\s+(?=[A-Z0-9])/', $raw) ?: [];
    $points = [];
    foreach ($lines as $line) {
        $cleaned = trim(preg_replace('/^[\s\-\*\•\d\.)]+/', '', (string)$line));
        if ($cleaned !== '') {
            if (mb_strlen($cleaned) > 280) {
                $cleaned = rtrim(mb_substr($cleaned, 0, 277)) . '...';
            }
            $points[] = $cleaned;
        }
        if (count($points) >= $limit) {
            break;
        }
    }
    return $points;
}

/**
 * Persist and retrieve latest short release updates for dynamic update notifications.
 */
function saveReleaseNotesMetadata($version, $title, array $points) {
    $notesFile = __DIR__ . '/../config/release_notes.json';
    $payload = [
        'version' => ltrim((string)$version, 'vV'),
        'title' => trim((string)$title) ?: ('Release v' . ltrim((string)$version, 'vV')),
        'updates' => array_values(array_filter(array_map('trim', $points))),
        'releasedAt' => date('c')
    ];
    @file_put_contents($notesFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function getLatestReleaseUpdateInfo(?PDO $db = null) {
    $notesFile = __DIR__ . '/../config/release_notes.json';
    $fileMeta = null;
    if (file_exists($notesFile)) {
        $decoded = json_decode((string)file_get_contents($notesFile), true);
        if (is_array($decoded)) {
            $fileMeta = $decoded;
        }
    }

    $currentVer = defined('APP_VERSION') ? ltrim((string)APP_VERSION, 'vV') : '1.4.6';
    $dbRow = null;
    if ($db) {
        try {
            $vStmt = $db->prepare("SELECT version, title, notes, releasedAt FROM version_history WHERE version = ? LIMIT 1");
            $vStmt->execute([$currentVer]);
            $dbRow = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (!$dbRow) {
                $dbRow = $db->query("SELECT version, title, notes, releasedAt FROM version_history ORDER BY releasedAt DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {}
    }

    $fileVer = ltrim((string)($fileMeta['version'] ?? ''), 'vV');
    $fileTs = !empty($fileMeta['releasedAt']) ? strtotime((string)$fileMeta['releasedAt']) : 0;
    $dbTs = !empty($dbRow['releasedAt']) ? strtotime((string)$dbRow['releasedAt']) : 0;
    $dbHasLegacyProse = $dbRow && strpos((string)($dbRow['notes'] ?? ''), 'Separated RBAC Policy & User Management, introduced Root vs Tenant Admin isolation') === 0;
    $preferFile = $fileMeta && !empty($fileMeta['updates']) && is_array($fileMeta['updates']) && (
        $dbHasLegacyProse ||
        !$dbRow ||
        ($fileVer === $currentVer && ($fileTs >= $dbTs || count($fileMeta['updates']) > count(parseReleaseBulletPoints($dbRow['notes'] ?? ''))))
    );

    $title = '';
    $updates = [];
    $releasedAt = date('c');

    if ($preferFile) {
        $title = trim((string)($fileMeta['title'] ?? ''));
        $updates = array_slice(array_values(array_filter(array_map('strval', $fileMeta['updates']))), 0, 8);
        $releasedAt = $fileMeta['releasedAt'] ?? $releasedAt;
    } elseif ($dbRow && (!empty($dbRow['notes']) || !empty($dbRow['title']))) {
        $title = trim((string)($dbRow['title'] ?? ''));
        $updates = parseReleaseBulletPoints($dbRow['notes'] ?? '');
        $releasedAt = $dbRow['releasedAt'] ?? $releasedAt;
    }

    if (empty($updates) && $fileMeta && !empty($fileMeta['updates']) && is_array($fileMeta['updates'])) {
        $title = $title ?: trim((string)($fileMeta['title'] ?? ''));
        $updates = array_slice(array_values(array_filter(array_map('strval', $fileMeta['updates']))), 0, 8);
        $releasedAt = $fileMeta['releasedAt'] ?? $releasedAt;
    }

    if ($title === '') {
        $title = "Platform Release v{$currentVer}";
    }
    if (empty($updates)) {
        $updates = ["Updated platform release v{$currentVer}"];
    }

    return [
        'version' => $currentVer,
        'title' => $title,
        'updates' => $updates,
        'releasedAt' => $releasedAt
    ];
}

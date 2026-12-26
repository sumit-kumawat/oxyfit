<?php
// OxyFit - Application Helper Functions, Audit Logging & Utilities

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_categories.php';
foreach ([__DIR__ . '/../public/_domains.php', __DIR__ . '/../config/_domains.php'] as $oxyDomainFile) {
    if (is_file($oxyDomainFile)) { require_once $oxyDomainFile; break; }
}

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
    // Only trust X-Forwarded-For when the direct peer is a loopback/private proxy and the
    // operator explicitly opted in via OXYFIT_TRUSTED_PROXIES (prevents rate-limit bypass).
    $remote = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $trusted = array_filter(array_map('trim', explode(',', (string)(getenv('OXYFIT_TRUSTED_PROXIES') ?: ''))));
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '' && in_array($remote, $trusted, true)) {
        $first = trim(explode(',', $xff)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    // Local reverse proxy on the same host (loopback only). Do not trust arbitrary
    // private LAN peers, which would let any local client spoof the rate-limit IP.
    $isLoopback = ($remote === '::1' || $remote === '0:0:0:0:0:0:0:1' || strpos($remote, '127.') === 0);
    if ($xff !== '' && $isLoopback) {
        $first = trim(explode(',', $xff)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    return $remote;
}

// ==========================================
// CSRF Protection (Double-Submit Cookie + Header)
// ==========================================
function getOrCreateCsrfToken($rotate = false) {
    $existing = (string)($_COOKIE['oxyfit_csrf'] ?? '');
    if (!$rotate && preg_match('/^[a-f0-9]{64}$/', $existing)) {
        return $existing;
    }
    $token = bin2hex(random_bytes(32));
    if (php_sapi_name() !== 'cli' && !headers_sent()) {
        $secure = function_exists('oxyfit_is_https') ? oxyfit_is_https() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        @setcookie('oxyfit_csrf', $token, [
            'expires' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax'
        ]);
        header('X-CSRF-Token: ' . $token);
    }
    $_COOKIE['oxyfit_csrf'] = $token;
    return $token;
}

/**
 * True when a cookie-less request from the OxyFit product website (its own domain) targets one
 * of the public website endpoints. Extra origins: OXYFIT_PRODUCT_SITE_ORIGINS (comma separated).
 */
function oxyfitIsProductWebsiteRequest(): bool {
    $origin = rtrim(trim((string)($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
    if ($origin === '' || !empty($_COOKIE['oxyfit_session'])) return false;
    $domain = oxyfitDomainConfig();
    $allowed = [$domain['publicUrl'], 'https://' . $domain['publicBareHost']];
    foreach (explode(',', (string)(getenv('OXYFIT_PRODUCT_SITE_ORIGINS') ?: '')) as $extra) {
        $extra = rtrim(trim($extra), '/');
        if ($extra !== '') $allowed[] = $extra;
    }
    if (!in_array(strtolower($origin), array_map('strtolower', array_unique($allowed)), true)) return false;
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
    return (bool)preg_match('#/api/public/(captcha|contact|enquiry|bug-report)/?$#', $path);
}

function oxyfitRequestOriginMatches($origin) {
    $origin = trim((string)$origin);
    if ($origin === '') return false;
    $parts = @parse_url($origin);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return false;
    if (!empty($parts['user']) || !empty($parts['pass'])) return false;
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return false;
    $host = trim(strtolower((string)$parts['host']), '[]');
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    $hostHeader = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($hostHeader === '') return false;
    $serverHost = $hostHeader;
    $serverPort = null;
    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $hostHeader, $m)) {
        $serverHost = $m[1];
        $serverPort = isset($m[2]) ? (int)$m[2] : null;
    } elseif (substr_count($hostHeader, ':') === 1) {
        [$h, $pt] = explode(':', $hostHeader, 2);
        $serverHost = $h;
        $serverPort = ctype_digit($pt) ? (int)$pt : null;
    }
    $https = function_exists('oxyfit_is_https')
        ? oxyfit_is_https()
        : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    $serverScheme = $https ? 'https' : 'http';
    $serverPortEff = $serverPort !== null ? $serverPort : ($serverScheme === 'https' ? 443 : 80);
    return $host === trim($serverHost, '[]') && $scheme === $serverScheme && $port === $serverPortEff;
}

function verifyCsrfRequest() {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return true;
    }
    // Explicit Bearer-token API calls are not ambient-credential (no CSRF vector).
    // Reject the bypass when the header merely repeats the session cookie token.
    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($authHeader, 'Bearer ') === 0) {
        $bearer = trim(substr($authHeader, 7));
        $sessionCookie = (string)($_COOKIE['oxyfit_session'] ?? '');
        if ($bearer !== '' && !($sessionCookie !== '' && hash_equals($sessionCookie, $bearer))) {
            return true;
        }
    }
    // Cookie-authenticated browser requests MUST present matching CSRF header
    $hasSessionCookie = !empty($_COOKIE['oxyfit_session']);
    if ($hasSessionCookie) {
        $cookieToken = (string)($_COOKIE['oxyfit_csrf'] ?? '');
        $headerToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($cookieToken !== '' && $headerToken !== '' && hash_equals($cookieToken, $headerToken)) {
            return true;
        }
        return false;
    }
    // Unauthenticated mutations: enforce same-origin when browser supplies Origin/Referer
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '' && oxyfitIsProductWebsiteRequest()) {
        return true;
    }
    if ($origin !== '') {
        if (!oxyfitRequestOriginMatches($origin)) {
            return false;
        }
    }
    return true;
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
            // Opportunity to prune expired/churned captcha rows so the config table
            // cannot grow without bound under repeated challenge fetches.
            $pruneStmt = $db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'captcha_%'");
            $rows = $pruneStmt ? $pruneStmt->fetchAll() : [];
            if ($rows) {
                $tracked = [];
                foreach ($rows as $row) {
                    $rec = json_decode((string)($row['value'] ?? ''), true);
                    $tracked[] = [
                        'key' => (string)$row['key'],
                        'exp' => is_array($rec) ? (int)($rec['exp'] ?? 0) : 0
                    ];
                }
                usort($tracked, static function ($a, $b) { return $a['exp'] <=> $b['exp']; });
                $maxKeep = 500;
                $total = count($tracked);
                $delStmt = $db->prepare("DELETE FROM config WHERE `key` = ?");
                foreach ($tracked as $idx => $recRow) {
                    if ($recRow['exp'] < time() || ($total - $idx) > $maxKeep) {
                        $delStmt->execute([$recRow['key']]);
                    }
                }
            }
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
            'salary' => 'SAL',
            'enquiry' => 'ENQ'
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
    if ($cleanBranch === '' || strcasecmp($cleanBranch, 'all') === 0) {
        if (!function_exists('oxyfitResolveDefaultBranchId')) {
            require_once __DIR__ . '/services/identifiers.php';
        }
        if (function_exists('oxyfitResolveDefaultBranchId')) {
            $cleanBranch = oxyfitResolveDefaultBranchId($db, $institutionId);
        } else {
            $cleanBranch = 'HQ';
        }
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
    $branchSeg = resolveBranchSerialCode($db, $branchId, $institutionId ?: 'inst_default', $cfg);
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
        'salary' => ['staff_salaries', 'invoiceId'],
        'enquiry' => ['enquiries', 'enquiryId']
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
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'student', $branchId, $institutionId);
}

function generateInvoiceNo($studentId = '', $branchId = 'HQ', $institutionId = 'inst_default') {
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'invoice', $branchId, $institutionId);
}

function generateStaffId($branchId = 'HQ', $institutionId = 'inst_default') {
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'staff', $branchId, $institutionId);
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

/**
 * Resolve a durable actor identity snapshot from the users table when possible.
 * Historical audits keep these snapshotted fields even if the account is later renamed.
 */
function resolveAuditActorSnapshot(?array $actor, ?PDO $db = null): array {
    $snapshot = [
        'id' => $actor['id'] ?? null,
        'username' => trim((string)($actor['username'] ?? 'system')) ?: 'system',
        'name' => trim((string)($actor['name'] ?? '')),
        'role' => trim((string)($actor['role'] ?? 'system')) ?: 'system',
        'institutionId' => $actor['institutionId'] ?? 'inst_default',
        'branchId' => $actor['activeBranchId'] ?? ($actor['branchId'] ?? oxyfitResolveDefaultBranchId($db, $actor['institutionId'] ?? null)),
    ];
    if (!$db || empty($snapshot['id'])) {
        return $snapshot;
    }
    try {
        $stmt = $db->prepare("SELECT id, username, name, role, institutionId, branchId FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(string)$snapshot['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $snapshot['id'] = $row['id'];
            $snapshot['username'] = trim((string)($row['username'] ?? $snapshot['username'])) ?: $snapshot['username'];
            $snapshot['name'] = trim((string)($row['name'] ?? $snapshot['name']));
            $snapshot['role'] = trim((string)($row['role'] ?? $snapshot['role'])) ?: $snapshot['role'];
            if (empty($actor['institutionId'])) {
                $snapshot['institutionId'] = $row['institutionId'] ?? $snapshot['institutionId'];
            }
            if (empty($actor['activeBranchId']) && empty($actor['branchId'])) {
                $snapshot['branchId'] = $row['branchId'] ?? $snapshot['branchId'];
            }
        }
    } catch (Throwable $e) {
        // Keep in-memory actor fields if the lookup fails.
    }
    return $snapshot;
}

// Comprehensive Audit Trail Logging
function logAudit($module, $action, $entityType, $entityId, $summary, $details = [], $actor = null, $institutionId = null, $branchId = null) {
    $db = getDB();
    if (!$db) return;
    $id = generateUuid('aud');
    $snap = resolveAuditActorSnapshot(is_array($actor) ? $actor : null, $db);
    $instId = $institutionId ?: ($snap['institutionId'] ?? 'inst_default');
    $brId = $branchId ?: ($snap['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
    $actorId = $snap['id'];
    $actorUsername = $snap['username'] ?? 'system';
    $actorName = $snap['name'] ?? '';
    $actorRole = $snap['role'] ?? 'system';
    $isPrivateRoot = (strtolower((string)$actorUsername) === 'root' || in_array(strtolower((string)$actorRole), ['root', 'super_admin'], true)) ? 1 : 0;

    $detailsArr = is_array($details) ? $details : ['note' => (string)$details];
    $status = strtolower(trim((string)($detailsArr['status'] ?? ($detailsArr['result'] ?? 'success'))));
    if (!in_array($status, ['success', 'failure', 'failed', 'denied', 'pending', 'error'], true)) {
        $status = 'success';
    }
    if (in_array($status, ['failed', 'denied', 'error'], true)) {
        $status = 'failure';
    }
    $tz = date_default_timezone_get() ?: 'UTC';
    $detailsArr['actorSnapshot'] = [
        'userId' => $actorId,
        'username' => $actorUsername,
        'name' => $actorName,
        'role' => $actorRole,
        'institutionId' => $instId,
        'branchId' => $brId,
    ];
    $detailsArr['timezone'] = $detailsArr['timezone'] ?? $tz;
    $detailsArr['status'] = $status;
    if (!isset($detailsArr['sessionId']) && !empty($_SESSION['token'])) {
        $detailsArr['sessionId'] = substr(hash('sha256', (string)$_SESSION['token']), 0, 16);
    }

    try {
        $cols = 'id, institutionId, branchId, actorUserId, actorUsername, actorRole, module, action, entityType, entityId, summary, detailsJson, ipAddress, userAgent, isPrivateRoot, createdAt';
        $vals = [
            $id, $instId, $brId, $actorId, $actorUsername, $actorRole,
            $module, $action, $entityType, (string)$entityId, $summary,
            json_encode($detailsArr, JSON_UNESCAPED_UNICODE),
            getClientIp(), getClientUserAgent(), $isPrivateRoot, date('c')
        ];
        // Prefer enriched columns when migration has added them.
        try {
            $db->prepare("INSERT INTO audit_logs (id, institutionId, branchId, actorUserId, actorUsername, actorName, actorRole, module, action, entityType, entityId, summary, detailsJson, status, timezone, ipAddress, userAgent, isPrivateRoot, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $id, $instId, $brId, $actorId, $actorUsername, $actorName, $actorRole,
                    $module, $action, $entityType, (string)$entityId, $summary,
                    json_encode($detailsArr, JSON_UNESCAPED_UNICODE),
                    $status, $tz, getClientIp(), getClientUserAgent(), $isPrivateRoot, date('c')
                ]);
            return;
        } catch (Throwable $colErr) {
            // Fall back to legacy schema.
        }
        $stmt = $db->prepare("INSERT INTO audit_logs ({$cols}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute($vals);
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
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        // Resolve IPv4 + IPv6
        $v4 = @gethostbyname($host);
        if (filter_var($v4, FILTER_VALIDATE_IP)) $ips[] = $v4;
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6']) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP)) $ips[] = $rec['ipv6'];
                }
            }
        }
    }
    if (empty($ips)) return false;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

// Validate URL fields for branding/config (allow safe same-site relative paths or http(s) URLs)
function sanitizeConfigUrl($url, $allowRelative = true) {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (strlen($url) > 2048) return '';
    if ($allowRelative && strpos($url, '//') !== 0 && strpos($url, '..') === false && preg_match('/^(\/[A-Za-z0-9._~\-\/% ]*|assets\/[A-Za-z0-9._~\-\/% ]*|uploads\/[A-Za-z0-9._~\-\/% ]*)$/', $url)) {
        return $url;
    }
    if (isSafeExternalHttpUrl($url, false)) {
        return $url;
    }
    return '';
}

// Validate & Sanitize Base64 or File Upload Payload (with Magic-Byte Verification)
function validateUploadedFileData($dataUri, $maxBytes = 5242880, $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']) {
    if (empty($dataUri)) return ['valid' => true, 'data' => ''];
    if (is_string($dataUri) && preg_match('/[\x00-\x1F\x7F"\'<>]/', $dataUri)) {
        return ['valid' => false, 'error' => 'File data contains disallowed characters.'];
    }
    if (is_string($dataUri) && (strpos($dataUri, 'https://') === 0 || strpos($dataUri, 'http://') === 0)) {
        if (!isSafeExternalHttpUrl($dataUri, false)) {
            return ['valid' => false, 'error' => 'URL must be a valid public http(s) address.'];
        }
        $ext = strtolower(pathinfo((string)parse_url($dataUri, PHP_URL_PATH), PATHINFO_EXTENSION));
        $urlMime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][$ext] ?? '';
        if ($urlMime === '' || !in_array($urlMime, $allowedMimes, true)) {
            return ['valid' => false, 'error' => 'URL points to an unsupported file type.'];
        }
        return ['valid' => true, 'data' => $dataUri, 'mime' => $urlMime];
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

/**
 * Validate and normalize uploaded document lists (admission/student documents).
 * Guarantees safe IDs, allowed MIME types and validated image/PDF data URIs or public URLs.
 */
function oxyfitNormalizeDocumentList($raw, int $maxDocs = 10): array {
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) $raw = [];
    $out = [];
    foreach ($raw as $idx => $doc) {
        if (count($out) >= $maxDocs) break;
        if (!is_array($doc)) continue;
        $name = mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '', (string)($doc['name'] ?? ('Document_' . ($idx + 1)))), 0, 120);
        if ($name === '') $name = 'Document_' . ($idx + 1);
        $dataCheck = validateUploadedFileData($doc['data'] ?? '', 5242880);
        if (!$dataCheck['valid']) {
            return ['ok' => false, 'error' => 'Document error: ' . ($dataCheck['error'] ?? 'Invalid file.')];
        }
        $data = (string)($dataCheck['data'] ?? '');
        if ($data === '') continue;
        $id = (string)($doc['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            $id = 'doc_' . substr(bin2hex(random_bytes(8)), 0, 12);
        }
        $type = (string)($dataCheck['mime'] ?? ($doc['type'] ?? 'application/octet-stream'));
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            $type = 'application/octet-stream';
        }
        $out[] = [
            'id' => $id,
            'name' => $name,
            'size' => (int)($doc['size'] ?? ($dataCheck['size'] ?? 0)),
            'type' => $type,
            'data' => $data,
        ];
    }
    return ['ok' => true, 'documents' => $out, 'json' => json_encode($out, JSON_UNESCAPED_UNICODE) ?: '[]'];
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

// Strict allowlist sanitizer for rich HTML stored in email logs / sent via email.
// Removes scripts, event handlers, dangerous URL schemes and unsupported embeds.
function sanitizeRichEmailHtml($html) {
    $html = (string)$html;
    if ($html === '') return '';
    if (strlen($html) > 200000) $html = substr($html, 0, 200000);
    $allowedTags = ['a','b','blockquote','br','caption','code','div','em','h1','h2','h3','h4','h5','h6','hr','i','img','li','ol','p','pre','small','span','strong','sub','sup','table','tbody','td','tfoot','th','thead','tr','u','ul'];
    $allowedAttrs = ['href','src','alt','title','width','height','colspan','rowspan','align','style','target','rel'];
    $safeUrl = static function ($val, $allowMail = false) {
        $v = trim((string)$val);
        if ($v === '') return '';
        if (preg_match('/^\s*(javascript|vbscript|data\s*:\s*text\/html|file):/i', $v)) return '';
        if (preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,[a-z0-9+\/=\s]+$/i', $v)) return $v;
        if (preg_match('#^https?://#i', $v)) return $v;
        if ($allowMail && preg_match('/^(mailto:|tel:|#)/i', $v)) return $v;
        if (preg_match('#^/(?!/)#', $v)) return $v;
        return '';
    };
    if (!class_exists('DOMDocument')) {
        $clean = strip_tags($html, '<' . implode('><', $allowedTags) . '>');
        $clean = preg_replace("/\\s+on[a-z]+\\s*=\\s*(?:\"[^\"]*\"|'[^']*'|[^\\s>]+)/i", '', $clean);
        $clean = preg_replace("/\\b(href|src)\\s*=\\s*([\"'])\\s*(?:javascript|vbscript|data\\s*:\\s*text\\/html)[^\"']*\\2/i", '', $clean);
        return $clean;
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="__oxy_root">' . $html . '</div></body></html>';
    $doc->loadHTML('<?xml encoding="UTF-8">' . $wrapped, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $doc->getElementById('__oxy_root');
    if (!$root) return '';
    $remove = ['script','style','iframe','object','embed','form','input','button','textarea','select','link','meta','base','svg','math','template','noscript'];
    $walk = static function (DOMNode $node) use (&$walk, $allowedTags, $allowedAttrs, $safeUrl, $remove, $doc) {
        $children = [];
        foreach ($node->childNodes as $child) $children[] = $child;
        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, $remove, true)) { $node->removeChild($child); continue; }
                $walk($child);
                if (!in_array($tag, $allowedTags, true)) {
                    while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                    $node->removeChild($child);
                    continue;
                }
                $attrs = [];
                foreach ($child->attributes as $attr) $attrs[] = $attr->name;
                foreach ($attrs as $attrName) {
                    $lower = strtolower($attrName);
                    if (strpos($lower, 'on') === 0 || !in_array($lower, $allowedAttrs, true)) {
                        $child->removeAttribute($attrName);
                        continue;
                    }
                    $val = $child->getAttribute($attrName);
                    if ($lower === 'href' || $lower === 'src') {
                        $cleanUrl = $safeUrl($val, $lower === 'href');
                        if ($cleanUrl === '') $child->removeAttribute($attrName);
                        else $child->setAttribute($attrName, $cleanUrl);
                    } elseif ($lower === 'style') {
                        $style = preg_replace('/expression\s*\(|url\s*\(\s*["\']?\s*javascript:|behavior\s*:|-moz-binding/i', '', $val);
                        $child->setAttribute($attrName, (string)$style);
                    } elseif ($lower === 'target') {
                        $child->setAttribute('target', '_blank');
                        $child->setAttribute('rel', 'noopener noreferrer');
                    }
                }
            } elseif ($child instanceof DOMComment) {
                $node->removeChild($child);
            }
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $child) $out .= $doc->saveHTML($child);
    return $out;
}

// CSV / Excel Export Helpers
function outputCsvDownload($filename, array $headers, array $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('sanitizeCsvCell', $headers), ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($out, array_map('sanitizeCsvCell', $row), ',', '"', '');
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

    $beltGateInstId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
    if ($beltGateInstId) {
        try {
            $stmt = $db->prepare("SELECT beltExamEnabled, businessCategory, enabledModulesJson FROM institutions WHERE id = ?");
            $stmt->execute([$beltGateInstId]);
            $instRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($instRow)) {
                if (isset($instRow['beltExamEnabled']) && $instRow['beltExamEnabled'] !== null && (int)$instRow['beltExamEnabled'] === 0) {
                    return ['enabled' => false, 'reason' => 'Belt Examination portal is disabled for this institution.'];
                }
                if (!function_exists('resolveInstitutionEnabledModules')) {
                    require_once __DIR__ . '/business_categories.php';
                }
                $mods = resolveInstitutionEnabledModules($instRow, $cfg);
                if (is_array($mods) && !in_array('exams', $mods, true)) {
                    return ['enabled' => false, 'reason' => 'The Belt Examination module is disabled for this organisation.'];
                }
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

// Centralised New Admission Portal Visibility & Access Gate
// Defaults to ENABLED when the configuration keys have never been set so the
// public New Admission link and /admission portal work out of the box.
function getNewAdmissionGateStatus(?PDO $db, $institutionId = null) {
    if (!$db) {
        return ['enabled' => false, 'reason' => 'Database connection unavailable.'];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}

    $falsey = static function ($v) {
        if ($v === false || $v === 0 || $v === '0') return true;
        $s = strtolower(trim((string)$v));
        return in_array($s, ['0', 'false', 'off', 'no'], true);
    };

    $explicitOff = (array_key_exists('newAdmissionEnabled', $cfg) && $falsey($cfg['newAdmissionEnabled']))
        || (array_key_exists('new_admission_active', $cfg) && $falsey($cfg['new_admission_active']));
    if ($explicitOff) {
        return ['enabled' => false, 'reason' => 'New admissions are currently disabled by administration.'];
    }

    // Central module availability gate: the admissions module must be enabled for the tenant.
    try {
        if (!function_exists('resolveInstitutionEnabledModules')) {
            require_once __DIR__ . '/business_categories.php';
        }
        $gateInstId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
        $instRow = [];
        try {
            $st = $db->prepare("SELECT businessCategory, enabledModulesJson, status FROM institutions WHERE id = ? LIMIT 1");
            $st->execute([$gateInstId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) $instRow = $row;
        } catch (Throwable $e) {}
        $mods = resolveInstitutionEnabledModules($instRow, $cfg);
        if (is_array($mods) && !in_array('admissions', $mods, true)) {
            return ['enabled' => false, 'reason' => 'The New Admission module is disabled for this organisation.'];
        }
    } catch (Throwable $e) {}

    return ['enabled' => true, 'reason' => null];
}

/**
 * Central module availability check for authenticated backend APIs.
 * Module availability and per-user RBAC permission are deliberately separate checks.
 * Returns ['enabled' => bool, 'reason' => ?string].
 */
function oxyfitGetModuleGateStatus(?PDO $db, $module, $institutionId = null) {
    $mod = strtolower(trim((string)$module));
    if (!$db || $mod === '') {
        return ['enabled' => true, 'reason' => null];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}
    $instId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
    $instRow = [];
    try {
        $st = $db->prepare("SELECT businessCategory, enabledModulesJson, status FROM institutions WHERE id = ? LIMIT 1");
        $st->execute([$instId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) $instRow = $row;
    } catch (Throwable $e) {}
    if (!function_exists('resolveInstitutionEnabledModules')) {
        require_once __DIR__ . '/business_categories.php';
    }
    $mods = resolveInstitutionEnabledModules($instRow, $cfg);
    if (is_array($mods) && !in_array($mod, $mods, true)) {
        return ['enabled' => false, 'reason' => "The {$mod} module is disabled for this organisation."];
    }
    return ['enabled' => true, 'reason' => null];
}

function oxyfitRequireModuleEnabled(?PDO $db, $module, $institutionId = null) {
    $gate = oxyfitGetModuleGateStatus($db, $module, $institutionId);
    if (empty($gate['enabled'])) {
        jsonError($gate['reason'] ?: 'This module is disabled for this organisation.', 403, [
            'code' => 'module_disabled',
            'module' => strtolower(trim((string)$module))
        ]);
    }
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

    $currentVer = defined('APP_VERSION') ? ltrim((string)APP_VERSION, 'vV') : '0.0.0';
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

// ==========================================================================
// SECRET ENCRYPTION AT REST (SMTP passwords, OAuth client secrets)
// ==========================================================================

/**
 * Return the 32-byte application encryption key.
 * Prefers OXYFIT_APP_KEY env var (base64), otherwise auto-generates and
 * stores config/app_key.php (blocked from web by .htaccess config dir rule).
 */
function oxyfitGetAppKey() {
    static $cachedKey = null;
    if ($cachedKey !== null) {
        return $cachedKey;
    }

    $envKey = getenv('OXYFIT_APP_KEY');
    if ((!is_string($envKey) || $envKey === '') && isset($_SERVER['OXYFIT_APP_KEY'])) {
        $envKey = (string)$_SERVER['OXYFIT_APP_KEY'];
    }
    if (is_string($envKey) && $envKey !== '') {
        $decoded = base64_decode($envKey, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $cachedKey = $decoded;
        }
        if (strlen($envKey) === 32) {
            return $cachedKey = $envKey;
        }
    }

    $keyFile = __DIR__ . '/../config/app_key.php';
    if (!file_exists($keyFile)) {
        $newKey = base64_encode(random_bytes(32));
        $php = "<?php\n// Auto-generated application encryption key. Do not commit or share.\nreturn '" . $newKey . "';\n";
        $prevUmask = umask(0077);
        $written = @file_put_contents($keyFile, $php, LOCK_EX);
        umask($prevUmask);
        if ($written === false) {
            @chmod($keyFile, 0600);
        } else {
            @chmod($keyFile, 0600);
        }
    }

    $stored = @include $keyFile;
    if (is_string($stored) && $stored !== '') {
        $decoded = base64_decode($stored, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $cachedKey = $decoded;
        }
        if (strlen($stored) === 32) {
            return $cachedKey = $stored;
        }
    }

    // Last-resort derivation from config/database.php path + server build info
    // so encryption still functions on read-only hosts without app_key.php.
    return $cachedKey = hash('sha256', __DIR__ . '|' . (defined('SERVER_BUILD_ID') ? SERVER_BUILD_ID : 'oxyfit'), true);
}

function isEncryptedSecret($value) {
    return is_string($value) && strpos($value, 'enc:v1:') === 0;
}

/**
 * Read the platform cron secret from config, decrypting when stored encrypted.
 * Legacy plaintext values continue to work until next write upgrades them.
 */
function oxyfitGetCronSecret(?PDO $db = null): string {
    try {
        $db = $db ?: (function_exists('getDB') ? getDB() : null);
        if (!$db) {
            return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        }
        $raw = trim((string)$db->query("SELECT `value` FROM config WHERE `key` = 'cron_secret' LIMIT 1")->fetchColumn());
        if ($raw === '') {
            return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        }
        $plain = oxyfitDecryptSecret($raw);
        return $plain !== '' ? $plain : $raw;
    } catch (Throwable $e) {
        return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
    }
}

function oxyfitStoreCronSecret(PDO $db, string $plainSecret): void {
    $plainSecret = trim($plainSecret);
    if ($plainSecret === '') {
        return;
    }
    $stored = function_exists('oxyfitEncryptSecret') ? oxyfitEncryptSecret($plainSecret) : $plainSecret;
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES ('cron_secret', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('cron_secret', ?)";
    $db->prepare($sql)->execute([$stored]);
}

/**
 * Encrypt a secret for storage. Returns the prefixed ciphertext or the original
 * value if encryption fails (never silently drops data).
 */
function oxyfitEncryptSecret($plaintext) {
    $plaintext = (string)$plaintext;
    if ($plaintext === '' || isEncryptedSecret($plaintext)) {
        return $plaintext;
    }
    $key = oxyfitGetAppKey();
    try {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return 'enc:v1:s:' . base64_encode($nonce . $cipher);
        }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if ($cipher !== false) {
                return 'enc:v1:o:' . base64_encode($iv . $tag . $cipher);
            }
        }
    } catch (Throwable $e) {
        error_log('[oxyfit] Secret encryption failed: ' . $e->getMessage());
    }
    return $plaintext;
}

/**
 * Decrypt a stored secret. Legacy plaintext values are returned unchanged.
 * Returns '' when a ciphertext cannot be authenticated.
 */
function oxyfitDecryptSecret($value) {
    $value = (string)$value;
    if ($value === '' || !isEncryptedSecret($value)) {
        return $value;
    }
    $body = substr($value, 7);
    $key = oxyfitGetAppKey();
    try {
        if (strpos($body, 's:') === 0) {
            $raw = base64_decode(substr($body, 2), true);
            if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return '';
            }
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            if (!function_exists('sodium_crypto_secretbox_open')) {
                return '';
            }
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            return $plain === false ? '' : $plain;
        }
        if (strpos($body, 'o:') === 0) {
            $raw = base64_decode(substr($body, 2), true);
            if ($raw === false || strlen($raw) <= 28) {
                return '';
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $plain === false ? '' : $plain;
        }
    } catch (Throwable $e) {
        error_log('[oxyfit] Secret decryption failed: ' . $e->getMessage());
    }
    return '';
}

function maskSecretValue($value) {
    return ((string)$value !== '') ? '••••••••' : '';
}

// ==========================================================================
// SITE BRANDING (ROOT-CONTROLLED)
// ==========================================================================

/**
 * Load raw config table into an associative array (values decoded from JSON
 * only when they were stored as JSON primitives/objects; plain strings pass through).
 */
function oxyfitLoadConfigMap(?PDO $db = null) {
    $map = [];
    if (!$db) {
        return $map;
    }
    try {
        $rows = $db->query("SELECT `key`, `value` FROM config")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string)($r['key'] ?? '');
            if ($k === '') continue;
            $map[$k] = $r['value'];
        }
    } catch (Throwable $e) {}
    return $map;
}

/**
 * Replace legacy OxyFit product defaults (left over from older releases) with the
 * current central OxyFit defaults. Tenant-specific custom values are left untouched.
 */
function oxyfitNormalizeLegacyBrandingValues(array $values): array {
    $domain = oxyfitDomainConfig();
    $productEmail = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : $domain['contactEmail'];
    $productPhone = defined('OXYFIT_PRODUCT_PHONE') ? OXYFIT_PRODUCT_PHONE : '+91 80070 60308';
    $isLegacyPhone = static function ($value): bool {
        $digits = preg_replace('/\D+/', '', (string)$value);
        return $digits === '917040925257' || $digits === '7040925257';
    };
    foreach (['appTitle', 'receiptHeader', 'whatsappSignature'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && preg_match('/^\s*oxyfit(\s+manager)?\s*$/i', trim((string)$values[$key]))) {
            $values[$key] = $key === 'receiptHeader' ? 'OXYFIT' : 'OxyFit';
        }
    }
    foreach (['appSubtitle', 'footerText', 'whatsappSignature'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && strcasecmp(trim((string)$values[$key]), 'Where Champions Are Made') === 0) {
            $values[$key] = $key === 'appSubtitle' ? '' : 'OxyFit';
        }
    }
    foreach (['contactEmail', 'email'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && in_array(strtolower(trim((string)$values[$key])), ['info@oxyfit.app', 'oxyfit@oxyfit.app'], true)) {
            $values[$key] = $productEmail;
        }
    }
    foreach (['contactPhone', 'phone'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && $isLegacyPhone($values[$key])) {
            $values[$key] = $productPhone;
        }
    }
    if (isset($values['receiptFooter']) && is_scalar($values['receiptFooter'])) {
        $footer = (string)$values['receiptFooter'];
        $updated = preg_replace('/\+?91[\s\-]?70409[\s\-]?25257|\+?70409[\s\-]?25257/', $productPhone, $footer);
        if (is_string($updated)) $values['receiptFooter'] = $updated;
    }
    // Stored links that still point at legacy product domains are rewritten to the
    // canonical public / docs origins (tenant custom links are left untouched).
    $legacyHosts = ['www.oxyfit.app', 'oxyfit.app', 'www.oxyfit.org', 'oxyfit.org'];
    foreach (['footerLink', 'supportUrl', 'privacyUrl', 'termsUrl'] as $key) {
        if (!isset($values[$key]) || !is_scalar($values[$key])) continue;
        $raw = trim((string)$values[$key]);
        if ($raw === '') continue;
        $parts = @parse_url($raw);
        if (!is_array($parts) || empty($parts['host'])) continue;
        $host = strtolower((string)$parts['host']);
        if (!in_array($host, $legacyHosts, true)) continue;
        $path = (string)($parts['path'] ?? '');
        if ($path === '') $path = '/';
        $suffix = ($path === '/') ? '' : $path;
        if ($path === '/docs' || strpos($path, '/docs/') === 0) {
            $docsSuffix = substr($path, strlen('/docs'));
            $values[$key] = rtrim($domain['docsUrl'], '/') . ($docsSuffix === '' ? '/' : $docsSuffix);
        } else {
            $values[$key] = rtrim($domain['publicUrl'], '/') . $suffix;
        }
    }
    return $values;
}

function oxyfitSafeText($value, $maxLen = 200) {
    $value = trim((string)$value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    if (mb_strlen($value) > $maxLen) {
        $value = mb_substr($value, 0, $maxLen);
    }
    return $value;
}

/**
 * Validate a strict YYYY-MM-DD date string.
 */
function oxyfitIsValidYmdDate($value) {
    $value = trim((string)$value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $dt = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$dt) return false;
    $errors = DateTime::getLastErrors();
    if ($errors && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) return false;
    return $dt->format('Y-m-d') === $value;
}

/**
 * Resolve an admission/join date from request input. Returns YYYY-MM-DD.
 * Defaults to today when missing/empty. Returns null when a value was supplied
 * but is not a valid YYYY-MM-DD date.
 */
function oxyfitResolveAdmissionDate($input, $defaultToday = true) {
    if (is_array($input)) {
        $raw = $input['admissionDate'] ?? $input['joinDate'] ?? '';
    } else {
        $raw = $input;
    }
    $raw = trim((string)$raw);
    if ($raw === '') {
        return $defaultToday ? date('Y-m-d') : null;
    }
    if (!oxyfitIsValidYmdDate($raw)) return null;
    return $raw;
}

/**
 * Compute fee/finance state for a student from admission/join date and payments.
 * - admission date in the future => "upcoming" (no dues collected/shown)
 * - admission date today or in the past:
 *     paid == expected => "paid"
 *     paid <  expected => "due" (pending dues = expected - paid)
 *     paid >  expected => "advance" (excess = paid - expected)
 *
 * @param array $student Student row/array (joinDate, admissionDate, monthlyFee).
 * @param float $paid Sum of final payments for this student.
 * @param string|null $today Optional override date (YYYY-MM-DD).
 * @return array{key:string,label:string,dueAmount:float,advanceAmount:float,expected:float,paid:float,admissionDate:string,isUpcoming:bool}
 */
/** Organisation's configured monthly fee (config `monthlyFee`), used when a member has none recorded. */
const OXYFIT_FEE_KEYS = ['regFee', 'monthlyFee', 'quarterlyFee', 'halfYearlyFee', 'yearlyFee', 'uniformFee'];

/** Organisation plan fees: per-institution values override the platform defaults (all 0 on a fresh install). */
function oxyfitInstitutionFees(?string $instId = null): array {
    static $cache = [];
    $key = $instId ?? '_platform';
    if (isset($cache[$key])) return $cache[$key];
    $fees = array_fill_keys(OXYFIT_FEE_KEYS, 0.0);
    try {
        $db = function_exists('getDB') ? getDB() : null;
        if ($db) {
            $in = implode(',', array_fill(0, count(OXYFIT_FEE_KEYS), '?'));
            $stmt = $db->prepare("SELECT `key`, `value` FROM config WHERE `key` IN ({$in})");
            $stmt->execute(OXYFIT_FEE_KEYS);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $fees[$r['key']] = max(0.0, (float)$r['value']);
            if ($instId !== null && $instId !== '') {
                $iStmt = $db->prepare("SELECT feePlansJson FROM institutions WHERE id = ? LIMIT 1");
                $iStmt->execute([$instId]);
                $json = json_decode((string)($iStmt->fetchColumn() ?: ''), true);
                if (is_array($json)) {
                    foreach (OXYFIT_FEE_KEYS as $k) {
                        if (isset($json[$k]) && is_numeric($json[$k])) $fees[$k] = max(0.0, (float)$json[$k]);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Fees stay at 0 when the database is unavailable.
    }
    return $cache[$key] = $fees;
}

function oxyfitDefaultMonthlyFee(?string $instId = null): float {
    return (float)oxyfitInstitutionFees($instId)['monthlyFee'];
}

function oxyfitComputeStudentFeeStatus(array $student, $paid = 0.0, $today = null) {
    $today = ($today && oxyfitIsValidYmdDate($today)) ? $today : date('Y-m-d');
    $admRaw = $student['admissionDate'] ?? $student['joinDate'] ?? '';
    $adm = oxyfitIsValidYmdDate($admRaw) ? trim((string)$admRaw) : $today;

    $rawFee = $student['monthlyFee'] ?? null;
    $expected = ($rawFee === null || $rawFee === '') ? oxyfitDefaultMonthlyFee($student['institutionId'] ?? null) : max(0.0, (float)$rawFee);
    $paid = round((float)$paid, 2);

    if ($adm > $today) {
        return [
            'key' => 'upcoming',
            'label' => 'Upcoming',
            'dueAmount' => 0.0,
            'advanceAmount' => 0.0,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => true,
        ];
    }

    $diff = round($paid - $expected, 2);
    if ($diff < 0) {
        return [
            'key' => 'due',
            'label' => 'Due',
            'dueAmount' => round(abs($diff), 2),
            'advanceAmount' => 0.0,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => false,
        ];
    }
    if ($diff > 0) {
        return [
            'key' => 'advance',
            'label' => 'Advance',
            'dueAmount' => 0.0,
            'advanceAmount' => $diff,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => false,
        ];
    }
    return [
        'key' => 'paid',
        'label' => 'Paid',
        'dueAmount' => 0.0,
        'advanceAmount' => 0.0,
        'expected' => $expected,
        'paid' => $paid,
        'admissionDate' => $adm,
        'isUpcoming' => false,
    ];
}

/**
 * Resolve effective branding for the public site and app shell.
 * Root-managed global config keys are canonical; the default institution row
 * supplies legacy fallbacks (tenant overrides remain supported for tenant views).
 *
 * @param PDO|null $db
 * @param string $institutionId
 * @param bool $includeSecrets Only true for root-only admin responses.
 * @return array
 */
/**
 * Normalise and strictly validate an HTTP Host header. Returns '' for malformed,
 * injected or control-character host values (never trust raw Host).
 */
function oxyfitNormalizeRequestHost($host = null) {
    $raw = $host === null ? (string)($_SERVER['HTTP_HOST'] ?? '') : (string)$host;
    $raw = strtolower(trim($raw));
    if ($raw === '' || strpos($raw, "\n") !== false || strpos($raw, "\r") !== false || strpos($raw, "\0") !== false) return '';
    if (strpos($raw, ',') !== false || strpos($raw, ' ') !== false || strpos($raw, '/') !== false) return '';
    // IPv6 literal with optional port
    if (preg_match('/^(\[[0-9a-f:]+\])(?::\d+)?$/', $raw, $m)) {
        return $m[1];
    }
    $hostOnly = preg_replace('/:\d+$/', '', $raw);
    if ($hostOnly === '' || strpos($hostOnly, '..') !== false) return '';
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $hostOnly)) return '';
    return rtrim($hostOnly, '.');
}

/** Configured platform domains (base + public + docs + app + env overrides). */
function oxyfitPlatformDomainList(): array {
    $c = oxyfitDomainConfig();
    $domains = ['oxyfit.app', 'oxyfit.org', $c['saasDomain'], $c['publicBareHost'], $c['publicHost'], $c['docsHost']];
    $env = getenv('OXYFIT_PLATFORM_DOMAINS');
    if ($env !== false && trim((string)$env) !== '') {
        foreach (preg_split('/[\s,]+/', (string)$env) as $d) {
            $d = strtolower(trim($d));
            if ($d !== '' && preg_match('/^[a-z0-9.-]+$/', $d)) $domains[] = $d;
        }
    }
    return array_values(array_unique(array_filter($domains, static fn($d) => $d !== '')));
}

/**
 * Resolve the HTTP host into a strict routing context.
 * - Reserved public (www.oxyfit.org) and docs (docs.oxyfit.org) hosts map to the platform default.
 * - Legacy public/docs hosts keep their routing kind but carry a canonical redirect target.
 * - Tenant subdomains (including demo.oxyfit.app) resolve to their institution and never redirect.
 * - Unknown hosts NEVER cross over to a tenant; institutionId stays null.
 */
function oxyfitResolveHostContext(?PDO $db = null, $host = null): array {
    $normalized = oxyfitNormalizeRequestHost($host);
    $domain = oxyfitDomainConfig();
    $local = in_array($normalized, $domain['localHosts'], true);
    $ctx = ['host' => $normalized, 'kind' => 'unknown', 'institutionId' => null, 'canonicalHost' => $normalized, 'redirect' => '', 'isLocal' => $local, 'valid' => $normalized !== ''];
    if ($normalized === '') return $ctx;
    if ($local) return array_merge($ctx, ['kind' => 'app', 'institutionId' => 'inst_default']);

    $class = oxyfitDomainClassifyHost($normalized);
    $reserved = (string)($class['kind'] ?? 'unknown');
    if (in_array($reserved, ['public', 'docs', 'app'], true)) {
        return array_merge($ctx, [
            'kind' => $reserved,
            'institutionId' => 'inst_default',
            'canonicalHost' => (string)($class['canonicalHost'] ?? $normalized),
            'redirect' => (string)($class['redirect'] ?? ''),
        ]);
    }
    if ($reserved === 'public_legacy' || $reserved === 'docs_legacy') {
        $kind = $reserved === 'docs_legacy' ? 'docs_legacy' : 'public_legacy';
        return array_merge($ctx, [
            'kind' => $kind,
            'institutionId' => 'inst_default',
            'canonicalHost' => (string)($class['canonicalHost'] ?? $normalized),
            'redirect' => (string)($class['redirect'] ?? ''),
        ]);
    }

    // Explicit env allowlist hosts are treated as platform app hosts (never tenants).
    $envAllowed = getenv('OXYFIT_ALLOWED_HOSTS');
    if ($envAllowed !== false && trim((string)$envAllowed) !== '') {
        foreach (preg_split('/[\s,]+/', (string)$envAllowed) as $allow) {
            $allow = oxyfitNormalizeRequestHost(trim($allow));
            if ($allow !== '' && $allow === $normalized) {
                return array_merge($ctx, ['kind' => 'app', 'institutionId' => 'inst_default']);
            }
        }
    }

    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if ($db) {
        try {
            // Custom tenant domains take priority over suffix heuristics.
            $stmt = $db->prepare("SELECT id FROM institutions WHERE LOWER(TRIM(COALESCE(domain, ''))) = ? AND LOWER(COALESCE(status, 'active')) = 'active' LIMIT 1");
            $stmt->execute([$normalized]);
            $id = $stmt->fetchColumn();
            if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);
            $alt = strpos($normalized, 'www.') === 0 ? substr($normalized, 4) : 'www.' . $normalized;
            $stmt->execute([$alt]);
            $id = $stmt->fetchColumn();
            if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);

            // Tenant subdomain / demo host of the SaaS base or configured platform domains.
            if ($reserved === 'tenant_candidate') {
                foreach (oxyfitPlatformDomainList() as $platform) {
                    $suffix = '.' . $platform;
                    if (substr($normalized, -strlen($suffix)) !== $suffix) continue;
                    $label = substr($normalized, 0, -strlen($suffix));
                    if ($label === '' || strpos($label, '.') !== false) continue;
                    if (in_array($label, ['www', 'docs', 'app', 'api', 'admin', 'static', 'cdn', 'mail'], true)) continue;
                    $stmt2 = $db->prepare("SELECT id FROM institutions WHERE LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(TRIM(COALESCE(code, ''))) = ? OR LOWER(id) = ? OR LOWER(TRIM(COALESCE(domain, ''))) = ? OR LOWER(TRIM(COALESCE(domain, ''))) = ?) LIMIT 1");
                    $stmt2->execute([$label, $label, $normalized, $label . '.' . $platform]);
                    $id = $stmt2->fetchColumn();
                    if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);
                }
            }
        } catch (Throwable $e) {}
    }
    return $ctx;
}

/** Strict host validation helper for entry points / API requests. */
function oxyfitIsHostAllowed(?PDO $db = null): bool {
    $ctx = oxyfitResolveHostContext($db);
    if (!$ctx['valid']) return false;
    if ($ctx['kind'] !== 'unknown') return true;
    $allow = strtolower(trim((string)(getenv('OXYFIT_ALLOW_UNKNOWN_HOSTS') ?: '')));
    return in_array($allow, ['1', 'true', 'yes'], true);
}

/** Emit a minimal host-policy error page and stop. */
function oxyfitFailHostPolicy(int $status = 400): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Unrecognized host</title></head><body style="font-family:system-ui,sans-serif;padding:2rem;color:#0f172a"><h1 style="margin:0 0 .5rem">' . ($status === 421 ? '421 Misdirected Request' : '400 — Unrecognized host') . '</h1><p style="margin:0;color:#475569">This domain is not configured for this OxyFit deployment. Contact the platform administrator to add it to the allowed domains.</p></body></html>';
    exit;
}

/**
 * Central entry-point host policy. Rejects malformed or unconfigured hosts (prevents
 * host-header injection, tenant crossover and cache poisoning), enforces the strict
 * public (www.oxyfit.org) / docs (docs.oxyfit.org) / SaaS (oxyfit.app + tenant
 * subdomains) separation and canonical HTTPS redirects.
 */
function oxyfitEnforceHostPolicy(?PDO $db = null, string $entry = 'app'): void {
    $ctx = oxyfitResolveHostContext($db);
    if (empty($ctx['valid']) || !oxyfitIsHostAllowed($db)) {
        oxyfitFailHostPolicy(400);
    }
    if (!empty($ctx['isLocal'])) return;

    $domain = oxyfitDomainConfig();
    $host = (string)$ctx['host'];
    $kind = (string)$ctx['kind'];
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isRead = in_array($method, ['GET', 'HEAD'], true);
    $https = function_exists('oxyfit_is_https') ? oxyfit_is_https() : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') $uri = '/';
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    $redirect = static function (string $target, string $path = '/') use ($query): void {
        $path = ($path === '' || $path[0] !== '/') ? '/' : $path;
        $target = rtrim($target, '/');
        if ($path !== '/') $target .= $path;
        else $target .= '/';
        if ($query !== '') $target .= '?' . $query;
        header('Location: ' . $target, true, 301);
        exit;
    };

    // Legacy public/docs hosts always 301 to their canonical ecosystem domain.
    if ($kind === 'public_legacy' || $kind === 'docs_legacy') {
        $target = $kind === 'docs_legacy' ? $domain['docsUrl'] : $domain['publicUrl'];
        $path = $uri;
        if ($kind === 'docs_legacy') {
            // Strip legacy /docs prefix when moving to the dedicated docs host root.
            if (preg_match('#^/(?:public/)?docs(?:/(.*))?$#', $uri, $m)) {
                $path = '/' . (string)($m[1] ?? '');
            }
        }
        $redirect($target, $path);
    }

    // Canonical bare public host -> https + www.
    if ($host === $domain['publicBareHost']) {
        $redirect($domain['publicUrl'], $uri);
    }
    // HTTP public/docs requests always upgrade to canonical HTTPS.
    if (!$https && $kind === 'public') {
        $redirect($domain['publicUrl'], $uri);
    }
    if (!$https && $kind === 'docs') {
        $redirect($domain['docsUrl'], $uri);
    }

    // SaaS apex may be designated (env) to redirect public-facing GET/HEAD to the website,
    // while /api and auth endpoints stay available on oxyfit.app for mobile/API clients.
    if ($kind === 'app' && $host === $domain['saasDomain'] && !empty($domain['apexRedirectToPublic']) && $isRead) {
        $pathOnly = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
        if (!preg_match('#^/(api|cron)(/|$)#', $pathOnly)) {
            $redirect($domain['publicUrl'], $pathOnly);
        }
    }

    // Strict ecosystem entry separation.
    if ($entry === 'app') {
        if ($kind === 'public') {
            $redirect($domain['publicUrl'], $uri);
        }
        if ($kind === 'docs') {
            oxyfitFailHostPolicy(421);
        }
        return;
    }
    if ($entry === 'public') {
        if ($kind === 'docs') {
            oxyfitFailHostPolicy(421);
        }
        if ($kind === 'app') {
            // The SaaS apex/base host must never serve the public website.
            if ($host === $domain['saasDomain'] && !empty($domain['apexRedirectToPublic'])) {
                $redirect($domain['publicUrl'], $uri);
            }
            oxyfitFailHostPolicy(421);
        }
        if ($kind === 'tenant') {
            // Tenant subdomains serve the SaaS workspace, never the public website.
            oxyfitFailHostPolicy(421);
        }
        return;
    }
    if ($entry === 'docs') {
        if ($kind === 'public') {
            // Dedicated documentation host is canonical in production; strip /docs prefix.
            $path = $uri;
            if (preg_match('#^/(?:public/)?docs(?:/(.*))?$#', $uri, $m)) {
                $path = '/' . (string)($m[1] ?? '');
            }
            $redirect($domain['docsUrl'], $path);
        }
        if ($kind === 'app') {
            oxyfitFailHostPolicy(421);
        }
        return;
    }
}

/** Resolve the validated tenant bound to the current request host, or null. */
function oxyfitRequestHostTenantId(?PDO $db = null): ?string {
    $ctx = oxyfitResolveHostContext($db);
    return ($ctx['kind'] === 'tenant' && !empty($ctx['institutionId'])) ? (string)$ctx['institutionId'] : null;
}

/**
 * Resolve tenant institution from HTTP Host. Reserved public/docs/app hosts and
 * localhost map to the default tenant. Configured custom domains and tenant
 * subdomains map to their institution. Unknown hosts fall back only to the
 * supplied fallback (never to another tenant).
 */
function resolveInstitutionIdByHost(?PDO $db = null, $fallback = 'inst_default') {
    $ctx = oxyfitResolveHostContext($db);
    if (!empty($ctx['institutionId'])) return (string)$ctx['institutionId'];
    return $fallback;
}

function getSiteBrandingConfig(?PDO $db = null, $institutionId = 'inst_default', $includeSecrets = false) {
    $cfg = oxyfitLoadConfigMap($db);
    $inst = [];
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
            $stmt->execute([$institutionId ?: 'inst_default']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $inst = $row;
            }
        } catch (Throwable $e) {}
    }

    $isTenantContext = $institutionId !== '' && $institutionId !== 'inst_default';
    $pick = static function ($key, $instKey = null, $default = '') use ($cfg, $inst, $isTenantContext) {
        $cfgVal = $cfg[$key] ?? null;
        $instVal = ($instKey !== null && isset($inst[$instKey])) ? $inst[$instKey] : null;
        // Custom tenant branding only overrides when a non-empty value is configured for that tenant.
        if ($isTenantContext && $instVal !== null && $instVal !== '') {
            $v = $instVal;
        } else {
            $v = ($cfgVal !== null && $cfgVal !== '') ? $cfgVal : $instVal;
        }
        if ($v === null || $v === '') {
            return $default;
        }
        return $v;
    };
    $resolveBrandAsset = static function ($raw, $fallback) {
        $url = sanitizeConfigUrl((string)$raw);
        if ($url === '' || strpos($url, '..') !== false) return $fallback;
        if (preg_match('#^https?://#i', $url)) return $url;
        $appRootDir = dirname(__DIR__);
        $rel = ltrim($url, '/');
        if (is_file($appRootDir . '/' . $rel)) return $url;
        return $fallback;
    };

    $siteUrl = function_exists('oxyfit_site_url') ? oxyfit_site_url() : '';
    $version = defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0';

    $title = oxyfitSafeText($pick('appTitle', 'appTitle', 'OxyFit'), 120);
    if ($title === '') $title = 'OxyFit';
    $subtitle = oxyfitSafeText($pick('appSubtitle', 'appSubtitle', ''), 120);

    $defaultLogo = 'assets/oxyfit-logo.png';
    $defaultIcon = 'assets/oxyfit-icon.png';
    $logo = $resolveBrandAsset($pick('logoUrl', 'logoUrl', $defaultLogo), $defaultLogo);
    $favicon = $resolveBrandAsset($pick('faviconUrl', 'faviconUrl', ''), $defaultIcon);
    $appIcon = $resolveBrandAsset($pick('appIcon', 'appIcon', ''), $defaultIcon);

    $primaryColor = trim((string)$pick('primaryColor', 'primaryColor', '#d90429'));
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
        $primaryColor = '#d90429';
    }

    $domainCfg = oxyfitDomainConfig();
    $productBase = $domainCfg['publicUrl'];
    $footerText = oxyfitSafeText($pick('footerText', 'footerText', 'OxyFit'), 200);
    $footerLinkRaw = $pick('footerLink', 'footerLink', $productBase);
    $footerLink = sanitizeConfigUrl($footerLinkRaw);
    if ($footerLink === '') $footerLink = $productBase;
    $supportUrl = sanitizeConfigUrl($pick('supportUrl', '', $productBase . '/support'));
    $privacyUrl = sanitizeConfigUrl($pick('privacyUrl', '', $productBase . '/privacy'));
    $termsUrl = sanitizeConfigUrl($pick('termsUrl', '', $productBase . '/terms'));
    $loginBackground = sanitizeConfigUrl($pick('loginBackgroundUrl', 'loginBackgroundUrl', ''));
    $legalContent = (string)($cfg['legalContent'] ?? '');
    if (mb_strlen($legalContent) > 20000) {
        $legalContent = mb_substr($legalContent, 0, 20000);
    }

    $receiptHeader = oxyfitSafeText($pick('receiptHeader', 'receiptHeader', 'OXYFIT'), 200);
    $receiptFooter = oxyfitSafeText($pick('receiptFooter', 'receiptFooter', ''), 500);
    $whatsappSignature = oxyfitSafeText($pick('whatsappSignature', 'whatsappSignature', ''), 200);

    $defaultPhone = defined('OXYFIT_PRODUCT_PHONE') ? OXYFIT_PRODUCT_PHONE : '+91 80070 60308';
    $defaultEmail = $domainCfg['contactEmail'];
    $contactPhone = oxyfitSafeText(($cfg['contactPhone'] ?? '') ?: ($inst['phone'] ?? '') ?: $defaultPhone, 40);
    $contactEmail = oxyfitSafeText(($cfg['contactEmail'] ?? '') ?: ($inst['email'] ?? '') ?: $defaultEmail, 160);
    $legacyNormalized = oxyfitNormalizeLegacyBrandingValues([
        'appTitle' => $title,
        'appSubtitle' => $subtitle,
        'footerText' => $footerText,
        'receiptHeader' => $receiptHeader,
        'receiptFooter' => $receiptFooter,
        'whatsappSignature' => $whatsappSignature,
        'contactPhone' => $contactPhone,
        'contactEmail' => $contactEmail,
        'footerLink' => $footerLink,
        'supportUrl' => $supportUrl,
        'privacyUrl' => $privacyUrl,
        'termsUrl' => $termsUrl,
    ]);
    $title = $legacyNormalized['appTitle'];
    $subtitle = $legacyNormalized['appSubtitle'];
    $footerText = $legacyNormalized['footerText'];
    $receiptHeader = $legacyNormalized['receiptHeader'];
    $receiptFooter = $legacyNormalized['receiptFooter'];
    $whatsappSignature = $legacyNormalized['whatsappSignature'];
    $contactPhone = $legacyNormalized['contactPhone'];
    $contactEmail = $legacyNormalized['contactEmail'];
    $footerLink = $legacyNormalized['footerLink'] ?? $footerLink;
    $supportUrl = $legacyNormalized['supportUrl'] ?? $supportUrl;
    $privacyUrl = $legacyNormalized['privacyUrl'] ?? $privacyUrl;
    $termsUrl = $legacyNormalized['termsUrl'] ?? $termsUrl;

    // Per-area branding controls (Section Visibility + overrides). Empty override = inherit core value.
    $bool = static function ($key, $default = true) use ($cfg) {
        if (!array_key_exists($key, $cfg)) return $default;
        $v = $cfg[$key];
        if (is_bool($v)) return $v;
        if ($v === null || $v === '') return $default;
        $s = strtolower(trim((string)$v));
        return !in_array($s, ['0', 'false', 'off', 'no'], true);
    };
    $overrideUrl = static function ($key) use ($cfg, $resolveBrandAsset) {
        $raw = is_scalar($cfg[$key] ?? null) ? trim((string)$cfg[$key]) : '';
        return $raw === '' ? '' : $resolveBrandAsset($raw, '');
    };
    $overrideText = static function ($key, $maxLen = 120) use ($cfg) {
        return oxyfitSafeText($cfg[$key] ?? '', $maxLen);
    };

    $sidebarShowLogo = $bool('sidebarShowLogo', true);
    $sidebarShowTitle = $bool('sidebarShowTitle', true);
    $sidebarShowSubtitle = $bool('sidebarShowSubtitle', false);
    $sidebarLogoUrl = $overrideUrl('sidebarLogoUrl') ?: $logo;
    $sidebarTitle = $overrideText('sidebarTitle', 120) ?: $title;
    $sidebarSubtitle = $overrideText('sidebarSubtitle', 120) ?: $footerText;

    $sidebarLogoIconOnly = $bool('sidebarLogoIconOnly', true);
    $loginShowLogo = $bool('loginShowLogo', true);
    $loginShowTitle = $bool('loginShowTitle', true);
    $loginShowSubtitle = $bool('loginShowSubtitle', true);
    $loginShowVersion = $bool('loginShowVersion', true);
    $loginLogoIconOnly = $bool('loginLogoIconOnly', true);
    $loginLogoUrl = $overrideUrl('loginLogoUrl') ?: ($loginLogoIconOnly ? $appIcon : $logo);
    $loginTitle = $overrideText('loginTitle', 120) ?: $title;
    $loginSubtitle = $overrideText('loginSubtitle', 120) ?: $subtitle;

    $mobileShowLogo = $bool('mobileShowLogo', true);
    $mobileShowTitle = $bool('mobileShowTitle', true);
    $mobileLogoIconOnly = $bool('mobileLogoIconOnly', true);
    $mobileLogoUrl = $overrideUrl('mobileLogoUrl') ?: ($mobileLogoIconOnly ? $appIcon : $logo);
    $mobileTitle = $overrideText('mobileTitle', 120) ?: $title;

    $idCardShowLogo = $bool('idCardShowLogo', true);
    $idCardShowTitle = $bool('idCardShowTitle', true);
    $idCardShowBranch = $bool('idCardShowBranch', true);
    $idCardShowContact = $bool('idCardShowContact', true);
    $idCardShowQr = $bool('idCardShowQr', true);
    $idCardLogoIconOnly = $bool('idCardLogoIconOnly', false);
    $idCardLogoUrl = $overrideUrl('idCardLogoUrl') ?: ($idCardLogoIconOnly ? $appIcon : $logo);
    $idCardTitle = $overrideText('idCardTitle', 120) ?: $title;
    $idCardFooterNote = $overrideText('idCardFooterNote', 200) ?: 'Scan QR to verify authenticity';
    $idCardContactPhone = $overrideText('idCardContactPhone', 40) ?: $contactPhone;
    $idCardContactEmail = $overrideText('idCardContactEmail', 160) ?: $contactEmail;

    $googleEnabled = !empty($cfg['googleOAuthEnabled']) && (string)$cfg['googleOAuthEnabled'] !== '0' && (string)$cfg['googleOAuthEnabled'] !== 'false';
    $googleClientId = oxyfitSafeText($cfg['googleClientId'] ?? '', 200);
    $googleClientSecretRaw = (string)($cfg['googleClientSecret'] ?? '');
    $googleClientSecretStored = $googleClientSecretRaw;
    $googleClientSecretPlain = $googleClientSecretRaw !== '' ? oxyfitDecryptSecret($googleClientSecretRaw) : '';
    $googleLoginReady = $googleEnabled && $googleClientId !== '' && $googleClientSecretPlain !== '';

    // Read OIDC flags from the already-loaded config map (avoid oidcGetProviderConfig → branding recursion).
    $oidcIssuer = rtrim(trim((string)($cfg['oidc_issuer'] ?? '')), '/');
    $oidcClientId = trim((string)($cfg['oidc_client_id'] ?? ''));
    $oidcSecretEnc = (string)($cfg['oidc_client_secret'] ?? '');
    $oidcSecretPlain = $oidcSecretEnc !== '' ? oxyfitDecryptSecret($oidcSecretEnc) : '';
    $oidcFlag = filter_var($cfg['oidc_enabled'] ?? '0', FILTER_VALIDATE_BOOLEAN);
    $oidcEnabled = $oidcFlag && $oidcIssuer !== '' && $oidcClientId !== '' && $oidcSecretPlain !== '';
    $oidcProviderLabel = trim((string)($cfg['oidc_provider_label'] ?? 'OpenID Connect')) ?: 'OpenID Connect';

    $businessCategory = normalizeBusinessCategoryId($cfg['businessCategory'] ?? ($inst['businessCategory'] ?? 'martial_arts'));
    $terminology = resolveInstitutionTerminology($inst ?: [], $cfg);
    $enabledModules = resolveInstitutionEnabledModules($inst ?: [], $cfg);
    $currency = oxyfitSafeText($cfg['currency'] ?? ($inst['currency'] ?? 'INR'), 10) ?: 'INR';
    $timezone = oxyfitSafeText($cfg['timezone'] ?? ($inst['timezone'] ?? 'Asia/Kolkata'), 64) ?: 'Asia/Kolkata';
    $locale = oxyfitSafeText($cfg['locale'] ?? ($inst['locale'] ?? 'en-IN'), 20) ?: 'en-IN';

    $bannerCfg = oxyfitNormalizeMainBannerConfig($cfg['mainBannerConfig'] ?? []);
    $galleryCfg = oxyfitNormalizeInstagramGalleryConfig($cfg['instagramGalleryConfig'] ?? []);

    $data = [
        'mainBannerConfig' => $bannerCfg,
        'instagramGalleryConfig' => $galleryCfg,
        'appTitle' => $title,
        'appSubtitle' => $subtitle,
        'version' => $version,
        'logoUrl' => $logo,
        'faviconUrl' => $favicon,
        'appIcon' => $appIcon,
        'primaryColor' => $primaryColor,
        'footerText' => $footerText,
        'footerLink' => $footerLink,
        'supportUrl' => $supportUrl,
        'privacyUrl' => $privacyUrl,
        'termsUrl' => $termsUrl,
        'loginBackgroundUrl' => $loginBackground,
        'legalContent' => $legalContent,
        'receiptHeader' => $receiptHeader,
        'receiptFooter' => $receiptFooter,
        'whatsappSignature' => $whatsappSignature,
        'contactPhone' => $contactPhone,
        'contactEmail' => $contactEmail,
        'businessCategory' => $businessCategory,
        'businessCategoryLabel' => getBusinessCategoryDefinition($businessCategory)['name'],
        'terminology' => $terminology,
        'enabledModules' => $enabledModules,
        'currency' => $currency,
        'timezone' => $timezone,
        'locale' => $locale,
        'sidebarShowLogo' => $sidebarShowLogo,
        'sidebarShowTitle' => $sidebarShowTitle,
        'sidebarShowSubtitle' => $sidebarShowSubtitle,
        'sidebarLogoIconOnly' => $sidebarLogoIconOnly,
        'sidebarLogoUrl' => $sidebarLogoUrl,
        'sidebarTitle' => $sidebarTitle,
        'sidebarSubtitle' => $sidebarSubtitle,
        'loginShowLogo' => $loginShowLogo,
        'loginShowTitle' => $loginShowTitle,
        'loginShowSubtitle' => $loginShowSubtitle,
        'loginShowVersion' => $loginShowVersion,
        'loginLogoIconOnly' => $loginLogoIconOnly,
        'loginLogoUrl' => $loginLogoUrl,
        'loginTitle' => $loginTitle,
        'loginSubtitle' => $loginSubtitle,
        'mobileShowLogo' => $mobileShowLogo,
        'mobileShowTitle' => $mobileShowTitle,
        'mobileLogoIconOnly' => $mobileLogoIconOnly,
        'mobileLogoUrl' => $mobileLogoUrl,
        'mobileTitle' => $mobileTitle,
        'idCardShowLogo' => $idCardShowLogo,
        'idCardShowTitle' => $idCardShowTitle,
        'idCardShowBranch' => $idCardShowBranch,
        'idCardShowContact' => $idCardShowContact,
        'idCardShowQr' => $idCardShowQr,
        'idCardLogoIconOnly' => $idCardLogoIconOnly,
        'idCardLogoUrl' => $idCardLogoUrl,
        'idCardTitle' => $idCardTitle,
        'idCardFooterNote' => $idCardFooterNote,
        'idCardContactPhone' => $idCardContactPhone,
        'idCardContactEmail' => $idCardContactEmail,
        'siteUrl' => $siteUrl,
        'productDomain' => $domainCfg['saasDomain'],
        'productUrl' => $domainCfg['publicUrl'],
        'docsUrl' => $domainCfg['docsUrl'],
        'googleOAuthEnabled' => $googleLoginReady,
        'googleLoginConfigured' => $googleLoginReady,
        'googleClientId' => $googleLoginReady ? $googleClientId : '',
        'googleRedirectUri' => $siteUrl . '/api/auth/google/callback',
        'oidcEnabled' => $oidcEnabled,
        'oidcProviderLabel' => $oidcProviderLabel,
    ];

    if ($includeSecrets) {
        $data['googleClientIdStored'] = $googleClientId;
        $data['googleClientSecret'] = $googleClientSecretPlain;
        $data['googleClientSecretMasked'] = maskSecretValue($googleClientSecretPlain);
    }

    return $data;
}

/**
 * Branding payload safe to expose on unauthenticated pages / public APIs.
 */
function getPublicBrandingPayload(?PDO $db = null) {
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    $instId = resolveInstitutionIdByHost($db, 'inst_default');
    $b = getSiteBrandingConfig($db, $instId, false);
    return [
        'mainBannerConfig' => $b['mainBannerConfig'] ?? oxyfitDefaultMainBannerConfig(),
        'instagramGalleryConfig' => $b['instagramGalleryConfig'] ?? oxyfitDefaultInstagramGalleryConfig(),
        'appTitle' => $b['appTitle'],
        'appSubtitle' => $b['appSubtitle'],
        'version' => $b['version'],
        'logoUrl' => $b['logoUrl'],
        'faviconUrl' => $b['faviconUrl'],
        'appIcon' => $b['appIcon'],
        'primaryColor' => $b['primaryColor'],
        'footerText' => $b['footerText'],
        'footerLink' => $b['footerLink'],
        'supportUrl' => $b['supportUrl'],
        'privacyUrl' => $b['privacyUrl'],
        'termsUrl' => $b['termsUrl'],
        'loginBackgroundUrl' => $b['loginBackgroundUrl'],
        'legalContent' => $b['legalContent'],
        'contactPhone' => $b['contactPhone'],
        'contactEmail' => $b['contactEmail'],
        'businessCategory' => $b['businessCategory'] ?? 'martial_arts',
        'businessCategoryLabel' => $b['businessCategoryLabel'] ?? '',
        'terminology' => $b['terminology'] ?? getDefaultTerminologyForCategory('martial_arts'),
        'enabledModules' => $b['enabledModules'] ?? getDefaultModulesForCategory('martial_arts'),
        'currency' => $b['currency'] ?? 'INR',
        'timezone' => $b['timezone'] ?? 'Asia/Kolkata',
        'locale' => $b['locale'] ?? 'en-IN',
        'sidebarShowLogo' => $b['sidebarShowLogo'],
        'sidebarShowTitle' => $b['sidebarShowTitle'],
        'sidebarShowSubtitle' => $b['sidebarShowSubtitle'],
        'sidebarLogoIconOnly' => $b['sidebarLogoIconOnly'],
        'sidebarLogoUrl' => $b['sidebarLogoUrl'],
        'sidebarTitle' => $b['sidebarTitle'],
        'sidebarSubtitle' => $b['sidebarSubtitle'],
        'loginShowLogo' => $b['loginShowLogo'],
        'loginShowTitle' => $b['loginShowTitle'],
        'loginShowSubtitle' => $b['loginShowSubtitle'],
        'loginShowVersion' => $b['loginShowVersion'],
        'loginLogoIconOnly' => $b['loginLogoIconOnly'],
        'loginLogoUrl' => $b['loginLogoUrl'],
        'loginTitle' => $b['loginTitle'],
        'loginSubtitle' => $b['loginSubtitle'],
        'mobileShowLogo' => $b['mobileShowLogo'],
        'mobileShowTitle' => $b['mobileShowTitle'],
        'mobileLogoIconOnly' => $b['mobileLogoIconOnly'],
        'mobileLogoUrl' => $b['mobileLogoUrl'],
        'mobileTitle' => $b['mobileTitle'],
        'idCardShowLogo' => $b['idCardShowLogo'],
        'idCardShowTitle' => $b['idCardShowTitle'],
        'idCardShowBranch' => $b['idCardShowBranch'],
        'idCardShowContact' => $b['idCardShowContact'],
        'idCardShowQr' => $b['idCardShowQr'],
        'idCardLogoIconOnly' => $b['idCardLogoIconOnly'],
        'idCardLogoUrl' => $b['idCardLogoUrl'],
        'idCardTitle' => $b['idCardTitle'],
        'idCardFooterNote' => $b['idCardFooterNote'],
        'idCardContactPhone' => $b['idCardContactPhone'],
        'idCardContactEmail' => $b['idCardContactEmail'],
        'googleOAuthEnabled' => $b['googleOAuthEnabled'],
        'googleClientId' => $b['googleClientId'],
        'googleRedirectUri' => $b['googleRedirectUri'],
        'oidcEnabled' => !empty($b['oidcEnabled']),
        'oidcProviderLabel' => $b['oidcProviderLabel'] ?? 'OpenID Connect',
    ];
}

/**
 * Central website Main Banner and Instagram Gallery configuration (stored in config table,
 * editable by ROOT under Branding → Website banner & gallery). No scraping or credentials.
 */
function oxyfitDefaultMainBannerConfig() {
    return ['enabled' => false, 'imageUrl' => '', 'alt' => '', 'linkUrl' => '', 'heading' => '', 'body' => ''];
}

function oxyfitDefaultInstagramGalleryConfig() {
    return ['enabled' => false, 'profileUrl' => '', 'title' => '', 'subtitle' => '', 'items' => []];
}

function oxyfitDecodeConfigJson($value, $default = []) {
    if (is_array($value)) return $value;
    if (is_string($value) && trim($value) !== '') {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) return $decoded;
    }
    return $default;
}

function oxyfitIsValidImageAssetUrl($url) {
    $url = trim((string)$url);
    if ($url === '') return false;
    $clean = sanitizeConfigUrl($url);
    if ($clean === '') return false;
    $path = (string)(parse_url($clean, PHP_URL_PATH) ?? $clean);
    return (bool)preg_match('/\.(png|jpe?g|webp|gif|avif)$/i', $path);
}

function oxyfitNormalizeMainBannerConfig($value, array &$errors = []) {
    $defaults = oxyfitDefaultMainBannerConfig();
    $in = oxyfitDecodeConfigJson($value, []);
    $out = $defaults;
    if (array_key_exists('enabled', $in)) {
        $out['enabled'] = is_bool($in['enabled']) ? $in['enabled'] : filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN);
    }
    $imageUrl = is_scalar($in['imageUrl'] ?? null) ? trim((string)$in['imageUrl']) : '';
    if ($imageUrl !== '') {
        if (strlen($imageUrl) > 2048) {
            $errors[] = 'Banner image URL is too long.';
        } elseif (!oxyfitIsValidImageAssetUrl($imageUrl)) {
            $errors[] = 'Banner image must be a PNG, JPG, WebP, GIF or AVIF URL.';
        } else {
            $out['imageUrl'] = sanitizeConfigUrl($imageUrl);
        }
    }
    $alt = is_scalar($in['alt'] ?? null) ? trim(strip_tags((string)$in['alt'])) : '';
    if (mb_strlen($alt) > 160) $alt = mb_substr($alt, 0, 160);
    $out['alt'] = oxyfitSafeText($alt, 160);
    $linkUrl = is_scalar($in['linkUrl'] ?? null) ? trim((string)$in['linkUrl']) : '';
    if ($linkUrl !== '') {
        if (strlen($linkUrl) > 2048) {
            $errors[] = 'Banner link URL is too long.';
        } elseif (sanitizeConfigUrl($linkUrl) === '') {
            $errors[] = 'Banner link must be a valid http(s) URL or safe path.';
        } else {
            $out['linkUrl'] = sanitizeConfigUrl($linkUrl);
        }
    }
    $out['heading'] = oxyfitSafeText($in['heading'] ?? '', 120);
    $out['body'] = oxyfitSafeText($in['body'] ?? '', 240);
    return $out;
}

function oxyfitNormalizeInstagramGalleryConfig($value, array &$errors = []) {
    $defaults = oxyfitDefaultInstagramGalleryConfig();
    $in = oxyfitDecodeConfigJson($value, []);
    $out = $defaults;
    if (array_key_exists('enabled', $in)) {
        $out['enabled'] = is_bool($in['enabled']) ? $in['enabled'] : filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN);
    }
    $isInstagram = static function ($url) {
        $parts = parse_url((string)$url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return false;
        $host = strtolower((string)($parts['host'] ?? ''));
        return in_array($host, ['instagram.com', 'www.instagram.com'], true);
    };
    $profileUrl = is_scalar($in['profileUrl'] ?? null) ? trim((string)$in['profileUrl']) : '';
    if ($profileUrl !== '') {
        if (strlen($profileUrl) > 2048 || !$isInstagram($profileUrl) || !preg_match('#^/[_A-Za-z0-9.]+/?$#', (string)(parse_url($profileUrl, PHP_URL_PATH) ?: ''))) {
            $errors[] = 'Instagram profile URL must be a profile link such as https://www.instagram.com/yourbusiness/.';
        } else {
            $out['profileUrl'] = rtrim($profileUrl, '/') . '/';
        }
    }
    $out['title'] = oxyfitSafeText($in['title'] ?? '', 120);
    $out['subtitle'] = oxyfitSafeText($in['subtitle'] ?? '', 240);
    $items = is_array($in['items'] ?? null) ? $in['items'] : [];
    $cleanItems = [];
    foreach ($items as $idx => $item) {
        if (!is_array($item)) continue;
        $url = is_scalar($item['url'] ?? null) ? trim((string)$item['url']) : '';
        if ($url === '') continue;
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: '');
        if (count($cleanItems) >= 24) {
            $errors[] = 'Instagram gallery supports at most 24 posts.';
            break;
        }
        if (strlen($url) > 2048 || !$isInstagram($url) || !preg_match('#^/(p|reel|tv)/[A-Za-z0-9_\-]+/?$#', $path)) {
            $errors[] = 'Gallery item ' . ($idx + 1) . ' must be an Instagram post, reel or TV link.';
            continue;
        }
        $entry = [
            'url' => rtrim($url, '/') . '/',
            'caption' => oxyfitSafeText($item['caption'] ?? '', 160),
            'alt' => oxyfitSafeText($item['alt'] ?? '', 160),
        ];
        $img = is_scalar($item['imageUrl'] ?? null) ? trim((string)$item['imageUrl']) : '';
        if ($img !== '') {
            if (!oxyfitIsValidImageAssetUrl($img)) {
                $errors[] = 'Gallery item ' . ($idx + 1) . ' image must be a PNG, JPG or WebP URL.';
            } else {
                $entry['imageUrl'] = sanitizeConfigUrl($img);
            }
        }
        $cleanItems[] = $entry;
    }
    $out['items'] = $cleanItems;
    return $out;
}

/**
 * Validate and normalise a map of admin/branding config keys for persistence.
 * Only explicitly allowed keys are accepted; values are sanitised by type.
 *
 * @param array $input     Raw requested key => value pairs.
 * @param array $existing  Current config map (key => stored value).
 * @param bool  $allowSecrets Whether secret/smtp keys may be written (Root only).
 * @return array ['updates' => array<string,string>, 'errors' => string[]]
 */
function oxyfitSanitizeConfigUpdates(array $input, array $existing = [], $allowSecrets = true) {
    $updates = [];
    $errors = [];

    $urlKeys = [
        'logoUrl' => 2048, 'faviconUrl' => 2048, 'appIcon' => 2048,
        'footerLink' => 2048, 'supportUrl' => 2048, 'privacyUrl' => 2048,
        'termsUrl' => 2048, 'loginBackgroundUrl' => 2048,
        'sidebarLogoUrl' => 2048, 'loginLogoUrl' => 2048,
        'mobileLogoUrl' => 2048, 'idCardLogoUrl' => 2048
    ];
    $textKeys = [
        'appTitle' => 120, 'appSubtitle' => 120, 'footerText' => 200,
        'receiptHeader' => 200, 'receiptFooter' => 500, 'whatsappSignature' => 200,
        'sidebarTitle' => 120, 'sidebarSubtitle' => 120,
        'loginTitle' => 120, 'loginSubtitle' => 120,
        'mobileTitle' => 120,
        'idCardTitle' => 120, 'idCardFooterNote' => 200,
        'businessCategory' => 50, 'currency' => 10, 'timezone' => 64, 'locale' => 20,
        'terminologyJson' => 8000, 'enabledModules' => 4000
    ];

    $boolKeys = [
        'sidebarShowLogo', 'sidebarShowTitle', 'sidebarShowSubtitle',
        'loginShowLogo', 'loginShowTitle', 'loginShowSubtitle', 'loginShowVersion',
        'mobileShowLogo', 'mobileShowTitle',
        'idCardShowLogo', 'idCardShowTitle', 'idCardShowBranch', 'idCardShowContact', 'idCardShowQr',
        // Full logo vs icon-only display mode (mutually exclusive per area; 'true' = icon-only)
        'sidebarLogoIconOnly', 'loginLogoIconOnly', 'mobileLogoIconOnly', 'idCardLogoIconOnly'
    ];
    foreach ($boolKeys as $key) {
        if (!array_key_exists($key, $input)) continue;
        $rawBool = is_bool($input[$key]) ? $input[$key] : filter_var($input[$key], FILTER_VALIDATE_BOOLEAN);
        $updates[$key] = $rawBool ? 'true' : 'false';
    }

    foreach ($urlKeys as $key => $maxLen) {
        if (!array_key_exists($key, $input)) continue;
        $raw = is_scalar($input[$key]) ? trim((string)$input[$key]) : '';
        if ($raw === '') {
            $updates[$key] = '';
            continue;
        }
        if (strlen($raw) > $maxLen) {
            $errors[] = "The value for {$key} is too long.";
            continue;
        }
        $clean = sanitizeConfigUrl($raw);
        if ($clean === '') {
            $errors[] = "The value for {$key} is not a valid URL or safe path.";
            continue;
        }
        $updates[$key] = $clean;
    }

    foreach ($textKeys as $key => $maxLen) {
        if (!array_key_exists($key, $input)) continue;
        if (!is_scalar($input[$key]) && $input[$key] !== null) {
            $errors[] = "The value for {$key} must be text.";
            continue;
        }
        $updates[$key] = oxyfitSafeText((string)($input[$key] ?? ''), $maxLen);
    }

    if (array_key_exists('primaryColor', $input)) {
        $color = is_scalar($input['primaryColor']) ? trim((string)$input['primaryColor']) : '';
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $errors[] = 'Brand accent color must be a hex color like #d90429.';
        } else {
            $updates['primaryColor'] = strtolower($color);
        }
    }

    if (array_key_exists('legalContent', $input)) {
        if (!is_scalar($input['legalContent']) && $input['legalContent'] !== null) {
            $errors[] = 'Legal content must be text.';
        } else {
            $text = str_replace(["\r\n", "\r"], "\n", (string)($input['legalContent'] ?? ''));
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
            $text = trim($text);
            if (mb_strlen($text) > 20000) {
                $errors[] = 'Legal content must be 20,000 characters or fewer.';
            } else {
                $updates['legalContent'] = $text;
            }
        }
    }

    if (array_key_exists('contactPhone', $input)) {
        $phone = is_scalar($input['contactPhone']) ? trim((string)$input['contactPhone']) : '';
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $phone)) {
            $errors[] = 'Contact phone number is invalid.';
        } else {
            $updates['contactPhone'] = $phone;
        }
    }

    if (array_key_exists('contactEmail', $input)) {
        $email = is_scalar($input['contactEmail']) ? trim((string)$input['contactEmail']) : '';
        if ($email !== '') {
            $ev = validateEmailValue($email, false);
            if (empty($ev['valid'])) {
                $errors[] = 'Contact email address is invalid.';
            } else {
                $updates['contactEmail'] = $ev['email'];
            }
        } else {
            $updates['contactEmail'] = '';
        }
    }

    if (array_key_exists('idCardContactPhone', $input)) {
        $phone = is_scalar($input['idCardContactPhone']) ? trim((string)$input['idCardContactPhone']) : '';
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $phone)) {
            $errors[] = 'ID card contact phone number is invalid.';
        } else {
            $updates['idCardContactPhone'] = $phone;
        }
    }

    if (array_key_exists('idCardContactEmail', $input)) {
        $email = is_scalar($input['idCardContactEmail']) ? trim((string)$input['idCardContactEmail']) : '';
        if ($email !== '') {
            $ev = validateEmailValue($email, false);
            if (empty($ev['valid'])) {
                $errors[] = 'ID card contact email address is invalid.';
            } else {
                $updates['idCardContactEmail'] = $ev['email'];
            }
        } else {
            $updates['idCardContactEmail'] = '';
        }
    }

    if (array_key_exists('newAdmissionEnabled', $input)) {
        $updates['newAdmissionEnabled'] = filter_var($input['newAdmissionEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $updates['new_admission_active'] = filter_var($input['newAdmissionEnabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('new_admission_active', $input)) {
        $updates['new_admission_active'] = filter_var($input['new_admission_active'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('beltExamEnabled', $input)) {
        $updates['beltExamEnabled'] = filter_var($input['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $updates['belt_exam_active'] = filter_var($input['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('belt_exam_active', $input)) {
        $updates['belt_exam_active'] = filter_var($input['belt_exam_active'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('beltExamLimit', $input)) {
        $limit = is_numeric($input['beltExamLimit']) ? (int)$input['beltExamLimit'] : -1;
        if ($limit < 0 || $limit > 100000) {
            $errors[] = 'Belt exam limit must be between 0 and 100000.';
        } else {
            $updates['beltExamLimit'] = (string)$limit;
        }
    }
    if (array_key_exists('mainBannerConfig', $input)) {
        $bannerErrors = [];
        $banner = oxyfitNormalizeMainBannerConfig($input['mainBannerConfig'], $bannerErrors);
        if ($bannerErrors) $errors = array_merge($errors, $bannerErrors);
        else $updates['mainBannerConfig'] = json_encode($banner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (array_key_exists('instagramGalleryConfig', $input)) {
        $galleryErrors = [];
        $gallery = oxyfitNormalizeInstagramGalleryConfig($input['instagramGalleryConfig'], $galleryErrors);
        if ($galleryErrors) $errors = array_merge($errors, $galleryErrors);
        else $updates['instagramGalleryConfig'] = json_encode($gallery, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (array_key_exists('beltExamExpiry', $input)) {
        $expiry = is_scalar($input['beltExamExpiry']) ? trim((string)$input['beltExamExpiry']) : '';
        if ($expiry !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $expiry);
            if (!$dt || $dt->format('Y-m-d') !== $expiry) {
                $errors[] = 'Belt exam expiry must be a valid date in YYYY-MM-DD format.';
            } else {
                $updates['beltExamExpiry'] = $expiry;
            }
        } else {
            $updates['beltExamExpiry'] = '';
        }
    }

    if (!$allowSecrets) {
        return ['updates' => $updates, 'errors' => $errors];
    }

    if (array_key_exists('googleOAuthEnabled', $input)) {
        $updates['googleOAuthEnabled'] = filter_var($input['googleOAuthEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
    }
    if (array_key_exists('googleClientId', $input)) {
        $cid = is_scalar($input['googleClientId']) ? trim((string)$input['googleClientId']) : '';
        if ($cid !== '' && !preg_match('/^[A-Za-z0-9._\-]{6,190}\.apps\.googleusercontent\.com$/', $cid)) {
            $errors[] = 'Google Client ID must end with .apps.googleusercontent.com.';
        } else {
            $updates['googleClientId'] = $cid;
        }
    }
    $existingSecretStored = (string)($existing['googleClientSecret'] ?? '');
    $existingSecretExists = $existingSecretStored !== '' && oxyfitDecryptSecret($existingSecretStored) !== '';
    if (!empty($input['googleClientSecretClear'])) {
        $updates['googleClientSecret'] = '';
    } elseif (array_key_exists('googleClientSecret', $input)) {
        $secret = is_scalar($input['googleClientSecret']) ? trim((string)$input['googleClientSecret']) : '';
        $isMask = ($secret === '••••••••' || $secret === '********');
        if ($isMask || $secret === '') {
            if (!$existingSecretExists && $secret === '') {
                // Nothing to preserve; leave unset unless explicitly clearing.
            }
        } elseif (!preg_match('/^[A-Za-z0-9_\-\/+]{6,200}$/', $secret)) {
            $errors[] = 'Google Client Secret contains invalid characters.';
        } else {
            $updates['googleClientSecret'] = oxyfitEncryptSecret($secret);
        }
    }

    if (array_key_exists('smtp', $input)) {
        if (!is_array($input['smtp'])) {
            $errors[] = 'SMTP configuration must be an object.';
        } else {
            $in = $input['smtp'];
            $existingSmtp = [];
            if (!empty($existing['smtp'])) {
                $decodedExisting = is_string($existing['smtp']) ? json_decode($existing['smtp'], true) : $existing['smtp'];
                if (is_array($decodedExisting)) $existingSmtp = $decodedExisting;
            }
            $host = is_scalar($in['host'] ?? null) ? trim((string)$in['host']) : '';
            $port = is_numeric($in['port'] ?? null) ? (int)$in['port'] : 587;
            $enc = strtolower(trim((string)($in['encryption'] ?? 'tls')));
            $username = oxyfitSafeText($in['username'] ?? '', 200);
            $fromName = oxyfitSafeText($in['fromName'] ?? '', 120);
            $fromEmail = trim((string)($in['fromEmail'] ?? ''));
            $passIn = is_scalar($in['password'] ?? null) ? trim((string)$in['password']) : '';

            if ($host === '' || strlen($host) > 253 || !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host)) {
                $errors[] = 'SMTP host is invalid.';
            }
            if ($port < 1 || $port > 65535) {
                $errors[] = 'SMTP port must be between 1 and 65535.';
            }
            if (!in_array($enc, ['tls', 'ssl', 'none', ''], true)) {
                $errors[] = 'SMTP encryption must be tls, ssl, or none.';
            }
            if ($fromEmail !== '') {
                $ev = validateEmailValue($fromEmail, false);
                if (empty($ev['valid'])) {
                    $errors[] = 'SMTP from email address is invalid.';
                } else {
                    $fromEmail = $ev['email'];
                }
            }
            $passStored = '';
            if ($passIn !== '' && $passIn !== '••••••••' && $passIn !== '********') {
                $passStored = oxyfitEncryptSecret($passIn);
            } elseif (!empty($existingSmtp['password'])) {
                $passStored = (string)$existingSmtp['password'];
            } elseif (!empty($existingSmtp['passwordEnc'])) {
                $passStored = (string)$existingSmtp['passwordEnc'];
            }
            if (empty($errors)) {
                $updates['smtp'] = json_encode([
                    'host' => $host,
                    'port' => $port,
                    'encryption' => ($enc === 'none') ? '' : $enc,
                    'username' => $username,
                    'password' => $passStored,
                    'fromName' => $fromName,
                    'fromEmail' => $fromEmail,
                    'isDefault' => true
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    return ['updates' => $updates, 'errors' => $errors];
}

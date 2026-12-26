<?php
// Public API Routes (Unauthenticated Portals & Health/Version)

require_once __DIR__ . '/../../includes/services/workflows.php';
require_once __DIR__ . '/../../includes/services/smtp.php';
require_once __DIR__ . '/../../includes/services/payments.php';


// ==========================================================================
// PAYMENT GATEWAY WEBHOOK / RETURN HELPERS
// ==========================================================================

function oxyfitPublicFindGatewayOrder(PDO $db, string $provider, string $providerOrderId, string $localOrderId = ''): ?array {
    if ($providerOrderId !== '') {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE provider = ? AND providerOrderId = ? ORDER BY createdAt DESC LIMIT 1");
        $st->execute([$provider, $providerOrderId]);
        $row = $st->fetch();
        if ($row) return $row;
    }
    if ($localOrderId !== '') {
        $st = $db->prepare("SELECT * FROM payment_orders WHERE id = ? AND provider = ? LIMIT 1");
        $st->execute([$localOrderId, $provider]);
        $row = $st->fetch();
        if ($row) return $row;
    }
    return null;
}

function oxyfitPublicRecordGatewayTxn(PDO $db, array $order, array $verified, string $source = 'webhook', string $event = ''): array {
    $txnId = (string)($verified['transactionId'] ?? '');
    if ($txnId !== '') {
        $db->prepare("UPDATE payment_orders SET providerTransactionId = ?, updatedAt = ? WHERE id = ? AND (providerTransactionId IS NULL OR providerTransactionId = '')")
            ->execute([$txnId, date('c'), $order['id']]);
    }
    $res = oxyfitCompletePaymentOrder($db, $order, $verified, null);
    logAudit('financials', 'payment_' . $source, 'payment_orders', $order['id'],
        ucfirst((string)$order['provider']) . " {$source} confirmed payment for order {$order['id']}.",
        ['provider' => $order['provider'], 'event' => $event, 'transactionId' => $txnId],
        null, $order['institutionId'] ?? null, $order['branchId'] ?? null);
    return $res;
}

function oxyfitPublicReturnWantsJson(): bool {
    return stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
}

function oxyfitPublicReturnRespond(bool $ok, string $message, string $orderId = '', int $httpCode = 200, string $status = ''): void {
    $status = $status !== '' ? $status : ($ok ? 'paid' : 'pending');
    if (oxyfitPublicReturnWantsJson()) {
        jsonResponse(['success' => $ok, 'status' => $status, 'orderId' => $orderId, 'message' => $message], $httpCode);
    }
    http_response_code($httpCode);
    header('Content-Type: text/html; charset=utf-8');
    $site = rtrim(oxyfit_site_url(), '/');
    $redirect = $site . '/?payment=' . ($ok ? 'success' : rawurlencode($status)) . ($orderId !== '' ? '&order=' . rawurlencode($orderId) : '') . '#member-portal';
    $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeRedirect = htmlspecialchars($redirect, ENT_QUOTES, 'UTF-8');
    $title = $ok ? 'Payment verified' : ($status === 'failed' ? 'Payment not completed' : 'Payment status pending');
    $icon = $ok ? '&#10003;' : ($status === 'failed' ? '&#10005;' : '&#8226;');
    $bg = $ok ? '#064e3b' : ($status === 'failed' ? '#7f1d1d' : '#334155');
    $fg = $ok ? '#34d399' : ($status === 'failed' ? '#fca5a5' : '#cbd5e1');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta http-equiv="refresh" content="4;url=' . $safeRedirect . '">'
        . '<title>' . $title . ' - OxyFit</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b1220;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#e2e8f0}'
        . '.card{max-width:420px;width:90%;background:#111a2e;border:1px solid rgba(148,163,184,.25);border-radius:18px;padding:32px;text-align:center;box-shadow:0 25px 60px rgba(0,0,0,.45)}'
        . '.dot{width:56px;height:56px;border-radius:50%;margin:0 auto 18px;display:flex;align-items:center;justify-content:center;font-size:28px;background:' . $bg . ';color:' . $fg . '}'
        . 'h1{font-size:19px;margin:0 0 8px}p{font-size:14px;line-height:1.5;color:#94a3b8;margin:0 0 22px}'
        . 'a{display:inline-block;background:#10b981;color:#04130d;font-weight:700;text-decoration:none;padding:11px 22px;border-radius:10px;font-size:14px}</style></head><body>'
        . '<div class="card"><div class="dot">' . $icon . '</div>'
        . '<h1>' . $title . '</h1>'
        . '<p>' . $safeMsg . '</p><a href="' . $safeRedirect . '">Return to OxyFit</a></div></body></html>';
    exit;
}

function handlePublicRoutes($path, $method) {
    $db = getDB();

    // 1. Version Endpoint (includes short dynamic release bullet points for update dropdown)
    if ($path === '/version' || $path === '/public/version') {
        $rel = getLatestReleaseUpdateInfo($db ?: null);
        // Release notes reach every signed-in user, so platform-internal items are not listed.
        $internal = '/\b(root|super\s*admin|backbone)\b/i';
        $rel['updates'] = array_values(array_filter($rel['updates'], fn($u) => !preg_match($internal, (string)$u)));
        if (preg_match($internal, (string)$rel['title'])) $rel['title'] = 'Platform release v' . ltrim((string)APP_VERSION, 'vV');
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
        if (!checkRateLimit('public_captcha:' . getClientIp(), 60, 300)) {
            jsonError('Too many security check requests. Please wait a moment and try again.', 429);
        }
        jsonResponse(generateCaptcha());
    }

    // 2b. Public Branding Payload (safe subset for login/public pages — never includes secrets)
    if ($path === '/public/branding' && $method === 'GET') {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        jsonResponse([
            'success' => true,
            'branding' => getPublicBrandingPayload($db ?: null)
        ]);
    }

    // 2c. Central Mobile App Configuration (API / tenant infrastructure only — never the public website).
    if ($path === '/public/mobile-config' && $method === 'GET') {
        header('Cache-Control: public, max-age=300');
        $domain = oxyfitDomainConfig();
        jsonResponse([
            'success' => true,
            'config' => [
                'apiBaseUrl' => $domain['apiUrl'],
                'saasBaseUrl' => $domain['saasUrl'],
                'tenantPattern' => $domain['tenantPattern'],
                'demoUrl' => $domain['demoUrl'],
                'loginUrl' => $domain['loginUrl'],
                'publicSiteUrl' => $domain['publicUrl'],
                'docsUrl' => $domain['docsUrl'],
                'contactEmail' => $domain['contactEmail'],
                'contactPhone' => $domain['contactPhone'],
                'appVersion' => APP_VERSION,
            ],
            'message' => 'Use the SaaS API base URL and tenant routing for all app requests. Never hardcode a single tenant.'
        ]);
    }

    // Resolve optional public tenant parameter (institution id or code) to a scoped institution id.
    $resolvePublicInstId = static function ($params, ?PDO $conn): ?string {
        $raw = trim((string)($params['institution'] ?? ($params['tenant'] ?? ($params['institutionSlug'] ?? ($params['institutionId'] ?? '')))));
        if ($raw === '') return 'inst_default';
        if (strlen($raw) > 80 || !$conn) return null;
        $st = $conn->prepare("SELECT id FROM institutions WHERE id = ? OR LOWER(code) = LOWER(?) LIMIT 1");
        $st->execute([$raw, $raw]);
        $row = $st->fetch();
        return $row ? (string)$row['id'] : null;
    };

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
        $admissionGate = getNewAdmissionGateStatus($db, $instId);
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
            'newAdmissionEnabled' => $admissionGate['enabled'],
            'newAdmissionReason' => $admissionGate['reason'],
            'form' => ($formError === null && $form) ? [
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
        $instId = $resolvePublicInstId($_GET, $db);
        if ($instId === null) {
            jsonError('Verification record not found.', 404);
        }
        $pubBrand = getPublicBrandingPayload($db ?: null);
        $safeMedia = static function ($url) {
            $url = trim((string)$url);
            if ($url === '' || !isSafeExternalHttpUrl($url) && !preg_match('#^(assets|uploads)/[A-Za-z0-9._/\-]+$#', $url)) {
                return '';
            }
            return $url;
        };
        $safeContact = static function ($val, $max = 160) {
            $val = trim(strip_tags((string)$val));
            if (mb_strlen($val) > $max) $val = mb_substr($val, 0, $max);
            return $val;
        };
        $defaultInstName = ($pubBrand['appTitle'] ?? '') !== '' ? $pubBrand['appTitle'] : 'OxyFit';
        $defaultLogo = $safeMedia($pubBrand['logoUrl'] ?? '') ?: 'assets/oxyfit-logo.png';
        $brandTitle = $safeContact($pubBrand['idCardTitle'] ?? '', 120) ?: $defaultInstName;
        $brandLogo = $safeMedia($pubBrand['idCardLogoUrl'] ?? '') ?: $defaultLogo;
        $brandPhone = $safeContact($pubBrand['idCardContactPhone'] ?? '', 40) ?: $safeContact($pubBrand['contactPhone'] ?? '', 40);
        $brandEmail = $safeContact($pubBrand['idCardContactEmail'] ?? '', 160) ?: $safeContact($pubBrand['contactEmail'] ?? '', 160);
        $brandFooterNote = $safeContact($pubBrand['idCardFooterNote'] ?? '', 200);
        $brandShow = [
            'idCardShowLogo' => ($pubBrand['idCardShowLogo'] ?? true) !== false,
            'idCardShowTitle' => ($pubBrand['idCardShowTitle'] ?? true) !== false,
            'idCardShowBranch' => ($pubBrand['idCardShowBranch'] ?? true) !== false,
            'idCardShowContact' => ($pubBrand['idCardShowContact'] ?? true) !== false,
            'idCardShowQr' => ($pubBrand['idCardShowQr'] ?? true) !== false,
        ];
        $branchFields = static function ($row) use ($safeMedia, $safeContact) {
            $address = implode(', ', array_unique(array_filter([
                $safeContact($row['branchAddress'] ?? '', 200),
                $safeContact($row['branchCity'] ?? '', 100),
                $safeContact($row['branchState'] ?? '', 100),
            ], static function ($v) { return $v !== ''; })));
            return [
                'branchId' => $row['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId),
                'branchName' => $row['branchName'] ?: ($row['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId)),
                'branchCode' => ($row['branchCode'] ?? '') ?: ($row['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId)),
                'branchAddress' => $address,
                'branchPhone' => $safeContact($row['branchPhone'] ?? '', 40),
                'branchEmail' => $safeContact($row['branchEmail'] ?? '', 160),
                'branchLogo' => $safeMedia($row['branchLogo'] ?? ''),
            ];
        };
        $branchCols = "b.code AS branchCode, b.name AS branchName, b.phone AS branchPhone, b.email AS branchEmail, b.address AS branchAddress, b.city AS branchCity, b.state AS branchState, b.logoUrl AS branchLogo";
        $stmt = $db->prepare("SELECT s.id, s.institutionId, s.studentId, s.name, s.belt, s.branchId, s.accountStatus, s.joinDate, s.matHours, s.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, {$branchCols} FROM students s LEFT JOIN institutions i ON i.id = s.institutionId LEFT JOIN branches b ON (b.code = s.branchId OR b.id = s.branchId) AND b.institutionId = s.institutionId WHERE LOWER(s.studentId) = LOWER(?) AND s.institutionId = ? AND s.accountStatus != 'retired' LIMIT 1");
        $stmt->execute([$id, $instId]);
        $student = $stmt->fetch();
        if ($student) {
            $avatar = $safeMedia($student['avatar'] ?? '');
            $instLogo = $safeMedia($student['institutionLogo'] ?? '');
            $br = $branchFields($student);
            $member = [
                'id' => $student['id'],
                'institutionId' => $student['institutionId'],
                'memberType' => 'Student',
                'memberCode' => $student['studentId'],
                'studentId' => $student['studentId'],
                'name' => $student['name'],
                'roleOrBelt' => $student['belt'] ?: 'White Belt',
                'belt' => $student['belt'] ?: 'White Belt',
                'branchId' => $br['branchId'],
                'branchName' => $br['branchName'],
                'branchCode' => $br['branchCode'],
                'branchAddress' => $br['branchAddress'],
                'branchPhone' => $br['branchPhone'],
                'branchEmail' => $br['branchEmail'],
                'branchLogo' => $br['branchLogo'],
                'institutionName' => $student['institutionName'] ?: $defaultInstName,
                'institutionLogo' => $instLogo ?: $defaultLogo,
                'brandTitle' => $brandTitle,
                'brandLogo' => $brandLogo,
                'contactPhone' => $brandPhone,
                'contactEmail' => $brandEmail,
                'idCardFooterNote' => $brandFooterNote,
                'idCardShowLogo' => $brandShow['idCardShowLogo'],
                'idCardShowTitle' => $brandShow['idCardShowTitle'],
                'idCardShowBranch' => $brandShow['idCardShowBranch'],
                'idCardShowContact' => $brandShow['idCardShowContact'],
                'idCardShowQr' => $brandShow['idCardShowQr'],
                'joinDate' => $student['joinDate'] ?: '',
                'matHours' => (int)($student['matHours'] ?? 0),
                'accountStatus' => $student['accountStatus'] ?: 'active',
                'status' => $student['accountStatus'] ?: 'active',
                'avatar' => $avatar ?: $defaultLogo
            ];
            jsonResponse(['verified' => true, 'success' => true, 'member' => $member]);
        }

        // Also support Staff / Employee verification by Staff ID (excluding Root/Super Admin accounts)
        $uStmt = $db->prepare("SELECT u.id, u.institutionId, u.staffId, u.username, u.name, u.role, u.designation, u.branchId, u.status, u.joiningDate, u.avatar, i.name AS institutionName, i.logoUrl AS institutionLogo, {$branchCols} FROM users u LEFT JOIN institutions i ON i.id = u.institutionId LEFT JOIN branches b ON (b.code = u.branchId OR b.id = u.branchId) AND b.institutionId = u.institutionId WHERE LOWER(COALESCE(u.staffId, '')) = LOWER(?) AND u.institutionId = ? AND u.staffId IS NOT NULL AND u.staffId != '' AND LOWER(u.username) != 'root' AND LOWER(u.role) NOT IN ('root', 'super_admin', 'admin', 'tenant_admin', 'member') AND LOWER(COALESCE(u.status, 'active')) = 'active' LIMIT 1");
        $uStmt->execute([$id, $instId]);
        $staff = $uStmt->fetch();
        if ($staff) {
            $avatar = $safeMedia($staff['avatar'] ?? '');
            $instLogo = $safeMedia($staff['institutionLogo'] ?? '');
            $br = $branchFields($staff);
            $staffOut = [
                'id' => $staff['id'],
                'institutionId' => $staff['institutionId'],
                'memberType' => 'Staff',
                'memberCode' => $staff['staffId'] ?: $staff['username'],
                'staffId' => $staff['staffId'] ?: $staff['username'],
                'name' => $staff['name'],
                'roleOrBelt' => ($staff['designation'] ?: strtoupper((string)$staff['role'])),
                'branchId' => $br['branchId'],
                'branchName' => $br['branchName'],
                'branchCode' => $br['branchCode'],
                'branchAddress' => $br['branchAddress'],
                'branchPhone' => $br['branchPhone'],
                'branchEmail' => $br['branchEmail'],
                'branchLogo' => $br['branchLogo'],
                'institutionName' => $staff['institutionName'] ?: $defaultInstName,
                'institutionLogo' => $instLogo ?: $defaultLogo,
                'brandTitle' => $brandTitle,
                'brandLogo' => $brandLogo,
                'contactPhone' => $brandPhone,
                'contactEmail' => $brandEmail,
                'idCardFooterNote' => $brandFooterNote,
                'idCardShowLogo' => $brandShow['idCardShowLogo'],
                'idCardShowTitle' => $brandShow['idCardShowTitle'],
                'idCardShowBranch' => $brandShow['idCardShowBranch'],
                'idCardShowContact' => $brandShow['idCardShowContact'],
                'idCardShowQr' => $brandShow['idCardShowQr'],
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
        $instId = $resolvePublicInstId($_GET, $db);
        if ($instId === null) {
            jsonError('Student candidate record not found.', 404);
        }
        $gate = getBeltExamGateStatus($db, $instId);
        if (!$gate['enabled']) {
            jsonError($gate['reason'] ?: 'Belt Examination Portal is disabled.', 403);
        }
        $rawQuery = trim((string)($_GET['studentId'] ?? ($_GET['query'] ?? ($_GET['id'] ?? ''))));
        if ($rawQuery === '' || strlen($rawQuery) > 64 || !$db) {
            jsonError('Please enter a valid Student ID.', 400);
        }
        // Exact Student ID match only — never expose directory search by name/phone.
        $stmt = $db->prepare("SELECT studentId, name, belt, branchId, joinDate, matHours, avatar, accountStatus FROM students WHERE LOWER(studentId) = LOWER(?) AND institutionId = ? AND accountStatus = 'active' LIMIT 1");
        $stmt->execute([$rawQuery, $instId]);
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
                'branchId' => $student['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId),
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

        $instId = resolveInstitutionIdByHost($db, 'inst_default');
        // Default public New Admission portal honours the central availability gate.
        // Custom application forms (formSlug) have their own independent lifecycle.
        if (empty($body['formSlug'])) {
            $admissionGate = getNewAdmissionGateStatus($db, $instId);
            if (!$admissionGate['enabled']) {
                jsonError($admissionGate['reason'] ?: 'New admissions are currently disabled by administration.', 403);
            }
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

        $institutionId = $instId;
        $branchId = oxyfitSafeText($body['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId), 40) ?: oxyfitResolveDefaultBranchId($db, $instId);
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
        $avatarRaw = trim((string)($body['avatar'] ?? ''));
        // The portal's default placeholder path is not an uploaded file; store empty to use the default avatar.
        if ($avatarRaw === '' || $avatarRaw === 'assets/user.jpg' || $avatarRaw === 'assets/avatar-placeholder.png') {
            $avatarRaw = '';
        }
        $avatarCheck = validateUploadedFileData($avatarRaw, 5242880, ['image/jpeg', 'image/png', 'image/webp']);
        if (!$avatarCheck['valid']) {
            jsonError('Photo error: ' . $avatarCheck['error']);
        }
        $avatarClean = (string)($avatarCheck['data'] ?? '');
        $docNorm = oxyfitNormalizeDocumentList($body['documents'] ?? [], 5);
        if (empty($docNorm['ok'])) {
            jsonError($docNorm['error'] ?? 'Invalid document upload.');
        }
        $docs = $docNorm['documents'] ?? [];

        $admissionDate = oxyfitResolveAdmissionDate($body['admissionDate'] ?? $body['joinDate'] ?? '', true);
        if ($admissionDate === null) jsonError('Admission date must be a valid date (YYYY-MM-DD).', 400);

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
        $defaultLevel = oxyfitDefaultMemberLevel($db, $institutionId);
        dbRunInTransaction(function (PDO $tx) use ($formId, $appId, $institutionId, $fullName, $firstName, $middleName, $lastName, $email, $phone, $branchId, $gender, $dob, $bloodGroup, $membershipPlan, $admissionDate, $medicalNotes, $parentName, $address, $city, $state, $pincode, $govIdType, $govIdNumber, $avatarClean, $docs, $now, $defaultLevel) {
            if ($formId) {
                // Atomic quota enforcement: only increment while under the max limit.
                $inc = $tx->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ? AND (COALESCE(maxSubmissions, 0) = 0 OR submissionCount < maxSubmissions)");
                $inc->execute([$formId]);
                if ($inc->rowCount() < 1) {
                    throw new DomainException('MAX_SUBMISSIONS');
                }
            }
            $stmt = $tx->prepare("INSERT INTO pending_admissions (id, institutionId, formId, applicationId, name, firstName, middleName, lastName, email, phone, branchId, gender, dob, bloodGroup, belt, membershipPlan, admissionDate, medicalNotes, parentName, emergName, emergPhone, emergRelation, address, city, state, pincode, govIdType, govIdNumber, avatar, documentsJson, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)");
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
                $defaultLevel,
                $membershipPlan,
                $admissionDate,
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
                $avatarClean,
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
        if (!$db) {
            jsonError('Database unavailable.', 503);
        }
        $body = getJsonBody();
        $instId = $resolvePublicInstId(array_merge($_GET, is_array($body) ? $body : []), $db);
        if ($instId === null) {
            jsonError('Student record not found for Student ID provided.', 404);
        }
        $gate = getBeltExamGateStatus($db, $instId);
        if (!$gate['enabled']) {
            jsonError($gate['reason'] ?: 'Belt Examination Portal is disabled.', 403);
        }
        if (!verifyCaptcha($body['captchaToken'] ?? '', $body['captchaAnswer'] ?? '')) {
            jsonError('Security CAPTCHA verification failed.');
        }

        $studentId = oxyfitSafeText($body['studentId'] ?? '', 64);
        if ($studentId === '') {
            jsonError('Student ID is required.', 400);
        }
        $stmt = $db->prepare("SELECT * FROM students WHERE LOWER(studentId) = LOWER(?) AND institutionId = ? AND accountStatus = 'active' LIMIT 1");
        $stmt->execute([$studentId, $instId]);
        $student = $stmt->fetch();
        if (!$student) {
            jsonError('Student record not found for Student ID provided.', 404);
        }

        $allowedBelts = oxyfitInstitutionLevelOptions($db, $instId);
        $defaultTarget = $allowedBelts[1] ?? ($allowedBelts[0] ?? 'Yellow Belt');
        $targetRaw = oxyfitSafeText($body['targetBelt'] ?? $defaultTarget, 60) ?: $defaultTarget;
        $targetBelt = oxyfitCanonicalMemberLevel($db, $instId, $targetRaw);
        if ($targetBelt === null) {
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
            $chkForm = $db->prepare("SELECT * FROM application_forms WHERE id = ? AND institutionId = ? LIMIT 1");
            $chkForm->execute([$candFormId, $student['institutionId'] ?? 'inst_default']);
            $validForm = $chkForm->fetch();
            if (!$validForm || ($validForm['status'] ?? '') !== 'active') {
                jsonError('Application form link is inactive or invalid.', 403);
            }
            if (!empty($validForm['expiresAt']) && strtotime($validForm['expiresAt']) < time()) {
                jsonError('This application link has expired.', 403);
            }
            if ((int)$validForm['maxSubmissions'] > 0 && (int)$validForm['submissionCount'] >= (int)$validForm['maxSubmissions']) {
                jsonError('Maximum submissions reached for this form link.', 403);
            }
            if (($validForm['accessMode'] ?? 'public') === 'token') {
                $tok = trim((string)($body['accessToken'] ?? ''));
                if ($tok === '' || !hash_equals((string)$validForm['accessToken'], $tok)) {
                    jsonError('A valid access token is required to submit this application form.', 403);
                }
            }
            $formId = $validForm['id'];
        }

        $dupStmt = $db->prepare("SELECT id FROM belt_exams WHERE studentId = ? AND targetBelt = ? AND status = 'pending'");
        $dupStmt->execute([$student['studentId'], $targetBelt]);
        if ($dupStmt->fetch()) {
            jsonError("A pending application already exists for {$student['name']} targeting {$targetBelt}.");
        }

        $examAppId = generateBeltExamId($student['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId), $student['institutionId'] ?? 'inst_default');
        $now = date('c');

        try {
            dbRunInTransaction(function (PDO $tx) use ($formId, $examAppId, $student, $targetBelt, $instructorRec, $notes, $now) {
                if ($formId) {
                    // Atomic quota enforcement: only increment while under the max limit.
                    $inc = $tx->prepare("UPDATE application_forms SET submissionCount = submissionCount + 1 WHERE id = ? AND (COALESCE(maxSubmissions, 0) = 0 OR submissionCount < maxSubmissions)");
                    $inc->execute([$formId]);
                    if ($inc->rowCount() < 1) {
                        throw new DomainException('MAX_SUBMISSIONS');
                    }
                }
                $tx->prepare("INSERT INTO belt_exams (id, institutionId, formId, examAppId, studentId, candidateName, dojoBranch, joinDate, matHours, currentBelt, targetBelt, instructorRec, notes, status, submittedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)")
                   ->execute([
                       $examAppId,
                       $student['institutionId'] ?? 'inst_default',
                       $formId,
                       $examAppId,
                       $student['studentId'],
                       $student['name'],
                       $student['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId),
                       $student['joinDate'] ?? '',
                       (int)($student['matHours'] ?? 0),
                       $student['belt'] ?? 'White Belt',
                       $targetBelt,
                       $instructorRec,
                       $notes,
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
            error_log('[Public Belt Exam] ' . $txe->getMessage());
            jsonError('Unable to submit application right now. Please try again.', 500);
        }

        logActivity('Belt Exam Application', "Belt exam application submitted for {$student['name']} ({$targetBelt}).", 'system', 'Public Portal', '', $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        logAudit('exams', 'belt_exam_submitted', 'belt_exam', $examAppId, "Belt exam #{$examAppId} submitted for {$student['studentId']}.", ['targetBelt' => $targetBelt], null, $student['institutionId'] ?? 'inst_default', $student['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));

        try {
            $parentName = trim((string)($student['parentName'] ?? ''));
            triggerWorkflowEvent($db, 'exam_submitted', [
                'institutionId' => $student['institutionId'] ?? 'inst_default',
                'branchId' => $student['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId),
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

    // Self-service password reset: complete reset using an emailed one-time token
    if ($path === '/auth/reset-password' && $method === 'POST') {
        if (!checkRateLimit('pwd_reset:' . getClientIp(), 10, 300)) {
            jsonError('Too many attempts. Please wait a few minutes and try again.', 429);
        }
        $body = getJsonBody();
        $token = trim((string)($body['token'] ?? ''));
        $newPass = (string)($body['newPassword'] ?? ($body['password'] ?? ''));
        $confirmPass = (string)($body['confirmPassword'] ?? '');

        if ($token === '') jsonError('Reset token is required.');
        if ($confirmPass !== '' && $confirmPass !== $newPass) jsonError('Passwords do not match.');

        $reset = findPasswordResetByToken($db, $token);
        if (!$reset) {
            jsonError('This password reset link is invalid or has expired. Please request a new one.', 400);
        }

        $uStmt = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $uStmt->execute([$reset['userId']]);
        $target = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            jsonError('This password reset link is no longer valid.', 400);
        }
        $status = strtolower((string)($target['status'] ?? 'active'));
        if ($status !== '' && !in_array($status, ['active', 'enabled', '1', 'true'], true)) {
            jsonError('This account is inactive. Please contact your administrator.', 403);
        }

        $set = oxyfitSetUserPassword($db, $target, $newPass, [
            'forRoot' => isRootUser($target),
            'mustChangePassword' => false,
        ]);
        if (empty($set['success'])) {
            jsonError($set['error'] ?? 'Password does not meet security requirements.');
        }
        $now = date('c');
        try {
            $db->prepare("UPDATE password_resets SET usedAt = ? WHERE userId = ? AND usedAt IS NULL")->execute([$now, $target['id']]);
        } catch (Throwable $pe) {}
        try {
            $sessRows = $db->query("SELECT token, userJson FROM sessions")->fetchAll();
            $delSess = $db->prepare("DELETE FROM sessions WHERE token = ?");
            foreach ($sessRows as $sessRow) {
                $uJson = json_decode((string)($sessRow['userJson'] ?? ''), true);
                if (is_array($uJson) && isset($uJson['id']) && (string)$uJson['id'] === (string)$target['id']) {
                    $delSess->execute([$sessRow['token']]);
                }
            }
        } catch (Throwable $se) {
            error_log('[PasswordReset] session revocation failed: ' . $se->getMessage());
        }

        logAudit('auth', 'password_reset_completed', 'user', $target['id'], "User @{$target['username']} completed password reset via emailed link.", [], null, $target['institutionId'] ?? 'inst_default', $target['branchId'] ?? null);
        jsonResponse(['success' => true, 'message' => 'Password updated successfully. You can now sign in.']);
    }

    // Self-service password reset request: always returns a generic response to prevent account enumeration
    if ($path === '/auth/request-reset' && $method === 'POST') {
        if (!checkRateLimit('pwd_req:' . getClientIp(), 10, 300)) {
            jsonError('Too many requests. Please wait a few minutes and try again.', 429);
        }
        $body = getJsonBody();
        $identifier = trim((string)($body['identifier'] ?? $body['email'] ?? $body['username'] ?? ''));
        if ($identifier === '') jsonError('Please enter your username or email address.');
        $captchaToken = trim((string)($body['captchaToken'] ?? ''));
        $captchaAnswer = $body['captchaAnswer'] ?? ($body['captcha'] ?? '');
        if ($captchaToken === '' || !verifyCaptcha($captchaToken, $captchaAnswer)) {
            jsonError('Please solve the security check correctly before requesting a reset link.', 400);
        }

        $generic = ['success' => true, 'message' => 'If an account with that information exists and has a valid email on file, a password reset link has been sent.'];

        if (!filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $stmt = $db->prepare("SELECT id, institutionId, branchId, username, name, email, role FROM users WHERE LOWER(username) = LOWER(?)");
            $stmt->execute([$identifier]);
        } else {
            $stmt = $db->prepare("SELECT id, institutionId, branchId, username, name, email, role FROM users WHERE LOWER(email) = LOWER(?)");
            $stmt->execute([$identifier]);
        }
        $matches = $stmt->fetchAll();
        // Ambiguous identifiers (same email across tenants) must not guess an account:
        // prefer a unique match within the host-resolved tenant, otherwise stay generic.
        if (count($matches) > 1) {
            $hostInstId = resolveInstitutionIdByHost($db, 'inst_default');
            $scoped = array_values(array_filter($matches, static function ($m) use ($hostInstId) {
                return (string)($m['institutionId'] ?? 'inst_default') === (string)$hostInstId;
            }));
            if (count($scoped) === 1) {
                $matches = $scoped;
            }
        }
        if (count($matches) !== 1) {
            jsonResponse($generic);
        }
        $target = $matches[0];
        if (!$target || isPlaceholderEmail($target['email'] ?? '')) {
            jsonResponse($generic);
        }

        $targetInstId = (string)($target['institutionId'] ?? 'inst_default');
        $targetBranchId = trim((string)($target['branchId'] ?? ''));
        if ($targetBranchId === '') $targetBranchId = oxyfitResolveDefaultBranchId($db, $targetInstId);
        $reset = createPasswordResetToken($db, $target, 'self_service', 3600);
        $siteUrl = function_exists('oxyfit_site_url') ? rtrim(oxyfit_site_url(), '/') : '';
        $resetUrl = $siteUrl . '/?reset_token=' . urlencode($reset['token']);
        $safeName = htmlspecialchars((string)($target['name'] ?? $target['username']), ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');
        $contentHtml = "<p>Hello {$safeName},</p>"
            . "<p>We received a request to reset the password for your account (@" . htmlspecialchars((string)$target['username'], ENT_QUOTES, 'UTF-8') . ").</p>"
            . "<p style=\"margin:24px 0;\"><a href=\"{$safeUrl}\" style=\"display:inline-block;padding:12px 22px;background:#0ea5e9;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700;\">Reset My Password</a></p>"
            . "<p>Or copy and paste this link into your browser:<br><span style=\"word-break:break-all;\">{$safeUrl}</span></p>"
            . "<p>This link expires in 1 hour and can be used only once. If you did not request this, you can safely ignore this email.</p>";
        try {
            dispatchAutomatedEmail([
                'institutionId' => $targetInstId,
                'branchId' => $targetBranchId,
                'category' => 'password_reset',
                'targetEmail' => $target['email'],
                'targetName' => $target['name'] ?? $target['username'],
                'subject' => 'Password Reset Request - OxyFit',
                'subtitle' => 'Password Reset Request',
                'contentHtml' => $contentHtml,
                'triggeredBy' => 'self_service',
                'meta' => ['userId' => $target['id']]
            ]);
        } catch (Throwable $me) {
            error_log('[Password Reset Email] ' . $me->getMessage());
        }
        logAudit('auth', 'password_reset_requested', 'user', $target['id'], "Password reset link requested for @{$target['username']}.", [], null, $targetInstId, $targetBranchId);
        jsonResponse($generic);
    }

    // Public website Bug Tracker submission (stored privately; never exposes internal reports)
    if ($path === '/public/bug-report' && $method === 'POST') {
        if (!checkRateLimit('public_bug_report:' . getClientIp(), 6, 600)) {
            jsonError('Too many reports submitted. Please wait a few minutes and try again.', 429);
        }
        $body = getJsonBody();

        // Honeypot: silently accept obvious bot submissions without storing them.
        if (trim((string)($body['website'] ?? '')) !== '') {
            jsonResponse(['success' => true, 'reference' => '', 'message' => 'Thank you. Your report has been received.']);
        }
        if (!verifyCaptcha((string)($body['captchaToken'] ?? ''), $body['captchaAnswer'] ?? '')) {
            jsonError('Security verification failed. Please solve the arithmetic question and try again.', 400);
        }
        if (!$db) jsonError('Database unavailable.', 503);

        $cleanText = static function ($value, int $max): string {
            $value = trim((string)($value ?? ''));
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
            return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
        };
        $subject = oxyfitSafeText($body['subject'] ?? '', 200);
        $descriptionRaw = $cleanText($body['description'] ?? '', 6000);
        $reporterName = oxyfitSafeText($body['name'] ?? ($body['reporterName'] ?? ''), 150);
        $emailRaw = trim((string)($body['email'] ?? ''));
        $bugType = oxyfitSafeText($body['bugType'] ?? ($body['category'] ?? 'Other'), 60);
        if ($bugType === '') $bugType = 'Other';
        $pageUrl = $cleanText($body['pageUrl'] ?? '', 1000);
        $environment = oxyfitSafeText($body['environment'] ?? '', 200);

        if (strlen($subject) < 4) jsonError('Please enter a short subject (at least 4 characters).', 400);
        if (strlen($descriptionRaw) < 15) jsonError('Please describe the issue in at least 15 characters.', 400);

        $reporterEmail = '';
        if ($emailRaw !== '') {
            $emailCheck = validateEmailValue($emailRaw, false);
            if (!$emailCheck['valid']) jsonError($emailCheck['error'] ?: 'Please enter a valid email address.', 400);
            $reporterEmail = $emailCheck['email'];
        }
        if ($pageUrl !== '' && strlen($pageUrl) > 1000) $pageUrl = substr($pageUrl, 0, 1000);

        $id = 'pbug_' . bin2hex(random_bytes(8));
        $referenceId = 'PBG-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $now = date('c');
        try {
            $db->prepare("INSERT INTO public_bug_reports (id, referenceId, reporterName, reporterEmail, subject, description, bugType, pageUrl, environment, userAgent, ipAddress, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)")
               ->execute([
                   $id,
                   $referenceId,
                   $reporterName !== '' ? $reporterName : null,
                   $reporterEmail !== '' ? $reporterEmail : null,
                   $subject,
                   $descriptionRaw,
                   $bugType,
                   $pageUrl !== '' ? $pageUrl : null,
                   $environment !== '' ? $environment : null,
                   substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000),
                   getClientIp(),
                   $now,
                   $now
               ]);
        } catch (Throwable $e) {
            error_log('[Public Bug Report] ' . $e->getMessage());
            jsonError('We could not submit your report right now. Please try again shortly.', 500);
        }

        try {
            $notifyEmail = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : oxyfitDomainConfig()['contactEmail'];
            $instId = oxyfitDefaultInstitutionId();
            $branchId = oxyfitResolveDefaultBranchId($db, $instId);
            $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
            $contentHtml = "<p>A new public bug report was submitted through the OxyFit website.</p>"
                . "<table style=\"width:100%;border-collapse:collapse;font-size:14px;\">"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Reference</td><td style=\"padding:6px 8px;font-weight:700;\">" . $esc($referenceId) . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Area</td><td style=\"padding:6px 8px;\">" . $esc($bugType) . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Name</td><td style=\"padding:6px 8px;\">" . $esc($reporterName !== '' ? $reporterName : 'Not provided') . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Email</td><td style=\"padding:6px 8px;\">" . $esc($reporterEmail !== '' ? $reporterEmail : 'Not provided') . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Page</td><td style=\"padding:6px 8px;\">" . $esc($pageUrl !== '' ? $pageUrl : '—') . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Environment</td><td style=\"padding:6px 8px;\">" . $esc($environment !== '' ? $environment : '—') . "</td></tr>"
                . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Subject</td><td style=\"padding:6px 8px;\">" . $esc($subject) . "</td></tr>"
                . "</table><div style=\"margin-top:14px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;\">" . nl2br($esc($descriptionRaw)) . "</div>";
            dispatchAutomatedEmail([
                'institutionId' => $instId,
                'branchId' => $branchId,
                'category' => 'public_bug_report',
                'targetEmail' => $notifyEmail,
                'targetName' => 'OxyFit Team',
                'subject' => "New public bug report {$referenceId}: {$subject}",
                'subtitle' => 'Public Bug Tracker',
                'contentHtml' => $contentHtml,
                'triggeredBy' => 'public_website',
                'meta' => ['referenceId' => $referenceId, 'id' => $id]
            ]);
        } catch (Throwable $me) {
            error_log('[Public Bug Report Email] ' . $me->getMessage());
        }

        jsonResponse([
            'success' => true,
            'reference' => $referenceId,
            'message' => 'Thank you. Your report has been submitted to the OxyFit team.'
        ]);
    }

    // Public website contact / business enquiry / demo request form
    if (($path === '/public/contact' || $path === '/public/enquiry') && $method === 'POST') {
        if (!checkRateLimit('public_contact:' . getClientIp(), 8, 300)) {
            jsonError('Too many requests. Please wait a few minutes and try again.', 429);
        }
        $body = getJsonBody();

        // Honeypot: silently discard obvious bot submissions
        if (trim((string)($body['website'] ?? '')) !== '') {
            jsonResponse(['success' => true, 'reference' => '', 'message' => 'Thank you. Your enquiry has been received.']);
        }

        if (!verifyCaptcha((string)($body['captchaToken'] ?? ''), $body['captchaAnswer'] ?? '')) {
            jsonError('Security verification failed. Please solve the arithmetic question and try again.', 400);
        }

        $name = oxyfitSafeText($body['name'] ?? ($body['contactPerson'] ?? ''), 120);
        $emailCheck = validateEmailValue($body['email'] ?? '', true);
        $email = $emailCheck['valid'] ? $emailCheck['email'] : '';
        $phoneRaw = trim((string)($body['phone'] ?? ''));
        $phoneDigits = preg_replace('/\D/', '', $phoneRaw);
        $businessName = oxyfitSafeText($body['business'] ?? ($body['businessName'] ?? ''), 160);
        $businessType = oxyfitSafeText($body['businessType'] ?? ($body['businessCategory'] ?? ''), 100);
        $approximateUsersRaw = trim((string)($body['approximateUsers'] ?? ''));
        $approximateUsers = preg_replace('/\s+/', '', $approximateUsersRaw) ?? '';
        $preferredDate = oxyfitSafeText($body['preferredDate'] ?? '', 20);
        $preferredTime = oxyfitSafeText($body['preferredTime'] ?? '', 80);
        $preferredDetails = oxyfitSafeText($body['preferredDetails'] ?? ($body['preferredDemoDetails'] ?? ''), 500);
        $subject = oxyfitSafeText($body['subject'] ?? '', 160);
        $message = trim((string)($body['message'] ?? ''));
        if (function_exists('mb_substr')) { $message = mb_substr($message, 0, 4000); } else { $message = substr($message, 0, 4000); }
        $message = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message) ?? '');
        $typeKey = strtolower(preg_replace('/[^a-z_]/', '', strtolower((string)($body['type'] ?? 'general'))));
        $typeMap = [
            'general' => 'General Query',
            'subscription' => 'Sales & Subscription',
            'sales' => 'Sales & Subscription',
            'demo' => 'Demo Request',
            'support' => 'Technical Support',
            'technical' => 'Technical Support',
        ];
        if (!isset($typeMap[$typeKey])) $typeKey = 'general';
        $typeLabel = $typeMap[$typeKey];
        $isDemo = $typeKey === 'demo';
        $plan = oxyfitSafeText($body['plan'] ?? '', 40);
        $cycle = oxyfitSafeText($body['billingCycle'] ?? ($body['cycle'] ?? ''), 40);

        if (strlen($name) < 2) jsonError('Please enter the contact person name.');
        if (!$email) jsonError($emailCheck['error'] ?: 'Please enter a valid email address.');
        if ($phoneRaw !== '' && (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15)) {
            jsonError('Please enter a valid phone number (10 to 15 digits) or leave it blank.');
        }
        if ($isDemo) {
            if (strlen($businessName) < 2) jsonError('Please enter your business name.');
            if ($phoneDigits === '') jsonError('Please enter a phone number for the demo booking.');
            if (strlen($businessType) < 2) jsonError('Please select your business category.');
            if ($approximateUsers === '') jsonError('Please select approximate users.');
            if (!preg_match('/^[0-9]{1,4}(?:[-–—][0-9]{1,4})?\+?$/u', $approximateUsers)) {
                jsonError('Please select a valid approximate users range.');
            }
            if ($preferredDate === '') jsonError('Please choose a preferred demo date.');
            $pd = DateTime::createFromFormat('Y-m-d', $preferredDate);
            if (!$pd || $pd->format('Y-m-d') !== $preferredDate) {
                jsonError('Please choose a valid preferred demo date.');
            }
            if ($pd->format('Y-m-d') < date('Y-m-d')) {
                jsonError('Preferred demo date cannot be in the past.');
            }
            if ($preferredTime === '') jsonError('Please choose a preferred demo time.');
        }
        if (strlen($subject) < 3) {
            $subject = $isDemo && $businessName !== '' ? $typeLabel . ' — ' . $businessName : $typeLabel . ' from ' . $name;
        }
        if (strlen($message) < 10) jsonError('Please provide a few more details in your message (at least 10 characters).');
        if (!$db) jsonError('Database unavailable.', 503);

        // Product-website leads belong to the platform operator's own organisation.
        $instId = oxyfitDefaultInstitutionId();
        $branchId = oxyfitResolveDefaultBranchId($db, $instId);
        $safePhone = $phoneDigits !== '' ? ('+' . $phoneDigits) : '';
        $descriptionLines = [
            'Website Enquiry Type: ' . $typeLabel,
            'Contact Person: ' . $name,
            'Email: ' . $email,
            'Phone: ' . ($safePhone !== '' ? $safePhone : 'Not provided'),
        ];
        if ($businessName !== '') $descriptionLines[] = 'Business Name: ' . $businessName;
        if ($businessType !== '') $descriptionLines[] = 'Business Category: ' . $businessType;
        if ($approximateUsers !== '') $descriptionLines[] = 'Approximate Users: ' . $approximateUsers;
        if ($preferredDate !== '') $descriptionLines[] = 'Preferred Demo Date: ' . $preferredDate;
        if ($preferredTime !== '') $descriptionLines[] = 'Preferred Demo Time: ' . $preferredTime;
        if ($preferredDetails !== '') $descriptionLines[] = 'Preferred Demo Details: ' . $preferredDetails;
        if ($plan !== '')  $descriptionLines[] = 'Plan: ' . $plan;
        if ($cycle !== '') $descriptionLines[] = 'Billing Cycle: ' . $cycle;
        $descriptionLines[] = '';
        $descriptionLines[] = 'Message:';
        $descriptionLines[] = $message;
        $description = implode("\n", $descriptionLines);

        $interestParts = [$typeLabel];
        if ($businessType !== '') $interestParts[] = $businessType;
        if ($businessName !== '') $interestParts[] = $businessName;
        if ($approximateUsers !== '') $interestParts[] = $approximateUsers . ' users';
        if ($plan !== '') $interestParts[] = $plan;
        $interest = implode(' / ', $interestParts);
        if ($subject !== '') $interest .= ' — ' . $subject;

        $customMeta = array_filter([
            'contactPerson' => $name,
            'businessName' => $businessName,
            'businessCategory' => $businessType,
            'approximateUsers' => $approximateUsers,
            'preferredDate' => $preferredDate,
            'preferredTime' => $preferredTime,
            'preferredDetails' => $preferredDetails,
            'plan' => $plan,
            'billingCycle' => $cycle,
            'subject' => $subject,
        ], static fn($v) => $v !== '' && $v !== null);

        try {
            $crmLeadTypes = ['subscription', 'sales', 'demo', 'general'];
            $useCrm = in_array($typeKey, $crmLeadTypes, true) && $typeKey !== 'support' && $typeKey !== 'technical';
            // Sales / demo / general website leads → CRM pipeline; technical support → tickets.
            if ($useCrm) {
                require_once __DIR__ . '/../../includes/services/crm.php';
                $enq = createEnquiry($db, [
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'name' => $name,
                    'email' => $email,
                    'phone' => $safePhone,
                    'source' => 'website',
                    'interest' => $interest,
                    'status' => 'new',
                    'notes' => $description,
                    'confirmDuplicate' => true,
                    'custom' => $customMeta
                ], ['id' => '', 'name' => $name, 'username' => 'website', 'role' => 'website']);
                $ticketId = $enq['enquiryId'] ?? ($enq['id'] ?? '');
                logAudit('enquiries', 'public_enquiry_submitted', 'enquiry', $enq['id'] ?? $ticketId, "Website CRM enquiry {$ticketId}: {$subject}", ['type' => $typeLabel, 'businessCategory' => $businessType, 'approximateUsers' => $approximateUsers], null, $instId, $branchId);
            } else {
                $ticketId = generateSupportTicketId($db, $branchId, $instId);
                $id = generateUuid('tkt');
                $now = date('c');
                $db->prepare("INSERT INTO support_tickets (id, ticketId, institutionId, branchId, userId, studentId, requesterName, requesterRole, category, subject, description, priority, status, assignedRole, escalationLevel, screenshot, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', 'branch_manager', 0, ?, ?, ?)")
                   ->execute([
                       $id,
                       $ticketId,
                       $instId,
                       $branchId,
                       null,
                       null,
                       $name,
                       'website',
                       $typeLabel,
                       $subject,
                       $description,
                       'normal',
                       '',
                       $now,
                       $now
                   ]);

                $webActor = ['id' => '', 'name' => $name, 'username' => 'website', 'role' => 'website'];
                supportTicketLogEvent($db, ['ticketId' => $ticketId, 'institutionId' => $instId, 'branchId' => $branchId], 'created', 0, 0, $webActor, "Website enquiry submitted by {$name} ({$typeLabel}); routed to Branch Manager.");
                logAudit('support', 'public_contact_submitted', 'support_ticket', $ticketId, "Website enquiry {$ticketId}: {$subject}", ['type' => $typeLabel], null, $instId, $branchId);
            }

            // Notify the configured product contact inbox (best-effort, never blocks the response)
            try {
                $domain = oxyfitDomainConfig();
                $notifyEmail = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : $domain['contactEmail'];
                $esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
                $contentHtml = "<p>A new enquiry was submitted through the OxyFit website.</p>"
                    . "<table style=\"width:100%;border-collapse:collapse;font-size:14px;\">"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Reference</td><td style=\"padding:6px 8px;font-weight:700;\">" . $esc($ticketId) . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Type</td><td style=\"padding:6px 8px;\">" . $esc($typeLabel) . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Contact Person</td><td style=\"padding:6px 8px;\">" . $esc($name) . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Business Name</td><td style=\"padding:6px 8px;\">" . $esc($businessName !== '' ? $businessName : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Business Category</td><td style=\"padding:6px 8px;\">" . $esc($businessType !== '' ? $businessType : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Approximate Users</td><td style=\"padding:6px 8px;\">" . $esc($approximateUsers !== '' ? $approximateUsers : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Preferred Demo</td><td style=\"padding:6px 8px;\">" . $esc(trim($preferredDate . ' ' . $preferredTime) !== '' ? trim($preferredDate . ' ' . $preferredTime) : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Demo Details</td><td style=\"padding:6px 8px;\">" . $esc($preferredDetails !== '' ? $preferredDetails : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Email</td><td style=\"padding:6px 8px;\">" . $esc($email) . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Phone</td><td style=\"padding:6px 8px;\">" . $esc($safePhone !== '' ? $safePhone : 'Not provided') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Plan</td><td style=\"padding:6px 8px;\">" . $esc($plan !== '' ? $plan : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Billing Cycle</td><td style=\"padding:6px 8px;\">" . $esc($cycle !== '' ? $cycle : '—') . "</td></tr>"
                    . "<tr><td style=\"padding:6px 8px;color:#64748b;\">Subject</td><td style=\"padding:6px 8px;\">" . $esc($subject) . "</td></tr>"
                    . "</table><div style=\"margin-top:14px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;\">" . nl2br($esc($message)) . "</div>";
                dispatchAutomatedEmail([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'category' => 'website_enquiry',
                    'targetEmail' => $notifyEmail,
                    'targetName' => 'OxyFit Team',
                    'subject' => "New website enquiry {$ticketId}: {$subject}",
                    'subtitle' => $isDemo ? 'Demo Request' : 'Website Enquiry',
                    'contentHtml' => $contentHtml,
                    'triggeredBy' => 'public_website',
                    'meta' => ['ticketId' => $ticketId, 'type' => $typeLabel]
                ]);
            } catch (Throwable $me) {
                error_log('[Public Contact Email] ' . $me->getMessage());
            }

            jsonResponse([
                'success' => true,
                'reference' => $ticketId,
                'message' => "Thank you, {$name}. Your enquiry has been received and our team will respond to {$email}. Your reference is {$ticketId}."
            ]);
        } catch (Throwable $e) {
            error_log('[Public Contact] ' . $e->getMessage());
            $domain = oxyfitDomainConfig();
            $supportEmailFallback = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : $domain['contactEmail'];
            jsonError('We could not submit your enquiry right now. Please try again shortly or email ' . $supportEmailFallback . '.', 500);
        }
    }

    // ======================================================================
    // PAYMENT GATEWAY WEBHOOKS (server-to-server, signature verified)
    // ======================================================================
    if (preg_match('#^/public/payment-webhook/([a-z]+)$#', $path, $m) && $method === 'POST') {
        $provider = $m[1];
        if (!in_array($provider, ['razorpay', 'stripe', 'cashfree', 'billdesk'], true)) {
            jsonError('Unknown payment provider webhook.', 404);
        }
        $rawBody = (string)file_get_contents('php://input');
        $settings = getPaymentGatewaySettings($db);
        $action = 'none';
        $providerOrderId = '';
        $localOrderId = '';
        $verified = [];
        $event = '';
        $reason = '';

        try {
            if ($provider === 'razorpay') {
                $sig = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
                if (!razorpayVerifyWebhookSignature($rawBody, $sig, (string)$settings['webhookSecret'])) {
                    jsonError('Invalid Razorpay webhook signature.', 400);
                }
                $dec = json_decode($rawBody, true);
                if (!is_array($dec)) jsonError('Invalid webhook payload.', 400);
                $event = (string)($dec['event'] ?? '');
                $payEntity = $dec['payload']['payment']['entity'] ?? null;
                $orderEntity = $dec['payload']['order']['entity'] ?? null;
                if (is_array($payEntity)) {
                    $providerOrderId = (string)($payEntity['order_id'] ?? '');
                }
                if ($providerOrderId === '' && is_array($orderEntity)) {
                    $providerOrderId = (string)($orderEntity['id'] ?? '');
                    $localOrderId = (string)($orderEntity['receipt'] ?? '');
                }
                $txnId = is_array($payEntity) ? (string)($payEntity['id'] ?? '') : '';
                if (in_array($event, ['payment.captured', 'order.paid'], true)) {
                    $action = 'complete';
                    $amountMinor = is_array($payEntity) ? (int)($payEntity['amount'] ?? 0) : 0;
                    if ($amountMinor <= 0 && is_array($orderEntity)) {
                        $amountMinor = (int)($orderEntity['amount_paid'] ?? ($orderEntity['amount'] ?? 0));
                    }
                    $verifiedAmountCurrency = is_array($payEntity)
                        ? (string)($payEntity['currency'] ?? '')
                        : (is_array($orderEntity) ? (string)($orderEntity['currency'] ?? '') : '');
                    $verified = [
                        'transactionId' => $txnId !== '' ? $txnId : $providerOrderId,
                        'amountMinor' => $amountMinor,
                        'currency' => $verifiedAmountCurrency,
                        'raw' => $dec
                    ];
                } elseif (in_array($event, ['payment.failed', 'order.payment.failed'], true)) {
                    $action = 'fail';
                    $reason = (string)($payEntity['error_description'] ?? $payEntity['error_code'] ?? 'Razorpay reported a failed payment.');
                }
            } elseif ($provider === 'stripe') {
                $sigHeader = (string)($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
                stripeVerifyWebhookSignature($rawBody, $sigHeader, (string)$settings['webhookSecret']);
                $dec = json_decode($rawBody, true);
                if (!is_array($dec)) jsonError('Invalid webhook payload.', 400);
                $event = (string)($dec['type'] ?? '');
                $obj = $dec['data']['object'] ?? [];
                if (!is_array($obj)) $obj = [];
                $providerOrderId = (string)($obj['id'] ?? '');
                $localOrderId = (string)($obj['metadata']['order_id'] ?? ($obj['client_reference_id'] ?? ''));
                $payStatus = strtolower((string)($obj['payment_status'] ?? ''));
                if (in_array($event, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) && $payStatus === 'paid') {
                    $action = 'complete';
                    $verified = [
                        'transactionId' => (string)($obj['payment_intent'] ?? $providerOrderId),
                        'amountMinor' => (int)($obj['amount_total'] ?? 0),
                        'currency' => (string)($obj['currency'] ?? 'inr'),
                        'raw' => $dec
                    ];
                } elseif (in_array($event, ['checkout.session.expired', 'checkout.session.async_payment_failed'], true)) {
                    $action = 'fail';
                    $reason = 'Stripe reported an expired or failed checkout session.';
                }
            } elseif ($provider === 'cashfree') {
                $sig = (string)($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '');
                $ts = (string)($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '');
                if (!cashfreeVerifyWebhookSignature($rawBody, $sig, $ts, (string)$settings['webhookSecret'])) {
                    jsonError('Invalid Cashfree webhook signature.', 400);
                }
                $dec = json_decode($rawBody, true);
                if (!is_array($dec)) jsonError('Invalid webhook payload.', 400);
                $event = (string)($dec['type'] ?? '');
                $data = $dec['data'] ?? [];
                $orderObj = is_array($data['order'] ?? null) ? $data['order'] : [];
                $payObj = is_array($data['payment'] ?? null) ? $data['payment'] : [];
                $providerOrderId = (string)($orderObj['order_id'] ?? ($dec['data']['order_id'] ?? ''));
                $localOrderId = (string)($orderObj['order_tags']['orderId'] ?? '');
                if (in_array($event, ['PAYMENT_SUCCESS_WEBHOOK'], true)) {
                    $action = 'complete';
                    $verified = [
                        'transactionId' => (string)($payObj['cf_payment_id'] ?? ($payObj['payment_id'] ?? $providerOrderId)),
                        'amount' => (float)($payObj['payment_amount'] ?? ($orderObj['order_amount'] ?? 0)),
                        'currency' => (string)($orderObj['order_currency'] ?? 'INR'),
                        'raw' => $dec
                    ];
                } elseif (in_array($event, ['PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'], true)) {
                    $action = 'fail';
                    $reason = (string)($payObj['payment_message'] ?? 'Cashfree reported a failed payment.');
                }
            } elseif ($provider === 'billdesk') {
                $token = trim($rawBody);
                $decJson = json_decode($rawBody, true);
                if (is_array($decJson)) {
                    $token = trim((string)($decJson['transaction_response'] ?? ($decJson['txn_response'] ?? ($decJson['response'] ?? ($decJson['payload'] ?? $rawBody)))));
                } elseif (strpos($rawBody, '=') !== false && strpos($rawBody, '.') === false) {
                    $parsed = [];
                    parse_str($rawBody, $parsed);
                    $token = trim((string)($parsed['transaction_response'] ?? ($parsed['txn_response'] ?? ($parsed['response'] ?? $rawBody))));
                }
                if (stripos($token, 'JWS|') === 0) {
                    $token = substr($token, 4);
                }
                $payload = billdeskVerifyJws($token, (string)$settings['hmacKey']);
                $event = (string)($payload['auth_status'] ?? ($payload['transaction_status'] ?? ''));
                $providerOrderId = (string)($payload['orderid'] ?? ($payload['order_id'] ?? ''));
                $localOrderId = (string)($payload['additional_info3'] ?? '');
                $txnId = (string)($payload['transactionid'] ?? ($payload['transaction_id'] ?? ''));
                if ($event === '0300') {
                    $action = 'complete';
                    $verified = ['transactionId' => $txnId !== '' ? $txnId : $providerOrderId, 'raw' => $payload];
                } elseif ($event === '0002') {
                    $action = 'pending';
                } else {
                    $action = 'fail';
                    $reason = (string)($payload['transaction_error_desc'] ?? 'BillDesk reported an unsuccessful transaction.');
                }
            }
        } catch (Throwable $e) {
            error_log('[PaymentWebhook] verification failed: ' . $e->getMessage());
            jsonError('Invalid webhook payload or signature.', 400);
        }

        $order = oxyfitPublicFindGatewayOrder($db, $provider, $providerOrderId, $localOrderId);
        if (!$order) {
            // Acknowledge unknown orders with 200 so gateways do not retry indefinitely.
            jsonResponse(['success' => true, 'ignored' => true, 'message' => 'No matching payment order found.']);
        }

        if ($action === 'complete') {
            try {
                $res = oxyfitPublicRecordGatewayTxn($db, $order, $verified, 'webhook', $event);
            } catch (Throwable $e) {
                error_log('[PaymentWebhook] completion failed: ' . $e->getMessage());
                jsonError('Unable to record verified payment.', 500);
            }
            jsonResponse([
                'success' => true,
                'orderId' => $order['id'],
                'status' => 'paid',
                'alreadyRecorded' => !empty($res['alreadyRecorded'])
            ]);
        }
        if ($action === 'fail') {
            oxyfitFailPaymentOrder($db, $order, $reason !== '' ? $reason : 'Gateway reported payment failure.');
            jsonResponse(['success' => true, 'orderId' => $order['id'], 'status' => 'failed']);
        }
        jsonResponse(['success' => true, 'orderId' => $order['id'], 'status' => $order['status'], 'ignored' => $action === 'none']);
    }

    // ======================================================================
    // PAYMENT GATEWAY RETURN CALLBACKS (browser redirect / BillDesk POST)
    // ======================================================================
    if (preg_match('#^/public/payment-return/([a-z]+)$#', $path, $m) && ($method === 'GET' || $method === 'POST')) {
        $provider = $m[1];
        if (!in_array($provider, ['razorpay', 'stripe', 'cashfree', 'billdesk'], true)) {
            jsonError('Unknown payment provider return endpoint.', 404);
        }
        $settings = getPaymentGatewaySettings($db);

        if ($provider === 'razorpay') {
            $paymentId = (string)($_GET['razorpay_payment_id'] ?? '');
            $rzpOrderId = (string)($_GET['razorpay_order_id'] ?? '');
            $rzpSig = (string)($_GET['razorpay_signature'] ?? '');
            if ($paymentId === '' || $rzpOrderId === '') {
                oxyfitPublicReturnRespond(false, 'Missing Razorpay payment reference parameters.', '', 400, 'failed');
            }
            $order = oxyfitPublicFindGatewayOrder($db, 'razorpay', $rzpOrderId);
            if (!$order) {
                oxyfitPublicReturnRespond(false, 'Payment order not found.', '', 404, 'failed');
            }
            if (($order['status'] ?? '') === 'paid') {
                oxyfitPublicReturnRespond(true, 'Payment already verified and recorded.', (string)$order['id']);
            }
            $secret = (string)$settings['keySecret'];
            if ($secret === '' || $rzpSig === '') {
                oxyfitPublicReturnRespond(false, 'Unable to verify Razorpay payment signature.', (string)$order['id'], 400, 'failed');
            }
            $calc = hash_hmac('sha256', $rzpOrderId . '|' . $paymentId, $secret);
            if (!hash_equals($calc, $rzpSig)) {
                oxyfitPublicReturnRespond(false, 'Invalid Razorpay payment signature.', (string)$order['id'], 400, 'failed');
            }
            $verified = ['status' => 'succeeded', 'transactionId' => $paymentId, 'raw' => $_GET];
            try {
                $api = razorpayVerifyPayment($paymentId, $settings);
                if (($api['status'] ?? '') === 'failed') {
                    oxyfitFailPaymentOrder($db, $order, 'Razorpay reported payment failure.');
                    oxyfitPublicReturnRespond(false, 'Payment was not completed.', (string)$order['id'], 200, 'failed');
                }
                if (($api['status'] ?? '') !== 'succeeded') {
                    oxyfitPublicReturnRespond(false, 'Payment is being confirmed by Razorpay. This page will refresh shortly.', (string)$order['id'], 200, 'pending');
                }
                if (trim((string)($api['orderId'] ?? '')) === '' || (string)$api['orderId'] !== $rzpOrderId) {
                    jsonError('Razorpay payment does not belong to this order.', 400);
                }
                if (!empty($api['transactionId'])) {
                    $verified['transactionId'] = $api['transactionId'];
                }
                if (isset($api['amountMinor']) && (int)$api['amountMinor'] > 0) {
                    $verified['amountMinor'] = (int)$api['amountMinor'];
                }
                if (!empty($api['currency'])) {
                    $verified['currency'] = (string)$api['currency'];
                }
            } catch (Throwable $e) {
                // Without an authoritative API amount/binding check, never mark the order paid from the redirect alone.
                error_log('[PaymentReturn][razorpay] API verify failed: ' . $e->getMessage());
                oxyfitPublicReturnRespond(false, 'Payment is being confirmed by Razorpay. This page will refresh shortly.', (string)$order['id'], 200, 'pending');
            }
            try {
                oxyfitPublicRecordGatewayTxn($db, $order, $verified, 'return', 'razorpay_return');
            } catch (Throwable $e) {
                error_log('[PaymentReturn] receipt recording failed: ' . $e->getMessage());
                oxyfitPublicReturnRespond(false, 'Payment received but receipt recording is still pending. Please contact support if this persists.', (string)$order['id'], 500, 'pending');
            }
            oxyfitPublicReturnRespond(true, 'Your Razorpay payment has been verified and recorded.', (string)$order['id']);
        }

        if ($provider === 'stripe') {
            $sessionId = (string)($_GET['session_id'] ?? '');
            if ($sessionId === '') {
                oxyfitPublicReturnRespond(false, 'Missing Stripe checkout session reference.', '', 400, 'failed');
            }
            $order = oxyfitPublicFindGatewayOrder($db, 'stripe', $sessionId);
            if (!$order) {
                oxyfitPublicReturnRespond(false, 'Payment order not found.', '', 404, 'failed');
            }
            if (($order['status'] ?? '') === 'paid') {
                oxyfitPublicReturnRespond(true, 'Payment already verified and recorded.', (string)$order['id']);
            }
            try {
                $verified = stripeRetrieveSession($sessionId, $settings);
            } catch (Throwable $e) {
                oxyfitPublicReturnRespond(false, 'Unable to confirm the Stripe payment right now. It will be updated automatically once Stripe confirms.', (string)$order['id'], 200, 'pending');
            }
            if (($verified['status'] ?? '') === 'succeeded') {
                try {
                    oxyfitPublicRecordGatewayTxn($db, $order, $verified, 'return', 'stripe_return');
                } catch (Throwable $e) {
                    error_log('[PaymentReturn] receipt recording failed: ' . $e->getMessage());
                    oxyfitPublicReturnRespond(false, 'Payment received but receipt recording is still pending. Please contact support if this persists.', (string)$order['id'], 500, 'pending');
                }
                oxyfitPublicReturnRespond(true, 'Your Stripe payment has been verified and recorded.', (string)$order['id']);
            }
            if (($verified['status'] ?? '') === 'failed') {
                oxyfitFailPaymentOrder($db, $order, 'Stripe checkout was not paid.');
                oxyfitPublicReturnRespond(false, 'Payment was not completed.', (string)$order['id'], 200, 'failed');
            }
            oxyfitPublicReturnRespond(false, 'Payment is pending confirmation from Stripe.', (string)$order['id'], 200, 'pending');
        }

        if ($provider === 'cashfree') {
            $cfOrderId = (string)($_GET['order_id'] ?? ($_GET['orderId'] ?? ''));
            if ($cfOrderId === '') {
                oxyfitPublicReturnRespond(false, 'Missing Cashfree order reference.', '', 400, 'failed');
            }
            $order = oxyfitPublicFindGatewayOrder($db, 'cashfree', $cfOrderId);
            if (!$order) {
                oxyfitPublicReturnRespond(false, 'Payment order not found.', '', 404, 'failed');
            }
            if (($order['status'] ?? '') === 'paid') {
                oxyfitPublicReturnRespond(true, 'Payment already verified and recorded.', (string)$order['id']);
            }
            try {
                $verified = cashfreeGetOrder($cfOrderId, $settings);
            } catch (Throwable $e) {
                oxyfitPublicReturnRespond(false, 'Unable to confirm the Cashfree payment right now. It will be updated automatically once Cashfree confirms.', (string)$order['id'], 200, 'pending');
            }
            if (($verified['status'] ?? '') === 'succeeded') {
                try {
                    oxyfitPublicRecordGatewayTxn($db, $order, $verified, 'return', 'cashfree_return');
                } catch (Throwable $e) {
                    error_log('[PaymentReturn] receipt recording failed: ' . $e->getMessage());
                    oxyfitPublicReturnRespond(false, 'Payment received but receipt recording is still pending. Please contact support if this persists.', (string)$order['id'], 500, 'pending');
                }
                oxyfitPublicReturnRespond(true, 'Your Cashfree payment has been verified and recorded.', (string)$order['id']);
            }
            if (($verified['status'] ?? '') === 'failed') {
                oxyfitFailPaymentOrder($db, $order, 'Cashfree order was not paid.');
                oxyfitPublicReturnRespond(false, 'Payment was not completed.', (string)$order['id'], 200, 'failed');
            }
            oxyfitPublicReturnRespond(false, 'Payment is pending confirmation from Cashfree.', (string)$order['id'], 200, 'pending');
        }

        if ($provider === 'billdesk') {
            $token = (string)($_GET['transaction_response'] ?? ($_POST['transaction_response'] ?? ($_POST['txn_response'] ?? '')));
            if ($token === '') {
                $raw = (string)file_get_contents('php://input');
                $rawTrim = trim($raw);
                $decJson = json_decode($rawTrim, true);
                if (is_array($decJson)) {
                    $token = (string)($decJson['transaction_response'] ?? ($decJson['txn_response'] ?? ($decJson['response'] ?? '')));
                } elseif (strpos($rawTrim, '=') !== false && strpos($rawTrim, '.') === false) {
                    $parsed = [];
                    parse_str($rawTrim, $parsed);
                    $token = (string)($parsed['transaction_response'] ?? ($parsed['txn_response'] ?? ''));
                } elseif ($rawTrim !== '') {
                    $token = $rawTrim;
                }
            }
            $token = trim($token);
            if (stripos($token, 'JWS|') === 0) {
                $token = substr($token, 4);
            }
            if ($token === '') {
                oxyfitPublicReturnRespond(false, 'Missing BillDesk transaction response.', '', 400, 'failed');
            }
            try {
                $payload = billdeskVerifyJws($token, (string)$settings['hmacKey']);
            } catch (Throwable $e) {
                oxyfitPublicReturnRespond(false, 'BillDesk response verification failed.', '', 400, 'failed');
            }
            $bdOrderId = (string)($payload['orderid'] ?? ($payload['order_id'] ?? ''));
            $localOrderId = (string)($payload['additional_info3'] ?? '');
            $order = oxyfitPublicFindGatewayOrder($db, 'billdesk', $bdOrderId, $localOrderId);
            if (!$order) {
                oxyfitPublicReturnRespond(false, 'Payment order not found.', '', 404, 'failed');
            }
            if (($order['status'] ?? '') === 'paid') {
                oxyfitPublicReturnRespond(true, 'Payment already verified and recorded.', (string)$order['id']);
            }
            // Re-verify authoritatively against BillDesk's transaction status API when possible.
            $authStatus = (string)($payload['auth_status'] ?? ($payload['transaction_status'] ?? ''));
            $txnId = (string)($payload['transactionid'] ?? ($payload['transaction_id'] ?? ''));
            $verified = null;
            try {
                $api = billdeskVerifyTransactionStatus($bdOrderId !== '' ? $bdOrderId : (string)$order['providerOrderId'], $settings);
                if (($api['status'] ?? '') === 'succeeded') {
                    $verified = ['status' => 'succeeded', 'transactionId' => ($api['transactionId'] ?? '') !== '' ? $api['transactionId'] : $txnId, 'raw' => $api['raw'] ?? $payload];
                } elseif (($api['status'] ?? '') === 'failed' && in_array($authStatus, ['0300', '0002'], true)) {
                    // Do not fail a callback-verified success on a transient status API mismatch; fall through to JWS status.
                    $verified = null;
                } elseif (($api['status'] ?? '') === 'failed') {
                    oxyfitFailPaymentOrder($db, $order, 'BillDesk transaction was not successful.');
                    oxyfitPublicReturnRespond(false, 'Payment was not completed.', (string)$order['id'], 200, 'failed');
                }
            } catch (Throwable $e) {
                error_log('[PaymentReturn][billdesk] status API fallback: ' . $e->getMessage());
            }
            if ($verified === null) {
                if ($authStatus === '0300') {
                    $verified = ['status' => 'succeeded', 'transactionId' => $txnId !== '' ? $txnId : $bdOrderId, 'raw' => $payload];
                } elseif ($authStatus === '0002') {
                    oxyfitPublicReturnRespond(false, 'Payment is pending confirmation from BillDesk.', (string)$order['id'], 200, 'pending');
                } else {
                    oxyfitFailPaymentOrder($db, $order, 'BillDesk reported an unsuccessful transaction (' . $authStatus . ').');
                    oxyfitPublicReturnRespond(false, 'Payment was not completed.', (string)$order['id'], 200, 'failed');
                }
            }
            try {
                oxyfitPublicRecordGatewayTxn($db, $order, $verified, 'return', 'billdesk_return');
            } catch (Throwable $e) {
                error_log('[PaymentReturn] receipt recording failed: ' . $e->getMessage());
                oxyfitPublicReturnRespond(false, 'Payment received but receipt recording is still pending. Please contact support if this persists.', (string)$order['id'], 500, 'pending');
            }
            oxyfitPublicReturnRespond(true, 'Your BillDesk payment has been verified and recorded.', (string)$order['id']);
        }
    }

    return false;
}

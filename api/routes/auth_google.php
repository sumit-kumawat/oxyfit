<?php
// OxyFit - Google Sign-In (server-side OAuth 2.0 code + PKCE flow)
// GET  /auth/google/start     -> JSON {success, authUrl} (CSRF-exempt as GET)
// GET  /auth/google/callback  -> state check + token exchange + id_token verify -> redirect /?google_code=...
// POST /auth/google/exchange  -> one-time code -> {success, token, user}

/**
 * Build the Google authorization URL. PKCE S256: the verifier lives in the
 * HttpOnly state cookie; the callback recomputes the challenge from it.
 */
function googleBuildAuthUrl(array $brand, array $pkce): string {
    $params = [
        'client_id' => $brand['googleClientId'],
        'redirect_uri' => $brand['googleRedirectUri'],
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $pkce['state'],
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

/**
 * Issue a short-lived HttpOnly cookie carrying state + PKCE verifier.
 */
function googleSetStateCookie(array $pkce, int $ttl = 300): void {
    setcookie('google_oauth_state', json_encode($pkce), [
        'expires' => time() + $ttl,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => function_exists('oxyfit_is_https') && oxyfit_is_https(),
    ]);
}

function googleClearStateCookie(): void {
    setcookie('google_oauth_state', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => function_exists('oxyfit_is_https') && oxyfit_is_https(),
    ]);
}

function googleReadStateCookie(): array {
    $raw = (string)($_COOKIE['google_oauth_state'] ?? '');
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['state']) || empty($data['verifier'])) {
        return [];
    }
    $data['state'] = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$data['state']), 0, 128);
    $data['verifier'] = substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$data['verifier']), 0, 128);
    if ($data['state'] === '' || $data['verifier'] === '') return [];
    return $data;
}

/**
 * Minimal RS256 JWT signature verification against Google's JWKS.
 * The JWKS cache is kept in the rate_limits table (6-hour TTL window) to
 * avoid an extra table. Returns the verified claims or null.
 */
function googleVerifyIdToken(string $jwt): ?array {
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) return null;

    $decode = static function (string $seg): ?array {
        $json = base64_decode(strtr($seg, '-_', '+/'), true);
        if ($json === false) return null;
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    };

    $header = $decode($parts[0]);
    $payload = $decode($parts[1]);
    if (!$header || !$payload || ($header['alg'] ?? '') !== 'RS256') return null;
    $kid = (string)($header['kid'] ?? '');
    if ($kid === '') return null;

    // Cache: config row 'google_jwks_cache' stores JSON {jwks, fetchedAt} (6-hour TTL)
    $jwks = null;
    $db = getDB();
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT value FROM config WHERE `key` = ? LIMIT 1");
            $stmt->execute(['google_jwks_cache']);
            $cached = json_decode((string)$stmt->fetchColumn(), true);
            if (is_array($cached) && ((time() - (int)($cached['fetchedAt'] ?? 0)) < 6 * 3600) && !empty($cached['jwks'])) {
                $jwks = $cached['jwks'];
            }
        } catch (Throwable $e) {}
    }
    if ($jwks === null) {
        $resp = oxyfitHttpGetJson('https://www.googleapis.com/oauth2/v3/certs');
        if (!is_array($resp) || empty($resp['keys'])) return null;
        $jwks = $resp['keys'];
        if ($db) {
            try {
                $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "REPLACE INTO config (`key`, value) VALUES (?, ?)"
                    : "INSERT OR REPLACE INTO config (`key`, value) VALUES (?, ?)";
                $db->prepare($sql)->execute(['google_jwks_cache', json_encode(['jwks' => $jwks, 'fetchedAt' => time()])]);
            } catch (Throwable $e) {}
        }
    }

    // Reconstruct SPKI RSA public key from JWKS n/e fields
    $key = null;
    foreach (is_array($jwks) ? $jwks : [] as $k) {
        if ((string)($k['kid'] ?? '') !== $kid || (string)($k['kty'] ?? '') !== 'RSA') continue;
        $modB64 = strtr((string)$k['n'], '-_', '+/');
        $expB64 = strtr((string)($k['e'] ?? 'AQAB'), '-_', '+/');
        $modB64 .= str_repeat('=', (4 - strlen($modB64) % 4) % 4);
        $expB64 .= str_repeat('=', (4 - strlen($expB64) % 4) % 4);
        $modBin = base64_decode($modB64, true);
        $expBin = base64_decode($expB64, true);
        if ($modBin === false || $expBin === false || strlen($modBin) < 8) continue;
        $mod = "\x02" . chr(strlen($modBin) | 0x80) . $modBin;
        $exp = "\x02" . chr(strlen($expBin)) . $expBin;
        $seq = "\x30" . chr(strlen($mod) + strlen($exp)) . $mod . $exp;
        $rsa = "\x30" . chr(strlen($seq)) . $seq . "\x03\x01\x00";
        $der = "\x30" . chr(strlen($rsa) + 13) . "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x07\x01\x01" . "\x05\x00" . $rsa;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $details = openssl_pkey_get_details(openssl_pkey_new($pem));
        if ($details !== false) { $key = $details; break; }
    }
    if (!$key) return null;

    $ok = openssl_verify(
        $parts[0] . '.' . $parts[1],
        base64_decode(strtr($parts[2], '-_', '+/'), true) ?: '',
        $key['key'] ?? null,
        OPENSSL_ALGO_SHA256
    );
    if ($ok !== 1) return null;

    $now = time();
    $exp = (int)($payload['exp'] ?? 0);
    if ($exp <= 0 || $exp < $now) return null;
    if ((string)($payload['iss'] ?? '') !== 'https://accounts.google.com') return null;
    $clientId = '';
    try {
        $clientId = (string)getSiteBrandingConfig($db ?: null)['googleClientId'] ?? '';
    } catch (Throwable $e) {}
    if ($clientId !== '' && (string)($payload['aud'] ?? '') !== $clientId) return null;
    return $payload;
}

/**
 * GET JSON from a fixed https endpoint via curl, with a short timeout.
 */
function oxyfitHttpGetJson(string $url, int $timeout = 10): mixed {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false || $resp === '' || $err !== '') {
        if ($err !== '') error_log('[Google OAuth] GET ' . $url . ' failed: ' . $err);
        return null;
    }
    return json_decode($resp, true);
}

/**
 * POST form fields to a fixed https endpoint via curl.
 */
function oxyfitHttpPostForm(string $url, array $fields, int $timeout = 10): mixed {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $resp = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false || $resp === '') {
        if ($err !== '') error_log('[Google OAuth] POST ' . $url . ' failed: ' . $err);
        return null;
    }
    return json_decode($resp, true);
}

function handleGoogleAuthRoutes(string $path, string $method): void {
    if ($path === '/auth/google/start' && $method === 'GET') {
        $db = getDB();
        $brand = getSiteBrandingConfig($db, 'inst_default', false);
        if (!$brand['googleOAuthEnabled']) {
            jsonError('Google sign-in is not configured for this deployment.', 404);
        }
        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        googleSetStateCookie(['state' => $state, 'verifier' => $verifier]);
        jsonResponse(['success' => true, 'authUrl' => googleBuildAuthUrl($brand, ['state' => $state, 'challenge' => $challenge])]);
        return;
    }

    if ($path === '/auth/google/callback' && $method === 'GET') {
        $db = getDB();
        $redirect = oxyfit_site_url() . '/';
        $stateData = googleReadStateCookie();
        $code = (string)($_GET['code'] ?? '');
        $stateIn = (string)($_GET['state'] ?? '');
        googleClearStateCookie();

        $fail = static function (string $reason) use ($redirect) {
            header('Location: ' . $redirect . '?google_error=' . rawurlencode($reason));
            exit;
        };

        if (!$db) $fail('Google sign-in is unavailable right now. Please try again later.');
        $brand = getSiteBrandingConfig($db, 'inst_default', false);
        if (!$brand['googleOAuthEnabled'] || $brand['googleClientId'] === '') $fail('Google sign-in is not configured.');
        if ($code === '' || strlen($code) > 512 || !preg_match('/^[A-Za-z0-9_\-=.]+$/', $code)) $fail('Sign-in failed. Please try again.');
        if (!isset($stateData['state']) || !hash_equals($stateData['state'], $stateIn)) {
            $fail('Sign-in state verification failed. Please try again.');
        }

        // Rate limit the callback per IP
        $ip = getClientIp();
        if (isRateLimitExceeded("google_cb:{$ip}", 20, 300)) {
            $fail('Too many sign-in attempts. Please try again later.');
        }

        $tokenResp = oxyfitHttpPostForm('https://oauth2.googleapis.com/token', [
            'client_id' => $brand['googleClientId'],
            'client_secret' => (string)(getSiteBrandingConfig($db, 'inst_default', true)['googleClientSecret'] ?? ''),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $brand['googleRedirectUri'],
            'code_verifier' => $stateData['verifier'],
        ]);
        if (!is_array($tokenResp) || empty($tokenResp['id_token'])) {
            $fail('Google did not return a valid token. Please try again.');
        }
        $claims = googleVerifyIdToken((string)$tokenResp['id_token']);
        if (!$claims) $fail('Token verification failed. Please try again.');
        $emailVerified = (bool)($claims['email_verified'] ?? false);
        $email = strtolower(trim((string)($claims['email'] ?? '')));
        if (!$emailVerified || $email === '' || strlen($email) > 160 || strpos($email, '@') === false) {
            $fail('Your Google email is not verified. Please try with a verified account.');
        }

        // Find the active user
        $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $userRow = $stmt->fetch();
        if (!$userRow) $fail('No account is linked to this Google email. Ask your administrator to add your email first.');
        if (in_array(strtolower((string)($userRow['status'] ?? 'active')), ['disabled', 'retired'], true)) {
            $fail('Your account is not active. Please contact your administrator.');
        }

        $dto = sanitizeUserDto($userRow, $db);
        $token = 'gx_' . bin2hex(random_bytes(24));
        saveTokenInDb($token, $dto, (string)($userRow['institutionId'] ?? 'inst_default'), (string)($userRow['branchId'] ?? 'HQ'));

        // Short-lived one-time exchange code (60s), stored in sessions as a
        // marker row with a 60-second expiry so replay is impossible.
        try {
            $marker = 'gxc_' . $token;
            $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO sessions (token, institutionId, activeBranchId, userJson, ipAddress, userAgent, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO sessions (token, institutionId, activeBranchId, userJson, ipAddress, userAgent, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $db->prepare($sql)->execute([
                $marker,
                (string)($userRow['institutionId'] ?? 'inst_default'),
                (string)($userRow['branchId'] ?? 'HQ'),
                json_encode(['gx' => $token]),
                $ip,
                'google-oauth',
                date('c', time() + 60),
                date('c'),
            ]);
        } catch (Throwable $e) {
            error_log('[Google OAuth] exchange marker write failed: ' . $e->getMessage());
        }

        logActivity('Google Sign-In', 'User signed in via Google OAuth.', 'auth', 'google-oauth', 'google_login', 'inst_default', 'HQ', (string)$userRow['id'], null);

        header('Location: ' . $redirect . '?google_code=' . rawurlencode($token));
        exit;
    }

    if ($path === '/auth/google/exchange' && $method === 'POST') {
        $db = getDB();
        if (!$db) jsonError('Database connection unavailable.', 503);

        $ip = getClientIp();
        if (isRateLimitExceeded("google_ex:{$ip}", 10, 300)) {
            jsonError('Too many sign-in attempts. Please wait and try again.', 429);
        }

        $body = json_decode((string)file_get_contents('php://input'), true);
        if (!is_array($body)) $body = $_POST;
        $token = trim((string)($body['code'] ?? ''));
        if ($token === '' || !preg_match('/^gx_[a-f0-9]{48}$/', $token)) {
            jsonError('Invalid or expired Google sign-in code. Please sign in again.', 400);
        }

        // One-time use: the real session token row must exist, and the 60-second
        // marker row must still be present. Atomically delete the marker first;
        // a failed/empty delete means the code was already exchanged (or expired),
        // which prevents replay-based session theft.
        $delMarker = $db->prepare("DELETE FROM sessions WHERE token = ? AND expiresAt > ?");
        $delMarker->execute(['gxc_' . $token, date('c', time() - 5)]);
        if ($delMarker->rowCount() === 0) {
            jsonError('Invalid or expired Google sign-in code. Please sign in again.', 400);
        }

        $stmt = $db->prepare("SELECT userJson, institutionId, activeBranchId FROM sessions WHERE token = ?");
        $stmt->execute([$token]);
        $row = $stmt->fetch();
        if (!$row) jsonError('Invalid or expired Google sign-in code. Please sign in again.', 400);

        $dto = json_decode((string)$row['userJson'], true);
        if (!is_array($dto) || empty($dto['id'])) jsonError('Invalid session data.', 400);

        // Re-fetch live user so role/status changes take effect immediately
        $live = $db->prepare("SELECT * FROM users WHERE id = ?");
        $live->execute([(string)$dto['id']]);
        $liveUser = $live->fetch();
        if (!$liveUser || in_array(strtolower((string)($liveUser['status'] ?? 'active')), ['disabled', 'retired'], true)) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$token]);
            jsonError('This account is not active. Please contact your administrator.', 403);
        }

        $initialBranch = (isRootUser($liveUser) || isTenantAdmin((string)($liveUser['role'] ?? '')))
            ? 'all'
            : ((string)($row['activeBranchId'] ?? '') !== '' ? (string)$row['activeBranchId'] : (string)($liveUser['branchId'] ?? 'HQ'));
        $finalDto = sanitizeUserDto($liveUser, $db, $initialBranch, (string)($row['institutionId'] ?? 'inst_default'));
        $finalDto['linkedStudentId'] = $liveUser['linkedStudentId'] ?? null;

        // Sliding expiry refresh
        try {
            $db->prepare("UPDATE sessions SET expiresAt = ?, userJson = ? WHERE token = ?")->execute([
                date('c', time() + (15 * 60)),
                json_encode($finalDto),
                $token,
            ]);
        } catch (Throwable $e) {}

        $_SESSION['user'] = $finalDto;
        $_SESSION['token'] = $token;
        @setcookie('oxyfit_session', $token, [
            'expires' => time() + (15 * 60),
            'path' => '/',
            'secure' => function_exists('oxyfit_is_https') ? oxyfit_is_https() : false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        logAudit('auth', 'google_exchange_success', 'user', (string)$finalDto['id'], "User {$finalDto['username']} signed in via Google.", ['role' => $finalDto['role']], $finalDto);

        jsonResponse([
            'success' => true,
            'token' => $token,
            'user' => $finalDto,
        ]);
        return;
    }
}

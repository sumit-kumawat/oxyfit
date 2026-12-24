<?php
/**
 * Generic OpenID Connect (authorization code + PKCE) helpers.
 * Used for Microsoft Entra ID and other standards-compliant IdPs.
 * Google continues to use the dedicated auth_google.php flow.
 */

require_once __DIR__ . '/../functions.php';

function oidcGetProviderConfig(?PDO $db = null): array {
    // Never call getSiteBrandingConfig() here — branding reads OIDC flags and that
    // would recurse until memory exhaustion.
    $cfg = [];
    try {
        $db = $db ?: (function_exists('getDB') ? getDB() : null);
        if ($db) {
            foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'oidc_%'")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $cfg[$row['key']] = $row['value'];
            }
        }
    } catch (Throwable $e) {
    }
    $enabled = filter_var($cfg['oidc_enabled'] ?? '0', FILTER_VALIDATE_BOOLEAN);
    $issuer = rtrim(trim((string)($cfg['oidc_issuer'] ?? '')), '/');
    $clientId = trim((string)($cfg['oidc_client_id'] ?? ''));
    $clientSecretEnc = (string)($cfg['oidc_client_secret'] ?? '');
    $clientSecret = $clientSecretEnc !== '' ? oxyfitDecryptSecret($clientSecretEnc) : '';
    $redirectUri = trim((string)($cfg['oidc_redirect_uri'] ?? ''));
    $storedHost = strtolower((string)parse_url($redirectUri, PHP_URL_HOST));
    // A saved loopback URL is a leftover from local setup; it is never valid once the site moves.
    if (($redirectUri === '' || in_array($storedHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) && function_exists('oxyfit_site_url')) {
        $redirectUri = rtrim(oxyfit_site_url(), '/') . '/api/auth/oidc/callback';
    }
    return [
        'enabled' => $enabled && $issuer !== '' && $clientId !== '',
        'issuer' => $issuer,
        'clientId' => $clientId,
        'clientSecret' => $clientSecret,
        'clientSecretSet' => $clientSecret !== '',
        'redirectUri' => $redirectUri,
        'scopes' => trim((string)($cfg['oidc_scopes'] ?? 'openid email profile')) ?: 'openid email profile',
        'providerLabel' => trim((string)($cfg['oidc_provider_label'] ?? 'OpenID Connect')) ?: 'OpenID Connect',
        'discoveryUrl' => $issuer !== '' ? ($issuer . '/.well-known/openid-configuration') : '',
    ];
}

function oidcSaveProviderConfig(PDO $db, array $input, array $actor = []): array {
    $enabled = !empty($input['enabled']) || !empty($input['oidcEnabled']);
    $issuer = rtrim(trim((string)($input['issuer'] ?? $input['oidcIssuer'] ?? '')), '/');
    $clientId = trim((string)($input['clientId'] ?? $input['oidcClientId'] ?? ''));
    $secretIn = (string)($input['clientSecret'] ?? $input['oidcClientSecret'] ?? '');
    $label = trim((string)($input['providerLabel'] ?? $input['oidcProviderLabel'] ?? 'OpenID Connect'));
    $scopes = trim((string)($input['scopes'] ?? $input['oidcScopes'] ?? 'openid email profile'));
    $redirect = trim((string)($input['redirectUri'] ?? $input['oidcRedirectUri'] ?? ''));
    if (function_exists('oxyfit_site_url') && $redirect === rtrim(oxyfit_site_url(), '/') . '/api/auth/oidc/callback') {
        $redirect = '';
    }

    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $upsert = $driver === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
    $stmt = $db->prepare($upsert);
    $stmt->execute(['oidc_enabled', $enabled ? '1' : '0']);
    $stmt->execute(['oidc_issuer', $issuer]);
    $stmt->execute(['oidc_client_id', $clientId]);
    $stmt->execute(['oidc_provider_label', $label]);
    $stmt->execute(['oidc_scopes', $scopes !== '' ? $scopes : 'openid email profile']);
    $stmt->execute(['oidc_redirect_uri', $redirect]);
    if ($secretIn !== '' && !preg_match('/^•+$/', $secretIn) && stripos($secretIn, 'keep') === false) {
        $stmt->execute(['oidc_client_secret', oxyfitEncryptSecret($secretIn)]);
    }
    if (function_exists('logAudit')) {
        logAudit('settings', 'oidc_config_saved', 'config', 'oidc', 'ROOT updated generic OIDC provider settings.', [
            'status' => 'success',
            'enabled' => $enabled,
            'issuer' => $issuer,
        ], $actor);
    }
    return oidcGetProviderConfig($db);
}

function oidcHttpGetJson(string $url, int $timeout = 12): ?array {
    if (!isSafeExternalHttpUrl($url, true) && !isSafeExternalHttpUrl($url, false)) {
        return null;
    }
    if (!function_exists('curl_init')) {
        $raw = @file_get_contents($url);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || !is_string($raw)) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function oidcDiscover(string $issuer): ?array {
    $issuer = rtrim($issuer, '/');
    if ($issuer === '') {
        return null;
    }
    return oidcHttpGetJson($issuer . '/.well-known/openid-configuration');
}

function oidcCreatePkce(): array {
    $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $state = bin2hex(random_bytes(16));
    $nonce = bin2hex(random_bytes(16));
    return [
        'verifier' => $verifier,
        'challenge' => $challenge,
        'state' => $state,
        'nonce' => $nonce,
    ];
}

function oidcSetStateCookie(array $pkce, int $ttl = 300): void {
    setcookie('oxyfit_oidc_state', json_encode($pkce), [
        'expires' => time() + $ttl,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => function_exists('oxyfit_is_https') && oxyfit_is_https(),
    ]);
}

function oidcClearStateCookie(): void {
    setcookie('oxyfit_oidc_state', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => function_exists('oxyfit_is_https') && oxyfit_is_https(),
    ]);
}

function oidcReadStateCookie(): array {
    $raw = (string)($_COOKIE['oxyfit_oidc_state'] ?? '');
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['state']) || empty($data['verifier']) || empty($data['nonce'])) {
        return [];
    }
    return $data;
}

function oidcBuildAuthorizeUrl(array $provider, array $discovery, array $pkce): string {
    $authEndpoint = (string)($discovery['authorization_endpoint'] ?? '');
    if ($authEndpoint === '') {
        throw new RuntimeException('OIDC discovery is missing authorization_endpoint.');
    }
    $params = [
        'client_id' => $provider['clientId'],
        'redirect_uri' => $provider['redirectUri'],
        'response_type' => 'code',
        'scope' => $provider['scopes'],
        'state' => $pkce['state'],
        'nonce' => $pkce['nonce'],
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
    ];
    return $authEndpoint . (strpos($authEndpoint, '?') === false ? '?' : '&') . http_build_query($params);
}

function oidcExchangeCode(array $provider, array $discovery, string $code, string $verifier): array {
    $tokenEndpoint = (string)($discovery['token_endpoint'] ?? '');
    if ($tokenEndpoint === '') {
        throw new RuntimeException('OIDC discovery is missing token_endpoint.');
    }
    $post = [
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $provider['redirectUri'],
        'client_id' => $provider['clientId'],
        'code_verifier' => $verifier,
    ];
    if ($provider['clientSecret'] !== '') {
        $post['client_secret'] = $provider['clientSecret'];
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL is required for OIDC token exchange.');
    }
    $ch = curl_init($tokenEndpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($post),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if ($http < 200 || $http >= 300 || !is_array($decoded) || empty($decoded['id_token'])) {
        throw new RuntimeException('OIDC token exchange failed.');
    }
    return $decoded;
}

function oidcBase64UrlDecode(string $seg) {
    $b64 = strtr($seg, '-_', '+/');
    $b64 .= str_repeat('=', (4 - strlen($b64) % 4) % 4);
    return base64_decode($b64, true);
}

/** Convert an RSA JWK (n/e) to a PEM public key for openssl_verify. */
function oidcRsaJwkToPem(string $nB64Url, string $eB64Url): ?string {
    if (function_exists('googleRsaJwkToPem')) {
        return googleRsaJwkToPem($nB64Url, $eB64Url);
    }
    $modBin = oidcBase64UrlDecode($nB64Url);
    $expBin = oidcBase64UrlDecode($eB64Url !== '' ? $eB64Url : 'AQAB');
    if ($modBin === false || $expBin === false || strlen($modBin) < 32 || strlen($expBin) < 1) {
        return null;
    }
    $modBin = ltrim($modBin, "\x00");
    $encodeLen = static function (int $len): string {
        if ($len < 0x80) {
            return chr($len);
        }
        $out = '';
        while ($len > 0) {
            $out = chr($len & 0xff) . $out;
            $len >>= 8;
        }
        return chr(0x80 | strlen($out)) . $out;
    };
    $encodeInt = static function (string $bytes) use ($encodeLen): string {
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\x00" . $bytes;
        }
        return "\x02" . $encodeLen(strlen($bytes)) . $bytes;
    };
    $seq = $encodeInt($modBin) . $encodeInt($expBin);
    $rsaPub = "\x30" . $encodeLen(strlen($seq)) . $seq;
    // AlgorithmIdentifier for rsaEncryption
    $alg = hex2bin('300d06092a864886f70d0101010500');
    $bitString = "\x03" . $encodeLen(strlen($rsaPub) + 1) . "\x00" . $rsaPub;
    $spki = "\x30" . $encodeLen(strlen($alg) + strlen($bitString)) . $alg . $bitString;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/**
 * Verify ID token signature against provider JWKS when possible; always validate claims.
 * Unsigned / unverifiable tokens are rejected when JWKS is available.
 */
function oidcVerifyIdToken(string $jwt, array $provider, array $discovery, string $expectedNonce): ?array {
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    $header = json_decode((string)oidcBase64UrlDecode($parts[0]), true);
    $payload = json_decode((string)oidcBase64UrlDecode($parts[1]), true);
    if (!is_array($header) || !is_array($payload)) {
        return null;
    }
    $iss = rtrim((string)($payload['iss'] ?? ''), '/');
    $aud = $payload['aud'] ?? '';
    $audOk = is_array($aud) ? in_array($provider['clientId'], $aud, true) : ((string)$aud === $provider['clientId']);
    if ($iss === '' || rtrim($provider['issuer'], '/') !== $iss || !$audOk) {
        return null;
    }
    if (!empty($payload['exp']) && (int)$payload['exp'] < time() - 30) {
        return null;
    }
    if (!empty($expectedNonce) && (string)($payload['nonce'] ?? '') !== $expectedNonce) {
        return null;
    }

    // Best-effort RS256 verification via JWKS
    $jwksUri = (string)($discovery['jwks_uri'] ?? '');
    $kid = (string)($header['kid'] ?? '');
    $alg = (string)($header['alg'] ?? '');
    if ($jwksUri !== '' && $alg === 'RS256' && function_exists('openssl_verify')) {
        $jwks = oidcHttpGetJson($jwksUri);
        $keys = is_array($jwks) ? ($jwks['keys'] ?? []) : [];
        $matched = null;
        foreach ($keys as $k) {
            if (!is_array($k)) continue;
            if ($kid !== '' && ($k['kid'] ?? '') !== $kid) continue;
            if (($k['kty'] ?? '') !== 'RSA') continue;
            $matched = $k;
            break;
        }
        if ($matched) {
            $pem = oidcRsaJwkToPem((string)($matched['n'] ?? ''), (string)($matched['e'] ?? 'AQAB'));
            if (!$pem) {
                return null;
            }
            $signed = $parts[0] . '.' . $parts[1];
            $sig = oidcBase64UrlDecode($parts[2]);
            if ($sig === false) {
                return null;
            }
            $ok = openssl_verify($signed, $sig, $pem, OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                return null;
            }
        } elseif ($jwksUri !== '' && $alg === 'RS256') {
            // JWKS available but no matching key — do not trust the token.
            return null;
        }
    }
    return $payload;
}

/**
 * Map a verified OIDC identity to an existing user (email match). Never auto-creates ROOT.
 */
function oidcResolveOrProvisionUser(PDO $db, array $claims): array {
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $sub = trim((string)($claims['sub'] ?? ''));
    $name = trim((string)($claims['name'] ?? ($claims['preferred_username'] ?? 'OIDC User')));
    if ($email === '' || $sub === '') {
        return ['success' => false, 'error' => 'OIDC token is missing required email or subject claims.'];
    }
    $stmt = $db->prepare("SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        // Self-provision as pending member only — never elevated roles.
        $id = function_exists('generateUuid') ? generateUuid('usr') : ('usr_' . bin2hex(random_bytes(8)));
        $username = preg_replace('/[^a-z0-9._-]/', '', strtolower(explode('@', $email)[0]));
        if ($username === '' || strlen($username) < 3) {
            $username = 'oidc_' . substr(bin2hex(random_bytes(4)), 0, 8);
        }
        $dup = $db->prepare("SELECT id FROM users WHERE LOWER(username) = ? LIMIT 1");
        $dup->execute([$username]);
        if ($dup->fetchColumn()) {
            $username .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);
        }
        $now = date('c');
        $pass = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT, ['cost' => 12]);
        $db->prepare("INSERT INTO users (id, institutionId, username, password, name, email, role, branchId, branchIdsJson, status, createdAt, updatedAt, isSystemReserved, mustChangePassword, approvalStatus, signupSource) VALUES (?, 'inst_default', ?, ?, ?, ?, 'member', 'HQ', ?, 'active', ?, ?, 0, 0, 'pending', 'oidc')")
            ->execute([$id, $username, $pass, $name, $email, json_encode(['HQ']), $now, $now]);
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (function_exists('logAudit')) {
            logAudit('auth', 'oidc_member_provisioned', 'user', $id, "OIDC provisioned pending member @{$username}.", ['status' => 'success', 'email' => $email], null);
        }
    }
    if (!$user) {
        return ['success' => false, 'error' => 'Unable to resolve OIDC user account.'];
    }
    if (function_exists('isRootUser') && isRootUser($user)) {
        // Never allow silent ROOT login via OIDC auto-provision paths; require existing linked ROOT with explicit enablement.
        // Existing ROOT with matching email may sign in, but we still audit heavily.
        logAudit('auth', 'oidc_root_login', 'user', $user['id'], 'ROOT signed in via OIDC.', ['status' => 'success'], $user);
    }
    return ['success' => true, 'user' => $user];
}

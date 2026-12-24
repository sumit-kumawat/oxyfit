<?php
// OxyFit - WhatsApp Business Platform & Experimental QR Gateway Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';

function getWhatsAppProvidersMetadata() {
    // Only two supported integration options (product policy):
    // 1) Official Meta WhatsApp Cloud API
    // 2) Direct WhatsApp Web QR connection via the bundled bridge
    return [
        [
            'id' => 'meta_cloud_api',
            'name' => 'Official Meta WhatsApp Cloud API',
            'tier' => 'Official Production',
            'recommended' => true,
            'supportsQr' => false,
            'costSummary' => 'Meta Cloud API conversation rates apply. Utility templates recommended for receipts and reminders.',
            'capabilities' => ['Approved message templates', 'Delivery status & message IDs', 'PDF/media notifications', 'High throughput'],
            'limitations' => ['Requires Meta Business verification and approved templates for business-initiated messages.']
        ],
        [
            'id' => 'whatsapp_web_qr',
            'name' => 'Direct WhatsApp Web QR Connection',
            'tier' => 'Linked Device (QR)',
            'recommended' => false,
            'supportsQr' => true,
            'costSummary' => 'Uses a linked WhatsApp account via QR pairing. Subject to WhatsApp terms and linked-device limits.',
            'capabilities' => ['QR code scan pairing', 'Send receipts, PDFs and permitted notifications', 'Connection status & session management'],
            'limitations' => [
                'Must comply with WhatsApp terms of service and linked-device restrictions.',
                'Sessions may disconnect and require re-scanning the QR code.',
                'Not a substitute for Meta Business API at high commercial volume.'
            ]
        ]
    ];
}

/** @deprecated Legacy alias retained for existing configs stored as whatsapp_web_experimental */
function normalizeWhatsAppProviderId($provider) {
    $p = strtolower(trim((string)$provider));
    if ($p === 'whatsapp_web_experimental' || $p === 'baileys' || $p === 'qr') {
        return 'whatsapp_web_qr';
    }
    if ($p === 'approved_bsp' || $p === 'bsp') {
        // Third-party BSP integrations removed — migrate callers to Meta Cloud API.
        return 'meta_cloud_api';
    }
    if ($p === 'whatsapp_web_qr' || $p === 'meta_cloud_api') return $p;
    return 'meta_cloud_api';
}

function normalizeWhatsAppPhone($phone) {
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if (strlen($digits) === 10) {
        $digits = '91' . $digits;
    }
    return $digits;
}

function getWhatsAppConfig(PDO $db, $institutionId = 'inst_default', $branchId = null) {
    $row = null;
    if ($branchId && $branchId !== 'all') {
        $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? AND branchId = ? LIMIT 1");
        $stmt->execute([$institutionId, $branchId]);
        $row = $stmt->fetch();
    }
    if (!$row) {
        $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? AND (branchId IS NULL OR branchId = '') ORDER BY updatedAt DESC LIMIT 1");
        $stmt->execute([$institutionId]);
        $row = $stmt->fetch();
    }
    if (!$row) {
        $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? ORDER BY updatedAt DESC LIMIT 1");
        $stmt->execute([$institutionId]);
        $row = $stmt->fetch();
    }
    if (!$row) return null;
    $row['apiToken'] = whatsappDecryptToken($row['apiToken'] ?? '');
    return $row;
}

function isLocalWhatsAppBridgeUrl($url) {
    if (!is_string($url) || $url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $p = parse_url($url);
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    $host = strtolower(trim((string)($p['host'] ?? ''), '[]'));
    return $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
}

/**
 * Validates an admin-supplied QR bridge URL.
 * Allows loopback HTTP (bundled local bridge daemon) or a public HTTPS endpoint
 * (remote bridge behind a reverse proxy / container gateway). Private IPs are rejected.
 */
function isValidWhatsAppBridgeUrl($url) {
    $url = rtrim(trim((string)$url), '/');
    if ($url === '') return true;
    if (isLocalWhatsAppBridgeUrl($url)) return true;
    return isSafeExternalHttpUrl($url, true);
}

function getWhatsAppBridgeNotRunningHint($baseUrl) {
    return "WhatsApp Web QR Bridge is not reachable at {$baseUrl}. "
        . "Start the bundled bridge on this server (cd whatsapp-bridge && npm install && npm start), "
        . "or run it on another host/container with WA_BRIDGE_HOST=0.0.0.0, WA_BRIDGE_PORT and WA_BRIDGE_TOKEN, "
        . "then set the WA_BRIDGE_URL (and WA_BRIDGE_TOKEN) environment variables on this server to its public HTTPS URL. "
        . "See whatsapp-bridge/README.md (OpenWA-compatible gateway reference: https://github.com/rmyndharis/OpenWA).";
}

/** Bridge shared secret: the server's WA_BRIDGE_TOKEN wins; a token saved by older versions is still honoured. */
function whatsappBridgeAuthHeader(array $cfg): string {
    $token = trim((string)(getenv('WA_BRIDGE_TOKEN') ?: ''));
    if ($token === '') $token = trim((string)($cfg['apiToken'] ?? ''));
    return $token !== '' && $token !== '••••••••' ? "Authorization: Bearer {$token}" : '';
}

function whatsappDecryptToken($value) {
    $value = (string)$value;
    return $value === '' ? '' : oxyfitDecryptSecret($value);
}

function whatsappCurlSslOptions($url) {
    $scheme = strtolower((string)(parse_url((string)$url, PHP_URL_SCHEME) ?? ''));
    return $scheme === 'https'
        ? [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]
        : [];
}

// cURL option keys are integers: array_merge() would renumber them, so use key-preserving union.
function whatsappCurlMerge(array $base, array $extra) {
    return $base + $extra;
}

function normalizeBridgeOrigin($url) {
    if (!is_string($url) || $url === '' || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) return null;
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) return null;
    $host = strtolower(trim((string)$p['host'], '[]'));
    $port = isset($p['port']) ? (int)$p['port'] : ($scheme === 'https' ? 443 : 80);
    return "{$scheme}://{$host}:{$port}";
}

function resolveWhatsAppBridgeBaseUrl(array $cfg) {
    $envUrl = rtrim(trim((string)(getenv('WA_BRIDGE_URL') ?: '')), '/');
    if ($envUrl !== '' && !filter_var($envUrl, FILTER_VALIDATE_URL)) {
        $envUrl = '';
    }
    $configured = rtrim(trim((string)($cfg['apiBaseUrl'] ?? '')), '/');
    if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)) {
        // Admin-configured bridge URL: loopback HTTP or a safe public HTTPS endpoint.
        if (isValidWhatsAppBridgeUrl($configured)) {
            return $configured;
        }
        // Only allow a non-public configured URL when it exactly matches the operator-set env origin
        // (e.g. a docker-internal host); a mere string prefix must never bypass validation.
        if ($envUrl !== '') {
            $cfgOrigin = normalizeBridgeOrigin($configured);
            $envOrigin = normalizeBridgeOrigin($envUrl);
            if ($cfgOrigin !== null && $envOrigin !== null && $cfgOrigin === $envOrigin) {
                return $configured;
            }
        }
    }
    if ($envUrl !== '') {
        return $envUrl;
    }
    // WA_BRIDGE_HOST may be a full URL or a hostname/IP; WA_BRIDGE_PORT overrides the port.
    $envHost = trim((string)(getenv('WA_BRIDGE_HOST') ?: ''));
    if ($envHost !== '') {
        $envPort = trim((string)(getenv('WA_BRIDGE_PORT') ?: ''));
        $envScheme = strtolower(trim((string)(getenv('WA_BRIDGE_SCHEME') ?: '')));
        if (strpos($envHost, '://') !== false) {
            $candidate = rtrim($envHost, '/');
            if (filter_var($candidate, FILTER_VALIDATE_URL)) return $candidate;
        } else {
            $scheme = $envScheme === 'https' ? 'https' : 'http';
            $port = $envPort !== '' ? $envPort : ($scheme === 'https' ? '443' : '3001');
            if (!ctype_digit((string)$port) || (int)$port < 1 || (int)$port > 65535) {
                $port = $scheme === 'https' ? '443' : '3001';
            }
            if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $envHost) && !filter_var($envHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $envHost = '';
            }
            if ($envHost !== '') {
                $host = strpos($envHost, ':') !== false && strpos($envHost, '[') === false ? "[{$envHost}]" : $envHost;
                $candidate = "{$scheme}://{$host}:{$port}";
                if (filter_var($candidate, FILTER_VALIDATE_URL)) return $candidate;
            }
        }
    }
    return 'http://127.0.0.1:3001';
}

function upsertWhatsAppExperimentalConfig(PDO $db, array $cfg, array $updates) {
    $instId = trim((string)($cfg['institutionId'] ?? ''));
    if ($instId === '') $instId = 'inst_default';
    $branchId = !empty($cfg['branchId']) ? (string)$cfg['branchId'] : null;
    $id = !empty($cfg['id']) ? (string)$cfg['id'] : ($branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}");
    $now = date('c');

    // Resolve the existing row only within the caller's tenant; never let a caller-supplied id adopt another tenant's row.
    $existingStmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE id = ? AND institutionId = ? LIMIT 1");
    $existingStmt->execute([$id, $instId]);
    $existing = $existingStmt->fetch() ?: [];
    if (!$existing) {
        $ownerStmt = $db->prepare("SELECT institutionId FROM whatsapp_configs WHERE id = ? LIMIT 1");
        $ownerStmt->execute([$id]);
        $ownerRow = $ownerStmt->fetch();
        if ($ownerRow && (string)$ownerRow['institutionId'] !== $instId) {
            $id = $branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}";
            $existingStmt->execute([$id, $instId]);
            $existing = $existingStmt->fetch() ?: [];
            if (!$existing) {
                $ownerStmt->execute([$id]);
                $ownerRow = $ownerStmt->fetch();
                if ($ownerRow && (string)$ownerRow['institutionId'] !== $instId) {
                    throw new RuntimeException('Unable to resolve WhatsApp configuration ownership.');
                }
            }
        }
    }

    // Whitelist mutable fields so callers cannot overwrite ownership/credential columns inadvertently.
    $allowedUpdates = ['provider', 'phoneNumberId', 'businessAccountId', 'apiToken', 'webhookVerifyToken', 'apiBaseUrl', 'senderName', 'senderPhone', 'messageSignature', 'consentRequired', 'notificationPrefsJson', 'qrPairingData', 'connectionStatus', 'connectedDevice', 'connectedAccount', 'connectedPhone', 'lastCheckedAt', 'status'];
    $updates = array_intersect_key($updates, array_flip($allowedUpdates));
    $allowedProviders = ['meta_cloud_api', 'whatsapp_web_qr', 'whatsapp_web_experimental'];
    $providerOut = normalizeWhatsAppProviderId($updates['provider'] ?? ($existing['provider'] ?? 'meta_cloud_api'));
    if ($providerOut === 'whatsapp_web_experimental') $providerOut = 'whatsapp_web_qr';
    if (!in_array($providerOut, ['meta_cloud_api', 'whatsapp_web_qr'], true)) $providerOut = 'meta_cloud_api';

    $tokenIn = $updates['apiToken'] ?? null;
    if ($tokenIn === '••••••••') $tokenIn = null;
    if ($tokenIn !== null && $tokenIn !== '') {
        $tokenStored = oxyfitEncryptSecret((string)$tokenIn);
    } else {
        // Preserve existing stored token (already encrypted if it was saved encrypted);
        // fall back to the caller-supplied plaintext only for legacy rows.
        $tokenStored = (string)($existing['apiToken'] ?? '');
        if ($tokenStored === '') {
            $tokenStored = oxyfitEncryptSecret((string)($cfg['apiToken'] ?? ''));
        }
    }

    $values = [
        $instId,
        $branchId,
        $providerOut,
        $existing['phoneNumberId'] ?? ($cfg['phoneNumberId'] ?? ''),
        $existing['businessAccountId'] ?? ($cfg['businessAccountId'] ?? ''),
        $tokenStored,
        $existing['webhookVerifyToken'] ?? ($cfg['webhookVerifyToken'] ?? ''),
        $updates['apiBaseUrl'] ?? ($existing['apiBaseUrl'] ?? ($cfg['apiBaseUrl'] ?? '')),
        $updates['senderName'] ?? ($existing['senderName'] ?? ($cfg['senderName'] ?? '')),
        $updates['senderPhone'] ?? ($existing['senderPhone'] ?? ($cfg['senderPhone'] ?? '')),
        $updates['messageSignature'] ?? ($existing['messageSignature'] ?? ($cfg['messageSignature'] ?? '')),
        $updates['consentRequired'] ?? ($existing['consentRequired'] ?? ($cfg['consentRequired'] ?? 1)),
        $existing['notificationPrefsJson'] ?? '[]',
        $updates['qrPairingData'] ?? ($existing['qrPairingData'] ?? ''),
        $updates['connectionStatus'] ?? ($existing['connectionStatus'] ?? 'disconnected'),
        $updates['connectedDevice'] ?? ($existing['connectedDevice'] ?? ''),
        $updates['connectedAccount'] ?? ($existing['connectedAccount'] ?? ''),
        $updates['connectedPhone'] ?? ($existing['connectedPhone'] ?? ''),
        $now,
        $updates['status'] ?? ($existing['status'] ?? 'inactive'),
        $now
    ];

    if ($existing) {
        $sql = "UPDATE whatsapp_configs SET institutionId = ?, branchId = ?, provider = ?, phoneNumberId = ?, businessAccountId = ?, apiToken = ?, webhookVerifyToken = ?, apiBaseUrl = ?, senderName = ?, senderPhone = ?, messageSignature = ?, consentRequired = ?, notificationPrefsJson = ?, qrPairingData = ?, connectionStatus = ?, connectedDevice = ?, connectedAccount = ?, connectedPhone = ?, lastCheckedAt = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?";
        $values[] = $id;
        $values[] = $instId;
        $db->prepare($sql)->execute($values);
    } else {
        $sql = "INSERT INTO whatsapp_configs (id, institutionId, branchId, provider, phoneNumberId, businessAccountId, apiToken, webhookVerifyToken, apiBaseUrl, senderName, senderPhone, messageSignature, consentRequired, notificationPrefsJson, qrPairingData, connectionStatus, connectedDevice, connectedAccount, connectedPhone, lastCheckedAt, status, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        array_unshift($values, $id);
        $db->prepare($sql)->execute($values);
    }
    return $id;
}

function requestWhatsAppQrPairing(PDO $db, array $cfg) {
    $provider = $cfg['provider'] ?? 'meta_cloud_api';
    if (!in_array($provider, ['whatsapp_web_qr', 'whatsapp_web_experimental'], true)) {
        return [
            'success' => false,
            'error' => 'QR pairing is only supported on the Experimental Free WhatsApp Web QR Bridge provider. Meta Cloud API uses Phone Number ID + Permanent Token.'
        ];
    }
    $instId = $cfg['institutionId'] ?? 'inst_default';
    $baseUrl = resolveWhatsAppBridgeBaseUrl($cfg);

    if (!function_exists('curl_init')) {
        return ['success' => false, 'error' => 'PHP cURL extension is required.'];
    }

    $headers = ['Accept: application/json', "X-Institution-Id: {$instId}"];
    if (($auth = whatsappBridgeAuthHeader($cfg)) !== '') {
        $headers[] = $auth;
    }
    $ch = curl_init($baseUrl . '/qr?institutionId=' . urlencode($instId));
    curl_setopt_array($ch, whatsappCurlMerge([
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => $headers
    ], whatsappCurlSslOptions($baseUrl)));
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    if ($curlErr || $httpCode >= 400 || $httpCode === 0) {
        upsertWhatsAppExperimentalConfig($db, $cfg, [
            'provider' => 'whatsapp_web_qr',
            'connectionStatus' => 'disconnected',
            'connectedDevice' => '',
            'connectedAccount' => '',
            'connectedPhone' => '',
            'status' => 'inactive'
        ]);
        $hint = getWhatsAppBridgeNotRunningHint($baseUrl);
        return [
            'success' => false,
            'bridgeOffline' => true,
            'status' => 'disconnected',
            'error' => $curlErr ? "{$hint} ({$curlErr})" : "{$hint} (HTTP {$httpCode})"
        ];
    }

    $decoded = json_decode((string)$resp, true) ?: [];
    $qrData = $decoded['dataUrl'] ?? $decoded['qr'] ?? $decoded['qrCode'] ?? '';
    $connStatus = !empty($decoded['connected']) ? 'connected' : ($qrData !== '' ? 'awaiting_qr_scan' : 'disconnected');
    $deviceName = $decoded['device'] ?? $decoded['platform'] ?? ($connStatus === 'connected' ? 'WhatsApp Web Multi-Device' : '');
    $acctName = $decoded['accountName'] ?? $decoded['name'] ?? $decoded['pushname'] ?? '';
    $acctPhone = $decoded['phone'] ?? $decoded['number'] ?? '';

    upsertWhatsAppExperimentalConfig($db, $cfg, [
        'provider' => 'whatsapp_web_qr',
        'qrPairingData' => $qrData,
        'senderName' => $acctName ?: ($cfg['senderName'] ?? ''),
        'senderPhone' => $acctPhone ?: ($cfg['senderPhone'] ?? ''),
        'connectionStatus' => $connStatus,
        'connectedDevice' => $connStatus === 'connected' ? $deviceName : '',
        'connectedAccount' => $connStatus === 'connected' ? $acctName : '',
        'connectedPhone' => $connStatus === 'connected' ? $acctPhone : '',
        'status' => $connStatus === 'connected' ? 'active' : 'inactive'
    ]);

    return [
        'success' => ($connStatus === 'connected' || $qrData !== ''),
        'status' => $connStatus,
        'qrData' => $qrData,
        'connectedDevice' => $deviceName,
        'connectedAccount' => $acctName,
        'connectedPhone' => $acctPhone,
        'message' => $connStatus === 'connected' ? 'WhatsApp Web session connected.' : 'Scan this QR code in WhatsApp mobile (Settings -> Linked Devices -> Link a Device).'
    ];
}

function disconnectWhatsAppAccount(PDO $db, $institutionId, $configId = null) {
    $cfg = $configId ? null : getWhatsAppConfig($db, $institutionId);
    $targetId = $configId ?: ($cfg['id'] ?? null);
    if (!$targetId) {
        return ['success' => false, 'error' => 'No WhatsApp configuration found to disconnect.'];
    }

    $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE id = ? AND institutionId = ?");
    $stmt->execute([$targetId, $institutionId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['success' => false, 'error' => 'WhatsApp configuration not found for this tenant.'];
    }

    if (in_array(($row['provider'] ?? ''), ['whatsapp_web_qr', 'whatsapp_web_experimental'], true) && function_exists('curl_init')) {
        $bridgeUrl = resolveWhatsAppBridgeBaseUrl($row);
        $headers = ['Content-Type: application/json', "X-Institution-Id: {$institutionId}"];
        $row['apiToken'] = whatsappDecryptToken($row['apiToken'] ?? '');
        if (($auth = whatsappBridgeAuthHeader($row)) !== '') {
            $headers[] = $auth;
        }
        $ch = curl_init($bridgeUrl . '/logout');
        curl_setopt_array($ch, whatsappCurlMerge([
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode(['institutionId' => $institutionId])
        ], whatsappCurlSslOptions($bridgeUrl)));
        @curl_exec($ch);
    }

    $now = date('c');
    $db->prepare("UPDATE whatsapp_configs SET connectionStatus = 'disconnected', status = 'inactive', qrPairingData = '', connectedDevice = '', connectedAccount = '', connectedPhone = '', lastCheckedAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
       ->execute([$now, $now, $targetId, $institutionId]);

    return ['success' => true, 'status' => 'disconnected', 'message' => 'WhatsApp account disconnected.'];
}

/** Logs out every linked WhatsApp Web device of a tenant (all branch configs) and clears their session details. */
function disconnectAllWhatsAppDevices(PDO $db, $institutionId) {
    $stmt = $db->prepare("SELECT id FROM whatsapp_configs WHERE institutionId = ?");
    $stmt->execute([$institutionId]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    if (!$ids) {
        return ['success' => false, 'error' => 'No WhatsApp connection found for this organisation.'];
    }
    foreach ($ids as $id) {
        disconnectWhatsAppAccount($db, $institutionId, (string)$id);
    }
    return ['success' => true, 'status' => 'disconnected', 'count' => count($ids), 'message' => 'All linked WhatsApp devices have been logged out.'];
}

function testWhatsAppProviderConnection(PDO $db, array $cfg) {
    $provider = $cfg['provider'] ?? 'meta_cloud_api';
    $now = date('c');

    // Scope every status write to the owning tenant (and branch, when the config row is branch-specific).
    $updateStatus = static function (string $connectionStatus, ?bool $activate = null) use ($db, $cfg, $now) {
        if (empty($cfg['id'])) return;
        $instId = trim((string)($cfg['institutionId'] ?? ''));
        if ($instId === '') return;
        $branchId = !empty($cfg['branchId']) ? (string)$cfg['branchId'] : null;
        $sql = "UPDATE whatsapp_configs SET connectionStatus = ?, lastCheckedAt = ?" . ($activate === true ? ", status = 'active'" : ($activate === false ? ", status = 'inactive'" : ''));
        $params = [$connectionStatus, $now];
        $sql .= " WHERE id = ? AND institutionId = ?";
        $params[] = (string)$cfg['id'];
        $params[] = $instId;
        if ($branchId !== null) {
            $sql .= " AND branchId = ?";
            $params[] = $branchId;
        }
        $db->prepare($sql)->execute($params);
    };

    if ($provider === 'meta_cloud_api') {
        $phoneNumberId = trim((string)($cfg['phoneNumberId'] ?? ''));
        $apiToken = trim((string)($cfg['apiToken'] ?? ''));
        if ($phoneNumberId === '' || $apiToken === '') {
            return ['success' => false, 'status' => 'disconnected', 'error' => 'Phone Number ID and Permanent Access Token are required for Meta Cloud API.'];
        }
        if (!function_exists('curl_init')) {
            return ['success' => false, 'status' => 'error', 'error' => 'PHP cURL extension is required.'];
        }

        $url = 'https://graph.facebook.com/v19.0/' . rawurlencode($phoneNumberId) . '?fields=display_phone_number,verified_name,quality_rating';
        $ch = curl_init($url);
        curl_setopt_array($ch, whatsappCurlMerge([
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$apiToken}"]
        ], whatsappCurlSslOptions($url)));
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($curlErr) {
            $updateStatus('disconnected');
            return ['success' => false, 'status' => 'disconnected', 'error' => "Connection error: {$curlErr}"];
        }
        $decoded = json_decode((string)$resp, true);
        if ($httpCode >= 200 && $httpCode < 300 && !empty($decoded['id'])) {
            $updateStatus('connected', true);
            return [
                'success' => true,
                'status' => 'connected',
                'verifiedName' => $decoded['verified_name'] ?? '',
                'displayPhone' => $decoded['display_phone_number'] ?? '',
                'message' => 'Official WhatsApp Cloud API connected and verified.'
            ];
        }
        $updateStatus('disconnected');
        $apiErr = $decoded['error']['message'] ?? "HTTP {$httpCode}";
        return ['success' => false, 'status' => 'disconnected', 'error' => "WhatsApp API verification failed: {$apiErr}"];
    }

    if (in_array($provider, ['whatsapp_web_qr', 'whatsapp_web_experimental'], true)) {
        $instId = $cfg['institutionId'] ?? 'inst_default';
        $baseUrl = resolveWhatsAppBridgeBaseUrl($cfg);
        $ch = curl_init($baseUrl . '/status?institutionId=' . urlencode($instId));
        $headers = ["X-Institution-Id: {$instId}"];
        if (($auth = whatsappBridgeAuthHeader($cfg)) !== '') $headers[] = $auth;
        curl_setopt_array($ch, whatsappCurlMerge([CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_HTTPHEADER => $headers], whatsappCurlSslOptions($baseUrl)));
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        if ($curlErr || $httpCode >= 400 || $httpCode === 0) {
            $hint = getWhatsAppBridgeNotRunningHint($baseUrl);
            return [
                'success' => false,
                'bridgeOffline' => true,
                'status' => 'disconnected',
                'error' => $curlErr ? "{$hint} ({$curlErr})" : "{$hint} (HTTP {$httpCode})"
            ];
        }
        $decoded = json_decode((string)$resp, true) ?: [];
        $rawStatus = (string)($decoded['status'] ?? 'disconnected');
        $status = (!empty($decoded['connected']) || in_array($rawStatus, ['ready', 'open'], true)) ? 'connected' : $rawStatus;
        $deviceName = $decoded['device'] ?? $decoded['platform'] ?? ($status === 'connected' ? 'WhatsApp Web Multi-Device' : '');
        $acctName = $decoded['accountName'] ?? $decoded['name'] ?? $decoded['pushname'] ?? ($cfg['senderName'] ?? '');
        $acctPhone = $decoded['phone'] ?? $decoded['number'] ?? ($cfg['senderPhone'] ?? '');
        upsertWhatsAppExperimentalConfig($db, $cfg, [
            'provider' => 'whatsapp_web_qr',
            'senderName' => $acctName,
            'senderPhone' => $acctPhone,
            'connectionStatus' => $status,
            'connectedDevice' => $status === 'connected' ? $deviceName : '',
            'connectedAccount' => $status === 'connected' ? $acctName : '',
            'connectedPhone' => $status === 'connected' ? $acctPhone : '',
            'status' => $status === 'connected' ? 'active' : 'inactive'
        ]);
        return [
            'success' => $status === 'connected',
            'status' => $status,
            'connectedDevice' => $deviceName,
            'connectedAccount' => $acctName,
            'connectedPhone' => $acctPhone,
            'message' => $status === 'connected' ? 'Experimental WhatsApp Web QR session connected.' : 'QR Bridge reachable, awaiting mobile QR scan.'
        ];
    }

    // Approved webhook/BSP gateway
    $baseUrl = trim((string)($cfg['apiBaseUrl'] ?? ''));
    $apiToken = trim((string)($cfg['apiToken'] ?? ''));
    if ($baseUrl === '' || $apiToken === '') {
        return ['success' => false, 'status' => 'disconnected', 'error' => 'Provider API Base URL and API Token are required.'];
    }
    if (!isSafeExternalHttpUrl($baseUrl, true)) {
        $updateStatus('disconnected', false);
        return ['success' => false, 'status' => 'disconnected', 'error' => 'Approved BSP API Base URL must use public HTTPS (private/local IPs blocked).'];
    }
    if (!function_exists('curl_init')) {
        return ['success' => false, 'status' => 'error', 'error' => 'PHP cURL extension is required.'];
    }

    // Real authenticated health check: only mark connected when the BSP answers 2xx to an authenticated request.
    $ch = curl_init($baseUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer {$apiToken}",
            'Accept: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    if ($curlErr !== '') {
        $updateStatus('disconnected', false);
        return ['success' => false, 'status' => 'disconnected', 'error' => "Connection error: {$curlErr}"];
    }
    if ($httpCode >= 200 && $httpCode < 300) {
        $updateStatus('connected', true);
        return ['success' => true, 'status' => 'connected', 'message' => 'Approved BSP gateway authenticated successfully.'];
    }
    $updateStatus('disconnected', false);
    $decoded = json_decode((string)$resp, true);
    $apiErr = is_array($decoded) ? (string)($decoded['error']['message'] ?? $decoded['message'] ?? '') : '';
    return [
        'success' => false,
        'status' => 'disconnected',
        'error' => 'Approved BSP gateway verification failed (' . ($apiErr !== '' ? $apiErr : "HTTP {$httpCode}") . ').'
    ];
}

function dispatchWhatsAppMessage(PDO $db, array $opts) {
    $institutionId = $opts['institutionId'] ?? 'inst_default';
    $branchId = $opts['branchId'] ?? oxyfitResolveDefaultBranchId($db, $institutionId);
    $recipientName = trim((string)($opts['recipientName'] ?? 'Athlete'));
    $recipientPhone = normalizeWhatsAppPhone($opts['recipientPhone'] ?? '');
    $category = $opts['category'] ?? 'general';
    $templateName = trim((string)($opts['templateName'] ?? ''));
    $messageText = trim((string)($opts['messageText'] ?? ''));
    $triggeredBy = $opts['triggeredBy'] ?? 'System';
    $consentObtained = !isset($opts['consentObtained']) || (bool)$opts['consentObtained'];

    if (strlen($recipientPhone) < 10) {
        return ['success' => false, 'error' => 'Valid WhatsApp phone number (at least 10 digits) is required.'];
    }

    $cfg = getWhatsAppConfig($db, $institutionId, $branchId);
    $logId = generateUuid('wa');
    $now = date('c');

    if (!$consentObtained && !empty($cfg['consentRequired'])) {
        $err = 'Communication consent has not been obtained for this recipient.';
        $db->prepare("INSERT INTO whatsapp_logs (id, institutionId, branchId, recipientName, recipientPhone, category, templateName, messageText, status, error, triggeredBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'failed', ?, ?, ?)")
           ->execute([$logId, $institutionId, $branchId, $recipientName, $recipientPhone, $category, $templateName, $messageText, $err, $triggeredBy, $now]);
        return ['success' => false, 'logId' => $logId, 'error' => $err];
    }

    // Append tenant message signature when configured
    $signature = trim((string)($cfg['messageSignature'] ?? ''));
    if ($signature !== '' && $messageText !== '' && strpos($messageText, $signature) === false) {
        $messageText .= "\n\n— {$signature}";
    }

    if (!$cfg || ($cfg['status'] ?? 'inactive') !== 'active' || ($cfg['connectionStatus'] ?? '') === 'disconnected') {
        $err = 'WhatsApp provider is disconnected or inactive for this tenant/branch.';
        $db->prepare("INSERT INTO whatsapp_logs (id, institutionId, branchId, recipientName, recipientPhone, category, templateName, messageText, status, error, triggeredBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'failed', ?, ?, ?)")
           ->execute([$logId, $institutionId, $branchId, $recipientName, $recipientPhone, $category, $templateName, $messageText, $err, $triggeredBy, $now]);
        logActivity('WhatsApp Delivery Failed', "Failed sending {$category} WhatsApp to {$recipientName} ({$recipientPhone}): {$err}", 'notification_failure', $triggeredBy, '', $institutionId, $branchId);
        return ['success' => false, 'logId' => $logId, 'status' => 'failed', 'error' => $err];
    }

    $provider = $cfg['provider'] ?? 'meta_cloud_api';
    $sent = false;
    $providerMsgId = null;
    $errMsg = null;

    if ($provider === 'meta_cloud_api') {
        $phoneNumberId = trim((string)($cfg['phoneNumberId'] ?? ''));
        $apiToken = trim((string)($cfg['apiToken'] ?? ''));
        $endpoint = 'https://graph.facebook.com/v19.0/' . rawurlencode($phoneNumberId) . '/messages';
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $recipientPhone
        ];
        if ($templateName !== '') {
            $payload['type'] = 'template';
            $payload['template'] = [
                'name' => $templateName,
                'language' => ['code' => $opts['languageCode'] ?? 'en']
            ];
            if (!empty($opts['templateComponents'])) {
                $payload['template']['components'] = $opts['templateComponents'];
            }
        } else {
            $payload['type'] = 'text';
            $payload['text'] = ['preview_url' => false, 'body' => $messageText];
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, whatsappCurlMerge([
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$apiToken}",
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => json_encode($payload)
        ], whatsappCurlSslOptions($endpoint)));
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($curlErr) {
            $errMsg = $curlErr;
        } else {
            $decoded = json_decode((string)$resp, true);
            if ($httpCode >= 200 && $httpCode < 300 && !empty($decoded['messages'][0]['id'])) {
                $sent = true;
                $providerMsgId = $decoded['messages'][0]['id'];
            } else {
                $errMsg = $decoded['error']['message'] ?? "HTTP {$httpCode}";
            }
        }
    } elseif (in_array($provider, ['whatsapp_web_qr', 'whatsapp_web_experimental'], true)) {
        $baseUrl = resolveWhatsAppBridgeBaseUrl($cfg);
        $headers = ['Content-Type: application/json', "X-Institution-Id: {$institutionId}"];
        if (($auth = whatsappBridgeAuthHeader($cfg)) !== '') $headers[] = $auth;
        $ch = curl_init($baseUrl . '/send');
        curl_setopt_array($ch, whatsappCurlMerge([
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode(['institutionId' => $institutionId, 'to' => $recipientPhone, 'message' => $messageText])
        ], whatsappCurlSslOptions($baseUrl)));
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        if ($curlErr) {
            $errMsg = "WhatsApp Web QR Bridge unreachable at {$baseUrl}: {$curlErr}";
        } elseif ($httpCode >= 200 && $httpCode < 300) {
            $decoded = json_decode((string)$resp, true) ?: [];
            $okFlag = array_key_exists('success', $decoded) ? !empty($decoded['success']) : true;
            if ($okFlag && (!empty($decoded['success']) || !empty($decoded['id']) || !empty($decoded['messageId']))) {
                $sent = true;
                $providerMsgId = $decoded['id'] ?? $decoded['messageId'] ?? ('waweb_' . bin2hex(random_bytes(4)));
            } else {
                $errMsg = $decoded['error'] ?? 'Experimental WhatsApp Web bridge rejected message.';
            }
        } else {
            $errMsg = "Experimental Bridge HTTP {$httpCode}";
        }
    } else {
        // Approved REST BSP Provider
        $baseUrl = rtrim((string)($cfg['apiBaseUrl'] ?? ''), '/');
        $apiToken = trim((string)($cfg['apiToken'] ?? ''));
        if (!isSafeExternalHttpUrl($baseUrl, true)) {
            $errMsg = 'Blocked unsafe or non-HTTPS BSP gateway URL.';
        } else {
        $ch = curl_init($baseUrl);
        curl_setopt_array($ch, whatsappCurlMerge([
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$apiToken}",
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'to' => $recipientPhone,
                'type' => $templateName ? 'template' : 'text',
                'template' => $templateName,
                'message' => $messageText,
                'sender' => $cfg['senderPhone'] ?? ''
            ])
        ], whatsappCurlSslOptions($baseUrl)));
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($curlErr) {
            $errMsg = $curlErr;
        } elseif ($httpCode >= 200 && $httpCode < 300) {
            $sent = true;
            $decoded = json_decode((string)$resp, true);
            $providerMsgId = $decoded['id'] ?? $decoded['messageId'] ?? ('bsp_' . bin2hex(random_bytes(4)));
        } else {
            $errMsg = "Provider HTTP {$httpCode}";
        }
        }
    }

    $status = $sent ? 'sent' : 'failed';
    $db->prepare("INSERT INTO whatsapp_logs (id, institutionId, branchId, recipientName, recipientPhone, category, templateName, messageText, providerMessageId, status, error, triggeredBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
       ->execute([$logId, $institutionId, $branchId, $recipientName, $recipientPhone, $category, $templateName, $messageText, $providerMsgId, $status, $errMsg, $triggeredBy, $now]);

    if (!$sent) {
        logActivity('WhatsApp Delivery Failed', "Failed sending {$category} WhatsApp to {$recipientName} ({$recipientPhone}): {$errMsg}", 'notification_failure', $triggeredBy, '', $institutionId, $branchId);
    }

    return [
        'success' => $sent,
        'logId' => $logId,
        'status' => $status,
        'providerMessageId' => $providerMsgId,
        'error' => $errMsg
    ];
}

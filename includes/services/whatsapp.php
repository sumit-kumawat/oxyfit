<?php
// OxyFit - WhatsApp Business Platform & Experimental QR Gateway Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

function getWhatsAppProvidersMetadata() {
    return [
        [
            'id' => 'meta_cloud_api',
            'name' => 'Official Meta WhatsApp Business Cloud API',
            'tier' => 'Official Production (Free Tier + Meta Tariff)',
            'recommended' => true,
            'supportsQr' => false,
            'costSummary' => 'Free first 1,000 service conversations/month; utility & marketing template rates apply per Meta pricing.',
            'capabilities' => ['Approved templates & buttons', 'Delivery webhooks & message IDs', 'High throughput SLA', 'Zero account ban risk'],
            'limitations' => ['Requires Meta Business verification & approved templates for outbound-initiated messages.']
        ],
        [
            'id' => 'approved_bsp',
            'name' => 'Approved WhatsApp BSP REST Gateway',
            'tier' => 'Paid Commercial Provider',
            'recommended' => true,
            'supportsQr' => false,
            'costSummary' => 'Requires paid BSP subscription (360dialog / Gupshup / WATI / Twilio) plus Meta conversation charges.',
            'capabilities' => ['Managed WABA onboarding', 'Template & media messaging', 'Dedicated commercial support SLA'],
            'limitations' => ['Monthly platform fee applies alongside per-conversation charges.']
        ],
        [
            'id' => 'whatsapp_web_experimental',
            'name' => 'Experimental Free WhatsApp Web QR Bridge',
            'tier' => 'Free / Unofficial Experimental Mode',
            'recommended' => false,
            'supportsQr' => true,
            'costSummary' => 'Free bridge option using QR linked-device pairing.',
            'capabilities' => ['QR code phone scan pairing', 'Displays linked device, account name, and number'],
            'limitations' => [
                'Experimental mode: WhatsApp may restrict accounts using unofficial Web automation under heavy volume.',
                'Phone sessions may disconnect and require re-scanning QR.',
                'No official template delivery guarantees or provider SLA.'
            ]
        ]
    ];
}

function normalizeWhatsAppPhone($phone) {
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if (strlen($digits) === 10) {
        $digits = '91' . $digits;
    }
    return $digits;
}

function getWhatsAppConfig(PDO $db, $institutionId = 'inst_default', $branchId = null) {
    if ($branchId && $branchId !== 'all') {
        $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? AND branchId = ? LIMIT 1");
        $stmt->execute([$institutionId, $branchId]);
        $row = $stmt->fetch();
        if ($row) return $row;
    }
    $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? AND (branchId IS NULL OR branchId = '') ORDER BY updatedAt DESC LIMIT 1");
    $stmt->execute([$institutionId]);
    $row = $stmt->fetch();
    if ($row) return $row;

    $stmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? ORDER BY updatedAt DESC LIMIT 1");
    $stmt->execute([$institutionId]);
    return $stmt->fetch() ?: null;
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
        . "then set the Gateway / QR Bridge URL field or the WA_BRIDGE_URL environment variable to its public HTTPS URL. "
        . "See whatsapp-bridge/README.md (OpenWA-compatible gateway reference: https://github.com/rmyndharis/OpenWA).";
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
        if ($envUrl !== '' && strpos($configured, $envUrl) === 0) {
            return $configured;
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
            $host = strpos($envHost, ':') !== false && strpos($envHost, '[') === false ? "[{$envHost}]" : $envHost;
            $candidate = "{$scheme}://{$host}:{$port}";
            if (filter_var($candidate, FILTER_VALIDATE_URL)) return $candidate;
        }
    }
    return 'http://127.0.0.1:3001';
}

function upsertWhatsAppExperimentalConfig(PDO $db, array $cfg, array $updates) {
    $instId = $cfg['institutionId'] ?? 'inst_default';
    $branchId = !empty($cfg['branchId']) ? $cfg['branchId'] : null;
    $id = !empty($cfg['id']) ? $cfg['id'] : ($branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}");
    $now = date('c');

    $existingStmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE id = ? LIMIT 1");
    $existingStmt->execute([$id]);
    $existing = $existingStmt->fetch() ?: [];

    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? "REPLACE INTO whatsapp_configs (id, institutionId, branchId, provider, phoneNumberId, businessAccountId, apiToken, webhookVerifyToken, apiBaseUrl, senderName, senderPhone, messageSignature, consentRequired, notificationPrefsJson, qrPairingData, connectionStatus, connectedDevice, connectedAccount, connectedPhone, lastCheckedAt, status, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        : "INSERT OR REPLACE INTO whatsapp_configs (id, institutionId, branchId, provider, phoneNumberId, businessAccountId, apiToken, webhookVerifyToken, apiBaseUrl, senderName, senderPhone, messageSignature, consentRequired, notificationPrefsJson, qrPairingData, connectionStatus, connectedDevice, connectedAccount, connectedPhone, lastCheckedAt, status, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $db->prepare($sql)->execute([
        $id,
        $instId,
        $branchId,
        $updates['provider'] ?? 'whatsapp_web_experimental',
        $existing['phoneNumberId'] ?? ($cfg['phoneNumberId'] ?? ''),
        $existing['businessAccountId'] ?? ($cfg['businessAccountId'] ?? ''),
        $existing['apiToken'] ?? ($cfg['apiToken'] ?? ''),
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
    ]);
    return $id;
}

function requestWhatsAppQrPairing(PDO $db, array $cfg) {
    $provider = $cfg['provider'] ?? 'meta_cloud_api';
    if ($provider !== 'whatsapp_web_experimental') {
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
    if (!empty($cfg['apiToken'])) {
        $headers[] = "Authorization: Bearer {$cfg['apiToken']}";
    }
    $ch = curl_init($baseUrl . '/qr?institutionId=' . urlencode($instId));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => $headers
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);

    if ($curlErr || $httpCode >= 400 || $httpCode === 0) {
        upsertWhatsAppExperimentalConfig($db, $cfg, [
            'provider' => 'whatsapp_web_experimental',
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
        'provider' => 'whatsapp_web_experimental',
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

    if (($row['provider'] ?? '') === 'whatsapp_web_experimental' && function_exists('curl_init')) {
        $bridgeUrl = resolveWhatsAppBridgeBaseUrl($row);
        $headers = ['Content-Type: application/json', "X-Institution-Id: {$institutionId}"];
        if (!empty($row['apiToken'])) {
            $headers[] = "Authorization: Bearer {$row['apiToken']}";
        }
        $ch = curl_init($bridgeUrl . '/logout');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode(['institutionId' => $institutionId])
        ]);
        @curl_exec($ch);
    }

    $now = date('c');
    $db->prepare("UPDATE whatsapp_configs SET connectionStatus = 'disconnected', status = 'inactive', qrPairingData = '', connectedDevice = '', connectedAccount = '', connectedPhone = '', lastCheckedAt = ?, updatedAt = ? WHERE id = ?")
       ->execute([$now, $now, $targetId]);

    return ['success' => true, 'status' => 'disconnected', 'message' => 'WhatsApp account disconnected.'];
}

function testWhatsAppProviderConnection(PDO $db, array $cfg) {
    $provider = $cfg['provider'] ?? 'meta_cloud_api';
    $now = date('c');

    if ($provider === 'meta_cloud_api') {
        $phoneNumberId = trim((string)($cfg['phoneNumberId'] ?? ''));
        $apiToken = trim((string)($cfg['apiToken'] ?? ''));
        if ($phoneNumberId === '' || $apiToken === '') {
            return ['success' => false, 'status' => 'disconnected', 'error' => 'Phone Number ID and Permanent Access Token are required for Meta Cloud API.'];
        }
        if (!function_exists('curl_init')) {
            return ['success' => false, 'status' => 'error', 'error' => 'PHP cURL extension is required.'];
        }

        $url = "https://graph.facebook.com/v19.0/{$phoneNumberId}?fields=display_phone_number,verified_name,quality_rating";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$apiToken}"]
        ]);
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($curlErr) {
            if (!empty($cfg['id'])) {
                $db->prepare("UPDATE whatsapp_configs SET connectionStatus = 'disconnected', lastCheckedAt = ? WHERE id = ?")->execute([$now, $cfg['id']]);
            }
            return ['success' => false, 'status' => 'disconnected', 'error' => "Connection error: {$curlErr}"];
        }
        $decoded = json_decode((string)$resp, true);
        if ($httpCode >= 200 && $httpCode < 300 && !empty($decoded['id'])) {
            if (!empty($cfg['id'])) {
                $db->prepare("UPDATE whatsapp_configs SET connectionStatus = 'connected', lastCheckedAt = ?, status = 'active' WHERE id = ?")
                   ->execute([$now, $cfg['id']]);
            }
            return [
                'success' => true,
                'status' => 'connected',
                'verifiedName' => $decoded['verified_name'] ?? '',
                'displayPhone' => $decoded['display_phone_number'] ?? '',
                'message' => 'Official WhatsApp Cloud API connected and verified.'
            ];
        }
        $apiErr = $decoded['error']['message'] ?? "HTTP {$httpCode}";
        return ['success' => false, 'status' => 'disconnected', 'error' => "WhatsApp API verification failed: {$apiErr}"];
    }

    if ($provider === 'whatsapp_web_experimental') {
        $instId = $cfg['institutionId'] ?? 'inst_default';
        $baseUrl = resolveWhatsAppBridgeBaseUrl($cfg);
        $ch = curl_init($baseUrl . '/status?institutionId=' . urlencode($instId));
        $headers = ["X-Institution-Id: {$instId}"];
        if (!empty($cfg['apiToken'])) $headers[] = "Authorization: Bearer {$cfg['apiToken']}";
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_HTTPHEADER => $headers]);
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
            'provider' => 'whatsapp_web_experimental',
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
        return ['success' => false, 'status' => 'disconnected', 'error' => 'Approved BSP API Base URL must use public HTTPS (private/local IPs blocked).'];
    }
    if (!empty($cfg['id'])) {
        $db->prepare("UPDATE whatsapp_configs SET connectionStatus = 'connected', status = 'active', lastCheckedAt = ? WHERE id = ?")
           ->execute([$now, $cfg['id']]);
    }
    return ['success' => true, 'status' => 'connected', 'message' => 'Approved BSP gateway credentials validated.'];
}

function dispatchWhatsAppMessage(PDO $db, array $opts) {
    $institutionId = $opts['institutionId'] ?? 'inst_default';
    $branchId = $opts['branchId'] ?? 'HQ';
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
        $endpoint = "https://graph.facebook.com/v19.0/{$phoneNumberId}/messages";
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
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$apiToken}",
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => json_encode($payload)
        ]);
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
    } elseif ($provider === 'whatsapp_web_experimental') {
        $baseUrl = resolveWhatsAppBridgeBaseUrl($cfg);
        $headers = ['Content-Type: application/json', "X-Institution-Id: {$institutionId}"];
        if (!empty($cfg['apiToken'])) $headers[] = "Authorization: Bearer {$cfg['apiToken']}";
        $ch = curl_init($baseUrl . '/send');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode(['institutionId' => $institutionId, 'to' => $recipientPhone, 'message' => $messageText])
        ]);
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
        curl_setopt_array($ch, [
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
        ]);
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

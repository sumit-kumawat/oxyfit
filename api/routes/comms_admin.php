<?php
// Communications (SMTP, WhatsApp), Queues, Audit Logs, System Health & Backup Routes

require_once __DIR__ . '/../../includes/services/smtp.php';
require_once __DIR__ . '/../../includes/services/whatsapp.php';
require_once __DIR__ . '/../../includes/services/queue.php';
require_once __DIR__ . '/../../includes/services/notifications.php';
require_once __DIR__ . '/../../includes/services/workflows.php';

/**
 * Redact secret-like values in a backup export row. Handles both column names
 * (users.password, smtp_profiles.passwordEnc, whatsapp_configs.apiToken, ...)
 * and key/value config rows (config.key identifies the secret).
 */
function oxyfitRedactBackupRow(string $table, array $row): array {
    $pattern = '/(secret|passw|token|api[_-]?key|private[_-]?key|hmac|credential|encryption)/i';
    foreach ($row as $col => $val) {
        if (preg_match($pattern, (string)$col)) {
            if ($val !== null && $val !== '') $row[$col] = '[REDACTED]';
            continue;
        }
        if ($table === 'config' && (string)$col === 'value') {
            $cfgKey = (string)($row['key'] ?? '');
            if ($cfgKey !== '' && preg_match($pattern, $cfgKey) && $val !== null && $val !== '') {
                $row[$col] = '[REDACTED]';
            }
        }
    }
    return $row;
}

function handleCommsAdminRoutes($path, $method) {
    $db = getDB();

    // 1. SMTP Profiles CRUD & Connection Test
    if ($path === '/smtp-profiles') {
        if ($method === 'GET') {
            $user = requirePermission('settings', 'configure');
            $stmt = $db->prepare("SELECT id, institutionId, branchId, name, host, port, encryption, username, fromName, fromEmail, isDefault, status, lastTestedAt, lastTestStatus, createdAt FROM smtp_profiles WHERE institutionId = ? ORDER BY isDefault DESC, createdAt DESC");
            $stmt->execute([$user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'profiles' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('settings', 'configure');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $id = trim($body['id'] ?? '') ?: generateUuid('smtp');
            $host = trim($body['host'] ?? '');
            $username = trim($body['username'] ?? '');
            if ($host === '') jsonError('SMTP host is required.');

            // Preserve existing password & verify cross-tenant ownership before REPLACE INTO
            $existingPass = '';
            $chk = $db->prepare("SELECT institutionId, passwordEnc FROM smtp_profiles WHERE id = ?");
            $chk->execute([$id]);
            if ($chkRow = $chk->fetch()) {
                if ($chkRow['institutionId'] !== $instId && !isRootUser($user)) {
                    jsonError('403 Forbidden. Cross-tenant SMTP profile modification denied.', 403);
                }
                $existingPass = (string)($chkRow['passwordEnc'] ?? '');
            }
            $inputPass = is_scalar($body['password'] ?? null) ? trim((string)$body['password']) : '';
            if ($inputPass !== '' && $inputPass !== '••••••••' && $inputPass !== '********') {
                if (strlen($inputPass) > 200 || preg_match('/[\r\n]/', $inputPass)) jsonError('SMTP password is invalid.');
                $finalPass = oxyfitEncryptSecret($inputPass);
            } else {
                $finalPass = $existingPass;
            }

            if (!empty($body['isDefault'])) {
                $db->prepare("UPDATE smtp_profiles SET isDefault = 0 WHERE institutionId = ?")->execute([$instId]);
            }

            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO smtp_profiles (id, institutionId, branchId, name, host, port, encryption, username, passwordEnc, fromName, fromEmail, isDefault, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO smtp_profiles (id, institutionId, branchId, name, host, port, encryption, username, passwordEnc, fromName, fromEmail, isDefault, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

            $db->prepare($sql)->execute([
                $id, $instId,
                $body['branchId'] ?? null,
                trim($body['name'] ?? $host),
                $host,
                (int)($body['port'] ?? 587),
                strtolower(trim($body['encryption'] ?? 'tls')),
                $username,
                $finalPass,
                trim($body['fromName'] ?? 'OxyFit'),
                trim($body['fromEmail'] ?? $username),
                !empty($body['isDefault']) ? 1 : 0,
                $body['status'] ?? 'active',
                date('c')
            ]);
            logAudit('communications', 'smtp_profile_saved', 'smtp_profile', $id, "Saved SMTP profile '{$host}'.", [], $user);
            jsonResponse(['success' => true, 'id' => $id, 'message' => 'SMTP profile saved successfully.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('settings', 'configure');
            $id = trim($_GET['id'] ?? '');
            $db->prepare("DELETE FROM smtp_profiles WHERE id = ? AND institutionId = ?")->execute([$id, $user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'message' => 'SMTP profile deleted.']);
        }
    }

    if ($path === '/admin/test-email' && $method === 'POST') {
        $user = requirePermission('settings', 'configure');
        $body = getJsonBody();
        $testEmail = trim($body['testEmail'] ?? $body['fromEmail'] ?? $user['email'] ?? '');
        if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            jsonError('Valid test recipient email address is required.');
        }

        $host = trim((string)($body['host'] ?? ''));
        if ($host === '' || strlen($host) > 253 || !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host)) {
            jsonError('Valid SMTP host is required.');
        }
        // SSRF guard: reject loopback/private/link-local/metadata resolutions and DNS-rebinding style hosts.
        if (!isSafeExternalHttpUrl('https://' . $host, true)) {
            jsonError('SMTP host must resolve to a public internet address (private, loopback or local hosts are blocked).', 400);
        }
        $port = (int)($body['port'] ?? 587);
        if (!in_array($port, [25, 465, 587, 2525, 2465], true)) {
            jsonError('SMTP port must be one of 25, 465, 587, 2525 or 2465.');
        }
        $encryption = strtolower(trim((string)($body['encryption'] ?? 'tls')));
        if (!in_array($encryption, ['tls', 'ssl', 'none', ''], true)) jsonError('Invalid SMTP encryption.');
        $fromEmailRaw = trim((string)($body['fromEmail'] ?? $body['username'] ?? ''));
        if ($fromEmailRaw !== '' && preg_match('/[\r\n<>]/', $fromEmailRaw)) jsonError('Invalid sender email address.');
        $testPass = is_scalar($body['password'] ?? null) ? (string)$body['password'] : '';
        if ($testPass === '••••••••' || $testPass === '********') $testPass = '';
        $profile = [
            'id' => 'test',
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption === 'none' ? '' : $encryption,
            'username' => trim((string)($body['username'] ?? '')),
            'passwordEnc' => oxyfitEncryptSecret($testPass),
            'fromName' => trim((string)($body['fromName'] ?? 'OxyFit')),
            'fromEmail' => $fromEmailRaw
        ];

        try {
            $html = renderBrandedEmailHtml('SMTP Connection Test', 'System Diagnostics', $user['name'], '<p>Your SMTP configuration is verified and working properly.</p>');
            sendViaSmtpSocket($profile, $testEmail, $user['name'], 'OxyFit - SMTP Test Verification', $html);
            logAudit('communications', 'smtp_test_success', 'smtp', $profile['host'], "SMTP test succeeded to {$testEmail}.", [], $user);
            jsonResponse(['success' => true, 'message' => "SMTP connection verified! Test email delivered to {$testEmail}."]);
        } catch (Throwable $e) {
            error_log('[OxyFit] SMTP test failed for host ' . $profile['host'] . ': ' . $e->getMessage());
            logAudit('communications', 'smtp_test_failed', 'smtp', $profile['host'], "SMTP test failed for host {$profile['host']}.", [], $user);
            jsonError('SMTP connection failed. Please verify the host, port, encryption, username and password, then try again.', 400);
        }
    }

    // 2. Email Templates
    if ($path === '/email-templates') {
        if ($method === 'GET') {
            $user = requirePermission('communications', 'view');
            $stmt = $db->prepare("SELECT * FROM email_templates WHERE institutionId = ? ORDER BY name ASC");
            $stmt->execute([$user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'templates' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('communications', 'manage');
            $body = getJsonBody();
            $code = trim($body['code'] ?? '');
            $name = trim($body['name'] ?? '');
            $subject = trim($body['subject'] ?? '');
            $bodyHtml = (string)($body['bodyHtml'] ?? '');
            if ($code === '' || $subject === '') jsonError('Template code and subject are required.');

            $instId = $user['institutionId'] ?? 'inst_default';
            $cleanCode = preg_replace('/[^a-z0-9_]/', '_', strtolower($code));
            $id = trim($body['id'] ?? '') ?: ("tmpl_{$instId}_{$cleanCode}");
            $chkTmplOwner = $db->prepare("SELECT institutionId FROM email_templates WHERE id = ? LIMIT 1");
            $chkTmplOwner->execute([$id]);
            $tmplOwner = $chkTmplOwner->fetchColumn();
            if ($tmplOwner && $tmplOwner !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant email template modification denied.', 403);
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO email_templates (id, institutionId, code, name, subject, bodyHtml, isActive, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO email_templates (id, institutionId, code, name, subject, bodyHtml, isActive, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $db->prepare($sql)->execute([
                $id, $instId, $code, $name ?: $code, $subject, $bodyHtml,
                isset($body['isActive']) ? ($body['isActive'] ? 1 : 0) : 1,
                date('c')
            ]);
            jsonResponse(['success' => true, 'message' => 'Email template saved.']);
        }
    }

    // 3. Send Email, Logs, Retry & Clear
    if ($path === '/send-email' && $method === 'POST') {
        $user = requirePermission('communications', 'create');
        $body = getJsonBody();
        $res = dispatchAutomatedEmail([
            'institutionId' => $user['institutionId'] ?? 'inst_default',
            'branchId' => $user['activeBranchId'] === 'all' ? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : $user['activeBranchId'],
            'category' => $body['category'] ?? 'general_notice',
            'targetEmail' => $body['to'] ?? ($body['targetEmail'] ?? ''),
            'targetName' => $body['targetName'] ?? 'Athlete',
            'subject' => $body['subject'] ?? ($body['customSubject'] ?? 'Notice - OxyFit'),
            'subtitle' => $body['subtitle'] ?? 'Official Portal Notification',
            'contentHtml' => $body['message'] ?? ($body['contentHtml'] ?? ($body['customBody'] ?? '')),
            'triggeredBy' => "Staff ({$user['username']})",
            'profileId' => $body['profileId'] ?? null
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/emails/logs' && $method === 'GET') {
        $user = requirePermission('communications', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $stmt = $db->prepare("SELECT *, targetEmail AS recipientEmail, targetName AS recipientName FROM email_logs WHERE {$where} ORDER BY timestamp DESC LIMIT 200");
        $stmt->execute($params);
        $logs = $stmt->fetchAll();

        $total = count($logs);
        $sent = 0;
        $failed = 0;
        $pending = 0;
        foreach ($logs as $l) {
            if ($l['status'] === 'sent') $sent++;
            elseif ($l['status'] === 'failed') $failed++;
            else $pending++;
        }
        jsonResponse([
            'success' => true,
            'logs' => $logs,
            'stats' => ['total' => $total, 'sent' => $sent, 'failed' => $failed, 'pending' => $pending]
        ]);
    }

    if ($path === '/emails/retry' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $body = getJsonBody();
        $logId = trim($body['logId'] ?? '');
        $stmt = $db->prepare("SELECT * FROM email_logs WHERE id = ? AND institutionId = ?");
        $stmt->execute([$logId, $user['institutionId'] ?? 'inst_default']);
        $log = $stmt->fetch();
        if (!$log) jsonError('Email log entry not found.', 404);

        $res = dispatchAutomatedEmail([
            'logId' => $log['id'],
            'institutionId' => $log['institutionId'],
            'branchId' => $log['branchId'],
            'profileId' => $log['profileId'],
            'category' => $log['category'],
            'targetEmail' => $log['targetEmail'],
            'targetName' => $log['targetName'],
            'subject' => $log['subject'],
            'subtitle' => $log['subtitle'],
            'contentHtml' => $log['contentHtml'],
            'triggeredBy' => "Retry ({$user['username']})"
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/emails/clear-logs' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $instId = $user['institutionId'] ?? 'inst_default';
        if (isRootUser($user) && (($_GET['institutionId'] ?? '') === 'all')) {
            $db->exec("DELETE FROM email_logs");
        } else {
            $db->prepare("DELETE FROM email_logs WHERE institutionId = ?")->execute([$instId]);
        }
        logAudit('communications', 'email_logs_cleared', 'email_logs', $instId, 'Cleared email delivery logs.', [], $user);
        jsonResponse(['success' => true, 'message' => 'Email logs cleared.']);
    }

    // 4. WhatsApp Business Platform & Experimental QR Configuration, Testing, Messaging & Logs
    if ($path === '/whatsapp/providers-info' && $method === 'GET') {
        $user = requirePermission('communications', 'view');
        jsonResponse(['success' => true, 'providers' => getWhatsAppProvidersMetadata()]);
    }

    if ($path === '/whatsapp/config') {
        if ($method === 'GET') {
            $user = requirePermission('communications', 'view');
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = $_GET['branch'] ?? null;
            $cfg = getWhatsAppConfig($db, $instId, $branchId);
            if ($cfg) {
                // Never return plaintext WhatsApp secrets to any caller; saves preserve
                // the stored token when the masked placeholder or blank is submitted.
                $cfg['apiToken'] = !empty($cfg['apiToken']) ? '••••••••' : '';
                if (!empty($cfg['webhookVerifyToken'])) $cfg['webhookVerifyToken'] = '••••••••';
            }
            jsonResponse(['success' => true, 'config' => $cfg, 'providers' => getWhatsAppProvidersMetadata()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('communications', 'configure');
            $body = getJsonBody();
            $provider = trim((string)($body['provider'] ?? 'meta_cloud_api'));
            $instId = (isSuperAdminRole($user['role']) && !empty($body['institutionId'])) ? trim($body['institutionId']) : ($user['institutionId'] ?? 'inst_default');
            $branchId = trim($body['branchId'] ?? '') ?: null;
            $id = trim($body['id'] ?? '') ?: ($branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}");
            $apiBaseUrl = trim((string)($body['apiBaseUrl'] ?? ''));

            $existing = $db->prepare("SELECT * FROM whatsapp_configs WHERE id = ?");
            $existing->execute([$id]);
            $exWa = $existing->fetch() ?: [];
            if (!empty($exWa['institutionId']) && $exWa['institutionId'] !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant WhatsApp configuration denied.', 403);
            }
            // A blank base URL keeps the previously saved one (the QR bridge URL is often set once and then hidden).
            if ($apiBaseUrl === '' && $provider !== 'meta_cloud_api') {
                $apiBaseUrl = trim((string)($exWa['apiBaseUrl'] ?? ''));
            }
            if (function_exists('normalizeWhatsAppProviderId')) {
                $provider = normalizeWhatsAppProviderId($provider);
                $body['provider'] = $provider;
            }
            if ($apiBaseUrl !== '' && in_array($provider, ['whatsapp_web_qr', 'whatsapp_web_experimental'], true) && !isValidWhatsAppBridgeUrl($apiBaseUrl)) {
                jsonError('WhatsApp Web QR Bridge URL must be a loopback http:// URL (local bridge on this server) or a public HTTPS endpoint (private/local IPs denied).', 400);
            }
            if ($apiBaseUrl !== '' && $provider === 'meta_cloud_api' && !isSafeExternalHttpUrl($apiBaseUrl, true) && $apiBaseUrl !== '') {
                // Meta Graph API base is optional; if provided must be public HTTPS
                if (!preg_match('#^https://graph\.facebook\.com#i', $apiBaseUrl) && !isSafeExternalHttpUrl($apiBaseUrl, true)) {
                    jsonError('Meta Cloud API Base URL must be a valid public HTTPS endpoint.', 400);
                }
            }
            $oldToken = (string)($exWa['apiToken'] ?? '');
            $inToken = trim((string)($body['apiToken'] ?? ''));
            $finalToken = ($inToken !== '' && $inToken !== '••••••••')
                ? oxyfitEncryptSecret($inToken)
                : $oldToken;
            $oldWebhookToken = (string)($exWa['webhookVerifyToken'] ?? '');
            $inWebhookToken = trim((string)($body['webhookVerifyToken'] ?? ''));
            $finalWebhookToken = ($inWebhookToken !== '' && $inWebhookToken !== '••••••••')
                ? $inWebhookToken
                : $oldWebhookToken;

            $now = date('c');
            $rowValues = [
                $instId, $branchId,
                $provider,
                trim($body['phoneNumberId'] ?? ''),
                trim($body['businessAccountId'] ?? ''),
                $finalToken,
                $finalWebhookToken,
                $apiBaseUrl,
                trim($body['senderName'] ?? ''),
                trim($body['senderPhone'] ?? ''),
                trim($body['messageSignature'] ?? ''),
                isset($body['consentRequired']) ? (!empty($body['consentRequired']) ? 1 : 0) : 1,
                json_encode($body['notificationPrefs'] ?? []),
                trim($body['qrPairingData'] ?? ''),
                // Preserve live linked-session status unless the client explicitly clears/overrides it.
                (isset($body['connectionStatus']) && trim((string)$body['connectionStatus']) !== '')
                    ? trim((string)$body['connectionStatus'])
                    : (string)($exWa['connectionStatus'] ?? 'configured'),
                (string)($exWa['connectedDevice'] ?? ''),
                (string)($exWa['connectedAccount'] ?? ''),
                (string)($exWa['connectedPhone'] ?? ''),
                (string)($exWa['lastCheckedAt'] ?? ''),
                $body['status'] ?? 'active',
                $now
            ];
            if (!empty($exWa)) {
                $rowValues[] = $id;
                $rowValues[] = $instId;
                $db->prepare("UPDATE whatsapp_configs SET institutionId = ?, branchId = ?, provider = ?, phoneNumberId = ?, businessAccountId = ?, apiToken = ?, webhookVerifyToken = ?, apiBaseUrl = ?, senderName = ?, senderPhone = ?, messageSignature = ?, consentRequired = ?, notificationPrefsJson = ?, qrPairingData = ?, connectionStatus = ?, connectedDevice = ?, connectedAccount = ?, connectedPhone = ?, lastCheckedAt = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute($rowValues);
            } else {
                array_unshift($rowValues, $id);
                $db->prepare("INSERT INTO whatsapp_configs (id, institutionId, branchId, provider, phoneNumberId, businessAccountId, apiToken, webhookVerifyToken, apiBaseUrl, senderName, senderPhone, messageSignature, consentRequired, notificationPrefsJson, qrPairingData, connectionStatus, connectedDevice, connectedAccount, connectedPhone, lastCheckedAt, status, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute($rowValues);
            }

            logAudit('communications', 'whatsapp_config_saved', 'whatsapp_config', $id, 'Saved WhatsApp configuration.', ['provider' => $body['provider'] ?? 'meta_cloud_api'], $user);
            jsonResponse(['success' => true, 'id' => $id, 'message' => 'WhatsApp configuration saved successfully.']);
        }
    }

    if ($path === '/whatsapp/qr' && $method === 'POST') {
        $user = requirePermission('communications', 'configure');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($body['branchId'] ?? '')) ?: null;
        $cfg = getWhatsAppConfig($db, $instId, $branchId) ?: [];
        // Whitelist user-editable fields; ownership/id/provider always come from the server-side config.
        $allowedBody = ['apiBaseUrl', 'senderName', 'senderPhone', 'messageSignature', 'phoneNumberId', 'businessAccountId', 'apiToken', 'webhookVerifyToken', 'consentRequired'];
        $filteredBody = array_intersect_key($body, array_flip($allowedBody));
        $merged = array_merge($cfg, array_filter($filteredBody, fn($v) => $v !== '' && $v !== '••••••••'));
        $merged['institutionId'] = $instId;
        $merged['branchId'] = $branchId;
        $merged['provider'] = 'whatsapp_web_qr';
        if (empty($merged['id']) || (isset($cfg['institutionId']) && $cfg['institutionId'] !== $instId)) {
            $merged['id'] = $branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}";
        }
        $requestedBase = trim((string)($merged['apiBaseUrl'] ?? ''));
        if ($requestedBase !== '' && !isValidWhatsAppBridgeUrl($requestedBase)) {
            jsonError('WhatsApp Web QR Bridge URL must be a loopback http:// URL (local bridge on this server) or a public HTTPS endpoint (private/local IPs denied).', 400);
        }
        $res = requestWhatsAppQrPairing($db, $merged);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/whatsapp/qr/status' && $method === 'GET') {
        $user = requirePermission('communications', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $cfg = getWhatsAppConfig($db, $instId, $_GET['branch'] ?? null) ?: ['institutionId' => $instId, 'provider' => 'whatsapp_web_qr'];
        $cfg['provider'] = 'whatsapp_web_qr';
        $res = testWhatsAppProviderConnection($db, $cfg);
        jsonResponse($res, 200);
    }

    if ($path === '/whatsapp/disconnect' && $method === 'POST') {
        $user = requirePermission('communications', 'configure');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $all = !empty($body['all']);
        $res = $all ? disconnectAllWhatsAppDevices($db, $instId) : disconnectWhatsAppAccount($db, $instId, $body['id'] ?? null);
        if (!empty($res['success'])) {
            logAudit('communications', $all ? 'whatsapp_logout_all' : 'whatsapp_disconnected', 'whatsapp_config', $body['id'] ?? $instId, $all ? 'Logged out all linked WhatsApp devices.' : 'Disconnected WhatsApp account.', [], $user);
        }
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/whatsapp/test' && $method === 'POST') {
        $user = requirePermission('communications', 'configure');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim((string)($body['branchId'] ?? '')) ?: null;
        $cfg = getWhatsAppConfig($db, $instId, $branchId) ?: [];
        // Whitelist mutable provider fields; never allow body to override id/institutionId/branchId.
        $allowedBody = ['provider', 'phoneNumberId', 'businessAccountId', 'apiBaseUrl', 'apiToken', 'webhookVerifyToken', 'senderName', 'senderPhone', 'messageSignature', 'consentRequired'];
        $filteredBody = array_intersect_key($body, array_flip($allowedBody));
        $merged = array_merge($cfg, array_filter($filteredBody, fn($v) => $v !== '' && $v !== '••••••••'));
        $merged['institutionId'] = $instId;
        $merged['branchId'] = $branchId;
        if (empty($merged['id']) || (isset($cfg['institutionId']) && $cfg['institutionId'] !== $instId)) {
            $merged['id'] = $branchId ? "wa_{$instId}_{$branchId}" : "wa_{$instId}";
        }
        if (function_exists('normalizeWhatsAppProviderId')) {
            $merged['provider'] = normalizeWhatsAppProviderId($merged['provider'] ?? 'meta_cloud_api');
        }
        if (!in_array((string)($merged['provider'] ?? 'meta_cloud_api'), ['meta_cloud_api', 'whatsapp_web_qr', 'whatsapp_web_experimental'], true)) {
            jsonError('Unsupported WhatsApp provider. Use Meta Cloud API or WhatsApp Web QR.', 400);
        }
        $res = testWhatsAppProviderConnection($db, $merged);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/whatsapp/send' && $method === 'POST') {
        $user = requirePermission('communications', 'create');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = $body['branchId'] ?? ($user['activeBranchId'] === 'all' ? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : $user['activeBranchId']);

        $res = dispatchWhatsAppMessage($db, [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'recipientName' => $body['recipientName'] ?? 'Athlete',
            'recipientPhone' => $body['recipientPhone'] ?? '',
            'category' => $body['category'] ?? 'general',
            'templateName' => $body['templateName'] ?? '',
            'messageText' => $body['messageText'] ?? '',
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/whatsapp/bulk' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $body = getJsonBody();
        $messageText = trim($body['messageText'] ?? '');
        $branch = trim($body['branchId'] ?? 'all');
        if ($messageText === '') jsonError('Message text is required.');

        $params = [];
        $where = buildScopeWhere($user, '', $params, $branch);
        $stmt = $db->prepare("SELECT name, phone, branchId FROM students WHERE {$where} AND accountStatus = 'active'");
        $stmt->execute($params);
        $queued = 0;
        foreach ($stmt->fetchAll() as $st) {
            $phone = normalizeWhatsAppPhone($st['phone'] ?? '');
            if (strlen($phone) >= 10) {
                enqueueJob($db, 'whatsapp', [
                    'institutionId' => $user['institutionId'] ?? 'inst_default',
                    'branchId' => $st['branchId'],
                    'recipientName' => $st['name'],
                    'recipientPhone' => $phone,
                    'category' => 'bulk_notice',
                    'messageText' => str_replace('{name}', $st['name'], $messageText),
                    'triggeredBy' => $user['username']
                ], $user['institutionId'] ?? 'inst_default', $st['branchId']);
                $queued++;
            }
        }
        logAudit('communications', 'whatsapp_bulk_queued', 'whatsapp', $branch, "Queued bulk WhatsApp broadcast to {$queued} athletes.", [], $user);
        jsonResponse(['success' => true, 'queued' => $queued, 'message' => "Queued WhatsApp message for {$queued} active students."]);
    }

    if ($path === '/whatsapp/logs' && $method === 'GET') {
        $user = requirePermission('communications', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $stmt = $db->prepare("SELECT * FROM whatsapp_logs WHERE {$where} ORDER BY createdAt DESC LIMIT 200");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'logs' => $stmt->fetchAll()]);
    }

    // 4.5 Dynamic Multi-Channel Message Templates (WhatsApp & Email)
    if ($path === '/message-templates') {
        if ($method === 'GET') {
            $user = requirePermission('communications', 'view');
            $instId = $user['institutionId'] ?? 'inst_default';
            $stmt = $db->prepare("SELECT * FROM message_templates WHERE institutionId = ? ORDER BY name ASC");
            $stmt->execute([$instId]);
            $rows = $stmt->fetchAll();
            if (empty($rows) && $instId !== 'inst_default') {
                $rows = $db->query("SELECT * FROM message_templates WHERE institutionId = 'inst_default' ORDER BY name ASC")->fetchAll();
            }
            jsonResponse(['success' => true, 'templates' => $rows]);
        }
        if ($method === 'POST') {
            $user = requirePermission('communications', 'manage');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $code = preg_replace('/[^a-z0-9_]/', '_', strtolower(trim($body['code'] ?? '')));
            $name = trim($body['name'] ?? '');
            $subject = trim($body['subject'] ?? '');
            $waText = trim($body['whatsappBodyText'] ?? '');
            if ($code === '' || $name === '' || $waText === '') {
                jsonError('Template code, name, and WhatsApp message body are required.');
            }
            $id = "mt_{$instId}_{$code}";
            $vars = json_encode(['studentName', 'parentName', 'branchName', 'institutionName', 'applicationNumber', 'paymentAmount', 'outstandingBalance', 'attendanceDate', 'examDetails', 'receiptLink']);
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? "REPLACE INTO message_templates (id, institutionId, code, name, channel, whatsappTemplateName, subject, emailBodyHtml, whatsappBodyText, variablesJson, isActive, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                : "INSERT OR REPLACE INTO message_templates (id, institutionId, code, name, channel, whatsappTemplateName, subject, emailBodyHtml, whatsappBodyText, variablesJson, isActive, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $db->prepare($sql)->execute([
                $id, $instId, $code, $name,
                $body['channel'] ?? 'both',
                trim($body['whatsappTemplateName'] ?? $code),
                $subject ?: $name,
                (string)($body['emailBodyHtml'] ?? ('<p>' . nl2br(htmlspecialchars($waText)) . '</p>')),
                $waText,
                $vars,
                isset($body['isActive']) ? (!empty($body['isActive']) ? 1 : 0) : 1,
                $user['username'],
                date('c')
            ]);
            logAudit('communications', 'template_saved', 'message_template', $id, "Saved dynamic template '{$name}' ({$code}).", [], $user);
            jsonResponse(['success' => true, 'id' => $id, 'message' => "Template '{$name}' saved."]);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('communications', 'manage');
            $id = trim($_GET['id'] ?? '');
            $db->prepare("DELETE FROM message_templates WHERE id = ? AND institutionId = ?")->execute([$id, $user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'message' => 'Template deleted.']);
        }
    }

    // 4.6 Centralised Notification Management (Tracking, Filtering, Read State, Bulk & Individual Dispatch, Retries)
    if ($path === '/notifications' && $method === 'GET') {
        $user = requirePermission('communications', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        if (!empty($_GET['status']) && $_GET['status'] !== 'all') {
            $st = trim((string)$_GET['status']);
            if ($st === 'sent') $where .= " AND (whatsappStatus = 'sent' OR emailStatus = 'sent')";
            elseif ($st === 'failed') $where .= " AND (whatsappStatus = 'failed' OR emailStatus = 'failed')";
            elseif ($st === 'pending') $where .= " AND whatsappStatus = 'pending'";
        }
        if (!empty($_GET['channel']) && $_GET['channel'] !== 'all') {
            $where .= " AND channel = ?";
            $params[] = trim((string)$_GET['channel']);
        }
        if (!empty($_GET['eventCode']) && $_GET['eventCode'] !== 'all') {
            $where .= " AND eventCode = ?";
            $params[] = trim((string)$_GET['eventCode']);
        }
        if (!empty($_GET['unreadOnly'])) {
            $where .= " AND COALESCE(isRead, 0) = 0";
        }
        $stmt = $db->prepare("SELECT * FROM notifications WHERE {$where} ORDER BY createdAt DESC LIMIT 300");
        $stmt->execute($params);
        $list = $stmt->fetchAll();
        $stats = ['total' => count($list), 'sent' => 0, 'failed' => 0, 'pending' => 0, 'unread' => 0];
        foreach ($list as $n) {
            if ($n['whatsappStatus'] === 'sent' || $n['emailStatus'] === 'sent') $stats['sent']++;
            elseif ($n['whatsappStatus'] === 'failed' || $n['emailStatus'] === 'failed') $stats['failed']++;
            else $stats['pending']++;
            if (empty($n['isRead'])) $stats['unread']++;
        }
        jsonResponse(['success' => true, 'notifications' => $list, 'stats' => $stats]);
    }

    if ($path === '/notifications/mark-read' && $method === 'POST') {
        // Notification read state is shared tenant-wide (the notifications table has no per-user column),
        // so only roles with communications:view may mutate it.
        $user = requirePermission('communications', 'view');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $now = date('c');
        if (!empty($body['markAll'])) {
            $db->prepare("UPDATE notifications SET isRead = 1, readAt = ? WHERE institutionId = ?")->execute([$now, $instId]);
            $db->prepare("UPDATE activity_logs SET isRead = 1 WHERE institutionId = ?" . visibleActivityWhere($user))->execute([$instId]);
            jsonResponse(['success' => true, 'message' => 'All notifications marked as read.']);
        }
        $id = trim((string)($body['id'] ?? ''));
        $isRead = isset($body['isRead']) ? (!empty($body['isRead']) ? 1 : 0) : 1;
        if ($id === '') jsonError('Notification ID is required.');
        $db->prepare("UPDATE notifications SET isRead = ?, readAt = ? WHERE id = ? AND institutionId = ?")
           ->execute([$isRead, $isRead ? $now : null, $id, $instId]);
        jsonResponse(['success' => true, 'isRead' => (bool)$isRead]);
    }

    if ($path === '/notifications/send' && $method === 'POST') {
        $user = requirePermission('communications', 'create');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branchId = trim($body['branchId'] ?? ($user['activeBranchId'] === 'all' ? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)) : $user['activeBranchId']));

        $recipientName = trim((string)($body['recipientName'] ?? 'Recipient'));
        $recipientPhone = trim((string)($body['recipientPhone'] ?? ''));
        $recipientEmail = trim((string)($body['recipientEmail'] ?? ''));
        $vars = is_array($body['variables'] ?? null) ? $body['variables'] : [];

        // Auto-enrich from database when individual studentId or userId is supplied
        if (!empty($body['studentId'])) {
            $sStmt = $db->prepare("SELECT * FROM students WHERE (id = ? OR studentId = ?) AND institutionId = ? LIMIT 1");
            $sStmt->execute([trim($body['studentId']), trim($body['studentId']), $instId]);
            $st = $sStmt->fetch();
            if (!$st) jsonError('Student record not found in this tenant.', 404);
            assertBranchAccess($user, $st['branchId'], $st['institutionId']);
            $branchId = $st['branchId'] ?: $branchId;
            $recipientName = $st['name'];
            if ($recipientPhone === '') $recipientPhone = (string)($st['phone'] ?? '');
            if ($recipientEmail === '') $recipientEmail = (string)($st['email'] ?? '');
            $vars = array_merge([
                'studentName' => $st['name'],
                'parentName' => $st['parentName'] ?: $st['name'],
                'applicationNumber' => $st['admissionRef'] ?: $st['studentId'],
                'outstandingBalance' => '₹' . number_format((float)($st['dueAmount'] ?? $st['monthlyFee'] ?? 0), 2),
                'attendanceDate' => date('Y-m-d')
            ], $vars);
        } elseif (!empty($body['userId'])) {
            if (!isSuperAdminRole($user['role'])) {
                jsonError('403 Forbidden. Sending direct notifications to portal users is not available for your account.', 403);
            }
            $uStmt = $db->prepare("SELECT id, institutionId, branchId, username, name, phone, email, role FROM users WHERE id = ? LIMIT 1");
            $uStmt->execute([trim($body['userId'])]);
            $tu = $uStmt->fetch();
            if (!$tu) jsonError('User record not found.', 404);
            if (isProtectedPrivilegedAccount($tu)) {
                jsonError('Administrator accounts are exempt from user-management notifications.', 403);
            }
            $instId = $tu['institutionId'] ?: $instId;
            $branchId = $tu['branchId'] ?: $branchId;
            $recipientName = $tu['name'];
            if ($recipientPhone === '') $recipientPhone = (string)($tu['phone'] ?? '');
            if ($recipientEmail === '') $recipientEmail = (string)($tu['email'] ?? '');
            $vars = array_merge(['studentName' => $tu['name'], 'parentName' => $tu['name']], $vars);
        }

        if (!empty($body['messageText']) && empty($vars['examDetails'])) {
            $vars['examDetails'] = (string)$body['messageText'];
        }

        $res = dispatchCentralNotification($db, [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'eventCode' => $body['eventCode'] ?? ($body['templateCode'] ?? 'announcement'),
            'recipientType' => !empty($body['userId']) ? 'staff' : ($body['recipientType'] ?? 'student'),
            'recipientName' => $recipientName,
            'recipientPhone' => $recipientPhone,
            'recipientEmail' => $recipientEmail,
            'channel' => $body['channel'] ?? 'both',
            'templateCode' => $body['templateCode'] ?? 'announcement',
            'subject' => $body['subject'] ?? null,
            'messageText' => $body['messageText'] ?? null,
            'variables' => $vars,
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    if ($path === '/notifications/bulk' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';
        $branch = trim((string)($body['branchId'] ?? 'all'));
        $audience = trim((string)($body['audience'] ?? 'all_students')); // all_students | fee_defaulters | exam_candidates | selected_students
        $channel = trim((string)($body['channel'] ?? 'both'));
        $templateCode = trim((string)($body['templateCode'] ?? 'announcement'));
        $subject = trim((string)($body['subject'] ?? ''));
        $messageText = trim((string)($body['messageText'] ?? ''));
        if ($messageText === '' && $templateCode === 'announcement') {
            jsonError('Notification message text is required.');
        }

        $targets = [];
        $params = [];
        if ($audience === 'exam_candidates') {
            $where = buildScopeWhere($user, '', $params, $branch, 'dojoBranch');
            $stmt = $db->prepare("SELECT be.studentId, be.candidateName AS name, be.dojoBranch AS branchId, be.targetBelt, s.phone, s.email, s.parentName FROM belt_exams be LEFT JOIN students s ON s.studentId = be.studentId AND s.institutionId = be.institutionId WHERE " . str_replace('dojoBranch', 'be.dojoBranch', str_replace('institutionId', 'be.institutionId', $where)) . " AND be.status = 'pending' LIMIT 300");
            $stmt->execute($params);
            $targets = $stmt->fetchAll();
        } else {
            $where = buildScopeWhere($user, '', $params, $branch);
            $sql = "SELECT id, studentId, name, parentName, phone, email, branchId, dueAmount, monthlyFee FROM students WHERE {$where} AND accountStatus = 'active'";
            if ($audience === 'fee_defaulters') {
                $sql .= " AND (COALESCE(dueAmount, 0) > 0 OR feeStatus IN ('overdue', 'pending'))";
            } elseif ($audience === 'selected_students' && !empty($body['studentIds']) && is_array($body['studentIds'])) {
                $ids = array_values(array_filter(array_map('strval', $body['studentIds'])));
                if (empty($ids)) jsonError('No students selected.');
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $sql .= " AND (id IN ({$ph}) OR studentId IN ({$ph}))";
                foreach ($ids as $sid) $params[] = $sid;
                foreach ($ids as $sid) $params[] = $sid;
            }
            $sql .= " LIMIT 500";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $targets = $stmt->fetchAll();
        }

        $dispatched = 0;
        $delivered = 0;
        $failedCount = 0;
        foreach ($targets as $t) {
            $dispatched++;
            $res = dispatchCentralNotification($db, [
                'institutionId' => $instId,
                'branchId' => $t['branchId'] ?: ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)),
                'eventCode' => $body['eventCode'] ?? $templateCode,
                'recipientType' => 'student',
                'recipientName' => $t['name'] ?? 'Student',
                'recipientPhone' => $t['phone'] ?? '',
                'recipientEmail' => $t['email'] ?? '',
                'channel' => $channel,
                'templateCode' => $templateCode,
                'subject' => $subject ?: null,
                'messageText' => $messageText ?: null,
                'variables' => [
                    'studentName' => $t['name'] ?? '',
                    'parentName' => $t['parentName'] ?? ($t['name'] ?? ''),
                    'outstandingBalance' => '₹' . number_format((float)($t['dueAmount'] ?? $t['monthlyFee'] ?? 0), 2),
                    'examDetails' => $messageText ?: ($t['targetBelt'] ?? ''),
                    'attendanceDate' => date('Y-m-d')
                ],
                'triggeredBy' => $user['username']
            ]);
            if (!empty($res['success'])) $delivered++;
            else $failedCount++;
        }

        logAudit('communications', 'bulk_notification_sent', 'notifications', $branch, "Bulk notification ({$audience}): {$dispatched} processed, {$delivered} delivered, {$failedCount} failed.", ['audience' => $audience, 'channel' => $channel], $user);
        jsonResponse([
            'success' => $dispatched > 0 && ($delivered > 0 || $failedCount === 0),
            'dispatched' => $dispatched,
            'delivered' => $delivered,
            'failed' => $failedCount,
            'message' => "Processed {$dispatched} recipient(s): {$delivered} delivered, {$failedCount} failed."
        ]);
    }

    if ($path === '/notifications/retry' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $body = getJsonBody();
        $res = retryNotificationById($db, trim($body['id'] ?? ''), $user['institutionId'] ?? 'inst_default');
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    // 4.7 Workflow Automation & Execution History
    if ($path === '/workflows') {
        if ($method === 'GET') {
            $user = requirePermission('workflows', 'view');
            $instId = $user['institutionId'] ?? 'inst_default';
            $wfStmt = $db->prepare("SELECT * FROM automation_workflows WHERE institutionId = ? ORDER BY createdAt DESC");
            $wfStmt->execute([$instId]);
            $logStmt = $db->prepare("SELECT * FROM workflow_execution_logs WHERE institutionId = ? ORDER BY executedAt DESC LIMIT 200");
            $logStmt->execute([$instId]);
            jsonResponse(['success' => true, 'workflows' => $wfStmt->fetchAll(), 'executionLogs' => $logStmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('workflows', 'configure');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $id = trim($body['id'] ?? '') ?: generateUuid('wf');
            $chkWf = $db->prepare("SELECT institutionId FROM automation_workflows WHERE id = ? LIMIT 1");
            $chkWf->execute([$id]);
            $wfOwner = $chkWf->fetchColumn();
            if ($wfOwner && $wfOwner !== $instId) {
                if (!isRootUser($user)) {
                    jsonError('403 Forbidden. Cross-tenant workflow modification denied.', 403);
                }
                // Root editing another tenant's workflow keeps original ownership.
                $instId = (string)$wfOwner;
            }
            $name = oxyfitSafeText($body['name'] ?? '', 150);
            $triggerEvent = oxyfitSafeText($body['triggerEvent'] ?? '', 100);
            if ($name === '' || $triggerEvent === '') jsonError('Workflow name and trigger event are required.');
            $branchId = trim((string)($body['branchId'] ?? 'all')) ?: 'all';
            if ($branchId === 'all') {
                if (getScopedBranchIds($user) !== null) {
                    jsonError('403 Forbidden. You can only create workflows for your assigned branch.', 403);
                }
            } else {
                $bChk = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
                $bChk->execute([$instId, $branchId, $branchId]);
                if (!$bChk->fetchColumn()) {
                    jsonError('Selected branch is invalid for this institution.', 400);
                }
                assertBranchAccess($user, $branchId, $instId);
            }
            $now = date('c');
            $params = [
                $branchId, $name,
                oxyfitSafeText($body['category'] ?? 'custom', 60) ?: 'custom',
                $triggerEvent,
                trim((string)($body['scheduleCron'] ?? 'immediate')) ?: 'immediate',
                max(0, (int)($body['delayMinutes'] ?? 0)),
                max(0, (int)($body['offsetDays'] ?? 0)),
                trim((string)($body['templateCode'] ?? $triggerEvent)) ?: $triggerEvent,
                in_array((string)($body['channel'] ?? 'both'), ['whatsapp', 'email', 'both', 'inapp'], true) ? (string)$body['channel'] : 'both',
                in_array((string)($body['targetAudience'] ?? 'parent'), ['parent', 'student', 'staff', 'all'], true) ? (string)$body['targetAudience'] : 'parent',
                isset($body['isActive']) ? (!empty($body['isActive']) ? 1 : 0) : 1,
                max(1, min(10, (int)($body['maxRetries'] ?? 3))),
                $now
            ];
            if ($wfOwner) {
                // Explicit update preserves original createdAt / createdBy / ownership.
                $params[] = $id;
                $params[] = $instId;
                $db->prepare("UPDATE automation_workflows SET branchId = ?, name = ?, category = ?, triggerEvent = ?, scheduleCron = ?, delayMinutes = ?, offsetDays = ?, templateCode = ?, channel = ?, targetAudience = ?, isActive = ?, maxRetries = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute($params);
            } else {
                array_unshift($params, $id, $instId);
                $params[] = $user['username'];
                $params[] = $now;
                $db->prepare("INSERT INTO automation_workflows (id, institutionId, branchId, name, category, triggerEvent, scheduleCron, delayMinutes, offsetDays, templateCode, channel, targetAudience, isActive, maxRetries, createdBy, createdAt, updatedAt) VALUES (?, ?" . str_repeat(', ?', 15) . ")")->execute($params);
            }
            logAudit('workflows', 'workflow_saved', 'automation_workflow', $id, "Saved automation workflow '{$name}' ({$triggerEvent}).", [], $user);
            jsonResponse(['success' => true, 'id' => $id, 'message' => "Workflow '{$name}' saved."]);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('workflows', 'delete');
            $id = trim($_GET['id'] ?? '');
            $db->prepare("DELETE FROM automation_workflows WHERE id = ? AND institutionId = ?")->execute([$id, $user['institutionId'] ?? 'inst_default']);
            jsonResponse(['success' => true, 'message' => 'Workflow deleted.']);
        }
    }

    if ($path === '/workflows/run' && $method === 'POST') {
        $user = requirePermission('workflows', 'manage');
        // Global workflow/job runners touch every tenant; only root may run them cross-tenant.
        if (!isRootUser($user)) {
            jsonError('403 Forbidden. You do not have permission to trigger the global workflow and job runner.', 403);
        }
        $res = runScheduledWorkflows($db);
        $qRes = processPendingJobs($db, 25);
        logAudit('workflows', 'workflows_executed', 'automation_workflow', '', "Ran scheduled workflows: {$res['scheduledExecuted']} triggered, {$qRes['succeeded']} queued jobs succeeded.", $res, $user);
        jsonResponse(['success' => true, 'scheduledExecuted' => $res['scheduledExecuted'], 'jobsProcessed' => $qRes['processed'], 'message' => "Executed {$res['scheduledExecuted']} scheduled workflow(s) and {$qRes['processed']} queued job(s)."]);
    }

    // 5. Centralised Activity, Audit & 14-Tab System Logs Hub
    if ($path === '/logs/mark-all-read' && $method === 'POST') {
        // Mark-read mutates the tenant activity feed / notification read flags; align with the
        // communications module so management roles that can open the activity-log modal are allowed.
        $user = requirePermission('communications', 'view');
        $instId = $user['institutionId'] ?? 'inst_default';
        $db->prepare("UPDATE activity_logs SET isRead = 1 WHERE institutionId = ?" . visibleActivityWhere($user))->execute([$instId]);
        $db->prepare("UPDATE notifications SET isRead = 1, readAt = ? WHERE institutionId = ?")->execute([date('c'), $instId]);
        jsonResponse(['success' => true, 'message' => 'All system notifications and activity logs marked as read.']);
    }

    if ($path === '/logs/clear' && $method === 'POST') {
        $user = requirePermission('communications', 'manage');
        $body = getJsonBody();
        $reqInst = trim((string)($body['institutionId'] ?? ($_GET['institutionId'] ?? '')));
        $instId = $user['institutionId'] ?? 'inst_default';
        $cleared = 0;
        $purgeAudit = !empty($body['purgeAudit']) || !empty($body['includeAudit']);

        // Ordinary users may clear operational logs for their tenant; audit_logs are ROOT-only.
        if (isRootUser($user) && ($reqInst === 'all' || $reqInst === '')) {
            // Deep system-wide purge: every log/audit/delivery table, no per-institution filter.
            $tables = ['activity_logs', 'email_logs', 'whatsapp_logs', 'notifications'];
            if ($purgeAudit) {
                $tables[] = 'audit_logs';
            }
            foreach ($tables as $table) {
                $db->prepare("DELETE FROM {$table}")->execute();
                $cleared++;
            }
            logAudit('audit_logs', 'all_logs_cleared', 'system', 'all', "Permanently purged system logs across " . implode(', ', $tables) . " (deep clean).", ['tables' => $tables, 'purgeAudit' => $purgeAudit], $user);
            jsonResponse(['success' => true, 'cleared' => $cleared, 'message' => 'System logs permanently purged' . ($purgeAudit ? ' (including audit trail).' : ' (audit trail retained).')]);
        } else {
            $targetInst = isRootUser($user) && $reqInst !== '' ? $reqInst : $instId;
            $instWhere = " WHERE institutionId = ?";
            $stmt = $db->prepare("DELETE FROM activity_logs{$instWhere}");
            $stmt->execute([$targetInst]);
            $cleared += $stmt->rowCount();
            foreach (['email_logs', 'whatsapp_logs', 'notifications'] as $table) {
                $stmt = $db->prepare("DELETE FROM {$table} WHERE institutionId = ?");
                $stmt->execute([$targetInst]);
                $cleared += $stmt->rowCount();
            }
            // Audit logs are immutable/compliance-sensitive and may only be purged by root.
            if (isRootUser($user) && $purgeAudit) {
                $stmt = $db->prepare("DELETE FROM audit_logs WHERE institutionId = ?");
                $stmt->execute([$targetInst]);
                $cleared += $stmt->rowCount();
            }
            logAudit('audit_logs', 'institution_logs_cleared', 'system', $targetInst, "Permanently purged operational logs for institution {$targetInst}.", ['purgeAudit' => $purgeAudit && isRootUser($user)], $user, $targetInst);
            jsonResponse(['success' => true, 'cleared' => $cleared, 'message' => "Logs for the target institution permanently purged ({$cleared} log entries removed)."]);
        }
    }

    if ($path === '/audit-logs' && $method === 'GET') {
        $user = requirePermission('audit_logs', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all') . visibleLogsWhere($user);
        if (!empty($_GET['module']) && $_GET['module'] !== 'all') {
            $where .= " AND module = ?";
            $params[] = $_GET['module'];
        }
        $stmt = $db->prepare("SELECT * FROM audit_logs WHERE {$where} ORDER BY createdAt DESC LIMIT 300");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'auditLogs' => $stmt->fetchAll()]);
    }

    if (($path === '/system-logs' || $path === '/system-logs/export') && $method === 'GET') {
        $user = requirePermission('audit_logs', 'view');
        $isExport = ($path === '/system-logs/export');
        if ($isExport) {
            requirePermission('audit_logs', 'export');
        }
        $allowedTabs = [
            'overview', 'email_logs', 'whatsapp_logs', 'notification_logs', 'background_jobs',
            'user_activity', 'auth_login', 'student_activity', 'staff_activity', 'application_logs',
            'financial_transactions', 'system_events', 'config_changes', 'security_access'
        ];
        $tab = strtolower(trim((string)($_GET['tab'] ?? 'overview')));
        if (!in_array($tab, $allowedTabs, true)) {
            $tab = 'overview';
        }
        $tabSlug = preg_replace('/[^a-z0-9_]/', '', $tab);
        $branch = trim((string)($_GET['branch'] ?? 'all'));
        $reqInst = trim((string)($_GET['institutionId'] ?? ''));
        $effectiveUser = $user;
        if (isRootUser($user) && $reqInst !== '' && $reqInst !== 'all') {
            $effectiveUser['institutionId'] = $reqInst;
        }
        $useAllTenants = isRootUser($user) && ($reqInst === 'all');

        $q = strtolower(trim((string)($_GET['q'] ?? '')));
        $filterUser = strtolower(trim((string)($_GET['user'] ?? '')));
        $filterStatus = strtolower(trim((string)($_GET['status'] ?? 'all')));
        $dateFrom = trim((string)($_GET['dateFrom'] ?? ''));
        $dateTo = trim((string)($_GET['dateTo'] ?? ''));

        $normalizeAuditStatus = function ($action) {
            $a = strtolower((string)$action);
            if (strpos($a, 'failed') !== false || strpos($a, 'blocked') !== false || strpos($a, 'denied') !== false || strpos($a, 'rejected') !== false) return 'failed';
            return 'success';
        };

        $buildBaseScope = function ($alias, &$p, $branchCol = 'branchId') use ($effectiveUser, $useAllTenants, $branch) {
            if ($useAllTenants) {
                if ($branch !== '' && $branch !== 'all' && $branchCol) {
                    $p[] = $branch;
                    return "{$branchCol} = ?";
                }
                return "1=1";
            }
            return buildScopeWhere($effectiveUser, $alias, $p, $branch, $branchCol, 'institutionId');
        };

        $rows = [];
        $overviewCounts = [];

        if ($tab === 'overview') {
            $p = [];
            $w = $buildBaseScope('', $p) . visibleLogsWhere($user);
            $stmt = $db->prepare("SELECT module, action, COUNT(*) AS cnt FROM audit_logs WHERE {$w} GROUP BY module, action");
            $stmt->execute($p);
            $totalAudit = 0;
            $failedAudit = 0;
            foreach ($stmt->fetchAll() as $r) {
                $totalAudit += (int)$r['cnt'];
                if ($normalizeAuditStatus($r['action']) === 'failed') $failedAudit += (int)$r['cnt'];
            }
            $overviewCounts['auditTotal'] = $totalAudit;
            $overviewCounts['auditFailed'] = $failedAudit;

            $ep = [];
            $ew = $buildBaseScope('', $ep);
            $eStmt = $db->prepare("SELECT COUNT(*) FROM email_logs WHERE {$ew}");
            $eStmt->execute($ep);
            $overviewCounts['emails'] = (int)$eStmt->fetchColumn();

            $wp = [];
            $ww = $buildBaseScope('', $wp);
            $wStmt = $db->prepare("SELECT COUNT(*) FROM whatsapp_logs WHERE {$ww}");
            $wStmt->execute($wp);
            $overviewCounts['whatsapp'] = (int)$wStmt->fetchColumn();

            $np = [];
            $nw = $buildBaseScope('', $np);
            $nStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE {$nw}");
            $nStmt->execute($np);
            $overviewCounts['notifications'] = (int)$nStmt->fetchColumn();

            $jp = [];
            $jw = $buildBaseScope('', $jp);
            $jStmt = $db->prepare("SELECT COUNT(*) FROM job_queue WHERE {$jw}");
            $jStmt->execute($jp);
            $overviewCounts['jobs'] = (int)$jStmt->fetchColumn();
        }

        if ($tab === 'email_logs') {
            $p = [];
            $w = $buildBaseScope('', $p);
            $stmt = $db->prepare("SELECT * FROM email_logs WHERE {$w} ORDER BY timestamp DESC LIMIT 400");
            $stmt->execute($p);
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    'id' => $r['id'], 'timestamp' => $r['timestamp'], 'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'], 'actor' => $r['triggeredBy'] ?: 'system',
                    'actorRole' => 'system', 'category' => 'email:' . ($r['category'] ?? 'notice'),
                    'summary' => ($r['subject'] ?? '') . ' → ' . ($r['targetEmail'] ?? ''),
                    'status' => strtolower($r['status'] ?? 'pending') === 'sent' ? 'success' : strtolower($r['status'] ?? 'pending'),
                    'details' => $r['error'] ?: 'SMTP Delivery Status: ' . ($r['status'] ?? ''), 'ipAddress' => '-'
                ];
            }
        } elseif ($tab === 'whatsapp_logs') {
            $p = [];
            $w = $buildBaseScope('', $p);
            $stmt = $db->prepare("SELECT * FROM whatsapp_logs WHERE {$w} ORDER BY createdAt DESC LIMIT 400");
            $stmt->execute($p);
            foreach ($stmt->fetchAll() as $r) {
                $rows[] = [
                    'id' => $r['id'], 'timestamp' => $r['createdAt'], 'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'], 'actor' => $r['triggeredBy'] ?: 'system',
                    'actorRole' => 'system', 'category' => 'whatsapp:' . ($r['category'] ?? 'msg'),
                    'summary' => ($r['recipientName'] ?? '') . ' (' . ($r['recipientPhone'] ?? '') . ') — ' . substr((string)($r['messageText'] ?? ''), 0, 100),
                    'status' => strtolower($r['status'] ?? 'pending') === 'sent' ? 'success' : strtolower($r['status'] ?? 'pending'),
                    'details' => $r['error'] ?: ($r['messageText'] ?? ''), 'ipAddress' => '-'
                ];
            }
        } elseif ($tab === 'notification_logs') {
            $p = [];
            $w = $buildBaseScope('', $p);
            $stmt = $db->prepare("SELECT * FROM notifications WHERE {$w} ORDER BY createdAt DESC LIMIT 400");
            $stmt->execute($p);
            foreach ($stmt->fetchAll() as $r) {
                $st = ($r['whatsappStatus'] === 'sent' || $r['emailStatus'] === 'sent') ? 'success' : (($r['whatsappStatus'] === 'failed' || $r['emailStatus'] === 'failed') ? 'failed' : 'pending');
                $rows[] = [
                    'id' => $r['id'], 'timestamp' => $r['createdAt'], 'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'], 'actor' => $r['channel'] ?? 'both',
                    'actorRole' => $r['recipientType'] ?? 'student', 'category' => 'notification:' . ($r['eventCode'] ?? ''),
                    'summary' => ($r['recipientName'] ?? '') . ' (WA: ' . ($r['whatsappStatus'] ?? '') . ' / Email: ' . ($r['emailStatus'] ?? '') . ')',
                    'status' => $st,
                    'details' => $r['lastError'] ?: ($r['messageText'] ?? ''), 'ipAddress' => '-'
                ];
            }
        } elseif ($tab === 'background_jobs') {
            $p = [];
            $w = $buildBaseScope('', $p);
            $stmt = $db->prepare("SELECT * FROM job_queue WHERE {$w} ORDER BY createdAt DESC LIMIT 200");
            $stmt->execute($p);
            foreach ($stmt->fetchAll() as $r) {
                $st = $r['status'] === 'completed' ? 'success' : ($r['status'] === 'failed' ? 'failed' : 'pending');
                $rows[] = [
                    'id' => $r['id'], 'timestamp' => $r['createdAt'], 'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'], 'actor' => 'queue_worker', 'actorRole' => 'system',
                    'category' => 'job:' . ($r['jobType'] ?? ''),
                    'summary' => "Job {$r['id']} ({$r['attempts']}/{$r['maxAttempts']} attempts)",
                    'status' => $st, 'details' => $r['lastError'] ?: ($r['payloadJson'] ?? ''), 'ipAddress' => '-'
                ];
            }
            $wp = [];
            $ww = $buildBaseScope('', $wp);
            $wStmt = $db->prepare("SELECT * FROM workflow_execution_logs WHERE {$ww} ORDER BY executedAt DESC LIMIT 200");
            $wStmt->execute($wp);
            foreach ($wStmt->fetchAll() as $r) {
                $rows[] = [
                    'id' => $r['id'], 'timestamp' => $r['executedAt'], 'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'], 'actor' => 'workflow_engine', 'actorRole' => 'system',
                    'category' => 'workflow:' . ($r['triggerEvent'] ?? ''),
                    'summary' => $r['details'] ?: $r['triggerEvent'],
                    'status' => $r['status'] === 'executed' ? 'success' : ($r['status'] === 'failed' ? 'failed' : 'pending'),
                    'details' => "Workflow {$r['workflowId']} • Key: {$r['targetKey']}", 'ipAddress' => '-'
                ];
            }
        } else {
            $p = [];
            $w = $buildBaseScope('', $p) . visibleLogsWhere($user);
            $tabModuleFilter = [
                'user_activity' => "module IN ('users','rbac','staff','exports')",
                'auth_login' => "module = 'auth'",
                'student_activity' => "module IN ('students','attendance','idcards')",
                'staff_activity' => "(module IN ('users','staff') OR entityType = 'staff_attendance' OR action LIKE '%staff%')",
                'application_logs' => "module IN ('admissions','applications','exams','belt_exams')",
                'financial_transactions' => "module IN ('financials','expenses','ledger','payments','payroll','reports')",
                'system_events' => "module IN ('system','workflows')",
                'config_changes' => "module IN ('settings','config','branches','institutions','rbac')",
                'security_access' => "action IN ('login_failed','login_blocked','permission_denied','password_changed','login_success','logout','permission_toggled','role_permission_toggled')"
            ];
            if (isset($tabModuleFilter[$tab])) {
                $w .= " AND " . $tabModuleFilter[$tab];
            }
            $stmt = $db->prepare("SELECT * FROM audit_logs WHERE {$w} ORDER BY createdAt DESC LIMIT 500");
            $stmt->execute($p);
            foreach ($stmt->fetchAll() as $r) {
                $detailsDecoded = json_decode((string)($r['detailsJson'] ?? ''), true);
                $statusFromRow = strtolower(trim((string)($r['status'] ?? '')));
                if ($statusFromRow === '' && is_array($detailsDecoded)) {
                    $statusFromRow = strtolower(trim((string)($detailsDecoded['status'] ?? '')));
                }
                if ($statusFromRow === '') {
                    $statusFromRow = $normalizeAuditStatus($r['action'] ?? '');
                }
                $actorLabel = trim((string)($r['actorUsername'] ?? ''));
                if ($actorLabel === '') {
                    $actorLabel = 'system';
                }
                $actorName = trim((string)($r['actorName'] ?? ''));
                if ($actorName === '' && is_array($detailsDecoded)) {
                    $actorName = trim((string)(($detailsDecoded['actorSnapshot']['name'] ?? '')));
                }
                $rows[] = [
                    'id' => $r['id'],
                    'timestamp' => $r['createdAt'],
                    'timezone' => $r['timezone'] ?? ($detailsDecoded['timezone'] ?? date_default_timezone_get()),
                    'institutionId' => $r['institutionId'],
                    'branchId' => $r['branchId'],
                    'actorUserId' => $r['actorUserId'] ?? ($detailsDecoded['actorSnapshot']['userId'] ?? null),
                    'actor' => $actorLabel,
                    'actorUsername' => $actorLabel,
                    'actorName' => $actorName,
                    'actorDisplay' => $actorName !== '' ? ($actorName . ' (@' . $actorLabel . ')') : ('@' . $actorLabel),
                    'actorRole' => $r['actorRole'] ?: 'system',
                    'category' => ($r['module'] ?? '') . ':' . ($r['action'] ?? ''),
                    'module' => $r['module'] ?? '',
                    'action' => $r['action'] ?? '',
                    'entityType' => $r['entityType'] ?? '',
                    'entityId' => $r['entityId'] ?? '',
                    'summary' => $r['summary'] ?? '',
                    'status' => $statusFromRow,
                    'details' => $r['detailsJson'] ?: '{}',
                    'ipAddress' => $r['ipAddress'] ?: '-',
                    'userAgent' => $r['userAgent'] ?? '',
                ];
            }
            if ($tab === 'system_events' || $tab === 'overview') {
                $ap = [];
                $aw = $buildBaseScope('', $ap) . visibleActivityWhere($user);
                $aStmt = $db->prepare("SELECT * FROM activity_logs WHERE {$aw} ORDER BY id DESC LIMIT 100");
                $aStmt->execute($ap);
                foreach ($aStmt->fetchAll() as $a) {
                    $rows[] = [
                        'id' => 'act_' . $a['id'], 'timestamp' => $a['timestamp'], 'institutionId' => $a['institutionId'],
                        'branchId' => $a['branchId'], 'actor' => $a['user'] ?: 'system',
                        'actorRole' => 'activity', 'category' => 'activity:' . ($a['type'] ?? 'system'),
                        'summary' => ($a['title'] ?? '') . ' — ' . ($a['subtitle'] ?? ''),
                        'status' => ($a['type'] === 'notification_failure') ? 'failed' : 'success',
                        'details' => $a['action'] ?: '{}', 'ipAddress' => '-'
                    ];
                }
            }
        }

        // Apply unified filter controls
        $filtered = array_values(array_filter($rows, function ($item) use ($q, $filterUser, $filterStatus, $dateFrom, $dateTo) {
            if ($filterStatus !== 'all' && ($item['status'] ?? '') !== $filterStatus) return false;
            if ($filterUser !== '' && $filterUser !== 'all' && strpos(strtolower((string)($item['actor'] ?? '')), $filterUser) === false) return false;
            if ($q !== '') {
                $haystack = strtolower(($item['summary'] ?? '') . ' ' . ($item['actor'] ?? '') . ' ' . ($item['category'] ?? '') . ' ' . ($item['details'] ?? ''));
                if (strpos($haystack, $q) === false) return false;
            }
            $tsStr = substr((string)($item['timestamp'] ?? ''), 0, 10);
            if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tsStr) && $tsStr < $dateFrom) return false;
            if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tsStr) && $tsStr > $dateTo) return false;
            return true;
        }));

        if ($isExport) {
            $format = strtolower(trim((string)($_GET['format'] ?? 'csv')));
            $headers = ['Timestamp', 'Institution', 'Branch', 'Actor', 'Category', 'Status', 'Summary', 'IP Address'];
            $exportRows = array_map(fn($r) => [
                $r['timestamp'], $r['institutionId'], $r['branchId'], $r['actor'],
                $r['category'], strtoupper($r['status']), $r['summary'], $r['ipAddress']
            ], $filtered);
            logAudit('exports', 'system_logs_exported', 'system_logs', $tab, "Exported system logs tab '{$tab}' ({$format}).", ['count' => count($exportRows)], $user);
            $exportBase = "OXYFIT_SystemLogs_{$tabSlug}_" . date('Y-m-d');
            if ($format === 'excel' || $format === 'xls') {
                outputExcelDownload("{$exportBase}.xls", ucfirst($tab), $headers, $exportRows);
            } elseif ($format === 'pdf') {
                $pdf = generateSimpleReportPdf("System & Audit Logs ({$tab})", "Generated: " . date('Y-m-d H:i'), ['Total Matching Events: ' . count($exportRows)], array_slice($headers, 0, 7), array_map(fn($r) => array_slice($r, 0, 7), $exportRows));
                header('Content-Type: application/pdf');
                header("Content-Disposition: attachment; filename=\"{$exportBase}.pdf\"");
                echo $pdf;
                exit;
            } else {
                outputCsvDownload("{$exportBase}.csv", $headers, $exportRows);
            }
        }

        $retDays = 90;
        try {
            $rc = $db->query("SELECT `value` FROM config WHERE `key` = 'log_retention_days'")->fetchColumn();
            if ($rc) $retDays = max(7, (int)$rc);
        } catch (Throwable $e) {}

        jsonResponse([
            'success' => true,
            'tab' => $tab,
            'logs' => array_slice($filtered, 0, 300),
            'total' => count($filtered),
            'overview' => $overviewCounts,
            'retentionDays' => $retDays
        ]);
    }

    if ($path === '/system-logs/retention' && $method === 'POST') {
        $user = requirePermission('audit_logs', 'view');
        $canManageRetention = isRootUser($user)
            || isTenantAdmin($user['role'] ?? '')
            || hasPermission($user, 'audit_logs', 'manage');
        if (!$canManageRetention) {
            jsonError("403 Forbidden. Missing permission 'audit_logs:manage'.", 403);
        }
        $body = getJsonBody();
        $days = max(7, min(3650, (int)($body['retentionDays'] ?? 90)));
        $cutoff = date('c', time() - ($days * 86400));
        $instId = (isRootUser($user) && !empty($body['institutionId'])) ? trim($body['institutionId']) : ($user['institutionId'] ?? 'inst_default');

        if (isRootUser($user)) {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
            $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('log_retention_days', ?)")->execute([(string)$days]);
        }

        $pruned = 0;
        if (!empty($body['pruneNow'])) {
            foreach (['email_logs' => 'timestamp', 'whatsapp_logs' => 'createdAt', 'notifications' => 'createdAt'] as $tbl => $col) {
                $stmt = $db->prepare("DELETE FROM {$tbl} WHERE institutionId = ? AND {$col} < ?");
                $stmt->execute([$instId, $cutoff]);
                $pruned += $stmt->rowCount();
            }
        }

        logAudit('audit_logs', 'retention_policy_updated', 'system_logs', $instId, "Configured log retention to {$days} days (pruned {$pruned} expired delivery logs).", ['days' => $days, 'pruned' => $pruned], $user);
        jsonResponse(['success' => true, 'retentionDays' => $days, 'pruned' => $pruned, 'message' => "Retention set to {$days} days" . ($pruned > 0 ? " ({$pruned} expired delivery logs removed)." : '.')]);
    }

    // 6. Background Job Queue Monitoring & Runner
    if ($path === '/admin/jobs' && $method === 'GET') {
        $user = requireAuth(['admin', 'global_manager']);
        $stmt = $db->prepare("SELECT * FROM job_queue WHERE institutionId = ? ORDER BY createdAt DESC LIMIT 200");
        $stmt->execute([$user['institutionId'] ?? 'inst_default']);
        $jobs = $stmt->fetchAll();

        $counts = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($jobs as $j) {
            if (isset($counts[$j['status']])) $counts[$j['status']]++;
        }
        jsonResponse(['success' => true, 'jobs' => $jobs, 'stats' => $counts]);
    }

    if ($path === '/admin/jobs/run' && $method === 'POST') {
        $user = requirePermission('workflows', 'manage');
        if (!isRootUser($user)) {
            jsonError('403 Forbidden. You do not have permission to trigger the global job queue runner.', 403);
        }
        $res = processPendingJobs($db, 25);
        logAudit('system', 'job_queue_run', 'job_queue', '', "Manually triggered queue run: {$res['succeeded']}/{$res['processed']} succeeded.", $res, $user);
        jsonResponse(array_merge(['success' => true], $res));
    }

    if ($path === '/admin/jobs/retry' && $method === 'POST') {
        $user = requirePermission('workflows', 'manage');
        if (!isRootUser($user)) {
            jsonError('403 Forbidden. You do not have permission to trigger the global job queue runner.', 403);
        }
        $body = getJsonBody();
        $id = trim($body['id'] ?? '');
        $db->prepare("UPDATE job_queue SET status = 'pending', runAt = ?, lastError = NULL WHERE id = ? AND institutionId = ?")
           ->execute([date('c'), $id, $user['institutionId'] ?? 'inst_default']);
        $res = processPendingJobs($db, 5);
        jsonResponse(array_merge(['success' => true], $res));
    }

    // 7. System Health & Database Backup
    if ($path === '/admin/system-health' && $method === 'GET') {
        $user = requireAuth(['root', 'admin', 'global_manager']);
        $driver = getDbDriverName();
        $isRoot = isRootUser($user);
        $instId = $user['institutionId'] ?? 'inst_default';
        $tables = ['institutions', 'branches', 'users', 'students', 'attendance', 'staff_attendance', 'financials', 'expenses', 'financial_ledger', 'pending_admissions', 'belt_exams', 'application_forms', 'email_logs', 'whatsapp_logs', 'job_queue', 'audit_logs'];
        $counts = [];
        foreach ($tables as $t) {
            try {
                if ($isRoot) {
                    $counts[$t] = (int)$db->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
                } elseif ($t === 'institutions') {
                    $counts[$t] = 1;
                } elseif ($t === 'users') {
                    $st = $db->prepare("SELECT COUNT(*) FROM users WHERE institutionId = ?" . nonRootUsersWhere($user));
                    $st->execute([$instId]);
                    $counts[$t] = (int)$st->fetchColumn();
                } elseif ($t === 'audit_logs') {
                    $st = $db->prepare("SELECT COUNT(*) FROM audit_logs WHERE institutionId = ?" . visibleLogsWhere($user));
                    $st->execute([$instId]);
                    $counts[$t] = (int)$st->fetchColumn();
                } else {
                    $st = $db->prepare("SELECT COUNT(*) FROM {$t} WHERE institutionId = ?");
                    $st->execute([$instId]);
                    $counts[$t] = (int)$st->fetchColumn();
                }
            } catch (Throwable $e) {
                $counts[$t] = -1;
            }
        }
        $diskFree = @disk_free_space(__DIR__);
        $diskTotal = @disk_total_space(__DIR__);

        jsonResponse([
            'success' => true,
            'health' => [
                'status' => 'healthy',
                'phpVersion' => PHP_VERSION,
                'appVersion' => APP_VERSION,
                'buildId' => SERVER_BUILD_ID,
                'dbDriver' => $driver,
                'extensions' => [
                    'pdo_mysql' => extension_loaded('pdo_mysql'),
                    'pdo_sqlite' => extension_loaded('pdo_sqlite'),
                    'openssl' => extension_loaded('openssl'),
                    'curl' => extension_loaded('curl'),
                    'mbstring' => extension_loaded('mbstring'),
                    'gd' => extension_loaded('gd')
                ],
                'diskFreeMB' => $diskFree ? round($diskFree / 1048576, 1) : null,
                'diskTotalMB' => $diskTotal ? round($diskTotal / 1048576, 1) : null,
                'tableCounts' => $counts,
                'serverTime' => date('c')
            ]
        ]);
    }

    if ($path === '/admin/backup' && $method === 'GET') {
        $user = requireRoot();
        $format = strtolower(trim((string)($_GET['format'] ?? 'json')));
        $tables = ['config', 'institutions', 'branches', 'users', 'user_branches', 'students', 'attendance', 'staff_attendance', 'financials', 'vendors', 'expenses', 'staff_salaries', 'financial_ledger', 'application_forms', 'custom_applications', 'pending_admissions', 'belt_exams', 'smtp_profiles', 'email_templates', 'whatsapp_configs', 'message_templates', 'notifications', 'automation_workflows', 'workflow_execution_logs', 'training_schedules', 'support_tickets', 'support_ticket_events', 'rbac_policies', 'version_history', 'audit_logs'];

        logAudit('system', 'database_backup_downloaded', 'database', 'full_' . $format, "Downloaded full database export ({$format}).", [], $user);

        if ($format === 'sql') {
            $sqlOut = "-- OxyFit Full Platform SQL Export\n-- Exported: " . date('c') . "\n-- Version: " . APP_VERSION . "\n\n";
            $driver = getDbDriverName();
            foreach ($tables as $t) {
                try {
                    if ($driver === 'sqlite') {
                        $ddl = $db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name=" . $db->quote($t))->fetchColumn();
                        if ($ddl) $sqlOut .= "-- Table: {$t}\n{$ddl};\n";
                    }
                    $rows = $db->query("SELECT * FROM {$t}")->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($rows as $row) {
                        $row = oxyfitRedactBackupRow($t, $row);
                        $cols = array_map(fn($c) => '`' . str_replace('`', '', $c) . '`', array_keys($row));
                        $vals = array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), array_values($row));
                        $sqlOut .= "INSERT INTO `{$t}` (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n";
                    }
                    $sqlOut .= "\n";
                } catch (Throwable $e) {}
            }
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="OXYFIT_Full_Database_' . date('Y-m-d_His') . '.sql"');
            echo $sqlOut;
            exit;
        }

        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="OXYFIT_Full_Database_' . date('Y-m-d_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($tables as $t) {
                try {
                    $rows = $db->query("SELECT * FROM {$t}")->fetchAll(PDO::FETCH_ASSOC);
                    fputcsv($out, ["=== TABLE: {$t} (" . count($rows) . " rows) ==="], ',', '"', '');
                    if (!empty($rows)) {
                        fputcsv($out, array_keys($rows[0]), ',', '"', '');
                        foreach ($rows as $r) {
                            $r = oxyfitRedactBackupRow($t, $r);
                            fputcsv($out, array_map(fn($v) => sanitizeCsvCell($v), array_values($r)), ',', '"', '');
                        }
                    }
                    fputcsv($out, [], ',', '"', '');
                } catch (Throwable $e) {}
            }
            fclose($out);
            exit;
        }

        $dump = [
            'exportedAt' => date('c'),
            'appVersion' => APP_VERSION,
            'dbDriver' => getDbDriverName(),
            'exportedBy' => $user['username'],
            'tables' => []
        ];
        foreach ($tables as $t) {
            try {
                $rows = $db->query("SELECT * FROM {$t}")->fetchAll();
                foreach ($rows as &$r) {
                    if (is_array($r)) $r = oxyfitRedactBackupRow($t, $r);
                }
                unset($r);
                $dump['tables'][$t] = $rows;
            } catch (Throwable $e) {}
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="OXYFIT_Backup_' . date('Y-m-d_His') . '.json"');
        echo json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 7b. ROOT Security Policy + optional MFA management
    if ($path === '/admin/security-policy') {
        $user = requireRoot();
        if ($method === 'GET') {
            $policy = getPasswordPolicy($db);
            $uStmt = $db->prepare("SELECT mfaEnabled, mfaEnabledAt, failedLoginCount, lockedUntil FROM users WHERE id = ? LIMIT 1");
            $uStmt->execute([$user['id']]);
            $rootSec = $uStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            jsonResponse([
                'success' => true,
                'policy' => $policy,
                'rootMfa' => [
                    'enabled' => !empty($rootSec['mfaEnabled']),
                    'enabledAt' => $rootSec['mfaEnabledAt'] ?? null,
                ],
                'defaults' => oxyfitDefaultPasswordPolicy(),
            ]);
        }
        if ($method === 'POST') {
            $body = getJsonBody();
            requireRootStepUp($body);
            $saved = savePasswordPolicy($db, $body['policy'] ?? $body, $user);
            jsonResponse(['success' => true, 'policy' => $saved, 'message' => 'Security policy saved.']);
        }
    }

    if ($path === '/admin/security/mfa/setup' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        requireRootStepUp($body);
        $secret = oxyfitGenerateMfaSecret();
        $db->prepare("UPDATE users SET mfaSecret = ?, mfaEnabled = 0, updatedAt = ? WHERE id = ?")
            ->execute([$secret, date('c'), $user['id']]);
        $issuer = rawurlencode('OxyFit ROOT');
        $label = rawurlencode((string)($user['username'] ?? 'root'));
        $otpauth = "otpauth://totp/{$issuer}:{$label}?secret={$secret}&issuer={$issuer}&digits=6&period=30";
        logAudit('security', 'mfa_setup_started', 'user', $user['id'], 'ROOT started MFA setup.', [], $user);
        jsonResponse([
            'success' => true,
            'secret' => $secret,
            'otpauthUrl' => $otpauth,
            'message' => 'Scan the secret with an authenticator app, then confirm with a 6-digit code.',
        ]);
    }

    if ($path === '/admin/security/mfa/enable' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        requireRootStepUp($body);
        $code = (string)($body['mfaCode'] ?? ($body['totp'] ?? ''));
        $stmt = $db->prepare("SELECT mfaSecret FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$user['id']]);
        $secret = (string)$stmt->fetchColumn();
        if ($secret === '' || !oxyfitVerifyTotp($secret, $code)) {
            jsonError('Invalid authentication code. MFA was not enabled.', 400);
        }
        $now = date('c');
        $db->prepare("UPDATE users SET mfaEnabled = 1, mfaEnabledAt = ?, updatedAt = ? WHERE id = ?")
            ->execute([$now, $now, $user['id']]);
        logAudit('security', 'mfa_enabled', 'user', $user['id'], 'ROOT enabled MFA on their account.', [], $user);
        jsonResponse(['success' => true, 'message' => 'Multi-factor authentication is now enabled for ROOT.']);
    }

    if ($path === '/admin/security/mfa/disable' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        requireRootStepUp($body);
        $db->prepare("UPDATE users SET mfaEnabled = 0, mfaSecret = NULL, mfaEnabledAt = NULL, updatedAt = ? WHERE id = ?")
            ->execute([date('c'), $user['id']]);
        logAudit('security', 'mfa_disabled', 'user', $user['id'], 'ROOT disabled MFA on their account.', [], $user);
        jsonResponse(['success' => true, 'message' => 'Multi-factor authentication has been disabled for ROOT.']);
    }

    if ($path === '/admin/security/unlock-user' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        $targetId = trim((string)($body['userId'] ?? ''));
        if ($targetId === '') {
            jsonError('userId is required.');
        }
        $stmt = $db->prepare("SELECT id, username FROM users WHERE id = ? OR username = ? LIMIT 1");
        $stmt->execute([$targetId, $targetId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            jsonError('User not found.', 404);
        }
        oxyfitClearLoginFailures($db, (string)$target['id']);
        logAudit('security', 'account_unlocked', 'user', $target['id'], "ROOT unlocked account @{$target['username']}.", [], $user);
        jsonResponse(['success' => true, 'message' => "Account @{$target['username']} unlocked."]);
    }

    // 8. Root Danger Zone Deep-Clean Reset Wizard
    if ($path === '/admin/danger-wipe' && $method === 'POST') {
        $user = requireRoot();
        $body = getJsonBody();
        $phrase = strtoupper(trim((string)($body['confirmPhrase'] ?? '')));
        $password = (string)($body['rootPassword'] ?? '');

        if ($phrase !== 'DESTROY ALL DATA') {
            jsonError("Exact confirmation phrase 'DESTROY ALL DATA' is required.", 400);
        }
        // Always require live password confirmation for irreversible wipe (step-up alone is not enough).
        if ($password === '') {
            jsonError('Password verification is required.', 400);
        }
        $stmt = $db->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$user['id']]);
        $storedHash = (string)$stmt->fetchColumn();
        if (!oxyfitVerifyStoredPassword($password, $storedHash)) {
            logAudit('security', 'danger_wipe_denied', 'system', 'wipe', 'Root password verification failed during Danger Zone wipe attempt.', [], $user);
            jsonError('Invalid password. Wipe aborted.', 403);
        }
        oxyfitMarkRootStepUp();

        $currentToken = getRequestBearerToken();
        $wipeTables = [
            'activity_logs', 'audit_logs', 'email_logs', 'whatsapp_logs', 'notifications',
            'job_queue', 'workflow_execution_logs', 'workflow_logs', 'automation_workflows', 'support_ticket_events', 'support_tickets',
            'training_schedules', 'belt_exams', 'custom_applications', 'application_forms', 'pending_admissions',
            'financial_ledger', 'staff_salaries', 'expenses', 'vendors', 'financials',
            'staff_attendance', 'attendance', 'students', 'smtp_profiles', 'email_templates',
            'whatsapp_configs', 'message_templates', 'rbac_policies', 'user_branches',
            'version_history', 'rate_limits'
        ];

        $driver = getDbDriverName();
        if ($driver === 'sqlite') {
            try { $db->exec("PRAGMA foreign_keys = OFF;"); } catch (Throwable $e) {}
        }
        try {
            dbRunInTransaction(function (PDO $tx) use ($wipeTables, $currentToken) {
                foreach ($wipeTables as $t) {
                    try {
                        $tx->exec("DELETE FROM {$t}");
                    } catch (Throwable $e) {}
                }
                $tx->exec("DELETE FROM users WHERE LOWER(username) NOT IN ('root', 'admin')");
                $tx->exec("DELETE FROM branches WHERE NOT (institutionId = 'inst_default' AND (isDefault = 1 OR id = 'HQ'))");
                $tx->exec("DELETE FROM institutions WHERE id != 'inst_default'");
                $tx->exec("DELETE FROM config");
                if ($currentToken) {
                    $sStmt = $tx->prepare("DELETE FROM sessions WHERE token != ?");
                    $sStmt->execute([$currentToken]);
                } else {
                    $tx->exec("DELETE FROM sessions");
                }
                seedDefaultSystemData($tx);
            });
        } finally {
            if ($driver === 'sqlite') {
                try { $db->exec("PRAGMA foreign_keys = ON;"); } catch (Throwable $e) {}
            }
        }

        if (!empty($body['purgeBackups'])) {
            $bDir = __DIR__ . '/../../backups';
            if (is_dir($bDir)) {
                foreach (glob($bDir . '/*') ?: [] as $f) {
                    if (is_file($f)) @unlink($f);
                }
            }
        }

        logAudit('system', 'danger_zone_wipe_completed', 'database', 'all', 'Root executed full Danger Zone Deep Clean & Fresh DB reset.', [], $user);
        jsonResponse([
            'success' => true,
            'message' => 'System permanently deep-cleaned. Fresh database initialized with default Root & Admin accounts.'
        ]);
    }

    return false;
}

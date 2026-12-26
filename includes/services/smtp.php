<?php
// OxyFit - Real SMTP Socket Client, Templates & Email Dispatch Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';

function getEffectiveSmtpProfile(PDO $db, $institutionId = 'inst_default', $branchId = null) {
    // 1. Branch-specific active profile
    if ($branchId && $branchId !== 'all') {
        $stmt = $db->prepare("SELECT * FROM smtp_profiles WHERE institutionId = ? AND branchId = ? AND status = 'active' ORDER BY isDefault DESC LIMIT 1");
        $stmt->execute([$institutionId, $branchId]);
        $row = $stmt->fetch();
        if ($row) return $row;
    }

    // 2. Institution default active profile
    $stmt = $db->prepare("SELECT * FROM smtp_profiles WHERE institutionId = ? AND status = 'active' ORDER BY isDefault DESC, createdAt DESC LIMIT 1");
    $stmt->execute([$institutionId]);
    $row = $stmt->fetch();
    if ($row) return $row;

    // 3. Fallback to legacy config.smtp JSON
    $cfgStmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'smtp'");
    $cfgStmt->execute();
    $val = $cfgStmt->fetchColumn();
    if ($val) {
        $smtp = json_decode($val, true);
        if (is_array($smtp) && !empty($smtp['host'])) {
            return [
                'id' => 'cfg_default',
                'host' => $smtp['host'],
                'port' => (int)($smtp['port'] ?? 587),
                'encryption' => strtolower($smtp['encryption'] ?? 'tls'),
                'username' => $smtp['username'] ?? '',
                'passwordEnc' => $smtp['password'] ?? '',
                'fromName' => $smtp['fromName'] ?? 'OxyFit',
                'fromEmail' => $smtp['fromEmail'] ?? ($smtp['username'] ?? (defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : (function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig()['contactEmail'] : 'oxyfit@oxyfit.org')))
            ];
        }
    }
    return null;
}

function smtpReadResponse($sock) {
    $data = '';
    while ($line = fgets($sock, 515)) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtpSendCommand($sock, $cmd, $expectedCodePrefix, $label = null) {
    fwrite($sock, $cmd . "\r\n");
    $resp = smtpReadResponse($sock);
    if (substr(trim($resp), 0, strlen((string)$expectedCodePrefix)) !== (string)$expectedCodePrefix) {
        // Never echo raw AUTH payloads (base64 credentials) in exception messages.
        $safeLabel = $label !== null ? $label : strtok($cmd, ' ');
        throw new Exception("SMTP error after '{$safeLabel}': " . trim($resp));
    }
    return $resp;
}

function smtpValidateTargetHost($host, $port, $enc) {
    if ($host === '' || strlen($host) > 253) {
        throw new Exception('Invalid SMTP hostname.');
    }
    if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host)) {
        throw new Exception('Invalid SMTP hostname.');
    }
    if ($port < 1 || $port > 65535) {
        throw new Exception('Invalid SMTP port.');
    }
    if (!in_array($enc, ['tls', 'ssl', 'starttls', 'none', ''], true)) {
        throw new Exception('Invalid SMTP encryption mode.');
    }
    // SSRF guard: resolve and reject loopback/private/link-local/metadata targets.
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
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
    if (empty($ips)) {
        throw new Exception('Unable to resolve SMTP host.');
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new Exception('SMTP host must resolve to a public internet address.');
        }
    }
}

function sendViaSmtpSocket(array $profile, $toEmail, $toName, $subject, $htmlBody) {
    $host = trim((string)($profile['host'] ?? ''));
    $port = (int)($profile['port'] ?? 587);
    $enc = strtolower(trim((string)($profile['encryption'] ?? 'tls')));
    $username = trim((string)($profile['username'] ?? ''));
    $rawPassword = (string)($profile['passwordEnc'] ?? $profile['password'] ?? '');
    $password = oxyfitDecryptSecret($rawPassword);
    $fromEmail = trim((string)($profile['fromEmail'] ?? $username));
    $fromName = trim((string)($profile['fromName'] ?? 'OxyFit'));

    if ($host === '' || $fromEmail === '') {
        throw new Exception('SMTP host and sender email are required.');
    }
    if (preg_match('/[\r\n<>]/', $fromEmail) || preg_match('/[\r\n<>]/', (string)$toEmail) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL) || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Invalid sender or recipient email address.');
    }
    smtpValidateTargetHost($host, $port, $enc);

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $allowSelfSigned = !empty($profile['allowSelfSigned']);
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => !$allowSelfSigned,
            'verify_peer_name' => !$allowSelfSigned,
            'allow_self_signed' => $allowSelfSigned
        ]
    ]);

    $sock = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        throw new Exception("Unable to connect to SMTP server {$host}:{$port} ({$errstr})");
    }
    stream_set_timeout($sock, 12);

    try {
        $greeting = smtpReadResponse($sock);
        if (substr(trim($greeting), 0, 3) !== '220') {
            throw new Exception('Invalid SMTP greeting: ' . trim($greeting));
        }

        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost'));
        if ($ehloHost === '') { $ehloHost = 'localhost'; }
        smtpSendCommand($sock, "EHLO {$ehloHost}", '250');

        if ($enc === 'tls' || $enc === 'starttls') {
            smtpSendCommand($sock, 'STARTTLS', '220');
            $cryptoOk = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$cryptoOk) {
                throw new Exception('Failed to negotiate STARTTLS encryption.');
            }
            smtpSendCommand($sock, "EHLO {$ehloHost}", '250');
        }

        if ($username !== '' && $password !== '') {
            smtpSendCommand($sock, 'AUTH LOGIN', '334', 'AUTH LOGIN');
            smtpSendCommand($sock, base64_encode($username), '334', 'AUTH username');
            smtpSendCommand($sock, base64_encode($password), '235', 'AUTH password');
        }

        smtpSendCommand($sock, "MAIL FROM:<{$fromEmail}>", '250');
        smtpSendCommand($sock, "RCPT TO:<{$toEmail}>", '250');
        smtpSendCommand($sock, 'DATA', '354');

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $safeFromName = str_replace(["\r", "\n"], '', $fromName);
        $safeToName = str_replace(["\r", "\n"], '', $toName ?: $toEmail);
        $msgId = '<' . bin2hex(random_bytes(8)) . '@' . ($ehloHost ?: 'oxyfit-erp.local') . '>';

        $headers = [
            "Date: " . date('r'),
            "From: {$safeFromName} <{$fromEmail}>",
            "To: {$safeToName} <{$toEmail}>",
            "Reply-To: {$fromEmail}",
            "Subject: {$encodedSubject}",
            "Message-ID: {$msgId}",
            "MIME-Version: 1.0",
            "Content-Type: text/html; charset=UTF-8",
            "Content-Transfer-Encoding: base64"
        ];

        $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.";
        smtpSendCommand($sock, $payload, '250');
        @fwrite($sock, "QUIT\r\n");
    } finally {
        fclose($sock);
    }
    return true;
}

function renderBrandedEmailHtml($subject, $subtitle, $recipientName, $contentHtml) {
    $safeSubject = htmlspecialchars($subject);
    $safeSubtitle = htmlspecialchars($subtitle ?: 'Official Portal Notification');
    $safeRecipient = htmlspecialchars($recipientName ?: 'Athlete');
    $brandName = 'OxyFit';
    $brandFooter = 'OxyFit Management Portal ERP';
    try {
        $brand = getSiteBrandingConfig(getDB());
        $headerCandidate = trim((string)($brand['receiptHeader'] ?? ''));
        if ($headerCandidate === '' || stripos($headerCandidate, 'KARATE ACADEMY') !== false) {
            $headerCandidate = trim((string)($brand['appTitle'] ?? '')) ?: 'OxyFit';
        }
        $brandName = $headerCandidate;
        $footerCandidate = trim((string)($brand['footerText'] ?? '')) ?: $brandName;
        $brandFooter = $footerCandidate . ' Management Portal ERP';
    } catch (Throwable $e) {}
    $safeBrandName = htmlspecialchars($brandName);
    $safeBrandFooter = htmlspecialchars($brandFooter);

    return "<!DOCTYPE html>
<html>
<head><meta charset=\"UTF-8\"><title>{$safeSubject}</title></head>
<body style=\"margin:0;padding:24px;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0f172a;\">
  <div style=\"max-width:580px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
    <div style=\"background:#ffffff;padding:20px 24px;border-top:4px solid #d90429;border-bottom:1px solid #e2e8f0;\">
      <h2 style=\"margin:0;font-size:18px;font-weight:800;color:#0f172a;\">{$safeBrandName}</h2>
      <p style=\"margin:4px 0 0 0;font-size:11px;font-weight:700;color:#d90429;text-transform:uppercase;letter-spacing:0.6px;\">{$safeSubtitle}</p>
    </div>
    <div style=\"padding:24px;font-size:13px;line-height:1.6;color:#334155;\">
      <p style=\"margin:0 0 12px 0;font-weight:700;color:#0f172a;\">Dear {$safeRecipient},</p>
      {$contentHtml}
    </div>
    <div style=\"background:#f8fafc;padding:14px 24px;border-top:1px solid #e2e8f0;font-size:11px;color:#64748b;\">
      {$safeBrandFooter} • Automated Notification
    </div>
  </div>
</body>
</html>";
}

function dispatchAutomatedEmail(array $opts) {
    $db = getDB();
    $institutionId = $opts['institutionId'] ?? 'inst_default';
    $branchId = $opts['branchId'] ?? oxyfitResolveDefaultBranchId($db, $institutionId);
    $category = $opts['category'] ?? 'general';
    $targetEmail = trim((string)($opts['targetEmail'] ?? ''));
    $targetName = trim((string)($opts['targetName'] ?? 'Athlete'));
    $subject = trim((string)($opts['subject'] ?? $opts['customSubject'] ?? 'Notice - OxyFit'));
    $subtitle = trim((string)($opts['subtitle'] ?? 'Official Notification'));
    $rawBody = $opts['contentHtml'] ?? $opts['customBody'] ?? '';
    if ($rawBody !== '' && strip_tags($rawBody) === $rawBody) {
        $rawBody = nl2br(htmlspecialchars($rawBody));
    } elseif ($rawBody !== '') {
        $rawBody = function_exists('sanitizeRichEmailHtml') ? sanitizeRichEmailHtml($rawBody) : strip_tags($rawBody);
    }
    $triggeredBy = $opts['triggeredBy'] ?? 'System';
    $profileId = $opts['profileId'] ?? null;
    $existingLogId = $opts['logId'] ?? null;

    if (empty($targetEmail) || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Invalid recipient email address.'];
    }

    $htmlBody = renderBrandedEmailHtml($subject, $subtitle, $targetName, $rawBody);
    $profile = null;
    if ($db) {
        if ($profileId) {
            $pStmt = $db->prepare("SELECT * FROM smtp_profiles WHERE id = ? AND institutionId = ?");
            $pStmt->execute([$profileId, $institutionId]);
            $profile = $pStmt->fetch();
        }
        if (!$profile) {
            $profile = getEffectiveSmtpProfile($db, $institutionId, $branchId);
        }
    }

    $sent = false;
    $errorMsg = null;

    if ($profile && !empty($profile['host'])) {
        try {
            $sent = sendViaSmtpSocket($profile, $targetEmail, $targetName, $subject, $htmlBody);
        } catch (Throwable $e) {
            $sent = false;
            $errorMsg = $e->getMessage();
        }
    } else {
        $fromEmail = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : (function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig()['contactEmail'] : 'oxyfit@oxyfit.org');
        $headers = "MIME-Version: 1.0\r\nContent-type: text/html; charset=utf-8\r\nFrom: OxyFit <{$fromEmail}>\r\n";
        $sent = @mail($targetEmail, $subject, $htmlBody, $headers);
        if (!$sent) {
            $errorMsg = 'SMTP profile not configured and PHP mail() returned false.';
        }
    }

    $logId = $existingLogId ?: generateUuid('eml');
    $status = $sent ? 'sent' : 'failed';
    $timestamp = date('c');

    if ($db) {
        try {
            if ($existingLogId) {
                $db->prepare("UPDATE email_logs SET status = ?, error = ?, retryCount = retryCount + 1, timestamp = ? WHERE id = ?")
                   ->execute([$status, $errorMsg, $timestamp, $existingLogId]);
            } else {
                $stmt = $db->prepare("INSERT INTO email_logs (id, institutionId, branchId, profileId, category, targetEmail, targetName, subject, subtitle, contentHtml, triggeredBy, status, retryCount, error, timestamp, metaJson) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)");
                $stmt->execute([
                    $logId,
                    $institutionId,
                    $branchId,
                    $profile['id'] ?? null,
                    $category,
                    $targetEmail,
                    $targetName,
                    $subject,
                    $subtitle,
                    $rawBody,
                    $triggeredBy,
                    $status,
                    $errorMsg,
                    $timestamp,
                    json_encode($opts['meta'] ?? [])
                ]);
            }
        } catch (Throwable $e) {}
    }

    return [
        'success' => $sent,
        'logId' => $logId,
        'status' => $status,
        'error' => $errorMsg,
        'message' => $sent ? "Email sent successfully to {$targetEmail}" : ($errorMsg ?: 'Email delivery failed.')
    ];
}

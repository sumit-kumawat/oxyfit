<?php
// OxyFit Manager - Centralised Multi-Channel Notification & Template Engine

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/whatsapp.php';

function renderDynamicTemplate($text, array $vars) {
    $defaults = [
        'studentName' => '',
        'parentName' => '',
        'branchName' => 'Main Branch',
        'institutionName' => 'OxyFit',
        'applicationNumber' => '',
        'paymentAmount' => '',
        'outstandingBalance' => '',
        'attendanceDate' => date('Y-m-d'),
        'examDetails' => '',
        'receiptLink' => ''
    ];
    $merged = array_merge($defaults, $vars);
    $out = (string)$text;
    foreach ($merged as $k => $v) {
        $out = str_replace('{' . $k . '}', (string)$v, $out);
    }
    return $out;
}

function resolveNotificationVariables(PDO $db, $institutionId, $branchId, array $vars = []) {
    if (empty($vars['institutionName'])) {
        try {
            $stmt = $db->prepare("SELECT name, appSubtitle FROM institutions WHERE id = ?");
            $stmt->execute([$institutionId]);
            $inst = $stmt->fetch();
            if ($inst) {
                $vars['institutionName'] = $inst['appSubtitle'] ?: $inst['name'];
            }
        } catch (Throwable $e) {}
    }
    if (empty($vars['branchName']) && $branchId && $branchId !== 'all') {
        try {
            $stmt = $db->prepare("SELECT name FROM branches WHERE institutionId = ? AND (code = ? OR id = ?) LIMIT 1");
            $stmt->execute([$institutionId, $branchId, $branchId]);
            $bName = $stmt->fetchColumn();
            if ($bName) {
                $vars['branchName'] = $bName;
            }
        } catch (Throwable $e) {}
    }
    return $vars;
}

function getMessageTemplate(PDO $db, $institutionId, $code) {
    $stmt = $db->prepare("SELECT * FROM message_templates WHERE institutionId = ? AND code = ? AND isActive = 1 LIMIT 1");
    $stmt->execute([$institutionId, $code]);
    $row = $stmt->fetch();
    if ($row) return $row;

    if ($institutionId !== 'inst_default') {
        $stmt = $db->prepare("SELECT * FROM message_templates WHERE institutionId = 'inst_default' AND code = ? AND isActive = 1 LIMIT 1");
        $stmt->execute([$code]);
        return $stmt->fetch() ?: null;
    }
    return null;
}

function dispatchCentralNotification(PDO $db, array $opts) {
    $institutionId = $opts['institutionId'] ?? 'inst_default';
    $branchId = $opts['branchId'] ?? oxyfitResolveDefaultBranchId($db ?? (function_exists('getDB') ? getDB() : null), $instId ?? ($institutionId ?? null));
    $eventCode = trim((string)($opts['eventCode'] ?? 'general'));
    $recipientType = $opts['recipientType'] ?? 'student';
    $recipientName = trim((string)($opts['recipientName'] ?? 'Recipient'));
    $recipientPhone = trim((string)($opts['recipientPhone'] ?? ''));
    $recipientEmail = trim((string)($opts['recipientEmail'] ?? ''));
    $channel = $opts['channel'] ?? 'both';
    $templateCode = trim((string)($opts['templateCode'] ?? $eventCode));
    $consentObtained = !isset($opts['consentObtained']) || (bool)$opts['consentObtained'];
    $triggeredBy = $opts['triggeredBy'] ?? 'System';
    $maxAttempts = max(1, (int)($opts['maxAttempts'] ?? 3));

    $vars = resolveNotificationVariables($db, $institutionId, $branchId, $opts['variables'] ?? []);
    if (empty($vars['studentName'])) $vars['studentName'] = $recipientName;
    if (empty($vars['parentName'])) $vars['parentName'] = $recipientName;

    $tmpl = $templateCode ? getMessageTemplate($db, $institutionId, $templateCode) : null;
    $subject = $opts['subject'] ?? ($tmpl['subject'] ?? 'Notification - {institutionName}');
    $rawEmailHtml = $opts['emailHtml'] ?? (!empty($opts['messageText']) ? '<p>' . nl2br(htmlspecialchars((string)$opts['messageText'], ENT_QUOTES, 'UTF-8')) . '</p>' : ($tmpl['emailBodyHtml'] ?? '<p>{examDetails}</p>'));
    $waText = $opts['messageText'] ?? ($tmpl['whatsappBodyText'] ?? '');
    $waTemplateName = $opts['whatsappTemplateName'] ?? ($tmpl['whatsappTemplateName'] ?? '');

    $renderedSubject = renderDynamicTemplate($subject, $vars);
    $renderedEmailHtml = renderDynamicTemplate($rawEmailHtml, $vars);
    $renderedWaText = renderDynamicTemplate($waText, $vars);

    $notifId = $opts['notificationId'] ?? generateUuid('ntf');
    $now = date('c');

    $wantsWa = in_array($channel, ['whatsapp', 'both'], true);
    $wantsEmail = in_array($channel, ['email', 'both'], true);

    $waStatus = $wantsWa ? 'pending' : 'skipped';
    $emailStatus = ($wantsEmail && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) ? 'pending' : 'skipped';
    $providerMsgId = null;
    $errors = [];

    // 1. Mandatory WhatsApp channel when requested (never blocked by missing email)
    if ($wantsWa) {
        $waRes = dispatchWhatsAppMessage($db, [
            'institutionId' => $institutionId,
            'branchId' => $branchId,
            'recipientName' => $recipientName,
            'recipientPhone' => $recipientPhone,
            'category' => $eventCode,
            'templateName' => $waTemplateName,
            'messageText' => $renderedWaText,
            'consentObtained' => $consentObtained,
            'triggeredBy' => $triggeredBy
        ]);
        if (!empty($waRes['success'])) {
            $waStatus = 'sent';
            $providerMsgId = $waRes['providerMessageId'] ?? null;
        } else {
            $waStatus = 'failed';
            $errors[] = 'WhatsApp: ' . ($waRes['error'] ?? 'Delivery failed');
        }
    }

    // 2. Email channel (whenever valid email address is available)
    if ($emailStatus === 'pending') {
        $emRes = dispatchAutomatedEmail([
            'institutionId' => $institutionId,
            'branchId' => $branchId,
            'category' => $eventCode,
            'targetEmail' => $recipientEmail,
            'targetName' => $recipientName,
            'subject' => $renderedSubject,
            'subtitle' => $vars['institutionName'] ?? 'Portal Notification',
            'contentHtml' => $renderedEmailHtml,
            'triggeredBy' => $triggeredBy
        ]);
        if (!empty($emRes['success'])) {
            $emailStatus = 'sent';
        } else {
            $emailStatus = 'failed';
            $errors[] = 'Email: ' . ($emRes['error'] ?? 'Delivery failed');
        }
    }

    $lastError = !empty($errors) ? implode(' | ', $errors) : null;
    $sentAt = ($waStatus === 'sent' || $emailStatus === 'sent') ? $now : null;

    $attempts = (int)($opts['attempts'] ?? 1);
    $existing = $db->prepare("SELECT id, isRead, readAt FROM notifications WHERE id = ?");
    $existing->execute([$notifId]);
    $existingRow = $existing->fetch();
    if ($existingRow) {
        // Preserve isRead/readAt so a retry or re-dispatch never wipes read state.
        $db->prepare("UPDATE notifications SET institutionId = ?, branchId = ?, eventCode = ?, recipientType = ?, recipientName = ?, recipientPhone = ?, recipientEmail = ?, channel = ?, templateCode = ?, subject = ?, messageText = ?, emailHtml = ?, whatsappStatus = ?, emailStatus = ?, providerMessageId = ?, attempts = ?, maxAttempts = ?, lastError = ?, consentObtained = ?, scheduledAt = ?, sentAt = ? WHERE id = ?")
           ->execute([
               $institutionId, $branchId, $eventCode, $recipientType,
               $recipientName, $recipientPhone, $recipientEmail, $channel, $templateCode,
               $renderedSubject, $renderedWaText, $renderedEmailHtml, $waStatus, $emailStatus, $providerMsgId,
               $attempts, $maxAttempts, $lastError, $consentObtained ? 1 : 0,
               $opts['scheduledAt'] ?? $now, $sentAt, $notifId
           ]);
    } else {
        $db->prepare("INSERT INTO notifications (id, institutionId, branchId, eventCode, recipientType, recipientName, recipientPhone, recipientEmail, channel, templateCode, subject, messageText, emailHtml, whatsappStatus, emailStatus, providerMessageId, attempts, maxAttempts, lastError, consentObtained, scheduledAt, sentAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([
               $notifId, $institutionId, $branchId, $eventCode, $recipientType,
               $recipientName, $recipientPhone, $recipientEmail, $channel, $templateCode,
               $renderedSubject, $renderedWaText, $renderedEmailHtml, $waStatus, $emailStatus, $providerMsgId,
               $attempts, $maxAttempts, $lastError, $consentObtained ? 1 : 0,
               $opts['scheduledAt'] ?? $now, $sentAt, $opts['createdAt'] ?? $now
           ]);
    }

    // Alert admin if notification failed so failures are never silently lost
    if ($waStatus === 'failed' || $emailStatus === 'failed') {
        logActivity(
            'Notification Delivery Failure',
            "Event '{$eventCode}' failed for {$recipientName}: {$lastError}",
            'notification_failure',
            $triggeredBy,
            '',
            $institutionId,
            $branchId
        );
    }

    return [
        'success' => ($waStatus === 'sent' || $emailStatus === 'sent'),
        'notificationId' => $notifId,
        'whatsappStatus' => $waStatus,
        'emailStatus' => $emailStatus,
        'providerMessageId' => $providerMsgId,
        'error' => $lastError
    ];
}

function retryNotificationById(PDO $db, $notificationId, $institutionId) {
    $stmt = $db->prepare("SELECT * FROM notifications WHERE id = ? AND institutionId = ?");
    $stmt->execute([$notificationId, $institutionId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['success' => false, 'error' => 'Notification record not found.'];
    }
    return dispatchCentralNotification($db, [
        'notificationId' => $row['id'],
        'institutionId' => $row['institutionId'],
        'branchId' => $row['branchId'],
        'eventCode' => $row['eventCode'],
        'recipientType' => $row['recipientType'],
        'recipientName' => $row['recipientName'],
        'recipientPhone' => $row['recipientPhone'],
        'recipientEmail' => $row['recipientEmail'],
        'channel' => $row['channel'],
        'templateCode' => $row['templateCode'],
        'subject' => $row['subject'],
        'messageText' => $row['messageText'],
        'emailHtml' => $row['emailHtml'] ?? null,
        'consentObtained' => (bool)$row['consentObtained'],
        'attempts' => ((int)$row['attempts']) + 1,
        'maxAttempts' => (int)$row['maxAttempts'],
        'createdAt' => $row['createdAt'],
        'triggeredBy' => 'Manual Retry'
    ]);
}

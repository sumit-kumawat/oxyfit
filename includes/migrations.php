<?php
// OxyFit - Non-Destructive Schema Migrator & Data Seeder (MySQL & SQLite)

require_once __DIR__ . '/provisioning.php';

function runDatabaseMigrations(PDO $pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'mysql') {
        $schemaPath = __DIR__ . '/../schema.sql';
        if (file_exists($schemaPath)) {
            $sql = file_get_contents($schemaPath);
            $sql = preg_replace('/--.*$/m', '', $sql);
            $statements = array_filter(array_map('trim', explode(';', $sql)));
            foreach ($statements as $stmtSql) {
                if (!empty($stmtSql)) {
                    try {
                        $pdo->exec($stmtSql);
                    } catch (Throwable $e) {
                        error_log('[Migration MySQL Warning] ' . $e->getMessage());
                    }
                }
            }
        }
    } else {
        // SQLite compatible DDL
        $sqliteTables = [
            "CREATE TABLE IF NOT EXISTS config (key TEXT PRIMARY KEY, value TEXT)",
            "CREATE TABLE IF NOT EXISTS institutions (id TEXT PRIMARY KEY, name TEXT NOT NULL, code TEXT UNIQUE, email TEXT, phone TEXT, address TEXT, city TEXT, state TEXT, logoUrl TEXT, primaryColor TEXT DEFAULT '#d90429', plan TEXT DEFAULT 'enterprise', maxBranches INTEGER DEFAULT 50, maxStudents INTEGER DEFAULT 10000, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT, appTitle TEXT, appSubtitle TEXT, receiptHeader TEXT, receiptFooter TEXT, whatsappSignature TEXT, beltExamEnabled INTEGER DEFAULT 0, notificationPrefsJson TEXT, bankName TEXT, bankAccountName TEXT, bankAccountNumber TEXT, bankIfsc TEXT, upiId TEXT, paymentInstructions TEXT, upiPayeeName TEXT, upiBrandName TEXT, upiLogoUrl TEXT, upiBranchLabel TEXT, upiEnabled INTEGER DEFAULT 1, bankTransferEnabled INTEGER DEFAULT 1, netBankingEnabled INTEGER DEFAULT 1, businessCategory TEXT DEFAULT 'martial_arts', terminologyJson TEXT, enabledModulesJson TEXT, currency TEXT DEFAULT 'INR', timezone TEXT DEFAULT 'Asia/Kolkata', locale TEXT DEFAULT 'en-IN', loginBackgroundUrl TEXT, domain TEXT)",
            "CREATE TABLE IF NOT EXISTS branches (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', name TEXT NOT NULL, code TEXT NOT NULL, city TEXT, state TEXT, address TEXT, phone TEXT, email TEXT, logoUrl TEXT, accentColor TEXT DEFAULT '#d90429', serialCode TEXT, isDefault INTEGER DEFAULT 0, sortOrder INTEGER DEFAULT 1, managerUserId TEXT, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', username TEXT UNIQUE NOT NULL, password TEXT NOT NULL, name TEXT NOT NULL, email TEXT, phone TEXT, role TEXT NOT NULL DEFAULT 'receptionist', branchId TEXT DEFAULT 'HQ', branchIdsJson TEXT, designation TEXT, department TEXT, joiningDate TEXT, avatar TEXT, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT, lastLoginAt TEXT, permissions TEXT, userPermissionsJson TEXT, isSystemReserved INTEGER DEFAULT 0, mustChangePassword INTEGER DEFAULT 0, passwordChangedAt TEXT, monthlySalary REAL DEFAULT 0, staffId TEXT)",
            "CREATE TABLE IF NOT EXISTS user_branches (id TEXT PRIMARY KEY, userId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS students (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', studentId TEXT UNIQUE NOT NULL, name TEXT NOT NULL, firstName TEXT, middleName TEXT, lastName TEXT, gender TEXT DEFAULT 'Male', dob TEXT, bloodGroup TEXT, belt TEXT DEFAULT 'White Belt', parentName TEXT, phone TEXT, email TEXT, emergName TEXT, emergPhone TEXT, emergRelation TEXT DEFAULT 'Parent / Guardian', address TEXT, city TEXT DEFAULT 'Jaipur', state TEXT DEFAULT 'Rajasthan', pincode TEXT, govIdType TEXT DEFAULT 'Aadhaar Card', govIdNumber TEXT, avatar TEXT, documentsJson TEXT, accountStatus TEXT DEFAULT 'active', branchId TEXT DEFAULT 'HQ', joinDate TEXT, matHours INTEGER DEFAULT 0, monthlyFee REAL DEFAULT 2500, dueAmount REAL DEFAULT 0, feeStatus TEXT DEFAULT 'current', lastPaymentDate TEXT, status TEXT DEFAULT 'present', createdAt TEXT, updatedAt TEXT, medicalNotes TEXT, notes TEXT, membershipPlan TEXT DEFAULT 'Monthly', admissionRef TEXT)",
            "CREATE TABLE IF NOT EXISTS attendance (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', date TEXT NOT NULL, studentId TEXT NOT NULL, studentName TEXT, branchId TEXT DEFAULT 'HQ', time TEXT, status TEXT DEFAULT 'present', checkInBy TEXT, checkInAt TEXT, correctedBy TEXT, correctionReason TEXT, notes TEXT, createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS staff_attendance (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', staffId TEXT NOT NULL, userId TEXT, staffName TEXT, date TEXT NOT NULL, time TEXT, checkInAt TEXT, checkOutAt TEXT, status TEXT DEFAULT 'present', notes TEXT, markedBy TEXT, createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS financials (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', invoiceId TEXT NOT NULL, date TEXT, studentId TEXT, studentName TEXT, branchId TEXT DEFAULT 'HQ', feeType TEXT DEFAULT 'tuition', category TEXT DEFAULT 'Tuition Fee', amount REAL DEFAULT 0, discount REAL DEFAULT 0, finalPaid REAL DEFAULT 0, paymentMethod TEXT DEFAULT 'Cash', transactionRef TEXT, referenceKey TEXT UNIQUE, notes TEXT, status TEXT DEFAULT 'PAID', createdBy TEXT, createdAt TEXT, origAmount REAL DEFAULT 0, dueDate TEXT)",
            "CREATE TABLE IF NOT EXISTS vendors (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', name TEXT NOT NULL, category TEXT DEFAULT 'General', phone TEXT, email TEXT, gstNumber TEXT, address TEXT, status TEXT DEFAULT 'active', createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS expenses (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', expenseId TEXT NOT NULL, date TEXT, category TEXT DEFAULT 'Equipment', vendorId TEXT, vendor TEXT, description TEXT, amount REAL DEFAULT 0, branchId TEXT DEFAULT 'HQ', receiptData TEXT, approvalStatus TEXT DEFAULT 'approved', approvedBy TEXT, approvedAt TEXT, status TEXT DEFAULT 'paid', createdBy TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS staff_salaries (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', invoiceId TEXT NOT NULL, staffId TEXT, staffName TEXT, role TEXT DEFAULT 'Staff', branchId TEXT DEFAULT 'HQ', month TEXT, baseSalary REAL DEFAULT 0, bonus REAL DEFAULT 0, deductions REAL DEFAULT 0, paidAmount REAL DEFAULT 0, paymentDate TEXT, paymentMethod TEXT DEFAULT 'Bank Transfer', status TEXT DEFAULT 'PAID', createdBy TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS financial_ledger (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'HQ', entryNo TEXT UNIQUE NOT NULL, txnDate TEXT NOT NULL, entryType TEXT NOT NULL, category TEXT NOT NULL, sourceType TEXT NOT NULL, sourceId TEXT, referenceKey TEXT UNIQUE, description TEXT, partyName TEXT, paymentMethod TEXT, amount REAL NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'posted', createdBy TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS application_forms (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'HQ', slug TEXT UNIQUE NOT NULL, title TEXT NOT NULL, formType TEXT NOT NULL DEFAULT 'admission', description TEXT, fieldsJson TEXT, accessMode TEXT DEFAULT 'public', accessToken TEXT, expiresAt TEXT, maxSubmissions INTEGER DEFAULT 0, submissionCount INTEGER DEFAULT 0, status TEXT DEFAULT 'active', createdBy TEXT, createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS custom_applications (id TEXT PRIMARY KEY, applicationId TEXT UNIQUE NOT NULL, formId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'HQ', applicantName TEXT NOT NULL, email TEXT, phone TEXT, dataJson TEXT, status TEXT DEFAULT 'pending', reviewedBy TEXT, reviewedAt TEXT, reviewNotes TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS pending_admissions (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', formId TEXT, applicationId TEXT UNIQUE NOT NULL, name TEXT NOT NULL, firstName TEXT, middleName TEXT, lastName TEXT, email TEXT, phone TEXT, branchId TEXT DEFAULT 'HQ', gender TEXT DEFAULT 'Male', dob TEXT, bloodGroup TEXT, belt TEXT DEFAULT 'White Belt', membershipPlan TEXT DEFAULT 'Monthly', admissionDate TEXT, medicalNotes TEXT, parentName TEXT, emergName TEXT, emergPhone TEXT, emergRelation TEXT DEFAULT 'Parent / Guardian', address TEXT, city TEXT DEFAULT 'Jaipur', state TEXT DEFAULT 'Rajasthan', pincode TEXT, govIdType TEXT DEFAULT 'Aadhaar Card', govIdNumber TEXT, avatar TEXT, documentsJson TEXT, status TEXT DEFAULT 'pending', submittedAt TEXT, createdAt TEXT, approvedAt TEXT, approvedBy TEXT, assignedStudentId TEXT, rejectedAt TEXT, rejectedBy TEXT, rejectionReason TEXT)",
            "CREATE TABLE IF NOT EXISTS belt_exams (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', formId TEXT, examAppId TEXT UNIQUE NOT NULL, studentId TEXT NOT NULL, candidateName TEXT, dojoBranch TEXT DEFAULT 'HQ', joinDate TEXT, matHours INTEGER DEFAULT 0, currentBelt TEXT DEFAULT 'White Belt', targetBelt TEXT DEFAULT 'Yellow Belt', instructorRec TEXT, notes TEXT, status TEXT DEFAULT 'pending', approvedBy TEXT, approvedAt TEXT, rejectedBy TEXT, rejectedAt TEXT, rejectionReason TEXT, submittedAt TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS smtp_profiles (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT, name TEXT NOT NULL, host TEXT NOT NULL, port INTEGER NOT NULL DEFAULT 587, encryption TEXT NOT NULL DEFAULT 'tls', username TEXT, passwordEnc TEXT, fromName TEXT, fromEmail TEXT, isDefault INTEGER DEFAULT 0, status TEXT DEFAULT 'active', lastTestedAt TEXT, lastTestStatus TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS email_templates (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', code TEXT NOT NULL, name TEXT NOT NULL, subject TEXT NOT NULL, bodyHtml TEXT NOT NULL, isActive INTEGER DEFAULT 1, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS email_logs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', profileId TEXT, category TEXT, targetEmail TEXT, targetName TEXT, subject TEXT, subtitle TEXT, contentHtml TEXT, triggeredBy TEXT, status TEXT DEFAULT 'pending', retryCount INTEGER DEFAULT 0, nextRetryAt TEXT, error TEXT, timestamp TEXT, metaJson TEXT)",
            "CREATE TABLE IF NOT EXISTS whatsapp_configs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT, provider TEXT NOT NULL DEFAULT 'meta_cloud_api', phoneNumberId TEXT, businessAccountId TEXT, apiToken TEXT, webhookVerifyToken TEXT, apiBaseUrl TEXT, senderPhone TEXT, qrPairingData TEXT, connectionStatus TEXT DEFAULT 'disconnected', connectedDevice TEXT, connectedAccount TEXT, connectedPhone TEXT, lastCheckedAt TEXT, status TEXT DEFAULT 'inactive', updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS whatsapp_logs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', recipientName TEXT, recipientPhone TEXT NOT NULL, category TEXT, templateName TEXT, messageText TEXT, providerMessageId TEXT, status TEXT DEFAULT 'pending', error TEXT, triggeredBy TEXT, createdAt TEXT)",
            "CREATE TABLE IF NOT EXISTS job_queue (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', jobType TEXT NOT NULL, payloadJson TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, maxAttempts INTEGER NOT NULL DEFAULT 3, lastError TEXT, runAt TEXT, completedAt TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS activity_logs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', userId TEXT, title TEXT, subtitle TEXT, timestamp TEXT, type TEXT DEFAULT 'system', user TEXT, action TEXT, isRead INTEGER DEFAULT 0, isPrivateRoot INTEGER DEFAULT 0)",
            "CREATE TABLE IF NOT EXISTS audit_logs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', actorUserId TEXT, actorUsername TEXT, actorRole TEXT, module TEXT NOT NULL, action TEXT NOT NULL, entityType TEXT, entityId TEXT, summary TEXT NOT NULL, detailsJson TEXT, ipAddress TEXT, userAgent TEXT, isPrivateRoot INTEGER DEFAULT 0, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS sessions (token TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', activeBranchId TEXT, userJson TEXT NOT NULL, ipAddress TEXT, userAgent TEXT, expiresAt TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS rate_limits (rateKey TEXT PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 0, windowStart INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS password_resets (id TEXT PRIMARY KEY, userId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', tokenHash TEXT NOT NULL, expiresAt TEXT NOT NULL, usedAt TEXT, requestedBy TEXT, createdAt TEXT NOT NULL)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_pwd_reset_token ON password_resets (tokenHash)",
            "CREATE TABLE IF NOT EXISTS rbac_policies (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'global', role TEXT NOT NULL, permissionsJson TEXT NOT NULL, updatedBy TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS message_templates (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', code TEXT NOT NULL, name TEXT NOT NULL, channel TEXT NOT NULL DEFAULT 'both', whatsappTemplateName TEXT, subject TEXT NOT NULL, emailBodyHtml TEXT NOT NULL, whatsappBodyText TEXT NOT NULL, variablesJson TEXT, isActive INTEGER DEFAULT 1, updatedBy TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS notifications (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', eventCode TEXT NOT NULL, recipientType TEXT DEFAULT 'student', recipientName TEXT, recipientPhone TEXT, recipientEmail TEXT, channel TEXT NOT NULL DEFAULT 'both', templateCode TEXT, subject TEXT, messageText TEXT, whatsappStatus TEXT DEFAULT 'pending', emailStatus TEXT DEFAULT 'pending', providerMessageId TEXT, attempts INTEGER NOT NULL DEFAULT 0, maxAttempts INTEGER NOT NULL DEFAULT 3, lastError TEXT, consentObtained INTEGER DEFAULT 1, isRead INTEGER DEFAULT 0, readAt TEXT, scheduledAt TEXT, sentAt TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS automation_workflows (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'all', name TEXT NOT NULL, category TEXT NOT NULL DEFAULT 'custom', triggerEvent TEXT NOT NULL, scheduleCron TEXT, delayMinutes INTEGER DEFAULT 0, offsetDays INTEGER DEFAULT 0, templateCode TEXT, channel TEXT NOT NULL DEFAULT 'both', targetAudience TEXT DEFAULT 'student', isActive INTEGER DEFAULT 1, maxRetries INTEGER DEFAULT 3, lastRunAt TEXT, createdBy TEXT, createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS workflow_execution_logs (id TEXT PRIMARY KEY, workflowId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', targetKey TEXT UNIQUE NOT NULL, triggerEvent TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'executed', notificationId TEXT, details TEXT, executedAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS version_history (id TEXT PRIMARY KEY, version TEXT UNIQUE NOT NULL, title TEXT NOT NULL, notes TEXT, releasedBy TEXT, releasedAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS training_schedules (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'all', dayOfWeek TEXT NOT NULL, startTime TEXT NOT NULL DEFAULT '17:30', endTime TEXT NOT NULL DEFAULT '19:00', sessionTitle TEXT NOT NULL, programFocus TEXT, instructorName TEXT, isActive INTEGER DEFAULT 1, sortOrder INTEGER DEFAULT 1, updatedBy TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS payment_orders (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', userId TEXT, studentId TEXT, studentName TEXT, invoiceId TEXT, provider TEXT NOT NULL, providerMode TEXT DEFAULT 'test', orderMode TEXT DEFAULT 'upi', orderAmount REAL NOT NULL, discount REAL DEFAULT 0, finalPaid REAL NOT NULL, paymentMethod TEXT, paymentInstructions TEXT, upiId TEXT, upiPayloadUrl TEXT, referenceKey TEXT NOT NULL, providerOrderId TEXT, providerTransactionId TEXT, providerAuthToken TEXT, providerRedirectUrl TEXT, providerPayload TEXT, status TEXT NOT NULL DEFAULT 'pending', currency TEXT DEFAULT 'INR', transactionRef TEXT, customerUpi TEXT, failureReason TEXT, expiresAt TEXT, verifiedAt TEXT, recordedInvoiceId TEXT, createdBy TEXT, createdAt TEXT NOT NULL, updatedAt TEXT)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_pay_orders_reference ON payment_orders (referenceKey)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_pay_orders_provider_order ON payment_orders (provider, providerOrderId)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_pay_orders_provider_txn ON payment_orders (provider, providerTransactionId)",
            "CREATE TABLE IF NOT EXISTS support_tickets (id TEXT PRIMARY KEY, ticketId TEXT UNIQUE NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', userId TEXT, studentId TEXT, requesterName TEXT NOT NULL, requesterRole TEXT DEFAULT 'member', category TEXT DEFAULT 'General Query', subject TEXT NOT NULL, description TEXT NOT NULL, priority TEXT DEFAULT 'normal', status TEXT DEFAULT 'open', adminReply TEXT, assignedTo TEXT, assignedRole TEXT, escalationLevel INTEGER DEFAULT 0, escalatedBy TEXT, escalatedAt TEXT, resolvedBy TEXT, resolvedAt TEXT, screenshot TEXT, createdAt TEXT NOT NULL, updatedAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS support_ticket_events (id TEXT PRIMARY KEY, ticketId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', action TEXT NOT NULL, fromLevel INTEGER DEFAULT 0, toLevel INTEGER DEFAULT 0, actorId TEXT, actorName TEXT, actorRole TEXT, note TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS user_approval_events (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', userId TEXT NOT NULL, action TEXT NOT NULL, fromStatus TEXT, toStatus TEXT, actorId TEXT, actorName TEXT, actorRole TEXT, note TEXT, createdAt TEXT NOT NULL)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_user_approval_event_id ON user_approval_events (id)",
            "CREATE TABLE IF NOT EXISTS bug_reports (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', userId TEXT, reporterName TEXT, reporterEmail TEXT, reporterRole TEXT, reporterPhone TEXT, subject TEXT NOT NULL, description TEXT NOT NULL, bugType TEXT DEFAULT 'Other', priority TEXT DEFAULT 'normal', errorInfo TEXT, pageUrl TEXT, userAgent TEXT, screenshot TEXT, status TEXT NOT NULL DEFAULT 'open', adminNotes TEXT, reviewedBy TEXT, reviewedAt TEXT, resolvedBy TEXT, resolvedAt TEXT, closedBy TEXT, closedAt TEXT, createdAt TEXT NOT NULL, updatedAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS public_bug_reports (id TEXT PRIMARY KEY, referenceId TEXT UNIQUE NOT NULL, reporterName TEXT, reporterEmail TEXT, subject TEXT NOT NULL, description TEXT NOT NULL, bugType TEXT DEFAULT 'Other', pageUrl TEXT, environment TEXT, userAgent TEXT, ipAddress TEXT, status TEXT NOT NULL DEFAULT 'open', adminNotes TEXT, reviewedBy TEXT, reviewedAt TEXT, resolvedBy TEXT, resolvedAt TEXT, closedBy TEXT, closedAt TEXT, createdAt TEXT NOT NULL, updatedAt TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_public_bug_reports_status ON public_bug_reports (status)",
            "CREATE INDEX IF NOT EXISTS idx_public_bug_reports_created ON public_bug_reports (createdAt)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_att_student_date ON attendance (institutionId, studentId, date)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_staff_att_date ON staff_attendance (institutionId, staffId, date)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_user_branch ON user_branches (userId, branchId)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_branch_inst_code ON branches (institutionId, code)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_tmpl_inst_code ON email_templates (institutionId, code)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_rbac_inst_role ON rbac_policies (institutionId, role)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_msg_tmpl_inst_code ON message_templates (institutionId, code)",
            "CREATE TABLE IF NOT EXISTS enquiries (id TEXT PRIMARY KEY, enquiryId TEXT UNIQUE NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', name TEXT NOT NULL, phone TEXT, email TEXT, source TEXT DEFAULT 'walk_in', interest TEXT, status TEXT DEFAULT 'new', priority TEXT DEFAULT 'normal', assignedTo TEXT, assignedName TEXT, ownerUserId TEXT, nextFollowUpAt TEXT, lastContactedAt TEXT, convertedAt TEXT, convertedStudentId TEXT, convertedAdmissionId TEXT, lostReason TEXT, notes TEXT, tagsJson TEXT, customJson TEXT, createdBy TEXT, createdAt TEXT NOT NULL, updatedAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS enquiry_activities (id TEXT PRIMARY KEY, enquiryId TEXT NOT NULL, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', activityType TEXT NOT NULL DEFAULT 'note', statusFrom TEXT, statusTo TEXT, subject TEXT, note TEXT, nextFollowUpAt TEXT, channel TEXT, actorId TEXT, actorName TEXT, actorRole TEXT, metaJson TEXT, createdAt TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_enquiries_inst_status ON enquiries (institutionId, status)",
            "CREATE INDEX IF NOT EXISTS idx_enquiries_followup ON enquiries (institutionId, nextFollowUpAt)",
            "CREATE INDEX IF NOT EXISTS idx_enquiry_activities_enquiry ON enquiry_activities (enquiryId)",
            "CREATE TABLE IF NOT EXISTS training_batches (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT NOT NULL DEFAULT 'HQ', name TEXT NOT NULL, code TEXT, program TEXT, levelLabel TEXT, coachUserId TEXT, coachName TEXT, capacity INTEGER DEFAULT 30, scheduleJson TEXT, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS batch_members (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', batchId TEXT NOT NULL, studentId TEXT NOT NULL, assignedAt TEXT, status TEXT DEFAULT 'active', UNIQUE(batchId, studentId))",
            "CREATE TABLE IF NOT EXISTS equipment_assets (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', name TEXT NOT NULL, category TEXT DEFAULT 'General', assetCode TEXT, quantity INTEGER DEFAULT 1, conditionStatus TEXT DEFAULT 'good', notes TEXT, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS facilities (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT DEFAULT 'HQ', name TEXT NOT NULL, facilityType TEXT DEFAULT 'General', capacity INTEGER DEFAULT 0, notes TEXT, status TEXT DEFAULT 'active', createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS rbac_policy_history (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'global', role TEXT NOT NULL, permissionsJson TEXT NOT NULL, changedBy TEXT, changeSummary TEXT, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS custom_roles (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', roleKey TEXT NOT NULL, label TEXT NOT NULL, baseRole TEXT NOT NULL DEFAULT 'viewer', status TEXT NOT NULL DEFAULT 'active', createdBy TEXT, createdAt TEXT NOT NULL, updatedAt TEXT)",
            "CREATE UNIQUE INDEX IF NOT EXISTS uniq_custom_roles_inst_key ON custom_roles (institutionId, roleKey)",
            "CREATE TABLE IF NOT EXISTS password_history (id TEXT PRIMARY KEY, userId TEXT NOT NULL, passwordHash TEXT NOT NULL, createdAt TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_password_history_user ON password_history (userId, createdAt)",
            "CREATE TABLE IF NOT EXISTS mfa_challenges (id TEXT PRIMARY KEY, userId TEXT NOT NULL, payloadJson TEXT NOT NULL, expiresAt TEXT NOT NULL, createdAt TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS partial_payment_requests (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', branchId TEXT, studentId TEXT NOT NULL, studentName TEXT, userId TEXT, requestedAmount REAL DEFAULT 0, approvedAmount REAL DEFAULT 0, reason TEXT, status TEXT NOT NULL DEFAULT 'requested', decidedBy TEXT, decidedByName TEXT, decidedRole TEXT, decisionNote TEXT, decidedAt TEXT, expiresAt TEXT, createdAt TEXT NOT NULL, updatedAt TEXT)",
            "CREATE INDEX IF NOT EXISTS idx_partial_pay_student ON partial_payment_requests (institutionId, studentId, status)",
            "CREATE TABLE IF NOT EXISTS demo_data_state (institutionId TEXT PRIMARY KEY, activeBatchId TEXT, autoRestoreEnabled INTEGER DEFAULT 1, lastImportedAt TEXT, lastRestoredAt TEXT, lastDeletedAt TEXT, lastRunAt TEXT, lastRunStatus TEXT, lastRunMessage TEXT, nextRestoreAt TEXT, lockOwner TEXT, lockExpiresAt TEXT, createdAt TEXT, updatedAt TEXT)",
            "CREATE TABLE IF NOT EXISTS demo_data_batches (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', label TEXT, source TEXT, actor TEXT, status TEXT DEFAULT 'active', recordCount INTEGER DEFAULT 0, createdAt TEXT, replacedAt TEXT, deletedAt TEXT)",
            "CREATE INDEX IF NOT EXISTS idx_demo_batches_inst ON demo_data_batches (institutionId, status)",
            "CREATE TABLE IF NOT EXISTS demo_data_runs (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', batchId TEXT, runType TEXT NOT NULL, triggerSource TEXT NOT NULL, status TEXT NOT NULL, message TEXT, statsJson TEXT, actor TEXT, startedAt TEXT, completedAt TEXT)",
            "CREATE INDEX IF NOT EXISTS idx_demo_runs_inst ON demo_data_runs (institutionId, completedAt)"
        ];

        foreach ($sqliteTables as $ddl) {
            try {
                $pdo->exec($ddl);
            } catch (Throwable $e) {
                error_log('[Migration SQLite Warning] ' . $e->getMessage() . ' | DDL: ' . substr($ddl, 0, 120));
            }
        }
    }

    // Ensure new columns on pre-existing tables safely (non-destructive)
    $columnsToEnsure = [
        ['institutions', 'appTitle', 'VARCHAR(150) NULL'],
        ['institutions', 'appSubtitle', 'VARCHAR(200) NULL'],
        ['institutions', 'receiptHeader', 'VARCHAR(200) NULL'],
        ['institutions', 'receiptFooter', 'TEXT NULL'],
        ['institutions', 'whatsappSignature', 'VARCHAR(180) NULL'],
        ['institutions', 'beltExamEnabled', 'TINYINT(1) DEFAULT 0'],
        ['institutions', 'notificationPrefsJson', 'LONGTEXT NULL'],
        ['institutions', 'bankName', 'VARCHAR(150) NULL'],
        ['institutions', 'bankAccountName', 'VARCHAR(150) NULL'],
        ['institutions', 'bankAccountNumber', 'VARCHAR(100) NULL'],
        ['institutions', 'bankIfsc', 'VARCHAR(50) NULL'],
        ['institutions', 'upiId', 'VARCHAR(150) NULL'],
        ['institutions', 'paymentInstructions', 'TEXT NULL'],
        ['institutions', 'upiPayeeName', 'VARCHAR(150) NULL'],
        ['institutions', 'upiBrandName', 'VARCHAR(150) NULL'],
        ['institutions', 'upiLogoUrl', 'TEXT NULL'],
        ['institutions', 'upiBranchLabel', 'VARCHAR(150) NULL'],
        ['institutions', 'upiEnabled', 'TINYINT(1) DEFAULT 1'],
        ['institutions', 'bankTransferEnabled', 'TINYINT(1) DEFAULT 1'],
        ['institutions', 'netBankingEnabled', 'TINYINT(1) DEFAULT 1'],
        ['institutions', 'businessCategory', "VARCHAR(50) DEFAULT 'martial_arts'"],
        ['institutions', 'terminologyJson', 'LONGTEXT NULL'],
        ['institutions', 'enabledModulesJson', 'LONGTEXT NULL'],
        ['institutions', 'currency', "VARCHAR(10) DEFAULT 'INR'"],
        ['institutions', 'timezone', "VARCHAR(64) DEFAULT 'Asia/Kolkata'"],
        ['institutions', 'locale', "VARCHAR(20) DEFAULT 'en-IN'"],
        ['institutions', 'loginBackgroundUrl', 'TEXT NULL'],
        ['institutions', 'domain', 'VARCHAR(255) NULL'],
        ['institutions', 'faviconUrl', 'TEXT NULL'],
        ['institutions', 'appIcon', 'TEXT NULL'],

        ['branches', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['branches', 'state', 'VARCHAR(100) NULL'],
        ['branches', 'email', 'VARCHAR(150) NULL'],
        ['branches', 'logoUrl', 'TEXT NULL'],
        ['branches', 'accentColor', 'VARCHAR(20) DEFAULT \'#d90429\''],
        ['branches', 'serialCode', 'VARCHAR(20) NULL'],
        ['branches', 'isDefault', 'TINYINT(1) DEFAULT 0'],
        ['branches', 'sortOrder', 'INT DEFAULT 1'],
        ['branches', 'managerUserId', 'VARCHAR(50) NULL'],
        ['branches', 'paymentConfigJson', 'TEXT NULL'],
        ['branches', 'createdAt', 'VARCHAR(100) NULL'],
        ['branches', 'updatedAt', 'VARCHAR(100) NULL'],

        ['users', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['users', 'phone', 'VARCHAR(50) NULL'],
        ['users', 'branchIdsJson', 'TEXT NULL'],
        ['users', 'designation', 'VARCHAR(100) NULL'],
        ['users', 'department', 'VARCHAR(100) NULL'],
        ['users', 'joiningDate', 'VARCHAR(50) NULL'],
        ['users', 'avatar', 'TEXT NULL'],
        ['users', 'updatedAt', 'VARCHAR(100) NULL'],
        ['users', 'lastLoginAt', 'VARCHAR(100) NULL'],
        ['users', 'permissions', 'TEXT NULL'],
        ['users', 'userPermissionsJson', 'TEXT NULL'],
        ['users', 'isSystemReserved', 'TINYINT(1) DEFAULT 0'],
        ['users', 'mustChangePassword', 'TINYINT(1) DEFAULT 0'],
        ['users', 'passwordChangedAt', 'VARCHAR(100) NULL'],
        ['users', 'monthlySalary', 'DECIMAL(10,2) DEFAULT 0'],
        ['users', 'staffId', 'VARCHAR(50) NULL'],
        ['users', 'retiredAt', 'VARCHAR(100) NULL'],
        ['users', 'retiredBy', 'VARCHAR(100) NULL'],
        ['users', 'linkedStudentId', 'VARCHAR(50) NULL'],
        ['users', 'approvalStatus', 'VARCHAR(30) DEFAULT \'approved\''],
        ['users', 'signupSource', 'VARCHAR(30) NULL'],
        ['users', 'oauthIssuer', 'VARCHAR(255) NULL'],
        ['users', 'oauthSubject', 'VARCHAR(255) NULL'],
        ['users', 'approvedBy', 'VARCHAR(100) NULL'],
        ['users', 'approvedAt', 'VARCHAR(100) NULL'],
        ['users', 'rejectedBy', 'VARCHAR(100) NULL'],
        ['users', 'rejectedAt', 'VARCHAR(100) NULL'],
        ['users', 'rejectionReason', 'TEXT NULL'],
        ['users', 'failedLoginCount', 'INT DEFAULT 0'],
        ['users', 'lockedUntil', 'VARCHAR(100) NULL'],
        ['users', 'mfaSecret', 'VARCHAR(120) NULL'],
        ['users', 'mfaEnabled', 'TINYINT(1) DEFAULT 0'],
        ['users', 'mfaEnabledAt', 'VARCHAR(100) NULL'],

        ['whatsapp_configs', 'senderName', 'VARCHAR(150) NULL'],
        ['whatsapp_configs', 'messageSignature', 'VARCHAR(180) NULL'],
        ['whatsapp_configs', 'consentRequired', 'TINYINT(1) DEFAULT 1'],
        ['whatsapp_configs', 'notificationPrefsJson', 'LONGTEXT NULL'],
        ['whatsapp_configs', 'connectedDevice', 'VARCHAR(150) NULL'],
        ['whatsapp_configs', 'connectedAccount', 'VARCHAR(150) NULL'],
        ['whatsapp_configs', 'connectedPhone', 'VARCHAR(50) NULL'],

        ['students', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['students', 'bloodGroup', 'VARCHAR(20) NULL'],
        ['students', 'documentsJson', 'TEXT NULL'],
        ['students', 'dueAmount', 'DECIMAL(10,2) DEFAULT 0'],
        ['students', 'feeStatus', 'VARCHAR(50) DEFAULT \'current\''],
        ['students', 'updatedAt', 'VARCHAR(100) NULL'],
        ['students', 'notes', 'TEXT NULL'],
        ['students', 'medicalNotes', 'TEXT NULL'],
        ['students', 'membershipPlan', 'VARCHAR(50) DEFAULT \'Monthly\''],
        ['students', 'admissionRef', 'VARCHAR(50) NULL'],

        ['attendance', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['attendance', 'checkInAt', 'VARCHAR(100) NULL'],
        ['attendance', 'correctedBy', 'VARCHAR(100) NULL'],
        ['attendance', 'correctionReason', 'TEXT NULL'],
        ['attendance', 'notes', 'TEXT NULL'],
        ['attendance', 'updatedAt', 'VARCHAR(100) NULL'],

        ['financials', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['financials', 'feeType', 'VARCHAR(50) DEFAULT \'tuition\''],
        ['financials', 'referenceKey', 'VARCHAR(100) NULL'],
        ['financials', 'createdBy', 'VARCHAR(100) NULL'],
        ['financials', 'origAmount', 'DECIMAL(10,2) DEFAULT 0'],
        ['financials', 'dueDate', 'VARCHAR(50) NULL'],

        ['expenses', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['expenses', 'vendorId', 'VARCHAR(50) NULL'],
        ['expenses', 'receiptData', 'TEXT NULL'],
        ['expenses', 'approvalStatus', 'VARCHAR(50) DEFAULT \'approved\''],
        ['expenses', 'approvedBy', 'VARCHAR(100) NULL'],
        ['expenses', 'approvedAt', 'VARCHAR(100) NULL'],
        ['expenses', 'createdBy', 'VARCHAR(100) NULL'],

        ['staff_salaries', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['staff_salaries', 'createdBy', 'VARCHAR(100) NULL'],

        ['pending_admissions', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['pending_admissions', 'formId', 'VARCHAR(50) NULL'],
        ['pending_admissions', 'bloodGroup', 'VARCHAR(20) NULL'],
        ['pending_admissions', 'admissionDate', 'VARCHAR(50) NULL'],
        ['pending_admissions', 'submittedAt', 'VARCHAR(100) NULL'],

        ['belt_exams', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['belt_exams', 'formId', 'VARCHAR(50) NULL'],
        ['belt_exams', 'approvedBy', 'VARCHAR(150) NULL'],
        ['belt_exams', 'approvedAt', 'VARCHAR(100) NULL'],
        ['belt_exams', 'rejectedBy', 'VARCHAR(150) NULL'],
        ['belt_exams', 'rejectedAt', 'VARCHAR(100) NULL'],
        ['belt_exams', 'rejectionReason', 'TEXT NULL'],

        ['email_logs', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['email_logs', 'branchId', 'VARCHAR(50) DEFAULT \'HQ\''],
        ['email_logs', 'profileId', 'VARCHAR(50) NULL'],
        ['email_logs', 'retryCount', 'INTEGER DEFAULT 0'],
        ['email_logs', 'nextRetryAt', 'VARCHAR(100) NULL'],
        ['email_logs', 'metaJson', 'TEXT NULL'],

        ['activity_logs', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['activity_logs', 'branchId', 'VARCHAR(50) DEFAULT \'HQ\''],
        ['activity_logs', 'userId', 'VARCHAR(50) NULL'],
        ['activity_logs', 'isPrivateRoot', 'TINYINT(1) DEFAULT 0'],

        ['audit_logs', 'isPrivateRoot', 'TINYINT(1) DEFAULT 0'],
        ['audit_logs', 'actorName', 'VARCHAR(150) NULL'],
        ['audit_logs', 'status', "VARCHAR(20) DEFAULT 'success'"],
        ['audit_logs', 'timezone', 'VARCHAR(64) NULL'],

        ['notifications', 'isRead', 'TINYINT(1) DEFAULT 0'],
        ['notifications', 'readAt', 'VARCHAR(100) NULL'],
        ['notifications', 'emailHtml', 'TEXT NULL'],

        ['sessions', 'institutionId', 'VARCHAR(50) DEFAULT \'inst_default\''],
        ['sessions', 'activeBranchId', 'VARCHAR(50) NULL'],
        ['sessions', 'ipAddress', 'VARCHAR(60) NULL'],
        ['sessions', 'userAgent', 'VARCHAR(255) NULL'],
        ['sessions', 'expiresAt', 'VARCHAR(100) NULL'],

        ['support_tickets', 'screenshot', 'TEXT NULL'],
        ['support_tickets', 'assignedRole', 'VARCHAR(50) NULL'],
        ['support_tickets', 'escalationLevel', 'INT DEFAULT 0'],
        ['support_tickets', 'escalatedBy', 'VARCHAR(100) NULL'],
        ['support_tickets', 'escalatedAt', 'VARCHAR(100) NULL'],

        ['students', 'batchId', 'VARCHAR(50) NULL'],
        ['students', 'levelLabel', 'VARCHAR(100) NULL'],
        ['students', 'coachUserId', 'VARCHAR(50) NULL'],
        ['students', 'membershipExpiresAt', 'VARCHAR(50) NULL'],
        ['financials', 'verificationStatus', "VARCHAR(30) DEFAULT 'verified'"],
        ['financials', 'verifiedAt', 'VARCHAR(100) NULL'],
        ['financials', 'verifiedBy', 'VARCHAR(100) NULL'],
        ['financials', 'periodType', 'VARCHAR(30) NULL'],
        ['training_schedules', 'batchId', 'VARCHAR(50) NULL'],
        ['training_schedules', 'coachUserId', 'VARCHAR(50) NULL'],
        ['training_schedules', 'capacity', 'INT DEFAULT 0'],
        ['payment_orders', 'memberConfirmedAt', 'VARCHAR(100) NULL'],
        ['institutions', 'feePlansJson', 'TEXT NULL'],
        ['institutions', 'taxEnabled', 'TINYINT(1) DEFAULT 0'],
        ['institutions', 'taxLabel', 'VARCHAR(30) NULL'],
        ['institutions', 'taxId', 'VARCHAR(40) NULL'],
        ['institutions', 'taxRate', 'DECIMAL(6,2) DEFAULT 0'],
        ['institutions', 'legalName', 'VARCHAR(150) NULL'],
        ['financials', 'taxLabel', 'VARCHAR(30) NULL'],
        ['financials', 'taxId', 'VARCHAR(40) NULL'],
        ['financials', 'taxRate', 'DECIMAL(6,2) DEFAULT 0'],
        ['financials', 'taxableAmount', 'DECIMAL(12,2) NULL'],
        ['financials', 'taxAmount', 'DECIMAL(12,2) DEFAULT 0'],
        ['payment_orders', 'partialApprovalId', 'VARCHAR(50) NULL'],
        ['students', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['students', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['attendance', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['attendance', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['financials', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['financials', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['vendors', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['vendors', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['expenses', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['expenses', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['training_schedules', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['training_schedules', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['training_batches', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['training_batches', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['batch_members', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['batch_members', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['enquiries', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['enquiries', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['belt_exams', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['belt_exams', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['pending_admissions', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['pending_admissions', 'demoBatchId', 'VARCHAR(80) NULL'],
        ['financial_ledger', 'isDemo', 'TINYINT(1) DEFAULT 0'],
        ['financial_ledger', 'demoBatchId', 'VARCHAR(80) NULL'],
    ];

    $existingColsCache = [];
    foreach ($columnsToEnsure as [$table, $col, $def]) {
        if (!isset($existingColsCache[$table])) {
            $existingColsCache[$table] = getTableColumns($pdo, $table, $driver);
        }
        if (!in_array(strtolower($col), $existingColsCache[$table], true)) {
            $colDef = $driver === 'sqlite' ? preg_replace('/DECIMAL\([^)]+\)/i', 'REAL', $def) : $def;
            try {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$colDef}");
                $existingColsCache[$table][] = strtolower($col);
            } catch (Throwable $e) {
                // "duplicate column" is expected on concurrent requests; surface anything else.
                if (!preg_match('/duplicate column|already exists/i', $e->getMessage())) {
                    error_log("[Migration Column {$table}.{$col}] " . $e->getMessage());
                }
            }
        }
    }

    oxyfitMigrateAttendanceUniqueIndexes($pdo, $driver);

    // Upgrade legacy plaintext cron_secret to encrypted storage (non-destructive).
    try {
        if (!function_exists('oxyfitGetCronSecret')) {
            require_once __DIR__ . '/functions.php';
        }
        $cronRaw = (string)$pdo->query("SELECT `value` FROM config WHERE `key` = 'cron_secret' LIMIT 1")->fetchColumn();
        if ($cronRaw !== '' && function_exists('isEncryptedSecret') && !isEncryptedSecret($cronRaw) && function_exists('oxyfitStoreCronSecret')) {
            $plain = function_exists('oxyfitDecryptSecret') ? oxyfitDecryptSecret($cronRaw) : $cronRaw;
            if ($plain === '') {
                $plain = $cronRaw;
            }
            oxyfitStoreCronSecret($pdo, $plain);
        }
    } catch (Throwable $cronEncErr) {
        error_log('[Migration Cron Secret] ' . $cronEncErr->getMessage());
    }

    // Security + dynamic RBAC tables (MySQL) — SQLite counterparts created above.
    $securityDdls = $driver === 'mysql' ? [
        "CREATE TABLE IF NOT EXISTS `password_history` (
            `id` VARCHAR(80) NOT NULL PRIMARY KEY,
            `userId` VARCHAR(80) NOT NULL,
            `passwordHash` VARCHAR(255) NOT NULL,
            `createdAt` VARCHAR(100) NOT NULL,
            INDEX `idx_password_history_user` (`userId`, `createdAt`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `mfa_challenges` (
            `id` VARCHAR(80) NOT NULL PRIMARY KEY,
            `userId` VARCHAR(80) NOT NULL,
            `payloadJson` LONGTEXT NOT NULL,
            `expiresAt` VARCHAR(100) NOT NULL,
            `createdAt` VARCHAR(100) NOT NULL,
            INDEX `idx_mfa_challenges_user` (`userId`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `custom_roles` (
            `id` VARCHAR(80) NOT NULL PRIMARY KEY,
            `institutionId` VARCHAR(80) NOT NULL DEFAULT 'inst_default',
            `roleKey` VARCHAR(64) NOT NULL,
            `label` VARCHAR(120) NOT NULL,
            `baseRole` VARCHAR(40) NOT NULL DEFAULT 'viewer',
            `status` VARCHAR(20) NOT NULL DEFAULT 'active',
            `createdBy` VARCHAR(100) NULL,
            `createdAt` VARCHAR(100) NOT NULL,
            `updatedAt` VARCHAR(100) NULL,
            UNIQUE KEY `uniq_custom_roles_inst_key` (`institutionId`, `roleKey`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `demo_data_state` (
            `institutionId` VARCHAR(50) NOT NULL PRIMARY KEY,
            `activeBatchId` VARCHAR(80) NULL,
            `autoRestoreEnabled` TINYINT(1) DEFAULT 1,
            `lastImportedAt` VARCHAR(100) NULL,
            `lastRestoredAt` VARCHAR(100) NULL,
            `lastDeletedAt` VARCHAR(100) NULL,
            `lastRunAt` VARCHAR(100) NULL,
            `lastRunStatus` VARCHAR(20) NULL,
            `lastRunMessage` TEXT NULL,
            `nextRestoreAt` VARCHAR(100) NULL,
            `lockOwner` VARCHAR(120) NULL,
            `lockExpiresAt` VARCHAR(100) NULL,
            `createdAt` VARCHAR(100) NULL,
            `updatedAt` VARCHAR(100) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `demo_data_batches` (
            `id` VARCHAR(80) NOT NULL PRIMARY KEY,
            `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
            `label` VARCHAR(180) NULL,
            `source` VARCHAR(60) NULL,
            `actor` VARCHAR(120) NULL,
            `status` VARCHAR(20) DEFAULT 'active',
            `recordCount` INT DEFAULT 0,
            `createdAt` VARCHAR(100) NULL,
            `replacedAt` VARCHAR(100) NULL,
            `deletedAt` VARCHAR(100) NULL,
            INDEX `idx_demo_batches_inst` (`institutionId`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS `demo_data_runs` (
            `id` VARCHAR(100) NOT NULL PRIMARY KEY,
            `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
            `batchId` VARCHAR(80) NULL,
            `runType` VARCHAR(40) NOT NULL,
            `triggerSource` VARCHAR(40) NOT NULL,
            `status` VARCHAR(20) NOT NULL,
            `message` TEXT NULL,
            `statsJson` LONGTEXT NULL,
            `actor` VARCHAR(120) NULL,
            `startedAt` VARCHAR(100) NULL,
            `completedAt` VARCHAR(100) NULL,
            INDEX `idx_demo_runs_inst` (`institutionId`, `completedAt`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] : [
        "CREATE TABLE IF NOT EXISTS custom_roles (id TEXT PRIMARY KEY, institutionId TEXT NOT NULL DEFAULT 'inst_default', roleKey TEXT NOT NULL, label TEXT NOT NULL, baseRole TEXT NOT NULL DEFAULT 'viewer', status TEXT NOT NULL DEFAULT 'active', createdBy TEXT, createdAt TEXT NOT NULL, updatedAt TEXT)",
        "CREATE UNIQUE INDEX IF NOT EXISTS uniq_custom_roles_inst_key ON custom_roles (institutionId, roleKey)",
    ];
    foreach ($securityDdls as $ddl) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e) {
            error_log('[Migration Security DDL] ' . $e->getMessage());
        }
    }

    seedDefaultSystemData($pdo);
}

/**
 * Normalise attendance uniqueness to (institutionId, <person>, date).
 * Earlier builds keyed the unique index on branchId too, which allowed the same
 * student/staff member to be marked twice on one day after a branch transfer.
 * De-duplicates legacy rows (keeping the most recently updated) before rebuilding
 * the index, so the migration is safe on existing databases.
 */
function oxyfitMigrateAttendanceUniqueIndexes(PDO $pdo, $driver) {
    $specs = [
        ['table' => 'attendance', 'column' => 'studentId', 'index' => 'uniq_att_student_date'],
        ['table' => 'staff_attendance', 'column' => 'staffId', 'index' => 'uniq_staff_att_date'],
    ];

    foreach ($specs as $spec) {
        $table = $spec['table'];
        $col = $spec['column'];
        $indexName = $spec['index'];

        // 1. De-duplicate any legacy rows sharing (institutionId, <col>, date).
        try {
            $dupGroups = $pdo->query(
                "SELECT institutionId, `{$col}` AS personId, date, COUNT(*) AS c
                 FROM `{$table}`
                 GROUP BY institutionId, `{$col}`, date
                 HAVING COUNT(*) > 1"
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($dupGroups as $g) {
                $sel = $pdo->prepare(
                    "SELECT id FROM `{$table}`
                     WHERE institutionId = ? AND `{$col}` = ? AND date = ?
                     ORDER BY COALESCE(updatedAt, createdAt, '') DESC, id DESC"
                );
                $sel->execute([$g['institutionId'], $g['personId'], $g['date']]);
                $ids = $sel->fetchAll(PDO::FETCH_COLUMN);
                if (count($ids) < 2) continue;
                array_shift($ids); // keep the most recently updated row
                $del = $pdo->prepare("DELETE FROM `{$table}` WHERE id = ?");
                foreach ($ids as $dupId) {
                    $del->execute([$dupId]);
                }
            }
        } catch (Throwable $e) {
            error_log("[Migration Dedup {$table}] " . $e->getMessage());
        }

        // 2. Rebuild the unique index if it still includes branchId / is missing.
        try {
            $needsRebuild = true;
            if ($driver === 'sqlite') {
                $idxList = $pdo->query("PRAGMA index_list(`{$table}`)")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($idxList as $idx) {
                    if (($idx['name'] ?? '') === $indexName && !empty($idx['unique'])) {
                        $info = $pdo->query("PRAGMA index_info(`{$indexName}`)")->fetchAll(PDO::FETCH_ASSOC);
                        $cols = array_map(static fn($r) => (string)$r['name'], $info);
                        $needsRebuild = ($cols !== ['institutionId', $col, 'date']);
                    }
                }
                if ($needsRebuild) {
                    $pdo->exec("DROP INDEX IF EXISTS `{$indexName}`");
                    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS `{$indexName}` ON `{$table}` (institutionId, `{$col}`, date)");
                }
            } else {
                $idxRows = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $pdo->quote($indexName))->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($idxRows)) {
                    usort($idxRows, static fn($a, $b) => ((int)$a['Seq_in_index']) <=> ((int)$b['Seq_in_index']));
                    $cols = array_map(static fn($r) => (string)$r['Column_name'], $idxRows);
                    $needsRebuild = ($cols !== ['institutionId', $col, 'date']);
                }
                if ($needsRebuild) {
                    if (!empty($idxRows)) {
                        $pdo->exec("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`");
                    }
                    $pdo->exec("ALTER TABLE `{$table}` ADD UNIQUE KEY `{$indexName}` (institutionId, `{$col}`, date)");
                }
            }
        } catch (Throwable $e) {
            error_log("[Migration Index {$table}] " . $e->getMessage());
        }
    }
}

function inspectSchemaAgainstCodebase(PDO $pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $requiredTables = [
        'config' => ['key', 'value'],
        'institutions' => ['id', 'name', 'code', 'email', 'phone', 'appTitle', 'appSubtitle', 'beltExamEnabled', 'businessCategory', 'terminologyJson', 'enabledModulesJson', 'bankName', 'bankAccountNumber', 'upiId', 'upiPayeeName', 'upiBrandName', 'upiLogoUrl', 'upiBranchLabel', 'upiEnabled', 'bankTransferEnabled', 'netBankingEnabled', 'status'],
        'branches' => ['id', 'institutionId', 'name', 'code', 'serialCode', 'isDefault', 'sortOrder', 'status'],
        'users' => ['id', 'institutionId', 'username', 'password', 'name', 'email', 'role', 'branchId', 'branchIdsJson', 'status', 'userPermissionsJson', 'isSystemReserved', 'staffId', 'linkedStudentId', 'failedLoginCount', 'lockedUntil', 'mfaEnabled'],
        'password_history' => ['id', 'userId', 'passwordHash', 'createdAt'],
        'mfa_challenges' => ['id', 'userId', 'payloadJson', 'expiresAt', 'createdAt'],
        'user_branches' => ['id', 'userId', 'institutionId', 'branchId'],
        'students' => ['id', 'institutionId', 'studentId', 'name', 'belt', 'phone', 'email', 'branchId', 'accountStatus', 'membershipPlan'],
        'attendance' => ['id', 'institutionId', 'date', 'studentId', 'branchId', 'status'],
        'staff_attendance' => ['id', 'institutionId', 'branchId', 'staffId', 'date', 'status'],
        'financials' => ['id', 'institutionId', 'invoiceId', 'studentId', 'branchId', 'amount', 'finalPaid', 'status'],
        'vendors' => ['id', 'institutionId', 'branchId', 'name', 'status'],
        'expenses' => ['id', 'institutionId', 'expenseId', 'amount', 'branchId', 'approvalStatus'],
        'staff_salaries' => ['id', 'institutionId', 'invoiceId', 'staffId', 'branchId', 'paidAmount'],
        'financial_ledger' => ['id', 'institutionId', 'branchId', 'entryNo', 'entryType', 'amount'],
        'application_forms' => ['id', 'institutionId', 'branchId', 'slug', 'title', 'formType', 'status'],
        'custom_applications' => ['id', 'applicationId', 'formId', 'institutionId', 'branchId', 'applicantName', 'status'],
        'pending_admissions' => ['id', 'institutionId', 'applicationId', 'name', 'phone', 'branchId', 'status'],
        'belt_exams' => ['id', 'institutionId', 'examAppId', 'studentId', 'dojoBranch', 'status'],
        'smtp_profiles' => ['id', 'institutionId', 'name', 'host', 'port'],
        'email_templates' => ['id', 'institutionId', 'code', 'name', 'subject', 'bodyHtml'],
        'email_logs' => ['id', 'institutionId', 'branchId', 'targetEmail', 'status'],
        'whatsapp_configs' => ['id', 'institutionId', 'provider', 'connectionStatus', 'status'],
        'whatsapp_logs' => ['id', 'institutionId', 'branchId', 'recipientPhone', 'status'],
        'job_queue' => ['id', 'institutionId', 'branchId', 'jobType', 'status'],
        'activity_logs' => ['id', 'institutionId', 'branchId', 'title', 'timestamp', 'isPrivateRoot'],
        'audit_logs' => ['id', 'institutionId', 'branchId', 'module', 'action', 'summary', 'isPrivateRoot', 'createdAt'],
        'sessions' => ['token', 'institutionId', 'activeBranchId', 'userJson', 'expiresAt'],
        'rate_limits' => ['rateKey', 'hits', 'windowStart'],
        'password_resets' => ['id', 'userId', 'institutionId', 'tokenHash', 'expiresAt', 'usedAt', 'requestedBy', 'createdAt'],
        'rbac_policies' => ['id', 'institutionId', 'role', 'permissionsJson'],
        'message_templates' => ['id', 'institutionId', 'code', 'name', 'subject'],
        'notifications' => ['id', 'institutionId', 'branchId', 'eventCode', 'channel'],
        'automation_workflows' => ['id', 'institutionId', 'branchId', 'name', 'triggerEvent'],
        'workflow_execution_logs' => ['id', 'workflowId', 'institutionId', 'targetKey', 'status'],
        'version_history' => ['id', 'version', 'title', 'releasedAt'],
        'training_schedules' => ['id', 'institutionId', 'branchId', 'dayOfWeek', 'startTime', 'endTime', 'sessionTitle'],
        'payment_orders' => ['id', 'institutionId', 'referenceKey', 'provider', 'providerOrderId', 'providerTransactionId', 'status', 'orderAmount', 'finalPaid', 'recordedInvoiceId', 'expiresAt'],
        'support_tickets' => ['id', 'ticketId', 'institutionId', 'branchId', 'subject', 'status', 'escalationLevel', 'assignedRole'],
        'support_ticket_events' => ['id', 'ticketId', 'institutionId', 'action', 'createdAt'],
        'enquiries' => ['id', 'enquiryId', 'institutionId', 'branchId', 'name', 'status', 'createdAt'],
        'enquiry_activities' => ['id', 'enquiryId', 'institutionId', 'activityType', 'createdAt'],
        'training_batches' => ['id', 'institutionId', 'branchId', 'name', 'status'],
        'batch_members' => ['id', 'institutionId', 'batchId', 'studentId'],
        'equipment_assets' => ['id', 'institutionId', 'branchId', 'name', 'status'],
        'facilities' => ['id', 'institutionId', 'branchId', 'name', 'status'],
        'rbac_policy_history' => ['id', 'institutionId', 'role', 'permissionsJson', 'createdAt'],
        'custom_roles' => ['id', 'institutionId', 'roleKey', 'label', 'baseRole', 'status', 'createdAt'],
        'demo_data_state' => ['institutionId', 'activeBatchId', 'autoRestoreEnabled', 'lastRestoredAt', 'nextRestoreAt'],
        'demo_data_batches' => ['id', 'institutionId', 'status', 'recordCount', 'createdAt'],
        'demo_data_runs' => ['id', 'institutionId', 'runType', 'triggerSource', 'status', 'startedAt', 'completedAt']
    ];

    $existingTables = [];
    try {
        if ($driver === 'sqlite') {
            $existingTables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $existingTables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (Throwable $e) {}
    $existingMap = array_flip(array_map('strtolower', $existingTables));

    $missingTables = [];
    $missingColumns = [];
    foreach ($requiredTables as $tbl => $cols) {
        if (!isset($existingMap[strtolower($tbl)])) {
            $missingTables[] = $tbl;
            continue;
        }
        $actualCols = getTableColumns($pdo, $tbl, $driver);
        foreach ($cols as $col) {
            if (!in_array(strtolower($col), $actualCols, true)) {
                $missingColumns[] = "{$tbl}.{$col}";
            }
        }
    }

    return [
        'existingCount' => count($existingTables),
        'missingTables' => $missingTables,
        'missingColumns' => $missingColumns,
        'needsMigration' => !empty($missingTables) || !empty($missingColumns)
    ];
}

function getTableColumns(PDO $pdo, $table, $driver) {
    $cols = [];
    try {
        if ($driver === 'sqlite') {
            $rows = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $cols[] = strtolower($r['name']);
            }
        } else {
            $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $cols[] = strtolower($r['Field']);
            }
        }
    } catch (Throwable $e) {}
    return $cols;
}

function seedDefaultSystemData(PDO $pdo) {
    $now = date('c');

    // 1. Ensure default institution exists
    $instCount = (int)$pdo->query("SELECT COUNT(*) FROM institutions")->fetchColumn();
    if ($instCount === 0) {
        $stmt = $pdo->prepare("INSERT INTO institutions (id, name, code, email, phone, address, city, state, logoUrl, primaryColor, plan, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            'inst_default',
            'OxyFit',
            'OXYFIT',
            '',
            '',
            '',
            '',
            '',
            'assets/oxyfit-logo.png',
            '#d90429',
            'enterprise',
            'active',
            $now,
            $now
        ]);
    }

    // 2. Import legacy db.json records once if SQL users table is empty
    $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($userCount === 0) {
        $jsonFile = defined('JSON_DB_FILE') ? JSON_DB_FILE : (__DIR__ . '/../db.json');
        if (file_exists($jsonFile)) {
            $raw = json_decode(file_get_contents($jsonFile), true);
            if (is_array($raw)) {
                importLegacyJsonIntoSql($pdo, $raw);
            }
        }
    }

    // 2b. Ensure single Root Core Admin ('root') & single Reserved Default Admin ('admin') cleanly without hardcoded passwords
    ensureReservedAccounts($pdo);

    // Normalize only known legacy role keys onto the canonical 8-role model.
    // Unknown roles are never silently rewritten or deleted (that would destroy
    // custom data); they are logged and left untouched for manual review.
    try {
        $legacyUserRoleMap = [
            'super_admin' => 'root',
            'tenant_admin' => 'admin',
            'manager' => 'global_manager',
            'branch_admin' => 'branch_manager',
            'staff' => 'instructor',
            'instructur' => 'instructor',
            'student' => 'member',
            'candidate' => 'member',
        ];
        $updUserRole = $pdo->prepare("UPDATE users SET role = ? WHERE LOWER(TRIM(role)) = ?");
        foreach ($legacyUserRoleMap as $legacy => $canonical) {
            $updUserRole->execute([$canonical, $legacy]);
        }
        // Backfill approvalStatus for pre-existing accounts: any account that existed
        // before the approval workflow was introduced is treated as already approved.
        try {
            $pdo->exec("UPDATE users SET approvalStatus = 'approved' WHERE approvalStatus IS NULL OR TRIM(approvalStatus) = ''");
        } catch (Throwable $e2) {}
        // Record how each account was created so only public self-sign-ups appear in Member Approvals.
        try {
            $pdo->exec("UPDATE users SET signupSource = 'google' WHERE signupSource IS NULL AND EXISTS (SELECT 1 FROM user_approval_events e WHERE e.userId = users.id AND e.action = 'registered')");
            $pdo->exec("UPDATE users SET signupSource = 'oidc' WHERE signupSource IS NULL AND EXISTS (SELECT 1 FROM audit_logs a WHERE a.entityId = users.id AND a.action = 'oidc_member_provisioned')");
            $pdo->exec("UPDATE users SET signupSource = 'self' WHERE signupSource IS NULL AND LOWER(COALESCE(approvalStatus, '')) IN ('pending', 'rejected')");
            $pdo->exec("UPDATE users SET signupSource = 'staff' WHERE signupSource IS NULL");
        } catch (Throwable $e3) {}
        $unknownRoles = $pdo->query(
            "SELECT DISTINCT role FROM users WHERE LOWER(TRIM(COALESCE(role, ''))) NOT IN ('root', 'admin', 'global_manager', 'branch_manager', 'receptionist', 'instructor', 'viewer', 'member')"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($unknownRoles)) {
            error_log('[Migration Role Warning] Unrecognised user role keys preserved for review: ' . implode(', ', array_map('strval', $unknownRoles)));
        }
    } catch (Throwable $e) {
        error_log('[Migration Role Error] ' . $e->getMessage());
    }

    // 3. Ensure default HQ branch exists with serialCode B001 & default ordering
    $branchCount = (int)$pdo->query("SELECT COUNT(*) FROM branches")->fetchColumn();
    if ($branchCount === 0) {
        $stmt = $pdo->prepare("INSERT INTO branches (id, institutionId, name, code, city, state, address, phone, email, serialCode, isDefault, sortOrder, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1, ?, ?, ?)");
        $stmt->execute([
            'HQ',
            'inst_default',
            'Main Branch',
            'HQ',
            '',
            '',
            '',
            '',
            '',
            'B001',
            'active',
            $now,
            $now
        ]);
    } else {
        try {
            // Back-fill stable serialCode for every branch still missing one (per institution order).
            try {
                $idCfg = function_exists('getEcosystemIdConfig') ? getEcosystemIdConfig($pdo) : ['branchPrefix' => 'B', 'branchDigits' => 3];
                $bPrefix = (string)($idCfg['branchPrefix'] ?? 'B');
                $bDigits = max(1, min(5, (int)($idCfg['branchDigits'] ?? 3)));
                $instForSerial = $pdo->query("SELECT DISTINCT institutionId FROM branches")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($instForSerial as $serialInst) {
                    $listStmt = $pdo->prepare("SELECT id, serialCode FROM branches WHERE institutionId = ? ORDER BY CASE WHEN UPPER(code) = 'HQ' OR id = 'HQ' THEN 0 ELSE 1 END ASC, COALESCE(sortOrder, 999) ASC, createdAt ASC, id ASC");
                    $listStmt->execute([$serialInst]);
                    $idx = 0;
                    foreach ($listStmt->fetchAll(PDO::FETCH_ASSOC) as $brRow) {
                        $idx++;
                        if (!empty($brRow['serialCode'])) {
                            continue;
                        }
                        $serial = $bPrefix . str_pad((string)$idx, $bDigits, '0', STR_PAD_LEFT);
                        $pdo->prepare("UPDATE branches SET serialCode = ? WHERE id = ?")->execute([$serial, $brRow['id']]);
                    }
                }
            } catch (Throwable $serialFillErr) {
                error_log('[Migration serialCode backfill] ' . $serialFillErr->getMessage());
            }
            // Ensure top branch per institution is always marked default when none is marked or single branch exists
            $instIds = $pdo->query("SELECT DISTINCT institutionId FROM branches")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($instIds as $bInst) {
                $rows = $pdo->prepare("SELECT id, isDefault, sortOrder FROM branches WHERE institutionId = ? ORDER BY isDefault DESC, COALESCE(sortOrder, 999) ASC, CASE WHEN UPPER(code) = 'HQ' THEN 0 ELSE 1 END ASC, name ASC");
                $rows->execute([$bInst]);
                $bList = $rows->fetchAll(PDO::FETCH_ASSOC);
                if (count($bList) === 1) {
                    $pdo->prepare("UPDATE branches SET isDefault = 1, sortOrder = 1 WHERE id = ? AND institutionId = ?")->execute([$bList[0]['id'], $bInst]);
                } elseif (count($bList) > 1) {
                    $hasDefault = false;
                    foreach ($bList as $brRow) {
                        if ((int)($brRow['isDefault'] ?? 0) === 1) { $hasDefault = true; break; }
                    }
                    if (!$hasDefault) {
                        $pdo->prepare("UPDATE branches SET isDefault = 1, sortOrder = 1 WHERE id = ? AND institutionId = ?")->execute([$bList[0]['id'], $bInst]);
                    }
                    $idx = 1;
                    foreach ($bList as $brRow) {
                        $pdo->prepare("UPDATE branches SET sortOrder = ? WHERE id = ? AND institutionId = ?")->execute([$idx++, $brRow['id'], $bInst]);
                    }
                }
            }
        } catch (Throwable $e) {}
    }

    // 4. Default configs & granular RBAC matrix (Industry-Standard Roles; branch_admin removed in favor of branch_manager)
    $tenantFullPerms = [
        'dashboard' => ['view'],
        'branches' => ['view', 'edit', 'manage'],
        'users' => ['view', 'create', 'edit', 'manage'],
        'rbac' => ['view', 'manage', 'configure'],
        'students' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage'],
        'members' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage'],
        'attendance' => ['view', 'create', 'edit', 'approve', 'export', 'manage'],
        'schedules' => ['view', 'create', 'edit', 'delete', 'manage'],
        'batches' => ['view', 'create', 'edit', 'delete', 'manage'],
        'idcards' => ['view', 'create', 'export'],
        'applications' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage', 'configure'],
        'enquiries' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage'],
        'exams' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage', 'configure'],
        'financials' => ['view', 'view_income', 'create', 'edit', 'approve', 'export', 'manage', 'verify', 'refund', 'reconcile', 'print'],
        'expenses' => ['view', 'create', 'edit', 'delete', 'approve', 'reject', 'export', 'manage'],
        'ledger' => ['view', 'export'],
        'equipment' => ['view', 'create', 'edit', 'delete', 'manage'],
        'communications' => ['view', 'create', 'edit', 'manage', 'configure'],
        'workflows' => ['view', 'create', 'edit', 'delete', 'manage', 'configure'],
        'reports' => ['view', 'export'],
        'audit_logs' => ['view', 'export'],
        'support' => ['view', 'create', 'edit', 'manage'],
        'settings' => ['view', 'configure']
    ];
    $defaultGranularMatrix = [
        'root' => ['*'],
        'admin' => $tenantFullPerms,
        'global_manager' => [
            'dashboard' => ['view'],
            'branches' => ['view', 'edit'],
            'users' => ['view', 'create', 'edit'],
            'students' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'members' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'attendance' => ['view', 'create', 'edit', 'approve', 'export', 'manage'],
            'schedules' => ['view', 'create', 'edit', 'delete', 'manage'],
            'batches' => ['view', 'create', 'edit', 'manage'],
            'idcards' => ['view', 'create', 'export'],
            'applications' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage', 'configure'],
            'enquiries' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'exams' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage', 'configure'],
            'financials' => ['view', 'view_income', 'create', 'edit', 'approve', 'export', 'manage', 'verify'],
            'expenses' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'ledger' => ['view', 'export'],
            'equipment' => ['view', 'create', 'edit', 'manage'],
            'communications' => ['view', 'create', 'manage'],
            'workflows' => ['view', 'create', 'manage'],
            'support' => ['view', 'create', 'edit', 'manage'],
            'reports' => ['view', 'export'],
            'audit_logs' => ['view']
        ],
        'branch_manager' => [
            'dashboard' => ['view'],
            'branches' => ['view'],
            'users' => ['view', 'create', 'edit'],
            'students' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'members' => ['view', 'create', 'edit', 'approve', 'reject', 'export', 'manage'],
            'attendance' => ['view', 'create', 'edit', 'approve', 'export', 'manage'],
            'schedules' => ['view', 'create', 'edit', 'manage'],
            'batches' => ['view', 'create', 'edit', 'manage'],
            'idcards' => ['view', 'create', 'export'],
            'applications' => ['view', 'create', 'edit', 'approve', 'reject', 'export'],
            'enquiries' => ['view', 'create', 'edit', 'approve', 'reject', 'export'],
            'exams' => ['view', 'create', 'edit', 'approve', 'reject', 'export'],
            'financials' => ['view', 'view_income', 'create', 'edit', 'export', 'verify'],
            'expenses' => ['view', 'create', 'edit', 'export'],
            'ledger' => ['view', 'export'],
            'communications' => ['view', 'create'],
            'support' => ['view', 'create', 'edit', 'manage'],
            'reports' => ['view', 'export']
        ],
        'receptionist' => [
            'dashboard' => ['view'],
            'students' => ['view', 'create', 'edit'],
            'members' => ['view', 'create', 'edit'],
            'attendance' => ['view', 'create'],
            'schedules' => ['view'],
            'idcards' => ['view'],
            'applications' => ['view', 'create'],
            'enquiries' => ['view', 'create', 'edit'],
            'exams' => ['view'],
            'financials' => ['view', 'create'],
            'support' => ['view', 'create'],
            'communications' => ['view', 'create']
        ],
        'instructor' => [
            'dashboard' => ['view'],
            'students' => ['view'],
            'members' => ['view'],
            'attendance' => ['view', 'create'],
            'schedules' => ['view'],
            'batches' => ['view'],
            'idcards' => ['view'],
            'applications' => ['view'],
            'enquiries' => ['view'],
            'exams' => ['view'],
            'support' => ['view', 'create']
        ],
        'viewer' => [
            'dashboard' => ['view'],
            'students' => ['view'],
            'members' => ['view'],
            'attendance' => ['view'],
            'schedules' => ['view'],
            'idcards' => ['view'],
            'applications' => ['view'],
            'enquiries' => ['view'],
            'exams' => ['view'],
            'reports' => ['view'],
            'support' => ['view', 'create']
        ],
        'member' => [
            'membership' => ['view'],
            'idcards' => ['view'],
            'payments' => ['create'],
            'support' => ['view', 'create']
        ]
    ];

    $defaultConfigs = [
        'appTitle' => 'OxyFit',
        'appSubtitle' => '',
        'system_name' => 'OxyFit',
        'logoUrl' => 'assets/oxyfit-logo.png',
        'faviconUrl' => 'assets/oxyfit-icon.png',
        'id_format_config' => json_encode(getDefaultEcosystemIdConfig()),
        'regFee' => '0',
        'monthlyFee' => '0',
        'monthly_fee' => '0',
        'quarterlyFee' => '0',
        'halfYearlyFee' => '0',
        'uniformFee' => '0',
        'receiptHeader' => '',
        'receiptFooter' => '',
        'contactPhone' => '',
        'contactEmail' => '',
        'captcha_enabled' => '1',
        'paymentMethodBankTransferEnabled' => '1',
        'paymentMethodUpiEnabled' => '1',
        'paymentMethodNetBankingEnabled' => '1',
        'beltExamEnabled' => 'false',
        'belt_exam_active' => '0',
        'beltExamLimit' => '0',
        'beltExamExpiry' => '',
        'rbac_policies' => json_encode([
            'admin' => ['dashboard', 'directory', 'attendance', 'kiosk', 'idcards', 'financials', 'expenses', 'staff', 'admissions', 'belt_exams', 'branches', 'settings', 'logs', 'whatsapp', 'reports'],
            'global_manager' => ['dashboard', 'directory', 'attendance', 'kiosk', 'idcards', 'financials', 'expenses', 'staff', 'admissions', 'belt_exams', 'branches', 'schedules', 'support', 'reports'],
            'branch_manager' => ['dashboard', 'directory', 'attendance', 'kiosk', 'idcards', 'financials', 'expenses', 'staff', 'admissions', 'belt_exams', 'schedules', 'support', 'reports'],
            'receptionist' => ['dashboard', 'directory', 'attendance', 'kiosk', 'idcards', 'admissions', 'belt_exams', 'financials', 'schedules', 'support'],
            'instructor' => ['dashboard', 'directory', 'attendance', 'kiosk', 'idcards', 'admissions', 'belt_exams', 'schedules', 'support'],
            'viewer' => ['dashboard', 'directory', 'attendance', 'idcards', 'belt_exams', 'schedules', 'support']
        ]),
        'rbac_granular_matrix' => json_encode($defaultGranularMatrix)
    ];

    $checkCfg = $pdo->prepare("SELECT COUNT(*) FROM config WHERE `key` = ?");
    $insCfg = $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES (?, ?)");
    foreach ($defaultConfigs as $k => $v) {
        $checkCfg->execute([$k]);
        if ((int)$checkCfg->fetchColumn() === 0) {
            $insCfg->execute([$k, (string)$v]);
        }
    }

    // 5. Default Email Templates
    $tmplCount = (int)$pdo->query("SELECT COUNT(*) FROM email_templates")->fetchColumn();
    if ($tmplCount === 0) {
        $templates = [
            ['tmpl_receipt', 'inst_default', 'receipt', 'Official Fee Payment Receipt', 'Official Payment Receipt #{invoiceId} - OxyFit', '<p>Dear <strong>{studentName}</strong>,</p><p>Thank you for your payment of <strong>₹{amount}</strong> (Invoice <strong>#{invoiceId}</strong>) via {paymentMethod}.</p>'],
            ['tmpl_admission', 'inst_default', 'admission_approved', 'Admission Approved & Welcome', 'Welcome to OxyFit - Student ID {studentId}', '<p>Dear <strong>{studentName}</strong>,</p><p>Your admission has been approved! Your Student ID is <strong>{studentId}</strong>.</p>'],
            ['tmpl_attendance', 'inst_default', 'attendance_alert', 'Daily Attendance Notification', 'Attendance Update ({status}) - {studentName}', '<p>Dear Parent/Guardian,</p><p><strong>{studentName}</strong> ({studentId}) was marked <strong>{status}</strong> on {date} at {time}.</p>'],
            ['tmpl_exam', 'inst_default', 'belt_exam_update', 'Belt Exam Application Update', 'Belt Exam Status: {status} - {studentName}', '<p>Dear <strong>{studentName}</strong>,</p><p>Your belt examination application for <strong>{targetBelt}</strong> has been updated to <strong>{status}</strong>.</p>']
        ];
        $stmtT = $pdo->prepare("INSERT INTO email_templates (id, institutionId, code, name, subject, bodyHtml, isActive, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
        foreach ($templates as $t) {
            $stmtT->execute([$t[0], $t[1], $t[2], $t[3], $t[4], $t[5], $now]);
        }
    }

    // 6. Default application forms (Admission & Belt Exam)
    $formCount = (int)$pdo->query("SELECT COUNT(*) FROM application_forms")->fetchColumn();
    if ($formCount === 0) {
        $stmtF = $pdo->prepare("INSERT INTO application_forms (id, institutionId, branchId, slug, title, formType, description, fieldsJson, accessMode, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmtF->execute([
            'form_admission_default', 'inst_default', 'HQ', 'default-admission',
            'Online Student Admission Form', 'admission',
            'Official public student enrollment application form.',
            json_encode([]), 'public', 'active', 'system', $now, $now
        ]);
        $stmtF->execute([
            'form_exam_default', 'inst_default', 'HQ', 'default-belt-exam',
            'Official Belt Examination Application', 'exam',
            'Public kyu/dan grading examination application.',
            json_encode([]), 'public', 'active', 'system', $now, $now
        ]);
    }

    // 6b. Migrate legacy RBAC role rows/config keys to the canonical 8-role model.
    // Non-destructive: only known legacy keys are renamed, unknown keys/rows are preserved.
    try {
        $legacyRoleMap = [
            'super_admin' => 'root',
            'tenant_admin' => 'admin',
            'manager' => 'global_manager',
            'staff' => 'instructor',
            'instructur' => 'instructor',
            'branch_admin' => 'branch_manager',
            'student' => 'member',
            'candidate' => 'member'
        ];
        $rows = $pdo->query("SELECT id, institutionId, role, permissionsJson FROM rbac_policies")->fetchAll(PDO::FETCH_ASSOC);
        $existsStmt = $pdo->prepare("SELECT COUNT(*) FROM rbac_policies WHERE institutionId = ? AND role = ?");
        $renameStmt = $pdo->prepare("UPDATE rbac_policies SET role = ? WHERE id = ?");
        foreach ($rows as $row) {
            $rawRole = strtolower(trim((string)($row['role'] ?? '')));
            if (!isset($legacyRoleMap[$rawRole])) continue;
            $mapped = $legacyRoleMap[$rawRole];
            if ($mapped === 'root') {
                // Root permissions are implicit; drop the retired legacy row only.
                $pdo->prepare("DELETE FROM rbac_policies WHERE id = ?")->execute([$row['id']]);
                continue;
            }
            $existsStmt->execute([$row['institutionId'], $mapped]);
            if ((int)$existsStmt->fetchColumn() === 0) {
                // Rename in place so the row id and customised permissions are retained.
                $renameStmt->execute([$mapped, $row['id']]);
            } else {
                error_log("[Migration RBAC] Legacy role row '{$rawRole}' kept because canonical '{$mapped}' already exists for institution '{$row['institutionId']}'");
            }
        }
        // Rename legacy top-level role keys in config JSON blobs additively:
        // canonical/unknown keys are preserved, legacy keys are copied to their canonical name.
        $renameRoleKeys = static function ($data, $map) {
            if (!is_array($data)) return $data;
            $out = [];
            foreach ($data as $k => $v) {
                $rawKey = strtolower(trim((string)$k));
                $nk = $map[$rawKey] ?? $rawKey;
                if (isset($out[$nk])) continue; // existing canonical entry wins
                $out[$nk] = $v;
            }
            return $out;
        };
        foreach (['rbac_policies', 'rbac_granular_matrix'] as $cfgKey) {
            $sel = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ?");
            $sel->execute([$cfgKey]);
            $rawVal = $sel->fetchColumn();
            if ($rawVal === false || $rawVal === null || $rawVal === '') continue;
            $decoded = json_decode((string)$rawVal, true);
            if (!is_array($decoded)) continue;
            $cleaned = $renameRoleKeys($decoded, $legacyRoleMap);
            if ($cfgKey === 'rbac_granular_matrix') {
                // Guarantee every canonical non-root role exists in the matrix (additive only)
                foreach ($defaultGranularMatrix as $rName => $rPerms) {
                    if ($rName === 'root') continue;
                    if (!isset($cleaned[$rName])) $cleaned[$rName] = $rPerms;
                }
            }
            $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = ?")->execute([json_encode($cleaned), $cfgKey]);
        }
    } catch (Throwable $e) {
        error_log('[Migration RBAC Error] ' . $e->getMessage());
    }

    // 7. Seed & synchronize global rbac_policies rows from baseline matrix
    $rbacCount = (int)$pdo->query("SELECT COUNT(*) FROM rbac_policies WHERE institutionId = 'global'")->fetchColumn();
    if ($rbacCount === 0) {
        $stmtR = $pdo->prepare("INSERT INTO rbac_policies (id, institutionId, role, permissionsJson, updatedBy, updatedAt) VALUES (?, 'global', ?, ?, 'system', ?)");
        foreach ($defaultGranularMatrix as $roleName => $rolePerms) {
            if ($roleName === 'root') continue;
            $stmtR->execute(["rbac_global_{$roleName}", $roleName, json_encode($rolePerms), $now]);
        }
    } else {
        // Ensure core roles exist & upgraded roles include schedules permissions
        $chkRole = $pdo->prepare("SELECT COUNT(*) FROM rbac_policies WHERE institutionId = 'global' AND role = ?");
        $insRole = $pdo->prepare("INSERT INTO rbac_policies (id, institutionId, role, permissionsJson, updatedBy, updatedAt) VALUES (?, 'global', ?, ?, 'system', ?)");
        foreach ($defaultGranularMatrix as $roleName => $rolePerms) {
            if ($roleName === 'root') continue;
            $chkRole->execute([$roleName]);
            if ((int)$chkRole->fetchColumn() === 0) {
                $insRole->execute(["rbac_global_{$roleName}", $roleName, json_encode($rolePerms), $now]);
            }
        }
    }

    // 7c. Additive RBAC upgrade: ensure existing Viewer role rows/config can file & view support
    // tickets (the sidebar bug-report wizard is shown to every signed-in role). Existing
    // customised support permissions are never overwritten - only a missing `support` entry is added.
    try {
        $viewerSupport = ['view', 'create'];
        $roleRows = $pdo->query("SELECT id, role, permissionsJson FROM rbac_policies")->fetchAll(PDO::FETCH_ASSOC);
        $updPolicy = $pdo->prepare("UPDATE rbac_policies SET permissionsJson = ?, updatedBy = 'system', updatedAt = ? WHERE id = ?");
        foreach ($roleRows as $row) {
            $roleKey = strtolower(trim((string)($row['role'] ?? '')));
            if ($roleKey !== 'viewer') continue;
            $perms = json_decode((string)($row['permissionsJson'] ?? ''), true);
            if (!is_array($perms)) $perms = [];
            if (isset($perms['support']) && is_array($perms['support'])) continue;
            $perms['support'] = $viewerSupport;
            $updPolicy->execute([json_encode($perms), $now, $row['id']]);
        }
        foreach (['rbac_granular_matrix', 'rbac_policies'] as $cfgKey) {
            $sel = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ?");
            $sel->execute([$cfgKey]);
            $rawVal = $sel->fetchColumn();
            if ($rawVal === false || $rawVal === null || $rawVal === '') continue;
            $decoded = json_decode((string)$rawVal, true);
            if (!is_array($decoded) || !isset($decoded['viewer'])) continue;
            $viewerVal = $decoded['viewer'];
            $changed = false;
            if ($cfgKey === 'rbac_granular_matrix') {
                if (is_array($viewerVal) && !isset($viewerVal['support'])) {
                    $viewerVal['support'] = $viewerSupport;
                    $changed = true;
                }
            } elseif (is_array($viewerVal) && !in_array('support', $viewerVal, true)) {
                $viewerVal[] = 'support';
                $changed = true;
            }
            if ($changed) {
                $decoded['viewer'] = $viewerVal;
                $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = ?")->execute([json_encode($decoded), $cfgKey]);
            }
        }
    } catch (Throwable $e) {
        error_log('[Migration RBAC 7c Error] ' . $e->getMessage());
    }

    // 7d. One-time additive CRM upgrade: installs created before the CRM module never had an
    // `enquiries` entry for read-only roles. Grant the documented read-only default once; the
    // marker prevents re-granting after ROOT deliberately removes it.
    try {
        $markerStmt = $pdo->prepare("SELECT COUNT(*) FROM config WHERE `key` = 'migration_crm_readonly_roles_v1'");
        $markerStmt->execute();
        if ((int)$markerStmt->fetchColumn() === 0) {
            $crmReadOnlyRoles = ['viewer', 'instructor'];
            $roleRows = $pdo->query("SELECT id, role, permissionsJson FROM rbac_policies")->fetchAll(PDO::FETCH_ASSOC);
            $updPolicy = $pdo->prepare("UPDATE rbac_policies SET permissionsJson = ?, updatedBy = 'system', updatedAt = ? WHERE id = ?");
            foreach ($roleRows as $row) {
                $roleKey = strtolower(trim((string)($row['role'] ?? '')));
                if (!in_array($roleKey, $crmReadOnlyRoles, true)) continue;
                $perms = json_decode((string)($row['permissionsJson'] ?? ''), true);
                if (!is_array($perms) || array_key_exists('enquiries', $perms)) continue;
                $perms['enquiries'] = ['view'];
                $updPolicy->execute([json_encode($perms), $now, $row['id']]);
            }
            $sel = $pdo->prepare("SELECT `value` FROM config WHERE `key` = 'rbac_granular_matrix'");
            $sel->execute();
            $matrix = json_decode((string)$sel->fetchColumn(), true);
            if (is_array($matrix)) {
                $changed = false;
                foreach ($crmReadOnlyRoles as $roleKey) {
                    if (isset($matrix[$roleKey]) && is_array($matrix[$roleKey]) && !array_key_exists('enquiries', $matrix[$roleKey])) {
                        $matrix[$roleKey]['enquiries'] = ['view'];
                        $changed = true;
                    }
                }
                if ($changed) {
                    $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = 'rbac_granular_matrix'")->execute([json_encode($matrix)]);
                }
            }
            $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES ('migration_crm_readonly_roles_v1', ?)")->execute([$now]);
        }
    } catch (Throwable $e) {
        error_log('[Migration RBAC 7d Error] ' . $e->getMessage());
    }

    // 7e. Attendance status casing: counts match lowercase values; older syncs stored client casing.
    try {
        $markerStmt = $pdo->prepare("SELECT COUNT(*) FROM config WHERE `key` = 'migration_attendance_status_case_v1'");
        $markerStmt->execute();
        if ((int)$markerStmt->fetchColumn() === 0) {
            $pdo->exec("UPDATE attendance SET status = LOWER(TRIM(status)) WHERE LOWER(TRIM(status)) IN ('present', 'absent', 'late', 'leave', 'excused') AND status <> LOWER(TRIM(status))");
            $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES ('migration_attendance_status_case_v1', ?)")->execute([$now]);
        }
    } catch (Throwable $e) {
        error_log('[Migration Attendance 7e Error] ' . $e->getMessage());
    }

    // 7b. Training schedules are customer data: never seeded (an empty table must stay empty).

    // 8. Seed dynamic multi-channel message templates (Email + WhatsApp)
    $msgTmplCount = (int)$pdo->query("SELECT COUNT(*) FROM message_templates")->fetchColumn();
    if ($msgTmplCount === 0) {
        $vars = json_encode(['studentName', 'parentName', 'branchName', 'institutionName', 'applicationNumber', 'paymentAmount', 'outstandingBalance', 'attendanceDate', 'examDetails', 'receiptLink']);
        $msgTemplates = [
            ['admission_submitted', 'Application Submission Acknowledgement', 'both', 'admission_received', 'Application #{applicationNumber} Received - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>We have received the admission application (<strong>#{applicationNumber}</strong>) for <strong>{studentName}</strong> at {branchName}.</p>', "Dear {parentName}, admission application #{applicationNumber} for {studentName} at {branchName} ({institutionName}) has been received. Thank you!"],
            ['admission_confirmation', 'Admission Confirmation & Welcome', 'both', 'admission_confirmed', 'Welcome to {institutionName} - {studentName}', '<p>Dear <strong>{parentName}</strong>,</p><p><strong>{studentName}</strong> is officially enrolled at {branchName}.</p>', "Welcome to {institutionName}! {studentName} is enrolled at {branchName}. Application Ref: #{applicationNumber}."],
            ['admission_approved', 'Application Approval Notification', 'both', 'admission_approved', 'Application #{applicationNumber} Approved - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>Good news! Application <strong>#{applicationNumber}</strong> for <strong>{studentName}</strong> has been <strong>APPROVED</strong>.</p>', "Congratulations {parentName}! Application #{applicationNumber} for {studentName} at {branchName} ({institutionName}) is APPROVED."],
            ['admission_rejected', 'Application Rejection Notification', 'both', 'admission_rejected', 'Application #{applicationNumber} Status Update - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>Regarding application <strong>#{applicationNumber}</strong> for {studentName}, please contact {branchName} for updated details.</p>', "Dear {parentName}, application #{applicationNumber} for {studentName} could not be approved at {branchName}. Please contact administration for assistance."],
            ['attendance_present', 'Attendance Marked Present', 'both', 'attendance_present', 'Attendance Present: {studentName} ({attendanceDate})', '<p>Dear <strong>{parentName}</strong>,</p><p><strong>{studentName}</strong> checked in <strong>PRESENT</strong> at {branchName} on {attendanceDate}.</p>', "Attendance Update ({institutionName} - {branchName}): {studentName} marked PRESENT on {attendanceDate}."],
            ['attendance_absent', 'Attendance Marked Absent Alert', 'both', 'attendance_absent', 'Absence Alert: {studentName} ({attendanceDate})', '<p>Dear <strong>{parentName}</strong>,</p><p><strong>{studentName}</strong> was marked <strong>ABSENT</strong> at {branchName} on {attendanceDate}.</p>', "Attendance Alert ({institutionName} - {branchName}): {studentName} was marked ABSENT on {attendanceDate}. Please inform us if on leave."],
            ['fee_payment', 'Fee Payment Confirmation', 'both', 'fee_payment_received', 'Payment Received: {paymentAmount} - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>We received a fee payment of <strong>{paymentAmount}</strong> for <strong>{studentName}</strong> at {branchName}.</p>', "Fee Confirmation ({institutionName}): Received {paymentAmount} for {studentName} ({branchName}). Receipt: {receiptLink}"],
            ['payment_receipt', 'Official Payment Receipt', 'both', 'payment_receipt', 'Official Receipt - {studentName} ({paymentAmount})', '<p>Dear <strong>{parentName}</strong>,</p><p>Your payment of <strong>{paymentAmount}</strong> is confirmed. View receipt: <a href="{receiptLink}">{receiptLink}</a></p>', "Official Receipt ({institutionName} - {branchName}): Paid {paymentAmount} for {studentName}. Link: {receiptLink}"],
            ['fee_overdue', 'Overdue Fee Reminder', 'both', 'fee_overdue_reminder', 'Fee Due Reminder: {outstandingBalance} - {studentName}', '<p>Dear <strong>{parentName}</strong>,</p><p>An outstanding balance of <strong>{outstandingBalance}</strong> is pending for <strong>{studentName}</strong> at {branchName}.</p>', "Fee Reminder ({institutionName}): Outstanding balance of {outstandingBalance} is due for {studentName} ({branchName}). Kindly clear at the earliest."],
            ['exam_notification', 'Examination Notification & Status', 'both', 'exam_notification', 'Examination Update: {examDetails}', '<p>Dear <strong>{studentName}</strong>,</p><p>Examination Update ({branchName}): <strong>{examDetails}</strong>.</p>', "Exam Notification ({institutionName}): {studentName}, update on {examDetails} at {branchName}."],
            ['follow_up', 'Application / Enquiry Follow-Up', 'both', 'follow_up_message', 'Follow-Up: {institutionName} ({branchName})', '<p>Dear <strong>{parentName}</strong>,</p><p>This is a friendly follow-up from {branchName} regarding {studentName} ({applicationNumber}).</p>', "Hello {parentName}, friendly follow-up from {institutionName} ({branchName}) regarding {studentName} (#{applicationNumber}). Reply or visit us for assistance."],
            ['announcement', 'General Institutional Announcement', 'both', 'general_announcement', 'Announcement - {institutionName}', '<p>Dear <strong>{parentName}</strong>,</p><p>Important notice from {institutionName} ({branchName}): {examDetails}</p>', "Announcement from {institutionName} ({branchName}): {examDetails}"]
        ];
        $stmtM = $pdo->prepare("INSERT INTO message_templates (id, institutionId, code, name, channel, whatsappTemplateName, subject, emailBodyHtml, whatsappBodyText, variablesJson, isActive, updatedBy, updatedAt) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?, 1, 'system', ?)");
        foreach ($msgTemplates as $mt) {
            $stmtM->execute(["mt_{$mt[0]}", $mt[0], $mt[1], $mt[2], $mt[3], $mt[4], $mt[5], $mt[6], $vars, $now]);
        }
    }

    // 9. Seed default workflow automations
    $wfCount = (int)$pdo->query("SELECT COUNT(*) FROM automation_workflows")->fetchColumn();
    if ($wfCount === 0) {
        $workflows = [
            ['wf_adm_ack', 'Admission Application Acknowledgement', 'admission', 'admission_submitted', 'immediate', 0, 0, 'admission_submitted', 'both', 'parent'],
            ['wf_adm_apprv', 'Admission Approval & Welcome', 'admission', 'admission_approved', 'immediate', 0, 0, 'admission_approved', 'both', 'parent'],
            ['wf_att_present', 'Daily Attendance Present Alert', 'attendance', 'attendance_present', 'immediate', 0, 0, 'attendance_present', 'both', 'parent'],
            ['wf_att_absent', 'Student Absence Parent Notification', 'attendance', 'attendance_absent', 'immediate', 0, 0, 'attendance_absent', 'both', 'parent'],
            ['wf_fee_paid', 'Fee Payment Receipt Delivery', 'fee_collection', 'fee_paid', 'immediate', 0, 0, 'payment_receipt', 'both', 'parent'],
            ['wf_fee_overdue', 'Overdue Tuition Fee Reminder (Scheduled)', 'fee_collection', 'fee_overdue', '0 9 * * *', 0, 3, 'fee_overdue', 'both', 'parent'],
            ['wf_exam_notify', 'Examination Application & Schedule Alert', 'examination', 'exam_submitted', 'immediate', 0, 0, 'exam_notification', 'both', 'student']
        ];
        $stmtW = $pdo->prepare("INSERT INTO automation_workflows (id, institutionId, branchId, name, category, triggerEvent, scheduleCron, delayMinutes, offsetDays, templateCode, channel, targetAudience, isActive, maxRetries, createdBy, createdAt, updatedAt) VALUES (?, 'inst_default', 'all', ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 3, 'system', ?, ?)");
        foreach ($workflows as $w) {
            $stmtW->execute([$w[0], $w[1], $w[2], $w[3], $w[4], $w[5], $w[6], $w[7], $w[8], $w[9], $now, $now]);
        }
    }

    // 10. Seed initial Version release record dynamically from config/release_notes.json if available
    $notesPath = __DIR__ . '/../config/release_notes.json';
    $notesMeta = file_exists($notesPath) ? (json_decode((string)file_get_contents($notesPath), true) ?: null) : null;
    $seedVer = ltrim((string)($notesMeta['version'] ?? (defined('APP_VERSION') ? APP_VERSION : '0.0.0')), 'vV');
    if ($seedVer === '' || $seedVer === '0.0.0') $seedVer = defined('APP_VERSION') ? ltrim((string)APP_VERSION, 'vV') : '1.0.0';
    $seedTitle = trim((string)($notesMeta['title'] ?? 'Platform Release v' . $seedVer));
    $seedNotes = (!empty($notesMeta['updates']) && is_array($notesMeta['updates']))
        ? implode("\n", array_map('strval', $notesMeta['updates']))
        : 'Initial platform deployment ready.';
    $verCount = (int)$pdo->query("SELECT COUNT(*) FROM version_history")->fetchColumn();
    if ($verCount === 0) {
        $pdo->prepare("INSERT INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, 'system', ?)")
            ->execute([
                'ver_' . str_replace('.', '_', $seedVer),
                $seedVer,
                $seedTitle,
                $seedNotes,
                $notesMeta['releasedAt'] ?? $now
            ]);
    } else {
        try {
            $oldRow = $pdo->query("SELECT id, notes FROM version_history WHERE id = 'ver_1_4_6' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($oldRow && strpos((string)($oldRow['notes'] ?? ''), 'Separated RBAC Policy & User Management, introduced Root vs Tenant Admin isolation') === 0 && !empty($notesMeta['updates'])) {
                $pdo->prepare("UPDATE version_history SET title = ?, notes = ?, releasedAt = ? WHERE id = 'ver_1_4_6'")
                    ->execute([$seedTitle, $seedNotes, $notesMeta['releasedAt'] ?? $now]);
            }
        } catch (Throwable $ve) {}
    }

    // 11. Backfill business category / terminology for institutions missing it (non-destructive).
    // Existing Karate/OxyFit tenants default to martial_arts for backward compatibility.
    try {
        require_once __DIR__ . '/business_categories.php';
        $instRows = $pdo->query("SELECT id, businessCategory, terminologyJson, enabledModulesJson FROM institutions")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($instRows as $instRow) {
            $cat = trim((string)($instRow['businessCategory'] ?? ''));
            $needs = ($cat === '' || empty($instRow['terminologyJson']) || empty($instRow['enabledModulesJson']));
            if ($needs) {
                applyBusinessCategoryToInstitution($pdo, $instRow['id'], $cat !== '' ? $cat : 'martial_arts');
            }
        }
    } catch (Throwable $bcErr) {
        error_log('[Migration Business Category] ' . $bcErr->getMessage());
    }
}

function importLegacyJsonIntoSql(PDO $pdo, array $raw) {
    $now = date('c');

    if (!empty($raw['branches']) && is_array($raw['branches'])) {
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO branches (id, institutionId, name, code, city, address, phone, status, createdAt, updatedAt) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?)");
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $stmt = $pdo->prepare("INSERT IGNORE INTO branches (id, institutionId, name, code, city, address, phone, status, createdAt, updatedAt) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?)");
        }
        foreach ($raw['branches'] as $b) {
            $stmt->execute([
                $b['id'] ?? $b['code'] ?? 'HQ',
                $b['name'] ?? 'Main Branch',
                $b['code'] ?? $b['id'] ?? 'HQ',
                $b['city'] ?? '',
                $b['address'] ?? '',
                $b['phone'] ?? '',
                $b['status'] ?? 'active',
                $now, $now
            ]);
        }
    }

    if (!empty($raw['users']) && is_array($raw['users'])) {
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "INSERT IGNORE INTO users (id, institutionId, username, password, name, email, role, branchId, branchIdsJson, status, createdAt, updatedAt, permissions, monthlySalary, staffId) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            : "INSERT OR IGNORE INTO users (id, institutionId, username, password, name, email, role, branchId, branchIdsJson, status, createdAt, updatedAt, permissions, monthlySalary, staffId) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        foreach ($raw['users'] as $u) {
            $pass = $u['password'] ?? '';
            if ($pass === '' || (strpos($pass, '$2y$') !== 0 && strpos($pass, '$argon2') !== 0)) {
                $pass = password_hash(generateStrongInitialSecret(16), PASSWORD_BCRYPT, ['cost' => 12]);
            }
            $branchId = $u['branchId'] ?? 'HQ';
            $stmt->execute([
                (string)($u['id'] ?? uniqid('usr_')),
                $u['username'] ?? 'user',
                $pass,
                $u['name'] ?? 'User',
                $u['email'] ?? '',
                $u['role'] ?? 'receptionist',
                $branchId,
                json_encode([$branchId]),
                $u['status'] ?? 'active',
                $u['createdAt'] ?? $now,
                $now,
                is_string($u['permissions'] ?? null) ? $u['permissions'] : json_encode($u['permissions'] ?? ['attendance', 'directory']),
                (float)($u['monthlySalary'] ?? 0),
                $u['staffId'] ?? null
            ]);
        }
    }

    if (!empty($raw['students']) && is_array($raw['students'])) {
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "INSERT IGNORE INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, gender, dob, belt, phone, email, address, city, state, pincode, avatar, accountStatus, branchId, joinDate, matHours, monthlyFee, status, createdAt, updatedAt) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            : "INSERT OR IGNORE INTO students (id, institutionId, studentId, name, firstName, middleName, lastName, gender, dob, belt, phone, email, address, city, state, pincode, avatar, accountStatus, branchId, joinDate, matHours, monthlyFee, status, createdAt, updatedAt) VALUES (?, 'inst_default', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        foreach ($raw['students'] as $s) {
            $stmt->execute([
                (string)($s['id'] ?? uniqid('std_')),
                $s['studentId'] ?? uniqid('OXYFITSTD'),
                $s['name'] ?? 'Student',
                $s['firstName'] ?? '',
                $s['middleName'] ?? '',
                $s['lastName'] ?? '',
                $s['gender'] ?? 'Male',
                $s['dob'] ?? '',
                $s['belt'] ?? 'White Belt',
                $s['phone'] ?? ($s['contactPhone'] ?? ''),
                $s['email'] ?? ($s['contactEmail'] ?? ''),
                $s['address'] ?? '',
                $s['city'] ?? 'Jaipur',
                $s['state'] ?? 'Rajasthan',
                $s['pincode'] ?? '',
                $s['avatar'] ?? '',
                $s['accountStatus'] ?? 'active',
                $s['branchId'] ?? 'HQ',
                $s['joinDate'] ?? date('Y-m-d'),
                (int)($s['matHours'] ?? 0),
                (float)($s['monthlyFee'] ?? 2500),
                $s['status'] ?? 'present',
                $s['createdAt'] ?? $now,
                $now
            ]);
        }
    }

    if (!empty($raw['activityLogs']) && is_array($raw['activityLogs'])) {
        $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "INSERT IGNORE INTO activity_logs (id, institutionId, branchId, title, subtitle, timestamp, type, user, action, isRead) VALUES (?, 'inst_default', 'HQ', ?, ?, ?, ?, ?, ?, ?)"
            : "INSERT OR IGNORE INTO activity_logs (id, institutionId, branchId, title, subtitle, timestamp, type, user, action, isRead) VALUES (?, 'inst_default', 'HQ', ?, ?, ?, ?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        foreach ($raw['activityLogs'] as $l) {
            $stmt->execute([
                (string)($l['id'] ?? uniqid('log_')),
                $l['title'] ?? '',
                $l['subtitle'] ?? '',
                $l['timestamp'] ?? $now,
                $l['type'] ?? 'system',
                $l['user'] ?? '',
                $l['action'] ?? '',
                !empty($l['isRead']) ? 1 : 0
            ]);
        }
    }
}

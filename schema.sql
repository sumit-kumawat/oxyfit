-- OxyFit Manager Multi-Tenant SaaS Database Schema
-- Compatible with MySQL 5.7+ / MariaDB 10.2+ / Shared Hosting (cPanel / Hostinger)

CREATE TABLE IF NOT EXISTS `config` (
  `key` VARCHAR(100) NOT NULL PRIMARY KEY,
  `value` LONGTEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `institutions` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `name` VARCHAR(180) NOT NULL,
  `code` VARCHAR(50) NOT NULL UNIQUE,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `address` TEXT NULL,
  `city` VARCHAR(100) NULL,
  `state` VARCHAR(100) NULL,
  `logoUrl` LONGTEXT NULL,
  `primaryColor` VARCHAR(20) DEFAULT '#d90429',
  `plan` VARCHAR(50) DEFAULT 'enterprise',
  `maxBranches` INT DEFAULT 50,
  `maxStudents` INT DEFAULT 10000,
  `appTitle` VARCHAR(150) NULL,
  `appSubtitle` VARCHAR(200) NULL,
  `receiptHeader` VARCHAR(200) NULL,
  `receiptFooter` TEXT NULL,
  `whatsappSignature` VARCHAR(180) NULL,
  `beltExamEnabled` TINYINT(1) DEFAULT 0,
  `notificationPrefsJson` LONGTEXT NULL,
  `bankName` VARCHAR(150) NULL,
  `bankAccountName` VARCHAR(150) NULL,
  `bankAccountNumber` VARCHAR(100) NULL,
  `bankIfsc` VARCHAR(50) NULL,
  `upiId` VARCHAR(150) NULL,
  `paymentInstructions` TEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `branches` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `name` VARCHAR(150) NOT NULL,
  `code` VARCHAR(50) NOT NULL,
  `city` VARCHAR(100) NULL,
  `state` VARCHAR(100) NULL,
  `address` TEXT NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `logoUrl` LONGTEXT NULL,
  `accentColor` VARCHAR(20) DEFAULT '#d90429',
  `serialCode` VARCHAR(20) NULL,
  `isDefault` TINYINT(1) DEFAULT 0,
  `sortOrder` INT DEFAULT 1,
  `managerUserId` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_branches_inst` (`institutionId`),
  UNIQUE KEY `uniq_branch_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `users` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `username` VARCHAR(100) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `role` VARCHAR(50) NOT NULL DEFAULT 'receptionist',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `branchIdsJson` LONGTEXT NULL,
  `designation` VARCHAR(100) NULL,
  `department` VARCHAR(100) NULL,
  `joiningDate` VARCHAR(50) NULL,
  `avatar` LONGTEXT NULL,
  `status` VARCHAR(50) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  `lastLoginAt` VARCHAR(100) NULL,
  `permissions` LONGTEXT NULL,
  `userPermissionsJson` LONGTEXT NULL,
  `isSystemReserved` TINYINT(1) DEFAULT 0,
  `mustChangePassword` TINYINT(1) DEFAULT 0,
  `passwordChangedAt` VARCHAR(100) NULL,
  `monthlySalary` DECIMAL(10, 2) DEFAULT 0.00,
  `staffId` VARCHAR(50) NULL,
  `retiredAt` VARCHAR(100) NULL,
  `retiredBy` VARCHAR(100) NULL,
  `linkedStudentId` VARCHAR(50) NULL,
  INDEX `idx_users_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_users_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_branches` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `userId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL,
  `createdAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_user_branch` (`userId`, `branchId`),
  INDEX `idx_ub_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `students` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `studentId` VARCHAR(50) NOT NULL UNIQUE,
  `name` VARCHAR(150) NOT NULL,
  `firstName` VARCHAR(100) NULL,
  `middleName` VARCHAR(100) NULL,
  `lastName` VARCHAR(100) NULL,
  `gender` VARCHAR(20) DEFAULT 'Male',
  `dob` VARCHAR(50) NULL,
  `bloodGroup` VARCHAR(20) NULL,
  `belt` VARCHAR(50) DEFAULT 'White Belt',
  `parentName` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `emergName` VARCHAR(150) NULL,
  `emergPhone` VARCHAR(50) NULL,
  `emergRelation` VARCHAR(100) DEFAULT 'Parent / Guardian',
  `address` TEXT NULL,
  `city` VARCHAR(100) DEFAULT 'Jaipur',
  `state` VARCHAR(100) DEFAULT 'Rajasthan',
  `pincode` VARCHAR(20) NULL,
  `govIdType` VARCHAR(50) DEFAULT 'Aadhaar Card',
  `govIdNumber` VARCHAR(100) NULL,
  `avatar` LONGTEXT NULL,
  `documentsJson` LONGTEXT NULL,
  `accountStatus` VARCHAR(50) DEFAULT 'active',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `joinDate` VARCHAR(50) NULL,
  `matHours` INT DEFAULT 0,
  `monthlyFee` DECIMAL(10, 2) DEFAULT 2500.00,
  `dueAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `feeStatus` VARCHAR(50) DEFAULT 'current',
  `lastPaymentDate` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  `medicalNotes` TEXT NULL,
  `notes` TEXT NULL,
  `membershipPlan` VARCHAR(50) DEFAULT 'Monthly',
  `admissionRef` VARCHAR(50) NULL,
  INDEX `idx_students_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_students_status` (`accountStatus`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `attendance` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `date` VARCHAR(50) NOT NULL,
  `studentId` VARCHAR(50) NOT NULL,
  `studentName` VARCHAR(150) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `time` VARCHAR(50) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `checkInBy` VARCHAR(100) NULL,
  `checkInAt` VARCHAR(100) NULL,
  `correctedBy` VARCHAR(100) NULL,
  `correctionReason` TEXT NULL,
  `notes` TEXT NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_att_student_date` (`institutionId`, `branchId`, `studentId`, `date`),
  INDEX `idx_att_date` (`date`),
  INDEX `idx_att_student` (`studentId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `staff_attendance` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `staffId` VARCHAR(50) NOT NULL,
  `userId` VARCHAR(50) NULL,
  `staffName` VARCHAR(150) NULL,
  `date` VARCHAR(50) NOT NULL,
  `time` VARCHAR(50) NULL,
  `checkInAt` VARCHAR(100) NULL,
  `checkOutAt` VARCHAR(100) NULL,
  `status` VARCHAR(50) DEFAULT 'present',
  `notes` TEXT NULL,
  `markedBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_staff_att_date` (`institutionId`, `branchId`, `staffId`, `date`),
  INDEX `idx_staff_att_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `financials` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `invoiceId` VARCHAR(50) NOT NULL,
  `date` VARCHAR(50) NULL,
  `studentId` VARCHAR(50) NULL,
  `studentName` VARCHAR(150) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `feeType` VARCHAR(50) DEFAULT 'tuition',
  `category` VARCHAR(100) DEFAULT 'Tuition Fee',
  `amount` DECIMAL(10, 2) DEFAULT 0.00,
  `discount` DECIMAL(10, 2) DEFAULT 0.00,
  `finalPaid` DECIMAL(10, 2) DEFAULT 0.00,
  `paymentMethod` VARCHAR(100) DEFAULT 'Cash',
  `transactionRef` VARCHAR(100) NULL,
  `referenceKey` VARCHAR(100) NULL UNIQUE,
  `notes` TEXT NULL,
  `status` VARCHAR(50) DEFAULT 'PAID',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `origAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `dueDate` VARCHAR(50) NULL,
  INDEX `idx_fin_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_fin_student` (`studentId`),
  INDEX `idx_fin_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `vendors` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(100) DEFAULT 'General',
  `phone` VARCHAR(50) NULL,
  `email` VARCHAR(150) NULL,
  `gstNumber` VARCHAR(50) NULL,
  `address` TEXT NULL,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_vendors_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `expenses` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `expenseId` VARCHAR(50) NOT NULL,
  `date` VARCHAR(50) NULL,
  `category` VARCHAR(100) DEFAULT 'Equipment',
  `vendorId` VARCHAR(50) NULL,
  `vendor` VARCHAR(150) NULL,
  `description` TEXT NULL,
  `amount` DECIMAL(10, 2) DEFAULT 0.00,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `receiptData` LONGTEXT NULL,
  `approvalStatus` VARCHAR(50) DEFAULT 'approved',
  `approvedBy` VARCHAR(100) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `status` VARCHAR(50) DEFAULT 'paid',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_exp_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_exp_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `staff_salaries` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `invoiceId` VARCHAR(50) NOT NULL,
  `staffId` VARCHAR(50) NULL,
  `staffName` VARCHAR(150) NULL,
  `role` VARCHAR(50) DEFAULT 'Staff',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `month` VARCHAR(50) NULL,
  `baseSalary` DECIMAL(10, 2) DEFAULT 0.00,
  `bonus` DECIMAL(10, 2) DEFAULT 0.00,
  `deductions` DECIMAL(10, 2) DEFAULT 0.00,
  `paidAmount` DECIMAL(10, 2) DEFAULT 0.00,
  `paymentDate` VARCHAR(50) NULL,
  `paymentMethod` VARCHAR(100) DEFAULT 'Bank Transfer',
  `status` VARCHAR(50) DEFAULT 'PAID',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_sal_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `financial_ledger` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `entryNo` VARCHAR(60) NOT NULL UNIQUE,
  `txnDate` VARCHAR(50) NOT NULL,
  `entryType` VARCHAR(20) NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `sourceType` VARCHAR(50) NOT NULL,
  `sourceId` VARCHAR(60) NULL,
  `referenceKey` VARCHAR(120) NULL UNIQUE,
  `description` TEXT NULL,
  `partyName` VARCHAR(150) NULL,
  `paymentMethod` VARCHAR(100) NULL,
  `amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `status` VARCHAR(30) NOT NULL DEFAULT 'posted',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_ledger_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_ledger_date` (`txnDate`),
  INDEX `idx_ledger_type` (`entryType`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `application_forms` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `slug` VARCHAR(100) NOT NULL UNIQUE,
  `title` VARCHAR(180) NOT NULL,
  `formType` VARCHAR(40) NOT NULL DEFAULT 'admission',
  `description` TEXT NULL,
  `fieldsJson` LONGTEXT NULL,
  `accessMode` VARCHAR(30) DEFAULT 'public',
  `accessToken` VARCHAR(100) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `maxSubmissions` INT DEFAULT 0,
  `submissionCount` INT DEFAULT 0,
  `status` VARCHAR(30) DEFAULT 'active',
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_app_forms_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `custom_applications` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `applicationId` VARCHAR(50) NOT NULL UNIQUE,
  `formId` VARCHAR(50) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'HQ',
  `applicantName` VARCHAR(150) NOT NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `dataJson` LONGTEXT NULL,
  `status` VARCHAR(40) DEFAULT 'pending',
  `reviewedBy` VARCHAR(100) NULL,
  `reviewedAt` VARCHAR(100) NULL,
  `reviewNotes` TEXT NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_custom_app_form` (`formId`),
  INDEX `idx_custom_app_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `pending_admissions` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `formId` VARCHAR(50) NULL,
  `applicationId` VARCHAR(50) NOT NULL UNIQUE,
  `name` VARCHAR(150) NOT NULL,
  `firstName` VARCHAR(100) NULL,
  `middleName` VARCHAR(100) NULL,
  `lastName` VARCHAR(100) NULL,
  `email` VARCHAR(150) NULL,
  `phone` VARCHAR(50) NULL,
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `gender` VARCHAR(20) DEFAULT 'Male',
  `dob` VARCHAR(50) NULL,
  `bloodGroup` VARCHAR(20) NULL,
  `belt` VARCHAR(50) DEFAULT 'White Belt',
  `membershipPlan` VARCHAR(50) DEFAULT 'Monthly',
  `medicalNotes` TEXT NULL,
  `parentName` VARCHAR(150) NULL,
  `emergName` VARCHAR(150) NULL,
  `emergPhone` VARCHAR(50) NULL,
  `emergRelation` VARCHAR(100) DEFAULT 'Parent / Guardian',
  `address` TEXT NULL,
  `city` VARCHAR(100) DEFAULT 'Jaipur',
  `state` VARCHAR(100) DEFAULT 'Rajasthan',
  `pincode` VARCHAR(20) NULL,
  `govIdType` VARCHAR(50) DEFAULT 'Aadhaar Card',
  `govIdNumber` VARCHAR(100) NULL,
  `avatar` LONGTEXT NULL,
  `documentsJson` LONGTEXT NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `submittedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `approvedBy` VARCHAR(150) NULL,
  `assignedStudentId` VARCHAR(50) NULL,
  `rejectedAt` VARCHAR(100) NULL,
  `rejectedBy` VARCHAR(150) NULL,
  `rejectionReason` TEXT NULL,
  INDEX `idx_padm_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_padm_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `belt_exams` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `formId` VARCHAR(50) NULL,
  `examAppId` VARCHAR(50) NOT NULL UNIQUE,
  `studentId` VARCHAR(50) NOT NULL,
  `candidateName` VARCHAR(150) NULL,
  `dojoBranch` VARCHAR(50) DEFAULT 'HQ',
  `joinDate` VARCHAR(50) NULL,
  `matHours` INT DEFAULT 0,
  `currentBelt` VARCHAR(50) DEFAULT 'White Belt',
  `targetBelt` VARCHAR(50) DEFAULT 'Yellow Belt',
  `instructorRec` TEXT NULL,
  `notes` TEXT NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `approvedBy` VARCHAR(150) NULL,
  `approvedAt` VARCHAR(100) NULL,
  `rejectedBy` VARCHAR(150) NULL,
  `rejectedAt` VARCHAR(100) NULL,
  `rejectionReason` TEXT NULL,
  `submittedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_exam_inst_branch` (`institutionId`, `dojoBranch`),
  INDEX `idx_exam_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `smtp_profiles` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `name` VARCHAR(120) NOT NULL,
  `host` VARCHAR(180) NOT NULL,
  `port` INT NOT NULL DEFAULT 587,
  `encryption` VARCHAR(20) NOT NULL DEFAULT 'tls',
  `username` VARCHAR(180) NULL,
  `passwordEnc` TEXT NULL,
  `fromName` VARCHAR(150) NULL,
  `fromEmail` VARCHAR(150) NULL,
  `isDefault` TINYINT(1) DEFAULT 0,
  `status` VARCHAR(30) DEFAULT 'active',
  `lastTestedAt` VARCHAR(100) NULL,
  `lastTestStatus` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_smtp_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_templates` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `code` VARCHAR(80) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `subject` VARCHAR(255) NOT NULL,
  `bodyHtml` LONGTEXT NOT NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_tmpl_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `profileId` VARCHAR(50) NULL,
  `category` VARCHAR(100) NULL,
  `targetEmail` VARCHAR(150) NULL,
  `targetName` VARCHAR(150) NULL,
  `subject` VARCHAR(255) NULL,
  `subtitle` VARCHAR(255) NULL,
  `contentHtml` LONGTEXT NULL,
  `triggeredBy` VARCHAR(150) NULL,
  `status` VARCHAR(50) DEFAULT 'pending',
  `retryCount` INT DEFAULT 0,
  `nextRetryAt` VARCHAR(100) NULL,
  `error` TEXT NULL,
  `timestamp` VARCHAR(100) NULL,
  `metaJson` LONGTEXT NULL,
  INDEX `idx_elogs_inst_status` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `whatsapp_configs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NULL,
  `provider` VARCHAR(50) NOT NULL DEFAULT 'meta_cloud_api',
  `phoneNumberId` VARCHAR(100) NULL,
  `businessAccountId` VARCHAR(100) NULL,
  `apiToken` TEXT NULL,
  `webhookVerifyToken` VARCHAR(120) NULL,
  `apiBaseUrl` VARCHAR(255) NULL,
  `senderName` VARCHAR(150) NULL,
  `senderPhone` VARCHAR(50) NULL,
  `messageSignature` VARCHAR(180) NULL,
  `consentRequired` TINYINT(1) DEFAULT 1,
  `notificationPrefsJson` LONGTEXT NULL,
  `qrPairingData` TEXT NULL,
  `connectionStatus` VARCHAR(40) DEFAULT 'disconnected',
  `lastCheckedAt` VARCHAR(100) NULL,
  `status` VARCHAR(30) DEFAULT 'inactive',
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_wa_inst` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `whatsapp_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `recipientName` VARCHAR(150) NULL,
  `recipientPhone` VARCHAR(50) NOT NULL,
  `category` VARCHAR(80) NULL,
  `templateName` VARCHAR(120) NULL,
  `messageText` TEXT NULL,
  `providerMessageId` VARCHAR(120) NULL,
  `status` VARCHAR(40) DEFAULT 'pending',
  `error` TEXT NULL,
  `triggeredBy` VARCHAR(150) NULL,
  `createdAt` VARCHAR(100) NULL,
  INDEX `idx_walogs_inst_status` (`institutionId`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `job_queue` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `jobType` VARCHAR(80) NOT NULL,
  `payloadJson` LONGTEXT NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
  `attempts` INT NOT NULL DEFAULT 0,
  `maxAttempts` INT NOT NULL DEFAULT 3,
  `lastError` TEXT NULL,
  `runAt` VARCHAR(100) NULL,
  `completedAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_jobs_status` (`status`, `runAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `userId` VARCHAR(50) NULL,
  `title` VARCHAR(255) NULL,
  `subtitle` TEXT NULL,
  `timestamp` VARCHAR(100) NULL,
  `type` VARCHAR(50) DEFAULT 'system',
  `user` VARCHAR(150) NULL,
  `action` TEXT NULL,
  `isRead` TINYINT(1) DEFAULT 0,
  `isPrivateRoot` TINYINT(1) DEFAULT 0,
  INDEX `idx_actlogs_inst` (`institutionId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `actorUserId` VARCHAR(50) NULL,
  `actorUsername` VARCHAR(100) NULL,
  `actorRole` VARCHAR(50) NULL,
  `module` VARCHAR(80) NOT NULL,
  `action` VARCHAR(80) NOT NULL,
  `entityType` VARCHAR(80) NULL,
  `entityId` VARCHAR(80) NULL,
  `summary` TEXT NOT NULL,
  `detailsJson` LONGTEXT NULL,
  `ipAddress` VARCHAR(60) NULL,
  `userAgent` VARCHAR(255) NULL,
  `isPrivateRoot` TINYINT(1) DEFAULT 0,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_audit_inst_mod` (`institutionId`, `module`),
  INDEX `idx_audit_created` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sessions` (
  `token` VARCHAR(100) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `activeBranchId` VARCHAR(50) NULL,
  `userJson` LONGTEXT NOT NULL,
  `ipAddress` VARCHAR(60) NULL,
  `userAgent` VARCHAR(255) NULL,
  `expiresAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `rateKey` VARCHAR(150) NOT NULL PRIMARY KEY,
  `hits` INT NOT NULL DEFAULT 0,
  `windowStart` INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `rbac_policies` (
  `id` VARCHAR(80) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'global',
  `role` VARCHAR(50) NOT NULL,
  `permissionsJson` LONGTEXT NOT NULL,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_rbac_inst_role` (`institutionId`, `role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `message_templates` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `code` VARCHAR(80) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `whatsappTemplateName` VARCHAR(120) NULL,
  `subject` VARCHAR(255) NOT NULL,
  `emailBodyHtml` LONGTEXT NOT NULL,
  `whatsappBodyText` TEXT NOT NULL,
  `variablesJson` TEXT NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  UNIQUE KEY `uniq_msg_tmpl_inst_code` (`institutionId`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `eventCode` VARCHAR(80) NOT NULL,
  `recipientType` VARCHAR(40) DEFAULT 'student',
  `recipientName` VARCHAR(150) NULL,
  `recipientPhone` VARCHAR(50) NULL,
  `recipientEmail` VARCHAR(150) NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `templateCode` VARCHAR(80) NULL,
  `subject` VARCHAR(255) NULL,
  `messageText` TEXT NULL,
  `whatsappStatus` VARCHAR(30) DEFAULT 'pending',
  `emailStatus` VARCHAR(30) DEFAULT 'pending',
  `providerMessageId` VARCHAR(120) NULL,
  `attempts` INT NOT NULL DEFAULT 0,
  `maxAttempts` INT NOT NULL DEFAULT 3,
  `lastError` TEXT NULL,
  `consentObtained` TINYINT(1) DEFAULT 1,
  `isRead` TINYINT(1) DEFAULT 0,
  `readAt` VARCHAR(100) NULL,
  `scheduledAt` VARCHAR(100) NULL,
  `sentAt` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  INDEX `idx_notif_inst_branch` (`institutionId`, `branchId`),
  INDEX `idx_notif_status` (`whatsappStatus`, `emailStatus`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `automation_workflows` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'all',
  `name` VARCHAR(150) NOT NULL,
  `category` VARCHAR(50) NOT NULL DEFAULT 'custom',
  `triggerEvent` VARCHAR(80) NOT NULL,
  `scheduleCron` VARCHAR(80) NULL,
  `delayMinutes` INT DEFAULT 0,
  `offsetDays` INT DEFAULT 0,
  `templateCode` VARCHAR(80) NULL,
  `channel` VARCHAR(30) NOT NULL DEFAULT 'both',
  `targetAudience` VARCHAR(40) DEFAULT 'student',
  `isActive` TINYINT(1) DEFAULT 1,
  `maxRetries` INT DEFAULT 3,
  `lastRunAt` VARCHAR(100) NULL,
  `createdBy` VARCHAR(100) NULL,
  `createdAt` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_wf_inst_trigger` (`institutionId`, `triggerEvent`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `workflow_execution_logs` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `workflowId` VARCHAR(60) NOT NULL,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `targetKey` VARCHAR(180) NOT NULL UNIQUE,
  `triggerEvent` VARCHAR(80) NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'executed',
  `notificationId` VARCHAR(60) NULL,
  `details` TEXT NULL,
  `executedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_wfel_wf` (`workflowId`, `executedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `support_tickets` (
  `id` VARCHAR(50) NOT NULL PRIMARY KEY,
  `ticketId` VARCHAR(50) NOT NULL UNIQUE,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) DEFAULT 'HQ',
  `userId` VARCHAR(50) NULL,
  `studentId` VARCHAR(50) NULL,
  `requesterName` VARCHAR(150) NOT NULL,
  `requesterRole` VARCHAR(50) DEFAULT 'member',
  `category` VARCHAR(80) DEFAULT 'General Query',
  `subject` VARCHAR(200) NOT NULL,
  `description` TEXT NOT NULL,
  `priority` VARCHAR(30) DEFAULT 'normal',
  `status` VARCHAR(30) DEFAULT 'open',
  `adminReply` TEXT NULL,
  `assignedTo` VARCHAR(100) NULL,
  `resolvedBy` VARCHAR(100) NULL,
  `resolvedAt` VARCHAR(100) NULL,
  `screenshot` TEXT NULL,
  `createdAt` VARCHAR(100) NOT NULL,
  `updatedAt` VARCHAR(100) NOT NULL,
  INDEX `idx_tkt_inst_status` (`institutionId`, `status`),
  INDEX `idx_tkt_user` (`userId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `version_history` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `version` VARCHAR(30) NOT NULL UNIQUE,
  `title` VARCHAR(180) NOT NULL,
  `notes` TEXT NULL,
  `releasedBy` VARCHAR(100) NULL,
  `releasedAt` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `training_schedules` (
  `id` VARCHAR(60) NOT NULL PRIMARY KEY,
  `institutionId` VARCHAR(50) NOT NULL DEFAULT 'inst_default',
  `branchId` VARCHAR(50) NOT NULL DEFAULT 'all',
  `dayOfWeek` VARCHAR(30) NOT NULL,
  `startTime` VARCHAR(20) NOT NULL DEFAULT '17:30',
  `endTime` VARCHAR(20) NOT NULL DEFAULT '19:00',
  `sessionTitle` VARCHAR(150) NOT NULL,
  `programFocus` VARCHAR(150) NULL,
  `instructorName` VARCHAR(120) NULL,
  `isActive` TINYINT(1) DEFAULT 1,
  `sortOrder` INT DEFAULT 1,
  `updatedBy` VARCHAR(100) NULL,
  `updatedAt` VARCHAR(100) NULL,
  INDEX `idx_sched_inst_branch` (`institutionId`, `branchId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

<?php
// OxyFit - Secure Account Provisioning & Reserved Core Account Guard
// Zero hardcoded plaintext passwords. Uses environment variables, setup wizard input,
// or one-time cryptographically random bootstrap credentials requiring immediate rotation.
// Exception: confirmed localhost-only may use oxyfitLocalDevDefaultPassword() with mustChangePassword=1.

require_once __DIR__ . '/localhost_dev.php';

function generateStrongInitialSecret($length = 16) {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

function getEnvCredential($key) {
    $val = getenv($key);
    if ($val !== false && trim((string)$val) !== '') {
        return trim((string)$val);
    }
    if (!empty($_ENV[$key])) {
        return trim((string)$_ENV[$key]);
    }
    return null;
}

function ensureReservedAccounts(PDO $pdo, array $opts = []) {
    $now = date('c');
    $bootstrapNotes = [];

    // 1. Ensure single Root Core Administrator (username: 'root', role: 'root')
    $rootStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = 'root' OR LOWER(role) IN ('root', 'super_admin') ORDER BY CASE WHEN LOWER(username) = 'root' THEN 0 ELSE 1 END ASC LIMIT 1");
    $rootStmt->execute();
    $existingRoot = $rootStmt->fetch(PDO::FETCH_ASSOC);

    $suppliedRootPass = !empty($opts['rootPassword']) ? (string)$opts['rootPassword'] : getEnvCredential('OXYFIT_ROOT_PASSWORD');
    // The installer types ROOT's own password, so it may waive ROOT's forced change separately.
    $rootRequireChange = array_key_exists('requireRootChange', $opts) ? !empty($opts['requireRootChange']) : !empty($opts['requireChange']);
    $forceReset = !empty($opts['forceReset']);

    if (!$existingRoot) {
        $isLocal = oxyfitIsLocalDevelopmentEnvironment() && empty($opts['customerInstall']);
        if ($isLocal && oxyfitLocalDevDefaultPassword() === '') {
            $isLocal = false;
        }
        if ($suppliedRootPass === null && $isLocal) {
            $rootPlain = oxyfitLocalDevDefaultPassword();
            $rootMustChange = 1;
        } else {
            $rootPlain = $suppliedRootPass ?: generateStrongInitialSecret(18);
            $rootMustChange = ($suppliedRootPass === null) ? 1 : ($rootRequireChange ? 1 : 0);
        }
        $rootEmail = trim((string)($opts['rootEmail'] ?? 'root@platform.local'));
        $rootName = trim((string)($opts['rootName'] ?? 'Platform Root Administrator'));
        $rootHash = password_hash($rootPlain, PASSWORD_BCRYPT, ['cost' => 12]);

        $pdo->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, monthlySalary, staffId, isSystemReserved, mustChangePassword) VALUES (?, 'inst_default', 'root', ?, ?, ?, '', 'root', 'HQ', ?, 'Core Platform Administrator', 'Platform Engineering', ?, 'active', ?, ?, ?, 0, NULL, 1, ?)")
            ->execute([
                'root_0',
                $rootHash,
                $rootName,
                $rootEmail,
                json_encode(['*']),
                date('Y-m-d'),
                $now,
                $now,
                json_encode(['*']),
                $rootMustChange
            ]);

        if ($suppliedRootPass === null && !$isLocal) {
            $bootstrapNotes['root'] = $rootPlain;
        }
        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', 'root_0', 'Localhost ROOT account created with default password (must change on login).', ['status' => 'success'], ['id' => 'root_0', 'username' => 'root', 'role' => 'root', 'name' => $rootName]);
        }
    } else {
        // Normalize reserved root attributes & enforce single root (keep account usable)
        $pdo->prepare("UPDATE users SET username = 'root', role = 'root', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?")
            ->execute([$now, $existingRoot['id']]);
        if ($forceReset && $suppliedRootPass) {
            $rootEmailUpd = trim((string)($opts['rootEmail'] ?? ($existingRoot['email'] ?? 'root@platform.local')));
            $rootNameUpd = trim((string)($opts['rootName'] ?? ($existingRoot['name'] ?? 'Platform Root Administrator')));
            $pdo->prepare("UPDATE users SET password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([password_hash($suppliedRootPass, PASSWORD_BCRYPT, ['cost' => 12]), $rootEmailUpd, $rootNameUpd, $rootRequireChange ? 1 : 0, $now, $existingRoot['id']]);
        }
    }

    // 2. Ensure single Reserved Default Tenant Administrator (username: 'admin', role: 'admin', institutionId: 'inst_default')
    $adminStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = 'admin' LIMIT 1");
    $adminStmt->execute();
    $existingAdmin = $adminStmt->fetch(PDO::FETCH_ASSOC);

    $suppliedAdminPass = !empty($opts['adminPassword']) ? (string)$opts['adminPassword'] : getEnvCredential('OXYFIT_ADMIN_PASSWORD');

    if (!$existingAdmin) {
        $isLocal = oxyfitIsLocalDevelopmentEnvironment() && empty($opts['customerInstall']);
        if ($isLocal && oxyfitLocalDevDefaultPassword() === '') {
            $isLocal = false;
        }
        if ($suppliedAdminPass === null && $isLocal) {
            $adminPlain = oxyfitLocalDevDefaultPassword();
            $adminMustChange = 1;
        } else {
            $adminPlain = $suppliedAdminPass ?: generateStrongInitialSecret(16);
            $adminMustChange = ($suppliedAdminPass === null) ? 1 : (!empty($opts['requireChange']) ? 1 : 0);
        }
        $adminName = trim((string)($opts['adminName'] ?? 'OxyFit Administrator'));
        $adminEmail = trim((string)($opts['adminEmail'] ?? 'admin@oxyfit.app'));
        $adminHash = password_hash($adminPlain, PASSWORD_BCRYPT, ['cost' => 12]);

        $pdo->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, monthlySalary, staffId, isSystemReserved, mustChangePassword) VALUES (?, 'inst_default', 'admin', ?, ?, ?, '', 'admin', 'HQ', ?, 'Tenant Administrator', 'Administration', ?, 'active', ?, ?, ?, 0, NULL, 1, ?)")
            ->execute([
                '1',
                $adminHash,
                $adminName,
                $adminEmail,
                json_encode(['HQ']),
                date('Y-m-d'),
                $now,
                $now,
                json_encode([]),
                $adminMustChange
            ]);

        if ($suppliedAdminPass === null && !$isLocal) {
            $bootstrapNotes['admin'] = $adminPlain;
        }
        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', '1', 'Localhost ADMIN account created with default password (must change on login).', ['status' => 'success'], ['id' => '1', 'username' => 'admin', 'role' => 'admin', 'name' => $adminName]);
        }
    } else {
        $pdo->prepare("UPDATE users SET institutionId = 'inst_default', role = 'admin', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?")
            ->execute([$now, $existingAdmin['id']]);
        if ($forceReset && $suppliedAdminPass) {
            $admEmailUpd = trim((string)($opts['adminEmail'] ?? ($existingAdmin['email'] ?? 'admin@oxyfit.app')));
            $admNameUpd = trim((string)($opts['adminName'] ?? ($existingAdmin['name'] ?? 'OxyFit Administrator')));
            $pdo->prepare("UPDATE users SET password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([password_hash($suppliedAdminPass, PASSWORD_BCRYPT, ['cost' => 12]), $admEmailUpd, $admNameUpd, !empty($opts['requireChange']) ? 1 : 0, $now, $existingAdmin['id']]);
        }
    }

    // Write secure one-time bootstrap secret file ONLY if random credentials were generated outside env/setup
    if (!empty($bootstrapNotes)) {
        $noticePath = __DIR__ . '/../config/.bootstrap_credentials.json';
        $payload = json_encode([
            'generatedAt' => $now,
            'warning' => 'One-time initial passwords generated because OXYFIT_ROOT_PASSWORD / OXYFIT_ADMIN_PASSWORD env vars were unset. Change immediately upon login and delete this file.',
            'credentials' => $bootstrapNotes
        ], JSON_PRETTY_PRINT);
        if (@file_put_contents($noticePath, $payload) === false) {
            throw new RuntimeException('Unable to write one-time bootstrap credentials file. Set OXYFIT_ROOT_PASSWORD / OXYFIT_ADMIN_PASSWORD environment variables or make config/ writable.');
        }
        @chmod($noticePath, 0600);
    }

    // Re-assert localhost defaults when accounts already exist but still require rotation.
    if (empty($opts['customerInstall'])) {
        oxyfitEnsureLocalDevDefaultAccounts($pdo);
    }
}

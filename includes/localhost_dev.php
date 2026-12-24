<?php
/**
 * Secure localhost development detection for OxyFit.
 *
 * Default ROOT/ADMIN dev passwords may ONLY be applied when this
 * function returns true. Detection uses request host + server address —
 * never a user-editable "I am local" flag alone.
 */

function oxyfitIsLoopbackHost(?string $host): bool {
    $host = strtolower(trim((string)$host));
    if ($host === '') {
        return false;
    }
    // Strip port
    if (strpos($host, ':') !== false && strpos($host, ']') === false) {
        $host = explode(':', $host, 2)[0];
    }
    $host = trim($host, '[]');
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }
    // 127.0.0.0/8
    if (preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host)) {
        return true;
    }
    return false;
}

/**
 * True only when both the HTTP Host and the server bind address look like loopback,
 * OR when running under PHP CLI built-in server bound to 127.0.0.1 / ::1.
 */
function oxyfitIsLocalDevelopmentEnvironment(): bool {
    // Explicit production override — never treat as local.
    $forceProd = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($forceProd, ['production', 'prod', 'staging', 'live'], true)) {
        return false;
    }

    // Behind a same-host reverse proxy REMOTE_ADDR is loopback and Host is client-controlled,
    // so any forwarding header means the real client may be remote.
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_X_FORWARDED_HOST', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $proxyHeader) {
        if (!empty($_SERVER[$proxyHeader])) {
            return false;
        }
    }

    $httpHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    $serverName = (string)($_SERVER['SERVER_NAME'] ?? '');
    $serverAddr = (string)($_SERVER['SERVER_ADDR'] ?? '');
    $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');

    $hostOk = oxyfitIsLoopbackHost($httpHost) || oxyfitIsLoopbackHost($serverName);
    $addrOk = oxyfitIsLoopbackHost($serverAddr) || $serverAddr === '' || $serverAddr === '0.0.0.0';
    // Built-in PHP server often reports SERVER_ADDR as empty; require remote also loopback.
    $remoteOk = oxyfitIsLoopbackHost($remoteAddr) || php_sapi_name() === 'cli';

    if ($hostOk && $addrOk && $remoteOk) {
        return true;
    }

    // CLI / local tooling without HTTP context
    if (php_sapi_name() === 'cli' && empty($_SERVER['HTTP_HOST'])) {
        // Only allow when not marked production.
        return $forceProd === '' || $forceProd === 'local' || $forceProd === 'development' || $forceProd === 'dev';
    }

    return false;
}

/**
 * Local-only bootstrap password. Read from OXYFIT_LOCAL_DEV_PASSWORD or the gitignored
 * config/local_dev_password.txt so it never ships in the repository or release packages.
 * Returns '' when not configured, which disables default accounts entirely.
 */
function oxyfitLocalDevDefaultPassword(): string {
    $env = trim((string)(getenv('OXYFIT_LOCAL_DEV_PASSWORD') ?: ''));
    if ($env !== '') {
        return $env;
    }
    $file = __DIR__ . '/../config/local_dev_password.txt';
    if (is_file($file) && is_readable($file)) {
        return trim((string)strtok((string)file_get_contents($file), "\r\n"));
    }
    return '';
}

/** True for the well-known dev bootstrap password (matched by SHA-256 so the plaintext is not shipped) or the configured one. */
function oxyfitIsKnownDevDefaultPassword(string $password): bool {
    if ($password === '') {
        return false;
    }
    if (hash_equals('7060c4640fd24892a9000b5c47997dd97822551498c5cb25946b7f7d99835550', hash('sha256', $password))) {
        return true;
    }
    $configured = oxyfitLocalDevDefaultPassword();
    return $configured !== '' && hash_equals($configured, $password);
}

/**
 * Apply localhost-only default credentials for root/admin when:
 * - Environment is confirmed local
 * - Account exists
 * - Account still has mustChangePassword OR was never given a custom password marker
 *
 * Returns notes for logging (never return the password to HTTP clients in production paths).
 */
function oxyfitEnsureLocalDevDefaultAccounts(PDO $pdo): array {
    if (!oxyfitIsLocalDevelopmentEnvironment()) {
        return ['applied' => false, 'reason' => 'not_localhost'];
    }
    // Explicit env credentials or test harness — never clobber with the dev default.
    $envFlag = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($envFlag, ['test', 'testing', 'ci'], true)) {
        return ['applied' => false, 'reason' => 'test_env'];
    }
    $hasEnvRoot = (getenv('OXYFIT_ROOT_PASSWORD') !== false && trim((string)getenv('OXYFIT_ROOT_PASSWORD')) !== '')
        || (!empty($_ENV['OXYFIT_ROOT_PASSWORD']));
    $hasEnvAdmin = (getenv('OXYFIT_ADMIN_PASSWORD') !== false && trim((string)getenv('OXYFIT_ADMIN_PASSWORD')) !== '')
        || (!empty($_ENV['OXYFIT_ADMIN_PASSWORD']));
    if ($hasEnvRoot || $hasEnvAdmin) {
        return ['applied' => false, 'reason' => 'env_credentials_present'];
    }
    if (!function_exists('oxyfitHashPassword')) {
        require_once __DIR__ . '/security_policy.php';
    }
    $plain = oxyfitLocalDevDefaultPassword();
    if ($plain === '') {
        return ['applied' => false, 'reason' => 'no_local_dev_password_configured'];
    }
    $now = date('c');
    $applied = [];

    foreach ([['root', 'root_0'], ['admin', '1']] as [$username, $fallbackId]) {
        $stmt = $pdo->prepare("SELECT id, username, role, password, mustChangePassword, passwordChangedAt FROM users WHERE LOWER(username) = ? LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        // Only set the well-known local password when:
        // - account still requires a change, OR
        // - marker is pending, OR
        // - marker never applied and password was never rotated (fresh/legacy local bootstrap).
        $must = (int)($row['mustChangePassword'] ?? 0) === 1;
        $neverRotated = empty($row['passwordChangedAt']);
        $markerKey = 'local_dev_default_' . $username;
        $marker = '';
        try {
            $mStmt = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
            $mStmt->execute([$markerKey]);
            $marker = (string)$mStmt->fetchColumn();
        } catch (Throwable $e) {
        }
        if ($marker === 'applied') {
            continue;
        }
        if (!$must && $marker !== 'pending' && !($marker === '' && $neverRotated)) {
            continue;
        }
        $hash = oxyfitHashPassword($plain);
        $pdo->prepare("UPDATE users SET password = ?, mustChangePassword = 1, passwordChangedAt = NULL, updatedAt = ? WHERE id = ?")
            ->execute([$hash, $now, $row['id']]);
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? "INSERT INTO config (`key`, `value`) VALUES (?, 'applied') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
            : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, 'applied')";
        $pdo->prepare($sql)->execute([$markerKey]);
        $applied[] = $username;
        if (function_exists('logAudit')) {
            logAudit('security', 'local_dev_default_password', 'user', $row['id'], "Localhost-only default password applied for @{$username} (must change on next login).", ['status' => 'success', 'environment' => 'localhost'], [
                'id' => $row['id'], 'username' => $username, 'role' => $row['role'] ?? $username, 'name' => $username
            ]);
        }
    }

    return ['applied' => !empty($applied), 'accounts' => $applied];
}

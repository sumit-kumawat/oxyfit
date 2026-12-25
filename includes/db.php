<?php
// OxyFit - Resilient PDO Database Access Layer (MySQL + SQLite)

if (file_exists(__DIR__ . '/../config/database.php')) {
    require_once __DIR__ . '/../config/database.php';
}
require_once __DIR__ . '/migrations.php';
// Load helper functions (getDefaultEcosystemIdConfig, etc.) before seeding can run.
// require_once keeps the db<->functions cycle safe: all files only define functions
// at include time; getDB()/migrations execute after every include has completed.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/services/identifiers.php';

function getDbLastError() {
    global $__oxyfit_db_last_error;
    return $__oxyfit_db_last_error ?? null;
}

function getDB($forceReconnect = false) {
    static $pdo = null;
    static $migrated = false;
    global $__oxyfit_db_last_error;

    if ($forceReconnect) {
        $pdo = null;
        $migrated = false;
    }

    if ($pdo !== null) {
        return $pdo;
    }

    $driver = defined('DB_DRIVER') ? strtolower(DB_DRIVER) : 'auto';
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    // 1. Try MySQL if driver is 'mysql' or 'auto'
    if (($driver === 'mysql' || $driver === 'auto') && defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER')) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . (defined('DB_PORT') ? DB_PORT : '3306') . ";dbname=" . DB_NAME . ";charset=" . (defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
            $mysqlOpts = $options + [PDO::ATTR_TIMEOUT => 3];
            $pdo = new PDO($dsn, DB_USER, defined('DB_PASS') ? DB_PASS : '', $mysqlOpts);
            $__oxyfit_db_last_error = null;
        } catch (PDOException $e) {
            $__oxyfit_db_last_error = $e->getMessage();
            $pdo = null;
            if ($driver === 'mysql') {
                return null;
            }
        }
    }

    // 2. Use SQLite if driver is 'sqlite' or 'auto' fallback
    if ($pdo === null && ($driver === 'sqlite' || $driver === 'auto')) {
        $sqlitePath = defined('SQLITE_FILE') ? SQLITE_FILE : (__DIR__ . '/../oxyfit_manager.sqlite');
        try {
            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            $__oxyfit_db_last_error = null;
        } catch (PDOException $e) {
            $__oxyfit_db_last_error = $e->getMessage();
            $pdo = null;
            return null;
        }
    }

    // 3. Run idempotent migrations & seed once per request lifecycle
    if ($pdo !== null && !$migrated) {
        $migrated = true;
        try {
            runDatabaseMigrations($pdo);
        } catch (Throwable $me) {
            $__oxyfit_db_last_error = $me->getMessage();
            error_log('[DB Migration Error] ' . $me->getMessage());
        }
    }

    return $pdo;
}

function checkDBConnection() {
    $db = getDB();
    if (!$db) {
        return false;
    }
    try {
        $res = $db->query("SELECT 1");
        return $res !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function getDbDriverName() {
    $db = getDB();
    if (!$db) return 'offline';
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function dbRunInTransaction(callable $fn) {
    $db = getDB();
    if (!$db) {
        throw new Exception('Database connection unavailable.');
    }
    $startedTx = false;
    $savepoint = null;
    static $savepointSeq = 0;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    } else {
        // Nested call: isolate with a savepoint so a caught inner failure does not
        // leave partial writes behind in the outer transaction.
        $savepointSeq++;
        $savepoint = 'oxyfit_sp_' . $savepointSeq;
        $db->exec("SAVEPOINT {$savepoint}");
    }
    try {
        $result = $fn($db);
        if ($startedTx) {
            if ($db->inTransaction()) {
                $db->commit();
            }
        } elseif ($savepoint !== null) {
            $db->exec("RELEASE SAVEPOINT {$savepoint}");
        }
        return $result;
    } catch (Throwable $e) {
        if ($startedTx) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        } elseif ($savepoint !== null) {
            try {
                $db->exec("ROLLBACK TO SAVEPOINT {$savepoint}");
                $db->exec("RELEASE SAVEPOINT {$savepoint}");
            } catch (Throwable $re) {
                // Keep the original failure; outer transaction semantics remain intact.
            }
        }
        throw $e;
    }
}

function renderDatabaseErrorPage() {
    http_response_code(503);
    $errMsg = getDbLastError() ?: 'Unable to connect to configured database.';
    error_log('[DB Error] ' . $errMsg);
    $debug = (defined('APP_DEBUG') && APP_DEBUG)
        || in_array(strtolower((string)getenv('OXYFIT_DEBUG')), ['1', 'true', 'yes', 'on'], true);
    $dbHost = defined('DB_HOST') ? DB_HOST : 'Not Configured';
    $dbName = defined('DB_NAME') ? DB_NAME : 'Not Configured';
    $dbDriver = defined('DB_DRIVER') ? DB_DRIVER : 'auto';
    $showSetupLink = $debug;
    ?>
    <!DOCTYPE html>
    <html lang="en" class="h-full bg-slate-50">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>503 Database Unavailable | OxyFit</title>
      <link rel="icon" type="image/png" href="assets/oxyfit-icon.png">
      <script src="https://cdn.tailwindcss.com"></script>
      <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
      <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet" />
      <link rel="stylesheet" href="styles.css" />
    </head>
    <body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col justify-between p-4 md:p-8">
      <header class="max-w-4xl mx-auto w-full flex items-center justify-between py-4 border-b border-slate-200">
        <div class="flex items-center gap-3">
          <div class="w-12 h-12 rounded-[12px] bg-white p-1.5 shadow-md border border-slate-200 flex items-center justify-center">
            <img src="assets/oxyfit-logo.png" alt="OxyFit Logo" class="max-w-full max-h-full object-contain" />
          </div>
          <div>
            <h1 class="font-extrabold text-lg text-slate-900 tracking-tight flex items-center gap-2">
              <span>OxyFit</span>
              <span class="text-[10px] font-bold px-2 py-0.5 rounded-[12px] bg-red-100 text-red-700 border border-red-200">DB Error</span>
            </h1>
            <p class="text-xs text-slate-500 font-medium">Database Connection & Access Error</p>
          </div>
        </div>
      </header>

      <main class="max-w-lg mx-auto w-full bg-white rounded-[12px] border border-red-200 shadow-2xl p-6 md:p-8 my-auto text-center space-y-6">
        <div class="w-20 h-20 rounded-[12px] bg-red-50 text-red-600 border border-red-200 mx-auto flex items-center justify-center">
          <span class="material-symbols-outlined text-4xl">database_off</span>
        </div>

        <div class="space-y-2">
          <h2 class="text-2xl font-extrabold text-slate-900 tracking-tight">Database Connection Error</h2>
          <p class="text-xs text-slate-600 leading-relaxed font-medium">
            The application cannot establish a connection to the configured database.
          </p>
        </div>

        <?php if ($debug): ?>
        <div class="bg-slate-50 p-4 rounded-[12px] border border-slate-200 text-left space-y-2 text-xs font-mono">
          <div class="flex justify-between border-b border-slate-200 pb-1.5">
            <span class="text-slate-500 font-sans font-bold">Driver Mode:</span>
            <span class="text-slate-900 font-bold"><?= htmlspecialchars($dbDriver) ?></span>
          </div>
          <div class="flex justify-between border-b border-slate-200 pb-1.5">
            <span class="text-slate-500 font-sans font-bold">Target DB Host:</span>
            <span class="text-slate-900 font-bold"><?= htmlspecialchars($dbHost) ?></span>
          </div>
          <div class="flex justify-between border-b border-slate-200 pb-1.5">
            <span class="text-slate-500 font-sans font-bold">Database Name:</span>
            <span class="text-slate-900 font-bold"><?= htmlspecialchars($dbName) ?></span>
          </div>
          <div class="text-red-600 font-bold break-words pt-1"><?= htmlspecialchars($errMsg) ?></div>
        </div>
        <?php else: ?>
        <div class="bg-slate-50 p-4 rounded-[12px] border border-slate-200 text-left text-xs text-slate-600 font-medium">
          Please try again in a moment. If the problem persists, contact your system administrator.
        </div>
        <?php endif; ?>

        <div class="flex flex-col sm:flex-row items-center justify-center gap-3 pt-2">
          <button onclick="location.reload()" class="w-full sm:w-auto px-6 py-3 bg-slate-900 hover:bg-slate-800 text-white font-extrabold text-xs rounded-[12px] shadow transition flex items-center justify-center gap-2">
            <span class="material-symbols-outlined text-sm">refresh</span>
            <span>Retry Connection</span>
          </button>
          <?php if ($showSetupLink): ?>
          <a href="setup?force=1" class="w-full sm:w-auto px-6 py-3 bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs rounded-[12px] shadow transition flex items-center justify-center gap-2">
            <span class="material-symbols-outlined text-sm">settings_suggest</span>
            <span>Setup Wizard</span>
          </a>
          <?php endif; ?>
        </div>
      </main>

      <footer class="max-w-4xl mx-auto w-full text-center py-4 text-xs text-slate-400 font-medium">
        OxyFit • System Diagnostics & Access Control
      </footer>
    </body>
    </html>
    <?php
}

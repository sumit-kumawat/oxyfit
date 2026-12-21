<?php
// OxyFit Manager - Database Configuration
// DB_DRIVER: 'auto' (tries MySQL, falls back to SQLite if MySQL unreachable), 'mysql', or 'sqlite'
define('DB_DRIVER', getenv('DB_DRIVER') ?: 'auto');
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'oxyfit_manager');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

define('SQLITE_FILE', getenv('SQLITE_FILE') ?: (__DIR__ . '/../oxyfit_manager.sqlite'));
define('JSON_DB_FILE', getenv('JSON_DB_FILE') ?: (__DIR__ . '/../db.json'));

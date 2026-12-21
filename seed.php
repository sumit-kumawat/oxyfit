<?php
// OxyFit - Database Seeder & Schema Initializer Script
// Delegates safely to includes/migrations.php without duplicating schema or inserting dummy data.

require_once __DIR__ . '/includes/db.php';

function seedDatabase() {
    $db = getDB();
    if (!$db) return false;
    runDatabaseMigrations($db);
    return true;
}

if (basename(__FILE__) === basename($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $ok = seedDatabase();
    echo $ok ? "Database schema check completed successfully.\n" : "Database connection failed.\n";
}

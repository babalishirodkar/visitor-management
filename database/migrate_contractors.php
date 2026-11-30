<?php
/**
 * Migration: Contractor & Temporary Workforce Module
 * 
 * Sets up and aligns schema for contractors, work orders, workers, documents,
 * worker cards, and gate events. Idempotent.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/contractor_helper.php';

echo "=== GateDesk Contractor & Temporary Workforce Migration ===\n";

try {
    $pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    contractor_ensure_schema($pdo);
    echo "SUCCESS: Contractor schema verified and updated successfully!\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}


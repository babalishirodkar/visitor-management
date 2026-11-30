<?php
/**
 * Migration: Visitor Vehicle Capture
 * 
 * Idempotent migration that adds pass_id to vehicle_logs if it does not already exist.
 * Backfills nothing.
 */
require_once __DIR__ . '/../config.php';

echo "=== GateDesk Visitor Vehicle Migration ===\n";

try {
    $pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // Check if vehicle_logs table exists
    $tableExists = $pdo->query("SHOW TABLES LIKE 'vehicle_logs'")->fetch();
    if (!$tableExists) {
        echo "Table 'vehicle_logs' does not exist. Skipping.\n";
        exit(0);
    }

    // Check if pass_id column exists on vehicle_logs
    $colStmt = $pdo->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'pass_id'");
    $hasPassId = $colStmt->fetch();

    if (!$hasPassId) {
        echo "Adding column `pass_id` to `vehicle_logs`...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `pass_id` INT UNSIGNED NULL AFTER `linked_ref`");
        echo "Column `pass_id` added successfully.\n";
    } else {
        echo "Column `pass_id` already exists on `vehicle_logs`.\n";
    }

    // Check if idx_vlog_pass_id index exists
    $idxStmt = $pdo->query("SHOW INDEX FROM `vehicle_logs` WHERE Key_name = 'idx_vlog_pass_id'");
    $hasIndex = $idxStmt->fetch();

    if (!$hasIndex) {
        echo "Adding index `idx_vlog_pass_id` on `vehicle_logs`(`pass_id`)...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD INDEX `idx_vlog_pass_id` (`pass_id`)");
        echo "Index `idx_vlog_pass_id` created successfully.\n";
    } else {
        echo "Index `idx_vlog_pass_id` already exists.\n";
    }

    echo "Migration completed successfully.\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}


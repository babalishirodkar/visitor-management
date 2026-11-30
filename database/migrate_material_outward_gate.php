<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// 1. Columns for material_movements
$columns = [
    'material_movements' => [
        'pass_status' => "ENUM('Not issued', 'Active', 'Used', 'Expired', 'Revoked', 'Cancelled') NOT NULL DEFAULT 'Not issued'",
        'valid_until' => "DATE DEFAULT NULL",
        'driver_phone' => "VARCHAR(30) DEFAULT NULL",
    ],
];

foreach ($columns as $table => $definitions) {
    foreach ($definitions as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $check->execute([$table, $column]);
        if ((int)$check->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }
}

// 2. Ensure status enum in material_movements includes 'Rejected'
$pdo->exec("ALTER TABLE material_movements MODIFY status ENUM('Pending approval', 'Approved', 'Rejected', 'Received', 'Received – shortage', 'Received – damage', 'Released', 'Overdue', 'Closed', 'Cancelled') DEFAULT 'Pending approval'");

// 3. Create material_gate_events table if not exists
$tableCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$tableCheck->execute(['material_gate_events']);
if ((int)$tableCheck->fetchColumn() === 0) {
    $pdo->exec("CREATE TABLE `material_gate_events` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `movement_id` INT UNSIGNED NOT NULL,
        `event_type` VARCHAR(50) NOT NULL,
        `gate_id` INT UNSIGNED DEFAULT NULL,
        `guard_user_id` INT UNSIGNED DEFAULT NULL,
        `guard_name` VARCHAR(100) DEFAULT NULL,
        `vehicle_number` VARCHAR(50) DEFAULT NULL,
        `driver_name` VARCHAR(100) DEFAULT NULL,
        `remarks` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_mat_gate_events_movement` (`movement_id`),
        CONSTRAINT `fk_mat_gate_events_movement` FOREIGN KEY (`movement_id`) REFERENCES `material_movements` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_mat_gate_events_gate` FOREIGN KEY (`gate_id`) REFERENCES `gates` (`id`) ON DELETE SET NULL,
        CONSTRAINT `fk_mat_gate_events_guard` FOREIGN KEY (`guard_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB");
}

// 4. Populate existing material_movements pass_status and valid_until
$validDays = defined('MATERIAL_OUT_PASS_VALID_DAYS') ? (int)MATERIAL_OUT_PASS_VALID_DAYS : 3;
$pdo->exec("UPDATE material_movements SET pass_status = 'Used' WHERE movement_type = 'outward' AND status = 'Released' AND pass_status = 'Not issued'");
$pdo->exec("UPDATE material_movements SET pass_status = 'Active', valid_until = COALESCE(valid_until, DATE_ADD(created_at, INTERVAL {$validDays} DAY)) WHERE movement_type = 'outward' AND status = 'Approved' AND pass_status = 'Not issued'");
$pdo->exec("UPDATE material_movements SET pass_status = 'Cancelled' WHERE movement_type = 'outward' AND status IN ('Cancelled', 'Rejected') AND pass_status = 'Not issued'");

// 5. Initialize counters table for outward passes (out_<year>)
$counterTableCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$counterTableCheck->execute(['counters']);
if ((int)$counterTableCheck->fetchColumn() === 0) {
    $pdo->exec('CREATE TABLE counters (name VARCHAR(50) PRIMARY KEY, value BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
}

$outCounters = [];
$curYearKey = 'out_' . date('y');
$outCounters[$curYearKey] = 0;

$stmt = $pdo->query("SELECT pass_code FROM material_movements WHERE movement_type = 'outward'");
foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
    if (preg_match('/^OUT-(\d{2})-(\d+)$/i', (string)$code, $matches)) {
        $counterName = 'out_' . $matches[1];
        $val = (int)$matches[2];
        $outCounters[$counterName] = max($outCounters[$counterName] ?? 0, $val);
    }
}

$upsert = $pdo->prepare('INSERT INTO counters (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = GREATEST(value, VALUES(value))');
foreach ($outCounters as $cName => $cVal) {
    $upsert->execute([$cName, $cVal]);
}

echo "Material outward gate migration completed successfully.\n";

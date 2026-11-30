<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// 1. Columns for material_movements
$matColumns = [
    'pass_status'  => "ENUM('Not issued', 'Active', 'Used', 'Expired', 'Revoked', 'Cancelled') NOT NULL DEFAULT 'Not issued'",
    'valid_until'  => "DATE DEFAULT NULL",
    'qr_payload'   => "VARCHAR(60) DEFAULT NULL",
    'print_count'  => "INT NOT NULL DEFAULT 0",
    'driver_name'  => "VARCHAR(100) DEFAULT NULL",
    'driver_phone' => "VARCHAR(30) DEFAULT NULL",
];

foreach ($matColumns as $col => $def) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute(['material_movements', $col]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `material_movements` ADD COLUMN `{$col}` {$def}");
    }
}

// 2. Unique index on material_movements (site_id, pass_code)
$idxStmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'material_movements' AND INDEX_NAME = 'uniq_mat_site_pass'");
$idxStmt->execute();
if ((int)$idxStmt->fetchColumn() === 0) {
    // Check if an existing unique index already covers (site_id, pass_code)
    $hasComposite = false;
    $allIdx = $pdo->query("SHOW INDEX FROM material_movements WHERE Non_unique = 0")->fetchAll(PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($allIdx as $row) {
        $grouped[$row['Key_name']][] = $row['Column_name'];
    }
    foreach ($grouped as $keyName => $cols) {
        if ($cols === ['site_id', 'pass_code'] || $cols === ['pass_code', 'site_id']) {
            $hasComposite = true;
            break;
        }
    }
    if (!$hasComposite) {
        $pdo->exec("ALTER TABLE `material_movements` ADD UNIQUE KEY `uniq_mat_site_pass` (`site_id`, `pass_code`)");
    }
}

// 3. Columns for vehicle_logs (exit tracking)
$vlogColumns = [
    'exit_gate_id'       => "INT UNSIGNED DEFAULT NULL",
    'exit_guard_user_id' => "INT UNSIGNED DEFAULT NULL",
];

foreach ($vlogColumns as $col => $def) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute(['vehicle_logs', $col]);
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `{$col}` {$def}");
    }
}

// 4. Ensure material_gate_events table exists with required indexes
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
        KEY `idx_mat_gate_events_created` (`created_at`),
        CONSTRAINT `fk_mat_gate_events_movement` FOREIGN KEY (`movement_id`) REFERENCES `material_movements` (`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_mat_gate_events_gate` FOREIGN KEY (`gate_id`) REFERENCES `gates` (`id`) ON DELETE SET NULL,
        CONSTRAINT `fk_mat_gate_events_guard` FOREIGN KEY (`guard_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
    ) ENGINE=InnoDB");
} else {
    // Check if idx_mat_gate_events_created index exists
    $idxCreated = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'material_gate_events' AND INDEX_NAME = 'idx_mat_gate_events_created'");
    $idxCreated->execute();
    if ((int)$idxCreated->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `material_gate_events` ADD KEY `idx_mat_gate_events_created` (`created_at`)");
    }
}

// 5. Backfill existing inward material_movements
$validDays = defined('MATERIAL_IN_PASS_VALID_DAYS') ? (int)MATERIAL_IN_PASS_VALID_DAYS : 30;

// QR payload for all inward passes
$pdo->exec("UPDATE material_movements SET qr_payload = CONCAT('GD|IN|', pass_code) WHERE movement_type = 'inward' AND (qr_payload IS NULL OR qr_payload = '')");

// Backfill pass_status and valid_until
$pdo->exec("UPDATE material_movements SET pass_status = 'Used' WHERE movement_type = 'inward' AND status IN ('Received', 'Received – shortage', 'Received – damage', 'Received – rejected', 'Received – excess', 'Closed') AND pass_status = 'Not issued'");
$pdo->exec("UPDATE material_movements SET pass_status = 'Active', valid_until = COALESCE(valid_until, DATE_ADD(created_at, INTERVAL {$validDays} DAY)) WHERE movement_type = 'inward' AND status IN ('Approved', 'Partially received') AND pass_status = 'Not issued'");
$pdo->exec("UPDATE material_movements SET pass_status = 'Cancelled' WHERE movement_type = 'inward' AND status IN ('Cancelled', 'Rejected') AND pass_status = 'Not issued'");

echo "Material inward pass migration completed successfully.\n";

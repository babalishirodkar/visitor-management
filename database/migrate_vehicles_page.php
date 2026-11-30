<?php
/**
 * Migration: Vehicles & Parking Management Page
 * 
 * 1. vehicles: add permit_valid_until DATE NULL if missing.
 * 2. parking_areas table: create if missing.
 * 3. vehicle_logs: add purpose VARCHAR(100) NULL, observation TEXT NULL, parking_area_id INT UNSIGNED NULL (+ FK) if missing.
 * 4. Backfill: for each site with no parking areas, create 'Visitor P-1' (capacity 20), type 'Visitor'.
 * 5. Update role_permissions for module 'vehicles':
 *    super_admin V,C,E,X; org_admin V,C,E,X; security V,C,E; auditor V,X.
 * 
 * Idempotent.
 */
require_once __DIR__ . '/../config.php';

echo "=== GateDesk Vehicles & Parking Page Migration ===\n";

try {
    $pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // 1. vehicles: add permit_valid_until DATE NULL
    $col = $pdo->query("SHOW COLUMNS FROM `vehicles` LIKE 'permit_valid_until'")->fetch();
    if (!$col) {
        echo "Adding column `permit_valid_until` to `vehicles`...\n";
        $pdo->exec("ALTER TABLE `vehicles` ADD COLUMN `permit_valid_until` DATE NULL AFTER `permit_status`");
    } else {
        echo "Column `permit_valid_until` already exists on `vehicles`.\n";
    }

    // 2. Create table parking_areas
    echo "Ensuring table `parking_areas` exists...\n";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `parking_areas` (
        `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        `site_id` INT UNSIGNED NOT NULL,
        `area_name` VARCHAR(100) NOT NULL,
        `area_type` ENUM('Visitor','Contractor / Worker','Staff','Other') NOT NULL DEFAULT 'Visitor',
        `capacity` INT NOT NULL DEFAULT 20,
        `is_active` TINYINT DEFAULT 1,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_site_area` (`site_id`, `area_name`),
        CONSTRAINT `fk_pa_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB");

    // 3. vehicle_logs: add purpose, parking_bay, observation, parking_area_id
    $colPurp = $pdo->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'purpose'")->fetch();
    if (!$colPurp) {
        echo "Adding column `purpose` to `vehicle_logs`...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `purpose` VARCHAR(100) NULL");
    }

    $colBay = $pdo->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'parking_bay'")->fetch();
    if (!$colBay) {
        echo "Adding column `parking_bay` to `vehicle_logs`...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `parking_bay` VARCHAR(50) NULL");
    }

    $colObs = $pdo->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'observation'")->fetch();
    if (!$colObs) {
        echo "Adding column `observation` to `vehicle_logs`...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `observation` TEXT NULL");
    }

    $colPa = $pdo->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'parking_area_id'")->fetch();
    if (!$colPa) {
        echo "Adding column `parking_area_id` to `vehicle_logs`...\n";
        $pdo->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `parking_area_id` INT UNSIGNED NULL");
        
        // Add foreign key constraint if not exists
        try {
            $pdo->exec("ALTER TABLE `vehicle_logs` ADD CONSTRAINT `fk_vlog_pa` FOREIGN KEY (`parking_area_id`) REFERENCES `parking_areas` (`id`) ON DELETE SET NULL");
        } catch (Throwable $e) {
            // FK might already exist
        }
    }

    // 4. Backfill: for each site with no parking areas, create 'Visitor P-1' (capacity 20), type 'Visitor'
    echo "Backfilling default parking areas for sites with none...\n";
    $sites = $pdo->query("SELECT id, site_name FROM sites WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
    $insPa = $pdo->prepare("INSERT INTO `parking_areas` (site_id, area_name, area_type, capacity, is_active) VALUES (?, 'Visitor P-1', 'Visitor', 20, 1) ON DUPLICATE KEY UPDATE id=id");
    $backfilledCount = 0;
    foreach ($sites as $st) {
        $siteId = (int)$st['id'];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM `parking_areas` WHERE site_id = ?");
        $chk->execute([$siteId]);
        if ((int)$chk->fetchColumn() === 0) {
            $insPa->execute([$siteId]);
            $backfilledCount++;
            echo "  Created 'Visitor P-1' (cap 20) for site '{$st['site_name']}' (ID {$siteId})\n";
        }
    }
    echo "Backfilled {$backfilledCount} sites.\n";

    // 5. Update role permissions for module 'vehicles':
    // super_admin V,C,E,X; org_admin V,C,E,X; security V,C,E; auditor V,X.
    echo "Updating role permissions for 'vehicles'...\n";
    $rolesMap = $pdo->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);

    $specs = [
        'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
        'org_admin'   => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
        'security'    => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>0],
        'auditor'     => ['V'=>1, 'C'=>0, 'E'=>0, 'X'=>1],
    ];

    $stmtPerm = $pdo->prepare("
        INSERT INTO role_permissions 
        (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
        VALUES (?, 'vehicles', ?, ?, ?, 0, 0, ?)
        ON DUPLICATE KEY UPDATE 
        can_view = VALUES(can_view),
        can_create = VALUES(can_create),
        can_edit = VALUES(can_edit),
        can_export = VALUES(can_export)
    ");

    foreach ($specs as $rKey => $p) {
        if (!isset($rolesMap[$rKey])) continue;
        $rId = (int)$rolesMap[$rKey];
        $stmtPerm->execute([$rId, $p['V'] ?? 0, $p['C'] ?? 0, $p['E'] ?? 0, $p['X'] ?? 0]);
    }
    echo "Role permissions updated.\n";

    echo "Migration completed successfully!\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

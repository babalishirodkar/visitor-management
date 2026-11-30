<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

// 1. Upgrade site first active gate to 'mixed' if site has no material/mixed gate
$sites = $pdo->query("SELECT id, site_name FROM sites")->fetchAll(PDO::FETCH_ASSOC);

foreach ($sites as $site) {
    $siteId = (int)$site['id'];
    $siteName = $site['site_name'];

    // Check if site has any active material or mixed gate
    $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed')");
    $checkStmt->execute([$siteId]);
    $hasMaterialGate = (int)$checkStmt->fetchColumn() > 0;

    if (!$hasMaterialGate) {
        // Find first active gate
        $findGate = $pdo->prepare("SELECT id, gate_name FROM gates WHERE site_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
        $findGate->execute([$siteId]);
        $gate = $findGate->fetch(PDO::FETCH_ASSOC);

        if (!$gate) {
            // If none active, find any gate
            $findGate = $pdo->prepare("SELECT id, gate_name FROM gates WHERE site_id = ? ORDER BY id ASC LIMIT 1");
            $findGate->execute([$siteId]);
            $gate = $findGate->fetch(PDO::FETCH_ASSOC);
        }

        if ($gate) {
            $gateId = (int)$gate['id'];
            $gateName = $gate['gate_name'];

            $pdo->prepare("UPDATE gates SET gate_type = 'mixed', is_active = 1 WHERE id = ?")->execute([$gateId]);

            // Write audit row
            $audit = $pdo->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, created_at) VALUES (NULL, 'System', 'system', 'Gate upgraded', ?, ?, '127.0.0.1', NOW())");
            $audit->execute([
                "Gate #{$gateId} ({$gateName})",
                "Upgraded first active gate to mixed because site '{$siteName}' had no material/mixed gate"
            ]);

            echo "Upgraded gate '{$gateName}' (ID: {$gateId}) for site '{$siteName}' to mixed.\n";
        } else {
            // Create a default Main Gate for this site if none exists
            $insertGate = $pdo->prepare("INSERT INTO gates (site_id, gate_name, gate_type, is_active) VALUES (?, 'Main Gate', 'mixed', 1)");
            $insertGate->execute([$siteId]);
            $newGateId = (int)$pdo->lastInsertId();

            $audit = $pdo->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, created_at) VALUES (NULL, 'System', 'system', 'Gate created', ?, ?, '127.0.0.1', NOW())");
            $audit->execute([
                "Gate #{$newGateId} (Main Gate)",
                "Created default mixed Main Gate because site '{$siteName}' had no gates"
            ]);

            echo "Created default mixed Main Gate (ID: {$newGateId}) for site '{$siteName}'.\n";
        }
    }
}

// 2. Ensure material_gate_events table exists
$pdo->exec("CREATE TABLE IF NOT EXISTS `material_gate_events` (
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

echo "Material gates and returns migration completed successfully.\n";

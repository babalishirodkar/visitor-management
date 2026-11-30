<?php
/**
 * GateDesk Database Migration Runner
 * Executes database/schema.sql on the configured MySQL server.
 */
require_once __DIR__ . '/../config.php';

echo "=== GateDesk Database Migration ===\n";
echo "Host: {$db_host}\n";
echo "Database: {$db_name}\n";
echo "User: {$db_user}\n";

try {
    // Connect without selecting DB first so we can create it
    $pdo = new PDO("mysql:host={$db_host}", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true
    ]);

    $sqlFile = __DIR__ . '/schema.sql';
    if (!file_exists($sqlFile)) {
        throw new Exception("Schema file not found at: {$sqlFile}");
    }

    $sql = file_get_contents($sqlFile);
    echo "Executing schema.sql...\n";
    $pdo->exec($sql);

    echo "SUCCESS: Database '{$db_name}' and all tables created successfully!\n";

    // Verify created tables
    $pdo->exec("USE `{$db_name}`");
    $stmt = $pdo->query("SHOW TABLES");
    $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo "\nTotal tables verified: " . count($tables) . "\n";
    foreach ($tables as $i => $tbl) {
        echo "  " . ($i + 1) . ". {$tbl}\n";
    }

    echo "\nSeeding default role permissions...\n";
    $rolesMap = $pdo->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);

    $seeds = [
        'dashboard' => [
            'super_admin' => ['V'=>1], 'org_admin' => ['V'=>1], 'receptionist' => ['V'=>1],
            'host' => ['V'=>1], 'approver' => ['V'=>1], 'security' => ['V'=>1],
            'stores' => ['V'=>1], 'contractor_mgr' => ['V'=>1], 'ehs' => ['V'=>1], 'auditor' => ['V'=>1]
        ],
        'gate' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1], 'org_admin' => ['V'=>1], 'security' => ['V'=>1, 'C'=>1, 'E'=>1]
        ],
        'appointments' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1, 'P'=>1], 'org_admin' => ['V'=>1],
            'receptionist' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1], 'host' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
            'approver' => ['V'=>1], 'security' => ['V'=>1]
        ],
        'walkin' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1], 'org_admin' => ['V'=>1],
            'receptionist' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1], 'security' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1]
        ],
        'approvals' => [
            'super_admin' => ['V'=>1, 'A'=>1], 'org_admin' => ['V'=>1], 'host' => ['V'=>1, 'A'=>1],
            'approver' => ['V'=>1, 'A'=>1], 'stores' => ['V'=>1, 'A'=>1], 'contractor_mgr' => ['V'=>1, 'A'=>1]
        ],
        'passes' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1, 'P'=>1], 'org_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
            'receptionist' => ['V'=>1, 'C'=>1, 'E'=>1], 'security' => ['V'=>1]
        ],
        'visitlog' => [
            'super_admin' => ['V'=>1, 'P'=>1], 'org_admin' => ['V'=>1, 'P'=>1],
            'security' => ['V'=>1, 'P'=>1], 'auditor' => ['V'=>1, 'P'=>1]
        ],
        'visitors' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'P'=>1], 'org_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'P'=>1],
            'receptionist' => ['V'=>1, 'C'=>1, 'E'=>1], 'security' => ['V'=>1], 'auditor' => ['V'=>1]
        ],
        'watchlist' => [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1], 'org_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
            'security' => ['V'=>1]
        ],
        'inward'        => ['org_admin'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],'stores'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],'security'=>['V'=>1,'C'=>1],'approver'=>['V'=>1],'auditor'=>['V'=>1,'P'=>1]],
        'outward'       => ['org_admin'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],'stores'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],'security'=>['V'=>1,'C'=>1],'approver'=>['V'=>1],'host'=>['V'=>1,'C'=>1],'auditor'=>['V'=>1,'P'=>1]],
        'returns'       => ['org_admin'=>['V'=>1,'C'=>1,'E'=>1,'A'=>1,'X'=>1,'P'=>1],'stores'=>['V'=>1,'C'=>1,'E'=>1,'A'=>1,'X'=>1,'P'=>1],'security'=>['V'=>1,'C'=>1],'approver'=>['V'=>1],'auditor'=>['V'=>1,'P'=>1]],
        'materiallog'   => ['super_admin'=>['V'=>1,'P'=>1],'org_admin'=>['V'=>1,'P'=>1],'stores'=>['V'=>1,'P'=>1],'security'=>['V'=>1,'P'=>1],'auditor'=>['V'=>1,'P'=>1]],
        'contractors'   => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1],'contractor_mgr'=>['V'=>1],'security'=>['V'=>1],'ehs'=>['V'=>1],'auditor'=>['V'=>1]],
        'safety'        => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1],'ehs'=>['V'=>1],'security'=>['V'=>1],'auditor'=>['V'=>1]],
        'vehicles'      => ['super_admin'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1],'org_admin'=>['V'=>1,'C'=>1,'E'=>1,'X'=>1],'security'=>['V'=>1,'C'=>1,'E'=>1],'auditor'=>['V'=>1,'X'=>1]],
        'reports'       => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1],'auditor'=>['V'=>1],'approver'=>['V'=>1],'stores'=>['V'=>1],'ehs'=>['V'=>1]],
        'notifications' => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1],'receptionist'=>['V'=>1],'host'=>['V'=>1],'approver'=>['V'=>1],'security'=>['V'=>1],'stores'=>['V'=>1],'contractor_mgr'=>['V'=>1],'ehs'=>['V'=>1]],
        'audit'         => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1],'auditor'=>['V'=>1]],
        'organization'  => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1]],
        'users'         => ['super_admin'=>['V'=>1],'org_admin'=>['V'=>1]],
    ];

    $stmtPerm = $pdo->prepare("
        INSERT INTO role_permissions 
        (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE 
        can_view = VALUES(can_view), can_create = VALUES(can_create), can_edit = VALUES(can_edit),
        can_approve = VALUES(can_approve), can_cancel = VALUES(can_cancel), can_export = VALUES(can_export)
    ");

    $permCount = 0;
    foreach ($seeds as $mod => $rolePerms) {
        foreach ($rolePerms as $rk => $p) {
            if (!isset($rolesMap[$rk])) continue;
            $roleId = $rolesMap[$rk];
            $stmtPerm->execute([
                $roleId,
                $mod,
                !empty($p['V']) ? 1 : 0,
                !empty($p['C']) ? 1 : 0,
                !empty($p['E']) ? 1 : 0,
                !empty($p['A']) ? 1 : 0,
                !empty($p['X']) ? 1 : 0,
                !empty($p['P']) ? 1 : 0
            ]);
            $permCount++;
        }
    }
    echo "SUCCESS: Seeded {$permCount} default role permissions.\n";

    // Ensure all sites have at least one active visitor or mixed gate
    $siteRows = $pdo->query("SELECT id, site_name FROM sites")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($siteRows as $s) {
        $siteId = (int)$s['id'];
        $chk = $pdo->prepare("SELECT COUNT(*) FROM gates WHERE site_id = ? AND gate_type IN ('visitor', 'mixed') AND is_active = 1");
        $chk->execute([$siteId]);
        if ((int)$chk->fetchColumn() === 0) {
            $insGate = $pdo->prepare("INSERT INTO gates (site_id, gate_name, gate_type, is_active) VALUES (?, 'Main Gate', 'visitor', 1)");
            $insGate->execute([$siteId]);
            echo "Added default visitor gate for site: {$s['site_name']}\n";
        }
    }

} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

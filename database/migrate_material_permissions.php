<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->exec("DELETE FROM role_permissions WHERE module_key IN ('material_inward', 'material_outward')");
$rolesMap = $pdo->query('SELECT role_key, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$seeds = [
    'inward' => [
        'org_admin' => ['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],
        'stores' => ['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],
        'security' => ['V'=>1,'C'=>1],
        'approver' => ['V'=>1],
        'auditor' => ['V'=>1,'P'=>1],
    ],
    'outward' => [
        'org_admin' => ['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],
        'stores' => ['V'=>1,'C'=>1,'E'=>1,'X'=>1,'P'=>1],
        'security' => ['V'=>1,'C'=>1],
        'approver' => ['V'=>1],
        'host' => ['V'=>1,'C'=>1],
        'auditor' => ['V'=>1,'P'=>1],
    ],
    'returns' => [
        'org_admin' => ['V'=>1,'C'=>1,'E'=>1,'A'=>1,'X'=>1,'P'=>1],
        'stores' => ['V'=>1,'C'=>1,'E'=>1,'A'=>1,'X'=>1,'P'=>1],
        'security' => ['V'=>1,'C'=>1],
        'approver' => ['V'=>1],
        'auditor' => ['V'=>1,'P'=>1],
    ],
];

$stmt = $pdo->prepare("INSERT INTO role_permissions
    (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE can_view=VALUES(can_view), can_create=VALUES(can_create), can_edit=VALUES(can_edit),
    can_approve=VALUES(can_approve), can_cancel=VALUES(can_cancel), can_export=VALUES(can_export)");
foreach ($seeds as $module => $rolePerms) {
    foreach ($rolePerms as $roleKey => $flags) {
        if (!isset($rolesMap[$roleKey])) continue;
        $stmt->execute([
            (int)$rolesMap[$roleKey], $module,
            !empty($flags['V']) ? 1 : 0,
            !empty($flags['C']) ? 1 : 0,
            !empty($flags['E']) ? 1 : 0,
            !empty($flags['A']) ? 1 : 0,
            !empty($flags['X']) ? 1 : 0,
            !empty($flags['P']) ? 1 : 0,
        ]);
    }
}

echo "Material permissions are up to date.\n";

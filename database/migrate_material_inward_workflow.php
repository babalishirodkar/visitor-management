<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$roleId = $pdo->query("SELECT id FROM roles WHERE role_key = 'stores' LIMIT 1")->fetchColumn();
if ($roleId === false) {
    echo "Stores role not found; no Material inward approval workflow was inserted.\n";
    exit;
}

$pdo->beginTransaction();
try {
    $check = $pdo->prepare("SELECT id FROM approval_workflows WHERE request_type = 'Material inward' AND is_active = 1 LIMIT 1");
    $check->execute();
    if (!$check->fetchColumn()) {
        $insert = $pdo->prepare("INSERT INTO approval_workflows
            (request_type, site_id, category_id, dept_id, purpose_keyword, priority, total_levels, reminder_hours, escalation_hours, is_active)
            VALUES ('Material inward', NULL, NULL, NULL, NULL, 0, 1, NULL, NULL, 1)");
        $insert->execute();
        $workflowId = (int)$pdo->lastInsertId();

        $level = $pdo->prepare("INSERT INTO approval_workflow_levels
            (workflow_id, level_no, approver_type, approver_role_id, approver_user_id)
            VALUES (?, 1, 'role', ?, NULL)");
        $level->execute([$workflowId, (int)$roleId]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

echo "Material inward approval workflow migration is up to date.\n";

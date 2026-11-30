<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$columns = [
    'approvals' => [
        'level_no' => "TINYINT UNSIGNED NOT NULL DEFAULT 1",
        'total_levels' => "TINYINT UNSIGNED NOT NULL DEFAULT 1",
        'workflow_id' => "INT UNSIGNED DEFAULT NULL",
        'assigned_to_user_id' => "INT UNSIGNED DEFAULT NULL",
        'due_at' => "DATETIME DEFAULT NULL",
    ],
    'approval_workflows' => [
        'category_id' => "INT UNSIGNED DEFAULT NULL",
        'dept_id' => "INT UNSIGNED DEFAULT NULL",
        'purpose_keyword' => "VARCHAR(255) DEFAULT NULL",
        'priority' => "INT NOT NULL DEFAULT 0",
        'reminder_hours' => "INT UNSIGNED DEFAULT NULL",
        'escalation_hours' => "INT UNSIGNED DEFAULT NULL",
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

$pdo->exec("ALTER TABLE approvals MODIFY request_type ENUM('Visitor', 'Material inward', 'Material outward', 'Contractor', 'Walk-in') NOT NULL");
$pdo->exec("ALTER TABLE approval_workflows MODIFY request_type ENUM('Visitor', 'Material inward', 'Material outward', 'Contractor', 'Walk-in') NOT NULL");

$pdo->exec("CREATE TABLE IF NOT EXISTS approval_workflow_levels (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id INT UNSIGNED NOT NULL,
    level_no TINYINT UNSIGNED NOT NULL,
    approver_type ENUM('host', 'dept_head', 'role', 'user') NOT NULL,
    approver_role_id INT UNSIGNED DEFAULT NULL,
    approver_user_id INT UNSIGNED DEFAULT NULL,
    UNIQUE KEY uq_workflow_level (workflow_id, level_no),
    CONSTRAINT fk_awl_workflow FOREIGN KEY (workflow_id) REFERENCES approval_workflows(id) ON DELETE CASCADE,
    CONSTRAINT fk_awl_role FOREIGN KEY (approver_role_id) REFERENCES roles(id) ON DELETE SET NULL,
    CONSTRAINT fk_awl_user FOREIGN KEY (approver_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS approval_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    approval_id INT UNSIGNED NOT NULL,
    entity_type VARCHAR(50) NOT NULL,
    entity_id INT UNSIGNED NOT NULL,
    entity_ref VARCHAR(50) NOT NULL,
    level_no TINYINT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED DEFAULT NULL,
    actor_name VARCHAR(100) NOT NULL,
    action VARCHAR(50) NOT NULL,
    comment TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_approval_history_entity (entity_type, entity_id),
    CONSTRAINT fk_ah_approval FOREIGN KEY (approval_id) REFERENCES approvals(id) ON DELETE CASCADE,
    CONSTRAINT fk_ah_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

echo "Approval workflow schema is up to date.\n";

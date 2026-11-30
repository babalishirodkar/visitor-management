<?php
require_once __DIR__ . '/../includes/db.php';
$db = get_db();
$columns = [
    'approvals' => [
        'is_override' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'ratification_due_at' => 'DATETIME DEFAULT NULL',
        'ratified_at' => 'DATETIME DEFAULT NULL',
        'override_reason' => 'TEXT DEFAULT NULL',
    ],
    'audit_logs' => [
        'ratification_due_at' => 'DATETIME DEFAULT NULL',
        'ratified_at' => 'DATETIME DEFAULT NULL',
    ],
];
foreach ($columns as $table => $fields) foreach ($fields as $name => $definition) {
    $check = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $check->execute([$table, $name]);
    if (!(int)$check->fetchColumn()) $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$definition}");
}
$db->exec("CREATE TABLE IF NOT EXISTS approval_delegations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    delegator_id INT UNSIGNED NOT NULL,
    delegate_id INT UNSIGNED NOT NULL,
    valid_from DATE NOT NULL,
    valid_to DATE NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_approval_delegations_active (delegator_id, delegate_id, is_active, valid_from, valid_to),
    CONSTRAINT fk_approval_delegation_owner FOREIGN KEY (delegator_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_approval_delegation_delegate FOREIGN KEY (delegate_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB");
echo "Approval reminders, delegation and ratification schema is ready.\n";

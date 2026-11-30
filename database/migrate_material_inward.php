<?php
require_once __DIR__ . '/../includes/db.php';
$db = get_db();
$columns = [
    'material_items' => [
        'damaged_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'shortage_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'excess_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'rejected_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    ],
    'material_movements' => [
        'received_at' => 'DATETIME DEFAULT NULL',
        'received_by' => 'INT UNSIGNED DEFAULT NULL',
        'recipient_name' => 'VARCHAR(100) DEFAULT NULL',
        'acknowledged_at' => 'DATETIME DEFAULT NULL',
    ],
];
foreach ($columns as $table => $fields) {
    foreach ($fields as $column => $definition) {
        $check = $db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
        $check->execute([$table, $column]);
        if (!(int)$check->fetchColumn()) $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}
$db->exec("ALTER TABLE material_movements MODIFY status ENUM('Pending approval', 'Approved', 'Received', 'Received – shortage', 'Received – damage', 'Released', 'Overdue', 'Closed', 'Cancelled') DEFAULT 'Pending approval'");
echo "Material inward schema is ready.\n";

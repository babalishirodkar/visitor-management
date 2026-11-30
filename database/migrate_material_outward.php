<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$columns = [
    'material_items' => [
        'released_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'returned_quantity' => 'DECIMAL(10,2) NOT NULL DEFAULT 0.00',
    ],
    'material_movements' => [
        'released_at' => 'DATETIME DEFAULT NULL',
        'released_by' => 'INT UNSIGNED DEFAULT NULL',
        'gate_id' => 'INT UNSIGNED DEFAULT NULL',
        'linked_order_ref' => 'VARCHAR(100) DEFAULT NULL',
        'return_owner' => 'VARCHAR(100) DEFAULT NULL',
    ],
];

foreach ($columns as $table => $definitions) {
    foreach ($definitions as $column => $definition) {
        $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $check->execute([$table, $column]);
        if ((int)$check->fetchColumn() === 0) $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

$foreignKeys = [
    ['table' => 'material_movements', 'name' => 'fk_mat_released_by', 'sql' => 'ALTER TABLE material_movements ADD CONSTRAINT fk_mat_released_by FOREIGN KEY (released_by) REFERENCES users(id) ON DELETE SET NULL'],
    ['table' => 'material_movements', 'name' => 'fk_mat_gate', 'sql' => 'ALTER TABLE material_movements ADD CONSTRAINT fk_mat_gate FOREIGN KEY (gate_id) REFERENCES gates(id) ON DELETE SET NULL'],
];
foreach ($foreignKeys as $foreignKey) {
    $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
    $check->execute([$foreignKey['table'], $foreignKey['name']]);
    if ((int)$check->fetchColumn() === 0) $pdo->exec($foreignKey['sql']);
}

$pdo->exec("ALTER TABLE material_movements MODIFY status ENUM('Pending approval', 'Approved', 'Received', 'Received – shortage', 'Received – damage', 'Released', 'Overdue', 'Closed', 'Cancelled') DEFAULT 'Pending approval'");

$pdo->exec("CREATE TABLE IF NOT EXISTS material_documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    movement_id INT UNSIGNED NOT NULL,
    file_url VARCHAR(255) NOT NULL,
    doc_type VARCHAR(50) DEFAULT NULL,
    uploaded_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_material_documents_movement (movement_id),
    CONSTRAINT fk_material_documents_movement FOREIGN KEY (movement_id) REFERENCES material_movements(id) ON DELETE CASCADE,
    CONSTRAINT fk_material_documents_uploader FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS material_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    movement_id INT UNSIGNED NOT NULL,
    action VARCHAR(50) NOT NULL,
    actor_id INT UNSIGNED DEFAULT NULL,
    actor_name VARCHAR(100) NOT NULL,
    quantity_detail TEXT DEFAULT NULL,
    reason TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_material_history_movement (movement_id),
    CONSTRAINT fk_material_history_movement FOREIGN KEY (movement_id) REFERENCES material_movements(id) ON DELETE CASCADE,
    CONSTRAINT fk_material_history_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

echo "Material outward schema is up to date.\n";

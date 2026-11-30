<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->exec("ALTER TABLE material_movements MODIFY status ENUM('Pending approval','Approved','Rejected','Received','Partially received','Received – shortage','Received – damage','Received – excess','Received – rejected','Released','Overdue','Closed','Cancelled') NOT NULL DEFAULT 'Pending approval'");
$pdo->exec("CREATE TABLE IF NOT EXISTS material_receipt_entries (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    movement_id INT UNSIGNED NOT NULL,
    material_item_id INT UNSIGNED NOT NULL,
    receipt_no INT UNSIGNED NOT NULL,
    received_quantity DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    damaged_quantity DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    rejected_quantity DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    item_condition ENUM('New','Good','Needs repair','Scrap') DEFAULT NULL,
    acknowledged_name VARCHAR(100) NOT NULL,
    remarks TEXT DEFAULT NULL,
    received_by INT UNSIGNED DEFAULT NULL,
    received_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_receipt_entries_movement (movement_id),
    KEY idx_receipt_entries_item (material_item_id),
    CONSTRAINT fk_receipt_entries_movement FOREIGN KEY (movement_id) REFERENCES material_movements(id) ON DELETE CASCADE,
    CONSTRAINT fk_receipt_entries_item FOREIGN KEY (material_item_id) REFERENCES material_items(id) ON DELETE CASCADE,
    CONSTRAINT fk_receipt_entries_receiver FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

$pdo->exec("INSERT INTO material_receipt_entries
    (movement_id, material_item_id, receipt_no, received_quantity, damaged_quantity, rejected_quantity, item_condition, acknowledged_name, received_by, received_at)
    SELECT m.id, i.id, 1, i.received_quantity, i.damaged_quantity, i.rejected_quantity, i.item_condition, m.recipient_name, m.received_by, m.received_at
    FROM material_movements m
    JOIN material_items i ON i.movement_id = m.id
    WHERE m.movement_type = 'inward' AND m.received_at IS NOT NULL
      AND NOT EXISTS (SELECT 1 FROM material_receipt_entries re WHERE re.movement_id = m.id)");

$pdo->exec("UPDATE material_movements m
    SET m.status = CASE
        WHEN EXISTS (SELECT 1 FROM material_items i WHERE i.movement_id=m.id AND i.received_quantity < i.quantity) THEN 'Partially received'
        WHEN EXISTS (SELECT 1 FROM material_items i WHERE i.movement_id=m.id AND i.damaged_quantity > 0) THEN 'Received – damage'
        WHEN EXISTS (SELECT 1 FROM material_items i WHERE i.movement_id=m.id AND i.rejected_quantity > 0) THEN 'Received – rejected'
        WHEN EXISTS (SELECT 1 FROM material_items i WHERE i.movement_id=m.id AND i.excess_quantity > 0) THEN 'Received – excess'
        ELSE 'Received'
    END
    WHERE m.movement_type='inward' AND m.received_at IS NOT NULL AND m.status IN ('Received','Received – shortage','Received – damage')");

echo "Material inward receipt tracking is up to date.\n";

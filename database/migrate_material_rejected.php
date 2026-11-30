<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->exec("ALTER TABLE material_movements MODIFY status ENUM('Pending approval','Approved','Rejected','Received','Received – shortage','Received – damage','Released','Overdue','Closed','Cancelled') DEFAULT 'Pending approval'");
$pdo->exec("UPDATE material_movements m
    SET m.status = 'Rejected', m.updated_at = NOW()
    WHERE m.status = 'Pending approval'
      AND EXISTS (SELECT 1 FROM approvals a WHERE a.entity_type = 'material_movements' AND a.entity_id = m.id AND a.status = 'Rejected')");

echo "Rejected material status is up to date.\n";

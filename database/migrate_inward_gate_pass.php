<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND SEQ_IN_INDEX = 1');
$check->execute(['vehicle_logs', 'linked_ref']);
if ((int)$check->fetchColumn() === 0) {
    $pdo->exec('ALTER TABLE vehicle_logs ADD KEY idx_vehicle_logs_linked_ref (linked_ref)');
}

echo "Inward gate pass index is up to date.\n";

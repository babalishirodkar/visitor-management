<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$tableCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$tableCheck->execute(['gate_passes']);
if ((int)$tableCheck->fetchColumn() === 0) throw new RuntimeException('Required gate_passes table does not exist.');
$columnCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
$columnCheck->execute(['gate_passes', 'reissue_of_pass_id']);
if ((int)$columnCheck->fetchColumn() === 0) $pdo->exec('ALTER TABLE gate_passes ADD COLUMN reissue_of_pass_id INT UNSIGNED DEFAULT NULL');

echo "Pass reissue schema is up to date.\n";

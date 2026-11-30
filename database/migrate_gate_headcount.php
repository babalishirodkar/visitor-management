<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$tableCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$tableCheck->execute(['gate_logs']);
if ((int)$tableCheck->fetchColumn() === 0) throw new RuntimeException('Required gate_logs table does not exist.');

$columnCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
foreach (['entered_count' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1', 'exited_count' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0'] as $column => $definition) {
    $columnCheck->execute(['gate_logs', $column]);
    if ((int)$columnCheck->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE gate_logs ADD COLUMN `{$column}` {$definition}");
        if ($column === 'entered_count') $pdo->exec('UPDATE gate_logs SET entered_count = 1');
        if ($column === 'exited_count') $pdo->exec("UPDATE gate_logs SET exited_count = CASE WHEN occupancy_status = 'Exited' THEN 1 ELSE 0 END");
    }
}
echo "Gate headcount schema is up to date.\n";

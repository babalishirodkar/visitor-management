<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$tableCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
$tableCheck->execute(['counters']);
if ((int)$tableCheck->fetchColumn() === 0) {
    $pdo->exec('CREATE TABLE counters (name VARCHAR(50) PRIMARY KEY, value BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
}

$values = [
    'visitor_code' => 0,
    'apt_' . date('y') => 0,
    'wlk_' . date('y') => 0,
    'gp_' . date('y') => 0,
    'in_' . date('y') => 0,
    'out_' . date('y') => 0,
];

foreach ($pdo->query('SELECT visitor_code FROM visitors')->fetchAll(PDO::FETCH_COLUMN) as $code) {
    if (preg_match('/^V-(\d+)$/', (string)$code, $match)) $values['visitor_code'] = max($values['visitor_code'], (int)$match[1]);
}
foreach ($pdo->query('SELECT appointment_ref FROM appointments')->fetchAll(PDO::FETCH_COLUMN) as $ref) {
    if (preg_match('/^(APT|WLK)-(\d{2})-(\d+)$/', (string)$ref, $match)) {
        $name = strtolower($match[1]) . '_' . $match[2];
        $values[$name] = max($values[$name] ?? 0, (int)$match[3]);
    }
}
foreach ($pdo->query('SELECT pass_number FROM gate_passes')->fetchAll(PDO::FETCH_COLUMN) as $number) {
    if (preg_match('/^GP-(\d{2})-(\d+)$/', (string)$number, $match)) {
        $name = 'gp_' . $match[1];
        $values[$name] = max($values[$name] ?? 0, (int)$match[2]);
    }
}
foreach ($pdo->query("SELECT pass_code FROM material_movements WHERE pass_code LIKE 'IN-%' OR pass_code LIKE 'OUT-%'")->fetchAll(PDO::FETCH_COLUMN) as $passCode) {
    if (preg_match('/^(IN|OUT)-(\d{2})-(\d+)$/i', (string)$passCode, $match)) {
        $name = strtolower($match[1]) . '_' . $match[2];
        $values[$name] = max($values[$name] ?? 0, (int)$match[3]);
    }
}

$upsert = $pdo->prepare('INSERT INTO counters (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = GREATEST(value, VALUES(value))');
foreach ($values as $name => $value) $upsert->execute([$name, $value]);

echo "Creation counters are initialized.\n";

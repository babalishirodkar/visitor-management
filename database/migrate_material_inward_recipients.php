<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$columns = [
    'recipient_user_id' => 'INT UNSIGNED DEFAULT NULL',
    'purpose' => 'VARCHAR(100) DEFAULT NULL',
    'party_name' => 'VARCHAR(150) DEFAULT NULL',
    'driver_name' => 'VARCHAR(100) DEFAULT NULL',
];
foreach ($columns as $column => $definition) {
    $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $check->execute(['material_movements', $column]);
    if ((int)$check->fetchColumn() === 0) $pdo->exec("ALTER TABLE material_movements ADD COLUMN `{$column}` {$definition}");
}

$indexCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
$indexCheck->execute(['material_movements', 'idx_material_movements_recipient_user']);
if ((int)$indexCheck->fetchColumn() === 0) $pdo->exec('ALTER TABLE material_movements ADD KEY idx_material_movements_recipient_user (recipient_user_id)');

$foreignKeyCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'FOREIGN KEY\'');
$foreignKeyCheck->execute(['material_movements', 'fk_material_movements_recipient_user']);
if ((int)$foreignKeyCheck->fetchColumn() === 0) $pdo->exec('ALTER TABLE material_movements ADD CONSTRAINT fk_material_movements_recipient_user FOREIGN KEY (recipient_user_id) REFERENCES users(id) ON DELETE SET NULL');

$pdo->exec("UPDATE material_movements SET party_name = COALESCE(party_name,vendor_supplier_name), purpose = COALESCE(purpose,dest_or_source_address) WHERE movement_type = 'inward' AND (party_name IS NULL OR purpose IS NULL)");
$pdo->exec("UPDATE material_movements m SET recipient_user_id = (
    SELECT CASE WHEN COUNT(*) = 1 THEN MAX(u.id) ELSE NULL END
    FROM users u
    WHERE u.is_active = 1 AND LOWER(TRIM(u.name)) = LOWER(TRIM(m.recipient_name))
) WHERE m.movement_type = 'inward' AND m.recipient_user_id IS NULL");

$pdo->exec('CREATE TABLE IF NOT EXISTS counters (name VARCHAR(50) PRIMARY KEY, value BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$counterValues = [];
foreach ($pdo->query("SELECT pass_code FROM material_movements WHERE movement_type='inward'")->fetchAll(PDO::FETCH_COLUMN) as $passCode) {
    if (preg_match('/^IN-(\d{2})-(\d+)$/', (string)$passCode, $match)) {
        $name = 'in_' . $match[1];
        $counterValues[$name] = max($counterValues[$name] ?? 0, (int)$match[2]);
    }
}
$upsert = $pdo->prepare('INSERT INTO counters (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = GREATEST(value, VALUES(value))');
foreach ($counterValues as $name => $value) $upsert->execute([$name, $value]);

echo "Material inward recipient and data fields are up to date.\n";

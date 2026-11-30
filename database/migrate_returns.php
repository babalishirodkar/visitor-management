<?php
require_once __DIR__ . '/../config.php';

$pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->exec("CREATE TABLE IF NOT EXISTS material_return_entries (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    return_id INT UNSIGNED NOT NULL,
    returned_qty DECIMAL(10,2) NOT NULL,
    `condition` VARCHAR(50) NOT NULL,
    remarks TEXT DEFAULT NULL,
    recorded_by INT UNSIGNED DEFAULT NULL,
    recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_return_entries_return (return_id),
    CONSTRAINT fk_return_entries_return FOREIGN KEY (return_id) REFERENCES material_returns(id) ON DELETE CASCADE,
    CONSTRAINT fk_return_entries_recorder FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

$pdo->exec("CREATE TABLE IF NOT EXISTS material_return_extensions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    return_id INT UNSIGNED NOT NULL,
    old_due_date DATE NOT NULL,
    new_due_date DATE NOT NULL,
    reason TEXT NOT NULL,
    extended_by INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_return_extensions_return (return_id),
    CONSTRAINT fk_return_extensions_return FOREIGN KEY (return_id) REFERENCES material_returns(id) ON DELETE CASCADE,
    CONSTRAINT fk_return_extensions_actor FOREIGN KEY (extended_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB");

echo "Material returns schema is up to date.\n";

<?php
/**
 * Vehicle Log Helper
 * 
 * Provides unified entry and exit vehicle tracking across Gate Desk
 * (visitor check-in/out, material gate release, and manual vehicle logging).
 */

if (!defined('CONFIG_LOADED')) {
    require_once __DIR__ . '/../config.php';
}

/**
 * Ensure database schema has parking_areas, vehicle_logs columns and role permissions (idempotent).
 */
function vehicle_log_ensure_schema(PDO $db): void
{
    static $schemaEnsured = false;
    if ($schemaEnsured) return;

    try {
        // 1. vehicles: permit_valid_until
        $colValidUntil = $db->query("SHOW COLUMNS FROM `vehicles` LIKE 'permit_valid_until'")->fetch();
        if (!$colValidUntil) {
            $db->exec("ALTER TABLE `vehicles` ADD COLUMN `permit_valid_until` DATE NULL AFTER `permit_status`");
        }

        // 2. parking_areas table
        $db->exec("CREATE TABLE IF NOT EXISTS `parking_areas` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `site_id` INT UNSIGNED NOT NULL,
            `area_name` VARCHAR(100) NOT NULL,
            `area_type` ENUM('Visitor','Contractor / Worker','Staff','Other') NOT NULL DEFAULT 'Visitor',
            `capacity` INT NOT NULL DEFAULT 20,
            `is_active` TINYINT DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_site_area` (`site_id`, `area_name`),
            CONSTRAINT `fk_pa_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB");

        // Backfill Visitor P-1 for sites with no parking areas
        $sites = $db->query("SELECT id FROM sites WHERE is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
        $insPa = $db->prepare("INSERT INTO `parking_areas` (site_id, area_name, area_type, capacity, is_active) VALUES (?, 'Visitor P-1', 'Visitor', 20, 1) ON DUPLICATE KEY UPDATE id=id");
        foreach ($sites as $sId) {
            $chk = $db->prepare("SELECT COUNT(*) FROM `parking_areas` WHERE site_id = ?");
            $chk->execute([(int)$sId]);
            if ((int)$chk->fetchColumn() === 0) {
                $insPa->execute([(int)$sId]);
            }
        }

        // 3. vehicle_logs columns: pass_id, purpose, parking_bay, observation, parking_area_id
        try {
            $colPass = $db->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'pass_id'")->fetch();
            if (!$colPass) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `pass_id` INT UNSIGNED NULL");
            }
            $idx = $db->query("SHOW INDEX FROM `vehicle_logs` WHERE Key_name = 'idx_vlog_pass_id'")->fetch();
            if (!$idx) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD INDEX `idx_vlog_pass_id` (`pass_id`)");
            }
        } catch (Throwable $e) {
            error_log("vehicle_log_ensure_schema pass_id: " . $e->getMessage());
        }

        try {
            $colPurp = $db->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'purpose'")->fetch();
            if (!$colPurp) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `purpose` VARCHAR(100) NULL");
            }
        } catch (Throwable $e) {
            error_log("vehicle_log_ensure_schema purpose: " . $e->getMessage());
        }

        try {
            $colBay = $db->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'parking_bay'")->fetch();
            if (!$colBay) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `parking_bay` VARCHAR(50) NULL");
            }
        } catch (Throwable $e) {
            error_log("vehicle_log_ensure_schema parking_bay: " . $e->getMessage());
        }

        try {
            $colObs = $db->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'observation'")->fetch();
            if (!$colObs) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `observation` TEXT NULL");
            }
        } catch (Throwable $e) {
            error_log("vehicle_log_ensure_schema observation: " . $e->getMessage());
        }

        try {
            $colPa = $db->query("SHOW COLUMNS FROM `vehicle_logs` LIKE 'parking_area_id'")->fetch();
            if (!$colPa) {
                $db->exec("ALTER TABLE `vehicle_logs` ADD COLUMN `parking_area_id` INT UNSIGNED NULL");
            }
            try {
                $db->exec("ALTER TABLE `vehicle_logs` ADD CONSTRAINT `fk_vlog_pa` FOREIGN KEY (`parking_area_id`) REFERENCES `parking_areas` (`id`) ON DELETE SET NULL");
            } catch (Throwable $e) {}
        } catch (Throwable $e) {
            error_log("vehicle_log_ensure_schema parking_area_id: " . $e->getMessage());
        }

        // 4. appointments: vehicle_number, vehicle_type
        $colAptVeh = $db->query("SHOW COLUMNS FROM `appointments` LIKE 'vehicle_number'")->fetch();
        if (!$colAptVeh) {
            $db->exec("ALTER TABLE `appointments` ADD COLUMN `vehicle_number` VARCHAR(30) DEFAULT NULL AFTER `accompanying_count`");
        }
        $colAptType = $db->query("SHOW COLUMNS FROM `appointments` LIKE 'vehicle_type'")->fetch();
        if (!$colAptType) {
            $db->exec("ALTER TABLE `appointments` ADD COLUMN `vehicle_type` VARCHAR(50) DEFAULT NULL AFTER `vehicle_number`");
        }

        // 5. role_permissions for vehicles
        $rolesMap = $db->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
        $specs = [
            'super_admin' => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
            'org_admin'   => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>1],
            'security'    => ['V'=>1, 'C'=>1, 'E'=>1, 'X'=>0],
            'auditor'     => ['V'=>1, 'C'=>0, 'E'=>0, 'X'=>1],
        ];
        $stmtPerm = $db->prepare("INSERT INTO role_permissions 
            (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
            VALUES (?, 'vehicles', ?, ?, ?, 0, 0, ?)
            ON DUPLICATE KEY UPDATE 
            can_view = VALUES(can_view), can_create = VALUES(can_create), can_edit = VALUES(can_edit), can_export = VALUES(can_export)");
        foreach ($specs as $rKey => $p) {
            if (!isset($rolesMap[$rKey])) continue;
            $stmtPerm->execute([(int)$rolesMap[$rKey], $p['V'], $p['C'], $p['E'], $p['X']]);
        }

    } catch (Throwable $e) {
        error_log("vehicle_log_ensure_schema error: " . $e->getMessage());
    }

    $schemaEnsured = true;
}

/**
 * Normalise vehicle registration number: uppercase and collapsed single spaces.
 */
function vehicle_log_normalize_number(?string $num): string
{
    if ($num === null) return '';
    $clean = preg_replace('/\s+/', ' ', trim($num));
    return strtoupper($clean);
}

/**
 * Map input vehicle type string to the valid vehicles ENUM:
 * 'Truck', 'Truck (LCV)', 'Tempo', 'Car', 'Two-wheeler', 'Other'
 */
function vehicle_log_normalize_type(?string $type): string
{
    if ($type === null) return 'Other';
    $t = strtolower(trim($type));
    if ($t === '') return 'Other';

    $map = [
        'car'          => 'Car',
        'two-wheeler'  => 'Two-wheeler',
        'two wheeler'  => 'Two-wheeler',
        'twowheeler'   => 'Two-wheeler',
        'bike'         => 'Two-wheeler',
        'motorcycle'   => 'Two-wheeler',
        'scooter'      => 'Two-wheeler',
        'truck'        => 'Truck',
        'truck (lcv)'  => 'Truck (LCV)',
        'truck(lcv)'   => 'Truck (LCV)',
        'lcv'          => 'Truck (LCV)',
        'tempo'        => 'Tempo',
        'other'        => 'Other'
    ];

    if (isset($map[$t])) {
        return $map[$t];
    }

    $validEnums = ['Truck', 'Truck (LCV)', 'Tempo', 'Car', 'Two-wheeler', 'Other'];
    foreach ($validEnums as $v) {
        if (strcasecmp($t, $v) === 0) return $v;
    }

    return 'Other';
}

/**
 * Get active parking areas with capacity, used count, and free space for a given site.
 * 
 * @param PDO $db
 * @param int $siteId
 * @return array
 */
function parking_availability(PDO $db, int $siteId): array
{
    try {
        vehicle_log_ensure_schema($db);
        $stmt = $db->prepare("SELECT 
                pa.id,
                pa.site_id,
                pa.area_name,
                pa.area_type,
                pa.capacity,
                pa.is_active,
                (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS used
            FROM parking_areas pa
            WHERE pa.site_id = ? AND pa.is_active = 1
            ORDER BY pa.area_name ASC");
        $stmt->execute([$siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $r) {
            $cap = max(0, (int)$r['capacity']);
            $used = max(0, (int)$r['used']);
            $free = max(0, $cap - $used);
            $result[] = [
                'id'        => (int)$r['id'],
                'site_id'   => (int)$r['site_id'],
                'area_name' => $r['area_name'],
                'area_type' => $r['area_type'],
                'capacity'  => $cap,
                'used'      => $used,
                'free'      => $free,
                'is_full'   => $used >= $cap && $cap > 0,
                'label'     => "{$r['area_name']} ({$used} / {$cap})"
            ];
        }
        return $result;
    } catch (Throwable $e) {
        error_log("parking_availability error: " . $e->getMessage());
        return [];
    }
}

/**
 * Record vehicle entry at the gate.
 * 
 * @param PDO $db
 * @param array $params [
 *   'site_id'                  => int,
 *   'gate_id'                  => int,
 *   'guard_user_id'            => int|null,
 *   'pass_id'                  => int|null,
 *   'pass_number'              => string,
 *   'vehicle_number'           => string|null,
 *   'vehicle_type'             => string|null,
 *   'driver_name'              => string|null,
 *   'driver_phone'             => string|null,
 *   'parking_area_id'          => int|null,
 *   'parking_bay'              => string|null,
 *   'purpose'                  => string|null,
 *   'observation'              => string|null,
 *   'parking_override_reason'  => string|null,
 *   'no_vehicle'               => bool
 * ]
 * @return array
 */
function vehicle_log_enter(PDO $db, array $params): array
{
    vehicle_log_ensure_schema($db);

    $noVehicle = !empty($params['no_vehicle']);
    $vehNum = vehicle_log_normalize_number($params['vehicle_number'] ?? null);

    if ($noVehicle || $vehNum === '') {
        return [
            'logged'         => false,
            'blocked'        => false,
            'vehicle_id'     => null,
            'vehicle_number' => null,
            'vehicle_type'   => null,
            'warning'        => null,
            'message'        => 'No vehicle present.'
        ];
    }

    $siteId = (int)($params['site_id'] ?? 0);
    $gateId = (int)($params['gate_id'] ?? 0);
    $guardId = !empty($params['guard_user_id']) ? (int)$params['guard_user_id'] : null;
    $passId = !empty($params['pass_id']) ? (int)$params['pass_id'] : null;
    $passNumber = trim((string)($params['pass_number'] ?? ''));
    $vehType = vehicle_log_normalize_type($params['vehicle_type'] ?? null);
    $driverName = trim((string)($params['driver_name'] ?? ''));
    $driverPhone = trim((string)($params['driver_phone'] ?? ''));
    $parkingAreaId = !empty($params['parking_area_id']) ? (int)$params['parking_area_id'] : null;
    $parkingBay = trim((string)($params['parking_bay'] ?? ''));
    $purpose = trim((string)($params['purpose'] ?? ''));
    $observation = trim((string)($params['observation'] ?? ''));
    $parkingOverride = trim((string)($params['parking_override_reason'] ?? ''));

    // 1. Upsert vehicle in vehicles table
    $vStmt = $db->prepare('SELECT id, vehicle_type, permit_status FROM vehicles WHERE registration_number = ? FOR UPDATE');
    $vStmt->execute([$vehNum]);
    $existing = $vStmt->fetch(PDO::FETCH_ASSOC);

    if (!$existing) {
        $ins = $db->prepare('INSERT INTO vehicles (registration_number, vehicle_type, driver_name, driver_phone, permit_status) VALUES (?, ?, ?, ?, "Valid")');
        $ins->execute([$vehNum, $vehType, $driverName ?: null, $driverPhone ?: null]);
        $vehicleId = (int)$db->lastInsertId();
        $permitStatus = 'Valid';
    } else {
        $vehicleId = (int)$existing['id'];
        $permitStatus = (string)($existing['permit_status'] ?? 'Valid');
        $up = $db->prepare('UPDATE vehicles SET 
            driver_name = COALESCE(NULLIF(?, ""), driver_name),
            driver_phone = COALESCE(NULLIF(?, ""), driver_phone),
            vehicle_type = CASE WHEN ? != "Other" THEN ? ELSE vehicle_type END
            WHERE id = ?');
        $up->execute([$driverName, $driverPhone, $vehType, $vehType, $vehicleId]);
    }

    // 2. Permit check
    $blockConfig = defined('BLOCK_BLOCKED_VEHICLES') && BLOCK_BLOCKED_VEHICLES;
    if ($permitStatus === 'Blocked' && $blockConfig) {
        return [
            'logged'         => false,
            'blocked'        => true,
            'vehicle_id'     => $vehicleId,
            'vehicle_number' => $vehNum,
            'vehicle_type'   => $vehType,
            'permit_status'  => $permitStatus,
            'warning'        => "Vehicle {$vehNum} permit is Blocked.",
            'message'        => "Vehicle {$vehNum} is Blocked from entering the facility."
        ];
    }

    $warning = null;
    if (in_array($permitStatus, ['Expired', 'Blocked'], true)) {
        $warning = "Vehicle permit {$permitStatus}.";
    }

    // 3. Parking area capacity check
    if ($parkingAreaId) {
        $paStmt = $db->prepare("SELECT pa.id, pa.area_name, pa.capacity,
                (SELECT COUNT(*) FROM vehicle_logs WHERE parking_area_id = pa.id AND exit_time IS NULL) AS used
            FROM parking_areas pa WHERE pa.id = ? AND pa.site_id = ? AND pa.is_active = 1");
        $paStmt->execute([$parkingAreaId, $siteId]);
        $paRow = $paStmt->fetch(PDO::FETCH_ASSOC);
        if ($paRow) {
            $cap = (int)$paRow['capacity'];
            $used = (int)$paRow['used'];
            if ($cap > 0 && $used >= $cap) {
                if ($parkingOverride !== '') {
                    $warnOverride = "Parking area '{$paRow['area_name']}' full ({$used}/{$cap}); overridden: {$parkingOverride}";
                    $warning = $warning ? ($warning . ' ' . $warnOverride) : $warnOverride;
                } else {
                    return [
                        'logged'         => false,
                        'blocked'        => true,
                        'vehicle_id'     => $vehicleId,
                        'vehicle_number' => $vehNum,
                        'vehicle_type'   => $vehType,
                        'permit_status'  => $permitStatus,
                        'warning'        => "Parking area '{$paRow['area_name']}' is full.",
                        'message'        => 'Parking area is full.'
                    ];
                }
            }
        } else {
            $parkingAreaId = null;
        }
    }

    // 4. Duplicate check: open vehicle_logs row at the same site
    $openStmt = $db->prepare('SELECT id, pass_id, linked_ref FROM vehicle_logs WHERE vehicle_id = ? AND site_id = ? AND exit_time IS NULL ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $openStmt->execute([$vehicleId, $siteId]);
    $openLog = $openStmt->fetch(PDO::FETCH_ASSOC);

    $logId = null;
    $reused = false;

    if ($openLog) {
        $samePass = false;
        if ($passId && (int)($openLog['pass_id'] ?? 0) === $passId) {
            $samePass = true;
        } elseif ($passNumber !== '' && (string)($openLog['linked_ref'] ?? '') === $passNumber) {
            $samePass = true;
        }

        if ($samePass) {
            // Reuse open vehicle log for the same pass
            $logId = (int)$openLog['id'];
            $reused = true;
            $db->prepare("UPDATE vehicle_logs SET 
                parking_area_id = COALESCE(?, parking_area_id),
                parking_bay = COALESCE(NULLIF(?, ''), parking_bay),
                purpose = COALESCE(NULLIF(?, ''), purpose),
                observation = COALESCE(NULLIF(?, ''), observation)
                WHERE id = ?")->execute([$parkingAreaId, $parkingBay, $purpose, $observation, $logId]);
        } else {
            // Warn if vehicle already inside for a different pass
            $insideRef = $openLog['linked_ref'] ? "pass {$openLog['linked_ref']}" : "another pass";
            $insideMsg = "Vehicle {$vehNum} already inside (linked to {$insideRef}).";
            $warning = $warning ? ($warning . ' ' . $insideMsg) : $insideMsg;

            // Insert new log row for this pass
            $insLog = $db->prepare('INSERT INTO vehicle_logs (vehicle_id, site_id, gate_id, pass_id, linked_ref, purpose, parking_area_id, parking_bay, observation, entry_time, guard_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)');
            $insLog->execute([$vehicleId, $siteId, $gateId, $passId, $passNumber ?: null, $purpose ?: null, $parkingAreaId ?: null, $parkingBay ?: null, $observation ?: null, $guardId]);
            $logId = (int)$db->lastInsertId();
        }
    } else {
        // Insert new open vehicle log
        $insLog = $db->prepare('INSERT INTO vehicle_logs (vehicle_id, site_id, gate_id, pass_id, linked_ref, purpose, parking_area_id, parking_bay, observation, entry_time, guard_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)');
        $insLog->execute([$vehicleId, $siteId, $gateId, $passId, $passNumber ?: null, $purpose ?: null, $parkingAreaId ?: null, $parkingBay ?: null, $observation ?: null, $guardId]);
        $logId = (int)$db->lastInsertId();
    }

    return [
        'logged'          => true,
        'blocked'         => false,
        'log_id'          => $logId,
        'reused'          => $reused,
        'vehicle_id'      => $vehicleId,
        'vehicle_number'  => $vehNum,
        'vehicle_type'    => $vehType,
        'driver_name'     => $driverName,
        'parking_area_id' => $parkingAreaId,
        'parking_bay'     => $parkingBay ?: null,
        'permit_status'   => $permitStatus,
        'warning'         => $warning,
        'message'         => 'Vehicle entry logged.'
    ];
}

/**
 * Record vehicle exit at the gate.
 * Closes the open vehicle_logs row linked to the pass or vehicle.
 * If the log is already closed or missing, does nothing and does not fail.
 * 
 * @param PDO $db
 * @param array $params [
 *   'pass_id'            => int|null,
 *   'pass_number'        => string|null,
 *   'vehicle_id'         => int|null,
 *   'vehicle_number'     => string|null,
 *   'site_id'            => int|null,
 *   'gate_id'            => int|null,
 *   'guard_user_id'      => int|null
 * ]
 * @return array ['vehicle_closed' => bool, 'vehicle_number' => ?string, 'log_id' => ?int]
 */
function vehicle_log_exit(PDO $db, array $params): array
{
    vehicle_log_ensure_schema($db);

    $passId = !empty($params['pass_id']) ? (int)$params['pass_id'] : null;
    $passNumber = trim((string)($params['pass_number'] ?? ''));
    $vehicleId = !empty($params['vehicle_id']) ? (int)$params['vehicle_id'] : null;
    $vehicleNumber = vehicle_log_normalize_number($params['vehicle_number'] ?? null);
    $siteId = !empty($params['site_id']) ? (int)$params['site_id'] : null;
    $gateId = !empty($params['gate_id']) ? (int)$params['gate_id'] : null;
    $guardId = !empty($params['guard_user_id']) ? (int)$params['guard_user_id'] : null;

    if (!$passId && $passNumber === '' && !$vehicleId && $vehicleNumber === '') {
        return [
            'vehicle_closed' => false,
            'vehicle_number' => null,
            'log_id'         => null
        ];
    }

    // Resolve vehicle_id if registration given
    if (!$vehicleId && $vehicleNumber !== '') {
        $vStmt = $db->prepare("SELECT id FROM vehicles WHERE registration_number = ? LIMIT 1");
        $vStmt->execute([$vehicleNumber]);
        $vehicleId = (int)$vStmt->fetchColumn() ?: null;
    }

    // Locate open log matching pass_id, linked_ref, or vehicle_id
    $where = ["vl.exit_time IS NULL"];
    $pVals = [];

    $subOr = [];
    if ($passId) {
        $subOr[] = "vl.pass_id = ?";
        $pVals[] = $passId;
    }
    if ($passNumber !== '') {
        $subOr[] = "vl.linked_ref = ?";
        $pVals[] = $passNumber;
    }
    if ($vehicleId) {
        $subOr[] = "vl.vehicle_id = ?";
        $pVals[] = $vehicleId;
    }
    if (!$subOr) {
        return ['vehicle_closed' => false, 'vehicle_number' => null, 'log_id' => null];
    }
    $where[] = '(' . implode(' OR ', $subOr) . ')';

    if ($siteId) {
        $where[] = "vl.site_id = ?";
        $pVals[] = $siteId;
    }

    $sql = "SELECT vl.id, vl.vehicle_id, v.registration_number 
        FROM vehicle_logs vl
        JOIN vehicles v ON vl.vehicle_id = v.id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY vl.id DESC LIMIT 1 FOR UPDATE";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($pVals);
    $openLog = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$openLog) {
        return [
            'vehicle_closed' => false,
            'vehicle_number' => null,
            'log_id'         => null
        ];
    }

    $logId = (int)$openLog['id'];
    $closeStmt = $db->prepare('UPDATE vehicle_logs SET 
        exit_time = NOW(),
        exit_gate_id = ?,
        exit_guard_user_id = ?
        WHERE id = ?');
    $closeStmt->execute([$gateId, $guardId, $logId]);

    return [
        'vehicle_closed' => true,
        'vehicle_number' => $openLog['registration_number'],
        'log_id'         => $logId
    ];
}

<?php
/**
 * Vehicles & Parking API Handler
 * 
 * Actions:
 *   - history: Get movement history for a vehicle
 *   - update_vehicle: Edit vehicle driver, type, permit status, permit valid-until
 *   - log_movement: Manual log entry/exit for a vehicle
 *   - parking_areas: Get parking availability for the site
 */

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/vehicle_log.php';

class VehiclesApi
{
    private PDO $db;
    private int $siteId;
    private string $siteName;
    private array $currentUser;
    private array $actor;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        vehicle_log_ensure_schema($this->db);
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);

        global $SITES;
        $this->siteName = $_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant');

        $stmt = $this->db->prepare("SELECT id FROM sites WHERE site_name = ? LIMIT 1");
        $stmt->execute([$this->siteName]);
        $this->siteId = (int)($stmt->fetchColumn() ?: 1);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();

        $action = trim(strtolower($action));

        $perm = match ($action) {
            'history', 'get_history', 'parking_areas', 'get_parking_areas', 'get_vehicle' => 'view',
            'edit_vehicle', 'update_vehicle' => 'edit',
            'log_movement', 'manual_log', 'create_log' => 'create',
            default => null,
        };

        if ($perm !== null && !can('vehicles', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'history', 'get_history'                      => $this->getHistory($data),
                'get_vehicle'                                 => $this->getVehicle($data),
                'edit_vehicle', 'update_vehicle'              => $this->updateVehicle($data),
                'log_movement', 'manual_log', 'create_log'    => $this->logMovement($data),
                'parking_areas', 'get_parking_areas'          => $this->getParkingAreas($data),
                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Throwable $e) {
            error_log("VehiclesApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred: ' . $e->getMessage()];
        }
    }

    /**
     * Get details of a single vehicle
     */
    public function getVehicle(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reg = vehicle_log_normalize_number($data['registration_number'] ?? ($data['reg'] ?? ''));

        if ($id > 0) {
            $stmt = $this->db->prepare("SELECT * FROM vehicles WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
        } elseif ($reg !== '') {
            $stmt = $this->db->prepare("SELECT * FROM vehicles WHERE registration_number = ? LIMIT 1");
            $stmt->execute([$reg]);
        } else {
            return ['success' => false, 'message' => 'Vehicle ID or registration number is required'];
        }

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['success' => false, 'message' => 'Vehicle not found'];
        }

        return ['success' => true, 'data' => $row];
    }

    /**
     * Get movement history for a vehicle
     */
    public function getHistory(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reg = vehicle_log_normalize_number($data['registration_number'] ?? ($data['reg'] ?? ''));

        if ($id <= 0 && $reg === '') {
            return ['success' => false, 'message' => 'Vehicle ID or registration number is required'];
        }

        $sql = "SELECT 
                    l.id AS log_id,
                    l.entry_time,
                    l.exit_time,
                    l.linked_ref,
                    l.purpose,
                    l.parking_bay,
                    l.observation,
                    g_in.gate_name AS in_gate_name,
                    g_out.gate_name AS out_gate_name,
                    pa.area_name AS parking_area_name,
                    v.registration_number,
                    v.driver_name,
                    v.driver_phone,
                    v.vehicle_type,
                    v.permit_status,
                    u_in.name AS in_guard_name,
                    u_out.name AS out_guard_name,
                    s.site_name
                FROM vehicle_logs l
                JOIN vehicles v ON l.vehicle_id = v.id
                LEFT JOIN gates g_in ON l.gate_id = g_in.id
                LEFT JOIN gates g_out ON l.exit_gate_id = g_out.id
                LEFT JOIN parking_areas pa ON l.parking_area_id = pa.id
                LEFT JOIN users u_in ON l.guard_user_id = u_in.id
                LEFT JOIN users u_out ON l.exit_guard_user_id = u_out.id
                LEFT JOIN sites s ON l.site_id = s.id
                WHERE (l.vehicle_id = ? OR (? != '' AND v.registration_number = ?))
                ORDER BY l.entry_time DESC, l.id DESC
                LIMIT 50";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id, $reg, $reg]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $list = [];
        foreach ($rows as $r) {
            $inTs = !empty($r['entry_time']) ? strtotime($r['entry_time']) : null;
            $outTs = !empty($r['exit_time']) ? strtotime($r['exit_time']) : null;
            $isInside = empty($outTs);

            // Resolve purpose
            $linkedRef = trim((string)($r['linked_ref'] ?? ''));
            $purpose = $r['purpose'] ?: '';
            if ($purpose === '') {
                if (str_starts_with($linkedRef, 'GP-')) {
                    $purpose = 'Visitor pass (' . $linkedRef . ')';
                } elseif (str_starts_with($linkedRef, 'IN-')) {
                    $purpose = 'Material inward (' . $linkedRef . ')';
                } elseif (str_starts_with($linkedRef, 'OUT-')) {
                    $purpose = 'Material outward (' . $linkedRef . ')';
                } elseif ($linkedRef !== '') {
                    $purpose = $linkedRef;
                } else {
                    $purpose = 'General movement';
                }
            }

            // Gate display
            $inGate = $r['in_gate_name'] ?: 'Gate 1';
            $outGate = $r['out_gate_name'] ?: ($isInside ? '' : $inGate);
            $gateDisplay = $inGate;
            if (!$isInside && $outGate && $outGate !== $inGate) {
                $gateDisplay .= ' / ' . $outGate;
            }

            // Parking display
            $parking = '—';
            if (!empty($r['parking_area_name'])) {
                $parking = $r['parking_area_name'];
                if (!empty($r['parking_bay'])) {
                    $parking .= ' · ' . $r['parking_bay'];
                }
            } elseif (!empty($r['parking_bay'])) {
                $parking = $r['parking_bay'];
            }

            $list[] = [
                'log_id'         => (int)$r['log_id'],
                'date'           => $inTs ? date('d M Y', $inTs) : '—',
                'gate'           => $gateDisplay,
                'in'             => $inTs ? format_time($inTs) : '—',
                'out'            => $outTs ? format_time($outTs) : 'Inside',
                'is_inside'      => $isInside,
                'purpose'        => $purpose,
                'parking'        => $parking,
                'observation'    => $r['observation'] ?: '—',
                'guard'          => $r['in_guard_name'] ?: 'Security Officer',
                'site'           => $r['site_name'] ?? $this->siteName
            ];
        }

        return [
            'success' => true,
            'data'    => [
                'registration' => $reg ?: ($rows[0]['registration_number'] ?? ''),
                'history'      => $list
            ]
        ];
    }

    /**
     * Update vehicle details (driver, type, permit status, permit valid-until)
     */
    public function updateVehicle(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reg = vehicle_log_normalize_number($data['registration_number'] ?? ($data['reg'] ?? ''));

        if ($id <= 0 && $reg === '') {
            return ['success' => false, 'message' => 'Vehicle ID or registration number is required'];
        }

        if ($id > 0) {
            $stmt = $this->db->prepare("SELECT * FROM vehicles WHERE id = ? LIMIT 1 FOR UPDATE");
            $stmt->execute([$id]);
        } else {
            $stmt = $this->db->prepare("SELECT * FROM vehicles WHERE registration_number = ? LIMIT 1 FOR UPDATE");
            $stmt->execute([$reg]);
        }

        $vehicle = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$vehicle) {
            return ['success' => false, 'message' => 'Vehicle not found'];
        }

        $vehicleId = (int)$vehicle['id'];
        $regNum = $vehicle['registration_number'];

        $driverName = array_key_exists('driver_name', $data) ? trim((string)$data['driver_name']) : $vehicle['driver_name'];
        $driverPhone = array_key_exists('driver_phone', $data) ? trim((string)$data['driver_phone']) : $vehicle['driver_phone'];
        $vehicleType = array_key_exists('vehicle_type', $data) ? vehicle_log_normalize_type($data['vehicle_type']) : $vehicle['vehicle_type'];
        
        $permitStatus = $vehicle['permit_status'];
        if (!empty($data['permit_status'])) {
            $ps = ucfirst(strtolower(trim((string)$data['permit_status'])));
            if (in_array($ps, ['Valid', 'Expired', 'Blocked'], true)) {
                $permitStatus = $ps;
            }
        }

        $permitValidUntil = $vehicle['permit_valid_until'];
        if (array_key_exists('permit_valid_until', $data)) {
            $pvu = trim((string)$data['permit_valid_until']);
            $permitValidUntil = $pvu !== '' ? $pvu : null;
        }

        $up = $this->db->prepare("UPDATE vehicles SET 
            driver_name = ?, 
            driver_phone = ?, 
            vehicle_type = ?, 
            permit_status = ?, 
            permit_valid_until = ?, 
            updated_at = NOW() 
            WHERE id = ?");
        $up->execute([$driverName ?: null, $driverPhone ?: null, $vehicleType, $permitStatus, $permitValidUntil, $vehicleId]);

        $auditReason = "Updated details: Type: {$vehicleType}, Driver: " . ($driverName ?: '—') . ", Permit: {$permitStatus}" . ($permitValidUntil ? " (valid until {$permitValidUntil})" : "");
        $this->logAudit('Vehicle Updated', $regNum, $auditReason);

        return [
            'success' => true,
            'message' => "Vehicle {$regNum} details updated successfully.",
            'data'    => [
                'id'                 => $vehicleId,
                'registration'       => $regNum,
                'vehicle_type'       => $vehicleType,
                'driver_name'        => $driverName,
                'driver_phone'       => $driverPhone,
                'permit_status'      => $permitStatus,
                'permit_valid_until' => $permitValidUntil
            ]
        ];
    }

    /**
     * Manual log vehicle movement (entry or exit)
     */
    public function logMovement(array $data): array
    {
        $reg = vehicle_log_normalize_number($data['registration_number'] ?? ($data['reg'] ?? ''));
        $movement = ucfirst(strtolower(trim((string)($data['movement'] ?? 'Entry'))));
        $gateId = (int)($data['gate_id'] ?? 0);
        $linkedRef = trim((string)($data['linked_pass'] ?? ($data['linked_ref'] ?? '')));
        $driverName = trim((string)($data['driver_name'] ?? ($data['driver'] ?? '')));
        $driverPhone = trim((string)($data['driver_phone'] ?? ''));
        $vehicleType = vehicle_log_normalize_type($data['vehicle_type'] ?? ($data['type'] ?? ''));
        $parkingAreaId = !empty($data['parking_area_id']) ? (int)$data['parking_area_id'] : null;
        $parkingBay = trim((string)($data['parking_bay'] ?? ''));
        $observation = trim((string)($data['observation'] ?? ($data['security_observation'] ?? '')));
        $parkingOverride = trim((string)($data['parking_override_reason'] ?? ''));

        if ($reg === '') {
            return ['success' => false, 'message' => 'Vehicle registration number is required.'];
        }
        if (!in_array($movement, ['Entry', 'Exit'], true)) {
            return ['success' => false, 'message' => 'Movement must be Entry or Exit.'];
        }
        if ($gateId <= 0) {
            // Resolve first active gate for this site
            $stmtG = $this->db->prepare("SELECT id FROM gates WHERE site_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1");
            $stmtG->execute([$this->siteId]);
            $gateId = (int)($stmtG->fetchColumn() ?: 1);
        }

        // Validate linked pass if provided
        $passId = null;
        if ($linkedRef !== '') {
            if (str_starts_with($linkedRef, 'GP-')) {
                $pStmt = $this->db->prepare("SELECT id FROM gate_passes WHERE (pass_number = ? OR qr_payload = ?) AND site_id = ? LIMIT 1");
                $pStmt->execute([$linkedRef, $linkedRef, $this->siteId]);
                $passId = $pStmt->fetchColumn() ?: null;
                if (!$passId) {
                    return ['success' => false, 'message' => "Visitor gate pass '{$linkedRef}' not found for {$this->siteName}."];
                }
            } elseif (str_starts_with($linkedRef, 'IN-') || str_starts_with($linkedRef, 'OUT-')) {
                $mStmt = $this->db->prepare("SELECT id FROM material_movements WHERE pass_code = ? AND site_id = ? LIMIT 1");
                $mStmt->execute([$linkedRef, $this->siteId]);
                $movId = $mStmt->fetchColumn() ?: null;
                if (!$movId) {
                    return ['success' => false, 'message' => "Material pass '{$linkedRef}' not found for {$this->siteName}."];
                }
            }
        }

        $guardId = (int)($this->actor['id'] ?? 1);

        if ($movement === 'Entry') {
            // Prevent duplicate open entry
            $vStmt = $this->db->prepare("SELECT id FROM vehicles WHERE registration_number = ? LIMIT 1");
            $vStmt->execute([$reg]);
            $vehId = (int)($vStmt->fetchColumn() ?: 0);

            if ($vehId > 0) {
                $chkOpen = $this->db->prepare("SELECT id FROM vehicle_logs WHERE vehicle_id = ? AND site_id = ? AND exit_time IS NULL LIMIT 1");
                $chkOpen->execute([$vehId, $this->siteId]);
                if ($chkOpen->fetch()) {
                    return ['success' => false, 'message' => "Vehicle {$reg} is already inside the facility. Duplicate entry is blocked."];
                }
            }

            // Execute entry helper
            $res = vehicle_log_enter($this->db, [
                'site_id'                 => $this->siteId,
                'gate_id'                 => $gateId,
                'guard_user_id'           => $guardId,
                'pass_id'                 => $passId,
                'pass_number'             => $linkedRef,
                'vehicle_number'          => $reg,
                'vehicle_type'            => $vehicleType,
                'driver_name'             => $driverName,
                'driver_phone'            => $driverPhone,
                'parking_area_id'         => $parkingAreaId,
                'parking_bay'             => $parkingBay,
                'purpose'                 => $linkedRef ?: 'Manual vehicle log',
                'observation'             => $observation,
                'parking_override_reason' => $parkingOverride,
                'no_vehicle'              => false
            ]);

            if (!empty($res['blocked'])) {
                return ['success' => false, 'message' => $res['message']];
            }

            $auditMsg = "Manual entry at Gate {$gateId}" . ($linkedRef ? " (linked to {$linkedRef})" : '') . ($parkingBay ? " (Bay {$parkingBay})" : '');
            $this->logAudit('Manual Vehicle Entry', $reg, $auditMsg);

            $msg = "Vehicle {$reg} entry logged successfully.";
            if (!empty($res['warning'])) {
                $msg .= " Notice: " . $res['warning'];
            }

            return ['success' => true, 'message' => $msg, 'data' => $res];

        } else {
            // Movement === 'Exit'
            $vStmt = $this->db->prepare("SELECT id FROM vehicles WHERE registration_number = ? LIMIT 1");
            $vStmt->execute([$reg]);
            $vehId = (int)($vStmt->fetchColumn() ?: 0);

            if ($vehId <= 0) {
                return ['success' => false, 'message' => "No open entry record found for vehicle {$reg}. It is not marked inside."];
            }

            $chkOpen = $this->db->prepare("SELECT id FROM vehicle_logs WHERE vehicle_id = ? AND site_id = ? AND exit_time IS NULL LIMIT 1");
            $chkOpen->execute([$vehId, $this->siteId]);
            $openLog = $chkOpen->fetch(PDO::FETCH_ASSOC);
            if (!$openLog) {
                return ['success' => false, 'message' => "No open entry record found for vehicle {$reg}. It is not marked inside."];
            }

            $exitRes = vehicle_log_exit($this->db, [
                'vehicle_id'     => $vehId,
                'vehicle_number' => $reg,
                'site_id'        => $this->siteId,
                'gate_id'        => $gateId,
                'guard_user_id'  => $guardId
            ]);

            if (!empty($observation)) {
                $this->db->prepare("UPDATE vehicle_logs SET observation = CONCAT(COALESCE(observation, ''), ' [Exit note: ', ?, ']') WHERE id = ?")
                         ->execute([$observation, (int)$openLog['id']]);
            }

            $this->logAudit('Manual Vehicle Exit', $reg, "Manual exit at Gate {$gateId}");

            return [
                'success' => true,
                'message' => "Vehicle {$reg} exit recorded successfully.",
                'data'    => $exitRes
            ];
        }
    }

    /**
     * Get parking availability for site
     */
    public function getParkingAreas(array $data): array
    {
        $siteId = !empty($data['site_id']) ? (int)$data['site_id'] : $this->siteId;
        return [
            'success' => true,
            'data'    => parking_availability($this->db, $siteId)
        ];
    }

    /**
     * Write to audit_logs
     */
    private function logAudit(string $action, string $recordRef, ?string $reason = null): void
    {
        try {
            $stmt = $this->db->prepare("INSERT INTO audit_logs 
                (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'Guard',
                $this->actor['role'] ?? 'security',
                $action,
                $recordRef,
                $reason,
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Internal API'
            ]);
        } catch (Throwable $e) {
            error_log("VehiclesApi::logAudit error: " . $e->getMessage());
        }
    }
}

// Router and direct execution support
$api = new VehiclesApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'history';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}


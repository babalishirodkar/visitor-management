<?php
/**
 * Migration: Material Log Permissions & Gate Events Backfill
 * 
 * 1. Seeds role permissions for module 'materiallog' (view + export)
 *    for super_admin, org_admin, stores, security, auditor.
 * 2. Backfills material_gate_events from material_history for old
 *    Received, Released, and Returned actions where the movement has no event
 *    of that type, marking them in remarks as "(backfilled)" and skipping
 *    any movement that already has events.
 * 
 * Idempotent: Can be run multiple times safely.
 */
require_once __DIR__ . '/../config.php';

echo "=== GateDesk Material Log Migration & Backfill ===\n";

try {
    $pdo = new PDO("mysql:host={$db_host};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // 1. Seed role permissions for 'materiallog'
    echo "1. Seeding permissions for module 'materiallog'...\n";
    $rolesMap = $pdo->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);

    $targetRoles = ['super_admin', 'org_admin', 'stores', 'security', 'auditor'];
    $stmtPerm = $pdo->prepare("
        INSERT INTO role_permissions 
        (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
        VALUES (?, 'materiallog', 1, 0, 0, 0, 0, 1)
        ON DUPLICATE KEY UPDATE 
        can_view = 1, can_export = 1
    ");

    $permAdded = 0;
    foreach ($targetRoles as $rk) {
        if (!isset($rolesMap[$rk])) continue;
        $roleId = (int)$rolesMap[$rk];
        $stmtPerm->execute([$roleId]);
        $permAdded++;
    }
    echo "   Permissions updated for {$permAdded} roles.\n";

    // 2. Backfill material_gate_events from material_history
    echo "2. Checking for old material movements needing gate events backfill...\n";

    // Movements that already have any events in material_gate_events
    $existingMovements = $pdo->query("SELECT DISTINCT movement_id FROM material_gate_events WHERE movement_id IS NOT NULL")
                             ->fetchAll(PDO::FETCH_COLUMN);
    $existingSet = array_flip(array_map('intval', $existingMovements));

    // Retrieve old Received, Released, and Returned actions from material_history
    $historyStmt = $pdo->query("
        SELECT h.id AS history_id, h.movement_id, h.action, h.actor_id, h.actor_name, 
               h.quantity_detail, h.reason, h.created_at,
               m.gate_id, m.vehicle_number, m.driver_name, m.site_id
        FROM material_history h
        JOIN material_movements m ON h.movement_id = m.id
        WHERE h.action IN ('Received', 'Partial receipt', 'Released', 'Returned', 'Return recorded')
        ORDER BY h.id ASC
    ");
    $historyRows = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

    $insertEventStmt = $pdo->prepare("
        INSERT INTO material_gate_events 
        (movement_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $backfilledCount = 0;
    $handledMovementTypes = [];

    foreach ($historyRows as $h) {
        $movId = (int)$h['movement_id'];

        // Skip any movement that already has events
        if (isset($existingSet[$movId])) {
            continue;
        }

        $eventType = match ($h['action']) {
            'Received', 'Partial receipt' => 'Receive',
            'Released'                    => 'Release',
            'Returned', 'Return recorded' => 'Return',
            default                       => null,
        };
        if (!$eventType) continue;

        // Skip if this movement has already been handled for this event type
        $key = $movId . '_' . $eventType;
        if (isset($handledMovementTypes[$key])) {
            continue;
        }

        // Verify movement has no event of that type (idempotency safeguard)
        $chk = $pdo->prepare("SELECT COUNT(*) FROM material_gate_events WHERE movement_id = ? AND event_type = ?");
        $chk->execute([$movId, $eventType]);
        if ((int)$chk->fetchColumn() > 0) {
            continue;
        }

        // Remarks marked as "(backfilled)"
        $remarksParts = [];
        if (!empty($h['reason'])) {
            $remarksParts[] = trim($h['reason']);
        } elseif (!empty($h['quantity_detail'])) {
            $remarksParts[] = trim($h['quantity_detail']);
        }
        $remarksParts[] = '(backfilled)';
        $remarks = implode(' ', $remarksParts);

        $insertEventStmt->execute([
            $movId,
            $eventType,
            $h['gate_id'] ?: null,
            $h['actor_id'] ?: null,
            $h['actor_name'] ?: 'System',
            $h['vehicle_number'] ?: null,
            $h['driver_name'] ?: null,
            $remarks,
            $h['created_at'] ?: date('Y-m-d H:i:s')
        ]);

        $handledMovementTypes[$key] = true;
        $backfilledCount++;
    }

    echo "   Backfilled {$backfilledCount} gate event(s) from history.\n";
    echo "SUCCESS: Material log migration completed successfully.\n";

} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}


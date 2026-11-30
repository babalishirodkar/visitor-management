<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class ReturnsApi
{
    private PDO $db;
    private array $actor;
    private int $siteId;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->actor = get_current_actor($db);
        $siteName = trim((string)($_SESSION['site'] ?? ''));
        $site = $db->prepare('SELECT id FROM sites WHERE site_name = ? LIMIT 1');
        $site->execute([$siteName]);
        $this->siteId = (int)($site->fetchColumn() ?: ($this->actor['site_id'] ?? 1));
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        $permission = match ($action) {
            'list', 'get' => 'view',
            'record_return' => 'create',
            'extend' => 'edit',
            'close_exception' => 'approve',
            default => null,
        };
        if ($permission && !can('returns', $permission)) return ['success' => false, 'message' => 'You do not have permission for this action.'];
        if ($action === 'close_exception' && !in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) {
            return ['success' => false, 'message' => 'Only an authorized returns role can close an exception.'];
        }
        try {
            return match ($action) {
                'list' => $this->listing($data),
                'get' => $this->getReturn($data),
                'record_return' => $this->recordReturn($data),
                'extend' => $this->extendDueDate($data),
                'close_exception' => $this->closeException($data),
                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('ReturnsApi::handle error: ' . $e->getMessage());
            return ['success' => false, 'message' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'The return reconciliation request could not be completed.'];
        }
    }

    private function listing(array $data): array
    {
        $this->markOverdue();
        $this->notifyDueToday();
        $where = ['m.site_id = ?'];
        $params = [$this->siteId];
        $state = trim((string)($data['state'] ?? ''));
        if ($state !== '' && in_array($state, ['Open', 'Partial', 'Overdue', 'Closed'], true)) {
            $where[] = 'r.state = ?';
            $params[] = $state;
        }
        if (!empty($data['overdue'])) $where[] = "(r.state = 'Overdue' OR (r.due_date < CURDATE() AND r.issued_qty > r.returned_qty))";
        if (!empty($data['due_this_week'])) $where[] = "r.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY) AND r.state <> 'Closed' AND r.issued_qty > r.returned_qty";
        $sql = "SELECT r.id, r.movement_id, r.material_item_id, r.item_name, r.issued_qty, r.returned_qty,
                    GREATEST(r.issued_qty - r.returned_qty, 0) AS outstanding_qty, r.unit, r.due_date,
                    r.owner_label, r.state, r.last_returned_date, r.remarks, m.pass_code,
                    COALESCE(NULLIF(r.owner_label, ''), u.name, '—') AS owner
                FROM material_returns r JOIN material_movements m ON m.id = r.movement_id
                LEFT JOIN users u ON u.id = r.owner_user_id
                WHERE " . implode(' AND ', $where) . ' ORDER BY r.due_date ASC, r.id DESC';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $issued = (float)$row['issued_qty'];
            $row['returned_pct'] = $issued > 0 ? (int)round(((float)$row['returned_qty'] / $issued) * 100) : 0;
            $row['due_display'] = format_date($row['due_date'], '—', 'd M');
        }
        unset($row);
        return ['success' => true, 'data' => $rows, 'stats' => $this->stats()];
    }

    private function stats(): array
    {
        $stmt = $this->db->prepare("SELECT
            SUM(r.state IN ('Open', 'Partial')) AS open_count,
            SUM(r.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY) AND r.state <> 'Closed' AND r.issued_qty > r.returned_qty) AS due_this_week,
            SUM(r.state = 'Overdue' OR (r.due_date < CURDATE() AND r.issued_qty > r.returned_qty)) AS overdue_count,
            SUM(r.state = 'Closed' AND DATE(r.updated_at) >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS closed_this_month
            FROM material_returns r JOIN material_movements m ON m.id = r.movement_id WHERE m.site_id = ?");
        $stmt->execute([$this->siteId]);
        $stats = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach ($stats as $key => $value) $stats[$key] = (int)$value;
        return $stats;
    }

    private function getReturn(array $data): array
    {
        $this->markOverdue();
        $id = (int)($data['id'] ?? $data['return_id'] ?? 0);
        if (!$id) return ['success' => false, 'message' => 'Return record ID is required.'];
        $stmt = $this->db->prepare("SELECT r.*, GREATEST(r.issued_qty - r.returned_qty, 0) AS outstanding_qty,
                m.pass_code, m.site_id, s.site_name, COALESCE(NULLIF(r.owner_label, ''), u.name, '—') AS owner
            FROM material_returns r JOIN material_movements m ON m.id = r.movement_id
            LEFT JOIN users u ON u.id = r.owner_user_id JOIN sites s ON s.id = m.site_id WHERE r.id = ? AND m.site_id = ? LIMIT 1");
        $stmt->execute([$id, $this->siteId]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$record) return ['success' => false, 'message' => 'Return record not found.'];
        $entries = $this->db->prepare('SELECT id, returned_qty, `condition`, remarks, recorded_by, recorded_at FROM material_return_entries WHERE return_id = ? ORDER BY recorded_at DESC, id DESC');
        $entries->execute([$id]);
        $extensions = $this->db->prepare('SELECT old_due_date, new_due_date, reason, extended_by, created_at FROM material_return_extensions WHERE return_id = ? ORDER BY created_at DESC, id DESC');
        $extensions->execute([$id]);
        $history = $this->db->prepare('SELECT action, actor_name, quantity_detail, reason, created_at FROM material_history WHERE movement_id = ? ORDER BY id DESC');
        $history->execute([(int)$record['movement_id']]);
        $record['due_display'] = format_date($record['due_date'], '—', 'd M');
        $gatesQuery = $this->db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') ORDER BY gate_name ASC");
        $gatesQuery->execute([$this->siteId]);
        $gates = $gatesQuery->fetchAll(PDO::FETCH_ASSOC);

        return ['success' => true, 'data' => ['return' => $record, 'entries' => $entries->fetchAll(PDO::FETCH_ASSOC), 'extensions' => $extensions->fetchAll(PDO::FETCH_ASSOC), 'history' => $history->fetchAll(PDO::FETCH_ASSOC), 'gates' => $gates]];
    }

    private function recordReturn(array $data): array
    {
        $id = (int)($data['return_id'] ?? $data['id'] ?? 0);
        $quantity = filter_var($data['returned_qty'] ?? $data['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
        $condition = trim((string)($data['condition'] ?? ''));
        $remarks = trim((string)($data['remarks'] ?? ''));
        $gateId = (int)($data['gate_id'] ?? 0);
        $vehicleNumber = strtoupper(preg_replace('/\s+/', ' ', trim((string)($data['vehicle_number'] ?? ''))));
        $driverName = trim((string)($data['driver_name'] ?? ''));

        if (!$id || $quantity === false || $quantity <= 0) return ['success' => false, 'message' => 'Return record and a positive quantity are required.'];
        if (!in_array($condition, ['Good', 'Damaged', 'Rejected'], true)) return ['success' => false, 'message' => 'Select a valid returned item condition (Good, Damaged, or Rejected).'];
        if (in_array($condition, ['Damaged', 'Rejected'], true) && $remarks === '') return ['success' => false, 'message' => 'Remarks are required for damaged or rejected returns.'];

        if ($gateId) {
            $gateCheck = $this->db->prepare("SELECT id FROM gates WHERE id = ? AND site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') LIMIT 1");
            $gateCheck->execute([$gateId, $this->siteId]);
            if (!$gateCheck->fetchColumn()) return ['success' => false, 'message' => 'Select an active material or mixed gate for this site.'];
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT r.*, m.pass_code, m.site_id FROM material_returns r JOIN material_movements m ON m.id = r.movement_id WHERE r.id = ? AND m.site_id = ? FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record || $record['state'] === 'Closed') throw new RuntimeException('This return record is already closed or unavailable.');
            $outstanding = max(0, (float)$record['issued_qty'] - (float)$record['returned_qty']);
            if ($quantity > $outstanding) throw new InvalidArgumentException('Returned quantity cannot exceed the outstanding quantity of ' . $outstanding . ' ' . $record['unit'] . '.');
            $newReturned = (float)$record['returned_qty'] + (float)$quantity;
            $remaining = max(0, (float)$record['issued_qty'] - $newReturned);
            $state = $remaining <= 0 ? 'Closed' : (strtotime($record['due_date']) < strtotime(date('Y-m-d')) ? 'Overdue' : 'Partial');
            $update = $this->db->prepare('UPDATE material_returns SET returned_qty = ?, state = ?, last_returned_date = CURDATE(), remarks = ?, updated_at = NOW() WHERE id = ?');
            $update->execute([$newReturned, $state, $remarks ?: $record['remarks'], $id]);
            $entry = $this->db->prepare('INSERT INTO material_return_entries (return_id, returned_qty, `condition`, remarks, recorded_by) VALUES (?, ?, ?, ?, ?)');
            $entry->execute([$id, $quantity, $condition, $remarks ?: null, $this->actor['id'] ?? null]);
            if (!empty($record['material_item_id'])) {
                $itemStmt = $this->db->prepare('SELECT released_quantity, returned_quantity FROM material_items WHERE id = ? FOR UPDATE');
                $itemStmt->execute([(int)$record['material_item_id']]);
                $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
                if ($item) {
                    $newItemReturned = (float)$item['returned_quantity'] + (float)$quantity;
                    if ($newItemReturned > (float)$item['released_quantity']) throw new RuntimeException('Recorded returns would exceed the quantity released for this item.');
                    $this->db->prepare('UPDATE material_items SET returned_quantity = ? WHERE id = ?')->execute([$newItemReturned, (int)$record['material_item_id']]);
                }
            }

            // Write material_gate_events row
            $gateRemarks = $record['item_name'] . ' returned: ' . $quantity . ' ' . $record['unit'] . ' (' . $condition . ')' . ($remarks !== '' ? ' – ' . $remarks : '');
            $eventStmt = $this->db->prepare("INSERT INTO material_gate_events (movement_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks) VALUES (?, 'Return', ?, ?, ?, ?, ?, ?)");
            $eventStmt->execute([
                (int)$record['movement_id'],
                $gateId ?: null,
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'Staff',
                $vehicleNumber ?: null,
                $driverName ?: null,
                $gateRemarks
            ]);

            // Write vehicle_logs row when a vehicle is given
            if ($vehicleNumber !== '') {
                $vStmt = $this->db->prepare('SELECT id FROM vehicles WHERE registration_number = ? FOR UPDATE');
                $vStmt->execute([$vehicleNumber]);
                $vehicleId = (int)($vStmt->fetchColumn() ?: 0);
                if (!$vehicleId) {
                    $this->db->prepare("INSERT INTO vehicles (registration_number, vehicle_type, driver_name, permit_status) VALUES (?, 'Other', ?, 'Valid')")->execute([$vehicleNumber, $driverName ?: null]);
                    $vehicleId = (int)$this->db->lastInsertId();
                } else if ($driverName !== '') {
                    $this->db->prepare("UPDATE vehicles SET driver_name = COALESCE(NULLIF(?, ''), driver_name) WHERE id = ?")->execute([$driverName, $vehicleId]);
                }
                $this->db->prepare('INSERT INTO vehicle_logs (vehicle_id, site_id, gate_id, linked_ref, entry_time, guard_user_id) VALUES (?, ?, ?, ?, NOW(), ?)')
                    ->execute([$vehicleId, $this->siteId, $gateId ?: null, $record['pass_code'], $this->actor['id'] ?? null]);
            }

            $detail = $record['item_name'] . ': ' . $quantity . ' ' . $record['unit'] . ' (' . $condition . ')';
            $this->writeHistory((int)$record['movement_id'], 'Return recorded', $detail, $remarks);
            $this->writeAudit('Return recorded', $record['pass_code'], $remarks ?: $detail);

            // Sync movement status
            $this->syncMovementStatus((int)$record['movement_id']);

            $this->db->commit();
            return ['success' => true, 'message' => 'Return recorded.', 'data' => ['return_id' => $id, 'returned_qty' => $newReturned, 'outstanding_qty' => $remaining, 'state' => $state]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function extendDueDate(array $data): array
    {
        $id = (int)($data['return_id'] ?? $data['id'] ?? 0);
        $newDate = trim((string)($data['new_due_date'] ?? ''));
        $reason = trim((string)($data['reason'] ?? ''));
        if (!$id || $newDate === '' || $reason === '') return ['success' => false, 'message' => 'Return record, new due date and reason are required.'];
        $parsed = DateTime::createFromFormat('!Y-m-d', $newDate);
        $dateErrors = DateTime::getLastErrors();
        if (!$parsed || ($dateErrors && ($dateErrors['warning_count'] || $dateErrors['error_count']))) return ['success' => false, 'message' => 'New due date is invalid.'];
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT r.*, m.pass_code FROM material_returns r JOIN material_movements m ON m.id = r.movement_id WHERE r.id = ? AND m.site_id = ? FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record || $record['state'] === 'Closed') throw new RuntimeException('A closed or unavailable return cannot be extended.');
            if ((float)$record['issued_qty'] <= (float)$record['returned_qty']) throw new RuntimeException('There is no outstanding quantity to extend.');
            if ($newDate <= date('Y-m-d') || $newDate <= $record['due_date']) throw new InvalidArgumentException('New due date must be later than today and the current due date.');
            $insert = $this->db->prepare('INSERT INTO material_return_extensions (return_id, old_due_date, new_due_date, reason, extended_by) VALUES (?, ?, ?, ?, ?)');
            $insert->execute([$id, $record['due_date'], $newDate, $reason, $this->actor['id'] ?? null]);
            $state = (float)$record['returned_qty'] > 0 ? 'Partial' : 'Open';
            $this->db->prepare('UPDATE material_returns SET due_date = ?, state = ?, updated_at = NOW() WHERE id = ?')->execute([$newDate, $state, $id]);
            $this->writeHistory((int)$record['movement_id'], 'Return date extended', null, $reason . ' New due date: ' . $newDate);
            $this->writeAudit('Return date extended', $record['pass_code'], $reason . ' New due date: ' . $newDate);

            // Sync movement status (back to Released if overdue cleared)
            $this->syncMovementStatus((int)$record['movement_id']);

            $this->db->commit();
            return ['success' => true, 'message' => 'Return due date extended.', 'data' => ['return_id' => $id, 'due_date' => $newDate, 'state' => $state]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function closeException(array $data): array
    {
        $id = (int)($data['return_id'] ?? $data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        if (!$id || $reason === '') return ['success' => false, 'message' => 'Return record and exception reason are required.'];
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT r.*, m.pass_code FROM material_returns r JOIN material_movements m ON m.id = r.movement_id WHERE r.id = ? AND m.site_id = ? FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record || $record['state'] === 'Closed') throw new RuntimeException('Return record is already closed or unavailable.');
            $outstanding = max(0, (float)$record['issued_qty'] - (float)$record['returned_qty']);
            if ($outstanding <= 0) throw new RuntimeException('No outstanding quantity remains to close by exception.');
            $this->db->prepare("UPDATE material_returns SET state = 'Closed', remarks = ?, updated_at = NOW() WHERE id = ?")->execute([$reason, $id]);
            $detail = 'Closed with outstanding quantity ' . $outstanding . ' ' . $record['unit'];
            $this->writeHistory((int)$record['movement_id'], 'Return exception closed', $detail, $reason);
            $this->writeAudit('Return exception closed', $record['pass_code'], $reason . ' ' . $detail);

            // Sync movement status
            $this->syncMovementStatus((int)$record['movement_id']);

            $this->db->commit();
            return ['success' => true, 'message' => 'Outstanding return closed by authorized exception.', 'data' => ['return_id' => $id, 'state' => 'Closed', 'outstanding_qty' => $outstanding]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function syncMovementStatus(int $movementId): void
    {
        $stmt = $this->db->prepare("SELECT state, due_date, issued_qty, returned_qty FROM material_returns WHERE movement_id = ?");
        $stmt->execute([$movementId]);
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$records) return;

        $allClosed = true;
        $anyOverdue = false;

        foreach ($records as $r) {
            $state = (string)$r['state'];
            $outstanding = max(0, (float)$r['issued_qty'] - (float)$r['returned_qty']);
            if ($state === 'Closed' || $outstanding <= 0) {
                continue;
            }
            $allClosed = false;
            if ($state === 'Overdue' || (strtotime((string)$r['due_date']) < strtotime(date('Y-m-d')) && $outstanding > 0)) {
                $anyOverdue = true;
            }
        }

        $currentStatus = $this->db->prepare("SELECT status FROM material_movements WHERE id = ?");
        $currentStatus->execute([$movementId]);
        $status = (string)$currentStatus->fetchColumn();

        if (!in_array($status, ['Released', 'Overdue', 'Closed'], true)) {
            return;
        }

        $newStatus = $allClosed ? 'Closed' : ($anyOverdue ? 'Overdue' : 'Released');

        if ($newStatus !== $status) {
            $this->db->prepare("UPDATE material_movements SET status = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$newStatus, $movementId]);
        }
    }

    private function markOverdue(): void
    {
        $stmt = $this->db->prepare("SELECT r.id, r.movement_id, r.item_name, r.issued_qty, r.returned_qty, r.unit, r.owner_user_id, r.owner_label, m.pass_code
            FROM material_returns r JOIN material_movements m ON m.id = r.movement_id
            WHERE m.site_id = ? AND r.state IN ('Open', 'Partial') AND r.due_date < CURDATE() AND r.issued_qty > r.returned_qty");
        $stmt->execute([$this->siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        $this->db->beginTransaction();
        try {
            $syncedMovementIds = [];
            foreach ($rows as $row) {
                $update = $this->db->prepare("UPDATE material_returns SET state = 'Overdue', updated_at = NOW() WHERE id = ? AND state IN ('Open', 'Partial')");
                $update->execute([(int)$row['id']]);
                if ($update->rowCount() === 0) continue;
                $outstanding = max(0, (float)$row['issued_qty'] - (float)$row['returned_qty']);
                $detail = $row['item_name'] . ': ' . $outstanding . ' ' . $row['unit'] . ' outstanding';
                $this->writeHistory((int)$row['movement_id'], 'Marked overdue', $detail, 'Due date passed with an outstanding balance.');
                $this->writeAudit('Marked overdue', $row['pass_code'], $detail);
                $ownerId = $this->returnOwnerId($row);
                if ($ownerId) notify($ownerId, 'Return overdue', $row['pass_code'] . ': ' . $detail, page_url('returns', 'add', ['id' => (int)$row['id'], 'mode' => 'view']));
                $syncedMovementIds[(int)$row['movement_id']] = true;
            }
            foreach (array_keys($syncedMovementIds) as $mId) {
                $this->syncMovementStatus($mId);
            }
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function notifyDueToday(): void
    {
        $stmt = $this->db->prepare("SELECT r.id, r.movement_id, r.item_name, r.issued_qty, r.returned_qty, r.unit, r.owner_user_id, r.owner_label, m.pass_code
            FROM material_returns r JOIN material_movements m ON m.id = r.movement_id
            WHERE m.site_id = ? AND r.due_date = CURDATE() AND r.state IN ('Open', 'Partial') AND r.issued_qty > r.returned_qty");
        $stmt->execute([$this->siteId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ownerId = $this->returnOwnerId($row);
            if (!$ownerId) continue;
            $outstanding = max(0, (float)$row['issued_qty'] - (float)$row['returned_qty']);
            $message = $row['pass_code'] . ': ' . $row['item_name'] . ' is due today (' . $outstanding . ' ' . $row['unit'] . ' outstanding).';
            $exists = $this->db->prepare("SELECT id FROM notifications WHERE user_id = ? AND title = 'Return due today' AND message = ? AND DATE(sent_at) = CURDATE() LIMIT 1");
            $exists->execute([$ownerId, $message]);
            if (!$exists->fetchColumn()) notify($ownerId, 'Return due today', $message, page_url('returns', 'add', ['id' => (int)$row['id'], 'mode' => 'view']));
        }
    }

    private function returnOwnerId(array $row): int
    {
        if (!empty($row['owner_user_id'])) return (int)$row['owner_user_id'];
        $label = trim((string)($row['owner_label'] ?? ''));
        if ($label === '') return 0;
        $stmt = $this->db->prepare('SELECT id FROM users WHERE name = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$label]);
        return (int)($stmt->fetchColumn() ?: 0);
    }

    private function writeHistory(int $movementId, string $action, ?string $quantity, ?string $reason): void
    {
        $stmt = $this->db->prepare('INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$movementId, $action, $this->actor['id'] ?? null, $this->actor['name'] ?? 'System', $quantity, $reason]);
    }

    private function writeAudit(string $action, string $ref, ?string $reason): void
    {
        $stmt = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$this->actor['id'] ?? null, $this->actor['name'] ?? 'System', $this->actor['role'] ?? 'system', $action, $ref, $reason]);
    }
}

$api = new ReturnsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    echo json_encode($api->handle((string)($data['action'] ?? 'list'), $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

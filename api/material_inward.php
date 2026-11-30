<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class MaterialInwardApi
{
    private PDO $db;
    private array $actor;
    private int $siteId;
    private array $uploadedPaths = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->actor = get_current_actor($db);
        $site = trim((string)($_SESSION['site'] ?? ''));
        $stmt = $db->prepare('SELECT id FROM sites WHERE site_name = ? LIMIT 1');
        $stmt->execute([$site]);
        $this->siteId = (int)($stmt->fetchColumn() ?: ($this->actor['site_id'] ?? 1));
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        $permission = match ($action) {
            'list', 'get', 'options', 'gate_lookup', 'gate_awaiting' => 'view',
            'create', 'vehicle_exit' => 'create',
            'receive' => 'create',
            'update', 'close_short' => 'edit',
            'cancel', 'revoke' => 'cancel',
            default => null,
        };
        if ($action === 'receive' && !in_array((string)($this->actor['role'] ?? ''), ['security', 'stores', 'org_admin', 'super_admin'], true)) {
            return ['success' => false, 'message' => 'Only Security, Stores or an administrator may receive inward deliveries.'];
        }
        if ($action === 'revoke' && !in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) {
            return ['success' => false, 'message' => 'Only Stores or an administrator may revoke inward passes.'];
        }
        if ($action === 'close_short' && !in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) {
            return ['success' => false, 'message' => 'Only an authorized inward role can close a shortage.'];
        }
        if ($permission && !can('inward', $permission)) {
            return ['success' => false, 'message' => 'You do not have permission for this action.'];
        }
        try {
            return match ($action) {
                'list' => $this->listing(),
                'get' => $this->getMovement($data),
                'options' => $this->options(),
                'create' => $this->create($data),
                'update' => $this->update($data),
                'cancel' => $this->cancel($data),
                'revoke' => $this->revoke($data),
                'receive' => $this->receive($data),
                'close_short' => $this->closeShort($data),
                'gate_lookup' => $this->gateLookup($data),
                'gate_awaiting' => $this->gateAwaiting(),
                'vehicle_exit' => $this->vehicleExit($data),
                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->removeUploadedFiles();
            error_log('MaterialInwardApi::handle error: ' . $e->getMessage());
            return ['success' => false, 'message' => ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? $e->getMessage() : 'The material inward request could not be completed.'];
        }
    }

    private function listing(): array
    {
        $q = $this->db->prepare("SELECT m.id, m.pass_code, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS supplier,
            COALESCE(m.purpose,m.dest_or_source_address) AS purpose, m.linked_order_ref, m.reference_doc,
            m.vehicle_number, m.driver_name, m.status, m.pass_status, m.valid_until, m.print_count,
            m.recipient_name, m.recipient_user_id, m.received_at, d.dept_name,
            COALESCE(i.items, '') AS items FROM material_movements m LEFT JOIN departments d ON d.id=m.dept_id
            LEFT JOIN (SELECT movement_id, GROUP_CONCAT(CONCAT(item_description, ' (', quantity, ' ', unit, ')') ORDER BY id SEPARATOR ', ') items FROM material_items GROUP BY movement_id) i ON i.movement_id=m.id
            WHERE m.movement_type='inward' AND m.site_id=? ORDER BY m.created_at DESC");
        $q->execute([$this->siteId]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['received_display'] = format_datetime($row['received_at'] ?? null);
        unset($row);
        $s = $this->db->prepare("SELECT SUM(status IN ('Received','Received – shortage','Received – damage','Received – rejected','Received – excess','Partially received') AND DATE(received_at)=CURDATE()) received_today,
            SUM(status='Pending approval') awaiting_approval, SUM(status IN ('Received – shortage','Received – damage','Received – rejected','Received – excess') AND received_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)) exceptions,
            SUM(status IN ('Approved','Partially received')) awaiting_receipt FROM material_movements WHERE movement_type='inward' AND site_id=?");
        $s->execute([$this->siteId]); $stats = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        foreach ($stats as &$v) $v = (int)($v ?? 0); unset($v);
        return ['success' => true, 'data' => $rows, 'stats' => $stats];
    }

    private function getMovement(array $data): array
    {
        $id = (int)($data['id'] ?? 0); $ref = trim((string)($data['pass_code'] ?? $data['ref'] ?? ''));
        $q = $this->db->prepare("SELECT m.*, d.dept_name, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS supplier_display,
            COALESCE(m.purpose,m.dest_or_source_address) AS purpose_display,
            COALESCE(NULLIF(CONCAT_WS(' — ',NULLIF(ru.name,''),NULLIF(ru.designation,'')),''),m.recipient_name) AS recipient_display
            FROM material_movements m LEFT JOIN departments d ON d.id=m.dept_id LEFT JOIN users ru ON ru.id=m.recipient_user_id
            WHERE m.movement_type='inward' AND m.site_id=? AND (m.id=? OR m.pass_code=?) LIMIT 1");
        $q->execute([$this->siteId, $id, $ref]); $movement = $q->fetch(PDO::FETCH_ASSOC);
        if (!$movement) return ['success' => false, 'message' => 'Inward pass not found.'];
        $q = $this->db->prepare('SELECT * FROM material_items WHERE movement_id=? ORDER BY id'); $q->execute([(int)$movement['id']]); $items = $q->fetchAll(PDO::FETCH_ASSOC);
        $documents = $this->db->prepare('SELECT id, file_url, doc_type, created_at FROM material_documents WHERE movement_id=? ORDER BY id DESC'); $documents->execute([(int)$movement['id']]);
        $receipts = $this->db->prepare('SELECT re.*, mi.item_description, u.name AS received_by_name FROM material_receipt_entries re JOIN material_items mi ON mi.id=re.material_item_id LEFT JOIN users u ON u.id=re.received_by WHERE re.movement_id=? ORDER BY re.receipt_no, re.id'); $receipts->execute([(int)$movement['id']]);
        $q = $this->db->prepare('SELECT action, actor_name, quantity_detail, reason, created_at FROM material_history WHERE movement_id=? ORDER BY id DESC'); $q->execute([(int)$movement['id']]);
        $events = $this->db->prepare('SELECT event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks, created_at FROM material_gate_events WHERE movement_id=? ORDER BY id DESC');
        $events->execute([(int)$movement['id']]);
        return ['success' => true, 'data' => ['movement' => $movement, 'items' => $items, 'documents' => $documents->fetchAll(PDO::FETCH_ASSOC), 'receipts' => $receipts->fetchAll(PDO::FETCH_ASSOC), 'history' => $q->fetchAll(PDO::FETCH_ASSOC), 'gate_events' => $events->fetchAll(PDO::FETCH_ASSOC)]];
    }

    private function options(): array
    {
        $departments = $this->db->prepare('SELECT id, dept_name FROM departments WHERE is_active=1 AND (site_id IS NULL OR site_id=?) ORDER BY dept_name');
        $departments->execute([$this->siteId]);
        $users = $this->db->prepare('SELECT id, name, designation, dept_id FROM users WHERE is_active=1 AND (site_id IS NULL OR site_id=?) ORDER BY name');
        $users->execute([$this->siteId]);
        $gates = $this->db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id=? AND is_active=1 AND gate_type IN ('material','mixed') ORDER BY gate_name");
        $gates->execute([$this->siteId]);
        return ['success'=>true,'data'=>['departments'=>$departments->fetchAll(PDO::FETCH_ASSOC),'users'=>$users->fetchAll(PDO::FETCH_ASSOC),'gates'=>$gates->fetchAll(PDO::FETCH_ASSOC)]];
    }

    private function gateAwaiting(): array
    {
        $q = $this->db->prepare("SELECT m.id, m.pass_code, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS party_name,
            m.vehicle_number, COALESCE(NULLIF(u.name,''),m.recipient_name) AS recipient_name, m.status, m.pass_status, m.valid_until,
            COALESCE(i.items,'') AS items,
            CASE WHEN m.status='Partially received' THEN m.received_at ELSE COALESCE((SELECT MAX(a.action_taken_at) FROM approvals a WHERE a.entity_type='material_movements' AND a.entity_id=m.id AND a.status='Approved'),m.created_at) END AS waiting_since,
            TIMESTAMPDIFF(HOUR, CASE WHEN m.status='Partially received' THEN m.received_at ELSE COALESCE((SELECT MAX(a.action_taken_at) FROM approvals a WHERE a.entity_type='material_movements' AND a.entity_id=m.id AND a.status='Approved'),m.created_at) END, NOW()) AS waiting_hours
            FROM material_movements m LEFT JOIN users u ON u.id=m.recipient_user_id
            LEFT JOIN (SELECT movement_id,GROUP_CONCAT(CONCAT(item_description,' (',quantity,' ',unit,')') ORDER BY id SEPARATOR ', ') AS items FROM material_items GROUP BY movement_id) i ON i.movement_id=m.id
            WHERE m.movement_type='inward' AND m.site_id=? AND m.status IN ('Approved','Partially received') AND m.pass_status='Active'
            ORDER BY waiting_since ASC LIMIT 20");
        $q->execute([$this->siteId]);
        return ['success'=>true,'data'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function gateLookup(array $data): array
    {
        $search = trim((string)($data['q'] ?? ''));
        if ($search === '') return ['success'=>true,'data'=>['matches'=>[]]];
        if (preg_match('/^GD\|OUT\|/i', $search)) {
            return ['success' => false, 'message' => 'This is an outward pass.', 'data' => ['matches' => []]];
        }
        if (preg_match('/^GD\|IN\|(IN-\d{2}-\d+)$/i', $search, $match)) {
            $search = $match[1];
        }
        $isPassCode = preg_match('/^IN-\\d{2}-\\d+$/i', $search) === 1;
        $find = $this->db->prepare("SELECT m.*, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS party_display,
            COALESCE(m.purpose,m.dest_or_source_address) AS purpose_display, COALESCE(NULLIF(CONCAT_WS(' — ',NULLIF(u.name,''),NULLIF(u.designation,'')),''),m.recipient_name) AS recipient_display,
            d.dept_name, (SELECT COUNT(*) FROM material_documents md WHERE md.movement_id=m.id) AS documents_count,
            (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.site_id=m.site_id AND vl.linked_ref=m.pass_code AND vl.exit_time IS NULL) AS open_vehicle_logs
            FROM material_movements m LEFT JOIN users u ON u.id=m.recipient_user_id LEFT JOIN departments d ON d.id=m.dept_id
            WHERE m.movement_type='inward' AND m.site_id=? AND UPPER(m.pass_code)=UPPER(?) LIMIT 1");
        $find->execute([$this->siteId,$search]);
        $movement = $find->fetch(PDO::FETCH_ASSOC);
        if (!$movement) {
            $like = '%' . $search . '%';
            $matches = $this->db->prepare("SELECT m.pass_code, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS party, m.status, m.pass_status, m.vehicle_number
                FROM material_movements m WHERE m.movement_type='inward' AND m.site_id=? AND
                (m.pass_code LIKE ? OR m.linked_order_ref LIKE ? OR m.reference_doc LIKE ? OR m.party_name LIKE ? OR m.vendor_supplier_name LIKE ? OR m.vehicle_number LIKE ?)
                ORDER BY m.created_at DESC LIMIT 10");
            $matches->execute([$this->siteId,$like,$like,$like,$like,$like,$like]);
            $rows = $matches->fetchAll(PDO::FETCH_ASSOC);
            if ($isPassCode) $this->audit('Invalid pass',$search,'Inward material pass not found');
            return ['success'=>true,'data'=>['matches'=>$rows]];
        }
        $status = (string)$movement['status'];
        $passStatus = (string)($movement['pass_status'] ?? 'Not issued');
        $validUntil = !empty($movement['valid_until']) ? (string)$movement['valid_until'] : null;
        $notExpired = !empty($validUntil) && $validUntil >= date('Y-m-d');
        $active = ($passStatus === 'Active');

        // Determine phase: 'ready', 'done', or 'blocked'
        $isDone = str_starts_with($status, 'Received') || ($status === 'Partially received' && $passStatus === 'Used') || $passStatus === 'Used';
        if ($isDone) {
            $phase = 'done';
        } elseif (
            in_array($passStatus, ['Expired', 'Revoked', 'Cancelled', 'Not issued'], true) ||
            in_array($status, ['Rejected', 'Cancelled', 'Pending approval'], true) ||
            !$notExpired
        ) {
            $phase = 'blocked';
        } elseif (in_array($status, ['Approved', 'Partially received'], true) && $active) {
            $phase = 'ready';
        } else {
            $phase = 'blocked';
        }

        $itemsQuery = $this->db->prepare('SELECT id,item_description,unit,quantity AS ordered,received_quantity AS received,shortage_quantity AS balance FROM material_items WHERE movement_id=? ORDER BY id');
        $itemsQuery->execute([(int)$movement['id']]);
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        $documentsCount = (int)$movement['documents_count'];

        // Build checks by phase
        if ($phase === 'done') {
            $apprStmt = $this->db->prepare("SELECT action_taken_at FROM approvals WHERE entity_type='material_movements' AND entity_id=? AND status='Approved' ORDER BY id DESC LIMIT 1");
            $apprStmt->execute([(int)$movement['id']]);
            $approvedAt = $apprStmt->fetchColumn();
            if (!$approvedAt) {
                $histStmt = $this->db->prepare("SELECT created_at FROM material_history WHERE movement_id=? AND action IN ('Approved', 'Created and approved') ORDER BY id DESC LIMIT 1");
                $histStmt->execute([(int)$movement['id']]);
                $approvedAt = $histStmt->fetchColumn();
            }
            $apprNote = $approvedAt ? ('Approved on ' . format_datetime($approvedAt)) : 'Approval complete';

            $geStmt = $this->db->prepare("SELECT e.*, g.gate_name, COALESCE(u.name, e.guard_name, 'Staff') AS guard_display FROM material_gate_events e LEFT JOIN gates g ON e.gate_id = g.id LEFT JOIN users u ON e.guard_user_id = u.id WHERE e.movement_id = ? AND e.event_type = 'Receive' ORDER BY e.id DESC LIMIT 1");
            $geStmt->execute([(int)$movement['id']]);
            $lastEvent = $geStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lastEvent) {
                $geStmt2 = $this->db->prepare("SELECT e.*, g.gate_name, COALESCE(u.name, e.guard_name, 'Staff') AS guard_display FROM material_gate_events e LEFT JOIN gates g ON e.gate_id = g.id LEFT JOIN users u ON e.guard_user_id = u.id WHERE e.movement_id = ? ORDER BY e.id DESC LIMIT 1");
                $geStmt2->execute([(int)$movement['id']]);
                $lastEvent = $geStmt2->fetch(PDO::FETCH_ASSOC);
            }

            if ($lastEvent) {
                $recvTime = format_datetime($lastEvent['created_at']);
                $recvGuard = $lastEvent['guard_display'] ?: 'Staff';
                $recvGate = $lastEvent['gate_name'] ?: 'Main Gate';
            } else {
                $recvTime = !empty($movement['received_at']) ? format_datetime($movement['received_at']) : format_datetime($movement['created_at']);
                $recvGuard = 'Staff';
                if (!empty($movement['received_by'])) {
                    $uStmt = $this->db->prepare("SELECT name FROM users WHERE id = ?");
                    $uStmt->execute([(int)$movement['received_by']]);
                    $recvGuard = $uStmt->fetchColumn() ?: 'Staff';
                }
                $recvGate = 'Main Gate';
                if (!empty($movement['gate_id'])) {
                    $gStmt = $this->db->prepare("SELECT gate_name FROM gates WHERE id = ?");
                    $gStmt->execute([(int)$movement['gate_id']]);
                    $recvGate = $gStmt->fetchColumn() ?: 'Main Gate';
                }
            }

            $checks = [
                ['label' => 'Approved', 'ok' => true, 'note' => $apprNote],
                ['label' => 'Received at gate', 'ok' => true, 'note' => sprintf('Received at %s by %s at %s', $recvTime, $recvGuard, $recvGate)],
                ['label' => 'Pass used', 'ok' => true, 'note' => 'Pass marked as used']
            ];
        } elseif ($phase === 'blocked') {
            $checks = [];
            if ($status === 'Pending approval') {
                $checks[] = ['label' => 'Approval pending', 'ok' => false, 'note' => 'Pass has not completed approval.'];
            } elseif ($status === 'Rejected') {
                $checks[] = ['label' => 'Approval rejected', 'ok' => false, 'note' => 'Pass was rejected.'];
            } elseif ($status === 'Cancelled') {
                $checks[] = ['label' => 'Pass cancelled', 'ok' => false, 'note' => 'Pass has been cancelled.'];
            }

            if ($passStatus === 'Revoked') {
                $checks[] = ['label' => 'Pass revoked', 'ok' => false, 'note' => 'Pass has been revoked.'];
            } elseif ($passStatus === 'Cancelled' && $status !== 'Cancelled') {
                $checks[] = ['label' => 'Pass cancelled', 'ok' => false, 'note' => 'Pass has been cancelled.'];
            } elseif ($passStatus === 'Not issued') {
                $checks[] = ['label' => 'Pass not issued', 'ok' => false, 'note' => 'Pass has not been issued yet.'];
            } elseif ($passStatus === 'Expired' || !$notExpired) {
                $checks[] = ['label' => 'Pass expired', 'ok' => false, 'note' => 'Pass expired on ' . ($validUntil ?: 'an unknown date') . '.'];
            }

            if (empty($checks)) {
                $checks[] = ['label' => 'Pass unusable', 'ok' => false, 'note' => 'Pass cannot be received (status: ' . $status . ').'];
            }
        } else {
            // ready phase
            $isApprovedOrAfter = in_array($status, ['Approved', 'Partially received'], true) || str_starts_with($status, 'Received') || $status === 'Closed';
            $isActiveOrUsed = in_array($passStatus, ['Active', 'Used'], true);

            $checks = [
                ['label'=>'Approval complete','ok'=>$isApprovedOrAfter,'note'=>$isApprovedOrAfter?'Approval is complete.':'This pass has not completed approval.'],
                ['label'=>'Pass active','ok'=>$isActiveOrUsed,'note'=>$isActiveOrUsed?($passStatus==='Used'?'Pass used':'Pass is active'):($passStatus?:'Not issued')],
                ['label'=>'Not expired','ok'=>$notExpired,'note'=>$notExpired?('Valid until '.($validUntil?:'today')):'Pass expired on '.($validUntil?:'an unknown date')],
                ['label'=>'Supporting documents attached','ok'=>$documentsCount>0,'warning'=>true,'note'=>$documentsCount>0?$documentsCount.' document(s) attached.':'No supporting documents are attached.'],
                ['label'=>'Vehicle number recorded','ok'=>trim((string)($movement['vehicle_number']??''))!=='','warning'=>true,'note'=>trim((string)($movement['vehicle_number']??''))!==''?'Vehicle number is recorded.':'No vehicle number is recorded.'],
            ];
        }

        $notRevoked = ($passStatus !== 'Revoked');
        $statusApprovedOrPartial = in_array($status, ['Approved', 'Partially received'], true);
        $roleOk = in_array((string)($this->actor['role'] ?? ''), ['security', 'stores', 'org_admin', 'super_admin'], true);
        $isRequester = (int)($movement['requester_user_id'] ?? 0) === (int)($this->actor['id'] ?? 0);
        $requesterOk = !$isRequester || ($this->actor['role'] ?? '') === 'super_admin';

        $canReceive = $roleOk && can('inward', 'create') && $statusApprovedOrPartial && $active && $notExpired && $notRevoked && $requesterOk;
        $cannotReceiveReason = '';
        if ($phase === 'blocked') {
            if (!$roleOk) $cannotReceiveReason = 'Your role cannot record receipts.';
            elseif (!$statusApprovedOrPartial) $cannotReceiveReason = 'Pass is not approved for receipt (status: ' . $status . ').';
            elseif (!$active) $cannotReceiveReason = 'Pass is ' . $passStatus . '.';
            elseif (!$notExpired) $cannotReceiveReason = 'Pass expired on ' . ($validUntil ?? 'an unknown date') . '.';
            elseif (!$notRevoked) $cannotReceiveReason = 'Pass has been revoked.';
            elseif (!$requesterOk) $cannotReceiveReason = 'The requester cannot be the only receiver of their own delivery.';
            elseif (!can('inward', 'create')) $cannotReceiveReason = 'You do not have permission to record receipts.';
        }

        if ($isPassCode && !$canReceive && $phase === 'blocked') $this->audit('Invalid pass', $movement['pass_code'], $cannotReceiveReason);

        $gateStmt = $this->db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') ORDER BY gate_name ASC");
        $gateStmt->execute([$this->siteId]);
        $materialGates = $gateStmt->fetchAll(PDO::FETCH_ASSOC);

        $pass = [
            'id'=>(int)$movement['id'],'pass_code'=>$movement['pass_code'],'status'=>$status,'pass_status'=>$passStatus,'valid_until'=>$movement['valid_until'],'party_name'=>$movement['party_display'],
            'purpose'=>$movement['purpose_display'],'vehicle_number'=>$movement['vehicle_number'],'driver_name'=>$movement['driver_name']??null,
            'reference_doc'=>$movement['reference_doc'],'linked_order_ref'=>$movement['linked_order_ref'],'recipient_display'=>$movement['recipient_display'],
            'dept_name'=>$movement['dept_name'],'items'=>$items,'documents_count'=>$documentsCount,'can_receive'=>$canReceive,'cannot_receive_reason'=>$cannotReceiveReason,
            'open_vehicle_logs'=>(int)$movement['open_vehicle_logs'],'checks'=>$checks,'gates'=>$materialGates,
            'print_count'=>(int)($movement['print_count']??0),
            'phase'=>$phase,
        ];
        return ['success'=>true,'data'=>['pass'=>$pass,'gates'=>$materialGates,'phase'=>$phase]];
    }

    private function vehicleExit(array $data): array
    {
        $movementId = (int)($data['id'] ?? 0);
        $logId = (int)($data['log_id'] ?? 0);
        $gateId = (int)($data['gate_id'] ?? 0);
        if (!$movementId) throw new InvalidArgumentException('Inward pass ID is required.');
        if (!$gateId) throw new InvalidArgumentException('Gate ID is required to record vehicle exit.');

        $gateCheck = $this->db->prepare("SELECT id FROM gates WHERE id = ? AND site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') LIMIT 1");
        $gateCheck->execute([$gateId, $this->siteId]);
        if (!$gateCheck->fetchColumn()) throw new InvalidArgumentException('Select an active material or mixed gate for this site.');

        $this->db->beginTransaction();
        try {
            $movementQuery = $this->db->prepare("SELECT id, pass_code, vehicle_number, driver_name FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE");
            $movementQuery->execute([$movementId, $this->siteId]);
            $movement = $movementQuery->fetch(PDO::FETCH_ASSOC);
            if (!$movement) throw new RuntimeException('Inward pass not found.');

            if ($logId) {
                $logQuery = $this->db->prepare('SELECT id, exit_time, vehicle_id FROM vehicle_logs WHERE id=? AND site_id=? AND linked_ref=? FOR UPDATE');
                $logQuery->execute([$logId, $this->siteId, $movement['pass_code']]);
            } else {
                $logQuery = $this->db->prepare('SELECT id, exit_time, vehicle_id FROM vehicle_logs WHERE site_id=? AND linked_ref=? AND exit_time IS NULL ORDER BY entry_time DESC, id DESC LIMIT 1 FOR UPDATE');
                $logQuery->execute([$this->siteId, $movement['pass_code']]);
            }
            $logRow = $logQuery->fetch(PDO::FETCH_ASSOC);
            if (!$logRow) {
                $closedCheck = $this->db->prepare('SELECT COUNT(*) FROM vehicle_logs WHERE site_id=? AND linked_ref=? AND exit_time IS NOT NULL');
                $closedCheck->execute([$this->siteId, $movement['pass_code']]);
                if ((int)$closedCheck->fetchColumn() > 0) {
                    throw new RuntimeException('Vehicle exit has already been recorded for this pass.');
                }
                throw new RuntimeException('No open vehicle log was found for this inward pass.');
            }
            if (!empty($logRow['exit_time'])) {
                throw new RuntimeException('Vehicle exit has already been recorded for this log.');
            }
            $openLogId = (int)$logRow['id'];

            $update = $this->db->prepare('UPDATE vehicle_logs SET exit_time = NOW(), exit_gate_id = ?, exit_guard_user_id = ? WHERE id = ? AND exit_time IS NULL');
            $update->execute([$gateId, $this->actor['id'] ?? null, $openLogId]);
            if ($update->rowCount() === 0) {
                throw new RuntimeException('Vehicle exit has already been recorded.');
            }

            $vehicleNumber = (string)($movement['vehicle_number'] ?? '');
            $driverName = (string)($movement['driver_name'] ?? '');
            if ($vehicleNumber === '' && !empty($logRow['vehicle_id'])) {
                $vStmt = $this->db->prepare('SELECT registration_number, driver_name FROM vehicles WHERE id = ?');
                $vStmt->execute([(int)$logRow['vehicle_id']]);
                $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
                if ($vRow) {
                    $vehicleNumber = (string)($vRow['registration_number'] ?? '');
                    if ($driverName === '') $driverName = (string)($vRow['driver_name'] ?? '');
                }
            }
            $this->db->prepare("INSERT INTO material_gate_events (movement_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks) VALUES (?, 'Vehicle exit', ?, ?, ?, ?, ?, ?)")->execute([
                $movementId,
                $gateId,
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'Guard',
                $vehicleNumber !== '' ? $vehicleNumber : null,
                $driverName !== '' ? $driverName : null,
                'Vehicle exit recorded at gate.'
            ]);

            $this->history($movementId, 'Vehicle exited', 'Gate ' . $gateId, 'Vehicle exit recorded at the gate by ' . ($this->actor['name'] ?? 'Guard') . '.');
            $this->audit('Vehicle exited', $movement['pass_code'], 'Vehicle log ' . $openLogId . ' closed at gate ' . $gateId . '.');
            $this->db->commit();
            return ['success' => true, 'message' => 'Vehicle exit recorded.', 'data' => ['pass_code' => $movement['pass_code'], 'log_id' => $openLogId]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function normalize(array $data, ?array $existing = null): array
    {
        $supplier = trim((string)($data['supplier'] ?? $data['vendor_supplier_name'] ?? ''));
        $recipientName = trim((string)($data['recipient_name'] ?? $data['recipient'] ?? ''));
        $recipientUserId = (int)($data['recipient_user_id'] ?? 0);
        $recipient = '';
        if ($recipientUserId > 0) {
            $recipientQuery = $this->db->prepare('SELECT id, name FROM users WHERE id=? AND is_active=1 AND (site_id IS NULL OR site_id=?) LIMIT 1');
            $recipientQuery->execute([$recipientUserId, $this->siteId]);
            $recipientUser = $recipientQuery->fetch(PDO::FETCH_ASSOC);
            if (!$recipientUser) throw new InvalidArgumentException('Select an active recipient at this site.');
            $recipientUserId = (int)$recipientUser['id'];
            $recipient = (string)$recipientUser['name'];
        } elseif ($existing && empty($existing['recipient_user_id']) && $recipientName === (string)($existing['recipient_name'] ?? '')) {
            $recipient = $recipientName;
            $recipientUserId = 0;
        }
        $dept = $data['dept_id'] ?? null;
        if (!$dept && !empty($data['department'])) {
            $q = $this->db->prepare('SELECT id FROM departments WHERE dept_name=? LIMIT 1'); $q->execute([trim((string)$data['department'])]); $dept = $q->fetchColumn();
        }
        $siteId = $this->siteId;
        if (!empty($data['site_id']) || !empty($data['site'])) {
            $siteInput = trim((string)($data['site_id'] ?? $data['site']));
            $q = $this->db->prepare('SELECT id FROM sites WHERE is_active=1 AND (id=? OR site_name=?) LIMIT 1');
            $q->execute([is_numeric($siteInput) ? (int)$siteInput : 0, $siteInput]); $siteId = (int)($q->fetchColumn() ?: 0);
        }
        $items = $data['items'] ?? [];
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if ($supplier === '' || $recipient === '' || !$dept || !$siteId) throw new InvalidArgumentException('Supplier, receiving department, site and recipient are required.');
        if (!is_array($items) || !$items) throw new InvalidArgumentException('At least one material item is required.');
        foreach ($items as &$item) {
            $item['item_description'] = trim((string)($item['item_description'] ?? ''));
            $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($item['item_description'] === '' || $qty === false || $qty <= 0) throw new InvalidArgumentException('Each item needs a description and positive numeric quantity.');
            $item['quantity'] = (float)$qty;
        } unset($item);
        return ['supplier'=>$supplier, 'recipient'=>$recipient, 'recipient_user_id'=>$recipientUserId ?: null, 'dept_id'=>(int)$dept, 'site_id'=>$siteId, 'reference_doc'=>trim((string)($data['invoice_challan'] ?? $data['reference_doc'] ?? '')),
            'linked_order_ref'=>trim((string)($data['po_reference'] ?? $data['linked_order_ref'] ?? '')), 'vehicle_number'=>trim((string)($data['vehicle_number'] ?? '')),
            'driver_name'=>trim((string)($data['driver_name'] ?? '')), 'purpose'=>trim((string)($data['purpose'] ?? $data['type'] ?? 'Material inward')), 'reason'=>trim((string)($data['reason'] ?? '')), 'items'=>$items];
    }

    private function nextCode(): string
    {
        $year = date('y');
        return 'IN-' . $year . '-' . str_pad((string)next_counter($this->db, 'in_' . $year), 4, '0', STR_PAD_LEFT);
    }

    private function workflowExists(array $v): bool
    {
        $q = $this->db->prepare("SELECT w.id FROM approval_workflows w WHERE w.is_active=1 AND w.request_type='Material inward'
            AND (w.site_id IS NULL OR w.site_id=?) AND (w.dept_id IS NULL OR w.dept_id=?) AND w.category_id IS NULL
            AND (w.purpose_keyword IS NULL OR w.purpose_keyword='' OR LOWER(?) LIKE CONCAT('%',LOWER(w.purpose_keyword),'%')) ORDER BY w.priority DESC, w.id DESC");
        $q->execute([$v['site_id'], $v['dept_id'], $v['purpose']]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $workflowId) {
            $l = $this->db->prepare('SELECT COUNT(*) FROM approval_workflow_levels WHERE workflow_id=? AND level_no=1'); $l->execute([(int)$workflowId]);
            if ((int)$l->fetchColumn() > 0) return true;
        }
        return false;
    }

    private function insertItems(int $id, array $items): void
    {
        $q = $this->db->prepare('INSERT INTO material_items (movement_id,item_description,quantity,unit,serial_number,item_condition) VALUES (?,?,?,?,?,?)');
        foreach ($items as $i) $q->execute([$id, $i['item_description'], $i['quantity'], trim((string)($i['unit'] ?? 'nos')) ?: 'nos', trim((string)($i['serial_number'] ?? '')) ?: null, $i['item_condition'] ?? 'Good']);
    }

    private function create(array $data): array
    {
        $v = $this->normalize($data); $this->db->beginTransaction();
        $code = $this->nextCode(); $hasWorkflow = $this->workflowExists($v);
        $status = $hasWorkflow ? 'Pending approval' : 'Approved';
        $passStatus = $hasWorkflow ? 'Not issued' : 'Active';
        $validDays = defined('MATERIAL_IN_PASS_VALID_DAYS') ? (int)MATERIAL_IN_PASS_VALID_DAYS : 30;
        $validUntil = $hasWorkflow ? null : date('Y-m-d', strtotime("+{$validDays} days"));
        $qrPayload = 'GD|IN|' . $code;

        $q = $this->db->prepare("INSERT INTO material_movements
            (movement_type,pass_code,site_id,dept_id,requester_user_id,vendor_supplier_name,party_name,purpose,dest_or_source_address,
             reference_doc,vehicle_number,driver_name,linked_order_ref,recipient_name,recipient_user_id,status,pass_status,valid_until,qr_payload,created_by)
            VALUES ('inward',?,?,?,?,?,?,?,NULL,?,?,?,?,?,?,?,?,?,?,?)");
        $q->execute([$code,$v['site_id'],$v['dept_id'],$this->actor['id'] ?? null,$v['supplier'],$v['supplier'],$v['purpose'],
            $v['reference_doc'] ?: null,$v['vehicle_number'] ?: null,$v['driver_name'] ?: null,$v['linked_order_ref'] ?: null,
            $v['recipient'],$v['recipient_user_id'],$status,$passStatus,$validUntil,$qrPayload,$this->actor['id']]);
        $id = (int)$this->db->lastInsertId();
        $this->insertItems($id,$v['items']);
        $this->saveDocuments($id);
        if ($hasWorkflow) {
            require_once __DIR__ . '/approvals.php';
            $r = (new ApprovalsApi($this->db))->routeRequest(['entity_type'=>'material_movements','entity_id'=>$id,'request_type'=>'Material inward','site_id'=>$v['site_id'],'dept_id'=>$v['dept_id'],'purpose'=>$v['purpose'],'requester_user_id'=>(int)$this->actor['id'],'entity_ref'=>$code,'subject'=>'Material inward '.$code.' from '.$v['supplier']]);
            if (empty($r['success'])) throw new RuntimeException('Approval routing failed.');
        }
        $detail = $this->summary($v['items']);
        $documentCount = count($this->uploadedPaths);
        if ($documentCount) $detail .= ($detail !== '' ? '; ' : '') . $documentCount . ' document(s) attached';
        $this->history($id, !$hasWorkflow ? 'Created and auto-approved' : 'Created', $detail, !$hasWorkflow ? 'No approval workflow configured' : $v['reason']);
        $this->audit(!$hasWorkflow ? 'Auto-approved (no workflow)' : 'Created', $code, !$hasWorkflow ? 'No approval workflow configured' : $v['reason']);
        $this->db->commit();
        $this->uploadedPaths = [];
        if ($status === 'Approved' && !empty($this->actor['id'])) notify((int)$this->actor['id'], 'Material approved', 'Inward pass ' . $code . ' is approved and ready to receive.', page_url('material-inward', 'add', ['id' => $code, 'mode' => 'view']));
        if ($status === 'Approved' && !empty($v['recipient_user_id']) && (int)$v['recipient_user_id'] !== (int)($this->actor['id'] ?? 0)) notify((int)$v['recipient_user_id'], 'Inward delivery approved', 'Inward pass ' . $code . ' from ' . $v['supplier'] . ' is approved. You are the recipient.', page_url('material-inward', 'add', ['id' => $code, 'mode' => 'view']));
        return ['success'=>true,'message'=>$hasWorkflow?'Inward pass submitted for approval.':'Inward pass created as approved.','data'=>['id'=>$id,'pass_code'=>$code,'status'=>$status]];
    }

    private function update(array $data): array
    {
        $id=(int)($data['id']??0);
        if($id<=0){$q=$this->db->prepare("SELECT id FROM material_movements WHERE pass_code=? AND site_id=? AND movement_type='inward' LIMIT 1");$q->execute([trim((string)($data['pass_code']??$data['ref']??'')),$this->siteId]);$id=(int)($q->fetchColumn()?:0);}
        $this->db->beginTransaction();
        $q=$this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE"); $q->execute([$id,$this->siteId]); $m=$q->fetch(PDO::FETCH_ASSOC);
        if (!$m || !in_array($m['status'],['Pending approval','Approved'],true)) throw new RuntimeException('Only a pending or approved inward pass can be updated.');

        $receiptCountStmt = $this->db->prepare('SELECT COUNT(*) FROM material_receipt_entries WHERE movement_id = ?');
        $receiptCountStmt->execute([$id]);
        if ((int)$receiptCountStmt->fetchColumn() > 0) {
            throw new RuntimeException('Cannot update an inward pass that already has receipts recorded.');
        }

        $v=$this->normalize($data,$m);
        $oldQ=$this->db->prepare('SELECT item_description,quantity,unit,serial_number,item_condition FROM material_items WHERE movement_id=? ORDER BY id');$oldQ->execute([$id]);$oldItems=$oldQ->fetchAll(PDO::FETCH_ASSOC);
        $newItems=array_map(static fn($i)=>['item_description'=>$i['item_description'],'quantity'=>(float)$i['quantity'],'unit'=>trim((string)($i['unit']??'nos'))?:'nos','serial_number'=>trim((string)($i['serial_number']??''))?:null,'item_condition'=>$i['item_condition']??'Good'],$v['items']);
        $sameItems=array_map(static fn($i)=>['item_description'=>$i['item_description'],'quantity'=>(float)$i['quantity'],'unit'=>$i['unit'],'serial_number'=>$i['serial_number'],'item_condition'=>$i['item_condition']],$oldItems);
        $oldSupplier = (string)($m['party_name'] ?? '') !== '' ? $m['party_name'] : $m['vendor_supplier_name'];
        $oldPurpose = $m['purpose'] !== null ? $m['purpose'] : $m['dest_or_source_address'];

        $hasNewDocuments = false;
        if (!empty($_FILES['documents']['name'])) {
            $docNames = is_array($_FILES['documents']['name']) ? $_FILES['documents']['name'] : [$_FILES['documents']['name']];
            foreach ($docNames as $docName) {
                if (trim((string)$docName) !== '') { $hasNewDocuments = true; break; }
            }
        }
        $removeDocumentIds = $data['remove_document_ids'] ?? [];
        if (is_string($removeDocumentIds)) $removeDocumentIds = json_decode($removeDocumentIds, true) ?: [];
        if (!is_array($removeDocumentIds)) $removeDocumentIds = [];
        $documentChanged = $hasNewDocuments || !empty($removeDocumentIds);

        $changed=(int)$m['site_id']!==$v['site_id']||(int)$m['dept_id']!==$v['dept_id']||$oldSupplier!==$v['supplier']||$oldPurpose!==$v['purpose']||($m['reference_doc']??null)!==($v['reference_doc']?:null)||($m['vehicle_number']??null)!==($v['vehicle_number']?:null)||($m['driver_name']??null)!==($v['driver_name']?:null)||($m['linked_order_ref']??null)!==($v['linked_order_ref']?:null)||(int)($m['recipient_user_id']??0)!==(int)($v['recipient_user_id']??0)||$sameItems!==$newItems||$documentChanged;

        $reapproval=$m['status']==='Approved'&&$changed;
        $newStatus=$reapproval?'Pending approval':$m['status'];
        $newPassStatus=$reapproval?'Not issued':($m['pass_status']??'Not issued');
        $newValidUntil=$reapproval?null:($m['valid_until']??null);
        $newQrPayload=$reapproval?null:($m['qr_payload']??null);

        $q=$this->db->prepare('UPDATE material_movements SET site_id=?,dept_id=?,vendor_supplier_name=?,party_name=?,purpose=?,dest_or_source_address=NULL,reference_doc=?,vehicle_number=?,driver_name=?,linked_order_ref=?,recipient_name=?,recipient_user_id=?,status=?,pass_status=?,valid_until=?,qr_payload=?,updated_at=NOW() WHERE id=?');
        $q->execute([$v['site_id'],$v['dept_id'],$v['supplier'],$v['supplier'],$v['purpose'],$v['reference_doc']?:null,$v['vehicle_number']?:null,$v['driver_name']?:null,$v['linked_order_ref']?:null,$v['recipient'],$v['recipient_user_id'],$newStatus,$newPassStatus,$newValidUntil,$newQrPayload,$id]);
        $this->db->prepare('DELETE FROM material_items WHERE movement_id=?')->execute([$id]);$this->insertItems($id,$v['items']);

        foreach ($removeDocumentIds as $documentId) {
            $docStmt = $this->db->prepare('SELECT file_url FROM material_documents WHERE id = ? AND movement_id = ? FOR UPDATE');
            $docStmt->execute([(int)$documentId, $id]);
            $fileUrl = $docStmt->fetchColumn();
            if ($fileUrl) {
                $this->db->prepare('DELETE FROM material_documents WHERE id = ? AND movement_id = ?')->execute([(int)$documentId, $id]);
                $filePath = BASE_PATH . '/' . ltrim((string)$fileUrl, '/');
                if (is_file($filePath)) @unlink($filePath);
            }
        }
        $this->saveDocuments($id);
        if($reapproval){
            require_once __DIR__.'/approvals.php';
            $r=(new ApprovalsApi($this->db))->routeRequest(['entity_type'=>'material_movements','entity_id'=>$id,'request_type'=>'Material inward','site_id'=>$v['site_id'],'dept_id'=>$v['dept_id'],'purpose'=>$v['purpose'],'requester_user_id'=>(int)$m['requester_user_id'],'entity_ref'=>$m['pass_code'],'subject'=>'Material inward '.$m['pass_code'].' changed and requires re-approval']);
            if(empty($r['success']))throw new RuntimeException('Could not restart inward approval.');
        }
        $detail=$this->summary($v['items']);$documentCount=count($this->uploadedPaths);if($documentCount)$detail.=($detail!==''?'; ':'').$documentCount.' document(s) attached';
        $this->history($id,$reapproval?'Reapproval requested':'Updated',$detail,$v['reason']);$this->audit($reapproval?'Reapproval requested':'Updated',$m['pass_code'],$v['reason']);$this->db->commit();$this->uploadedPaths=[];
        return ['success'=>true,'message'=>$reapproval?'Inward pass changed and resubmitted for approval.':'Inward pass updated.'];
    }

    private function saveDocuments(int $movementId): void
    {
        if (empty($_FILES['documents'])) return;
        $files = $_FILES['documents'];
        $names = is_array($files['name']) ? $files['name'] : [$files['name']];
        foreach ($names as $index => $name) {
            $error = is_array($files['error']) ? $files['error'][$index] : $files['error'];
            if ($error === UPLOAD_ERR_NO_FILE) continue;
            if ($error !== UPLOAD_ERR_OK) throw new RuntimeException('A document upload failed.');
            $tmp = is_array($files['tmp_name']) ? $files['tmp_name'][$index] : $files['tmp_name'];
            $size = (int)(is_array($files['size']) ? $files['size'][$index] : $files['size']);
            if (!is_uploaded_file($tmp) || $size <= 0 || $size > 10 * 1024 * 1024) throw new InvalidArgumentException('Each document must be a valid upload no larger than 10 MB.');
            $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
            $mimeByExt = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
            if (!isset($mimeByExt[$ext])) throw new InvalidArgumentException('Documents may be PDF, JPG or PNG files.');
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $tmp);
            finfo_close($finfo);
            if ($mime !== $mimeByExt[$ext]) throw new InvalidArgumentException('A document extension does not match its file content.');
            $directory = BASE_PATH . '/uploads/material-inward';
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create the document upload folder.');
            $protection = $directory . '/.htaccess';
            if (!file_exists($protection)) file_put_contents($protection, "Options -Indexes\n<FilesMatch \"\\.(php|php5|phtml|phar)$\">\nDeny from all\n</FilesMatch>\n");
            $safeName = 'inward_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            $destination = $directory . '/' . $safeName;
            if (!move_uploaded_file($tmp, $destination)) throw new RuntimeException('Could not save an uploaded document.');
            $this->uploadedPaths[] = $destination;
            $url = 'uploads/material-inward/' . $safeName;
            $insert = $this->db->prepare('INSERT INTO material_documents (movement_id, file_url, doc_type, uploaded_by) VALUES (?, ?, ?, ?)');
            $insert->execute([$movementId, $url, $mime, $this->actor['id'] ?? null]);
        }
    }

    private function removeUploadedFiles(): void
    {
        foreach ($this->uploadedPaths as $path) if (is_file($path)) @unlink($path);
        $this->uploadedPaths = [];
    }

    private function cancel(array $data): array
    {
        $id=(int)($data['id']??0); $reason=trim((string)($data['reason']??'')); if (!$id||$reason==='') throw new InvalidArgumentException('Pass ID and cancellation reason are required.');
        $this->db->beginTransaction(); $q=$this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE"); $q->execute([$id,$this->siteId]); $m=$q->fetch(PDO::FETCH_ASSOC);
        if (!$m||in_array($m['status'],['Partially received','Received','Received – shortage','Received – damage','Received – rejected','Received – excess','Cancelled'],true)) throw new RuntimeException('This inward pass cannot be cancelled.');
        $this->db->prepare("UPDATE material_movements SET status='Cancelled', pass_status='Cancelled', updated_at=NOW() WHERE id=?")->execute([$id]);
        $this->db->prepare("UPDATE approvals SET status='Rejected',comments=?,action_taken_at=NOW() WHERE entity_type='material_movements' AND entity_id=? AND status IN ('Pending approval','Info requested')")->execute([$reason,$id]);
        $this->history($id,'Cancelled',null,$reason); $this->audit('Cancelled',$m['pass_code'],$reason); $this->db->commit(); return ['success'=>true,'message'=>'Inward pass cancelled.'];
    }

    private function revoke(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        if (!$id || $reason === '') throw new InvalidArgumentException('Pass ID and revocation reason are required.');
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $m = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$m || ($m['pass_status'] ?? '') !== 'Active') throw new RuntimeException('Only an active inward pass can be revoked.');
            $this->db->prepare("UPDATE material_movements SET pass_status='Revoked', updated_at=NOW() WHERE id=?")->execute([$id]);
            $this->history($id, 'Pass revoked', null, $reason);
            $this->audit('Pass revoked', $m['pass_code'], $reason);
            $this->db->commit();
            return ['success' => true, 'message' => 'Inward pass revoked.', 'data' => ['pass_code' => $m['pass_code'], 'pass_status' => 'Revoked']];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function receive(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $ack = filter_var($data['acknowledged'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $ackName = trim((string)($data['acknowledged_name'] ?? ''));
        $items = $data['items'] ?? [];
        $reason = trim((string)($data['remarks'] ?? ''));
        $requestedGateId = (int)($data['gate_id'] ?? 0);
        $requestedVehicle = preg_replace('/\\s+/u', ' ', strtoupper(trim((string)($data['vehicle_number'] ?? ''))));
        $requestedDriver = trim((string)($data['driver_name'] ?? ''));
        $permitStatus = '';
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if (!$id || !$ack || !is_array($items) || !$items) throw new InvalidArgumentException('Recipient acknowledgement and quantities for each item are required.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE");
            $q->execute([$id, $this->siteId]); $m = $q->fetch(PDO::FETCH_ASSOC);
            if (!$m) throw new RuntimeException('This inward pass could not be found for this site.');

            // Lifecycle status checks
            if (($m['pass_status'] ?? '') === 'Used' || in_array($m['status'], ['Received', 'Received – shortage', 'Received – damage', 'Received – rejected', 'Received – excess', 'Closed'], true)) {
                throw new RuntimeException('Pass already fully received.');
            }
            if (($m['pass_status'] ?? '') === 'Revoked') {
                throw new RuntimeException('Pass revoked.');
            }
            if (($m['pass_status'] ?? '') === 'Cancelled' || $m['status'] === 'Cancelled' || $m['status'] === 'Rejected') {
                throw new RuntimeException('Pass is cancelled.');
            }
            if (($m['pass_status'] ?? '') === 'Expired' || (!empty($m['valid_until']) && $m['valid_until'] < date('Y-m-d'))) {
                throw new RuntimeException('Pass expired on ' . ($m['valid_until'] ?: 'an unavailable date') . '.');
            }
            if (($m['pass_status'] ?? '') !== 'Active') {
                throw new RuntimeException('Pass is not active.');
            }
            if (!in_array($m['status'], ['Approved', 'Partially received'], true)) {
                throw new RuntimeException('Only an approved or partially received inward pass can be received.');
            }

            // Segregation of duties: The requester cannot be the only receiver of their own delivery, except super_admin with a mandatory reason.
            $isRequester = (int)($m['requester_user_id'] ?? 0) === (int)($this->actor['id'] ?? 0);
            if ($isRequester) {
                $otherReceivers = $this->db->prepare("SELECT COUNT(*) FROM material_receipt_entries WHERE movement_id = ? AND received_by IS NOT NULL AND received_by <> ?");
                $otherReceivers->execute([$id, (int)$this->actor['id']]);
                if ((int)$otherReceivers->fetchColumn() === 0) {
                    if (($this->actor['role'] ?? '') !== 'super_admin') {
                        throw new RuntimeException('The requester cannot be the only receiver of their own delivery. A super administrator override with a reason is required.');
                    }
                    if ($reason === '') {
                        throw new InvalidArgumentException('A mandatory reason is required for a super administrator to receive their own delivery.');
                    }
                }
            }

            $vehicleNumber = $requestedVehicle !== '' ? $requestedVehicle : preg_replace('/\\s+/u', ' ', strtoupper(trim((string)($m['vehicle_number'] ?? ''))));
            $gateId = $requestedGateId ?: null;
            if ($vehicleNumber !== '' && !$gateId) throw new InvalidArgumentException('Select a gate when a vehicle number is recorded.');
            if ($gateId) {
                $gateCheck = $this->db->prepare("SELECT id FROM gates WHERE id=? AND site_id=? AND is_active=1 AND gate_type IN ('material','mixed') LIMIT 1");
                $gateCheck->execute([$gateId,(int)$m['site_id']]);
                if (!$gateCheck->fetchColumn()) throw new InvalidArgumentException('Select an active material gate for this site.');
            }
            $driverName = $requestedDriver !== '' ? $requestedDriver : trim((string)($m['driver_name'] ?? ''));
            if (!empty($m['recipient_user_id'])) {
                if ((int)($data['acknowledged_user_id'] ?? 0) !== (int)$m['recipient_user_id']) throw new RuntimeException('The acknowledgement must be for the recorded recipient.');
                $ackName = (string)$m['recipient_name'];
            } else {
                if ($ackName === '') throw new InvalidArgumentException('Recipient acknowledgement and quantities for each item are required.');
                if (mb_strtolower($ackName) !== mb_strtolower(trim((string)$m['recipient_name']))) throw new RuntimeException('The acknowledgement name must match the recorded recipient.');
            }

            $q = $this->db->prepare('SELECT * FROM material_items WHERE movement_id=? ORDER BY id FOR UPDATE'); $q->execute([$id]); $rows = $q->fetchAll(PDO::FETCH_ASSOC); $submitted = [];
            foreach ($items as $it) { $itemId = (int)($it['material_item_id'] ?? $it['id'] ?? 0); if (!$itemId || isset($submitted[$itemId])) throw new InvalidArgumentException('Invalid or duplicate item.'); $submitted[$itemId] = $it; }
            if (count($submitted) !== count($rows)) throw new InvalidArgumentException('Provide receipt quantities for every item.');

            $tolerancePercent = defined('INWARD_OVER_RECEIPT_TOLERANCE_PERCENT') ? (float)INWARD_OVER_RECEIPT_TOLERANCE_PERCENT : 5.0;
            $isStoresOrAdmin = in_array((string)($this->actor['role'] ?? ''), ['stores', 'org_admin', 'super_admin'], true);

            $records = []; $anyReceived = false; $needsRemarks = false; $hasOverToleranceExcess = false;
            foreach ($rows as $item) {
                $itemId = (int)$item['id']; if (!isset($submitted[$itemId])) throw new InvalidArgumentException('Receipt item does not belong to this pass.'); $entry = $submitted[$itemId];
                $received = $this->quantity($entry['received_quantity'] ?? null); $damaged = $this->quantity($entry['damaged_quantity'] ?? 0); $rejected = $this->quantity($entry['rejected_quantity'] ?? 0);
                if ($damaged + $rejected > $received) throw new InvalidArgumentException('Damaged and rejected quantities cannot exceed the quantity received in this receipt.');
                $orderedQty = (float)$item['quantity'];
                $totalReceived = (float)$item['received_quantity'] + $received;
                $totalDamaged = (float)$item['damaged_quantity'] + $damaged;
                $totalRejected = (float)$item['rejected_quantity'] + $rejected;
                $balance = max(0, $orderedQty - $totalReceived);
                $excess = max(0, $totalReceived - $orderedQty);

                $toleranceLimit = $orderedQty * (1.0 + ($tolerancePercent / 100.0));
                if ($totalReceived > $toleranceLimit) {
                    if (!$isStoresOrAdmin) {
                        throw new RuntimeException("Total received quantity for '{$item['item_description']}' ({$totalReceived} {$item['unit']}) exceeds ordered quantity ({$orderedQty} {$item['unit']}) plus {$tolerancePercent}% tolerance. Only Stores or an administrator may accept excess above tolerance.");
                    }
                    if ($reason === '') {
                        throw new InvalidArgumentException("Remarks are required when accepting excess above {$tolerancePercent}% tolerance for '{$item['item_description']}'.");
                    }
                    $hasOverToleranceExcess = true;
                }

                $condition = trim((string)($entry['item_condition'] ?? ''));
                if ($condition !== '' && !in_array($condition, ['New', 'Good', 'Needs repair', 'Scrap'], true)) throw new InvalidArgumentException('Invalid item condition.');
                $anyReceived = $anyReceived || $received > 0;
                $needsRemarks = $needsRemarks || $excess > 0 || $damaged > 0 || $rejected > 0;
                $records[] = ['item'=>$item,'received'=>$received,'damaged'=>$damaged,'rejected'=>$rejected,'total_received'=>$totalReceived,'total_damaged'=>$totalDamaged,'total_rejected'=>$totalRejected,'balance'=>$balance,'excess'=>$excess,'condition'=>$condition];
            }
            if (!$anyReceived) throw new InvalidArgumentException('At least one item must have a received quantity greater than zero.');
            if ($needsRemarks && $reason === '') throw new InvalidArgumentException('Remarks are required for excess, damaged or rejected goods.');

            $next = $this->db->prepare('SELECT COALESCE(MAX(receipt_no),0)+1 FROM material_receipt_entries WHERE movement_id=?'); $next->execute([$id]); $receiptNo = (int)$next->fetchColumn();
            $ins = $this->db->prepare('INSERT INTO material_receipt_entries (movement_id,material_item_id,receipt_no,received_quantity,damaged_quantity,rejected_quantity,item_condition,acknowledged_name,remarks,received_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $upd = $this->db->prepare('UPDATE material_items SET received_quantity=?,damaged_quantity=?,rejected_quantity=?,shortage_quantity=?,excess_quantity=?,item_condition=COALESCE(?,item_condition) WHERE id=? AND movement_id=?');
            $detail = []; $hasShortage = false; $hasDamage = false; $hasRejected = false; $hasExcess = false;
            foreach ($records as $rec) {
                $item = $rec['item']; $itemId = (int)$item['id'];
                $ins->execute([$id,$itemId,$receiptNo,$rec['received'],$rec['damaged'],$rec['rejected'],$rec['condition'] !== '' ? $rec['condition'] : null,$ackName,$reason !== '' ? $reason : null,$this->actor['id'] ?? null]);
                $upd->execute([$rec['total_received'],$rec['total_damaged'],$rec['total_rejected'],$rec['balance'],$rec['excess'],$rec['condition'] !== '' ? $rec['condition'] : null,$itemId,$id]);
                $detail[] = $item['item_description'].': received '.$rec['received'].' (total '.$rec['total_received'].' of '.$item['quantity'].'), damage '.$rec['damaged'].', rejected '.$rec['rejected'].', excess '.$rec['excess'].', balance '.$rec['balance'];
                $hasShortage = $hasShortage || $rec['balance'] > 0; $hasDamage = $hasDamage || $rec['total_damaged'] > 0; $hasRejected = $hasRejected || $rec['total_rejected'] > 0; $hasExcess = $hasExcess || $rec['excess'] > 0;
            }
            $status = $hasShortage ? 'Partially received' : ($hasDamage ? 'Received – damage' : ($hasRejected ? 'Received – rejected' : ($hasExcess ? 'Received – excess' : 'Received')));
            $newPassStatus = $status === 'Partially received' ? 'Active' : 'Used';

            if ($vehicleNumber !== '') {
                $vehicleUpsert = $this->db->prepare("INSERT INTO vehicles (registration_number,vehicle_type,driver_name) VALUES (?,'Other',?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");
                $vehicleUpsert->execute([$vehicleNumber,$driverName !== '' ? $driverName : null]);
                $vehicleQuery = $this->db->prepare('SELECT id,permit_status FROM vehicles WHERE registration_number=? LIMIT 1');
                $vehicleQuery->execute([$vehicleNumber]);
                $vehicle = $vehicleQuery->fetch(PDO::FETCH_ASSOC);
                if (!$vehicle) throw new RuntimeException('Could not register the inward vehicle.');
                $permitStatus = (string)($vehicle['permit_status'] ?? 'Valid');
                $log = $this->db->prepare('INSERT INTO vehicle_logs (vehicle_id,site_id,gate_id,linked_ref,entry_time,exit_time,guard_user_id) VALUES (?,?,?,?,NOW(),NULL,?)');
                $log->execute([(int)$vehicle['id'],(int)$m['site_id'],(int)$gateId,$m['pass_code'],$this->actor['id'] ?? null]);
            }
            $this->db->prepare('UPDATE material_movements SET status=?,pass_status=?,received_at=NOW(),received_by=?,acknowledged_at=NOW(),gate_id=COALESCE(?,gate_id),vehicle_number=COALESCE(?,vehicle_number),driver_name=COALESCE(?,driver_name),updated_at=NOW() WHERE id=?')->execute([$status,$newPassStatus,$this->actor['id'] ?? null,$gateId,$vehicleNumber !== '' ? $vehicleNumber : null,$driverName !== '' ? $driverName : null,$id]);

            // Gate event log
            $this->db->prepare("INSERT INTO material_gate_events (movement_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks) VALUES (?, 'Receive', ?, ?, ?, ?, ?, ?)")->execute([
                $id,
                $gateId,
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'Guard',
                $vehicleNumber !== '' ? $vehicleNumber : null,
                $driverName !== '' ? $driverName : null,
                $reason !== '' ? $reason : null,
            ]);

            $action = $status === 'Partially received' ? 'Partial receipt' : 'Received'; $detailText = implode('; ', $detail);
            $ackNote = 'Acknowledged for ' . $m['recipient_name'] . ' by ' . ($this->actor['name'] ?? 'System');
            $historyReason = trim($reason . ($reason !== '' ? '; ' : '') . $ackNote);
            if ($permitStatus !== '' && $permitStatus !== 'Valid') $historyReason = trim($historyReason . '; Vehicle permit ' . $permitStatus);
            if ($permitStatus !== '' && $permitStatus !== 'Valid') $this->audit('Vehicle permit flagged',$m['pass_code'],'Vehicle permit ' . $permitStatus . ' for ' . $vehicleNumber . '.');

            if ($hasOverToleranceExcess) {
                $this->history($id, 'Excess accepted', $detailText, 'Over-tolerance excess accepted: ' . $reason);
                $this->audit('Excess accepted', $m['pass_code'], 'Over-tolerance excess accepted: ' . $reason);
            }

            $this->history($id,$action,$detailText,$historyReason);
            $this->audit($action,$m['pass_code'],$status.'. '.($status === 'Partially received' ? 'Balance is pending. ' : '').$reason.' '.$ackNote.' '.$detailText);
            $this->db->commit();
        } catch (Exception $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        if (!empty($m['requester_user_id'])) notify((int)$m['requester_user_id'],'Material receipt updated','Inward pass '.$m['pass_code'].' is now '.$status.($status === 'Partially received' ? '; the balance is pending.' : '.').($reason !== '' ? ' '.$reason : ''),page_url('material-inward','add',['id'=>$m['pass_code'],'mode'=>'view']));
        if (!empty($m['recipient_user_id']) && (int)$m['recipient_user_id'] !== (int)($this->actor['id'] ?? 0)) notify((int)$m['recipient_user_id'],'Material receipt updated','Inward pass '.$m['pass_code'].' is now '.$status.($status === 'Partially received' ? '; the balance is pending.' : '.'),page_url('material-inward','add',['id'=>$m['pass_code'],'mode'=>'view']));
        return ['success'=>true,'message'=>'Material receipt recorded.' . ($permitStatus !== '' && $permitStatus !== 'Valid' ? ' Vehicle permit ' . $permitStatus . ' flagged.' : ''),'data'=>['pass_code'=>$m['pass_code'],'status'=>$status]];
    }

    private function closeShort(array $data): array
    {
        $id = (int)($data['id'] ?? 0); $reason = trim((string)($data['reason'] ?? ''));
        if (!$id || $reason === '') throw new InvalidArgumentException('Pass ID and shortage closure reason are required.');
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='inward' FOR UPDATE"); $q->execute([$id,$this->siteId]); $movement = $q->fetch(PDO::FETCH_ASSOC);
            if (!$movement || $movement['status'] !== 'Partially received') throw new RuntimeException('Only a partially received inward pass can be closed with shortage.');
            $q = $this->db->prepare('SELECT item_description,shortage_quantity,damaged_quantity,rejected_quantity,excess_quantity FROM material_items WHERE movement_id=? ORDER BY id FOR UPDATE'); $q->execute([$id]); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $balances = []; $damage = false; $rejected = false; $excess = false;
            foreach ($rows as $row) { if ((float)$row['shortage_quantity'] > 0) $balances[] = $row['item_description'].': '.$row['shortage_quantity'].' outstanding'; $damage = $damage || (float)$row['damaged_quantity'] > 0; $rejected = $rejected || (float)$row['rejected_quantity'] > 0; $excess = $excess || (float)$row['excess_quantity'] > 0; }
            $status = $damage ? 'Received – damage' : ($rejected ? 'Received – rejected' : (!empty($balances) ? 'Received – shortage' : ($excess ? 'Received – excess' : 'Received')));
            $detail = implode('; ',$balances);
            $this->db->prepare("UPDATE material_movements SET status=?, pass_status='Used', updated_at=NOW() WHERE id=?")->execute([$status,$id]);
            $this->history($id,'Closed with shortage',$detail,$reason); $this->audit('Closed with shortage',$movement['pass_code'],$reason.($detail !== '' ? ' '.$detail : '')); $this->db->commit();
        } catch (Exception $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
        if (!empty($movement['requester_user_id'])) notify((int)$movement['requester_user_id'],'Inward pass closed with shortage','Inward pass '.$movement['pass_code'].' was closed with status '.$status.'. '.$reason,page_url('material-inward','add',['id'=>$movement['pass_code'],'mode'=>'view']));
        return ['success'=>true,'message'=>'Inward pass closed with shortage.','data'=>['pass_code'=>$movement['pass_code'],'status'=>$status]];
    }
    private function quantity($value): float { $n=filter_var($value,FILTER_VALIDATE_FLOAT); if($n===false||$n<0)throw new InvalidArgumentException('Quantities must be zero or greater.'); return (float)$n; }
    private function summary(array $items): string { return implode('; ',array_map(fn($i)=>$i['item_description'].': '.$i['quantity'].' '.($i['unit']??'nos'),$items)); }
    private function history(int $id,string $action,?string $detail,?string $reason): void { $q=$this->db->prepare('INSERT INTO material_history (movement_id,action,actor_id,actor_name,quantity_detail,reason) VALUES (?,?,?,?,?,?)');$q->execute([$id,$action,$this->actor['id']??null,$this->actor['name']??'System',$detail,$reason]); }
    private function audit(string $action,string $ref,?string $reason): void { $q=$this->db->prepare('INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason,ip_address,user_agent,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())');$q->execute([$this->actor['id']??null,$this->actor['name']??'System',$this->actor['role']??'user',$action,$ref,$reason,$_SERVER['REMOTE_ADDR']??'127.0.0.1',$_SERVER['HTTP_USER_AGENT']??'API']); }
}

$api=new MaterialInwardApi(get_db());
if(realpath(__FILE__)===realpath($_SERVER['SCRIPT_FILENAME']??'')||defined('API_ROUTER')){if(!headers_sent())header('Content-Type: application/json; charset=utf-8');$raw=file_get_contents('php://input');$json=json_decode($raw,true)?:[];$data=array_merge($_GET,$json,$_POST);echo json_encode($api->handle((string)($data['action']??'list'),$data),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}

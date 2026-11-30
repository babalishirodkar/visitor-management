<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) session_start();

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class MaterialOutwardApi
{
    private PDO $db;
    private array $actor;
    private int $siteId;
    private array $uploadedPaths = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->actor = get_current_actor($db);
        $siteName = trim((string)($_SESSION['site'] ?? ''));
        $stmt = $db->prepare('SELECT id FROM sites WHERE site_name = ? LIMIT 1');
        $stmt->execute([$siteName]);
        $this->siteId = (int)($stmt->fetchColumn() ?: ($this->actor['site_id'] ?? 1));
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        $permission = match ($action) {
            'list', 'get', 'options', 'gate_lookup', 'gate_awaiting' => 'view',
            'create', 'release' => 'create',
            'update' => 'edit',
            'cancel', 'revoke' => 'cancel',
            default => null,
        };
        if ($action === 'release' && !in_array((string)($this->actor['role'] ?? ''), ['security', 'stores', 'org_admin', 'super_admin'], true)) return ['success' => false, 'message' => 'Only Security, Stores or an administrator may release outward passes.'];
        if ($action === 'revoke' && !in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) return ['success' => false, 'message' => 'Only Stores or an administrator may revoke outward passes.'];
        if ($permission && !can('outward', $permission)) {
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
                'release' => $this->release($data),
                'revoke' => $this->revoke($data),
                'gate_lookup' => $this->gateLookup($data),
                'gate_awaiting' => $this->gateAwaiting(),
                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->removeUploadedFiles();
            error_log('MaterialOutwardApi::handle error: ' . $e->getMessage());
            return ['success' => false, 'message' => ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? $e->getMessage() : 'The material outward request could not be completed.'];
        }
    }

    private function listing(): array
    {
        $stmt = $this->db->prepare("SELECT m.id, m.pass_code, m.site_id, m.dept_id, m.vendor_supplier_name AS material_type,
                m.dest_or_source_address AS destination, m.reference_doc, m.linked_order_ref, m.kind,
                m.expected_return_date, m.return_owner, m.status, m.pass_status, m.valid_until, m.vehicle_number, m.released_at,
                u.name AS requester, d.dept_name,
                COALESCE(item_summary.items, '') AS items
            FROM material_movements m
            LEFT JOIN users u ON u.id = m.requester_user_id
            LEFT JOIN departments d ON d.id = m.dept_id
            LEFT JOIN (SELECT movement_id, GROUP_CONCAT(CONCAT(item_description, ' (', quantity, ' ', unit, ')') ORDER BY id SEPARATOR ', ') AS items FROM material_items GROUP BY movement_id) item_summary ON item_summary.movement_id = m.id
            WHERE m.movement_type = 'outward' AND m.site_id = ?
            ORDER BY m.created_at DESC");
        $stmt->execute([$this->siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) $row['expected_return_display'] = format_date($row['expected_return_date'] ?? null, '—', 'd M');
        unset($row);
        $counts = $this->db->prepare("SELECT
            SUM(status = 'Released' AND DATE(released_at) = CURDATE()) AS released_today,
            SUM(status = 'Pending approval') AS awaiting_approval
            FROM material_movements WHERE movement_type = 'outward' AND site_id = ?");
        $counts->execute([$this->siteId]);
        $stats = $counts->fetch(PDO::FETCH_ASSOC) ?: [];
        $returnable = $this->db->prepare("SELECT COUNT(DISTINCT m.id) FROM material_movements m JOIN material_returns r ON r.movement_id = m.id WHERE m.site_id = ? AND m.movement_type = 'outward' AND r.state IN ('Open', 'Partial')");
        $returnable->execute([$this->siteId]);
        $stats['returnable_out'] = (int)$returnable->fetchColumn();
        $overdue = $this->db->prepare("SELECT COUNT(*) FROM material_returns r JOIN material_movements m ON m.id = r.movement_id WHERE m.site_id = ? AND r.state IN ('Open', 'Partial') AND r.due_date < CURDATE()");
        $overdue->execute([$this->siteId]);
        $stats['overdue'] = (int)$overdue->fetchColumn();
        foreach (['released_today', 'awaiting_approval', 'returnable_out'] as $key) $stats[$key] = (int)($stats[$key] ?? 0);
        return ['success' => true, 'data' => $rows, 'stats' => $stats];
    }

    private function getMovement(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $ref = trim((string)($data['pass_code'] ?? $data['ref'] ?? ''));
        $stmt = $this->db->prepare("SELECT m.*, u.name AS requester, d.dept_name, s.site_name, g.gate_name
            FROM material_movements m LEFT JOIN users u ON u.id = m.requester_user_id
            LEFT JOIN departments d ON d.id = m.dept_id LEFT JOIN sites s ON s.id = m.site_id
            LEFT JOIN gates g ON g.id = m.gate_id
            WHERE m.movement_type = 'outward' AND m.site_id = ? AND (m.id = ? OR m.pass_code = ?) LIMIT 1");
        $stmt->execute([$this->siteId, $id, $ref]);
        $movement = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$movement) return ['success' => false, 'message' => 'Material outward pass not found.'];
        $items = $this->db->prepare('SELECT id, item_description, quantity, released_quantity, returned_quantity, unit, serial_number, item_condition FROM material_items WHERE movement_id = ? ORDER BY id');
        $items->execute([(int)$movement['id']]);
        $documents = $this->db->prepare('SELECT id, file_url, doc_type, created_at FROM material_documents WHERE movement_id = ? ORDER BY id DESC');
        $documents->execute([(int)$movement['id']]);
        $history = $this->db->prepare('SELECT action, actor_name, quantity_detail, reason, created_at FROM material_history WHERE movement_id = ? ORDER BY id DESC');
        $history->execute([(int)$movement['id']]);
        $gates = $this->db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') ORDER BY gate_name");
        $gates->execute([(int)$movement['site_id']]);
        $events = $this->db->prepare('SELECT event_type, gate_id, guard_user_id, guard_name, vehicle_number, driver_name, remarks, created_at FROM material_gate_events WHERE movement_id = ? ORDER BY id DESC');
        $events->execute([(int)$movement['id']]);
        return ['success' => true, 'data' => ['movement' => $movement, 'items' => $items->fetchAll(PDO::FETCH_ASSOC), 'documents' => $documents->fetchAll(PDO::FETCH_ASSOC), 'history' => $history->fetchAll(PDO::FETCH_ASSOC), 'gate_events' => $events->fetchAll(PDO::FETCH_ASSOC), 'gates' => $gates->fetchAll(PDO::FETCH_ASSOC)]];
    }

    private function create(array $data): array
    {
        $values = $this->validatedMovement($data);
        $items = $this->readItems($data);
        if (!$items) return ['success' => false, 'message' => 'At least one material item is required.'];
        $this->db->beginTransaction();
        try {
            $passCode = $this->nextPassCode();
            $insert = $this->db->prepare("INSERT INTO material_movements
                (movement_type, pass_code, site_id, dept_id, requester_user_id, vendor_supplier_name, dest_or_source_address,
                 reference_doc, linked_order_ref, kind, expected_return_date, return_owner, vehicle_number, status, created_by)
                VALUES ('outward', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending approval', ?)");
            $insert->execute([$passCode, $values['site_id'], $values['dept_id'], $this->actor['id'], $values['material_type'], $values['destination'], $values['reference_doc'], $values['linked_order_ref'], $values['kind'], $values['expected_return_date'], $values['return_owner'], $values['vehicle_number'], $this->actor['id']]);
            $movementId = (int)$this->db->lastInsertId();
            $this->replaceItems($movementId, $items);
            $this->saveDocuments($movementId);
            require_once __DIR__ . '/approvals.php';
        $route = (new ApprovalsApi($this->db))->routeRequest([
                'entity_type' => 'material_movements',
                'entity_id' => $movementId,
                'request_type' => 'Material outward',
                'site_id' => $values['site_id'],
                'dept_id' => $values['dept_id'],
                'purpose' => $values['reason'],
                'requester_user_id' => (int)$this->actor['id'],
                'entity_ref' => $passCode,
                'subject' => 'Material outward ' . $passCode . ': ' . $values['material_type'] . ' to ' . $values['destination'],
            ]);
            if (empty($route['success'])) throw new RuntimeException('Approval routing failed.');
            $status = 'Pending approval';
            $workflowCheck = $this->db->prepare("SELECT COUNT(*) FROM approval_workflows WHERE request_type = 'Material outward' AND is_active = 1 AND (site_id IS NULL OR site_id = ?)");
            $workflowCheck->execute([$values['site_id']]);
            if (!(int)$workflowCheck->fetchColumn()) {
                $status = 'Approved';
                $this->db->prepare("UPDATE material_movements SET status='Approved', pass_status='Active', valid_until=DATE_ADD(CURDATE(), INTERVAL ? DAY) WHERE id=?")->execute([(int)MATERIAL_OUT_PASS_VALID_DAYS, $movementId]);
            }
            $this->history($movementId, 'Created', $this->itemsSummary($items), $values['reason']);
            $this->audit('Created', $passCode, $values['reason']);
            $this->db->commit();
            $this->uploadedPaths = [];
            return ['success' => true, 'message' => $status === 'Approved' ? 'Outward pass approved.' : 'Outward pass submitted for approval.', 'data' => ['id' => $movementId, 'pass_code' => $passCode, 'status' => $status]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->removeUploadedFiles();
            throw $e;
        }
    }

    private function update(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            $ref = trim((string)($data['pass_code'] ?? $data['ref'] ?? ''));
            $find = $this->db->prepare("SELECT id FROM material_movements WHERE pass_code = ? AND site_id = ? AND movement_type = 'outward' LIMIT 1");
            $find->execute([$ref, $this->siteId]);
            $id = (int)($find->fetchColumn() ?: 0);
        }
        $values = $this->validatedMovement($data);
        $items = $this->readItems($data);
        if (!$items) return ['success' => false, 'message' => 'At least one material item is required.'];
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT * FROM material_movements WHERE id = ? AND movement_type = 'outward' AND site_id = ? FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $movement = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$movement || !in_array($movement['status'], ['Pending approval', 'Approved'], true)) throw new RuntimeException('Only a pending or approved outward pass can be updated.');
            $oldStmt = $this->db->prepare('SELECT item_description, quantity, unit, serial_number, item_condition FROM material_items WHERE movement_id = ? ORDER BY id');
            $oldStmt->execute([$id]); $oldItems = $oldStmt->fetchAll(PDO::FETCH_ASSOC);
            $newItems = array_map(static fn($item) => ['item_description'=>$item['item_description'],'quantity'=>(float)$item['quantity'],'unit'=>$item['unit'],'serial_number'=>$item['serial_number'],'item_condition'=>$item['item_condition']], $items);
            $oldItems = array_map(static fn($item) => ['item_description'=>$item['item_description'],'quantity'=>(float)$item['quantity'],'unit'=>$item['unit'],'serial_number'=>$item['serial_number'],'item_condition'=>$item['item_condition']], $oldItems);
            $reasonStmt = $this->db->prepare("SELECT reason FROM material_history WHERE movement_id=? AND action IN ('Created','Updated','Reapproval requested') ORDER BY id DESC LIMIT 1");
            $reasonStmt->execute([$id]); $oldReason = (string)($reasonStmt->fetchColumn() ?: '');
            $hasNewDocuments = false;
            if (!empty($_FILES['documents']['name'])) {
                $docNames = is_array($_FILES['documents']['name']) ? $_FILES['documents']['name'] : [$_FILES['documents']['name']];
                foreach ($docNames as $docName) if (trim((string)$docName) !== '') { $hasNewDocuments = true; break; }
            }
            $removeDocumentIds = $data['remove_document_ids'] ?? [];
            if (is_string($removeDocumentIds)) $removeDocumentIds = json_decode($removeDocumentIds, true) ?: [];
            if (!is_array($removeDocumentIds)) $removeDocumentIds = [];
            $documentChanged = $hasNewDocuments || !empty($removeDocumentIds);
            $changed = (int)$movement['site_id'] !== $values['site_id'] || (int)$movement['dept_id'] !== (int)$values['dept_id']
                || $movement['vendor_supplier_name'] !== $values['material_type'] || $movement['dest_or_source_address'] !== $values['destination']
                || ($movement['reference_doc'] ?? null) !== $values['reference_doc'] || ($movement['linked_order_ref'] ?? null) !== $values['linked_order_ref']
                || $movement['kind'] !== $values['kind'] || ($movement['expected_return_date'] ?? null) !== $values['expected_return_date']
                || ($movement['return_owner'] ?? null) !== $values['return_owner'] || ($movement['vehicle_number'] ?? null) !== $values['vehicle_number']
                || $oldReason !== $values['reason'] || $oldItems !== $newItems || $documentChanged;
            $reapproval = $movement['status'] === 'Approved' && $changed;
            $newStatus = $reapproval ? 'Pending approval' : $movement['status'];
            $update = $this->db->prepare('UPDATE material_movements SET site_id = ?, dept_id = ?, vendor_supplier_name = ?, dest_or_source_address = ?, reference_doc = ?, linked_order_ref = ?, kind = ?, expected_return_date = ?, return_owner = ?, vehicle_number = ?, status = ?, pass_status = ?, valid_until = ?, updated_at = NOW() WHERE id = ?');
            $update->execute([$values['site_id'], $values['dept_id'], $values['material_type'], $values['destination'], $values['reference_doc'], $values['linked_order_ref'], $values['kind'], $values['expected_return_date'], $values['return_owner'], $values['vehicle_number'], $newStatus, $reapproval ? 'Not issued' : ($movement['pass_status'] ?? 'Not issued'), $reapproval ? null : ($movement['valid_until'] ?? null), $id]);
            $this->db->prepare('DELETE FROM material_items WHERE movement_id = ?')->execute([$id]);
            $this->replaceItems($id, $items);
            foreach ($removeDocumentIds as $documentId) {
                $doc = $this->db->prepare('SELECT file_url FROM material_documents WHERE id = ? AND movement_id = ? FOR UPDATE');
                $doc->execute([(int)$documentId, $id]);
                $fileUrl = $doc->fetchColumn();
                if ($fileUrl) {
                    $this->db->prepare('DELETE FROM material_documents WHERE id = ? AND movement_id = ?')->execute([(int)$documentId, $id]);
                    $filePath = BASE_PATH . '/' . ltrim((string)$fileUrl, '/');
                    if (is_file($filePath)) @unlink($filePath);
                }
            }
            $this->saveDocuments($id);
            if ($reapproval) {
                require_once __DIR__ . '/approvals.php';
                $route = (new ApprovalsApi($this->db))->routeRequest(['entity_type'=>'material_movements','entity_id'=>$id,'request_type'=>'Material outward','site_id'=>$values['site_id'],'dept_id'=>$values['dept_id'],'purpose'=>$values['reason'],'requester_user_id'=>(int)$movement['requester_user_id'],'entity_ref'=>$movement['pass_code'],'subject'=>'Material outward '.$movement['pass_code'].' changed and requires re-approval']);
                if (empty($route['success'])) throw new RuntimeException('Could not restart outward approval.');
            }
            $this->history($id, $reapproval ? 'Reapproval requested' : 'Updated', $this->itemsSummary($items), $values['reason']);
            $this->audit($reapproval ? 'Reapproval requested' : 'Updated', $movement['pass_code'], $values['reason']);
            $this->db->commit();
            $this->uploadedPaths = [];
            return ['success' => true, 'message' => $reapproval ? 'Outward pass changed and resubmitted for approval.' : 'Outward pass updated.', 'data' => ['id' => $id, 'pass_code' => $movement['pass_code']]];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            $this->removeUploadedFiles();
            throw $e;
        }
    }

    private function cancel(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        if ($id <= 0 || $reason === '') return ['success' => false, 'message' => 'Pass ID and cancellation reason are required.'];
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT * FROM material_movements WHERE id = ? AND movement_type = 'outward' AND site_id = ? FOR UPDATE");
            $stmt->execute([$id, $this->siteId]);
            $movement = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$movement || in_array($movement['status'], ['Released', 'Cancelled'], true)) throw new RuntimeException('This outward pass cannot be cancelled.');
            $this->db->prepare("UPDATE material_movements SET status = 'Cancelled', pass_status = 'Cancelled', updated_at = NOW() WHERE id = ?")->execute([$id]);
            $this->db->prepare("UPDATE approvals SET status = 'Rejected', comments = ?, action_taken_at = NOW() WHERE entity_type = 'material_movements' AND entity_id = ? AND status IN ('Pending approval', 'Info requested')")->execute([$reason, $id]);
            $this->history($id, 'Cancelled', null, $reason);
            $this->audit('Cancelled', $movement['pass_code'], $reason);
            $this->db->commit();
            return ['success' => true, 'message' => 'Outward pass cancelled.'];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function release(array $data): array
    {
        $id=(int)($data['id']??0); $vehicle=strtoupper(preg_replace('/\s+/', ' ', trim((string)($data['vehicle_number']??''))));
        $driverName=trim((string)($data['driver_name']??'')); $driverPhone=trim((string)($data['driver_phone']??''));
        $gateId=(int)($data['gate_id']??0); $override=!empty($data['override']); $reason=trim((string)($data['reason']??''));
        $items=$data['items']??[]; if(is_string($items))$items=json_decode($items,true)?:[];
        if(!$id||!$gateId||$vehicle===''||!is_array($items)||!$items)throw new InvalidArgumentException('Pass, gate, vehicle and released item quantities are required.');
        if($override&&$reason==='')throw new InvalidArgumentException('An audited release override requires a reason.');
        if($override&&!in_array((string)($this->actor['role']??''),['super_admin','org_admin'],true))throw new RuntimeException('Emergency release override requires an organization administrator.');
        $this->db->beginTransaction();
        try{
            $movementStmt=$this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='outward' FOR UPDATE");$movementStmt->execute([$id,$this->siteId]);$movement=$movementStmt->fetch(PDO::FETCH_ASSOC);
            if(!$movement)throw new RuntimeException('This outward pass could not be found for this site.');
            if(($movement['pass_status']??'')==='Used')throw new RuntimeException('Pass already used.');
            if(($movement['pass_status']??'')==='Revoked')throw new RuntimeException('Pass revoked.');
            if(($movement['pass_status']??'')==='Expired'||empty($movement['valid_until'])||$movement['valid_until']<date('Y-m-d'))throw new RuntimeException('Pass expired on '.($movement['valid_until']?:'an unavailable date').'.');
            if(($movement['pass_status']??'')!=='Active')throw new RuntimeException('Pass is not active.');
            if($movement['status']!=='Approved')throw new RuntimeException('Material can only be released after final approval.');
            $sameRequester=(int)($movement['requester_user_id']??0)===(int)($this->actor['id']??0);
            if($sameRequester&&!($override&&($this->actor['role']??'')==='super_admin'))throw new RuntimeException('The requester cannot release their own pass. A super administrator override with a reason is required.');
            if($sameRequester&&$override&&($this->actor['role']??'')!=='super_admin')throw new RuntimeException('Only a super administrator may override requester segregation of duties.');
            if($movement['kind']==='Returnable'&&(empty($movement['expected_return_date'])||empty($movement['return_owner'])))throw new RuntimeException('Returnable pass is missing its due date or responsible person.');
            $gateStmt=$this->db->prepare("SELECT id FROM gates WHERE id=? AND site_id=? AND is_active=1 AND gate_type IN ('material','mixed') LIMIT 1");$gateStmt->execute([$gateId,(int)$movement['site_id']]);
            if(!$gateStmt->fetchColumn())throw new RuntimeException('Select an active material gate for this site.');
            $itemStmt=$this->db->prepare('SELECT * FROM material_items WHERE movement_id=? ORDER BY id FOR UPDATE');$itemStmt->execute([$id]);$approvedItems=$itemStmt->fetchAll(PDO::FETCH_ASSOC);$requested=[];
            foreach($items as $item){$itemId=(int)($item['material_item_id']??$item['id']??0);if($itemId<=0||isset($requested[$itemId]))throw new RuntimeException('Released item list contains an invalid or duplicate item.');$quantity=filter_var($item['quantity']??null,FILTER_VALIDATE_FLOAT);if($quantity===false||$quantity<0)throw new RuntimeException('Released quantities must be zero or greater.');$requested[$itemId]=(float)$quantity;}
            if(count($requested)!==count($approvedItems))throw new RuntimeException('Provide a released quantity for every approved item.');if(array_sum($requested)<=0)throw new RuntimeException('At least one item must have a positive released quantity.');
            $releasedParts=[];
            foreach($approvedItems as $item){$itemId=(int)$item['id'];if(!array_key_exists($itemId,$requested))throw new RuntimeException('Released item does not belong to this outward pass.');$quantity=$requested[$itemId];if($quantity>(float)$item['quantity'])throw new RuntimeException('Released quantity cannot exceed the approved quantity for '.$item['item_description'].'.');$this->db->prepare('UPDATE material_items SET released_quantity=?,returned_quantity=0 WHERE id=? AND movement_id=?')->execute([$quantity,$itemId,$id]);$releasedParts[]=$item['item_description'].': '.$quantity.' '.$item['unit'];if($movement['kind']==='Returnable'&&$quantity>0){$ret=$this->db->prepare("INSERT INTO material_returns (movement_id,material_item_id,item_name,issued_qty,returned_qty,unit,due_date,owner_user_id,owner_label,state) VALUES (?,?,?, ?,0,?,?,NULL,?,'Open')");$ret->execute([$id,$itemId,$item['item_description'],$quantity,$item['unit'],$movement['expected_return_date'],$movement['return_owner']]);}}
            $vehicleStmt=$this->db->prepare('SELECT id FROM vehicles WHERE registration_number=? FOR UPDATE');$vehicleStmt->execute([$vehicle]);$vehicleId=(int)($vehicleStmt->fetchColumn()?:0);
            if(!$vehicleId){$this->db->prepare("INSERT INTO vehicles (registration_number,vehicle_type,driver_name,driver_phone,permit_status) VALUES (?,'Other',?,?, 'Valid')")->execute([$vehicle,$driverName?:null,$driverPhone?:null]);$vehicleId=(int)$this->db->lastInsertId();}
            else $this->db->prepare("UPDATE vehicles SET driver_name=COALESCE(NULLIF(?,''),driver_name),driver_phone=COALESCE(NULLIF(?,''),driver_phone) WHERE id=?")->execute([$driverName,$driverPhone,$vehicleId]);
            $permitStmt=$this->db->prepare('SELECT permit_status FROM vehicles WHERE id=?');$permitStmt->execute([$vehicleId]);$permit=(string)$permitStmt->fetchColumn();
            $this->db->prepare('INSERT INTO vehicle_logs (vehicle_id,site_id,gate_id,linked_ref,entry_time,guard_user_id) VALUES (?,?,?,?,NOW(),?)')->execute([$vehicleId,(int)$movement['site_id'],$gateId,$movement['pass_code'],$this->actor['id']??null]);
            $this->db->prepare("UPDATE material_movements SET status='Released',pass_status='Used',vehicle_number=?,driver_name=?,driver_phone=?,gate_id=?,released_by=?,released_at=NOW(),updated_at=NOW() WHERE id=?")->execute([$vehicle,$driverName?:null,$driverPhone?:null,$gateId,$this->actor['id']??null,$id]);
            $this->db->prepare("INSERT INTO material_gate_events (movement_id,event_type,gate_id,guard_user_id,guard_name,vehicle_number,driver_name,remarks) VALUES (?,'Release',?,?,?,?,?,?)")->execute([$id,$gateId,$this->actor['id']??null,$this->actor['name']??'Security',$vehicle,$driverName?:null,$reason?:null]);
            $details=implode('; ',$releasedParts);if($override){$this->recordEmergencyOverride($movement,$reason,$details);$this->history($id,'Emergency override',$details,$reason);}
            $historyReason=$reason?:'Gate release recorded.';if(in_array($permit,['Expired','Blocked'],true))$historyReason.=' Vehicle permit '.$permit.'.';
            $this->history($id,'Released',$details,$historyReason);$this->audit('Released',$movement['pass_code'],$historyReason);if(in_array($permit,['Expired','Blocked'],true))$this->audit('Vehicle permit flagged',$movement['pass_code'],'Vehicle permit '.$permit.'.');
            $this->db->commit();if(!empty($movement['requester_user_id']))notify((int)$movement['requester_user_id'],'Material released','Outward pass '.$movement['pass_code'].' was released at the gate.',page_url('material-outward','add',['id'=>$movement['pass_code'],'mode'=>'view']));
            $message='Material release recorded.';if(in_array($permit,['Expired','Blocked'],true))$message.=' Warning: vehicle permit '.$permit.'.';return ['success'=>true,'message'=>$message,'data'=>['pass_code'=>$movement['pass_code'],'status'=>'Released','released_at'=>date('Y-m-d H:i:s'),'released_by'=>$this->actor['name']??'Guard']];
        }catch(Exception $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function revoke(array $data): array
    {
        $id=(int)($data['id']??0);$reason=trim((string)($data['reason']??''));if(!$id||$reason==='')throw new InvalidArgumentException('Pass ID and revocation reason are required.');
        $this->db->beginTransaction();try{$stmt=$this->db->prepare("SELECT * FROM material_movements WHERE id=? AND site_id=? AND movement_type='outward' FOR UPDATE");$stmt->execute([$id,$this->siteId]);$m=$stmt->fetch(PDO::FETCH_ASSOC);if(!$m||($m['pass_status']??'')!=='Active')throw new RuntimeException('Only an active outward pass can be revoked.');$this->db->prepare("UPDATE material_movements SET pass_status='Revoked',updated_at=NOW() WHERE id=?")->execute([$id]);$this->history($id,'Pass revoked',null,$reason);$this->audit('Pass revoked',$m['pass_code'],$reason);$this->db->commit();return ['success'=>true,'message'=>'Outward pass revoked.','data'=>['pass_code'=>$m['pass_code'],'pass_status'=>'Revoked']];}catch(Exception $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function gateAwaiting(): array
    {
        $stmt=$this->db->prepare("SELECT m.id,m.pass_code,m.vendor_supplier_name AS party,m.status,m.vehicle_number,m.valid_until,m.created_at FROM material_movements m WHERE m.site_id=? AND m.movement_type='outward' AND m.status='Approved' AND m.pass_status='Active' ORDER BY m.created_at ASC LIMIT 20");$stmt->execute([$this->siteId]);return ['success'=>true,'data'=>$stmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function gateLookup(array $data): array
    {
        $q=trim((string)($data['q']??''));if(preg_match('/^GD\\|OUT\\|(OUT-\\d{2}-\\d+)$/i',$q,$match))$q=$match[1];if($q==='')return ['success'=>false,'message'=>'Enter an outward pass number.','data'=>[]];
        $code=(bool)preg_match('/^OUT-\\d{2}-\\d+$/i',$q);$like='%'.$q.'%';
        $stmt=$this->db->prepare("SELECT m.*,COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS party,d.dept_name,u.name AS requester FROM material_movements m LEFT JOIN departments d ON d.id=m.dept_id LEFT JOIN users u ON u.id=m.requester_user_id WHERE m.site_id=? AND m.movement_type='outward' AND (UPPER(m.pass_code)=UPPER(?) OR (?=0 AND (m.pass_code LIKE ? OR m.linked_order_ref LIKE ? OR m.reference_doc LIKE ? OR m.party_name LIKE ? OR m.vendor_supplier_name LIKE ? OR m.vehicle_number LIKE ?))) ORDER BY m.created_at DESC LIMIT 10");$stmt->execute([$this->siteId,$q,$code?1:0,$like,$like,$like,$like,$like,$like]);$matches=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if(!$matches)return ['success'=>false,'message'=>'Outward material pass not found.','data'=>['matches'=>[]]];if(count($matches)>1&&!$code)return ['success'=>true,'data'=>['matches'=>array_map(static fn($m)=>['pass_code'=>$m['pass_code'],'party'=>$m['party'],'status'=>$m['status'],'vehicle'=>$m['vehicle_number']],$matches)]];
        $m=$matches[0];$it=$this->db->prepare('SELECT id,item_description,quantity AS ordered,released_quantity,returned_quantity,unit,GREATEST(quantity-released_quantity,0) AS balance FROM material_items WHERE movement_id=? ORDER BY id');$it->execute([(int)$m['id']]);$items=$it->fetchAll(PDO::FETCH_ASSOC);$dc=$this->db->prepare('SELECT COUNT(*) FROM material_documents WHERE movement_id=?');$dc->execute([(int)$m['id']]);$docs=(int)$dc->fetchColumn();$lc=$this->db->prepare('SELECT COUNT(*) FROM vehicle_logs WHERE linked_ref=? AND site_id=? AND exit_time IS NULL');$lc->execute([$m['pass_code'],$this->siteId]);$logs=(int)$lc->fetchColumn();$rr=$this->db->prepare("SELECT id, state, due_date, issued_qty, returned_qty, GREATEST(issued_qty - returned_qty, 0) AS return_balance FROM material_returns WHERE movement_id=? ORDER BY id DESC LIMIT 1");$rr->execute([(int)$m['id']]);$returnRecord=$rr->fetch(PDO::FETCH_ASSOC)?:null;$returnId=(int)($returnRecord['id']??0);
        $status = (string)($m['status'] ?? '');
        $passStatus = (string)($m['pass_status'] ?? 'Not issued');
        $validUntil = !empty($m['valid_until']) ? (string)$m['valid_until'] : null;
        $notExpired = !empty($validUntil) && $validUntil >= date('Y-m-d');
        $active = ($passStatus === 'Active');

        // Determine phase: 'ready', 'done', or 'blocked'
        if (in_array($status, ['Released', 'Overdue', 'Closed'], true) || $passStatus === 'Used') {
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

        // Build checks by phase
        if ($phase === 'done') {
            $apprStmt = $this->db->prepare("SELECT action_taken_at FROM approvals WHERE entity_type='material_movements' AND entity_id=? AND status='Approved' ORDER BY id DESC LIMIT 1");
            $apprStmt->execute([(int)$m['id']]);
            $approvedAt = $apprStmt->fetchColumn();
            if (!$approvedAt) {
                $histStmt = $this->db->prepare("SELECT created_at FROM material_history WHERE movement_id=? AND action IN ('Approved', 'Created and approved') ORDER BY id DESC LIMIT 1");
                $histStmt->execute([(int)$m['id']]);
                $approvedAt = $histStmt->fetchColumn();
            }
            $apprNote = $approvedAt ? ('Approved on ' . format_datetime($approvedAt)) : 'Approval complete';

            $geStmt = $this->db->prepare("SELECT e.*, g.gate_name, COALESCE(u.name, e.guard_name, 'Security') AS guard_display FROM material_gate_events e LEFT JOIN gates g ON e.gate_id = g.id LEFT JOIN users u ON e.guard_user_id = u.id WHERE e.movement_id = ? AND e.event_type = 'Release' ORDER BY e.id DESC LIMIT 1");
            $geStmt->execute([(int)$m['id']]);
            $lastEvent = $geStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lastEvent) {
                $geStmt2 = $this->db->prepare("SELECT e.*, g.gate_name, COALESCE(u.name, e.guard_name, 'Security') AS guard_display FROM material_gate_events e LEFT JOIN gates g ON e.gate_id = g.id LEFT JOIN users u ON e.guard_user_id = u.id WHERE e.movement_id = ? ORDER BY e.id DESC LIMIT 1");
                $geStmt2->execute([(int)$m['id']]);
                $lastEvent = $geStmt2->fetch(PDO::FETCH_ASSOC);
            }

            if ($lastEvent) {
                $relTime = format_datetime($lastEvent['created_at']);
                $relGuard = $lastEvent['guard_display'] ?: 'Security';
                $relGate = $lastEvent['gate_name'] ?: 'Main Gate';
            } else {
                $relTime = !empty($m['released_at']) ? format_datetime($m['released_at']) : format_datetime($m['created_at']);
                $relGuard = 'Security';
                if (!empty($m['released_by'])) {
                    $uStmt = $this->db->prepare("SELECT name FROM users WHERE id = ?");
                    $uStmt->execute([(int)$m['released_by']]);
                    $relGuard = $uStmt->fetchColumn() ?: 'Security';
                }
                $relGate = 'Main Gate';
                if (!empty($m['gate_id'])) {
                    $gStmt = $this->db->prepare("SELECT gate_name FROM gates WHERE id = ?");
                    $gStmt->execute([(int)$m['gate_id']]);
                    $relGate = $gStmt->fetchColumn() ?: 'Main Gate';
                }
            }

            $checks = [
                ['label' => 'Approved', 'ok' => true, 'note' => $apprNote],
                ['label' => 'Released at gate', 'ok' => true, 'note' => sprintf('Released at %s by %s at %s', $relTime, $relGuard, $relGate)],
                ['label' => 'Pass used', 'ok' => true, 'note' => 'Pass marked as used']
            ];
        } elseif ($phase === 'blocked') {
            $checks = [];
            if ($status === 'Pending approval') {
                $checks[] = ['label' => 'Approval pending', 'ok' => false, 'note' => 'Pass is awaiting approval.'];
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
                $checks[] = ['label' => 'Pass unusable', 'ok' => false, 'note' => 'Pass cannot be used (status: ' . $status . ', pass: ' . $passStatus . ').'];
            }
        } else {
            // ready phase: approved, active, not expired, documents, vehicle
            $isApprovedOrAfter = in_array($status, ['Approved', 'Partially received', 'Released', 'Overdue', 'Closed'], true);
            $isActiveOrUsed = in_array($passStatus, ['Active', 'Used'], true);

            $checks = [
                ['label' => 'Approval complete', 'ok' => $isApprovedOrAfter, 'note' => $isApprovedOrAfter ? 'Approval is complete.' : 'Approval not completed.'],
                ['label' => 'Pass active', 'ok' => $isActiveOrUsed, 'note' => $isActiveOrUsed ? ($passStatus === 'Used' ? 'Pass used' : 'Pass is active') : ($passStatus ?: 'Not issued')],
                ['label' => 'Not expired', 'ok' => $notExpired, 'note' => $notExpired ? ('Valid until ' . ($validUntil ?: 'today')) : ('Pass expired on ' . ($validUntil ?: 'an unknown date'))],
                ['label' => 'Supporting documents attached', 'ok' => $docs > 0, 'warning' => true, 'note' => $docs > 0 ? $docs . ' document(s)' : 'No supporting documents'],
                ['label' => 'Vehicle recorded', 'ok' => trim((string)$m['vehicle_number']) !== '', 'warning' => true, 'note' => trim((string)$m['vehicle_number']) !== '' ? $m['vehicle_number'] : 'No vehicle recorded']
            ];
        }

        $roleOk=in_array((string)($this->actor['role']??''),['security','stores','org_admin','super_admin'],true);$canRelease=$roleOk&&can('outward','release')&&$m['status']==='Approved'&&$active&&$notExpired&&((int)($m['requester_user_id']??0)!==(int)($this->actor['id']??0)||($this->actor['role']??'')==='super_admin');$canReturn=$returnId>0&&in_array($returnRecord['state']??'',['Open','Partial','Overdue'],true)&&can('returns','create');
        $gateStmt = $this->db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') ORDER BY gate_name ASC");
        $gateStmt->execute([$this->siteId]);
        $materialGates = $gateStmt->fetchAll(PDO::FETCH_ASSOC);

        $pass=['id'=>(int)$m['id'],'pass_code'=>$m['pass_code'],'status'=>$m['status'],'pass_status'=>$m['pass_status']??'Not issued','valid_until'=>$m['valid_until'],'party'=>$m['party'],'purpose'=>$m['purpose']??$m['dest_or_source_address'],'destination'=>$m['dest_or_source_address'],'vehicle_number'=>$m['vehicle_number'],'driver_name'=>$m['driver_name'],'reference_doc'=>$m['reference_doc'],'linked_order_ref'=>$m['linked_order_ref'],'recipient_display'=>$m['return_owner'],'dept_name'=>$m['dept_name'],'items'=>$items,'documents_count'=>$docs,'open_vehicle_logs'=>$logs,'return_id'=>$returnId,'return_info'=>$returnRecord,'can_release'=>$canRelease,'can_return'=>$canReturn,'checks'=>$checks,'gates'=>$materialGates,'print_count'=>(int)($m['print_count']??0),'phase'=>$phase];$pass['next_action']=$canRelease?'release':($canReturn?'return':'none');$pass['message']=$pass['next_action']==='release'?'Pass is ready for gate release.':($pass['next_action']==='return'?'Record the outstanding return.':'No outward gate action is available.');return ['success'=>true,'data'=>['pass'=>$pass,'gates'=>$materialGates,'phase'=>$phase]];
    }
    private function recordEmergencyOverride(array $movement, string $reason, string $details): void
    {
        $movementId = (int)$movement['id'];
        $stmt = $this->db->prepare("SELECT * FROM approvals WHERE entity_type='material_movements' AND entity_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $stmt->execute([$movementId]);
        $approval = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($approval) {
            $approvalId = (int)$approval['id']; $levelNo = (int)$approval['level_no'];
            $this->db->prepare("UPDATE approvals SET status='Approved',comments=?,action_taken_at=NOW(),is_override=1,ratification_due_at=DATE_ADD(NOW(),INTERVAL 24 HOUR),override_reason=? WHERE id=?")->execute([$reason,$reason,$approvalId]);
        } else {
            $code = 'OVR-' . date('y') . '-' . str_pad((string)$movementId, 6, '0', STR_PAD_LEFT);
            $insert = $this->db->prepare("INSERT INTO approvals (approval_code,request_type,entity_type,entity_id,requester_user_id,approver_user_id,assigned_to_user_id,site_id,subject,status,is_override,ratification_due_at,override_reason) VALUES (?,'Material outward','material_movements',?,?,?,?,?,?,'Approved',1,DATE_ADD(NOW(),INTERVAL 24 HOUR),?)");
            $insert->execute([$code,$movementId,$movement['requester_user_id'] ?: null,$this->actor['id'] ?? null,$this->actor['id'] ?? null,(int)$movement['site_id'],'Emergency override for '.$movement['pass_code'],$reason]);
            $approvalId = (int)$this->db->lastInsertId(); $levelNo = 1;
        }
        $history = $this->db->prepare("INSERT INTO approval_history (approval_id,entity_type,entity_id,entity_ref,level_no,actor_id,actor_name,action,comment) VALUES (?,'material_movements',?,?,?,?,?,'Emergency override',?)");
        $history->execute([$approvalId,$movementId,$movement['pass_code'],$levelNo,$this->actor['id'] ?? null,$this->actor['name'] ?? 'Admin',$reason . ' Quantity: ' . $details]);
        $audit = $this->db->prepare("INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason,ip_address,user_agent,ratification_due_at) VALUES (?,?,?,'Emergency override',?,?,?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR))");
        $audit->execute([$this->actor['id'] ?? null,$this->actor['name'] ?? 'Admin',$this->actor['role'] ?? 'org_admin',$movement['pass_code'],$reason . ' Quantity: ' . $details,$_SERVER['REMOTE_ADDR'] ?? null,$_SERVER['HTTP_USER_AGENT'] ?? null]);
    }

    private function validatedMovement(array $data): array
    {
        $materialType = trim((string)($data['material_type'] ?? $data['vendor_supplier_name'] ?? ''));
        $destination = trim((string)($data['destination'] ?? $data['dest_or_source_address'] ?? ''));
        $reason = trim((string)($data['reason'] ?? ''));
        $kind = trim((string)($data['kind'] ?? 'Non-returnable'));
        $returnDate = trim((string)($data['expected_return_date'] ?? ''));
        $owner = trim((string)($data['return_owner'] ?? $data['owner'] ?? ''));
        if ($materialType === '' || $destination === '' || $reason === '') throw new InvalidArgumentException('Material type, destination and reason are required.');
        if (!in_array($kind, ['Returnable', 'Non-returnable'], true)) throw new InvalidArgumentException('Select a valid pass kind.');
        if ($kind === 'Returnable' && ($returnDate === '' || $owner === '')) throw new InvalidArgumentException('Returnable outward passes require an expected return date and responsible person.');
        if ($kind === 'Returnable' && $returnDate !== '') {
            $parsedDate = DateTime::createFromFormat('!Y-m-d', $returnDate);
            $dateErrors = DateTime::getLastErrors();
            if (!$parsedDate || ($dateErrors && ($dateErrors['warning_count'] || $dateErrors['error_count']))) throw new InvalidArgumentException('Expected return date is invalid.');
        }
        $deptId = null;
        if (!empty($data['dept_id']) || !empty($data['department'])) {
            $deptInput = trim((string)($data['dept_id'] ?? $data['department']));
            $dept = $this->db->prepare('SELECT id FROM departments WHERE (id = ? OR dept_name = ?) AND is_active = 1 LIMIT 1');
            $dept->execute([is_numeric($deptInput) ? (int)$deptInput : 0, $deptInput]);
            $deptId = $dept->fetchColumn();
            if (!$deptId) throw new InvalidArgumentException('Select a valid department.');
            $deptId = (int)$deptId;
        }
        $siteId = $this->siteId;
        if (!empty($data['site_id']) || !empty($data['site'])) {
            $siteInput = trim((string)($data['site_id'] ?? $data['site']));
            $siteStmt = $this->db->prepare('SELECT id FROM sites WHERE is_active = 1 AND (id = ? OR site_name = ?) LIMIT 1');
            $siteStmt->execute([is_numeric($siteInput) ? (int)$siteInput : 0, $siteInput]);
            $siteId = (int)($siteStmt->fetchColumn() ?: 0);
            if (!$siteId) throw new InvalidArgumentException('Select a valid site.');
        }
        return [
            'site_id' => $siteId,
            'dept_id' => $deptId,
            'material_type' => $materialType,
            'destination' => $destination,
            'reason' => $reason,
            'kind' => $kind,
            'expected_return_date' => $kind === 'Returnable' ? ($returnDate ?: null) : null,
            'return_owner' => $kind === 'Returnable' ? ($owner ?: null) : null,
            'reference_doc' => trim((string)($data['reference_doc'] ?? $data['challan'] ?? '')) ?: null,
            'linked_order_ref' => trim((string)($data['linked_order_ref'] ?? $data['work_order'] ?? '')) ?: null,
            'vehicle_number' => trim((string)($data['vehicle_number'] ?? $data['vehicle'] ?? '')) ?: null
        ];
    }

    private function readItems(array $data): array
    {
        $items = $data['items'] ?? [];
        if (is_string($items)) $items = json_decode($items, true) ?: [];
        if (!is_array($items)) return [];
        $valid = [];
        foreach ($items as $item) {
            $description = trim((string)($item['item_description'] ?? $item['description'] ?? ''));
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($description === '' || $quantity === false || $quantity <= 0) throw new InvalidArgumentException('Each item needs a description and an approved quantity greater than zero.');
            $valid[] = [
                'item_description' => $description,
                'quantity' => (float)$quantity,
                'unit' => trim((string)($item['unit'] ?? 'nos')) ?: 'nos',
                'serial_number' => trim((string)($item['serial_number'] ?? '')) ?: null,
                'item_condition' => in_array(($item['item_condition'] ?? ''), ['New', 'Good', 'Needs repair', 'Scrap'], true) ? $item['item_condition'] : 'Good'
            ];
        }
        return $valid;
    }

    private function replaceItems(int $movementId, array $items): void
    {
        $insert = $this->db->prepare('INSERT INTO material_items (movement_id, item_description, quantity, unit, serial_number, item_condition, released_quantity, returned_quantity) VALUES (?, ?, ?, ?, ?, ?, 0, 0)');
        foreach ($items as $item) $insert->execute([$movementId, $item['item_description'], $item['quantity'], $item['unit'], $item['serial_number'], $item['item_condition']]);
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
            $directory = BASE_PATH . '/uploads/material-outward';
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create the document upload folder.');
            $protection = $directory . '/.htaccess';
            if (!file_exists($protection)) file_put_contents($protection, "Options -Indexes\n<FilesMatch \"\\.(php|php5|phtml|phar)$\">\nDeny from all\n</FilesMatch>\n");
            $safeName = 'outward_' . date('YmdHis') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            $destination = $directory . '/' . $safeName;
            if (!move_uploaded_file($tmp, $destination)) throw new RuntimeException('Could not save an uploaded document.');
            $this->uploadedPaths[] = $destination;
            $url = 'uploads/material-outward/' . $safeName;
            $insert = $this->db->prepare('INSERT INTO material_documents (movement_id, file_url, doc_type, uploaded_by) VALUES (?, ?, ?, ?)');
            $insert->execute([$movementId, $url, $mime, $this->actor['id'] ?? null]);
        }
    }

    private function options(): array
    {
        $departments = $this->db->prepare('SELECT id, dept_name FROM departments WHERE is_active = 1 AND (site_id IS NULL OR site_id = ?) ORDER BY dept_name');
        $departments->execute([$this->siteId]);
        $users = $this->db->prepare('SELECT id, name, designation, dept_id FROM users WHERE is_active = 1 AND (site_id IS NULL OR site_id = ?) ORDER BY name');
        $users->execute([$this->siteId]);
        $gates = $this->db->prepare("SELECT id, gate_name FROM gates WHERE site_id = ? AND is_active = 1 AND gate_type IN ('material', 'mixed') ORDER BY gate_name");
        $gates->execute([$this->siteId]);
        return ['success' => true, 'data' => ['departments' => $departments->fetchAll(PDO::FETCH_ASSOC), 'users' => $users->fetchAll(PDO::FETCH_ASSOC), 'gates' => $gates->fetchAll(PDO::FETCH_ASSOC)]];
    }

    private function nextPassCode(): string
    {
        $year = date('y');
        return 'OUT-' . $year . '-' . str_pad((string)next_counter($this->db, 'out_' . $year), 4, '0', STR_PAD_LEFT);
    }

    private function itemsSummary(array $items): string
    {
        return implode('; ', array_map(static fn($item) => $item['item_description'] . ': ' . $item['quantity'] . ' ' . $item['unit'], $items));
    }

    private function history(int $movementId, string $action, ?string $quantity, ?string $reason): void
    {
        $stmt = $this->db->prepare('INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$movementId, $action, $this->actor['id'] ?? null, $this->actor['name'] ?? 'System', $quantity, $reason]);
    }

    private function audit(string $action, string $ref, ?string $reason): void
    {
        $stmt = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$this->actor['id'] ?? null, $this->actor['name'] ?? 'System', $this->actor['role'] ?? 'system', $action, $ref, $reason]);
    }

    private function removeUploadedFiles(): void
    {
        foreach ($this->uploadedPaths as $path) if (is_file($path)) @unlink($path);
        $this->uploadedPaths = [];
    }
}

$api = new MaterialOutwardApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    echo json_encode($api->handle((string)($data['action'] ?? 'list'), $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

$db = get_db();
$now = time();
$reminders = 0;
$escalations = 0;
$overdueReturns = 0;
$dueReminders = 0;
$outwardExpired = 0;
$inwardExpired = 0;
$vehiclePermitsExpired = 0;

function approvalCronNotify(array $row, string $title, string $message): bool
{
    if (!empty($row['assigned_to_user_id'])) return notify((int)$row['assigned_to_user_id'], $title, $message, page_url('approvals', 'list'));
    if (empty($row['approver_role_id'])) return false;
    $db = get_db();
    $stmt = $db->prepare('SELECT id FROM users WHERE role_id = ? AND is_active = 1 AND (site_id IS NULL OR site_id = ?)');
    $stmt->execute([(int)$row['approver_role_id'], (int)$row['site_id']]);
    $sent = false;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $userId) $sent = notify((int)$userId, $title, $message, page_url('approvals', 'list')) || $sent;
    return $sent;
}

function approvalCronEntityContext(PDO $db, array $approval): array
{
    if ($approval['entity_type'] === 'appointments') {
        $stmt = $db->prepare('SELECT host_user_id, dept_id FROM appointments WHERE id = ?');
        $stmt->execute([(int)$approval['entity_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['host_id'=>(int)($row['host_user_id'] ?? 0), 'dept_id'=>(int)($row['dept_id'] ?? 0)];
    }
    if ($approval['entity_type'] === 'material_movements') {
        $stmt = $db->prepare('SELECT requester_user_id, dept_id FROM material_movements WHERE id = ?');
        $stmt->execute([(int)$approval['entity_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['host_id'=>(int)($row['requester_user_id'] ?? 0), 'dept_id'=>(int)($row['dept_id'] ?? 0)];
    }
    if ($approval['entity_type'] === 'contractor_work_orders') {
        $stmt = $db->prepare('SELECT dept_id FROM contractor_work_orders WHERE id = ?');
        $stmt->execute([(int)$approval['entity_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['host_id'=>0, 'dept_id'=>(int)($row['dept_id'] ?? 0)];
    }
    return ['host_id'=>0, 'dept_id'=>0];
}

function approvalCronResolve(PDO $db, array $level, array $approval): array
{
    $context = approvalCronEntityContext($db, $approval);
    $type = $level['approver_type'];
    if ($type === 'host') return ['user_id'=>$context['host_id'] ?: null, 'role_id'=>null];
    if ($type === 'user') return ['user_id'=>(int)$level['approver_user_id'], 'role_id'=>null];
    if ($type === 'role') return ['user_id'=>null, 'role_id'=>(int)$level['approver_role_id']];
    if ($type === 'dept_head') {
        $stmt = $db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND r.role_key='approver' AND u.dept_id=? AND (u.site_id IS NULL OR u.site_id=?) ORDER BY (u.site_id IS NOT NULL) DESC, u.id LIMIT 1");
        $stmt->execute([$context['dept_id'], (int)$approval['site_id']]);
        return ['user_id'=>(int)($stmt->fetchColumn() ?: 0) ?: null, 'role_id'=>null];
    }
    return ['user_id'=>null, 'role_id'=>null];
}

$pending = $db->query("SELECT a.*, w.reminder_hours, w.escalation_hours FROM approvals a
    LEFT JOIN approval_workflows w ON w.id=a.workflow_id
    WHERE a.status='Pending approval' AND a.workflow_id IS NOT NULL ORDER BY a.id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($pending as $approval) {
    $created = strtotime((string)$approval['created_at']) ?: $now;
    $escalationHours = (int)($approval['escalation_hours'] ?? 0);
    $reminderHours = (int)($approval['reminder_hours'] ?? 0);
    $dueStatus = (string)($approval['due_status'] ?? 'on time');
    $ageHours = ($now - $created) / 3600;

    if ($reminderHours > 0 && $ageHours >= $reminderHours && $dueStatus === 'on time') {
        $sent = approvalCronNotify($approval, 'Approval reminder', $approval['subject'] . ' is still awaiting your decision.');
        if ($sent) {
            $db->prepare("UPDATE approvals SET due_status='reminder sent' WHERE id=? AND status='Pending approval' AND due_status='on time'")->execute([(int)$approval['id']]);
            $reminders++;
            $dueStatus = 'reminder sent';
        }
    }

    if ($escalationHours <= 0 || $ageHours < $escalationHours || $dueStatus === 'escalated') continue;
    $oldLevel = (int)$approval['level_no'];
    $nextLevelNo = $oldLevel + 1;
    $levelStmt = $db->prepare('SELECT * FROM approval_workflow_levels WHERE workflow_id=? AND level_no=? LIMIT 1');
    $levelStmt->execute([(int)$approval['workflow_id'], $nextLevelNo]);
    $level = $levelStmt->fetch(PDO::FETCH_ASSOC);
    if (!$level) {
        $db->prepare("UPDATE approvals SET due_status='escalated' WHERE id=? AND status='Pending approval'")->execute([(int)$approval['id']]);
        $history = $db->prepare("INSERT INTO approval_history (approval_id,entity_type,entity_id,entity_ref,level_no,actor_id,actor_name,action,comment) VALUES (?,?,?,?,?,NULL,'Approval cron','Escalated',?)");
        $history->execute([(int)$approval['id'],$approval['entity_type'],(int)$approval['entity_id'],$approval['approval_code'],$oldLevel,'Escalation deadline passed; no next workflow level is configured.']);
        approvalCronNotify($approval, 'Approval escalated', $approval['subject'] . ' has passed its escalation deadline and has no further configured approver.');
        $escalations++;
        continue;
    }
    $next = approvalCronResolve($db, $level, $approval);
    if (empty($next['user_id']) && empty($next['role_id'])) {
        $db->prepare("UPDATE approvals SET due_status='escalated' WHERE id=? AND status='Pending approval'")->execute([(int)$approval['id']]);
        $history = $db->prepare("INSERT INTO approval_history (approval_id,entity_type,entity_id,entity_ref,level_no,actor_id,actor_name,action,comment) VALUES (?,?,?,?,?,NULL,'Approval cron','Escalated',?)");
        $history->execute([(int)$approval['id'],$approval['entity_type'],(int)$approval['entity_id'],$approval['approval_code'],$oldLevel,'Escalation deadline passed; next workflow approver could not be resolved.']);
        approvalCronNotify($approval, 'Approval escalation needs attention', $approval['subject'] . ' passed its escalation deadline, but the next approver could not be resolved.');
        $escalations++;
        continue;
    }
    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT id FROM approvals WHERE id=? AND status='Pending approval' FOR UPDATE");
        $lock->execute([(int)$approval['id']]);
        if (!$lock->fetchColumn()) { $db->rollBack(); continue; }
        $update = $db->prepare("UPDATE approvals SET level_no=?, approver_user_id=?, approver_role_id=?, assigned_to_user_id=?, level_info=?, due_status='escalated', due_at=IF(? > 0, DATE_ADD(NOW(), INTERVAL ? HOUR), NULL) WHERE id=?");
        $update->execute([$nextLevelNo,$next['user_id'],$next['role_id'],$next['user_id'],$nextLevelNo.' of '.$approval['total_levels'],$escalationHours,$escalationHours,(int)$approval['id']]);
        $history = $db->prepare("INSERT INTO approval_history (approval_id,entity_type,entity_id,entity_ref,level_no,actor_id,actor_name,action,comment) VALUES (?,?,?,?,?,NULL,'Approval cron','Escalated',?)");
        $history->execute([(int)$approval['id'],$approval['entity_type'],(int)$approval['entity_id'],$approval['approval_code'],$oldLevel,'Reassigned from level '.$oldLevel.' to level '.$nextLevelNo.' after '.$escalationHours.' hours.']);
        $db->commit();
        $approval['assigned_to_user_id']=$next['user_id']; $approval['approver_role_id']=$next['role_id']; $approval['due_status']='escalated';
        approvalCronNotify($approval, 'Approval escalated to you', $approval['subject'] . ' was reassigned to you at level ' . $nextLevelNo . '.');
        $escalations++;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Approval cron escalation failed for approval '.$approval['id'].': '.$e->getMessage());
    }
}

$dueSoon = $db->prepare("SELECT r.id,r.item_name,r.issued_qty,r.returned_qty,r.unit,r.due_date,r.owner_user_id,r.owner_label,m.pass_code
    FROM material_returns r JOIN material_movements m ON m.id=r.movement_id
    WHERE r.state IN ('Open','Partial') AND r.due_date=DATE_ADD(CURDATE(),INTERVAL 1 DAY) AND r.issued_qty>r.returned_qty");
$dueSoon->execute();
foreach ($dueSoon->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $ownerId=(int)($row['owner_user_id'] ?? 0);
    if (!$ownerId && !empty($row['owner_label'])) { $find=$db->prepare('SELECT id FROM users WHERE name=? AND is_active=1 LIMIT 1');$find->execute([$row['owner_label']]);$ownerId=(int)($find->fetchColumn()?:0); }
    if (!$ownerId) continue;
    $balance=max(0,(float)$row['issued_qty']-(float)$row['returned_qty']);
    $message=$row['pass_code'].': '.$row['item_name'].' is due on '.$row['due_date'].' ('.$balance.' '.$row['unit'].' outstanding).';
    $check=$db->prepare("SELECT id FROM notifications WHERE user_id=? AND title='Return due soon' AND message=? LIMIT 1");$check->execute([$ownerId,$message]);
    if (!$check->fetchColumn() && notify($ownerId,'Return due soon',$message,page_url('returns','list'))) $dueReminders++;
}

$overdue = $db->prepare("SELECT r.id,r.movement_id,r.item_name,r.issued_qty,r.returned_qty,r.unit,r.owner_user_id,r.owner_label,m.pass_code
    FROM material_returns r JOIN material_movements m ON m.id=r.movement_id
    WHERE r.state IN ('Open','Partial') AND r.due_date<CURDATE() AND r.issued_qty>r.returned_qty");
$overdue->execute();
foreach ($overdue->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $db->beginTransaction();
    try {
        $update=$db->prepare("UPDATE material_returns SET state='Overdue',updated_at=NOW() WHERE id=? AND state IN ('Open','Partial')");
        $update->execute([(int)$row['id']]);
        if (!$update->rowCount()) { $db->rollBack(); continue; }
        $balance=max(0,(float)$row['issued_qty']-(float)$row['returned_qty']);
        $detail=$row['item_name'].': '.$balance.' '.$row['unit'].' outstanding';
        $db->prepare("INSERT INTO material_history (movement_id,action,actor_id,actor_name,quantity_detail,reason) VALUES (?, 'Marked overdue', NULL, 'Approval cron', ?, 'Due date passed with an outstanding balance.')")->execute([(int)$row['movement_id'],$detail]);
        $db->prepare("INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason) VALUES (NULL,'Approval cron','system','Return overdue',?,?)")->execute([$row['pass_code'],$detail]);
        $db->commit();
        $ownerId=(int)($row['owner_user_id'] ?? 0);
        if (!$ownerId && !empty($row['owner_label'])) { $find=$db->prepare('SELECT id FROM users WHERE name=? AND is_active=1 LIMIT 1');$find->execute([$row['owner_label']]);$ownerId=(int)($find->fetchColumn()?:0); }
        if ($ownerId) { notify($ownerId,'Return overdue',$row['pass_code'].': '.$detail,page_url('returns','list')); $overdueReturns++; }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Approval cron return overdue update failed: '.$e->getMessage());
    }
}

$inwardReceiptReminders = 0;
$inwardReceiptEscalations = 0;
$inwardPending = $db->query("SELECT m.id,m.pass_code,m.site_id,m.status,m.requester_user_id,m.recipient_user_id,
        COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS supplier,m.created_at,m.received_at,
        CASE WHEN m.status='Partially received' THEN m.received_at ELSE COALESCE((SELECT MAX(a.action_taken_at) FROM approvals a WHERE a.entity_type='material_movements' AND a.entity_id=m.id AND a.status='Approved'),m.created_at) END AS reference_time,
        TIMESTAMPDIFF(HOUR,CASE WHEN m.status='Partially received' THEN m.received_at ELSE COALESCE((SELECT MAX(a.action_taken_at) FROM approvals a WHERE a.entity_type='material_movements' AND a.entity_id=m.id AND a.status='Approved'),m.created_at) END,NOW()) AS age_hours
    FROM material_movements m WHERE m.movement_type='inward' AND m.status IN ('Approved','Partially received')");
foreach ($inwardPending->fetchAll(PDO::FETCH_ASSOC) as $movement) {
    try {
        $ageHours=(int)($movement['age_hours']??0);
        $reminderHours=defined('INWARD_RECEIPT_REMINDER_HOURS')?(int)INWARD_RECEIPT_REMINDER_HOURS:24;
        $escalationHours=defined('INWARD_RECEIPT_ESCALATION_HOURS')?(int)INWARD_RECEIPT_ESCALATION_HOURS:72;
        if($ageHours<$reminderHours)continue;
        $days=max(1,(int)floor($ageHours/24));
        $itemQuery=$db->prepare('SELECT item_description,quantity,unit,received_quantity,shortage_quantity FROM material_items WHERE movement_id=? ORDER BY id');
        $itemQuery->execute([(int)$movement['id']]);
        $items=$itemQuery->fetchAll(PDO::FETCH_ASSOC);
        $itemSummary=implode('; ',array_map(static fn($item)=>$item['item_description'].' ('.$item['quantity'].' '.$item['unit'].')',$items));
        $balances=array_values(array_filter(array_map(static fn($item)=>((float)$item['shortage_quantity']>0)?$item['item_description'].': '.$item['shortage_quantity'].' '.$item['unit']:'',$items)));
        $refTime=(string)$movement['reference_time'];
        if($movement['status']==='Partially received'){
            $balanceText=$balances?implode('; ',$balances):'remaining balance';
            $message=$movement['pass_code'].' from '.$movement['supplier'].': '.$balanceText.'; balance pending since '.$refTime.' ('.$days.' day'.($days===1?'':'s').' ago).';
        }else{
            $message=$movement['pass_code'].' from '.$movement['supplier'].': '.($itemSummary!==''?$itemSummary:'Material'). ' approved '.$days.' day'.($days===1?'':'s').' ago and still awaiting receipt.';
        }
        $targetIds=[];
        foreach(['requester_user_id','recipient_user_id'] as $field)if(!empty($movement[$field]))$targetIds[(int)$movement[$field]]=true;
        $stores=$db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.role_key='stores' AND u.is_active=1 AND (u.site_id IS NULL OR u.site_id=?)");
        $stores->execute([(int)$movement['site_id']]);
        foreach($stores->fetchAll(PDO::FETCH_COLUMN) as $userId)$targetIds[(int)$userId]=true;
        foreach(array_keys($targetIds) as $userId){
            $duplicate=$db->prepare("SELECT id FROM notifications WHERE user_id=? AND title='Inward delivery not received' AND message=? AND DATE(sent_at)=CURDATE() LIMIT 1");
            $duplicate->execute([$userId,$message]);
            if(!$duplicate->fetchColumn()&&notify($userId,'Inward delivery not received',$message,page_url('material-inward','add',['id'=>$movement['pass_code'],'mode'=>'view'])))$inwardReceiptReminders++;
        }

        if($ageHours<$escalationHours)continue;
        $historyCheck=$db->prepare("SELECT id FROM material_history WHERE movement_id=? AND action='Receipt overdue' AND created_at>? LIMIT 1");
        $historyCheck->execute([(int)$movement['id'],$refTime]);
        $hasEscalationHistory=(bool)$historyCheck->fetchColumn();
        $escalationMessage=$movement['pass_code'].' from '.$movement['supplier'].' has remained awaiting receipt for '.$days.' day'.($days===1?'':'s').'. '.($movement['status']==='Partially received'?'Balance pending: '.(implode('; ',$balances)?:'remaining balance').'.':'Items: '.($itemSummary?:'Material').'.');
        $admins=$db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.role_key='org_admin' AND u.is_active=1 AND (u.site_id IS NULL OR u.site_id=?)");
        $admins->execute([(int)$movement['site_id']]);
        foreach($admins->fetchAll(PDO::FETCH_COLUMN) as $userId){
            $duplicate=$db->prepare("SELECT id FROM notifications WHERE user_id=? AND title='Inward delivery escalated' AND message=? AND DATE(sent_at)=CURDATE() LIMIT 1");
            $duplicate->execute([(int)$userId,$escalationMessage]);
            if(!$duplicate->fetchColumn())notify((int)$userId,'Inward delivery escalated',$escalationMessage,page_url('material-inward','add',['id'=>$movement['pass_code'],'mode'=>'view']));
        }
        if($hasEscalationHistory)continue;
        $db->beginTransaction();
        try{
            $db->prepare("INSERT INTO material_history (movement_id,action,actor_id,actor_name,quantity_detail,reason) VALUES (?, 'Receipt overdue', NULL, 'Approval cron', ?, ?)")->execute([(int)$movement['id'],implode('; ',$balances),$escalationMessage]);
            $db->prepare("INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason) VALUES (NULL,'Approval cron','system','Inward receipt overdue',?,?)")->execute([$movement['pass_code'],$escalationMessage]);
            $db->commit();
            $inwardReceiptEscalations++;
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    } catch (Throwable $e) {
        if($db->inTransaction())$db->rollBack();
    }
}

$outwardExpiring = $db->query("SELECT id, pass_code, valid_until, requester_user_id FROM material_movements WHERE movement_type = 'outward' AND status = 'Approved' AND pass_status = 'Active' AND valid_until IS NOT NULL AND valid_until < CURDATE()");
foreach ($outwardExpiring->fetchAll(PDO::FETCH_ASSOC) as $outPass) {
    $db->beginTransaction();
    try {
        $update = $db->prepare("UPDATE material_movements SET pass_status = 'Expired', updated_at = NOW() WHERE id = ? AND pass_status = 'Active'");
        $update->execute([(int)$outPass['id']]);
        if (!$update->rowCount()) { $db->rollBack(); continue; }
        $db->prepare("INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, 'Pass expired', NULL, 'Approval cron', NULL, 'Pass validity date passed without release.')")->execute([(int)$outPass['id']]);
        $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, 'Approval cron', 'system', 'Pass expired', ?, ?)")->execute([$outPass['pass_code'], 'Pass expired on ' . $outPass['valid_until']]);
        $db->commit();
        $outwardExpired++;
        if (!empty($outPass['requester_user_id'])) {
            notify((int)$outPass['requester_user_id'], 'Outward pass expired', 'Outward pass ' . $outPass['pass_code'] . ' expired on ' . $outPass['valid_until'] . '.', page_url('material-outward', 'add', ['id' => $outPass['pass_code'], 'mode' => 'view']));
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Approval cron outward pass expiry failed for ' . $outPass['pass_code'] . ': ' . $e->getMessage());
    }
}

$inwardExpiring = $db->query("SELECT id, pass_code, valid_until, requester_user_id, recipient_user_id FROM material_movements WHERE movement_type = 'inward' AND pass_status = 'Active' AND valid_until IS NOT NULL AND valid_until < CURDATE() AND status NOT IN ('Received', 'Received – shortage', 'Received – damage', 'Received – rejected', 'Received – excess', 'Closed')");
foreach ($inwardExpiring->fetchAll(PDO::FETCH_ASSOC) as $inPass) {
    $db->beginTransaction();
    try {
        $update = $db->prepare("UPDATE material_movements SET pass_status = 'Expired', updated_at = NOW() WHERE id = ? AND pass_status = 'Active'");
        $update->execute([(int)$inPass['id']]);
        if (!$update->rowCount()) { $db->rollBack(); continue; }
        $db->prepare("INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, 'Pass expired', NULL, 'Approval cron', NULL, 'Inward pass validity date passed without full receipt.')")->execute([(int)$inPass['id']]);
        $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, 'Approval cron', 'system', 'Pass expired', ?, ?)")->execute([$inPass['pass_code'], 'Inward pass expired on ' . $inPass['valid_until']]);
        $db->commit();
        $inwardExpired++;
        $targetIds = [];
        if (!empty($inPass['requester_user_id'])) $targetIds[(int)$inPass['requester_user_id']] = true;
        if (!empty($inPass['recipient_user_id'])) $targetIds[(int)$inPass['recipient_user_id']] = true;
        foreach (array_keys($targetIds) as $targetUserId) {
            notify($targetUserId, 'Inward pass expired', 'Inward pass ' . $inPass['pass_code'] . ' expired on ' . $inPass['valid_until'] . '.', page_url('material-inward', 'add', ['id' => $inPass['pass_code'], 'mode' => 'view']));
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Approval cron inward pass expiry failed for ' . $inPass['pass_code'] . ': ' . $e->getMessage());
    }
}

// Expire vehicle permits where permit_valid_until < today and permit_status = 'Valid'
$expiredVehicles = $db->query("SELECT v.id, v.registration_number, v.permit_valid_until,
    (SELECT vl.site_id FROM vehicle_logs vl WHERE vl.vehicle_id = v.id ORDER BY vl.id DESC LIMIT 1) AS last_site_id
    FROM vehicles v 
    WHERE v.permit_valid_until IS NOT NULL 
      AND v.permit_valid_until < CURDATE() 
      AND v.permit_status = 'Valid'");
foreach ($expiredVehicles->fetchAll(PDO::FETCH_ASSOC) as $veh) {
    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE vehicles SET permit_status = 'Expired', updated_at = NOW() WHERE id = ? AND permit_status = 'Valid'");
        $up->execute([(int)$veh['id']]);
        if (!$up->rowCount()) { $db->rollBack(); continue; }
        
        $reason = "Vehicle permit expired on {$veh['permit_valid_until']}";
        $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, 'Approval cron', 'system', 'Permit expired', ?, ?)")
           ->execute([$veh['registration_number'], $reason]);
        $db->commit();
        $vehiclePermitsExpired++;

        // Notify the site's security users
        $siteId = (int)($veh['last_site_id'] ?? 0);
        $secUsersStmt = $db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.role_key IN ('security', 'org_admin') AND u.is_active = 1 AND (u.site_id IS NULL OR ? = 0 OR u.site_id = ?)");
        $secUsersStmt->execute([$siteId, $siteId]);
        foreach ($secUsersStmt->fetchAll(PDO::FETCH_COLUMN) as $uId) {
            notify((int)$uId, 'Vehicle permit expired', "Vehicle {$veh['registration_number']} permit expired on {$veh['permit_valid_until']}.", page_url('vehicles', 'list'));
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Approval cron vehicle permit expiry failed for ' . $veh['registration_number'] . ': ' . $e->getMessage());
    }
}

// ------------------------------------------------------------------------
// CONTRACTOR & TEMPORARY WORKFORCE CRON STEPS
// ------------------------------------------------------------------------
$contractorCardsExpired = 0;
$contractorWorkOrdersClosed = 0;
$contractorExpiryReminders = 0;

// 1. Cards: Active and valid_until < today -> Expired
$expCards = $db->query("SELECT c.id, c.card_no, c.valid_until, w.worker_name, wo.site_id 
    FROM contractor_worker_cards c
    JOIN contractor_workers w ON c.worker_id = w.id
    JOIN contractor_work_orders wo ON c.work_order_id = wo.id
    WHERE c.status = 'Active' AND c.valid_until < CURDATE()");
foreach ($expCards->fetchAll(PDO::FETCH_ASSOC) as $card) {
    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE contractor_worker_cards SET status = 'Expired' WHERE id = ? AND status = 'Active'");
        $up->execute([(int)$card['id']]);
        if (!$up->rowCount()) { $db->rollBack(); continue; }

        $reason = "Worker card {$card['card_no']} expired on {$card['valid_until']}";
        $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, 'Approval cron', 'system', 'Card expired', ?, ?)")
           ->execute([$card['card_no'], $reason]);
        $db->commit();
        $contractorCardsExpired++;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log("Approval cron contractor card expiry failed for {$card['card_no']}: " . $e->getMessage());
    }
}

// 2. Work orders: Authorised and valid_to < today -> Closed
$expWo = $db->query("SELECT id, work_order_no, valid_to, contractor_id, site_id FROM contractor_work_orders WHERE status = 'Authorised' AND valid_to < CURDATE()");
foreach ($expWo->fetchAll(PDO::FETCH_ASSOC) as $wo) {
    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE contractor_work_orders SET status = 'Closed' WHERE id = ? AND status = 'Authorised'");
        $up->execute([(int)$wo['id']]);
        if (!$up->rowCount()) { $db->rollBack(); continue; }

        $reason = "Work order {$wo['work_order_no']} expired on {$wo['valid_to']}";
        $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (NULL, 'Approval cron', 'system', 'Work order closed', ?, ?)")
           ->execute([$wo['work_order_no'], $reason]);
        $db->commit();
        $contractorWorkOrdersClosed++;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log("Approval cron work order closure failed for {$wo['work_order_no']}: " . $e->getMessage());
    }
}

// 3. Reminders at 30, 15 and 7 days before expiry of contractor documents, work orders and worker medicals
// Helper for notifying contractor_mgr and stores of the site with daily duplicate protection
$notifyContractorStaff = function(int $siteId, string $title, string $message, string $link) use ($db, &$contractorExpiryReminders): void {
    $stmtUsers = $db->prepare("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id 
        WHERE r.role_key IN ('contractor_mgr', 'stores') AND u.is_active = 1 AND (u.site_id IS NULL OR ? = 0 OR u.site_id = ?)");
    $stmtUsers->execute([$siteId, $siteId]);
    $userIds = $stmtUsers->fetchAll(PDO::FETCH_COLUMN);

    foreach ($userIds as $uId) {
        $dup = $db->prepare("SELECT id FROM notifications WHERE user_id = ? AND title = ? AND message = ? AND DATE(sent_at) = CURDATE() LIMIT 1");
        $dup->execute([(int)$uId, $title, $message]);
        if (!$dup->fetchColumn()) {
            if (notify((int)$uId, $title, $message, $link)) {
                $contractorExpiryReminders++;
            }
        }
    }
};

$reminderDays = [30, 15, 7];
foreach ($reminderDays as $days) {
    // a. Contractor Documents expiring in exactly $days days
    $docsStmt = $db->prepare("SELECT cd.*, c.company_name, COALESCE(wo.site_id, 0) AS site_id 
        FROM contractor_documents cd
        JOIN contractors c ON cd.contractor_id = c.id
        LEFT JOIN contractor_work_orders wo ON cd.work_order_id = wo.id
        WHERE cd.valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY)");
    $docsStmt->execute([$days]);
    foreach ($docsStmt->fetchAll(PDO::FETCH_ASSOC) as $doc) {
        $title = "Contractor document expiring in {$days} days";
        $msg = "Document '{$doc['doc_type']}' for contractor '{$doc['company_name']}' expires on {$doc['valid_until']}.";
        $link = page_url('contractors', 'add', ['type' => 'company', 'id' => (int)$doc['contractor_id'], 'mode' => 'view']);
        $notifyContractorStaff((int)$doc['site_id'], $title, $msg, $link);
    }

    // b. Work Orders expiring in exactly $days days
    $woStmt = $db->prepare("SELECT wo.*, c.company_name 
        FROM contractor_work_orders wo
        JOIN contractors c ON wo.contractor_id = c.id
        WHERE wo.status IN ('Authorised', 'Draft', 'Pending authorisation') AND wo.valid_to = DATE_ADD(CURDATE(), INTERVAL ? DAY)");
    $woStmt->execute([$days]);
    foreach ($woStmt->fetchAll(PDO::FETCH_ASSOC) as $wo) {
        $title = "Work order expiring in {$days} days";
        $msg = "Work order {$wo['work_order_no']} ({$wo['company_name']}) expires on {$wo['valid_to']}.";
        $link = page_url('contractors', 'add', ['type' => 'company', 'id' => (int)$wo['contractor_id'], 'mode' => 'view']);
        $notifyContractorStaff((int)$wo['site_id'], $title, $msg, $link);
    }

    // c. Worker Medicals expiring in exactly $days days
    $medStmt = $db->prepare("SELECT w.*, c.company_name, COALESCE(wo.site_id, 0) AS site_id 
        FROM contractor_workers w
        JOIN contractors c ON w.contractor_id = c.id
        LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
        WHERE w.medical_valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY)");
    $medStmt->execute([$days]);
    foreach ($medStmt->fetchAll(PDO::FETCH_ASSOC) as $worker) {
        $title = "Worker medical expiring in {$days} days";
        $msg = "Worker {$worker['worker_name']} ({$worker['company_name']}) medical fitness certificate expires on {$worker['medical_valid_until']}.";
        $link = page_url('contractors', 'add', ['type' => 'worker', 'id' => (int)$worker['id'], 'mode' => 'view']);
        $notifyContractorStaff((int)$worker['site_id'], $title, $msg, $link);
    }
}

echo "Approval reminders: {$reminders}; escalations: {$escalations}; returns due reminders: {$dueReminders}; returns overdue: {$overdueReturns}; inward receipt reminders: {$inwardReceiptReminders}; inward escalations: {$inwardReceiptEscalations}; outward expired: {$outwardExpired}; inward expired: {$inwardExpired}; vehicle permits expired: {$vehiclePermitsExpired}; contractor cards expired: {$contractorCardsExpired}; contractor work orders closed: {$contractorWorkOrdersClosed}; contractor expiry reminders: {$contractorExpiryReminders}.\n";

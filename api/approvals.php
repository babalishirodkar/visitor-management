<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class ApprovalsApi
{
    private PDO $db;
    private array $currentUser;
    private array $actor;
    private int $currentSiteId;
    private string $currentSiteName;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);

        global $SITES;
        $this->currentSiteName = $_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant');
        $stmt = $this->db->prepare("SELECT id FROM sites WHERE site_name = ? LIMIT 1");
        $stmt->execute([$this->currentSiteName]);
        $this->currentSiteId = (int)($stmt->fetchColumn() ?: 1);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();

        $perm = match ($action) {
            'list', 'get_approvals', 'history', 'get_history', 'count', 'get_count' => 'view',
            'list_delegates' => 'view',
            'set_delegate' => 'approve',
            'revoke_delegate' => 'edit',
            'decision', 'record_decision' => null,
            default                       => null,
        };

        if ($perm !== null && !can('approvals', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            if (in_array($action, ['workflows', 'save_workflow', 'toggle_workflow'], true) && !in_array((string)($this->actor['role'] ?? ''), ['org_admin', 'super_admin'], true)) {
                return ['success' => false, 'message' => 'Only organization administrators can manage approval workflows.'];
            }
            return match ($action) {
                'list', 'get_approvals'        => $this->getPendingApprovals($data),
                'decision', 'record_decision'  => $this->recordDecision($data),
                'provide_info'                => $this->provideInfo($data),
                'workflows'                    => $this->getWorkflows(),
                'save_workflow'               => $this->saveWorkflow($data),
                'toggle_workflow'             => $this->toggleWorkflow($data),
                'timeline'                    => $this->getRequestTimeline($data),
                'set_delegate'                => $this->setDelegate($data),
                'list_delegates'              => $this->listDelegates(),
                'revoke_delegate'             => $this->revokeDelegate($data),
                'history', 'get_history'       => $this->getDecisionHistory(),
                'count', 'get_count'           => $this->getPendingCount(),
                default                        => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("ApprovalsApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    public function routeRequest(array $request): array
    {
        $entityType = (string)$request['entity_type'];
        $entityId = (int)$request['entity_id'];
        $requestType = (string)$request['request_type'];
        $siteId = (int)$request['site_id'];
        $deptId = !empty($request['dept_id']) ? (int)$request['dept_id'] : null;
        $categoryId = !empty($request['category']) ? (int)$request['category'] : null;
        $purpose = (string)($request['purpose'] ?? '');
        $hostId = (int)($request['host_user_id'] ?? 0);
        $requesterId = !empty($request['requester_user_id']) ? (int)$request['requester_user_id'] : null;
        if ($entityType === 'appointments' && (!$hostId || !$requesterId)) {
            $entityStmt = $this->db->prepare('SELECT host_user_id, created_by FROM appointments WHERE id = ?');
            $entityStmt->execute([$entityId]);
            $entity = $entityStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $hostId = $hostId ?: (int)($entity['host_user_id'] ?? 0);
            $requesterId = $requesterId ?: (!empty($entity['created_by']) ? (int)$entity['created_by'] : null);
        }
        $allowedTypes = ['Visitor', 'Material inward', 'Material outward', 'Contractor', 'Walk-in'];
        if (!in_array($requestType, $allowedTypes, true)) throw new InvalidArgumentException('Unsupported approval request type.');

        $stmt = $this->db->prepare("SELECT w.* FROM approval_workflows w
            WHERE w.is_active = 1 AND w.request_type = ? AND (w.site_id IS NULL OR w.site_id = ?)
              AND (w.dept_id IS NULL OR w.dept_id = ?) AND (w.category_id IS NULL OR w.category_id = ?)
              AND (w.purpose_keyword IS NULL OR w.purpose_keyword = '' OR LOWER(?) LIKE CONCAT('%', LOWER(w.purpose_keyword), '%'))
            ORDER BY w.priority DESC, (w.site_id IS NOT NULL) DESC, (w.dept_id IS NOT NULL) DESC,
                     (w.category_id IS NOT NULL) DESC, (w.purpose_keyword IS NOT NULL AND w.purpose_keyword <> '') DESC, w.id DESC LIMIT 1");
        $stmt->execute([$requestType, $siteId, $deptId, $categoryId, $purpose]);
        $workflow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $levels = [];
        if ($workflow) {
            $stmtLevels = $this->db->prepare('SELECT * FROM approval_workflow_levels WHERE workflow_id = ? ORDER BY level_no');
            $stmtLevels->execute([(int)$workflow['id']]);
            $levels = $stmtLevels->fetchAll(PDO::FETCH_ASSOC);
            if (!$levels || !array_filter($levels, static fn($level) => (int)$level['level_no'] === 1)) $workflow = null;
        }
        if (!$workflow) {
            $workflowId = null;
            $totalLevels = 1;
            $levelNo = 1;
            $approver = ['user_id' => $hostId ?: null, 'role_id' => null];
            $dueHours = null;
        } else {
            $workflowId = (int)$workflow['id'];
            $totalLevels = max(1, (int)$workflow['total_levels']);
            $first = array_values(array_filter($levels, static fn($level) => (int)$level['level_no'] === 1))[0];
            $levelNo = 1;
            $approver = $this->resolveWorkflowApprover($first, $hostId, $siteId, $deptId);
            $dueHours = $workflow['escalation_hours'] ? (int)$workflow['escalation_hours'] : null;
        }
        $year = date('y');
        $lastCode = $this->db->query("SELECT approval_code FROM approvals WHERE approval_code LIKE 'APPR-%' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $sequence = ($lastCode && preg_match('/APPR-\\d{2}-(\\d+)/', $lastCode, $match)) ? (int)$match[1] + 1 : 1;
        $code = 'APPR-' . $year . '-' . str_pad((string)$sequence, 4, '0', STR_PAD_LEFT);
        $levelInfo = $levelNo . ' of ' . $totalLevels;
        $dueAt = $dueHours ? date('Y-m-d H:i:s', time() + ($dueHours * 3600)) : null;
        $insert = $this->db->prepare("INSERT INTO approvals
            (approval_code, request_type, entity_type, entity_id, requester_user_id, approver_user_id, approver_role_id,
             assigned_to_user_id, site_id, level_no, total_levels, workflow_id, due_at, level_info, subject, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending approval')");
        $insert->execute([$code, $requestType, $entityType, $entityId, $requesterId,
            $approver['user_id'], $approver['role_id'], $approver['user_id'], $siteId, $levelNo, $totalLevels,
            $workflowId, $dueAt, $levelInfo, (string)($request['subject'] ?? "{$requestType} request {$entityId}")]);
        $approvalId = (int)$this->db->lastInsertId();
        $history = $this->db->prepare('INSERT INTO approval_history (approval_id, entity_type, entity_id, entity_ref, level_no, actor_id, actor_name, action, comment) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $history->execute([$approvalId, $entityType, $entityId, (string)($request['entity_ref'] ?? $code), $levelNo,
            $requesterId, (string)($this->actor['name'] ?? 'Requester'), 'Submitted', null]);
        $this->notifyApprovalAssignee($approver, $siteId, (string)($request['subject'] ?? "{$requestType} request"), (string)($request['entity_ref'] ?? $code));
        return ['success' => true, 'approval_id' => $approvalId, 'approval_code' => $code];
    }

    private function notifyApprovalAssignee(array $approver, int $siteId, string $subject, string $ref): void
    {
        $link = match (true) {
            str_starts_with($ref, 'OUT-') => page_url('material-outward', 'add', ['id' => $ref, 'mode' => 'view']),
            str_starts_with($ref, 'IN-') => page_url('material-inward', 'add', ['id' => $ref, 'mode' => 'view']),
            str_starts_with($ref, 'APT-'), str_starts_with($ref, 'WLK-') => page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']),
            default => page_url('approvals', 'list'),
        };
        if (!empty($approver['user_id'])) {
            notify((int)$approver['user_id'], 'Approval assigned', $subject, $link);
            return;
        }
        if (!empty($approver['role_id'])) {
            $stmt = $this->db->prepare('SELECT id FROM users WHERE role_id = ? AND is_active = 1 AND (site_id IS NULL OR site_id = ?)');
            $stmt->execute([(int)$approver['role_id'], $siteId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $userId) notify((int)$userId, 'Approval assigned', $subject, $link);
        }
    }

    private function provideInfo(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ''));
        $response = trim((string)($data['response'] ?? $data['comment'] ?? ''));
        if ($ref === '' || $response === '') return ['success' => false, 'message' => 'Request reference and information response are required.'];
        $stmt = $this->db->prepare("SELECT appr.*, a.appointment_ref FROM approvals appr
            LEFT JOIN appointments a ON appr.entity_type = 'appointments' AND appr.entity_id = a.id
            WHERE (a.appointment_ref = ? OR appr.approval_code = ? OR appr.id = ?)
              AND appr.status = 'Info requested' ORDER BY appr.level_no DESC, appr.id DESC LIMIT 1");
        $stmt->execute([$ref, $ref, is_numeric($ref) ? (int)$ref : 0]);
        $approval = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$approval) return ['success' => false, 'message' => 'No request awaiting information was found.'];
        $actorId = (int)($this->actor['id'] ?? 0);
        if (!$actorId || $actorId !== (int)$approval['requester_user_id']) {
            return ['success' => false, 'message' => 'Only the requester can provide information for this request.'];
        }
        $transition = validate_status_transition('Info requested', 'Pending approval', 'approvals');
        if (!$transition['valid']) return ['success' => false, 'message' => $transition['message']];
        $levelNo = (int)$approval['level_no'];
        $entityRef = $approval['appointment_ref'] ?: $approval['approval_code'];
        $this->db->beginTransaction();
        try {
            $update = $this->db->prepare("UPDATE approvals SET status = 'Pending approval', comments = ?, action_taken_at = NULL WHERE id = ? AND status = 'Info requested'");
            $update->execute([$response, (int)$approval['id']]);
            if ($approval['entity_type'] === 'appointments') {
                $entityTransition = validate_status_transition('Info requested', 'Pending approval', 'approvals');
                if (!$entityTransition['valid']) throw new RuntimeException($entityTransition['message']);
                $updateEntity = $this->db->prepare("UPDATE appointments SET status = 'Pending approval', updated_at = NOW() WHERE id = ?");
                $updateEntity->execute([(int)$approval['entity_id']]);
            }
            $history = $this->db->prepare("INSERT INTO approval_history (approval_id, entity_type, entity_id, entity_ref, level_no, actor_id, actor_name, action, comment) VALUES (?, ?, ?, ?, ?, ?, ?, 'Provided info', ?)");
            $history->execute([(int)$approval['id'], $approval['entity_type'], (int)$approval['entity_id'], $entityRef, $levelNo, $actorId, (string)($this->actor['name'] ?? 'Requester'), $response]);
            $audit = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
            $audit->execute([$actorId, (string)($this->actor['name'] ?? 'Requester'), (string)($this->actor['role'] ?? 'requester'), 'Info provided', $entityRef, $response]);
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        $this->notifyApprovalAssignee(['user_id' => $approval['assigned_to_user_id'] ?: $approval['approver_user_id'], 'role_id' => $approval['approver_role_id']], (int)$approval['site_id'], 'Information provided for ' . $entityRef, $entityRef);
        return ['success' => true, 'message' => 'Information provided. The request is back with the same approver.', 'data' => ['ref' => $entityRef, 'status' => 'Pending approval', 'level' => $levelNo, 'time' => format_time(time())]];
    }

    private function getWorkflows(): array
    {
        $rows = $this->db->query('SELECT * FROM approval_workflows ORDER BY priority DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
        $levels = $this->db->query('SELECT * FROM approval_workflow_levels ORDER BY workflow_id, level_no')->fetchAll(PDO::FETCH_ASSOC);
        $byWorkflow = [];
        foreach ($levels as $level) $byWorkflow[(int)$level['workflow_id']][] = $level;
        foreach ($rows as &$row) $row['levels'] = $byWorkflow[(int)$row['id']] ?? [];
        unset($row);
        return ['success' => true, 'data' => $rows];
    }

    private function saveWorkflow(array $data): array
    {
        $workflowId = (int)($data['workflow_id'] ?? $data['id'] ?? 0);
        $requestType = trim((string)($data['request_type'] ?? ''));
        $allowedTypes = ['Visitor', 'Material inward', 'Material outward', 'Contractor', 'Walk-in'];
        if (!in_array($requestType, $allowedTypes, true)) return ['success' => false, 'message' => 'Choose a valid request type.'];
        $levels = $data['levels'] ?? [];
        if (is_string($levels)) $levels = json_decode($levels, true) ?: [];
        if (!is_array($levels) || !$levels) return ['success' => false, 'message' => 'Add at least one approval level.'];
        $allowedApprovers = ['host', 'dept_head', 'role', 'user'];
        foreach ($levels as $i => $level) {
            if (!in_array($level['approver_type'] ?? '', $allowedApprovers, true)) return ['success' => false, 'message' => 'Each level needs a valid approver type.'];
            $levels[$i]['level_no'] = $i + 1;
        }
        $siteId = !empty($data['site_id']) ? (int)$data['site_id'] : null;
        $deptId = !empty($data['dept_id']) ? (int)$data['dept_id'] : null;
        $categoryId = !empty($data['category_id']) ? (int)$data['category_id'] : null;
        $purposeKeyword = trim((string)($data['purpose_keyword'] ?? '')) ?: null;
        $priority = (int)($data['priority'] ?? 0);
        $reminderHours = !empty($data['reminder_hours']) ? (int)$data['reminder_hours'] : null;
        $escalationHours = !empty($data['escalation_hours']) ? (int)$data['escalation_hours'] : null;
        $this->db->beginTransaction();
        try {
            if ($workflowId) {
                $update = $this->db->prepare('UPDATE approval_workflows SET request_type = ?, site_id = ?, category_id = ?, dept_id = ?, purpose_keyword = ?, priority = ?, total_levels = ?, reminder_hours = ?, escalation_hours = ? WHERE id = ?');
                $update->execute([$requestType, $siteId, $categoryId, $deptId, $purposeKeyword, $priority, count($levels), $reminderHours, $escalationHours, $workflowId]);
                if ($update->rowCount() === 0) {
                    $check = $this->db->prepare('SELECT id FROM approval_workflows WHERE id = ?');
                    $check->execute([$workflowId]);
                    if (!$check->fetchColumn()) throw new RuntimeException('Workflow rule not found.');
                }
                $this->db->prepare('DELETE FROM approval_workflow_levels WHERE workflow_id = ?')->execute([$workflowId]);
            } else {
                $insert = $this->db->prepare('INSERT INTO approval_workflows (request_type, site_id, category_id, dept_id, purpose_keyword, priority, total_levels, reminder_hours, escalation_hours, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)');
                $insert->execute([$requestType, $siteId, $categoryId, $deptId, $purposeKeyword, $priority, count($levels), $reminderHours, $escalationHours]);
                $workflowId = (int)$this->db->lastInsertId();
            }
            $insertLevel = $this->db->prepare('INSERT INTO approval_workflow_levels (workflow_id, level_no, approver_type, approver_role_id, approver_user_id) VALUES (?, ?, ?, ?, ?)');
            foreach ($levels as $level) {
                $type = $level['approver_type'];
                $roleId = $type === 'role' && !empty($level['approver_role_id']) ? (int)$level['approver_role_id'] : null;
                $userId = $type === 'user' && !empty($level['approver_user_id']) ? (int)$level['approver_user_id'] : null;
                if (($type === 'role' && !$roleId) || ($type === 'user' && !$userId)) throw new RuntimeException('Select a role or user for every configured level.');
                $insertLevel->execute([$workflowId, (int)$level['level_no'], $type, $roleId, $userId]);
            }
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
        return ['success' => true, 'message' => 'Workflow rule saved.', 'data' => ['workflow_id' => $workflowId]];
    }

    private function toggleWorkflow(array $data): array
    {
        $workflowId = (int)($data['workflow_id'] ?? $data['id'] ?? 0);
        if (!$workflowId) return ['success' => false, 'message' => 'Workflow ID is required.'];
        $active = !empty($data['is_active']) ? 1 : 0;
        $stmt = $this->db->prepare('UPDATE approval_workflows SET is_active = ? WHERE id = ?');
        $stmt->execute([$active, $workflowId]);
        if ($stmt->rowCount() === 0) {
            $check = $this->db->prepare('SELECT id FROM approval_workflows WHERE id = ?');
            $check->execute([$workflowId]);
            if (!$check->fetchColumn()) return ['success' => false, 'message' => 'Workflow rule not found.'];
        }
        return ['success' => true, 'message' => $active ? 'Workflow rule activated.' : 'Workflow rule deactivated.'];
    }

    private function setDelegate(array $data): array
    {
        $delegateId = (int)($data['delegate_id'] ?? 0);
        $from = trim((string)($data['valid_from'] ?? ''));
        $to = trim((string)($data['valid_to'] ?? ''));
        $ownerId = (int)($this->actor['id'] ?? 0);
        $validFrom = DateTime::createFromFormat('!Y-m-d', $from);
        $fromErrors = DateTime::getLastErrors();
        $validTo = DateTime::createFromFormat('!Y-m-d', $to);
        $toErrors = DateTime::getLastErrors();
        if (!$ownerId || !$delegateId || $delegateId === $ownerId || !$validFrom || !$validTo || ($fromErrors && ($fromErrors['warning_count'] || $fromErrors['error_count'])) || ($toErrors && ($toErrors['warning_count'] || $toErrors['error_count'])) || $to < $from) return ['success' => false, 'message' => 'Choose another user and a valid delegation date range.'];
        $user = $this->db->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
        $user->execute([$delegateId]);
        if (!$user->fetchColumn()) return ['success' => false, 'message' => 'The selected delegate is not an active user.'];
        $stmt = $this->db->prepare('INSERT INTO approval_delegations (delegator_id, delegate_id, valid_from, valid_to, is_active) VALUES (?, ?, ?, ?, 1)');
        $stmt->execute([$ownerId, $delegateId, $from, $to]);
        return ['success' => true, 'message' => 'Delegate saved.', 'data' => ['id' => (int)$this->db->lastInsertId()]];
    }

    private function listDelegates(): array
    {
        $ownerId = (int)($this->actor['id'] ?? 0);
        $stmt = $this->db->prepare('SELECT d.id, d.delegate_id, u.name AS delegate_name, d.valid_from, d.valid_to, d.is_active FROM approval_delegations d JOIN users u ON u.id = d.delegate_id WHERE d.delegator_id = ? ORDER BY d.is_active DESC, d.valid_from DESC, d.id DESC');
        $stmt->execute([$ownerId]);
        $delegates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $users = $this->db->prepare('SELECT id, name FROM users WHERE is_active = 1 AND id <> ? ORDER BY name');
        $users->execute([$ownerId]);
        return ['success' => true, 'data' => $delegates, 'users' => $users->fetchAll(PDO::FETCH_ASSOC)];
    }

    private function revokeDelegate(array $data): array
    {
        $id = (int)($data['id'] ?? $data['delegation_id'] ?? 0);
        if (!$id) return ['success' => false, 'message' => 'Delegation ID is required.'];
        $stmt = $this->db->prepare('UPDATE approval_delegations SET is_active = 0 WHERE id = ? AND delegator_id = ? AND is_active = 1');
        $stmt->execute([$id, (int)($this->actor['id'] ?? 0)]);
        return $stmt->rowCount() ? ['success' => true, 'message' => 'Delegation revoked.'] : ['success' => false, 'message' => 'Active delegation not found.'];
    }

    private function activeDelegation(int $delegatorId, int $delegateId): ?array
    {
        if (!$delegatorId || !$delegateId) return null;
        $stmt = $this->db->prepare('SELECT d.id, d.delegator_id, u.name AS delegator_name FROM approval_delegations d JOIN users u ON u.id = d.delegator_id WHERE d.delegator_id = ? AND d.delegate_id = ? AND d.is_active = 1 AND CURDATE() BETWEEN d.valid_from AND d.valid_to ORDER BY d.id DESC LIMIT 1');
        $stmt->execute([$delegatorId, $delegateId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function delegationForApproval(array $approval, int $delegateId): ?array
    {
        $delegatorId = (int)($approval['assigned_to_user_id'] ?: $approval['approver_user_id'] ?: 0);
        if ($delegatorId) return $this->activeDelegation($delegatorId, $delegateId);
        if (empty($approval['approver_role_id'])) return null;
        $stmt = $this->db->prepare('SELECT d.id, d.delegator_id, u.name AS delegator_name FROM approval_delegations d JOIN users u ON u.id=d.delegator_id WHERE d.delegate_id=? AND u.role_id=? AND (u.site_id IS NULL OR u.site_id=?) AND d.is_active=1 AND CURDATE() BETWEEN d.valid_from AND d.valid_to ORDER BY d.id DESC LIMIT 1');
        $stmt->execute([$delegateId,(int)$approval['approver_role_id'],(int)$approval['site_id']]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function isRoleAssignee(array $approval, int $userId): bool
    {
        if (empty($approval['approver_role_id']) || !$userId) return false;
        $stmt = $this->db->prepare('SELECT id FROM users WHERE id=? AND role_id=? AND is_active=1 AND (site_id IS NULL OR site_id=?) LIMIT 1');
        $stmt->execute([$userId,(int)$approval['approver_role_id'],(int)$approval['site_id']]);
        return (bool)$stmt->fetchColumn();
    }

    private function getRequestTimeline(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ''));
        if ($ref === '') return ['success' => false, 'message' => 'Request reference is required.'];
        $entity = null;
        $appointment = $this->db->prepare('SELECT id, appointment_ref AS entity_ref FROM appointments WHERE appointment_ref = ? LIMIT 1');
        $appointment->execute([$ref]);
        if ($row = $appointment->fetch(PDO::FETCH_ASSOC)) $entity = ['entity_type' => 'appointments', 'entity_id' => (int)$row['id'], 'entity_ref' => $row['entity_ref']];
        if (!$entity) {
            $approval = $this->db->prepare('SELECT entity_type, entity_id, approval_code FROM approvals WHERE approval_code = ? OR id = ? ORDER BY id DESC LIMIT 1');
            $approval->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
            if ($row = $approval->fetch(PDO::FETCH_ASSOC)) $entity = ['entity_type' => $row['entity_type'], 'entity_id' => (int)$row['entity_id'], 'entity_ref' => $row['approval_code']];
        }
        if (!$entity) return ['success' => false, 'message' => 'Request not found.'];
        if (!can('approvals', 'view')) {
            $access = $this->db->prepare('SELECT requester_user_id, assigned_to_user_id FROM approvals WHERE entity_type = ? AND entity_id = ?');
            $access->execute([$entity['entity_type'], $entity['entity_id']]);
            $allowed = false;
            foreach ($access->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((int)$row['requester_user_id'] === (int)($this->actor['id'] ?? 0) || (int)$row['assigned_to_user_id'] === (int)($this->actor['id'] ?? 0)) $allowed = true;
            }
            if (!$allowed) return ['success' => false, 'message' => 'You do not have access to this request timeline.'];
        }
        $stmt = $this->db->prepare('SELECT level_no, actor_name, action, comment, created_at FROM approval_history WHERE entity_type = ? AND entity_id = ? ORDER BY created_at, id');
        $stmt->execute([$entity['entity_type'], $entity['entity_id']]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = ['level' => (int)$row['level_no'], 'actor' => $row['actor_name'], 'action' => $row['action'], 'comment' => $row['comment'] ?: '', 'time' => format_datetime($row['created_at'])];
        }
        return ['success' => true, 'data' => ['ref' => $entity['entity_ref'], 'timeline' => $items]];
    }

    private function resolveWorkflowApprover(array $level, int $hostId, int $siteId, ?int $deptId): array
    {
        $type = $level['approver_type'];
        if ($type === 'host') return ['user_id' => $hostId ?: null, 'role_id' => null];
        if ($type === 'user') return ['user_id' => (int)$level['approver_user_id'], 'role_id' => null];
        $roleId = $type === 'role' ? (int)$level['approver_role_id'] : 0;
        if ($type === 'dept_head') {
            $stmtRole = $this->db->query("SELECT id FROM roles WHERE role_key IN ('dept_head', 'department_head') ORDER BY id LIMIT 1");
            $roleId = (int)($stmtRole->fetchColumn() ?: 0);
        }
        $stmtUser = $this->db->prepare('SELECT id FROM users WHERE is_active = 1 AND role_id = ? AND (site_id IS NULL OR site_id = ?) AND (? IS NULL OR dept_id = ?) ORDER BY id LIMIT 1');
        $stmtUser->execute([$roleId, $siteId, $deptId, $deptId]);
        $userId = $stmtUser->fetchColumn();
        return ['user_id' => $userId ? (int)$userId : ($hostId ?: null), 'role_id' => $userId ? null : ($roleId ?: null)];
    }

    /**
     * Get all pending approval requests (appointments, walk-ins, and other modules)
     */
    private function getPendingApprovals(array $data): array
    {
        $typeFilter = trim((string)($data['type'] ?? ''));
        $delegateActorId = (int)($this->actor['id'] ?? 0);

        // 1. Fetch pending visits from appointments table
        $sql = "SELECT 
                    a.id AS appointment_id,
                    a.appointment_ref,
                    a.is_walkin,
                    a.scheduled_date,
                    a.start_time,
                    a.purpose,
                    a.destination,
                    a.status AS visit_status,
                    a.created_at,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    COALESCE(vc.category_name, 'Visitor') AS visitor_category,
                    u_host.name AS host_name,
                    u_creator.name AS creator_name,
                    s.site_name,
                    d.dept_name,
                    appr.id AS approval_id,
                    appr.approval_code,
                    appr.level_info,
                    appr.due_status,
                    appr.status AS approval_status,
                    appr.requester_user_id,
                    appr.assigned_to_user_id,
                    appr.approver_role_id,
                    appr.level_no,
                    appr.total_levels,
                    u_assignee.name AS assigned_name,
                    u_delegator.id AS delegated_from_id,
                    u_delegator.name AS delegated_from_name
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                JOIN users u_host ON a.host_user_id = u_host.id
                LEFT JOIN users u_creator ON a.created_by = u_creator.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                LEFT JOIN approvals appr ON appr.entity_type = 'appointments' AND appr.entity_id = a.id AND appr.status IN ('Pending approval', 'Info requested')
                LEFT JOIN users u_assignee ON appr.assigned_to_user_id = u_assignee.id
                LEFT JOIN approval_delegations ad ON ad.delegator_id = COALESCE(appr.assigned_to_user_id, appr.approver_user_id) AND ad.delegate_id = {$delegateActorId} AND ad.is_active = 1 AND CURDATE() BETWEEN ad.valid_from AND ad.valid_to
                LEFT JOIN users u_delegator ON u_delegator.id = ad.delegator_id
                WHERE a.status IN ('Pending approval', 'Info requested')
                ORDER BY a.created_at DESC";

        $stmt = $this->db->query($sql);
        $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        $now = time();

        foreach ($appointments as $row) {
            $type = (int)$row['is_walkin'] === 1 ? 'Walk-in' : 'Appointment';

            // Filter if requested
            if ($typeFilter !== '' && strtolower($typeFilter) !== 'all types' && strtolower($typeFilter) !== strtolower($type)) {
                continue;
            }

            $createdTs = strtotime($row['created_at']) ?: $now;
            $diffMins = max(1, (int)round(($now - $createdTs) / 60));
            if ($diffMins < 60) {
                $age = "{$diffMins} min";
            } elseif ($diffMins < 1440) {
                $h = floor($diffMins / 60);
                $m = $diffMins % 60;
                $age = $m > 0 ? "{$h} h {$m} min" : "{$h} h";
            } else {
                $days = floor($diffMins / 1440);
                $age = $days === 1 ? "1 day" : "{$days} days";
            }

            // Due status calculation if not explicitly set
            $due = $row['due_status'] ?: 'on time';
            if ($row['due_status'] === null || $row['due_status'] === 'on time') {
                if ($type === 'Walk-in' && $diffMins > 20) {
                    $due = 'escalated';
                } elseif ($type === 'Visitor' && $diffMins > 1440) {
                    $due = 'escalated';
                }
            }

            $requester = $row['creator_name'] ?: ($type === 'Walk-in' ? 'Security Gate' : $row['host_name']);
            $subject = $row['visitor_name'] . ($row['visitor_company'] ? ' (' . $row['visitor_company'] . ')' : '') . ' – ' . $row['purpose'];

            $results[] = [
                'id'            => (int)($row['approval_id'] ?: $row['appointment_id']),
                'appr_code'     => $row['approval_code'] ?: ('APPR-' . substr($row['appointment_ref'], 4)),
                'ref'           => $row['appointment_ref'],
                'entity_type'   => 'appointments',
                'entity_ref'    => $row['appointment_ref'],
                'type'          => $type,
                'subject'       => $subject,
                'requester'     => $requester,
                'site'          => $row['site_name'] ?: $this->currentSiteName,
                'level'         => $row['level_info'] ?: '1 of 1',
                'level_no'      => (int)($row['level_no'] ?: 1),
                'total_levels'  => (int)($row['total_levels'] ?: 1),
                'waiting_on'    => !empty($row['delegated_from_name']) ? 'You on behalf of ' . $row['delegated_from_name'] : ($row['assigned_name'] ?: 'Host approver'),
                'is_delegated_to_me' => !empty($row['delegated_from_id']),
                'can_provide_info' => (int)($row['requester_user_id'] ?? 0) === (int)($this->actor['id'] ?? 0) && $row['approval_status'] === 'Info requested',
                'age'           => $age,
                'due'           => $due,
                'status'        => $row['visit_status'],
                'visitor'       => $row['visitor_name'],
                'company'       => $row['visitor_company'],
                'host'          => $row['host_name'],
                'destination'   => $row['destination'],
                'created_at'    => $row['created_at'],
                'appointment_id'=> (int)$row['appointment_id'],
            ];
        }

        // 2. Also fetch any pending non-appointment requests from approvals table (Material, Contractor)
        $sqlOther = "SELECT 
                        appr.*,
                        s.site_name,
                        u_req.name AS requester_name,
                        u_assignee.name AS assigned_name,
                        u_delegator.id AS delegated_from_id,
                        u_delegator.name AS delegated_from_name,
                        mm.pass_code AS entity_ref
                     FROM approvals appr
                     JOIN sites s ON appr.site_id = s.id
                     LEFT JOIN users u_req ON appr.requester_user_id = u_req.id
                     LEFT JOIN users u_assignee ON appr.assigned_to_user_id = u_assignee.id
                     LEFT JOIN material_movements mm ON appr.entity_type = 'material_movements' AND appr.entity_id = mm.id
                     LEFT JOIN approval_delegations ad ON ad.delegator_id = COALESCE(appr.assigned_to_user_id, appr.approver_user_id) AND ad.delegate_id = {$delegateActorId} AND ad.is_active = 1 AND CURDATE() BETWEEN ad.valid_from AND ad.valid_to
                     LEFT JOIN users u_delegator ON u_delegator.id = ad.delegator_id
                     WHERE appr.entity_type != 'appointments'
                       AND appr.status IN ('Pending approval', 'Info requested')
                     ORDER BY appr.created_at DESC";
        $stmtOther = $this->db->query($sqlOther);
        $otherApprovals = $stmtOther->fetchAll(PDO::FETCH_ASSOC);

        foreach ($otherApprovals as $row) {
            $type = $row['request_type'];
            if ($typeFilter !== '' && strtolower($typeFilter) !== 'all types' && strtolower($typeFilter) !== strtolower($type)) {
                continue;
            }

            $createdTs = strtotime($row['created_at']) ?: $now;
            $diffMins = max(1, (int)round(($now - $createdTs) / 60));
            $age = $diffMins < 60 ? "{$diffMins} min" : floor($diffMins / 60) . " h";

            $results[] = [
                'id'            => (int)$row['id'],
                'appr_code'     => $row['approval_code'],
                'ref'           => $row['approval_code'],
                'type'          => $type,
                'entity_type'   => $row['entity_type'],
                'entity_ref'    => $row['entity_ref'] ?? null,
                'subject'       => $row['subject'],
                'requester'     => $row['requester_name'] ?: 'Department',
                'site'          => $row['site_name'] ?: $this->currentSiteName,
                'level'         => $row['level_info'] ?: '1 of 1',
                'level_no'      => (int)($row['level_no'] ?: 1),
                'total_levels'  => (int)($row['total_levels'] ?: 1),
                'waiting_on'    => !empty($row['delegated_from_name']) ? 'You on behalf of ' . $row['delegated_from_name'] : ($row['assigned_to_user_id'] ? ($row['assigned_to_user_id'] == ($this->actor['id'] ?? 0) ? 'You' : ($row['assigned_name'] ?: 'Assigned approver')) : 'Assigned approver'),
                'is_delegated_to_me' => !empty($row['delegated_from_id']),
                'can_provide_info' => (int)($row['requester_user_id'] ?? 0) === (int)($this->actor['id'] ?? 0) && $row['status'] === 'Info requested',
                'age'           => $age,
                'due'           => $row['due_status'] ?: 'on time',
                'status'        => $row['status'],
                'created_at'    => $row['created_at'],
                'appointment_id'=> 0,
            ];
        }

        return [
            'success' => true,
            'count'   => count($results),
            'data'    => $results
        ];
    }

    /**
     * Record an approval decision (Approve, Reject, Request info)
     */
    private function recordDecision(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ''));
        $decision = trim((string)($data['decision'] ?? ''));
        $comment = trim((string)($data['comment'] ?? ''));

        // Normalise decision string
        $validDecisions = [
            'approve'      => 'Approve',
            'approved'     => 'Approve',
            'reject'       => 'Reject',
            'rejected'     => 'Reject',
            'request info' => 'Request info',
            'request_info' => 'Request info',
            'info requested'=> 'Request info'
        ];
        $canonical = $validDecisions[strtolower($decision)] ?? '';

        if (!$canonical) {
            return ['success' => false, 'message' => "Invalid decision '{$decision}'. Choose Approve, Reject, or Request info."];
        }

        if (!$ref) {
            return ['success' => false, 'message' => 'Request reference is required'];
        }

        // Reject and Request info REQUIRE a reason
        if (($canonical === 'Reject' || $canonical === 'Request info') && $comment === '') {
            return [
                'success' => false,
                'message' => ($canonical === 'Reject' ? 'A reason is required to reject this request.' : 'A comment is required explaining what information is needed.')
            ];
        }

        // Map decision to target status
        $targetStatus = match ($canonical) {
            'Approve'      => 'Approved',
            'Reject'       => 'Rejected',
            'Request info' => 'Info requested',
        };

        // 1. Locate appointment by appointment_ref or approval_code or id
        $stmtApt = $this->db->prepare("SELECT 
                                        a.id, a.appointment_ref, a.status, a.visitor_id, a.host_user_id, a.site_id, a.dept_id, a.is_walkin,
                                        v.name AS visitor_name, v.company AS visitor_company
                                       FROM appointments a
                                       JOIN visitors v ON a.visitor_id = v.id
                                       LEFT JOIN approvals appr ON appr.entity_type = 'appointments' AND appr.entity_id = a.id
                                       WHERE a.appointment_ref = ? OR appr.approval_code = ? OR a.id = ?
                                       LIMIT 1");
        $stmtApt->execute([$ref, $ref, is_numeric($ref) ? (int)$ref : 0]);
        $apt = $stmtApt->fetch(PDO::FETCH_ASSOC);

        $approverId = (int)($this->actor['id'] ?? 1);
        $approverName = $this->actor['name'] ?? 'Approver';
        $approverRole = $this->actor['role'] ?? 'host';

        if ($apt) {
            return $this->decideAppointmentApproval($apt, $ref, $canonical, $targetStatus, $comment);
        }

        if ($apt) {
            $transCheck = validate_status_transition($apt['status'] ?? '', $targetStatus, 'approvals');
            if (!$transCheck['valid']) {
                return ['success' => false, 'message' => $transCheck['message']];
            }
        }

        $this->db->beginTransaction();
        try {
            if ($apt) {
                $aptId = (int)$apt['id'];
                $actualRef = $apt['appointment_ref'];

                // Update appointment status
                $stmtUpApt = $this->db->prepare("UPDATE appointments SET status = ?, updated_at = NOW() WHERE id = ?");
                $stmtUpApt->execute([$targetStatus, $aptId]);

                // Update or insert approval record
                $stmtCheckAppr = $this->db->prepare("SELECT id FROM approvals WHERE entity_type = 'appointments' AND entity_id = ? LIMIT 1");
                $stmtCheckAppr->execute([$aptId]);
                $existingApprId = $stmtCheckAppr->fetchColumn();

                if ($existingApprId) {
                    $stmtUpAppr = $this->db->prepare("UPDATE approvals 
                        SET status = ?, comments = ?, action_taken_at = NOW(), approver_user_id = ?
                        WHERE id = ?");
                    $stmtUpAppr->execute([$targetStatus, $comment, $approverId, $existingApprId]);
                } else {
                    $year = date('y');
                    $apprCode = 'APPR-' . substr($actualRef, 4);
                    $reqType = (int)$apt['is_walkin'] === 1 ? 'Walk-in' : 'Appointment';
                    $stmtInsAppr = $this->db->prepare("INSERT INTO approvals 
                        (approval_code, request_type, entity_type, entity_id, requester_user_id, approver_user_id, site_id, subject, status, comments, action_taken_at)
                        VALUES (?, ?, 'appointments', ?, ?, ?, ?, ?, ?, ?, NOW())");
                    $stmtInsAppr->execute([
                        $apprCode,
                        $reqType,
                        $aptId,
                        $approverId,
                        $approverId,
                        (int)$apt['site_id'],
                        "Visit by {$apt['visitor_name']} ({$apt['visitor_company']})",
                        $targetStatus,
                        $comment
                    ]);
                }

                // Insert into audit_logs
                $auditReason = $comment ?: ($canonical === 'Approve' ? 'Approved without comment' : '');
                $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtAudit->execute([
                    $approverId,
                    $approverName,
                    $approverRole,
                    $targetStatus,
                    $actualRef,
                    $auditReason
                ]);

                $this->db->commit();

                // Automatic pass handling for approved or rejected visits
                $passInfo = null;
                if ($canonical === 'Approve') {
                    require_once __DIR__ . '/passes.php';
                    $passesApi = new PassesApi($this->db);
                    $passRes = $passesApi->createPass([
                        'appointment_id'  => $aptId,
                        'appointment_ref' => $actualRef
                    ]);
                    if (!empty($passRes['success'])) {
                        $passInfo = $passRes['data'] ?? null;
                    }
                } elseif ($canonical === 'Reject') {
                    // Invariant: No pass can exist for a visit that is not Approved
                    $stmtRevokePass = $this->db->prepare("UPDATE gate_passes SET status = 'Revoked' WHERE appointment_id = ? AND status != 'Revoked'");
                    $stmtRevokePass->execute([$aptId]);
                }

                $msg = match ($canonical) {
                    'Approve'      => "{$actualRef} has been approved. Gate pass " . (!empty($passInfo['pass_number']) ? $passInfo['pass_number'] : '') . " created automatically.",
                    'Reject'       => "{$actualRef} has been rejected. Gate pass issuance is blocked.",
                    'Request info' => "Information requested for {$actualRef}.",
                };

                return [
                    'success' => true,
                    'message' => $msg,
                    'data'    => [
                        'ref'      => $actualRef,
                        'decision' => $canonical,
                        'status'   => $targetStatus,
                        'comment'  => $comment,
                        'approver' => $approverName,
'time'     => format_time(time()),
                        'pass'     => $passInfo
                    ]
                ];
            } else {
                // Check if this ref belongs directly to an approval in approvals table (e.g. Material or Contractor)
                $stmtAppr = $this->db->prepare("SELECT * FROM approvals WHERE approval_code = ? OR id = ? ORDER BY level_no DESC, id DESC LIMIT 1");
                $stmtAppr->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
                $appr = $stmtAppr->fetch(PDO::FETCH_ASSOC);

                if ($appr) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    return $this->decideGenericApproval($appr, $canonical, $targetStatus, $comment);
                }

                $this->db->rollBack();
                return ['success' => false, 'message' => "Request '{$ref}' not found."];
            }
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("ApprovalsApi::recordDecision error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save decision due to an internal server error.'];
        }
    }

    private function decideAppointmentApproval(array $apt, string $ref, string $canonical, string $targetStatus, string $comment): array
    {
        $aptId = (int)$apt['id'];
        $actorId = (int)($this->actor['id'] ?? 0);
        $actorName = (string)($this->actor['name'] ?? 'Approver');
        $actorRole = (string)($this->actor['role'] ?? '');
        $isAdmin = can('approvals', 'approve') && in_array($actorRole, ['super_admin', 'org_admin'], true);
        $stmt = $this->db->prepare("SELECT * FROM approvals WHERE entity_type = 'appointments' AND entity_id = ?
            AND status IN ('Pending approval', 'Info requested') ORDER BY level_no DESC, id DESC LIMIT 1");
        $stmt->execute([$aptId]);
        $approval = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$approval) return ['success' => false, 'message' => 'No pending approval step was found.'];
        $assignedId = (int)($approval['assigned_to_user_id'] ?: $approval['approver_user_id'] ?: 0);
        $delegation = $actorId && $actorId !== $assignedId ? $this->delegationForApproval($approval, $actorId) : null;
        $roleAssignee = $this->isRoleAssignee($approval, $actorId);
        if (!$isAdmin && (!$actorId || ($actorId !== $assignedId && !$delegation && !$roleAssignee))) {
            return ['success' => false, 'message' => 'Only the assigned approver or an authorized administrator may decide this request.'];
        }
        $historyActorName = $delegation ? $actorName . ' on behalf of ' . $delegation['delegator_name'] : $actorName;

        $isFinal = $canonical !== 'Approve' || (int)$approval['level_no'] >= (int)$approval['total_levels'];
        if ($isFinal) {
            $transition = validate_status_transition((string)$apt['status'], $targetStatus, 'approvals');
            if (!$transition['valid']) return ['success' => false, 'message' => $transition['message']];
        }

        $actualRef = (string)$apt['appointment_ref'];
        $levelNo = (int)$approval['level_no'];
        $nextApprovalId = null;
        $this->db->beginTransaction();
        try {
            $up = $this->db->prepare('UPDATE approvals SET status = ?, comments = ?, action_taken_at = NOW(), approver_user_id = ? WHERE id = ?');
            $stepStatus = $canonical === 'Approve' ? 'Approved' : $targetStatus;
            $up->execute([$stepStatus, $comment, $actorId, (int)$approval['id']]);
            $history = $this->db->prepare('INSERT INTO approval_history (approval_id, entity_type, entity_id, entity_ref, level_no, actor_id, actor_name, action, comment) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $history->execute([(int)$approval['id'], 'appointments', $aptId, $actualRef, $levelNo, $actorId ?: null, $historyActorName, $canonical, $comment]);

            if ($canonical === 'Approve' && !$isFinal) {
                $nextLevel = $levelNo + 1;
                $stmtLevel = $this->db->prepare('SELECT * FROM approval_workflow_levels WHERE workflow_id = ? AND level_no = ? LIMIT 1');
                $stmtLevel->execute([(int)$approval['workflow_id'], $nextLevel]);
                $level = $stmtLevel->fetch(PDO::FETCH_ASSOC);
                $resolved = $level ? $this->resolveWorkflowApprover($level, (int)$apt['host_user_id'], (int)$apt['site_id'], !empty($apt['dept_id']) ? (int)$apt['dept_id'] : null) : ['user_id' => (int)$apt['host_user_id'], 'role_id' => null];
                $last = $this->db->query("SELECT approval_code FROM approvals WHERE approval_code LIKE 'APPR-%' ORDER BY id DESC LIMIT 1")->fetchColumn();
                $seq = ($last && preg_match('/APPR-\\d{2}-(\\d+)/', $last, $m)) ? (int)$m[1] + 1 : 1;
                $nextCode = 'APPR-' . date('y') . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
                $ins = $this->db->prepare("INSERT INTO approvals (approval_code, request_type, entity_type, entity_id, requester_user_id, approver_user_id, approver_role_id, assigned_to_user_id, site_id, level_no, total_levels, workflow_id, due_at, level_info, subject, status)
                    VALUES (?, ?, 'appointments', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending approval')");
                $dueAt = !empty($approval['due_at']) ? date('Y-m-d H:i:s', time() + max(1, (int)$this->getWorkflowHours((int)$approval['workflow_id'], 'escalation_hours')) * 3600) : null;
                $ins->execute([$nextCode, $approval['request_type'], $aptId, $approval['requester_user_id'], $resolved['user_id'], $resolved['role_id'], $resolved['user_id'], $approval['site_id'], $nextLevel, $approval['total_levels'], $approval['workflow_id'], $dueAt, $nextLevel . ' of ' . $approval['total_levels'], $approval['subject']]);
                $nextApprovalId = (int)$this->db->lastInsertId();
            } else {
                $updateApt = $this->db->prepare('UPDATE appointments SET status = ?, updated_at = NOW() WHERE id = ?');
                $updateApt->execute([$targetStatus, $aptId]);
            }
            $audit = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
            $audit->execute([$actorId ?: null, $actorName, $actorRole ?: 'approver', $stepStatus, $actualRef, $comment ?: ($canonical === 'Approve' ? 'Approved without comment' : '')]);
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('ApprovalsApi::decideAppointmentApproval error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save decision due to an internal server error.'];
        }

        if ($nextApprovalId && isset($resolved)) $this->notifyApprovalAssignee($resolved, (int)$approval['site_id'], (string)$approval['subject'], $actualRef);
        $decisionTitle = $canonical === 'Request info' ? 'More information requested' : ($targetStatus === 'Approved' ? 'Approval decision: approved' : 'Approval decision: rejected');
        if (!empty($approval['requester_user_id'])) notify((int)$approval['requester_user_id'], $decisionTitle, $actualRef . ': ' . ($comment ?: strtolower($targetStatus)), page_url('approvals', 'list'));

        $passInfo = null;
        if ($canonical === 'Approve' && $isFinal) {
            require_once __DIR__ . '/passes.php';
            $passRes = (new PassesApi($this->db))->createPass(['appointment_id' => $aptId, 'appointment_ref' => $actualRef]);
            if (!empty($passRes['success'])) $passInfo = $passRes['data'] ?? null;
        } elseif ($canonical === 'Reject') {
            $revoke = $this->db->prepare("UPDATE gate_passes SET status = 'Revoked' WHERE appointment_id = ? AND status != 'Revoked'");
            $revoke->execute([$aptId]);
        }
        $status = $canonical === 'Approve' && !$isFinal ? 'Pending approval' : $targetStatus;
        return ['success' => true, 'message' => $canonical === 'Approve' && !$isFinal ? "{$actualRef} advanced to approval level " . ($levelNo + 1) . '.' : "{$actualRef} has been " . strtolower($targetStatus) . '.',
            'data' => ['ref' => $actualRef, 'decision' => $canonical, 'status' => $status, 'comment' => $comment, 'approver' => $actorName, 'time' => format_time(time()), 'pass' => $passInfo]];
    }

    private function getWorkflowHours(int $workflowId, string $field): int
    {
        if (!$workflowId || !in_array($field, ['reminder_hours', 'escalation_hours'], true)) return 0;
        $stmt = $this->db->prepare("SELECT {$field} FROM approval_workflows WHERE id = ?");
        $stmt->execute([$workflowId]);
        return (int)$stmt->fetchColumn();
    }

    private function decideGenericApproval(array $approval, string $canonical, string $targetStatus, string $comment): array
    {
        $actorId = (int)($this->actor['id'] ?? 0);
        $actorName = (string)($this->actor['name'] ?? 'Approver');
        $actorRole = (string)($this->actor['role'] ?? '');
        $isAdmin = can('approvals', 'approve') && in_array($actorRole, ['super_admin', 'org_admin'], true);
        $assignedId = (int)($approval['assigned_to_user_id'] ?: $approval['approver_user_id'] ?: 0);
        $delegation = $actorId && $actorId !== $assignedId ? $this->delegationForApproval($approval, $actorId) : null;
        $roleAssignee = $this->isRoleAssignee($approval, $actorId);
        if (!$isAdmin && (!$actorId || ($actorId !== $assignedId && !$delegation && !$roleAssignee))) {
            return ['success' => false, 'message' => 'Only the assigned approver or an authorized administrator may decide this request.'];
        }
        $historyActorName = $delegation ? $actorName . ' on behalf of ' . $delegation['delegator_name'] : $actorName;
        $transition = validate_status_transition((string)$approval['status'], $targetStatus, 'approvals');
        if (!$transition['valid']) return ['success' => false, 'message' => $transition['message']];
        $approvalId = (int)$approval['id'];
        $entityType = (string)$approval['entity_type'];
        $entityId = (int)$approval['entity_id'];
        $levelNo = (int)$approval['level_no'];
        $isFinal = $canonical !== 'Approve' || $levelNo >= (int)$approval['total_levels'];
        $nextCode = null;
        $nextApprover = null;
        $this->db->beginTransaction();
        try {
            $stepStatus = $canonical === 'Approve' ? 'Approved' : $targetStatus;
            $up = $this->db->prepare('UPDATE approvals SET status = ?, comments = ?, action_taken_at = NOW(), approver_user_id = ? WHERE id = ?');
            $up->execute([$stepStatus, $comment, $actorId ?: null, $approvalId]);
            $hist = $this->db->prepare('INSERT INTO approval_history (approval_id, entity_type, entity_id, entity_ref, level_no, actor_id, actor_name, action, comment) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $hist->execute([$approvalId, $entityType, $entityId, $approval['approval_code'], $levelNo, $actorId ?: null, $historyActorName, $canonical, $comment]);
            if ($canonical === 'Approve' && !$isFinal) {
                $nextLevel = $levelNo + 1;
                $levelStmt = $this->db->prepare('SELECT * FROM approval_workflow_levels WHERE workflow_id = ? AND level_no = ? LIMIT 1');
                $levelStmt->execute([(int)$approval['workflow_id'], $nextLevel]);
                $level = $levelStmt->fetch(PDO::FETCH_ASSOC);
                $resolved = $level ? $this->resolveWorkflowApprover($level, 0, (int)$approval['site_id'], null) : ['user_id' => null, 'role_id' => null];
                $nextApprover = $resolved;
                if (!$resolved['user_id'] && !$resolved['role_id']) throw new RuntimeException('The next approval level has no resolvable approver.');
                $last = $this->db->query("SELECT approval_code FROM approvals WHERE approval_code LIKE 'APPR-%' ORDER BY id DESC LIMIT 1")->fetchColumn();
                $seq = ($last && preg_match('/APPR-\\d{2}-(\\d+)/', $last, $m)) ? (int)$m[1] + 1 : 1;
                $nextCode = 'APPR-' . date('y') . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
                $ins = $this->db->prepare("INSERT INTO approvals (approval_code, request_type, entity_type, entity_id, requester_user_id, approver_user_id, approver_role_id, assigned_to_user_id, site_id, level_no, total_levels, workflow_id, level_info, subject, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending approval')");
                $ins->execute([$nextCode, $approval['request_type'], $entityType, $entityId, $approval['requester_user_id'], $resolved['user_id'], $resolved['role_id'], $resolved['user_id'], $approval['site_id'], $nextLevel, $approval['total_levels'], $approval['workflow_id'], $nextLevel . ' of ' . $approval['total_levels'], $approval['subject']]);
            } elseif ($isFinal && $canonical === 'Approve' && in_array($entityType, ['material_movements'], true)) {
                $entityStmt = $this->db->prepare("SELECT status, movement_type, pass_code FROM material_movements WHERE id = ? FOR UPDATE");
                $entityStmt->execute([$entityId]);
                $entityRow = $entityStmt->fetch(PDO::FETCH_ASSOC);
                if ($entityRow) {
                    $entityStatus = $entityRow['status'];
                    $entityTransition = validate_status_transition((string)$entityStatus, $targetStatus, 'approvals');
                    if (!$entityTransition['valid']) throw new RuntimeException($entityTransition['message']);
                    if (($entityRow['movement_type'] ?? '') === 'outward') {
                        $validDays = defined('MATERIAL_OUT_PASS_VALID_DAYS') ? (int)MATERIAL_OUT_PASS_VALID_DAYS : 3;
                        $updateEntity = $this->db->prepare("UPDATE material_movements SET status = ?, pass_status = 'Active', valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY), updated_at = NOW() WHERE id = ?");
                        $updateEntity->execute([$targetStatus, $validDays, $entityId]);
                    } elseif (($entityRow['movement_type'] ?? '') === 'inward') {
                        $validDays = defined('MATERIAL_IN_PASS_VALID_DAYS') ? (int)MATERIAL_IN_PASS_VALID_DAYS : 30;
                        $passCode = (string)($entityRow['pass_code'] ?? '');
                        $qrPayload = 'GD|IN|' . $passCode;
                        $updateEntity = $this->db->prepare("UPDATE material_movements SET status = ?, pass_status = 'Active', valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY), qr_payload = ?, updated_at = NOW() WHERE id = ?");
                        $updateEntity->execute([$targetStatus, $validDays, $qrPayload, $entityId]);
                    } else {
                        $updateEntity = $this->db->prepare('UPDATE material_movements SET status = ?, updated_at = NOW() WHERE id = ?');
                        $updateEntity->execute([$targetStatus, $entityId]);
                    }
                }
            } elseif ($canonical === 'Reject' && $entityType === 'material_movements') {
                $this->db->prepare("UPDATE material_movements SET status='Rejected', pass_status='Cancelled', updated_at=NOW() WHERE id=? AND status='Pending approval'")->execute([$entityId]);
            } elseif ($isFinal && $canonical === 'Approve' && $entityType === 'contractor_work_orders') {
                $updateWo = $this->db->prepare("UPDATE contractor_work_orders SET status = 'Authorised' WHERE id = ?");
                $updateWo->execute([$entityId]);
            } elseif ($canonical === 'Reject' && $entityType === 'contractor_work_orders') {
                $this->db->prepare("UPDATE contractor_work_orders SET status='Rejected' WHERE id=?")->execute([$entityId]);
            }
            $audit = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
            $audit->execute([$actorId ?: null, $actorName, $actorRole ?: 'approver', $stepStatus, $approval['approval_code'], $comment]);
            $this->db->commit();
        } catch (Exception $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('ApprovalsApi::decideGenericApproval error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save decision due to an internal server error.'];
        }
        if ($nextApprover) $this->notifyApprovalAssignee($nextApprover, (int)$approval['site_id'], (string)$approval['subject'], (string)$approval['approval_code']);
        $movement = null;
        if ($entityType === 'material_movements') {
            $movementStmt = $this->db->prepare("SELECT pass_code, movement_type, recipient_user_id, recipient_name, COALESCE(NULLIF(party_name,''),vendor_supplier_name) AS supplier FROM material_movements WHERE id = ? LIMIT 1");
            $movementStmt->execute([$entityId]);
            $movement = $movementStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $woRecord = null;
        if ($entityType === 'contractor_work_orders') {
            $woStmt = $this->db->prepare("SELECT wo.*, c.company_name FROM contractor_work_orders wo JOIN contractors c ON wo.contractor_id = c.id WHERE wo.id = ? LIMIT 1");
            $woStmt->execute([$entityId]);
            $woRecord = $woStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!empty($approval['requester_user_id'])) {
            $title = $canonical === 'Request info' ? 'More information requested' : (
                ($entityType === 'contractor_work_orders' && $canonical === 'Approve' && $isFinal) ? 'Work order authorised' : (
                    ($entityType === 'material_movements' && $canonical === 'Approve' && $isFinal) ? 'Material approved' : 'Approval decision: ' . strtolower($targetStatus)
                )
            );
            $link = page_url('approvals', 'list');
            if ($entityType === 'material_movements') {
                if ($movement && !empty($movement['pass_code'])) {
                    $page = ($movement['movement_type'] ?? '') === 'inward' || $approval['request_type'] === 'Material inward' ? 'material-inward' : 'material-outward';
                    $link = page_url($page, 'add', ['id' => $movement['pass_code'], 'mode' => 'view']);
                }
            } elseif ($entityType === 'contractor_work_orders' && $woRecord) {
                $link = page_url('contractors', 'add', ['type' => 'company', 'id' => (int)$woRecord['contractor_id'], 'mode' => 'view']);
            }
            notify((int)$approval['requester_user_id'], $title, (string)$approval['subject'] . ' — ' . ($comment ?: strtolower($targetStatus)), $link);
        }
        if ($canonical === 'Approve' && $isFinal && $entityType === 'contractor_work_orders' && $woRecord) {
            $mgrStmt = $this->db->prepare("SELECT u.id FROM users u JOIN roles r ON u.role_id = r.id WHERE r.role_key = 'contractor_mgr' AND u.is_active = 1");
            $mgrStmt->execute();
            $mgrIds = $mgrStmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($mgrIds as $mId) {
                if ((int)$mId !== (int)($approval['requester_user_id'] ?? 0) && (int)$mId !== $actorId) {
                    notify((int)$mId, 'Contractor Work Order Authorised', "Work order {$woRecord['work_order_no']} for {$woRecord['company_name']} has been authorised.", page_url('contractors', 'add', ['type' => 'company', 'id' => (int)$woRecord['contractor_id'], 'mode' => 'view']));
                }
            }
        }
        if ($canonical === 'Approve' && $isFinal && ($movement['movement_type'] ?? '') === 'inward' && !empty($movement['recipient_user_id'])
            && (int)$movement['recipient_user_id'] !== (int)($approval['requester_user_id'] ?? 0)
            && (int)$movement['recipient_user_id'] !== $actorId) {
            $recipientName = trim((string)($movement['recipient_name'] ?? ''));
            notify((int)$movement['recipient_user_id'], 'Inward delivery approved', 'Inward pass ' . $movement['pass_code'] . ' from ' . $movement['supplier'] . ' is approved. ' . ($recipientName !== '' ? $recipientName . ', you are the recipient.' : 'You are the recipient.'), page_url('material-inward', 'add', ['id' => $movement['pass_code'], 'mode' => 'view']));
        }
        $status = $canonical === 'Approve' && !$isFinal ? 'Pending approval' : $targetStatus;
        return ['success' => true, 'message' => $canonical === 'Approve' && !$isFinal ? 'Request advanced to approval level ' . ($levelNo + 1) . '.' : "Request {$approval['approval_code']} has been {$targetStatus}.",
            'data' => ['ref' => $approval['approval_code'], 'decision' => $canonical, 'status' => $status, 'comment' => $comment, 'approver' => $actorName, 'time' => format_time(time())]];
    }

    /**
     * Get recent decision history (from audit_logs and approvals)
     */
    private function getDecisionHistory(): array
    {
        $stmt = $this->db->query("SELECT 
                                    actor_name, actor_role, action, record_ref, reason, created_at
                                  FROM audit_logs
                                  WHERE action IN ('Approved', 'Rejected', 'Info requested', 'Approve', 'Reject')
                                  ORDER BY created_at DESC
                                  LIMIT 10");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $history = [];
        $today = date('Y-m-d');

        foreach ($rows as $r) {
            $createdTs = strtotime($r['created_at']);
            $datePart = date('Y-m-d', $createdTs);
$timePart = format_time($createdTs);
$timeDisplay = ($datePart === $today) ? $timePart : format_datetime($createdTs);

            $actionLower = strtolower($r['action']);
            $badgeClass = 'done';
            if (str_contains($actionLower, 'reject')) {
                $badgeClass = 'bad';
            } elseif (str_contains($actionLower, 'info')) {
                $badgeClass = 'now';
            }

            $history[] = [
                'ref'         => $r['record_ref'],
                'action'      => $r['action'],
                'actor'       => $r['actor_name'],
                'role'        => $r['actor_role'],
                'time'        => $timeDisplay,
                'comment'     => $r['reason'] ?: '',
                'badge_class' => $badgeClass
            ];
        }

        return [
            'success' => true,
            'data'    => $history
        ];
    }

    /**
     * Get real pending count for sidebar badge
     */
    private function getPendingCount(): array
    {
        $count = (int)$this->db->query("SELECT COUNT(*) FROM appointments WHERE status IN ('Pending approval', 'Info requested')")->fetchColumn();
        $count += (int)$this->db->query("SELECT COUNT(*) FROM approvals WHERE entity_type != 'appointments' AND status IN ('Pending approval', 'Info requested')")->fetchColumn();
        return [
            'success' => true,
            'count'   => $count
        ];
    }
}

// Instantiate and handle request (supporting direct execution or router)
$api = new ApprovalsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || (defined('API_ROUTER') && (($resource ?? $_GET['resource'] ?? '') === 'approvals'))) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'list';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

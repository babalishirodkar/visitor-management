<?php
/**
 * Contractors & Temporary Workforce API Handler
 * 
 * Provides complete lifecycle management for contractors, work orders,
 * workers, documentation, ID cards, safety inductions, and gate access.
 */

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/contractor_helper.php';
require_once __DIR__ . '/../includes/vehicle_log.php';

class ContractorsApi
{
    private PDO $db;
    private array $actor;
    private int $siteId;
    private string $siteName;
    private array $uploadedPaths = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        contractor_ensure_schema($db);
        $this->actor = get_current_actor($db);
        global $SITES;
        $this->siteName = trim((string)($_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant')));
        $stmt = $db->prepare('SELECT id FROM sites WHERE site_name = ? LIMIT 1');
        $stmt->execute([$this->siteName]);
        $this->siteId = (int)($stmt->fetchColumn() ?: ($this->actor['site_id'] ?? 1));
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        $action = trim(strtolower($action));

        $role = (string)($this->actor['role'] ?? '');

        // Permission mapping:
        // view -> view;
        // create/update/add_worker/issue_card/record_induction -> create or edit;
        // suspend/block/revoke -> cancel;
        // authorise (approvals) -> approve;
        // scan (gate) -> create + role security/org_admin/super_admin;
        // exception -> approve + role ehs/org_admin/super_admin;
        // export -> export.
        $perm = match ($action) {
            'list_companies', 'get_company', 'list_workers', 'get_worker', 'eligibility',
            'summary', 'list_gate_events', 'gate_lookup' => 'view',
            'save_company', 'save_work_order', 'save_worker', 'upload_document', 'delete_document',
            'upload_photo', 'record_induction', 'issue_card', 'replace_card',
            'import_validate', 'import_commit' => 'create',
            'suspend_company', 'activate_company', 'block_worker', 'unblock_worker', 'revoke_card' => 'cancel',
            'request_authorisation' => 'create',
            'gate_entry', 'gate_exit' => 'create',
            'gate_exception' => 'approve',
            'import_template', 'export_gate_events' => 'export',
            default => null,
        };

        if ($perm === 'create' && !can('contractors', 'create') && !can('contractors', 'edit')) {
            return ['success' => false, 'message' => 'You do not have permission to create or edit contractor records.'];
        } elseif ($perm !== null && $perm !== 'create' && !can('contractors', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action.'];
        }

        // Additional role-specific checks
        if (in_array($action, ['gate_entry', 'gate_exit'], true)) {
            if (!in_array($role, ['security', 'org_admin', 'super_admin', 'contractor_mgr'], true)) {
                return ['success' => false, 'message' => 'Only Security, Contractor Manager or Administrator may record contractor gate movements.'];
            }
        }
        if ($action === 'gate_exception') {
            if (!in_array($role, ['ehs', 'org_admin', 'super_admin'], true)) {
                return ['success' => false, 'message' => 'Only EHS or an Administrator may authorise a gate entry exception.'];
            }
        }

        try {
            return match ($action) {
                'list_companies'        => $this->listCompanies($data),
                'get_company'           => $this->getCompany($data),
                'save_company'          => $this->saveCompany($data),
                'suspend_company'       => $this->suspendCompany($data),
                'activate_company'      => $this->activateCompany($data),
                'save_work_order'       => $this->saveWorkOrder($data),
                'request_authorisation' => $this->requestAuthorisation($data),
                'upload_document'       => $this->uploadDocument($data),
                'delete_document'       => $this->deleteDocument($data),
                'list_workers'          => $this->listWorkers($data),
                'get_worker'            => $this->getWorker($data),
                'save_worker'           => $this->saveWorker($data),
                'upload_photo'          => $this->uploadPhoto($data),
                'block_worker'          => $this->blockWorker($data),
                'unblock_worker'        => $this->unblockWorker($data),
                'record_induction'      => $this->recordInduction($data),
                'eligibility'           => $this->checkEligibility($data),
                'issue_card'            => $this->issueCard($data),
                'revoke_card'           => $this->revokeCard($data),
                'replace_card'          => $this->replaceCard($data),
                'import_template'       => $this->importTemplate(),
                'import_validate'       => $this->importValidate(),
                'import_commit'         => $this->importCommit($data),
                'summary'               => $this->summary(),
                'list_gate_events'      => $this->listGateEvents($data),
                'gate_lookup'           => $this->gateLookup($data),
                'gate_entry'            => $this->gateEntry($data),
                'gate_exit'             => $this->gateExit($data),
                'gate_exception'        => $this->gateException($data),
                default                 => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->removeUploadedFiles();
            error_log("ContractorsApi error: " . $e->getMessage());
            return [
                'success' => false,
                'message' => ($e instanceof InvalidArgumentException || $e instanceof RuntimeException)
                    ? $e->getMessage()
                    : 'The contractor operation could not be completed: ' . $e->getMessage()
            ];
        }
    }

    /* =========================================================================
       1. COMPANIES & WORK ORDERS
       ========================================================================= */

    private function listCompanies(array $data = []): array
    {
        $search = trim((string)($data['search'] ?? ''));
        $siteId = (int)($data['site_id'] ?? $this->siteId);

        $sql = "SELECT c.*, 
                    (SELECT COUNT(*) FROM contractor_workers w WHERE w.contractor_id = c.id) AS worker_count,
                    wo.id AS latest_wo_id,
                    wo.work_order_no,
                    wo.project_name,
                    wo.valid_from,
                    wo.valid_to,
                    wo.status AS wo_status,
                    s.site_name,
                    d.dept_name
                FROM contractors c
                LEFT JOIN contractor_work_orders wo ON wo.id = (
                    SELECT id FROM contractor_work_orders 
                    WHERE contractor_id = c.id 
                    ORDER BY (site_id = ?) DESC, valid_to DESC, id DESC LIMIT 1
                )
                LEFT JOIN sites s ON wo.site_id = s.id
                LEFT JOIN departments d ON wo.dept_id = d.id";

        $params = [$siteId];
        if ($search !== '') {
            $sql .= " WHERE (c.company_name LIKE ? OR c.representative_name LIKE ? OR wo.work_order_no LIKE ? OR wo.project_name LIKE ?)";
            $term = "%{$search}%";
            $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term;
        }
        $sql .= " ORDER BY c.status ASC, c.company_name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today = date('Y-m-d');
        foreach ($rows as &$r) {
            // Computed Document Status from contractor_documents
            $docStmt = $this->db->prepare("SELECT MIN(valid_until) FROM contractor_documents WHERE contractor_id = ? AND valid_until IS NOT NULL");
            $docStmt->execute([(int)$r['id']]);
            $minDocExpiry = $docStmt->fetchColumn();

            // Also check work order valid_to
            $earliestDoc = $minDocExpiry ?: ($r['valid_to'] ?? null);
            $docComp = compute_contractor_doc_status($earliestDoc);
            $r['doc_status_computed'] = $docComp['status'];
            $r['doc_status_badge'] = $docComp['badge'];

            // Computed Induction Status from worker inductions
            $wTotal = (int)$r['worker_count'];
            if ($wTotal === 0) {
                $r['induction_status_computed'] = 'No workers';
            } else {
                $indStmt = $this->db->prepare("SELECT COUNT(DISTINCT entity_id) FROM safety_inductions 
                    WHERE entity_type = 'contractor_worker' AND entity_id IN (SELECT id FROM contractor_workers WHERE contractor_id = ?) 
                      AND status = 'Passed' AND valid_until >= ?");
                $indStmt->execute([(int)$r['id'], $today]);
                $passedCount = (int)$indStmt->fetchColumn();

                if ($passedCount >= $wTotal) {
                    $r['induction_status_computed'] = 'Complete';
                } elseif ($passedCount > 0) {
                    $r['induction_status_computed'] = "Partial ({$passedCount}/{$wTotal})";
                } else {
                    $r['induction_status_computed'] = 'Pending';
                }
            }

            $r['valid_display'] = !empty($r['valid_to']) ? date('d M Y', strtotime($r['valid_to'])) : '—';
        }
        unset($r);

        return ['success' => true, 'data' => $rows];
    }

    private function getCompany(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('Company ID is required.');

        $stmt = $this->db->prepare("SELECT * FROM contractors WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$c) throw new RuntimeException('Contractor company not found.');

        // Fetch Work Orders
        $woStmt = $this->db->prepare("SELECT wo.*, s.site_name, d.dept_name 
            FROM contractor_work_orders wo 
            LEFT JOIN sites s ON wo.site_id = s.id 
            LEFT JOIN departments d ON wo.dept_id = d.id 
            WHERE wo.contractor_id = ? 
            ORDER BY wo.valid_to DESC, wo.id DESC");
        $woStmt->execute([$id]);
        $workOrders = $woStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($workOrders as &$wo) {
            $areas = json_decode($wo['allowed_areas'] ?? '[]', true);
            $wo['allowed_areas_list'] = is_array($areas) ? $areas : [];
            $wo['doc_status_computed'] = compute_contractor_doc_status($wo['valid_to'])['status'];
        }
        unset($wo);

        // Fetch Documents
        $docStmt = $this->db->prepare("SELECT cd.*, u.name AS uploader_name, wo.work_order_no 
            FROM contractor_documents cd 
            LEFT JOIN users u ON cd.uploaded_by = u.id 
            LEFT JOIN contractor_work_orders wo ON cd.work_order_id = wo.id 
            WHERE cd.contractor_id = ? 
            ORDER BY cd.created_at DESC");
        $docStmt->execute([$id]);
        $documents = $docStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($documents as &$d) {
            $d['status_computed'] = compute_contractor_doc_status($d['valid_until'])['status'];
        }
        unset($d);

        // Fetch Workers Summary
        $wStmt = $this->db->prepare("SELECT w.*, wo.work_order_no, cwc.card_no, cwc.status AS card_status 
            FROM contractor_workers w 
            LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id 
            LEFT JOIN contractor_worker_cards cwc ON cwc.id = (
                SELECT id FROM contractor_worker_cards WHERE worker_id = w.id ORDER BY (status = 'Active') DESC, id DESC LIMIT 1
            )
            WHERE w.contractor_id = ? 
            ORDER BY w.worker_name ASC");
        $wStmt->execute([$id]);
        $workers = $wStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => [
                'company'     => $c,
                'work_orders' => $workOrders,
                'documents'   => $documents,
                'workers'     => $workers
            ]
        ];
    }

    private function saveCompany(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $name = trim((string)($data['company_name'] ?? ''));
        $rep = trim((string)($data['representative_name'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));
        $email = trim((string)($data['email'] ?? ''));
        $address = trim((string)($data['address'] ?? ''));

        if ($name === '' || $rep === '') {
            throw new InvalidArgumentException('Company name and representative name are required.');
        }

        $this->db->beginTransaction();
        try {
            if ($id > 0) {
                $stmt = $this->db->prepare("UPDATE contractors SET company_name = ?, representative_name = ?, phone = ?, email = ?, address = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$name, $rep, $phone, $email, $address, $id]);
                $this->audit('Updated company', $name, "Contractor company {$name} updated");
                $companyId = $id;
            } else {
                $stmt = $this->db->prepare("INSERT INTO contractors (company_name, representative_name, phone, email, address, status) VALUES (?, ?, ?, ?, ?, 'Active')");
                $stmt->execute([$name, $rep, $phone, $email, $address]);
                $companyId = (int)$this->db->lastInsertId();
                $this->audit('Created company', $name, "New contractor company {$name} created");

                // Check if initial work order was submitted with the modal
                $woNo = trim((string)($data['work_order_no'] ?? ''));
                if ($woNo !== '') {
                    $validFrom = trim((string)($data['valid_from'] ?? date('Y-m-d')));
                    $validTo = trim((string)($data['valid_to'] ?? date('Y-m-d', strtotime('+1 year'))));
                    $siteName = trim((string)($data['site'] ?? $this->siteName));
                    $stmtSite = $this->db->prepare("SELECT id FROM sites WHERE site_name = ? LIMIT 1");
                    $stmtSite->execute([$siteName]);
                    $woSiteId = (int)($stmtSite->fetchColumn() ?: $this->siteId);

                    $deptName = trim((string)($data['department'] ?? ''));
                    $deptId = null;
                    if ($deptName !== '') {
                        $stmtDept = $this->db->prepare("SELECT id FROM departments WHERE dept_name = ? LIMIT 1");
                        $stmtDept->execute([$deptName]);
                        $deptId = $stmtDept->fetchColumn() ?: null;
                    }

                    $shift = trim((string)($data['shift'] ?? 'General (08:00–17:00)'));
                    $areas = $data['allowed_areas'] ?? [];
                    if (is_string($areas)) {
                        $areas = json_decode($areas, true) ?: [$areas];
                    }
                    $areasJson = json_encode(array_values(array_filter((array)$areas)));

                    $requestAuth = !empty($data['request_authorisation']);
                    $initialStatus = $requestAuth ? 'Pending authorisation' : 'Draft';

                    $insWo = $this->db->prepare("INSERT INTO contractor_work_orders 
                        (contractor_id, work_order_no, project_name, site_id, dept_id, shift, allowed_areas, valid_from, valid_to, status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $insWo->execute([$companyId, $woNo, "Project {$woNo}", $woSiteId, $deptId, $shift, $areasJson, $validFrom, $validTo, $initialStatus]);
                    $woId = (int)$this->db->lastInsertId();

                    if ($requestAuth) {
                        $this->routeWorkOrderApproval($woId, $companyId, $name, $woNo, $woSiteId, $deptId);
                    }
                }
            }

            $this->db->commit();
            return [
                'success' => true,
                'message' => $id > 0 ? 'Contractor company updated.' : 'Contractor company created successfully.',
                'data'    => ['id' => $companyId]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function suspendCompany(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        if ($id <= 0 || $reason === '') {
            throw new InvalidArgumentException('Company ID and suspension reason are required.');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT company_name, status FROM contractors WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $c = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$c) throw new RuntimeException('Contractor company not found.');

            $up = $this->db->prepare("UPDATE contractors SET status = 'Suspended', suspended_reason = ?, suspended_by = ?, suspended_at = NOW(), updated_at = NOW() WHERE id = ?");
            $up->execute([$reason, (int)($this->actor['id'] ?? null), $id]);

            $this->audit('Suspended contractor', $c['company_name'], $reason);
            $this->db->commit();

            return ['success' => true, 'message' => "Contractor {$c['company_name']} has been suspended."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function activateCompany(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('Company ID is required.');

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT company_name FROM contractors WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $c = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$c) throw new RuntimeException('Contractor company not found.');

            $up = $this->db->prepare("UPDATE contractors SET status = 'Active', suspended_reason = NULL, suspended_by = NULL, suspended_at = NULL, updated_at = NOW() WHERE id = ?");
            $up->execute([$id]);

            $this->audit('Activated contractor', $c['company_name'], 'Company restored to Active status');
            $this->db->commit();

            return ['success' => true, 'message' => "Contractor {$c['company_name']} has been reactivated."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function saveWorkOrder(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $contractorId = (int)($data['contractor_id'] ?? 0);
        $woNo = trim((string)($data['work_order_no'] ?? ''));
        $projectName = trim((string)($data['project_name'] ?? ''));
        $validFrom = trim((string)($data['valid_from'] ?? date('Y-m-d')));
        $validTo = trim((string)($data['valid_to'] ?? date('Y-m-d', strtotime('+1 year'))));
        $siteId = (int)($data['site_id'] ?? $this->siteId);
        $deptId = !empty($data['dept_id']) ? (int)$data['dept_id'] : null;
        $shift = trim((string)($data['shift'] ?? 'General (08:00–17:00)'));
        
        $areas = $data['allowed_areas'] ?? [];
        if (is_string($areas)) {
            $areas = json_decode($areas, true) ?: [$areas];
        }
        $areasJson = json_encode(array_values(array_filter((array)$areas)));

        if ($contractorId <= 0 || $woNo === '' || $projectName === '') {
            throw new InvalidArgumentException('Contractor ID, work order number and project name are required.');
        }

        $this->db->beginTransaction();
        try {
            if ($id > 0) {
                $stmt = $this->db->prepare("UPDATE contractor_work_orders 
                    SET work_order_no = ?, project_name = ?, site_id = ?, dept_id = ?, shift = ?, allowed_areas = ?, valid_from = ?, valid_to = ?
                    WHERE id = ?");
                $stmt->execute([$woNo, $projectName, $siteId, $deptId, $shift, $areasJson, $validFrom, $validTo, $id]);
                $this->audit('Updated work order', $woNo, "Work order {$woNo} details updated");
                $woId = $id;
            } else {
                $stmt = $this->db->prepare("INSERT INTO contractor_work_orders 
                    (contractor_id, work_order_no, project_name, site_id, dept_id, shift, allowed_areas, valid_from, valid_to, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Draft')");
                $stmt->execute([$contractorId, $woNo, $projectName, $siteId, $deptId, $shift, $areasJson, $validFrom, $validTo]);
                $woId = (int)$this->db->lastInsertId();
                $this->audit('Created work order', $woNo, "New work order {$woNo} created for contractor #{$contractorId}");
            }

            $this->db->commit();
            return [
                'success' => true,
                'message' => $id > 0 ? 'Work order updated successfully.' : 'Work order created successfully.',
                'data'    => ['id' => $woId]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function requestAuthorisation(array $data): array
    {
        $woId = (int)($data['id'] ?? ($data['work_order_id'] ?? 0));
        if ($woId <= 0) throw new InvalidArgumentException('Work order ID is required.');

        $stmt = $this->db->prepare("SELECT wo.*, c.company_name FROM contractor_work_orders wo JOIN contractors c ON wo.contractor_id = c.id WHERE wo.id = ? LIMIT 1");
        $stmt->execute([$woId]);
        $wo = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$wo) throw new RuntimeException('Work order not found.');

        if ($wo['status'] === 'Authorised') {
            return ['success' => true, 'message' => 'This work order is already authorised.'];
        }

        $this->db->beginTransaction();
        try {
            $up = $this->db->prepare("UPDATE contractor_work_orders SET status = 'Pending authorisation' WHERE id = ?");
            $up->execute([$woId]);

            $this->routeWorkOrderApproval($woId, (int)$wo['contractor_id'], $wo['company_name'], $wo['work_order_no'], (int)$wo['site_id'], (int)($wo['dept_id'] ?? 0));

            $this->audit('Requested authorisation', $wo['work_order_no'], "Authorisation routed for work order {$wo['work_order_no']}");
            $this->db->commit();

            return ['success' => true, 'message' => "Authorisation requested for work order {$wo['work_order_no']}."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function routeWorkOrderApproval(int $woId, int $contractorId, string $company, string $woNo, int $siteId, ?int $deptId): void
    {
        require_once __DIR__ . '/approvals.php';
        $approvalsApi = new ApprovalsApi($this->db);
        $approvalsApi->routeRequest([
            'entity_type'       => 'contractor_work_orders',
            'entity_id'         => $woId,
            'request_type'      => 'Contractor',
            'site_id'           => $siteId,
            'dept_id'           => $deptId ?: null,
            'purpose'           => "Contractor work order authorisation for {$company}",
            'requester_user_id' => (int)($this->actor['id'] ?? 1),
            'entity_ref'        => $woNo,
            'subject'           => "Contractor Work Order {$woNo} ({$company})"
        ]);
    }

    /* =========================================================================
       2. DOCUMENTS & UPLOADS
       ========================================================================= */

    private function uploadDocument(array $data): array
    {
        $contractorId = (int)($data['contractor_id'] ?? 0);
        $workOrderId = !empty($data['work_order_id']) ? (int)$data['work_order_id'] : null;
        $docType = trim((string)($data['doc_type'] ?? 'Work order'));
        $validUntil = !empty($data['valid_until']) ? trim((string)$data['valid_until']) : null;

        if ($contractorId <= 0) throw new InvalidArgumentException('Contractor ID is required.');
        if (!in_array($docType, ['Insurance', 'Licence', 'Work order', 'Other'], true)) {
            $docType = 'Other';
        }

        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('A valid document file upload is required.');
        }

        $file = $_FILES['file'];
        if ($file['size'] > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('Document exceeds maximum allowed size of 10 MB.');
        }

        // Validate MIME type vs Extension
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
        if (!in_array($ext, $allowedExts, true)) {
            throw new InvalidArgumentException('Invalid file extension. Allowed extensions: PDF, JPG, PNG.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png'];
        if (!in_array($mime, $allowedMimes, true)) {
            throw new InvalidArgumentException('Invalid file content MIME type: ' . $mime);
        }

        $filename = 'cdoc_' . $contractorId . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $destPath = __DIR__ . '/../uploads/contractors/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new RuntimeException('Failed to save uploaded document.');
        }
        $this->uploadedPaths[] = $destPath;

        $dbUrl = 'uploads/contractors/' . $filename;

        $stmt = $this->db->prepare("INSERT INTO contractor_documents 
            (contractor_id, work_order_id, doc_type, file_url, valid_until, uploaded_by) 
            VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$contractorId, $workOrderId, $docType, $dbUrl, $validUntil, (int)($this->actor['id'] ?? null)]);
        $docId = (int)$this->db->lastInsertId();

        $this->audit('Uploaded document', "DOC-{$docId}", "Uploaded {$docType} for contractor #{$contractorId}");
        $this->uploadedPaths = [];

        return [
            'success' => true,
            'message' => 'Document uploaded successfully.',
            'data'    => ['id' => $docId, 'file_url' => $dbUrl]
        ];
    }

    private function deleteDocument(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('Document ID is required.');

        $stmt = $this->db->prepare("SELECT * FROM contractor_documents WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) throw new RuntimeException('Document not found.');

        if (!empty($doc['file_url'])) {
            $path = __DIR__ . '/../' . ltrim($doc['file_url'], '/');
            if (is_file($path)) @unlink($path);
        }

        $this->db->prepare("DELETE FROM contractor_documents WHERE id = ?")->execute([$id]);
        $this->audit('Deleted document', "DOC-{$id}", "Deleted document {$doc['doc_type']}");

        return ['success' => true, 'message' => 'Document deleted successfully.'];
    }

    /* =========================================================================
       3. WORKERS & CARDS
       ========================================================================= */

    private function listWorkers(array $data = []): array
    {
        $search = trim((string)($data['search'] ?? ''));
        $contractorId = (int)($data['contractor_id'] ?? 0);
        $workOrderId = (int)($data['work_order_id'] ?? 0);
        $status = trim((string)($data['status'] ?? 'all'));

        $sql = "SELECT w.*, c.company_name, c.status AS company_status,
                    wo.work_order_no, wo.project_name, wo.status AS wo_status,
                    cwc.id AS card_id, cwc.card_no, cwc.status AS card_status, cwc.valid_until AS card_valid_until,
                    (SELECT status FROM safety_inductions WHERE entity_type = 'contractor_worker' AND entity_id = w.id AND valid_until >= CURDATE() ORDER BY id DESC LIMIT 1) AS induction_status
                FROM contractor_workers w
                JOIN contractors c ON w.contractor_id = c.id
                LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
                LEFT JOIN contractor_worker_cards cwc ON cwc.id = (
                    SELECT id FROM contractor_worker_cards WHERE worker_id = w.id ORDER BY (status = 'Active') DESC, id DESC LIMIT 1
                )";

        $where = [];
        $params = [];

        if ($contractorId > 0) {
            $where[] = "w.contractor_id = ?";
            $params[] = $contractorId;
        }
        if ($workOrderId > 0) {
            $where[] = "w.work_order_id = ?";
            $params[] = $workOrderId;
        }
        if ($status !== '' && $status !== 'all') {
            $where[] = "w.status = ?";
            $params[] = $status;
        }
        if ($search !== '') {
            $where[] = "(w.worker_name LIKE ? OR w.phone LIKE ? OR w.trade LIKE ? OR c.company_name LIKE ? OR cwc.card_no LIKE ?)";
            $term = "%{$search}%";
            $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term;
        }

        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY w.worker_name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['medical_display'] = !empty($r['medical_valid_until']) ? date('d M Y', strtotime($r['medical_valid_until'])) : '—';
            $r['card_valid_display'] = !empty($r['card_valid_until']) ? date('d M Y', strtotime($r['card_valid_until'])) : '—';
        }
        unset($r);

        return ['success' => true, 'data' => $rows];
    }

    private function getWorker(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) throw new InvalidArgumentException('Worker ID is required.');

        $stmt = $this->db->prepare("SELECT w.*, c.company_name, c.status AS company_status,
                wo.work_order_no, wo.project_name, wo.status AS wo_status, wo.valid_to AS wo_valid_to
            FROM contractor_workers w
            JOIN contractors c ON w.contractor_id = c.id
            LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
            WHERE w.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $w = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$w) throw new RuntimeException('Worker not found.');

        // Fetch Cards
        $cardStmt = $this->db->prepare("SELECT cwc.*, u.name AS issuer_name, wo.work_order_no 
            FROM contractor_worker_cards cwc 
            LEFT JOIN users u ON cwc.issued_by = u.id 
            LEFT JOIN contractor_work_orders wo ON cwc.work_order_id = wo.id 
            WHERE cwc.worker_id = ? 
            ORDER BY cwc.id DESC");
        $cardStmt->execute([$id]);
        $cards = $cardStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Safety Inductions
        $indStmt = $this->db->prepare("SELECT si.*, u.name AS officer_name 
            FROM safety_inductions si 
            LEFT JOIN users u ON si.officer_user_id = u.id 
            WHERE si.entity_type = 'contractor_worker' AND si.entity_id = ? 
            ORDER BY si.induction_date DESC, si.id DESC");
        $indStmt->execute([$id]);
        $inductions = $indStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch Gate Events
        $eventStmt = $this->db->prepare("SELECT e.*, g.gate_name, cwc.card_no 
            FROM contractor_gate_events e 
            LEFT JOIN gates g ON e.gate_id = g.id 
            LEFT JOIN contractor_worker_cards cwc ON e.card_id = cwc.id 
            WHERE e.worker_id = ? 
            ORDER BY e.created_at DESC LIMIT 30");
        $eventStmt->execute([$id]);
        $events = $eventStmt->fetchAll(PDO::FETCH_ASSOC);

        // Eligibility checklist
        $eligibility = contractor_worker_eligibility($this->db, $id);

        return [
            'success' => true,
            'data'    => [
                'worker'      => $w,
                'cards'       => $cards,
                'inductions'  => $inductions,
                'gate_events' => $events,
                'eligibility' => $eligibility
            ]
        ];
    }

    private function saveWorker(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $contractorId = (int)($data['contractor_id'] ?? 0);
        $workOrderId = !empty($data['work_order_id']) ? (int)$data['work_order_id'] : null;
        $name = trim((string)($data['worker_name'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));
        $trade = trim((string)($data['trade'] ?? 'General'));
        $idType = trim((string)($data['id_type'] ?? 'Aadhaar'));
        $rawIdNumber = trim((string)($data['id_number'] ?? ''));
        $medicalValid = !empty($data['medical_valid_until']) ? trim((string)$data['medical_valid_until']) : null;
        $bloodGroup = trim((string)($data['blood_group'] ?? ''));
        $emergency = trim((string)($data['emergency_contact'] ?? ''));

        if ($contractorId <= 0 || $name === '') {
            throw new InvalidArgumentException('Contractor and worker name are required.');
        }

        $idHash = null;
        $maskedId = null;
        if ($rawIdNumber !== '') {
            $idHash = contractor_id_hash($rawIdNumber);
            $maskedId = contractor_mask_id($idType, $rawIdNumber);

            // Duplicate detection check
            $chk = $this->db->prepare("SELECT id, worker_name, contractor_id FROM contractor_workers WHERE id_hash = ? AND id != ? LIMIT 1");
            $chk->execute([$idHash, $id]);
            $existing = $chk->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                throw new RuntimeException("Duplicate government ID detected: This ID already belongs to worker '{$existing['worker_name']}' (#{$existing['id']}).");
            }
        }

        $this->db->beginTransaction();
        try {
            if ($id > 0) {
                // If ID was not supplied on edit, preserve existing masked/hash
                if ($rawIdNumber === '') {
                    $stmt = $this->db->prepare("UPDATE contractor_workers 
                        SET contractor_id = ?, work_order_id = ?, worker_name = ?, phone = ?, trade = ?, id_type = ?,
                            medical_valid_until = ?, blood_group = ?, emergency_contact = ?, updated_at = NOW()
                        WHERE id = ?");
                    $stmt->execute([$contractorId, $workOrderId, $name, $phone, $trade, $idType, $medicalValid, $bloodGroup, $emergency, $id]);
                } else {
                    $stmt = $this->db->prepare("UPDATE contractor_workers 
                        SET contractor_id = ?, work_order_id = ?, worker_name = ?, phone = ?, trade = ?, id_type = ?,
                            id_proof_masked = ?, id_hash = ?, medical_valid_until = ?, blood_group = ?, emergency_contact = ?, updated_at = NOW()
                        WHERE id = ?");
                    $stmt->execute([$contractorId, $workOrderId, $name, $phone, $trade, $idType, $maskedId, $idHash, $medicalValid, $bloodGroup, $emergency, $id]);
                }
                $this->audit('Updated worker', $name, "Updated worker #{$id} ({$name})");
                $workerId = $id;
            } else {
                $stmt = $this->db->prepare("INSERT INTO contractor_workers 
                    (contractor_id, work_order_id, worker_name, phone, trade, id_type, id_proof_masked, id_hash, medical_valid_until, blood_group, emergency_contact, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Outside')");
                $stmt->execute([$contractorId, $workOrderId, $name, $phone, $trade, $idType, $maskedId, $idHash, $medicalValid, $bloodGroup, $emergency]);
                $workerId = (int)$this->db->lastInsertId();
                $this->audit('Created worker', $name, "Added worker {$name} for contractor #{$contractorId}");
            }

            // Handle optional photo upload bundled with request
            if (!empty($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
                $photoUrl = $this->processPhotoUpload($_FILES['photo'], $workerId);
                $this->db->prepare("UPDATE contractor_workers SET photo_url = ? WHERE id = ?")->execute([$photoUrl, $workerId]);
            }

            $this->db->commit();
            return [
                'success' => true,
                'message' => $id > 0 ? 'Worker details updated.' : 'Worker created successfully.',
                'data'    => ['id' => $workerId]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function uploadPhoto(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? ($data['id'] ?? 0));
        if ($workerId <= 0) throw new InvalidArgumentException('Worker ID is required.');

        if (empty($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Valid photo file upload is required.');
        }

        $photoUrl = $this->processPhotoUpload($_FILES['photo'], $workerId);
        $this->db->prepare("UPDATE contractor_workers SET photo_url = ? WHERE id = ?")->execute([$photoUrl, $workerId]);
        $this->audit('Updated worker photo', "WRK-{$workerId}", "Updated photo for worker #{$workerId}");

        return [
            'success' => true,
            'message' => 'Worker photo uploaded successfully.',
            'data'    => ['photo_url' => $photoUrl]
        ];
    }

    private function processPhotoUpload(array $file, int $workerId): string
    {
        if ($file['size'] > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('Photo file size must not exceed 2 MB.');
        }
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            throw new InvalidArgumentException('Photo must be in JPG or PNG format.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new InvalidArgumentException('Invalid photo MIME type.');
        }

        $filename = 'wphoto_' . $workerId . '_' . date('Ymd_His') . '.' . $ext;
        $destPath = __DIR__ . '/../uploads/contractor-photos/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new RuntimeException('Failed to store worker photo.');
        }
        $this->uploadedPaths[] = $destPath;
        return 'uploads/contractor-photos/' . $filename;
    }

    private function blockWorker(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        if ($id <= 0 || $reason === '') {
            throw new InvalidArgumentException('Worker ID and block reason are required.');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT worker_name FROM contractor_workers WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $w = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$w) throw new RuntimeException('Worker not found.');

            $up = $this->db->prepare("UPDATE contractor_workers SET status = 'Blocked', block_reason = ?, blocked_by = ?, blocked_at = NOW(), updated_at = NOW() WHERE id = ?");
            $up->execute([$reason, (int)($this->actor['id'] ?? null), $id]);

            // Suspend active worker cards
            $this->db->prepare("UPDATE contractor_worker_cards SET status = 'Suspended', revoked_reason = ? WHERE worker_id = ? AND status = 'Active'")
                ->execute(["Worker blocked: {$reason}", $id]);

            $this->audit('Blocked worker', $w['worker_name'], $reason);
            $this->db->commit();

            return ['success' => true, 'message' => "Worker {$w['worker_name']} has been blocked."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function unblockWorker(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? 'Unblocked by supervisor'));
        if ($id <= 0) throw new InvalidArgumentException('Worker ID is required.');

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT worker_name FROM contractor_workers WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $w = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$w) throw new RuntimeException('Worker not found.');

            $up = $this->db->prepare("UPDATE contractor_workers SET status = 'Outside', block_reason = NULL, blocked_by = NULL, blocked_at = NULL, updated_at = NOW() WHERE id = ?");
            $up->execute([$id]);

            $this->audit('Unblocked worker', $w['worker_name'], $reason);
            $this->db->commit();

            return ['success' => true, 'message' => "Worker {$w['worker_name']} has been unblocked."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function recordInduction(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? ($data['id'] ?? 0));
        $date = trim((string)($data['induction_date'] ?? date('Y-m-d')));
        $validUntil = trim((string)($data['valid_until'] ?? date('Y-m-d', strtotime('+1 year'))));
        $helmet = !empty($data['ppe_helmet']) ? 1 : 0;
        $shoes = !empty($data['ppe_shoes']) ? 1 : 0;
        $vest = !empty($data['ppe_vest']) ? 1 : 0;
        $goggles = !empty($data['ppe_goggles']) ? 1 : 0;
        $ackBy = trim((string)($data['acknowledged_by'] ?? ''));

        if ($workerId <= 0) throw new InvalidArgumentException('Worker ID is required.');

        $stmtW = $this->db->prepare("SELECT w.worker_name, wo.site_id FROM contractor_workers w LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id WHERE w.id = ? LIMIT 1");
        $stmtW->execute([$workerId]);
        $w = $stmtW->fetch(PDO::FETCH_ASSOC);
        if (!$w) throw new RuntimeException('Worker not found.');

        $siteId = (int)($w['site_id'] ?: $this->siteId);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("INSERT INTO safety_inductions 
                (entity_type, entity_id, site_id, induction_date, valid_until, ppe_helmet, ppe_shoes, ppe_vest, ppe_goggles, acknowledged_by, officer_user_id, status)
                VALUES ('contractor_worker', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Passed')");
            $stmt->execute([$workerId, $siteId, $date, $validUntil, $helmet, $shoes, $vest, $goggles, $ackBy ?: $w['worker_name'], (int)($this->actor['id'] ?? null)]);
            $indId = (int)$this->db->lastInsertId();

            $this->audit('Recorded safety induction', "IND-{$indId}", "Safety induction recorded for worker {$w['worker_name']}");
            $this->db->commit();

            return [
                'success' => true,
                'message' => 'Safety induction recorded successfully (Passed).',
                'data'    => ['id' => $indId]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function checkEligibility(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? ($data['id'] ?? 0));
        if ($workerId <= 0) throw new InvalidArgumentException('Worker ID is required.');
        $res = contractor_worker_eligibility($this->db, $workerId);
        return ['success' => true, 'data' => $res];
    }

    private function issueCard(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? ($data['id'] ?? 0));
        if ($workerId <= 0) throw new InvalidArgumentException('Worker ID is required.');

        $eligibility = contractor_worker_eligibility($this->db, $workerId);
        if (!$eligibility['eligible']) {
            $reasons = implode('; ', $eligibility['failing_reasons']);
            throw new RuntimeException("Worker is not eligible for an ID card: {$reasons}");
        }

        $this->db->beginTransaction();
        try {
            // Revoke any existing Active card
            $this->db->prepare("UPDATE contractor_worker_cards SET status = 'Revoked', revoked_reason = 'Superseded by new card issue' WHERE worker_id = ? AND status = 'Active'")
                ->execute([$workerId]);

            $year = date('y');
            $counterVal = next_counter($this->db, 'wc_' . $year);
            $cardNo = 'WC-' . $year . '-' . str_pad((string)$counterVal, 4, '0', STR_PAD_LEFT);
            $qrPayload = 'GD|WC|' . $cardNo;

            $validFrom = date('Y-m-d');
            $validUntil = $eligibility['max_card_validity'] ?: date('Y-m-d', strtotime('+1 year'));

            $ins = $this->db->prepare("INSERT INTO contractor_worker_cards 
                (card_no, worker_id, work_order_id, valid_from, valid_until, status, qr_payload, print_count, issued_by, issued_at)
                VALUES (?, ?, ?, ?, ?, 'Active', ?, 0, ?, NOW())");
            $ins->execute([$cardNo, $workerId, $eligibility['work_order_id'], $validFrom, $validUntil, $qrPayload, (int)($this->actor['id'] ?? null)]);
            $cardId = (int)$this->db->lastInsertId();

            $this->audit('Issued worker card', $cardNo, "Issued worker ID card {$cardNo} for {$eligibility['worker_name']}");
            $this->db->commit();

            return [
                'success' => true,
                'message' => "Worker ID Card {$cardNo} issued successfully.",
                'data'    => [
                    'id'          => $cardId,
                    'card_no'     => $cardNo,
                    'valid_until' => $validUntil,
                    'qr_payload'  => $qrPayload
                ]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function revokeCard(array $data): array
    {
        $cardId = (int)($data['card_id'] ?? ($data['id'] ?? 0));
        $cardNo = trim((string)($data['card_no'] ?? ''));
        $reason = trim((string)($data['reason'] ?? ''));

        if ($reason === '') throw new InvalidArgumentException('A reason is required to revoke an ID card.');

        $this->db->beginTransaction();
        try {
            if ($cardId > 0) {
                $stmt = $this->db->prepare("SELECT * FROM contractor_worker_cards WHERE id = ? FOR UPDATE");
                $stmt->execute([$cardId]);
            } else {
                $stmt = $this->db->prepare("SELECT * FROM contractor_worker_cards WHERE card_no = ? FOR UPDATE");
                $stmt->execute([$cardNo]);
            }
            $card = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$card) throw new RuntimeException('Card not found.');

            $up = $this->db->prepare("UPDATE contractor_worker_cards SET status = 'Revoked', revoked_reason = ? WHERE id = ?");
            $up->execute([$reason, (int)$card['id']]);

            $this->audit('Revoked worker card', $card['card_no'], $reason);
            $this->db->commit();

            return ['success' => true, 'message' => "Card {$card['card_no']} has been revoked."];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function replaceCard(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? 0);
        $oldCardId = (int)($data['card_id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? 'Card replacement'));

        if ($reason === '') throw new InvalidArgumentException('Replacement reason is required.');
        if ($workerId <= 0 && $oldCardId <= 0) throw new InvalidArgumentException('Worker ID or Card ID is required.');

        $this->db->beginTransaction();
        try {
            if ($oldCardId > 0) {
                $stmt = $this->db->prepare("SELECT * FROM contractor_worker_cards WHERE id = ? FOR UPDATE");
                $stmt->execute([$oldCardId]);
            } else {
                $stmt = $this->db->prepare("SELECT * FROM contractor_worker_cards WHERE worker_id = ? AND status = 'Active' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $stmt->execute([$workerId]);
            }
            $oldCard = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$oldCard) throw new RuntimeException('Previous card not found to replace.');

            $workerId = (int)$oldCard['worker_id'];

            // Eligibility check
            $eligibility = contractor_worker_eligibility($this->db, $workerId);
            if (!$eligibility['eligible']) {
                $reasons = implode('; ', $eligibility['failing_reasons']);
                throw new RuntimeException("Worker is not eligible for card replacement: {$reasons}");
            }

            $year = date('y');
            $counterVal = next_counter($this->db, 'wc_' . $year);
            $newCardNo = 'WC-' . $year . '-' . str_pad((string)$counterVal, 4, '0', STR_PAD_LEFT);
            $qrPayload = 'GD|WC|' . $newCardNo;

            $validFrom = date('Y-m-d');
            $validUntil = $eligibility['max_card_validity'] ?: date('Y-m-d', strtotime('+1 year'));

            // Insert new card
            $ins = $this->db->prepare("INSERT INTO contractor_worker_cards 
                (card_no, worker_id, work_order_id, valid_from, valid_until, status, qr_payload, print_count, issued_by, issued_at)
                VALUES (?, ?, ?, ?, ?, 'Active', ?, 0, ?, NOW())");
            $ins->execute([$newCardNo, $workerId, $eligibility['work_order_id'], $validFrom, $validUntil, $qrPayload, (int)($this->actor['id'] ?? null)]);
            $newCardId = (int)$this->db->lastInsertId();

            // Revoke old card linking replaced_by_card_id
            $this->db->prepare("UPDATE contractor_worker_cards SET status = 'Revoked', revoked_reason = ?, replaced_by_card_id = ? WHERE id = ?")
                ->execute(["Replaced: {$reason}", $newCardId, (int)$oldCard['id']]);

            $this->audit('Replaced worker card', $newCardNo, "Replaced old card {$oldCard['card_no']} with {$newCardNo} ({$reason})");
            $this->db->commit();

            return [
                'success' => true,
                'message' => "Card replaced successfully. New card number: {$newCardNo}.",
                'data'    => [
                    'id'          => $newCardId,
                    'card_no'     => $newCardNo,
                    'old_card_no' => $oldCard['card_no']
                ]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /* =========================================================================
       4. BULK IMPORT (CSV)
       ========================================================================= */

    private function importTemplate(): array
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="contractor_workers_template.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM
        fputcsv($out, [
            'worker_name',
            'phone',
            'id_type',
            'id_number',
            'trade',
            'work_order_no',
            'medical_valid_until',
            'blood_group',
            'emergency_contact'
        ]);
        fputcsv($out, [
            'Ramesh Kumar Gaikwad',
            '9822012345',
            'Aadhaar',
            '4521 8890 1234',
            'Electrician',
            'WO-2026-01',
            date('Y-m-d', strtotime('+1 year')),
            'O+',
            'Sunita Gaikwad - 9822054321'
        ]);
        fclose($out);
        exit;
    }

    private function parseUploadedCsv(): array
    {
        if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Please upload a valid CSV file.');
        }

        $file = $_FILES['file'];
        if ($file['size'] > 2 * 1024 * 1024) {
            throw new InvalidArgumentException('File size exceeds the 2 MB limit.');
        }

        $handle = fopen($file['tmp_name'], 'r');
        if (!$handle) throw new RuntimeException('Unable to open CSV file.');

        // Strip UTF-8 BOM
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        $headers = fgetcsv($handle);
        if (!$headers) {
            fclose($handle);
            throw new InvalidArgumentException('CSV file is empty.');
        }

        $headers = array_map(fn($h) => strtolower(trim(preg_replace('/[^A-Za-z0-9_]/', '', $h))), $headers);
        $expected = ['worker_name', 'phone', 'id_type', 'id_number', 'trade', 'work_order_no', 'medical_valid_until', 'blood_group', 'emergency_contact'];

        $rows = [];
        $lineNum = 1;
        while (($row = fgetcsv($handle)) !== false) {
            $lineNum++;
            if (empty(array_filter($row))) continue;
            if (count($rows) >= 500) break; // Max 500 rows

            $assoc = [];
            foreach ($headers as $idx => $key) {
                $assoc[$key] = trim((string)($row[$idx] ?? ''));
            }
            $assoc['_line'] = $lineNum;
            $rows[] = $assoc;
        }
        fclose($handle);

        return $rows;
    }

    private function importValidate(): array
    {
        $rows = $this->parseUploadedCsv();
        if (empty($rows)) {
            return ['success' => false, 'message' => 'No valid data rows found in CSV file.'];
        }

        // Cache existing work orders and ID hashes
        $woMap = $this->db->query("SELECT work_order_no, id, contractor_id, status FROM contractor_work_orders")->fetchAll(PDO::FETCH_ASSOC);
        $wos = [];
        foreach ($woMap as $w) $wos[strtoupper(trim($w['work_order_no']))] = $w;

        $existingHashes = $this->db->query("SELECT id_hash FROM contractor_workers WHERE id_hash IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $seenHashes = array_fill_keys($existingHashes, true);

        $results = [];
        $validCount = 0;
        $invalidCount = 0;

        foreach ($rows as $r) {
            $errs = [];
            $name = $r['worker_name'] ?? '';
            $woNo = strtoupper(trim($r['work_order_no'] ?? ''));
            $idNum = $r['id_number'] ?? '';
            $idType = $r['id_type'] ?? 'Aadhaar';
            $med = $r['medical_valid_until'] ?? '';

            if ($name === '') $errs[] = 'Worker name missing.';
            if ($woNo === '' || !isset($wos[$woNo])) {
                $errs[] = "Work order '{$r['work_order_no']}' does not exist.";
            }

            if ($idNum !== '') {
                $hash = contractor_id_hash($idNum);
                if (isset($seenHashes[$hash])) {
                    $errs[] = "Duplicate ID number (already registered in system or CSV).";
                } else {
                    $seenHashes[$hash] = true;
                }
            }

            if ($med !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $med)) {
                $errs[] = 'Medical expiry must be YYYY-MM-DD.';
            }

            $ok = empty($errs);
            if ($ok) $validCount++; else $invalidCount++;

            $results[] = [
                'line'      => $r['_line'],
                'name'      => $name,
                'trade'     => $r['trade'] ?? '',
                'wo'        => $woNo,
                'valid'     => $ok,
                'reasons'   => $errs,
                'data'      => $r
            ];
        }

        return [
            'success'      => true,
            'total_rows'   => count($rows),
            'valid_count'  => $validCount,
            'invalid_count'=> $invalidCount,
            'summary_text' => "{$validCount} rows OK, {$invalidCount} need fixing",
            'rows'         => $results
        ];
    }

    private function importCommit(array $data): array
    {
        $rowsJson = $data['rows'] ?? '[]';
        $rows = is_array($rowsJson) ? $rowsJson : json_decode($rowsJson, true);
        if (empty($rows)) {
            throw new InvalidArgumentException('No valid rows provided to import.');
        }

        $woMap = $this->db->query("SELECT work_order_no, id, contractor_id FROM contractor_work_orders")->fetchAll(PDO::FETCH_ASSOC);
        $wos = [];
        foreach ($woMap as $w) $wos[strtoupper(trim($w['work_order_no']))] = $w;

        $existingHashes = $this->db->query("SELECT id_hash FROM contractor_workers WHERE id_hash IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $seenHashes = array_fill_keys($existingHashes, true);

        $insertedCount = 0;
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("INSERT INTO contractor_workers 
                (contractor_id, work_order_id, worker_name, phone, trade, id_type, id_proof_masked, id_hash, medical_valid_until, blood_group, emergency_contact, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Outside')");

            foreach ($rows as $item) {
                $r = $item['data'] ?? $item;
                $name = trim((string)($r['worker_name'] ?? ''));
                $woNo = strtoupper(trim((string)($r['work_order_no'] ?? '')));
                if ($name === '' || !isset($wos[$woNo])) continue;

                $woInfo = $wos[$woNo];
                $idNum = trim((string)($r['id_number'] ?? ''));
                $idType = trim((string)($r['id_type'] ?? 'Aadhaar'));
                $idHash = null;
                $idMasked = null;

                if ($idNum !== '') {
                    $idHash = contractor_id_hash($idNum);
                    if (isset($seenHashes[$idHash])) continue; // Skip duplicate
                    $seenHashes[$idHash] = true;
                    $idMasked = contractor_mask_id($idType, $idNum);
                }

                $phone = trim((string)($r['phone'] ?? ''));
                $trade = trim((string)($r['trade'] ?? 'General'));
                $med = !empty($r['medical_valid_until']) ? trim((string)$r['medical_valid_until']) : null;
                $bg = trim((string)($r['blood_group'] ?? ''));
                $ec = trim((string)($r['emergency_contact'] ?? ''));

                $stmt->execute([
                    (int)$woInfo['contractor_id'],
                    (int)$woInfo['id'],
                    $name,
                    $phone,
                    $trade,
                    $idType,
                    $idMasked,
                    $idHash,
                    $med,
                    $bg,
                    $ec
                ]);
                $insertedCount++;
            }

            $this->audit('Bulk imported workers', "IMPORT-{$insertedCount}", "Imported {$insertedCount} workers from CSV");
            $this->db->commit();

            return [
                'success' => true,
                'message' => "Successfully imported {$insertedCount} workers.",
                'data'    => ['count' => $insertedCount]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /* =========================================================================
       5. SUMMARY STATS & GATE LOG
       ========================================================================= */

    private function summary(): array
    {
        // 1. Active contractor companies
        $stmtCo = $this->db->query("SELECT COUNT(*) FROM contractors WHERE status = 'Active'");
        $activeCompanies = (int)$stmtCo->fetchColumn();

        // 2. Workers on site now (status = 'Inside')
        $stmtInside = $this->db->query("SELECT COUNT(*) FROM contractor_workers WHERE status = 'Inside'");
        $workersInside = (int)$stmtInside->fetchColumn();

        // 3. Documents expiring within 30 days (contractor_documents, work orders, worker medicals counted once each)
        // Group by distinct logical entity to avoid double counting
        $stmtDocExp = $this->db->query("SELECT 
            (SELECT COUNT(*) FROM contractor_documents WHERE valid_until IS NOT NULL AND valid_until BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))
            + (SELECT COUNT(*) FROM contractor_work_orders WHERE status IN ('Authorised', 'Draft', 'Pending authorisation') AND valid_to BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))
            + (SELECT COUNT(*) FROM contractor_workers WHERE medical_valid_until IS NOT NULL AND medical_valid_until BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))
        AS total_expiring");
        $expiringCount = (int)$stmtDocExp->fetchColumn();

        // 4. Blocked workers (worker status = 'Blocked' OR company status = 'Suspended')
        $stmtBlocked = $this->db->query("SELECT COUNT(DISTINCT w.id) 
            FROM contractor_workers w 
            JOIN contractors c ON w.contractor_id = c.id 
            WHERE w.status = 'Blocked' OR c.status = 'Suspended'");
        $blockedWorkers = (int)$stmtBlocked->fetchColumn();

        return [
            'success' => true,
            'data'    => [
                'active_companies'   => $activeCompanies,
                'workers_on_site'    => $workersInside,
                'documents_expiring' => $expiringCount,
                'blocked_workers'    => $blockedWorkers
            ]
        ];
    }

    private function listGateEvents(array $data): array
    {
        $dateFrom = trim((string)($data['date_from'] ?? ''));
        $dateTo = trim((string)($data['date_to'] ?? ''));
        $companyId = (int)($data['company_id'] ?? 0);
        $eventType = trim((string)($data['event_type'] ?? 'all'));
        $gateId = (int)($data['gate_id'] ?? 0);
        $search = trim((string)($data['search'] ?? ''));

        $sql = "SELECT e.*, w.worker_name, w.phone AS worker_phone, w.trade, w.photo_url,
                    c.company_name,
                    cwc.card_no,
                    g.gate_name,
                    u.name AS guard_user_name,
                    uexc.name AS exception_by_name
                FROM contractor_gate_events e
                JOIN contractor_workers w ON e.worker_id = w.id
                JOIN contractors c ON w.contractor_id = c.id
                LEFT JOIN contractor_worker_cards cwc ON e.card_id = cwc.id
                LEFT JOIN gates g ON e.gate_id = g.id
                LEFT JOIN users u ON e.guard_user_id = u.id
                LEFT JOIN users uexc ON e.exception_by = uexc.id";

        $where = [];
        $params = [];

        if ($dateFrom !== '' && $dateTo !== '') {
            $where[] = "DATE(e.created_at) BETWEEN ? AND ?";
            $params[] = $dateFrom; $params[] = $dateTo;
        } elseif ($dateFrom !== '') {
            $where[] = "DATE(e.created_at) >= ?";
            $params[] = $dateFrom;
        } elseif ($dateTo !== '') {
            $where[] = "DATE(e.created_at) <= ?";
            $params[] = $dateTo;
        }

        if ($companyId > 0) {
            $where[] = "w.contractor_id = ?";
            $params[] = $companyId;
        }
        if ($eventType !== '' && $eventType !== 'all') {
            $where[] = "e.event_type = ?";
            $params[] = $eventType;
        }
        if ($gateId > 0) {
            $where[] = "e.gate_id = ?";
            $params[] = $gateId;
        }
        if ($search !== '') {
            $where[] = "(w.worker_name LIKE ? OR c.company_name LIKE ? OR cwc.card_no LIKE ? OR e.vehicle_number LIKE ?)";
            $term = "%{$search}%";
            $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term;
        }

        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY e.created_at DESC LIMIT 100";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $r['time_display'] = date('H:i', strtotime($r['created_at']));
            $r['date_display'] = date('d M Y', strtotime($r['created_at']));
        }
        unset($r);

        return ['success' => true, 'data' => $rows];
    }

    /* =========================================================================
       6. GATE OPERATIONS (LOOKUP, ENTRY, EXIT, EXCEPTION)
       ========================================================================= */

    private function gateLookup(array $data): array
    {
        $q = trim((string)($data['q'] ?? ($data['code'] ?? '')));
        if ($q === '') throw new InvalidArgumentException('Card number or QR payload is required.');

        // Extract card_no: support raw WC-26-0001 or GD|WC|WC-26-0001
        if (preg_match('/(?:GD\|WC\|)?(WC-\d{2}-\d+)/i', $q, $m)) {
            $cardNo = strtoupper($m[1]);
        } else {
            // Reject any IN-/OUT-/GP- code with clear message
            if (preg_match('/^(GP|IN|OUT)-\d{2}-\d+/i', $q)) {
                throw new InvalidArgumentException("Code '{$q}' is not a contractor worker card. Please use the appropriate visitor or material lookup.");
            }
            throw new InvalidArgumentException("Invalid contractor card number '{$q}'. Expected format WC-yy-nnnn.");
        }

        $stmt = $this->db->prepare("SELECT cwc.*, 
                w.id AS worker_id, w.worker_name, w.phone, w.photo_url, w.trade, w.id_proof_masked, w.medical_valid_until, w.status AS worker_status, w.block_reason,
                c.id AS contractor_id, c.company_name, c.status AS company_status,
                wo.id AS work_order_id, wo.work_order_no, wo.project_name, wo.status AS wo_status, wo.valid_to AS wo_valid_to, wo.allowed_areas
            FROM contractor_worker_cards cwc
            JOIN contractor_workers w ON cwc.worker_id = w.id
            JOIN contractors c ON w.contractor_id = c.id
            JOIN contractor_work_orders wo ON cwc.work_order_id = wo.id
            WHERE cwc.card_no = ? LIMIT 1");
        $stmt->execute([$cardNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException("No worker card found matching '{$cardNo}'.");
        }

        $today = date('Y-m-d');
        $checks = [];
        $failedChecks = [];

        // 1. Card status & validity
        $cardActive = ($row['status'] === 'Active');
        $cardInDate = (!empty($row['valid_until']) && $row['valid_until'] >= $today);
        $cardOk = $cardActive && $cardInDate;
        $cardReason = $cardOk ? "Card {$cardNo} Active (valid until " . date('d M Y', strtotime($row['valid_until'])) . ")" : (
            !$cardActive ? "Card status is '{$row['status']}' (" . ($row['revoked_reason'] ?: 'Inactive') . ")" : "Card expired on " . date('d M Y', strtotime($row['valid_until']))
        );
        $checks[] = ['name' => 'Worker Card Status', 'ok' => $cardOk, 'reason' => $cardReason];
        if (!$cardOk) $failedChecks[] = $cardReason;

        // 2. Contractor company Active
        $coActive = ($row['company_status'] === 'Active');
        $coReason = $coActive ? "Contractor {$row['company_name']} is Active" : "Contractor {$row['company_name']} is Suspended";
        $checks[] = ['name' => 'Contractor Company Status', 'ok' => $coActive, 'reason' => $coReason];
        if (!$coActive) $failedChecks[] = $coReason;

        // 3. Work order Authorised & In Date & Not Suspended
        $woOk = ($row['wo_status'] === 'Authorised') && (!empty($row['wo_valid_to']) && $row['wo_valid_to'] >= $today);
        $woReason = $woOk ? "Work order {$row['work_order_no']} is Authorised (valid until " . date('d M Y', strtotime($row['wo_valid_to'])) . ")" : (
            $row['wo_status'] !== 'Authorised' ? "Work order {$row['work_order_no']} is '{$row['wo_status']}' (not Authorised)" : "Work order expired on " . date('d M Y', strtotime($row['wo_valid_to']))
        );
        $checks[] = ['name' => 'Work Order Authorisation', 'ok' => $woOk, 'reason' => $woReason];
        if (!$woOk) $failedChecks[] = $woReason;

        // 4. Worker not Blocked
        $notBlocked = ($row['worker_status'] !== 'Blocked');
        $blockReason = $notBlocked ? 'Worker is in good standing' : "Worker is Blocked: " . ($row['block_reason'] ?: 'Security restriction');
        $checks[] = ['name' => 'Worker Security Status', 'ok' => $notBlocked, 'reason' => $blockReason];
        if (!$notBlocked) $failedChecks[] = $blockReason;

        // 5. Medical valid
        $medOk = (!empty($row['medical_valid_until']) && $row['medical_valid_until'] >= $today);
        $medReason = $medOk ? "Medical fitness valid until " . date('d M Y', strtotime($row['medical_valid_until'])) : 'Medical certificate expired or missing';
        $checks[] = ['name' => 'Medical Fitness Certificate', 'ok' => $medOk, 'reason' => $medReason, 'is_medical' => true];
        if (!$medOk) $failedChecks[] = $medReason;

        // 6. Safety Induction Passed & Valid
        $stmtInd = $this->db->prepare("SELECT * FROM safety_inductions 
            WHERE entity_type = 'contractor_worker' AND entity_id = ? AND status = 'Passed' AND valid_until >= ? 
            ORDER BY valid_until DESC LIMIT 1");
        $stmtInd->execute([(int)$row['worker_id'], $today]);
        $hasInd = (bool)$stmtInd->fetch();
        $indReason = $hasInd ? 'Safety induction Passed and in date' : 'Safety induction not completed or expired';
        $checks[] = ['name' => 'EHS Safety Induction', 'ok' => $hasInd, 'reason' => $indReason, 'is_induction' => true];
        if (!$hasInd) $failedChecks[] = $indReason;

        // 7. Presence status (Already inside?)
        $isInside = ($row['worker_status'] === 'Inside');
        if ($isInside) {
            $checks[] = ['name' => 'On-site Presence', 'ok' => true, 'reason' => 'Worker is currently marked Inside. (Offer Exit)'];
        }

        $allowed = empty($failedChecks) && !$isInside;
        $mainReason = !empty($failedChecks) ? $failedChecks[0] : '';

        // Check if eligible for Exception: only allowed for medical or induction failures
        $canException = false;
        if (!empty($failedChecks)) {
            $onlyMedOrInd = true;
            foreach ($checks as $chk) {
                if (!$chk['ok']) {
                    if (empty($chk['is_medical']) && empty($chk['is_induction'])) {
                        $onlyMedOrInd = false;
                        break;
                    }
                }
            }
            $canException = $onlyMedOrInd && $notBlocked && $coActive && $cardActive;
        }

        // Allowed areas formatting
        $areas = json_decode($row['allowed_areas'] ?? '[]', true);
        $allowedAreasList = is_array($areas) ? $areas : [];

        // Check available Contractor / Worker parking areas
        $parkingAreas = [];
        try {
            $stmtPa = $this->db->prepare("SELECT id, area_name, capacity,
                (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS used
                FROM parking_areas pa 
                WHERE pa.site_id = ? AND pa.is_active = 1 AND pa.area_type IN ('Contractor / Worker', 'Other')
                ORDER BY pa.area_name ASC");
            $stmtPa->execute([$this->siteId]);
            $parkingAreas = $stmtPa->fetchAll(PDO::FETCH_ASSOC);
            foreach ($parkingAreas as &$pa) {
                $pa['is_full'] = ((int)$pa['used'] >= (int)$pa['capacity']);
                $pa['label'] = "{$pa['area_name']} ({$pa['used']}/{$pa['capacity']})";
            }
            unset($pa);
        } catch (Throwable $e) {}

        return [
            'success' => true,
            'data'    => [
                'card_id'            => (int)$row['id'],
                'card_no'            => $row['card_no'],
                'worker_id'          => (int)$row['worker_id'],
                'worker_name'        => $row['worker_name'],
                'phone'              => $row['phone'],
                'photo_url'          => $row['photo_url'],
                'trade'              => $row['trade'],
                'id_proof_masked'    => $row['id_proof_masked'],
                'company_name'       => $row['company_name'],
                'work_order_no'      => $row['work_order_no'],
                'allowed_areas'      => $allowedAreasList,
                'is_inside'          => $isInside,
                'allowed'            => $allowed,
                'can_exception'      => $canException,
                'main_reason'        => $mainReason,
                'checks'             => $checks,
                'parking_areas'      => $parkingAreas
            ]
        ];
    }

    private function gateEntry(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? 0);
        $cardId = (int)($data['card_id'] ?? 0);
        $gateId = (int)($data['gate_id'] ?? 0);
        $vehicleNumber = vehicle_log_normalize_number($data['vehicle_number'] ?? null);
        $parkingAreaId = !empty($data['parking_area_id']) ? (int)$data['parking_area_id'] : null;
        $remarks = trim((string)($data['remarks'] ?? ''));

        if ($workerId <= 0 || $cardId <= 0) {
            throw new InvalidArgumentException('Worker ID and Card ID are required for gate entry.');
        }

        // Re-run checks on server side
        $lookup = $this->gateLookup(['q' => (string)($data['card_no'] ?? '')]);
        if (!$lookup['success'] || empty($lookup['data']['allowed'])) {
            $reason = $lookup['data']['main_reason'] ?? 'Entry conditions not satisfied.';
            // Log refusal event
            $this->logGateEvent($workerId, $cardId, 'Refused', $gateId, $vehicleNumber, $reason, $remarks);
            throw new RuntimeException("Gate entry refused: {$reason}");
        }

        $this->db->beginTransaction();
        try {
            // Update worker presence status to 'Inside'
            $this->db->prepare("UPDATE contractor_workers SET status = 'Inside', updated_at = NOW() WHERE id = ?")->execute([$workerId]);

            // Insert Entry event
            $this->logGateEvent($workerId, $cardId, 'Entry', $gateId, $vehicleNumber, null, $remarks);

            // Optional vehicle logging
            if ($vehicleNumber !== '') {
                $cardNo = $lookup['data']['card_no'];
                vehicle_log_enter($this->db, [
                    'vehicle_number'  => $vehicleNumber,
                    'vehicle_type'    => $data['vehicle_type'] ?? 'Two-wheeler',
                    'driver_name'     => $lookup['data']['worker_name'],
                    'site_id'         => $this->siteId,
                    'gate_id'         => $gateId,
                    'guard_user_id'   => (int)($this->actor['id'] ?? null),
                    'linked_ref'      => $cardNo,
                    'purpose'         => "Contractor worker entry ({$lookup['data']['company_name']})",
                    'parking_area_id' => $parkingAreaId
                ]);
            }

            $this->audit('Contractor entry', $lookup['data']['card_no'], "Worker {$lookup['data']['worker_name']} entered through gate #{$gateId}");
            $this->db->commit();

            return [
                'success' => true,
                'message' => "Entry recorded for {$lookup['data']['worker_name']}."
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function gateExit(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? 0);
        $cardId = (int)($data['card_id'] ?? 0);
        $gateId = (int)($data['gate_id'] ?? 0);
        $remarks = trim((string)($data['remarks'] ?? ''));

        if ($workerId <= 0) throw new InvalidArgumentException('Worker ID is required.');

        $stmt = $this->db->prepare("SELECT w.worker_name, w.status, cwc.card_no 
            FROM contractor_workers w 
            LEFT JOIN contractor_worker_cards cwc ON cwc.id = ? 
            WHERE w.id = ? LIMIT 1");
        $stmt->execute([$cardId, $workerId]);
        $w = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$w) throw new RuntimeException('Worker not found.');

        $this->db->beginTransaction();
        try {
            // Update presence to 'Outside'
            $this->db->prepare("UPDATE contractor_workers SET status = 'Outside', updated_at = NOW() WHERE id = ?")->execute([$workerId]);

            // Insert Exit event
            $this->logGateEvent($workerId, $cardId, 'Exit', $gateId, null, null, $remarks);

            // Close vehicle log if any
            if (!empty($w['card_no'])) {
                vehicle_log_exit($this->db, [
                    'linked_ref'         => $w['card_no'],
                    'site_id'            => $this->siteId,
                    'exit_gate_id'       => $gateId,
                    'exit_guard_user_id' => (int)($this->actor['id'] ?? null)
                ]);
            }

            $this->audit('Contractor exit', $w['card_no'] ?: "WRK-{$workerId}", "Worker {$w['worker_name']} exited through gate #{$gateId}");
            $this->db->commit();

            return [
                'success' => true,
                'message' => "Exit recorded for {$w['worker_name']}."
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function gateException(array $data): array
    {
        $workerId = (int)($data['worker_id'] ?? 0);
        $cardId = (int)($data['card_id'] ?? 0);
        $gateId = (int)($data['gate_id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ''));
        $vehicleNumber = vehicle_log_normalize_number($data['vehicle_number'] ?? null);

        if ($workerId <= 0 || $cardId <= 0 || $reason === '') {
            throw new InvalidArgumentException('Worker ID, Card ID and exception reason are required.');
        }

        // Exception check: only for medical or induction failures
        $lookup = $this->gateLookup(['card_id' => $cardId, 'q' => (string)($data['card_no'] ?? '')]);
        if (empty($lookup['data']['can_exception'])) {
            throw new RuntimeException('An entry exception cannot be granted for a Blocked worker, a Suspended company, or an Inactive card.');
        }

        $this->db->beginTransaction();
        try {
            // Update presence status to 'Inside'
            $this->db->prepare("UPDATE contractor_workers SET status = 'Inside', updated_at = NOW() WHERE id = ?")->execute([$workerId]);

            // Log Exception event
            $actorId = (int)($this->actor['id'] ?? null);
            $guardName = $this->actor['name'] ?? 'Guard';
            $stmt = $this->db->prepare("INSERT INTO contractor_gate_events 
                (worker_id, card_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, reasons, remarks, exception_by)
                VALUES (?, ?, 'Exception', ?, ?, ?, ?, ?, 'Authorised emergency exception', ?)");
            $stmt->execute([$workerId, $cardId, $gateId ?: null, $actorId, $guardName, $vehicleNumber ?: null, $reason, $actorId]);

            // Audit log
            $cardNo = $lookup['data']['card_no'];
            $this->audit('Contractor entry exception', $cardNo, "Entry exception authorised by {$guardName}: {$reason}");

            $this->db->commit();
            return [
                'success' => true,
                'message' => "Authorised exception recorded. Worker {$lookup['data']['worker_name']} marked Inside."
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function logGateEvent(int $workerId, ?int $cardId, string $eventType, ?int $gateId, ?string $vehicleNumber, ?string $reasons, ?string $remarks): void
    {
        $actorId = (int)($this->actor['id'] ?? null);
        $guardName = $this->actor['name'] ?? 'Security Officer';
        $stmt = $this->db->prepare("INSERT INTO contractor_gate_events 
            (worker_id, card_id, event_type, gate_id, guard_user_id, guard_name, vehicle_number, reasons, remarks)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $workerId,
            $cardId ?: null,
            $eventType,
            $gateId ?: null,
            $actorId,
            $guardName,
            $vehicleNumber ?: null,
            $reasons ?: null,
            $remarks ?: null
        ]);
    }

    /* =========================================================================
       7. AUDIT & UTILITIES
       ========================================================================= */

    private function audit(string $action, string $ref, ?string $reason): void
    {
        $stmt = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            (int)($this->actor['id'] ?? null),
            $this->actor['name'] ?? 'System',
            $this->actor['role'] ?? 'system',
            $action,
            $ref,
            $reason
        ]);
    }

    private function removeUploadedFiles(): void
    {
        foreach ($this->uploadedPaths as $p) {
            if (is_file($p)) @unlink($p);
        }
        $this->uploadedPaths = [];
    }
}

// Router & Direct Execution support
$api = new ContractorsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = (string)($data['action'] ?? 'summary');
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}


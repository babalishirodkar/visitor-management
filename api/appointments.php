<?php


if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class AppointmentsApi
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
            'list', 'get_appointments', 'get', 'get_appointment', 'options', 'get_options' => 'view',
            'create', 'save_appointment'   => 'create',
            'update', 'edit_appointment'   => 'edit',
            'cancel', 'cancel_appointment' => 'cancel',
            default                        => null,
        };

        if ($perm !== null && !can('appointments', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'list', 'get_appointments'     => $this->getAppointments($data),
                'get', 'get_appointment'       => $this->getAppointment($data),
                'create', 'save_appointment'   => $this->createAppointment($data),
                'update', 'edit_appointment'   => $this->updateAppointment($data),
                'cancel', 'cancel_appointment' => $this->cancelAppointment($data),
                'options', 'get_options'       => $this->getFormOptions($data),
                default                        => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("AppointmentsApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /**
     * List appointments from database with filters for date, site, host, status, and search
     */
    private function getAppointments(array $filters): array
    {
        // Appointments list shows only rows with is_walkin = 0 by default
        $isWalkin = isset($filters['is_walkin']) ? (int)$filters['is_walkin'] : 0;
        $where = ["a.is_walkin = {$isWalkin}"];
        $params = [];

        // Filter: Date
        if (!empty($filters['date'])) {
            $where[] = "a.scheduled_date = ?";
            $params[] = $filters['date'];
        }

        // Filter: Site
        $siteFilter = $filters['site_name'] ?? ($filters['site'] ?? '');
        if (!empty($siteFilter)) {
            $where[] = "s.site_name = ?";
            $params[] = $siteFilter;
        }

        // Filter: Host
        if (!empty($filters['host'])) {
            $where[] = "u.name LIKE ?";
            $params[] = "%" . $filters['host'] . "%";
        }

        // Filter: Status
        if (!empty($filters['status'])) {
            $where[] = "a.status = ?";
            $params[] = $filters['status'];
        }

        // Search: text across ref, visitor name, company, host
        if (!empty($filters['search'])) {
            $term = "%" . $filters['search'] . "%";
            $where[] = "(a.appointment_ref LIKE ? OR v.name LIKE ? OR v.company LIKE ? OR u.name LIKE ?)";
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $whereSql = implode(" AND ", $where);

        $sql = "SELECT 
                    a.id,
                    a.appointment_ref AS ref,
                    a.scheduled_date,
                    a.start_time,
                    a.duration,
                    a.purpose,
                    a.destination,
                    a.accompanying_count AS `group`,
                    a.vehicle_number AS vehicle,
                    a.status,
                    v.id AS visitor_id,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    v.email AS visitor_email,
                    vc.category_name AS visitor_category,
                    u.id AS host_id,
                    u.name AS host_name,
                    d.dept_name AS department_name,
                    s.site_name
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                JOIN users u ON a.host_user_id = u.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                WHERE {$whereSql}
                ORDER BY a.scheduled_date DESC, a.start_time DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Format for UI consumption
        $list = [];
        $totalCount = count($rows);
        $approvedCount = 0;
        $pendingCount = 0;
        $checkedInCount = 0;

        foreach ($rows as $r) {
            $st = $r['status'];
            $stLower = strtolower($st);

            if (in_array($stLower, ['approved', 'checked in'], true)) $approvedCount++;
            if (str_starts_with($stLower, 'pending')) $pendingCount++;
            if ($stLower === 'checked in') $checkedInCount++;

            $groupCount = (int)($r['group'] ?? 0);
            $visitorLabel = $r['visitor_name'];
            if ($groupCount > 1) {
                $visitorLabel .= " (+" . ($groupCount - 1) . ")";
            }

$whenDisplay = format_datetime($r['scheduled_date'] . ' ' . $r['start_time']);

            $list[] = [
                'id'           => (int)$r['id'],
                'ref'          => $r['ref'],
                'visitor'      => $visitorLabel,
                'raw_visitor'  => $r['visitor_name'],
                'company'      => $r['visitor_company'] ?: 'Self',
                'category'     => $r['visitor_category'] ?: 'Visitor',
                'phone'        => $r['visitor_phone'] ?: '',
                'email'        => $r['visitor_email'] ?: '',
                'host'         => $r['host_name'],
                'dept'         => $r['department_name'] ?: '',
                'site'         => $r['site_name'],
                'date'         => $r['scheduled_date'],
                'time'         => substr($r['start_time'], 0, 5),
                'when'         => $whenDisplay,
                'purpose'      => $r['purpose'],
                'destination'  => $r['destination'] ?: '',
                'group'        => max(1, $groupCount),
                'vehicle'      => $r['vehicle'] ?: '',
                'status'       => $st,
            ];
        }

        return [
            'success' => true,
            'data'    => $list,
            'summary' => [
                'total'       => $totalCount,
                'approved'    => $approvedCount,
                'pending'     => $pendingCount,
                'checked_in'  => $checkedInCount,
            ]
        ];
    }

    /**
     * Get a single appointment by reference or ID
     */
    private function getAppointment(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ($data['id'] ?? '')));
        if ($ref === '') {
            return ['success' => false, 'message' => 'Appointment reference is required'];
        }

        $sql = "SELECT 
                    a.*,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    v.email AS visitor_email,
                    v.id_proof_type,
                    v.id_proof_number,
                    vc.category_name AS visitor_category,
                    u.name AS host_name,
                    u.email AS host_email,
                    d.dept_name AS department_name,
                    s.site_name
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                JOIN users u ON a.host_user_id = u.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                WHERE a.appointment_ref = ? OR a.id = ?
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['success' => false, 'message' => 'Appointment not found'];
        }

        // Fetch audit history for this appointment
        $stmtHistory = $this->db->prepare("SELECT action, actor_name, actor_role, reason, created_at 
                                           FROM audit_logs 
                                           WHERE record_ref = ? 
                                           ORDER BY created_at DESC");
        $stmtHistory->execute([$row['appointment_ref']]);
        $history = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);

        // Fetch companion rows
        $stmtComps = $this->db->prepare("SELECT id, name, phone, id_proof_number FROM appointment_companions WHERE appointment_id = ? ORDER BY id ASC");
        $stmtComps->execute([(int)$row['id']]);
        $companions = $stmtComps->fetchAll(PDO::FETCH_ASSOC);

$whenDisplay = format_datetime($row['scheduled_date'] . ' ' . $row['start_time']);

        return [
            'success' => true,
            'data'    => [
                'id'               => (int)$row['id'],
                'ref'              => $row['appointment_ref'],
                'visitor'          => $row['visitor_name'],
                'company'          => $row['visitor_company'] ?: 'Self',
                'category'         => $row['visitor_category'] ?: 'Visitor',
                'phone'            => $row['visitor_phone'] ?: '',
                'email'            => $row['visitor_email'] ?: '',
                'id_proof_type'    => $row['id_proof_type'] ?: '',
                'id_proof_num'     => $row['id_proof_number'] ?: '',
                'host'             => $row['host_name'],
                'host_id'          => (int)$row['host_user_id'],
                'dept'             => $row['department_name'] ?: '',
                'dept_id'          => $row['dept_id'] ? (int)$row['dept_id'] : null,
                'site'             => $row['site_name'],
                'site_id'          => (int)$row['site_id'],
                'date'             => $row['scheduled_date'],
                'time'             => substr($row['start_time'], 0, 5),
                'duration'         => $row['duration'] ?: '1 hour',
                'when'             => $whenDisplay,
                'purpose'          => $row['purpose'],
                'destination'      => $row['destination'] ?: '',
                'group'            => max(1, (int)$row['accompanying_count']),
                'vehicle'          => $row['vehicle_number'] ?: '',
                'vehicle_type'     => $row['vehicle_type'] ?: '',
                'attached_doc_url' => $row['attached_doc_url'] ?: '',
                'notes'            => $row['notes'] ?: '',
                'companions'       => $companions,
                'status'           => $row['status'],
                'created_at'       => $row['created_at'],
                'history'          => $history,
            ]
        ];
    }

    /**
     * Create a new appointment
     */
    private function createAppointment(array $data): array
    {
        $visitorName = trim((string)($data['visitor'] ?? ($data['visitor_name'] ?? '')));
        $phone       = trim((string)($data['phone'] ?? ''));
        $email       = trim((string)($data['email'] ?? ''));
        $company     = trim((string)($data['company'] ?? 'Self')) ?: 'Self';
        $category    = trim((string)($data['category'] ?? ($data['category_id'] ?? '')));
        $purpose     = trim((string)($data['purpose'] ?? ''));
        $date        = trim((string)($data['date'] ?? date('Y-m-d')));
        $time        = trim((string)($data['time'] ?? '10:00'));
        $duration    = trim((string)($data['duration'] ?? '1 hour'));
        $destination = trim((string)($data['destination'] ?? ''));
        $groupSize   = max(1, (int)($data['group'] ?? 1));
        $vehicle     = trim((string)($data['vehicle'] ?? ($data['vehicle_number'] ?? '')));
        $vehicleType = !empty($data['vehicle_type']) ? trim((string)$data['vehicle_type']) : null;
        $notes       = !empty($data['notes']) ? trim((string)$data['notes']) : (!empty($data['remarks']) ? trim((string)$data['remarks']) : null);
        $attachedDoc = !empty($data['attached_doc_url']) ? trim((string)$data['attached_doc_url']) : (!empty($data['attached_doc']) ? trim((string)$data['attached_doc']) : (!empty($data['document_path']) ? trim((string)$data['document_path']) : null));

        // If visitor_id is sent, load that visitor directly and do not create/overwrite
        $visitorId = null;
        $sentVisitorId = (isset($data['visitor_id']) && trim((string)$data['visitor_id']) !== '') ? (int)$data['visitor_id'] : null;
        if ($sentVisitorId !== null) {
            $stmtVis = $this->db->prepare("SELECT v.*, vc.category_name, vc.requires_approval FROM visitors v LEFT JOIN visitor_categories vc ON v.category_id = vc.id WHERE v.id = ?");
            $stmtVis->execute([$sentVisitorId]);
            $existingVis = $stmtVis->fetch(PDO::FETCH_ASSOC);
            if (!$existingVis) {
                return ['success' => false, 'message' => "Visitor ID {$sentVisitorId} does not exist."];
            }
            $visitorId = (int)$existingVis['id'];
            $visitorName = $existingVis['name'];
            $company = $existingVis['company'] ?: $company;
            $phone = $existingVis['phone'] ?: $phone;
            $email = $existingVis['email'] ?: $email;
            if ($category === '' && !empty($existingVis['category_name'])) {
                $category = $existingVis['category_name'];
            }
            if (!empty($existingVis['category_id'])) {
                $categoryId = (int)$existingVis['category_id'];
                if (isset($existingVis['requires_approval'])) {
                    $requiresApproval = (int)$existingVis['requires_approval'];
                }
            }
        }

        if ($visitorName === '') {
            return ['success' => false, 'message' => 'Visitor name is required'];
        }
        if ($phone === '') {
            return ['success' => false, 'message' => 'Phone number is required'];
        }
        if ($purpose === '') {
            return ['success' => false, 'message' => 'Purpose of visit is required'];
        }

        // Active Watchlist check: block saving when action_to_take is "Deny entry"
        $wConds = [];
        $wParams = [];
        if ($visitorName !== '') {
            $wConds[] = "LOWER(TRIM(person_name)) = LOWER(TRIM(?))";
            $wParams[] = $visitorName;
        }
        if ($phone !== '') {
            $wConds[] = "(phone = ? AND phone != '')";
            $wParams[] = $phone;
        }
        if (!empty($wConds)) {
            $stmtWatch = $this->db->prepare("SELECT id, person_name, reason, action_to_take FROM watchlist WHERE status = 'Active' AND (" . implode(" OR ", $wConds) . ") LIMIT 1");
            $stmtWatch->execute($wParams);
            $watchMatch = $stmtWatch->fetch(PDO::FETCH_ASSOC);
            if ($watchMatch && strtolower(trim((string)$watchMatch['action_to_take'])) === 'deny entry') {
                return [
                    'success' => false,
                    'message' => "Appointment creation blocked: Visitor '{$watchMatch['person_name']}' is on the security watchlist with 'Deny entry' (Reason: {$watchMatch['reason']})."
                ];
            }
        }

        // Reject dates in the past
        if ($date < date('Y-m-d')) {
            return ['success' => false, 'message' => "Appointment date cannot be in the past ({$date})."];
        }

        // 1. Resolve Category ID - reject unknown category without fallback
        if ($category === '') {
            return ['success' => false, 'message' => 'Visitor category is required'];
        }
        $stmtCat = $this->db->prepare("SELECT id, category_name, requires_approval, requires_id_proof FROM visitor_categories WHERE category_name = ? OR id = ? LIMIT 1");
        $stmtCat->execute([$category, is_numeric($category) ? (int)$category : 0]);
        $catRow = $stmtCat->fetch(PDO::FETCH_ASSOC);
        if (!$catRow) {
            return ['success' => false, 'message' => "Invalid or unknown visitor category: '{$category}'."];
        }
        $categoryId = (int)$catRow['id'];
        $requiresApproval = (int)$catRow['requires_approval'];

        // 2. Resolve Site ID - reject unknown site without fallback
        $siteInput = trim((string)($data['site'] ?? ($data['site_id'] ?? '')));
        if ($siteInput === '') {
            $siteInput = $this->currentSiteName;
        }
        $stmtSite = $this->db->prepare("SELECT id, site_name, is_active FROM sites WHERE site_name = ? OR id = ? LIMIT 1");
        $stmtSite->execute([$siteInput, is_numeric($siteInput) ? (int)$siteInput : 0]);
        $siteRow = $stmtSite->fetch(PDO::FETCH_ASSOC);
        if (!$siteRow) {
            return ['success' => false, 'message' => "Invalid or unknown site: '{$siteInput}'."];
        }
        if (empty($siteRow['is_active'])) {
            return ['success' => false, 'message' => "Site '{$siteRow['site_name']}' is currently deactivated and cannot receive new visits."];
        }
        $siteId = (int)$siteRow['id'];
        $siteName = $siteRow['site_name'];

        // 3. Resolve Host ID - reject unknown host, inactive, wrong role, or wrong site
        $hostInput = trim((string)($data['host_user_id'] ?? ($data['host'] ?? '')));
        if ($hostInput === '') {
            return ['success' => false, 'message' => 'Host employee is required.'];
        }

        $stmtHost = $this->db->prepare("SELECT u.id, u.name, u.is_active, u.dept_id, u.site_id, r.role_key 
                                        FROM users u 
                                        JOIN roles r ON u.role_id = r.id 
                                        WHERE (u.id = ? OR u.name = ? OR u.name LIKE ?) 
                                        LIMIT 1");
        $cleanHost = trim(explode('–', $hostInput)[0]);
        $cleanHost = trim(explode('(', $cleanHost)[0]);
        $stmtHost->execute([
            is_numeric($hostInput) ? (int)$hostInput : 0,
            $cleanHost,
            "%{$cleanHost}%"
        ]);
        $hostRow = $stmtHost->fetch(PDO::FETCH_ASSOC);

        if (!$hostRow) {
            return ['success' => false, 'message' => "Invalid or unknown host employee: '{$hostInput}'."];
        }

        if (empty($hostRow['is_active'])) {
            return ['success' => false, 'message' => "Selected host '{$hostRow['name']}' is deactivated and cannot host visits."];
        }

        if (!in_array($hostRow['role_key'], ['host', 'approver'], true)) {
            return ['success' => false, 'message' => "User '{$hostRow['name']}' is not an authorized host or approver."];
        }

        if ((int)$hostRow['site_id'] !== $siteId) {
            return ['success' => false, 'message' => "Selected host '{$hostRow['name']}' is not an active host or approver for {$siteName}."];
        }

        $hostId = (int)$hostRow['id'];

        // 4. Resolve Dept ID - reject unknown department without fallback
        $deptInput = trim((string)($data['dept'] ?? ($data['dept_id'] ?? '')));
        $deptId = null;
        if ($deptInput !== '') {
            $stmtDept = $this->db->prepare("SELECT id FROM departments WHERE (dept_name = ? OR id = ?) AND is_active = 1 LIMIT 1");
            $stmtDept->execute([$deptInput, is_numeric($deptInput) ? (int)$deptInput : 0]);
            $deptId = $stmtDept->fetchColumn();
            if (!$deptId) {
                return ['success' => false, 'message' => "Invalid or unknown department: '{$deptInput}'."];
            }
            $deptId = (int)$deptId;
        }

        // Start transaction
        $this->db->beginTransaction();
        try {
            if ($sentVisitorId !== null) {
                // Use visitor directly without looking up or overwriting details
            } else {
                // Reuse existing visitor or create new
                if ($phone !== '') {
                    $stmtFind = $this->db->prepare('SELECT id FROM visitors WHERE phone = ? LIMIT 1');
                    $stmtFind->execute([$phone]);
                    $visitorId = $stmtFind->fetchColumn();
                }
                if (!$visitorId && $email !== '') {
                    $stmtFind = $this->db->prepare('SELECT id FROM visitors WHERE email = ? LIMIT 1');
                    $stmtFind->execute([$email]);
                    $visitorId = $stmtFind->fetchColumn();
                }

                if ($visitorId) {
                    $stmtUp = $this->db->prepare("UPDATE visitors 
                        SET company = ?, category_id = ?,
                            phone = COALESCE(NULLIF(phone, ''), ?), 
                            email = COALESCE(NULLIF(email, ''), ?), 
                            updated_at = NOW() 
                        WHERE id = ?");
                    $stmtUp->execute([$company, $categoryId, $phone, $email, $visitorId]);
                } else {
                    // Generate unique visitor code
                    $nextNum = next_counter($this->db, 'visitor_code');
                    $visitorCode = 'V-' . $nextNum;

                    // total_visits: insert new visitors with total_visits = 0 and last_visit_at = NULL
                    $stmtIns = $this->db->prepare("INSERT INTO visitors 
                        (visitor_code, name, company, category_id, phone, email, total_visits, last_visit_at)
                        VALUES (?, ?, ?, ?, ?, ?, 0, NULL)");
                    $stmtIns->execute([$visitorCode, $visitorName, $company, $categoryId, $phone, $email]);
                    $visitorId = (int)$this->db->lastInsertId();
                }
            }

            // Generate unique appointment reference: APT-YY-0001
            $yearSuffix = date('y');
            $seq = next_counter($this->db, 'apt_' . $yearSuffix);
            $prefix = "APT-{$yearSuffix}-";
            $ref = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            // Determine status based on requires_approval
            $status = ($requiresApproval === 0) ? 'Approved' : 'Pending approval';
            $creatorId = (int)($this->actor['id'] ?? 1);

            $stmtApt = $this->db->prepare("INSERT INTO appointments 
                (appointment_ref, visitor_id, host_user_id, site_id, dept_id, scheduled_date, start_time, duration, purpose, destination, accompanying_count, vehicle_number, vehicle_type, attached_doc_url, notes, is_walkin, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)");
            $stmtApt->execute([
                $ref,
                $visitorId,
                $hostId,
                $siteId,
                $deptId,
                $date,
                $time,
                $duration,
                $purpose,
                $destination,
                $groupSize,
                $vehicle,
                $vehicleType,
                $attachedDoc,
                $notes,
                $status,
                $creatorId
            ]);
            $appointmentId = (int)$this->db->lastInsertId();

            // Save companion rows in appointment_companions
            $companions = $data['companions'] ?? ($data['accompanying_persons'] ?? []);
            if (is_string($companions)) {
                $decoded = json_decode($companions, true);
                if (is_array($decoded)) $companions = $decoded;
            }
            if (is_array($companions) && !empty($companions)) {
                $stmtComp = $this->db->prepare("INSERT INTO appointment_companions (appointment_id, name, phone, id_proof_number) VALUES (?, ?, ?, ?)");
                foreach ($companions as $comp) {
                    if (is_string($comp)) {
                        $cName = trim($comp);
                        if ($cName !== '') $stmtComp->execute([$appointmentId, $cName, null, null]);
                    } elseif (is_array($comp)) {
                        $cName = trim((string)($comp['name'] ?? ''));
                        if ($cName !== '') {
                            $cPhone = trim((string)($comp['phone'] ?? '')) ?: null;
                            $cId = trim((string)($comp['id_proof_number'] ?? ($comp['id_proof'] ?? ''))) ?: null;
                            $stmtComp->execute([$appointmentId, $cName, $cPhone, $cId]);
                        }
                    }
                }
            }

            // Status handling:
            if ($status === 'Approved') {
                // If visitor_categories.requires_approval = 0, create visit as Approved and issue pass automatically with audit entry
                require_once __DIR__ . '/passes.php';
                $passesApi = new PassesApi($this->db);
                $passesApi->createPass([
                    'appointment_id'  => $appointmentId,
                    'appointment_ref' => $ref
                ]);

                $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtAudit->execute([
                    $creatorId,
                    $this->actor['name'],
                    $this->actor['role'],
                    'Auto-Approved',
                    $ref,
                    "Auto-approved visit for category '{$catRow['category_name']}'; pass issued automatically."
                ]);
            } else {
                // Create approval request in approvals table
                require_once __DIR__ . '/approvals.php';
                $routeResult = (new ApprovalsApi($this->db))->routeRequest([
                    'entity_type' => 'appointments', 'entity_id' => $appointmentId, 'request_type' => 'Visitor',
                    'site_id' => $siteId, 'dept_id' => $deptId, 'category' => $categoryId, 'purpose' => $purpose,
                    'host_user_id' => $hostId, 'requester_user_id' => $creatorId,
                    'subject' => "Appointment: {$visitorName} ({$company}) meeting with Host"
                ]);
                if (empty($routeResult['success'])) throw new RuntimeException('Could not route approval request.');

                $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtAudit->execute([
                    $creatorId,
                    $this->actor['name'],
                    $this->actor['role'],
                    'Created',
                    $ref,
                    "Appointment scheduled with visitor {$visitorName} ({$company}) for {$date} {$time}"
                ]);
            }

            $this->db->commit();

            notify((int)$hostId, 'Appointment created', "{$visitorName} is scheduled for {$date} {$time} ({$ref}).", page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']));

            return [
                'success' => true,
                'message' => 'Appointment scheduled successfully (Reference: ' . $ref . ')',
                'data'    => [
                    'id'     => (int)$appointmentId,
                    'ref'    => $ref,
                    'status' => $status
                ]
            ];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("AppointmentsApi::createAppointment error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to create appointment due to an internal server error.'];
        }
    }

    /**
     * Update an appointment
     * Note: Status cannot be modified directly via this edit API.
     * When an Approved visit's date, time, host or site changes:
     * - Status is reset to Pending approval (never "Rescheduled")
     * - A new approvals row is created
     * - The old pass is Cancelled
     * - An audit entry is written
     */
    private function updateAppointment(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ($data['id'] ?? '')));
        if ($ref === '') {
            return ['success' => false, 'message' => 'Appointment reference is required'];
        }

        $this->db->beginTransaction();
        try {
            // Fetch existing record with row lock
            $stmtCurr = $this->db->prepare("SELECT * FROM appointments WHERE appointment_ref = ? LIMIT 1 FOR UPDATE");
            $stmtCurr->execute([$ref]);
            $current = $stmtCurr->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Appointment not found'];
            }

            if (in_array($current['status'], ['No-show', 'Expired'], true)) {
                $editCheck = validate_status_transition($current['status'], 'Pending approval', 'appointments');
                $this->db->rollBack();
                return ['success' => false, 'message' => $editCheck['message']];
            }

            $newDate     = trim((string)($data['date'] ?? $current['scheduled_date']));
            $newTime     = trim((string)($data['time'] ?? $current['start_time']));
            $duration    = trim((string)($data['duration'] ?? $current['duration']));
            $purpose     = trim((string)($data['purpose'] ?? $current['purpose']));
            $destination = trim((string)($data['destination'] ?? $current['destination']));
            $groupSize   = max(1, (int)($data['group'] ?? $current['accompanying_count']));
            $vehicle     = trim((string)($data['vehicle'] ?? $current['vehicle_number']));
            $vehicleType = array_key_exists('vehicle_type', $data) ? trim((string)$data['vehicle_type']) : $current['vehicle_type'];
            $notes       = array_key_exists('notes', $data) ? trim((string)$data['notes']) : (array_key_exists('remarks', $data) ? trim((string)$data['remarks']) : $current['notes']);
            $attachedDoc = array_key_exists('attached_doc_url', $data) ? trim((string)$data['attached_doc_url']) : (array_key_exists('attached_doc', $data) ? trim((string)$data['attached_doc']) : $current['attached_doc_url']);
            $visitorId = (int)$current['visitor_id'];
            if (!empty($data['visitor_id'])) {
                $visitorId = (int)$data['visitor_id'];
                $verifyVisitor = $this->db->prepare('SELECT id FROM visitors WHERE id = ? LIMIT 1');
                $verifyVisitor->execute([$visitorId]);
                if (!$verifyVisitor->fetchColumn()) { $this->db->rollBack(); return ['success'=>false,'message'=>'Selected visitor was not found.']; }
            }
            $visitorStmt = $this->db->prepare('SELECT name, company, phone, email FROM visitors WHERE id = ?');
            $visitorStmt->execute([(int)$current['visitor_id']]);
            $currentVisitor = $visitorStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $visitorChanged = $visitorId !== (int)$current['visitor_id'] || (isset($data['visitor']) && trim((string)$data['visitor']) !== (string)($currentVisitor['name'] ?? ''))
                || (isset($data['company']) && trim((string)$data['company']) !== (string)($currentVisitor['company'] ?? ''))
                || (isset($data['phone']) && trim((string)$data['phone']) !== (string)($currentVisitor['phone'] ?? ''))
                || (isset($data['email']) && trim((string)$data['email']) !== (string)($currentVisitor['email'] ?? ''));

            // Reject date in past if changed
            if ($newDate !== $current['scheduled_date'] && $newDate < date('Y-m-d')) {
                $this->db->rollBack();
                return ['success' => false, 'message' => "Appointment date cannot be in the past ({$newDate})."];
            }

            // Resolve updated site if provided (no fallback)
            $siteId = (int)$current['site_id'];
            $siteName = '';
            if (!empty($data['site']) || !empty($data['site_id'])) {
                $siteInput = trim((string)($data['site'] ?? $data['site_id']));
                $stmtSite = $this->db->prepare("SELECT id, site_name FROM sites WHERE (site_name = ? OR id = ?) AND is_active = 1 LIMIT 1");
                $stmtSite->execute([$siteInput, is_numeric($siteInput) ? (int)$siteInput : 0]);
                $siteRow = $stmtSite->fetch(PDO::FETCH_ASSOC);
                if (!$siteRow) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "Invalid or unknown site: '{$siteInput}'."];
                }
                $siteId = (int)$siteRow['id'];
                $siteName = $siteRow['site_name'];
            } else {
                $stmtSite = $this->db->prepare("SELECT site_name FROM sites WHERE id = ? LIMIT 1");
                $stmtSite->execute([$siteId]);
                $siteName = $stmtSite->fetchColumn() ?: 'the selected site';
            }

            // Resolve updated host if provided (no fallback)
            $hostId = (int)$current['host_user_id'];
            $hostInput = trim((string)($data['host_user_id'] ?? ($data['host'] ?? '')));
            if ($hostInput !== '') {
                $stmtHost = $this->db->prepare("SELECT u.id, u.name, u.is_active, u.dept_id, u.site_id, r.role_key 
                                                FROM users u 
                                                JOIN roles r ON u.role_id = r.id 
                                                WHERE (u.id = ? OR u.name = ? OR u.name LIKE ?) 
                                                LIMIT 1");
                $cleanHost = trim(explode('–', $hostInput)[0]);
                $cleanHost = trim(explode('(', $cleanHost)[0]);
                $stmtHost->execute([
                    is_numeric($hostInput) ? (int)$hostInput : 0,
                    $cleanHost,
                    "%{$cleanHost}%"
                ]);
                $hostRow = $stmtHost->fetch(PDO::FETCH_ASSOC);

                if (!$hostRow) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "Invalid or unknown host employee: '{$hostInput}'."];
                }

                if (empty($hostRow['is_active'])) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "Selected host '{$hostRow['name']}' is deactivated and cannot host visits. Please select a valid host."];
                }

                if (!in_array($hostRow['role_key'], ['host', 'approver'], true)) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "User '{$hostRow['name']}' is not an active host or approver. Please select a valid host."];
                }

                if ((int)$hostRow['site_id'] !== $siteId) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "Selected host '{$hostRow['name']}' does not belong to {$siteName}. Please select a host from this site."];
                }

                $hostId = (int)$hostRow['id'];
            }

            // Resolve updated department if provided (no fallback)
            $deptId = $current['dept_id'] ? (int)$current['dept_id'] : null;
            if (!empty($data['dept']) || !empty($data['dept_id'])) {
                $deptInput = trim((string)($data['dept'] ?? $data['dept_id']));
                $stmtDept = $this->db->prepare("SELECT id FROM departments WHERE (dept_name = ? OR id = ?) AND is_active = 1 LIMIT 1");
                $stmtDept->execute([$deptInput, is_numeric($deptInput) ? (int)$deptInput : 0]);
                $foundDeptId = $stmtDept->fetchColumn();
                if (!$foundDeptId) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => "Invalid or unknown department: '{$deptInput}'."];
                }
                $deptId = (int)$foundDeptId;
            }

            // Status is NOT set from client (Item 3). Status stays $current['status'], unless rescheduled.
            $newStatus = $current['status'];

            // Reschedule check (Item 6):
            // When an Approved visit's date, time, host or site changes:
            // set status to Pending approval, create a new approvals row, set old pass to Cancelled, and write audit entry.
            // Do not use the status "Rescheduled".
            if ($current['status'] === 'Approved') {
                $dateChanged = ($newDate !== $current['scheduled_date']);
                $timeChanged = (substr($newTime, 0, 5) !== substr($current['start_time'], 0, 5));
                $hostChanged = ((int)$hostId !== (int)$current['host_user_id']);
                $siteChanged = ((int)$siteId !== (int)$current['site_id']);
                $purposeChanged = ($purpose !== (string)$current['purpose']);

                if ($dateChanged || $timeChanged || $hostChanged || $siteChanged || $purposeChanged || $visitorChanged) {
                    $transCheck = validate_status_transition('Approved', 'Pending approval', 'appointments');
                    if (!$transCheck['valid']) {
                        $this->db->rollBack();
                        return ['success' => false, 'message' => $transCheck['message']];
                    }

                    $newStatus = 'Pending approval'; // NOT "Rescheduled"

                    // Set old pass to Cancelled
                    $stmtPass = $this->db->prepare("UPDATE gate_passes SET status = 'Cancelled' WHERE appointment_id = ? AND status NOT IN ('Cancelled', 'Revoked')");
                    $stmtPass->execute([(int)$current['id']]);

                    // Create a new approvals row
                    $yearSuffix = date('y');
                    $categoryStmt = $this->db->prepare('SELECT category_id FROM visitors WHERE id = ?');
                    $categoryStmt->execute([$visitorId]);
                    $categoryId = (int)($categoryStmt->fetchColumn() ?: 0);
                    require_once __DIR__ . '/approvals.php';
                    $routeResult = (new ApprovalsApi($this->db))->routeRequest([
                        'entity_type' => 'appointments', 'entity_id' => (int)$current['id'], 'request_type' => 'Visitor',
                        'site_id' => $siteId, 'dept_id' => $deptId, 'category' => $categoryId, 'purpose' => $purpose,
                        'host_user_id' => $hostId, 'requester_user_id' => (int)$this->actor['id'],
                        'subject' => "Rescheduled appointment {$ref} requires re-approval"
                    ]);
                    if (empty($routeResult['success'])) throw new RuntimeException('Could not route approval request.');

                    // Write audit entry with action 'Rescheduled'
                    $reason = trim((string)($data['reschedule_reason'] ?? "Visit details changed (rescheduled). Status reset to Pending approval."));
                    $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmtAudit->execute([
                        $this->actor['id'],
                        $this->actor['name'],
                        $this->actor['role'],
                        'Rescheduled',
                        $ref,
                        $reason
                    ]);
                }
            }

            // Update appointment table
            $stmtUp = $this->db->prepare("UPDATE appointments 
                SET visitor_id = ?, site_id = ?, host_user_id = ?, dept_id = ?, scheduled_date = ?, start_time = ?, duration = ?, purpose = ?, destination = ?, accompanying_count = ?, vehicle_number = ?, vehicle_type = ?, attached_doc_url = ?, notes = ?, status = ?, updated_at = NOW()
                WHERE appointment_ref = ?");
            $stmtUp->execute([$visitorId, $siteId, $hostId, $deptId, $newDate, $newTime, $duration, $purpose, $destination, $groupSize, $vehicle, $vehicleType, $attachedDoc, $notes, $newStatus, $ref]);

            // If visitor details were edited, update visitors table
            if (!empty($data['visitor']) || !empty($data['phone']) || !empty($data['company'])) {
                $stmtVis = $this->db->prepare("UPDATE visitors 
                    SET name = COALESCE(NULLIF(?, ''), name), company = COALESCE(NULLIF(?, ''), company), phone = COALESCE(NULLIF(?, ''), phone), email = COALESCE(NULLIF(?, ''), email), updated_at = NOW()
                    WHERE id = ?");
                $stmtVis->execute([
                    trim((string)($data['visitor'] ?? '')),
                    trim((string)($data['company'] ?? '')),
                    trim((string)($data['phone'] ?? '')),
                    trim((string)($data['email'] ?? '')),
                    $visitorId
                ]);
            }

            // Sync companions if supplied
            if (isset($data['companions'])) {
                $stmtDelComp = $this->db->prepare("DELETE FROM appointment_companions WHERE appointment_id = ?");
                $stmtDelComp->execute([(int)$current['id']]);

                $comps = $data['companions'];
                if (is_string($comps)) {
                    $decoded = json_decode($comps, true);
                    if (is_array($decoded)) $comps = $decoded;
                }
                if (is_array($comps)) {
                    $stmtComp = $this->db->prepare("INSERT INTO appointment_companions (appointment_id, name, phone, id_proof_number) VALUES (?, ?, ?, ?)");
                    foreach ($comps as $c) {
                        if (is_string($c)) {
                            $cName = trim($c);
                            if ($cName !== '') $stmtComp->execute([(int)$current['id'], $cName, null, null]);
                        } elseif (is_array($c)) {
                            $cName = trim((string)($c['name'] ?? ''));
                            if ($cName !== '') {
                                $cPhone = trim((string)($c['phone'] ?? '')) ?: null;
                                $cId = trim((string)($c['id_proof_number'] ?? ($c['id_proof'] ?? ''))) ?: null;
                                $stmtComp->execute([(int)$current['id'], $cName, $cPhone, $cId]);
                            }
                        }
                    }
                }
            }

            $this->db->commit();

            if (($current['status'] ?? '') === 'Approved' && $newStatus === 'Pending approval') {
                notify((int)$hostId, 'Appointment rescheduled', "Appointment {$ref} has changed and needs re-approval for {$newDate} {$newTime}.", page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']));
                $requesterId = (int)($current['created_by'] ?? 0);
                if ($requesterId > 0 && $requesterId !== (int)$hostId) notify($requesterId, 'Appointment rescheduled', "Appointment {$ref} has changed and is awaiting approval.", page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']));
            }

            return [
                'success' => true,
                'message' => 'Appointment updated successfully',
                'data'    => ['ref' => $ref, 'status' => $newStatus]
            ];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("AppointmentsApi::updateAppointment error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update appointment due to an internal server error.'];
        }
    }

    /**
     * Cancel appointment (no delete)
     * Saves history entry with reason in audit_logs
     */
    private function cancelAppointment(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ($data['id'] ?? '')));
        $reason = trim((string)($data['reason'] ?? 'Cancelled by user'));

        if ($ref === '') {
            return ['success' => false, 'message' => 'Appointment reference is required'];
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("SELECT id, status, host_user_id, created_by FROM appointments WHERE appointment_ref = ? LIMIT 1 FOR UPDATE");
            $stmt->execute([$ref]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Appointment not found'];
            }

            // Shared status transition check
            $transCheck = validate_status_transition($row['status'], 'Cancelled', 'appointments');
            if (!$transCheck['valid']) {
                $this->db->rollBack();
                return ['success' => false, 'message' => $transCheck['message']];
            }

            // Update status to Cancelled
            $stmtUp = $this->db->prepare("UPDATE appointments SET status = 'Cancelled', updated_at = NOW() WHERE appointment_ref = ?");
            $stmtUp->execute([$ref]);

            // Invariant: No pass can exist for a visit that is not Approved
            $stmtPass = $this->db->prepare("UPDATE gate_passes SET status = 'Cancelled' WHERE appointment_id = ? AND status NOT IN ('Revoked', 'Cancelled')");
            $stmtPass->execute([(int)$row['id']]);

            // Log Cancellation History in Audit Trail
            $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
            $stmtAudit->execute([
                $this->actor['id'],
                $this->actor['name'],
                $this->actor['role'],
                'Cancelled',
                $ref,
                $reason ?: 'Cancelled by host/administrator'
            ]);

            $this->db->commit();

            notify((int)$row['host_user_id'], 'Appointment cancelled', "Appointment {$ref} was cancelled. " . ($reason ?: ''), page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']));
            $requesterId = (int)($row['created_by'] ?? 0);
            if ($requesterId > 0 && $requesterId !== (int)$row['host_user_id']) notify($requesterId, 'Appointment cancelled', "Appointment {$ref} was cancelled.", page_url('appointments', 'add', ['id' => $ref, 'ref' => $ref, 'mode' => 'view']));

            return [
                'success' => true,
                'message' => 'Appointment cancelled successfully',
                'data'    => ['ref' => $ref]
            ];
        } catch (Exception $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("AppointmentsApi::cancelAppointment error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to cancel appointment due to an internal server error.'];
        }
    }

    /**
     * Options for forms (sites, hosts, departments, categories)
     */
    private function getFormOptions(array $data = []): array
    {
        $siteInput = $data['site_id'] ?? ($data['site'] ?? null);
        $sites = $this->db->query("SELECT id, site_name, site_code FROM sites WHERE is_active = 1 ORDER BY site_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $hosts = get_all_hosts($siteInput);
        $categories = $this->db->query("SELECT id, category_name FROM visitor_categories ORDER BY category_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $departments = $this->db->query("SELECT id, site_id, dept_name FROM departments WHERE is_active = 1 ORDER BY dept_name ASC")->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => [
                'sites'        => $sites,
                'hosts'        => $hosts,
                'categories'   => $categories,
                'departments'  => $departments,
            ]
        ];
    }
}

// Instantiate and handle request (supporting direct execution or router)
$api = new AppointmentsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'list';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

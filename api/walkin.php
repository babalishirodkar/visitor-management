<?php


if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class WalkinApi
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
            'today', 'list_today', 'check_watchlist', 'search_visitor', 'options' => 'view',
            'create', 'register' => 'create',
            default              => null,
        };

        if ($perm !== null && !can('walkin', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'create', 'register'            => $this->createWalkin($data),
                'today', 'list_today'           => $this->getTodayWalkins($data),
                'check_watchlist'               => $this->checkWatchlist($data),
                'search_visitor'                => $this->searchVisitor($data),
                'options'                       => $this->getFormOptions(),
                default                         => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("WalkinApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

 
    private function createWalkin(array $data): array
    {
        $visitorName = trim((string)($data['name'] ?? ($data['visitor'] ?? '')));
        $phone       = trim((string)($data['phone'] ?? ''));
        $company     = trim((string)($data['company'] ?? 'Self')) ?: 'Self';
        $category    = trim((string)($data['category'] ?? ($data['category_id'] ?? '')));
        $vehicle     = trim((string)($data['vehicle'] ?? ($data['vehicle_number'] ?? '')));
        $vehicleType = !empty($data['vehicle_type']) ? trim((string)$data['vehicle_type']) : null;
        $notes       = !empty($data['notes']) ? trim((string)$data['notes']) : (!empty($data['remarks']) ? trim((string)$data['remarks']) : null);
        $attachedDoc = !empty($data['attached_doc_url']) ? trim((string)$data['attached_doc_url']) : (!empty($data['attached_doc']) ? trim((string)$data['attached_doc']) : (!empty($data['document_path']) ? trim((string)$data['document_path']) : null));
        $destination = trim((string)($data['destination'] ?? ''));
        $purpose     = trim((string)($data['purpose'] ?? ''));
        $idType      = trim((string)($data['id_type'] ?? ''));
        $idNumber    = trim((string)($data['id_number'] ?? ''));
        $email       = trim((string)($data['email'] ?? ''));
        $hostInput   = trim((string)($data['host_user_id'] ?? ($data['host'] ?? '')));
        $groupSize   = max(1, (int)($data['group'] ?? ($data['accompanying_count'] ?? 1)));

        if ($visitorName === '') {
            return ['success' => false, 'message' => 'Visitor full name is required'];
        }
        if ($phone === '') {
            return ['success' => false, 'message' => 'Visitor phone number is required'];
        }
        if ($purpose === '') {
            return ['success' => false, 'message' => 'Purpose of visit is required'];
        }
        if ($hostInput === '') {
            return ['success' => false, 'message' => 'Host employee must be selected'];
        }

        // Reject dates in the past
        $todayDate = date('Y-m-d');
        $walkinDate = trim((string)($data['date'] ?? $todayDate));
        if ($walkinDate < $todayDate) {
            return ['success' => false, 'message' => "Walk-in date cannot be in the past ({$walkinDate})."];
        }

        // 1. Check Watchlist
        $watchlistCheck = $this->checkWatchlist(['name' => $visitorName, 'phone' => $phone]);
        $isWatchlisted = !empty($watchlistCheck['in_watchlist']);
        $watchlistData = $isWatchlisted ? $watchlistCheck['data'] : null;
        $overrideReason = trim((string)($data['override_reason'] ?? ''));
        $watchlistDeny = $isWatchlisted && strcasecmp(trim((string)($watchlistData['action_to_take'] ?? '')), 'deny entry') === 0;
        if ($watchlistDeny && ($overrideReason === '' || !in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin'], true))) {
            return ['success' => false, 'message' => "Registration blocked: visitor is on the watchlist with Deny entry ({$watchlistData['reason']})."];
        }

        // 2. Resolve Category ID - reject unknown category without fallback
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
        $requiresIdProof = (int)$catRow['requires_id_proof'];

        // 3. Resolve Site ID - reject unknown site without fallback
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

        // 4. Resolve Host ID - must be an active host or approver belonging to the chosen site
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
            return ['success' => false, 'message' => "Host '{$hostRow['name']}' is deactivated and cannot host visits."];
        }

        if (!in_array($hostRow['role_key'], ['host', 'approver'], true)) {
            return ['success' => false, 'message' => "User '{$hostRow['name']}' is not an authorized host or approver."];
        }

        if ((int)$hostRow['site_id'] !== $siteId) {
            return ['success' => false, 'message' => "Host '{$hostRow['name']}' does not belong to {$siteName}."];
        }

        $hostId = (int)$hostRow['id'];
        $hostName = $hostRow['name'];
        $deptId = $hostRow['dept_id'] ? (int)$hostRow['dept_id'] : null;

        // 5. Resolve Dept ID if explicitly provided (reject unknown)
        $deptInput = trim((string)($data['dept'] ?? ($data['dept_id'] ?? '')));
        if ($deptInput !== '') {
            $stmtDept = $this->db->prepare("SELECT id FROM departments WHERE (dept_name = ? OR id = ?) AND is_active = 1 LIMIT 1");
            $stmtDept->execute([$deptInput, is_numeric($deptInput) ? (int)$deptInput : 0]);
            $foundDeptId = $stmtDept->fetchColumn();
            if (!$foundDeptId) {
                return ['success' => false, 'message' => "Invalid or unknown department: '{$deptInput}'."];
            }
            $deptId = (int)$foundDeptId;
        }

        // Start transaction
        $this->db->beginTransaction();
        $uploadedPhotoPath = null;
        try {
            // Search Visitor Master by phone first, then email; never match by name alone.
            $visitorId = null;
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
            $existingIdProof = '';
            if ($visitorId) {
                $proofStmt = $this->db->prepare('SELECT id_proof_number FROM visitors WHERE id = ? LIMIT 1');
                $proofStmt->execute([(int)$visitorId]);
                $existingIdProof = trim((string)$proofStmt->fetchColumn());
            }

            if ($requiresIdProof && (($idType === '' || $idNumber === '') && $existingIdProof === '')) {
                throw new InvalidArgumentException('This visitor category requires an ID type and ID number, unless the reused visitor already has ID proof on file.');
            }

            $photo = $this->saveVisitorPhoto();
            $uploadedPhotoPath = $photo['path'] ?? null;
            $photoUrl = $photo['url'] ?? null;

            if ($visitorId) {
                // Fill blank profile fields without replacing existing visitor identity or visit totals.
                $stmtUp = $this->db->prepare("UPDATE visitors 
                    SET company = COALESCE(NULLIF(company, ''), ?), category_id = COALESCE(category_id, ?),
                        id_proof_type = COALESCE(NULLIF(id_proof_type, ''), NULLIF(?, '')),
                        id_proof_number = COALESCE(NULLIF(id_proof_number, ''), NULLIF(?, '')),
                        email = COALESCE(NULLIF(email, ''), NULLIF(?, '')),
                        photo_url = COALESCE(?, photo_url),
                        updated_at = NOW() 
                    WHERE id = ?");
                $stmtUp->execute([$company, $categoryId, $idType, $idNumber, $email, $photoUrl, $visitorId]);
            } else {
                // Create new visitor profile with total_visits = 0 and last_visit_at = NULL (Item 5)
                $nextNum = next_counter($this->db, 'visitor_code');
                $visitorCode = 'V-' . $nextNum;

                $stmtIns = $this->db->prepare("INSERT INTO visitors 
                    (visitor_code, name, company, category_id, phone, email, id_proof_type, id_proof_number, photo_url, total_visits, last_visit_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL)");
                $stmtIns->execute([$visitorCode, $visitorName, $company, $categoryId, $phone, $email, $idType, $idNumber, $photoUrl]);
                $visitorId = (int)$this->db->lastInsertId();
            }

            // Generate Unique Reference: WLK-YY-0001
            $yearSuffix = date('y');
            $prefix = "WLK-{$yearSuffix}-";
            $seq = next_counter($this->db, 'wlk_' . $yearSuffix);
            $ref = $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            $currentTime = date('H:i:s');
            $status = ($requiresApproval === 0) ? 'Approved' : 'Pending approval';
            $creatorId = (int)($this->actor['id'] ?? 1);

            $stmtApt = $this->db->prepare("INSERT INTO appointments 
                (appointment_ref, visitor_id, host_user_id, site_id, dept_id, scheduled_date, start_time, duration, purpose, destination, accompanying_count, vehicle_number, vehicle_type, attached_doc_url, notes, is_walkin, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, '1 hour', ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)");

            $stmtApt->execute([
                $ref,
                $visitorId,
                $hostId,
                $siteId,
                $deptId,
                $walkinDate,
                $currentTime,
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
                    "Auto-approved walk-in visit for category '{$catRow['category_name']}'; pass issued automatically." . ($watchlistDeny ? " [WATCHLIST DENY OVERRIDE: {$overrideReason}]" : '')
                ]);
            } else {
                // Create approval request in approvals table
                require_once __DIR__ . '/approvals.php';
                $routeResult = (new ApprovalsApi($this->db))->routeRequest([
                    'entity_type' => 'appointments', 'entity_id' => $appointmentId, 'request_type' => 'Walk-in',
                    'site_id' => $siteId, 'dept_id' => $deptId, 'category' => $categoryId, 'purpose' => $purpose,
                    'host_user_id' => $hostId, 'requester_user_id' => $creatorId,
                    'subject' => "Walk-in visit: {$visitorName} ({$company}) seeking to meet {$hostName}"
                ]);
                if (empty($routeResult['success'])) throw new RuntimeException('Could not route approval request.');

                // Audit log
                $auditReason = "Walk-in registered for visitor {$visitorName} ({$company}) seeking host {$hostName}";
                if ($isWatchlisted) {
                    $auditReason .= " [WATCHLIST ALERT: {$watchlistData['reason']} (Action: {$watchlistData['action_to_take']})]";
                }
                    if ($watchlistDeny) $auditReason .= " [WATCHLIST DENY OVERRIDE: {$overrideReason}]";

                $stmtAudit = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmtAudit->execute([
                    $creatorId,
                    $this->actor['name'],
                    $this->actor['role'],
                    'Walk-in Registered',
                    $ref,
                    $auditReason
                ]);
            }

            if ($photoUrl !== null) {
                $photoAudit = $this->db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)');
                $photoAudit->execute([$creatorId, $this->actor['name'] ?? 'User', $this->actor['role'] ?? 'user', 'Photo captured', $ref, $photoUrl]);
            }

            $this->db->commit();

            return [
                'success'      => true,
                'message'      => ($status === 'Approved') 
                    ? "Walk-in registered and approved ({$ref}) – Gate pass issued" 
                    : "Walk-in registered ({$ref}) – Host {$hostName} notified for approval",
                'data'         => [
                    'id'           => (int)$appointmentId,
                    'ref'          => $ref,
                    'approval_code'=> $approvalCode ?? null,
                    'visitor_id'   => (int)$visitorId,
                    'host_name'    => $hostName,
                    'status'       => $status,
                    'watchlisted'  => $isWatchlisted
                ]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if (!empty($uploadedPhotoPath) && is_file($uploadedPhotoPath)) @unlink($uploadedPhotoPath);
            if ($e instanceof InvalidArgumentException) return ['success' => false, 'message' => $e->getMessage()];
            error_log("WalkinApi::createWalkin error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to register walk-in due to an internal server error.'];
        }
    }

    /**
     * Check if a visitor's name or phone is on the active Watchlist
     */
    private function checkWatchlist(array $data): array
    {
        $name = trim((string)($data['name'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));

        if ($name === '' && $phone === '') {
            return ['success' => true, 'in_watchlist' => false];
        }

        $conds = [];
        $params = [];

        if ($name !== '') {
            $conds[] = "person_name LIKE ?";
            $params[] = "%{$name}%";
        }
        if ($phone !== '') {
            $conds[] = "(phone = ? AND phone != '')";
            $params[] = $phone;
        }

        $sql = "SELECT id, person_name, company_name, phone, reason, action_to_take, added_by, added_date 
                FROM watchlist 
                WHERE status = 'Active' AND (" . implode(" OR ", $conds) . ") 
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $match = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($match) {
            return [
                'success'      => true,
                'in_watchlist' => true,
                'data'         => $match,
                'message'      => "Watchlist match found: {$match['person_name']} - {$match['reason']} (Action: {$match['action_to_take']})"
            ];
        }

        return ['success' => true, 'in_watchlist' => false];
    }

    private function saveVisitorPhoto(): ?array
    {
        if (empty($_FILES['photo']) || (int)($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
        $file = $_FILES['photo'];
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('The visitor photo upload failed.');
        $tmp = (string)($file['tmp_name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if (!is_uploaded_file($tmp) || $size <= 0 || $size > 5 * 1024 * 1024) throw new InvalidArgumentException('The visitor photo must be a valid image no larger than 5 MB.');
        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        $mimeByExt = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($mimeByExt[$ext])) throw new InvalidArgumentException('Visitor photos must be JPG, PNG, or WEBP images.');
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $tmp) : false;
        if ($finfo) finfo_close($finfo);
        if ($mime !== $mimeByExt[$ext]) throw new InvalidArgumentException('The visitor photo extension does not match its content.');
        $directory = BASE_PATH . '/uploads/visitor-photos';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Could not create the visitor photo folder.');
        $protection = $directory . '/.htaccess';
        if (!file_exists($protection)) file_put_contents($protection, "Options -Indexes\n<FilesMatch \"\\.(php|php[0-9]*|phtml|phar)$\">\nDeny from all\n</FilesMatch>\n");
        $safeName = 'visitor_' . bin2hex(random_bytes(16)) . '.' . $ext;
        $destination = $directory . '/' . $safeName;
        if (!move_uploaded_file($tmp, $destination)) throw new RuntimeException('Could not save the visitor photo.');
        return ['path' => $destination, 'url' => 'uploads/visitor-photos/' . $safeName];
    }

    /**
     * Get real walk-in records for today (waiting, approved, rejected)
     */
    private function getTodayWalkins(array $data = []): array
    {
        $siteId = !empty($data['site_id']) ? (int)$data['site_id'] : $this->currentSiteId;

        $sql = "SELECT 
                    a.id,
                    a.appointment_ref AS ref,
                    a.scheduled_date,
                    a.start_time,
                    a.purpose,
                    a.destination,
                    a.vehicle_number,
                    a.status,
                    a.created_at,
                    v.id AS visitor_id,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    COALESCE(vc.category_name, 'Visitor') AS category_name,
                    u.name AS host_name,
                    COALESCE(d.dept_name, 'General') AS dept_name,
                    s.site_name,
                    appr.comments AS rejection_reason
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                JOIN users u ON a.host_user_id = u.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                LEFT JOIN approvals appr ON (appr.entity_type = 'appointments' AND appr.entity_id = a.id)
                WHERE a.scheduled_date = CURDATE() 
                  AND a.is_walkin = 1
                  AND a.site_id = ?
                ORDER BY a.created_at DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fallback: If no walk-ins for this site, check all sites for today
        if (empty($rows)) {
            $sqlAll = "SELECT 
                        a.id,
                        a.appointment_ref AS ref,
                        a.scheduled_date,
                        a.start_time,
                        a.purpose,
                        a.destination,
                        a.vehicle_number,
                        a.status,
                        a.created_at,
                        v.id AS visitor_id,
                        v.name AS visitor_name,
                        v.company AS visitor_company,
                        v.phone AS visitor_phone,
                        COALESCE(vc.category_name, 'Visitor') AS category_name,
                        u.name AS host_name,
                        COALESCE(d.dept_name, 'General') AS dept_name,
                        s.site_name,
                        appr.comments AS rejection_reason
                    FROM appointments a
                    JOIN visitors v ON a.visitor_id = v.id
                    LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                    JOIN users u ON a.host_user_id = u.id
                    JOIN sites s ON a.site_id = s.id
                    LEFT JOIN departments d ON a.dept_id = d.id
                    LEFT JOIN approvals appr ON (appr.entity_type = 'appointments' AND appr.entity_id = a.id)
                    WHERE a.scheduled_date = CURDATE() 
                      AND a.is_walkin = 1
                    ORDER BY a.created_at DESC";
            $stmtAll = $this->db->query($sqlAll);
            $rows = $stmtAll->fetchAll(PDO::FETCH_ASSOC);
        }

        $list = [];
        foreach ($rows as $r) {
            $st = $r['status'];
            $stLower = strtolower($st);
            $createdTime = strtotime($r['created_at']);
            $diffMin = max(1, round((time() - $createdTime) / 60));

            $waitingText = '';
            if (str_starts_with($stLower, 'pending')) {
                $waitingText = "waiting {$diffMin} min";
            } elseif ($stLower === 'approved') {
                $waitingText = "ready for pass";
            } elseif ($stLower === 'rejected') {
                $waitingText = "Rejected by host" . ($r['rejection_reason'] ? " · \"{$r['rejection_reason']}\"" : '');
            } else {
$waitingText = format_time($r['start_time']);
            }

            $list[] = [
                'id'               => (int)$r['id'],
                'ref'              => $r['ref'],
                'visitor'          => $r['visitor_name'],
                'company'          => $r['visitor_company'] ?: 'Self',
                'category'         => $r['category_name'],
                'phone'            => $r['visitor_phone'],
                'host'             => $r['host_name'],
                'dept'             => $r['dept_name'],
                'purpose'          => $r['purpose'],
                'destination'      => $r['destination'] ?: '',
                'status'           => $st,
                'waiting_text'     => $waitingText,
'time_display'     => format_time($r['start_time']),
                'rejection_reason' => $r['rejection_reason'] ?? '',
                'can_issue_pass'   => ($stLower === 'approved'),
                'issue_pass_url'   => page_url('passes', 'add', ['ref' => $r['ref']]),
            ];
        }

        return [
            'success' => true,
            'data'    => $list
        ];
    }

    /**
     * Search visitor master by name or phone
     */
    private function searchVisitor(array $data): array
    {
        $q = trim((string)($data['q'] ?? ($data['search'] ?? '')));
        if ($q === '') {
            return ['success' => true, 'data' => []];
        }

        $term = "%{$q}%";
        $sql = "SELECT 
                    v.id,
                    v.visitor_code,
                    v.name,
                    v.company,
                    v.phone,
                    v.email,
                    v.id_proof_type,
                    v.id_proof_number,
                    COALESCE(vc.category_name, 'Visitor') AS category
                FROM visitors v
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                WHERE v.name LIKE ? OR v.phone LIKE ?
                LIMIT 10";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$term, $term]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => $rows
        ];
    }

    /**
     * Options for walkin form (hosts, categories)
     */
    private function getFormOptions(): array
    {
        $hosts = get_all_hosts();
        $categories = $this->db->query("SELECT id, category_name, requires_id_proof FROM visitor_categories ORDER BY category_name ASC")->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => [
                'hosts'      => $hosts,
                'categories' => $categories
            ]
        ];
    }
}

// Instantiate and handle request (supporting direct execution or router)
$api = new WalkinApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'today';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

<?php
/**
 * Organization, Sites, Gates & Departments API Handler
 * Actions: 
 *   - Profile: get_profile, save_profile
 *   - Sites: list_sites, add_site, update_site, toggle_site
 *   - Gates: list_gates, add_gate, update_gate, toggle_gate
 *   - Departments: list_departments, add_department, update_department, toggle_department, delete_department
 */

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/vehicle_log.php';

class OrganizationApi
{
    private PDO $db;
    private array $currentUser;
    private array $actor;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        vehicle_log_ensure_schema($this->db);
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();

        $action = trim(strtolower($action));

        // Read actions vs Write actions
        $readActions = [
            'get_profile', 'profile', 'get', 
            'list_sites', 'get_sites', 'sites',
            'list_gates', 'get_gates', 'gates',
            'list_departments', 'get_departments', 'departments',
            'list_parking_areas', 'get_parking_areas', 'parking_areas'
        ];

        $isWrite = !in_array($action, $readActions, true);

        // Permission check: write actions are only allowed for super_admin and org_admin
        if ($isWrite) {
            $currentRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');
            if (!in_array($currentRole, ['super_admin', 'org_admin'], true)) {
                return [
                    'success' => false,
                    'message' => 'You do not have permission for this action'
                ];
            }
        }

        try {
            return match ($action) {
                // Profile actions
                'get_profile', 'profile', 'get' => $this->getProfile(),
                'save_profile', 'update_profile' => $this->saveProfile($data),

                // Site actions
                'list_sites', 'get_sites', 'sites' => $this->listSites($data),
                'add_site', 'create_site'          => $this->addSite($data),
                'update_site', 'edit_site'         => $this->updateSite($data),
                'toggle_site', 'deactivate_site'   => $this->toggleSite($data),

                // Gate actions
                'list_gates', 'get_gates', 'gates' => $this->listGates($data),
                'add_gate', 'create_gate'          => $this->addGate($data),
                'update_gate', 'edit_gate'         => $this->updateGate($data),
                'toggle_gate', 'deactivate_gate'   => $this->toggleGate($data),

                // Department actions
                'list_departments', 'get_departments', 'departments' => $this->listDepartments($data),
                'add_department', 'create_department'                => $this->addDepartment($data),
                'update_department', 'edit_department'               => $this->updateDepartment($data),
                'toggle_department', 'deactivate_department'         => $this->toggleDepartment($data),
                'delete_department'                                  => $this->deleteDepartment($data),

                // Parking area actions
                'list_parking_areas', 'get_parking_areas', 'parking_areas' => $this->listParkingAreas($data),
                'add_parking_area', 'create_parking_area'                  => $this->addParkingArea($data),
                'update_parking_area', 'edit_parking_area'                 => $this->updateParkingArea($data),
                'toggle_parking_area', 'deactivate_parking_area'           => $this->toggleParkingArea($data),

                default => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("OrganizationApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /* =========================================================================
       1. ORGANIZATION PROFILE
       ========================================================================= */

    /**
     * Get single organization record
     */
    public function getProfile(): array
    {
        $stmt = $this->db->query("SELECT * FROM organizations ORDER BY id ASC LIMIT 1");
        $org = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$org) {
            // Seed default row if empty
            $this->db->exec("INSERT INTO organizations (org_name, tagline, email, phone, address) 
                             VALUES ('GateDesk Industrial Systems', 'Enterprise Visitor & Gate Pass Management', 'admin@gatedesk.example', '+91 20 6711 0000', 'Plot 42, MIDC Industrial Area, Pune 411018')");
            $stmt = $this->db->query("SELECT * FROM organizations ORDER BY id ASC LIMIT 1");
            $org = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        return [
            'success' => true,
            'data'    => $org
        ];
    }

    /**
     * Save organization record (org_name, tagline, address, phone, email, website, logo_url)
     */
    public function saveProfile(array $data): array
    {
        $orgName = trim((string)($data['org_name'] ?? ''));
        if ($orgName === '') {
            return ['success' => false, 'message' => 'Organization name is required.'];
        }

        $tagline = trim((string)($data['tagline'] ?? ''));
        $address = trim((string)($data['address'] ?? ''));
        $phone   = trim((string)($data['phone'] ?? ''));
        $email   = trim((string)($data['email'] ?? ''));
        $website = trim((string)($data['website'] ?? ''));

        // Handle Logo Upload if provided
        $logoUrl = null;
        if (isset($_FILES['logo']) && is_uploaded_file($_FILES['logo']['tmp_name'])) {
            $file = $_FILES['logo'];
            
            // Check size (max 1 MB)
            $maxBytes = 1024 * 1024;
            if ($file['size'] > $maxBytes) {
                return ['success' => false, 'message' => 'Logo file size exceeds the maximum limit of 1 MB.'];
            }

            // Check extension and mime type
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
                return ['success' => false, 'message' => 'Invalid logo format. Only JPG and PNG files are allowed.'];
            }

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);

            if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
                return ['success' => false, 'message' => 'Uploaded file is not a valid JPEG or PNG image.'];
            }

            // Save under uploads/logos/
            $uploadDir = BASE_PATH . '/uploads/logos';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
                // Create protection index / htaccess to deny direct script execution
                file_put_contents($uploadDir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\.(php|php5|phtml|phar)$\">\nDeny from all\n</FilesMatch>\n");
            }

            $safeName = 'org_logo_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destPath = $uploadDir . '/' . $safeName;

            if (!move_uploaded_file($file['tmp_name'], $destPath)) {
                return ['success' => false, 'message' => 'Failed to save uploaded logo file.'];
            }

            $logoUrl = 'uploads/logos/' . $safeName;
        }

        // Fetch existing org
        $stmtExisting = $this->db->query("SELECT id, logo_url FROM organizations ORDER BY id ASC LIMIT 1");
        $existing = $stmtExisting->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $orgId = (int)$existing['id'];
            if ($logoUrl === null) {
                $logoUrl = $existing['logo_url'];
            }
            $stmt = $this->db->prepare("UPDATE organizations 
                                        SET org_name = ?, tagline = ?, address = ?, phone = ?, email = ?, website = ?, logo_url = ?, updated_at = NOW() 
                                        WHERE id = ?");
            $stmt->execute([$orgName, $tagline, $address, $phone, $email, $website, $logoUrl, $orgId]);
        } else {
            $stmt = $this->db->prepare("INSERT INTO organizations 
                                        (org_name, tagline, address, phone, email, website, logo_url) 
                                        VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$orgName, $tagline, $address, $phone, $email, $website, $logoUrl]);
            $orgId = (int)$this->db->lastInsertId();
        }

        $this->logAudit('Profile Updated', 'ORG-' . $orgId, "Updated organization profile for '{$orgName}'");

        return [
            'success' => true,
            'message' => 'Organization profile saved successfully.',
            'data'    => [
                'id'       => $orgId,
                'org_name' => $orgName,
                'tagline'  => $tagline,
                'address'  => $address,
                'phone'    => $phone,
                'email'    => $email,
                'website'  => $website,
                'logo_url' => $logoUrl
            ]
        ];
    }

    /* =========================================================================
       2. SITES MANAGEMENT
       ========================================================================= */

    /**
     * List all sites with count of active gates per site
     */
    public function listSites(array $data = []): array
    {
        $sql = "SELECT 
                    s.*,
                    COUNT(DISTINCT CASE WHEN g.is_active = 1 THEN g.id END) AS active_gates_count,
                    COUNT(DISTINCT g.id) AS total_gates_count,
                    (SELECT COUNT(*) FROM departments WHERE org_id = s.org_id AND is_active = 1) AS active_depts_count
                FROM sites s
                LEFT JOIN gates g ON s.id = g.site_id
                GROUP BY s.id
                ORDER BY s.id ASC";
        $stmt = $this->db->query($sql);
        $sites = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($sites as &$st) {
            $st['id'] = (int)$st['id'];
            $st['is_active'] = (int)$st['is_active'];
            $st['active_gates_count'] = (int)$st['active_gates_count'];
            $st['display_type'] = !empty($st['site_type']) ? $st['site_type'] : 'Plant';
            $st['display_hours'] = !empty($st['operating_hours']) ? $st['operating_hours'] : '08:00–20:00';
            $st['display_pass_numbering'] = 'GP-{YY}-{#####}';
        }
        unset($st);

        return [
            'success' => true,
            'data'    => $sites
        ];
    }

    /**
     * Add a new site (site_name and site_code required; site_code unique)
     */
    public function addSite(array $data): array
    {
        $siteName       = trim((string)($data['site_name'] ?? ''));
        $siteCode       = strtoupper(trim((string)($data['site_code'] ?? '')));
        $siteType       = trim((string)($data['site_type'] ?? 'Plant'));
        $city           = trim((string)($data['city'] ?? ''));
        $state          = trim((string)($data['state'] ?? ''));
        $address        = trim((string)($data['address'] ?? ''));
        $operatingHours = trim((string)($data['operating_hours'] ?? '08:00–20:00'));

        if ($siteName === '') {
            return ['success' => false, 'message' => 'Site name is required.'];
        }
        if ($siteCode === '') {
            return ['success' => false, 'message' => 'Site code is required.'];
        }
        if ($siteType === '') {
            $siteType = 'Plant';
        }
        if ($operatingHours === '') {
            $operatingHours = '08:00–20:00';
        }

        // Check unique site_code
        $stmtChk = $this->db->prepare("SELECT id FROM sites WHERE LOWER(TRIM(site_code)) = LOWER(TRIM(?)) LIMIT 1");
        $stmtChk->execute([$siteCode]);
        if ($stmtChk->fetch()) {
            return ['success' => false, 'message' => "Site code '{$siteCode}' is already in use by another facility."];
        }

        // Org ID lookup
        $orgId = (int)$this->db->query("SELECT id FROM organizations ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;

        $stmt = $this->db->prepare("INSERT INTO sites (org_id, site_name, site_code, site_type, city, state, address, operating_hours, is_active) 
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->execute([$orgId, $siteName, $siteCode, $siteType, $city, $state, $address, $operatingHours]);
        $siteId = (int)$this->db->lastInsertId();

        // Ensure newly created site starts with at least one active visitor gate
        $insGate = $this->db->prepare("INSERT INTO gates (site_id, gate_name, gate_type, is_active) VALUES (?, 'Main Gate', 'visitor', 1)");
        $insGate->execute([$siteId]);

        $this->logAudit('Site Created', 'SITE-' . $siteCode, "Added facility site '{$siteName}' ({$siteCode}, {$siteType}) in {$city}, {$state}");

        return [
            'success' => true,
            'message' => "Site '{$siteName}' created successfully with default Main Gate.",
            'site_id' => $siteId
        ];
    }

    /**
     * Edit existing site
     */
    public function updateSite(array $data): array
    {
        $id             = (int)($data['id'] ?? 0);
        $siteName       = trim((string)($data['site_name'] ?? ''));
        $siteCode       = strtoupper(trim((string)($data['site_code'] ?? '')));
        $siteType       = trim((string)($data['site_type'] ?? 'Plant'));
        $city           = trim((string)($data['city'] ?? ''));
        $state          = trim((string)($data['state'] ?? ''));
        $address        = trim((string)($data['address'] ?? ''));
        $operatingHours = trim((string)($data['operating_hours'] ?? '08:00–20:00'));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'Site ID is required.'];
        }
        if ($siteName === '') {
            return ['success' => false, 'message' => 'Site name is required.'];
        }
        if ($siteCode === '') {
            return ['success' => false, 'message' => 'Site code is required.'];
        }
        if ($siteType === '') {
            $siteType = 'Plant';
        }
        if ($operatingHours === '') {
            $operatingHours = '08:00–20:00';
        }

        // Check site existence
        $stmtSite = $this->db->prepare("SELECT id, site_name FROM sites WHERE id = ? LIMIT 1");
        $stmtSite->execute([$id]);
        $existing = $stmtSite->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return ['success' => false, 'message' => 'Site not found.'];
        }

        // Check unique site_code excluding self
        $stmtChk = $this->db->prepare("SELECT id FROM sites WHERE LOWER(TRIM(site_code)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $stmtChk->execute([$siteCode, $id]);
        if ($stmtChk->fetch()) {
            return ['success' => false, 'message' => "Site code '{$siteCode}' is already in use by another facility."];
        }

        $stmt = $this->db->prepare("UPDATE sites 
                                    SET site_name = ?, site_code = ?, site_type = ?, city = ?, state = ?, address = ?, operating_hours = ?, updated_at = NOW() 
                                    WHERE id = ?");
        $stmt->execute([$siteName, $siteCode, $siteType, $city, $state, $address, $operatingHours, $id]);

        $this->logAudit('Site Updated', 'SITE-' . $siteCode, "Updated site details for '{$siteName}' ({$siteCode})");

        return [
            'success' => true,
            'message' => "Site '{$siteName}' updated successfully."
        ];
    }

    /**
     * Toggle site active status (activate/deactivate)
     */
    public function toggleSite(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Site ID is required.'];
        }

        $stmtSite = $this->db->prepare("SELECT id, site_name, site_code, is_active FROM sites WHERE id = ? LIMIT 1");
        $stmtSite->execute([$id]);
        $site = $stmtSite->fetch(PDO::FETCH_ASSOC);
        if (!$site) {
            return ['success' => false, 'message' => 'Site not found.'];
        }

        // Determine new status
        if (isset($data['is_active'])) {
            $newStatus = !empty($data['is_active']) ? 1 : 0;
        } else {
            $newStatus = ((int)$site['is_active'] === 1) ? 0 : 1;
        }

        // If deactivating, ensure we do not delete any linked data and set status to 0
        $stmt = $this->db->prepare("UPDATE sites SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$newStatus, $id]);

        $actionName = $newStatus === 1 ? 'Site Activated' : 'Site Deactivated';
        $statusText = $newStatus === 1 ? 'activated' : 'deactivated';
        $this->logAudit($actionName, 'SITE-' . $site['site_code'], "Site '{$site['site_name']}' was {$statusText}.");

        return [
            'success'   => true,
            'message'   => "Site '{$site['site_name']}' {$statusText} successfully.",
            'is_active' => $newStatus
        ];
    }

    /* =========================================================================
       3. GATES MANAGEMENT
       ========================================================================= */

    /**
     * List gates for a site
     */
    public function listGates(array $data): array
    {
        $siteId = (int)($data['site_id'] ?? 0);

        if ($siteId > 0) {
            $stmt = $this->db->prepare("SELECT g.*, s.site_name, s.site_code 
                                        FROM gates g 
                                        JOIN sites s ON g.site_id = s.id 
                                        WHERE g.site_id = ? 
                                        ORDER BY g.id ASC");
            $stmt->execute([$siteId]);
        } else {
            $stmt = $this->db->query("SELECT g.*, s.site_name, s.site_code 
                                      FROM gates g 
                                      JOIN sites s ON g.site_id = s.id 
                                      ORDER BY g.site_id ASC, g.id ASC");
        }
        $gates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($gates as &$g) {
            $g['id'] = (int)$g['id'];
            $g['site_id'] = (int)$g['site_id'];
            $g['is_active'] = (int)$g['is_active'];
        }
        unset($g);

        return [
            'success' => true,
            'data'    => $gates
        ];
    }

    /**
     * Add a gate to a site
     */
    public function addGate(array $data): array
    {
        $siteId   = (int)($data['site_id'] ?? 0);
        $gateName = trim((string)($data['gate_name'] ?? ''));
        $gateType = strtolower(trim((string)($data['gate_type'] ?? 'mixed')));

        if ($siteId <= 0) {
            return ['success' => false, 'message' => 'Site ID is required.'];
        }
        if ($gateName === '') {
            return ['success' => false, 'message' => 'Gate name is required.'];
        }
        if (!in_array($gateType, ['visitor', 'material', 'staff', 'mixed'], true)) {
            $gateType = 'mixed';
        }

        // Verify site
        $stmtSite = $this->db->prepare("SELECT id, site_name, site_code FROM sites WHERE id = ? LIMIT 1");
        $stmtSite->execute([$siteId]);
        $site = $stmtSite->fetch(PDO::FETCH_ASSOC);
        if (!$site) {
            return ['success' => false, 'message' => 'Site not found.'];
        }

        $stmt = $this->db->prepare("INSERT INTO gates (site_id, gate_name, gate_type, is_active) VALUES (?, ?, ?, 1)");
        $stmt->execute([$siteId, $gateName, $gateType]);
        $gateId = (int)$this->db->lastInsertId();

        $this->logAudit('Gate Created', 'GATE-' . $gateId, "Added {$gateType} gate '{$gateName}' to site '{$site['site_name']}'");

        return [
            'success' => true,
            'message' => "Gate '{$gateName}' added successfully to {$site['site_name']}.",
            'gate_id' => $gateId
        ];
    }

    /**
     * Update gate details
     */
    public function updateGate(array $data): array
    {
        $id       = (int)($data['id'] ?? 0);
        $gateName = trim((string)($data['gate_name'] ?? ''));
        $gateType = strtolower(trim((string)($data['gate_type'] ?? '')));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'Gate ID is required.'];
        }
        if ($gateName === '') {
            return ['success' => false, 'message' => 'Gate name is required.'];
        }
        if (!in_array($gateType, ['visitor', 'material', 'staff', 'mixed'], true)) {
            return ['success' => false, 'message' => 'Invalid gate type. Allowed types: visitor, material, staff, mixed.'];
        }

        // Fetch gate
        $stmtGate = $this->db->prepare("SELECT g.*, s.site_name FROM gates g JOIN sites s ON g.site_id = s.id WHERE g.id = ? LIMIT 1");
        $stmtGate->execute([$id]);
        $gate = $stmtGate->fetch(PDO::FETCH_ASSOC);
        if (!$gate) {
            return ['success' => false, 'message' => 'Gate not found.'];
        }

        $siteId = (int)$gate['site_id'];

        // If changing gate_type away from visitor/mixed while active, check rule:
        // A site must always keep at least one active visitor or mixed gate.
        if ((int)$gate['is_active'] === 1 && !in_array($gateType, ['visitor', 'mixed'], true) && in_array($gate['gate_type'], ['visitor', 'mixed'], true)) {
            $stmtCount = $this->db->prepare("SELECT COUNT(*) FROM gates 
                                             WHERE site_id = ? AND id != ? AND gate_type IN ('visitor', 'mixed') AND is_active = 1");
            $stmtCount->execute([$siteId, $id]);
            $otherCount = (int)$stmtCount->fetchColumn();
            if ($otherCount === 0) {
                return [
                    'success' => false,
                    'message' => "Cannot change gate type: Each site must always keep at least one active visitor or mixed gate."
                ];
            }
        }

        $stmt = $this->db->prepare("UPDATE gates SET gate_name = ?, gate_type = ? WHERE id = ?");
        $stmt->execute([$gateName, $gateType, $id]);

        $this->logAudit('Gate Updated', 'GATE-' . $id, "Updated gate '{$gateName}' ({$gateType}) at site '{$gate['site_name']}'");

        return [
            'success' => true,
            'message' => "Gate '{$gateName}' updated successfully."
        ];
    }

    /**
     * Activate or deactivate a gate
     * Enforces: A site must always keep at least one active visitor or mixed gate.
     */
    public function toggleGate(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Gate ID is required.'];
        }

        $stmtGate = $this->db->prepare("SELECT g.*, s.site_name FROM gates g JOIN sites s ON g.site_id = s.id WHERE g.id = ? LIMIT 1");
        $stmtGate->execute([$id]);
        $gate = $stmtGate->fetch(PDO::FETCH_ASSOC);
        if (!$gate) {
            return ['success' => false, 'message' => 'Gate not found.'];
        }

        $siteId = (int)$gate['site_id'];
        $currentStatus = (int)$gate['is_active'];

        if (isset($data['is_active'])) {
            $newStatus = !empty($data['is_active']) ? 1 : 0;
        } else {
            $newStatus = ($currentStatus === 1) ? 0 : 1;
        }

        // Deactivation check: If this gate is visitor or mixed, check remaining active visitor/mixed gates
        if ($newStatus === 0 && in_array($gate['gate_type'], ['visitor', 'mixed'], true)) {
            $stmtCount = $this->db->prepare("SELECT COUNT(*) FROM gates 
                                             WHERE site_id = ? AND id != ? AND gate_type IN ('visitor', 'mixed') AND is_active = 1");
            $stmtCount->execute([$siteId, $id]);
            $remainingActive = (int)$stmtCount->fetchColumn();

            if ($remainingActive === 0) {
                return [
                    'success' => false,
                    'message' => "Cannot deactivate gate: Each site must always keep at least one active visitor or mixed gate."
                ];
            }
        }

        $stmt = $this->db->prepare("UPDATE gates SET is_active = ? WHERE id = ?");
        $stmt->execute([$newStatus, $id]);

        $actionName = $newStatus === 1 ? 'Gate Activated' : 'Gate Deactivated';
        $statusText = $newStatus === 1 ? 'activated' : 'deactivated';
        $this->logAudit($actionName, 'GATE-' . $id, "Gate '{$gate['gate_name']}' at {$gate['site_name']} was {$statusText}.");

        return [
            'success'   => true,
            'message'   => "Gate '{$gate['gate_name']}' {$statusText} successfully.",
            'is_active' => $newStatus
        ];
    }

    /* =========================================================================
       4. DEPARTMENTS MANAGEMENT
       ========================================================================= */

    /**
     * List departments for an organization
     */
    public function listDepartments(array $data = []): array
    {
        $orgId = (int)($data['org_id'] ?? 1);
        if ($orgId <= 0) $orgId = 1;

        $stmt = $this->db->prepare("SELECT d.*,
                                    (SELECT COUNT(*) FROM users u WHERE u.dept_id = d.id AND u.is_active = 1) AS users_count,
                                    (SELECT COUNT(*) FROM appointments a WHERE a.dept_id = d.id) AS appointments_count
                                    FROM departments d 
                                    WHERE d.org_id = ? 
                                    ORDER BY d.dept_name ASC");
        $stmt->execute([$orgId]);
        $depts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($depts as &$dp) {
            $dp['id'] = (int)$dp['id'];
            $dp['org_id'] = (int)($dp['org_id'] ?? 1);
            $dp['is_active'] = (int)$dp['is_active'];
            $dp['users_count'] = (int)$dp['users_count'];
            $dp['appointments_count'] = (int)$dp['appointments_count'];
        }
        unset($dp);

        return [
            'success' => true,
            'data'    => $depts
        ];
    }

    /**
     * Add department to an organization
     */
    public function addDepartment(array $data): array
    {
        $deptName = trim((string)($data['dept_name'] ?? ''));
        $orgId    = (int)($data['org_id'] ?? 1);
        if ($orgId <= 0) $orgId = 1;

        if ($deptName === '') {
            return ['success' => false, 'message' => 'Department name is required.'];
        }

        // Check duplicate name within organization
        $stmtChk = $this->db->prepare("SELECT id FROM departments WHERE org_id = ? AND LOWER(TRIM(dept_name)) = LOWER(TRIM(?)) LIMIT 1");
        $stmtChk->execute([$orgId, $deptName]);
        if ($stmtChk->fetch()) {
            return ['success' => false, 'message' => "Department '{$deptName}' already exists in this organization."];
        }

        $stmt = $this->db->prepare("INSERT INTO departments (org_id, dept_name, is_active) VALUES (?, ?, 1)");
        $stmt->execute([$orgId, $deptName]);
        $deptId = (int)$this->db->lastInsertId();

        $this->logAudit('Department Created', 'DEPT-' . $deptId, "Added department '{$deptName}'");

        return [
            'success' => true,
            'message' => "Department '{$deptName}' added successfully.",
            'dept_id' => $deptId
        ];
    }

    /**
     * Update department details
     */
    public function updateDepartment(array $data): array
    {
        $id       = (int)($data['id'] ?? 0);
        $deptName = trim((string)($data['dept_name'] ?? ''));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'Department ID is required.'];
        }
        if ($deptName === '') {
            return ['success' => false, 'message' => 'Department name is required.'];
        }

        $stmtDept = $this->db->prepare("SELECT d.* FROM departments d WHERE d.id = ? LIMIT 1");
        $stmtDept->execute([$id]);
        $dept = $stmtDept->fetch(PDO::FETCH_ASSOC);
        if (!$dept) {
            return ['success' => false, 'message' => 'Department not found.'];
        }

        $orgId = (int)($dept['org_id'] ?? 1);

        // Check duplicate within organization excluding self
        $stmtChk = $this->db->prepare("SELECT id FROM departments WHERE org_id = ? AND LOWER(TRIM(dept_name)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $stmtChk->execute([$orgId, $deptName, $id]);
        if ($stmtChk->fetch()) {
            return ['success' => false, 'message' => "Department '{$deptName}' already exists in this organization."];
        }

        $stmt = $this->db->prepare("UPDATE departments SET dept_name = ? WHERE id = ?");
        $stmt->execute([$deptName, $id]);

        $this->logAudit('Department Updated', 'DEPT-' . $id, "Updated department to '{$deptName}'");

        return [
            'success' => true,
            'message' => "Department '{$deptName}' updated successfully."
        ];
    }

    /**
     * Toggle department active status
     */
    public function toggleDepartment(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Department ID is required.'];
        }

        $stmtDept = $this->db->prepare("SELECT d.* FROM departments d WHERE d.id = ? LIMIT 1");
        $stmtDept->execute([$id]);
        $dept = $stmtDept->fetch(PDO::FETCH_ASSOC);
        if (!$dept) {
            return ['success' => false, 'message' => 'Department not found.'];
        }

        $currentStatus = (int)$dept['is_active'];
        if (isset($data['is_active'])) {
            $newStatus = !empty($data['is_active']) ? 1 : 0;
        } else {
            $newStatus = ($currentStatus === 1) ? 0 : 1;
        }

        $stmt = $this->db->prepare("UPDATE departments SET is_active = ? WHERE id = ?");
        $stmt->execute([$newStatus, $id]);

        $actionName = $newStatus === 1 ? 'Department Activated' : 'Department Deactivated';
        $statusText = $newStatus === 1 ? 'activated' : 'deactivated';
        $this->logAudit($actionName, 'DEPT-' . $id, "Department '{$dept['dept_name']}' was {$statusText}.");

        return [
            'success'   => true,
            'message'   => "Department '{$dept['dept_name']}' {$statusText} successfully.",
            'is_active' => $newStatus
        ];
    }

    /**
     * Delete department - only allowed if not used by any user or appointment
     */
    public function deleteDepartment(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Department ID is required.'];
        }

        $stmtDept = $this->db->prepare("SELECT d.* FROM departments d WHERE d.id = ? LIMIT 1");
        $stmtDept->execute([$id]);
        $dept = $stmtDept->fetch(PDO::FETCH_ASSOC);
        if (!$dept) {
            return ['success' => false, 'message' => 'Department not found.'];
        }

        // Check if used by user
        $stmtUser = $this->db->prepare("SELECT COUNT(*) FROM users WHERE dept_id = ?");
        $stmtUser->execute([$id]);
        $userCount = (int)$stmtUser->fetchColumn();

        // Check if used by appointment
        $stmtApt = $this->db->prepare("SELECT COUNT(*) FROM appointments WHERE dept_id = ?");
        $stmtApt->execute([$id]);
        $aptCount = (int)$stmtApt->fetchColumn();

        if ($userCount > 0 || $aptCount > 0) {
            $details = [];
            if ($userCount > 0) $details[] = "{$userCount} employee(s)";
            if ($aptCount > 0) $details[] = "{$aptCount} appointment(s)";
            $detailStr = implode(' and ', $details);

            return [
                'success' => false,
                'message' => "Cannot delete department: This department is assigned to {$detailStr}. Please deactivate it instead."
            ];
        }

        $stmtDel = $this->db->prepare("DELETE FROM departments WHERE id = ?");
        $stmtDel->execute([$id]);

        $this->logAudit('Department Deleted', 'DEPT-' . $id, "Deleted department '{$dept['dept_name']}'");

        return [
            'success' => true,
            'message' => "Department '{$dept['dept_name']}' deleted successfully."
        ];
    }

    /* =========================================================================
       5. PARKING AREAS MANAGEMENT
       ========================================================================= */

    public function listParkingAreas(array $data): array
    {
        try {
            vehicle_log_ensure_schema($this->db);
            $siteId = (int)($data['site_id'] ?? 0);
            if ($siteId > 0) {
                $stmt = $this->db->prepare("SELECT pa.*, s.site_name, s.site_code,
                    (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS vehicles_inside
                    FROM parking_areas pa
                    JOIN sites s ON pa.site_id = s.id
                    WHERE pa.site_id = ?
                    ORDER BY pa.area_name ASC");
                $stmt->execute([$siteId]);
            } else {
                $stmt = $this->db->query("SELECT pa.*, s.site_name, s.site_code,
                    (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS vehicles_inside
                    FROM parking_areas pa
                    JOIN sites s ON pa.site_id = s.id
                    ORDER BY pa.site_id ASC, pa.area_name ASC");
            }
            $areas = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($areas as &$a) {
                $a['id'] = (int)$a['id'];
                $a['site_id'] = (int)$a['site_id'];
                $a['capacity'] = (int)$a['capacity'];
                $a['vehicles_inside'] = (int)$a['vehicles_inside'];
                $a['is_active'] = (int)$a['is_active'];
            }
            unset($a);
            return ['success' => true, 'data' => $areas];
        } catch (Throwable $e) {
            error_log("listParkingAreas error: " . $e->getMessage());
            return ['success' => true, 'data' => []];
        }
    }

    public function addParkingArea(array $data): array
    {
        $siteId = (int)($data['site_id'] ?? 0);
        $areaName = trim((string)($data['area_name'] ?? ''));
        $areaType = trim((string)($data['area_type'] ?? 'Visitor'));
        $capacity = (int)($data['capacity'] ?? 20);

        if ($siteId <= 0) return ['success' => false, 'message' => 'Site ID is required.'];
        if ($areaName === '') return ['success' => false, 'message' => 'Parking area name is required.'];
        if ($capacity <= 0) return ['success' => false, 'message' => 'Capacity must be greater than zero.'];

        $validTypes = ['Visitor', 'Contractor / Worker', 'Staff', 'Other'];
        if (!in_array($areaType, $validTypes, true)) $areaType = 'Visitor';

        $stmtSite = $this->db->prepare("SELECT site_name FROM sites WHERE id = ? LIMIT 1");
        $stmtSite->execute([$siteId]);
        $siteName = $stmtSite->fetchColumn();
        if (!$siteName) return ['success' => false, 'message' => 'Site not found.'];

        $chk = $this->db->prepare("SELECT id FROM parking_areas WHERE site_id = ? AND area_name = ? LIMIT 1");
        $chk->execute([$siteId, $areaName]);
        if ($chk->fetch()) return ['success' => false, 'message' => "A parking area named '{$areaName}' already exists at this site."];

        $ins = $this->db->prepare("INSERT INTO parking_areas (site_id, area_name, area_type, capacity, is_active) VALUES (?, ?, ?, ?, 1)");
        $ins->execute([$siteId, $areaName, $areaType, $capacity]);
        $id = (int)$this->db->lastInsertId();

        $this->logAudit('Parking Area Created', 'PA-' . $id, "Added parking area '{$areaName}' (capacity {$capacity}, {$areaType}) to site '{$siteName}'");
        return ['success' => true, 'message' => "Parking area '{$areaName}' added successfully.", 'id' => $id];
    }

    public function updateParkingArea(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $areaName = trim((string)($data['area_name'] ?? ''));
        $areaType = trim((string)($data['area_type'] ?? 'Visitor'));
        $capacity = (int)($data['capacity'] ?? 0);

        if ($id <= 0) return ['success' => false, 'message' => 'Parking area ID is required.'];
        if ($areaName === '') return ['success' => false, 'message' => 'Area name is required.'];
        if ($capacity <= 0) return ['success' => false, 'message' => 'Capacity must be greater than zero.'];

        $validTypes = ['Visitor', 'Contractor / Worker', 'Staff', 'Other'];
        if (!in_array($areaType, $validTypes, true)) $areaType = 'Visitor';

        $stmt = $this->db->prepare("SELECT pa.*, s.site_name,
            (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS vehicles_inside
            FROM parking_areas pa JOIN sites s ON pa.site_id = s.id WHERE pa.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $area = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$area) return ['success' => false, 'message' => 'Parking area not found.'];

        $inside = (int)$area['vehicles_inside'];
        if ($capacity < $inside) {
            return ['success' => false, 'message' => "Capacity cannot go below {$inside} (the number of vehicles currently inside this area)."];
        }

        $chk = $this->db->prepare("SELECT id FROM parking_areas WHERE site_id = ? AND area_name = ? AND id != ? LIMIT 1");
        $chk->execute([(int)$area['site_id'], $areaName, $id]);
        if ($chk->fetch()) return ['success' => false, 'message' => "Another parking area with name '{$areaName}' already exists at this site."];

        $up = $this->db->prepare("UPDATE parking_areas SET area_name = ?, area_type = ?, capacity = ? WHERE id = ?");
        $up->execute([$areaName, $areaType, $capacity, $id]);

        $this->logAudit('Parking Area Updated', 'PA-' . $id, "Updated parking area '{$areaName}' (capacity {$capacity}, {$areaType}) at site '{$area['site_name']}'");
        return ['success' => true, 'message' => "Parking area '{$areaName}' updated successfully."];
    }

    public function toggleParkingArea(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) return ['success' => false, 'message' => 'Parking area ID is required.'];

        $stmt = $this->db->prepare("SELECT pa.*, s.site_name,
            (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS vehicles_inside
            FROM parking_areas pa JOIN sites s ON pa.site_id = s.id WHERE pa.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $area = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$area) return ['success' => false, 'message' => 'Parking area not found.'];

        $currentStatus = (int)$area['is_active'];
        $newStatus = isset($data['is_active']) ? (int)$data['is_active'] : ($currentStatus === 1 ? 0 : 1);

        if ($newStatus === 0) {
            $inside = (int)$area['vehicles_inside'];
            if ($inside > 0) {
                return ['success' => false, 'message' => "Cannot deactivate parking area: there are {$inside} vehicles currently inside."];
            }
        }

        $up = $this->db->prepare("UPDATE parking_areas SET is_active = ? WHERE id = ?");
        $up->execute([$newStatus, $id]);

        $statusText = $newStatus === 1 ? 'activated' : 'deactivated';
        $this->logAudit('Parking Area ' . ucfirst($statusText), 'PA-' . $id, "Parking area '{$area['area_name']}' was {$statusText} at site '{$area['site_name']}'");

        return ['success' => true, 'message' => "Parking area '{$area['area_name']}' {$statusText} successfully.", 'is_active' => $newStatus];
    }

    /* =========================================================================
       AUDIT HELPER
       ========================================================================= */

    private function logAudit(string $action, string $recordRef, ?string $reason = null): void
    {
        try {
            $stmt = $this->db->prepare("INSERT INTO audit_logs 
                (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'System',
                $this->actor['role'] ?? 'system',
                $action,
                $recordRef,
                $reason,
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Internal API'
            ]);
        } catch (Exception $e) {
            error_log("OrganizationApi::logAudit error: " . $e->getMessage());
        }
    }
}

// Router and direct execution support
$api = new OrganizationApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'get_profile';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

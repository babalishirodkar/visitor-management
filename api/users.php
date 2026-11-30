<?php


if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class UsersApi
{
    private PDO $db;
    private array $currentUser;
    private array $actor;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();

        $action = trim(strtolower($action));

        // Read actions vs Write actions
        $readActions = [
            'list', 'get_users', 'users',
            'get', 'user', 'get_user',
            'departments', 'get_departments',
            'meta', 'get_meta',
            'download_template'
        ];

        $isWrite = !in_array($action, $readActions, true);

        // Permission check: only super_admin and org_admin can perform write actions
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
                'list', 'get_users', 'users'          => $this->listUsers($data),
                'get', 'user', 'get_user'             => $this->getUser($data),
                'add', 'create', 'create_user'        => $this->addUser($data),
                'update', 'edit', 'edit_user'         => $this->updateUser($data),
                'toggle_status', 'toggle', 'toggle_user',
                'deactivate', 'activate'              => $this->toggleUser($data),
                'reset_password', 'reset'             => $this->resetPassword($data),
                'import', 'import_employees'          => $this->importEmployees($data),
                'download_template'                   => $this->downloadTemplate(),
                'departments', 'get_departments'      => $this->getDepartmentsBySite($data),
                'meta', 'get_meta'                    => $this->getMeta(),
                default                               => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("UsersApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /* =========================================================================
       1. LIST USERS
       ========================================================================= */

    /**
     * List users joined to roles, sites, departments
     * Supports search (name, employee_id, dept_name, email) and filters (role, site, status)
     */
    public function listUsers(array $filters = []): array
    {
        $sql = "SELECT 
                    u.id,
                    u.org_id,
                    u.site_id,
                    u.dept_id,
                    u.role_id,
                    COALESCE(u.employee_id, '') AS employee_id,
                    u.name,
                    u.email,
                    COALESCE(u.phone, '') AS phone,
                    COALESCE(u.designation, '') AS designation,
                    u.is_active,
                    u.last_login_at,
                    u.created_at,
                    r.role_key,
                    r.role_name,
                    COALESCE(s.site_name, 'Unassigned') AS site_name,
                    COALESCE(s.site_code, '') AS site_code,
                    COALESCE(d.dept_name, '—') AS dept_name
                FROM users u
                JOIN roles r ON u.role_id = r.id
                LEFT JOIN sites s ON u.site_id = s.id
                LEFT JOIN departments d ON u.dept_id = d.id
                WHERE 1=1";

        $params = [];

        // Search by name, employee_id, or department
        $search = trim((string)($filters['search'] ?? ($filters['q'] ?? '')));
        if ($search !== '') {
            $sql .= " AND (u.name LIKE ? OR u.employee_id LIKE ? OR d.dept_name LIKE ? OR u.email LIKE ?)";
            $term = '%' . $search . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        // Filter by role (key or id)
        $roleFilter = trim((string)($filters['role_key'] ?? ($filters['role'] ?? '')));
        if ($roleFilter !== '' && $roleFilter !== 'all') {
            if (is_numeric($roleFilter)) {
                $sql .= " AND u.role_id = ?";
                $params[] = (int)$roleFilter;
            } else {
                $sql .= " AND r.role_key = ?";
                $params[] = $roleFilter;
            }
        }

        // Filter by site (name or id)
        $siteFilter = trim((string)($filters['site_id'] ?? ($filters['site_name'] ?? ($filters['site'] ?? ''))));
        if ($siteFilter !== '' && $siteFilter !== 'all') {
            if (is_numeric($siteFilter)) {
                $sql .= " AND u.site_id = ?";
                $params[] = (int)$siteFilter;
            } else {
                $sql .= " AND s.site_name = ?";
                $params[] = $siteFilter;
            }
        }

        // Filter by status (active/inactive)
        $statusFilter = trim(strtolower((string)($filters['status'] ?? '')));
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            if ($statusFilter === 'active' || $statusFilter === '1') {
                $sql .= " AND u.is_active = 1";
            } elseif ($statusFilter === 'inactive' || $statusFilter === '0') {
                $sql .= " AND u.is_active = 0";
            }
        }

        $sql .= " ORDER BY u.id ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['org_id'] = (int)$row['org_id'];
            $row['site_id'] = $row['site_id'] !== null ? (int)$row['site_id'] : null;
            $row['dept_id'] = $row['dept_id'] !== null ? (int)$row['dept_id'] : null;
            $row['role_id'] = (int)$row['role_id'];
            $row['is_active'] = (int)$row['is_active'];
        }
        unset($row);

        return [
            'success' => true,
            'data'    => $rows,
            'count'   => count($rows)
        ];
    }

    /* =========================================================================
       2. GET SINGLE USER
       ========================================================================= */

    public function getUser(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'User ID is required.'];
        }

        $stmt = $this->db->prepare("SELECT 
                                        u.id, u.org_id, u.site_id, u.dept_id, u.role_id,
                                        COALESCE(u.employee_id, '') AS employee_id,
                                        u.name, u.email,
                                        COALESCE(u.phone, '') AS phone,
                                        COALESCE(u.designation, '') AS designation,
                                        u.is_active, u.created_at,
                                        r.role_key, r.role_name,
                                        COALESCE(s.site_name, '') AS site_name,
                                        COALESCE(s.site_code, '') AS site_code,
                                        COALESCE(d.dept_name, '') AS dept_name
                                    FROM users u
                                    JOIN roles r ON u.role_id = r.id
                                    LEFT JOIN sites s ON u.site_id = s.id
                                    LEFT JOIN departments d ON u.dept_id = d.id
                                    WHERE u.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            return ['success' => false, 'message' => 'User not found.'];
        }

        $user['id'] = (int)$user['id'];
        $user['site_id'] = $user['site_id'] !== null ? (int)$user['site_id'] : null;
        $user['dept_id'] = $user['dept_id'] !== null ? (int)$user['dept_id'] : null;
        $user['role_id'] = (int)$user['role_id'];
        $user['is_active'] = (int)$user['is_active'];

        return [
            'success' => true,
            'data'    => $user
        ];
    }

    /* =========================================================================
       3. ADD USER
       ========================================================================= */

    /**
     * Add user:
     * employee_id (unique), name, email (unique), phone, designation, role, site, department (chosen site only), status
     * Generates a temporary password, stores with password_hash(); shows it once to the admin.
     */
    public function addUser(array $data): array
    {
        $actorRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');

        $employeeId  = trim((string)($data['employee_id'] ?? ''));
        $name        = trim((string)($data['name'] ?? ''));
        $email       = trim((string)($data['email'] ?? ''));
        $phone       = trim((string)($data['phone'] ?? ''));
        $designation = trim((string)($data['designation'] ?? ''));
        $roleInput   = trim((string)($data['role'] ?? ($data['role_id'] ?? '')));
        $siteInput   = trim((string)($data['site'] ?? ($data['site_id'] ?? '')));
        $deptInput   = trim((string)($data['department'] ?? ($data['dept_id'] ?? '')));
        $isActive    = isset($data['is_active']) ? (!empty($data['is_active']) ? 1 : 0) : 1;

        if ($employeeId === '') {
            return ['success' => false, 'message' => 'Employee ID is required.'];
        }
        if ($name === '') {
            return ['success' => false, 'message' => 'Full name is required.'];
        }
        if ($email === '') {
            return ['success' => false, 'message' => 'Email address is required.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Please provide a valid email address.'];
        }
        if ($roleInput === '') {
            return ['success' => false, 'message' => 'Role is required.'];
        }
        if ($siteInput === '') {
            return ['success' => false, 'message' => 'Site location is required.'];
        }

        // Check unique employee_id
        $stmtChkEmp = $this->db->prepare("SELECT id FROM users WHERE LOWER(TRIM(employee_id)) = LOWER(TRIM(?)) LIMIT 1");
        $stmtChkEmp->execute([$employeeId]);
        if ($stmtChkEmp->fetch()) {
            return ['success' => false, 'message' => "Employee ID '{$employeeId}' is already registered."];
        }

        // Check unique email
        $stmtChkEmail = $this->db->prepare("SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) LIMIT 1");
        $stmtChkEmail->execute([$email]);
        if ($stmtChkEmail->fetch()) {
            return ['success' => false, 'message' => "Email address '{$email}' is already in use."];
        }

        // Resolve role
        $role = $this->resolveRole($roleInput);
        if (!$role) {
            return ['success' => false, 'message' => 'Invalid role specified.'];
        }

        // Permission: org_admin cannot create super_admin
        if ($actorRole === 'org_admin' && $role['role_key'] === 'super_admin') {
            return ['success' => false, 'message' => 'Organization Admins cannot create Super Admin accounts.'];
        }

        // Resolve site
        $site = $this->resolveSite($siteInput);
        if (!$site) {
            return ['success' => false, 'message' => 'Invalid site specified.'];
        }

        // Resolve department independently of site
        $deptId = null;
        if ($deptInput !== '') {
            $dept = $this->resolveDepartment($deptInput);
            if (!$dept) {
                return ['success' => false, 'message' => "The selected department is invalid."];
            }
            $deptId = (int)$dept['id'];
        }

        // Default org_id
        $orgId = (int)$this->db->query("SELECT id FROM organizations ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;

        // Generate temporary password
        $tempPassword = $this->generateTempPassword();
        $passwordHash = password_hash($tempPassword, PASSWORD_DEFAULT);

        $stmt = $this->db->prepare("INSERT INTO users 
            (org_id, site_id, dept_id, role_id, employee_id, name, email, password_hash, phone, designation, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $orgId,
            $site['id'],
            $deptId,
            $role['id'],
            $employeeId,
            $name,
            $email,
            $passwordHash,
            $phone,
            $designation,
            $isActive
        ]);

        $newUserId = (int)$this->db->lastInsertId();

        // Audit log (never log the plain password!)
        $this->logAudit('User Created', 'USER-' . $employeeId, "Created user '{$name}' ({$employeeId}, {$role['role_name']}) at {$site['site_name']}");

        return [
            'success'       => true,
            'message'       => "User '{$name}' created successfully.",
            'temp_password' => $tempPassword,
            'user_id'       => $newUserId,
            'user'          => [
                'id'          => $newUserId,
                'employee_id' => $employeeId,
                'name'        => $name,
                'email'       => $email,
                'role_name'   => $role['role_name'],
                'role_key'    => $role['role_key'],
                'site_name'   => $site['site_name'],
                'is_active'   => $isActive
            ]
        ];
    }

    /* =========================================================================
       4. UPDATE USER
       ========================================================================= */

    /**
     * Edit user details: all fields except password.
     */
    public function updateUser(array $data): array
    {
        $actorRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');

        $id          = (int)($data['id'] ?? 0);
        $employeeId  = trim((string)($data['employee_id'] ?? ''));
        $name        = trim((string)($data['name'] ?? ''));
        $email       = trim((string)($data['email'] ?? ''));
        $phone       = trim((string)($data['phone'] ?? ''));
        $designation = trim((string)($data['designation'] ?? ''));
        $roleInput   = trim((string)($data['role'] ?? ($data['role_id'] ?? '')));
        $siteInput   = trim((string)($data['site'] ?? ($data['site_id'] ?? '')));
        $deptInput   = trim((string)($data['department'] ?? ($data['dept_id'] ?? '')));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'User ID is required.'];
        }
        if ($employeeId === '') {
            return ['success' => false, 'message' => 'Employee ID is required.'];
        }
        if ($name === '') {
            return ['success' => false, 'message' => 'Full name is required.'];
        }
        if ($email === '') {
            return ['success' => false, 'message' => 'Email address is required.'];
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Please provide a valid email address.'];
        }
        if ($roleInput === '') {
            return ['success' => false, 'message' => 'Role is required.'];
        }
        if ($siteInput === '') {
            return ['success' => false, 'message' => 'Site location is required.'];
        }

        // Fetch target user
        $stmtUser = $this->db->prepare("SELECT u.*, r.role_key, r.role_name FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? LIMIT 1");
        $stmtUser->execute([$id]);
        $targetUser = $stmtUser->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            return ['success' => false, 'message' => 'User not found.'];
        }

        // Permission: org_admin cannot modify a super_admin
        if ($actorRole === 'org_admin' && $targetUser['role_key'] === 'super_admin') {
            return ['success' => false, 'message' => 'Organization Admins cannot modify Super Admin accounts.'];
        }

        // Resolve new role
        $role = $this->resolveRole($roleInput);
        if (!$role) {
            return ['success' => false, 'message' => 'Invalid role specified.'];
        }

        // Permission: org_admin cannot change a user to super_admin
        if ($actorRole === 'org_admin' && $role['role_key'] === 'super_admin') {
            return ['success' => false, 'message' => 'Organization Admins cannot assign the Super Admin role.'];
        }

        // Status preservation or change
        $isActive = isset($data['is_active']) ? (!empty($data['is_active']) ? 1 : 0) : (int)$targetUser['is_active'];

        // Rule: Do not deactivate or change the role of the last active super_admin
        if ($targetUser['role_key'] === 'super_admin' && (int)$targetUser['is_active'] === 1) {
            if ($role['role_key'] !== 'super_admin' || $isActive === 0) {
                $stmtSuper = $this->db->prepare("SELECT COUNT(*) FROM users u 
                                                 JOIN roles r ON u.role_id = r.id 
                                                 WHERE r.role_key = 'super_admin' AND u.is_active = 1 AND u.id != ?");
                $stmtSuper->execute([$id]);
                $otherActiveSuper = (int)$stmtSuper->fetchColumn();
                if ($otherActiveSuper === 0) {
                    return [
                        'success' => false,
                        'message' => 'Cannot change the role or deactivate the last active Super Admin.'
                    ];
                }
            }
        }

        // Check unique employee_id excluding self
        $stmtChkEmp = $this->db->prepare("SELECT id FROM users WHERE LOWER(TRIM(employee_id)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $stmtChkEmp->execute([$employeeId, $id]);
        if ($stmtChkEmp->fetch()) {
            return ['success' => false, 'message' => "Employee ID '{$employeeId}' is already registered to another user."];
        }

        // Check unique email excluding self
        $stmtChkEmail = $this->db->prepare("SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $stmtChkEmail->execute([$email, $id]);
        if ($stmtChkEmail->fetch()) {
            return ['success' => false, 'message' => "Email address '{$email}' is already in use by another user."];
        }

        // Resolve site
        $site = $this->resolveSite($siteInput);
        if (!$site) {
            return ['success' => false, 'message' => 'Invalid site specified.'];
        }

        // Resolve department independently of site
        $deptId = null;
        if ($deptInput !== '') {
            $dept = $this->resolveDepartment($deptInput);
            if (!$dept) {
                return ['success' => false, 'message' => "The selected department is invalid."];
            }
            $deptId = (int)$dept['id'];
        }

        $stmt = $this->db->prepare("UPDATE users 
            SET employee_id = ?, name = ?, email = ?, phone = ?, designation = ?, 
                role_id = ?, site_id = ?, dept_id = ?, is_active = ?, updated_at = NOW() 
            WHERE id = ?");
        $stmt->execute([
            $employeeId,
            $name,
            $email,
            $phone,
            $designation,
            $role['id'],
            $site['id'],
            $deptId,
            $isActive,
            $id
        ]);

        $this->logAudit('User Updated', 'USER-' . $employeeId, "Updated profile for user '{$name}' ({$employeeId})");

        return [
            'success' => true,
            'message' => "User '{$name}' updated successfully."
        ];
    }

    /* =========================================================================
       5. TOGGLE USER STATUS (ACTIVATE / DEACTIVATE)
       ========================================================================= */

    /**
     * Activate or deactivate instead of delete.
     * Enforces: Do not deactivate the last active super_admin.
     */
    public function toggleUser(array $data): array
    {
        $actorRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');

        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'User ID is required.'];
        }

        $stmtUser = $this->db->prepare("SELECT u.*, r.role_key, r.role_name FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? LIMIT 1");
        $stmtUser->execute([$id]);
        $targetUser = $stmtUser->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            return ['success' => false, 'message' => 'User not found.'];
        }

        // Permission: org_admin cannot deactivate super_admin
        if ($actorRole === 'org_admin' && $targetUser['role_key'] === 'super_admin') {
            return ['success' => false, 'message' => 'Organization Admins cannot modify Super Admin accounts.'];
        }

        $currentStatus = (int)$targetUser['is_active'];
        if (isset($data['is_active'])) {
            $newStatus = !empty($data['is_active']) ? 1 : 0;
        } else {
            $newStatus = ($currentStatus === 1) ? 0 : 1;
        }

        // If deactivating, protect last active super_admin
        if ($newStatus === 0 && $targetUser['role_key'] === 'super_admin') {
            $stmtSuper = $this->db->prepare("SELECT COUNT(*) FROM users u 
                                             JOIN roles r ON u.role_id = r.id 
                                             WHERE r.role_key = 'super_admin' AND u.is_active = 1 AND u.id != ?");
            $stmtSuper->execute([$id]);
            $otherActiveSuper = (int)$stmtSuper->fetchColumn();
            if ($otherActiveSuper === 0) {
                return [
                    'success' => false,
                    'message' => 'Cannot deactivate the last active Super Admin.'
                ];
            }
        }

        $stmt = $this->db->prepare("UPDATE users SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$newStatus, $id]);

        $actionName = ($newStatus === 1) ? 'User Activated' : 'User Deactivated';
        $statusText = ($newStatus === 1) ? 'activated' : 'deactivated';
        $empRef = !empty($targetUser['employee_id']) ? $targetUser['employee_id'] : 'ID-' . $id;

        $this->logAudit($actionName, 'USER-' . $empRef, "User '{$targetUser['name']}' ({$empRef}) was {$statusText}.");

        return [
            'success'   => true,
            'message'   => "User '{$targetUser['name']}' {$statusText} successfully.",
            'is_active' => $newStatus
        ];
    }

    /* =========================================================================
       6. RESET PASSWORD
       ========================================================================= */

    /**
     * Generates a new temporary password the same way as add.
     * Shows it once to the admin and never stores or logs it in plain text.
     */
    public function resetPassword(array $data): array
    {
        $actorRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');

        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'User ID is required.'];
        }

        $stmtUser = $this->db->prepare("SELECT u.*, r.role_key FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? LIMIT 1");
        $stmtUser->execute([$id]);
        $targetUser = $stmtUser->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            return ['success' => false, 'message' => 'User not found.'];
        }

        // Permission: org_admin cannot reset super_admin password
        if ($actorRole === 'org_admin' && $targetUser['role_key'] === 'super_admin') {
            return ['success' => false, 'message' => 'Organization Admins cannot reset passwords for Super Admin accounts.'];
        }

        $tempPassword = $this->generateTempPassword();
        $passwordHash = password_hash($tempPassword, PASSWORD_DEFAULT);

        $stmt = $this->db->prepare("UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$passwordHash, $id]);

        $empRef = !empty($targetUser['employee_id']) ? $targetUser['employee_id'] : 'ID-' . $id;

        // Never log the plain text password in audit_logs!
        $this->logAudit('Password Reset', 'USER-' . $empRef, "Password reset by admin for user '{$targetUser['name']}' ({$empRef})");

        return [
            'success'       => true,
            'message'       => "Password for '{$targetUser['name']}' reset successfully.",
            'temp_password' => $tempPassword
        ];
    }

    /* =========================================================================
       7. IMPORT EMPLOYEES VIA CSV
       ========================================================================= */

    /**
     * Accept a CSV (employee_id, name, email, phone, designation, role_key, site_code, department).
     * Validate every row, report errors per row and import only valid rows.
     * Roles and sites must already exist.
     */
    public function importEmployees(array $data): array
    {
        $actorRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');

        $csvLines = [];

        // Check if file was uploaded
        if (isset($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            $handle = fopen($_FILES['file']['tmp_name'], 'r');
            if ($handle === false) {
                return ['success' => false, 'message' => 'Failed to read uploaded CSV file.'];
            }
            while (($row = fgetcsv($handle)) !== false) {
                $csvLines[] = $row;
            }
            fclose($handle);
        } elseif (!empty($data['csv_content'])) {
            // String content passed in body
            $rawLines = explode("\n", trim((string)$data['csv_content']));
            foreach ($rawLines as $line) {
                $line = trim($line);
                if ($line === '') continue;
                $csvLines[] = str_getcsv($line);
            }
        } else {
            return ['success' => false, 'message' => 'Please upload a CSV file or provide CSV content.'];
        }

        if (count($csvLines) < 2) {
            return ['success' => false, 'message' => 'CSV file is empty or missing data rows. Expected header + rows.'];
        }

        // Normalize header row
        $rawHeaders = array_shift($csvLines);
        $headers = array_map(function ($h) {
            return strtolower(trim(preg_replace('/[\x{FEFF}]/u', '', (string)$h)));
        }, $rawHeaders);

        // Required column mapping
        $colMap = [
            'employee_id' => array_search('employee_id', $headers, true),
            'name'        => array_search('name', $headers, true),
            'email'       => array_search('email', $headers, true),
            'phone'       => array_search('phone', $headers, true),
            'designation' => array_search('designation', $headers, true),
            'role_key'    => array_search('role_key', $headers, true),
            'site_code'   => array_search('site_code', $headers, true),
            'department'  => array_search('department', $headers, true),
        ];

        // Fallbacks for header aliases
        if ($colMap['employee_id'] === false) $colMap['employee_id'] = array_search('empid', $headers, true);
        if ($colMap['employee_id'] === false) $colMap['employee_id'] = array_search('employee id', $headers, true);
        if ($colMap['name'] === false) $colMap['name'] = array_search('full_name', $headers, true);
        if ($colMap['name'] === false) $colMap['name'] = array_search('full name', $headers, true);
        if ($colMap['role_key'] === false) $colMap['role_key'] = array_search('role', $headers, true);
        if ($colMap['site_code'] === false) $colMap['site_code'] = array_search('site', $headers, true);
        if ($colMap['department'] === false) $colMap['department'] = array_search('dept', $headers, true);

        // Check required columns exist in header
        if ($colMap['employee_id'] === false || $colMap['name'] === false || $colMap['email'] === false ||
            $colMap['role_key'] === false || $colMap['site_code'] === false) {
            return [
                'success' => false,
                'message' => 'Invalid CSV format. Missing required columns: employee_id, name, email, role_key, site_code'
            ];
        }

        // Preload roles
        $roles = $this->db->query("SELECT id, role_key, role_name FROM roles")->fetchAll(PDO::FETCH_ASSOC);
        $roleMap = [];
        foreach ($roles as $r) {
            $roleMap[strtolower(trim($r['role_key']))] = (int)$r['id'];
            $roleMap[strtolower(trim($r['role_name']))] = (int)$r['id'];
        }

        // Preload sites
        $sites = $this->db->query("SELECT id, site_code, site_name FROM sites")->fetchAll(PDO::FETCH_ASSOC);
        $siteMap = [];
        foreach ($sites as $s) {
            if (!empty($s['site_code'])) {
                $siteMap[strtolower(trim($s['site_code']))] = (int)$s['id'];
            }
            $siteMap[strtolower(trim($s['site_name']))] = (int)$s['id'];
        }

        // Preload departments (organization-wide)
        $depts = $this->db->query("SELECT id, dept_name FROM departments WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC);
        $deptMap = []; // [lower_dept_name] = dept_id
        foreach ($depts as $d) {
            $deptMap[strtolower(trim($d['dept_name']))] = (int)$d['id'];
        }

        // Preload existing unique keys
        $existingEmp = $this->db->query("SELECT LOWER(TRIM(employee_id)) FROM users WHERE employee_id IS NOT NULL AND employee_id != ''")->fetchAll(PDO::FETCH_COLUMN);
        $empSet = array_flip($existingEmp);

        $existingEmails = $this->db->query("SELECT LOWER(TRIM(email)) FROM users")->fetchAll(PDO::FETCH_COLUMN);
        $emailSet = array_flip($existingEmails);

        $orgId = (int)$this->db->query("SELECT id FROM organizations ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1;

        $batchEmpSet   = [];
        $batchEmailSet = [];
        $rowErrors     = [];
        $validRows     = [];

        $rowNum = 1; // Row 1 is header
        foreach ($csvLines as $row) {
            $rowNum++;

            // Skip empty rows
            $allEmpty = true;
            foreach ($row as $val) {
                if (trim((string)$val) !== '') {
                    $allEmpty = false;
                    break;
                }
            }
            if ($allEmpty) continue;

            $empId       = trim((string)($row[$colMap['employee_id']] ?? ''));
            $name        = trim((string)($row[$colMap['name']] ?? ''));
            $email       = trim((string)($row[$colMap['email']] ?? ''));
            $phone       = ($colMap['phone'] !== false) ? trim((string)($row[$colMap['phone']] ?? '')) : '';
            $designation = ($colMap['designation'] !== false) ? trim((string)($row[$colMap['designation']] ?? '')) : '';
            $roleKey     = trim((string)($row[$colMap['role_key']] ?? ''));
            $siteCode    = trim((string)($row[$colMap['site_code']] ?? ''));
            $deptName    = ($colMap['department'] !== false) ? trim((string)($row[$colMap['department']] ?? '')) : '';

            $currentErrors = [];

            // 1. Employee ID
            if ($empId === '') {
                $currentErrors[] = 'Employee ID is required';
            } else {
                $lowerEmp = strtolower($empId);
                if (isset($empSet[$lowerEmp])) {
                    $currentErrors[] = "Employee ID '{$empId}' already exists in database";
                } elseif (isset($batchEmpSet[$lowerEmp])) {
                    $currentErrors[] = "Duplicate Employee ID '{$empId}' within this CSV";
                }
            }

            // 2. Name
            if ($name === '') {
                $currentErrors[] = 'Full name is required';
            }

            // 3. Email
            if ($email === '') {
                $currentErrors[] = 'Email address is required';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $currentErrors[] = "Invalid email format '{$email}'";
            } else {
                $lowerEmail = strtolower($email);
                if (isset($emailSet[$lowerEmail])) {
                    $currentErrors[] = "Email '{$email}' already exists in database";
                } elseif (isset($batchEmailSet[$lowerEmail])) {
                    $currentErrors[] = "Duplicate email '{$email}' within this CSV";
                }
            }

            // 4. Role
            $roleId = null;
            if ($roleKey === '') {
                $currentErrors[] = 'Role key is required';
            } else {
                $lowerRole = strtolower($roleKey);
                if (!isset($roleMap[$lowerRole])) {
                    $currentErrors[] = "Role '{$roleKey}' does not exist";
                } else {
                    $roleId = $roleMap[$lowerRole];
                    // Permission check for org_admin
                    if ($actorRole === 'org_admin' && ($lowerRole === 'super_admin' || $lowerRole === 'super admin')) {
                        $currentErrors[] = 'Organization Admins cannot import Super Admin accounts';
                    }
                }
            }

            // 5. Site
            $siteId = null;
            if ($siteCode === '') {
                $currentErrors[] = 'Site code is required';
            } else {
                $lowerSite = strtolower($siteCode);
                if (!isset($siteMap[$lowerSite])) {
                    $currentErrors[] = "Site '{$siteCode}' does not exist";
                } else {
                    $siteId = $siteMap[$lowerSite];
                }
            }

            // 6. Department (organization-wide)
            $deptId = null;
            if ($deptName !== '') {
                $lowerDept = strtolower($deptName);
                if (isset($deptMap[$lowerDept])) {
                    $deptId = $deptMap[$lowerDept];
                } else {
                    $currentErrors[] = "Department '{$deptName}' does not exist in organization";
                }
            }

            if (!empty($currentErrors)) {
                $rowErrors[] = [
                    'row'         => $rowNum,
                    'employee_id' => $empId,
                    'name'        => $name,
                    'errors'      => $currentErrors,
                    'error'       => implode('; ', $currentErrors)
                ];
            } else {
                $batchEmpSet[strtolower($empId)] = true;
                $batchEmailSet[strtolower($email)] = true;

                $validRows[] = [
                    'org_id'      => $orgId,
                    'site_id'     => $siteId,
                    'dept_id'     => $deptId,
                    'role_id'     => $roleId,
                    'employee_id' => $empId,
                    'name'        => $name,
                    'email'       => $email,
                    'phone'       => $phone,
                    'designation' => $designation,
                ];
            }
        }

        // Import valid rows
        $importedCount = 0;
        if (!empty($validRows)) {
            $stmtInsert = $this->db->prepare("INSERT INTO users 
                (org_id, site_id, dept_id, role_id, employee_id, name, email, password_hash, phone, designation, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");

            foreach ($validRows as $vr) {
                $tempPass = $this->generateTempPassword();
                $hash = password_hash($tempPass, PASSWORD_DEFAULT);

                $stmtInsert->execute([
                    $vr['org_id'],
                    $vr['site_id'],
                    $vr['dept_id'],
                    $vr['role_id'],
                    $vr['employee_id'],
                    $vr['name'],
                    $vr['email'],
                    $hash,
                    $vr['phone'],
                    $vr['designation']
                ]);
                $importedCount++;
            }

            $failedCount = count($rowErrors);
            $this->logAudit('Employees Imported', 'IMPORT-' . date('YmdHis'), "Imported {$importedCount} employees from CSV. ({$failedCount} rows skipped due to errors)");
        }

        return [
            'success'        => true,
            'imported_count' => $importedCount,
            'failed_count'   => count($rowErrors),
            'total_rows'     => $importedCount + count($rowErrors),
            'errors'         => $rowErrors,
            'message'        => "Import completed: {$importedCount} employees imported successfully." . (count($rowErrors) > 0 ? " " . count($rowErrors) . " rows had errors and were skipped." : '')
        ];
    }

    /* =========================================================================
       8. DOWNLOAD CSV TEMPLATE
       ========================================================================= */

    public function downloadTemplate(): array
    {
        if (!headers_sent()) {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="employee_import_template.csv"');
            header('Pragma: no-cache');
            header('Expires: 0');
        }

        $out = fopen('php://output', 'w');
        fputcsv($out, ['employee_id', 'name', 'email', 'phone', 'designation', 'role_key', 'site_code', 'department']);
        fputcsv($out, ['E-2001', 'Rajesh Sharma', 'rajesh.sharma@example.com', '+91 98765 43210', 'Senior Engineer', 'host', 'SITE-PUN', 'Projects']);
        fputcsv($out, ['E-2002', 'Sunil Patil', 'sunil.patil@example.com', '+91 98765 43211', 'Store Officer', 'stores', 'SITE-NSK', 'Stores']);
        fclose($out);
        exit;
    }

    /* =========================================================================
       9. DEPARTMENTS & META HELPERS
       ========================================================================= */

    public function getDepartmentsBySite(array $data = []): array
    {
        $stmt = $this->db->query("SELECT id, dept_name FROM departments WHERE is_active = 1 ORDER BY dept_name ASC");
        return [
            'success' => true,
            'data'    => $stmt->fetchAll(PDO::FETCH_ASSOC)
        ];
    }

    public function getMeta(): array
    {
        $sites = $this->db->query("SELECT id, site_code, site_name FROM sites WHERE is_active = 1 ORDER BY site_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $roles = $this->db->query("SELECT id, role_key, role_name FROM roles ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $depts = $this->db->query("SELECT id, dept_name FROM departments WHERE is_active = 1 ORDER BY dept_name ASC")->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => [
                'sites'       => $sites,
                'roles'       => $roles,
                'departments' => $depts
            ]
        ];
    }

    /* =========================================================================
       INTERNAL HELPERS
       ========================================================================= */

    private function resolveRole(string $input): ?array
    {
        if (is_numeric($input)) {
            $stmt = $this->db->prepare("SELECT id, role_key, role_name FROM roles WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$input]);
        } else {
            $stmt = $this->db->prepare("SELECT id, role_key, role_name FROM roles WHERE LOWER(TRIM(role_key)) = LOWER(TRIM(?)) OR LOWER(TRIM(role_name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmt->execute([$input, $input]);
        }
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function resolveSite(string $input): ?array
    {
        if (is_numeric($input)) {
            $stmt = $this->db->prepare("SELECT id, site_code, site_name FROM sites WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$input]);
        } else {
            $stmt = $this->db->prepare("SELECT id, site_code, site_name FROM sites WHERE LOWER(TRIM(site_code)) = LOWER(TRIM(?)) OR LOWER(TRIM(site_name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmt->execute([$input, $input]);
        }
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function resolveDepartment(string $input): ?array
    {
        if (is_numeric($input)) {
            $stmt = $this->db->prepare("SELECT id, dept_name FROM departments WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$input]);
        } else {
            $stmt = $this->db->prepare("SELECT id, dept_name FROM departments WHERE LOWER(TRIM(dept_name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmt->execute([$input]);
        }
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function generateTempPassword(int $length = 10): string
    {
        $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $randStr = '';
        for ($i = 0; $i < 6; $i++) {
            $randStr .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return 'Pass@' . $randStr . random_int(10, 99);
    }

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
            error_log("UsersApi::logAudit error: " . $e->getMessage());
        }
    }
}

// Router & direct execution
$api = new UsersApi(get_db());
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

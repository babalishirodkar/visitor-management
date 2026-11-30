<?php
/**
 * Role Permissions API Handler
 * Actions: get, save
 */

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class PermissionsApi
{
    private PDO $db;
    private array $currentUser;
    private array $actor;

    public const CORE_MODULES = [
        'dashboard'    => 'Dashboard',
        'gate'         => 'Gate operations',
        'appointments' => 'Appointments',
        'walkin'       => 'Walk-in registration',
        'approvals'    => 'Approvals',
        'outward' => 'Material outward',
        'inward' => 'Material inward',
        'returns'      => 'Returns reconciliation',
        'materiallog'  => 'Material log',
        'passes'       => 'Gate passes & badges',
        'visitlog'     => 'Visit log',
        'vehicles'     => 'Vehicles & parking',
        'visitors'     => 'Visitor master',
        'watchlist'    => 'Watchlist',
    ];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();
        try {
            return match ($action) {
                'get', 'get_permissions'   => $this->getPermissions($data),
                'save', 'save_permissions' => $this->savePermissions($data),
                default                    => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("PermissionsApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /**
     * Get permissions matrix for a selected role
     */
    public function getPermissions(array $data): array
    {
        $roleKey = trim((string)($data['role_key'] ?? ($data['role'] ?? 'super_admin')));
        if ($roleKey === '') {
            $roleKey = 'super_admin';
        }

        $stmtRole = $this->db->prepare("SELECT id, role_key, role_name, description FROM roles WHERE role_key = ? OR id = ? LIMIT 1");
        $stmtRole->execute([$roleKey, is_numeric($roleKey) ? (int)$roleKey : 0]);
        $role = $stmtRole->fetch(PDO::FETCH_ASSOC);

        if (!$role) {
            return ['success' => false, 'message' => 'Role not found'];
        }

        $roleId = (int)$role['id'];
        $roleKey = $role['role_key'];
        $isSuperAdmin = ($roleKey === 'super_admin');

        $stmtPerms = $this->db->prepare("
            SELECT module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export 
            FROM role_permissions 
            WHERE role_id = ?
        ");
        $stmtPerms->execute([$roleId]);
        $rows = $stmtPerms->fetchAll(PDO::FETCH_ASSOC);

        $dbPerms = [];
        foreach ($rows as $r) {
            $dbPerms[$r['module_key']] = [
                'can_view'    => (int)$r['can_view'],
                'can_create'  => (int)$r['can_create'],
                'can_edit'    => (int)$r['can_edit'],
                'can_approve' => (int)$r['can_approve'],
                'can_cancel'  => (int)$r['can_cancel'],
                'can_export'  => (int)$r['can_export'],
            ];
        }

        $list = [];
        foreach (self::CORE_MODULES as $modKey => $modLabel) {
            if ($isSuperAdmin) {
                // Super Admin has all permissions locked to true
                $list[] = [
                    'module_key'  => $modKey,
                    'module_name' => $modLabel,
                    'can_view'    => 1,
                    'can_create'  => 1,
                    'can_edit'    => 1,
                    'can_approve' => 1,
                    'can_cancel'  => 1,
                    'can_export'  => 1,
                    'locked'      => true,
                ];
            } else {
                $p = $dbPerms[$modKey] ?? [
                    'can_view' => 0, 'can_create' => 0, 'can_edit' => 0,
                    'can_approve' => 0, 'can_cancel' => 0, 'can_export' => 0
                ];
                $list[] = [
                    'module_key'  => $modKey,
                    'module_name' => $modLabel,
                    'can_view'    => (int)$p['can_view'],
                    'can_create'  => (int)$p['can_create'],
                    'can_edit'    => (int)$p['can_edit'],
                    'can_approve' => (int)$p['can_approve'],
                    'can_cancel'  => (int)$p['can_cancel'],
                    'can_export'  => (int)$p['can_export'],
                    'locked'      => false,
                ];
            }
        }

        return [
            'success'        => true,
            'role'           => $role,
            'is_super_admin' => $isSuperAdmin,
            'permissions'    => $list,
        ];
    }

    /**
     * Save permissions matrix for a selected role (super_admin only)
     */
    public function savePermissions(array $data): array
    {
        $currentRole = $_SESSION['role'] ?? ($this->actor['role'] ?? '');
        if ($currentRole !== 'super_admin') {
            return [
                'success' => false,
                'message' => 'You do not have permission for this action'
            ];
        }

        $roleKey = trim((string)($data['role_key'] ?? ($data['role'] ?? '')));
        if ($roleKey === '') {
            return ['success' => false, 'message' => 'Role is required'];
        }

        $stmtRole = $this->db->prepare("SELECT id, role_key, role_name FROM roles WHERE role_key = ? OR id = ? LIMIT 1");
        $stmtRole->execute([$roleKey, is_numeric($roleKey) ? (int)$roleKey : 0]);
        $role = $stmtRole->fetch(PDO::FETCH_ASSOC);

        if (!$role) {
            return ['success' => false, 'message' => 'Role not found'];
        }

        if ($role['role_key'] === 'super_admin') {
            return [
                'success' => false,
                'message' => "Super Admin permissions are fixed and cannot be modified."
            ];
        }

        $roleId = (int)$role['id'];
        $submittedPerms = $data['permissions'] ?? [];

        $this->db->beginTransaction();
        try {
            $stmtUpsert = $this->db->prepare("
                INSERT INTO role_permissions 
                (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                can_view = VALUES(can_view),
                can_create = VALUES(can_create),
                can_edit = VALUES(can_edit),
                can_approve = VALUES(can_approve),
                can_cancel = VALUES(can_cancel),
                can_export = VALUES(can_export)
            ");

            foreach ($submittedPerms as $moduleKey => $p) {
                $modKey = trim((string)($p['module_key'] ?? $moduleKey));
                if ($modKey === '') continue;

                $canView    = !empty($p['can_view']) ? 1 : 0;
                $canCreate  = !empty($p['can_create']) ? 1 : 0;
                $canEdit    = !empty($p['can_edit']) ? 1 : 0;
                $canApprove = !empty($p['can_approve']) ? 1 : 0;
                $canCancel  = !empty($p['can_cancel']) ? 1 : 0;
                $canExport  = !empty($p['can_export']) ? 1 : 0;

                $stmtUpsert->execute([
                    $roleId,
                    $modKey,
                    $canView,
                    $canCreate,
                    $canEdit,
                    $canApprove,
                    $canCancel,
                    $canExport
                ]);
            }

            // Write to audit_logs
            $recordRef = 'ROLE-' . $role['role_key'];
            $this->logAudit(
                'Permissions Updated',
                $recordRef,
                "Updated role permissions matrix for role {$role['role_name']} ({$role['role_key']})"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Permissions for {$role['role_name']} saved successfully"
            ];
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("PermissionsApi::savePermissions error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save role permissions. Please try again.'];
        }
    }

    /**
     * Record immutable action into audit_logs
     */
    private function logAudit(string $action, string $recordRef, ?string $reason = null): void
    {
        try {
            $stmt = $this->db->prepare("INSERT INTO audit_logs 
                (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, user_agent, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $this->actor['id'] ?? null,
                $this->actor['name'] ?? 'System',
                $this->actor['role'] ?? 'super_admin',
                $action,
                $recordRef,
                $reason,
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Internal API'
            ]);
        } catch (Exception $e) {
            error_log("PermissionsApi::logAudit error: " . $e->getMessage());
        }
    }
}

// Support direct execution or router
$api = new PermissionsApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = array_merge($_GET, $json, $_POST);
    $action = $data['action'] ?? 'get';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

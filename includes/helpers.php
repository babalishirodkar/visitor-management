<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/data.php';

/* ---- Static credentials ---- */
define('STATIC_USER_EMAIL', 'vedkarmalkar@gmail.com');
define('STATIC_USER_PASS', 'Admin@123');
define('STATIC_USER_NAME', 'Ved Karmalkar');

/* ---- Auth helpers ---- */
function is_authenticated(): bool {
    return !empty($_SESSION['auth_user']);
}

function is_api_request(): bool {
    if (defined('API_REQUEST') && API_REQUEST) {
        return true;
    }
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    return (strpos($uri, '/api/') !== false);
}

function get_current_user_info(): ?array {
    if (is_authenticated()) {
        $user = $_SESSION['auth_user'];
        if (isset($_SESSION['role'])) {
            $user['role'] = $_SESSION['role'];
            $actor = get_current_actor();
            if ($actor && !empty($actor['name'])) {
                $user['id'] = $actor['id'];
                $user['name'] = $actor['name'];
                $user['email'] = $actor['email'];
            }
        }
        return $user;
    }
    // Must NOT fall back to super_admin for API calls
    if (is_api_request()) {
        return null;
    }
    $actor = get_current_actor();
    return [
        'id'    => $actor['id'] ?? 1,
        'name'  => $actor['name'] ?? STATIC_USER_NAME,
        'email' => $actor['email'] ?? STATIC_USER_EMAIL,
        'role'  => $_SESSION['role'] ?? 'super_admin',
    ];
}

function require_api_auth(): void {
    if (!is_authenticated()) {
        http_response_code(401);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'message' => 'Unauthorized. Please sign in to continue.'
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function get_current_actor(?PDO $db = null): array {
    $activeRole = $_SESSION['role'] ?? ($_SESSION['auth_user']['role'] ?? 'super_admin');
    if ($db === null) {
        $db = get_db();
    }

    // When role switcher is used, match the users row whose role matches the selected role
    try {
        $stmt = $db->prepare("SELECT u.id, u.name, u.email, r.role_key 
                              FROM users u 
                              JOIN roles r ON u.role_id = r.id 
                              WHERE r.role_key = ? AND u.is_active = 1 
                              ORDER BY u.id ASC LIMIT 1");
        $stmt->execute([$activeRole]);
        $matched = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($matched) {
            return [
                'id'    => (int)$matched['id'],
                'name'  => $matched['name'],
                'email' => $matched['email'],
                'role'  => $matched['role_key'],
            ];
        }
    } catch (Exception $e) {
        error_log("Error resolving actor in get_current_actor: " . $e->getMessage());
    }

    // Fall back to active super_admin (only active super_admin accounts)
    if ($activeRole === 'super_admin') {
        try {
            $stmt1 = $db->query("SELECT u.id, u.name, u.email FROM users u JOIN roles r ON u.role_id = r.id WHERE r.role_key = 'super_admin' AND u.is_active = 1 ORDER BY u.id ASC LIMIT 1");
            $u1 = $stmt1 ? $stmt1->fetch(PDO::FETCH_ASSOC) : null;
            if ($u1) {
                return [
                    'id'    => (int)$u1['id'],
                    'name'  => $u1['name'],
                    'email' => $u1['email'],
                    'role'  => 'super_admin',
                ];
            }
        } catch (Exception $e) {
            error_log("Error fetching super_admin user: " . $e->getMessage());
        }
        return [
            'id'    => 1,
            'name'  => STATIC_USER_NAME,
            'email' => STATIC_USER_EMAIL,
            'role'  => 'super_admin',
        ];
    }

    // If active user for the selected role does not exist, fall back to any active user or default
    try {
        $stmtAny = $db->query("SELECT u.id, u.name, u.email FROM users u WHERE u.is_active = 1 ORDER BY u.id ASC LIMIT 1");
        $uAny = $stmtAny ? $stmtAny->fetch(PDO::FETCH_ASSOC) : null;
        if ($uAny) {
            return [
                'id'    => (int)$uAny['id'],
                'name'  => $uAny['name'],
                'email' => $uAny['email'],
                'role'  => $activeRole,
            ];
        }
    } catch (Exception $e) {
        error_log("Error fetching active user fallback: " . $e->getMessage());
    }

    return [
        'id'    => 1,
        'name'  => STATIC_USER_NAME,
        'email' => STATIC_USER_EMAIL,
        'role'  => $activeRole,
    ];
}

function validate_status_transition(string $currentStatus, string $newStatus, string $callerApi): array {
    $current = trim($currentStatus);
    $target  = trim($newStatus);

    $visitCronMoves = [
        'No-show' => ['Approved'],
        'Expired' => ['Pending approval', 'Info requested'],
        'Completed' => ['Checked out'],
    ];
    if ($target === 'Approved' && $callerApi === 'passes-reissue') {
        return $current === 'Checked out'
            ? ['valid' => true]
            : ['valid' => false, 'message' => "Invalid pass reissue transition from '{$current}' to 'Approved'."];
    }
    if (isset($visitCronMoves[$target])) {
        if ($callerApi !== 'visit-cron') {
            return ['valid' => false, 'message' => "Permission denied: Status '{$target}' can only be set by the visit cron."];
        }
        if (!in_array($current, $visitCronMoves[$target], true)) {
            return ['valid' => false, 'message' => "Invalid visit cron transition from '{$current}' to '{$target}'."];
        }
        return ['valid' => true];
    }

    // 1. Approvals API constraints:
    // Only the approvals API may set Approved, Rejected or Info requested, and only from Pending approval or Info requested.
    if (in_array($target, ['Approved', 'Rejected', 'Info requested'], true)) {
        if ($callerApi !== 'approvals') {
            return [
                'valid'   => false,
                'message' => "Permission denied: Status '{$target}' can only be set via the Approvals workflow."
            ];
        }
        if (!in_array($current, ['Pending approval', 'Info requested'], true)) {
            return [
                'valid'   => false,
                'message' => "Invalid status transition: Cannot change status to '{$target}' from '{$current}'. Must be Pending approval or Info requested."
            ];
        }
        return ['valid' => true];
    }

    // 2. Gate API constraints:
    // Checked in / Checked out are set only by gate.php.
    if (in_array($target, ['Checked in', 'Checked out'], true)) {
        if ($callerApi !== 'gate') {
            return [
                'valid'   => false,
                'message' => "Permission denied: Status '{$target}' can only be set by Gate operations."
            ];
        }
        if ($target === 'Checked in') {
            if ($current !== 'Approved') {
                return [
                    'valid'   => false,
                    'message' => "Invalid gate check-in: Visit status must be 'Approved' to check in (current status: '{$current}')."
                ];
            }
        } elseif ($target === 'Checked out') {
            if ($current !== 'Checked in') {
                return [
                    'valid'   => false,
                    'message' => "Invalid gate check-out: Visit status must be 'Checked in' to check out (current status: '{$current}')."
                ];
            }
        }
        return ['valid' => true];
    }

    // 3. Reschedule transition (appointments API):
    // When an Approved visit is rescheduled, status transitions to Pending approval.
    if ($target === 'Pending approval') {
        if ($callerApi === 'appointments') {
            if ($current === 'Approved' || $current === 'Pending approval' || $current === 'Info requested') {
                return ['valid' => true];
            }
            return [
                'valid'   => false,
                'message' => "Cannot reset status to 'Pending approval' from '{$current}'."
            ];
        }
    }

    // 4. Cancellation (appointments API):
    if ($target === 'Cancelled') {
        if (in_array($current, ['Checked in', 'Checked out', 'Cancelled', 'No-show', 'Expired'], true)) {
            return [
                'valid'   => false,
                'message' => "Cannot cancel a visit that is currently {$current}."
            ];
        }
        return ['valid' => true];
    }

    // 5. Reject any other transition
    return [
        'valid'   => false,
        'message' => "Invalid status transition from '{$current}' to '{$target}'."
    ];
}

function require_auth(): void {
    if (!is_authenticated()) {
        $loginUrl = url('login.php');
        header("Location: {$loginUrl}");
        exit;
    }
}

function login_user(string $email, string $password): bool {
    if (trim($email) === STATIC_USER_EMAIL && $password === STATIC_USER_PASS) {
        $_SESSION['auth_user'] = [
            'id'    => 1,
            'name'  => STATIC_USER_NAME,
            'email' => STATIC_USER_EMAIL,
            'role'  => 'super_admin',
        ];
        $_SESSION['role'] = 'super_admin';
        return true;
    }
    try {
        $db = get_db();
        $stmt = $db->prepare("SELECT u.id, u.name, u.email, u.password_hash, r.role_key 
                              FROM users u 
                              JOIN roles r ON u.role_id = r.id 
                              WHERE u.email = ? AND u.is_active = 1 LIMIT 1");
        $stmt->execute([trim($email)]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user && ($password === STATIC_USER_PASS || password_verify($password, $user['password_hash']))) {
            $_SESSION['auth_user'] = [
                'id'    => (int)$user['id'],
                'name'  => $user['name'],
                'email' => $user['email'],
                'role'  => $user['role_key'],
            ];
            $_SESSION['role'] = $user['role_key'];
            return true;
        }
    } catch (Exception $e) {
        error_log("Login error: " . $e->getMessage());
    }
    return false;
}

function logout_user(): void {
    $_SESSION['auth_user'] = null;
    unset($_SESSION['auth_user']);
    session_destroy();
}

/* ---- Path & URL helpers using SITE_URL from config.php ---- */
function url(string $path = ''): string {
    $path = ltrim($path, '/');
    return SITE_URL . $path;
}

function asset_url(string $path): string {
    $path = ltrim($path, '/');
    return SITE_URL . $path;
}

function versioned_asset(string $path): string {
    $path = ltrim($path, '/');
    $file = BASE_PATH . '/' . $path;
    $modified = filemtime($file);
    // Apache's assets/.htaccess declares the encoding and original MIME type.
    // Other servers and stale/missing compressed artifacts use the source file.
    $apache = stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'Apache') !== false;
    $acceptsGzip = false;
    foreach (explode(',', $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '') as $encoding) {
        $parts = explode(';', strtolower(trim($encoding)), 2);
        if ($parts[0] === 'gzip' && (!isset($parts[1]) || !preg_match('/q\s*=\s*0(?:\.0*)?\s*$/', $parts[1]))) {
            $acceptsGzip = true;
        }
    }
    if ($apache && $acceptsGzip && is_file($file . '.gz') && filemtime($file . '.gz') >= $modified) {
        $path .= '.gz';
    }
    return asset_url($path) . '?v=' . $modified;
}

function page_url(string $module, string $action = 'list', array $params = []): string {
    if (str_contains($module, '.php')) {
        $clean = ltrim(str_replace(['../', 'pages/'], '', $module), '/');
        $target = "pages/{$clean}";
    } else {
        $target = "pages/{$module}/{$module}-{$action}.php";
    }
    $targetUrl = SITE_URL . ltrim($target, '/');
    if (!empty($params)) {
        $targetUrl .= '?' . http_build_query($params);
    }
    return $targetUrl;
}

require_once __DIR__ . '/db.php';

function notify(int $userId, string $title, string $message, ?string $link = null, string $channel = 'in-app'): bool {
    if ($userId <= 0 || trim($title) === '' || trim($message) === '') return false;
    try {
        $db = get_db();
        $stmt = $db->prepare('INSERT INTO notifications (user_id, title, message, channel, link_url, is_read, sent_at) VALUES (?, ?, ?, ?, ?, 0, NOW())');
        $stmt->execute([$userId, trim($title), trim($message), $channel, $link]);
        return true;
    } catch (Throwable $e) {
        error_log('Notification insert failed: ' . $e->getMessage());
        return false;
    }
}

function next_counter(PDO $db, string $name): int {
    if (!$db->inTransaction()) {
        throw new LogicException('Counter values must be allocated inside a transaction.');
    }
    $stmt = $db->prepare('INSERT INTO counters (name, value) VALUES (?, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1)');
    $stmt->execute([$name]);
    return (int)$db->query('SELECT LAST_INSERT_ID()')->fetchColumn();
}

// Dynamically load active sites from database
try {
    $db_init = get_db();
    $activeSitesList = $db_init->query("SELECT site_name FROM sites WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($activeSitesList)) {
        $SITES = $activeSitesList;
    }
} catch (Exception $e) {
    // fallback to static $SITES from data.php
}

/* ---- Role switcher (demo support) ---- */
if (!defined('API_ROUTER') && !is_api_request()) {
    if (isset($_GET['role']) && isset($ROLES[$_GET['role']])) { 
        $_SESSION['role'] = $_GET['role']; 
    }
    if (isset($_GET['site']) && in_array($_GET['site'], $SITES, true)) { 
        $_SESSION['site'] = $_GET['site']; 
    }
}
$currentRole = $_SESSION['role'] ?? 'super_admin';
if (!isset($_SESSION['site']) || !in_array($_SESSION['site'], $SITES, true)) {
    $_SESSION['site'] = $SITES[0] ?? 'Pune Plant';
}
$currentSite = $_SESSION['site'];

/* ---- Navigation: key => [label, target_page, icon, group] ---- */
$NAV = [
    'dashboard'     => ['Dashboard', 'pages/dashboard/dashboard-list.php', 'grid-1x2', 'Overview'],
    'gate'          => ['Gate operations', 'pages/gate/gate-list.php', 'shield-check', 'Gate & visitors'],
    'visitlog'      => ['Visit log', 'pages/visitlog/visitlog-list.php', 'clock-history', 'Gate & visitors'],
    'appointments'  => ['Appointments', 'pages/appointments/appointments-list.php', 'calendar2-check', 'Gate & visitors'],
    'walkin'        => ['Walk-in registration', 'pages/walkin/walkin-list.php', 'person-plus', 'Gate & visitors'],
    'approvals'     => ['Approvals', 'pages/approvals/approvals-list.php', 'check2-circle', 'Gate & visitors'],
    'passes'        => ['Gate passes & badges', 'pages/passes/passes-list.php', 'qr-code-scan', 'Gate & visitors'],
    'visitors'      => ['Visitor master', 'pages/visitors/visitors-list.php', 'people', 'Gate & visitors'],
    'watchlist'     => ['Watchlist', 'pages/watchlist/watchlist-list.php', 'shield-exclamation', 'Gate & visitors'],
    'inward'        => ['Material inward', 'pages/material-inward/material-inward-list.php', 'box-arrow-in-down', 'Materials'],
    'outward'       => ['Material outward', 'pages/material-outward/material-outward-list.php', 'box-arrow-up', 'Materials'],
    'returns'       => ['Returnable items', 'pages/returns/returns-list.php', 'arrow-return-left', 'Materials'],
    'materiallog'   => ['Material log', 'pages/materiallog/materiallog-list.php', 'journal-arrow-up', 'Materials'],
    'contractors'   => ['Contractors', 'pages/contractors/contractors-list.php', 'cone-striped', 'Workforce & safety'],
    'safety'        => ['Safety & restricted', 'pages/safety/safety-list.php', 'shield-lock', 'Workforce & safety'],
    'vehicles'      => ['Vehicles & parking', 'pages/vehicles/vehicles-list.php', 'truck', 'Workforce & safety'],
    'reports'       => ['Reports', 'pages/reports/reports-list.php', 'bar-chart-line', 'Insights'],
    'notifications' => ['Notifications', 'pages/notifications/notifications-list.php', 'bell', 'Insights'],
    'audit'         => ['Audit log', 'pages/audit/audit-list.php', 'journal-text', 'Insights'],
    'organization'  => ['Organization & sites', 'pages/organization/organization-list.php', 'buildings', 'Administration'],
    'users'         => ['Users & permissions', 'pages/users/users-list.php', 'person-gear', 'Administration'],
];

function nav_url(string $target): string {
    return url($target);
}

/**
 * Check if active role has permission for action in module.
 * Reads permissions once per request. super_admin always returns true.
 * Actions: view, create, edit, approve, cancel, export.
 */
function can(string $module, string $action): bool {
    global $currentRole;
    $role = $_SESSION['role'] ?? ($currentRole ?? 'super_admin');

    if ($role === 'super_admin') {
        return true;
    }

    static $cache = [];
    if (!isset($cache[$role])) {
        $cache[$role] = [];
        try {
            $db = get_db();
            $stmt = $db->prepare("
                SELECT rp.module_key, rp.can_view, rp.can_create, rp.can_edit, rp.can_approve, rp.can_cancel, rp.can_export
                FROM role_permissions rp
                JOIN roles r ON rp.role_id = r.id
                WHERE r.role_key = ?
            ");
            $stmt->execute([$role]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $cache[$role][$row['module_key']] = [
                    'view'    => (bool)$row['can_view'],
                    'create'  => (bool)$row['can_create'],
                    'edit'    => (bool)$row['can_edit'],
                    'approve' => (bool)$row['can_approve'],
                    'cancel'  => (bool)$row['can_cancel'],
                    'export'  => (bool)$row['can_export'],
                ];
            }
        } catch (Exception $e) {
            error_log("can() helper error: " . $e->getMessage());
        }
    }

    $mod = trim(strtolower($module));
    $act = trim(strtolower($action));

    // Aliases
    if ($act === 'delete' || $act === 'revoke') {
        $act = 'cancel';
    }

    if (!isset($cache[$role][$mod])) {
        return false;
    }

    return !empty($cache[$role][$mod][$act]);
}

function can_see(string $key): bool {
    return can($key, 'view');
}

function is_readonly(string $module = ''): bool { 
    global $activeNav;
    $mod = $module ?: ($activeNav ?? '');
    if (!$mod) return false;
    return !can($mod, 'create') && !can($mod, 'edit') && !can($mod, 'approve') && !can($mod, 'cancel');
}

/* ---- Database Appointments Functions ---- */
function get_all_appointments(array $filters = []): array {
    try {
        $db = get_db();
        // Appointments list shows only rows with is_walkin = 0 by default
        $isWalkin = isset($filters['is_walkin']) ? (int)$filters['is_walkin'] : 0;
        $where = ["a.is_walkin = {$isWalkin}"];
        $params = [];

        if (!empty($filters['date'])) {
            $where[] = "a.scheduled_date = ?";
            $params[] = $filters['date'];
        }
        if (!empty($filters['site'])) {
            $where[] = "s.site_name = ?";
            $params[] = $filters['site'];
        }
        if (!empty($filters['host'])) {
            $where[] = "u.name LIKE ?";
            $params[] = "%" . $filters['host'] . "%";
        }
        if (!empty($filters['status'])) {
            $where[] = "a.status = ?";
            $params[] = $filters['status'];
        }

        $whereSql = implode(" AND ", $where);
        $sql = "SELECT 
                    a.id,
                    a.appointment_ref AS ref,
                    a.is_walkin,
                    v.name AS visitor,
                    v.company,
                    v.phone,
                    v.email,
                    u.name AS host,
                    COALESCE(d.dept_name, 'General') AS dept,
                    s.site_name AS site,
                    a.scheduled_date,
                    a.start_time,
                    a.duration,
                    a.purpose,
                    a.destination,
                    a.status,
                    a.accompanying_count AS `group`,
                    a.vehicle_number AS vehicle
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                JOIN users u ON a.host_user_id = u.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                WHERE {$whereSql}
                ORDER BY a.scheduled_date DESC, a.start_time DESC";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $r) {
            $groupCount = (int)($r['group'] ?? 0);
            $visitorLabel = $r['visitor'];
            if ($groupCount > 1) {
                $visitorLabel .= " (+" . ($groupCount - 1) . ")";
            }
$whenDisplay = format_datetime($r['scheduled_date'] . ' ' . $r['start_time']);

            $r['raw_visitor'] = $r['visitor'];
            $r['visitor'] = $visitorLabel;
            $r['when'] = $whenDisplay;
            $r['group'] = max(1, $groupCount);
            $result[] = $r;
        }
        return $result;
    } catch (Exception $e) {
        return [];
    }
}

function get_appointment_by_ref(string $ref): ?array {
    try {
        $db = get_db();
        $sql = "SELECT 
                    a.*,
                    a.appointment_ref AS ref,
                    v.name AS visitor,
                    v.company,
                    v.phone,
                    v.email,
                    vc.category_name AS category,
                    u.name AS host,
                    COALESCE(d.dept_name, 'General') AS dept,
                    s.site_name AS site,
                    a.accompanying_count AS `group`,
                    a.vehicle_number AS vehicle
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                JOIN users u ON a.host_user_id = u.id
                JOIN sites s ON a.site_id = s.id
                LEFT JOIN departments d ON a.dept_id = d.id
                WHERE a.appointment_ref = ? OR a.id = ?
                LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([$ref, is_numeric($ref) ? (int)$ref : 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $row['date'] = $row['scheduled_date'];
        $row['time'] = substr($row['start_time'], 0, 5);
$row['when'] = format_datetime($row['scheduled_date'] . ' ' . $row['start_time']);
        return $row;
    } catch (Exception $e) {
        return null;
    }
}

function save_new_appointment(array $data): string {
    require_once __DIR__ . '/../api/appointments.php';
    $api = new AppointmentsApi(get_db());
    $res = $api->handle('create', $data);
    return $res['data']['ref'] ?? '';
}

function update_appointment_record(string $ref, array $data): bool {
    require_once __DIR__ . '/../api/appointments.php';
    $api = new AppointmentsApi(get_db());
    $data['ref'] = $ref;
    $res = $api->handle('update', $data);
    return !empty($res['success']);
}

function get_all_hosts($site = null): array {
    try {
        $db = get_db();
        $sql = "SELECT u.id, u.name, u.email, u.designation, u.site_id, u.dept_id,
                       COALESCE(d.dept_name, '') AS dept_name,
                       s.site_name, s.site_code, r.role_key, r.role_name 
                FROM users u 
                JOIN roles r ON u.role_id = r.id 
                JOIN sites s ON u.site_id = s.id 
                LEFT JOIN departments d ON u.dept_id = d.id 
                WHERE u.is_active = 1 
                  AND s.is_active = 1 
                  AND r.role_key IN ('host', 'approver')";
        $params = [];
        if (!empty($site)) {
            if (is_numeric($site)) {
                $sql .= " AND u.site_id = ?";
                $params[] = (int)$site;
            } else {
                $sql .= " AND (s.site_name = ? OR s.site_code = ?)";
                $params[] = $site;
                $params[] = $site;
            }
        }
        $sql .= " ORDER BY u.name ASC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        error_log("Error in get_all_hosts: " . $e->getMessage());
        return [];
    }
}

function get_today_walkins(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/walkin.php';
        $api = new WalkinApi($db);
        $res = $api->handle('today', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_all_visitors_for_search(): array {
    try {
        $db = get_db();
        $stmt = $db->query("SELECT v.id, v.visitor_code, v.name, v.company, v.phone, v.email, v.id_proof_type, v.id_proof_number, COALESCE(vc.category_name, 'Visitor') AS category
                            FROM visitors v
                            LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                            ORDER BY v.name ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        return [];
    }
}

function get_pending_approvals_count(): int {
    try {
        $db = get_db();
        $count = (int)$db->query("SELECT COUNT(*) FROM appointments WHERE status IN ('Pending approval', 'Info requested')")->fetchColumn();
        $count += (int)$db->query("SELECT COUNT(*) FROM approvals WHERE entity_type != 'appointments' AND status IN ('Pending approval', 'Info requested')")->fetchColumn();
        return $count;
    } catch (Exception $e) {
        return 0;
    }
}

function get_all_pending_approvals(array $filters = []): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/approvals.php';
        $api = new ApprovalsApi($db);
        $res = $api->handle('list', $filters);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_approval_decision_history(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/approvals.php';
        $api = new ApprovalsApi($db);
        $res = $api->handle('history', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_all_passes(array $filters = []): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/passes.php';
        $api = new PassesApi($db);
        $res = $api->handle('list', $filters);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_pass_details(string $ref): ?array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/passes.php';
        $api = new PassesApi($db);
        $res = $api->handle('get', ['ref' => $ref]);
        return $res['data'] ?? null;
    } catch (Exception $e) {
        return null;
    }
}

function get_all_visitors(array $filters = []): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/visitors.php';
        $api = new VisitorsApi($db);
        $res = $api->handle('list', $filters);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_visitor_by_id(string $id): ?array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/visitors.php';
        $api = new VisitorsApi($db);
        $res = $api->handle('get', ['id' => $id]);
        return $res['data'] ?? null;
    } catch (Exception $e) {
        return null;
    }
}

function get_all_watchlist(array $filters = []): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/watchlist.php';
        $api = new WatchlistApi($db);
        $res = $api->handle('list', $filters);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_watchlist_record(int $id): ?array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/watchlist.php';
        $api = new WatchlistApi($db);
        $res = $api->handle('get', ['id' => $id]);
        return $res['data'] ?? null;
    } catch (Exception $e) {
        return null;
    }
}

function get_visitor_categories(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/visitors.php';
        $api = new VisitorsApi($db);
        $res = $api->handle('categories', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_gate_stats(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/gate.php';
        $api = new GateApi($db);
        $res = $api->handle('stats', []);
        return $res['data'] ?? ['inside' => 0, 'people_inside' => 0, 'entered' => 0, 'exited' => 0, 'expected' => 0, 'overdue' => 0];
    } catch (Exception $e) {
        return ['inside' => 0, 'people_inside' => 0, 'entered' => 0, 'exited' => 0, 'expected' => 0, 'overdue' => 0];
    }
}

function get_onsite_visitors(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/gate.php';
        $api = new GateApi($db);
        $res = $api->handle('onsite', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_arriving_next(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/gate.php';
        $api = new GateApi($db);
        $res = $api->handle('arriving', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_today_exceptions(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/gate.php';
        $api = new GateApi($db);
        $res = $api->handle('exceptions', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_site_visitor_gates(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/gate.php';
        $api = new GateApi($db);
        $res = $api->handle('gates', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_site_material_gates(): array {
    try {
        $db = get_db();
        $siteId = (int)($_SESSION['site_id'] ?? 1);
        $stmt = $db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND status = 'active' AND gate_type IN ('material', 'mixed') ORDER BY gate_name ASC");
        $stmt->execute([$siteId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        return [];
    }
}

/* ---- UI helpers ---- */
function e($s) { 
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); 
}

function badge(string $status): string {
    $map = [
        'approved'           => ['cls' => 'status-ok',     'icon' => 'check-circle-fill'],
        'released'           => ['cls' => 'status-ok',     'icon' => 'check-circle-fill'],
        'received'           => ['cls' => 'status-ok',     'icon' => 'check-circle-fill'],
        'valid'              => ['cls' => 'status-ok',     'icon' => 'shield-check'],
        'complete'           => ['cls' => 'status-ok',     'icon' => 'check-circle-fill'],
        'closed'             => ['cls' => 'status-ok',     'icon' => 'check2'],
        'inside'             => ['cls' => 'status-ok',     'icon' => 'door-open-fill'],
        'checked in'         => ['cls' => 'status-ok',     'icon' => 'check2'],
        'completed'          => ['cls' => 'status-ok',     'icon' => 'check-circle-fill'],
        'active'             => ['cls' => 'status-ok',     'icon' => 'record-fill'],
        'on time'            => ['cls' => 'status-neutral','icon' => 'clock'],
        'allowed'            => ['cls' => 'status-ok',     'icon' => 'check-circle'],
        
        'pending approval'   => ['cls' => 'status-warn',   'icon' => 'hourglass-split'],
        'partially received' => ['cls' => 'status-warn',   'icon' => 'hourglass-split'],
        'pending'            => ['cls' => 'status-warn',   'icon' => 'hourglass-split'],
        'open'               => ['cls' => 'status-warn',   'icon' => 'circle'],
        'partial'            => ['cls' => 'status-warn',   'icon' => 'pie-chart-fill'],
        'rescheduled'        => ['cls' => 'status-info',   'icon' => 'calendar-range'],
        'reminder sent'      => ['cls' => 'status-warn',   'icon' => 'bell-fill'],
        'info requested'     => ['cls' => 'status-info',   'icon' => 'info-circle-fill'],
        'warn only'          => ['cls' => 'status-warn',   'icon' => 'exclamation-circle-fill'],
        'outside'            => ['cls' => 'status-neutral','icon' => 'geo-alt'],
        
        'overdue'            => ['cls' => 'status-bad',    'icon' => 'exclamation-octagon-fill'],
        'expired'            => ['cls' => 'status-bad',    'icon' => 'x-circle-fill'],
        'blocked'            => ['cls' => 'status-bad',    'icon' => 'slash-circle-fill'],
        'no-show'            => ['cls' => 'status-bad',    'icon' => 'person-x-fill'],
        'escalated'          => ['cls' => 'status-bad',    'icon' => 'arrow-up-right-circle-fill'],
        'deny entry'         => ['cls' => 'status-bad',    'icon' => 'dash-circle-fill'],
        'received – shortage'=> ['cls' => 'status-bad',    'icon' => 'dash-square-fill'],
        'received – damage'  => ['cls' => 'status-bad',    'icon' => 'exclamation-triangle-fill'],
        'received – rejected'=> ['cls' => 'status-bad',    'icon' => 'x-circle-fill'],
        'received – excess'  => ['cls' => 'status-bad',    'icon' => 'exclamation-triangle-fill'],
        'revoked'            => ['cls' => 'status-bad',    'icon' => 'shield-x'],
        
        'expiring in 20 days'=> ['cls' => 'status-warn',   'icon' => 'clock-history'],
        'used'               => ['cls' => 'status-neutral','icon' => 'check2-all'],
        'cancelled'          => ['cls' => 'status-neutral','icon' => 'x-circle'],
    ];
    $k = strtolower($status);
    $item = $map[$k] ?? ['cls' => (str_starts_with($k, 'pending') ? 'status-warn' : 'status-neutral'), 'icon' => 'record-fill'];
    return '<span class="status-badge ' . $item['cls'] . '"><i class="bi bi-' . $item['icon'] . '"></i>' . e($status) . '</span>';
}

function visit_type_badge(string $type = '', bool $isWalkin = false): string {
    if ($isWalkin || strtolower(trim($type)) === 'walk-in') {
        return '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>';
    }
    return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>';
}

function get_dashboard_metrics(): array {
    try {
        $db = get_db();
        
        // 1. Appointments (is_walkin = 0)
        $stmtApt = $db->query("SELECT 
            COUNT(*) AS total_today,
            SUM(CASE WHEN status = 'Checked in' THEN 1 ELSE 0 END) AS checked_in,
            SUM(CASE WHEN status IN ('Pending approval', 'Info requested') THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END) AS approved
            FROM appointments 
            WHERE scheduled_date = CURDATE() 
              AND (is_walkin = 0 OR is_walkin IS NULL)");
        $aptRow = $stmtApt ? $stmtApt->fetch(PDO::FETCH_ASSOC) : [];

        // 2. Walk-ins (is_walkin = 1)
        $stmtWalkin = $db->query("SELECT 
            COUNT(*) AS total_today,
            SUM(CASE WHEN status = 'Checked in' THEN 1 ELSE 0 END) AS checked_in,
            SUM(CASE WHEN status IN ('Pending approval', 'Info requested') THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'Approved' THEN 1 ELSE 0 END) AS approved
            FROM appointments 
            WHERE (scheduled_date = CURDATE() OR DATE(created_at) = CURDATE()) 
              AND is_walkin = 1");
        $walkinRow = $stmtWalkin ? $stmtWalkin->fetch(PDO::FETCH_ASSOC) : [];

        // 3. Inside right now from gate_logs
        $stmtInside = $db->query("SELECT 
            COUNT(*) AS total_inside,
            COALESCE(SUM(l.entered_count - l.exited_count), 0) AS total_people_inside,
            SUM(CASE WHEN a.is_walkin = 1 THEN 1 ELSE 0 END) AS walkin_inside,
            SUM(CASE WHEN a.is_walkin = 0 OR a.is_walkin IS NULL THEN 1 ELSE 0 END) AS apt_inside,
            SUM(CASE WHEN a.is_walkin = 1 THEN l.entered_count - l.exited_count ELSE 0 END) AS walkin_people_inside,
            SUM(CASE WHEN a.is_walkin = 0 OR a.is_walkin IS NULL THEN l.entered_count - l.exited_count ELSE 0 END) AS apt_people_inside
            FROM gate_logs l
            JOIN gate_passes p ON l.pass_id = p.id
            LEFT JOIN appointments a ON p.appointment_id = a.id
            WHERE l.occupancy_status = 'Inside'");
        $insideRow = $stmtInside ? $stmtInside->fetch(PDO::FETCH_ASSOC) : [];

        // 4. All pending approvals broken down by appointment vs walk-in
        $stmtAppr = $db->query("SELECT 
            COUNT(*) AS total_pending,
            SUM(CASE WHEN is_walkin = 1 THEN 1 ELSE 0 END) AS walkin_pending,
            SUM(CASE WHEN is_walkin = 0 OR is_walkin IS NULL THEN 1 ELSE 0 END) AS apt_pending
            FROM appointments 
            WHERE status IN ('Pending approval', 'Info requested')");
        $apprRow = $stmtAppr ? $stmtAppr->fetch(PDO::FETCH_ASSOC) : [];

        // 5. Overdue passes
        $stmtOverdue = $db->query("SELECT COUNT(*) 
            FROM gate_logs l 
            JOIN gate_passes p ON l.pass_id = p.id 
            WHERE l.occupancy_status = 'Inside' AND p.valid_until < NOW()");
        $overdueCount = $stmtOverdue ? (int)$stmtOverdue->fetchColumn() : 0;

        return [
            'apt_today'       => (int)($aptRow['total_today'] ?? 0),
            'apt_inside'      => (int)($insideRow['apt_inside'] ?? 0),
            'apt_pending'     => (int)($apprRow['apt_pending'] ?? 0),
            'apt_approved'    => (int)($aptRow['approved'] ?? 0),

            'walkin_today'    => (int)($walkinRow['total_today'] ?? 0),
            'walkin_inside'   => (int)($insideRow['walkin_inside'] ?? 0),
            'walkin_pending'  => (int)($apprRow['walkin_pending'] ?? 0),
            'walkin_approved' => (int)($walkinRow['approved'] ?? 0),

            'total_inside'    => (int)($insideRow['total_inside'] ?? 0),
            'total_people_inside' => (int)($insideRow['total_people_inside'] ?? 0),
            'apt_people_inside' => (int)($insideRow['apt_people_inside'] ?? 0),
            'walkin_people_inside' => (int)($insideRow['walkin_people_inside'] ?? 0),
            'total_pending'   => (int)($apprRow['total_pending'] ?? 0),
            'overdue_count'   => $overdueCount,
        ];
    } catch (Exception $e) {
        return [
            'apt_today' => 0, 'apt_inside' => 0, 'apt_pending' => 0, 'apt_approved' => 0,
            'walkin_today' => 0, 'walkin_inside' => 0, 'walkin_pending' => 0, 'walkin_approved' => 0,
            'total_inside' => 0, 'total_people_inside' => 0, 'apt_people_inside' => 0, 'walkin_people_inside' => 0, 'total_pending' => 0, 'overdue_count' => 0,
        ];
    }
}

function page_header(string $title, string $subtitle = '', string $actions = '', array $breadcrumbs = []): void {
    global $NAV, $activeNav;
    $module = $NAV[$activeNav ?? 'dashboard'] ?? null;
    echo '<div class="page-head-container">';
    echo '<div class="page-eyebrow"><span class="page-module-icon" aria-hidden="true"><i class="bi bi-' . e($module[2] ?? 'grid') . '"></i></span>' . e($module[3] ?? 'Workspace') . '<span class="eyebrow-divider"></span>GateDesk workspace</div>';
    if (!empty($breadcrumbs)) {
        echo '<nav aria-label="breadcrumb"><ol class="breadcrumb mb-2">';
        foreach ($breadcrumbs as $crumb) {
            if (!empty($crumb['url'])) {
                echo '<li class="breadcrumb-item"><a href="' . e($crumb['url']) . '">' . e($crumb['label']) . '</a></li>';
            } else {
                echo '<li class="breadcrumb-item active" aria-current="page">' . e($crumb['label']) . '</li>';
            }
        }
        echo '</ol></nav>';
    }
    echo '<div class="page-head">';
    echo '<div><h1 class="page-title">' . e($title) . '</h1>';
    if ($subtitle) echo '<p class="page-subtitle">' . e($subtitle) . '</p>';
    echo '</div><div class="page-actions">' . $actions . '</div></div></div>';
}

function action_btn(string $label, string $icon, string $target = '', string $cls = 'btn-primary', string $module = ''): string {
    global $activeNav;
    $mod = $module ?: ($activeNav ?? '');
    if ($mod && !can($mod, 'create')) return '';
    $t = $target ? ' data-bs-toggle="modal" data-bs-target="#' . e($target) . '"' : '';
    return '<button class="btn ' . $cls . '"' . $t . '><i class="bi bi-' . $icon . ' me-1"></i>' . e($label) . '</button>';
}

function stat_tile(string $label, $value, string $icon, string $note = '', string $tone = 'primary'): void {
    $tone = ['warn' => 'warning', 'alert' => 'danger', 'good' => 'success'][$tone] ?? $tone;
    $toneClass = 'stat-' . $tone;
    echo '<div class="col-6 col-xl-3"><div class="stat-card ' . e($toneClass) . '">';
    echo '<div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-' . e($icon) . '"></i></div>';
    echo '<div class="stat-info">';
    echo '<div class="stat-value">' . e($value) . '</div>';
    echo '<div class="stat-label">' . e($label) . '</div>';
    if ($note) echo '<div class="stat-note">' . e($note) . '</div>';
    echo '</div></div></div>';
}

function export_btns(string $module = ''): string {
    global $activeNav;
    $mod = $module ?: ($activeNav ?? '');
    if ($mod && !can($mod, 'export')) return '';
    return '<div class="btn-group">'
         . '<button class="btn btn-outline-slate dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-download me-1"></i>Export</button>'
         . '<ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">'
         . '<li><a class="dropdown-item py-2" href="#" data-toast="Exporting Excel (.xlsx)..."><i class="bi bi-file-earmark-excel text-success me-2"></i>Excel (.xlsx)</a></li>'
         . '<li><a class="dropdown-item py-2" href="#" data-toast="Exporting CSV..."><i class="bi bi-file-earmark-text text-primary me-2"></i>CSV</a></li>'
         . '<li><a class="dropdown-item py-2" href="#" data-toast="Generating PDF report..."><i class="bi bi-file-earmark-pdf text-danger me-2"></i>PDF Document</a></li>'
         . '</ul></div>';
}

function table_tools(string $tableId, string $placeholder = 'Search this list'): void {
    echo '<div class="table-filter-bar"><div class="table-filter-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control" aria-label="' . e($placeholder) . '" placeholder="' . e($placeholder) . '" data-filter-table="' . e($tableId) . '"></div></div>';
}

function modal_open(string $id, string $title, string $size = 'modal-lg', string $submit = 'Save', string $toast = 'Saved'): void {
    echo '<div class="modal fade" id="' . e($id) . '" tabindex="-1" aria-hidden="true" aria-labelledby="' . e($id) . '-title">';
    echo '<div class="modal-dialog ' . e($size) . ' modal-dialog-scrollable">';
    echo '<form class="modal-content needs-validation" novalidate data-toast="' . e($toast) . '">';
    echo '<div class="modal-header"><h2 id="' . e($id) . '-title" class="modal-title h5 mb-0 fw-semibold">' . e($title) . '</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body">';
}

function modal_close(string $submit = 'Save'): void {
    echo '</div><div class="modal-footer"><button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">' . e($submit) . '</button></div></form></div></div>';
}

function table_actions(string $module, string $id, array $options = []): string {
    $canEdit = can($module, 'edit');
    $canCancel = can($module, 'cancel');
    $extraParams = (isset($options['params']) && is_array($options['params'])) ? $options['params'] : [];
    $viewUrl = page_url($module, 'add', array_merge(['id' => $id, 'mode' => 'view'], $extraParams));
    $editUrl = page_url($module, 'add', array_merge(['id' => $id, 'mode' => 'edit'], $extraParams));
    
    $html = '<div class="d-inline-flex gap-1 align-items-center justify-content-end">';
    
    // View icon (Blue)
    $html .= '<a href="' . e($viewUrl) . '" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip"><i class="bi bi-eye"></i></a>';
    
    // Edit icon (Green)
    if ($canEdit) {
        $html .= '<a href="' . e($editUrl) . '" class="btn-action-icon edit" title="Edit record" data-bs-toggle="tooltip"><i class="bi bi-pencil"></i></a>';
    }
    
    // Pass / QR (Purple, optional)
    if (!empty($options['qr'])) {
        $qrUrl = is_string($options['qr']) ? $options['qr'] : page_url('passes', 'list', ['ref' => $id]);
        $html .= '<a href="' . e($qrUrl) . '" class="btn-action-icon qr" title="Gate pass / QR" data-bs-toggle="tooltip"><i class="bi bi-qr-code"></i></a>';
    }
    
    // Delete icon (Red)
    if ($canCancel && empty($options['no_delete'])) {
        $name = e($options['name'] ?? $id);
        $html .= '<button type="button" class="btn-action-icon delete" title="Delete" aria-label="Delete ' . $name . '" data-delete-name="' . $name . '" data-bs-toggle="tooltip"><i class="bi bi-trash"></i></button>';
    }
    
    $html .= '</div>';
    return $html;
}

/* ---- Organization, Sites, Gates & Departments Helpers ---- */
function get_organization_profile(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/organization.php';
        $api = new OrganizationApi($db);
        $res = $api->handle('get_profile', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_all_sites_with_gate_counts(): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/organization.php';
        $api = new OrganizationApi($db);
        $res = $api->handle('list_sites', []);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_gates_by_site(int $siteId): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/organization.php';
        $api = new OrganizationApi($db);
        $res = $api->handle('list_gates', ['site_id' => $siteId]);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

function get_departments_by_site(int $siteId): array {
    try {
        $db = get_db();
        require_once __DIR__ . '/../api/organization.php';
        $api = new OrganizationApi($db);
        $res = $api->handle('list_departments', ['site_id' => $siteId]);
        return $res['data'] ?? [];
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Format a datetime/timestamp into clean IST 12-hour time with AM/PM (e.g. "02:30 PM")
 */
function format_time($value, string $default = '—', bool $includeSeconds = false): string {
    if (empty($value)) return $default;
    $ts = is_numeric($value) ? (int)$value : strtotime((string)$value);
    if (!$ts) return $default;
    return date($includeSeconds ? 'h:i:s A' : 'h:i A', $ts);
}

/**
 * Format a datetime/timestamp into clean IST date (e.g. "29 Oct 2026")
 */
function format_date($value, string $default = '—', string $format = 'd M Y'): string {
    if (empty($value)) return $default;
    $ts = is_numeric($value) ? (int)$value : strtotime((string)$value);
    if (!$ts) return $default;
    return date($format, $ts);
}

/**
 * Format a datetime/timestamp into clean IST date & 12-hour time (e.g. "29 Oct 2026, 02:30 PM")
 */
function format_datetime($value, string $default = '—', bool $includeSeconds = false): string {
    if (empty($value)) return $default;
    $ts = is_numeric($value) ? (int)$value : strtotime((string)$value);
    if (!$ts) return $default;
    return date($includeSeconds ? 'd M Y, h:i:s A' : 'd M Y, h:i A', $ts);
}



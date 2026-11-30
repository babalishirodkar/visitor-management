<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class WatchlistApi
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

        $perm = match ($action) {
            'list', 'get_watchlist', 'get', 'get_record' => 'view',
            'add', 'create', 'add_record' => 'create',
            'update', 'edit_record'       => 'edit',
            'revoke', 'revoke_record'     => 'cancel',
            default                       => null,
        };

        if ($perm !== null && !can('watchlist', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'list', 'get_watchlist'       => $this->getWatchlist($data),
                'get', 'get_record'           => $this->getRecord($data),
                'add', 'create', 'add_record' => $this->addRecord($data),
                'update', 'edit_record'       => $this->updateRecord($data),
                'revoke', 'revoke_record'     => $this->revokeRecord($data),
                default                       => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("WatchlistApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /**
     * List all watchlist entries with filtering and search
     */
    public function getWatchlist(array $data = []): array
    {
        // 1. Expire entries past expires_date and sync visitor flags
        $stmtExp = $this->db->query("SELECT DISTINCT phone FROM watchlist 
                                     WHERE status = 'Active' 
                                       AND expires_date IS NOT NULL 
                                       AND expires_date < CURDATE()");
        $expPhones = $stmtExp ? $stmtExp->fetchAll(PDO::FETCH_COLUMN) : [];
        if (!empty($expPhones)) {
            $this->db->query("UPDATE watchlist 
                              SET status = 'Expired', updated_at = NOW() 
                              WHERE status = 'Active' 
                                AND expires_date IS NOT NULL 
                                AND expires_date < CURDATE()");
            foreach ($expPhones as $expPhone) {
                $this->syncVisitorFlag($expPhone);
            }
        }

        $search = trim((string)($data['q'] ?? ($data['search'] ?? '')));
        $statusFilter = trim((string)($data['status'] ?? ''));
        $actionFilter = trim((string)($data['action_to_take'] ?? ($data['action_filter'] ?? '')));

        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = "(person_name LIKE ? OR phone LIKE ? OR company_name LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
            $where[] = "status = ?";
            $params[] = $statusFilter;
        }

        if ($actionFilter !== '' && strtolower($actionFilter) !== 'all') {
            $where[] = "action_to_take = ?";
            $params[] = $actionFilter;
        }

        $sql = "SELECT id, person_name, company_name, phone, reason, action_to_take, added_by, added_date, expires_date, status, created_at, updated_at 
                FROM watchlist";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY (status = 'Active') DESC, id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Role check for reason visibility: security, org_admin, super_admin, auditor
        $activeRole = $_SESSION['role'] ?? ($this->actor['role'] ?? 'security');
        $canViewReason = in_array($activeRole, ['security', 'org_admin', 'super_admin', 'auditor'], true);

        $list = [];
        foreach ($rows as $r) {
            $status = $r['status'];
            if ($status === 'Active' && !empty($r['expires_date']) && $r['expires_date'] < date('Y-m-d')) {
                $status = 'Expired';
            }

            $list[] = [
                'id'              => (int)$r['id'],
                'ref'             => 'WL-' . str_pad((string)$r['id'], 4, '0', STR_PAD_LEFT),
                'person_name'     => $r['person_name'],
                'company_name'    => $r['company_name'] ?: '—',
                'phone'           => $r['phone'] ?: '—',
                'reason'          => $canViewReason ? $r['reason'] : 'Restricted detail',
                'raw_reason'      => $canViewReason ? $r['reason'] : null,
                'can_view_reason' => $canViewReason,
                'action_to_take'  => $r['action_to_take'] ?: 'Warn only',
                'added_by'        => $r['added_by'] ?: 'Plant Security',
                'added_date'      => $r['added_date'] ? date('d M Y', strtotime($r['added_date'])) : '—',
                'raw_added_date'  => $r['added_date'],
                'expires_date'    => $r['expires_date'] ? date('d M Y', strtotime($r['expires_date'])) : 'Never / Review due',
                'raw_expires_date'=> $r['expires_date'],
                'status'          => $status,
                'created_at'      => $r['created_at'],
            ];
        }

        return [
            'success' => true,
            'count'   => count($list),
            'data'    => $list
        ];
    }

    /**
     * Get a single watchlist entry
     */
    public function getRecord(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Watchlist ID is required'];
        }

        $stmt = $this->db->prepare("SELECT * FROM watchlist WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['success' => false, 'message' => 'Watchlist entry not found'];
        }

        $activeRole = $_SESSION['role'] ?? ($this->actor['role'] ?? 'security');
        $canViewReason = in_array($activeRole, ['security', 'org_admin', 'super_admin', 'auditor'], true);

        $status = $row['status'];
        if ($status === 'Active' && !empty($row['expires_date']) && $row['expires_date'] < date('Y-m-d')) {
            $status = 'Expired';
        }

        return [
            'success' => true,
            'data'    => [
                'id'              => (int)$row['id'],
                'ref'             => 'WL-' . str_pad((string)$row['id'], 4, '0', STR_PAD_LEFT),
                'person_name'     => $row['person_name'],
                'company_name'    => $row['company_name'] ?: '',
                'phone'           => $row['phone'] ?: '',
                'reason'          => $canViewReason ? $row['reason'] : 'Restricted detail',
                'can_view_reason' => $canViewReason,
                'action_to_take'  => $row['action_to_take'] ?: 'Warn only',
                'added_by'        => $row['added_by'],
                'added_date'      => $row['added_date'],
                'expires_date'    => $row['expires_date'],
                'status'          => $status,
            ]
        ];
    }

    /**
     * Add a new watchlist restriction
     */
    public function addRecord(array $data): array
    {
        $name = trim((string)($data['person_name'] ?? ($data['name'] ?? '')));
        $phone = trim((string)($data['phone'] ?? ''));
        $reason = trim((string)($data['reason'] ?? ''));
        $company = trim((string)($data['company_name'] ?? ($data['company'] ?? '')));
        $actionToTake = trim((string)($data['action_to_take'] ?? ($data['action'] ?? 'Warn only')));
        $expiresDate = !empty($data['expires_date']) ? trim((string)$data['expires_date']) : null;

        if ($name === '') {
            return ['success' => false, 'message' => 'Person name is required'];
        }
        if ($phone === '') {
            return ['success' => false, 'message' => 'Phone number is required'];
        }
        if ($reason === '') {
            return ['success' => false, 'message' => 'Reason for restriction is required'];
        }

        // Validate action_to_take
        if (!in_array($actionToTake, ['Warn only', 'Deny entry'], true)) {
            $actionToTake = (strcasecmp($actionToTake, 'Deny entry') === 0) ? 'Deny entry' : 'Warn only';
        }

        // Validate expiry date format if provided
        if ($expiresDate !== null && $expiresDate !== '') {
            $parsedTs = strtotime($expiresDate);
            if (!$parsedTs) {
                return ['success' => false, 'message' => 'Invalid expiry date format'];
            }
            $expiresDate = date('Y-m-d', $parsedTs);
        } else {
            $expiresDate = null;
        }

        // Do not allow a second Active entry with the same phone
        $clean = preg_replace('/[^0-9]/', '', $phone);
        $stmtCheck = $this->db->prepare("SELECT id, person_name FROM watchlist 
            WHERE (phone = ? OR (LENGTH(?) >= 10 AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+91', '') = ?)) 
              AND status = 'Active' LIMIT 1");
        $stmtCheck->execute([$phone, $clean, $clean]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [
                'success' => false,
                'message' => "An active watchlist entry already exists for phone '{$phone}' ({$existing['person_name']})."
            ];
        }

        $addedBy = $this->actor['name'] ?? ($this->currentUser['name'] ?? 'Security Officer');
        $addedDate = date('Y-m-d');

        $this->db->beginTransaction();
        try {
            $stmtIns = $this->db->prepare("INSERT INTO watchlist 
                (person_name, company_name, phone, reason, action_to_take, added_by, added_date, expires_date, status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', NOW(), NOW())");
            $stmtIns->execute([
                $name,
                $company ?: null,
                $phone,
                $reason,
                $actionToTake,
                $addedBy,
                $addedDate,
                $expiresDate
            ]);
            $newId = (int)$this->db->lastInsertId();

            // Set visitors.flag for the visitor with the same phone to 'watch' or 'deny'
            $this->syncVisitorFlag($phone);

            // Write to audit_logs
            $recordRef = 'WL-' . str_pad((string)$newId, 4, '0', STR_PAD_LEFT);
            $this->logAudit(
                'Watchlist Added',
                $recordRef,
                "Added security restriction for {$name} ({$phone}) with policy '{$actionToTake}'. Reason: {$reason}"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Watchlist restriction added successfully for {$name}",
                'data'    => [
                    'id'             => $newId,
                    'ref'            => $recordRef,
                    'person_name'    => $name,
                    'action_to_take' => $actionToTake,
                    'status'         => 'Active'
                ]
            ];
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("WatchlistApi::addRecord error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to save watchlist record. Please try again.'];
        }
    }

    /**
     * Update an existing watchlist record
     */
    public function updateRecord(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            return ['success' => false, 'message' => 'Watchlist entry ID is required for update'];
        }

        $stmtCurrent = $this->db->prepare("SELECT * FROM watchlist WHERE id = ? LIMIT 1");
        $stmtCurrent->execute([$id]);
        $current = $stmtCurrent->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            return ['success' => false, 'message' => 'Watchlist entry not found'];
        }

        $name = trim((string)($data['person_name'] ?? ($data['name'] ?? $current['person_name'])));
        $phone = trim((string)($data['phone'] ?? $current['phone']));
        $reason = trim((string)($data['reason'] ?? $current['reason']));
        $company = isset($data['company_name']) ? trim((string)$data['company_name']) : (isset($data['company']) ? trim((string)$data['company']) : $current['company_name']);
        $actionToTake = trim((string)($data['action_to_take'] ?? ($data['action'] ?? $current['action_to_take'])));
        $expiresDate = isset($data['expires_date']) ? (trim((string)$data['expires_date']) ?: null) : $current['expires_date'];

        if ($name === '') {
            return ['success' => false, 'message' => 'Person name is required'];
        }
        if ($phone === '') {
            return ['success' => false, 'message' => 'Phone number is required'];
        }
        if ($reason === '') {
            return ['success' => false, 'message' => 'Reason for restriction is required'];
        }

        if (!in_array($actionToTake, ['Warn only', 'Deny entry'], true)) {
            $actionToTake = (strcasecmp($actionToTake, 'Deny entry') === 0) ? 'Deny entry' : 'Warn only';
        }

        if ($expiresDate !== null && $expiresDate !== '') {
            $parsedTs = strtotime($expiresDate);
            $expiresDate = $parsedTs ? date('Y-m-d', $parsedTs) : null;
        } else {
            $expiresDate = null;
        }

        // Check duplicate active phone on another record
        $clean = preg_replace('/[^0-9]/', '', $phone);
        $stmtDup = $this->db->prepare("SELECT id, person_name FROM watchlist 
            WHERE (phone = ? OR (LENGTH(?) >= 10 AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+91', '') = ?)) 
              AND status = 'Active' AND id != ? LIMIT 1");
        $stmtDup->execute([$phone, $clean, $clean, $id]);
        $dup = $stmtDup->fetch(PDO::FETCH_ASSOC);
        if ($dup) {
            return [
                'success' => false,
                'message' => "Another active watchlist record already exists for phone '{$phone}' ({$dup['person_name']})."
            ];
        }

        $this->db->beginTransaction();
        try {
            $stmtUp = $this->db->prepare("UPDATE watchlist 
                SET person_name = ?, company_name = ?, phone = ?, reason = ?, action_to_take = ?, expires_date = ?, updated_at = NOW()
                WHERE id = ?");
            $stmtUp->execute([
                $name,
                $company ?: null,
                $phone,
                $reason,
                $actionToTake,
                $expiresDate,
                $id
            ]);

            // Sync visitors.flag for both current and new phone if phone changed
            $this->syncVisitorFlag($phone);
            if ($current['phone'] && $current['phone'] !== $phone) {
                $this->syncVisitorFlag($current['phone']);
            }

            // Write to audit_logs
            $recordRef = 'WL-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
            $this->logAudit(
                'Watchlist Updated',
                $recordRef,
                "Updated restriction details for {$name} ({$phone}). Policy: {$actionToTake}"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Watchlist record for {$name} updated successfully",
                'data'    => [
                    'id'             => $id,
                    'ref'            => $recordRef,
                    'person_name'    => $name,
                    'action_to_take' => $actionToTake
                ]
            ];
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("WatchlistApi::updateRecord error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to update watchlist record. Please try again.'];
        }
    }

    /**
     * Revoke a watchlist restriction (status = 'Revoked', reason required)
     */
    public function revokeRecord(array $data): array
    {
        $id = (int)($data['id'] ?? 0);
        $reason = trim((string)($data['reason'] ?? ($data['revocation_reason'] ?? '')));

        if ($id <= 0) {
            return ['success' => false, 'message' => 'Watchlist entry ID is required to revoke'];
        }
        if ($reason === '') {
            return ['success' => false, 'message' => 'Revocation reason is required'];
        }

        $stmtCurrent = $this->db->prepare("SELECT * FROM watchlist WHERE id = ? LIMIT 1");
        $stmtCurrent->execute([$id]);
        $current = $stmtCurrent->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            return ['success' => false, 'message' => 'Watchlist entry not found'];
        }

        if ($current['status'] === 'Revoked') {
            return ['success' => false, 'message' => "Watchlist record for {$current['person_name']} is already revoked."];
        }

        $this->db->beginTransaction();
        try {
            $stmtRev = $this->db->prepare("UPDATE watchlist SET status = 'Revoked', updated_at = NOW() WHERE id = ?");
            $stmtRev->execute([$id]);

            // Sync visitors.flag for the visitor with this phone to '' or remaining active entry
            $this->syncVisitorFlag($current['phone']);

            // Write to audit_logs
            $recordRef = 'WL-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
            $this->logAudit(
                'Watchlist Revoked',
                $recordRef,
                "Revoked restriction for {$current['person_name']} ({$current['phone']}). Reason: {$reason}"
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Watchlist restriction for {$current['person_name']} revoked successfully",
                'data'    => [
                    'id'     => $id,
                    'ref'    => $recordRef,
                    'status' => 'Revoked'
                ]
            ];
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("WatchlistApi::revokeRecord error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Failed to revoke watchlist record. Please try again.'];
        }
    }

    /**
     * Sync visitors.flag for any visitor records with this phone number:
     * - 'deny' if active watchlist entry has action_to_take = 'Deny entry'
     * - 'watch' if active watchlist entry has action_to_take = 'Warn only'
     * - '' if no active watchlist entries remain
     */
    private function syncVisitorFlag(?string $phone): void
    {
        $phone = trim((string)$phone);
        if ($phone === '') {
            return;
        }

        $clean = preg_replace('/[^0-9]/', '', $phone);

        $stmt = $this->db->prepare("SELECT action_to_take FROM watchlist 
                                    WHERE (phone = ? OR (LENGTH(?) >= 10 AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+91', '') = ?)) 
                                      AND status = 'Active' 
                                    ORDER BY (action_to_take = 'Deny entry') DESC 
                                    LIMIT 1");
        $stmt->execute([$phone, $clean, $clean]);
        $activeAction = $stmt->fetchColumn();

        $newFlag = '';
        if ($activeAction) {
            $newFlag = (strtolower(trim((string)$activeAction)) === 'deny entry') ? 'deny' : 'watch';
        }

        $stmtUp = $this->db->prepare("UPDATE visitors 
                                      SET flag = ?, updated_at = NOW() 
                                      WHERE phone = ? OR (LENGTH(?) >= 10 AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '-', ''), '+91', '') = ?)");
        $stmtUp->execute([$newFlag, $phone, $clean, $clean]);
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
                $this->actor['role'] ?? 'system',
                $action,
                $recordRef,
                $reason,
                $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Internal API'
            ]);
        } catch (Exception $e) {
            error_log("WatchlistApi::logAudit error: " . $e->getMessage());
        }
    }
}

// Support direct execution or router
$api = new WatchlistApi(get_db());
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

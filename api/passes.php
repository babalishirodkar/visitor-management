<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class PassesApi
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
            'list', 'get_passes', 'get', 'get_pass' => 'view',
            'create', 'create_pass', 'reissue', 'print', 'print_pass', 'reprint', 'reprint_pass' => 'create',
            'download', 'download_pass'             => 'export',
            'revoke', 'revoke_pass'                 => 'cancel',
            default                                 => null,
        };

        if ($perm !== null && !can('passes', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'list', 'get_passes'                     => $this->getPassesList($data),
                'get', 'get_pass'                        => $this->getPassDetails($data),
                'create', 'create_pass'                  => $this->createPass($data),
                'reissue'                                => $this->reissuePass($data),
                'print', 'print_pass', 'reprint', 'reprint_pass' => $this->printPass($data, 'print'),
                'download', 'download_pass'              => $this->printPass($data, 'download'),
                'revoke', 'revoke_pass'                  => $this->revokePass($data),
                default                                  => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("PassesApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred. Please try again.'];
        }
    }

    /**
     * Get all passes from the database
     */
    public function getPassesList(array $data = []): array
    {
        // Expire active passes whose validity has actually lapsed
        $this->db->query("UPDATE gate_passes p SET status = 'Expired' WHERE status = 'Active' AND valid_until < NOW()
            AND NOT EXISTS (SELECT 1 FROM gate_logs l WHERE l.pass_id = p.id AND l.occupancy_status = 'Inside')");

        $search = trim((string)($data['q'] ?? ($data['search'] ?? '')));
        $statusFilter = trim((string)($data['status'] ?? ''));

        $sql = "SELECT 
                    p.id,
                    p.pass_number,
                    p.pass_type,
                    p.status,
                    p.issued_at,
                    p.valid_until,
                    p.badge_printed,
                    p.qr_payload,
                    a.id AS appointment_id,
                    a.appointment_ref,
                    a.purpose,
                    a.destination,
                    a.scheduled_date,
                    a.start_time,
                    a.duration,
                    a.is_walkin,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    v.photo_url AS visitor_photo_url,
                    COALESCE(vc.category_name, 'Visitor') AS visitor_category,
                    u_host.name AS host_name,
                    d.dept_name AS department_name,
                    s.site_name
                FROM gate_passes p
                LEFT JOIN appointments a ON p.appointment_id = a.id
                LEFT JOIN visitors v ON (p.visitor_id = v.id OR a.visitor_id = v.id)
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                LEFT JOIN users u_host ON (p.host_user_id = u_host.id OR a.host_user_id = u_host.id)
                LEFT JOIN sites s ON (p.site_id = s.id OR a.site_id = s.id)
                LEFT JOIN departments d ON a.dept_id = d.id";

        $conditions = [];
        $params = [];

        if ($search !== '') {
            $conditions[] = "(p.pass_number LIKE ? OR v.name LIKE ? OR v.company LIKE ? OR a.appointment_ref LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($statusFilter !== '' && strtolower($statusFilter) !== 'all') {
            $conditions[] = "p.status = ?";
            $params[] = $statusFilter;
        }

        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }

        $sql .= " ORDER BY p.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $passes = [];
        foreach ($rows as $r) {
            $validUntilTs = strtotime($r['valid_until']);
$validDisplay = format_datetime($validUntilTs);

            $badgePrinted = (int)($r['badge_printed'] ?? 0);
            $reprintCount = max($badgePrinted - 1, 0);

            $isWalkin = (int)($r['is_walkin'] ?? 0) === 1;
            $passType = $isWalkin ? 'Walk-in' : ($r['pass_type'] ?: 'Appointment');

            $passes[] = [
                'id'             => (int)$r['id'],
                'pass_number'    => $r['pass_number'],
                'holder'         => $r['visitor_name'],
                'company'        => $r['visitor_company'] ?: 'Self',
                'photo_url'      => $r['visitor_photo_url'] ?? null,
                'type'           => $passType,
                'is_walkin'      => $isWalkin ? 1 : 0,
                'category'       => $r['visitor_category'],
                'host'           => $r['host_name'] ?: 'Host',
                'dept'           => $r['department_name'] ?: 'General',
                'site'           => $r['site_name'],
                'purpose'        => $r['purpose'] ?: 'Site visit',
                'destination'    => $r['destination'] ?: 'Main Building',
                'date'           => !empty($r['scheduled_date']) ? date('d M Y', strtotime($r['scheduled_date'])) : date('d M Y', strtotime($r['issued_at'])),
'valid_range'    => format_time($r['issued_at']) . ' – ' . format_time($r['valid_until']),
                'valid_until'    => $validDisplay,
                'status'         => $r['status'],
                'badge_printed'  => $badgePrinted,
                'reprints'       => $reprintCount,
                'qr_payload'     => $r['qr_payload'] ?: $r['pass_number'],
                'appointment_ref'=> $r['appointment_ref'] ?: '',
            ];
        }

        return [
            'success' => true,
            'count'   => count($passes),
            'data'    => $passes
        ];
    }

    /**
     * Get details of a single pass
     */
    public function getPassDetails(array $data): array
    {
        $ref = trim((string)($data['ref'] ?? ($data['pass_number'] ?? ($data['id'] ?? ''))));
        if ($ref === '') {
            return ['success' => false, 'message' => 'Pass identifier is required'];
        }

        $sql = "SELECT 
                    p.*,
                    a.appointment_ref,
                    a.purpose,
                    a.destination,
                    a.scheduled_date,
                    a.start_time,
                    a.duration,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    v.email AS visitor_email,
                    v.photo_url AS photo_url,
                    COALESCE(vc.category_name, 'Visitor') AS visitor_category,
                    u_host.name AS host_name,
                    d.dept_name AS department_name,
                    s.site_name
                FROM gate_passes p
                LEFT JOIN appointments a ON p.appointment_id = a.id
                LEFT JOIN visitors v ON (p.visitor_id = v.id OR a.visitor_id = v.id)
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                LEFT JOIN users u_host ON (p.host_user_id = u_host.id OR a.host_user_id = u_host.id)
                LEFT JOIN sites s ON (p.site_id = s.id OR a.site_id = s.id)
                LEFT JOIN departments d ON a.dept_id = d.id
                WHERE p.pass_number = ? OR a.appointment_ref = ? OR p.id = ?
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$ref, $ref, is_numeric($ref) ? (int)$ref : 0]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$r) {
            return ['success' => false, 'message' => 'Pass not found'];
        }

        // Fetch audit logs for this pass
        $stmtAud = $this->db->prepare("SELECT action, actor_name, reason, created_at FROM audit_logs WHERE record_ref = ? ORDER BY id DESC");
        $stmtAud->execute([$r['pass_number']]);
        $history = $stmtAud->fetchAll(PDO::FETCH_ASSOC);

        $badgePrinted = (int)($r['badge_printed'] ?? 0);
        $reprints = max($badgePrinted - 1, 0);

        return [
            'success' => true,
            'data'    => [
                'id'             => (int)$r['id'],
                'pass_number'    => $r['pass_number'],
                'holder'         => $r['visitor_name'],
                'company'        => $r['visitor_company'] ?: 'Self',
                'photo_url'      => $r['photo_url'] ?? null,
                'type'           => $r['pass_type'] ?: 'Visitor',
                'category'       => $r['visitor_category'],
                'host'           => $r['host_name'] ?: 'Host',
                'dept'           => $r['department_name'] ?: 'General',
                'site'           => $r['site_name'],
                'purpose'        => $r['purpose'] ?: 'Site visit',
                'destination'    => $r['destination'] ?: 'Main Building',
                'date'           => !empty($r['scheduled_date']) ? date('d M Y', strtotime($r['scheduled_date'])) : date('d M Y', strtotime($r['issued_at'])),
'valid_range'    => format_time($r['issued_at']) . ' – ' . format_time($r['valid_until']),
'valid_until'    => format_datetime($r['valid_until']),
                'status'         => $r['status'],
                'badge_printed'  => $badgePrinted,
                'reprints'       => $reprints,
                'qr_payload'     => $r['qr_payload'] ?: $r['pass_number'],
                'appointment_ref'=> $r['appointment_ref'] ?: '',
                'history'        => $history
            ]
        ];
    }

    /**
     * Create a gate pass for an approved visit
     * Rule: No pass can exist for a visit that is not Approved.
     */
    public function reissuePass(array $data): array
    {
        $role = (string)($this->actor['role'] ?? '');
        $reason = trim((string)($data['reason'] ?? ''));
        $aptRef = trim((string)($data['appointment_ref'] ?? ($data['ref'] ?? '')));
        $aptId = (int)($data['appointment_id'] ?? 0);
        if (!in_array($role, ['receptionist', 'org_admin', 'super_admin'], true)) return ['success' => false, 'message' => 'Your role cannot re-issue passes.'];
        if ($reason === '') return ['success' => false, 'message' => 'A reason is required to re-issue a pass.'];
        if ($aptId <= 0 && $aptRef === '') return ['success' => false, 'message' => 'Appointment reference is required.'];

        $this->db->beginTransaction();
        try {
            $stmtApt = $this->db->prepare('SELECT * FROM appointments WHERE id=? OR appointment_ref=? LIMIT 1 FOR UPDATE');
            $stmtApt->execute([$aptId, $aptRef]);
            $apt = $stmtApt->fetch(PDO::FETCH_ASSOC);
            if (!$apt) { $this->db->rollBack(); return ['success' => false, 'message' => 'Appointment not found.']; }
            $aptId = (int)$apt['id'];
            if (($apt['scheduled_date'] ?? '') !== date('Y-m-d')) { $this->db->rollBack(); return ['success' => false, 'message' => 'Passes can only be re-issued for a visit scheduled today.']; }
            if (in_array($apt['status'], ['Rejected', 'Cancelled', 'No-show', 'Expired'], true)) { $this->db->rollBack(); return ['success' => false, 'message' => "A pass cannot be re-issued for a visit marked {$apt['status']}."]; }
            if ($apt['status'] !== 'Checked out') { $this->db->rollBack(); return ['success' => false, 'message' => 'The visit must be checked out before a pass can be re-issued.']; }

            $stmtInside = $this->db->prepare("SELECT l.id FROM gate_logs l JOIN gate_passes p ON l.pass_id=p.id WHERE p.appointment_id=? AND l.occupancy_status='Inside' LIMIT 1 FOR UPDATE");
            $stmtInside->execute([$aptId]);
            if ($stmtInside->fetchColumn()) { $this->db->rollBack(); return ['success' => false, 'message' => 'A visitor on this appointment is still inside.']; }

            $stmtActive = $this->db->prepare("SELECT id FROM gate_passes WHERE appointment_id=? AND status='Active' LIMIT 1 FOR UPDATE");
            $stmtActive->execute([$aptId]);
            if ($stmtActive->fetchColumn()) { $this->db->rollBack(); return ['success' => false, 'message' => 'An active pass already exists for this visit.']; }

            $stmtOld = $this->db->prepare("SELECT id, pass_number FROM gate_passes WHERE appointment_id=? AND status='Used' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $stmtOld->execute([$aptId]);
            $oldPass = $stmtOld->fetch(PDO::FETCH_ASSOC);
            if (!$oldPass) { $this->db->rollBack(); return ['success' => false, 'message' => 'The current pass must be Used before it can be re-issued.']; }
            $stmtCount = $this->db->prepare('SELECT COUNT(*) FROM gate_passes WHERE appointment_id=? AND reissue_of_pass_id IS NOT NULL');
            $stmtCount->execute([$aptId]);
            if ((int)$stmtCount->fetchColumn() >= MAX_PASS_REISSUES) { $this->db->rollBack(); return ['success' => false, 'message' => 'The maximum number of pass re-issues for this visit has been reached.']; }

            $transition = validate_status_transition((string)$apt['status'], 'Approved', 'passes-reissue');
            if (!$transition['valid']) { $this->db->rollBack(); return ['success' => false, 'message' => $transition['message']]; }
            $this->db->prepare("UPDATE appointments SET status='Approved', updated_at=NOW() WHERE id=?")->execute([$aptId]);
            $created = $this->createPass(['appointment_id' => $aptId, 'allow_reissue' => 1, 'reissue_of_pass_id' => (int)$oldPass['id']]);
            if (empty($created['success'])) { $this->db->rollBack(); return $created; }
            $audit = $this->db->prepare('INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason) VALUES (?,?,?,?,?,?)');
            $audit->execute([$this->actor['id'] ?? null, $this->actor['name'] ?? 'System', $role, 'Pass reissued', $oldPass['pass_number'], $reason . '; new pass ' . ($created['data']['pass_number'] ?? '')]);
            $this->db->commit();
            $created['message'] = 'Pass re-issued successfully: ' . ($created['data']['pass_number'] ?? '');
            $created['data']['old_pass_number'] = $oldPass['pass_number'];
            return $created;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('PassesApi::reissuePass error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Pass re-issue failed. Please try again.'];
        }
    }

    public function createPass(array $data): array
    {
        $aptId = (int)($data['appointment_id'] ?? 0);
        $aptRef = trim((string)($data['ref'] ?? ($data['appointment_ref'] ?? '')));

        if ($aptId <= 0 && $aptRef === '') {
            return ['success' => false, 'message' => 'Appointment reference or ID is required'];
        }

        // Fetch appointment
        $stmtApt = $this->db->prepare("SELECT a.*, v.name AS visitor_name, v.company AS visitor_company
                                       FROM appointments a
                                       JOIN visitors v ON a.visitor_id = v.id
                                       WHERE a.id = ? OR a.appointment_ref = ?
                                       LIMIT 1");
        $stmtApt->execute([$aptId, $aptRef]);
        $apt = $stmtApt->fetch(PDO::FETCH_ASSOC);

        if (!$apt) {
            return ['success' => false, 'message' => 'Appointment not found'];
        }

        // CRITICAL RULE: No pass can exist for a visit that is not Approved
        if ($apt['status'] !== 'Approved') {
            return [
                'success' => false,
                'message' => "Cannot create pass: visit status is '{$apt['status']}'. Passes can only be issued for Approved visits."
            ];
        }

        $aptId = (int)$apt['id'];

        // Check if an active pass already exists for this appointment
        $statusFilter = !empty($data['allow_reissue']) ? "status = 'Active'" : "status IN ('Active', 'Used')";
        $stmtCheck = $this->db->prepare("SELECT id, pass_number FROM gate_passes WHERE appointment_id = ? AND {$statusFilter} LIMIT 1");
        $stmtCheck->execute([$aptId]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            return [
                'success' => true,
                'message' => "Pass already exists ({$existing['pass_number']})",
                'data'    => [
                    'id'          => (int)$existing['id'],
                    'pass_number' => $existing['pass_number']
                ]
            ];
        }

        // Generate unique pass number: GP-YY-00001
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) $this->db->beginTransaction();
        try {
        $passNumber = $this->generateUniquePassNumber();

        // Calculate validity: Validity = visit date, start to end time
        $today = date('Y-m-d');
        $schedDate = $apt['scheduled_date'] ?: $today;
        // If visit was scheduled in the past but approved today, pass is effective today
        if ($schedDate < $today) {
            $schedDate = $today;
        }

        $startTime = !empty($apt['start_time']) ? substr($apt['start_time'], 0, 5) : '09:00';
        $issuedAt = date('Y-m-d H:i:s', strtotime("{$schedDate} {$startTime}:00"));

        // Compute end time: a visit pass is valid for its visit date until facility close (23:59:59)
        $durationMinutes = 240; // Default 4 hours
        if (!empty($apt['duration'])) {
            if (preg_match('/(\d+)\s*(?:hour|hr|h)/i', $apt['duration'], $m)) {
                $durationMinutes = (int)$m[1] * 60;
            } elseif (preg_match('/(\d+)\s*(?:min|m)/i', $apt['duration'], $m)) {
                $durationMinutes = (int)$m[1];
            } elseif (preg_match('/day/i', $apt['duration'])) {
                $durationMinutes = 480; // 8 hours
            }
        }

        $baseEndTs = strtotime("{$issuedAt} + {$durationMinutes} minutes");
        $now = time();

        // Ensure validity covers the full visit date and at least until end of today or 4 hours ahead
        if ($schedDate === $today) {
            $endTs = max(strtotime("{$today} 23:59:59"), $now + 14400, $baseEndTs);
        } else {
            $endTs = max(strtotime("{$schedDate} 23:59:59"), $baseEndTs);
        }

        $validUntil = date('Y-m-d H:i:s', $endTs);

        // QR payload contains pass number
        $qrPayload = $passNumber;
        $passType = ((int)$apt['is_walkin'] === 1) ? 'Visitor' : 'Visitor';

        $stmtIns = $this->db->prepare("INSERT INTO gate_passes 
            (pass_number, pass_type, appointment_id, visitor_id, site_id, host_user_id, issued_at, valid_until, qr_payload, status, reissue_of_pass_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)");
        $stmtIns->execute([
            $passNumber,
            $passType,
            $aptId,
            (int)$apt['visitor_id'],
            (int)$apt['site_id'],
            (int)$apt['host_user_id'],
            $issuedAt,
            $validUntil,
            $qrPayload,
            !empty($data['reissue_of_pass_id']) ? (int)$data['reissue_of_pass_id'] : null
        ]);

        $passId = (int)$this->db->lastInsertId();

        // Log in Audit Trail
        $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtAud->execute([
            $this->actor['id'],
            $this->actor['name'],
            $this->actor['role'],
            'Pass Created',
            $passNumber,
            "Automatic pass generated for approved visit {$apt['appointment_ref']} ({$apt['visitor_name']})"
        ]);

        if ($ownsTransaction) $this->db->commit();
        return [
            'success' => true,
            'message' => "Pass {$passNumber} generated successfully",
            'data'    => [
                'id'          => $passId,
                'pass_number' => $passNumber,
                'qr_payload'  => $qrPayload,
'valid_until' => format_datetime($validUntil)
            ]
        ];
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Record a badge print, reprint, or download.
     * Shares the badge_printed counter between print and download.
     */
    public function printPass(array $data, string $defaultMode = 'print'): array
    {
        $passRef = trim((string)($data['ref'] ?? ($data['pass_number'] ?? ($data['id'] ?? ''))));
        $reason = trim((string)($data['reason'] ?? ''));
        $mode = trim((string)($data['mode'] ?? $defaultMode));
        if ($mode !== 'download') {
            $mode = 'print';
        }

        if ($passRef === '') {
            return ['success' => false, 'message' => 'Pass number is required'];
        }

        $stmt = $this->db->prepare("SELECT id, pass_number, status, badge_printed FROM gate_passes WHERE pass_number = ? OR id = ? LIMIT 1");
        $stmt->execute([$passRef, is_numeric($passRef) ? (int)$passRef : 0]);
        $pass = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pass) {
            return ['success' => false, 'message' => 'Pass not found'];
        }

        if ($pass['status'] === 'Revoked' || $pass['status'] === 'Cancelled') {
            return ['success' => false, 'message' => "Cannot process pass: pass is {$pass['status']}."];
        }

        $currentPrinted = (int)($pass['badge_printed'] ?? 0);
        $isDownload = ($mode === 'download');

        if ($currentPrinted === 0) {
            // First print / download: no reason needed
            $newCount = 1;
            $auditAction = $isDownload ? 'Downloaded' : 'Printed';
            $auditReason = $reason !== '' ? $reason : ($isDownload ? 'Pass PDF downloaded' : 'Badge printed');
        } else {
            // Reprint / subsequent download: reason required
            if ($reason === '') {
                return ['success' => false, 'message' => 'Reason for reprint is required'];
            }
            $newCount = $currentPrinted + 1;
            $auditAction = $isDownload ? 'Downloaded' : 'Reprinted';
            $auditReason = $reason;
        }

        $stmtUp = $this->db->prepare("UPDATE gate_passes SET badge_printed = ? WHERE id = ?");
        $stmtUp->execute([$newCount, $pass['id']]);

        // Log print/reprint/download in audit logs
        $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtAud->execute([$this->actor['id'], $this->actor['name'], $this->actor['role'], $auditAction, $pass['pass_number'], $auditReason]);

        $reprints = max($newCount - 1, 0);

        return [
            'success' => true,
            'message' => $newCount === 1 
                ? ($isDownload ? "Pass {$pass['pass_number']} PDF downloaded" : "Badge {$pass['pass_number']} printed")
                : ($isDownload ? "Pass {$pass['pass_number']} download logged (Reprint #{$reprints})" : "Badge {$pass['pass_number']} reprint logged (Reprint #{$reprints})"),
            'data'    => [
                'pass_number'   => $pass['pass_number'],
                'badge_printed' => $newCount,
                'reprints'      => $reprints,
                'action'        => $auditAction
            ]
        ];
    }

    /**
     * Existing reprint action compatibility: uses the unified printPass logic
     */
    public function reprintPass(array $data): array
    {
        return $this->printPass($data, 'print');
    }

    /**
     * Revoke pass: reason required, status = Revoked
     */
    public function revokePass(array $data): array
    {
        $passRef = trim((string)($data['ref'] ?? ($data['pass_number'] ?? '')));
        $reason = trim((string)($data['reason'] ?? ''));

        if ($passRef === '') {
            return ['success' => false, 'message' => 'Pass number is required'];
        }

        if ($reason === '') {
            return ['success' => false, 'message' => 'A reason is required to revoke a gate pass'];
        }

        $stmt = $this->db->prepare("SELECT id, pass_number, appointment_id, status FROM gate_passes WHERE pass_number = ? OR id = ? LIMIT 1");
        $stmt->execute([$passRef, is_numeric($passRef) ? (int)$passRef : 0]);
        $pass = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pass) {
            return ['success' => false, 'message' => 'Pass not found'];
        }

        if ($pass['status'] === 'Revoked') {
            return ['success' => false, 'message' => 'Pass is already revoked'];
        }

        $this->db->beginTransaction();
        try {
            // Update pass status
            $stmtUp = $this->db->prepare("UPDATE gate_passes SET status = 'Revoked' WHERE id = ?");
            $stmtUp->execute([$pass['id']]);

            // Log in audit trail
            $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, 'Revoked', ?, ?)");
            $stmtAud->execute([$this->actor['id'], $this->actor['name'], $this->actor['role'], $pass['pass_number'], $reason]);

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Pass {$pass['pass_number']} has been revoked and will be rejected at the gate",
                'data'    => [
                    'pass_number' => $pass['pass_number'],
                    'status'      => 'Revoked',
                    'reason'      => $reason
                ]
            ];
        } catch (Exception $e) {
            $this->db->rollBack();
            error_log("Failed to revoke pass: " . $e->getMessage());
            return ['success' => false, 'message' => 'A database error occurred while revoking the pass. Please try again.'];
        }
    }

    /**
     * Generate unique pass number: GP-YY-00001
     */
    private function generateUniquePassNumber(): string
    {
        $year = date('y');
        $prefix = "GP-{$year}-";
        $seq = next_counter($this->db, 'gp_' . $year);
        return $prefix . str_pad((string)$seq, 5, '0', STR_PAD_LEFT);
    }
}

// Support direct execution or router
$api = new PassesApi(get_db());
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

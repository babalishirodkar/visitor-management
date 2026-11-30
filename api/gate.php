<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/vehicle_log.php';

class GateApi
{
    private PDO $db;
    private int $siteId;
    private string $siteName;
    private array $currentUser;
    private array $actor;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        vehicle_log_ensure_schema($this->db);
        $this->currentUser = get_current_user_info() ?? [];
        $this->actor = get_current_actor($this->db);

        global $SITES;
        $this->siteName = $_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant');

        // Resolve current active site ID
        $stmt = $this->db->prepare("SELECT id FROM sites WHERE site_name = ? LIMIT 1");
        $stmt->execute([$this->siteName]);
        $this->siteId = (int)($stmt->fetchColumn() ?: 1);
    }

    public function handle(string $action, array $data): array
    {
        require_api_auth();

        $perm = match ($action) {
            'stats', 'get_stats', 'onsite', 'get_onsite', 'arriving', 'get_arriving',
            'exceptions', 'get_exceptions', 'gates', 'get_gates', 'lookup', 'search_pass' => 'view',
            'entry', 'record_entry', 'exit', 'record_exit', 'add_headcount',
            'save_id', 'save_visitor_id', 'exception', 'save_exception', 'emergency_override' => 'create',
            default => null,
        };

        if ($perm !== null && !can('gate', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'stats', 'get_stats'           => $this->getStats(),
                'onsite', 'get_onsite'         => $this->getOnsite(),
                'arriving', 'get_arriving'     => $this->getArriving(),
                'exceptions', 'get_exceptions' => $this->getExceptions(),
                'gates', 'get_gates'           => $this->getGates(),
                'lookup', 'search_pass'        => $this->lookup($data),
                'save_id', 'save_visitor_id'   => $this->saveVisitorId($data),
                'entry', 'record_entry'        => $this->recordEntry($data),
                'emergency_override'          => $this->recordEntry(array_merge($data, ['emergency_override' => 1])),
                'exit', 'record_exit'          => $this->recordExit($data),
                'add_headcount'                => $this->addHeadcount($data),
                'exception', 'save_exception'  => $this->recordException($data),
                default                        => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Throwable $e) {
            error_log("GateApi::handle error: " . $e->getMessage());
            return ['success' => false, 'message' => 'An internal database error occurred: ' . $e->getMessage()];
        }
    }

    /**
     * Get live gate and occupancy statistics
     * Overdue = still Inside after the pass valid_until
     */
    public function getStats(): array
    {
        // 1. Inside
        $stmtInside = $this->db->prepare("SELECT COUNT(*) FROM gate_logs WHERE site_id = ? AND occupancy_status = 'Inside'");
        $stmtInside->execute([$this->siteId]);
        $insideCount = (int)$stmtInside->fetchColumn();
        $stmtPeople = $this->db->prepare("SELECT COALESCE(SUM(entered_count - exited_count), 0) FROM gate_logs WHERE site_id = ? AND occupancy_status = 'Inside'");
        $stmtPeople->execute([$this->siteId]);
        $peopleInside = (int)$stmtPeople->fetchColumn();

        // 2. Entered today
        $stmtInToday = $this->db->prepare("SELECT COUNT(*) FROM gate_logs WHERE site_id = ? AND DATE(check_in_time) = CURDATE()");
        $stmtInToday->execute([$this->siteId]);
        $enteredToday = (int)$stmtInToday->fetchColumn();

        // 3. Exited today
        $stmtOutToday = $this->db->prepare("SELECT COUNT(*) FROM gate_logs WHERE site_id = ? AND DATE(check_out_time) = CURDATE()");
        $stmtOutToday->execute([$this->siteId]);
        $exitedToday = (int)$stmtOutToday->fetchColumn();

        // 4. Expected today broken down by Appointment vs Walk-in (approved visits scheduled today)
        $stmtExpectedApt = $this->db->prepare("SELECT COUNT(*) FROM appointments WHERE site_id = ? AND scheduled_date = CURDATE() AND status IN ('Approved', 'Checked in') AND (is_walkin = 0 OR is_walkin IS NULL)");
        $stmtExpectedApt->execute([$this->siteId]);
        $expectedApt = (int)$stmtExpectedApt->fetchColumn();

        $stmtExpectedWalkin = $this->db->prepare("SELECT COUNT(*) FROM appointments WHERE site_id = ? AND scheduled_date = CURDATE() AND status IN ('Approved', 'Checked in') AND is_walkin = 1");
        $stmtExpectedWalkin->execute([$this->siteId]);
        $expectedWalkin = (int)$stmtExpectedWalkin->fetchColumn();

        $expectedToday = $expectedApt + $expectedWalkin;

        // 5. Overdue = still Inside after the pass valid_until
        $stmtOverdue = $this->db->prepare("SELECT COUNT(*) 
                                           FROM gate_logs l 
                                           JOIN gate_passes p ON l.pass_id = p.id 
                                           WHERE l.site_id = ? 
                                             AND l.occupancy_status = 'Inside' 
                                             AND p.valid_until < DATE_SUB(NOW(), INTERVAL " . (int)OVERSTAY_GRACE_MIN . " MINUTE)");
        $stmtOverdue->execute([$this->siteId]);
        $overdueToday = (int)$stmtOverdue->fetchColumn();

        return [
            'success' => true,
            'data'    => [
                'inside'          => $insideCount,
                'people_inside'   => $peopleInside,
                'entered'         => $enteredToday,
                'exited'          => $exitedToday,
                'expected'        => $expectedToday,
                'expected_apt'    => $expectedApt,
                'expected_walkin' => $expectedWalkin,
                'overdue'         => $overdueToday,
                'site_id'         => $this->siteId,
                'site_name'       => $this->siteName,
            ]
        ];
    }

    /**
     * Get visitors currently inside the facility (occupancy_status = 'Inside')
     */
    public function getOnsite(): array
    {
        $sql = "SELECT 
                    l.id AS log_id,
                    l.check_in_time,
                    l.entered_count,
                    l.exited_count,
                    p.id AS pass_id,
                    p.pass_number,
                    p.pass_type,
                    p.valid_until,
                    v.id AS visitor_id,
                    v.visitor_code,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    u.name AS host_name,
                    g.gate_name,
                    a.appointment_ref,
                    a.id AS appointment_id,
                    a.accompanying_count,
                    a.is_walkin
                FROM gate_logs l
                JOIN gate_passes p ON l.pass_id = p.id
                LEFT JOIN visitors v ON p.visitor_id = v.id
                LEFT JOIN users u ON p.host_user_id = u.id
                LEFT JOIN gates g ON l.gate_id = g.id
                LEFT JOIN appointments a ON p.appointment_id = a.id
                WHERE l.site_id = ? AND l.occupancy_status = 'Inside'
                ORDER BY l.check_in_time DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $now = time();
        $list = [];
        foreach ($rows as $r) {
            $inTime = strtotime($r['check_in_time']);
            $diff = max(0, $now - $inTime);
            $hours = floor($diff / 3600);
            $mins = floor(($diff % 3600) / 60);

            $validUntilTs = !empty($r['valid_until']) ? strtotime($r['valid_until']) : false;
            $overstayMinutes = $validUntilTs !== false && $validUntilTs < $now ? (int)floor(($now - $validUntilTs) / 60) : 0;
            $isOverdue = $validUntilTs !== false && $validUntilTs < $now - (OVERSTAY_GRACE_MIN * 60);
            $isWalkin = (int)($r['is_walkin'] ?? 0) === 1;
            $entered = (int)($r['entered_count'] ?? 1);
            $exited = (int)($r['exited_count'] ?? 0);
            $remaining = max(0, $entered - $exited);
            $expectedCount = !empty($r['appointment_id']) ? max(1, (int)($r['accompanying_count'] ?? 1)) : 1;
            $companions = [];
            if (!empty($r['appointment_id'])) {
                $stmtCompanions = $this->db->prepare('SELECT name, phone FROM appointment_companions WHERE appointment_id = ? ORDER BY id');
                $stmtCompanions->execute([(int)$r['appointment_id']]);
                $companions = $stmtCompanions->fetchAll(PDO::FETCH_ASSOC);
            }

            $list[] = [
                'log_id'     => (int)$r['log_id'],
                'pass_id'    => (int)$r['pass_id'],
                'pass'       => $r['pass_number'],
                'ref'        => $r['appointment_ref'] ?? $r['pass_number'],
                'name'       => $r['visitor_name'] ?? 'Visitor',
                'company'    => $r['visitor_company'] ?? 'Self',
                'type'       => $isWalkin ? 'Walk-in' : 'Appointment',
                'is_walkin'  => $isWalkin ? 1 : 0,
                'host'       => $r['host_name'] ?? 'Host',
                'gate'       => $r['gate_name'] ?? 'Gate 1',
'in'         => format_time($inTime),
                'duration'   => "{$hours}h {$mins}m",
                'is_overdue' => $isOverdue,
                'overstay_minutes' => $isOverdue ? $overstayMinutes : 0,
                'entered_count' => $entered,
                'exited_count' => $exited,
                'remaining' => $remaining,
                'expected_count' => $expectedCount,
                'occupancy_label' => "{$remaining} of {$expectedCount} inside",
                'companions' => $companions,
            ];
        }

        return ['success' => true, 'data' => $list];
    }

    /**
     * Get next expected arrivals today (only Approved visits for today that have not checked in, ordered by time)
     */
    public function getArriving(): array
    {
        $sql = "SELECT 
                    a.id,
                    a.appointment_ref,
                    a.start_time,
                    a.accompanying_count,
                    a.purpose,
                    a.is_walkin,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    u.name AS host_name
                FROM appointments a
                JOIN visitors v ON a.visitor_id = v.id
                JOIN users u ON a.host_user_id = u.id
                WHERE a.site_id = ? 
                  AND a.scheduled_date = CURDATE() 
                  AND a.status = 'Approved'
                ORDER BY a.start_time ASC
                LIMIT 10";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->siteId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $list = [];
        foreach ($rows as $r) {
            $group = (int)$r['accompanying_count'] > 0 ? " (+{$r['accompanying_count']})" : "";
            $isWalkin = (int)($r['is_walkin'] ?? 0) === 1;
            $list[] = [
                'ref'       => $r['appointment_ref'],
                'visitor'   => ($r['visitor_name'] ?? 'Visitor') . $group,
                'company'   => $r['visitor_company'] ?? 'Self',
                'host'      => $r['host_name'] ?? 'Host',
'time'      => format_time($r['start_time'] ?? null),
                'purpose'   => $r['purpose'] ?? 'Meeting',
                'is_walkin' => $isWalkin ? 1 : 0,
                'type'      => $isWalkin ? 'Walk-in' : 'Appointment',
            ];
        }

        return ['success' => true, 'data' => $list];
    }

    /**
     * Get security exceptions logged today from audit_logs
     */
    public function getExceptions(): array
    {
        $sql = "SELECT id, action, record_ref, reason, actor_name, created_at, ratification_due_at, ratified_at
                FROM audit_logs 
                WHERE (DATE(created_at) = CURDATE() AND action IN ('Denied entry', 'Invalid pass', 'Wrong gate', 'Timestamp corrected', 'Overstay alert', 'Exit with missing headcount'))
                   OR (action = 'Emergency override' AND ratification_due_at IS NOT NULL AND ratified_at IS NULL)
                ORDER BY created_at DESC 
                LIMIT 15";
        $stmt = $this->db->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id'     => (int)$r['id'],
                'action' => $r['action'],
                'ref'    => $r['record_ref'],
                'reason' => $r['reason'],
                'actor'  => $r['actor_name'],
'time'   => format_time($r['created_at']),
                'ratification_due_at' => format_datetime($r['ratification_due_at'] ?? null),
                'ratification_status' => !empty($r['ratified_at']) ? 'Ratified' : (empty($r['ratification_due_at']) ? '' : (strtotime((string)$r['ratification_due_at']) < time() ? 'Overdue for ratification' : 'Ratification required')),
            ];
        }

        return ['success' => true, 'data' => $list];
    }

    /**
     * Get gates of type visitor or mixed for the selected site
     */
    public function getGates(): array
    {
        $sql = "SELECT id, gate_name, gate_type 
                FROM gates 
                WHERE site_id = ? 
                  AND gate_type IN ('visitor', 'mixed') 
                  AND is_active = 1 
                ORDER BY gate_name ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->siteId]);
        return ['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
    }


    public function lookup(array $data): array
    {
        $q = trim((string)($data['q'] ?? ($data['query'] ?? '')));
        if ($q === '') {
            return ['success' => false, 'message' => 'Query parameter is required'];
        }

        // Clean query - strip URL scheme or whitespace if full URL/QR was scanned
        if (preg_match('/[?&](?:ref|id|pass)=([^&]+)/i', $q, $m)) {
            $q = urldecode($m[1]);
        }

        $isExact = !empty($data['exact']) || preg_match('/^(GP|APT|WLK)-\d{2}-\d{4,5}$/i', $q);

        // If not an exact code lookup, check if multiple matches exist for disambiguation
        if (!$isExact) {
            $stmtMultiPass = $this->db->prepare("SELECT 
                                                    p.id AS pass_id,
                                                    p.pass_number,
                                                    p.status AS pass_status,
                                                    p.valid_until,
                                                    p.issued_at,
                                                    a.id AS apt_id,
                                                    a.appointment_ref,
                                                    a.scheduled_date,
                                                    a.start_time,
                                                    a.status AS apt_status,
                                                    a.is_walkin,
                                                    a.accompanying_count,
                                                    v.id AS visitor_id,
                                                    v.visitor_code,
                                                    v.name AS visitor_name,
                                                    v.company AS visitor_company,
                                                    v.phone AS visitor_phone,
                                                    u.name AS host_name,
                                                    s.site_name,
                                                    (SELECT 1 FROM gate_logs WHERE pass_id = p.id AND occupancy_status = 'Inside' LIMIT 1) AS is_inside
                                                FROM gate_passes p
                                                LEFT JOIN appointments a ON p.appointment_id = a.id
                                                LEFT JOIN visitors v ON p.visitor_id = v.id
                                                LEFT JOIN users u ON p.host_user_id = u.id
                                                LEFT JOIN sites s ON p.site_id = s.id
                                                WHERE p.pass_number = ? 
                                                   OR p.qr_payload = ? 
                                                   OR a.appointment_ref = ?
                                                   OR v.phone = ?
                                                   OR v.phone LIKE ?
                                                   OR v.name = ?
                                                   OR v.name LIKE ?
                                                ORDER BY 
                                                   is_inside DESC,
                                                   (p.status = 'Active' AND p.valid_until >= NOW()) DESC,
                                                   (p.status = 'Active') DESC,
                                                   p.issued_at DESC,
                                                   p.id DESC
                                                LIMIT 10");
            $stmtMultiPass->execute([$q, $q, $q, $q, "%{$q}%", $q, "%{$q}%"]);
            $multiPasses = $stmtMultiPass->fetchAll(PDO::FETCH_ASSOC);

            // Also check unissued appointments
            $stmtMultiApt = $this->db->prepare("SELECT 
                                                  NULL AS pass_id,
                                                  NULL AS pass_number,
                                                  NULL AS pass_status,
                                                  NULL AS valid_until,
                                                  NULL AS issued_at,
                                                  a.id AS apt_id,
                                                  a.appointment_ref,
                                                  a.scheduled_date,
                                                  a.start_time,
                                                  a.status AS apt_status,
                                                  a.is_walkin,
                                                  a.accompanying_count,
                                                  v.id AS visitor_id,
                                                  v.visitor_code,
                                                  v.name AS visitor_name,
                                                  v.company AS visitor_company,
                                                  v.phone AS visitor_phone,
                                                  u.name AS host_name,
                                                  s.site_name,
                                                  0 AS is_inside
                                              FROM appointments a
                                              JOIN visitors v ON a.visitor_id = v.id
                                              LEFT JOIN users u ON a.host_user_id = u.id
                                              LEFT JOIN sites s ON a.site_id = s.id
                                              WHERE (a.appointment_ref = ? OR v.phone = ? OR v.phone LIKE ? OR v.name = ? OR v.name LIKE ?)
                                                AND NOT EXISTS (SELECT 1 FROM gate_passes WHERE appointment_id = a.id)
                                              ORDER BY a.scheduled_date DESC, a.id DESC
                                              LIMIT 5");
            $stmtMultiApt->execute([$q, $q, "%{$q}%", $q, "%{$q}%"]);
            $multiApts = $stmtMultiApt->fetchAll(PDO::FETCH_ASSOC);

            $allCandidates = array_merge($multiPasses, $multiApts);

            if (count($allCandidates) > 1) {
                $candidates = [];
                $now = time();
                foreach ($allCandidates as $c) {
                    $pNum = $c['pass_number'] ?? '';
                    $aRef = $c['appointment_ref'] ?? '';
                    $key = $pNum ?: ($aRef ?: ($c['visitor_code'] ?? ''));

                    $statusLabel = 'Pending';
                    $statusClass = 'badge bg-light text-dark border';

                    if (!empty($c['is_inside'])) {
                        $statusLabel = 'Inside';
                        $statusClass = 'badge bg-success';
                    } elseif (($c['pass_status'] ?? '') === 'Active') {
                        if (!empty($c['valid_until']) && strtotime($c['valid_until']) < $now) {
                            $statusLabel = 'Expired';
                            $statusClass = 'badge bg-danger-subtle text-danger border border-danger-subtle';
                        } else {
                            $statusLabel = 'Active Pass';
                            $statusClass = 'badge bg-success-subtle text-success border border-success-subtle';
                        }
                    } elseif (($c['pass_status'] ?? '') === 'Used') {
                        $statusLabel = 'Used';
                        $statusClass = 'badge bg-light text-muted border';
                    } elseif (($c['pass_status'] ?? '') === 'Revoked') {
                        $statusLabel = 'Revoked';
                        $statusClass = 'badge bg-danger-subtle text-danger border border-danger-subtle';
                    } elseif (($c['apt_status'] ?? '') === 'Approved') {
                        $statusLabel = 'Approved Visit';
                        $statusClass = 'badge bg-primary-subtle text-primary border border-primary-subtle';
                    } elseif (!empty($c['apt_status'])) {
                        $statusLabel = $c['apt_status'];
                    }

                    $phone = $c['visitor_phone'] ?? '';
                    $maskedPhone = (strlen($phone) > 4) ? substr($phone, 0, 3) . '••••' . substr($phone, -2) : $phone;
                    $isWalkin = (int)($c['is_walkin'] ?? 0) === 1;

                    $candidates[] = [
                        'key'          => $key,
                        'pass_id'      => !empty($c['pass_id']) ? (int)$c['pass_id'] : null,
                        'apt_id'       => !empty($c['apt_id']) ? (int)$c['apt_id'] : null,
                        'name'         => $c['visitor_name'] ?? 'Visitor',
                        'company'      => $c['visitor_company'] ?? 'Self',
                        'phone'        => $maskedPhone,
                        'host'         => $c['host_name'] ?? 'Host',
                        'pass_number'  => $pNum,
                        'apt_ref'      => $aRef,
                        'is_walkin'    => $isWalkin ? 1 : 0,
                        'type'         => $isWalkin ? 'Walk-in' : 'Appointment',
                        'status_label' => $statusLabel,
                        'status_class' => $statusClass,
                        'site'         => $c['site_name'] ?? $this->siteName,
                        'date_info'    => !empty($c['scheduled_date']) ? date('d M Y', strtotime($c['scheduled_date'])) : (!empty($c['issued_at']) ? date('d M Y', strtotime($c['issued_at'])) : ''),
                    ];
                }

                return [
                    'success'    => true,
                    'multiple'   => true,
                    'query'      => $q,
                    'count'      => count($candidates),
                    'candidates' => $candidates
                ];
            }
        }

        $passId = !empty($data['pass_id']) ? (int)$data['pass_id'] : 0;
        $aptId = !empty($data['apt_id']) ? (int)$data['apt_id'] : 0;
        $record = null;

        // Direct lookup by pass ID if specified
        if ($passId > 0) {
            $stmtPass = $this->db->prepare("SELECT 
                                                p.*,
                                                a.id AS apt_id, a.appointment_ref, a.scheduled_date, a.start_time, a.duration, a.purpose, a.destination, a.status AS apt_status, a.site_id AS apt_site_id, a.accompanying_count, a.vehicle_number, a.vehicle_type,
                                                v.id AS visitor_id, v.visitor_code, v.name AS visitor_name, v.company AS visitor_company, v.phone AS visitor_phone, v.email AS visitor_email, v.id_proof_type, v.id_proof_number, v.total_visits, v.last_visit_at,
                                                vc.id AS category_id, vc.category_name, vc.requires_approval, vc.requires_id_proof,
                                                u.name AS host_name, u.email AS host_email,
                                                s.site_name, s.id AS site_id
                                            FROM gate_passes p
                                            LEFT JOIN appointments a ON p.appointment_id = a.id
                                            LEFT JOIN visitors v ON p.visitor_id = v.id
                                            LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                                            LEFT JOIN users u ON p.host_user_id = u.id
                                            LEFT JOIN sites s ON p.site_id = s.id
                                            WHERE p.id = ?
                                            LIMIT 1");
            $stmtPass->execute([$passId]);
            $record = $stmtPass->fetch(PDO::FETCH_ASSOC);
        } elseif ($aptId > 0) {
            $stmtApt = $this->db->prepare("SELECT 
                                              a.id AS apt_id, a.appointment_ref, a.scheduled_date, a.start_time, a.duration, a.purpose, a.destination, a.status AS apt_status, a.site_id AS apt_site_id, a.is_walkin, a.accompanying_count, a.vehicle_number, a.vehicle_type,
                                              v.id AS visitor_id, v.visitor_code, v.name AS visitor_name, v.company AS visitor_company, v.phone AS visitor_phone, v.email AS visitor_email, v.id_proof_type, v.id_proof_number, v.total_visits, v.last_visit_at,
                                              vc.id AS category_id, vc.category_name, vc.requires_approval, vc.requires_id_proof,
                                              u.name AS host_name, u.email AS host_email,
                                              s.site_name, s.id AS site_id,
                                              p.id AS id, p.pass_number, p.qr_payload, p.status AS pass_status, p.valid_until, p.issued_at
                                          FROM appointments a
                                          JOIN visitors v ON a.visitor_id = v.id
                                          LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                                          LEFT JOIN users u ON a.host_user_id = u.id
                                          LEFT JOIN sites s ON a.site_id = s.id
                                          LEFT JOIN gate_passes p ON p.appointment_id = a.id
                                          WHERE a.id = ?
                                          LIMIT 1");
            $stmtApt->execute([$aptId]);
            $record = $stmtApt->fetch(PDO::FETCH_ASSOC);
        }

        // 1. Search Gate Passes table first (prioritizing exact pass matches, inside visitors, and active passes)
        if (!$record) {
            $stmtPass = $this->db->prepare("SELECT 
                                                p.*,
                                                a.id AS apt_id, a.appointment_ref, a.scheduled_date, a.start_time, a.duration, a.purpose, a.destination, a.status AS apt_status, a.site_id AS apt_site_id, a.is_walkin, a.accompanying_count, a.vehicle_number, a.vehicle_type,
                                                v.id AS visitor_id, v.visitor_code, v.name AS visitor_name, v.company AS visitor_company, v.phone AS visitor_phone, v.email AS visitor_email, v.id_proof_type, v.id_proof_number, v.total_visits, v.last_visit_at,
                                                vc.id AS category_id, vc.category_name, vc.requires_approval, vc.requires_id_proof,
                                                u.name AS host_name, u.email AS host_email,
                                                s.site_name, s.id AS site_id
                                            FROM gate_passes p
                                            LEFT JOIN appointments a ON p.appointment_id = a.id
                                            LEFT JOIN visitors v ON p.visitor_id = v.id
                                            LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                                            LEFT JOIN users u ON p.host_user_id = u.id
                                            LEFT JOIN sites s ON p.site_id = s.id
                                            WHERE p.pass_number = ? 
                                               OR p.qr_payload = ? 
                                               OR a.appointment_ref = ?
                                               OR v.visitor_code = ?
                                               OR v.phone = ?
                                               OR v.phone LIKE ?
                                               OR v.name = ?
                                               OR v.name LIKE ?
                                            ORDER BY 
                                               CASE WHEN p.pass_number = ? OR p.qr_payload = ? THEN 1 ELSE 2 END ASC,
                                               CASE 
                                                 WHEN (SELECT 1 FROM gate_logs WHERE pass_id = p.id AND occupancy_status = 'Inside' LIMIT 1) = 1 THEN 1
                                                 WHEN (p.status = 'Active' AND p.valid_until >= NOW()) THEN 2
                                                 WHEN p.status = 'Active' THEN 3
                                                 ELSE 4
                                               END ASC,
                                               p.issued_at DESC,
                                               p.id DESC
                                            LIMIT 1");
            $stmtPass->execute([$q, $q, $q, $q, $q, "%{$q}%", $q, "%{$q}%", $q, $q]);
            $record = $stmtPass->fetch(PDO::FETCH_ASSOC);
        }

        // 2. If not found in passes, search Appointments directly
        if (!$record) {
            $stmtApt = $this->db->prepare("SELECT 
                                              a.id AS apt_id, a.appointment_ref, a.scheduled_date, a.start_time, a.duration, a.purpose, a.destination, a.status AS apt_status, a.site_id AS apt_site_id, a.is_walkin, a.accompanying_count, a.vehicle_number, a.vehicle_type,
                                              v.id AS visitor_id, v.visitor_code, v.name AS visitor_name, v.company AS visitor_company, v.phone AS visitor_phone, v.email AS visitor_email, v.id_proof_type, v.id_proof_number, v.total_visits, v.last_visit_at,
                                              vc.id AS category_id, vc.category_name, vc.requires_approval, vc.requires_id_proof,
                                              u.name AS host_name, u.email AS host_email,
                                              s.site_name, s.id AS site_id,
                                              p.id AS id, p.pass_number, p.qr_payload, p.status AS pass_status, p.valid_until, p.issued_at
                                          FROM appointments a
                                          JOIN visitors v ON a.visitor_id = v.id
                                          LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                                          LEFT JOIN users u ON a.host_user_id = u.id
                                          LEFT JOIN sites s ON a.site_id = s.id
                                          LEFT JOIN gate_passes p ON p.appointment_id = a.id
                                          WHERE a.appointment_ref = ? 
                                             OR v.visitor_code = ?
                                             OR v.phone = ? 
                                             OR v.phone LIKE ?
                                             OR v.name = ?
                                             OR v.name LIKE ?
                                          ORDER BY 
                                             CASE WHEN a.appointment_ref = ? THEN 1 ELSE 2 END ASC,
                                             CASE 
                                               WHEN a.status = 'Checked in' THEN 1
                                               WHEN a.status = 'Approved' THEN 2
                                               WHEN a.status = 'Pending approval' THEN 3
                                               ELSE 4
                                             END ASC,
                                             a.scheduled_date DESC,
                                             a.id DESC
                                          LIMIT 1");
            $stmtApt->execute([$q, $q, $q, "%{$q}%", $q, "%{$q}%", $q]);
            $record = $stmtApt->fetch(PDO::FETCH_ASSOC);
        }

        // 3. Search Watchlist
        $visName = $record['visitor_name'] ?? $q;
        $visPhone = $record['visitor_phone'] ?? $q;
        $stmtWatch = $this->db->prepare("SELECT * FROM watchlist WHERE (person_name = ? OR person_name LIKE ? OR (phone != '' AND phone IS NOT NULL AND phone = ?)) AND status = 'Active' LIMIT 1");
        $stmtWatch->execute([$visName, "%{$visName}%", $visPhone]);
        $watchMatch = $stmtWatch->fetch(PDO::FETCH_ASSOC);

        // If completely not found in passes, appointments, or watchlist
        if (!$record && !$watchMatch) {
            // Log invalid scan into audit_logs and exceptions
            $this->logAudit('Invalid pass', $q, 'Scan/search returned no valid record in database');
            return [
                'success' => false,
                'data'    => null,
                'message' => "No match found for \"{$q}\". Check the number or search by name or phone."
            ];
        }

        $now = time();
        $checks = [];
        $isBlocked = false;
        $blockedReasons = [];
        $isWatch = false;
        $isInside = false;
        $needsIdCapture = false;
        $insideLog = null;

        $name = $record['visitor_name'] ?? ($watchMatch['person_name'] ?? $q);
        $company = $record['visitor_company'] ?? ($watchMatch['company_name'] ?? 'Self');
        $host = $record['host_name'] ?? 'Security Officer';
        $site = $record['site_name'] ?? $this->siteName;
        $recordSiteId = (int)($record['site_id'] ?? ($record['apt_site_id'] ?? $this->siteId));
        $passId = !empty($record['id']) ? (int)$record['id'] : null;
        $passNumber = $record['pass_number'] ?? null;
        $aptRef = $record['appointment_ref'] ?? null;
        $aptStatus = $record['apt_status'] ?? null;
        $expectedCount = !empty($record['apt_id']) ? max(1, (int)($record['accompanying_count'] ?? 1)) : 1;
        $companions = [];
        if (!empty($record['apt_id'])) {
            $stmtCompanions = $this->db->prepare('SELECT name, phone FROM appointment_companions WHERE appointment_id = ? ORDER BY id');
            $stmtCompanions->execute([(int)$record['apt_id']]);
            $companions = $stmtCompanions->fetchAll(PDO::FETCH_ASSOC);
        }
        $passStatus = $record['status'] ?? ($record['pass_status'] ?? null);
        $validUntil = $record['valid_until'] ?? null;

        // Check if visitor is currently marked Inside in gate_logs
        $exitedTime = null;
        if ($passId) {
            $stmtOccupancy = $this->db->prepare("SELECT id, check_in_time, check_out_time, entered_count, exited_count FROM gate_logs WHERE pass_id = ? AND occupancy_status = 'Inside' LIMIT 1");
            $stmtOccupancy->execute([$passId]);
            $insideLog = $stmtOccupancy->fetch(PDO::FETCH_ASSOC);
            if ($insideLog) {
                $isInside = true;
            }
            if (!$isInside) {
                $stmtExited = $this->db->prepare("SELECT check_out_time FROM gate_logs WHERE pass_id = ? AND occupancy_status = 'Exited' ORDER BY check_out_time DESC LIMIT 1");
                $stmtExited->execute([$passId]);
                $exitedTime = $stmtExited->fetchColumn() ?: null;
            }
        }

        // Open vehicle check
        $openVehicle = null;
        $resolvedVehicleNumber = $record['vehicle_number'] ?? null;
        $resolvedVehicleType = $record['vehicle_type'] ?? 'Car';
        $resolvedDriverName = null;
        $vehiclePermitWarning = null;

        try {
            if ($passId || $passNumber) {
                $stmtV = $this->db->prepare("SELECT vl.id, vl.parking_area_id, vl.parking_bay, pa.area_name, v.registration_number, v.vehicle_type, v.driver_name, v.permit_status
                    FROM vehicle_logs vl
                    JOIN vehicles v ON vl.vehicle_id = v.id
                    LEFT JOIN parking_areas pa ON vl.parking_area_id = pa.id
                    WHERE ((? > 0 AND vl.pass_id = ?) OR (? != '' AND vl.linked_ref = ?))
                      AND vl.exit_time IS NULL
                    ORDER BY vl.id DESC LIMIT 1");
                $stmtV->execute([$passId ?: 0, $passId ?: 0, $passNumber ?: '', $passNumber ?: '']);
                $openVehicle = $stmtV->fetch(PDO::FETCH_ASSOC);
                if ($openVehicle) {
                    $resolvedVehicleNumber = $openVehicle['registration_number'] ?: $resolvedVehicleNumber;
                    $resolvedVehicleType = $openVehicle['vehicle_type'] ?: $resolvedVehicleType;
                    $resolvedDriverName = $openVehicle['driver_name'] ?: null;
                }
            }

            if ($resolvedVehicleNumber) {
                $stmtP = $this->db->prepare("SELECT permit_status FROM vehicles WHERE registration_number = ? LIMIT 1");
                $stmtP->execute([$resolvedVehicleNumber]);
                $pStatus = $stmtP->fetchColumn();
                if ($pStatus && in_array($pStatus, ['Expired', 'Blocked'], true)) {
                    $vehiclePermitWarning = "Vehicle permit {$pStatus}.";
                }
            }
        } catch (Throwable $ve) {
            error_log("GateApi::lookup vehicle lookup warning: " . $ve->getMessage());
        }

        // ==========================================
        // 1. CHECKLIST: APPROVAL
        // ==========================================
        if ($aptStatus === 'Approved' || $aptStatus === 'Checked in') {
            $checks[] = ['ok', 'Approval verified (' . ($aptRef ? "Ref: {$aptRef}" : 'Approved') . ')'];
        } elseif (in_array($aptStatus, ['No-show', 'Expired', 'Completed'], true)) {
            $isBlocked = true;
            $blockedReasons[] = "Visit was marked {$aptStatus}.";
            $checks[] = ['bad', "Visit was marked {$aptStatus}."];
        } elseif ($aptStatus === 'Pending approval' || $aptStatus === 'Info requested') {
            $isBlocked = true;
            $blockedReasons[] = "Approval is pending ({$aptStatus}). Entry not permitted.";
            $checks[] = ['bad', "Approval pending: {$aptStatus} - entry not permitted"];
        } elseif ($aptStatus === 'Rejected' || $aptStatus === 'Cancelled') {
            $isBlocked = true;
            $blockedReasons[] = "Appointment was {$aptStatus}.";
            $checks[] = ['bad', "Appointment status: {$aptStatus}"];
        } elseif (!$record) {
            $isBlocked = true;
            $blockedReasons[] = 'No appointment or gate pass on file.';
            $checks[] = ['bad', 'No scheduled visit found'];
        } else {
            $isBlocked = true;
            $statusReason = $aptStatus ? "Unexpected visit status: {$aptStatus}." : 'Visit status could not be verified.';
            $blockedReasons[] = $statusReason;
            $checks[] = ['bad', $statusReason];
        }

        // ==========================================
        // 2. CHECKLIST: PASS STATUS & VALIDITY
        // ==========================================
        if ($isInside) {
$inTime = !empty($insideLog['check_in_time']) ? format_time($insideLog['check_in_time']) : 'earlier';
            $checks[] = ['ok', "Pass {$passNumber} currently active (Checked in at {$inTime})"];
        } elseif ($passNumber) {
            if ($passStatus === 'Revoked') {
                $isBlocked = true;
                $blockedReasons[] = "Gate pass {$passNumber} has been revoked.";
                $checks[] = ['bad', "Pass {$passNumber} is Revoked"];
            } elseif ($passStatus === 'Used' || $exitedTime) {
                $isBlocked = true;
                $usedMessage = 'This pass was already used (exited at ' . ($exitedTime ? format_time($exitedTime) : 'unknown time') . '). A new pass is needed to re-enter.';
                $blockedReasons[] = $usedMessage;
                $checks[] = ['bad', $usedMessage];
            } elseif ($passStatus === 'Expired' || ($validUntil && strtotime($validUntil) < $now)) {
                $isBlocked = true;
$timeStr = $validUntil ? format_time($validUntil) . ', ' . format_date($validUntil, '—', 'd M') : 'past';
                $blockedReasons[] = "Gate pass {$passNumber} expired at {$timeStr}.";
                $checks[] = ['bad', "Pass {$passNumber} expired at {$timeStr}"];
            } elseif ($passStatus === 'Active') {
$validStr = $validUntil ? format_time($validUntil) : 'end of day';
                $checks[] = ['ok', "Pass {$passNumber} Active & valid until {$validStr}"];
            } else {
                $isBlocked = true;
                $blockedReasons[] = "Pass status is {$passStatus}.";
                $checks[] = ['bad', "Pass status: {$passStatus}"];
            }
        } else {
            $isBlocked = true;
            $blockedReasons[] = 'No gate pass issued yet. Please generate pass from appointment.';
            $checks[] = ['bad', 'No gate pass issued for this appointment'];
        }

        if (!empty($record['scheduled_date'])) {
            $scheduledDate = date('Y-m-d', strtotime($record['scheduled_date']));
            if ($scheduledDate !== date('Y-m-d')) {
                $scheduledDisplay = date('d M Y', strtotime($record['scheduled_date']));
                $scheduleReason = "Pass is for {$scheduledDisplay}, not today.";
                $isBlocked = true;
                $blockedReasons[] = $scheduleReason;
                $checks[] = ['bad', $scheduleReason];
            } elseif (!empty($record['start_time'])) {
                $startTs = strtotime($scheduledDate . ' ' . $record['start_time']);
                if ($startTs !== false && time() < $startTs - (EARLY_ENTRY_GRACE_MIN * 60)) {
                    $startDisplay = date('H:i', $startTs);
                    $scheduleReason = "Too early. Visit starts at {$startDisplay}.";
                    $isBlocked = true;
                    $blockedReasons[] = $scheduleReason;
                    $checks[] = ['bad', $scheduleReason];
                }
            }
        }

        // ==========================================
        // 3. CHECKLIST: SITE LOCATION
        // ==========================================
        if ($recordSiteId === $this->siteId) {
            $checks[] = ['ok', "Site location verified ({$this->siteName})"];
        } else {
            $isBlocked = true;
            $passSiteName = $record['site_name'] ?? 'Other Site';
            $blockedReasons[] = "Pass is registered for {$passSiteName}, but gate is at {$this->siteName}.";
            $checks[] = ['bad', "Wrong site: registered for {$passSiteName} (Current: {$this->siteName})"];
        }

        // ==========================================
        // 4. CHECKLIST: ID VERIFICATION & STATUS
        // ==========================================
        $requiresId = (int)($record['requires_id_proof'] ?? 1);
        $idNumber = trim((string)($record['id_proof_number'] ?? ''));
        $idType = trim((string)($record['id_proof_type'] ?? ''));
        $hasId = ($idNumber !== '' && $idNumber !== '—');

        if ($hasId) {
            $masked = (strlen($idNumber) > 4) ? str_repeat('•', max(0, strlen($idNumber) - 4)) . substr($idNumber, -4) : $idNumber;
            $checks[] = ['ok', "ID on file: " . ($idType ?: 'Identity Document') . " ({$masked})"];
        } else {
            if ($requiresId) {
                $isBlocked = true;
                $needsIdCapture = true;
                $catName = $record['category_name'] ?? 'Visitor';
                $blockedReasons[] = "ID proof required for {$catName} but is missing on file.";
                $checks[] = ['bad', "ID proof required for {$catName} (missing on file)"];
            } else {
                $checks[] = ['ok', "ID document optional for " . ($record['category_name'] ?? 'Visitor')];
            }
        }

        // ==========================================
        // 5. CHECKLIST: WATCHLIST MATCH
        // ==========================================
        if ($watchMatch) {
            $action = $watchMatch['action_to_take'] ?? 'Warn only';
            if ($action === 'Deny entry') {
                $isBlocked = true;
                $blockedReasons[] = "SECURITY ALERT: Match on watchlist with DENY ENTRY ({$watchMatch['reason']}).";
                $checks[] = ['bad', "WATCHLIST DENY ENTRY: {$watchMatch['reason']}"];
            } else {
                $isWatch = true;
                $checks[] = ['warn', "WATCHLIST WARNING: {$watchMatch['reason']} (Security caution)"];
            }
        } else {
            $checks[] = ['ok', 'Watchlist clear (no security restrictions)'];
        }

        // Determine final overall state:
        // 'inside': visitor is inside -> show "Record exit"
        // 'blocked': critical checklist failure -> show reason, entry blocked
        // 'watch': supervisor warning -> caution prompt
        // 'ready': all checks pass -> show "Record entry"
        if ($isInside) {
            $state = 'inside';
            $why = 'Visitor is currently inside. Entry is disabled to prevent duplicate check-in.';
        } elseif ($isBlocked) {
            $state = 'blocked';
            $why = implode(' ', $blockedReasons);
        } elseif ($isWatch) {
            $state = 'watch';
            $why = "Watchlist Notice: {$watchMatch['reason']} (Action: {$watchMatch['action_to_take']})";
        } else {
            $state = 'ready';
            $why = '';
        }

        return [
            'success' => true,
            'data'    => [
                'name'             => $name,
                'co'               => $company,
                'host'             => $host,
                'site'             => $site,
                'state'            => $state,
                'why'              => $why,
                'checks'           => $checks,
                'is_walkin'        => (int)($record['is_walkin'] ?? 0),
                'type'             => ((int)($record['is_walkin'] ?? 0) === 1) ? 'Walk-in' : 'Appointment',
                'pass_id'          => $passId,
                'pass_number'      => $passNumber,
                'expected_count'   => $expectedCount,
                'companions'       => $companions,
                'log_id'           => !empty($insideLog['id']) ? (int)$insideLog['id'] : null,
                'entered_count'    => (int)($insideLog['entered_count'] ?? 0),
                'exited_count'     => (int)($insideLog['exited_count'] ?? 0),
                'apt_id'           => $record['apt_id'] ?? null,
                'apt_ref'          => $aptRef,
                'visitor_id'       => $record['visitor_id'] ?? null,
                'visitor_code'     => $record['visitor_code'] ?? null,
                'has_id'           => $hasId,
                'needs_id_capture' => $needsIdCapture,
                'id_type'          => $idType,
                'id_number'        => $idNumber,
                'vehicle_number'         => $resolvedVehicleNumber,
                'vehicle_type'           => $resolvedVehicleType,
                'driver_name'            => $resolvedDriverName,
                'has_open_vehicle'       => !empty($openVehicle),
                'vehicle_permit_warning' => $vehiclePermitWarning,
                'parking_areas'          => parking_availability($this->db, $this->siteId),
                'parking_area_id'        => !empty($openVehicle['parking_area_id']) ? (int)$openVehicle['parking_area_id'] : null,
                'parking_area_name'      => $openVehicle['area_name'] ?? null,
                'parking_bay'            => $openVehicle['parking_bay'] ?? null,
            ]
        ];
    }

    /**
     * Save visitor ID proof details when required and missing
     */
    public function saveVisitorId(array $data): array
    {
        $visitorId = (int)($data['visitor_id'] ?? 0);
        $idType = trim((string)($data['id_type'] ?? ''));
        $idNumber = trim((string)($data['id_number'] ?? ''));

        if ($visitorId <= 0 || $idType === '' || $idNumber === '') {
            return ['success' => false, 'message' => 'Visitor ID, document type and document number are required'];
        }

        $stmt = $this->db->prepare("UPDATE visitors SET id_proof_type = ?, id_proof_number = ? WHERE id = ?");
        $stmt->execute([$idType, $idNumber, $visitorId]);

        $this->logAudit('ID proof captured', "VIS-{$visitorId}", "Identity document captured at gate: {$idType} ({$idNumber})");

        return [
            'success' => true,
            'message' => 'Identification document saved successfully',
            'data'    => ['id_type' => $idType, 'id_number' => $idNumber]
        ];
    }

    /**
     * Record visitor entry (check-in)
     * - Check-in: insert a gate_logs row (pass_id, site_id, gate_id, check_in_time, check_in_guard_id, occupancy_status Inside)
     * - set appointments.status = Checked in
     * - increment visitors.total_visits and set last_visit_at
     * - Block if already Inside
     */
    public function recordEntry(array $data): array
    {
        $override = !empty($data['emergency_override']);
        $overrideReason = trim((string)($data['reason'] ?? ''));
        if ($override && (!in_array((string)($this->actor['role'] ?? ''), ['super_admin', 'org_admin'], true) || $overrideReason === '')) {
            return ['success' => false, 'message' => 'Emergency override requires an organization administrator and a reason.'];
        }
        $passId = !empty($data['pass_id']) ? (int)$data['pass_id'] : null;
        $passNumber = trim((string)($data['pass_number'] ?? ($data['query'] ?? '')));
        $gateId = (int)($data['gate_id'] ?? 1);
        $guardId = (int)($this->actor['id'] ?? 1);

        // Resolve pass ID if only pass number or appointment ref provided
        if (!$passId && $passNumber !== '') {
            $stmtP = $this->db->prepare("SELECT id FROM gate_passes WHERE pass_number = ? OR qr_payload = ? LIMIT 1");
            $stmtP->execute([$passNumber, $passNumber]);
            $passId = $stmtP->fetchColumn() ?: null;
        }

        if (!$passId) {
            $this->logAudit('Invalid pass', $passNumber ?: 'UNKNOWN', 'Entry attempted without valid pass');
            return ['success' => false, 'message' => 'A valid issued gate pass is required to record entry'];
        }

        $this->db->beginTransaction();
        try {
            // Fetch complete pass & appointment & visitor record with row lock
            $stmt = $this->db->prepare("SELECT p.*, a.id AS apt_id, a.status AS apt_status, a.site_id AS apt_site_id, a.host_user_id, a.appointment_ref, a.is_walkin, a.scheduled_date, a.start_time, a.accompanying_count, a.vehicle_number AS apt_vehicle_number, a.vehicle_type AS apt_vehicle_type, v.id AS vis_id, v.name AS vis_name, v.phone AS vis_phone, v.category_id, vc.requires_id_proof, v.id_proof_number
                                        FROM gate_passes p
                                        LEFT JOIN appointments a ON p.appointment_id = a.id
                                        LEFT JOIN visitors v ON p.visitor_id = v.id
                                        LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                                        WHERE p.id = ? LIMIT 1 FOR UPDATE");
            $stmt->execute([$passId]);
            $passRec = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$passRec) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Pass record not found'];
            }

            // BLOCK 1: Check if already Inside with lock
            $stmtDup = $this->db->prepare("SELECT id FROM gate_logs WHERE pass_id = ? AND occupancy_status = 'Inside' LIMIT 1 FOR UPDATE");
            $stmtDup->execute([$passId]);
            if ($stmtDup->fetch()) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Visitor is already marked as Inside. Duplicate check-in is blocked.'];
            }

            $stmtExited = $this->db->prepare("SELECT check_out_time FROM gate_logs WHERE pass_id = ? AND occupancy_status = 'Exited' ORDER BY check_out_time DESC LIMIT 1 FOR UPDATE");
            $stmtExited->execute([$passId]);
            $usedAt = $stmtExited->fetchColumn() ?: null;
            if ($passRec['status'] === 'Used' || $usedAt) {
                $message = 'This pass was already used (exited at ' . ($usedAt ? format_time($usedAt) : 'unknown time') . '). A new pass is needed to re-enter.';
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], 'Re-entry attempt on used pass');
                return ['success' => false, 'message' => $message];
            }

            // BLOCK 2: Pass must be Active
            if ($passRec['status'] !== 'Active' && !$override) {
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], "Pass is {$passRec['status']}");
                return ['success' => false, 'message' => "Pass is not active (Status: {$passRec['status']})"];
            }

            $expectedCount = !empty($passRec['apt_id']) ? max(1, (int)($passRec['accompanying_count'] ?? 1)) : 1;
            $headcount = array_key_exists('headcount', $data) && $data['headcount'] !== '' ? (int)$data['headcount'] : $expectedCount;
            if ($headcount < 1) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'At least one person must be entering.'];
            }
            if ($headcount > $expectedCount && (!in_array((string)($this->actor['role'] ?? ''), ['org_admin', 'super_admin'], true) || trim((string)($data['headcount_override_reason'] ?? $data['reason'] ?? '')) === '')) {
                $this->db->rollBack();
                return ['success' => false, 'message' => "Group size on this pass is {$expectedCount}. Ask reception to update the visit."];
            }
            $entryReason = "Checked in at Gate {$gateId} by {$this->actor['name']}; headcount {$headcount} of {$expectedCount}";
            if ($headcount > $expectedCount) $entryReason .= '; headcount override: ' . trim((string)($data['headcount_override_reason'] ?? $data['reason']));

            // BLOCK 3: Within validity
            if (strtotime($passRec['valid_until']) < time()) {
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], 'Pass has expired');
                return ['success' => false, 'message' => 'Pass has expired. Entry denied.'];
            }

            // BLOCK 3A: Visit date and early-arrival grace period
            if (!$override && !empty($passRec['scheduled_date'])) {
                $scheduledDate = date('Y-m-d', strtotime($passRec['scheduled_date']));
                if ($scheduledDate !== date('Y-m-d')) {
                    $scheduledDisplay = date('d M Y', strtotime($passRec['scheduled_date']));
                    $message = "Pass is for {$scheduledDisplay}, not today.";
                    $this->db->rollBack();
                    $this->logAudit('Denied entry', $passRec['pass_number'], $message);
                    return ['success' => false, 'message' => $message];
                }
                if (!empty($passRec['start_time'])) {
                    $startTs = strtotime($scheduledDate . ' ' . $passRec['start_time']);
                    if ($startTs !== false && time() < $startTs - (EARLY_ENTRY_GRACE_MIN * 60)) {
                        $message = 'Too early. Visit starts at ' . date('H:i', $startTs) . '.';
                        $this->db->rollBack();
                        $this->logAudit('Denied entry', $passRec['pass_number'], $message);
                        return ['success' => false, 'message' => $message];
                    }
                }
            }

            // BLOCK 4: Correct site
            if ((int)$passRec['site_id'] !== $this->siteId) {
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], "Wrong site: pass site {$passRec['site_id']}, gate site {$this->siteId}");
                return ['success' => false, 'message' => 'Pass is valid for a different site. Wrong gate entry blocked.'];
            }

            // BLOCK 5: Status rules transition check
            if (!empty($passRec['apt_id'])) {
                $transCheck = validate_status_transition($passRec['apt_status'] ?? '', 'Checked in', 'gate');
                if (!$transCheck['valid'] && !$override) {
                    $this->db->rollBack();
                    $this->logAudit('Denied entry', $passRec['pass_number'], $transCheck['message']);
                    return ['success' => false, 'message' => $transCheck['message']];
                }
            }

            // BLOCK 6: Watchlist check
            $stmtW = $this->db->prepare("SELECT * FROM watchlist WHERE (LOWER(TRIM(person_name)) = LOWER(TRIM(?)) OR (phone = ? AND phone != '')) AND status = 'Active' LIMIT 1");
            $stmtW->execute([$passRec['vis_name'], $passRec['vis_phone'] ?? '']);
            $wMatch = $stmtW->fetch(PDO::FETCH_ASSOC);
            if ($wMatch && strcasecmp(trim((string)($wMatch['action_to_take'] ?? '')), 'deny entry') === 0) {
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], "Watchlist match: Deny entry - {$wMatch['reason']}");
                return ['success' => false, 'message' => "SECURITY ALERT: Visitor is listed on the security watchlist with DENY ENTRY ({$wMatch['reason']}). Entry is strictly blocked."];
            }

            // BLOCK 7: ID proof check
            if (!empty($passRec['requires_id_proof']) && (empty($passRec['id_proof_number']) || $passRec['id_proof_number'] === '—')) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Identification document is mandatory for this visitor category. Please capture ID details before check-in.'];
            }

            // Vehicle capture & parking logic
            $noVehicle = !empty($data['no_vehicle']);
            $inVehNum = array_key_exists('vehicle_number', $data) ? trim((string)$data['vehicle_number']) : null;
            $inVehType = array_key_exists('vehicle_type', $data) ? trim((string)$data['vehicle_type']) : null;
            $inDriverName = array_key_exists('driver_name', $data) ? trim((string)$data['driver_name']) : null;
            $parkingAreaId = !empty($data['parking_area_id']) ? (int)$data['parking_area_id'] : null;
            $parkingBay = trim((string)($data['parking_bay'] ?? ''));
            $parkingOverride = trim((string)($data['parking_override_reason'] ?? ''));

            // If not sent, default to appointment's vehicle_number / vehicle_type
            if ($inVehNum === null && !$noVehicle) {
                $inVehNum = $passRec['apt_vehicle_number'] ?? '';
                $inVehType = $passRec['apt_vehicle_type'] ?? '';
            }

            // If parking area selected, verify capacity
            if ($parkingAreaId && !$noVehicle && $inVehNum !== '') {
                $paStmt = $this->db->prepare("SELECT pa.area_name, pa.capacity,
                        (SELECT COUNT(*) FROM vehicle_logs vl WHERE vl.parking_area_id = pa.id AND vl.exit_time IS NULL) AS used
                    FROM parking_areas pa WHERE pa.id = ? AND pa.site_id = ? AND pa.is_active = 1");
                $paStmt->execute([$parkingAreaId, $this->siteId]);
                $paRow = $paStmt->fetch(PDO::FETCH_ASSOC);
                if ($paRow && (int)$paRow['capacity'] > 0 && (int)$paRow['used'] >= (int)$paRow['capacity']) {
                    $canOverrideParking = in_array((string)($this->actor['role'] ?? ''), ['stores', 'org_admin', 'super_admin'], true);
                    if ($canOverrideParking && $parkingOverride !== '') {
                        $this->logAudit('Parking capacity override', $passRec['pass_number'], "Parked in full area '{$paRow['area_name']}' ({$paRow['used']}/{$paRow['capacity']}) with override: {$parkingOverride}");
                    } else {
                        $this->db->rollBack();
                        return ['success' => false, 'message' => 'Parking area is full.'];
                    }
                }
            }

            $vehicleLog = vehicle_log_enter($this->db, [
                'site_id'                 => $this->siteId,
                'gate_id'                 => $gateId,
                'guard_user_id'           => $guardId,
                'pass_id'                 => $passId,
                'pass_number'             => $passRec['pass_number'],
                'vehicle_number'          => $inVehNum,
                'vehicle_type'            => $inVehType,
                'driver_name'             => $inDriverName,
                'parking_area_id'         => $parkingAreaId,
                'parking_bay'             => $parkingBay,
                'parking_override_reason' => $parkingOverride,
                'no_vehicle'              => $noVehicle
            ]);

            if (!empty($vehicleLog['blocked'])) {
                $this->db->rollBack();
                $this->logAudit('Denied entry', $passRec['pass_number'], $vehicleLog['message']);
                return ['success' => false, 'message' => $vehicleLog['message']];
            }

            // Save confirmed vehicle back on appointment, only if it was empty
            if (!empty($vehicleLog['vehicle_number']) && !empty($passRec['apt_id'])) {
                if (empty($passRec['apt_vehicle_number']) || trim((string)$passRec['apt_vehicle_number']) === '') {
                    $aptVehUp = $this->db->prepare("UPDATE appointments SET vehicle_number = ?, vehicle_type = ?, updated_at = NOW() WHERE id = ?");
                    $aptVehUp->execute([$vehicleLog['vehicle_number'], $vehicleLog['vehicle_type'], (int)$passRec['apt_id']]);
                }
            }

            if (!empty($vehicleLog['vehicle_number'])) {
                $entryReason .= '; Vehicle: ' . $vehicleLog['vehicle_number'] . ' (' . $vehicleLog['vehicle_type'] . ')';
                if (!empty($vehicleLog['warning'])) {
                    $entryReason .= ' [' . $vehicleLog['warning'] . ']';
                }
            }

            // All checks passed! Proceed with check-in transaction:
            // 1. Insert gate_logs
            $stmtLog = $this->db->prepare("INSERT INTO gate_logs 
                (pass_id, site_id, gate_id, check_in_time, check_in_guard_id, occupancy_status, entered_count, exited_count)
                VALUES (?, ?, ?, NOW(), ?, 'Inside', ?, 0)");
            $stmtLog->execute([$passId, $this->siteId, $gateId, $guardId, $headcount]);
            $logId = (int)$this->db->lastInsertId();

            // 2. Set appointments.status = 'Checked in'
            if (!empty($passRec['apt_id'])) {
                $stmtApt = $this->db->prepare("UPDATE appointments SET status = 'Checked in', updated_at = NOW() WHERE id = ?");
                $stmtApt->execute([$passRec['apt_id']]);
            }

            // Count one visit per check-in event; group size does not multiply total_visits.
            if (!empty($passRec['vis_id'])) {
                $stmtVis = $this->db->prepare("UPDATE visitors SET total_visits = COALESCE(total_visits, 0) + 1, last_visit_at = NOW() WHERE id = ?");
                $stmtVis->execute([$passRec['vis_id']]);
            }

            // 4. Audit log
            if ($override) $this->writeOverrideApprovalHistory($passRec, trim($overrideReason . '; ' . $entryReason));
            else $this->logAudit('Entry recorded', $passRec['pass_number'], $entryReason);

            if (!empty($vehicleLog['warning'])) {
                $this->logAudit('Vehicle permit flagged', $passRec['pass_number'], $vehicleLog['warning']);
            }

            $this->db->commit();

            if (!empty($passRec['host_user_id'])) notify((int)$passRec['host_user_id'], 'Visitor checked in', $passRec['vis_name'] . ($headcount > 1 ? ' +' . ($headcount - 1) : '') . ' checked in at Gate ' . $gateId . ' (' . $passRec['pass_number'] . '); headcount ' . $headcount . ' of ' . $expectedCount . '.', page_url('passes', 'list', ['ref' => $passRec['pass_number']]));

            $successMsg = "Entry recorded successfully for {$passRec['vis_name']} ({$passRec['pass_number']})";
            if (!empty($vehicleLog['warning'])) {
                $successMsg .= '. Warning: ' . $vehicleLog['warning'];
            }

            return [
                'success' => true,
                'message' => $successMsg,
                'data'    => [
                    'log_id'          => $logId,
                    'pass_id'         => $passId,
                    'pass_number'     => $passRec['pass_number'],
                    'entered_count'   => $headcount,
                    'expected_count'  => $expectedCount,
                    'vehicle_number'  => $vehicleLog['vehicle_number'] ?? null,
                    'vehicle_warning' => $vehicleLog['warning'] ?? null
                ]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("GateApi::recordEntry error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Check-in failed: ' . $e->getMessage()];
        }
    }

    private function writeOverrideApprovalHistory(array $pass, string $reason): void
    {
        $entityType = !empty($pass['apt_id']) ? 'appointments' : 'gate_passes';
        $entityId = (int)($pass['apt_id'] ?: $pass['id']);
        $ref = (string)($pass['appointment_ref'] ?: $pass['pass_number']);
        $stmt = $this->db->prepare('SELECT * FROM approvals WHERE entity_type = ? AND entity_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([$entityType, $entityId]);
        $approval = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$approval) {
            $requesterId = 0;
            if ($entityType === 'appointments') { $requester = $this->db->prepare('SELECT created_by FROM appointments WHERE id = ?'); $requester->execute([$entityId]); $requesterId = (int)($requester->fetchColumn() ?: 0); }
            $code = 'OVR-' . date('y') . '-' . str_pad((string)$entityId, 6, '0', STR_PAD_LEFT);
            $requestType = $entityType === 'appointments' && (int)($pass['is_walkin'] ?? 0) === 1 ? 'Walk-in' : 'Visitor';
            $insert = $this->db->prepare("INSERT INTO approvals (approval_code,request_type,entity_type,entity_id,requester_user_id,approver_user_id,assigned_to_user_id,site_id,subject,status,is_override,ratification_due_at,override_reason) VALUES (?,?,?,?,?,?,?,?,?,'Approved',1,DATE_ADD(NOW(),INTERVAL 24 HOUR),?)");
            $insert->execute([$code,$requestType,$entityType,$entityId,$requesterId ?: null,$this->actor['id'] ?? null,$this->actor['id'] ?? null,(int)$pass['site_id'],'Emergency override for '.$ref,$reason]);
            $approvalId = (int)$this->db->lastInsertId(); $levelNo = 1;
        } elseif ($approval) {
            $approvalId = (int)$approval['id']; $levelNo = (int)$approval['level_no'];
            $this->db->prepare("UPDATE approvals SET status='Approved',comments=?,action_taken_at=NOW(),is_override=1,ratification_due_at=DATE_ADD(NOW(),INTERVAL 24 HOUR),override_reason=? WHERE id=?")->execute([$reason,$reason,$approvalId]);
        } else { return; }
        $history = $this->db->prepare("INSERT INTO approval_history (approval_id,entity_type,entity_id,entity_ref,level_no,actor_id,actor_name,action,comment) VALUES (?,?,?,?,?,?,?,'Emergency override',?)");
        $history->execute([$approvalId,$entityType,$entityId,$ref,$levelNo,$this->actor['id'] ?? null,$this->actor['name'] ?? 'Security', $reason]);
        $audit = $this->db->prepare("INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason,ip_address,user_agent,ratification_due_at) VALUES (?,?,?,'Emergency override',?,?,?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR))");
        $audit->execute([$this->actor['id'] ?? null,$this->actor['name'] ?? 'Security',$this->actor['role'] ?? 'security',$ref,$reason,$_SERVER['REMOTE_ADDR'] ?? null,$_SERVER['HTTP_USER_AGENT'] ?? null]);
    }

    /**
     * Add late-arriving members to a group that is already Inside.
     */
    public function addHeadcount(array $data): array
    {
        $logId = (int)($data['log_id'] ?? 0);
        $passId = (int)($data['pass_id'] ?? 0);
        $add = (int)($data['headcount'] ?? 0);
        if ($add < 1) return ['success' => false, 'message' => 'People arriving must be at least 1.'];
        $this->db->beginTransaction();
        try {
            $sql = "SELECT l.*, p.pass_number, a.accompanying_count FROM gate_logs l JOIN gate_passes p ON l.pass_id=p.id LEFT JOIN appointments a ON p.appointment_id=a.id WHERE l.occupancy_status='Inside' AND " . ($logId > 0 ? 'l.id=?' : 'l.pass_id=?') . ' LIMIT 1 FOR UPDATE';
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$logId > 0 ? $logId : $passId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['occupancy_status'] !== 'Inside') {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'The visit is not currently inside.'];
            }
            $expected = max(1, (int)($row['accompanying_count'] ?? 1));
            $entered = (int)$row['entered_count'] + $add;
            if ($entered > $expected) {
                $this->db->rollBack();
                return ['success' => false, 'message' => "Group size on this pass is {$expected}. Ask reception to update the visit."];
            }
            $up = $this->db->prepare("UPDATE gate_logs SET entered_count=? WHERE id=? AND occupancy_status='Inside'");
            $up->execute([$entered, (int)$row['id']]);
            $this->logAudit('Headcount increased', $row['pass_number'], "Added {$add} people; headcount {$entered} of {$expected}.");
            $this->db->commit();
            return ['success' => true, 'message' => 'Late arrivals added to the visit.', 'data' => ['entered_count' => $entered, 'exited_count' => (int)$row['exited_count'], 'remaining' => $entered - (int)$row['exited_count']]];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('GateApi::addHeadcount error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Could not update the group headcount.'];
        }
    }

    /**
     * Record visitor exit (check-out)
     * - Check-out: only if Inside
     * - Update the same gate_logs row (check_out_time, guard, gate, Exited)
     * - set appointments.status = Checked out
     * - gate_passes.status = Used
     */
    public function recordExit(array $data): array
    {
        $passId = !empty($data['pass_id']) ? (int)$data['pass_id'] : null;
        $passNumber = trim((string)($data['pass_number'] ?? ($data['pass_num'] ?? ($data['query'] ?? ''))));
        $logId = !empty($data['log_id']) ? (int)$data['log_id'] : null;
        $gateId = (int)($data['gate_id'] ?? 1);
        $guardId = (int)($this->actor['id'] ?? 1);

        // Resolve pass ID if only pass number was provided
        if (!$passId && $passNumber !== '') {
            $stmtP = $this->db->prepare("SELECT id FROM gate_passes WHERE pass_number = ? OR qr_payload = ? LIMIT 1");
            $stmtP->execute([$passNumber, $passNumber]);
            $passId = $stmtP->fetchColumn() ?: null;
        }

        $this->db->beginTransaction();
        try {
            // Locate active Inside log with lock
            if ($logId) {
                $stmtLog = $this->db->prepare("SELECT l.*, p.pass_number, p.appointment_id, v.name AS vis_name 
                                               FROM gate_logs l 
                                               JOIN gate_passes p ON l.pass_id = p.id 
                                               LEFT JOIN visitors v ON p.visitor_id = v.id
                                               WHERE l.id = ? AND l.occupancy_status = 'Inside' LIMIT 1 FOR UPDATE");
                $stmtLog->execute([$logId]);
            } elseif ($passId) {
                $stmtLog = $this->db->prepare("SELECT l.*, p.pass_number, p.appointment_id, v.name AS vis_name 
                                               FROM gate_logs l 
                                               JOIN gate_passes p ON l.pass_id = p.id 
                                               LEFT JOIN visitors v ON p.visitor_id = v.id
                                               WHERE l.pass_id = ? AND l.occupancy_status = 'Inside' 
                                               ORDER BY l.check_in_time DESC LIMIT 1 FOR UPDATE");
                $stmtLog->execute([$passId]);
            } else {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Pass number or log identifier is required for exit'];
            }

            $logRow = $stmtLog->fetch(PDO::FETCH_ASSOC);

            // Check-out: ONLY ALLOWED IF INSIDE
            if (!$logRow) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Check-out only allowed if Checked in. Visitor is not currently marked as inside.'];
            }

            // Re-check occupancy after locking the row.
            if (($logRow['occupancy_status'] ?? '') !== 'Inside') {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'This visit is no longer marked as inside.'];
            }
            $resolvedPassId = (int)$logRow['pass_id'];
            $resolvedLogId = (int)$logRow['id'];
            $aptId = !empty($logRow['appointment_id']) ? (int)$logRow['appointment_id'] : null;
            $pNum = $logRow['pass_number'];
            $vName = $logRow['vis_name'] ?? 'Visitor';
            $entered = max(1, (int)($logRow['entered_count'] ?? 1));
            $exited = (int)($logRow['exited_count'] ?? 0);
            $remaining = max(0, $entered - $exited);
            $forceClose = !empty($data['force_close']);
            $forceReason = trim((string)($data['reason'] ?? ''));
            $allowedForceRoles = ['security', 'org_admin', 'super_admin'];
            if ($forceClose && (!in_array((string)($this->actor['role'] ?? ''), $allowedForceRoles, true) || $forceReason === '')) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'Closing with missing people requires an authorized role and a reason.'];
            }
            $headcount = array_key_exists('headcount', $data) && $data['headcount'] !== '' ? (int)$data['headcount'] : $remaining;
            if (($forceClose && ($headcount < 0 || $headcount > $remaining)) || (!$forceClose && ($headcount < 1 || $headcount > $remaining))) {
                $this->db->rollBack();
                $minLeaving = $forceClose ? 0 : 1;
                return ['success' => false, 'message' => "People leaving must be between {$minLeaving} and {$remaining}."];
            }
            $newExited = $exited + $headcount;
            $missing = max(0, $remaining - $headcount);
            if ($forceClose && $missing === 0) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'At least one person must be unaccounted for to use Close with missing people.'];
            }
            $partial = !$forceClose && $newExited < $entered;

            // Validate status transition only when the visit is fully closed.
            if (!$partial && $aptId) {
                $stmtAptCur = $this->db->prepare("SELECT status FROM appointments WHERE id = ? FOR UPDATE");
                $stmtAptCur->execute([$aptId]);
                $currentAptStatus = $stmtAptCur->fetchColumn() ?: '';
                $transCheck = validate_status_transition($currentAptStatus, 'Checked out', 'gate');
                if (!$transCheck['valid']) {
                    $this->db->rollBack();
                    return ['success' => false, 'message' => $transCheck['message']];
                }
            }

            if ($partial) {
                $stmtPartial = $this->db->prepare("UPDATE gate_logs SET exited_count = ?, updated_at = NOW() WHERE id = ? AND occupancy_status = 'Inside'");
                $stmtPartial->execute([$newExited, $resolvedLogId]);
                $stillInside = $entered - $newExited;
                $this->logAudit('Partial exit', $pNum, "Partial exit: {$newExited} of {$entered} left, {$stillInside} still inside");
                $this->db->commit();
                return ['success' => true, 'message' => "Partial exit recorded; {$stillInside} still inside.", 'data' => ['log_id' => $resolvedLogId, 'pass_id' => $resolvedPassId, 'pass_number' => $pNum, 'partial' => true, 'remaining' => $stillInside]];
            }

            // 1. Update the same gate_logs row (check_out_time, guard, gate, Exited)
            $closeCount = $forceClose ? $entered : $newExited;
            $stmtOut = $this->db->prepare("UPDATE gate_logs 
                SET exited_count = ?, check_out_time = NOW(), check_out_guard_id = ?, check_out_gate_id = ?, occupancy_status = 'Exited'
                WHERE id = ? AND occupancy_status = 'Inside'");
            $stmtOut->execute([$closeCount, $guardId, $gateId, $resolvedLogId]);

            // 2. set appointments.status = Checked out
            if ($aptId) {
                $stmtApt = $this->db->prepare("UPDATE appointments SET status = 'Checked out', updated_at = NOW() WHERE id = ?");
                $stmtApt->execute([$aptId]);
            }

            // 3. gate_passes.status = Used
            $stmtPassUp = $this->db->prepare("UPDATE gate_passes SET status = 'Used' WHERE id = ?");
            $stmtPassUp->execute([$resolvedPassId]);

            // 4. Audit log
            if ($forceClose && $missing > 0) $this->logAudit('Exit with missing headcount', $pNum, "{$forceReason}; missing count: {$missing}");
            else $this->logAudit('Exit recorded', $pNum, "Checked out at Gate {$gateId} by {$this->actor['name']}");

            // 5. Close vehicle log if any open log is linked to this pass
            $vehicleExit = vehicle_log_exit($this->db, [
                'pass_id'       => $resolvedPassId,
                'pass_number'   => $pNum,
                'gate_id'       => $gateId,
                'guard_user_id' => $guardId
            ]);
            if (!empty($vehicleExit['vehicle_closed'])) {
                $this->logAudit('Vehicle exit', $pNum, "Vehicle {$vehicleExit['vehicle_number']} exited at Gate {$gateId}");
            }

            $this->db->commit();

            return [
                'success' => true,
                'message' => "Exit recorded – visit closed for {$vName} ({$pNum})",
                'data'    => [
                    'log_id'         => $resolvedLogId,
                    'pass_id'        => $resolvedPassId,
                    'pass_number'    => $pNum,
                    'partial'        => false,
                    'remaining'      => 0,
                    'vehicle_closed' => (bool)($vehicleExit['vehicle_closed'] ?? false),
                    'vehicle_number' => $vehicleExit['vehicle_number'] ?? null
                ]
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            error_log("GateApi::recordExit error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Check-out failed: ' . $e->getMessage()];
        }
    }

    /**
     * Record security exception into audit_logs
     */
    public function recordException(array $data): array
    {
        $type = trim((string)($data['type'] ?? ''));
        $person = trim((string)($data['person'] ?? ''));
        $reason = trim((string)($data['reason'] ?? ''));

        if ($type === '' || $reason === '') {
            return ['success' => false, 'message' => 'Type and reason are required'];
        }

        $logId = $this->logAudit($type, $person ?: 'GATE-EXCEPTION', $reason);

        return [
            'success' => true,
            'message' => 'Exception recorded in system audit log',
            'data'    => ['id' => $logId]
        ];
    }

    /**
     * Helper to write directly to immutable audit_logs
     */
    private function logAudit(string $action, string $ref, string $reason): int
    {
        $actorId = (int)($this->actor['id'] ?? 1);
        $actorName = $this->actor['name'] ?? 'Security Guard';
        $actorRole = $this->actor['role'] ?? 'security';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        $stmt = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address) 
                                    VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$actorId, $actorName, $actorRole, $action, $ref, $reason, $ip]);
        return (int)$this->db->lastInsertId();
    }
}

// Instantiate and handle request (supporting direct execution or router)
$api = new GateApi(get_db());
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '') || defined('API_ROUTER')) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true) ?: [];
    $data = $_POST ?: $json ?: $_GET;
    $action = $data['action'] ?? 'stats';
    echo json_encode($api->handle($action, $data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

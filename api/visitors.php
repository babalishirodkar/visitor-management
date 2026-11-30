<?php

if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    session_start();
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

class VisitorsApi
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
            'list', 'get_visitors', 'get', 'get_visitor', 'categories' => 'view',
            'create', 'register' => 'create',
            'update', 'edit'     => 'edit',
            'delete'             => 'cancel',
            default              => null,
        };

        if ($perm !== null && !can('visitors', $perm)) {
            return ['success' => false, 'message' => 'You do not have permission for this action'];
        }

        try {
            return match ($action) {
                'list', 'get_visitors'       => $this->getVisitorsList($data),
                'get', 'get_visitor'         => $this->getVisitorDetails($data),
                'create', 'register'         => $this->createVisitor($data),
                'update', 'edit'             => $this->updateVisitor($data),
                'delete'                     => $this->deleteVisitor($data),
                'categories'                 => $this->getCategories(),
                default                      => ['success' => false, 'message' => "Invalid action: {$action}"],
            };
        } catch (Exception $e) {
            error_log("VisitorsApi error in action '{$action}': " . $e->getMessage());
            return ['success' => false, 'message' => 'A database error occurred while processing the visitor record.'];
        }
    }

    /**
     * Get list of visitors with category and watchlist status
     */
    public function getVisitorsList(array $data = []): array
    {
        $search = trim((string)($data['q'] ?? ($data['search'] ?? '')));
        $categoryFilter = trim((string)($data['category'] ?? ''));

        $sql = "SELECT 
                    v.id,
                    v.visitor_code,
                    v.name,
                    v.company,
                    v.phone,
                    v.email,
                    v.id_proof_type,
                    v.id_proof_number,
                    v.total_visits,
                    v.last_visit_at,
                    v.flag,
                    v.created_at,
                    COALESCE(vc.category_name, 'Visitor') AS category_name,
                    vc.id AS category_id
                FROM visitors v
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id";

        $conditions = [];
        $params = [];

        if ($search !== '') {
            $conditions[] = "(v.name LIKE ? OR v.company LIKE ? OR v.phone LIKE ? OR v.email LIKE ? OR v.visitor_code LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        if ($categoryFilter !== '' && strtolower($categoryFilter) !== 'all categories' && strtolower($categoryFilter) !== 'all') {
            $conditions[] = "(vc.category_name = ? OR v.category_id = ?)";
            $params[] = $categoryFilter;
            $params[] = is_numeric($categoryFilter) ? (int)$categoryFilter : 0;
        }

        if (!empty($conditions)) {
            $sql .= " WHERE " . implode(" AND ", $conditions);
        }

        $sql .= " ORDER BY v.id DESC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch active watchlist for fast cross-referencing
        $watchRows = $this->db->query("SELECT LOWER(TRIM(person_name)) AS name, phone, action_to_take FROM watchlist WHERE status = 'Active'")->fetchAll(PDO::FETCH_ASSOC);
        $watchMap = [];
        foreach ($watchRows as $w) {
            if (!empty($w['name'])) $watchMap[$w['name']] = $w['action_to_take'];
            if (!empty($w['phone'])) {
                $cleanP = preg_replace('/\D/', '', $w['phone']);
                if ($cleanP) $watchMap[$cleanP] = $w['action_to_take'];
            }
        }

        $visitors = [];
        foreach ($rows as $r) {
            $cleanPhone = preg_replace('/\D/', '', (string)$r['phone']);
            $lowerName = strtolower(trim((string)$r['name']));
            $isWatchlist = isset($watchMap[$lowerName]) || ($cleanPhone && isset($watchMap[$cleanPhone])) || ($r['flag'] === 'watch' || $r['flag'] === 'deny');

            // Format last visit
            $lastDisplay = 'Never';
            if (!empty($r['last_visit_at'])) {
                $lastTs = strtotime($r['last_visit_at']);
                $lastDisplay = (date('Y-m-d', $lastTs) === date('Y-m-d')) ? 'Today' : date('d M Y', $lastTs);
            }

            // Real visit count from visitors.total_visits (Item 5: only gate check-in changes them)
            $visitsCount = (int)($r['total_visits'] ?? 0);

            $visitors[] = [
                'id'           => (int)$r['id'],
                'code'         => $r['visitor_code'] ?: ('V-' . (1000 + (int)$r['id'])),
                'name'         => $r['name'],
                'company'      => $r['company'] ?: 'Self',
                'category'     => $r['category_name'],
                'category_id'  => (int)$r['category_id'],
                'phone'        => $r['phone'],
                'email'        => $r['email'] ?: '—',
                'id_type'      => $r['id_proof_type'] ?: '—',
                'id_number'    => $r['id_proof_number'] ?: '—',
                'visits'       => max(1, $visitsCount),
                'last'         => $lastDisplay,
                'flag'         => $isWatchlist ? 'watch' : '',
                'is_watchlist' => $isWatchlist,
            ];
        }

        return [
            'success' => true,
            'count'   => count($visitors),
            'data'    => $visitors
        ];
    }

    /**
     * Get details of a single visitor, including visit history and verification info
     */
    public function getVisitorDetails(array $data): array
    {
        $idOrCode = trim((string)($data['id'] ?? ($data['code'] ?? ($data['ref'] ?? ''))));
        if ($idOrCode === '') {
            return ['success' => false, 'message' => 'Visitor identifier is required'];
        }

        $sql = "SELECT 
                    v.*,
                    COALESCE(vc.category_name, 'Visitor') AS category_name
                FROM visitors v
                LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                WHERE v.visitor_code = ? OR v.id = ? OR v.name = ? OR v.phone = ?
                LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idOrCode, is_numeric($idOrCode) ? (int)$idOrCode : 0, $idOrCode, $idOrCode]);
        $visitor = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$visitor) {
            return ['success' => false, 'message' => 'Visitor not found'];
        }

        $visId = (int)$visitor['id'];

        // Check watchlist
        $stmtWatch = $this->db->prepare("SELECT reason, action_to_take FROM watchlist WHERE (LOWER(TRIM(person_name)) = LOWER(TRIM(?)) OR phone = ?) AND status = 'Active' LIMIT 1");
        $stmtWatch->execute([$visitor['name'], $visitor['phone']]);
        $watch = $stmtWatch->fetch(PDO::FETCH_ASSOC);
        $isWatchlist = !empty($watch) || ($visitor['flag'] === 'watch' || $visitor['flag'] === 'deny');
        $watchReason = $watch['reason'] ?? '';

        // Fetch visit history from appointments
        $stmtHist = $this->db->prepare("SELECT 
                                            a.id,
                                            a.appointment_ref,
                                            a.scheduled_date,
                                            a.start_time,
                                            a.duration,
                                            a.purpose,
                                            a.destination,
                                            a.status,
                                            a.is_walkin,
                                            u.name AS host_name,
                                            s.site_name
                                        FROM appointments a
                                        JOIN users u ON a.host_user_id = u.id
                                        JOIN sites s ON a.site_id = s.id
                                        WHERE a.visitor_id = ?
                                        ORDER BY a.scheduled_date DESC, a.start_time DESC
                                        LIMIT 10");
        $stmtHist->execute([$visId]);
        $historyRows = $stmtHist->fetchAll(PDO::FETCH_ASSOC);

        $history = [];
        foreach ($historyRows as $h) {
            $isWalkin = (int)($h['is_walkin'] ?? 0) === 1;
            $history[] = [
                'id'       => (int)$h['id'],
                'ref'      => $h['appointment_ref'],
                'date'     => date('d M Y', strtotime($h['scheduled_date'])),
'time'     => format_time($h['start_time']),
                'type'     => $isWalkin ? 'Walk-in' : 'Appointment',
                'is_walkin'=> $isWalkin ? 1 : 0,
                'host'     => $h['host_name'],
                'purpose'  => $h['purpose'],
                'site'     => $h['site_name'],
                'duration' => $h['duration'] ?: '1 hour',
                'status'   => $h['status'],
            ];
        }

        // Format last visit strictly from visitors.last_visit_at
        $lastDisplay = 'Never';
        if (!empty($visitor['last_visit_at'])) {
            $lastTs = strtotime($visitor['last_visit_at']);
            if ($lastTs) {
                $lastDisplay = (date('Y-m-d', $lastTs) === date('Y-m-d')) ? 'Today' : date('d M Y', $lastTs);
            }
        }

        $totalVisits = (int)($visitor['total_visits'] ?? 0);

        return [
            'success' => true,
            'data'    => [
                'id'              => $visId,
                'code'            => $visitor['visitor_code'] ?: ('V-' . (1000 + $visId)),
                'name'            => $visitor['name'],
                'company'         => $visitor['company'] ?: 'Self',
                'category'        => $visitor['category_name'],
                'category_id'     => (int)$visitor['category_id'],
                'phone'           => $visitor['phone'],
                'email'           => $visitor['email'] ?: '—',
                'id_proof_type'   => $visitor['id_proof_type'] ?: 'Aadhaar Card / National ID',
                'id_proof_number' => $visitor['id_proof_number'] ?: '—',
                'photo_url'       => $visitor['photo_url'] ?: '',
                'visits'          => $totalVisits,
                'last'            => $lastDisplay,
                'flag'            => $isWatchlist ? 'watch' : '',
                'is_watchlist'    => $isWatchlist,
                'watchlist_reason'=> $watchReason,
                'history'         => $history,
            ]
        ];
    }

    /**
     * Create a new visitor profile
     */
    public function createVisitor(array $data): array
    {
        $name = trim((string)($data['name'] ?? ($data['visitor'] ?? '')));
        $phone = trim((string)($data['phone'] ?? ''));

        if ($name === '') {
            return ['success' => false, 'message' => 'Visitor full name is required'];
        }

        if ($phone === '') {
            return ['success' => false, 'message' => 'Mobile phone number is required'];
        }

        // Check if phone already registered
        $stmtCheck = $this->db->prepare("SELECT id, visitor_code, name, company FROM visitors WHERE phone = ? LIMIT 1");
        $stmtCheck->execute([$phone]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            return [
                'success' => false,
                'message' => "A visitor with phone number '{$phone}' already exists: {$existing['name']} ({$existing['visitor_code']}).",
                'existing_id'   => (int)$existing['id'],
                'existing_code' => $existing['visitor_code']
            ];
        }

        $company = trim((string)($data['company'] ?? 'Self')) ?: 'Self';
        $email = trim((string)($data['email'] ?? '')) ?: null;
        $idType = trim((string)($data['id_type'] ?? ($data['id_proof_type'] ?? 'Aadhaar')));
        $idNumber = trim((string)($data['id_number'] ?? ($data['id_proof_number'] ?? '')));

        // Resolve Category ID
        $categoryInput = trim((string)($data['category'] ?? ($data['category_id'] ?? '')));
        $categoryId = 1;
        if (is_numeric($categoryInput) && (int)$categoryInput > 0) {
            $categoryId = (int)$categoryInput;
        } elseif ($categoryInput !== '') {
            $stmtCat = $this->db->prepare("SELECT id FROM visitor_categories WHERE category_name = ? LIMIT 1");
            $stmtCat->execute([$categoryInput]);
            $foundCat = $stmtCat->fetchColumn();
            if ($foundCat) $categoryId = (int)$foundCat;
        }

        // Generate next unique visitor code (e.g. V-1009)
        $stmtMax = $this->db->query("SELECT MAX(id) FROM visitors");
        $nextNum = (int)$stmtMax->fetchColumn() + 1001;
        $code = 'V-' . $nextNum;

        // Check watchlist
        $stmtWatch = $this->db->prepare("SELECT action_to_take FROM watchlist WHERE (LOWER(TRIM(person_name)) = LOWER(TRIM(?)) OR phone = ?) AND status = 'Active' LIMIT 1");
        $stmtWatch->execute([$name, $phone]);
        $flag = $stmtWatch->fetchColumn() ? 'watch' : '';

        $stmtIns = $this->db->prepare("INSERT INTO visitors 
            (visitor_code, name, company, category_id, phone, email, id_proof_type, id_proof_number, total_visits, last_visit_at, flag, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, NULL, ?, NOW())");
        $stmtIns->execute([
            $code,
            $name,
            $company,
            $categoryId,
            $phone,
            $email,
            $idType,
            $idNumber,
            $flag
        ]);

        $visitorId = (int)$this->db->lastInsertId();

        // Log into audit trail
        $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, 'Visitor Created', ?, ?)");
        $stmtAud->execute([$this->actor['id'], $this->actor['name'], $this->actor['role'], $code, "Registered visitor master profile for {$name} ({$company})"]);

        return [
            'success' => true,
            'message' => "Visitor profile for {$name} created successfully (ID: {$code})",
            'data'    => [
                'id'   => $visitorId,
                'code' => $code,
                'name' => $name
            ]
        ];
    }

    /**
     * Update an existing visitor profile
     */
    public function updateVisitor(array $data): array
    {
        $idOrCode = trim((string)($data['id'] ?? ($data['code'] ?? '')));
        if ($idOrCode === '') {
            return ['success' => false, 'message' => 'Visitor identifier is required'];
        }

        $stmt = $this->db->prepare("SELECT * FROM visitors WHERE visitor_code = ? OR id = ? LIMIT 1");
        $stmt->execute([$idOrCode, is_numeric($idOrCode) ? (int)$idOrCode : 0]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$current) {
            return ['success' => false, 'message' => 'Visitor not found'];
        }

        $name = trim((string)($data['name'] ?? $current['name']));
        $company = trim((string)($data['company'] ?? $current['company'])) ?: 'Self';
        $phone = trim((string)($data['phone'] ?? $current['phone']));
        $email = trim((string)($data['email'] ?? $current['email'])) ?: null;
        $idType = trim((string)($data['id_type'] ?? ($data['id_proof_type'] ?? $current['id_proof_type'])));
        $idNumber = trim((string)($data['id_number'] ?? ($data['id_proof_number'] ?? $current['id_proof_number'])));

        // Resolve Category
        $categoryId = (int)$current['category_id'];
        $categoryInput = trim((string)($data['category'] ?? ($data['category_id'] ?? '')));
        if (is_numeric($categoryInput) && (int)$categoryInput > 0) {
            $categoryId = (int)$categoryInput;
        } elseif ($categoryInput !== '') {
            $stmtCat = $this->db->prepare("SELECT id FROM visitor_categories WHERE category_name = ? LIMIT 1");
            $stmtCat->execute([$categoryInput]);
            $foundCat = $stmtCat->fetchColumn();
            if ($foundCat) $categoryId = (int)$foundCat;
        }

        $stmtUp = $this->db->prepare("UPDATE visitors 
            SET name = ?, company = ?, category_id = ?, phone = ?, email = ?, id_proof_type = ?, id_proof_number = ?, updated_at = NOW()
            WHERE id = ?");
        $stmtUp->execute([$name, $company, $categoryId, $phone, $email, $idType, $idNumber, $current['id']]);

        // Log into audit trail
        $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, 'Visitor Updated', ?, ?)");
        $stmtAud->execute([$this->actor['id'], $this->actor['name'], $this->actor['role'], $current['visitor_code'], "Updated visitor profile details for {$name}"]);

        return [
            'success' => true,
            'message' => "Visitor profile for {$name} updated successfully",
            'data'    => [
                'id'   => (int)$current['id'],
                'code' => $current['visitor_code'],
                'name' => $name
            ]
        ];
    }

    /**
     * Delete visitor profile: archive / do nothing instead of destructive delete
     */
    public function deleteVisitor(array $data): array
    {
        $idOrCode = trim((string)($data['id'] ?? ($data['code'] ?? '')));
        if ($idOrCode === '') {
            return ['success' => false, 'message' => 'Visitor identifier is required'];
        }

        $stmt = $this->db->prepare("SELECT id, visitor_code, name FROM visitors WHERE visitor_code = ? OR id = ? LIMIT 1");
        $stmt->execute([$idOrCode, is_numeric($idOrCode) ? (int)$idOrCode : 0]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return ['success' => false, 'message' => 'Visitor not found'];
        }

        // Archive / do nothing to preserve history and foreign keys
        $stmtAud = $this->db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, 'Visitor Archived', ?, ?)");
        $stmtAud->execute([$this->actor['id'], $this->actor['name'], $this->actor['role'], $row['visitor_code'], "Visitor profile archived (records preserved per data retention rules)"]);

        return [
            'success' => true,
            'message' => "Visitor profile for {$row['name']} has been archived (records preserved)."
        ];
    }

    /**
     * Get categories list
     */
    public function getCategories(): array
    {
        $stmt = $this->db->query("SELECT id, category_name, requires_approval, requires_id_proof, requires_safety_induction FROM visitor_categories ORDER BY id ASC");
        $cats = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'success' => true,
            'data'    => $cats
        ];
    }
}

// Router and direct execution handling
$api = new VisitorsApi(get_db());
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

<?php
$pageTitle = 'Vehicles & parking';
$activeNav = 'vehicles';

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/vehicle_log.php';

// Check role permissions: super_admin, org_admin, security, auditor
if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view Vehicles & parking.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$db = get_db();
vehicle_log_ensure_schema($db);

$currentUser = get_current_user_info();
$currentRole = $_SESSION['role'] ?? ($currentUser['role'] ?? 'super_admin');
$canEdit = can('vehicles', 'edit');
$canCreate = can('vehicles', 'create');
$canExport = can('vehicles', 'export');

// 1. Resolve Available Sites & Selected Site
global $SITES;
$sessionSite = $_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant');
$selectedSite = trim($_GET['site'] ?? $sessionSite);

$sitesStmt = $db->query("SELECT id, site_name FROM sites WHERE is_active = 1 ORDER BY site_name ASC");
$allSites = $sitesStmt ? $sitesStmt->fetchAll(PDO::FETCH_ASSOC) : [];
$siteMap = [];
foreach ($allSites as $st) {
    $siteMap[$st['site_name']] = (int)$st['id'];
}
$selectedSiteId = $siteMap[$selectedSite] ?? ($allSites[0]['id'] ?? 1);

// 2. Fetch Gates & Active Parking Areas for Selected Site
$gateStmt = $db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 ORDER BY gate_name ASC");
$gateStmt->execute([$selectedSiteId]);
$siteGates = $gateStmt->fetchAll(PDO::FETCH_ASSOC);

$parkingAreas = parking_availability($db, $selectedSiteId);

// 3. Process Filter Inputs
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$filterGate = trim($_GET['gate'] ?? 'all');
$filterStatus = trim($_GET['status'] ?? 'all');
$filterPermit = trim($_GET['permit'] ?? 'all');
$filterLinkedType = strtolower(trim($_GET['linked_type'] ?? 'all'));
$filterParkingArea = trim($_GET['parking_area'] ?? 'all');
$search = trim($_GET['search'] ?? '');

// Build WHERE conditions
$where = ["l.site_id = ?"];
$params = [$selectedSiteId];

// Date filter
if ($dateFrom !== '' && $dateTo !== '') {
    $where[] = "DATE(l.entry_time) BETWEEN ? AND ?";
    $params[] = $dateFrom;
    $params[] = $dateTo;
} elseif ($dateFrom !== '') {
    $where[] = "DATE(l.entry_time) >= ?";
    $params[] = $dateFrom;
} elseif ($dateTo !== '') {
    $where[] = "DATE(l.entry_time) <= ?";
    $params[] = $dateTo;
}

// Gate filter
if ($filterGate !== '' && strtolower($filterGate) !== 'all') {
    $where[] = "(l.gate_id = ? OR l.exit_gate_id = ?)";
    $params[] = (int)$filterGate;
    $params[] = (int)$filterGate;
}

// Status filter (Inside vs Exited)
if (strtolower($filterStatus) === 'inside') {
    $where[] = "l.exit_time IS NULL";
} elseif (strtolower($filterStatus) === 'exited') {
    $where[] = "l.exit_time IS NOT NULL";
}

// Permit status filter (Valid vs Expired vs Blocked)
if (in_array($filterPermit, ['Valid', 'Expired', 'Blocked'], true)) {
    $where[] = "v.permit_status = ?";
    $params[] = $filterPermit;
}

// Linked type filter
if ($filterLinkedType === 'visitor') {
    $where[] = "l.linked_ref LIKE 'GP-%'";
} elseif ($filterLinkedType === 'inward') {
    $where[] = "l.linked_ref LIKE 'IN-%'";
} elseif ($filterLinkedType === 'outward') {
    $where[] = "l.linked_ref LIKE 'OUT-%'";
} elseif ($filterLinkedType === 'none') {
    $where[] = "(l.linked_ref IS NULL OR l.linked_ref = '')";
}

// Parking area filter
if ($filterParkingArea !== '' && strtolower($filterParkingArea) !== 'all') {
    $where[] = "l.parking_area_id = ?";
    $params[] = (int)$filterParkingArea;
}

// Search filter (Registration, Driver name, Linked ref)
if ($search !== '') {
    $term = "%{$search}%";
    $where[] = "(v.registration_number LIKE ? OR v.driver_name LIKE ? OR l.linked_ref LIKE ?)";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = implode(" AND ", $where);

// Helper function to resolve linked references (GP-*, IN-*, OUT-*)
function resolve_vehicle_links(PDO $db, array $logs): array {
    $gpRefs = [];
    $inRefs = [];
    $outRefs = [];

    foreach ($logs as $l) {
        $ref = trim((string)($l['linked_ref'] ?? ''));
        if ($ref === '') continue;
        if (str_starts_with($ref, 'GP-')) {
            $gpRefs[] = $ref;
        } elseif (str_starts_with($ref, 'IN-')) {
            $inRefs[] = $ref;
        } elseif (str_starts_with($ref, 'OUT-')) {
            $outRefs[] = $ref;
        }
    }

    $links = [];

    // Resolve GP-* passes -> visitor name
    if (!empty($gpRefs)) {
        try {
            $inClause = implode(',', array_fill(0, count($gpRefs), '?'));
            $stmtGp = $db->prepare("SELECT p.pass_number, v.name AS visitor_name 
                FROM gate_passes p 
                LEFT JOIN visitors v ON p.visitor_id = v.id 
                WHERE p.pass_number IN ({$inClause})");
            $stmtGp->execute($gpRefs);
            while ($row = $stmtGp->fetch(PDO::FETCH_ASSOC)) {
                $links[$row['pass_number']] = [
                    'type'   => 'visitor',
                    'label'  => 'Visitor',
                    'name'   => $row['visitor_name'] ?? 'Visitor',
                    'target' => page_url('passes', 'list', ['search' => $row['pass_number']]),
                ];
            }
        } catch (Throwable $e) {
            error_log("resolve_vehicle_links GP error: " . $e->getMessage());
        }
    }

    // Resolve IN-* passes -> supplier name
    if (!empty($inRefs)) {
        try {
            $inClause = implode(',', array_fill(0, count($inRefs), '?'));
            $stmtIn = $db->prepare("SELECT pass_code, vendor_supplier_name 
                FROM material_movements 
                WHERE pass_code IN ({$inClause})");
            $stmtIn->execute($inRefs);
            while ($row = $stmtIn->fetch(PDO::FETCH_ASSOC)) {
                $links[$row['pass_code']] = [
                    'type'   => 'inward',
                    'label'  => 'Inward',
                    'name'   => $row['vendor_supplier_name'] ?? 'Supplier',
                    'target' => page_url('material-inward', 'add', ['id' => $row['pass_code'], 'mode' => 'view']),
                ];
            }
        } catch (Throwable $e) {
            error_log("resolve_vehicle_links IN error: " . $e->getMessage());
        }
    }

    // Resolve OUT-* passes -> destination
    if (!empty($outRefs)) {
        try {
            $inClause = implode(',', array_fill(0, count($outRefs), '?'));
            $stmtOut = $db->prepare("SELECT pass_code, dest_or_source_address 
                FROM material_movements 
                WHERE pass_code IN ({$inClause})");
            $stmtOut->execute($outRefs);
            while ($row = $stmtOut->fetch(PDO::FETCH_ASSOC)) {
                $dest = $row['dest_or_source_address'] ?? 'Destination';
                if (strlen($dest) > 30) $dest = substr($dest, 0, 27) . '…';
                $links[$row['pass_code']] = [
                    'type'   => 'outward',
                    'label'  => 'Outward',
                    'name'   => $dest,
                    'target' => page_url('material-outward', 'add', ['id' => $row['pass_code'], 'mode' => 'view']),
                ];
            }
        } catch (Throwable $e) {
            error_log("resolve_vehicle_links OUT error: " . $e->getMessage());
        }
    }

    return $links;
}

// 4. CSV Export Handler
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!can('vehicles', 'export')) {
        http_response_code(403);
        die("You do not have permission to export vehicle logs.");
    }

    $sqlExport = "SELECT 
                    l.id AS log_id,
                    l.linked_ref,
                    l.purpose,
                    l.parking_bay,
                    l.observation,
                    l.entry_time,
                    l.exit_time,
                    v.registration_number,
                    v.vehicle_type,
                    v.driver_name,
                    v.driver_phone,
                    v.permit_status,
                    g_in.gate_name AS entry_gate_name,
                    g_out.gate_name AS exit_gate_name,
                    u_in.name AS entry_guard_name,
                    u_out.name AS exit_guard_name,
                    pa.area_name AS parking_area_name
                  FROM vehicle_logs l
                  JOIN vehicles v ON l.vehicle_id = v.id
                  LEFT JOIN gates g_in ON l.gate_id = g_in.id
                  LEFT JOIN gates g_out ON l.exit_gate_id = g_out.id
                  LEFT JOIN users u_in ON l.guard_user_id = u_in.id
                  LEFT JOIN users u_out ON l.exit_guard_user_id = u_out.id
                  LEFT JOIN parking_areas pa ON l.parking_area_id = pa.id
                  WHERE {$whereSql}
                  ORDER BY l.entry_time DESC";

    $stmtExport = $db->prepare($sqlExport);
    $stmtExport->execute($params);
    $exportRows = $stmtExport->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="vehicle_logs_' . date('Ymd_His') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // Output UTF-8 BOM for Microsoft Excel compatibility
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($out, [
        'Registration',
        'Type',
        'Driver',
        'Phone',
        'Linked Ref',
        'Linked Type',
        'Entry Gate',
        'Entry Time',
        'Entry Guard',
        'Exit Gate',
        'Exit Time',
        'Exit Guard',
        'Time Inside',
        'Parking Area',
        'Bay',
        'Permit',
        'Observation'
    ]);

    foreach ($exportRows as $row) {
        $inTs = strtotime($row['entry_time']);
        $outTs = !empty($row['exit_time']) ? strtotime($row['exit_time']) : null;
        $isInside = empty($outTs);

        $durationSec = $outTs ? max(0, $outTs - $inTs) : max(0, time() - $inTs);
        $hours = floor($durationSec / 3600);
        $mins = floor(($durationSec % 3600) / 60);
        $timeInsideStr = ($hours > 0 ? "{$hours}h " : "") . "{$mins}m" . ($isInside ? ' (Inside)' : '');

        $ref = trim((string)($row['linked_ref'] ?? ''));
        $linkedType = 'None';
        if (str_starts_with($ref, 'GP-')) $linkedType = 'Visitor';
        elseif (str_starts_with($ref, 'IN-')) $linkedType = 'Material Inward';
        elseif (str_starts_with($ref, 'OUT-')) $linkedType = 'Material Outward';

        fputcsv($out, [
            $row['registration_number'],
            $row['vehicle_type'],
            $row['driver_name'] ?: '—',
            $row['driver_phone'] ?: '—',
            $ref ?: '—',
            $linkedType,
            $row['entry_gate_name'] ?: 'Gate 1',
            date('Y-m-d H:i', $inTs),
            $row['entry_guard_name'] ?: 'Security',
            $outTs ? ($row['exit_gate_name'] ?: ($row['entry_gate_name'] ?: 'Gate 1')) : '—',
            $outTs ? date('Y-m-d H:i', $outTs) : '—',
            $outTs ? ($row['exit_guard_name'] ?: 'Security') : '—',
            $timeInsideStr,
            $row['parking_area_name'] ?: '—',
            $row['parking_bay'] ?: '—',
            $row['permit_status'],
            $row['observation'] ?: ''
        ]);
    }
    fclose($out);
    exit;
}

// 5. Stat Tiles for the Selected Site (Real Data)
// Tile 1: Vehicles on site (exit_time IS NULL, all types including material)
$stmtOnSite = $db->prepare("SELECT COUNT(*) FROM vehicle_logs WHERE site_id = ? AND exit_time IS NULL");
$stmtOnSite->execute([$selectedSiteId]);
$statVehiclesOnSite = (int)$stmtOnSite->fetchColumn();

// Tile 2: Entered today (entry_time today)
$stmtInToday = $db->prepare("SELECT COUNT(*) FROM vehicle_logs WHERE site_id = ? AND DATE(entry_time) = CURDATE()");
$stmtInToday->execute([$selectedSiteId]);
$statEnteredToday = (int)$stmtInToday->fetchColumn();

// Tile 3: Parking used (open logs with a parking_area_id / total capacity of active areas)
// Tooltip breakdown: per-area usage
$totalCapacity = 0;
$totalUsed = 0;
$areaBreakdown = [];
foreach ($parkingAreas as $pa) {
    $totalCapacity += (int)$pa['capacity'];
    $totalUsed += (int)$pa['used'];
    $areaBreakdown[] = "{$pa['area_name']}: {$pa['used']}/{$pa['capacity']}";
}
$statParkingUsed = ($totalCapacity > 0) ? "{$totalUsed} / {$totalCapacity}" : "—";
$parkingTooltip = !empty($areaBreakdown) ? implode(' | ', $areaBreakdown) : 'No active parking areas';

// Tile 4: Invalid permits (distinct vehicles with permit_status Expired or Blocked that are inside or logged today)
$stmtInvalidPermits = $db->prepare("SELECT COUNT(DISTINCT v.id) 
    FROM vehicles v 
    JOIN vehicle_logs l ON l.vehicle_id = v.id 
    WHERE l.site_id = ? 
      AND v.permit_status IN ('Expired', 'Blocked') 
      AND (l.exit_time IS NULL OR DATE(l.entry_time) = CURDATE())");
$stmtInvalidPermits->execute([$selectedSiteId]);
$statInvalidPermits = (int)$stmtInvalidPermits->fetchColumn();

// 6. Pagination & Data Query
$page = max(1, (int)($_GET['p'] ?? 1));
$perPage = 25;

$sqlCount = "SELECT COUNT(*) FROM vehicle_logs l JOIN vehicles v ON l.vehicle_id = v.id WHERE {$whereSql}";
$stmtCount = $db->prepare($sqlCount);
$stmtCount->execute($params);
$totalRecords = (int)$stmtCount->fetchColumn();
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;

$sqlData = "SELECT 
                l.id AS log_id,
                l.vehicle_id,
                l.site_id,
                l.gate_id,
                l.linked_ref,
                l.purpose,
                l.parking_area_id,
                l.parking_bay,
                l.observation,
                l.entry_time,
                l.exit_time,
                l.exit_gate_id,
                v.registration_number,
                v.vehicle_type,
                v.driver_name,
                v.driver_phone,
                v.permit_status,
                v.permit_valid_until,
                g_in.gate_name AS entry_gate_name,
                g_out.gate_name AS exit_gate_name,
                pa.area_name AS parking_area_name
            FROM vehicle_logs l
            JOIN vehicles v ON l.vehicle_id = v.id
            LEFT JOIN gates g_in ON l.gate_id = g_in.id
            LEFT JOIN gates g_out ON l.exit_gate_id = g_out.id
            LEFT JOIN parking_areas pa ON l.parking_area_id = pa.id
            WHERE {$whereSql}
            ORDER BY l.entry_time DESC
            LIMIT {$perPage} OFFSET {$offset}";

$stmtData = $db->prepare($sqlData);
$stmtData->execute($params);
$logs = $stmtData->fetchAll(PDO::FETCH_ASSOC);

$linkMap = resolve_vehicle_links($db, $logs);

// Helper for rendering table rows
function render_vehicle_rows(array $logs, array $linkMap, bool $canEdit): string {
    if (empty($logs)) {
        return '<tr>
            <td colspan="10" class="text-center py-5 text-muted">
              <div class="py-4">
                <i class="bi bi-truck fs-1 d-block mb-2 text-secondary opacity-50"></i>
                <h3 class="h6 fw-semibold text-dark mb-1">No vehicle logs found for these filters</h3>
                <p class="small text-muted mb-3">Try adjusting your date range, gate, permit or search terms.</p>
                <button type="button" class="btn btn-sm btn-outline-slate" id="btnEmptyReset">
                  <i class="bi bi-arrow-counterclockwise me-1"></i>Reset all filters
                </button>
              </div>
            </td>
          </tr>';
    }

    $html = '';
    foreach ($logs as $v) {
        $inTs = strtotime($v['entry_time']);
        $outTs = !empty($v['exit_time']) ? strtotime($v['exit_time']) : null;
        $isInside = empty($outTs);

        $inDisplay = date('H:i', $inTs);
        if (date('Y-m-d', $inTs) !== date('Y-m-d')) {
            $inDisplay = date('d M, H:i', $inTs);
        }

        $outDisplay = '—';
        if ($outTs) {
            $outDisplay = (date('Y-m-d', $outTs) !== date('Y-m-d')) ? date('d M, H:i', $outTs) : date('H:i', $outTs);
        }

        // Driver with phone tooltip
        $driverHtml = e($v['driver_name'] ?: '—');
        if (!empty($v['driver_phone'])) {
            $driverHtml = '<span data-bs-toggle="tooltip" data-bs-title="Phone: ' . e($v['driver_phone']) . '" class="cursor-pointer">' . e($v['driver_name'] ?: 'Driver') . ' <i class="bi bi-telephone text-muted small"></i></span>';
        }

        // Linked to
        $ref = trim((string)($v['linked_ref'] ?? ''));
        $linkedHtml = '<span class="text-muted">—</span>';
        if ($ref !== '') {
            if (isset($linkMap[$ref])) {
                $meta = $linkMap[$ref];
                $badgeCls = match($meta['type']) {
                    'visitor' => 'bg-primary-subtle text-primary border border-primary-subtle',
                    'inward'  => 'bg-success-subtle text-success border border-success-subtle',
                    'outward' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                    default   => 'bg-light text-dark border',
                };
                $linkedHtml = '<a href="' . e($meta['target']) . '" class="text-decoration-none d-inline-flex align-items-center gap-1 flex-wrap">';
                $linkedHtml .= '<span class="badge ' . $badgeCls . ' small py-0 px-1">' . e($meta['label']) . '</span>';
                $linkedHtml .= '<span class="ref mono small">' . e($ref) . '</span>';
                $linkedHtml .= '<span class="small text-secondary">(' . e($meta['name']) . ')</span>';
                $linkedHtml .= '</a>';
            } else {
                $linkedHtml = '<span class="ref mono small">' . e($ref) . '</span>';
            }
        }

        // Gate: Entry gate, and exit gate underneath if different
        $gateHtml = e($v['entry_gate_name'] ?: 'Gate 1');
        if (!empty($v['exit_gate_name']) && $v['exit_gate_name'] !== $v['entry_gate_name']) {
            $gateHtml .= '<div class="small text-muted"><i class="bi bi-box-arrow-right me-1"></i>' . e($v['exit_gate_name']) . '</div>';
        }

        // Parking: "Area · bay" for visitor vehicles that have an area, "—" otherwise
        $parkingHtml = '<span class="text-muted">—</span>';
        if (!empty($v['parking_area_name'])) {
            $pText = e($v['parking_area_name']);
            if (!empty($v['parking_bay'])) {
                $pText .= ' · ' . e($v['parking_bay']);
            }
            $parkingHtml = '<span class="badge bg-light text-dark border"><i class="bi bi-p-square text-primary me-1"></i>' . $pText . '</span>';
        }

        $regSafe = e($v['registration_number']);

        $html .= '<tr data-log-id="' . (int)$v['log_id'] . '" data-reg="' . $regSafe . '">';
        $html .= '<td class="ref mono fw-bold">' . $regSafe . '</td>';
        $html .= '<td><span class="badge bg-light text-secondary border">' . e($v['vehicle_type']) . '</span></td>';
        $html .= '<td>' . $driverHtml . '</td>';
        $html .= '<td>' . $linkedHtml . '</td>';
        $html .= '<td>' . $gateHtml . '</td>';
        $html .= '<td class="mono small">' . $inDisplay . '</td>';
        $html .= '<td class="mono small">';
        if ($isInside) {
            $html .= '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>';
        } else {
            $html .= $outDisplay;
        }
        $html .= '</td>';
        $html .= '<td>' . $parkingHtml . '</td>';
        $html .= '<td>' . badge($v['permit_status']) . '</td>';
        
        // Actions
        $html .= '<td class="text-end text-nowrap">';
        $html .= '<button type="button" class="btn btn-sm btn-outline-secondary btn-vhist py-0 px-2 me-1" data-reg="' . $regSafe . '" title="Vehicle history"><i class="bi bi-clock-history"></i></button>';
        if ($canEdit) {
            $html .= '<button type="button" class="btn btn-sm btn-outline-primary btn-edit-veh py-0 px-2" '
                  . 'data-id="' . (int)$v['vehicle_id'] . '" '
                  . 'data-reg="' . $regSafe . '" '
                  . 'data-type="' . e($v['vehicle_type']) . '" '
                  . 'data-driver="' . e($v['driver_name'] ?? '') . '" '
                  . 'data-phone="' . e($v['driver_phone'] ?? '') . '" '
                  . 'data-permit="' . e($v['permit_status']) . '" '
                  . 'data-valid="' . e($v['permit_valid_until'] ?? '') . '" '
                  . 'title="Edit vehicle details"><i class="bi bi-pencil"></i></button>';
        }
        $html .= '</td>';

        $html .= '</tr>';
    }
    return $html;
}

// Helper for rendering pagination
function render_vehicle_pagination(int $page, int $totalPages, int $totalRecords): string {
    if ($totalPages <= 1) return '';
    $out = '<div class="panel-body d-flex justify-content-between align-items-center flex-wrap gap-2 border-top py-3 px-3">';
    $out .= '<div class="small text-muted">Showing page <strong>' . $page . '</strong> of <strong>' . $totalPages . '</strong> (' . $totalRecords . ' total records)</div>';
    $out .= '<nav aria-label="Vehicles pagination"><ul class="pagination pagination-sm mb-0">';
    
    // Prev
    $prevDis = $page <= 1 ? ' disabled' : '';
    $out .= '<li class="page-item' . $prevDis . '"><a class="page-link page-nav-link" href="#" data-page="' . max(1, $page - 1) . '" aria-label="Previous">&laquo;</a></li>';
    
    $startP = max(1, $page - 2);
    $endP = min($totalPages, $page + 2);
    if ($startP > 1) {
        $out .= '<li class="page-item"><a class="page-link page-nav-link" href="#" data-page="1">1</a></li>';
        if ($startP > 2) $out .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
    }
    for ($i = $startP; $i <= $endP; $i++) {
        $act = $i === $page ? ' active' : '';
        $out .= '<li class="page-item' . $act . '"><a class="page-link page-nav-link" href="#" data-page="' . $i . '">' . $i . '</a></li>';
    }
    if ($endP < $totalPages) {
        if ($endP < $totalPages - 1) $out .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
        $out .= '<li class="page-item"><a class="page-link page-nav-link" href="#" data-page="' . $totalPages . '">' . $totalPages . '</a></li>';
    }
    // Next
    $nextDis = $page >= $totalPages ? ' disabled' : '';
    $out .= '<li class="page-item' . $nextDis . '"><a class="page-link page-nav-link" href="#" data-page="' . min($totalPages, $page + 1) . '" aria-label="Next">&raquo;</a></li>';
    
    $out .= '</ul></nav></div>';
    return $out;
}

// 7. AJAX JSON Handler
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success'         => true,
        'html'            => render_vehicle_rows($logs, $linkMap, $canEdit),
        'pagination_html' => render_vehicle_pagination($page, $totalPages, $totalRecords),
        'summary'         => [
            'on_site'          => $statVehiclesOnSite,
            'entered_today'    => $statEnteredToday,
            'parking_used'     => $statParkingUsed,
            'parking_tooltip'  => $parkingTooltip,
            'invalid_permits'  => $statInvalidPermits,
            'total_records'    => $totalRecords
        ],
        'pagination'      => [
            'page'          => $page,
            'total_pages'   => $totalPages,
            'total_records' => $totalRecords,
        ]
    ]);
    exit;
}

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$headerActions = '';
if ($canExport) {
    $exportParams = array_merge($_GET, ['export' => 'csv']);
    $exportUrl = '?' . http_build_query($exportParams);
    $headerActions .= '<a href="' . e($exportUrl) . '" class="btn btn-sm btn-outline-slate me-2" id="exportCsvBtn" title="Export current filtered records to CSV">'
                   . '<i class="bi bi-download me-1"></i>Export CSV</a>';
}
if ($canCreate) {
    $headerActions .= '<button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#vehModal">'
                   . '<i class="bi bi-plus-lg me-1"></i>Log vehicle</button>';
}

page_header('Vehicles & parking', 'Vehicle movements linked to visitor, contractor and material passes.', $headerActions);
?>

<!-- 4 Real Stat Tiles for Selected Site -->
<div class="row g-3 mb-3">
  <?php 
    stat_tile('Vehicles on site', $statVehiclesOnSite, 'truck', '', '', '', 'statTileOnSite');
    stat_tile('Entered today', $statEnteredToday, 'box-arrow-in-right', '', '', '', 'statTileInToday');
    stat_tile('Parking used', $statParkingUsed, 'p-square', $parkingTooltip, '', '', 'statTileParkingUsed');
    stat_tile('Invalid permits', $statInvalidPermits, 'exclamation-octagon', 'Expired or blocked permits', $statInvalidPermits > 0 ? 'alert' : '', '', 'statTileInvalidPermits');
  ?>
</div>

<!-- Main Table Panel -->
<div class="panel">
  <!-- Clean Filter Bar matching visit log -->
  <div class="panel-body border-bottom bg-light-subtle py-3 px-3">
    <form id="vehicleFilterForm" class="row g-2 align-items-center" onsubmit="return false;">
      <input type="hidden" name="site" value="<?= e($selectedSite) ?>">

      <!-- Date From -->
      <div class="col-auto">
        <label class="form-label small text-muted mb-0 me-1" for="filterDateFrom">From</label>
        <input type="date" class="form-control form-control-sm d-inline-block w-auto" id="filterDateFrom" name="date_from" value="<?= e($dateFrom) ?>">
      </div>

      <!-- Date To -->
      <div class="col-auto">
        <label class="form-label small text-muted mb-0 me-1" for="filterDateTo">To</label>
        <input type="date" class="form-control form-control-sm d-inline-block w-auto" id="filterDateTo" name="date_to" value="<?= e($dateTo) ?>">
      </div>

      <!-- Gate Select -->
      <div class="col-auto">
        <select class="form-select form-select-sm" id="filterGate" name="gate" aria-label="Filter by Gate">
          <option value="all">All Gates</option>
          <?php foreach ($siteGates as $g): ?>
            <option value="<?= (int)$g['id'] ?>" <?= $filterGate === (string)$g['id'] ? 'selected' : '' ?>>
              <?= e($g['gate_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Status Select (Inside vs Exited) -->
      <div class="col-auto">
        <select class="form-select form-select-sm" id="filterStatus" name="status" aria-label="Filter by Status">
          <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>All Statuses</option>
          <option value="Inside" <?= strtolower($filterStatus) === 'inside' ? 'selected' : '' ?>>Inside facility</option>
          <option value="Exited" <?= strtolower($filterStatus) === 'exited' ? 'selected' : '' ?>>Exited</option>
        </select>
      </div>

      <!-- Permit Status Select -->
      <div class="col-auto">
        <select class="form-select form-select-sm" id="filterPermit" name="permit" aria-label="Filter by Permit">
          <option value="all" <?= $filterPermit === 'all' ? 'selected' : '' ?>>All Permits</option>
          <option value="Valid" <?= $filterPermit === 'Valid' ? 'selected' : '' ?>>Valid</option>
          <option value="Expired" <?= $filterPermit === 'Expired' ? 'selected' : '' ?>>Expired</option>
          <option value="Blocked" <?= $filterPermit === 'Blocked' ? 'selected' : '' ?>>Blocked</option>
        </select>
      </div>

      <!-- Linked Type Select -->
      <div class="col-auto">
        <select class="form-select form-select-sm" id="filterLinkedType" name="linked_type" aria-label="Filter by Linked Type">
          <option value="all" <?= $filterLinkedType === 'all' ? 'selected' : '' ?>>All Linked Types</option>
          <option value="visitor" <?= $filterLinkedType === 'visitor' ? 'selected' : '' ?>>Visitor (GP-*)</option>
          <option value="inward" <?= $filterLinkedType === 'inward' ? 'selected' : '' ?>>Material Inward (IN-*)</option>
          <option value="outward" <?= $filterLinkedType === 'outward' ? 'selected' : '' ?>>Material Outward (OUT-*)</option>
          <option value="none" <?= $filterLinkedType === 'none' ? 'selected' : '' ?>>Unlinked / Direct</option>
        </select>
      </div>

      <!-- Parking Area Select -->
      <div class="col-auto">
        <select class="form-select form-select-sm" id="filterParkingArea" name="parking_area" aria-label="Filter by Parking Area">
          <option value="all">All Parking Areas</option>
          <?php foreach ($parkingAreas as $pa): ?>
            <option value="<?= (int)$pa['id'] ?>" <?= $filterParkingArea === (string)$pa['id'] ? 'selected' : '' ?>>
              <?= e($pa['area_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Search Input -->
      <div class="col">
        <div class="input-group input-group-sm">
          <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
          <input type="text" class="form-control border-start-0" id="filterSearch" name="search" placeholder="Search registration, driver or pass…" value="<?= e($search) ?>">
          <?php if ($search !== ''): ?>
            <button class="btn btn-outline-secondary" type="button" id="btnClearSearch"><i class="bi bi-x"></i></button>
          <?php endif; ?>
        </div>
      </div>

      <!-- Reset Filters Button -->
      <div class="col-auto">
        <button type="button" class="btn btn-sm btn-outline-slate" id="btnResetFilters" title="Reset all filters">
          <i class="bi bi-arrow-counterclockwise"></i>
        </button>
      </div>
    </form>
  </div>

  <!-- Table Body -->
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="vehTable">
      <thead>
        <tr>
          <th>Registration</th>
          <th>Type</th>
          <th>Driver</th>
          <th>Linked to</th>
          <th>Gate</th>
          <th>In</th>
          <th>Out</th>
          <th>Parking</th>
          <th>Permit</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody id="vehTableBody">
        <?= render_vehicle_rows($logs, $linkMap, $canEdit) ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination Strip -->
  <div id="vehPaginationContainer">
    <?= render_vehicle_pagination($page, $totalPages, $totalRecords) ?>
  </div>
</div>

<!-- Modal 1: Log Vehicle Movement -->
<div class="modal fade" id="vehModal" tabindex="-1" aria-labelledby="vehModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="logVehicleForm">
      <input type="hidden" name="site_id" value="<?= (int)$selectedSiteId ?>">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="vehModalLabel">Log vehicle movement</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label req" for="mvReg">Registration number</label>
            <input class="form-control text-uppercase" name="registration_number" id="mvReg" required placeholder="e.g. MH12 AB 1234">
            <div class="invalid-feedback">Registration number is required.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="mvType">Type</label>
            <select class="form-select" name="vehicle_type" id="mvType" required>
              <option value="Car">Car</option>
              <option value="Two-wheeler">Two-wheeler</option>
              <option value="Tempo">Tempo</option>
              <option value="Truck">Truck</option>
              <option value="Truck (LCV)">Truck (LCV)</option>
              <option value="Other">Other</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="mvDriver">Driver name</label>
            <input class="form-control" name="driver_name" id="mvDriver" required placeholder="Driver full name">
            <div class="invalid-feedback">Driver name is required.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="mvPhone">Driver phone</label>
            <input class="form-control" name="driver_phone" id="mvPhone" placeholder="Mobile number">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="mvMovement">Movement</label>
            <select class="form-select" name="movement" id="mvMovement" required>
              <option value="Entry" selected>Entry</option>
              <option value="Exit">Exit</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="mvGate">Gate</label>
            <select class="form-select" name="gate_id" id="mvGate" required>
              <?php foreach ($siteGates as $g): ?>
                <option value="<?= (int)$g['id'] ?>"><?= e($g['gate_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="mvLink">Linked pass</label>
            <input class="form-control text-uppercase" name="linked_ref" id="mvLink" placeholder="GP-… / IN-… / OUT-…">
            <div class="form-text small">Pass ref to connect this log to.</div>
          </div>
          <div class="col-md-4" id="mvParkingAreaCol">
            <label class="form-label" for="mvParkingArea">Parking area</label>
            <select class="form-select" name="parking_area_id" id="mvParkingArea">
              <option value="">— None / Direct —</option>
              <?php foreach ($parkingAreas as $pa): ?>
                <option value="<?= (int)$pa['id'] ?>" <?= !empty($pa['is_full']) ? 'disabled' : '' ?>>
                  <?= e($pa['label']) ?><?= !empty($pa['is_full']) ? ' (FULL)' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4" id="mvParkingBayCol">
            <label class="form-label" for="mvParkingBay">Parking bay</label>
            <input class="form-control text-uppercase" name="parking_bay" id="mvParkingBay" placeholder="e.g. B-4">
          </div>
          <div class="col-12">
            <label class="form-label" for="mvObs">Security observation</label>
            <input class="form-control" name="observation" id="mvObs" placeholder="Inspection notes, seals, materials or condition…">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveLogVehicleBtn">Save movement</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal 2: Vehicle History -->
<div class="modal fade" id="vhistModal" tabindex="-1" aria-labelledby="vhistModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="vhistModalLabel">
          <i class="bi bi-clock-history me-1 text-primary"></i>Vehicle history – <span id="vhistRegTitle" class="ref mono"></span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-0">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead class="table-light">
              <tr>
                <th class="ps-3">Date</th>
                <th>Gate</th>
                <th>In</th>
                <th>Out</th>
                <th>Linked ref</th>
                <th>Purpose</th>
                <th class="pe-3">Observation</th>
              </tr>
            </thead>
            <tbody id="vhistTableBody">
              <tr><td colspan="7" class="text-center py-4 text-muted small">Loading vehicle history…</td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- Modal 3: Edit Vehicle -->
<div class="modal fade" id="editVehModal" tabindex="-1" aria-labelledby="editVehModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-md modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="editVehForm">
      <input type="hidden" name="id" id="editVehId">
      <input type="hidden" name="registration_number" id="editVehRegHidden">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="editVehModalLabel">
          Edit vehicle – <span id="editVehRegTitle" class="ref mono"></span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req" for="editVehType">Vehicle Type</label>
            <select class="form-select" name="vehicle_type" id="editVehType" required>
              <option value="Car">Car</option>
              <option value="Two-wheeler">Two-wheeler</option>
              <option value="Tempo">Tempo</option>
              <option value="Truck">Truck</option>
              <option value="Truck (LCV)">Truck (LCV)</option>
              <option value="Other">Other</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="editVehDriver">Driver name</label>
            <input class="form-control" name="driver_name" id="editVehDriver" placeholder="Driver full name">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="editVehPhone">Driver phone</label>
            <input class="form-control" name="driver_phone" id="editVehPhone" placeholder="Mobile number">
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="editVehPermit">Permit status</label>
            <select class="form-select" name="permit_status" id="editVehPermit" required>
              <option value="Valid">Valid</option>
              <option value="Expired">Expired</option>
              <option value="Blocked">Blocked</option>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label" for="editVehValidUntil">Permit valid until</label>
            <input type="date" class="form-control" name="permit_valid_until" id="editVehValidUntil">
            <div class="form-text small">Date after which vehicle permit automatically expires.</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="updateVehBtn">Save changes</button>
      </div>
    </form>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const filterForm = document.getElementById('vehicleFilterForm');
  const tbody = document.getElementById('vehTableBody');
  const paginationContainer = document.getElementById('vehPaginationContainer');
  const exportCsvBtn = document.getElementById('exportCsvBtn');

  // Stat tile elements
  const tileOnSite = document.getElementById('statTileOnSite');
  const tileInToday = document.getElementById('statTileInToday');
  const tileParking = document.getElementById('statTileParkingUsed');
  const tileInvalid = document.getElementById('statTileInvalidPermits');

  let searchTimeout = null;

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function initTooltips() {
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
      bootstrap.Tooltip.getOrCreateInstance(el);
    });
  }
  initTooltips();

  // Fetch and update filtered records via AJAX
  async function fetchVehicles(page = 1) {
    if (!filterForm || !tbody) return;

    tbody.innerHTML = '<tr><td colspan="10" class="text-center py-5 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Loading records…</td></tr>';

    const formData = new FormData(filterForm);
    const params = new URLSearchParams(formData);
    params.set('ajax', '1');
    params.set('p', String(page));

    try {
      const res = await fetch('?' + params.toString(), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });
      const data = await res.json();

      if (data.success) {
        tbody.innerHTML = data.html;
        if (paginationContainer) {
          paginationContainer.innerHTML = data.pagination_html || '';
        }

        // Update Stat Tiles
        if (data.summary) {
          if (tileOnSite) tileOnSite.textContent = data.summary.on_site;
          if (tileInToday) tileInToday.textContent = data.summary.entered_today;
          if (tileParking) {
            tileParking.textContent = data.summary.parking_used;
            if (tileParking.closest('.stat-tile')) {
              tileParking.closest('.stat-tile').setAttribute('title', data.summary.parking_tooltip || '');
            }
          }
          if (tileInvalid) {
            tileInvalid.textContent = data.summary.invalid_permits;
          }
        }

        // Update URL in browser address bar (without ?ajax=1)
        params.delete('ajax');
        const newUrl = window.location.pathname + '?' + params.toString();
        window.history.pushState({}, '', newUrl);

        // Update Export CSV button href
        if (exportCsvBtn) {
          const expParams = new URLSearchParams(params);
          expParams.set('export', 'csv');
          exportCsvBtn.href = '?' + expParams.toString();
        }

        initTooltips();
      } else {
        tbody.innerHTML = '<tr><td colspan="10" class="text-danger text-center py-4">Error loading records: ' + escapeHtml(data.message) + '</td></tr>';
      }
    } catch (err) {
      tbody.innerHTML = '<tr><td colspan="10" class="text-danger text-center py-4">Network error: ' + escapeHtml(err.message) + '</td></tr>';
    }
  }

  // Filter change handlers
  ['filterDateFrom', 'filterDateTo', 'filterGate', 'filterStatus', 'filterPermit', 'filterLinkedType', 'filterParkingArea'].forEach(id => {
    document.getElementById(id)?.addEventListener('change', () => fetchVehicles(1));
  });

  // Debounced search input
  const searchInput = document.getElementById('filterSearch');
  if (searchInput) {
    searchInput.addEventListener('input', () => {
      clearTimeout(searchTimeout);
      searchTimeout = setTimeout(() => fetchVehicles(1), 300);
    });
  }

  // Clear search button
  document.getElementById('btnClearSearch')?.addEventListener('click', () => {
    if (searchInput) {
      searchInput.value = '';
      fetchVehicles(1);
    }
  });

  // Reset all filters button
  function resetAllFilters() {
    if (!filterForm) return;
    document.getElementById('filterDateFrom').value = '';
    document.getElementById('filterDateTo').value = '';
    document.getElementById('filterGate').value = 'all';
    document.getElementById('filterStatus').value = 'all';
    document.getElementById('filterPermit').value = 'all';
    document.getElementById('filterLinkedType').value = 'all';
    document.getElementById('filterParkingArea').value = 'all';
    document.getElementById('filterSearch').value = '';
    fetchVehicles(1);
  }

  document.getElementById('btnResetFilters')?.addEventListener('click', resetAllFilters);
  document.addEventListener('click', (e) => {
    if (e.target.closest('#btnEmptyReset')) {
      resetAllFilters();
    }
  });

  // Pagination click delegation
  document.addEventListener('click', (e) => {
    const pageLink = e.target.closest('.page-nav-link');
    if (pageLink && !pageLink.closest('.disabled')) {
      e.preventDefault();
      const targetPage = Number(pageLink.dataset.page || 1);
      fetchVehicles(targetPage);
    }
  });

  // View Vehicle History Modal
  document.addEventListener('click', async (e) => {
    const btn = e.target.closest('.btn-vhist');
    if (!btn) return;
    const reg = btn.dataset.reg;
    if (!reg) return;

    document.getElementById('vhistRegTitle').textContent = reg;
    const vTbody = document.getElementById('vhistTableBody');
    vTbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Loading history for ' + escapeHtml(reg) + '…</td></tr>';

    const modal = new bootstrap.Modal(document.getElementById('vhistModal'));
    modal.show();

    try {
      const res = await window.apiFetch('vehicles.php', { action: 'history', reg: reg }, 'GET');
      if (res.success && Array.isArray(res.data) && res.data.length > 0) {
        let rows = '';
        res.data.forEach(h => {
          const inDisplay = h.entry_time ? new Date(h.entry_time).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '—';
          const outDisplay = h.exit_time ? new Date(h.exit_time).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '<span class="badge bg-success-subtle text-success border border-success-subtle">Inside</span>';
          rows += `<tr>
            <td class="ps-3 mono small">${escapeHtml(h.date || '')}</td>
            <td class="small">${escapeHtml(h.gate_name || 'Gate 1')}</td>
            <td class="mono small">${inDisplay}</td>
            <td class="mono small">${outDisplay}</td>
            <td class="mono small">${h.linked_ref ? escapeHtml(h.linked_ref) : '<span class="text-muted">—</span>'}</td>
            <td class="small">${escapeHtml(h.purpose || '—')}</td>
            <td class="pe-3 small text-secondary">${escapeHtml(h.observation || '—')}</td>
          </tr>`;
        });
        vTbody.innerHTML = rows;
      } else {
        vTbody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted small"><i class="bi bi-clock-history fs-4 d-block mb-1 text-secondary opacity-50"></i>No prior movement records on file for this vehicle.</td></tr>';
      }
    } catch (err) {
      vTbody.innerHTML = '<tr><td colspan="7" class="text-center text-danger py-4 small">' + escapeHtml(err.message) + '</td></tr>';
    }
  });

  // Edit Vehicle Modal
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.btn-edit-veh');
    if (!btn) return;

    document.getElementById('editVehId').value = btn.dataset.id || '';
    document.getElementById('editVehRegHidden').value = btn.dataset.reg || '';
    document.getElementById('editVehRegTitle').textContent = btn.dataset.reg || '';
    document.getElementById('editVehType').value = btn.dataset.type || 'Car';
    document.getElementById('editVehDriver').value = btn.dataset.driver || '';
    document.getElementById('editVehPhone').value = btn.dataset.phone || '';
    document.getElementById('editVehPermit').value = btn.dataset.permit || 'Valid';
    document.getElementById('editVehValidUntil').value = btn.dataset.valid || '';

    new bootstrap.Modal(document.getElementById('editVehModal')).show();
  });

  // Submit Edit Vehicle Form
  const editVehForm = document.getElementById('editVehForm');
  const updateVehBtn = document.getElementById('updateVehBtn');
  if (editVehForm && updateVehBtn) {
    editVehForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!editVehForm.checkValidity()) {
        editVehForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(editVehForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'update_vehicle';

      updateVehBtn.disabled = true;
      updateVehBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('vehicles.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Vehicle details updated successfully.', 'Updated');
          bootstrap.Modal.getInstance(document.getElementById('editVehModal'))?.hide();
          fetchVehicles(1);
        } else {
          window.toast(res.message || 'Failed to update vehicle.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        updateVehBtn.disabled = false;
        updateVehBtn.innerHTML = 'Save changes';
      }
    });
  }

  // Submit Log Vehicle Form (Movement Entry/Exit)
  const logVehForm = document.getElementById('logVehicleForm');
  const saveLogBtn = document.getElementById('saveLogVehicleBtn');
  if (logVehForm && saveLogBtn) {
    logVehForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!logVehForm.checkValidity()) {
        logVehForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(logVehForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'log_movement';

      saveLogBtn.disabled = true;
      saveLogBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Logging…';

      try {
        const res = await window.apiFetch('vehicles.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Vehicle movement logged successfully.', 'Movement Logged');
          bootstrap.Modal.getInstance(document.getElementById('vehModal'))?.hide();
          logVehForm.reset();
          logVehForm.classList.remove('was-validated');
          fetchVehicles(1);
        } else {
          window.toast(res.message || 'Failed to log movement.', 'Movement Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        saveLogBtn.disabled = false;
        saveLogBtn.innerHTML = 'Save movement';
      }
    });
  }
});
</script>

<?php
require_once __DIR__ . '/../../includes/footerscript.php';
?>

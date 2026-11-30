<?php
$pageTitle = 'Material log';
$activeNav = 'materiallog';

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';

$db = get_db();

// Idempotent safety check: Ensure default role permissions exist for materiallog
try {
    $chkPerm = $db->query("SELECT COUNT(*) FROM role_permissions WHERE module_key = 'materiallog'");
    if ((int)$chkPerm->fetchColumn() === 0) {
        $rolesMap = $db->query("SELECT role_key, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
        $targetRoles = ['super_admin', 'org_admin', 'stores', 'security', 'auditor'];
        $stmtIns = $db->prepare("
            INSERT INTO role_permissions 
            (role_id, module_key, can_view, can_create, can_edit, can_approve, can_cancel, can_export)
            VALUES (?, 'materiallog', 1, 0, 0, 0, 0, 1)
            ON DUPLICATE KEY UPDATE can_view = 1, can_export = 1
        ");
        foreach ($targetRoles as $rk) {
            if (isset($rolesMap[$rk])) {
                $stmtIns->execute([(int)$rolesMap[$rk]]);
            }
        }
    }
} catch (Exception $e) {
    error_log("Material log permission init error: " . $e->getMessage());
}

// Check role permissions: visible to super_admin, org_admin, stores, security, auditor
if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view the Material Log.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$currentUser = get_current_user_info();
$currentRole = $_SESSION['role'] ?? ($currentUser['role'] ?? 'super_admin');

// 1. Resolve Available Sites & Current Site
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

// 2. Fetch Gates for selected site (mixed and material preferred, all site gates available)
$gateStmt = $db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 ORDER BY gate_name ASC");
$gateStmt->execute([$selectedSiteId]);
$siteGates = $gateStmt->fetchAll(PDO::FETCH_ASSOC);

// 3. Process Filter Inputs
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$filterGate = trim($_GET['gate'] ?? 'all');
$filterEventType = trim($_GET['event_type'] ?? 'all');
$search = trim($_GET['search'] ?? '');

// Build WHERE conditions
$where = ["m.site_id = ?"];
$params = [$selectedSiteId];

// Date filter on event creation time
if ($dateFrom !== '' && $dateTo !== '') {
    $where[] = "DATE(e.created_at) BETWEEN ? AND ?";
    $params[] = $dateFrom;
    $params[] = $dateTo;
} elseif ($dateFrom !== '') {
    $where[] = "DATE(e.created_at) >= ?";
    $params[] = $dateFrom;
} elseif ($dateTo !== '') {
    $where[] = "DATE(e.created_at) <= ?";
    $params[] = $dateTo;
}

// Gate filter
if ($filterGate !== '' && strtolower($filterGate) !== 'all') {
    $where[] = "e.gate_id = ?";
    $params[] = (int)$filterGate;
}

// Event Type filter (Receive, Release, Return, Vehicle exit)
if ($filterEventType !== '' && strtolower($filterEventType) !== 'all') {
    $where[] = "e.event_type = ?";
    $params[] = $filterEventType;
}

// Search filter: pass no., party, vehicle, driver, guard
if ($search !== '') {
    $term = "%{$search}%";
    $where[] = "(m.pass_code LIKE ? OR m.vendor_supplier_name LIKE ? OR m.party_name LIKE ? OR m.dest_or_source_address LIKE ? OR e.vehicle_number LIKE ? OR m.vehicle_number LIKE ? OR e.driver_name LIKE ? OR m.driver_name LIKE ? OR e.guard_name LIKE ? OR guard.name LIKE ?)";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = implode(" AND ", $where);

// Helper function to extract items/quantity from event remarks or items summary
function format_items_quantity(?string $remarks, ?string $itemsSummary, string $eventType): string {
    $remarks = trim((string)$remarks);
    $itemsSummary = trim((string)$itemsSummary);

    // If return event has "<item> returned: <qty> (<cond>)" in remarks
    if ($eventType === 'Return' && $remarks !== '') {
        if (preg_match('/^(.+? returned:\s*[\d\.]+\s*[^\(–]+(?:\([^\)]+\))?)/', $remarks, $matches)) {
            return trim($matches[1]);
        }
    }
    
    // Fall back to items summary from material_items
    if ($itemsSummary !== '') {
        return $itemsSummary;
    }

    // If remarks exists and no items summary, return remarks (without backfilled marker if possible)
    if ($remarks !== '') {
        $clean = preg_replace('/\s*\(backfilled\)\s*/i', '', $remarks);
        return trim($clean) !== '' ? trim($clean) : '—';
    }

    return '—';
}

// Helper to resolve pass view URL
function get_material_pass_view_url(string $movementType, string $passCode): string {
    if (strtolower($movementType) === 'inward') {
        return page_url('material-inward', 'add', ['id' => $passCode, 'mode' => 'view']);
    }
    return page_url('material-outward', 'add', ['id' => $passCode, 'mode' => 'view']);
}

// Helper to format event badge
function material_event_badge(string $eventType): string {
    switch ($eventType) {
        case 'Receive':
            return '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-box-arrow-in-down me-1"></i>Receive</span>';
        case 'Release':
            return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-box-arrow-up me-1"></i>Release</span>';
        case 'Return':
            return '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="bi bi-arrow-return-left me-1"></i>Return</span>';
        case 'Vehicle exit':
            return '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle"><i class="bi bi-box-arrow-right me-1"></i>Vehicle exit</span>';
        default:
            return '<span class="badge bg-light text-dark border">' . e($eventType) . '</span>';
    }
}

// 4. CSV Export Handler (downloads all filtered results)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!can('materiallog', 'export')) {
        http_response_code(403);
        die("You do not have permission to export material logs.");
    }

    $sqlExport = "SELECT 
                    e.id AS event_id,
                    e.movement_id,
                    e.event_type,
                    e.gate_id,
                    e.guard_user_id,
                    COALESCE(guard.name, e.guard_name, 'Security') AS guard_name,
                    COALESCE(e.vehicle_number, m.vehicle_number, '') AS vehicle_number,
                    COALESCE(e.driver_name, m.driver_name, '') AS driver_name,
                    e.remarks AS event_remarks,
                    e.created_at AS event_time,
                    m.pass_code,
                    m.movement_type,
                    m.kind,
                    m.vendor_supplier_name,
                    m.party_name,
                    m.dest_or_source_address,
                    m.purpose,
                    g.gate_name,
                    s.site_name,
                    mi.items_summary
                  FROM material_gate_events e
                  JOIN material_movements m ON e.movement_id = m.id
                  LEFT JOIN gates g ON e.gate_id = g.id
                  LEFT JOIN users guard ON e.guard_user_id = guard.id
                  JOIN sites s ON m.site_id = s.id
                  LEFT JOIN (
                      SELECT movement_id, GROUP_CONCAT(CONCAT(item_description, ' (', quantity, ' ', unit, ')') ORDER BY id SEPARATOR ', ') AS items_summary 
                      FROM material_items 
                      GROUP BY movement_id
                  ) mi ON mi.movement_id = m.id
                  WHERE {$whereSql}
                  ORDER BY e.created_at DESC, e.id DESC";

    $stmtExport = $db->prepare($sqlExport);
    $stmtExport->execute($params);
    $exportRows = $stmtExport->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="material_log_' . date('Ymd_His') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // Output UTF-8 BOM for Microsoft Excel compatibility
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($out, [
        'Event ID',
        'Date & Time',
        'Event',
        'Pass Number',
        'Movement Type',
        'Party / Destination',
        'Destination Address',
        'Items / Quantity',
        'Gate',
        'Guard',
        'Vehicle Number',
        'Driver Name',
        'Remarks',
        'Site'
    ]);

    foreach ($exportRows as $row) {
        $ts = strtotime($row['event_time']);
        $party = $row['party_name'] ?: ($row['vendor_supplier_name'] ?: '—');
        $itemsStr = format_items_quantity($row['event_remarks'], $row['items_summary'], $row['event_type']);

        fputcsv($out, [
            $row['event_id'],
            format_datetime($ts),
            $row['event_type'],
            $row['pass_code'],
            ucfirst($row['movement_type'] ?: 'Movement'),
            $party,
            $row['dest_or_source_address'] ?: '—',
            $itemsStr,
            $row['gate_name'] ?: '—',
            $row['guard_name'] ?: 'Security',
            $row['vehicle_number'] ?: '—',
            $row['driver_name'] ?: '—',
            $row['event_remarks'] ?: '',
            $row['site_name']
        ]);
    }
    fclose($out);
    exit;
}

// 5. Compute Summary Strip Metrics
// KPI 1: Events (filtered count)
$sqlCount = "SELECT COUNT(*) AS total_events 
             FROM material_gate_events e
             JOIN material_movements m ON e.movement_id = m.id
             LEFT JOIN gates g ON e.gate_id = g.id
             LEFT JOIN users guard ON e.guard_user_id = guard.id
             JOIN sites s ON m.site_id = s.id
             WHERE {$whereSql}";
$stmtCount = $db->prepare($sqlCount);
$stmtCount->execute($params);
$summaryFilteredEvents = (int)($stmtCount->fetchColumn() ?: 0);

// KPI 2: Inward received today at selected site
$sqlInwardToday = "SELECT COUNT(*) 
                   FROM material_gate_events ge 
                   JOIN material_movements mm ON ge.movement_id = mm.id 
                   WHERE mm.site_id = ? AND ge.event_type = 'Receive' AND DATE(ge.created_at) = CURDATE()";
$stmtInwardToday = $db->prepare($sqlInwardToday);
$stmtInwardToday->execute([$selectedSiteId]);
$summaryInwardReceivedToday = (int)($stmtInwardToday->fetchColumn() ?: 0);

// KPI 3: Outward released today at selected site
$sqlOutwardToday = "SELECT COUNT(*) 
                    FROM material_gate_events ge 
                    JOIN material_movements mm ON ge.movement_id = mm.id 
                    WHERE mm.site_id = ? AND ge.event_type = 'Release' AND DATE(ge.created_at) = CURDATE()";
$stmtOutwardToday = $db->prepare($sqlOutwardToday);
$stmtOutwardToday->execute([$selectedSiteId]);
$summaryOutwardReleasedToday = (int)($stmtOutwardToday->fetchColumn() ?: 0);

// KPI 4: Vehicles currently inside (open vehicle_logs with linked_ref LIKE 'IN-%' or 'OUT-%')
$sqlVehiclesInside = "SELECT COUNT(*) 
                      FROM vehicle_logs 
                      WHERE site_id = ? AND (linked_ref LIKE 'IN-%' OR linked_ref LIKE 'OUT-%') AND exit_time IS NULL";
$stmtVehiclesInside = $db->prepare($sqlVehiclesInside);
$stmtVehiclesInside->execute([$selectedSiteId]);
$summaryVehiclesCurrentlyInside = (int)($stmtVehiclesInside->fetchColumn() ?: 0);

// KPI 5: Returns pending at selected site
$sqlReturnsPending = "SELECT COUNT(*) 
                      FROM material_returns r 
                      JOIN material_movements m ON r.movement_id = m.id 
                      WHERE m.site_id = ? AND r.state IN ('Open', 'Partial', 'Overdue')";
$stmtReturnsPending = $db->prepare($sqlReturnsPending);
$stmtReturnsPending->execute([$selectedSiteId]);
$summaryReturnsPending = (int)($stmtReturnsPending->fetchColumn() ?: 0);

// 6. Pagination (25 rows per page)
$perPage = 25;
$totalRecords = $summaryFilteredEvents;
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$page = max(1, min($totalPages, (int)($_GET['p'] ?? 1)));
$offset = ($page - 1) * $perPage;

$startRecord = $totalRecords > 0 ? $offset + 1 : 0;
$endRecord   = min($offset + $perPage, $totalRecords);

// 7. Main Paginated Data Query
$sqlData = "SELECT 
                e.id AS event_id,
                e.movement_id,
                e.event_type,
                e.gate_id,
                e.guard_user_id,
                COALESCE(guard.name, e.guard_name, 'Security') AS guard_name,
                COALESCE(e.vehicle_number, m.vehicle_number, '') AS vehicle_number,
                COALESCE(e.driver_name, m.driver_name, '') AS driver_name,
                e.remarks AS event_remarks,
                e.created_at AS event_time,
                m.pass_code,
                m.movement_type,
                m.kind,
                m.vendor_supplier_name,
                m.party_name,
                m.dest_or_source_address,
                m.purpose,
                m.status AS movement_status,
                m.pass_status,
                g.gate_name,
                s.site_name,
                mi.items_summary
            FROM material_gate_events e
            JOIN material_movements m ON e.movement_id = m.id
            LEFT JOIN gates g ON e.gate_id = g.id
            LEFT JOIN users guard ON e.guard_user_id = guard.id
            JOIN sites s ON m.site_id = s.id
            LEFT JOIN (
                SELECT movement_id, GROUP_CONCAT(CONCAT(item_description, ' (', quantity, ' ', unit, ')') ORDER BY id SEPARATOR ', ') AS items_summary 
                FROM material_items 
                GROUP BY movement_id
            ) mi ON mi.movement_id = m.id
            WHERE {$whereSql}
            ORDER BY e.created_at DESC, e.id DESC
            LIMIT {$perPage} OFFSET {$offset}";

$stmtData = $db->prepare($sqlData);
$stmtData->execute($params);
$events = $stmtData->fetchAll(PDO::FETCH_ASSOC);

// Helper for rendering table rows (both server-side and AJAX)
function render_material_rows(array $events): string {
    if (empty($events)) {
        return '<tr>
            <td colspan="10" class="text-center py-5 text-muted">
              <div class="py-4">
                <i class="bi bi-journal-x fs-1 d-block mb-2 text-secondary opacity-50"></i>
                <h3 class="h6 fw-semibold text-dark mb-1">No material gate movements found for these filters</h3>
                <p class="small text-muted mb-3">Try adjusting your date range, gate, event type, or search terms.</p>
                <button type="button" class="btn btn-sm btn-outline-slate" id="btnEmptyReset">
                  <i class="bi bi-arrow-counterclockwise me-1"></i>Reset all filters
                </button>
              </div>
            </td>
          </tr>';
    }

    $html = '';
    foreach ($events as $row) {
        $ts = strtotime($row['event_time']);
        $passUrl = get_material_pass_view_url($row['movement_type'] ?: 'outward', $row['pass_code']);
        $party = $row['party_name'] ?: ($row['vendor_supplier_name'] ?: '—');
        $dest = $row['dest_or_source_address'] ?: '';
        $itemsDisplay = format_items_quantity($row['event_remarks'], $row['items_summary'], $row['event_type']);
        $remarks = trim((string)($row['event_remarks'] ?? ''));

        // JSON payload for modal preview
        $rowPayload = json_encode([
            'event_id'          => (int)$row['event_id'],
            'event_time'        => format_datetime($ts),
            'event_type'        => $row['event_type'],
            'pass_code'         => $row['pass_code'],
            'movement_type'     => ucfirst($row['movement_type'] ?: 'Movement'),
            'kind'              => $row['kind'] ?: 'Standard',
            'party'             => $party,
            'destination'       => $dest ?: '—',
            'purpose'           => $row['purpose'] ?: '—',
            'items_summary'     => $itemsDisplay,
            'gate_name'         => $row['gate_name'] ?: '—',
            'guard_name'        => $row['guard_name'] ?: 'Security Officer',
            'vehicle_number'    => $row['vehicle_number'] ?: '—',
            'driver_name'       => $row['driver_name'] ?: '—',
            'remarks'           => $remarks ?: 'No remarks recorded.',
            'site_name'         => $row['site_name'],
            'movement_status'   => $row['movement_status'] ?: '—',
            'pass_status'       => $row['pass_status'] ?: '—',
            'view_url'          => $passUrl,
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $html .= '<tr class="material-row" style="cursor: pointer;" data-event=\'' . $rowPayload . '\' title="Click to view gate event details">';
        
        // 1. Date/time
        $html .= '<td class="text-nowrap mono small">';
        $html .= '<div class="fw-medium text-dark">' . format_date($ts) . '</div>';
        $html .= '<div class="sub text-muted small">' . format_time($ts) . '</div>';
        $html .= '</td>';

        // 2. Event
        $html .= '<td class="text-nowrap">' . material_event_badge($row['event_type']) . '</td>';

        // 3. Pass no. (link to view page of inward/outward)
        $html .= '<td class="text-nowrap">';
        $html .= '<a href="' . e($passUrl) . '" class="ref-pill mono fw-bold small text-primary text-decoration-none" title="View ' . e($row['movement_type']) . ' pass" onclick="event.stopPropagation();">' . e($row['pass_code']) . '</a>';
        if (!empty($row['movement_type'])) {
            $typeCls = strtolower($row['movement_type']) === 'inward' ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary';
            $html .= '<span class="badge ' . $typeCls . ' ms-1" style="font-size: 0.65rem;">' . e(strtoupper(substr($row['movement_type'], 0, 3))) . '</span>';
        }
        $html .= '</td>';

        // 4. Party or destination
        $html .= '<td>';
        $html .= '<span class="fw-semibold text-dark d-block">' . e($party) . '</span>';
        if (!empty($dest) && $dest !== $party) {
            $html .= '<span class="sub text-secondary small d-block text-truncate" style="max-width: 200px;" title="' . e($dest) . '">' . e($dest) . '</span>';
        }
        $html .= '</td>';

        // 5. Items/quantity
        $html .= '<td class="small text-truncate" style="max-width: 220px;" title="' . e($itemsDisplay) . '">';
        $html .= e($itemsDisplay);
        $html .= '</td>';

        // 6. Gate
        $html .= '<td class="small text-nowrap">' . e($row['gate_name'] ?: '—') . '</td>';

        // 7. Guard
        $html .= '<td class="small text-truncate" style="max-width: 140px;" title="' . e($row['guard_name']) . '">';
        $html .= e($row['guard_name'] ?: 'Security');
        $html .= '</td>';

        // 8. Vehicle
        $html .= '<td class="mono small text-nowrap">' . e($row['vehicle_number'] ?: '—') . '</td>';

        // 9. Driver
        $html .= '<td class="small text-nowrap text-truncate" style="max-width: 130px;" title="' . e($row['driver_name']) . '">' . e($row['driver_name'] ?: '—') . '</td>';

        // 10. Remarks
        $html .= '<td class="small text-secondary text-truncate" style="max-width: 160px;" title="' . e($remarks) . '">';
        if ($remarks !== '') {
            if (str_contains($remarks, '(backfilled)')) {
                $html .= '<span class="badge bg-light text-muted border me-1">Backfilled</span>';
                $cleanRemarks = trim(str_replace('(backfilled)', '', $remarks));
                if ($cleanRemarks !== '') {
                    $html .= e($cleanRemarks);
                }
            } else {
                $html .= e($remarks);
            }
        } else {
            $html .= '<span class="text-muted">—</span>';
        }
        $html .= '</td>';

        $html .= '</tr>';
    }
    return $html;
}

// Helper for rendering pagination HTML
function render_material_pagination_html(int $page, int $totalPages, int $totalRecords): string {
    if ($totalPages <= 1) return '';
    $out = '<div class="panel-body d-flex justify-content-between align-items-center flex-wrap gap-2 border-top py-3 px-3">';
    $out .= '<div class="small text-muted">Showing page <strong>' . $page . '</strong> of <strong>' . $totalPages . '</strong> (' . $totalRecords . ' total records)</div>';
    $out .= '<nav aria-label="Material log pagination"><ul class="pagination pagination-sm mb-0">';
    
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

// 8. AJAX JSON Response (Live filtering without page reload)
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success'         => true,
        'html'            => render_material_rows($events),
        'pagination_html' => render_material_pagination_html($page, $totalPages, $totalRecords),
        'summary'         => [
            'total'            => $summaryFilteredEvents,
            'inward_received'  => $summaryInwardReceivedToday,
            'outward_released' => $summaryOutwardReleasedToday,
            'vehicles_inside'  => $summaryVehiclesCurrentlyInside,
            'returns_pending'  => $summaryReturnsPending,
        ],
        'pagination'      => [
            'page'          => $page,
            'total_pages'   => $totalPages,
            'total_records' => $totalRecords,
            'start_record'  => $startRecord,
            'end_record'    => $endRecord,
            'date_from'     => $dateFrom,
            'date_to'       => $dateTo,
            'formatted_date_from' => !empty($dateFrom) ? format_date($dateFrom) : '',
            'formatted_date_to'   => !empty($dateTo) ? format_date($dateTo) : ''
        ],
        'gates'           => $siteGates
    ]);
    exit;
}

$exportUrl = '?' . http_build_query(array_merge($_GET, ['export' => 'csv']));

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$headerActions = can('materiallog', 'export')
               ? ('<a href="' . e($exportUrl) . '" id="btnExportCsv" class="btn btn-outline-slate d-inline-flex align-items-center gap-1 shadow-sm" title="Download filtered material log as CSV">'
                  . '<i class="bi bi-download me-1"></i><span>Export CSV</span></a>')
               : '';

page_header(
    'Material log',
    'Comprehensive register of material gate movements including receipts, releases, returns, and vehicle gate crossings.',
    $headerActions,
    [
        ['label' => 'Materials'],
        ['label' => 'Material log']
    ]
);
?>

<!-- Summary Strip KPI Tiles -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-4 col-xl">
    <div class="stat-card stat-primary">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-journal-arrow-up"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valFilteredEvents"><?= $summaryFilteredEvents ?></div>
        <div class="stat-label">Events (filtered)</div>
        <div class="stat-note">Logged movements</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl">
    <div class="stat-card stat-success">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-box-arrow-in-down"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valInwardReceived"><?= $summaryInwardReceivedToday ?></div>
        <div class="stat-label">Inward received today</div>
        <div class="stat-note">Deliveries received</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl">
    <div class="stat-card stat-info">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-box-arrow-up"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valOutwardReleased"><?= $summaryOutwardReleasedToday ?></div>
        <div class="stat-label">Outward released today</div>
        <div class="stat-note">Dispatched passes</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl">
    <div class="stat-card stat-warning">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-truck"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valVehiclesInside"><?= $summaryVehiclesCurrentlyInside ?></div>
        <div class="stat-label">Vehicles inside</div>
        <div class="stat-note">Open material vehicles</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl">
    <div class="stat-card stat-neutral">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-arrow-return-left"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valReturnsPending"><?= $summaryReturnsPending ?></div>
        <div class="stat-label">Returns pending</div>
        <div class="stat-note">Open returnable items</div>
      </div>
    </div>
  </div>
</div>

<!-- Main Table Panel -->
<div class="panel">
  <!-- Table Header Filter Bar -->
  <div class="table-filter-bar flex-wrap gap-2">
    <!-- Search Box -->
    <div class="table-filter-search flex-grow-1" style="min-width: 240px;">
      <i class="bi bi-search"></i>
      <input type="search" class="form-control" placeholder="Search pass no., party, vehicle, driver, guard..." id="filterSearch" value="<?= e($search) ?>" aria-label="Search filter">
    </div>

    <!-- Filter Controls Row -->
    <div class="d-flex align-items-center gap-2 flex-wrap ms-auto">
      <div class="d-inline-flex align-items-center gap-1">
        <input type="date" class="form-control w-auto" id="filterDateFrom" title="From date" aria-label="From date" value="<?= e($dateFrom) ?>">
        <span class="text-muted small">to</span>
        <input type="date" class="form-control w-auto" id="filterDateTo" title="To date" aria-label="To date" value="<?= e($dateTo) ?>">
      </div>

      <select class="form-select w-auto" id="filterSite" aria-label="Site filter">
        <?php foreach ($allSites as $s): ?>
          <option value="<?= e($s['site_name']) ?>" <?= $s['site_name'] === $selectedSite ? 'selected' : '' ?>>
            <?= e($s['site_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>

      <select class="form-select w-auto" id="filterGate" aria-label="Gate filter">
        <option value="all">All gates</option>
        <?php foreach ($siteGates as $g): ?>
          <option value="<?= (int)$g['id'] ?>" <?= (string)$g['id'] === $filterGate ? 'selected' : '' ?>>
            <?= e($g['gate_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>

      <select class="form-select w-auto" id="filterEventType" aria-label="Event type filter">
        <option value="all" <?= $filterEventType === 'all' ? 'selected' : '' ?>>All event types</option>
        <option value="Receive" <?= $filterEventType === 'Receive' ? 'selected' : '' ?>>Receive</option>
        <option value="Release" <?= $filterEventType === 'Release' ? 'selected' : '' ?>>Release</option>
        <option value="Return" <?= $filterEventType === 'Return' ? 'selected' : '' ?>>Return</option>
        <option value="Vehicle exit" <?= $filterEventType === 'Vehicle exit' ? 'selected' : '' ?>>Vehicle exit</option>
      </select>

      <button type="button" class="btn btn-action-icon" id="btnResetFilters" title="Reset all filters" data-bs-toggle="tooltip">
        <i class="bi bi-arrow-counterclockwise"></i>
      </button>
    </div>
  </div>

  <!-- Table Head Info -->
  <div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2 py-2 px-3 border-bottom">
    <div class="small text-muted" id="tableCountLabel">
      Showing <strong><?= $startRecord ?></strong>–<strong><?= $endRecord ?></strong> of <strong><?= $totalRecords ?></strong> records
      <?php if (!empty($dateFrom) && !empty($dateTo)): ?>
        <span class="ms-1">· Date: <span class="mono fw-medium"><?= e(format_date($dateFrom)) ?></span> to <span class="mono fw-medium"><?= e(format_date($dateTo)) ?></span></span>
      <?php elseif (!empty($dateFrom)): ?>
        <span class="ms-1">· From: <span class="mono fw-medium"><?= e(format_date($dateFrom)) ?></span></span>
      <?php elseif (!empty($dateTo)): ?>
        <span class="ms-1">· Up to: <span class="mono fw-medium"><?= e(format_date($dateTo)) ?></span></span>
      <?php endif; ?>
    </div>
    <div class="small text-muted">
      <span class="text-secondary"><i class="bi bi-info-circle me-1"></i>Click any row to inspect gate record; click pass no. to open full pass</span>
    </div>
  </div>

  <!-- Table Responsive -->
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="materialLogTable">
      <thead class="table-light">
        <tr>
          <th class="text-nowrap">Date/time</th>
          <th>Event</th>
          <th>Pass no.</th>
          <th>Party / destination</th>
          <th>Items / quantity</th>
          <th>Gate</th>
          <th>Guard</th>
          <th>Vehicle</th>
          <th>Driver</th>
          <th>Remarks</th>
        </tr>
      </thead>
      <tbody id="materialLogTbody">
        <?= render_material_rows($events) ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination Container -->
  <div id="paginationContainer">
    <?= render_material_pagination_html($page, $totalPages, $totalRecords) ?>
  </div>
</div>

<!-- Read-Only Material Gate Event Detail Modal -->
<div class="modal fade" id="materialDetailModal" tabindex="-1" aria-labelledby="materialDetailTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 shadow">
      <!-- Modal Header -->
      <div class="modal-header border-bottom bg-light py-3 px-4">
        <div>
          <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
            <h2 class="h5 modal-title fw-bold text-dark mb-0" id="mPassCode">Pass Details</h2>
            <span id="mEventBadge"></span>
            <span id="mMovementBadge" class="badge bg-secondary-subtle text-secondary"></span>
          </div>
          <div class="text-muted small">
            Site: <span class="fw-semibold text-dark" id="mSiteName"></span>
            · Status: <span class="mono text-dark fw-medium" id="mMovementStatus"></span>
          </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <!-- Modal Body -->
      <div class="modal-body p-4">
        <div class="row g-4">
          <!-- 1. Movement & Party Information -->
          <div class="col-md-6">
            <div class="card h-100 border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-3 d-flex align-items-center gap-2">
                <i class="bi bi-box-seam text-primary"></i>
                <span>Material Movement Info</span>
              </div>
              <table class="table table-sm table-borderless small mb-0">
                <tr>
                  <td class="text-muted" style="width: 130px;">Party / Supplier:</td>
                  <td class="fw-medium text-dark" id="mParty"></td>
                </tr>
                <tr>
                  <td class="text-muted">Destination:</td>
                  <td class="text-dark" id="mDestination"></td>
                </tr>
                <tr>
                  <td class="text-muted">Kind:</td>
                  <td class="text-dark" id="mKind"></td>
                </tr>
                <tr>
                  <td class="text-muted">Purpose:</td>
                  <td class="text-dark" id="mPurpose"></td>
                </tr>
                <tr>
                  <td class="text-muted">Pass Status:</td>
                  <td class="text-dark" id="mPassStatus"></td>
                </tr>
              </table>
              <div class="mt-3 pt-3 border-top">
                <a href="#" id="mViewPassLink" class="btn btn-sm btn-outline-primary w-100">
                  <i class="bi bi-box-arrow-up-right me-1"></i>Open full pass record
                </a>
              </div>
            </div>
          </div>

          <!-- 2. Gate Verification & Guard Card -->
          <div class="col-md-6">
            <div class="card h-100 border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-3 d-flex align-items-center gap-2">
                <i class="bi bi-shield-check text-success"></i>
                <span>Gate & Verification</span>
              </div>
              <table class="table table-sm table-borderless small mb-0">
                <tr>
                  <td class="text-muted" style="width: 130px;">Gate Event Time:</td>
                  <td class="mono fw-medium text-dark" id="mEventTime"></td>
                </tr>
                <tr>
                  <td class="text-muted">Gate Name:</td>
                  <td class="fw-medium text-dark" id="mGateName"></td>
                </tr>
                <tr>
                  <td class="text-muted">Guard / Staff:</td>
                  <td class="text-dark" id="mGuardName"></td>
                </tr>
                <tr>
                  <td class="text-muted">Vehicle Number:</td>
                  <td class="mono text-dark" id="mVehicleNumber"></td>
                </tr>
                <tr>
                  <td class="text-muted">Driver Name:</td>
                  <td class="text-dark" id="mDriverName"></td>
                </tr>
              </table>
            </div>
          </div>

          <!-- 3. Items Summary -->
          <div class="col-12">
            <div class="card border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-2 d-flex align-items-center gap-2">
                <i class="bi bi-card-checklist text-info"></i>
                <span>Items & Quantity</span>
              </div>
              <div class="small text-secondary" id="mItemsDetail"></div>
            </div>
          </div>

          <!-- 4. Event Remarks -->
          <div class="col-12">
            <div class="card border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-2 d-flex align-items-center gap-2">
                <i class="bi bi-chat-left-text text-secondary"></i>
                <span>Remarks / Log Notes</span>
              </div>
              <div class="small text-dark" id="mRemarks"></div>
            </div>
          </div>
        </div>
      </div>

      <div class="modal-footer border-top bg-light py-2 px-4">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';

$extraScripts = <<<JS
<script>
document.addEventListener('DOMContentLoaded', () => {
  const modalEl = document.getElementById('materialDetailModal');
  const modal = modalEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(modalEl) : null;

  const searchInput    = document.getElementById('filterSearch');
  const dateFromInput  = document.getElementById('filterDateFrom');
  const dateToInput    = document.getElementById('filterDateTo');
  const siteSelect     = document.getElementById('filterSite');
  const gateSelect     = document.getElementById('filterGate');
  const eventTypeSelect= document.getElementById('filterEventType');
  const btnReset       = document.getElementById('btnResetFilters');
  const exportBtn      = document.getElementById('btnExportCsv');

  let debounceTimer = null;
  let currentPage = {$page};

  function bindRowClickEvents() {
    document.querySelectorAll('.material-row').forEach(row => {
      row.onclick = (e) => {
        if (e.target.closest('a') || e.target.closest('button')) {
          return;
        }
        const dataJson = row.getAttribute('data-event');
        if (!dataJson) return;
        try {
          const ev = JSON.parse(dataJson);
          populateDetailModal(ev);
          if (modal) {
            modal.show();
          } else if (modalEl && window.bootstrap) {
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
          }
        } catch (err) {
          console.error('Error parsing event payload', err);
        }
      };
    });

    const btnEmptyReset = document.getElementById('btnEmptyReset');
    if (btnEmptyReset) {
      btnEmptyReset.onclick = resetFilters;
    }
  }

  bindRowClickEvents();

  function triggerLoad(resetPage = false) {
    if (resetPage) currentPage = 1;
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(() => {
      loadMaterialLogs();
    }, 250);
  }

  // Filter input listeners
  searchInput.addEventListener('input', () => triggerLoad(true));
  dateFromInput.addEventListener('change', () => triggerLoad(true));
  dateToInput.addEventListener('change', () => triggerLoad(true));
  siteSelect.addEventListener('change', () => {
    gateSelect.value = 'all';
    triggerLoad(true);
  });
  gateSelect.addEventListener('change', () => triggerLoad(true));
  eventTypeSelect.addEventListener('change', () => triggerLoad(true));

  if (btnReset) {
    btnReset.addEventListener('click', resetFilters);
  }

  function resetFilters() {
    searchInput.value = '';
    dateFromInput.value = '';
    dateToInput.value = '';
    gateSelect.value = 'all';
    eventTypeSelect.value = 'all';
    triggerLoad(true);
  }

  // Pagination click delegation
  document.addEventListener('click', e => {
    const pageLink = e.target.closest('.page-nav-link');
    if (pageLink) {
      e.preventDefault();
      const p = parseInt(pageLink.dataset.page, 10);
      if (p && p !== currentPage) {
        currentPage = p;
        triggerLoad(false);
      }
    }
  });

  // AJAX fetch to load filtered results and update UI seamlessly
  async function loadMaterialLogs() {
    const params = new URLSearchParams({
      ajax: '1',
      search: searchInput.value.trim(),
      date_from: dateFromInput.value,
      date_to: dateToInput.value,
      site: siteSelect.value,
      gate: gateSelect.value,
      event_type: eventTypeSelect.value,
      p: currentPage
    });

    // Clean params for URL bar & CSV export
    const cleanParams = new URLSearchParams();
    if (searchInput.value.trim()) cleanParams.set('search', searchInput.value.trim());
    if (dateFromInput.value) cleanParams.set('date_from', dateFromInput.value);
    if (dateToInput.value) cleanParams.set('date_to', dateToInput.value);
    if (siteSelect.value) cleanParams.set('site', siteSelect.value);
    if (gateSelect.value && gateSelect.value !== 'all') cleanParams.set('gate', gateSelect.value);
    if (eventTypeSelect.value && eventTypeSelect.value !== 'all') cleanParams.set('event_type', eventTypeSelect.value);
    if (currentPage > 1) cleanParams.set('p', currentPage);

    const newQuery = cleanParams.toString();
    window.history.replaceState(null, '', newQuery ? ('?' + newQuery) : window.location.pathname);

    if (exportBtn) {
      exportBtn.href = '?' + (newQuery ? (newQuery + '&export=csv') : 'export=csv');
    }

    try {
      const response = await fetch('?' + params.toString(), {
        headers: { 'Accept': 'application/json' }
      });
      if (!response.ok) return;
      const res = await response.json();
      if (!res.success) return;

      // Update table body
      const tbody = document.getElementById('materialLogTbody');
      if (tbody) tbody.innerHTML = res.html;

      // Update KPI strip values
      if (res.summary) {
        const elTot = document.getElementById('valFilteredEvents');
        const elInw = document.getElementById('valInwardReceived');
        const elOut = document.getElementById('valOutwardReleased');
        const elVeh = document.getElementById('valVehiclesInside');
        const elRet = document.getElementById('valReturnsPending');

        if (elTot) elTot.textContent = res.summary.total;
        if (elInw) elInw.textContent = res.summary.inward_received;
        if (elOut) elOut.textContent = res.summary.outward_released;
        if (elVeh) elVeh.textContent = res.summary.vehicles_inside;
        if (elRet) elRet.textContent = res.summary.returns_pending;
      }

      // Update table count indicator
      const countEl = document.getElementById('tableCountLabel');
      if (countEl && res.pagination) {
        const dFrom = res.pagination.formatted_date_from || res.pagination.date_from;
        const dTo   = res.pagination.formatted_date_to || res.pagination.date_to;
        let countText = 'Showing <strong>' + res.pagination.start_record + '</strong>–<strong>' + res.pagination.end_record + '</strong> of <strong>' + res.pagination.total_records + '</strong> records';
        if (dFrom && dTo) {
          countText += ' <span class="ms-1">· Date: <span class="mono fw-medium">' + escapeHtml(dFrom) + '</span> to <span class="mono fw-medium">' + escapeHtml(dTo) + '</span></span>';
        } else if (dFrom) {
          countText += ' <span class="ms-1">· From: <span class="mono fw-medium">' + escapeHtml(dFrom) + '</span></span>';
        } else if (dTo) {
          countText += ' <span class="ms-1">· Up to: <span class="mono fw-medium">' + escapeHtml(dTo) + '</span></span>';
        }
        countEl.innerHTML = countText;
      }

      // Update pagination links
      const paginationContainer = document.getElementById('paginationContainer');
      if (paginationContainer) {
        paginationContainer.innerHTML = res.pagination_html || '';
      }

      // Re-populate gate select if gates list returned
      if (res.gates && Array.isArray(res.gates)) {
        const curGate = gateSelect.value;
        let optHtml = '<option value="all">All gates</option>';
        res.gates.forEach(g => {
          const sel = String(g.id) === curGate ? ' selected' : '';
          optHtml += '<option value="' + g.id + '"' + sel + '>' + escapeHtml(g.gate_name) + '</option>';
        });
        gateSelect.innerHTML = optHtml;
      }

      // Re-bind click handlers to rows
      bindRowClickEvents();
    } catch (err) {
      console.warn('Material live filter error:', err);
    }
  }

  function populateDetailModal(ev) {
    document.getElementById('mPassCode').textContent = ev.pass_code;
    document.getElementById('mSiteName').textContent = ev.site_name;
    document.getElementById('mMovementStatus').textContent = ev.movement_status;
    document.getElementById('mMovementBadge').textContent = ev.movement_type;

    // Event Badge
    const badgeContainer = document.getElementById('mEventBadge');
    let badgeClass = 'bg-secondary-subtle text-secondary';
    let iconClass = 'bi-box-arrow-right';
    if (ev.event_type === 'Receive') {
      badgeClass = 'bg-success-subtle text-success border border-success-subtle';
      iconClass = 'bi-box-arrow-in-down';
    } else if (ev.event_type === 'Release') {
      badgeClass = 'bg-primary-subtle text-primary border border-primary-subtle';
      iconClass = 'bi-box-arrow-up';
    } else if (ev.event_type === 'Return') {
      badgeClass = 'bg-info-subtle text-info-emphasis border border-info-subtle';
      iconClass = 'bi-arrow-return-left';
    }
    badgeContainer.innerHTML = '<span class="badge ' + badgeClass + '"><i class="bi ' + iconClass + ' me-1"></i>' + escapeHtml(ev.event_type) + '</span>';

    // Movement details
    document.getElementById('mParty').textContent = ev.party;
    document.getElementById('mDestination').textContent = ev.destination;
    document.getElementById('mKind').textContent = ev.kind;
    document.getElementById('mPurpose').textContent = ev.purpose;
    document.getElementById('mPassStatus').textContent = ev.pass_status;
    
    // View link
    const viewLink = document.getElementById('mViewPassLink');
    if (viewLink) {
      viewLink.href = ev.view_url;
    }

    // Gate & Guard
    document.getElementById('mEventTime').textContent = ev.event_time;
    document.getElementById('mGateName').textContent = ev.gate_name;
    document.getElementById('mGuardName').textContent = ev.guard_name;
    document.getElementById('mVehicleNumber').textContent = ev.vehicle_number;
    document.getElementById('mDriverName').textContent = ev.driver_name;

    // Items
    document.getElementById('mItemsDetail').textContent = ev.items_summary;

    // Remarks
    document.getElementById('mRemarks').textContent = ev.remarks;
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
});
</script>
JS;
require_once __DIR__ . '/../../includes/footerscript.php';
?>


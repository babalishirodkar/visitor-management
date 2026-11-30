<?php
$pageTitle = 'Visit log';
$activeNav = 'visitlog';

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';

// Check role permissions: visible to super_admin, org_admin, security, auditor
if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view the Visit Log.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$db = get_db();
$currentUser = get_current_user_info();
$currentRole = $_SESSION['role'] ?? ($currentUser['role'] ?? 'super_admin');
$canViewFullId = in_array($currentRole, ['super_admin', 'org_admin', 'security'], true);

// Helper for masking ID number
function mask_id_proof(?string $idNum, bool $canViewFull): string {
    if (empty($idNum) || $idNum === '—') return '—';
    if ($canViewFull) return $idNum;
    $clean = trim($idNum);
    $len = strlen($clean);
    if ($len <= 4) return $clean;
    $last4 = substr($clean, -4);
    return '•••• •••• ' . $last4;
}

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

// 2. Fetch Gates for selected site
$gateStmt = $db->prepare("SELECT id, gate_name, gate_type FROM gates WHERE site_id = ? AND is_active = 1 ORDER BY gate_name ASC");
$gateStmt->execute([$selectedSiteId]);
$siteGates = $gateStmt->fetchAll(PDO::FETCH_ASSOC);

// 3. Process Filter Inputs (Show all history by default)
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to'] ?? '');
$filterGate = trim($_GET['gate'] ?? 'all');
$filterType = strtolower(trim($_GET['type'] ?? 'all'));
$filterStatus = trim($_GET['status'] ?? 'all');
$search = trim($_GET['search'] ?? '');

// Build WHERE conditions
$where = ["l.site_id = ?"];
$params = [$selectedSiteId];

// Date filter
if ($dateFrom !== '' && $dateTo !== '') {
    $where[] = "DATE(l.check_in_time) BETWEEN ? AND ?";
    $params[] = $dateFrom;
    $params[] = $dateTo;
} elseif ($dateFrom !== '') {
    $where[] = "DATE(l.check_in_time) >= ?";
    $params[] = $dateFrom;
} elseif ($dateTo !== '') {
    $where[] = "DATE(l.check_in_time) <= ?";
    $params[] = $dateTo;
}

// Gate filter
if ($filterGate !== '' && strtolower($filterGate) !== 'all') {
    $where[] = "(l.gate_id = ? OR l.check_out_gate_id = ?)";
    $params[] = (int)$filterGate;
    $params[] = (int)$filterGate;
}

// Type filter (Appointment vs Walk-in)
if ($filterType === 'appointment') {
    $where[] = "(a.is_walkin = 0 OR a.is_walkin IS NULL)";
} elseif ($filterType === 'walkin' || $filterType === 'walk-in') {
    $where[] = "a.is_walkin = 1";
}

// Status filter (Inside vs Exited)
if (strtolower($filterStatus) === 'inside') {
    $where[] = "l.occupancy_status = 'Inside'";
} elseif (strtolower($filterStatus) === 'exited') {
    $where[] = "l.occupancy_status = 'Exited'";
}

// Search filter (visitor name, pass number, phone or appointment ref)
if ($search !== '') {
    $term = "%{$search}%";
    $where[] = "(v.name LIKE ? OR p.pass_number LIKE ? OR v.phone LIKE ? OR a.appointment_ref LIKE ? OR v.company LIKE ?)";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

$whereSql = implode(" AND ", $where);

// 4. CSV Export Handler (downloads all filtered results)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!can('visitlog', 'export')) {
        http_response_code(403);
        die("You do not have permission to export visit logs.");
    }
    $sqlExport = "SELECT 
                    l.id AS log_id,
                    l.check_in_time,
                    l.check_out_time,
                    l.occupancy_status,
                    l.remarks,
                    p.pass_number,
                    a.appointment_ref,
                    a.is_walkin,
                    a.purpose,
                    a.destination,
                    v.name AS visitor_name,
                    v.company AS visitor_company,
                    v.phone AS visitor_phone,
                    COALESCE(vc.category_name, 'Visitor') AS visitor_category,
                    u_host.name AS host_name,
                    COALESCE(d.dept_name, 'General') AS department_name,
                    u_in.name AS in_guard_name,
                    u_out.name AS out_guard_name,
                    g_in.gate_name AS in_gate_name,
                    g_out.gate_name AS out_gate_name,
                    s.site_name
                  FROM gate_logs l
                  JOIN gate_passes p ON l.pass_id = p.id
                  LEFT JOIN appointments a ON p.appointment_id = a.id
                  LEFT JOIN visitors v ON (p.visitor_id = v.id OR a.visitor_id = v.id)
                  LEFT JOIN visitor_categories vc ON v.category_id = vc.id
                  LEFT JOIN users u_host ON (a.host_user_id = u_host.id OR p.host_user_id = u_host.id)
                  LEFT JOIN departments d ON a.dept_id = d.id
                  LEFT JOIN users u_in ON l.check_in_guard_id = u_in.id
                  LEFT JOIN users u_out ON l.check_out_guard_id = u_out.id
                  LEFT JOIN gates g_in ON l.gate_id = g_in.id
                  LEFT JOIN gates g_out ON l.check_out_gate_id = g_out.id
                  JOIN sites s ON l.site_id = s.id
                  WHERE {$whereSql}
                  ORDER BY l.check_in_time DESC";

    $stmtExport = $db->prepare($sqlExport);
    $stmtExport->execute($params);
    $exportRows = $stmtExport->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="visit_log_' . date('Ymd_His') . '.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    // Output UTF-8 BOM for Microsoft Excel compatibility
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($out, [
        'Log ID',
        'Date',
        'Visitor Name',
        'Company',
        'Category',
        'Type',
        'Host Employee',
        'Department',
        'Pass Number',
        'Appointment Ref',
        'Purpose',
        'Destination',
        'Check-in Gate',
        'Check-in Time',
        'Check-in Guard',
        'Check-out Gate',
        'Check-out Time',
        'Check-out Guard',
        'Time Inside',
        'Status',
        'Remarks'
    ]);

    foreach ($exportRows as $row) {
        $inTs = strtotime($row['check_in_time']);
        $outTs = !empty($row['check_out_time']) ? strtotime($row['check_out_time']) : null;
        $isInside = ($row['occupancy_status'] === 'Inside');

        $durationSec = $outTs ? max(0, $outTs - $inTs) : max(0, time() - $inTs);
        $hours = floor($durationSec / 3600);
        $mins = floor(($durationSec % 3600) / 60);
        $timeInsideStr = ($hours > 0 ? "{$hours}h " : "") . "{$mins}m";
        if ($isInside) {
            $timeInsideStr .= " (Running)";
        }

        $typeStr = ((int)($row['is_walkin'] ?? 0) === 1) ? 'Walk-in' : 'Appointment';

        fputcsv($out, [
            $row['log_id'],
            format_date($inTs),
            $row['visitor_name'] ?: 'Visitor',
            $row['visitor_company'] ?: 'Self',
            $row['visitor_category'],
            $typeStr,
            $row['host_name'] ?: '—',
            $row['department_name'] ?: 'General',
            $row['pass_number'],
            $row['appointment_ref'] ?: '—',
            $row['purpose'] ?: '—',
            $row['destination'] ?: '—',
            $row['in_gate_name'] ?: 'Gate 1',
            format_time($inTs),
            $row['in_guard_name'] ?: 'Security',
            $row['out_gate_name'] ?: ($isInside ? '—' : ($row['in_gate_name'] ?: 'Gate 1')),
            $outTs ? format_time($outTs) : '—',
            $row['out_guard_name'] ?: ($isInside ? '—' : 'Security'),
            $timeInsideStr,
            $row['occupancy_status'],
            $row['remarks'] ?: ''
        ]);
    }
    fclose($out);
    exit;
}

// 5. Compute Summary Strip Metrics
$sqlStats = "SELECT 
                COUNT(*) AS total_entries,
                SUM(CASE WHEN l.occupancy_status = 'Inside' THEN 1 ELSE 0 END) AS count_inside,
                SUM(CASE WHEN l.occupancy_status = 'Inside' THEN l.entered_count - l.exited_count ELSE 0 END) AS people_inside,
                SUM(CASE WHEN l.occupancy_status = 'Exited' THEN 1 ELSE 0 END) AS count_exited,
                AVG(TIMESTAMPDIFF(SECOND, l.check_in_time, COALESCE(l.check_out_time, NOW()))) AS avg_seconds
             FROM gate_logs l
             JOIN gate_passes p ON l.pass_id = p.id
             LEFT JOIN appointments a ON p.appointment_id = a.id
             LEFT JOIN visitors v ON (p.visitor_id = v.id OR a.visitor_id = v.id)
             LEFT JOIN visitor_categories vc ON v.category_id = vc.id
             LEFT JOIN users u_host ON (a.host_user_id = u_host.id OR p.host_user_id = u_host.id)
             WHERE {$whereSql}";

$stmtStats = $db->prepare($sqlStats);
$stmtStats->execute($params);
$statsRow = $stmtStats->fetch(PDO::FETCH_ASSOC);

$summaryTotal = (int)($statsRow['total_entries'] ?? 0);
$summaryInside = (int)($statsRow['count_inside'] ?? 0);
$summaryPeopleInside = (int)($statsRow['people_inside'] ?? 0);
$summaryExited = (int)($statsRow['count_exited'] ?? 0);
$avgSec = (int)($statsRow['avg_seconds'] ?? 0);

if ($avgSec > 0) {
    $avgH = floor($avgSec / 3600);
    $avgM = floor(($avgSec % 3600) / 60);
    $avgDurationFormatted = ($avgH > 0 ? "{$avgH}h " : "") . "{$avgM}m";
} else {
    $avgDurationFormatted = '0m';
}

// 6. Pagination (25 rows per page)
$perPage = 25;
$totalRecords = $summaryTotal;
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$page = max(1, min($totalPages, (int)($_GET['p'] ?? 1)));
$offset = ($page - 1) * $perPage;

$startRecord = $totalRecords > 0 ? $offset + 1 : 0;
$endRecord   = min($offset + $perPage, $totalRecords);

// 7. Main Paginated Data Query
$sqlData = "SELECT 
                l.id AS log_id,
                l.check_in_time,
                l.check_out_time,
                l.occupancy_status,
                l.remarks,
                l.created_at,
                
                p.id AS pass_id,
                p.pass_number,
                p.pass_type,
                p.valid_until,
                p.issued_at,
                p.status AS pass_status,
                p.badge_printed,
                
                a.id AS appointment_id,
                a.appointment_ref,
                a.is_walkin,
                a.purpose,
                a.destination,
                a.scheduled_date,
                a.start_time,
                a.duration AS scheduled_duration,
                a.status AS apt_status,
                
                v.id AS visitor_id,
                v.visitor_code,
                v.name AS visitor_name,
                v.company AS visitor_company,
                v.phone AS visitor_phone,
                v.email AS visitor_email,
                v.id_proof_type,
                v.id_proof_number,
                COALESCE(vc.category_name, 'Visitor') AS visitor_category,
                
                u_host.name AS host_name,
                u_host.email AS host_email,
                COALESCE(d.dept_name, 'General') AS department_name,
                
                u_in.name AS in_guard_name,
                u_out.name AS out_guard_name,
                
                g_in.gate_name AS in_gate_name,
                g_out.gate_name AS out_gate_name,
                
                s.id AS site_id,
                s.site_name,

                appr.approval_code,
                appr.status AS approval_status,
                appr.comments AS approval_comments,
                appr.action_taken_at AS approval_action_at,
                u_appr.name AS approver_name

            FROM gate_logs l
            JOIN gate_passes p ON l.pass_id = p.id
            LEFT JOIN appointments a ON p.appointment_id = a.id
            LEFT JOIN visitors v ON (p.visitor_id = v.id OR a.visitor_id = v.id)
            LEFT JOIN visitor_categories vc ON v.category_id = vc.id
            LEFT JOIN users u_host ON (a.host_user_id = u_host.id OR p.host_user_id = u_host.id)
            LEFT JOIN departments d ON a.dept_id = d.id
            LEFT JOIN users u_in ON l.check_in_guard_id = u_in.id
            LEFT JOIN users u_out ON l.check_out_guard_id = u_out.id
            LEFT JOIN gates g_in ON l.gate_id = g_in.id
            LEFT JOIN gates g_out ON l.check_out_gate_id = g_out.id
            JOIN sites s ON l.site_id = s.id
            LEFT JOIN approvals appr ON (appr.entity_type = 'appointments' AND appr.entity_id = a.id)
            LEFT JOIN users u_appr ON appr.approver_user_id = u_appr.id

            WHERE {$whereSql}
            ORDER BY l.check_in_time DESC
            LIMIT {$perPage} OFFSET {$offset}";

$stmtData = $db->prepare($sqlData);
$stmtData->execute($params);
$logs = $stmtData->fetchAll(PDO::FETCH_ASSOC);

// Helper for rendering table rows (both server-side and AJAX)
function render_visit_rows(array $logs, bool $canViewFullId): string {
    if (empty($logs)) {
        return '<tr>
            <td colspan="12" class="text-center py-5 text-muted">
              <div class="py-4">
                <i class="bi bi-journal-x fs-1 d-block mb-2 text-secondary opacity-50"></i>
                <h3 class="h6 fw-semibold text-dark mb-1">No gate entries found for these filters</h3>
                <p class="small text-muted mb-3">Try adjusting your date range, gate, or search terms to locate records.</p>
                <button type="button" class="btn btn-sm btn-outline-slate" id="btnEmptyReset">
                  <i class="bi bi-arrow-counterclockwise me-1"></i>Reset all filters
                </button>
              </div>
            </td>
          </tr>';
    }

    $html = '';
    foreach ($logs as $row) {
        $inTs = strtotime($row['check_in_time']);
        $outTs = !empty($row['check_out_time']) ? strtotime($row['check_out_time']) : null;
        $isInside = ($row['occupancy_status'] === 'Inside');
        $validUntilTs = !empty($row['valid_until']) ? strtotime($row['valid_until']) : null;
        $isOverdue = ($isInside && $validUntilTs && $validUntilTs < time());

        $durationSec = $outTs ? max(0, $outTs - $inTs) : max(0, time() - $inTs);
        $hours = floor($durationSec / 3600);
        $mins = floor(($durationSec % 3600) / 60);
        $durationDisplay = ($hours > 0 ? "{$hours}h " : "") . "{$mins}m";

        $isWalkin = (int)($row['is_walkin'] ?? 0) === 1;
        $typeLabel = $isWalkin ? 'Walk-in' : 'Appointment';

        $maskedId = mask_id_proof($row['id_proof_number'], $canViewFullId);

        // JSON payload for modal
        $rowPayload = json_encode([
            'log_id'          => (int)$row['log_id'],
            'date'            => format_date($inTs),
            'visitor_name'    => $row['visitor_name'] ?: 'Visitor',
            'visitor_company' => $row['visitor_company'] ?: 'Self',
            'visitor_phone'   => $row['visitor_phone'] ?: '—',
            'visitor_email'   => $row['visitor_email'] ?: '—',
            'visitor_category'=> $row['visitor_category'],
            'id_proof_type'   => $row['id_proof_type'] ?: 'National ID / Aadhaar',
            'id_proof_number' => $maskedId,
            'is_id_unmasked'  => $canViewFullId,
            'type'            => $typeLabel,
            'is_walkin'       => $isWalkin,
            'host_name'       => $row['host_name'] ?: '—',
            'host_email'      => $row['host_email'] ?: '—',
            'department_name' => $row['department_name'] ?: 'General',
            'pass_number'     => $row['pass_number'],
            'pass_type'       => $row['pass_type'] ?: 'Visitor',
            'pass_status'     => $row['pass_status'] ?: 'Active',
            'valid_until'     => !empty($row['valid_until']) ? format_datetime($row['valid_until']) : '—',
            'appointment_ref' => $row['appointment_ref'] ?: '—',
            'purpose'         => $row['purpose'] ?: 'Site meeting',
            'destination'     => $row['destination'] ?: 'Main Building',
            'scheduled_date'  => !empty($row['scheduled_date']) ? format_date($row['scheduled_date']) : '—',
            'scheduled_time'  => !empty($row['start_time']) ? format_time($row['start_time']) : '—',
            'in_gate_name'    => $row['in_gate_name'] ?: 'Gate 1',
            'check_in_time'   => format_datetime($inTs),
            'in_guard_name'   => $row['in_guard_name'] ?: 'Security Officer',
            'out_gate_name'   => $row['out_gate_name'] ?: ($isInside ? '—' : ($row['in_gate_name'] ?: 'Gate 1')),
            'check_out_time'  => $outTs ? format_datetime($outTs) : 'Still Inside Premises',
            'out_guard_name'  => $row['out_guard_name'] ?: ($isInside ? '—' : 'Security Officer'),
            'time_inside'     => $durationDisplay,
            'is_overdue'      => $isOverdue,
            'occupancy_status'=> $row['occupancy_status'],
            'remarks'         => $row['remarks'] ?: 'No incident or remarks recorded.',
            'site_name'       => $row['site_name'],
            'approval_code'   => $row['approval_code'] ?: '—',
            'approval_status' => $row['approval_status'] ?: ($row['apt_status'] ?: 'Approved'),
            'approval_comments'=> $row['approval_comments'] ?: '',
            'approver_name'   => $row['approver_name'] ?: ($row['host_name'] ?: 'Host Employee')
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        $html .= '<tr class="visit-row" style="cursor: pointer;" data-visit=\'' . $rowPayload . '\' title="Click to view full visit record">';
        $html .= '<td class="text-nowrap mono small">' . format_date($inTs) . '</td>';
        $html .= '<td><span class="fw-semibold text-dark d-block">' . e($row['visitor_name'] ?: 'Visitor') . '</span>';
        $html .= '<span class="sub text-secondary small">' . e($row['visitor_company'] ?: 'Self') . ' · ' . e($row['visitor_category']) . '</span></td>';
        $html .= '<td>' . visit_type_badge($typeLabel, $isWalkin) . '</td>';
        $html .= '<td><span class="text-dark small fw-medium">' . e($row['host_name'] ?: '—') . '</span>';
        $html .= '<span class="sub text-muted small d-block">' . e($row['department_name'] ?: 'General') . '</span></td>';
        $html .= '<td><span class="ref-pill mono fw-bold small text-primary">' . e($row['pass_number']) . '</span></td>';

        $html .= '<td class="small text-nowrap">';
        if ($isInside) {
            $html .= '<span class="text-dark fw-medium">' . e($row['in_gate_name'] ?: 'Gate 1') . '</span>';
            $html .= '<span class="badge bg-light text-muted border ms-1">In</span>';
        } else {
            $html .= '<span class="text-dark">' . e($row['in_gate_name'] ?: 'Gate 1') . '</span>';
            $html .= '<i class="bi bi-arrow-right text-muted mx-1"></i>';
            $html .= '<span class="text-dark">' . e($row['out_gate_name'] ?: ($row['in_gate_name'] ?: 'Gate 1')) . '</span>';
        }
        $html .= '</td>';

        $html .= '<td class="mono small text-nowrap">' . format_time($inTs) . '</td>';
        $html .= '<td class="mono small text-nowrap">' . ($isInside ? '<span class="text-muted">—</span>' : format_time($outTs)) . '</td>';

        $html .= '<td class="mono small text-nowrap">' . e($durationDisplay);
        if ($isInside && $isOverdue) {
            $html .= '<span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1" title="Still inside past validity limit">Overdue</span>';
        }
        $html .= '</td>';

        $html .= '<td class="small text-truncate" style="max-width: 140px;" title="In: ' . e($row['in_guard_name']) . ($outTs ? ' · Out: ' . e($row['out_guard_name']) : '') . '">';
        if ($isInside) {
            $html .= e($row['in_guard_name'] ?: 'Security');
        } else {
            $html .= e($row['in_guard_name'] ?: 'Sec') . ' / ' . e($row['out_guard_name'] ?: 'Sec');
        }
        $html .= '</td>';

        $html .= '<td class="small text-secondary text-truncate" style="max-width: 130px;" title="' . e($row['remarks']) . '">';
        $html .= !empty($row['remarks']) ? e($row['remarks']) : '<span class="text-muted">—</span>';
        $html .= '</td>';

        $html .= '<td class="text-end text-nowrap">';
        if ($isInside) {
            $html .= '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>';
        } else {
            $html .= '<span class="badge bg-light text-secondary border"><i class="bi bi-box-arrow-right me-1"></i>Exited</span>';
        }
        $html .= '</td>';

        $html .= '</tr>';
    }
    return $html;
}

// Helper for rendering pagination HTML
function render_pagination_html(int $page, int $totalPages, int $totalRecords): string {
    if ($totalPages <= 1) return '';
    $out = '<div class="panel-body d-flex justify-content-between align-items-center flex-wrap gap-2 border-top py-3 px-3">';
    $out .= '<div class="small text-muted">Showing page <strong>' . $page . '</strong> of <strong>' . $totalPages . '</strong> (' . $totalRecords . ' total records)</div>';
    $out .= '<nav aria-label="Visit log pagination"><ul class="pagination pagination-sm mb-0">';
    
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
        'html'            => render_visit_rows($logs, $canViewFullId),
        'pagination_html' => render_pagination_html($page, $totalPages, $totalRecords),
        'summary'         => [
            'total'        => $summaryTotal,
            'inside'       => $summaryInside,
            'people_inside' => $summaryPeopleInside,
            'exited'       => $summaryExited,
            'avg_duration' => $avgDurationFormatted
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

$headerActions = can('visitlog', 'export')
               ? ('<a href="' . e($exportUrl) . '" id="btnExportCsv" class="btn btn-outline-slate d-inline-flex align-items-center gap-1 shadow-sm" title="Download filtered visit log as CSV">'
                  . '<i class="bi bi-download me-1"></i><span>Export CSV</span></a>')
               : '';

page_header(
    'Visit log',
    'Comprehensive movement register of gate check-ins, check-outs, occupancy duration, and security guard verifications.',
    $headerActions,
    [
        ['label' => 'Gate & visitors'],
        ['label' => 'Visit log']
    ]
);
?>

<!-- Summary Strip KPI Tiles -->
<div class="row g-3 mb-4">
  <div class="col-6 col-xl-3">
    <div class="stat-card stat-primary">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-journal-text"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valTotalEntries"><?= $summaryTotal ?></div>
        <div class="stat-label">Total entries</div>
        <div class="stat-note">Logged gate movements</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card stat-success">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-people-fill"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valCurrentlyInside"><?= $summaryPeopleInside ?></div>
        <div class="stat-label">People currently inside</div>
        <div class="stat-note">On site now · <span id="valInsideVisits"><?= $summaryInside ?></span> visits</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card stat-neutral">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-box-arrow-right"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valExited"><?= $summaryExited ?></div>
        <div class="stat-label">Exited</div>
        <div class="stat-note">Visits closed</div>
      </div>
    </div>
  </div>
  <div class="col-6 col-xl-3">
    <div class="stat-card stat-info">
      <div class="stat-icon-wrap" aria-hidden="true"><i class="bi bi-clock-history"></i></div>
      <div class="stat-info">
        <div class="stat-value" id="valAvgTime"><?= $avgDurationFormatted ?></div>
        <div class="stat-label">Average time inside</div>
        <div class="stat-note">Mean visit duration</div>
      </div>
    </div>
  </div>
</div>

<!-- Main Table Panel -->
<div class="panel">
  <!-- Table Header Filter Bar (styled exactly like appointment module) -->
  <div class="table-filter-bar flex-wrap gap-2">
    <!-- Search Box -->
    <div class="table-filter-search flex-grow-1" style="min-width: 240px;">
      <i class="bi bi-search"></i>
      <input type="search" class="form-control" placeholder="Search visitor, pass no., phone, ref..." id="filterSearch" value="<?= e($search) ?>" aria-label="Search filter">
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

      <select class="form-select w-auto" id="filterType" aria-label="Type filter">
        <option value="all" <?= $filterType === 'all' ? 'selected' : '' ?>>All types</option>
        <option value="appointment" <?= $filterType === 'appointment' ? 'selected' : '' ?>>Appointment</option>
        <option value="walkin" <?= ($filterType === 'walkin' || $filterType === 'walk-in') ? 'selected' : '' ?>>Walk-in</option>
      </select>

      <select class="form-select w-auto" id="filterStatus" aria-label="Status filter">
        <option value="all" <?= strtolower($filterStatus) === 'all' ? 'selected' : '' ?>>All statuses</option>
        <option value="Inside" <?= strtolower($filterStatus) === 'inside' ? 'selected' : '' ?>>Inside</option>
        <option value="Exited" <?= strtolower($filterStatus) === 'exited' ? 'selected' : '' ?>>Exited</option>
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
      <span class="text-secondary"><i class="bi bi-info-circle me-1"></i>Click any row to view complete visit details</span>
    </div>
  </div>

  <!-- Table Responsive -->
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0" id="visitLogTable">
      <thead class="table-light">
        <tr>
          <th class="text-nowrap">Date</th>
          <th>Visitor &amp; Company</th>
          <th>Type</th>
          <th>Host</th>
          <th>Pass no.</th>
          <th>Gate (in / out)</th>
          <th>Check-in</th>
          <th>Check-out</th>
          <th>Time inside</th>
          <th>Guard (in / out)</th>
          <th>Remarks</th>
          <th class="text-end">Status</th>
        </tr>
      </thead>
      <tbody id="visitLogTbody">
        <?= render_visit_rows($logs, $canViewFullId) ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination Container -->
  <div id="paginationContainer">
    <?= render_pagination_html($page, $totalPages, $totalRecords) ?>
  </div>
</div>

<!-- Read-Only Visit Detail Modal -->
<div class="modal fade" id="visitDetailModal" tabindex="-1" aria-labelledby="visitDetailTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 shadow">
      <!-- Modal Header -->
      <div class="modal-header border-bottom bg-light py-3 px-4">
        <div>
          <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
            <h2 class="h5 modal-title fw-bold text-dark mb-0" id="mVisitorName">Visitor Details</h2>
            <span id="mTypeBadge"></span>
            <span id="mStatusBadge"></span>
          </div>
          <div class="text-muted small">
            Pass: <span class="mono fw-semibold text-primary" id="mPassNumber"></span>
            · Ref: <span class="mono text-dark fw-medium" id="mAptRef"></span>
            · <span id="mSiteName"></span>
          </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <!-- Modal Body -->
      <div class="modal-body p-4">
        <div class="row g-4">
          <!-- 1. Visitor Profile Card -->
          <div class="col-md-6">
            <div class="card h-100 border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-3 d-flex align-items-center gap-2">
                <i class="bi bi-person-badge text-primary"></i>
                <span>Visitor Information</span>
              </div>
              <div class="d-flex align-items-start gap-3 mb-3">
                <div class="avatar-badge fs-4" style="width: 50px; height: 50px; min-width: 50px;" id="mAvatar">V</div>
                <div>
                  <div class="fw-bold text-dark fs-6" id="mCardName">Visitor Name</div>
                  <div class="text-secondary small" id="mCardCompany">Company Name</div>
                  <span class="badge bg-light text-secondary border mt-1" id="mCardCategory">Visitor</span>
                </div>
              </div>
              <div class="row g-2 small">
                <div class="col-sm-6 text-muted">Phone Number:</div>
                <div class="col-sm-6 text-dark mono fw-medium" id="mCardPhone">—</div>
                <div class="col-sm-6 text-muted">Email Address:</div>
                <div class="col-sm-6 text-dark text-truncate" id="mCardEmail">—</div>
                <div class="col-sm-6 text-muted">Document Type:</div>
                <div class="col-sm-6 text-dark fw-medium" id="mCardIdType">—</div>
                <div class="col-sm-6 text-muted">Document Number:</div>
                <div class="col-sm-6 text-dark mono fw-bold" id="mCardIdNum">—</div>
              </div>
            </div>
          </div>

          <!-- 2. Host & Visit Authorization Card -->
          <div class="col-md-6">
            <div class="card h-100 border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-3 d-flex align-items-center gap-2">
                <i class="bi bi-briefcase text-primary"></i>
                <span>Visit &amp; Host Authorization</span>
              </div>
              <div class="row g-2 small">
                <div class="col-sm-5 text-muted">Host Employee:</div>
                <div class="col-sm-7 text-dark fw-semibold" id="mHostName">—</div>
                <div class="col-sm-5 text-muted">Department:</div>
                <div class="col-sm-7 text-dark" id="mDeptName">—</div>
                <div class="col-sm-5 text-muted">Host Contact:</div>
                <div class="col-sm-7 text-dark text-truncate" id="mHostEmail">—</div>
                <div class="col-sm-5 text-muted">Purpose of Visit:</div>
                <div class="col-sm-7 text-dark fw-medium" id="mPurpose">—</div>
                <div class="col-sm-5 text-muted">Destination:</div>
                <div class="col-sm-7 text-dark" id="mDestination">—</div>
                <div class="col-sm-5 text-muted">Approval Status:</div>
                <div class="col-sm-7" id="mApprStatus">—</div>
                <div class="col-sm-5 text-muted">Authorized By:</div>
                <div class="col-sm-7 text-dark" id="mApproverName">—</div>
              </div>
            </div>
          </div>

          <!-- 3. Gate Movement & Guard Log Card -->
          <div class="col-12">
            <div class="card border rounded-3 p-3 bg-white">
              <div class="fw-bold text-dark border-bottom pb-2 mb-3 d-flex align-items-center gap-2">
                <i class="bi bi-door-open text-primary"></i>
                <span>Gate Entry &amp; Exit Verification</span>
              </div>
              <div class="row g-3">
                <!-- Check-in side -->
                <div class="col-md-6 border-end">
                  <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                      <i class="bi bi-box-arrow-in-right me-1"></i>Check-in Recorded
                    </span>
                  </div>
                  <div class="row g-2 small">
                    <div class="col-sm-4 text-muted">Time:</div>
                    <div class="col-sm-8 text-dark mono fw-semibold" id="mCheckInTime">—</div>
                    <div class="col-sm-4 text-muted">Entry Gate:</div>
                    <div class="col-sm-8 text-dark fw-medium" id="mInGate">—</div>
                    <div class="col-sm-4 text-muted">Verified By:</div>
                    <div class="col-sm-8 text-dark" id="mInGuard">—</div>
                  </div>
                </div>

                <!-- Check-out side -->
                <div class="col-md-6">
                  <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle px-2 py-1" id="mExitBadge">
                      <i class="bi bi-box-arrow-right me-1"></i>Check-out Recorded
                    </span>
                  </div>
                  <div class="row g-2 small">
                    <div class="col-sm-4 text-muted">Time:</div>
                    <div class="col-sm-8 text-dark mono fw-semibold" id="mCheckOutTime">—</div>
                    <div class="col-sm-4 text-muted">Exit Gate:</div>
                    <div class="col-sm-8 text-dark fw-medium" id="mOutGate">—</div>
                    <div class="col-sm-4 text-muted">Processed By:</div>
                    <div class="col-sm-8 text-dark" id="mOutGuard">—</div>
                  </div>
                </div>
              </div>

              <!-- Occupancy Duration & Overdue Warning -->
              <div class="mt-3 pt-3 border-top d-flex align-items-center justify-content-between flex-wrap gap-2 small">
                <div>
                  <span class="text-muted">Total Time Inside Premises:</span>
                  <span class="mono fw-bold text-dark fs-6 ms-1" id="mTimeInside">—</span>
                  <span id="mOverdueTag" class="ms-1"></span>
                </div>
                <div>
                  <span class="text-muted">Pass Validity:</span>
                  <span class="mono text-secondary ms-1" id="mValidUntil">—</span>
                </div>
              </div>
            </div>
          </div>

          <!-- 4. Security Remarks Card -->
          <div class="col-12">
            <div class="card border rounded-3 p-3 bg-light">
              <div class="fw-semibold text-dark small mb-1 d-flex align-items-center gap-1">
                <i class="bi bi-chat-left-text text-secondary"></i>
                <span>Security / Movement Remarks:</span>
              </div>
              <div class="small text-secondary" id="mRemarks">No remarks logged.</div>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal Footer -->
      <div class="modal-footer border-top bg-light py-2 px-4 d-flex justify-content-between">
        <span class="text-muted small"><i class="bi bi-lock me-1"></i>Official movement record · Read-only audit log</span>
        <button type="button" class="btn btn-outline-slate px-4" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';

$extraScripts = <<<JS
<script>
document.addEventListener('DOMContentLoaded', () => {
  const modalEl = document.getElementById('visitDetailModal');
  const modal = modalEl ? bootstrap.Modal.getOrCreateInstance(modalEl) : null;

  // Filter input elements
  const searchInput   = document.getElementById('filterSearch');
  const dateFromInput = document.getElementById('filterDateFrom');
  const dateToInput   = document.getElementById('filterDateTo');
  const siteSelect    = document.getElementById('filterSite');
  const gateSelect    = document.getElementById('filterGate');
  const typeSelect    = document.getElementById('filterType');
  const statusSelect  = document.getElementById('filterStatus');
  const resetBtn      = document.getElementById('btnResetFilters');
  const exportBtn     = document.getElementById('btnExportCsv');

  let currentPage = {$page};
  let debounceTimer = null;

  // Click on row to open read-only detail panel
  function bindRowClickEvents() {
    document.querySelectorAll('.visit-row').forEach(row => {
      row.onclick = () => {
        const dataStr = row.getAttribute('data-visit');
        if (!dataStr) return;

        try {
          const v = JSON.parse(dataStr);
          populateDetailModal(v);
          if (modal) modal.show();
        } catch (err) {
          console.error('Could not parse visit data:', err);
        }
      };
    });

    const emptyResetBtn = document.getElementById('btnEmptyReset');
    if (emptyResetBtn) {
      emptyResetBtn.onclick = () => {
        resetAllFilters();
      };
    }
  }

  // Initial event binding
  bindRowClickEvents();

  // Live filter trigger function with debounce
  function triggerLoad(resetPage = true) {
    if (resetPage) currentPage = 1;
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(loadVisitLogs, 250);
  }

  // Attach live change and input events (identical behavior to appointment module)
  searchInput.addEventListener('input', () => triggerLoad(true));
  dateFromInput.addEventListener('change', () => triggerLoad(true));
  dateToInput.addEventListener('change', () => triggerLoad(true));
  siteSelect.addEventListener('change', () => triggerLoad(true));
  gateSelect.addEventListener('change', () => triggerLoad(true));
  typeSelect.addEventListener('change', () => triggerLoad(true));
  statusSelect.addEventListener('change', () => triggerLoad(true));

  resetBtn?.addEventListener('click', () => {
    resetAllFilters();
  });

  function resetAllFilters() {
    searchInput.value = '';
    dateFromInput.value = '';
    dateToInput.value = '';
    gateSelect.value = 'all';
    typeSelect.value = 'all';
    statusSelect.value = 'all';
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
  async function loadVisitLogs() {
    const params = new URLSearchParams({
      ajax: '1',
      search: searchInput.value.trim(),
      date_from: dateFromInput.value,
      date_to: dateToInput.value,
      site: siteSelect.value,
      gate: gateSelect.value,
      type: typeSelect.value,
      status: statusSelect.value,
      p: currentPage
    });

    // Clean params for URL bar & CSV export
    const cleanParams = new URLSearchParams();
    if (searchInput.value.trim()) cleanParams.set('search', searchInput.value.trim());
    if (dateFromInput.value) cleanParams.set('date_from', dateFromInput.value);
    if (dateToInput.value) cleanParams.set('date_to', dateToInput.value);
    if (siteSelect.value) cleanParams.set('site', siteSelect.value);
    if (gateSelect.value && gateSelect.value !== 'all') cleanParams.set('gate', gateSelect.value);
    if (typeSelect.value && typeSelect.value !== 'all') cleanParams.set('type', typeSelect.value);
    if (statusSelect.value && statusSelect.value !== 'all') cleanParams.set('status', statusSelect.value);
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
      const tbody = document.getElementById('visitLogTbody');
      if (tbody) tbody.innerHTML = res.html;

      // Update KPI strip values
      if (res.summary) {
        const elTot = document.getElementById('valTotalEntries');
        const elIns = document.getElementById('valCurrentlyInside');
        const elExt = document.getElementById('valExited');
        const elAvg = document.getElementById('valAvgTime');

        if (elTot) elTot.textContent = res.summary.total;
        if (elIns) elIns.textContent = res.summary.people_inside;
        const elInsideVisits = document.getElementById('valInsideVisits');
        if (elInsideVisits) elInsideVisits.textContent = res.summary.inside;
        if (elExt) elExt.textContent = res.summary.exited;
        if (elAvg) elAvg.textContent = res.summary.avg_duration;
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
      console.warn('Live filter error:', err);
    }
  }

  function populateDetailModal(v) {
    document.getElementById('mVisitorName').textContent = v.visitor_name;
    document.getElementById('mPassNumber').textContent = v.pass_number;
    document.getElementById('mAptRef').textContent = v.appointment_ref;
    document.getElementById('mSiteName').textContent = v.site_name;

    // Type Badge
    const typeBadgeEl = document.getElementById('mTypeBadge');
    if (v.is_walkin) {
      typeBadgeEl.innerHTML = '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>';
    } else {
      typeBadgeEl.innerHTML = '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>';
    }

    // Status Badge
    const statusBadgeEl = document.getElementById('mStatusBadge');
    if (v.occupancy_status === 'Inside') {
      statusBadgeEl.innerHTML = '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>';
    } else {
      statusBadgeEl.innerHTML = '<span class="badge bg-light text-secondary border"><i class="bi bi-box-arrow-right me-1"></i>Exited</span>';
    }

    // Visitor Card
    document.getElementById('mAvatar').textContent = (v.visitor_name || 'V').substring(0, 1).toUpperCase();
    document.getElementById('mCardName').textContent = v.visitor_name;
    document.getElementById('mCardCompany').textContent = v.visitor_company;
    document.getElementById('mCardCategory').textContent = v.visitor_category;
    document.getElementById('mCardPhone').textContent = v.visitor_phone;
    document.getElementById('mCardEmail').textContent = v.visitor_email;
    document.getElementById('mCardIdType').textContent = v.id_proof_type;
    
    const idNumEl = document.getElementById('mCardIdNum');
    idNumEl.textContent = v.id_proof_number;
    if (v.is_id_unmasked) {
      idNumEl.innerHTML += ' <span class="badge bg-light text-success border ms-1" style="font-size:0.7rem;"><i class="bi bi-unlock-fill me-1"></i>Full Access (Unmasked)</span>';
    }

    // Host & Authorization Card
    document.getElementById('mHostName').textContent = v.host_name;
    document.getElementById('mDeptName').textContent = v.department_name;
    document.getElementById('mHostEmail').textContent = v.host_email;
    document.getElementById('mPurpose').textContent = v.purpose;
    document.getElementById('mDestination').textContent = v.destination;
    
    document.getElementById('mApprStatus').innerHTML = '<span class="badge bg-success-subtle text-success border border-success-subtle">' + escapeHtml(v.approval_status) + '</span>';
    document.getElementById('mApproverName').textContent = v.approver_name;

    // Movement Card
    document.getElementById('mCheckInTime').textContent = v.check_in_time;
    document.getElementById('mInGate').textContent = v.in_gate_name;
    document.getElementById('mInGuard').textContent = v.in_guard_name;

    document.getElementById('mCheckOutTime').textContent = v.check_out_time;
    document.getElementById('mOutGate').textContent = v.out_gate_name;
    document.getElementById('mOutGuard').textContent = v.out_guard_name;

    const exitBadge = document.getElementById('mExitBadge');
    if (v.occupancy_status === 'Inside') {
      exitBadge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1';
      exitBadge.innerHTML = '<i class="bi bi-clock-history me-1"></i>Awaiting Exit';
    } else {
      exitBadge.className = 'badge bg-secondary-subtle text-secondary border border-secondary-subtle px-2 py-1';
      exitBadge.innerHTML = '<i class="bi bi-box-arrow-right me-1"></i>Check-out Completed';
    }

    document.getElementById('mTimeInside').textContent = v.time_inside;
    document.getElementById('mValidUntil').textContent = v.valid_until;

    const overdueTag = document.getElementById('mOverdueTag');
    if (v.is_overdue) {
      overdueTag.innerHTML = '<span class="badge bg-danger text-white"><i class="bi bi-exclamation-triangle-fill me-1"></i>Overdue</span>';
    } else {
      overdueTag.innerHTML = '';
    }

    // Remarks
    document.getElementById('mRemarks').textContent = v.remarks;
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

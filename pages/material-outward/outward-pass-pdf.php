<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/material_pass_pdf.php';

function output_pdf_error(int $code, string $message): void {
    http_response_code($code);
    echo '<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Material Gate Pass Error</title>
  <link rel="stylesheet" href="../../assets/vendor/bootstrap/bootstrap.min.css">
  <style>
    body { background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; }
    .card { max-width: 480px; width: 100%; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; background: #fff; }
    .btn-action { background: #192723; color: #fff; border: none; }
    .btn-action:hover { background: #247c6d; color: #fff; }
  </style>
</head>
<body>
  <div class="card p-4 text-center">
    <div class="mb-3 text-danger">
      <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" fill="currentColor" class="bi bi-exclamation-triangle" viewBox="0 0 16 16">
        <path d="M7.938 2.016A.13.13 0 0 1 8.002 2a.13.13 0 0 1 .063.016.15.15 0 0 1 .054.057l6.857 11.667c.036.06.035.124.002.183a.2.2 0 0 1-.054.06.1.1 0 0 1-.066.017H1.146a.1.1 0 0 1-.066-.017.2.2 0 0 1-.054-.06.18.18 0 0 1 .002-.183L7.884 2.073a.15.15 0 0 1 .054-.057zm1.044-.45a1.13 1.13 0 0 0-1.96 0L.165 13.233c-.457.778.091 1.767.98 1.767h13.713c.889 0 1.438-.99.98-1.767L8.982 1.566z"/>
        <path d="M7.002 12a1 1 0 1 1 2 0 1 1 0 0 1-2 0zM7.1 5.995a.905.905 0 1 1 1.8 0l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 5.995z"/>
      </svg>
    </div>
    <h5 class="fw-bold text-dark mb-2">Gate Pass Notice</h5>
    <p class="text-secondary mb-4">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>
    <div class="d-flex justify-content-center gap-2">
      <button type="button" class="btn btn-action px-4" onclick="if (window.opener) { window.close(); } else { history.back(); }">Close</button>
    </div>
  </div>
</body>
</html>';
    exit;
}

if (!is_authenticated()) {
    output_pdf_error(403, "You must be logged in to view or print gate passes.");
}

$passCode = trim((string)($_GET['pass'] ?? ($_GET['ref'] ?? ($_GET['id'] ?? ''))));
$mode = strtolower(trim((string)($_GET['mode'] ?? 'print')));
if ($mode !== 'download') $mode = 'print';

if ($mode === 'download') {
    if (!can('outward', 'export')) {
        output_pdf_error(403, "You do not have permission to download outward pass PDF.");
    }
} else {
    if (!can('outward', 'create') && !can('outward', 'export')) {
        output_pdf_error(403, "You do not have permission to print outward pass PDF.");
    }
}

if ($passCode === '') {
    output_pdf_error(400, "Pass code is required.");
}

$db = get_db();
$actor = get_current_actor($db);
$siteName = trim((string)($_SESSION['site'] ?? ''));
$siteQuery = $db->prepare('SELECT id, site_name FROM sites WHERE site_name = ? LIMIT 1');
$siteQuery->execute([$siteName]);
$site = $siteQuery->fetch(PDO::FETCH_ASSOC);
$siteId = (int)($site['id'] ?? ($actor['site_id'] ?? 0));

$movementQuery = $db->prepare("SELECT m.*, 
    COALESCE(NULLIF(m.party_name,''), m.vendor_supplier_name) AS material_type_display,
    m.dest_or_source_address AS destination_display,
    d.dept_name,
    u.name AS requester_name,
    rel_u.name AS released_by_name,
    g.gate_name,
    s.site_name AS site_display
    FROM material_movements m 
    LEFT JOIN departments d ON d.id = m.dept_id 
    LEFT JOIN users u ON u.id = m.requester_user_id
    LEFT JOIN users rel_u ON rel_u.id = m.released_by
    LEFT JOIN gates g ON g.id = m.gate_id
    LEFT JOIN sites s ON s.id = m.site_id 
    WHERE m.movement_type = 'outward' AND m.site_id = ? AND UPPER(m.pass_code) = UPPER(?) LIMIT 1");
$movementQuery->execute([$siteId, $passCode]);
$movement = $movementQuery->fetch(PDO::FETCH_ASSOC);
if (!$movement) {
    output_pdf_error(404, "Outward gate pass not found for reference: " . $passCode);
}

$status = (string)$movement['status'];
$passStatus = (string)($movement['pass_status'] ?? 'Not issued');

// Block PDF generation when pass_status is Revoked or Cancelled
if (in_array($passStatus, ['Revoked', 'Cancelled'], true) || in_array($status, ['Cancelled', 'Rejected'], true)) {
    output_pdf_error(400, "Cannot generate PDF: pass status is " . $passStatus . ".");
}

if (!in_array($status, ['Approved', 'Released'], true) && !str_starts_with($status, 'Released')) {
    output_pdf_error(400, "Cannot generate PDF: pass status is " . $status . ".");
}

$reprintReason = trim((string)($_GET['reason'] ?? ($_POST['reason'] ?? '')));
$currentPrintCount = (int)($movement['print_count'] ?? 0);
$actorName = (string)($actor['name'] ?? 'System');

if ($mode === 'print') {
    if ($currentPrintCount >= 1 && $reprintReason === '') {
        output_pdf_error(400, "A reprint reason is required for previously printed passes.");
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT print_count FROM material_movements WHERE id = ? FOR UPDATE");
        $lock->execute([(int)$movement['id']]);
        $currentPrintCount = (int)($lock->fetchColumn() ?: 0);
        if ($currentPrintCount >= 1 && $reprintReason === '') {
            $db->rollBack();
            output_pdf_error(400, "A reprint reason is required for previously printed passes.");
        }
        $newPrintCount = $currentPrintCount + 1;
        $db->prepare("UPDATE material_movements SET print_count = ? WHERE id = ?")->execute([$newPrintCount, (int)$movement['id']]);

        $action = 'Pass printed';
        $historyDetail = $currentPrintCount >= 1 ? "Reprint #{$newPrintCount} (Reason: {$reprintReason})" : "Initial print";

        $history = $db->prepare('INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $history->execute([(int)$movement['id'], $action, $actor['id'] ?? null, $actorName, $historyDetail, $reprintReason !== '' ? $reprintReason : null]);

        $audit = $db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        $audit->execute([$actor['id'] ?? null, $actorName, $actor['role'] ?? 'user', $action, $movement['pass_code'], $historyDetail . ($reprintReason !== '' ? '; ' . $reprintReason : ''), $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? 'PDF']);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
} else {
    // mode === 'download': do NOT increment print_count
    $newPrintCount = $currentPrintCount;
    $db->beginTransaction();
    try {
        $action = 'Pass downloaded';
        $history = $db->prepare('INSERT INTO material_history (movement_id, action, actor_id, actor_name, quantity_detail, reason) VALUES (?, ?, ?, ?, ?, ?)');
        $history->execute([(int)$movement['id'], $action, $actor['id'] ?? null, $actorName, 'Pass downloaded', null]);

        $audit = $db->prepare('INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason, ip_address, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())');
        $audit->execute([$actor['id'] ?? null, $actorName, $actor['role'] ?? 'user', $action, $movement['pass_code'], 'Pass downloaded', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? 'PDF']);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

$itemsQuery = $db->prepare('SELECT item_description, unit, quantity, released_quantity, returned_quantity, serial_number, item_condition FROM material_items WHERE movement_id = ? ORDER BY id');
$itemsQuery->execute([(int)$movement['id']]);
$items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);

// Return summaries (if returnable)
$summaries = [];
try {
    $retQuery = $db->prepare("SELECT r.item_name, re.returned_qty, re.recorded_at, re.remarks, u.name AS recorded_by_name 
        FROM material_returns r 
        JOIN material_return_entries re ON re.return_id = r.id 
        LEFT JOIN users u ON u.id = re.recorded_by 
        WHERE r.movement_id = ? 
        ORDER BY re.recorded_at ASC, re.id ASC");
    $retQuery->execute([(int)$movement['id']]);
    $returnEntries = $retQuery->fetchAll(PDO::FETCH_ASSOC);
    foreach ($returnEntries as $idx => $re) {
        $rDate = !empty($re['recorded_at']) ? date('d M Y H:i', strtotime((string)$re['recorded_at'])) : '—';
        $rBy = (string)($re['recorded_by_name'] ?? 'Staff');
        $rNote = !empty($re['remarks']) ? ' (' . $re['remarks'] . ')' : '';
        $summaries[] = "Return #" . ($idx + 1) . "  |  {$rDate}  |  Qty: " . (float)$re['returned_qty'] . " (" . $re['item_name'] . ")  |  By: {$rBy}{$rNote}";
    }
} catch (Throwable $e) {
    // Return tables may be empty or unmigrated; continue safely
}

// Gate exit / dispatch events
try {
    $geQuery = $db->prepare("SELECT event_type, guard_name, remarks, created_at FROM material_gate_events WHERE movement_id = ? ORDER BY id ASC");
    $geQuery->execute([(int)$movement['id']]);
    $gateEvents = $geQuery->fetchAll(PDO::FETCH_ASSOC);
    foreach ($gateEvents as $ge) {
        $eDate = !empty($ge['created_at']) ? date('d M Y H:i', strtotime((string)$ge['created_at'])) : '—';
        $eGuard = (string)($ge['guard_name'] ?? 'Gate Guard');
        $eNote = !empty($ge['remarks']) ? ' (' . $ge['remarks'] . ')' : '';
        $summaries[] = "Gate: " . $ge['event_type'] . "  |  {$eDate}  |  Guard: {$eGuard}{$eNote}";
    }
} catch (Throwable $e) {
}

// Fallback gate release entry if released but no discrete gate events recorded
if (empty($summaries) && ($status === 'Released' || !empty($movement['released_at']))) {
    $relDate = !empty($movement['released_at']) ? date('d M Y H:i', strtotime((string)$movement['released_at'])) : '—';
    $relBy = (string)($movement['released_by_name'] ?? 'Security Officer');
    $relGate = (string)($movement['gate_name'] ?? 'Main Gate');
    $summaries[] = "Gate Release  |  {$relDate}  |  By: {$relBy}  |  Gate: {$relGate}";
}

$remarks = trim((string)($movement['purpose'] ?? ''));
if ($remarks === '') {
    $reasonQuery = $db->prepare("SELECT reason FROM material_history WHERE movement_id = ? AND reason IS NOT NULL AND reason <> '' ORDER BY id DESC LIMIT 1");
    $reasonQuery->execute([(int)$movement['id']]);
    $remarks = trim((string)($reasonQuery->fetchColumn() ?: ''));
}

// Map items for shared builder
$mappedItems = [];
$hasReleased = $status === 'Released' || (float)array_sum(array_map(static fn($i) => (float)($i['released_quantity'] ?? 0), $items)) > 0;
foreach ($items as $it) {
    $qty = (float)($it['quantity'] ?? 0);
    $relQty = (float)($it['released_quantity'] ?? 0);
    $mappedItems[] = [
        'description'          => (string)($it['item_description'] ?? '—'),
        'unit'                 => (string)($it['unit'] ?? 'nos'),
        'ordered'              => (string)$qty,
        'received_or_released' => $hasReleased ? (string)$relQty : '—',
        'damaged'              => '0',
        'rejected'             => '0',
        'balance'              => $hasReleased ? (string)max(0, $qty - $relQty) : (string)$qty,
    ];
}

// Approver query
$approverQuery = $db->prepare("SELECT actor_name FROM material_history WHERE movement_id = ? AND action = 'Approved' ORDER BY id DESC LIMIT 1");
$approverQuery->execute([(int)$movement['id']]);
$approvedBy = (string)($approverQuery->fetchColumn() ?: '');

// Build 4x3 info grid
$infoGrid = [
    [
        ['label' => 'DESTINATION', 'value' => $movement['destination_display'] ?? '—'],
        ['label' => 'TYPE / PURPOSE', 'value' => $movement['material_type_display'] ?? ($movement['purpose'] ?? '—')],
        ['label' => 'PO / REFERENCE', 'value' => $movement['linked_order_ref'] ?? '—'],
        ['label' => 'INVOICE / CHALLAN', 'value' => $movement['reference_doc'] ?? '—'],
    ],
    [
        ['label' => 'VEHICLE', 'value' => $movement['vehicle_number'] ?? '—'],
        ['label' => 'DRIVER', 'value' => $movement['driver_name'] ?? '—'],
        ['label' => 'DEPARTMENT', 'value' => $movement['dept_name'] ?? '—'],
        ['label' => 'REQUESTER', 'value' => $movement['requester_name'] ?? '—'],
    ],
    [
        ['label' => 'GATE', 'value' => $movement['gate_name'] ?? 'Main Gate'],
        ['label' => 'RETURNABLE', 'value' => (($movement['kind'] ?? '') === 'Returnable') ? 'Yes' : 'No'],
        ['label' => 'EXPECTED RETURN', 'value' => !empty($movement['expected_return_date']) ? date('d M Y', strtotime((string)$movement['expected_return_date'])) : '—'],
        ['label' => 'APPROVED BY', 'value' => $approvedBy !== '' ? $approvedBy : ($status === 'Approved' ? 'Approved' : $status)],
    ],
];

$pdfData = [
    'movement_type'        => 'outward',
    'title'                => 'Material Outward Gate Pass',
    'site_name'            => (string)($movement['site_display'] ?? $site['site_name'] ?? 'GateDesk Facility'),
    'pass_code'            => (string)$movement['pass_code'],
    'qr_payload'           => (string)($movement['qr_payload'] ?: ('GD|OUT|' . $movement['pass_code'])),
    'status'               => $status,
    'pass_status'          => $passStatus,
    'created_at'           => (string)$movement['created_at'],
    'valid_until'          => !empty($movement['valid_until']) ? (string)$movement['valid_until'] : null,
    'print_count'          => $newPrintCount,
    'info_grid'            => $infoGrid,
    'items'                => $mappedItems,
    'summary_title'        => (($movement['kind'] ?? '') === 'Returnable' && !empty($returnEntries)) ? 'RETURNS & DISPATCH SUMMARY' : 'GATE DISPATCH SUMMARY',
    'summaries'            => $summaries,
    'remarks'              => $remarks,
    'is_returnable'        => (($movement['kind'] ?? '') === 'Returnable'),
    'expected_return_date' => !empty($movement['expected_return_date']) ? date('d M Y', strtotime((string)$movement['expected_return_date'])) : '',
    'signatures'           => ['Security / Gate', 'Requester', 'Stores / Admin'],
    'generated_by'         => $actorName,
    'generated_at'         => date('d M Y H:i'),
];

$pdf = material_pass_pdf_build($pdfData);
$filename = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$movement['pass_code']) . '.pdf';
$pdf->Output($filename, $mode === 'download' ? 'D' : 'I');
exit;

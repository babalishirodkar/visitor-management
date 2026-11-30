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
    if (!can('inward', 'export')) {
        output_pdf_error(403, "You do not have permission to download inward pass PDF.");
    }
} else {
    if (!can('inward', 'create') && !can('inward', 'export')) {
        output_pdf_error(403, "You do not have permission to print inward pass PDF.");
    }
}

if ($passCode === '') {
    output_pdf_error(400, "Pass code is required.");
}

$db = get_db();
$actor = get_current_actor($db);
$siteName = trim((string)($_SESSION['site'] ?? ''));
$siteQuery = $db->prepare('SELECT id,site_name FROM sites WHERE site_name=? LIMIT 1');
$siteQuery->execute([$siteName]);
$site = $siteQuery->fetch(PDO::FETCH_ASSOC);
$siteId = (int)($site['id'] ?? ($actor['site_id'] ?? 0));

$movementQuery = $db->prepare("SELECT m.*, COALESCE(NULLIF(m.party_name,''),m.vendor_supplier_name) AS supplier_display,
    COALESCE(m.purpose,m.dest_or_source_address) AS purpose_display, d.dept_name, g.gate_name,
    COALESCE(NULLIF(CONCAT_WS(' — ',NULLIF(u.name,''),NULLIF(u.designation,'')),''),m.recipient_name) AS recipient_display,
    s.site_name AS site_display
    FROM material_movements m 
    LEFT JOIN departments d ON d.id=m.dept_id 
    LEFT JOIN users u ON u.id=m.recipient_user_id
    LEFT JOIN gates g ON g.id=m.gate_id
    LEFT JOIN sites s ON s.id=m.site_id 
    WHERE m.movement_type='inward' AND m.site_id=? AND UPPER(m.pass_code)=UPPER(?) LIMIT 1");
$movementQuery->execute([$siteId,$passCode]);
$movement = $movementQuery->fetch(PDO::FETCH_ASSOC);
if (!$movement) {
    output_pdf_error(404, "Inward gate pass not found for reference: " . $passCode);
}

$status = (string)$movement['status'];
$passStatus = (string)($movement['pass_status'] ?? 'Not issued');

// Block PDF generation when pass_status is Revoked or Cancelled
if (in_array($passStatus, ['Revoked', 'Cancelled'], true) || in_array($status, ['Cancelled', 'Rejected'], true)) {
    output_pdf_error(400, "Cannot generate PDF: pass status is " . $passStatus . ".");
}

if (!in_array($status, ['Approved', 'Partially received'], true) && !str_starts_with($status, 'Received')) {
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
        $lock = $db->prepare("SELECT print_count FROM material_movements WHERE id=? FOR UPDATE");
        $lock->execute([(int)$movement['id']]);
        $currentPrintCount = (int)($lock->fetchColumn() ?: 0);
        if ($currentPrintCount >= 1 && $reprintReason === '') {
            $db->rollBack();
            output_pdf_error(400, "A reprint reason is required for previously printed passes.");
        }
        $newPrintCount = $currentPrintCount + 1;
        $db->prepare("UPDATE material_movements SET print_count=? WHERE id=?")->execute([$newPrintCount, (int)$movement['id']]);

        $action = 'Pass printed';
        $historyDetail = $currentPrintCount >= 1 ? "Reprint #{$newPrintCount} (Reason: {$reprintReason})" : "Initial print";

        $history = $db->prepare('INSERT INTO material_history (movement_id,action,actor_id,actor_name,quantity_detail,reason) VALUES (?,?,?,?,?,?)');
        $history->execute([(int)$movement['id'], $action, $actor['id'] ?? null, $actorName, $historyDetail, $reprintReason !== '' ? $reprintReason : null]);

        $audit = $db->prepare('INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason,ip_address,user_agent,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())');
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
        $history = $db->prepare('INSERT INTO material_history (movement_id,action,actor_id,actor_name,quantity_detail,reason) VALUES (?,?,?,?,?,?)');
        $history->execute([(int)$movement['id'], $action, $actor['id'] ?? null, $actorName, 'Pass downloaded', null]);

        $audit = $db->prepare('INSERT INTO audit_logs (actor_id,actor_name,actor_role,action,record_ref,reason,ip_address,user_agent,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())');
        $audit->execute([$actor['id'] ?? null, $actorName, $actor['role'] ?? 'user', $action, $movement['pass_code'], 'Pass downloaded', $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? 'PDF']);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

$itemsQuery = $db->prepare('SELECT item_description,unit,quantity,received_quantity,damaged_quantity,rejected_quantity,shortage_quantity FROM material_items WHERE movement_id=? ORDER BY id');
$itemsQuery->execute([(int)$movement['id']]);
$items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);

$receiptQuery = $db->prepare('SELECT re.receipt_no,MIN(re.received_at) AS received_at,MAX(u.name) AS received_by_name,MAX(re.remarks) AS remarks FROM material_receipt_entries re LEFT JOIN users u ON u.id=re.received_by WHERE re.movement_id=? GROUP BY re.receipt_no ORDER BY re.receipt_no');
$receiptQuery->execute([(int)$movement['id']]);
$receipts = $receiptQuery->fetchAll(PDO::FETCH_ASSOC);

$remarks = implode('; ', array_unique(array_values(array_filter(array_map(static fn($r) => trim((string)($r['remarks'] ?? '')), $receipts)))));
if ($remarks === '') {
    $reasonQuery = $db->prepare("SELECT reason FROM material_history WHERE movement_id=? AND reason IS NOT NULL AND reason<>'' ORDER BY id DESC LIMIT 1");
    $reasonQuery->execute([(int)$movement['id']]);
    $remarks = trim((string)($reasonQuery->fetchColumn() ?: ''));
}

// Build structured summary lines
$summaries = [];
foreach ($receipts as $r) {
    $rDate = !empty($r['received_at']) ? date('d M Y H:i', strtotime((string)$r['received_at'])) : '—';
    $rBy = (string)($r['received_by_name'] ?? 'Staff');
    $rNote = !empty($r['remarks']) ? ' (' . $r['remarks'] . ')' : '';
    $summaries[] = "Receipt #{$r['receipt_no']}  |  {$rDate}  |  By: {$rBy}{$rNote}";
}

// Map items for the builder
$mappedItems = [];
$hasReceipts = !empty($movement['received_at']) || (float)array_sum(array_map(static fn($i) => (float)$i['received_quantity'], $items)) > 0;
foreach ($items as $it) {
    $mappedItems[] = [
        'description'          => (string)($it['item_description'] ?? '—'),
        'unit'                 => (string)($it['unit'] ?? 'nos'),
        'ordered'              => (string)((float)($it['quantity'] ?? 0)),
        'received_or_released' => $hasReceipts ? (string)((float)($it['received_quantity'] ?? 0)) : '—',
        'damaged'              => $hasReceipts ? (string)((float)($it['damaged_quantity'] ?? 0)) : '0',
        'rejected'             => $hasReceipts ? (string)((float)($it['rejected_quantity'] ?? 0)) : '0',
        'balance'              => $hasReceipts ? (string)((float)($it['shortage_quantity'] ?? 0)) : (string)((float)($it['quantity'] ?? 0)),
    ];
}

$approverQuery = $db->prepare("SELECT actor_name FROM material_history WHERE movement_id = ? AND action = 'Approved' ORDER BY id DESC LIMIT 1");
$approverQuery->execute([(int)$movement['id']]);
$approvedBy = (string)($approverQuery->fetchColumn() ?: '');

$infoGrid = [
    [
        ['label' => 'SUPPLIER', 'value' => $movement['supplier_display'] ?? '—'],
        ['label' => 'TYPE / PURPOSE', 'value' => $movement['purpose_display'] ?? '—'],
        ['label' => 'PO / REFERENCE', 'value' => $movement['linked_order_ref'] ?? '—'],
        ['label' => 'INVOICE / CHALLAN', 'value' => $movement['reference_doc'] ?? '—'],
    ],
    [
        ['label' => 'VEHICLE', 'value' => $movement['vehicle_number'] ?? '—'],
        ['label' => 'DRIVER', 'value' => $movement['driver_name'] ?? '—'],
        ['label' => 'RECEIVING DEPT', 'value' => $movement['dept_name'] ?? '—'],
        ['label' => 'RECIPIENT', 'value' => $movement['recipient_display'] ?? $movement['recipient_name'] ?? '—'],
    ],
    [
        ['label' => 'GATE', 'value' => $movement['gate_name'] ?? 'Main Gate'],
        ['label' => 'RETURNABLE', 'value' => (($movement['kind'] ?? '') === 'Returnable') ? 'Yes' : 'No'],
        ['label' => 'EXPECTED RETURN', 'value' => !empty($movement['expected_return_date']) ? date('d M Y', strtotime((string)$movement['expected_return_date'])) : '—'],
        ['label' => 'APPROVED BY', 'value' => $approvedBy !== '' ? $approvedBy : ($status === 'Approved' ? 'Approved' : $status)],
    ],
];

$pdfData = [
    'movement_type'      => 'inward',
    'title'              => 'Material Inward Gate Pass',
    'site_name'          => (string)($movement['site_display'] ?? $site['site_name'] ?? 'GateDesk Facility'),
    'pass_code'          => (string)$movement['pass_code'],
    'qr_payload'         => (string)($movement['qr_payload'] ?: ('GD|IN|' . $movement['pass_code'])),
    'status'             => $status,
    'pass_status'        => $passStatus,
    'created_at'         => (string)$movement['created_at'],
    'valid_until'        => !empty($movement['valid_until']) ? (string)$movement['valid_until'] : null,
    'print_count'        => $newPrintCount,
    'info_grid'          => $infoGrid,
    'items'              => $mappedItems,
    'summary_title'      => 'RECEIPTS SUMMARY',
    'summaries'          => $summaries,
    'remarks'            => $remarks,
    'is_returnable'      => (($movement['kind'] ?? '') === 'Returnable'),
    'expected_return_date' => !empty($movement['expected_return_date']) ? date('d M Y', strtotime((string)$movement['expected_return_date'])) : '',
    'signatures'         => ['Security / Gate', 'Recipient', 'Stores / Admin'],
    'generated_by'       => $actorName,
    'generated_at'       => date('d M Y H:i'),
];

$pdf = material_pass_pdf_build($pdfData);
$filename = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$movement['pass_code']) . '.pdf';
$pdf->Output($filename, $mode === 'download' ? 'D' : 'I');
exit;

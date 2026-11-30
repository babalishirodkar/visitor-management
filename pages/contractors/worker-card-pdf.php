<?php
/**
 * Contractor Worker ID Card Generator (CR80 PDF: 86 x 54 mm)
 *
 * Front (Page 1) & Back (Page 2) layout for standard contractor badge printing.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/contractor_helper.php';

if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/../../lib/tcpdf/tcpdf.php')) {
    require_once __DIR__ . '/../../lib/tcpdf/tcpdf.php';
}

function output_card_error(int $code, string $message): void {
    http_response_code($code);
    echo '<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Worker Card Notice</title>
  <link rel="stylesheet" href="../../assets/vendor/bootstrap/bootstrap.min.css">
  <style>
    body { background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; padding: 20px; }
    .card { max-width: 440px; width: 100%; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; background: #fff; }
    .btn-action { background: #192723; color: #fff; border: none; }
    .btn-action:hover { background: #247c6d; color: #fff; }
  </style>
</head>
<body>
  <div class="card p-4 text-center">
    <div class="mb-3 text-danger">
      <i class="bi bi-exclamation-octagon fs-1"></i>
    </div>
    <h5 class="fw-bold text-dark mb-2">Worker Card Notice</h5>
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
    output_card_error(403, "You must be signed in to view or print contractor worker cards.");
}

$cardNo = trim((string)($_GET['card'] ?? ($_GET['id'] ?? '')));
$mode = strtolower(trim((string)($_GET['mode'] ?? 'print')));
if ($mode !== 'download') $mode = 'print';

if ($mode === 'download') {
    if (!can('contractors', 'export')) {
        output_card_error(403, "You do not have permission to download worker cards.");
    }
} else {
    if (!can('contractors', 'create') && !can('contractors', 'edit') && !can('contractors', 'export')) {
        output_card_error(403, "You do not have permission to print worker cards.");
    }
}

if ($cardNo === '') {
    output_card_error(400, "Card number is required.");
}

$db = get_db();
contractor_ensure_schema($db);
$actor = get_current_actor($db);

$stmt = $db->prepare("SELECT cwc.*, 
        w.worker_name, w.phone, w.photo_url, w.trade, w.id_proof_masked, w.blood_group, w.emergency_contact,
        c.company_name,
        wo.work_order_no, wo.project_name, wo.allowed_areas,
        s.site_name
    FROM contractor_worker_cards cwc
    JOIN contractor_workers w ON cwc.worker_id = w.id
    JOIN contractors c ON w.contractor_id = c.id
    JOIN contractor_work_orders wo ON cwc.work_order_id = wo.id
    LEFT JOIN sites s ON wo.site_id = s.id
    WHERE cwc.card_no = ? LIMIT 1");
$stmt->execute([$cardNo]);
$card = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$card) {
    output_card_error(404, "Worker card '{$cardNo}' could not be found.");
}

if ($card['status'] !== 'Active') {
    output_card_error(403, "Worker card '{$cardNo}' is currently {$card['status']}. Only Active cards can be printed or downloaded.");
}

$printCount = (int)$card['print_count'];
$reprintReason = trim((string)($_GET['reason'] ?? ''));

// Increment print count only on print mode, requiring reason from the 2nd print
if ($mode === 'print') {
    if ($printCount >= 1 && $reprintReason === '') {
        output_card_error(400, "A reprint reason is required for cards that have already been printed once.");
    }

    $db->beginTransaction();
    try {
        $newCount = $printCount + 1;
        $db->prepare("UPDATE contractor_worker_cards SET print_count = ? WHERE id = ?")->execute([$newCount, (int)$card['id']]);

        $auditReason = ($printCount === 0) ? 'Initial card print' : "Card reprint #{$newCount}: {$reprintReason}";
        $stmtAudit = $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtAudit->execute([(int)($actor['id'] ?? null), $actor['name'] ?? 'System', $actor['role'] ?? 'system', 'Print worker card', $cardNo, $auditReason]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        output_card_error(500, "Failed to record card printing: " . $e->getMessage());
    }
} else {
    // Download mode: log audit without incrementing print_count
    $stmtAudit = $db->prepare("INSERT INTO audit_logs (actor_id, actor_name, actor_role, action, record_ref, reason) VALUES (?, ?, ?, ?, ?, ?)");
    $stmtAudit->execute([(int)($actor['id'] ?? null), $actor['name'] ?? 'System', $actor['role'] ?? 'system', 'Download worker card', $cardNo, 'Downloaded card PDF']);
}

// ----------------------------------------------------------------------------
// BUILD CR80 PDF (86 x 54 mm) using TCPDF
// ----------------------------------------------------------------------------
$pdf = new TCPDF('L', 'mm', [86, 54], true, 'UTF-8', false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(2, 2, 2);
$pdf->SetAutoPageBreak(false, 0);

// ============================================================================
// PAGE 1: FRONT
// ============================================================================
$pdf->AddPage();

// Outer border & background
$pdf->SetFillColor(255, 255, 255);
$pdf->Rect(0, 0, 86, 54, 'F');
$pdf->SetLineStyle(['width' => 0.3, 'color' => [200, 205, 210]]);
$pdf->RoundedRect(0.5, 0.5, 85, 53, 2, '1111');

// Top Header Band (Dark green/slate)
$pdf->SetFillColor(25, 39, 35);
$pdf->Rect(0.5, 0.5, 85, 12, 'F');

// Site Name & Card Title
$siteName = $card['site_name'] ?: 'GateDesk Industrial Facility';
$pdf->SetTextColor(160, 185, 178);
$pdf->SetFont('helvetica', 'B', 5.5);
$pdf->SetXY(3, 1.8);
$pdf->Cell(54, 3.5, strtoupper($siteName), 0, 0, 'L');

$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 7.5);
$pdf->SetXY(3, 5.5);
$pdf->Cell(54, 5, 'CONTRACTOR WORKER CARD', 0, 0, 'L');

// "CONTRACTOR" Pill Tag on header right
$pdf->SetFillColor(217, 119, 6); // amber accent
$pdf->RoundedRect(59, 2.5, 24, 7, 1.5, '1111', 'F');
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 6);
$pdf->SetXY(59, 2.5);
$pdf->Cell(24, 7, 'CONTRACTOR', 0, 0, 'C');

// Accent Line below header
$pdf->SetFillColor(36, 124, 109);
$pdf->Rect(0.5, 12.5, 85, 0.8, 'F');

// Worker Photo Box (Left)
$photoX = 3;
$photoY = 15;
$photoW = 19;
$photoH = 24;

$photoRendered = false;
$photoPath = !empty($card['photo_url']) ? (__DIR__ . '/../../' . ltrim($card['photo_url'], '/\\')) : '';
if (!empty($photoPath) && is_file($photoPath)) {
    try {
        $rawBytes = @file_get_contents($photoPath);
        if ($rawBytes !== false && strlen($rawBytes) > 0) {
            $pdf->Image('@' . $rawBytes, $photoX, $photoY, $photoW, $photoH, '', '', '', false, 300, '', false, false, 1);
            $photoRendered = true;
        }
    } catch (Throwable $e) {
        $photoRendered = false;
    }
}

if (!$photoRendered) {
    // Silhouette box placeholder
    $pdf->SetFillColor(238, 242, 246);
    $pdf->SetLineStyle(['width' => 0.2, 'color' => [180, 190, 200]]);
    $pdf->Rect($photoX, $photoY, $photoW, $photoH, 'DF');
    $pdf->SetTextColor(140, 150, 160);
    $pdf->SetFont('helvetica', 'B', 6);
    $pdf->SetXY($photoX, $photoY + 10);
    $pdf->Cell($photoW, 4, 'PHOTO', 0, 0, 'C');
}

// Worker Details (Center)
$infoX = 24;
$infoY = 14;

// Worker Name
$pdf->SetTextColor(20, 30, 40);
$pdf->SetFont('helvetica', 'B', 8.5);
$pdf->SetXY($infoX, $infoY);
$pdf->Cell(42, 4.5, $card['worker_name'], 0, 1, 'L');

// Trade & Company
$pdf->SetFont('helvetica', 'B', 6.5);
$pdf->SetTextColor(36, 124, 109);
$pdf->SetXY($infoX, $infoY + 4.2);
$pdf->Cell(42, 3.5, strtoupper($card['trade'] ?: 'GENERAL'), 0, 1, 'L');

$pdf->SetFont('helvetica', '', 6);
$pdf->SetTextColor(60, 70, 80);
$pdf->SetXY($infoX, $infoY + 7.5);
$pdf->Cell(42, 3.2, 'Co: ' . $card['company_name'], 0, 1, 'L');

// Work Order & Masked ID
$pdf->SetXY($infoX, $infoY + 10.7);
$pdf->Cell(42, 3.2, 'WO: ' . $card['work_order_no'], 0, 1, 'L');

$pdf->SetXY($infoX, $infoY + 13.9);
$pdf->Cell(42, 3.2, 'ID: ' . ($card['id_proof_masked'] ?: '—'), 0, 1, 'L');

// Allowed Areas list
$areas = json_decode($card['allowed_areas'] ?? '[]', true);
$areasText = (!empty($areas) && is_array($areas)) ? implode(', ', array_slice($areas, 0, 3)) : 'All approved areas';
if (strlen($areasText) > 28) $areasText = substr($areasText, 0, 26) . '…';
$pdf->SetXY($infoX, $infoY + 17.1);
$pdf->Cell(42, 3.2, 'Areas: ' . $areasText, 0, 1, 'L');

// QR Code (Right side)
$qrX = 66;
$qrY = 14.5;
$qrSize = 17;

$style = [
    'border'        => false,
    'vpadding'      => 0,
    'hpadding'      => 0,
    'fgcolor'       => [20, 30, 40],
    'bgcolor'       => false,
    'module_width'  => 1,
    'module_height' => 1
];
$pdf->write2DBarcode($card['qr_payload'], 'QRCODE,M', $qrX, $qrY, $qrSize, $qrSize, $style, 'N');

// Card Number & Expiry Badge below QR
$pdf->SetTextColor(20, 30, 40);
$pdf->SetFont('helvetica', 'B', 6);
$pdf->SetXY(63, $qrY + $qrSize + 0.5);
$pdf->Cell(21, 3.5, $card['card_no'], 0, 1, 'C');

// Bottom Strip (Card No & Validity band)
$pdf->SetFillColor(245, 247, 250);
$pdf->Rect(0.5, 43, 85, 10.5, 'F');
$pdf->SetLineStyle(['width' => 0.15, 'color' => [215, 220, 225]]);
$pdf->Line(0.5, 43, 85.5, 43);

$pdf->SetTextColor(80, 90, 100);
$pdf->SetFont('helvetica', '', 5.5);
$pdf->SetXY(3, 44.5);
$pdf->Cell(38, 3.5, 'Valid: ' . date('d M Y', strtotime($card['valid_from'])) . ' to ' . date('d M Y', strtotime($card['valid_until'])), 0, 0, 'L');

$pdf->SetXY(42, 44.5);
$pdf->Cell(41, 3.5, 'Blood Group: ' . ($card['blood_group'] ?: '—'), 0, 0, 'R');

$pdf->SetXY(3, 48);
$pdf->SetFont('helvetica', 'I', 4.5);
$pdf->SetTextColor(120, 130, 140);
$pdf->Cell(80, 3, 'Must be visibly worn at all times while on company premises.', 0, 0, 'C');

// ============================================================================
// PAGE 2: BACK
// ============================================================================
$pdf->AddPage();

// Background & border
$pdf->SetFillColor(255, 255, 255);
$pdf->Rect(0, 0, 86, 54, 'F');
$pdf->SetLineStyle(['width' => 0.3, 'color' => [200, 205, 210]]);
$pdf->RoundedRect(0.5, 0.5, 85, 53, 2, '1111');

// Top Back Header
$pdf->SetFillColor(240, 244, 248);
$pdf->Rect(0.5, 0.5, 85, 8, 'F');
$pdf->SetLineStyle(['width' => 0.2, 'color' => [210, 215, 220]]);
$pdf->Line(0.5, 8.5, 85.5, 8.5);

$pdf->SetTextColor(30, 45, 60);
$pdf->SetFont('helvetica', 'B', 7);
$pdf->SetXY(3, 2);
$pdf->Cell(80, 4.5, 'TERMS & SAFETY CONDITIONS', 0, 1, 'C');

// Terms of use
$pdf->SetTextColor(70, 80, 90);
$pdf->SetFont('helvetica', '', 4.6);
$pdf->SetXY(3, 9.5);
$termsText = "1. This identification card is non-transferable and remains company property.\n"
           . "2. Cardholder must strictly comply with all site safety, EHS, and PPE regulations.\n"
           . "3. Access is strictly confined to authorised work areas listed on the card.\n"
           . "4. Report any loss, theft, or damage immediately to Security or Contractor Manager.\n"
           . "5. Entry is permitted only upon presentation of this card at security gates.";
$pdf->MultiCell(80, 12, $termsText, 0, 'L', false, 1, 3, 9.5);

// Emergency & Contact block
$pdf->SetFillColor(248, 250, 252);
$pdf->SetLineStyle(['width' => 0.15, 'color' => [220, 225, 230]]);
$pdf->RoundedRect(3, 24, 80, 10, 1, '1111', 'DF');

$pdf->SetTextColor(20, 30, 40);
$pdf->SetFont('helvetica', 'B', 5.5);
$pdf->SetXY(4, 25);
$pdf->Cell(78, 3.5, 'EMERGENCY & MEDICAL CONTACT', 0, 1, 'L');

$pdf->SetFont('helvetica', '', 5);
$pdf->SetTextColor(70, 80, 90);
$pdf->SetXY(4, 28.5);
$contactInfo = 'Emergency: ' . ($card['emergency_contact'] ?: 'Security Control Room') . '  |  Blood: ' . ($card['blood_group'] ?: '—');
$pdf->Cell(78, 4, $contactInfo, 0, 1, 'L');

// Signatures & Return Line
$pdf->SetXY(3, 36);
$pdf->SetFont('helvetica', '', 4.8);
$pdf->SetTextColor(100, 110, 120);
$pdf->Cell(38, 3.5, 'Cardholder Signature', 'T', 0, 'C');

$pdf->SetXY(45, 36);
$pdf->Cell(38, 3.5, 'Security / Issuing Officer', 'T', 1, 'C');

// Return to Security note
$pdf->SetFillColor(25, 39, 35);
$pdf->Rect(0.5, 46, 85, 7.5, 'F');
$pdf->SetTextColor(230, 240, 235);
$pdf->SetFont('helvetica', 'B', 5);
$pdf->SetXY(2, 47);
$pdf->Cell(82, 3, 'IF FOUND, RETURN TO FACILITY SECURITY DESK', 0, 1, 'C');
$pdf->SetFont('helvetica', '', 4.5);
$pdf->SetTextColor(180, 200, 190);
$pdf->SetXY(2, 50);
$pdf->Cell(82, 2.5, 'Tel: +91 20 6711 0000  ·  Email: security@gatedesk.example', 0, 0, 'C');

// ----------------------------------------------------------------------------
// ASSERT EXACTLY 2 PAGES
// ----------------------------------------------------------------------------
if ($pdf->getNumPages() !== 2) {
    output_card_error(500, "Worker card PDF generation failed page count check: Expected exactly 2 pages (Front & Back), generated " . $pdf->getNumPages());
}

$filename = 'Worker_Card_' . preg_replace('/[^A-Za-z0-9_-]/', '', $card['card_no']) . '.pdf';
if ($mode === 'download') {
    $pdf->Output($filename, 'D');
} else {
    $pdf->Output($filename, 'I');
}
exit;


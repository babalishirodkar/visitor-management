<?php
/**
 * Gate Pass Card PDF Generator
 * Outputs 76mm x 102mm (3x4 in portrait) PDF with zero margins.
 * Modes: print (inline in new tab) or download (attachment).
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../api/passes.php';

// 1. Require user authentication
if (!is_authenticated()) {
    http_response_code(403);
    echo "You do not have permission for this action";
    exit;
}

// 2. Parse request parameters
$passNum = trim((string)($_GET['pass'] ?? ($_GET['ref'] ?? ($_GET['id'] ?? ''))));
$mode    = strtolower(trim((string)($_GET['mode'] ?? 'print')));
if ($mode !== 'download') {
    $mode = 'print';
}
$reason  = trim((string)($_GET['reason'] ?? ($_POST['reason'] ?? '')));

// 3. Permission checks
// mode=download needs can('passes','export'). mode=print needs can('passes','create')
if ($mode === 'download') {
    if (!can('passes', 'export')) {
        http_response_code(403);
        echo "You do not have permission for this action";
        exit;
    }
} else {
    if (!can('passes', 'create')) {
        http_response_code(403);
        echo "You do not have permission for this action";
        exit;
    }
}

if ($passNum === '') {
    http_response_code(400);
    echo "Pass number is required";
    exit;
}

$db = get_db();
$api = new PassesApi($db);

// 4. Fetch pass details
$detailsRes = $api->getPassDetails(['ref' => $passNum]);
if (!$detailsRes['success'] || empty($detailsRes['data'])) {
    http_response_code(404);
    echo "Pass not found";
    exit;
}
$pass = $detailsRes['data'];

// 5. Refuse Revoked and Cancelled passes
$status = trim((string)($pass['status'] ?? 'Active'));
if (in_array($status, ['Revoked', 'Cancelled'], true)) {
    http_response_code(400);
    echo "Cannot generate PDF: pass is {$status}.";
    exit;
}

// 6. Print and Download share the same counter.
// pass-pdf.php must call this logic first and produce the PDF only if it succeeds.
$printRes = $api->printPass([
    'pass_number' => $pass['pass_number'],
    'reason'      => $reason,
    'mode'        => $mode
], $mode);

if (!$printRes['success']) {
    http_response_code(400);
    echo htmlspecialchars($printRes['message']);
    exit;
}

// Total reprints = max(badge_printed - 1, 0)
$badgePrinted = (int)($printRes['data']['badge_printed'] ?? (($pass['badge_printed'] ?? 0) + 1));
$reprintsCount = max($badgePrinted - 1, 0);

// 7. Load TCPDF
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/../../lib/tcpdf/tcpdf.php')) {
    require_once __DIR__ . '/../../lib/tcpdf/tcpdf.php';
} else {
    die("TCPDF library not found at vendor/autoload.php or lib/tcpdf/tcpdf.php");
}

// Ensure standard font aliases (courier, helveticab, etc.) exist in tc-lib-pdf-font cache
$fontsTargetDir = __DIR__ . '/../../vendor/tecnickcom/tc-lib-pdf-font/target/fonts';
if (is_dir($fontsTargetDir) && file_exists($fontsTargetDir . '/arial.json')) {
    foreach ([
        'helveticab' => 'arialbd.json',
        'courier'    => 'arial.json',
        'courierb'   => 'arialbd.json',
        'courieri'   => 'ariali.json',
        'courierbi'  => 'arialbi.json',
    ] as $aliasName => $srcFile) {
        $dst = $fontsTargetDir . '/' . $aliasName . '.json';
        $src = $fontsTargetDir . '/' . $srcFile;
        if (!file_exists($dst) && file_exists($src)) {
            $fData = json_decode((string)file_get_contents($src), true);
            if ($fData) {
                $fData['name'] = $aliasName;
                @file_put_contents($dst, json_encode($fData));
            }
        }
    }
}

// 8. Pass size configuration: PASS_WIDTH_MM = 76 and PASS_HEIGHT_MM = 102
$cardWidth  = defined('PASS_WIDTH_MM') ? (float)PASS_WIDTH_MM : 76.0;
$cardHeight = defined('PASS_HEIGHT_MM') ? (float)PASS_HEIGHT_MM : 102.0;

// Initialize TCPDF with exact custom dimensions, zero margins, no auto page break
$pdf = new TCPDF('P', 'mm', [$cardWidth, $cardHeight], true, 'UTF-8', false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetMargins(0, 0, 0);
$pdf->SetAutoPageBreak(false, 0);
$pdf->AddPage();

// Card Base Canvas
$pdf->SetFillColor(255, 255, 255);
$pdf->Rect(0, 0, $cardWidth, $cardHeight, 'F');

// Top Header
$pdf->SetFillColor(25, 39, 35); // #192723 (sidebar teal)
$pdf->Rect(0, 0, $cardWidth, 9, 'F');

// Header: Site name
$siteName = strtoupper(trim((string)($pass['site'] ?? 'Pune Plant')));
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 7.5);
$pdf->SetXY(4, 2.5);
$pdf->Cell(45, 4, $siteName, 0, 0, 'L');

// Header: Visitor Type Pill
$visitorType = strtoupper(trim((string)($pass['type'] ?? 'Visitor')));
$pdf->SetFillColor(200, 236, 218); // #c8ecda
$pdf->SetTextColor(32, 74, 62);    // #204a3e
$pdf->SetFont('helvetica', 'B', 6);
$pdf->RoundedRect($cardWidth - 23, 2, 19, 5, 1, '1111', 'F');
$pdf->SetXY($cardWidth - 23, 2.5);
$pdf->Cell(19, 4, $visitorType, 0, 0, 'C');

// Accent Strip
$pdf->SetFillColor(36, 124, 109); // #247c6d
$pdf->Rect(0, 9, $cardWidth, 1, 'F');

// Person Photo / Avatar
$photoWidth = 14;
$photoHeight = 14;
$photoX = 4;
$photoY = 13;

$photoRendered = false;
$photoUrl = trim((string)($pass['photo_url'] ?? ''));
if ($photoUrl !== '') {
    $fullPhotoPath = null;
    if (file_exists($photoUrl)) {
        $fullPhotoPath = $photoUrl;
    } elseif (file_exists(BASE_PATH . '/' . ltrim($photoUrl, '/\\'))) {
        $fullPhotoPath = BASE_PATH . '/' . ltrim($photoUrl, '/\\');
    }

    if ($fullPhotoPath && is_file($fullPhotoPath)) {
        try {
            $pdf->Image($fullPhotoPath, $photoX, $photoY, $photoWidth, $photoHeight, '', '', '', false, 300, '', false, false, 1, 'CM');
            $photoRendered = true;
        } catch (Throwable $e) {
            $photoRendered = false;
        }
    }
}

// Neutral placeholder if no photo
if (!$photoRendered) {
    $pdf->SetFillColor(230, 240, 236); // #e6f0ec
    $pdf->RoundedRect($photoX, $photoY, $photoWidth, $photoHeight, 2, '1111', 'F');
    $pdf->SetTextColor(36, 124, 109);
    $pdf->SetFont('helvetica', 'B', 12);
    $holderInitial = strtoupper(substr(trim((string)($pass['holder'] ?? 'V')), 0, 1) ?: 'V');
    $pdf->SetXY($photoX, $photoY + 3);
    $pdf->Cell($photoWidth, 8, $holderInitial, 0, 0, 'C');
}

// Person: Name & Company
$pdf->SetTextColor(20, 24, 33);
$pdf->SetFont('helvetica', 'B', 9.5);
$pdf->SetXY(21, 13.5);
$pdf->Cell(51, 5, (string)($pass['holder'] ?? '—'), 0, 0, 'L', false, '', 1);

$pdf->SetTextColor(100, 116, 139);
$pdf->SetFont('helvetica', '', 7.5);
$pdf->SetXY(21, 19);
$pdf->Cell(51, 4, (string)($pass['company'] ?? 'Self'), 0, 0, 'L', false, '', 1);

// Details Grid Box
$gridY = 30;
$gridHeight = 36;
$pdf->SetFillColor(243, 247, 245); // #f3f7f5
$pdf->RoundedRect(4, $gridY, $cardWidth - 8, $gridHeight, 2, '1111', 'F');

$gridRows = [
    [
        'label1' => 'HOST',
        'val1'   => (string)($pass['host'] ?? '—'),
        'label2' => 'DEPARTMENT',
        'val2'   => (string)($pass['dept'] ?? '—')
    ],
    [
        'label1' => 'PURPOSE',
        'val1'   => (string)($pass['purpose'] ?? '—'),
        'label2' => 'DESTINATION',
        'val2'   => (string)($pass['destination'] ?? '—')
    ],
    [
        'label1' => 'DATE',
        'val1'   => (string)($pass['date'] ?? '—'),
        'label2' => 'VALID',
        'val2'   => (string)($pass['valid_range'] ?? '—')
    ]
];

$rowY = $gridY + 1.5;
foreach ($gridRows as $r) {
    // Labels
    $pdf->SetTextColor(120, 130, 140);
    $pdf->SetFont('helvetica', 'B', 5.5);
    $pdf->SetXY(6, $rowY);
    $pdf->Cell(32, 3, $r['label1'], 0, 0, 'L');
    $pdf->SetXY(39, $rowY);
    $pdf->Cell(32, 3, $r['label2'], 0, 0, 'L');

    // Values
    $pdf->SetTextColor(30, 41, 59);
    $pdf->SetFont('helvetica', 'B', 7);
    $pdf->SetXY(6, $rowY + 3);
    $pdf->Cell(32, 4.5, $r['val1'], 0, 0, 'L', false, '', 1);
    $pdf->SetXY(39, $rowY + 3);
    $pdf->Cell(32, 4.5, $r['val2'], 0, 0, 'L', false, '', 1);

    $rowY += 11;
}

// Separator Line
$pdf->SetDrawColor(220, 225, 230);
$pdf->Line(4, 69, $cardWidth - 4, 69);

// QR Code: Built-in TCPDF write2DBarcode (QRCODE,M) with gate_passes.qr_payload
$qrPayload = (string)($pass['qr_payload'] ?? $pass['pass_number']);
$pdf->write2DBarcode($qrPayload, 'QRCODE,M', 4, 71, 22, 22);

// Pass Number & Validity Instruction
$pdf->SetTextColor(20, 24, 33);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->SetXY(28, 72);
$pdf->Cell(44, 4.5, (string)$pass['pass_number'], 0, 0, 'L');

$pdf->SetTextColor(100, 116, 139);
$pdf->SetFont('helvetica', '', 6.5);
$pdf->SetXY(28, 77.5);
$validMsg = "Scan at the gate for entry and exit.\nReprints: " . (int)$reprintsCount;
$pdf->MultiCell(44, 3.5, $validMsg, 0, 'L');

// If pass state is Expired or Used, print the state prominently on the card
if ($status === 'Expired' || $status === 'Used') {
    $stateColor = ($status === 'Expired') ? [220, 53, 69] : [13, 110, 253]; // Red for Expired, Blue for Used
    $pdf->SetFillColor($stateColor[0], $stateColor[1], $stateColor[2]);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 7);
    $pdf->RoundedRect(28, 88, 44, 5, 1, '1111', 'F');
    $pdf->SetXY(28, 88.5);
    $pdf->Cell(44, 4, 'PASS STATE: ' . strtoupper($status), 0, 0, 'C');
}

// Bottom Note & Instruction Line
$pdf->SetFillColor(243, 247, 245);
$pdf->Rect(0, 96, $cardWidth, 6, 'F');
$pdf->SetTextColor(110, 120, 130);
$pdf->SetFont('helvetica', '', 5.5);
$pdf->SetXY(0, 97.5);
$pdf->Cell($cardWidth, 3, 'Wear visibly at all times. Return at exit. Emergency: 020 5550 1122', 0, 0, 'C');

// 9. Output Mode: download (attachment) or print (inline)
$filename = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)$pass['pass_number']) . '.pdf';

if ($mode === 'download') {
    $pdf->Output($filename, 'D');
} else {
    $pdf->Output($filename, 'I');
}
exit;

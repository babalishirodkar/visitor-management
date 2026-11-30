<?php

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
} elseif (file_exists(__DIR__ . '/../lib/tcpdf/tcpdf.php')) {
    require_once __DIR__ . '/../lib/tcpdf/tcpdf.php';
}

/**
 * Builds a single-page A4 Material Gate Pass PDF (Inward or Outward).
 *
 * @param array $data Configuration and movement details
 * @return TCPDF Configured PDF object ready for Output()
 */
function material_pass_pdf_build(array $data): TCPDF
{
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(12, 12, 12);
    // Disable auto page break to prevent any accidental second page
    $pdf->SetAutoPageBreak(false, 0);
    $pdf->AddPage();

    $esc = static fn($v) => trim((string)($v ?? '')) === '' ? '—' : (string)$v;

    $movementType = strtolower((string)($data['movement_type'] ?? 'inward'));
    $title = (string)($data['title'] ?? ($movementType === 'outward' ? 'Material Outward Gate Pass' : 'Material Inward Gate Pass'));
    $siteName = (string)($data['site_name'] ?? 'GateDesk Facility');
    $passCode = (string)($data['pass_code'] ?? 'PASS-00-0000');
    $status = (string)($data['status'] ?? 'Approved');
    $passStatus = (string)($data['pass_status'] ?? 'Active');
    $validUntil = !empty($data['valid_until']) ? (string)$data['valid_until'] : null;
    $createdAt = !empty($data['created_at']) ? (string)$data['created_at'] : date('Y-m-d');
    $printCount = (int)($data['print_count'] ?? 1);
    $qrPayload = (string)($data['qr_payload'] ?? ($movementType === 'outward' ? 'GD|OUT|' . $passCode : 'GD|IN|' . $passCode));
    $generatedBy = (string)($data['generated_by'] ?? 'System');
    $generatedAt = (string)($data['generated_at'] ?? date('d M Y H:i'));

    // ------------------------------------------------------------------------
    // 1. Header band (Y: 0 - 30 mm dark green, 30 - 32 mm accent line)
    // ------------------------------------------------------------------------
    $pdf->SetFillColor(25, 39, 35);
    $pdf->Rect(0, 0, 210, 30, 'F');
    $pdf->SetFillColor(36, 124, 109);
    $pdf->Rect(0, 30, 210, 2, 'F');

    // Site Name
    $pdf->SetTextColor(160, 185, 178);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->SetXY(12, 4);
    $pdf->Cell(110, 4, strtoupper($siteName), 0, 0, 'L');

    // Pass Title
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 15);
    $pdf->SetXY(12, 8.5);
    $pdf->Cell(110, 6.5, $title, 0, 0, 'L');

    // Pass Number
    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->SetXY(12, 15.5);
    $pdf->Cell(110, 5, $passCode, 0, 0, 'L');

    // Date & Validity
    $pdf->SetTextColor(200, 218, 212);
    $pdf->SetFont('helvetica', '', 7.5);
    $pdf->SetXY(12, 21);
    $dateStr = 'Date: ' . date('d M Y', strtotime($createdAt));
    if ($validUntil) {
        $dateStr .= '   |   Valid until: ' . date('d M Y', strtotime($validUntil));
    }
    $pdf->Cell(110, 4, $dateStr, 0, 0, 'L');

    // ------------------------------------------------------------------------
    // 2. QR Code (26x26 mm with quiet zone at right) & Status Stamp
    // ------------------------------------------------------------------------
    // White background quiet zone for QR
    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect(172, 2, 26, 26, 'F');
    $pdf->write2DBarcode($qrPayload, 'QRCODE,M', 173, 3, 24, 24);

    // Status pill placed beside QR (X: 122 to 168)
    $passStatusUpper = strtoupper($passStatus);
    $statusUpper = strtoupper($status);

    // Color logic
    if (in_array($passStatusUpper, ['REVOKED', 'CANCELLED', 'EXPIRED'], true) || in_array($statusUpper, ['REJECTED', 'CANCELLED'], true)) {
        $pillBg = [185, 28, 28]; // Red
    } elseif (in_array($statusUpper, ['PARTIALLY RECEIVED', 'PARTIAL'], true)) {
        $pillBg = [217, 119, 6]; // Amber
    } elseif (in_array($statusUpper, ['RECEIVED', 'RELEASED', 'USED', 'CLOSED'], true) || $passStatusUpper === 'USED') {
        $pillBg = [30, 64, 175]; // Blue
    } else {
        $pillBg = [22, 101, 52]; // Green
    }

    $pillText = $passStatusUpper !== 'NOT ISSUED' ? $passStatusUpper : $statusUpper;
    $pdf->SetFillColor($pillBg[0], $pillBg[1], $pillBg[2]);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 8.5);
    $pdf->RoundedRect(122, 6, 46, 7, 1.5, '1111', 'F');
    $pdf->SetXY(122, 6.5);
    $pdf->Cell(46, 6, $pillText, 0, 0, 'C');

    // Status description
    $pdf->SetTextColor(200, 218, 212);
    $pdf->SetFont('helvetica', '', 7);
    $pdf->SetXY(122, 14);
    $pdf->Cell(46, 4, 'Status: ' . $status, 0, 0, 'C');

    // Duplicate badge if reprinted
    if ($printCount > 1) {
        $pdf->SetFillColor(254, 242, 242);
        $pdf->SetDrawColor(239, 68, 68);
        $pdf->SetTextColor(185, 28, 28);
        $pdf->SetFont('helvetica', 'B', 7);
        $pdf->RoundedRect(122, 19, 46, 5.5, 1, '1111', 'DF');
        $pdf->SetXY(122, 19.5);
        $pdf->Cell(46, 4.5, 'DUPLICATE (COPY #' . $printCount . ')', 0, 0, 'C');
    }

    // ------------------------------------------------------------------------
    // 3. Info grid (4 columns x 3-4 rows with label over value, clean borders)
    // ------------------------------------------------------------------------
    $gridY = 35;
    $gridRows = $data['info_grid'] ?? [];
    if (!$gridRows) {
        // Fallback default grid
        $gridRows = [
            [
                ['label' => ($movementType === 'outward' ? 'DESTINATION' : 'SUPPLIER'), 'value' => $esc($data['party'] ?? $data['supplier'] ?? '')],
                ['label' => 'TYPE / PURPOSE', 'value' => $esc($data['purpose'] ?? '')],
                ['label' => 'PO / REFERENCE', 'value' => $esc($data['linked_order_ref'] ?? '')],
                ['label' => 'CHALLAN / INVOICE', 'value' => $esc($data['reference_doc'] ?? '')],
            ],
            [
                ['label' => 'VEHICLE', 'value' => $esc($data['vehicle_number'] ?? '')],
                ['label' => 'DRIVER', 'value' => $esc($data['driver_name'] ?? '')],
                ['label' => 'DEPARTMENT', 'value' => $esc($data['dept_name'] ?? '')],
                ['label' => ($movementType === 'outward' ? 'REQUESTER' : 'RECIPIENT'), 'value' => $esc($data['recipient_or_requester'] ?? $data['recipient_display'] ?? '')],
            ],
            [
                ['label' => 'GATE', 'value' => $esc($data['gate_name'] ?? '')],
                ['label' => 'RETURNABLE', 'value' => (!empty($data['is_returnable']) ? 'Yes' : 'No')],
                ['label' => 'EXPECTED RETURN', 'value' => $esc($data['expected_return_date'] ?? '')],
                ['label' => 'AUTHORIZATION', 'value' => $esc($data['authorized_by'] ?? ($status === 'Approved' ? 'Approved' : $status))],
            ],
        ];
    }

    $colW = 186 / 4; // 46.5 mm
    $rowH = 9.0;
    $totalGridH = count($gridRows) * $rowH;

    // Grid container background and border
    $pdf->SetFillColor(248, 250, 249);
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->SetLineWidth(0.2);
    $pdf->RoundedRect(12, $gridY, 186, $totalGridH, 1.5, '1111', 'DF');

    foreach ($gridRows as $rIdx => $rowCells) {
        $curY = $gridY + ($rIdx * $rowH);
        foreach ($rowCells as $cIdx => $cell) {
            $curX = 12 + ($cIdx * $colW);

            // Inner cell divider
            if ($cIdx > 0) {
                $pdf->Line($curX, $curY + 1, $curX, $curY + $rowH - 1);
            }
            if ($rIdx > 0) {
                $pdf->Line($curX + 1, $curY, $curX + $colW - 1, $curY);
            }

            // Label (small grey)
            $pdf->SetTextColor(100, 116, 139);
            $pdf->SetFont('helvetica', 'B', 6);
            $pdf->SetXY($curX + 2, $curY + 1.2);
            $pdf->Cell($colW - 4, 3, strtoupper((string)($cell['label'] ?? '')), 0, 0, 'L');

            // Value (bold dark)
            $pdf->SetTextColor(20, 30, 25);
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->SetXY($curX + 2, $curY + 4.2);
            $val = $esc($cell['value'] ?? '');
            if (strlen($val) > 26) {
                $pdf->SetFont('helvetica', 'B', 7);
            }
            $pdf->Cell($colW - 4, 4, $val, 0, 0, 'L');
        }
    }

    // ------------------------------------------------------------------------
    // 4. Items table (Cap at 10 rows, zebra striping, thin light borders)
    // ------------------------------------------------------------------------
    $itemsStartY = $gridY + $totalGridH + 3.5;
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->SetTextColor(25, 39, 35);
    $pdf->SetXY(12, $itemsStartY);
    $pdf->Cell(186, 4.5, 'ITEM BREAKDOWN', 0, 1, 'L');

    $tableY = $itemsStartY + 5;
    // Column widths total = 186 mm
    $colWidths = [
        'desc'    => 60,
        'unit'    => 14,
        'ordered' => 22,
        'rel_rec' => 24,
        'dmg'     => 20,
        'rej'     => 20,
        'bal'     => 26,
    ];

    $relRecHeader = $movementType === 'outward' ? 'Released' : 'Received';

    // Header row
    $pdf->SetFillColor(230, 240, 236);
    $pdf->SetDrawColor(210, 225, 218);
    $pdf->SetTextColor(25, 39, 35);
    $pdf->SetFont('helvetica', 'B', 7.5);
    $pdf->SetXY(12, $tableY);
    $pdf->Cell($colWidths['desc'], 5.5, ' Description', 1, 0, 'L', true);
    $pdf->Cell($colWidths['unit'], 5.5, 'Unit', 1, 0, 'C', true);
    $pdf->Cell($colWidths['ordered'], 5.5, 'Ordered', 1, 0, 'R', true);
    $pdf->Cell($colWidths['rel_rec'], 5.5, $relRecHeader, 1, 0, 'R', true);
    $pdf->Cell($colWidths['dmg'], 5.5, 'Damaged', 1, 0, 'R', true);
    $pdf->Cell($colWidths['rej'], 5.5, 'Rejected', 1, 0, 'R', true);
    $pdf->Cell($colWidths['bal'], 5.5, 'Balance ', 1, 1, 'R', true);

    $items = $data['items'] ?? [];
    $maxItemRows = 10;
    $itemRowH = 5.6;
    $totalItems = count($items);
    $itemsToShow = array_slice($items, 0, $totalItems > $maxItemRows ? $maxItemRows - 1 : $maxItemRows);

    $pdf->SetFont('helvetica', '', 7.5);
    $pdf->SetDrawColor(230, 235, 232);

    $rowY = $tableY + 5.5;
    foreach ($itemsToShow as $idx => $it) {
        $pdf->SetFillColor($idx % 2 === 0 ? 255 : 250, $idx % 2 === 0 ? 255 : 252, $idx % 2 === 0 ? 255 : 251);
        $pdf->SetXY(12, $rowY);
        $pdf->SetTextColor(30, 41, 59);

        $desc = (string)($it['description'] ?? $it['item_description'] ?? '—');
        if (strlen($desc) > 38) {
            $desc = substr($desc, 0, 35) . '…';
        }

        $unit = (string)($it['unit'] ?? 'nos');
        $ordered = isset($it['ordered']) ? (string)$it['ordered'] : (isset($it['quantity']) ? (string)$it['quantity'] : '—');
        $relRec = isset($it['received_or_released']) ? (string)$it['received_or_released'] : (isset($it['received']) ? (string)$it['received'] : (isset($it['released']) ? (string)$it['released'] : '—'));
        $damaged = isset($it['damaged']) ? (string)$it['damaged'] : '0';
        $rejected = isset($it['rejected']) ? (string)$it['rejected'] : '0';
        $balance = isset($it['balance']) ? (string)$it['balance'] : '—';

        $pdf->Cell($colWidths['desc'], $itemRowH, ' ' . $desc, 1, 0, 'L', true);
        $pdf->Cell($colWidths['unit'], $itemRowH, $unit, 1, 0, 'C', true);
        $pdf->Cell($colWidths['ordered'], $itemRowH, $ordered, 1, 0, 'R', true);
        $pdf->Cell($colWidths['rel_rec'], $itemRowH, $relRec, 1, 0, 'R', true);
        $pdf->Cell($colWidths['dmg'], $itemRowH, $damaged, 1, 0, 'R', true);
        $pdf->Cell($colWidths['rej'], $itemRowH, $rejected, 1, 0, 'R', true);
        $pdf->Cell($colWidths['bal'], $itemRowH, $balance . ' ', 1, 1, 'R', true);

        $rowY += $itemRowH;
    }

    if ($totalItems > $maxItemRows) {
        $remaining = $totalItems - ($maxItemRows - 1);
        $pdf->SetFillColor(241, 245, 249);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->SetFont('helvetica', 'I', 7.5);
        $pdf->SetXY(12, $rowY);
        $pdf->Cell(186, $itemRowH, " + {$remaining} more item(s), see system record", 1, 1, 'L', true);
        $rowY += $itemRowH;
    }

    // ------------------------------------------------------------------------
    // 5. Receipts / Returns Summary (Cap at 3 compact lines)
    // ------------------------------------------------------------------------
    $summaryLines = $data['summaries'] ?? [];
    $summaryTitle = (string)($data['summary_title'] ?? ($movementType === 'outward' ? 'RETURNS SUMMARY' : 'RECEIPTS SUMMARY'));

    $currentY = $rowY + 2.5;
    if (!empty($summaryLines)) {
        $pdf->SetFont('helvetica', 'B', 7.5);
        $pdf->SetTextColor(25, 39, 35);
        $pdf->SetXY(12, $currentY);
        $pdf->Cell(186, 4, $summaryTitle, 0, 1, 'L');
        $currentY += 4.5;

        $pdf->SetFont('helvetica', '', 7);
        $pdf->SetTextColor(51, 65, 85);
        $sumLimit = 3;
        $shownSummaries = array_slice($summaryLines, 0, $sumLimit);
        foreach ($shownSummaries as $sRow) {
            $pdf->SetXY(14, $currentY);
            $lineText = '• ' . (is_array($sRow) ? implode('  |  ', array_filter($sRow)) : (string)$sRow);
            if (strlen($lineText) > 130) {
                $lineText = substr($lineText, 0, 127) . '…';
            }
            $pdf->Cell(184, 3.8, $lineText, 0, 1, 'L');
            $currentY += 4.0;
        }
        if (count($summaryLines) > $sumLimit) {
            $moreSum = count($summaryLines) - $sumLimit;
            $pdf->SetFont('helvetica', 'I', 6.5);
            $pdf->SetXY(14, $currentY);
            $pdf->Cell(184, 3.5, "+ {$moreSum} additional record(s)", 0, 1, 'L');
            $currentY += 4.0;
        }
    }

    // ------------------------------------------------------------------------
    // 6. Remarks Box (Fixed height 12-14 mm, text truncated)
    // ------------------------------------------------------------------------
    $remarksText = trim((string)($data['remarks'] ?? ''));
    if ($remarksText === '') $remarksText = '—';

    // Clamp currentY so remarks never push down into signatures
    $remarksY = max($currentY + 1.5, 195);
    if ($remarksY > 213) $remarksY = 213;

    $pdf->SetFont('helvetica', 'B', 7);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->SetXY(12, $remarksY);
    $pdf->Cell(186, 3.5, 'REMARKS / INSTRUCTIONS', 0, 1, 'L');

    $pdf->SetDrawColor(226, 232, 240);
    $pdf->SetFillColor(255, 255, 255);
    $pdf->RoundedRect(12, $remarksY + 4, 186, 12, 1, '1111', 'DF');
    $pdf->SetXY(13.5, $remarksY + 4.8);
    $pdf->SetFont('helvetica', '', 7);
    $pdf->SetTextColor(51, 65, 85);
    $truncRemarks = strlen($remarksText) > 260 ? substr($remarksText, 0, 257) . '…' : $remarksText;
    $pdf->MultiCell(183, 3.5, $truncRemarks, 0, 'L', false);

    // ------------------------------------------------------------------------
    // 7. Returnable Warning (if applicable) & Signatures (Fixed at Y=235)
    // ------------------------------------------------------------------------
    if (!empty($data['is_returnable'])) {
        $warningText = (string)($data['returnable_warning'] ?? 'RETURNABLE MATERIAL: Must be returned to site on or before ' . ($data['expected_return_date'] ?? 'the agreed return date') . '.');
        $pdf->SetFillColor(254, 243, 199);
        $pdf->SetDrawColor(245, 158, 11);
        $pdf->SetTextColor(146, 64, 14);
        $pdf->SetFont('helvetica', 'B', 6.8);
        $pdf->RoundedRect(12, 227.5, 186, 5.5, 1, '1111', 'DF');
        $pdf->SetXY(12, 228);
        $pdf->Cell(186, 4.5, '⚠  ' . $warningText, 0, 0, 'C');
    }

    $sigY = 235;
    $sigW = 58;
    $sigH = 18;
    $sigG = 6;
    $sigLabels = $data['signatures'] ?? ($movementType === 'outward' ? ['Security / Gate', 'Requester', 'Stores / Admin'] : ['Security / Gate', 'Recipient', 'Stores / Admin']);

    $pdf->SetDrawColor(203, 213, 225);
    $pdf->SetFillColor(255, 255, 255);

    foreach ($sigLabels as $sIdx => $sLabel) {
        $sX = 12 + ($sIdx * ($sigW + $sigG));
        $pdf->RoundedRect($sX, $sigY, $sigW, $sigH, 1.5, '1111', 'DF');

        // Signature baseline
        $pdf->Line($sX + 5, $sigY + 12, $sX + $sigW - 5, $sigY + 12);

        $pdf->SetFont('helvetica', 'B', 7);
        $pdf->SetTextColor(71, 85, 105);
        $pdf->SetXY($sX, $sigY + 12.8);
        $pdf->Cell($sigW, 4, $sLabel, 0, 0, 'C');
    }

    // ------------------------------------------------------------------------
    // 8. Footer (Fixed at Y=282 mm)
    // ------------------------------------------------------------------------
    $pdf->SetDrawColor(226, 232, 240);
    $pdf->Line(12, 280, 198, 280);

    $pdf->SetXY(12, 282);
    $pdf->SetFont('helvetica', '', 7);
    $pdf->SetTextColor(100, 116, 139);
    $footerText = "Generated {$generatedAt} by {$generatedBy}   |   Valid only with an Active status   |   GateDesk Enterprise";
    $pdf->Cell(186, 4.5, $footerText, 0, 0, 'C');

    // ------------------------------------------------------------------------
    // Strict Single-Page Assertion
    // ------------------------------------------------------------------------
    while ($pdf->getNumPages() > 1) {
        $pdf->deletePage($pdf->getNumPages());
    }

    return $pdf;
}

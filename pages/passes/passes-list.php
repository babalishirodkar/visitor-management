<?php
require_once __DIR__ . '/../../includes/helpers.php';

// Fetch real passes from DB
$allPasses = get_all_passes();

// Handle pre-selected pass via ?ref= or ?id=
$selectedRef = trim($_GET['ref'] ?? ($_GET['id'] ?? ''));
$selectedPass = null;
if ($selectedRef !== '') {
    foreach ($allPasses as $p) {
        if ($p['pass_number'] === $selectedRef || $p['appointment_ref'] === $selectedRef || (string)$p['id'] === $selectedRef) {
            $selectedPass = $p;
            break;
        }
    }
}
if (!$selectedPass && !empty($allPasses)) {
    $selectedPass = $allPasses[0];
}

$pageTitle = 'Gate passes & badges';
$activeNav = 'passes';
$needsQR = true;

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

// Fallback badge view when empty
$badgeData = $selectedPass ?? [
    'pass_number'   => 'NO PASSES',
    'holder'        => 'No Pass Issued',
    'company'       => '—',
    'type'          => 'Visitor',
    'host'          => '—',
    'dept'          => '—',
    'purpose'       => '—',
    'destination'   => '—',
    'date'          => date('d M Y'),
    'valid_range'   => '—',
    'valid_until'   => '—',
    'status'        => 'Active',
    'badge_printed' => 0,
    'reprints'      => 0,
    'site'          => $currentSite ?? 'Pune Plant',
    'qr_payload'    => 'NONE'
];
$badgeData['badge_printed'] = (int)($badgeData['badge_printed'] ?? 0);
$badgeData['reprints'] = max($badgeData['badge_printed'] - 1, 0);

$canPrint = can('passes', 'create');
$canExport = can('passes', 'export');
$initialPrinted = $badgeData['badge_printed'];
$initialPrintLabel = ($initialPrinted === 0) ? 'Print badge' : 'Reprint badge';

$headerBtns = ($canPrint ? '<button type="button" class="btn btn-outline-ink" id="topPrintBtn"><i class="bi bi-printer me-1"></i><span id="topPrintBtnText">' . $initialPrintLabel . '</span></button>' : '')
            . ($canExport ? '<button type="button" class="btn btn-amber" id="topDownloadBtn"><i class="bi bi-file-earmark-pdf me-1"></i>Download PDF</button>' : '');

page_header(
    'Gate passes & badges',
    'Preview, print and track visitor passes. A pass is only issued once approvals and checks are complete.',
    $headerBtns
);
?>
<div class="badge-wrap">
  <div>
    <div class="gate-badge" id="badge">
      <div class="gb-head"><b id="gbSite"><?= e(strtoupper($badgeData['site'])) ?></b><span class="gb-type" id="gbType"><?= e(strtoupper($badgeData['type'])) ?></span></div>
      <div class="gb-strip"></div>
      <div class="gb-body">
        <div class="gb-person"><div class="gb-photo"><i class="bi bi-person-fill"></i></div>
          <div><div class="gb-name" id="gbName"><?= e($badgeData['holder']) ?></div><div class="gb-co" id="gbCo"><?= e($badgeData['company']) ?></div></div></div>
        <div class="gb-grid">
          <div><span>Host</span><b id="gbHost"><?= e($badgeData['host']) ?></b></div><div><span>Department</span><b id="gbDept"><?= e($badgeData['dept']) ?></b></div>
          <div><span>Purpose</span><b id="gbPurpose"><?= e($badgeData['purpose']) ?></b></div><div><span>Destination</span><b id="gbDest"><?= e($badgeData['destination']) ?></b></div>
          <div><span>Date</span><b id="gbDate"><?= e($badgeData['date']) ?></b></div><div><span>Valid</span><b id="gbValid"><?= e($badgeData['valid_range']) ?></b></div>
        </div>
      </div>
      <div class="gb-foot"><div id="qrBox" role="img" aria-label="QR code for this pass"></div>
        <div><div class="gb-id" id="gbId"><?= e($badgeData['pass_number']) ?></div><div class="gb-valid">Scan at the gate for entry and exit.<br><span id="gbReprints">Reprints: <?= (int)$badgeData['reprints'] ?></span></div></div></div>
      <div class="gb-note">Wear visibly at all times. Return at exit. Emergency: 020 5550 1122</div>
    </div>
  </div>

  <div class="flex-grow-1" style="min-width:320px">
    <div class="panel">
      <div class="panel-head"><h2>Passes issued</h2></div>
      <?php table_tools('passTable', 'Search pass number or name'); ?>
      <div class="table-responsive"><table class="table table-hover" id="passTable">
        <thead><tr><th>Pass</th><th>Holder</th><th>Type</th><th>Valid until</th><th>State</th><th class="text-end">Actions</th></tr></thead>
        <tbody>
        <?php if (empty($allPasses)): ?>
          <tr><td colspan="6" class="text-center py-4 text-muted"><i class="bi bi-info-circle me-1"></i>No passes issued yet. Passes are created automatically when visits become Approved.</td></tr>
        <?php else: ?>
          <?php foreach ($allPasses as $p): 
            $pBadgePrinted = (int)($p['badge_printed'] ?? 0);
            $pReprints = max($pBadgePrinted - 1, 0);
            $passJson = json_encode([
              'id'            => $p['pass_number'],
              'name'          => $p['holder'],
              'co'            => $p['company'],
              'type'          => $p['type'],
              'host'          => $p['host'],
              'dept'          => $p['dept'],
              'purpose'       => $p['purpose'],
              'destination'   => $p['destination'],
              'date'          => $p['date'],
              'valid_range'   => $p['valid_range'],
              'badge_printed' => $pBadgePrinted,
              'reprints'      => $pReprints,
              'status'        => $p['status'],
              'site'          => $p['site'],
              'qr_payload'    => $p['qr_payload']
            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            $isRevoked = in_array($p['status'], ['Revoked', 'Cancelled'], true);
            $isActive = ($selectedPass && $selectedPass['pass_number'] === $p['pass_number']);
          ?>
          <tr data-pass-row="<?= e($p['pass_number']) ?>" data-show-pass='<?= $passJson ?>' style="cursor:pointer;" class="<?= $isActive ? 'table-active' : '' ?>">
            <td class="ref mono fw-bold"><?= e($p['pass_number']) ?></td>
            <td><?= e($p['holder']) ?><span class="sub"><?= e($p['company']) ?></span></td>
            <td><?= visit_type_badge($p['type'] ?? '', (int)($p['is_walkin'] ?? 0) === 1) ?></td>
            <td class="mono"><?= e($p['valid_until']) ?></td>
            <td class="status-cell"><?= badge($p['status']) ?></td>
            <td class="text-end" onclick="event.stopPropagation();">
              <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                <button type="button" class="btn-action-icon qr" title="Preview Badge &amp; QR" data-bs-toggle="tooltip" data-show-pass='<?= $passJson ?>'>
                  <i class="bi bi-qr-code"></i>
                </button>
                <a href="<?= page_url('passes', 'add', ['id' => $p['pass_number'], 'mode' => 'view']) ?>" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip">
                  <i class="bi bi-eye"></i>
                </a>
                <?php if (!$isRevoked): ?>
                  <?php if (can('passes', 'create')): 
                    $rowPrintTitle = ($pBadgePrinted === 0) ? 'Print badge' : 'Reprint badge';
                  ?>
                  <button type="button" class="btn-action-icon edit text-primary row-print-btn" title="<?= $rowPrintTitle ?>" data-bs-toggle="tooltip" data-pass-ref="<?= e($p['pass_number']) ?>" data-badge-printed="<?= $pBadgePrinted ?>" data-reprints="<?= $pReprints ?>">
                    <i class="bi bi-printer"></i>
                  </button>
                  <?php endif; ?>
                  <?php if (can('passes', 'cancel')): ?>
                  <button type="button" class="btn-action-icon delete text-danger" title="Revoke pass" data-bs-toggle="modal" data-bs-target="#revokeModal" data-pass-ref="<?= e($p['pass_number']) ?>">
                    <i class="bi bi-shield-x"></i>
                  </button>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        <?php endif; ?>
        </tbody></table></div>
    </div>
    <div class="small text-secondary mt-2">Pass states: Active, Used, Expired, Cancelled, Revoked. Every print and reprint is logged.</div>
  </div>
</div>

<?php
modal_open('reprintModal', 'Reprint badge', 'modal-md', 'Proceed', 'Pass sent to printer / download');
?>
<input type="hidden" id="reprintPassRef" name="ref">
<input type="hidden" id="reprintTargetMode" name="target_mode" value="print">
<label class="form-label req" for="reprintReason">Reason for reprint</label>
<select class="form-select" id="reprintReason" name="reason" required>
  <option value="">Select reason</option>
  <option value="Badge lost">Badge lost</option>
  <option value="Badge damaged">Badge damaged</option>
  <option value="Printer error">Printer error</option>
  <option value="Visitor details updated">Visitor details updated</option>
</select>
<p class="small text-secondary mt-2 mb-0" id="reprintPolicyNotice">Pass: <span id="reprintNoticePass" class="fw-bold"></span>. Previous reprints: <span id="reprintNoticeCount" class="fw-bold">0</span>. Reason is required to proceed.</p>
<?php modal_close('Proceed');

modal_open('revokeModal', 'Revoke pass', 'modal-md', 'Revoke', 'Pass revoked – it will fail at the gate');
?>
<input type="hidden" id="revokePassRef" name="ref">
<label class="form-label req" for="revokeReason">Reason</label>
<textarea class="form-control" id="revokeReason" name="reason" rows="3" required placeholder="Reason for revocation is required..."></textarea>
<p class="small text-secondary mt-2 mb-0" id="revokePolicyNotice">A revoked pass is rejected at the gate straight away. This cannot be undone.</p>
<?php modal_close('Revoke pass');

require_once __DIR__ . '/../../includes/footer.php';
$extraScripts = <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', () => {
  let currentPass = {
    id: document.getElementById('gbId').textContent.trim(),
    badge_printed: parseInt(document.getElementById('topPrintBtnText')?.textContent.includes('Reprint') ? 1 : 0),
    reprints: parseInt((document.getElementById('gbReprints').textContent.match(/\d+/) || [0])[0]),
    status: 'Active'
  };

  // Find initial full pass object from active row if available
  const initialRow = document.querySelector('#passTable tbody tr.table-active');
  if (initialRow && initialRow.dataset.showPass) {
    try {
      currentPass = JSON.parse(initialRow.dataset.showPass);
    } catch(e) {}
  }

  // Initial QR render
  const initialPassId = document.getElementById('gbId').textContent.trim();
  if (window.renderQR && initialPassId && initialPassId !== 'NO PASSES') {
    window.renderQR('#qrBox', initialPassId);
  }

  function updateActionButtons() {
    const topPrintBtn = document.getElementById('topPrintBtn');
    const topPrintBtnText = document.getElementById('topPrintBtnText');
    const topDownloadBtn = document.getElementById('topDownloadBtn');

    if (!currentPass || !currentPass.id || currentPass.id === 'NO PASSES') {
      if (topPrintBtn) topPrintBtn.disabled = true;
      if (topDownloadBtn) topDownloadBtn.disabled = true;
      return;
    }

    const isRevoked = ['Revoked', 'Cancelled'].includes(currentPass.status);
    if (topPrintBtn) {
      topPrintBtn.disabled = isRevoked;
      const printed = parseInt(currentPass.badge_printed || 0);
      if (topPrintBtnText) {
        topPrintBtnText.textContent = (printed === 0) ? 'Print badge' : 'Reprint badge';
      }
    }

    if (topDownloadBtn) {
      topDownloadBtn.disabled = isRevoked;
    }
  }

  updateActionButtons();

  function selectPass(d) {
    if (!d) return;
    currentPass = d;

    document.getElementById('gbName').textContent = d.name || '—';
    document.getElementById('gbCo').textContent = d.co || '—';
    document.getElementById('gbId').textContent = d.id || '—';
    document.getElementById('gbType').textContent = (d.type || 'VISITOR').toUpperCase();
    document.getElementById('gbSite').textContent = (d.site || 'PUNE PLANT').toUpperCase();
    document.getElementById('gbHost').textContent = d.host || '—';
    document.getElementById('gbDept').textContent = d.dept || '—';
    document.getElementById('gbPurpose').textContent = d.purpose || '—';
    document.getElementById('gbDest').textContent = d.destination || '—';
    document.getElementById('gbDate').textContent = d.date || '—';
    document.getElementById('gbValid').textContent = d.valid_range || '—';

    const printed = parseInt(d.badge_printed || 0);
    const reprints = Math.max(printed - 1, 0);
    document.getElementById('gbReprints').textContent = 'Reprints: ' + reprints;

    if (window.renderQR) {
      window.renderQR('#qrBox', d.qr_payload || d.id);
    }

    // Highlight row in table
    document.querySelectorAll('#passTable tbody tr').forEach(tr => tr.classList.remove('table-active'));
    const activeRow = document.querySelector(`tr[data-pass-row="${d.id}"]`);
    if (activeRow) activeRow.classList.add('table-active');

    updateActionButtons();
    document.getElementById('badge').scrollIntoView({behavior:'smooth', block:'nearest'});
  }

  // Row and button click to update badge preview
  document.querySelectorAll('[data-show-pass]').forEach(el => {
    el.addEventListener('click', () => {
      try {
        const d = JSON.parse(el.dataset.showPass);
        selectPass(d);
      } catch (err) {}
    });
  });

  function openReprintModal(passRef, targetMode, reprintCount) {
    const reprintModalEl = document.getElementById('reprintModal');
    if (!reprintModalEl) return;

    document.getElementById('reprintPassRef').value = passRef;
    document.getElementById('reprintTargetMode').value = targetMode;
    document.getElementById('reprintReason').value = '';
    document.getElementById('reprintNoticePass').textContent = passRef;
    document.getElementById('reprintNoticeCount').textContent = reprintCount;

    const modalTitle = reprintModalEl.querySelector('.modal-title');
    if (modalTitle) {
      modalTitle.textContent = (targetMode === 'download') ? 'Download PDF' : 'Reprint badge';
    }

    const modalInstance = bootstrap.Modal.getOrCreateInstance(reprintModalEl);
    modalInstance.show();
  }

  function markPassPrintedLocally(passRef) {
    const row = document.querySelector(`tr[data-pass-row="${passRef}"]`);
    let newPrinted = 1;
    let newReprints = 0;

    if (row) {
      try {
        const showData = JSON.parse(row.dataset.showPass || '{}');
        const prevPrinted = parseInt(showData.badge_printed || 0);
        newPrinted = prevPrinted + 1;
        newReprints = Math.max(newPrinted - 1, 0);

        showData.badge_printed = newPrinted;
        showData.reprints = newReprints;
        row.dataset.showPass = JSON.stringify(showData);
      } catch(e) {}

      const rowBtn = row.querySelector('.row-print-btn');
      if (rowBtn) {
        rowBtn.dataset.badgePrinted = newPrinted;
        rowBtn.dataset.reprints = newReprints;
        rowBtn.title = 'Reprint badge';
      }
    }

    if (currentPass && currentPass.id === passRef) {
      currentPass.badge_printed = newPrinted;
      currentPass.reprints = newReprints;
      document.getElementById('gbReprints').textContent = 'Reprints: ' + newReprints;
      updateActionButtons();
    }
  }

  // Top Print Badge button handler
  const topPrintBtn = document.getElementById('topPrintBtn');
  if (topPrintBtn) {
    topPrintBtn.addEventListener('click', () => {
      if (!currentPass || !currentPass.id || currentPass.id === 'NO PASSES') return;
      if (['Revoked', 'Cancelled'].includes(currentPass.status)) {
        window.toast('Cannot print revoked or cancelled pass', 'Error');
        return;
      }

      const printed = parseInt(currentPass.badge_printed || 0);
      if (printed === 0) {
        // First print: open directly in new tab with no modal
        const url = `pass-pdf.php?pass=${encodeURIComponent(currentPass.id)}&mode=print`;
        window.open(url, '_blank');
        markPassPrintedLocally(currentPass.id);
      } else {
        // Subsequent reprint: open reason modal first
        openReprintModal(currentPass.id, 'print', parseInt(currentPass.reprints || 0));
      }
    });
  }

  // Top Download PDF button handler
  const topDownloadBtn = document.getElementById('topDownloadBtn');
  if (topDownloadBtn) {
    topDownloadBtn.addEventListener('click', () => {
      if (!currentPass || !currentPass.id || currentPass.id === 'NO PASSES') return;
      if (['Revoked', 'Cancelled'].includes(currentPass.status)) {
        window.toast('Cannot download revoked or cancelled pass', 'Error');
        return;
      }

      const printed = parseInt(currentPass.badge_printed || 0);
      if (printed === 0) {
        // First download: open directly with no modal
        const url = `pass-pdf.php?pass=${encodeURIComponent(currentPass.id)}&mode=download`;
        window.location.href = url;
        markPassPrintedLocally(currentPass.id);
      } else {
        // Subsequent download: open reason modal first
        openReprintModal(currentPass.id, 'download', parseInt(currentPass.reprints || 0));
      }
    });
  }

  // Row print icon handler
  document.querySelectorAll('.row-print-btn').forEach(btn => {
    btn.addEventListener('click', (e) => {
      e.stopPropagation();
      const passRef = btn.dataset.passRef;
      const printed = parseInt(btn.dataset.badgePrinted || 0);
      const reprints = parseInt(btn.dataset.reprints || 0);

      if (printed === 0) {
        const url = `pass-pdf.php?pass=${encodeURIComponent(passRef)}&mode=print`;
        window.open(url, '_blank');
        markPassPrintedLocally(passRef);
      } else {
        openReprintModal(passRef, 'print', reprints);
      }
    });
  });

  // Modal event bindings
  const reprintModalEl = document.getElementById('reprintModal');
  if (reprintModalEl) {
    const reprintForm = reprintModalEl.querySelector('form');
    if (reprintForm) {
      reprintForm.addEventListener('submit', (e) => {
        e.preventDefault();
        const passRef = document.getElementById('reprintPassRef').value;
        const mode = document.getElementById('reprintTargetMode').value || 'print';
        const reasonSelect = document.getElementById('reprintReason');
        const reason = reasonSelect.value.trim();
        if (!reason) {
          reasonSelect.focus();
          return;
        }

        const modalInstance = bootstrap.Modal.getInstance(reprintModalEl);
        if (modalInstance) modalInstance.hide();

        const url = `pass-pdf.php?pass=${encodeURIComponent(passRef)}&mode=${encodeURIComponent(mode)}&reason=${encodeURIComponent(reason)}`;
        if (mode === 'download') {
          window.location.href = url;
        } else {
          window.open(url, '_blank');
        }

        markPassPrintedLocally(passRef);
      });
    }
  }

  const revokeModalEl = document.getElementById('revokeModal');
  if (revokeModalEl) {
    revokeModalEl.addEventListener('show.bs.modal', (e) => {
      const btn = e.relatedTarget;
      if (btn) {
        const passRef = btn.dataset.passRef;
        document.getElementById('revokePassRef').value = passRef;
        document.getElementById('revokeReason').value = '';
        document.getElementById('revokePolicyNotice').textContent = `Pass ${passRef} will be rejected at the gate straight away. This cannot be undone.`;
      }
    });

    const revokeForm = revokeModalEl.querySelector('form');
    if (revokeForm) {
      revokeForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const passRef = document.getElementById('revokePassRef').value;
        const reasonText = document.getElementById('revokeReason');
        const reason = reasonText.value.trim();
        if (!reason) {
          reasonText.focus();
          reasonText.classList.add('is-invalid');
          return;
        }
        reasonText.classList.remove('is-invalid');

        const submitBtn = revokeForm.querySelector('button[type="submit"]');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Revoking…';

        try {
          const res = await window.apiFetch('passes.php', {
            action: 'revoke',
            ref: passRef,
            reason: reason
          }, 'POST');

          if (res.success) {
            const modalInstance = bootstrap.Modal.getInstance(revokeModalEl);
            if (modalInstance) modalInstance.hide();
            window.toast(res.message || 'Pass revoked', 'Revoked');

            // Update row in table
            const row = document.querySelector(`tr[data-pass-row="${passRef}"]`);
            if (row) {
              const statusCell = row.querySelector('.status-cell');
              if (statusCell) {
                statusCell.innerHTML = '<span class="status-badge status-bad"><i class="bi bi-shield-x"></i>Revoked</span>';
              }
              const actionsDiv = row.querySelector('td.text-end .d-inline-flex');
              if (actionsDiv) {
                actionsDiv.querySelectorAll('.row-print-btn, [data-bs-target="#revokeModal"]').forEach(b => b.remove());
              }
              try {
                const showData = JSON.parse(row.dataset.showPass || '{}');
                showData.status = 'Revoked';
                row.dataset.showPass = JSON.stringify(showData);
              } catch(e) {}
            }

            if (currentPass && currentPass.id === passRef) {
              currentPass.status = 'Revoked';
              updateActionButtons();
            }
          } else {
            window.toast(res.message || 'Failed to revoke pass', 'Error');
          }
        } catch (err) {
          window.toast(err.message, 'Error');
        } finally {
          submitBtn.disabled = false;
          submitBtn.innerHTML = 'Revoke pass';
        }
      });
    }
  }
});
</script>
JS;
require_once __DIR__ . '/../../includes/footerscript.php'; ?>

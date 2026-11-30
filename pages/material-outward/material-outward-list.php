<?php
$pageTitle = 'Material outward'; $activeNav = 'outward';
$needsItems = true;
require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
page_header('Material outward', 'Tools, assets, finished goods, scrap and repair items leaving site. Release needs the configured approvals.', export_btns() . action_btn('New outward pass', 'plus-lg', 'outModal'));
?>
<div class="row g-3 mb-3"><?php stat_tile('Released today', 0, 'box-arrow-up'); stat_tile('Awaiting approval', 0, 'hourglass-split', '', 'warn'); stat_tile('Returnable out', 0, 'arrow-return-left'); stat_tile('Overdue', 0, 'clock-history', '', 'alert'); ?></div>
<div class="panel">
  <div class="table-tools">
    <div class="search-box"><i class="bi bi-search"></i><input type="search" class="form-control" placeholder="Search pass, destination or item" data-filter-table="outTable"></div>
    <select class="form-select w-auto" data-filter-col="4" data-filter-match="exact" data-filter-table="outTable" aria-label="Kind"><option value="">All pass kinds</option><option>Returnable</option><option>Non-returnable</option></select>
  </div>
  <div class="table-responsive"><table class="table table-hover" id="outTable">
    <thead><tr><th>Pass</th><th>Requested by</th><th>Destination</th><th>Items</th><th>Kind</th><th>Return due</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody>
    <tr id="outwardLoading"><td colspan="8" class="text-center text-muted py-4">Loading material outward passes…</td></tr>
    </tbody></table></div>
</div>
<?php
modal_open('outModal', 'New outward gate pass', 'modal-xl', 'Submit', 'Outward pass submitted for approval');
?>
<div class="row g-3">
  <div class="col-md-4"><label class="form-label req">Material type</label><select class="form-select" name="material_type" required><option value="">Select</option><option>Tools</option><option>Machinery</option><option>Company asset</option><option>Finished goods</option><option>Scrap</option><option>Samples</option><option>Repair item</option></select></div>
  <div class="col-md-4"><label class="form-label req">Department</label><select class="form-select" name="department" required><option value="">Select</option><option>Maintenance</option><option>Production</option><option>Quality</option><option>Stores</option></select></div>
  <div class="col-md-4"><label class="form-label req">Destination</label><input class="form-control" name="destination" required></div>
  <div class="col-md-8"><label class="form-label req">Reason</label><input class="form-control" name="reason" required></div>
  <div class="col-md-4"><label class="form-label">Challan / work order no.</label><input class="form-control" name="linked_order_ref"></div>
  <div class="col-md-4"><label class="form-label req">Pass kind</label><select class="form-select" id="kindSel" name="kind" required><option>Returnable</option><option>Non-returnable</option></select></div>
  <div class="col-md-4" id="dueWrap"><label class="form-label req">Expected return date</label><input type="date" class="form-control" id="dueInp" name="expected_return_date" required></div>
  <div class="col-md-4" id="ownerWrap"><label class="form-label req">Responsible person</label><input class="form-control" id="ownerInp" name="return_owner" required></div>
  <!-- <div class="col-md-4"><label class="form-label">Expected vehicle / transporter</label><input class="form-control" name="vehicle_number" placeholder="Vehicle no. or transporter"></div> -->
  <div class="col-12"><label class="form-label">Documents</label><input type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple class="form-control"></div>
</div>
<?php $itemsId = 'outItems'; include __DIR__ . '/../../includes/form-items.php'; ?>
<div class="small text-secondary">Approval route: Department → Stores → Finance (3 levels). Material cannot be released before all are complete.</div>
<?php modal_close('Submit for approval');
modal_open('releaseModal', 'Release at gate', 'modal-lg', 'Confirm release', 'Release recorded');
?>
<input type="hidden" id="releaseMovementId">
<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Item</th><th>Approved</th><th>Actually released</th></tr></thead><tbody id="releaseItems"><tr><td colspan="3" class="text-muted">Choose a pass to load approved quantities.</td></tr></tbody></table></div>
<div class="row g-3">
  <div class="col-md-6"><label class="form-label req">Gate</label><select class="form-select" id="releaseGate" required><option value="">Select gate</option></select></div>
  <div class="col-md-6"><label class="form-label req">Vehicle number</label><input class="form-control" id="releaseVehicle" required placeholder="e.g. MH12AB1234"></div>
  <div class="col-md-6"><label class="form-label" for="releaseDriver">Driver name</label><input class="form-control" id="releaseDriver" placeholder="Driver full name"></div>
  <div class="col-md-6"><label class="form-label" for="releaseDriverPhone">Driver phone</label><input class="form-control" id="releaseDriverPhone" placeholder="Mobile number"></div>
  <div class="col-12"><label class="form-label">Remarks</label><input class="form-control" id="releaseReason" placeholder="Optional release remarks"></div>
</div>
<?php $canReleaseOverride = can('outward', 'create') && in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin'], true); ?>
<?php if ($canReleaseOverride): ?><div class="form-check form-switch mt-3"><input class="form-check-input" type="checkbox" id="releaseOverride"><label class="form-check-label" for="releaseOverride">Audited approval override</label></div><div class="mt-2" id="releaseOverrideReasonWrap" hidden><label class="form-label req" for="releaseOverrideReason">Override reason</label><textarea class="form-control" id="releaseOverrideReason" rows="2"></textarea></div><?php endif; ?>
<?php modal_close('Confirm release');
require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const apiUrl = <?= json_encode(url('api/index.php')) ?>;
  const listBody = document.querySelector('#outTable tbody');
  const statValues = document.querySelectorAll('.stat-card .stat-value');
  const outForm = document.querySelector('#outModal form');
  const releaseForm = document.querySelector('#releaseModal form');
  const releaseModal = document.getElementById('releaseModal');
  const releaseGate = document.getElementById('releaseGate');
  const releaseItems = document.getElementById('releaseItems');
  const kindSel = document.getElementById('kindSel');
  const dueWrap = document.getElementById('dueWrap');
  const ownerWrap = document.getElementById('ownerWrap');
  const dueInp = document.getElementById('dueInp');
  const ownerInp = document.getElementById('ownerInp');
  const baseAddUrl = <?= json_encode(page_url('material-outward', 'add')) ?>;
  const canCancel = <?= can('outward', 'cancel') ? 'true' : 'false' ?>;
  const canRevoke = <?= (can('outward', 'cancel') && in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) ? 'true' : 'false' ?>;
  const canEdit = <?= can('outward', 'edit') ? 'true' : 'false' ?>;
  const canOverride = <?= $canReleaseOverride ? 'true' : 'false' ?>;
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;' }[c]));

  async function api(action, payload = {}, multipart = false) {
    const options = { method: 'POST', credentials: 'same-origin' };
    if (multipart) { payload.set('resource', 'material_outward'); payload.set('action', action); options.body = payload; }
    else { options.headers = { 'Content-Type': 'application/json' }; options.body = JSON.stringify({ resource: 'material_outward', action, ...payload }); }
    const response = await fetch(apiUrl, options);
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || 'Material outward request failed.');
    return result;
  }

  async function loadList() {
    listBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">Loading material outward passes…</td></tr>';
    try {
      const result = await api('list');
      const rows = result.data || [], stats = result.stats || {};
      [stats.released_today, stats.awaiting_approval, stats.returnable_out, stats.overdue].forEach((value, i) => { if (statValues[i]) statValues[i].textContent = Number(value || 0).toLocaleString(); });
      listBody.innerHTML = rows.length ? rows.map(row => {
        const id = Number(row.id), view = `${baseAddUrl}?id=${encodeURIComponent(row.pass_code)}&mode=view`, edit = `${baseAddUrl}?id=${encodeURIComponent(row.pass_code)}&mode=edit`;
        const printUrl = `outward-pass-pdf.php?pass=${encodeURIComponent(row.pass_code)}`;
        const actions = [`<a class="btn-action-icon view" href="${view}" title="View details"><i class="bi bi-eye"></i></a>`];
        if (['Approved', 'Released'].includes(row.status)) actions.push(`<button type="button" class="btn-action-icon" onclick="return openMaterialPdf('${printUrl}', 'print', ${row.print_count || 0});" title="Print pass"><i class="bi bi-printer"></i></button>`);
        if (canEdit && row.status === 'Pending approval') actions.push(`<a class="btn-action-icon edit" href="${edit}" title="Edit pass"><i class="bi bi-pencil"></i></a>`);
        if (row.status === 'Approved' || (canOverride && !['Released','Cancelled'].includes(row.status))) actions.push(`<button type="button" class="btn-action-icon text-success" data-release-id="${id}" title="Release at gate"><i class="bi bi-box-arrow-up"></i></button>`);
        if (canRevoke && row.pass_status === 'Active') actions.push(`<button type="button" class="btn-action-icon text-warning" data-revoke-id="${id}" data-ref="${esc(row.pass_code)}" title="Revoke pass"><i class="bi bi-slash-circle"></i></button>`);
        if (canCancel && !['Released','Cancelled'].includes(row.status)) actions.push(`<button type="button" class="btn-action-icon text-danger" data-cancel-id="${id}" data-ref="${esc(row.pass_code)}" title="Cancel pass"><i class="bi bi-x-circle"></i></button>`);
        return `<tr><td class="ref mono">${esc(row.pass_code)}</td><td>${esc(row.requester || '—')}</td><td>${esc(row.destination || '—')}</td><td>${esc(row.items || '—')}</td><td>${esc(row.kind)}</td><td>${esc(row.expected_return_display || '—')}</td><td><span class="status-badge">${esc(row.status)}</span></td><td class="text-end text-nowrap">${actions.join(' ')}</td></tr>`;
      }).join('') : '<tr><td colspan="8" class="text-center text-muted py-4">No material outward passes found.</td></tr>';
    } catch (error) { listBody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">${esc(error.message)}</td></tr>`; }
  }

  function readFormItems() {
    return Array.from(document.querySelectorAll('#outItems tbody tr')).map(row => {
      const cells = row.querySelectorAll('td');
      return { item_description: cells[0].querySelector('input').value.trim(), quantity: cells[1].querySelector('input').value, unit: cells[2].querySelector('select').value, serial_number: cells[3].querySelector('input').value.trim(), item_condition: cells[4].querySelector('select').value };
    }).filter(item => item.item_description);
  }

  document.addEventListener('click', async event => {
    const releaseButton = event.target.closest('[data-release-id]');
    if (releaseButton) {
      try {
        const result = await api('get', { id: Number(releaseButton.dataset.releaseId) }), data = result.data;
        document.getElementById('releaseMovementId').value = data.movement.id;
        releaseItems.innerHTML = data.items.map(item => `<tr><td>${esc(item.item_description)}</td><td>${esc(item.quantity)} ${esc(item.unit)}</td><td><input class="form-control form-control-sm" type="number" min="0" max="${esc(item.quantity)}" step="0.01" value="${esc(item.quantity)}" data-release-item="${Number(item.id)}" required></td></tr>`).join('');
        
        const materialGates = (data.gates || []).filter(g => ['material', 'mixed'].includes(g.gate_type));
        const submitBtn = releaseForm.querySelector('button[type="submit"]');
        if (!materialGates.length) {
          releaseGate.innerHTML = '<option value="">No material gate configured. Ask an administrator to add one.</option>';
          releaseGate.disabled = true;
          if (submitBtn) submitBtn.disabled = true;
          if (window.toast) window.toast('No material gate configured. Ask an administrator to add one.', 'error');
        } else {
          releaseGate.disabled = false;
          if (submitBtn) submitBtn.disabled = false;
          releaseGate.innerHTML = '<option value="">Select gate</option>' + materialGates.map(gate => `<option value="${Number(gate.id)}">${esc(gate.gate_name)}</option>`).join('');
        }

        document.getElementById('releaseVehicle').value = data.movement.vehicle_number || '';
        document.getElementById('releaseDriver').value = data.movement.driver_name || '';
        document.getElementById('releaseDriverPhone').value = data.movement.driver_phone || '';
        document.getElementById('releaseReason').value = '';
        const override = document.getElementById('releaseOverride');
        if (override) { override.checked = false; document.getElementById('releaseOverrideReason').value = ''; document.getElementById('releaseOverrideReasonWrap').hidden = true; }
        bootstrap.Modal.getOrCreateInstance(releaseModal).show(releaseButton);
      } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
      return;
    }
    const cancelButton = event.target.closest('[data-cancel-id]');
    if (cancelButton) {
      const reason = prompt(`Reason for cancelling ${cancelButton.dataset.ref}:`);
      if (!reason?.trim()) return;
      try { const result = await api('cancel', { id: Number(cancelButton.dataset.cancelId), reason: reason.trim() }); if (window.toast) window.toast(result.message); await loadList(); }
      catch (error) { if (window.toast) window.toast(error.message, 'error'); }
      return;
    }
    const revokeButton = event.target.closest('[data-revoke-id]');
    if (revokeButton) {
      const reason = prompt(`Reason for revoking ${revokeButton.dataset.ref}:`);
      if (!reason?.trim()) return;
      try {
        const result = await api('revoke', { id: Number(revokeButton.dataset.revokeId), reason: reason.trim() });
        if (window.toast) window.toast(result.message);
        await loadList();
      } catch (error) {
        if (window.toast) window.toast(error.message, 'error'); else alert(error.message);
      }
      return;
    }
  });

  kindSel.addEventListener('change', () => { const returnable = kindSel.value === 'Returnable'; dueWrap.hidden = ownerWrap.hidden = !returnable; dueInp.required = ownerInp.required = returnable; });
  kindSel.dispatchEvent(new Event('change'));
  const overrideToggle = document.getElementById('releaseOverride');
  if (overrideToggle) overrideToggle.addEventListener('change', () => { document.getElementById('releaseOverrideReasonWrap').hidden = !overrideToggle.checked; });
  if (outForm) outForm.addEventListener('submit', async event => {
    event.preventDefault(); if (!outForm.reportValidity()) return;
    const formData = new FormData(outForm); formData.set('items', JSON.stringify(readFormItems()));
    try { const result = await api('create', formData, true); bootstrap.Modal.getInstance(document.getElementById('outModal'))?.hide(); if (window.toast) window.toast(result.message); outForm.reset(); kindSel.dispatchEvent(new Event('change')); await loadList(); }
    catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
  });
  if (releaseForm) releaseForm.addEventListener('submit', async event => {
    event.preventDefault(); if (!releaseForm.reportValidity()) return;
    const gateId = Number(releaseGate.value);
    if (!gateId) {
      return window.toast ? window.toast('Please select an active material gate.', 'error') : alert('Please select an active material gate.');
    }
    const override = Boolean(document.getElementById('releaseOverride')?.checked);
    const reason = override ? document.getElementById('releaseOverrideReason').value.trim() : document.getElementById('releaseReason').value.trim();
    if (override && !reason) return window.toast ? window.toast('An override reason is required.', 'error') : alert('An override reason is required.');
    const items = Array.from(document.querySelectorAll('[data-release-item]')).map(input => ({ material_item_id: Number(input.dataset.releaseItem), quantity: input.value }));
    try {
      const result = await api('release', {
        id: Number(document.getElementById('releaseMovementId').value),
        gate_id: gateId,
        vehicle_number: document.getElementById('releaseVehicle').value.trim(),
        driver_name: document.getElementById('releaseDriver').value.trim(),
        driver_phone: document.getElementById('releaseDriverPhone').value.trim(),
        reason,
        override: override ? 1 : 0,
        items
      });
      bootstrap.Modal.getInstance(releaseModal)?.hide();
      if (window.toast) window.toast(result.message);
      await loadList();
    } catch (error) {
      if (window.toast) window.toast(error.message, 'error'); else alert(error.message);
    }
  });
  loadList();
});
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php'; ?>

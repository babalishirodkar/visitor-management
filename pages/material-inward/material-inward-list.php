<?php
$pageTitle = 'Material inward';
$activeNav = 'inward';
$needsItems = true;
require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
page_header('Material inward', 'Supplier deliveries, customer returns, repair items and samples coming into site.', export_btns() . action_btn('New inward pass', 'plus-lg', 'inModal'));
?>
<div class="row g-3 mb-3"><?php stat_tile('Received today', 0, 'box-arrow-down-in');
                          stat_tile('Awaiting approval', 0, 'hourglass-split', '', 'warn');
                          stat_tile('Receipt exceptions', 0, 'exclamation-diamond', 'this week', 'alert');
                          stat_tile('Awaiting receipt', 0, 'truck'); ?></div>
<div class="panel">
  <?php table_tools('inTable', 'Search pass, supplier or PO'); ?>
  <div class="table-responsive">
    <table class="table table-hover" id="inTable">
      <thead>
        <tr>
          <th>Pass</th>
          <th>Supplier</th>
          <th>PO / challan</th>
          <th>Items</th>
          <th>Vehicle</th>
          <th>Receiving dept</th>
          <th>Received</th>
          <th>Status</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td colspan="9" class="text-center text-muted py-4">Loading inward passes…</td>
        </tr>
      </tbody>
    </table>
  </div>
</div>
<?php modal_open('inModal', 'New inward gate pass', 'modal-xl', 'Create', 'Inward pass created'); ?>
<div class="row g-3">
  <div class="col-md-4"><label class="form-label req">Type</label><select class="form-select" name="purpose" required>
      <option>Supplier delivery</option>
      <option>Customer return</option>
      <option>Repair item</option>
      <option>Sample</option>
      <option>Tools / equipment</option>
    </select></div>
  <div class="col-md-4"><label class="form-label req">Supplier</label><input class="form-control" name="supplier" required></div>
  <div class="col-md-4"><label class="form-label">PO / reference</label><input class="form-control" name="po_reference"></div>
  <div class="col-md-4"><label class="form-label">Invoice / challan no.</label><input class="form-control" name="invoice_challan"></div>
  <div class="col-md-4"><label class="form-label">Vehicle number</label><input class="form-control" name="vehicle_number"></div>
  <div class="col-md-4"><label class="form-label">Driver name</label><input class="form-control" name="driver_name"></div>
  <div class="col-md-4"><label class="form-label req">Receiving department</label><select class="form-select" id="inDepartment" name="dept_id" required>
      <option value="">Select</option>
    </select></div>
  <div class="col-md-4"><label class="form-label req">Recipient</label><select class="form-select" id="inRecipient" name="recipient_user_id" required>
      <option value="">Select</option>
    </select></div>
  <div class="col-md-4"><label class="form-label">Supporting documents</label><input type="file" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple class="form-control">
    <div class="form-text">PDF, JPG, PNG; max 10 MB each</div>
  </div>
</div>
<?php $itemsId = 'inItems';
include __DIR__ . '/../../includes/form-items.php';
modal_close('Create pass');
modal_open('recvModal', 'Record received quantities', 'modal-lg', 'Confirm receipt', 'Receipt recorded and inward pass generated'); ?>
<input type="hidden" id="receiveMovementId">
<div class="table-responsive">
  <table class="table table-sm align-middle">
    <thead>
      <tr>
        <th>Item</th>
        <th>Ordered</th>
        <th>Already received</th>
        <th>Balance</th>
        <th>Receive now</th>
        <th>Damaged</th>
        <th>Rejected</th>
      </tr>
    </thead>
    <tbody id="receiveItems">
      <tr>
        <td colspan="7" class="text-muted">Choose a pass to load items.</td>
      </tr>
    </tbody>
  </table>
</div>
<div class="small text-secondary mb-2" id="receiptExcessHelp" hidden>Quantity above the balance will be recorded as excess; remarks required</div>
<div class="row g-3 mb-3">
  <div class="col-md-4"><label class="form-label" for="receiveGate">Gate</label><select class="form-select" id="receiveGate"><option value="">Select gate</option></select></div>
  <div class="col-md-4"><label class="form-label" for="receiveVehicle">Vehicle number</label><input class="form-control" id="receiveVehicle" autocomplete="off"></div>
  <div class="col-md-4"><label class="form-label" for="receiveDriver">Driver name</label><input class="form-control" id="receiveDriver"></div>
</div>
<input type="hidden" id="ackRecipientUserId">
<div id="ackRecipientDisplay" class="mb-2"></div>
<div id="ackRecipientLegacyWrap"><label class="form-label req" for="ackRecipient">Recipient name</label><input class="form-control" id="ackRecipient" required></div><label class="form-label mt-2" for="receiptRemarks">Remarks</label><textarea class="form-control" id="receiptRemarks" rows="2"></textarea>
<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="ackRecv" required><label class="form-check-label" for="ackRecv">Receiving department has acknowledged the delivery.</label></div>
<div class="small text-secondary mt-2">GRN posting to ERP is outside this system.</div>
<?php modal_close('Confirm receipt');
require_once __DIR__ . '/../../includes/footer.php'; ?>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    const apiUrl = <?= json_encode(url('api/index.php')) ?>,
      body = document.querySelector('#inTable tbody'),
      values = document.querySelectorAll('.stat-card .stat-value'),
      form = document.querySelector('#inModal form');
    const canEdit = <?= can('inward', 'edit') ? 'true' : 'false' ?>,
      canCancel = <?= can('inward', 'cancel') ? 'true' : 'false' ?>,
      canRevoke = <?= (can('inward', 'cancel') && in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true)) ? 'true' : 'false' ?>,
      canReceive = <?= can('inward', 'create') ? 'true' : 'false' ?>,
      canCloseShort = <?= can('inward', 'edit') && in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true) ? 'true' : 'false' ?>,
      addUrl = <?= json_encode(page_url('material-inward', 'add')) ?>,
      inwardPdfUrl = <?= json_encode(url('pages/material-inward/inward-pass-pdf.php')) ?>;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#039;'
    } [c]));
    async function api(action, payload = {}, multipart = false) {
      const options = {
        method: 'POST',
        credentials: 'same-origin'
      };
      if (multipart) {
        payload.set('resource', 'material_inward');
        payload.set('action', action);
        options.body = payload
      } else {
        options.headers = {
          'Content-Type': 'application/json'
        };
        options.body = JSON.stringify({
          resource: 'material_inward',
          action,
          ...payload
        })
      }
      const r = await fetch(apiUrl, options),
        j = await r.json();
      if (!r.ok || !j.success) throw new Error(j.message || 'Request failed');
      return j;
    }
    async function loadOptions() {
      try {
        const data = (await api('options')).data;
        document.getElementById('inDepartment').innerHTML = '<option value="">Select</option>' + (data.departments || []).map(d => `<option value="${Number(d.id)}">${esc(d.dept_name)}</option>`).join('');
        document.getElementById('inRecipient').innerHTML = '<option value="">Select</option>' + (data.users || []).map(u => `<option value="${Number(u.id)}">${esc(u.name)}${u.designation?` — ${esc(u.designation)}`:''}</option>`).join('')
        const materialGates = (data.gates || []).filter(g => ['material', 'mixed'].includes(g.gate_type));
        const recvGateEl = document.getElementById('receiveGate');
        if (!materialGates.length) {
          recvGateEl.innerHTML = '<option value="">No material gate configured</option>';
          recvGateEl.disabled = true;
        } else {
          recvGateEl.disabled = false;
          recvGateEl.innerHTML = '<option value="">Select gate</option>' + materialGates.map(g => `<option value="${Number(g.id)}">${esc(g.gate_name)}</option>`).join('');
        }
      } catch (e) {
        window.toast?.(e.message, 'error')
      }
    }
    async function load() {
      try {
        const j = await api('list'),
          s = j.stats || {};
        [s.received_today, s.awaiting_approval, s.exceptions, s.awaiting_receipt].forEach((n, i) => {
          if (values[i]) values[i].textContent = Number(n || 0).toLocaleString()
        });
        const receivedStatuses = ['Partially received', 'Received', 'Received – shortage', 'Received – damage', 'Received – rejected', 'Received – excess'];
        body.innerHTML = (j.data || []).length ? j.data.map(m => {
          const a = [`<a class="btn-action-icon view" href="${addUrl}?id=${encodeURIComponent(m.pass_code)}&mode=view" title="View"><i class="bi bi-eye"></i></a>`];
          if (canEdit && m.status === 'Pending approval') a.push(`<a class="btn-action-icon edit" href="${addUrl}?id=${encodeURIComponent(m.pass_code)}&mode=edit" title="Edit"><i class="bi bi-pencil"></i></a>`);
          if (['Approved', 'Partially received'].includes(m.status) || String(m.status).startsWith('Received')) {
            if (!['Revoked', 'Cancelled'].includes(m.pass_status)) {
              a.push(`<button type="button" class="btn-action-icon view" onclick="return openMaterialPdf('${inwardPdfUrl}?pass=${encodeURIComponent(m.pass_code)}', 'print', ${Number(m.print_count||0)});" title="Print pass" data-print-pass="${esc(m.pass_code)}" data-print-count="${Number(m.print_count||0)}"><i class="bi bi-printer"></i></button>`);
            }
          }
          if (canReceive && ['Approved', 'Partially received'].includes(m.status) && m.pass_status === 'Active') a.push(`<button class="btn-action-icon text-success" data-receive="${m.id}" data-pass-code="${esc(m.pass_code)}" title="Record receipt"><i class="bi bi-box-arrow-in-down"></i></button>`);
          if (canCloseShort && m.status === 'Partially received') a.push(`<button class="btn-action-icon text-warning" data-close-short="${m.id}" data-ref="${esc(m.pass_code)}" title="Close with shortage"><i class="bi bi-exclamation-triangle"></i></button>`);
          if (canRevoke && m.pass_status === 'Active') a.push(`<button class="btn-action-icon text-warning" data-revoke="${m.id}" data-ref="${esc(m.pass_code)}" title="Revoke pass"><i class="bi bi-slash-circle"></i></button>`);
          if (canCancel && !receivedStatuses.includes(m.status) && m.status !== 'Cancelled') a.push(`<button class="btn-action-icon text-danger" data-cancel="${m.id}" data-ref="${esc(m.pass_code)}" title="Cancel"><i class="bi bi-x-circle"></i></button>`);
          const badgeClass = m.status === 'Partially received' || m.status === 'Pending approval' ? 'status-warn' : m.status === 'Received' ? 'status-ok' : ['Received – shortage', 'Received – damage', 'Received – rejected', 'Received – excess'].includes(m.status) ? 'status-bad' : 'status-neutral';
          const passBadgeCls = m.pass_status === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : (m.pass_status === 'Used' ? 'bg-secondary-subtle text-secondary' : (['Revoked', 'Cancelled', 'Expired'].includes(m.pass_status) ? 'bg-danger-subtle text-danger' : 'bg-light text-muted'));
          const passStatusBadge = m.pass_status ? `<span class="badge ${passBadgeCls} ms-1">${esc(m.pass_status)}</span>` : '';
          return `<tr><td class="ref mono">${esc(m.pass_code)}</td><td>${esc(m.supplier)}</td><td>${esc(m.linked_order_ref||m.reference_doc||'—')}</td><td>${esc(m.items||'—')}</td><td class="mono">${esc(m.vehicle_number||'—')}</td><td>${esc(m.dept_name||'—')}</td><td>${esc(m.received_display||'—')}</td><td><span class="status-badge ${badgeClass}">${esc(m.status)}</span>${passStatusBadge}</td><td class="text-end text-nowrap">${a.join(' ')}</td></tr>`
        }).join('') : '<tr><td colspan="9" class="text-center text-muted py-4">No inward passes found.</td></tr>'
      } catch (e) {
        body.innerHTML = `<tr><td colspan="9" class="text-center text-danger">${esc(e.message)}</td></tr>`
      }
    }

    function readItems() {
      return Array.from(document.querySelectorAll('#inItems tbody tr')).map(r => {
        const c = r.querySelectorAll('td');
        return {
          item_description: c[0].querySelector('input').value.trim(),
          quantity: c[1].querySelector('input').value,
          unit: c[2].querySelector('select').value,
          serial_number: c[3].querySelector('input').value.trim(),
          item_condition: c[4].querySelector('select').value
        }
      }).filter(i => i.item_description)
    }
    form?.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.reportValidity()) return;
      const d = new FormData(form);
      d.set('items', JSON.stringify(readItems()));
      try {
        const j = await api('create', d, true);
        bootstrap.Modal.getInstance(document.getElementById('inModal'))?.hide();
        window.toast?.(j.message);
        form.reset();
        await load()
      } catch (x) {
        window.toast ? window.toast(x.message, 'error') : alert(x.message)
      }
    });
    document.addEventListener('click', async e => {
      const b = e.target.closest('[data-receive]');
      if (b) {
        try {
          const d = (await api('get', {
            id: +b.dataset.receive
          })).data;
          document.getElementById('receiveMovementId').value = d.movement.id;
          document.getElementById('ackRecipientUserId').value = d.movement.recipient_user_id || '';
          document.getElementById('ackRecipientDisplay').textContent = d.movement.recipient_user_id ? 'Recipient: ' + (d.movement.recipient_display || d.movement.recipient_name) : '';
          document.getElementById('ackRecipientLegacyWrap').hidden = Boolean(d.movement.recipient_user_id);
          document.getElementById('ackRecipient').required = !d.movement.recipient_user_id;
          document.getElementById('ackRecipient').value = d.movement.recipient_user_id ? '' : (d.movement.recipient_name || '');
          const receiveGate = document.getElementById('receiveGate'), receiveVehicle = document.getElementById('receiveVehicle');
          receiveGate.value = d.movement.gate_id || '';
          receiveVehicle.value = d.movement.vehicle_number || '';
          document.getElementById('receiveDriver').value = d.movement.driver_name || '';
          receiveGate.required = receiveVehicle.value.trim() !== '';
          receiveVehicle.oninput = () => { receiveGate.required = receiveVehicle.value.trim() !== ''; };
          document.getElementById('receiptRemarks').value = '';
          const rows = d.items.map(i => {
            const balance = Math.max(0, Number(i.quantity) - Number(i.received_quantity || 0));
            return `<tr><td>${esc(i.item_description)}</td><td>${esc(i.quantity)} ${esc(i.unit)}</td><td>${esc(i.received_quantity||0)} ${esc(i.unit)}</td><td>${esc(balance)} ${esc(i.unit)}</td><td><input type="number" min="0" step="0.01" value="${esc(balance)}" class="form-control form-control-sm" data-rec="${i.id}" data-balance="${balance}" required></td><td><input type="number" min="0" step="0.01" value="0" class="form-control form-control-sm" data-dmg="${i.id}"></td><td><input type="number" min="0" step="0.01" value="0" class="form-control form-control-sm" data-rej="${i.id}"></td></tr>`
          }).join('');
          document.getElementById('receiveItems').innerHTML = rows;
          const remarks = document.getElementById('receiptRemarks'),
            help = document.getElementById('receiptExcessHelp');
          const updateRemarkRequirement = () => {
            const inputs = Array.from(document.querySelectorAll('[data-rec]'));
            const excess = inputs.some(x => Number(x.value) > Number(x.dataset.balance));
            const exception = excess || inputs.some(x => Number(document.querySelector(`[data-dmg="${x.dataset.rec}"]`).value) > 0 || Number(document.querySelector(`[data-rej="${x.dataset.rec}"]`).value) > 0);
            help.hidden = !excess;
            remarks.required = exception;
            remarks.previousElementSibling.classList.toggle('req', exception)
          };
          document.querySelectorAll('[data-rec],[data-dmg],[data-rej]').forEach(x => x.addEventListener('input', updateRemarkRequirement));
          updateRemarkRequirement();
          bootstrap.Modal.getOrCreateInstance(document.getElementById('recvModal')).show(b)
        } catch (x) {
          window.toast?.(x.message, 'error')
        }
        return
      }
      const close = e.target.closest('[data-close-short]');
      if (close) {
        const reason = prompt(`Reason for closing ${close.dataset.ref} with shortage:`);
        if (!reason?.trim()) return;
        try {
          window.toast?.((await api('close_short', {
            id: +close.dataset.closeShort,
            reason
          })).message);
          await load()
        } catch (x) {
          window.toast?.(x.message, 'error')
        }
        return
      }
      const c = e.target.closest('[data-cancel]');
      if (c) {
        const reason = prompt(`Reason for cancelling ${c.dataset.ref}:`);
        if (!reason?.trim()) return;
        try {
          window.toast?.((await api('cancel', {
            id: +c.dataset.cancel,
            reason
          })).message);
          await load()
        } catch (x) {
          window.toast?.(x.message, 'error')
        }
        return;
      }
      const rev = e.target.closest('[data-revoke]');
      if (rev) {
        const reason = prompt(`Reason for revoking ${rev.dataset.ref}:`);
        if (!reason?.trim()) return;
        try {
          const j = await api('revoke', {
            id: +rev.dataset.revoke,
            reason: reason.trim()
          });
          window.toast?.(j.message);
          await load()
        } catch (x) {
          window.toast?.(x.message, 'error')
        }
        return;
      }
      const printBtn = e.target.closest('[data-print-pass]');
      if (printBtn) {
        const printCount = Number(printBtn.dataset.printCount || 0);
        if (printCount >= 1) {
          e.preventDefault();
          const reason = prompt(`This pass has already been printed ${printCount} time(s). Enter a reprint reason:`);
          if (!reason?.trim()) return;
          const pass = printBtn.dataset.printPass;
          window.open(`${inwardPdfUrl}?pass=${encodeURIComponent(pass)}&mode=print&reason=${encodeURIComponent(reason.trim())}`, '_blank');
          setTimeout(() => load(), 1000);
        }
      }
    });
    const recvForm = document.querySelector('#recvModal form');
    recvForm?.addEventListener('submit', async e => {
      e.preventDefault();
      if (!recvForm.reportValidity()) return;
      const items = Array.from(document.querySelectorAll('[data-rec]')).map(x => ({
        material_item_id: +x.dataset.rec,
        received_quantity: x.value,
        damaged_quantity: document.querySelector(`[data-dmg="${x.dataset.rec}"]`).value,
        rejected_quantity: document.querySelector(`[data-rej="${x.dataset.rec}"]`).value
      }));
      try {
        const j = await api('receive', {
          id: +document.getElementById('receiveMovementId').value,
          acknowledged: document.getElementById('ackRecv').checked,
          acknowledged_user_id: +document.getElementById('ackRecipientUserId').value || null,
          acknowledged_name: document.getElementById('ackRecipient').value,
          gate_id: +document.getElementById('receiveGate').value || null,
          vehicle_number: document.getElementById('receiveVehicle').value.trim(),
          driver_name: document.getElementById('receiveDriver').value.trim(),
          items,
          remarks: document.getElementById('receiptRemarks').value.trim()
        });
        bootstrap.Modal.getInstance(document.getElementById('recvModal'))?.hide();
        window.toast?.(j.message);
        await load()
      } catch (x) {
        window.toast ? window.toast(x.message, 'error') : alert(x.message)
      }
    });
    Promise.all([loadOptions(), load()]).then(() => {
      const deepLink = new URLSearchParams(window.location.search).get('receive');
      if (!canReceive || !deepLink) return;
      const button = Array.from(document.querySelectorAll('[data-receive]')).find(x => x.dataset.passCode?.toUpperCase() === deepLink.trim().toUpperCase());
      button?.click();
    });
  });
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php'; ?>

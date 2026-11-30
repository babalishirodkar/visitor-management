<?php
$pageTitle = 'Returnable items'; $activeNav = 'returns';
require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
page_header('Returnable items', 'Issued, returned and outstanding quantities for returnable passes.', export_btns());
?>
<div class="row g-3 mb-3"><?php stat_tile('Open returnables', 0, 'box-seam'); stat_tile('Due this week', 0, 'calendar-week', '', 'warn'); stat_tile('Overdue', 0, 'clock-history', '', 'alert'); stat_tile('Closed this month', 0, 'check2-circle', '', 'good'); ?></div>
<div class="panel">
  <div class="table-tools">
    <div class="search-box"><i class="bi bi-search"></i><input type="search" class="form-control" placeholder="Search pass or item" data-filter-table="retTable"></div>
    <select class="form-select w-auto" id="returnStateFilter" aria-label="State"><option value="">All states</option><option>Open</option><option>Partial</option><option>Overdue</option><option>Closed</option><option value="due_this_week">Due this week</option></select>
  </div>
  <div class="table-responsive"><table class="table table-hover" id="retTable">
    <thead><tr><th>Pass</th><th>Item</th><th style="min-width:200px">Returned</th><th>Outstanding</th><th>Responsible</th><th>Due</th><th>State</th><th class="text-end">Actions</th></tr></thead><tbody>
    <tr><td colspan="8" class="text-center text-muted py-4">Loading returnsâ€¦</td></tr>
    </tbody></table></div>
</div>
<?php
modal_open('retModal', 'Record return', 'modal-md', 'Save', 'Return recorded');
?>
<div class="mb-2"><b id="retTitle"></b><div class="small text-secondary">Outstanding: <span id="retOut"></span></div></div>
<input type="hidden" id="retId">
<div class="row g-3"><div class="col-6" id="retQtyWrap"><label class="form-label req">Quantity returned</label><input type="number" min="0.01" step="0.01" class="form-control" required id="retQty"></div>
<div class="col-6" id="retConditionWrap"><label class="form-label req">Condition</label><select class="form-select" id="retCondition" required><option>Good</option><option>Damaged</option><option>Needs repair</option></select></div>
<div class="col-12"><label class="form-label" id="retRemarksLabel">Remarks</label><input class="form-control" id="retRemarks"></div>
<?php $returnActor = get_current_actor(get_db()); $canCloseReturnException = in_array((string)($returnActor['role'] ?? ''), ['super_admin', 'org_admin', 'stores'], true) && can('returns', 'approve'); ?>
<?php if ($canCloseReturnException): ?><div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="closeEx"><label class="form-check-label" for="closeEx">Close with an authorised exception (items will not come back)</label></div></div><?php endif; ?></div>
<?php modal_close('Save return');
modal_open('extModal', 'Extend return date', 'modal-md', 'Extend', 'Return date extended');
?>
<input type="hidden" id="extReturnId"><div class="row g-3"><div class="col-12"><label class="form-label req">New return date</label><input type="date" class="form-control" id="extNewDate" required></div><div class="col-12"><label class="form-label req">Reason</label><textarea class="form-control" id="extReason" rows="2" required></textarea></div></div>
<?php modal_close('Extend date');
require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const apiUrl = <?= json_encode(url('api/index.php')) ?>;
  const tbody = document.querySelector('#retTable tbody');
  const stateFilter = document.getElementById('returnStateFilter');
  const searchInput = document.querySelector('[data-filter-table="retTable"]');
  const statValues = document.querySelectorAll('.stat-card .stat-value');
  const recordForm = document.querySelector('#retModal form');
  const extendForm = document.querySelector('#extModal form');
  const recordModal = document.getElementById('retModal');
  const extendModal = document.getElementById('extModal');
  const canRecord = <?= can('returns', 'create') ? 'true' : 'false' ?>;
  const canExtend = <?= can('returns', 'edit') ? 'true' : 'false' ?>;
  const canException = <?= $canCloseReturnException ? 'true' : 'false' ?>;
  const addUrl = <?= json_encode(page_url('returns', 'add')) ?>;
  let rows = [];
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;' }[c]));

  async function api(action, payload = {}) {
    const response = await fetch(apiUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ resource: 'returns', action, ...payload }) });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || 'Return request failed.');
    return result;
  }

  function renderRows() {
    const term = (searchInput?.value || '').toLowerCase().trim();
    const visible = rows.filter(row => !term || [row.pass_code, row.item_name, row.owner].some(value => String(value || '').toLowerCase().includes(term)));
    tbody.innerHTML = visible.length ? visible.map(row => {
      const id = Number(row.id), remaining = Number(row.outstanding_qty), pct = Number(row.returned_pct) || 0;
      const detail = `${addUrl}?id=${id}&mode=view`;
      const actions = [`<a href="${detail}" class="btn-action-icon view" title="View return"><i class="bi bi-eye"></i></a>`];
      if (canRecord && remaining > 0 && row.state !== 'Closed') actions.push(`<button type="button" class="btn-action-icon text-primary" data-record-return="${id}" title="Record return" data-pass="${esc(row.pass_code)}" data-item="${esc(row.item_name)}" data-out="${remaining}"><i class="bi bi-box-arrow-in-down"></i></button>`);
      if (canExtend && remaining > 0 && row.state !== 'Closed') actions.push(`<button type="button" class="btn-action-icon text-warning" data-extend-return="${id}" data-due="${esc(row.due_date)}" title="Extend due date"><i class="bi bi-calendar-plus"></i></button>`);
      if (canException && remaining > 0 && row.state !== 'Closed') actions.push(`<button type="button" class="btn-action-icon text-danger" data-close-exception="${id}" title="Close by exception" data-pass="${esc(row.pass_code)}" data-item="${esc(row.item_name)}" data-out="${remaining}"><i class="bi bi-exclamation-octagon"></i></button>`);
      return `<tr><td class="ref mono">${esc(row.pass_code)}</td><td>${esc(row.item_name)}</td><td><div class="d-flex justify-content-between small"><span>${esc(row.returned_qty)} of ${esc(row.issued_qty)} ${esc(row.unit)}</span><span>${pct}%</span></div><div class="progress"><div class="progress-bar ${row.state === 'Overdue' ? 'over' : ''}" style="width:${Math.min(100,pct)}%"></div></div></td><td class="fw-semibold">${esc(remaining)} ${esc(row.unit)}</td><td>${esc(row.owner)}</td><td>${esc(row.due_display)}</td><td><span class="status-badge">${esc(row.state)}</span></td><td class="text-end text-nowrap">${actions.join(' ')}</td></tr>`;
    }).join('') : '<tr><td colspan="8" class="text-center text-muted py-4">No return records found.</td></tr>';
  }

  async function loadReturns() {
    tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">Loading returns…</td></tr>';
    const selected = stateFilter.value;
    const params = selected === 'due_this_week' ? { due_this_week: 1 } : (selected ? { state: selected } : {});
    try {
      const result = await api('list', params);
      rows = result.data || [];
      const stats = result.stats || {};
      [stats.open_count, stats.due_this_week, stats.overdue_count, stats.closed_this_month].forEach((value, index) => { if (statValues[index]) statValues[index].textContent = Number(value || 0).toLocaleString(); });
      renderRows();
    } catch (error) { tbody.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">${esc(error.message)}</td></tr>`; }
  }

  function setExceptionMode(enabled) {
    const qtyWrap = document.getElementById('retQtyWrap'), conditionWrap = document.getElementById('retConditionWrap');
    const quantity = document.getElementById('retQty'), condition = document.getElementById('retCondition');
    qtyWrap.hidden = conditionWrap.hidden = enabled;
    quantity.required = condition.required = !enabled;
    document.getElementById('retRemarksLabel').textContent = enabled ? 'Exception reason (required)' : 'Remarks';
    document.getElementById('retRemarks').required = enabled;
  }

  document.addEventListener('click', event => {
    const record = event.target.closest('[data-record-return], [data-close-exception]');
    if (record) {
      const exceptional = record.hasAttribute('data-close-exception');
      document.getElementById('retId').value = record.dataset.recordReturn || record.dataset.closeException;
      document.getElementById('retTitle').textContent = `${record.dataset.pass} · ${record.dataset.item}`;
      document.getElementById('retOut').textContent = `${record.dataset.out} outstanding`;
      const quantity = document.getElementById('retQty'); quantity.max = record.dataset.out; quantity.value = '';
      document.getElementById('retRemarks').value = '';
      document.getElementById('retCondition').value = 'Good';
      const close = document.getElementById('closeEx');
      if (close) close.checked = exceptional;
      setExceptionMode(exceptional);
      bootstrap.Modal.getOrCreateInstance(recordModal).show(record);
      return;
    }
    const extend = event.target.closest('[data-extend-return]');
    if (extend) {
      document.getElementById('extReturnId').value = extend.dataset.extendReturn;
      document.getElementById('extNewDate').value = '';
      document.getElementById('extNewDate').min = extend.dataset.due;
      document.getElementById('extReason').value = '';
      bootstrap.Modal.getOrCreateInstance(extendModal).show(extend);
    }
  });

  const closeCheck = document.getElementById('closeEx');
  if (closeCheck) closeCheck.addEventListener('change', () => setExceptionMode(closeCheck.checked));
  stateFilter.addEventListener('change', loadReturns);
  if (searchInput) searchInput.addEventListener('input', renderRows);

  if (recordForm) recordForm.addEventListener('submit', async event => {
    event.preventDefault(); if (!recordForm.reportValidity()) return;
    const exception = Boolean(document.getElementById('closeEx')?.checked);
    const payload = exception ? { return_id: Number(document.getElementById('retId').value), reason: document.getElementById('retRemarks').value.trim() } : {
      return_id: Number(document.getElementById('retId').value), returned_qty: document.getElementById('retQty').value,
      condition: document.getElementById('retCondition').value, remarks: document.getElementById('retRemarks').value.trim()
    };
    try {
      const result = await api(exception ? 'close_exception' : 'record_return', payload);
      if (window.toast) window.toast(result.message);
      bootstrap.Modal.getInstance(recordModal)?.hide();
      await loadReturns();
    } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
  });

  if (extendForm) extendForm.addEventListener('submit', async event => {
    event.preventDefault(); if (!extendForm.reportValidity()) return;
    try {
      const result = await api('extend', { return_id: Number(document.getElementById('extReturnId').value), new_due_date: document.getElementById('extNewDate').value, reason: document.getElementById('extReason').value.trim() });
      if (window.toast) window.toast(result.message);
      bootstrap.Modal.getInstance(extendModal)?.hide();
      await loadReturns();
    } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
  });

  loadReturns();
});
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php'; ?>

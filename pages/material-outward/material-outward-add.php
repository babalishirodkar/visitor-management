<?php
require_once __DIR__ . '/../../includes/helpers.php';
$id = trim($_GET['id'] ?? '');
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');
$modTitle = 'Material Outward';
$pageTitle = ($mode === 'view') ? "$modTitle Details" : (($mode === 'edit') ? "Edit $modTitle" : "New $modTitle");
$activeNav = 'outward';

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$actions = '<a href="' . page_url('material-outward', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
page_header($pageTitle, "Manage and record $modTitle transactions.", $actions, [
    ['label' => $modTitle, 'url' => page_url('material-outward', 'list')],
    ['label' => ($mode === 'view' ? 'View Details' : ($mode === 'edit' ? 'Edit' : 'Create New'))]
]);
?>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="detail-card">
      <div class="detail-section-title">
        <i class="bi bi-file-earmark-text text-primary"></i>
        <span><?= e($modTitle) ?> Information</span>
        <?php if ($id): ?>
          <span class="ms-auto ref-pill"><?= e($id) ?></span>
        <?php endif; ?>
      </div>
      
      <form method="POST" action="#" class="needs-validation" novalidate id="outwardDetailForm">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req">Reference / Identifier</label>
            <input type="text" class="form-control" id="outwardRef" value="<?= e($id ?: 'Generated when submitted') ?>" readonly>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Site Location</label>
            <select class="form-select" id="outwardSite" disabled>
              <?php foreach ($SITES as $s): ?>
                <option <?= $s === $currentSite ? 'selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label req">Description / Subject</label>
            <input type="text" class="form-control" name="material_type" id="outwardMaterialType" placeholder="Select a material type" <?= $mode === 'view' ? 'readonly' : 'required' ?>>
          </div>
          <div class="col-md-6">
            <label class="form-label">Responsible Person / Officer</label>
            <input type="text" class="form-control" name="return_owner" id="outwardOwner" value="<?= e($currentUser['name'] ?? 'Officer') ?>" <?= $mode === 'view' ? 'readonly' : '' ?>>
          </div>
          <div class="col-md-6">
            <label class="form-label">Status</label>
            <input type="text" class="form-control" id="outwardStatus" readonly value="Pending approval">
          </div>
          <div class="col-12">
            <label class="form-label">Notes &amp; Observations</label>
            <textarea class="form-control" name="reason" id="outwardReason" rows="3" <?= $mode === 'view' ? 'readonly' : 'required' ?> placeholder="Reason for moving material..."></textarea>
          </div>
          <div class="col-md-6"><label class="form-label req">Destination</label><input class="form-control" name="destination" id="outwardDestination" <?= $mode === 'view' ? 'readonly' : 'required' ?>></div>
          <div class="col-md-6"><label class="form-label req">Department</label><input class="form-control" name="department" id="outwardDepartment" <?= $mode === 'view' ? 'readonly' : 'required' ?>></div>
          <div class="col-md-4"><label class="form-label req">Pass kind</label><select class="form-select" name="kind" id="outwardKind" <?= $mode === 'view' ? 'disabled' : '' ?>><option>Returnable</option><option>Non-returnable</option></select></div>
          <div class="col-md-4"><label class="form-label">Expected return date</label><input type="date" class="form-control" name="expected_return_date" id="outwardDue" <?= $mode === 'view' ? 'readonly' : '' ?>></div>
          <div class="col-md-4"><label class="form-label">Challan / work order</label><input class="form-control" name="linked_order_ref" id="outwardOrder" <?= $mode === 'view' ? 'readonly' : '' ?>></div>
          <!-- <div class="col-md-12"><label class="form-label">Expected vehicle / transporter</label><input class="form-control" name="vehicle_number" id="outwardVehicle" placeholder="e.g. MH12AB1234 or Transport Agency" <?= $mode === 'view' ? 'readonly' : '' ?>></div> -->
          <?php if ($mode !== 'view'): ?><div class="col-12"><label class="form-label">Documents (PDF, JPG, PNG; max 10 MB each)</label><input type="file" class="form-control" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple></div><?php endif; ?>
          <div class="col-12" id="outwardDocuments"></div>
          <?php if ($mode !== 'view'): ?><div class="col-12"><?php $itemsId = 'outwardItems'; include __DIR__ . '/../../includes/form-items.php'; ?></div><?php else: ?><div class="col-12"><div class="table-responsive"><table class="table table-hover"><thead><tr><th>Item</th><th>Approved</th><th>Released</th><th>Returned</th></tr></thead><tbody id="outwardReadOnlyItems"></tbody></table></div></div><?php endif; ?>
          
          <div class="col-12 mt-4 pt-2 border-top d-flex flex-wrap gap-2">
            <?php if ($mode === 'view'): ?>
              <button type="button" onclick="return openMaterialPdf('outward-pass-pdf.php?pass=<?= urlencode($id) ?>&mode=print', 'print', window.__outwardPrintCount || 0);" class="btn btn-outline-slate px-3"><i class="bi bi-printer me-1"></i>Print Pass</button>
              <button type="button" onclick="return openMaterialPdf('outward-pass-pdf.php?pass=<?= urlencode($id) ?>&mode=download', 'download', window.__outwardPrintCount || 0);" class="btn btn-outline-slate px-3"><i class="bi bi-download me-1"></i>Download PDF</button>
              <?php if (!is_readonly()): ?>
                <a href="<?= page_url('material-outward', 'add') ?>?id=<?= urlencode($id) ?>&mode=edit" class="btn btn-primary px-4"><i class="bi bi-pencil me-1"></i>Edit Record</a>
              <?php endif; ?>
              <a href="<?= page_url('material-outward', 'list') ?>" class="btn btn-outline-slate">Close</a>
            <?php else: ?>
              <button type="submit" class="btn btn-primary px-4"><?= $mode === 'edit' ? 'Save Changes' : 'Submit for Approval' ?></button>
              <a href="<?= page_url('material-outward', 'list') ?>" class="btn btn-outline-slate">Cancel</a>
            <?php endif; ?>
          </div>
        </div>
      </form>
    </div>

    <!-- Gate Event Timeline / Log -->
    <div class="detail-card mt-4" id="outwardGateEventsCard" hidden>
      <div class="detail-section-title"><i class="bi bi-shield-check text-primary"></i><span>Gate Event Timeline</span></div>
      <div class="table-responsive">
        <table class="table table-sm align-middle">
          <thead>
            <tr>
              <th>Event</th>
              <th>Date / time</th>
              <th>Guard</th>
              <th>Vehicle</th>
              <th>Driver</th>
              <th>Remarks</th>
            </tr>
          </thead>
          <tbody id="outwardGateEvents"></tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="col-lg-4 module-context">
    <div class="detail-card">
      <div class="detail-section-title">
        <i class="bi bi-info-circle text-primary"></i>
        <span>Module Information</span>
      </div>
      <p class="text-muted small">
        Centralized management for <?= strtolower($modTitle) ?> under enterprise compliance policies and site security procedures.
      </p>
      <div class="py-2 px-3 bg-light rounded small">
        <div class="d-flex justify-content-between mb-1">
          <span class="text-muted">Current Site:</span>
          <span class="fw-semibold text-dark"><?= e($currentSite) ?></span>
        </div>
        <div class="d-flex justify-content-between">
          <span class="text-muted">Logged In:</span>
          <span class="fw-semibold text-dark"><?= e($currentUser['name'] ?? 'Admin') ?></span>
        </div>
      </div>
      <div id="outwardStatusContext"></div>
    </div>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const mode = <?= json_encode($mode) ?>;
  const ref = <?= json_encode($id) ?>;
  const apiUrl = <?= json_encode(url('api/index.php')) ?>;
  const form = document.getElementById('outwardDetailForm');
  async function api(action, payload = {}, files = false) {
    const options = { method: 'POST', credentials: 'same-origin' };
    if (files) { payload.set('resource', 'material_outward'); payload.set('action', action); options.body = payload; }
    else { options.headers = { 'Content-Type': 'application/json' }; options.body = JSON.stringify({ resource: 'material_outward', action, ...payload }); }
    const response = await fetch(apiUrl, options), result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || 'Material outward request failed.');
    return result;
  }
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#039;' }[c]));
  function setItems(items) {
    const body = document.querySelector('#outwardItems tbody');
    if (body) {
      body.innerHTML = items.length ? items.map(item => `<tr><td><input class="form-control form-control-sm" required value="${esc(item.item_description)}"></td><td><input type="number" min="0.01" step="0.01" class="form-control form-control-sm" required value="${esc(item.quantity)}"></td><td><select class="form-select form-select-sm"><option ${item.unit==='nos'?'selected':''}>nos</option><option ${item.unit==='kg'?'selected':''}>kg</option><option ${item.unit==='m'?'selected':''}>m</option><option ${item.unit==='set'?'selected':''}>set</option><option ${item.unit==='box'?'selected':''}>box</option></select></td><td><input class="form-control form-control-sm" value="${esc(item.serial_number || '')}"></td><td><select class="form-select form-select-sm"><option ${item.item_condition==='New'?'selected':''}>New</option><option ${item.item_condition==='Good'?'selected':''}>Good</option><option ${item.item_condition==='Needs repair'?'selected':''}>Needs repair</option><option ${item.item_condition==='Scrap'?'selected':''}>Scrap</option></select></td><td><button type="button" class="btn btn-sm text-danger" data-remove-item aria-label="Remove item"><i class="bi bi-trash"></i></button></td></tr>`).join('') : '';
      return;
    }
    const readOnly = document.getElementById('outwardReadOnlyItems');
    if (readOnly) readOnly.innerHTML = items.map(item => `<tr><td>${esc(item.item_description)}</td><td>${esc(item.quantity)} ${esc(item.unit)}</td><td>${esc(item.released_quantity)} ${esc(item.unit)}</td><td>${esc(item.returned_quantity)} ${esc(item.unit)}</td></tr>`).join('');
  }
  function readItems() {
    return Array.from(document.querySelectorAll('#outwardItems tbody tr')).map(row => { const c=row.querySelectorAll('td'); return { item_description:c[0].querySelector('input').value.trim(), quantity:c[1].querySelector('input').value, unit:c[2].querySelector('select').value, serial_number:c[3].querySelector('input').value.trim(), item_condition:c[4].querySelector('select').value }; }).filter(item => item.item_description);
  }
  async function load() {
    if (!ref) return;
    try {
      const result = await api('get', { pass_code: ref }), data = result.data, m = data.movement;
      window.__outwardPrintCount = parseInt(m.print_count, 10) || 0;
      document.getElementById('outwardRef').value = m.pass_code;
      document.getElementById('outwardMaterialType').value = m.vendor_supplier_name || '';
      document.getElementById('outwardOwner').value = m.return_owner || '';
      document.getElementById('outwardReason').value = (data.history || []).find(h => ['Updated', 'Created'].includes(h.action))?.reason || '';
      document.getElementById('outwardDestination').value = m.dest_or_source_address || '';
      document.getElementById('outwardDepartment').value = m.dept_name || '';
      document.getElementById('outwardKind').value = m.kind;
      document.getElementById('outwardDue').value = m.expected_return_date || '';
      document.getElementById('outwardOrder').value = m.linked_order_ref || m.reference_doc || '';
      document.getElementById('outwardVehicle').value = m.vehicle_number || '';
      document.getElementById('outwardStatus').value = m.status;
      setItems(data.items || []);
      document.getElementById('outwardDocuments').innerHTML = (data.documents || []).map(doc => `<a class="d-inline-block me-3 small" href="${esc(<?= json_encode(asset_url('')) ?> + doc.file_url)}" target="_blank" rel="noopener">${esc(doc.doc_type || 'Document')}</a>`).join('');

      // Status context
      const statusContext = document.getElementById('outwardStatusContext');
      if (statusContext) {
        statusContext.innerHTML = `<div class="mt-2 pt-2 border-top small"><div class="d-flex justify-content-between"><span>Pass status:</span><strong>${esc(m.pass_status || 'Active')}</strong></div>${m.valid_until ? `<div class="d-flex justify-content-between mt-1"><span>Valid until:</span><strong>${esc(m.valid_until)}</strong></div>` : ''}<div class="d-flex justify-content-between mt-1"><span>Prints:</span><strong>${window.__outwardPrintCount}</strong></div></div>`;
      }

      // Gate events timeline
      const events = data.gate_events || [];
      const eventsCard = document.getElementById('outwardGateEventsCard');
      if (eventsCard && events.length) {
        eventsCard.hidden = false;
        document.getElementById('outwardGateEvents').innerHTML = events.map(ev => {
          const isReturn = ev.event_type === 'Return';
          const badgeCls = isReturn ? 'bg-info-subtle text-info border border-info-subtle' : 'bg-primary-subtle text-primary border border-primary-subtle';
          return `<tr>
            <td><span class="badge ${badgeCls}">${esc(ev.event_type)}</span></td>
            <td>${esc(ev.created_at)}</td>
            <td>${esc(ev.guard_name || '—')}</td>
            <td class="mono">${esc(ev.vehicle_number || '—')}</td>
            <td>${esc(ev.driver_name || '—')}</td>
            <td>${esc(ev.remarks || '—')}</td>
          </tr>`;
        }).join('');
      }

      if (mode !== 'view' && m.status !== 'Pending approval') { form.querySelectorAll('input,select,textarea,button[type=submit]').forEach(el => el.disabled = true); }
    } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
  }
  if (form && mode !== 'view') form.addEventListener('submit', async event => {
    event.preventDefault(); if (!form.reportValidity()) return;
    const body = new FormData(form); body.set('items', JSON.stringify(readItems()));
    if (mode === 'edit') body.set('pass_code', ref);
    try {
      const result = await api(mode === 'edit' ? 'update' : 'create', body, true);
      if (window.toast) window.toast(result.message);
      window.location.href = <?= json_encode(page_url('material-outward', 'list')) ?>;
    } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
  });
  load();
});
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php';
?>

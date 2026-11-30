<?php
$pageTitle = 'Appointments';
$activeNav = 'appointments';

require_once __DIR__ . '/../../includes/helpers.php';
$appointments = get_all_appointments();

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

// Calculate metrics
$totalCount = count($appointments);
$approvedCount = $pendingCount = $checkedInCount = 0;
foreach ($appointments as $appointment) {
    $status = strtolower($appointment['status'] ?? '');
    $approvedCount += in_array($status, ['approved', 'checked in'], true) ? 1 : 0;
    $pendingCount += str_starts_with($status, 'pending') ? 1 : 0;
    $checkedInCount += $status === 'checked in' ? 1 : 0;
}

$actions = '';
if (can('appointments', 'export')) {
    $actions .= export_btns('appointments') . ' ';
}
if (can('appointments', 'create')) {
    $actions .= '<a href="' . page_url('appointments', 'add') . '" class="btn btn-primary d-inline-flex align-items-center gap-1 shadow-sm">'
             . '<i class="bi bi-plus-lg"></i><span>New Appointment</span>'
             . '</a>';
}

page_header('Appointments', 'Pre-registered visitors, scheduled meetings and expected arrivals.', $actions, [
    ['label' => 'Gate & visitors'],
    ['label' => 'Appointments']
]);
?>

<!-- Minimalist Summary KPI Tiles -->
<div class="row g-3 mb-4">
  <?php 
    stat_tile('Total Scheduled', $totalCount, 'calendar2-check', 'Active visit schedules', 'primary', 'statTotal'); 
    stat_tile('Approved / Ready', $approvedCount, 'check-circle', 'Passes ready for entry', 'success', 'statApproved'); 
    stat_tile('Pending Approvals', $pendingCount, 'hourglass-split', 'Awaiting host authorization', 'warning', 'statPending'); 
    stat_tile('Checked In Inside', $checkedInCount, 'door-open', 'Currently inside premises', 'info', 'statInside'); 
  ?>
</div>

<!-- Main Table Panel -->
<div class="panel">
  <!-- Table Header Filter Bar -->
  <div class="table-filter-bar flex-wrap gap-2">
    <div class="table-filter-search flex-grow-1" style="min-width: 240px;">
      <i class="bi bi-search"></i>
      <input type="search" class="form-control" placeholder="Search by reference, visitor, company, host..." id="tableQuickSearch">
    </div>

    <div class="d-flex align-items-center gap-2 flex-wrap ms-auto">
      <input type="date" class="form-control w-auto" id="filterDate" title="Filter by scheduled date" aria-label="Date filter">

      <input type="text" class="form-control w-auto" id="filterHost" placeholder="Host name..." aria-label="Host filter" style="max-width: 140px;">

      <select class="form-select w-auto" id="filterStatus" aria-label="Status filter">
        <option value="">All Statuses</option>
        <option value="Pending approval">Pending Approval</option>
        <option value="Approved">Approved</option>
        <option value="Checked in">Checked in</option>
        <option value="Checked out">Checked out</option>
        <option value="Completed">Completed</option>
        <option value="Rescheduled">Rescheduled</option>
        <option value="Cancelled">Cancelled</option>
        <option value="Rejected">Rejected</option>
        <option value="No-show">No-show</option>
        <option value="Expired">Expired</option>
      </select>

      <select class="form-select w-auto" id="filterSite" aria-label="Site filter">
        <option value="">All Sites</option>
        <?php foreach ($SITES as $site): ?>
          <option value="<?= e($site) ?>"><?= e($site) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <!-- Responsive Table -->
  <div class="table-responsive">
    <table class="table-clean table" id="appointmentsTable">
      <thead>
        <tr>
          <th>Reference</th>
          <th>Visitor &amp; Company</th>
          <th>Host Employee</th>
          <th>Site Location</th>
          <th>Schedule</th>
          <th>Purpose</th>
          <th>Group</th>
          <th>Status</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody id="appointmentsTbody">
      <?php if (empty($appointments)): ?>
        <tr>
          <td colspan="9" class="text-center py-5 text-muted">
            <i class="bi bi-calendar-x fs-1 d-block mb-2 text-subtle"></i>
            No appointments registered yet. Click <strong>New Appointment</strong> to create one.
          </td>
        </tr>
      <?php else: ?>
        <?php foreach ($appointments as $item): 
          $ref = $item['ref'];
          $viewUrl = page_url('appointments', 'add', ['id' => $ref, 'mode' => 'view']);
          $editUrl = page_url('appointments', 'add', ['id' => $ref, 'mode' => 'edit']);
          $passUrl = page_url('passes', 'add', ['ref' => $ref]);
          $isCancelled = in_array(strtolower($item['status']), ['cancelled', 'checked out', 'no-show', 'expired'], true);
          $isImmutable = in_array(strtolower($item['status']), ['no-show', 'expired'], true);
        ?>
          <tr data-ref="<?= e($ref) ?>">
            <td>
              <a href="<?= e($viewUrl) ?>" class="ref-pill" title="View details"><?= e($ref) ?></a>
            </td>
            <td>
              <a href="<?= e($viewUrl) ?>" class="fw-semibold text-dark text-decoration-none hover-primary visitor-title">
                <?= e($item['visitor']) ?>
              </a>
              <span class="table-subtext"><?= e($item['company']) ?></span>
            </td>
            <td>
              <span class="fw-medium text-dark host-name"><?= e($item['host']) ?></span>
              <span class="table-subtext"><?= e($item['dept'] ?? 'General') ?></span>
            </td>
            <td>
              <span class="text-dark small site-name"><i class="bi bi-geo-alt text-muted me-1"></i><?= e($item['site']) ?></span>
            </td>
            <td>
              <span class="fw-medium text-dark schedule-text"><?= e($item['when']) ?></span>
            </td>
            <td>
              <span class="text-muted purpose-text"><?= e($item['purpose']) ?></span>
            </td>
            <td>
              <span class="badge bg-light text-dark border">
                <i class="bi bi-people-fill text-muted me-1"></i><?= (int)($item['group'] ?? 1) ?>
              </span>
            </td>
            <td class="status-cell">
              <?= badge($item['status']) ?>
            </td>
            <td class="text-end">
              <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                <a href="<?= e($viewUrl) ?>" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip"><i class="bi bi-eye"></i></a>
                <?php if (can('appointments', 'edit') && !$isImmutable): ?>
                  <a href="<?= e($editUrl) ?>" class="btn-action-icon edit" title="Edit record" data-bs-toggle="tooltip"><i class="bi bi-pencil"></i></a>
                <?php endif; ?>
                <?php if (can('appointments', 'cancel') && !$isCancelled): ?>
                  <button type="button" class="btn-action-icon text-danger cancel-btn" title="Cancel appointment" data-cancel-ref="<?= e($ref) ?>" data-cancel-name="<?= e($item['visitor']) ?>" data-bs-toggle="tooltip"><i class="bi bi-x-circle"></i></button>
                <?php endif; ?>
                <a href="<?= e($passUrl) ?>" class="btn-action-icon qr" title="Gate pass / QR" data-bs-toggle="tooltip"><i class="bi bi-qr-code"></i></a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Cancel Appointment Modal -->
<div class="modal fade" id="cancelAppointmentModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow">
      <div class="modal-header border-bottom-0 pb-0">
        <h5 class="modal-title text-danger d-flex align-items-center gap-2">
          <i class="bi bi-x-circle-fill"></i>
          <span>Cancel Appointment</span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body py-3">
        <p class="text-secondary mb-3">
          Are you sure you want to cancel the scheduled visit for <strong id="cancelVisitorLabel" class="text-dark"></strong> (<span id="cancelRefLabel" class="mono fw-semibold text-dark"></span>)?
        </p>
        <div>
          <label class="form-label req" for="cancelReasonInput">Reason for cancellation</label>
          <textarea class="form-control" id="cancelReasonInput" rows="3" placeholder="Provide a reason (saved in audit history)..." required></textarea>
          <div class="form-text small">This reason will be logged in the immutable audit history.</div>
        </div>
      </div>
      <div class="modal-footer border-top-0 pt-0">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Keep Appointment</button>
        <button type="button" class="btn btn-danger d-inline-flex align-items-center gap-1" id="confirmCancelBtn">
          <i class="bi bi-x-circle"></i>
          <span>Confirm Cancellation</span>
        </button>
      </div>
    </div>
  </div>
</div>

<?php 
require_once __DIR__ . '/../../includes/footer.php'; 
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const tbody = document.getElementById('appointmentsTbody');
  const searchInput = document.getElementById('tableQuickSearch');
  const dateInput = document.getElementById('filterDate');
  const hostInput = document.getElementById('filterHost');
  const statusSelect = document.getElementById('filterStatus');
  const siteSelect = document.getElementById('filterSite');

  let activeCancelRef = '';
  const cancelModalEl = document.getElementById('cancelAppointmentModal');
  const cancelModal = cancelModalEl ? bootstrap.Modal.getOrCreateInstance(cancelModalEl) : null;
  const cancelVisitorLabel = document.getElementById('cancelVisitorLabel');
  const cancelRefLabel = document.getElementById('cancelRefLabel');
  const cancelReasonInput = document.getElementById('cancelReasonInput');
  const confirmCancelBtn = document.getElementById('confirmCancelBtn');

  // Trigger cancel modal on click
  document.addEventListener('click', e => {
    const btn = e.target.closest('.cancel-btn');
    if (!btn) return;
    activeCancelRef = btn.dataset.cancelRef || '';
    if (cancelVisitorLabel) cancelVisitorLabel.textContent = btn.dataset.cancelName || 'Visitor';
    if (cancelRefLabel) cancelRefLabel.textContent = activeCancelRef;
    if (cancelReasonInput) cancelReasonInput.value = '';
    if (cancelModal) cancelModal.show();
  });

  // Confirm cancel via AJAX
  if (confirmCancelBtn) {
    confirmCancelBtn.addEventListener('click', async () => {
      const reason = cancelReasonInput.value.trim();
      if (!reason) {
        cancelReasonInput.focus();
        cancelReasonInput.classList.add('is-invalid');
        return;
      }
      cancelReasonInput.classList.remove('is-invalid');

      confirmCancelBtn.disabled = true;
      confirmCancelBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Cancelling…';

      try {
        const res = await window.apiFetch('appointments.php', {
          action: 'cancel',
          ref: activeCancelRef,
          reason: reason
        }, 'POST');

        if (res.success) {
          if (cancelModal) cancelModal.hide();
          window.toast('Appointment ' + activeCancelRef + ' cancelled successfully', 'Cancelled');
          loadAppointments();
        } else {
          window.toast(res.message || 'Error cancelling appointment', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        confirmCancelBtn.disabled = false;
        confirmCancelBtn.innerHTML = '<i class="bi bi-x-circle me-1"></i>Confirm Cancellation';
      }
    });
  }

  // Live filter loader via AJAX
  let debounceTimer = null;
  function triggerLoad() {
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(loadAppointments, 250);
  }

  searchInput.addEventListener('input', triggerLoad);
  dateInput.addEventListener('change', triggerLoad);
  hostInput.addEventListener('input', triggerLoad);
  statusSelect.addEventListener('change', triggerLoad);
  siteSelect.addEventListener('change', triggerLoad);

  async function loadAppointments() {
    const params = {
      action: 'list',
      search: searchInput.value.trim(),
      date: dateInput.value,
      host: hostInput.value.trim(),
      status: statusSelect.value,
      site_name: siteSelect.value
    };

    try {
      const res = await window.apiFetch('appointments.php', params, 'GET');
      if (!res.success) return;

      renderRows(res.data);
      if (res.summary) {
        updateTiles(res.summary);
      }
    } catch (err) {
      console.warn('Filter load error:', err);
    }
  }

  function updateTiles(s) {
    const elTot = document.querySelector('[data-stat-id="statTotal"] h3, #statTotal h3');
    const elApp = document.querySelector('[data-stat-id="statApproved"] h3, #statApproved h3');
    const elPen = document.querySelector('[data-stat-id="statPending"] h3, #statPending h3');
    const elIns = document.querySelector('[data-stat-id="statInside"] h3, #statInside h3');

    if (elTot) elTot.textContent = s.total;
    if (elApp) elApp.textContent = s.approved;
    if (elPen) elPen.textContent = s.pending;
    if (elIns) elIns.textContent = s.checked_in;
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function getBadgeHtml(status) {
    const s = String(status || '').toLowerCase();
    let cls = 'status-neutral', icon = 'record-fill';
    if (['approved', 'checked in', 'completed', 'valid', 'active'].includes(s)) { cls = 'status-ok'; icon = 'check-circle-fill'; }
    else if (['pending approval', 'pending', 'info requested'].includes(s)) { cls = 'status-warn'; icon = 'hourglass-split'; }
    else if (s === 'rescheduled') { cls = 'status-info'; icon = 'calendar-range'; }
    else if (['cancelled', 'checked out'].includes(s)) { cls = 'status-neutral'; icon = 'x-circle'; }
    else if (['rejected', 'no-show', 'expired', 'blocked'].includes(s)) { cls = 'status-bad'; icon = 'x-circle-fill'; }

    return `<span class="status-badge ${cls}"><i class="bi bi-${icon}"></i>${escapeHtml(status)}</span>`;
  }

  function renderRows(rows) {
    if (!rows || rows.length === 0) {
      tbody.innerHTML = `<tr><td colspan="9" class="text-center py-5 text-muted"><i class="bi bi-calendar-x fs-1 d-block mb-2 text-subtle"></i>No matching appointments found.</td></tr>`;
      return;
    }

    const base = window.BASE_URL || '';
    let html = '';
    rows.forEach(item => {
      const ref = item.ref;
      const viewUrl = `${base}/pages/appointments/appointments-add.php?id=${encodeURIComponent(ref)}&mode=view`;
      const editUrl = `${base}/pages/appointments/appointments-add.php?id=${encodeURIComponent(ref)}&mode=edit`;
      const passUrl = `${base}/pages/passes/passes-add.php?ref=${encodeURIComponent(ref)}`;
      const isCancelled = ['cancelled', 'checked out', 'no-show', 'expired'].includes(String(item.status).toLowerCase());
      const isImmutable = ['no-show', 'expired'].includes(String(item.status).toLowerCase());

      html += `<tr data-ref="${escapeHtml(ref)}">
        <td><a href="${viewUrl}" class="ref-pill" title="View details">${escapeHtml(ref)}</a></td>
        <td>
          <a href="${viewUrl}" class="fw-semibold text-dark text-decoration-none hover-primary">${escapeHtml(item.visitor)}</a>
          <span class="table-subtext">${escapeHtml(item.company)}</span>
        </td>
        <td>
          <span class="fw-medium text-dark">${escapeHtml(item.host)}</span>
          <span class="table-subtext">${escapeHtml(item.dept || 'General')}</span>
        </td>
        <td><span class="text-dark small"><i class="bi bi-geo-alt text-muted me-1"></i>${escapeHtml(item.site)}</span></td>
        <td><span class="fw-medium text-dark">${escapeHtml(item.when)}</span></td>
        <td><span class="text-muted">${escapeHtml(item.purpose)}</span></td>
        <td><span class="badge bg-light text-dark border"><i class="bi bi-people-fill text-muted me-1"></i>${item.group || 1}</span></td>
        <td class="status-cell">${getBadgeHtml(item.status)}</td>
        <td class="text-end">
          <div class="d-inline-flex gap-1 align-items-center justify-content-end">
            <a href="${viewUrl}" class="btn-action-icon view" title="View details"><i class="bi bi-eye"></i></a>
            ${!isImmutable ? `<a href="${editUrl}" class="btn-action-icon edit" title="Edit record"><i class="bi bi-pencil"></i></a>` : ''}
            ${!isCancelled ? `<button type="button" class="btn-action-icon text-danger cancel-btn" title="Cancel appointment" data-cancel-ref="${escapeHtml(ref)}" data-cancel-name="${escapeHtml(item.visitor)}"><i class="bi bi-x-circle"></i></button>` : ''}
            <a href="${passUrl}" class="btn-action-icon qr" title="Gate pass / QR"><i class="bi bi-qr-code"></i></a>
          </div>
        </td>
      </tr>`;
    });

    tbody.innerHTML = html;
  }
});
</script>
<?php 
require_once __DIR__ . '/../../includes/footerscript.php'; 
?>

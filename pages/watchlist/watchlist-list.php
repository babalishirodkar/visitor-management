<?php
$pageTitle = 'Watchlist';
$activeNav = 'watchlist';

require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../api/watchlist.php';

$db = get_db();
$wlApi = new WatchlistApi($db);
$res = $wlApi->handle('list', $_GET);
$watchlistItems = $res['data'] ?? [];

// Get visitors for name suggestions datalist
$searchVisitors = get_all_visitors_for_search();
$visitorsMap = [];
foreach ($searchVisitors as $sv) {
    $visitorsMap[strtolower(trim($sv['name']))] = [
        'name'    => $sv['name'],
        'phone'   => $sv['phone'] ?? '',
        'company' => $sv['company'] ?? '',
    ];
}

$canViewReason = in_array($currentRole, ['super_admin', 'org_admin', 'security', 'auditor'], true);

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

page_header(
    'Watchlist',
    'Entry restrictions that raise a warning at registration and at the gate. A match does not deny entry unless the action says so.',
    action_btn('Add restriction', 'plus-lg', 'wlModal')
);
?>

<div class="panel mb-4">
  <div class="table-filter-bar">
    <div class="table-filter-search">
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" class="form-control" placeholder="Search name, phone or company..." data-filter-table="wlTable">
    </div>
    <div class="d-flex align-items-center gap-2 ms-auto">
      <select class="form-select w-auto" data-filter-col="5" data-filter-table="wlTable" aria-label="Filter by Policy Action">
        <option value="">All Policy Actions</option>
        <option value="Warn only">Warn only</option>
        <option value="Deny entry">Deny entry</option>
      </select>
      <select class="form-select w-auto" data-filter-col="6" data-filter-table="wlTable" aria-label="Filter by Status">
        <option value="">All Statuses</option>
        <option value="Active">Active</option>
        <option value="Expired">Expired</option>
        <option value="Revoked">Revoked</option>
      </select>
    </div>
  </div>

  <div class="table-responsive">
    <table class="table table-hover table-clean" id="wlTable">
      <thead>
        <tr>
          <th>Person</th>
          <th>Phone</th>
          <th>Reason</th>
          <th>Added By</th>
          <th>Expires</th>
          <th>At the Gate</th>
          <th>Status</th>
          <th class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($watchlistItems)): ?>
        <tr>
          <td colspan="8" class="text-center py-4 text-muted">
            <i class="bi bi-shield-check me-1"></i>No watchlist restrictions recorded. Click <strong>Add restriction</strong> to create one.
          </td>
        </tr>
      <?php else: ?>
        <?php foreach ($watchlistItems as $w): 
          $isRevoked = ($w['status'] === 'Revoked');
          $isExpired = ($w['status'] === 'Expired');
          $isActive = ($w['status'] === 'Active');
        ?>
          <tr class="<?= $isRevoked ? 'opacity-75 bg-light' : '' ?>">
            <td>
              <div class="fw-semibold text-dark"><?= e($w['person_name']) ?></div>
              <div class="sub text-muted small"><?= e($w['company_name']) ?></div>
            </td>
            <td>
              <span class="mono text-muted small"><?= e($w['phone']) ?></span>
            </td>
            <td style="max-width:320px">
              <?php if ($canViewReason): ?>
                <span class="text-dark small"><?= e($w['reason']) ?></span>
              <?php else: ?>
                <span class="text-secondary small"><i class="bi bi-eye-slash me-1"></i>Restricted detail (Flagged)</span>
              <?php endif; ?>
            </td>
            <td>
              <div class="text-dark small fw-medium"><?= e($w['added_by']) ?></div>
              <div class="sub text-muted small">Added <?= e($w['added_date']) ?></div>
            </td>
            <td>
              <span class="text-muted small"><?= e($w['expires_date']) ?></span>
            </td>
            <td>
              <?= badge($w['action_to_take']) ?>
            </td>
            <td>
              <?php if ($isActive): ?>
                <span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>
              <?php elseif ($isExpired): ?>
                <span class="badge bg-light text-muted border">Expired</span>
              <?php elseif ($isRevoked): ?>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Revoked</span>
              <?php endif; ?>
            </td>
            <td class="text-end">
              <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                <?php if ($isActive && can('watchlist', 'cancel')): ?>
                  <button type="button" class="btn-action-icon delete" title="Revoke restriction" aria-label="Revoke restriction for <?= e($w['person_name']) ?>" data-action="revoke" data-id="<?= (int)$w['id'] ?>" data-name="<?= e($w['person_name']) ?>">
                    <i class="bi bi-shield-x"></i>
                  </button>
                <?php else: ?>
                  <span class="text-muted small">—</span>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add Restriction Modal -->
<div class="modal fade" id="wlModal" tabindex="-1" aria-hidden="true" aria-labelledby="wlModal-title">
  <div class="modal-dialog modal-md modal-dialog-scrollable">
    <form class="modal-content needs-validation" id="addWatchlistForm" novalidate>
      <div class="modal-header">
        <h2 id="wlModal-title" class="modal-title h5 mb-0 fw-semibold">Add restriction</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label req">Person Name</label>
            <input type="text" class="form-control" name="person_name" id="wlPersonName" list="wlv" placeholder="Full name of person" required autofocus>
            <datalist id="wlv">
              <?php foreach ($searchVisitors as $sv): ?>
                <option value="<?= e($sv['name']) ?>">
              <?php endforeach; ?>
            </datalist>
            <div class="invalid-feedback">Person name is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Phone Number</label>
            <input type="tel" class="form-control" name="phone" id="wlPhone" placeholder="Mobile / contact number" required>
            <div class="invalid-feedback">Phone number is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label">Company / Organization</label>
            <input type="text" class="form-control" name="company_name" id="wlCompany" placeholder="Optional company affiliation">
          </div>
          <div class="col-12">
            <label class="form-label req">Reason for Restriction</label>
            <textarea class="form-control" name="reason" rows="2" placeholder="Specify incident, safety violation or security reason..." required></textarea>
            <div class="invalid-feedback">Reason is required for audit compliance.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req">At the Gate</label>
            <select class="form-select" name="action_to_take" required>
              <option value="Warn only" selected>Warn only</option>
              <option value="Deny entry">Deny entry</option>
            </select>
            <div class="form-text small">Deny entry blocks badge generation &amp; entry.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label">Expires On <span class="text-muted small">(Optional)</span></label>
            <input type="date" class="form-control" name="expires_date" min="<?= date('Y-m-d') ?>">
            <div class="form-text small">Leave blank for permanent / ongoing review.</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveWatchlistBtn">Save Restriction</button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const visitorsMap = <?= json_encode($visitorsMap, JSON_UNESCAPED_UNICODE) ?>;
  const personInput = document.getElementById('wlPersonName');
  const phoneInput = document.getElementById('wlPhone');
  const companyInput = document.getElementById('wlCompany');
  const addForm = document.getElementById('addWatchlistForm');
  const saveBtn = document.getElementById('saveWatchlistBtn');

  // Auto-fill phone/company when selecting a visitor from datalist
  if (personInput && phoneInput && companyInput) {
    const handleNameMatch = () => {
      const val = personInput.value.trim().toLowerCase();
      if (visitorsMap[val]) {
        if (!phoneInput.value) phoneInput.value = visitorsMap[val].phone || '';
        if (!companyInput.value) companyInput.value = visitorsMap[val].company || '';
      }
    };
    personInput.addEventListener('input', handleNameMatch);
    personInput.addEventListener('change', handleNameMatch);
  }

  // Handle Add Form submission via AJAX
  if (addForm && saveBtn) {
    addForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addForm.checkValidity()) {
        addForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(addForm);
      const payload = {};
      formData.forEach((val, key) => { payload[key] = val; });
      payload.action = 'add';

      saveBtn.disabled = true;
      saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('watchlist.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Watchlist restriction added successfully', 'Saved');
          const modalEl = document.getElementById('wlModal');
          if (modalEl && window.bootstrap && bootstrap.Modal) {
            const modalInstance = bootstrap.Modal.getInstance(modalEl);
            if (modalInstance) modalInstance.hide();
          }
          setTimeout(() => window.location.reload(), 500);
        } else {
          window.toast(res.message || 'Error saving watchlist restriction', 'Error');
          saveBtn.disabled = false;
          saveBtn.innerHTML = 'Save Restriction';
        }
      } catch (err) {
        window.toast(err.message, 'Error');
        saveBtn.disabled = false;
        saveBtn.innerHTML = 'Save Restriction';
      }
    });
  }

  // Handle Revoke Action
  document.addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-action="revoke"]');
    if (!btn) return;

    const id = btn.dataset.id;
    const name = btn.dataset.name;

    const reason = await window.promptModal({
      title: 'Revoke Watchlist Restriction',
      text: `Enter reason for revoking restriction for "${name}" (required for audit trail):`,
      inputPlaceholder: 'Reason for revocation...',
      confirmButtonText: '<i class="bi bi-shield-slash me-1"></i>Revoke Restriction',
      cancelButtonText: 'Cancel',
      isDanger: true,
      inputValidator: (val) => (!val || !val.trim()) ? 'A revocation reason is required.' : null
    });

    if (!reason || !reason.trim()) return;

    btn.disabled = true;
    try {
      const res = await window.apiFetch('watchlist.php', {
        action: 'revoke',
        id: id,
        reason: reason.trim()
      }, 'POST');

      if (res.success) {
        window.toast(res.message || 'Restriction revoked successfully', 'Revoked');
        setTimeout(() => window.location.reload(), 500);
      } else {
        window.toast(res.message || 'Failed to revoke restriction', 'Error');
        btn.disabled = false;
      }
    } catch (err) {
      window.toast(err.message, 'Error');
      btn.disabled = false;
    }
  });
});
</script>

<?php
require_once __DIR__ . '/../../includes/footer.php';
require_once __DIR__ . '/../../includes/footerscript.php';
?>

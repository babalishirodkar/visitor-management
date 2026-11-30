<?php
require_once __DIR__ . '/../../includes/helpers.php';

$id = trim($_GET['id'] ?? '');
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');

// Fetch real visitor from DB if ID is provided
$visitor = null;
if ($id !== '') {
    $visitor = get_visitor_by_id($id);
}

// Fetch categories from DB
$allCategories = get_visitor_categories();

$pageTitle = ($mode === 'view') 
    ? 'Visitor · ' . ($visitor['name'] ?? 'Details') 
    : (($mode === 'edit') ? 'Edit Visitor Profile' : 'Register New Visitor');

$activeNav = 'visitors';

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if ($mode === 'view' && $visitor): ?>
  <?php
    $actions = '<a href="' . page_url('visitors', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a> ';
    if (can('visitors', 'edit')) {
        $actions .= '<a href="' . page_url('visitors', 'add', ['id' => $visitor['code'], 'mode' => 'edit']) . '" class="btn btn-outline-slate"><i class="bi bi-pencil me-1"></i>Edit Profile</a> ';
    }
    if (can('appointments', 'create')) {
        $actions .= '<a href="' . page_url('appointments', 'add', ['mode' => 'new', 'visitor_id' => $visitor['id']]) . '" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Schedule Visit</a>';
    }

    page_header(
        $visitor['name'],
        'Visitor Profile ID: ' . $visitor['code'] . ' · ' . $visitor['company'],
        $actions,
        [
            ['label' => 'Visitor Master', 'url' => page_url('visitors', 'list')],
            ['label' => $visitor['name']]
        ]
    );
  ?>

  <?php if (!empty($visitor['is_watchlist'])): ?>
    <div class="alert alert-danger d-flex align-items-center gap-3 mb-4 shadow-sm" role="alert">
      <i class="bi bi-shield-x fs-3 text-danger flex-shrink-0"></i>
      <div>
        <h5 class="alert-heading mb-1 fw-bold">Watchlist Notice</h5>
        <p class="mb-0">This visitor matches an active entry on the site security watchlist. Heightened security verification is required before gate pass issuance.</p>
        <?php if (!empty($visitor['watchlist_reason'])): ?>
          <small class="text-danger-emphasis d-block mt-1">Reason: <?= e($visitor['watchlist_reason']) ?></small>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <div class="col-lg-8">
      <div class="detail-card mb-4">
        <div class="detail-section-title">
          <i class="bi bi-person-lines-fill text-primary"></i>
          <span>Profile Details</span>
          <?php if (!empty($visitor['is_watchlist'])): ?>
            <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-auto">
              <i class="bi bi-shield-exclamation me-1"></i>Watchlist Alert
            </span>
          <?php endif; ?>
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Full Name</span>
              <span class="detail-value fw-semibold text-dark"><?= e($visitor['name']) ?></span>
            </div>
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Company</span>
              <span class="detail-value text-dark"><?= e($visitor['company']) ?></span>
            </div>
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Category</span>
              <span class="detail-value"><span class="badge bg-light text-dark border"><?= e($visitor['category']) ?></span></span>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Phone Number</span>
              <span class="detail-value mono text-dark"><?= e($visitor['phone']) ?></span>
            </div>
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Email Address</span>
              <span class="detail-value text-dark"><?= e($visitor['email']) ?></span>
            </div>
            <div class="detail-row mb-2">
              <span class="detail-label text-muted small d-block">Total Visits</span>
              <span class="detail-value fw-bold text-primary"><?= (int)$visitor['visits'] ?> visit(s)</span>
            </div>
          </div>
          <div class="col-12 pt-2 border-top">
            <div class="row g-2">
              <div class="col-md-6">
                <span class="text-muted small d-block">ID Proof Type</span>
                <span class="fw-medium text-dark"><?= e($visitor['id_proof_type']) ?></span>
              </div>
              <div class="col-md-6">
                <span class="text-muted small d-block">Document ID Number</span>
                <span class="mono text-dark"><?= e($visitor['id_proof_number']) ?></span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="detail-card">
        <div class="detail-section-title">
          <i class="bi bi-clock-history text-primary"></i>
          <span>Site Visits History (Appointments &amp; Gate Passes)</span>
        </div>
        <div class="table-responsive">
          <table class="table-clean table">
            <thead>
              <tr>
                <th>Reference</th>
                <th>Date</th>
                <th>Type</th>
                <th>Host</th>
                <th>Purpose</th>
                <th>Site</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($visitor['history'])): ?>
                <tr>
                  <td colspan="7" class="text-center py-4 text-muted">
                    <i class="bi bi-calendar-x me-1"></i>No visit appointments recorded yet for this visitor.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($visitor['history'] as $h): ?>
                  <tr>
                    <td class="ref mono fw-medium"><?= e($h['ref']) ?></td>
                    <td><?= e($h['date']) ?><span class="table-subtext mono"><?= e($h['time']) ?></span></td>
                    <td><?= visit_type_badge($h['type'] ?? '', (int)($h['is_walkin'] ?? 0) === 1) ?></td>
                    <td><?= e($h['host']) ?></td>
                    <td><?= e($h['purpose']) ?></td>
                    <td><?= e($h['site']) ?></td>
                    <td><?= badge($h['status']) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="col-lg-4">
      <div class="pass-badge-preview">
        <div class="avatar-badge mx-auto mb-3" style="width: 64px; height: 64px; font-size: 1.5rem;">
          <?= strtoupper(substr($visitor['name'], 0, 1)) ?>
        </div>
        <h3 class="h5 fw-bold mb-1"><?= e($visitor['name']) ?></h3>
        <p class="text-muted small mb-3"><?= e($visitor['company']) ?></p>

        <div class="p-3 bg-light rounded text-start small mb-3">
          <div class="d-flex justify-content-between mb-2">
            <span class="text-muted">Master ID:</span>
            <span class="fw-bold mono text-dark"><?= e($visitor['code']) ?></span>
          </div>
          <div class="d-flex justify-content-between mb-2">
            <span class="text-muted">Category:</span>
            <span class="fw-semibold text-dark"><?= e($visitor['category']) ?></span>
          </div>
          <div class="d-flex justify-content-between mb-2">
            <span class="text-muted">Total Visits:</span>
            <span class="fw-bold text-primary"><?= (int)$visitor['visits'] ?></span>
          </div>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Last Visited:</span>
            <span class="text-dark"><?= e($visitor['last']) ?></span>
          </div>
        </div>

        <?php if (can('appointments', 'create')): ?>
        <a href="<?= page_url('appointments', 'add', ['mode' => 'new', 'visitor_id' => $visitor['id']]) ?>" class="btn btn-primary w-100 py-2 fw-semibold">
          <i class="bi bi-calendar-plus me-1"></i>Schedule New Visit
        </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

<?php elseif ($mode === 'edit' && $visitor): ?>
  <?php
    $actions = '<a href="' . page_url('visitors', 'add', ['id' => $visitor['code'], 'mode' => 'view']) . '" class="btn btn-outline-slate">Cancel</a>';
    page_header(
        'Edit Visitor · ' . $visitor['name'],
        'Update visitor contact details, company or verification documents.',
        $actions,
        [
            ['label' => 'Visitor Master', 'url' => page_url('visitors', 'list')],
            ['label' => $visitor['name'], 'url' => page_url('visitors', 'add', ['id' => $visitor['code'], 'mode' => 'view'])],
            ['label' => 'Edit']
        ]
    );
  ?>

  <form class="needs-validation" novalidate id="editVisitorForm">
    <input type="hidden" name="id" value="<?= e($visitor['id']) ?>">
    <input type="hidden" name="code" value="<?= e($visitor['code']) ?>">
    <div class="detail-card">
      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label req" for="editName">Full Name</label>
          <input type="text" class="form-control" id="editName" name="name" value="<?= e($visitor['name']) ?>" required>
        </div>
        <div class="col-md-6">
          <label class="form-label req" for="editCompany">Company</label>
          <input type="text" class="form-control" id="editCompany" name="company" value="<?= e($visitor['company']) ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label req" for="editCategory">Category</label>
          <select class="form-select" id="editCategory" name="category" required>
            <?php foreach ($allCategories as $cat): ?>
              <option value="<?= e($cat['category_name']) ?>" <?= strtolower($visitor['category']) === strtolower($cat['category_name']) ? 'selected' : '' ?>>
                <?= e($cat['category_name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-4">
          <label class="form-label req" for="editPhone">Phone Number</label>
          <input type="text" class="form-control mono" id="editPhone" name="phone" value="<?= e($visitor['phone']) ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label" for="editEmail">Email Address</label>
          <input type="email" class="form-control" id="editEmail" name="email" value="<?= e($visitor['email'] !== '—' ? $visitor['email'] : '') ?>">
        </div>
        <div class="col-md-6">
          <label class="form-label" for="editIdType">Identity Document Type</label>
          <select class="form-select" id="editIdType" name="id_type">
            <?php foreach (['Aadhaar Card / National ID', 'Driver\'s License', 'Passport', 'Company ID Card', 'Voter ID'] as $t): ?>
              <option value="<?= e($t) ?>" <?= $visitor['id_proof_type'] === $t ? 'selected' : '' ?>><?= e($t) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="editIdNumber">Document ID Number</label>
          <input type="text" class="form-control" id="editIdNumber" name="id_number" value="<?= e($visitor['id_proof_number'] !== '—' ? $visitor['id_proof_number'] : '') ?>">
        </div>
        <div class="col-12 mt-4 pt-2 border-top d-flex gap-2">
          <?php if (can('visitors', 'edit')): ?>
          <button type="submit" class="btn btn-primary px-4" id="saveEditVisitorBtn">Save Profile</button>
          <?php endif; ?>
          <a href="<?= page_url('visitors', 'add', ['id' => $visitor['code'], 'mode' => 'view']) ?>" class="btn btn-outline-slate">Cancel</a>
        </div>
      </div>
    </div>
  </form>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const editForm = document.getElementById('editVisitorForm');
      const saveBtn = document.getElementById('saveEditVisitorBtn');

      if (editForm && saveBtn) {
        editForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          if (!editForm.checkValidity()) {
            editForm.classList.add('was-validated');
            return;
          }

          const formData = new FormData(editForm);
          const payload = {};
          formData.forEach((val, key) => { payload[key] = val; });
          payload.action = 'update';

          saveBtn.disabled = true;
          saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

          try {
            const res = await window.apiFetch('visitors.php', payload, 'POST');
            if (res.success) {
              window.toast('Visitor profile updated successfully', 'Saved');
              const base = window.BASE_URL || '';
              setTimeout(() => {
                window.location.href = `${base}/pages/visitors/visitors-add.php?id=${encodeURIComponent(payload.code || payload.id)}&mode=view`;
              }, 400);
            } else {
              window.toast(res.message || 'Error updating profile', 'Error');
              saveBtn.disabled = false;
              saveBtn.innerHTML = 'Save Profile';
            }
          } catch(err) {
            window.toast(err.message, 'Error');
            saveBtn.disabled = false;
            saveBtn.innerHTML = 'Save Profile';
          }
        });
      }
    });
  </script>

<?php else: ?>
  <?php
    $actions = '<a href="' . page_url('visitors', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
    page_header(
        'Register New Visitor',
        'Create a reusable master visitor profile with verified identification documents.',
        $actions,
        [
            ['label' => 'Visitor Master', 'url' => page_url('visitors', 'list')],
            ['label' => 'New Visitor']
        ]
    );
  ?>

  <form class="needs-validation" novalidate id="newVisitorForm">
    <div class="detail-card">
      <div class="detail-section-title">
        <i class="bi bi-person-plus text-primary"></i>
        <span>Visitor Identification Details</span>
      </div>
      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label req" for="newVisName">Full Name</label>
          <input type="text" class="form-control" id="newVisName" name="name" placeholder="e.g. Meera Iyer" required autofocus>
          <div class="invalid-feedback">Please enter visitor's full name.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label req" for="newVisCompany">Company / Organization</label>
          <input type="text" class="form-control" id="newVisCompany" name="company" placeholder="e.g. Bosch Rexroth / Self" required>
          <div class="invalid-feedback">Please enter company name.</div>
        </div>
        <div class="col-md-4">
          <label class="form-label req" for="newVisCategory">Category</label>
          <select class="form-select" id="newVisCategory" name="category" required>
            <option value="">Select category...</option>
            <?php foreach ($allCategories as $cat): ?>
              <option value="<?= e($cat['category_name']) ?>"><?= e($cat['category_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="invalid-feedback">Please select a category.</div>
        </div>
        <div class="col-md-4">
          <label class="form-label req" for="newVisPhone">Mobile Phone</label>
          <input type="tel" class="form-control" id="newVisPhone" name="phone" placeholder="e.g. 98907 22314" required>
          <div class="invalid-feedback">Please enter a valid phone number.</div>
        </div>
        <div class="col-md-4">
          <label class="form-label" for="newVisEmail">Email Address</label>
          <input type="email" class="form-control" id="newVisEmail" name="email" placeholder="visitor@company.com">
        </div>
        <div class="col-md-6">
          <label class="form-label" for="newVisIdType">Identity Document Type</label>
          <select class="form-select" id="newVisIdType" name="id_type">
            <option>Aadhaar Card / National ID</option>
            <option>Driver's License</option>
            <option>Passport</option>
            <option>Company ID Card</option>
            <option>Voter ID</option>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label" for="newVisIdNumber">Document ID Number</label>
          <input type="text" class="form-control" id="newVisIdNumber" name="id_number" placeholder="e.g. XXXX-XXXX-1234">
        </div>
        <div class="col-12 mt-4 pt-2 border-top d-flex gap-2">
          <?php if (can('visitors', 'create')): ?>
          <button type="submit" class="btn btn-primary px-4 fw-semibold" id="createVisitorBtn">
            <i class="bi bi-person-check me-1"></i>Save Visitor Profile
          </button>
          <?php endif; ?>
          <a href="<?= page_url('visitors', 'list') ?>" class="btn btn-outline-slate">Cancel</a>
        </div>
      </div>
    </div>
  </form>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const newForm = document.getElementById('newVisitorForm');
      const createBtn = document.getElementById('createVisitorBtn');

      if (newForm && createBtn) {
        newForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          if (!newForm.checkValidity()) {
            newForm.classList.add('was-validated');
            return;
          }

          const formData = new FormData(newForm);
          const payload = {};
          formData.forEach((val, key) => { payload[key] = val; });
          payload.action = 'create';

          createBtn.disabled = true;
          createBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving profile…';

          try {
            const res = await window.apiFetch('visitors.php', payload, 'POST');
            if (res.success) {
              window.toast(res.message || 'Visitor profile created', 'Created');
              const base = window.BASE_URL || '';
              const code = res.data ? res.data.code : '';
              setTimeout(() => {
                if (code) {
                  window.location.href = `${base}/pages/visitors/visitors-add.php?id=${encodeURIComponent(code)}&mode=view`;
                } else {
                  window.location.href = `${base}/pages/visitors/visitors-list.php`;
                }
              }, 400);
            } else {
              if (res.existing_code) {
                const openExisting = await window.confirmModal({
                  title: 'Visitor Already Registered',
                  text: (res.message || 'A visitor with this mobile number already exists.') + '\n\nWould you like to open their existing profile?',
                  icon: 'info',
                  confirmButtonText: 'Open Profile',
                  cancelButtonText: 'Stay Here'
                });
                if (openExisting) {
                  const base = window.BASE_URL || '';
                  window.location.href = `${base}/pages/visitors/visitors-add.php?id=${encodeURIComponent(res.existing_code)}&mode=view`;
                  return;
                }
              }
              window.toast(res.message || 'Error creating profile', 'Error');
              createBtn.disabled = false;
              createBtn.innerHTML = '<i class="bi bi-person-check me-1"></i>Save Visitor Profile';
            }
          } catch (err) {
            window.toast(err.message, 'Error');
            createBtn.disabled = false;
            createBtn.innerHTML = '<i class="bi bi-person-check me-1"></i>Save Visitor Profile';
          }
        });
      }
    });
  </script>
<?php endif; ?>

<?php 
require_once __DIR__ . '/../../includes/footer.php'; 
require_once __DIR__ . '/../../includes/footerscript.php'; 
?>

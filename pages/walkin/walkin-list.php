<?php
$pageTitle = 'Walk-in registration'; 
$activeNav = 'walkin';
require_once __DIR__ . '/../../includes/helpers.php';

$allVisitors = get_all_visitors_for_search();
$allHosts = get_all_hosts();
$todayWalkins = get_today_walkins();

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

page_header('Walk-in registration', 'Register a visitor who has no appointment. The host is asked to approve before a pass is issued.');
?>
<div class="row g-3">
  <!-- Left Column: Registration Form -->
  <div class="col-xl-8">
    <form class="panel needs-validation" novalidate id="walkinForm">
      <div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2>Visitor details</h2>
        <div class="search-box" style="max-width:320px">
          <i class="bi bi-search"></i>
          <input class="form-control form-control-sm" placeholder="Find returning visitor by name/phone" list="vl" id="prefill" autocomplete="off">
          <datalist id="vl">
            <?php foreach ($allVisitors as $v): ?>
              <option value="<?= e($v['name']) ?>" label="<?= e($v['phone']) ?> · <?= e($v['company']) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </div>
      </div>

      <div class="panel-body">
        <!-- Watchlist Warning Alert (Hidden by default) -->
        <div id="watchlistAlert" class="alert alert-danger d-none align-items-start gap-2 mb-3 shadow-sm border-danger" role="alert">
          <i class="bi bi-shield-fill-x text-danger fs-4 flex-shrink-0 mt-1"></i>
          <div class="flex-grow-1">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-1">
              <strong class="text-danger fs-6"><i class="bi bi-exclamation-triangle-fill me-1"></i>SECURITY WATCHLIST WARNING</strong>
              <span class="badge bg-danger text-uppercase px-2 py-1" id="watchlistBadge">Deny Entry</span>
            </div>
            <div id="watchlistMessage" class="small text-dark mt-1"></div>
            <div class="text-muted small mt-1" id="watchlistInstructions"></div>
          </div>
        </div>

        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req" for="wName">Full name</label>
            <input class="form-control" name="name" id="wName" placeholder="e.g. Anand Kulkarni" required autofocus>
            <div class="invalid-feedback">Please enter visitor's full name.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="wCo">Company</label>
            <input class="form-control" name="company" id="wCo" placeholder="e.g. Tech Solutions / Self">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="wPhone">Phone</label>
            <input class="form-control" name="phone" id="wPhone" required inputmode="tel" placeholder="e.g. 98220 12345">
            <div class="invalid-feedback">Please enter visitor's phone number.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="wCat">Category</label>
            <select class="form-select" name="category" id="wCat" required>
              <option value="">Select category</option>
              <option value="Customer">Customer</option>
              <option value="Supplier">Supplier</option>
              <option value="Vendor">Vendor</option>
              <option value="Delivery person">Delivery person</option>
              <option value="Contractor">Contractor</option>
              <option value="Official">Official</option>
              <option value="Personal guest">Personal guest</option>
            </select>
            <div class="invalid-feedback">Please select a category.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="wVehicle">Vehicle number</label>
            <input class="form-control" name="vehicle" id="wVehicle" placeholder="e.g. MH12 AB 9988">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="wSite">Site Location</label>
            <select class="form-select" name="site" id="wSite" required>
              <?php foreach ($SITES as $site): ?>
                <option value="<?= e($site) ?>" <?= $site === $currentSite ? 'selected' : '' ?>><?= e($site) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback">Please select the site location.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="wHost">Host Employee</label>
            <select class="form-select" name="host" id="wHost" required>
              <option value="">Select Host Employee...</option>
              <?php foreach ($allHosts as $h): ?>
                <?php if ($h['site_name'] === $currentSite): ?>
                  <option value="<?= (int)$h['id'] ?>" data-dept="<?= e($h['dept_name']) ?>" data-site="<?= e($h['site_name']) ?>">
                    <?= e($h['name']) ?><?= $h['dept_name'] ? ' (' . e($h['dept_name']) . ')' : '' ?>
                  </option>
                <?php endif; ?>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback">Please select the host employee to meet.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="wDest">Destination / Department</label>
            <input class="form-control" name="destination" id="wDest" placeholder="Auto-filled from host or enter location">
          </div>
          <div class="col-12">
            <label class="form-label req" for="wPurpose">Purpose of Visit</label>
            <input class="form-control" name="purpose" id="wPurpose" placeholder="e.g. Urgent machine audit / Delivery submission" required>
            <div class="invalid-feedback">Please enter the purpose of the visit.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="wIdType">ID type</label>
            <select class="form-select" name="id_type" id="wIdType">
              <option value="">Select ID proof</option>
              <option value="Aadhaar" selected>Aadhaar</option>
              <option value="Driving licence">Driving licence</option>
              <option value="Passport">Passport</option>
              <option value="Company ID">Company ID</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="wIdNumber">ID number</label>
            <input class="form-control" name="id_number" id="wIdNumber" placeholder="e.g. XXXX-XXXX-1234">
            <div class="invalid-feedback">Please enter the ID number.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="wPhoto">Photo</label>
            <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" capture="user" class="form-control" id="wPhoto">
          </div>
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" id="ack" required checked>
              <label class="form-check-label small text-dark" for="ack">Visitor has read and accepted the site rules and safety instructions.</label>
            </div>
          </div>
        </div>
      </div>

      <div class="p-3 border-top d-flex gap-2 justify-content-end">
        <button type="button" class="btn btn-outline-slate" id="clearBtn">Clear</button>
        <?php if (can('walkin', 'create')): ?>
        <button class="btn btn-amber fw-semibold shadow-sm" type="submit" id="submitWalkinBtn">
          <i class="bi bi-send me-1"></i>Request approval
        </button>
        <?php endif; ?>
      </div>
    </form>
  </div>

  <!-- Right Column: Real-time Open Walk-ins Panel -->
  <div class="col-xl-4">
    <div class="panel mb-3">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Open walk-ins today</h2>
        <button type="button" class="btn btn-sm btn-outline-slate py-0 px-2" id="refreshWalkinsBtn" title="Refresh walk-ins list">
          <i class="bi bi-arrow-clockwise"></i>
        </button>
      </div>
      <ul class="list-group list-group-flush" id="openWalkinsList">
        <?php if (empty($todayWalkins)): ?>
          <li class="list-group-item text-center py-4 text-muted small empty-msg">
            <i class="bi bi-inbox fs-3 d-block mb-1 text-subtle"></i>
            No walk-ins registered today yet.
          </li>
        <?php else: ?>
          <?php foreach ($todayWalkins as $item): 
            $st = strtolower($item['status']);
            $isApproved = ($st === 'approved');
          ?>
            <li class="list-group-item py-3" data-ref="<?= e($item['ref']) ?>">
              <div class="d-flex justify-content-between align-items-center mb-1">
                <div>
                  <strong class="text-dark"><?= e($item['visitor']) ?></strong>
                  <span class="text-muted small ms-1">(<?= e($item['company']) ?>)</span>
                </div>
                <?= badge($item['status']) ?>
              </div>
              <div class="d-flex justify-content-between align-items-center text-muted small flex-wrap gap-1">
                <span><?= e($item['category']) ?> · <?= e($item['purpose']) ?> · <?= e($item['waiting_text']) ?></span>
                <?php if ($isApproved && can('passes', 'create')): ?>
                  <a href="<?= page_url('passes', 'add', ['ref' => $item['ref']]) ?>" class="btn btn-sm btn-primary py-0 px-2 fw-semibold">
                    <i class="bi bi-qr-code me-1"></i>Issue pass
                  </a>
                <?php endif; ?>
              </div>
              <?php if (!empty($item['rejection_reason']) && $st === 'rejected'): ?>
                <div class="text-danger small mt-1"><i class="bi bi-x-circle me-1"></i><?= e($item['rejection_reason']) ?></div>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        <?php endif; ?>
      </ul>
    </div>

    <div class="panel">
      <div class="panel-body small">
        <b class="d-block mb-1 text-dark"><i class="bi bi-info-circle text-primary me-1"></i>How walk-ins work</b>
        <ol class="mb-0 mt-2 ps-3 text-secondary">
          <li>Register the visitor with photo and ID proof.</li>
          <li>The host employee is notified instantly to approve or reject.</li>
          <li>If approved, Security issues the gate pass and badge.</li>
          <li>If rejected, the reason is logged and access is denied.</li>
        </ol>
      </div>
    </div>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  // Datasets from DB
  const visitorsData = <?= json_encode($allVisitors, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const allHostsData = <?= json_encode($allHosts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
  const currentSiteVal = <?= json_encode($currentSite) ?>;

  const prefillInput = document.getElementById('prefill');
  const wName = document.getElementById('wName');
  const wCo = document.getElementById('wCo');
  const wPhone = document.getElementById('wPhone');
  const wCat = document.getElementById('wCat');
  const wSite = document.getElementById('wSite');
  const wHost = document.getElementById('wHost');
  const wDest = document.getElementById('wDest');
  const wPurpose = document.getElementById('wPurpose');
  const wIdType = document.getElementById('wIdType');
  const wIdNumber = document.getElementById('wIdNumber');
  const wPhoto = document.getElementById('wPhoto');
  const wVehicle = document.getElementById('wVehicle');
  const walkinForm = document.getElementById('walkinForm');
  const clearBtn = document.getElementById('clearBtn');
  const submitBtn = document.getElementById('submitWalkinBtn');
  const refreshBtn = document.getElementById('refreshWalkinsBtn');
  const walkinsListEl = document.getElementById('openWalkinsList');
  const canOverrideWatchlist = <?= in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin'], true) ? 'true' : 'false' ?>;
  const wIdTypeLabel = document.querySelector('label[for="wIdType"]');
  const wIdNumberLabel = document.querySelector('label[for="wIdNumber"]');

  function syncIdProofRequirement() {
    const needsProof = wCat?.selectedOptions?.[0]?.dataset.requiresIdProof === '1';
    const matchedVisitor = visitorsData.find(visitor => visitor.phone && visitor.phone.trim() === wPhone.value.trim());
    const required = needsProof && !matchedVisitor?.id_proof_number;
    wIdType.required = required;
    wIdNumber.required = required;
    wIdTypeLabel?.classList.toggle('req', required);
    wIdNumberLabel?.classList.toggle('req', required);
  }

  async function loadWalkinOptions() {
    try {
      const result = await window.apiFetch('walkin.php', { action: 'options' }, 'GET');
      if (result.success && Array.isArray(result.data?.categories)) {
        wCat.innerHTML = '<option value="">Select category</option>' + result.data.categories.map(category =>
          `<option value="${escapeHtml(category.id)}" data-category-name="${escapeHtml(category.category_name)}" data-requires-id-proof="${Number(category.requires_id_proof) === 1 ? '1' : '0'}">${escapeHtml(category.category_name)}</option>`
        ).join('');
        syncIdProofRequirement();
      }
    } catch (err) {
      console.warn('Walk-in category options error:', err);
    }
  }
  wCat.addEventListener('change', syncIdProofRequirement);
  wPhone.addEventListener('input', syncIdProofRequirement);
  wPhone.addEventListener('change', syncIdProofRequirement);
  loadWalkinOptions();

  // Watchlist elements
  const watchlistAlert = document.getElementById('watchlistAlert');
  const watchlistMessage = document.getElementById('watchlistMessage');
  const watchlistBadge = document.getElementById('watchlistBadge');
  const watchlistInstructions = document.getElementById('watchlistInstructions');

  let activeWatchlistWarning = null;

  // 1. Prefill visitor details when selected from returning visitors
  if (prefillInput) {
    prefillInput.addEventListener('change', () => {
      const val = prefillInput.value.trim().toLowerCase();
      if (!val) return;

      const found = visitorsData.find(v => 
        (v.name && v.name.toLowerCase() === val) || 
        (v.phone && v.phone.replace(/\D/g, '') === val.replace(/\D/g, ''))
      );

      if (found) {
        wName.value = found.name || '';
        wCo.value = found.company || '';
        wPhone.value = found.phone || '';
        if (found.category && wCat) {
          for (let opt of wCat.options) {
            if ((opt.dataset.categoryName || opt.textContent).toLowerCase() === found.category.toLowerCase()) {
              wCat.value = opt.value;
              break;
            }
          }
        }
        if (found.id_proof_type && wIdType) {
          for (let opt of wIdType.options) {
            if (opt.value.toLowerCase() === found.id_proof_type.toLowerCase()) {
              wIdType.value = opt.value;
              break;
            }
          }
        }
        if (found.id_proof_number && wIdNumber) {
          wIdNumber.value = found.id_proof_number;
        }
        syncIdProofRequirement();

        window.toast(`Details pre-filled for ${found.name}`, 'Visitor Master');
        checkWatchlist(found.name, found.phone);
      }
    });
  }

  // 2. Real-time Watchlist check (debounced)
  let watchlistTimer = null;
  function triggerWatchlistCheck() {
    clearTimeout(watchlistTimer);
    watchlistTimer = setTimeout(() => {
      checkWatchlist(wName.value.trim(), wPhone.value.trim());
    }, 350);
  }

  wName.addEventListener('input', triggerWatchlistCheck);
  wName.addEventListener('blur', triggerWatchlistCheck);
  wPhone.addEventListener('input', triggerWatchlistCheck);
  wPhone.addEventListener('blur', triggerWatchlistCheck);

  async function checkWatchlist(name, phone) {
    if (!name && !phone) {
      hideWatchlistWarning();
      return;
    }

    try {
      const res = await window.apiFetch('walkin.php', {
        action: 'check_watchlist',
        name: name,
        phone: phone
      }, 'GET');

      if (res.success && res.in_watchlist && res.data) {
        showWatchlistWarning(res.data);
      } else {
        hideWatchlistWarning();
      }
    } catch (err) {
      console.warn('Watchlist check error:', err);
    }
  }

  function showWatchlistWarning(data) {
    activeWatchlistWarning = data;
    const isDeny = (data.action_to_take || '').toLowerCase() === 'deny entry';

    watchlistBadge.textContent = data.action_to_take || 'Watchlist Alert';
    watchlistBadge.className = isDeny ? 'badge bg-danger text-uppercase px-2 py-1' : 'badge bg-warning text-dark text-uppercase px-2 py-1';

    watchlistMessage.innerHTML = `<strong>${escapeHtml(data.person_name)}</strong> is flagged on the Security Watchlist.<br>
      <strong>Reason:</strong> ${escapeHtml(data.reason)} · <strong>Action required:</strong> <span class="fw-bold">${escapeHtml(data.action_to_take)}</span>`;

    watchlistInstructions.innerHTML = isDeny 
      ? '⛔ Policy specifies DENY ENTRY. Submitting this request will require exceptional host clearance.'
      : '⚠️ Policy specifies WARN ONLY. Please verify visitor photo ID and alert host upon arrival.';

    watchlistAlert.classList.remove('d-none');
    watchlistAlert.classList.add('d-flex');
  }

  function hideWatchlistWarning() {
    activeWatchlistWarning = null;
    watchlistAlert.classList.add('d-none');
    watchlistAlert.classList.remove('d-flex');
  }

  // 3. Filter hosts when site changes
  function reloadWalkinHosts(selectedSite) {
    if (!wHost) return;
    const currentVal = wHost.value;
    wHost.innerHTML = '<option value="">Select Host Employee...</option>';
    let stillMatches = false;

    allHostsData.forEach(h => {
      if (!selectedSite || h.site_name === selectedSite || String(h.site_id) === String(selectedSite)) {
        const opt = document.createElement('option');
        opt.value = h.id;
        opt.dataset.dept = h.dept_name || '';
        opt.dataset.site = h.site_name;
        opt.textContent = `${h.name}${h.dept_name ? ' (' + h.dept_name + ')' : ''}`;
        if (String(h.id) === String(currentVal)) {
          opt.selected = true;
          stillMatches = true;
        }
        wHost.appendChild(opt);
      }
    });

    if (!stillMatches) {
      wHost.value = '';
      if (wDest) wDest.value = '';
    }
  }

  if (wSite) {
    wSite.addEventListener('change', () => {
      reloadWalkinHosts(wSite.value);
    });
  }

  // 4. Auto-populate destination / department when host changes
  if (wHost && wDest) {
    wHost.addEventListener('change', () => {
      const opt = wHost.selectedOptions[0];
      const dept = (opt && opt.dataset.dept) ? opt.dataset.dept.trim() : '';
      wDest.value = dept;
    });
  }

  // 5. Clear button
  if (clearBtn) {
    clearBtn.addEventListener('click', () => {
      walkinForm.reset();
      walkinForm.classList.remove('was-validated');
      hideWatchlistWarning();
      if (prefillInput) prefillInput.value = '';
      if (wSite) {
        wSite.value = currentSiteVal;
        reloadWalkinHosts(wSite.value);
      }
    });
  }

  // 6. Submit walk-in form via AJAX
  if (walkinForm && submitBtn) {
    walkinForm.addEventListener('submit', async (e) => {
      e.preventDefault();

      if (!walkinForm.checkValidity()) {
        walkinForm.classList.add('was-validated');
        return;
      }

      let watchlistOverrideReason = '';
      if (activeWatchlistWarning && (activeWatchlistWarning.action_to_take || '').toLowerCase() === 'deny entry') {
        if (!canOverrideWatchlist) {
          window.toast(`Registration blocked: visitor is on the watchlist with Deny entry (${activeWatchlistWarning.reason}).`, 'Error');
          return;
        }
        const result = await Swal.fire({
          title: 'Security Alert: Watchlist Match',
          text: `${activeWatchlistWarning.person_name} is on the security watchlist with action "DENY ENTRY". Reason: ${activeWatchlistWarning.reason}`,
          input: 'textarea',
          inputLabel: 'Required override reason',
          inputPlaceholder: 'Enter why registration is being allowed',
          inputValidator: value => value.trim() ? undefined : 'An override reason is required.',
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: 'Proceed Anyway',
          cancelButtonText: 'Cancel Registration'
        });
        if (!result.isConfirmed) return;
        watchlistOverrideReason = result.value.trim();
      }

      const formData = new FormData(walkinForm);
      const payload = {};
      formData.forEach((val, key) => { if (!(val instanceof File)) payload[key] = val; });
      payload.action = 'create';
      payload.override_reason = watchlistOverrideReason;
      let requestData = payload;
      if (wPhoto?.files?.length) {
        formData.set('action', 'create');
        formData.set('override_reason', watchlistOverrideReason);
        requestData = formData;
      }

      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Requesting approval…';

      try {
        const res = await window.apiFetch('walkin.php', requestData, 'POST');

        if (res.success && res.data) {
          window.toast(res.message || 'Walk-in registered – host notified for approval', 'Registered');
          walkinForm.reset();
          walkinForm.classList.remove('was-validated');
          hideWatchlistWarning();
          if (prefillInput) prefillInput.value = '';
          if (wSite) {
            wSite.value = currentSiteVal;
            reloadWalkinHosts(wSite.value);
          }

          // Reload today's walk-ins live
          await loadTodayWalkins();
        } else {
          window.toast(res.message || 'Error registering walk-in', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="bi bi-send me-1"></i>Request approval';
      }
    });
  }

  // 6. Refresh button for today's walk-ins
  if (refreshBtn) {
    refreshBtn.addEventListener('click', () => {
      refreshBtn.querySelector('i').classList.add('spin-icon');
      loadTodayWalkins().finally(() => {
        setTimeout(() => refreshBtn.querySelector('i').classList.remove('spin-icon'), 500);
      });
    });
  }

  // 7. Load today's walk-ins via AJAX
  async function loadTodayWalkins() {
    try {
      const res = await window.apiFetch('walkin.php', { action: 'today' }, 'GET');
      if (res.success && Array.isArray(res.data)) {
        renderTodayWalkins(res.data);
      }
    } catch (err) {
      console.warn('Failed to reload today walk-ins:', err);
    }
  }

  function getBadgeHtml(status) {
    const s = String(status || '').toLowerCase();
    let cls = 'status-neutral', icon = 'record-fill';
    if (['approved', 'checked in', 'valid', 'active'].includes(s)) { cls = 'status-ok'; icon = 'check-circle-fill'; }
    else if (['pending approval', 'pending', 'info requested'].includes(s)) { cls = 'status-warn'; icon = 'hourglass-split'; }
    else if (s === 'rescheduled') { cls = 'status-info'; icon = 'calendar-range'; }
    else if (['cancelled', 'checked out'].includes(s)) { cls = 'status-neutral'; icon = 'x-circle'; }
    else if (['rejected', 'no-show', 'expired', 'blocked'].includes(s)) { cls = 'status-bad'; icon = 'x-circle-fill'; }

    return `<span class="status-badge ${cls}"><i class="bi bi-${icon}"></i>${escapeHtml(status)}</span>`;
  }

  function renderTodayWalkins(items) {
    if (!walkinsListEl) return;

    if (!items || items.length === 0) {
      walkinsListEl.innerHTML = `<li class="list-group-item text-center py-4 text-muted small"><i class="bi bi-inbox fs-3 d-block mb-1 text-subtle"></i>No walk-ins registered today yet.</li>`;
      return;
    }

    const base = window.BASE_URL || '';
    const canIssuePass = <?= can('passes', 'create') ? 'true' : 'false' ?>;
    let html = '';
    items.forEach(item => {
      const st = (item.status || '').toLowerCase();
      const isApproved = (st === 'approved');
      const passUrl = `${base}/pages/passes/passes-add.php?ref=${encodeURIComponent(item.ref)}`;

      html += `<li class="list-group-item py-3" data-ref="${escapeHtml(item.ref)}">
        <div class="d-flex justify-content-between align-items-center mb-1">
          <div>
            <strong class="text-dark">${escapeHtml(item.visitor)}</strong>
            <span class="text-muted small ms-1">(${escapeHtml(item.company)})</span>
          </div>
          ${getBadgeHtml(item.status)}
        </div>
        <div class="d-flex justify-content-between align-items-center text-muted small flex-wrap gap-1">
          <span>${escapeHtml(item.category)} · ${escapeHtml(item.purpose)} · ${escapeHtml(item.waiting_text)}</span>
          ${(isApproved && canIssuePass) ? `<a href="${passUrl}" class="btn btn-sm btn-primary py-0 px-2 fw-semibold"><i class="bi bi-qr-code me-1"></i>Issue pass</a>` : ''}
        </div>
        ${item.rejection_reason && st === 'rejected' ? `<div class="text-danger small mt-1"><i class="bi bi-x-circle me-1"></i>${escapeHtml(item.rejection_reason)}</div>` : ''}
      </li>`;
    });

    walkinsListEl.innerHTML = html;
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
});
</script>
<?php 
require_once __DIR__ . '/../../includes/footerscript.php'; 
?>

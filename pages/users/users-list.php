<?php
$pageTitle = 'Users & permissions'; 
$activeNav = 'users';

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

// Check permissions
$canWrite = in_array($currentRole, ['super_admin', 'org_admin'], true);
$isActorSuperAdmin = ($currentRole === 'super_admin');

// Load API and metadata
require_once __DIR__ . '/../../api/users.php';
require_once __DIR__ . '/../../api/permissions.php';

$userApi = new UsersApi(get_db());
$usersList = $userApi->listUsers()['data'] ?? [];
$meta = $userApi->getMeta()['data'] ?? [];
$allSites = $meta['sites'] ?? [];
$allRoles = $meta['roles'] ?? [];
$allDepts = $meta['departments'] ?? [];

// Roles & Permissions tab initial state
$permApi = new PermissionsApi(get_db());
$initialRole = 'super_admin';
$initialPermsData = $permApi->getPermissions(['role' => $initialRole]);
$permRows = $initialPermsData['permissions'] ?? [];

// Page actions
$headerActions = '';
if ($canWrite) {
    $headerActions = action_btn('Import employees', 'upload', 'impModal', 'btn-outline-ink') . 
                     action_btn('Add user', 'plus-lg', 'userModal');
}
page_header(
    'Users & permissions', 
    'Employees, roles and what each role can do. Final role names and approval delegation are confirmed with the client.', 
    $headerActions
);
?>

<div class="panel">
  <ul class="nav nav-tabs-x nav-tabs px-3 pt-1">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#uList">Employees &amp; users</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#uRoles">Roles &amp; permissions</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#uAct">Login activity</button></li>
  </ul>
  <div class="tab-content">
    
    <!-- Tab 1: Employees & users -->
    <div class="tab-pane fade show active" id="uList">
      
      <!-- Table Filter Bar: Search + Role + Site + Status filters -->
      <div class="table-filter-bar d-flex flex-wrap align-items-center gap-2 justify-content-between p-3 border-bottom">
        <div class="table-filter-search flex-grow-1" style="max-width: 320px;">
          <i class="bi bi-search" aria-hidden="true"></i>
          <input type="search" class="form-control" id="userSearchInput" placeholder="Search name, ID or department" aria-label="Search name, ID or department">
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2 ms-auto">
          <select class="form-select form-select-sm w-auto" id="userRoleFilter" aria-label="Filter by role">
            <option value="">All roles</option>
            <?php foreach ($allRoles as $r): ?>
              <option value="<?= e($r['role_key']) ?>"><?= e($r['role_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <select class="form-select form-select-sm w-auto" id="userSiteFilter" aria-label="Filter by site">
            <option value="">All sites</option>
            <?php foreach ($allSites as $s): ?>
              <option value="<?= e($s['site_name']) ?>"><?= e($s['site_name']) ?></option>
            <?php endforeach; ?>
          </select>
          <select class="form-select form-select-sm w-auto" id="userStatusFilter" aria-label="Filter by status">
            <option value="">All status</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
          </select>
          <button type="button" class="btn btn-sm btn-outline-slate" id="resetUserFiltersBtn" title="Reset filters">
            <i class="bi bi-arrow-counterclockwise"></i>
          </button>
        </div>
      </div>

      <!-- Users Table -->
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="userTable">
          <thead>
            <tr>
              <th>ID</th>
              <th>Name</th>
              <th>Department</th>
              <th>Role</th>
              <th>Site</th>
              <th>Status</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody id="userTableBody">
            <?php if (empty($usersList)): ?>
              <tr id="noUsersRow">
                <td colspan="7" class="text-center py-4 text-muted">No employees or users found.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($usersList as $u): ?>
                <tr data-id="<?= $u['id'] ?>" 
                    data-role="<?= e($u['role_key']) ?>" 
                    data-site="<?= e($u['site_name']) ?>" 
                    data-status="<?= $u['is_active'] ? 'active' : 'inactive' ?>"
                    data-search="<?= e(strtolower($u['name'] . ' ' . $u['employee_id'] . ' ' . $u['dept_name'] . ' ' . $u['email'])) ?>">
                  <td class="mono fw-semibold"><?= e($u['employee_id'] ?: '—') ?></td>
                  <td>
                    <div class="fw-semibold text-dark"><?= e($u['name']) ?></div>
                    <div class="sub small text-muted"><?= e($u['designation'] ?: '—') ?></div>
                  </td>
                  <td><?= e($u['dept_name']) ?></td>
                  <td><span class="badge bg-light text-dark border"><?= e($u['role_name']) ?></span></td>
                  <td><?= e($u['site_name']) ?></td>
                  <td><?= badge($u['is_active'] ? 'Active' : 'Inactive') ?></td>
                  <td class="text-end">
                    <?php if ($canWrite): ?>
                      <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                        <button type="button" class="btn-action-icon edit edit-user-btn" data-id="<?= $u['id'] ?>" title="Edit user" data-bs-toggle="tooltip">
                          <i class="bi bi-pencil"></i>
                        </button>
                        <div class="form-check form-switch d-inline-block ms-1" title="<?= $u['is_active'] ? 'Deactivate user' : 'Activate user' ?>">
                          <input class="form-check-input toggle-user-switch" type="checkbox" role="switch" <?= $u['is_active'] ? 'checked' : '' ?> data-id="<?= $u['id'] ?>" data-name="<?= e($u['name']) ?>" <?= ($u['role_key'] === 'super_admin' && !$isActorSuperAdmin) ? 'disabled title="Only Super Admin may modify Super Admin"' : '' ?>>
                        </div>
                      </div>
                    <?php else: ?>
                      <span class="badge bg-light text-muted border">Read-only</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tab 2: Roles & permissions (Unchanged) -->
    <div class="tab-pane fade" id="uRoles"><div class="panel-body">
      <div class="d-flex gap-2 align-items-center mb-3 flex-wrap">
        <label class="form-label m-0 fw-semibold" for="permRoleSelect">Role</label>
        <select class="form-select w-auto" id="permRoleSelect">
          <?php foreach ($ROLES as $rk => $rName): ?>
            <option value="<?= e($rk) ?>" <?= $rk === $initialRole ? 'selected' : '' ?>><?= e($rName) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="small text-muted ms-auto" id="permNotice">
          <i class="bi bi-shield-lock me-1"></i>Super Admin permissions are fixed and cannot be modified.
        </span>
      </div>
      <div class="table-responsive">
        <table class="table perm-grid table-hover align-middle" id="permTable">
          <thead>
            <tr>
              <th>Area</th>
              <th class="text-center">View</th>
              <th class="text-center">Create</th>
              <th class="text-center">Edit</th>
              <th class="text-center">Approve</th>
              <th class="text-center">Cancel</th>
              <th class="text-center">Export</th>
            </tr>
          </thead>
          <tbody id="permGridBody">
            <?php foreach ($permRows as $pr): 
              $locked = !empty($pr['locked']);
            ?>
              <tr data-module="<?= e($pr['module_key']) ?>">
                <td class="fw-semibold text-dark"><?= e($pr['module_name']) ?></td>
                <td class="text-center">
                  <input class="form-check-input perm-view" type="checkbox" <?= $pr['can_view'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> View">
                </td>
                <td class="text-center">
                  <input class="form-check-input perm-create" type="checkbox" <?= $pr['can_create'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> Create">
                </td>
                <td class="text-center">
                  <input class="form-check-input perm-edit" type="checkbox" <?= $pr['can_edit'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> Edit">
                </td>
                <td class="text-center">
                  <input class="form-check-input perm-approve" type="checkbox" <?= $pr['can_approve'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> Approve">
                </td>
                <td class="text-center">
                  <input class="form-check-input perm-cancel" type="checkbox" <?= $pr['can_cancel'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> Cancel">
                </td>
                <td class="text-center">
                  <input class="form-check-input perm-export" type="checkbox" <?= $pr['can_export'] ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($pr['module_name']) ?> Export">
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="d-flex align-items-center gap-2 mt-3">
        <button class="btn btn-ink" id="savePermissionsBtn" <?= !$isActorSuperAdmin ? 'disabled title="Only Super Admin may modify permissions"' : ($initialRole === 'super_admin' ? 'disabled' : '') ?>>
          Save permissions
        </button>
      </div>
    </div></div>

    <!-- Tab 3: Login activity (Unchanged) -->
    <div class="tab-pane fade" id="uAct"><div class="table-responsive"><table class="table"><thead><tr><th>Time</th><th>User</th><th>Event</th><th>IP address</th></tr></thead><tbody>
      <tr><td class="mono">10:02</td><td>Vikram Shah</td><td>Signed in</td><td class="mono">10.4.2.18</td></tr><tr><td class="mono">09:41</td><td>A. Jadhav</td><td>Signed in (Gate 2)</td><td class="mono">10.4.9.4</td></tr><tr><td class="mono">09:12</td><td>Unknown</td><td><?= badge('Blocked') ?> Failed sign-in ×3</td><td class="mono">103.21.4.77</td></tr></tbody></table></div></div>
  </div>
</div>

<!-- =========================================================================
     MODAL: Add / Edit User
     ========================================================================= -->
<div class="modal fade" id="userModal" tabindex="-1" aria-hidden="true" aria-labelledby="userModalTitle">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content needs-validation" id="userForm" novalidate>
      <input type="hidden" id="userId" name="id" value="">
      <div class="modal-header">
        <h2 id="userModalTitle" class="modal-title h5 mb-0 fw-semibold">Add user</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label req" for="userEmployeeId">Employee ID</label>
            <input type="text" class="form-control" id="userEmployeeId" name="employee_id" placeholder="e.g. E-1042" required>
            <div class="invalid-feedback">Employee ID is required.</div>
          </div>
          <div class="col-md-8">
            <label class="form-label req" for="userName">Full name</label>
            <input type="text" class="form-control" id="userName" name="name" placeholder="First and last name" required>
            <div class="invalid-feedback">Full name is required.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="userDesignation">Designation</label>
            <input type="text" class="form-control" id="userDesignation" name="designation" placeholder="e.g. Projects Manager">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="userSiteId">Site location</label>
            <select class="form-select" id="userSiteId" name="site_id" required>
              <option value="">Select site</option>
              <?php foreach ($allSites as $s): ?>
                <option value="<?= $s['id'] ?>"><?= e($s['site_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback">Please select a site.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="userDeptId">Department</label>
            <select class="form-select" id="userDeptId" name="dept_id">
              <option value="">Select department</option>
              <?php foreach ($allDepts as $d): ?>
                <option value="<?= $d['id'] ?>"><?= e($d['dept_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <!-- <div class="form-text small text-muted">Organization department</div> -->
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="userEmail">Email address</label>
            <input type="email" class="form-control" id="userEmail" name="email" placeholder="user@company.com" required>
            <div class="invalid-feedback">Valid email address is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="userPhone">Phone number</label>
            <input type="tel" class="form-control" id="userPhone" name="phone" placeholder="+91 98765 43210">
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="userRoleId">Role</label>
            <select class="form-select" id="userRoleId" name="role_id" required>
              <option value="">Select role</option>
              <?php foreach ($allRoles as $r): ?>
                <?php if ($currentRole === 'org_admin' && $r['role_key'] === 'super_admin') continue; ?>
                <option value="<?= $r['id'] ?>" data-key="<?= e($r['role_key']) ?>"><?= e($r['role_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback">Please select a role.</div>
          </div>
          <div class="col-md-6 d-flex align-items-center mt-4">
            <div class="form-check form-switch pt-2">
              <input class="form-check-input" type="checkbox" checked id="userIsActive" name="is_active">
              <label class="form-check-label fw-semibold" for="userIsActive">Active account</label>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer d-flex justify-content-between align-items-center">
        <div id="modalResetPassWrapper" style="display: none;">
          <button type="button" class="btn btn-outline-warning btn-sm" id="modalResetPassBtn">
            <i class="bi bi-key me-1"></i> Reset password
          </button>
        </div>
        <div class="d-flex gap-2 ms-auto">
          <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary" id="saveUserBtn">Save user</button>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- =========================================================================
     MODAL: Display Temporary Password Once
     ========================================================================= -->
<div class="modal fade" id="tempPasswordModal" tabindex="-1" aria-hidden="true" aria-labelledby="tempPassTitle">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content shadow border-0">
      <div class="modal-header bg-success-subtle text-success-emphasis border-0 py-3">
        <h5 id="tempPassTitle" class="modal-title fw-bold d-flex align-items-center gap-2 mb-0">
          <i class="bi bi-shield-lock-fill"></i> Temporary Password Generated
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4 text-center">
        <p class="text-muted small mb-3">
          A temporary password was generated for <strong id="tempPassUserName">the user</strong>.
          Share this password securely with the employee. <br><span class="text-danger fw-semibold">It will never be displayed or stored in plain text again.</span>
        </p>
        <div class="input-group input-group-lg my-3">
          <input type="text" class="form-control font-monospace text-center fw-bold fs-5 bg-light" id="tempPassDisplay" readonly>
          <button class="btn btn-outline-primary" type="button" id="copyTempPassBtn">
            <i class="bi bi-clipboard me-1"></i> Copy
          </button>
        </div>
        <div id="copySuccessMsg" class="text-success small fw-semibold" style="display: none;">
          <i class="bi bi-check2-circle me-1"></i> Copied to clipboard!
        </div>
      </div>
      <div class="modal-footer border-0 bg-light py-2">
        <button type="button" class="btn btn-primary px-4 w-100" data-bs-dismiss="modal">Done</button>
      </div>
    </div>
  </div>
</div>

<!-- =========================================================================
     MODAL: Import Employees
     ========================================================================= -->
<div class="modal fade" id="impModal" tabindex="-1" aria-hidden="true" aria-labelledby="impModalTitle">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form class="modal-content" id="importForm" enctype="multipart/form-data">
      <div class="modal-header">
        <h5 id="impModalTitle" class="modal-title fw-semibold">Import employees</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="d-flex justify-content-between align-items-center mb-3 p-3 bg-light rounded border flex-wrap gap-2">
          <div>
            <span class="fw-semibold text-dark d-block">CSV file format</span>
            <span class="text-muted small">Columns: <code>employee_id, name, email, phone, designation, role_key, site_code, department</code></span>
          </div>
          <a href="<?= url('api/index.php?resource=users&action=download_template') ?>" class="btn btn-sm btn-outline-ink" id="downloadTemplateBtn">
            <i class="bi bi-download me-1"></i> Download template
          </a>
        </div>
        
        <div class="mb-3">
          <label class="form-label req fw-semibold" for="csvFileInput">Select CSV file</label>
          <input type="file" class="form-control" id="csvFileInput" name="file" accept=".csv" required>
          <p class="small text-secondary mt-1 mb-0">Role keys and site codes must match existing records in the database. Valid rows will be imported and errors reported.</p>
        </div>

        <div id="importResultsArea" class="mt-3" style="display: none;">
          <!-- Validation results injected here -->
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-primary" id="startImportBtn">
          <i class="bi bi-upload me-1"></i> Import employees
        </button>
      </div>
    </form>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
  // Global Data
  const allDepartments = <?= json_encode($allDepts) ?>;
  const canWrite = <?= $canWrite ? 'true' : 'false' ?>;
  const isActorSuperAdmin = <?= $isActorSuperAdmin ? 'true' : 'false' ?>;

  // Modals & Elements
  const userModalEl = document.getElementById('userModal');
  const userModal = userModalEl ? new bootstrap.Modal(userModalEl) : null;
  const tempPassModalEl = document.getElementById('tempPasswordModal');
  const tempPassModal = tempPassModalEl ? new bootstrap.Modal(tempPassModalEl) : null;
  const impModalEl = document.getElementById('impModal');
  const impModal = impModalEl ? new bootstrap.Modal(impModalEl) : null;

  const userForm = document.getElementById('userForm');
  const userModalTitle = document.getElementById('userModalTitle');
  const userIdInput = document.getElementById('userId');
  const userSiteSelect = document.getElementById('userSiteId');
  const userDeptSelect = document.getElementById('userDeptId');
  const userTableBody = document.getElementById('userTableBody');

  // Search & Filter controls
  const searchInput = document.getElementById('userSearchInput');
  const roleFilter = document.getElementById('userRoleFilter');
  const siteFilter = document.getElementById('userSiteFilter');
  const statusFilter = document.getElementById('userStatusFilter');
  const resetFiltersBtn = document.getElementById('resetUserFiltersBtn');

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // Populate departments dropdown (organization-wide)
  function initDepartmentsDropdown(selectedDeptId = null) {
    if (!userDeptSelect) return;
    userDeptSelect.innerHTML = '<option value="">Select department</option>';
    allDepartments.forEach(d => {
      const opt = document.createElement('option');
      opt.value = d.id;
      opt.textContent = d.dept_name;
      if (selectedDeptId && String(d.id) === String(selectedDeptId)) {
        opt.selected = true;
      }
      userDeptSelect.appendChild(opt);
    });
  }

  // Initialize departments dropdown on load
  initDepartmentsDropdown();

  // Render Table Rows
  function renderUserRows(users) {
    if (!userTableBody) return;
    if (!users || users.length === 0) {
      userTableBody.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted">No employees or users found matching the criteria.</td></tr>';
      return;
    }

    userTableBody.innerHTML = users.map(u => {
      const isSuper = (u.role_key === 'super_admin');
      const switchDisabled = (isSuper && !isActorSuperAdmin) ? 'disabled title="Only Super Admin may modify Super Admin"' : '';
      const badgeHtml = u.is_active ? '<span class="badge bg-success-subtle text-success border border-success-subtle">Active</span>' : '<span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle">Inactive</span>';

      let actionsHtml = '<span class="badge bg-light text-muted border">Read-only</span>';
      if (canWrite) {
        actionsHtml = `
          <div class="d-inline-flex gap-1 align-items-center justify-content-end">
            <button type="button" class="btn-action-icon edit edit-user-btn" data-id="${u.id}" title="Edit user" data-bs-toggle="tooltip">
              <i class="bi bi-pencil"></i>
            </button>
            <div class="form-check form-switch d-inline-block ms-1" title="${u.is_active ? 'Deactivate user' : 'Activate user'}">
              <input class="form-check-input toggle-user-switch" type="checkbox" role="switch" ${u.is_active ? 'checked' : ''} data-id="${u.id}" data-name="${escapeHtml(u.name)}" ${switchDisabled}>
            </div>
          </div>
        `;
      }

      return `
        <tr data-id="${u.id}" 
            data-role="${escapeHtml(u.role_key)}" 
            data-site="${escapeHtml(u.site_name)}" 
            data-status="${u.is_active ? 'active' : 'inactive'}"
            data-search="${escapeHtml((u.name + ' ' + (u.employee_id || '') + ' ' + (u.dept_name || '') + ' ' + u.email).toLowerCase())}">
          <td class="mono fw-semibold">${escapeHtml(u.employee_id || '—')}</td>
          <td>
            <div class="fw-semibold text-dark">${escapeHtml(u.name)}</div>
            <div class="sub small text-muted">${escapeHtml(u.designation || '—')}</div>
          </td>
          <td>${escapeHtml(u.dept_name || '—')}</td>
          <td><span class="badge bg-light text-dark border">${escapeHtml(u.role_name)}</span></td>
          <td>${escapeHtml(u.site_name || 'Unassigned')}</td>
          <td>${badgeHtml}</td>
          <td class="text-end">${actionsHtml}</td>
        </tr>
      `;
    }).join('');

    // Re-init tooltips
    if (window.bootstrap && bootstrap.Tooltip) {
      userTableBody.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => new bootstrap.Tooltip(el));
    }
  }

  // Reload Users List from API
  async function reloadUsersList() {
    try {
      const res = await window.apiFetch('users.php', {
        action: 'list',
        search: searchInput ? searchInput.value.trim() : '',
        role_key: roleFilter ? roleFilter.value : '',
        site_id: siteFilter ? siteFilter.value : '',
        status: statusFilter ? statusFilter.value : ''
      }, 'GET');
      if (res.success && res.data) {
        renderUserRows(res.data);
      }
    } catch (err) {
      window.toast(err.message || 'Failed to load users list', 'Error');
    }
  }

  // Filter & Search Event Handlers
  let searchTimer = null;
  if (searchInput) {
    searchInput.addEventListener('input', () => {
      clearTimeout(searchTimer);
      searchTimer = setTimeout(reloadUsersList, 250);
    });
  }
  if (roleFilter) roleFilter.addEventListener('change', reloadUsersList);
  if (siteFilter) siteFilter.addEventListener('change', reloadUsersList);
  if (statusFilter) statusFilter.addEventListener('change', reloadUsersList);

  if (resetFiltersBtn) {
    resetFiltersBtn.addEventListener('click', () => {
      if (searchInput) searchInput.value = '';
      if (roleFilter) roleFilter.value = '';
      if (siteFilter) siteFilter.value = '';
      if (statusFilter) statusFilter.value = '';
      reloadUsersList();
    });
  }

  // Add User Button (reset modal for new user)
  const addBtn = document.querySelector('[data-bs-target="#userModal"]');
  if (addBtn) {
    addBtn.addEventListener('click', () => {
      if (!userForm) return;
      userForm.reset();
      userIdInput.value = '';
      userModalTitle.textContent = 'Add user';
      document.getElementById('userIsActive').checked = true;
      const resetWrap = document.getElementById('modalResetPassWrapper');
      if (resetWrap) resetWrap.style.display = 'none';
      initDepartmentsDropdown();
    });
  }

  // Edit User Handler
  if (userTableBody) {
    userTableBody.addEventListener('click', async (e) => {
      const editBtn = e.target.closest('.edit-user-btn');
      if (editBtn) {
        const id = editBtn.dataset.id;
        try {
          const res = await window.apiFetch('users.php', { action: 'get', id: id }, 'GET');
          if (res.success && res.data) {
            const u = res.data;
            userIdInput.value = u.id;
            document.getElementById('userEmployeeId').value = u.employee_id || '';
            document.getElementById('userName').value = u.name || '';
            document.getElementById('userDesignation').value = u.designation || '';
            document.getElementById('userSiteId').value = u.site_id || '';
            initDepartmentsDropdown(u.dept_id);
            document.getElementById('userEmail').value = u.email || '';
            document.getElementById('userPhone').value = u.phone || '';
            document.getElementById('userRoleId').value = u.role_id || '';
            document.getElementById('userIsActive').checked = (u.is_active === 1);

            const resetWrap = document.getElementById('modalResetPassWrapper');
            if (resetWrap) {
              resetWrap.style.display = (u.role_key === 'super_admin' && !isActorSuperAdmin) ? 'none' : 'block';
            }

            userModalTitle.textContent = 'Edit user';
            userModal.show();
          } else {
            window.toast(res.message || 'Failed to fetch user details', 'Error');
          }
        } catch (err) {
          window.toast(err.message, 'Error');
        }
        return;
      }

      // Toggle Switch Handler
      const toggleSwitch = e.target.closest('.toggle-user-switch');
      if (toggleSwitch) {
        const id = toggleSwitch.dataset.id;
        const name = toggleSwitch.dataset.name || 'User';
        const isChecked = toggleSwitch.checked;

        try {
          const res = await window.apiFetch('users.php', {
            action: 'toggle_status',
            id: id,
            is_active: isChecked ? 1 : 0
          }, 'POST');

          if (res.success) {
            window.toast(res.message || `${name} status updated`, 'Success');
            reloadUsersList();
          } else {
            // Revert switch on failure
            toggleSwitch.checked = !isChecked;
            window.toast(res.message || 'Failed to update status', 'Error');
          }
        } catch (err) {
          toggleSwitch.checked = !isChecked;
          window.toast(err.message, 'Error');
        }
      }
    });
  }

  // Modal Reset Password Button
  const modalResetPassBtn = document.getElementById('modalResetPassBtn');
  if (modalResetPassBtn) {
    modalResetPassBtn.addEventListener('click', async () => {
      const id = userIdInput.value;
      const name = document.getElementById('userName').value.trim() || 'this user';
      if (!id) return;
      if (!confirm(`Are you sure you want to reset the password for ${name}? A new temporary password will be generated.`)) {
        return;
      }

      modalResetPassBtn.disabled = true;
      modalResetPassBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Resetting…';

      try {
        const res = await window.apiFetch('users.php', { action: 'reset_password', id: id }, 'POST');
        if (res.success && res.temp_password) {
          userModal.hide();
          document.getElementById('tempPassUserName').textContent = name;
          document.getElementById('tempPassDisplay').value = res.temp_password;
          document.getElementById('copySuccessMsg').style.display = 'none';
          tempPassModal.show();
        } else {
          window.toast(res.message || 'Failed to reset password', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        modalResetPassBtn.disabled = false;
        modalResetPassBtn.innerHTML = '<i class="bi bi-key me-1"></i> Reset password';
      }
    });
  }

  // Copy Temp Password Button
  const copyBtn = document.getElementById('copyTempPassBtn');
  if (copyBtn) {
    copyBtn.addEventListener('click', async () => {
      const passInput = document.getElementById('tempPassDisplay');
      if (!passInput) return;
      try {
        await navigator.clipboard.writeText(passInput.value);
        const msg = document.getElementById('copySuccessMsg');
        if (msg) msg.style.display = 'block';
      } catch (err) {
        passInput.select();
        document.execCommand('copy');
        const msg = document.getElementById('copySuccessMsg');
        if (msg) msg.style.display = 'block';
      }
    });
  }

  // Save User Form Submit
  if (userForm) {
    userForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!userForm.checkValidity()) {
        userForm.classList.add('was-validated');
        return;
      }

      const isEdit = !!userIdInput.value;
      const payload = {
        action: isEdit ? 'update' : 'add',
        id: userIdInput.value,
        employee_id: document.getElementById('userEmployeeId').value.trim(),
        name: document.getElementById('userName').value.trim(),
        designation: document.getElementById('userDesignation').value.trim(),
        site_id: document.getElementById('userSiteId').value,
        dept_id: document.getElementById('userDeptId').value,
        email: document.getElementById('userEmail').value.trim(),
        phone: document.getElementById('userPhone').value.trim(),
        role_id: document.getElementById('userRoleId').value,
        is_active: document.getElementById('userIsActive').checked ? 1 : 0
      };

      const saveBtn = document.getElementById('saveUserBtn');
      if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
      }

      try {
        const res = await window.apiFetch('users.php', payload, 'POST');
        if (res.success) {
          userModal.hide();
          window.toast(res.message || 'User saved successfully', 'Success');
          reloadUsersList();

          // If new user was created, show the temporary password modal!
          if (!isEdit && res.temp_password) {
            document.getElementById('tempPassUserName').textContent = payload.name;
            document.getElementById('tempPassDisplay').value = res.temp_password;
            document.getElementById('copySuccessMsg').style.display = 'none';
            tempPassModal.show();
          }
        } else {
          window.toast(res.message || 'Failed to save user', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        if (saveBtn) {
          saveBtn.disabled = false;
          saveBtn.innerHTML = 'Save user';
        }
      }
    });
  }

  // Import Employees Form Submit
  const importForm = document.getElementById('importForm');
  const importResultsArea = document.getElementById('importResultsArea');
  const startImportBtn = document.getElementById('startImportBtn');

  if (importForm) {
    importForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fileInput = document.getElementById('csvFileInput');
      if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
        window.toast('Please select a CSV file to upload', 'Warning');
        return;
      }

      const formData = new FormData();
      formData.append('resource', 'users');
      formData.append('action', 'import');
      formData.append('file', fileInput.files[0]);

      if (startImportBtn) {
        startImportBtn.disabled = true;
        startImportBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing…';
      }

      try {
        const response = await fetch('<?= url("api/index.php") ?>', {
          method: 'POST',
          body: formData
        });
        const res = await response.json();

        if (res.success) {
          reloadUsersList();
          importResultsArea.style.display = 'block';

          let resultHtml = `
            <div class="alert alert-${res.failed_count > 0 ? 'warning' : 'success'} d-flex align-items-center gap-2 mb-3">
              <i class="bi bi-${res.failed_count > 0 ? 'exclamation-circle' : 'check-circle'}-fill fs-5"></i>
              <div>
                <strong>${res.imported_count} employees imported successfully.</strong>
                ${res.failed_count > 0 ? `<span>(${res.failed_count} rows skipped due to errors)</span>` : ''}
              </div>
            </div>
          `;

          if (res.errors && res.errors.length > 0) {
            resultHtml += `
              <div class="table-responsive border rounded" style="max-height: 240px; overflow-y: auto;">
                <table class="table table-sm table-striped mb-0">
                  <thead class="table-light">
                    <tr>
                      <th style="width: 60px;">Row</th>
                      <th>Employee ID</th>
                      <th>Name</th>
                      <th>Errors</th>
                    </tr>
                  </thead>
                  <tbody>
                    ${res.errors.map(err => `
                      <tr>
                        <td class="mono fw-semibold">${err.row}</td>
                        <td class="mono">${escapeHtml(err.employee_id || '—')}</td>
                        <td>${escapeHtml(err.name || '—')}</td>
                        <td class="text-danger small">${escapeHtml(err.error || err.errors.join('; '))}</td>
                      </tr>
                    `).join('')}
                  </tbody>
                </table>
              </div>
            `;
          }

          importResultsArea.innerHTML = resultHtml;
          window.toast(res.message || 'Import process completed', 'Success');
        } else {
          window.toast(res.message || 'Failed to import CSV file', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        if (startImportBtn) {
          startImportBtn.disabled = false;
          startImportBtn.innerHTML = '<i class="bi bi-upload me-1"></i> Import employees';
        }
      }
    });
  }

  // =========================================================================
  // TAB 2: Roles & Permissions Handlers (Preserved from original implementation)
  // =========================================================================
  const roleSelect = document.getElementById('permRoleSelect');
  const savePermBtn = document.getElementById('savePermissionsBtn');
  const noticeEl = document.getElementById('permNotice');
  const tbody = document.getElementById('permGridBody');

  if (roleSelect && tbody) {
    roleSelect.addEventListener('change', async () => {
      const selectedRole = roleSelect.value;
      if (savePermBtn) {
        savePermBtn.disabled = true;
        savePermBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading…';
      }

      try {
        const res = await window.apiFetch('permissions.php', { action: 'get', role_key: selectedRole }, 'GET');
        if (res.success && res.permissions) {
          tbody.innerHTML = '';
          const isTargetSuper = res.is_super_admin;
          res.permissions.forEach(p => {
            const tr = document.createElement('tr');
            tr.dataset.module = p.module_key;
            const disabledAttr = (isTargetSuper || !isActorSuperAdmin) ? 'disabled' : '';
            tr.innerHTML = `
              <td class="fw-semibold text-dark">${escapeHtml(p.module_name)}</td>
              <td class="text-center"><input class="form-check-input perm-view" type="checkbox" ${p.can_view ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} View"></td>
              <td class="text-center"><input class="form-check-input perm-create" type="checkbox" ${p.can_create ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} Create"></td>
              <td class="text-center"><input class="form-check-input perm-edit" type="checkbox" ${p.can_edit ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} Edit"></td>
              <td class="text-center"><input class="form-check-input perm-approve" type="checkbox" ${p.can_approve ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} Approve"></td>
              <td class="text-center"><input class="form-check-input perm-cancel" type="checkbox" ${p.can_cancel ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} Cancel"></td>
              <td class="text-center"><input class="form-check-input perm-export" type="checkbox" ${p.can_export ? 'checked' : ''} ${disabledAttr} aria-label="${escapeHtml(p.module_name)} Export"></td>
            `;
            tbody.appendChild(tr);
          });

          if (savePermBtn) {
            savePermBtn.disabled = isTargetSuper || !isActorSuperAdmin;
            savePermBtn.innerHTML = 'Save permissions';
          }
          if (noticeEl) {
            if (isTargetSuper) {
              noticeEl.innerHTML = '<i class="bi bi-shield-lock me-1"></i>Super Admin permissions are fixed and cannot be modified.';
            } else if (!isActorSuperAdmin) {
              noticeEl.innerHTML = '<i class="bi bi-lock me-1"></i>Only Super Admin can save changes.';
            } else {
              noticeEl.innerHTML = '';
            }
          }
        }
      } catch (err) {
        if (savePermBtn) {
          savePermBtn.disabled = false;
          savePermBtn.innerHTML = 'Save permissions';
        }
        window.toast(err.message, 'Error');
      }
    });

    if (savePermBtn) {
      savePermBtn.addEventListener('click', async (e) => {
        e.preventDefault();
        const selectedRole = roleSelect.value;
        if (selectedRole === 'super_admin' || !isActorSuperAdmin) return;

        const permissions = [];
        tbody.querySelectorAll('tr').forEach(tr => {
          const modKey = tr.dataset.module;
          if (!modKey) return;
          permissions.push({
            module_key: modKey,
            can_view: tr.querySelector('.perm-view')?.checked ? 1 : 0,
            can_create: tr.querySelector('.perm-create')?.checked ? 1 : 0,
            can_edit: tr.querySelector('.perm-edit')?.checked ? 1 : 0,
            can_approve: tr.querySelector('.perm-approve')?.checked ? 1 : 0,
            can_cancel: tr.querySelector('.perm-cancel')?.checked ? 1 : 0,
            can_export: tr.querySelector('.perm-export')?.checked ? 1 : 0,
          });
        });

        savePermBtn.disabled = true;
        savePermBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

        try {
          const res = await window.apiFetch('permissions.php', {
            action: 'save',
            role_key: selectedRole,
            permissions: permissions
          }, 'POST');

          if (res.success) {
            window.toast(res.message || 'Permissions saved successfully', 'Saved');
          } else {
            window.toast(res.message || 'Failed to save permissions', 'Error');
          }
        } catch (err) {
          window.toast(err.message, 'Error');
        } finally {
          savePermBtn.disabled = false;
          savePermBtn.innerHTML = 'Save permissions';
        }
      });
    }
  }
});
</script>

<?php
require_once __DIR__ . '/../../includes/footer.php';
require_once __DIR__ . '/../../includes/footerscript.php';
?>

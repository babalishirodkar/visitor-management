<?php
$pageTitle = 'Organization & sites';
$activeNav = 'organization';

require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/vehicle_log.php';
require_auth();

vehicle_log_ensure_schema(get_db());

if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view Organization & sites.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$canEdit = in_array($currentRole, ['super_admin', 'org_admin'], true);

// Fetch data from DB
$org = get_organization_profile();
$allSites = get_all_sites_with_gate_counts();

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

page_header('Organization & sites', 'Company profile, sites, gates, visitor policy and pass templates.');
?>

<div class="panel">
  <ul class="nav nav-tabs-x nav-tabs px-3 pt-1" id="orgTabs" role="tablist">
    <li class="nav-item">
      <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#oProfile" type="button" role="tab">Profile</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#oSites" type="button" role="tab">Sites</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#oGates" type="button" role="tab">Gates &amp; areas</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#oPolicy" type="button" role="tab">Visitor policy</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#oTpl" type="button" role="tab">Pass template</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#oMaster" type="button" role="tab">Master data</button>
    </li>
  </ul>

  <div class="tab-content">
    <!-- ====================================================================
         1. PROFILE TAB
         ==================================================================== -->
    <div class="tab-pane fade show active" id="oProfile" role="tabpanel">
      <form class="panel-body needs-validation" novalidate id="orgProfileForm" enctype="multipart/form-data">
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label req" for="orgName">Organization name</label>
            <input class="form-control" name="org_name" id="orgName" required value="<?= e($org['org_name'] ?? 'GateDesk Industrial Systems') ?>" <?= !$canEdit ? 'readonly' : '' ?>>
            <div class="invalid-feedback">Organization name is required.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="orgLogo">Logo <span class="text-muted small">(PNG/JPG, max 1 MB)</span></label>
            <input type="file" class="form-control" name="logo" id="orgLogo" accept="image/png,image/jpeg,image/jpg" <?= !$canEdit ? 'disabled' : '' ?>>
            <?php if (!empty($org['logo_url'])): ?>
              <div class="mt-1 small text-muted d-flex align-items-center gap-2">
                <img src="<?= asset_url($org['logo_url']) ?>" alt="Organization Logo" style="height: 24px; max-width: 90px; object-fit: contain;">
                <span class="text-truncate"><?= e(basename($org['logo_url'])) ?></span>
              </div>
            <?php endif; ?>
          </div>
          <div class="col-12">
            <label class="form-label" for="orgTagline">Tagline</label>
            <input class="form-control" name="tagline" id="orgTagline" value="<?= e($org['tagline'] ?? 'Enterprise Visitor & Gate Pass Management') ?>" <?= !$canEdit ? 'readonly' : '' ?>>
          </div>
          <div class="col-12">
            <label class="form-label" for="orgAddress">Registered address</label>
            <textarea class="form-control" name="address" id="orgAddress" rows="2" <?= !$canEdit ? 'readonly' : '' ?>><?= e($org['address'] ?? 'Plot 42, MIDC Industrial Area, Pune 411018') ?></textarea>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="orgContactPerson">Contact person</label>
            <input class="form-control" name="contact_person" id="orgContactPerson" value="Admin Desk" <?= !$canEdit ? 'readonly' : '' ?>>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="orgPhone">Phone</label>
            <input class="form-control" name="phone" id="orgPhone" value="<?= e($org['phone'] ?? '+91 20 6711 0000') ?>" <?= !$canEdit ? 'readonly' : '' ?>>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="orgEmail">Email</label>
            <input type="email" class="form-control" name="email" id="orgEmail" value="<?= e($org['email'] ?? 'admin@gatedesk.example') ?>" <?= !$canEdit ? 'readonly' : '' ?>>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="orgWebsite">Website</label>
            <input type="text" class="form-control" name="website" id="orgWebsite" value="<?= e($org['website'] ?? '') ?>" placeholder="https://company.example" <?= !$canEdit ? 'readonly' : '' ?>>
          </div>
          <?php if ($canEdit): ?>
            <div class="col-12 mt-3">
              <button class="btn btn-ink" type="submit" id="saveProfileBtn">
                <i class="bi bi-check2 me-1"></i>Save profile
              </button>
            </div>
          <?php endif; ?>
        </div>
      </form>
    </div>

    <!-- ====================================================================
         2. SITES TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="oSites" role="tabpanel">
      <div class="d-flex justify-content-between align-items-center p-3 pb-0 flex-wrap gap-2">
        <span class="text-secondary small">
          Active sites can receive visit appointments and gate check-ins. Deactivated sites remain archived.
        </span>
        <?php if ($canEdit): ?>
          <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 shadow-sm" data-bs-toggle="modal" data-bs-target="#siteModal">
            <i class="bi bi-plus-lg"></i><span>Add site</span>
          </button>
        <?php endif; ?>
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="sitesTable">
          <thead>
            <tr>
              <th>Site</th>
              <th>Type</th>
              <th>Location</th>
              <th>Gates</th>
              <th>Operating hours</th>
              <th>Pass numbering</th>
              <th>Active</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($allSites as $s): ?>
              <tr data-site-id="<?= (int)$s['id'] ?>">
                <td>
                  <b><?= e($s['site_name']) ?></b>
                  <span class="mono text-muted small d-block"><?= e($s['site_code']) ?></span>
                </td>
                <td><?= e($s['display_type']) ?></td>
                <td><?= e(trim($s['city'] . ($s['state'] ? ', ' . $s['state'] : '')) ?: '—') ?></td>
                <td>
                  <span class="badge bg-light text-dark border">
                    <i class="bi bi-door-closed text-primary me-1"></i><?= (int)$s['active_gates_count'] ?> active
                  </span>
                </td>
                <td><?= e($s['display_hours']) ?></td>
                <td class="mono"><?= e($s['display_pass_numbering']) ?></td>
                <td>
                  <div class="form-check form-switch m-0">
                    <input class="form-check-input site-toggle" type="checkbox" 
                           data-site-id="<?= (int)$s['id'] ?>" 
                           data-site-name="<?= e($s['site_name']) ?>" 
                           <?= $s['is_active'] ? 'checked' : '' ?> 
                           <?= !$canEdit ? 'disabled' : '' ?> 
                           aria-label="Active <?= e($s['site_name']) ?>">
                  </div>
                </td>
                <td class="text-end">
                  <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                    <button type="button" class="btn btn-sm btn-outline-slate view-site-gates-btn py-0 px-2" data-site-id="<?= (int)$s['id'] ?>" title="Manage gates &amp; departments">
                      <i class="bi bi-door-open me-1"></i>Gates &amp; Depts
                    </button>
                    <?php if ($canEdit): ?>
                      <button type="button" class="btn-action-icon edit edit-site-btn text-primary" 
                              data-site='<?= json_encode($s, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>' 
                              title="Edit site details" data-bs-toggle="tooltip">
                        <i class="bi bi-pencil"></i>
                      </button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ====================================================================
         3. GATES & AREAS TAB (WITH DEPARTMENTS)
         ==================================================================== -->
    <div class="tab-pane fade" id="oGates" role="tabpanel">
      <div class="panel-body">
        <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2 pb-2 border-bottom">
          <div class="d-flex align-items-center gap-2">
            <label class="form-label m-0 fw-semibold" for="gateSiteSelect">
              <i class="bi bi-building text-primary me-1"></i>Facility Site:
            </label>
            <select class="form-select form-select-sm w-auto fw-semibold" id="gateSiteSelect">
              <?php foreach ($allSites as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= $s['site_name'] === $currentSite ? 'selected' : '' ?>>
                  <?= e($s['site_name']) ?> (<?= e($s['site_code']) ?>)<?= !$s['is_active'] ? ' — Deactivated' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="d-flex gap-2">
            <?php if ($canEdit): ?>
              <button class="btn btn-sm btn-outline-ink" type="button" id="openAddGateBtn">
                <i class="bi bi-plus-lg me-1"></i>Add gate
              </button>
              <button class="btn btn-sm btn-outline-ink" type="button" id="openAddDeptBtn">
                <i class="bi bi-plus-lg me-1"></i>Add department
              </button>
              <button class="btn btn-sm btn-outline-ink" type="button" id="openAddParkingAreaBtn">
                <i class="bi bi-plus-lg me-1"></i>Add parking area
              </button>
            <?php endif; ?>
          </div>
        </div>

        <div class="row g-3">
          <!-- Left Column: Gates for Selected Site -->
          <div class="col-md-6">
            <div class="border rounded p-3 bg-white h-100 shadow-xs">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h3 class="h6 mb-0 text-dark fw-bold">
                  <i class="bi bi-door-closed text-primary me-1"></i>Gates – <span class="selected-site-title"><?= e($currentSite) ?></span>
                </h3>
                <span class="badge bg-light text-muted border small" id="activeGateCountBadge">Loading…</span>
              </div>
              <p class="small text-muted mb-3">Gates control access points. Each facility must maintain at least one active visitor or mixed gate.</p>
              
              <div class="table-responsive">
                <table class="table table-sm align-middle" id="gatesTable">
                  <thead>
                    <tr>
                      <th>Gate</th>
                      <th>Type</th>
                      <th>Active</th>
                      <?php if ($canEdit): ?><th class="text-end">Actions</th><?php endif; ?>
                    </tr>
                  </thead>
                  <tbody id="gatesTableBody">
                    <tr><td colspan="4" class="text-center py-3 text-muted small">Loading gates…</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Right Column: Departments for Organization -->
          <div class="col-md-6">
            <div class="border rounded p-3 bg-white h-100 shadow-xs">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h3 class="h6 mb-0 text-dark fw-bold">
                  <i class="bi bi-diagram-3 text-primary me-1"></i>Organization Departments
                </h3>
                <span class="badge bg-light text-muted border small" id="activeDeptCountBadge">Loading…</span>
              </div>
              <p class="small text-muted mb-3">Enterprise departments configured for host employees, visit destinations and approvals.</p>
              
              <div class="table-responsive">
                <table class="table table-sm align-middle" id="deptsTable">
                  <thead>
                    <tr>
                      <th>Department</th>
                      <th>Linked Usage</th>
                      <th>Active</th>
                      <?php if ($canEdit): ?><th class="text-end">Actions</th><?php endif; ?>
                    </tr>
                  </thead>
                  <tbody id="deptsTableBody">
                    <tr><td colspan="4" class="text-center py-3 text-muted small">Loading departments…</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Row: Parking Areas for Selected Site -->
        <div class="row g-3 mt-1">
          <div class="col-12">
            <div class="border rounded p-3 bg-white shadow-xs">
              <div class="d-flex justify-content-between align-items-center mb-2">
                <h3 class="h6 mb-0 text-dark fw-bold">
                  <i class="bi bi-p-square text-primary me-1"></i>Parking Areas – <span class="selected-site-title"><?= e($currentSite) ?></span>
                </h3>
                <span class="badge bg-light text-muted border small" id="activeParkingAreaCountBadge">Loading…</span>
              </div>
              <p class="small text-muted mb-3">Facility parking zones for visitor vehicles. Deactivation and capacity reductions are blocked if vehicles are currently parked inside.</p>
              
              <div class="table-responsive">
                <table class="table table-sm align-middle" id="parkingAreasTable">
                  <thead>
                    <tr>
                      <th>Area Name</th>
                      <th>Type</th>
                      <th>Capacity</th>
                      <th>Currently Parked</th>
                      <th>Active</th>
                      <?php if ($canEdit): ?><th class="text-end">Actions</th><?php endif; ?>
                    </tr>
                  </thead>
                  <tbody id="parkingAreasTableBody">
                    <tr><td colspan="6" class="text-center py-3 text-muted small">Loading parking areas…</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- ====================================================================
         4. VISITOR POLICY TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="oPolicy" role="tabpanel">
      <form class="panel-body needs-validation" novalidate data-toast="Visitor policy saved">
        <div class="row g-3">
          <div class="col-md-4"><label class="form-label">Default pass validity</label><select class="form-select"><option>Same day</option><option>Up to 3 days</option><option>Until work order end</option></select></div>
          <div class="col-md-4"><label class="form-label">Photo capture</label><select class="form-select"><option>Required</option><option>Optional</option><option>Off</option></select></div>
          <div class="col-md-4"><label class="form-label">Max badge reprints</label><input type="number" class="form-control" value="2"></div>
          <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" checked id="pAppr"><label class="form-check-label" for="pAppr">Visitors need host approval before entry</label></div></div>
          <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="pWl"><label class="form-check-label" for="pWl">Deny entry automatically on watchlist match</label></div></div>
          <div class="col-12"><label class="form-label">Emergency contacts printed on badge</label><input class="form-control" value="Security 020 5550 1122 · Fire 101"></div>
          <div class="col-12"><button class="btn btn-ink" type="submit">Save policy</button></div>
        </div>
      </form>
    </div>

    <!-- ====================================================================
         5. PASS TEMPLATE TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="oTpl" role="tabpanel">
      <div class="panel-body">
        <div class="row g-3">
          <div class="col-md-5">
            <label class="form-label">Show on badge</label>
            <?php foreach (['Photograph','Company','Host and department','Purpose','Destination','Validity','QR code'] as $f): ?>
              <div class="form-check"><input class="form-check-input" type="checkbox" checked id="tf<?= e($f) ?>"><label class="form-check-label" for="tf<?= e($f) ?>"><?= e($f) ?></label></div>
            <?php endforeach; ?>
            <div class="mt-3"><label class="form-label">Badge size</label><select class="form-select"><option>CR80 (credit-card size)</option><option>A6</option><option>A4 gate pass</option></select></div>
            <button class="btn btn-ink mt-3" data-toast="Template saved">Save template</button>
          </div>
          <div class="col-md-7"><a href="<?= page_url('passes', 'list') ?>" class="btn btn-outline-ink">Open badge preview</a></div>
        </div>
      </div>
    </div>

    <!-- ====================================================================
         6. MASTER DATA TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="oMaster" role="tabpanel">
      <div class="panel-body">
        <div class="row g-3">
          <?php foreach (['Visit purposes'=>['Meeting','Interview','Delivery','Maintenance','Audit'],'Units of measure'=>['nos','kg','m','set','box','litre']] as $t => $vals): ?>
            <div class="col-md-4">
              <h3 class="h6"><?= e($t) ?></h3>
              <div class="d-flex flex-wrap gap-1">
                <?php foreach ($vals as $v): ?><span class="status status-muted"><?= e($v) ?></span><?php endforeach; ?>
              </div>
              <button class="btn btn-sm btn-outline-ink mt-2" data-toast="Item added"><i class="bi bi-plus"></i> Add</button>
            </div>
          <?php endforeach; ?>
          <div class="col-md-4">
            <h3 class="h6">Departments</h3>
            <div class="p-2 bg-light rounded small text-secondary">
              <i class="bi bi-info-circle text-primary me-1"></i>
              Departments are configured centrally as organization master data for all facilities and employees.
            </div>
            <button class="btn btn-sm btn-outline-primary mt-2" type="button" id="jumpToDeptsBtn">
              <i class="bi bi-arrow-right me-1"></i>Manage departments
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ======================================================================
     MODALS FOR SITES, GATES & DEPARTMENTS
     ====================================================================== -->

<!-- Add Site Modal -->
<div class="modal fade" id="siteModal" tabindex="-1" aria-labelledby="siteModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-md modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addSiteForm">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="siteModalTitle">Add New Site</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label req" for="addSiteName">Site Name</label>
            <input class="form-control" name="site_name" id="addSiteName" required placeholder="e.g. Bengaluru Innovation Hub">
            <div class="invalid-feedback">Please enter site name.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="addSiteCode">Site Code (Unique)</label>
            <input class="form-control text-uppercase" name="site_code" id="addSiteCode" required placeholder="e.g. SITE-BLR">
            <div class="invalid-feedback">Please enter unique site code.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="addSiteType">Facility Type</label>
            <select class="form-select" name="site_type" id="addSiteType" required>
              <option value="Plant">Plant / Factory</option>
              <option value="Office">Corporate Office</option>
              <option value="Warehouse">Warehouse / Logistics</option>
              <option value="R&D Hub">R&D Center</option>
              <option value="Branch">Branch Office</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="addSiteCity">City</label>
            <input class="form-control" name="city" id="addSiteCity" placeholder="e.g. Bengaluru">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="addSiteState">State</label>
            <input class="form-control" name="state" id="addSiteState" placeholder="e.g. Karnataka">
          </div>
          <div class="col-12">
            <label class="form-label" for="addSiteHours">Operating Hours</label>
            <input class="form-control" name="operating_hours" id="addSiteHours" placeholder="e.g. 06:00–22:00 or 24 hours" value="08:00–20:00">
          </div>
          <div class="col-12">
            <label class="form-label" for="addSiteAddress">Address Details</label>
            <textarea class="form-control" name="address" id="addSiteAddress" rows="2" placeholder="Street, Industrial Area / Tech Park"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveSiteBtn">Create Site</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Site Modal -->
<div class="modal fade" id="editSiteModal" tabindex="-1" aria-labelledby="editSiteModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-md modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="editSiteForm">
      <input type="hidden" name="id" id="editSiteId">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="editSiteModalTitle">Edit Site Details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label req" for="editSiteName">Site Name</label>
            <input class="form-control" name="site_name" id="editSiteName" required>
            <div class="invalid-feedback">Please enter site name.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="editSiteCode">Site Code (Unique)</label>
            <input class="form-control text-uppercase" name="site_code" id="editSiteCode" required>
            <div class="invalid-feedback">Please enter unique site code.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="editSiteType">Facility Type</label>
            <select class="form-select" name="site_type" id="editSiteType" required>
              <option value="Plant">Plant / Factory</option>
              <option value="Office">Corporate Office</option>
              <option value="Warehouse">Warehouse / Logistics</option>
              <option value="R&D Hub">R&D Center</option>
              <option value="Branch">Branch Office</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="editSiteCity">City</label>
            <input class="form-control" name="city" id="editSiteCity">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="editSiteState">State</label>
            <input class="form-control" name="state" id="editSiteState">
          </div>
          <div class="col-12">
            <label class="form-label" for="editSiteHours">Operating Hours</label>
            <input class="form-control" name="operating_hours" id="editSiteHours" placeholder="e.g. 06:00–22:00 or 24 hours">
          </div>
          <div class="col-12">
            <label class="form-label" for="editSiteAddress">Address Details</label>
            <textarea class="form-control" name="address" id="editSiteAddress" rows="2"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="updateSiteBtn">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Add Gate Modal -->
<div class="modal fade" id="addGateModal" tabindex="-1" aria-labelledby="addGateModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addGateForm">
      <input type="hidden" name="site_id" id="addGateSiteId">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="addGateModalTitle">Add Gate</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="addGateName">Gate Name</label>
          <input class="form-control" name="gate_name" id="addGateName" required placeholder="e.g. Gate 3 – West Wing">
          <div class="invalid-feedback">Gate name is required.</div>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="addGateType">Gate Type</label>
          <select class="form-select" name="gate_type" id="addGateType" required>
            <option value="visitor" selected>Visitor Gate</option>
            <option value="mixed">Mixed Gate (Visitors &amp; Goods)</option>
            <option value="material">Material Gate (Goods only)</option>
            <option value="staff">Staff / Employee Gate</option>
          </select>
          <div class="form-text small">Gate operations only displays Visitor &amp; Mixed gates.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveGateBtn">Save Gate</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Gate Modal -->
<div class="modal fade" id="editGateModal" tabindex="-1" aria-labelledby="editGateModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="editGateForm">
      <input type="hidden" name="id" id="editGateId">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="editGateModalTitle">Edit Gate</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="editGateName">Gate Name</label>
          <input class="form-control" name="gate_name" id="editGateName" required>
          <div class="invalid-feedback">Gate name is required.</div>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="editGateType">Gate Type</label>
          <select class="form-select" name="gate_type" id="editGateType" required>
            <option value="visitor">Visitor Gate</option>
            <option value="mixed">Mixed Gate (Visitors &amp; Goods)</option>
            <option value="material">Material Gate (Goods only)</option>
            <option value="staff">Staff / Employee Gate</option>
          </select>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="updateGateBtn">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Add Department Modal -->
<div class="modal fade" id="addDeptModal" tabindex="-1" aria-labelledby="addDeptModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addDeptForm">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="addDeptModalTitle">Add Department</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="addDeptName">Department Name</label>
          <input class="form-control" name="dept_name" id="addDeptName" required placeholder="e.g. Operations / R&amp;D">
          <div class="invalid-feedback">Department name is required.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveDeptBtn">Save Department</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Department Modal -->
<div class="modal fade" id="editDeptModal" tabindex="-1" aria-labelledby="editDeptModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="editDeptForm">
      <input type="hidden" name="id" id="editDeptId">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="editDeptModalTitle">Edit Department</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="editDeptName">Department Name</label>
          <input class="form-control" name="dept_name" id="editDeptName" required>
          <div class="invalid-feedback">Department name is required.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="updateDeptBtn">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- Add Parking Area Modal -->
<div class="modal fade" id="addParkingAreaModal" tabindex="-1" aria-labelledby="addParkingAreaModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addParkingAreaForm">
      <input type="hidden" name="site_id" id="addParkingAreaSiteId">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="addParkingAreaModalTitle">Add Parking Area</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="addParkingAreaName">Area Name</label>
          <input class="form-control" name="area_name" id="addParkingAreaName" required placeholder="e.g. Visitor P-2">
          <div class="invalid-feedback">Area name is required.</div>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="addParkingAreaType">Area Type</label>
          <select class="form-select" name="area_type" id="addParkingAreaType" required>
            <option value="Visitor" selected>Visitor</option>
            <option value="Contractor / Worker">Contractor / Worker</option>
            <option value="Staff">Staff</option>
            <option value="Other">Other</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="addParkingAreaCapacity">Capacity (Slots)</label>
          <input type="number" class="form-control" name="capacity" id="addParkingAreaCapacity" min="1" value="20" required>
          <div class="invalid-feedback">Capacity must be at least 1.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveParkingAreaBtn">Save Area</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Parking Area Modal -->
<div class="modal fade" id="editParkingAreaModal" tabindex="-1" aria-labelledby="editParkingAreaModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="editParkingAreaForm">
      <input type="hidden" name="id" id="editParkingAreaId">
      <div class="modal-header">
        <h5 class="modal-title h6 mb-0 fw-semibold" id="editParkingAreaModalTitle">Edit Parking Area</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label req" for="editParkingAreaName">Area Name</label>
          <input class="form-control" name="area_name" id="editParkingAreaName" required>
          <div class="invalid-feedback">Area name is required.</div>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="editParkingAreaType">Area Type</label>
          <select class="form-select" name="area_type" id="editParkingAreaType" required>
            <option value="Visitor">Visitor</option>
            <option value="Contractor / Worker">Contractor / Worker</option>
            <option value="Staff">Staff</option>
            <option value="Other">Other</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label req" for="editParkingAreaCapacity">Capacity (Slots)</label>
          <input type="number" class="form-control" name="capacity" id="editParkingAreaCapacity" min="1" required>
          <div class="invalid-feedback">Capacity must be at least 1.</div>
          <div class="form-text small" id="editParkingAreaVehiclesNote"></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="updateParkingAreaBtn">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const canEdit = <?= $canEdit ? 'true' : 'false' ?>;
  const base = window.BASE_URL || '';

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /* -------------------------------------------------------------------------
     1. PROFILE FORM SUBMISSION
     ------------------------------------------------------------------------- */
  const orgForm = document.getElementById('orgProfileForm');
  const saveProfileBtn = document.getElementById('saveProfileBtn');

  if (orgForm && saveProfileBtn) {
    orgForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!orgForm.checkValidity()) {
        orgForm.classList.add('was-validated');
        return;
      }

      saveProfileBtn.disabled = true;
      saveProfileBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const formData = new FormData(orgForm);
        formData.append('action', 'save_profile');

        const resp = await fetch(`${base}/api/organization.php`, {
          method: 'POST',
          body: formData
        });
        const res = await resp.json();

        if (res.success) {
          window.toast(res.message || 'Profile saved successfully.', 'Saved');
          setTimeout(() => window.location.reload(), 600);
        } else {
          window.toast(res.message || 'Failed to save profile.', 'Error');
          saveProfileBtn.disabled = false;
          saveProfileBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Save profile';
        }
      } catch (err) {
        window.toast(err.message || 'Network error occurred.', 'Error');
        saveProfileBtn.disabled = false;
        saveProfileBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Save profile';
      }
    });
  }

  /* -------------------------------------------------------------------------
     2. SITES MANAGEMENT
     ------------------------------------------------------------------------- */
  const addSiteForm = document.getElementById('addSiteForm');
  const saveSiteBtn = document.getElementById('saveSiteBtn');
  const editSiteForm = document.getElementById('editSiteForm');
  const updateSiteBtn = document.getElementById('updateSiteBtn');

  // Add Site
  if (addSiteForm && saveSiteBtn) {
    addSiteForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addSiteForm.checkValidity()) {
        addSiteForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(addSiteForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'add_site';

      saveSiteBtn.disabled = true;
      saveSiteBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Site added successfully.', 'Created');
          bootstrap.Modal.getInstance(document.getElementById('siteModal'))?.hide();
          setTimeout(() => window.location.reload(), 500);
        } else {
          window.toast(res.message || 'Failed to create site.', 'Error');
          saveSiteBtn.disabled = false;
          saveSiteBtn.innerHTML = 'Create Site';
        }
      } catch (err) {
        window.toast(err.message, 'Error');
        saveSiteBtn.disabled = false;
        saveSiteBtn.innerHTML = 'Create Site';
      }
    });
  }

  // Edit Site Click
  document.querySelectorAll('.edit-site-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      try {
        const s = JSON.parse(btn.dataset.site);
        document.getElementById('editSiteId').value = s.id;
        document.getElementById('editSiteName').value = s.site_name || '';
        document.getElementById('editSiteCode').value = s.site_code || '';
        document.getElementById('editSiteType').value = s.site_type || s.display_type || 'Plant';
        document.getElementById('editSiteCity').value = s.city || '';
        document.getElementById('editSiteState').value = s.state || '';
        document.getElementById('editSiteHours').value = s.operating_hours || s.display_hours || '08:00–20:00';
        document.getElementById('editSiteAddress').value = s.address || '';
        new bootstrap.Modal(document.getElementById('editSiteModal')).show();
      } catch (e) {
        console.error(e);
      }
    });
  });

  // Update Site Submit
  if (editSiteForm && updateSiteBtn) {
    editSiteForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!editSiteForm.checkValidity()) {
        editSiteForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(editSiteForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'update_site';

      updateSiteBtn.disabled = true;
      updateSiteBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Site updated successfully.', 'Updated');
          bootstrap.Modal.getInstance(document.getElementById('editSiteModal'))?.hide();
          setTimeout(() => window.location.reload(), 500);
        } else {
          window.toast(res.message || 'Failed to update site.', 'Error');
          updateSiteBtn.disabled = false;
          updateSiteBtn.innerHTML = 'Save Changes';
        }
      } catch (err) {
        window.toast(err.message, 'Error');
        updateSiteBtn.disabled = false;
        updateSiteBtn.innerHTML = 'Save Changes';
      }
    });
  }

  // Toggle Site Switch
  document.querySelectorAll('.site-toggle').forEach(chk => {
    chk.addEventListener('change', async () => {
      const siteId = chk.dataset.siteId;
      const siteName = chk.dataset.siteName;
      const newState = chk.checked ? 1 : 0;

      try {
        const res = await window.apiFetch('organization.php', {
          action: 'toggle_site',
          id: siteId,
          is_active: newState
        }, 'POST');

        if (res.success) {
          window.toast(res.message || `Site ${siteName} status updated.`, 'Status');
        } else {
          window.toast(res.message || 'Could not change site status.', 'Error');
          chk.checked = !chk.checked; // Revert
        }
      } catch (err) {
        window.toast(err.message, 'Error');
        chk.checked = !chk.checked;
      }
    });
  });

  // Jump from sites table to Gates tab
  document.querySelectorAll('.view-site-gates-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      const siteId = btn.dataset.siteId;
      if (gateSiteSelect) {
        gateSiteSelect.value = siteId;
      }
      const gatesTabBtn = document.querySelector('button[data-bs-target="#oGates"]');
      if (gatesTabBtn) {
        bootstrap.Tab.getOrCreateInstance(gatesTabBtn).show();
        loadSiteDetails(siteId);
      }
    });
  });

  // Jump from master tab to Gates tab
  document.getElementById('jumpToDeptsBtn')?.addEventListener('click', () => {
    const gatesTabBtn = document.querySelector('button[data-bs-target="#oGates"]');
    if (gatesTabBtn) {
      bootstrap.Tab.getOrCreateInstance(gatesTabBtn).show();
    }
  });

  /* -------------------------------------------------------------------------
     3. GATES & DEPARTMENTS MANAGEMENT
     ------------------------------------------------------------------------- */
  const gateSiteSelect = document.getElementById('gateSiteSelect');
  const gatesTbody = document.getElementById('gatesTableBody');
  const deptsTbody = document.getElementById('deptsTableBody');
  const activeGateCountBadge = document.getElementById('activeGateCountBadge');
  const activeDeptCountBadge = document.getElementById('activeDeptCountBadge');
  const activeParkingAreaCountBadge = document.getElementById('activeParkingAreaCountBadge');
  const addGateSiteId = document.getElementById('addGateSiteId');
  const addDeptSiteId = document.getElementById('addDeptSiteId');
  const addParkingAreaSiteId = document.getElementById('addParkingAreaSiteId');
  const parkingAreasTbody = document.getElementById('parkingAreasTableBody');

  function getSelectedSiteText() {
    return gateSiteSelect ? gateSiteSelect.options[gateSiteSelect.selectedIndex]?.text.split('(')[0].trim() : 'Site';
  }

  function updateSiteTitles() {
    const title = getSelectedSiteText();
    document.querySelectorAll('.selected-site-title').forEach(el => el.textContent = title);
  }

  async function loadSiteDetails(siteId) {
    if (!siteId) return;
    updateSiteTitles();
    if (addGateSiteId) addGateSiteId.value = siteId;
    if (addParkingAreaSiteId) addParkingAreaSiteId.value = siteId;

    await Promise.all([loadGates(siteId), loadDepartments(), loadParkingAreas(siteId)]);
  }

  async function loadGates(siteId) {
    if (!gatesTbody) return;
    gatesTbody.innerHTML = '<tr><td colspan="4" class="text-center py-3 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Loading gates…</td></tr>';

    try {
      const res = await window.apiFetch('organization.php', { action: 'list_gates', site_id: siteId }, 'GET');
      if (res.success && Array.isArray(res.data)) {
        renderGates(res.data);
      } else {
        gatesTbody.innerHTML = `<tr><td colspan="4" class="text-danger small py-3">${escapeHtml(res.message || 'Failed to load gates')}</td></tr>`;
      }
    } catch (err) {
      gatesTbody.innerHTML = `<tr><td colspan="4" class="text-danger small py-3">${escapeHtml(err.message)}</td></tr>`;
    }
  }

  function renderGates(gates) {
    if (!gatesTbody) return;
    const activeCount = gates.filter(g => g.is_active === 1).length;
    if (activeGateCountBadge) {
      activeGateCountBadge.textContent = `${activeCount} active`;
    }

    if (gates.length === 0) {
      gatesTbody.innerHTML = '<tr><td colspan="4" class="text-muted text-center py-4 small"><i class="bi bi-door-closed fs-3 d-block mb-1 text-subtle"></i>No gates configured for this facility.</td></tr>';
      return;
    }

    let html = '';
    gates.forEach(g => {
      const isAct = (g.is_active === 1);
      const typeBadge = {
        visitor: '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">Visitor</span>',
        mixed: '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Mixed</span>',
        material: '<span class="badge bg-secondary-subtle text-secondary border">Material</span>',
        staff: '<span class="badge bg-light text-dark border">Staff</span>',
      }[g.gate_type] || `<span class="badge bg-light text-dark border">${escapeHtml(g.gate_type)}</span>`;

      html += `<tr data-gate-id="${g.id}">
        <td><strong class="text-dark">${escapeHtml(g.gate_name)}</strong></td>
        <td>${typeBadge}</td>
        <td>
          <div class="form-check form-switch m-0">
            <input class="form-check-input gate-toggle" type="checkbox" data-gate-id="${g.id}" ${isAct ? 'checked' : ''} ${!canEdit ? 'disabled' : ''} aria-label="Toggle ${escapeHtml(g.gate_name)}">
          </div>
        </td>
        ${canEdit ? `
          <td class="text-end">
            <button type="button" class="btn-action-icon edit edit-gate-btn text-primary" data-gate='${JSON.stringify(g)}' title="Edit gate">
              <i class="bi bi-pencil"></i>
            </button>
          </td>
        ` : ''}
      </tr>`;
    });

    gatesTbody.innerHTML = html;

    // Attach gate toggle listeners
    gatesTbody.querySelectorAll('.gate-toggle').forEach(chk => {
      chk.addEventListener('change', async () => {
        const gid = chk.dataset.gateId;
        const newState = chk.checked ? 1 : 0;
        try {
          const res = await window.apiFetch('organization.php', {
            action: 'toggle_gate',
            id: gid,
            is_active: newState
          }, 'POST');

          if (res.success) {
            window.toast(res.message || 'Gate status updated.', 'Status');
            loadGates(gateSiteSelect.value);
          } else {
            window.toast(res.message || 'Failed to update gate.', 'Constraint Error');
            chk.checked = !chk.checked; // Revert
          }
        } catch (err) {
          window.toast(err.message, 'Error');
          chk.checked = !chk.checked;
        }
      });
    });

    // Attach gate edit click
    gatesTbody.querySelectorAll('.edit-gate-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        try {
          const g = JSON.parse(btn.dataset.gate);
          document.getElementById('editGateId').value = g.id;
          document.getElementById('editGateName').value = g.gate_name;
          document.getElementById('editGateType').value = g.gate_type;
          new bootstrap.Modal(document.getElementById('editGateModal')).show();
        } catch (e) {
          console.error(e);
        }
      });
    });
  }

  async function loadDepartments() {
    if (!deptsTbody) return;
    deptsTbody.innerHTML = '<tr><td colspan="4" class="text-center py-3 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Loading departments…</td></tr>';

    try {
      const res = await window.apiFetch('organization.php', { action: 'list_departments' }, 'GET');
      if (res.success && Array.isArray(res.data)) {
        renderDepartments(res.data);
      } else {
        deptsTbody.innerHTML = `<tr><td colspan="4" class="text-danger small py-3">${escapeHtml(res.message || 'Failed to load departments')}</td></tr>`;
      }
    } catch (err) {
      deptsTbody.innerHTML = `<tr><td colspan="4" class="text-danger small py-3">${escapeHtml(err.message)}</td></tr>`;
    }
  }

  function renderDepartments(depts) {
    if (!deptsTbody) return;
    const activeCount = depts.filter(d => d.is_active === 1).length;
    if (activeDeptCountBadge) {
      activeDeptCountBadge.textContent = `${activeCount} active`;
    }

    if (depts.length === 0) {
      deptsTbody.innerHTML = '<tr><td colspan="4" class="text-muted text-center py-4 small"><i class="bi bi-diagram-3 fs-3 d-block mb-1 text-subtle"></i>No departments configured for this facility.</td></tr>';
      return;
    }

    let html = '';
    depts.forEach(d => {
      const isAct = (d.is_active === 1);
      const usage = `${d.users_count} user${d.users_count !== 1 ? 's' : ''} · ${d.appointments_count} visit${d.appointments_count !== 1 ? 's' : ''}`;

      html += `<tr data-dept-id="${d.id}">
        <td><strong class="text-dark">${escapeHtml(d.dept_name)}</strong></td>
        <td><span class="text-muted small">${usage}</span></td>
        <td>
          <div class="form-check form-switch m-0">
            <input class="form-check-input dept-toggle" type="checkbox" data-dept-id="${d.id}" ${isAct ? 'checked' : ''} ${!canEdit ? 'disabled' : ''} aria-label="Toggle ${escapeHtml(d.dept_name)}">
          </div>
        </td>
        ${canEdit ? `
          <td class="text-end">
            <div class="d-inline-flex gap-1 align-items-center justify-content-end">
              <button type="button" class="btn-action-icon edit edit-dept-btn text-primary" data-dept='${JSON.stringify(d)}' title="Edit department">
                <i class="bi bi-pencil"></i>
              </button>
              <button type="button" class="btn-action-icon delete delete-dept-btn text-danger" data-id="${d.id}" data-name="${escapeHtml(d.dept_name)}" title="Delete department">
                <i class="bi bi-trash"></i>
              </button>
            </div>
          </td>
        ` : ''}
      </tr>`;
    });

    deptsTbody.innerHTML = html;

    // Attach dept toggle listeners
    deptsTbody.querySelectorAll('.dept-toggle').forEach(chk => {
      chk.addEventListener('change', async () => {
        const did = chk.dataset.deptId;
        const newState = chk.checked ? 1 : 0;
        try {
          const res = await window.apiFetch('organization.php', {
            action: 'toggle_department',
            id: did,
            is_active: newState
          }, 'POST');

          if (res.success) {
            window.toast(res.message || 'Department status updated.', 'Status');
            loadDepartments();
          } else {
            window.toast(res.message || 'Failed to update department.', 'Error');
            chk.checked = !chk.checked;
          }
        } catch (err) {
          window.toast(err.message, 'Error');
          chk.checked = !chk.checked;
        }
      });
    });

    // Attach dept edit listeners
    deptsTbody.querySelectorAll('.edit-dept-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        try {
          const d = JSON.parse(btn.dataset.dept);
          document.getElementById('editDeptId').value = d.id;
          document.getElementById('editDeptName').value = d.dept_name;
          new bootstrap.Modal(document.getElementById('editDeptModal')).show();
        } catch (e) {
          console.error(e);
        }
      });
    });

    // Attach dept delete listeners
    deptsTbody.querySelectorAll('.delete-dept-btn').forEach(btn => {
      btn.addEventListener('click', async () => {
        const did = btn.dataset.id;
        const dname = btn.dataset.name;
        if (!confirm(`Are you sure you want to delete department "${dname}"? Deletion is blocked if it is in use by employees or visits.`)) {
          return;
        }

        try {
          const res = await window.apiFetch('organization.php', {
            action: 'delete_department',
            id: did
          }, 'POST');

          if (res.success) {
            window.toast(res.message || `Department "${dname}" deleted.`, 'Deleted');
            loadDepartments();
          } else {
            window.toast(res.message || 'Cannot delete department.', 'Action Blocked');
          }
        } catch (err) {
          window.toast(err.message, 'Error');
        }
      });
    });
  }

  // Handle site select change
  if (gateSiteSelect) {
    gateSiteSelect.addEventListener('change', () => {
      loadSiteDetails(gateSiteSelect.value);
    });
    // Initial load
    loadSiteDetails(gateSiteSelect.value);
  }

  // Open Add Gate Modal
  document.getElementById('openAddGateBtn')?.addEventListener('click', () => {
    if (addGateSiteId && gateSiteSelect) addGateSiteId.value = gateSiteSelect.value;
    document.getElementById('addGateForm')?.reset();
    new bootstrap.Modal(document.getElementById('addGateModal')).show();
  });

  // Open Add Dept Modal
  document.getElementById('openAddDeptBtn')?.addEventListener('click', () => {
    if (addDeptSiteId && gateSiteSelect) addDeptSiteId.value = gateSiteSelect.value;
    document.getElementById('addDeptForm')?.reset();
    new bootstrap.Modal(document.getElementById('addDeptModal')).show();
  });

  // Add Gate Submit
  const addGateForm = document.getElementById('addGateForm');
  const saveGateBtn = document.getElementById('saveGateBtn');
  if (addGateForm && saveGateBtn) {
    addGateForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addGateForm.checkValidity()) {
        addGateForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(addGateForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'add_gate';

      saveGateBtn.disabled = true;
      saveGateBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Gate added successfully.', 'Created');
          bootstrap.Modal.getInstance(document.getElementById('addGateModal'))?.hide();
          loadGates(gateSiteSelect.value);
        } else {
          window.toast(res.message || 'Failed to add gate.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        saveGateBtn.disabled = false;
        saveGateBtn.innerHTML = 'Save Gate';
      }
    });
  }

  // Edit Gate Submit
  const editGateForm = document.getElementById('editGateForm');
  const updateGateBtn = document.getElementById('updateGateBtn');
  if (editGateForm && updateGateBtn) {
    editGateForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!editGateForm.checkValidity()) {
        editGateForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(editGateForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'update_gate';

      updateGateBtn.disabled = true;
      updateGateBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Gate updated successfully.', 'Updated');
          bootstrap.Modal.getInstance(document.getElementById('editGateModal'))?.hide();
          loadGates(gateSiteSelect.value);
        } else {
          window.toast(res.message || 'Failed to update gate.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        updateGateBtn.disabled = false;
        updateGateBtn.innerHTML = 'Save Changes';
      }
    });
  }

  // Add Dept Submit
  const addDeptForm = document.getElementById('addDeptForm');
  const saveDeptBtn = document.getElementById('saveDeptBtn');
  if (addDeptForm && saveDeptBtn) {
    addDeptForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addDeptForm.checkValidity()) {
        addDeptForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(addDeptForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'add_department';

      saveDeptBtn.disabled = true;
      saveDeptBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Department added successfully.', 'Created');
          bootstrap.Modal.getInstance(document.getElementById('addDeptModal'))?.hide();
          loadDepartments();
        } else {
          window.toast(res.message || 'Failed to add department.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        saveDeptBtn.disabled = false;
        saveDeptBtn.innerHTML = 'Save Department';
      }
    });
  }

  // Edit Dept Submit
  const editDeptForm = document.getElementById('editDeptForm');
  const updateDeptBtn = document.getElementById('updateDeptBtn');
  if (editDeptForm && updateDeptBtn) {
    editDeptForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!editDeptForm.checkValidity()) {
        editDeptForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(editDeptForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'update_department';

      updateDeptBtn.disabled = true;
      updateDeptBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Department updated successfully.', 'Updated');
          bootstrap.Modal.getInstance(document.getElementById('editDeptModal'))?.hide();
          loadDepartments();
        } else {
          window.toast(res.message || 'Failed to update department.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        updateDeptBtn.disabled = false;
        updateDeptBtn.innerHTML = 'Save Changes';
      }
    });
  }

  /* -------------------------------------------------------------------------
     4. PARKING AREAS MANAGEMENT
     ------------------------------------------------------------------------- */
  async function loadParkingAreas(siteId) {
    if (!parkingAreasTbody) return;
    parkingAreasTbody.innerHTML = '<tr><td colspan="6" class="text-center py-3 text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Loading parking areas…</td></tr>';

    try {
      const res = await window.apiFetch('organization.php', { action: 'list_parking_areas', site_id: siteId }, 'GET');
      if (res.success && Array.isArray(res.data)) {
        renderParkingAreas(res.data);
      } else {
        parkingAreasTbody.innerHTML = `<tr><td colspan="6" class="text-danger small py-3">${escapeHtml(res.message || 'Failed to load parking areas')}</td></tr>`;
      }
    } catch (err) {
      parkingAreasTbody.innerHTML = `<tr><td colspan="6" class="text-danger small py-3">${escapeHtml(err.message)}</td></tr>`;
    }
  }

  function renderParkingAreas(areas) {
    if (!parkingAreasTbody) return;
    const activeCount = areas.filter(a => a.is_active === 1).length;
    if (activeParkingAreaCountBadge) {
      activeParkingAreaCountBadge.textContent = `${activeCount} active`;
    }

    if (areas.length === 0) {
      parkingAreasTbody.innerHTML = '<tr><td colspan="6" class="text-muted text-center py-4 small"><i class="bi bi-p-square fs-3 d-block mb-1 text-subtle"></i>No parking areas configured for this facility.</td></tr>';
      return;
    }

    let html = '';
    areas.forEach(a => {
      const isAct = (a.is_active === 1);
      const parked = Number(a.vehicles_inside || 0);
      const cap = Number(a.capacity || 0);
      const isFull = (parked >= cap && cap > 0);

      html += `<tr data-area-id="${a.id}">
        <td><strong class="text-dark">${escapeHtml(a.area_name)}</strong></td>
        <td><span class="badge bg-light text-dark border">${escapeHtml(a.area_type || 'Visitor')}</span></td>
        <td><span class="fw-semibold">${cap} slots</span></td>
        <td>
          <span class="badge ${isFull ? 'bg-danger-subtle text-danger border border-danger-subtle' : (parked > 0 ? 'bg-info-subtle text-info-emphasis border border-info-subtle' : 'bg-light text-muted border')}">
            ${parked} parked
          </span>
        </td>
        <td>
          <div class="form-check form-switch m-0">
            <input class="form-check-input pa-toggle" type="checkbox" data-area-id="${a.id}" ${isAct ? 'checked' : ''} ${!canEdit ? 'disabled' : ''} aria-label="Toggle ${escapeHtml(a.area_name)}">
          </div>
        </td>
        ${canEdit ? `
          <td class="text-end">
            <button type="button" class="btn-action-icon edit edit-pa-btn text-primary" data-area='${JSON.stringify(a)}' title="Edit parking area">
              <i class="bi bi-pencil"></i>
            </button>
          </td>
        ` : ''}
      </tr>`;
    });

    parkingAreasTbody.innerHTML = html;

    // Toggle listener
    parkingAreasTbody.querySelectorAll('.pa-toggle').forEach(chk => {
      chk.addEventListener('change', async () => {
        const paid = chk.dataset.areaId;
        const newState = chk.checked ? 1 : 0;
        try {
          const res = await window.apiFetch('organization.php', {
            action: 'toggle_parking_area',
            id: paid,
            is_active: newState
          }, 'POST');

          if (res.success) {
            window.toast(res.message || 'Parking area status updated.', 'Status');
            loadParkingAreas(gateSiteSelect.value);
          } else {
            window.toast(res.message || 'Failed to update parking area.', 'Constraint Error');
            chk.checked = !chk.checked; // Revert
          }
        } catch (err) {
          window.toast(err.message, 'Error');
          chk.checked = !chk.checked;
        }
      });
    });

    // Edit button click
    parkingAreasTbody.querySelectorAll('.edit-pa-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        try {
          const a = JSON.parse(btn.dataset.area);
          document.getElementById('editParkingAreaId').value = a.id;
          document.getElementById('editParkingAreaName').value = a.area_name;
          document.getElementById('editParkingAreaType').value = a.area_type || 'Visitor';
          document.getElementById('editParkingAreaCapacity').value = a.capacity;
          const noteEl = document.getElementById('editParkingAreaVehiclesNote');
          if (noteEl) {
            const inside = Number(a.vehicles_inside || 0);
            noteEl.textContent = inside > 0 ? `Currently ${inside} vehicles parked inside. Capacity cannot be reduced below ${inside}.` : '';
          }
          new bootstrap.Modal(document.getElementById('editParkingAreaModal')).show();
        } catch (e) {
          console.error(e);
        }
      });
    });
  }

  // Open Add Parking Area Modal
  document.getElementById('openAddParkingAreaBtn')?.addEventListener('click', () => {
    if (addParkingAreaSiteId && gateSiteSelect) {
      addParkingAreaSiteId.value = gateSiteSelect.value;
    }
    const form = document.getElementById('addParkingAreaForm');
    if (form) {
      form.reset();
      form.classList.remove('was-validated');
      document.getElementById('addParkingAreaCapacity').value = '20';
    }
    new bootstrap.Modal(document.getElementById('addParkingAreaModal')).show();
  });

  // Submit Add Parking Area
  const addPaForm = document.getElementById('addParkingAreaForm');
  const savePaBtn = document.getElementById('saveParkingAreaBtn');
  if (addPaForm && savePaBtn) {
    addPaForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addPaForm.checkValidity()) {
        addPaForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(addPaForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'add_parking_area';

      savePaBtn.disabled = true;
      savePaBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Parking area added successfully.', 'Created');
          bootstrap.Modal.getInstance(document.getElementById('addParkingAreaModal'))?.hide();
          loadParkingAreas(gateSiteSelect.value);
        } else {
          window.toast(res.message || 'Failed to add parking area.', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        savePaBtn.disabled = false;
        savePaBtn.innerHTML = 'Save Area';
      }
    });
  }

  // Submit Edit Parking Area
  const editPaForm = document.getElementById('editParkingAreaForm');
  const updatePaBtn = document.getElementById('updateParkingAreaBtn');
  if (editPaForm && updatePaBtn) {
    editPaForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!editPaForm.checkValidity()) {
        editPaForm.classList.add('was-validated');
        return;
      }

      const formData = new FormData(editPaForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'update_parking_area';

      updatePaBtn.disabled = true;
      updatePaBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';

      try {
        const res = await window.apiFetch('organization.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message || 'Parking area updated successfully.', 'Updated');
          bootstrap.Modal.getInstance(document.getElementById('editParkingAreaModal'))?.hide();
          loadParkingAreas(gateSiteSelect.value);
        } else {
          window.toast(res.message || 'Failed to update parking area.', 'Constraint Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        updatePaBtn.disabled = false;
        updatePaBtn.innerHTML = 'Save Changes';
      }
    });
  }
});
</script>

<?php
require_once __DIR__ . '/../../includes/footerscript.php';
?>

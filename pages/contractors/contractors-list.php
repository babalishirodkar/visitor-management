<?php
$pageTitle = 'Contractors';
$activeNav = 'contractors';

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/contractor_helper.php';

if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view Contractors & Temporary Workforce.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$db = get_db();
contractor_ensure_schema($db);
require_once __DIR__ . '/../../api/contractors.php';
$api = new ContractorsApi($db);

// Initial data load
$summaryRes = $api->handle('summary', []);
$stats = $summaryRes['data'] ?? [
    'active_companies'   => 0,
    'workers_on_site'    => 0,
    'documents_expiring' => 0,
    'blocked_workers'    => 0
];

$coRes = $api->handle('list_companies', []);
$companies = $coRes['data'] ?? [];

$wRes = $api->handle('list_workers', []);
$workers = $wRes['data'] ?? [];

$gRes = $api->handle('list_gate_events', []);
$gateEvents = $gRes['data'] ?? [];

// Fetch gates & departments for modals
global $SITES;
$sessionSite = $_SESSION['site'] ?? ($SITES[0] ?? 'Pune Plant');
$siteStmt = $db->prepare("SELECT id FROM sites WHERE site_name = ? LIMIT 1");
$siteStmt->execute([$sessionSite]);
$currentSiteId = (int)($siteStmt->fetchColumn() ?: 1);

$siteGates = $db->query("SELECT id, gate_name, site_id FROM gates WHERE is_active = 1 ORDER BY gate_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$departments = $db->query("SELECT id, dept_name FROM departments WHERE is_active = 1 ORDER BY dept_name ASC")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$headerActions = '';
if (can('contractors', 'export')) {
    $headerActions .= action_btn('Bulk import', 'upload', 'importModal', 'btn-outline-ink me-2');
}
if (can('contractors', 'create')) {
    $headerActions .= '<button type="button" class="btn btn-outline-primary btn-sm me-2" id="openAddWorkerBtn" data-bs-toggle="modal" data-bs-target="#addWorkerModal"><i class="bi bi-person-plus me-1"></i>Add worker</button>';
    $headerActions .= '<button type="button" class="btn btn-primary btn-sm" id="openAddContractorBtn" data-bs-toggle="modal" data-bs-target="#ctModal"><i class="bi bi-plus-lg me-1"></i>Add contractor</button>';
}

page_header('Contractors & temporary workforce', 'Companies, workers, work orders and document validity. Workers with expired authorisation are blocked at the gate.', $headerActions);
?>

<!-- 4 Real Stat Tiles -->
<div class="row g-3 mb-3">
  <?php 
    stat_tile('Contractor companies', (int)$stats['active_companies'], 'building', 'Active registered companies', '', '', 'tileActiveCompanies');
    stat_tile('Workers on site', (int)$stats['workers_on_site'], 'person-workspace', 'Currently marked Inside', '', '', 'tileWorkersOnSite');
    stat_tile('Documents expiring', (int)$stats['documents_expiring'], 'file-earmark-x', 'within 30 days', $stats['documents_expiring'] > 0 ? 'warn' : '', '', 'tileDocsExpiring');
    stat_tile('Blocked workers', (int)$stats['blocked_workers'], 'slash-circle', 'Blocked workers or suspended companies', $stats['blocked_workers'] > 0 ? 'alert' : '', '', 'tileBlockedWorkers');
  ?>
</div>

<!-- Main Tabs Panel -->
<div class="panel">
  <ul class="nav nav-tabs-x nav-tabs px-3 pt-1" id="contractorTabs" role="tablist">
    <li class="nav-item">
      <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#cCo" role="tab">Companies</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#cWk" role="tab">Workers</button>
    </li>
    <li class="nav-item">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#cLog" role="tab">Gate log</button>
    </li>
  </ul>

  <div class="tab-content">
    <!-- ====================================================================
         1. COMPANIES TAB
         ==================================================================== -->
    <div class="tab-pane fade show active" id="cCo" role="tabpanel">
      <div class="panel-body border-bottom bg-light-subtle py-2 px-3">
        <div class="row g-2 align-items-center">
          <div class="col-md-6 col-lg-5">
            <div class="input-group input-group-sm">
              <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
              <input type="text" class="form-control" id="searchCompany" placeholder="Search company, project or work order…">
            </div>
          </div>
        </div>
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="coTable">
          <thead>
            <tr>
              <th>Company</th>
              <th>Project</th>
              <th>Site</th>
              <th>Work order</th>
              <th>Valid till</th>
              <th>Documents</th>
              <th>Induction</th>
              <th>Workers</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody id="coTableBody">
            <?php if (empty($companies)): ?>
              <tr><td colspan="9" class="text-center py-5 text-muted">No contractor companies registered yet.</td></tr>
            <?php else: foreach ($companies as $c): 
                $isSusp = ($c['status'] === 'Suspended');
            ?>
              <tr data-company-id="<?= (int)$c['id'] ?>" class="<?= $isSusp ? 'opacity-75 table-light' : '' ?>">
                <td>
                  <b><?= e($c['company_name']) ?></b>
                  <?php if ($isSusp): ?>
                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1">Suspended</span>
                  <?php endif; ?>
                  <span class="sub text-muted small d-block"><?= e($c['representative_name']) ?><?= $c['phone'] ? ' · ' . e($c['phone']) : '' ?></span>
                </td>
                <td><?= e($c['project_name'] ?: '—') ?></td>
                <td><?= e($c['site_name'] ?: 'All Sites') ?></td>
                <td class="mono small">
                  <?php if ($c['work_order_no']): ?>
                    <?= e($c['work_order_no']) ?>
                    <?php if ($c['wo_status'] === 'Authorised'): ?>
                      <i class="bi bi-patch-check-fill text-success small ms-1" title="Authorised"></i>
                    <?php else: ?>
                      <span class="badge bg-light text-muted border ms-1"><?= e($c['wo_status']) ?></span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="text-muted">—</span>
                  <?php endif; ?>
                </td>
                <td class="small"><?= e($c['valid_display']) ?></td>
                <td><?= badge($c['doc_status_badge']) ?></td>
                <td><?= badge($c['induction_status_computed']) ?></td>
                <td><span class="fw-semibold"><?= (int)$c['worker_count'] ?></span></td>
                <td class="text-end text-nowrap">
                  <a href="<?= e(page_url('contractors', 'add', ['type' => 'company', 'id' => $c['id'], 'mode' => 'view'])) ?>" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip"><i class="bi bi-eye"></i></a>
                  <?php if (can('contractors', 'edit')): ?>
                    <a href="<?= e(page_url('contractors', 'add', ['type' => 'company', 'id' => $c['id'], 'mode' => 'edit'])) ?>" class="btn-action-icon edit" title="Edit company" data-bs-toggle="tooltip"><i class="bi bi-pencil"></i></a>
                  <?php endif; ?>
                  <?php if (can('contractors', 'cancel')): ?>
                    <?php if ($isSusp): ?>
                      <button type="button" class="btn btn-sm btn-outline-success py-0 px-2 ms-1 btn-activate-co" data-id="<?= (int)$c['id'] ?>" data-name="<?= e($c['company_name']) ?>" title="Reactivate company"><i class="bi bi-check-circle me-1"></i>Activate</button>
                    <?php else: ?>
                      <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 ms-1 btn-suspend-co" data-id="<?= (int)$c['id'] ?>" data-name="<?= e($c['company_name']) ?>" title="Suspend company"><i class="bi bi-pause-circle me-1"></i>Suspend</button>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ====================================================================
         2. WORKERS TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="cWk" role="tabpanel">
      <div class="panel-body border-bottom bg-light-subtle py-2 px-3">
        <div class="row g-2 align-items-center">
          <div class="col-md-5 col-lg-4">
            <div class="input-group input-group-sm">
              <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
              <input type="text" class="form-control" id="searchWorker" placeholder="Search worker, trade or card no…">
            </div>
          </div>
          <div class="col-auto">
            <select class="form-select form-select-sm" id="filterWorkerStatus">
              <option value="all">All Statuses</option>
              <option value="Inside">Inside facility</option>
              <option value="Outside">Outside</option>
              <option value="Blocked">Blocked</option>
            </select>
          </div>
          <div class="col-auto">
            <select class="form-select form-select-sm" id="filterWorkerCompany">
              <option value="0">All Companies</option>
              <?php foreach ($companies as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['company_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="wkTable">
          <thead>
            <tr>
              <th>Worker</th>
              <th>Company</th>
              <th>ID Proof</th>
              <th>Trade</th>
              <th>Medical valid till</th>
              <th>Worker Card</th>
              <th>Presence</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody id="wkTableBody">
            <?php if (empty($workers)): ?>
              <tr><td colspan="8" class="text-center py-5 text-muted">No contractor workers registered yet.</td></tr>
            <?php else: foreach ($workers as $w): 
                $isBlocked = ($w['status'] === 'Blocked');
            ?>
              <tr data-worker-id="<?= (int)$w['id'] ?>" class="<?= $isBlocked ? 'table-danger-subtle' : '' ?>">
                <td>
                  <div class="d-flex align-items-center gap-2">
                    <?php if (!empty($w['photo_url'])): ?>
                      <img src="<?= e(BASE_URL . '/' . ltrim($w['photo_url'], '/')) ?>" alt="" class="rounded-circle border" style="width: 32px; height: 32px; object-fit: cover;">
                    <?php else: ?>
                      <div class="rounded-circle bg-light border d-flex align-items-center justify-content-center text-secondary small fw-bold" style="width: 32px; height: 32px;">
                        <?= strtoupper(substr($w['worker_name'], 0, 1)) ?>
                      </div>
                    <?php endif; ?>
                    <div>
                      <b><?= e($w['worker_name']) ?></b>
                      <?php if ($w['phone']): ?>
                        <div class="small text-muted mono"><i class="bi bi-telephone me-1"></i><?= e($w['phone']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                </td>
                <td><?= e($w['company_name']) ?></td>
                <td class="mono small"><?= e($w['id_proof_masked'] ?: '—') ?></td>
                <td><span class="badge bg-light text-secondary border"><?= e($w['trade']) ?></span></td>
                <td class="small"><?= e($w['medical_display']) ?></td>
                <td class="mono small">
                  <?php if (!empty($w['card_no'])): ?>
                    <a href="worker-card-pdf.php?card=<?= urlencode($w['card_no']) ?>&mode=print" target="_blank" class="text-decoration-none fw-semibold">
                      <?= e($w['card_no']) ?>
                    </a>
                    <span class="badge <?= $w['card_status'] === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-muted border' ?> small py-0 px-1 ms-1">
                      <?= e($w['card_status']) ?>
                    </span>
                  <?php else: ?>
                    <span class="text-muted">— No card</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($w['status'] === 'Inside'): ?>
                    <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>
                  <?php elseif ($w['status'] === 'Blocked'): ?>
                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-slash-circle me-1"></i>Blocked</span>
                  <?php else: ?>
                    <span class="badge bg-light text-secondary border">Outside</span>
                  <?php endif; ?>
                </td>
                <td class="text-end text-nowrap">
                  <a href="<?= e(page_url('contractors', 'add', ['type' => 'worker', 'id' => $w['id'], 'mode' => 'view'])) ?>" class="btn-action-icon view" title="View worker" data-bs-toggle="tooltip"><i class="bi bi-eye"></i></a>
                  <?php if (can('contractors', 'edit')): ?>
                    <a href="<?= e(page_url('contractors', 'add', ['type' => 'worker', 'id' => $w['id'], 'mode' => 'edit'])) ?>" class="btn-action-icon edit" title="Edit worker" data-bs-toggle="tooltip"><i class="bi bi-pencil"></i></a>
                  <?php endif; ?>
                  <?php if (empty($w['card_no']) || $w['card_status'] !== 'Active'): ?>
                    <button type="button" class="btn btn-sm btn-outline-success py-0 px-2 ms-1 btn-issue-card" data-id="<?= (int)$w['id'] ?>" data-name="<?= e($w['worker_name']) ?>" title="Issue Worker Card"><i class="bi bi-credit-card me-1"></i>Issue Card</button>
                  <?php else: ?>
                    <a href="worker-card-pdf.php?card=<?= urlencode($w['card_no']) ?>&mode=print" target="_blank" class="btn btn-sm btn-outline-secondary py-0 px-2 ms-1" title="Print Worker Card"><i class="bi bi-printer me-1"></i>Print</a>
                  <?php endif; ?>
                  <?php if (can('contractors', 'cancel')): ?>
                    <?php if ($isBlocked): ?>
                      <button type="button" class="btn btn-sm btn-outline-success py-0 px-2 ms-1 btn-unblock-worker" data-id="<?= (int)$w['id'] ?>" data-name="<?= e($w['worker_name']) ?>" title="Unblock"><i class="bi bi-check-lg"></i></button>
                    <?php else: ?>
                      <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 ms-1 btn-block-worker" data-id="<?= (int)$w['id'] ?>" data-name="<?= e($w['worker_name']) ?>" title="Block"><i class="bi bi-slash-circle"></i></button>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- ====================================================================
         3. GATE LOG TAB
         ==================================================================== -->
    <div class="tab-pane fade" id="cLog" role="tabpanel">
      <div class="panel-body border-bottom bg-light-subtle py-2 px-3">
        <div class="row g-2 align-items-center">
          <div class="col-auto">
            <input type="date" class="form-control form-control-sm" id="logDateFrom" placeholder="From date">
          </div>
          <div class="col-auto">
            <input type="date" class="form-control form-control-sm" id="logDateTo" placeholder="To date">
          </div>
          <div class="col-auto">
            <select class="form-select form-select-sm" id="logCompanyFilter">
              <option value="0">All Companies</option>
              <?php foreach ($companies as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['company_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-auto">
            <select class="form-select form-select-sm" id="logEventFilter">
              <option value="all">All Events</option>
              <option value="Entry">Entry</option>
              <option value="Exit">Exit</option>
              <option value="Refused">Refused</option>
              <option value="Exception">Exception</option>
            </select>
          </div>
          <div class="col-auto">
            <select class="form-select form-select-sm" id="logGateFilter">
              <option value="0">All Gates</option>
              <?php foreach ($siteGates as $g): ?>
                <option value="<?= (int)$g['id'] ?>"><?= e($g['gate_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-auto ms-auto">
            <button type="button" class="btn btn-sm btn-outline-slate" id="btnExportGateLog" title="Export gate events CSV">
              <i class="bi bi-download me-1"></i>Export CSV
            </button>
          </div>
        </div>
      </div>

      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="gateEventsTable">
          <thead>
            <tr>
              <th>Time</th>
              <th>Worker</th>
              <th>Company</th>
              <th>Event</th>
              <th>Gate</th>
              <th>Guard</th>
              <th>Vehicle</th>
              <th>Remarks / Reasons</th>
            </tr>
          </thead>
          <tbody id="gateEventsTableBody">
            <?php if (empty($gateEvents)): ?>
              <tr><td colspan="8" class="text-center py-5 text-muted">No gate movement events logged yet.</td></tr>
            <?php else: foreach ($gateEvents as $ev): 
                $evCls = match($ev['event_type']) {
                    'Entry'     => 'bg-success-subtle text-success border border-success-subtle',
                    'Exit'      => 'bg-light text-secondary border',
                    'Refused'   => 'bg-danger-subtle text-danger border border-danger-subtle',
                    'Exception' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                    default     => 'bg-light text-dark border',
                };
            ?>
              <tr>
                <td class="mono small">
                  <?= e($ev['time_display']) ?>
                  <span class="sub text-muted d-block"><?= e($ev['date_display']) ?></span>
                </td>
                <td>
                  <b><?= e($ev['worker_name']) ?></b>
                  <?php if ($ev['card_no']): ?>
                    <span class="sub mono text-muted small d-block"><?= e($ev['card_no']) ?></span>
                  <?php endif; ?>
                </td>
                <td><?= e($ev['company_name']) ?></td>
                <td><span class="badge <?= $evCls ?>"><?= e($ev['event_type']) ?></span></td>
                <td><?= e($ev['gate_name'] ?: 'Gate 1') ?></td>
                <td class="small"><?= e($ev['guard_name'] ?: ($ev['guard_user_name'] ?: 'Security')) ?></td>
                <td class="mono small"><?= e($ev['vehicle_number'] ?: '—') ?></td>
                <td class="small">
                  <?php if (!empty($ev['reasons'])): ?>
                    <div class="text-danger fw-medium"><?= e($ev['reasons']) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($ev['remarks'])): ?>
                    <div class="text-secondary"><?= e($ev['remarks']) ?></div>
                  <?php endif; ?>
                  <?php if ($ev['event_type'] === 'Exception' && !empty($ev['exception_by_name'])): ?>
                    <div class="text-muted small">Auth by: <?= e($ev['exception_by_name']) ?></div>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- ========================================================================
     MODAL 1: ADD CONTRACTOR (ctModal)
     ======================================================================== -->
<div class="modal fade" id="ctModal" tabindex="-1" aria-labelledby="ctModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addContractorForm">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="ctModalLabel">Add contractor company</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req" for="ctCo">Company name</label>
            <input class="form-control" name="company_name" id="ctCo" required placeholder="e.g. Kalpataru Civil Projects Pvt Ltd">
            <div class="invalid-feedback">Company name is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="ctRep">Authorised representative</label>
            <input class="form-control" name="representative_name" id="ctRep" required placeholder="Full name of representative">
            <div class="invalid-feedback">Representative name is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="ctPhone">Phone</label>
            <input class="form-control" name="phone" id="ctPhone" placeholder="+91 98220 00000">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="ctEmail">Email</label>
            <input type="email" class="form-control" name="email" id="ctEmail" placeholder="contact@contractor.example">
          </div>
          <div class="col-12">
            <label class="form-label" for="ctAddr">Address</label>
            <input class="form-control" name="address" id="ctAddr" placeholder="Office / registered address">
          </div>

          <div class="col-12"><hr class="my-1"></div>
          <div class="col-12"><h6 class="fw-bold mb-0 text-dark"><i class="bi bi-file-earmark-ruled me-1 text-primary"></i>Initial Work Order Details</h6></div>

          <div class="col-md-4">
            <label class="form-label req" for="ctWoNo">Work order no.</label>
            <input class="form-control text-uppercase" name="work_order_no" id="ctWoNo" required placeholder="e.g. WO-2026-001">
            <div class="invalid-feedback">Work order number is required.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="ctFrom">Valid from</label>
            <input type="date" class="form-control" name="valid_from" id="ctFrom" required value="<?= date('Y-m-d') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="ctTo">Valid till</label>
            <input type="date" class="form-control" name="valid_to" id="ctTo" required value="<?= date('Y-m-d', strtotime('+1 year')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="ctSite">Site</label>
            <select class="form-select" name="site" id="ctSite" required>
              <?php foreach ($SITES as $s): ?>
                <option value="<?= e($s) ?>" <?= $s === $sessionSite ? 'selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="ctDept">Department</label>
            <select class="form-select" name="department" id="ctDept">
              <option value="">— Select department —</option>
              <?php foreach ($departments as $d): ?>
                <option value="<?= e($d['dept_name']) ?>"><?= e($d['dept_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="ctShift">Shift</label>
            <select class="form-select" name="shift" id="ctShift">
              <option value="General (08:00–17:00)">General (08:00–17:00)</option>
              <option value="Shift A (06:00–14:00)">Shift A (06:00–14:00)</option>
              <option value="Shift B (14:00–22:00)">Shift B (14:00–22:00)</option>
              <option value="Night (22:00–06:00)">Night (22:00–06:00)</option>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label">Allowed areas</label>
            <div class="d-flex flex-wrap gap-3">
              <?php foreach (['Production floor','Warehouse','Paint shop','Utilities','Admin block','Logistics bay','Substation'] as $a): ?>
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="allowed_areas[]" value="<?= e($a) ?>" id="ar_<?= md5($a) ?>">
                  <label class="form-check-label" for="ar_<?= md5($a) ?>"><?= e($a) ?></label>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer d-flex justify-content-between">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <div class="d-flex gap-2">
          <button type="submit" class="btn btn-outline-primary" id="btnSaveDraftContractor">Save as Draft</button>
          <button type="submit" class="btn btn-primary" id="btnSaveAuthContractor" data-auth="1">Save and request authorisation</button>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================
     MODAL 2: ADD WORKER (addWorkerModal)
     ======================================================================== -->
<div class="modal fade" id="addWorkerModal" tabindex="-1" aria-labelledby="addWorkerModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <form class="modal-content needs-validation" novalidate id="addWorkerForm" enctype="multipart/form-data">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="addWorkerModalLabel">Add contractor worker</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req" for="awCo">Contractor company</label>
            <select class="form-select" name="contractor_id" id="awCo" required>
              <option value="">— Select company —</option>
              <?php foreach ($companies as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['company_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="invalid-feedback">Please choose contractor company.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="awWo">Work order</label>
            <select class="form-select" name="work_order_id" id="awWo" required>
              <option value="">— Select work order —</option>
            </select>
            <div class="invalid-feedback">Work order is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label req" for="awName">Worker full name</label>
            <input class="form-control" name="worker_name" id="awName" required placeholder="e.g. Ramesh Kumar Gaikwad">
            <div class="invalid-feedback">Worker name is required.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="awPhone">Phone</label>
            <input class="form-control" name="phone" id="awPhone" placeholder="+91 98220 12345">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="awIdType">ID type</label>
            <select class="form-select" name="id_type" id="awIdType" required>
              <option value="Aadhaar" selected>Aadhaar</option>
              <option value="PAN">PAN</option>
              <option value="Driving licence">Driving licence</option>
              <option value="Voter ID">Voter ID</option>
              <option value="Other">Other</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="awIdNum">ID number</label>
            <input class="form-control text-uppercase" name="id_number" id="awIdNum" required placeholder="e.g. 1234 5678 9012">
            <div class="invalid-feedback">ID number is required for card eligibility.</div>
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="awTrade">Trade / Skill</label>
            <input class="form-control" name="trade" id="awTrade" required placeholder="e.g. Electrician / Welder">
          </div>
          <div class="col-md-4">
            <label class="form-label req" for="awMed">Medical valid until</label>
            <input type="date" class="form-control" name="medical_valid_until" id="awMed" required value="<?= date('Y-m-d', strtotime('+1 year')) ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label" for="awBg">Blood group</label>
            <select class="form-select" name="blood_group" id="awBg">
              <option value="">— Optional —</option>
              <option value="A+">A+</option><option value="A-">A-</option>
              <option value="B+">B+</option><option value="B-">B-</option>
              <option value="O+">O+</option><option value="O-">O-</option>
              <option value="AB+">AB+</option><option value="AB-">AB-</option>
            </select>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="awEmerg">Emergency contact</label>
            <input class="form-control" name="emergency_contact" id="awEmerg" placeholder="Name &amp; Phone">
          </div>
          <div class="col-12">
            <label class="form-label" for="awPhoto">Passport photo (Max 2 MB, JPG/PNG)</label>
            <input type="file" class="form-control" name="photo" id="awPhoto" accept="image/jpeg,image/png">
            <div class="form-text small">Photo is required before worker ID card can be issued.</div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="btnSaveWorker">Save Worker</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================
     MODAL 3: BULK IMPORT WORKERS (importModal)
     ======================================================================== -->
<div class="modal fade" id="importModal" tabindex="-1" aria-labelledby="importModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title h5 mb-0 fw-semibold" id="importModalLabel">Bulk import workers</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="small text-secondary mb-2">Upload a CSV file containing worker details. Review row-by-row validation results before committing records to the system.</p>
        <div class="d-flex align-items-center justify-content-between mb-3 p-2 bg-light rounded border">
          <span class="small text-muted"><i class="bi bi-info-circle me-1"></i>Ensure work order numbers match existing authorized work orders.</span>
          <a href="../../api/contractors.php?action=import_template" class="btn btn-sm btn-outline-ink" id="btnDlTemplate">
            <i class="bi bi-download me-1"></i>Download template
          </a>
        </div>

        <form id="importValidateForm" class="mb-3">
          <div class="input-group">
            <input type="file" class="form-control" name="file" id="importCsvFile" accept=".csv" required>
            <button class="btn btn-primary" type="submit" id="btnValidateCsv">
              <i class="bi bi-check2-circle me-1"></i>Validate file
            </button>
          </div>
        </form>

        <div id="importResultsContainer" style="display: none;">
          <div class="d-flex align-items-center justify-content-between mb-2">
            <h6 class="fw-bold mb-0 text-dark" id="importSummaryText">Validation Results</h6>
            <button type="button" class="btn btn-sm btn-success" id="btnCommitImport" disabled>
              <i class="bi bi-cloud-arrow-up me-1"></i>Import valid rows
            </button>
          </div>
          <div class="table-responsive border rounded" style="max-height: 280px; overflow-y: auto;">
            <table class="table table-sm table-striped align-middle mb-0 small" id="importValidationTable">
              <thead class="table-light sticky-top">
                <tr>
                  <th>Line</th>
                  <th>Worker Name</th>
                  <th>Trade</th>
                  <th>Work Order</th>
                  <th>Status</th>
                  <th>Notes</th>
                </tr>
              </thead>
              <tbody id="importValidationTbody"></tbody>
            </table>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<?php
require_once __DIR__ . '/../../includes/footer.php';

$extraScripts = <<<'JS'
<script>
(function() {
  function initContractors() {
    // Tooltips
    if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
      document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => bootstrap.Tooltip.getOrCreateInstance(el));
    }

    // Modal Triggers: Add Contractor & Add Worker
    document.getElementById('openAddContractorBtn')?.addEventListener('click', (e) => {
      e.preventDefault();
      const modalEl = document.getElementById('ctModal');
      if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });

    document.getElementById('openAddWorkerBtn')?.addEventListener('click', (e) => {
      e.preventDefault();
      const modalEl = document.getElementById('addWorkerModal');
      if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    });

  // -------------------------------------------------------------------------
  // 1. FILTERING & SEARCH
  // -------------------------------------------------------------------------
  const searchCo = document.getElementById('searchCompany');
  if (searchCo) {
    searchCo.addEventListener('input', () => {
      const q = searchCo.value.toLowerCase().trim();
      document.querySelectorAll('#coTableBody tr').forEach(tr => {
        const text = tr.textContent.toLowerCase();
        tr.style.display = text.includes(q) ? '' : 'none';
      });
    });
  }

  const searchWk = document.getElementById('searchWorker');
  const filterWkStatus = document.getElementById('filterWorkerStatus');
  const filterWkCo = document.getElementById('filterWorkerCompany');

  function applyWorkerFilters() {
    const q = (searchWk?.value || '').toLowerCase().trim();
    const st = filterWkStatus?.value || 'all';
    const cid = filterWkCo?.value || '0';

    document.querySelectorAll('#wkTableBody tr').forEach(tr => {
      const text = tr.textContent.toLowerCase();
      const matchQ = q === '' || text.includes(q);
      const matchSt = st === 'all' || text.includes(st.toLowerCase());
      tr.style.display = (matchQ && matchSt) ? '' : 'none';
    });
  }
  searchWk?.addEventListener('input', applyWorkerFilters);
  filterWkStatus?.addEventListener('change', applyWorkerFilters);
  filterWkCo?.addEventListener('change', async () => {
    const cid = filterWkCo.value;
    const res = await window.apiFetch('contractors.php', { action: 'list_workers', contractor_id: cid }, 'GET');
    if (res.success) {
      renderWorkersTable(res.data);
    }
  });

  function renderWorkersTable(list) {
    const tbody = document.getElementById('wkTableBody');
    if (!tbody) return;
    if (!list || list.length === 0) {
      tbody.innerHTML = '<tr><td colspan="8" class="text-center py-5 text-muted">No contractor workers found.</td></tr>';
      return;
    }
    let html = '';
    list.forEach(w => {
      const isBlocked = (w.status === 'Blocked');
      const photoHtml = w.photo_url ? `<img src="${window.BASE_URL}/${w.photo_url.replace(/^\//,'')}" class="rounded-circle border" style="width:32px;height:32px;object-fit:cover;">` : `<div class="rounded-circle bg-light border d-flex align-items-center justify-content-center text-secondary small fw-bold" style="width:32px;height:32px;">${(w.worker_name||'W')[0].toUpperCase()}</div>`;
      const cardHtml = w.card_no ? `<a href="worker-card-pdf.php?card=${encodeURIComponent(w.card_no)}&mode=print" target="_blank" class="text-decoration-none fw-semibold">${escapeHtml(w.card_no)}</a><span class="badge ${w.card_status === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-muted border'} small py-0 px-1 ms-1">${escapeHtml(w.card_status)}</span>` : '<span class="text-muted">— No card</span>';
      const statusBadge = w.status === 'Inside' ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>' : (isBlocked ? '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-slash-circle me-1"></i>Blocked</span>' : '<span class="badge bg-light text-secondary border">Outside</span>');

      html += `<tr data-worker-id="${w.id}" class="${isBlocked ? 'table-danger-subtle' : ''}">
        <td><div class="d-flex align-items-center gap-2">${photoHtml}<div><b>${escapeHtml(w.worker_name)}</b>${w.phone ? `<div class="small text-muted mono"><i class="bi bi-telephone me-1"></i>${escapeHtml(w.phone)}</div>` : ''}</div></div></td>
        <td>${escapeHtml(w.company_name)}</td>
        <td class="mono small">${escapeHtml(w.id_proof_masked || '—')}</td>
        <td><span class="badge bg-light text-secondary border">${escapeHtml(w.trade)}</span></td>
        <td class="small">${escapeHtml(w.medical_display || '—')}</td>
        <td class="mono small">${cardHtml}</td>
        <td>${statusBadge}</td>
        <td class="text-end text-nowrap">
          <a href="contractors-add.php?type=worker&id=${w.id}&mode=view" class="btn-action-icon view" title="View worker"><i class="bi bi-eye"></i></a>
          <a href="contractors-add.php?type=worker&id=${w.id}&mode=edit" class="btn-action-icon edit" title="Edit worker"><i class="bi bi-pencil"></i></a>
          ${(!w.card_no || w.card_status !== 'Active') ? `<button type="button" class="btn btn-sm btn-outline-success py-0 px-2 ms-1 btn-issue-card" data-id="${w.id}" data-name="${escapeHtml(w.worker_name)}"><i class="bi bi-credit-card me-1"></i>Issue Card</button>` : `<a href="worker-card-pdf.php?card=${encodeURIComponent(w.card_no)}&mode=print" target="_blank" class="btn btn-sm btn-outline-secondary py-0 px-2 ms-1"><i class="bi bi-printer me-1"></i>Print</a>`}
          ${isBlocked ? `<button type="button" class="btn btn-sm btn-outline-success py-0 px-2 ms-1 btn-unblock-worker" data-id="${w.id}" data-name="${escapeHtml(w.worker_name)}" title="Unblock"><i class="bi bi-check-lg"></i></button>` : `<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 ms-1 btn-block-worker" data-id="${w.id}" data-name="${escapeHtml(w.worker_name)}" title="Block"><i class="bi bi-slash-circle"></i></button>`}
        </td>
      </tr>`;
    });
    tbody.innerHTML = html;
  }

  // -------------------------------------------------------------------------
  // 2. COMPANY ACTIONS (SUSPEND / ACTIVATE / SAVE)
  // -------------------------------------------------------------------------
  document.addEventListener('click', async (e) => {
    const suspBtn = e.target.closest('.btn-suspend-co');
    if (suspBtn) {
      const cid = suspBtn.dataset.id;
      const cname = suspBtn.dataset.name;
      const reason = prompt(`Enter reason for suspending company '${cname}':`);
      if (!reason) return;
      const res = await window.apiFetch('contractors.php', { action: 'suspend_company', id: cid, reason: reason }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Suspended');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    }

    const actBtn = e.target.closest('.btn-activate-co');
    if (actBtn) {
      const cid = actBtn.dataset.id;
      const cname = actBtn.dataset.name;
      if (!confirm(`Reactivate contractor company '${cname}'?`)) return;
      const res = await window.apiFetch('contractors.php', { action: 'activate_company', id: cid }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Reactivated');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    }
  });

  const ctForm = document.getElementById('addContractorForm');
  if (ctForm) {
    ctForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!ctForm.checkValidity()) {
        ctForm.classList.add('was-validated');
        return;
      }
      const formData = new FormData(ctForm);
      const payload = Object.fromEntries(formData.entries());
      payload.action = 'save_company';
      // Gather allowed areas checkboxes
      const areas = [];
      ctForm.querySelectorAll('input[name="allowed_areas[]"]:checked').forEach(cb => areas.push(cb.value));
      payload.allowed_areas = areas;

      const submitter = e.submitter;
      if (submitter && submitter.dataset.auth === '1') {
        payload.request_authorisation = 1;
      }

      try {
        const res = await window.apiFetch('contractors.php', payload, 'POST');
        if (res.success) {
          window.toast(res.message, 'Contractor Saved');
          bootstrap.Modal.getInstance(document.getElementById('ctModal'))?.hide();
          location.reload();
        } else {
          window.toast(res.message, 'Save Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      }
    });
  }

  // -------------------------------------------------------------------------
  // 3. WORKER MODAL: DYNAMIC WORK ORDERS BY CONTRACTOR
  // -------------------------------------------------------------------------
  const awCoSelect = document.getElementById('awCo');
  const awWoSelect = document.getElementById('awWo');
  if (awCoSelect && awWoSelect) {
    awCoSelect.addEventListener('change', async () => {
      const cid = awCoSelect.value;
      awWoSelect.innerHTML = '<option value="">Loading work orders…</option>';
      if (!cid) {
        awWoSelect.innerHTML = '<option value="">— Select work order —</option>';
        return;
      }
      const res = await window.apiFetch('contractors.php', { action: 'get_company', id: cid }, 'GET');
      if (res.success && res.data.work_orders) {
        let opts = '<option value="">— Select work order —</option>';
        res.data.work_orders.forEach(wo => {
          opts += `<option value="${wo.id}">${escapeHtml(wo.work_order_no)} (${escapeHtml(wo.project_name)}) - ${escapeHtml(wo.status)}</option>`;
        });
        awWoSelect.innerHTML = opts;
      } else {
        awWoSelect.innerHTML = '<option value="">No work orders available</option>';
      }
    });
  }

  const addWorkerForm = document.getElementById('addWorkerForm');
  if (addWorkerForm) {
    addWorkerForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (!addWorkerForm.checkValidity()) {
        addWorkerForm.classList.add('was-validated');
        return;
      }
      const formData = new FormData(addWorkerForm);
      formData.append('action', 'save_worker');

      try {
        const res = await window.apiFetch('contractors.php', formData, 'POST');

        if (res.success) {
          window.toast(res.message, 'Worker Added');
          bootstrap.Modal.getInstance(document.getElementById('addWorkerModal'))?.hide();
          location.reload();
        } else {
          window.toast(res.message, 'Worker Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      }
    });
  }

  // -------------------------------------------------------------------------
  // 4. WORKER BLOCK / UNBLOCK / ISSUE CARD
  // -------------------------------------------------------------------------
  document.addEventListener('click', async (e) => {
    const blkBtn = e.target.closest('.btn-block-worker');
    if (blkBtn) {
      const wid = blkBtn.dataset.id;
      const wname = blkBtn.dataset.name;
      const reason = prompt(`Enter reason for blocking worker '${wname}':`);
      if (!reason) return;
      const res = await window.apiFetch('contractors.php', { action: 'block_worker', id: wid, reason: reason }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Worker Blocked');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    }

    const unblkBtn = e.target.closest('.btn-unblock-worker');
    if (unblkBtn) {
      const wid = unblkBtn.dataset.id;
      const wname = unblkBtn.dataset.name;
      if (!confirm(`Unblock worker '${wname}'?`)) return;
      const res = await window.apiFetch('contractors.php', { action: 'unblock_worker', id: wid }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Worker Unblocked');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    }

    const issueBtn = e.target.closest('.btn-issue-card');
    if (issueBtn) {
      const wid = issueBtn.dataset.id;
      const wname = issueBtn.dataset.name;
      if (!confirm(`Issue a new Worker ID Card for '${wname}'?`)) return;
      const res = await window.apiFetch('contractors.php', { action: 'issue_card', worker_id: wid }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Card Issued');
        location.reload();
      } else {
        window.toast(res.message, 'Card Eligibility Failure');
      }
    }
  });

  // -------------------------------------------------------------------------
  // 5. BULK IMPORT VALIDATION & COMMIT
  // -------------------------------------------------------------------------
  const importForm = document.getElementById('importValidateForm');
  const btnCommit = document.getElementById('btnCommitImport');
  let validatedRows = [];

  if (importForm) {
    importForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fileInp = document.getElementById('importCsvFile');
      if (!fileInp.files.length) return;

      const fd = new FormData();
      fd.append('action', 'import_validate');
      fd.append('file', fileInp.files[0]);

      document.getElementById('btnValidateCsv').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Validating…';

      try {
        const res = await fetch(window.BASE_URL + '/api/contractors.php', { method: 'POST', body: fd }).then(r => r.json());
        if (res.success) {
          document.getElementById('importResultsContainer').style.display = 'block';
          document.getElementById('importSummaryText').textContent = res.summary_text;

          validatedRows = res.rows.filter(r => r.valid);
          btnCommit.disabled = (validatedRows.length === 0);
          btnCommit.textContent = `Import ${validatedRows.length} valid rows`;

          const tbody = document.getElementById('importValidationTbody');
          tbody.innerHTML = res.rows.map(r => `
            <tr class="${r.valid ? '' : 'table-danger'}">
              <td class="mono">${r.line}</td>
              <td><b>${escapeHtml(r.name)}</b></td>
              <td>${escapeHtml(r.trade)}</td>
              <td class="mono">${escapeHtml(r.wo)}</td>
              <td>${r.valid ? '<span class="badge bg-success-subtle text-success border border-success-subtle">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Error</span>'}</td>
              <td class="text-danger small">${escapeHtml(r.reasons.join('; '))}</td>
            </tr>
          `).join('');
        } else {
          window.toast(res.message, 'CSV Validation Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        document.getElementById('btnValidateCsv').innerHTML = '<i class="bi bi-check2-circle me-1"></i>Validate file';
      }
    });
  }

  if (btnCommit) {
    btnCommit.addEventListener('click', async () => {
      if (!validatedRows.length) return;
      btnCommit.disabled = true;
      btnCommit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing…';

      try {
        const res = await window.apiFetch('contractors.php', {
          action: 'import_commit',
          rows: validatedRows
        }, 'POST');

        if (res.success) {
          window.toast(res.message, 'Import Successful');
          bootstrap.Modal.getInstance(document.getElementById('importModal'))?.hide();
          location.reload();
        } else {
          window.toast(res.message, 'Import Failed');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        btnCommit.disabled = false;
        btnCommit.innerHTML = '<i class="bi bi-cloud-arrow-up me-1"></i>Import valid rows';
      }
    });
  }

  // -------------------------------------------------------------------------
  // 6. GATE LOG LIVE FILTERS & EXPORT
  // -------------------------------------------------------------------------
  const logFrom = document.getElementById('logDateFrom');
  const logTo = document.getElementById('logDateTo');
  const logCo = document.getElementById('logCompanyFilter');
  const logEv = document.getElementById('logEventFilter');
  const logGt = document.getElementById('logGateFilter');

  async function fetchGateEvents() {
    const params = {
      action: 'list_gate_events',
      date_from: logFrom?.value || '',
      date_to: logTo?.value || '',
      company_id: logCo?.value || 0,
      event_type: logEv?.value || 'all',
      gate_id: logGt?.value || 0
    };
    const res = await window.apiFetch('contractors.php', params, 'GET');
    if (res.success) {
      renderGateEventsTable(res.data);
    }
  }

  [logFrom, logTo, logCo, logEv, logGt].forEach(el => el?.addEventListener('change', fetchGateEvents));

  function renderGateEventsTable(events) {
    const tbody = document.getElementById('gateEventsTableBody');
    if (!tbody) return;
    if (!events || events.length === 0) {
      tbody.innerHTML = '<tr><td colspan="8" class="text-center py-5 text-muted">No gate movement events found for these filters.</td></tr>';
      return;
    }
    let html = '';
    events.forEach(ev => {
      const cls = {
        Entry: 'bg-success-subtle text-success border border-success-subtle',
        Exit: 'bg-light text-secondary border',
        Refused: 'bg-danger-subtle text-danger border border-danger-subtle',
        Exception: 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'
      }[ev.event_type] || 'bg-light text-dark border';

      html += `<tr>
        <td class="mono small">${escapeHtml(ev.time_display)}<span class="sub text-muted d-block">${escapeHtml(ev.date_display)}</span></td>
        <td><b>${escapeHtml(ev.worker_name)}</b>${ev.card_no ? `<span class="sub mono text-muted small d-block">${escapeHtml(ev.card_no)}</span>` : ''}</td>
        <td>${escapeHtml(ev.company_name)}</td>
        <td><span class="badge ${cls}">${escapeHtml(ev.event_type)}</span></td>
        <td>${escapeHtml(ev.gate_name || 'Gate 1')}</td>
        <td class="small">${escapeHtml(ev.guard_name || ev.guard_user_name || 'Security')}</td>
        <td class="mono small">${escapeHtml(ev.vehicle_number || '—')}</td>
        <td class="small">
          ${ev.reasons ? `<div class="text-danger fw-medium">${escapeHtml(ev.reasons)}</div>` : ''}
          ${ev.remarks ? `<div class="text-secondary">${escapeHtml(ev.remarks)}</div>` : ''}
          ${ev.event_type === 'Exception' && ev.exception_by_name ? `<div class="text-muted small">Auth by: ${escapeHtml(ev.exception_by_name)}</div>` : ''}
        </td>
      </tr>`;
    });
    tbody.innerHTML = html;
  }

  // Export gate log CSV
  document.getElementById('btnExportGateLog')?.addEventListener('click', () => {
    const rows = Array.from(document.querySelectorAll('#gateEventsTable tbody tr')).map(tr => {
      return Array.from(tr.querySelectorAll('td')).map(td => td.innerText.replace(/\n+/g, ' ').trim());
    });
    if (!rows.length) return;

    let csv = "\uFEFFTime,Worker,Company,Event,Gate,Guard,Vehicle,Remarks\n";
    rows.forEach(r => {
      csv += r.map(c => `"${c.replace(/"/g, '""')}"`).join(',') + "\n";
    });
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = `contractor_gate_log_${new Date().toISOString().slice(0,10)}.csv`;
    link.click();
  });

    function escapeHtml(str) {
      if (!str) return '';
      return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initContractors);
  } else {
    initContractors();
  }
})();
</script>
JS;

require_once __DIR__ . '/../../includes/footerscript.php';
?>

<?php
$pageTitle = 'Gate operations'; 
$activeNav = 'gate';
require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

// Fetch live data directly from Database
$gateStats = get_gate_stats();
$onsiteVisitors = get_onsite_visitors();
$arrivingNext = get_arriving_next();
$todayExceptions = get_today_exceptions();
$siteGates = get_site_visitor_gates();
$siteMaterialGates = get_site_material_gates();
$canInwardView = can('inward', 'view');
$canOutwardView = can('outward', 'view');

$headerActions = action_btn('Record exception', 'exclamation-triangle', 'exceptionModal', 'btn-outline-ink');
page_header('Gate operations', 'Scan or look up a pass, then record entry or exit. ' . e($currentSite), $headerActions);
?>

<!-- Active Gate Selector & Location Bar -->
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 bg-white p-2 px-3 rounded border">
  <div class="d-flex align-items-center gap-2">
    <label for="activeGateSelect" class="small text-secondary fw-semibold mb-0">
      <i class="bi bi-door-open me-1 text-primary"></i>Active Gate:
    </label>
    <select class="form-select form-select-sm" id="activeGateSelect" style="width: auto; min-width: 170px; font-weight: 600;">
      <?php if (!empty($siteGates)): ?>
        <?php foreach ($siteGates as $g): ?>
          <option value="<?= (int)$g['id'] ?>">
            <?= e($g['gate_name']) ?> (<?= e(ucfirst($g['gate_type'])) ?>)
          </option>
        <?php endforeach; ?>
      <?php else: ?>
        <option value="1">Gate 1 (Visitor)</option>
      <?php endif; ?>
    </select>
  </div>
  <div class="text-secondary small">
    <i class="bi bi-building me-1"></i>Current Facility: <strong class="text-dark"><?= e($currentSite) ?></strong>
  </div>
</div>

<!-- Real-time Occupancy & Gate Counters -->
<div class="occupancy mb-3">
  <div>
    <span class="big" id="occCount"><?= (int)($gateStats['people_inside'] ?? 0) ?></span>
    <small>people on site (<span id="occVisits"><?= (int)$gateStats['inside'] ?></span> visits)</small>
  </div>
  <div class="split">
    <div><b id="statEntered"><?= (int)$gateStats['entered'] ?></b><small>visits entered today</small></div>
    <div><b id="statExited"><?= (int)$gateStats['exited'] ?></b><small>visits exited today</small></div>
    <div><b id="statExpected"><?= (int)$gateStats['expected'] ?></b><small id="statExpectedSub">expected visits (<?= (int)($gateStats['expected_apt'] ?? 0) ?> apt Â· <?= (int)($gateStats['expected_walkin'] ?? 0) ?> walk-in)</small></div>
    <div><b id="statOverdue" class="<?= (int)$gateStats['overdue'] > 0 ? 'text-danger' : '' ?>"><?= (int)$gateStats['overdue'] ?></b><small>overdue</small></div>
  </div>
</div>

<!-- Scan & Lookup Input Box -->
<div class="scan-box">
  <i class="bi bi-qr-code-scan fs-2 text-primary"></i>
  <input id="scanInput" class="form-control" placeholder="Scan QR or type pass no., name, phone, appointment ref" autofocus aria-label="Scan or search">
  <button class="btn btn-ink btn-lg px-4" id="scanBtn">
    <i class="bi bi-search me-1"></i>Look up
  </button>
</div>

<!-- Real-time Result & Compliance Checklist Box -->
<div class="scan-result" id="scanResult" role="status" aria-live="polite"></div>

<?php if ($canInwardView): ?>
<div class="panel mb-3" id="inwardMaterialPanel" hidden>
  <div class="panel-head"><h2>Inward material</h2></div>
  <div class="panel-body" id="inwardMaterialBody"></div>
</div>
<?php endif; ?>
<?php if ($canOutwardView): ?>
<div class="panel mb-3" id="outwardMaterialPanel" hidden>
  <div class="panel-head"><h2>Outward material</h2></div>
  <div class="panel-body" id="outwardMaterialBody"></div>
</div>
<?php endif; ?>

<!-- Contractor Worker Gate Scan Panel -->
<div class="panel mb-3" id="contractorWorkerPanel" hidden>
  <div class="panel-head d-flex justify-content-between align-items-center">
    <h2><i class="bi bi-person-badge text-primary me-2"></i>Contractor Worker Verification</h2>
    <span class="badge" id="cwStatusPill"></span>
  </div>
  <div class="panel-body" id="contractorWorkerBody"></div>
</div>

<div class="row g-3 mt-1">
  <!-- Currently on site Table Panel -->
  <div class="col-xl-8">
    <div class="panel">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Currently on site</h2>
        <span class="badge bg-light text-dark border mono" id="onsiteBadgeCount">
          <?= count($onsiteVisitors) ?> visits Inside
        </span>
      </div>
      <?php table_tools('onsiteTable', 'Filter by name, pass or host'); ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="onsiteTable">
          <thead>
            <tr>
              <th>Pass</th>
              <th>Name</th>
              <th>Host</th>
              <th>Gate</th>
              <th>In</th>
              <th>Inside for</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody id="onsiteTbody">
            <?php if (empty($onsiteVisitors)): ?>
              <tr class="empty-onsite-row">
                <td colspan="7" class="text-center py-4 text-muted">
                  <i class="bi bi-people me-1"></i>No visitors currently on site.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($onsiteVisitors as $o): ?>
                <tr data-pass="<?= e($o['pass']) ?>" data-log-id="<?= (int)$o['log_id'] ?>" class="<?= !empty($o['overstay_minutes']) ? 'table-danger' : '' ?>">
                  <td class="ref mono fw-bold text-dark"><?= e($o['pass']) ?></td>
                  <td>
                    <div class="d-flex align-items-center gap-2">
                      <span class="fw-semibold text-dark"><?= e($o['name']) ?></span>
                      <?= visit_type_badge($o['type'] ?? '', (int)($o['is_walkin'] ?? 0) === 1) ?>
                    </div>
                    <span class="sub text-secondary d-block"><?= e($o['company']) ?></span>
                    <span class="sub text-primary d-block"><?= e($o['occupancy_label'] ?? '') ?></span>
                    <?php if (!empty($o['companions'])): ?><span class="sub text-secondary d-block">With: <?= e(implode(', ', array_column($o['companions'], 'name'))) ?></span><?php endif; ?>
                  </td>
                  <td><?= e($o['host']) ?></td>
                  <td class="text-nowrap"><?= e($o['gate']) ?></td>
                  <td class="mono"><?= e($o['in']) ?></td>
                  <td class="mono">
                    <?= e($o['duration']) ?>
                    <?php if (!empty($o['is_overdue'])): ?>
                      <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1" title="Still inside <?= (int)$o['overstay_minutes'] ?> minutes after pass expiry">Overstay</span>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <div class="d-inline-flex gap-2 align-items-center justify-content-end">
                      <a href="<?= page_url('passes', 'add', ['id' => $o['pass'], 'mode' => 'view']) ?>" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip">
                        <i class="bi bi-eye"></i>
                      </a>
                      <button type="button" class="btn btn-sm btn-outline-danger checkout-row-btn d-inline-flex align-items-center gap-1" data-pass="<?= e($o['pass']) ?>" data-name="<?= e($o['name']) ?>" data-log-id="<?= (int)$o['log_id'] ?>" title="Record visitor exit">
                        <i class="bi bi-box-arrow-right"></i>
                        <span>Check out</span>
                      </button>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Right Column Panels -->
  <div class="col-xl-4">
    <!-- Arriving next Panel -->
    <div class="panel mb-3">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Arriving next</h2>
        <span class="badge bg-primary-subtle text-primary border border-primary-subtle" id="arrivingBadgeCount">
          <?= count($arrivingNext) ?> today
        </span>
      </div>
      <ul class="list-group list-group-flush" id="arrivingList">
        <?php if (empty($arrivingNext)): ?>
          <li class="list-group-item text-center py-4 text-muted small">
            <i class="bi bi-calendar-check me-1"></i>No more expected arrivals today.
          </li>
        <?php else: ?>
          <?php foreach ($arrivingNext as $a): ?>
            <li class="list-group-item arriving-item py-2" style="cursor:pointer;" data-ref="<?= e($a['ref']) ?>" title="Click to look up pass / appointment">
              <div class="d-flex justify-content-between align-items-center">
                <div class="d-flex align-items-center gap-2">
                  <b class="text-dark"><?= e($a['visitor']) ?></b>
                  <?= visit_type_badge($a['type'] ?? '', (int)($a['is_walkin'] ?? 0) === 1) ?>
                </div>
                <span class="mono fw-semibold text-primary badge bg-light border text-dark"><?= e($a['time']) ?></span>
              </div>
              <span class="sub text-secondary d-block mt-1">Host: <?= e($a['host']) ?> Â· <span class="mono fw-medium"><?= e($a['ref']) ?></span></span>
            </li>
          <?php endforeach; ?>
        <?php endif; ?>
      </ul>
    </div>

    <?php if ($canInwardView): ?>
    <div class="panel mb-3" id="awaitingReceiptPanel">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Awaiting receipt</h2>
        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" id="awaitingReceiptCount">0</span>
      </div>
      <ul class="list-group list-group-flush" id="awaitingReceiptList">
        <li class="list-group-item text-center py-4 text-muted small">Loading inward passes…</li>
      </ul>
    </div>
    <?php endif; ?>

    <?php if ($canOutwardView): ?>
    <div class="panel mb-3" id="awaitingReleasePanel">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Awaiting release</h2>
        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" id="awaitingReleaseCount">0</span>
      </div>
      <ul class="list-group list-group-flush" id="awaitingReleaseList">
        <li class="list-group-item text-center py-4 text-muted small">Loading outward passes…</li>
      </ul>
    </div>
    <?php endif; ?>

    <!-- Exceptions today Panel -->
    <div class="panel">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2>Exceptions today</h2>
        <span class="badge bg-light text-dark border" id="exceptionBadgeCount">
          <?= count($todayExceptions) ?>
        </span>
      </div>
      <ul class="list-group list-group-flush" id="exceptionList" style="max-height: 380px; overflow-y: auto;">
        <?php if (empty($todayExceptions)): ?>
          <li class="list-group-item text-center py-4 text-muted small">
            <i class="bi bi-shield-check me-1"></i>No exceptions logged today.
          </li>
        <?php else: ?>
          <?php foreach ($todayExceptions as $ex): 
            $icon = match(strtolower($ex['action'])) {
              'denied entry'        => 'x-octagon text-danger',
              'invalid pass'        => 'exclamation-triangle text-warning',
              'emergency override'  => 'shield-check text-success',
              'overstay alert'      => 'clock-history text-danger',
              default               => 'info-circle text-secondary'
            };
          ?>
            <li class="list-group-item py-2">
              <div class="d-flex align-items-center justify-content-between">
                <span class="fw-semibold text-dark">
                  <i class="bi bi-<?= $icon ?> me-1"></i><?= e($ex['action']) ?>
                </span>
                <span class="mono text-muted small"><?= e($ex['time']) ?></span>
              </div>
              <div class="small text-secondary mt-1">
                Ref: <span class="mono text-dark fw-medium"><?= e($ex['ref']) ?></span> Â· <?= e($ex['reason']) ?>
              </div>
              <div class="sub text-muted" style="font-size: 0.75rem;">Guard: <?= e($ex['actor']) ?></div>
            </li>
          <?php endforeach; ?>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</div>

<!-- Modal: Record Gate Exception -->
<?php
modal_open('exceptionModal', 'Record gate exception', 'modal-md', 'Save exception', 'Exception recorded in audit trail');
?>
<div class="row g-3">
  <div class="col-12">
    <label class="form-label req" for="exType">Exception Type</label>
    <select class="form-select" id="exType" required>
      <option value="">Select type...</option>
      <option value="Denied entry">Denied entry</option>
      <option value="Invalid pass">Invalid pass</option>
      <option value="Wrong gate">Wrong gate</option>
      <option value="Emergency override">Emergency override</option>
      <option value="Timestamp corrected">Timestamp corrected</option>
    </select>
  </div>
  <div class="col-12">
    <label class="form-label" for="exPerson">Person / Pass Reference</label>
    <input type="text" class="form-control" id="exPerson" placeholder="e.g. GP-26-00001 or Visitor Name">
  </div>
  <div class="col-12">
    <label class="form-label req" for="exReason">Reason / Observation</label>
    <textarea class="form-control" id="exReason" rows="3" required placeholder="Mandatory reason explaining this security exception..."></textarea>
  </div>
  <div class="col-12 small text-secondary">
    <i class="bi bi-shield-lock me-1"></i>All gate exceptions are written to the immutable system audit trail with your name and timestamp.
  </div>
</div>
<?php modal_close('Save exception'); ?>

<!-- Modal: Select Visitor / Pass Candidate -->
<div class="modal fade" id="multipleVisitorsModal" tabindex="-1" aria-hidden="true" aria-labelledby="multiVisitorModalTitle">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 shadow">
      <div class="modal-header border-bottom pb-3">
        <h5 class="modal-title d-flex align-items-center gap-2 fw-semibold text-dark" id="multiVisitorModalTitle">
          <i class="bi bi-people-fill text-primary"></i>
          <span>Select Visitor / Pass</span>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body py-3">
        <div class="alert alert-light border d-flex align-items-center justify-content-between py-2 px-3 mb-3 small text-secondary">
          <div class="d-flex align-items-center gap-2">
            <i class="bi bi-info-circle text-primary"></i>
            <span>Multiple matches found for â€œ<strong id="multiCandidatesQuery" class="text-dark"></strong>â€. Select the relevant visitor or pass to proceed:</span>
          </div>
          <span class="badge bg-light text-dark border mono" id="multiCandidatesCountBadge">0 matches</span>
        </div>
        <div class="candidate-list-wrapper d-flex flex-column gap-2" id="multiCandidatesList">
          <!-- Dynamically populated candidate cards -->
        </div>
      </div>
      <div class="modal-footer border-top pt-2 pb-2">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
      </div>
    </div>
  </div>
</div>

<?php if ($canOutwardView):
modal_open('gateOutwardModal', 'Release outward material at gate', 'modal-lg', 'Confirm release', 'Release recorded');
?>
<input type="hidden" id="gateOutwardId">
<div class="table-responsive">
  <table class="table table-sm align-middle mb-3">
    <thead>
      <tr>
        <th>Item</th>
        <th>Approved</th>
        <th>Released quantity</th>
      </tr>
    </thead>
    <tbody id="gateOutwardItems">
      <tr><td colspan="3" class="text-muted">Loading items...</td></tr>
    </tbody>
  </table>
</div>
<div class="row g-3">
  <div class="col-md-6">
    <label class="form-label req" for="gateOutwardGate">Gate</label>
    <select class="form-select" id="gateOutwardGate" required></select>
    <div class="small text-danger mt-1" id="gateOutwardGateError" hidden><i class="bi bi-exclamation-triangle me-1"></i>No material gate configured. Ask an administrator to add one.</div>
  </div>
  <div class="col-md-6">
    <label class="form-label req" for="gateOutwardVehicle">Vehicle number</label>
    <input class="form-control" id="gateOutwardVehicle" required placeholder="e.g. MH12AB1234">
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateOutwardDriver">Driver name</label>
    <input class="form-control" id="gateOutwardDriver" placeholder="Driver full name">
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateOutwardDriverPhone">Driver phone</label>
    <input class="form-control" id="gateOutwardDriverPhone" placeholder="Mobile number">
  </div>
  <div class="col-md-12">
    <label class="form-label" for="gateOutwardRemarks">Remarks</label>
    <input class="form-control" id="gateOutwardRemarks" placeholder="Optional release remarks">
  </div>
</div>
<?php
$canGateOverride = can('outward', 'create') && in_array((string)($_SESSION['role'] ?? ''), ['super_admin', 'org_admin'], true);
if ($canGateOverride): ?>
<div class="form-check form-switch mt-3">
  <input class="form-check-input" type="checkbox" id="gateOutwardOverride">
  <label class="form-check-label" for="gateOutwardOverride">Audited approval override</label>
</div>
<div class="mt-2" id="gateOutwardOverrideReasonWrap" hidden>
  <label class="form-label req" for="gateOutwardOverrideReason">Override reason</label>
  <textarea class="form-control" id="gateOutwardOverrideReason" rows="2" placeholder="Required reason for emergency override..."></textarea>
</div>
<?php endif; ?>
<?php modal_close('Confirm release'); ?>

<?php
modal_open('gateReturnModal', 'Record material return at gate', 'modal-lg', 'Record return', 'Return recorded');
?>
<input type="hidden" id="gateReturnId">
<div class="alert alert-light border py-2 px-3 mb-3 small" id="gateReturnSummary">
  <!-- Filled dynamically -->
</div>
<div class="row g-3">
  <div class="col-md-6">
    <label class="form-label req" for="gateReturnQty">Quantity to return</label>
    <input class="form-control" id="gateReturnQty" type="number" step="0.01" min="0.01" required placeholder="Quantity">
    <div class="form-text" id="gateReturnMaxHelp">Maximum returnable: <span id="gateReturnMaxQty" class="fw-bold">0</span></div>
  </div>
  <div class="col-md-6">
    <label class="form-label req" for="gateReturnCondition">Condition</label>
    <select class="form-select" id="gateReturnCondition" required>
      <option value="Good" selected>Good</option>
      <option value="Damaged">Damaged</option>
      <option value="Rejected">Rejected</option>
    </select>
  </div>
  <div class="col-md-6">
    <label class="form-label req" for="gateReturnGate">Return Gate</label>
    <select class="form-select" id="gateReturnGate" required></select>
    <div class="small text-danger mt-1" id="gateReturnGateError" hidden><i class="bi bi-exclamation-triangle me-1"></i>No material gate configured. Ask an administrator to add one.</div>
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateReturnVehicle">Vehicle number</label>
    <input class="form-control" id="gateReturnVehicle" placeholder="e.g. MH12AB1234">
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateReturnDriver">Driver name</label>
    <input class="form-control" id="gateReturnDriver" placeholder="Driver full name">
  </div>
  <div class="col-md-12">
    <label class="form-label" id="gateReturnRemarksLabel" for="gateReturnRemarks">Remarks</label>
    <textarea class="form-control" id="gateReturnRemarks" rows="2" placeholder="Required if condition is Damaged or Rejected; otherwise optional"></textarea>
    <div class="text-danger small mt-1" id="gateReturnRemarksError" hidden><i class="bi bi-exclamation-triangle me-1"></i>Remarks are required when condition is Damaged or Rejected.</div>
  </div>
</div>
<?php modal_close('Record return'); ?>
<?php endif; ?>

<?php if ($canInwardView):
modal_open('gateInwardReceiveModal', 'Record inward material receipt at gate', 'modal-lg', 'Confirm receipt', 'Receipt recorded');
?>
<input type="hidden" id="gateInwardReceiveId">
<div class="table-responsive">
  <table class="table table-sm align-middle mb-3">
    <thead>
      <tr>
        <th>Item</th>
        <th>Ordered</th>
        <th>Received so far</th>
        <th style="width:130px;">Receive now</th>
        <th style="width:105px;">Damaged</th>
        <th style="width:105px;">Rejected</th>
      </tr>
    </thead>
    <tbody id="gateInwardReceiveItems">
      <tr><td colspan="6" class="text-muted">Loading items...</td></tr>
    </tbody>
  </table>
</div>
<div class="row g-3">
  <div class="col-md-6">
    <label class="form-label req" for="gateInwardReceiveGate">Gate</label>
    <select class="form-select" id="gateInwardReceiveGate" required></select>
    <div class="small text-danger mt-1" id="gateInwardReceiveGateError" hidden><i class="bi bi-exclamation-triangle me-1"></i>No material gate configured. Ask an administrator to add one.</div>
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateInwardReceiveVehicle">Vehicle number</label>
    <input class="form-control" id="gateInwardReceiveVehicle" placeholder="e.g. MH12AB1234">
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateInwardReceiveDriver">Driver name</label>
    <input class="form-control" id="gateInwardReceiveDriver" placeholder="Driver full name">
  </div>
  <div class="col-md-6">
    <label class="form-label" for="gateInwardReceiveDriverPhone">Driver phone</label>
    <input class="form-control" id="gateInwardReceiveDriverPhone" placeholder="Mobile number">
  </div>
  <div class="col-md-12">
    <label class="form-label" for="gateInwardReceiveRemarks">Remarks</label>
    <input class="form-control" id="gateInwardReceiveRemarks" placeholder="Optional receipt remarks">
  </div>
  <div class="col-md-12">
    <div class="form-check">
      <input class="form-check-input" type="checkbox" id="gateInwardReceiveAck" required checked>
      <label class="form-check-label small" for="gateInwardReceiveAck">I confirm that items and quantities received at this gate match the physical delivery.</label>
    </div>
  </div>
</div>
<?php modal_close('Confirm receipt'); ?>

<?php
modal_open('gateVehicleExitModal', 'Record vehicle exit', 'modal-md', 'Confirm exit', 'Vehicle exit recorded');
?>
<input type="hidden" id="gateVehicleExitMovementId">
<div class="mb-3">
  <label class="form-label req" for="gateVehicleExitGate">Exit Gate</label>
  <select class="form-select" id="gateVehicleExitGate" required></select>
  <div class="small text-danger mt-1" id="gateVehicleExitGateError" hidden><i class="bi bi-exclamation-triangle me-1"></i>No material gate configured. Ask an administrator to add one.</div>
</div>
<div class="mb-3">
  <label class="form-label" for="gateVehicleExitVehicle">Vehicle number</label>
  <input class="form-control" id="gateVehicleExitVehicle" readonly>
</div>
<div class="mb-3">
  <label class="form-label" for="gateVehicleExitRemarks">Remarks</label>
  <input class="form-control" id="gateVehicleExitRemarks" placeholder="Optional exit remarks">
</div>
<?php modal_close('Confirm exit'); ?>
<?php endif; ?>
<?php
require_once __DIR__ . '/../../includes/footer.php';

$readonly = !can('gate', 'create') ? 'true' : 'false';
$canForceClose = json_encode(in_array((string)($currentUser['role'] ?? ''), ['security', 'org_admin', 'super_admin'], true));
$canParkingOverride = json_encode(in_array((string)($currentUser['role'] ?? ''), ['stores', 'org_admin', 'super_admin'], true));
$canContractorException = json_encode(in_array((string)($currentUser['role'] ?? ''), ['ehs', 'org_admin', 'super_admin'], true));
$canInwardViewJs = $canInwardView ? 'true' : 'false';
$canOutwardViewJs = $canOutwardView ? 'true' : 'false';
$inwardListUrl = json_encode(page_url('material-inward', 'list'));
$inwardPdfUrl = json_encode(url('pages/material-inward/inward-pass-pdf.php'));
$outwardListUrl = json_encode(page_url('material-outward', 'list'));
$outwardPdfUrl = json_encode(url('pages/material-outward/outward-pass-pdf.php'));
$apiUrl = url('api/gate.php');
$siteMaterialGatesJson = json_encode($siteMaterialGates);
$extraScripts = <<<JS
<script>
const RO = {$readonly};
const CAN_FORCE_CLOSE = {$canForceClose};
const CAN_PARKING_OVERRIDE = {$canParkingOverride};
const CAN_CONTRACTOR_EXCEPTION = {$canContractorException};
const CAN_INWARD_VIEW = {$canInwardViewJs};
const CAN_OUTWARD_VIEW = {$canOutwardViewJs};
const INWARD_LIST_URL = {$inwardListUrl};
const INWARD_PDF_URL = {$inwardPdfUrl};
const OUTWARD_LIST_URL = {$outwardListUrl};
const OUTWARD_PDF_URL = {$outwardPdfUrl};
const API_URL = '{$apiUrl}';
const SITE_MATERIAL_GATES = {$siteMaterialGatesJson};

let activeInwardPass = null;
let activeInwardGates = SITE_MATERIAL_GATES;
let activeOutwardPass = null;
let activeOutwardGates = SITE_MATERIAL_GATES;

function populateGateSelect(selectEl, errorEl, gates, submitBtn) {
  if (!selectEl) return;
  const list = Array.isArray(gates) ? gates : [];
  selectEl.innerHTML = '';
  if (!list.length) {
    selectEl.disabled = true;
    if (errorEl) errorEl.hidden = false;
    if (submitBtn) submitBtn.disabled = true;
    const opt = document.createElement('option');
    opt.value = '';
    opt.textContent = 'No material gate configured';
    selectEl.appendChild(opt);
  } else {
    selectEl.disabled = false;
    if (errorEl) errorEl.hidden = true;
    if (submitBtn) submitBtn.disabled = false;
    list.forEach(g => {
      const opt = document.createElement('option');
      opt.value = g.id;
      const typeStr = (g.gate_type && typeof g.gate_type === 'string') ? ` (\${g.gate_type.charAt(0).toUpperCase() + g.gate_type.slice(1)})` : '';
      opt.textContent = `\${g.gate_name}\${typeStr}`;
      selectEl.appendChild(opt);
    });
  }
}

const box = document.getElementById('scanResult');
const inp = document.getElementById('scanInput');
const scanBtn = document.getElementById('scanBtn');
const gateSelect = document.getElementById('activeGateSelect');
let activeLookupData = null;

// Refresh Live Occupancy & Gate Stats via AJAX
async function refreshStats() {
  try {
    const res = await window.apiFetch('gate.php', { action: 'stats' }, 'GET');
    if (res.success && res.data) {
      const d = res.data;
      const occEl = document.getElementById('occCount');
      const inEl = document.getElementById('statEntered');
      const outEl = document.getElementById('statExited');
      const expEl = document.getElementById('statExpected');
      const ovEl = document.getElementById('statOverdue');

      if (occEl) occEl.textContent = d.people_inside ?? 0;
      const visitEl = document.getElementById('occVisits');
      if (visitEl) visitEl.textContent = d.inside ?? 0;
      if (inEl) inEl.textContent = d.entered ?? 0;
      if (outEl) outEl.textContent = d.exited ?? 0;
      if (expEl) {
        expEl.textContent = d.expected ?? 0;
        const subEl = document.getElementById('statExpectedSub');
        if (subEl && (d.expected_apt !== undefined || d.expected_walkin !== undefined)) {
          subEl.textContent = `expected (\${d.expected_apt ?? 0} apt Â· \${d.expected_walkin ?? 0} walk-in)`;
        }
      }
      if (ovEl) {
        ovEl.textContent = d.overdue ?? 0;
        if (d.overdue > 0) ovEl.classList.add('text-danger');
        else ovEl.classList.remove('text-danger');
      }
    }
  } catch (err) {
    console.warn('Could not refresh gate stats:', err);
  }
}

// Refresh Onsite Table via AJAX
async function refreshOnsiteTable() {
  try {
    const res = await window.apiFetch('gate.php', { action: 'onsite' }, 'GET');
    const tbody = document.getElementById('onsiteTbody');
    const badgeEl = document.getElementById('onsiteBadgeCount');
    if (!tbody) return;

    if (res.success && Array.isArray(res.data)) {
      const rows = res.data;
      if (badgeEl) badgeEl.textContent = rows.length + ' visits Inside';

      if (rows.length === 0) {
        tbody.innerHTML = '<tr class="empty-onsite-row"><td colspan="7" class="text-center py-4 text-muted"><i class="bi bi-people me-1"></i>No visitors currently on site.</td></tr>';
        return;
      }

      tbody.innerHTML = rows.map(o => {
        const overstayBadge = o.overstay_minutes ? `<span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1" title="Still inside \${o.overstay_minutes} minutes after pass expiry">Overstay</span>` : '';
        const viewUrl = window.BASE_URL + '/pages/passes/passes-add.php?id=' + encodeURIComponent(o.pass) + '&mode=view';
        return `
          <tr data-pass="\${escapeHtml(o.pass)}" data-log-id="\${o.log_id}" class="\${o.overstay_minutes ? 'table-danger' : ''}">
            <td class="ref mono fw-bold text-dark">\${escapeHtml(o.pass)}</td>
            <td>
              <div class="d-flex align-items-center gap-2">
                <span class="fw-semibold text-dark">\${escapeHtml(o.name)}</span>
                \${(o.is_walkin || o.type === 'Walk-in')
                  ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>'
                  : '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>'}
              </div>
              <span class="sub text-secondary d-block">\${escapeHtml(o.company)}</span>
              <span class="sub text-primary d-block">\${escapeHtml(o.occupancy_label || '')}</span>
              \${(o.companions || []).length ? '<span class="sub text-secondary d-block">With: ' + escapeHtml(o.companions.map(c => c.name).join(', ')) + '</span>' : ''}
            </td>
            <td>\${escapeHtml(o.host)}</td>
            <td class="text-nowrap">\${escapeHtml(o.gate)}</td>
            <td class="mono">\${escapeHtml(o.in)}</td>
            <td class="mono">\${escapeHtml(o.duration)}\${overstayBadge}</td>
            <td class="text-end">
              <div class="d-inline-flex gap-2 align-items-center justify-content-end">
                <a href="\${viewUrl}" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip">
                  <i class="bi bi-eye"></i>
                </a>
                <button type="button" class="btn btn-sm btn-outline-danger checkout-row-btn d-inline-flex align-items-center gap-1" data-pass="\${escapeHtml(o.pass)}" data-name="\${escapeHtml(o.name)}" data-log-id="\${o.log_id}" title="Record visitor exit">
                  <i class="bi bi-box-arrow-right"></i>
                  <span>Check out</span>
                </button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    }
  } catch (err) {
    console.warn('Could not refresh onsite table:', err);
  }
}

// Refresh Exceptions List via AJAX
async function refreshExceptions() {
  try {
    const res = await window.apiFetch('gate.php', { action: 'exceptions' }, 'GET');
    const listEl = document.getElementById('exceptionList');
    const badgeEl = document.getElementById('exceptionBadgeCount');
    if (!listEl) return;

    if (res.success && Array.isArray(res.data)) {
      const items = res.data;
      if (badgeEl) badgeEl.textContent = items.length;
      if (items.length === 0) {
        listEl.innerHTML = '<li class="list-group-item text-center py-4 text-muted small"><i class="bi bi-shield-check me-1"></i>No exceptions logged today.</li>';
        return;
      }

      listEl.innerHTML = items.map(ex => {
        let icon = 'info-circle text-secondary';
        const a = (ex.action || '').toLowerCase();
        if (a === 'denied entry') icon = 'x-octagon text-danger';
        else if (a === 'invalid pass') icon = 'exclamation-triangle text-warning';
        else if (a === 'emergency override') icon = 'shield-check text-success';
        else if (a === 'overstay alert') icon = 'clock-history text-danger';
        else if (a === 'exit with missing headcount') icon = 'people-fill text-warning';

        return `
          <li class="list-group-item py-2">
            <div class="d-flex align-items-center justify-content-between">
              <span class="fw-semibold text-dark"><i class="bi bi-\${icon} me-1"></i>\${escapeHtml(ex.action)}</span>
              <span class="mono text-muted small">\${escapeHtml(ex.time)}</span>
            </div>
            <div class="small text-secondary mt-1">Ref: <span class="mono text-dark fw-medium">\${escapeHtml(ex.ref)}</span> Â· \${escapeHtml(ex.reason)}</div>
            <div class="sub text-muted" style="font-size: 0.75rem;">Guard: \${escapeHtml(ex.actor)}</div>
            \${ex.ratification_status ? `<div class="small fw-semibold \${ex.ratification_status.includes('Overdue') ? 'text-danger' : 'text-warning'}">\${escapeHtml(ex.ratification_status)}\${ex.ratification_due_at ? ` by \${escapeHtml(ex.ratification_due_at)}` : ''}</div>` : ''}
          </li>
        `;
      }).join('');
    }
  } catch (err) {}
}

// Refresh Arriving Next List via AJAX
async function refreshArriving() {
  try {
    const res = await window.apiFetch('gate.php', { action: 'arriving' }, 'GET');
    const listEl = document.getElementById('arrivingList');
    const badgeEl = document.getElementById('arrivingBadgeCount');
    if (!listEl) return;

    if (res.success && Array.isArray(res.data)) {
      const items = res.data;
      if (badgeEl) badgeEl.textContent = items.length + ' today';
      if (items.length === 0) {
        listEl.innerHTML = '<li class="list-group-item text-center py-4 text-muted small"><i class="bi bi-calendar-check me-1"></i>No more expected arrivals today.</li>';
        return;
      }

      listEl.innerHTML = items.map(a => {
        const typeBadge = (a.is_walkin || a.type === 'Walk-in')
          ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>'
          : '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>';
        return `
          <li class="list-group-item arriving-item py-2" style="cursor:pointer;" data-ref="\${escapeHtml(a.ref)}" title="Click to look up pass / appointment">
            <div class="d-flex justify-content-between align-items-center">
              <div class="d-flex align-items-center gap-2">
                <b class="text-dark">\${escapeHtml(a.visitor)}</b>
                \${typeBadge}
              </div>
              <span class="mono fw-semibold text-primary badge bg-light border text-dark">\${escapeHtml(a.time)}</span>
            </div>
            <span class="sub text-secondary d-block mt-1">Host: \${escapeHtml(a.host)} Â· <span class="mono fw-medium">\${escapeHtml(a.ref)}</span></span>
          </li>
        `;
      }).join('');
    }
  } catch (err) {}
}

function escapeHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

async function materialLookup(q) {
  const panel = document.getElementById('inwardMaterialPanel');
  const body = document.getElementById('inwardMaterialBody');
  if (!panel || !body) return;
  const query = String(q || '').trim();
  panel.hidden = false;
  body.innerHTML = '<div class="text-secondary py-2"><span class="spinner-border spinner-border-sm me-2"></span>Looking up inward pass…</div>';
  try {
    const res = await window.apiFetch('index.php', { resource: 'material_inward', action: 'gate_lookup', q: query }, 'GET');
    const data = res.data || {};
    if (data.pass) {
      const pass = data.pass;
      activeInwardPass = pass;
      activeInwardGates = data.gates || SITE_MATERIAL_GATES || [];
      const items = pass.items || [];
      if (!['Approved', 'Partially received'].includes(pass.status)) refreshExceptions();
      const phase = pass.phase || data.phase || 'ready';
      let checksHeading = 'Release checks';
      if (phase === 'done') {
        checksHeading = 'Gate history';
      } else if (phase === 'blocked') {
        checksHeading = "Why this pass can't be used";
      }
      const checks = (pass.checks || []).map(check => {
        const cls = check.ok ? 'text-success' : (check.warning || check.label === 'Approval complete' || check.label === 'Open for receipt' ? 'text-warning' : 'text-danger');
        const icon = check.ok ? 'check-circle-fill' : 'exclamation-triangle-fill';
        return `<li class="\${cls}"><i class="bi bi-\${icon} me-2"></i><span class="fw-semibold">\${escapeHtml(check.label)}</span><span class="ms-2">\${escapeHtml(check.note)}</span></li>`;
      }).join('');
      const itemRows = items.length ? items.map(item => `<tr><td>\${escapeHtml(item.item_description)}</td><td>\${escapeHtml(item.ordered)} \${escapeHtml(item.unit)}</td><td>\${escapeHtml(item.received || 0)} \${escapeHtml(item.unit)}</td><td>\${escapeHtml(item.balance || 0)} \${escapeHtml(item.unit)}</td></tr>`).join('') : '<tr><td colspan="4" class="text-muted">No items found.</td></tr>';
      const printUrl = `\${INWARD_PDF_URL}?pass=\${encodeURIComponent(pass.pass_code)}&mode=print`;
      const passStatusBadge = pass.pass_status ? `<span class="badge \${pass.pass_status === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : (pass.pass_status === 'Used' ? 'bg-secondary-subtle text-secondary' : 'bg-danger-subtle text-danger')} ms-1">\${escapeHtml(pass.pass_status)}</span>` : '';
      const validityNote = pass.valid_until ? `<span class="small text-secondary ms-2">Valid until: <strong class="text-dark">\${escapeHtml(pass.valid_until)}</strong></span>` : '';
      const blockedNote = (!pass.can_receive && pass.cannot_receive_reason && phase === 'blocked') ? `<div class="small text-danger mt-1"><i class="bi bi-exclamation-triangle me-1"></i>\${escapeHtml(pass.cannot_receive_reason)}</div>` : '';
      body.innerHTML = `
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
          <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
              <span class="ref mono fw-bold fs-5">\${escapeHtml(pass.pass_code)}</span>
              <span class="status-badge">\${escapeHtml(pass.status)}</span>
              \${passStatusBadge}\${validityNote}
            </div>
            \${blockedNote}
            <div class="small text-secondary mt-2">Supplier: <strong class="text-dark">\${escapeHtml(pass.party_name || '—')}</strong> <span class="mx-1">·</span> Recipient: <strong class="text-dark">\${escapeHtml(pass.recipient_display || '—')}</strong></div>
            <div class="small text-secondary mt-1">Vehicle: <strong class="text-dark">\${escapeHtml(pass.vehicle_number || '—')}</strong> <span class="mx-1">·</span> Driver: <strong class="text-dark">\${escapeHtml(pass.driver_name || '—')}</strong></div>
          </div>
          <div class="d-flex gap-2 flex-wrap">
            <button type="button" class="btn btn-sm btn-outline-slate" onclick="openMaterialPdf('\${printUrl}', 'print', \${Number(pass.print_count || 0)})"><i class="bi bi-printer me-1"></i>Print pass</button>
            \${pass.can_receive ? `<button type="button" class="btn btn-sm btn-primary" data-inward-gate-receive="\${Number(pass.id)}"><i class="bi bi-box-arrow-in-down me-1"></i>Record receipt</button>` : ''}
            \${Number(pass.open_vehicle_logs) > 0 ? `<button type="button" class="btn btn-sm btn-outline-warning" data-material-exit="\${Number(pass.id)}"><i class="bi bi-box-arrow-right me-1"></i>Vehicle exited</button>` : ''}
          </div>
        </div>
        <div class="table-responsive mt-3">
          <table class="table table-sm align-middle mb-2">
            <thead><tr><th>Item</th><th>Ordered</th><th>Received</th><th>Balance</th></tr></thead>
            <tbody>\${itemRows}</tbody>
          </table>
        </div>
        <div class="fw-semibold text-secondary small mt-3 mb-1">\${escapeHtml(checksHeading)}</div>
        <ul class="check-list mt-1 mb-0">\${checks}</ul>`;
      return;
    }
    if (Array.isArray(data.matches) && data.matches.length) {
      body.innerHTML = `<div class="small text-secondary mb-2">Several inward passes matched. Select the pass to continue:</div><div class="list-group">\${data.matches.map(match => `<button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" data-material-match="\${escapeHtml(match.pass_code)}"><span><strong class="mono">\${escapeHtml(match.pass_code)}</strong><span class="ms-2">\${escapeHtml(match.party || '—')}</span><span class="ms-2 text-secondary">\${escapeHtml(match.vehicle_number || '—')}</span></span><span class="status-badge">\${escapeHtml(match.status)}</span></button>`).join('')}</div>`;
      return;
    }
    body.innerHTML = `<div class="text-danger"><i class="bi bi-exclamation-circle me-2"></i>No inward material pass found for “\${escapeHtml(query)}”.</div>`;
    if (/^IN-\d{2}-\d+$/i.test(query)) refreshExceptions();
  } catch (err) {
    body.innerHTML = `<div class="text-danger">\${escapeHtml(err.message || 'Could not look up inward pass.')}</div>`;
  }
}

async function refreshInwardAwaiting() {
  const list = document.getElementById('awaitingReceiptList');
  const count = document.getElementById('awaitingReceiptCount');
  if (!list || !CAN_INWARD_VIEW) return;
  try {
    const res = await window.apiFetch('index.php', { resource: 'material_inward', action: 'gate_awaiting' }, 'GET');
    const rows = res.data || [];
    if (count) count.textContent = rows.length;
    if (!rows.length) { list.innerHTML = '<li class="list-group-item text-center py-4 text-muted small">Nothing is waiting for receipt.</li>'; return; }
    list.innerHTML = rows.map(row => {
      const hours = Number(row.waiting_hours || 0);
      const waiting = hours >= 24 ? `\${Math.floor(hours / 24)} d` : `\${hours} h`;
      return `<li class="list-group-item py-2" role="button" tabindex="0" data-inward-awaiting="\${escapeHtml(row.pass_code)}"><div class="d-flex justify-content-between align-items-center gap-2"><strong class="mono text-dark">\${escapeHtml(row.pass_code)}</strong><span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">\${waiting}</span></div><span class="small text-secondary d-block mt-1">\${escapeHtml(row.party_name || '—')} <span class="mx-1">·</span> \${escapeHtml(row.vehicle_number || 'No vehicle')}</span></li>`;
    }).join('');
  } catch (err) {
    list.innerHTML = `<li class="list-group-item small text-danger">\${escapeHtml(err.message || 'Could not load inward passes.')}</li>`;
  }
}

async function refreshOutwardAwaiting() {
  const list = document.getElementById('awaitingReleaseList');
  const count = document.getElementById('awaitingReleaseCount');
  if (!list || !CAN_OUTWARD_VIEW) return;
  try {
    const res = await window.apiFetch('index.php', { resource: 'material_outward', action: 'gate_awaiting' }, 'GET');
    const rows = res.data || [];
    if (count) count.textContent = rows.length;
    if (!rows.length) {
      list.innerHTML = '<li class="list-group-item text-center py-4 text-muted small">No outward passes waiting for release.</li>';
      return;
    }
    list.innerHTML = rows.map(row => `
      <li class="list-group-item py-2" role="button" tabindex="0" data-outward-awaiting="\${escapeHtml(row.pass_code)}">
        <div class="d-flex justify-content-between align-items-center gap-2">
          <strong class="mono text-dark">\${escapeHtml(row.pass_code)}</strong>
          <span class="badge bg-success-subtle text-success border border-success-subtle">Ready</span>
        </div>
        <span class="small text-secondary d-block mt-1">
          \${escapeHtml(row.party || '—')} <span class="mx-1">·</span> \${escapeHtml(row.vehicle_number || 'No vehicle')}
        </span>
      </li>
    `).join('');
  } catch (err) {
    list.innerHTML = `<li class="list-group-item small text-danger">\${escapeHtml(err.message || 'Could not load outward passes.')}</li>`;
  }
}

async function materialOutwardLookup(q) {
  const panel = document.getElementById('outwardMaterialPanel');
  const body = document.getElementById('outwardMaterialBody');
  if (!panel || !body) return;
  const query = String(q || '').trim();
  panel.hidden = false;
  body.innerHTML = '<div class="text-secondary py-2"><span class="spinner-border spinner-border-sm me-2"></span>Looking up outward pass…</div>';
  try {
    const res = await window.apiFetch('index.php', { resource: 'material_outward', action: 'gate_lookup', q: query }, 'GET');
    const data = res.data || {};
    if (data.pass) {
      const pass = data.pass;
      activeOutwardPass = pass;
      activeOutwardGates = data.gates || SITE_MATERIAL_GATES || [];
      const items = pass.items || [];
      if (pass.status !== 'Approved' && pass.status !== 'Released') refreshExceptions();
      const phase = pass.phase || data.phase || 'ready';
      let checksHeading = 'Release checks';
      if (phase === 'done') {
        checksHeading = 'Gate history';
      } else if (phase === 'blocked') {
        checksHeading = "Why this pass can't be used";
      }
      const checks = (pass.checks || []).map(check => {
        const cls = check.ok ? 'text-success' : (check.warning ? 'text-warning' : 'text-danger');
        const icon = check.ok ? 'check-circle-fill' : 'exclamation-triangle-fill';
        return `<li class="\${cls}"><i class="bi bi-\${icon} me-2"></i><span class="fw-semibold">\${escapeHtml(check.label)}</span><span class="ms-2">\${escapeHtml(check.note)}</span></li>`;
      }).join('');
      const itemRows = items.length ? items.map(item => `<tr><td>\${escapeHtml(item.item_description)}</td><td>\${escapeHtml(item.ordered)} \${escapeHtml(item.unit)}</td><td>\${escapeHtml(item.released_quantity || 0)} \${escapeHtml(item.unit)}</td><td>\${escapeHtml(item.balance || 0)} \${escapeHtml(item.unit)}</td></tr>`).join('') : '<tr><td colspan="4" class="text-muted">No items found.</td></tr>';
      const printUrl = `\${OUTWARD_PDF_URL}?pass=\${encodeURIComponent(pass.pass_code)}&mode=print`;

      const ret = pass.return_info;
      let returnSection = '';
      if (ret || pass.return_id) {
        const issuedQty = Number(ret?.issued_qty ?? items.reduce((acc, i) => acc + Number(i.released_quantity || 0), 0) ?? 0);
        const returnedQty = Number(ret?.returned_qty ?? items.reduce((acc, i) => acc + Number(i.returned_quantity || 0), 0) ?? 0);
        const returnBal = Number(ret?.return_balance ?? Math.max(0, issuedQty - returnedQty));
        const retState = ret?.state || (returnBal <= 0 ? 'Closed' : 'Open');
        const stateBadgeClass = retState === 'Closed' ? 'bg-secondary-subtle text-secondary' : (retState === 'Overdue' ? 'bg-danger-subtle text-danger' : 'bg-info-subtle text-info');
        returnSection = `
          <div class="card border bg-light mt-3">
            <div class="card-body p-3">
              <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <div class="d-flex align-items-center gap-2">
                  <i class="bi bi-arrow-return-left text-info fs-5"></i>
                  <h6 class="mb-0 fw-bold">Material Return Tracking</h6>
                  <span class="badge \${stateBadgeClass} border">\${escapeHtml(retState)}</span>
                  \${ret?.due_date ? `<span class="small text-secondary ms-2">Due: <strong class="text-dark">\${escapeHtml(ret.due_date)}</strong></span>` : ''}
                </div>
                \${pass.can_return ? `<button type="button" class="btn btn-sm btn-outline-info" data-gate-return-btn="\${Number(pass.return_id)}"><i class="bi bi-arrow-return-left me-1"></i>Record return</button>` : ''}
              </div>
              <div class="row g-2 text-center small">
                <div class="col-4">
                  <div class="bg-white p-2 rounded border">
                    <span class="text-secondary d-block">Released / Issued</span>
                    <strong class="fs-6">\${issuedQty}</strong>
                  </div>
                </div>
                <div class="col-4">
                  <div class="bg-white p-2 rounded border">
                    <span class="text-secondary d-block">Returned</span>
                    <strong class="fs-6 text-success">\${returnedQty}</strong>
                  </div>
                </div>
                <div class="col-4">
                  <div class="bg-white p-2 rounded border">
                    <span class="text-secondary d-block">Balance Due</span>
                    <strong class="fs-6 \${returnBal > 0 ? 'text-danger' : 'text-success'}">\${returnBal}</strong>
                  </div>
                </div>
              </div>
            </div>
          </div>
        `;
      }

      body.innerHTML = `
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
          <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
              <span class="ref mono fw-bold fs-5">\${escapeHtml(pass.pass_code)}</span>
              <span class="status-badge">\${escapeHtml(pass.status)}</span>
              <span class="badge \${pass.pass_status === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : (pass.pass_status === 'Used' ? 'bg-light text-dark border' : 'bg-danger-subtle text-danger border border-danger-subtle')}">\${escapeHtml(pass.pass_status)}</span>
            </div>
            <div class="small text-secondary mt-2">
              Destination / Party: <strong class="text-dark">\${escapeHtml(pass.party || '—')}</strong>
              <span class="mx-1">·</span> Department: <strong class="text-dark">\${escapeHtml(pass.dept_name || '—')}</strong>
            </div>
            <div class="small text-secondary mt-1">
              Vehicle: <strong class="text-dark">\${escapeHtml(pass.vehicle_number || '—')}</strong>
              <span class="mx-1">·</span> Driver: <strong class="text-dark">\${escapeHtml(pass.driver_name || '—')}</strong>
              <span class="mx-1">·</span> Validity: <strong class="text-dark">\${escapeHtml(pass.valid_until || '—')}</strong>
            </div>
          </div>
          <div class="d-flex gap-2 flex-wrap">
            <button type="button" class="btn btn-sm btn-outline-slate" onclick="openMaterialPdf('\${printUrl}', 'print', \${Number(pass.print_count || 0)})"><i class="bi bi-printer me-1"></i>Print pass</button>
            \${pass.can_release ? `<button type="button" class="btn btn-sm btn-primary" data-outward-gate-release="\${Number(pass.id)}"><i class="bi bi-box-arrow-up me-1"></i>Release at gate</button>` : ''}
            \${pass.can_return && pass.return_id ? `<button type="button" class="btn btn-sm btn-outline-info" data-gate-return-btn="\${Number(pass.return_id)}"><i class="bi bi-arrow-return-left me-1"></i>Record return</button>` : ''}
          </div>
        </div>
        <div class="table-responsive mt-3">
          <table class="table table-sm align-middle mb-2">
            <thead><tr><th>Item</th><th>Approved</th><th>Released</th><th>Balance</th></tr></thead>
            <tbody>\${itemRows}</tbody>
          </table>
        </div>
        \${returnSection}
        <div class="fw-semibold text-secondary small mt-3 mb-1">\${escapeHtml(checksHeading)}</div>
        <ul class="check-list mt-1 mb-0">\${checks}</ul>`;
      return;
    }
    if (Array.isArray(data.matches) && data.matches.length) {
      body.innerHTML = `
        <div class="small text-secondary mb-2">Several outward passes matched. Select the pass to continue:</div>
        <div class="list-group">
          \${data.matches.map(m => `
            <button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" data-outward-match="\${escapeHtml(m.pass_code)}">
              <span>
                <strong class="mono">\${escapeHtml(m.pass_code)}</strong>
                <span class="ms-2">\${escapeHtml(m.party || '—')}</span>
                <span class="ms-2 text-secondary">\${escapeHtml(m.vehicle || '—')}</span>
              </span>
              <span class="status-badge">\${escapeHtml(m.status)}</span>
            </button>
          `).join('')}
        </div>`;
      return;
    }
    body.innerHTML = `<div class="text-danger"><i class="bi bi-exclamation-circle me-2"></i>No outward material pass found for “\${escapeHtml(query)}”.</div>`;
    if (/^OUT-\d{2}-\d+$/i.test(query)) refreshExceptions();
  } catch (err) {
    body.innerHTML = `<div class="text-danger">\${escapeHtml(err.message || 'Could not look up outward pass.')}</div>`;
  }
}

async function contractorWorkerLookup(q) {
  const panel = document.getElementById('contractorWorkerPanel');
  const body = document.getElementById('contractorWorkerBody');
  const pill = document.getElementById('cwStatusPill');
  if (!panel || !body) return;
  const query = String(q || '').trim();
  panel.hidden = false;
  body.innerHTML = '<div class="text-secondary py-3 text-center"><span class="spinner-border spinner-border-sm me-2"></span>Verifying contractor worker credential…</div>';
  if (pill) pill.className = 'badge d-none';

  try {
    const res = await window.apiFetch('contractors.php', { action: 'gate_lookup', q: query }, 'GET');
    if (!res.success || !res.data) {
      body.innerHTML = `<div class="alert alert-danger mb-0"><i class="bi bi-exclamation-triangle-fill me-2"></i>\${escapeHtml(res.message || 'Worker card lookup failed.')}</div>`;
      return;
    }

    const d = res.data;
    const isInside = Boolean(d.is_inside);
    const isAllowed = Boolean(d.allowed);
    const canException = Boolean(d.can_exception);

    if (pill) {
      pill.className = isInside ? 'badge bg-info-subtle text-info border border-info-subtle' : (isAllowed ? 'badge bg-success-subtle text-success border border-success-subtle' : 'badge bg-danger-subtle text-danger border border-danger-subtle');
      pill.textContent = isInside ? 'Currently Inside' : (isAllowed ? 'Entry Allowed' : 'Entry Refused');
    }

    // Top compliance banner
    let bannerHtml = '';
    if (isInside) {
      bannerHtml = `
        <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
          <div class="d-flex align-items-center gap-2">
            <i class="bi bi-geo-alt-fill fs-3 text-info"></i>
            <div>
              <strong class="d-block fs-6">WORKER IS CURRENTLY ON SITE</strong>
              <span class="small">Marked inside facility. Confirm exit when leaving through this gate.</span>
            </div>
          </div>
          <span class="badge bg-info text-white px-3 py-2">INSIDE</span>
        </div>`;
    } else if (isAllowed) {
      bannerHtml = `
        <div class="alert alert-success d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
          <div class="d-flex align-items-center gap-2">
            <i class="bi bi-shield-check fs-3 text-success"></i>
            <div>
              <strong class="d-block fs-6 text-success">ENTRY ALLOWED</strong>
              <span class="small">All compliance conditions verified: Card active, company authorized, work order in date, medical valid & safety induction passed.</span>
            </div>
          </div>
          <span class="badge bg-success px-3 py-2">ALLOWED</span>
        </div>`;
    } else {
      bannerHtml = `
        <div class="alert alert-danger mb-3">
          <div class="d-flex align-items-center gap-2 mb-1">
            <i class="bi bi-slash-circle-fill fs-3 text-danger"></i>
            <div>
              <strong class="d-block fs-6 text-danger">ENTRY REFUSED — ACCESS BLOCKED</strong>
              <span class="small fw-semibold text-danger">\${escapeHtml(d.main_reason || 'Compliance criteria failed')}</span>
            </div>
          </div>
          \${canException ? '<div class="small mt-2 pt-2 border-top text-dark"><i class="bi bi-info-circle me-1 text-primary"></i>This issue is limited to safety induction or medical validity. An authorized EHS/Admin supervisor may grant a temporary entry exception.</div>' : ''}
        </div>`;
    }

    // Photo / Avatar
    const photoHtml = d.photo_url ? `<img src="\${window.BASE_URL}/\${d.photo_url.replace(/^\\//,'')}" class="rounded-3 border shadow-sm" style="width:70px;height:84px;object-fit:cover;">` : `<div class="rounded-3 bg-light border d-flex align-items-center justify-content-center text-muted fw-bold" style="width:70px;height:84px;"><i class="bi bi-person fs-2"></i></div>`;

    // Allowed areas badges
    const areasHtml = (Array.isArray(d.allowed_areas) && d.allowed_areas.length)
      ? d.allowed_areas.map(a => `<span class="badge bg-light text-dark border me-1">\${escapeHtml(a)}</span>`).join('')
      : '<span class="text-muted small">All permitted work order areas</span>';

    // Checklist items
    const checklistHtml = (d.checks || []).map(c => `
      <li class="\${c.ok ? 'text-success' : 'text-danger'} py-1">
        <i class="bi bi-\${c.ok ? 'check-circle-fill' : 'x-circle-fill'} me-2"></i>
        <strong class="\${c.ok ? 'text-dark' : 'text-danger'}">\${escapeHtml(c.name)}</strong>: 
        <span class="\${c.ok ? 'text-secondary' : 'text-danger'}">\${escapeHtml(c.reason)}</span>
      </li>
    `).join('');

    // Parking area options if available
    let parkingOptionsHtml = '<option value="">— No parking required —</option>';
    if (Array.isArray(d.parking_areas) && d.parking_areas.length) {
      d.parking_areas.forEach(p => {
        parkingOptionsHtml += `<option value="\${p.id}" \${p.is_full ? 'disabled' : ''}>\${escapeHtml(p.label)} \${p.is_full ? '(FULL)' : ''}</option>`;
      });
    }

    // Render Panel Body
    body.innerHTML = `
      \${bannerHtml}
      <div class="row g-3">
        <div class="col-md-7">
          <div class="d-flex align-items-center gap-3 p-3 bg-light rounded border mb-3">
            \${photoHtml}
            <div>
              <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="fs-5 fw-bold text-dark">\${escapeHtml(d.worker_name)}</span>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">\${escapeHtml(d.trade || 'Worker')}</span>
                <span class="mono fw-semibold text-secondary">\${escapeHtml(d.card_no)}</span>
              </div>
              <div class="small text-secondary mt-1">
                <i class="bi bi-building me-1"></i>Company: <strong class="text-dark">\${escapeHtml(d.company_name)}</strong>
                <span class="mx-1">·</span>
                <i class="bi bi-briefcase me-1"></i>Order: <strong class="text-dark mono">\${escapeHtml(d.work_order_no)}</strong>
              </div>
              <div class="small text-secondary mt-1">
                <i class="bi bi-person-vcard me-1"></i>ID: <span class="mono">\${escapeHtml(d.id_proof_masked || '—')}</span>
                \${d.phone ? ` · <i class="bi bi-telephone me-1"></i><span class="mono">\${escapeHtml(d.phone)}</span>` : ''}
              </div>
              <div class="small text-secondary mt-1">
                <i class="bi bi-geo-alt me-1"></i>Allowed Zones: \${areasHtml}
              </div>
            </div>
          </div>

          <div class="card border rounded-3 p-3 mb-3">
            <h6 class="fw-semibold text-secondary small text-uppercase mb-2">Gate Verification Checklist</h6>
            <ul class="list-unstyled mb-0 small">
              \${checklistHtml}
            </ul>
          </div>
        </div>

        <div class="col-md-5">
          <div class="card border rounded-3 p-3 bg-white">
            <h6 class="fw-semibold text-dark mb-3"><i class="bi bi-sliders me-1 text-primary"></i>Gate Recording Controls</h6>
            <div class="mb-3">
              <label class="form-label small fw-semibold req" for="cwGateSelect">Gate</label>
              <select class="form-select form-select-sm" id="cwGateSelect">
                \${document.getElementById('activeGateSelect') ? document.getElementById('activeGateSelect').innerHTML : '<option value="1">Gate 1</option>'}
              </select>
            </div>
            \${!isInside ? `
            <div class="mb-2">
              <label class="form-label small fw-semibold" for="cwVehicleNo">Worker Vehicle (Optional)</label>
              <input class="form-control form-control-sm text-uppercase" id="cwVehicleNo" placeholder="e.g. MH12 AB 1234">
            </div>
            <div class="mb-3">
              <label class="form-label small fw-semibold" for="cwParkingSelect">Parking Area (Contractor)</label>
              <select class="form-select form-select-sm" id="cwParkingSelect">
                \${parkingOptionsHtml}
              </select>
            </div>
            ` : ''}
            <div class="mb-3">
              <label class="form-label small fw-semibold" for="cwRemarks">Security Remarks (Optional)</label>
              <input class="form-control form-control-sm" id="cwRemarks" placeholder="Gate observation notes">
            </div>
            <div class="d-grid gap-2">
              \${isInside ? `
                <button type="button" class="btn btn-primary" id="btnCwExit"><i class="bi bi-box-arrow-right me-1"></i>Record Exit</button>
              ` : (isAllowed ? `
                <button type="button" class="btn btn-success" id="btnCwEntry"><i class="bi bi-box-arrow-in-right me-1"></i>Record Entry</button>
              ` : `
                <button type="button" class="btn btn-outline-danger" id="btnCwRefuse"><i class="bi bi-slash-circle me-1"></i>Log Denied Entry</button>
                \${(canException && CAN_CONTRACTOR_EXCEPTION) ? `
                  <button type="button" class="btn btn-warning" id="btnCwException"><i class="bi bi-shield-exclamation me-1"></i>Authorised Exception…</button>
                ` : ''}
              `)}
            </div>
          </div>
        </div>
      </div>
    `;

    // Event handler: Record Entry
    document.getElementById('btnCwEntry')?.addEventListener('click', async () => {
      const gId = document.getElementById('cwGateSelect')?.value || 1;
      const vNo = document.getElementById('cwVehicleNo')?.value || '';
      const pId = document.getElementById('cwParkingSelect')?.value || '';
      const rem = document.getElementById('cwRemarks')?.value || '';
      try {
        const entryRes = await window.apiFetch('contractors.php', {
          action: 'gate_entry',
          worker_id: d.worker_id,
          card_id: d.card_id,
          card_no: d.card_no,
          gate_id: gId,
          vehicle_number: vNo,
          parking_area_id: pId,
          remarks: rem
        }, 'POST');
        if (entryRes.success) {
          window.toast(entryRes.message, 'Entry Recorded');
          refreshStats();
          refreshOnsiteTable();
          await contractorWorkerLookup(d.card_no);
        } else {
          window.toast(entryRes.message, 'Entry Refused');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      }
    });

    // Event handler: Record Exit
    document.getElementById('btnCwExit')?.addEventListener('click', async () => {
      const gId = document.getElementById('cwGateSelect')?.value || 1;
      const rem = document.getElementById('cwRemarks')?.value || '';
      try {
        const exitRes = await window.apiFetch('contractors.php', {
          action: 'gate_exit',
          worker_id: d.worker_id,
          card_id: d.card_id,
          card_no: d.card_no,
          gate_id: gId,
          remarks: rem
        }, 'POST');
        if (exitRes.success) {
          window.toast(exitRes.message, 'Exit Recorded');
          refreshStats();
          refreshOnsiteTable();
          await contractorWorkerLookup(d.card_no);
        } else {
          window.toast(exitRes.message, 'Exit Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      }
    });

    // Event handler: Log Refused Entry
    document.getElementById('btnCwRefuse')?.addEventListener('click', async () => {
      const gId = document.getElementById('cwGateSelect')?.value || 1;
      const rem = document.getElementById('cwRemarks')?.value || 'Denied at gate due to compliance failure';
      try {
        await window.apiFetch('contractors.php', {
          action: 'gate_entry',
          worker_id: d.worker_id,
          card_id: d.card_id,
          card_no: d.card_no,
          gate_id: gId,
          remarks: rem
        }, 'POST');
      } catch (err) {
        window.toast('Refusal recorded in gate log.', 'Entry Denied');
        refreshExceptions();
      }
    });

    // Event handler: Authorised Exception
    document.getElementById('btnCwException')?.addEventListener('click', async () => {
      const reason = prompt(`Enter authorised exception reason for \${d.worker_name} (e.g. Temporary 1-day safety induction waiver):`);
      if (!reason || !reason.trim()) return;
      const gId = document.getElementById('cwGateSelect')?.value || 1;
      const vNo = document.getElementById('cwVehicleNo')?.value || '';
      try {
        const excRes = await window.apiFetch('contractors.php', {
          action: 'gate_exception',
          worker_id: d.worker_id,
          card_id: d.card_id,
          card_no: d.card_no,
          gate_id: gId,
          vehicle_number: vNo,
          reason: reason.trim()
        }, 'POST');
        if (excRes.success) {
          window.toast(excRes.message, 'Exception Granted');
          refreshStats();
          refreshOnsiteTable();
          refreshExceptions();
          await contractorWorkerLookup(d.card_no);
        } else {
          window.toast(excRes.message, 'Exception Refused');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      }
    });

  } catch (err) {
    body.innerHTML = `<div class="alert alert-danger mb-0">\${escapeHtml(err.message || 'Error looking up contractor worker.')}</div>`;
  }
}

// Real-time lookup with Database API
async function lookup(q, isExact = false, passId = null, aptId = null) {
  q = (q || '').trim();
  if (/^(?:GD\|WC\|)?(WC-\d{2}-\d+)$/i.test(q)) {
    box.className = 'scan-result';
    box.innerHTML = '';
    const inwardPanel = document.getElementById('inwardMaterialPanel');
    if (inwardPanel) inwardPanel.hidden = true;
    const outwardPanel = document.getElementById('outwardMaterialPanel');
    if (outwardPanel) outwardPanel.hidden = true;
    await contractorWorkerLookup(q);
    return;
  }
  const cwPanel = document.getElementById('contractorWorkerPanel');
  if (cwPanel) cwPanel.hidden = true;

  if (CAN_INWARD_VIEW && (/^GD\|IN\|(IN-\d{2}-\d+)$/i.test(q) || /^IN-\d{2}-\d+$/i.test(q))) {
    box.className = 'scan-result';
    box.innerHTML = '';
    const outwardPanel = document.getElementById('outwardMaterialPanel');
    if (outwardPanel) outwardPanel.hidden = true;
    await materialLookup(q);
    return;
  }
  if (CAN_OUTWARD_VIEW && (/^GD\|OUT\|(OUT-\d{2}-\d+)$/i.test(q) || /^OUT-\d{2}-\d+$/i.test(q))) {
    box.className = 'scan-result';
    box.innerHTML = '';
    const inwardPanel = document.getElementById('inwardMaterialPanel');
    if (inwardPanel) inwardPanel.hidden = true;
    await materialOutwardLookup(q);
    return;
  }
  if (CAN_INWARD_VIEW) { const inwardPanel = document.getElementById('inwardMaterialPanel'); if (inwardPanel) inwardPanel.hidden = true; }
  if (CAN_OUTWARD_VIEW) { const outwardPanel = document.getElementById('outwardMaterialPanel'); if (outwardPanel) outwardPanel.hidden = true; }
  if (!q && !passId && !aptId) {
    box.className = 'scan-result';
    box.innerHTML = '';
    return;
  }

  activeLookupData = null;
  box.className = 'scan-result show';
  box.innerHTML = '<div class="text-secondary py-2"><span class="spinner-border spinner-border-sm me-2"></span>Searching database for "' + escapeHtml(q || 'visitor') + '"â€¦</div>';

  try {
    const params = { action: 'lookup', q: q };
    if (isExact) params.exact = 1;
    if (passId) params.pass_id = passId;
    if (aptId) params.apt_id = aptId;

    const res = await window.apiFetch('gate.php', params, 'GET');

    // Case 1: Multiple matches found -> show in popup modal matching existing UI
    if (res.multiple && Array.isArray(res.candidates) && res.candidates.length > 1) {
      const qQueryEl = document.getElementById('multiCandidatesQuery');
      const qBadgeEl = document.getElementById('multiCandidatesCountBadge');
      const listEl = document.getElementById('multiCandidatesList');

      if (qQueryEl) qQueryEl.textContent = res.query || q;
      if (qBadgeEl) qBadgeEl.textContent = res.count + ' matches';

      if (listEl) {
        listEl.innerHTML = res.candidates.map(c => {
          const isInside = (c.status_label || '').toLowerCase().includes('inside');
          const badgeCls = c.status_class || 'badge bg-light text-dark border';
          return `
            <div class="card rounded-3 p-3 candidate-card" data-key="\${escapeHtml(c.key)}" data-pass-id="\${c.pass_id || ''}" data-apt-id="\${c.apt_id || ''}">
              <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div class="d-flex align-items-center gap-3">
                  <div class="avatar-circle \${isInside ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-light text-primary border'} fw-bold d-flex align-items-center justify-content-center rounded-circle" style="width: 44px; height: 44px; min-width: 44px;">
                    <i class="bi \${isInside ? 'bi-person-check-fill' : 'bi-person-badge'} fs-5"></i>
                  </div>
                  <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                      <span class="fw-bold text-dark fs-6">\${escapeHtml(c.name)}</span>
                      \${(c.is_walkin || c.type === 'Walk-in')
                        ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>'
                        : '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>'}
                      <span class="\${badgeCls}">\${escapeHtml(c.status_label)}</span>
                      \${isInside ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside Facility</span>' : ''}
                    </div>
                    <div class="small text-secondary mt-1">
                      <span>\${escapeHtml(c.company || 'Self')}</span>
                      \${c.phone ? ' Â· <span class="mono"><i class="bi bi-telephone me-1"></i>' + escapeHtml(c.phone) + '</span>' : ''}
                      \${c.host ? ' Â· Host: <strong class="text-dark">' + escapeHtml(c.host) + '</strong>' : ''}
                    </div>
                    <div class="d-flex align-items-center gap-3 mt-1 small flex-wrap">
                      \${c.pass_number ? '<span class="mono text-primary fw-semibold"><i class="bi bi-qr-code me-1"></i>Pass: ' + escapeHtml(c.pass_number) + '</span>' : ''}
                      \${c.apt_ref ? '<span class="mono text-secondary"><i class="bi bi-calendar-event me-1"></i>Ref: ' + escapeHtml(c.apt_ref) + '</span>' : ''}
                      \${c.date_info ? '<span class="text-muted"><i class="bi bi-clock me-1"></i>' + escapeHtml(c.date_info) + '</span>' : ''}
                      \${c.site ? '<span class="text-muted"><i class="bi bi-geo-alt me-1"></i>' + escapeHtml(c.site) + '</span>' : ''}
                    </div>
                  </div>
                </div>
                <div class="text-end ms-auto">
                  <button type="button" class="btn btn-sm btn-primary select-candidate-btn px-3 fw-medium d-inline-flex align-items-center gap-1" data-key="\${escapeHtml(c.key)}" data-pass-id="\${c.pass_id || ''}" data-apt-id="\${c.apt_id || ''}">
                    <i class="bi bi-check2"></i>
                    <span>Select</span>
                  </button>
                </div>
              </div>
            </div>
          `;
        }).join('');
      }

      // Show modal
      const modalEl = document.getElementById('multipleVisitorsModal');
      const mInstance = modalEl ? bootstrap.Modal.getOrCreateInstance(modalEl) : null;
      if (mInstance) mInstance.show();

      // Show friendly prompt in scan result box
      box.className = 'scan-result show ok';
      box.innerHTML = `
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
          <div class="d-flex align-items-center gap-2">
            <i class="bi bi-people-fill text-primary fs-5"></i>
            <span>Found <strong>\${res.count}</strong> visitors matching â€œ\${escapeHtml(q)}â€. Please select from the modal dialog.</span>
          </div>
          <button type="button" class="btn btn-sm btn-outline-primary" id="reopenCandidatesModalBtn">
            <i class="bi bi-window-stack me-1"></i>View Candidates
          </button>
        </div>
      `;
      document.getElementById('reopenCandidatesModalBtn')?.addEventListener('click', () => {
        if (mInstance) mInstance.show();
      });
      return;
    }

    if (!res.success || !res.data) {
      box.className = 'scan-result show bad';
      box.innerHTML = '<b>No match for â€œ' + escapeHtml(q) + 'â€.</b><div class="small mt-1 text-danger">' + escapeHtml(res.message || 'Check pass number, QR code, phone or appointment reference.') + '</div>';
      refreshExceptions();
      return;
    }

    const r = res.data;
    activeLookupData = r;

    // Determine result box styling class
    const cls = (r.state === 'ready' || r.state === 'inside') ? 'ok' : (r.state === 'watch' ? 'warn' : 'bad');

    // Build action buttons strictly adhering to Step 5 rules:
    // - "Record entry" turns into "Record exit" when visitor is inside.
    // - Never show a stuck "Recordingâ€¦" spinner; disable button and show reason instead.
    let btns = '';
    let headcountControls = '';
    if (!RO) {
      if (r.state === 'ready') {
        if (Number(r.expected_count || 1) > 1) {
          const names = (r.companions || []).map(c => c.name + (c.phone ? ' (' + c.phone + ')' : '')).join(', ');
          headcountControls = `<div class="small mt-2">Expected group: \${escapeHtml(names || 'No companion names listed')}</div><label class="small fw-semibold mt-2" for="gateEntryHeadcount">People entering</label><input class="form-control form-control-sm mt-1" style="max-width:140px" id="gateEntryHeadcount" type="number" min="1" max="\${Number(r.expected_count)}" value="\${Number(r.expected_count)}">`;
        }
        btns = '<button class="btn btn-ink" data-act="in"><i class="bi bi-box-arrow-in-right me-1"></i>Record entry</button>';
      } else if (r.state === 'inside') {
        const entered = Number(r.entered_count || r.expected_count || 1);
        const remaining = Math.max(0, entered - Number(r.exited_count || 0));
        headcountControls = `<label class="small fw-semibold" for="gateExitHeadcount">People leaving</label><input class="form-control form-control-sm mt-1" style="max-width:140px" id="gateExitHeadcount" type="number" min="1" max="\${remaining}" value="\${remaining}" data-remaining="\${remaining}"><div class="small text-danger mt-1" id="gateExitWarning"></div><div class="small text-secondary mt-1">\${remaining} of \${Number(r.expected_count || entered)} inside</div>`;
        btns = '<button class="btn btn-ink me-1" data-act="out"><i class="bi bi-box-arrow-right me-1"></i>Record exit</button>' + (CAN_FORCE_CLOSE ? '<button class="btn btn-outline-danger" data-act="force-close">Close with missing people</button>' : '');
        if (Number(r.entered_count || 0) < Number(r.expected_count || 1)) btns += '<button class="btn btn-outline-primary ms-1" data-act="add">Add people</button>';
      } else if (r.state === 'watch') {
        btns = '<button class="btn btn-outline-ink me-1" data-bs-toggle="modal" data-bs-target="#exceptionModal">Overrideâ€¦</button>' +
               '<button class="btn btn-ink me-1" data-act="in"><i class="bi bi-box-arrow-in-right me-1"></i>Allow entry</button>' +
               '<button class="btn btn-danger" data-act="deny"><i class="bi bi-slash-circle me-1"></i>Deny entry</button>';
      } else {
        // Blocked state: disabled action + Log denied entry button
        btns = '<button class="btn btn-outline-danger" data-act="deny"><i class="bi bi-slash-circle me-1"></i>Log denied entry</button>';
      }
    }

    // Build checklist icons: ok (green check), bad (red x), warn (yellow triangle)
    const iconMap = {
      ok: 'check-circle-fill text-success',
      bad: 'x-circle-fill text-danger',
      warn: 'exclamation-triangle-fill text-warning'
    };

    let checkListHtml = '<ul class="check-list mt-2 mb-0">';
    (r.checks || []).forEach(c => {
      const ic = iconMap[c[0]] || 'info-circle text-secondary';
      checkListHtml += '<li><i class="bi bi-' + ic + ' me-2"></i>' + escapeHtml(c[1]) + '</li>';
    });
    checkListHtml += '</ul>';

    // If ID is missing and required by category, show inline ID capture fields
    let idCaptureHtml = '';
    if (r.needs_id_capture) {
      idCaptureHtml = `
        <div class="p-3 mt-3 bg-white rounded border border-danger-subtle shadow-xs">
          <div class="fw-semibold text-danger mb-2 small d-flex align-items-center gap-1">
            <i class="bi bi-card-text"></i>
            <span>Identification Document Required: Please record visitor ID to enable entry</span>
          </div>
          <div class="row g-2 align-items-center">
            <div class="col-sm-4">
              <select class="form-select form-select-sm" id="gateCaptureIdType">
                <option value="Aadhaar Card / National ID">Aadhaar Card / National ID</option>
                <option value="Driver's License">Driver's License</option>
                <option value="Passport">Passport</option>
                <option value="Company ID Card">Company ID Card</option>
                <option value="Voter ID">Voter ID</option>
              </select>
            </div>
            <div class="col-sm-5">
              <input type="text" class="form-control form-control-sm" id="gateCaptureIdNum" placeholder="Enter Document ID Number" required>
            </div>
            <div class="col-sm-3">
              <button type="button" class="btn btn-sm btn-primary w-100 fw-semibold" id="gateSaveIdBtn" data-vis-id="\${r.visitor_id}">
                <i class="bi bi-check2 me-1"></i>Save ID &amp; Enable
              </button>
            </div>
          </div>
        </div>
      `;
    }

    let vehicleCaptureHtml = '';
    if (r.state === 'ready' || r.state === 'watch') {
      const defaultVehNum = r.vehicle_number || '';
      const defaultVehType = r.vehicle_type || 'Car';
      const defaultDriver = r.driver_name || '';
      const permitWarning = r.vehicle_permit_warning || '';

      const types = ['Car', 'Two-wheeler', 'Truck', 'Truck (LCV)', 'Tempo', 'Other'];
      let typeOpts = '';
      types.forEach(t => {
        const sel = (t.toLowerCase() === defaultVehType.toLowerCase()) ? ' selected' : '';
        typeOpts += `<option value="\${t}"\${sel}>\${t}</option>`;
      });

      const parkingAreas = r.parking_areas || [];
      let paOpts = '<option value="">No designated area / optional</option>';
      parkingAreas.forEach(pa => {
        const isFull = pa.is_full ? ' (FULL)' : '';
        const sel = (r.parking_area_id && Number(r.parking_area_id) === Number(pa.id)) ? ' selected' : '';
        paOpts += `<option value="\${pa.id}" data-full="\${pa.is_full ? '1' : '0'}" data-name="\${escapeHtml(pa.area_name)}"\${sel}>\${escapeHtml(pa.area_name)} (\${pa.used} / \${pa.capacity})\${isFull}</option>`;
      });

      vehicleCaptureHtml = `
        <div class="p-3 mt-3 bg-white rounded border border-light-subtle shadow-xs">
          <div class="d-flex align-items-center justify-content-between mb-2">
            <div class="fw-semibold text-dark small d-flex align-items-center gap-1">
              <i class="bi bi-car-front text-primary"></i>
              <span>Visitor Vehicle Details</span>
            </div>
            <div class="form-check form-check-inline mb-0">
              <input class="form-check-input" type="checkbox" id="gateNoVehicle">
              <label class="form-check-label small text-secondary" for="gateNoVehicle">No vehicle</label>
            </div>
          </div>
          <div id="gateVehicleInputsRow" class="row g-2 align-items-center">
            <div class="col-sm-4">
              <label class="form-label small text-muted mb-1" for="gateVehicleNumber">Vehicle Number</label>
              <input type="text" class="form-control form-control-sm text-uppercase" id="gateVehicleNumber" placeholder="e.g. MH 12 AB 1234" value="\${escapeHtml(defaultVehNum)}">
            </div>
            <div class="col-sm-4">
              <label class="form-label small text-muted mb-1" for="gateVehicleType">Vehicle Type</label>
              <select class="form-select form-select-sm" id="gateVehicleType">
                \${typeOpts}
              </select>
            </div>
            <div class="col-sm-4">
              <label class="form-label small text-muted mb-1" for="gateDriverName">Driver Name (Optional)</label>
              <input type="text" class="form-control form-control-sm" id="gateDriverName" placeholder="Driver name" value="\${escapeHtml(defaultDriver)}">
            </div>
            <div class="col-sm-6 mt-2">
              <label class="form-label small text-muted mb-1" for="gateParkingArea">Parking Area (Optional)</label>
              <select class="form-select form-select-sm" id="gateParkingArea">
                \${paOpts}
              </select>
            </div>
            <div class="col-sm-6 mt-2">
              <label class="form-label small text-muted mb-1" for="gateParkingBay">Parking Bay (Optional)</label>
              <input type="text" class="form-control form-control-sm" id="gateParkingBay" placeholder="e.g. B-4" value="\${escapeHtml(r.parking_bay || '')}">
            </div>
          </div>
          \${permitWarning ? `<div class="small text-warning mt-2 d-flex align-items-center gap-1"><i class="bi bi-exclamation-triangle-fill"></i><span>\${escapeHtml(permitWarning)}</span></div>` : ''}
        </div>
      `;
    }

    let vehicleExitNoticeHtml = '';
    if (r.state === 'inside' && r.vehicle_number) {
      vehicleExitNoticeHtml = `
        <div class="p-2 mt-2 rounded bg-light border text-secondary small d-flex align-items-center gap-2">
          <i class="bi bi-car-front text-primary"></i>
          <span>Vehicle <strong>\${escapeHtml(r.vehicle_number)}</strong> will be marked exited</span>
        </div>
      `;
    }

    box.className = 'scan-result show ' + cls;
    box.innerHTML = `
      <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
          <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="fs-5 fw-bold text-dark">\${escapeHtml(r.name || 'Visitor')}</span>
            \${(r.is_walkin || r.type === 'Walk-in')
              ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>'
              : '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>'}
          </div>
          <div class="text-secondary small mt-1">\${escapeHtml(r.co || 'Self')} · Host: <strong>\${escapeHtml(r.host || 'Host')}</strong> · Site: \${escapeHtml(r.site || 'Plant')}</div>
          \${Number(r.expected_count || 1) > 1 ? '<div class="small mt-1">Group size: ' + Number(r.expected_count) + (r.companions?.length ? ' · With: ' + escapeHtml(r.companions.map(c => c.name + (c.phone ? ' (' + c.phone + ')' : '')).join(', ')) : '') + '</div>' : ''}
          \${r.pass_number ? '<div class="small mono mt-1 text-primary fw-semibold"><i class="bi bi-qr-code me-1"></i>Pass: ' + escapeHtml(r.pass_number) + '</div>' : ''}
        </div>
        <div class="d-flex align-items-center gap-2">\${btns}</div>
      </div>
      \${headcountControls ? '<div class="mt-2">' + headcountControls + '</div>' : ''}
      \${vehicleExitNoticeHtml}
      \${r.why ? '<div class="mt-2 p-2 rounded small bg-white border border-danger-subtle text-danger fw-semibold"><i class="bi bi-exclamation-octagon me-1"></i>' + escapeHtml(r.why) + '</div>' : ''}
      \${checkListHtml}
      \${vehicleCaptureHtml}
      \${idCaptureHtml}
    `;

    const noVehCheck = document.getElementById('gateNoVehicle');
    if (noVehCheck) {
      const updateVehInputs = () => {
        const dis = noVehCheck.checked;
        const vRow = document.getElementById('gateVehicleInputsRow');
        if (vRow) {
          vRow.style.opacity = dis ? '0.4' : '1';
          vRow.querySelectorAll('input, select').forEach(el => el.disabled = dis);
        }
      };
      noVehCheck.addEventListener('change', updateVehInputs);
      updateVehInputs();
    }

    // Hook up Save ID button if rendered
    const saveIdBtn = document.getElementById('gateSaveIdBtn');
    if (saveIdBtn) {
      saveIdBtn.addEventListener('click', async () => {
        const typeSelect = document.getElementById('gateCaptureIdType');
        const numInput = document.getElementById('gateCaptureIdNum');
        const visId = saveIdBtn.dataset.visId;

        const val = (numInput.value || '').trim();
        if (!val) {
          numInput.focus();
          numInput.classList.add('is-invalid');
          return;
        }
        numInput.classList.remove('is-invalid');

        saveIdBtn.disabled = true;
        saveIdBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Savingâ€¦';

        try {
          const saveRes = await window.apiFetch('gate.php', {
            action: 'save_id',
            visitor_id: visId,
            id_type: typeSelect.value,
            id_number: val
          }, 'POST');

          if (saveRes.success) {
            window.toast('Visitor ID document verified and saved', 'ID Saved');
            // Re-run lookup to flip checklist green and enable entry
            lookup(inp.value || r.pass_number || r.name);
          } else {
            window.toast(saveRes.message || 'Error saving ID', 'Error');
            saveIdBtn.disabled = false;
            saveIdBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Save ID &amp; Enable';
          }
        } catch (err) {
          window.toast(err.message, 'Error');
          saveIdBtn.disabled = false;
          saveIdBtn.innerHTML = '<i class="bi bi-check2 me-1"></i>Save ID &amp; Enable';
        }
      });
    }

  } catch (e) {
    console.error('API lookup error:', e);
    box.className = 'scan-result show bad';
    box.innerHTML = '<b>Connection Error:</b> ' + escapeHtml(e.message);
  }
}

document.addEventListener('click', async event => {
  const match = event.target.closest('[data-material-match], [data-inward-awaiting]');
  if (match) {
    const code = match.dataset.materialMatch || match.dataset.inwardAwaiting;
    if (inp) inp.value = code;
    await materialLookup(code);
    return;
  }
  const exitButton = event.target.closest('[data-material-exit]');
  if (exitButton) {
    const passId = Number(exitButton.dataset.materialExit);
    const modalEl = document.getElementById('gateVehicleExitModal');
    if (modalEl) {
      document.getElementById('gateVehicleExitMovementId').value = passId;
      document.getElementById('gateVehicleExitVehicle').value = activeInwardPass?.vehicle_number || '';
      document.getElementById('gateVehicleExitRemarks').value = '';
      const gateSel = document.getElementById('gateVehicleExitGate');
      const gateErr = document.getElementById('gateVehicleExitGateError');
      const submitBtn = modalEl.querySelector('button[type="submit"]');
      populateGateSelect(gateSel, gateErr, activeInwardGates || SITE_MATERIAL_GATES, submitBtn);
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    return;
  }
  const receiveBtn = event.target.closest('[data-inward-gate-receive]');
  if (receiveBtn) {
    const passId = Number(receiveBtn.dataset.inwardGateReceive);
    const modalEl = document.getElementById('gateInwardReceiveModal');
    if (modalEl && activeInwardPass) {
      document.getElementById('gateInwardReceiveId').value = passId;
      document.getElementById('gateInwardReceiveVehicle').value = activeInwardPass.vehicle_number || '';
      document.getElementById('gateInwardReceiveDriver').value = activeInwardPass.driver_name || '';
      document.getElementById('gateInwardReceiveDriverPhone').value = activeInwardPass.driver_phone || '';
      document.getElementById('gateInwardReceiveRemarks').value = '';
      const ack = document.getElementById('gateInwardReceiveAck');
      if (ack) ack.checked = true;
      const itemsTbody = document.getElementById('gateInwardReceiveItems');
      itemsTbody.innerHTML = (activeInwardPass.items || []).map(item => {
        const bal = Math.max(0, Number(item.balance || 0));
        return `
          <tr>
            <td>\${escapeHtml(item.item_description)}</td>
            <td>\${escapeHtml(item.ordered)} \${escapeHtml(item.unit)}</td>
            <td>\${escapeHtml(item.received || 0)} \${escapeHtml(item.unit)}</td>
            <td><input class="form-control form-control-sm" type="number" min="0" max="\${bal}" step="0.01" value="\${bal}" data-inward-receive-item="\${Number(item.id)}" required></td>
            <td><input class="form-control form-control-sm" type="number" min="0" step="0.01" value="0" data-inward-damaged-item="\${Number(item.id)}"></td>
            <td><input class="form-control form-control-sm" type="number" min="0" step="0.01" value="0" data-inward-rejected-item="\${Number(item.id)}"></td>
          </tr>
        `;
      }).join('');
      const gateSel = document.getElementById('gateInwardReceiveGate');
      const gateErr = document.getElementById('gateInwardReceiveGateError');
      const submitBtn = modalEl.querySelector('button[type="submit"]');
      populateGateSelect(gateSel, gateErr, activeInwardGates || SITE_MATERIAL_GATES, submitBtn);
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
    return;
  }
  const outMatch = event.target.closest('[data-outward-match], [data-outward-awaiting]');
  if (outMatch) {
    const code = outMatch.dataset.outwardMatch || outMatch.dataset.outwardAwaiting;
    if (inp) inp.value = code;
    await materialOutwardLookup(code);
    return;
  }
  const outReleaseBtn = event.target.closest('[data-outward-gate-release]');
  if (outReleaseBtn) {
    const passId = Number(outReleaseBtn.dataset.outwardGateRelease);
    try {
      const res = await window.apiFetch('index.php', { resource: 'material_outward', action: 'get', id: passId }, 'GET');
      const passData = res.data;
      if (!passData || !passData.movement) throw new Error('Could not load outward pass details.');
      const m = passData.movement;
      document.getElementById('gateOutwardId').value = m.id;
      document.getElementById('gateOutwardVehicle').value = m.vehicle_number || '';
      document.getElementById('gateOutwardDriver').value = m.driver_name || '';
      document.getElementById('gateOutwardDriverPhone').value = m.driver_phone || '';
      document.getElementById('gateOutwardRemarks').value = '';
      const ovr = document.getElementById('gateOutwardOverride');
      if (ovr) { ovr.checked = false; document.getElementById('gateOutwardOverrideReason').value = ''; document.getElementById('gateOutwardOverrideReasonWrap').hidden = true; }
      const itemsTbody = document.getElementById('gateOutwardItems');
      itemsTbody.innerHTML = (passData.items || []).map(item => `
        <tr>
          <td>\${escapeHtml(item.item_description)}</td>
          <td>\${escapeHtml(item.quantity)} \${escapeHtml(item.unit)}</td>
          <td>
            <input class="form-control form-control-sm" type="number" min="0" max="\${escapeHtml(item.quantity)}" step="0.01" value="\${escapeHtml(item.quantity)}" data-gate-outward-item="\${Number(item.id)}" required>
          </td>
        </tr>
      `).join('');
      const modalEl = document.getElementById('gateOutwardModal');
      if (modalEl) {
        const gateSel = document.getElementById('gateOutwardGate');
        const gateErr = document.getElementById('gateOutwardGateError');
        const submitBtn = modalEl.querySelector('button[type="submit"]');
        populateGateSelect(gateSel, gateErr, passData.gates || activeOutwardGates || SITE_MATERIAL_GATES, submitBtn);
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
      }
    } catch (err) {
      if (window.toast) window.toast(err.message, 'error'); else alert(err.message);
    }
    return;
  }
  const returnBtn = event.target.closest('[data-gate-return-btn]');
  if (returnBtn) {
    const returnId = Number(returnBtn.dataset.gateReturnBtn);
    try {
      const res = await window.apiFetch('index.php', { resource: 'returns', action: 'get', id: returnId }, 'GET');
      const retData = res.data;
      if (!retData || !retData.return) throw new Error('Could not load return record.');
      const r = retData.return;
      const modalEl = document.getElementById('gateReturnModal');
      if (!modalEl) return;
      document.getElementById('gateReturnId').value = r.id;
      const maxReturn = Number(r.outstanding_qty ?? Math.max(0, Number(r.issued_qty || 0) - Number(r.returned_qty || 0)));
      const qtyInput = document.getElementById('gateReturnQty');
      qtyInput.max = maxReturn;
      qtyInput.value = maxReturn;
      document.getElementById('gateReturnMaxQty').textContent = maxReturn;
      document.getElementById('gateReturnSummary').innerHTML = `
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
          <span>Pass: <strong class="mono text-dark">\${escapeHtml(r.pass_code || activeOutwardPass?.pass_code || '—')}</strong> (Owner: \${escapeHtml(r.owner || '—')})</span>
          <span>Issued: <strong>\${escapeHtml(r.issued_qty)}</strong> · Returned: <strong class="text-success">\${escapeHtml(r.returned_qty)}</strong> · Balance: <strong class="text-danger">\${maxReturn}</strong></span>
        </div>
      `;
      document.getElementById('gateReturnVehicle').value = activeOutwardPass?.vehicle_number || '';
      document.getElementById('gateReturnDriver').value = activeOutwardPass?.driver_name || '';
      document.getElementById('gateReturnCondition').value = 'Good';
      document.getElementById('gateReturnRemarks').value = '';
      const remLabel = document.getElementById('gateReturnRemarksLabel');
      if (remLabel) remLabel.className = 'form-label';
      const remErr = document.getElementById('gateReturnRemarksError');
      if (remErr) remErr.hidden = true;
      const gateSel = document.getElementById('gateReturnGate');
      const gateErr = document.getElementById('gateReturnGateError');
      const submitBtn = modalEl.querySelector('button[type="submit"]');
      populateGateSelect(gateSel, gateErr, retData.gates || activeOutwardGates || SITE_MATERIAL_GATES, submitBtn);
      bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } catch (err) {
      if (window.toast) window.toast(err.message, 'error'); else alert(err.message);
    }
    return;
  }
});

// Outward release modal submit handler
const gateOutModal = document.getElementById('gateOutwardModal');
if (gateOutModal) {
  const gateOutForm = gateOutModal.querySelector('form');
  const gateOutOverride = document.getElementById('gateOutwardOverride');
  if (gateOutOverride) {
    gateOutOverride.addEventListener('change', () => {
      const wrap = document.getElementById('gateOutwardOverrideReasonWrap');
      if (wrap) wrap.hidden = !gateOutOverride.checked;
    });
  }
  if (gateOutForm) {
    gateOutForm.addEventListener('submit', async e => {
      e.preventDefault();
      if (!gateOutForm.reportValidity()) return;
      const passId = Number(document.getElementById('gateOutwardId').value);
      const gateId = Number(document.getElementById('gateOutwardGate')?.value || 0);
      if (!gateId) {
        if (window.toast) window.toast('No material gate configured. Ask an administrator to add one.', 'error');
        return;
      }
      const vehicle = document.getElementById('gateOutwardVehicle').value.trim();
      const driver = document.getElementById('gateOutwardDriver').value.trim();
      const driverPhone = document.getElementById('gateOutwardDriverPhone').value.trim();
      const override = Boolean(document.getElementById('gateOutwardOverride')?.checked);
      const remarks = override ? document.getElementById('gateOutwardOverrideReason').value.trim() : document.getElementById('gateOutwardRemarks').value.trim();
      if (override && !remarks) {
        if (window.toast) window.toast('Override reason is required.', 'error');
        return;
      }
      const items = Array.from(document.querySelectorAll('[data-gate-outward-item]')).map(input => ({
        material_item_id: Number(input.dataset.gateOutwardItem),
        quantity: input.value
      }));
      const submitBtn = gateOutForm.querySelector('button[type="submit"]');
      if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Recording…'; }
      try {
        const res = await window.apiFetch('index.php', {
          resource: 'material_outward',
          action: 'release',
          id: passId,
          gate_id: gateId,
          vehicle_number: vehicle,
          driver_name: driver,
          driver_phone: driverPhone,
          reason: remarks,
          override: override ? 1 : 0,
          items: items
        }, 'POST');
        if (res.success) {
          bootstrap.Modal.getInstance(gateOutModal)?.hide();
          if (window.toast) window.toast(res.message || 'Material released successfully', 'Released');
          await refreshOutwardAwaiting();
          await materialOutwardLookup(inp?.value || passId);
        } else {
          if (window.toast) window.toast(res.message || 'Could not release pass', 'Action blocked');
        }
      } catch (err) {
        if (window.toast) window.toast(err.message, 'error');
      } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Confirm release'; }
      }
    });
  }
}

// Inward receive modal submit handler
const gateInwardReceiveModal = document.getElementById('gateInwardReceiveModal');
if (gateInwardReceiveModal) {
  const form = gateInwardReceiveModal.querySelector('form');
  if (form) {
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.reportValidity()) return;
      const passId = Number(document.getElementById('gateInwardReceiveId').value);
      const gateId = Number(document.getElementById('gateInwardReceiveGate')?.value || 0);
      if (!gateId) {
        if (window.toast) window.toast('No material gate configured. Ask an administrator to add one.', 'error');
        return;
      }
      const vehicle = document.getElementById('gateInwardReceiveVehicle').value.trim();
      const driver = document.getElementById('gateInwardReceiveDriver').value.trim();
      const driverPhone = document.getElementById('gateInwardReceiveDriverPhone').value.trim();
      const remarks = document.getElementById('gateInwardReceiveRemarks').value.trim();
      const ack = Boolean(document.getElementById('gateInwardReceiveAck')?.checked);
      if (!ack) {
        if (window.toast) window.toast('Please confirm the acknowledgment checkbox.', 'error');
        return;
      }
      const items = Array.from(document.querySelectorAll('[data-inward-receive-item]')).map(input => {
        const itemId = Number(input.dataset.inwardReceiveItem);
        const damInput = document.querySelector(`[data-inward-damaged-item="\${itemId}"]`);
        const rejInput = document.querySelector(`[data-inward-rejected-item="\${itemId}"]`);
        return {
          material_item_id: itemId,
          received_quantity: input.value,
          damaged_quantity: damInput ? damInput.value : 0,
          rejected_quantity: rejInput ? rejInput.value : 0
        };
      });
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Recording…'; }
      try {
        const res = await window.apiFetch('index.php', {
          resource: 'material_inward',
          action: 'record_receipt',
          id: passId,
          gate_id: gateId,
          vehicle_number: vehicle,
          driver_name: driver,
          driver_phone: driverPhone,
          remarks: remarks,
          acknowledged: 1,
          items: items
        }, 'POST');
        if (res.success) {
          bootstrap.Modal.getInstance(gateInwardReceiveModal)?.hide();
          if (window.toast) window.toast(res.message || 'Receipt recorded successfully', 'Received');
          await materialLookup(inp?.value || passId);
          refreshInwardAwaiting();
        } else {
          if (window.toast) window.toast(res.message || 'Could not record receipt', 'error');
        }
      } catch (err) {
        if (window.toast) window.toast(err.message, 'error');
      } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Confirm receipt'; }
      }
    });
  }
}

// Vehicle exit modal submit handler
const gateVehicleExitModal = document.getElementById('gateVehicleExitModal');
if (gateVehicleExitModal) {
  const form = gateVehicleExitModal.querySelector('form');
  if (form) {
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.reportValidity()) return;
      const passId = Number(document.getElementById('gateVehicleExitMovementId').value);
      const gateId = Number(document.getElementById('gateVehicleExitGate')?.value || 0);
      if (!gateId) {
        if (window.toast) window.toast('No material gate configured. Ask an administrator to add one.', 'error');
        return;
      }
      const remarks = document.getElementById('gateVehicleExitRemarks').value.trim();
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Recording…'; }
      try {
        const res = await window.apiFetch('index.php', {
          resource: 'material_inward',
          action: 'vehicle_exit',
          id: passId,
          gate_id: gateId,
          remarks: remarks
        }, 'POST');
        if (res.success) {
          bootstrap.Modal.getInstance(gateVehicleExitModal)?.hide();
          if (window.toast) window.toast(res.message || 'Vehicle exit recorded', 'Success');
          await materialLookup(inp?.value || passId);
          refreshInwardAwaiting();
        } else {
          if (window.toast) window.toast(res.message || 'Could not record vehicle exit', 'error');
        }
      } catch (err) {
        if (window.toast) window.toast(err.message, 'error');
      } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Confirm exit'; }
      }
    });
  }
}

// Return modal submit handler & condition listener
const gateReturnModal = document.getElementById('gateReturnModal');
if (gateReturnModal) {
  const form = gateReturnModal.querySelector('form');
  const condSel = document.getElementById('gateReturnCondition');
  if (condSel) {
    condSel.addEventListener('change', () => {
      const isDamagedOrRejected = ['Damaged', 'Rejected'].includes(condSel.value);
      const lbl = document.getElementById('gateReturnRemarksLabel');
      if (lbl) lbl.className = isDamagedOrRejected ? 'form-label req' : 'form-label';
      const rem = document.getElementById('gateReturnRemarks');
      if (rem) rem.required = isDamagedOrRejected;
      const err = document.getElementById('gateReturnRemarksError');
      if (err) err.hidden = !isDamagedOrRejected || (rem && rem.value.trim() !== '');
    });
  }
  if (form) {
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (!form.reportValidity()) return;
      const returnId = Number(document.getElementById('gateReturnId').value);
      const gateId = Number(document.getElementById('gateReturnGate')?.value || 0);
      if (!gateId) {
        if (window.toast) window.toast('No material gate configured. Ask an administrator to add one.', 'error');
        return;
      }
      const qty = parseFloat(document.getElementById('gateReturnQty').value);
      const condition = document.getElementById('gateReturnCondition').value;
      const remarks = document.getElementById('gateReturnRemarks').value.trim();
      if (['Damaged', 'Rejected'].includes(condition) && !remarks) {
        const err = document.getElementById('gateReturnRemarksError');
        if (err) err.hidden = false;
        if (window.toast) window.toast('Remarks are required when condition is Damaged or Rejected.', 'error');
        return;
      }
      const vehicle = document.getElementById('gateReturnVehicle').value.trim();
      const driver = document.getElementById('gateReturnDriver').value.trim();
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Recording…'; }
      try {
        const res = await window.apiFetch('index.php', {
          resource: 'returns',
          action: 'record_return',
          return_id: returnId,
          quantity: qty,
          condition: condition,
          gate_id: gateId,
          vehicle_number: vehicle,
          driver_name: driver,
          remarks: remarks
        }, 'POST');
        if (res.success) {
          bootstrap.Modal.getInstance(gateReturnModal)?.hide();
          if (window.toast) window.toast(res.message || 'Return recorded successfully', 'Returned');
          await materialOutwardLookup(inp?.value || activeOutwardPass?.pass_code || '');
        } else {
          if (window.toast) window.toast(res.message || 'Could not record return', 'error');
        }
      } catch (err) {
        if (window.toast) window.toast(err.message, 'error');
      } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = 'Record return'; }
      }
    });
  }
}

// Search / Scan event listeners
if (scanBtn) scanBtn.onclick = () => lookup(inp.value);
if (inp) {
  inp.addEventListener('keydown', e => { 
    if (e.key === 'Enter') {
      e.preventDefault();
      lookup(inp.value); 
    }
  });
}
refreshInwardAwaiting();
refreshOutwardAwaiting();

// Candidate selection handler in Multiple Visitors Modal
const multiModalEl = document.getElementById('multipleVisitorsModal');
const multiModalInstance = multiModalEl ? bootstrap.Modal.getOrCreateInstance(multiModalEl) : null;

if (multiModalEl) {
  multiModalEl.addEventListener('click', e => {
    const btn = e.target.closest('.select-candidate-btn');
    const card = e.target.closest('.candidate-card');
    const target = btn || card;
    if (!target) return;

    const key = target.dataset.key;
    const passId = target.dataset.passId || null;
    const aptId = target.dataset.aptId || null;

    if (!key && !passId && !aptId) return;

    if (multiModalInstance) multiModalInstance.hide();
    if (inp && key) inp.value = key;
    lookup(key || '', true, passId, aptId);
  });
}

// Click on Arriving Next row -> Pre-fill scan and lookup
document.addEventListener('click', e => {
  const item = e.target.closest('.arriving-item');
  if (item && item.dataset.ref) {
    inp.value = item.dataset.ref;
    lookup(item.dataset.ref);
    window.scrollTo({ top: inp.offsetTop - 80, behavior: 'smooth' });
  }
});

// Check-in & Check-out actions inside scanResult box
box.addEventListener('click', async e => {
  const b = e.target.closest('[data-act]');
  if (!b) return;
  const act = b.dataset.act;
  const gateId = gateSelect ? gateSelect.value : 1;

  if (act === 'in') {
    b.disabled = true;
    b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking in…';
    try {
      const noVeh = document.getElementById('gateNoVehicle')?.checked || false;
      const vehNum = document.getElementById('gateVehicleNumber')?.value || '';
      const vehType = document.getElementById('gateVehicleType')?.value || '';
      const driverName = document.getElementById('gateDriverName')?.value || '';
      const paSelect = document.getElementById('gateParkingArea');
      const paId = paSelect?.value ? Number(paSelect.value) : null;
      const paBay = document.getElementById('gateParkingBay')?.value || '';
      const selectedPaOpt = paSelect?.selectedOptions?.[0];
      const isPaFull = selectedPaOpt?.dataset?.full === '1';
      let parkingOverrideReason = '';

      if (paId && isPaFull && !noVeh && vehNum.trim() !== '') {
        if (!CAN_PARKING_OVERRIDE) {
          window.toast('Selected parking area is full.', 'Parking Area Full');
          b.disabled = false;
          b.innerHTML = '<i class="bi bi-box-arrow-in-right me-1"></i>Record entry';
          return;
        }
        const paName = selectedPaOpt?.dataset?.name || 'Parking Area';
        const reasonInput = await window.promptModal({
          title: 'Parking Area Full',
          text: `Parking area is full (\${paName}). Provide an override reason to allow entry:`,
          inputPlaceholder: 'Enter override reason...',
          confirmButtonText: 'Allow Entry with Override',
          inputValidator: val => (!val || !val.trim()) ? 'Override reason is required.' : undefined
        });
        if (!reasonInput) {
          b.disabled = false;
          b.innerHTML = '<i class="bi bi-box-arrow-in-right me-1"></i>Record entry';
          return;
        }
        parkingOverrideReason = reasonInput.trim();
      }

      const payload = {
        action: 'entry',
        pass_id: activeLookupData?.pass_id || null,
        pass_number: activeLookupData?.pass_number || inp.value,
        gate_id: gateId,
        headcount: document.getElementById('gateEntryHeadcount')?.value || undefined,
        no_vehicle: noVeh,
        vehicle_number: vehNum,
        vehicle_type: vehType,
        driver_name: driverName,
        parking_area_id: paId,
        parking_bay: paBay,
        parking_override_reason: parkingOverrideReason || undefined
      };
      const res = await window.apiFetch('gate.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message || 'Entry recorded successfully', 'Checked In');
        if (res.data?.vehicle_warning) {
          window.toast(res.data.vehicle_warning, 'Vehicle Permit Warning');
        }
        box.className = 'scan-result';
        box.innerHTML = '';
        inp.value = '';
        refreshStats();
        refreshOnsiteTable();
        refreshArriving();
      } else {
        window.toast(res.message || 'Error recording entry', 'Action Blocked');
        b.disabled = false;
        b.innerHTML = '<i class="bi bi-box-arrow-in-right me-1"></i>Record entry';
      }
    } catch (err) {
      window.toast(err.message, 'Error');
      b.disabled = false;
      b.innerHTML = '<i class="bi bi-box-arrow-in-right me-1"></i>Record entry';
    }
  }

  if (act === 'out') {
    const vehMsg = activeLookupData?.vehicle_number ? ` Vehicle \${activeLookupData.vehicle_number} will be marked exited.` : '';
    const ok = await window.confirmModal({
      title: 'Record Visitor Exit?',
      text: `Confirm check-out for \${activeLookupData?.name || 'visitor'} (\${activeLookupData?.pass_number || inp.value})?\${vehMsg} The gate pass will be marked as Used.`,
      icon: 'question',
      confirmButtonText: '<i class="bi bi-box-arrow-right me-1"></i>Record Exit',
      cancelButtonText: 'Cancel'
    });
    if (!ok) return;

    b.disabled = true;
    b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking out…';
    try {
      const payload = {
        action: 'exit',
        pass_id: activeLookupData?.pass_id || null,
        pass_number: activeLookupData?.pass_number || inp.value,
        gate_id: gateId,
        headcount: document.getElementById('gateExitHeadcount')?.value || undefined
      };
      const res = await window.apiFetch('gate.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message || 'Exit recorded – visit closed', 'Checked Out');
        if (res.data?.vehicle_closed && res.data?.vehicle_number) {
          window.toast(`Vehicle \${res.data.vehicle_number} marked exited`, 'Vehicle Exited');
        }
        box.className = 'scan-result';
        box.innerHTML = '';
        inp.value = '';
        refreshStats();
        refreshOnsiteTable();
        refreshArriving();
      } else {
        window.toast(res.message || 'Error recording exit', 'Action Blocked');
        b.disabled = false;
        b.innerHTML = '<i class="bi bi-box-arrow-right me-1"></i>Record exit';
      }
    } catch (err) {
      window.toast(err.message, 'Error');
      b.disabled = false;
      b.innerHTML = '<i class="bi bi-box-arrow-right me-1"></i>Record exit';
    }
  }

  if (act === 'force-close') {
    const currentRemaining = Number(document.getElementById('gateExitHeadcount')?.dataset.remaining || activeLookupData?.entered_count || 1);
    const leavingInput = await window.promptModal({ title: 'People who left', text: `How many people actually left? Up to \${currentRemaining} may be recorded.`, inputValue: '0', inputPlaceholder: 'Number of people', inputValidator: val => (!/^\\d+$/.test(val) || Number(val) > currentRemaining) ? `Enter a number from 0 to \${currentRemaining}.` : undefined, confirmButtonText: 'Continue' });
    if (leavingInput === null) return;
    const leaving = Number(leavingInput);
    const reason = await window.promptModal({
      title: 'Close with missing people',
      text: 'Required reason for closing the visit while some people are unaccounted for:',
      inputPlaceholder: 'Enter reason...',
      confirmButtonText: 'Close visit',
      isDanger: true,
      inputValidator: val => (!val || !val.trim()) ? 'Reason is required.' : undefined
    });
    if (reason === null) return;
    const res = await window.apiFetch('gate.php', { action: 'exit', pass_id: activeLookupData?.pass_id, pass_number: activeLookupData?.pass_number || inp.value, gate_id: gateId, headcount: leaving, force_close: true, reason }, 'POST');
    if (res.success) { window.toast(res.message, 'Visit closed'); box.className = 'scan-result'; box.innerHTML = ''; refreshStats(); refreshOnsiteTable(); }
    else window.toast(res.message || 'Could not close visit', 'Action blocked');
  }

  if (act === 'add') {
    const count = await window.promptModal({ title: 'Add late arrivals', text: 'How many people are arriving now?', inputPlaceholder: 'Number of people', inputValue: '1', inputValidator: val => (!/^\\d+$/.test(val) || Number(val) < 1) ? 'Enter a number greater than zero.' : undefined, confirmButtonText: 'Add people' });
    if (count === null) return;
    const res = await window.apiFetch('gate.php', { action: 'add_headcount', log_id: activeLookupData?.log_id, pass_id: activeLookupData?.pass_id, headcount: Number(count) }, 'POST');
    if (res.success) { window.toast(res.message, 'Updated'); lookup(inp.value || activeLookupData?.pass_number, true, activeLookupData?.pass_id); refreshStats(); refreshOnsiteTable(); }
    else window.toast(res.message || 'Could not add people', 'Action blocked');
  }

  if (act === 'deny') {
    const reason = await window.promptModal({
      title: 'Log Denied Entry',
      text: `Record security refusal for \${activeLookupData?.name || inp.value}:`,
      inputValue: activeLookupData?.why || 'Security gate policy refusal',
      inputPlaceholder: 'Enter reason for denying entry...',
      confirmButtonText: 'Log Exception',
      isDanger: true,
      inputValidator: (val) => {
        if (!val || !val.trim()) return 'Reason is required.';
      }
    });
    if (reason === null) return;

    try {
      const res = await window.apiFetch('gate.php', {
        action: 'exception',
        type: 'Denied entry',
        person: activeLookupData?.name || inp.value,
        reason: reason
      }, 'POST');
      if (res.success) {
        window.toast('Denied entry recorded in system audit trail', 'Logged');
        box.className = 'scan-result';
        box.innerHTML = '';
        inp.value = '';
        refreshExceptions();
      }
    } catch (err) {
      window.toast(err.message, 'Error');
    }
  }
});

box.addEventListener('input', e => {
  if (e.target.id !== 'gateExitHeadcount') return;
  const remaining = Number(e.target.dataset.remaining || 0);
  const leaving = Math.max(0, Number(e.target.value || 0));
  const warning = document.getElementById('gateExitWarning');
  if (warning) warning.textContent = leaving < remaining ? `\${remaining - leaving} will still be inside.` : '';
});

// Row-level "Check out" button in Currently On Site table
document.addEventListener('click', async e => {
  const btn = e.target.closest('.checkout-row-btn');
  if (!btn) return;
  const pass = btn.dataset.pass;
  const name = btn.dataset.name || 'Visitor';
  const logId = btn.dataset.logId;
  const gateId = gateSelect ? gateSelect.value : 1;

  const ok = await window.confirmModal({
    title: 'Check Out Visitor?',
    text: `Record exit for \${name} (Pass: \${pass})? This will mark the pass as Used and close the visit.`,
    icon: 'question',
    confirmButtonText: '<i class="bi bi-box-arrow-right me-1"></i>Check Out',
    cancelButtonText: 'Cancel'
  });
  if (!ok) return;

  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>';

  try {
    const res = await window.apiFetch('gate.php', {
      action: 'exit',
      pass_number: pass,
      log_id: logId,
      gate_id: gateId
    }, 'POST');

    if (res.success) {
      window.toast(res.message || 'Exit recorded successfully', 'Checked Out');
      refreshStats();
      refreshOnsiteTable();
      refreshArriving();
    } else {
      window.toast(res.message || 'Failed to check out', 'Action Blocked');
      btn.disabled = false;
      btn.innerHTML = '<i class="bi bi-box-arrow-right"></i><span>Check out</span>';
    }
  } catch (err) {
    window.toast(err.message, 'Error');
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-box-arrow-right"></i><span>Check out</span>';
  }
});

// Exception modal submit handler
const exModal = document.getElementById('exceptionModal');
if (exModal) {
  const exForm = exModal.querySelector('form');
  if (exForm) {
    exForm.addEventListener('submit', async e => {
      e.preventDefault();
      const selType = document.getElementById('exType');
      const inpPerson = document.getElementById('exPerson');
      const txtReason = document.getElementById('exReason');

      if (!selType.value || !txtReason.value.trim()) {
        exForm.classList.add('was-validated');
        return;
      }

      const submitBtn = exForm.querySelector('button[type="submit"]');
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Savingâ€¦';

      try {
        const res = await window.apiFetch('gate.php', {
          action: 'exception',
          type: selType.value,
          person: inpPerson.value.trim(),
          reason: txtReason.value.trim()
        }, 'POST');

        if (res.success) {
          const modalInstance = bootstrap.Modal.getInstance(exModal);
          if (modalInstance) modalInstance.hide();
          window.toast('Exception logged to system audit trail', 'Recorded');
          selType.value = '';
          inpPerson.value = '';
          txtReason.value = '';
          exForm.classList.remove('was-validated');
          refreshExceptions();
        } else {
          window.toast(res.message || 'Error recording exception', 'Error');
        }
      } catch (err) {
        window.toast(err.message, 'Error');
      } finally {
        submitBtn.disabled = false;
        submitBtn.innerHTML = 'Save exception';
      }
    });
  }
}
</script>
JS;
require_once __DIR__ . '/../../includes/footerscript.php'; ?>

<?php
require_once __DIR__ . '/../../includes/helpers.php';
require_auth();

// Check access before processing writes, rather than waiting for the page header.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['form_action'] ?? 'create';
    $perm = ($action === 'update') ? 'edit' : 'create';
    if (!can('appointments', $perm) || !can_see('appointments')) {
        http_response_code(403);
        $pageTitle = 'Action unavailable';
        $activeNav = 'appointments';
        require_once __DIR__ . '/../../includes/header.php';
        page_header('Action unavailable', 'Your current role cannot change appointment records.',
            '<a class="btn btn-outline-slate" href="' . page_url('appointments', 'list') . '">Back to appointments</a>');
        require_once __DIR__ . '/../../includes/footer.php';
        require_once __DIR__ . '/../../includes/footerscript.php';
        exit;
    }
}

// Handle POST submissions (Create, Update)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['form_action'] ?? 'create';
    $ref = trim($_POST['ref'] ?? '');

    if ($action === 'create') {
        $newRef = save_new_appointment($_POST);
        if ($newRef) {
            header("Location: " . page_url('appointments', 'add', ['id' => $newRef, 'mode' => 'view', 'created' => 1]));
            exit;
        }
    } elseif ($action === 'update' && $ref) {
        $ok = update_appointment_record($ref, $_POST);
        header("Location: " . page_url('appointments', 'add', ['id' => $ref, 'mode' => 'view', 'updated' => 1]));
        exit;
    }
}

// Determine mode & current appointment
$id = trim($_GET['id'] ?? ($_GET['ref'] ?? ''));
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');
$appointment = $id ? get_appointment_by_ref($id) : null;
if ($mode === 'edit' && $appointment && in_array($appointment['status'], ['No-show', 'Expired'], true)) {
    header('Location: ' . page_url('appointments', 'add', ['id' => $id, 'mode' => 'view']));
    exit;
}

// If visitor_id is in the URL (new mode only), load that visitor from DB (visitors joined to visitor_categories)
$prefillVisitor = null;
$watchlistMatch = null;
$visitorIdParam = (isset($_GET['visitor_id']) && is_numeric($_GET['visitor_id'])) ? (int)$_GET['visitor_id'] : 0;
if ($mode === 'new' && $visitorIdParam > 0) {
    $db = get_db();
    $stmtVis = $db->prepare("SELECT v.*, vc.category_name 
                             FROM visitors v 
                             LEFT JOIN visitor_categories vc ON v.category_id = vc.id 
                             WHERE v.id = ? 
                             LIMIT 1");
    $stmtVis->execute([$visitorIdParam]);
    $prefillVisitor = $stmtVis->fetch(PDO::FETCH_ASSOC);

    if ($prefillVisitor) {
        $visName = trim((string)($prefillVisitor['name'] ?? ''));
        $visPhone = trim((string)($prefillVisitor['phone'] ?? ''));
        $wConds = [];
        $wParams = [];
        if ($visName !== '') {
            $wConds[] = "LOWER(TRIM(person_name)) = LOWER(TRIM(?))";
            $wParams[] = $visName;
        }
        if ($visPhone !== '') {
            $wConds[] = "(phone = ? AND phone != '')";
            $wParams[] = $visPhone;
        }
        if (!empty($wConds)) {
            $stmtWatch = $db->prepare("SELECT id, person_name, company_name, phone, reason, action_to_take 
                                       FROM watchlist 
                                       WHERE status = 'Active' AND (" . implode(" OR ", $wConds) . ") 
                                       LIMIT 1");
            $stmtWatch->execute($wParams);
            $watchlistMatch = $stmtWatch->fetch(PDO::FETCH_ASSOC);
        }
    }
}

// If an ID was passed but not found, fallback to new
if ($id && !$appointment && $mode !== 'new') {
    header("Location: " . page_url('appointments', 'list', ['not_found' => 1]));
    exit;
}

$db = get_db();
$allHosts = get_all_hosts();
$allDepartments = $db->query("SELECT d.id, d.site_id, d.dept_name, s.site_name 
                              FROM departments d 
                              JOIN sites s ON d.site_id = s.id 
                              WHERE d.is_active = 1 AND s.is_active = 1 
                              ORDER BY d.dept_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$allSitesList = $db->query("SELECT id, site_code, site_name FROM sites WHERE is_active = 1 ORDER BY site_name ASC")->fetchAll(PDO::FETCH_ASSOC);

$editSiteId = 0;
$existingHostQualifies = false;
$inactiveHostRow = null;

if ($mode === 'edit' && $appointment) {
    $editSite = $appointment['site'] ?? $currentSite;
    $editSiteId = (int)($appointment['site_id'] ?? 0);
    if (!$editSiteId) {
        foreach ($allSitesList as $s) {
            if ($s['site_name'] === $editSite) {
                $editSiteId = (int)$s['id'];
                break;
            }
        }
    }

    $existingHostId = (int)($appointment['host_user_id'] ?? 0);
    if ($existingHostId > 0) {
        foreach ($allHosts as $h) {
            if ((int)$h['id'] === $existingHostId && (int)$h['site_id'] === $editSiteId) {
                $existingHostQualifies = true;
                break;
            }
        }
        if (!$existingHostQualifies) {
            $stmtInact = $db->prepare("SELECT u.id, u.name, u.is_active, r.role_key, u.site_id, COALESCE(d.dept_name, '') AS dept_name 
                                       FROM users u 
                                       JOIN roles r ON u.role_id = r.id 
                                       LEFT JOIN departments d ON u.dept_id = d.id 
                                       WHERE u.id = ? LIMIT 1");
            $stmtInact->execute([$existingHostId]);
            $inactiveHostRow = $stmtInact->fetch(PDO::FETCH_ASSOC);
            if (!$inactiveHostRow) {
                $inactiveHostRow = [
                    'id' => $existingHostId,
                    'name' => $appointment['host'] ?: 'Previous Host',
                    'dept_name' => $appointment['dept'] ?: '',
                    'is_active' => 0
                ];
            }
        }
    }
}

$pageTitle = ($mode === 'view') 
    ? 'Appointment ' . ($appointment['ref'] ?? '') 
    : (($mode === 'edit') ? 'Edit Appointment' : 'New Appointment');

$activeNav = 'appointments';
$needsQR = $mode === 'view' && $appointment !== null;

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if ($mode === 'view' && $appointment): ?>
  <!-- ======================================================================
       VIEW MODE: Minimalist Comprehensive Detail & Digital Badge View
       ====================================================================== -->
  <?php
    $ref = $appointment['ref'];
    $actions = '<a href="' . page_url('appointments', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a> ';
    if (can('appointments', 'edit')) {
        $actions .= '<a href="' . page_url('appointments', 'add', ['id' => $ref, 'mode' => 'edit']) . '" class="btn btn-outline-slate"><i class="bi bi-pencil me-1"></i>Edit</a> ';
    }
    if (can('passes', 'create')) {
        $actions .= '<a href="' . page_url('passes', 'add', ['ref' => $ref]) . '" class="btn btn-primary"><i class="bi bi-printer me-1"></i>Print Pass</a>';
    }

    page_header(
        $appointment['visitor'] . ' · ' . $ref,
        'Scheduled visit at ' . $appointment['site'] . ' with ' . $appointment['host'],
        $actions,
        [
            ['label' => 'Appointments', 'url' => page_url('appointments', 'list')],
            ['label' => $ref]
        ]
    );
  ?>

  <?php if (isset($_GET['created'])): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 border-0 shadow-sm mb-4">
      <i class="bi bi-check-circle-fill text-success fs-5"></i>
      <div>Appointment <strong><?= e($ref) ?></strong> was scheduled successfully (Status: <strong>Pending approval</strong>). A digital pass QR has been generated.</div>
    </div>
  <?php elseif (isset($_GET['updated'])): ?>
    <div class="alert alert-info d-flex align-items-center gap-2 border-0 shadow-sm mb-4">
      <i class="bi bi-info-circle-fill text-info fs-5"></i>
      <div>Appointment <strong><?= e($ref) ?></strong> was updated successfully.</div>
    </div>
  <?php elseif (isset($_GET['checkedin'])): ?>
    <div class="alert alert-success d-flex align-items-center gap-2 border-0 shadow-sm mb-4">
      <i class="bi bi-door-open-fill text-success fs-5"></i>
      <div>Visitor checked in successfully. Current status updated to <strong>Inside</strong>.</div>
    </div>
  <?php endif; ?>

  <div class="row g-4">
    <!-- Left Column: Visit Information Cards -->
    <div class="col-lg-8">
      <!-- Visitor Profile Card -->
      <div class="detail-card">
        <div class="detail-section-title">
          <i class="bi bi-person-badge text-primary"></i>
          <span>Visitor Profile</span>
          <span class="ms-auto"><?= badge($appointment['status']) ?></span>
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Full Name</span>
              <span class="detail-value"><?= e($appointment['visitor']) ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Organization</span>
              <span class="detail-value"><?= e($appointment['company']) ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Category</span>
              <span class="detail-value"><?= e($appointment['category'] ?? 'Visitor') ?></span>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Phone</span>
              <span class="detail-value"><?= e($appointment['phone'] ?? '+91 98220 41177') ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Email</span>
              <span class="detail-value"><?= e($appointment['email'] ?? 'visitor@example.com') ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Group Size</span>
              <span class="detail-value">
                <span class="badge bg-light text-dark border"><?= (int)($appointment['group'] ?? 1) ?> Person(s)</span>
              </span>
            </div>
          </div>
        </div>
      </div>

      <!-- Schedule & Host Destination Card -->
      <div class="detail-card">
        <div class="detail-section-title">
          <i class="bi bi-calendar2-event text-primary"></i>
          <span>Schedule &amp; Destination</span>
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Date &amp; Time</span>
              <span class="detail-value text-primary"><?= e($appointment['when']) ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Site / Branch</span>
              <span class="detail-value"><?= e($appointment['site']) ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Meeting Purpose</span>
              <span class="detail-value"><?= e($appointment['purpose']) ?></span>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Host Employee</span>
              <span class="detail-value"><?= e($appointment['host']) ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Department</span>
              <span class="detail-value"><?= e($appointment['dept'] ?: '—') ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Allowed Area</span>
              <span class="detail-value">Main Office &amp; Conference Block</span>
            </div>
          </div>
        </div>
      </div>

      <!-- Logistics & Vehicle Details -->
      <div class="detail-card">
        <div class="detail-section-title">
          <i class="bi bi-truck text-primary"></i>
          <span>Vehicle &amp; Safety Compliance</span>
        </div>
        <div class="row g-3">
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Vehicle Number</span>
              <span class="detail-value mono"><?= e(!empty($appointment['vehicle']) ? $appointment['vehicle'] : 'None (Pedestrian)') ?></span>
            </div>
            <div class="detail-row">
              <span class="detail-label">Vehicle Type</span>
              <span class="detail-value"><?= e(!empty($appointment['vehicle_type']) ? $appointment['vehicle_type'] : 'N/A') ?></span>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-row">
              <span class="detail-label">Safety Induction</span>
              <span class="detail-value text-success"><i class="bi bi-check-circle me-1"></i>Completed</span>
            </div>
            <div class="detail-row">
              <span class="detail-label">PPE Status</span>
              <span class="detail-value text-muted">Standard safety helmet &amp; shoes</span>
            </div>
          </div>
          <?php if (!empty($appointment['notes'])): ?>
            <div class="col-12 mt-2">
              <div class="p-2 bg-light rounded text-muted small">
                <strong>Host Instructions:</strong> <?= e($appointment['notes']) ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Audit & Workflow Log -->
      <div class="detail-card">
        <div class="detail-section-title">
          <i class="bi bi-clock-history text-primary"></i>
          <span>Workflow &amp; Audit Trail</span>
        </div>
        <div class="d-flex flex-column gap-3">
          <?php
            $stmtHist = get_db()->prepare("SELECT action, actor_name, actor_role, reason, created_at FROM audit_logs WHERE record_ref = ? ORDER BY created_at DESC");
            $stmtHist->execute([$ref]);
            $histLogs = $stmtHist->fetchAll(PDO::FETCH_ASSOC);
          ?>
          <?php if (empty($histLogs)): ?>
            <div class="text-muted small py-2">
              <i class="bi bi-info-circle me-1"></i>No audit history recorded yet.
            </div>
          <?php else: ?>
            <?php foreach ($histLogs as $log): 
              $actLower = strtolower($log['action']);
              $icon = 'check-lg';
              $badgeCls = 'bg-success-subtle text-success';
              if ($actLower === 'cancelled') {
                $icon = 'x-circle';
                $badgeCls = 'bg-danger-subtle text-danger';
              } elseif ($actLower === 'rescheduled') {
                $icon = 'calendar-range';
                $badgeCls = 'bg-info-subtle text-info';
              } elseif ($actLower === 'rejected') {
                $icon = 'x-lg';
                $badgeCls = 'bg-danger-subtle text-danger';
              }
            ?>
              <div class="d-flex align-items-center gap-3">
                <div class="badge <?= $badgeCls ?> p-2 rounded-circle"><i class="bi bi-<?= $icon ?>"></i></div>
                <div>
                  <div class="fw-semibold text-dark small"><?= e($log['action']) ?></div>
                  <div class="text-muted small">By <?= e($log['actor_name']) ?> (<?= e($log['actor_role']) ?>) · <?= e($log['reason'] ?? 'Action logged') ?></div>
                </div>
<span class="ms-auto text-muted small"><?= format_datetime($log['created_at']) ?></span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Right Column: Digital Pass Preview & Gate Operations -->
    <div class="col-lg-4">
      <div class="pass-badge-preview">
        <div class="d-flex align-items-center justify-content-between mb-2">
          <span class="fw-bold text-dark small text-uppercase tracking-wider">GatePass Digital Badge</span>
          <span class="badge bg-primary text-white small"><?= e($appointment['site']) ?></span>
        </div>

        <div class="qr-box-wrap" id="badgeQrBox"></div>

        <div class="fw-bold text-dark fs-5 mb-0"><?= e($appointment['visitor']) ?></div>
        <div class="text-muted small mb-2"><?= e($appointment['company']) ?></div>

        <div class="py-2 px-3 bg-light rounded text-start small mb-3">
          <div class="d-flex justify-content-between mb-1">
            <span class="text-muted">Pass ID:</span>
            <span class="fw-bold mono"><?= e($ref) ?></span>
          </div>
          <div class="d-flex justify-content-between mb-1">
            <span class="text-muted">Valid On:</span>
            <span class="fw-semibold"><?= e($appointment['when']) ?></span>
          </div>
          <div class="d-flex justify-content-between">
            <span class="text-muted">Visiting:</span>
            <span class="fw-semibold"><?= e($appointment['host']) ?></span>
          </div>
        </div>

        <?php if (can('approvals', 'approve') && strtolower($appointment['status'] ?? '') === 'pending approval'): ?>
          <div class="d-flex gap-2 mb-2">
            <button type="button" class="btn btn-success flex-fill py-2 fw-semibold" id="viewApproveBtn">
              <i class="bi bi-check-lg me-1"></i>Approve
            </button>
            <button type="button" class="btn btn-outline-danger flex-fill py-2 fw-semibold" id="viewRejectBtn">
              <i class="bi bi-x-lg me-1"></i>Reject
            </button>
          </div>
        <?php endif; ?>

        <?php if (can('appointments', 'cancel') && !in_array(strtolower($appointment['status']), ['cancelled', 'checked out', 'rejected', 'no-show', 'expired'], true)): ?>
          <button type="button" class="btn btn-outline-danger w-100 py-2 mb-2" data-bs-toggle="modal" data-bs-target="#cancelViewModal">
            <i class="bi bi-x-circle me-1"></i>Cancel Appointment
          </button>
        <?php endif; ?>

        <?php if (can('passes', 'create')): ?>
        <a href="<?= page_url('passes', 'add', ['ref' => $ref]) ?>" class="btn btn-outline-slate w-100 py-2">
          <i class="bi bi-printer me-1"></i>Print Official Badge
        </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Cancel Confirmation Modal (View Mode) -->
  <div class="modal fade" id="cancelViewModal" tabindex="-1" aria-hidden="true">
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
            Are you sure you want to cancel appointment <strong class="mono text-dark"><?= e($ref) ?></strong> for <strong><?= e($appointment['visitor']) ?></strong>?
          </p>
          <div>
            <label class="form-label req" for="cancelViewReason">Reason for cancellation</label>
            <textarea class="form-control" id="cancelViewReason" rows="3" placeholder="Provide cancellation reason (required for audit history)..." required></textarea>
            <div class="form-text small">This reason will be logged in the immutable audit history.</div>
          </div>
        </div>
        <div class="modal-footer border-top-0 pt-0">
          <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Keep Appointment</button>
          <button type="button" class="btn btn-danger" id="confirmViewCancelBtn">
            <i class="bi bi-x-circle me-1"></i>Confirm Cancellation
          </button>
        </div>
      </div>
    </div>
  </div>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      if (window.renderQR) {
        window.renderQR('#badgeQrBox', <?= json_encode('GATEDESK:' . $ref . ':' . $appointment['visitor'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
      }

      const confirmBtn = document.getElementById('confirmViewCancelBtn');
      const reasonInput = document.getElementById('cancelViewReason');
      const cancelModalEl = document.getElementById('cancelViewModal');
      const cancelModal = cancelModalEl ? bootstrap.Modal.getOrCreateInstance(cancelModalEl) : null;

      if (confirmBtn) {
        confirmBtn.addEventListener('click', async () => {
          const reason = reasonInput.value.trim();
          if (!reason) {
            reasonInput.focus();
            reasonInput.classList.add('is-invalid');
            return;
          }
          reasonInput.classList.remove('is-invalid');

          confirmBtn.disabled = true;
          confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Cancelling…';

          try {
            const res = await window.apiFetch('appointments.php', {
              action: 'cancel',
              ref: <?= json_encode($ref) ?>,
              reason: reason
            }, 'POST');

            if (res.success) {
              if (cancelModal) cancelModal.hide();
              window.toast('Appointment cancelled successfully', 'Cancelled');
              setTimeout(() => window.location.reload(), 600);
            } else {
              window.toast(res.message || 'Error cancelling appointment', 'Error');
            }
          } catch (err) {
            window.toast(err.message, 'Error');
          } finally {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = '<i class="bi bi-x-circle me-1"></i>Confirm Cancellation';
          }
        });
      }

      // Quick Approve
      const viewApproveBtn = document.getElementById('viewApproveBtn');
      if (viewApproveBtn) {
        viewApproveBtn.addEventListener('click', async () => {
          const ok = await window.confirmModal({
            title: 'Approve Visit?',
            text: 'Approve this visit? A gate pass will be authorized and issued.',
            icon: 'question',
            confirmButtonText: '<i class="bi bi-check-lg me-1"></i>Approve Visit',
            cancelButtonText: 'Cancel'
          });
          if (!ok) return;

          viewApproveBtn.disabled = true;
          viewApproveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Approving…';
          try {
            const res = await window.apiFetch('approvals.php', {
              action: 'decision',
              ref: <?= json_encode($ref) ?>,
              decision: 'Approve',
              comment: 'Approved from appointment details'
            }, 'POST');
            if (res.success) {
              window.toast(res.message || 'Visit approved successfully');
              setTimeout(() => window.location.reload(), 600);
            } else {
              window.toast(res.message || 'Action failed', 'Error');
              viewApproveBtn.disabled = false;
              viewApproveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Approve';
            }
          } catch (err) {
            window.toast(err.message, 'Error');
            viewApproveBtn.disabled = false;
            viewApproveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Approve';
          }
        });
      }

      // Quick Reject
      const viewRejectBtn = document.getElementById('viewRejectBtn');
      if (viewRejectBtn) {
        viewRejectBtn.addEventListener('click', async () => {
          const reason = await window.promptModal({
            title: 'Reject Visit Appointment',
            text: 'Please enter the reason for rejecting this visit (required):',
            inputPlaceholder: 'Enter rejection reason...',
            confirmButtonText: '<i class="bi bi-x-lg me-1"></i>Reject Visit',
            cancelButtonText: 'Cancel',
            isDanger: true,
            inputValidator: (val) => {
              if (!val || !val.trim()) return 'A rejection reason is required.';
            }
          });
          if (reason === null) return;
          const trimmed = reason.trim();

          viewRejectBtn.disabled = true;
          viewRejectBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Rejecting…';
          try {
            const res = await window.apiFetch('approvals.php', {
              action: 'decision',
              ref: <?= json_encode($ref) ?>,
              decision: 'Reject',
              comment: trimmed
            }, 'POST');
            if (res.success) {
              window.toast(res.message || 'Visit rejected successfully');
              setTimeout(() => window.location.reload(), 600);
            } else {
              window.toast(res.message || 'Action failed', 'Error');
              viewRejectBtn.disabled = false;
              viewRejectBtn.innerHTML = '<i class="bi bi-x-lg me-1"></i>Reject';
            }
          } catch (err) {
            window.toast(err.message, 'Error');
            viewRejectBtn.disabled = false;
            viewRejectBtn.innerHTML = '<i class="bi bi-x-lg me-1"></i>Reject';
          }
        });
      }
    });
  </script>

<?php elseif ($mode === 'edit' && $appointment): ?>
  <!-- ======================================================================
       EDIT MODE: Pre-filled form with Save & Cancel actions
       ====================================================================== -->
  <?php
    $ref = $appointment['ref'];
    $actions = '<a href="' . page_url('appointments', 'add', ['id' => $ref, 'mode' => 'view']) . '" class="btn btn-outline-slate"><i class="bi bi-x-lg me-1"></i>Cancel</a>';
    page_header(
        'Edit Appointment · ' . $ref,
        'Modify visit details, host, destination or reschedule arrival.',
        $actions,
        [
            ['label' => 'Appointments', 'url' => page_url('appointments', 'list')],
            ['label' => $ref, 'url' => page_url('appointments', 'add', ['id' => $ref, 'mode' => 'view'])],
            ['label' => 'Edit']
        ]
    );
  ?>

  <form method="POST" action="<?= page_url('appointments', 'add') ?>" class="needs-validation" novalidate id="editAppointmentForm">
    <input type="hidden" name="form_action" value="update">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="ref" value="<?= e($ref) ?>">

    <div class="row g-4">
      <div class="col-lg-8">
        <!-- Visitor Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-person text-primary"></i>
            <span>Visitor Information</span>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label req">Visitor Full Name</label>
              <input type="text" class="form-control" name="visitor" value="<?= e($appointment['visitor']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Company / Organization</label>
              <input type="text" class="form-control" name="company" value="<?= e($appointment['company']) ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Category</label>
              <select class="form-select" name="category">
                <?php foreach (['Customer', 'Supplier', 'Vendor', 'Interview candidate', 'Delivery person', 'Contractor', 'Official', 'Personal guest'] as $cat): ?>
                  <option value="<?= e($cat) ?>" <?= ($appointment['category'] ?? '') === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Phone Number</label>
              <input type="text" class="form-control" name="phone" value="<?= e($appointment['phone'] ?? '') ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Email Address</label>
              <input type="email" class="form-control" name="email" value="<?= e($appointment['email'] ?? '') ?>">
            </div>
          </div>
        </div>

        <!-- Schedule & Location Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-geo-alt text-primary"></i>
            <span>Host &amp; Schedule Details</span>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label req">Host Employee</label>
              <select class="form-select" name="host" id="editHostSelect" required>
                <option value="">Select Host Employee...</option>
                <?php if (!$existingHostQualifies && $inactiveHostRow): ?>
                  <option value="<?= (int)$inactiveHostRow['id'] ?>" data-inactive="1" data-dept="<?= e($inactiveHostRow['dept_name']) ?>" selected class="text-danger fw-semibold">
                    <?= e($inactiveHostRow['name']) ?> (inactive)
                  </option>
                <?php endif; ?>
                <?php foreach ($allHosts as $h): ?>
                  <?php if ((int)$h['site_id'] === $editSiteId): 
                    $isSelected = $existingHostQualifies && ((int)$h['id'] === $existingHostId);
                  ?>
                    <option value="<?= (int)$h['id'] ?>" data-dept="<?= e($h['dept_name']) ?>" <?= $isSelected ? 'selected' : '' ?>>
                      <?= e($h['name']) ?><?= $h['dept_name'] ? ' (' . e($h['dept_name']) . ')' : '' ?>
                    </option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Please select a valid host employee.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Department</label>
              <select class="form-select" name="dept" id="editDeptSelect" required>
                <option value="">Select department...</option>
                <?php 
                $apptDept = $appointment['dept'] ?? '';
                $foundDept = false;
                foreach ($allDepartments as $d): 
                  if ((int)$d['site_id'] === $editSiteId):
                    $isDeptSelected = ($d['dept_name'] === $apptDept);
                    if ($isDeptSelected) $foundDept = true;
                ?>
                  <option value="<?= e($d['dept_name']) ?>" <?= $isDeptSelected ? 'selected' : '' ?>>
                    <?= e($d['dept_name']) ?>
                  </option>
                <?php 
                  endif;
                endforeach; 
                ?>
                <?php if ($apptDept !== '' && !$foundDept): ?>
                  <option value="<?= e($apptDept) ?>" selected><?= e($apptDept) ?></option>
                <?php endif; ?>
              </select>
              <div class="invalid-feedback">Please select the department.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Site Location</label>
              <select class="form-select" name="site" id="editSiteSelect" required>
                <?php foreach ($allSitesList as $site): ?>
                  <option value="<?= e($site['site_name']) ?>" <?= $editSite === $site['site_name'] ? 'selected' : '' ?> data-id="<?= (int)$site['id'] ?>">
                    <?= e($site['site_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Please select the site location.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Date</label>
              <input type="date" class="form-control" name="date" value="<?= e($appointment['date'] ?? $appointment['scheduled_date'] ?? date('Y-m-d')) ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Time</label>
              <input type="time" class="form-control" name="time" value="<?= e(substr($appointment['time'] ?? $appointment['start_time'] ?? '11:00', 0, 5)) ?>" required>
            </div>
            <div class="col-md-8">
              <label class="form-label req">Purpose of Visit</label>
              <input type="text" class="form-control" name="purpose" value="<?= e($appointment['purpose']) ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Group Count</label>
              <input type="number" class="form-control" name="group" min="1" max="50" value="<?= (int)($appointment['group'] ?? $appointment['accompanying_count'] ?? 1) ?>">
            </div>
            <div class="col-12">
              <label class="form-label">Reschedule / Update Reason <span class="text-muted small">(saved into audit log if date or time changes)</span></label>
              <input type="text" class="form-control" name="reschedule_reason" placeholder="e.g. Host requested postponement to 2:00 PM">
            </div>
          </div>
        </div>

        <!-- Logistics Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-truck text-primary"></i>
            <span>Vehicle &amp; Notes</span>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Vehicle Registration No.</label>
              <input type="text" class="form-control" name="vehicle" value="<?= e($appointment['vehicle'] ?? '') ?>" placeholder="e.g. MH12 AB 1234">
            </div>
            <div class="col-md-6">
              <label class="form-label">Vehicle Type</label>
              <input type="text" class="form-control" name="vehicle_type" value="<?= e($appointment['vehicle_type'] ?? '') ?>" placeholder="Car, Two-wheeler, Truck">
            </div>
            <div class="col-12">
              <label class="form-label">Special Notes / Security Briefing</label>
              <textarea class="form-control" name="notes" rows="2"><?= e($appointment['notes'] ?? '') ?></textarea>
            </div>
          </div>
        </div>
      </div>

      <!-- Right Column Controls -->
      <div class="col-lg-4">
        <div class="detail-card sticky-top" style="top: 80px;">
          <div class="detail-section-title">
            <i class="bi bi-sliders text-primary"></i>
            <span>Status &amp; Actions</span>
          </div>
          <div class="mb-3">
            <label class="form-label">Appointment Status</label>
            <select class="form-select" name="status">
              <?php foreach (['Approved', 'Pending approval', 'Checked in', 'Checked out', 'Info requested', 'Rescheduled', 'No-show', 'Cancelled', 'Expired'] as $st): ?>
                <option value="<?= e($st) ?>" <?= strtolower($appointment['status']) === strtolower($st) ? 'selected' : '' ?>><?= e($st) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <hr class="my-3">
          <?php if (can('appointments', 'edit')): ?>
          <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold mb-2" id="saveEditBtn">
            <i class="bi bi-check-lg me-1"></i>Save Changes
          </button>
          <?php endif; ?>
          <a href="<?= page_url('appointments', 'add', ['id' => $ref, 'mode' => 'view']) ?>" class="btn btn-outline-slate w-100 py-2">
            Cancel
          </a>
        </div>
      </div>
    </div>
  </form>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const editForm = document.getElementById('editAppointmentForm');
      const saveBtn = document.getElementById('saveEditBtn');
      const editSiteSelect = document.getElementById('editSiteSelect');
      const editHost = document.getElementById('editHostSelect');
      const editDept = document.getElementById('editDeptSelect');

      const allHostsData = <?= json_encode($allHosts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      const allDeptsData = <?= json_encode($allDepartments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      const allSitesData = <?= json_encode($allSitesList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

      function reloadEditHostsAndDepts(selectedSiteName) {
        if (!selectedSiteName) return;
        const siteObj = allSitesData.find(s => s.site_name === selectedSiteName);
        const selectedSiteId = siteObj ? siteObj.id : null;

        // Reload Hosts
        if (editHost) {
          const currentVal = editHost.value;
          const currentOpt = editHost.selectedOptions[0];
          const isCurrentlyInactive = currentOpt && currentOpt.dataset.inactive === '1';

          editHost.innerHTML = '<option value="">Select Host Employee...</option>';
          let stillMatches = false;

          allHostsData.forEach(h => {
            const matchesSite = (h.site_name === selectedSiteName) || (selectedSiteId && String(h.site_id) === String(selectedSiteId));
            if (matchesSite) {
              const opt = document.createElement('option');
              opt.value = h.id;
              opt.dataset.dept = h.dept_name || '';
              opt.dataset.site = h.site_name;
              opt.textContent = `${h.name}${h.dept_name ? ' (' + h.dept_name + ')' : ''}`;
              if (!isCurrentlyInactive && String(h.id) === String(currentVal)) {
                opt.selected = true;
                stillMatches = true;
              }
              editHost.appendChild(opt);
            }
          });

          // If previously selected host does not belong to new site, clear it
          if (!stillMatches) {
            editHost.value = '';
          }
        }

        // Reload Departments
        if (editDept) {
          const currentDeptVal = editDept.value;
          editDept.innerHTML = '<option value="">Select department...</option>';
          let deptStillMatches = false;

          allDeptsData.forEach(d => {
            const matchesSite = (d.site_name === selectedSiteName) || (selectedSiteId && String(d.site_id) === String(selectedSiteId));
            if (matchesSite) {
              const opt = document.createElement('option');
              opt.value = d.dept_name;
              opt.textContent = d.dept_name;
              if (d.dept_name === currentDeptVal) {
                opt.selected = true;
                deptStillMatches = true;
              }
              editDept.appendChild(opt);
            }
          });

          if (!deptStillMatches) {
            editDept.value = '';
          }
        }
      }

      if (editSiteSelect) {
        editSiteSelect.addEventListener('change', () => {
          reloadEditHostsAndDepts(editSiteSelect.value);
        });
      }

      if (editHost && editDept) {
        editHost.addEventListener('change', () => {
          const opt = editHost.selectedOptions[0];
          const dept = (opt && opt.dataset.dept) ? opt.dataset.dept.trim() : '';
          if (dept) {
            let found = false;
            for (let option of editDept.options) {
              if (option.value.toLowerCase() === dept.toLowerCase()) {
                editDept.value = option.value;
                found = true;
                break;
              }
            }
            if (!found) {
              const newOpt = document.createElement('option');
              newOpt.value = dept;
              newOpt.textContent = dept;
              newOpt.selected = true;
              editDept.appendChild(newOpt);
            }
          } else {
            editDept.value = '';
          }
        });
      }

      if (editForm && saveBtn) {
        editForm.addEventListener('submit', async (e) => {
          e.preventDefault();

          // Check if selected host is inactive
          const selOpt = editHost ? editHost.selectedOptions[0] : null;
          if (selOpt && (selOpt.dataset.inactive === '1' || !selOpt.value)) {
            window.toast('The assigned host is inactive or no longer authorized. Please select an active host employee before saving.', 'Valid Host Required');
            if (editHost) {
              editHost.classList.add('is-invalid');
              editHost.focus();
            }
            return;
          }

          if (!editForm.checkValidity()) {
            editForm.classList.add('was-validated');
            return;
          }

          const formData = new FormData(editForm);
          const payload = {};
          formData.forEach((val, key) => { payload[key] = val; });
          payload.action = 'update';

          saveBtn.disabled = true;
          saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving changes…';

          try {
            const res = await window.apiFetch('appointments.php', payload, 'POST');
            if (res.success) {
              window.toast('Appointment updated successfully', 'Saved');
              const base = window.BASE_URL || '';
              setTimeout(() => {
                window.location.href = `${base}/pages/appointments/appointments-add.php?id=${encodeURIComponent(payload.ref)}&mode=view&updated=1`;
              }, 400);
            } else {
              window.toast(res.message || 'Error updating appointment', 'Error');
              saveBtn.disabled = false;
              saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Changes';
            }
          } catch (err) {
            window.toast(err.message, 'Error');
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Changes';
          }
        });
      }
    });
  </script>

<?php else: ?>
 
  <?php
    $actions = '<a href="' . page_url('appointments', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
    page_header(
        'Create New Appointment',
        'Pre-register an upcoming visitor, vendor, or contractor visit to generate instant gate pass.',
        $actions,
        [
            ['label' => 'Appointments', 'url' => page_url('appointments', 'list')],
            ['label' => 'New Appointment']
        ]
    );
  ?>

  <form method="POST" action="<?= page_url('appointments', 'add') ?>" class="needs-validation" novalidate id="newAppointmentForm">
    <input type="hidden" name="form_action" value="create">
    <?php if ($prefillVisitor): ?>
      <input type="hidden" name="visitor_id" value="<?= (int)$prefillVisitor['id'] ?>">
    <?php endif; ?>

    <!-- Watchlist Warning Alert Container -->
    <div id="watchlistAlert" class="alert <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'alert-danger border-danger' : (($watchlistMatch) ? 'alert-warning border-warning' : 'd-none') ?> align-items-start gap-3 mb-4 shadow-sm" role="alert">
      <i class="bi <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'bi-shield-fill-x text-danger' : 'bi-shield-exclamation text-warning' ?> fs-3 flex-shrink-0 mt-1" id="watchlistIcon"></i>
      <div class="flex-grow-1">
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-1">
          <strong class="<?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'text-danger' : 'text-dark' ?> fs-6" id="watchlistTitle">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>SECURITY WATCHLIST WARNING
          </strong>
          <span class="badge <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'bg-danger text-white' : 'bg-warning text-dark' ?> text-uppercase px-2 py-1" id="watchlistBadge">
            <?= e($watchlistMatch['action_to_take'] ?? 'Watchlist Alert') ?>
          </span>
        </div>
        <div class="text-dark small mb-1" id="watchlistMessage">
          <?php if ($watchlistMatch): ?>
            <strong><?= e($watchlistMatch['person_name']) ?></strong> is flagged on the Security Watchlist.<br>
            <?php if (!empty($watchlistMatch['reason'])): ?>
              <strong>Reason:</strong> <?= e($watchlistMatch['reason']) ?> · 
            <?php endif; ?>
            <strong>Action required:</strong> <span class="fw-bold"><?= e($watchlistMatch['action_to_take']) ?></span>
          <?php endif; ?>
        </div>
        <div class="small fw-semibold <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'text-danger' : 'text-muted' ?>" id="watchlistInstructions">
          <?php if ($watchlistMatch): ?>
            <?= (strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') 
                ? '⛔ Policy specifies DENY ENTRY. Appointment scheduling and site access are blocked for this individual.'
                : '⚠️ Policy specifies WARN ONLY. Please verify visitor photo ID upon arrival and notify the host.' ?>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="row g-4">
      <div class="col-lg-8">
        <!-- Visitor Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-person text-primary"></i>
            <span>1. Visitor Profile</span>
          </div>
          <div class="row g-3">
            <?php
              $isPrefill = !empty($prefillVisitor);
              $visCode = $isPrefill ? ($prefillVisitor['visitor_code'] ?: ('V-' . (1000 + (int)$prefillVisitor['id']))) : '';
              $prefillCat = $isPrefill ? ($prefillVisitor['category_name'] ?: 'Customer') : '';
            ?>
            <div class="col-md-6">
              <label class="form-label req">Full Name</label>
              <input type="text" class="form-control <?= $isPrefill ? 'bg-light' : '' ?>" name="visitor" 
                     placeholder="e.g. Rahul Sharma" 
                     value="<?= e($prefillVisitor['name'] ?? '') ?>" 
                     required <?= $isPrefill ? 'readonly' : 'autofocus' ?>>
              <div class="invalid-feedback">Please enter visitor's full name.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Company / Organization</label>
              <input type="text" class="form-control <?= $isPrefill ? 'bg-light' : '' ?>" name="company" 
                     placeholder="e.g. Tata Projects / Independent" 
                     value="<?= e($prefillVisitor['company'] ?? '') ?>" 
                     required <?= $isPrefill ? 'readonly' : '' ?>>
              <div class="invalid-feedback">Please specify organization.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Category</label>
              <select class="form-select <?= $isPrefill ? 'bg-light' : '' ?>" name="category" required <?= $isPrefill ? 'style="pointer-events: none;" tabindex="-1" aria-readonly="true"' : '' ?>>
                <?php 
                  $cats = ['Customer', 'Supplier', 'Vendor', 'Interview candidate', 'Contractor', 'Delivery person', 'Official', 'Personal guest'];
                  if ($isPrefill && !in_array($prefillCat, $cats, true) && $prefillCat !== '') {
                      $cats[] = $prefillCat;
                  }
                  foreach ($cats as $cat): 
                    $selected = $isPrefill ? (strcasecmp($prefillCat, $cat) === 0) : ($cat === 'Customer');
                ?>
                  <option value="<?= e($cat) ?>" <?= $selected ? 'selected' : '' ?>><?= e($cat) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label">Mobile Number</label>
              <input type="tel" class="form-control <?= $isPrefill ? 'bg-light' : '' ?>" name="phone" 
                     placeholder="e.g. 98220 12345" 
                     value="<?= e($prefillVisitor['phone'] ?? '') ?>" <?= $isPrefill ? 'readonly' : '' ?>>
            </div>
            <div class="col-md-4">
              <label class="form-label">Email Address</label>
              <input type="email" class="form-control <?= $isPrefill ? 'bg-light' : '' ?>" name="email" 
                     placeholder="visitor@company.com" 
                     value="<?= e($prefillVisitor['email'] ?? '') ?>" <?= $isPrefill ? 'readonly' : '' ?>>
            </div>
            <?php if ($isPrefill): ?>
              <div class="col-12 mt-1">
                <small class="text-muted"><i class="bi bi-info-circle me-1"></i>From visitor profile <?= e($visCode) ?>. Change it in Edit Profile.</small>
              </div>
            <?php endif; ?>
            <div class="col-md-4">
              <label class="form-label">Accompanying Persons</label>
              <div class="input-group">
                <span class="input-group-text bg-white"><i class="bi bi-people"></i></span>
                <input type="number" class="form-control" name="group" value="1" min="1" max="25">
              </div>
              <div class="form-text">Total number in party including primary visitor</div>
            </div>
          </div>
        </div>

        <!-- Schedule & Location Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-calendar2-week text-primary"></i>
            <span>2. Schedule &amp; Host Details</span>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label req">Host Employee</label>
              <select class="form-select" name="host" id="hostSelect" required>
                <option value="">Select Host Employee...</option>
                <?php foreach ($allHosts as $h): ?>
                  <?php if ($h['site_name'] === $currentSite): ?>
                    <option value="<?= (int)$h['id'] ?>" data-dept="<?= e($h['dept_name']) ?>" data-site="<?= e($h['site_name']) ?>">
                      <?= e($h['name']) ?><?= $h['dept_name'] ? ' (' . e($h['dept_name']) . ')' : '' ?>
                    </option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Please select a host employee.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Department</label>
              <select class="form-select" name="dept" id="deptSelect" required>
                <option value="">Select department...</option>
                <?php foreach ($allDepartments as $d): ?>
                  <?php if ($d['site_name'] === $currentSite): ?>
                    <option value="<?= e($d['dept_name']) ?>"><?= e($d['dept_name']) ?></option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Please select a department.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Site Location</label>
              <select class="form-select" name="site" id="siteSelect" required>
                <?php foreach ($allSitesList as $site): ?>
                  <option value="<?= e($site['site_name']) ?>" <?= $site['site_name'] === $currentSite ? 'selected' : '' ?> data-id="<?= (int)$site['id'] ?>">
                    <?= e($site['site_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div class="invalid-feedback">Please select the site location.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Arrival Date</label>
              <input type="date" class="form-control" name="date" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-md-4">
              <label class="form-label req">Arrival Time</label>
              <input type="time" class="form-control" name="time" value="11:30" required>
            </div>
            <div class="col-12">
              <label class="form-label req">Purpose of Visit</label>
              <input type="text" class="form-control" name="purpose" placeholder="e.g. Quarterly review meeting / Machinery audit" required>
            </div>
          </div>
        </div>

        <!-- Vehicle & Compliance Card -->
        <div class="detail-card">
          <div class="detail-section-title">
            <i class="bi bi-shield-check text-primary"></i>
            <span>3. Vehicle &amp; Security Notes</span>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Vehicle Registration Plate</label>
              <input type="text" class="form-control" name="vehicle" placeholder="e.g. MH12 AB 9988">
            </div>
            <div class="col-md-6">
              <label class="form-label">Vehicle Category</label>
              <select class="form-select" name="vehicle_type">
                <option value="">No vehicle (Pedestrian)</option>
                <option value="Car / Sedan">Car / Sedan</option>
                <option value="Two-Wheeler">Two-Wheeler</option>
                <option value="Commercial LCV">Commercial LCV</option>
                <option value="Truck">Heavy Vehicle / Truck</option>
              </select>
            </div>
            <div class="col-12">
              <label class="form-label">Special Instructions / Material Carried</label>
              <textarea class="form-control" name="notes" rows="2" placeholder="e.g. Carrying laptop, inspection kit, requires safety induction"></textarea>
            </div>
          </div>
        </div>
      </div>

      <!-- Right Column Summary & Actions -->
      <div class="col-lg-4">
        <div class="detail-card sticky-top" style="top: 80px;">
          <div class="detail-section-title">
            <i class="bi bi-send text-primary"></i>
            <span>Confirmation</span>
          </div>
          <p class="text-muted small mb-3">
            Creating an appointment pre-authorizes the visitor. The QR badge pass will be generated instantly and host notifications will be triggered.
          </p>

          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="sendInviteEmail" checked>
            <label class="form-check-label small text-dark" for="sendInviteEmail">
              Send QR pass invitation to visitor email
            </label>
          </div>

          <div class="form-check mb-4">
            <input class="form-check-input" type="checkbox" id="requireSafety" checked>
            <label class="form-check-label small text-dark" for="requireSafety">
              Require safety induction acknowledgement
            </label>
          </div>

          <?php if (can('appointments', 'create')): ?>
          <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold mb-2 shadow-sm" id="createAppointmentBtn" <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'disabled title="Blocked: Visitor is on security watchlist with Deny entry"' : '' ?>>
            <i class="bi bi-calendar2-check me-1"></i>Create Appointment
          </button>
          <?php endif; ?>
          <a href="<?= page_url('appointments', 'list') ?>" class="btn btn-outline-slate w-100 py-2">
            Cancel
          </a>
        </div>
      </div>
    </div>
  </form>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const newForm = document.getElementById('newAppointmentForm');
      const createBtn = document.getElementById('createAppointmentBtn');
      const hostSelect = document.getElementById('hostSelect');
      const deptSelect = document.getElementById('deptSelect') || (newForm ? newForm.querySelector('select[name="dept"]') : null);
      const siteSelect = document.getElementById('siteSelect');

      const allHostsData = <?= json_encode($allHosts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      const allDeptsData = <?= json_encode($allDepartments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      const allSitesData = <?= json_encode($allSitesList, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

      let isDenyWatchlist = <?= ($watchlistMatch && strtolower(trim((string)$watchlistMatch['action_to_take'])) === 'deny entry') ? 'true' : 'false' ?>;

      // Real-time watchlist check for non-prefilled entries
      const visInput = newForm ? newForm.querySelector('input[name="visitor"]') : null;
      const phoneInput = newForm ? newForm.querySelector('input[name="phone"]') : null;
      const isPrefill = <?= $isPrefill ? 'true' : 'false' ?>;

      if (!isPrefill && visInput && phoneInput) {
        let wlTimer = null;
        const triggerWlCheck = () => {
          clearTimeout(wlTimer);
          wlTimer = setTimeout(async () => {
            const name = visInput.value.trim();
            const phone = phoneInput.value.trim();
            if (!name && !phone) {
              hideWatchlistAlert();
              return;
            }
            try {
              const res = await window.apiFetch('walkin.php', { action: 'check_watchlist', name, phone });
              if (res && res.in_watchlist && res.data) {
                showWatchlistAlert(res.data);
              } else {
                hideWatchlistAlert();
              }
            } catch (err) {
              console.warn('Watchlist check error:', err);
            }
          }, 300);
        };

        visInput.addEventListener('input', triggerWlCheck);
        visInput.addEventListener('blur', triggerWlCheck);
        phoneInput.addEventListener('input', triggerWlCheck);
        phoneInput.addEventListener('blur', triggerWlCheck);
      }

      function showWatchlistAlert(data) {
        const isDeny = (data.action_to_take || '').toLowerCase() === 'deny entry';
        isDenyWatchlist = isDeny;

        const wlAlert = document.getElementById('watchlistAlert');
        const wlBadge = document.getElementById('watchlistBadge');
        const wlTitle = document.getElementById('watchlistTitle');
        const wlMsg = document.getElementById('watchlistMessage');
        const wlInst = document.getElementById('watchlistInstructions');
        const wlIcon = document.getElementById('watchlistIcon');

        if (wlAlert && wlBadge && wlMsg && wlInst) {
          wlAlert.className = `alert ${isDeny ? 'alert-danger border-danger' : 'alert-warning border-warning'} d-flex align-items-start gap-3 mb-4 shadow-sm`;
          if (wlIcon) wlIcon.className = `bi ${isDeny ? 'bi-shield-fill-x text-danger' : 'bi-shield-exclamation text-warning'} fs-3 flex-shrink-0 mt-1`;
          if (wlTitle) wlTitle.className = `${isDeny ? 'text-danger' : 'text-dark'} fs-6`;
          wlBadge.className = `badge ${isDeny ? 'bg-danger text-white' : 'bg-warning text-dark'} text-uppercase px-2 py-1`;
          wlBadge.textContent = data.action_to_take || 'Watchlist Alert';

          const esc = (s) => (s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
          wlMsg.innerHTML = `<strong>${esc(data.person_name)}</strong> is flagged on the Security Watchlist.<br>` +
            (data.reason ? `<strong>Reason:</strong> ${esc(data.reason)} · ` : '') +
            `<strong>Action required:</strong> <span class="fw-bold">${esc(data.action_to_take)}</span>`;

          wlInst.className = `small fw-semibold ${isDeny ? 'text-danger' : 'text-muted'}`;
          wlInst.textContent = isDeny 
            ? '⛔ Policy specifies DENY ENTRY. Appointment scheduling and site access are blocked for this individual.'
            : '⚠️ Policy specifies WARN ONLY. Please verify visitor photo ID upon arrival and notify the host.';

          wlAlert.classList.remove('d-none');
        }

        if (createBtn) {
          createBtn.disabled = isDeny;
        }
      }

      function hideWatchlistAlert() {
        isDenyWatchlist = false;
        const wlAlert = document.getElementById('watchlistAlert');
        if (wlAlert) {
          wlAlert.classList.add('d-none');
          wlAlert.classList.remove('d-flex');
        }
        if (createBtn) {
          createBtn.disabled = false;
        }
      }

      function reloadNewHostsAndDepts(selectedSiteName) {
        if (!selectedSiteName) return;
        const siteObj = allSitesData.find(s => s.site_name === selectedSiteName);
        const selectedSiteId = siteObj ? siteObj.id : null;

        // Reload Hosts
        if (hostSelect) {
          const currentVal = hostSelect.value;
          hostSelect.innerHTML = '<option value="">Select Host Employee...</option>';
          let stillMatches = false;

          allHostsData.forEach(h => {
            const matchesSite = (h.site_name === selectedSiteName) || (selectedSiteId && String(h.site_id) === String(selectedSiteId));
            if (matchesSite) {
              const opt = document.createElement('option');
              opt.value = h.id;
              opt.dataset.dept = h.dept_name || '';
              opt.dataset.site = h.site_name;
              opt.textContent = `${h.name}${h.dept_name ? ' (' + h.dept_name + ')' : ''}`;
              if (String(h.id) === String(currentVal)) {
                opt.selected = true;
                stillMatches = true;
              }
              hostSelect.appendChild(opt);
            }
          });

          if (!stillMatches) {
            hostSelect.value = '';
          }
        }

        // Reload Departments
        if (deptSelect) {
          const currentDeptVal = deptSelect.value;
          deptSelect.innerHTML = '<option value="">Select department...</option>';
          let deptStillMatches = false;

          allDeptsData.forEach(d => {
            const matchesSite = (d.site_name === selectedSiteName) || (selectedSiteId && String(d.site_id) === String(selectedSiteId));
            if (matchesSite) {
              const opt = document.createElement('option');
              opt.value = d.dept_name;
              opt.textContent = d.dept_name;
              if (d.dept_name === currentDeptVal) {
                opt.selected = true;
                deptStillMatches = true;
              }
              deptSelect.appendChild(opt);
            }
          });

          if (!deptStillMatches) {
            deptSelect.value = '';
          }
        }
      }

      if (siteSelect) {
        siteSelect.addEventListener('change', () => {
          reloadNewHostsAndDepts(siteSelect.value);
        });
      }

      if (hostSelect && deptSelect) {
        hostSelect.addEventListener('change', () => {
          const opt = hostSelect.selectedOptions[0];
          const dept = (opt && opt.dataset.dept) ? opt.dataset.dept.trim() : '';
          if (dept) {
            let found = false;
            for (let option of deptSelect.options) {
              if (option.value.toLowerCase() === dept.toLowerCase()) {
                deptSelect.value = option.value;
                found = true;
                break;
              }
            }
            if (!found) {
              const newOpt = document.createElement('option');
              newOpt.value = dept;
              newOpt.textContent = dept;
              newOpt.selected = true;
              deptSelect.appendChild(newOpt);
            }
          } else {
            deptSelect.value = '';
          }
        });
      }

      if (newForm && createBtn) {
        newForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          if (isDenyWatchlist) {
            window.toast('Appointment creation blocked: Visitor is on the security watchlist with "Deny entry".', 'Blocked');
            return;
          }
          if (!newForm.checkValidity()) {
            newForm.classList.add('was-validated');
            return;
          }

          const formData = new FormData(newForm);
          const payload = {};
          formData.forEach((val, key) => { payload[key] = val; });
          payload.action = 'create';

          createBtn.disabled = true;
          createBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Creating appointment…';

          try {
            const res = await window.apiFetch('appointments.php', payload, 'POST');
            if (res.success && res.data && res.data.ref) {
              window.toast(res.message || 'Appointment scheduled successfully', 'Created');
              const base = window.BASE_URL || '';
              setTimeout(() => {
                window.location.href = `${base}/pages/appointments/appointments-add.php?id=${encodeURIComponent(res.data.ref)}&mode=view&created=1`;
              }, 400);
            } else {
              window.toast(res.message || 'Error creating appointment', 'Error');
              createBtn.disabled = false;
              createBtn.innerHTML = '<i class="bi bi-calendar2-check me-1"></i>Create Appointment';
            }
          } catch (err) {
            window.toast(err.message, 'Error');
            createBtn.disabled = false;
            createBtn.innerHTML = '<i class="bi bi-calendar2-check me-1"></i>Create Appointment';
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

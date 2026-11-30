<?php
require_once __DIR__ . '/../../includes/helpers.php';
$id = trim($_GET['id'] ?? ($_GET['ref'] ?? ''));
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');
$modTitle = 'Gate Passes & Badges';

$isBlocked = false;
$blockReason = '';
$passRecord = null;
$canReissue = false;

if ($id) {
    try {
        $db = get_db();
        // Check if $id is a pass number or an appointment reference
        $stmtPass = $db->prepare("SELECT 
                                    p.*,
                                    a.appointment_ref,
                                    a.status AS apt_status,
                                    a.purpose,
                                    a.destination,
                                    a.scheduled_date,
                                    a.start_time,
                                    v.name AS visitor_name,
                                    v.company AS visitor_company,
                                    u_host.name AS host_name,
                                    s.site_name
                                  FROM gate_passes p
                                  LEFT JOIN appointments a ON p.appointment_id = a.id
                                  LEFT JOIN visitors v ON p.visitor_id = v.id
                                  LEFT JOIN users u_host ON p.host_user_id = u_host.id
                                  LEFT JOIN sites s ON p.site_id = s.id
                                  WHERE p.pass_number = ? OR a.appointment_ref = ? OR p.id = ?
                                  LIMIT 1");
        $stmtPass->execute([$id, $id, is_numeric($id) ? (int)$id : 0]);
        $passRecord = $stmtPass->fetch(PDO::FETCH_ASSOC);

        if ($passRecord) {
            $role = (string)($currentUser['role'] ?? '');
            if (!empty($passRecord['appointment_id']) && $passRecord['status'] === 'Used' && ($passRecord['apt_status'] ?? '') === 'Checked out' && ($passRecord['scheduled_date'] ?? '') === date('Y-m-d') && in_array($role, ['receptionist', 'org_admin', 'super_admin'], true) && can('passes', 'create')) {
                $stmtInside = $db->prepare("SELECT 1 FROM gate_logs WHERE pass_id IN (SELECT id FROM gate_passes WHERE appointment_id=?) AND occupancy_status='Inside' LIMIT 1");
                $stmtInside->execute([(int)$passRecord['appointment_id']]);
                $stmtReissues = $db->prepare('SELECT COUNT(*) FROM gate_passes WHERE appointment_id=? AND reissue_of_pass_id IS NOT NULL');
                $stmtReissues->execute([(int)$passRecord['appointment_id']]);
                $stmtActive = $db->prepare("SELECT 1 FROM gate_passes WHERE appointment_id=? AND status='Active' LIMIT 1");
                $stmtActive->execute([(int)$passRecord['appointment_id']]);
                $canReissue = !$stmtInside->fetchColumn() && !$stmtActive->fetchColumn() && (int)$stmtReissues->fetchColumn() < MAX_PASS_REISSUES;
            }
            if (!empty($passRecord['apt_status']) && !in_array($passRecord['apt_status'], ['Approved', 'Checked in', 'Checked out', 'Completed'], true)) {
                $isBlocked = true;
                $blockReason = "Visit status is '{$passRecord['apt_status']}'. No pass can exist for a visit that is not Approved.";
            }
        } else {
            // Check if $id is an appointment without a pass
            $stmtApt = $db->prepare("SELECT a.*, v.name AS visitor_name, v.company AS visitor_company, u.name AS host_name, s.site_name
                                     FROM appointments a
                                     JOIN visitors v ON a.visitor_id = v.id
                                     LEFT JOIN users u ON a.host_user_id = u.id
                                     JOIN sites s ON a.site_id = s.id
                                     WHERE a.appointment_ref = ? OR a.id = ? LIMIT 1");
            $stmtApt->execute([$id, is_numeric($id) ? (int)$id : 0]);
            $aptRecord = $stmtApt->fetch(PDO::FETCH_ASSOC);

            if ($aptRecord) {
                if (!in_array($aptRecord['status'], ['Approved', 'Checked in', 'Checked out', 'Completed'], true)) {
                    $isBlocked = true;
                    if ($aptRecord['status'] === 'Rejected') {
                        $stmtR = $db->prepare("SELECT reason FROM audit_logs WHERE record_ref = ? AND action = 'Rejected' ORDER BY id DESC LIMIT 1");
                        $stmtR->execute([$aptRecord['appointment_ref']]);
                        $rReason = $stmtR->fetchColumn();
                        $blockReason = "Visit {$aptRecord['appointment_ref']} was Rejected by the approver" . ($rReason ? ": {$rReason}" : ".");
                    } else {
                        $blockReason = "Visit {$aptRecord['appointment_ref']} is currently '{$aptRecord['status']}'. Passes can only exist for Approved visits.";
                    }
                }
            }
        }
    } catch (Exception $e) {}
}

$pageTitle = ($mode === 'view') ? "$modTitle Details" : (($mode === 'edit') ? "Edit $modTitle" : "New $modTitle");
$activeNav = 'passes';

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$actions = '<a href="' . page_url('passes', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
page_header($pageTitle, "Manage and record $modTitle transactions.", $actions, [
    ['label' => $modTitle, 'url' => page_url('passes', 'list')],
    ['label' => ($mode === 'view' ? 'View Details' : ($mode === 'edit' ? 'Edit' : 'Create New'))]
]);

$passRef = $passRecord['pass_number'] ?? ($id ?: 'GP-' . date('y') . '-00001');
$siteVal = $passRecord['site_name'] ?? $currentSite;
$descVal = $passRecord ? "Gate pass for {$passRecord['visitor_name']} ({$passRecord['visitor_company']}) – {$passRecord['purpose']}" : '';
$officerVal = $passRecord['host_name'] ?? ($currentUser['name'] ?? 'Officer');
$statusVal = $passRecord['status'] ?? 'Active';
$notesVal = $passRecord ? "Valid: " . format_datetime($passRecord['issued_at']) . " to " . format_datetime($passRecord['valid_until']) . " · QR: {$passRecord['qr_payload']} · Reprints: {$passRecord['badge_printed']}" : '';
?>

<?php if ($isBlocked): ?>
  <div class="alert alert-danger d-flex align-items-center gap-3 mb-4 shadow-sm" role="alert">
    <i class="bi bi-x-octagon-fill fs-3 text-danger flex-shrink-0"></i>
    <div>
      <h5 class="alert-heading mb-1 fw-bold">Pass Issuance Denied</h5>
      <p class="mb-0"><strong>Rule violation:</strong> No pass can exist for a visit that is not Approved.</p>
      <?php if ($blockReason): ?>
        <small class="text-danger-emphasis d-block mt-1"><?= e($blockReason) ?></small>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="detail-card">
      <div class="detail-section-title">
        <i class="bi bi-file-earmark-text text-primary"></i>
        <span><?= e($modTitle) ?> Information</span>
        <?php if ($id): ?>
          <span class="ms-auto ref-pill"><?= e($passRef) ?></span>
        <?php endif; ?>
      </div>
      
      <form method="POST" action="<?= page_url('passes', 'list') ?>" class="needs-validation" novalidate data-toast="Record saved successfully">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req">Reference / Identifier</label>
            <input type="text" class="form-control mono" name="ref" value="<?= e($passRef) ?>" <?= $mode === 'view' ? 'readonly' : 'required' ?>>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Site Location</label>
            <select class="form-select" <?= $mode === 'view' ? 'disabled' : 'required' ?>>
              <?php foreach ($SITES as $s): ?>
                <option <?= $s === $siteVal ? 'selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label req">Description / Subject</label>
            <input type="text" class="form-control" name="description" value="<?= e($descVal) ?>" placeholder="Enter record details..." <?= $mode === 'view' ? 'readonly' : 'required' ?>>
          </div>
          <div class="col-md-6">
            <label class="form-label">Responsible Person / Officer</label>
            <input type="text" class="form-control" name="officer" value="<?= e($officerVal) ?>" <?= $mode === 'view' ? 'readonly' : '' ?>>
          </div>
          <div class="col-md-6">
            <label class="form-label">Status</label>
            <select class="form-select" <?= $mode === 'view' ? 'disabled' : '' ?>>
              <?php foreach (['Active', 'Used', 'Expired', 'Cancelled', 'Revoked'] as $st): ?>
                <option value="<?= e($st) ?>" <?= $st === $statusVal ? 'selected' : '' ?>><?= e($st) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label">Notes &amp; Observations</label>
            <textarea class="form-control" rows="3" <?= $mode === 'view' ? 'readonly' : '' ?> placeholder="Security observations or compliance checklist..."><?= e($notesVal) ?></textarea>
          </div>
          
          <div class="col-12 mt-4 pt-2 border-top d-flex gap-2">
            <?php if ($mode === 'view'): ?>
              <?php if (can('passes', 'edit') && !$isBlocked): ?>
                <a href="<?= page_url('passes', 'add') ?>?id=<?= urlencode($id) ?>&mode=edit" class="btn btn-primary px-4"><i class="bi bi-pencil me-1"></i>Edit Record</a>
              <?php endif; ?>
              <?php if ($canReissue): ?>
                <button type="button" class="btn btn-outline-primary px-4" id="reissuePassBtn" data-appointment-id="<?= (int)$passRecord['appointment_id'] ?>"><i class="bi bi-arrow-repeat me-1"></i>Re-issue pass</button>
              <?php endif; ?>
              <a href="<?= page_url('passes', 'list') ?>" class="btn btn-outline-slate">Close</a>
            <?php else: ?>
              <?php 
                $canSubmit = ($mode === 'edit') ? can('passes', 'edit') : can('passes', 'create');
                if (!$isBlocked && $canSubmit): 
              ?>
                <button type="submit" class="btn btn-primary px-4"><?= $mode === 'edit' ? 'Save Changes' : 'Create Record' ?></button>
              <?php endif; ?>
              <a href="<?= page_url('passes', 'list') ?>" class="btn btn-outline-slate">Cancel</a>
            <?php endif; ?>
          </div>
        </div>
      </form>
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
    </div>
  </div>
</div>

<?php if ($canReissue): ?>
<script>
document.getElementById('reissuePassBtn')?.addEventListener('click', async () => {
  const reason = await window.promptModal({ title: 'Re-issue pass', text: 'Enter why this visitor needs a new pass.', inputValue: 'Visitor returning after lunch', inputPlaceholder: 'Reason required', confirmButtonText: 'Re-issue pass', inputValidator: value => (!value || !value.trim()) ? 'Reason is required.' : undefined });
  if (reason === null) return;
  const button = document.getElementById('reissuePassBtn');
  button.disabled = true;
  try {
    const res = await window.apiFetch('passes.php', { action: 'reissue', appointment_id: button.dataset.appointmentId, reason }, 'POST');
    if (res.success) { window.toast(res.message || 'Pass re-issued', 'Pass re-issued'); window.location.href = <?= json_encode(page_url('passes', 'add')) ?> + '?id=' + encodeURIComponent(res.data.pass_number) + '&mode=view'; }
    else { window.toast(res.message || 'Could not re-issue pass', 'Action blocked'); button.disabled = false; }
  } catch (error) { window.toast(error.message || 'Could not re-issue pass', 'Error'); button.disabled = false; }
});
</script>
<?php endif; ?>

<?php
require_once __DIR__ . '/../../includes/footer.php';
require_once __DIR__ . '/../../includes/footerscript.php';
?>

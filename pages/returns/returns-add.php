<?php
require_once __DIR__ . '/../../includes/helpers.php';
$id = trim($_GET['id'] ?? '');
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');
$modTitle = 'Returnable Items';
$pageTitle = ($mode === 'view') ? "$modTitle Details" : (($mode === 'edit') ? "Edit $modTitle" : "New $modTitle");
$activeNav = 'returns';

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$actions = '<a href="' . page_url('returns', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
page_header($pageTitle, "Manage and record $modTitle transactions.", $actions, [
    ['label' => $modTitle, 'url' => page_url('returns', 'list')],
    ['label' => ($mode === 'view' ? 'View Details' : ($mode === 'edit' ? 'Edit' : 'Create New'))]
]);
?>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="detail-card">
      <div class="detail-section-title">
        <i class="bi bi-file-earmark-text text-primary"></i>
        <span><?= e($modTitle) ?> Information</span>
        <?php if ($id): ?>
          <span class="ms-auto ref-pill"><?= e($id) ?></span>
        <?php endif; ?>
      </div>
      <?php if (!$id): ?><div class="alert alert-info small">Return records are created when material is released from an outward pass. Open an existing return from the returns list to view its reconciliation details.</div><?php endif; ?>
      
      <form id="returnDetailForm" class="needs-validation" novalidate>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req">Reference / Identifier</label>
            <input type="text" class="form-control" id="returnRef" value="<?= e($id) ?>" readonly>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Site Location</label>
            <select class="form-select" id="returnSite" disabled>
              <?php foreach ($SITES as $s): ?>
                <option <?= $s === $currentSite ? 'selected' : '' ?>><?= e($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label req">Description / Subject</label>
            <input type="text" class="form-control" id="returnItem" readonly>
          </div>
          <div class="col-md-6">
            <label class="form-label">Responsible Person / Officer</label>
            <input type="text" class="form-control" id="returnOwner" readonly>
          </div>
          <div class="col-md-6">
            <label class="form-label">Status</label>
            <input type="text" class="form-control" id="returnState" readonly>
          </div>
          <div class="col-12">
            <label class="form-label">Notes &amp; Observations</label>
            <textarea class="form-control" id="returnRemarks" rows="3" readonly></textarea>
          </div>
          <div class="col-md-6"><label class="form-label">Pass code</label><input type="text" class="form-control" id="returnPass" readonly></div>
          <div class="col-md-6"><label class="form-label">Due date</label><input type="text" class="form-control" id="returnDue" readonly></div>
          <div class="col-md-4"><label class="form-label">Issued quantity</label><input type="text" class="form-control" id="returnIssued" readonly></div>
          <div class="col-md-4"><label class="form-label">Returned quantity</label><input type="text" class="form-control" id="returnReturned" readonly></div>
          <div class="col-md-4"><label class="form-label">Outstanding</label><input type="text" class="form-control" id="returnOutstanding" readonly></div>
          
          <div class="col-12 mt-4 pt-2 border-top d-flex gap-2">
            <a href="<?= page_url('returns', 'list') ?>" class="btn btn-outline-slate">Back to returns</a>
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

<?php
require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', async () => {
  const id = <?= json_encode($id) ?>;
  const apiUrl = <?= json_encode(url('api/index.php')) ?>;
  if (!id) return;
  try {
    const response = await fetch(apiUrl, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ resource: 'returns', action: 'get', id: Number(id) }) });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(result.message || 'Could not load return record.');
    const row = result.data.return;
    document.getElementById('returnRef').value = row.id;
    document.getElementById('returnSite').value = row.site_name || <?= json_encode($currentSite) ?>;
    document.getElementById('returnItem').value = row.item_name;
    document.getElementById('returnOwner').value = row.owner;
    document.getElementById('returnState').value = row.state;
    document.getElementById('returnRemarks').value = row.remarks || '';
    document.getElementById('returnPass').value = row.pass_code;
    document.getElementById('returnDue').value = row.due_display;
    document.getElementById('returnIssued').value = `${row.issued_qty} ${row.unit}`;
    document.getElementById('returnReturned').value = `${row.returned_qty} ${row.unit}`;
    document.getElementById('returnOutstanding').value = `${row.outstanding_qty} ${row.unit}`;
  } catch (error) { if (window.toast) window.toast(error.message, 'error'); else alert(error.message); }
});
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php';
?>

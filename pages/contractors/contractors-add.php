<?php
/**
 * Contractor & Temporary Workforce - Detail / Edit Page
 * Handles both Company details (?type=company&id=X) and Worker details (?type=worker&id=X)
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/contractor_helper.php';

$activeNav = 'contractors';

if (!can_see($activeNav)) {
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';
    echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-shield-x fs-2 text-danger mb-2"></i><h2 class="h5">Access Denied</h2><p class="mb-0">You do not have permission to view this page.</p></div>';
    require_once __DIR__ . '/../../includes/footer.php';
    require_once __DIR__ . '/../../includes/footerscript.php';
    exit;
}

$db = get_db();
contractor_ensure_schema($db);

$currentUser = get_current_user_info();
$currentRole = $_SESSION['role'] ?? ($currentUser['role'] ?? 'super_admin');
$canEdit = can('contractors', 'edit') || can('contractors', 'create');
$canApprove = can('contractors', 'approve');

$type = trim($_GET['type'] ?? 'company');
$id = (int)($_GET['id'] ?? 0);
$mode = trim($_GET['mode'] ?? 'view'); // 'view' or 'edit'

// =============================================================================
// A. COMPANY DETAIL / EDIT VIEW
// =============================================================================
if ($type === 'company'):
    $stmt = $db->prepare("SELECT * FROM contractors WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $company = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$company) {
        require_once __DIR__ . '/../../includes/headerscript.php';
        require_once __DIR__ . '/../../includes/header.php';
        echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-exclamation-triangle fs-2 text-warning mb-2"></i><h2 class="h5">Company Not Found</h2><p class="mb-3">The requested contractor company does not exist.</p><a href="' . page_url('contractors', 'list') . '" class="btn btn-outline-slate">Back to list</a></div>';
        require_once __DIR__ . '/../../includes/footer.php';
        require_once __DIR__ . '/../../includes/footerscript.php';
        exit;
    }

    // Work orders
    $stmtWo = $db->prepare("SELECT wo.*, s.site_name, d.dept_name,
        (SELECT COUNT(*) FROM contractor_workers WHERE work_order_id = wo.id) AS workers_count
        FROM contractor_work_orders wo
        JOIN sites s ON wo.site_id = s.id
        LEFT JOIN departments d ON wo.dept_id = d.id
        WHERE wo.contractor_id = ?
        ORDER BY wo.valid_to DESC, wo.id DESC");
    $stmtWo->execute([$id]);
    $workOrders = $stmtWo->fetchAll(PDO::FETCH_ASSOC);

    // Documents
    $stmtDocs = $db->prepare("SELECT d.*, u.name AS uploader_name
        FROM contractor_documents d
        LEFT JOIN users u ON d.uploaded_by = u.id
        WHERE d.contractor_id = ?
        ORDER BY d.created_at DESC");
    $stmtDocs->execute([$id]);
    $documents = $stmtDocs->fetchAll(PDO::FETCH_ASSOC);

    // Workers
    $stmtWorkers = $db->prepare("SELECT w.*, wo.work_order_no,
        (SELECT card_no FROM contractor_worker_cards WHERE worker_id = w.id AND status = 'Active' LIMIT 1) AS active_card_no
        FROM contractor_workers w
        LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
        WHERE w.contractor_id = ?
        ORDER BY w.worker_name ASC");
    $stmtWorkers->execute([$id]);
    $workers = $stmtWorkers->fetchAll(PDO::FETCH_ASSOC);

    $pageTitle = ($mode === 'edit') ? "Edit {$company['company_name']}" : "{$company['company_name']}";
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';

    $actions = '<div class="d-flex align-items-center gap-2">';
    if ($mode === 'view' && $canEdit) {
        $actions .= '<a href="contractors-add.php?type=company&id=' . $id . '&mode=edit" class="btn btn-sm btn-outline-slate"><i class="bi bi-pencil me-1"></i>Edit details</a>';
    } elseif ($mode === 'edit') {
        $actions .= '<a href="contractors-add.php?type=company&id=' . $id . '&mode=view" class="btn btn-sm btn-outline-slate"><i class="bi bi-eye me-1"></i>View details</a>';
    }
    if ($canEdit) {
        $actions .= '<button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addWoModal"><i class="bi bi-plus-lg me-1"></i>Add work order</button>';
        $actions .= '<button type="button" class="btn btn-sm btn-outline-ink" data-bs-toggle="modal" data-bs-target="#uploadDocModal"><i class="bi bi-upload me-1"></i>Upload document</button>';
    }
    $actions .= '<a href="' . page_url('contractors', 'list') . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back</a>';
    $actions .= '</div>';

    page_header($pageTitle, "Contractor company profile, authorized work orders, compliance documents and workforce.", $actions, [
        ['label' => 'Contractors', 'url' => page_url('contractors', 'list')],
        ['label' => $company['company_name']]
    ]);
?>

<div class="row g-4">
  <!-- Left column: Company info & Work orders -->
  <div class="col-lg-7">
    <!-- Company Information -->
    <div class="detail-card mb-4">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-building text-primary me-2"></i>
          <span>Company Profile</span>
        </div>
        <span class="badge <?= $company['status'] === 'Active' ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
          <?= e($company['status']) ?>
        </span>
      </div>

      <?php if ($mode === 'edit'): ?>
      <form id="editCompanyForm" class="mt-3">
        <input type="hidden" name="action" value="save_company">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label req">Company Name</label>
            <input class="form-control" name="company_name" value="<?= e($company['company_name']) ?>" required>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Representative Name</label>
            <input class="form-control" name="representative_name" value="<?= e($company['representative_name']) ?>" required>
          </div>
          <div class="col-md-6">
            <label class="form-label req">Phone Number</label>
            <input class="form-control" name="phone" value="<?= e($company['phone']) ?>" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Email Address</label>
            <input type="email" class="form-control" name="email" value="<?= e($company['email']) ?>">
          </div>
          <div class="col-12">
            <label class="form-label">Office Address</label>
            <textarea class="form-control" name="address" rows="2"><?= e($company['address']) ?></textarea>
          </div>
          <div class="col-12 text-end">
            <a href="contractors-add.php?type=company&id=<?= $id ?>&mode=view" class="btn btn-outline-slate me-2">Cancel</a>
            <button type="submit" class="btn btn-primary">Save Changes</button>
          </div>
        </div>
      </form>
      <?php else: ?>
      <div class="row g-3 mt-1 small">
        <div class="col-md-6">
          <span class="text-secondary d-block">Authorized Representative</span>
          <strong class="text-dark fs-6"><?= e($company['representative_name']) ?></strong>
        </div>
        <div class="col-md-6">
          <span class="text-secondary d-block">Registered Phone</span>
          <strong class="text-dark fs-6 mono"><?= e($company['phone'] ?: '—') ?></strong>
        </div>
        <div class="col-md-6">
          <span class="text-secondary d-block">Email Address</span>
          <strong class="text-dark"><?= e($company['email'] ?: '—') ?></strong>
        </div>
        <div class="col-md-6">
          <span class="text-secondary d-block">Total Registered Workers</span>
          <strong class="text-dark fs-6"><?= count($workers) ?> workers</strong>
        </div>
        <div class="col-12">
          <span class="text-secondary d-block">Registered Address</span>
          <span class="text-dark"><?= nl2br(e($company['address'] ?: '—')) ?></span>
        </div>
        <?php if ($company['status'] === 'Suspended'): ?>
        <div class="col-12">
          <div class="alert alert-danger mb-0 small">
            <strong>Suspended:</strong> <?= e($company['suspended_reason'] ?: 'By administrator') ?>
            <?php if (!empty($company['suspended_at'])): ?>
              <span class="ms-2 text-muted">(<?= date('d M Y, H:i', strtotime($company['suspended_at'])) ?>)</span>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Work Orders -->
    <div class="detail-card mb-4">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-briefcase text-primary me-2"></i>
          <span>Work Orders &amp; Project Authorizations</span>
        </div>
        <span class="badge bg-light text-dark border"><?= count($workOrders) ?></span>
      </div>

      <?php if (empty($workOrders)): ?>
        <div class="text-center py-4 text-muted small">No work orders on file. Add one to begin registering workers.</div>
      <?php else: ?>
        <div class="table-responsive mt-3">
          <table class="table table-sm align-middle mb-0">
            <thead>
              <tr class="small text-secondary">
                <th>Order No</th>
                <th>Project &amp; Site</th>
                <th>Validity</th>
                <th>Workers</th>
                <th>Status</th>
                <th class="text-end">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($workOrders as $wo): 
                $woBadge = match ($wo['status']) {
                  'Authorised'            => 'bg-success-subtle text-success border border-success-subtle',
                  'Pending authorisation' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                  'Rejected'              => 'bg-danger-subtle text-danger border border-danger-subtle',
                  'Suspended'             => 'bg-danger-subtle text-danger border border-danger-subtle',
                  'Closed'                => 'bg-secondary-subtle text-secondary',
                  default                 => 'bg-light text-dark border'
                };
              ?>
              <tr>
                <td><strong class="mono text-dark"><?= e($wo['work_order_no']) ?></strong></td>
                <td>
                  <div><?= e($wo['project_name']) ?></div>
                  <div class="small text-muted"><?= e($wo['site_name']) ?><?= $wo['dept_name'] ? ' · ' . e($wo['dept_name']) : '' ?></div>
                </td>
                <td class="small">
                  <?= date('d M Y', strtotime($wo['valid_from'])) ?> — <?= date('d M Y', strtotime($wo['valid_to'])) ?>
                </td>
                <td><span class="badge bg-light text-dark border"><?= (int)$wo['workers_count'] ?></span></td>
                <td><span class="badge <?= $woBadge ?>"><?= e($wo['status']) ?></span></td>
                <td class="text-end text-nowrap">
                  <?php if (in_array($wo['status'], ['Draft', 'Rejected'], true) && $canEdit): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2 btn-req-auth" data-wo-id="<?= $wo['id'] ?>" title="Submit for Department &amp; EHS authorization">
                      <i class="bi bi-send me-1"></i>Request Auth
                    </button>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>

    <!-- Company Compliance Documents -->
    <div class="detail-card">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-file-earmark-check text-primary me-2"></i>
          <span>Compliance &amp; Insurance Documents</span>
        </div>
        <span class="badge bg-light text-dark border"><?= count($documents) ?></span>
      </div>

      <?php if (empty($documents)): ?>
        <div class="text-center py-4 text-muted small">No compliance documents uploaded yet.</div>
      <?php else: ?>
        <div class="table-responsive mt-3">
          <table class="table table-sm align-middle mb-0">
            <thead>
              <tr class="small text-secondary">
                <th>Type</th>
                <th>File</th>
                <th>Valid Until</th>
                <th>Status</th>
                <th>Uploaded By</th>
                <th class="text-end">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($documents as $doc): 
                $st = compute_contractor_doc_status($doc['valid_until']);
                $badgeCls = match ($st['status']) {
                  'Valid'   => 'bg-success-subtle text-success border border-success-subtle',
                  'Expired' => 'bg-danger-subtle text-danger border border-danger-subtle',
                  default   => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle'
                };
              ?>
              <tr>
                <td><strong><?= e($doc['doc_type']) ?></strong></td>
                <td>
                  <a href="<?= e(url(ltrim($doc['file_url'], '/'))) ?>" target="_blank" class="text-decoration-none">
                    <i class="bi bi-file-earmark-pdf me-1"></i>View file
                  </a>
                </td>
                <td class="small"><?= !empty($doc['valid_until']) ? date('d M Y', strtotime($doc['valid_until'])) : '—' ?></td>
                <td><span class="badge <?= $badgeCls ?>"><?= e($st['badge']) ?></span></td>
                <td class="small text-muted"><?= e($doc['uploader_name'] ?: 'System') ?></td>
                <td class="text-end">
                  <?php if ($canEdit): ?>
                    <button type="button" class="btn btn-sm btn-link text-danger p-0 btn-del-doc" data-doc-id="<?= $doc['id'] ?>" title="Delete document">
                      <i class="bi bi-trash"></i>
                    </button>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Right column: Registered Workers list -->
  <div class="col-lg-5">
    <div class="detail-card">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-people text-primary me-2"></i>
          <span>Registered Workers</span>
        </div>
        <span class="badge bg-light text-dark border"><?= count($workers) ?></span>
      </div>

      <?php if (empty($workers)): ?>
        <div class="text-center py-4 text-muted small">No workers registered under this contractor.</div>
      <?php else: ?>
        <div class="list-group list-group-flush mt-2">
          <?php foreach ($workers as $w): 
            $isBlocked = ($w['status'] === 'Blocked');
            $statusBadge = $w['status'] === 'Inside' 
              ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside</span>' 
              : ($isBlocked ? '<span class="badge bg-danger-subtle text-danger border border-danger-subtle">Blocked</span>' : '<span class="badge bg-light text-secondary border">Outside</span>');
            $photo = !empty($w['photo_url']) && file_exists(__DIR__ . '/../../' . ltrim($w['photo_url'], '/'))
              ? '<img src="' . url(ltrim($w['photo_url'], '/')) . '" class="rounded-circle border" style="width:36px;height:36px;object-fit:cover;">'
              : '<div class="rounded-circle bg-light border d-flex align-items-center justify-content-center text-secondary fw-bold" style="width:36px;height:36px;">' . strtoupper(substr($w['worker_name'], 0, 1)) . '</div>';
          ?>
          <div class="list-group-item px-0 py-3 <?= $isBlocked ? 'bg-danger-subtle rounded px-2' : '' ?>">
            <div class="d-flex align-items-center justify-content-between">
              <div class="d-flex align-items-center gap-3">
                <?= $photo ?>
                <div>
                  <a href="contractors-add.php?type=worker&id=<?= $w['id'] ?>&mode=view" class="fw-bold text-dark text-decoration-none">
                    <?= e($w['worker_name']) ?>
                  </a>
                  <div class="small text-muted"><?= e($w['trade']) ?><?= $w['work_order_no'] ? ' · <span class="mono">' . e($w['work_order_no']) . '</span>' : '' ?></div>
                  <?php if (!empty($w['active_card_no'])): ?>
                    <span class="badge bg-success-subtle text-success border border-success-subtle small mt-1 mono">
                      <i class="bi bi-qr-code me-1"></i><?= e($w['active_card_no']) ?>
                    </span>
                  <?php else: ?>
                    <span class="badge bg-light text-muted border small mt-1">No Active Card</span>
                  <?php endif; ?>
                </div>
              </div>
              <div class="text-end">
                <?= $statusBadge ?>
                <div class="mt-2">
                  <a href="contractors-add.php?type=worker&id=<?= $w['id'] ?>&mode=view" class="btn btn-sm btn-outline-slate py-0 px-2" title="Worker file">
                    <i class="bi bi-arrow-right"></i>
                  </a>
                </div>
              </div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Modal: Add Work Order -->
<div class="modal fade" id="addWoModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content needs-validation" id="addWoForm" novalidate>
      <input type="hidden" name="contractor_id" value="<?= $id ?>">
      <div class="modal-header">
        <h5 class="modal-title h6 fw-semibold">Add Work Order</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body row g-3">
        <div class="col-md-6">
          <label class="form-label req">Work Order No</label>
          <input class="form-control mono" name="work_order_no" required placeholder="e.g. WO-2026-088">
        </div>
        <div class="col-md-6">
          <label class="form-label req">Project Name</label>
          <input class="form-control" name="project_name" required placeholder="Project / Contract title">
        </div>
        <div class="col-md-6">
          <label class="form-label req">Site</label>
          <select class="form-select" name="site_id" required>
            <?php
            $sites = $db->query("SELECT id, site_name FROM sites WHERE is_active = 1 ORDER BY site_name")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($sites as $s) echo "<option value='{$s['id']}'>" . e($s['site_name']) . "</option>";
            ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label">Department</label>
          <select class="form-select" name="dept_id">
            <option value="">— Optional —</option>
            <?php
            $depts = $db->query("SELECT id, dept_name FROM departments WHERE is_active = 1 ORDER BY dept_name")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($depts as $d) echo "<option value='{$d['id']}'>" . e($d['dept_name']) . "</option>";
            ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label req">Valid From</label>
          <input type="date" class="form-control" name="valid_from" required value="<?= date('Y-m-d') ?>">
        </div>
        <div class="col-md-6">
          <label class="form-label req">Valid To</label>
          <input type="date" class="form-control" name="valid_to" required value="<?= date('Y-m-d', strtotime('+6 months')) ?>">
        </div>
        <div class="col-12">
          <label class="form-label">Shift</label>
          <input class="form-control" name="shift" placeholder="General / Shift A / Night">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="btnSaveWo">Save Work Order</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal: Upload Document -->
<div class="modal fade" id="uploadDocModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content needs-validation" id="uploadDocForm" novalidate>
      <input type="hidden" name="contractor_id" value="<?= $id ?>">
      <div class="modal-header">
        <h5 class="modal-title h6 fw-semibold">Upload Compliance Document</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body row g-3">
        <div class="col-md-6">
          <label class="form-label req">Document Type</label>
          <select class="form-select" name="doc_type" required>
            <option value="Insurance">Insurance Policy</option>
            <option value="Licence">Contractor Licence / Labour Licence</option>
            <option value="Work order">Work Order Copy</option>
            <option value="Other">Other Document</option>
          </select>
        </div>
        <div class="col-md-6">
          <label class="form-label">Valid Until</label>
          <input type="date" class="form-control" name="valid_until">
        </div>
        <div class="col-12">
          <label class="form-label req">File (PDF, PNG, JPG, Max 10MB)</label>
          <input type="file" class="form-control" name="file" required accept=".pdf,.png,.jpg,.jpeg">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Upload</button>
      </div>
    </form>
  </div>
</div>

<?php
// =============================================================================
// B. WORKER DETAIL / EDIT VIEW
// =============================================================================
elseif ($type === 'worker'):
    $stmtWk = $db->prepare("SELECT w.*, c.company_name, c.status AS company_status,
        wo.work_order_no, wo.project_name, wo.status AS wo_status, wo.valid_to AS wo_to
        FROM contractor_workers w
        JOIN contractors c ON w.contractor_id = c.id
        LEFT JOIN contractor_work_orders wo ON w.work_order_id = wo.id
        WHERE w.id = ? LIMIT 1");
    $stmtWk->execute([$id]);
    $worker = $stmtWk->fetch(PDO::FETCH_ASSOC);

    if (!$worker) {
        require_once __DIR__ . '/../../includes/headerscript.php';
        require_once __DIR__ . '/../../includes/header.php';
        echo '<div class="panel m-4 p-4 text-center text-muted"><i class="bi bi-person-x fs-2 text-warning mb-2"></i><h2 class="h5">Worker Not Found</h2><p class="mb-3">The requested contractor worker does not exist.</p><a href="' . page_url('contractors', 'list') . '" class="btn btn-outline-slate">Back to list</a></div>';
        require_once __DIR__ . '/../../includes/footer.php';
        require_once __DIR__ . '/../../includes/footerscript.php';
        exit;
    }

    // Eligibility check
    $eligibility = contractor_worker_eligibility($db, $id);

    // Active Card
    $stmtCard = $db->prepare("SELECT * FROM contractor_worker_cards WHERE worker_id = ? AND status = 'Active' ORDER BY id DESC LIMIT 1");
    $stmtCard->execute([$id]);
    $activeCard = $stmtCard->fetch(PDO::FETCH_ASSOC);

    // Card History
    $stmtCardHist = $db->prepare("SELECT * FROM contractor_worker_cards WHERE worker_id = ? ORDER BY id DESC");
    $stmtCardHist->execute([$id]);
    $cardHistory = $stmtCardHist->fetchAll(PDO::FETCH_ASSOC);

    // Safety Induction
    $stmtInd = $db->prepare("SELECT i.*, u.name AS officer_name
        FROM safety_inductions i
        LEFT JOIN users u ON i.officer_user_id = u.id
        WHERE i.entity_type = 'contractor_worker' AND i.entity_id = ?
        ORDER BY i.id DESC LIMIT 1");
    $stmtInd->execute([$id]);
    $induction = $stmtInd->fetch(PDO::FETCH_ASSOC);

    // Gate Events
    $stmtEvents = $db->prepare("SELECT e.*, g.gate_name, u.name AS guard_user_name
        FROM contractor_gate_events e
        LEFT JOIN gates g ON e.gate_id = g.id
        LEFT JOIN users u ON e.guard_user_id = u.id
        WHERE e.worker_id = ?
        ORDER BY e.created_at DESC LIMIT 20");
    $stmtEvents->execute([$id]);
    $gateEvents = $stmtEvents->fetchAll(PDO::FETCH_ASSOC);

    $pageTitle = ($mode === 'edit') ? "Edit {$worker['worker_name']}" : "{$worker['worker_name']}";
    require_once __DIR__ . '/../../includes/headerscript.php';
    require_once __DIR__ . '/../../includes/header.php';

    $actions = '<div class="d-flex align-items-center gap-2">';
    if ($mode === 'view' && $canEdit) {
        $actions .= '<a href="contractors-add.php?type=worker&id=' . $id . '&mode=edit" class="btn btn-sm btn-outline-slate"><i class="bi bi-pencil me-1"></i>Edit details</a>';
    } elseif ($mode === 'edit') {
        $actions .= '<a href="contractors-add.php?type=worker&id=' . $id . '&mode=view" class="btn btn-sm btn-outline-slate"><i class="bi bi-eye me-1"></i>View details</a>';
    }
    if ($activeCard) {
        $actions .= '<a href="worker-card-pdf.php?card=' . urlencode($activeCard['card_no']) . '&mode=print" target="_blank" class="btn btn-sm btn-outline-ink"><i class="bi bi-printer me-1"></i>Print ID Card</a>';
    } elseif ($eligibility['eligible'] && $canEdit) {
        $actions .= '<button type="button" class="btn btn-sm btn-success btn-issue-card-top" data-id="' . $id . '"><i class="bi bi-credit-card me-1"></i>Issue ID Card</button>';
    }
    $actions .= '<a href="' . page_url('contractors', 'list') . '" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back</a>';
    $actions .= '</div>';

    page_header($pageTitle, "Contractor worker profile, card issuance eligibility, safety induction and gate movements.", $actions, [
        ['label' => 'Contractors', 'url' => page_url('contractors', 'list')],
        ['label' => $worker['company_name'], 'url' => 'contractors-add.php?type=company&id=' . $worker['contractor_id'] . '&mode=view'],
        ['label' => $worker['worker_name']]
    ]);
?>

<div class="row g-4">
  <!-- Left column: Profile & Eligibility & Card -->
  <div class="col-lg-7">
    <!-- Worker Profile -->
    <div class="detail-card mb-4">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-person-badge text-primary me-2"></i>
          <span>Worker Information</span>
        </div>
        <div class="d-flex gap-2 align-items-center">
          <?php if ($worker['status'] === 'Inside'): ?>
            <span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-geo-alt-fill me-1"></i>Inside Facility</span>
          <?php elseif ($worker['status'] === 'Blocked'): ?>
            <span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-slash-circle me-1"></i>Blocked</span>
          <?php else: ?>
            <span class="badge bg-light text-secondary border">Outside</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="row g-3 mt-1">
        <!-- Photo on left -->
        <div class="col-md-3 text-center">
          <?php
          $photoSrc = !empty($worker['photo_url']) && file_exists(__DIR__ . '/../../' . ltrim($worker['photo_url'], '/'))
            ? url(ltrim($worker['photo_url'], '/'))
            : null;
          ?>
          <?php if ($photoSrc): ?>
            <img src="<?= e($photoSrc) ?>" class="rounded-3 border shadow-sm mb-2" style="width:110px;height:130px;object-fit:cover;">
          <?php else: ?>
            <div class="rounded-3 bg-light border d-flex flex-column align-items-center justify-content-center text-muted mb-2 mx-auto" style="width:110px;height:130px;">
              <i class="bi bi-person fs-1"></i>
              <span class="small">No Photo</span>
            </div>
          <?php endif; ?>
          <?php if ($canEdit): ?>
            <form id="uploadPhotoForm" class="mt-1">
              <input type="hidden" name="worker_id" value="<?= $id ?>">
              <label class="btn btn-xs btn-outline-slate w-100" style="cursor:pointer;">
                <i class="bi bi-camera me-1"></i>Change photo
                <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png" style="display:none;" onchange="submitPhotoUpload(this)">
              </label>
            </form>
          <?php endif; ?>
        </div>

        <!-- Details on right -->
        <div class="col-md-9">
          <?php if ($mode === 'edit'): ?>
          <form id="editWorkerForm" class="row g-2">
            <input type="hidden" name="action" value="save_worker">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-6">
              <label class="form-label req">Worker Full Name</label>
              <input class="form-control" name="worker_name" value="<?= e($worker['worker_name']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Trade / Skill</label>
              <input class="form-control" name="trade" value="<?= e($worker['trade']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label req">Work Order</label>
              <select class="form-select" name="work_order_id" required>
                <?php
                $wos = $db->prepare("SELECT id, work_order_no, project_name FROM contractor_work_orders WHERE contractor_id = ? ORDER BY id DESC");
                $wos->execute([(int)$worker['contractor_id']]);
                foreach ($wos->fetchAll(PDO::FETCH_ASSOC) as $wItem) {
                    $sel = ($wItem['id'] == $worker['work_order_id']) ? 'selected' : '';
                    echo "<option value='{$wItem['id']}' {$sel}>" . e($wItem['work_order_no']) . " (" . e($wItem['project_name']) . ")</option>";
                }
                ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Phone</label>
              <input class="form-control" name="phone" value="<?= e($worker['phone']) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label req">Medical Valid Until</label>
              <input type="date" class="form-control" name="medical_valid_until" value="<?= e($worker['medical_valid_until']) ?>" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Blood Group</label>
              <input class="form-control" name="blood_group" value="<?= e($worker['blood_group']) ?>">
            </div>
            <div class="col-12">
              <label class="form-label">Emergency Contact</label>
              <input class="form-control" name="emergency_contact" value="<?= e($worker['emergency_contact']) ?>">
            </div>
            <div class="col-12 text-end mt-3">
              <a href="contractors-add.php?type=worker&id=<?= $id ?>&mode=view" class="btn btn-outline-slate me-2">Cancel</a>
              <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
          </form>
          <?php else: ?>
          <div class="row g-2 small">
            <div class="col-md-6">
              <span class="text-secondary d-block">Contractor Company</span>
              <a href="contractors-add.php?type=company&id=<?= $worker['contractor_id'] ?>&mode=view" class="fw-bold text-dark text-decoration-none">
                <i class="bi bi-building me-1"></i><?= e($worker['company_name']) ?>
              </a>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Assigned Work Order</span>
              <strong class="mono text-dark"><?= e($worker['work_order_no'] ?: '— None —') ?></strong>
              <span class="badge bg-light text-secondary border ms-1"><?= e($worker['wo_status'] ?? '') ?></span>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Trade / Designation</span>
              <span class="badge bg-light text-dark border"><?= e($worker['trade']) ?></span>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Phone Number</span>
              <span class="mono"><?= e($worker['phone'] ?: '—') ?></span>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Government ID Proof</span>
              <span class="mono"><?= e($worker['id_proof_masked'] ?: '—') ?></span>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Blood Group</span>
              <strong><?= e($worker['blood_group'] ?: '—') ?></strong>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Medical Certificate Valid Until</span>
              <strong><?= !empty($worker['medical_valid_until']) ? date('d M Y', strtotime($worker['medical_valid_until'])) : '—' ?></strong>
            </div>
            <div class="col-md-6">
              <span class="text-secondary d-block">Emergency Contact</span>
              <span><?= e($worker['emergency_contact'] ?: '—') ?></span>
            </div>
            <?php if ($worker['status'] === 'Blocked'): ?>
            <div class="col-12">
              <div class="alert alert-danger mb-0 small">
                <strong>Worker Blocked:</strong> <?= e($worker['block_reason'] ?: 'Security restriction') ?>
                <?php if ($canEdit): ?>
                  <button type="button" class="btn btn-sm btn-outline-success ms-2 py-0 px-2 btn-unblock-direct" data-id="<?= $id ?>">Unblock Worker</button>
                <?php endif; ?>
              </div>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Eligibility Checklist -->
    <div class="detail-card mb-4">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-shield-check text-primary me-2"></i>
          <span>Worker ID Card Eligibility</span>
        </div>
        <?php if ($eligibility['eligible']): ?>
          <span class="badge bg-success-subtle text-success border border-success-subtle">
            <i class="bi bi-check-circle me-1"></i>ELIGIBLE FOR CARD
          </span>
        <?php else: ?>
          <span class="badge bg-danger-subtle text-danger border border-danger-subtle">
            <i class="bi bi-exclamation-triangle me-1"></i><?= count($eligibility['failing_reasons'] ?? []) ?> ISSUE(S) PENDING
          </span>
        <?php endif; ?>
      </div>

      <div class="list-group list-group-flush mt-2 small">
        <?php foreach ($eligibility['checks'] as $chk): ?>
        <div class="list-group-item px-0 py-2 d-flex align-items-start justify-content-between">
          <div class="d-flex align-items-start gap-2">
            <?php if ($chk['ok']): ?>
              <i class="bi bi-check-circle-fill text-success fs-6 mt-1"></i>
            <?php else: ?>
              <i class="bi bi-x-circle-fill text-danger fs-6 mt-1"></i>
            <?php endif; ?>
            <div>
              <strong class="<?= $chk['ok'] ? 'text-dark' : 'text-danger' ?>"><?= e($chk['name']) ?></strong>
              <div class="text-muted"><?= e($chk['reason']) ?></div>
              <?php if (!$chk['ok'] && !empty($chk['hint'])): ?>
                <div class="text-danger small mt-1"><i class="bi bi-arrow-right-short me-1"></i><?= e($chk['hint']) ?></div>
              <?php endif; ?>
            </div>
          </div>
          <span class="badge <?= $chk['ok'] ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' ?>">
            <?= $chk['ok'] ? 'Pass' : 'Fail' ?>
          </span>
        </div>
        <?php endforeach; ?>
      </div>

      <?php if (!empty($eligibility['max_valid_until'])): ?>
      <div class="mt-3 p-2 bg-light rounded text-muted small">
        <i class="bi bi-info-circle me-1"></i>Calculated maximum card validity: <strong><?= date('d M Y', strtotime($eligibility['max_valid_until'])) ?></strong> (minimum of work order end date and medical certificate).
      </div>
      <?php endif; ?>
    </div>

    <!-- Active ID Card / Issue Card Section -->
    <div class="detail-card">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-credit-card text-primary me-2"></i>
          <span>Worker ID Card (Daily Gate Credential)</span>
        </div>
        <?php if ($activeCard): ?>
          <span class="badge bg-success-subtle text-success border border-success-subtle">Card Active</span>
        <?php else: ?>
          <span class="badge bg-light text-muted border">No Active Card</span>
        <?php endif; ?>
      </div>

      <?php if ($activeCard): ?>
        <div class="bg-light p-3 rounded border mt-3">
          <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
            <div>
              <span class="text-muted small d-block">Card Number</span>
              <strong class="mono text-dark fs-5"><?= e($activeCard['card_no']) ?></strong>
            </div>
            <div class="d-flex gap-2">
              <a href="worker-card-pdf.php?card=<?= urlencode($activeCard['card_no']) ?>&mode=print" target="_blank" class="btn btn-sm btn-outline-slate">
                <i class="bi bi-printer me-1"></i>Print badge (Copy #<?= (int)$activeCard['print_count'] + 1 ?>)
              </a>
              <?php if ($canEdit): ?>
                <button type="button" class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#replaceCardModal">
                  <i class="bi bi-arrow-repeat me-1"></i>Replace
                </button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#revokeCardModal">
                  <i class="bi bi-slash-circle me-1"></i>Revoke
                </button>
              <?php endif; ?>
            </div>
          </div>
          <div class="row g-2 small mt-1">
            <div class="col-md-4">
              <span class="text-muted d-block">Valid From</span>
              <strong><?= date('d M Y', strtotime($activeCard['valid_from'])) ?></strong>
            </div>
            <div class="col-md-4">
              <span class="text-muted d-block">Valid Until</span>
              <strong><?= date('d M Y', strtotime($activeCard['valid_until'])) ?></strong>
            </div>
            <div class="col-md-4">
              <span class="text-muted d-block">Printed Times</span>
              <strong><?= (int)$activeCard['print_count'] ?></strong>
            </div>
            <div class="col-12 mt-1">
              <span class="text-muted d-block">QR Payload (Scanned at Turnstiles / Gate Screen)</span>
              <code class="p-1 bg-white border rounded"><?= e($activeCard['qr_payload']) ?></code>
            </div>
          </div>
        </div>
      <?php else: ?>
        <div class="text-center py-4">
          <p class="text-muted small mb-3">No active worker card is currently issued. Once all 7 eligibility criteria pass, click below to issue an ID card.</p>
          <?php if ($canEdit): ?>
            <button type="button" class="btn btn-primary px-4 btn-issue-card-direct" data-id="<?= $id ?>" <?= !$eligibility['eligible'] ? 'disabled title="Complete all eligibility criteria first"' : '' ?>>
              <i class="bi bi-credit-card me-1"></i>Issue Worker Card (<?= e($worker['worker_name']) ?>)
            </button>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Right column: Safety Induction & Gate Movement History -->
  <div class="col-lg-5">
    <!-- Safety Induction Card -->
    <div class="detail-card mb-4">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-shield-shaded text-primary me-2"></i>
          <span>Safety Induction</span>
        </div>
        <?php if ($canApprove || $canEdit): ?>
          <button type="button" class="btn btn-xs btn-outline-primary" data-bs-toggle="modal" data-bs-target="#inductionModal">
            <i class="bi bi-plus-lg me-1"></i>Record Induction
          </button>
        <?php endif; ?>
      </div>

      <?php if ($induction): 
        $indValid = (!empty($induction['valid_until']) && $induction['valid_until'] >= date('Y-m-d'));
      ?>
      <div class="mt-2 small">
        <div class="d-flex align-items-center justify-content-between mb-2">
          <span>Status:</span>
          <span class="badge <?= $indValid ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">
            <?= $indValid ? 'Passed &amp; Valid' : 'Expired' ?>
          </span>
        </div>
        <div class="d-flex align-items-center justify-content-between mb-1">
          <span class="text-muted">Induction Date:</span>
          <strong><?= date('d M Y', strtotime($induction['induction_date'])) ?></strong>
        </div>
        <div class="d-flex align-items-center justify-content-between mb-2">
          <span class="text-muted">Valid Until:</span>
          <strong><?= date('d M Y', strtotime($induction['valid_until'])) ?></strong>
        </div>
        <div class="d-flex align-items-center justify-content-between mb-2">
          <span class="text-muted">Safety Officer:</span>
          <strong><?= e($induction['officer_name'] ?: ($induction['acknowledged_by'] ?: 'EHS')) ?></strong>
        </div>
        <div class="p-2 bg-light rounded mt-2">
          <span class="text-muted d-block mb-1">PPE Verified:</span>
          <div class="d-flex gap-2 flex-wrap">
            <span class="badge <?= !empty($induction['ppe_helmet']) ? 'bg-success' : 'bg-secondary' ?>">Helmet</span>
            <span class="badge <?= !empty($induction['ppe_shoes']) ? 'bg-success' : 'bg-secondary' ?>">Safety Shoes</span>
            <span class="badge <?= !empty($induction['ppe_vest']) ? 'bg-success' : 'bg-secondary' ?>">High-Vis Vest</span>
            <span class="badge <?= !empty($induction['ppe_goggles']) ? 'bg-success' : 'bg-secondary' ?>">Goggles</span>
          </div>
        </div>
      </div>
      <?php else: ?>
        <div class="text-center py-3 text-muted small">
          No safety induction recorded. Required before worker card can be issued.
        </div>
      <?php endif; ?>
    </div>

    <!-- Gate Movements History -->
    <div class="detail-card">
      <div class="detail-section-title d-flex align-items-center justify-content-between">
        <div>
          <i class="bi bi-clock-history text-primary me-2"></i>
          <span>Gate Movement History</span>
        </div>
        <span class="badge bg-light text-dark border"><?= count($gateEvents) ?></span>
      </div>

      <?php if (empty($gateEvents)): ?>
        <div class="text-center py-4 text-muted small">No gate movements logged yet.</div>
      <?php else: ?>
        <div class="table-responsive mt-2">
          <table class="table table-sm align-middle mb-0 small">
            <thead>
              <tr class="text-secondary">
                <th>Date &amp; Time</th>
                <th>Event</th>
                <th>Gate &amp; Guard</th>
                <th>Remarks</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($gateEvents as $ev): 
                $evBadge = match ($ev['event_type']) {
                  'Entry'     => 'bg-success-subtle text-success border border-success-subtle',
                  'Exit'      => 'bg-secondary-subtle text-secondary',
                  'Exception' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                  'Refused'   => 'bg-danger-subtle text-danger border border-danger-subtle',
                  default     => 'bg-light text-dark'
                };
              ?>
              <tr>
                <td><?= date('d M Y, H:i', strtotime($ev['created_at'])) ?></td>
                <td><span class="badge <?= $evBadge ?>"><?= e($ev['event_type']) ?></span></td>
                <td>
                  <div><?= e($ev['gate_name'] ?: 'Gate 1') ?></div>
                  <div class="text-muted" style="font-size: 11px;"><?= e($ev['guard_user_name'] ?: ($ev['guard_name'] ?: 'Guard')) ?></div>
                </td>
                <td class="text-truncate" style="max-width: 140px;" title="<?= e($ev['remarks'] ?: ($ev['reasons'] ?: '')) ?>">
                  <?= e($ev['remarks'] ?: ($ev['reasons'] ?: '—')) ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Modal: Revoke Card -->
<?php if ($activeCard): ?>
<div class="modal fade" id="revokeCardModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="revokeCardForm">
      <input type="hidden" name="card_id" value="<?= $activeCard['id'] ?>">
      <div class="modal-header">
        <h5 class="modal-title h6 fw-semibold text-danger">Revoke Worker ID Card</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted mb-3">Revoking this card immediately prevents worker entry at all site gates and turnstiles.</p>
        <label class="form-label req">Reason for Revocation</label>
        <textarea class="form-control" name="reason" rows="2" required placeholder="e.g. Disciplinary action / Termination / Safety violation"></textarea>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-danger">Confirm Revoke</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal: Replace Card -->
<div class="modal fade" id="replaceCardModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content" id="replaceCardForm">
      <input type="hidden" name="card_id" value="<?= $activeCard['id'] ?>">
      <div class="modal-header">
        <h5 class="modal-title h6 fw-semibold">Replace Worker ID Card</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="small text-muted mb-3">Replaces card <strong><?= e($activeCard['card_no']) ?></strong> with a newly generated card number. The previous card will be revoked immediately.</p>
        <label class="form-label req">Reason for Replacement</label>
        <select class="form-select mb-2" name="reason" required>
          <option value="Lost physical card">Lost physical card</option>
          <option value="Damaged physical card">Damaged physical card</option>
          <option value="Work order renewal">Work order renewal</option>
          <option value="Other">Other</option>
        </select>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Generate Replacement</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Modal: Record Safety Induction -->
<div class="modal fade" id="inductionModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content needs-validation" id="inductionForm" novalidate>
      <input type="hidden" name="worker_id" value="<?= $id ?>">
      <div class="modal-header">
        <h5 class="modal-title h6 fw-semibold">Record Safety Induction</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body row g-3">
        <div class="col-md-6">
          <label class="form-label req">Induction Date</label>
          <input type="date" class="form-control" name="induction_date" required value="<?= date('Y-m-d') ?>">
        </div>
        <div class="col-md-6">
          <label class="form-label req">Valid Until</label>
          <input type="date" class="form-control" name="valid_until" required value="<?= date('Y-m-d', strtotime('+1 year')) ?>">
        </div>
        <div class="col-12">
          <label class="form-label d-block">Mandatory PPE Compliance Checklist</label>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" name="ppe_helmet" id="indHelmet" value="1" checked>
            <label class="form-check-label small" for="indHelmet">Safety Helmet</label>
          </div>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" name="ppe_shoes" id="indShoes" value="1" checked>
            <label class="form-check-label small" for="indShoes">Safety Shoes</label>
          </div>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" name="ppe_vest" id="indVest" value="1" checked>
            <label class="form-check-label small" for="indVest">High-Vis Vest</label>
          </div>
          <div class="form-check form-check-inline">
            <input class="form-check-input" type="checkbox" name="ppe_goggles" id="indGoggles" value="1" checked>
            <label class="form-check-label small" for="indGoggles">Eye Protection</label>
          </div>
        </div>
        <div class="col-12">
          <label class="form-label">Safety Officer / Instructor</label>
          <input class="form-control" name="acknowledged_by" value="<?= e($currentUser['name'] ?? 'EHS Officer') ?>">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Induction</button>
      </div>
    </form>
  </div>
</div>

<?php endif; ?>

<?php
require_once __DIR__ . '/../../includes/footer.php';
require_once __DIR__ . '/../../includes/footerscript.php';
?>

<script>
document.addEventListener('DOMContentLoaded', () => {
  // -------------------------------------------------------------------------
  // COMPANY DETAIL ACTIONS
  // -------------------------------------------------------------------------
  const editCompanyForm = document.getElementById('editCompanyForm');
  if (editCompanyForm) {
    editCompanyForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(editCompanyForm).entries());
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Saved');
        location.href = 'contractors-add.php?type=company&id=' + payload.id + '&mode=view';
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Submit Add Work Order
  const addWoForm = document.getElementById('addWoForm');
  if (addWoForm) {
    addWoForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(addWoForm).entries());
      payload.action = 'save_work_order';
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Work Order Saved');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Request Work Order Authorisation
  document.querySelectorAll('.btn-req-auth').forEach(btn => {
    btn.addEventListener('click', async () => {
      const woId = btn.dataset.woId;
      if (!confirm('Submit work order for department and EHS authorization?')) return;
      const res = await window.apiFetch('contractors.php', { action: 'request_authorisation', work_order_id: woId }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Submitted');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  });

  // Upload Company Document
  const uploadDocForm = document.getElementById('uploadDocForm');
  if (uploadDocForm) {
    uploadDocForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const formData = new FormData(uploadDocForm);
      formData.append('action', 'upload_document');
      const res = await fetch(window.BASE_URL + '/api/contractors.php', {
        method: 'POST',
        body: formData
      }).then(r => r.json());
      if (res.success) {
        window.toast(res.message, 'Document Uploaded');
        location.reload();
      } else {
        window.toast(res.message, 'Upload Error');
      }
    });
  }

  // Delete Company Document
  document.querySelectorAll('.btn-del-doc').forEach(btn => {
    btn.addEventListener('click', async () => {
      const docId = btn.dataset.docId;
      if (!confirm('Are you sure you want to remove this compliance document?')) return;
      const res = await window.apiFetch('contractors.php', { action: 'delete_document', id: docId }, 'POST');
      if (res.success) {
        window.toast(res.message, 'Removed');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  });

  // -------------------------------------------------------------------------
  // WORKER DETAIL ACTIONS
  // -------------------------------------------------------------------------
  const editWorkerForm = document.getElementById('editWorkerForm');
  if (editWorkerForm) {
    editWorkerForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(editWorkerForm).entries());
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Saved');
        location.href = 'contractors-add.php?type=worker&id=' + payload.id + '&mode=view';
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Direct Issue Card
  const issueCardDirect = async (wid) => {
    if (!confirm('Issue worker ID card? This generates a daily scannable card number.')) return;
    const res = await window.apiFetch('contractors.php', { action: 'issue_card', worker_id: wid }, 'POST');
    if (res.success) {
      window.toast(res.message, 'Card Issued');
      location.reload();
    } else {
      window.toast(res.message, 'Card Issue Error');
    }
  };

  document.querySelector('.btn-issue-card-top')?.addEventListener('click', function() {
    issueCardDirect(this.dataset.id);
  });
  document.querySelector('.btn-issue-card-direct')?.addEventListener('click', function() {
    issueCardDirect(this.dataset.id);
  });

  // Revoke Card
  const revokeCardForm = document.getElementById('revokeCardForm');
  if (revokeCardForm) {
    revokeCardForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(revokeCardForm).entries());
      payload.action = 'revoke_card';
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Card Revoked');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Replace Card
  const replaceCardForm = document.getElementById('replaceCardForm');
  if (replaceCardForm) {
    replaceCardForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(replaceCardForm).entries());
      payload.action = 'replace_card';
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Card Replaced');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Save Safety Induction
  const inductionForm = document.getElementById('inductionForm');
  if (inductionForm) {
    inductionForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const payload = Object.fromEntries(new FormData(inductionForm).entries());
      payload.action = 'record_induction';
      const res = await window.apiFetch('contractors.php', payload, 'POST');
      if (res.success) {
        window.toast(res.message, 'Induction Recorded');
        location.reload();
      } else {
        window.toast(res.message, 'Error');
      }
    });
  }

  // Unblock Direct
  document.querySelector('.btn-unblock-direct')?.addEventListener('click', async function() {
    const wid = this.dataset.id;
    if (!confirm('Unblock this worker and restore gate access?')) return;
    const res = await window.apiFetch('contractors.php', { action: 'unblock_worker', id: wid }, 'POST');
    if (res.success) {
      window.toast(res.message, 'Unblocked');
      location.reload();
    } else {
      window.toast(res.message, 'Error');
    }
  });
});

async function submitPhotoUpload(input) {
  if (!input.files || !input.files[0]) return;
  const form = document.getElementById('uploadPhotoForm');
  const formData = new FormData(form);
  formData.append('action', 'upload_photo');
  try {
    const res = await fetch(window.BASE_URL + '/api/contractors.php', {
      method: 'POST',
      body: formData
    }).then(r => r.json());
    if (res.success) {
      window.toast(res.message, 'Photo Updated');
      location.reload();
    } else {
      window.toast(res.message, 'Upload Error');
    }
  } catch (err) {
    window.toast(err.message, 'Error');
  }
}
</script>

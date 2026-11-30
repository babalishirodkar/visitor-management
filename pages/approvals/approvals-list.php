<?php
$pageTitle = 'Approvals'; 
$activeNav = 'approvals';

require_once __DIR__ . '/../../includes/helpers.php';

$approvalsList = get_all_pending_approvals();
$historyList = get_approval_decision_history();
$currentActor = get_current_actor(get_db());
$isWorkflowAdmin = in_array((string)($currentActor['role'] ?? ''), ['super_admin', 'org_admin'], true);

require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';

$approvalActions = can('approvals', 'approve') ? action_btn('Set delegate', 'person-check', 'delegateModal', 'btn-outline-ink') : '';
if ($isWorkflowAdmin) $approvalActions .= action_btn('Workflow rules', 'diagram-3', 'rulesModal', 'btn-outline-ink');
page_header('Approvals', 'Visitor, material and contractor requests assigned to you. Every decision is logged with a time and comment.', $approvalActions);
?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="panel">
      <div class="table-tools">
        <div class="search-box">
          <i class="bi bi-search"></i>
          <input type="search" class="form-control" placeholder="Search requests" data-filter-table="apprTable" id="apprSearchInput">
        </div>
        <select class="form-select w-auto" data-filter-col="1" data-filter-table="apprTable" id="apprTypeFilter" aria-label="Type">
          <option value="">All types</option>
          <option>Appointment</option>
          <option>Walk-in</option>
          <option>Material</option>
          <option>Contractor</option>
        </select>
      </div>
      <div class="table-responsive">
        <table class="table table-hover align-middle" id="apprTable">
          <thead>
            <tr>
              <th>Request</th>
              <th>Type</th>
              <th>Requested by</th>
              <th>Level</th>
              <th>Waiting</th>
              <th class="text-end">Actions</th>
            </tr>
          </thead>
          <tbody id="apprTableBody">
            <?php if (empty($approvalsList)): ?>
              <tr class="empty-msg" id="emptyApprRow">
                <td colspan="6" class="text-center py-5 text-muted small">
                  <i class="bi bi-inbox fs-2 d-block mb-2 text-subtle"></i>
                  <strong>No pending approvals</strong>
                  <div class="text-muted mt-1">All visits and requests have been approved or resolved.</div>
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($approvalsList as $a): 
                $viewUrl = $a['type'] === 'Material outward' && !empty($a['entity_ref']) ? page_url('material-outward', 'add', ['id' => $a['entity_ref'], 'mode' => 'view']) : ($a['type'] === 'Material inward' && !empty($a['entity_ref']) ? page_url('material-inward', 'add', ['id' => $a['entity_ref'], 'mode' => 'view']) : page_url('appointments', 'add', ['id' => $a['ref'], 'ref' => $a['ref'], 'mode' => 'view']));
              ?>
                <tr data-ref="<?= e($a['ref']) ?>">
                  <td style="min-width:240px">
                    <span class="ref mono"><?= e($a['ref']) ?></span>
                    <span class="sub text-truncate d-block" style="max-width:300px;"><?= e($a['subject']) ?></span>
                  </td>
                  <td>
                    <?php if ($a['type'] === 'Walk-in'): ?>
                      <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-person-walking me-1"></i>Walk-in</span>
                    <?php elseif ($a['type'] === 'Appointment' || $a['type'] === 'Visitor'): ?>
                      <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-calendar2-check me-1"></i>Appointment</span>
                    <?php else: ?>
                      <span class="badge bg-light text-dark border"><?= e($a['type']) ?></span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span class="fw-medium text-dark"><?= e($a['requester']) ?></span>
                    <span class="sub text-muted small d-block"><?= e($a['site']) ?></span>
                  </td>
                  <td class="text-nowrap small text-muted">Level <?= (int)($a['level_no'] ?? 1) ?> of <?= (int)($a['total_levels'] ?? 1) ?></td>
                  <td class="text-nowrap small">
                    <span class="d-block">Waiting on <?= e($a['waiting_on'] ?? 'Assigned approver') ?></span>
                    <?= e($a['age']) ?>
                    <?php if (!empty($a['due']) && $a['due'] !== 'on time'): ?>
                      <br><?= badge($a['due']) ?>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                    <div class="d-inline-flex gap-1 align-items-center justify-content-end">
                      <?php if (can('approvals', 'approve')): ?>
                      <button type="button" class="btn-action-icon approve text-success" 
                              data-decision="Approve" data-ref="<?= e($a['ref']) ?>" 
                              title="Approve visit" data-bs-toggle="tooltip">
                        <i class="bi bi-check-circle"></i>
                      </button>
                      <button type="button" class="btn-action-icon reject text-danger" 
                              data-decision="Reject" data-ref="<?= e($a['ref']) ?>" 
                              title="Reject visit" data-bs-toggle="tooltip">
                        <i class="bi bi-x-circle"></i>
                      </button>
                      <button type="button" class="btn-action-icon info-btn text-warning" 
                              data-decision="Request info" data-ref="<?= e($a['ref']) ?>" 
                              title="Request information" data-bs-toggle="tooltip">
                        <i class="bi bi-question-circle"></i>
                      </button>
                      <?php endif; ?>
                      <?php if (!empty($a['can_provide_info'])): ?>
                      <button type="button" class="btn-action-icon text-primary" data-provide-info="<?= e($a['ref']) ?>" title="Provide requested information" data-bs-toggle="tooltip"><i class="bi bi-chat-square-text"></i></button>
                      <?php endif; ?>
                      <button type="button" class="btn-action-icon view" data-timeline-ref="<?= e($a['ref']) ?>" title="View decision timeline" data-bs-toggle="tooltip"><i class="bi bi-clock-history"></i></button>
                      <a href="<?= e($viewUrl) ?>" class="btn-action-icon view" title="View details" data-bs-toggle="tooltip">
                        <i class="bi bi-eye"></i>
                      </a>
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

  <div class="col-xl-4">
    <!-- Real-time Decision History Panel -->
    <div class="panel mb-3">
      <div class="panel-head d-flex justify-content-between align-items-center">
        <h2 id="timelinePanelTitle">Decision history</h2>
        <span class="badge bg-light text-muted border small" id="historyCountBadge"><?= count($historyList) ?> recent</span>
      </div>
      <div class="panel-body">
        <ul class="timeline" id="decisionTimeline">
          <?php if (empty($historyList)): ?>
            <li class="text-muted small py-3 text-center empty-history">
              <i class="bi bi-clock-history fs-4 d-block mb-1 text-subtle"></i>
              No approval decisions recorded yet.
            </li>
          <?php else: ?>
            <?php foreach ($historyList as $h): 
              $cls = $h['badge_class'] ?? 'done';
              $actionLower = strtolower($h['action']);
              $isApproved = str_contains($actionLower, 'approve');
              $isRejected = str_contains($actionLower, 'reject');
            ?>
              <li class="<?= e($cls) ?>">
                <b><?= e($h['ref']) ?> <?= e(strtolower($h['action'])) ?></b>
                <small><?= e($h['actor']) ?> · <?= e($h['time']) ?><?= !empty($h['comment']) ? ' · "' . e($h['comment']) . '"' : '' ?></small>
              </li>
            <?php endforeach; ?>
          <?php endif; ?>
        </ul>
      </div>
    </div>

    <!-- Emergency Override Context -->
    <div class="panel">
      <div class="panel-head"><h2>Emergency override log</h2></div>
      <div class="panel-body small">
        <p class="text-muted mb-0">Emergency gate overrides bypass host approval under Plant Head authorization and require 24h compliance ratification.</p>
      </div>
    </div>
  </div>
</div>

<div class="modal fade" id="provideInfoModal" tabindex="-1" aria-hidden="true" aria-labelledby="provideInfoTitle">
  <div class="modal-dialog modal-md"><form class="modal-content" id="provideInfoForm">
    <input type="hidden" id="provideInfoRef">
    <div class="modal-header"><h2 class="modal-title h5" id="provideInfoTitle">Provide requested information</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><label class="form-label" for="provideInfoResponse">Your response</label><textarea class="form-control" id="provideInfoResponse" rows="4" required></textarea></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Send information</button></div>
  </form></div>
</div>

<!-- Decision Modal -->
<div class="modal fade" id="decisionModal" tabindex="-1" aria-hidden="true" aria-labelledby="decisionModalLabel">
  <div class="modal-dialog modal-md modal-dialog-scrollable">
    <form class="modal-content needs-validation" id="decisionForm" novalidate>
      <input type="hidden" id="decRefHidden" name="ref">
      <input type="hidden" id="decDecisionHidden" name="decision">
      
      <div class="modal-header">
        <h2 id="decisionModalLabel" class="modal-title h5 mb-0 fw-semibold">Record decision</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3 p-2 bg-light rounded border d-flex align-items-center justify-content-between">
          <div>
            <span class="text-muted small d-block">Target Request</span>
            <strong id="decRefDisplay" class="mono text-dark fs-6"></strong>
          </div>
          <span class="badge px-2 py-1 text-uppercase" id="decDecisionBadge"></span>
        </div>

        <div class="mb-3">
          <label class="form-label" id="decLabel" for="decComment">Comment</label>
          <textarea class="form-control" rows="3" id="decComment" name="comment" placeholder="Add observations or notes..."></textarea>
          <div class="invalid-feedback" id="decFeedback">A reason is required when rejecting or requesting information.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-slate" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="decSubmitBtn">
          <span class="spinner-border spinner-border-sm me-1 d-none" id="decSpinner" role="status" aria-hidden="true"></span>
          <span id="decSubmitText">Submit decision</span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php
modal_open('delegateModal', 'Set delegate approver', 'modal-md', 'Save', 'Delegate saved');
?>
<div class="row g-3">
  <div class="col-12">
    <label class="form-label req">Delegate</label>
    <select class="form-select" id="delegateUser" name="delegate_id" required><option value="">Loading users…</option></select>
  </div>
  <div class="col-6"><label class="form-label req">From</label><input type="date" class="form-control" id="delegateFrom" name="valid_from" required></div>
  <div class="col-6"><label class="form-label req">Until</label><input type="date" class="form-control" id="delegateTo" name="valid_to" required></div>
  <div class="col-12"><div class="small text-muted">Current delegations</div><ul class="list-group mt-2" id="delegateList"><li class="list-group-item small text-muted">Loading…</li></ul></div>
</div>
<?php 
modal_close('Save delegate');

if ($isWorkflowAdmin) { modal_open('rulesModal', 'Approval workflow rules', 'modal-xl', 'Save rule', 'Workflow rule saved'); ?>
<div class="d-flex justify-content-between align-items-center mb-3"><p class="text-muted small mb-0">Rules match request type and optional site, department, category and purpose.</p><button type="button" class="btn btn-outline-slate btn-sm" id="newWorkflowBtn"><i class="bi bi-plus-lg me-1"></i>Add rule</button></div>
<div class="table-responsive mb-4"><table class="table table-hover align-middle"><thead><tr><th>Request type</th><th>Match</th><th>Levels</th><th>Priority</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody id="workflowTableBody"><tr><td colspan="6" class="text-muted text-center">Loading workflow rules…</td></tr></tbody></table></div>
<div id="workflowEditor" class="border rounded p-3 d-none">
  <input type="hidden" id="workflowId"><h3 class="h6 mb-3" id="workflowFormTitle">Add workflow rule</h3>
  <div class="row g-2">
    <div class="col-md-4"><label class="form-label" for="workflowType">Request type</label><select class="form-select" id="workflowType" required><option>Visitor</option><option>Walk-in</option><option>Material inward</option><option>Material outward</option><option>Contractor</option></select></div>
    <div class="col-md-2"><label class="form-label" for="workflowSite">Site ID</label><input class="form-control" type="number" min="1" id="workflowSite" placeholder="Any"></div>
    <div class="col-md-2"><label class="form-label" for="workflowDept">Department ID</label><input class="form-control" type="number" min="1" id="workflowDept" placeholder="Any"></div>
    <div class="col-md-2"><label class="form-label" for="workflowCategory">Category ID</label><input class="form-control" type="number" min="1" id="workflowCategory" placeholder="Any"></div>
    <div class="col-md-2"><label class="form-label" for="workflowPriority">Priority</label><input class="form-control" type="number" id="workflowPriority" value="0"></div>
    <div class="col-md-6"><label class="form-label" for="workflowPurpose">Purpose keyword</label><input class="form-control" id="workflowPurpose" maxlength="255"></div>
    <div class="col-md-3"><label class="form-label" for="workflowReminder">Reminder hours</label><input class="form-control" type="number" min="1" id="workflowReminder"></div>
    <div class="col-md-3"><label class="form-label" for="workflowEscalation">Escalation hours</label><input class="form-control" type="number" min="1" id="workflowEscalation"></div>
  </div>
  <div class="d-flex justify-content-between align-items-center mt-3 mb-2"><h4 class="h6 mb-0">Approval levels</h4><button type="button" class="btn btn-outline-slate btn-sm" id="addWorkflowLevel">Add level</button></div>
  <div id="workflowLevelRows" class="vstack gap-2"></div>
  <div class="d-flex gap-2 mt-3"><button type="button" class="btn btn-outline-slate btn-sm" id="cancelWorkflowEdit">Cancel</button></div>
</div>
<?php modal_close('Save rule'); }

require_once __DIR__ . '/../../includes/footer.php';
?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const decisionModalEl = document.getElementById('decisionModal');
  const decisionForm = document.getElementById('decisionForm');
  const decRefDisplay = document.getElementById('decRefDisplay');
  const decRefHidden = document.getElementById('decRefHidden');
  const decDecisionHidden = document.getElementById('decDecisionHidden');
  const decDecisionBadge = document.getElementById('decDecisionBadge');
  const decLabel = document.getElementById('decLabel');
  const decComment = document.getElementById('decComment');
  const decSubmitBtn = document.getElementById('decSubmitBtn');
  const decSubmitText = document.getElementById('decSubmitText');
  const decSpinner = document.getElementById('decSpinner');
  const modalTitle = document.getElementById('decisionModalLabel');
  const timelineEl = document.getElementById('decisionTimeline');
  const tableBody = document.getElementById('apprTableBody');
  const infoModalEl = document.getElementById('provideInfoModal');
  const infoForm = document.getElementById('provideInfoForm');
  const rulesModalEl = document.getElementById('rulesModal');
  const delegateModalEl = document.getElementById('delegateModal');
  const workflowTableBody = document.getElementById('workflowTableBody');
  const workflowEditor = document.getElementById('workflowEditor');
  const workflowRows = [];
  const workflowSaveButton = rulesModalEl?.querySelector('button[type="submit"]');
  if (workflowSaveButton) workflowSaveButton.hidden = true;

  async function loadDelegates() {
    if (!delegateModalEl) return;
    try {
      const result = await window.apiFetch('approvals.php', {action:'list_delegates'}, 'POST');
      if (!result.success) throw new Error(result.message || 'Could not load delegates.');
      const select = document.getElementById('delegateUser');
      select.innerHTML = '<option value="">Select person</option>' + (result.users || []).map(user => `<option value="${Number(user.id)}">${escapeHtml(user.name)}</option>`).join('');
      const list = document.getElementById('delegateList');
      list.innerHTML = (result.data || []).length ? result.data.map(item => `<li class="list-group-item d-flex align-items-center justify-content-between gap-2"><span>${escapeHtml(item.delegate_name)} · ${escapeHtml(item.valid_from)} to ${escapeHtml(item.valid_to)}${Number(item.is_active) ? '' : ' (revoked)'}</span>${Number(item.is_active) ? `<button type="button" class="btn btn-sm btn-outline-danger" data-revoke-delegate="${Number(item.id)}">Revoke</button>` : ''}</li>`).join('') : '<li class="list-group-item small text-muted">No delegations yet.</li>';
    } catch (error) { document.getElementById('delegateList').innerHTML = `<li class="list-group-item text-danger">${escapeHtml(error.message)}</li>`; }
  }
  delegateModalEl?.addEventListener('show.bs.modal', loadDelegates);
  delegateModalEl?.querySelector('form')?.addEventListener('submit', async event => {
    event.preventDefault();
    const form = event.currentTarget;
    if (!form.reportValidity()) return;
    try {
      const result = await window.apiFetch('approvals.php', {action:'set_delegate', delegate_id:document.getElementById('delegateUser').value, valid_from:document.getElementById('delegateFrom').value, valid_to:document.getElementById('delegateTo').value}, 'POST');
      if (!result.success) throw new Error(result.message || 'Could not save delegate.');
      window.toast?.(result.message); form.reset(); await loadDelegates();
    } catch (error) { window.toast ? window.toast(error.message, 'error') : alert(error.message); }
  });
  delegateModalEl?.addEventListener('click', async event => {
    const button = event.target.closest('[data-revoke-delegate]');
    if (!button) return;
    try { const result = await window.apiFetch('approvals.php', {action:'revoke_delegate', id:Number(button.dataset.revokeDelegate)}, 'POST'); if (!result.success) throw new Error(result.message || 'Could not revoke delegate.'); window.toast?.(result.message); await loadDelegates(); }
    catch (error) { window.toast ? window.toast(error.message, 'error') : alert(error.message); }
  });

  document.addEventListener('click', async e => {
    const infoBtn = e.target.closest('[data-provide-info]');
    if (infoBtn && infoModalEl) {
      document.getElementById('provideInfoRef').value = infoBtn.dataset.provideInfo || '';
      document.getElementById('provideInfoResponse').value = '';
      bootstrap.Modal.getOrCreateInstance(infoModalEl).show(infoBtn);
      return;
    }
    const timelineBtn = e.target.closest('[data-timeline-ref]');
    if (timelineBtn) {
      try {
        const result = await window.apiFetch('approvals.php', { action: 'timeline', ref: timelineBtn.dataset.timelineRef }, 'POST');
        if (!result.success) throw new Error(result.message || 'Could not load timeline.');
        renderRequestTimeline(result.data || {});
      } catch (err) {
        if (typeof window.toast === 'function') window.toast(err.message || 'Could not load timeline.', 'error');
      }
    }
  });

  if (infoForm) infoForm.addEventListener('submit', async e => {
    e.preventDefault();
    const ref = document.getElementById('provideInfoRef').value;
    const response = document.getElementById('provideInfoResponse').value.trim();
    if (!response) return;
    const button = infoForm.querySelector('[type="submit"]');
    button.disabled = true;
    try {
      const result = await window.apiFetch('approvals.php', { action: 'provide_info', ref, response }, 'POST');
      if (!result.success) throw new Error(result.message || 'Could not send information.');
      if (typeof window.toast === 'function') window.toast(result.message || 'Information provided.');
      bootstrap.Modal.getInstance(infoModalEl)?.hide();
      window.location.reload();
    } catch (err) {
      if (typeof window.toast === 'function') window.toast(err.message || 'Could not send information.', 'error');
    } finally { button.disabled = false; }
  });

  function renderRequestTimeline(data) {
    if (!timelineEl) return;
    document.getElementById('timelinePanelTitle').textContent = `Timeline · ${data.ref || 'Request'}`;
    const historyBadge = document.getElementById('historyCountBadge');
    const entries = data.timeline || [];
    if (historyBadge) historyBadge.textContent = `${entries.length} events`;
    if (!entries.length) {
      timelineEl.innerHTML = '<li class="text-muted small py-3 text-center">No timeline events recorded.</li>';
      return;
    }
    timelineEl.innerHTML = entries.map(item => {
      const action = String(item.action || 'Updated');
      const lower = action.toLowerCase();
      const cls = lower.includes('reject') ? 'bad' : (lower.includes('info') ? 'now' : 'done');
      const comment = item.comment ? ` · “${escapeHtml(item.comment)}”` : '';
      return `<li class="${cls}"><b>Level ${Number(item.level) || 1}: ${escapeHtml(action)}</b><small>${escapeHtml(item.actor || '')} · ${escapeHtml(item.time || '')}${comment}</small></li>`;
    }).join('');
  }

  function workflowMessage(message, isError = false) {
    if (typeof window.toast === 'function') window.toast(message, isError ? 'error' : undefined);
  }

  async function loadWorkflowRules() {
    if (!workflowTableBody) return;
    workflowTableBody.innerHTML = '<tr><td colspan="6" class="text-muted text-center">Loading workflow rules…</td></tr>';
    try {
      const result = await window.apiFetch('approvals.php', { action: 'workflows' }, 'POST');
      if (!result.success) throw new Error(result.message || 'Could not load workflow rules.');
      workflowRows.splice(0, workflowRows.length, ...(result.data || []));
      workflowTableBody.innerHTML = workflowRows.length ? workflowRows.map(rule => {
        const match = [rule.site_id ? `Site ${rule.site_id}` : '', rule.dept_id ? `Dept ${rule.dept_id}` : '', rule.category_id ? `Category ${rule.category_id}` : '', rule.purpose_keyword || 'Any purpose'].filter(Boolean).join(' · ');
        const approvers = (rule.levels || []).map(level => level.approver_type).join(' → ');
        return `<tr><td>${escapeHtml(rule.request_type)}</td><td>${escapeHtml(match || 'Any')}</td><td>${(rule.levels || []).length}${approvers ? `<small class="d-block text-muted">${escapeHtml(approvers)}</small>` : ''}</td><td>${Number(rule.priority) || 0}</td><td>${Number(rule.is_active) ? 'Active' : 'Inactive'}</td><td class="text-end text-nowrap"><button type="button" class="btn btn-outline-slate btn-sm" data-edit-workflow="${Number(rule.id)}">Edit</button> <button type="button" class="btn btn-outline-slate btn-sm" data-toggle-workflow="${Number(rule.id)}" data-active="${Number(rule.is_active) ? 1 : 0}">${Number(rule.is_active) ? 'Deactivate' : 'Activate'}</button></td></tr>`;
      }).join('') : '<tr><td colspan="6" class="text-muted text-center">No workflow rules configured.</td></tr>';
    } catch (err) {
      workflowTableBody.innerHTML = `<tr><td colspan="6" class="text-danger text-center">${escapeHtml(err.message || 'Could not load workflow rules.')}</td></tr>`;
    }
  }

  function addWorkflowLevel(level = {}) {
    const wrap = document.createElement('div');
    wrap.className = 'workflow-level-row row g-2 align-items-end border rounded p-2 mx-0';
    wrap.innerHTML = `<div class="col-md-3"><label class="form-label">Approver type</label><select class="form-select" data-level-type><option value="host">Host</option><option value="dept_head">Department head</option><option value="role">Role</option><option value="user">User</option></select></div><div class="col-md-3"><label class="form-label">Role ID (for role)</label><input class="form-control" type="number" min="1" data-level-role></div><div class="col-md-3"><label class="form-label">User ID (for user)</label><input class="form-control" type="number" min="1" data-level-user></div><div class="col-md-3"><button type="button" class="btn btn-outline-slate btn-sm" data-remove-level>Remove level</button></div>`;
    wrap.querySelector('[data-level-type]').value = level.approver_type || 'host';
    wrap.querySelector('[data-level-role]').value = level.approver_role_id || '';
    wrap.querySelector('[data-level-user]').value = level.approver_user_id || '';
    document.getElementById('workflowLevelRows').appendChild(wrap);
  }

  function resetWorkflowEditor(rule = null) {
    if (!workflowEditor) return;
    workflowEditor.classList.remove('d-none');
    document.getElementById('workflowFormTitle').textContent = rule ? 'Edit workflow rule' : 'Add workflow rule';
    document.getElementById('workflowId').value = rule?.id || '';
    document.getElementById('workflowType').value = rule?.request_type || 'Visitor';
    document.getElementById('workflowSite').value = rule?.site_id || '';
    document.getElementById('workflowDept').value = rule?.dept_id || '';
    document.getElementById('workflowCategory').value = rule?.category_id || '';
    document.getElementById('workflowPriority').value = rule?.priority ?? 0;
    document.getElementById('workflowPurpose').value = rule?.purpose_keyword || '';
    document.getElementById('workflowReminder').value = rule?.reminder_hours || '';
    document.getElementById('workflowEscalation').value = rule?.escalation_hours || '';
    const levels = document.getElementById('workflowLevelRows');
    levels.innerHTML = '';
    (rule?.levels?.length ? rule.levels : [{ approver_type: 'host' }]).forEach(addWorkflowLevel);
    workflowEditor.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  if (rulesModalEl) {
    rulesModalEl.addEventListener('show.bs.modal', loadWorkflowRules);
    rulesModalEl.addEventListener('click', async e => {
      if (e.target.closest('#newWorkflowBtn')) { if (workflowSaveButton) workflowSaveButton.hidden = false; return resetWorkflowEditor(); }
      if (e.target.closest('#addWorkflowLevel')) return addWorkflowLevel();
      if (e.target.closest('#cancelWorkflowEdit')) { workflowEditor.classList.add('d-none'); if (workflowSaveButton) workflowSaveButton.hidden = true; return; }
      if (e.target.closest('[data-remove-level]')) return e.target.closest('.workflow-level-row').remove();
      const edit = e.target.closest('[data-edit-workflow]');
      if (edit) { if (workflowSaveButton) workflowSaveButton.hidden = false; return resetWorkflowEditor(workflowRows.find(rule => Number(rule.id) === Number(edit.dataset.editWorkflow))); }
      const toggle = e.target.closest('[data-toggle-workflow]');
      if (toggle) {
        try {
          const result = await window.apiFetch('approvals.php', { action: 'toggle_workflow', workflow_id: Number(toggle.dataset.toggleWorkflow), is_active: Number(toggle.dataset.active) ? 0 : 1 }, 'POST');
          if (!result.success) throw new Error(result.message || 'Could not update workflow rule.');
          workflowMessage(result.message || 'Workflow rule updated.');
          await loadWorkflowRules();
        } catch (err) { workflowMessage(err.message || 'Could not update workflow rule.', true); }
      }
    });
    const workflowModalForm = rulesModalEl.querySelector('form');
    if (workflowModalForm) workflowModalForm.addEventListener('submit', async e => {
      e.preventDefault();
      if (workflowEditor.classList.contains('d-none')) return;
      const levels = Array.from(document.querySelectorAll('.workflow-level-row')).map((row, i) => ({
        level_no: i + 1,
        approver_type: row.querySelector('[data-level-type]').value,
        approver_role_id: row.querySelector('[data-level-role]').value,
        approver_user_id: row.querySelector('[data-level-user]').value
      }));
      if (!levels.length) return workflowMessage('Add at least one approval level.', true);
      const payload = {
        action: 'save_workflow', workflow_id: document.getElementById('workflowId').value,
        request_type: document.getElementById('workflowType').value,
        site_id: document.getElementById('workflowSite').value,
        dept_id: document.getElementById('workflowDept').value,
        category_id: document.getElementById('workflowCategory').value,
        priority: document.getElementById('workflowPriority').value,
        purpose_keyword: document.getElementById('workflowPurpose').value,
        reminder_hours: document.getElementById('workflowReminder').value,
        escalation_hours: document.getElementById('workflowEscalation').value,
        levels
      };
      const saveButton = workflowModalForm.querySelector('[type="submit"]');
      saveButton.disabled = true;
      try {
        const result = await window.apiFetch('approvals.php', payload, 'POST');
        if (!result.success) throw new Error(result.message || 'Could not save workflow rule.');
        workflowMessage(result.message || 'Workflow rule saved.');
        workflowEditor.classList.add('d-none');
        if (workflowSaveButton) workflowSaveButton.hidden = true;
        await loadWorkflowRules();
      } catch (err) { workflowMessage(err.message || 'Could not save workflow rule.', true); }
      finally { saveButton.disabled = false; }
    });
  }

  // Handle click on action icons
  document.addEventListener('click', e => {
    const btn = e.target.closest('.btn-action-icon[data-decision]');
    if (!btn) return;
    e.preventDefault();

    if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
      bootstrap.Tooltip.getInstance(btn)?.hide();
    }

    if (decisionModalEl && typeof bootstrap !== 'undefined') {
      const modal = bootstrap.Modal.getOrCreateInstance(decisionModalEl);
      modal.show(btn);
    }
  });

  // Handle opening decision modal
  if (decisionModalEl) {
    decisionModalEl.addEventListener('show.bs.modal', e => {
      const b = e.relatedTarget;
      if (!b) return;

      const ref = b.dataset.ref || '';
      const decision = b.dataset.decision || 'Approve';

      decRefHidden.value = ref;
      decDecisionHidden.value = decision;
      decRefDisplay.textContent = ref;

      decComment.value = '';
      decComment.classList.remove('is-invalid');
      decisionForm.classList.remove('was-validated');

      modalTitle.textContent = `${decision} ${ref}`;
      decSubmitText.textContent = `Confirm ${decision}`;

      // Badge style
      if (decision === 'Approve') {
        decDecisionBadge.className = 'badge bg-success-subtle text-success-emphasis border border-success-subtle';
        decDecisionBadge.textContent = 'Approve';
        decLabel.innerHTML = 'Comment <span class="text-muted small">(optional)</span>';
        decComment.placeholder = 'Optional note for visitor pass issuance...';
        decComment.required = false;
        decSubmitBtn.className = 'btn btn-success fw-semibold';
      } else if (decision === 'Reject') {
        decDecisionBadge.className = 'badge bg-danger-subtle text-danger-emphasis border border-danger-subtle';
        decDecisionBadge.textContent = 'Reject';
        decLabel.innerHTML = 'Reason for rejection <span class="text-danger">*</span>';
        decComment.placeholder = 'State clear reason why access is denied...';
        decComment.required = true;
        decSubmitBtn.className = 'btn btn-danger fw-semibold';
      } else {
        decDecisionBadge.className = 'badge bg-warning-subtle text-warning-emphasis border border-warning-subtle';
        decDecisionBadge.textContent = 'Request Info';
        decLabel.innerHTML = 'Information required <span class="text-danger">*</span>';
        decComment.placeholder = 'Specify what information the host or security needs...';
        decComment.required = true;
        decSubmitBtn.className = 'btn btn-primary fw-semibold';
      }
    });
  }

  // Handle decision submit via AJAX
  if (decisionForm) {
    decisionForm.addEventListener('submit', async e => {
      e.preventDefault();
      e.stopPropagation();

      const ref = decRefHidden.value.trim();
      const decision = decDecisionHidden.value.trim();
      const comment = decComment.value.trim();

      // Client validation for reason
      if ((decision === 'Reject' || decision === 'Request info') && comment === '') {
        decComment.classList.add('is-invalid');
        decComment.focus();
        return;
      }
      decComment.classList.remove('is-invalid');

      // Submit via API
      decSubmitBtn.disabled = true;
      decSpinner.classList.remove('d-none');

      try {
        const res = await window.apiFetch('approvals.php', {
          action: 'decision',
          ref: ref,
          decision: decision,
          comment: comment
        }, 'POST');

        if (res.success) {
          // Close modal
          const modalInst = bootstrap.Modal.getInstance(decisionModalEl);
          if (modalInst) modalInst.hide();

          if (typeof window.toast === 'function') {
            window.toast(res.message || `${ref} ${decision.toLowerCase()}d successfully`);
          }

          // Animate and remove the row from apprTable
          const row = document.querySelector(`tr[data-ref="${ref}"]`);
          if (row) {
            row.style.transition = 'opacity 0.3s ease, background-color 0.3s ease';
            row.style.backgroundColor = decision === 'Approve' ? 'rgba(34, 197, 94, 0.1)' : 'rgba(239, 68, 68, 0.1)';
            row.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => bootstrap.Tooltip.getInstance(el)?.dispose());
            setTimeout(() => {
              row.remove();
              checkEmptyTable();
            }, 300);
          }

          // Prepend entry to decision timeline
          prependTimelineEntry({
            ref: ref,
            decision: decision,
            actor: res.data?.approver || 'You',
            time: res.data?.time || 'Just now',
            comment: comment
          });

          // Update sidebar badge
          updateSidebarBadge(-1);

        } else {
          if (typeof window.toast === 'function') {
            window.toast(res.message || 'Action failed', 'error');
          } else if (typeof window.alertModal === 'function') {
            window.alertModal({ title: 'Action Failed', text: res.message || 'Action failed', icon: 'error' });
          }
        }
      } catch (err) {
        console.error('Approval submission error:', err);
        const errMsg = err.message || 'Server connection error';
        if (typeof window.toast === 'function') {
          window.toast(errMsg, 'error');
        } else if (typeof window.alertModal === 'function') {
          window.alertModal({ title: 'Error', text: errMsg, icon: 'error' });
        }
      } finally {
        decSubmitBtn.disabled = false;
        decSpinner.classList.add('d-none');
      }
    });
  }

  function checkEmptyTable() {
    const visibleRows = Array.from(tableBody.querySelectorAll('tr:not(.empty-msg):not(.filter-empty)'));
    if (visibleRows.length === 0) {
      tableBody.innerHTML = `
        <tr class="empty-msg" id="emptyApprRow">
          <td colspan="6" class="text-center py-5 text-muted small">
            <i class="bi bi-inbox fs-2 d-block mb-2 text-subtle"></i>
            <strong>No pending approvals</strong>
            <div class="text-muted mt-1">All visits and requests have been approved or resolved.</div>
          </td>
        </tr>`;
    }
  }

  function prependTimelineEntry(item) {
    if (!timelineEl) return;
    const emptyNotice = timelineEl.querySelector('.empty-history');
    if (emptyNotice) emptyNotice.remove();

    const li = document.createElement('li');
    const isAppr = item.decision.toLowerCase() === 'approve';
    const isRej = item.decision.toLowerCase() === 'reject';
    li.className = isAppr ? 'done' : (isRej ? 'bad' : 'now');

    const commentText = item.comment ? ` · "${escapeHtml(item.comment)}"` : '';
    li.innerHTML = `<b>${escapeHtml(item.ref)} ${escapeHtml(item.decision.toLowerCase())}d</b>
                    <small>${escapeHtml(item.actor)} · ${escapeHtml(item.time)}${commentText}</small>`;

    timelineEl.prepend(li);

    // Update history badge count if present
    const historyBadge = document.getElementById('historyCountBadge');
    if (historyBadge) {
      const currentCount = timelineEl.querySelectorAll('li').length;
      historyBadge.textContent = `${currentCount} recent`;
    }
  }

  function updateSidebarBadge(delta) {
    const sidebarBadge = document.querySelector('#sidebar a[href*="approvals"] .badge-pill');
    if (sidebarBadge) {
      let currentVal = parseInt(sidebarBadge.textContent, 10) || 0;
      let newVal = Math.max(0, currentVal + delta);
      if (newVal > 0) {
        sidebarBadge.textContent = newVal;
      } else {
        sidebarBadge.remove();
      }
    }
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

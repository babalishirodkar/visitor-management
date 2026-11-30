<?php
require_once __DIR__ . '/../../includes/helpers.php';
$id = trim((string)($_GET['id'] ?? ''));
$mode = $_GET['mode'] ?? ($id ? 'view' : 'new');
$modTitle = 'Material Inward';
$pageTitle = $mode === 'view' ? "$modTitle Details" : ($mode === 'edit' ? "Edit $modTitle" : "New $modTitle");
$activeNav = 'inward';
$needsItems = true;
require_once __DIR__ . '/../../includes/headerscript.php';
require_once __DIR__ . '/../../includes/header.php';
$headerActions = '<a href="' . page_url('material-inward', 'list') . '" class="btn btn-outline-slate"><i class="bi bi-arrow-left me-1"></i>Back to list</a>';
if ($mode === 'view') {
    $headerActions .= ' <a href="#" id="printInwardPass" class="btn btn-outline-slate" target="_blank" rel="noopener" hidden><i class="bi bi-printer me-1"></i>Print pass</a>';
    if (can('inward', 'export')) $headerActions .= ' <a href="#" id="downloadInwardPass" class="btn btn-primary" hidden><i class="bi bi-download me-1"></i>Download PDF</a>';
}
page_header($pageTitle, "Manage and record $modTitle transactions.", $headerActions);
?>
<div class="row g-4">
    <div class="col-lg-8">
        <div class="detail-card">
            <div class="detail-section-title"><i class="bi bi-file-earmark-text text-primary"></i><span><?= e($modTitle) ?> Information</span><span id="inwardCode" class="ms-auto ref-pill"><?= e($id) ?></span></div>
            <form id="inwardForm" class="needs-validation" novalidate><input type="hidden" name="id" value="<?= e($id) ?>">
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label req">Supplier</label><input class="form-control" name="supplier" required></div>
                    <div class="col-md-6"><label class="form-label">Type / purpose</label><select class="form-select" name="purpose">
                            <option>Supplier delivery</option>
                            <option>Customer return</option>
                            <option>Repair item</option>
                            <option>Sample</option>
                            <option>Tools / equipment</option>
                        </select></div>
                    <div class="col-md-6"><label class="form-label">PO / reference</label><input class="form-control" name="po_reference"></div>
                    <div class="col-md-6"><label class="form-label">Invoice / challan</label><input class="form-control" name="invoice_challan"></div>
                    <div class="col-md-6"><label class="form-label">Vehicle number</label><input class="form-control" name="vehicle_number"></div>
                    <div class="col-md-6"><label class="form-label">Driver name</label><input class="form-control" name="driver_name"></div>
                    <div class="col-md-6"><label class="form-label req">Receiving department</label><select class="form-select" id="inwardDepartment" name="dept_id" required>
                            <option value="">Select</option>
                        </select></div>
                    <div class="col-md-6"><label class="form-label req">Recipient</label><select class="form-select" id="inwardRecipient" name="recipient_user_id" required>
                            <option value="">Select</option>
                        </select>
                        <div id="legacyRecipientWrap" hidden><label class="form-label mt-2" for="legacyRecipientName">Stored recipient</label><input class="form-control" id="legacyRecipientName" name="recipient_name" readonly></div>
                    </div>
                    <?php if ($mode !== 'view'): ?><div class="col-12"><label class="form-label">Documents (PDF, JPG, PNG; max 10 MB each)</label><input type="file" class="form-control" name="documents[]" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" multiple></div><?php endif; ?><div class="col-12" id="inwardDocuments"></div>
                    <div class="col-12"><?php $itemsId = 'inwardItems';
                                        include __DIR__ . '/../../includes/form-items.php'; ?></div>
                    <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="reason" rows="2"></textarea></div>
                    <div class="col-12 mt-4 pt-2 border-top d-flex gap-2"><button type="submit" class="btn btn-primary px-4" id="saveInward"><?= $mode === 'edit' ? 'Save Changes' : 'Create Record' ?></button><a href="<?= page_url('material-inward', 'list') ?>" class="btn btn-outline-slate">Cancel</a></div>
                </div>
            </form>
        </div>
        <?php if ($mode === 'view'): ?><div class="detail-card mt-3" id="inwardReceiptsCard" hidden>
                <div class="detail-section-title"><i class="bi bi-clipboard-check text-primary"></i><span>Receipts</span></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Receipt</th>
                                <th>Date / time</th>
                                <th>Item</th>
                                <th>Received</th>
                                <th>Damaged</th>
                                <th>Rejected</th>
                                <th>Received by</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="inwardReceipts"></tbody>
                    </table>
                </div>
            </div>
            <div class="detail-card mt-3" id="inwardGateEventsCard" hidden>
                <div class="detail-section-title"><i class="bi bi-shield-check text-primary"></i><span>Gate Event Log</span></div>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Event</th>
                                <th>Date / time</th>
                                <th>Guard</th>
                                <th>Vehicle</th>
                                <th>Driver</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="inwardGateEvents"></tbody>
                    </table>
                </div>
            </div><?php endif; ?>
    </div>
    <div class="col-lg-4 module-context">
        <div class="detail-card">
            <div class="detail-section-title"><i class="bi bi-info-circle text-primary"></i><span>Module Information</span></div>
            <p class="text-muted small">Record supplier deliveries and item receipt against an inward pass.</p>
            <div id="passStatusContext"></div>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
<script>
    document.addEventListener('DOMContentLoaded', async () => {
        const apiUrl = <?= json_encode(url('api/index.php')) ?>,
            form = document.getElementById('inwardForm'),
            mode = <?= json_encode($mode) ?>,
            ref = <?= json_encode($id) ?>;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        } [c]));
        async function api(action, data = {}, multipart = false) {
            const options = {
                method: 'POST',
                credentials: 'same-origin'
            };
            if (multipart) {
                data.set('resource', 'material_inward');
                data.set('action', action);
                options.body = data
            } else {
                options.headers = {
                    'Content-Type': 'application/json'
                };
                options.body = JSON.stringify({
                    resource: 'material_inward',
                    action,
                    ...data
                })
            }
            const r = await fetch(apiUrl, options),
                j = await r.json();
            if (!r.ok || !j.success) throw new Error(j.message || 'Request failed');
            return j
        }

        function fill(items) {
            const body = document.querySelector('#inwardItems tbody');
            body.innerHTML = items.map(i => {
                const units = ['nos', 'kg', 'm', 'set', 'box'];
                if (i.unit && !units.includes(i.unit)) units.push(i.unit);
                return `<tr><td><input class="form-control form-control-sm" required value="${esc(i.item_description)}"></td><td><input type="number" min="0.01" step="0.01" value="${esc(i.quantity)}" class="form-control form-control-sm" required></td><td><select class="form-select form-select-sm">${units.map(unit=>`<option ${unit===i.unit?'selected':''}>${esc(unit)}</option>`).join('')}</select></td><td><input class="form-control form-control-sm" value="${esc(i.serial_number||'')}"></td><td><select class="form-select form-select-sm">${['New','Good','Needs repair','Scrap'].map(condition=>`<option ${condition===i.item_condition?'selected':''}>${condition}</option>`).join('')}</select></td><td><button type="button" class="btn btn-sm text-danger" data-remove-item aria-label="Remove item"><i class="bi bi-trash"></i></button></td></tr>`
            }).join('')
        }
        try {
            const options = (await api('options')).data,
                deptSelect = document.getElementById('inwardDepartment'),
                recipientSelect = document.getElementById('inwardRecipient');
            deptSelect.innerHTML = '<option value="">Select</option>' + (options.departments || []).map(d => `<option value="${Number(d.id)}">${esc(d.dept_name)}</option>`).join('');
            recipientSelect.innerHTML = '<option value="">Select</option>' + (options.users || []).map(u => `<option value="${Number(u.id)}">${esc(u.name)}${u.designation?` — ${esc(u.designation)}`:''}</option>`).join('');
            if (ref) {
                const d = (await api('get', {
                        ref
                    })).data,
                    m = d.movement;
                const pdfAllowed = (m.status === 'Approved' || m.status === 'Partially received' || String(m.status).startsWith('Received')) && !['Revoked', 'Cancelled'].includes(m.pass_status);
                if (pdfAllowed) {
                    const printLink = document.getElementById('printInwardPass');
                    if (printLink) {
                        printLink.href = '#';
                        printLink.onclick = () => openMaterialPdf(<?= json_encode(url('pages/material-inward/inward-pass-pdf.php')) ?> + '?pass=' + encodeURIComponent(m.pass_code), 'print', m.print_count || 0);
                        printLink.hidden = false;
                    }
                    const downloadLink = document.getElementById('downloadInwardPass');
                    if (downloadLink) {
                        downloadLink.href = '#';
                        downloadLink.onclick = () => openMaterialPdf(<?= json_encode(url('pages/material-inward/inward-pass-pdf.php')) ?> + '?pass=' + encodeURIComponent(m.pass_code), 'download', m.print_count || 0);
                        downloadLink.hidden = false;
                    }
                }
                form.elements.supplier.value = m.supplier_display || m.vendor_supplier_name || '';
                const purposeValue = m.purpose_display || m.dest_or_source_address || '';
                if (purposeValue && !Array.from(form.elements.purpose.options).some(option => option.value === purposeValue)) {
                    form.elements.purpose.add(new Option(purposeValue, purposeValue));
                }
                form.elements.purpose.value = purposeValue;
                form.elements.po_reference.value = m.linked_order_ref || '';
                form.elements.invoice_challan.value = m.reference_doc || '';
                form.elements.vehicle_number.value = m.vehicle_number || '';
                form.elements.driver_name.value = m.driver_name || '';
                deptSelect.value = m.dept_id || '';
                if (m.recipient_user_id) {
                    recipientSelect.value = m.recipient_user_id
                } else {
                    recipientSelect.required = false;
                    recipientSelect.value = '';
                    document.getElementById('legacyRecipientWrap').hidden = false;
                    document.getElementById('legacyRecipientName').value = m.recipient_name || ''
                }
                fill(d.items);
                document.getElementById('inwardDocuments').innerHTML = (d.documents || []).map(doc => `<a class="d-inline-block me-3 small" href="${esc(<?= json_encode(asset_url('')) ?>+doc.file_url)}" target="_blank" rel="noopener">${esc(doc.doc_type||'Document')}</a>`).join('');
                const receipts = d.receipts || [],
                    card = document.getElementById('inwardReceiptsCard');
                if (card && receipts.length) {
                    card.hidden = false;
                    document.getElementById('inwardReceipts').innerHTML = receipts.map(r => `<tr><td>${esc(r.receipt_no)}</td><td>${esc(r.received_at)}</td><td>${esc(r.item_description)}</td><td>${esc(r.received_quantity)}</td><td>${esc(r.damaged_quantity)}</td><td>${esc(r.rejected_quantity)}</td><td>${esc(r.received_by_name||'—')}</td><td>${esc(r.remarks||'—')}</td></tr>`).join('')
                }
                const events = d.gate_events || [],
                    eventsCard = document.getElementById('inwardGateEventsCard');
                if (eventsCard && events.length) {
                    eventsCard.hidden = false;
                    document.getElementById('inwardGateEvents').innerHTML = events.map(ev => `<tr><td><span class="badge bg-secondary-subtle text-secondary">${esc(ev.event_type)}</span></td><td>${esc(ev.created_at)}</td><td>${esc(ev.guard_name||'—')}</td><td class="mono">${esc(ev.vehicle_number||'—')}</td><td>${esc(ev.driver_name||'—')}</td><td>${esc(ev.remarks||'—')}</td></tr>`).join('')
                }
                const statusBox = document.getElementById('passStatusContext');
                if (statusBox && m.pass_status) {
                    statusBox.innerHTML = `<div class="mt-2 pt-2 border-top small"><div class="d-flex justify-content-between"><span>Pass status:</span><strong>${esc(m.pass_status)}</strong></div>${m.valid_until ? `<div class="d-flex justify-content-between mt-1"><span>Valid until:</span><strong>${esc(m.valid_until)}</strong></div>` : ''}</div>`;
                }
                if (mode === 'view') {
                    form.querySelectorAll('input,select,textarea,button').forEach(x => x.disabled = true);
                    document.getElementById('saveInward').hidden = true
                }
            }
        } catch (e) {
            window.toast?.(e.message, 'error')
        }
        form.addEventListener('submit', async e => {
            e.preventDefault();
            if (!form.reportValidity()) return;
            const rows = Array.from(document.querySelectorAll('#inwardItems tbody tr')).map(r => {
                const c = r.querySelectorAll('td');
                return {
                    item_description: c[0].querySelector('input').value,
                    quantity: c[1].querySelector('input').value,
                    unit: c[2].querySelector('select').value,
                    serial_number: c[3].querySelector('input').value,
                    item_condition: c[4].querySelector('select').value
                }
            });
            const data = new FormData(form);
            data.set('pass_code', ref);
            data.set('items', JSON.stringify(rows));
            try {
                const result = await api(mode === 'edit' ? 'update' : 'create', data, true);
                window.toast?.(result.message);
                location.href = <?= json_encode(page_url('material-inward', 'list')) ?>
            } catch (error) {
                window.toast ? window.toast(error.message, 'error') : alert(error.message)
            }
        });
    });
</script>
<?php require_once __DIR__ . '/../../includes/footerscript.php'; ?>

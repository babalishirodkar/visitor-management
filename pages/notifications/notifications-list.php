<?php
$pageTitle='Notifications'; $activeNav='notifications';
require_once __DIR__.'/../../includes/headerscript.php'; require_once __DIR__.'/../../includes/header.php';
page_header('Notifications','Your alerts, plus the message templates and triggers that send them.','<button class="btn btn-outline-ink" id="markAllNotificationsRead">Mark all as read</button>');
$templates=[['Appointment confirmation','Visitor','Email + in-app','On approval'],['Appointment cancelled / rescheduled','Visitor, host','Email + in-app','On change'],['Visitor arrived','Host','In-app + email','On check-in'],['Approval pending','Approver','In-app + email','Reminder at 4 h, escalate at 24 h'],['Visitor overdue','Host, security','In-app','10 min after pass expiry'],['Return due / overdue','Responsible person','Email + in-app','2 days before, then daily'],['Contractor document expiring','Contractor Mgr','Email','30 and 7 days before']];
?>
<div class="panel">
  <ul class="nav nav-tabs-x nav-tabs px-3 pt-1">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#nInbox">Inbox <span id="inboxUnreadCount" class="status status-wait ms-1">0</span></button></li>
    <?php if(in_array($currentRole,['super_admin','org_admin'],true)): ?><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#nTpl">Templates &amp; triggers</button></li><li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#nLog">Delivery log</button></li><?php endif; ?>
  </ul>
  <div class="tab-content">
    <div class="tab-pane fade show active" id="nInbox"><div class="px-3 py-2 d-flex gap-2"><button type="button" class="btn btn-sm btn-outline-ink active" data-notification-filter="all">All</button><button type="button" class="btn btn-sm btn-outline-ink" data-notification-filter="unread">Unread</button></div><ul class="list-group list-group-flush" id="notificationsInbox"><li class="list-group-item text-secondary">Loading notifications…</li></ul></div>
    <div class="tab-pane fade" id="nTpl"><div class="table-responsive"><table class="table"><thead><tr><th>Message</th><th>Sent to</th><th>Channel</th><th>Trigger</th><th>On</th><th class="text-end">Actions</th></tr></thead><tbody><?php foreach($templates as $t): ?><tr><td><b><?= e($t[0]) ?></b></td><td><?= e($t[1]) ?></td><td><?= e($t[2]) ?></td><td><?= e($t[3]) ?></td><td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" checked aria-label="Enable <?= e($t[0]) ?>"></div></td><td class="text-end"><?= table_actions('notifications',$t[0],['name'=>$t[0]]) ?></td></tr><?php endforeach; ?></tbody></table></div><div class="p-3 border-top small text-secondary"><i class="bi bi-info-circle me-1"></i>SMS and WhatsApp are not included. They need a separate decision, provider setup and per-message charges.</div></div>
    <div class="tab-pane fade" id="nLog"><div class="table-responsive"><table class="table"><thead><tr><th>Time</th><th>Message</th><th>To</th><th>Channel</th><th>Result</th></tr></thead><tbody><tr><td colspan="5" class="text-secondary">Delivery log is not available for in-app notifications.</td></tr></tbody></table></div></div>
  </div>
</div>
<?php modal_open('tplModal','Edit message template','modal-lg','Save','Template saved'); ?>
<div class="row g-3"><div class="col-12"><label class="form-label req">Subject</label><input class="form-control" required value="Your visit to {site} on {date} is confirmed"></div><div class="col-12"><label class="form-label req">Message</label><textarea class="form-control" rows="6" required>Hello {visitor_name},

Your visit to {site} on {date} at {time} is confirmed. Please carry a photo ID and show the QR pass at the gate.

Host: {host_name}
Gate: {gate}</textarea></div><div class="col-12 small text-secondary">Placeholders: {visitor_name} {host_name} {site} {gate} {date} {time} {pass_no}</div></div>
<?php modal_close('Save template'); require_once __DIR__.'/../../includes/footer.php'; ?>
<script>
document.addEventListener('DOMContentLoaded',()=>{
 const apiUrl=<?= json_encode(url('api/index.php')) ?>,inbox=document.getElementById('notificationsInbox'),count=document.getElementById('inboxUnreadCount');let filter='all';
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
 async function api(action,data={}){const r=await fetch(apiUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({resource:'notifications',action,...data})}),j=await r.json();if(!r.ok||!j.success)throw new Error(j.message||'Notifications unavailable');return j}
 async function load(){try{const j=await api('list',{unread:filter==='unread'?1:0,limit:100});count.textContent=Number(j.unread_count||0);const rows=j.data||[];inbox.innerHTML=rows.length?rows.map(n=>`<li class="list-group-item d-flex gap-3 align-items-start ${n.is_read?'':'bg-warning-subtle'}"><i class="bi ${n.is_read?'bi-bell':'bi-bell-fill'} fs-4"></i><div class="flex-grow-1"><b>${esc(n.title)}</b><span class="sub">${esc(n.message)}</span>${n.link_url?`<a class="small" href="${esc(n.link_url)}">Open</a>`:''}</div><div class="text-end"><small class="text-secondary text-nowrap d-block">${esc(n.time_display)}</small>${n.is_read?'':`<button class="btn btn-sm btn-outline-ink mt-1" data-mark-read="${Number(n.id)}">Mark read</button>`}</div></li>`).join(''):'<li class="list-group-item text-secondary py-4 text-center">No notifications found.</li>'}catch(e){inbox.innerHTML=`<li class="list-group-item text-danger">${esc(e.message)}</li>`}}
 document.querySelectorAll('[data-notification-filter]').forEach(b=>b.addEventListener('click',()=>{filter=b.dataset.notificationFilter;document.querySelectorAll('[data-notification-filter]').forEach(x=>x.classList.toggle('active',x===b));load()}));
 inbox.addEventListener('click',async e=>{const b=e.target.closest('[data-mark-read]');if(b){try{await api('mark_read',{id:+b.dataset.markRead});await load()}catch(x){window.toast?.(x.message,'error')}}});
 document.getElementById('markAllNotificationsRead')?.addEventListener('click',async()=>{try{await api('mark_all_read');await load();window.toast?.('All notifications marked as read.')}catch(e){window.toast?.(e.message,'error')}});
 load();
});
</script>
<?php require_once __DIR__.'/../../includes/footerscript.php'; ?>
